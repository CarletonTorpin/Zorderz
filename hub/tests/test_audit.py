"""The hub's audit log: one line for every request, never the words of a question."""
import json
import stat
import unittest

import _env
from _ledger import TODAY, ledger, make_hub, people
from zorderz_hub.audit import Audit

ORDINARY = {"caller": "ui", "ops": ["health", "ask"], "scope": None, "money": True, "by_person": True, "line_items": "all",
            "kiosk": False, "accounts": True, "invoices": "all", "me": "AM", "compare": True}
HALF = "\ud83d"                      # half of a surrogate pair: UTF-8 has no bytes for it


class AuditTest(unittest.TestCase):
    def log(self, name):
        path = _env.BASE / "audit-test" / (name + ".jsonl")
        path.unlink(missing_ok=True)
        return Audit(path)

    def lines(self, audit):
        return [json.loads(x) for x in audit.path.read_text(encoding="utf-8").splitlines()]

    def test_a_question_is_counted_and_never_written(self):
        audit = self.log("words")
        audit.write(op="ask", user="wp_1", question="jobs for Alex in 2024", ms=3)
        audit.write(op="ask", user="wp_1", question="jobs for Alex in 2024", ms=4)
        audit.write(op="ask", user="wp_1", question="", ms=5)
        self.assertNotIn("Alex", audit.path.read_text(encoding="utf-8"))
        first, again, none = self.lines(audit)
        self.assertEqual((first["q_len"], len(first["q_hash"]), none["q_len"]), (21, 12, 0))
        self.assertEqual(first["q_hash"], again["q_hash"])
        self.assertNotIn("question", first)

    def test_text_that_is_not_valid_never_costs_a_line(self):
        audit = self.log("half")
        audit.write(op="ask", user="wp_1", question="jobs " + HALF, ms=1)
        audit.write(op="echo_" + HALF, user="wp_" + HALF, ms=2)
        self.assertEqual([(x["ms"], x.get("q_len")) for x in self.lines(audit)], [(1, 6), (2, None)])

    def test_the_file_is_the_hub_users_own(self):
        audit = self.log("mode")
        audit.write(op="health", user="")
        self.assertEqual(stat.S_IMODE(audit.path.stat().st_mode), 0o600)

    def test_a_question_that_is_not_valid_text_is_answered(self):
        hub = make_hub(ledger(people(6, day="2024-05-05")))
        r = hub.dispatch({"op": "ask", "user": "wp_1", "today": TODAY, "access": ORDINARY, "question": "jobs in 2024 " + HALF})
        self.assertTrue(r["ok"], r)
        self.assertEqual([(x["op"], x["ok"], x["q_len"]) for x in self.lines(hub.audit)], [("ask", True, 14)])


if __name__ == "__main__":
    unittest.main()
