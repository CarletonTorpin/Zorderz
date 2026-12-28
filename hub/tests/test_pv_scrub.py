"""The second reader of Privacy View (pv_scrub.py): only places in the texts that were sent ever come back."""
import json
import threading
import unittest

import _env  # noqa: F401
from _fakes import STORE_OPS, FakeLM, block, make_hub

from zorderz_hub import access as acc
from zorderz_hub import pv_scrub as S
from zorderz_hub.pack import Pack
from zorderz_hub.reading import Refused

PV = block("app:zdz-privacy-view", "pv_only", "pv_scrub")
# a name in lower case, a street without a street word, a short phone number: what rules that read capitals miss
PROBE = "1 tall shelf for samplename at 111 placeholder, call 555-0199"
CLEAN = "6 panels 12 x 24, black, cut before Friday"


def found(*pairs):
    """A model answer: found(i, [(text, kind), ...], i, [...])."""
    return {"items": [{"i": pairs[k], "found": [{"text": t, "kind": n} for t, n in pairs[k + 1]]}
                      for k in range(0, len(pairs), 2)]}


def piece(text, place):
    return text[place[0]:place[1]]


class PlacesTest(unittest.TestCase):
    def test_what_the_rules_missed_is_found(self):
        out = S.places(found(0, [("samplename", "name"), ("111 placeholder", "street"), ("555-0199", "phone")]), [PROBE])
        self.assertEqual([(piece(PROBE, p), p[2]) for p in out[0]],
                         [("samplename", "name"), ("111 placeholder", "street"), ("555-0199", "phone")])

    def test_only_what_stands_in_the_text(self):
        out = S.places(json.dumps(found(0, [("Somebody Else", "name"), ("SampleName", "name")])), [PROBE])
        self.assertEqual([piece(PROBE, p) for p in out[0]], ["samplename"])      # any case; never a word of its own
        self.assertNotIn("samplename", json.dumps(out))                          # places, not words
        t = "samplename said to call samplename back"
        self.assertEqual([p[:2] for p in S.places(found(0, [("samplename", "name")]), [t])[0]], [[0, 10], [24, 34]])
        t = "caf\u00e9 \U0001f600 samplename"                                    # counted in characters
        self.assertEqual(S.places(found(0, [("samplename", "name")]), [t])[0][0][:2], [7, 17])

    def test_bad_items_make_no_place(self):
        reply = {"items": [{"i": 0, "found": [{"text": "a", "kind": "name"}, {"text": "  ", "kind": "name"}, {"text": 5}, "x",
                                              {"text": "---", "kind": "name"}]},
                           {"i": 7, "found": [{"text": "samplename"}]}, {"i": True, "found": [{"text": "samplename"}]},
                           {"i": 0, "found": "samplename"}, "nonsense"]}
        self.assertEqual(S.places(reply, [PROBE]), [[]])

    def test_overlaps_join_and_an_unknown_kind_is_a_name(self):
        out = S.places(found(0, [("111 placeholder", "street"), ("placeholder, call", "weird")]), [PROBE])
        self.assertEqual([(piece(PROBE, p), p[2]) for p in out[0]], [("111 placeholder, call", "street")])
        self.assertEqual(S.places(found(0, [("shelf", "odd")]), [PROBE])[0][0][2], "name")

    def test_a_text_that_is_mostly_details_is_hidden_whole(self):
        t = "samplename 555-0199"
        self.assertEqual(S.places(found(0, [("samplename", "name"), ("555-0199", "phone")]), [t]), [[[0, len(t), "all"]]])

    def test_no_answer_is_never_a_clean_text(self):
        for reply in ("I could not do that", '{"other": []}', '{"items": 7}', "", None,
                      json.dumps(found(0, [("samplename", "name")])),             # the second text was left out
                      '{"items": [{"i": 0, "found": []}, {"i": 1, "found": "none"}]}', '{"items": [{"i": 0, "found": []}, {"i": 1}]}'):
            self.assertIsNone(S.places(reply, [PROBE, CLEAN]), reply)
        self.assertEqual(S.places(found(0, []), [CLEAN]), [[]])


class ScrubberTest(unittest.TestCase):
    def scrubber(self, *replies, **s):
        lm = FakeLM(*replies)
        return S.Scrubber({"pv_scrub": {"mode": "on", **s}}, lm, slot=threading.Semaphore(1)), lm

    def refused(self, code, sc, body):
        with self.assertRaises(Refused) as e:
            sc.scrub(body)
        self.assertEqual(str(e.exception), code)

    def test_a_batch(self):
        sc, lm = self.scrubber(found(0, [("samplename", "name")], 1, []))
        out = sc.scrub({"texts": [PROBE, CLEAN], "seconds": 10})
        self.assertEqual((len(out["places"][0]), out["places"][1], out["found"]), (1, [], 1))
        self.assertIn(json.dumps(PROBE), lm.calls[0]["user"])
        self.assertLessEqual(lm.calls[0]["timeout"], 10)

    def test_limits(self):
        sc, lm = self.scrubber()
        for texts, why in (("x", "bad"), ([], "bad"), ([1], "bad"), (None, "bad"), (["x" * 2001], "too_big"),
                           (["x"] * 41, "too_big"), (["x" * 2000] * 6, "too_big")):
            self.refused(why, sc, {"texts": texts})
        self.assertEqual(lm.calls, [])

    def test_refusals(self):
        self.refused("off", self.scrubber(mode="off")[0], {"texts": [PROBE]})
        self.refused("time", self.scrubber()[0], {"texts": [PROBE], "seconds": 2})
        for reply in ("not json at all", RuntimeError("offline")):
            self.refused("model", self.scrubber(reply)[0], {"texts": [PROBE], "seconds": 10})
        sc, _lm = self.scrubber(slot_seconds=0.05)
        sc.slot.acquire()
        self.refused("busy", sc, {"texts": [PROBE], "seconds": 10})

    def test_one_deadline_counts_the_wait_for_the_slot(self):
        sc, lm = self.scrubber(found(0, []))
        sc.slot.acquire()
        threading.Timer(0.5, sc.slot.release).start()
        sc.scrub({"texts": [CLEAN], "seconds": 8})
        self.assertLessEqual(lm.calls[0]["timeout"], 7.6)

    def test_the_business_in_its_own_words(self):
        said = S.system_text(Pack(caption_description="an outdoor furniture company", products=["Garden lamps", "Shelves"]))
        self.assertIn("from the app of an outdoor furniture company, so", said)
        self.assertIn("product or trade words (Garden lamps, Shelves), dates", said)
        for pack in (None, Pack()):
            self.assertIn("from the app of a company, so", S.system_text(pack))
            self.assertIn("product or trade words, dates", S.system_text(pack))


class PartTest(unittest.TestCase):
    def hub(self, *replies, **section):
        self.lm = FakeLM(*replies)
        self.h = make_hub(self.lm, pv_scrub={"mode": "on", **section})

    def ask(self, b, access=PV, op="pv_scrub"):
        return self.h.dispatch({"op": op, "user": "wp_9", "access": access, **b})

    def test_places_come_back_and_the_log_holds_counts(self):
        self.hub(found(0, [("samplename", "name"), ("555-0199", "phone")]))
        r = self.ask({"texts": [PROBE], "seconds": 10})
        self.assertEqual((set(r["data"]), len(r["data"]["places"][0])), ({"places"}, 2))
        line = self.h.audit.lines[-1]
        self.assertEqual(set(line), {"op", "user", "caller", "ok", "ms", "texts", "chars", "found", "model_ms"})
        self.assertEqual((line["texts"], line["chars"], line["found"]), (1, len(PROBE), 2))
        self.assertNotIn("samplename", json.dumps(line))
        self.assertIn("product or trade words (Benches, ", self.lm.calls[0]["system"])       # the example pack's products

    def test_its_errors_are_its_own(self):
        self.hub("no")
        self.assertEqual(self.ask({"texts": "x"})["error"]["code"], "pv_bad")   # never bad_request: that means "no such op"
        self.assertEqual(self.ask({"texts": ["x" * 3000]})["error"]["code"], "pv_too_big")
        self.assertEqual(self.ask({"texts": [PROBE]})["error"]["code"], "pv_model")
        self.h = make_hub(FakeLM())
        self.assertEqual(self.ask({"texts": [PROBE]})["error"]["code"], "pv_off")
        self.assertEqual(self.ask({}, op="health")["data"]["pv_scrub"]["mode"], "off")

    def test_only_its_own_block_and_nothing_else_in_it(self):
        self.hub()
        self.assertEqual(acc.parse(dict(PV, ops=["health", "pv_scrub", "ask"]))["ops"], {"health", "pv_scrub"})
        for a in ({"caller": "ui", "ops": ["pv_scrub"], "scope": None, "kiosk": False}, dict(PV, caller="app:zprep"),
                  block("app:znotes", "notes_only", "pv_scrub")):
            self.assertEqual(self.ask({"texts": [PROBE]}, access=a)["error"]["code"], "forbidden", a)
        for op in STORE_OPS + ("note_read", "photo_read", "see_read"):
            self.assertEqual(self.ask({}, access=dict(PV, ops=["pv_scrub", op]), op=op)["error"]["code"], "forbidden", op)
        self.assertEqual(self.lm.calls, [])


if __name__ == "__main__":
    unittest.main()
