"""What a region pack says about itself, and what the hub assumes when it says nothing: no seasons of its own, no names for its
hazard or its events, no distance-to-the-coast splits without a declared coastline, no coastal side without a width, and no
fact or prospecting ingredient of a layer it does not name."""
import datetime as dt
import unittest

import _env  # noqa: F401
from zorderz_hub import names, pack as pack_mod, places, prospect, region as R, weather, zipfacts as Z
from zorderz_hub.pack import load_pack
from zorderz_hub.understand import prospectread, terms as T, weatherview
from zorderz_hub.understand.when import read_dates

TODAY = dt.date(2026, 11, 5)


class RegionWordsTest(unittest.TestCase):
    def tearDown(self):
        R.set_current(None)

    def test_the_seasons_a_region_names(self):
        R.set_current(R.Region(".", {}))
        w = read_dates("revenue this flood season", TODAY)
        self.assertEqual((w.items, w.notes), ([], []))
        R.set_current(R.Region(".", {"seasons": {"flood season": [3, 5], "Lake fair": [12, 1]}}))
        w = read_dates("revenue this flood season", TODAY)
        self.assertEqual([i.token for i in w.items], ["2026-03..2026-05"])
        self.assertIn("Flood season = March\u2013May, 2026", w.notes)
        self.assertEqual(read_dates("jobs in the lake fair", TODAY).items[0].months, (12, 1))
        R.set_current(R.Region(".", {"seasons": {"flood season": [13, 2]}}))
        self.assertEqual(read_dates("revenue this flood season", TODAY).items, [], "a month that isn't one is refused")
        self.assertEqual([i.months for i in read_dates("revenue in the holidays", TODAY).items], [(11, 12)])

    def test_what_a_regions_layers_are_called(self):
        R.set_current(R.Region(".", {}))
        self.assertEqual(Z.label_of("hazard_top_pct"), "In the top hazard class")
        self.assertEqual((Z.label_of("sightings_q8"), Z.noun_of("sightings_q8")), ("Sightings", "quarters with a sighting"))
        self.assertEqual((Z.label_of("past_event_count"), Z.noun_of("hazard_year")), ("Past events on record", "year of the last event"))
        self.assertEqual(prospect.ingredient_label("hazard_zone"), "In the top hazard class")
        self.assertEqual(prospect.ingredient_label("in_community"), "In a community")
        for key in ("hazard_top", "hazard_second", "hazard"):
            self.assertNotIn(key, R.DEFAULT_LABELS)
        R.set_current(R.Region(".", {"labels": {"hazard_top": "In a flood zone", "sightings": "Heron sightings", "event": "flood",
                                                "events": "floods", "community": "Estate"}}))
        self.assertEqual(Z.label_of("hazard_top_pct"), "In a flood zone")
        self.assertEqual(Z.noun_of("hazard_top_pct"), "share in a flood zone")
        self.assertEqual(Z.noun_of("sightings_q8"), "quarters with heron sightings")
        self.assertEqual(Z.label_of("past_event_pct"), "Homes a past flood reached")
        self.assertEqual(prospect.ingredient_label("hazard_zone"), "In a flood zone")
        self.assertEqual(prospect.ingredient_label("past_event"), "A past flood reached it")
        self.assertEqual(prospect.ingredient_label("in_community"), "In an estate")

    def test_a_hazard_layer_needs_its_classes_named(self):
        reg = R.load({"region_dir": str(names.REGION_DIR)})
        self.assertEqual(Z.hazard_classes(reg.layer("hazard")), {"top": ["AE"], "second": ["X"]}, "the example names them")
        bare = R.Region(".", {"layers": {"hazard": {"kind": "file", "path": "x.json"}}})
        self.assertEqual(Z.hazard_classes(bare.layer("hazard")), {"top": [], "second": []}, "Core assumes no class values")

    def test_a_fact_of_a_layer_is_read_only_where_the_region_has_it(self):
        def facts():
            t = T.build(load_pack(names.PACK_DIR), names.PACK_DIR)
            return {m.value: " ".join(w) for ws in t.phrases.values() for w, m in ws if m.kind == "zipfact"}
        R.set_current(R.Region(".", {}))
        self.assertFalse(set(facts()) & set(T.L.FACT_LAYERS), "no layer, no fact of one")
        self.assertIn("home_value", facts())
        R.set_current(R.Region(".", {"layers": {"hazard": {}, "past_events": {}, "sightings": {"kinds": ["Example heron"]}},
                                     "words": {"hazard": ["flood risk"]}, "labels": {"event": "flood", "events": "floods"}}))
        t = T.build(load_pack(names.PACK_DIR), names.PACK_DIR)
        said = {" ".join(w): m.value for ws in t.phrases.values() for w, m in ws if m.kind == "zipfact"}
        self.assertEqual([said.get(w) for w in ("flood risk", "example heron", "how many floods", "last flood")],
                         ["hazard_pct", "sightings_q8", "past_event_count", "hazard_year"])
        self.assertNotIn("hazard zone", said, "the region's own words stand in place of Core's")
        self.assertNotIn("sales tax rate", said)
        self.assertTrue({"flood", "floods"} <= t.never_correct, "a region's own words are never taken for a slip")

    def test_prospecting_offers_what_the_region_has(self):
        pack = load_pack(names.PACK_DIR)
        R.set_current(R.Region(".", {}))
        self.assertFalse(set(prospect.offered()) & set(prospect.LAYERS))
        self.assertEqual(prospect.which_matters(), "few customers there yet, single-family homes, or close by")
        recipe, notes = prospect.clean_recipe({"ingredients": {"hazard_zone": 1, "owners": 1}}, pack)
        self.assertNotIn("hazard_zone", recipe["ingredients"])
        self.assertEqual(notes, ["In the top hazard class: no data here; left out."])
        self.assertNotIn("near_coast", prospect.vocab(pack)["ingredients"])
        ask = "where should Alex hang door hangers this week, waterfront"
        self.assertEqual(prospectread.read(ask, pack, {})[0], {})
        R.set_current(R.Region(".", {"layers": {"coast": {}}, "words": {"near_coast": ["waterfront"]}}))
        self.assertEqual(prospectread.read(ask, pack, {})[0], {"ingredients": {"near_coast": 1.0}})
        self.assertEqual(prospectread.read("where should Alex hang door hangers, inland", pack, {})[0],
                         {"ingredients": {"far_from_coast": 1.0}})

    def test_what_no_hub_knows_is_said(self):
        self.assertEqual(R.Region(".", {"layers": {"hazard": {}, "rivers": {}}}).problems(),
                         ["region.json: the hub knows no layer named rivers; not read"])
        pack = load_pack(names.PACK_DIR)
        self.assertEqual(prospect.weight_problems(pack), [])
        pack.prospect = {"default_weights": {"owners": 1, "sunshine": 1}, "products": {"benches": {"weights": {"rivers": 1}}}}
        self.assertEqual(prospect.weight_problems(pack),
                         ["rules.yml charts.prospect.default_weights: no ingredient named sunshine; not counted",
                          "rules.yml charts.prospect.products.benches.weights: no ingredient named rivers; not counted"])

    def test_the_regions_own_weather(self):
        R.set_current(R.Region(".", {}))
        self.assertEqual((weather.hot_day(), weatherview.info_of("hot_days")["label"]), (90.0, "Hot days (90\u00b0F or more)"))
        self.assertEqual(weatherview.bands_of("tmax")[1], (20, 30, "20\u201329\u00b0F"))
        self.assertEqual([weatherview.bands_of(k)[0][1] for k in ("tmax", "tavg", "tmin")], [20, 10, 0], "a cold place has bands too")
        self.assertEqual([weatherview.bands_of(k)[-1][0] for k in ("tmax", "tavg", "tmin")], [100, 90, 80])
        R.set_current(R.Region(".", {"weather": {"hot_day": 75, "bands": {"tavg": [40, 60]}}}))
        self.assertEqual(weatherview.info_of("hot_days")["label"], "Hot days (75\u00b0F or more)")
        self.assertEqual([b[2] for b in weatherview.bands_of("tavg")], ["Under 40\u00b0F", "40\u201359\u00b0F", "60\u00b0F and up"])

    def test_coast_splits_need_a_coastline(self):
        p = pack_mod.Pack(place_splits=["tax_area", "coast_band", "coast"])
        R.set_current(R.Region(".", {}))
        self.assertEqual(p.offered_place_splits, ["tax_area"])
        shore = {"layers": {"coast": {"kind": "file", "path": "coast.json"}}}
        R.set_current(R.Region(".", shore))
        self.assertEqual(p.offered_place_splits, ["tax_area", "coast_band"], "coastal needs a width")
        self.assertEqual(places.coast_side(0.1), "(not placed)")
        self.assertEqual([b[1] for b in places.coast_bands()], ["Under 1 mi", "1\u20135 mi", "5\u201310 mi", "10\u201325 mi", "25 mi or more"])
        R.set_current(R.Region(".", {**shore, "coast_side_miles": 2, "coast_bands": [4, "x", 2]}))
        self.assertEqual(p.offered_place_splits, ["tax_area", "coast_band", "coast"])
        self.assertEqual([places.coast_side(m) for m in (1.9, 2, None)], ["Coastal", "Inland", "(not placed)"])
        self.assertEqual([places.coast_band(m) for m in (1, 3, 4)], ["Under 2 mi", "2\u20134 mi", "4 mi or more"])


if __name__ == "__main__":
    unittest.main()
