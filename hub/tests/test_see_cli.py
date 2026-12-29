"""The photo reader's commands (see_cli.py), run end to end with a stand-in helper and model. They say names, sizes, choices and
counts, and never what was read on a photo."""
import argparse
import base64
import contextlib
import io
import json
import unittest
from pathlib import Path
from unittest import mock

import _env  # noqa: F401
from _see_fakes import JPEG, NOWHERE, PRODUCT, TRAILER, Clock, Helper, Home, SeeLM, copy_of, form, says

from zorderz_hub import __main__ as hub_main
from zorderz_hub import config, names, see, see_cli


def seg(marker, body):
    return bytes([0xFF, marker]) + (len(body) + 2).to_bytes(2, "big") + body


EXIF = seg(0xE1, b"Exif\x00\x00MM\x00*Sam Placeholder")
IPTC = seg(0xED, b"Photoshop 3.0\x00")


def jpeg(w=320, h=200, first=b"", scans=1, between=b"", end=b"\xff\xd9"):
    """A JPEG's blocks as a program writes them; `first`: blocks after its header, `between`: blocks between two scans."""
    out = b"\xff\xd8" + seg(0xE0, b"JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00") + first + seg(0xDB, bytes(65))
    out += seg(0xC2 if scans > 1 else 0xC0, b"\x08" + h.to_bytes(2, "big") + w.to_bytes(2, "big") + b"\x01\x01\x11\x00")
    for n in range(scans):
        out += (between if n else b"") + seg(0xC4, bytes(18)) + seg(0xDA, b"\x01\x01\x00\x00\x3f\x00") + b"\x12\xff\x00\x34\xff\xd0V"
    return out + end


class JpegTest(unittest.TestCase):
    def test_what_goes_in_as_it_is(self):
        for ok in (jpeg(), jpeg(512, 100), jpeg(100, 512), jpeg(scans=3), jpeg(first=b"\xff" + seg(0xDD, b"\x00\x04"))):
            self.assertTrue(see_cli.jpeg_as_is(ok, 512))
            self.assertFalse(see_cli.jpeg_metadata(ok))
        for why, no in {"too large": jpeg(513, 100), "camera's data": jpeg(first=EXIF), "an editor's": jpeg(first=IPTC),
                        "between two scans": jpeg(scans=3, between=EXIF), "a comment": jpeg(first=seg(0xFE, b"Sam")),
                        "a colour profile": jpeg(first=seg(0xE2, b"ICC_PROFILE\x00")), "cut short": jpeg(end=b""),
                        "more after its end": jpeg() + b"Sam", "a header of another kind": jpeg(first=seg(0xE0, b"JFXX\x00")),
                        "no size": jpeg(0, 100), "a png": b"\x89PNG", "nothing": b""}.items():
            self.assertFalse(see_cli.jpeg_as_is(no, 512), why)

    def test_a_cameras_data_is_seen_wherever_it_stands(self):
        stray = b"\xff\xd0\x00\x02"                                          # a restart marker where none belongs: the walk stops
        for data in (jpeg(first=EXIF), jpeg(first=IPTC), jpeg(scans=3, between=EXIF), jpeg(scans=2, between=IPTC),
                     jpeg(first=stray + EXIF), jpeg(first=stray + IPTC), jpeg() + EXIF):
            self.assertTrue(see_cli.jpeg_metadata(data))
        for data in (jpeg(first=stray), jpeg() + b"\x00", jpeg(end=b"")):
            self.assertFalse(see_cli.jpeg_metadata(data))

    def test_its_size(self):
        self.assertEqual(see_cli.jpeg_px(jpeg(400, 300)), (400, 300))
        self.assertIsNone(see_cli.jpeg_px(b"\xff\xd8\xff\xe0"))
        for name in see_cli.SAMPLES:
            w, h = see_cli.jpeg_px((see.SAMPLES / name).read_bytes())
            self.assertLessEqual(max(w, h), 1024)


class Commands(Home):
    """(No tests of its own.)"""

    def run_(self, *args, lm=None, run=None, **settings):
        """One command, as it is typed: (its exit code, what it printed)."""
        self.r = self.reader(lm or SeeLM(), run or Helper(), **settings)
        parser = argparse.ArgumentParser()
        see_cli.arguments(parser)
        out = io.StringIO()

        def reader(cfg, on=True):
            self.r.s["mode"] = "on" if on else self.r.s["mode"]
            return self.r
        with mock.patch.object(see_cli, "_reader", reader), contextlib.redirect_stdout(out):
            code = see_cli.run({"see": dict(self.r.s)}, parser.parse_args([str(a) for a in args]))
        return code, out.getvalue()


class StatusTest(Commands):
    def test_what_is_in_place(self):
        code, said = self.run_("status")
        self.assertEqual(code, 0)
        self.assertIn("photo reader on; model example-model; text reader ready.", said)
        self.assertIn("Trailers: big, small, told apart by a reference picture of each; NO picture of big, small, so every", said)
        self.assertIn("The product look (The planter look): kinds 2, questions 2; 0 of 2 example photos are in place, so it asks "
                      "without them", said)
        self.assertIn("Text reading: not warmed yet", said)
        self.references(), self.examples()
        code, said = self.run_("status")
        self.assertIn("told apart by a reference picture of each.", said)
        self.assertIn("all 2 example photos are in place", said)
        self.assertIn(self.r.source.look().ver(768, True), said)

    def test_what_is_not_there(self):
        (self.pack_dir / "catalog.yml").write_text("photo_look: {kinds: [{key: Window}]}\n")
        code, said = self.run_("status", mode="off", helper=str(self.d / "nowhere"))
        self.assertEqual(code, 1)
        self.assertIn("photo reader off; model example-model; text reader missing.", said)
        self.assertIn("Trailers: the pack describes none", said)
        self.assertIn("The product look: off", said)
        self.assertIn("left out: photo_look.kinds #1: its key must be", said)
        self.assertIn("not kept warm: the photo reader is off", said)
        self.assertIn("told apart by the pack's words", self.with_trailers("form"))

    def with_trailers(self, way):
        (self.pack_dir / "catalog.yml").write_text(self.look)
        return self.run_("status", trailer_match=way)[1]

    def test_from_the_hubs_own_settings(self):
        """As it is started by `python -m zorderz_hub see status`."""
        config.write_default()
        out = io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(io.StringIO()):
            code = hub_main.main(["see", "status"])
        self.assertEqual(code, 1)
        self.assertIn("photo reader off", out.getvalue())


class PictureTest(Commands):
    def place(self, name, data, *more, **kw):
        f = self.d / "Sam Placeholder's truck.jpg"
        f.write_bytes(data)
        return self.run_("picture", name, f, *more, **kw)

    def test_one_that_is_plain_and_small_goes_in_as_it_is(self):
        code, said = self.place("example-1", jpeg())
        f = names.HUB_HOME / "see" / "look" / "example-1.jpg"
        self.assertEqual((code, said, f.read_bytes()), (0, "example-1: in place, 320 x 200 px, 1 KB.\n", jpeg()))
        self.assertEqual((f.stat().st_mode & 0o777, f.parent.stat().st_mode & 0o777), (0o600, 0o700))
        self.assertEqual([p.name for p in f.parent.iterdir()], ["example-1.jpg"])

    def test_any_other_is_drawn_again(self):
        for name, data, px, where in (("big", jpeg(first=EXIF), 512, "reference/big/big.jpg"), ("small", jpeg(2000, 1000), 512,
                                      "reference/small-one/small-one.jpg"), ("example-2", b"a picture of another kind", 512,
                                                                             "look/example-2.jpg")):
            code, _said = self.place(name, data)
            self.assertEqual((code, (names.HUB_HOME / "see" / where).read_bytes()), (0, copy_of(data, px)), name)
        self.assertIsNotNone(see.reference_file(self.r.source.look().trailers[1]))

    def test_never_one_with_a_cameras_data(self):
        run = lambda args, **kw: says(json.dumps({"ok": True, "small": base64.b64encode(jpeg(first=EXIF)).decode()}))  # noqa: E731
        code, said = self.place("example-1", jpeg(first=EXIF), run=run)
        self.assertEqual((code, (names.HUB_HOME / "see" / "look" / "example-1.jpg").exists()), (1, False))
        self.assertIn("nothing was put in place", said)

    def test_never_one_the_text_readers_helper_cannot_read(self):
        code, said = self.place("example-1", jpeg(), run=Helper(bad=[jpeg()]))             # though it is plain and small enough
        self.assertEqual((code, (names.HUB_HOME / "see" / "look" / "example-1.jpg").exists()), (1, False))
        code, said = self.run_("picture", "example-1", self.d / "not here.jpg")
        self.assertEqual((code, "could not be read" in said), (1, True))

    def test_one_that_is_there_is_kept(self):
        mine = self.picture("reference", "big", "our own photo.jpg")
        code, said = self.place("big", jpeg())
        f = names.HUB_HOME / "see" / "reference" / "big" / "our own photo.jpg"
        self.assertEqual((code, f.read_bytes(), "is kept" in said), (0, mine, True))
        self.assertEqual(self.place("big", jpeg(), "--replace")[0], 0)
        self.assertEqual((f.read_bytes(), len(list(f.parent.iterdir()))), (jpeg(), 1))

    def test_a_name_the_pack_does_not_have(self):
        code, said = self.place("middle", jpeg())
        self.assertEqual((code, "it has: big, small, example-1, example-2" in said), (1, True))
        self.assertFalse((names.HUB_HOME / "see").exists())

    def test_without_the_text_reader(self):
        code, said = self.place("big", jpeg(), helper=str(self.d / "nowhere"))
        self.assertEqual((code, "The text reader is not ready (missing)." in said), (1, True))


class CheckTest(Commands):
    ANSWERS = {"sign-ours.jpg": form(), "sign-other.jpg": form(), "trailer.jpg": TRAILER,
               "notes-with-sizes.jpg": form("paperwork", "not_a_sign", "handwritten_notes", "yes"), "ordinary.jpg": NOWHERE}

    def readers(self, **wrong):
        """A helper and a model that read the five made-up pictures as they are, but for `wrong` ones."""
        shown = {copy_of((see.SAMPLES / n).read_bytes(), 512): n for n in see_cli.SAMPLES}
        ours = (see.SAMPLES / "sign-ours.jpg").read_bytes()

        class Reads(Helper):
            def __call__(h, args, input=None, **kw):
                h.lines = ["EXAMPLE CO"] if input == ours else ["SAMPLE REALTY", "Order for Alex"]
                return super().__call__(args, input=input, **kw)

        class LM(SeeLM):
            def chat_full(m, model, system, user, sampling, schema=None, timeout=None, **kw):
                data = base64.b64decode(user[-1]["image_url"]["url"].split(",", 1)[1])
                if schema and schema["name"] == "photo_look":
                    m.replies = [dict(PRODUCT, main_kind="none")]
                elif data in shown:
                    m.replies = [dict(self.ANSWERS, **wrong)[shown[data]]]
                elif schema is None:
                    m.replies = ["ok"]
                return super().chat_full(model, system, user, sampling, schema, timeout, **kw)
        return LM(), Reads()

    def test_the_made_up_pictures(self):
        lm, run = self.readers()
        code, said = self.run_("check", "--logs", self.d / "no logs", lm=lm, run=run, mode="off")      # also before it is on
        self.assertEqual(code, 0, said)
        self.assertIn("5 of 5 as expected; the same answer on both reads for 5 of 5.", said)
        self.assertIn("The product look, asked about a picture with none of your products in it: read none, ", said)
        self.assertIn("text reader passes, model passes", said)
        self.assertIn("there is no folder %s" % (self.d / "no logs"), said)
        self.assertEqual(len([c for c in lm.calls if c["schema"]["name"] == "photo_form"]), 10)
        for secret in ("EXAMPLE CO", "SAMPLE", "Alex"):                                # not even of the made-up ones
            self.assertNotIn(secret, said)

    def test_one_that_is_read_wrong(self):
        lm, run = self.readers(**{"sign-ours.jpg": NOWHERE})
        said = self.run_("check", "--logs", self.d / "no logs", lm=lm, run=run)[1]
        self.assertIn("4 of 5 as expected", said)
        self.assertEqual(said.count("<- not as expected"), 1)

    def test_a_check_that_fails_is_said(self):
        lm, run = self.readers()
        lm.healthy = False
        code, said = self.run_("check", "--logs", self.d / "no logs", lm=lm, run=run)
        self.assertEqual(code, 1)
        self.assertIn("text reader passes, model FAILS", said)
        self.assertIn("Leave the photo reader off on the website", said)
        code, said = self.run_("check", "--logs", self.d / "no logs", run=Helper(hangs=[
            (see.SAMPLES / n).read_bytes() for n in see_cli.SAMPLES], well=False))
        self.assertEqual((code, said.count("not read (unavailable)")), (1, 5))
        self.assertIn("text reader FAILS", said)

    def test_what_it_needs_first(self):
        code, said = self.run_("check", helper="")
        self.assertEqual(code, 1)
        self.assertRegex(said, "The text reader is not ready .(missing|not available)")
        lm = SeeLM()
        lm.caption_model = ""
        code, said = self.run_("check", lm=lm)
        self.assertEqual((code, "No model is set" in said), (1, True))

    def test_the_model_servers_log(self):
        logs = self.d / "logs" / "a month"
        logs.mkdir(parents=True)
        (logs / "old.log").write_text("from before\n")

        def verdict(write):
            class LM(SeeLM):
                def chat_full(m, model, system, user, *a, **kw):
                    write(user[0]["text"], user[1]["image_url"]["url"].split(",", 1)[1])
                    return {"text": "ok"}
            r, clock = self.reader(LM()), Clock()
            with mock.patch.object(see_cli, "time", clock):
                return see_cli.log_look(r, self.d / "logs", wait=5)
        self.assertIn("did not grow within 5 seconds", verdict(lambda text, b64: None))
        self.assertIn("holds neither", verdict(lambda text, b64: (logs / "old.log").write_text("from before\na request came\n")))
        self.assertIn("keeps the words of a request", verdict(lambda text, b64: (logs / "new.log").write_text(text)))
        for part in (lambda b: b, lambda b: b[:60], lambda b: b[len(b) // 2 - 9:len(b) // 2 + 300], lambda b: b[-300:],
                     lambda b: b.replace("/", "\\/")):
            (logs / "more.log").unlink(missing_ok=True)
            said = verdict(lambda text, b64, part=part: (logs / "more.log").write_text(part(b64)))
            self.assertTrue(said.startswith("THE LOG KEEPS PICTURES"), said)
        lm = SeeLM(RuntimeError("offline"))
        self.assertIn("did not answer", see_cli.log_look(self.reader(lm), self.d / "logs"))


class TryTest(Commands):
    def photos(self, **folders):
        root = self.d / "Sam Placeholder"
        for folder, n in folders.items():
            d = root / folder.replace("__", "-")
            d.mkdir(parents=True)
            for i in range(n):
                (d / ("555-0142 %s %d.jpg" % (folder, i))).write_bytes(JPEG + folder.encode() + bytes([i]))
        return root

    def test_counts_and_nothing_else(self):
        root = self.photos(yard_sign=2, trailer__big=1, kind__porch=2, trailer__neither=1, holiday=3)
        self.references()
        lm = SeeLM()

        def answer(model, system, user, sampling, schema=None, timeout=None, **kw):
            if schema["name"] == "which_trailer":
                got = {"which_trailer": "big"}
            elif schema["name"] == "photo_look":
                got = PRODUCT
            else:
                src = [c["input"] for c in run.calls if c["args"][0] == "shrink" and c["args"][1] == "1024"][-1]
                got = TRAILER if b"trailer" in src else NOWHERE if b"porch" in src else form()
                if "which_trailer" in schema["schema"]["required"]:
                    got = dict(got, which_trailer="small" if b"trailer" in src else "neither")
            return {"text": json.dumps(got), "finish": "stop"}
        lm.chat_full = answer
        run = Helper(["EXAMPLE CO 555-0142"])
        code, said = self.run_("try", root, lm=lm, run=run)
        self.assertEqual(code, 0, said)
        self.assertIn("6 photos, each read both ways; words that make one yours: Example Co, Example Supply", said)
        self.assertRegex(said, r"yard_sign +2 of +2 right; a word of yours read on 2; yard_sign 2")
        self.assertRegex(said, r"trailer-big +1 of +1 right")                               # with the reference pictures
        self.assertRegex(said, r"trailer-big +0 of +1 right; a word of yours read on 1; trailer-small 1")   # on the form
        self.assertRegex(said, r"kind-porch +2 of +2 right")
        self.assertIn("The same `what` both ways for 6 of 6.", said)
        kept = list((names.HUB_HOME / "see").glob("try-*.json"))
        self.assertEqual(len(kept), 1)
        for secret in ("Placeholder", "555-0142", "holiday"):
            self.assertNotIn(secret, said.replace(str(self.d), "") + kept[0].read_text())

    def test_the_words_may_be_named(self):
        root = self.photos(yard_sign=1)
        said = self.run_("try", root, "--words", "Another name", lm=SeeLM(form(), form()), run=Helper(["ANOTHER NAME"]),
                         trailer_match="reference")[1]
        self.assertIn("words that make one yours: Another name", said)
        self.assertIn("a word of yours read on 1", said)

    def test_what_cannot_be_read_is_counted(self):
        root = self.photos(paperwork=2)
        code, said = self.run_("try", root, lm=SeeLM(), run=Helper(answer='{"ok": false, "why": "picture"}'))
        self.assertEqual(code, 0)
        self.assertRegex(said, r"paperwork +0 of +2 right; a word of yours read on 0; none read; not read 2")

    def test_nothing_to_try(self):
        for folder in (self.photos(holiday=2), self.d / "nowhere"):
            code, said = self.run_("try", folder)
            self.assertEqual(code, 1)
            self.assertIn("yard_sign", said)
            self.assertIn("kind-porch", said)


class BuildTest(Commands):
    def test_on_macos(self):
        def tools(args, **kw):
            self.ran.append(args)
            if "-o" in args:
                Path(args[args.index("-o") + 1]).write_text("built")
            return says("")
        self.ran = []
        out = io.StringIO()
        with mock.patch.object(see.sys, "platform", "darwin"), mock.patch.object(see.shutil, "which", lambda x: "/usr/bin/" + x), \
                mock.patch.object(see.subprocess, "run", tools), contextlib.redirect_stdout(out):
            self.assertEqual(see_cli.run({}, argparse.Namespace(action="build")), 0)
            self.assertEqual(see.helper_state(see.settings({})), "ready")
        self.assertEqual([a[0] for a in self.ran], ["xcode-select", "/usr/bin/swiftc"])
        self.assertEqual(see.built_helper().stat().st_mode & 0o777, 0o700)

    def test_where_it_cannot_be(self):
        out = io.StringIO()
        with mock.patch.object(see.sys, "platform", "linux"), contextlib.redirect_stdout(out):
            self.assertEqual(see.build_helper(), 2)
        self.assertIn("see.helper", out.getvalue())
        failed = says("")
        failed.returncode, failed.stderr = 1, "error: line one\nline two"
        said = []
        with mock.patch.object(see.sys, "platform", "darwin"), mock.patch.object(see.shutil, "which", lambda x: "/usr/bin/" + x), \
                mock.patch.object(see.subprocess, "run", side_effect=[says(""), failed]):
            self.assertEqual(see.build_helper(said.append), 1)
        self.assertEqual(said[1:], ["   error: line one", "   line two"])
        self.assertFalse(see.built_helper().exists())


del Commands, Home                                                          # they hold no tests of their own


if __name__ == "__main__":
    unittest.main()
