"""The hub's streets are the canvassing app's streets, and the website's PHP opens what the hub seals for it.

Doorhangers (PHP) and the hub (Python) key the same names here; a key that differs by one letter would hide a street's
customers without a word. Skipped when there is no PHP with the sodium extension."""
import json
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
from zorderz_hub import gates, streets

DB = Path(__file__).resolve().parents[2] / "zorderz-apps" / "apps" / "doorhangers" / "includes" / "class-zdh-db.php"
NAMES = [
    "Oak Hollow Drive", "OAK HOLLOW DR.", "oak  hollow dr", "N Main St", "North Main Street", "Main St N", "Main Street North",
    "Northwest Elm Avenue", "Elm Av", "Elm", "North", "N", "North St", "Street", "St", "Mount Example Ave", "Mt Example Avenue",
    "Mount Example", "N Mount Example Rd", "Saint John Pl", "St John Place", "S Saint John Pl", "Saint", "Avenue of the Birches",
    "Lake View", "Lake View Terrace", "Terr Lake", "Pine Terr", "Pine Pky", "Pine Parkway E", "Birch Crossing", "Birch Xing",
    "Sam's Ln", "Sam\u2019s Lane", "Robin-Oak Way", "Caf\u00e9 Row", "\u00c9lan Ct", "\u00cele Rd", "1st Ave", "12 Oak Ave",
    "Oak Ave #4", "Oak Ave, Unit 4", "  Oak\tAve\n", "Oak\u00a0Ave", "Oak\u2003Ave", "Highway 101", "Old Highway 12", "", "   ", "...", "#",
    "\u00e9", "E East St", "East East East", "West Lake Loop S", "Loop", "Vista Point Vis", "N.W. Oak Rd.", "N. Oak Rd. W.", "Oak \x0b Rd",
    "\u0130stasyon St", "\u017ftreet Rd", "Oak \u212a Rd", "\U0001f33f Oak Rd"]

PHP = r"""<?php
define( 'ABSPATH', '/' );
require %(cls)s;
$in  = json_decode( stream_get_contents( STDIN ), true );
$out = array(
	'keys' => array_map( array( 'ZDH_DB', 'street_key' ), $in['names'] ),
	'sfx'  => ZDH_DB::suffix_map(),
	'dirs' => ZDH_DB::dir_map(),
);
if ( ! empty( $in['pages'] ) ) {
	$pair = sodium_crypto_box_keypair_from_secretkey_and_publickey( base64_decode( $in['secret'] ), base64_decode( $in['public'] ) );
	$mine = sodium_crypto_box_keypair();
	foreach ( $in['pages'] as $page ) {
		$box            = sodium_base642bin( $page, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$out['items'][] = json_decode( (string) sodium_crypto_box_seal_open( $box, $pair ), true );
		$out['other'][] = sodium_crypto_box_seal_open( $box, $mine );
	}
}
echo json_encode( $out );
"""


def _php_ok():
    php = shutil.which("php")
    if not php or not DB.exists():
        return False
    r = subprocess.run([php, "-r", "echo function_exists('sodium_crypto_box_seal_open') ? 'y' : 'n';"], capture_output=True,
                       text=True, timeout=30)
    return r.stdout.strip() == "y"


@unittest.skipUnless(_php_ok(), "PHP with sodium is not available")
class WithPhp(unittest.TestCase):
    def php(self, **body):
        script = Path(tempfile.mkdtemp(dir=_env.BASE)) / "streets.php"
        script.write_text(PHP % {"cls": json.dumps(str(DB))})
        r = subprocess.run(["php", str(script)], input=json.dumps(body), capture_output=True, text=True, timeout=60)
        self.assertEqual(r.returncode, 0, r.stderr)
        return json.loads(r.stdout)

    def test_the_same_key_for_the_same_street(self):
        out = self.php(names=NAMES)
        for name, key in zip(NAMES, out["keys"]):
            self.assertEqual(streets.street_key(name), key, repr(name))
        self.assertEqual((out["sfx"], out["dirs"]), (streets._SUFFIX, streets._DIRS))
        self.assertGreater(len(set(out["keys"])), 25)

    def test_the_website_opens_a_sealed_page_and_no_one_else(self):
        try:
            from nacl.public import PrivateKey, SealedBox  # noqa: F401
        except ImportError:
            self.skipTest("this copy of the sealing library has no sealed boxes")
        import base64
        key = PrivateKey.generate()
        items = [{"street_key": "fox gate rd", "zip": "00012", "text": "Gate code 1234 \u2013 caf\u00e9 side"}] * (gates.PAGE_ITEMS + 1)
        pages = gates.seal_pages(items, bytes(key.public_key))
        b64 = lambda raw: base64.b64encode(raw).decode()      # noqa: E731
        out = self.php(names=[], pages=pages, secret=b64(bytes(key)), public=b64(bytes(key.public_key)))
        self.assertEqual([len(p["items"]) for p in out["items"]], [gates.PAGE_ITEMS, 1])
        self.assertEqual(out["items"][0]["items"][0], items[0])
        self.assertEqual(out["other"], [False, False])


class Home(unittest.TestCase):
    def test_a_job_at_the_customers_own_home(self):
        home = {"key": "oak ave", "zip": "00012", "num": 110}
        at = lambda parcel: (-100.0, 40.0, parcel)             # noqa: E731
        self.assertTrue(streets.at_home(at("P2"), None, at("P2"), None), "the same parcel")
        self.assertTrue(streets.at_home(None, {**home, "num": "110"}, None, home))
        for site in ({**home, "num": 112}, {**home, "zip": "00011"}, {**home, "key": "elm st"}, {**home, "num": None}, None):
            self.assertFalse(streets.at_home(at("P1"), site, at("P2"), home), site)


if __name__ == "__main__":
    unittest.main()
