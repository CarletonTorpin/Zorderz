"""The text reader kept warm (see_warm.py): when it is warmed, what a photo that finds it cold sets off, that it is in nobody's
way, and what `see status` says of it."""
import contextlib
import io
import json
import os
import re
import subprocess
import threading
import types
from pathlib import Path
from unittest import mock

import _env  # noqa: F401
from _see_fakes import JPEG, NOWHERE, PRODUCT, Clock, Helper, Home, SeeLM, form, req, says

from zorderz_hub import HUB_VERSION, names, see
from zorderz_hub import see_warm as W


class Wake:
    """Stands in for the keeper's threading.Event: a wait moves the clock on instead of sleeping, does what the test planned for
    the seconds it passes, and stops the keeper at `until`."""

    def __init__(self, keeper, clock, until, plan):
        self.keeper, self.clock, self.until, self.plan, self.flag, self.waits = keeper, clock, until, dict(plan), False, []

    def set(self):
        self.flag = True

    def clear(self):
        self.flag = False

    def is_set(self):
        return self.flag

    def wait(self, seconds):
        self.waits.append(seconds)
        assert seconds > 0, "the keeper would spin"
        assert len(self.waits) < 20000, "the keeper never rests"
        end = self.clock.at + seconds
        for t in sorted(t for t in self.plan if t <= end):
            if self.flag:
                return True
            self.clock.now = max(self.clock.now, self.clock.start + t)
            self.plan.pop(t)()
        if self.flag:
            return True
        self.clock.now = self.clock.start + end
        if self.clock.at >= self.until:
            self.keeper.stop()
        return self.flag


class Vision(Helper):
    """A text reader that may have gone cold: its next `read` then needs `cold` seconds. Given fewer it is stopped; given enough
    it answers, and is warm from then on. The clock moves by what each takes."""

    def __init__(self, clock, cold=0.0, **kw):
        super().__init__(lines=["WARM UP", "TEST 123"], **kw)
        self.clock, self.cold = clock, cold

    def __call__(self, args, input=None, capture_output=True, timeout=None):
        at = self.clock.at
        if args[1] == "read":
            need = self.cold or 0.08
            if need > timeout:
                self.clock.sleep(timeout)
                self.calls.append({"args": args[1:], "input": input, "timeout": timeout, "at": at})
                raise subprocess.TimeoutExpired("helper", timeout)
            self.clock.sleep(need)
            self.cold = 0.0
        out = super().__call__(args, input=input, capture_output=capture_output, timeout=timeout)
        self.calls[-1]["at"] = at
        return out

    def beats(self):
        return [c for c in self.calls if c["input"] == W.WARM_JPEG]


class Keep(Home):
    """A reader, its keeper, a clock and the lines the keeper logs."""

    def setUp(self):
        super().setUp()
        self.clock, self.said = Clock(), []

    def make(self, run=None, lm=None, **settings):
        self.h, self.lm = run or Vision(self.clock), lm or SeeLM()
        self.r = self.reader(self.lm, self.h, **settings)
        self.r.keeper = self.k = W.Keeper(self.r, clock=self.clock, say=self.said.append, mono=self.clock)
        return self.k

    def run_for(self, seconds, plan=None):
        """The keeper's own loop for `seconds` of the clock; plan: {seconds from now: call}."""
        t0 = self.clock.at
        self.k._wake = wake = Wake(self.k, self.clock, t0 + seconds, {t0 + t: call for t, call in (plan or {}).items()})
        self.k._loop()
        self.k._stopping = False
        return wake

    def file(self):
        return names.HUB_HOME / "see" / W.STATE_FILE

    def state(self):
        return json.loads(self.file().read_text())

    def line(self, later=0, **settings):
        return W.line({"see": {"mode": "on", "helper": "/bin/sh", **settings}}, now=self.clock.now + later)


class BeatTest(Keep):
    def test_soon_after_the_start_and_then_every_ten_minutes(self):
        self.make()
        self.run_for(3600)
        at = [c["at"] for c in self.h.calls]
        self.assertEqual((at[0], len(at)), (W.FIRST_DELAY, 6))
        for a, b in zip(at, at[1:]):
            self.assertAlmostEqual(b - a, 600, delta=1)
        for c in self.h.calls:                                             # as a photo is read, with far more time
            self.assertEqual((c["args"], c["input"], c["timeout"]), (["read", "512"], W.WARM_JPEG, W.WARM_TRIES[0]))
        self.assertEqual((self.lm.calls, self.lm.checks), ([], []))        # the model is never asked

    def test_a_photos_own_read_moves_the_beat(self):
        self.make(lm=SeeLM(*[form()] * 3))
        read = lambda: self.r.read(req())                                  # noqa: E731
        with mock.patch.object(see, "time", self.clock):
            self.run_for(2000, {300: read, 700: read, 1299: read})
        self.assertEqual(len(self.lm.calls), 3)
        beats = [c["at"] for c in self.h.beats()]
        self.assertEqual((len(beats), beats[0]), (2, W.FIRST_DELAY))
        self.assertAlmostEqual(beats[1], 1299 + 600, delta=1)
        every = sorted(c["at"] for c in self.h.calls)
        self.assertLessEqual(max(b - a for a, b in zip(every, every[1:])), 601)

    def test_the_setting(self):
        self.make(warm_minutes=30)
        self.run_for(3 * 3600)
        self.assertEqual(len(self.h.calls), 6)
        for minutes, seconds in ((0, 0), (False, 0), (0.1, 60), (2, 120), ("lots", 600), (-1, 600)):
            self.assertEqual(W.every_seconds(see.settings({"see": {"warm_minutes": minutes}})), seconds, minutes)

    def test_a_helper_that_comes_later_needs_no_restart(self):
        helper = self.d / "reader"
        self.make(helper=str(helper))

        def build():
            helper.write_text("#!/bin/sh\n")
            helper.chmod(0o700)
        self.run_for(1800, {1000: build})
        self.assertTrue(1000 <= self.h.calls[0]["at"] <= 1000 + W.LOOK_SECONDS)
        self.assertIn("not kept warm: its helper is not ready (missing)", self.said[0])
        self.assertIn("warm", self.said[1])

    def test_after_a_sleep_or_a_clock_set_back(self):
        self.make()
        self.run_for(100)
        self.clock.now += 8 * 3600                                         # asleep: the wall clock went on, the wait did not
        self.k.step()
        self.assertEqual(len(self.h.calls), 2)
        self.clock.now -= 5 * 3600                                         # set back: not five hours without a beat
        self.k.step()
        self.assertEqual(len(self.h.calls), 3)

    def test_a_clock_set_back_after_a_photo(self):
        self.make(lm=SeeLM(form()))
        self.run_for(300)
        with mock.patch.object(see, "time", self.clock):
            self.r.read(req())
        self.run_for(60)
        n = len(self.h.beats())
        self.clock.now -= 5 * 3600
        self.clock.start -= 5 * 3600                                       # (the plan's own seconds go on)
        self.run_for(2 * 3600)
        self.assertTrue(11 <= len(self.h.beats()) - n <= 13)               # every ten minutes, and not at every look

    def test_it_rests_between(self):
        self.make()
        wake = self.run_for(3600)
        self.assertLessEqual(len(wake.waits), 3600 / W.LOOK_SECONDS + 12)
        old = self.file().stat().st_mtime_ns - 10 ** 9
        os.utime(self.file(), ns=(old, old))
        self.k.step()
        self.assertEqual(self.file().stat().st_mtime_ns, old)              # nothing new: not written
        self.clock.now += W.KEEP_SECONDS
        self.k.step()
        self.assertNotEqual(self.file().stat().st_mtime_ns, old)           # but to say that it is still there
        self.assertEqual(self.state()["saved"], self.clock.now)


class ColdTest(Keep):
    def fails(self):
        with mock.patch.object(see, "time", self.clock):
            return self.refused(self.r)

    def reads(self):
        with mock.patch.object(see, "time", self.clock):
            return self.r.read(req())["form"]["what"]

    def test_a_photo_that_finds_it_cold_gets_it_warmed(self):
        self.make(Vision(self.clock, cold=30), SeeLM(form()))
        self.r.keeper = None                                               # with nobody told, trying again does not help
        self.assertEqual([self.fails(), self.fails()], ["unavailable"] * 2)
        self.r.keeper, self.k._tried = self.k, self.clock()                # the next beat is ten minutes off
        self.assertEqual(self.fails(), "unavailable")
        self.assertTrue(self.k._wake.is_set())
        n = len(self.h.calls)
        self.k.step()
        self.assertEqual([(c["args"], c["input"]) for c in self.h.calls[n:]], [(["read", "512"], W.WARM_JPEG)])
        self.assertEqual(self.reads(), "yard_sign")                        # and the photo's next try works
        self.assertEqual((self.r._strikes, self.r._suspects), ({}, {}))

    def test_one_that_never_answers_is_started_again_at_once(self):
        """A first call that hangs is stopped and the next process answers: the photos wait seconds, not for the next beat."""
        self.make()
        hung = []

        def once(args, input=None, timeout=None, **kw):
            if not hung:
                hung.append(timeout)
                self.clock.sleep(timeout)
                raise subprocess.TimeoutExpired("helper", timeout)
            return self.h(args, input=input, timeout=timeout, **kw)
        self.r._run = once
        self.k.step()
        self.assertEqual((hung, len(self.h.calls), self.k.state, self.k.fails), ([W.WARM_TRIES[0]], 1, "warm", 0))
        self.assertAlmostEqual(self.k.ms / 1000, W.WARM_TRIES[0], delta=1)
        self.make(Vision(self.clock, cold=100))                            # slow, and not hung: the last try has the time for it
        self.k.step()
        self.assertEqual(([c["timeout"] for c in self.h.calls], self.k.state), (list(W.WARM_TRIES), "warm"))

    def test_it_asks_when_the_reads_own_check_is_over(self):
        self.make(Vision(self.clock, cold=30))
        seen, real = [], self.k.cold
        self.k.cold = lambda: (seen.append([(c["input"] == see.PROBE_JPEG) for c in self.h.calls]), real())
        self.assertEqual(self.fails(), "unavailable")
        self.assertEqual(seen, [[False, True]])                            # the photo, the check, and then the asking
        self.assertEqual(self.fails(), "unavailable")                      # turned away by the check before it: asked again
        self.assertEqual(seen[1:], [[False, True, True]])

    def test_any_trouble_of_the_text_reader_asks(self):
        for answer in ('{"ok": false, "why": "reader"}', "", "not json", '{"ok": true, "lines": []}'):
            self.make(Helper(answer=answer))
            self.assertEqual((self.refused(self.r), self.k._asked), ("unavailable", True), answer)
        self.make(Helper(bad=[JPEG], well=False))                          # it says the picture, and fails its own check too
        self.assertEqual((self.refused(self.r), self.k._asked), ("unavailable", True))

    def test_what_is_not_the_text_readers_trouble_does_not(self):
        self.make(Helper(bad=[JPEG]))
        self.assertEqual((self.refused(self.r), self.k._asked), ("vision", False))
        for body, settings, code in ((req(image="zz"), {}, "bad"), (req(seconds=3), {}, "time"), (req(), {"mode": "off"}, "off"),
                                     (req(), {"helper": str(self.d / "nowhere")}, "not_ready")):
            self.make(**settings)
            self.assertEqual((self.refused(self.r, body), self.k._asked), (code, False))
        self.make(lm=SeeLM(RuntimeError("offline"), RuntimeError("offline")))
        self.lm.healthy = False                                            # the model's: the text reader was used, not cold
        with mock.patch.object(see, "time", self.clock):
            self.assertEqual([self.refused(self.r), self.refused(self.r)], ["unavailable"] * 2)
        self.assertFalse(self.k._asked)
        self.assertEqual(self.k._used, self.clock.now)

    def test_a_redraw_is_no_use_of_the_text_reader(self):
        self.make(lm=SeeLM(NOWHERE, PRODUCT))
        told = []
        self.k.used, self.k.cold = (lambda: told.append("used")), (lambda: told.append("cold"))
        self.r.read(req(kinds=["product"]))
        self.assertIn(["shrink", "768"], [c["args"] for c in self.h.calls])
        self.r.self_check()                                                # nobody's photo
        self.assertEqual(told, ["used"])

    def test_asks_while_one_runs_are_served_by_it(self):
        self.make()

        def busy(*a, **kw):
            for _ in range(5):
                self.k.cold()
            return self.h(*a, **kw)
        self.r._run = busy
        self.run_for(300)
        self.assertEqual(len(self.h.calls), 1)
        self.r._run, t0 = self.h, self.clock.at
        self.run_for(200, {10: self.k.cold, 100: self.k.cold})             # later ones: one each, at once
        self.assertEqual([round(c["at"] - t0) for c in self.h.calls[1:]], [10, 100])

    def test_one_that_fails_waits_for_the_next_beat_or_the_next_photo(self):
        self.make(Vision(self.clock, cold=500))
        self.run_for(1700, {1200: self.k.cold})
        first = [round(c["at"]) for c in self.h.calls if c["timeout"] == W.WARM_TRIES[0]][::2]
        self.assertEqual(first, [5, 805, 1200])                            # 200 s spent, ten minutes' rest, then a photo asked
        self.assertEqual((self.k.state, self.k.fails), ("cold", 3))

    def test_a_photos_good_read_ends_a_cold_spell(self):
        self.make(Vision(self.clock, cold=500), SeeLM(form()))
        self.k.step()
        self.assertEqual(self.k.state, "cold")
        self.h.cold = 0
        self.clock.now += 100
        self.reads()
        self.clock.now += 5
        self.k.step()
        self.assertEqual((self.k.state, self.k.fails, self.state()["state"]), ("warm", 0, "warm"))
        self.assertIn("a photo was read", self.said[-1])
        self.assertIn("Text reading: warm; last used by a photo", self.line())

    def test_finding_text_and_reading_it_may_go_cold_apart(self):
        need = {"find": 30, "read": 30}

        def helper(args, input=None, capture_output=True, timeout=None):
            if args[1] == "read":
                for part in ("find",) if input == see.PROBE_JPEG else ("find", "read"):   # the check's picture has no words
                    if need[part] > timeout:
                        raise subprocess.TimeoutExpired("helper", timeout)
                    timeout -= need[part]
                    need[part] = 0
            return Helper()(args, input=input, timeout=timeout)
        self.make(helper, SeeLM(form()))
        with mock.patch.object(W, "WARM_TRIES", (70.0,)):
            self.k.step()
            self.assertEqual(need, {"find": 0, "read": 0})
            need["read"] = 30
            self.assertEqual(self.fails(), "unavailable")
            self.k.step()
        self.assertEqual(self.reads(), "yard_sign")


class NobodysWayTest(Keep):
    def test_a_warm_up_that_hangs(self):
        """With a real thread: while a warm-up gets no answer a photo is read, the model is free and stop() returns."""
        entered, release, inner = threading.Event(), threading.Event(), Helper()

        def helper(args, input=None, timeout=None, **kw):
            if input == W.WARM_JPEG:
                entered.set()
                release.wait(30)
                raise subprocess.TimeoutExpired("helper", timeout)
            return inner(args, input=input, timeout=timeout, **kw)
        self.make(helper, SeeLM(form()))
        with mock.patch.object(W, "FIRST_DELAY", 0.001):
            self.k.start()
            self.k.start()                                                 # once is enough
            began = entered.wait(30)
        t = self.k._thread
        try:
            self.assertTrue(began)
            self.assertTrue(t.daemon)                                      # the hub's own end never waits for it
            self.assertEqual(sum(x.name == t.name for x in threading.enumerate()), 1)
            self.assertFalse(self.r._one.locked() or self.r._lock.locked())
            self.assertEqual(self.r.read(req())["form"]["what"], "yard_sign")
            self.assertTrue(self.r.turns.acquire_exclusive("example-model", 0))
            self.r.turns.release_exclusive("example-model")
            self.k.cold()
            self.k.stop()
            self.assertTrue(t.is_alive())                                  # stop() came back; the helper still hangs
        finally:
            release.set()
        t.join(30)
        self.assertFalse(t.is_alive())                                     # stopped: no second try, and the thread ends

    def test_whatever_goes_wrong_it_goes_on(self):
        for boom in (OSError("odd"), MemoryError(), UnicodeError("odd"), KeyError("odd")):
            self.clock = Clock()
            good = Vision(self.clock)

            def helper(*a, boom=boom, good=good, **kw):
                if self.clock.at < 1000:
                    raise boom
                return good(*a, **kw)
            self.make(helper)
            self.run_for(1500)
            self.assertEqual((self.k.state, self.k.fails), ("warm", 0), boom)

    def test_its_file_or_its_log_failing_stops_nothing(self):
        self.make()
        self.file().mkdir(parents=True)
        self.k.say = mock.Mock(side_effect=BrokenPipeError("odd"))
        self.run_for(1300)
        self.assertEqual(len(self.h.calls), 3)
        with mock.patch.object(see, "helper_state", side_effect=RuntimeError("odd")):
            wake = self.run_for(1300)
        self.assertEqual(set(wake.waits[1:]), {W.LOOK_SECONDS})            # looked at again, and never hammered
        self.run_for(700)
        self.assertGreater(len(self.h.calls), 3)

    def test_a_keeper_that_fails_never_fails_a_read(self):
        class Bad:
            def __getattr__(self, name):
                raise RuntimeError(name)
        self.make(lm=SeeLM(form()))
        self.r.keeper = Bad()
        self.assertEqual(self.r.read(req())["form"]["what"], "yard_sign")
        self.r._run = Helper(hangs=[JPEG], well=False)
        self.assertEqual(self.refused(self.r), "unavailable")

    def test_no_model_is_ever_touched(self):
        class NoModel:
            def __getattr__(self, name):
                raise AssertionError("the keeper touched the model: " + name)
        self.make()
        self.r.lm = self.r.turns = NoModel()
        self.run_for(3600, {50: self.k.cold})
        self.assertEqual(len(self.h.calls), 7)
        self.assertEqual({c["args"][0] for c in self.h.calls}, {"read"})

    def test_a_photo_is_read_the_same_with_and_without_it(self):
        def sent(kept):
            self.make(lm=SeeLM(NOWHERE, PRODUCT))
            self.r.keeper = self.k if kept else None
            out = self.r.read(req(kinds=["product"]))
            return ([(c["args"], c["input"]) for c in self.h.calls], [(c["user"], c["schema"]) for c in self.lm.calls],
                    {k: v for k, v in out.items() if not k.endswith("ms")})
        self.examples()
        self.assertEqual(sent(True), sent(False))


class StatusTest(Keep):
    def test_what_it_says(self):
        self.make()
        self.assertIn("not warmed yet (the hub's server does it", self.line())
        self.assertIn("not kept warm: see.warm_minutes is 0", self.line(warm_minutes=0))
        self.assertIn("not kept warm: the photo reader is off", self.line(mode="off"))
        self.k.step()
        self.assertEqual(self.line(180), "Text reading: warm; last warmed 3 minutes ago, in 0.08 s (every 10 minutes when no "
                                         "photo is read).")
        self.assertIn("last warmed just now", self.line())
        self.clock.now += 300
        self.k.used()
        self.k.step()
        self.assertIn("last used by a photo 2 minutes ago; last warmed 7 minutes ago", self.line(120))
        self.h.cold = 14.4
        self.clock.now += 700
        self.k.step()
        self.assertIn("in 14.4 s", self.line())
        self.h.cold = 500
        self.clock.now += 700
        self.k.step()
        self.assertIn("COLD: a warm-up got no answer in 200 s, 1 minute ago; last good 16 minutes ago", self.line(60))
        self.r._run = Helper(answer="", well=False)
        self.clock.now += 700
        self.k.step()
        self.assertIn("FAILING: ", self.line())
        self.assertIn("(2 in a row)", self.line())

    def test_while_one_runs(self):
        self.make()
        seen = []
        self.r._run = lambda *a, **kw: (seen.append(self.line(40)), self.h(*a, **kw))[1]
        self.k.step()
        self.assertIn("being warmed now, for 40 seconds", seen[0])

    def test_whether_it_read_the_words(self):
        self.make()
        self.k.step()
        self.assertEqual(self.state()["lines"], 2)
        self.assertNotIn("read no words", self.line())
        for lines in ([], ["", "  "], [None, 7]):
            self.h.lines = lines
            self.clock.now += 700
            self.k.step()
            self.assertEqual((self.state()["lines"], self.k.state, self.k.fails), (0, "warm", 0))      # no failure
            self.assertIn("but it read no words on its own picture", self.line())

    def test_a_server_that_is_gone_says_nothing_of_now(self):
        self.make()
        gone = subprocess.Popen(["true"])
        gone.wait()
        for state, trying in (("warm", 0), ("cold", 0), ("not_ready", 0), ("", self.clock())):
            self.k.step()
            f = self.state()
            for pid, later in ((gone.pid, 0), (os.getpid(), 86400), (0, 0), ("7", 0), (True, 0)):
                self.file().write_text(json.dumps(dict(f, state=state, trying=trying, pid=pid)))
                self.assertIn("may not be running", self.line(later), (state, pid))
                self.assertNotRegex(self.line(later), "being warmed|COLD|reading: warm|not kept")

    def test_a_file_that_is_not_one(self):
        self.make()
        self.k.step()
        good = self.file().read_text()
        for text in ("{not json", "[]", "null", '{"state": 7}', '{"state": "warm", "saved": null}', "[" * 200000, good + " " * 20000,
                     "\ufeffzz"):
            self.file().write_text(text)
            self.assertIsNone(W.read_state(), text[:9])
            self.assertIn("not warmed yet", self.line())
        self.file().write_text(json.dumps(dict(json.loads(good), state="not_ready", why="odd\n\x1b[31mred", warmed="x", ms=True)))
        self.assertNotIn("red", self.line())                               # nor are its words printed as they come
        self.file().unlink()
        os.mkfifo(self.file())                                             # one that would never come to an end
        self.assertIsNone(W.read_state())

    def test_it_keeps_times_and_a_word_never_what_was_read(self):
        self.make(Helper(["Sam Placeholder 555-0142"]))
        self.k.step()
        text = self.file().read_text()
        self.assertEqual(set(json.loads(text)), {*W.TIMES, "hub", "pid", "state", "why", "lines", "match"})
        self.assertEqual((self.state()["hub"], self.state()["every"]), (HUB_VERSION, 600))
        for secret in ("Placeholder", "555", "small", "data:"):
            self.assertNotIn(secret, text + " ".join(self.said))
        self.assertEqual(self.file().stat().st_mode & 0o777, 0o600)
        self.assertEqual([p.name for p in self.file().parent.iterdir()], [W.STATE_FILE])

    def test_the_file_is_never_half_written(self):
        self.make()
        self.k.step()
        seen, real = [], os.replace

        def replace(a, b):
            seen.append((json.loads(Path(a).read_text())["state"], self.state()["state"], os.stat(a).st_mode & 0o777))
            return real(a, b)
        self.h.cold = 500
        self.clock.now += 700
        with mock.patch.object(os, "replace", replace):
            self.k.step()
        self.assertEqual(seen, [("warm", "warm", 0o600), ("cold", "warm", 0o600)])


class LogTest(Keep):
    def test_a_quiet_day_is_one_line(self):
        self.make()
        self.run_for(24 * 3600)
        self.assertGreater(len(self.h.calls), 140)
        self.assertEqual((len(self.said), self.said[0]), (1, "the text reader is warm (0.08 s)"))

    def test_a_change_and_a_slow_one(self):
        self.make()
        self.run_for(700)
        self.said.clear()
        self.h.cold = 14.4                                                 # it went cold between two beats
        self.run_for(600)
        self.assertEqual(self.said, ["the text reader is warm again (14.4 s), after 10 minutes without use"])
        self.said.clear()
        self.h.cold = 500
        self.run_for(6 * 3600)
        self.assertEqual(len(self.said), 1, self.said)                     # said once, and not at every try
        self.assertIn("cold: a warm-up got no answer in 200 s", self.said[0])
        self.h.cold = 0
        self.run_for(900)
        self.assertEqual(len(self.said), 2)
        self.assertIn("warm again", self.said[1])

    def test_a_photo_that_found_it_cold(self):
        self.make()
        self.run_for(100)
        self.said.clear()
        self.h.cold = 30
        self.k.cold()
        self.k.step()
        self.assertEqual(len(self.said), 1)
        self.assertRegex(self.said[0], r"warm again \(30\.0 s\).*a photo found it cold")

    def test_a_photo_that_hangs_a_warm_one_is_said_once_a_day(self):
        self.make()
        self.run_for(60)
        self.said.clear()
        real = self.h

        def poison(args, input=None, timeout=None, **kw):
            if input == JPEG:
                raise subprocess.TimeoutExpired("helper", timeout)
            return real(args, input=input, timeout=timeout, **kw)
        self.r._run = poison
        for _ in range(30):
            self.refused(self.r)
            self.k.step()
            self.clock.now += 300
        self.assertEqual(len(self.said), 1, self.said)
        self.assertIn("though it is warm", self.said[0])

    def test_never_more_than_a_days_worth(self):
        self.make()
        real = self.k.warm_up

        def slow(*a):
            self.h.cold = 14.4
            return real(*a)
        self.k.warm_up = slow
        self.run_for(24 * 3600 - 10)
        self.assertGreater(len(self.h.calls), 100)
        self.assertEqual(len(self.said), W.LINES_A_DAY)
        self.assertIn("no more lines", self.said[-1])
        self.run_for(2 * 3600)
        self.assertGreater(len(self.said), W.LINES_A_DAY)                  # a new day

    def test_how_long_it_took_is_not_the_wall_clocks_to_say(self):
        self.make()
        self.k.mono = mono = Clock(5000.0)

        def nap(*a, **kw):                                                 # the computer sleeps eight hours in the middle of it
            mono.sleep(0.08)
            self.clock.sleep(8 * 3600)
            return self.h(*a, **kw)
        self.r._run = nap
        self.k.step()
        self.assertEqual(self.k.ms, 80)

    def test_where_it_says_it(self):
        out, err = io.StringIO(), io.StringIO()
        with contextlib.redirect_stdout(out), contextlib.redirect_stderr(err):
            W._say("a line")
        self.assertEqual(out.getvalue(), "")
        self.assertTrue(re.match(r"^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d photo reader: a line\n\Z", err.getvalue()))


class ServerTest(Keep):
    def hub(self, **settings):
        r = self.reader(**settings)
        return types.SimpleNamespace(once=lambda key, make: r), r

    def test_started_beside_the_server_and_stopped_with_it(self):
        hub, r = self.hub()
        with mock.patch.object(W, "FIRST_DELAY", 30):
            k = see.PART.start(hub)
        self.assertIs(r.keeper, k)
        self.assertTrue(k._thread.is_alive())
        k.stop()
        k._thread.join(30)
        self.assertFalse(k._thread.is_alive())

    def test_never_while_it_is_off(self):
        for settings in ({"mode": "off"}, {"warm_minutes": 0}):
            hub, r = self.hub(**settings)
            self.assertIsNone(see.PART.start(hub))
            self.assertIsNone(r.keeper)

    def test_a_command_has_no_keeper(self):
        r = self.reader(SeeLM(form()))
        r.read(req())
        self.assertIsNone(r.keeper)
        self.assertNotIn("see-warm", [t.name for t in threading.enumerate()])


del Keep, Home                                                             # they hold no tests of their own


if __name__ == "__main__":
    import unittest
    unittest.main()
