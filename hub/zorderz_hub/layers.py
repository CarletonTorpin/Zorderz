"""Reading a whole public layer of the region pack, page by page.

The streets' layers (roads, land use, sidewalks: gates.py and walkfacts.py) are read whole: every feature, by its
object id, so a server that sends fewer than it was asked for is never skipped past, and a read that ends early is an
error and never a short answer. Requests go through polite.py: one at a time to each server, a second apart, a busy
server waited for. A layer that is a file of the region folder is answered here (region.LocalLayer).

Nothing about a customer is ever in a request: only a layer's own class values and object ids.
"""
import json
import urllib.parse

from . import HUB_VERSION, polite
from . import zipfacts as Z

PAGE = 2000
MAX_PAGES = 400
TIMEOUT = 90
MAX_BYTES = 64 * 1024 * 1024


class LayerError(Exception):
    """A layer that could not be read whole. The text names the server or the layer, never more."""


class Fetcher(Z.Fetcher):
    """zipfacts.Fetcher (polite; the system's curl on a certificate error) whose troubles come back as polite.Trouble,
    so a caller can tell a busy server from a request it refuses. `what` names the download in the User-Agent."""

    def __init__(self, what, cfg=None, mode="auto", pause=1.0, say=None, opener=None):
        super().__init__(mode=mode, pause=pause, opener=opener, cfg=cfg, budget=None, say=say)
        self.ua = polite.user_agent(f"zorderz-hub/{HUB_VERSION} ({what}; the region's public layers)", cfg or {})

    def ask(self, url, data=None):
        """The reply as JSON. Raises polite.Trouble (a server's) or LayerError (not a reply, a region file)."""
        ctype = "application/x-www-form-urlencoded" if data is not None else None

        def attempt():
            _status, _headers, body = self._raw(url, None, TIMEOUT, MAX_BYTES, data, ctype)
            if len(body) > MAX_BYTES:
                raise LayerError(f"{polite.host_of(url)} sent more than this reads at once")
            try:
                out = json.loads(body.decode("utf-8", "replace"))
            except ValueError:
                raise LayerError(f"{polite.host_of(url)} answered with something that is not data") from None
            err = polite.arcgis_error(out, url)
            if err is not None:
                raise err
            return out
        try:
            if str(url).startswith("file:"):
                return attempt()
            return polite.request(url, attempt, pause=self.pause, say=self.say)
        except Z.FactsError as e:
            raise LayerError(str(e)) from None


# ---------------------------------------------------------------- class values
def code(v):
    """A layer's class value as text, however the server writes it: 12, 12.0 and "12" alike, " p " as "P"."""
    if v is None or isinstance(v, bool):
        return ""
    if isinstance(v, float) and v.is_integer():
        v = int(v)
    return str(v).strip().upper()


def values_of(raw):
    """A region pack's class values as a list: numbers and texts; one value alone counts as a list of one."""
    raw = raw if isinstance(raw, (list, tuple)) else ([] if raw is None else [raw])
    return [v for v in raw if isinstance(v, (int, float, str)) and not isinstance(v, bool) and code(v)]


def classes(lay, name):
    """The class values a region's layer gives `name` ("private", "school_high" ...); [] when it gives none."""
    got = (lay.spec.get("classes") or {}) if lay is not None else {}
    return values_of(got.get(name)) if isinstance(got, dict) else []


def one_of(lay, canon, values):
    """A where clause: the layer's own field for `canon` holds one of `values` (texts quoted, numbers as they are)."""
    return "%s IN (%s)" % (lay.f(canon), ",".join(_literal(v) for v in values))


def _literal(v):
    if isinstance(v, str):
        return "'" + v.replace("'", "''") + "'"
    return str(int(v)) if float(v).is_integer() else str(v)


def mapped(lay, *canons):
    """Those of the canonical fields this layer says it has (its `fields` names them): only these are asked for."""
    return [c for c in canons if c in lay.fields]


# ---------------------------------------------------------------- a whole layer
def read_all(ask, lay, where="1=1", canons=(), page=PAGE, offset_deg=None, geometry=True):
    """Every feature of a layer that `where` (in the layer's own field names) keeps, by object id, a page at a time:
    [(attributes under the hub's names, geometry)]. The region's standing filter for the layer always applies."""
    oid = lay.f("OBJECTID")
    fields = ",".join([oid] + [lay.f(c) for c in canons if c != "OBJECTID"])
    keep = "(%s) AND (%s)" % (lay.where, where) if lay.where else "(%s)" % where
    who = polite.host_of(lay.url) or "the region's %s file" % lay.name
    out, last = [], -1
    for _ in range(MAX_PAGES):
        q = {"where": "%s AND %s > %d" % (keep, oid, last), "outFields": fields, "orderByFields": oid,
             "returnGeometry": "true" if geometry else "false", "resultRecordCount": str(page), "f": "json"}
        if geometry:
            q.update(outSR="4326", geometryPrecision="6")
            if offset_deg:
                q["maxAllowableOffset"] = str(offset_deg)
        res = ask(lay.url + "/query?" + urllib.parse.urlencode(q))
        feats = res.get("features") if isinstance(res, dict) else None
        if not isinstance(feats, list):
            raise LayerError(f"{who} answered without features")
        top = last
        for ft in feats:
            a = lay.attrs(ft)
            try:
                n = int(a.get("OBJECTID"))
            except (TypeError, ValueError):
                continue
            top = max(top, n)
            out.append((a, (ft or {}).get("geometry") or {}))
        if not feats or top <= last:
            if res.get("exceededTransferLimit"):            # "there is more", with nothing readable: not the end
                raise LayerError(f"{who} stopped answering part-way")
            return out
        last = top
        if not res.get("exceededTransferLimit") and len(feats) < page:
            return out
    raise LayerError(f"{who} did not end")
