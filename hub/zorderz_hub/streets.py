"""One street, named and found the way the canvassing app does.

Doorhangers names a street by a key ("Oak Hollow Drive" and "OAK HOLLOW DR." are both "oak hollow dr") and a ZIP, and
the region's address points carry the road segment each house stands on. This module gives the hub the same key and,
for a point the import placed, the region's own street there: its key, its ZIP, its road segment and its house number.

Public region data only (places' points.sqlite), read here and sent nowhere.
"""
import math
import re
import sqlite3
from pathlib import Path

from .points import as_now

NEAR_M = 15.0                    # a placed point and the region's own point: the same address within this

# ZDH_DB::suffix_map() and ::dir_map() (zorderz-apps/apps/doorhangers/includes/class-zdh-db.php), kept in step by
# tests/test_streets.py, which asks both for the same names.
_SUFFIX = {
    "avenue": "ave", "av": "ave", "boulevard": "blvd", "circle": "cir", "court": "ct", "cove": "cv",
    "drive": "dr", "expressway": "expy", "freeway": "fwy", "glen": "gln", "heights": "hts", "highway": "hwy",
    "lane": "ln", "loop": "loop", "parkway": "pkwy", "place": "pl", "plaza": "plz", "point": "pt",
    "road": "rd", "ridge": "rdg", "row": "row", "run": "run", "square": "sq", "street": "st",
    "terrace": "ter", "trail": "trl", "way": "way", "walk": "walk", "view": "vw", "vista": "vis",
    "crossing": "xing", "alley": "aly", "path": "path", "pass": "pass", "mount": "mt", "lake": "lk",
    "ave": "ave", "blvd": "blvd", "cir": "cir", "ct": "ct", "cv": "cv", "dr": "dr", "expy": "expy",
    "fwy": "fwy", "gln": "gln", "hts": "hts", "hwy": "hwy", "ln": "ln", "pkwy": "pkwy", "pky": "pkwy",
    "pl": "pl", "plz": "plz", "pt": "pt", "rd": "rd", "rdg": "rdg", "sq": "sq", "st": "st",
    "ter": "ter", "terr": "ter", "trl": "trl", "vw": "vw", "vis": "vis", "xing": "xing", "aly": "aly", "mt": "mt",
    "lk": "lk",
}
_DIRS = {"north": "n", "south": "s", "east": "e", "west": "w", "n": "n", "s": "s", "e": "e", "w": "w",
         "northeast": "ne", "northwest": "nw", "southeast": "se", "southwest": "sw", "ne": "ne", "nw": "nw",
         "se": "se", "sw": "sw"}
# the words a street's name starts with in French, Italian, Portuguese and Spanish, and their articles, by letter: they
# tell no street from another
FIRST_WORDS = ("allee", "avenida", "calle", "camino", "chemin", "corso", "del", "des", "du", "el", "impasse", "la", "las",
               "le", "les", "los", "paseo", "piazza", "plaza", "quai", "rua", "rue", "strada", "travessa", "via", "viale")
_ASCII_LOWER = str.maketrans("ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz")


def street_key(street):
    """'Oak Hollow Drive' / 'OAK HOLLOW DR' / 'oak  hollow dr.' -> 'oak hollow dr', exactly as Doorhangers keys it.
    PHP's strtolower() lowers A to Z only and every other character becomes a space: so here."""
    s = str(street or "").translate(_ASCII_LOWER).strip(" \t\n\r\0\x0b")
    s = re.sub(r"[.,#]", " ", s)
    s = re.sub(r"[^a-z0-9' \-]", " ", s)
    s = re.sub(r"\s+", " ", s.strip(), flags=re.ASCII)
    if s == "":
        return ""
    parts = s.split(" ")
    n = len(parts)
    leading = n > 1 and parts[0] in _DIRS                   # a direction first, only when more words follow
    if leading:
        parts[0] = _DIRS[parts[0]]
    if n > 2 and parts[n - 1] in _DIRS:                     # a direction last ("Main St N")
        parts[n - 1] = _DIRS[parts[n - 1]]
        at = n - 2
    else:
        at = n - 1
    if at > 0 and parts[at] in _SUFFIX:
        parts[at] = _SUFFIX[parts[at]]
    first = 1 if leading else 0
    if n - first > 2:                                       # "Mount Example Ave" is "Mt ...", "Saint Example Pl" "St ..."
        if parts[first] == "mount":
            parts[first] = "mt"
        if parts[first] == "saint":
            parts[first] = "st"
    return " ".join(parts)


def layer_name(predir, name, suffix, postdir):
    """The region's name for a street from an address point's pieces, as Doorhangers puts them together."""
    return re.sub(r"\s+", " ", " ".join(str(x or "") for x in (predir, name, suffix, postdir))).strip()


def title(name):
    """'N OAK HOLLOW DR' -> 'N Oak Hollow Dr' (a street as a person reads it)."""
    return " ".join(w[:1].upper() + w[1:].lower() if w.isalpha() else w for w in str(name or "").split())


class StreetPoints:
    """The region's address points in their own words (places' points.sqlite): a point the import placed -> the
    region's street there. Read-only, one connection; False when there is no copy on this computer yet."""

    def __init__(self, path):
        self.con = None
        p = Path(path)
        if p.exists():
            self.con = sqlite3.connect(p.resolve().as_uri() + "?mode=ro", uri=True, check_same_thread=False)
            try:
                there = as_now(self.con).execute("SELECT 1 FROM sqlite_master WHERE type='table' AND name='cpts'").fetchone()
            except sqlite3.Error:
                there = None
            if there is None:
                self.close()

    def __bool__(self):
        return self.con is not None

    def close(self):
        if self.con is not None:
            self.con.close()
            self.con = None

    def street_of(self, lon, lat, parcel=None):
        """{key, zip, name, seg, num} for the region's own point at (lon, lat) -- the same parcel first, else the
        nearest within NEAR_M -- or None. num is the region's house number there."""
        if self.con is None:
            return None
        try:
            lon, lat = float(lon), float(lat)
        except (TypeError, ValueError):
            return None
        if not (math.isfinite(lon) and math.isfinite(lat)) or abs(lat) > 89:
            return None
        ky = 110900.0
        kx = 111320.0 * math.cos(math.radians(lat))
        dy, dx = NEAR_M / ky, NEAR_M / kx
        rows = self.con.execute(
            "SELECT predir, name, suffix, postdir, zip, segment, parcel, lon, lat, num FROM cpts WHERE lat BETWEEN ? AND ? "
            "AND lon BETWEEN ? AND ?", (lat - dy, lat + dy, lon - dx, lon + dx)).fetchall()
        best, best_rank = None, None
        for r in rows:
            if r[7] is None or r[8] is None:
                continue
            m = math.hypot((r[7] - lon) * kx, (r[8] - lat) * ky)
            same = bool(parcel) and str(r[6] or "") == str(parcel)
            rank = (0 if same else 1, m)
            if m <= NEAR_M and (best is None or rank < best_rank):
                best, best_rank = r, rank
        if best is None:
            return None
        name = layer_name(best[0], best[1], best[2], best[3])
        k, z = street_key(name), str(best[4] or "")[:5]
        if not k or not re.fullmatch(r"\d{5}", z):
            return None
        return {"key": k, "zip": z, "name": name, "seg": best[5], "num": best[9]}


def _number(v):
    try:
        return int(float(v)) if v is not None else None
    except (TypeError, ValueError, OverflowError):
        return None


def names_it(street, words):
    """Do the words ("100 Main St") name the region's point `street` (street_of)? Its street key the same as theirs
    and its house number exactly theirs. A place found by a nearby number, another spelling or the ZIP of the
    customer's home does not count."""
    if street is None or not isinstance(words, str):
        return False
    m = re.match(r"\s*(\d{1,6})[A-Za-z]?\s+(.+)$", words)
    if not m:
        return False
    num = _number(street.get("num"))
    return num is not None and num == int(m.group(1)) and street_key(m.group(2)) == street.get("key")


def same_street(a, b):
    return a is not None and b is not None and (a.get("key"), a.get("zip")) == (b.get("key"), b.get("zip"))


def at_home(site_point, site, home_point, home):
    """Is a placed job site the customer's own home? The same parcel as the home's point, or the region's same street,
    ZIP and house number. Then the site is the home however its words spell it (a unit, a town after it)."""
    try:
        if site_point[2] and site_point[2] == home_point[2]:
            return True
    except (TypeError, IndexError):
        pass
    if not same_street(site, home):
        return False
    a, b = _number(site.get("num")), _number(home.get("num"))
    return a is not None and a == b
