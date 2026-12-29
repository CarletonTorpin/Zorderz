"""Named areas and the homes in them: the region's communities and districts.

Some regions publish a list of named places: communities (villages, estates, neighborhood associations; each a
point) and districts (park or water districts, wards; each an area). Charts can split and filter sales by
them and rate them per 1,000 homes. The layers come from the region pack (region.py: "communities", "districts",
and its address points), and so does what they are called; with neither layer named, nothing here runs and
nothing is offered.

  * Communities: each as a point, with its town and what else the region maps of it.
  * Districts: the outline of each, with its website.
  * The region's address points inside each of them.
  * The region pack's `files.community_outlines`, a list that says which homes belong to a community:

        {"name": "Westvale Ridge", "polygon": [[lon, lat], ...]}            an outline
        {"name": ..., "streets": [{"zip", "name", "suffix", "from", "to"}]}  streets, or parts of them by house number
        {"name": ..., "district": "Westvale Park District"}                  one of the districts, as a whole
        {"name": ..., "radius_m": 500}                                       a circle around its point

    A community that is not in the list is a circle around its point (DEFAULT_RADIUS). "about" in an entry
    ({"any title": "any text"}) is kept with the community and stands in the export as columns of its own.

A layer is asked for the fields named above and no others: a name, phone number or email address it may carry is
a person's.

What leaves the hub: queries for public layers (the region's filter, the districts' own outlines, the streets
and outlines of the list). No customer, job or customer address is ever sent; customers are matched to the
address points here, by the import, and only the area's name is kept with the customer (never the address).

Kept beside the store (an import never wipes it):
    <store folder>/areas/territories.json   the communities and districts: how drawn, counts, outlines
    <store folder>/areas/addresses.csv.gz   the address points in every one of them, with its name
    <store folder>/areas/status.json        the last run
"""
import csv
import datetime as dt
import gzip
import hashlib
import json
import logging
import math
import os
import re
import threading
import time
import urllib.parse
from pathlib import Path

from . import polite as P
from . import region as R
from . import zipfacts as Z

_log = logging.getLogger("zorderz_hub.areas")

PAGE = 2000
MAX_PAGES = 400                        # 800,000 points in one area
DEFAULT_RADIUS = 300                   # metres: a community the region says nothing more about
AT_DEFAULT = (4, 50)
EVERY_DAYS = 30
FIRST_DELAY = 900
RETRY_HOURS = 20
PAUSE = 1.0                            # seconds between requests
BUDGET = 1500                          # requests a run at most
PROGRESS_EVERY = 30                    # seconds between "… so far" lines while one territory is read
MAX_RUN_HOURS = 2                      # a run still going after this stops cleanly and keeps the old data
REBUILD_DAYS = 90                      # rebuilt at least this often even when nothing seems to have changed
METHOD = 2                             # how points are read; a change rebuilds everything
SPLITS = ("community", "district")
UA = "zorderz-hub/{v} (named areas; the region's public layers; monthly)"


class AreasError(Exception):
    pass


def folder_of(cfg):
    return Path(cfg["store"]).with_name("areas")


def settings(cfg):
    f = dict(cfg.get("areas") or {})
    at = str(f.get("at", "%02d:%02d" % AT_DEFAULT))
    try:
        at_t = tuple(int(x) for x in at.split(":")[:2])
    except ValueError:
        at_t = AT_DEFAULT
    reg = R.load(cfg)
    has = reg.has("addresses") and (reg.has("communities") or reg.has("districts"))
    return {
        "mode": str(f.get("mode", "on")).lower() if has else "off",
        "fetch": str(f.get("fetch", "auto")).lower(),
        "place": reg.name,
        "region": reg,
        "communities_layer": reg.layer("communities"),
        "districts_layer": reg.layer("districts"),
        "addr": reg.layer("addresses"),
        "districts": "on" if reg.has("districts") and str(f.get("districts", "on")).lower() == "on" else "off",
        "every_days": max(1, int(f.get("every_days", EVERY_DAYS) or EVERY_DAYS)),
        "at": at_t,
    }


def community_label():
    return R.current().label("community")


def district_label():
    return R.current().label("district")


# ---------------------------------------------------------------- addresses as people write them
_DIRS = {"n": "n", "north": "n", "s": "s", "south": "s", "e": "e", "east": "e", "w": "w", "west": "w"}
_SUFFIX = {"street": "st", "st": "st", "avenue": "ave", "ave": "ave", "av": "ave", "road": "rd", "rd": "rd",
           "drive": "dr", "dr": "dr", "lane": "ln", "ln": "ln", "court": "ct", "ct": "ct", "place": "pl",
           "pl": "pl", "boulevard": "blvd", "blvd": "blvd", "way": "way", "wy": "way", "circle": "cir",
           "cir": "cir", "terrace": "ter", "ter": "ter", "trail": "trl", "trl": "trl", "glen": "gln", "gln": "gln",
           "point": "pt", "pt": "pt", "parkway": "pkwy", "pkwy": "pkwy", "highway": "hwy", "hwy": "hwy",
           "row": "row", "loop": "loop", "cove": "cv", "cv": "cv", "crest": "crst", "crst": "crst",
           "heights": "hts", "hts": "hts", "path": "path", "walk": "walk", "square": "sq", "sq": "sq"}


def street_key(text):
    """'1234 N. Main Street, Apt 5' -> (1234, 'n main st'); (None, '') without a house number. The import's
    ZIP estimate reads an address with the same words, so both read it alike."""
    s = str(text or "").casefold()
    m = re.match(r"^\s*(\d+)(?:-?[a-z]\b|-\d+)?\s+(.*)$", s)
    if not m:
        return None, ""
    rest = re.sub(r"[#,].*$|\b(?:apt|unit|ste|suite|spc|space|bldg)\b.*$", "", m.group(2))
    rest = re.sub(r"^\s*\d+/\d+\s+", "", rest)                # "123 1/2 Main St": the half is the number's
    words = [w for w in re.split(r"[^a-z0-9]+", rest) if w]
    words = [_SUFFIX.get(_DIRS.get(w, w), _DIRS.get(w, w)) for w in words]
    return int(m.group(1)), " ".join(words)


def point_line(a):
    """The address point as one line ('1234 N MAIN ST')."""
    parts = [str(a.get(k) or "").strip() for k in ("num", "predir", "name", "suffix", "postdir")]
    return " ".join(p for p in parts if p and p != "0")


# ---------------------------------------------------------------- geometry (lon, lat degrees)
def _in_ring(x, y, ring):
    inside, n = False, len(ring)
    j = n - 1
    for i in range(n):
        xi, yi = ring[i][0], ring[i][1]
        xj, yj = ring[j][0], ring[j][1]
        if (yi > y) != (yj > y) and x < (xj - xi) * (y - yi) / ((yj - yi) or 1e-12) + xi:
            inside = not inside
        j = i
    return inside


def in_rings(x, y, rings):
    """Even-odd over all rings (ArcGIS rings: outer rings and holes together)."""
    inside = False
    for r in rings:
        if _in_ring(x, y, r):
            inside = not inside
    return inside


def circle(lon, lat, metres, n=32):
    dlat = metres / 111320.0
    dlon = metres / (111320.0 * math.cos(math.radians(lat)))
    ring = [[round(lon + dlon * math.cos(2 * math.pi * k / n), 6), round(lat + dlat * math.sin(2 * math.pi * k / n), 6)]
            for k in range(n)]
    return [ring + [ring[0]]]


def hull(points, pad_m=25.0):
    """Convex hull of [lon, lat] points, pushed out by pad_m (an outline for drawing, not for membership)."""
    pts = sorted({(round(p[0], 6), round(p[1], 6)) for p in points})
    if not pts:
        return []
    if len(pts) < 3:
        return circle(pts[0][0], pts[0][1], max(pad_m * 2, 40.0), 16)

    def cross(o, a, b):
        return (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0])
    lower, upper = [], []
    for p in pts:
        while len(lower) >= 2 and cross(lower[-2], lower[-1], p) <= 0:
            lower.pop()
        lower.append(p)
    for p in reversed(pts):
        while len(upper) >= 2 and cross(upper[-2], upper[-1], p) <= 0:
            upper.pop()
        upper.append(p)
    h = lower[:-1] + upper[:-1]
    if len(h) < 3:                                          # all in a line (one street): a padded box
        (x0, y0), (x1, y1) = pts[0], pts[-1]
        py = max(pad_m, 20.0) / 111320.0
        px = py / math.cos(math.radians(y0))
        lo_x, hi_x, lo_y, hi_y = min(x0, x1) - px, max(x0, x1) + px, min(y0, y1) - py, max(y0, y1) + py
        box = [[round(lo_x, 6), round(lo_y, 6)], [round(hi_x, 6), round(lo_y, 6)], [round(hi_x, 6), round(hi_y, 6)],
               [round(lo_x, 6), round(hi_y, 6)]]
        return [box + [box[0]]]
    cx = sum(p[0] for p in h) / len(h)
    cy = sum(p[1] for p in h) / len(h)
    out = []
    for x, y in h:
        dx, dy = (x - cx) * math.cos(math.radians(cy)), y - cy
        d = math.hypot(dx, dy) or 1e-9
        grow = pad_m / 111320.0
        out.append([round(x + (dx / d) * grow / math.cos(math.radians(cy)), 6), round(y + (dy / d) * grow, 6)])
    return [out + [out[0]]]


def simplify(rings, tol):
    """Douglas-Peucker per ring (degrees). A closed ring is cut at its farthest point from the first, so the two
    halves have real chords; a ring keeps at least 4 points (the first again at the end)."""
    def rdp(pts):
        if len(pts) < 3:
            return pts
        a, b = pts[0], pts[-1]
        dmax, idx = 0.0, 0
        den = math.hypot(b[1] - a[1], b[0] - a[0])
        for i in range(1, len(pts) - 1):
            p = pts[i]
            if den < 1e-12:
                d = math.hypot(p[0] - a[0], p[1] - a[1])
            else:
                d = abs((b[1] - a[1]) * p[0] - (b[0] - a[0]) * p[1] + b[0] * a[1] - b[1] * a[0]) / den
            if d > dmax:
                dmax, idx = d, i
        if dmax > tol:
            return rdp(pts[:idx + 1])[:-1] + rdp(pts[idx:])
        return [a, b]
    out = []
    for r in rings:
        pts = [[round(p[0], 6), round(p[1], 6)] for p in r]
        if len(pts) > 1 and pts[0] == pts[-1]:
            pts = pts[:-1]
        if len(pts) < 3:
            continue
        far = max(range(len(pts)), key=lambda i: math.hypot(pts[i][0] - pts[0][0], pts[i][1] - pts[0][1]))
        half1 = rdp(pts[:far + 1])
        half2 = rdp(pts[far:] + [pts[0]])
        ring = half1[:-1] + half2
        if len(ring) < 4:                                   # too thin to keep its shape: keep it as it was
            ring = pts + [pts[0]]
        out.append(ring)
    return out


def bbox(rings):
    xs = [p[0] for r in rings for p in r]
    ys = [p[1] for r in rings for p in r]
    return (min(xs), min(ys), max(xs), max(ys)) if xs else None


# ---------------------------------------------------------------- the services
class Fetcher(Z.Fetcher):
    """zipfacts.Fetcher (polite: one request a second at most, busy servers waited for) plus POST, for a district
    polygon too long for a URL. Tests pass an opener that gets the URL with the form appended as a query string."""

    def __init__(self, mode="auto", version="", pause=PAUSE, opener=None, cfg=None, budget=BUDGET, say=None):
        super().__init__(mode=mode, version=version, pause=pause, opener=opener, cfg=cfg, budget=budget, say=say)
        self.ua = P.user_agent(UA.format(v=version or "?"), cfg)

    def query(self, layer_url, params):
        params = dict(params, f="json")
        url = layer_url + "/query"
        body = urllib.parse.urlencode(params)
        try:
            if self.opener is not None or len(url) + len(body) < 1800:
                out = self.json(url + "?" + body)
            else:
                out = self.json(url, data=body.encode(), content_type="application/x-www-form-urlencoded")
        except Z.FactsError as e:
            raise AreasError(str(e)) from None
        if not isinstance(out, dict):
            raise AreasError(f"{Z._host(url)} answered something that isn't a query reply")
        return out

    def layer(self, layer_url):
        """The layer's description (?f=json): its editing dates, record limit and fields."""
        try:
            out = self.json(layer_url + "?f=json")
        except Z.FactsError as e:
            raise AreasError(str(e)) from None
        return out if isinstance(out, dict) else {}


def _sql(v):
    return "'" + str(v).replace("'", "''") + "'"


def fetch_communities(f, s):
    lay = s["communities_layer"]
    got = f.query(lay.url, {"where": lay.with_filter("1=1"), "outFields": lay.out_fields(R.CANON["communities"]),
                            "returnGeometry": "true", "outSR": "4326", "orderByFields": lay.f("NAME"),
                            **({"cacheHint": "true"} if "arcgis.com" in lay.url else {})})
    out = []
    for ft in got.get("features") or []:
        a = lay.attrs(ft)
        g = ft.get("geometry") or {}
        if not a.get("NAME") or g.get("x") is None:
            continue
        year = a.get("YEAR")
        try:                                            # a year, a date, or a moment in milliseconds
            year = str(dt.datetime.fromtimestamp(year / 1000, dt.timezone.utc).year) \
                if isinstance(year, (int, float)) and year > 10000 else (str(year)[:4] if year else None)
        except (TypeError, ValueError, OverflowError):
            year = None
        out.append({"name": str(a["NAME"]).strip(), "town": a.get("TOWN"), "year": year, "size": a.get("SIZE"),
                    "point": [round(float(g["x"]), 6), round(float(g["y"]), 6)]})
    if not out:
        raise AreasError(f"the {community_label().lower()} layer listed none in {s['place']}")
    return out


def fetch_districts(f, s):
    lay = s["districts_layer"]
    got = f.query(lay.url, {"where": lay.with_filter("NAME IS NOT NULL"), "outFields": lay.out_fields(R.CANON["districts"]),
                            "returnGeometry": "true", "outSR": "4326", "geometryPrecision": "6",
                            "maxAllowableOffset": "0.00002"})
    by = {}
    for ft in got.get("features") or []:
        a = lay.attrs(ft)
        name = str(a.get("NAME") or "").strip()
        rings = (ft.get("geometry") or {}).get("rings") or []
        if not name or not rings:
            continue
        c = by.setdefault(name, {"name": name, "size": a.get("SIZE"), "website": a.get("WEBSITE") or None,
                                 "rings": []})
        c["rings"] += [[[float(p[0]), float(p[1])] for p in r] for r in rings if len(r) >= 4]
    if not by:
        raise AreasError(f"the {district_label().lower()} layer listed none")
    return sorted(by.values(), key=lambda c: c["name"])


def _addr_rows(got, lay):
    rows = []
    for ft in got.get("features") or []:
        a = lay.attrs(ft)
        g = ft.get("geometry") or {}
        num = a.get("NUM")
        rows.append({"oid": a.get("OBJECTID"), "num": int(num) if isinstance(num, (int, float)) else None,
                     "frac": a.get("FRAC") or "", "predir": a.get("PREDIR") or "", "name": a.get("NAME") or "",
                     "postdir": a.get("POSTDIR") or "", "suffix": a.get("SUFFIX") or "", "unit": a.get("UNIT") or "",
                     "zip": str(a.get("ZIP") or "")[:5], "parcel": a.get("PARCEL") or "",
                     "place": a.get("COMMUNITY") or "",
                     "lon": round(float(g["x"]), 6) if g.get("x") is not None else None,
                     "lat": round(float(g["y"]), 6) if g.get("y") is not None else None})
    return rows


def fetch_addresses(f, s, where="1=1", geometry=None, distance=None):
    """Every address point the query selects."""
    rows = []
    for page in fetch_address_pages(f, s, where, geometry, distance):
        rows += page
    return rows


def fetch_address_pages(f, s, where="1=1", geometry=None, distance=None, geometry_out=True, label="", say=None):
    """The address points the query selects, a batch (list) at a time.

    By ID: a server may send short pages in the middle of an offset-paged list, and a short page taken as the
    end would cut a territory short. So every matching OBJECTID is asked for first (returnIdsOnly is not cut to
    the page size), then those points by objectIds, PAGE at a time; IDs a reply leaves out are asked for again in
    smaller batches, and a reply that brings none of them stops the run (so a territory is complete or not
    saved)."""
    lay = s["addr"]
    sel = {"where": lay.with_filter(where)}
    if geometry is not None:
        gtype = "esriGeometryPoint" if "x" in geometry else "esriGeometryPolygon"
        sel.update(geometry=json.dumps(dict(geometry, spatialReference={"wkid": 4326}), separators=(",", ":")),
                   geometryType=gtype, inSR="4326", spatialRel="esriSpatialRelIntersects")
        if distance:
            sel.update(distance=str(distance), units="esriSRUnit_Meter")
    got = f.query(lay.url, dict(sel, returnIdsOnly="true"))
    ids = sorted({int(i) for i in (got.get("objectIds") or []) if isinstance(i, (int, float))})
    if len(ids) > MAX_PAGES * PAGE:
        raise AreasError(f"more address points than expected ({len(ids):,})")
    params = {"outFields": lay.out_fields(R.CANON["addresses"]), "returnGeometry": "true" if geometry_out else "false"}
    if geometry_out:
        params["outSR"] = "4326"
    pending, batch, done = ids, PAGE, 0
    missed, dropped = {}, 0
    allowed = max(5, len(ids) // 100)                      # points deleted while this run reads them
    told = time.monotonic()
    while pending:
        ask, pending = pending[:batch], pending[batch:]
        got = f.query(lay.url, dict(params, objectIds=",".join(map(str, ask))))
        want = set(ask)
        page = [r for r in _addr_rows(got, lay) if r["oid"] in want]
        have = {r["oid"] for r in page}
        missing = [i for i in ask if i not in have]
        capped = bool(got.get("exceededTransferLimit")) and bool(have)
        if capped:
            # the server's own reply size is smaller (it says so): follow it, and ask for the rest again
            batch = max(10, len(have))
            pending = missing + pending
        elif missing:
            # an ID missing from a reply that wasn't cut short is asked for once more, then let go (a point
            # deleted since the IDs were listed); too many let go fails the territory
            again = []
            for i in missing:
                missed[i] = missed.get(i, 0) + 1
                if missed[i] >= 2:
                    dropped += 1
                else:
                    again.append(i)
            if dropped > allowed:
                raise AreasError(f"the layer didn't send {dropped:,} of the {len(ids):,} address points asked "
                                    "for" + (f" ({label})" if label else ""))
            pending = again + pending
        else:
            batch = min(PAGE, batch * 2)                   # grow back after a full reply
        if page:
            done += len(page)
            yield page
        if say and label and time.monotonic() - told >= PROGRESS_EVERY:
            say(f"    {label}: {done:,} of {len(ids):,} address points so far …")
            told = time.monotonic()


def address_stats(f, s):
    """(count, highest OBJECTID, sum of house numbers) of the whole address layer: one request that changes when
    the layer is reloaded or edited (such layers often publish no edit date). None when the server can't say."""
    lay = s["addr"]
    stats = [{"statisticType": t, "onStatisticField": lay.f(fld), "outStatisticFieldName": n}
             for t, fld, n in (("count", "OBJECTID", "n"), ("max", "OBJECTID", "hi"), ("sum", "NUM", "s"))]
    try:
        got = f.query(lay.url, {"where": lay.with_filter("1=1"), "outStatistics": json.dumps(stats, separators=(",", ":"))})
        a = ((got.get("features") or [{}])[0] or {}).get("attributes") or {}
        out = [a.get("n"), a.get("hi"), a.get("s")]
        return out if all(isinstance(x, (int, float)) for x in out) else None
    except (AreasError, Z.FactsError, IndexError, AttributeError):
        return None


def streets_where(streets):
    """(ZIP='00011' AND ((NAME='OAK' AND SUFFIX='LN') OR …)) OR … per ZIP, in canonical field names (the layer
    puts its own names in: region.Layer.with_filter)."""
    by_zip = {}
    for st in streets or []:
        name = str(st.get("name") or "").strip().upper()
        if not name:
            continue
        sfx = str(st.get("suffix") or st.get("sfx") or "").strip().upper()
        c = f"NAME={_sql(name)} AND " + (f"SUFFIX={_sql(sfx)}" if sfx else "(SUFFIX IS NULL OR SUFFIX='')")
        lo, hi = st.get("from"), st.get("to")
        if lo is not None and hi is not None:
            c += f" AND NUM>={int(lo)} AND NUM<={int(hi)}"
        by_zip.setdefault(str(st.get("zip") or "").strip(), []).append("(" + c + ")")
    parts = []
    for z, cs in sorted(by_zip.items()):
        inner = " OR ".join(cs)
        parts.append(f"(ZIP={_sql(z)} AND ({inner}))" if z else f"({inner})")
    return " OR ".join(parts)


# ---------------------------------------------------------------- which homes belong to a community (the region pack's list)
def outlines_path(reg=None):
    """The region's list of community outlines (region.json files.community_outlines), or None."""
    reg = reg or R.current()
    p = reg.folder / str((reg.data.get("files") or {}).get("community_outlines") or "")
    return p if p.is_file() else None


def load_outlines(reg=None):
    """{community name: its entry} from the region's list of outlines."""
    p = outlines_path(reg)
    if p is None:
        return {}
    try:
        raw = json.loads(p.read_text(encoding="utf-8")) or []
    except (OSError, ValueError):
        return {}
    out = {}
    for r in raw:
        if isinstance(r, dict) and r.get("name"):
            out[str(r["name"]).strip().casefold()] = r
    return out


def _text(v):
    """A detail of a community as one text; a list's items stand beside each other."""
    return " ".join(str(x) for x in v) if isinstance(v, (list, tuple)) else "" if v is None else str(v)


def slug(name):
    return re.sub(r"[^a-z0-9]+", "-", str(name).casefold()).strip("-")


def _key(a):
    """One home: house number, street, unit and ZIP. Each unit counts (a large building at one house number
    is many homes, not one, or a rate per 1,000 homes there would be many times too high); a
    layer gives each unit its own point, and a duplicate point still counts once."""
    return (a.get("num"), street_key(point_line(a))[1], str(a.get("unit") or "").strip().casefold(), a.get("zip"))


def clockwise(ring):
    """The ring turning clockwise (an ArcGIS outer ring; a counter-clockwise ring is read as a hole)."""
    area = sum(ring[i][0] * ring[i + 1][1] - ring[i + 1][0] * ring[i][1] for i in range(len(ring) - 1))
    return list(reversed(ring)) if area > 0 else ring


# ---------------------------------------------------------------- the store
class Store:
    def __init__(self, cfg, pack_dir=None):
        self.cfg = cfg
        self.folder = folder_of(cfg)
        self.pack_dir = pack_dir or cfg.get("pack_dir")
        self._cache, self._mtime = None, None

    @property
    def path(self):
        return self.folder / "territories.json"

    def territories(self):
        try:
            m = self.path.stat().st_mtime
        except OSError:
            return {}
        if self._cache is None or m != self._mtime:
            try:
                self._cache = json.loads(self.path.read_text(encoding="utf-8"))
                self._mtime = m
            except (OSError, ValueError):
                return self._cache or {}
        return self._cache

    def stamp(self):
        try:
            return self.path.stat().st_mtime_ns          # two runs in one second still differ
        except OSError:
            return 0

    ADDR_COLS = ["num", "frac", "predir", "name", "suffix", "postdir", "unit", "zip", "parcel", "place", "lon", "lat",
                 "communities", "district"]
    EARLIER_COLS = {"pdir": "predir", "sfx": "suffix", "postd": "postdir", "apn": "parcel"}    # other names a file may have

    def open_addresses(self):
        """A writer for a new addresses file (kept as .tmp until commit())."""
        self.folder.mkdir(parents=True, exist_ok=True)
        for old in self.folder.glob("addresses.*.csv.gz.tmp"):          # a run that died part-way
            try:
                old.unlink()
            except OSError:
                pass
        tmp = self._tmp = self.folder / f"addresses.{os.getpid()}.{threading.get_ident()}.csv.gz.tmp"
        fh = gzip.open(tmp, "wt", encoding="utf-8", newline="")
        w = csv.writer(fh)
        w.writerow(self.ADDR_COLS)
        return fh, w

    def commit(self, terr):
        """Both files written in full first, then swapped in, so a full disk never leaves new addresses beside old
        territories."""
        t = self.path.with_suffix(".tmp")
        t.write_text(json.dumps(terr, indent=1, sort_keys=True), encoding="utf-8")
        self._tmp.replace(self.folder / "addresses.csv.gz")
        t.replace(self.path)
        self._cache, self._mtime = None, None

    def discard(self):
        tmp = getattr(self, "_tmp", None)
        if tmp is not None:
            try:
                tmp.unlink()
            except OSError:
                pass

    def lock(self):
        """One update at a time (the hub's own and `zorderz_hub areas update`): a file descriptor holding an
        exclusive lock, or None when another update holds it."""
        self.folder.mkdir(parents=True, exist_ok=True)
        fd = os.open(self.folder / "update.lock", os.O_RDWR | os.O_CREAT, 0o600)
        try:
            import fcntl
            fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except ImportError:
            pass
        except OSError:
            os.close(fd)
            return None
        return fd

    def addresses(self):
        return list(self.iter_addresses())

    def iter_addresses(self):
        p = self.folder / "addresses.csv.gz"
        if not p.exists():
            return
        with gzip.open(p, "rt", encoding="utf-8", newline="") as fh:
            for r in csv.DictReader(fh):
                yield {self.EARLIER_COLS.get(k, k): v for k, v in r.items()}

    def status(self):
        try:
            return json.loads((self.folder / "status.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return {}

    def write_status(self, st):
        self.folder.mkdir(parents=True, exist_ok=True)
        p = self.folder / "status.json"
        t = p.with_suffix(".tmp")
        t.write_text(json.dumps(st, indent=1, sort_keys=True), encoding="utf-8")
        t.replace(p)

    # what the hub's charts use
    def names(self, kind):
        t = self.territories() or {}
        return [x["name"] for x in t.get("communities" if kind == "community" else "districts") or []]

    def shapes(self, kind, names=None):
        """A GeoJSON FeatureCollection of the territories' outlines (property z = the territory's name)."""
        t = self.territories() or {}
        items = t.get("communities" if kind == "community" else "districts") or []
        feats = []
        for x in items:
            if names is not None and x["name"] not in names:
                continue
            rings = x.get("outline") or []
            if rings:
                feats.append({"type": "Feature", "properties": {"z": x["name"], "n": ""},
                              "geometry": {"type": "Polygon", "coordinates": rings}})
        return {"type": "FeatureCollection", "features": feats}

    def homes(self, kind):
        t = self.territories() or {}
        return {x["name"]: x.get("homes") for x in t.get("communities" if kind == "community" else "districts") or []}


class AddressIndex:
    """The territories' address points, for matching customers on this computer (the import uses it)."""

    def __init__(self, rows):
        self.exact, self.loose = {}, {}
        vals = {}                                    # one tuple per distinct value (many rows share few)
        for a in rows:
            try:
                num = int(a.get("num") or 0)
            except ValueError:
                continue
            if not num:
                continue
            _, st = street_key(point_line(dict(a, num=num)))
            if not st:
                continue
            communities = tuple(x for x in str(a.get("communities") or "").split("; ") if x)
            val = (communities, a.get("district") or "")
            val = vals.setdefault(val, val)
            z = str(a.get("zip") or "")[:5]
            self.exact[(num, st, z)] = val
            self.loose.setdefault((num, _undirected(st), z), set()).add(val)

    def __len__(self):
        return len(self.exact)

    def match(self, address_line, zip5=""):
        """([community names], district name) for a customer's street address and ZIP, or ([], "").

        A ZIP is required. Within the ZIP, the street as written; then without a direction ("500 Broadway" for
        "500 N BROADWAY") when only one place fits; then without up to three trailing words ("500 N Broadway
        Midvale", "Example Hills Rd")."""
        num, st = street_key(address_line)
        z = str(zip5 or "")[:5]
        if num is None or not st or len(z) != 5:
            return [], ""
        words = st.split()
        for cut in range(0, min(3, len(words) - 1) + 1):
            k = " ".join(words[:len(words) - cut])
            got = self.exact.get((num, k, z))
            if got is None:
                vs = self.loose.get((num, _undirected(k), z))
                got = next(iter(vs)) if vs and len(vs) == 1 else None
            if got is not None:
                return list(got[0]), got[1]
        return [], ""


def _undirected(st):
    return " ".join(w for w in st.split() if w not in ("n", "s", "e", "w")) or st


def load_index(cfg):
    """The address index for the import (None when there are no territories yet). Read row by row: the file
    holds half a million points."""
    try:
        idx = AddressIndex(Store(cfg).iter_addresses())
    except (OSError, EOFError, ValueError, csv.Error):
        return None
    return idx if len(idx) else None


# ---------------------------------------------------------------- one run
class Updater:
    def __init__(self, cfg, store=None, fetcher=None, clock=None, version=""):
        self.cfg = cfg
        self.set = settings(cfg)
        self.store = store or Store(cfg)
        self.fetcher = fetcher or Fetcher(self.set["fetch"], version=version, cfg=cfg)
        self.clock = clock or dt.datetime.now
        self._stop = threading.Event()
        self._thread = None
        self.running = False

    def due(self, now=None):
        now = now or self.clock()
        t = self.store.territories() or {}
        st = self.store.status()
        if not (t.get("communities") or t.get("districts")):
            if st.get("error"):
                try:
                    if (now - dt.datetime.fromisoformat(str(st.get("finished")))).total_seconds() < RETRY_HOURS * 3600:
                        return False
                except ValueError:
                    pass
            return True
        if st.get("error"):
            try:
                if (now - dt.datetime.fromisoformat(str(st.get("finished")))).total_seconds() < RETRY_HOURS * 3600:
                    return False
            except ValueError:
                return True
            return True
        if (t.get("fingerprint") or {}).get("method") != METHOD:
            return True                # built the old way: rebuild at the next quiet hour
        fresh = [t.get("built"), st.get("checked")]
        try:
            last = max(dt.datetime.fromisoformat(str(x)) for x in fresh if x)
        except ValueError:
            return True
        return (now - last).days >= self.set["every_days"]

    def run_once(self, say=None, force=False, only_if_due=False):
        """Read the communities and districts layers, build every territory, and write them. A run that fails part-way keeps
        the territories on file (nothing is written). When nothing the territories are built from has changed (the
        communities, the districts, the address points, the region's list of outlines), nothing is rebuilt (three small requests),
        unless `force` or the last build is 90 days old."""
        say = say or (lambda *_: None)
        with P.slot(self.cfg, "named areas", say=say):              # never beside the weather or ZIP facts
            if only_if_due and not self.due():                     # done by hand while this waited
                return {"skipped": "not due any more"}
            fd = self.store.lock()
            if fd is None:                                         # two runs must not write one temp file
                say("Named areas: another update is running; this one wasn't started.")
                return {"skipped": "another update is running"}
            try:
                return self._run_locked(say, force, background=only_if_due)
            finally:
                os.close(fd)

    def _run_locked(self, say, force=False, background=False):
        self.running = True
        now = self.clock()
        f = self.fetcher
        f.requests = f.bytes = 0                                   # the budget is per run
        f.deadline = P.run_deadline(self.cfg, now, MAX_RUN_HOURS, background)   # not past the window
        before = self.store.status()
        st = {"started": now.isoformat(timespec="seconds")}
        if before.get("checked"):
            st["checked"] = before["checked"]                      # kept while this run goes on
        live = {"last": 0.0}

        def tell(text, every=PROGRESS_EVERY):                      # `areas status` shows it live
            if time.monotonic() - live["last"] >= every:
                live["last"] = time.monotonic()
                try:
                    self.store.write_status(dict(st, running=True, now=text.strip()[:160],
                                                 at=dt.datetime.now().isoformat(timespec="seconds"),
                                                 requests=f.requests))
                except OSError:
                    pass
            say(text)
        f.say = say
        tell("Starting …", every=0)
        try:
            got = self._build(tell, force)
            if got is None:                                        # nothing changed: nothing written
                st.update(error="", unchanged=True, checked=now.isoformat(timespec="seconds"))
                say("Nothing has changed in the communities, districts or address points since the last build "
                    f"({(self.store.territories() or {}).get('built')}); nothing was downloaded again.")
            else:
                terr, n_addr, notes = got
                terr["built"] = now.isoformat(timespec="seconds")
                self.store.commit(terr)
                st.update(error="", communities=len(terr["communities"]), districts=len(terr["districts"]),
                          addresses=n_addr, notes=notes[:20], checked=terr["built"])
        except Exception as e:                                     # noqa: BLE001 — never the hub
            self.store.discard()
            st["error"] = (str(e) if isinstance(e, (AreasError, Z.FactsError)) else
                           P.unexpected(e, "areas"))[:300]
            say(f"Named areas: {st['error']}")
        finally:
            f.deadline = None
        st.update(finished=self.clock().isoformat(timespec="seconds"), requests=f.requests, bytes=f.bytes)
        self.store.write_status(st)
        self.running = False
        return st

    def fingerprint(self, communities, districts):
        """What the territories are built from, so an unchanged source isn't downloaded again. Such layers often
        publish no edit date, so: the communities and the districts as read (one request
        each, needed anyway), the address points' count, highest ID and sum of house numbers (one request), the
        region's list of outlines, and how points are read (METHOD)."""
        def h(x):
            return hashlib.sha1(json.dumps(x, sort_keys=True, default=str).encode()).hexdigest()[:16]
        try:
            op = outlines_path(self.set["region"])
            outlines = op.read_bytes() if op is not None else b""
        except (OSError, TypeError):
            outlines = b""
        return {"method": METHOD, "communities": h(communities),
                "districts": h([(c["name"], c.get("size"), c["rings"]) for c in districts]),
                "addresses": address_stats(self.fetcher, self.set), "outlines": hashlib.sha1(outlines).hexdigest()[:16]}

    def _build(self, say, force=False):
        f, s = self.fetcher, self.set
        notes = []
        communities = fetch_communities(f, s) if s["communities_layer"] is not None else []
        say(f"{community_label()}: {len(communities)} in {s['place']}")
        districts = fetch_districts(f, s) if s["districts"] == "on" else []
        say(f"{district_label()}: {len(districts)}")
        fp = self.fingerprint(communities, districts)
        old = self.store.territories() or {}
        try:
            age = (self.clock() - dt.datetime.fromisoformat(str(old.get("built")))).days
        except ValueError:
            age = None
        if not force and (old.get("communities") or old.get("districts")) and fp["addresses"] and old.get("fingerprint") == fp and \
                age is not None and age < REBUILD_DAYS:
            return None
        district_by = {c["name"]: c for c in districts}
        outlines = load_outlines(self.set["region"])
        used = set()
        inside_rows = {}                                           # oid -> address row (communities' points only)
        communities_of = {}                                        # oid -> [community names]

        out_communities = []
        for community in communities:
            b = outlines.get(community["name"].casefold()) or {}
            if b:
                used.add(community["name"].casefold())
            rings, rows = [], []
            if b.get("streets"):
                drawn = "streets"
                rows = fetch_addresses(f, s, where=streets_where(b["streets"]))
                rings = hull([[a["lon"], a["lat"]] for a in rows if a.get("lon") is not None])
            elif b.get("polygon"):
                drawn = "outline"
                ring = [[float(p[0]), float(p[1])] for p in b["polygon"]]
                if ring[0] != ring[-1]:
                    ring.append(ring[0])
                rings = [clockwise(ring)]                          # an anticlockwise ring is a hole
                rows = fetch_addresses(f, s, geometry={"rings": rings})
            elif b.get("district") in district_by:
                drawn = "district"
                rings = district_by[b["district"]]["rings"]
                rows = fetch_addresses(f, s, geometry={"rings": rings})
            else:
                if b.get("district"):
                    notes.append(f"{community['name']}: district {b['district']!r} isn't in the districts layer; drawn as a circle")
                radius = int(b.get("radius_m") or DEFAULT_RADIUS)
                drawn = "circle"
                rings = circle(community["point"][0], community["point"][1], radius)
                rows = fetch_addresses(f, s, geometry={"x": community["point"][0], "y": community["point"][1]}, distance=radius)
            for a in rows:
                inside_rows.setdefault(a["oid"], a)
                names = communities_of.setdefault(a["oid"], [])
                if community["name"] not in names:
                    names.append(community["name"])
            homes = len({_key(a) for a in rows if a.get("num")})
            district = next((c["name"] for c in districts if in_rings(community["point"][0], community["point"][1], c["rings"])), None)
            about = b.get("about") if isinstance(b.get("about"), dict) else {}
            out_communities.append({
                "id": slug(community["name"]), "name": community["name"], "town": community.get("town"),
                "year": community.get("year"), "size": community.get("size"), "point": community["point"],
                "drawn": drawn, "listed": bool(b), "about": {str(k): _text(v) for k, v in about.items()},
                "district": district, "addresses": len(rows), "homes": homes,
                "zips": sorted({a["zip"] for a in rows if a.get("zip")}),
                "outline": simplify(rings, 0.00008)})
            say(f"  {community['name']}: {homes} homes ({drawn})")
        for name, b in outlines.items():
            if name not in used:
                notes.append(f"{b['name']}: in the list of outlines and not in the communities layer; left out")

        # the districts' address points go straight to the file, page by page: there can be very many
        fh, w = self.store.open_addresses()
        written, n = set(), 0

        def put(a, district):
            nonlocal n
            if a["oid"] in written:
                return
            written.add(a["oid"])
            n += 1
            w.writerow([a.get("num"), a.get("frac"), a.get("predir"), a.get("name"), a.get("suffix"), a.get("postdir"),
                        a.get("unit"), a.get("zip"), a.get("parcel"), a.get("place"), a.get("lon"), a.get("lat"),
                        "; ".join(communities_of.get(a["oid"], [])), district])
        out_districts = []
        try:
            for c in districts:
                homes = set()
                count = 0
                if self._stop.is_set():
                    raise AreasError("stopped: the hub is shutting down")
                for page in fetch_address_pages(f, s, geometry={"rings": c["rings"]}, geometry_out=False,
                                                label=c["name"], say=say):
                    for a in page:
                        a = inside_rows.get(a["oid"], a)            # a community's point keeps its coordinates
                        put(a, c["name"])
                        count += 1
                        if a.get("num"):
                            homes.add(_key(a))
                out_districts.append({
                    "id": slug(c["name"]), "name": c["name"], "size": c.get("size"), "website": c.get("website"),
                    "addresses": count, "homes": len(homes),
                    "communities": [x["name"] for x in out_communities if x["district"] == c["name"]],
                    "outline": simplify(c["rings"], 0.0003)})
                say(f"  {c['name']}: {len(homes)} homes")
            for a in inside_rows.values():                         # communities' points outside every district
                put(a, "")
        finally:
            fh.close()
        terr = {"version": 2, "region": s["place"], "communities": out_communities, "districts": out_districts,
                "fingerprint": fp, "sources": [lay.source for lay in (s["communities_layer"], s["districts_layer"], s["addr"])
                                               if lay is not None and lay.source]}
        return terr, n, notes

    def next_run(self, now=None):
        now = now or self.clock()
        t = now.replace(hour=self.set["at"][0], minute=self.set["at"][1], second=0, microsecond=0)
        return t if t > now else t + dt.timedelta(days=1)

    def start(self, first_delay=FIRST_DELAY):
        if self.set["mode"] != "on":
            return

        def loop():
            if self._stop.wait(first_delay):
                return
            while not self._stop.is_set():
                try:
                    if self.due():
                        # a background run waits for the off-peak hours (polite.py)
                        if not P.wait_off_peak(self.cfg, self._stop, self.clock, offset_min=40):
                            return
                        self.run_once(only_if_due=True)
                except Exception as e:                            # noqa: BLE001
                    _log.warning("areas run failed: %s", type(e).__name__)
                    self.running = False
                if self._stop.wait(max(60, (self.next_run() - self.clock()).total_seconds())):
                    return
        self._thread = threading.Thread(target=loop, name="hub-areas", daemon=True)
        self._thread.start()

    def stop(self):
        self._stop.set()


def summary(store):
    t = store.territories() or {}
    st = store.status()
    return {"communities": len(t.get("communities") or []), "districts": len(t.get("districts") or []),
            "listed": sum(1 for x in t.get("communities") or [] if x.get("listed")),
            "built": t.get("built"), "last_try": st.get("finished"), "error": st.get("error") or ""}


# ---------------------------------------------------------------- the CSVs (sales; public data + our own totals)
EXPORT_COLUMNS = ["kind", "name", "town", "district", "year", "size", "website", "drawn", "address_points", "homes", "zips",
                  "our_customers", "our_jobs", "our_revenue", "our_last_job", "customers_per_1000_homes"]


def export_rows(store, totals=None):
    """One row per community and per district, and the columns: the fixed ones, then what the region's own list says "about"
    a community. totals: {(kind, name): {customers, jobs, revenue, last_job}} from the store (aggregates only)."""
    t = store.territories() or {}
    totals = totals or {}
    rows, more = [], []
    for kind, label, items in (("community", community_label(), t.get("communities")),
                               ("district", district_label(), t.get("districts"))):
        for x in items or []:
            about = {k: v for k, v in (x.get("about") or {}).items() if k not in EXPORT_COLUMNS}
            more += [k for k in about if k not in more]
            rows.append({"kind": label, "name": x["name"], "town": x.get("town"),
                         "district": x.get("district") if kind == "community" else x["name"], "year": x.get("year"),
                         "size": x.get("size"), "website": x.get("website"),
                         "drawn": x.get("drawn") or "published outline", "address_points": x.get("addresses"),
                         "homes": x.get("homes"), "zips": " ".join(x.get("zips") or []), **about,
                         **_ours(totals.get((kind, x["name"])) or {}, x.get("homes"))})
    return rows, EXPORT_COLUMNS + more


def _ours(g, homes):
    cust = g.get("customers")
    return {"our_customers": cust, "our_jobs": g.get("jobs"),
            "our_revenue": round(g["revenue"], 2) if g.get("revenue") is not None else None,
            "our_last_job": g.get("last_job"),
            "customers_per_1000_homes": round(cust * 1000.0 / homes, 1) if cust is not None and homes else None}


def write_csv(path, rows, columns):
    """Rows (any iterable, read once) to a CSV; returns how many were written."""
    n = 0
    with open(path, "w", newline="", encoding="utf-8") as fh:
        w = csv.DictWriter(fh, fieldnames=columns, extrasaction="ignore")
        w.writeheader()
        for r in rows:
            w.writerow(r)
            n += 1
    return n


def territory_totals(data, pack):
    """{(kind, name): {customers, jobs, revenue, last_job}} from the store: aggregates only."""
    from . import compute
    lines = compute.select(data, pack, compute.base_spec(pack))
    out = {}
    for kind in SPLITS:
        tmap = compute.territory_of_customer(data, kind)
        if not tmap:
            continue
        keys = lines["customer_key"].astype(str)
        for name in sorted({n for v in tmap.values() for n in v}):
            sel = lines[keys.map(lambda k: name in (tmap.get(k) or ()))]
            if sel.empty:
                out[(kind, name)] = {"customers": 0, "jobs": 0, "revenue": 0.0, "last_job": None}
                continue
            out[(kind, name)] = {"customers": int(sel["customer_key"].nunique()),
                                 "jobs": int(sel["invoice_no"].nunique()),
                                 "revenue": round(float(sel["cents"].sum()) / 100.0, 2),
                                 "last_job": str(sel["issued"].max().date())}
    return out
