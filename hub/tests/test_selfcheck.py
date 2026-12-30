"""The hub's check of itself: which years it asks about, and which days are no business days."""
import contextlib
import datetime as dt
import io
import json
import types
import unittest
from unittest import mock

import _env  # noqa: F401
from _ledger import ledger, make_hub, people
from zorderz_hub import __main__ as cli, notes_dates, selfcheck as S
from zorderz_hub import envelope as E


class DaysTest(unittest.TestCase):
    OWN = notes_dates.read_holidays({"Founders Day": "6-15", "Harvest Monday": "2nd monday of october",
                                     "Last Friday": "last friday of may", "Leap Day": "2-29"})

    def test_closed_days(self):
        self.assertEqual(S.closed_days(2025), {dt.date(2025, 1, 1), dt.date(2025, 12, 25)})
        got = {d for d in S.closed_days(2025, self.OWN) if d and d.year == 2025}
        self.assertEqual(got, {dt.date(2025, 1, 1), dt.date(2025, 12, 25), dt.date(2025, 6, 15), dt.date(2025, 10, 13),
                               dt.date(2025, 5, 30)})

    def test_days_that_have_passed(self):
        fri, tue = dt.date(2025, 10, 10), dt.date(2025, 10, 14)
        self.assertEqual(S.full_business_days_since(fri, tue), 1, "Monday; not the weekend, nor today")
        self.assertEqual(S.full_business_days_since(fri, tue, self.OWN), 0, "the pack's own closed Monday")
        self.assertEqual(S.full_business_days_since(None, tue), 0)

    def test_the_questions_are_about_the_last_finished_year(self):
        asked = S.SelfCheck.questions(dt.date(2027, 2, 3))
        self.assertEqual(asked[0], "Revenue in Q3 2026 vs Q3 2025")
        self.assertTrue(all("2026" in q and "{" not in q for q in asked), asked)

    def test_how_long_a_quiet_spell_may_be(self):
        for said, days in (({}, S.DATA_BUSINESS_DAYS), ({"quiet_business_days": 15}, 15), ({"quiet_business_days": "many"}, S.DATA_BUSINESS_DAYS)):
            hub = types.SimpleNamespace(cfg={"audit_log": "x/audit.jsonl", "selfcheck": said})
            self.assertEqual(S.SelfCheck(hub)._quiet_days(), days)


class NewHubTest(unittest.TestCase):
    """A hub whose numbers nobody has accepted yet."""

    def setUp(self):
        self.hub = make_hub(ledger(people(6, day="2023-05-04") + people(6, "d", day="2024-05-04")))
        self.now = dt.datetime(2025, 9, 15, 9, 0)
        self.check = S.SelfCheck(self.hub, golden=self.hub.audit.path.parent / "golden_numbers.json", clock=lambda: self.now)
        self.check._live_codes = lambda today=None: ([], {})                    # the keys, the feed, and the model: not the point here

    def run_(self, **kw):
        r = self.check.run(**kw)
        return r["problems"], r["facts"]

    def test_the_first_check_alarms_nobody(self):
        """It runs three minutes after the first start, before anybody could have accepted anything."""
        for _ in range(2):
            problems, facts = self.run_()
            self.assertEqual((problems, facts["golden"], facts["baseline_new"]), ([], "not accepted yet", 0))
        self.now += dt.timedelta(days=S.ACCEPT_WITHIN_DAYS, hours=1)
        problems, _ = self.run_()
        self.assertEqual(problems, ["golden_missing"])
        self.assertIn("selfcheck --accept", self.check.attention({"problems": problems, "facts": {}}))

    def test_accepted_numbers_that_are_gone_are_said_at_once(self):
        self.check._answers = lambda today: ({"q": "1"}, [], [])
        self.assertEqual(self.run_(accept=True)[0], [])
        self.check.golden.unlink()
        self.assertEqual(self.run_()[0], ["golden_missing"])

    def test_what_accept_says(self):
        for got, skipped, words in (({"q": "1"}, [], "Baseline: 1 answers accepted"), ({}, ["q"], "The totals of past years are accepted. 1 of the 5 test questions")):
            self.check._answers = lambda today, got=got, skipped=skipped: (got, [], skipped)
            r = self.check.run(accept=True)
            self.assertTrue(r["ok"], r)
            self.assertTrue(cli.accepted_words(r).startswith(words), cli.accepted_words(r))
        self.check._answers = lambda today: ({}, ["q"], [])
        self.assertIn("not a clean run", cli.accepted_words(self.check.run(accept=True)))


class KeyWithADashTest(unittest.TestCase):
    def test_a_public_key_that_begins_with_a_dash(self):
        key = "-" + "A" * 42
        self.assertEqual(len(E.b64d(key)), 32)
        cfg = _env.BASE / "dash.json"
        cfg.write_text("{}", encoding="utf-8")
        with mock.patch.object(cli.config, "load", lambda *a, **k: {"_path": str(cfg)}):
            for words in ([key], ["--", key]):
                out = io.StringIO()
                with contextlib.redirect_stdout(out):
                    self.assertEqual(cli.main(["keys", "site", *words]), 0, out.getvalue())
                self.assertEqual(json.loads(cfg.read_text(encoding="utf-8"))["web_public_keys"], [key])

    def test_other_words_stay_as_they_are(self):
        for argv in (["keys", "status"], ["keys", "site", "--help"], ["keys", "site", "--", "-x"], ["keys", "site", "abc"], ["serve"], []):
            self.assertEqual(cli.key_with_a_dash(argv), argv)


class NoTownTest(unittest.TestCase):
    def test_a_chart_by_town_says_that_no_town_is_known(self):
        owner = {"caller": "ui", "ops": ["run_spec"], "scope": None, "money": True, "by_person": True, "line_items": "all", "kiosk": False}
        for town, said in (("", True), ("Northtown", False)):
            hub = make_hub(ledger(people(6, town=town)))
            r = hub.dispatch({"op": "run_spec", "user": "wp_7", "today": "2025-09-15", "access": owner, "spec": {"measure": "revenue", "split": "area", "periods": ["2025"]}})
            self.assertTrue(r["ok"], r)
            self.assertEqual("None of these jobs names a town" in json.dumps(r["data"]), said, r["data"])


if __name__ == "__main__":
    unittest.main()
