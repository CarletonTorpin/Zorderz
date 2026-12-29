"""How people write a stretch of time, and that "last month" is the asker's, not the data's. The data here ends on 31 August
2025, today is 15 September."""
import unittest

import _env  # noqa: F401
import _reader
from zorderz_hub.understand import read as R


class Days(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ctx = _reader.context()

    def ask(self, q, **k):
        return R.read(q, self.ctx, **k)

    def periods(self, q):
        r = self.ask(q)
        return r.spec.get("clarify_question") if r.spec.get("intent") == "unsupported" else (r.spec.get("periods") or [None])

    def test_the_words_that_go_by_today(self):
        for q, want in (("revenue last month", ["2025-08"]), ("revenue last quarter", ["2025-Q2"]), ("revenue last year", ["2024"]),
                        ("revenue this quarter", ["qtd"]), ("revenue this year", ["ytd"]), ("revenue in August", ["2025-08"]),
                        ("revenue last summer", ["2025-summer"])):
            with self.subTest(q):
                self.assertEqual(self.periods(q), want)

    def test_a_period_with_no_data_yet_says_so(self):
        for q, what in (("revenue this month", "Sep 2025"), ("jobs this week", "Week of Sep 15, 2025"), ("jobs today", "Sep 15, 2025"),
                        ("jobs yesterday", "Sep 14, 2025"), ("revenue in October 2025", "Oct 2025"), ("jobs since yesterday", "Sep 14, 2025")):
            with self.subTest(q):
                self.assertEqual(self.periods(q), f"There's no data for {what} yet; the data runs to Aug 31, 2025.")

    def test_a_stretch_of_time(self):
        for q, want in (("revenue since May", "2025-05..now"), ("revenue since March 2025", "2025-03..now"), ("jobs since June 15", "2025-06-15..now"),
                        ("revenue from March 2025 on", "2025-03..now"), ("revenue after June 2025", "2025-07..now"), ("revenue after 2024", "2025..now"),
                        ("revenue before 2025", "start..2024"), ("revenue before June 2025", "start..2025-05"), ("revenue until June 2025", "start..2025-06"),
                        ("revenue from March 2025 to June 2025", "2025-03..2025-06"), ("revenue between March and June 2025", "2025-03..2025-06"),
                        ("jobs from March 10 2025 to April 5 2025", "2025-03-10..2025-04-05"), ("jobs from Dec 20 to Jan 5", "2024-12-20..2025-01-05"),
                        ("revenue from May to today", "2025-05..now"), ("revenue from June 2025 to March 2025", "2025-03..2025-06")):
            with self.subTest(q):
                self.assertEqual(self.periods(q), [want])

    def test_what_stays_as_it_was(self):
        self.assertEqual(self.ask("revenue from March to June").spec["months"], [3, 4, 5, 6])                 # every year's
        for q, want in (("revenue from March 2025", ["2025-03"]), ("revenue from 2024 to 2025", ["2024..2025"]), ("revenue since 2024", ["2024..now"]),
                        ("compare March 2025 to June 2025", ["2025-03", "2025-06"]), ("how much did revenue grow from March 2025 to June 2025", ["2025-03", "2025-06"]),
                        ("top 10 march customers", ["2025-03"]), ("may we see revenue", [None])):
            with self.subTest(q):
                self.assertEqual(self.periods(q), want)

    def test_one_day(self):
        for q in ("jobs on March 10", "jobs on the 10th of March", "jobs on 10 March 2025", "jobs 3/10/2025", "jobs 10.3.2025", "jobs 2025-03-10", "jobs March 10, 2025"):
            with self.subTest(q):
                self.assertEqual(self.periods(q), ["2025-03-10"])
        self.assertEqual(self.periods("jobs 25/3/2025"), ["2025-03-25"])
        r = self.ask("jobs on February 30 2025")
        self.assertEqual((r.spec["periods"], r.assumptions), (["2025-02"], ["February has no day 30, so this is all of Feb 2025"]))

    def test_a_hub_that_reads_the_day_first(self):
        import dataclasses
        ctx = dataclasses.replace(self.ctx, day_first=True)
        self.assertEqual(R.read("jobs 3/10/2024", ctx).spec["periods"], ["2024-10-03"])

    def test_the_year_said_once_after_the_last(self):
        for q, want in (("revenue in March and April 2024", ["2024-03", "2024-04"]), ("Q1 vs Q2 2024 revenue", ["2024-Q1", "2024-Q2"]),
                        ("revenue in June, July 2024 and August 2025", ["2024-06", "2024-07", "2025-08"]), ("may revenue", ["2025-05"])):
            with self.subTest(q):
                self.assertEqual(self.periods(q), want)

    def test_how_it_is_drawn(self):
        for q, want in (("revenue since May", "month"), ("jobs from March 10 2025 to April 5 2025", "none"), ("how many jobs since March 2025", "none"),
                        ("revenue by product since June 2025", "none"), ("revenue since 2024", "year"), ("revenue Jan-Mar 2025", "month")):
            with self.subTest(q):
                self.assertEqual(self.ask(q).spec.get("grain"), want)

    def test_this_year_against_last_year_by_month(self):
        s = self.ask("revenue this year compared to last year by month").spec
        self.assertEqual((s["periods"], s.get("overlay"), s["grain"], s.get("compare")), (["2024", "2025"], True, "month", None))
        self.assertEqual(self.ask("revenue this year vs last year").spec.get("compare"), "prior_year")


if __name__ == "__main__":
    unittest.main()
