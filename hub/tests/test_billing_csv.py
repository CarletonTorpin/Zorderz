"""The CSV import: how a file writes its amounts and dates, how many were sold, and what the figures make of drafts and
of invoices collected from a saved card. Invented invoices only."""
import json
import shutil
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
import pandas as pd
from zorderz_hub import compute, feed, importer, store
from zorderz_hub.adapters import billing_csv, csv_formats
from zorderz_hub.pack import load_pack

HEAD = "Invoice Number;Date Issued;Status;Client Name;Zip Code;City;Item;Quantity;Rate;Line Total"
PACK = _env.HUB / "packs" / "example"
SOLD_RULE = _env.HUB.parent / "tests" / "unit" / "support" / "sold-rule.json"


class Folder(unittest.TestCase):
    def setUp(self):
        self.dir = Path(tempfile.mkdtemp(prefix="csv-", dir=_env.BASE))
        self.addCleanup(shutil.rmtree, self.dir, ignore_errors=True)

    def put(self, name, rows):
        """A file of rows [no, day, status, customer, item, qty, rate, total]."""
        import csv
        with open(self.dir / name, "w", newline="", encoding="utf-8") as f:
            w = csv.writer(f)
            w.writerow(HEAD.split(";"))
            for no, day, status, who, item, qty, rate, total in rows:
                w.writerow([no, day, status, who, "00011", "Northtown", item, qty, rate, total])

    def build(self, **settings):
        return billing_csv.build(self.dir, key=b"k" * 32, pack_dir=PACK, billing_csv=settings or None)

    def lines(self, **settings):
        tables, meta = self.build(**settings)
        return tables["lines_clean"], meta["import_notes"]

    def data(self, **settings):
        """What the store gives back: the figures are made from this."""
        tables, meta = self.build(**settings)
        path = self.dir / "store" / "charts.sqlite"
        store.save(str(path), tables, meta)
        return store.load(str(path))


def lamp(no, qty, total, day="2026-01-10", status="paid", item="Garden lamp install", rate="300", who="Alex Example"):
    return [no, day, status, who, item, qty, rate, total]


class FormatTest(Folder):
    def test_one_cell_at_a_time(self):
        point, comma = csv_formats.Format("."), csv_formats.Format(",")
        for text, cents in (("1,234.50", 123450), ("$1,080.00 USD", 108000), ("1'234.50", 123450), ("1 234.50", 123450),
                            ("(50.00)", -5000), ("$(50.00)", -5000), ("-50.00", -5000), ("50.00-", -5000),
                            ("\u221250.00", -5000), ("50.00 CR", -5000), (".5", 50), ("$.50", 50), ("50.-", 5000),
                            ("kr.500", 50000), ("0.125", 13), ("1,23,456.50", 12345650), ("1,234", 123400)):
            self.assertEqual(point.cents(text), (cents, False), text)
        for text, cents in (("1.234,50", 123450), ("1234,50", 123450), ("1 234,50", 123450), ("1\u202f234,50", 123450),
                            ("\u20ac 99,90", 9990), ("99,90 \u20ac", 9990), ("(50,00)", -5000), ("50,-", 5000), ("1.234", 123400),
                            ("1.234.567,89", 123456789)):
            self.assertEqual(comma.cents(text), (cents, False), text)
        for text in ("", " ", "-", "n/a", None):
            self.assertEqual(point.cents(text), (None, False), repr(text))
        for f, text in ((point, "1.234,50"), (point, "12,50"), (comma, "1,234.50"), (comma, "0.125"), (point, "10%"),
                        (point, "12 x 24"), (point, "to be agreed"), (point, "1,2,3")):
            self.assertEqual(f.cents(text), (None, True), text)

    def test_a_file_settles_its_own_decimal_mark(self):
        self.put("a.csv", [lamp("1001", "2,5", "1.234,50", rate="493,80"), lamp("1002", "1,00", "1.234", rate="1.234"),
                           lamp("1003", "1", "(50,00)", rate="")])
        lines, notes = self.lines()
        self.assertEqual(list(lines["line_cents"]), [123450, 123400, -5000])
        self.assertEqual(list(lines["qty"]), [2.5, 1.0, 1.0])
        self.assertEqual(notes, [])

    def test_an_american_file_reads_as_ever(self):
        self.put("a.csv", [lamp("1001", "3", "1,234.50", day="3/4/2026"), lamp("1002", "1,000", "$2,000.00 USD", day="12/31/2025"),
                           lamp("1003", "1", "1,234", day="2026-04-03")])
        lines, notes = self.lines()
        self.assertEqual(list(lines["line_cents"]), [123450, 200000, 123400])
        self.assertEqual(list(lines["qty"]), [3.0, 1000.0, 1.0])
        self.assertEqual([d.strftime("%Y-%m-%d") for d in lines["issued"]], ["2026-03-04", "2025-12-31", "2026-04-03"])
        self.assertEqual(notes, [])

    def test_one_day_above_twelve_settles_every_date_of_the_file(self):
        self.put("a.csv", [lamp("1001", "1", "10.00", day="03/04/2026"), lamp("1002", "1", "10.00", day="13/04/2026"),
                           lamp("1003", "1", "10.00", day="31/12/25")])
        lines, notes = self.lines()
        self.assertEqual([d.strftime("%Y-%m-%d") for d in lines["issued"]], ["2026-04-03", "2026-04-13", "2025-12-31"])
        self.assertEqual(notes, [])

    def test_what_nothing_settles_is_a_guess_and_said(self):
        self.put("a.csv", [lamp("1001", "1", "10.00", day="03/04/2026"), lamp("1002", "1", "10.00", day="04/04/2026")])
        lines, notes = self.lines()
        self.assertEqual(lines["issued"][0].strftime("%Y-%m-%d"), "2026-03-04")
        self.assertEqual(len(notes), 1)
        self.assertIn("file 1 of 1: Dates like 03/04/2026 that could be read two ways: 1.", notes[0])
        self.assertIn("month first", notes[0])
        lines, notes = self.lines(day_first=True)
        self.assertEqual((lines["issued"][0].strftime("%Y-%m-%d"), notes), ("2026-04-03", []))

    def test_points_or_a_decimal_comma_mean_the_day_first(self):
        self.put("a.csv", [lamp("1001", "1", "10.00", day="03.04.2026")])
        self.assertEqual(self.lines()[0]["issued"][0].strftime("%Y-%m-%d"), "2026-04-03")
        self.put("a.csv", [lamp("1001", "1", "10,00", day="03/04/2026")])
        lines, notes = self.lines()
        self.assertEqual(lines["issued"][0].strftime("%Y-%m-%d"), "2026-04-03")
        self.assertIn("day first", notes[0])

    def test_a_file_that_cannot_tell_follows_the_others_then_the_setting(self):
        self.put("a.csv", [lamp("1001", "1", "10,50", day="13/04/2026")])
        self.put("b.csv", [lamp("1002", "1", "1.234", day="03/04/2026", rate="1.234")])
        lines, notes = self.lines()
        self.assertEqual(list(lines["line_cents"]), [1050, 123400])
        self.assertEqual(lines["issued"][1].strftime("%Y-%m-%d"), "2026-04-03")
        self.assertEqual(notes, [])
        (self.dir / "a.csv").unlink()
        self.assertEqual(self.lines()[0]["line_cents"][0], 123)
        self.assertEqual(self.lines(decimal=",")[0]["line_cents"][0], 123400)

    def test_a_file_that_shows_it_beats_the_setting(self):
        self.put("a.csv", [lamp("1001", "1", "1,234.50")])
        lines, notes = self.lines(decimal=",")
        self.assertEqual(lines["line_cents"][0], 123450)
        self.assertIn("The settings say a decimal comma", notes[0])

    def test_what_cannot_be_read_is_counted_and_never_another_number(self):
        self.put("a.csv", [lamp("1001", "1", "10.00"), lamp("1002", "1", "20.00"), lamp("1003", "1", "12,50"),
                           lamp("1004", "1", "see note"), lamp("1005", "1", "30.00", day="soon"), lamp("1006", "", "")])
        tables, meta = self.build()
        lines = tables["lines_clean"]
        self.assertEqual([None if pd.isna(v) else int(v) for v in lines["line_cents"]], [1000, 2000, None, None, 3000, None])
        self.assertEqual(list(lines["work"]), [True, True, False, False, True, False])
        text = " ".join(meta["import_notes"])
        for part in ("written two ways", "2 amounts could not be read", "1 date could not be read"):
            self.assertIn(part, text)
        log = tables["import_log_clean"]
        self.assertEqual(list(log.columns), ["file", "what", "text"])
        self.assertNotIn("a.csv", " ".join(log["text"]) + " ".join(log["file"]), "a file's name can hold a person's")

    def test_the_hubs_own_live_file_is_read_as_it_is_written(self):
        inv = {"n": "1001", "id": 1, "c": "Alex Example", "i": "2026-04-03", "d": "", "p": "", "s": "paid", "v": 0,
               "u": "2026-04-03 10:00:00", "e": "", "L": [{"n": "Garden lamp install", "d": "", "r": "1.250", "q": "1.250", "t": "1.563"}]}
        (self.dir / feed.LIVE_CSV).write_text(feed.csv_text({"1": inv}), encoding="utf-8")
        self.put("z.csv", [lamp("1002", "1", "10,50")])
        lines, notes = self.lines(decimal=",", day_first=True)
        live = lines[lines["invoice_no"] == "1001"].iloc[0]
        self.assertEqual((live["line_cents"], live["qty"], notes), (156, 1.25, []))

    def test_a_setting_that_cannot_be_used_is_said(self):
        self.put("a.csv", [lamp("1001", "1", "10.00")])
        lines, notes = self.lines(decimal="comma", day_first="yes")
        self.assertEqual((lines["line_cents"][0], len(notes)), (1000, 2))
        self.assertIn("settings: billing_csv.decimal 'comma'", notes[0])

    def test_a_changed_setting_reads_the_files_again(self):
        self.assertEqual(importer.settings_stamp({"billing_csv": {"decimal": "", "day_first": None}}), "")
        a, b = (importer.settings_stamp({"billing_csv": s}) for s in ({"decimal": ","}, {"decimal": ",", "day_first": False}))
        self.assertTrue(a and b and a != b)
        self.assertIn("how the exports write", importer._what_changed("x" + a, "x" + b))


class SoldTest(Folder):
    @unittest.skipUnless(SOLD_RULE.is_file(), "the website's tests are not beside the hub")
    def test_the_hub_and_the_website_count_alike(self):
        cases = json.loads(SOLD_RULE.read_text(encoding="utf-8"))["cases"]
        self.assertGreater(len(cases), 20)
        for c in cases:
            got, look = billing_csv.count_units([{"key": "a", "qty": ln["qty"], "cents": round(ln["amount"] * 100), "text": ln["text"]}
                                                 for ln in c["lines"]])
            self.assertEqual((float(compute.round_units(sum(d["a"] for d in got))), look), (c["units"], set()), c["name"])

    def test_what_came_back_comes_off_its_own_product(self):
        got, _ = billing_csv.count_units([{"key": "a", "qty": 2, "cents": 200, "text": ""}, {"key": "b", "qty": 2, "cents": 200, "text": ""},
                                          {"key": "b", "qty": -3, "cents": -300, "text": ""}, {"key": "a", "qty": None, "cents": 5, "text": ""}])
        self.assertEqual(got, [{"a": 2.0}, {"b": 2.0}, {"b": -2.0}, None])

    def test_a_list_counts_each_of_its_products_and_its_money_once(self):
        self.put("a.csv", [lamp("1001", "1", "1800.00", item="2 garden lamps, 3 benches and a shelf"), lamp("1002", "4", "1200.00", item="Bench install")])
        data = self.data()
        f = self.figures(data, ["Garden lamps", "Benches", "Shelves"], split="product")
        got = {m: {g["group"]: g["value"] for g in f[m]["group_totals"]} for m in f}
        self.assertEqual(got["units"], {"Garden lamps": 2, "Benches": 7, "Shelves": None}, "a product whose units are not counted has none")
        self.assertEqual(got["jobs"], {"Garden lamps": 1, "Benches": 2, "Shelves": 1})
        self.assertEqual(sorted(got["revenue"].values()), [0, 1200, 1800], "nobody knows what one of several costs: the money stays on the line's own product")
        self.assertEqual((f["revenue"]["totals"]["value"], f["jobs"]["totals"]["value"], f["units"]["units_estimated"]), (3000, 2, False))

    def test_a_product_named_only_in_the_text_under_the_name(self):
        inv = {"n": "1001", "id": 1, "c": "Alex Example", "i": "2026-04-03", "d": "", "p": "", "s": "paid", "v": 0, "u": "2026-04-03 10:00:00", "e": "",
               "L": [{"n": n, "d": d, "r": "0", "q": "1", "t": t} for n, d, t in (
                   ("Outdoor", "Supply 3 garden lamps", "900.00"), ("Garden lamp", "near the benches", "300.00"), ("Outdoor", "as agreed", "50.00"),
                   ("Discount", "for the garden lamps", "-90.00"))]}
        (self.dir / feed.LIVE_CSV).write_text(feed.csv_text({"1": inv}), encoding="utf-8")
        lines, _ = self.lines()
        self.assertEqual(list(lines["family"]), ["Garden lamps", "Garden lamps", "Other", "Other"], "the name first, then the text; a discount is no product")
        self.assertEqual([None if pd.isna(v) else v for v in lines["units"]], [3.0, 1.0, None, None])

    def test_a_list_that_came_back(self):
        self.put("a.csv", [lamp("1001", "1", "1800.00", item="2 garden lamps, 3 benches"), lamp("1001", "-1", "-1800.00", item="2 garden lamps, 3 benches")])
        f = self.figures(self.data(), ["Garden lamps", "Benches"])
        self.assertEqual([f[m]["totals"]["value"] for m in ("units", "revenue")], [0, 0])

    def test_a_product_that_is_another_one_when_the_rest_of_the_invoice_says_so(self):
        cat = {"products": [{"name": "Garden lamps", "words": ["garden lamp", "garden lamps"], "units": True, "on_job": [{"says": ["pond"], "is": "Pond lamps"}]},
                            {"name": "Pond lamps", "words": ["pond lamp"], "units": True}, {"name": "Benches", "words": ["bench"]}], "not_work_words": ["discount"]}
        real, billing_csv._catalog = billing_csv._catalog, lambda pack_dir: cat
        self.addCleanup(setattr, billing_csv, "_catalog", real)
        self.put("a.csv", [lamp("1001", "3", "900.00", item="Garden lamps"), lamp("1001", "1", "0.00", item="Beside the pond"), lamp("1002", "2", "600.00", item="Garden lamps"),
                           lamp("1003", "4", "1200.00", item="Garden lamps"), lamp("1003", "1", "-20.00", item="Pond discount")])
        lines = self.build()[0]["lines_clean"]
        self.assertEqual(list(lines["family"]), ["Pond lamps", "Other", "Garden lamps", "Garden lamps", "Other"])
        self.assertEqual([None if pd.isna(v) else v for v in lines["units"]], [3.0, None, 2.0, 4.0, None])

    def test_a_heading_counts_once_and_beside_the_money(self):
        self.put("a.csv", [lamp("1001", "1", "0.00", item="(17) garden lamps"), lamp("1001", "1", "3400.00", item="Garden lamp")])
        lines = self.build()[0]["lines_clean"]
        self.assertEqual(list(lines["units"]), [0.0, 17.0])

    def test_a_line_that_waits_for_a_person_is_said(self):
        self.put("a.csv", [lamp("1001", "1", "900.00", item="5 garden lamps, 2 white garden lamps"), lamp("1002", "3", "900.00"), lamp("1003", "1", "0.00", item="2 stools and a garden lamp"),
                           lamp("1004", "1", "0.00", item="(9) garden lamps"), lamp("1004", "4", "900.00")])
        tables, meta = self.build()
        lines = tables["lines_clean"]
        self.assertEqual([None if pd.isna(v) else v for v in lines["units"]], [None, 3.0, 0.0, 0.0, 4.0], "not known is blank; a line at no price only describes")
        self.assertEqual(list(lines["look"]), [1, 0, 0, 1, 0])
        self.assertEqual(len(meta["import_notes"]), 1)
        self.assertIn("2 lines count no units until a person looks", meta["import_notes"][0])
        self.assertIn("Invoices 1001, 1004.", meta["import_notes"][0])
        f = self.figures(self.data())
        self.assertEqual(f["units"]["totals"]["value"], 7)
        self.assertEqual([n for n in f["units"]["notes"] if "look" in n or "blank" in n], ["2 lines are not counted until a person looks: how many they sell can be read two ways."])
        self.assertFalse(any("person looks" in n for n in f["revenue"]["notes"]), "money is money")
        self.assertFalse(any("person looks" in n for n in self.figures(self.data(), ["Benches"])["units"]["notes"]))

    def test_a_count_measured_on_the_job_settles_it(self):
        self.put("a.csv", [lamp("1001", "1", "900.00", item="5 garden lamps, 2 white garden lamps")])
        data = self.data()
        data.measured = {"Garden lamps": {"1001": 5}}
        u = self.figures(data)["units"]
        self.assertEqual(u["totals"]["value"], 5)
        self.assertFalse(any("person looks" in n for n in u["notes"]), u["notes"])

    def test_the_pack_brings_a_business_s_own_words(self):
        cat = {"products": [{"name": "Lampe", "words": ["lampe", "lampen"], "units": True}]}
        lines = [{"key": "Lampe", "qty": 1, "cents": 100, "name": n, "text": ""} for n in ("vier Lampen", "3 bunte Lampen", "4 M\u00e4rz, 3 Lampen")]

        def pieces(c):
            return [sum(billing_csv.count_units([ln], c)[0][0].values()) for ln in lines]
        self.assertEqual(pieces(billing_csv.Classifier(cat)), [1, 1, 0], "the last can be read two ways: a date, or four of something")
        own = billing_csv.Classifier({**cat, "counting": {"number_words": {"vier": 4}, "describing_words": ["bunte"], "months": ["M\u00e4rz"]}})
        self.assertEqual(pieces(own), [4, 3, 3])
        self.assertEqual(pieces(billing_csv.Classifier({**cat, "counting": {"number_words": ["vier"], "months": 3}})), [1, 1, 0], "a value that is no list of words is no word")

    def test_an_update_of_the_rules_reads_the_files_again(self):
        self.put("a.csv", [lamp("1001", "3", "900.00")])
        now = billing_csv.source_fingerprint(self.dir)
        self.addCleanup(setattr, billing_csv, "READING_RULES", billing_csv.READING_RULES)
        billing_csv.READING_RULES = "2"
        self.assertNotEqual(billing_csv.source_fingerprint(self.dir), now)

    def figures(self, data, products=("Garden lamps",), **more):
        pack = load_pack(PACK)
        out = {}
        for m in ("units", "jobs", "revenue"):
            spec = compute.base_spec(pack)
            spec.update(measure=m, date_from="2026-01-01", date_to="2026-12-31", split=more.get("split", "none"), time_grain="none")
            spec["filters"]["products"] = list(products)
            if more.get("payment"):
                spec["filters"]["payment"] = more["payment"]
            out[m] = compute.run(data, pack, spec)
        return out

    def test_the_figures_of_an_invoice(self):
        self.put("a.csv", [lamp("1001", "3", "900.00"), lamp("1001", "-1", "-300.00", item="Garden lamp returned"),
                           lamp("1001", "0", "0.00", item="Garden lamp larger"), lamp("1002", "2.5", "750.00"),
                           lamp("1003", "0", "0.00", item="Garden lamp option"), lamp("1003", "1", "90.00", item="Fence post install")])
        f = self.figures(self.data())
        self.assertEqual([f[m]["totals"]["value"] for m in ("units", "jobs", "revenue")], [4.5, 2, 1350])

    def test_a_draft_is_not_sold(self):
        self.put("a.csv", [lamp("1001", "3", "900.00"), lamp("1002", "5", "1500.00", status="draft", who="Jordan Sample")])
        data = self.data()
        f = self.figures(data)
        self.assertEqual([f[m]["totals"]["value"] for m in ("units", "jobs", "revenue")], [3, 1, 900])
        self.assertIn("1 draft invoice ($1,500.00) is not counted: never sent, so not sold.", f["revenue"]["notes"])
        self.assertEqual(sorted(data.customers["jobs"]), [0, 1])
        by = self.figures(data, split="payment")["revenue"]
        self.assertEqual({g["group"]: g["value"] for g in by["group_totals"]}, {"Paid": 900, "Draft": 1500})
        self.assertTrue(any("includes 1 draft" in n for n in by["notes"]), by["notes"])

    def test_a_draft_is_no_job_on_the_customer_s_card(self):
        self.put("a.csv", [lamp("1001", "3", "900.00"), lamp("1002", "5", "1500.00", status="draft")])
        data, pack = self.data(), load_pack(PACK)
        sent, draft = (compute.invoice_card(data, pack, n)[0]["history"] for n in ("1001", "1002"))
        self.assertEqual((sent["jobs_total"], sent["job_index"]), (1, 1))
        self.assertEqual((draft["jobs_total"], draft["job_index"]), (1, None))

    def test_only_drafts_say_so(self):
        self.put("a.csv", [lamp("1002", "5", "1500.00", status="draft")])
        out = self.figures(self.data())["jobs"]
        self.assertTrue(out["empty"])
        self.assertIn("1 draft invoice is not counted", out["notes"][0])

    def test_no_drafts_no_note(self):
        self.put("a.csv", [lamp("1001", "3", "900.00")])
        self.assertFalse(any("draft" in n for n in self.figures(self.data())["revenue"]["notes"]))

    def test_collected_from_a_saved_card_is_paid(self):
        self.put("a.csv", [lamp("1001", "1", "500.00", status="autopaid"), lamp("1002", "1", "500.00", status="Auto-Paid"),
                           lamp("1003", "1", "500.00", status="paid"), lamp("1004", "1", "500.00", status="partial")])
        data = self.data()
        self.assertEqual(sorted(compute.payment_of_invoice(data).values()), ["Paid", "Paid", "Paid", "Unpaid"])
        self.assertEqual([self.figures(data, payment=p)["revenue"]["totals"]["value"] for p in ("paid", "unpaid")], [1500, 500])

    def test_one_rounding(self):
        self.assertEqual([float(compute.round_units(v)) for v in (2.5, 2.125, -2.125, 3.0, 0.9999)], [2.5, 2.13, -2.13, 3.0, 1.0])
        self.assertEqual(float(compute.round_units(12.4, True)), 12.0, "an estimate is a whole number")
        self.assertTrue(pd.isna(compute.round_units(float("nan"))))


if __name__ == "__main__":
    unittest.main()
