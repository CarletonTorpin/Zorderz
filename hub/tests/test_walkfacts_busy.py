"""The hills of a whole region, asked politely (walkfacts.py): one area a request, a busy service waited for with smaller
requests, a rest it asks for kept between runs, and heights it leaves out never taken for the ground. Invented streets
in two invented neighbourhoods about 8.5 km apart; no network, and no waiting (the waits are written down, not slept)."""
import argparse
import contextlib
import datetime as dt
import gc
import io
import json
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
from test_walkfacts import CHECKS, KY, LAT, LON, PLANE, Ground, Layers, east, quiet, region, road
from zorderz_hub import layers, polite
from zorderz_hub import region as R
from zorderz_hub import walkfacts as W

EAST = -99.9                                                   # the other neighbourhood
URL = "https://heights.example.com/ImageServer/getSamples"
MISSED = "SELECT COUNT(*) FROM grade WHERE sig LIKE 'miss:%'"
GRADED = "SELECT COUNT(*) FROM grade"


def level(x, y):
    return 200.0 + 50 * (x - LON)


def above(y):
    """Metres north of the neighbourhoods' first street."""
    return (y - LAT) * KY


def rows_of(lon, first, start, rows, cols=10, lengths=None):
    """rows x cols east-west streets, 100 m long each (or `lengths` in a row), 60 m between the rows."""
    out = []
    for r in range(rows):
        lat, x = round(LAT + r * 60 / KY, 7), 0
        for n in lengths or [100] * cols:
            k = len(out)
            out.append(road(start + k, first + k, [east(x, lat=lat, lon=lon), east(x + n, lat=lat, lon=lon)]))
            x += n
    return out


def busy(status=504, retry_after=None, kind="http"):
    return polite.Trouble("heights.example.com answered HTTP %s" % status, status, retry_after, kind)


class Base(unittest.TestCase):
    CENTRES = [(LAT, LON), (LAT, EAST)]

    def roads(self):
        return rows_of(LON, 30000, 1, 55) + rows_of(EAST, 40000, 1001, 55)

    def setUp(self):
        self.addCleanup(R.set_current, R.current())            # a command loads a region: put back what was there
        self.tmp = Path(tempfile.mkdtemp(dir=_env.BASE))
        self.store = W.Store(self.tmp, "test")
        self.addCleanup(self.store.close)
        roads = self.roads()
        W.read_roads(self.store, Layers(roads), region().layer("roads"), say=quiet)
        W.rank(self.store, {f["attributes"]["road_id"]: 2 for f in roads}, self.CENTRES, PLANE, say=quiet)
        self.total = len(roads)

    def run_it(self, ground, batch=300, **kw):
        kw = {"say": quiet, "slot": False, "gap": lambda s: None, **kw}
        return W.run_heights(self.store, ground, {"walkfacts": {"batch": batch}}, PLANE, **kw)

    def count(self, sql=GRADED):
        return self.store.one(sql)


class OneAreaARequest(Base):
    def test_no_request_spans_both_neighbourhoods(self):
        g = Ground(level)
        self.assertEqual(self.run_it(g), (self.total, 0))
        spans = [max(p[0] for p in pts) - min(p[0] for p in pts) for pts in g.calls]
        self.assertGreater(len(spans), 30)
        self.assertLess(max(spans), 0.05)

    def test_every_street_once_and_homes_first(self):
        self.store.con.execute("UPDATE road SET tier = 1 WHERE id % 3 = 0")
        todo = W.grade_todo(self.store)
        out = W.by_area(todo, PLANE)
        self.assertEqual(sorted(r[0] for r in out), sorted(r[0] for r in todo))
        self.assertEqual([r[4] for r in out], sorted(r[4] for r in out))
        seen, last = set(), None
        for r in out:                                          # a square, once left, never comes back
            key = (r[4],) + W._square(json.loads(r[1]), PLANE)
            if key != last:
                self.assertNotIn(key, seen)
                seen.add(key)
                last = key
        self.assertEqual(out[0][0], todo[0][0], "the nearest street is still the first")

    def test_the_next_square_is_beside_the_last_where_one_waits(self):
        at = lambda lon: json.dumps([[lon, LAT], [lon + 0.001, LAT]])                        # noqa: E731
        rows = [(1, at(-100.000), "a", 1, 0, 0.0), (2, at(-99.700), "b", 1, 0, 0.5), (3, at(-99.982), "c", 1, 0, 1.0)]
        self.assertEqual([r[0] for r in W.by_area(rows, PLANE)], [1, 3, 2])
        rows[2] = rows[2][:5] + (9.0,)
        self.assertEqual([r[0] for r in W.by_area(rows, PLANE)], [1, 2, 3], "never far ahead of the nearest still waiting")

    def test_a_path_that_cannot_be_read_is_kept(self):
        rows = [(1, "[]", "s", 1, 0), (2, json.dumps([[LON, LAT], east(90)]), "s", 1, 0), (3, "?", "s", 1, 0)]
        self.assertEqual(sorted(r[0] for r in W.by_area(rows, PLANE)), [1, 2, 3])

    def test_a_street_is_not_split_where_it_need_not_be(self):
        w = lambda *sizes: [(rid, i) for rid, k in enumerate(sizes, 1) for i in range(k)]    # noqa: E731
        for sizes, batch, cap, want, why in (
                ((30, 40), 50, 800, 30, "left whole for the next request"),
                ((10, 60), 50, 800, 70, "taken whole, within half as many again"),
                ((10, 100), 50, 800, 50, "longer than that: split"),
                ((10, 60), 50, 60, 50, "never above the setting"),
                ((25, 25, 10), 50, 800, 50, "ends with a street already"),
                ((20,), 50, 800, 20, "all there is"),
                ((500, 400), 800, 800, 500, "left whole for the next request")):
            self.assertEqual(W._cut(w(*sizes), batch, cap), want, why)


class SmallTowns(Base):
    CENTRES = [(LAT, round(-100.4 + t * 0.15, 2)) for t in range(6)]

    def roads(self):
        return [f for t, (_lat, lon) in enumerate(self.CENTRES) for f in rows_of(lon, 50000 + 170 * t, 1 + 170 * t, 17)]

    def test_no_request_runs_on_into_the_next_town(self):
        g = Ground(level)
        self.assertEqual(self.run_it(g, batch=800), (self.total, 0))
        self.assertLess(max(max(p[0] for p in pts) - min(p[0] for p in pts) for pts in g.calls), 0.05)


class ABusyService(Base):
    def test_it_is_waited_for_then_asked_for_half_as_much(self):
        waits = []

        def fail(k, n):
            if n in (3, 4):
                raise busy()
        g = Ground(level, fail=fail)
        self.assertEqual(self.run_it(g, batch=400, gap=waits.append), (self.total, 0))
        self.assertEqual(waits, [W.BUSY_WAIT_S] * 2)
        self.assertLessEqual(max(len(p) for p in g.calls[2:7]), 100, "halved twice")

    def test_a_timeout_or_a_dropped_line_is_busy_too(self):
        for kind in ("timeout", "network"):
            waits = []

            def fail(k, n):
                if n == 2:
                    raise polite.Trouble("heights.example.com unreachable", kind=kind)
            self.store.con.execute("DELETE FROM grade")
            self.assertEqual(self.run_it(Ground(level, fail=fail), gap=waits.append)[1], 0)
            self.assertEqual(waits, [W.BUSY_WAIT_S])

    def test_after_answers_in_a_row_it_is_asked_for_twice_as_much_again(self):
        def fail(k, n):
            if n == 1:
                raise busy(502)
        g = Ground(level, fail=fail)
        self.run_it(g, batch=400)
        sizes = [len(p) for p in g.calls]
        self.assertLessEqual(max(sizes[:W.GROW_AFTER]), 200)
        self.assertGreater(max(sizes[W.GROW_AFTER:]), 200)
        self.assertLessEqual(max(sizes), 400, "never above the setting")

    def test_still_busy_after_the_last_wait_it_is_left_alone_and_the_rest_goes_on_later(self):
        waits, said = [], []

        def fail(k, n):
            if n > 3:
                raise busy()
        with self.assertRaises(W.ComeBack) as cm:
            self.run_it(Ground(level, fail=fail), gap=waits.append, say=said.append)
        self.assertEqual(len(waits), W.BUSY_MAX)
        self.assertAlmostEqual(cm.exception.minutes(), W.BUSY_REST_S / 60, delta=2)
        self.assertTrue(self.store.meta("elev_not_before"), "kept, so the next run waits for it too")
        kept = self.count()
        self.assertGreater(kept, 0)
        self.assertEqual((len(W.grade_todo(self.store)), cm.exception.done), (self.total - kept, kept))
        line = [x for x in said if "before the rest" in x]
        self.assertEqual(len(line), 1)
        self.assertIn("%d streets worked out" % kept, line[0])

    def test_a_server_that_asks_for_longer_is_not_asked_again_this_run(self):
        waits = []

        def fail(k, n):
            raise busy(503, 3600.0, "busy")
        with self.assertRaises(W.ComeBack) as cm:
            self.run_it(Ground(level, fail=fail), gap=waits.append)
        self.assertEqual(waits, [])
        self.assertAlmostEqual(cm.exception.minutes(), 60, delta=1)

    def test_a_refusal_is_not_waited_for(self):
        waits = []

        def fail(k, n):
            raise busy(404)
        with self.assertRaises(polite.Trouble):
            self.run_it(Ground(level, fail=fail), gap=waits.append)
        self.assertEqual(waits, [])

    def test_a_wait_that_would_pass_the_deadline_is_not_started(self):
        waits, t = [], [0.0]

        def clock():
            t[0] += 1.0
            return t[0]

        def fail(k, n):
            raise busy()
        self.assertEqual(self.run_it(Ground(level, fail=fail), deadline=100.0, clock=clock, gap=waits.append), (0, self.total))
        self.assertEqual(waits, [])

    def test_a_stop_and_a_deadline_keep_what_is_done(self):
        g = Ground(level)
        done, left = self.run_it(g, stop=lambda: len(g.calls) >= 4)
        self.assertEqual((done, done + left), (self.count(), self.total))
        self.assertGreater(done, 0)
        self.assertEqual(self.run_it(Ground(level), deadline=-1.0)[0], 0)
        self.assertEqual(self.run_it(Ground(level)), (left, 0), "the next run goes on from there")

    def test_the_download_slot_is_let_go_while_it_waits(self):
        held, during = [0], []

        class Slot:
            def __enter__(self):
                held[0] += 1

            def __exit__(self, *a):
                held[0] -= 1

        def fail(k, n):
            if n == 2:
                raise busy()
        real, polite.slot = polite.slot, lambda cfg, name, say=None: Slot()
        try:
            self.run_it(Ground(level, fail=fail), slot=True, gap=lambda s: during.append(held[0]))
        finally:
            polite.slot = real
        self.assertEqual((during[0], held[0]), (0, 0))

    def test_a_size_it_refuses_is_never_asked_again(self):
        for trouble in (polite.Trouble("too many points", 400, None, "other"), busy(413)):
            def fail(k, n):
                if k > 300:
                    raise trouble
            self.store.con.execute("DELETE FROM grade")
            g = Ground(level, fail=fail)
            self.assertEqual(self.run_it(g, batch=800)[1], 0)
            self.assertLessEqual(max(len(p) for p in g.calls), 300)


class ThroughPolite(Base):
    """The whole way: the build's waits on top of polite's own three, with one clock for both."""

    def setUp(self):
        super().setUp()
        polite.reset()
        self.t, self.log = 1000.0, []
        real = (polite.CLOCK, polite.SLEEP)
        self.addCleanup(lambda: (setattr(polite, "CLOCK", real[0]), setattr(polite, "SLEEP", real[1]), polite.reset()))
        polite.CLOCK, polite.SLEEP = self.clock, self.sleep

    def clock(self):
        return self.t

    def sleep(self, s):
        self.t += s

    def through(self, fails, batch):
        """fails(points, tries) -> True: HTTP 504 after a minute."""
        outer = self

        class Service(Ground):
            def ask(self, points):
                if points == CHECKS:
                    return super().ask(points)

                def attempt():
                    self.tries += 1
                    bad = fails(len(points), self.tries)
                    outer.t += 60.0 if bad else 3.0
                    outer.log.append((outer.t, len(points), bad))
                    if bad:
                        raise busy()
                    return [level(x, y) for x, y in points]
                return polite.request(URL, attempt, pause=1.0)
        return self.run_it(Service(), batch=batch, clock=self.clock, gap=self.sleep)

    def test_the_first_request_after_a_spell_comes_after_polites_own_wait(self):
        self.assertEqual(self.through(lambda k, n: 2 <= n <= 5, 400)[1], 0)
        last = max(t for t, _k, bad in self.log if bad)
        nxt = min(t for t, _k, bad in self.log if not bad and t > last)
        self.assertGreaterEqual(nxt - 3.0 - last, polite.MAX_WAIT + 1 - 0.01)

    def test_a_size_that_failed_is_asked_again_ever_less_often(self):
        self.assertEqual(self.through(lambda k, n: k > 200, 300)[1], 0)
        self.assertLessEqual(sum(bad for _t, _k, bad in self.log), 4 * 3, "three spells at most at the size that failed")

    def test_a_service_failing_now_and_then_is_rested_too(self):
        began = self.t
        with self.assertRaises(W.ComeBack):
            self.through(lambda k, n: (n - 1) % 9 >= 5, 300)
        self.assertLess(self.t - began, W.BUSY_WINDOW_S + 3600)
        self.assertGreater(self.count(), 0)


class ARest(Base):
    NIGHT = dt.datetime(2025, 9, 1, 22, 0, tzinfo=dt.timezone.utc)

    def at(self, minutes):
        return lambda: self.NIGHT + dt.timedelta(minutes=minutes)

    def test_no_run_asks_before_it_is_over(self):
        def fail(k, n):
            raise busy(503, 3600.0, "busy")
        g = Ground(level, fail=fail)
        with self.assertRaises(W.ComeBack):
            self.run_it(g, now=self.at(0))
        self.assertEqual((g.tries, self.store.meta("elev_not_before")), (1, "2025-09-01T23:00:00Z"))
        said = []
        with self.assertRaises(W.ComeBack) as cm:
            self.run_it(g, now=self.at(10), say=said.append)
        self.assertEqual((g.tries, cm.exception.minutes(self.at(10)())), (1, 50))
        self.assertFalse(any("before the rest" in x for x in said))
        self.assertEqual(self.run_it(Ground(level), now=self.at(61))[1], 0)

    def test_it_is_never_longer_than_a_day(self):
        for seconds in (99999999999.0, 1e18, float("inf")):
            def fail(k, n):
                raise busy(503, seconds, "busy")
            with self.assertRaises(W.ComeBack) as cm:
                self.run_it(Ground(level, fail=fail), now=self.at(0))
            self.assertEqual(cm.exception.minutes(self.NIGHT), 24 * 60)
            self.assertEqual(self.store.meta("elev_not_before"), "2025-09-02T22:00:00Z")
            self.store.set_meta(elev_not_before="")
        self.store.set_meta(elev_not_before="2999-01-01T00:00:00Z")        # an older run's, or a clock put back
        with self.assertRaises(W.ComeBack) as cm:
            self.run_it(Ground(level), now=self.at(0))
        self.assertEqual(cm.exception.minutes(self.NIGHT), 24 * 60)
        self.store.set_meta(elev_not_before="nonsense")
        self.assertEqual(self.run_it(Ground(level))[1], 0)

    def cfg(self):
        reg = self.tmp / "region"
        reg.mkdir(exist_ok=True)
        (reg / "region.json").write_text(json.dumps(region().data))
        cfg = {"store": str(self.tmp / "hub" / "charts.sqlite"), "region_dir": str(reg), "walkfacts": {"mode": "on"}}
        store = W.Store(W.folder_of(cfg), "test")
        store.set_meta(elev_not_before=(W._utcnow() + dt.timedelta(minutes=90)).strftime("%Y-%m-%dT%H:%M:%SZ"))
        store.con.commit()
        store.close()
        return cfg

    def test_check_and_status_say_so_and_check_asks_nothing(self):
        cfg, g, said = self.cfg(), Ground(level), []
        self.assertIsNone(W.check(cfg, said.append, g))
        self.assertEqual((g.tries, g.probes), (0, 0))
        self.assertIn("resting until", said[0])
        said.clear()
        self.assertIn("rest_until", W.status(cfg, said.append))
        self.assertTrue(any("resting until" in x for x in said))

    def command(self, **args):
        args = {"action": "build", "hours": None, "refresh": False, "accept_fewer": False, "keep_going": False, **args}
        out, err = io.StringIO(), io.StringIO()
        gc.collect()                   # a database an earlier import left open is reported now, not among the command's words
        with contextlib.redirect_stderr(err), contextlib.redirect_stdout(out):
            code = W.run_command({"walkfacts": {"mode": "on"}}, argparse.Namespace(**args))
        return code, err.getvalue().strip().splitlines()

    def test_the_command_says_how_long_and_ends_with_75(self):
        until = W._utcnow() + dt.timedelta(minutes=120)
        real = W.build
        self.addCleanup(setattr, W, "build", real)

        def rests(cfg, **kw):
            raise W.ComeBack("the elevation service kept failing through 8 waits of 10 minutes", until)
        W.build = rests
        code, lines = self.command()
        self.assertEqual(code, W.COME_BACK)
        self.assertEqual(W.COME_BACK, 75)
        self.assertRegex(lines[-1], r"\(in 1[12][0-9] minutes\)$")

        def stopped(cfg, **kw):
            raise KeyboardInterrupt
        W.build = stopped
        self.assertEqual(self.command()[0], 130)

    def test_keep_going_waits_and_goes_on(self):
        rounds, slept = [], []

        def once(cfg, hours=None, refresh=False, say=None, clock=None, **kw):
            rounds.append(refresh)
            if len(rounds) < 5:
                e = W.ComeBack("resting", W._utcnow() + dt.timedelta(minutes=20))
                e.done = 3
                raise e
            return {"graded": 7, "left": 0}
        got = W.keep_building({}, refresh=True, say=quiet, sleep=slept.append, once=once)
        self.assertEqual(got, {"graded": 7, "left": 0})
        self.assertEqual(rounds, [True] + [False] * 4, "the layers are read again once")
        self.assertTrue(all(1200 <= s <= 1290 for s in slept) and len(slept) == 4, slept)

    def test_keep_going_gives_up(self):
        def rests(done):
            def once(cfg, **kw):
                n[0] += 1
                e = W.ComeBack("resting", W._utcnow() + dt.timedelta(minutes=20))
                e.done = done
                raise e
            return once
        for done, hours, want in ((0, None, W.KEEP_IDLE), (1, None, W.KEEP_ROUNDS), (1, 0.1, 1)):
            n = [0]
            with self.assertRaises(W.ComeBack):
                W.keep_building({}, hours=hours, say=quiet, sleep=lambda s: None, clock=lambda: 0.0, once=rests(done))
            self.assertEqual(n[0], want, (done, hours))

    def test_one_build_at_a_time(self):
        with W.build_lock(self.tmp):
            with self.assertRaises(W.WalkFactsError) as cm:
                with W.build_lock(self.tmp):
                    pass
            self.assertIn("another street-facts build is running", str(cm.exception))
        with W.build_lock(self.tmp):
            pass


class HeightsLeftOut(Base):
    """What a reply with heights missing means is found out by asking, never guessed."""

    def cut(self, keep):
        return Ground(level, drop=lambda pts: range(keep, len(pts)))

    def test_a_shore_is_a_gap_and_the_run_goes_on(self):
        def drop(pts):                    # no ground 18 m south of the west's streets, and none along its first ten rows
            return [i for i, (x, y) in enumerate(pts)
                    if x < -99.95 and (above(y) < 5 + 60 * 9 or (above(y) + 5) % 60 > 35)]
        g = Ground(level, drop=drop)
        self.assertEqual(self.run_it(g, batch=800), (self.total - 100, 0))
        self.assertGreaterEqual(g.probes, 1, "ground it always answers for is asked before going on")
        self.assertEqual(self.count(MISSED), 100)
        self.assertEqual(W.grade_todo(self.store), [], "not before 30 days are over")
        later = dt.date.today() + dt.timedelta(days=W.RETRY_DAYS + 1)
        self.assertEqual(len(W.grade_todo(self.store, today=later)), 100)

    def test_a_side_point_left_out_is_only_a_side_not_known(self):
        g = Ground(level, drop=lambda pts: [i for i, (_x, y) in enumerate(pts) if (above(y) + 5) % 60 >= 10])
        self.assertEqual(self.run_it(g, batch=800), (self.total, 0))
        self.assertEqual((g.probes, self.count("SELECT COUNT(*) FROM grade WHERE cl IS NOT NULL")), (0, 0))

    def test_a_service_that_answers_nothing_stops_the_run(self):
        class Dead(Ground):
            def ask(self, points):
                return [None] * len(points)
        with self.assertRaises(W.WalkFactsError) as cm:
            self.run_it(Dead(level), batch=800)
        self.assertNotIsInstance(cm.exception, W.ComeBack)
        self.assertEqual(self.count(), 0)

    def test_one_that_then_does_not_answer_at_all_is_rested(self):
        class Gone(Ground):
            def ask(self, points):
                if points == CHECKS:
                    raise busy()
                return [None] * len(points)
        with self.assertRaises(W.ComeBack):
            self.run_it(Gone(level), batch=800)
        self.assertEqual(self.count(), 0)

    def test_a_reply_cut_short_is_asked_again_in_smaller_requests(self):
        for batch in (800, 300):                               # 250 of 300 leaves under a fifth of a reply out
            said = []
            self.store.con.execute("DELETE FROM grade")
            self.assertEqual(self.run_it(self.cut(250), batch=batch, say=said.append), (self.total, 0))
            self.assertEqual(self.count(MISSED), 0, "nothing put off for 30 days")
            self.assertTrue(any("points at a time" in x for x in said))

    def test_a_short_reply_over_real_water(self):
        def drop(pts):
            return [i for i, (x, y) in enumerate(pts) if i >= 250 or (x < -99.95 and above(y) < 65)]
        self.assertEqual(self.run_it(Ground(level, drop=drop), batch=800), (self.total - 20, 0))
        self.assertEqual(self.count(MISSED), 20, "only the streets over the water")

    def test_a_thinned_reply_that_ends_on_real_water(self):
        def wet(x, y):
            return x < -99.95 and above(y) < 9 * 60 + 30 and abs((above(y) + 30) % 60 - 30) > 10

        def drop(pts):
            return [i for i, (x, y) in enumerate(pts) if wet(x, y) or (len(pts) > 200 and i % 3 == 1)]
        self.assertEqual(self.run_it(Ground(level, drop=drop), batch=800), (self.total, 0))
        self.assertEqual(self.count(MISSED), 0)

    def test_short_even_at_the_smallest_size_stops_the_run(self):
        for keep in (40, 3):
            with self.assertRaises(W.WalkFactsError) as cm:
                self.run_it(self.cut(keep), batch=800)
            self.assertNotIsInstance(cm.exception, W.ComeBack)
            self.assertIn("one by one", str(cm.exception))
            self.assertEqual(self.count(MISSED), 0)

    def test_gap_after_gap_stops_the_run(self):
        with self.assertRaises(W.WalkFactsError) as cm:
            self.run_it(Ground(level, drop=lambda pts: range(len(pts))))
        self.assertIn("%d replies in a row" % W.GAP_ROW, str(cm.exception))
        self.assertLess(self.count(MISSED), self.total // 4)


class LongStreets(Base):
    def roads(self):
        lengths = (100, 100, 700, 100, 100, 100, 700, 100)
        return rows_of(LON, 60000, 1, 70, lengths=lengths) + rows_of(EAST, 70000, 1001, 70, lengths=lengths)

    def test_a_long_street_is_asked_at_the_smallest_size_before_the_run_stops(self):
        # the smallest request may take a long street whole, up to 75 points; this service answers 60
        g = Ground(level, drop=lambda pts: range(60, len(pts)))
        self.assertEqual(self.run_it(g, batch=800), (self.total, 0))
        self.assertEqual(self.count(MISSED), 0)


class TheRequest(unittest.TestCase):
    """layers.Fetcher: a reply told from an error, and a server's troubles told from each other."""

    def ask(self, *replies, url="https://maps.example.com/roads/0/query?x=1"):
        left = list(replies)

        def opener(u, rng):
            r = left.pop(0)
            if isinstance(r, Exception):
                raise r
            return r if isinstance(r, bytes) else json.dumps(r).encode(), None
        polite.reset()
        self.addCleanup(polite.reset)
        slept = []
        real, polite.SLEEP = polite.SLEEP, slept.append
        try:
            return layers.Fetcher("street facts", {}, pause=0.0, opener=opener).ask(url), slept
        finally:
            polite.SLEEP = real

    def test_a_busy_server_is_asked_again(self):
        out, slept = self.ask(busy(503), {"error": {"code": 504, "message": "slow"}}, {"features": []})
        self.assertEqual(out, {"features": []})
        self.assertGreaterEqual(len(slept), 2)

    def test_a_refusal_an_error_reply_and_a_web_page(self):
        for reply, status in ((busy(400), 400), ({"error": {"code": 400, "message": "no"}}, 400)):
            with self.assertRaises(polite.Trouble) as cm:
                self.ask(reply)
            self.assertEqual((cm.exception.status, cm.exception.transient), (status, False))
        with self.assertRaises(layers.LayerError) as cm:
            self.ask(b"<html>welcome</html>")
        self.assertIn("maps.example.com", str(cm.exception))

    def test_a_download_says_what_it_is_for_and_who_asks(self):
        ua = str(layers.Fetcher("private roads", {}).ua)
        self.assertRegex(ua, r"^zorderz-hub/\d+\.\d+")
        self.assertIn("private roads", ua)

    def test_class_values_however_a_server_writes_them(self):
        self.assertEqual([layers.code(v) for v in (12, 12.0, "12", " p ", 1.5, None, True)], ["12", "12", "12", "P", "1.5", "", ""])
        lay = region(roads={"classes": {"private": "p", "walkable": [12, "M'x", None, True, ""]}}).layer("roads")
        self.assertEqual(layers.classes(lay, "private"), ["p"], "one value alone")
        self.assertEqual(layers.one_of(lay, "CLASS", layers.classes(lay, "walkable")), "road_class IN (12,'M''x')")
        self.assertEqual((layers.classes(lay, "residential"), layers.classes(None, "private")), ([], []))
        self.assertEqual(layers.mapped(lay, "CLASS", "SPEED"), ["CLASS"])


if __name__ == "__main__":
    unittest.main()
