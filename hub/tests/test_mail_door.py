"""The mail archive's door (mail/__init__.py): who gets in, what a refusal says, what each op gives, what is logged."""
import ast
import contextlib
import json
import os
import re
import tempfile
import time
import unittest
from pathlib import Path
from unittest import mock

import _env
import mail_fixture as F
from mail_fixture import ALEX, MAIL_OPS, READER, SAM, STRANGER, FakeModel, call, collect, hub_with
from zorderz_hub import access as acc
from zorderz_hub import config, mail, ops, parts
from zorderz_hub.mail import archive as A
from zorderz_hub.mail import ingest

# an owner's ordinary block: every right of the store's, and no mail
FULL = {"caller": "ui", "ops": ["health", "vocab", "ask", "run_spec", "run_v2", "drill", "list_jobs", "invoice"],
        "scope": None, "money": True, "by_person": True, "line_items": "all", "kiosk": False, "accounts": True,
        "invoices": "all", "me": "AM", "compare": True}
BODY = {"q": "desk", "question": "desk quote", "id": 1, "thread": "g:1001", "job": "x", "series": "volume"}
SHIPPING = "New shipping terms and 2019 price list"


def setUpModule():
    global M
    M = F.made()


def scratch(name="door"):
    return Path(tempfile.mkdtemp(prefix=f"mail-{name}-", dir=_env.BASE))


def one(sql, *args):
    with M.con() as c:
        return c.execute(sql, args).fetchone()


def mid(msgid):
    return one("SELECT id FROM messages WHERE msgid = ?", msgid)["id"]


def code(reply):
    return "ok" if reply["ok"] else reply["error"]["code"]


class DeclarationTest(unittest.TestCase):
    def test_what_the_part_declares(self):
        self.assertIn(mail.PART, parts.registered())
        self.assertEqual((mail.PART.caller, mail.PART.flag, mail.PART.is_bound), ("ui", "mail_only", False))
        self.assertEqual(list(mail.PART.ops), MAIL_OPS)
        self.assertFalse(set(MAIL_OPS) & acc.ALL_OPS)
        for text in mail.MESSAGES.values():
            self.assertNotRegex(text, "[\u2013\u2014]")

    def test_a_new_hub_has_it_off_with_nobody_on_the_list(self):
        made = config.defaults()["mail"]
        self.assertEqual((made["mode"], made["readers"], made["owner_addresses"]), ("off", [], []))
        self.assertEqual(mail.settings({}), mail.DEFAULTS)
        self.assertEqual(mail.settings({"mail": "nonsense"}), mail.DEFAULTS)

    def test_nothing_in_the_package_opens_a_connection(self):
        # the archive's only way out is the reply to a sealed request, and its only model is the hub's local one
        allowed = {"ast", "calendar", "collections", "contextlib", "csv", "datetime", "email", "hashlib", "html",
                   "importlib", "io", "json", "logging", "math", "os", "pathlib", "pypdf", "re", "resource", "secrets",
                   "select", "shutil", "sqlite3", "statistics", "struct", "subprocess", "sys", "tempfile", "threading",
                   "time", "unicodedata", "urllib.parse", "zipfile"}
        inside = {"", "archive", "ask", "attach", "cli", "config", "db", "importer", "ingest", "llm", "names", "parse",
                  "parts", "people", "search", "stats", "style"}
        for p in sorted((_env.HUB / "zorderz_hub" / "mail").glob("*.py")):
            for node in ast.walk(ast.parse(p.read_text(encoding="utf-8"))):
                if isinstance(node, ast.Import):
                    for a in node.names:
                        self.assertIn(a.name if a.name.startswith("urllib") else a.name.split(".")[0], allowed, p.name)
                elif isinstance(node, ast.ImportFrom) and node.level:
                    self.assertIn(node.module or "", inside, p.name)
                elif isinstance(node, ast.ImportFrom):
                    self.assertIn(node.module.split(".")[0], allowed, p.name)


class TheWebsitesBlockTest(unittest.TestCase):
    """The first lock: the block the website sends."""

    def test_it_gives_the_mail_ops_and_health_only(self):
        a = acc.parse(dict(READER, ops=sorted(acc.ALL_OPS) + MAIL_OPS, money=True, scope=None, by_person=True,
                           line_items="all", invoices="all", me="AM", accounts=True, compare=True))
        self.assertEqual(a["ops"], {"health"} | set(MAIL_OPS))
        self.assertEqual((a["mail_only"], a["money"], a["scope"], a["by_person"], a["line_items"], a["invoices"],
                          a["accounts"], a["compare"]), (True, False, [], False, "none", "none", False, False))

    def test_only_the_person_at_the_screen(self):
        for caller in ("bot", "cron", "app:zana", "app:ai-workspace", "nobody", None):
            self.assertFalse(acc.parse(dict(READER, caller=caller))["ops"] & set(MAIL_OPS), caller)
        for raw in (dict(READER, kiosk=True), dict(READER, mail_only="yes"), dict(READER, mail_only=1),
                    dict(READER, survey_only=True), {k: v for k, v in READER.items() if k != "kiosk"}, None):
            self.assertEqual(acc.parse(raw)["ops"], {"health"}, raw)

    def test_no_other_block_ever_carries_a_mail_op(self):
        blocks = [dict(FULL, ops=FULL["ops"] + MAIL_OPS), dict(READER, mail_only=False)]
        blocks += [dict(FULL, ops=MAIL_OPS, caller=c) for c in ("bot", "app:zest", "cron", "app:ai-workspace")]
        blocks += [{"caller": "app:zrp", "survey_only": True, "ops": MAIL_OPS, "kiosk": False},
                   {"caller": "ui", "public_only": True, "ops": MAIL_OPS, "kiosk": False}]
        hub = hub_with()
        for b in blocks:
            self.assertFalse(acc.parse(b)["ops"] & set(MAIL_OPS), b)
            for op in MAIL_OPS:
                self.assertEqual(code(call(hub, op, access=b, **BODY)), "forbidden", (op, b))

    def test_a_careless_floor_one_day_still_carries_none(self):
        every = set(acc.ALL_OPS) | set(MAIL_OPS)
        hub = hub_with()
        for all_ops, want in ((acc.ALL_OPS, "forbidden"), (every, "bad_request")):
            with mock.patch.dict(acc.FLOORS, {k: set(every) for k in acc.FLOORS}), \
                    mock.patch.object(acc, "ALL_OPS", all_ops):
                for caller in ("ui", "bot", "app:zest", "cron"):
                    b = dict(FULL, caller=caller, ops=sorted(every))
                    self.assertEqual(code(call(hub, "mail_search", access=b, **BODY)), want, caller)


class TheHubsOwnListTest(unittest.TestCase):
    """The second lock: this computer's own list, whatever the website says."""

    def test_readers_on_the_list_are_let_in(self):
        hub = hub_with()
        for user in (ALEX, SAM):
            self.assertEqual(call(hub, "mail_status", user=user)["data"]["state"], "ready")

    def test_everyone_else_is_refused_on_every_op(self):
        hub = hub_with()
        for op in MAIL_OPS:
            for user in (STRANGER, "", "wp_", "admin", "wp_7 ", "WP_7", "wp_07x", "wp_7\n", "wp_007", 7, None, ["wp_7"]):
                self.assertEqual(code(call(hub, op, user=user, **BODY)), "forbidden", (op, user))
            # the website's block without the op named
            self.assertEqual(code(call(hub, op, access=dict(READER, ops=["health"]), **BODY)), "forbidden", op)

    def test_a_refusal_says_nothing_about_the_archive(self):
        # off, empty, half read or full, a good request or a broken one: someone who fails either lock is told the same
        half = scratch("half")
        ingest.import_file(half / "mail.sqlite", M.mbox, say=None, limit=5)
        want = (False, "forbidden", ops.MESSAGES["forbidden"])
        for hub in (hub_with(mode="off"), hub_with(dir=str(scratch() / "none")), hub_with(dir=str(half)), hub_with()):
            for op in MAIL_OPS:
                for body in (BODY, {}, {"question": 7, "today": "soon", "series": ["x"], "thread": 7}):
                    for user, access in ((STRANGER, READER), (ALEX, dict(READER, ops=["health"])), (ALEX, FULL)):
                        r = call(hub, op, user=user, access=access, **body)
                        self.assertEqual((r["ok"], r["error"]["code"], r["error"]["message"]), want, op)

    def test_the_door_does_not_lean_on_the_block_parser(self):
        hub = hub_with()
        ok = {"caller": "ui", "kind": "ui", "ops": set(MAIL_OPS), "mail_only": True, "part": "mail"}
        self.assertEqual(mail.op_mail_status(hub, {"_access": ok, "user": ALEX}, {})["state"], "ready")
        without = {k: v for k, v in ok.items() if k != "mail_only"}
        for access, user in ((dict(ok, mail_only=False), ALEX), (dict(ok, mail_only="yes"), ALEX), (without, ALEX),
                             (ok, STRANGER), (ok, ""), (ok, None)):
            for op, fn in mail.PART.ops.items():
                with self.assertRaises(parts.OpError) as e:
                    fn(hub, {**BODY, "today": F.TODAY, "_access": access, "user": user}, {})
                self.assertEqual(e.exception.code, "forbidden", op)

    def test_an_empty_list_is_nobody_and_a_word_that_is_no_id_is_no_reader(self):
        self.assertEqual(code(call(hub_with(readers=()), "mail_status")), "forbidden")
        odd = ("wp_7; --", "7", "*", None, 7, "wp_", "wp_7\n")
        hub = hub_with(readers=odd)
        self.assertEqual(mail.archive_of(hub).readers(), frozenset())
        for user in odd:
            self.assertEqual(code(call(hub, "mail_status", user=user)), "forbidden", user)
        self.assertEqual(mail.archive_of(hub_with(readers="wp_7")).readers(), frozenset())

    def written(self, p, mail, **other):
        """The settings file with this `mail` section (or this text), as if some time had passed since the last one."""
        section = {"dir": str(M.folder), **mail} if isinstance(mail, dict) else mail
        p.write_text(mail if isinstance(mail, str) else json.dumps({**other, "mail": section}))
        self.tick = getattr(self, "tick", time.time_ns()) + 10_000_000
        os.utime(p, ns=(self.tick, self.tick))
        return p

    def test_taking_someone_off_the_list_works_at_once(self):
        p = self.written(scratch("settings") / "hub.json", {"mode": "on", "readers": [ALEX, SAM]}, listen="127.0.0.1")
        hub = hub_with(path=p)
        hub.cfg["mail"]["readers"] = [STRANGER]                               # what is in memory never counts

        def let_in():
            return [u for u in (ALEX, SAM, STRANGER) if call(hub, "mail_status", user=u)["ok"]]
        self.assertEqual(let_in(), [ALEX, SAM])
        self.written(p, {"mode": "on", "readers": [SAM]})
        self.assertEqual(let_in(), [SAM])
        for bad in ("{ not json", "[]", '{"mail": 7}', "{}", {"mode": "on", "readers": "wp_1"},
                    {"mode": "on", "readers": {"wp_1": True}}, {"mode": "on"}):
            self.written(p, bad)                                              # unreadable opens nothing: not the last
            self.assertEqual(let_in(), [], bad)                               # good list, not the one at the start
        self.written(p, {"mode": "on", "readers": [SAM]})
        self.assertEqual(let_in(), [SAM])
        p.unlink()
        self.assertEqual(let_in(), [])                                        # the file is gone: nobody

    def test_turning_it_off_works_at_once(self):
        p = self.written(scratch("settings") / "hub.json", {"mode": "on", "readers": [ALEX]})
        hub = hub_with(path=p)
        self.assertEqual(code(call(hub, "mail_search", q="desk")), "ok")
        for mode in ("off", "ON", True, None, "yes"):
            self.written(p, {"mode": mode, "readers": [ALEX]})
            self.assertEqual(code(call(hub, "mail_search", q="desk")), "mail_off", mode)
            self.assertEqual(call(hub, "health")["data"]["mail"], {"mode": "off"})
        self.assertEqual(call(hub, "mail_status")["data"]["state"], "off")
        self.written(p, {"readers": [ALEX]})                                 # no mode at all: as a new hub has it
        self.assertEqual(code(call(hub, "mail_search", q="desk")), "mail_off")

    def test_every_other_setting_is_the_files_too(self):
        p = self.written(scratch("settings") / "hub.json", {"mode": "on", "readers": [ALEX]})
        hub = hub_with(path=p, lm=FakeModel(["It is prepaid over $999 [1]."] * 2))
        self.assertEqual(call(hub, "mail_status")["data"]["owner"]["name"], "Alex Sample")
        self.written(p, {"mode": "on", "readers": [ALEX], "owner_name": "A. Sample", "answer_model": "mail-model",
                         "sources": 1})
        self.assertEqual(call(hub, "mail_status")["data"]["owner"]["name"], "A. Sample")
        d = call(hub, "mail_ask", question="what did Casey say about the order?")["data"]
        self.assertEqual((len(d["sources"]), collect(hub, d)["model"]), (1, "mail-model"))
        self.written(p, {"mode": "on", "readers": [ALEX], "dir": str(scratch() / "elsewhere")})
        self.assertEqual(code(call(hub, "mail_search", q="desk")), "mail_empty")

    def test_a_hub_whose_settings_file_never_existed_opens_nothing(self):
        self.assertEqual(code(call(hub_with(path=scratch() / "never.json", mode="on", readers=[ALEX]), "mail_status")),
                         "forbidden")


class HealthAndStatesTest(unittest.TestCase):
    def test_health_says_whether_it_is_on_and_nothing_of_what_it_holds(self):
        for hub, mode in ((hub_with(), "on"), (hub_with(mode="off"), "off"), (hub_with(dir=str(scratch() / "no")), "on")):
            r = call(hub, "health", user=STRANGER)["data"]
            self.assertEqual(r, {"status": "ok", "hub_version": ops.HUB_VERSION, "mail": {"mode": mode}})

    def test_off_and_empty(self):
        self.assertEqual(code(call(hub_with(mode="off"), "mail_search", q="desk")), "mail_off")
        empty = hub_with(dir=str(scratch() / "none"))
        self.assertEqual(code(call(empty, "mail_search", q="desk")), "mail_empty")
        self.assertEqual(call(empty, "mail_status")["data"]["state"], "empty")

    def test_until_the_people_are_worked_out_it_answers_nothing(self):
        d = scratch("unfinished")
        index = d / "mail.sqlite"
        ingest.import_file(index, M.mbox, say=None, limit=20)
        hub = hub_with(dir=str(d))
        self.assertEqual(call(hub, "mail_status")["data"]["state"], "importing")
        for op in ("mail_ask", "mail_search", "mail_stats", "mail_people", "mail_message", "mail_style"):
            self.assertEqual(code(call(hub, op, **BODY)), "mail_importing", op)
        ingest.finalize(index, {})
        st = call(hub, "mail_status")["data"]                                # read in part: it answers, and says so
        self.assertEqual((st["state"], st["needs_finalize"]), ("importing", False))
        self.assertTrue(0 < st["partial"] < 100)
        for op, body in (("mail_ask", {"question": "how many emails from Riley"}), ("mail_search", {"q": "desk"})):
            self.assertEqual(call(hub, op, **body)["data"]["partial"], st["partial"], op)
        ingest.import_file(index, M.mbox, say=None)
        self.assertEqual(code(call(hub, "mail_search", q="desk")), "mail_importing")
        ingest.finalize(index, {})
        self.assertIsNone(call(hub, "mail_search", q="desk")["data"]["partial"])
        self.assertEqual(call(hub, "mail_status")["data"]["state"], "ready")


class OpsTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.hub = hub_with()

    def get(self, op, **body):
        r = call(self.hub, op, **body)
        self.assertTrue(r["ok"], r)
        return r["data"]

    def test_status(self):
        d = self.get("mail_status")
        self.assertEqual((d["messages"], d["sent"], d["spam_and_trash"], d["drafts"], d["chats"], d["unreadable"]),
                         (M.facts["written"] - 4, M.facts["sent"], 1, 1, 1, 0))
        self.assertEqual((d["first"], d["last"]), ("2018-02-02", "2021-03-10"))
        self.assertEqual((d["attachments"], d["with_attachments"]), (6, 3))
        self.assertEqual(d["owner"], {"name": "Alex Sample", "addresses": [F.OWNER, F.OWNER_OLD], "from": "sent_label"})
        self.assertEqual((d["sources"][0]["name"], d["sources"][0]["present"]), (M.mbox.name, True))
        self.assertEqual(d["model"], {"name": "main-model", "up": True, "loaded": True})
        self.assertNotIn(str(_env.BASE), json.dumps(d))                       # no path of this computer in a reply

    def test_search(self):
        d = self.get("mail_search", q="freight", filters={"from": "casey", "after": "2019"})
        self.assertEqual([h["subject"] for h in d["hits"]], [SHIPPING])
        self.assertEqual(d["filters"], {"from": ["casey"], "after": "2019-01-01"})
        d = self.get("mail_search", q="", filters={"kind": ["internal", "nonsense"], "in": "sent", "x": 1}, limit=2,
                     collapse=False)
        self.assertEqual((d["total"], len(d["hits"])), (4, 2))
        for bad in ({"q": 5}, {"filters": "x"}, {"limit": "many"}, {"offset": -5}, {"sort": "sideways"}, {"q": "desk\x00"},
                    {"filters": {"from": [1, None, {}], "in": ["sent"], "after": 7}}, {"q": "desk " + "-x " * 300}):
            self.get("mail_search", **{"q": "", **bad})
        arc = mail.archive_of(self.hub)                                       # JSON's Infinity, as a client may send it
        self.assertEqual(len(arc.search({"q": "", "limit": float("inf"), "offset": float("nan")})["hits"]), 20)
        with self.assertRaises(A.MailError):
            arc.message(float("inf"))

    def test_message_thread_and_attachment(self):
        m = self.get("mail_message", id=mid("m5@supply.example"))
        self.assertEqual((m["subject"], m["from"]["addr"], m["direction"], m["in_thread"]),
                         (SHIPPING, F.CASEY, "received", 3))
        self.assertEqual([a["filename"] for a in m["attachment_list"]], ["Example price list 2019.pdf"])
        self.assertIn("freight is prepaid", m["body"])
        aid = one("SELECT id FROM attachments WHERE filename = 'notes.txt'")["id"]
        a = self.get("mail_attachment", id=aid)
        self.assertEqual((a["text"], a["text_state"]), ("Leave the crates at the side door.", "ok"))
        t = self.get("mail_thread", thread=m["thread"])
        self.assertEqual([x["subject"] for x in t["messages"]], [SHIPPING, "Re: " + SHIPPING, "RE: " + SHIPPING])
        self.assertEqual(t["messages"][2]["text"], "Yes, last week's order ships under the old terms.\nCasey")
        for op, body in (("mail_message", {"id": 99999}), ("mail_message", {"id": "x"}), ("mail_message", {}),
                         ("mail_attachment", {"id": 99999}), ("mail_thread", {"thread": "g:none"})):
            self.assertEqual(code(call(self.hub, op, **body)), "mail_not_found", (op, body))
        for thread in (7, "", "x" * 400, None):
            self.assertEqual(code(call(self.hub, "mail_thread", thread=thread)), "mail_bad")

    def test_a_long_message_is_cut_and_says_so(self):
        with mock.patch.object(A, "MAX_TEXT_OUT", 10):
            m = self.get("mail_message", id=mid("m5@supply.example"))
        self.assertEqual((len(m["body"]), m["body_cut"]), (10, True))

    def test_people_style_and_stats(self):
        d = self.get("mail_people", kind="internal")
        self.assertEqual([(p["addr"], p["first"], p["last"]) for p in d["people"]],
                         [(F.JORDAN, "2019-03-05", "2020-09-02")])
        self.assertEqual(d["kinds"], {"self": 2, "internal": 1, "automated": 2, "other": 3})
        self.assertEqual(self.get("mail_people", q="riley%")["total"], 0)
        self.assertEqual([p["addr"] for p in self.get("mail_people", order="name", limit=2)["people"]],
                         [F.OWNER_OLD, F.OWNER])
        self.assertEqual(self.get("mail_style")["style"]["sign_offs"][0], {"text": "thanks,", "messages": 17})
        d = self.get("mail_stats", series="volume", grain="year", by="direction", filters={"with": "riley"})
        self.assertEqual(sum(r[3] for r in d["rows"]), 12)
        self.assertEqual(self.get("mail_stats", series="people", limit=1)["rows"][0][1], F.RILEY)
        for s in ("hours", "weekdays", "reply_times"):
            self.assertTrue(self.get("mail_stats", series=s)["rows"], s)
        for s in ("everything", None, ["volume"], {"volume": 1}):
            self.assertEqual(code(call(self.hub, "mail_stats", series=s)), "mail_bad", s)

    def test_a_failure_leaks_nothing(self):
        with mock.patch.object(A.Archive, "search", side_effect=RuntimeError("the words of an email")):
            r = call(self.hub, "mail_search", q="desk")
        self.assertEqual(r["error"], {"code": "internal", "message": ops.MESSAGES["internal"]})


class AuditTest(unittest.TestCase):
    def test_the_log_holds_no_mail(self):
        hub = hub_with(lm=FakeModel(["The desk comes to $1,111 delivered [1]."]))
        log = Path(hub.audit.path)
        before = log.stat().st_size if log.exists() else 0
        collect(hub, call(hub, "mail_ask", question="what did I quote Riley for the foldaway desk?")["data"])
        m5 = mid("m5@supply.example")
        done = {"mail_ask", "mail_answer"}
        for op, body in (
                ("mail_ask", {"question": "how many emails from Riley in 2019"}),
                ("mail_ask", {"question": "who do I email the most"}), ("mail_search", {"q": "freight prepaid from:casey"}),
                ("mail_search", {"q": "", "filters": {"with": "robin"}}), ("mail_message", {"id": m5}),
                ("mail_thread", {"thread": "g:1002"}),
                ("mail_attachment", {"id": one("SELECT id FROM attachments WHERE message_id = ?", m5)["id"]}),
                ("mail_people", {"q": "riley"}), ("mail_style", {}), ("mail_status", {}),
                ("mail_stats", {"series": "people"}), ("mail_stats", {"series": "volume", "filters": {"from": "casey"}}),
                ("mail_message", {"id": 999999}), ("mail_search", {"q": "from:jordan schedule Thursday"})):
            call(hub, op, **body)
            done.add(op)
        self.assertEqual(done, set(MAIL_OPS))
        text = log.read_text(encoding="utf-8")[before:]
        lines = [json.loads(x) for x in text.splitlines()]
        self.assertGreaterEqual(len(lines), 16)
        words = set()                                        # every word of every name, address, subject and file name
        with M.con() as c:
            for sql in ("SELECT from_addr, from_name, subject, files FROM messages", "SELECT addr, name FROM recipients"):
                for r in c.execute(sql):
                    for v in r:
                        words |= {w.casefold() for w in re.findall(r"[A-Za-z][A-Za-z0-9'-]{3,}", v or "")}
        words |= {"foldaway", "freight", "prepaid", "1,111", "delivered", "thursday"}
        words -= {"mail", "state", "list", "count", "done", "ready", "search", "model", "user", "kind", "rows", "status",
                  "people", "style", "stats", "thread", "message", "answer", "attachment", "attached", "writing", "error",
                  "caller"}
        self.assertEqual(sorted(w for w in words if w in text.casefold()), [])
        for rec in lines:                                    # and nothing but the hub's usual small fields
            self.assertLessEqual(set(rec), {"ts", "op", "user", "caller", "ok", "ms", "error", "state", "rows", "kind",
                                            "status"})
            for k, v in rec.items():
                self.assertNotIsInstance(v, (list, dict), k)
                self.assertLess(len(str(v)), 40, k)


try:
    import nacl  # noqa: F401
    SEALED = True
except ImportError:
    SEALED = False


@unittest.skipUnless(SEALED, "PyNaCl is not installed")
class SealedTest(unittest.TestCase):
    """The whole way: over the hub's front door, sealed both ways."""

    def setUp(self):
        import threading
        from http.server import ThreadingHTTPServer
        from zorderz_hub import names, server
        from zorderz_hub.envelope import Envelope, keygen, public_of
        hub_secret, hub_public = keygen()
        site_secret, site_public = keygen()
        self.assertEqual(public_of(site_secret), site_public)
        self.names = names
        self.site = Envelope(names.WEB_PARTY, site_secret, {names.HUB_PARTY: [hub_public]})
        door = Envelope(names.HUB_PARTY, hub_secret, {names.WEB_PARTY: [site_public]})
        handler = server.make_handler(hub_with(), door, 65536, parts.body_limits({}))
        self.httpd = ThreadingHTTPServer(("127.0.0.1", 0), handler)
        self.httpd.daemon_threads = True
        threading.Thread(target=self.httpd.serve_forever, daemon=True).start()
        self.addCleanup(self.httpd.server_close)
        self.addCleanup(self.httpd.shutdown)

    def post(self, body):
        import http.client
        con = http.client.HTTPConnection("127.0.0.1", self.httpd.server_address[1], timeout=20)
        with contextlib.closing(con):
            con.request("POST", "/v1/rpc", body=json.dumps(body), headers={"Content-Type": "application/json"})
            r = con.getresponse()
            return r.status, r.read()

    def test_an_answer_leaves_sealed_and_a_plain_request_gets_none(self):
        asked = {"op": "mail_search", "user": ALEX, "today": F.TODAY, "access": READER, "q": "freight"}
        box = self.site.seal(self.names.HUB_PARTY, "request", asked)
        status, raw = self.post(box)
        self.assertEqual(status, 200)
        for word in (b"freight", b"casey", b"shipping", b"mail_search"):
            self.assertNotIn(word, raw.lower())
        rid = self.site.open(json.loads(raw), self.names.HUB_PARTY, "response")
        self.assertEqual(rid["body"]["data"]["hits"][0]["subject"], SHIPPING)
        self.assertEqual(self.post(asked), (400, b"rejected"))
        box = self.site.seal(self.names.HUB_PARTY, "request", dict(asked, user=STRANGER))
        reply = self.site.open(json.loads(self.post(box)[1]), self.names.HUB_PARTY, "response")["body"]
        self.assertEqual(code(reply), "forbidden")


if __name__ == "__main__":
    unittest.main()
