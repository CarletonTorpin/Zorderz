"""What a street is like to walk: its hills, the schools and busy places beside it, its sidewalks.

The website's walk planner (Doorhangers and the Route Planner share one) uses these facts as weights the walker never
sees: a hill changes a walk's time, its size and its direction, a school moves a route to another hour. This part of
the hub keeps the facts and answers them for the website's Charts app alone (caller app:zch-walk, the walk_only
block; parts.py). What a fact means, how much a hill slows a walker or when a school is busy, is the planner's to say.

Everything comes from public layers the region pack names (region.py); one that is not named is simply not known. For
each segment of the `roads` layer (SEGMENT, the id the canvassing app's own segments carry), the path running from its
first point to its last as the layer draws it:

  grade   from the `elevation` service, sampled every STEP_M or less along the centreline, and at three points along it
          (one on a short street) SIDE_M to each side:
            z0, z1      metres above sea level at the first and the last point
            rise, fall  metres climbed and descended walking it first -> last
            ta, tb      how long it takes to walk against flat ground, first -> last and last -> first (Tobler's
                        hiking function, 6 e^(-3.5 |s + 0.05|) km/h, s the slope: 1.40 is 40 % slower)
            gmax        the steepest WINDOW_M of it, in percent
            cl, cr      the ground SIDE_M to the left and to the right against the street (metres, + higher), averaged:
                        the climb to a front door on that side, left and right as walked first -> last
          A segment with an end off the ground (a bridge, a ramp, an underpass) gets no grade: the ground under a bridge
          is not the bridge. Nor does one with a step steeper than any street is (the region's `steepest_street`): a
          bridge the layer keeps at ground level, a wall. A street whose heights the service left out is asked again
          after RETRY_DAYS.
  near    from `land_use`, or `schools`, `worship` and `shopping`; the parcels themselves, so a big campus counts by its edge:
            schools     [[level, metres], ...] within SCHOOL_M: H high, M middle, E elementary, O other, nearest
                        first, one a level
            church      metres to a place of worship within CHURCH_M
            shop        metres to a shopping centre within SHOP_M: its frontage
  sw      from `sidewalks`: 0, 1 or 2 sides with a sidewalk (within SIDEWALK_M, running the same way) along at least half
          the street. 0 is said only where the region pack calls the record complete.

Which streets: every one a person might walk (`classes.walkable`). Grades are worked out for the streets with homes on
them (the region's address points on this computer) and then for those within about NEAR_HOMES_M of one (the walking
between), nearest the pack's own places first.

`python -m zorderz_hub walkfacts build` does the work, by hand. It can be stopped at any time: every answer is kept as it
comes and the next run goes on from there; a street whose shape the layer changes is worked out again. It is a good
guest (polite.py): one request at a time, a second apart, one download at a time on this computer. The streets are
asked for square by square (by_area), so a request's points lie close together. A service that is still busy after
polite's own waits is waited for, then asked with half as many points, and with twice as many again only after a run
of answers, longer each time that size failed. A service that keeps failing, or asks for a long rest, is left alone:
the time is kept, no run asks before it, and the build ends with exit code 75 (`--keep-going` waits and goes on).

What leaves this computer: questions for whole public layers, and points on public road centrelines and beside them.
Never a house, a customer or an address.

Kept beside the places, never wiped by an import: <places>/walkfacts.sqlite.
"""
import contextlib
import datetime as dt
import hashlib
import json
import math
import os
import sqlite3
import sys
import time
import urllib.parse
from pathlib import Path

try:
    import fcntl
except ImportError:                          # not macOS or Linux: the build's lock is then not taken
    fcntl = None

from . import layers, polite
from . import region as R
from .points import as_now
from .parts import Command, OpError, Part

DEFAULTS = {"mode": "off", "fetch": "auto", "batch": 800, "pause": 1.0}
DB_FILE = "walkfacts.sqlite"
LOCK_FILE = "walkfacts-build.lock"           # one build at a time
USGS_3DEP = "https://elevation.nationalmap.gov/arcgis/rest/services/3DEPElevation/ImageServer"

# the region pack's class names -> the kind a place is kept as; and what every feature of a layer without classes is
KINDS = {"school_high": "H", "school_middle": "M", "school_elementary": "E", "school_other": "O",
         "worship": "church", "shopping": "shop"}
PLACE_LAYERS = {"land_use": None, "schools": "O", "worship": "church", "shopping": "shop"}

STEP_M = 20.0                                # centreline points at most this far apart
SIDE_M = 18.0                                # the ground beside the street, this far out
SIDE_AT = (0.25, 0.5, 0.75)
WINDOW_M = 40.0                              # gmax: the steepest stretch this long
MAX_SLOPE = 0.6                              # a step steeper than this is the ground's noise, not a street
STEEPEST_STREET = 0.30                       # a step steeper than this is a bridge over a valley, a wall or a cliff
STEEP_STEP_M = 10.0                          # ... judged over steps this long or longer
SHORT_BEND_M = 2.0                           # a very short street whose middle is this far off its ends' line: no grade
RETRY_DAYS = 30                              # a street whose heights the service left out is asked again
SCHOOL_M, CHURCH_M, SHOP_M = 400.0, 150.0, 30.0
SIDEWALK_M = 25.0                            # a six-lane road's sidewalk is about 17 m from its centreline
NEAR_HOMES_M = 300.0
LAYER_DAYS = 90                              # the region's layers are read again after this many days
LANDUSE_PAGE = 500
SIMPLIFY_DEG = 0.00002                       # about 2 m: how far a layer's lines may be simplified
WIDEST_M = 50000.0                           # a street, a campus or a sidewalk wider than this is a broken shape
LOW, HIGH = -500.0, 9000.0                   # metres: anything outside is not an answer
MAX_IDS = 1500                               # segments in one question

MIN_BATCH, MAX_BATCH = 50, 2000              # elevation points a request
MAX_MISSING = 0.2                            # more of a reply's own street points than this left out: looked into
SLOT_REQUESTS = 150                          # elevation requests before the download slot is let go for others ...
SLOT_GAP_S = 3.0                             # ... this long, so a download waiting for it gets it
AREA_M = 1500.0                              # a request's streets come from one square this wide, and its neighbours
AREA_RING = 3                                # the next square: at most this many away ...
AREA_SLACK_KM = 3.0                          # ... and no more than this much further out than the nearest still waiting
BUSY_WAIT_S = 600.0                          # a service still busy after polite's three waits: this long ...
BUSY_MAX = 8                                 # ... at most this many times in a row, or within BUSY_WINDOW_S
BUSY_WINDOW_S = 3 * 3600.0
BUSY_REST_S = 2 * 3600.0                     # after that the service is left alone this long
REST_MAX_S = 24 * 3600.0                     # no rest is kept longer, whatever a server asks
GROW_AFTER = 25                              # answers in a row at a smaller size before asking twice as many again
GAP_ROW = 5                                  # replies with a local gap in a row before the run stops ...
GAP_SHARE, GAP_AFTER = 0.05, 40              # ... or more than this share of the run's replies, once there are enough
COME_BACK = 75                               # the exit code of a build that has to wait ("try again later")
KEEP_ROUNDS, KEEP_IDLE = 30, 3               # --keep-going: rounds at most, rests in a row that worked out nothing

SCHEMA = """
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS road (id INTEGER PRIMARY KEY, cls TEXT, ground INTEGER, lj TEXT, rj TEXT, path TEXT, sig TEXT,
                                 homes INTEGER, tier INTEGER, prio REAL);
CREATE TABLE IF NOT EXISTS grade (id INTEGER PRIMARY KEY, sig TEXT, z0 REAL, z1 REAL, rise REAL, fall REAL, ta REAL,
                                  tb REAL, gmax REAL, cl REAL, cr REAL, at TEXT);
CREATE TABLE IF NOT EXISTS near (id INTEGER PRIMARY KEY, schools TEXT, church INTEGER, shop INTEGER, sw INTEGER);
CREATE TABLE IF NOT EXISTS place (layer TEXT, oid INTEGER, kind TEXT, rings TEXT, PRIMARY KEY (layer, oid));
CREATE TABLE IF NOT EXISTS walkway (oid INTEGER PRIMARY KEY, path TEXT);
CREATE INDEX IF NOT EXISTS road_todo ON road (tier, prio);
"""


class WalkFactsError(Exception):
    pass


class ComeBack(WalkFactsError):
    """The elevation service is to be left alone until `until` (UTC); `done`: the streets worked out before that."""

    def __init__(self, message, until):
        super().__init__(message)
        self.until = until
        self.done = 0

    def minutes(self, now=None):
        now = now or _utcnow()
        return max(1, int(math.ceil((self.until - now).total_seconds() / 60.0)))


def _utcnow():
    return dt.datetime.now(dt.timezone.utc)


def folder_of(cfg):
    from . import places
    return places.folder_of(cfg)


def settings(cfg):
    s = {**DEFAULTS, **((cfg or {}).get("walkfacts") or {})}

    def num(key, lo, hi):
        try:
            v = float(s[key])
        except (TypeError, ValueError):
            v = DEFAULTS[key]
        return max(lo, min(hi, v)) if math.isfinite(v) else DEFAULTS[key]
    return {"mode": "on" if s["mode"] == "on" else "off", "fetch": str(s["fetch"] or "auto").lower(),
            "batch": int(num("batch", MIN_BATCH, MAX_BATCH)), "pause": num("pause", 0.5, 30.0)}


# ---------------------------------------------------------------- shapes
def flatten(geometry):
    """{"paths": [[[x, y], ...], ...]} -> [[lon, lat], ...]: the parts in order, as the canvassing app flattens them.
    None with fewer than two points, one that is not a point, or a broken shape."""
    out = [_degrees(xy) for part in (geometry or {}).get("paths") or [] for xy in part or []]
    return out if len(out) >= 2 and None not in out and not _broken(out) else None


def _degrees(p):
    """[lon, lat] of a point, or None for anything that is not one on the globe."""
    try:
        x, y = float(p[0]), float(p[1])
    except (TypeError, ValueError, LookupError):
        return None
    return [round(x, 6), round(y, 6)] if abs(x) <= 180 and abs(y) <= 90 else None        # nor is "not a number"


def _broken(points):
    """Is a shape wider than any street or campus (a corner at 0, 0 is how a layer's mistakes look)? One such shape
    would be hundreds of thousands of points to ask a public service about."""
    kx, ky = _scale(points)
    x0, y0, x1, y1 = _box(points)
    return max((x1 - x0) * kx, (y1 - y0) * ky) > WIDEST_M


def signature(path, ground=True):
    """A street's shape and whether both its ends are on the ground: a change of either is worked out again."""
    return hashlib.sha1(json.dumps(path, separators=(",", ":")).encode()).hexdigest()[:16] + ("" if ground else ":air")


def _scale(path):
    """Metres to a degree of longitude and of latitude at a path."""
    lat = sum(p[1] for p in path) / len(path)
    return 111320.0 * math.cos(math.radians(lat)), 110540.0


def stations(path, step=STEP_M):
    """Points along the path at most `step` apart, both ends included, and at least three (a short street gets its
    middle): [(metres from the start, lon, lat, ux, uy)], (ux, uy) the direction there (east, north)."""
    kx, ky = _scale(path)
    cum = [0.0]
    for a, b in zip(path, path[1:]):
        cum.append(cum[-1] + math.hypot((b[0] - a[0]) * kx, (b[1] - a[1]) * ky))
    total = cum[-1]
    if total <= 0:
        return []
    n = max(3, int(math.ceil(total / step)) + 1)
    out, j = [], 0
    for i in range(n):
        s = total * i / (n - 1)
        while j < len(path) - 2 and cum[j + 1] < s:
            j += 1
        seg = cum[j + 1] - cum[j]
        u = 0.0 if seg <= 0 else (s - cum[j]) / seg
        a, b = path[j], path[j + 1]
        dx, dy = (b[0] - a[0]) * kx, (b[1] - a[1]) * ky
        d = math.hypot(dx, dy) or 1.0
        out.append((s, a[0] + (b[0] - a[0]) * u, a[1] + (b[1] - a[1]) * u, dx / d, dy / d))
    return out


def side_index(n):
    """The stations whose two sides are sampled: about a quarter, half and three quarters along."""
    return sorted({min(n - 2, max(1, int(round((n - 1) * f)))) for f in SIDE_AT}) if n >= 3 else []


def sample_points(path):
    """(stations, points): the centreline points in order, then each side station's left and right points ([lon, lat]),
    in the order grade_of reads them."""
    st = stations(path)
    if not st:
        return st, []
    kx, ky = _scale(path)
    pts = [[round(x, 7), round(y, 7)] for _s, x, y, _ux, _uy in st]
    for i in side_index(len(st)):
        _s, x, y, ux, uy = st[i]                             # left of the way walked is (-uy, ux) in (east, north)
        pts.append([round(x - uy * SIDE_M / kx, 7), round(y + ux * SIDE_M / ky, 7)])
        pts.append([round(x + uy * SIDE_M / kx, 7), round(y - ux * SIDE_M / ky, 7)])
    return st, pts


def tobler_kmh(slope):
    return 6.0 * math.exp(-3.5 * abs(slope + 0.05))


FLAT_KMH = tobler_kmh(0.0)


def grade_of(st, z, steepest=STEEPEST_STREET):
    """The grade facts of one segment from its stations and the heights sample_points asked for (None where the
    service gave none). None when a height on the street itself is missing, or when it is not a street's profile: no
    grade is better than a wrong one."""
    n = len(st)
    if n < 2 or len(z) < n or any(v is None for v in z[:n]):
        return None
    zc = [float(v) for v in z[:n]]
    total = st[-1][0]
    if total <= 0:
        return None
    rise = fall = ta = tb = steep = 0.0
    for i in range(1, n):
        ds = st[i][0] - st[i - 1][0]
        if ds <= 0:
            continue
        dz = zc[i] - zc[i - 1]
        if ds >= STEEP_STEP_M:
            steep = max(steep, abs(dz) / ds)
        s = max(-MAX_SLOPE, min(MAX_SLOPE, dz / ds))
        rise += max(0.0, s * ds)
        fall += max(0.0, -s * ds)
        ta += ds / tobler_kmh(s)
        tb += ds / tobler_kmh(-s)
    if total < 2 * STEEP_STEP_M:                             # a short street: end to end, never by a noisy 5 m step
        steep = abs(zc[-1] - zc[0]) / total
        mid = n // 2
        if abs(zc[mid] - (zc[0] + (zc[-1] - zc[0]) * st[mid][0] / total)) > SHORT_BEND_M:
            return None                                      # a dip or a hump in one is a bridge or a wall
    if steep > steepest:
        return None
    gmax = 0.0
    if total < WINDOW_M:
        gmax = abs(zc[-1] - zc[0]) / total
    else:
        j = 0
        for i in range(n):
            while j < n - 1 and st[j][0] - st[i][0] < WINDOW_M:
                j += 1
            if st[j][0] - st[i][0] >= WINDOW_M * 0.75:
                gmax = max(gmax, abs(zc[j] - zc[i]) / (st[j][0] - st[i][0]))
    left, right = [], []
    for k, i in enumerate(side_index(n)):
        for side, at in ((left, n + 2 * k), (right, n + 2 * k + 1)):
            if at < len(z) and z[at] is not None:
                side.append(float(z[at]) - zc[i])
    flat = total / FLAT_KMH
    got = {"z0": (zc[0], 1), "z1": (zc[-1], 1), "rise": (rise, 1), "fall": (fall, 1), "ta": (ta / flat, 3),
           "tb": (tb / flat, 3), "gmax": (min(gmax, MAX_SLOPE) * 100, 1),
           "cl": (sum(left) / len(left), 1) if left else None, "cr": (sum(right) / len(right), 1) if right else None}
    return {k: round(v[0], v[1]) + 0.0 if v else None for k, v in got.items()}       # + 0.0: never "-0.0"


# ---------------------------------------------------------------- nearness
class Plane:
    """Metres east and north of the region's middle: good to about 1 % across a region, for finding what is near."""

    def __init__(self, lat, lon):
        self.lat, self.lon = lat, lon
        self.kx, self.ky = 111320.0 * math.cos(math.radians(lat)), 110540.0

    @classmethod
    def of(cls, region):
        lat0, lat1, lon0, lon1 = region.box
        return cls((lat0 + lat1) / 2.0, (lon0 + lon1) / 2.0)

    def xy(self, lon, lat):
        return (lon - self.lon) * self.kx, (lat - self.lat) * self.ky


class Index:
    """A coarse grid of boxes: which shapes might be within `reach` metres of a box."""

    def __init__(self, cell=1000.0):
        self.cell, self.cells, self.items = cell, {}, []

    def _span(self, x0, y0, x1, y1):
        c = self.cell
        for gx in range(int(math.floor(x0 / c)), int(math.floor(x1 / c)) + 1):
            for gy in range(int(math.floor(y0 / c)), int(math.floor(y1 / c)) + 1):
                yield gx, gy

    def add(self, box, item):
        self.items.append((box, item))
        for g in self._span(*box):
            self.cells.setdefault(g, []).append(len(self.items) - 1)

    def near(self, box, reach):
        x0, y0, x1, y1 = box[0] - reach, box[1] - reach, box[2] + reach, box[3] + reach
        seen, out = set(), []
        for g in self._span(x0, y0, x1, y1):
            for k in self.cells.get(g, ()):
                if k in seen:
                    continue
                seen.add(k)
                b, item = self.items[k]
                if b[0] <= x1 and b[2] >= x0 and b[1] <= y1 and b[3] >= y0:
                    out.append(item)
        return out


def _box(pts):
    xs, ys = [p[0] for p in pts], [p[1] for p in pts]
    return min(xs), min(ys), max(xs), max(ys)


def _nearest_on(px, py, ax, ay, bx, by):
    """(the metres from a point to a stretch, the nearest point on it)."""
    dx, dy = bx - ax, by - ay
    l2 = dx * dx + dy * dy
    u = 0.0 if l2 <= 0 else max(0.0, min(1.0, ((px - ax) * dx + (py - ay) * dy) / l2))
    qx, qy = ax + u * dx, ay + u * dy
    return math.hypot(px - qx, py - qy), qx, qy


def _inside(px, py, ring):
    c, j = False, len(ring) - 1
    for i in range(len(ring)):
        (xi, yi), (xj, yj) = ring[i], ring[j]
        if (yi > py) != (yj > py) and px < (xj - xi) * (py - yi) / ((yj - yi) or 1e-12) + xi:
            c = not c
        j = i
    return c


def dist_to_place(pts, rings):
    """Metres from the nearest of `pts` to a parcel (its rings) or a point (a ring of one): 0 inside, by the even-odd
    rule over every ring, so a parcel in several parts and one with a hole are both read right."""
    best = math.inf
    for px, py in pts:
        if sum(1 for r in rings if len(r) >= 3 and _inside(px, py, r)) % 2 == 1:
            return 0.0
        for ring in rings:
            for (ax, ay), (bx, by) in zip(ring, ring[1:] + ring[:1]):
                best = min(best, _nearest_on(px, py, ax, ay, bx, by)[0])
    return best


def _apart(a, b):
    """Metres between two boxes (0 when they touch)."""
    return math.hypot(max(0.0, a[0] - b[2], b[0] - a[2]), max(0.0, a[1] - b[3], b[1] - a[3]))


def near_of(pts, index):
    """{schools: [[level, metres], ...], church, shop} for one segment's stations (projected); None: none near."""
    box = _box(pts)
    found = {}
    for kind, rings, pbox in index.near(box, SCHOOL_M):
        reach = {"church": CHURCH_M, "shop": SHOP_M}.get(kind, SCHOOL_M)
        if _apart(box, pbox) > reach:
            continue
        d = dist_to_place(pts, rings)
        if d <= reach:
            found[kind] = min(found.get(kind, 10 ** 6), int(round(d)))
    church, shop = found.pop("church", None), found.pop("shop", None)
    return {"schools": sorted(([k, v] for k, v in found.items()), key=lambda x: (x[1], x[0])), "church": church, "shop": shop}


def sidewalk_sides(st, index):
    """0, 1 or 2: the sides of a street with a sidewalk line along at least half of it (within SIDEWALK_M, running the
    same way), each line counted for the side its nearest point is on. st: its stations, projected (x, y, ux, uy)."""
    if not st:
        return 0
    lines = index.near(_box([(x, y) for x, y, _ux, _uy in st]), SIDEWALK_M)
    left = right = 0
    for x, y, ux, uy in st:
        hit_l = hit_r = False
        for line in lines:
            for (ax, ay), (bx, by) in zip(line, line[1:]):
                d, qx, qy = _nearest_on(x, y, ax, ay, bx, by)
                long = math.hypot(bx - ax, by - ay)
                if d > SIDEWALK_M or long <= 0 or abs(((bx - ax) * ux + (by - ay) * uy) / long) < 0.7:
                    continue                                 # too far, or across the street, or around a corner
                if ux * (qy - y) - uy * (qx - x) >= 0:
                    hit_l = True
                else:
                    hit_r = True
        left += hit_l
        right += hit_r
    half = len(st) / 2.0
    return int(left >= half) + int(right >= half)


# ---------------------------------------------------------------- the file
def db_path(folder):
    return Path(folder) / DB_FILE


def _open_ro(path, timeout=5):
    return sqlite3.connect(Path(path).resolve().as_uri() + "?mode=ro", uri=True, timeout=timeout)


class Store:
    """walkfacts.sqlite, for the build (one writer). Another region's facts are emptied: they are about other streets."""

    def __init__(self, folder, region_id=""):
        self.path = db_path(folder)
        self.path.parent.mkdir(parents=True, exist_ok=True)
        new = not self.path.exists()
        self.con = sqlite3.connect(str(self.path), timeout=30)
        if new:
            with contextlib.suppress(OSError):
                os.chmod(self.path, 0o600)
        self.con.execute("PRAGMA journal_mode=WAL")
        self.con.executescript(SCHEMA)
        if self.meta("region", region_id) != region_id:
            for table in ("meta", "road", "grade", "near", "place", "walkway"):
                self.con.execute("DELETE FROM " + table)
        self.set_meta(region=region_id)
        self.con.commit()

    def close(self):
        self.con.close()

    def meta(self, k, default=None):
        r = self.con.execute("SELECT v FROM meta WHERE k = ?", (k,)).fetchone()
        return r[0] if r else default

    def set_meta(self, **kv):
        self.con.executemany("INSERT OR REPLACE INTO meta (k, v) VALUES (?, ?)", [(k, str(v)) for k, v in kv.items()])

    def age_days(self, k, today=None):
        try:
            return ((today or dt.date.today()) - dt.date.fromisoformat(str(self.meta(k))[:10])).days
        except ValueError:
            return None

    def one(self, sql, *args):
        return self.con.execute(sql, args).fetchone()[0]


# ---------------------------------------------------------------- the region's layers
def _spec(lay):
    """What a layer was read by: another address, other fields or classes, or a changed file make it due again."""
    changed = ""
    if lay.kind == "file":
        with contextlib.suppress(OSError):
            st = lay.path().stat()
            changed = "|%d|%d" % (st.st_size, st.st_mtime_ns)
    return hashlib.sha1((json.dumps(lay.spec, sort_keys=True, default=str) + changed).encode()).hexdigest()[:16]


def _what(lay):
    return lay.source or "the region's %s layer" % lay.name.replace("_", " ")


def _not_fewer(store, name, n, what, accept):
    """A layer on file is not replaced by one under 90 % of its size: a read that ended early looks like that. A run by
    hand with --accept-fewer takes it: the layer may really have shrunk."""
    had = int(store.meta("n_" + name) or 0)
    if had and n < 0.9 * had and not accept:
        raise WalkFactsError("%s gave %d where %d are on file; kept the ones on file (if the layer really shrank: "
                             "walkfacts build --accept-fewer)" % (what, n, had))


def _took(store, lay, n):
    store.set_meta(**{"read_" + lay.name: dt.date.today().isoformat(), "n_" + lay.name: n, "spec_" + lay.name: _spec(lay),
                      "near_built": ""})


def read_roads(store, ask, lay, say=print, accept_fewer=False):
    walkable = layers.classes(lay, "walkable")
    canons = ["SEGMENT"] + (["CLASS"] if lay.spec.get("classes") or "CLASS" in lay.fields else []) + \
        layers.mapped(lay, "FROM_LEVEL", "TO_LEVEL", "LEFT_JURIS", "RIGHT_JURIS")
    feats = layers.read_all(ask, lay, layers.one_of(lay, "CLASS", walkable) if walkable else "1=1", canons,
                            offset_deg=SIMPLIFY_DEG)
    ground_level = _level(lay.spec.get("ground_level"), 1)
    rows = []
    for a, g in feats:
        path = flatten(g)
        try:
            rid = int(a.get("SEGMENT"))
        except (TypeError, ValueError):
            continue
        if path is None or not 0 < rid < 2 ** 31:
            continue
        ground = all(_level(a.get(c), ground_level) == ground_level for c in ("FROM_LEVEL", "TO_LEVEL"))
        rows.append((rid, layers.code(a.get("CLASS")), int(ground), layers.code(a.get("LEFT_JURIS")),
                     layers.code(a.get("RIGHT_JURIS")), json.dumps(path, separators=(",", ":")), signature(path, ground)))
    if not rows:
        raise WalkFactsError("%s listed no street; kept the ones on file" % _what(lay))
    _not_fewer(store, lay.name, len(rows), _what(lay), accept_fewer)
    con = store.con
    with con:
        con.execute("CREATE TEMP TABLE IF NOT EXISTS seen (id INTEGER PRIMARY KEY)")
        con.execute("DELETE FROM seen")
        con.executemany("INSERT OR IGNORE INTO seen (id) VALUES (?)", [(r[0],) for r in rows])
        for table in ("road", "grade", "near"):
            con.execute("DELETE FROM %s WHERE id NOT IN (SELECT id FROM seen)" % table)
        con.executemany("INSERT INTO road (id, cls, ground, lj, rj, path, sig, homes, tier, prio) VALUES "
                        "(?, ?, ?, ?, ?, ?, ?, 0, 9, 0) ON CONFLICT(id) DO UPDATE SET cls = excluded.cls, ground = "
                        "excluded.ground, lj = excluded.lj, rj = excluded.rj, path = excluded.path, sig = excluded.sig", rows)
        _took(store, lay, len(rows))
    say("  Streets: %d (%s)" % (len(rows), _what(lay)))


def _level(v, default):
    """A road end's level as a whole number; one that is absent or not a number counts as `default`."""
    try:
        return int(float(v))
    except (TypeError, ValueError, OverflowError):
        return default


def _rings(geometry):
    """A parcel's rings, or a point as a ring of one; [] for anything else."""
    g = geometry or {}
    raw = g.get("rings") if g.get("rings") else ([[[g["x"], g["y"]]]] if "x" in g and "y" in g else [])
    out = []
    for r in raw or []:
        pts = [_degrees(p) for p in r or []]
        if None not in pts and (len(pts) >= 3 or ("x" in g and pts)):
            out.append(pts)
    return out if out and not _broken([p for r in out for p in r]) else []


def place_kinds(lay):
    """({class value: kind}, the kind of every feature or None): how a place layer's features are kept."""
    kinds = {layers.code(v): kind for name, kind in KINDS.items() for v in layers.classes(lay, name)}
    return kinds, None if kinds else PLACE_LAYERS[lay.name]


def read_places(store, ask, lay, say=print, accept_fewer=False):
    kinds, every = place_kinds(lay)
    if not kinds and every is None:
        raise WalkFactsError("the region pack names no classes for %s (region.json: layers.%s.classes)" % (_what(lay), lay.name))
    wanted = [v for name in KINDS for v in layers.classes(lay, name)]
    feats = layers.read_all(ask, lay, layers.one_of(lay, "CLASS", wanted) if wanted else "1=1", ("CLASS",) if wanted else (),
                            page=LANDUSE_PAGE, offset_deg=SIMPLIFY_DEG)
    rows = []
    for a, g in feats:
        kind, rings = kinds.get(layers.code(a.get("CLASS")), every), _rings(g)
        if kind and rings:
            rows.append((lay.name, int(a["OBJECTID"]), kind, json.dumps(rings, separators=(",", ":"))))
    if not rows:
        raise WalkFactsError("%s listed none of the places the region pack names; kept the ones on file" % _what(lay))
    _not_fewer(store, lay.name, len(rows), _what(lay), accept_fewer)
    with store.con:
        store.con.execute("DELETE FROM place WHERE layer = ?", (lay.name,))
        store.con.executemany("INSERT OR REPLACE INTO place (layer, oid, kind, rings) VALUES (?, ?, ?, ?)", rows)
        _took(store, lay, len(rows))
    say("  Schools, places of worship and shopping centres: %d (%s)" % (len(rows), _what(lay)))


def read_sidewalks(store, ask, lay, say=print, accept_fewer=False):
    active = {layers.code(v) for v in layers.values_of(lay.spec.get("active"))}
    status = layers.mapped(lay, "STATUS") if active else []
    rows = []
    for a, g in layers.read_all(ask, lay, "1=1", status):
        path = flatten(g)
        if path and (not status or layers.code(a.get("STATUS")) in active | {""}):
            rows.append((int(a["OBJECTID"]), json.dumps(path, separators=(",", ":"))))
    if not rows:
        raise WalkFactsError("%s listed no sidewalk; kept the ones on file" % _what(lay))
    _not_fewer(store, lay.name, len(rows), _what(lay), accept_fewer)
    with store.con:
        store.con.execute("DELETE FROM walkway")
        store.con.executemany("INSERT OR REPLACE INTO walkway (oid, path) VALUES (?, ?)", rows)
        _took(store, lay, len(rows))
    say("  Sidewalks: %d stretches (%s)" % (len(rows), _what(lay)))


# in the order they are read; the roads first, everything else is about them
READERS = {"roads": read_roads, **{name: read_places for name in PLACE_LAYERS}, "sidewalks": read_sidewalks}


def read_layers(store, region, cfg, refresh, accept_fewer, say, ask=None):
    """Read what is due. A layer that cannot be read, or is refused, is said, and the run goes on with the one on file.
    One the region pack no longer names is forgotten."""
    for name, read in READERS.items():
        lay = region.layer(name)
        if lay is None:
            with store.con:
                if name in PLACE_LAYERS:
                    store.con.execute("DELETE FROM place WHERE layer = ?", (name,))
                elif name == "sidewalks":
                    store.con.execute("DELETE FROM walkway")
                if store.meta("spec_" + name):
                    store.con.execute("DELETE FROM meta WHERE k IN (?, ?, ?)", ("read_" + name, "n_" + name, "spec_" + name))
                    store.set_meta(near_built="")
            continue
        age = store.age_days("read_" + name)
        if not refresh and age is not None and age < LAYER_DAYS and store.meta("spec_" + name) == _spec(lay):
            continue
        s = settings(cfg)
        fetch = ask or layers.Fetcher("street facts", cfg, mode=s["fetch"], pause=s["pause"], say=say).ask
        try:
            with contextlib.nullcontext() if lay.kind == "file" else polite.slot(cfg, "street facts", say=say):
                read(store, fetch, lay, say, accept_fewer=accept_fewer)
        except (WalkFactsError, layers.LayerError, polite.Trouble) as e:
            say("  %s; going on with what is on file" % e)


# ---------------------------------------------------------------- which streets first
def home_counts(folder):
    """{segment: homes} from the region's address points on this computer, or None when they are not there yet."""
    p = Path(folder) / "points.sqlite"
    if not p.exists():
        return None
    try:
        with contextlib.closing(_open_ro(p, 30)) as con:
            return {int(s): int(n) for s, n in as_now(con).execute(
                "SELECT segment, COUNT(*) FROM cpts WHERE segment IS NOT NULL AND segment > 0 GROUP BY segment")}
    except (sqlite3.Error, ValueError, TypeError):
        return None


def rank(store, homes, centres, plane, residential=(), say=print):
    """Tier 0: the streets with homes; 1: those in the same NEAR_HOMES_M square as one, or the next; 9: the rest (not
    graded). prio: kilometres to the nearest of the pack's places. Without the address points, the streets of the
    region's residential classes count as having homes; with none named, every street does."""
    residential = {layers.code(v) for v in residential}
    cen = [plane.xy(lon, lat) for lat, lon in centres]
    rows, home_squares = [], set()
    for rid, cls, path in store.con.execute("SELECT id, cls, path FROM road").fetchall():
        p = json.loads(path)
        m = p[len(p) // 2]
        x, y = plane.xy(m[0], m[1])
        square = (int(x // NEAR_HOMES_M), int(y // NEAR_HOMES_M))
        n = homes.get(rid, 0) if homes is not None else int(not residential or cls in residential)
        rows.append((rid, n, square, x, y))
        if n > 0:
            home_squares.add(square)
    out, counts = [], [0, 0, 0]
    for rid, n, (gx, gy), x, y in rows:
        if n > 0:
            tier = 0
        elif any((gx + i, gy + j) in home_squares for i in (-1, 0, 1) for j in (-1, 0, 1)):
            tier = 1
        else:
            tier = 9
        counts[min(tier, 2)] += 1
        prio = min((math.hypot(x - cx, y - cy) for cx, cy in cen), default=0.0) / 1000.0
        out.append((n if homes is not None else 0, tier, round(prio, 2), rid))
    with store.con:
        store.con.executemany("UPDATE road SET homes = ?, tier = ?, prio = ? WHERE id = ?", out)
    say("  Streets with homes: %d; near them: %d; the rest (not graded): %d" % tuple(counts))
    return counts


# ---------------------------------------------------------------- what is near, and the sidewalks
def _complete(lay):
    """fn(class, left, right): is the region's sidewalk record complete on such a street? Never, unless the pack says so."""
    raw = lay.spec.get("complete_for") if lay is not None else None
    if raw == "all":
        return lambda cls, lj, rj: True
    if not isinstance(raw, dict) or not raw:
        return lambda cls, lj, rj: False
    juris = {layers.code(v) for v in layers.values_of(raw.get("jurisdictions"))}
    cl = {layers.code(v) for v in layers.values_of(raw.get("classes"))}
    if not juris and not cl:
        return lambda cls, lj, rj: False
    return lambda cls, lj, rj: (not juris or (lj in juris and rj in juris)) and (not cl or cls in cl)


def build_near(store, region, plane, say=print):
    places = Index(1000.0)
    for kind, rings in store.con.execute("SELECT kind, rings FROM place"):
        pr = [[plane.xy(x, y) for x, y in r] for r in json.loads(rings)]
        b = _box([p for r in pr for p in r])
        places.add(b, (kind, pr, b))
    walks = Index(250.0)
    known = False
    for (path,) in store.con.execute("SELECT path FROM walkway"):
        pr = [plane.xy(x, y) for x, y in json.loads(path)]
        walks.add(_box(pr), pr)
        known = True                                         # "no sidewalk" is a claim: only once the layer was read
    complete = _complete(region.layer("sidewalks"))
    rows = []
    for rid, cls, lj, rj, path in store.con.execute("SELECT id, cls, lj, rj, path FROM road WHERE tier < 9").fetchall():
        st = stations(json.loads(path))
        if not st:
            rows.append((rid, None, None, None, None))       # no length: nothing near, and not asked again
            continue
        sp = [plane.xy(x, y) for _s, x, y, _ux, _uy in st]
        nr = near_of(sp, places)
        sw = None
        if known:
            sides = sidewalk_sides([(x, y, ux, uy) for (x, y), (_s, _x, _y, ux, uy) in zip(sp, st)], walks)
            sw = sides if sides or complete(cls, lj, rj) else None
        rows.append((rid, json.dumps(nr["schools"], separators=(",", ":")) if nr["schools"] else None, nr["church"], nr["shop"], sw))
        if len(rows) % 20000 == 0:
            say("  Near and sidewalks: %d streets" % len(rows))
    with store.con:
        store.con.execute("DELETE FROM near")
        store.con.executemany("INSERT INTO near (id, schools, church, shop, sw) VALUES (?, ?, ?, ?, ?)", rows)
        store.set_meta(near_built=dt.date.today().isoformat())
    say("  Schools, places of worship, shopping centres and sidewalks worked out for %d streets" % len(rows))
    return len(rows)


# ---------------------------------------------------------------- heights
class Heights:
    """The region's elevation layer: ask([[lon, lat], ...]) -> [metres or None], None where the service gave none or
    something that is no ground of the region's. Raises polite.Trouble for a service that does not answer."""

    def __init__(self, lay, cfg=None, say=None, post=None):
        self.lay, spec = lay, lay.spec
        self.remote = lay.kind != "file"
        url = USGS_3DEP if lay.kind == "usgs_3dep" else lay.url
        self.url = url if url.endswith("/getSamples") else url + "/getSamples"
        self.credit = lay.source or ("USGS 3D Elevation Program" if lay.kind == "usgs_3dep" else "")
        self.low, self.high = _float(spec.get("low"), LOW), _float(spec.get("high"), HIGH)
        self.metres = 0.3048 if str(spec.get("unit") or "").lower() in ("ft", "feet") else 1.0
        self.steepest = _float(spec.get("steepest_street"), STEEPEST_STREET)
        self.check_points = [[float(p[0]), float(p[1])] for p in spec.get("check_points") or []
                             if isinstance(p, (list, tuple)) and len(p) == 2 and all(_float(v, None) is not None for v in p)]
        self.grid = None
        self.post = post
        if self.remote and post is None:
            if lay.kind not in ("usgs_3dep", "arcgis_image") or not url.startswith("http"):
                raise WalkFactsError("the region pack's elevation layer needs a kind (usgs_3dep, arcgis_image with a url, or "
                                     "file with a path)")
            s = settings(cfg)
            self.post = layers.Fetcher("street grades", cfg, mode=s["fetch"], pause=s["pause"], say=say).ask

    def ask(self, points):
        if not self.remote:
            return [self._keep(self._from_grid(x, y)) for x, y in points]
        body = urllib.parse.urlencode({
            "geometry": json.dumps({"points": points, "spatialReference": {"wkid": 4326}}, separators=(",", ":")),
            "geometryType": "esriGeometryMultipoint", "returnFirstValueOnly": "true",
            "interpolation": "RSP_BilinearInterpolation", "outFields": "", "f": "json"}).encode()
        try:
            res = self.post(self.url, body)
        except layers.LayerError as e:
            raise WalkFactsError(str(e)) from None
        samples = res.get("samples") if isinstance(res, dict) else None
        if not isinstance(samples, list):
            raise WalkFactsError("the elevation service answered without samples")
        out = [None] * len(points)
        for s in samples:                                    # each sample names its point's place in the request
            try:
                i, v = int(s.get("locationId")), float(s.get("value"))
            except (AttributeError, TypeError, ValueError):
                continue
            if 0 <= i < len(points):
                out[i] = self._keep(v)
        return out

    def _keep(self, v):
        if v is None or not math.isfinite(v):
            return None
        v *= self.metres
        return v if self.low <= v <= self.high else None

    def _from_grid(self, lon, lat):
        """A file of heights: {"lat0", "lon0", "step" (degrees), "heights": [[west ... east], ...]}, south to north."""
        if self.grid is None:
            try:
                g = json.loads(self.lay.path().read_text(encoding="utf-8"))
                self.grid = (float(g["lat0"]), float(g["lon0"]), float(g["step"]), g["heights"])
                if not self.grid[2] > 0 or any(v is not None and not isinstance(v, (int, float)) for r in g["heights"] for v in r):
                    raise ValueError
            except (OSError, ValueError, KeyError, TypeError):
                raise WalkFactsError("the region's elevation file cannot be read") from None
        lat0, lon0, step, rows = self.grid
        fy, fx = (lat - lat0) / step, (lon - lon0) / step
        r, c = int(math.floor(fy)), int(math.floor(fx))
        if r < 0 or c < 0 or r + 1 >= len(rows) or c + 1 >= len(rows[r]):
            return None
        four = (rows[r][c], rows[r][c + 1], rows[r + 1][c], rows[r + 1][c + 1])
        if any(v is None for v in four):
            return None
        u, w = fx - c, fy - r
        return (four[0] * (1 - u) + four[1] * u) * (1 - w) + (four[2] * (1 - u) + four[3] * u) * w


def _float(v, default):
    try:
        f = float(v)
    except (TypeError, ValueError):
        return default
    return f if math.isfinite(f) else default


def check_points(heights, con=None, region=None):
    """Public ground the service always answers for: the region pack's own points; else up to three streets it has
    answered before; else the streets with the most homes; else the middle of the region."""
    if heights.check_points:
        return heights.check_points
    if con is not None:
        for sql in ("SELECT r.path FROM road r JOIN grade g ON g.id = r.id WHERE g.z0 IS NOT NULL ORDER BY r.id",
                    "SELECT path FROM road WHERE ground = 1 ORDER BY homes DESC, id LIMIT 3"):
            paths = con.execute(sql).fetchall()
            if paths:
                pick = sorted({0, len(paths) // 2, len(paths) - 1})
                return [json.loads(paths[i][0])[0] for i in pick]
    if region is not None and region.configured:
        lat0, lat1, lon0, lon1 = region.box
        return [[round((lon0 + lon1) / 2, 6), round((lat0 + lat1) / 2, 6)]]
    raise WalkFactsError("no point to ask about (region.json: layers.elevation.check_points)")


def grade_todo(store, limit=None, today=None):
    """The streets still to grade, (id, path, sig, ground, tier, prio): none yet, a new shape, or heights the service
    left out RETRY_DAYS ago or more. Homes first, nearest the pack's places first."""
    since = ((today or dt.date.today()) - dt.timedelta(days=RETRY_DAYS)).isoformat()
    return store.con.execute(
        "SELECT r.id, r.path, r.sig, r.ground, r.tier, r.prio FROM road r LEFT JOIN grade g ON g.id = r.id WHERE r.tier < 9 "
        "AND (g.id IS NULL OR (g.sig IS NOT r.sig AND NOT (g.sig = 'miss:' || r.sig AND g.at > ?))) "
        "ORDER BY r.tier, r.prio, r.id LIMIT ?", (since, -1 if limit is None else int(limit))).fetchall()


def _square(path, plane, cell=AREA_M):
    """The AREA_M square a street's middle point lies in, or None for a path that cannot be read."""
    try:
        m = path[len(path) // 2]
        x, y = plane.xy(m[0], m[1])
        return int(x // cell), int(y // cell)
    except (IndexError, TypeError, ValueError):
        return None


def by_area(todo, plane, cell=AREA_M, slack=AREA_SLACK_KM, ring=AREA_RING):
    """The same streets in the same tiers, square by square, so one request's points lie close together: a service
    answers a compact request several times faster than one spread over several towns.

    The next square is the nearest one, at most `ring` squares away, whose first street is no more than `slack` km further
    from the pack's places than the nearest street still waiting; where there is none, that nearest street's own. So
    the whole stays nearest-first within a few kilometres. (Exactly nearest-first would jump between towns at nearly
    every square: do not "fix" it.) A path that cannot be read makes a group of its own."""
    groups, first = {}, {}
    for n, row in enumerate(todo):
        try:
            sq = _square(json.loads(row[1]), plane, cell)
        except (TypeError, ValueError):
            sq = None
        key = (row[4],) + (sq or (None, None))
        if key not in groups:
            groups[key] = []
            first[key] = (row[5] if len(row) > 5 and row[5] is not None else 0.0, n)
        groups[key].append(row)
    out = []
    for tier in sorted({k[0] for k in groups}):
        keys = sorted((k for k in groups if k[0] == tier), key=first.get)
        left, i, cur = set(keys), 0, None
        while left:
            while keys[i] not in left:
                i += 1
            nxt, furthest = None, first[keys[i]][0] + slack
            for r in range(1, ring + 1) if cur is not None and cur[1] is not None else ():
                around = ((tier, cur[1] + dx, cur[2] + dy) for dx in range(-r, r + 1)
                          for dy in (range(-r, r + 1) if abs(dx) == r else (-r, r)))
                nxt = min((k for k in around if k in left and first[k][0] <= furthest), key=first.get, default=None)
                if nxt is not None:
                    break
            cur = nxt if nxt is not None else keys[i]
            left.discard(cur)
            out += groups[cur]
    return out


def _cut(work, batch, cap):
    """How many of `work`'s points [(street, point)] the next request takes: `batch`, but a street is not split where it
    need not be. One that would run past the end is left whole for the next request when this one is already half
    full; else it is taken whole when that stays within half as many again and within `cap`. So a stop loses at most
    the answers for the one street being asked, unless a street alone is longer than that."""
    n = min(batch, len(work))
    if n >= len(work) or work[n][0] != work[n - 1][0]:
        return n
    rid = work[n - 1][0]
    start, end = n - 1, n
    while start > 0 and work[start - 1][0] == rid:
        start -= 1
    while end < len(work) and work[end][0] == rid:
        end += 1
    if start >= batch // 2:
        return start
    return end if end <= min(cap, batch + batch // 2) else n


# ---------------------------------------------------------------- resting a service
def _parse_until(v):
    try:
        return dt.datetime.strptime(v, "%Y-%m-%dT%H:%M:%SZ").replace(tzinfo=dt.timezone.utc) if v else None
    except (TypeError, ValueError):
        return None


def _later(now, seconds):
    """now + seconds, never more than REST_MAX_S: a server's answer can be nonsense."""
    s = _float(seconds, REST_MAX_S)
    return now + dt.timedelta(seconds=max(0.0, min(s, REST_MAX_S)))


def _clock(until):
    return until.astimezone().strftime("%H:%M")


def _rest(store, until, why, say):
    """Keep `until`, so that no run asks before it, and give the ComeBack that ends this one."""
    store.set_meta(elev_not_before=until.strftime("%Y-%m-%dT%H:%M:%SZ"))
    store.con.commit()
    message = "%s; asking it again after %s" % (why, _clock(until))
    say("  Hills: " + message)
    return ComeBack(message, until)


def rest_until(folder, now=None):
    """The time (UTC) the elevation service rests until, when that is still ahead, else None. Reads only."""
    p = db_path(folder)
    if not p.exists():
        return None
    try:
        with contextlib.closing(_open_ro(p)) as con:
            r = con.execute("SELECT v FROM meta WHERE k = 'elev_not_before'").fetchone()
    except sqlite3.Error:
        return None
    t, now = _parse_until(r[0] if r else None), now or _utcnow()
    return min(t, now + dt.timedelta(seconds=REST_MAX_S)) if t is not None and t > now else None


def _busy(e):
    """Is a Trouble one that asking later may cure (busy, a timeout, a dropped line), and not a request refused?"""
    return e.kind == "busy" or e.transient


# ---------------------------------------------------------------- the hills
BLANK = {k: None for k in ("z0", "z1", "rise", "fall", "ta", "tb", "gmax", "cl", "cr")}


def _judge(heights, chunk, pending, uniq, where, z, checks, batch):
    """What a reply with heights missing means, by asking again: "" (nothing to look into), "cut" (the service leaves
    points out of a big request that it answers alone: ask smaller ones), "tiny" (it does so even at the smallest
    size), "gap" (water, or the edge of its map: those streets wait RETRY_DAYS) or "dead" (it answers nothing).

    Only a street's own points count: a side point left out is only a side not known. Looked into when more than
    MAX_MISSING of them are missing, or when the reply stops short (two or more points left out at its very end). What
    is asked again alone is a few of the reply's own missing points: of a short one the start, middle and end of what it
    left out, and always its first missing street points."""
    own = [(z[k], uniq[k]) for (rid, i), k in zip(chunk, where) if i < len(pending[rid][0])]
    missing = [p for v, p in own if v is None]
    tail = 0
    while tail < len(z) and z[len(z) - 1 - tail] is None:
        tail += 1
    over = len(missing) > MAX_MISSING * len(own)
    if tail < 2 and not over:
        return "", 0, 0
    first = len(z) - tail
    again = [uniq[k] for k in sorted({first, first + tail // 2, len(z) - 1})] if tail >= 2 else []
    lost = []
    for p in missing:
        if len(lost) < 3 and p not in lost:
            lost.append(p)
    again += [p for p in lost if p not in again]
    if any(v is not None for v in heights.ask(again)):
        return ("cut" if batch > MIN_BATCH or len(uniq) > MIN_BATCH else "tiny"), len(missing), len(own)
    if not over:
        return "", 0, 0
    answered = all(v is not None for v in heights.ask(checks))
    return ("gap" if answered else "dead"), len(missing), len(own)


def run_heights(store, heights, cfg=None, plane=None, deadline=None, say=print, slot=True, clock=time.monotonic, stop=None,
                gap=time.sleep, now=None):
    """Grade the streets still to do, until done, `stop()` or the deadline (of `clock`). Every answer is kept as it
    comes. Returns (done, left). Raises ComeBack when the service is to be left alone a while."""
    now = now or _utcnow
    todo = grade_todo(store)
    total = len(todo)
    if not total:
        say("  Hills: every street is done")
        return 0, 0
    until = _parse_until(store.meta("elev_not_before"))
    if until is not None and until > now():
        raise _rest(store, min(until, _later(now(), REST_MAX_S)), "the elevation service is resting (%d streets left)" % total, say)
    batch = cap = settings(cfg)["batch"]         # cap: the most a request may ever ask for
    checks = check_points(heights, store.con)
    say("  Hills: %d streets to work out" % total)
    queue, at = by_area(todo, plane), 0
    today = dt.date.today().isoformat()
    started = clock()
    pending = {}                                 # street -> [stations, points, heights so far, sig, how many answered]
    work = []                                    # (street, which of its points) waiting for a request
    last_square = None                           # of the last street put in `work`
    done = missed = odd = replies = gaps = gap_row = 0
    spells, spell_times = 0, []                  # busy spells in a row, and when each began
    failed, good = {}, 0                         # size -> how often it failed; answers in a row at a smaller size
    tight = False                                # hold requests to `batch`: no long street taken whole
    held = None                                  # the download slot

    def write(rows):
        with store.con:
            store.con.executemany(
                "INSERT OR REPLACE INTO grade (id, sig, z0, z1, rise, fall, ta, tb, gmax, cl, cr, at)"
                " VALUES (:id, :sig, :z0, :z1, :rise, :fall, :ta, :tb, :gmax, :cl, :cr, :at)", rows)
            store.set_meta(grades_at=today, elev_source=heights.credit)

    def let_go():
        nonlocal held
        if held is not None:
            held.__exit__(None, None, None)
            held = None

    try:
        while True:
            if stop is not None and stop():
                break
            if deadline is not None and clock() >= deadline:
                say("  Hills: stopped at the deadline; the next run goes on from here")
                break
            # ---- the next streets, of one square and its neighbours
            while len(work) < batch and at < len(queue):
                rid, path, sig, ground = queue[at][:4]
                p = json.loads(path)
                sq = _square(p, plane)
                if ground and work and sq is not None and last_square is not None \
                        and max(abs(sq[0] - last_square[0]), abs(sq[1] - last_square[1])) > 1:
                    break                                    # not beside the last: the next request
                at += 1
                st, pts = sample_points(p) if ground else ([], [])
                if not st:                                   # off the ground, or no length: no grade, never asked again
                    write([dict(BLANK, id=rid, sig=sig, at=today)])
                    done += 1
                    continue
                pending[rid] = [st, pts, [None] * len(pts), sig, 0]
                work.extend((rid, i) for i in range(len(pts)))
                last_square = sq or last_square
            if not work:
                break
            n = _cut(work, batch, batch if tight else cap)
            chunk, work = work[:n], work[n:]
            # each point once a request (streets share their corners), so nothing hangs on what a service does with two
            uniq, where, seen = [], [], {}
            for rid, i in chunk:
                pt = tuple(pending[rid][1][i])
                if pt not in seen:
                    seen[pt] = len(uniq)
                    uniq.append(list(pt))
                where.append(seen[pt])
            if slot and (held is None or replies % SLOT_REQUESTS == 0):
                if held is not None:
                    let_go()
                    gap(SLOT_GAP_S)
                held = polite.slot(cfg, "street grades", say=say)
                held.__enter__()
            # ---- the request, and what a reply with heights missing means
            try:
                z = heights.ask(uniq)
                verdict, n_missing, n_own = _judge(heights, chunk, pending, uniq, where, z, checks, batch)
            except polite.Trouble as e:
                if batch > MIN_BATCH and replies == 0 and (e.kind == "other" or e.status in (400, 413)):
                    batch = cap = max(MIN_BATCH, batch // 2)     # a size the service refuses
                    work = chunk + work
                    say("  Hills: asking for %d points at a time" % batch)
                    continue
                if not _busy(e):
                    raise
                if e.retry_after is not None and e.retry_after > BUSY_WAIT_S:
                    until = _later(now(), e.retry_after)
                    raise _rest(store, until, "the elevation service asked for a rest of %d minutes" % max(
                        1, int(math.ceil((until - now()).total_seconds() / 60.0))), say) from None
                t = clock()
                spell_times = [x for x in spell_times if t - x < BUSY_WINDOW_S]
                if max(spells, len(spell_times)) >= BUSY_MAX:
                    raise _rest(store, _later(now(), BUSY_REST_S),
                                "the elevation service kept failing through %d waits of %d minutes"
                                % (max(spells, len(spell_times)), int(BUSY_WAIT_S // 60)), say) from None
                spells += 1
                spell_times.append(t)
                failed[batch] = failed.get(batch, 0) + 1
                good = 0
                work = chunk + work
                batch = max(MIN_BATCH, batch // 2)
                if deadline is not None and clock() + BUSY_WAIT_S >= deadline:
                    say("  Hills: the elevation service is busy and the deadline is near; the next run goes on")
                    break
                say("  Hills: the elevation service is busy (%s); waiting %d minutes, then asking for %d points at a time "
                    "(%d of %d)" % (e.message, int(BUSY_WAIT_S // 60), batch, spells, BUSY_MAX))
                let_go()                                     # other downloads may run meanwhile
                gap(BUSY_WAIT_S)
                continue
            replies += 1
            spells = 0
            if verdict == "dead":
                raise WalkFactsError("the elevation service left %d of %d heights out, and ground it always answers for "
                                     "too; stopped, nothing wrong kept" % (n_missing, n_own))
            if verdict == "tiny":
                raise WalkFactsError("the elevation service leaves heights out of requests of %d points that it answers "
                                     "one by one; stopped, nothing wrong kept" % len(uniq))
            if verdict == "cut":
                failed[batch] = failed.get(batch, 0) + 1
                good = 0
                work = chunk + work
                tight = tight or batch <= MIN_BATCH          # a long street taken whole: asked at the smallest size first
                batch = max(MIN_BATCH, batch // 2)
                say("  Hills: the elevation service left heights out of a request that it answers alone; asking for %d "
                    "points at a time" % batch)
                continue
            if verdict == "gap":
                gaps += 1
                gap_row += 1
                if gap_row >= GAP_ROW or (replies >= GAP_AFTER and gaps > GAP_SHARE * replies):
                    raise WalkFactsError(
                        "the elevation service left heights out of %s, though it answers for ground it always answers for; "
                        "stopped, so whole areas are not put off for %d days"
                        % ("%d replies in a row" % gap_row if gap_row >= GAP_ROW else "%d of %d replies" % (gaps, replies),
                           RETRY_DAYS))
                if gaps == 1:
                    say("  Hills: the elevation service has no heights for some points here (water, or the edge of its map); "
                        "those streets are asked again in %d days" % RETRY_DAYS)
            else:
                gap_row = 0
            if batch < cap:
                good += 1
                up = min(cap, batch * 2)
                if good >= GROW_AFTER * 2 ** max(0, failed.get(up, 0) - 1):
                    batch, good, tight = up, 0, False
                    say("  Hills: asking for %d points at a time again" % batch)
            # ---- the streets whose every point is answered now
            rows = []
            for (rid, i), k in zip(chunk, where):
                street = pending[rid]
                street[2][i] = z[k]
                street[4] += 1
                if street[4] < len(street[1]):
                    continue
                st, _pts, zs, sig, _n = pending.pop(rid)
                if any(v is None for v in zs[:len(st)]):
                    rows.append(dict(BLANK, id=rid, sig="miss:" + sig, at=today))    # asked again, never "no grade"
                    missed += 1
                    continue
                g = grade_of(st, zs, heights.steepest)
                rows.append(dict(g or BLANK, id=rid, sig=sig, at=today))
                done += 1
                odd += g is None
            if rows:
                write(rows)
            if replies % 50 == 0:
                took = clock() - started
                say("  Hills: %d of %d streets (%d %%)%s" % (
                    done, total, 100 * done // total,
                    ", about %d min left" % int((total - done) * took / done / 60 + 1) if done and took > 0 else ""))
    except ComeBack as e:
        e.done = done
        say("  Hills: %d streets worked out this run before the rest" % done)
        raise
    finally:
        let_go()
    left = total - done - missed
    say("  Hills: %d streets worked out this run%s, %d left%s" % (
        done, " (%d of them with a profile no street has: no grade)" % odd if odd else "", left,
        " (%d more whose heights the service left out: asked again in %d days)" % (missed, RETRY_DAYS) if missed else ""))
    return done, left


# ---------------------------------------------------------------- the whole run
@contextlib.contextmanager
def build_lock(folder):
    """One build at a time on this computer: two would ask for every street twice. A second one stops at once."""
    Path(folder).mkdir(parents=True, exist_ok=True)
    fd = os.open(str(Path(folder) / LOCK_FILE), os.O_RDWR | os.O_CREAT, 0o600)
    try:
        if fcntl is not None:
            try:
                fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except OSError:
                raise WalkFactsError("another street-facts build is running on this computer; this one stops (the other "
                                     "goes on)") from None
        yield
    finally:
        os.close(fd)                                         # closing lets the lock go


def centres_of(cfg):
    """The identity pack's places, [(lat, lon)]: the streets nearest them come first. [] when it names none."""
    try:
        from .pack import load_pack
        return list(load_pack(cfg.get("pack_dir")).places.values())
    except Exception:                                        # noqa: BLE001 -- only an order; never stops a build
        return []


def build(cfg, hours=None, refresh=False, accept_fewer=False, say=print, ask=None, heights=None, homes=None, centres=None,
          clock=time.monotonic, gap=time.sleep):
    """Read what is due of the region's layers, work out what is near each street and its sidewalks, then its hills
    until done or `hours` have passed. Safe to stop and run again. Returns {graded, left}."""
    region, folder = R.load(cfg), folder_of(cfg)
    roads = region.layer("roads")
    if roads is None or not region.configured:
        raise WalkFactsError("the region pack names no roads layer (region.json: layers.roads)")
    plane = Plane.of(region)
    with build_lock(folder):
        store = Store(folder, region.id)
        try:
            deadline = clock() + hours * 3600 if hours else None
            read_layers(store, region, cfg, refresh, accept_fewer, say, ask)
            if not store.con.execute("SELECT 1 FROM road LIMIT 1").fetchone():
                raise WalkFactsError("no streets on file yet, and the region's roads layer could not be read")
            homes = homes if homes is not None else home_counts(folder)
            if homes is None:
                say("  The region's address points are not on this computer yet (places update): residential streets first")
            rank(store, homes, centres if centres is not None else centres_of(cfg), plane, layers.classes(roads, "residential"),
                 say)
            unseen = store.one("SELECT COUNT(*) FROM road r LEFT JOIN near n ON n.id = r.id WHERE r.tier < 9 AND n.id IS NULL")
            if unseen or not store.meta("near_built"):
                build_near(store, region, plane, say)
            done = left = 0
            lay = region.layer("elevation")
            if lay is None:
                say("  Hills: the region pack names no elevation layer (region.json: layers.elevation)")
            else:
                heights = heights or Heights(lay, cfg, say)
                done, left = run_heights(store, heights, cfg, plane, deadline=deadline, say=say, slot=heights.remote,
                                         clock=clock, gap=gap)
            store.set_meta(built_at=_utcnow().strftime("%Y-%m-%dT%H:%M:%SZ"))
            store.con.commit()
            return {"graded": done, "left": left}
        finally:
            store.close()


def keep_building(cfg, hours=None, refresh=False, say=print, sleep=time.sleep, clock=time.monotonic, once=None, **kw):
    """build(), again after each rest the service asks for, until nothing is left or `hours` have passed: KEEP_ROUNDS at
    most, and no more after KEEP_IDLE rests in a row that worked out nothing. Raises the last ComeBack then."""
    once, ends, idle = once or build, clock() + hours * 3600 if hours else None, 0
    for turn in range(1, KEEP_ROUNDS + 1):
        try:
            return once(cfg, hours=(ends - clock()) / 3600 if ends else None, refresh=refresh, say=say, clock=clock, **kw)
        except ComeBack as e:
            wait = e.minutes() * 60 + 30
            idle = 0 if e.done else idle + 1
            if idle >= KEEP_IDLE or turn == KEEP_ROUNDS or (ends is not None and clock() + wait >= ends):
                raise
            say("  Waiting %d minutes (Ctrl-C stops; what was worked out is kept)" % e.minutes())
            sleep(wait)
            refresh = False                                  # the layers were read again in the first round


def check(cfg, say=print, heights=None):
    """One small request: does the elevation service answer, with heights that make sense? Not asked while it rests."""
    region, folder = R.load(cfg), folder_of(cfg)
    lay = region.layer("elevation")
    if lay is None and heights is None:
        raise WalkFactsError("the region pack names no elevation layer (region.json: layers.elevation)")
    until = rest_until(folder)
    if until is not None:
        say("Elevation service: resting until %s; not asked" % _clock(until))
        return None
    heights = heights or Heights(lay, cfg, say)
    pts = Reader(folder, region.id).ask(lambda con, _built: check_points(heights, con, region), None) \
        or check_points(heights, None, region)
    t = time.monotonic()
    z = heights.ask(pts)
    ok = sum(v is not None for v in z)
    say("Elevation service: %d of %d heights in %d ms (%s)" % (
        ok, len(pts), int((time.monotonic() - t) * 1000), ", ".join("-" if v is None else "%.1f m" % v for v in z)))
    if ok < len(pts):
        raise WalkFactsError("the elevation service left heights out")
    return z


def status(cfg, say=print):
    region, folder = R.load(cfg), folder_of(cfg)
    mode = settings(cfg)["mode"]
    say("Street facts: %s." % ("on" if mode == "on" else
                               'off (set "walkfacts": {"mode": "on"} in hub.json, then restart the hub)'))
    if not region.has("roads"):
        say("The region pack names no roads layer (region.json: layers.roads).")
    p = db_path(folder)
    if not p.exists():
        say("None on file yet (python -m zorderz_hub walkfacts build).")
        return {"mode": mode}
    with contextlib.closing(_open_ro(p, 30)) as con:
        meta = dict(con.execute("SELECT k, v FROM meta"))

        def n(sql, *args):
            return con.execute(sql, args).fetchone()[0]
        out = {"mode": mode, "streets": n("SELECT COUNT(*) FROM road"),
               "to_grade": n("SELECT COUNT(*) FROM road WHERE tier < 9"),
               "graded": n("SELECT COUNT(*) FROM grade WHERE ta IS NOT NULL"),
               "no_grade": n("SELECT COUNT(*) FROM grade WHERE ta IS NULL AND sig NOT LIKE 'miss:%'"),
               "missed": n("SELECT COUNT(*) FROM grade WHERE sig LIKE 'miss:%'"), "near": n("SELECT COUNT(*) FROM near"),
               "near_school": n("SELECT COUNT(*) FROM near WHERE schools IS NOT NULL"),
               "sidewalk_known": n("SELECT COUNT(*) FROM near WHERE sw IS NOT NULL"),
               "left": n("SELECT COUNT(*) FROM road r LEFT JOIN grade g ON g.id = r.id WHERE r.tier < 9 AND (g.id IS NULL OR "
                         "(g.sig IS NOT r.sig AND NOT (g.sig = 'miss:' || r.sig AND g.at > ?)))",
                         (dt.date.today() - dt.timedelta(days=RETRY_DAYS)).isoformat())}
    say("  Streets: %d (read %s); to work out: %d" % (out["streets"], meta.get("read_roads", "never"), out["to_grade"]))
    say("  Hills: %d worked out, %d with no grade (a bridge, a ramp, or not a street's profile), %d left" % (
        out["graded"], out["no_grade"], out["left"]))
    if out["missed"]:
        say("  Heights the service left out: %d streets, asked again %d days after" % (out["missed"], RETRY_DAYS))
    say("  Near: %d streets (%d near a school); sidewalks known for %d" % (out["near"], out["near_school"], out["sidewalk_known"]))
    until = rest_until(folder)
    if until is not None:
        out["rest_until"] = until.strftime("%Y-%m-%dT%H:%M:%SZ")
        say("  The elevation service is resting until %s; no run asks it before then" % _clock(until))
    for name in list(PLACE_LAYERS) + ["sidewalks"]:
        if meta.get("read_" + name):
            say("  %s read %s" % (name.replace("_", " ").capitalize(), meta["read_" + name]))
    say("  Last run %s%s" % (meta.get("built_at", "never"), "; %s" % meta["elev_source"] if meta.get("elev_source") else ""))
    return out


def run_command(cfg, args, say=None):
    say = say or (lambda t: print(t, flush=True))
    try:
        if args.action == "status":
            status(cfg, say)
            return 0
        if settings(cfg)["mode"] != "on":
            print('walkfacts %s: turned off on this hub (set "walkfacts": {"mode": "on"} in hub.json)' % args.action,
                  file=sys.stderr)
            return 1
        if args.action == "check":
            check(cfg, say)
            return 0
        say("Street facts: hills, schools, busy places and sidewalks (Ctrl-C stops; run it again to go on)")
        run = keep_building if args.keep_going else build
        r = run(cfg, say=say, hours=args.hours or None, refresh=bool(args.refresh), accept_fewer=bool(args.accept_fewer))
        say("Done for now: %d streets' hills worked out this run, %d left." % (r["graded"], r["left"]))
        return 0
    except KeyboardInterrupt:
        say("\nStopped. What was worked out is kept; run it again to go on.")
        return 130
    except ComeBack as e:
        print("walkfacts %s: %s (in %d minutes)" % (args.action, e, e.minutes()), file=sys.stderr)
        return COME_BACK
    except (WalkFactsError, polite.Trouble) as e:
        print("walkfacts %s: %s" % (args.action, e), file=sys.stderr)
        return 1
    except (ValueError, OSError, sqlite3.Error) as e:        # a short line, never a traceback
        print("walkfacts %s: %s (%s)" % (args.action, type(e).__name__, str(e)[:120]), file=sys.stderr)
        return 1


def _arguments(parser):
    parser.add_argument("action", choices=["status", "check", "build"])
    parser.add_argument("--hours", type=float, default=None, help="build: stop after this many hours (default: when done)")
    parser.add_argument("--refresh", action="store_true", help="build: read the region's layers again now")
    parser.add_argument("--accept-fewer", action="store_true", help="build: take a layer that came back over 10 %% smaller")
    parser.add_argument("--keep-going", action="store_true", help="build: when the elevation service needs a rest, wait and "
                                                                  "go on")


# ---------------------------------------------------------------- the website's door
def clean_ids(raw):
    """The segment ids asked: positive whole numbers, each once; None when not a list, or more than MAX_IDS."""
    if not isinstance(raw, list) or len(raw) > MAX_IDS:
        return None
    out = {}
    for v in raw:
        if isinstance(v, str) and v.isascii() and v.isdigit() and len(v) <= 12:
            v = int(v)
        if isinstance(v, int) and not isinstance(v, bool) and 0 < v < 2 ** 31:
            out[v] = True
    return list(out)


class Reader:
    """walkfacts.sqlite, read-only: a connection for each answer, closed after it (the server starts a thread a request).
    Another region's facts are not this one's."""

    def __init__(self, folder, region_id=""):
        self.path, self.region_id = db_path(folder), region_id

    def ask(self, fn, none):
        """fn(connection, the last run's time) on this region's facts; `none` when there are none."""
        if not self.path.exists():
            return none
        try:
            with contextlib.closing(_open_ro(self.path)) as con:
                meta = dict(con.execute("SELECT k, v FROM meta WHERE k IN ('built_at', 'region')"))
                return fn(con, meta.get("built_at") or "") if meta.get("region", "") == self.region_id else none
        except sqlite3.Error:
            return none

    def ready(self):
        """Is anything known yet?"""
        return self.ask(lambda con, _built: con.execute(
            "SELECT EXISTS (SELECT 1 FROM grade WHERE ta IS NOT NULL) OR EXISTS (SELECT 1 FROM near)").fetchone()[0] > 0, False)

    def answer(self, ids):
        """{ready, built, facts: {"<id>": {...}}}: only what is known; a segment nothing is known of is left out."""
        def read(con, built):
            facts = {}
            for i in range(0, len(ids), 500):
                part = ids[i:i + 500]
                for row in con.execute(
                        "SELECT r.id, r.path, r.sig, g.sig, g.z0, g.z1, g.rise, g.fall, g.ta, g.tb, g.gmax, g.cl, g.cr,"
                        " n.schools, n.church, n.shop, n.sw FROM road r LEFT JOIN grade g ON g.id = r.id"
                        " LEFT JOIN near n ON n.id = r.id WHERE r.id IN (%s)" % ",".join("?" * len(part)), part):
                    f = fact_of(row)
                    if f:
                        facts[str(row[0])] = f
            return {"ready": True, "built": built, "facts": facts}
        return self.ask(read, {"ready": False, "built": "", "facts": {}})


def fact_of(row):
    """One segment's facts as the website gets them, with its first and last point ([lat, lon]) so that it can tell which
    way the hub walked it; None when nothing is known. A grade worked out for an older shape is not said."""
    (_rid, path, sig, gsig, z0, z1, rise, fall, ta, tb, gmax, cl, cr, schools, church, shop, sw) = row
    out = {}
    if ta is not None and tb is not None and gsig == sig:
        out.update(z0=z0, z1=z1, rise=rise, fall=fall, ta=ta, tb=tb, gmax=gmax)
        out.update({k: v for k, v in (("cl", cl), ("cr", cr)) if v is not None})
    try:
        near = json.loads(schools) if schools else []
        p = json.loads(path)
        ends = {"p0": [p[0][1], p[0][0]], "p1": [p[-1][1], p[-1][0]]}
    except (ValueError, TypeError, IndexError):
        return None
    if near:
        out["schools"] = near
    out.update({k: int(v) for k, v in (("church", church), ("shop", shop), ("sw", sw)) if v is not None})
    return {**out, **ends} if out else None


def _reader(hub):
    return hub.once("walkfacts", lambda: Reader(folder_of(hub.cfg), R.load(hub.cfg).id))


def health(hub):
    """Whether street facts are on this computer: nothing of the store's."""
    if settings(hub.cfg)["mode"] != "on":
        return {"walkfacts": {"mode": "off"}, "walk_ready": False}
    return {"walkfacts": {"mode": "on"}, "walk_ready": _reader(hub).ready()}


def op_walk_facts(hub, body, audit):
    """{ready, built, facts: {"<segment id>": {...}}} for at most MAX_IDS road segments: public facts only."""
    if settings(hub.cfg)["mode"] != "on":
        raise OpError("walkfacts_off")
    ids = clean_ids(body.get("segs"))
    if ids is None:
        raise OpError("bad_request")
    audit["n"] = len(ids)
    return _reader(hub).answer(ids)


PART = Part(
    name="walkfacts", caller="app:zch-walk", flag="walk_only", ops={"walk_facts": op_walk_facts}, health=health,
    messages={"walkfacts_off": "Street facts are turned off on the hub computer."}, config=DEFAULTS,
    commands=(Command("walkfacts", "what streets are like to walk: status | check (one request to the elevation service) | "
                                   "build (the region's streets, busy places and sidewalks, then the hills; stops and "
                                   "goes on)", run_command, _arguments),),
)
