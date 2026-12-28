"""Finding messages: words (full-text, ranked) and filters (who, when, which way, attachments).

The typed form, for the search box and the command line:

    delivery terms                    words; every word first, then any word
    "delivery terms"                  an exact phrase
    -newsletter                       not this word
    from:casey  to:riley  with:riley  a name, part of a name, an address or a domain (with: = either way)
    subject:invoice                   in the subject line
    has:attachment  file:pdf          with an attachment / an attachment whose name holds this
    kind:customer                     customer | vendor | internal | personal | automated | other (see people.py)
    in:sent | received | drafts | spam | chat | anywhere
    label:inbox
    year:2019  after:2019-03  before:2020  on:2019-03-04

Spam, trash, drafts and chats are left out unless in: asks for them. Results are one per conversation (the best
message of each), unless collapse is off.

Every word reaches SQLite's full-text engine as a quoted string and every value as a bound parameter: nothing typed is
ever part of the SQL or of the MATCH grammar.
"""
import calendar
import datetime as dt
import re
import sqlite3

BM25_MSG = "bm25(msg_fts, 6.0, 3.0, 1.0, 3.0, 2.0)"      # subject, own, body, who, files
BM25_ATT = "bm25(att_fts, 3.0, 1.0)"                      # filename, text
CANDIDATES = 400
MAX_TERMS, MAX_MINUS = 24, 8
KINDS = {"customer", "vendor", "internal", "personal", "automated", "other", "self"}
BOXES = ("sent", "received", "drafts", "spam", "chat", "anywhere")
MARK_A, MARK_B = "«", "»"                       # « » around a matched word in a snippet
_TOKEN = re.compile(r'(-?)(?:([A-Za-z]{2,10}):)?("[^"]*"|\S+)')
_OPS = {"from", "to", "with", "subject", "has", "file", "filename", "kind", "in", "label", "year", "after", "before",
        "on", "since", "until"}


def empty_filters():
    return {"from": [], "to": [], "with": [], "subject": [], "file": [], "label": [], "kind": [],
            "has_attachment": False, "in": "", "after": None, "before": None}


def day(text, end=False):
    """'2019', '2019-03', '2019-03-04' (also with /) -> a date: the first day of it, or, with end, the day AFTER the
    last day of it. None when it isn't a date."""
    m = re.fullmatch(r"(\d{4})(?:[-/](\d{1,2}))?(?:[-/](\d{1,2}))?", str(text).strip())
    if not m:
        return None
    y, mo, d = int(m.group(1)), m.group(2), m.group(3)
    if not 1970 <= y <= 2100:
        return None
    try:
        if mo is None:
            return dt.date(y + 1, 1, 1) if end else dt.date(y, 1, 1)
        mo = int(mo)
        if d is None:
            return (dt.date(y + (mo == 12), mo % 12 + 1, 1)) if end else dt.date(y, mo, 1)
        one = dt.date(y, mo, int(d))
        return one + dt.timedelta(days=1) if end else one
    except ValueError:
        return None


def _ts(d):
    return calendar.timegm(d.timetuple())


def parse_query(text):
    """The typed form -> (terms, excluded terms, filters). A term is a word or a "phrase"."""
    terms, minus, f = [], [], empty_filters()
    text = re.sub(r"[\x00-\x1f\x7f]", " ", str(text or "")[:2000])      # a NUL ends a string inside SQLite's parser
    for neg, op, val in _TOKEN.findall(text):
        quoted = val.startswith('"')
        val = val.strip('"').strip()
        op = op.lower()
        if not val:
            continue
        if op and op in _OPS and not neg:
            low = val.casefold()
            if op in ("from", "to", "with", "subject", "label"):
                f[op].append(low)
            elif op in ("file", "filename"):
                f["file"].append(low)
            elif op == "kind" and low in KINDS:
                f["kind"].append(low)
            elif op == "has" and low.startswith("attach"):
                f["has_attachment"] = True
            elif op == "in" and low == "inbox":
                f["in"] = ""
                f["label"].append("inbox")
            elif op == "in":
                box = {"draft": "drafts", "chats": "chat", "trash": "spam"}.get(low, low)
                if box in BOXES:
                    f["in"] = box
            elif op == "year" and day(val):
                f["after"], f["before"] = day(val[:4]), day(val[:4], end=True)
            elif op in ("after", "since") and day(val):
                f["after"] = day(val)
            elif op in ("before", "until") and day(val):
                f["before"] = day(val)
            elif op == "on" and day(val):
                f["after"], f["before"] = day(val), day(val, end=True)
            continue
        word = (op + ":" + val) if op else val
        if not re.search(r"\w", word):
            continue
        (minus if neg else terms).append(word if not quoted else val)
    return terms[:MAX_TERMS], minus[:MAX_MINUS], f


def _q(term):
    """One term as an FTS5 string: quotes doubled, control characters out. Whatever was typed is words, never grammar."""
    return '"' + re.sub(r"[\x00-\x1f\x7f]", " ", str(term)).replace('"', '""') + '"'


def match_expr(terms, minus=(), any_word=False):
    """The MATCH string: every term quoted (so nothing typed is grammar)."""
    terms = [t for t in terms if re.search(r"\w", str(t))][:MAX_TERMS]
    if not terms:
        return None
    expr = (" OR " if any_word else " AND ").join(_q(t) for t in terms)
    for m in [m for m in minus if re.search(r"\w", str(m))][:MAX_MINUS]:   # each NOT nests: many overflow the parser
        expr = f"({expr}) NOT {_q(m)}"
    return expr


def like(v):
    """%v% with LIKE's own wildcards in v made literal (every LIKE here says ESCAPE '\\')."""
    v = str(v).strip().casefold().replace("\\", "\\\\").replace("%", "\\%").replace("_", "\\_")
    return "%" + v + "%"


def low(v):
    """The SQL function a column is lower-cased with before it is compared with `v`: SQLite's own knows only a to z,
    the connection's own fold() (db.connect) knows every letter and costs more."""
    return "lower" if str(v).isascii() else "fold"


def _person(v, col_addr, col_name):
    """SQL for "this address column is someone matching `v`": the address, the name on the message, or a person whose
    usual name or label matches. Four bound values, each like(v)."""
    f = low(v)
    return (f"({col_addr} LIKE ? ESCAPE '\\' OR {f}({col_name}) LIKE ? ESCAPE '\\' OR {col_addr} IN "
            f"(SELECT addr FROM people WHERE {f}(name) LIKE ? ESCAPE '\\' OR {f}(label) LIKE ? ESCAPE '\\'))")


def where(f, alias="m"):
    """(sql, args) for the filters, on the messages table as `alias`."""
    m = alias
    sql, args = [], []
    f = f or {}
    box = f.get("in") or ""
    if box == "anywhere":
        sql.append(f"{m}.junk < 2")
    elif box == "spam":
        sql.append(f"{m}.junk = 1")
    elif box == "drafts":
        sql.append(f"{m}.junk = 0 AND {m}.draft = 1")
    elif box == "chat":
        sql.append(f"{m}.junk = 0 AND {m}.chat = 1")
    else:
        sql.append(f"{m}.junk = 0 AND {m}.draft = 0 AND {m}.chat = 0")
        if box in ("sent", "received"):
            sql.append(f"{m}.direction = ?")
            args.append(box)
    for v in f.get("from") or []:
        sql.append(_person(v, f"{m}.from_addr", f"{m}.from_name"))
        args += [like(v)] * 4
    for v in f.get("to") or []:
        sql.append(f"EXISTS (SELECT 1 FROM recipients r WHERE r.message_id = {m}.id AND "
                   + _person(v, "r.addr", "r.name") + ")")
        args += [like(v)] * 4
    for v in f.get("with") or []:
        sql.append("(" + _person(v, f"{m}.from_addr", f"{m}.from_name") +
                   f" OR EXISTS (SELECT 1 FROM recipients r WHERE r.message_id = {m}.id AND "
                   + _person(v, "r.addr", "r.name") + "))")
        args += [like(v)] * 8
    for v in f.get("subject") or []:
        sql.append(f"{low(v)}({m}.subject) LIKE ? ESCAPE '\\'")
        args.append(like(v))
    for v in f.get("file") or []:
        sql.append(f"EXISTS (SELECT 1 FROM attachments a WHERE a.message_id = {m}.id AND a.inline = 0 "
                   f"AND {low(v)}(a.filename) LIKE ? ESCAPE '\\')")
        args.append(like(v))
    for v in f.get("label") or []:
        sql.append(f"{low(v)}({m}.labels) LIKE ? ESCAPE '\\'")
        args.append("%|" + like(str(v).replace("|", ""))[1:-1] + "|%")
    kinds = [k for k in f.get("kind") or [] if k in KINDS]
    if kinds:
        marks = ",".join("?" * len(kinds))
        sql.append(f"(EXISTS (SELECT 1 FROM people p WHERE p.addr = {m}.from_addr AND p.kind IN ({marks})) OR EXISTS "
                   f"(SELECT 1 FROM recipients r JOIN people p ON p.addr = r.addr WHERE r.message_id = {m}.id "
                   f"AND p.kind IN ({marks})))")
        args += kinds + kinds
    if f.get("has_attachment"):
        sql.append(f"{m}.n_att > 0")
    if f.get("after"):
        sql.append(f"{m}.ts >= ?")
        args.append(_ts(f["after"]))
    if f.get("before"):
        sql.append(f"{m}.ts < ?")
        args.append(_ts(f["before"]))
    return " AND ".join(sql), args


def _ranked(con, expr, wsql, wargs):
    """{message id: (score, attachment id or None)} for one MATCH string; lower score = better."""
    out = {}
    for r in con.execute(f"SELECT m.id, {BM25_MSG} s FROM msg_fts JOIN messages m ON m.id = msg_fts.rowid "
                         f"WHERE msg_fts MATCH ? AND {wsql} ORDER BY s LIMIT {CANDIDATES}", [expr] + wargs):
        out[r["id"]] = (r["s"], None)
    for r in con.execute(f"SELECT a.message_id id, a.id aid, {BM25_ATT} s FROM att_fts JOIN attachments a "
                         f"ON a.id = att_fts.rowid JOIN messages m ON m.id = a.message_id "
                         f"WHERE att_fts MATCH ? AND {wsql} ORDER BY s LIMIT {CANDIDATES // 2}", [expr] + wargs):
        if r["id"] not in out:
            out[r["id"]] = (0.6 * r["s"], r["aid"])          # found only through an attachment
        elif out[r["id"]][1] is None:
            out[r["id"]] = (out[r["id"]][0] + 0.3 * r["s"], None)   # in the message AND an attachment: a little better
    return out


def run(con, terms=(), minus=(), filters=None, limit=20, offset=0, sort="relevance", collapse=True):
    """{"total", "capped", "hits": [...], "matched": "all"|"any"|"filters"}."""
    limit, offset = max(1, min(50, int(limit))), max(0, int(offset))
    wsql, wargs = where(filters)
    terms = [t for t in terms if re.search(r"\w", str(t))]
    att_of, matched = {}, "filters"
    if terms:
        both = _ranked(con, match_expr(terms, minus), wsql, wargs)
        ids = sorted(both, key=lambda i: both[i][0])
        matched = "all"
        if len(terms) > 1 and len(ids) < offset + limit + 5:
            some = _ranked(con, match_expr(terms, minus, any_word=True), wsql, wargs)
            extra = sorted((i for i in some if i not in both), key=lambda i: some[i][0])
            if extra:
                if not ids:
                    matched = "any"
                ids += extra
                both.update({i: some[i] for i in extra})
        att_of = {i: both[i][1] for i in ids if both[i][1] is not None}
        capped = len(ids) >= CANDIDATES
        if sort in ("newest", "oldest") and ids:
            ts = {}
            for chunk in chunks(ids, 500):
                for r in con.execute(f"SELECT id, ts FROM messages WHERE id IN ({','.join('?' * len(chunk))})", chunk):
                    ts[r["id"]] = r["ts"] or 0
            ids = sorted(ids, key=lambda i: ts.get(i, 0), reverse=(sort == "newest"))
    else:
        by = "m.ts ASC" if sort == "oldest" else "m.ts DESC"
        ids = [r["id"] for r in con.execute(f"SELECT m.id FROM messages m WHERE {wsql} ORDER BY {by}, m.id "
                                            f"LIMIT {CANDIDATES * 5}", wargs)]
        capped = len(ids) >= CANDIDATES * 5
    thread_size = {}
    if collapse and ids:
        seen, kept = {}, []
        for chunk in chunks(ids, 500):
            for r in con.execute(f"SELECT id, thread FROM messages WHERE id IN ({','.join('?' * len(chunk))})", chunk):
                seen[r["id"]] = r["thread"] or f"m{r['id']}"
        first = {}
        for i in ids:
            t = seen.get(i, f"m{i}")
            if t in first:
                thread_size[first[t]] += 1
                continue
            first[t] = i
            thread_size[i] = 1
            kept.append(i)
        ids = kept
    hits = describe(con, ids[offset:offset + limit], terms, minus, att_of)
    for h in hits:
        h["matches_in_thread"] = thread_size.get(h["id"], 1)
    return {"total": len(ids), "capped": bool(capped), "hits": hits, "matched": matched}


def chunks(seq, n):
    for i in range(0, len(seq), n):
        yield seq[i:i + n]


def _snip(text, n=240):
    text = re.sub(r"\s+", " ", str(text or "")).strip()
    return text if len(text) <= n else text[:n].rsplit(" ", 1)[0] + " …"


def describe(con, ids, terms=(), minus=(), att_of=None):
    """The list form of each message, in the order of `ids`."""
    if not ids:
        return []
    marks = ",".join("?" * len(ids))
    rows = {r["id"]: r for r in con.execute(
        f"SELECT m.id, m.thread, m.ts, m.date_utc, m.from_addr, m.from_name, m.subject, m.direction, m.n_to, m.n_att, "
        f"m.files, m.labels, m.own, m.body, m.automated, p.kind, p.label, p.name pname "
        f"FROM messages m LEFT JOIN people p ON p.addr = m.from_addr WHERE m.id IN ({marks})", ids)}
    to = {}
    for r in con.execute(f"SELECT message_id, addr, name FROM recipients WHERE message_id IN ({marks}) "
                         f"AND role != 'bcc' ORDER BY rowid", ids):
        to.setdefault(r["message_id"], []).append({"name": r["name"] or "", "addr": r["addr"]})
    snippets = {}
    expr = match_expr(terms, minus, any_word=True)
    if expr:
        try:
            for r in con.execute(f"SELECT rowid, snippet(msg_fts, 2, '{MARK_A}', '{MARK_B}', ' … ', 28) s FROM msg_fts "
                                 f"WHERE msg_fts MATCH ? AND rowid IN ({marks})", [expr] + list(ids)):
                if MARK_A in (r["s"] or ""):
                    snippets[r["rowid"]] = re.sub(r"\s+", " ", r["s"]).strip()
        except sqlite3.Error:
            pass
    out = []
    for i in ids:
        r = rows.get(i)
        if r is None:
            continue
        hit = {"id": i, "thread": r["thread"] or "", "date": r["date_utc"], "ts": r["ts"],
               "from": {"name": r["from_name"] or r["pname"] or "", "addr": r["from_addr"] or "",
                        "kind": r["kind"] or "other", "label": r["label"] or ""},
               "to": (to.get(i) or [])[:4], "n_to": r["n_to"], "subject": r["subject"] or "(no subject)",
               "direction": r["direction"], "attachments": r["n_att"], "files": r["files"] or "",
               "labels": [x for x in (r["labels"] or "").split("|") if x], "automated": bool(r["automated"]),
               "snippet": snippets.get(i) or _snip(r["own"] or r["body"]), "where": "message"}
        aid = (att_of or {}).get(i)
        if aid is not None and expr:
            try:
                a = con.execute(f"SELECT a.id, a.filename, snippet(att_fts, 1, '{MARK_A}', '{MARK_B}', ' … ', 28) s "
                                f"FROM att_fts JOIN attachments a ON a.id = att_fts.rowid "
                                f"WHERE att_fts MATCH ? AND att_fts.rowid = ?", (expr, aid)).fetchone()
            except sqlite3.Error:
                a = None
            if a is not None:
                hit["where"] = "attachment"
                hit["attachment"] = {"id": a["id"], "filename": a["filename"] or ""}
                if MARK_A in (a["s"] or ""):
                    hit["snippet"] = re.sub(r"\s+", " ", a["s"]).strip()
        out.append(hit)
    return out
