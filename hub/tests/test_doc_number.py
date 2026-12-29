"""An invoice's number as each business writes it: the website's rule (tests/unit/DocNumberTest.php) and the hub's agree."""
import unittest

import _env  # noqa: F401
from zorderz_hub import compute, docnumber, feed, store

YES = ["1042", "0001042", "INV-7", "2026/0014", "2026.0014", "A_12", "RE 2026 0014", "Nº 12", "№ 7/ž", "請求-3", "2026:14", "K#3",
       "A", "0", "-12"]
NO = ["", " ", "-", "/", " 12", "12 ", "#", "12\n", "12<b>", '12"', "12'", "12&3", "12,13", "12\\3", "12;13", "(12)", "12%",
      "see the paper file", "asked for 12 on Monday", "RE  7", "000 123"]


class DocNumberTest(unittest.TestCase):
    def test_what_is_a_number(self):
        for n in YES + ["ž" * 40]:
            self.assertTrue(docnumber.ok(n), n)
        for n in NO + ["1" * 41, None, 12, ["12"]]:
            self.assertFalse(docnumber.ok(n), repr(n))

    def test_the_feed_the_counts_and_the_cards_take_them(self):
        for n in YES:
            row = {"n": n, "id": 7, "c": "Alex Example", "i": "2026-06-02", "d": "", "p": "", "s": "paid", "v": 0,
                   "u": "2026-06-02 10:00:00", "e": "", "L": [{"n": "Garden lamp", "d": "", "r": "10", "q": "1", "t": "10"}]}
            want = n.lstrip("0") or "0"
            self.assertEqual(feed.clean_invoice(row)["n"], want)
            self.assertEqual(store.clean_counts({n: 3}), {want: 3})
            self.assertEqual(store.clean_sources({n: "Referral"}), {want: "Referral"})
            self.assertEqual(compute.norm_no(n), want)
            self.assertTrue(docnumber.line_ok(f"{n}-12"), n)
        with self.assertRaises(feed.FeedError):
            feed.clean_invoice(dict(row, n="12<b>"))


if __name__ == "__main__":
    unittest.main()
