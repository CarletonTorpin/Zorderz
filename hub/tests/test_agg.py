"""The totals-only level (agg.py): real totals for one caller, never a row, a name or a figure about a few people.

Every expected number is written here or counted from the made-up jobs themselves, never taken from agg.py. No test
reads this computer's clock (agg.hub_today is TODAY) and no reply waits, except in the tests of the waiting itself.
"""
import datetime as dt
import json
import random
import re
import time
import unittest

import _env  # noqa: F401
from _ledger import TODAY, day, job, ledger, make_hub, people
from zorderz_hub import access as acc
from zorderz_hub import agg, compute, parts, weekly
from zorderz_hub.accounts import Account, Directory
from zorderz_hub.pack import load_pack

AGG = {"caller": "app:zch-agg", "agg_only": True, "ops": ["health", "vocab", "ask", "run_v2"], "kiosk": False,
       "money": True}
OWNER = {"caller": "ui", "ops": ["health", "vocab", "ask", "run_spec", "run_v2", "drill", "list_jobs"], "scope": None,
         "money": True, "by_person": True, "line_items": "all", "kiosk": False, "accounts": True, "invoices": "all",
         "me": "AM", "compare": True}
REFUSED = "Not available at this access level"
LADDER = (100, 250, 500, 750, 1000, 1500, 2000, 2500, 3000, 4000, 5000, 7500, 10000, 15000, 20000, 25000, 50000, 100000)
KEPT = {}


def setUpModule():
    KEPT.update(today=agg.hub_today, floor=agg.FLOOR_SECONDS, deadline=agg.DEADLINE_SECONDS)
    agg.hub_today = lambda: day(TODAY)
    agg.FLOOR_SECONDS = agg.DEADLINE_SECONDS = 0


def tearDownModule():
    agg.hub_today, agg.FLOOR_SECONDS, agg.DEADLINE_SECONDS = KEPT["today"], KEPT["floor"], KEPT["deadline"]


class Level(unittest.TestCase):
    """A hub with the level on, over whatever jobs a test gives it."""
    SETTINGS = {"mode": "on"}

    @classmethod
    def setUpClass(cls):
        cls.hub = make_hub(agg=dict(cls.SETTINGS))
        for key in ("agg caller", "agg"):                     # thousands are asked for here; the limits have their own tests
            cls.hub.allow(key, "nobody", 10 ** 9)

    def over(self, jobs, **kw):
        self.hub.data = ledger(jobs, **kw)
        return self.hub.data

    def call(self, op, access=AGG, today=TODAY, user="wp_7", **kw):
        out = self.hub.dispatch({"op": op, "user": user, "today": today, "access": access, **kw})
        json.dumps(out, allow_nan=False)
        return out

    def run_spec(self, spec, **kw):
        out = self.call("run_v2", spec=spec, **kw)
        self.assertTrue(out["ok"], out)
        return out["data"]

    def ask(self, question, **kw):
        out = self.call("ask", question=question, **kw)
        self.assertTrue(out["ok"], out)
        return out["data"]

    def lines(self):
        return [json.loads(x) for x in self.hub.audit.path.read_text(encoding="utf-8").splitlines()]

    def why(self):
        return self.lines()[-1]["agg"].get("why")

    def rows(self, data):
        return {(p, g): v for p, g, v, small in data["rows"] if small is False}


def text_of(value):
    return json.dumps(value, sort_keys=True, ensure_ascii=False)


# ---------------------------------------------------------------- the block and the switch
class BlockTest(unittest.TestCase):
    def test_the_parts_names(self):
        p = parts.get("agg")
        self.assertEqual((p.caller, p.flag, p.is_bound, sorted(p.ops)), ("app:zch-agg", "agg_only", True,
                                                                         ["ask", "run_v2", "vocab"]))
        self.assertEqual(p.config, {"mode": "off", "min_customers": 5, "start": "2000-01"})

    def test_the_block_holds_four_ops_and_no_right(self):
        a = acc.parse(dict(AGG, ops=list(acc.ALL_OPS), scope=None, by_person=True, line_items="all", invoices="all",
                           me="AM", accounts=True, compare=True))
        self.assertEqual(a["ops"], {"health", "vocab", "ask", "run_v2"})
        self.assertEqual((a["money"], a["agg_money"], a["by_person"], a["line_items"], a["invoices"], a["accounts"],
                          a["scope"]), (False, True, False, "none", "none", False, []))
        for word in (False, None, 1, "yes"):                  # dollars only when the website says exactly true
            self.assertIs(acc.parse(dict(AGG, money=word))["agg_money"], False)

    def test_only_its_caller_and_only_with_the_flag(self):
        for raw in (dict(AGG, agg_only=False), dict(AGG, agg_only=1), dict(AGG, caller="app:zest"),
                    dict(AGG, caller="ui"), dict(AGG, caller="bot"), dict(AGG, public_only=True), dict(AGG, kiosk=True)):
            self.assertEqual(acc.parse(raw)["ops"], {"health"}, raw)
            self.assertTrue(acc.parse(raw)["kiosk"])

    def test_no_ordinary_block_is_one(self):
        self.assertNotIn("agg_money", acc.parse(OWNER))
        self.assertIsNone(acc.parse(OWNER).get("part"))


class SwitchTest(unittest.TestCase):
    def mode(self, section):
        return agg.settings({} if section is None else {"agg": section})["mode"]

    def test_on_only_when_it_says_on(self):
        for section in ("on", " On ", {"mode": "on"}, {"mode": "ON"}, True):
            self.assertEqual(self.mode(section), "on", section)
        for section in (None, {}, "", "off", "of", "yes", False, 1, [], ["on"], {"mode": True}, {"mode": None},
                        {"mode": "onn"}, {"min_customers": 8}, {"mode": "on", "min_customers": "many"},
                        {"mode": "on", "min_customers": True}, {"mode": "on", "start": "last year"},
                        {"mode": "on", "min_customers": float("nan")}):
            self.assertEqual(self.mode(section), "off", section)

    def test_the_least_group_is_five_unless_it_is_raised(self):
        for given, least in ((None, 5), (0, 5), (-3, 5), (5, 5), (4.9, 5), (5.1, 6), ("8", 8), (12, 12)):
            section = {"mode": "on"} if given is None else {"mode": "on", "min_customers": given}
            self.assertEqual(agg.settings({"agg": section})["min_customers"], least, given)

    def test_the_first_month_counted(self):
        self.assertEqual(agg.settings({})["start"], dt.date(2000, 1, 1))
        for given, start in (("2015-06", dt.date(2015, 6, 1)), ("2015", dt.date(2015, 1, 1)), (2015, dt.date(2015, 1, 1))):
            self.assertEqual(agg.settings({"agg": {"mode": "on", "start": given}}), {"mode": "on", "min_customers": 5,
                                                                                     "start": start})

    def test_off_answers_nothing_and_says_so_in_health(self):
        hub = make_hub(ledger(people(9)))                      # as a new hub is: the section says off
        for op, kw in (("vocab", {}), ("ask", {"question": "how many jobs in 2025"}),
                       ("run_v2", {"spec": {"measure": "jobs"}})):
            r = hub.dispatch({"op": op, "user": "wp_7", "today": TODAY, "access": AGG, **kw})
            self.assertEqual((r["ok"], r["data"]["status"], r["data"]["message"]), (True, "not_available", REFUSED))
        r = hub.dispatch({"op": "health", "user": "wp_7", "today": TODAY, "access": AGG})
        self.assertEqual(r["data"]["agg"], {"mode": "off", "min_customers": 5, "reader": True})


class DispatchTest(Level):
    def test_nothing_else_is_reached(self):
        self.over(people(9))
        for op in sorted(acc.ALL_OPS - {"health", "vocab", "ask", "run_v2"}) + ["made_up", None, ["ask"], {"op": "ask"}]:
            r = self.call(op, access=dict(AGG, ops=list(acc.ALL_OPS)))
            self.assertEqual(r["error"]["code"], "forbidden", op)

    def test_an_op_the_website_did_not_grant(self):
        self.over(people(9))
        no_words = dict(AGG, ops=["health", "vocab", "run_v2"])
        self.assertEqual(self.call("ask", access=no_words, question="how many jobs")["error"]["code"], "forbidden")

    def test_the_ordinary_caller_still_gets_charts(self):
        self.over(people(9))
        r = self.call("vocab", access=OWNER)
        self.assertEqual(r["data"]["salespeople"], ["AM", "JB", "SR", "(not recorded)"])
        r = self.call("run_v2", access=OWNER, spec={"measure": "jobs", "split": "salesperson", "periods": ["2025"]})
        self.assertTrue(r["ok"], r)

    def test_health_says_nothing_of_the_store(self):
        self.over(people(9))
        self.assertEqual(self.call("health")["data"], {"status": "ok", "hub_version": agg.HUB_VERSION,
                                                       "agg": {"mode": "on", "min_customers": 5, "reader": True}})
        self.hub.data = None
        self.assertEqual(self.call("health")["data"]["status"], "no_data")
        self.assertEqual(self.call("run_v2", spec={"measure": "jobs"})["error"]["code"], "no_data")

    def test_the_lists_hold_the_packs_words_and_no_person(self):
        self.over(people(9))
        v = self.call("vocab")["data"]
        self.assertEqual([m["key"] for m in v["measures"]], ["jobs", "customers", "units", "revenue", "avg_job"])
        self.assertEqual([s["key"] for s in v["splits"]], ["none", "area", "zip", "product", "tag_brand", "tag_finish"])
        self.assertEqual(v["filters"]["job_sizes"], list(LADDER))
        self.assertEqual((v["years"], v["through"]), ([2000, 2025], "2025-08-31"))
        for word in ("AM", "Alex", "Jordan", "Google", "Acme", "salesperson", "account"):
            self.assertNotIn(f'"{word}', text_of(v))
        no_dollars = self.call("vocab", access=dict(AGG, money=False))["data"]
        self.assertEqual([m["key"] for m in no_dollars["measures"]], ["jobs", "customers", "units"])
        self.assertEqual((no_dollars["filters"]["job_size"], no_dollars["filters"]["job_sizes"]), (False, []))


# ---------------------------------------------------------------- what a spec may say
class CleanTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pack = load_pack(make_hub().cfg["pack_dir"])

    def clean(self, spec, money=True):
        return agg.clean(spec, self.pack, day("2025-08-31"), dt.date(2000, 1, 1), money)

    def refused(self, spec, code=None, money=True):
        with self.assertRaises(agg.Refused) as e:
            self.clean(spec, money)
        if code:
            self.assertEqual(e.exception.code, code, spec)

    def test_what_is_allowed(self):
        got = self.clean({"measure": "revenue", "periods": ["2025"], "grain": "month", "split": "product",
                          "filters": {"areas": ["northtown"], "exclude_products": ["Garden  LAMPS"], "payment": "paid",
                                      "job_min": 500, "regions": []}})
        self.assertEqual(got, {"intent": "chart", "measure": "revenue", "period": "2025", "grain": "month",
                               "split": "product", "filters": {"areas": ["Northtown"], "exclude_products": ["Garden lamps"],
                                                               "payment": "paid", "job_min": 500.0}})
        self.assertEqual(self.clean({"measure": "jobs"})["intent"], "number")
        # a map of towns is jobs by ZIP code, and what only says how a chart is drawn is not used
        got = self.clean({"measure": "jobs", "split": "area", "chart_type": "map", "top_n": 3, "labels": "value"})
        self.assertEqual((got["split"], agg.public(got)), ("zip", {"measure": "jobs", "split": "zip"}))

    def test_anything_else_is_refused(self):
        for spec, code in (({}, "shape"), ([], "shape"), ("jobs", "shape"), ({"measure": "margin"}, "measure"),
                           ({"measure": "jobs", "facet": "area"}, "key_facet"), ({"measure": "jobs", "series": []}, "key_series"),
                           ({"measure": "jobs", "sql": "x"}, "key"), ({"measure": "jobs", "share": True}, "share"),
                           ({"measure": "jobs", "labels": "percent"}, "share"), ({"measure": "jobs", "grain": "week"}, "grain"),
                           ({"measure": "jobs", "split": "salesperson"}, "split"), ({"measure": "jobs", "split": "account"}, "split"),
                           ({"measure": "jobs", "split": "lead_source"}, "split"), ({"measure": "jobs", "split": "tag_other"}, "split"),
                           ({"measure": "jobs", "split": ["area"]}, "split"), ({"measure": "jobs", "intent": "clarify"}, "intent"),
                           ({"measure": "jobs", "periods": ["2024", "2025"]}, "periods"), ({"measure": "jobs", "periods": []}, "periods"),
                           ({"measure": "jobs", "filters": {"salespeople": ["AM"]}}, "filter"),
                           ({"measure": "jobs", "filters": {"customers": ["c1"]}}, "filter"),
                           ({"measure": "jobs", "filters": {"accounts": ["x"]}}, "filter"),
                           ({"measure": "jobs", "filters": {"areas": "Northtown"}}, "filter_areas"),
                           ({"measure": "jobs", "filters": {"areas": ["Northtown"] * 41}}, "filter_areas"),
                           ({"measure": "jobs", "filters": {"areas": [["Northtown"]]}}, "filter_areas"),
                           ({"measure": "jobs", "filters": {"payment": "draft"}}, "filter_payment"),
                           ({"measure": "jobs", "filters": {"areas": ["Alex Example"]}}, "value"),
                           ({"measure": "jobs", "filters": {"zips": ["0001"]}}, "value"),
                           ({"measure": "jobs", "filters": {"zips": ["99999"]}}, "value"),
                           ({"measure": "jobs", "filters": {"zips": ["\uff10\uff10\uff10\uff11\uff11"]}}, "value"),
                           ({"measure": "jobs", "filters": {"tags": ["Brand: Brightline"]}}, "value")):
            with self.subTest(spec=spec):
                self.refused(spec, code)

    def test_a_job_size_is_one_of_the_steps_and_nothing_between(self):
        self.assertEqual(agg.JOB_SIZES, LADDER)
        for n in LADDER:
            self.assertEqual(self.clean({"measure": "jobs", "filters": {"job_min": n}})["filters"], {"job_min": float(n)})
        for n in (99, 101, 500.50, 0, -100, True, "500", float("nan"), float("inf"), 500.01):
            self.refused({"measure": "jobs", "filters": {"job_max": n}}, "job_size")

    def test_periods_are_months_or_longer(self):
        for token in ("all", "ytd", "this_year", "last_12m", "last_3y", "2025", "2025-q1", "2025-h2", "2025-summer", "2025-03",
                      "2023..2025", "..2025", "2024-02..now", "2024.."):
            self.assertEqual(self.clean({"measure": "jobs", "periods": [token]})["period"], token)
        for token in ("mtd", "qtd", "last_30d", "last_2w", "2025-03-14", "2025-w10", "2025-13", "1899", "0000", "..",
                      "2025-03-01..2025-03-02", "yesterday", "\uff12\uff10\uff12\uff15", 2025, None):
            self.refused({"measure": "jobs", "periods": [token]}, "periods")

    def test_without_dollars(self):
        for spec in ({"measure": "revenue"}, {"measure": "avg_job"}, {}, {"measure": "jobs", "filters": {"job_min": 500}}):
            self.refused(spec or {"split": "area"}, "money", money=False)       # no measure at all is revenue
        self.assertEqual(self.clean({"measure": "units"}, money=False)["measure"], "units")

    def test_what_runs_holds_nothing_that_was_not_asked_for(self):
        spec = self.clean({"measure": "jobs", "periods": ["2025"], "split": "area", "filters": {"tags": ["Painted"]}})
        window = agg.window_of("2025", day(TODAY), day("2025-08-31"), dt.date(2000, 1, 1))
        v1 = agg.to_v1(spec, self.pack, window)
        self.assertEqual((v1["facet"], v1["top_n"], v1["split"], v1["filters"]["tags"]), ("none", 0, "area", ["Painted"]))
        self.assertEqual((v1["filters"]["salespeople"], v1["filters"]["accounts"]), ([], []))


# ---------------------------------------------------------------- whole months, by the clock
class MonthsTest(Level):
    def test_the_last_whole_month_is_the_clocks(self):
        for built, here, through in (("2025-09-15T02:10:00", "2025-09-15", "2025-09-14"), ("2025-09-01T00:05:00", "2025-09-15",
                                     "2025-08-31"), ("2025-08-31T23:50:00", "2025-09-15", "2025-08-30"),
                                     ("2025-12-01", "2025-09-15", "2025-09-14")):       # a clock that ran ahead
            self.assertEqual(agg.data_through({"built_at": built}, day(here)), day(through))
        for meta in ({}, None, {"built_at": ""}, {"built_at": "soon"}):
            self.assertIsNone(agg.data_through(meta, day(TODAY)))
        first = dt.date(2000, 1, 1)
        for through, today, end in (("2025-08-30", None, "2025-07-31"), ("2025-08-31", None, "2025-08-31"),
                                    ("2025-09-14", "2025-09-15", "2025-08-31"), ("2025-09-30", "2025-08-02", "2025-07-31")):
            self.assertEqual(agg.whole_months(day(through), first, today and day(today)), (day(end), first))
        with self.assertRaises(agg.Refused):
            agg.whole_months(None, first)
        with self.assertRaises(agg.Refused):
            agg.whole_months(day("2025-01-15"), dt.date(2025, 1, 1))

    def test_no_invoice_decides_which_month_is_whole(self):
        base = people(6, day="2025-06-10")
        spec = {"measure": "jobs", "grain": "month", "periods": ["2025"]}
        self.over(base)
        before = self.run_spec(spec)
        for extra in ("2025-08-30", "2025-09-10", "2026-01-05"):      # near the month's end, this month, post-dated
            self.over(base + [job("late", day=extra)])
            self.assertEqual(self.run_spec(spec), before, extra)
        self.over(base, built=None)
        self.assertEqual(self.run_spec(spec)["status"], "not_available")       # nobody can say what it covers
        self.assertEqual(self.why(), "no_months")

    def test_jobs_of_the_running_month_are_in_no_figure(self):
        self.over(people(6, day="2025-09-02") + people(5, prefix="d", day="2025-08-31"))
        d = self.run_spec({"measure": "jobs"})
        self.assertEqual((d["total"]["jobs"], d["meta"]["through"], d["title"]), (5, "2025-08-31",
                                                                                  "Jobs, All history (to Aug 2025)"))

    def test_periods_as_a_person_means_them(self):
        end, first = day("2025-08-31"), dt.date(2000, 1, 1)
        for token, a, b, label in (("last_1m", "2025-08-01", "2025-08-31", "Last month (Aug 2025)"),
                                   ("last_12m", "2024-09-01", "2025-08-31", "Last 12 months (Sep 2024\u2013Aug 2025)"),
                                   ("last_1y", "2024-01-01", "2024-12-31", "Last year (2024)"),
                                   ("this_year", "2025-01-01", "2025-08-31", "2025 to Aug 31"),
                                   ("ytd", "2025-01-01", "2025-08-31", "2025 to Aug 31"),
                                   ("2025-07..2025-12", "2025-07-01", "2025-08-31", "Jul\u2013Aug 2025"),
                                   ("all", "2000-01-01", "2025-08-31", "All history (to Aug 2025)")):
            w = agg.window_of(token, day(TODAY), end, first)
            self.assertEqual((str(w.start), str(w.end), w.label), (a, b, label), token)
        for token in ("2025-09", "2025-q4", "2026", "2027..now"):               # not over, or not begun
            with self.assertRaises(agg.Refused):
                agg.window_of(token, day(TODAY), end, first)
        with self.assertRaises(agg.Refused):                                    # January: no month of this year is over
            agg.window_of("this_year", day("2026-01-10"), day("2025-12-31"), first)

    def test_a_store_that_is_behind_never_counts_older_months_for_the_last_ones(self):
        self.over(people(6), built="2025-07-20T02:00:00")
        for token in ("last_1m", "last_12m", "last_2y"):
            self.assertEqual(self.run_spec({"measure": "jobs", "periods": [token]})["status"], "not_available")
            self.assertEqual(self.why(), "period")
        self.assertEqual(self.run_spec({"measure": "jobs", "periods": ["2025"]})["title"], "Jobs, 2025 to Jun 30")

    def test_before_the_first_month_reads_as_nobody(self):
        self.over(people(6))
        long_ago, nobody = (self.run_spec({"measure": "jobs", "periods": [y]}) for y in ("1985", "2003"))
        self.assertEqual((long_ago["status"], nobody["status"]), ("small", "small"))
        self.assertEqual({k: v for k, v in long_ago.items() if k not in ("title", "chips", "read_as", "spec")},
                         {k: v for k, v in nobody.items() if k not in ("title", "chips", "read_as", "spec")})

    def test_a_start_of_the_businesss_own(self):
        hub = make_hub(ledger(people(6)), agg={"mode": "on", "start": "2015-06"})
        r = hub.dispatch({"op": "run_v2", "user": "wp_7", "today": TODAY, "access": AGG, "spec": {"measure": "jobs"}})
        self.assertEqual(r["data"]["title"], "Jobs, All history (Jun 2015 to Aug 2025)")
        self.assertEqual(r["data"]["chips"][1]["label"], "All years (Jun 2015 to Aug 2025)")

    def test_the_day_of_a_request_never_runs_ahead(self):
        self.over(people(6))
        spec = {"measure": "jobs", "periods": ["this_year"]}
        self.assertEqual(self.run_spec(spec, today="2031-03-01"), self.run_spec(spec))
        self.assertEqual(self.run_spec(spec, today="not a day"), self.run_spec(spec))
        self.assertEqual(self.run_spec(spec, today="2025-07-04")["title"], "Jobs, 2025 to Jun 30")


# ---------------------------------------------------------------- the small-group rule
class FiguresTest(Level):
    def test_a_small_group_is_absent_in_every_form(self):
        shown = people(6, "n") + people(5, "s", town="Southport", dollars=250)
        replies = []
        for few in (0, 1, 4):
            self.over(shown + people(few, "e", town="Eastvale", dollars=9000))
            replies.append(self.run_spec({"measure": "revenue", "split": "area", "periods": ["2025"]}))
        self.assertEqual(self.rows(replies[0]), {("All", "Northtown"): 600.0, ("All", "Southport"): 1250.0})
        self.assertEqual((replies[0]["groups"], replies[0]["total"]), (["Southport", "Northtown"], {"value": 1850.0}))
        self.assertEqual(replies[0]["notes"], ["A group with fewer than 5 customers is never listed here and is in no total."])
        self.assertEqual(text_of(replies[1]), text_of(replies[0]))
        self.assertEqual(text_of(replies[2]), text_of(replies[0]))
        self.assertEqual(self.lines()[-1]["agg"], {"state": "ok", "hidden": 1, "shown": 2})     # the hub's own log only
        self.over(shown + people(5, "e", town="Eastvale", dollars=9000))
        self.assertIn(("All", "Eastvale"), self.rows(self.run_spec({"measure": "revenue", "split": "area"})))

    def test_a_whole_question_about_a_few_reads_as_one_about_nobody(self):
        spec = {"measure": "customers", "periods": ["2025"], "filters": {"areas": ["Eastvale"]}}
        replies = []
        for few in (0, 1, 4):
            self.over(people(6, "n") + people(few, "e", town="Eastvale"))
            replies.append(self.run_spec(spec))
        self.assertEqual((replies[0]["status"], replies[0]["message"]), ("small", "fewer than 5"))
        self.assertNotIn("rows", replies[0])
        self.assertEqual({text_of(r) for r in replies}, {text_of(replies[0])})
        self.over(people(6, "n") + people(5, "e", town="Eastvale"))
        self.assertEqual(self.run_spec(spec)["total"], {"value": 5, "customers": 5, "jobs": 5, "revenue": 500.0})

    def test_a_table_in_which_nothing_shows_reads_the_same(self):
        spec = {"measure": "jobs", "split": "area", "periods": ["2025"]}
        self.over(people(4, "n") + people(3, "s", town="Southport"))             # seven people, no group of five
        few = self.run_spec(spec)
        self.over(people(6, "x", day="2024-03-01"))
        self.assertEqual((few["status"], text_of(few)), ("small", text_of(self.run_spec(spec))))

    def test_an_error_while_counting_reads_the_same(self):
        spec = {"measure": "jobs", "filters": {"zips": ["00013"], "job_min": 100000}}
        self.over(people(6))
        nobody = self.run_spec(spec)                                             # a ZIP filter over an empty selection
        self.assertEqual(nobody["status"], "small")
        real, compute.group_rows = compute.group_rows, None
        try:
            self.over(people(6))
            with self.assertLogs("zorderz_hub.agg", "WARNING"):
                self.assertEqual(self.run_spec({"measure": "jobs", "split": "area"})["status"], "small")
            self.assertEqual(self.lines()[-1]["agg"], {"state": "small", "error": "TypeError"})
        finally:
            compute.group_rows = real

    def test_people_are_counted_by_household(self):
        self.over([job(f"c{i}", household="h1" if i < 2 else f"x{i}") for i in range(5)])       # five rows, four people
        self.assertEqual(self.run_spec({"measure": "jobs"})["status"], "small")
        self.over([job(f"c{i}", household="h1" if i < 2 else f"x{i}") for i in range(6)])
        self.assertEqual(self.run_spec({"measure": "customers"})["total"]["customers"], 6)      # the figure is Charts' own

    def test_a_line_with_no_customer_is_in_no_figure(self):
        for blank in ("", "nan", "None", " "):
            self.over(people(5) + [job(blank, dollars=7777)])
            self.assertEqual(self.run_spec({"measure": "revenue"})["total"], {"value": 500.0, "customers": 5, "jobs": 5,
                                                                              "revenue": 500.0})
        self.over(people(4) + [job("", dollars=7777)])
        self.assertEqual(self.run_spec({"measure": "jobs"})["status"], "small")

    def test_a_dollar_figure_needs_five_who_paid(self):
        self.over(people(4, dollars=0) + [job("one", dollars=1234.56)])
        self.assertEqual(self.run_spec({"measure": "revenue"})["status"], "small")
        self.assertEqual(self.run_spec({"measure": "avg_job"})["status"], "small")
        d = self.run_spec({"measure": "jobs"})                                   # the count shows, without its dollars
        self.assertEqual(d["total"], {"value": 5, "customers": 5, "jobs": 5})
        self.over(people(4) + [job("one", dollars=300), job("one", dollars=-300)])
        self.assertEqual(self.run_spec({"measure": "revenue"})["status"], "small")               # a refund is no payment

    def test_a_refund_in_a_hidden_month_changes_nothing_that_shows(self):
        april = people(5, day="2025-04-10")
        spec = {"measure": "revenue", "grain": "month", "periods": ["2025"]}
        self.over(april)
        before = self.run_spec(spec)
        self.over(april + [job("c0", day="2025-05-02", dollars=-100)])
        self.assertEqual(self.rows(self.run_spec(spec)), self.rows(before))

    def test_units_are_about_those_who_have_a_count(self):
        self.over(people(5, units=None) + [job("one", units=8)])
        self.assertEqual(self.run_spec({"measure": "units"})["status"], "small")
        self.over(people(5, units=2) + [job("one", units=None)])
        d = self.run_spec({"measure": "units"})
        self.assertEqual((d["total"]["value"], d["notes"]), (10, ["Some jobs have no unit count; they are left blank, not zero."]))
        self.over(people(5, units=3, guessed=True) + people(5, "s", town="Southport", units=2))
        d = self.run_spec({"measure": "units"})
        self.assertEqual((d["total"]["value"], d["notes"]), (25, ["Units include estimates where a line has one price for a whole lot."]))
        self.assertEqual(self.run_spec({"measure": "units", "filters": {"areas": ["Southport"]}})["notes"], [])

    def test_no_total_where_one_customer_can_be_in_two_groups(self):
        both = [job("c0", day="2024-03-01"), job("c1", day="2024-03-01")]
        self.over(people(6) + people(5, "d", day="2024-05-01") + both)
        for spec in ({"measure": "customers", "grain": "year"}, {"measure": "customers", "split": "area", "grain": "year"},
                     {"measure": "customers", "split": "product", "grain": "year"}):
            d = self.run_spec(spec)
            self.assertEqual((d["status"], d["total"]), ("ok", None))
            self.assertIn("There is no total for this table: a job or a customer can be in more than one of its groups.",
                          d["notes"])
        d = self.run_spec({"measure": "jobs", "grain": "year"})                  # a job has one date: the sum of the rows
        self.assertEqual((self.rows(d), d["total"]), ({("2024", "All jobs"): 7, ("2025", "All jobs"): 6}, {"value": 13}))

    def test_products_and_tags(self):
        two = [job("t0", number=50, product=p, dollars=10) for p in ("Garden lamps", "Shelves")]
        self.over(people(5) + people(5, "g", product="Shelves", dollars=20) + two)
        d = self.run_spec({"measure": "jobs", "split": "product"})
        self.assertEqual((self.rows(d), d["total"]), ({("All", "Garden lamps"): 6, ("All", "Shelves"): 6}, None))
        self.assertIn("A job covering two products counts once under each product.", d["notes"])
        d = self.run_spec({"measure": "revenue", "split": "product"})            # a line has one product
        self.assertEqual((self.rows(d), d["total"]), ({("All", "Garden lamps"): 510.0, ("All", "Shelves"): 110.0},
                                                      {"value": 620.0}))
        self.over(people(5, tags="Brand: Brightline; Brand: Northstar; Brand: Brightline") + people(5, "n", tags="Brand: Northstar"))
        d = self.run_spec({"measure": "revenue", "split": "tag_brand"})
        self.assertEqual((self.rows(d), d["total"]), ({("All", "Northstar"): 1000.0, ("All", "Brightline"): 500.0}, None))
        self.assertIn("A job can carry several details, so these groups overlap.", d["notes"])

    def test_average_job(self):
        self.over(people(5, dollars=100) + people(5, "s", town="Southport", dollars=301))
        d = self.run_spec({"measure": "avg_job", "split": "area"})
        self.assertEqual((self.rows(d), d["total"]), ({("All", "Northtown"): 100.0, ("All", "Southport"): 301.0},
                                                      {"value": 201.0}))

    def test_by_zip_code(self):
        self.over(people(5) + people(5, "z", zip5="00014") + people(5, "u", zip5="99999") + people(5, "q", zip5=""))
        d = self.run_spec({"measure": "jobs", "split": "zip"})
        self.assertEqual(self.rows(d), {("All", "00011 Northtown"): 5, ("All", "00014 Westvale"): 5, ("All", "99999"): 5,
                                        ("All", "(no ZIP)"): 5})
        self.assertEqual((d["caption"], d["spec"]), ("Largest: ZIP 99999, 5.", {"measure": "jobs", "split": "zip"}))

    def test_a_group_that_is_not_the_packs_leaves_as_other(self):
        self.over(people(5) + people(3, "a", town="Example Ranch") + people(2, "b", town="Alex Placeholder"))
        d = self.run_spec({"measure": "jobs", "split": "area"})
        self.assertEqual(self.rows(d), {("All", "Northtown"): 5, ("All", "(other)"): 5})        # one group, counted as one
        self.assertEqual(self.lines()[-1]["agg"]["scrubbed"], {"name": 2})
        self.assertNotIn("Ranch", text_of(d))

    def test_too_many_groups_shows_none_of_them(self):
        months = [f"{y}-{m:02d}-05" for y in (2023, 2024) for m in range(1, 13)]
        self.over([j for m in months for j in people(5, m, day=m)])
        spec = {"measure": "jobs", "grain": "month"}
        got = agg.figures(self.hub.data, self.hub.pack, self.v1(spec), "jobs", "none", max_cells=23)
        self.assertEqual(got, {"state": "too_big", "cells": 24})
        d = self.run_spec(spec)
        self.assertEqual((len(d["rows"]), d["periods"][0], d["periods"][-1]), (24, "2023-01", "2024-12"))
        real = agg.figures
        agg.figures = lambda *a, **k: real(*a, **dict(k, max_cells=23))
        try:
            d = self.run_spec(spec)
        finally:
            agg.figures = real
        self.assertEqual((d["status"], d["message"], "rows" in d), ("too_big", agg.TOO_BIG, False))

    def v1(self, raw):
        spec = agg.clean(raw, self.hub.pack, day("2025-08-31"), dt.date(2000, 1, 1))
        return agg.to_v1(spec, self.hub.pack, agg.window_of(spec["period"], day(TODAY), day("2025-08-31"), dt.date(2000, 1, 1)))

    def test_filters_and_a_period(self):
        jobs = people(6, dollars=600) + people(5, "p", dollars=200, status="sent") + people(5, "r", work="Repairs", dollars=600)
        self.over(jobs + people(9, "o", day="2024-02-01"))
        for f, n in (({}, 16), ({"payment": "paid"}, 11), ({"payment": "unpaid"}, 5), ({"job_min": 500}, 11), ({"job_max": 500}, 5),
                     ({"work_types": ["Repairs"]}, 5), ({"exclude_work_types": ["Repairs"]}, 11),
                     ({"exclude_areas": ["Southport"]}, 16), ({"regions": ["North"]}, 16), ({"products": ["Garden lamps"]}, 16)):
            d = self.run_spec({"measure": "jobs", "periods": ["2025"], "filters": f})
            self.assertEqual((d["total"] or {}).get("value"), n, f)

    def test_the_least_group_can_be_raised(self):
        hub = make_hub(ledger(people(7) + people(8, "s", town="Southport")), agg={"mode": "on", "min_customers": 8})
        d = hub.dispatch({"op": "run_v2", "user": "wp_7", "today": TODAY, "access": AGG,
                          "spec": {"measure": "jobs", "split": "area"}})["data"]
        self.assertEqual((d["rows"], d["small_label"], d["meta"]["min_customers"]), ([["All", "Southport", 8, False]],
                                                                                      "fewer than 8", 8))
        self.assertEqual(d["notes"], ["A group with fewer than 8 customers is never listed here and is in no total."])
        self.assertEqual(agg.figures(ledger(people(4)), hub.pack, self.v1({"measure": "jobs"}), "jobs", "none", min_customers=2),
                         {"state": "small"})                                     # and never lowered, whoever asks

    def test_what_a_hidden_group_holds_changes_no_byte(self):
        """Pairs of stores that differ only in groups too small to show: the same replies, whatever is asked."""
        rng = random.Random(7)
        towns, products = ["Northtown", "Southport", "Eastvale"], ["Garden lamps", "Shelves", "Benches"]
        big = [job(f"b{i}", day=f"2025-0{rng.randint(1, 8)}-1{rng.randint(0, 9)}", town=rng.choice(towns[:2]),
                   product=rng.choice(products[:2]), dollars=rng.randint(1, 40) * 25) for i in range(60)]
        specs = [{"measure": m, "split": s, "grain": g} for m in agg.MEASURES for s in ("none", "area", "product")
                 for g in ("none", "month")]
        for turn in range(6):
            replies = []
            for few in (rng.randint(0, 4), rng.randint(0, 4)):
                hidden = [job(f"h{turn}{i}", town="Eastvale", product="Benches", day=f"2025-02-0{i + 1}",
                              dollars=rng.randint(1, 9999)) for i in range(few)]
                self.over(big + hidden)
                replies.append([self.run_spec(dict(s, filters={"exclude_areas": ["Westvale"]})) for s in specs
                                if s["split"] == "area" or s["split"] == "product"])
            for a, b in zip(*replies):
                self.assertEqual({k: v for k, v in a.items() if k != "total"} if a["status"] == "ok" else a["status"],
                                 {k: v for k, v in b.items() if k != "total"} if b["status"] == "ok" else b["status"])
                self.assertEqual(a.get("total"), b.get("total"), a["spec"])


# ---------------------------------------------------------------- questions in words
class AskTest(Level):
    @classmethod
    def setUpClass(cls):
        super().setUpClass()
        cls.data = ledger(people(6, "n") + people(6, "s", town="Southport", product="Shelves", dollars=600)
                          + people(6, "f", day="2024-03-05", tags="Brand: Brightline", work="Repairs"))

    def setUp(self):
        self.hub.data = self.data

    def test_a_question_is_answered_as_it_was_typed(self):
        for q, spec in (
                ("how many jobs in 2025", {"measure": "jobs", "periods": ["2025"]}),
                ("How many distinct customers with a paid job are in Northtown, all years?",
                 {"measure": "customers", "filters": {"areas": ["Northtown"], "payment": "paid"}}),
                ("Revenue by Town in 2025", {"measure": "revenue", "periods": ["2025"], "split": "area"}),
                ("jobs by year", {"measure": "jobs", "grain": "year"}),
                ("revenue by month in 2025", {"measure": "revenue", "periods": ["2025"], "grain": "month"}),
                ("average job by product in 2025", {"measure": "avg_job", "periods": ["2025"], "split": "product"}),
                ("jobs over $500 in Southport", {"measure": "jobs", "filters": {"areas": ["Southport"], "job_min": 500.0}}),
                ("revenue from garden lamps in 2025", {"measure": "revenue", "periods": ["2025"],
                                                     "filters": {"products": ["Garden lamps"]}}),
                ("jobs excluding Northtown in 2025", {"measure": "jobs", "periods": ["2025"],
                                                     "filters": {"exclude_areas": ["Northtown"]}}),
                ("how many repair jobs in 2024", {"measure": "jobs", "periods": ["2024"],
                                                  "filters": {"work_types": ["Repairs"]}}),
                ("revenue by service in 2025", {"measure": "revenue", "periods": ["2025"], "split": "product"}),
                ("jobs in 00012 in 2025", {"measure": "jobs", "periods": ["2025"], "filters": {"zips": ["00012"]}}),
                ("jobs by brand in 2024", {"measure": "jobs", "periods": ["2024"], "split": "tag_brand"}),
                ("show me jobs by town over time", {"measure": "jobs", "grain": "year", "split": "area"})):
            with self.subTest(q=q):
                d = self.ask(q)
                self.assertEqual((d.get("spec"), d["status"] in ("ok", "small")), (spec, True), self.why())

    def test_no_time_split_unless_one_is_asked_for(self):
        self.assertEqual(self.ask("how many jobs, all years")["total"], {"value": 18, "customers": 18, "jobs": 18,
                                                                         "revenue": 4800.0})
        self.assertEqual(len(self.ask("how many jobs each year")["rows"]), 2)

    def test_rows_names_and_single_records_are_refused_before_reading(self):
        for q, code in (("list the customers in Northtown", "rows"), ("export jobs in 2025", "rows"), ("gate codes in Northtown", "rows"),
                        ("top 10 customers", "rows"), ("revenue for each customer", "rows"), ("who paid in 2025", "who"),
                        ("tell me who our customers are", "who"), ("the biggest job in 2025", "one_record"),
                        ("biggest bench jobs in 2025", "one_record"), ("median job", "one_record"), ("that customer", "one_record"),
                        ("job 2025", "numbered"), ("invoice 1001", "numbered"), ("revenue id 2025", "numbered"), ("jobs #12", "signs"),
                        ("jobs today", "short"), ("jobs last week", "short"), ("jobs per day", "short"),
                        ("2024 vs 2025 revenue", "compare"), ("jobs compared to last year", "compare"),
                        ("jobs after 2020", "window"), ("jobs since the start of 2020", "window"), ("revenue 2020 on", "window"),
                        ("jobs != Northtown", "signs"), ("revenue 2025 -Northtown", "signs"), ("jobs in 2025+", "signs"),
                        ("revenue 2020..", "signs"), ("jobs 1\u00bd", "letters"), ("jobs\u200b 2025", "letters"),
                        ("\u0432\u044b\u0440\u0443\u0447\u043a\u0430", "letters"), ("jobs\t2025", "letters")):
            with self.subTest(q=q):
                self.assertEqual(agg.guard(q), code)
                d = self.ask(q)
                self.assertEqual((d["status"], d["message"], self.why()), ("not_available", REFUSED, code))
        for q in ("customers who have a paid job", "jobs over $500", "$10k+ jobs", "revenue from 2020 to 2022", "jobs w/o repairs",
                  "year-to-date revenue", "biggest towns by jobs in 2025"):
            self.assertIsNone(agg.guard(q), q)

    def test_what_is_read_and_not_in_the_answer_is_refused(self):
        for q, code in (("jobs except 2025", "exclude"), ("jobs excluding Northtown and unpaid", "exclude"),
                        ("jobs excluding Northtown jobs over $500", "exclude"), ("revenue excluding the north side", None),
                        ("revenue for each of our customers", "measure"), ("customer revenue in 2025", "measure"),
                        ("jobs for AM in 2025", None), ("jobs from google ads in 2025", None), ("what share of jobs were repairs", None),
                        ("average jobs per month", "average"), ("worst towns by jobs in 2025", "rank"),
                        ("overdue jobs in 2025", "payment"), ("money in for 2025", None), ("jobs by town by product", None),
                        ("all services, not just repairs, in 2025", None), ("customers with more than one job", None),
                        ("total for 2025", "no_measure"), ("repairs in 2024", "no_measure"),
                        ("revenue by town and product in 2025", "key_facet"), ("jobs this month", "periods")):
            with self.subTest(q=q):
                self.assertEqual(self.ask(q)["status"], "not_available")
                if code:
                    self.assertEqual(self.why(), code)

    def test_a_word_that_stands_where_a_name_stands(self):
        for q in ("revenue for An in 2025", "revenue for an in 2025", "revenue for Will", "jobs Bill 2025", "Bill revenue in 2025",
                  "jobs for best by town", "jobs for pie in 2025", "Ring jobs in 2025", "revenue for bill in 2025", "my jobs in 2025",
                  "jobs i sold in 2025", "company revenue in 2025", "could you show revenue", "jobs for mary in 2025",
                  "revenue for Alex Example"):
            with self.subTest(q=q):
                self.assertEqual(self.ask(q)["status"], "not_available")
        for q in ("REVENUE IN 2025", "Jobs By Town In 2025"):                    # all in capitals: a capital means nothing
            self.assertIn(self.ask(q)["status"], ("ok", "small"), self.why())

    def test_every_number_is_placed_whole(self):
        for q in ("the 5th job", "customer 12345", "jobs on 2025-03-14", "top 5 jobs", "jobs in 2025 at 110", "3 jobs in 2025",
                  "jobs in $2025", "jobs over $500.50 in 2025"):
            with self.subTest(q=q):
                self.assertEqual(self.ask(q)["status"], "not_available")
        spec = {"period": "last_24m", "filters": {"zips": ["00011"], "job_min": 500.0, "products": ["Paint 50%", "2B Block"]}}
        for n, placed in (("24", True), ("2", True), ("00011", True), ("11", False), ("500", True), ("50", True), ("4", False),
                          ("2025", False)):
            self.assertEqual(agg.numbers_placed("jobs " + n, spec), placed, n)
        self.assertTrue(agg.numbers_placed("jobs over $500", spec))
        self.assertFalse(agg.numbers_placed("jobs $24", spec))                   # an amount is a job size or nothing

    def test_a_corrected_word_is_a_refusal(self):
        d = self.ask("reveneu in 2025")
        self.assertEqual((d["status"], self.why()), ("not_available", "corrected"))

    def test_every_refusal_is_the_same_bytes(self):
        said = {text_of(self.ask(q)) for q in ("list customers", "revenue for Will", "jobs except 2025", "reveneu 2025", "2024 vs 2025")}
        said |= {text_of(self.run_spec(s)) for s in ({"measure": "margin"}, {"measure": "jobs", "periods": ["2031"]},
                                                     {"measure": "jobs", "filters": {"areas": ["Nowhere"]}})}
        self.assertEqual(said, {text_of({"status": "not_available", "message": REFUSED, "meta": {"hub_version": agg.HUB_VERSION}})})

    def test_the_askers_words_are_never_said_back(self):
        d = self.ask("how many jobs in northtown, please")
        self.assertEqual(d["title"], "Jobs in Northtown, All history (to Aug 2025)")
        self.assertNotIn("please", text_of(d))
        self.assertEqual(d["read_as"], ["Measure: Jobs", "Dates: All history (to Aug 2025)", "Towns: Northtown"])

    def test_bad_requests(self):
        for question in (None, 7, ["jobs"], "", "   ", "x" * 301, "jobs \ud800"):
            self.assertEqual(self.call("ask", question=question)["error"]["code"], "bad_request")
        for spec in (None, [], "jobs", {}):
            self.assertEqual(self.call("run_v2", spec=spec)["error"]["code"], "bad_request")

    def test_the_reader_off_refuses_words_and_still_runs_specs(self):
        self.hub.reader_mode = "off"
        try:
            self.assertEqual(self.ask("how many jobs")["status"], "not_available")
            self.assertEqual(self.why(), "reader_off")
            self.assertEqual(self.run_spec({"measure": "jobs"})["status"], "ok")
            self.assertFalse(self.call("health")["data"]["agg"]["reader"])
        finally:
            self.hub.reader_mode = "on"

    def test_a_reader_that_fails_is_a_refusal(self):
        terms, self.hub.terms = self.hub.terms, object()
        try:
            with self.assertLogs("zorderz_hub.agg", "WARNING"):
                self.assertEqual(self.ask("how many jobs")["status"], "not_available")
            self.assertEqual(self.why(), "reader_error")
        finally:
            self.hub.terms = terms

    def test_a_named_account_is_read_as_if_there_were_none(self):
        """A refusal only when a name is on the business's private list would tell that the account exists."""
        questions = ("jobs in Northtown", "jobs for example rentals", "jobs for other rentals")
        plain = [text_of(self.ask(q)) for q in questions]
        self.assertEqual(plain[1], plain[2])
        kept = self.hub.accounts
        self.hub.accounts = Directory([Account("acct_1", "Example Rentals", ["Example Rentals", "Northtown"])])
        try:
            self.assertTrue(self.hub.accounts.mask("jobs for example rentals")[1])      # it is on the list
            self.assertEqual([text_of(self.ask(q)) for q in questions], plain)
        finally:
            self.hub.accounts = kept


# ---------------------------------------------------------------- what leaves, what is kept, and when
class ReplyTest(Level):
    def test_no_reply_holds_a_key_a_number_of_an_invoice_or_the_data_date(self):
        self.over(people(7, "cust-key-", day="2025-06-17", number=None) + [job("cust-key-1", day="2025-08-29")])
        for r in (self.run_spec({"measure": "revenue", "split": "area", "grain": "month"}), self.run_spec({"measure": "jobs"}),
                  self.call("vocab")["data"], self.call("health")["data"], self.ask("jobs by town in 2025")):
            said = text_of(r)
            for word in ("cust-key", "1001", "1002", "2025-06-17", "2025-08-29", "floor_key", "compute_ms", "data_as_of", "salesperson"):
                self.assertNotIn(word, said)

    def test_without_dollars_no_dollar_leaves(self):
        self.over(people(6, dollars=4321))
        no = dict(AGG, money=False)
        d = self.run_spec({"measure": "jobs", "split": "area"}, access=no)
        self.assertEqual((d["total"], "$" in text_of(d)), ({"value": 6, "customers": 6, "jobs": 6}, False))
        self.assertEqual(self.run_spec({"measure": "revenue"}, access=no)["status"], "not_available")
        self.assertEqual(self.ask("revenue in 2025", access=no)["status"], "not_available")

    def test_the_scan(self):
        scan = agg.Scan(agg.known_words(self.hub.pack), agg.known_labels(self.hub.pack))
        for text, out in (("Jobs in Northtown, 2025", "Jobs in Northtown, 2025"), ("call 555-555-0142", "call [phone]"),
                          ("mail a@example.com", "mail [email]"), ("Revenue for Jordan Placeholder", "Revenue for [name]"),
                          ("Alex", "[name]")):
            self.assertEqual(scan.text(text), out)
        self.assertEqual(scan.counts(), {"email": 1, "name": 2, "phone": 1})
        for name, split, out in (("Northtown", "area", "Northtown"), (" Garden  lamps ", "product", "Garden lamps"),
                                 ("Will May", "area", "(other)"), ("00011 Northtown", "zip", "00011 Northtown"),
                                 ("00011 Alex Place", "zip", "00011"), ("99999", "zip", "99999"), ("(no ZIP)", "zip", "(no ZIP)")):
            self.assertEqual(scan.label(name, split), out)

    def test_the_words_it_may_say_are_the_lists_it_publishes(self):
        words = agg.known_words(self.hub.pack)
        self.assertTrue({"northtown", "brightline", "painted", "distinct"} <= words)
        self.assertFalse({"alex", "jordan", "sam", "acme"} & words)              # in the pack's files, and no word to say

    def test_the_audit_line_and_the_miss_log(self):
        self.over(people(6) + people(2, "e", town="Eastvale"))
        self.ask("jobs by town in 2025")
        line = self.lines()[-1]
        self.assertEqual((line["op"], line["caller"], line["user"], line["ok"], line["rows"], line["agg"]),
                         ("ask", "app:zch-agg", "wp_7", True, 1, {"state": "ok", "hidden": 1, "shown": 1}))
        self.assertNotIn("question", line)
        for q in ("jobs for alex example in 2025", "list alex example"):
            self.ask(q)
        log = self.hub.misses.path.read_text(encoding="utf-8")
        self.assertNotIn("alex", log.lower() + self.hub.audit.path.read_text(encoding="utf-8").lower())
        kept = [json.loads(x) for x in log.splitlines()][-2:]
        self.assertEqual([(e["question"], e["agg"]) for e in kept], [("", "unread"), ("", "rows")])
        report, _counts = self.hub.misses.report(1)
        review, _summary = weekly.build(self.hub.misses.path, days=1)
        for text in (report, review):
            self.assertIn("(a question at the totals-only level, refused: rows)", text)
            self.assertNotIn('""', text)

    def test_whatever_goes_wrong_is_the_one_refusal(self):
        self.over(people(6))
        real, agg.chips = agg.chips, None
        try:
            with self.assertLogs("zorderz_hub.agg", "WARNING"):
                d = self.run_spec({"measure": "jobs"})
        finally:
            agg.chips = real
        self.assertEqual((d["status"], self.lines()[-1]["agg"]), ("not_available", {"state": "refused", "why": "error",
                                                                                    "error": "TypeError"}))


class LimitsAndTimeTest(unittest.TestCase):
    def test_the_caller_and_each_person_have_a_limit_of_their_own(self):
        hub = make_hub(ledger(people(6)), agg={"mode": "on"})

        def code(user, op="run_v2", access=AGG):
            r = hub.dispatch({"op": op, "user": user, "today": TODAY, "access": access, "spec": {"measure": "jobs"}})
            return (r.get("error") or {}).get("code", "ok")
        self.assertEqual({code("wp_1") for _ in range(30)}, {"ok"})              # Charts' own limit for one person: 30
        self.assertEqual(code("wp_1"), "rate_limited")
        self.assertEqual(code("wp_1", "health"), "ok")
        self.assertEqual([code(f"wp_new{i}") for i in range(30)].count("ok"), 29)       # and 60 for the caller as a whole
        self.assertTrue(hub.limiter.allow("wp_1"))                               # the same person's budget on Charts is untouched

    def test_wait_out(self):
        slept = []
        for took, deadline, want in ((0.01, 0.0, 0.24), (0.25, 0.0, 0.0), (0.26, 0.0, 0.24), (0.3, 1.0, 0.7), (1.1, 1.0, 0.15)):
            got = agg.wait_out(100.0, now=100.0 + took, sleep=slept.append, step=0.25, deadline=deadline)
            self.assertAlmostEqual(got, want, places=6)
        self.assertEqual(len(slept), 4)
        self.assertEqual(agg.wait_out(0.0, now=5.0, sleep=slept.append, step=0), 0.0)

    def test_every_reply_to_this_caller_waits_and_no_other_does(self):
        hub = make_hub(ledger(people(6)), agg={"mode": "on"})
        waited, real = [], agg.wait_out
        agg.wait_out = lambda started, **kw: waited.append(kw["deadline"])
        agg.DEADLINE_SECONDS = 1.0
        try:
            for op, kw in (("health", {}), ("vocab", {}), ("ask", {"question": "jobs"}), ("ask", {"question": 7}),
                           ("run_v2", {"spec": {"measure": "jobs"}}), ("drill", {}), (["ask"], {})):
                hub.dispatch({"op": op, "user": "wp_7", "today": TODAY, "access": AGG, **kw})
            self.assertEqual(waited, [0.0, 0.0, 1.0, 1.0, 1.0, 0.0, 0.0])
            hub.dispatch({"op": "vocab", "user": "wp_7", "today": TODAY, "access": OWNER})
            self.assertEqual(len(waited), 7)
        finally:
            agg.wait_out, agg.DEADLINE_SECONDS = real, 0

    def test_a_reply_really_waits(self):
        hub = make_hub(ledger(people(6)), agg={"mode": "on"})
        agg.FLOOR_SECONDS = 0.05
        try:
            t = time.time()
            hub.dispatch({"op": "health", "user": "wp_7", "today": TODAY, "access": AGG})
            self.assertGreaterEqual(time.time() - t, 0.045)
        finally:
            agg.FLOOR_SECONDS = 0


class WordsTest(unittest.TestCase):
    def test_sentences_the_website_knows(self):
        """The website passes on only these sentences (its own list of them): a change here is a change there."""
        self.assertEqual((agg.REFUSAL, agg.SMALL, agg.note_small()), (REFUSED, "fewer than 5",
                         "A group with fewer than 5 customers is never listed here and is in no total."))
        self.assertEqual([agg.NOTE_OVERLAP, agg.NOTE_PRODUCTS, agg.NOTE_NO_TOTAL, agg.NOTE_UNITS, agg.NOTE_NO_UNITS],
                         ["A job can carry several details, so these groups overlap.",
                          "A job covering two products counts once under each product.",
                          "There is no total for this table: a job or a customer can be in more than one of its groups.",
                          "Units include estimates where a line has one price for a whole lot.",
                          "Some jobs have no unit count; they are left blank, not zero."])

    def test_no_long_dash_in_a_sentence_of_this_level(self):
        for text in (agg.REFUSAL, agg.TOO_BIG, agg.note_small(9), agg.NOTE_OVERLAP, agg.NOTE_NO_TOTAL):
            self.assertIsNone(re.search("[\u2013\u2014]", text))


if __name__ == "__main__":
    unittest.main()
