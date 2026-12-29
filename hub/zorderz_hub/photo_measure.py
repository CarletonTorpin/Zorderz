"""What size a thing with evenly spaced parts has, measured in a photo of it: pickets, shelf boards, rungs. Off until the pack
says how (photo_look.measure, photo_look.py).

Such parts stand a fixed distance apart, and what is made of them is sold in a few sizes. So their number says the size,
however far away the photo was taken from:

    1. see.py asks the model one thing: the box around the parts (ask()). Within it the photo gets lighter and darker from
       part to part; measure() finds that rhythm in narrow strips along the run (how many times it beats from end to end), and
       how much the parts slope, when the photo was taken from the side: the box is then larger than the thing by that much.
    2. A model's box is up to a tenth off. So the thing is cut out of the photo with some of its surroundings (around()),
       enlarged, the model gives the box once more, and the rhythm is counted in that one too.
    3. Chart.size() puts the two counts together, weighs them with how often the business has each size, and says the
       likeliest one, or nothing when it is not clearly the likeliest.

The model is never asked to count: it is bad at that, and good at saying where a thing is. What comes out is a suggestion for
a person, never a measurement to cut by. Only numbers of the grey picture are looked at here; nothing is kept, sent or logged.
"""
import json
import math

from . import photo_size

SYSTEM = "You look at photos for {WHO}. Answer only with the JSON asked for."
AXES = ("x goes from 0 at the {PICTURE}'s left edge to 1000 at its right edge, y from 0 at its top edge to 1000 at its bottom "
        "edge.")
ASK = ("Look in this photo for {LOOK}: {PARTS}, {WAY}. If there is more than one, take the one that looks largest. Give the box "
       "around the part with the {PARTS}, without a frame or anything else around it, as bbox_2d: [x1, y1, x2, y2]. "
       + AXES.replace("{PICTURE}", "photo"))
ASK_AGAIN = ("This is a piece of a photo. It shows {LOOK}: {PARTS}, {WAY}. Give the box around the part with the {PARTS}, without "
             "a frame or anything else around it, as bbox_2d: [x1, y1, x2, y2]. " + AXES.replace("{PICTURE}", "picture"))
WAYS = {"down": "one above the other", "across": "side by side"}
SCHEMA = {"name": "box", "strict": True, "schema": {
    "type": "object", "additionalProperties": False, "required": ["bbox_2d"],
    "properties": {"bbox_2d": {"type": "array", "minItems": 4, "maxItems": 4, "items": {"type": "integer"}}}}}
TOKENS = 80
MARGIN, MARGIN_MIN = 0.35, 30        # what is left around the thing in the piece: a share of the box, and thousandths

# how much too large a model draws the first and the second box, and how far a count is off, with one box and with both (as
# logarithms). `see learn` puts the business's own in their place when the sizes in its photos are known
OFF = (0.02, 0.05)
WIDE = (0.11, 0.085)
STRAY = 0.04                         # the chance that a count has nothing to do with the thing
RARE = 0.03                          # how often a count comes that is no size of the business's, beside one that is
APART = 0.25                         # two counts further apart than this: nothing is said
LEAST = 0.7                          # nor when the likeliest size is not at least this likely
NEARER = 0.1                         # two sizes with the same count: the one that fits the box's shape by this much more
STRIPS, LONG = 17, 512
LO, HI, HI_MOST = 3.0, 14.0, 40.0    # how many times the parts may beat from end to end
AGREE = 0.75                         # the share of the strips that must beat alike
SMALL = 24                           # a thing of fewer dots than this from end to end cannot be counted


def ask(measure, again=False):
    """The question for the box, in the pack's words."""
    text = ASK_AGAIN if again else ASK
    for name, words in (("{LOOK}", measure["look"]), ("{PARTS}", measure["parts"]), ("{WAY}", WAYS[measure["run"]])):
        text = text.replace(name, words)
    return text


def box(text, area=None):
    """The model's answer: (x1, y1, x2, y2) as shares of the photo, or None. area: the piece of the photo it was shown
    (around()), or None for the whole."""
    try:
        b = json.loads(text)["bbox_2d"]
        x1, y1, x2, y2 = (int(v) / 1000.0 for v in b)
    except (ValueError, KeyError, TypeError, RecursionError, OverflowError):
        return None
    if not (0 <= x1 < x2 <= 1 and 0 <= y1 < y2 <= 1):
        return None
    if area:
        ax, ay, bx, by = (v / 1000.0 for v in area)
        x1, y1, x2, y2 = ax + x1 * (bx - ax), ay + y1 * (by - ay), ax + x2 * (bx - ax), ay + y2 * (by - ay)
    if x2 - x1 < 0.01 or y2 - y1 < 0.01:
        return None
    return x1, y1, x2, y2


def around(where):
    """The piece of the photo to cut out for the second question: the box with some of what is around it, in thousandths."""
    x1, y1, x2, y2 = (v * 1000 for v in where)
    mx, my = max(MARGIN_MIN, MARGIN * (x2 - x1)), max(MARGIN_MIN, MARGIN * (y2 - y1))
    return max(0, int(x1 - mx)), max(0, int(y1 - my)), min(1000, int(x2 + mx)), min(1000, int(y2 + my))


def shape(grey, where):
    """How many times as wide as tall the box is, in the photo's dots."""
    tall, wide = len(grey), len(grey[0])
    return (where[2] - where[0]) * wide / ((where[3] - where[1]) * tall)


def _smooth(np, x, w):
    """The running mean along the last axis (a bell of w dots)."""
    k = np.hanning(w + 2)[1:-1]
    k = k / k.sum()
    pad = np.pad(x, [(0, 0)] * (x.ndim - 1) + [(w // 2, w - 1 - w // 2)], mode="edge")
    return np.apply_along_axis(lambda r: np.convolve(r, k, "valid"), -1, pad)


def measure(grey, where, run="down", most=HI):
    """(count, agree): how many times the parts beat from end to end of the box, and the share of the strips that say so; None
    when it is too small. grey: the photo's dots [height, width]; where: the box as shares of the photo; run: "down" for
    parts one above the other, "across" for parts side by side; most: the most beats that are looked for."""
    import numpy as np
    a = np.asarray(grey, dtype=np.float64)
    if run == "across":                          # turned over its diagonal, the parts stand one above the other
        a, where = a.T, (where[1], where[0], where[3], where[2])
    tall, wide = a.shape
    x1, y1, x2, y2 = where[0] * wide, where[1] * tall, where[2] * wide, where[3] * tall
    w, h = x2 - x1, y2 - y1
    if h < SMALL or w < SMALL / 2:
        return None
    more = 0.30                                  # looked at beyond both ends of the box too
    u = np.arange(LONG) / LONG * (1 + 2 * more) - more                    # 0 to 1: the box
    c = np.linspace(0.2, 0.8, STRIPS)
    xs = x1 + (c[:, None] + np.linspace(-0.018, 0.018, 5)[None, :]) * w   # five columns a strip
    ys = np.clip(y1 + u * h, 0, tall - 1.001)
    xs = np.clip(xs, 0, wide - 1.001)
    yi, xi = ys.astype(int), xs.astype(int)
    fy, fx = (ys - yi)[None, None, :], (xs - xi)[:, :, None]

    def dots(dy, dx):
        return a[(yi + dy)[None, None, :], (xi + dx)[:, :, None]]
    s = (dots(0, 0) * (1 - fy) * (1 - fx) + dots(1, 0) * fy * (1 - fx) + dots(0, 1) * (1 - fy) * fx + dots(1, 1) * fy * fx).mean(1)
    slow = int(LONG / (1 + 2 * more) / 2.6) | 1                           # light and shade larger than a part taken out
    d = s - _smooth(np, s, slow)
    d = d / (_smooth(np, np.abs(d), slow) + 1.0)
    inside = np.where((u > 0.08) & (u < 0.92), np.sin(np.pi * np.clip((u - 0.08) / 0.84, 0, 1)) ** 2, 0)
    f = np.arange(LO * 0.85, most * 1.1, 0.05)
    z = (d * inside) @ np.exp(-2j * np.pi * np.outer(f, u)).T             # strips x rhythms
    power = np.abs(z) ** 2
    twice = np.array([np.interp(np.minimum(2 * f, f[-1]), f, row) for row in power])
    power = np.where((f >= LO) & (f <= most), power + 0.5 * twice, 0)     # a part's two edges beat twice: count it once
    j = int(np.argmax(power.mean(0)))
    each = f[np.argmax(power, 1)]
    agree = float(np.mean(np.abs(each - f[j]) < 0.1 * f[j]))
    slopes = np.arange(-1.2, 1.2, 0.01)                                   # box heights the parts rise or fall over its width
    turn = np.abs(z[:, j] @ np.exp(2j * np.pi * f[j] * np.outer(c - 0.5, slopes)))
    slope = abs(float(slopes[int(np.argmax(turn))]))
    return float(f[j]) * max(0.0, 1 - slope), agree


class Chart:
    """Which count is which size: the pack's sizes of the kinds that are measured ({kind: [{size, spaces, often}]})."""

    def __init__(self, sizes, off=OFF, wide=WIDE):
        self.off, self.wide, self.of, often = off, wide, {}, {}
        for kind, rows in sizes.items():
            for r in rows:
                n = r["spaces"]
                if n and LO <= n <= HI_MOST:
                    self.of.setdefault(kind, {}).setdefault(n, []).append(r["size"])
                    often[n] = often.get(n, 0.0) + r["often"]
        self.most = min(HI_MOST, max([HI] + [1.35 * n for n in often]))
        rare = RARE * sum(often.values()) / len(often) if often else 1.0
        self.often = {n: often.get(n, rare) for n in range(int(LO), int(self.most) + 1)}

    def kinds(self):
        """The kinds a size can be said of."""
        return set(self.of)

    def count(self, one, two=None):
        """How many times the parts beat, from measure()'s answers for the first and the second box (either may be None); None
        when it is not clear."""
        a, b = (s if s and s[1] >= AGREE and s[0] > 0 else None for s in (one, two))
        if a and b:
            x, y = math.log(a[0]) - self.off[0], math.log(b[0]) - self.off[1]
            if abs(x - y) > APART:
                return None
            n, wide = (x + y) / 2, self.wide[1]
        elif a or b:
            n, wide = (math.log(a[0]) - self.off[0] if a else math.log(b[0]) - self.off[1]), self.wide[0]
        else:
            return None
        w = {k: often * (math.exp(-0.5 * ((n - math.log(k)) / wide) ** 2) / wide + STRAY) for k, often in self.often.items()}
        best = max(w, key=w.get)
        return best if w[best] >= LEAST * sum(w.values()) else None

    def size(self, kind, one, two=None, ratio=None):
        """The size to suggest for this kind, as it is kept ("60x90cm"), or "". ratio: how many times as wide as tall
        the box is; it chooses between sizes that have the same count."""
        may = self.of.get(kind, {}).get(self.count(one, two), [])
        if len(may) < 2:
            return may[0] if may else ""
        if not ratio or ratio <= 0:
            return ""

        def far(size):
            wide, tall = photo_size.sides(size)
            return abs(math.log(ratio * tall / wide))
        first, second = sorted(may, key=far)[:2]
        return first if far(second) - far(first) >= NEARER else ""
