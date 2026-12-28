"""`python -m zorderz_hub mail ...`: everything about the mail archive that is done at the hub computer.

    on | off                                              turn the archive on or off (off: it answers nobody; files stay)
    import [FILE or FOLDER] [--move | --copy | --leave]   read a .mbox, or a folder of .eml files, into the index (can be
                                                          stopped and run again)
    status                                                what is in the archive
    readers list | add wp_12 | remove wp_12               who may read it from the website (this computer's own list)
    owner "Name" addr@example ...                         whose mailbox it is (else worked out from Sent)
    party set PATTERN KIND [LABEL] | party list           mark an address or @domain as customer, vendor, ...
    link-customers                                        mark everyone on the customer list as a customer
    finalize                                              work the people and directions out again
    style                                                 count the owner's phrases again
    search "words from:riley year:2019"                   try a search here
    ask "what did Casey say about delivery?"              try a question here (uses the local model when it is up)
    chat                                                  questions one after another in this window
    show ID                                               one message
    export ID [--attachment AID] [--to FOLDER]            write a message (.eml) or an attachment out of the mailbox file
    check                                                 read a sample back out of the mailbox file against the index

Everything printed stays in this window. Nothing here talks to the website.
"""
import csv
import json
import os
import re
import shutil
import sqlite3
import tempfile
import time
from pathlib import Path

from . import MESSAGES, archive as archive_mod
from . import db, db_path, folder_of, ingest, parse, people, settings, style

ACTIONS = ("on", "off", "import", "status", "readers", "owner", "party", "link-customers", "finalize", "style", "search",
           "ask", "chat", "show", "export", "check")
ME = "python -m zorderz_hub mail"


def setup(parser):
    parser.add_argument("action", choices=ACTIONS)
    parser.add_argument("args", nargs="*")
    how = parser.add_mutually_exclusive_group()
    how.add_argument("--move", action="store_true",
                     help="import: move the file into the archive's source folder (same disk: instant)")
    how.add_argument("--copy", action="store_true", help="import: copy it there")
    how.add_argument("--leave", action="store_true", help="import: index it where it is")
    parser.add_argument("--limit", type=int, default=0,
                        help="import: stop after this many messages (a trial); search: rows")
    parser.add_argument("--no-attachment-text", action="store_true",
                        help="import: list attachments without reading inside them")
    parser.add_argument("--force", action="store_true", help="import: go on with little free disk space")
    parser.add_argument("--no-model", action="store_true", help="ask, chat: the list of emails only")
    parser.add_argument("--attachment", type=int, default=0, help="export: this attachment id")
    parser.add_argument("--to", default="", help="export: the folder to write into (default: the archive's exports/)")


def _write_private(path, data):
    """A file only its owner can read, from its first byte on."""
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, "wb") as f:
        os.fchmod(f.fileno(), 0o600)
        f.write(data)


def _edit_settings(cfg, change):
    """Change the hub's settings file in place (only its `mail` section), keeping it private. A running hub reads the
    file again by itself."""
    path = Path(cfg["_path"])
    try:
        raw = json.loads(path.read_text(encoding="utf-8")) if path.exists() else {}
    except ValueError:
        raise SystemExit(f"{path} isn't valid JSON; fix it by hand first.") from None
    mail = raw.get("mail") if isinstance(raw.get("mail"), dict) else {}
    change(mail)
    raw["mail"] = mail
    if not path.parent.is_dir():
        path.parent.mkdir(parents=True)
        os.chmod(path.parent, 0o700)
    tmp = path.with_name(path.name + ".tmp")
    _write_private(tmp, (json.dumps(raw, indent=2, ensure_ascii=False) + "\n").encode("utf-8"))
    os.replace(tmp, path)
    cfg["mail"] = {**settings(cfg), **mail}


class _Lock:
    """One import at a time. A lock left by a process that is gone is taken over."""

    def __init__(self, folder):
        self.path = Path(folder) / "import.lock"

    def __enter__(self):
        for _ in range(2):
            try:
                fd = os.open(self.path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
                os.write(fd, str(os.getpid()).encode())
                os.close(fd)
                return self
            except FileExistsError:
                try:
                    pid = int(self.path.read_text().strip() or 0)
                    if pid <= 0:                     # an empty lock file: nobody's (kill(0, 0) would "succeed")
                        raise ValueError
                    os.kill(pid, 0)
                except (ValueError, ProcessLookupError, OSError, OverflowError):
                    try:
                        self.path.unlink()
                    except OSError:
                        pass
                    continue
                raise SystemExit(f"An import is already running (process {pid}).") from None
        raise SystemExit("Couldn't take the import lock.")

    def __exit__(self, *a):
        try:
            self.path.unlink()
        except OSError:
            pass


# what an email could drive this window with: control codes (clear the screen, rewrite a line above) and the marks that
# turn the direction of the text around
_STEERS = re.compile("[\x00-\x08\x0b-\x1f\x7f-\x9f\u202a-\u202e\u2066-\u2069]")


def _safe(text):
    """An email's text, as this window may show it."""
    return _STEERS.sub(" ", str(text))


def _gb(n):
    return f"{n / 2**30:.1f} GB"


def _why(e):
    return MESSAGES.get(e.code, e.code)


def cmd_switch(cfg, args):
    def change(mail):
        mail["mode"] = args.action
    _edit_settings(cfg, change)
    arc = archive_mod.Archive(cfg)
    if args.action == "off":
        print("The mail archive is off: it answers nobody. Its files stay where they are:\n"
              f"  {folder_of(cfg, make=False)}")
        return 0
    print("The mail archive is on.")
    if not db_path(cfg, make=False).exists():
        print(f"It is empty. Read a mailbox in:  {ME} import /path/to/mailbox.mbox --move")
    if not arc.readers():
        print(f"Nobody is on the list of people who may ask from the website. To add one:  {ME} readers add wp_<user id>")
    return 0


def _room(folder, size, spare=0):
    """Is there space on this disk for a mailbox's index (about 15% of its size, and a gigabyte to work in)? Said
    either way."""
    free, need = shutil.disk_usage(folder).free, int(size * 0.15) + 2**30 + spare
    print(f"  {_gb(size)}; free on this disk: {_gb(free)}; needed: about {_gb(need)}.")
    return free >= need


def _bundled(folder, target, messages, force):
    """The .eml files as one mailbox file in the archive's source folder, or None when there is no room for it."""
    print(f"{target.name}: {len(messages):,} single messages (.eml), to be written into one mailbox file first.")
    size = sum(p.stat().st_size for p in messages)
    if not _room(folder, size, spare=int(size * 1.02)) and not force:
        return None
    name = target.resolve().name if target.is_dir() else target.stem
    with tempfile.TemporaryDirectory(prefix="bundle-", dir=folder) as work:
        return ingest.place(ingest.bundle(messages, Path(work) / f"{name}.mbox"), folder / "source", "move")


def cmd_import(cfg, args):
    if not archive_mod.Archive(cfg).enabled():
        print(f"The mail archive is turned off. Turn it on first:  {ME} on")
        return 1
    folder = folder_of(cfg).resolve()
    target = Path(args.args[0]).expanduser() if args.args else folder / "source"
    how = "move" if args.move else ("copy" if args.copy else "leave")
    dbfile = db_path(cfg)
    labels = parse.label_names(settings(cfg).get("label_names"))
    short = "Not enough free space. Free some, or run again with --force."
    try:
        files = ingest.find_mboxes(target)
        messages = [] if files else ingest.find_messages(target)
        if not files and not messages:
            print(f"No .mbox file in {target}.\nExport the mailbox as an .mbox file (Google Takeout and most mail "
                  f"programs write one; unzip it if it is zipped) or as .eml files,\nthen either put it in\n"
                  f"  {folder / 'source'}\nor run:  {ME} import /path/to/mailbox.mbox --move")
            return 1
        with _Lock(folder):
            if messages:
                files = [_bundled(folder, target, messages, args.force)]
                if files == [None]:
                    print(short)
                    return 1
            for f in files:
                print(f"{f.name}:")
                size = f.stat().st_size
                if not _room(folder, size, spare=size if how == "copy" and folder not in f.resolve().parents else 0) \
                        and not args.force:
                    print(short)
                    return 1
                placed = ingest.place(f, folder / "source", how)
                if placed != f.resolve():
                    print(f"  now at {placed}")
                elif folder not in placed.parents:
                    print("  indexed where it is. Keep it there: attachments are read out of this file. "
                          "(--move puts it in the archive's own folder.)")
                t0 = time.time()
                r = ingest.import_file(dbfile, placed, say=print, read_attachments=not args.no_attachment_text,
                                       limit=args.limit or None, labels=labels)
                if r.get("already"):
                    print(f"  already imported ({r['seen']:,} messages). Nothing to do.")
                else:
                    print(f"  {r['seen']:,} read in {time.time() - t0:.0f} s: {r['added']:,} added, "
                          f"{r['duplicates']:,} already there, {r['failed']:,} unreadable"
                          + ("" if r["finished"] else "  (stopped early; run again to carry on)"))
                if r.get("attachment_timeouts"):
                    print(f"  {r['attachment_timeouts']:,} attachments took too long to read and were skipped (their "
                          "names are still searchable; `mail status` lists them as timeout).")
            print("Working out the people and the conversations ...")
            fin = ingest.finalize(dbfile, settings(cfg), say=print)
            print("Counting the phrases ...")
            con = db.connect(dbfile, write=True)
            try:
                st = style.build(con)
            finally:
                con.close()
            print(f"  {st['messages']:,} sent messages read; {len(st['phrases'])} phrases kept.")
    except ingest.ImportError_ as e:
        print(e)
        return 1
    except KeyboardInterrupt:
        print("\nStopped. Run the same command again to carry on from here.")
        return 130
    print(f"Done: {fin['messages']:,} messages in the archive.")
    return cmd_status(cfg, args)


def cmd_status(cfg, args):
    arc = archive_mod.Archive(cfg)
    s = arc.status()
    if s["state"] in ("off", "empty"):
        print({"off": f"The mail archive is turned off. Turn it on:  {ME} on",
               "empty": "The mail archive is empty: nothing imported yet."}[s["state"]])
        print(f"Readers on this computer's list: {len(arc.readers())}")
        return 0
    print(f"Mail archive: {s['state']}")
    print(f"  messages: {s['messages']:,} ({s['sent']:,} sent, {s['received']:,} received), {s['first']} to {s['last']}")
    print(f"  left out of searches unless asked for: {s['spam_and_trash']:,} spam/trash, {s['drafts']:,} drafts, "
          f"{s['chats']:,} chats")
    if s["unreadable"] or s["undated"]:
        print(f"  {s['unreadable']:,} couldn't be read; {s['undated']:,} have no readable date")
    print(f"  attachments: {s['attachments']:,} on {s['with_attachments']:,} messages ({_gb(s['attachment_bytes'])}); "
          f"text read from {s['attachments_read']:,}")
    other = {k: n for k, n in s["attachment_states"].items() if k != "ok"}
    if other:
        print("    not read: " + ", ".join(f"{n:,} {k}" for k, n in sorted(other.items(), key=lambda kv: -kv[1])))
    print("  people: " + ", ".join(f"{n:,} {k}" for k, n in sorted(s["people"].items(), key=lambda kv: -kv[1])))
    o = s["owner"]
    print(_safe(f"  whose mailbox: {o['name'] or '(no name set)'} {', '.join(o['addresses']) or '(not known)'}")
          + ("  [worked out from Sent]" if o["from"] == "sent_label" else ""))
    if s["sent_by"] == "unknown":
        print(f"  which mail is the owner's own isn't known. Say whose mailbox this is:  {ME} owner \"Name\" address")
    for src in s["sources"]:
        print(f"  file: {src['name']} ({_gb(src['size'])}) "
              + ("present" if src["present"] else "MISSING: attachments can't be opened")
              + ("" if src["finished"] else f", import {src['percent']}% done"))
    if s["needs_finalize"]:
        print(f"  the last import didn't finish; run it again, or:  {ME} finalize")
    print(f"  phrases counted: {'yes' if s['phrases_counted'] else f'no ({ME} style)'}")
    readers = sorted(arc.readers())
    print("  readers on this computer's list: "
          + (", ".join(readers) if readers else f"nobody yet ({ME} readers add wp_<id>)"))
    return 0


def cmd_readers(cfg, args):
    a = args.args
    if not a or a[0] == "list":
        print("Readers: " + (", ".join(sorted(archive_mod.Archive(cfg).readers())) or "nobody"))
        return 0
    if a[0] in ("add", "remove") and len(a) == 2 and archive_mod.is_reader_id(a[1]):
        def change(mail):
            cur = [x for x in mail.get("readers") or [] if archive_mod.is_reader_id(x)]
            if a[0] == "add" and a[1] not in cur:
                cur.append(a[1])
            if a[0] == "remove":
                cur = [x for x in cur if x != a[1]]
            mail["readers"] = cur
        _edit_settings(cfg, change)
        print("Readers: " + (", ".join(sorted(archive_mod.Archive(cfg).readers())) or "nobody"))
        return 0
    print("readers list | readers add wp_<the person's website user id> | readers remove wp_<id>")
    return 2


def cmd_owner(cfg, args):
    if not args.args:
        print('owner "Name" address@example [another@example ...]')
        return 2
    name = args.args[0] if "@" not in args.args[0] else ""
    addrs = [a.strip().casefold() for a in args.args if "@" in a]

    def change(mail):
        if name:
            mail["owner_name"] = name[:80]
        if addrs:
            mail["owner_addresses"] = addrs
    _edit_settings(cfg, change)
    if db_path(cfg, make=False).exists():
        fin = ingest.finalize(db_path(cfg), settings(cfg))
        print(f"Owner: {settings(cfg).get('owner_name') or '(no name)'} {', '.join(fin['owners'])}. People and "
              "directions worked out again.")
    else:
        print("Saved. It takes effect with the import.")
    return 0


def cmd_party(cfg, args):
    a = args.args
    if not a or a[0] == "list":
        con = db.connect(db_path(cfg, make=False))
        try:
            for r in people.rules(con):
                print(f"  {r['pattern']:40} {r['kind']:10} {r['label']}")
        finally:
            con.close()
        return 0
    if a[0] != "set" or len(a) < 3:
        print("party list | party set casey@supplier.example vendor \"Example Supply\" | "
              "party set @supplier.example vendor | party set PATTERN clear")
        return 2
    con = db.connect(db_path(cfg), write=True)
    try:
        p = people.set_rule(con, a[1], a[2], " ".join(a[3:]))
        con.commit()
    except ValueError as e:
        print(f"party set PATTERN KIND [LABEL]: {e}")
        return 2
    finally:
        con.close()
    ingest.finalize(db_path(cfg), settings(cfg))
    print(f"{p}: {a[2]}. People worked out again.")
    return 0


def _emails(values):
    out = set()
    for v in values:
        out |= {e.strip().casefold() for e in re.split(r"[;,\s]+", str(v or "")) if "@" in e}
    return out


def customer_addresses(cfg):
    """(addresses, what they were read from): the email addresses of the business's customers, from the files the charts
    are made of: the customer list named in the hub's settings (any CSV with an email column) and the billing export in
    the import folder. They stay on this computer; the index keeps the addresses and nothing else of them."""
    found, read = set(), []
    listed = Path(str(cfg.get("customer_list") or "")).expanduser()
    if cfg.get("customer_list") and listed.is_file():
        with open(listed, newline="", encoding="utf-8-sig", errors="replace") as f:
            reader = csv.DictReader(f)
            cols = [c for c in reader.fieldnames or [] if re.sub(r"[^a-z]", "", str(c).casefold()) in (
                "email", "emailaddress", "clientemail", "customeremail")]
            if cols:
                found |= _emails(row.get(c) for row in reader for c in cols)
                read.append(listed.name)
    from .. import importer
    mod = importer.adapter(cfg["adapter"])
    if hasattr(mod, "read_rows"):
        rows = mod.read_rows(cfg["import_dir"])
        if len(rows) and "email" in rows:
            found |= _emails(set(rows["email"]))
            read.append("the billing export")
    return found, read


def cmd_link_customers(cfg, args):
    """Everyone on the customer list (the files the charts are made of) becomes kind 'customer'."""
    try:
        emails, read = customer_addresses(cfg)
    except Exception as e:                           # noqa: BLE001 -- a folder or a file that can't be read
        print(f"Couldn't read the customer list ({type(e).__name__}).")
        return 1
    if not emails:
        print("No email address was found" + (f" in {' and '.join(read)}" if read else "") + ". The hub reads them "
              "from the billing export in its import folder, and from the CSV named as customer_list in its settings.")
        return 1
    con = db.connect(db_path(cfg), write=True)
    try:
        people.link_customers(con, emails)
        con.commit()
    finally:
        con.close()
    ingest.finalize(db_path(cfg), settings(cfg))
    con = db.connect(db_path(cfg))
    try:
        n = con.execute("SELECT COUNT(*) FROM people WHERE kind = 'customer'").fetchone()[0]
    finally:
        con.close()
    print(f"Customer list: {len(emails):,} addresses. In this mailbox and now marked as customers: {n:,}.")
    return 0


def _index(cfg):
    """The index to work on; NoArchive when nothing was imported yet."""
    if not db_path(cfg, make=False).exists():
        raise db.NoArchive
    return db_path(cfg)


def cmd_finalize(cfg, args):
    fin = ingest.finalize(_index(cfg), settings(cfg), say=print)
    print(f"Worked out again: {fin['messages']:,} messages.")
    return 0


def cmd_style(cfg, args):
    con = db.connect(_index(cfg), write=True)
    try:
        st = style.build(con)
    finally:
        con.close()
    print(f"{st['messages']:,} sent messages read.")
    for label, key in (("Phrases", "phrases"), ("Opens with", "greetings"), ("Signs off", "sign_offs")):
        print(f"{label}:")
        for p in st[key][:15]:
            print(_safe(f"  {p['messages']:>6,}  {p.get('phrase') or p.get('text')}"))
    return 0


def _hit_line(h):
    who = h["from"]["name"] or h["from"]["addr"]
    clip = " [+%d file%s]" % (h["attachments"], "" if h["attachments"] == 1 else "s") if h["attachments"] else ""
    return _safe(f"  #{h['id']:<8} {(h['date'] or '          ')[:10]}  {who[:28]:28}  {h['subject'][:60]}{clip}\n"
                 f"             {h['snippet'][:150]}")


def cmd_search(cfg, args):
    r = archive_mod.Archive(cfg).search({"q": " ".join(args.args), "limit": args.limit or 15})
    print(f"{r['total']:,}{'+' if r['capped'] else ''} conversations"
          + (" (matched any of the words)" if r["matched"] == "any" else ""))
    for h in r["hits"]:
        print(_hit_line(h))
    return 0


def _lm(cfg):
    from .. import config
    from ..llm import ModelServer
    return ModelServer(cfg["lmstudio"], config.lmstudio_token(cfg))


def _ask_print(arc, question, model=True):
    r = arc.ask(question, user="here", model=model)
    if r["state"] == "writing":
        print("(found the emails; the model is writing ...)", flush=True)
    while r["state"] == "writing":
        time.sleep(0.5)
        got = arc.answer(r["job"], "here")
        if got["state"] != "writing":
            r.update(got)
            if got["state"] != "done":
                r.update(state="list", answered_by="list")
    print("Read as: " + _safe("; ".join(r["read_as"]) or "(nothing)"))
    if r.get("answer"):
        print("\n" + _safe(r["answer"]) + "\n")
        if r.get("uncited"):
            print("  (This answer doesn't point at an email. Check it against the list.)")
        if r.get("unverified"):
            print(_safe("  (Not found in the emails shown: " + ", ".join(r["unverified"]) + ")"))
    elif r["state"] == "list":
        print("\n(" + ("The model didn't answer; these" if model else "These") + " are the closest emails.)\n")
    if r.get("table"):
        t = r["table"]
        print(t["title"])
        for row in t["rows"][:20]:
            print(_safe("  " + " | ".join(str(c) for c in row)))
    for h in r["sources"]:
        print(f"[{h['n']}]" + _hit_line(h)[2:])
    return 0


def cmd_ask(cfg, args):
    arc = archive_mod.Archive(cfg, None if args.no_model else _lm(cfg))
    return _ask_print(arc, " ".join(args.args), model=not args.no_model)


def cmd_chat(cfg, args):
    """Questions typed at the hub computer, one after another, until `quit`."""
    arc = archive_mod.Archive(cfg, None if args.no_model else _lm(cfg))
    s = arc.status()
    if s["state"] in ("off", "empty"):
        return cmd_status(cfg, args)
    print(f"Mail archive: {s['messages']:,} messages, {s['first']} to {s['last']}. Ask in plain words, or search with "
          "from:  to:  year:  has:attachment.\n  open 123 = read message #123    quit = leave")
    while True:
        try:
            q = input("\nAsk > ").strip()
        except (EOFError, KeyboardInterrupt):
            print()
            return 0
        if not q:
            continue
        if q.casefold() in ("quit", "exit", "q", "bye"):
            return 0
        m = re.fullmatch(r"open\s+#?(\d+)", q, re.I)
        try:
            if m:
                _show(arc, m.group(1))
            else:
                _ask_print(arc, q, model=not args.no_model)
        except archive_mod.MailError as e:
            print(_why(e))


def _show(arc, mid):
    m = arc.message(mid)
    print(_safe(f"#{m['id']}  {m['date']}  [{m['direction']}]\n"
                f"From: {m['from']['name']} <{m['from']['addr']}> ({m['from']['kind']})"))
    print(_safe("To: " + ", ".join(f"{r['name']} <{r['addr']}>" if r["name"] else r["addr"] for r in m["recipients"])))
    print(_safe(f"Subject: {m['subject']}"))
    for a in m["attachment_list"]:
        if not a["inline"]:
            print(_safe(f"Attachment #{a['id']}: {a['filename']} ({a['mime']}, {a['size']:,} bytes, "
                        f"text: {a['text_state']})"))
    print("\n" + _safe(m["body"]))


def cmd_show(cfg, args):
    _show(archive_mod.Archive(cfg), args.args[0].lstrip("#") if args.args else 0)
    return 0


def _file_name(name):
    """An attachment's own name made safe for this disk: one name, no folders, no control codes, its ending kept."""
    name = re.sub(r"[/\\:\n\t]", "_", _safe(name)).strip(". ") or "attachment"
    stem, dot, ext = name.rpartition(".")
    while len(name.encode()) > 150:                  # a file name is at most 255 bytes
        stem = stem[:-1] if stem else ""
        name = (stem + dot + ext) if stem else ext[-30:]
        if not stem:
            break
    return name


def cmd_export(cfg, args):
    arc = archive_mod.Archive(cfg)
    if args.attachment:
        name, _, data = arc.attachment_bytes(args.attachment)
        file = f"{args.attachment}-{_file_name(name)}"
    else:
        mid = args.args[0].lstrip("#") if args.args else ""
        mid = int(mid) if mid.isdigit() else 0
        data = arc.raw(mid)
        file = f"message-{mid}.eml"
    out = Path(args.to).expanduser() if args.to else folder_of(cfg) / "exports"
    out.mkdir(parents=True, exist_ok=True)
    _write_private(out / file, data)
    print(f"Written: {out / file} ({len(data):,} bytes)")
    return 0


def cmd_check(cfg, args):
    """Read a sample of messages back out of the mailbox file and compare them with the index."""
    con = db.connect(db_path(cfg, make=False))
    try:
        bad = 0
        for s in con.execute("SELECT * FROM sources"):
            p = Path(s["path"])
            if not p.exists():
                print(f"MISSING: {p}")
                bad += 1
            elif p.stat().st_size != s["size"]:
                print(f"CHANGED SIZE: {p.name} (was {s['size']:,}, is {p.stat().st_size:,})")
                bad += 1
        n = con.execute("SELECT COUNT(*) FROM messages WHERE junk < 2").fetchone()[0]
        ok = tried = 0
        for r in con.execute("SELECT m.offset, m.length, m.dedupe, s.path FROM messages m JOIN sources s "
                             "ON s.id = m.source_id WHERE m.junk < 2 AND m.id % ? = 0 LIMIT 400", (max(1, n // 200),)):
            tried += 1
            try:
                from_line, raw = ingest.raw_message(r["path"], r["offset"], r["length"], with_from=True)
                ok += parse.parse_message(raw, from_line)["dedupe"] == r["dedupe"]
            except (OSError, ValueError):
                pass
        print(f"{ok:,} of {tried:,} sampled messages read back from the mailbox file match the index.")
        return 0 if ok == tried and not bad else 1
    finally:
        con.close()


COMMANDS = {"on": cmd_switch, "off": cmd_switch, "import": cmd_import, "status": cmd_status, "readers": cmd_readers,
            "owner": cmd_owner, "party": cmd_party, "link-customers": cmd_link_customers, "finalize": cmd_finalize,
            "style": cmd_style, "search": cmd_search, "ask": cmd_ask, "chat": cmd_chat, "show": cmd_show,
            "export": cmd_export, "check": cmd_check}


def run(cfg, args):
    writes = args.action in ("owner", "link-customers", "finalize", "style") or (
        args.action == "party" and args.args and args.args[0] != "list")
    try:
        if writes:                                   # never while an import is running: one would wait on the other
            with _Lock(folder_of(cfg)):
                return COMMANDS[args.action](cfg, args)
        return COMMANDS[args.action](cfg, args)
    except archive_mod.MailError as e:
        print(_why(e))
        return 1
    except db.NoArchive:
        print(MESSAGES["mail_empty"])
        return 1
    except sqlite3.Error as e:                       # another command has it, the disk is full, no full-text engine
        print(f"The index couldn't be used ({type(e).__name__}: {str(e)[:80]}).")
        return 1
    except BrokenPipeError:
        return 0
