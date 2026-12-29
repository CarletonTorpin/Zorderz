"""Photos of handwritten measurements (photos.py): numbers and set choices only, one deadline, the part's op."""
import base64
import json
import random
import threading
import time
import unittest

import _env  # noqa: F401
from _fakes import STORE_OPS, FakeLM, block, make_hub

from zorderz_hub import access as acc
from zorderz_hub import parts
from zorderz_hub import photos as P
from zorderz_hub import pv_scrub, reading
from zorderz_hub.pack import Pack
from zorderz_hub.reading import Refused

PHOTOS = block("app:zprep", "photos_only", "photo_read")
JPEG = b"\xff\xd8\xff\xe0" + b"\x00" * 200
PNG = b"\x89PNG\r\n\x1a\n" + b"\x00" * 200
WEBP = b"RIFF\x00\x00\x00\x00WEBP" + b"\x00" * 200
AREAS = ["front", "back wall"]
ORDER = {"label_seen": "SAM PLACEHOLDER 555-0100", "names_a_customer": True,
         "rows": [{"area": "front", "area_text": "FRONT of the Placeholder house", "qty": 12, "width": 12, "height": 24,
                   "cut_mark": True, "read_as": "(12) 12 x 24 for Sam", "uncertain": False},
                  {"area": "Back Wall", "area_text": "BACK", "qty": 6, "width": 6, "height": 14, "cut_mark": False,
                   "read_as": "", "uncertain": False},
                  {"area": "cellar", "area_text": "", "qty": 2, "width": 14, "height": None, "cut_mark": False,
                   "read_as": "", "uncertain": False}],
         "notes": [{"text": "1 tall shelf for sam at 111 oak, call 555-0199", "asks_for_a_piece": True, "qty": 1,
                    "width": None, "height": None},
                   {"text": "placeholder 555-0123 gate code 1234", "asks_for_a_piece": False, "qty": None,
                    "width": None, "height": None}],
         "transcription": "SAM PLACEHOLDER 555-0100\nFRONT (12) 12 x 24"}
RUN = {"transcription": "SAM PLACEHOLDER 24 tall 60 48 1/2 60 x3",
       "panels": [{"h": 24, "w": 60, "qty": 1, "label": "by the Placeholder gate"}, {"h": 24, "w": 48.5, "qty": 1, "label": ""},
                  {"h": 24, "w": 60, "qty": 3, "label": ""}, {"h": 0, "w": 60, "qty": 1, "label": ""}]}


def url(data=JPEG, mime="image/jpeg"):
    return "data:%s;base64,%s" % (mime, base64.b64encode(data).decode())


def req(kind="order", images=None, **kw):
    return {"kind": kind, "images": [url()] if images is None else images, **kw}


class RequestTest(unittest.TestCase):
    S = P.settings({})

    def test_the_three_picture_kinds(self):
        self.assertEqual(len(P.clean_images([url(), url(PNG, "image/png"), url(WEBP, "image/webp")], self.S)), 3)
        self.assertEqual(P.clean_images([url(JPEG, "image/jpg")], self.S)[0][:23], "data:image/jpeg;base64,")

    def test_what_is_no_picture(self):
        for why, images in {"none": [], "four": [url()] * 4, "not a list": url(), "an address": ["https://example.com/a.jpg"],
                            "another kind": ["data:image/heic;base64," + url()[23:]], "not base64": ["data:image/jpeg;base64,@@"],
                            "empty": ["data:image/jpeg;base64,"], "a png called jpeg": [url(PNG)],
                            "riff, not webp": [url(b"RIFF\x00\x00\x00\x00WAVE" + b"\x00" * 9, "image/webp")],
                            "svg": ["data:image/svg+xml;base64," + base64.b64encode(b"<svg/>").decode()],
                            "a number": [7]}.items():
            with self.assertRaises(Refused, msg=why) as e:
                P.clean_images(images, self.S)
            self.assertEqual(str(e.exception), "bad", why)
        with self.assertRaises(Refused) as e:
            P.clean_images([url(b"\xff\xd8\xff" + b"\x00" * self.S["max_image_bytes"])], self.S)
        self.assertEqual(str(e.exception), "too_big")

    def test_the_headings_a_business_uses(self):
        self.assertEqual(P.clean_areas(["Front", " back   wall ", "front", "other", "", 7, "x" * 41, 'a "quote', "a\x07b", "<b>"]),
                         ["front", "back wall"])
        self.assertEqual(len(P.clean_areas(["heading %d" % i for i in range(30)])), P.AREAS_MOST)
        self.assertEqual((P.clean_areas(None), P.clean_areas("front")), ([], []))

    def test_the_context_of_a_run(self):
        r = P.clean_request(req("run", context={"run_height_in": 24, "run_length_in": 240.5, "hint": " part 3 has a hook "}))
        t = P.user_text(r)
        self.assertIn('The run height is about 24"', t)
        self.assertIn('The quoted run length is about 240.5"', t)
        self.assertIn("The worker also typed: part 3 has a hook\n", t)
        plain = P.user_text(P.clean_request(req("run", context={"run_height_in": -1, "run_length_in": True, "hint": 7})))
        self.assertNotIn("about", plain)
        for kind in ("sheet", "letter", None, ["order"]):                    # the website sends "order" or "run"
            with self.assertRaises(Refused):
                P.clean_request(req(kind))

    def test_the_instructions(self):
        pack = Pack(caption_description="an outdoor furniture company")
        said = P.system_text(P.clean_request(req(areas=AREAS)), pack)
        self.assertIn("written by someone at an outdoor furniture company.", said)
        self.assertIn("where they go (front, back wall)", said)
        self.assertIn('"area": "front|back wall|other"', said)
        said = P.system_text(P.clean_request(req()), None)
        self.assertIn("someone at a company.", said)
        self.assertIn('"area": "other"', said)
        self.assertNotIn("{", said.replace('{"', "").replace("[{", ""))
        self.assertIn("a worker at a company, and turn it", P.system_text(P.clean_request(req("run"))))


class CheckTest(unittest.TestCase):
    def test_an_order_is_numbers_and_choices(self):
        out = P.check(json.dumps(ORDER), "order", AREAS)
        self.assertEqual(set(out), {"names_a_customer", "rows", "notes"})
        self.assertTrue(out["names_a_customer"])
        a, b, c = out["rows"]
        self.assertEqual(a, {"area": "front", "area_text": "", "qty": 12, "width": 12, "height": 24, "cut_mark": True,
                             "uncertain": False, "read_as": "(12) 12 x 24 with a tick"})        # written from the numbers
        self.assertEqual((b["area"], b["cut_mark"]), ("back wall", False))
        self.assertEqual((c["area"], c["height"], c["uncertain"], c["read_as"]), ("other", None, True, "(2) 14 x ?"))
        self.assertEqual({r["area"] for r in P.check(ORDER, "order")["rows"]}, {"other"})        # no headings sent

    def test_no_word_of_the_page_comes_back(self):
        out = json.dumps([P.check(json.dumps(ORDER), "order", AREAS), P.check(json.dumps(RUN), "run")]).lower()
        for w in ("sam", "placeholder", "555", "oak", "0199", "gate", "1234", "tall shelf"):
            self.assertNotIn(w, out, w)

    def test_a_note_that_asks_for_a_piece_keeps_its_count_only(self):
        self.assertEqual(P.check(ORDER, "order")["notes"], [{"text": P.NOTE_WORDS, "asks_for_a_piece": True, "qty": 1,
                                                             "width": None, "height": None}])

    def test_numbers_that_are_not_sizes(self):
        rows = [{"area": "front", "qty": -1, "width": "x", "height": 99999, "cut_mark": "yes"},
                {"area": "front", "qty": True, "width": float("nan"), "height": 0}, "row", None,
                {"area": "front", "qty": 3, "width": "14", "height": 18, "cut_mark": 1}]
        out = P.check(dict(ORDER, rows=rows), "order", AREAS)
        self.assertEqual(len(out["rows"]), 1)
        self.assertEqual((out["rows"][0]["width"], out["rows"][0]["cut_mark"]), (14, False))        # only a real true is a tick

    def test_the_numbers_in_what_was_copied(self):
        for text, want in {'(12) 6 1/2 x 18.5': [12, 6.5, 18.5], '12" x 24" with a tick': [12, 24], "6 @ 6½ x 18¼": [6, 6.5, 18.25],
                           "10-1/2 x 24": [10.5, 24], "24 tall 60 48 1/2 60 x3": [24, 60, 48.5, 60, 3], "3/2 of 7": [7],
                           "no number": [], "": []}.items():
            self.assertEqual(P.written(text), want, text)
        self.assertEqual(P.written(None), [])

    def test_a_row_that_is_not_what_was_copied_is_uncertain(self):
        def unsure(read_as, qty=12, width=6.5, height=18.5, **kw):
            row = {"area": "front", "qty": qty, "width": width, "height": height, "cut_mark": False, "read_as": read_as, **kw}
            return P.check({"rows": [row]}, "order", AREAS)["rows"][0]["uncertain"]
        for good in ("(12) 6.5 x 18.5 for Sam", '12 pcs 6 1/2" x 18 1/2"', "6.5 x 18.5 (12)", "row 2: 12 of 6.5 by 18.5"):
            self.assertIs(unsure(good), False, good)
        for bad in ("(21) 6.5 x 18.5", "(12) 18.5 x 6.5", "(12) 6.5 x 81.5", "12 x 18.5", "twelve small ones", "", None, 7):
            self.assertIs(unsure(bad), True, bad)
        self.assertIs(unsure("(12) 6.5 x 18.5", uncertain=True), True)        # the model's own doubt stands
        self.assertIs(unsure("(12) 6.5 x ?", height=None), True)
        self.assertIs(unsure("(12) 12 x 12", width=12, height=12), False)     # one count and two sizes, each written once
        self.assertIs(unsure("12 x 12", width=12, height=12), True)

    def test_a_run(self):
        out = P.check(json.dumps(RUN), "run")
        self.assertEqual([(p["h"], p["w"], p["qty"], p["label"], p["uncertain"]) for p in out["panels"]],
                         [(24, 60, 1, "", False), (24, 48.5, 1, "", False), (24, 60, 3, "", False), (None, 60, 1, "", True)])
        self.assertTrue(out["transcription"].endswith(": 24 x 60; 24 x 48.5; 24 x 60 x3; ? x 60"))

    def test_a_bay_that_could_not_be_read_keeps_its_place(self):
        bay = {"h": 24, "w": 60, "qty": 1, "label": ""}
        def run(*panels, text="24 tall: 60, 48, 60 x3"):
            out = P.check({"transcription": text, "panels": list(panels)}, "run")
            return out and [(p["h"], p["w"], p["qty"], p["uncertain"]) for p in out["panels"]]
        self.assertEqual(run(bay, {"h": None, "w": None, "qty": None, "uncertain": True}, dict(bay, qty=3)),
                         [(24, 60, 1, False), (None, None, 1, True), (24, 60, 3, False)])
        self.assertEqual(run(bay, {"h": None, "w": None}), [(24, 60, 1, False)])                 # nothing at all is no bay
        self.assertEqual(run(dict(bay, w=61), dict(bay, qty=2)), [(24, 61, 1, True), (24, 60, 2, True)])     # not on the page
        self.assertEqual(run(bay, text="")[0][3], True)                       # it copied nothing: nothing to hold it against
        self.assertIsNone(run({"h": None, "w": 60, "uncertain": True}))       # not one whole bay

    def test_nothing_usable_and_the_most_of_each(self):
        for reply, kind in (("", "order"), ("no", "order"), ("{}", "order"), ('{"rows": [], "notes": []}', "order"),
                            ('{"rows": 7, "notes": "x"}', "order"), ('{"panels": [{"h": 0, "w": 3}]}', "run"), ("[1]", "run")):
            self.assertIsNone(P.check(reply, kind), reply)
        many = P.check(dict(ORDER, rows=ORDER["rows"][:1] * 200, notes=ORDER["notes"][:1] * 50), "order")
        self.assertEqual((len(many["rows"]), len(many["notes"])), (P.MAX_ROWS, P.MAX_NOTES))
        self.assertEqual(len(P.check({"panels": RUN["panels"][:1] * 300}, "run")["panels"]), P.MAX_PANELS)


class ReaderTest(unittest.TestCase):
    def reader(self, *replies, **s):
        lm = FakeLM(*replies)
        return P.Reader({"photos": {"mode": "on", **s}}, lm, slot=threading.Semaphore(1)), lm

    def refused(self, code, reader, body):
        with self.assertRaises(Refused) as e:
            reader.read(body)
        self.assertEqual(str(e.exception), code)

    def test_the_pictures_and_the_shape_go_to_the_model(self):
        rd, lm = self.reader(ORDER)
        out = rd.read(req(images=[url(), url(PNG, "image/png")], areas=AREAS))
        c = lm.calls[0]
        self.assertEqual([p["type"] for p in c["user"]], ["text", "image_url", "image_url"])
        self.assertEqual(c["schema"]["schema"]["properties"]["rows"]["items"]["properties"]["area"]["enum"], AREAS + ["other"])
        self.assertEqual((c["sampling"]["max_tokens"], c["sampling"]["reasoning"], c["tool_calls"]), (1500, "off", True))
        self.assertEqual((out["kind"], out["images"], out["rows"][0]["area"]), ("order", 2, "front"))

    def test_how_long_the_website_can_wait(self):
        for says, most in ((20, 20), (500, 45), (0, 45), ("x", 45)):
            rd, lm = self.reader(ORDER)
            rd.read(req(seconds=says))
            self.assertLessEqual(lm.calls[0]["timeout"], most)
            self.assertGreater(lm.calls[0]["timeout"], most - 1)
        rd, lm = self.reader(ORDER)
        self.refused("time", rd, req(seconds=3))
        self.assertEqual(lm.calls, [])                                      # too little time: the model is not asked

    def test_one_deadline_counts_the_wait_for_the_slot(self):
        rd, lm = self.reader(ORDER)
        rd.slot.acquire()
        threading.Timer(0.6, rd.slot.release).start()
        rd.read(req(seconds=10))
        self.assertLessEqual(lm.calls[0]["timeout"], 9.5)
        rd, lm = self.reader(ORDER)
        rd.slot.acquire()
        t = time.time()
        self.refused("busy", rd, req(seconds=8.3))                          # 0.3 s for the slot at most, then somebody else's
        self.assertLess(time.time() - t, 1)
        self.assertEqual(lm.calls, [])

    def test_refusals(self):
        for replies, s, b, code in (([ORDER], {"mode": "off"}, req(), "off"), ([RuntimeError("down")], {}, req(), "model"),
                                    (["not json"], {}, req(), "model"), ([RUN], {}, req("order"), "model"),
                                    ([ORDER], {}, req("letter"), "bad"), ([ORDER], {}, req(images=["x"]), "bad")):
            rd, _lm = self.reader(*replies, **s)
            self.refused(code, rd, b)
            self.assertTrue(rd.slot.acquire(blocking=False), code)          # and the slot is free again

    def test_photos_and_free_text_share_one_slot(self):
        self.assertIs(P.Reader({}, FakeLM()).slot, reading.MODEL_SLOT)
        self.assertIs(pv_scrub.Scrubber({}, FakeLM()).slot, reading.MODEL_SLOT)


class PartTest(unittest.TestCase):
    """Through the hub's own dispatch."""

    def hub(self, *replies, **section):
        self.lm = FakeLM(*replies)
        self.h = make_hub(self.lm, photos={"mode": "on", **section})

    def ask(self, b, access=PHOTOS, user="wp_7", op="photo_read"):
        return self.h.dispatch({"op": op, "user": user, "access": access, **b})

    def test_reads_a_photo_and_logs_counts_only(self):
        self.hub(ORDER, RUN)
        r = self.ask(req(areas=AREAS))
        self.assertTrue(r["ok"], r)
        self.assertEqual(set(r["data"]), {"kind", "names_a_customer", "rows", "notes"})
        line = self.h.audit.lines[-1]
        self.assertEqual(set(line), {"op", "user", "caller", "ok", "ms", "kind", "images", "bytes", "model_ms"})
        self.assertEqual((line["kind"], line["images"]), ("order", 1))
        for w in ("front", "6.5", "placeholder", url()[30:60]):
            self.assertNotIn(w, json.dumps(line).lower(), w)
        self.assertEqual(set(self.ask(req("run"))["data"]), {"kind", "transcription", "panels"})
        self.assertIn("outdoor furniture company", self.lm.calls[0]["system"])

    def test_codes(self):
        self.hub("not json", RuntimeError("x"))
        for b, code in ((req(), "photos_model"), (req(), "photos_model"), (req("letter"), "photo_bad"), ({}, "photo_bad"),
                        (req(images=["data:image/jpeg;base64,@@"]), "photo_bad"), (req(seconds=2), "photos_time")):
            self.assertEqual(self.ask(b)["error"]["code"], code, b)
        self.h = make_hub(FakeLM())                                         # off until the business turns it on
        self.assertEqual(self.ask(req())["error"]["code"], "photos_off")
        self.assertEqual(self.ask({}, op="health")["data"]["photos"], {"mode": "off", "model": "example-model"})

    def test_only_its_own_block_and_nothing_else_in_it(self):
        self.hub(ORDER)
        self.assertEqual(acc.parse(dict(PHOTOS, ops=["health", "photo_read", "ask"], money=True))["ops"], {"health", "photo_read"})
        for a in ({"caller": "ui", "ops": ["photo_read"], "scope": None, "money": True, "kiosk": False},
                  dict(PHOTOS, caller="app:znotes"), dict(PHOTOS, kiosk=True)):
            self.assertEqual(self.ask(req(), access=a)["error"]["code"], "forbidden", a)
        for op in STORE_OPS + ("note_read", "see_read", "pv_scrub"):
            self.assertEqual(self.ask({}, access=dict(PHOTOS, ops=["photo_read", op]), op=op)["error"]["code"], "forbidden", op)
        self.assertEqual(self.lm.calls, [])

    def test_a_limit_for_each_person(self):
        self.hub(*[ORDER] * 4, per_minute=2)
        self.assertEqual([self.ask(req())["ok"] for _ in range(3)], [True, True, False])
        self.assertTrue(self.ask(req(), user="wp_8")["ok"])

    def test_the_request_may_be_as_large_as_three_pictures(self):
        limit = parts.body_limits({})["photo_read"]
        pixels = random.Random(1).randbytes(P.DEFAULTS["max_image_bytes"] - 3)
        picture = len(url(b"\xff\xd8\xff" + pixels).replace("/", "\\/"))
        self.assertGreater(limit, (3 * picture + 2000) * 4 // 3)            # base64 again, with every "/" escaped
        self.assertLess(limit, 24 * 1024 * 1024)
        self.assertLess(parts.body_limits({"photos": {"max_images": 1}})["photo_read"], limit)


if __name__ == "__main__":
    unittest.main()
