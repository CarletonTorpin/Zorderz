"""What a street is like to walk (walkfacts.py): invented streets on an invented hill, an invented school, church and
shopping centre, and stand-ins for the region's layers and its elevation service; no network, and no waiting."""
import argparse
import contextlib
import gc
import io
import json
import math
import random
import sqlite3
import tempfile
import unittest
import urllib.parse
from pathlib import Path

import _env  # noqa: F401
from zorderz_hub import HUB_VERSION, access as acc
from zorderz_hub import __main__ as cli
from zorderz_hub import config, layers, names, parts, polite
from zorderz_hub import region as R
from zorderz_hub import walkfacts as W
from zorderz_hub.audit import Audit
from zorderz_hub.llm import ModelServer
from zorderz_hub.pack import load_pack

LAT, LON = 40.0, -100.0                              # the middle of the invented region
KX, KY = 111320.0 * math.cos(math.radians(LAT)), 110540.0
BLOCK = {"caller": "app:zch-walk", "walk_only": True, "ops": ["health", "walk_facts"], "kiosk": False, "money": False,
         "scope": []}
CHECKS = [[-100.2, 39.9], [-100.1, 39.9], [-99.8, 39.6]]
REGION = {
    "id": "test", "name": "Test region", "state": "XX", "box": [39.0, 41.0, -101.0, -99.0],
    "layers": {
        "roads": {"kind": "arcgis", "url": "https://maps.example.com/roads/0", "source": "the test roads",
                  "fields": {"SEGMENT": "road_id", "CLASS": "road_class", "FROM_LEVEL": "start_level", "TO_LEVEL": "end_level",
                             "LEFT_JURIS": "l_juris", "RIGHT_JURIS": "r_juris"},
                  "classes": {"private": ["P"], "walkable": ["L", "P", "C"], "residential": ["L", "P"]}},
        "land_use": {"kind": "arcgis", "url": "https://maps.example.com/landuse/0", "fields": {"CLASS": "lu"},
                     "classes": {"school_high": [21], "school_elementary": [23], "worship": [31], "shopping": [41, 42]}},
        "sidewalks": {"kind": "arcgis", "url": "https://maps.example.com/walks/0", "fields": {"STATUS": "status"},
                      "active": ["ACTIVE"], "complete_for": {"jurisdictions": ["TT"], "classes": ["L"]}},
        "elevation": {"kind": "arcgis_image", "url": "https://heights.example.com/ImageServer", "source": "the test heights",
                      "check_points": CHECKS}}}
quiet = lambda text: None                            # noqa: E731


def region(**change):
    data = json.loads(json.dumps(REGION))
    for name, spec in change.items():
        if spec is None:
            data["layers"].pop(name)
        else:
            data["layers"].setdefault(name, {}).update(spec)
    return R.Region(Path("."), data)


PLANE = W.Plane.of(region())


def east(m, lat=LAT, lon=LON):
    """A point m metres east of (lat, lon): [lon, lat]."""
    return [round(lon + m / (111320.0 * math.cos(math.radians(lat))), 7), lat]


def north(m):
    return round(LAT + m / KY, 7)


def hill(lon, lat, grade=0.10, side=0.0):
    """An invented plane: rising `grade` to the east from 100 m at LON, and `side` per metre to the north."""
    return 100.0 + grade * (lon - LON) * KX + side * (lat - LAT) * KY


class Ground:
    """An elevation service: heights by a function of the place, less the points `drop(points)` names by their number."""
    credit, steepest, check_points, remote = "the test heights", W.STEEPEST_STREET, CHECKS, True

    def __init__(self, fn=hill, drop=None, fail=None):
        self.fn, self.drop, self.fail, self.calls, self.probes, self.tries = fn, drop, fail, [], 0, 0

    def ask(self, points):
        if points == CHECKS:
            self.probes += 1
            return [100.0] * 3
        self.tries += 1
        if self.fail is not None:                        # fail(points, tries): raises what the service answers
            self.fail(len(points), self.tries)
        self.calls.append(points)
        gone = set(self.drop(points)) if self.drop else ()
        return [None if i in gone else self.fn(x, y) for i, (x, y) in enumerate(points)]


class Layers:
    """The region's layers: pages by object id, as a feature service sends them."""

    def __init__(self, roads=(), places=(), walks=(), page=None):
        self.by_url = {"roads": list(roads), "landuse": list(places), "walks": list(walks)}
        self.page, self.urls = page, []

    def __call__(self, url, data=None):
        self.urls.append(url)
        base, q = url.split("?", 1)
        q = dict(urllib.parse.parse_qsl(q))
        rows = self.by_url[base.split("/")[-3]]
        after = int(q["where"].rsplit(">", 1)[1])
        n = int(self.page or q["resultRecordCount"])
        left = [f for f in rows if f["attributes"]["OBJECTID"] > after]
        return {"features": left[:n], "exceededTransferLimit": len(left) > n}


def road(oid, rid, path, cls="L", fl=1, tl=1, lj="TT", rj="TT"):
    return {"attributes": {"OBJECTID": oid, "road_id": rid, "road_class": cls, "start_level": fl, "end_level": tl, "l_juris": lj,
                           "r_juris": rj}, "geometry": {"paths": [path]}}


def grid(n=200, start=1):
    """n east-west streets, 100 m long, one above the other 60 m apart: segments 10000 on."""
    return [road(start + i, 9999 + start + i, [[LON, north((start - 1 + i) * 60)], east(100, lat=north((start - 1 + i) * 60))])
            for i in range(n)]


def parcel(cx, cy, half, oid=1, lu=23):
    ring = [[round(LON + (cx + dx) / KX, 7), round(LAT + (cy + dy) / KY, 7)]
            for dx, dy in ((-half, -half), (half, -half), (half, half), (-half, half), (-half, -half))]
    return {"attributes": {"OBJECTID": oid, "lu": lu}, "geometry": {"rings": [ring]}}


def walkway(oid, path, status="ACTIVE"):
    return {"attributes": {"OBJECTID": oid, "status": status}, "geometry": {"paths": [path]}}


class Scratch(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))
        self.addCleanup(R.set_current, R.current())

    def store(self, name="places", region_id="test"):
        st = W.Store(self.tmp / name, region_id)
        self.addCleanup(st.close)
        return st

    def cfg(self, reg=None, **walk):
        folder = Path(tempfile.mkdtemp(dir=self.tmp))
        (folder / "region.json").write_text(json.dumps((reg or region()).data))
        return {"store": str(folder / "store" / "charts.sqlite"), "region_dir": str(folder), "pack_dir": str(names.PACK_DIR),
                "walkfacts": {"mode": "on", "batch": 1000, **walk}}


class Shapes(unittest.TestCase):
    def test_flatten_keeps_the_parts_in_order(self):
        g = {"paths": [[[-100.0, 40.0], [-99.999, 40.0]], [[-99.999, 40.0], [-99.998, 40.001]]]}
        self.assertEqual(W.flatten(g), [[-100.0, 40.0], [-99.999, 40.0], [-99.999, 40.0], [-99.998, 40.001]])
        for bad in ({"paths": [[[-100.0, 40.0]]]}, {"paths": [[["x", 40.0], [-99.9, 40.0]]]}, {}, None,
                    {"paths": [[[0, 0], [-99.9, 40.0]]]}, {"paths": [[[-100.0, 40.0], [float("nan"), 40.0]]]},
                    {"paths": [[[-11131949.0, 4865942.0], [-11131900.0, 4865942.0]]]}, {"paths": [[{}, [-99.9, 40.0]]]}):
            self.assertIsNone(W.flatten(bad), bad)

    def test_a_broken_shape_is_no_place(self):
        ring = [[-100.0, 40.0], [-99.999, 40.0], [-99.999, 40.001]]
        self.assertEqual(W._rings({"rings": [ring]}), [ring])
        self.assertEqual(W._rings({"rings": [ring, [[-100.0, 40.0], [None, 40.0], [-99.9, 40.0]]]}), [ring])
        self.assertEqual(W._rings({"x": -100.0, "y": 40.0}), [[[-100.0, 40.0]]])
        for bad in ({"rings": [ring + [[0, 0]]]}, {"rings": [ring[:2]]}, {"rings": []}, {"x": "NaN", "y": "NaN"}, {}, None):
            self.assertEqual(W._rings(bad), [], bad)

    def test_stations_at_most_20_m_apart_and_at_least_three(self):
        st = W.stations([[LON, LAT], east(105)])
        self.assertAlmostEqual(st[-1][0], 105, delta=0.5)
        self.assertLessEqual(max(b[0] - a[0] for a, b in zip(st, st[1:])), 20.0 + 1e-6)
        self.assertEqual(len(W.stations([[LON, LAT], east(8)])), 3, "a short street gets its middle")
        self.assertAlmostEqual(st[0][3], 1.0, places=3, msg="heading east")
        self.assertEqual(W.stations([[LON, LAT], [LON, LAT]]), [])

    def test_left_is_left(self):
        st, pts = W.sample_points([[LON, LAT], east(100)])       # walking east: left is north
        n = len(st)
        self.assertAlmostEqual((pts[n][1] - LAT) * KY, W.SIDE_M, delta=0.3)
        self.assertAlmostEqual((pts[n + 1][1] - LAT) * KY, -W.SIDE_M, delta=0.3)
        self.assertEqual(len(pts), n + 2 * len(W.side_index(n)))


class Grades(unittest.TestCase):
    @staticmethod
    def grade(path, fn=hill, **kw):
        st, pts = W.sample_points(path)
        return W.grade_of(st, [fn(x, y) for x, y in pts], **kw)

    def test_a_ten_percent_street(self):
        g = self.grade([[LON, LAT], east(200)])
        self.assertAlmostEqual(g["rise"], 20.0, delta=0.3)
        self.assertAlmostEqual(g["fall"], 0.0, delta=0.05)
        self.assertAlmostEqual(g["gmax"], 10.0, delta=0.2)
        self.assertAlmostEqual(g["ta"], W.FLAT_KMH / W.tobler_kmh(0.10), delta=0.01)
        self.assertAlmostEqual(g["tb"], W.FLAT_KMH / W.tobler_kmh(-0.10), delta=0.01)
        self.assertGreater(g["ta"], 1.35, "uphill is slower")
        self.assertAlmostEqual(g["z1"] - g["z0"], 20.0, delta=0.3)

    def test_walked_the_other_way_the_numbers_swap(self):
        a, b = self.grade([[LON, LAT], east(200)]), self.grade([east(200), [LON, LAT]])
        self.assertAlmostEqual(a["ta"], b["tb"], places=2)
        self.assertAlmostEqual(a["rise"], b["fall"], places=1)

    def test_flat_is_one(self):
        g = self.grade([[LON, LAT], east(150)], fn=lambda x, y: 50.0)
        self.assertEqual({g[k] for k in ("ta", "tb")}, {1.0})
        self.assertEqual({g[k] for k in ("rise", "fall", "gmax", "cl", "cr")}, {0.0})

    def test_the_ground_beside_the_street(self):
        g = self.grade([[LON, LAT], east(150)], fn=lambda x, y: hill(x, y, grade=0.0, side=0.2))
        self.assertAlmostEqual(g["cl"], 0.2 * W.SIDE_M, delta=0.2)
        self.assertAlmostEqual(g["cr"], -0.2 * W.SIDE_M, delta=0.2)
        self.assertEqual((g["rise"], g["fall"]), (0.0, 0.0))
        self.assertNotIn("-0.0", json.dumps(g))

    def test_a_height_missing_on_the_street_is_no_grade_beside_it_is_a_side_unknown(self):
        st, pts = W.sample_points([[LON, LAT], east(100)])
        z = [hill(x, y) for x, y in pts]
        self.assertIsNone(W.grade_of(st, z[:1] + [None] + z[2:]))
        self.assertIsNotNone(W.grade_of(st, z[:-1] + [None]))
        self.assertIsNone(W.grade_of(st, z[:len(st)])["cl"])

    def test_a_cliff_in_the_ground_is_no_street(self):
        self.assertIsNone(self.grade([[LON, LAT], east(100)], fn=lambda x, y: 1000.0 if (x - LON) * KX > 50 else 0.0))
        dip = lambda x, y: 50.0 - (9.0 if 30 < (x - LON) * KX < 70 else 0.0)              # noqa: E731 -- a bridge
        self.assertIsNone(self.grade([[LON, LAT], east(100)], fn=dip))
        steep = lambda x, y: hill(x, y, grade=0.33)                                       # noqa: E731
        self.assertIsNone(self.grade([[LON, LAT], east(200)], fn=steep))
        self.assertAlmostEqual(self.grade([[LON, LAT], east(200)], fn=steep, steepest=0.4)["gmax"], 33.0, delta=0.3,
                               msg="a region with steeper streets says so")

    def test_a_short_steep_street_with_noisy_heights_keeps_its_hill(self):
        rnd = random.Random(7)
        st, pts = W.sample_points([[LON, LAT], east(6)])
        for _ in range(200):
            self.assertIsNotNone(W.grade_of(st, [hill(x, y, grade=0.20) + rnd.uniform(-0.15, 0.15) for x, y in pts]))

    def test_a_short_bridge_is_no_grade(self):
        st, pts = W.sample_points([[LON, LAT], east(16)])
        z = [50.0] * len(pts)
        z[len(st) // 2] = 46.0
        self.assertIsNone(W.grade_of(st, z))


class Near(unittest.TestCase):
    def setUp(self):
        self.index = W.Index(1000.0)
        for kind, p in (("E", parcel(100, 150, 40)),      # a campus whose edge is 110 m north of the street's middle
                        ("H", parcel(100, 500, 60)),      # 440 m north: out of reach
                        ("church", parcel(100, -220, 20)),        # 200 m south: past 150 m
                        ("shop", parcel(100, -25, 10))):          # 15 m south
            self.add(kind, p["geometry"]["rings"])

    def add(self, kind, rings):
        pr = [[PLANE.xy(x, y) for x, y in r] for r in rings]
        b = W._box([p for r in pr for p in r])
        self.index.add(b, (kind, pr, b))

    def near(self, path):
        return W.near_of([PLANE.xy(x, y) for _s, x, y, _u, _v in W.stations(path)], self.index)

    def test_what_is_near_a_street(self):
        n = self.near([[LON, LAT], east(200)])
        self.assertEqual([s[0] for s in n["schools"]], ["E"])
        self.assertAlmostEqual(n["schools"][0][1], 110, delta=3)
        self.assertIsNone(n["church"])
        self.assertAlmostEqual(n["shop"], 15, delta=2)
        self.assertEqual(self.near([east(5000), east(5100)]), {"schools": [], "church": None, "shop": None})

    def test_on_the_campus_is_zero(self):
        self.assertEqual(self.near([east(60, lat=north(150)), east(140, lat=north(150))])["schools"][0], ["E", 0])

    def test_a_place_published_as_a_point(self):
        self.add("M", [[east(100, lat=north(-60))]])
        got = dict(self.near([[LON, LAT], east(200)])["schools"])
        self.assertAlmostEqual(got["M"], 60, delta=2)

    def test_a_parcel_in_two_parts_and_one_with_a_hole(self):
        rings = lambda *ps: [[PLANE.xy(x, y) for x, y in p["geometry"]["rings"][0]] for p in ps]    # noqa: E731
        at = lambda x, y: [PLANE.xy(LON + x / KX, LAT + y / KY)]                                      # noqa: E731
        self.assertEqual(W.dist_to_place(at(1100, 1000), rings(parcel(1000, 1000, 20), parcel(1100, 1000, 20))), 0.0)
        self.assertGreater(W.dist_to_place(at(1000, 1000), rings(parcel(1000, 1000, 40), parcel(1000, 1000, 10))), 5.0)


class Sidewalks(unittest.TestCase):
    STREET = [[LON, LAT], east(200)]

    @staticmethod
    def beside(m, a=-5, b=205):
        return [east(a, lat=north(m)), east(b, lat=north(m))]

    def sides(self, *lines):
        index = W.Index(250.0)
        for ln in lines:
            pr = [PLANE.xy(x, y) for x, y in ln]
            index.add(W._box(pr), pr)
        st = W.stations(self.STREET)
        return W.sidewalk_sides([PLANE.xy(x, y) + (ux, uy) for _s, x, y, ux, uy in st], index)

    def test_one_side_both_sides_none(self):
        self.assertEqual(self.sides(self.beside(8)), 1)
        self.assertEqual(self.sides(self.beside(8), self.beside(-8)), 2)
        self.assertEqual(self.sides(), 0)
        self.assertEqual(self.sides(self.beside(20)), 1, "a wide road's sidewalk is far from its centreline")

    def test_across_the_street_far_off_or_too_short_is_not_along_it(self):
        self.assertEqual(self.sides([east(100, lat=north(-30)), east(100, lat=north(30))], self.beside(40)), 0)
        self.assertEqual(self.sides(self.beside(8, b=60)), 0, "along less than half of it")


class Reading(Scratch):
    def read(self, st, ask, reg=None, **kw):
        W.read_roads(st, ask, (reg or region()).layer("roads"), say=quiet, **kw)

    def test_every_page_is_read(self):
        st, fake = self.store(), Layers(grid(110), page=70)                 # the server sends fewer than asked
        self.read(st, fake)
        self.assertEqual((st.one("SELECT COUNT(*) FROM road"), len(fake.urls)), (110, 2))
        self.assertIn("road_class+IN+%28%27L%27%2C%27P%27%2C%27C%27%29", fake.urls[0])
        self.assertTrue(all(u.startswith("https://maps.example.com/roads/0/query?") for u in fake.urls))

    def test_a_read_that_stops_part_way_or_shrinks_replaces_nothing(self):
        st = self.store()
        self.read(st, Layers(grid(150)))

        class Stops(Layers):
            def __call__(self, url, data=None):
                out = super().__call__(url, data)
                return out if len(self.urls) == 1 else {"features": [], "exceededTransferLimit": True}
        for ask, error in ((Stops(grid(150), page=70), layers.LayerError), (Layers(grid(120)), W.WalkFactsError),
                           (Layers([]), W.WalkFactsError), (lambda u: {"error": "x"}, layers.LayerError)):
            with self.assertRaises(error):
                self.read(st, ask)
        self.assertEqual(st.one("SELECT COUNT(*) FROM road"), 150)
        self.read(st, Layers(grid(140)))                                     # 93 %: a real change
        self.assertEqual(st.one("SELECT COUNT(*) FROM road"), 140)
        self.read(st, Layers(grid(100)), accept_fewer=True)
        self.assertEqual(st.one("SELECT COUNT(*) FROM road"), 100)

    def test_the_ground_and_who_keeps_the_street(self):
        st, roads = self.store(), grid(20)
        path = roads[0]["geometry"]["paths"][0]
        roads[0] = road(1, 10000, path, fl=1.0, tl="1")
        roads[1] = road(2, 10001, roads[1]["geometry"]["paths"][0], fl=2, lj="ss")
        roads[2] = road(3, 10002, roads[2]["geometry"]["paths"][0], fl=None, tl="")
        self.read(st, Layers(roads))
        rows = {r[0]: r[1:] for r in st.con.execute("SELECT id, ground, lj, sig FROM road WHERE id < 10003")}
        self.assertEqual([rows[10000][0], rows[10001][0], rows[10002][0]], [1, 0, 1], "absent counts as on the ground")
        self.assertEqual(rows[10001][1], "SS")
        roads[0] = road(1, 10000, path, fl=2)
        self.read(st, Layers(roads))
        self.assertNotEqual(rows[10000][2], st.one("SELECT sig FROM road WHERE id = 10000"),
                            "the same shape off the ground is worked out again")

    def test_a_region_that_publishes_less(self):
        reg = region(roads={"fields": {"SEGMENT": "road_id"}, "classes": {}})
        fake = Layers(grid(5))
        self.read(self.store(), fake, reg)
        self.assertIn("outFields=OBJECTID%2Croad_id&", fake.urls[0], "only the fields the pack maps are asked for")
        self.assertIn("where=%281%3D1%29", fake.urls[0])

    def test_a_street_gone_from_the_layer_goes_here_too(self):
        st = self.store()
        self.read(st, Layers(grid(100)))
        st.con.execute("INSERT INTO grade (id, sig, ta, tb) VALUES (10000, 'x', 1, 1)")
        self.read(st, Layers(grid(101)[1:]))
        self.assertEqual(st.one("SELECT COUNT(*) FROM grade"), 0)

    def test_places_by_class_and_layers_of_one_kind(self):
        st = self.store()
        W.read_places(st, Layers(places=[parcel(0, 0, 9, 1, 23), parcel(0, 0, 9, 2, "21"), parcel(0, 0, 9, 3, 42.0)]),
                      region().layer("land_use"), say=quiet)
        self.assertEqual(st.con.execute("SELECT oid, kind FROM place ORDER BY oid").fetchall(), [(1, "E"), (2, "H"), (3, "shop")])
        reg = region(worship={"kind": "arcgis", "url": "https://maps.example.com/landuse/0"},
                     schools={"kind": "arcgis", "url": "https://maps.example.com/landuse/0"})
        point = {"attributes": {"OBJECTID": 7}, "geometry": {"x": LON, "y": LAT}}
        for name in ("worship", "schools"):
            W.read_places(st, Layers(places=[point]), reg.layer(name), say=quiet)
        self.assertEqual(st.con.execute("SELECT layer, kind FROM place WHERE oid = 7 ORDER BY layer").fetchall(),
                         [("schools", "O"), ("worship", "church")], "every feature, beside the land use's")
        with self.assertRaises(W.WalkFactsError):
            W.read_places(st, Layers(places=[parcel(0, 0, 9)]), region(land_use={"classes": {}}).layer("land_use"), say=quiet)

    def test_a_removed_sidewalk_is_none(self):
        st = self.store()
        W.read_sidewalks(st, Layers(walks=[walkway(1, Sidewalks.beside(8)), walkway(2, Sidewalks.beside(9), "REMOVED"),
                                           walkway(3, Sidewalks.beside(7), None)]), region().layer("sidewalks"), say=quiet)
        self.assertEqual([r[0] for r in st.con.execute("SELECT oid FROM walkway ORDER BY oid")], [1, 3])

    def test_another_regions_facts_are_emptied(self):
        st = self.store()
        self.read(st, Layers(grid(5)))
        st.close()
        self.assertEqual(self.store().one("SELECT COUNT(*) FROM road"), 5)
        self.assertEqual(self.store(region_id="other").one("SELECT COUNT(*) FROM road"), 0)


class Order(Scratch):
    def setUp(self):
        super().setUp()
        self.st = self.store()
        W.read_roads(self.st, Layers(grid(60)), region().layer("roads"), say=quiet)

    def test_homes_first_nearest_first(self):
        W.rank(self.st, {10000 + i: 3 for i in range(0, 40, 2)}, [(LAT, LON)], PLANE, say=quiet)
        self.assertEqual([r[0] for r in W.grade_todo(self.st, limit=5)], [10000, 10002, 10004, 10006, 10008])
        tiers = dict(self.st.con.execute("SELECT id, tier FROM road"))
        self.assertEqual((tiers[10001], tiers[10003]), (1, 1), "60 m from homes: walked between, so graded next")
        self.assertEqual(tiers[10059], 9, "more than 800 m from any home: not graded")

    def test_without_the_address_points(self):
        self.st.con.execute("UPDATE road SET cls = 'C' WHERE id < 10030")
        counts = W.rank(self.st, None, [], PLANE, ["L", "P"], say=quiet)
        self.assertEqual(counts[0], 30, "the region's residential classes")
        self.assertEqual(W.rank(self.st, None, [], PLANE, say=quiet)[0], 60, "none named: every street")


class Facts(Scratch):
    def build(self, cfg, roads=None, places=(), walks=(), homes=None, ground=None, say=quiet, ask=None, **kw):
        return W.build(cfg, say=say, ask=ask or Layers(roads or grid(200), places, walks), heights=ground or Ground(),
                       homes=homes if homes is not None else {10000: 4, 10001: 2}, centres=[(LAT, LON)], **kw)

    def answer(self, cfg, *ids):
        return W.Reader(W.folder_of(cfg), "test").answer(list(ids))

    def test_the_whole_run_and_the_answer(self):
        cfg = self.cfg()
        fake = Layers(grid(200), [parcel(50, 30, 15)], [walkway(1, Sidewalks.beside(8, b=105))])
        r = self.build(cfg, ask=fake)
        self.assertEqual(r["left"], 0)
        reader = W.Reader(W.folder_of(cfg), "test")
        out = reader.answer([10000, 10001, 10190, 99999])
        self.assertTrue(out["ready"])
        self.assertRegex(out["built"], r"^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$")
        f = out["facts"]["10000"]
        self.assertAlmostEqual(f["rise"], 10.0, delta=0.3)
        self.assertEqual((f["schools"][0][0], f["sw"]), ("E", 1))
        self.assertEqual((f["p0"], f["p1"][0]), ([LAT, LON], LAT), "[lat, lon]: the website tells the way by them")
        self.assertEqual(set(out["facts"]), {"10000", "10001"}, "far from any home, or never heard of: nothing said")
        self.assertTrue(reader.ready())
        n = len(fake.urls)
        self.assertEqual(self.build(cfg, ask=fake), {"graded": 0, "left": 0})
        self.assertEqual(len(fake.urls), n, "read this month, everything worked out: nothing is asked")
        said = []
        self.assertEqual(W.status(cfg, said.append)["left"], 0)
        self.assertEqual(W.Reader(W.folder_of(cfg), "other").answer([10000]), {"ready": False, "built": "", "facts": {}})

    def test_no_sidewalk_is_said_only_where_the_record_is_complete(self):
        roads = grid(6)
        roads[1]["attributes"]["l_juris"] = "SS"
        roads[2]["attributes"]["road_class"] = "C"
        homes = {10000 + i: 1 for i in range(6)}
        far = [walkway(1, Sidewalks.beside(60 * 4 + 8))]
        for spec, want in ((None, [0, None, None, 0, 1, 0]), ("all", [0, 0, 0, 0, 1, 0]),
                           ("nowhere", [None, None, None, None, 1, None])):
            with self.subTest(complete_for=spec):
                reg = region() if spec is None else region(sidewalks={"complete_for": spec})
                cfg = self.cfg(reg)
                self.build(cfg, roads=roads, walks=far, homes=homes)
                facts = self.answer(cfg, *homes)["facts"]
                self.assertEqual([facts[str(k)].get("sw") for k in homes], want)

    def test_a_layer_that_cannot_be_read_is_said_and_the_run_goes_on(self):
        cfg, said = self.cfg(), []

        class NoWalks(Layers):
            def __call__(self, url, data=None):
                if "/walks/" in url:
                    raise layers.LayerError("maps.example.com answered with something that is not data")
                if "/landuse/" in url:
                    raise polite.Trouble("maps.example.com answered HTTP 503", 503)
                return super().__call__(url, data)
        self.assertEqual(self.build(cfg, ask=NoWalks(grid(20)), say=said.append)["left"], 0)
        self.assertEqual(sum("going on with what is on file" in x for x in said), 2)
        f = self.answer(cfg, 10000)["facts"]["10000"]
        self.assertNotIn("sw", f, "never read: not known, and not \"none\"")
        self.assertIn("ta", f)
        with self.assertRaises(W.WalkFactsError):
            self.build(self.cfg(), ask=lambda u: (_ for _ in ()).throw(polite.Trouble("no", 503)))

    def test_a_layer_that_shrank_is_refused_until_it_is_accepted(self):
        cfg, said = self.cfg(), []
        walks = [walkway(i + 1, Sidewalks.beside(3000 + i * 9)) for i in range(20)]
        self.build(cfg, walks=walks)
        self.build(cfg, walks=walks[:17], refresh=True, say=said.append)
        self.assertTrue(any("gave 17 where 20 are on file" in x and "--accept-fewer" in x for x in said), said)
        with contextlib.closing(sqlite3.connect(W.db_path(W.folder_of(cfg)))) as con:
            self.assertEqual(con.execute("SELECT COUNT(*) FROM walkway").fetchone()[0], 20)
        self.build(cfg, walks=walks[:17], refresh=True, accept_fewer=True)
        with contextlib.closing(sqlite3.connect(W.db_path(W.folder_of(cfg)))) as con:
            self.assertEqual(con.execute("SELECT COUNT(*) FROM walkway").fetchone()[0], 17)

    def test_a_changed_region_pack_is_read_again(self):
        cfg = self.cfg()
        fake = Layers(grid(20), [parcel(50, 30, 15)], [walkway(1, Sidewalks.beside(8))])
        self.build(cfg, ask=fake)
        path = Path(cfg["region_dir"]) / "region.json"
        data = json.loads(path.read_text())
        data["layers"]["land_use"]["classes"] = {"school_high": [23]}
        data["layers"].pop("sidewalks")
        path.write_text(json.dumps(data))
        R.clear_cache()
        fake.urls.clear()
        self.build(cfg, ask=fake)
        self.assertEqual({u.split("/")[-3] for u in (x.split("?")[0] for x in fake.urls)}, {"landuse"})
        f = self.answer(cfg, 10000)["facts"]["10000"]
        self.assertEqual(f["schools"][0][0], "H")
        self.assertNotIn("sw", f, "a layer the pack no longer names is forgotten")

    def test_streets_new_to_the_list_get_their_near_facts(self):
        cfg = self.cfg()
        fake = Layers(grid(200), [parcel(50, 61 * 30, 15)], [])
        self.build(cfg, ask=fake)
        self.build(cfg, ask=fake, homes={10000: 4, 10030: 3})
        self.assertEqual(self.answer(cfg, 10030)["facts"]["10030"]["schools"][0][0], "E")

    def test_a_street_with_no_length(self):
        cfg, roads, said = self.cfg(), grid(20), []
        roads[3] = road(4, 10003, [[LON, 40.0101], [LON, 40.0101]])
        self.assertEqual(self.build(cfg, roads=roads, homes={10003: 2})["left"], 0)
        self.build(cfg, roads=roads, homes={10003: 2}, say=said.append)
        self.assertFalse(any("worked out for" in x for x in said), "what is near is not worked out again every run")
        self.assertEqual(self.answer(cfg, 10003)["facts"], {})

    def test_a_region_without_hills_or_without_roads(self):
        cfg = self.cfg(region(elevation=None))
        self.assertEqual(self.build(cfg, places=[parcel(50, 30, 15)]), {"graded": 0, "left": 0})
        f = self.answer(cfg, 10000)["facts"]["10000"]
        self.assertEqual(set(f), {"schools", "p0", "p1"})
        with self.assertRaises(W.WalkFactsError):
            self.build(self.cfg(region(roads=None)))

    def test_a_grade_for_an_old_shape_is_not_answered(self):
        st = self.store()
        st.con.execute("INSERT INTO road (id, path, sig, tier) VALUES (5, '[[-100.0,40.0],[-99.999,40.0]]', 'new', 0)")
        st.con.execute("INSERT INTO grade (id, sig, z0, z1, rise, fall, ta, tb, gmax) VALUES (5, 'old', 1, 2, 1, 0, 1.2, 0.9, 3)")
        st.con.execute("INSERT INTO near (id, church) VALUES (5, 40)")
        st.con.commit()
        f = W.Reader(self.tmp / "places", "test").answer([5])["facts"]["5"]
        self.assertEqual((f["church"], "ta" in f), (40, False))

    def test_no_file_no_facts(self):
        r = W.Reader(self.tmp / "nowhere", "test")
        self.assertEqual((r.answer([1, 2]), r.ready()), ({"ready": False, "built": "", "facts": {}}, False))

    def test_the_ids_asked(self):
        self.assertEqual(W.clean_ids([5, "6", 5, -1, 0, True, 2 ** 31, "x", 7.5, 8, "\u00b2", "9" * 40]), [5, 6, 8])
        self.assertIsNone(W.clean_ids("5"))
        self.assertIsNone(W.clean_ids(list(range(1, W.MAX_IDS + 2))))
        self.assertEqual(len(W.clean_ids(list(range(1, W.MAX_IDS + 1)))), W.MAX_IDS)


class ElevationLayer(Scratch):
    def heights(self, post=None, **spec):
        return W.Heights(region(elevation=spec).layer("elevation"), {}, post=post)

    def test_what_is_asked_and_what_counts_as_a_height(self):
        sent = []

        def post(url, body):
            sent.append((url, dict(urllib.parse.parse_qsl(body.decode()))))
            return {"samples": [{"locationId": 0, "value": "NoData"}, {"locationId": 1, "value": "5000"},
                                {"locationId": 2, "value": "12.5"}, {"locationId": 9, "value": "1"}, None,
                                {"locationId": "x", "value": "1"}, {"locationId": 3, "value": "NaN"}]}
        got = self.heights(post, high=2000).ask([[-100.0, 40.0], [-100.1, 40.0], [-100.2, 40.0], [-100.3, 40.0]])
        self.assertEqual(got, [None, None, 12.5, None])
        url, q = sent[0]
        self.assertEqual(url, "https://heights.example.com/ImageServer/getSamples")
        self.assertEqual(json.loads(q["geometry"])["points"][1], [-100.1, 40.0])
        self.assertEqual((q["geometryType"], q["f"]), ("esriGeometryMultipoint", "json"))
        self.assertAlmostEqual(self.heights(post, unit="feet").ask([[0, 0]] * 3)[2], 12.5 * 0.3048)
        with self.assertRaises(W.WalkFactsError):
            self.heights(lambda u, b: {"error": "x"}).ask([[-100.0, 40.0]])

    def test_the_kinds_of_service(self):
        us = W.Heights(R.Region(".", {"layers": {"elevation": {"kind": "usgs_3dep"}}}).layer("elevation"), {})
        self.assertTrue(us.url.startswith("https://") and us.url.endswith("/ImageServer/getSamples"))
        self.assertIn("3D Elevation Program", us.credit)
        for bad in ({"kind": "arcgis"}, {"kind": "arcgis_image", "url": ""}):
            with self.assertRaises(W.WalkFactsError):
                self.heights(**bad)

    def test_a_file_of_heights(self):
        (self.tmp / "h.json").write_text(json.dumps({"lat0": 40.0, "lon0": -100.0, "step": 0.1,
                                                     "heights": [[100, 200], [300, 400], [None, 1]]}))
        reg = R.Region(self.tmp, {"layers": {"elevation": {"kind": "file", "path": "h.json"}}})
        h = W.Heights(reg.layer("elevation"))
        self.assertFalse(h.remote)
        got = h.ask([[-100.0, 40.0], [-99.95, 40.0], [-99.95, 40.05], [-99.8, 40.0], [-99.95, 40.15], [-100.1, 40.0]])
        self.assertEqual([None if v is None else round(v, 6) for v in got], [100.0, 150.0, 250.0, None, None, None])
        good = {"lat0": 40.0, "lon0": -100.0, "step": 0.1, "heights": [[1, 2], [3, 4]]}
        for bad in ([], {**good, "step": 0}, {**good, "heights": [["1", 2], [3, 4]]}, {**good, "heights": 7}, {**good, "lat0": None}):
            (self.tmp / "h.json").write_text(json.dumps(bad))
            with self.assertRaises(W.WalkFactsError):
                W.Heights(reg.layer("elevation")).ask([[-100.0, 40.0]])

    def test_the_check_asks_ground_the_service_always_answers_for(self):
        cfg, said = self.cfg(), []
        self.assertEqual(len(W.check(cfg, said.append, Ground())), 3)
        self.assertIn("3 of 3 heights", said[0])
        with self.assertRaises(W.WalkFactsError):
            W.check(self.cfg(region(elevation=None)), quiet)

        class Plain(Ground):                              # a region pack that names no such points
            check_points = []
        g = Plain()
        W.check(cfg, quiet, g)
        self.assertEqual(g.calls, [[[LON, LAT]]], "nothing on file: the middle of the region")
        Facts.build(self, cfg, homes={10000: 1, 10005: 9, 10007: 4}, ground=Plain())
        g = Plain(drop=lambda pts: [0])
        with self.assertRaises(W.WalkFactsError):
            W.check(cfg, quiet, g)
        self.assertEqual(len(g.calls[0]), 3, "three streets it has answered for before")


class TheDoor(Scratch):
    @classmethod
    def setUpClass(cls):
        cls.addClassCleanup(R.set_current, R.current())
        cls.base = Path(tempfile.mkdtemp(dir=_env.BASE))
        cls.conf = config.defaults()
        cls.conf.update(store=str(cls.base / "store" / "charts.sqlite"), audit_log=str(cls.base / "audit.jsonl"),
                        check_keys=False, walkfacts={"mode": "on"})
        W.build(cls.conf, say=quiet)                      # the example region, whole: its layers are files

    def hub(self, **conf):
        from zorderz_hub.ops import Hub
        conf = {**self.conf, **conf}
        return Hub(conf, load_pack(conf["pack_dir"]), ModelServer({"url": "http://127.0.0.1:9"}, token=""), Audit(conf["audit_log"]))

    @staticmethod
    def call(hub, op, access=BLOCK, **body):
        return hub.dispatch({"op": op, "user": "wp_7", "today": "2025-09-01", "access": access, **body})

    def test_the_block_is_its_own(self):
        a = acc.parse(BLOCK)
        self.assertEqual((a["part"], a["ops"]), ("walkfacts", {"health", "walk_facts"}))
        for raw in ({**BLOCK, "caller": "app:doorhangers"}, {**BLOCK, "walk_only": False}):
            self.assertEqual(acc.parse(raw)["ops"], acc.DENY["ops"])
        self.assertEqual(acc.parse({**BLOCK, "ops": ["run_v2", "ask", "walk_facts", "gated_customers"]})["ops"], {"walk_facts"})
        for raw in ({"caller": "ui", "ops": ["walk_facts", "vocab"], "scope": None, "kiosk": False},
                    {"caller": "app:route-planner", "ops": ["walk_facts", "health"], "kiosk": False, "scope": None},
                    {"caller": "cron", "ops": ["walk_facts"], "kiosk": False},
                    {"caller": "app:zch-gates", "gates_only": True, "ops": ["walk_facts"], "kiosk": False}):
            self.assertNotIn("walk_facts", acc.parse(raw)["ops"], raw)

    def test_facts_of_the_example_region(self):
        hub = self.hub()
        out = self.call(hub, "walk_facts", segs=[1045, "1035", 1011, 1026, 78])
        self.assertTrue(out["ok"], out)
        facts = out["data"]["facts"]
        self.assertEqual(set(facts), {"1045", "1035", "1011", "1026"})
        self.assertEqual((facts["1045"]["schools"][0][0], facts["1035"]["schools"][0][0]), ("E", "H"))
        self.assertNotIn("ta", facts["1026"], "a street that crosses a bridge")
        self.assertEqual(facts["1026"]["sw"], 0, "the example's sidewalk record is complete for such streets")
        health = self.call(hub, "health")["data"]
        self.assertEqual(health, {"status": "ok", "hub_version": HUB_VERSION, "walkfacts": {"mode": "on"}, "walk_ready": True})
        self.assertEqual(self.call(hub, "walk_facts", segs="77")["error"]["code"], "bad_request")
        for op in ("ask", "run_v2", "vocab", "list_jobs", "gated_customers", "gates_outbox"):
            self.assertEqual(self.call(hub, op, question="revenue by town")["error"]["code"], "forbidden", op)

    def test_the_audit_line_holds_a_count_only(self):
        lines = []
        hub = self.hub()
        hub.audit.write = lambda **kw: lines.append(kw)
        self.call(hub, "walk_facts", segs=[1045])
        self.assertEqual((lines[-1]["op"], lines[-1]["n"]), ("walk_facts", 1))
        self.assertNotIn("1045", json.dumps(lines))

    def test_off_until_the_settings_say_on(self):
        self.assertEqual(config.defaults()["walkfacts"]["mode"], "off")
        hub = self.hub(walkfacts=dict(W.DEFAULTS))
        self.assertEqual(self.call(hub, "health")["data"]["walk_ready"], False)
        err = self.call(hub, "walk_facts", segs=[1045])["error"]
        self.assertEqual(err["code"], "walkfacts_off")
        self.assertIn("turned off", err["message"])

    def test_the_settings_are_held_to_sense(self):
        self.assertEqual(W.settings({"walkfacts": {"batch": 9, "pause": "x", "mode": "ON"}}),
                         {"mode": "off", "fetch": "auto", "batch": W.MIN_BATCH, "pause": 1.0})
        self.assertEqual(W.settings({"walkfacts": {"batch": float("nan")}})["batch"], 800)

    def test_the_commands(self):
        path = self.base / "hub.json"
        path.write_text(json.dumps(self.conf))

        def run(*words):
            o, e = io.StringIO(), io.StringIO()
            gc.collect()               # a database an earlier import left open is reported now, not among the command's words
            with contextlib.redirect_stdout(o), contextlib.redirect_stderr(e):
                code = cli.main(["--config", str(path), "walkfacts", *words])
            return code, o.getvalue(), e.getvalue()
        code, said, _ = run("status")
        self.assertEqual(code, 0)
        self.assertIn("Street facts: on.", said)
        self.assertEqual(run("check")[0], 0)
        code, said, _ = run("build", "--keep-going", "--hours", "1")
        self.assertEqual((code, "0 left" in said), (0, True))
        path.write_text(json.dumps({**self.conf, "walkfacts": {"mode": "off"}}))
        code, _, err = run("build")
        self.assertEqual((code, "turned off" in err), (1, True))
        p = argparse.ArgumentParser()
        W._arguments(p)
        self.assertIn("--accept-fewer", p.format_help())
        self.assertEqual(parts.get("walkfacts").flag, "walk_only")


if __name__ == "__main__":
    unittest.main()
