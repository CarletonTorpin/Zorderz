"""Sizes as people write them (photo_size.py), read as the website's Media app reads them (ZML_Photo_Size): one table holds both
(tests/fixtures/photo-sizes.json), and where PHP is there the two are asked the same questions."""
import json
import shutil
import subprocess
import unittest
from pathlib import Path

import _env
from zorderz_hub import photo_size as S

ROOT = Path(__file__).resolve().parents[2]
TABLE = ROOT / "tests" / "fixtures" / "photo-sizes.json"
SITE = ROOT / "zorderz-apps" / "apps" / "media" / "inc" / "class-zml-photo-size.php"
PHP = r"""<?php
$W = %s;
require $W . '/tests/bootstrap-unit.php';
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); } }
require_once $W . '/zorderz/inc/class-zdz-business-profile.php';
require_once $W . '/zorderz/inc/class-zdz-identity-pack.php';
require_once $W . '/zorderz-apps/apps/media/inc/class-zml-see.php';
$out = array();
foreach ( json_decode( stream_get_contents( STDIN ), true ) as $r ) {
	$out[] = ZML_Photo_Size::read( $r[1], array( 'size_unit' => $r[0], 'round_words' => array( 'rund' ) ) );
}
echo json_encode( $out );
"""


class TableTest(unittest.TestCase):
    def test_every_way_the_website_reads_one(self):
        rows = json.loads(TABLE.read_text(encoding="utf-8"))["sizes"]
        self.assertGreater(len(rows), 70)
        for r in rows:
            self.assertEqual(S.Reader(r["unit"], comma=r.get("comma", False)).read(r["typed"]), r["kept"], r)

    @unittest.skipUnless(shutil.which("php") and SITE.exists(), "PHP or the website's half is not here")
    def test_as_the_website_reads_them_today(self):
        """What the website takes the hub takes too, as the same size, also ways that nobody wrote into the table."""
        sides = ["10", "9.5", "9,5", "12 1/2", "12-1/2", "7\u00be", "1200", "15240", "0", "9 3/16", "007"]
        units = ["", '"', " in", " inches", "cm", " cm", " mm", "mm.", " x", " ft"]
        ask = [(u, "%s%s %s %s%s" % (a, m, by, b, n)) for u in ("in", "cm", "mm") for i, a in enumerate(sides) for j, m in enumerate(units)
               for by, b, n in ((("x", "by", "\u00d7")[(i + j) % 3], sides[(i + 3) % len(sides)], units[(i * j) % len(units)]),)]
        ask += [(u, w) for u in ("in", "cm", "mm") for a in sides for w in (a + " round", "\u00d8 " + a, a + "cm rund", "rund " + a, a + '" dia.', a + " mm across")]
        script = _env.BASE / "sizes.php"
        script.write_text(PHP % json.dumps(str(ROOT)))
        r = subprocess.run(["php", str(script)], input=json.dumps(ask), capture_output=True, text=True, timeout=60)
        self.assertEqual(r.returncode, 0, r.stderr)
        got = json.loads(r.stdout)
        self.assertEqual(len(got), len(ask))
        self.assertGreater(sum(bool(x) for x in got), 200)
        for (unit, typed), site in zip(ask, got):
            if site is not None:
                self.assertEqual(S.Reader(unit, rounds=["rund"]).read(typed), site, (unit, typed))


class ReaderTest(unittest.TestCase):
    def test_what_is_no_text(self):
        for v in (None, 12, 12.5, True, ["60x90"], {"a": 1}, "60 x 90" + " " * 60, "60 x 90\x00", "60 x 90 & more"):
            self.assertIsNone(S.Reader("cm").read(v), v)

    def test_the_businesss_own_words_and_limits(self):
        r = S.Reader("cm", rounds=["rund"], limits=(10.0, 100.0))
        self.assertEqual([r.read(x) for x in ("60 rund", "Rund 60 cm", "60 x 100", "60 x 101", "9 x 60")], ["60cm round", "60cm round", "60x100cm", None, None])

    def test_does_it_say_its_unit(self):
        r = S.Reader("in")
        self.assertEqual([r.said(x) for x in ("60 x 90", "60 x 90 cm", '60" x 90', "60 round", "\u00d8 60 cm", "large")], [False, True, True, False, True, False])

    def test_one_length(self):
        r = S.Reader("cm")
        self.assertEqual([r.length(x) for x in (15, 7.5, "15", "15 cm", "150 mm", '10"', "7,5")], [15.0, 7.5, 15.0, 15.0, 15.0, 25.4, 7.5])
        for bad in (0, -1, True, None, "", "wide", "15 x 15", "15 w", [15]):
            self.assertIsNone(r.length(bad), bad)

    def test_its_sides(self):
        self.assertEqual((S.sides("60x90cm"), S.sides("0.5x12.25in"), S.sides("60cm round"), S.sides("")), ((60.0, 90.0), (0.5, 12.25), None, None))
        self.assertTrue(S.is_round("60cm round") and not S.is_round("60x90cm"))


if __name__ == "__main__":
    unittest.main()
