"""The two halves of the totals-only level agree: the hub's answers (agg.py) and the website's own check of them
(ZCH_Agg_Shape in the Charts app, which rebuilds a reply from a list of what it knows and drops the rest).

Every kind of answer comes out of that check as it went in. The fixed notes, the kinds of chip and the heads of the
"read as" lines are compared word for word there, so a word changed on one side alone would quietly go missing from the
page: this is where that shows. Skipped where there is no PHP or no such class.
"""
import json
import random
import re
import shutil
import subprocess
import unittest
from pathlib import Path

import _env
from _ledger import TODAY, day, job, ledger, make_hub, people
from zorderz_hub import agg, amounts, parts

DOOR = Path(__file__).resolve().parents[2] / "zorderz-apps" / "apps" / "charts" / "includes"
SHAPE = DOOR / "class-zch-agg-shape.php"

PHP = r"""<?php
define( 'ABSPATH', '/' );
class ZDZ_Business_Profile { public static function sign() { return %(sign)s; } }      // the website's own setting
require %(cls)s;
$out = array();
foreach ( json_decode( stream_get_contents( STDIN ), true ) as $x ) {
	$out[] = 'vocab' === $x['op'] ? ZCH_Agg_Shape::shape_vocab( $x['data'], $x['money'], true ) : array(
		'reply' => ZCH_Agg_Shape::shape( $x['data'], $x['money'] ),
		'sends' => ZCH_Agg_Shape::clean_spec( $x['spec'], $x['money'] ),
	);
}
echo json_encode( $out, JSON_PRESERVE_ZERO_FRACTION );
"""

QUESTIONS = ("revenue by town in 2024", "how many customers did we have in 2023", "jobs by month in 2024",
             "average job by product last year", "units by product in 2024", "repair jobs in Northtown in 2024",
             "jobs over $500 by year", "unpaid jobs by town", "jobs except Southport by year", "revenue by zip code in 2024",
             "jobs in the North by year", "customers by brand", "jobs in 1970", "who are our best customers",
             "list the invoices for Alex")

SPECS = (
    {"measure": "jobs"}, {"measure": "customers", "split": "area"}, {"measure": "jobs", "split": "product", "grain": "year"},
    {"measure": "avg_job", "split": "product"}, {"measure": "units", "split": "tag_brand"}, {"measure": "revenue", "split": "zip"},
    {"measure": "revenue", "split": "area", "grain": "month", "periods": ["2024"]}, {"measure": "customers", "grain": "year"},
    {"measure": "units", "split": "area", "periods": ["2023-q2"]}, {"measure": "jobs", "periods": ["2024-07"]},
    {"measure": "revenue", "filters": {"areas": ["Northtown", "Southport"], "job_min": 250, "job_max": 5000}},
    {"measure": "jobs", "split": "area", "filters": {"zips": ["00011", "00013"], "payment": "paid"}},
    {"measure": "jobs", "grain": "year", "filters": {"regions": ["North"], "work_types": ["Repairs"]}},
    {"measure": "units", "split": "product", "filters": {"products": ["Garden lamps"], "payment": "unpaid"}},
    {"measure": "customers", "filters": {"tags": ["Brightline"], "exclude_areas": ["Eastvale"]}},
    {"measure": "jobs", "filters": {"exclude_products": ["Shelves"], "exclude_tags": ["Northstar"],
                                    "exclude_work_types": ["Repairs"]}},
    {"measure": "jobs", "periods": ["2022"]}, {"measure": "jobs", "periods": ["2024-07-01"]}, {"measure": "salaries"},
)


def _php_ok():
    php = shutil.which("php")
    if not php or not SHAPE.exists():
        return False
    r = subprocess.run([php, "-r", "echo function_exists('mb_substr') ? 'y' : 'n';"], capture_output=True, text=True, timeout=30)
    return r.stdout.strip() == "y"


def sales():
    """Three years of made-up jobs: some with two products or two brands, some with no count of units or an estimated
    one, and one town with too few customers to be shown."""
    rng, out = random.Random(11), []
    for i in range(420):
        base = dict(day="%d-%02d-%02d" % (rng.choice((2023, 2024, 2025)), rng.randint(1, 8), rng.randint(1, 28)),
                    town=rng.choice(("Northtown", "Southport", "Eastvale")), number=5001 + i,
                    status=rng.choice(("paid", "paid", "sent")), work=rng.choice(("Installation", "Repairs")),
                    tags=rng.choice(("Brand: Brightline", "Brand: Northstar", "Brand: Brightline; Brand: Northstar", "")))
        for product in rng.choice((("Garden lamps",), ("Shelves",), ("Garden lamps", "Shelves"))):
            out.append(job("c%d" % rng.randrange(150), product=product, dollars=rng.choice((120.5, 480, 999.99, 7600.25)),
                           units=rng.choice((1, 2.5, float("nan"))), guessed=rng.random() < 0.1, **base))
    return out + people(2, "few", town="Westvale", day="2024-03-05")


def plain(value):
    """The same with plain spaces: the website writes each space that does not break ("kr1 234") as one."""
    return json.loads(json.dumps(value, ensure_ascii=False).replace("\u00a0", " "))


@unittest.skipUnless(_php_ok(), "the website's check of this level (or PHP) is not here")
class WebsiteCheckTest(unittest.TestCase):
    MONEY = {}                                    # how the business writes amounts (config.py); {}: "$1,234.50"

    @classmethod
    def setUpClass(cls):
        kept = agg.hub_today, agg.FLOOR_SECONDS, agg.DEADLINE_SECONDS
        agg.hub_today, agg.FLOOR_SECONDS, agg.DEADLINE_SECONDS = (lambda: day(TODAY)), 0, 0
        try:
            hub = make_hub(ledger(sales()), agg={"mode": "on"}, **cls.MONEY)
            for key in ("agg caller", "agg"):
                hub.allow(key, "nobody", 10 ** 9)
            block = {"caller": "app:zch-agg", "agg_only": True, "ops": ["health", "vocab", "ask", "run_v2"], "kiosk": False}
            cls.sent = []
            for money in (True, False):
                for op, key, values in (("vocab", "none", ("",)), ("ask", "question", QUESTIONS), ("run_v2", "spec", SPECS)):
                    for v in values:
                        r = hub.dispatch({"op": op, "user": "wp_7", "today": TODAY, "access": dict(block, money=money), key: v})
                        spec = v if op == "run_v2" else (r.get("data") or {}).get("spec")
                        cls.sent.append({"op": op, "money": money, "asked": v, "spec": spec, "data": r["data"]})
            sign = amounts.sign()
        finally:
            agg.hub_today, agg.FLOOR_SECONDS, agg.DEADLINE_SECONDS = kept
            amounts.set_current({})
        script = _env.BASE / "agg-cross.php"
        script.write_text(PHP % {"cls": json.dumps(str(SHAPE)), "sign": json.dumps(sign, ensure_ascii=False).replace("$", "\\$")},
                          encoding="utf-8")
        r = subprocess.run(["php", str(script)], input=json.dumps(cls.sent), capture_output=True, text=True, timeout=60)
        assert r.returncode == 0, r.stdout + r.stderr
        cls.got = json.loads(r.stdout)

    def pairs(self, *statuses):
        for x, y in zip(self.sent, self.got):
            if x["op"] != "vocab" and x["data"]["status"] in statuses:
                yield x, x["data"], y["reply"], y["sends"]

    def test_every_answer_comes_out_as_it_went_in(self):
        whole = 0
        for x, d, w, sends in self.pairs("ok", "small"):
            with self.subTest(asked=x["asked"], money=x["money"]):
                self.assertEqual([w[k] for k in ("status", "title", "read_as", "measure", "split", "grain", "spec")],
                                 plain([d[k] for k in ("status", "title", "read_as", "measure", "split", "grain", "spec")]))
                self.assertEqual([[c["kind"], c["label"]] for c in w["chips"]], plain([[c["k"], c["label"]] for c in d["chips"]]))
                self.assertEqual((w["meta"]["date"], w["min_customers"]), (d["meta"]["through"], d["meta"]["min_customers"]))
                self.assertIsNotNone(sends, "the website would not send this spec")
                if d["status"] == "small":
                    continue
                self.assertEqual([w[k] for k in ("caption", "notes", "periods", "groups", "rows")],
                                 plain([d[k] for k in ("caption", "notes", "periods", "groups", "rows")]))
                self.assertEqual((w["kind"], (w["total"] or {}).get("value")), (d["intent"], (d["total"] or {}).get("value")))
                whole += 1
        self.assertGreater(whole, 20)

    def test_every_refusal_is_the_one_sentence(self):
        said = {json.dumps(w, sort_keys=True) for x, d, w, sends in self.pairs("not_available")}
        self.assertEqual(said, {json.dumps({"status": "not_available", "message": agg.REFUSAL}, sort_keys=True)})
        self.assertEqual({d["message"] for x, d, w, sends in self.pairs("not_available")}, {agg.REFUSAL})

    def test_the_answers_tried_hold_every_fixed_word(self):
        """Without this, a note or a head that no question above brings up would not be compared at all."""
        seen = {"notes": set(), "heads": set(), "chips": set(), "status": set()}
        for x, d, w, sends in self.pairs("ok", "small", "not_available"):
            seen["status"].add(d["status"])
            seen["notes"].update(d.get("notes") or ())
            seen["heads"].update(line.split(": ")[0] for line in d.get("read_as") or ())
            seen["chips"].update(c["k"] for c in d.get("chips") or ())
        self.assertEqual(seen["status"], {"ok", "small", "not_available"})
        self.assertEqual(seen["notes"], {agg.NOTE_SMALL, agg.NOTE_OVERLAP, agg.NOTE_PRODUCTS, agg.NOTE_NO_TOTAL,
                                         agg.NOTE_UNITS, agg.NOTE_NO_UNITS})
        self.assertEqual(seen["heads"], {"Measure", "Dates", "Products", "Details", "Work", "Towns", "Region", "ZIP codes",
                                         "Left out", "Job size", "Split"})
        self.assertEqual(seen["chips"], {"measure", "when", "town", "region", "zip", "product", "work", "detail", "not",
                                         "payment", "size", "split", "grain"})

    def test_the_lists_come_out_as_they_went_in(self):
        for x, w in zip(self.sent, self.got):
            if x["op"] != "vocab":
                continue
            d = x["data"]
            with self.subTest(money=x["money"]):
                self.assertEqual([w[k] for k in ("measures", "grains", "splits", "filters", "years", "min_customers", "ask")],
                                 [d[k] for k in ("measures", "grains", "splits", "filters", "years", "min_customers", "reader")])
                self.assertEqual(w["meta"]["date"], d["through"])

    def test_the_caller_and_the_flag(self):
        door = DOOR / "class-zch-agg.php"
        if not door.exists():
            self.skipTest("the door itself is not here")
        text, part = door.read_text(encoding="utf-8"), parts.get("agg")
        self.assertEqual(re.findall(r"const CALLER\s*=\s*'([^']+)'", text), [part.caller])
        self.assertIn("'%s'" % part.flag, text)
        for op in part.ops:
            self.assertIn("'%s'" % op, text)


@unittest.skipUnless(_php_ok(), "the website's check of this level (or PHP) is not here")
class OtherMoneyTest(WebsiteCheckTest):
    """The same for a business that writes "€1.234,50": the check passes its captions too, and none has a dollar in it."""
    MONEY = {"currency_sign": "€", "number_format": "1.234,56"}
    CAPTION = r"^Largest: .+, €\d{1,3}(?:\.\d{3})*(?:,\d\d)?\.$"

    def test_the_captions_say_the_business_s_money(self):
        said = [w["caption"] for x, d, w, sends in self.pairs("ok") if d["measure"]["key"] in ("revenue", "avg_job") and w["caption"]]
        self.assertGreater(len(said), 4)
        for c in said:
            self.assertRegex(c, self.CAPTION)
        self.assertNotIn("$", json.dumps([w for x, d, w, sends in self.pairs("ok", "small")]))


@unittest.skipUnless(_php_ok(), "the website's check of this level (or PHP) is not here")
class LettersForASignTest(OtherMoneyTest):
    MONEY = {"currency_sign": "kr", "number_format": "1 234,56"}
    CAPTION = r"^Largest: .+, kr\d{1,3}(?: \d{3})*(?:,\d\d)?\.$"

if __name__ == "__main__":
    unittest.main()
