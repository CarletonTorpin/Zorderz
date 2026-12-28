"""Questions that count a product's pieces, and what a follow-up changes. Read by the rules alone, on the example pack."""
import unittest

import _env  # noqa: F401
import _reader
from zorderz_hub.understand import read as R


class Counts(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ctx = _reader.context()

    def ask(self, q, previous=None):
        return R.read(q, self.ctx, previous=previous)

    def test_how_many_of_a_product(self):
        """The pack's words for units name products too: the count is that product's, never everything sold."""
        for q, products in (("how many lamps did we sell in 2025", ["Garden lamps"]), ("number of benches by town", ["Benches"]),
                            ("how many stone planters did we sell", ["Stone planters"]), ("mailboxes installed by month", ["Mailboxes"]),
                            ("how many planters in 2025", ["Stone planters", "Wood planters"]), ("lamps per job by year", ["Garden lamps"])):
            with self.subTest(q):
                r = self.ask(q)
                self.assertEqual((r.status, r.spec["measure"], _reader.filters(r, "products")), ("complete", "units", products))
        self.assertEqual(_reader.filters(self.ask("how many units in 2025"), "products"), [])
        self.assertEqual(self.ask("lamps by month").spec["measure"], "revenue")

    def test_new_customers_are_customers(self):
        self.assertEqual(self.ask("how many new customers in 2025").spec["measure"], "customers")
        self.assertEqual(self.ask("revenue from new customers").spec["measure"], "revenue")

    def test_bought_is_no_typing_slip(self):
        r = self.ask("customers who bought both benches and lamps")
        self.assertEqual((r.status, r.corrections), ("complete", []))
        self.assertIn("a customer of any one of these counts", " ".join(r.assumptions))


class FollowUps(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ctx = _reader.context()
        cls.on_screen = R.read("revenue by lead source 2025", cls.ctx).spec

    def then(self, q, previous=None):
        return R.read(q, self.ctx, previous=previous or self.on_screen).spec

    def test_every_word_that_was_read_changes_the_chart(self):
        for q, key, want in (("by weekday", "date_part", "day_of_week"), ("only the top 5", "top_n", 5), ("as percentages", "share", True),
                             ("sideways", "orientation", "horizontal"), ("show the numbers", "labels", "value"), ("vs last year", "compare", "prior_year"),
                             ("compare to last year", "compare", "prior_year"), ("lamps per job", "agg", "per_job"), ("one chart per town", "facet", "area")):
            with self.subTest(q):
                s = self.then(q)
                self.assertEqual(s.get(key), want)
                self.assertEqual((s["periods"], s["split"]), (["2025"], "lead_source"), "the rest of the chart stays")

    def test_a_filter_and_its_opposite(self):
        repairs = R.read("repairs by month 2025", self.ctx).spec
        self.assertEqual(self.then("without repairs", repairs)["filters"], {"exclude_work_types": ["Repairs"]})
        town = R.read("jobs in Northtown by month", self.ctx).spec
        self.assertEqual(self.then("and Eastvale too", town)["filters"]["areas"], ["Northtown", "Eastvale"])
        self.assertEqual(town["filters"]["areas"], ["Northtown"], "the chart on screen is not changed in place")

    def test_from_units_per_job_to_revenue(self):
        s = self.then("revenue by month", R.read("lamps per job by year", self.ctx).spec)
        self.assertEqual((s["measure"], s.get("agg")), ("revenue", None))


if __name__ == "__main__":
    unittest.main()
