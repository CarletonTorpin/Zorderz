"""Private streets (gates.py): the customers on each, and the gate codes in the business's own invoices.

Invented streets, customers and codes; no network. Two private streets (Fox Gate Ct, N Example Ridge Way) and a
public one (Meadow St).
"""
import contextlib
import datetime as dt
import gc
import io
import json
import sqlite3
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
import nacl.public
import pandas as pd
from test_jobsites import growth

from zorderz_hub import __main__ as cli
from zorderz_hub import access as acc
from zorderz_hub import config, envelope, importer, names, parts, polite, store
from zorderz_hub import gates as G
from zorderz_hub import jobsites as J
from zorderz_hub import region as R
from zorderz_hub import streets as S
from zorderz_hub.adapters import billing_csv as B
from zorderz_hub.audit import Audit
from zorderz_hub.llm import ModelServer
from zorderz_hub.pack import load_pack

SEALS = hasattr(nacl.public, "SealedBox")          # a stand-in for the library may not have it
BLOCK = {"caller": "app:zch-gates", "gates_only": True, "ops": ["health", "gated_customers", "gates_outbox"],
         "kiosk": False, "money": False, "scope": []}
OWNER = {"caller": "ui", "ops": sorted(acc.ALL_OPS | {"gated_customers", "gates_outbox"}), "scope": None, "money": True,
         "by_person": True, "line_items": "all", "invoices": "all", "me": "AM", "kiosk": False}

POINTS = [
    # oid, num, frac, pdir, name, postd, sfx, unit, jur, zip, seg, parcel, community, kind, lon, lat
    (1, 10, "", "", "FOX GATE", "", "CT", "", "", "00021", 900, "A1", "", "", -100.0000, 40.8000),
    (2, 12, "", "", "FOX GATE", "", "CT", "", "", "00021", 900, "A2", "", "", -100.0001, 40.8001),
    (3, 14, "", "", "FOX GATE", "", "CT", "", "", "00021", 900, "A3", "", "", -100.0002, 40.8002),
    (4, 16, "", "", "FOX GATE", "", "CT", "", "", "00021", 900, "A4", "", "", -100.0003, 40.8003),
    (5, 18, "", "", "FOX GATE", "", "CT", "", "", "00021", 900, "A5", "", "", -100.0004, 40.8004),
    (6, 20, "", "N", "EXAMPLE RIDGE", "", "WAY", "", "", "00022", 901, "B1", "", "", -100.0100, 40.8100),
    (7, 30, "", "", "MEADOW", "", "ST", "", "", "00021", 100, "C1", "", "", -100.0200, 40.8200),
    (8, 32, "", "", "MEADOW", "", "ST", "", "", "00021", 101, "C2", "", "", -100.0201, 40.8201),
]
REGION = {"id": "test", "name": "Test region", "state": "XX", "box": [40.5, 41.5, -101.0, -99.5], "zip_prefixes": ["000"],
          "layers": {"roads": {"kind": "arcgis", "url": "https://maps.example.com/roads/0",
                               "fields": {"SEGMENT": "road_id", "CLASS": "road_class"},
                               "classes": {"private": ["P", "G"]}}}}


def region(folder=None, **roads):
    data = json.loads(json.dumps(REGION))
    data["layers"]["roads"].update(roads)
    return R.Region(Path(folder or "."), data)


def make_places(folder, private=(900, 901), read=None, reg=None):
    folder = Path(folder)
    folder.mkdir(parents=True, exist_ok=True)
    con = sqlite3.connect(folder / "points.sqlite")
    con.executescript("CREATE TABLE cpts (oid INTEGER PRIMARY KEY, num REAL, frac TEXT, pdir TEXT, name TEXT, postd TEXT, "
                      "sfx TEXT, unit TEXT, jur TEXT, zip TEXT, seg INTEGER, apn TEXT, community TEXT, atype TEXT, "
                      "lon REAL, lat REAL); CREATE INDEX ix_c_lat ON cpts (lat);")
    con.executemany("INSERT INTO cpts VALUES (%s)" % ",".join("?" * 16), POINTS)
    con.commit()
    con.close()
    if private is not None:
        G._write_json(folder / G.ROADS_FILE, {"read": read or dt.date.today().isoformat(), "rule": G._rule(reg or region()),
                                              "ids": list(private)})
    return folder


def at(oid):
    """The import's point for a house: the same house, a metre or two off."""
    r = POINTS[oid - 1]
    return (r[14] + 0.00002, r[15] - 0.00002, r[11])


def reader():
    from test_jobsites import AREAS, PRODUCTS
    return J.SiteReader(AREAS, products=PRODUCTS)


HOME, NONE = J.Site("home", "area"), J.Site("home", "none")


def out(why):
    return J.Site("out", why)


def placed(oid, words):
    return J.Site("site", "address", at(oid), words)


def sources():
    """Two customers on private Fox Gate Ct, one on public Meadow St, one not placed; four invoices."""
    def customer(name, point, notes=()):
        return {"name": name, "organization": "", "zip": "00021", "town": "", "notes": list(notes), "point": point}

    def invoice(i, date, *lines, notes=()):
        return {"customer": i, "date": date, "site": [], "lines": list(lines), "notes": list(notes), "billed_to": ""}
    return {"customers": [customer("Alex Sample", at(1), ["Gate code is 4821, call first"]), customer("Jordan Sample", at(2)),
                          customer("Riley Sample", at(7), ["gate code 7777 for the HOA"]),
                          customer("Casey Sample", None, ["lockbox 1234"])],
            "invoices": [invoice(0, "2023-03-02", "Benches x4"),
                         invoice(0, "2025-06-10", "Garden lamp - 2 lamps", notes=["Alarm code 5871, disarm before entering"]),
                         invoice(1, "2024-01-05", "Wood planter 10x20. Gate: #2468"),
                         invoice(2, "2025-01-01", "gate code 7777")]}


class Streets(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))
        make_places(self.tmp)
        self.points = S.StreetPoints(self.tmp / "points.sqlite")
        self.addCleanup(self.points.close)

    def test_a_point_finds_its_street(self):
        st = self.points.street_of(*at(1))
        self.assertEqual((st["key"], st["zip"], st["seg"], st["num"]), ("fox gate ct", "00021", 900, 10))
        st = self.points.street_of(*at(6))
        self.assertEqual((st["key"], st["zip"], st["name"]), ("n example ridge way", "00022", "N EXAMPLE RIDGE WAY"))

    def test_the_parcel_wins_over_a_nearer_neighbour(self):
        lon, lat = POINTS[0][14], POINTS[0][15]
        self.assertEqual(self.points.street_of(lon - 0.00004, lat + 0.00004, "A2")["num"], 12)
        self.assertEqual(self.points.street_of(lon - 0.00004, lat + 0.00004)["num"], 10)
        self.assertIsNone(self.points.street_of(-100.5, 40.5, "A1"), "nothing within a few metres: not placed")
        for bad in ((None, None), ("x", 40.8), (float("nan"), 40.8), (-100.0, 90.0)):
            self.assertIsNone(self.points.street_of(*bad))

    def test_no_copy_of_the_points(self):
        self.assertFalse(S.StreetPoints(self.tmp / "nope.sqlite"))
        (self.tmp / "bad.sqlite").write_text("not a database")
        self.assertFalse(S.StreetPoints(self.tmp / "bad.sqlite"))

    def test_words_that_name_a_point(self):
        self.assertTrue(S.names_it({"key": "meadow st", "num": 30.0}, "30 Meadow Street"))
        self.assertTrue(S.names_it({"key": "n example ridge way", "num": 20}, "20 North Example Ridge Way"))
        for words in ("32 Meadow St", "30 Other St", "Meadow St", "", None):
            self.assertFalse(S.names_it({"key": "meadow st", "num": 30.0}, words), words)
        self.assertFalse(S.names_it(None, "30 Meadow St"))
        self.assertEqual(S.title("N OAK HOLLOW DR"), "N Oak Hollow Dr")


class Counts(unittest.TestCase):
    def setUp(self):
        self.tmp = make_places(Path(tempfile.mkdtemp(dir=_env.BASE)))

    def test_counted_per_private_street_customers_with_jobs_only(self):
        rows = list(zip(["k1", "k2", "k3", "k4", "k5", "k6", "k7", "k1", "k9"], [2, 1, 1, 0, 3, 1, 4, 2, 1],
                        [at(1), at(2), at(3), at(4), at(5), at(6), at(7), at(1), None]))
        frame, meta = G.gated_table(rows, self.tmp, region())
        # Fox Gate Ct: k1 (once), k2, k3, k5; k4 has no jobs. N Example Ridge Way: k6. Meadow St is public
        self.assertEqual({(r.street_key, r.zip): r.customers for r in frame.itertuples()},
                         {("fox gate ct", "00021"): 4, ("n example ridge way", "00022"): 1})
        self.assertEqual((meta["state"], meta["customers_placed"], meta["on_private_roads"]), ("ok", 7, 6))
        self.assertEqual(store.identity_columns(frame), [], "nothing the store refuses")

    def test_nothing_is_counted_without_the_roads_or_the_points(self):
        for folder, reg in ((make_places(Path(tempfile.mkdtemp(dir=_env.BASE)), private=None), region()),
                            (Path(tempfile.mkdtemp(dir=_env.BASE)), region()),
                            (self.tmp, region(classes={"private": ["P"]}))):        # ids read by another rule
            frame, meta = G.gated_table([("k", 1, at(1))], folder, reg)
            self.assertEqual(len(frame), 0)
            self.assertNotEqual(meta["state"], "ok")

    def test_only_a_counted_table_is_kept(self):
        cfg = {"store": str(self.tmp / "s" / "charts.sqlite"), "region_dir": str(self.tmp), "gates": {"mode": "on"}}
        (self.tmp / "region.json").write_text(json.dumps(REGION))
        R.clear_cache()
        self.addCleanup(R.set_current, R.current())
        tables, meta = G.at_import(cfg, [("k", 1, at(1))])
        self.assertEqual((tables, meta["state"]), ({}, "no private roads on file"))
        make_places(self.tmp / "s" / "places", reg=R.load(cfg))
        tables, meta = G.at_import(cfg, [("k", 1, at(1))])
        self.assertEqual((list(tables), meta["state"]), ([G.TABLE], "ok"))
        tables, meta = G.at_import({**cfg, "gates": {"mode": "yes"}}, [("k", 1, at(1))])
        self.assertEqual((tables, meta["state"]), ({}, "off"), "on only when the settings say on")

    def test_an_outbox_past_its_days_goes_at_the_next_import_on_or_off(self):
        (self.tmp / "region.json").write_text(json.dumps(REGION))
        self.addCleanup(R.set_current, R.current())
        for mode in ("on", "off"):
            cfg = {"store": str(self.tmp / mode / "charts.sqlite"), "region_dir": str(self.tmp), "gates": {"mode": mode}}
            box = G.folder_of(cfg) / G.OUTBOX_FILE
            box.parent.mkdir(parents=True)
            for expires, stays in (("2999-01-01", True), ("2000-01-01", False)):
                box.write_text(json.dumps({"v": 1, "expires": expires, "pages": ["x"]}))
                G.at_import(cfg, [])
                self.assertEqual(box.exists(), stays, (mode, expires))

    def test_the_answer_says_few_under_five(self):
        t = pd.DataFrame([{"street_key": "fox gate ct", "zip": "00021", "customers": 4},
                          {"street_key": "elm ln", "zip": "00021", "customers": 7},
                          {"street_key": "elm ln", "zip": "00022", "customers": 1}])
        got = G.answer_counts(t, [("fox gate ct", "00021"), ("elm ln", "00021"), ("elm ln", "00022"), ("oak ln", "00021")])
        self.assertEqual([o["customers"] for o in got], ["few", 7, "few", 0])
        self.assertEqual(G.answer_counts(t, [("elm ln", "")])[0]["customers"], 0,
                         "never a sum over ZIPs: 8 less 7 would give away the 1")

    def test_the_streets_asked_are_checked(self):
        good = {"street_key": "fox gate ct", "zip": "00021"}
        self.assertEqual(G.clean_streets([good]), [("fox gate ct", "00021")])
        for bad in ([{"street_key": "fox gate ct"}], [{**good, "zip": ""}], [{**good, "zip": "0002"}], [{**good, "zip": 21}],
                    None, [], "x", [{**good, "street_key": "Fox Gate Court"}], [{**good, "street_key": 5}], [5],
                    [{**good, "zip": "0002\u0661"}], [good] * 31):
            with self.subTest(bad=str(bad)[:60]):
                self.assertIsNone(G.clean_streets(bad))


class Passages(unittest.TestCase):
    def test_a_code_word_and_a_number(self):
        for text in ("Hung 3 lamps. Gate code 4821 at the side.", "Lockbox: L1984 on the side", "Front entrance #5160",
                     "alarm is four five six seven", "smart lock 4821"):
            with self.subTest(text=text):
                self.assertEqual(len(G.passages(text)), 1)
        for text in ("Replace 2 lamps 12x24, shed lamp 2040 installed", "The gate was open", "", None,
                     "The gate was open. " + "x " * G.WINDOW + "Panels 2040"):          # a number, but nowhere near it
            with self.subTest(text=text):
                self.assertEqual(G.passages(text), [])

    def test_a_packs_own_words_for_a_code(self):
        own = G.code_word(["side box", "\u043a\u043e\u0434"])
        for text in ("Side  box 4821", "\u043a\u043e\u0434 4821", "gate 4821"):
            self.assertEqual(len(G.passages(text, own)), 1, text)
        self.assertEqual(G.passages("Side box 4821"), [])
        reader = J.SiteReader.from_pack(names.PACK_DIR)
        self.assertEqual(reader.code_words, ("side box",))

    def test_a_passage_is_bounded(self):
        got = G.passages(("x " * 2000) + "gate code 4821" + (" y" * 2000))
        self.assertEqual(len(got), 1)
        self.assertLessEqual(len(got[0]), G.MAX_PASSAGE)
        self.assertIn("gate code 4821", got[0])
        many = " ".join("gate %d" % (1000 + i) for i in range(400))
        self.assertTrue(all(len(x) <= G.MAX_PASSAGE for x in G.passages(many)))
        self.assertIn("gate 1399", " ".join(G.passages(many)))


class Collect(unittest.TestCase):
    def setUp(self):
        self.tmp = make_places(Path(tempfile.mkdtemp(dir=_env.BASE)))
        self.points = S.StreetPoints(self.tmp / "points.sqlite")
        self.addCleanup(self.points.close)
        self.reader = reader()

    def collect(self, sites=(NONE, NONE, NONE, NONE), src=None):
        items, counts = G.collect(src or sources(), self.points, {900, 901}, self.reader, list(sites))
        return items, counts, " | ".join(i["text"] for i in items)

    def test_passages_on_private_streets_only(self):
        items, counts, text = self.collect()
        self.assertIn("4821", text, "a customer's own notes")
        self.assertIn("5871", text, "an invoice's notes")
        self.assertIn("2468", text, "an invoice's line")
        self.assertNotIn("7777", text, "a customer on a public street")
        self.assertNotIn("1234", text, "a customer that is not placed")
        self.assertEqual({(i["street_key"], i["zip"], i["street"]) for i in items}, {("fox gate ct", "00021", "Fox Gate Ct")})
        self.assertEqual(set(items[0]), {"street_key", "zip", "street", "date", "text"})
        dates = {i["text"][-20:]: i["date"] for i in items}
        self.assertIn("2023-03-02", dates.values(), "a customer's notes are dated by their oldest invoice")
        self.assertEqual((counts["customers"], counts["placed"], counts["on_private_roads"], counts["streets"],
                          counts["invoices_on_private_roads"]), (4, 3, 2, 1, 3))

    def test_a_voided_invoice_files_nothing_and_still_says_where_jobs_were(self):
        src = sources()
        src["invoices"][1]["void"] = True
        text = self.collect(src=src)[2]
        self.assertNotIn("5871", text)
        self.assertIn("4821", text)
        text = self.collect((NONE, J.Site("out", "other"), NONE, NONE), src)[2]
        self.assertNotIn("4821", text, "the customer has a job elsewhere, whatever became of its invoice")

    def test_the_same_passage_once_newest_first(self):
        src = sources()
        src["invoices"].append(dict(src["invoices"][2], date="2026-02-02"))
        items, _, _ = self.collect([NONE] * 5, src)
        self.assertEqual([i["date"] for i in items if "2468" in i["text"]], ["2026-02-02"])
        self.assertEqual([i["date"] for i in items], sorted((i["date"] for i in items), reverse=True))

    def test_filed_where_the_job_was(self):
        items, counts, text = self.collect([NONE, placed(7, "30 Meadow St"), out("address"),
                                            placed(6, "20 N Example Ridge Way")])
        self.assertNotIn("5871", text, "a job on a public street, whoever's home is private")
        self.assertNotIn("2468", text, "a job site that was not found")
        self.assertNotIn("4821", text, "a customer with a job elsewhere: their notes may be about it")
        self.assertEqual({i["street_key"] for i in items if "7777" in i["text"]}, {"n example ridge way"},
                         "a job on a private street, for a customer who lives on a public one")
        self.assertEqual((counts["sites_placed"], counts["sites_not_placed"]), (2, 1))

    def test_a_site_found_where_its_words_do_not_say_is_not_taken(self):
        for words in ("32 Meadow St", "30 Other St", "Meadow St", ""):
            with self.subTest(words=words):
                _, counts, text = self.collect([NONE, placed(7, words), NONE, NONE])
                self.assertEqual((counts["sites_not_placed"], counts["sites_address"]), (1, 1))
                self.assertNotIn("4821", text)

    def test_a_site_at_the_home_is_the_home_however_spelt(self):
        for site in (placed(1, "10 Gate Ct Unit 4"),                                             # the same parcel
                     J.Site("site", "address", (-100.0, 40.8, None), "10 Fox Gate Court, Sampletown")):   # the same number
            with self.subTest(words=site.words):
                _, counts, text = self.collect([NONE, site, NONE, NONE])
                self.assertIn("5871", text)
                self.assertIn("4821", text)
                self.assertEqual((counts["sites_placed"], counts["sites_at_home"], counts["sites_not_placed"]), (1, 1, 0))

    def test_an_area_line_is_the_home(self):
        _, counts, text = self.collect([HOME, HOME, HOME, NONE])
        for code in ("5871", "4821", "2468"):
            self.assertIn(code, text)
        self.assertEqual((counts["sites_area_home"], counts["sites_not_placed"]), (3, 0))

    def test_a_customer_with_a_job_elsewhere_has_only_placed_sites_filed(self):
        for why in ("other", "away"):
            with self.subTest(why=why):
                _, counts, text = self.collect([out(why), HOME, NONE, NONE])
                self.assertNotIn("5871", text)
                self.assertNotIn("4821", text)
                self.assertEqual((counts["held_job_elsewhere"], counts["sites_" + why]), (1, 1))
        _, counts, _ = self.collect([out("other"), placed(1, "10 Fox Gate Ct"), NONE, NONE])
        self.assertEqual(counts["held_job_elsewhere"], 0, "a site found exactly at the home is the home's")

    def test_an_invoice_whose_own_words_name_another_place_is_held(self):
        for words in ("Tenant Alex will let you in - gate 1357", "Job at 456 Elm Way - 6 lights, gate 1357",
                      "at mom\u2019s house, gate 1357", "at the rental, gate 1357"):
            with self.subTest(words=words):
                src = sources()
                src["invoices"][0]["lines"] = [words]
                _, counts, text = self.collect([HOME, HOME, NONE, NONE], src)
                self.assertNotIn("1357", text)
                self.assertNotIn("5871", text, "nor their other invoices taken as the home")
                self.assertNotIn("4821", text, "nor their own notes")
                self.assertGreaterEqual(counts["held_job_elsewhere"], 2)
        src = sources()
        src["invoices"][0]["lines"] = ["2 lamps at 10 Fox Gate Ct, gate 1357"]
        self.assertIn("1357", self.collect(src=src)[2], "the home's own street is the home")

    def test_an_invoice_made_out_to_another_street_is_held(self):
        for billed, filed in (("55 Old Mill Ct", False), ("10 Fox Gate Ct", True), ("PO Box 55", True), ("", True)):
            with self.subTest(billed=billed):
                src = sources()
                src["invoices"][1]["billed_to"] = billed
                self.assertEqual("5871" in self.collect(src=src)[2], filed)

    def test_a_business_is_no_home_and_notes_can_say_another_place(self):
        for change, filed in (({"organization": "Example Realty"}, False), ({"organization": "Sample Family Trust"}, True),
                              ({"name": "Example Rentals"}, False), ({"notes": ["Tenant: gate code is 4821"]}, False),
                              ({"notes": ["the rental at 456 Elm Way, gate code 4821"]}, False)):
            with self.subTest(change=change):
                src = sources()
                src["customers"][0].update(change)
                text = self.collect(src=src)[2]
                self.assertEqual("5871" in text, filed)
                self.assertEqual("4821" in text, filed)

    def test_held_back_only_where_something_would_have_been_filed(self):
        src = sources()
        src["invoices"][3]["lines"] = ["Tenant: gate 1357"]
        self.assertEqual(self.collect(src=src)[1]["held_job_elsewhere"], 0, "a customer on a public street")

    def test_many_customers_are_quick(self):
        def src(n):
            return {"customers": [{"name": "Alex Sample", "organization": "Example Co" if i % 7 == 0 else "", "zip": "",
                                   "town": "", "notes": [], "point": None} for i in range(n)], "invoices": []}
        self.assertLess(growth(lambda s: self.collect([], s), src(12000), src(48000)), 9)

    def test_an_invoice_without_a_customer_is_passed_over(self):
        src = sources()
        src["invoices"][0]["customer"] = 99
        src["invoices"][1]["customer"] = None
        self.collect(src=src)
        self.assertEqual([s.why for s in G.read_sites(src, self.reader, None)], ["none"] * 4)


class Sites(unittest.TestCase):
    def test_the_lines_that_say_where_and_the_exports_own_column(self):
        src = sources()
        src["invoices"][0]["lines"] = ["Job site: Millbrook (AM)", "Benches x4"]
        src["invoices"][1].update(site=["30 Meadow St | Fairview"], lines=["Garden lamp - 2 lamps"])
        src["invoices"][2]["site"] = ["Fairview (JB)"]
        self.assertEqual([(s.where, s.why) for s in G.read_sites(src, reader(), None)],
                         [("home", "area"), ("out", "address"), ("out", "away"), ("home", "none")])


class Export(unittest.TestCase):
    """What the reference adapter hands the scan from an export with every column it knows."""

    def test_the_customers_and_every_invoices_own_words(self):
        folder = Path(tempfile.mkdtemp(dir=_env.BASE))
        (folder / "invoices.csv").write_text(
            "Invoice Number,Date Issued,Invoice Status,Client Name,Email,Address Line 1,City,Zip Code,Job Site,Item Name,"
            "Item Description,Notes,Client Notes,Line Total\n"
            "1001,2024-03-04,paid,Alex Sample,alex@example.com,100 Oak Ave,Southport,00012,120 Oak Ave,Garden lamp,two lamps,"
            "gate 4821,side gate sticks,800.00\n"
            "1001,2024-03-04,paid,Alex Sample,alex@example.com,100 Oak Ave,Southport,00012,120 Oak Ave,Labor,,gate 4821,"
            "side gate sticks,90.00\n"
            "1002,not a date,Deleted,Alex Sample,alex@example.com,111 Elm St,Midvale,0001,,Garden lamp,Garden lamp,,,800.00\n")
        asked = []

        class Index:
            def locate(self, street, zip5):
                asked.append((street, zip5))
                return -100.0, 40.0, "A1"
        got = B.gate_sources(folder, place_index=Index())
        self.assertEqual(got["customers"], [{"name": "Alex Sample", "organization": "", "zip": "00012", "town": "Southport",
                                             "notes": ["side gate sticks"], "point": (-100.0, 40.0, "A1")}])
        self.assertEqual(asked, [("100 Oak Ave", "00012")], "one customer, placed by the first address")
        self.assertEqual(got["invoices"], [
            {"customer": 0, "date": "2024-03-04", "site": ["120 Oak Ave"], "lines": ["Garden lamp - two lamps", "Labor"],
             "notes": ["gate 4821"], "billed_to": "100 Oak Ave", "void": False},
            {"customer": 0, "date": "", "site": [], "lines": ["Garden lamp"], "notes": [], "billed_to": "111 Elm St",
             "void": True}])


@unittest.skipUnless(SEALS, "this copy of the sealing library has no sealed boxes")
class Outbox(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))
        self.sk = nacl.public.PrivateKey.generate()
        self.key = bytes(self.sk.public_key)
        (self.tmp / "region.json").write_text(json.dumps(REGION))
        self.cfg = {"store": str(self.tmp / "store" / "charts.sqlite"), "region_dir": str(self.tmp), "gates": {"mode": "on"},
                    "pack_dir": str(names.PACK_DIR), "web_public_keys": [envelope.b64e(self.key)]}
        self.places = make_places(G.folder_of(self.cfg))
        self.addCleanup(R.set_current, R.current())

    def open_page(self, box):
        return json.loads(nacl.public.SealedBox(self.sk).decrypt(envelope.b64d(box)).decode("utf-8"))

    def test_sealed_pages_only_the_website_opens(self):
        items = [{"street_key": "fox gate ct", "zip": "00021", "street": "Fox Gate Ct", "date": "2025-01-0%d" % (i % 9 + 1),
                  "text": "gate code %d" % (4000 + i)} for i in range(G.PAGE_ITEMS + 7)]
        n = G.write_outbox(self.places, items, {"passages": len(items), "streets": 1, "customers": 812}, self.key)
        self.assertEqual(n, 2)
        raw = (self.places / G.OUTBOX_FILE).read_text()
        for page in json.loads(raw)["pages"]:
            self.assertNotIn(b"gate code", envelope.b64d(page))
        self.assertNotIn("fox gate", raw, "even the streets are sealed")
        self.assertEqual(json.loads(raw)["counts"], {"passages": len(items), "streets": 1})
        self.assertEqual((self.places / G.OUTBOX_FILE).stat().st_mode & 0o777, 0o600)
        head = G.read_outbox(self.places)
        self.assertEqual((head["pages"], head["counts"]), (2, {"passages": len(items), "streets": 1}),
                         "unsealed: pages, passages and streets, no count of the business's")
        self.assertRegex(head["made"], r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$")
        self.assertNotIn("box", head)
        self.assertEqual(len(self.open_page(G.read_outbox(self.places, page=0)["box"])["items"]), G.PAGE_ITEMS)
        self.assertEqual(self.open_page(G.read_outbox(self.places, page=1)["box"])["items"][-1]["text"],
                         "gate code %d" % (4000 + G.PAGE_ITEMS + 6))
        for bad in (2, -1, True, "0"):
            with self.subTest(page=bad), self.assertRaises(G.GatesError):
                G.read_outbox(self.places, page=bad)
        (self.places / G.OUTBOX_FILE).write_text(raw.replace('"passages":', '"customers":812,"passages":'))
        self.assertEqual(G.read_outbox(self.places)["counts"], head["counts"], "nor from a file that has more")

    def test_an_unreadable_outbox_is_never_none(self):
        for text in ("{not json", json.dumps({"v": 9, "pages": []}), json.dumps([1])):
            (self.places / G.OUTBOX_FILE).write_text(text)
            with self.assertRaises(G.GatesUnreadable):
                G.read_outbox(self.places)
        self.assertEqual(G.read_outbox(self.tmp / "nowhere"), {"none": True})

    def test_it_expires(self):
        G.write_outbox(self.places, [{"text": "gate 123"}], {}, self.key, now=dt.datetime(2026, 1, 1))
        self.assertEqual(G.read_outbox(self.places, today=dt.date(2026, 1, 15))["pages"], 1)
        self.assertEqual(G.read_outbox(self.places, today=dt.date(2026, 1, 16)), {"none": True, "expired": True})
        self.assertFalse((self.places / G.OUTBOX_FILE).exists(), "an expired outbox is deleted")
        (self.places / G.OUTBOX_FILE).write_text(json.dumps({"v": 1, "expires": "2099-01-01", "pages": ["x"], "counts": [1]}))
        self.assertEqual(G.read_outbox(self.places)["counts"], {})

    def test_a_dry_scan_writes_nothing_and_the_real_one_seals(self):
        said = []
        c = G.scan(self.cfg, dry=True, say=said.append, fetch=False, sources=sources())
        self.assertFalse((self.places / G.OUTBOX_FILE).exists())
        self.assertEqual((c["passages"], c["pages"]), (3, 0))
        self.assertTrue(any("DRY RUN" in s for s in said))
        c = G.scan(self.cfg, say=said.append, fetch=False, sources=sources())
        self.assertEqual(c["pages"], 1)
        self.assertEqual(len(self.open_page(G.read_outbox(self.places, page=0)["box"])["items"]), 3)
        joined = "\n".join(said)
        for secret in ("4821", "5871", "2468", "Fox Gate", "fox gate", "Sample"):
            self.assertNotIn(secret, joined, "counts only are printed")
        empty = {"customers": [], "invoices": []}
        G.scan(self.cfg, say=said.append, fetch=False, sources=empty)
        self.assertTrue(G.read_outbox(self.places)["none"], "nothing found: the old pages go too")

    def test_the_scan_says_why_lines_were_left_out(self):
        src, said = sources(), []
        for inv, line in zip(src["invoices"], ("Job site: Northtown (AM)", "Job site: 99 Nowhere Ln", "Address: Westvale",
                                               "Address - Example Construction")):
            inv["lines"].insert(0, line)
        for c in src["customers"]:
            c["zip"] = "00011"
        c = G.scan(self.cfg, dry=True, say=said.append, fetch=False, sources=src)
        self.assertEqual((c["sites_area_home"], c["sites_other"], c["sites_away"], c["sites_address"]), (1, 1, 1, 1))
        joined = "\n".join(said)
        self.assertIn("1 named only the customer's own area, a salesperson or a note, taken as the home", joined)
        self.assertIn("3 were left out: 1 another property or words this cannot read, 1 an area away from the customer's "
                      "home, 1 an address that was not found", joined)
        self.assertIn("(1 more held back", joined)
        for secret in ("Northtown", "Nowhere", "Westvale", "Construction", "4821"):
            self.assertNotIn(secret, joined)

    def test_a_scan_needs_the_websites_key_the_roads_and_the_points(self):
        with self.assertRaises(G.GatesError):
            G.scan({**self.cfg, "web_public_keys": []}, say=lambda t: None, fetch=False, sources=sources())
        G.scan({**self.cfg, "web_public_keys": []}, dry=True, say=lambda t: None, fetch=False, sources=sources())
        (self.places / G.ROADS_FILE).unlink()
        with self.assertRaises(G.GatesError):
            G.scan(self.cfg, dry=True, say=lambda t: None, fetch=False, sources=sources())
        make_places(self.tmp / "elsewhere")
        (self.places / "points.sqlite").unlink()
        G._write_json(self.places / G.ROADS_FILE, {"read": "2026-01-01", "rule": G._rule(region()), "ids": [900]})
        with self.assertRaises(G.GatesError):
            G.scan(self.cfg, dry=True, say=lambda t: None, fetch=False, sources=sources())

    def test_old_road_ids_are_read_again_before_a_scan(self):
        asked = []

        def ask(url):
            asked.append(url)
            return {"features": [{"attributes": {"OBJECTID": 1, "road_id": 900, "road_class": "P"}}]}
        old = (dt.date.today() - dt.timedelta(days=G.ROADS_MAX_AGE_DAYS + 1)).isoformat()
        G._write_json(self.places / G.ROADS_FILE, {"read": old, "rule": G._rule(region()), "ids": [900, 901]})
        c = G.scan(self.cfg, dry=True, say=lambda t: None, sources=sources(), ask=ask)
        self.assertEqual((len(asked), c["private_segments"]), (1, 1))
        G.scan(self.cfg, dry=True, say=lambda t: None, sources=sources(), ask=ask)
        self.assertEqual(len(asked), 1, "read today: not asked again")


class Roads(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))

    @staticmethod
    def feature(oid, seg, cls):
        return {"attributes": {"OBJECTID": oid, "road_id": seg, "road_class": cls}}

    def test_every_page_ids_only(self):
        asked = []

        def ask(url):
            asked.append(url)
            if len(asked) == 1:                                       # the server sends fewer than it was asked for
                return {"features": [self.feature(i, 5000 + i, "G" if i % 2 else " p ") for i in range(1, 1001)],
                        "exceededTransferLimit": True}
            return {"features": [self.feature(1001, 99999, "g"), self.feature(1002, 777777, "1")]}
        self.assertEqual(G.fetch_private(self.tmp, region(), ask=ask), 1001)
        ids, read = G.load_private(self.tmp, region())
        self.assertTrue({5001, 6000, 99999} <= ids)
        self.assertNotIn(777777, ids, "a public class is not kept")
        self.assertEqual(read, dt.date.today().isoformat())
        self.assertIn("OBJECTID+%3E+1000", asked[1], "the next page starts where this one ended")
        self.assertIn("road_class+IN+%28%27P%27%2C%27G%27%29", asked[0])
        self.assertTrue(all("returnGeometry=false" in u and u.startswith("https://maps.example.com/") for u in asked))

    def test_a_bad_answer_keeps_what_is_on_file(self):
        G._write_json(self.tmp / G.ROADS_FILE, {"read": "2026-01-01", "rule": G._rule(region()), "ids": [1, 2]})
        for reply in ({"error": "x"}, {"features": []}, {"features": [self.feature(1, 5, "1")]},
                      {"features": [], "exceededTransferLimit": True}):
            with self.subTest(reply=reply), self.assertRaises(G.GatesError):
                G.fetch_private(self.tmp, region(), ask=lambda u, r=reply: r)
        self.assertEqual(G.load_private(self.tmp, region())[0], {1, 2})

    def test_a_region_without_private_classes(self):
        reg = region(classes={})
        with self.assertRaises(G.GatesError):
            G.fetch_private(self.tmp, reg, ask=lambda u: self.fail("asked"))
        self.assertEqual(G.private_classes(R.Region(self.tmp, {})), [])

    def test_the_ids_of_another_region_are_not_this_ones(self):
        G._write_json(self.tmp / G.ROADS_FILE, {"read": "2026-01-01", "rule": G._rule(region()), "ids": [1, 2]})
        other = region()
        other.id = "other"
        self.assertEqual(G.load_private(self.tmp, other), (set(), None))


class TheDoor(unittest.TestCase):
    def test_the_block_is_its_own(self):
        a = acc.parse(BLOCK)
        self.assertEqual((a["part"], a["ops"], a["money"]), ("gates", {"health", "gated_customers", "gates_outbox"}, False))
        for raw in ({**BLOCK, "caller": "app:route-planner"}, {**BLOCK, "gates_only": False}, {**BLOCK, "caller": "ui"}):
            self.assertEqual(acc.parse(raw)["ops"], acc.DENY["ops"], raw)
        self.assertEqual(acc.parse({**BLOCK, "ops": ["run_v2", "ask", "gated_customers"]})["ops"], {"gated_customers"})

    def test_no_other_block_gets_its_ops(self):
        for raw in (OWNER, {"caller": "app:route-planner", "ops": ["gated_customers", "gates_outbox", "health"], "kiosk": False,
                            "scope": None}, {"caller": "cron", "ops": ["gates_outbox"], "kiosk": False}):
            with self.subTest(caller=raw["caller"]):
                self.assertFalse({"gated_customers", "gates_outbox"} & set(acc.parse(raw)["ops"]))


class TheHub(unittest.TestCase):
    """The door on a hub with the example packs: the example region's private streets, the example invoices."""

    @classmethod
    def setUpClass(cls):
        cls.addClassCleanup(R.set_current, R.current())
        cls.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))
        cls.sk = nacl.public.PrivateKey.generate()
        cls.cfg = config.defaults()
        imp = cls.tmp / "import"
        imp.mkdir()
        (imp / "invoices.csv").write_text(INVOICES)
        cls.cfg.update(store=str(cls.tmp / "store" / "charts.sqlite"), audit_log=str(cls.tmp / "audit.jsonl"),
                       import_dir=str(imp), check_keys=False, web_public_keys=[envelope.b64e(bytes(cls.sk.public_key))],
                       gates={"mode": "on"})
        from zorderz_hub import places
        if not names.ANALYTICS_KEY_FILE.exists():
            names.ANALYTICS_KEY_FILE.parent.mkdir(parents=True, exist_ok=True)
            B.init_analytics_key()
        cls.region = R.load(cls.cfg)
        places.Updater(cls.cfg, store=places.Store(cls.cfg)).run_once(say=lambda t: None, force=True, by_hand=True)

    def hub(self, **cfg):
        from zorderz_hub.ops import Hub
        cfg = {**self.cfg, **cfg}
        return Hub(cfg, load_pack(cfg["pack_dir"]), ModelServer({"url": "http://127.0.0.1:9"}, token=""), Audit(cfg["audit_log"]))

    @staticmethod
    def call(hub, op, access=BLOCK, **body):
        return hub.dispatch({"op": op, "user": "wp_7", "today": "2025-09-01", "access": access, **body})

    def run_cli(self, *words):
        path = self.tmp / "hub.json"
        path.write_text(json.dumps(self.cfg))
        o, e = io.StringIO(), io.StringIO()
        gc.collect()                   # a database an earlier import left open is reported now, not among the command's words
        with contextlib.redirect_stdout(o), contextlib.redirect_stderr(e):
            code = cli.main(["--config", str(path), "gates", *words])
        return code, o.getvalue(), e.getvalue()

    def test_from_the_import_to_the_answer(self):
        for f in (G.ROADS_FILE, G.OUTBOX_FILE):
            (G.folder_of(self.cfg) / f).unlink(missing_ok=True)
        importer.run_import(self.cfg)
        hub = self.hub()
        ask = [{"street_key": "oak ave", "zip": "00012"}, {"street_key": "oak ave", "zip": "00014"},
               {"street_key": "oak ave", "zip": "00011"}]
        self.assertEqual(self.call(hub, "gated_customers", streets=ask)["data"], {"ready": False, "streets": []},
                         "no road ids yet: not ready, never 0")
        self.assertEqual(self.call(hub, "health")["data"]["gated_ready"], False)
        code, said, _ = self.run_cli("roads")
        self.assertEqual(code, 0)
        self.assertIn("on file: 2.", said)
        meta = importer.run_import(self.cfg)
        self.assertEqual(meta["parts"]["gates"]["state"], "ok")
        hub = self.hub()
        got = self.call(hub, "gated_customers", streets=ask)
        self.assertEqual([s["customers"] for s in got["data"]["streets"]], [5, "few", 0])
        self.assertTrue(got["data"]["ready"])
        self.assertTrue(self.call(hub, "health")["data"]["gated_ready"])
        lines = [json.loads(x) for x in Path(self.cfg["audit_log"]).read_text().splitlines()]
        mine = [x for x in lines if x["op"] == "gated_customers" and x.get("n")]
        self.assertEqual(mine[-1]["n"], 3)
        self.assertNotIn("oak ave", json.dumps(lines), "the audit line holds a count")
        for bad in (None, "oak ave", [{"street_key": "oak ave"}]):
            self.assertEqual(self.call(hub, "gated_customers", streets=bad)["error"]["code"], "bad_request")
        self.assertEqual(self.call(hub, "gated_customers", access=OWNER, streets=ask)["error"]["code"], "forbidden")
        for op in ("ask", "run_v2", "vocab", "list_jobs", "invoice", "search_lines", "walk_facts"):
            self.assertEqual(self.call(hub, op, question="revenue by town")["error"]["code"], "forbidden", op)

    @unittest.skipUnless(SEALS, "this copy of the sealing library has no sealed boxes")
    def test_the_scan_of_the_example_invoices(self):
        self.assertEqual(self.run_cli("roads")[0], 0)
        code, said, err = self.run_cli("scan", "--dry")
        self.assertEqual((code, err), (0, ""))
        self.assertIn("DRY RUN", said)
        self.assertTrue(self.call(self.hub(), "gates_outbox")["data"]["none"])
        code, said, _ = self.run_cli("scan")
        self.assertEqual(code, 0)
        for secret in ("4821", "7777", "Sample", "OAK", "Oak"):
            self.assertNotIn(secret, said)
        hub = self.hub()
        head = self.call(hub, "gates_outbox")["data"]
        self.assertEqual(head["pages"], 1)
        self.assertEqual(self.call(hub, "health")["data"]["outbox"]["pages"], 1)
        self.assertNotIn("counts", self.call(hub, "health")["data"]["outbox"])
        page = self.call(hub, "gates_outbox", page=0)["data"]
        items = json.loads(nacl.public.SealedBox(self.sk).decrypt(envelope.b64d(page["box"])).decode())["items"]
        got = {(i["street_key"], i["zip"]): i["text"] for i in items}
        self.assertEqual(set(got), {("oak ave", "00012"), ("oak ave", "00014")})
        text = " | ".join(i["text"] for i in items)
        self.assertIn("4821", text, "an area line: the customer's home")
        self.assertIn("2580", text, "a job site on a private street, for a customer who lives elsewhere")
        self.assertNotIn("7777", text, "a rental the invoice names is not the landlord's home")
        self.assertNotIn("1357", text, "a home on a public street")
        for bad in ("0", True, 1.5, -1, 9):
            self.assertEqual(self.call(hub, "gates_outbox", page=bad)["error"]["code"], "bad_request")
        (G.folder_of(self.cfg) / G.OUTBOX_FILE).write_text("{not json")
        self.assertEqual(self.call(hub, "gates_outbox")["error"]["code"], "gates_unreadable")
        self.assertTrue(self.call(hub, "health")["data"]["outbox"]["unreadable"])
        (G.folder_of(self.cfg) / G.OUTBOX_FILE).unlink()

    def test_off_until_the_settings_say_on(self):
        self.assertEqual(config.defaults()["gates"]["mode"], "off")
        hub = self.hub(gates=dict(G.DEFAULTS))
        self.assertEqual(self.call(hub, "health")["data"],
                         {"status": "ok", "hub_version": __import__("zorderz_hub").HUB_VERSION, "gates": {"mode": "off"},
                          "gated_ready": False, "outbox": {"none": True}})
        for op in ("gated_customers", "gates_outbox"):
            err = self.call(hub, op, streets=[{"street_key": "oak ave", "zip": "00012"}])["error"]
            self.assertEqual(err["code"], "gates_off")
            self.assertIn("turned off", err["message"])
        on, self.cfg["gates"] = self.cfg["gates"], {"mode": "off"}
        try:
            for word in ("roads", "scan"):
                code, _, err = self.run_cli(word)
                self.assertEqual(code, 1)
                self.assertIn("turned off", err)
            code, said, _ = self.run_cli("status")
            self.assertEqual(code, 0)
            self.assertIn("gate codes: off", said)
        finally:
            self.cfg["gates"] = on

    def test_the_command_says_one_line_when_it_fails(self):
        real = G.fetch_private
        try:
            for e in (polite.Trouble("maps.example.com answered HTTP 503", 503), ValueError("no"), OSError("no")):
                def fail(*a, **k):
                    raise e
                G.fetch_private = fail
                code, _, err = self.run_cli("roads")
                self.assertEqual(code, 1)
                self.assertEqual(len(err.strip().splitlines()), 1)
        finally:
            G.fetch_private = real

    def test_the_part_is_registered(self):
        p = parts.get("gates")
        self.assertEqual((p.caller, p.flag, p.is_bound, set(p.ops)),
                         ("app:zch-gates", "gates_only", True, {"gated_customers", "gates_outbox"}))


# invented invoices: five customers on private Oak Ave in Southport, one in Westvale, others elsewhere
INVOICES = """Invoice Number,Date Issued,Client Name,Organization,Email,Address Line 1,City,Zip Code,Item Name,Item Description,Notes,Line Total
1001,2024-03-04,Alex Sample,,alex@example.com,100 OAK AVE,Southport,00012,Job site,Southport (AM),,0
1001,2024-03-04,Alex Sample,,alex@example.com,100 OAK AVE,Southport,00012,Garden lamp install,gate code 4821 call first,,800.00
1002,2024-05-10,Jordan Sample,,jordan@example.com,110 OAK AVE,Southport,00012,Garden lamp install,,,800.00
1003,2024-05-11,Riley Sample,,riley@example.com,120 OAK AVE,Southport,00012,Benches install,,,450.00
1004,2024-05-12,Casey Sample,,casey@example.com,130 OAK AVE,Southport,00012,Benches install,,,450.00
1005,2024-05-13,Sam Placeholder,,sam@example.com,140 OAK AVE,Southport,00012,Rental - Northtown,,gate 7777,0
1005,2024-05-13,Sam Placeholder,,sam@example.com,140 OAK AVE,Southport,00012,Benches install,,,450.00
1006,2024-06-01,Morgan Placeholder,,morgan@example.com,100 OAK AVE,Westvale,00014,Mailbox install,,,500.00
1007,2024-06-02,Blake Placeholder,,blake@example.com,100 MAIN ST,Northtown,00011,Mailbox install,gate code 1357,,500.00
1008,2024-06-03,Robin Placeholder,,robin@example.com,110 PINE ST,Westvale,00014,Job site: 120 Oak Ave,,keypad 2580,0
1008,2024-06-03,Robin Placeholder,,robin@example.com,110 PINE ST,Westvale,00014,Shelves,,,480.00
"""


if __name__ == "__main__":
    unittest.main()
