"""The region pack: where the business works, as data.

Charts can place customers on a street map and describe each ZIP (its sales tax area, how far the coast is,
the zones, communities, and districts in it). Every one of those facts comes from public
layers that differ from one region to the next, so none of them is in the code: a REGION PACK names
them. What a region's layers mean is the region's to say too: what its zones are called, what its dated
outlines show, what is counted there by place and time, its seasons. The hub reads one region pack, from
the folder `region_dir` in the hub's configuration (default: hub/regions/example, a small fictional
region for trying the hub).

A region pack is a folder with `region.json`:

    {
      "id": "example", "name": "Example region", "state": "XX", "timezone": "America/Chicago",
      "box": [lat0, lat1, lon0, lon1],        the region with a margin; grids and downloads stay inside it
      "cell": 0.001,                           grid cell size in degrees
      "census": {"zips": ["00011", ...]},      the ZIPs whose census facts are read (optional)
      "labels": {"community": "...", ...},     what the region's layers are called on the screen (each optional; without
                                               one the hub says a neutral word):
                                                 community, district         one of the listed communities / districts
                                                 hazard_top, hazard_second, hazard   the zone layer's first group of classes,
                                                                            its second, either ("In a quiet zone")
                                                 event, events              what one dated outline is, and several of them
                                                                            ("road closure", "road closures")
                                                 sightings, sighting_area   what is counted; the place it is counted in
      "words": {"community": [...], ...},      what people here call things, read in questions: community, district,
                                               hazard, hazard_top, past_event, coast, sightings, and a prospecting
                                               ingredient by its own name (each optional; community and district have no
                                               words without this)
      "seasons": {"fair season": [9, 10]},     seasons people name: the first and the last month (optional)
      "weather": {"hot_day": 90, "bands": {"tmax": [20, 30, ...], "tavg": [...], "tmin": [...]}},
                                               how hot a hot day is and where the day-by-day bands lie, in F (optional;
                                               90, and a band every ten degrees)
      "coast_bands": [1, 5, 10, 25],           where the bands of miles from the coast end (optional; these)
      "coast_side_miles": 2,                   within how many miles of the coast is "coastal", and the rest "inland"
                                               (optional; without it there is no such split)
      "coast_names": ["inland ridge"],         the region's place names that hold the word coast, coastal or inland
                                               and are no side of the coastline (optional; the identity pack's towns
                                               and regions are known by themselves)
      "layers": {
        "addresses":  {"kind": "arcgis" | "file", "url" | "path": ..., "fields": {canonical: the layer's own name}},
        "points":     the address points the canvassing app asks about, kept in the layer's own words
        "parcels", "tax", "coast", "zip_areas", "known_places",
        "hazard", "past_events", "recent_events", "sightings", "communities", "districts"    (below)
        "roads", "land_use", "schools", "worship", "shopping", "sidewalks", "elevation"      the streets (below)
      }
    }

A layer that is not listed is simply not there: its splits, filters, facts and ingredients are not
offered, and nothing is guessed. Two kinds of layer:

    arcgis  a public ArcGIS feature layer, read politely (polite.py) and only within the region's box;
    file    a file in the region folder (GeoJSON, or ArcGIS JSON), answered here by a small query engine
            with the same replies, so every reader in the hub works the same on either kind.

Each layer maps the hub's canonical field names (below) onto the layer's own, so a public layer
is used as it is published; one the layer does not have is mapped to "" and not asked for. `where` is a condition of the layer's own that always holds (in its own field
names). The Census coastline needs no mapping and is named by its kind ("census_coastline"). A region
with no coast layer has no distance-to-the-coast facts or splits.

What a region watches and lists (each optional):

    "hazard": {"fields": {"CLASS": ...}, "classes": {"top": [...], "second": [...]}, "label": "..."}
        zones with a class: noise near an airport, high water, a heritage area. The class values the region names are read,
        in two groups at most; a layer whose classes are not named is not.
    "past_events": {"fields": {"YEAR": ..., "START": ...}}
        outlines with a year: what happened where (a street closed for works, a storm, high water). NAME and SIZE are asked
        for too; a layer without them says so ("NAME": "", "SIZE": "").
    "recent_events": {"fields": {"START": ..., "ID": ...}, "where": "..."}
        a second source of the same, for the years the first does not have yet. START, its date, is needed; NAME and SIZE
        as above.
    "sightings": {"kind": "arcgis" | "file" | "json", "fields": {...}, ...}
        something counted by place and time (rare birds, reports of potholes): what each ZIP had in the last eight quarters. A feature is a
        point or an outline, and its fields are DATE (the day), KIND, COUNT (none = 1; 0 = looked for and not found) and
        AREA (the name of the place). Where a feature holds a whole history instead, SERIES names it: one number for each
        quarter from `since` ([year, quarter]) on, as a list or as {kind: list}.
          kinds    the ones that count (none = every kind)
          items    where the list of features stands in the answer of a "json" address ("features"); this and every field
                   may be a path into the answer ("details.place")
          only     {field: value}: keep the features that say so
          prefer   {field: text}: where two outlines overlap, the features that hold this text win
          outline  "encoded": each text in a feature's geometry is one ring, as an encoded polyline; "encoded:line": only the
                   texts under a key of that name
    "communities": {"fields": {"NAME": ..., "TOWN": ...}}
        named places, each a point: villages, estates, neighborhood associations. YEAR and SIZE as above.
        `files.community_outlines` says which homes belong to each (areas.py); without it, those within 300 m of the point.
    "districts": {"fields": {"NAME": ..., "WEBSITE": ...}}
        areas with a name: park districts, water districts, wards. SIZE as above.

The streets (gates.py: customers on private streets and gate codes; walkfacts.py: what a street is like to walk):

    "roads": {"kind": ..., "url" | "path": ...,
              "fields":  {"CLASS": ..., "SEGMENT": ..., and, where the layer has them, "FROM_LEVEL", "LEFT_JURIS",
                          "RIGHT_JURIS", "TO_LEVEL"},
              "classes": {"private": [...],       the class values of a private road (none = no private streets)
                          "walkable": [...],      the ones a person might walk (none = every road of the layer)
                          "residential": [...]},  the ones with homes, for a hub without the address points yet
              "ground_level": 1}                  what FROM_LEVEL and TO_LEVEL say of a road on the ground
        road centrelines. SEGMENT is a positive whole number, the same id the `points` layer's SEGMENT and the
        canvassing app's own road layer carry.
    "land_use": {"fields": {"CLASS": ...}, "classes": {"school_high": [...], "school_middle": [...],
                 "school_elementary": [...], "school_other": [...], "worship": [...], "shopping": [...]}}
        parcels by what stands on them; and, for a region that publishes them apart, "schools" (with the school
        classes, or none: every feature is a school of no stated level), "worship" and "shopping" (every feature).
    "sidewalks": {"fields": {"STATUS": ...}, "active": [...],       the statuses of a sidewalk that is there (none = all)
                  "complete_for": "all" | {"jurisdictions": [...], "classes": [...]}}
        lines along the streets. `complete_for` says where the record is complete: only there does "no line" mean
        "no sidewalk"; anywhere else a street without one is simply not known.
    "elevation": {"kind": "usgs_3dep"}            the United States' national elevation service, or
                 {"kind": "arcgis_image", "url": ".../ImageServer"}, or {"kind": "file", "path": "elevation.json"}
        optional: "low", "high" (metres: anything outside is not an answer), "check_points" [[lon, lat], ...] (public
        ground it always answers for), "steepest_street" (a share, 0.30: steeper is a bridge or a wall, not a street).
"""
import json
import math
import re
import threading
import urllib.parse
from pathlib import Path

from . import names

# The hub's canonical fields, per layer, by letter. A region's layer maps each to its own field name.
CANON = {
    "addresses": ("OBJECTID", "COMMUNITY", "FRAC", "NAME", "NUM", "PARCEL", "POSTDIR", "PREDIR", "SUFFIX", "UNIT", "ZIP"),
    "points": ("OBJECTID", "COMMUNITY", "FRAC", "JURIS", "KIND", "NAME", "NUM", "PARCEL", "POSTDIR", "PREDIR", "SEGMENT",
               "SUFFIX", "UNIT", "ZIP"),
    "parcels": ("OBJECTID", "ACRES", "CLASS", "JURIS", "PARCEL"),
    "past_events": ("OBJECTID", "NAME", "SIZE", "START", "YEAR"),
    "recent_events": ("ID", "NAME", "SIZE", "START"),
    "tax": ("OBJECTID", "AS_OF", "CITY_RATE", "CODE", "COUNTY_RATE", "JURIS", "NAME", "RATE", "START", "STATE_RATE"),
    "sightings": ("OBJECTID", "AREA", "COUNT", "DATE", "KIND", "SERIES"),
    "hazard": ("OBJECTID", "CLASS"),
    "communities": ("OBJECTID", "NAME", "SIZE", "TOWN", "YEAR"),
    "districts": ("OBJECTID", "NAME", "SIZE", "WEBSITE"),
    "roads": ("OBJECTID", "CLASS", "FROM_LEVEL", "LEFT_JURIS", "RIGHT_JURIS", "SEGMENT", "TO_LEVEL"),
    "land_use": ("OBJECTID", "CLASS"),
    "schools": ("OBJECTID", "CLASS"),
    "worship": ("OBJECTID", "CLASS"),
    "shopping": ("OBJECTID", "CLASS"),
    "sidewalks": ("OBJECTID", "STATUS"),
}

# Every layer the hub reads.
LAYERS = frozenset(CANON) | {"coast", "zip_areas", "known_places", "elevation"}

# What a layer's things are called when the region pack has no label for them.
DEFAULT_LABELS = {
    "community": "Community",
    "district": "District",
    "event": "event",
    "events": "events",
    "tax_area": "Sales tax area",
    "coast_band": "Distance to the coast",
    "coast": "Coastal or inland",
    "region": "Region",
    "sightings": "Sightings",
    "sighting_area": "Sightings",
}

COAST_BANDS = (1.0, 5.0, 10.0, 25.0)            # miles from the coast: where one band ends and the next begins


class RegionError(Exception):
    pass


def _list(v):
    return v if isinstance(v, (list, tuple)) else []


def _above_zero(v):
    """A number above zero, or None."""
    try:
        v = float(v)
    except (TypeError, ValueError):
        return None
    return v if 0 < v < 1e6 else None


class Layer:
    """One layer of a region: where it is read from and how its fields map onto the hub's."""

    def __init__(self, region, name, spec):
        self.region, self.name = region, name
        self.spec = dict(spec or {})
        self.kind = str(self.spec.get("kind") or "arcgis").lower()
        self.fields = {str(k).upper(): "" if v is None else str(v) for k, v in (self.spec.get("fields") or {}).items()}
        self.where = str(self.spec.get("where") or "")
        self.label = str(self.spec.get("label") or "")
        self.source = str(self.spec.get("source") or "")

    # -------------------------------------------------- where it is
    @property
    def url(self):
        """The layer's address: an https URL, or a file: URL into the region folder."""
        if self.kind == "file":
            p = self.region.folder / str(self.spec.get("path") or "")
            return "file:" + urllib.parse.quote(str(p))
        return str(self.spec.get("url") or "").rstrip("/")

    def path(self):
        return self.region.folder / str(self.spec.get("path") or "") if self.kind == "file" else None

    # -------------------------------------------------- field names
    def f(self, canon):
        """The layer's own name for a canonical field."""
        c = str(canon).upper()
        return self.fields.get(c, c)

    def lacks(self, canon):
        """The region says this layer has no such field ("SIZE": ""): it is not asked for."""
        return self.fields.get(str(canon).upper()) == ""

    def out_fields(self, canons=None):
        cs = canons or CANON.get(self.name, ())
        return ",".join(self.f(c) for c in cs if not self.lacks(c))

    def sql(self, text):
        """A where clause written with canonical field names, in the layer's own names."""
        out = str(text)
        for c in sorted((k for k, v in self.fields.items() if v), key=len, reverse=True):
            out = re.sub(r"\b%s\b" % re.escape(c), self.fields[c], out)
        return out

    def attrs(self, feature):
        """A feature's attributes under the hub's canonical names (others kept as they are)."""
        a = dict((feature or {}).get("attributes") or (feature or {}).get("properties") or {})
        back = {v.casefold(): k for k, v in self.fields.items() if v}
        out = {}
        for k, v in a.items():
            out[back.get(str(k).casefold(), str(k).upper() if str(k).upper() in CANON.get(self.name, ()) else k)] = v
        return out

    def with_filter(self, where):
        """A where clause and the layer's own standing filter (the region's part of a wider layer, say)."""
        w = self.sql(where) if where else "1=1"
        return f"({self.where}) AND ({w})" if self.where else w


class Region:
    def __init__(self, folder, data):
        self.folder = Path(folder)
        self.data = dict(data or {})
        self.id = str(self.data.get("id") or self.folder.name)
        self.name = str(self.data.get("name") or "")
        self.state = str(self.data.get("state") or "")
        self.timezone = str(self.data.get("timezone") or "UTC")
        b = self.data.get("box") or [0.0, 0.0, 0.0, 0.0]
        self.box = tuple(float(x) for x in b[:4])
        self.cell = float(self.data.get("cell") or 0.001)
        lat = (self.box[0] + self.box[1]) / 2.0
        self.cos_lat = math.cos(math.radians(lat))
        self.labels = dict(DEFAULT_LABELS, **(self.data.get("labels") or {}))
        self.layers = {k: Layer(self, k, v) for k, v in (self.data.get("layers") or {}).items() if isinstance(v, dict)}
        self.census = dict(self.data.get("census") or {})
        self.coast_side_miles = _above_zero(self.data.get("coast_side_miles"))
        self.coast_bands = sorted({x for x in map(_above_zero, _list(self.data.get("coast_bands"))) if x}) or list(COAST_BANDS)
        self.coast_names = [str(x) for x in self.data.get("coast_names") or [] if str(x).strip()]

    @property
    def configured(self):
        return bool(self.name) and self.box[1] > self.box[0] and self.box[3] > self.box[2]

    def has(self, layer):
        return layer in self.layers

    def layer(self, name):
        return self.layers.get(name)

    def url(self, name):
        lay = self.layers.get(name)
        return lay.url if lay else ""

    def label(self, key):
        return self.labels.get(key, key)

    def file(self, name):
        """A data file of the region folder (known_places.json, zip_areas.json …), or None."""
        lay = self.layers.get(name)
        if lay and lay.kind == "file" and lay.path() and lay.path().exists():
            return lay.path()
        p = self.folder / str(self.data.get("files", {}).get(name) or "")
        return p if p.is_file() else None

    def problems(self):
        """What the hub can't use of region.json, one line each for a person to read."""
        unknown = sorted(set(self.layers) - LAYERS)
        return [f"region.json: the hub knows no layer named {', '.join(unknown)}; not read"] if unknown else []

    def inside(self, lat, lon):
        return self.box[0] <= lat <= self.box[1] and self.box[2] <= lon <= self.box[3]


EMPTY = Region(Path("."), {})
_cache = {}
_current = {"region": EMPTY}
_lock = threading.Lock()


def load_folder(folder):
    folder = Path(folder)
    with _lock:
        key = str(folder.resolve()) if folder.exists() else str(folder)
        if key in _cache:
            return _cache[key]
        f = folder / "region.json"
        if not f.is_file():
            reg = Region(folder, {})
        else:
            try:
                reg = Region(folder, json.loads(f.read_text(encoding="utf-8")))
            except (OSError, ValueError) as e:
                raise RegionError(f"the region pack at {folder} could not be read: {e}") from None
        _cache[key] = reg
        return reg


def load(cfg=None):
    """The configured region (and it becomes the current one)."""
    folder = (cfg or {}).get("region_dir") or str(names.REGION_DIR)
    reg = load_folder(folder)
    _current["region"] = reg
    return reg


def current():
    return _current["region"]


def set_current(reg):
    _current["region"] = reg or EMPTY
    return _current["region"]


def box():
    return current().box


def cos_lat():
    return current().cos_lat


def clear_cache():
    with _lock:
        _cache.clear()


# ---------------------------------------------------------------- local layers
# A file layer answers the queries the hub's readers send to an ArcGIS layer: a where clause made of
# comparisons joined by AND, returnIdsOnly, objectIds, returnCountOnly, outStatistics, an envelope, a
# polygon or a point and distance, paging by resultOffset / resultRecordCount.

_COND = re.compile(r"""^\s*(?P<f>[A-Za-z_][A-Za-z0-9_]*)\s*(?:(?P<op>>=|<=|<>|!=|=|>|<)\s*(?P<v>'(?:[^']|'')*'|-?\d+(?:\.\d+)?)
                       |\s+(?P<in>NOT\s+IN|IN)\s*\((?P<list>[^)]*)\)
                       |\s+IS\s+(?P<isnot>NOT\s+)?NULL
                       |\s+LIKE\s+(?P<like>'(?:[^']|'')*'))\s*$""", re.I | re.X)


def _lit(text):
    text = text.strip()
    if text.startswith("'"):
        return text[1:-1].replace("''", "'")
    try:
        return float(text) if "." in text else int(text)
    except ValueError:
        return text


def _split_top(where, word):
    """Split on a top-level AND / OR (outside quotes and parentheses)."""
    sep = f" {word} "
    parts, depth, cur, i, q = [], 0, "", 0, False
    s = where
    while i < len(s):
        ch = s[i]
        if ch == "'":
            q = not q
        if not q:
            if ch == "(":
                depth += 1
            elif ch == ")":
                depth -= 1
            elif depth == 0 and s[i:i + len(sep)].upper() == sep:
                parts.append(cur)
                cur, i = "", i + len(sep)
                continue
        cur += ch
        i += 1
    parts.append(cur)
    return [p.strip() for p in parts if p.strip()]


def _split_and(where):
    return _split_top(where, "AND")


def _strip_parens(p):
    p = p.strip()
    while p.startswith("(") and p.endswith(")"):
        depth, ok = 0, True
        for i, ch in enumerate(p):
            depth += ch == "("
            depth -= ch == ")"
            if depth == 0 and i < len(p) - 1:
                ok = False
                break
        if not ok:
            break
        p = p[1:-1].strip()
    return p


def _match_where(where, attrs):
    w = (where or "").strip()
    if not w or w == "1=1":
        return True
    up = {str(k).upper(): v for k, v in attrs.items()}
    ors = _split_top(_strip_parens(w), "OR")
    if len(ors) > 1:
        return any(_match_where(o, attrs) for o in ors)
    for part in _split_and(_strip_parens(w)):
        part = _strip_parens(part)
        if part == "1=1":
            continue
        if " AND " in part.upper() or " OR " in part.upper():
            if not _match_where(part, attrs):
                return False
            continue
        m = _COND.match(part)
        if not m:
            raise RegionError(f"a file layer cannot answer the condition {part!r}")
        v = up.get(m.group("f").upper())
        if m.group("op"):
            lit, op = _lit(m.group("v")), m.group("op")
            if v is None:
                return False
            try:
                a, b = (float(v), float(lit)) if isinstance(lit, (int, float)) else (str(v), str(lit))
            except (TypeError, ValueError):
                return False
            ok = {"=": a == b, ">=": a >= b, "<=": a <= b, ">": a > b, "<": a < b, "<>": a != b, "!=": a != b}[op]
            if not ok:
                return False
        elif m.group("in"):
            items = [_lit(x) for x in re.findall(r"'(?:[^']|'')*'|-?\d+(?:\.\d+)?", m.group("list"))]
            hit = any((str(v) == str(x)) or (isinstance(x, (int, float)) and v is not None and _num_eq(v, x)) for x in items)
            if hit == m.group("in").upper().startswith("NOT"):
                return False
        elif m.group("like"):
            pat = "^" + re.escape(_lit(m.group("like"))).replace("%", ".*").replace("_", ".") + "$"
            if v is None or not re.match(pat, str(v), re.I):
                return False
        else:
            is_null = v is None or v == ""
            if bool(m.group("isnot")) == is_null:
                return False
    return True


def _num_eq(a, b):
    try:
        return float(a) == float(b)
    except (TypeError, ValueError):
        return False


def _in_ring(x, y, ring):
    inside, j = False, len(ring) - 1
    for i in range(len(ring)):
        xi, yi = ring[i][0], ring[i][1]
        xj, yj = ring[j][0], ring[j][1]
        if (yi > y) != (yj > y) and x < (xj - xi) * (y - yi) / ((yj - yi) or 1e-12) + xi:
            inside = not inside
        j = i
    return inside


def _feature_points(geom):
    if not geom:
        return []
    if "x" in geom and "y" in geom:
        return [(float(geom["x"]), float(geom["y"]))]
    pts = []
    for ring in geom.get("rings") or geom.get("paths") or []:
        pts.extend((float(p[0]), float(p[1])) for p in ring)
    return pts


def _geom_test(params):
    g = params.get("geometry")
    if not g:
        return None
    g = json.loads(g) if isinstance(g, str) else g
    dist = float(params.get("distance") or 0)
    if "xmin" in g:
        x0, y0, x1, y1 = float(g["xmin"]), float(g["ymin"]), float(g["xmax"]), float(g["ymax"])
        return lambda pts: any(x0 <= x <= x1 and y0 <= y <= y1 for x, y in pts)
    if "rings" in g:
        rings = g["rings"]
        return lambda pts: any(sum(_in_ring(x, y, r) for r in rings) % 2 == 1 for x, y in pts)
    if "x" in g:
        cx, cy = float(g["x"]), float(g["y"])
        k = math.cos(math.radians(cy))

        def near(pts):
            return any(math.hypot((x - cx) * k * 111320.0, (y - cy) * 111320.0) <= dist for x, y in pts)
        return near
    return None


def _to_esri(feature):
    """A GeoJSON feature (or an ArcGIS one) as ArcGIS JSON: {attributes, geometry}."""
    if "attributes" in feature:
        return feature
    g = feature.get("geometry") or {}
    t, c = g.get("type"), g.get("coordinates")
    geom = None
    if t == "Point" and c:
        geom = {"x": c[0], "y": c[1]}
    elif t == "Polygon" and c:
        geom = {"rings": c}
    elif t == "MultiPolygon" and c:
        geom = {"rings": [r for poly in c for r in poly]}
    elif t == "LineString" and c:
        geom = {"paths": [c]}
    elif t == "MultiLineString" and c:
        geom = {"paths": c}
    return {"attributes": dict(feature.get("properties") or {}), "geometry": geom}


class LocalLayer:
    """A file layer, answering ArcGIS-style queries from memory."""

    _loaded = {}

    def __init__(self, path):
        self.path = Path(path)
        key = (str(self.path), self.path.stat().st_mtime if self.path.exists() else 0)
        if key not in LocalLayer._loaded:
            data = json.loads(self.path.read_text(encoding="utf-8")) if self.path.exists() else {}
            feats = [_to_esri(f) for f in (data.get("features") or [])]
            for i, f in enumerate(feats, 1):
                a = f["attributes"]
                if not any(str(k).upper() == "OBJECTID" for k in a):
                    a["OBJECTID"] = i
            if len(LocalLayer._loaded) > 16:
                LocalLayer._loaded.clear()
            LocalLayer._loaded[key] = feats
        self.features = LocalLayer._loaded[key]

    @staticmethod
    def _oid(f):
        for k, v in f["attributes"].items():
            if str(k).upper() == "OBJECTID":
                return int(v)
        return 0

    def query(self, params):
        params = {k: (v[0] if isinstance(v, list) else v) for k, v in dict(params).items()}
        if params.get("_describe"):
            return {"name": self.path.stem, "fields": [{"name": k} for k in (self.features[0]["attributes"] if self.features else {})],
                    "maxRecordCount": 100000, "editingInfo": {"lastEditDate": int(self.path.stat().st_mtime * 1000)}}
        where = params.get("where") or "1=1"
        test = _geom_test(params)
        ids = None
        if params.get("objectIds"):
            ids = {int(x) for x in str(params["objectIds"]).split(",") if x.strip().lstrip("-").isdigit()}
        hits = [f for f in self.features
                if (ids is None or self._oid(f) in ids) and _match_where(where, f["attributes"])
                and (test is None or test(_feature_points(f.get("geometry"))))]
        if str(params.get("returnCountOnly", "")).lower() == "true":
            return {"count": len(hits)}
        if str(params.get("returnIdsOnly", "")).lower() == "true":
            return {"objectIdFieldName": "OBJECTID", "objectIds": [self._oid(f) for f in hits]}
        if params.get("outStatistics"):
            stats = json.loads(params["outStatistics"])
            row = {}
            for s in stats:
                fld, kind, name = s["onStatisticField"], s["statisticType"].lower(), s["outStatisticFieldName"]
                vals = []
                for f in hits:
                    for k, v in f["attributes"].items():
                        if str(k).upper() == str(fld).upper() and isinstance(v, (int, float)):
                            vals.append(v)
                row[name] = {"count": len(hits), "max": max(vals) if vals else None, "min": min(vals) if vals else None,
                             "sum": sum(vals) if vals else 0}.get(kind)
            return {"features": [{"attributes": row}]}
        hits.sort(key=self._oid)
        off = int(params.get("resultOffset") or 0)
        n = int(params.get("resultRecordCount") or 0) or len(hits)
        page = hits[off:off + n]
        fields = str(params.get("outFields") or "*")
        want = None if fields.strip() in ("", "*") else {x.strip().upper() for x in fields.split(",")}
        geo = str(params.get("returnGeometry", "true")).lower() != "false"
        out = []
        for f in page:
            a = {k: v for k, v in f["attributes"].items() if want is None or str(k).upper() in want}
            item = {"attributes": a}
            if geo:
                item["geometry"] = f.get("geometry")
            out.append(item)
        return {"features": out, "exceededTransferLimit": off + n < len(hits)}


def local_open(url):
    """Answer a `file:` URL the readers built: <path>/query?<params> or <path>?f=json (the layer's description)."""
    parsed = urllib.parse.urlparse(url)
    path = urllib.parse.unquote(parsed.path)
    params = urllib.parse.parse_qs(parsed.query)
    describe = False
    if path.endswith("/query"):
        path = path[:-len("/query")]
    elif str((params.get("f") or [""])[0]).lower() == "json" and not params.get("where"):
        describe = True
    p = Path(path)
    if not p.is_file():
        raise RegionError(f"the region pack has no file {p.name}")
    if not p.suffix.lower().endswith("json"):
        return p.read_bytes()
    lay = LocalLayer(p)
    out = lay.query(dict(params, _describe=describe) if describe else params)
    return json.dumps(out).encode("utf-8")
