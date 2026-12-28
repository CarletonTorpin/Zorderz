"""The layers only a region pack can explain: what is watched for there (sightings), events of the past from two sources, and the
named communities and districts. Every place and figure is invented."""
import contextlib
import datetime as dt
import json
import sqlite3
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
from zorderz_hub import areas, names, places, points, region as R, streets, walkfacts, zipfacts as Z
from zorderz_hub.understand import zipview

TODAY = dt.date(2026, 11, 5)
NORTH = [[-100.13, 40.12], [-100.07, 40.12], [-100.07, 40.18], [-100.13, 40.18], [-100.13, 40.12]]      # the ZIP 00011
SOUTH = [[-100.13, 40.0], [-100.07, 40.0], [-100.07, 40.06], [-100.13, 40.06], [-100.13, 40.0]]         # the ZIP 00012
AREAS = {"00011": [[NORTH]], "00012": [[SOUTH]]}


def encoded(line):
    """An encoded polyline of [[lon, lat], ...]."""
    out, was = "", (0, 0)
    for lon, lat in line:
        now = (round(lat * 1e5), round(lon * 1e5))
        for a, b in zip(now, was):
            v = (a - b) * 2 if a >= b else -(a - b) * 2 - 1
            while v >= 0x20:
                out += chr((0x20 | (v & 0x1F)) + 63)
                v >>= 5
            out += chr(v + 63)
        was = now
    return out


class Asked:
    """Stands in for the network: every query's answer, and what was asked."""

    def __init__(self, answer):
        self.answer, self.asked = answer, []

    def q(self, url, params):
        self.asked.append((url, params))
        return self.answer

    query = q

    def get(self, url, limit=0):
        self.asked.append((url, {}))
        return json.dumps(self.answer).encode(), None


class LayersTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.folder = Path(self.tmp.name)

    def tearDown(self):
        R.set_current(None)
        self.tmp.cleanup()

    def region(self, layers, **more):
        reg = R.set_current(R.Region(self.folder, {"name": "Example region", "box": [39.98, 40.2, -100.22, -99.98], "layers": layers,
                                                   "timezone": "America/Chicago", **more}))
        return {"region": reg}

    def facts(self, got):
        st = places.Store({"store": str(self.folder / "store.sqlite")})
        st._write_json("sightings.json", got)
        return places.derive(st, AREAS)

    def test_sightings_by_place_and_day(self):
        def seen(day, lon=-100.1, lat=40.15, **more):
            return {"type": "Feature", "properties": {"day": day, **more}, "geometry": {"type": "Point", "coordinates": [lon, lat]}}
        (self.folder / "s.json").write_text(json.dumps({"features": [
            seen("2026-10-21", bird="Heron", n=2), seen("2026-05-02", bird="heron"), seen("2026-10-30", bird="Egret"),
            seen("2026-01-05", bird="Heron", n=0), seen("2020-01-05", bird="Heron"), seen("2026-10-01", bird="Heron", lat=40.09)]}))
        layer = {"kind": "file", "path": "s.json", "fields": {"DATE": "day", "KIND": "bird", "COUNT": "n"}, "kinds": ["Heron"]}
        got = places.fetch_sightings(None, self.region({"sightings": layer}), TODAY)
        facts = self.facts(got)
        self.assertEqual((facts["00011"]["sightings_q8"], facts["00011"]["sighting_kinds"]), (2, ["Heron"]))
        self.assertEqual(facts["00012"]["sightings_q8"], 0, "nobody saw one there: none, not unknown")
        R.current().labels["sighting_area"] = "Bird watch"
        profile = {i["key"]: (i["label"], i["text"]) for i in zipview.profile_of(facts, None, "00011")["facts"]}
        self.assertEqual(profile["sightings_q8"], ("Sightings", "2 of 8"))
        self.assertEqual(profile["sighting_area"], ("Bird watch", "Heron lately"))
        with self.assertRaisesRegex(places.PlacesError, "a day the hub can read"):
            layer["fields"]["DATE"] = "bird"
            places.fetch_sightings(None, self.region({"sightings": layer}), TODAY)

    def test_sightings_as_a_history_of_each_area(self):
        def area(name, ring, history, by="Lake office"):
            return {"info": {"place": name, "by": by, "seen": history}, "geometry": {"parts": [{"line": encoded(ring), "id": "~~~~~~~~~~~~"}]}}
        feed = Asked({"answer": {"rows": [
            area("Upper", NORTH, {"Heron": [0] * 8 + [1, 0, 1], "none": [1] * 11}),
            area("Elsewhere", NORTH, {"Heron": [1] * 11}, by="Next county"), area("Lower", SOUTH, {"Heron": [1] + [0] * 10})]}})
        layer = {"kind": "json", "url": "https://lake.example/feed", "items": "answer.rows", "outline": "encoded:line",
                 "fields": {"AREA": "info.place", "SERIES": "info.seen"}, "since": [2024, 1], "kinds": ["Heron"],
                 "prefer": {"info.by": "lake"}}
        got = places.fetch_sightings(feed, self.region({"sightings": layer}), TODAY)
        self.assertEqual(places.quarter_name(got["last"]), "Q3 2026")
        facts = self.facts(got)
        self.assertEqual([facts["00011"][k] for k in ("sighting_area", "sightings_q8", "sighting_kinds")], ["Upper", 2, ["Heron"]],
                         "where two overlap, the preferred one")
        self.assertEqual([facts["00012"][k] for k in ("sighting_area", "sightings_q8", "sighting_kinds")], ["Lower", 0, []])
        self.assertEqual(zipview.profile_of(facts, None, "00012")["facts"][-1]["text"], "Lower: none lately")
        with self.assertRaisesRegex(places.PlacesError, "since"):
            places.fetch_sightings(feed, self.region({"sightings": {**layer, "since": None}}), TODAY)

    def test_events_after_the_regions_own_list_come_from_a_second_source(self):
        def event(name, when, key):
            return {"attributes": {"title": name, "size": 12.34, "began": when, "nr": key}, "geometry": {"rings": [NORTH]}}
        july = int(dt.datetime(2026, 7, 4, 18, tzinfo=dt.timezone.utc).timestamp() * 1000)
        f = Asked({"features": [event("BIG FLOOD", july, "a"), event("BIG FLOOD", july, "a"), event("KNOWN", july, "b"),
                                event("OLD", 0, "c"), event("NO DAY", None, "d")]})
        layer = {"url": "https://gis.example/0", "where": "type = 'flood'",
                 "fields": {"NAME": "title", "SIZE": "size", "START": "began", "ID": "nr"}}
        got = places.fetch_recent_events(f, self.region({"recent_events": layer}), 2024, [{"name": "Known", "year": 2026}])
        self.assertEqual([(x["name"], x["year"], x["size"], x["started"], x["source"]) for x in got],
                         [("Big Flood", 2026, 12.3, "2026-07-04", "recent")])
        asked = f.asked[0][1]
        self.assertEqual((asked["outFields"], asked["where"]),
                         ("nr,title,size,began", "(type = 'flood') AND (began >= TIMESTAMP '2025-01-01 06:00:00')"))
        with self.assertRaisesRegex(places.PlacesError, "START"):
            places.fetch_recent_events(f, self.region({"recent_events": {"url": "https://gis.example/0"}}), 2024)
        self.assertEqual(places.fetch_recent_events(f, self.region({}), 2024), [])

    def test_a_field_the_layer_does_not_have_is_not_asked_for(self):
        spec = {"url": "https://gis.example/1", "fields": {"NAME": "title", "TOWN": "place", "YEAR": "since", "SIZE": "members"}}
        point = {"attributes": {"title": "Oak Village", "place": "Westvale", "since": 2001, "members": 100}, "geometry": {"x": -100.1, "y": 40.1}}

        def read(fields):
            f = Asked({"features": [point]})
            lay = self.region({"communities": {**spec, "fields": {**spec["fields"], **fields}}})["region"].layer("communities")
            return areas.fetch_communities(f, {"communities_layer": lay, "place": "Westvale"})[0], f.asked[0][1]["outFields"]
        got, asked = read({})
        self.assertEqual((got["name"], got["town"], got["year"], got["size"], asked),
                         ("Oak Village", "Westvale", "2001", 100, "OBJECTID,title,members,place,since"))
        got, asked = read({"YEAR": "", "SIZE": None})
        self.assertEqual((got["name"], got["year"], got["size"], asked), ("Oak Village", None, None, "OBJECTID,title,place"))

    def test_an_address_file_of_an_earlier_hub_is_read_under_todays_names(self):
        p = self.folder / "points.sqlite"
        with contextlib.closing(sqlite3.connect(p)) as con:
            con.executescript("CREATE TABLE cpts (oid INTEGER PRIMARY KEY, num REAL, frac TEXT, pdir TEXT, name TEXT, postd TEXT, sfx TEXT, "
                              "unit TEXT, jur TEXT, zip TEXT, seg INTEGER, apn TEXT, community TEXT, atype TEXT, lon REAL, lat REAL);"
                              "INSERT INTO cpts VALUES (1, 12, '', 'N', 'OAK', '', 'LN', '', 'EX', '00011', 7, 'P-1', 'Westvale', 'home', -100.1, 40.1);")
        pts = points.Points(p)
        try:
            a = pts.query({"num": 12, "name": "OAK"})["features"][0]["attributes"]
        finally:
            pts.close()
        self.assertEqual({k: a[k] for k in ("predir", "suffix", "juris", "segment", "parcel", "kind", "community", "zip")},
                         {"predir": "N", "suffix": "LN", "juris": "EX", "segment": 7, "parcel": "P-1", "kind": "home",
                          "community": "Westvale", "zip": "00011"})
        near = streets.StreetPoints(p)
        try:
            self.assertEqual(near.street_of(-100.1, 40.1, "P-1"), {"key": "n oak ln", "zip": "00011", "name": "N OAK LN", "seg": 7, "num": 12.0})
        finally:
            near.close()
        self.assertEqual(walkfacts.home_counts(self.folder), {7: 1})

    def test_which_homes_belong_to_a_community(self):
        cfg = {"store": str(self.folder / "hub" / "store.sqlite"), "region_dir": str(names.REGION_DIR)}
        up = areas.Updater(cfg)
        self.assertEqual(up.run_once(force=True)["error"], "")
        rows, columns = areas.export_rows(up.store, {("community", "Westvale Ridge"): {"customers": 1, "jobs": 2, "revenue": 3.0}})
        one, district = rows
        self.assertEqual((one["kind"], one["town"], one["year"], one["size"], one["drawn"], one["district"]),
                         ("Neighborhood association", "Westvale", None, None, "outline", "Example Lake Park District"),
                         "the example's list says that it has no year and no size")
        self.assertEqual((columns[-1], one["meets"]), ("meets", "first Monday of the month"), "the region's own details are columns")
        self.assertEqual((district["kind"], district["website"], district["our_jobs"]), ("Park district", "https://example.com", None))
        self.assertGreater(district["homes"], one["homes"])
        self.assertTrue(up.run_once()["unchanged"])

    def test_facts_kept_from_an_earlier_shape_are_left_behind(self):
        cfg = {"store": str(self.folder / "store.sqlite"), "region_dir": str(names.REGION_DIR)}
        st = Z.Store(cfg)
        st.write({"version": 1, "zips": {"00011": {"income": 1.0, "unknown_pct": 9.0}}, "parts": {"unknown": "2026-01-01T00:00:00"}})

        def offline(url, rng):
            raise Z.FactsError("offline")
        got = Z.Updater(cfg, store=st, fetcher=Z.Fetcher(pause=0, opener=offline)).run_once(today=TODAY)
        self.assertEqual(sorted(got["errors"]), ["acs", "gazetteer"], "the hazard layer is a file")
        new = st.facts()
        self.assertEqual((new["version"], list(new["parts"]), new["hazard"]["label"]), (2, ["hazard"], "Example flood zones (invented)"))
        self.assertEqual((new["zips"]["00011"]["income"], new["zips"]["00014"]["hazard_top_pct"] > 0), (1.0, True))
        self.assertNotIn("unknown_pct", new["zips"]["00011"])


if __name__ == "__main__":
    unittest.main()
