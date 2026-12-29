"""The hub's check of itself: which years it asks about, and which days are no business days."""
import datetime as dt
import types
import unittest

import _env  # noqa: F401
from zorderz_hub import notes_dates, selfcheck as S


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


if __name__ == "__main__":
    unittest.main()
