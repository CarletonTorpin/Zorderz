"""A chart that ran to the end of the data, opened again after the data went on."""
import datetime as dt
import types
import unittest

import _env  # noqa: F401
import _reader
from zorderz_hub.understand import execute, rolling
from zorderz_hub.understand import read as R
from zorderz_hub.understand import spec2 as S

FIRST = _reader.FIRST
MAY, JUNE = dt.date(2025, 5, 3), dt.date(2025, 6, 20)


def asked(q, anchor):
    """(what the website keeps of a question's chart, its answer's windows): only the dates are worked out, nothing is counted."""
    ctx = _reader.context()
    ctx.anchor = ctx.today = anchor
    spec = S.full(R.read(q, ctx).spec)
    ws, _, _ = execute.windows_of(spec, anchor, FIRST)
    kind = "plain" if len(ws) == 1 else "overlay" if spec.get("overlay") else "windows"
    a, b = (min(w.start for w in ws), max(w.end for w in ws)) if kind != "windows" else (ws[-1].start, ws[-1].end)
    public = {"date_from": a.isoformat(), "date_to": b.isoformat(), "title": "T"}
    cmp_ = S.public_compare(kind, ws, public["date_from"], public["date_to"])
    if cmp_:
        public["compare_windows"] = cmp_
    roll = rolling.of(types.SimpleNamespace(kind=kind, windows=ws, spec=spec), public, anchor)
    if roll:
        public["rolling"] = roll
    return public


class Rolling(unittest.TestCase):
    def later(self, q, now=JUNE):
        kept = asked(q, MAY)
        return kept, rolling.again(kept, kept, now, FIRST)

    def test_one_period(self):
        for q, want in (("revenue this year", ("2025-01-01", "2025-06-20")), ("revenue 2025", ("2025-01-01", "2025-06-20")), ("revenue by town", ("2024-03-04", "2025-06-20")),
                        ("revenue in the last 30 days", ("2025-05-22", "2025-06-20")), ("revenue since April", ("2025-04-01", "2025-06-20")),
                        ("revenue this month", ("2025-06-01", "2025-06-20"))):
            with self.subTest(q):
                _kept, now = self.later(q)
                self.assertEqual((now["from"], now["to"]), want)
                self.assertEqual((now["rolling"]["from"], now["rolling"]["to"]), want, "and it goes on from there the next time")

    def test_a_period_that_is_over_stays(self):
        for q in ("revenue in April 2025", "revenue 2024", "revenue last month"):
            with self.subTest(q):
                kept, now = self.later(q)
                self.assertNotIn("rolling", kept)
                self.assertIsNone(now)

    def test_a_comparison(self):
        _kept, now = self.later("revenue this year vs last year")
        self.assertEqual([(w["from"], w["to"]) for w in now["windows"]], [("2024-01-01", "2024-06-20"), ("2025-01-01", "2025-06-20")])
        _kept, now = self.later("revenue this year compared to last year by month")
        self.assertEqual([(w["from"], w["to"]) for w in now["windows"]][1], ("2025-01-01", "2025-06-20"))

    def test_dates_changed_by_hand_stay(self):
        kept = asked("revenue this year", MAY)
        self.assertIsNone(rolling.again(dict(kept, date_from="2025-02-01"), dict(kept, date_from="2025-02-01"), JUNE, FIRST))

    def test_a_chart_saved_before_goes_by_its_title(self):
        def saved(title, a, b):
            v1 = {"title": title, "date_from": a, "date_to": b}
            got = rolling.again(v1, v1, JUNE, FIRST)
            return got and (got["from"], got["to"])
        self.assertEqual(saved("Revenue by town, 2025 to May 3", "2025-01-01", "2025-05-03"), ("2025-01-01", "2025-06-20"))
        self.assertEqual(saved("Jobs, All history (2024\u20132025)", "2024-03-04", "2025-05-03"), ("2024-03-04", "2025-06-20"))
        self.assertEqual(saved("Revenue by month, Last 30 days (Apr 4\u2013May 3, 2025)", "2025-04-04", "2025-05-03"), ("2025-05-22", "2025-06-20"))
        self.assertIsNone(saved("Revenue by town, Apr 2025", "2025-04-01", "2025-04-30"))
        self.assertIsNone(saved("Revenue by town, 2025 to May 3", "2025-02-01", "2025-05-03"))

    def test_nonsense_is_left_out(self):
        kept = asked("revenue this year", MAY)
        for bad in ({"spec": {"periods": ["; drop"]}}, {"spec": {"periods": []}}, {"spec": {"periods": ["ytd"], "measure": "jobs"}}, {"spec": "ytd"}, 7):
            self.assertIsNone(rolling.clean(bad))
            self.assertIsNone(rolling.again(dict(kept, rolling=bad), kept, JUNE, FIRST))


if __name__ == "__main__":
    unittest.main()
