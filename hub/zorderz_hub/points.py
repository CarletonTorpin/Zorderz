"""The region's address points, answered on this computer for the canvassing app.

The canvassing app's address lookups (a street's houses, a house number, a ZIP's count, the points in a small box)
are sent here first, in a closed shape, and this module answers them from places' `points.sqlite`: the region's
`points` layer read with its own values, unchanged (every field exactly as the layer writes it), so what comes back is what the layer's own server
would have sent -- the same rows, in the same order, cut at the same 2,000:

    {"name": "MAIN", "zip": "00011"}                  name = 'MAIN' AND zip = '00011'
    {"name": "MAIN", "like": true}                    name LIKE '%MAIN%'
    {"num": 123, "name": "MAIN", "zip": ...}          num = 123 AND name = ...
    {"num": 123, "zip": "00011"}                      num = 123 AND zip = '00011'
    {"zip": "00011", "count_only": true}              the connection check's count
    {"envelope": [xmin, ymin, xmax, ymax]}            every point in a box (lng/lat)

-> {"features": [{"attributes": {community, frac, juris, kind, name, num, parcel, postdir, predir, segment, suffix,
   unit, zip}, "geometry": {"x": lng, "y": lat} | null}], "exceeded": bool}
   or {"count": n}; None when the copy isn't on this computer yet (the canvassing app then asks the layer itself).

Public region data only; nothing here reads the store's customers. One read-only connection per thread.
"""
import math
import os
import re
import sqlite3
import threading

MAX_RECORDS = 2000
TABLE = "cpts"
COLS = "oid, community, frac, juris, kind, lat, lon, name, num, parcel, postdir, predir, segment, suffix, unit, zip"

# Other names a file's columns may have. Such a file stands until the layer is read again (a month at most), and is read
# under the names above (as_now()).
EARLIER = {
    "cpts": {"juris": "jur", "kind": "atype", "parcel": "apn", "postdir": "postd", "predir": "pdir", "segment": "seg",
             "suffix": "sfx"},
    "pts": {"parcel": "apn"},
    "parcels": {"parcel": "apn"},
}


def as_now(con):
    """The connection to an address or parcel file, its columns under the names above whoever made the file. A read-only
    connection is enough: the names are a view of this connection's own, in front of the table."""
    for table, was in EARLIER.items():
        cols = [r[1] for r in con.execute(f"PRAGMA main.table_info({table})")]
        old = {earlier: now for now, earlier in was.items() if earlier in cols and now not in cols}
        if old:
            what = ", ".join(f"{c} AS {old[c]}" if c in old else c for c in cols)
            con.execute(f"CREATE TEMP VIEW IF NOT EXISTS {table} AS SELECT {what} FROM main.{table}")
    return con


def _num(v):
    if v is None:
        return None
    f = float(v)
    return int(f) if f.is_integer() else f


def _s(v):
    return "" if v is None else str(v)


class Points:
    def __init__(self, path):
        self.path = str(path)
        self._local = threading.local()
        self._all = []                                     # every connection opened, so close() can shut them
        self._all_lock = threading.Lock()

    def close(self):
        with self._all_lock:
            for c in self._all:
                try:
                    c.close()
                except sqlite3.Error:
                    pass
            self._all = []
        self._local = threading.local()

    def _signature(self):
        try:
            st = os.stat(self.path)
            return (st.st_size, st.st_mtime_ns, st.st_ino)
        except OSError:
            return None

    def _con(self):
        """This thread's connection, opened again when places swapped a new copy in."""
        sig = self._signature()
        if sig is None:
            return None
        c = getattr(self._local, "con", None)
        if c is not None and getattr(self._local, "sig", None) == sig:
            return c
        if c is not None:
            try:
                c.close()
            except sqlite3.Error:
                pass
            with self._all_lock:
                self._all = [x for x in self._all if x is not c]
        uri = "file:" + self.path.replace("?", "%3f").replace("#", "%23") + "?mode=ro"
        try:
            c = sqlite3.connect(uri, uri=True, check_same_thread=False)
            if c.execute("SELECT name FROM sqlite_master WHERE type='table' AND name=?", (TABLE,)).fetchone() is None:
                c.close()
                return None
            as_now(c)
        except sqlite3.Error:
            return None
        self._local.con, self._local.sig = c, sig
        with self._all_lock:
            self._all.append(c)
        return c

    def available(self):
        return self._con() is not None

    @staticmethod
    def feature(r):
        (oid, community, frac, juris, kind, lat, lon, name, num, parcel, postdir, predir, segment, suffix, unit, zip5) = r
        geo = None
        if lon is not None and lat is not None and not (math.isnan(lon) or math.isnan(lat)):
            geo = {"x": lon, "y": lat}
        return {"attributes": {"community": _s(community), "frac": _s(frac), "juris": _s(juris), "kind": _s(kind),
                               "name": _s(name), "num": _num(num), "parcel": _s(parcel), "postdir": _s(postdir),
                               "predir": _s(predir), "segment": int(segment) if segment is not None else None,
                               "suffix": _s(suffix), "unit": _s(unit), "zip": _s(zip5)},
                "geometry": geo}

    def query(self, q):
        """One closed question -> the region's answer, or None when the copy isn't here."""
        con = self._con()
        if con is None:
            return None
        where, args = [], []
        env = q.get("envelope")
        if env is not None:
            xmin, ymin, xmax, ymax = (float(v) for v in env)
            where += ["lat BETWEEN ? AND ?", "lon BETWEEN ? AND ?"]
            args += [ymin, ymax, xmin, xmax]
        name = q.get("name")
        if name is not None:
            name = str(name)
            if q.get("like"):
                where.append("instr(name, ?) > 0")  # the region's LIKE '%x%': x anywhere in the name
            else:
                where.append("name = ?")
            args.append(name)
        num = q.get("num")
        if num is not None:
            where.append("num = ?")
            args.append(int(num))
        code = q.get("zip")
        if code is not None:                            # "K1A 0B1": the region's file may leave the space out
            where.append("zip IN (?, ?)")
            args += [str(code), re.sub(r"[ -]", "", str(code))]
        if not where:
            return {"features": [], "exceeded": False}
        w = " AND ".join(where)
        if q.get("count_only"):
            return {"count": int(con.execute(f"SELECT COUNT(*) FROM {TABLE} WHERE {w}", args).fetchone()[0])}
        limit = max(1, min(MAX_RECORDS, int(q.get("limit") or MAX_RECORDS)))
        rows = con.execute(f"SELECT {COLS} FROM {TABLE} WHERE {w} ORDER BY oid LIMIT ?", args + [limit + 1]).fetchall()
        return {"features": [self.feature(r) for r in rows[:limit]], "exceeded": len(rows) > limit}

    def nearest_zip(self, lat, lon, within_m=600.0):
        """The ZIP of the nearest address point within `within_m` metres (a drop's place), else None."""
        con = self._con()
        if con is None:
            return None
        d = 0.01
        rows = con.execute(f"SELECT zip, lat, lon FROM {TABLE} WHERE lat BETWEEN ? AND ? AND lon BETWEEN ? AND ? "
                           "AND zip IS NOT NULL AND zip != ''", (lat - d, lat + d, lon - d, lon + d)).fetchall()
        if not rows:
            return None
        kx = 111320.0 * math.cos(math.radians(lat))
        best = min(rows, key=lambda r: math.hypot((r[2] - lon) * kx, (r[1] - lat) * 110540.0))
        dist = math.hypot((best[2] - lon) * kx, (best[1] - lat) * 110540.0)
        return str(best[0])[:5] if dist <= within_m else None
