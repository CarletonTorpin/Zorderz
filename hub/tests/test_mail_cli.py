"""The mail archive at the hub computer: `python -m zorderz_hub mail ...` (mail/cli.py)."""
import builtins
import collections
import contextlib
import hashlib
import io
import json
import os
import shutil
import sqlite3
import stat
import tempfile
import unittest
from pathlib import Path
from unittest import mock

import _env
import mail_fixture as F
from zorderz_hub import config
from zorderz_hub.__main__ import main
from zorderz_hub.mail import cli, db

SHIPPING = "New shipping terms and 2019 price list"
ON = {"mode": "on"}


def setUpModule():
    global M
    M = F.made()


def scratch(name="cli"):
    return Path(tempfile.mkdtemp(prefix=f"mail-{name}-", dir=_env.BASE))


def run(cfgfile, *argv, free=500 * 2**30):
    """`zorderz_hub mail ...` in this process: (exit code, what it printed). `free`: what the disk says it has (the
    import looks before it reads; a test must not depend on the computer it runs on)."""
    out = io.StringIO()
    usage = collections.namedtuple("usage", "total used free")(10**12, 10**12 - free, free)
    with mock.patch.object(shutil, "disk_usage", lambda p: usage), contextlib.redirect_stdout(out):
        code = main(["--config", str(cfgfile), "mail"] + list(argv))
    return code, out.getvalue()


def settings_file(folder, **section):
    p = folder / "hub.json"
    p.write_text(json.dumps({"port": 9999, "lmstudio": {"url": "http://127.0.0.1:9"},
                             "mail": {"dir": str(folder / "archive"), **section}}))
    os.chmod(p, 0o600)
    return p


def imported(name="ready", **section):
    """A settings file whose archive holds the invented mailbox already."""
    d = scratch(name)
    p = settings_file(d, **{**ON, **section})
    (d / "archive").mkdir()
    shutil.copy(M.db, d / "archive" / "mail.sqlite")
    return p, d / "archive"


class SwitchAndReadersTest(unittest.TestCase):
    def test_a_new_hub_has_it_off_and_the_command_says_how_to_turn_it_on(self):
        p = scratch() / "hub.json"
        config.write_default(p)
        self.assertEqual(json.loads(p.read_text())["mail"]["mode"], "off")
        code, out = run(p, "status")
        self.assertEqual((code, out.splitlines()), (0, ["The mail archive is turned off. Turn it on:  python -m "
                                                        "zorderz_hub mail on", "Readers on this computer's list: 0"]))

    def test_on_and_off(self):
        d = scratch()
        p = settings_file(d)
        code, out = run(p, "import", str(M.mbox), "--copy")
        self.assertEqual((code, out), (1, "The mail archive is turned off. Turn it on first:  python -m zorderz_hub "
                                          "mail on\n"))
        self.assertFalse((d / "archive").exists())                           # nothing read, nothing made
        code, out = run(p, "on")
        self.assertEqual(code, 0)
        self.assertIn("The mail archive is on.", out)
        self.assertIn("Nobody is on the list of people who may ask from the website.", out)
        self.assertEqual(json.loads(p.read_text())["mail"]["mode"], "on")
        self.assertEqual(run(p, "search", "desk"), (1, "The mail archive is empty: no mailbox has been imported on the "
                                                       "hub computer yet.\n"))
        code, out = run(p, "off")
        self.assertIn("The mail archive is off: it answers nobody.", out)
        self.assertEqual(run(p, "search", "desk"), (1, "The mail archive is turned off on the hub computer.\n"))

    def test_readers(self):
        p = settings_file(scratch())
        self.assertEqual(run(p, "readers", "list"), (0, "Readers: nobody\n"))
        self.assertEqual(run(p, "readers", "add", "wp_7"), (0, "Readers: wp_7\n"))
        self.assertEqual(run(p, "readers", "add", "wp_1"), (0, "Readers: wp_1, wp_7\n"))
        self.assertEqual(run(p, "readers", "add", "wp_1"), (0, "Readers: wp_1, wp_7\n"))
        for bad in ("alex", "7", "wp_", "wp_7\n", "wp_7 wp_9"):
            self.assertEqual(run(p, "readers", "add", bad)[0], 2, bad)
        self.assertEqual(run(p, "readers", "remove", "wp_1"), (0, "Readers: wp_7\n"))
        raw = json.loads(p.read_text())                                      # the rest of the file is as it was
        self.assertEqual((raw["port"], raw["lmstudio"], raw["mail"]["readers"]),
                         (9999, {"url": "http://127.0.0.1:9"}, ["wp_7"]))
        self.assertEqual(stat.S_IMODE(p.stat().st_mode), 0o600)
        self.assertEqual([x.name for x in p.parent.glob("hub.json*")], ["hub.json"])

    def test_a_settings_file_that_is_not_json_is_left_alone(self):
        p = scratch() / "hub.json"
        p.write_text("{ not json")
        with self.assertRaises(SystemExit) as e:
            cli.cmd_readers({"_path": str(p), "mail": {}}, mock.Mock(args=["add", "wp_7"]))
        self.assertIn("fix it by hand first", str(e.exception))
        self.assertEqual(p.read_text(), "{ not json")


class ImportCommandTest(unittest.TestCase):
    def test_import_and_everything_after(self):
        d = scratch()
        p = settings_file(d, readers=["wp_7"], **ON)
        src = d / "in" / M.mbox.name
        src.parent.mkdir()
        shutil.copy(M.mbox, src)
        code, out = run(p, "import", str(src), "--move", free=300 * 2**20)      # 300 MB free: not enough
        self.assertEqual(code, 1, out)
        self.assertIn("Not enough free space", out)
        self.assertTrue(src.exists())                                         # nothing moved, nothing made
        self.assertFalse((d / "archive" / "mail.sqlite").exists())
        self.assertFalse((d / "archive" / "import.lock").exists())

        code, out = run(p, "import", str(src), "--move")
        self.assertEqual(code, 0, out)
        self.assertIn(f"{M.facts['written']} read", out)
        self.assertIn(f"{M.facts['unique']} added, 1 already there, 0 unreadable", out)
        self.assertIn("whose mailbox: Alex Sample alex@shop.example, alex.sample@mail.example  [worked out from Sent]",
                      out)
        self.assertFalse(src.exists())
        placed = d / "archive" / "source" / src.name
        self.assertEqual(hashlib.sha256(placed.read_bytes()).hexdigest(), M.sha)
        self.assertFalse((d / "archive" / "import.lock").exists())
        for folder in (d / "archive", d / "archive" / "source", d / "archive" / "exports"):
            self.assertEqual(stat.S_IMODE(folder.stat().st_mode), 0o700)
        code, out = run(p, "import")                                          # nothing named: the archive's own folder
        self.assertEqual(code, 0, out)
        self.assertIn("already imported", out)
        code, out = run(p, "status")
        self.assertIn("readers on this computer's list: wp_7", out)
        self.assertIn("phrases counted: yes", out)
        code, out = run(p, "check")
        self.assertEqual(code, 0, out)
        self.assertIn("sampled messages read back from the mailbox file match the index", out)
        placed.rename(placed.with_name("away.mbox"))
        code, out = run(p, "check")
        self.assertEqual(code, 1)
        self.assertIn("MISSING", out)
        self.assertIn("MISSING: attachments can't be opened", run(p, "status")[1])

    def test_nothing_to_import(self):
        p = settings_file(scratch(), **ON)
        code, out = run(p, "import")
        self.assertEqual(code, 1)
        self.assertIn("No .mbox file in", out)
        self.assertEqual(run(p, "status")[1].splitlines()[0], "The mail archive is empty: nothing imported yet.")
        for argv in (("import", "/no/such/file.mbox"), ("finalize",), ("style",), ("check",), ("party", "list")):
            self.assertEqual(run(p, *argv)[0], 1, argv)

    def test_a_folder_of_single_messages(self):
        d = scratch()
        p = settings_file(d, owner_addresses=[F.OWNER], **ON)
        src = d / "My mail 2024"
        src.mkdir()
        for i, frm, to in ((1, F.OWNER, F.RILEY), (2, F.RILEY, F.OWNER), (3, F.OWNER, F.CASEY)):
            (src / f"{i}.eml").write_bytes(F.make(frm, [to], f"Note {i}", f"words {i}\n", F.when(2024, 1, i), f"n{i}@x.example"))
        code, out = run(p, "import", str(src), free=300 * 2**20)
        self.assertEqual((code, "Not enough free space" in out), (1, True), out)
        code, out = run(p, "import", str(src))
        self.assertEqual(code, 0, out)
        self.assertIn("3 single messages (.eml), to be written into one mailbox file first", out)
        self.assertIn("2 sent, 1 received", out)
        kept = {x.name.replace("-shm", "").replace("-wal", ""): x for x in (d / "archive").iterdir()}
        self.assertEqual(sorted(kept), ["exports", "mail.sqlite", "source"])
        for x in (d / "archive").iterdir():                                   # the index and what SQLite keeps beside it
            self.assertEqual(stat.S_IMODE(x.stat().st_mode), 0o700 if x.is_dir() else 0o600, x.name)
        self.assertEqual([x.name for x in (d / "archive" / "source").iterdir()], ["My mail 2024.mbox"])
        self.assertEqual(len(list(src.glob("*.eml"))), 3)                    # they stay where they are
        self.assertIn("already imported (3 messages)", run(p, "import", str(src))[1])
        (src / "4.eml").write_bytes(F.make(F.RILEY, [F.OWNER], "Note 4", "words 4\n", F.when(2024, 1, 4), "n4@x.example"))
        code, out = run(p, "import", str(src))                                # more in it since: its own name, please
        self.assertEqual(code, 1)
        self.assertIn("Rename the new one first.", out)
        src.rename(d / "My mail 2025")
        code, out = run(p, "import", str(d / "My mail 2025"))
        self.assertEqual((code, "1 added, 3 already there" in out), (0, True), out)

    def test_a_trial_and_folder_names_from_the_settings(self):
        d = scratch()
        p = settings_file(d, label_names={"sent": ["Gesendet"]}, **ON)
        box = d / "box.mbox"
        box.write_bytes(b"".join(F.plain(i, "Guten Tag.", frm=F.OWNER, to=F.RILEY, labels=["Gesendet"])
                                 for i in range(1, 6)))
        code, out = run(p, "import", str(box), "--limit", "3")
        self.assertEqual(code, 0, out)
        self.assertIn("(stopped early; run again to carry on)", out)
        self.assertIn("3 sent, 0 received", out)
        self.assertIn("5 sent, 0 received", run(p, "import", str(box))[1])

    def test_an_index_that_cannot_be_used_is_said_plainly(self):
        p, _ = imported()
        with mock.patch.object(db, "connect", side_effect=sqlite3.OperationalError("no such module: fts5")):
            self.assertEqual(run(p, "search", "desk"),
                             (1, "The index couldn't be used (OperationalError: no such module: fts5).\n"))


class UseTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.cfg, cls.folder = imported("use")

    def test_search_ask_and_show(self):
        self.assertIn(SHIPPING, run(self.cfg, "search", "freight", "from:casey")[1])
        code, out = run(self.cfg, "search", "--limit", "1", "freight", "from:casey")      # words after an option
        self.assertEqual(code, 0, out)
        self.assertIn(SHIPPING, out)
        self.assertIn("3 messages match.", run(self.cfg, "ask", "--no-model", "how many emails from Riley in 2019")[1])
        code, out = run(self.cfg, "ask", "what did Casey say about freight", "--no-model")
        self.assertEqual(code, 0, out)
        self.assertIn("(These are the closest emails.)", out)
        self.assertIn("[1]", out)
        with mock.patch.object(cli, "_lm", return_value=F.FakeModel()):       # a model that is down
            code, out = run(self.cfg, "ask", "what did Casey say about freight")
        self.assertEqual(code, 0, out)
        self.assertIn("(The model didn't answer; these are the closest emails.)", out)
        self.assertIn("Subject: Desk quote", run(self.cfg, "show", "1")[1])
        self.assertIn("Subject: Desk quote", run(self.cfg, "show", "#1")[1])
        self.assertEqual(run(self.cfg, "show", "99999"), (1, "That message isn't in the mail archive.\n"))

    def test_an_answer_from_the_model_is_shown_with_its_gaps(self):
        lm = F.FakeModel(["Freight is $7,777, he said."])
        with mock.patch.object(cli, "_lm", return_value=lm):
            code, out = run(self.cfg, "ask", "what did Casey say about freight")
        self.assertEqual(code, 0)
        self.assertIn("Freight is $7,777, he said.", out)
        self.assertIn("(This answer doesn't point at an email. Check it against the list.)", out)
        self.assertIn("(Not found in the emails shown: $7,777)", out)

    def test_questions_one_after_another(self):
        typed = iter(["", "how many emails from Riley in 2019", "open 1", "open 99999", "what did Casey say about freight",
                      "quit"])
        with mock.patch.object(builtins, "input", lambda prompt="": next(typed)):
            code, out = run(self.cfg, "chat", "--no-model")
        self.assertEqual(code, 0, out)
        for line in ("3 messages match.", "Subject: Desk quote", "That message isn't in the mail archive.", SHIPPING):
            self.assertIn(line, out)

    def test_words_after_an_option_and_a_typo(self):
        for argv in (["mail", "status", "--nonsense"], ["mail", "frobnicate"], ["mail"]):
            with self.assertRaises(SystemExit), contextlib.redirect_stderr(io.StringIO()):
                main(["--config", str(self.cfg)] + argv)


class WhoIsWhoTest(unittest.TestCase):
    def test_party_owner_and_style(self):
        p, folder = imported("who")
        code, out = run(p, "party", "set", "@supply.example", "vendor", "Example", "Supply")
        self.assertEqual(code, 0, out)
        code, out = run(p, "party", "list")
        self.assertRegex(out, r"@supply\.example +vendor +Example Supply")
        self.assertIn("1 vendor", run(p, "status")[1])
        self.assertEqual(run(p, "party", "set", "casey", "vendor")[0], 2)
        self.assertEqual(run(p, "party", "set", "@supply.example")[0], 2)
        self.assertEqual(run(p, "party", "set", "@supply.example", "clear")[0], 0)
        self.assertNotIn("vendor", run(p, "party", "list")[1])
        code, out = run(p, "owner", "Alex S", "Alex@shop.example")
        self.assertEqual(code, 0, out)
        self.assertEqual(json.loads(p.read_text())["mail"]["owner_addresses"], ["alex@shop.example"])
        self.assertIn("whose mailbox: Alex S alex@shop.example\n", run(p, "status")[1])
        self.assertEqual(run(p, "owner")[0], 2)
        self.assertIn("please write back if anything here is unclear", run(p, "style")[1])
        self.assertIn("Worked out again", run(p, "finalize")[1])

    def test_the_customer_list_marks_customers(self):
        p, folder = imported("customers")
        raw = json.loads(p.read_text())
        raw["import_dir"] = str(folder / "billing")
        p.write_text(json.dumps(raw))
        code, out = run(p, "link-customers")
        self.assertEqual(code, 1)
        self.assertIn("No email address was found.", out)
        (folder / "billing").mkdir()
        (folder / "billing" / "invoices.csv").write_text(
            "Invoice Number,Date Issued,Client Name,Email,Item,Line Total\n"
            f"1001,2024-03-04,Riley Example,{F.RILEY.title()},Desk,111\n1002,2024-03-05,Nobody Here,no@none.example,Desk,111\n")
        code, out = run(p, "link-customers")                                  # from the billing export
        self.assertEqual((code, out), (0, "Customer list: 2 addresses. In this mailbox and now marked as customers: "
                                          "1.\n"))
        (folder / "list.csv").write_text(f"Name,E-mail Address\nRobin Invented,{F.ROBIN}; second@none.example\n")
        raw["customer_list"] = str(folder / "list.csv")
        p.write_text(json.dumps(raw))
        self.assertIn("4 addresses. In this mailbox and now marked as customers: 2.", run(p, "link-customers")[1])
        with contextlib.closing(sqlite3.connect(folder / "mail.sqlite")) as c:
            self.assertEqual(sorted(r[0] for r in c.execute("SELECT addr FROM people WHERE kind = 'customer'")),
                             sorted([F.RILEY, F.ROBIN]))

    def test_one_writer_at_a_time(self):
        p, folder = imported("lock")
        lock = folder / "import.lock"
        lock.write_text(str(os.getpid()))                                    # an import is running (this very process)
        for argv in (("finalize",), ("style",), ("party", "set", "@supply.example", "vendor"), ("link-customers",),
                     ("owner", "Alex S", "alex@shop.example"), ("import", str(M.mbox))):
            with self.assertRaises(SystemExit) as e:
                run(p, *argv)
            self.assertIn("An import is already running", str(e.exception))
        self.assertEqual([run(p, *a)[0] for a in (("party", "list"), ("status",), ("search", "desk"))], [0, 0, 0])
        for left in ("", "999999999", "99999999999999999999999", "what"):     # a lock nobody holds is taken over
            lock.write_text(left)
            self.assertEqual(run(p, "finalize")[0], 0, left)
            self.assertFalse(lock.exists())


class WhatAnEmailHoldsTest(unittest.TestCase):
    """An email is a stranger's text: it can't drive the window it is printed in, or choose where a file goes."""

    def test_control_codes_never_reach_the_window(self):
        self.assertEqual(cli._safe("ok\x1b[2J\x1b]0;title\x07 \x9b31m line\ttab\nnext\r\x00\u202egnp.exe"),
                         "ok [2J ]0;title   31m line\ttab\nnext   gnp.exe")
        p, folder = imported("steer")
        with contextlib.closing(db.connect(folder / "mail.sqlite", write=True)) as c:
            c.execute("UPDATE messages SET subject = 'Hi\x1b[2J there', from_name = 'A\x1b]0;x\x07' WHERE id = 1")
            c.execute("UPDATE people SET name = 'A\x1b]0;x\x07' WHERE addr = ?", (F.RILEY,))
            c.commit()
        out = "".join(run(p, *a)[1] for a in (("show", "1"), ("search", "foldaway"), ("status",),
                                              ("ask", "--no-model", "who emailed me the most"),
                                              ("ask", "--no-model", "first email from riley")))
        self.assertIn("Subject: Hi [2J there", out)
        self.assertNotIn("\x1b", out)
        self.assertNotIn("\x07", out)

    def test_export_writes_one_file_in_the_folder_asked_for(self):
        p, folder = imported("export")
        with contextlib.closing(db.connect(folder / "mail.sqlite", write=True)) as c:
            aid = c.execute("SELECT id FROM attachments WHERE filename = 'notes.txt'").fetchone()["id"]
            c.commit()
        out = folder / "out"
        code, said = run(p, "export", "--attachment", str(aid), "--to", str(out))
        self.assertEqual(code, 0, said)
        self.assertEqual((out / f"{aid}-notes.txt").read_bytes(), b"Leave the crates at the side door.\n")
        self.assertEqual(stat.S_IMODE((out / f"{aid}-notes.txt").stat().st_mode), 0o600)
        code, said = run(p, "export", "1")                                    # a message, into the archive's own folder
        self.assertEqual(code, 0, said)
        self.assertIn(b"Message-ID: <m1@home.example>", (folder / "exports" / "message-1.eml").read_bytes())
        for argv in (("export", "99999"), ("export", "what"), ("export", "--attachment", "99999")):
            self.assertEqual(run(p, *argv), (1, "That message isn't in the mail archive.\n"))
        for hostile in ("é" * 300 + "\x1b[2J/../x.txt", "../../../etc/passwd", "é" * 300, "a." + "é" * 300, "..", "/",
                        "C:\\x\\y.txt", ".hidden\n.txt"):
            with contextlib.closing(db.connect(folder / "mail.sqlite", write=True)) as c:
                c.execute("UPDATE attachments SET filename = ? WHERE id = ?", (hostile, aid))
                c.commit()
            to = scratch("out")
            code, said = run(p, "export", "--attachment", str(aid), "--to", str(to))
            self.assertEqual(code, 0, said)
            made = list(to.iterdir())
            self.assertEqual(len(made), 1, hostile)
            self.assertTrue(made[0].name.startswith(f"{aid}-"))
            self.assertLess(len(made[0].name.encode()), 200)
            self.assertEqual(made[0].read_bytes(), b"Leave the crates at the side door.\n")
        self.assertTrue(cli._file_name("é" * 300 + ".txt").endswith(".txt"))


if __name__ == "__main__":
    unittest.main()
