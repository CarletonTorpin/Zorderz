"""The hub reads a priced line with care as the website does (zorderz_hub/adapters/goods.py, ZCC_Goods in the Commission app).

The rows `goods` of tests/unit/support/sold-rule.json hold both; and where PHP is at hand, some thousand made-up invoices go
through both, and every count has to be the same.
"""
import json
import random
import subprocess
import unittest

import _env
import test_stated_count as T
from zorderz_hub import feed
from zorderz_hub.adapters import billing_csv as B, goods as G

FACTS = ("sold_new", "only_with", "on_line")


def classifier(catalog, work_again=(), **settings):
    names = {c["id"]: c["name"] for c in catalog}

    def row(c):
        lines = [{k: names.get(v, v) if k in ("is", "adds") else v for k, v in r.items()} for r in c.get("on_line", ())]
        return {**c, "units": True, "on_line": lines}
    return {"products": [row(c) for c in catalog], "not_work_words": T.NOT_WORK, "goods": {"from": "2026-01", **settings},
            "counting": {"work_again": list(work_again)}}


PHP = T.PHP.replace("array( 'on_job' => $c['on_job'] ) )", "array( 'on_job' => $c['on_job'] ) ) + array_intersect_key( $c, array( 'sold_new' => 1, 'only_with' => 1, 'on_line' => 1 ) )") \
    .replace("$u = ZCC_Classifier::invoice_units( array_map(", "$u = ZCC_Classifier::invoice_units( ZCC_Goods::with_care( array_map(").replace("}, $lines ) );", "}, $lines ) ) );")


def php(catalog, invoices):
    script = _env.BASE / "goods.php"
    script.write_text(PHP % {"root": T.ROOT}, encoding="utf-8")
    r = subprocess.run(["php", "-d", "display_errors=stderr", str(script)], input=json.dumps({"catalog": catalog, "lines": [], "invoices": invoices, "work_again": []}),
                       capture_output=True, text=True, timeout=300)
    if r.returncode or r.stderr:
        raise AssertionError(r.stdout[-2000:] + r.stderr[-2000:])
    return json.loads(r.stdout)["invoices"]


@unittest.skipUnless(T.TABLE.is_file(), "the website's tests are not beside the hub")
class TableTest(unittest.TestCase):
    def test_both_sides_read_by_the_same_words(self):
        for k, v in T.table()["goods_words"].items():
            self.assertEqual(getattr(G, k), v, k)

    def test_every_row(self):
        t = T.table()
        ids = {c["name"]: c["id"] for c in t["goods_catalog"]}
        self.assertGreater(len(t["goods"]), 80)
        for case in t["goods"]:
            own = {k: case[k] for k in ("work_words", "pair_words") if k in case}
            cls = B.Classifier(classifier(t["goods_catalog"], case.get("work_again", ()), free_pieces="count" if case.get("free", True) else "skip", **own))
            lines = [{"key": cls.line(f"{x['name']} {x['text']}")[0], "qty": x["qty"], "cents": round(x["amount"] * 100), "name": x["name"],
                      "text": x["text"]} for x in case["lines"]]
            units, look = B.count_units(lines, cls, careful=True)
            got = {}
            for d in units:
                for k, n in d.items():
                    if k in ids and n:
                        got[ids[k]] = got.get(ids[k], 0) + n
            self.assertEqual((got, len(look)), (case["units"], case.get("look", 0)), case["name"])

    def test_work_at_the_customers_place_is_sold_like_any_other(self):
        """The website can leave it out of the pay by the piece (`paid`). The hub pays nobody: it counts what was sold, with care or
        without."""
        t = T.table()
        ids = {c["name"]: c["id"] for c in t["goods_catalog"]}
        cls = B.Classifier(classifier(t["goods_catalog"]))
        for case in t["at_site"]:
            for careful in (False, True):
                lines = [{"key": cls.line(f"{x['name']} {x['text']}")[0], "qty": x["qty"], "cents": round(x["amount"] * 100), "name": x["name"],
                          "text": x["text"]} for x in case["lines"]]
                got = {}
                for d in B.count_units(lines, cls, careful=careful)[0]:
                    for k, n in d.items():
                        if k in ids and n:
                            got[ids[k]] = got.get(ids[k], 0) + n
                self.assertEqual(got, case["sold"], (case["name"], careful))

    def test_nothing_is_read_so_before_its_month(self):
        t = T.table()
        for start, day, want in (("", "2026-05-01", False), ("2026-05", "2026-04-30", False), ("2026-05", "2026-05-01", True), ("May", "2026-05-01", False), ("2026-05", "", False)):
            self.assertIs(B.Classifier({**classifier(t["goods_catalog"]), "goods": {"from": start}}).goods.applies(day), want, (start, day))
        self.assertFalse(B.Classifier({}).goods.applies("2026-05-01"))


class Lines(T.Lines):
    """Made-up lines as in test_stated_count.py, and with what this reading is about."""
    LEAD = T.Lines.LEAD + ("Re-wire ", "Service on ", "Adjust ", "Remove old ", "Take off the ", "Switch for the old ", "Double ", "Pair of ", "Restored ", "House in ", "Re wire hall, new ", "Dbl ")
    AFTER = T.Lines.AFTER + (" (160)", " (220)", " re-wired", ", serviced", " Drive", " road", ", double", " dbl", ", pair", ", triple", " for a double desk", " with dimmer", ", in brass", ", brass screws", ", large shade", ", x-large shade",
                             ", no dimmer", ", customer will buy the dimmer", " lamp", ", floor", " re wire with dimmers", ", gold, painted", ", free service", " + install Alta lamp", " and Brio lamp", ", re-install", " 2200")

    def invoice(self):
        r, out = self.rng, []
        for _ in range(r.randint(1, 4)):
            name, text = self.line()
            qty = r.choice((1, 1, 1, 1, 1, 2, 3, 0, 2.5))
            one = r.choice((40, 50, 90, 100, 110, 120, 160, 190, 210, 260, 320, 480, 600, 0, -120))
            out.append({"name": name, "text": text, "qty": qty, "amount": round(one * (qty or 1), 2)})
        return out


@unittest.skipUnless(T._php_ok(), "the website's reader (or PHP) is not here")
class BothSidesTest(unittest.TestCase):
    INVOICES, SEED = 2500, 11

    def test_an_invoice_counts_the_same_through_the_import(self):
        catalog = T.table()["goods_catalog"]
        make, pack_data = Lines(self.SEED, catalog), classifier(catalog, work_words=["loose socket"])
        cls = B.Classifier(pack_data)

        def one_product(x):                                             # as in test_stated_count.py
            name, both = (cls.product(t)[0] for t in (x["name"], f"{x['name']} {x['text']}"))
            return name in (both, cls.other)
        invoices = []
        while len(invoices) < self.INVOICES:
            made = make.invoice()
            invoices += [made] if all(map(one_product, made)) else []
        web = php(catalog, invoices)
        folder, pack = _env.BASE / "goods-both-sides", _env.BASE / "goods-both-sides-pack"
        folder.mkdir(exist_ok=True)
        pack.mkdir(exist_ok=True)
        (folder / feed.LIVE_CSV).write_text(feed.csv_text({str(i + 1): {
            "n": str(i + 1), "id": i + 1, "c": "Alex Example", "i": "2026-01-10", "d": "", "p": "", "s": "sent", "v": 0, "u": "2026-01-10 10:00:00", "e": "",
            "L": [{"n": x["name"], "d": x["text"], "r": "0", "q": str(x["qty"]), "t": f"{x['amount']:.2f}"} for x in lines]} for i, lines in enumerate(invoices)}), encoding="utf-8")
        (pack / "catalog.yml").write_text(json.dumps({"charts": pack_data}), encoding="utf-8")
        tables, _ = B.build(folder, key=b"k" * 32, pack_dir=pack)
        lines, lots = tables["lines_clean"], tables["lot_components_clean"]
        ids, of_line = {c["name"]: c["id"] for c in catalog}, dict(zip(lines["line_id"], lines["invoice_no"]))
        got, look = {}, lines.groupby("invoice_no")["look"].sum().to_dict()
        for no, family, n in [*zip(lines["invoice_no"], lines["family"], lines["units"]),
                              *((of_line[k], f, n) for k, f, n in zip(lots["line_id"], lots["family"], lots["est_units"]))]:
            if n == n and n is not None and family in ids:
                d = got.setdefault(no, {})
                d[ids[family]] = d.get(ids[family], 0) + n
        counted = 0
        for i, (lines_, want) in enumerate(zip(invoices, web)):
            mine = {k: round(n + 1e-9, 2) for k, n in got.get(str(i + 1), {}).items() if round(n, 6)}
            self.assertEqual((mine, look.get(str(i + 1), 0)), (want["units"], want["look"]), json.dumps(lines_))
            counted += bool(mine)
        self.assertGreater(counted, self.INVOICES // 3, "many of them sold something")


if __name__ == "__main__":
    unittest.main()
