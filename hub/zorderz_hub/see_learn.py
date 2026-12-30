"""`python -m zorderz_hub see learn FOLDER`: the match (see_match.py), made on this computer from photos of the business's own.

YOUR PHOTOS, one folder for each kind the pack names (catalog.yml, photo_look.kinds), by its key or by its label. A folder may be a
link to one elsewhere:

    my photos/
      with_back/                  photos that show mainly this kind
      no_back/
      no_back/north side/         a folder inside is one place: a job, a customer, a visit
      none/                       photos without any of the kinds: whatever else people send

    python -m zorderz_hub see learn "my photos"

Or the list you have for the Media app (Photo reader, "Names for photos you have already"), beside a copy of the website's
uploads folder:

    python -m zorderz_hub see learn uploads --list names.csv

    The list is a CSV whose first line names its columns. photo and kind are needed: a path inside uploads (2026/03/porch.jpg), or
    the first 12 letters of that path's SHA-1. A column for each question of the look, by its key or its label, is used too, and
    two more may be there: size (60 x 90 cm, or any other way the Media app takes), and place, any word or number that photos
    of one place share. A line that takes a name off ("off" for a kind) is passed over.

HOW MANY. A kind needs 8 photos, and learns more from 30 or 50, of many places. A kind with fewer is left to the model
alone, as it is without the match, or takes part under another one it looks like (photo_look.kinds[].looks_like). Photos of
none of the kinds are worth as much as the others: without them the match never says that there is nothing. It learns from
3,000 photos at most: of more it takes as many of each kind as fit, and says how many are left out.

WHAT IT DOES. It turns each photo into numbers with this computer's own picture reading, learns which way up they stand and what
each kind looks like, and makes small copies of the photos for the model to be shown. Then it tries itself: every photo is looked
at as if it, and every other photo of its place, had never been seen; and some of them are read with the model, once with the
match and once without. Only when that names at least as many right as without it is the match used, from the next photo on. One that
is in use already stays until then, and stays when the new one does not go well or is stopped halfway.

PRIVATE. What is kept is in <hub home>/see/match, for this account only, and see_match.py says what: numbers and labels, and the
small copies. No name, folder, address, or date of a photo is kept or printed. Your folder is only read. `see learn --forget`
throws the match away; `"match": "off"` under `see` in the hub's settings leaves it unused. One run at a time: a second one says so
and ends. What a run leaves behind that was killed halfway is thrown away when the hub starts, or by the next `see` command.
"""
import base64
import contextlib
import csv
import errno
import hashlib
import io
import math
import os
import re
import shutil
import threading
import time
import types
import unicodedata
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

from . import photo_measure, photo_size, see, see_match
from .photo_look import NONE, NOT_SURE
from .reading import Refused, model_of

SUFFIXES = (".jpg", ".jpeg", ".png", ".heic")
FILE_MOST = 64 * 1024 * 1024         # bytes: the picture tool reads no more
KIND_LEAST = 8                       # photos of a kind, or it is not told apart by looks
PHOTOS_MOST = 3000                   # more teach little, and take long: then as many of each kind as fit
AT_ONCE = 4                          # photos in the picture tool at a time
READ_SECONDS = 60
SAME_VIEW = 0.25                     # two photos that are this much nearer to each other than either is to NEAR others show the same
NEAR = 10                            #   thing from the same spot: one place, when nobody said where they are from
FOLDS = 5
LOCK = "match.lock"                  # an empty file, in the reader's folder
OWN_FILES = re.compile(r"(?:learned|new)\.npz|checked\.json(?:\.new)?|\.DS_Store")
STRENGTHS = (0.003, 0.01, 0.03, 0.1, 0.3, 1.0, 3.0)      # how much the scores are held back; the best on photos left out is taken
Z_MOST = 128                         # numbers a photo keeps for the likeness
UP_FLOOR = (0.0, 0.3, 0.15, 0.3)     # how clearly a photo must stand wrong before it is turned: a quarter, a half, a quarter
UP_WRONG_MOST = 0.02                 # turned though they stood right, more than this share: nothing is ever turned
UP_RIGHT_LEAST = 0.6                 # nor when fewer than this share of those that stand wrong are put right
UP_NEVER = 9.0
STAND_WRONG_MOST = 0.1               # more of the business's photos than this seem to stand wrong: it cannot tell
SAME_PHOTO = 0.99                    # how alike this computer must find a photo and its own numbers, read again
TRY_N, TRY_LEAST, TRY_MOST = 24, 8, 200
TRY_SECONDS = 13                     # what the website's 15 seconds leave the look after the first form
BOXES_MOST = 60                      # photos of a measured kind whose box the model is asked for
BOXES_LEAST = 8                      # and as many are needed to learn from
SIZES_LEAST = 12                     # photos of a known size, to learn how far off the boxes are
SIZE_WRONG_MOST = 0.25               # more sizes wrong than this share of the right ones: none is said


class Stop(Exception):
    """It cannot be done, in a sentence for the person at the computer."""


# ---------------------------------------------------------------------------------------------- the photos
def _photo(path, kind, place="", answers="", size="", no_size=""):
    """size: as photo_size keeps it; no_size: why there is none though something is written: unread | round."""
    return types.SimpleNamespace(path=path, kind=kind, place=place, answers=answers, size=size, no_size=no_size, id="")


def _files(folder, root):
    """The photos in a folder and in all that is in it, also behind links. One that leads round in a circle is passed over: back to
    a folder that was looked at, or to one that holds `root`, the folder all of it is in."""
    seen, got = set(), []
    root = os.path.realpath(root)
    for here, folders, names in os.walk(folder, followlinks=True):
        real = os.path.realpath(here)
        if real in seen or os.path.islink(here) and Path(root).is_relative_to(real):
            folders[:] = []
            continue
        seen.add(real)
        got += [Path(here) / n for n in names if not n.startswith(".") and os.path.splitext(n)[1].lower() in SUFFIXES]
    return sorted(p for p in got if p.is_file())


def from_folders(look, folder):
    """[photos], and how many folders carry no kind's name."""
    got, strange = [], 0
    for d in sorted(folder.iterdir()):
        if not d.is_dir() or d.name.startswith("."):
            continue
        kind = look.kind_named(d.name) or look.kind_named(re.sub(r"^kind[-_ ]", "", d.name, flags=re.I))
        if not kind:
            strange += 1
            continue
        for p in _files(d, folder):
            inside = p.relative_to(d).parts
            got.append(_photo(p, kind, place=inside[0] if len(inside) > 1 else ""))
    return got, strange


def _print_of(rel):
    return hashlib.sha1(rel.encode("utf-8", "replace")).hexdigest()[:12]


def _prints_of(rel):
    """The fingerprints a file of the uploads folder may be listed under: its own path's and, for one WordPress made smaller or
    turned ("porch-scaled.jpg"), that of the file it was made from. A Mac may write a letter's accent its own way."""
    out = set()
    for r in {rel, unicodedata.normalize("NFC", rel)}:
        out |= {_print_of(r), _print_of(re.sub(r"-(?:scaled|rotated)(\.[A-Za-z0-9]+)\Z", r"\1", r))}
    return out


def _listed(v):
    """A photo as the list names it, as a fingerprint; "" for none."""
    v = v.strip()
    if re.match(r"^[0-9a-fA-F]{12,40}\Z", v):
        return v[:12].lower()
    m = re.search(r"/uploads/(?:sites/\d+/)?(.+)\Z", v)
    v = (m.group(1) if m else v).replace("\\", "/").lstrip("/")
    return _print_of(unicodedata.normalize("NFC", v)) if re.match(r"^.{1,400}\.[A-Za-z0-9]{2,5}\Z", v) else ""


def from_list(look, folder, listing):
    """[photos], how many lines name no kind, and how many a photo that is not in the folder. A size is read as the Media app reads
    it, and one that is not used says why (_photo)."""
    try:
        text = listing.read_text(encoding="utf-8-sig")
    except (OSError, ValueError):
        raise Stop("That list could not be read: it has to be a CSV file in UTF-8.") from None
    first = text.split("\n", 1)[0]
    rows = list(csv.reader(io.StringIO(text), delimiter=max(",;\t", key=first.count)))
    names = {"photo": "photo", "file": "photo", "path": "photo", "fingerprint": "photo", "kind": "kind", "size": "size", "place": "place"}
    cols = {}
    for i, h in enumerate(rows[0] if rows else ()):
        h = h.strip().casefold()
        q = next((q["key"] for q in look.questions if h and h in (q["key"].casefold(), q["label"].casefold())), None)
        if h in names:
            cols.setdefault(names[h], i)
        elif q:
            cols.setdefault("q:" + q, i)
    if "photo" not in cols or "kind" not in cols:
        raise Stop("The list's first line has to name its columns, and among them photo and kind.")
    here = {}
    for p in _files(folder, folder):
        rel = p.relative_to(folder).as_posix()
        for r in {rel, re.sub(r"^(?:.*/)?uploads/(?:sites/\d+/)?", "", rel)}:
            for f in _prints_of(r):
                here.setdefault(f, p)
    got, no_kind, no_photo = [], 0, 0
    for row in rows[1:]:
        cell = {k: row[i].strip() if i < len(row) else "" for k, i in cols.items()}
        if not any(cell.values()) or cell["kind"].casefold() == "off":       # an empty line; a name that was taken off
            continue
        kind, path = look.kind_named(cell["kind"]), here.get(_listed(cell["photo"]))
        no_kind += not kind
        no_photo += bool(kind) and path is None
        if not kind or path is None:
            continue
        said = []
        for q in look.questions if kind != NONE else ():
            v = cell.get("q:" + q["key"], "").casefold()
            a = next((o["key"] for o in q["options"] if v and v in (o["key"].casefold(), o["label"].casefold())), None)
            said += ["%s=%s" % (q["key"], a)] if a else []
        size = look.reader.read(cell.get("size", ""))
        why = "unread" if size is None else "round" if photo_size.is_round(size) else ""
        got.append(_photo(path, kind, cell.get("place", ""), ";".join(said), "" if why else size, why))
    return got, no_kind, no_photo


def known(photos):
    """Each photo once, known by its bytes: ([photos], how many stand under two kinds and are left out, how many can't be read or
    are too large)."""
    by, unread = {}, 0
    for p in photos:
        try:
            if not 0 < p.path.stat().st_size <= FILE_MOST:
                raise OSError
            p.id = hashlib.sha1(p.path.read_bytes()).hexdigest()[:16]
        except OSError:
            unread += 1
            continue
        by.setdefault(p.id, []).append(p)
    both = [i for i, ps in by.items() if len({p.kind for p in ps}) > 1]
    return [by[i][0] for i in sorted(by) if i not in both], len(both), unread


def sizes_not_used(look, photos):
    """What a list's sizes are not used for, in a sentence; "" when all are, or when it has none."""
    some = [p for p in photos if p.size or p.no_size]
    if not some:
        return ""
    if not look.measure:
        return "The list's sizes are not used: the pack does not say how things are measured (photo_look.measure)."
    unread, across = (sum(p.no_size == why for p in some) for why in ("unread", "round"))
    other = [p for p in some if p.size and p.kind not in look.measure["kinds"]]
    strange = sum(p.kind in look.measure["kinds"] and p.size not in [r["size"] for r in look.sizes[p.kind]] for p in some if p.size)
    parts = ["%d %s" % (n, one if n == 1 else more) for n, one, more in (
        (unread, *["can't be read (one is written like 60 x 90, 60 x 90 cm, or 12 1/2 x 24 in)"] * 2),
        (across, "is a round one, which is not measured", "are round ones, which are not measured"),
        (len(other), "is of a kind that is not measured", "are of kinds that are not measured"),
        (strange, "is none of the pack's sizes of that kind (photo_look.kinds, sizes)", "are none of the pack's sizes of their kinds "
                                                                                    "(photo_look.kinds, sizes)")) if n]
    if not parts:
        return ""
    return "Of the list's sizes %s. %s not used." % (
        parts[0] if len(parts) == 1 else " and ".join(parts) if len(parts) == 2 else ", ".join(parts[:-1]) + ", and " + parts[-1],
        "It is" if len(parts) == 1 and parts[0].startswith("1 ") else "They are")


def columns_of(look, photos):
    """(the kinds that are told apart by looks, {kind: the one it is compared as}, {kind: photos} of those with too few)."""
    order = [k["key"] for k in look.kinds] + [NONE]
    n = {k: sum(p.kind == k for p in photos) for k in order}
    group = {k: n[k] + sum(n[x] for x, like in look.looks_like.items() if like == k) for k in order if k not in look.looks_like}
    cols = [k for k in order if group.get(k, 0) >= KIND_LEAST and n[k]]
    like = {k: c for k, c in look.looks_like.items() if c in cols}
    return cols, like, {k: n[k] for k in order if n[k] and k not in cols and k not in like}


def as_many_as_fit(photos, most=PHOTOS_MOST):
    """All of them, or of each kind no more than fit: those come by their hash, so the same ones every time."""
    kinds = {}
    for p in photos:
        kinds.setdefault(p.kind, []).append(p)
    cap = max((len(v) for v in kinds.values()), default=0)
    while cap > KIND_LEAST and sum(min(cap, len(v)) for v in kinds.values()) > most:
        cap -= 1
    return [p for v in kinds.values() for p in v[:cap]]


# ---------------------------------------------------------------------------------------------- learning
def places_of(np, told, whole):
    """A number for each photo, the same for photos of one place: those that were told the same, and, where nobody said, those
    that show the same view. How alike that is depends on the photos: many pictures of one product are all much alike, so two of
    them count as one view only when they are far nearer to each other than either is to its NEARth nearest. whole: the numbers
    of each whole picture, of length 1."""
    n = len(told)
    root = list(range(n))

    def top(i):
        while root[i] != i:
            root[i] = root[root[i]]
            i = root[i]
        return i
    first = {}
    for i, t in enumerate(told):
        if t:
            root[top(i)] = top(first.setdefault(t, i))
    if n > 2:
        apart = np.clip(1.0 - (whole @ whole.T).astype(np.float64), 0.0, None)
        near = np.partition(apart, min(NEAR, n // 2), axis=1)[:, min(NEAR, n // 2)]      # (a photo is its own nearest)
        for i, j in zip(*np.nonzero(apart < SAME_VIEW * np.minimum(near[:, None], near[None, :]))):
            if i < j and not (told[i] and told[j]):
                root[top(int(i))] = top(int(j))
    numbers = {}
    return np.array([numbers.setdefault(top(i), len(numbers)) for i in range(n)])


def folds_of(np, place, of):
    """Which of the FOLDS groups each photo is left out with: a place never stands in two, and each kind is spread over them."""
    total, by_kind = np.zeros(FOLDS), np.zeros((FOLDS, int(of.max()) + 1))
    fold = np.zeros(len(place), int)
    sizes = np.bincount(place)
    for p in sorted(range(len(sizes)), key=lambda p: (-sizes[p], p)):
        mine = np.flatnonzero(place == p)
        kinds = np.bincount(of[mine], minlength=by_kind.shape[1])
        f = min(range(FOLDS), key=lambda f: (by_kind[f, int(np.argmax(kinds))], total[f], f))
        fold[mine] = f
        total[f] += len(mine)
        by_kind[f] += kinds
    return fold


def _fit(np, x, y, w):
    """Ridge regression with weights: a function of its strength -> (mean, weight, bias). Solved in whichever of photos and numbers
    there are fewer."""
    w = w / w.sum()
    mean, bias = w @ x, w @ y
    a, b = (x - mean) * np.sqrt(w)[:, None], (y - bias) * np.sqrt(w)[:, None]
    small = len(a) <= a.shape[1]
    s, u = np.linalg.eigh(a @ a.T if small else a.T @ a)
    s, right = np.maximum(s, 0), u.T @ (b if small else a.T @ b)
    unit = max(float(s.sum()) / max(1, int((s > 1e-9).sum())), 1e-12)

    def at(strength):
        got = u @ (right / (s + strength * unit)[:, None])
        return mean, a.T @ got if small else got, bias
    return at


def _left_out(np, x, y, w, fold, good):
    """The scores of each photo as they are learned without its fold, at the strength that does best so: (scores, strength).
    good(scores): how well they do."""
    out = {t: np.zeros(y.shape) for t in STRENGTHS}
    for f in sorted(set(fold.tolist())):
        rest, mine = fold != f, fold == f
        at = _fit(np, x[rest], y[rest], w[rest])
        for t in STRENGTHS:
            mean, weight, bias = at(t)
            out[t][mine] = (x[mine] - mean) @ weight + bias
    best = max(STRENGTHS, key=lambda t: (round(good(out[t]), 6), t))
    return out[best], best


def learn_kinds(np, x, of, n_columns, fold):
    """What each kind looks like: ({mean, weight, bias}, the scores of each photo without its fold)."""
    n = np.bincount(of, minlength=n_columns)
    w = (len(of) / (n_columns * np.maximum(n, 1))) ** 0.5
    y = np.where(of[:, None] == np.arange(n_columns)[None, :], 1.0, -1.0)
    x = x.astype(np.float64)

    def good(s):
        right = np.argmax(s, 1) == of
        return float(right.mean()) + float(np.mean([right[of == c].mean() for c in range(n_columns)]))
    held, strength = _left_out(np, x, y, w[of], fold, good)
    mean, weight, bias = _fit(np, x, y, w[of])(strength)
    return {"mean": mean, "weight": weight, "bias": bias}, held


def learn_likeness(np, x):
    """The few directions in which the business's photos differ most, each held back by half its strength."""
    mean = x.mean(0)
    a = (x - mean).astype(np.float64)
    s, u = np.linalg.eigh(a @ a.T)
    s, u = s[::-1], u[:, ::-1]
    k = max(1, min(Z_MOST, int((s > s[0] * 1e-9).sum())))
    s = np.sqrt(s[:k])
    basis = a.T @ u[:, :k] / s / np.sqrt(s)
    z = a @ basis
    return {"z_mean": mean, "basis": basis, "z": z / np.maximum(np.linalg.norm(z, axis=1, keepdims=True), 1e-9)}


def _turn_of(np, needs, least):
    """Learned.turn's decision for many photos. needs [photos, 4]."""
    clear = needs - needs[:, :1] >= np.asarray(least)[None, :]
    clear[:, 0] = False
    return np.where(clear.any(1), np.argmax(np.where(clear, needs, -np.inf), 1), 0)


def learn_upright(np, ways, fold):
    """Which way up a photo stands, from the business's own, each in its four positions: ({up_mean, ..}, what each photo needs
    without its fold [photos, 4])."""
    n, _four, dim = ways.shape
    x = (ways / np.maximum(np.linalg.norm(ways, axis=2, keepdims=True), 1e-6)).reshape(4 * n, dim).astype(np.float64)
    turned = np.tile(np.arange(4), n)
    y = np.eye(4)[(-turned) % 4]
    w = np.ones(4 * n)

    def needs(s):
        s = s.reshape(n, 4, 4)
        return np.stack([np.mean([s[:, k, (t - k) % 4] for k in range(4)], 0) for t in range(4)], 1)
    held, strength = _left_out(np, x, y, w, np.repeat(fold, 4),
                               lambda s: float((np.argmax(s, 1) == np.argmax(y, 1)).mean()))
    mean, weight, bias = _fit(np, x, y, w)(strength)
    return {"up_mean": mean, "up_weight": weight, "up_bias": bias}, needs(held)


def upright_limits(np, needs):
    """How clearly a photo must stand wrong before it is turned, so that hardly one of the business's own, which stand right, would
    be: (up_least, the share turned wrongly, the share of those turned on purpose that is put right)."""
    over = needs - needs[:, :1]
    least = [0.0] + [max(UP_FLOOR[t], float(np.quantile(over[:, t], 0.995)) + 0.02) for t in (1, 2, 3)]
    wrongly = float((_turn_of(np, needs, least) != 0).mean())
    right = float(np.mean([(_turn_of(np, np.roll(needs, t, 1), least) == t).mean() for t in (1, 2, 3)]))
    if wrongly > UP_WRONG_MOST or right < UP_RIGHT_LEAST:
        least = [0.0] + [UP_NEVER] * 3
    return least, wrongly, right


def _softmax(np, f, y, k):
    """[features + 1, kinds]: multinomial logistic regression, lightly held back; the last row is what stands alone."""
    x = np.hstack([f, np.ones((len(f), 1))])
    d, t = x.shape[1], np.eye(k)[y]
    b, hold = np.zeros((d, k)), np.r_[np.ones(d - 1), 0.01]
    for _ in range(50):
        s = x @ b
        p = np.exp(s - s.max(1, keepdims=True))
        p /= p.sum(1, keepdims=True)
        g = x.T @ (p - t) + hold[:, None] * b
        h = np.zeros((d * k, d * k))
        for i in range(k):
            for j in range(k):
                h[i * d:(i + 1) * d, j * d:(j + 1) * d] = (x * (p[:, i] * ((i == j) - p[:, j]))[:, None]).T @ x
        h += np.diag(np.tile(hold, k))
        step = np.linalg.solve(h, g.T.ravel()).reshape(k, d).T
        b -= step
        if float(np.abs(step).max()) < 1e-6:
            break
    return b


NO_PARTS = {"parts": [], "parts_mean": [], "parts_scale": [], "parts_weight": [], "parts_share": [], "box_off": photo_measure.OFF,
            "box_wide": photo_measure.WIDE, "sizes_ok": 1}


def learn_parts(np, kinds, features, held, fold):
    """Which of the kinds with evenly spaced parts fits a shape and so many parts. kinds: each photo's place among them; held: its
    scores for them, learned without it. ({parts_mean, ..} or None when it tells them apart no better, right before, right after)."""
    def fit(rows):
        f = features[rows]
        mean, scale = f.mean(0), np.maximum(f.std(0), 1e-3)
        share = np.maximum(np.bincount(kinds[rows], minlength=held.shape[1]) / len(f), 1e-3)
        return mean, scale, _softmax(np, (f - mean) / scale, kinds[rows], held.shape[1]), share
    fits = np.zeros(held.shape)
    for f in sorted(set(fold.tolist())):
        fits[fold == f] = see_match.parts_fit(np, features[fold == f], *fit(fold != f))
    before, after = (int((np.argmax(s, 1) == kinds).sum()) for s in (held, held + fits))
    if after < before:
        return None, before, after
    mean, scale, weight, share = fit(np.ones(len(kinds), bool))
    return {"parts_mean": mean, "parts_scale": scale, "parts_weight": weight, "parts_share": share}, before, after


def learn_boxes(np, counted):
    """How far off the model's boxes are, from photos whose size is known. counted: [(how many times the parts beat, the count in the
    first box, in the second)]. ({box_off, box_wide}, or {} with too few)."""
    def off(n, seen):
        ok = seen and seen[1] >= photo_measure.AGREE and seen[0] > 0
        d = math.log(seen[0] / n) if ok else 9.0
        return d if abs(d) <= photo_measure.APART else None
    rows = [(off(n, one), off(n, two)) for n, one, two in counted]
    first, second = ([r[k] for r in rows if r[k] is not None] for k in (0, 1))
    both = [r for r in rows if None not in r]
    if min(len(first), len(second), len(both)) < SIZES_LEAST:
        return {}
    a, b = float(np.median(first)), float(np.median(second))

    def wide(v):
        return min(0.2, max(0.05, 1.4826 * float(np.median(np.abs(np.asarray(v) - np.median(v)))) + 0.02))
    return {"box_off": (a, b), "box_wide": (wide(first + [x - b + a for x in second]), wide([(x + y) / 2 for x, y in both]))}


def write(np, folder, made, photos, place, cols, like, look, arrays):
    """learned.npz: numbers and labels, nothing else (see_match.Learned says what each is)."""
    small = {k: np.asarray(v, np.float32) for k, v in arrays.items() if k not in ("parts", "sizes_ok", "z")}
    f = folder / see_match.LEARNED
    tmp = f.with_name("new.npz")
    np.savez_compressed(
        tmp, layout=np.int64(see_match.LAYOUT), made=np.array(made, np.int64), ids=np.array([p.id for p in photos], "U16"),
        kinds=np.array([p.kind for p in photos], "U32"), answers=np.array([p.answers for p in photos], "U600"),
        place=np.asarray(place, np.int64), columns=np.array(cols, "U32"), aside=np.array([k for k in cols if k in look.catch_all], "U32"),
        like=np.array(sorted(like.items()), "U32").reshape(-1, 2), z=np.asarray(arrays["z"], np.float16),
        parts=np.array(arrays["parts"], "U32"), sizes_ok=np.int64(arrays["sizes_ok"]), **small)
    os.chmod(tmp, 0o600)
    os.replace(tmp, f)


# ---------------------------------------------------------------------------------------------- the match's own folders
def _folder(suffix=""):
    return see.home() / (see_match.FOLDER + suffix)


def _own(folder):
    """The match's own files in one of its folders, also when it, or the photos in it, are a link to another disk."""
    got = []
    for d, own in ((folder / see_match.PHOTOS, re.compile(r"[0-9a-f]{16}\.jpg")), (folder, OWN_FILES)):
        with contextlib.suppress(OSError):
            got += [p for p in d.iterdir() if own.fullmatch(p.name) and not p.is_dir()]
    return got


def forget(folder):
    """One of the match's own folders, and all that is in it. Behind a link only what is the match's own."""
    ends = [d.resolve() for d in (folder / see_match.PHOTOS, folder) if d.is_symlink() or d.parent.is_symlink()]
    for p in _own(folder):
        p.unlink(missing_ok=True)
    for d in ends:
        with contextlib.suppress(OSError):                   # something else is in there, or a disk is mounted on it
            d.rmdir()
    if folder.is_symlink():
        folder.unlink()
    elif folder.exists():
        shutil.rmtree(folder)


@contextlib.contextmanager
def alone():
    """One `see learn` at a time on this computer: True, or False while another one runs. A run that was killed holds nothing."""
    try:
        see.home().mkdir(parents=True, exist_ok=True)
        fd = os.open(see.home() / LOCK, os.O_RDWR | os.O_CREAT, 0o600)
    except OSError:                                          # not even room for that: no reason not to make some (--forget)
        yield True
        return
    try:
        try:
            import fcntl
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except ImportError:                                  # not macOS or Linux
            pass
        except OSError as e:
            if e.errno in (errno.EAGAIN, errno.EACCES):
                yield False
                return
        yield True
    finally:
        os.close(fd)


def left_behind():
    """What a run left that was killed halfway: (how many small copies of photos, is a run going on now)."""
    if not (_folder("-new").exists() or _folder("-old").exists()):
        return 0, False
    with alone() as free:
        return sum(p.suffix == ".jpg" for x in ("-new", "-old") for p in _own(_folder(x))), not free


def _tidy():
    if _folder("-old").exists() and not _folder().exists():  # it was killed as it put the new match in place: the one before is back
        os.replace(_folder("-old"), _folder())
    for x in ("-new", "-old"):
        forget(_folder(x))


def tidy():
    """When the hub starts, and before any `see` command: what a run left that was killed halfway is thrown away, never what one that
    goes on is working with."""
    if _folder("-new").exists() or _folder("-old").exists():
        with contextlib.suppress(OSError), alone() as free:
            if free:
                _tidy()


# ---------------------------------------------------------------------------------------------- the command


def _minutes(seconds):
    return "less than a minute" if seconds < 60 else "about %d minute%s" % (round(seconds / 60), "" if seconds < 90 else "s")


class Learn:
    """One run of the command. reader: see.Reader; say: where its lines go."""

    def __init__(self, reader, say, tries=TRY_N):
        import numpy as np
        self.np, self.reader, self.say, self.tries = np, reader, say, tries
        self.look = reader.source.look()
        self.model = model_of(reader.s, reader.lm)
        self.turned = {}                                     # a photo's id -> how it was turned before anything was learned from it
        self.m = see_match.Matcher(see.home(), reader.s["match_helper"], reader._match_run, see_match.FOLDER + "-new")

    # ---- before anything is read
    def ready(self):
        if not self.look.on:
            raise Stop("The pack's photo_look names no kinds (catalog.yml), so there is nothing to learn: hub/README.md says how they are "
                       "written.")
        if self.m.tool_state() in ("missing", "stale") and not self.m.own:
            if see.build_swift(see_match.TOOL_SOURCE, self.m.tool(), "the match's picture tool", self.say):
                raise Stop("Photos are read without the match until it is built. It needs macOS 14 or later.")
        if self.m.tool_state() != "ready":
            raise Stop("The match needs Apple's picture reading, which is part of macOS 14 and later. On this computer it is not "
                       "available, unless you name a program of your own in the hub's settings (see.match_helper): the top of "
                       "zorderz_hub/see_prints.swift says what it has to answer." if not self.m.own else
                       "The program that the hub's settings name (see.match_helper) is not there.")
        try:
            self.reader.lm.chat_full(self.model, "Answer in one word.", "Say ok.", dict(see.SAMPLING, max_tokens=8), timeout=120)
        except Exception:                                    # noqa: BLE001
            raise Stop("The model does not answer, and the match is tried with it. Start the model server, then run this "
                       "again.") from None

    def gather(self, folder, listing):
        if not folder.is_dir():
            raise Stop("There is no such folder.")
        if listing is None:
            photos, strange = from_folders(self.look, folder)
            if strange:
                self.say("%d folder%s left out: no kind of the pack is called that." % (strange, " is" if strange == 1 else "s are"))
        else:
            photos, no_kind, no_photo = from_list(self.look, folder, listing)
            for n, why in ((no_kind, "name no kind of the pack"), (no_photo, "name a photo that is not in the folder")):
                if n:
                    self.say("%d line%s of the list %s." % (n, "" if n == 1 else "s", why))
            said = sizes_not_used(self.look, photos)
            if said:
                self.say(said)
        photos, both, unread = known(photos)
        if both:
            self.say("%d photo%s under two kinds and teach%s nothing." % (both, " stands" if both == 1 else "s stand", "es" if both == 1 else ""))
        if unread:
            self.say("%d file%s could not be read, or are too large." % (unread, "" if unread == 1 else "s"))
        return photos

    def choose(self, photos):
        cols, like, few = columns_of(self.look, photos)
        for k, n in few.items():
            self.say("   %s: %d photo%s. At least %d are needed, so it is left to the model alone." % (k, n, "" if n == 1 else "s", KIND_LEAST))
        if len([k for k in cols if k not in self.look.catch_all]) < 2:
            raise Stop("There are too few photos: at least two kinds are needed, or one and `none`, with %d photos of each. The folders are "
                       "called %s." % (KIND_LEAST, ", ".join([k["key"] for k in self.look.kinds] + [NONE])))
        if NONE not in cols:
            self.say("There are no photos of `none` of the kinds (or too few), so the match will never say that there is nothing. A folder "
                     "called none, with %d or more, puts that right." % KIND_LEAST)
        photos = [p for p in photos if p.kind in cols or p.kind in like]
        some = as_many_as_fit(photos, PHOTOS_MOST)
        if len(some) < len(photos):
            self.say("%s photos are more than it learns from (%s). As many of each kind as fit are used, and %s are left out." % tuple(
                format(n, ",") for n in (len(photos), PHOTOS_MOST, len(photos) - len(some))))
        return some, cols, like

    # ---- the photos as numbers
    def _numbers(self, p, turn=0):
        """One photo's numbers, its four positions, and its small copy put in place; None when it cannot be read."""
        from .see_cli import jpeg_metadata
        try:
            made, x, _grey, ways, jpeg = self.m.prints(p.path.read_bytes(), READ_SECONDS, turn)
            small = self.reader._small(self.reader._helper(["shrink", str(see_match.PX)], jpeg or b"", 30, self.reader.s))
            data = base64.b64decode(small.split(",", 1)[1])
        except (OSError, ValueError):                        # Refused is one too
            return None
        if len(data) > see_match.COPY_MAX or jpeg_metadata(data):
            return None
        out = self.m.photo(p.id)
        with open(os.open(out, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), "wb") as f:      # (a full disk is no photo's fault)
            f.write(data)
        return made, see_match.photo_numbers(x), ways

    def read(self, photos):
        """The photos that can be read, their numbers, and their four positions (None when the tool does not give them)."""
        np = self.np
        self.say("Reading %d photos with this computer's picture reader (%s)." % (len(photos), _minutes(0.35 * len(photos) / 2)))
        stopped = threading.Event()

        def one(p):
            if stopped.is_set():                             # (another photo ended it: its error is the one that is said)
                return None
            try:
                return self._numbers(p)
            except BaseException:
                stopped.set()
                raise
        pool = ThreadPoolExecutor(AT_ONCE)
        try:
            got = list(pool.map(one, photos))
        finally:                                             # stopped, or no room left: the other photos are not read first
            stopped.set()
            pool.shutdown(cancel_futures=True)
        made = next((g[0] for g in got if g), None)
        keep = [i for i, g in enumerate(got) if g and g[0] == made]
        if len(keep) < len(photos):
            self.say("   %d could not be read." % (len(photos) - len(keep)))
        if not keep:
            raise Stop("The picture tool could not read any of them.")
        ways = [got[i][2] for i in keep]
        return made, [photos[i] for i in keep], np.array([got[i][1] for i in keep]), \
            None if any(w is None for w in ways) else np.array(ways)

    def upright(self, photos, x, ways, fold):
        """Which way up: what is learned of it. Photos of the business's own that stand wrong are turned first, their numbers and
        copies too."""
        np = self.np
        dim = x.shape[1] // 4
        never = {"up_mean": np.zeros(dim), "up_weight": np.zeros((dim, 4)), "up_bias": np.zeros(4), "up_least": [0.0] + [UP_NEVER] * 3}
        if ways is None:
            self.say("Which way up: the picture tool does not say, so no photo is turned.")
            return never
        got, needs = learn_upright(np, ways, fold)
        wrong = _turn_of(np, needs, UP_FLOOR)
        if (wrong != 0).mean() > STAND_WRONG_MOST:
            self.say("Which way up: it cannot be told from these photos, so no photo is turned.")
            return never
        for i in np.flatnonzero(wrong):
            again = self._numbers(photos[i], int(wrong[i]))
            if again:
                x[i], ways[i] = again[1], np.roll(ways[i], -int(wrong[i]), 0)
                self.turned[photos[i].id] = int(wrong[i])
        turned = len(self.turned)
        if turned:
            self.say("   %d of your photos seem%s to stand on the side or upside down, and %s upright here." % (
                turned, "s" if turned == 1 else "", "is put" if turned == 1 else "are put"))
            got, needs = learn_upright(np, ways, fold)
        least, wrongly, right = upright_limits(np, needs)
        self.say("Which way up: of your photos turned on purpose %.0f%% were put right, and %.1f%% of those that stood right were turned%s." % (
            100 * right, 100 * wrongly, "" if least[1] < UP_NEVER else ": not good enough, so no photo is turned"))
        return dict(got, up_least=least)

    # ---- parts that stand evenly spaced
    def parts(self, photos, held, cols, fold):
        """The model is asked where the thing is, on photos of the measured kinds; the rest is arithmetic."""
        np, measure, r = self.np, self.look.measure, self.reader
        out = dict(NO_PARTS)
        # (never one that only looks like such a kind: it has a name, and a size, of its own)
        at = {k: [i for i, p in enumerate(photos) if p.kind == k][:BOXES_MOST] for k in measure["kinds"] if k in cols}
        some = [i for v in at.values() for i in v]
        if not some:
            return out
        chart = photo_measure.Chart(measure["sizes"])
        spaces = {(k, s): n for k, by in chart.of.items() for n, sizes in by.items() for s in sizes}
        self.say("Measuring the %s in %d photos (%s)." % (measure["parts"], len(some), _minutes(3.2 * len(some))))
        seen = {}
        for i in some:
            try:
                _made, _x, grey, _ways, jpeg = self.m.prints(photos[i].path.read_bytes(), READ_SECONDS, self.turned.get(photos[i].id, 0))
                if grey is None or not jpeg or not r.turns.acquire_exclusive(self.model, 30):
                    continue
                try:
                    small = r._small(r._helper(["shrink", str(int(r.s["look_px"]))], jpeg, 30, r.s))
                    box, one, two = r.boxes(self.model, types.SimpleNamespace(grey=grey, matcher=self.m), jpeg, small, measure,
                                            chart.most, time.time() + 60, lambda *_: True)
                finally:
                    r.turns.release_exclusive(self.model)
            except (OSError, ValueError):
                continue
            if box:
                seen[i] = (photo_measure.shape(grey, box), one, two)
        n = {k: [i for i in v if i in seen] for k, v in at.items()}
        kinds = [k for k in n if len(n[k]) >= BOXES_LEAST]
        if len(kinds) >= 2:
            rows = [i for k in kinds for i in n[k]]
            of = np.array([kinds.index(photos[i].kind) for i in rows])
            features = np.array([see_match.parts_features(seen[i][0], seen[i][1]) for i in rows])
            got, before, after = learn_parts(np, of, features, held[rows][:, [cols.index(k) for k in kinds]], fold[rows])
            self.say("   Told apart by looks alone, %d of %d of these kinds were named right; with their shape and number of parts %d%s." % (
                before, len(rows), after, "" if got else ", so that is not used"))
            if got:
                out.update(got, parts=kinds)
        self._sizes(photos, seen, spaces, measure, out)
        return out

    def _sizes(self, photos, seen, spaces, measure, out):
        """How often is a size right, on the photos whose size is known?"""
        known_ = [(photos[i], spaces[(photos[i].kind, photos[i].size)], seen[i]) for i in seen if (photos[i].kind, photos[i].size) in spaces]
        if not spaces:
            return
        out.update(learn_boxes(self.np, [(n, one, two) for _p, n, (_r, one, two) in known_]))
        chart = photo_measure.Chart(measure["sizes"], out["box_off"], out["box_wide"])
        said = [(chart.size(p.kind, one, two, ratio), p.size) for p, _n, (ratio, one, two) in known_]
        right, wrong = sum(a == b for a, b in said), sum(bool(a) and a != b for a, b in said)
        if len(said) < BOXES_LEAST:
            self.say("   A size is said for a photo from now on. How often it is right is not known: only %d of these photos have a size with "
                     "them (a list with a column `size` says it)." % len(said))
            return
        out["sizes_ok"] = int(wrong <= SIZE_WRONG_MOST * right)
        self.say("   Sizes: of %d that are known %d were right, %d wrong, and %d not said%s." % (
            len(said), right, wrong, len(said) - right - wrong, "" if out["sizes_ok"] else ". That is too many wrong ones, so no size is said"))

    # ---- does it help?
    def looks_alone(self, photos, held, place, cols):
        """How many are named right by their looks alone, without any photo of the same place."""
        np, got = self.np, self.m.learned()
        right = {k: [0, 0] for k in cols}
        for i in range(len(photos)):
            like = got.z @ (got.z[i] / max(float(np.linalg.norm(got.z[i])), 1e-9))
            may = place != place[i]
            first = got.order(held[i], like, may)[:1] if may.any() else []
            col = got.columns[got.of[i]]
            right[col][0] += first == [col]
            right[col][1] += 1
        self.say("By their looks alone, %d of %d photos were named right, none helped by a photo of the same place (%d places):" % (
            sum(a for a, _n in right.values()), len(photos), len(set(place.tolist()))))
        for k, (a, n) in right.items():
            self.say("   %-24s %4d of %4d" % (k, a, n))

    def same_numbers(self, photos, x):
        """Does this computer read a photo as the same numbers again?"""
        np, got = self.np, self.m.learned()
        for i in range(0, len(photos), max(1, len(photos) // 12)):
            try:
                _made, again, *_rest = self.m.prints(photos[i].path.read_bytes(), READ_SECONDS, self.turned.get(photos[i].id, 0))
            except (OSError, ValueError):
                raise Stop("The picture tool failed on a photo that it had read. The match is not used.") from None
            a = (see_match.photo_numbers(again) - got.z_mean) @ got.basis
            b = (x[i] - got.z_mean) @ got.basis
            if float(a @ b) < SAME_PHOTO * float(np.linalg.norm(a) * np.linalg.norm(b)):
                raise Stop("This computer read the same photo as other numbers the second time. The match is not used.")

    def attempt(self, photos, held, place):
        """Some of the photos through the whole product look, with the match and without it: (tried, right with, right without)."""
        r, got = self.reader, self.m.learned()
        by = {}
        for i, p in enumerate(photos):
            by.setdefault(p.kind, []).append(i)
        rows, k = [], 0
        while len(rows) < min(self.tries, len(photos)):         # one of each kind, then another of each
            rows += [v[k] for v in by.values() if k < len(v)]
            k += 1
        rows = rows[:self.tries]
        self.say("Reading %d of them with the model, with the match and without (%s)." % (len(rows), _minutes(9 * len(rows))))
        n = with_ = without = silent = used = 0
        took = []
        for i in rows:
            try:
                _made, _x, _grey, _ways, image = self.m.prints(photos[i].path.read_bytes(), READ_SECONDS, 0)
            except (OSError, ValueError):
                image = None
            if not image:
                continue
            col = got.columns[got.of[i]]

            def matched(image, seconds, _look, _s, i=i):
                try:
                    return self.m.match(image, seconds, leave=int(place[i]), scores=held[i])
                except Exception:                              # noqa: BLE001
                    return None
            right = []
            for way in (matched, lambda *_a: None):
                r._match = way                                 # this one reader's, for this one photo
                form, why, ms, ver = r._product_look(self.model, image, self.look, time.time() + TRY_SECONDS, r.s)
                silent += why == "call"
                right.append(bool(form) and form["main_kind"] != NOT_SURE and got.column(form["main_kind"]) == col)
                if way is matched:
                    used += "+m" in ver
                    took.append(ms)
            n += 1
            with_ += right[0]
            without += right[1]
        del r._match
        if not n or silent >= 2 * n:
            raise Stop("The model did not answer, so the match could not be tried and is not used. Start the model server, then run this "
                       "again.")
        if used < 0.75 * n:
            raise Stop("The match was not ready in time for %d of %d photos, so it is not used." % (n - used, n))
        self.say("Tried on %d of your photos, none helped by a photo of the same place: %d named right with the match, %d without. %.1f "
                 "seconds a photo." % (n, with_, without, sorted(took)[len(took) // 2] / 1000))
        return n, with_, without

    # ---- all of it
    def run(self, folder, listing=None):
        np = self.np
        self.ready()
        try:
            photos = self.gather(folder, listing)
        except PermissionError:
            raise Stop("This account may not look into that folder. On a Mac: System Settings, Privacy & Security, Files and Folders, "
                       "and there Terminal.") from None
        photos, cols, like = self.choose(photos)
        new, now, old = _folder("-new"), _folder(), _folder("-old")
        _tidy()
        new.mkdir(parents=True)
        os.chmod(new, 0o700)
        self.m.photos().mkdir()
        os.chmod(self.m.photos(), 0o700)
        try:
            made, photos, x, ways = self.read(photos)
            # again, now without those that could not be read
            cols, like, _few = columns_of(self.look, photos)
            keep = [i for i, p in enumerate(photos) if p.kind in cols or p.kind in like]
            if len([k for k in cols if k not in self.look.catch_all]) < 2:
                raise Stop("Too few of the photos could be read.")
            photos, x, ways = [photos[i] for i in keep], x[keep], None if ways is None else ways[keep]
            for p in set(self.m.photos().iterdir()) - {self.m.photo(p.id) for p in photos}:
                p.unlink()                                     # no copy stays of a photo that is not learned from
            dim = made[1]
            place = places_of(np, [p.place for p in photos], x[:, :dim])
            of = np.array([cols.index(like.get(p.kind, p.kind)) for p in photos])
            if len(set(place.tolist())) < 2:
                raise Stop("All of these photos seem to be of one place, so nothing says how the match would do at another.")
            fold = folds_of(np, place, of)
            up = self.upright(photos, x, ways, fold)
            kinds, held = learn_kinds(np, x, of, len(cols), fold)
            arrays = dict(kinds, **learn_likeness(np, x), **up, **NO_PARTS)
            if self.look.measure:
                arrays.update(self.parts(photos, held, cols, fold))
            write(np, new, made, photos, place, cols, like, self.look, arrays)
            if self.m.state(self.look) != "check":
                raise Stop("What was learned could not be put together (%s). The match is not used." % self.m.state(self.look))
            self.looks_alone(photos, held, place, cols)
            self.same_numbers(photos, x)
            n, with_, without = self.attempt(photos, held, place)
            if with_ < without or not with_:
                raise Stop("With the match fewer were named right, so it is not used. More photos of each kind, of many places, help "
                           "most." if with_ else "None was named right, so the match is not used.")
            self.m.checked(photos=len(photos), tried=n, right=with_, without=without)
            if now.exists():                                   # (a link: the link itself; what it leads to goes with `old`)
                os.replace(now, old)
            os.replace(new, now)
            forget(old)
        finally:
            forget(new)
        return 0


def _say(line):
    print(line, flush=True)                                  # it takes minutes: each line when it is true


def _reader_on(cfg):
    return see.settings(cfg)["mode"] == "on"


def _stands(cfg, reader):
    """Why a match that is ready is not used all the same; "" when it is."""
    if reader.s["match"] != "on":
        return ("It is switched off in the hub's settings (see.match), so photos are read without it until you take that out and start "
                "the hub again.")
    if not _reader_on(cfg):
        return "The photo reader is off (see.mode), so no photo is read until you turn it on in the hub's settings and start the hub again."
    return ""


def _broken(e):
    if e.errno in (errno.ENOSPC, getattr(errno, "EDQUOT", errno.ENOSPC)):
        return ("There is no room left on this computer's disk (or none for this account). The match needs some 50 KB for each photo. "
                "Make room, then run this again.")
    return "A file or a folder could not be read or written (%s)." % (e.strerror or type(e).__name__)


RUNS = "`see learn` is running already, perhaps in another window. Wait until it has ended, or stop it there."


def learn(cfg, folder, listing=None, tries=TRY_N, say=_say):
    """`see learn`: 0 when the match is made and ready, 130 when it was stopped, else 1."""
    from .see_cli import _reader, _ready
    reader = _reader(cfg)
    if not _ready(reader):
        return 1
    code = 1
    try:
        with alone() as free:
            if not free:
                say(RUNS)
                return 1
            code = Learn(reader, say, max(TRY_LEAST, min(TRY_MOST, tries))).run(folder, listing)
    except Stop as e:
        say(str(e))
    except OSError as e:
        say(_broken(e))
    except KeyboardInterrupt:
        say("Stopped. Nothing of this run is kept.")
        code = 130
    if code == 0:
        say("The match is ready. " + (_stands(cfg, reader) or "It is in use from the next photo on."))
    elif reader.matcher().state(reader.source.look()) == "ready":
        stands = _stands(cfg, reader)
        say("The match that was there before is kept. " + stands if stands else "The match that was there before stays in use.")
    return code


def forget_all(say=_say):
    """`see learn --forget`: the match, its numbers and its small copies."""
    with alone() as free:
        if not free:
            say(RUNS)
            return 1
        there = [d for d in (_folder(x) for x in ("", "-new", "-old")) if d.exists() or d.is_symlink()]
        for d in there:
            forget(d)
    say("The match and its small copies are thrown away. Photos are read without it." if there else "There is no match here.")
    return 0
