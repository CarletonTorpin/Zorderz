"""Reading the mailbox file into the index.

A mailbox is exported as one .mbox file (Google Takeout writes "All mail Including Spam and Trash.mbox"; most mail
programs can write one), which can be tens of gigabytes. This reads it once, front to back, one message in memory at a
time, and can be stopped and started again: every 400 messages the index and the place reached in the file are saved
together, so a second run carries on from there and never doubles a message. The same message arriving again (the same
Message-ID and the same content, from a second export or a per-folder file) is counted as a duplicate and skipped.
A mailbox exported as one .eml file per message is first written into one .mbox (bundle()), then read the same way.

The file itself is never written to. Each indexed message remembers its place in it (offset, length), which is how an
attachment or the original is read back later.
"""
import email
import email.policy
import hashlib
import os
import re
import shutil
import sqlite3
import time
from pathlib import Path

from . import attach, db, parse, people, texts

BATCH = 400
FROM_LINE = re.compile(rb"^From \S+\s+(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+"
                       rb"(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)"
                       rb"\s+\d{1,2}\s+\d{1,2}:\d{2}(?::\d{2})?\s+(?:(?:[+-]\d{4}|[A-Z]{2,5})\s+)?\d{4}")
_ESCAPED_FROM = re.compile(rb"^>+From ")

# Mail services anyone can have an address at: such a domain never makes the people there the business's own. The
# setting mail.public_domains adds more (a regional internet provider); a subdomain of any of them counts too.
PUBLIC_DOMAINS = frozenset("""
126.com 163.com aim.com aol.com att.net bell.net bellsouth.net bigpond.com bigpond.net.au btinternet.com charter.net
comcast.net cox.net earthlink.net fastmail.com free.fr freenet.de gmail.com googlemail.com hey.com icloud.com juno.com
laposte.net libero.it mac.com mail.com mail.ru me.com mindspring.com msn.com netzero.net ntlworld.com optonline.net
optusnet.com.au orange.fr pm.me proton.me protonmail.com qq.com roadrunner.com rocketmail.com rogers.com rr.com
sbcglobal.net shaw.ca sky.com spectrum.net sympatico.ca t-online.de talktalk.net telus.net tiscali.it tuta.com
tutanota.com verizon.net virginmedia.com wanadoo.fr web.de windstream.net xtra.co.nz yandex.com yandex.ru ymail.com
zoho.com
""".split())
_PUBLIC_EVERYWHERE = re.compile(r"(?:gmx|hotmail|live|outlook|yahoo)\.(?:[a-z]{2,3}|com?\.[a-z]{2})")   # yahoo.co.uk


class ImportError_(Exception):
    """A plain reason the import can't run (said to the person at the hub computer)."""


def iter_mbox(path, start=0):
    """(offset of the From line, the message's length in the file, the From line, the message's bytes) for each message
    from byte `start`, which must be 0 or the offset of a From line. Lines escaped as '>From ' are given back as
    'From '; offset and length are always the FILE's (the escaping is one byte the message doesn't have)."""
    with open(path, "rb") as f:
        f.seek(start)
        pos, off, from_line, buf = start, start, None, []
        prev_blank = True
        for line in f:
            size = len(line)
            # Takeout escapes every body line that starts with "From ", so a line of exactly its shape is a new message
            # even when the one before it didn't end with a blank line; read any other way, that message would swallow
            # the next one, uncounted
            if line.startswith(b"From ") and FROM_LINE.match(line) and (prev_blank or parse.TAKEOUT_FROM.match(line)):
                if from_line is not None:
                    yield off, pos - off, from_line, b"".join(buf)
                off, from_line, buf = pos, line, []
            elif from_line is not None:
                if line.startswith(b">") and _ESCAPED_FROM.match(line):
                    line = line[1:]
                buf.append(line)
            prev_blank = line in (b"\n", b"\r\n")
            pos += size
        if from_line is not None:
            yield off, pos - off, from_line, b"".join(buf)


def raw_message(path, offset, length, with_from=False):
    """The message at (offset, length) as it was indexed: its bytes without the mailbox's From line (with_from: the
    From line too, as (from_line, bytes))."""
    with open(path, "rb") as f:
        f.seek(offset)
        blob = f.read(length)
    first, _, rest = blob.partition(b"\n")
    if not FROM_LINE.match(first):
        raise ValueError("the mailbox file no longer has a message at that place")
    # lines end at \n and nowhere else, exactly as the import read them (a bare \r inside an 8-bit attachment is data)
    raw = b"\n".join(line[1:] if line.startswith(b">") and _ESCAPED_FROM.match(line) else line
                     for line in rest.split(b"\n"))
    return (first + b"\n", raw) if with_from else raw


def _head(path):
    """A fingerprint of the file's first megabyte: enough to tell "the same file, further along" from "a different file
    under the same name"."""
    with open(path, "rb") as f:
        return hashlib.sha256(f.read(1024 * 1024)).hexdigest()[:16]


def _boxed(path):
    """Is this the file inside a mailbox exported as a folder ("Inbox.mbox/mbox", as some mail programs do)?"""
    return path.name == "mbox" and path.parent.suffix.lower() == ".mbox"


def find_mboxes(target):
    """The mailbox files at `target`: the file itself, or every one in the folder and the folders in it."""
    target = Path(target)
    if target.is_file():
        return [] if _single(target) else [target]
    if target.is_dir():
        return sorted(p for p in target.rglob("*") if p.is_file() and not p.name.startswith("._")
                      and (p.suffix.lower() == ".mbox" or _boxed(p)))
    raise ImportError_(f"Nothing at {target}.")


def _single(path):
    return path.suffix.lower() == ".eml" and not path.name.startswith("._")


def find_messages(target):
    """The single messages (.eml) at `target`: the file itself, or every one in the folder and the folders in it."""
    target = Path(target)
    return sorted(p for p in ([target] if target.is_file() else target.rglob("*")) if _single(p) and p.is_file())


def bundle(files, dest):
    """One mailbox file at `dest` from single messages (.eml), one at a time; the .eml files stay as they are. Every
    line a mailbox would take for the start of a message is escaped, so each message reads back as it was."""
    with open(dest, "wb") as out:
        os.chmod(dest, 0o600)
        for p in files:
            raw = p.read_bytes()
            _, date, _, _ = parse.message_date(email.message_from_bytes(raw[:200_000], policy=email.policy.compat32))
            at = time.strptime(date, "%Y-%m-%dT%H:%M:%SZ") if date else time.gmtime(p.stat().st_mtime)
            out.write(b"From message@file " + time.asctime(at).encode() + b"\n")
            out.write(re.sub(rb"(?m)^(>*From )", rb">\1", raw))
            out.write(b"\n" if raw.endswith(b"\n") else b"\n\n")
    return dest


def place(path, source_dir, how):
    """Where the mailbox file will live: `leave` it where it is, `move` it into the archive's source/ folder (a rename
    on the same disk: instant, no second copy), or `copy` it there."""
    path, source_dir = Path(path).resolve(), Path(source_dir).resolve()
    if how == "leave" or source_dir in path.parents:
        return path
    dest = source_dir / (path.parent.name if _boxed(path) else path.name)
    if dest.exists():
        if dest.stat().st_size == path.stat().st_size and _head(dest) == _head(path):
            return dest                           # already there (a second run): use that one
        raise ImportError_(f"{dest.name} is already in the archive's source folder and is a different file. "
                           "Rename the new one first.")
    if how == "move":
        try:
            os.rename(path, dest)                 # same disk: instant
        except OSError:
            raise ImportError_("The file is on another disk, so it can't be moved without copying. Run again with "
                               "--copy (needs the file's size in free space) or --leave.") from None
    elif how == "copy":
        free = shutil.disk_usage(source_dir).free
        if free < path.stat().st_size * 1.05:
            raise ImportError_(f"Not enough free space to copy it ({free // 2**30} GB free). Use --move or --leave.")
        shutil.copy2(path, dest)
    else:
        raise ImportError_("how must be leave, move or copy")
    try:
        os.chmod(dest, 0o600)
    except OSError:
        pass
    return dest


def _insert(con, source_id, off, length, rec, read=attach.text_of):
    """One parsed message into the index. `read` is how an attachment's text is read (None: listed, not read)."""
    row = {"source_id": source_id, "offset": off, "length": length,
           **{k: rec[k] for k in ("msgid", "dedupe", "thread", "in_reply_to", "ts", "date_utc", "date_local",
                                  "from_addr", "from_name", "subject", "subject_norm", "labels", "lab_sent", "junk",
                                  "draft", "chat", "automated", "n_to", "n_att", "words", "body", "own", "who",
                                  "files", "flags")}}
    cur = con.execute(f"INSERT OR IGNORE INTO messages({', '.join(row)}) VALUES ({', '.join('?' * len(row))})",
                      list(row.values()))
    if cur.rowcount == 0:
        return None
    mid = cur.lastrowid
    con.execute("INSERT INTO msg_fts(rowid, subject, own, body, who, files) VALUES (?,?,?,?,?,?)",
                (mid, rec["subject"], rec["own"], rec["body"], rec["who"], rec["files"]))
    if rec["recipients"]:
        con.executemany("INSERT INTO recipients(message_id, addr, name, role) VALUES (?,?,?,?)",
                        [(mid, a, n, r) for a, n, r in rec["recipients"]])
    for a in rec["attachments"]:
        if a["inline"] or read is None:
            text, state = "", ("image" if a["inline"] else "not_read")
        else:
            text, state = read(a["filename"], a["mime"], a["data"])
        c = con.execute("INSERT INTO attachments(message_id, part, filename, mime, size, sha256, inline, text, "
                        "text_state) VALUES (?,?,?,?,?,?,?,?,?)",
                        (mid, a["part"], a["filename"], a["mime"], a["size"], a["sha256"], a["inline"], text, state))
        if not a["inline"]:
            con.execute("INSERT INTO att_fts(rowid, filename, text) VALUES (?,?,?)", (c.lastrowid, a["filename"], text))
    return mid


def import_file(dbfile, path, say=print, read_attachments=True, limit=None, every=5000, should_stop=None, labels=None):
    """Index one mailbox file. Returns {seen, added, duplicates, failed, finished, resumed_from}. Safe to stop and run
    again. `limit` stops after that many messages (a trial run), leaving the place saved. `labels` is what the mail
    service calls its folders (parse.label_names())."""
    path = Path(path).resolve()
    size = path.stat().st_size
    if size == 0:
        raise ImportError_(f"{path.name} is empty.")
    with open(path, "rb") as f:
        first = f.readline(4096)
    if not FROM_LINE.match(first):
        raise ImportError_(f"{path.name} doesn't start like a mailbox file (no 'From ' line). Is it still zipped?")
    head = _head(path)
    con = db.connect(dbfile, write=True)
    try:
        row = con.execute("SELECT * FROM sources WHERE path = ?", (str(path),)).fetchone()
        if row is not None and row["head"] != head:
            raise ImportError_(f"{path.name} was imported before from a different file with this name. Give the new "
                               "file its own name.")
        if row is None:
            con.execute("INSERT INTO sources(path, size, head, started) VALUES (?,?,?,?)",
                        (str(path), size, head, db.now_iso()))
            con.commit()
            row = con.execute("SELECT * FROM sources WHERE path = ?", (str(path),)).fetchone()
        sid, start = row["id"], int(row["imported_to"] or 0)
        if start > size:
            raise ImportError_(f"{path.name} is shorter than when it was imported. Put the full file back.")
        if row["finished"] and start >= size:
            return {"seen": row["seen"], "added": 0, "duplicates": 0, "failed": 0, "finished": True,
                    "resumed_from": start, "already": True}
        con.execute("UPDATE sources SET size = ?, finished = NULL WHERE id = ?", (size, sid))
        tot = {"seen": 0, "added": 0, "duplicates": 0, "failed": 0}
        bat = dict(tot)
        t0 = last = time.time()
        stopped = False
        db.set_meta(con, "needs_finalize", True)      # until finalize() has run, the archive answers nothing
        con.commit()
        con.execute("BEGIN")                           # the index and the place reached are saved together or not at all

        def save(upto, finished=None):
            con.execute("UPDATE sources SET imported_to = ?, seen = seen + ?, added = added + ?, duplicates = "
                        "duplicates + ?, failed = failed + ?, finished = ? WHERE id = ?",
                        (upto, bat["seen"], bat["added"], bat["duplicates"], bat["failed"], finished, sid))
            con.commit()
            con.execute("BEGIN")
            for k in bat:
                tot[k] += bat[k]
                bat[k] = 0

        reader = attach.Reader() if read_attachments else None
        try:
            for off, length, from_line, raw in iter_mbox(path, start):
                bat["seen"] += 1
                try:
                    rec = parse.parse_message(raw, from_line, labels)
                except Exception:
                    rec = None
                # Only a message that can't be PARSED is "unreadable". A database error (the index busy with another
                # command, a full disk) is not the message's fault: it stops the import where it is, nothing half
                # written, and the next run carries on from the last save.
                con.execute("SAVEPOINT one")
                try:
                    mid = _insert(con, sid, off, length, rec, reader) if rec is not None else None
                except sqlite3.Error as e:
                    con.rollback()
                    raise ImportError_(f"The index couldn't be written ({type(e).__name__}: {str(e)[:80]}). Nothing "
                                       "was lost: run the import again to carry on.") from None
                except Exception:
                    con.execute("ROLLBACK TO one")
                    rec = None
                if rec is None:
                    # counted, never silent: the message keeps its place in the index as "unreadable", so the totals
                    # add up and it can be read out of the file by hand
                    con.execute("INSERT OR IGNORE INTO messages(source_id, offset, length, dedupe, junk, flags, "
                                "subject, body, own, who, files) VALUES (?,?,?,?, 2, 'unreadable', '', '', '', '', '')",
                                (sid, off, length, f"x:{sid}:{off}"))
                    bat["failed"] += 1
                else:
                    bat["added" if mid is not None else "duplicates"] += 1
                con.execute("RELEASE one")
                n = tot["seen"] + bat["seen"]
                if bat["seen"] >= BATCH:
                    save(off + length)
                    if say and (n % every == 0 or time.time() - last > 30):
                        last = time.time()
                        say(f"  {n:,} messages read ({100.0 * (off + length) / size:.0f}% of the file, "
                            f"{n / max(1e-6, time.time() - t0):.0f} a second)")
                    if should_stop is not None and should_stop():
                        stopped = True
                        break
                if limit and n >= limit:
                    save(off + length)
                    stopped = True
                    break
            if not stopped:
                save(size, db.now_iso())
            con.rollback()                             # the empty transaction save() opened
        finally:
            if reader is not None:
                reader.close()
        out = dict(tot, finished=not stopped, resumed_from=start, already=False)
        if reader is not None and reader.timeouts:
            out["attachment_timeouts"] = reader.timeouts
        return out
    finally:
        con.close()


# ------------------------------------------------------------------------------------------------------ finalize
def infer_owner(con):
    """The mailbox's own addresses, from the messages the mail service labelled Sent: every sender with at least 5% of
    them (and 3 messages). [] when nothing was labelled Sent."""
    rows = con.execute("SELECT from_addr, COUNT(*) n FROM messages WHERE lab_sent = 1 AND from_addr != '' "
                       "GROUP BY from_addr ORDER BY n DESC LIMIT 20").fetchall()
    total = sum(r["n"] for r in rows)
    if not total:
        return []
    return [r["from_addr"] for r in rows if r["n"] >= 3 and r["n"] >= 0.05 * total] or [rows[0]["from_addr"]]


def is_public(domain, more=()):
    """Is this a mail service anyone can have an address at?"""
    d = str(domain or "").strip().casefold().lstrip("@")
    known = PUBLIC_DOMAINS | {str(x).strip().casefold().lstrip("@") for x in more if str(x).strip()}
    parts = d.split(".")
    return any(".".join(parts[i:]) in known or _PUBLIC_EVERYWHERE.fullmatch(".".join(parts[i:]))
               for i in range(len(parts) - 1))


def finalize(dbfile, settings, say=None):
    """After an import (or a change of settings): whose mailbox it is, which way each message went, the threads, the
    people. Everything here can be worked out again from the messages, so it is safe to run at any time."""
    con = db.connect(dbfile, write=True)
    try:
        owners = list(dict.fromkeys(a.casefold() for a in texts(settings.get("owner_addresses"))
                                    if re.fullmatch(r"[^@\s]+@[^@\s]+", a)))
        source = "settings"
        if not owners:
            owners, source = infer_owner(con), "sent_label"
        db.set_meta(con, "owner_addresses", owners)
        db.set_meta(con, "owner_source", source if owners else "unknown")
        domains = [d.casefold().lstrip("@") for d in texts(settings.get("company_domains"))]
        if not domains and owners:
            # the owner's MAIN address only (the first: the most used), and never a public mail service: an older
            # personal address at an internet provider would otherwise make every customer there a coworker
            main = owners[0].split("@")[1]
            domains = [] if is_public(main, texts(settings.get("public_domains"))) else [main]
        names = con.execute("SELECT from_name n, COUNT(*) c FROM messages WHERE from_name != '' AND from_addr IN (%s) "
                            "GROUP BY from_name ORDER BY c DESC LIMIT 1" % ",".join("?" * len(owners)),
                            owners).fetchone() if owners else None
        db.set_meta(con, "owner_name_seen", names["n"] if names else "")
        db.set_meta(con, "company_domains", domains)
        # Which way a message went. A mailbox with labels says so itself (Sent), and that is the only thing believed: a
        # From line is whatever its sender typed, so mail that merely CLAIMS to be from the owner (a website form, a
        # forger) is received mail and never counts as the owner's own words. Only a mailbox with no Sent labels at all
        # falls back to the owner's addresses.
        labelled = con.execute("SELECT 1 FROM messages WHERE lab_sent = 1 LIMIT 1").fetchone() is not None
        if labelled or not owners:
            is_sent, args = "lab_sent = 1", []
        else:
            is_sent, args = "from_addr IN (%s)" % ",".join("?" * len(owners)), list(owners)
        db.set_meta(con, "sent_by", "label" if labelled else ("address" if owners else "unknown"))
        # only the rows whose direction is wrong are written (a row carries its whole text)
        turned = con.execute(f"UPDATE messages SET direction = 'sent' WHERE direction != 'sent' AND {is_sent}",
                             args).rowcount
        turned += con.execute(f"UPDATE messages SET direction = 'received' WHERE direction != 'received' "
                              f"AND NOT ({is_sent})", args).rowcount
        # threads: a message whose thread points at another message's id takes that message's thread (the mail service's
        # own thread ids need nothing). Two passes settle a reply to a reply.
        for _ in range(2):
            con.execute("""UPDATE messages SET thread = (
                               SELECT p.thread FROM messages p WHERE p.msgid = substr(messages.thread, 3) AND p.msgid != ''
                               LIMIT 1)
                           WHERE thread LIKE 'r:%' AND EXISTS (
                               SELECT 1 FROM messages p WHERE p.msgid = substr(messages.thread, 3) AND p.msgid != ''
                               AND p.thread != messages.thread)""")
        people.rebuild(con, owners, domains)
        row = con.execute("SELECT COUNT(*) n, MIN(ts) a, MAX(ts) b FROM messages WHERE junk = 0").fetchone()
        if turned or db.get_meta(con, "needs_finalize", True):
            db.set_meta(con, "style", None)                   # other sent mail than before: counted again when asked for
        db.set_meta(con, "finalized", db.now_iso())
        db.set_meta(con, "needs_finalize", False)
        db.set_meta(con, "messages", row["n"])
        con.commit()
        try:
            con.execute("PRAGMA wal_checkpoint(TRUNCATE)")
        except sqlite3.Error:
            pass
        if say:
            say(f"  whose mailbox: {', '.join(owners) if owners else 'not known yet (set mail.owner_addresses)'}")
        return {"owners": owners, "owner_source": source, "company_domains": domains, "messages": row["n"]}
    finally:
        con.close()
