"""The hub's parts (parts.py): how a module adds its ops, its block, its limits, its settings and its commands."""
import argparse
import contextlib
import io
import json
import sqlite3
import tempfile
import types
import unittest
from pathlib import Path

import _env  # noqa: F401
import pandas as pd

from zorderz_hub import __main__ as cli
from zorderz_hub import access as acc
from zorderz_hub import config, names, ops, parts, store
from zorderz_hub.audit import Audit
from zorderz_hub.llm import ModelServer
from zorderz_hub.pack import load_pack
from zorderz_hub.parts import Command, OpError, Part, PartError


def module(*got):
    return types.SimpleNamespace(__name__="made_up", PART=got if len(got) != 1 else got[0])


def echo(hub, body, audit):
    audit["n"] = 1
    return {"echo": body.get("n"), "part": body["_access"]["part"]}


def refuses(hub, body, audit):
    raise OpError("echo_bad")


def breaks(hub, body, audit):
    raise RuntimeError("no words of this leave the hub")


ECHO = Part(name="echo", caller="app:echo", flag="echo_only",
            ops={"echo_read": echo, "echo_refuse": refuses, "echo_break": breaks, "vocab": echo},
            health=lambda hub: {"echo": {"mode": "on"}}, messages={"echo_bad": "That could not be read."},
            extra=lambda raw: {"echo_money": raw.get("money") is True, "money": True},
            body_bytes={"echo_read": 200000, "not_its_own": 9}, config={"mode": "off", "readers": []})
DESK = Part(name="desk", caller="ui", flag="desk_only", ops={"desk_read": echo})


def block(**kw):
    return {"caller": "app:echo", "echo_only": True, "ops": ["health", "echo_read", "vocab", "ask", 7],
            "kiosk": False, **kw}


class Registered(unittest.TestCase):
    """Two made-up parts, taken off again after each test."""

    def setUp(self):
        parts.register_ops(module(ECHO, DESK))
        self.addCleanup(parts.unregister, "echo")
        self.addCleanup(parts.unregister, "desk")


class RegisterTest(unittest.TestCase):
    def refused(self, *got):
        before = parts.registered()
        with self.assertRaises(PartError):
            parts.register_ops(module(*got))
        self.assertEqual(parts.registered(), before)       # all of a module's parts, or none

    def test_what_a_part_must_say(self):
        with self.assertRaises(PartError):
            parts.register_ops(types.SimpleNamespace())
        self.refused("not a part")
        self.refused(Part(name="Bad Name", caller="app:x", flag="x_only"))
        self.refused(Part(name="x", caller="cron", flag="x_only"))
        self.refused(Part(name="x", caller="app:x", flag="x"))
        self.refused(Part(name="x", ops={"x_read": echo}))                          # ops without a caller
        self.refused(Part(name="x", caller="app:x", flag="x_only", ops={"x_read": "echo"}))
        self.refused(Part(name="x", caller="app:x", flag="x_only", ops={"health": echo}))
        self.refused(Part(name="x", caller="ui", flag="x_only", bound=True))        # the screen has its own block
        self.refused(Part(name="x", caller="app:x", flag="x_only", messages={"x_bad": " "}))
        self.refused(Part(name="x", caller="app:x", flag="x_only", messages={"busy": "Something else."}))
        self.refused(Part(name="x", commands=(Command("x", "", run=None),)))
        self.refused(Part(name="x", config=["mode"]))

    def test_the_hubs_own_blocks_stay_its_own(self):
        for flag in ("survey_only", "public_only", "assistant_only"):
            self.refused(Part(name="x", caller="app:x", flag=flag))
        self.refused(Part(name="x", caller="app:ai-workspace", flag="x_only"))

    def test_two_parts_never_share_a_name_a_flag_a_caller_or_an_op(self):
        parts.register_ops(module(ECHO))
        self.addCleanup(parts.unregister, "echo")
        self.refused(Part(name="echo", caller="app:other", flag="other_only"))
        self.refused(Part(name="other", caller="app:other", flag="echo_only"))
        self.refused(Part(name="other", caller="app:echo", flag="other_only"))
        self.refused(Part(name="other", caller="app:other", flag="other_only", ops={"echo_read": echo}))
        self.refused(Part(name="other", caller="app:other", flag="other_only", messages={"echo_bad": "Another."}))
        # the second of a module's two parts is wrong: neither is taken in
        self.refused(Part(name="first", caller="app:first", flag="first_only"), Part(name="echo"))
        # an op named like one of the hub's own is allowed: it is that part's only inside its own block
        parts.register_ops(module(Part(name="other", caller="app:other", flag="other_only", ops={"vocab": echo})))
        parts.unregister("other")

    def test_every_part_this_hub_has_is_declared_well(self):
        self.assertEqual(parts.problems(), [])
        for p in parts.registered():
            self.assertIn(p.name, parts.MODULES)
            if p.caller:
                self.assertTrue(p.health, p.name)          # the website asks every part how it is
        words = [c for p in parts.registered() for c in p.messages]
        for code in words:
            self.assertNotIn("\u2014", ops.message(code))


class BlockTest(Registered):
    def test_the_block_holds_its_ops_and_no_right(self):
        a = acc.parse(block(scope=None, line_items="all", invoices="all", me="AM", accounts=True, by_person=True,
                            compare=True, money=True))
        self.assertEqual(a["ops"], {"health", "echo_read", "vocab"})        # what it asked for and has, no more
        self.assertEqual((a["part"], a["echo_only"], a["echo_money"]), ("echo", True, True))
        self.assertEqual((a["scope"], a["money"], a["by_person"], a["line_items"], a["invoices"], a["me"],
                          a["accounts"], a["compare"]), ([], False, False, "none", "none", None, False, False))

    def test_what_is_denied(self):
        denied = acc.DENY["ops"]
        for raw in (block(echo_only=False), block(echo_only=1), block(echo_only="true"),      # its caller, not its flag
                    block(caller="app:other"), block(caller="ui"), block(caller="bot"),      # its flag, not its caller
                    block(desk_only=True), block(survey_only=True), block(public_only=True),  # two blocks at once
                    block(kiosk=True), {k: v for k, v in block().items() if k != "kiosk"},
                    {"caller": "ui", "made_up_only": True, "ops": ["health", "vocab"], "scope": None, "kiosk": False}):
            a = acc.parse(raw)
            self.assertEqual((a["ops"], a["kiosk"], a.get("part")), (denied, True, None), raw)

    def test_the_person_at_the_screen_keeps_an_ordinary_block(self):
        full = {"caller": "ui", "ops": ["health", "vocab", "desk_read"], "scope": None, "money": True, "kiosk": False}
        a = acc.parse(full)
        self.assertEqual((a["ops"], a["money"], a.get("part")), ({"health", "vocab"}, True, None))
        a = acc.parse(dict(full, desk_only=True))
        self.assertEqual((a["ops"], a["money"], a["part"]), ({"health", "desk_read"}, False, "desk"))

    def test_a_flag_set_to_false_changes_nothing(self):
        a = acc.parse({"caller": "ui", "ops": ["health", "vocab"], "scope": None, "echo_only": False, "kiosk": False})
        self.assertEqual(a["ops"], {"health", "vocab"})

    def test_the_general_helpers_refuse_it(self):
        a = acc.parse(block())
        for fn in (lambda: acc.restrict_spec({"filters": {}}, a, "-"), lambda: acc.restrict_result({"rows": []}, a),
                   lambda: acc.restrict_vocab({"splits": []}, a)):
            with self.assertRaises(acc.Forbidden):
                fn()


class DispatchTest(Registered):
    def setUp(self):
        super().setUp()
        config.write_default()
        cfg = config.load()
        cfg.update(check_keys=False, store=str(_env.BASE / "no-store.sqlite"),
                   audit_log=str(_env.BASE / "parts-audit.jsonl"))
        cfg["places"]["mode"] = cfg["areas"]["mode"] = cfg["weather"]["mode"] = cfg["zipfacts"]["mode"] = "off"
        self.log = Path(cfg["audit_log"])
        self.log.unlink(missing_ok=True)
        self.hub = ops.Hub(cfg, load_pack(cfg["pack_dir"]), ModelServer({"url": "http://127.0.0.1:9"}, token=""),
                           Audit(cfg["audit_log"]))

    def ask(self, op, access=None, **kw):
        return self.hub.dispatch({"op": op, "user": "wp_1", "access": block() if access is None else access, **kw})

    def lines(self):
        return [json.loads(x) for x in self.log.read_text(encoding="utf-8").splitlines()]

    def test_a_part_answers_its_own_ops(self):
        r = self.ask("echo_read", n=5)
        self.assertEqual(r, {"ok": True, "op": "echo_read", "data": {"echo": 5, "part": "echo"}})
        self.assertEqual(self.ask("vocab", n=1)["data"]["part"], "echo")      # its own, not the hub's
        self.assertEqual(self.ask("health")["data"], {"status": "ok", "hub_version": ops.HUB_VERSION,
                                                       "echo": {"mode": "on"}})
        self.assertEqual((self.lines()[0]["n"], self.lines()[0]["caller"], self.lines()[0]["ok"]), (1, "app:echo", True))

    def test_nothing_else_is_reached_from_its_block(self):
        every = [o for o in sorted(acc.ALL_OPS) if o not in ("health", "vocab")] + ["desk_read", "made_up", None, 7,
                                                                                      ["echo_read"], {"a": 1}]
        for op in every:
            r = self.ask(op, access=block(ops=["health"] + [o for o in every if isinstance(o, str)]))
            self.assertEqual(r["error"]["code"], "forbidden", op)
        self.assertEqual(self.ask("echo_refuse")["error"]["code"], "forbidden")        # its own, not granted

    def test_its_ops_never_ride_another_block(self):
        ui = {"caller": "ui", "ops": ["health", "echo_read", "desk_read"], "scope": None, "money": True, "kiosk": False}
        for a in (ui, dict(ui, caller="bot"), dict(ui, caller="app:zest"), dict(ui, caller="cron"), {}):
            self.assertEqual(self.ask("echo_read", access=a)["error"]["code"], "forbidden", a)

    def test_refusals_and_failures(self):
        a = block(ops=["echo_refuse", "echo_break"])
        self.assertEqual(self.ask("echo_refuse", access=a)["error"],
                         {"code": "echo_bad", "message": "That could not be read."})
        r = self.ask("echo_break", access=a)
        self.assertEqual(r["error"], {"code": "internal", "message": ops.MESSAGES["internal"]})
        self.assertEqual(self.lines()[-1]["exc"], "RuntimeError")
        self.assertNotIn("no words", self.log.read_text())
        self.assertEqual(ops.message("nobody_said_this"), ops.MESSAGES["internal"])

    def test_health_that_fails_says_so_and_no_more(self):
        parts.unregister("desk")
        parts.register_ops(module(Part(name="desk", caller="app:desk", flag="desk_only",
                                       health=lambda hub: 1 / 0)))
        r = self.ask("health", access={"caller": "app:desk", "desk_only": True, "ops": ["health"], "kiosk": False})
        self.assertEqual(r["data"], {"status": "ok", "hub_version": ops.HUB_VERSION, "desk": {"mode": "error"}})

    def test_finish_runs_after_every_reply_and_never_for_others(self):
        seen = []
        parts.unregister("desk")
        parts.register_ops(module(Part(name="desk", caller="app:desk", flag="desk_only", ops={"desk_read": echo},
                                       finish=lambda started, op: seen.append((op, len(self.lines()))))))
        mine = {"caller": "app:desk", "desk_only": True, "ops": ["desk_read"], "kiosk": False}
        for op in ("desk_read", "ask", ["x"]):
            self.ask(op, access=mine)
        self.assertEqual(seen, [("desk_read", 1), ("ask", 2), (["x"], 3)])      # each after its audit line
        self.ask("echo_read")
        self.ask("health", access=dict(mine, desk_only=False))
        self.assertEqual(len(seen), 3)

    def test_one_object_per_hub_and_a_limit_of_its_own(self):
        made = []
        self.assertIs(self.hub.once("a", lambda: made.append(1) or made), self.hub.once("a", lambda: made.append(2)))
        self.assertEqual(made, [1])
        self.assertEqual([self.hub.allow("echo", "wp_1", 2) for _ in range(3)], [True, True, False])
        self.assertTrue(self.hub.allow("echo", "wp_2", 2))
        self.assertTrue(self.hub.allow("desk", "wp_1", 2))

    def test_a_user_id_that_is_not_text_still_leaves_its_line(self):
        r = self.hub.dispatch({"op": "echo_read", "user": "wp_\ud83d", "access": block()})
        self.assertTrue(r["ok"], r)
        self.hub.dispatch({"op": "echo_\ud83d", "user": "wp_1", "access": block()})
        self.assertEqual([x["user"] for x in self.lines()], ["wp_\\ud83d", "wp_1"])


class AroundTest(Registered):
    def test_settings_sections(self):
        self.assertEqual(config.defaults()["echo"], {"mode": "off", "readers": []})
        with tempfile.TemporaryDirectory() as d:
            p = Path(d) / "hub.json"
            p.write_text(json.dumps({"echo": {"mode": "on"}}))
            self.assertEqual(config.load(p)["echo"], {"mode": "on", "readers": []})
        self.assertEqual(ECHO.config, {"mode": "off", "readers": []})       # the declaration itself is never changed

    def test_larger_requests_only_for_its_own_ops(self):
        self.assertEqual({k: v for k, v in parts.body_limits({}).items() if k.startswith(("echo", "not"))},
                         {"echo_read": 200000})

    def test_tables_from_the_import(self):
        placed = [("k1", 2, (1.0, 2.0)), ("k2", 0, None)]
        good = pd.DataFrame({"street_key": ["a"], "customers": [3]})
        for fn, tables, said in (
                (lambda cfg, got: ({"desk_counts_clean": good}, {"n": len(got)}), ["desk_counts_clean"], {"n": 2}),
                (lambda cfg, got: ({"desk_counts": good}, None), [], {"error": "PartError"}),
                (lambda cfg, got: ({"lines_clean": good}, None), [], {"error": "PartError"}),
                (lambda cfg, got: ({"desk_clean": pd.DataFrame({"email": ["x"]})}, None), [], {"error": "PartError"}),
                (lambda cfg, got: 1 / 0, [], {"error": "ZeroDivisionError"})):
            parts.unregister("desk")
            parts.register_ops(module(Part(name="desk", at_import=fn)))
            got, meta = parts.import_tables({}, placed)
            self.assertEqual((sorted(k for k in got if k.startswith(("desk", "lines"))), meta["desk"]), (tables, said))

    def test_the_adapter_hands_over_the_points_and_keeps_the_counts(self):
        from zorderz_hub.adapters import billing_csv
        spots = {"100 MAIN ST": (1.0, 2.0, "p1")}
        index = types.SimpleNamespace(locate=lambda street, zip5: spots.get(street),
                                      describe=lambda at: [{"tax_area": "Northtown"}])
        seen = []

        def tables(placed):
            seen.extend(placed)
            return {"desk_counts_clean": pd.DataFrame({"n": [1]}), "lines_clean": None}, {"desk": {"n": 1}}
        with tempfile.TemporaryDirectory() as d:
            (Path(d) / "a.csv").write_text(_env.INVOICES_CSV)
            got, meta = billing_csv.build(d, key=b"k", place_index=index, part_tables=tables)
            plain, before = billing_csv.build(d, key=b"k", place_index=index)
        self.assertEqual(sorted(at for _key, _jobs, at in seen if at), [(1.0, 2.0, "p1")])
        self.assertEqual([(k, j) for k, j, _at in seen], list(zip(got["customers_clean"]["customer_key"],
                                                                  got["customers_clean"]["jobs"])))
        self.assertEqual((meta["parts"], list(got["desk_counts_clean"]["n"])), ({"desk": {"n": 1}}, [1]))
        self.assertEqual(len(got["lines_clean"]), len(plain["lines_clean"]))     # a part never replaces a table
        self.assertNotIn("parts", before)

    def test_a_parts_table_is_read_back_from_the_store(self):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d) / "s.sqlite"
            tables = {k: pd.DataFrame(columns=v) for k, v in store.REQUIRED.items()}
            tables["desk_counts_clean"] = pd.DataFrame({"street_key": ["a"], "customers": [3]})
            tables["lines_clean"] = tables["lines_clean"].assign(rate_cents=[])
            store.save(path, tables, {})
            data = store.load(path)
            self.assertEqual(data.table("desk_counts_clean")["customers"].tolist(), [3])
            self.assertTrue(data.table("never_made_clean").empty)
            with contextlib.closing(sqlite3.connect(path)) as con:
                con.execute("DROP TABLE desk_counts_clean")
                con.commit()
            self.assertTrue(store.load(path).table("desk_counts_clean").empty)

    def test_commands(self):
        ran = []
        parts.unregister("desk")
        parts.register_ops(module(Part(name="desk", commands=(
            Command("desk-ask", "ask the desk", run=lambda cfg, args: ran.append((args.args, args.fast)) or 3,
                    setup=lambda p: (p.add_argument("args", nargs="*"), p.add_argument("--fast", action="store_true")),
                    loose=True),
            Command("places", "a name of the hub's own", run=lambda cfg, args: ran.append("no"))))))
        self.assertEqual(cli.main(["desk-ask", "how", "--fast"]), 3)
        self.assertEqual(cli.main(["desk-ask", "--fast", "how", "many"]), 3)
        self.assertEqual(ran, [(["how"], True), (["how", "many"], True)])
        ap = argparse.ArgumentParser()
        sub = ap.add_subparsers(dest="cmd")
        sub.add_parser("places")
        self.assertEqual([c for c in cli.add_part_commands(sub) if c in ("desk-ask", "places")], ["desk-ask"])
        for argv in (["desk-ask", "how", "--slow"], ["selfcheck", "extra words"]):
            with self.assertRaises(SystemExit), contextlib.redirect_stderr(io.StringIO()):
                cli.main(argv)

    def test_what_runs_beside_the_server(self):
        stopped = []
        keeper = types.SimpleNamespace(stop=lambda: stopped.append(1))
        parts.unregister("desk")
        parts.unregister("echo")
        parts.register_ops(module(Part(name="desk", start=lambda hub: keeper), Part(name="echo", start=lambda hub: 1 / 0)))
        with contextlib.redirect_stderr(io.StringIO()) as said:
            got = parts.start_all(None)
        self.assertIn(keeper, got)
        self.assertIn("'echo' did not start beside the server (ZeroDivisionError)", said.getvalue())
        parts.stop_all([keeper, types.SimpleNamespace(stop=lambda: 1 / 0)])
        self.assertEqual(stopped, [1])

    def test_names_of_the_envelope_are_untouched(self):
        self.assertEqual((names.WEB_PARTY, names.HUB_PARTY), ("zorderz-site", "charts-hub"))


if __name__ == "__main__":
    unittest.main()
