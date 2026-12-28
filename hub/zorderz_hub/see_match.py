"""The product look's second opinion: the business's own labelled photos (made by `see learn`, see_learn.py).

A model reads a scene well and small differences badly, and it knows a business's kinds only from a line of words. This
computer's own picture reading knows nothing of them, but a photo much like twenty of the business's own of one kind probably
shows that kind. The two fail differently, so together they name more photos right than either alone:

    1. The picture tool (see_prints.swift: Apple's Vision, part of macOS 14 and later) turns the photo into numbers. Some photos
       come sideways or upside down without a word of it in the file: a phone that is held flat cannot tell which way is up. The
       numbers of the picture turned four ways show which way it stands (Learned.turn). One that stands wrong is put upright
       first, and everything below, the model too, sees it upright.
    2. The numbers are compared with those of the labelled photos: how much this photo looks like each of the kinds, and like
       each of the photos. That puts one kind first.
    3. see.py asks the model as it does without all this. When it names the kind the numbers put first, that is that.
    4. When it names another, it looks once more, in the same turn: at up to EACH of the business's photos of either kind, each
       with its label, to choose between those two.
    5. settle() weighs the model's word with the numbers. Most often the word stands; where the numbers speak clearly for
       another kind, or for none, theirs is taken. For kinds with evenly spaced parts, whose shape and number of parts say
       which of them it is, see.py measures those (photo_measure.py) and settle() weighs that too.

What the photos don't know is left to the model: a kind that has no photos of its own (or too few) stands as the model says it.

ALL OR NOTHING. Nothing of this is used before `see learn` has made it on this computer, and tried it there on the business's
own photos with at least as many named right as without it. Anything missing or gone wrong (another version of the picture
tool, the pack's kinds changed since, no time, a crash) and the photo is read as it is without the match, word for word;
product_ver says which way a photo was read ("+m" and six letters of what was learned).

WHAT IS KEPT, AND WHERE. Nothing of it ships with Zorderz and nothing leaves this computer. HUB_HOME/see/match/ (0700, files 0600):
    learned.npz    numbers and labels only. A photo is known by the first 16 letters of its bytes' hash; no picture, file name,
                   folder, address, or date is in it, and none can be made from it
    photos/        small copies (PX dots) of the labelled photos, for step 4: these are the business's own pictures, seen by
                   nobody but the model on this computer
    checked.json   that the try went well, and with which files
`see learn --forget` throws all of it away.

THE PICTURE TOOL. On a Mac this computer builds it itself. Anywhere else the match is not available, unless see.match_helper names a
program of the business's own that speaks the same words (the top of see_prints.swift says them). The numbers of one tool are
never compared with those of another: what was learned names the tool's version.
"""
import base64
import hashlib
import io
import json
import math
import os
import re
import shutil
import subprocess
import sys
import threading
import time
from pathlib import Path

from . import photo_measure
from .photo_look import NONE, NOT_SURE

TOOL_SOURCE = Path(__file__).resolve().parent / "see_prints.swift"
FOLDER, LEARNED, PHOTOS, MARK = "match", "learned.npz", "photos", "checked.json"
LAYOUT = 1                     # of learned.npz: another layout is learned again, never guessed at
PX = 320                       # the size of the copies the model is shown
COPY_PX = 1024                 # what the website sends the reader; the picture tool reads no larger
COPY_MAX = 300_000             # bytes: a copy of PX dots is 15 to 40 KB; anything larger is not one
ENOUGH = 0.9                   # less than this share of the copies in place: the match is not used
SECONDS = 3.0                  # the longest the picture tool may take for a photo (warm: a third of a second)
SECONDS_MIN = 1.0              # less than this left for it: not tried
VIEWS = 22                     # the whole picture, 9 larger parts of it and 12 smaller ones
DIM_LEAST, DIM_MOST = 64, 4096
TURNED_MAX = 4_000_000         # bytes: a photo of COPY_PX dots that the tool put upright is 200 to 500 KB
PIECE_MAX = 1_500_000          # bytes: a piece the tool cut out is 50 to 200 KB
EACH = 3                       # a second look between two kinds: photos of each
SAY = 1.2                      # what the model's word for a kind weighs beside the numbers' scores, which run from about -1 to 1
SAY_CATCH_ALL = 0.3            # and its "anything else of the sort" (photo_look.kinds[].catch_all), which it says too lightly
PARTS_FEATURES = 6
_ID = re.compile(r"^[0-9a-f]{16}\Z")
_ANSWERS = re.compile(r"^(?:[a-z][a-z0-9_]{0,31}=[a-z][a-z0-9_]{0,31}(?:;(?!\Z)|\Z)){0,8}\Z")
FIRST = ("{N} example photos come first, each with what is true of it. They are photos of our own work, and NOT the photo to fill "
         "the form for: that is the LAST one. It shows one of two things: {A}, or {B}. Compare it with the examples, and for "
         "main_kind choose between these two only.")
PHOTO_LAST = "\n\nThe photo to fill the form for:"


def photo_numbers(prints):
    """One row from a photo's prints [VIEWS, dim]: the whole photo, the larger parts' mean, the smaller parts' mean and the
    strongest of all, each view first brought to length 1."""
    import numpy as np
    x = np.asarray(prints, dtype=np.float32)
    x = x / np.maximum(np.linalg.norm(x, axis=-1, keepdims=True), 1e-6)
    return np.concatenate([x[0], x[1:10].mean(0), x[10:VIEWS].mean(0), x.max(0)])


def parts_features(ratio, seen):
    """A box's shape and the parts counted in it, as Learned.parts() weighs them. ratio: how many times as wide as tall; seen:
    photo_measure.measure's (count, agree), or None."""
    r = math.log(min(20.0, max(0.05, float(ratio))))
    told = bool(seen) and seen[1] >= photo_measure.AGREE and seen[0] > 1
    c = math.log(seen[0]) - 1.6 if told else 0.0
    return [r, r * r, float(told), c, c * c, c * r]


class Learned:
    """learned.npz (its bytes): the labelled photos as numbers, and how to compare a new one with them. ValueError for a file
    that is not whole. Its arrays:

    layout        LAYOUT
    made          views, dim and version of the picture tool the numbers are of
    ids, kinds, answers, place    one a photo: its id, its own kind (or none), its labels ("state=planted;pot=wood"), and a
                                  number that photos of one place share
    columns       the kinds that have a score; aside: those that are a catch-all; like: [kind, the column it is compared as]
    mean, weight, bias            the scores: (numbers - mean) @ weight + bias
    z, z_mean, basis              how alike two photos are
    up_mean, up_weight, up_bias, up_least      which way up a photo stands
    parts, parts_mean, parts_scale, parts_weight, parts_share    the kinds told apart by shape and number of parts (or none)
    box_off, box_wide, sizes_ok   how far off the model's boxes are, and whether sizes may be said
    """

    def __init__(self, data):
        import numpy as np
        self.np = np
        with np.load(io.BytesIO(data), allow_pickle=False) as f:
            a = {k: f[k] for k in f.files}
        if int(a["layout"]) != LAYOUT:
            raise ValueError("learned")
        self.made = tuple(int(x) for x in a["made"])
        self.ids, self.kinds, self.answers = ([str(x) for x in a[k]] for k in ("ids", "kinds", "answers"))
        self.place = a["place"].astype(np.int64)
        self.columns, self.aside = [str(x) for x in a["columns"]], {str(x) for x in a["aside"]}
        self.like = {str(k): str(c) for k, c in a["like"].reshape(-1, 2)}
        for k in ("mean", "weight", "bias", "z", "z_mean", "basis", "up_mean", "up_weight", "up_bias", "up_least"):
            setattr(self, k, a[k].astype(np.float32))
        self.parts_kinds = [str(x) for x in a["parts"]]
        for k in ("parts_mean", "parts_scale", "parts_weight", "parts_share"):
            setattr(self, k, a[k].astype(np.float64))
        self.box_off, self.box_wide = (tuple(float(x) for x in a[k]) for k in ("box_off", "box_wide"))
        self.sizes_ok = bool(int(a["sizes_ok"]))
        n, dim, c, p = len(self.ids), self.made[1], len(self.columns), len(self.parts_kinds)
        numbers = (self.mean, self.weight, self.bias, self.z, self.z_mean, self.basis, self.up_mean, self.up_weight, self.up_bias,
                   self.up_least, self.parts_mean, self.parts_scale, self.parts_weight, self.parts_share)
        if not (n and c >= 2 and self.made[0] == VIEWS and DIM_LEAST <= dim <= DIM_MOST and len(set(self.columns)) == c
                and n == len(set(self.ids)) == len(self.kinds) == len(self.answers) == len(self.place) == len(self.z)
                and self.mean.shape == self.z_mean.shape == (4 * dim,) and self.weight.shape == (4 * dim, c)
                and self.bias.shape == (c,) and self.z.ndim == 2 and self.basis.shape == (4 * dim, self.z.shape[1])
                and self.up_mean.shape == (dim,) and self.up_weight.shape == (dim, 4)
                and self.up_bias.shape == self.up_least.shape == (4,) and float(self.up_least[1:].min()) > 0
                and (not p or (p >= 2 and set(self.parts_kinds) <= set(self.columns) and self.parts_mean.shape == (PARTS_FEATURES,)
                               and self.parts_scale.shape == (PARTS_FEATURES,) and float(self.parts_scale.min()) > 0
                               and self.parts_weight.shape == (PARTS_FEATURES + 1, p) and self.parts_share.shape == (p,)
                               and float(self.parts_share.min()) > 0))
                and len(self.box_off) == len(self.box_wide) == 2 and min(self.box_wide) > 0
                and all(np.isfinite(x).all() for x in numbers) and self.aside <= set(self.columns)
                and set(self.like.values()) <= set(self.columns) and not set(self.like) & set(self.columns)
                and all(_ID.match(i) for i in self.ids) and all(_ANSWERS.match(x) for x in self.answers)
                and all(self.column(k) for k in self.kinds)):
            raise ValueError("learned")
        self.of = np.array([self.columns.index(self.column(k)) for k in self.kinds])

    def column(self, kind):
        """The kind whose score this one goes by: its own, or that of the kind it looks like; None for one the photos know
        nothing of."""
        return kind if kind in self.columns else self.like.get(kind)

    def turn(self, ways):
        """How many quarters to the right the photo must be turned to stand upright (0 to 3). ways: the numbers of the whole
        picture as it came and turned one, two and three quarters to the right [4, dim]; None (not had): 0. Each of the four
        says how far it is from upright itself, and they must agree: 0 unless together they say another turn by that turn's
        up_least (a photo that leans stands on its side no more than upright)."""
        np = self.np
        if ways is None:
            return 0
        needs = turn_needs(np, ways, self.up_mean, self.up_weight, self.up_bias)
        sure = [t for t in (1, 2, 3) if needs[t] - needs[0] >= self.up_least[t]]
        return max(sure, key=lambda t: needs[t]) if sure else 0

    def parts(self, ratio, seen):
        """How well each of the kinds with evenly spaced parts fits a thing of this shape and so many parts: {kind: a number},
        larger fits better, as settle() weighs it; None when that was not learned."""
        if not self.parts_kinds:
            return None
        fits = parts_fit(self.np, self.np.array([parts_features(ratio, seen)]), self.parts_mean, self.parts_scale,
                         self.parts_weight, self.parts_share)[0]
        return {k: float(v) for k, v in zip(self.parts_kinds, fits)}

    def scores(self, x):
        """How much a photo's numbers look like each of the columns (larger is more alike)."""
        return (x - self.mean) @ self.weight + self.bias

    def alike(self, x):
        """How much a photo looks like each of the labelled photos (1 is the same photo)."""
        z = (x - self.z_mean) @ self.basis
        return self.z @ (z / max(float(self.np.linalg.norm(z)), 1e-9))

    def order(self, scores, like, may):
        """The columns, the likeliest first: how much the photo looks like the kind, and like the most alike photo of it. may:
        which of the photos may help (a kind none of whose photos may is left out)."""
        best = {}
        for i in self.np.flatnonzero(may):
            k = int(self.of[i])
            best[k] = max(best.get(k, -1.0), float(like[i]))
        return [self.columns[k] for k in sorted(best, key=lambda k: -(float(scores[k]) + best[k]))]

    def two(self, like, may, kinds):
        """The places of the EACH most alike photos of either of two kinds, the most alike last. Look-alikes under a name of
        their own are not among them: the model is to choose between these two names."""
        got = []
        for k in kinds:
            own = [i for i in self.np.flatnonzero(may) if self.kinds[i] == k]
            got += sorted((float(like[i]), int(i)) for i in own)[-EACH:]
        return [i for _v, i in sorted(got)]


def turn_needs(np, ways, mean, weight, bias):
    """What the four positions of a picture say together: how much it needs each of the four turns."""
    v = np.asarray(ways, dtype=np.float32)
    v = v / np.maximum(np.linalg.norm(v, axis=1, keepdims=True), 1e-6)
    s = (v - mean) @ weight + bias                             # [the turn it has, the turn it still needs]
    return [float(np.mean([s[k, (t - k) % 4] for k in range(4)])) for t in range(4)]


def parts_fit(np, features, mean, scale, weight, share):
    """[photos, kinds]: the logarithm of how likely each kind is by shape and parts, half of how common it was taken off."""
    f = (features - mean) / scale
    s = np.hstack([f, np.ones((len(f), 1))]) @ weight
    p = np.exp(s - s.max(1, keepdims=True))
    p = p / p.sum(1, keepdims=True)
    return np.log(p + 1e-3) - 0.5 * np.log(share)


# ---------------------------------------------------------------------------------------------- the second look
def _named(kind, look):
    words = look.none_words() if kind == NONE else next((k["look"] for k in look.kinds if k["key"] == kind), "")
    return "%s (%s)" % (kind, words) if words else kind


def example_words(kind, answers, look):
    """What is said with one of the labelled photos: its kind, its labels, and the pack's words for them."""
    said, shows = ["main_kind = %s" % kind], [_named(kind, look)]
    for one in answers.split(";") if answers else ():
        q, _, a = one.partition("=")
        option = next((o for x in look.questions if x["key"] == q for o in x["options"] if o["key"] == a), None)
        if option is not None:                                   # an answer the pack no longer has says nothing
            said.append("%s = %s" % (q, a))
            if option["look"]:
                shows.append("%s: %s" % (q, option["look"]))
    return "%s. It shows %s." % (", ".join(said), "; ".join(shows).rstrip("."))


def content(two, examples, look, sharp, small):
    """What the model is sent for its second look: between which two kinds, examples [(their words, their data URL)], then the
    form in the words it was asked in first (`sharp`: those that go with the pack's example photos), then the photo."""
    first = FIRST.replace("{N}", str(len(examples))).replace("{A}", _named(two[0], look)).replace("{B}", _named(two[1], look))
    parts = [{"type": "text", "text": first}]
    for n, (words, url) in enumerate(examples, 1):
        parts += [{"type": "text", "text": "Example %d: %s" % (n, words)}, {"type": "image_url", "image_url": {"url": url}}]
    return parts + [{"type": "text", "text": look.form(sharp) + PHOTO_LAST}, {"type": "image_url", "image_url": {"url": small}}]


def narrowed(schema, kinds):
    """The form's schema with main_kind held to these kinds."""
    s = json.loads(json.dumps(schema))
    s["schema"]["properties"]["main_kind"]["enum"] = list(kinds)
    return s


def settle(form, scores, learned, look, parts=None):
    """The form the model filled in, with the kind the model and the numbers name together: the column with the highest score once
    the model's own has SAY added (SAY_CATCH_ALL for a catch-all); and where that is one of the kinds told apart by their parts,
    and those are known (parts: Learned.parts), the one of them they fit best too. Most often that is the model's, and the form
    comes back as it was; where it is another, what hangs on the kind is brought in line."""
    said, col = form["main_kind"], learned.column(form["main_kind"])
    if col is None and said != NOT_SURE:
        return form                                              # the photos know nothing of this kind
    s = {k: float(v) for k, v in zip(learned.columns, scores)}
    if col is None and NONE not in s and max(s.values()) <= 0:
        return form                                              # nor whether there is anything at all, and say nothing clearly
    if col is not None:
        s[col] += SAY_CATCH_ALL if col in learned.aside else SAY
    kind = max(learned.columns, key=lambda k: s[k])
    if parts and kind in parts:
        kind = max(parts, key=lambda k: s[k] + parts[k])
    if kind == col:
        return form
    if kind == NONE:
        return dict(form, main_kind=NONE, kinds_seen=[], count=0, **{q["key"]: NONE for q in look.questions})
    out = dict(form, main_kind=kind, count=max(1, form["count"]), kinds_seen=[kind] + [k for k in form["kinds_seen"] if k != kind][:5])
    if said in (NONE, NOT_SURE):                                 # its questions were not asked of anything
        out.update({q["key"]: NOT_SURE for q in look.questions})
    return look.check(out) or form


# ---------------------------------------------------------------------------------------------- the match on this computer
def _sha(data):
    return hashlib.sha256(data).hexdigest()


def _head(p):
    """The tool's first line as JSON, and the bytes after it. ValueError: failed | picture | reader."""
    head, _nl, body = (p.stdout or b"").partition(b"\n")
    try:
        j = json.loads(head.decode("utf-8", "replace"))
    except (ValueError, RecursionError):
        raise ValueError("failed") from None
    if not isinstance(j, dict) or j.get("ok") is not True:
        why = j.get("why") if isinstance(j, dict) else None
        raise ValueError(why if why in ("picture", "reader") else "failed")
    return j, body


def _whole(v, least, most):
    return isinstance(v, int) and not isinstance(v, bool) and least <= v <= most


class Matcher:
    """The match on this computer. home: HUB_HOME/see. own: the settings' see.match_helper (a path, or a list), or nothing for the
    tool built here. Whatever cannot be had is a ValueError with one word."""

    def __init__(self, home, own="", run=None, folder=FOLDER):
        self.home, self.folder = Path(home), Path(home) / folder
        self.own = own
        self._run = run or subprocess.run                  # the tests stand in for the picture tool here
        self._lock = threading.Lock()
        self._learned, self._key, self._sha = None, None, ""       # learned.npz once read, the file it was read from, its hash
        self._there, self._there_key = None, None                  # which copies are in place, and the folder's own time

    # ---- the picture tool
    def tool(self):
        return self.home / "bin" / "see-prints"

    def command(self):
        """The tool as it is run: the program the settings name, else the one built here."""
        return list(self.own) if isinstance(self.own, list) else [self.own] if self.own else [str(self.tool())]

    def tool_state(self):
        """"ready"; of the one built here also "missing" and "stale" (built from another version of its source); "not_available"
        where it can't be built and the settings name no program."""
        if self.own:
            return "ready" if shutil.which(self.command()[0]) else "missing"
        t = self.tool()
        if not (t.is_file() and os.access(t, os.X_OK)):
            return "missing" if sys.platform == "darwin" else "not_available"
        try:
            return "ready" if t.with_name(t.name + ".sha").read_text().strip() == _sha(TOOL_SOURCE.read_bytes()) else "stale"
        except OSError:
            return "stale"

    def _call(self, args, image, seconds):
        try:
            return self._run(self.command() + args, input=image, capture_output=True, timeout=seconds)
        except subprocess.TimeoutExpired:
            raise ValueError("time") from None
        except OSError:
            raise ValueError("tool") from None

    def prints(self, image, seconds, turn=None):
        """The tool on one picture: (its version (views, dim, version), [VIEWS, dim] numbers, the picture in grey [height, width]
        or None, the numbers of the whole picture in its four positions [4, dim] or None, and a JPEG of it or None). turn: turned
        so many quarters to the right first (0 to 3), and the JPEG comes too; None: as it came, without one. The four positions
        come only with a picture that was not turned. ValueError: tool | time | picture | reader | failed."""
        import numpy as np
        j, body = _head(self._call([] if turn is None else ["--turn", str(int(turn))], image, max(0.5, seconds)))
        dim, ways, size, jpeg = j.get("dim"), j.get("turns"), j.get("grey"), j.get("jpeg")
        if j.get("views") != VIEWS or not _whole(dim, DIM_LEAST, DIM_MOST) or not _whole(j.get("revision"), 0, 10 ** 9) \
                or len(body) < VIEWS * dim * 4:
            raise ValueError("failed")
        n = VIEWS * dim * 4
        x = np.frombuffer(body[:n], dtype="<f4").reshape(VIEWS, dim)
        if not np.isfinite(x).all() or not np.abs(x).sum(1).all():
            raise ValueError("failed")
        grey = four = copy = None                           # without them the photo is matched all the same, as it came
        if ways in (0, 3) and _whole(ways, 0, 3) and _whole(jpeg, 0, TURNED_MAX) and isinstance(size, list) and len(size) == 2 \
                and all(_whole(v, 0, COPY_PX) for v in size):
            m, dots = n + ways * dim * 4, size[0] * size[1]
            if len(body) == m + dots + jpeg:
                if ways:
                    four = np.concatenate([x[:1], np.frombuffer(body[n:m], dtype="<f4").reshape(3, dim)])
                    four = four if np.isfinite(four).all() and np.abs(four).sum(1).all() else None
                if dots:
                    grey = np.frombuffer(body[m:m + dots], dtype=np.uint8).reshape(size[1], size[0])
                copy = body[m + dots:] if jpeg and body[m + dots:].startswith(b"\xff\xd8\xff") else None
        return (VIEWS, dim, j["revision"]), x, grey, four, copy

    def cut(self, image, area, seconds):
        """A piece of the picture, enlarged for the model, as a data URL. area: (x1, y1, x2, y2) in thousandths of the picture.
        ValueError: tool | time | failed."""
        j, body = _head(self._call(["--cut"] + [str(int(v)) for v in area], image, max(0.3, seconds)))
        if not _whole(j.get("jpeg"), 1, PIECE_MAX) or j["jpeg"] != len(body) or not body.startswith(b"\xff\xd8\xff"):
            raise ValueError("failed")
        return "data:image/jpeg;base64," + base64.b64encode(body).decode()

    # ---- what was learned
    def photos(self):
        return self.folder / PHOTOS

    def photo(self, name):
        return self.photos() / (name + ".jpg")

    def learned(self):
        """learned.npz, read once (again when the file changes). ValueError: none | learned."""
        p = self.folder / LEARNED
        try:
            st = p.stat()
        except OSError:
            raise ValueError("none") from None
        try:
            key = (st.st_mtime_ns, st.st_size, st.st_ino)
            with self._lock:
                if self._key != key:
                    data = p.read_bytes()
                    self._learned, self._sha = Learned(data), _sha(data)
                    self._key, self._there_key = key, None
                return self._learned
        except Exception:                                   # noqa: BLE001 -- a file that is not ours: never a word of it
            raise ValueError("learned") from None

    def there(self):
        """Which of the labelled photos have their small copy here (looked at again when the folder changes)."""
        got = self.learned()
        try:
            st = self.photos().stat()
            key = (st.st_mtime_ns, st.st_ino)
            with self._lock:
                if self._there_key != key:
                    names = set(os.listdir(self.photos()))
                    self._there = got.np.array([i + ".jpg" in names for i in got.ids])
                    self._there_key = key
                return self._there
        except OSError:
            raise ValueError("photos") from None

    def ver(self):
        """What was learned, in six letters: another learning is another version."""
        self.learned()
        return "m" + self._sha[:6]

    def state(self, look):
        """"ready", or what is missing: "none" (nothing was learned here), "learned" (its file can't be used), "tool", "kinds" (the
        pack no longer has a kind the photos are named with), "photos" (too few copies), "check" (`see learn` has not gone well
        with these files)."""
        try:
            got = self.learned()
            if self.tool_state() != "ready":
                return "tool"
            if not (set(got.kinds) | set(got.columns)) <= {k["key"] for k in look.kinds} | {NONE}:
                return "kinds"
            if float(self.there().mean()) < ENOUGH:
                return "photos"
        except ValueError as e:
            return str(e)
        try:
            j = json.loads((self.folder / MARK).read_text(encoding="utf-8"))
            return "ready" if isinstance(j, dict) and all(j.get(k) == v for k, v in self._these().items()) else "check"
        except (OSError, ValueError):
            return "check"

    def _these(self):
        self.learned()
        return {"learned": self._sha, "tool": _sha(json.dumps(self.command()).encode() if self.own else TOOL_SOURCE.read_bytes())}

    def checked(self, **more):
        """The try went well with these very files: the match may be used."""
        f = self.folder / MARK
        tmp = f.with_name(f.name + ".new")
        tmp.write_text(json.dumps(dict(more, **self._these(), when=time.strftime("%Y-%m-%d %H:%M:%S"))) + "\n", encoding="utf-8")
        os.chmod(tmp, 0o600)
        os.replace(tmp, f)

    def tried(self):
        """(photos tried, named right with the match, and without it), as `see learn` found; None when that is not known."""
        try:
            j = json.loads((self.folder / MARK).read_text(encoding="utf-8"))
            got = tuple(j.get(k) for k in ("tried", "right", "without"))
        except (OSError, ValueError, AttributeError):
            return None
        return got if all(_whole(v, 0, 10 ** 6) for v in got) else None

    # ---- one photo
    def match(self, image, seconds, leave=None, scores=None):
        """This photo's Match. leave and scores are for `see learn`, which tries the business's own photos: no photo of that place
        may help, and the scores are those worked out without it."""
        if seconds < SECONDS_MIN:
            raise ValueError("time")
        end = time.monotonic() + min(SECONDS, seconds)
        got, may, ver = self.learned(), self.there(), self.ver()
        if float(may.mean()) < ENOUGH:
            raise ValueError("photos")
        if leave is not None:
            may = may & (got.place != leave)
        made, x, grey, ways, _copy = self.prints(image, end - time.monotonic())
        turn, upright = got.turn(ways) if made == got.made else 0, None
        if turn:                                            # sideways or upside down: read again as it should stand
            made, x, grey, _none, upright = self.prints(image, end - time.monotonic(), turn)
            if not upright:
                raise ValueError("failed")
        if made != got.made:                                # another version of the tool: its numbers are not comparable
            raise ValueError("failed")
        x = photo_numbers(x)
        scores = got.scores(x) if scores is None else scores
        like = got.alike(x)
        rank = got.order(scores, like, may)
        if len([k for k in rank if k not in got.aside]) < 2:
            raise ValueError("photos")
        return Match(self, got, [float(v) for v in scores], rank, like, may, grey, turn, upright, ver)

    def url(self, name):
        """One small copy as a data URL; None when it cannot be read or is not a small JPEG."""
        try:
            with open(self.photo(name), "rb") as f:
                data = f.read(COPY_MAX + 1)
        except OSError:
            return None
        if len(data) > COPY_MAX or not data.startswith(b"\xff\xd8\xff"):
            return None
        return "data:image/jpeg;base64," + base64.b64encode(data).decode()


class Match:
    """What the match found for one photo: scores (in the columns' order), rank (the kinds, the likeliest first), the photo itself
    in grey, for photo_measure.py (None: it could not be had); and, when the photo did not stand upright, how many quarters to
    the right it was turned, and its upright picture (a JPEG), which the model is shown in its place."""

    def __init__(self, matcher, learned, scores, rank, like, may, grey=None, turn=0, image=None, ver=""):
        self.matcher, self.learned, self.scores, self.rank, self._like, self._may = matcher, learned, scores, rank, like, may
        self.ver = ver
        self.grey, self.turn, self.image = grey, turn, image if turn else None

    def second(self, said, look):
        """(two kinds, their examples [(words, data URL)]) for the model's second look: the kind it said and the one the numbers
        put first. A model that was not sure, or said no more than a catch-all: the numbers' first two. None when the two are
        the same, when both are told apart by their shape and parts, when the photos know nothing of the kind it said, or when
        not a photo of each can be shown."""
        got = self.learned
        rank = [k for k in self.rank if k not in got.aside]
        col = got.column(said)
        if col is None and said != NOT_SURE:
            return None
        two = [rank[1] if col is None or col in got.aside else col, rank[0]]
        if two[0] == two[1] or set(two) <= set(got.parts_kinds):
            return None
        some = [(i, self.matcher.url(got.ids[i])) for i in got.two(self._like, self._may, two)]
        some = [(i, url) for i, url in some if url]                # one that cannot be read is left out
        if {got.kinds[i] for i, _url in some} != set(two):
            return None
        return two, [(example_words(got.kinds[i], got.answers[i], look), url) for i, url in some]
