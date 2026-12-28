"""Measuring by evenly spaced parts (photo_measure.py): counted by arithmetic within the box the model gives, and the size from the
business's own list."""
import json
import math
import unittest

import numpy as np

import _env  # noqa: F401
from zorderz_hub import photo_measure as M

# a shelf and a fence in sizes made up for this test: a board every 15
SIZES = {"shelf": [{"size": s, "spaces": n, "often": 1.0} for s, n in (("60x60cm", 4), ("60x90cm", 6), ("60x120cm", 8), ("60x180cm", 12))],
         "fence": [{"size": "200x60cm", "spaces": 4, "often": 1.0}]}


def boards(n, top=300, left=250, wide=200, pitch=22.0, slope=0.0, seed=1, size=(1024, 768), noise=9.0):
    """A made-up photo in grey: a shelf with this many spaces between its boards, before a plain background. slope: dots the boards fall
    over its width (a photo taken from the side). The picture, and where the shelf is as shares of it."""
    rng = np.random.default_rng(seed)
    high, across = size
    a = 165 + rng.normal(0, noise, size) + 25 * np.linspace(-1, 1, across)[None, :]
    y, x = np.mgrid[0:high, 0:across]
    tall = n * pitch
    v = y - top - slope * (x - left) / wide
    inside = (x >= left) & (x < left + wide) & (v >= 0) & (v < tall)
    part = (v / pitch) % 1.0
    a = np.where(inside, np.where(part < 0.35, 150, 40 + 60 * part) + rng.normal(0, noise, size) + 20 * v / max(1, tall), a)
    box = (left / across, (top + min(0, slope)) / high, (left + wide) / across, (top + tall + max(0, slope)) / high)
    return np.clip(a, 0, 255).astype(np.uint8), box


def boxed(b, piece=False):
    """The model's answer to where the thing is: in the photo, or in the piece that is cut out around it."""
    if piece:
        ax, ay, bx, by = M.around(M.box(json.dumps(boxed(b))))
        b = ((1000 * b[0] - ax) / (bx - ax), (1000 * b[1] - ay) / (by - ay), (1000 * b[2] - ax) / (bx - ax), (1000 * b[3] - ay) / (by - ay))
    return {"bbox_2d": [round(1000 * v) for v in b]}


def seen(n, off=0.0):
    return n * math.exp(off), 1.0


class CountTest(unittest.TestCase):
    def test_the_parts_are_counted(self):
        for n in (4, 6, 7, 8, 10):
            for pitch, slope, seed in ((22.0, 0, 1), (9.0, 0, 2), (31.0, 0, 3), (22.0, 60, 4), (22.0, -45, 5), (14.0, 25, 6)):
                a, box = boards(n, pitch=pitch, slope=slope, seed=seed)
                got, agree = M.measure(a, box)
                self.assertGreaterEqual(agree, M.AGREE, (n, pitch, slope))
                self.assertLess(abs(got / n - 1), 0.075, (n, pitch, slope, got))

    def test_side_by_side(self):
        """Pickets: the same picture turned over its diagonal, and more of them when the pack has sizes with more."""
        for n, most in ((6, M.HI), (10, M.HI), (24, 32.4)):
            a, b = boards(n, pitch=22.0, top=100)
            got, agree = M.measure(a.T, (b[1], b[0], b[3], b[2]), "across", most)
            self.assertGreaterEqual(agree, M.AGREE, n)
            self.assertLess(abs(got / n - 1), 0.075, (n, got))

    def test_no_parts_no_size(self):
        a, _box = boards(0)
        rng, chart = np.random.default_rng(9), M.Chart(SIZES)
        for _ in range(30):
            x, y = rng.uniform(0, 0.6, 2)
            got = M.measure(a, (x, y, x + 0.3, y + 0.3))
            self.assertEqual(chart.size("shelf", got, got), "", got)
        self.assertIsNone(M.measure(a, (0.5, 0.5, 0.6, 0.51)))                                  # too small to count


class SizeTest(unittest.TestCase):
    def test_which_size(self):
        """The business's sizes, by the spacing of their parts; two counts are put together."""
        c, (one, two) = M.Chart(SIZES), M.OFF                                                   # boxes are drawn a little too large
        for n, want in ((4, "60x60cm"), (6, "60x90cm"), (8, "60x120cm"), (12, "60x180cm")):
            self.assertEqual(c.size("shelf", seen(n, one), seen(n, two)), want, n)
        self.assertEqual([c.count(seen(n, one), seen(n, two)) for n in (5, 7, 10)], [None] * 3)  # it falls between two
        self.assertEqual(c.size("fence", seen(4, one), seen(4, two)), "200x60cm")
        for kind, n in (("fence", 6), ("arbor", 4), ("shelf", 15), ("none", 8), ("not_sure", 8)):
            self.assertEqual(c.size(kind, seen(n, one), seen(n, two)), "", (kind, n))
        self.assertIsNone(c.count(seen(8, one), seen(6, two)))                                  # the two do not agree
        self.assertEqual((c.count(seen(8, one)), c.count(None, seen(6, two))), (8, 6))           # one alone: less sure of itself
        self.assertEqual((c.count(seen(6.8, one)), c.count(None, None), c.count((0.0, 1.0))), (None, None, None))
        unsure = (8.2, M.AGREE - 0.01)                                                          # strips that do not agree say nothing
        self.assertEqual((c.count(unsure), c.count(unsure, seen(6, two))), (None, 6))

    def test_a_size_that_is_had_often_is_the_likelier(self):
        """Between two counts nothing is said, unless the pack says that one of them comes much more often."""
        between = (seen(6.93, M.OFF[0]), seen(6.93, M.OFF[1]))
        for often, want in ((1.0, ""), (100.0, "60x90cm")):
            c = M.Chart({"shelf": [{"size": "60x90cm", "spaces": 6, "often": often}, {"size": "60x120cm", "spaces": 8, "often": 1.0}]})
            self.assertEqual(c.size("shelf", *between), want)

    def test_two_sizes_with_the_same_count(self):
        """A shelf of 60 x 60 and one of 120 x 60 have as many boards: its shape says which, when it fits one clearly better."""
        c = M.Chart({"shelf": [{"size": s, "spaces": 4, "often": 1.0} for s in ("60x60cm", "120x60cm", "75x60cm")]})
        four = (seen(4, M.OFF[0]), seen(4, M.OFF[1]))
        self.assertEqual([c.size("shelf", *four, ratio) for ratio in (1.9, 0.9, 1.07, None, 0)], ["120x60cm", "60x60cm", "", "", ""])

    def test_no_sizes(self):
        c = M.Chart({})
        self.assertEqual((c.kinds(), c.size("shelf", seen(8), seen(8))), (set(), ""))
        far = M.Chart({"shelf": [{"size": "60x15cm", "spaces": 1, "often": 1}, {"size": "60x60cm", "spaces": None, "often": 1},
                                 {"size": "60x900cm", "spaces": 60, "often": 1}]})
        self.assertEqual(far.kinds(), set())                                                    # too few or too many to count


class BoxTest(unittest.TestCase):
    def test_the_answer(self):
        self.assertEqual(M.box('{"bbox_2d": [100, 200, 300, 450]}'), (0.1, 0.2, 0.3, 0.45))
        for bad in ("", "no", "[]", "{}", '{"bbox_2d": [1, 2, 3]}', '{"bbox_2d": [300, 200, 100, 450]}', '{"bbox_2d": [0, 0, 1200, 900]}',
                    '{"bbox_2d": [100, 200, 104, 450]}', '{"bbox_2d": "no"}', '{"bbox_2d": [null, 1, 2, 3]}', '{"bbox_2d": [1e999, 1, 2, 3]}'):
            self.assertIsNone(M.box(bad), bad)

    def test_the_piece_and_back(self):
        self.assertEqual(M.around((0.332, 0.176, 0.726, 0.720)), (194, 0, 863, 910))
        self.assertEqual(M.around((0.388, 0.337, 0.597, 0.420)), (314, 307, 670, 450))           # at least 3 hundredths of the photo
        got = M.box('{"bbox_2d": [250, 100, 750, 900]}', (200, 100, 600, 600))
        self.assertTrue(np.allclose(got, (0.3, 0.15, 0.5, 0.55)), got)
        self.assertIsNone(M.box('{"bbox_2d": [250, 100, 262, 900]}', (200, 100, 600, 600)))
        self.assertAlmostEqual(M.shape(np.zeros((1024, 768)), (0.1, 0.2, 0.3, 0.6)), 0.2 * 768 / (0.4 * 1024))

    def test_the_question_is_in_the_packs_words(self):
        m = {"parts": "pickets", "look": "a garden fence", "run": "across"}
        self.assertTrue(M.ask(m).startswith("Look in this photo for a garden fence: pickets, side by side."))
        self.assertTrue(M.ask(m, True).startswith("This is a piece of a photo. It shows a garden fence: pickets, side by side."))
        for again in (False, True):
            self.assertNotIn("{", M.ask(m, again))


if __name__ == "__main__":
    unittest.main()
