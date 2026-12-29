"""Stand-ins for the tests of the match with the business's own photos: made-up photos as the picture tool's numbers, a tool that
answers with them, and a match that is in place. No real photo is in any test."""
import base64
import hashlib
import json
import subprocess

import numpy as np

from _see_fakes import Home, copy_of, says
from zorderz_hub import see, see_learn, see_match

KINDS = ["planter", "bench", "fence", "tall_fence", "arbor", "other", "none"]
LOOK = """
photo_look:
  about: what stands in gardens
  none: None of them
  size_unit: cm
  kinds:
    - {key: planter, label: Planter box, look: a box with a plant in it, sizes: [60x120, 60x90, {size: 60x180, often: 2}]}
    - {key: bench, label: Garden bench, look: a long seat for two or three}
    - {key: fence, look: boards between two posts, sizes: [60x60]}
    - {key: tall_fence, look: a fence taller than a person, looks_like: fence}
    - {key: arbor, look: an arch to walk through}
    - {key: other, look: anything else that stands in a garden, catch_all: true}
  questions:
    - key: state
      label: Painted
      ask: is main_kind painted?
      options: [{key: painted, label: All over, look: paint all over}, {key: bare, look: the bare wood or metal shows}]
      with_examples: {ask: "is main_kind painted? Look at the joints.", looks: {painted: paint in the joints too}}
    - key: made_of
      ask: what main_kind is made of.
      when: {state: [bare]}
      options: [{key: metal}, {key: wood}]
  examples:
    - {picture: example-1, words: Example 1 is painted.}
    - {picture: example-2, words: Example 2 is not painted.}
"""
MEASURE = """  measure: {parts: boards, look: a fence or a wooden box, run: down, spacing: 15, kinds: [planter, fence]}
"""
DIM = 128
TURNED = b"\xff\xd8\xff\xdb" + b"the photo as it should stand"
PIECE = b"\xff\xd8\xff\xdb" + b"the piece cut out"
PIECE_URL = "data:image/jpeg;base64," + base64.b64encode(PIECE).decode()
# (kind, answers, place): of each kind three photos, of three places; and one that is compared as another kind
MADE = [(k, a, n) for k in ("planter", "bench", "fence", "arbor", "other", "none")
        for n, a in enumerate(("state=painted", "state=bare;made_of=wood", "") if k != "none" else ("", "", ""))] \
    + [("tall_fence", "state=bare", 2)]


def column(kind):
    return "fence" if kind == "tall_fence" else kind


def looks(kind, own=0, blur=0.0):
    """What the tool says of a made-up photo: each kind looks along its own five numbers, each photo a little along its own."""
    x = np.zeros((see_match.VIEWS, DIM), np.float32)
    k = KINDS.index(column(kind))
    x[:, 5 * k:5 * k + 5] = 1.0
    x[:, 40 + own] = 1.2
    x[:, 120] = 1.0                                          # what every photo has
    if blur:
        x[:, 25:30] = blur
    return x


def answer(x, picture=None, needs=0, copy=b"", **more):
    """The tool's answer. needs: how many quarters to the right the photo still needs to stand upright; None: not told."""
    ways = np.zeros((0 if needs is None else 3, x.shape[1]), np.float32)
    for k in range(len(ways)):
        ways[k, 122 + (needs - k - 1) % 4] = 1.0
    head = {"ok": True, "views": x.shape[0], "dim": x.shape[1], "revision": 2, "turns": len(ways), "ms": 1,
            "grey": [0, 0] if picture is None else [picture.shape[1], picture.shape[0]], "jpeg": len(copy), **more}
    return json.dumps(head).encode() + b"\n" + x.astype("<f4").tobytes() + ways.astype("<f4").tobytes() \
        + (b"" if picture is None else picture.tobytes()) + copy


class Tool:
    """The picture tool: says of every picture what it is told to, or fails as told."""

    def __init__(self, x=None, out=None, fails=None, clock=None, takes=0.0, grey=None, needs=0, upright=None, again=None, cut=None):
        self.x, self.out, self.fails, self.clock, self.takes, self.calls = x, out, fails, clock, takes, []
        self.grey, self.needs, self.upright, self.again, self.cut = grey, needs, upright, again, cut

    def __call__(self, args, input=None, capture_output=True, timeout=None):
        self.calls.append({"args": args[1:], "input": input, "timeout": timeout})
        if self.clock:
            self.clock.now += min(self.takes, timeout)
        if self.takes > timeout:
            raise subprocess.TimeoutExpired("see-prints", timeout)
        if self.fails:
            raise self.fails
        if args[1:2] == ["--cut"]:
            if isinstance(self.cut, Exception):
                raise self.cut
            return says(self.cut if self.cut is not None else b'{"ok": true, "jpeg": %d}\n' % len(PIECE) + PIECE)
        if args[1:2] == ["--turn"]:
            if isinstance(self.again, Exception):
                raise self.again
            return says(self.again if self.again is not None else
                        answer(self.x if self.upright is None else self.upright, self.grey, None, TURNED))
        return says(self.out if self.out is not None else answer(self.x, self.grey, self.needs))


def ident(n):
    return hashlib.sha1(b"made-up photo %d" % n).hexdigest()[:16]


def small_copy(n):
    return b"\xff\xd8\xff\xdb" + b"made-up small copy %d" % n


COLUMNS = [k for k in KINDS if k != "tall_fence"]


def arrays(made=MADE, clearly=0.1, columns=COLUMNS, **other):
    """What is learned of the made-up photos, by hand. clearly: how far apart the scores put the kinds (at 0.1 the model's own word
    always stands)."""
    x = np.array([see_match.photo_numbers(looks(k, n)) for n, (k, _a, _p) in enumerate(made)])
    of = np.array([columns.index(column(k)) for k, _a, _p in made])
    mean = x.mean(0)
    w = np.array([x[of == c].mean(0) - mean for c in range(len(columns))]).T
    a = dict(see_learn.learn_likeness(np, x), mean=mean, weight=clearly * w, bias=np.zeros(len(columns)) - 0.5,
             up_mean=np.zeros(DIM), up_weight=np.eye(DIM)[:, 122:126], up_bias=np.zeros(4), up_least=[0, 0.3, 0.3, 0.3],
             **see_learn.NO_PARTS)
    return dict(a, **other)


# what is learned of the shape and the number of parts, by hand: wide with few boards is a fence, tall with many a planter
PARTS = {"parts": ["planter", "fence"], "parts_mean": np.zeros(6), "parts_scale": np.ones(6), "parts_share": [0.5, 0.5],
         "parts_weight": np.array([[-6, 6], [0, 0], [0, 0], [12, -12], [0, 0], [0, 0], [0, 0]])}


def learn_by_hand(folder, look, made=MADE, version=(see_match.VIEWS, DIM, 2), columns=COLUMNS, **other):
    """A learned.npz of the made-up photos, written as `see learn` writes it."""
    photos = [see_learn._photo(None, k, answers=a) for k, a, _p in made]
    for n, p in enumerate(photos):
        p.id = ident(n)
    see_learn.write(np, folder, version, photos, [p for _k, _a, p in made], columns, {"tall_fence": "fence"}, look,
                    arrays(made, columns=columns, **other))


class Matched(Home):
    """The match in place: what was learned (made up), the small copies, and the note that it was tried."""
    look = LOOK

    def setUp(self):
        super().setUp()
        self.see = see.home()
        self.folder = self.see / see_match.FOLDER
        self.photos = self.folder / see_match.PHOTOS
        self.photos.mkdir(parents=True)
        for n in range(len(MADE)):
            (self.photos / (ident(n) + ".jpg")).write_bytes(small_copy(n))
        self.learned()

    def learned(self, **other):
        learn_by_hand(self.folder, self.its_look(), **other)
        self.matcher().checked(tried=8, right=7, without=5)

    def its_look(self):
        return super().reader().source.look()

    def matcher(self, tool=None, **kw):
        return see_match.Matcher(self.see, "/bin/sh", tool, self.folder, **kw)

    def reader(self, lm=None, run=None, tool=None, **settings):
        r = super().reader(lm, run, **{"match_helper": "/bin/sh", **settings})
        r._match_run = self.tool = tool or Tool(looks("bench", 40))
        return r

    @staticmethod
    def shown(call):
        """The made-up photos the model was shown, in order, by their number."""
        at = {"data:image/jpeg;base64," + base64.b64encode(small_copy(n)).decode(): n for n in range(len(MADE))}
        return [at[p["image_url"]["url"]] for p in call["user"] if p["type"] == "image_url" and p["image_url"]["url"] in at]


__all__ = [n for n in dir() if not n.startswith("_")] + ["copy_of"]
