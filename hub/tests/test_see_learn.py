"""`see learn` (see_learn.py): the match made from photos of the business's own, tried on them, and used only when it helps."""
import base64
import contextlib
import errno
import hashlib
import io
import json
import math
import os
import re
import stat
import threading
import unittest
from pathlib import Path
from unittest import mock

import numpy as np

import _env  # noqa: F401
import _match_fakes as F
from _match_fakes import DIM, Matched, answer, column, looks
from _see_fakes import NOWHERE, Helper, Home, SeeLM, copy_of, req, says, url
from test_photo_measure import boards, boxed
from zorderz_hub import see, see_cli, see_learn, see_match
from zorderz_hub import __main__ as hub_main
from zorderz_hub.photo_look import Look

import yaml


def look(text=F.LOOK):
    return Look(yaml.safe_load(text)["photo_look"])


class Folder(Home):
    """Photos sorted into folders, a picture tool that sees what is in them, and a model that names them as it is told."""
    look = F.LOOK
    EACH = {"planter": 12, "bench": 12, "fence": 9, "tall_fence": 3, "arbor": 2, "none": 12}

    def setUp(self):
        super().setUp()
        self.photos = self.d / "Sorted photos"
        self.files, self.kind, self.stands, self.grey, self.at = [], {}, {}, {}, {}
        for kind, n in self.EACH.items():
            for i in range(n):
                self.put(kind, "%s/Sam Placeholder %d.jpg" % (kind, i))
        self.noise = 0.25
        self.calls, self.fails, self.again, self.helper, self.unreadable = [], None, 0.0, Helper(), set()
        self.said = []
        self.first, self.second = (lambda kind: kind), (lambda kind: kind)           # what the model says at its first and second look

    def put(self, kind, name, data=None):
        n = len(self.files)
        data = data or b"\xff\xd8\xff\xe1" + b"a camera's own photo %d" % n
        f = self.photos / name
        f.parent.mkdir(parents=True, exist_ok=True)
        f.write_bytes(data)
        self.files.append(f)
        self.kind[n], self.stands[n] = kind, 0
        self.at.setdefault(data, n)
        for t in range(4):
            self.at[self.copy(n, t)] = n
        return n

    @staticmethod
    def copy(n, turned=0):
        """The tool's own copy of a photo."""
        return b"\xff\xd8\xff\xdb" + b"copy %d turned %d" % (n, turned)

    def numbers(self, n, turned):
        rng = np.random.default_rng(1000 + n)
        x = looks(self.kind[n], n % 40) + rng.normal(0, self.noise, DIM).astype(np.float32)[None, :]
        x[:, 116:120] = 0
        x[:, 116 + (self.stands[n] - turned) % 4] = 1.5                             # how it stands is in its numbers too
        return x

    def tool(self, args, input=None, capture_output=True, timeout=None):
        self.calls.append(args[1:])
        if self.fails:
            raise self.fails
        if input in self.unreadable:
            return says(b'{"ok": false, "why": "picture"}\n')
        if args[1:2] == ["--cut"]:
            return says(b'{"ok": true, "jpeg": %d}\n' % len(F.PIECE) + F.PIECE)
        n, came = self.at[input], int(input[-1:]) if input.startswith(b"\xff\xd8\xff\xdb") else 0
        t = int(args[2]) if len(args) > 1 else 0
        x = self.numbers(n, came + t) + self.again * (len(self.calls) % 7)
        head, _nl, body = answer(x, self.grey.get(n), None, self.copy(n, (came + t) % 4) if len(args) > 1 else b"").partition(b"\n")
        if not t:
            ways = b"".join(self.numbers(n, came + k)[0].astype("<f4").tobytes() for k in (1, 2, 3))
            at = 22 * DIM * 4
            head, body = head.replace(b'"turns": 0', b'"turns": 3'), body[:at] + ways + body[at:]
        return says(head + b"\n" + body)

    def ask(self, model, system, user, sampling, schema=None, timeout=None, **kw):
        self.asked.append(user)
        if isinstance(user, str):
            return {"text": "ok", "finish": "stop"}
        n = self.shown[user[-1]["image_url"]["url"]] if user[-1]["image_url"]["url"] != F.PIECE_URL else None
        if set(schema["schema"]["properties"]) == {"bbox_2d"}:
            return {"text": json.dumps(self.boxes(n)), "finish": "stop"}
        way = self.second if "one of two things" in user[0]["text"] else self.first
        kind = way(self.kind[n])
        got = dict(main_kind=kind, kinds_seen=[], count=0 if kind == "none" else 1, state="painted", made_of="none")
        return {"text": json.dumps(got), "finish": "stop"}

    def run_(self, *args, **settings):
        self.lm = SeeLM()
        self.lm.chat_full, self.asked = self.ask, []
        self.shown = {url(copy_of(self.copy(n, t), 768)): n for n in range(len(self.files)) for t in range(4)}
        r = self.reader(self.lm, self.helper, **{"mode": "off", "match_helper": "/bin/sh", **settings})
        r._match_run, r.s["mode"] = self.tool, "on"
        self.r, out = r, io.StringIO()
        import argparse
        parser = argparse.ArgumentParser()
        see_cli.arguments(parser)
        with contextlib.redirect_stdout(out), mock.patch.object(see_cli, "_reader", lambda cfg, on=True: r):
            code = see_cli.run({"see": {"mode": "on", **settings}}, parser.parse_args(["learn", *[str(a) for a in args]]))
        return code, re.sub(r"\s+", " ", out.getvalue())

    @staticmethod
    def kept():
        """What stands in the reader's folder, but for the empty file that keeps two runs apart."""
        return sorted(p.name for p in see.home().iterdir() if p.name != "match.lock") if see.home().exists() else []

    def state(self):
        return see_match.Matcher(see.home(), "/bin/sh").state(self.r.source.look())

    def learned(self):
        return see_match.Matcher(see.home(), "/bin/sh").learned()

    def not_used(self, got, *words):
        code, said = got
        self.assertEqual((code, self.state()), (1, "none"), said)
        self.assertEqual(self.kept(), [])                                                       # nothing left behind
        for w in words:
            self.assertIn(w, said)


class CommandTest(Folder):
    def test_all_goes_well(self):
        code, said = self.run_(self.photos)
        self.assertEqual((code, self.state()), (0, "ready"), said)
        self.assertIn("arbor: 2 photos. At least 8 are needed, so it is left to the model alone.", said)
        self.assertIn("Tried on 24 of your photos, none helped by a photo of the same place: 24 named right with the match, 24 without.", said)
        self.assertIn("The match is ready. It is in use from the next photo on.", said)
        self.assertNotIn("Placeholder", said)                                                   # no name of a photo
        got = self.learned()
        self.assertEqual((got.columns, got.like), (["planter", "bench", "fence", "none"], {"tall_fence": "fence"}))
        self.assertEqual({k: got.kinds.count(k) for k in set(got.kinds)}, {"planter": 12, "bench": 12, "fence": 9, "tall_fence": 3, "none": 12})
        folder = see.home() / "match"
        self.assertEqual([p.name for p in sorted(folder.iterdir())], ["checked.json", "learned.npz", "photos"])
        self.assertEqual(self.kept(), ["match"])
        self.assertEqual({p.stem for p in (folder / "photos").iterdir()}, set(got.ids))          # no copy of the two arbors
        self.assertEqual({stat.S_IMODE(p.stat().st_mode) for p in (folder, folder / "photos")}, {0o700})
        self.assertEqual({stat.S_IMODE(p.stat().st_mode) for p in folder.rglob("*") if p.is_file()}, {0o600})
        self.assertEqual((see.home() / "match" / "photos" / (got.ids[0] + ".jpg")).read_bytes(),
                         copy_of(self.copy(next(n for n, f in enumerate(self.files) if hashlib.sha1(f.read_bytes()).hexdigest()[:16] == got.ids[0])), 320))

    def test_numbers_and_labels_only(self):
        self.put("planter", "planter/12 Example Street/IMG 1.jpg")
        self.assertEqual(self.run_(self.photos)[0], 0)
        with np.load(see.home() / "match" / "learned.npz", allow_pickle=False) as f:
            words = {k: sorted({str(x) for x in f[k].ravel()}) for k in f.files if f[k].dtype.kind not in "fiu"}
        self.assertEqual({k: v for k, v in words.items() if k != "ids"},
                         {"kinds": ["bench", "fence", "none", "planter", "tall_fence"], "answers": [""], "columns": ["bench", "fence", "none", "planter"],
                          "aside": [], "like": ["fence", "tall_fence"], "parts": []})
        self.assertTrue(all(re.match(r"^[0-9a-f]{16}\Z", i) for i in words["ids"]))
        kept = b"".join(p.read_bytes() for p in (see.home() / "match").rglob("*") if p.is_file()) + b" ".join(
            str(p).encode() for p in (see.home() / "match").rglob("*"))
        for name in (b"Placeholder", b"Example Street", b"Sorted photos", b"IMG"):
            self.assertNotIn(name, kept)
        self.assertEqual(sorted(json.loads((see.home() / "match" / "checked.json").read_text())),
                         ["learned", "photos", "right", "tool", "tried", "when", "without"])

    def test_then_photos_are_read_with_it(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        n = self.put("bench", "../new/one.jpg")
        lm = SeeLM(NOWHERE, dict(main_kind="planter", kinds_seen=["planter"], count=1, state="painted", made_of="none"),
                   dict(main_kind="bench", kinds_seen=["bench"], count=1, state="painted", made_of="none"))
        r = self.reader(lm, match_helper="/bin/sh")
        r._match_run = self.tool
        got = r.read(req(image=url(self.files[n].read_bytes()), kinds=["product"]))
        self.assertEqual((got["product"]["main_kind"], len(lm.calls)), ("bench", 3))
        self.assertTrue(got["product_ver"].endswith("+" + see_match.Matcher(see.home(), "/bin/sh").ver()))

    def test_it_helps(self):
        """A model that takes every bench for a planter, until it is shown both."""
        self.first = lambda kind: "planter" if kind == "bench" else kind
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        with_, without = (int(x) for x in re.search(r"(\d+) named right with the match, (\d+) without", said).groups())
        self.assertEqual(with_, 24)
        self.assertLess(without, 24)
        checked = see_match.Matcher(see.home(), "/bin/sh").tried()
        self.assertEqual(checked, (24, with_, without))

    def test_none_of_the_photos_own_place_is_shown_and_its_scores_never_saw_it(self):
        self.first = lambda kind: "planter" if kind == "bench" else kind
        for i in range(12):                                                                     # four visits, three photos each
            self.files[12 + i].rename(self._under(self.files[12 + i], "visit %d" % (i % 4)))
        self.assertEqual(self.run_(self.photos)[0], 0)
        got = self.learned()
        bench = [int(p) for p, k in zip(got.place, got.kinds) if k == "bench"]
        self.assertEqual(sorted(bench.count(p) for p in set(bench)), [3, 3, 3, 3])
        copies = {url((see.home() / "match" / "photos" / (i + ".jpg")).read_bytes()): n for n, i in enumerate(got.ids)}
        mine = {got.ids[i]: int(got.place[i]) for i in range(len(got.ids))}
        looked = 0
        for user in self.asked:
            if isinstance(user, list) and "one of two things" in user[0]["text"]:
                n = self.shown[user[-1]["image_url"]["url"]]
                own = next(mine[i] for i in got.ids if i == hashlib.sha1(b"\xff\xd8\xff\xe1" + b"a camera's own photo %d" % n).hexdigest()[:16])
                others = {int(got.place[copies[x["image_url"]["url"]]]) for x in user[:-1] if x["type"] == "image_url"}
                self.assertNotIn(own, others)
                looked += 1
        self.assertGreater(looked, 3)

    @staticmethod
    def _under(f, name):
        (f.parent / name).mkdir(exist_ok=True)
        return f.parent / name / f.name

    def test_worse_than_without_it_and_it_is_not_used(self):
        """Photos sorted at random, and a second look that goes by them: the model alone does better."""
        self.noise = 3.0
        self.second = lambda kind: "planter" if kind == "bench" else "bench"
        self.not_used(self.run_(self.photos), "With the match fewer were named right, so it is not used.")

    def test_one_that_is_in_use_stays_when_the_new_one_does_not_go_well(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        was = {p: p.read_bytes() for p in (see.home() / "match").rglob("*") if p.is_file()}
        self.noise = 3.0
        self.second = lambda kind: "planter" if kind == "bench" else "bench"
        code, said = self.run_(self.photos)
        self.assertEqual((code, self.state()), (1, "ready"))
        self.assertIn("The match that was there before stays in use.", said)
        self.assertEqual({p: p.read_bytes() for p in see.home().rglob("*") if p.is_file() and p.name != "match.lock"}, was)

    def test_stopped_halfway(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        self.fails, n = KeyboardInterrupt(), len(self.calls)
        code, said = self.run_(self.photos)                                                     # Ctrl-C: a sentence, no traceback
        self.assertEqual((code, self.state(), self.kept()), (130, "ready", ["match"]))
        self.assertIn("Stopped.", said)
        self.assertIn("stays in use", said)
        self.assertLessEqual(len(self.calls) - n, see_learn.AT_ONCE)                            # and at once: only those that were being read

    def test_the_computer_was_switched_off_as_the_new_one_was_put_in_place(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        (see.home() / "match").rename(see.home() / "match-old")
        self.fails = OSError("no")
        self.assertEqual((self.run_(self.photos)[0], self.state()), (1, "ready"))                # the one that worked is back

    def test_how_it_stands_when_it_is_ready(self):
        """Never "in use" while the hub's settings say otherwise."""
        code, said = self.run_(self.photos, match="off")
        self.assertEqual(code, 0, said)
        self.assertNotIn("in use", said)
        self.assertIn("The match is ready. It is switched off in the hub's settings (see.match)", said)
        self.noise, self.second = 3.0, (lambda kind: "planter" if kind == "bench" else "bench")
        code, said = self.run_(self.photos, match="off")
        self.assertEqual(code, 1)
        self.assertNotIn("in use", said)
        self.assertIn("The match that was there before is kept. It is switched off", said)
        self.noise, self.second = 0.25, (lambda kind: kind)
        with mock.patch.object(see_learn, "_reader_on", lambda cfg: False):
            code, said = self.run_(self.photos)
        self.assertEqual((code, "in use" in said), (0, False))
        self.assertIn("The match is ready. The photo reader is off (see.mode)", said)

    def test_two_runs_at_once(self):
        """The second one says so and touches nothing; so does --forget."""
        self.assertEqual(self.run_(self.photos)[0], 0)
        real, seen, gate = self.tool, [], threading.RLock()

        def tool(args, **kw):
            with gate:                                                                          # several helpers call this at once: one of them alone
                if not seen and (see.home() / "match-new").exists():                            # starts the second run, and the others wait for it, or
                    r, lm, asked, shown = self.r, self.lm, self.asked, self.shown               # what it prints would be caught by the wrong one
                    seen[:] = [None]
                    seen[:] = [self.run_(self.photos), self.run_("--forget"), self.leftovers()]
                    self.r, self.lm, self.asked, self.shown = r, lm, asked, shown
            return real(args, **kw)
        self.tool = tool
        self.assertEqual(self.run_(self.photos)[0], 0)
        for code, said in seen[:2]:
            self.assertEqual((code, "`see learn` is running already" in said), (1, True), said)
        self.assertIn("`see learn` is running now.", seen[2])
        self.assertEqual((self.state(), self.kept()), ("ready", ["match"]))

    def leftovers(self):
        out = io.StringIO()
        with contextlib.redirect_stdout(out), mock.patch.object(see_cli, "_reader", lambda cfg, on=True: self.reader(self.lm, self.helper, match_helper="/bin/sh")):
            see_cli.status({})
        return re.sub(r"\s+", " ", out.getvalue())

    def killed(self):
        """What a run leaves whose window was closed."""
        d = see.home() / "match-new" / "photos"
        d.mkdir(parents=True)
        for n in range(3):
            (d / ("%016x.jpg" % n)).write_bytes(b"\xff\xd8\xff a small copy")

    def test_what_a_killed_run_left_behind(self):
        """Small copies of the business's photos are named by `see status`, and gone at the next start of the hub or the next command."""
        self.assertEqual(self.run_(self.photos)[0], 0)
        self.assertNotIn("halfway", self.leftovers())
        self.killed()
        self.assertIn("stopped halfway and left 3 small copies of your photos behind", self.leftovers())
        self.assertEqual(self.kept(), ["match", "match-new"])                                   # status only says so
        see._start(mock.Mock(cfg={}, pack=self.pack, once=lambda _name, make: self.r)).stop()
        self.assertEqual(self.kept(), ["match"])
        for args in (["check"], ["try", str(self.d / "nowhere")], ["build"]):
            self.killed()
            import argparse
            parser = argparse.ArgumentParser()
            see_cli.arguments(parser)
            with contextlib.redirect_stdout(io.StringIO()), mock.patch.object(see_cli, "_reader", lambda cfg, on=True: self.r):
                see_cli.run({}, parser.parse_args(args))
            self.assertEqual(self.kept(), ["match"], args)
        self.killed()
        self.assertEqual((self.run_(self.photos)[0], self.kept()), (0, ["match"]))
        self.killed()
        self.assertEqual((self.run_("--forget")[0], self.kept()), (0, []))

    def test_a_run_that_goes_on_is_never_taken_for_one_that_was_killed(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        real, seen = self.tool, []

        def tool(args, **kw):
            if not seen and (see.home() / "match-new" / "photos").exists():
                seen.append(True)
                see_learn.tidy()                                                                # the hub is started meanwhile
            return real(args, **kw)
        self.tool = tool
        self.assertEqual(self.run_(self.photos)[0], 0)
        self.assertTrue(seen)

    def test_the_disk_is_full(self):
        """At a small copy, and at what was learned: a sentence, and the match that was there stays."""
        self.assertEqual(self.run_(self.photos)[0], 0)
        was, real, n = see_match.Matcher(see.home(), "/bin/sh").ver(), os.open, [0]

        def opening(path, flags, *a, **kw):
            n[0] += flags & os.O_CREAT and str(path).endswith(".jpg") and 1
            if n[0] > 5 and str(path).endswith(".jpg"):
                raise OSError(errno.ENOSPC, "No space left on device")
            return real(path, flags, *a, **kw)
        for broken in (mock.patch.object(see_learn.os, "open", opening),
                       mock.patch.object(np, "savez_compressed", side_effect=OSError(errno.ENOSPC, "No space left on device"))):
            with broken:
                code, said = self.run_(self.photos)
            self.assertEqual((code, self.kept(), see_match.Matcher(see.home(), "/bin/sh").ver()), (1, ["match"], was), said)
            self.assertIn("There is no room left on this computer's disk", said)
            self.assertNotIn("could not be read", said)
        def no_room(path, *a, **kw):
            if str(path).endswith("match.lock"):
                raise OSError(errno.ENOSPC, "No space left on device")
            return real(path, *a, **kw)
        with mock.patch.object(see_learn.os, "open", no_room):
            self.assertEqual(self.run_("--forget")[0], 0)                                        # which makes room, also without room for its lock
        self.assertEqual(self.kept(), [])
        with mock.patch.object(np, "savez_compressed", side_effect=OSError(errno.EIO, "Input/output error")):
            code, said = self.run_(self.photos)
        self.assertEqual((code, "could not be read or written (Input/output error)" in said), (1, True), said)

    def test_a_match_that_is_kept_elsewhere(self):
        """see/match may be a link to another disk: what is thrown away is thrown away there, and nothing else is."""
        for again in (False, True):
            self.assertEqual(self.run_(self.photos)[0], 0)
            there = self.d / "another disk"
            (see.home() / "match").rename(there)
            (see.home() / "match").symlink_to(there)
            (there / "a letter.txt").write_text("not the match's")
            self.assertEqual(self.state(), "ready")
            self.assertEqual(self.run_(*([self.photos] if again else ["--forget"]))[0], 0)
            self.assertEqual([p.name for p in there.iterdir()], ["a letter.txt"])
            self.assertEqual((self.state(), self.kept()), (("ready", ["match"]) if again else ("none", [])))
            (there / "a letter.txt").unlink()
            there.rmdir()

    def test_folders_that_are_links(self):
        """A kind's own folder, or a place in it. One that leads back to where it is brings nothing new."""
        far = self.d / "elsewhere"
        far.mkdir()
        (self.photos / "bench").rename(far / "bench")
        (self.photos / "bench").symlink_to(far / "bench")
        for i in range(3):
            n = self.put("planter", "../elsewhere/older/more %d.jpg" % i)
        (self.photos / "planter" / "older").symlink_to(far / "older")
        (self.photos / "planter" / "round and round").symlink_to(self.photos)
        (self.photos / "fence" / "itself").symlink_to(self.photos / "fence")
        (self.photos / "fence" / "gone").symlink_to(far / "gone")
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        got = self.learned()
        self.assertEqual({k: got.kinds.count(k) for k in ("planter", "bench", "fence")}, {"planter": 15, "bench": 12, "fence": 9})
        self.assertNotIn("under two kinds", said)
        older = [int(p) for p, i in zip(got.place, got.ids) if i == hashlib.sha1(self.files[n].read_bytes()).hexdigest()[:16]]
        self.assertEqual(got.place.tolist().count(older[0]), 3)                                 # one place, as any folder inside a kind's is

    def test_more_photos_than_it_learns_from(self):
        with mock.patch.object(see_learn, "PHOTOS_MOST", 40):
            code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("48 photos are more than it learns from (40). As many of each kind as fit are used, and 9 are left out.", said)
        self.assertEqual(len(self.learned().ids), 39)

    def test_the_model_does_not_answer(self):
        real = self.ask
        self.ask = lambda *a, **kw: (_ for _ in ()).throw(RuntimeError("offline"))
        self.not_used(self.run_(self.photos), "The model does not answer")
        self.assertEqual(self.calls, [])                                                        # said before the long work, not after it
        self.ask = lambda model, system, user, *a, **kw: real(model, system, user, *a, **kw) if isinstance(user, str) else 1 / 0
        self.not_used(self.run_(self.photos), "The model did not answer")

    def test_other_numbers_the_second_time(self):
        self.again = 0.5
        self.not_used(self.run_(self.photos), "read the same photo as other numbers the second time")

    def test_too_few_photos(self):
        for f in self.files[8:]:
            f.unlink()
        self.not_used(self.run_(self.photos), "at least two kinds are needed", "planter, bench, fence, tall_fence, arbor, other, none")
        self.not_used(self.run_(self.d / "nowhere"), "There is no such folder.")
        code, said = self.run_()
        self.assertEqual((code, "Name the folder" in said), (1, True))
        with mock.patch.object(see_learn, "from_folders", side_effect=PermissionError):
            self.not_used(self.run_(self.photos), "Privacy & Security")

    def test_no_copy_stays_of_a_photo_that_is_not_learned_from(self):
        """Most photos of a kind can't be read, so the few that can teach nothing."""
        for n, k in self.kind.items():
            if k in ("fence", "tall_fence") and n % 3:
                self.unreadable.add(self.files[n].read_bytes())
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("8 could not be read.", said)
        got = self.learned()
        self.assertEqual(got.columns, ["planter", "bench", "none"])
        self.assertEqual({p.stem for p in (see.home() / "match" / "photos").iterdir()}, set(got.ids))

    def test_all_of_one_place(self):
        for f in list(self.files):
            f.rename(self._under(f, "one house"))
        self.not_used(self.run_(self.photos), "All of these photos seem to be of one place")

    def test_no_photos_of_none(self):
        for f in self.files:
            if f.parent.name == "none":
                f.unlink()
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("the match will never say that there is nothing", said)
        self.assertEqual(self.learned().columns, ["planter", "bench", "fence"])

    def test_where_there_is_no_picture_tool(self):
        with mock.patch.object(see_match.sys, "platform", "linux"):
            self.not_used(self.run_(self.photos, match_helper=""), "part of macOS 14 and later", "see.match_helper")
        self.not_used(self.run_(self.photos, match_helper="/no/such/program"), "is not there")

    def test_built_on_a_mac(self):
        ran = []

        def tools(args, **kw):
            ran.append(args)
            if "-o" in args:
                Path(args[args.index("-o") + 1]).write_text("built")
            return says("")
        with mock.patch.object(see.sys, "platform", "darwin"), mock.patch.object(see.shutil, "which", lambda x: "/usr/bin/" + x), \
                mock.patch.object(see.subprocess, "run", tools):
            code, said = self.run_(self.photos, match_helper="")
            self.assertEqual((code, see_match.Matcher(see.home()).state(self.r.source.look())), (0, "ready"), said)
        self.assertTrue(ran[1][-1].endswith("see_prints.swift"))
        self.assertIn("Built the match's picture tool", said)
        failed = says("")
        failed.returncode, failed.stderr = 1, "error: only available in macOS 14 or newer"
        see_match.Matcher(see.home()).tool().unlink()
        with mock.patch.object(see.sys, "platform", "darwin"), mock.patch.object(see.shutil, "which", lambda x: "/usr/bin/" + x), \
                mock.patch.object(see.subprocess, "run", side_effect=[says(""), failed]):
            code, said = self.run_(self.photos, match_helper="")
        self.assertEqual((code, "only available in macOS 14" in said, "It needs macOS 14" in said), (1, True, True))

    def test_the_pack_names_no_products(self):
        (self.pack_dir / "catalog.yml").write_text("photo_look: {trailers: [{key: big}]}\n")
        self.not_used(self.run_(self.photos), "names no kinds")

    def test_thrown_away(self):
        self.assertEqual(self.run_(self.photos)[0], 0)
        code, said = self.run_("--forget")
        self.assertEqual((code, self.state(), self.kept()), (0, "none", []))
        self.assertIn("thrown away", said)
        self.assertIn("There is no match here.", self.run_("--forget")[1])
        self.assertTrue(self.files[0].exists())                                                 # never a photo of the business's own folder

    def test_what_cannot_be_used_is_said_by_number(self):
        self.put("planter", "kind-bench/again.jpg", self.files[0].read_bytes())                    # a photo under two kinds
        self.put("bench", "Garden bench/more.jpg")                                               # by its label
        self.put("planter", "Jordan's deck/x.jpg")
        (self.photos / "planter" / "empty.jpg").write_bytes(b"")
        (self.photos / "planter" / "notes.txt").write_text("no photo")
        (self.photos / "planter" / "._x.jpg").write_bytes(b"\x00")
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("1 folder is left out: no kind of the pack is called that.", said)
        self.assertIn("1 photo stands under two kinds and teaches nothing.", said)
        self.assertIn("1 file could not be read", said)
        self.assertNotIn("Jordan", said)
        self.assertEqual((self.learned().kinds.count("planter"), self.learned().kinds.count("bench")), (11, 13))

    def test_a_copy_with_a_cameras_data_is_never_kept(self):
        from test_see_cli import EXIF, jpeg                                                      # a JPEG's blocks, made by hand
        whole = jpeg(first=EXIF)
        self.helper = Helper(answer=json.dumps({"ok": True, "lines": [], "small": base64.b64encode(whole).decode()}))
        self.not_used(self.run_(self.photos), "could not read any of them")


class UprightTest(Folder):
    def test_those_that_stand_wrong_are_put_upright_first(self):
        self.stands.update({3: 2, 20: 1})
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("2 of your photos seem to stand on the side or upside down, and are put upright here.", said)
        self.assertIn("of your photos turned on purpose 100% were put right, and 0.0% of those that stood right were turned", said)
        kept = {p.stem: p.read_bytes() for p in (see.home() / "match" / "photos").iterdir()}
        for n, t in ((3, 2), (20, 1), (5, 0)):
            self.assertEqual(kept[hashlib.sha1(self.files[n].read_bytes()).hexdigest()[:16]], copy_of(self.copy(n, t), 320))
        m = see_match.Matcher(see.home(), "/bin/sh", self.tool)
        self.assertEqual([m.match(self.files[n].read_bytes(), 5).turn for n in (3, 20, 5)], [2, 1, 0])

    def test_when_it_cannot_be_told_no_photo_is_turned(self):
        rng = np.random.default_rng(1)
        self.stands.update({n: int(rng.integers(0, 4)) for n in self.stands})
        code, said = self.run_(self.photos)
        self.assertEqual(code, 0, said)
        self.assertIn("so no photo is turned", said)
        m = see_match.Matcher(see.home(), "/bin/sh", self.tool)
        self.assertEqual({m.match(f.read_bytes(), 5).turn for f in self.files[:10]}, {0})


class Listed(Folder):
    """The same photos in a copy of the uploads folder, and the list a business has for the Media app beside it."""

    def setUp(self):
        super().setUp()
        self.uploads = self.d / "uploads"
        rows = ["photo;Kind;Count;Painted;made_of;size;place"]
        for n, f in enumerate(self.files):
            rel = "2026/%02d/Sam-Placeholder-%d.jpg" % (n % 12 + 1, n)
            (self.uploads / rel).parent.mkdir(parents=True, exist_ok=True)
            f.rename(self.uploads / rel)
            self.files[n] = self.uploads / rel
            name = [rel, "https://example.com/wp-content/uploads/" + rel, hashlib.sha1(rel.encode()).hexdigest()[:12]][n % 3]
            rows.append("%s;%s;1;%s;;%s;%s" % (name, {"planter": "Planter box", "none": "None of them"}.get(self.kind[n], self.kind[n]),
                                               "All over" if n % 2 else "", "60 x 120" if self.kind[n] == "planter" else "", "visit %d" % (n // 2)))
        rows += ["2026/01/gone.jpg;planter;;;;;", "2026/01/Sam-Placeholder-1.jpg;Off;;;;;", "2026/01/Sam-Placeholder-0.jpg;shed;;;;;", ";;;;;;"]
        self.list = self.d / "names.csv"
        self.list.write_text("\ufeff" + "\r\n".join(rows) + "\r\n", encoding="utf-8")


class ListTest(Listed):
    def test_read_as_media_reads_it(self):
        photos, no_kind, no_photo = see_learn.from_list(look(), self.uploads, self.list)
        self.assertEqual((len(photos), no_kind, no_photo), (len(self.files), 1, 1))
        for n, p in enumerate(photos):
            self.assertEqual((p.path, p.kind, p.place), (self.files[n], self.kind[n], "visit %d" % (n // 2)))
            self.assertEqual(p.answers, "state=painted" if n % 2 and p.kind != "none" else "")
            self.assertEqual((p.size, p.no_size), ("60x120cm" if p.kind == "planter" else "", ""))

    def test_every_way_of_writing_a_size(self):
        """As the Media app takes them; what is not used is said, each kind of it by number."""
        ways = ["60x120", "60 x 120 cm", "600 x 1200 mm", '23 5/8" x 47 1/4"', "120h x 60w", "60 round", "60x91", "tall", "\u00d8 60 cm", "60 x 120 ft"]
        head, *rows = self.list.read_text(encoding="utf-8-sig").splitlines()
        self.list.write_text("\n".join([head] + ["%s;%s;1;;;%s;" % (r.split(";")[0], r.split(";")[1], '"%s"' % ways[i].replace('"', '""') if i < len(ways) else "")
                                               for i, r in enumerate(rows[:-3])]), encoding="utf-8")
        photos, *_n = see_learn.from_list(look(), self.uploads, self.list)
        self.assertEqual([(p.size, p.no_size) for p in photos[:10]],
                         [("60x120cm", "")] * 5 + [("", "round"), ("60x91cm", ""), ("", "unread"), ("", "round"), ("", "unread")])
        code, said = self.run_(self.uploads, "--list", self.list)
        self.assertEqual(code, 0, said)
        self.assertIn("The list's sizes are not used: the pack does not say how things are measured (photo_look.measure).", said)
        (self.pack_dir / "catalog.yml").write_text(F.LOOK + F.MEASURE)
        self.boxes = lambda n: {"bbox_2d": [100, 100, 500, 500]}
        code, said = self.run_(self.uploads, "--list", self.list)
        self.assertEqual(code, 0, said)
        self.assertIn("Of the list's sizes 2 can't be read (one is written like 60 x 90, 60 x 90 cm, or 12 1/2 x 24 in), 2 are round ones, which are "
                      "not measured, and 1 is none of the pack's sizes of that kind (photo_look.kinds, sizes). They are not used.", said)

    def test_the_fingerprint_is_medias(self):
        """ZML_Photo_Names::key_of and keys_of: the first 12 letters of the SHA-1 of the path inside uploads."""
        self.assertEqual(see_learn._listed("2026/03/planter.jpg"), hashlib.sha1(b"2026/03/planter.jpg").hexdigest()[:12])
        self.assertIn(see_learn._listed("2026/03/planter.jpg"), see_learn._prints_of("2026/03/planter-scaled.jpg"))
        for same in ("/wp-content/uploads/2026/03/planter.jpg", "https://example.com/wp-content/uploads/sites/2/2026/03/planter.jpg", " 2026\\03\\planter.jpg"):
            self.assertEqual(see_learn._listed(same), see_learn._listed("2026/03/planter.jpg"))
        self.assertEqual((see_learn._listed("ABCDEF0123456789"), see_learn._listed(""), see_learn._listed("no photo")), ("abcdef012345", "", ""))

    def test_learned_from_it(self):
        code, said = self.run_(self.uploads, "--list", self.list, "--try", 8)
        self.assertEqual(code, 0, said)
        self.assertIn("1 line of the list name no kind of the pack.", said)
        self.assertIn("Tried on 8 of your photos", said)
        got = self.learned()
        self.assertEqual({a for a in got.answers}, {"", "state=painted"})
        self.assertEqual(len(set(got.place.tolist())), len(self.files) // 2 - 1)                 # two by two; the arbors are left out

    def test_a_list_that_is_none(self):
        for text in ("", "a,b\n1,2\n", "photo,count\nx.jpg,1\n"):
            self.list.write_text(text)
            self.not_used(self.run_(self.uploads, "--list", self.list), "first line has to name its columns")
        self.list.write_bytes(b"\xff\xfe\x00")
        self.not_used(self.run_(self.uploads, "--list", self.list), "CSV file in UTF-8")


class PartsTest(Listed):
    """With `measure` in the pack: the model is asked where the thing is, and what its shape and parts say is learned."""
    look = F.LOOK + F.MEASURE
    EACH = {"planter": 14, "fence": 10, "none": 10}

    def setUp(self):
        super().setUp()
        self.wrong = 1.0
        for n, k in self.kind.items():
            if k != "none":
                self.grey[n], box = boards(8 if k == "planter" else 4, wide=150 if k == "planter" else 260, top=100, pitch=20.0 + n % 5, seed=n, size=(512, 512))
                self.box = getattr(self, "box", {})
                self.box[n] = box

    def boxes(self, n):
        if n is None:                                                                           # the piece of the photo asked about last
            return boxed(self.box[self.last], True)
        self.last = n
        x1, y1, x2, y2 = self.box[n]
        return boxed((x1, y1, x2, y1 + (y2 - y1) * self.wrong))

    def test_learned_from_it(self):
        code, said = self.run_(self.uploads, "--list", self.list)
        self.assertEqual(code, 0, said)
        got = self.learned()
        self.assertEqual((got.parts_kinds, got.sizes_ok), (["planter", "fence"], True))
        self.assertIn("Sizes: of 14 that are known 14 were right, 0 wrong, and 0 not said.", said)
        fits = got.parts(0.6, (8.1, 1.0))
        self.assertGreater(fits["planter"], fits["fence"] + 1)
        fits = got.parts(2.5, (4.1, 1.0))
        self.assertGreater(fits["fence"], fits["planter"] + 1)
        self.assertLess(abs(got.box_off[0]), 0.02)                                              # this model's boxes are exact

    def test_one_that_stands_wrong_is_measured_upright(self):
        self.stands[3] = 2
        self.assertEqual(self.run_(self.uploads, "--list", self.list)[0], 0)
        upright, came = (url(copy_of(self.copy(3, t), 768)) for t in (2, 0))
        asked = [u[-1]["image_url"]["url"] for u in self.asked if isinstance(u, list) and u[0]["text"].startswith("Look in this photo for")]
        first = asked[:24]                                                                      # those it learns from, before it tries itself
        self.assertEqual((upright in first, came in first), (True, False))

    def test_how_far_off_its_boxes_are(self):
        self.wrong = 1.08
        self.assertEqual(self.run_(self.uploads, "--list", self.list)[0], 0)
        self.assertAlmostEqual(self.learned().box_off[0], math.log(1.08), delta=0.02)

    def test_sizes_that_come_out_wrong_are_not_said(self):
        self.list.write_text(self.list.read_text(encoding="utf-8-sig").replace("60 x 120", "60 x 90"))
        code, said = self.run_(self.uploads, "--list", self.list)
        self.assertEqual((code, self.learned().sizes_ok), (0, False), said)
        self.assertIn("so no size is said", said)

    def test_sizes_nobody_knows(self):
        self.list.write_text(self.list.read_text(encoding="utf-8-sig").replace("60 x 120", ""))
        code, said = self.run_(self.uploads, "--list", self.list)
        self.assertEqual((code, self.learned().sizes_ok, self.learned().box_off), (0, True, tuple(np.float32(x) for x in see_learn.photo_measure.OFF)))
        self.assertIn("How often it is right is not known", said)


class LearningTest(unittest.TestCase):
    """The arithmetic, on numbers made up so that the answer is known."""

    def test_a_place_never_stands_in_two_groups_and_each_kind_in_all(self):
        rng = np.random.default_rng(1)
        place = rng.integers(0, 40, 300)
        _names, place = np.unique(place, return_inverse=True)
        of = rng.integers(0, 3, 300)
        fold = see_learn.folds_of(np, place, of)
        self.assertTrue(all(len(set(fold[place == p].tolist())) == 1 for p in set(place.tolist())))
        self.assertTrue(all(len(set(fold[of == k].tolist())) == see_learn.FOLDS for k in range(3)))

    def test_what_is_one_place(self):
        rng = np.random.default_rng(6)
        for spread in (1.0, 0.1):                                                               # photos that differ much, and that hardly differ
            whole = np.ones(40) + spread * rng.normal(size=(30, 40))
            whole[5] = whole[4] + 0.1 * spread * rng.normal(size=40)                            # the same view again, and nobody said so
            whole[7] = whole[6] + 0.1 * spread * rng.normal(size=40)                            # and once where they were told apart
            whole /= np.linalg.norm(whole, axis=1, keepdims=True)
            told = ["a", "b", "a", "", "", "", "c", "d"] + [""] * 22
            got = see_learn.places_of(np, told, whole).tolist()
            self.assertEqual(got[:8], [0, 1, 0, 2, 3, 3, 4, 5], spread)
            self.assertEqual(len(set(got)), 28)

    def test_ridge_is_the_same_both_ways(self):
        rng = np.random.default_rng(2)
        x, w = rng.normal(size=(30, 12)), rng.uniform(0.5, 2, 30)
        y = x[:, :2] + rng.normal(0, 0.1, (30, 2))
        few = see_learn._fit(np, x, y, w)
        wide = see_learn._fit(np, np.hstack([x, np.zeros((30, 40))]), y, w)                      # more numbers than photos: solved the other way
        for t in see_learn.STRENGTHS:
            a, b = few(t), wide(t)
            self.assertTrue(np.allclose(a[1], b[1][:12], atol=1e-6) and np.allclose(a[2], b[2]))

    def test_scores_left_out_know_nothing_of_the_place(self):
        """Labels that mean nothing: a photo of its own place would give it away, so what is left out must do no better than chance."""
        rng = np.random.default_rng(3)
        place = np.repeat(np.arange(30), 4)
        views = rng.normal(size=(30, 60))
        x, of = views[place] + rng.normal(0, 0.05, (120, 60)), np.repeat(rng.permutation(np.repeat([0, 1], 15)), 4)
        _got, held = see_learn.learn_kinds(np, x, of, 2, see_learn.folds_of(np, place, of))
        self.assertLess((np.argmax(held, 1) == of).mean(), 0.75)
        _got, told = see_learn.learn_kinds(np, x, of, 2, rng.integers(0, 5, 120))                # (left out one by one it is given away)
        self.assertGreater((np.argmax(told, 1) == of).mean(), 0.9)

    def test_limits_that_turn_hardly_a_photo_that_stands_right(self):
        rng = np.random.default_rng(4)
        needs = np.hstack([rng.normal(1, 0.1, (400, 1)), rng.normal(0, 0.1, (400, 3))])
        least, wrongly, right = see_learn.upright_limits(np, needs)
        self.assertEqual((wrongly, right > 0.99, max(least) < 1), (0.0, True, True))
        needs = rng.normal(0, 0.3, (400, 4))                                                    # nothing to go by
        self.assertEqual(see_learn.upright_limits(np, needs)[0], [0.0] + [see_learn.UP_NEVER] * 3)

    def test_as_many_as_fit(self):
        photos = [see_learn._photo(None, k) for k, n in (("a", 500), ("b", 40), ("c", 9)) for _ in range(n)]
        got = see_learn.as_many_as_fit(photos, 200)
        self.assertEqual({k: sum(p.kind == k for p in got) for k in "abc"}, {"a": 151, "b": 40, "c": 9})
        self.assertEqual(len(see_learn.as_many_as_fit(photos)), 549)

    def test_too_few_known_sizes_say_nothing_of_the_boxes(self):
        self.assertEqual(see_learn.learn_boxes(np, [(8, (8.3, 1.0), (8.4, 1.0))] * 11), {})
        got = see_learn.learn_boxes(np, [(8, (8.24, 1.0), (8.4, 1.0))] * 12 + [(8, (16.0, 1.0), None)])      # one that is no such thing
        self.assertAlmostEqual(got["box_off"][0], math.log(1.03), places=6)
        self.assertAlmostEqual(got["box_off"][1], math.log(1.05), places=6)


class StatusTest(Matched):
    """What `see status` and `see try` say of it."""

    def status(self, **settings):
        r = self.reader(**settings)
        with mock.patch.object(see_cli, "_reader", lambda cfg, on=True: r), contextlib.redirect_stdout(io.StringIO()) as out:
            see_cli.status({})
        return next(x for x in out.getvalue().splitlines() if x.startswith("The match"))

    def test_one_line(self):
        self.assertRegex(self.status(), r"in use \(m[0-9a-f]{6}\); when it was tried 7 of 8 photos were named right with it, 5 without\.")
        self.assertIn("switched off", self.status(match="off"))
        (self.pack_dir / "catalog.yml").write_text(self.look.replace("key: arbor,", "key: shed,"))
        self.assertIn("NOT in use: the pack's kinds are others", self.status())
        (self.pack_dir / "catalog.yml").write_text(self.look)
        (self.folder / see_match.MARK).unlink()
        self.assertIn("NOT in use: it was not tried", self.status())
        (self.folder / see_match.LEARNED).unlink()
        self.assertIn("not set up (`python -m zorderz_hub see learn`", self.status())
        with mock.patch.object(see_match.sys, "platform", "linux"):
            self.assertIn("not available here: it needs macOS 14 or later", self.status(match_helper=""))

    def test_the_command_is_there_and_says_how(self):
        out = io.StringIO()
        with contextlib.redirect_stdout(out), self.assertRaises(SystemExit):
            hub_main.main(["see", "learn", "--help"])
        for word in ("YOUR PHOTOS", "--list", "--forget", "PRIVATE", "A kind needs %d photos" % see_learn.KIND_LEAST):
            self.assertIn(word, out.getvalue())


assert column("tall_fence") == "fence"
del Folder, Home, Listed, Matched                                                 # they hold no tests of their own


if __name__ == "__main__":
    unittest.main()
