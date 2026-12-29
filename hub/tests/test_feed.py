"""The website's hourly invoice feed beside the business's exports: compared, taken in, and left out again."""
import contextlib
import io
import os
import tempfile
import time
import unittest
from pathlib import Path

import _env  # noqa: F401
from zorderz_hub import __main__ as cli, feed
from zorderz_hub.adapters import billing_csv

HEAD = "Invoice Number,Date Issued,Status,Client Name,Email,Zip,Salesperson,Item Name,Quantity,Rate,Amount\n"


def invoice(n, iid, name="Alex Example", total="100.00", day="2025-06-02", changed="2025-06-02 10:00:00", gone=0, item="Garden lamp"):
    return {"n": n, "id": iid, "c": name, "i": day, "d": "", "p": "", "s": "paid", "v": gone, "u": changed, "e": "",
            "L": [{"n": item, "d": "", "r": total, "q": "1", "t": total}]}


class FeedTest(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        self.dir = Path(d.name) / "import"
        self.dir.mkdir()
        self.cfg = {"adapter": "zorderz_hub.adapters.billing_csv", "import_dir": str(self.dir),
                    "store": str(Path(d.name) / "store" / "charts.sqlite")}

    def export(self, rows, name="a.csv"):
        (self.dir / name).write_text(HEAD + "".join(
            f"{n},2025-06-02,paid,{who},{email},00011,JB,Garden lamp,1,{total},{total}\n" for n, who, email, total in rows), encoding="utf-8")

    def send(self, *invoices):
        got = feed.stage(self.cfg["store"], "ab" * 8, 1, 1, list(invoices))
        return feed.merge(self.cfg["store"], got, "2025-06-03")

    def go(self, mode, *more):
        said = io.StringIO()
        with contextlib.redirect_stdout(said):
            args = type("A", (), {"mode": mode, "force": "--force" in more, "archived": None})
            code = cli.cmd_feed_mode(self.cfg, args)
        return code, said.getvalue()

    def rows(self):
        got = billing_csv.read_rows(str(self.dir))
        return {r["invoice_no"]: (r["_cents"], r["email"], r["salesperson"]) for r in got.to_dict("records")}

    def test_a_feed_like_the_exports_is_ready(self):
        known = [(str(1001 + i), f"Customer {i}", f"c{i}@example.com", "100.00") for i in range(12)]
        self.export(known)
        self.send(*[invoice(n, i + 1, who) for i, (n, who, _e, _t) in enumerate(known)], invoice("2001", 99, "Customer 3", "50.00"))
        rep = feed.parity(self.cfg, self.cfg["store"])
        self.assertEqual((rep["ready"], rep["in_both"], rep["settled_same"], rep["feed_only"], rep["export_files"]), (True, 12, 12, 1, 1), rep)
        self.assertIn("READY", feed.format_parity(rep))
        self.assertEqual(self.go("live")[0], 0)
        rows = self.rows()
        self.assertEqual(rows["2001"], (5000, "c3@example.com", ""), "the one customer of that name, not a second one")
        self.assertEqual(rows["1001"], (10000, "c0@example.com", "JB"))
        self.assertEqual(self.go("shadow")[0], 0)
        self.assertNotIn("2001", self.rows())

    def test_a_difference_is_said_and_stops_it(self):
        self.export([("1001", "Alex Example", "alex@example.com", "90.00")])
        self.send(invoice("1001", 1))
        code, said = self.go("live")
        self.assertEqual((code, feed.get_mode(self.cfg["store"])), (1, "shadow"))
        self.assertIn("1 unchanged invoice(s) read differently", said)

    def test_the_feed_beats_an_older_export_and_a_deleted_invoice_goes(self):
        self.export([("0001001", "Alex Example", "alex@example.com", "90.00"), ("1002", "Sam Example", "sam@example.com", "100.00"),
                     ("1003", "Sam Example", "sam@example.com", "100.00")])
        old = time.mktime((2025, 6, 2, 9, 0, 0, 0, 0, -1))
        os.utime(self.dir / "a.csv", (old, old))
        before = billing_csv.source_fingerprint(str(self.dir))
        self.send(invoice("1001", 1, total="120.00"), invoice("1002", 2, "Sam Example", gone=1))
        self.assertEqual(self.go("live", "--force")[0], 0)
        self.assertEqual({n: c for n, (c, _e, _s) in self.rows().items()}, {"0001001": 12000, "1003": 10000})
        self.assertNotEqual(billing_csv.source_fingerprint(str(self.dir)), before, "the watcher sees it")
        self.export([("1002", "Sam Example", "sam@example.com", "100.00")], "b.csv")
        os.utime(self.dir / "b.csv", (time.time() + 60, time.time() + 60))
        self.assertIn("1002", self.rows(), "an export written after the deletion holds it again")

    def test_an_adapter_that_cannot_take_it_says_so(self):
        self.cfg["adapter"] = "json"
        with self.assertRaisesRegex(feed.FeedError, "invoice_records"):
            feed.parity(self.cfg, self.cfg["store"])


if __name__ == "__main__":
    unittest.main()
