"""The archive as the hub and the command line use it: one object, every answer a plain dict.

The hub's ops (the package's PART) call these methods after the two locks; the command line (cli.py) calls the same
ones, so a thing tried at the hub computer is the thing the website gets.

Errors are MailError(code); the op turns the code into its plain sentence. Codes: mail_off, mail_empty,
mail_importing, mail_not_found, mail_source_missing, mail_bad.
"""
import contextlib
import datetime as dt
import hashlib
import json
import re
import secrets
import threading
import time
from pathlib import Path

from . import ask as ask_mod
from . import db, db_path, ingest, parse, people, search, settings, stats, style

READER = re.compile(r"wp_[0-9]{1,10}")
MAX_TEXT_OUT = 120_000          # characters of one message or attachment in a reply
JOB_KEEP = 20 * 60              # seconds an answer waits to be collected
JOB_WAITING = 3                 # answers queued behind the one being written


class MailError(Exception):
    def __init__(self, code):
        super().__init__(code)
        self.code = code


def is_reader_id(text):
    """Could this be one of the website's user ids ("wp_12")?"""
    return isinstance(text, str) and READER.fullmatch(text) is not None


def whole(v, default, lo, hi):
    """A whole number between two bounds; `default` for what isn't a number."""
    try:
        return max(lo, min(hi, int(v)))
    except (TypeError, ValueError, OverflowError):           # OverflowError: JSON's Infinity
        return default


def _filters(raw):
    """A filters dict from a request body: only known keys, only strings, short."""
    f = search.empty_filters()
    if not isinstance(raw, dict):
        return f
    for k in ("from", "to", "with", "subject", "file", "label", "kind"):
        v = raw.get(k)
        if isinstance(v, str):
            v = [v]
        if isinstance(v, list):
            f[k] = [str(x).strip().casefold()[:120] for x in v[:6] if isinstance(x, str) and x.strip()]
    f["kind"] = [k for k in f["kind"] if k in search.KINDS]
    f["has_attachment"] = raw.get("has_attachment") is True
    if raw.get("in") in search.BOXES:
        f["in"] = raw["in"]
    for k in ("after", "before"):
        d = search.day(raw.get(k)) if isinstance(raw.get(k), str) else None
        if d:
            f[k] = d
    return f


def _merge(f, g):
    """g's filters added to f's (lists joined, a set value wins over an unset one)."""
    out = dict(f)
    for k, v in g.items():
        if isinstance(v, list):
            out[k] = list(dict.fromkeys((out.get(k) or []) + v))
        elif v:
            out[k] = v
    return out


def _public_filters(f):
    return {k: (v.isoformat() if isinstance(v, dt.date) else v) for k, v in f.items() if v}


class Archive:
    def __init__(self, cfg, lm=None):
        self.cfg, self.lm = cfg, lm
        self._cfg_file = Path(cfg["_path"]) if cfg.get("_path") else None
        self._seen = (None, None)
        self._jobs, self._jobs_lock = {}, threading.Lock()
        self._writer = threading.Lock()             # one model answer at a time
        self._waiting = 0
        self._style_building = False

    # ------------------------------------------------------------------------------------------------ settings
    @property
    def s(self):
        """The archive's settings as the hub's settings FILE has them now: it is read again whenever it changes, so
        turning the archive off, or taking someone off the list, works at once, without a restart. A hub that has a file
        never falls back to what was in memory: if the file goes missing or can't be read, these are a new hub's
        settings, which open nothing. (No file at all: the settings it was given, for the tests.)"""
        if self._cfg_file is None:
            return settings(self.cfg)
        try:
            st = self._cfg_file.stat()
        except OSError:
            return settings(None)                    # the file is gone: off, and nobody on the list
        stamp = (st.st_mtime_ns, st.st_size, st.st_ino)
        if self._seen[0] == stamp:
            return self._seen[1]
        try:
            raw = json.loads(self._cfg_file.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            raw = None                               # an unreadable file opens nothing
        got = settings(raw if isinstance(raw, dict) else None)
        self._seen = (stamp, got)
        return got

    @property
    def path(self):
        return db_path({"mail": self.s}, make=False)

    def enabled(self):
        return self.s["mode"] == "on"

    def readers(self):
        """The hub's own list of who may read the archive."""
        raw = self.s["readers"]
        return frozenset(r for r in (raw if isinstance(raw, list) else []) if is_reader_id(r))

    def may_read(self, user):
        return is_reader_id(user) and user in self.readers()

    @contextlib.contextmanager
    def _con(self):
        if not self.enabled():
            raise MailError("mail_off")
        try:
            con = db.connect(self.path)
        except db.NoArchive:
            raise MailError("mail_empty") from None
        try:
            if not con.execute("SELECT 1 FROM messages WHERE junk < 2 LIMIT 1").fetchone():
                raise MailError("mail_empty")
            # An import that hasn't been followed by finalize() has no directions, no people and no threads yet: every
            # count would be wrong and "who most" would name the owner. It answers nothing until then. A mailbox read
            # in part and finalized does answer, and says it is partial.
            if db.get_meta(con, "needs_finalize", False):
                raise MailError("mail_importing")
            yield con
        finally:
            con.close()

    @staticmethod
    def _partial(con):
        """None when every mailbox file was read to its end; else how much was, as a percentage."""
        rows = con.execute("SELECT size, imported_to, finished FROM sources").fetchall()
        if not rows or all(r["finished"] for r in rows):
            return None
        size = sum(r["size"] or 0 for r in rows)
        read = sum(min(r["imported_to"] or 0, r["size"] or 0) for r in rows)
        return round(100.0 * read / size, 1) if size else 0.0

    def owner(self, con):
        return {"name": self.s.get("owner_name") or db.get_meta(con, "owner_name_seen", "") or "",
                "addresses": db.get_meta(con, "owner_addresses", []) or []}

    # -------------------------------------------------------------------------------------------------- status
    def status(self, model=False):
        if not self.enabled():
            return {"state": "off"}
        try:
            con = db.connect(self.path)
        except db.NoArchive:
            return {"state": "empty", "readers": len(self.readers())}
        try:
            m = con.execute("SELECT COUNT(*) n, SUM(direction = 'sent') s, MIN(ts) a, MAX(ts) b, SUM(ts IS NULL) u, "
                            "SUM(n_att > 0) wa FROM messages WHERE junk = 0 AND draft = 0 AND chat = 0").fetchone()
            x = con.execute("SELECT SUM(junk = 1) j, SUM(junk = 2) bad, SUM(junk = 0 AND draft = 1) d, "
                            "SUM(junk = 0 AND chat = 1) c FROM messages").fetchone()
            a = con.execute("SELECT COUNT(*) n, SUM(text_state = 'ok') ok, SUM(size) bytes FROM attachments "
                            "WHERE inline = 0").fetchone()
            states = {r["text_state"] or "none": r["n"] for r in con.execute(
                "SELECT text_state, COUNT(*) n FROM attachments WHERE inline = 0 GROUP BY text_state")}
            srcs = []
            importing = False
            for r in con.execute("SELECT * FROM sources ORDER BY id"):
                importing = importing or not r["finished"]
                srcs.append({"name": Path(r["path"]).name, "size": r["size"], "present": Path(r["path"]).exists(),
                             "finished": bool(r["finished"]), "read": r["seen"], "added": r["added"],
                             "duplicates": r["duplicates"], "unreadable": r["failed"],
                             "percent": round(100.0 * (r["imported_to"] or 0) / r["size"], 1) if r["size"] else 0})
            waits = bool(db.get_meta(con, "needs_finalize", False))
            anything = m["n"] or x["j"] or x["d"] or x["c"] or x["bad"]
            out = {
                "state": "empty" if not anything else ("importing" if importing or waits else "ready"),
                "messages": m["n"] or 0, "sent": m["s"] or 0, "received": (m["n"] or 0) - (m["s"] or 0),
                "first": stats.date_of(m["a"]), "last": stats.date_of(m["b"]), "undated": m["u"] or 0,
                "with_attachments": m["wa"] or 0, "attachments": a["n"] or 0, "attachments_read": a["ok"] or 0,
                "attachment_bytes": a["bytes"] or 0, "attachment_states": states,
                "spam_and_trash": x["j"] or 0, "drafts": x["d"] or 0, "chats": x["c"] or 0, "unreadable": x["bad"] or 0,
                "people": people.kinds(con),
                "owner": {**self.owner(con), "from": db.get_meta(con, "owner_source", "unknown")},
                "company_domains": db.get_meta(con, "company_domains", []) or [],
                "sources": srcs, "source_missing": any(not s["present"] for s in srcs),
                "finalized": db.get_meta(con, "finalized"), "phrases_counted": bool(style.load(con)),
                "needs_finalize": waits, "partial": self._partial(con),
                "sent_by": db.get_meta(con, "sent_by", "unknown"),
                "readers": len(self.readers()),
            }
        finally:
            con.close()
        if model and self.lm is not None:
            ids = self.lm.models()
            want = self._model()
            out["model"] = {"name": want, "up": bool(ids), "loaded": want in ids if ids else False}
        return out

    def _model(self):
        return self.s.get("answer_model") or getattr(self.lm, "spec_model", "") \
            or getattr(self.lm, "caption_model", "")

    # -------------------------------------------------------------------------------------------------- search
    def search(self, body):
        terms, minus, f = search.parse_query(body.get("q") if isinstance(body.get("q"), str) else "")
        f = _merge(f, _filters(body.get("filters")))
        sort = body.get("sort") if body.get("sort") in ("relevance", "newest", "oldest") else "relevance"
        with self._con() as con:
            out = search.run(con, terms, minus, f, limit=whole(body.get("limit"), 20, 1, 50),
                             offset=whole(body.get("offset"), 0, 0, 5000), sort=sort,
                             collapse=body.get("collapse") is not False)
            out["partial"] = self._partial(con)
        out["filters"] = _public_filters(f)
        out["terms"] = terms
        return out

    def message(self, mid):
        mid = whole(mid, 0, 0, 2**62)
        with self._con() as con:
            r = con.execute("SELECT * FROM messages WHERE id = ? AND junk < 2", (mid,)).fetchone()
            if r is None:
                raise MailError("mail_not_found")
            head = search.describe(con, [mid])[0]
            rec = [dict(x) for x in con.execute("SELECT addr, name, role FROM recipients WHERE message_id = ? "
                                                "ORDER BY rowid", (mid,))]
            atts = [dict(x) for x in con.execute("SELECT id, filename, mime, size, inline, text_state FROM attachments "
                                                 "WHERE message_id = ? ORDER BY part", (mid,))]
            n_thread = con.execute("SELECT COUNT(*) FROM messages WHERE thread = ? AND junk < 2",
                                   (r["thread"],)).fetchone()[0] if r["thread"] else 1
        body = r["body"] or ""
        head.update(recipients=rec, attachment_list=atts, body=body[:MAX_TEXT_OUT], body_cut=len(body) > MAX_TEXT_OUT,
                    own=(r["own"] or "")[:MAX_TEXT_OUT], date_local=r["date_local"], in_thread=n_thread,
                    flags=[x for x in (r["flags"] or "").split(",") if x], spam=r["junk"] == 1, draft=bool(r["draft"]),
                    chat=bool(r["chat"]))
        return head

    def thread(self, thread, limit=100):
        if not isinstance(thread, str) or not thread or len(thread) > 320:
            raise MailError("mail_bad")
        with self._con() as con:
            ids = [r["id"] for r in con.execute("SELECT id FROM messages WHERE thread = ? AND junk < 2 "
                                                "ORDER BY ts, id LIMIT ?", (thread, whole(limit, 100, 1, 200)))]
            if not ids:
                raise MailError("mail_not_found")
            heads = search.describe(con, ids)
            own = {r["id"]: r["own"] or r["body"] or "" for r in con.execute(
                f"SELECT id, own, body FROM messages WHERE id IN ({','.join('?' * len(ids))})", ids)}
        budget = MAX_TEXT_OUT
        for h in heads:
            t = own.get(h["id"], "")[:min(6000, max(0, budget))]
            budget -= len(t)
            h["text"] = t
        return {"thread": thread, "messages": heads}

    def attachment(self, aid):
        aid = whole(aid, 0, 0, 2**62)
        with self._con() as con:
            a = con.execute("SELECT a.*, m.junk FROM attachments a JOIN messages m ON m.id = a.message_id "
                            "WHERE a.id = ?", (aid,)).fetchone()
            if a is None or a["junk"] >= 2:
                raise MailError("mail_not_found")
        text = a["text"] or ""
        return {"id": a["id"], "message": a["message_id"], "filename": a["filename"] or "", "mime": a["mime"],
                "size": a["size"], "inline": bool(a["inline"]), "text_state": a["text_state"],
                "text": text[:MAX_TEXT_OUT], "text_cut": len(text) > MAX_TEXT_OUT}

    def raw(self, mid):
        """The original message's bytes, read back out of the mailbox file."""
        with self._con() as con:
            r = con.execute("SELECT m.offset, m.length, s.path FROM messages m JOIN sources s ON s.id = m.source_id "
                            "WHERE m.id = ?", (whole(mid, 0, 0, 2**62),)).fetchone()
        if r is None:
            raise MailError("mail_not_found")
        if not Path(r["path"]).exists():
            raise MailError("mail_source_missing")
        try:
            return ingest.raw_message(r["path"], r["offset"], r["length"])
        except (OSError, ValueError):
            raise MailError("mail_source_missing") from None

    def attachment_bytes(self, aid):
        """(filename, mime, bytes) of one attachment, read out of the mailbox file and checked against the checksum the
        import recorded: what comes out is what was in the email, or nothing."""
        meta = self.attachment(aid)
        with self._con() as con:
            a = con.execute("SELECT part, sha256 FROM attachments WHERE id = ?", (meta["id"],)).fetchone()
        rec = parse.parse_message(self.raw(meta["message"]))
        for part in rec["attachments"]:
            if part["part"] == a["part"] and hashlib.sha256(part["data"]).hexdigest() == a["sha256"]:
                return meta["filename"] or f"attachment-{meta['id']}", meta["mime"], part["data"]
        raise MailError("mail_source_missing")

    # ---------------------------------------------------------------------------------------- people, style, stats
    def people(self, body):
        kind = body.get("kind") if body.get("kind") in people.KINDS else None
        q = body.get("q") if isinstance(body.get("q"), str) else None
        order = body.get("order") if body.get("order") in ("total", "recent", "first", "name") else "total"
        with self._con() as con:
            out = people.listing(con, kind=kind, q=q and q[:80], limit=whole(body.get("limit"), 50, 1, 200),
                                 offset=whole(body.get("offset"), 0, 0, 100000), order=order)
            out["kinds"] = people.kinds(con)
        for p in out["people"]:
            p["first"], p["last"] = stats.date_of(p.pop("first_ts")), stats.date_of(p.pop("last_ts"))
        return out

    def style(self, build=True):
        with self._con() as con:
            st = style.load(con)
        if st:
            return {"state": "ready", "style": st}
        if build and not self._style_building:
            self._style_building = True
            threading.Thread(target=self._build_style, daemon=True).start()
        return {"state": "counting" if build else "not_counted", "style": None}

    def _build_style(self):
        try:
            con = db.connect(self.path, write=True)
            try:
                style.build(con)
            finally:
                con.close()
        except Exception:                            # an index that is busy: the next ask tries again
            pass
        finally:
            self._style_building = False

    def stats(self, body):
        name = body.get("series")
        if not isinstance(name, str) or name not in stats.SERIES:
            raise MailError("mail_bad")
        f = _filters(body.get("filters"))
        grain = body.get("grain") if body.get("grain") in ("year", "month") else "year"
        with self._con() as con:
            if name == "volume":
                by = body.get("by") if body.get("by") in ("direction", "kind") else None
                out = stats.volume(con, grain, by, f)
            elif name == "people":
                out = stats.top_people(con, dict(f, kind=[]), limit=whole(body.get("limit"), 15, 1, 50),
                                       kind=f.get("kind") or None)
            elif name == "reply_times":
                out = stats.reply_times(con, f, grain)
            else:
                out = stats.SERIES[name](con, f)
        out["series"], out["filters"] = name, _public_filters(f)
        return out

    # ---------------------------------------------------------------------------------------------------- ask
    def ask(self, question, today=None, user="", wait=0, model=True):
        """Read the question, find the emails, and (for an open question) start the local model on an answer.

        The reply always carries what was found (`sources`) and how the question was read (`read_as`). `state`: done
        (the answer is here: counted, or the model already finished), writing (collect it with answer(job)), list (no
        model: the emails are the answer), empty (nothing to look for)."""
        if not isinstance(question, str) or not question.strip():
            raise MailError("mail_bad")
        today = today or dt.date.today()
        n_shown = whole(self.s.get("sources"), 8, 1, 12)
        with self._con() as con:
            owner = self.owner(con)
            reading = ask_mod.read(question, con, today, owner)
            base = {"kind": reading["kind"], "read_as": reading["read_as"],
                    "filters": _public_filters(reading["filters"]), "terms": reading["terms"], "answer": None,
                    "state": "done", "job": None, "cited": [], "uncited": False, "unverified": [],
                    "answered_by": "count", "sources": [], "table": None, "total": 0, "matched": "filters",
                    "partial": self._partial(con)}
            if reading["kind"] == "empty":
                base.update(answer="Say a little more: a name, a word or a year to look for.", state="empty")
                return base
            if reading["kind"] != "search":
                got = ask_mod.fixed(reading, con)
                base.update(answer=got["answer"], table=got.get("table"), total=len(got["hits"]),
                            sources=[dict(h, n=i + 1) for i, h in enumerate(got["hits"])])
                if got.get("style") is not None:
                    base["style"] = got["style"]
                base["cited"] = [i + 1 for i in range(len(got["hits"])) if f"[{i + 1}]" in got["answer"]]
                return base
            found = search.run(con, reading["terms"], reading["minus"], reading["filters"], limit=n_shown)
            base.update(total=found["total"], matched=found["matched"])
            if not found["hits"]:
                base.update(answer="Nothing in the archive matches that.")
                return base
            shown = ask_mod.sources(con, found["hits"], reading["terms"], limit=n_shown)
            by_id = {h["id"]: h for h in found["hits"]}
            base["sources"] = [dict(by_id[s["id"]], n=s["n"]) for s in shown]
        if not model or self.lm is None or not self._model():
            base.update(state="list", answered_by="list")
            return base
        job = self._start(reading["question"], shown, today, owner, user)
        if job is None:
            base.update(state="list", answered_by="list", busy=True)
            return base
        base.update(state="writing", answered_by="model", job=job)
        end = time.time() + self._wait(wait)
        while time.time() < end:
            got = self.answer(job, user)
            if got["state"] != "writing":
                base.update(got)
                if got["state"] != "done":
                    base.update(state="list", answered_by="list")
                break
            time.sleep(0.05)
        return base

    @staticmethod
    def _wait(seconds):
        """How long a request may be held for the model's answer: 0 to 25 seconds."""
        if isinstance(seconds, bool) or not isinstance(seconds, (int, float)) or seconds != seconds:    # NaN
            return 0.0
        return float(max(0, min(25, seconds)))

    def _start(self, question, shown, today, owner, user):
        now = time.time()
        with self._jobs_lock:
            for k in [k for k, j in self._jobs.items() if now - j["at"] > JOB_KEEP and j["state"] != "writing"]:
                del self._jobs[k]                    # a finished answer nobody collected; one still being written stays
            if self._waiting >= JOB_WAITING:
                return None
            self._waiting += 1
            job = secrets.token_hex(8)
            self._jobs[job] = {"state": "writing", "at": now, "user": user}
        threading.Thread(target=self._write, args=(job, question, shown, today, owner), daemon=True).start()
        return job

    def _write(self, job, question, shown, today, owner):
        result = {"state": "failed"}
        slot = getattr(self.lm, "slot", None)       # the hub's one-at-a-time turn with the main model (llm.py): a chart
        held = False                                # question that needs it meanwhile goes to its backup model
        try:
            with self._writer:
                if slot is not None:
                    held = slot.acquire(timeout=30)
                seconds = whole(self.s.get("answer_seconds"), 120, 10, 600)
                models = [self._model()]
                backup = getattr(self.lm, "backup_model", "")
                if backup and backup not in models and not self.s.get("answer_model"):
                    models.append(backup)
                for m in models:
                    try:
                        got = ask_mod.compose(self.lm, m, question, shown, today, owner, seconds)
                    except Exception:
                        continue
                    if got.get("answer"):
                        result = dict(got, state="done")
                        break
        finally:
            if held:
                slot.release()
            with self._jobs_lock:
                self._waiting = max(0, self._waiting - 1)
                if job in self._jobs:
                    self._jobs[job].update(result, at=time.time())

    def answer(self, job, user=""):
        """The model's answer for a job started by ask(): {"state": writing | done | failed | gone, ...}. Only the
        person who asked can collect it."""
        with self._jobs_lock:
            j = self._jobs.get(job if isinstance(job, str) else "")
            if j is None or j.get("user") != user:
                return {"state": "gone"}
            return {k: v for k, v in j.items() if k not in ("at", "user")}
