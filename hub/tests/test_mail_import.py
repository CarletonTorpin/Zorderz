"""The mail archive: reading a mailbox file into the index (mail/ingest.py, parse.py, attach.py, people.py)."""
import base64
import contextlib
import email
import hashlib
import os
import shutil
import sqlite3
import stat
import subprocess
import sys
import tempfile
import time
import unittest
import zipfile
from pathlib import Path

import _env
import mail_fixture as F
from zorderz_hub.mail import archive as A
from zorderz_hub.mail import attach, db, ingest, parse, people, search, stats, style


def setUpModule():
    global M
    M = F.made()


def scratch(name="work"):
    return Path(tempfile.mkdtemp(prefix=f"mail-{name}-", dir=_env.BASE))


def box(folder, *messages, name="box.mbox"):
    p = folder / name
    p.write_bytes(b"".join(messages))
    return p


def reading(path):
    return contextlib.closing(db.connect(path))


def one(sql, *args):
    with M.con() as c:
        return c.execute(sql, args).fetchone()


def archive(folder):
    """The archive in `folder`, turned on."""
    return A.Archive({"mail": {"dir": str(folder), "mode": "on"}})


class ImportTest(unittest.TestCase):
    def test_counts(self):
        got, want = M.imported, M.facts["written"]
        self.assertEqual((got["seen"], got["duplicates"], got["added"], got["failed"], got["finished"]),
                         (want, 1, want - 1, 0, True))
        self.assertEqual(one("SELECT COUNT(*) n FROM messages")["n"], want - 1)

    def test_the_mailbox_file_is_never_changed(self):
        self.assertEqual(hashlib.sha256(M.mbox.read_bytes()).hexdigest(), M.sha)

    def test_a_second_run_does_nothing(self):
        r = ingest.import_file(M.db, M.mbox, say=None)
        self.assertEqual((r["already"], r["added"]), (True, 0))
        self.assertEqual(one("SELECT COUNT(*) n FROM messages")["n"], M.facts["unique"])

    def test_stopped_and_started_gives_the_same_index(self):
        d = scratch() / "mail.sqlite"
        before, ingest.BATCH = ingest.BATCH, 4
        self.addCleanup(setattr, ingest, "BATCH", before)
        r1 = ingest.import_file(d, M.mbox, say=None, limit=10)
        self.assertEqual((r1["finished"], r1["seen"]), (False, 10))
        calls = []
        r2 = ingest.import_file(d, M.mbox, say=None, should_stop=lambda: calls.append(1) or len(calls) == 3)
        self.assertFalse(r2["finished"])
        r3 = ingest.import_file(d, M.mbox, say=None)
        self.assertTrue(r3["finished"])
        self.assertEqual(sum(r["seen"] for r in (r1, r2, r3)), M.facts["written"])
        self.assertEqual(sum(r["duplicates"] for r in (r1, r2, r3)), 1)
        q = "SELECT dedupe, offset, length, subject, own FROM messages ORDER BY offset"
        with reading(d) as c, M.con() as whole:
            self.assertEqual([tuple(x) for x in c.execute(q)], [tuple(x) for x in whole.execute(q)])
            src = c.execute("SELECT seen, added, duplicates, failed, finished FROM sources").fetchone()
        self.assertEqual(tuple(src)[:4], (M.facts["written"], M.facts["unique"], 1, 0))
        self.assertTrue(src["finished"])

    def test_a_line_that_looks_like_a_new_message_inside_one_is_not_one(self):
        body = one("SELECT body FROM messages WHERE msgid = 'm20@home.example'")["body"]
        self.assertIn("From casey@supply.example Mon Jun 10 10:00:00 2019", body)
        self.assertTrue(body.endswith("Riley"))

    def test_an_escaped_line_reads_as_it_was_written(self):
        r = one("SELECT body, flags, date_utc FROM messages WHERE subject = 'Old note'")
        self.assertIn("\nFrom the window you can see the new shelf.", r["body"])
        self.assertNotIn(">From", r["body"])
        self.assertEqual(set(r["flags"].split(",")), {"date_from_file", "no_message_id"})
        self.assertEqual(r["date_utc"], "2018-02-02T18:00:00Z")

    def test_an_unknown_charset_still_reads(self):
        self.assertIn("Café corner measurements are 11 x 11.",
                      one("SELECT body FROM messages WHERE msgid = 'm20@home.example'")["body"])

    def test_html_only(self):
        r = one("SELECT body, own, flags, subject FROM messages WHERE msgid = 'm16@mail.example'")
        self.assertEqual((r["flags"], r["subject"]), ("html_only", "Lamp remote – café corner"))
        self.assertIn("The remote of the reading lamp stopped working after the storm.", r["body"])
        self.assertIn("> You said the warranty covers the remote.", r["body"])
        self.assertNotIn("steal", r["body"])
        self.assertNotIn("warranty", r["own"])                      # the quoted block isn't the writer's own words
        self.assertEqual(one("SELECT body FROM messages WHERE msgid = 'm10@promo.example'")["body"],
                         "Half off every clamp this weekend.")

    def test_own_words_leave_out_the_quoted_reply(self):
        r = one("SELECT own, body FROM messages WHERE msgid = 'm2@shop.example'")
        self.assertIn("comes to $1,111 delivered", r["own"])
        self.assertIn("could you quote a foldaway", r["body"])
        self.assertNotIn("could you quote", r["own"])
        self.assertNotIn("wrote:", r["own"])
        self.assertEqual(one("SELECT own FROM messages WHERE msgid = 'm7@supply.example'")["own"],
                         "Yes, last week's order ships under the old terms.\nCasey")

    @unittest.skipUnless(__import__("importlib.util").util.find_spec("pypdf"), "pypdf is not installed")
    def test_a_pdf_is_read(self):
        a = one("SELECT text, text_state FROM attachments WHERE filename = 'Example price list 2019.pdf'")
        self.assertEqual(a["text_state"], "ok")
        self.assertIn("Freight is prepaid on orders over $999", a["text"])

    def test_attachments_are_read_and_the_logo_is_not_one(self):
        with M.con() as c:
            atts = {r["filename"]: r for r in c.execute("SELECT * FROM attachments")}
        self.assertIn("Confirm the door code with the customer before arrival", atts["Delivery checklist.docx"]["text"])
        self.assertIn("The outdoor finish must be a clear matte varnish.", atts["attached message.eml"]["text"])
        self.assertEqual(atts["order-1111.xlsx"]["text"], "Sheets: Order\nOak board 12x24\nHinge set 111")
        self.assertEqual((atts["photos.zip"]["text_state"], atts["photos.zip"]["text"]),
                         ("names", "IMG_0001.jpg\nIMG_0002.jpg"))
        self.assertEqual(atts["notes.txt"]["text"], "Leave the crates at the side door.")
        self.assertEqual((atts["logo.png"]["inline"], atts["logo.png"]["text_state"]), (1, "image"))
        self.assertEqual(one("SELECT n_att FROM messages WHERE msgid = 'm21@shop.example'")["n_att"], 2)
        self.assertEqual(one("SELECT files FROM messages WHERE msgid = 'm22@supply.example'")["files"],
                         "order-1111.xlsx; photos.zip; notes.txt")
        # the forwarded message's text is the attachment's, not the forward's own body
        self.assertNotIn("varnish", one("SELECT body FROM messages WHERE msgid = 'm21@shop.example'")["body"])

    def test_the_original_and_an_attachment_come_back_out_of_the_file(self):
        arc = archive(M.folder)
        raw = arc.raw(one("SELECT id FROM messages WHERE msgid = 'm5@supply.example'")["id"])
        self.assertIn(b"Message-ID: <m5@supply.example>", raw)
        aid = one("SELECT id FROM attachments WHERE filename = 'Example price list 2019.pdf'")["id"]
        self.assertEqual(arc.attachment_bytes(aid),
                         ("Example price list 2019.pdf", "application/pdf", F.tiny_pdf(F.PRICE_LIST)))
        # an escaped body line: the original comes back as it was written
        self.assertIn(b"\nFrom the window", arc.raw(one("SELECT id FROM messages WHERE subject = 'Old note'")["id"]))

    def test_a_missing_or_changed_file_is_said_not_guessed(self):
        d = scratch()
        p = d / "box.mbox"
        shutil.copy(M.mbox, p)
        ingest.import_file(d / "mail.sqlite", p, say=None)
        ingest.finalize(d / "mail.sqlite", {})
        arc = archive(d)
        with reading(d / "mail.sqlite") as c:
            aid = c.execute("SELECT id FROM attachments WHERE filename = 'notes.txt'").fetchone()["id"]
        self.assertEqual(arc.attachment_bytes(aid)[2], b"Leave the crates at the side door.\n")
        p.rename(d / "elsewhere.mbox")
        with self.assertRaises(A.MailError) as e:
            arc.attachment_bytes(aid)
        self.assertEqual(e.exception.code, "mail_source_missing")
        self.assertTrue(arc.status()["source_missing"])
        # a different file under the old name: the place no longer holds that message
        p.write_bytes(b"From 1@xxx Mon Jan 01 00:00:00 +0000 2018\nSubject: other\n\n" + b"x" * 200000)
        with self.assertRaises(A.MailError) as e:
            arc.attachment_bytes(aid)
        self.assertEqual(e.exception.code, "mail_source_missing")
        with self.assertRaises(ingest.ImportError_):
            ingest.import_file(d / "mail.sqlite", p, say=None)            # same name, different file: refused

    def test_an_attachment_changed_in_the_file_is_refused_not_handed_over(self):
        d = scratch()
        p = d / "box.mbox"
        shutil.copy(M.mbox, p)
        ingest.import_file(d / "mail.sqlite", p, say=None)
        ingest.finalize(d / "mail.sqlite", {})
        with reading(d / "mail.sqlite") as c:
            aid = c.execute("SELECT id FROM attachments WHERE filename = 'notes.txt'").fetchone()["id"]
        blob = p.read_bytes()
        was, now = (base64.b64encode(t) for t in (b"Leave the crates at the side door.\n",
                                                  b"Leave the plates at the side door.\n"))
        self.assertEqual((blob.count(was), len(was)), (1, len(now)))
        p.write_bytes(blob.replace(was, now))                             # same length, same place, different words
        with self.assertRaises(A.MailError) as e:
            archive(d).attachment_bytes(aid)
        self.assertEqual(e.exception.code, "mail_source_missing")

    def test_windows_line_ends(self):
        d = scratch()
        p = d / "crlf.mbox"
        p.write_bytes(M.mbox.read_bytes().replace(b"\n", b"\r\n"))
        r = ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual((r["seen"], r["added"], r["duplicates"], r["failed"]),
                         (M.facts["written"], M.facts["unique"], 1, 0))
        ingest.finalize(d / "mail.sqlite", {})
        q = "SELECT dedupe, subject, own, n_att, date_utc FROM messages ORDER BY id"
        with reading(d / "mail.sqlite") as c, M.con() as plain:
            a = [tuple(x) for x in c.execute(q)]
            self.assertEqual(a, [tuple(x) for x in plain.execute(q)])
            text = c.execute("SELECT text FROM attachments WHERE filename LIKE '%.docx'").fetchone()[0]
        self.assertIn("Confirm the door code", text)
        at = 1 + [x[0].startswith("m:m5@supply.example:") for x in a].index(True)
        self.assertIn(b"Message-ID: <m5@supply.example>", archive(d).raw(at))

    def test_two_different_messages_with_one_id_are_both_kept(self):
        d = scratch()
        p = box(d, F.plain(1, "Quote A is $111.", mid="scan@copier.example", subject="quote A"),
                F.plain(2, "Quote B is $222.", mid="scan@copier.example", subject="quote B", frm=F.RILEY),
                F.plain(1, "Quote A is $111.", mid="scan@copier.example", subject="quote A"),   # A again: a duplicate
                F.plain(4, "No id here.", mid=None), F.plain(4, "No id here.", mid=None))
        r = ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual((r["seen"], r["added"], r["duplicates"], r["failed"]), (5, 3, 2, 0))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual([r[0] for r in c.execute("SELECT subject FROM messages ORDER BY id")],
                             ["quote A", "quote B", "Note 4"])

    def test_a_message_with_no_blank_line_after_it_does_not_swallow_the_next(self):
        d = scratch()
        p = box(d, *(F.plain(i, f"body {i}", blank=False) for i in range(1, 6)))
        r = ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual((r["seen"], r["added"]), (5, 5))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual([r[0] for r in c.execute("SELECT body FROM messages ORDER BY id")],
                             [f"body {i}" for i in range(1, 6)])
            sizes = [tuple(r) for r in c.execute("SELECT offset, length FROM messages ORDER BY id")]
        self.assertEqual(sum(n for _, n in sizes), p.stat().st_size)
        self.assertEqual([o for o, _ in sizes], [sum(n for _, n in sizes[:i]) for i in range(5)])

    def test_stopped_in_the_middle_of_a_batch_loses_and_doubles_nothing(self):
        d = scratch()
        p = box(d, *(F.plain(i, f"body {i}") for i in range(1, 31)))
        real, batch, seen = parse.parse_message, ingest.BATCH, []

        def dies_at_17(*a):
            seen.append(1)
            if len(seen) == 17:
                raise KeyboardInterrupt
            return real(*a)
        ingest.BATCH, parse.parse_message = 5, dies_at_17
        self.addCleanup(setattr, ingest, "BATCH", batch)
        try:
            with self.assertRaises(KeyboardInterrupt):
                ingest.import_file(d / "mail.sqlite", p, say=None)
        finally:
            parse.parse_message = real
        q = "SELECT seen, added, duplicates, failed FROM sources"
        with reading(d / "mail.sqlite") as c:                    # what another reader sees: whole batches only
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages").fetchone()[0], 15)
            self.assertEqual(tuple(c.execute(q).fetchone()), (15, 15, 0, 0))
        r = ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual((r["seen"], r["added"], r["duplicates"], r["failed"]), (15, 15, 0, 0))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual(tuple(c.execute(q).fetchone()), (30, 30, 0, 0))
            self.assertEqual([r[0] for r in c.execute("SELECT body FROM messages ORDER BY id")],
                             [f"body {i}" for i in range(1, 31)])
            self.assertEqual(c.execute("SELECT COUNT(*) FROM msg_fts WHERE msg_fts MATCH 'body'").fetchone()[0], 30)

    def test_a_busy_index_stops_the_import_and_blames_no_message(self):
        d = scratch()
        p = box(d, *(F.plain(i, f"body {i}") for i in range(1, 13)))
        real, calls = ingest._insert, []

        def locked_at_7(*a, **k):
            calls.append(1)
            if len(calls) == 7:
                raise sqlite3.OperationalError("database is locked")
            return real(*a, **k)
        ingest._insert = locked_at_7
        try:
            with self.assertRaises(ingest.ImportError_) as e:
                ingest.import_file(d / "mail.sqlite", p, say=None)
        finally:
            ingest._insert = real
        self.assertIn("run the import again", str(e.exception))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages WHERE junk = 2").fetchone()[0], 0)
        r = ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual((r["added"], r["failed"], r["finished"]), (12, 0, True))

    def test_a_lone_carriage_return_inside_an_attachment_comes_back_whole(self):
        d = scratch()
        data = b"col1\rcol2\r>From here\r\nline2\rend"
        p = box(d, b"From 1000000000000000001@xxx Mon Jan 01 00:00:00 +0000 2024\n"
                   b"From: Casey Placeholder <casey@supply.example>\nTo: alex@shop.example\nSubject: old file\n"
                   b"Message-ID: <cr@supply.example>\nMIME-Version: 1.0\n"
                   b"Content-Type: multipart/mixed; boundary=\"b\"\n\n--b\nContent-Type: text/plain\n\nsee attached\n"
                   b"--b\nContent-Type: application/octet-stream\n"
                   b"Content-Disposition: attachment; filename=\"old.dat\"\nContent-Transfer-Encoding: 8bit\n\n"
                   + data + b"\n--b--\n\n")
        ingest.import_file(d / "mail.sqlite", p, say=None)
        ingest.finalize(d / "mail.sqlite", {})
        name, _, got = archive(d).attachment_bytes(1)
        self.assertEqual(name, "old.dat")
        with reading(d / "mail.sqlite") as c:
            self.assertEqual(hashlib.sha256(got).hexdigest(),
                             c.execute("SELECT sha256 FROM attachments").fetchone()[0])

    def test_not_a_mailbox(self):
        d = scratch()
        for name, data in (("zipped.mbox", b"PK\x03\x04 this is a zip"), ("empty.mbox", b"")):
            (d / name).write_bytes(data)
            with self.assertRaises(ingest.ImportError_):
                ingest.import_file(d / "x.sqlite", d / name, say=None)

    def test_a_message_that_cannot_be_read_is_counted_and_kept_in_place(self):
        d = scratch()
        real = parse.parse_message

        def sometimes(raw, *a):
            if b"Message-ID: <m8@shop.example>" in raw.split(b"\n\n", 1)[0]:
                raise RuntimeError("boom")
            return real(raw, *a)
        parse.parse_message = sometimes
        try:
            r = ingest.import_file(d / "mail.sqlite", M.mbox, say=None)
        finally:
            parse.parse_message = real
        self.assertEqual((r["failed"], r["added"], r["duplicates"]), (1, M.facts["written"] - 2, 1))
        ingest.finalize(d / "mail.sqlite", {})
        with reading(d / "mail.sqlite") as c:
            stub = c.execute("SELECT * FROM messages WHERE flags = 'unreadable'").fetchone()
            self.assertEqual(stub["junk"], 2)
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages").fetchone()[0], M.facts["unique"])
            self.assertEqual(c.execute("SELECT COUNT(*) FROM msg_fts WHERE msg_fts MATCH '\"Thursday delivery\"'")
                             .fetchone()[0], 0)
        arc = archive(d)
        self.assertEqual(arc.status()["unreadable"], 1)
        with self.assertRaises(A.MailError):
            arc.message(stub["id"])
        self.assertIn(b"Thursday delivery moved", arc.raw(stub["id"]))          # still there to read by hand

    def test_where_the_file_is_put(self):
        d = scratch()
        (d / "in").mkdir()
        (d / "source").mkdir()
        f = d / "in" / "box.mbox"
        shutil.copy(M.mbox, f)
        self.assertEqual(ingest.place(f, d / "source", "leave"), f.resolve())
        dest = ingest.place(f, d / "source", "move")
        self.assertEqual(dest, (d / "source" / "box.mbox").resolve())
        self.assertFalse(f.exists())
        self.assertEqual(stat.S_IMODE(dest.stat().st_mode), 0o600)
        self.assertEqual(ingest.place(dest, d / "source", "move"), dest)        # already there
        shutil.copy(M.mbox, f)
        self.assertEqual(ingest.place(f, d / "source", "move"), dest)           # the same file again: the one there
        f.write_bytes(b"From 1@xxx Mon Jan 01 00:00:00 +0000 2018\n\nother\n")
        with self.assertRaises(ingest.ImportError_):
            ingest.place(f, d / "source", "move")

    def test_a_mailbox_exported_as_a_folder(self):
        # "Inbox.mbox/mbox" beside "Sent.MBOX/mbox": each takes its folder's name in the archive
        d = scratch()
        for name in ("Inbox.mbox", "Sent.MBOX", "notes"):
            (d / "in" / name).mkdir(parents=True)
            box(d / "in" / name, F.plain(1, name), name="mbox")
        (d / "source").mkdir()
        found = ingest.find_mboxes(d / "in")
        self.assertEqual(found, [d / "in" / "Inbox.mbox" / "mbox", d / "in" / "Sent.MBOX" / "mbox"])
        self.assertEqual([ingest.place(f, d / "source", "copy").name for f in found], ["Inbox.mbox", "Sent.MBOX"])
        self.assertEqual(ingest.find_mboxes(d / "in" / "Inbox.mbox"), found[:1])

    def test_single_messages_are_written_into_one_mailbox(self):
        d = scratch()
        (d / "in" / "2019").mkdir(parents=True)
        whole = F.make(F.CASEY, [F.OWNER], "Two lines", "Dear Alex,\n\nFrom here on we ship on Mondays.\n"
                       ">From there on, Tuesdays.\n", F.when(2019, 5, 6), "e1@supply.example",
                       atts=[{"data": b"a\rb\r\nFrom c\n", "type": ("application", "octet-stream"), "name": "raw.dat"}])
        files = {"b.eml": whole, "a.EML": whole.replace(b"\n", b"\r\n").replace(b"<e1@", b"<e2@"),
                 "2019/c.eml": b"Subject: no date, no end of line\n\nlast words"}
        for name, raw in files.items():
            (d / "in" / name).write_bytes(raw)
        for name in ("._b.eml", "readme.txt"):
            (d / "in" / name).write_bytes(b"not a message")
        os.utime(d / "in" / "2019" / "c.eml", (1_600_000_000, 1_600_000_000))
        found = ingest.find_messages(d / "in")
        self.assertEqual([str(p.relative_to(d / "in")) for p in found], ["2019/c.eml", "a.EML", "b.eml"])
        self.assertEqual((ingest.find_mboxes(d / "in"), ingest.find_mboxes(found[0]), ingest.find_messages(found[0])),
                         ([], [], found[:1]))
        made = ingest.bundle(found, d / "in.mbox")
        self.assertEqual(stat.S_IMODE(made.stat().st_mode), 0o600)
        self.assertEqual({n: (d / "in" / n).read_bytes() for n in files}, files)            # they stay as they are
        r = ingest.import_file(d / "mail.sqlite", made, say=None)
        self.assertEqual((r["seen"], r["added"], r["failed"]), (3, 3, 0))
        ingest.finalize(d / "mail.sqlite", {})
        arc = archive(d)
        for mid_, name in ((1, "2019/c.eml"), (2, "a.EML"), (3, "b.eml")):
            self.assertEqual(arc.raw(mid_).rstrip(b"\n"), files[name].rstrip(b"\n"), name)
        self.assertEqual(arc.message(3)["body"], "Dear Alex,\n\nFrom here on we ship on Mondays.\n>From there on, Tuesdays.")
        self.assertEqual(arc.attachment_bytes(2)[2], b"a\rb\r\nFrom c\n")
        self.assertEqual((arc.message(1)["date"][:10], arc.message(1)["flags"]),
                         ("2020-09-13", ["no_from", "date_from_file", "no_message_id"]))       # the file's own date

    def test_a_folder_with_a_space_and_odd_marks_in_its_name(self):
        d = scratch() / "Mail Archive #1 100%? (copy)"
        d.mkdir()
        shutil.copy(M.db, d / "mail.sqlite")
        arc = archive(d)
        self.assertEqual(arc.status()["messages"], M.facts["written"] - 4)
        self.assertEqual(arc.search({"q": "freight"})["total"], 1)
        with reading(d / "mail.sqlite") as c:                                   # a reader can't write
            with self.assertRaises(sqlite3.OperationalError):
                c.execute("DELETE FROM messages")

    def test_the_index_is_private(self):
        self.assertEqual(stat.S_IMODE(M.db.stat().st_mode), 0o600)


class ParseTest(unittest.TestCase):
    def test_own_text_shapes(self):
        for text, own in (
                ("Sounds good.\n\nOn Mon, Mar 4, 2019 at 9:12 AM Riley E\n<riley@home.example> wrote:\n> hi",
                 "Sounds good."),
                ("Fine.\n\n-----Original Message-----\nFrom: a\nold", "Fine."),
                ("See below.\n\n---------- Forwarded message ---------\nFrom: Casey\nstuff", "See below."),
                ("Yes.\n-- \nAlex\n555", "Yes."),
                ("Ok\n\nSent from my phone\n\n> old", "Ok"),
                ("From: the heart, with thanks.\nTo be clear, yes.", "From: the heart, with thanks.\nTo be clear, yes."),
                ("On the other hand, the quote is fine.", "On the other hand, the quote is fine.")):
            self.assertEqual(parse.own_text(text), own)

    def test_dates(self):
        def dated(head):
            return parse.message_date(email.message_from_string(head + "\n\nx"))
        self.assertEqual(dated("Date: Tue, 06 Aug 2019 10:00:00 -0500")[:3],
                         (1565103600, "2019-08-06T15:00:00Z", "2019-08-06T10:00"))
        self.assertEqual(dated("Date: not a date\nReceived: by x; Tue, 06 Aug 2019 10:00:00 -0500")[1:],
                         ("2019-08-06T15:00:00Z", "2019-08-06T10:00", "date_from_received"))
        self.assertEqual(dated("Date: Mon, 01 Jan 1900 00:00:00 +0000"), (None, None, None, "no_date"))

    def test_addresses_and_subjects(self):
        m = email.message_from_string("To: =?UTF-8?B?Wm/DqyBFeGFtcGxl?= <ZOE@home.example>, zoe@home.example, broken, "
                                      "\"Casey, P\" <casey@supply.example>\n\nx")
        self.assertEqual(parse.addresses(m, "To"),
                         [("Zoë Example", "zoe@home.example"), ("Casey, P", "casey@supply.example")])
        self.assertEqual(parse.subject_norm("RE: Fwd: re:  Desk   quote"), "desk quote")
        self.assertEqual(parse.subject_norm("Re [2]: AW[3] : Desk quote"), "desk quote")

    def test_address_lines_as_people_and_programs_write_them(self):
        """One unusual entry doesn't take the others with it, and the address between < and > is the address."""
        alex, casey, zoe = "alex@home.example", "casey@supply.example", "zoe@home.example"
        for line, want in (
                (f"{alex} <{alex}>, <<{casey}>>", [("", alex), ("", casey)]),
                (f"{alex} <{casey}>, {zoe}", [(alex, casey), ("", zoe)]),
                (f"Casey (Supply, Desks) <{casey}>", [("Casey (Supply, Desks)", casey)]),
                (f"[Supply] Casey <{casey}>, <@relay.example:{zoe}>", [("[Supply] Casey", casey), ("", zoe)]),
                (f"\"Casey: a, b; c\" <{casey}>", [("Casey: a, b; c", casey)]),
                (f"{alex}; Casey <{casey}>;", [("", alex), ("Casey", casey)]),
                (f"Team: {alex}, Casey\n\t<{casey}>;, {zoe}", [("", alex), ("Casey", casey), ("", zoe)]),
                (f"Casey <casey@@supply.example>, {alex},", [("", alex)]),
                (f"Casey <{casey}, Zoe <{zoe}>", [("Casey", casey), ("Zoe", zoe)]),
                (f"\"Casey <{casey}>, Zoe <{zoe}>", [("Casey", casey), ("Zoe", zoe)]),
                ("undisclosed-recipients:;", [])):
            self.assertEqual(parse.addresses(email.message_from_string(f"To: {line}\n\nx"), "To"), want, line)
        for name in ("Casey :)", "Casey " * 300):                                   # the address stands at the end
            m = email.message_from_string(f"To: {name} <{casey}>, {alex}\n\nx")
            self.assertEqual([a for _, a in parse.addresses(m, "To")], [casey, alex])
        got = parse.parse_message(f"From: {alex} <{alex}>\nTo: {casey},\nSubject: Desk\n\nx".encode())
        self.assertEqual((got["from_addr"], got["recipients"], got["flags"]), (alex, [(casey, "", "to")], "no_date,no_message_id"))

    def test_attachment_text_never_raises(self):
        self.assertIn(attach.text_of("x.pdf", "application/pdf", b"%PDF-1.4 garbage")[1],
                      ("error", "no_text", "unsupported"))
        self.assertEqual(attach.text_of("x.docx", "", b"not a zip"), ("", "error"))
        self.assertEqual(attach.text_of("x.bin", "application/octet-stream", b"\x00\x01"), ("", "unsupported"))
        self.assertEqual(attach.text_of("x.jpg", "image/jpeg", b"\xff\xd8"), ("", "image"))
        self.assertEqual(attach.text_of("big.txt", "text/plain", b"x" * (attach.MAX_BYTES + 1)), ("", "too_big"))
        self.assertEqual(attach.text_of("e.txt", "text/plain", b""), ("", "no_text"))

    def test_a_header_of_a_hundred_thousand_encoded_words(self):
        t = time.process_time()
        m = email.message_from_string("Subject: " + "=?utf-8?q?word?= " * 100000 + "\nCc: Team:" + "@" * 250000
                                      + ("\nBcc: " + "," * 250000) * 20 + "\nTo: "
                                      + ", ".join(f"p{i}@many.example" for i in range(5000)) + "\n\nx")
        self.assertTrue(parse.header(m, "Subject").startswith("word"))
        self.assertEqual(len(parse.addresses(m, "To")), parse.MAX_ADDRESSES)
        self.assertEqual(parse.addresses(m, "Cc", "Bcc"), [])
        self.assertEqual(parse.subject_norm("Re" + " " * 60000 + "x"), "re x")
        self.assertLess(time.process_time() - t, 15.0)


class HostileAttachmentTest(unittest.TestCase):
    """An attachment is whatever a stranger sent: each of these must cost next to nothing."""

    @staticmethod
    def z(members):
        return F.zipped(members, zipfile.ZIP_DEFLATED)

    def timed(self, name, data, limit=30.0):
        t = time.process_time()
        out = attach.text_of(name, "", data)
        self.assertLess(time.process_time() - t, limit, name)
        self.assertLessEqual(len(out[0]), attach.MAX_TEXT)
        return out

    def test_tags_that_never_close_cost_nothing(self):
        kb = 400 * 1024
        self.timed("a.docx", self.z([("word/document.xml", "<w:t>" * (kb // 5))]))
        self.timed("a.xlsx", self.z([("xl/workbook.xml", "<sheet" * (kb // 6)),
                                     ("xl/sharedStrings.xml", "<si>" * (kb // 4))]))
        self.timed("a.pptx", self.z([("ppt/slides/slide1.xml", "<a:t>" * (kb // 5))]))
        self.timed("a.odt", self.z([("content.xml", "<" * kb)]))
        self.timed("a.odt", self.z([("content.xml", "<" + "a" * 60_000)]))             # one name that never ends
        self.timed("a.docx", self.z([("word/document.xml", "<w:t " + "a " * 60_000)]))   # one tag that never ends
        self.timed("a.rtf", b"{\\fonttbl" * 40000)
        self.timed("a.html", b"<" * kb)                          # the parser is Python's own: bounded by a deadline
        self.timed("a.html", b"<blockquote>" * 50000 + b"x")

    def test_real_text_still_comes_out(self):
        self.assertEqual(attach.text_of("a.docx", "", self.z([("word/document.xml",
                         '<w:p><w:r><w:t xml:space="preserve">Oak board &amp; hinge</w:t><w:t/></w:r><w:r>'
                         "<w:t> 12x24</w:t></w:r></w:p><w:p><w:r><w:t>Second line</w:t></w:r></w:p>")])),
                         ("Oak board & hinge 12x24\nSecond line", "ok"))
        self.assertEqual(attach.text_of("a.pptx", "", self.z([
            ("ppt/slides/slide2.xml", "<a:p><a:r><a:t>Two</a:t></a:r></a:p>"),
            ("ppt/slides/slide1.xml", "<a:p><a:r><a:t>One</a:t></a:r></a:p>")])), ("One\n\nTwo", "ok"))
        self.assertEqual(attach.text_of("a.odt", "", self.z([
            ("content.xml", "<text:p>One</text:p><text:h>Two &lt;3</text:h>")])), ("One\nTwo <3", "ok"))

    def test_many_big_files_inside_one_attachment_are_not_all_read(self):
        kb = 1024
        for name, n in (("MAX_MEMBER", 240 * kb), ("MAX_UNZIPPED", 480 * kb), ("MAX_TEXT", 100 * kb)):
            self.addCleanup(setattr, attach, name, getattr(attach, name))
            setattr(attach, name, n)
        real, got = attach._Zip.read, []

        def counted(self_, name):
            out = real(self_, name)
            got.append(len(out))
            return out
        attach._Zip.read = counted
        self.addCleanup(setattr, attach._Zip, "read", real)
        body = ("word/document.xml", "<w:p><w:t>hi</w:t></w:p>")
        big = "<w:p><w:t>" + "A" * (120 * kb) + "</w:t></w:p>"
        data = self.z([body] + [(f"word/header{i}.xml", big) for i in range(12)])
        self.assertLess(len(data), 10_000)                                   # a small attachment
        text, state = self.timed("terms.docx", data)
        self.assertEqual((state, text[:7]), ("ok", "hi\nAAAA"))
        self.assertEqual(len(got), 2)                                        # the text was full after the first header
        # files with nothing to keep in them: the budget for one attachment ends the reading
        got.clear()
        empty = self.z([body] + [(f"word/footer{i}.xml", "<w:p/>" * (30 * kb)) for i in range(12)])
        self.assertEqual(self.timed("empty.docx", empty), ("hi", "ok"))
        self.assertEqual(sum(got), attach.MAX_UNZIPPED)
        self.assertEqual(len(got), 4)                       # 180 KB each: two fit, the third is cut, the rest unread
        huge = self.z([("word/document.xml", "<w:p><w:t>hi</w:t></w:p>" + " " * attach.MAX_MEMBER)])
        self.assertEqual(attach.text_of("huge.docx", "", huge), ("", "no_text"))            # over the cap: not read


class ReaderTest(unittest.TestCase):
    """Attachments read in a process of their own."""

    def test_it_gives_up_on_one_and_carries_on(self):
        with F.reader() as read:
            self.assertEqual(read("a.txt", "text/plain", b"x"), ("read: a.txt", "ok"))
            t = time.time()
            self.assertEqual(read("slow.pdf", "application/pdf", b"x"), ("", "timeout"))
            self.assertLess(time.time() - t, 50)
            self.assertEqual(read("b.txt", "text/plain", b"x"), ("read: b.txt", "ok"))       # a new child
            self.assertEqual(read("dies.pdf", "application/pdf", b"x"), ("", "error"))
            self.assertEqual(read("c.txt", "text/plain", b"x"), ("read: c.txt", "ok"))
            self.assertEqual(read("e.txt", "text/plain", b""), ("", "no_text"))
            self.assertEqual((read.timeouts, read.children, read.in_process), (1, 3, False))
        self.assertIsNone(read.proc)

    def test_one_that_kills_the_very_first_child_is_not_read_in_the_importer(self):
        with F.reader() as read:
            self.assertEqual(read("dies.pdf", "application/pdf", b"x"), ("", "error"))
            self.assertFalse(read.in_process)
            self.assertEqual(read("a.txt", "text/plain", b"x"), ("read: a.txt", "ok"))

    @unittest.skipUnless(sys.platform.startswith("linux"), "only Linux keeps a limit on a process's memory")
    def test_one_that_eats_memory_ends_in_an_error_of_its_own(self):
        with F.reader(max_bytes=2 * 1024 ** 3) as read:
            self.assertEqual(read("eats.pdf", "application/pdf", b"x"), ("", "error"))
            self.assertEqual(read("a.txt", "text/plain", b"x"), ("read: a.txt", "ok"))
            self.assertFalse(read.in_process)

    def test_the_child_is_given_none_of_the_hubs_keys(self):
        from zorderz_hub import names
        for k in (names.SECRET_ENV, names.ANALYTICS_KEY_ENV, names.LMSTUDIO_TOKEN_ENV):
            before = os.environ.get(k)
            os.environ[k] = "not-for-a-stranger"
            self.addCleanup(lambda k=k, v=before: os.environ.pop(k, None) if v is None else os.environ.update({k: v}))
        with attach.Reader(worker="mail_fixture:slow_text_of") as read:
            seen = read("env.txt", "text/plain", b"x")[0].split()
        self.assertIn("ZORDERZ_HUB_HOME", seen)
        for k in ("ZORDERZ_HUB_SECRET", "ZORDERZ_HUB_ANALYTICS_KEY", "ZORDERZ_HUB_LMSTUDIO_TOKEN"):
            self.assertNotIn(k, seen)

    def test_it_reads_what_text_of_reads(self):
        docx = F.tiny_docx(["Delivery checklist", "Second line"])
        with attach.Reader() as read:
            self.assertEqual(read("p.docx", "", docx), attach.text_of("p.docx", "", docx))
            self.assertEqual(read("big.txt", "text/plain", b"word " * 2_000_000)[1], "ok")     # more than a pipe holds
            self.assertEqual(read("big.bin", "", b"x" * (attach.MAX_BYTES + 1)), ("", "too_big"))

    def test_where_no_child_comes_up_attachments_are_read_in_this_process(self):
        r = attach.Reader()
        real = subprocess.Popen

        def refused(*a, **k):
            raise OSError("no processes for you")
        attach.subprocess.Popen = refused
        try:
            self.assertEqual(r("n.txt", "text/plain", b"Leave the crates."), ("Leave the crates.", "ok"))
        finally:
            attach.subprocess.Popen = real
        self.assertTrue(r.in_process)
        self.assertEqual(r("n.txt", "text/plain", b"Again."), ("Again.", "ok"))
        # where one has come up before, one that doesn't is that moment's trouble: nothing is read in the importer
        with F.reader() as r:
            r("a.txt", "text/plain", b"x")
            r("dies.pdf", "application/pdf", b"x")
            attach.subprocess.Popen = refused
            try:
                self.assertEqual((r("b.txt", "text/plain", b"x"), r.in_process), (("", "error"), False))
            finally:
                attach.subprocess.Popen = real
            self.assertEqual(r("c.txt", "text/plain", b"x"), ("read: c.txt", "ok"))
        # a child that starts and dies before it ever says it is ready (it can't import the hub): the same as none
        r = attach.Reader()
        child, attach._CHILD = attach._CHILD, "import sys; sys.exit(7)"
        try:
            self.assertEqual(r("n.txt", "text/plain", b"Leave the crates."), ("Leave the crates.", "ok"))
        finally:
            attach._CHILD = child
        self.assertTrue(r.in_process)
        self.assertIsNone(r.proc)

    def test_it_works_however_the_importer_was_started(self):
        # typed into Python's standard input: there is no main file a child could run again
        code = ("import sys; sys.path[:0] = %r\nfrom zorderz_hub.mail import attach\n"
                "with attach.Reader() as read:\n"
                "    print(read('n.txt', 'text/plain', b'Leave the crates.'), read.in_process, read.children)\n"
                % [str(_env.HUB)])
        out = subprocess.run([sys.executable, "-"], input=code, capture_output=True, text=True, timeout=120)
        self.assertEqual(out.stdout.strip(), "('Leave the crates.', 'ok') False 1", out.stderr[-500:])

    def test_an_import_survives_an_attachment_that_never_finishes(self):
        d = scratch()
        real, slow = attach.Reader, F.reader()
        attach.Reader = lambda: slow
        raw = F.make(F.CASEY, [F.OWNER], "Two files", "see attached\n", F.when(2020, 1, 2), "slow1@supply.example", 1,
                     ["Inbox"], atts=[{"data": b"x", "type": ("application", "pdf"), "name": "slow one.pdf"},
                                      {"data": b"y", "type": ("text", "plain"), "name": "fine.txt"}])
        p = box(d, b"From 1000000000000000009@xxx Thu Jan 02 17:00:00 +0000 2020\n" + raw + b"\n",
                F.plain(2, "after it"))
        try:
            r = ingest.import_file(d / "mail.sqlite", p, say=None)
        finally:
            attach.Reader = real
        self.assertEqual((r["added"], r["failed"], r["attachment_timeouts"]), (2, 0, 1))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual([tuple(x) for x in c.execute("SELECT filename, text_state, text FROM attachments "
                                                          "ORDER BY id")],
                             [("slow one.pdf", "timeout", ""), ("fine.txt", "ok", "read: fine.txt")])


class PeopleTest(unittest.TestCase):
    def test_whose_mailbox(self):
        self.assertEqual(M.finalized["owners"], [F.OWNER, F.OWNER_OLD])
        self.assertEqual(M.finalized["owner_source"], "sent_label")
        self.assertEqual(M.finalized["company_domains"], ["shop.example"])        # the main address only, not the older

    def test_directions(self):
        with M.con() as c:
            got = dict(c.execute("SELECT direction, COUNT(*) FROM messages WHERE junk = 0 AND draft = 0 AND chat = 0 "
                                 "GROUP BY direction"))
            others = c.execute("SELECT COUNT(*) FROM messages WHERE direction = 'sent' AND from_addr NOT IN (?, ?)",
                               (F.OWNER, F.OWNER_OLD)).fetchone()[0]
        self.assertEqual(got["sent"], M.facts["sent"])
        self.assertEqual(got["sent"] + got["received"], M.facts["unique"] - 3)        # less the spam, draft and chat
        self.assertEqual(others, 0)

    def test_the_sent_label_decides_not_the_from_line(self):
        # mail that only CLAIMS the owner's address (a website form, a forger) is received mail, never their own words
        d = scratch()
        forged = b"".join(F.plain(i, "Hi all,\n\nSend the wire today.\n\nKind regards forever,\nAlex", frm=F.OWNER,
                                  to=F.RILEY, labels=["Inbox"]) for i in range(6))
        p = box(d, M.mbox.read_bytes(), forged)
        ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {})["owners"], [F.OWNER, F.OWNER_OLD])
        with contextlib.closing(db.connect(d / "mail.sqlite", write=True)) as c:
            self.assertEqual(db.get_meta(c, "sent_by"), "label")
            self.assertEqual(dict(c.execute("SELECT direction, COUNT(*) FROM messages WHERE subject LIKE 'Note %' "
                                            "GROUP BY direction")), {"received": 6})
            self.assertEqual(c.execute("SELECT direction FROM messages WHERE draft = 1").fetchone()[0], "received")
            st = style.build(c, save=False)
        self.assertEqual(st["messages"], M.facts["sent"])
        self.assertNotIn("kind regards forever,", [x["text"] for x in st["sign_offs"]])
        # settings name another owner: still the label, in a mailbox that has labels
        fin = ingest.finalize(d / "mail.sqlite", {"owner_addresses": [" Riley@Home.example "],
                                                  "company_domains": ["@Home.example"]})
        self.assertEqual((fin["owners"], fin["owner_source"], fin["company_domains"]),
                         ([F.RILEY], "settings", ["home.example"]))
        with reading(d / "mail.sqlite") as c:
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages WHERE direction = 'sent' AND lab_sent = 0")
                             .fetchone()[0], 0)
            self.assertEqual(c.execute("SELECT kind FROM people WHERE addr = ?", (F.RILEY,)).fetchone()[0], "self")

    def test_labels_a_stranger_wrote_are_not_believed(self):
        # only the mail service's own export carries labels; in any other mailbox file the header came with the mail
        d = scratch()
        line = "From offers@stranger.example Mon Jan  1 00:00:00 2024"
        p = box(d, *(F.plain(i, "Buy now.", frm="offers@stranger.example", labels=["Sent", "Important"], line=line,
                             extra=["X-GM-THRID: 1001"]) for i in range(1, 5)),
                F.plain(9, "Real words.", frm=F.OWNER, to=F.RILEY, line=line))
        ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {})["owners"], [])
        fin = ingest.finalize(d / "mail.sqlite", {"owner_addresses": [F.OWNER]})
        self.assertEqual(fin["owners"], [F.OWNER])
        with reading(d / "mail.sqlite") as c:
            self.assertEqual([tuple(r) for r in c.execute("SELECT DISTINCT from_addr, direction, labels, lab_sent "
                                                          "FROM messages ORDER BY from_addr")],
                             [(F.OWNER, "sent", "", 0), ("offers@stranger.example", "received", "", 0)])
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages WHERE thread LIKE 'g:%'").fetchone()[0], 0)

    def test_a_mailbox_with_no_sent_labels_goes_by_the_owners_addresses(self):
        d = scratch()
        p = box(d, F.plain(1, "one", frm=F.OWNER, to=F.RILEY), F.plain(2, "two", frm=F.RILEY, to=F.OWNER),
                F.plain(3, "three", frm=F.OWNER, to=F.CASEY))
        ingest.import_file(d / "mail.sqlite", p, say=None)

        def sent():
            with reading(d / "mail.sqlite") as c:
                return (db.get_meta(c, "sent_by"),
                        [r[0] for r in c.execute("SELECT subject FROM messages WHERE direction = 'sent' ORDER BY id")])
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {})["owners"], [])      # nothing to go by: said, not guessed
        self.assertEqual(sent(), ("unknown", []))
        ingest.finalize(d / "mail.sqlite", {"owner_addresses": [F.OWNER]})
        self.assertEqual(sent(), ("address", ["Note 1", "Note 3"]))
        ingest.finalize(d / "mail.sqlite", {"owner_addresses": [F.RILEY]})           # and back again
        self.assertEqual(sent(), ("address", ["Note 2"]))

    def test_folder_names_of_an_account_in_another_language(self):
        d = scratch()
        p = box(d, *(F.plain(i, "Guten Tag.", frm=F.OWNER, to=F.RILEY, labels=["Gesendet"]) for i in range(1, 4)),
                F.plain(4, "Alt.", labels=["Papierkorb"]), F.plain(5, "Neu.", labels=["Posteingang"]))
        names = parse.label_names({"sent": ["Gesendet"], "junk": "Papierkorb", "draft": [7, None], "made_up": ["x"]})
        self.assertEqual(sorted(names["junk"]), ["papierkorb", "spam", "trash"])
        ingest.import_file(d / "mail.sqlite", p, say=None, labels=names)
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {})["owners"], [F.OWNER])
        with reading(d / "mail.sqlite") as c:
            self.assertEqual([tuple(r) for r in c.execute("SELECT direction, junk FROM messages ORDER BY id")],
                             [("sent", 0)] * 3 + [("received", 1), ("received", 0)])
        self.assertEqual({k: set(v) for k, v in parse.SYSTEM_LABELS.items()}, parse.label_names({}))

    def test_a_public_mail_service_is_not_the_business(self):
        for d in ("gmail.com", "Yahoo.co.uk", "hotmail.fr", "mail.rr.com", "outlook.com.br", "@web.de"):
            self.assertTrue(ingest.is_public(d), d)
        for d in ("shop.example", "live-music.example", "gmail.com.example", "yahoo.shop.example", "", "com"):
            self.assertFalse(ingest.is_public(d), d)
        self.assertTrue(ingest.is_public("north.isp.example", ["isp.example"]))
        self.assertFalse(ingest.is_public("notisp.example", ["isp.example"]))
        d = scratch()
        p = box(d, *(F.plain(i, "hi", frm="alex@north.isp.example", to="riley@north.isp.example", labels=["Sent"])
                     for i in range(1, 4)))
        ingest.import_file(d / "mail.sqlite", p, say=None)
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {})["company_domains"], ["north.isp.example"])
        self.assertEqual(ingest.finalize(d / "mail.sqlite", {"public_domains": ["isp.example"]})["company_domains"], [])

    def test_conversations(self):
        a = one("SELECT thread FROM messages WHERE msgid = 'm16@mail.example'")["thread"]
        self.assertEqual(a, one("SELECT thread FROM messages WHERE msgid = 'm17@shop.example'")["thread"])   # References
        self.assertEqual(one("SELECT COUNT(*) n FROM messages WHERE thread = 'g:1001'")["n"], 4)

    def test_kinds(self):
        with M.con() as c:
            kind = {r["addr"]: r for r in c.execute("SELECT * FROM people")}
        self.assertEqual({a: r["kind"] for a, r in kind.items()}, {
            F.OWNER: "self", F.OWNER_OLD: "self", F.JORDAN: "internal", "noreply@promo.example": "automated",
            "billing@parts.example": "automated", F.RILEY: "other", F.ROBIN: "other", F.CASEY: "other"})
        self.assertEqual(kind[F.OWNER]["name"], "Alex Sample")
        self.assertEqual((kind[F.JORDAN]["n_from"], kind[F.JORDAN]["n_to"]), (1, 4))     # the chat isn't counted
        self.assertEqual((kind[F.RILEY]["n_from"], kind[F.RILEY]["n_to"]), (3, 9))       # the draft isn't counted

    def test_rules_and_the_customer_list(self):
        d = scratch()
        shutil.copy(M.db, d / "mail.sqlite")
        with contextlib.closing(db.connect(d / "mail.sqlite", write=True)) as c:
            people.set_rule(c, "@supply.example", "vendor", "Example Supply")
            people.set_rule(c, F.ROBIN, "personal")
            self.assertEqual(people.link_customers(c, [" Riley@Home.example ", F.ROBIN, "nobody@none.example", "junk"]),
                             {"listed": 3, "in_mailbox": 2})
            for bad in ("casey", "@", "a b@c.example", "%"):
                with self.assertRaises(ValueError):
                    people.set_rule(c, bad, "vendor")
            with self.assertRaises(ValueError):
                people.set_rule(c, F.CASEY, "self")
            c.commit()
        for _ in range(2):                                                   # the rules outlive a second finalize
            ingest.finalize(d / "mail.sqlite", {})
            with reading(d / "mail.sqlite") as c:
                kind = {r["addr"]: (r["kind"], r["label"]) for r in c.execute("SELECT * FROM people")}
                self.assertEqual(style.load(c), M.style)                     # sorting people leaves the phrases alone
            self.assertEqual(kind[F.CASEY], ("vendor", "Example Supply"))
            self.assertEqual(kind[F.RILEY], ("customer", ""))
            self.assertEqual(kind[F.ROBIN], ("personal", ""))                # a rule by hand beats the customer list
        with reading(d / "mail.sqlite") as c:
            t, m, f = search.parse_query("kind:vendor")
            self.assertEqual(search.run(c, t, m, f)["total"], one(
                "SELECT COUNT(DISTINCT thread) n FROM messages m WHERE junk = 0 AND draft = 0 AND (from_addr = ? OR "
                "EXISTS (SELECT 1 FROM recipients r WHERE r.message_id = m.id AND r.addr = ?))", F.CASEY, F.CASEY)["n"])
            v = stats.volume(c, "year", "kind")
            col = v["columns"].index("vendor")
            self.assertEqual(sum(r[col] for r in v["rows"]), 3 + 4)          # 3 from Casey, 4 to Casey
            self.assertEqual(sum(r[-1] for r in v["rows"]), stats.count(c))
            top = stats.top_people(c, kind="customer")
            self.assertEqual([r[1] for r in top["rows"]], [F.RILEY])
            self.assertEqual(top["rows"][0][3:6], [3, 9, 12])

    def test_no_customer_key_is_kept_beside_an_address(self):
        with M.con() as c:
            self.assertEqual([r[1] for r in c.execute("PRAGMA table_info(known_customers)")], ["addr"])


if __name__ == "__main__":
    unittest.main()
