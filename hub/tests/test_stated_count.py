"""The hub counts what the website counts: the words of an invoice line are read alike on both sides.

The word lists and the rows of tests/unit/support/sold-rule.json hold both; and where PHP is at hand, some thousand made-up
lines and invoices go through the website's own classes (the item engine, the ledger words, ZCC_Classifier and
ZCC_Stated_Count) and through the hub's import, and every count has to be the same.
"""
import json
import random
import shutil
import subprocess
import unittest

import _env
from zorderz_hub import feed
from zorderz_hub.adapters import billing_csv as B, stated_count as S

ROOT = _env.HUB.parent
TABLE = ROOT / "tests" / "unit" / "support" / "sold-rule.json"
READER = ROOT / "zorderz-apps" / "apps" / "commission" / "includes" / "class-zcc-stated-count.php"

PHP = r"""<?php
error_reporting( E_ALL );
require '%(root)s/tests/bootstrap-unit.php';
if ( ! function_exists( 'get_current_user_id' ) ) { function get_current_user_id() { return 0; } }
if ( ! function_exists( 'get_user_meta' ) ) { function get_user_meta( $u, $k, $s = false ) { return ''; } }
if ( ! function_exists( 'sanitize_title' ) ) { function sanitize_title( $s ) { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); } }
foreach ( array( 'hierarchy', 'capabilities', 'item-engine', 'business-profile', 'identity-pack', 'compensation' ) as $f ) { require_once '%(root)s/zorderz/inc/class-zdz-' . $f . '.php'; }
function zcc_item_classify( string $t ): string { return (string) ZDZ_Item_Engine::classify( $t ); }
function zcc_item_match( string $t ) { return ZDZ_Item_Engine::match( $t ); }
function zcc_item_get( string $id ) { return '' === $id ? null : ZDZ_Item_Engine::get( $id ); }
function zcc_item_engine_version(): int { return 1; }
foreach ( array( 'classifier', 'reading' ) as $f ) { require '%(root)s/zorderz-apps/apps/commission/includes/class-zcc-' . $f . '.php'; }
$in    = json_decode( stream_get_contents( STDIN ), true );
$items = array();
foreach ( $in['catalog'] as $c ) {
	$items[ $c['id'] ] = array( 'id' => $c['id'], 'type' => empty( $c['service'] ) ? 'product' : 'service', 'subtype' => '', 'display_name' => $c['name'], 'negative_aliases' => array(), 'match_priority' => 0, 'active' => true,
		'aliases' => array_map( static function ( $w ) { return array( 'value' => $w, 'match_mode' => 'word_boundary' ); }, $c['words'] ),
		'attributes' => ( empty( $c['priced_elsewhere'] ) ? array() : array( 'cost_on_zero_lines' => true ) ) + ( empty( $c['on_job'] ) ? array() : array( 'on_job' => $c['on_job'] ) ), 'unit_noun_singular' => '', 'unit_noun_plural' => $c['unit'] ?? '' );
}
$cache = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
$cache->setAccessible( true );
$cache->setValue( null, $items );
$out = array( 'lines' => array(), 'invoices' => array() );
$GLOBALS['zdz_test_options']['zcc_work_again'] = $in['work_again'];
foreach ( $in['lines'] as $l ) {
	$find           = static function ( string $p ) { return ZDZ_Item_Engine::match( $p ); };
	$r              = '' === $l[0] ? ZCC_Stated_Count::read( $l[1], $items[ $l[2] ], $find ) : ZCC_Stated_Count::read_line( $l[0], $l[1], $items[ $l[2] ], $find );
	$r['parts']     = (object) $r['parts'];
	$out['lines'][] = $r;
}
foreach ( $in['invoices'] as $lines ) {
	$u = ZCC_Classifier::invoice_units( array_map( static function ( $l ) {
		return array( 'description' => trim( $l['name'] . ' ' . $l['text'] ), 'desc_head' => $l['name'], 'desc_sub' => $l['text'], 'item_name' => $l['name'], 'qty' => $l['qty'], 'amount' => (float) $l['amount'] );
	}, $lines ) );
	$out['invoices'][] = array( 'units' => (object) array_map( array( 'ZCC_Classifier', 'units_number' ), $u['units'] ), 'look' => count( $u['unclear'] ) );
}
echo json_encode( $out );
"""


def table():
    return json.loads(TABLE.read_text(encoding="utf-8"))


def classifier(catalog, work_again=()):
    names = {c["id"]: c["name"] for c in catalog}
    on_job = {c["id"]: [{**r, "is": names.get(r["is"], r["is"])} for r in c.get("on_job", ())] for c in catalog}
    return B.Classifier({"products": [{**c, "units": True, "on_job": on_job[c["id"]]} for c in catalog], "not_work_words": NOT_WORK,
                         "counting": {"work_again": list(work_again)}})


NOT_WORK = ["discount", "refund", "tip for the crew"]


SOLD_AGAIN = ["Rekey", "rehinge", "re-tile"]                      # work done again that the business of the made-up lines sells


def php(catalog, lines=(), invoices=(), work_again=()):
    script = _env.BASE / "stated-count.php"
    script.write_text(PHP % {"root": ROOT}, encoding="utf-8")
    r = subprocess.run(["php", "-d", "display_errors=stderr", str(script)], input=json.dumps({"catalog": catalog, "lines": lines, "invoices": invoices, "work_again": list(work_again)}),
                       capture_output=True, text=True, timeout=300)
    if r.returncode:
        raise AssertionError(r.stdout[-2000:] + r.stderr[-2000:])
    return json.loads(r.stdout)


def _php_ok():
    exe = shutil.which("php")
    if not exe or not READER.exists():
        return False
    r = subprocess.run([exe, "-r", "echo function_exists('mb_substr') ? 'y' : 'n';"], capture_output=True, text=True, timeout=30)
    return r.stdout.strip() == "y"


class Lines:
    """Made-up lines: a name, a text, a quantity and an amount, in the shapes people write them, and in none."""
    SORTS = ("white", "black", "oak", "custom", "separate", "painted", "new", "Victorian", "large", "used", "")
    AFTER = ("", "", "", " (300)", " (150)", " $ (9)", " (7) €", " (4) $30 each", ", oak", " for 4 tables", " for the hall", ", 5/8 rods", " 12 x 24", " per room", " not included", ", 2-inch legs", " installed May 5", " @ $300 each",
             " - white", " (AL)", ", delivery included", ": two tall, one short", " in each hall", ", 2 coats of lacquer", " each side", "; room 4", " total", ", optional", " for 3 to 4 people",
             ", 50% deposit", ", payment 1 of 2", " (50% now, 50% later)", ", 3 returned", " shown, 1 delivered", ", balance due", " - repair only", " rewired", " re-anchored", ", installed", ", delivery included",
             ", supplied and installed", ", new", ", New York", ", less 2", ", sent back", ": 7", ": 7 pcs", ", cleaned", ", labor", ", 2 delivered", ", 4 more to be installed", ", refurbished", ", clean lines", ", half round", ", second half",
             ", half now", ", repair only", ", 1/2 now", ", 1/3 down", ", 1/2", ", partial", ", final", ", final bill", ", 30% on order", ", rest due", ", pre-payment", ", upfront", ", to start",
             ", closing", ", on completion", ", stage 1", ", phase two", ", draw #2", ", balance", ", balance weights included", " with counter balance", ", no balance", ", progress photos",
             ", progress", ", as ordered", ", ordered May 5", " for later pickup", ", 3 later", ", warranty repair", ", repair kit included", ", removed", " (AL/JO)", ", supplied by the owner", " incl. installation", ", installed in 2 trips", " repaired", ", service included", ", rekeyed", " rehinged", ", retiled", " re-tiling")
    JOIN = (", ", " and ", ", and ", " & ", " + ", "; ", "\n", " / ", " - ", ". ", " plus ", " including ", ": ", " (", " ")
    LEAD = ("", "", "", "", "Total of ", "Set of ", "2 sets of ", "(1) set of ", "Supply and install ", "Install ", "Repair of ", "Living room ", "For the hall: ", "Two story house, ", "Series S ", "At least ", "Qty ",
            "50% deposit, ", "Final payment for ", "Balance: ", "Delivery of ", "Supply and fit ", "Supply and deliver ", "Mounting, ", "Hang ", "Replace ", "Rewiring of ", "Lot of ", "Furnish ", "Install new ", "Labor, ", "Return of ",
            "Installation: ", "Hall: install ", "Refurbished ", "Refurbish ", "New York: install ", "New lighting: install ", "Remove the old and supply ", "Customer supplied, install ",
            "Supply and delivery of ", "Sale of ", "Supply and install ", "Half payment, ",
            "Balance for ", "Progress billing, ", "Final invoice: ", "Partial, ", "Repaired ", "Installed ", "Ordered: ", "Rekey ", "Rehinging of ", "Re-tile ", "Retile ", "Hall: rekeying ")
    NUMBER = ("{n}", "{n}", "{n}", "{n} x", "{n}x", "({n})", "{w}", "{w} ({n})", "{n} X", "a", "no", "{n}-", "{n}.5", "1{n}", "20{n}", "#{n}", "\u00bd", "{n}\u00bd", "{n} \u00d7")
    NOISE = ("3 stools", "2 rooms", "a sprocket", "4 wheel carts", "\u20ac 40", "2 of 3", "28'", '6"', "5 light chandelier", "(12x24)", "(50%)", "555-0101", "2026-01-05", "3rd floor", "option 2",
             "\u201c3\u201d", "caf\u00e9 5 lamps", "lamps", "5 lamps", "6 panels", "3 pcs", "none", "x 6", "(6)", "three", "\u0663 lamps", "(\u0663)", "(\uff12)",
             "floor lamp x 3", "desk lamps: 2", "7 pcs table lamp", "2 pieces of shelves", "4 new", "repaired", "a deposit")
    WORDS = {2: "two", 3: "Three", 4: "four", 5: "five", 6: "SIX", 7: "seven", 8: "eight", 9: "nine", 1: "one"}

    def __init__(self, seed, catalog):
        self.rng, self.names = random.Random(seed), [w for c in catalog for w in c["words"] + [c["name"]]]

    def number(self):
        n = self.rng.choice((1, 2, 2, 3, 3, 4, 5, 6, 7, 8, 9))
        return self.rng.choice(self.NUMBER).format(n=n, w=self.WORDS[n])

    def thing(self):
        r = self.rng
        if r.random() < .12:
            return r.choice(self.NOISE)
        sort, name = r.choice(self.SORTS) if r.random() < .4 else "", r.choice(self.names)
        name = name.upper() if r.random() < .05 else name
        if r.random() < .12:
            return f"{name} {r.choice(('x ', 'x', '(', ''))}{r.randint(1, 9)}{r.choice(('', ')'))}"
        return " ".join(x for x in (self.number() if r.random() < .8 else "", sort, name) if x)

    def words(self):
        r = self.rng
        out = r.choice(self.LEAD) + self.thing()
        for _ in range(r.choice((0, 0, 0, 1, 1, 2, 3))):
            out += r.choice(self.JOIN) + self.thing()
        return out + r.choice(self.AFTER)

    def work(self):
        """A line called after the work, billed by quantity."""
        r = self.rng
        name = r.choice(self.names)
        return r.choice(("{} installation", "Installation of {}", "Labor to install {}", "Install {}", "{}, installed", "{} repair", "Delivery of {}", "Supply and install {}", "Refurbished {}", "{}, delivered (AL)",
                         "{}, parts and labor", "Rewiring of {}", "{} rewiring", "{} rekeying", "Rekey {}", "Rehinged {}", "{}, retiled")).format(name)

    def line(self):
        """[name, text]: the name names an item, as it does on a bill."""
        r = self.rng
        name = r.choice((r.choice(self.names), r.choice(self.names), self.words(), self.words(), "As agreed", self.work()))
        text = r.choice(("", "", "white", "see below", "Installation included", "installed", self.words(), name, name + ", oak", "returned", "replaced, no charge"))
        return " ".join(name.split()), text.strip()

    def invoice(self):
        r, out = self.rng, []
        for _ in range(r.randint(1, 5)):
            name, text = self.line()
            qty = r.choice((1, 1, 1, 1, 1, 1, 2, 3, 5, 0, -1, 2.5, 0.5))
            one = r.choice((300, 300, 300, 150, 33.33, 7, 0, 0, -300, 1200))
            out.append({"name": name, "text": text, "qty": qty, "amount": round(one * (qty or 1), 2)})
        return out


@unittest.skipUnless(TABLE.is_file(), "the website's tests are not beside the hub")
class TableTest(unittest.TestCase):
    def test_both_sides_read_by_the_same_words(self):
        words = table()["words"]
        extra = words.pop("EXTRA")
        for k, v in words.items():
            mine = getattr(S, k)
            self.assertEqual(list(mine) if isinstance(mine, tuple) else mine, v, k)
        self.assertEqual(B.EXTRA.pattern, extra)

    def test_a_bracket_counts_in_plain_digits_only(self):
        self.assertEqual([4, 0, 0, 0], [B.text_count(t) for t in ("Lamp (4)", "Lamp (\uff12)", "Lamp (\u0663)", "Lamp (12x24)")])

    def test_every_row(self):
        t = table()
        self.assertGreater(len(t["said"]), 35)
        self.assertGreater(len(t["jobs"]), 10)
        for catalog, cases in ((t["catalog"], t["said"]), (t["job_catalog"], t["jobs"])):
            self.rows(catalog, cases)

    def rows(self, catalog, cases):
        ids = {c["name"]: c["id"] for c in catalog}
        for case in cases:
            cls = classifier(catalog, case.get("work_again", ()))
            lines = [{"key": cls.line(f"{x['name']} {x['text']}")[0], "qty": x["qty"], "cents": round(x["amount"] * 100), "name": x["name"],
                      "text": x["text"]} for x in case["lines"]]
            units, look = B.count_units(lines, cls)
            got = {}
            for d in units:
                for k, n in d.items():
                    if k in ids:
                        got[ids[k]] = got.get(ids[k], 0) + n
            self.assertEqual({k: n for k, n in got.items() if n}, case["units"], case["name"])
            self.assertEqual(len(look), case.get("look", 0), case["name"])


class WorkAgainTest(unittest.TestCase):
    """A pack that says nothing of work done again is an older one: it goes on counting what it counted. An empty list is an answer."""
    CATALOG = {"products": [{"name": "Door lock", "words": ["door lock", "door locks"], "units": True}]}

    def count(self, counting, text):
        c = B.Classifier({**self.CATALOG, **counting})
        units, look = B.count_units([{"key": c.line(text)[0], "qty": 1, "cents": 9000, "name": text, "text": ""}], c)
        return sum(n for d in units for n in d.values()), len(look)

    def test_an_older_pack_and_a_new_one(self):
        for verb in S.WORK_AGAIN_BEFORE:
            text = f"{verb.capitalize()} 3 door locks"            # such a verb before the number: one, as billed
            self.assertEqual(self.count({}, text), (1, 0), text)
            self.assertEqual(self.count({"counting": {"months": []}}, text), (1, 0), text)
            self.assertEqual(self.count({"counting": {"work_again": []}}, text), (0, 1), text)
            self.assertEqual(self.count({"counting": {"work_again": [verb]}}, text), (1, 0), text)
        self.assertEqual(self.count({}, "Rebuild 3 door locks"), (0, 1))
        self.assertEqual(self.count({"counting": {"work_again": [3, None, "", "install", ".*"]}}, "Install 3 door locks"), (0, 1))


@unittest.skipUnless(_php_ok(), "the website's reader (or PHP) is not here")
class BothSidesTest(unittest.TestCase):
    LINES, INVOICES, SEED = 4000, 1000, 7

    @classmethod
    def setUpClass(cls):
        cls.catalog = table()["catalog"]
        make = Lines(cls.SEED, cls.catalog)
        rng = random.Random(cls.SEED + 1)
        cls.lines = [([" ".join(make.words().split()), make.words()] if rng.random() < .4 else ["", make.words()])
                     + [rng.choice(cls.catalog)["id"]] for _ in range(cls.LINES)]
        cls.hub = classifier(cls.catalog, SOLD_AGAIN)

        def one_product(x):
            name, both = (cls.hub.product(t)[0] for t in (x["name"], f"{x['name']} {x['text']}"))
            return name in (both, cls.hub.other)
        cls.invoices = []
        while len(cls.invoices) < cls.INVOICES:
            made = make.invoice()
            cls.invoices += [made] if all(map(one_product, made)) else []
        cls.web = php(cls.catalog, cls.lines, cls.invoices, SOLD_AGAIN)

    def test_a_line_says_the_same_on_both_sides(self):
        ids, by_id = {c["name"]: c["id"] for c in self.catalog}, {c["id"]: c["name"] for c in self.catalog}
        said = 0
        for (name, text, item), want in zip(self.lines, self.web["lines"]):
            it = self.hub.items[by_id[item]]
            got = self.hub.reader.read_line(name, text, it, self.hub.find) if name else self.hub.reader.read(text, it, self.hub.find)
            got = {**got, "parts": {ids[k]: n for k, n in got["parts"].items()}, "items": [ids[k] for k in got["items"]]}
            self.assertEqual(got, want, (name, text, item))
            said += bool(got["n"] or got["parts"] or got["unclear"])
        self.assertGreater(said, self.LINES // 3, "the lines say something")

    def test_an_invoice_counts_the_same_through_the_import(self):
        folder = _env.BASE / "both-sides"
        folder.mkdir(exist_ok=True)
        # an invoice here has no line whose name says one product and whose text another: which of the two the line is, the
        # website asks of both together, the hub of the name (its charts keep a line's money there)
        inv = {str(i + 1): {"n": str(i + 1), "id": i + 1, "c": "Alex Example", "i": "2026-01-10", "d": "", "p": "", "s": "sent", "v": 0,
                            "u": "2026-01-10 10:00:00", "e": "",
                            "L": [{"n": x["name"], "d": x["text"], "r": "0", "q": str(x["qty"]), "t": f"{x['amount']:.2f}"} for x in lines]}
               for i, lines in enumerate(self.invoices)}
        (folder / feed.LIVE_CSV).write_text(feed.csv_text(inv), encoding="utf-8")
        pack = _env.BASE / "both-sides-pack"
        pack.mkdir(exist_ok=True)
        (pack / "catalog.yml").write_text(json.dumps({"charts": {"products": [{**c, "units": True} for c in self.catalog],
                                                                 "not_work_words": NOT_WORK,
                                                                 "counting": {"work_again": SOLD_AGAIN}}}), encoding="utf-8")
        tables, _ = B.build(folder, key=b"k" * 32, pack_dir=pack)
        lines, lots = tables["lines_clean"], tables["lot_components_clean"]
        ids, of_line = {c["name"]: c["id"] for c in self.catalog}, dict(zip(lines["line_id"], lines["invoice_no"]))
        got, look = {}, lines.groupby("invoice_no")["look"].sum().to_dict()
        for no, family, n in [*zip(lines["invoice_no"], lines["family"], lines["units"]),
                              *((of_line[k], f, n) for k, f, n in zip(lots["line_id"], lots["family"], lots["est_units"]))]:
            if n == n and n is not None and family in ids:
                d = got.setdefault(no, {})
                d[ids[family]] = d.get(ids[family], 0) + n
        counted = 0
        for i, (lines_, want) in enumerate(zip(self.invoices, self.web["invoices"])):
            mine = {k: round(n + 1e-9, 2) for k, n in got.get(str(i + 1), {}).items() if round(n, 6)}
            self.assertEqual((mine, look.get(str(i + 1), 0)), (want["units"], want["look"]), json.dumps(lines_))
            counted += bool(mine)
        self.assertGreater(counted, self.INVOICES // 2, "most of them sold something")


if __name__ == "__main__":
    unittest.main()
