"""What a photo shows (see.py): the text reader says what is printed, the model fills in a closed form, and whose fault a
failure is."""
import base64
import json
import subprocess
import sys
import threading
import unittest
from pathlib import Path
from unittest import mock

import _env  # noqa: F401
from _fakes import STORE_OPS, FakeLM, block, make_hub
from _see_fakes import (JPEG, NOWHERE, PRODUCT, TRAILER, WORDS, Clock, Helper, Home, SeeLM, copy_of, form, req, says, url)

from zorderz_hub import HUB_VERSION, llm, names, parts, reading, see
from zorderz_hub import access as acc
from zorderz_hub.reading import Refused

SEE = block("app:zml", "see_only", "see_read")
WRITTEN = "Sam Placeholder 555-0142, Example Co"


def shown(call):
    """What a request showed the model: its texts and its pictures, in order."""
    return [p.get("text") or p["image_url"]["url"] for p in call["user"]]


def pictures(call):
    return [p["image_url"]["url"] for p in call["user"] if p["type"] == "image_url"]


class RequestTest(unittest.TestCase):
    S = see.settings({})

    def bad(self, **kw):
        with self.assertRaises(Refused) as e:
            see.clean_request(req(**kw), self.S)
        return str(e.exception)

    def test_what_is_refused(self):
        for kw in ({"image": None}, {"image": "zz"}, {"image": "https://example.com/a.jpg"}, {"image": url()[:-3] + "@@@"},
                   {"image": "data:image/png;base64," + base64.b64encode(b"\x89PNG").decode()},
                   {"image": "data:image/jpeg;base64," + base64.b64encode(b"\x89PNG....").decode()}, {"words": "Example Co"},
                   {"words": [7]}, {"words": [""]}, {"words": ["x" * 41]}, {"words": ["a\x00b"]}, {"words": ["w%d" % i for i in range(21)]},
                   {"kinds": "sign"}, {"kinds": ["lawn"]}, {"kinds": [["sign"]]}, {"kinds": ["sign"] * 9}):
            self.assertEqual(self.bad(**kw), "bad", kw)
        self.assertEqual(self.bad(image=url(b"\xff\xd8\xff" + b"\x00" * self.S["max_bytes"])), "too_big")

    def test_what_is_taken(self):
        r = see.clean_request(req(words=["Example  Co ", "EXAMPLE CO", "Example Supply"], kinds=["product", "sign", "product"]), self.S)
        self.assertEqual((r["words"], r["kinds"], r["image"], r["seconds"]), (["Example Co", "Example Supply"], ["product", "sign"],
                                                                             JPEG, 18))
        r = see.clean_request({"image": url()}, self.S)
        self.assertEqual((r["words"], r["kinds"], r["seconds"]), ([], [], 0))
        # what a later website may also send is passed over
        self.assertEqual(see.clean_request(req(look={"kinds": []}, zoom=2), self.S)["words"], WORDS)

    def test_settings_nobody_can_read_are_the_defaults(self):
        s = see.settings({"see": {"mode": True, "seconds": -3, "model_px": None, "max_tokens": "lots", "turn_seconds": True, "model": 7,
                                  "helper": 7, "languages": "en-US", "trailer_match": "guess", "warm_minutes": 0}})
        self.assertEqual((s["mode"], s["seconds"], s["model_px"], s["max_tokens"], s["turn_seconds"], s["model"], s["helper"]),
                         ("off", 20, 512, 400, 4, "", ""))
        self.assertEqual((s["languages"], s["trailer_match"], s["warm_minutes"]), ([], "reference", 0))
        s = see.settings({"see": {"helper": ["python3", "read.py"], "languages": ["en-US", "fr", "--help", 7]}})
        self.assertEqual((s["helper"], s["languages"]), (["python3", "read.py"], ["en-US", "fr"]))
        self.assertEqual(see.settings({})["mode"], "off")
        self.assertEqual(see.settings({"see": {"helper": ["", 7]}})["helper"], "")


class WordsTest(unittest.TestCase):
    def test_letters_and_digits_in_order_whatever_stands_between(self):
        for read in (["EXAMPLE CO."], ["the example", "co"], ["www.example-co.example"], ["Éxample  CO"]):
            self.assertEqual(see.words_found(read, WORDS), ["Example Co"], read)
        for read in ([], ["Example"], ["Co Example"], ["Exarnple Co"], [None, 7]):
            self.assertEqual(see.words_found(read, WORDS), [], read)
        self.assertEqual(see.words_found(["example co example supply"], WORDS), WORDS)
        self.assertEqual(see.words_found(["Example Company"], WORDS), ["Example Co"])          # also inside a longer word

    def test_a_short_word_is_never_matched(self):
        self.assertEqual(see.words_found(["ACME signs, call EXCO"], ["Acme", "Exco", "a c m e"]), [])
        self.assertEqual(see.words_found(["ACME signs"], ["Acme signs"]), ["Acme signs"])


class FirstFormTest(unittest.TestCase):
    def test_the_words_stand_in_the_form(self):
        f = see.FirstForm(WORDS, trade="a planter company")
        self.assertIn("taken by a worker at a planter company.", f.system)
        self.assertIn('printed on the sign or on the trailer: "Example Co"; "Example Supply".', f.text)
        self.assertEqual(f.schema["schema"]["required"], see.KEYS)
        self.assertEqual(f.schema["schema"]["properties"]["words_seen"]["items"]["enum"], WORDS)
        self.assertNotIn("{", f.system + f.text)
        self.assertNotIn("which_trailer", f.text)

    def test_held_to_the_form(self):
        f = see.FirstForm(WORDS)

        def check(j, finish="stop"):
            return f.check({"text": j if isinstance(j, str) else json.dumps(j), "finish": finish})
        self.assertEqual(check(form("paperwork", "not_a_sign", "handwritten_notes", "yes", words_seen=["Example Co"])),
                         {"what": "paperwork", "standing": "not_a_sign", "paper_is": "handwritten_notes", "has_sizes": "yes"})
        self.assertEqual(check(form())["has_sizes"], "no")
        for off in ("", "a yard sign", form("lawn_sign"), form(standing="yes"), form(words_seen=["Another Co"]), form(extra=1),
                    form(which_trailer="big"), {"what": "yard_sign"}, form(words_seen="Example Co"), form(has_sizes=True)):
            self.assertIsNone(check(off), off)
        self.assertIsNone(check(form(), "length"))
        self.assertIsNone(f.check(None))

    def test_label(self):
        ours = [{"key": "big"}]
        for f, found, want in ((form(), ["x"], "our_sign"), (form(), [], "other"), (form(standing="not_in_the_ground"), ["x"], "other"),
                               (form("not_sure"), ["x"], "not_sure"), (dict(TRAILER, which_trailer="big"), ["x"], "our_trailer"),
                               (dict(TRAILER, which_trailer="big"), [], "other"), (dict(TRAILER, which_trailer="not_sure"), ["x"], "other"),
                               (form("paperwork", paper_is="handwritten_notes"), [], "estimate_notes"),
                               (form("paperwork", paper_is="receipt_or_invoice"), [], "other")):
            self.assertEqual(see.label(f, found, ours), want, f)


class ReadTest(Home):
    def test_a_reading(self):
        lm, run = SeeLM(form(words_seen=["Example Supply"])), Helper(["EXAMPLE CO", "555-0100"])
        out = self.reader(lm, run).read(req())
        # "ours" is what the text reader read, never what the model ticked
        self.assertEqual((out["form"], out["words_found"]),
                         ({"what": "yard_sign", "standing": "in_the_ground", "paper_is": "not_paperwork", "has_sizes": "no",
                           "which_trailer": "neither"}, ["Example Co"]))
        self.assertEqual((out["model"], out["bytes"]), ("example-model", len(JPEG)))
        self.assertRegex(out["reader_ver"], r"^photo1\+hub-%s\+trailer-reference\+[0-9a-f]{8}\Z" % HUB_VERSION.replace(".", r"\."))
        self.assertNotIn("product", out)
        # one request, about the small copy alone; the photo itself goes to the text reader only
        self.assertEqual(len(lm.calls), 1)
        self.assertEqual(pictures(lm.calls[0]), [url(copy_of(JPEG, 512))])
        self.assertEqual([(c["args"], c["input"]) for c in run.calls], [(["read", "512"], JPEG)])

    def test_always_the_likeliest_answer_and_no_thinking_first(self):
        lm = SeeLM(form())
        self.reader(lm).read(req())
        s = lm.calls[0]["sampling"]
        self.assertEqual((s["temperature"], s["top_k"], s["seed"], s["reasoning"], s["max_tokens"]), (0, 1, 7, "off", 400))
        self.assertTrue(lm.calls[0]["schema"]["strict"])

    def test_the_same_question_whatever_else_is_switched_on(self):
        lm = SeeLM(form(), form(), form())
        r = self.reader(lm)
        for kinds in (["sign"], ["sign", "trailer", "paper", "product"], []):
            r.read(req(kinds=kinds))
        self.assertEqual(len(lm.calls), 3)
        self.assertEqual([c["user"] for c in lm.calls[1:]], [lm.calls[0]["user"]] * 2)

    def test_no_words(self):
        lm = SeeLM(form())
        out = self.reader(lm, Helper(["EXAMPLE CO"])).read(req(words=[]))
        self.assertEqual(out["words_found"], [])
        self.assertEqual(lm.calls[0]["schema"]["schema"]["properties"]["words_seen"], {
            "type": "array", "maxItems": 0, "items": {"type": "string", "enum": [""]}})

    def test_languages_go_to_the_text_reader(self):
        run = Helper()
        self.reader(SeeLM(form()), run, languages=["en-US", "fr-FR"]).read(req())
        self.assertEqual(run.calls[0]["args"], ["read", "512", "en-US,fr-FR"])

    def test_off_and_not_ready(self):
        lm = SeeLM(form())
        self.assertEqual(self.refused(self.reader(lm, mode="off")), "off")
        self.assertEqual(self.refused(self.reader(lm, helper=str(self.d / "nowhere"))), "not_ready")
        self.assertEqual(self.refused(self.reader(lm, helper="")), "not_ready")
        lm.caption_model = ""
        self.assertEqual(self.refused(self.reader(lm)), "not_ready")
        self.assertEqual(lm.calls, [])

    def test_the_helper_built_here(self):
        built = see.built_helper()
        built.parent.mkdir(parents=True)
        s = see.settings({})
        self.assertEqual(see.helper_state(s), "missing" if sys.platform == "darwin" else "not_available")
        built.write_text("#!/bin/sh\n")
        built.chmod(0o700)
        self.assertEqual(see.helper_state(s), "stale")
        built.with_name("see-helper.sha").write_text("of another source\n")
        self.assertEqual(see.helper_state(s), "stale")
        built.with_name("see-helper.sha").write_text(see._sha(see.helper_source()) + "\n")
        self.assertEqual(see.helper_state(s), "ready")
        self.assertEqual(see.helper_command(s), [str(built)])

    def test_a_line_separator_in_what_was_read(self):
        j = {"ok": True, "lines": ["the EXAMPLE\u2028CO"], "small": base64.b64encode(JPEG).decode()}
        run = Helper(answer=json.dumps(j, ensure_ascii=False).encode() + b"\n")
        self.assertEqual(self.reader(SeeLM(form()), run).read(req())["words_found"], ["Example Co"])

    def test_a_program_of_the_businesss_own(self):
        """The real way out: a program is started, given the photo on its standard input, and answers one line."""
        small = base64.b64encode(copy_of(JPEG, 512)).decode()
        prog = self.d / "reader.py"
        prog.write_text("import json, sys\nn = len(sys.stdin.buffer.read())\nprint(json.dumps({'ok': True, 'lines': "
                        "['Example Co %%d %%s' %% (n, ' '.join(sys.argv[1:]))], 'small': %r}))\n" % small)
        lm = SeeLM(form())
        r = see.Reader({"see": {"mode": "on", "helper": [sys.executable, str(prog)]}}, lm, self.pack)
        self.assertEqual(r.read(req(words=["Example Co", "co %d read 512" % len(JPEG)]))["words_found"],
                         ["Example Co", "co %d read 512" % len(JPEG)])
        self.assertEqual(pictures(lm.calls[0]), ["data:image/jpeg;base64," + small])


class TurnTest(Home):
    def test_alone_in_the_model_and_let_go(self):
        lm, held = SeeLM(form(), NOWHERE, PRODUCT, RuntimeError("the model stopped")), []
        r = self.reader(lm)
        real = lm.chat_full

        def watch(*a, **kw):
            held.append((kw.get("turn_held", False), r.turns.acquire_exclusive("example-model", 0)))
            if held[-1][1]:
                r.turns.release_exclusive("example-model")
            return real(*a, **kw)
        lm.chat_full = watch
        r.read(req())
        r.read(req(kinds=["product"]))
        self.assertEqual(self.refused(r), "unavailable")
        # the last is the reader's own check: it asks like anybody else, after the model was let go
        self.assertEqual(held, [(True, False)] * 4 + [(False, True)])
        self.assertTrue(r.turns.acquire_exclusive("example-model", 0))

    def test_the_text_reader_never_holds_the_model(self):
        free = []

        class Watched(Helper):
            def __call__(h, *a, **kw):
                free.append(r.turns.acquire_exclusive("example-model", 0))
                if free[-1]:
                    r.turns.release_exclusive("example-model")
                return super().__call__(*a, **kw)
        self.references(), self.examples()
        r = self.reader(SeeLM(TRAILER, {"which_trailer": "big"}, NOWHERE, PRODUCT), Watched(["EXAMPLE CO"]))
        r.read(req())
        r.read(req(kinds=["product"]))
        self.assertGreater(len(free), 5)
        self.assertEqual(set(free), {True})

    def test_busy_when_the_model_is(self):
        lm, run = SeeLM(form()), Helper()
        r = self.reader(lm, run, turn_seconds=0.05)
        r.turns.acquire_shared("example-model")
        self.assertEqual(self.refused(r), "busy")
        r.turns.release_shared("example-model")
        self.assertEqual((r._strikes, r._suspects, lm.checks), ({}, {}, []))          # nobody's fault, and no check
        r.read(req())

    def test_one_photo_at_a_time(self):
        started, go = threading.Event(), threading.Event()

        class Slow(Helper):
            def __call__(h, *a, **kw):
                started.set()
                go.wait(20)
                return super().__call__(*a, **kw)
        r = self.reader(SeeLM(form(), form()), Slow(), turn_seconds=0.05)
        t = threading.Thread(target=r.read, args=(req(),))
        t.start()
        self.assertTrue(started.wait(20))
        self.assertEqual(self.refused(r), "busy")
        go.set()
        t.join(20)
        r.read(req())

    def test_a_question_in_charts_goes_first(self):
        waited = []
        with mock.patch.object(reading, "stand_back", lambda lm, seconds, until: waited.append((seconds, len(lm.calls)))):
            self.reader(SeeLM(NOWHERE, PRODUCT)).read(req(kinds=["product"]))
        self.assertEqual(waited, [(3, 0), (3, 1)])                        # before each of the two forms

    def test_the_hubs_reader_takes_the_hubs_turns(self):
        lm = FakeLM()
        lm.turns = llm.ModelTurns()
        self.assertIs(self.reader(lm).turns, lm.turns)
        self.assertGreater(llm.ModelTurns.SHARED_WAIT, see.MODEL_HOLD)     # whoever waits meanwhile waits longer than that
        self.assertGreater(see.MODEL_HOLD, see.LOOK_HOLD)

    def test_not_started_without_the_time_to_finish(self):
        lm, run = SeeLM(form()), Helper()
        self.assertEqual(self.refused(self.reader(lm, run), req(seconds=7)), "time")
        self.assertEqual(self.refused(self.reader(lm, run, seconds=6)), "time")
        self.assertEqual((lm.calls, run.calls), ([], []))


class FaultTest(Home):
    """This computer's trouble never costs a photo one of its tries, and no photo can hold the queue for ever."""

    def codes(self, r, n, reply=None):
        out = []
        for _ in range(n):
            if reply is not None:
                r.lm.replies = [reply]
            out.append(self.refused(r))
        return out

    def test_the_model_is_down(self):
        for reply in (llm.ModelUnavailable("unreachable"), RuntimeError("odd"), "not the form", {"form": form(), "_finish": "length"}):
            lm = SeeLM()
            lm.healthy = False
            self.assertEqual(self.codes(self.reader(lm), 4, reply), ["unavailable"] * 4, reply)

    def test_an_answer_off_the_form_is_the_photos_at_once(self):
        for reply in ("not the form", {"form": form(), "_finish": "length"}, form("lawn_sign")):
            self.assertEqual(self.refused(self.reader(SeeLM(reply))), "model", reply)

    def test_a_request_that_failed_is_a_strike(self):
        r = self.reader()
        self.assertEqual(self.codes(r, 4, llm.ModelUnavailable("http 400")), ["unavailable", "unavailable", "model", "unavailable"])
        r.lm.replies = [form()]
        r.read(req())                                                      # read after all: nothing is held against it
        self.assertEqual(self.codes(r, 2, RuntimeError("odd")), ["unavailable"] * 2)
        r.lm.replies = [RuntimeError("odd")]
        self.assertEqual(self.refused(r, req(image=url(JPEG + b"another"))), "unavailable")

    def test_the_check_asks_as_the_photo_was_asked(self):
        for way in ("reference", "form"):
            lm = SeeLM("not the form")
            self.refused(self.reader(lm, trailer_match=way))
            photo, check = lm.calls[0], lm.checks[0]
            for k in ("system", "schema", "sampling"):
                self.assertEqual(check[k], photo[k])
            self.assertEqual(check["user"][0], photo["user"][0])
            self.assertLessEqual(check["timeout"], see.PROBE_SECONDS)

    def test_the_text_reader(self):
        hang = {"hangs": [JPEG]}
        for kw, code in (({"bad": [JPEG]}, "vision"), ({"bad": [JPEG], "well": False}, "unavailable"), (dict(hang, well=False), "unavailable")):
            run = Helper(**kw)
            self.assertEqual(self.refused(self.reader(SeeLM(form()), run)), code, kw)
            self.assertEqual([c["args"] for c in run.calls], [["read", "512"]] * 2)          # the check reads as a photo is read
        three = ["unavailable", "unavailable", "vision"]
        for kw in (hang, {"answer": '{"ok": false, "why": "reader"}'}, {"answer": '{"ok": false}'}, {"answer": ""}, {"answer": "[1]"},
                   {"answer": '{"ok": true, "lines": []}'}, {"answer": '{"ok": true, "lines": [], "small": "AAAA"}'},
                   {"answer": "[" * 100000}):
            lm = SeeLM()
            self.assertEqual(self.codes(self.reader(lm, Helper(**kw)), 3), three, kw)
            self.assertEqual((lm.calls, lm.checks), ([], []))              # the model is never asked, nor checked
        gone = mock.Mock(side_effect=FileNotFoundError())
        self.assertEqual(self.refused(self.reader(SeeLM(), gone)), "not_ready")

    def test_a_photo_that_takes_the_model_down_with_it(self):
        lm = SeeLM()
        r = self.reader(lm)
        up = {"up": True}
        lm.healthy = lambda: up["up"]
        real = lm.chat_full

        def breaks(*a, **kw):
            if kw.get("turn_held"):
                up["up"] = False
            return real(*a, **kw)
        lm.chat_full = breaks
        got = []
        for _ in range(3):
            up["up"] = True                                                # the model server loaded it again meanwhile
            got += self.codes(r, 1, RuntimeError("the model stopped"))
        self.assertEqual(got, ["unavailable", "unavailable", "model"])
        up["up"] = True
        self.codes(r, 1, RuntimeError("the model stopped"))
        asked, up["up"] = len(lm.calls), False
        self.assertEqual(self.codes(r, 3), ["unavailable"] * 3)            # still down: the photo is not even tried
        self.assertEqual(len(lm.calls), asked)
        up["up"], lm.replies = True, [form()]
        r.read(req())
        self.assertEqual(r._suspects, {})

    def test_a_photo_that_takes_the_text_reader_down_with_it(self):
        run, lm = Helper(hangs=[JPEG]), SeeLM()
        r = self.reader(lm, run)
        real = run.__call__

        def breaks(args, input=None, **kw):
            if input == JPEG:
                run.well = False
            return real(args, input=input, **kw)
        r._run = breaks
        got = []
        for _ in range(3):
            run.well = True
            got += self.codes(r, 1)
        self.assertEqual(got, ["unavailable", "unavailable", "vision"])
        self.assertEqual((lm.calls, lm.checks), ([], []))
        run.well = True
        self.codes(r, 1)
        n = len(run.calls)
        self.assertEqual(self.codes(r, 1), ["unavailable"])
        self.assertEqual(len(run.calls), n + 1)                            # the check, and not the photo

    def test_the_other_readers_outage_is_never_the_photos(self):
        lm = SeeLM()
        r = self.reader(lm)
        up = {"up": True}
        lm.healthy = lambda: up["up"]
        real = lm.chat_full

        def breaks(*a, **kw):
            if kw.get("turn_held"):
                up["up"] = False
            return real(*a, **kw)
        lm.chat_full = breaks
        for _ in range(2):                                                 # one short of being charged for the model
            up["up"] = True
            self.assertEqual(self.codes(r, 1, RuntimeError("the model stopped")), ["unavailable"])
        up["up"] = True
        r._run = Helper(hangs=[JPEG], well=False)                          # now the text reader fails for everybody
        self.assertEqual(self.codes(r, 2), ["unavailable"] * 2)

    def test_the_seconds_kept_for_the_check(self):
        """The check decides whose fault a failure was, so its seconds are never spent: not by the text reader, not by a turn
        that comes late, not by a model that never answers."""
        clock = Clock()
        lm, run = SeeLM(), Helper()
        r = self.reader(lm, run, vision_seconds=20, turn_seconds=10)
        given = []

        def hangs(model, system, user, sampling, schema=None, timeout=None, **kw):
            given.append((round(clock.at, 1), round(timeout, 1), kw.get("turn_held", False)))
            clock.sleep(timeout)
            raise RuntimeError("no answer in time")
        lm.chat_full = hangs

        def late(model, wait):
            clock.sleep(min(wait, 4.8))
            return wait >= 4.8
        with mock.patch.object(see, "time", clock), mock.patch.object(reading, "time", clock):
            self.assertEqual(self.refused(r, req(seconds=12)), "unavailable")
            self.assertLessEqual(run.calls[0]["timeout"], 12 - see.MIN_READ_SECONDS - see.PROBE_SECONDS)
            self.assertEqual(given, [(0, see.MODEL_HOLD, True), (6, see.PROBE_SECONDS, False)])
            clock.now, given[:] = clock.start, []
            r = self.reader(lm, run, turn_seconds=10)
            with mock.patch.object(r.turns, "acquire_exclusive", late), mock.patch.object(r.turns, "release_exclusive"):
                self.assertEqual(self.refused(r, req(seconds=12)), "unavailable")
                self.assertEqual(given, [(4.8, 4.2, True), (9, 3, False)])     # held no longer than leaves the check its own
                self.assertLessEqual(clock.at, 12)
                clock.now, given[:] = clock.start, []
                another = req(seconds=11, image=url(JPEG + b"another"))
                self.assertEqual(self.refused(r, another), "busy")             # too late to leave the check its seconds
                self.assertEqual(given, [])


class TrailerTest(Home):
    def test_beside_a_picture_of_each(self):
        self.references()
        lm, run = SeeLM(TRAILER, {"which_trailer": "big"}), Helper(["EXAMPLE CO"])
        r = self.reader(lm, run)
        out = r.read(req())
        self.assertEqual((out["form"]["what"], out["form"]["which_trailer"]), ("trailer", "big"))
        first, second = lm.calls
        self.assertNotIn("which_trailer", first["user"][0]["text"])            # every photo is asked the same first form
        refs = [url(copy_of(b, 512)) for b in self.references()]
        self.assertEqual(pictures(second), [url(copy_of(JPEG, 512)), *refs])
        self.assertIn("Picture 2 is our trailer big. Picture 3 is our trailer small.", second["user"][0]["text"])
        self.assertEqual(second["schema"]["schema"]["properties"]["which_trailer"]["enum"], ["big", "small", "neither", "not_sure"])
        self.assertTrue(second["turn_held"])
        self.assertLessEqual(first["timeout"], see.MODEL_HOLD)
        self.assertLessEqual(second["timeout"], see.MODEL_HOLD)
        self.assertTrue(r.references_in_place(r.source.look()))

    def test_only_the_trailers_that_carry_a_word_that_was_read(self):
        self.references()
        lm = SeeLM(TRAILER, {"which_trailer": "small"})
        out = self.reader(lm, Helper(["Example Supply"])).read(req())
        self.assertEqual(out["form"]["which_trailer"], "small")
        self.assertEqual(lm.calls[1]["schema"]["schema"]["properties"]["which_trailer"]["enum"], ["small", "neither", "not_sure"])
        self.assertEqual(len(pictures(lm.calls[1])), 2)

    def test_no_word_no_second_request(self):
        self.references()
        for lines, body in ((["ANOTHER CO"], req()), (["EXAMPLE CO"], req(words=["Another name"]))):
            lm = SeeLM(TRAILER)
            out = self.reader(lm, Helper(lines)).read(body)
            self.assertEqual((out["form"]["which_trailer"], len(lm.calls)), ("not_sure", 1))

    def test_what_is_no_trailer(self):
        self.references()
        lm = SeeLM(form())
        self.assertEqual(self.reader(lm, Helper(["EXAMPLE CO"])).read(req())["form"]["which_trailer"], "neither")
        self.assertEqual(len(lm.calls), 1)

    def test_without_a_picture_of_each(self):
        self.picture("reference", "big", "a.jpg")
        self.picture("reference", "small-one", "note.txt")
        lm = SeeLM(TRAILER)
        r = self.reader(lm, Helper(["EXAMPLE CO"]))
        self.assertEqual((r.read(req())["form"]["which_trailer"], len(lm.calls)), ("not_sure", 1))
        self.assertFalse(r.references_in_place(r.source.look()))

    def test_a_second_request_that_fails_costs_nothing(self):
        self.references()
        for second in (llm.ModelUnavailable("unreachable"), "not the form", {"which_trailer": "middle"}, {"which_trailer": "big", "x": 1},
                       {"form": {"which_trailer": "big"}, "_finish": "length"}):
            lm = SeeLM(TRAILER, second)
            r = self.reader(lm, Helper(["EXAMPLE CO"]))
            out = r.read(req())
            self.assertEqual((out["form"]["what"], out["form"]["which_trailer"], out["words_found"]),
                             ("trailer", "not_sure", ["Example Co"]), second)
            self.assertEqual((r._strikes, r._suspects, lm.checks), ({}, {}, []))

    def test_on_the_form(self):
        lm = SeeLM(dict(TRAILER, which_trailer="small"), form())
        r = self.reader(lm, Helper(["EXAMPLE CO"]), trailer_match="form")
        out = r.read(req())
        self.assertEqual((out["form"]["which_trailer"], len(lm.calls)), ("small", 1))
        self.assertIn("- big: a red one", lm.calls[0]["user"][0]["text"])
        self.assertIn("+trailer-form+", out["reader_ver"])
        self.assertEqual(self.refused(r), "model")                             # an answer without the question is off this form
        self.assertNotEqual(out["reader_ver"], self.reader().reader_ver(r.source.look()))

    def test_no_trailers_in_the_pack(self):
        (self.pack_dir / "catalog.yml").write_text("photo_look: {kinds: [{key: porch}]}\n")
        for way in ("form", "reference"):
            lm = SeeLM(TRAILER)
            out = self.reader(lm, Helper(["EXAMPLE CO"]), trailer_match=way).read(req())
            self.assertEqual((out["form"]["what"], out["form"]["which_trailer"], len(lm.calls)), ("trailer", "not_sure", 1))

    def test_the_packs_words_are_read_again_without_a_restart(self):
        self.references()
        lm = SeeLM(TRAILER, {"which_trailer": "big"}, TRAILER, {"which_trailer": "wide"})
        r = self.reader(lm, Helper(["EXAMPLE CO"]))
        before = r.read(req())["reader_ver"]
        f = self.pack_dir / "catalog.yml"
        f.write_text(f.read_text().replace("key: big, label", "key: wide, picture: big, label"))
        out = r.read(req())
        self.assertEqual(out["form"]["which_trailer"], "wide")
        self.assertNotEqual(out["reader_ver"], before)


class PictureTest(Home):
    """The business's own pictures: redrawn once, kept while their files are the same, and never a photo's burden."""

    def get(self, r, seconds=30):
        look = r.source.look()
        return r._all_pictures([see.reference_file(t) for t in look.trailers], 512, see.MIN_READ_SECONDS, see.time.time() + seconds, r.s)

    def test_kept_until_a_file_changes(self):
        self.references()
        run = Helper()
        r = self.reader(run=run)
        self.assertEqual(len(self.get(r)), 2)
        self.assertEqual(self.get(r, 0), self.get(r))                          # kept: no time is needed for them
        self.assertEqual(len(run.calls), 2)
        better = self.picture("reference", "big", "a better one.jpg")         # the first by name is the one that is used
        self.assertIsNone(self.get(r, 1))                                      # no time to read it now ...
        self.assertEqual(self.get(r)[0], url(copy_of(better, 512)))            # ... and nothing held against it
        self.assertEqual(len(run.calls), 3)

    def test_one_that_cannot_be_read_is_not_tried_at_every_photo(self):
        for how in ("bad", "hangs"):
            big = self.references()[0]
            clock, run = Clock(), Helper(**{how: [big]})
            r = self.reader(run=run)
            with mock.patch.object(see, "time", clock):
                self.assertIsNone(self.get(r))
                self.assertLessEqual(run.calls[0]["timeout"], see.PICTURE_SECONDS)
                self.assertFalse(r.references_in_place(r.source.look()))
                clock.sleep(see.PICTURE_RETRY - 1)
                self.assertIsNone(self.get(r))
                self.assertEqual(len(run.calls), 1)
                clock.sleep(2)
                run.bad, run.hangs = set(), set()
                self.assertEqual(len(self.get(r)), 2)

    def test_one_that_is_too_large_is_never_read(self):
        self.references()
        run = Helper()
        self.assertIsNone(self.get(self.reader(run=run, max_bytes=10)))
        self.assertEqual(run.calls, [])


class ProductTest(Home):
    """The product look: a second form, only when it is asked for and the first one placed the photo nowhere."""

    def test_asked_when_the_first_form_places_the_photo_nowhere(self):
        for first in (NOWHERE, form("not_sure", "not_a_sign")):
            lm, run = SeeLM(first, PRODUCT), Helper()
            r = self.reader(lm, run)
            out = r.read(req(kinds=["product"]))
            self.assertEqual((out["product"], out["product_why"], out["product_ver"]), (PRODUCT, "read", r.source.look().ver(768)))
            self.assertEqual(shown(lm.calls[1]), [r.source.look().form(), url(copy_of(JPEG, 768))])     # a larger copy of its own
            self.assertEqual(lm.calls[1]["system"], r.source.look().system())
            self.assertLessEqual(lm.calls[1]["timeout"], see.LOOK_HOLD)
            self.assertEqual([c["args"] for c in run.calls], [["read", "512"], ["shrink", "768"]])

    def test_not_asked(self):
        lm = SeeLM(form(), NOWHERE, NOWHERE)
        r = self.reader(lm)
        out = r.read(req(kinds=["product"]))                                   # a yard sign
        self.assertEqual((out["product"], out["product_why"], out["product_ver"]), (None, "skipped", r.source.look().ver(768)))
        self.assertNotIn("product_why", r.read(req()))                         # the website did not ask
        (self.pack_dir / "catalog.yml").write_text("photo_look: {trailers: [{key: big}]}\n")
        out = r.read(req(kinds=["product"]))                                   # the pack describes no products
        self.assertEqual((out["product"], out["product_why"], out["product_ver"]), (None, "off", ""))
        self.assertEqual(len(lm.calls), 3)

    def test_the_examples_go_first(self):
        one, two = self.examples()
        lm, run = SeeLM(NOWHERE, PRODUCT, NOWHERE, PRODUCT), Helper()
        r = self.reader(lm, run)
        out = r.read(req(kinds=["product"]))
        look = r.source.look()
        self.assertEqual((out["product_why"], out["product_ver"]), ("read", look.ver(768, True)))
        self.assertEqual(shown(lm.calls[1])[1:], ["Example 1 is planted.", url(copy_of(one, 512)), "Example 2 is not planted.",
                                                  url(copy_of(two, 512)), look.form(True) + see.photo_look.PHOTO_LAST,
                                                  url(copy_of(JPEG, 768))])
        n = len(run.asked("shrink", "512"))
        r.read(req(kinds=["product"]))
        self.assertEqual(len(run.asked("shrink", "512")), n)                   # kept in memory
        self.assertTrue(r.examples_in_place(look))

    def test_without_all_the_examples_the_plain_form(self):
        first = self.examples()[0]
        one, two = (names.HUB_HOME / "see" / "look" / ("example-%d.jpg" % n) for n in (1, 2))

        def ask(run=None, seconds=18, **s):
            lm = SeeLM(NOWHERE, PRODUCT)
            r = self.reader(lm, run, **s)
            out = r.read(req(kinds=["product"], seconds=seconds))
            self.assertEqual((r._strikes, r._suspects, lm.checks), ({}, {}, []))
            self.assertEqual((out["product"], out["product_why"]), (PRODUCT, "read"))
            self.assertEqual(shown(lm.calls[1])[0] == r.source.look().form(), out["product_ver"] == r.source.look().ver(768))
            return out["product_ver"].endswith("+ex2")
        self.assertTrue(ask())
        self.assertFalse(ask(Helper(bad=[first])))
        self.assertFalse(ask(Helper(hangs=[first])))
        self.assertFalse(ask(seconds=9.5))                                     # no time to read them, this once
        one.write_bytes(first + b"\x00" * 400)
        self.assertFalse(ask(max_bytes=400))                                   # too large for this hub: never read
        self.assertTrue(ask())
        two.unlink()
        self.assertFalse(ask())
        two.mkdir()
        self.assertFalse(ask())

    def test_a_late_turn_asks_without_them(self):
        """The examples' longer read is never started with less time than it takes."""
        self.examples()
        clock, lm = Clock(), SeeLM(NOWHERE, PRODUCT, NOWHERE, PRODUCT)
        with mock.patch.object(see, "time", clock), mock.patch.object(reading, "time", clock):
            r = self.reader(lm)
            self.assertTrue(r.read(req(kinds=["product"]))["product_ver"].endswith("+ex2"))
            began, turns = clock.at, []

            def late(model, wait):
                turns.append(wait)
                if len(turns) == 2:
                    clock.now = clock.start + began + 10 - see.PROBE_SECONDS - see.LOOK_EXAMPLES_MIN + 0.3
                return True
            with mock.patch.object(r.turns, "acquire_exclusive", late), mock.patch.object(r.turns, "release_exclusive"):
                out = r.read(req(kinds=["product"], seconds=10))
            self.assertEqual((out["product_why"], out["product_ver"]), ("read", r.source.look().ver(768)))
            self.assertLess(lm.calls[3]["timeout"], see.LOOK_EXAMPLES_MIN)

    def test_what_goes_wrong_keeps_the_first_reading(self):
        plain = self.reader().source.look().ver(768)

        def ask(reply=PRODUCT, run=None, seconds=18, turn=None, lm=None, **s):
            lm = lm or SeeLM(NOWHERE, reply)
            r = self.reader(lm, run, **s)
            real, asked = r.turns.acquire_exclusive, []

            def second(model, wait):
                asked.append(1)
                return real(model, wait) if len(asked) == 1 else False
            with mock.patch.object(r.turns, "acquire_exclusive", second if turn == "busy" else real):
                out = r.read(req(kinds=["product"], seconds=seconds))
            self.assertEqual(out["form"]["what"], "none_of_these")
            self.assertEqual((out["product"], out["product_ver"]), (None, plain))
            self.assertEqual((r._strikes, r._suspects, lm.checks), ({}, {}, []))
            self.assertTrue(r.turns.acquire_exclusive("example-model", 0))         # let go, whatever happened
            return out["product_why"]
        self.assertEqual(ask(RuntimeError("odd")), "call")
        self.assertEqual(ask("not the form"), "form")
        self.assertEqual(ask(dict(PRODUCT, main_kind="wall")), "form")
        self.assertEqual(ask({"form": PRODUCT, "_finish": "length"}), "form")
        self.assertEqual(ask(turn="busy"), "busy")

        class NoCopy(Helper):
            def __call__(h, args, **kw):
                if args[1] == "shrink":
                    raise subprocess.TimeoutExpired("helper", 1)
                return super().__call__(args, **kw)
        self.assertEqual(ask(run=NoCopy()), "shrink")
        clock = Clock()

        class Slow(Helper):
            def __call__(h, *a, **kw):
                clock.sleep(3)
                return super().__call__(*a, **kw)

        class SlowLM(SeeLM):
            def chat_full(m, *a, **kw):
                clock.sleep(3)
                return super().chat_full(*a, **kw)
        with mock.patch.object(see, "time", clock), mock.patch.object(reading, "time", clock):
            self.assertEqual(ask(run=Slow(), seconds=10.1), "time")                # gone with the copy
            self.assertEqual(ask(lm=SlowLM(NOWHERE), seconds=9), "time")           # gone with the first form


class PartTest(Home):
    def setUp(self):
        super().setUp()
        self.lm, self.run_ = SeeLM(), Helper([WRITTEN])
        self.hub = make_hub(self.lm, see={"mode": "on", "helper": "/bin/sh"})
        self.hub.pack = self.pack
        see.reader_of(self.hub)._run = self.run_

    def ask(self, body, access=SEE, user="wp_see"):
        return self.hub.dispatch({"op": "see_read", "user": user, "access": access, **body})

    def test_a_reading_through_the_hub(self):
        self.lm.replies = [dict(NOWHERE, words_seen=["Example Co"]), PRODUCT]
        r = self.ask(req(kinds=["sign", "product"]))
        self.assertTrue(r["ok"], r)
        self.assertEqual(set(r["data"]), {"form", "words_found", "reader_ver", "model", "ms", "product", "product_why", "product_ver"})
        self.assertEqual(r["data"]["words_found"], ["Example Co"])
        line = self.hub.audit.lines[-1]
        self.assertEqual((line["op"], line["caller"], line["ok"], line["bytes"]), ("see_read", "app:zml", True, len(JPEG)))
        self.assertEqual(set(line) - {"op", "user", "caller", "ok", "ms", "bytes", "vision_ms", "model_ms", "product_ms"}, set())
        everything = json.dumps(r) + json.dumps(self.hub.audit.lines)
        for secret in ("Placeholder", "555", "0142", "words_seen", url()[30:70]):
            self.assertNotIn(secret, everything)

    def test_what_was_not_asked_is_not_in_the_reply(self):
        self.lm.replies = [form()]
        r = self.ask(req())
        self.assertEqual(set(r["data"]), {"form", "words_found", "reader_ver", "model", "ms"})
        self.assertNotIn("product_ms", self.hub.audit.lines[-1])

    def test_every_refusal_has_its_code_and_its_sentence(self):
        said = {}
        for why in ("off", "not_ready", "bad", "too_big", "busy", "time", "unavailable", "vision", "model"):
            with mock.patch.object(see.reader_of(self.hub), "read", side_effect=Refused(why)):
                r = self.ask(req())
            self.assertEqual(r["error"]["code"], "see_" + why)
            said[r["error"]["message"]] = why
        self.assertEqual(len(said), 9)
        self.assertEqual(self.ask(req(kinds=["lawn"]))["error"]["code"], "see_bad")          # never bad_request

    def test_off_until_it_is_turned_on(self):
        lm = SeeLM(form())
        r = make_hub(lm).dispatch({"op": "see_read", "user": "u", "access": SEE, **req()})
        self.assertEqual((r["error"]["code"], lm.calls), ("see_off", []))

    def test_health_says_what_the_website_needs(self):
        r = self.hub.dispatch({"op": "health", "user": "wp_see", "access": SEE})
        self.assertEqual(set(r["data"]), {"status", "hub_version", "see"})
        self.assertEqual(r["data"]["see"], {"mode": "on", "model": "example-model", "vision": "ready", "trailer_match": "reference",
                                            "product": "on"})

    def test_its_block_opens_nothing_else_and_nothing_else_opens_it(self):
        self.lm.replies = [form()] * 5
        for access in ({"caller": "ui", "ops": ["see_read"], "scope": None, "kiosk": False, "money": True},
                       {"caller": "app:zml", "ops": ["see_read"], "scope": None, "kiosk": False}, dict(SEE, caller="app:zprep"),
                       dict(SEE, kiosk=True), block("app:zprep", "photos_only", "see_read"), block("app:zml", "see_only")):
            self.assertEqual(self.ask(req(), access)["error"]["code"], "forbidden", access)
        self.assertEqual(self.lm.calls, [])
        for op in STORE_OPS + ("note_read", "photo_read", "pv_scrub"):
            r = self.hub.dispatch({"op": op, "user": "wp_see", "access": SEE, "question": "x"})
            self.assertEqual(r["error"]["code"], "forbidden", op)
        self.assertEqual(acc.parse(SEE)["scope"], [])

    def test_so_many_a_minute(self):
        self.lm.replies = [form()] * 30
        codes = [self.ask(req()).get("error", {}).get("code") for _ in range(see.DEFAULTS["per_minute"] + 1)]
        self.assertEqual((codes[0], codes[-1]), (None, "rate_limited"))

    def test_a_photo_fits_in_its_envelope(self):
        self.assertGreater(parts.body_limits(self.hub.cfg)["see_read"], 2 * 1024 * 1024 * 16 / 9)


class SampleTest(unittest.TestCase):
    def test_the_made_up_pictures_are_plain(self):
        from zorderz_hub import see_cli, see_warm
        for name in ("check.jpg", "words.jpg", *see_cli.SAMPLES):
            data = (see.SAMPLES / name).read_bytes()
            self.assertTrue(see_cli.jpeg_as_is(data, 1024), name)              # nothing in it but the picture
            self.assertLess(len(data), 100_000, name)
        self.assertTrue(see_cli.jpeg_as_is(see_warm.WARM_JPEG, 512))
        self.assertNotEqual(see_warm.WARM_JPEG, see.PROBE_JPEG)
        self.assertEqual(sorted(p.name for p in Path(see.SAMPLES).iterdir()), sorted(["check.jpg", "words.jpg", *see_cli.SAMPLES]))


if __name__ == "__main__":
    unittest.main()
