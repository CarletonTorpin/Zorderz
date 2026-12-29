import unittest

import _env  # noqa: F401
import _reader
from zorderz_hub import compute, names
from zorderz_hub.pack import load_pack
from zorderz_hub.spec import normalize, unknown_parts, validate
from zorderz_hub.understand import terms as T


class ExamplePackTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.pack = load_pack(names.PACK_DIR)

    def test_pack_loads_its_own_words(self):
        p = self.pack
        self.assertEqual(p.company_name, "Example Co")
        self.assertIn("Garden lamps", p.products)
        self.assertEqual(p.salespeople, ["AM", "JB", "SR"])
        self.assertEqual(p.zips["00015"], "Midvale")
        self.assertEqual([f["name"] for f in p.families], ["Planters"])
        self.assertIn("tag_brand", p.splits)
        self.assertEqual(p.prospect["origin"]["zip"], "00015")
        self.assertIn("service_install", p.text)

    def test_unit_words_come_from_the_pack(self):
        self.assertEqual(T.unit_words(self.pack), ["benches", "lamps", "mailboxes", "planters"])

    def test_the_pack_names_the_existing_customers_and_what_charts_cannot_count(self):
        self.assertEqual(self.pack.existing_source, "Past customers")
        r = _reader.R.read("new customers vs past customers in 2025", _reader.context())
        self.assertEqual([s["filters"] for s in r.spec["series"]],
                         [{"lead_sources": ["Past customers"]}, {"exclude_lead_sources": ["Past customers"]}])
        r = _reader.R.read("warranty claims by month", _reader.context())
        self.assertEqual((r.spec["intent"], r.reason[:12]), ("unsupported", "Invoices her"))
        problems = []
        self.assertEqual(T._not_in_charts({"not_in_charts": [{"words": ["x"]}, "y", {"words": ["z"], "say": "No.", "fallback": "all"}]},
                                          problems), [])
        self.assertEqual(len(problems), 3)

    def test_two_kinds_of_work_named_together(self):
        for q in ("service vs new install by year", "installs vs repairs in 2025"):
            r = _reader.R.read(q, _reader.context())
            self.assertEqual((r.spec["split"], r.spec["filters"]["work_types"]), ("work_type", ["Installation", "Repairs"]), q)
        pack = load_pack(names.PACK_DIR)
        pack.text = {k: v for k, v in pack.text.items() if k != "service_install"}
        self.assertNotIn("two_kinds", str(T.build(pack, names.PACK_DIR).phrases["service"]))

    def test_a_number_beside_the_packs_own_units_is_a_count(self):
        read = _reader.R.job_size
        self.assertEqual(read("jobs over 5000", self.pack)[0], 5000.0)
        self.assertIsNone(read("jobs over 100 benches", self.pack))
        self.assertEqual(read("jobs over 100 benches")[0], 100.0, "without a pack nobody knows")
        self.assertEqual(read("jobs over 10011", self.pack)[0], 10011.0)

    def test_a_zip_that_is_not_on_the_map_is_said(self):
        for q, unread in (("jobs in 00099 in 2025", ["00099"]), ("jobs in zip 54321", ["54321"]),
                          ("jobs in 00011 in 2025", []), ("jobs over $54321", [])):
            self.assertEqual(_reader.R.read(q, _reader.context()).unread, unread, q)

    def test_two_regions_that_differ_in_the_last_word(self):
        pack = load_pack(names.PACK_DIR)
        pack.regions = dict(pack.regions, **{"Lake Upper": ["Northtown"], "Lake Lower": ["Southport"]})
        r = _reader.R.read("jobs in lake upper vs lower by year", _reader.context(pack=pack))
        self.assertEqual((r.status, r.spec["split"], r.spec["filters"]["regions"]), ("complete", "region", ["Lake Upper", "Lake Lower"]))

    def test_the_schema_knows_every_filter_the_hub_checks(self):
        spec = compute.base_spec(self.pack)
        spec["filters"].update(communities=["Example Ridge"], districts=["Example District"], coast_bands=[])
        self.assertEqual(validate(normalize(spec, self.pack), self.pack), [])

    def test_a_chart_that_names_what_this_hub_has_not(self):
        schema = self.pack.schema()
        old = {"split": "ward", "filters": {"products": ["Benches"], "old_places": ["A"], "older_places": [], "coast_bands": ["3 mi"]}}
        self.assertEqual(unknown_parts(old, self.pack, schema), ["old_places", "3 mi", "ward"])
        self.assertNotIn("older_places", old["filters"], "an empty filter names nothing")
        self.assertEqual(unknown_parts({"split": "none", "filters": {"communities": ["A"], "coast_bands": ["1\u20135 mi"]}},
                                       self.pack, schema), [])

    def test_no_pack_means_not_configured(self):
        empty = load_pack(None)
        self.assertFalse(empty.configured)

    def test_prompts_are_filled_from_the_pack(self):
        prompt = self.pack.spec_prompt()
        self.assertIn("Example Co", prompt)
        self.assertNotIn("{{", prompt)
        self.assertNotIn("{{", self.pack.caption_prompt())


if __name__ == "__main__":
    unittest.main()
