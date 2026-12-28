"""Private streets: how many customers live on each, and the gate codes in the business's own invoices.

A walk that goes through a private street has two questions before anyone drives there: do we have customers inside,
and do we have a way in? This part of the hub answers both from what is already on this computer, for the website's
Charts app alone (caller app:zch-gates, the gates_only block; parts.py).

Private streets. The region pack's `roads` layer says which classes of road are private (`classes.private`). Their
segment ids, and nothing else, are read by `python -m zorderz_hub gates roads` into <places>/private-roads.json. A
region that names no private class has no private streets, and nothing below runs.

Customers inside. At each import, every customer the import placed is found again among the region's address points
(streets.StreetPoints) for its road segment and the street's name. One with jobs, on a private segment, counts toward
that street, named as Doorhangers names it (street key and ZIP). Only the counts are kept (gated_streets_clean:
street_key, zip, customers), and only for private streets. A street is answered (gated_customers) as the number from
FEW on, "few" under it and 0 for none: a small exact count never leaves this computer.

Gate codes. When somebody runs `python -m zorderz_hub gates scan`, the invoices are read as the import reads them, in
memory, and the passages near a code word are taken from those whose job was on a private street, each with its street
and the invoice's date. Which street that is, is jobsites.py's work: at the place an invoice names, or at the
customer's home when nothing on it, or about the customer, says the job was anywhere else. NOTHING HERE DECIDES WHAT A
CODE IS: the website's vault reader does. The passages are sealed to the website's public key in pages (a sealed box:
this computer cannot open them again) and wait in <places>/gates-outbox.json for OUTBOX_DAYS. The website takes them
page by page (gates_outbox), reads them in memory and files what is a code in its vault, when an administrator presses
for it. `--dry` writes nothing and prints the same counts.

Never kept, printed or logged here: a passage, a code, a customer, an address. The audit line holds counts and times.

What a source adapter gives the scan (`gate_sources(import_dir, customer_list, place_index, pack_dir)`):

    {"customers": [{"name", "organization", "zip" ("" when it was worked out from something else), "town",
                    "notes": [text], "point": (lon, lat, parcel) | None}],          the customer's own address, placed
     "invoices":  [{"customer": index into customers, "date": "YYYY-MM-DD" | "", "site": [text], "lines": [text],
                    "notes": [text], "billed_to": the street the invoice is made out to,
                    "void": True when the business voided, cancelled or deleted it}]}
"""
import base64
import contextlib
import datetime as dt
import json
import os
import re
import sqlite3
import sys
from pathlib import Path

import pandas as pd

from . import jobsites, layers, polite
from . import region as R
from . import streets as S
from .parts import Command, OpError, Part

DEFAULTS = {"mode": "off", "fetch": "auto"}
ROADS_FILE = "private-roads.json"
ROADS_MAX_AGE_DAYS = 90
OUTBOX_FILE = "gates-outbox.json"
OUTBOX_DAYS = 14
HEAD_COUNTS = ("passages", "streets")    # all the outbox says unsealed; every other count is printed here only
TABLE = "gated_streets_clean"
FEW = 5                                  # a count under this is "few"
MAX_STREETS = 30                         # streets in one question
PAGE_ITEMS = 150                         # passages in one sealed page
WINDOW = 300                             # characters kept on each side of a code word
MAX_PASSAGE = 900

# A code word, as the website's vault reader knows them (ZDZ_Sealed::KIND_WORDS), less the words that are ordinary on an
# invoice too (door, entry, panel, security), which count when "code", "pin", "combo" or a pressed "#" is beside them. Generous on purpose: the vault decides. A business's own words, short forms and other languages are
# its pack's (document-conventions.yml charts.code_words).
CODE_WORDS = (r"codes?|passcode|pass\s*code|keycode|pin(?:\s*pad)?|combo|combination|gate|gated|lock\s*-?\s*box|"
              r"key\s*-?\s*box|key\s*safe|pad\s*lock|smart\s*lock|alarm|disarm|key\s*-?\s*pad|keyless|"
              r"call\s*-?\s*box|intercom|buzz(?:er)?|directory")


def code_word(own=()):
    """The pattern of a code word: Core's words and the pack's own."""
    more = [r"\s+".join(map(re.escape, w.split())) for w in map(str, own or ()) if w.strip()]
    return re.compile(r"(?i)\b(?:" + "|".join([CODE_WORDS, *more]) + r")\b|\#\s?\d{3}|\d{3,}\s?\#")


CODE_WORD = code_word()
NUMBER = re.compile(r"(?i)\d|\b(?:zero|oh|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|"
                    r"fourteen|fifteen|sixteen|seventeen|eighteen|nineteen|twenty|thirty|forty|fifty|sixty|seventy|"
                    r"eighty|ninety)\b")


class GatesError(Exception):
    pass


class GatesUnreadable(GatesError):
    """The outbox is there but cannot be read: never reported as none."""


def settings(cfg):
    s = {**DEFAULTS, **((cfg or {}).get("gates") or {})}
    return {"mode": "on" if s["mode"] == "on" else "off", "fetch": str(s["fetch"] or "auto").lower()}


def folder_of(cfg):
    from . import places
    return places.folder_of(cfg)


# ---------------------------------------------------------------- private streets: the segment ids, on file
def private_classes(region):
    """The road classes the region pack calls private, or []."""
    return layers.classes(region.layer("roads"), "private") if region.has("roads") else []


def _rule(region):
    """What the ids on file were read by: another region or other classes make them somebody else's."""
    return [region.id, sorted(layers.code(v) for v in private_classes(region))]


def load_private(folder, region):
    """({segment id}, the day they were read) for this region's private roads on file; (set(), None) when none."""
    try:
        raw = json.loads((Path(folder) / ROADS_FILE).read_text(encoding="utf-8"))
        if raw.get("rule") != _rule(region):
            return set(), None
        return {int(x) for x in raw.get("ids", []) if isinstance(x, int) and not isinstance(x, bool)}, \
            str(raw.get("read") or "") or None
    except (OSError, ValueError, TypeError, AttributeError):
        return set(), None


def age_days(read, today=None):
    try:
        return ((today or dt.date.today()) - dt.date.fromisoformat(str(read)[:10])).days
    except ValueError:
        return None


def fetch_private(folder, region, cfg=None, ask=None, say=None):
    """Read the ids of the region's private road segments and keep them. Returns how many. A failure keeps what is on
    file. `ask(url) -> dict` stands in for the network in tests."""
    lay, wanted = region.layer("roads"), private_classes(region)
    if not wanted:
        raise GatesError("the region pack names no private road classes (region.json: layers.roads.classes.private)")
    ask = ask or layers.Fetcher("private streets", cfg, mode=settings(cfg)["fetch"], say=say).ask
    keep = {layers.code(v) for v in wanted}
    try:
        got = layers.read_all(ask, lay, layers.one_of(lay, "CLASS", wanted), ("SEGMENT", "CLASS"), geometry=False)
    except layers.LayerError as e:
        raise GatesError(str(e)) from None
    ids = set()
    for a, _geometry in got:
        try:
            n = int(a.get("SEGMENT"))
        except (TypeError, ValueError):
            continue
        if n > 0 and layers.code(a.get("CLASS")) in keep:
            ids.add(n)
    if not ids:
        raise GatesError("the region's roads layer listed no private road")
    _write_json(Path(folder) / ROADS_FILE, {"read": dt.date.today().isoformat(), "rule": _rule(region), "ids": sorted(ids)})
    return len(ids)


def _write_json(path, data, mode=0o600):
    path = Path(path)
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_name(".%s.%d.tmp" % (path.name, os.getpid()))
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(fd, "w", encoding="utf-8") as fh:
        json.dump(data, fh, separators=(",", ":"))
    os.replace(tmp, path)


def is_private(street, private_ids):
    try:
        return street is not None and street.get("seg") is not None and int(street["seg"]) in private_ids
    except (TypeError, ValueError):
        return False


# ---------------------------------------------------------------- customers inside, counted at an import
def gated_table(placed, folder, region):
    """(table, meta): for each private street (Doorhangers' key, ZIP) how many different customers with jobs are placed
    on it. `placed` is the import's [(customer key, jobs, point)]. meta["state"] is "ok" only when it was counted."""
    private, read = load_private(folder, region)
    meta = {"roads_read": read, "private_segments": len(private)}
    empty = pd.DataFrame(columns=["street_key", "zip", "customers"])
    if not private:
        return empty, {**meta, "state": "no private roads on file"}
    points = S.StreetPoints(Path(folder) / "points.sqlite")
    if not points:
        return empty, {**meta, "state": "no address points on file"}
    seen, n_placed, n_private = {}, 0, 0
    try:
        for key, jobs, point in placed:
            if point is None or not jobs or int(jobs) <= 0:
                continue
            n_placed += 1
            st = points.street_of(point[0], point[1], point[2] if len(point) > 2 else None)
            if is_private(st, private):
                n_private += 1
                seen.setdefault((st["key"], st["zip"]), set()).add(str(key))
    finally:
        points.close()
    rows = [{"street_key": k, "zip": z, "customers": len(v)} for (k, z), v in sorted(seen.items())]
    meta.update(state="ok", customers_placed=n_placed, on_private_roads=n_private, streets=len(rows))
    return (pd.DataFrame(rows, columns=["street_key", "zip", "customers"]) if rows else empty), meta


def at_import(cfg, placed):
    """The counts an import keeps. Not counted (turned off, no private roads, no address points): no table, so the
    website hears "not ready" and never 0 everywhere. An outbox past its days goes at every import, on or off."""
    with contextlib.suppress(GatesError):
        read_outbox(folder_of(cfg))
    if settings(cfg)["mode"] != "on":
        return {}, {"state": "off"}
    frame, meta = gated_table(placed, folder_of(cfg), R.load(cfg))
    return ({TABLE: frame} if meta["state"] == "ok" else {}), meta


def answer_counts(table, streets):
    """Each street asked with its count: the number from FEW on, "few" under it, 0 for none. Every street has its ZIP:
    a sum over ZIPs, less the ZIPs asked one by one, would give away a small count."""
    by = {}
    for r in table.itertuples(index=False):
        k = (str(r.street_key), str(r.zip))
        by[k] = by.get(k, 0) + int(r.customers)
    out = []
    for k, z in streets[:MAX_STREETS]:
        n = by.get((k, z), 0)
        out.append({"street_key": k, "zip": z, "customers": n if n >= FEW else ("few" if n > 0 else 0)})
    return out


def clean_streets(raw):
    """[(street key, ZIP)] from what the website sent; None when it is not a list of 1 to MAX_STREETS streets, each
    named by Doorhangers' own key and a five-digit ZIP."""
    if not isinstance(raw, list) or not raw or len(raw) > MAX_STREETS:
        return None
    out = []
    for s in raw:
        k, z = (s.get("street_key"), s.get("zip")) if isinstance(s, dict) else (None, None)
        if not isinstance(k, str) or not isinstance(z, str) or not re.fullmatch(r"[0-9]{5}", z):
            return None
        kk = S.street_key(k)
        if not kk or len(kk) > 120 or kk != k.strip():
            return None
        out.append((kk, z))
    return out


# ---------------------------------------------------------------- passages that could hold a code
def passages(text, words=CODE_WORD):
    """The parts of a text around a code word that have a number in them: WINDOW characters either side, overlapping
    ones joined, none longer than MAX_PASSAGE. The website's vault reader decides what, if anything, is a code."""
    t = str(text or "")
    if not t or not NUMBER.search(t):
        return []
    spans = []
    for m in words.finditer(t):
        a, b = max(0, m.start() - WINDOW), min(len(t), m.end() + WINDOW)
        if spans and a <= spans[-1][1]:
            spans[-1][1] = max(spans[-1][1], b)
        else:
            spans.append([a, b])
    out = []
    for a, b in spans:
        piece = t[a:b]
        if not NUMBER.search(piece):
            continue
        while len(piece) > MAX_PASSAGE:                       # a long run of code words: in overlapping pieces
            out.append(piece[:MAX_PASSAGE])
            piece = piece[MAX_PASSAGE - WINDOW:]
        out.append(piece.strip())
    return [p for p in out if p]


def read_sites(src, reader, index):
    """One jobsites.Site for each invoice: from the export's own column and from the lines that start with one of the
    business's site labels."""
    out = []
    customers = src["customers"]
    for inv in src["invoices"]:
        parts = [p for t in inv.get("site") or [] for p in str(t).split("|")] + \
            [t for t in inv.get("lines") or [] if reader.is_site_line(t)]
        i = inv.get("customer")
        c = customers[i] if isinstance(i, int) and 0 <= i < len(customers) else {}
        out.append(reader.read(parts, index, c.get("zip") or "", c.get("point"), c.get("town") or ""))
    return out


def collect(src, points, private_ids, reader, sites):
    """(items, counts): one item for each passage on a private street, {street_key, zip, street, date, text}; the same
    passage on the same street once, with its newest date. counts: what happened, in numbers only.

    Where an invoice's passages are filed: at its job site when it names one that was placed exactly, else at the
    customer's home. One that names a place that was not found, or a place on a public street, files nothing. An
    invoice only taken as the home's is held back when anything says otherwise: the customer has another job
    elsewhere, is a business, or the invoice's own words, the address it is made out to or the customer's notes name
    another place; and so are that customer's own notes. An invoice the business voided or deleted files nothing: it
    may have been a mistake; it still tells that a customer has jobs elsewhere."""
    customers, invoices = src["customers"], src["invoices"]
    words = code_word(getattr(reader, "code_words", ()))
    counts = {k: 0 for k in ("customers", "invoices", "placed", "on_private_roads", "invoices_on_private_roads",
                             "sites_placed", "sites_not_placed", "sites_area_home", "sites_at_home", "sites_other",
                             "sites_away", "sites_address", "held_job_elsewhere", "passages", "streets")}
    counts.update(customers=len(customers), invoices=len(invoices))
    home_of, private_home = {}, {}
    for i, c in enumerate(customers):
        pt = c.get("point")
        if not pt:
            continue
        counts["placed"] += 1
        home_of[i] = points.street_of(pt[0], pt[1], pt[2] if len(pt) > 2 else None)
        if is_private(home_of[i], private_ids):
            private_home[i] = home_of[i]
    counts["on_private_roads"] = len(private_home)
    found = {}

    def add(st, date, text):
        for p in passages(text, words):
            k = (st["key"], st["zip"], p)
            if k not in found or date > found[k]["date"]:
                found[k] = {"street_key": st["key"], "zip": st["zip"], "street": S.title(st["name"]), "date": date,
                            "text": p}

    def texts_of(inv):
        return [str(t) for name in ("lines", "site", "notes") for t in inv.get(name) or [] if t]

    oldest, elsewhere, pending = {}, set(), []       # elsewhere: customers with a job somewhere other than home
    for inv, said in zip(invoices, sites):
        i = inv.get("customer")
        if not isinstance(i, int) or not 0 <= i < len(customers):
            continue
        date = inv.get("date") or ""
        if date and (i not in oldest or date < oldest[i]):
            oldest[i] = date
        where, homely, site = said.where, said.where == "home", None
        if where == "site":
            site = points.street_of(*said.point[:3])
            if S.at_home(said.point, site, customers[i].get("point"), home_of.get(i)):
                where = "home"                       # the job site is the home, however it is spelt
                counts["sites_placed"] += 1
                counts["sites_at_home"] += 1
            elif not S.names_it(site, said.words):
                where = "out"                        # found somewhere its words do not name
        elif homely and said.why == "area":
            counts["sites_area_home"] += 1
        if where == "home":
            st = private_home.get(i)
        elif where == "out":
            counts["sites_not_placed"] += 1
            counts["sites_" + (said.why if said.why in ("other", "away") else "address")] += 1
            elsewhere.add(i)
            continue
        else:
            counts["sites_placed"] += 1
            if not S.same_street(site, home_of.get(i)):
                elsewhere.add(i)
            st = site if is_private(site, private_ids) else None
        if st is None:
            continue
        if homely and (reader.names_another_place(texts_of(inv), home_of.get(i))
                       or reader.billed_elsewhere(inv.get("billed_to"), home_of.get(i))):
            elsewhere.add(i)
            counts["held_job_elsewhere"] += 1
            continue
        if not inv.get("void"):
            pending.append((i, st, date, inv, homely))
    for i, c in enumerate(customers):
        if i not in elsewhere and (reader.is_business(c.get("organization"), c.get("name"))
                                   or reader.names_another_place(c.get("notes") or [], home_of.get(i))):
            elsewhere.add(i)
    for i, st, date, inv, homely in pending:
        if homely and i in elsewhere:
            counts["held_job_elsewhere"] += 1
            continue
        counts["invoices_on_private_roads"] += 1
        for t in texts_of(inv):
            add(st, date, t)
    for i, st in private_home.items():               # a customer's notes have no date: their oldest invoice's, so an
        if i not in elsewhere and oldest.get(i):     # old code never reads as a new one
            for t in customers[i].get("notes") or []:
                add(st, oldest[i], t)
    # newest first within a street: the website files the first copy of a code it meets
    items = sorted(found.values(), key=lambda x: x["date"], reverse=True)
    items.sort(key=lambda x: (x["street_key"], x["zip"]))
    counts["passages"] = len(items)
    counts["streets"] = len({(x["street_key"], x["zip"]) for x in items})
    return items, counts


# ---------------------------------------------------------------- the sealed outbox
def web_public_key(cfg):
    """The website's public key (the newest of web_public_keys), or None when there is none to seal to."""
    from .envelope import EnvelopeError, b64d
    keys = [k for k in (cfg or {}).get("web_public_keys", []) if k]
    if not keys:
        return None
    try:
        pk = b64d(keys[0])
    except (ValueError, TypeError, EnvelopeError):
        return None
    return pk if len(pk) == 32 else None


def seal_pages(items, public_key):
    """The passages in pages of PAGE_ITEMS, each sealed to the website's public key (libsodium's sealed box: only the
    holder of the website's secret key opens it)."""
    from nacl.public import PublicKey, SealedBox
    box = SealedBox(PublicKey(public_key))
    pages = []
    for i in range(0, len(items), PAGE_ITEMS):
        page = json.dumps({"v": 1, "items": items[i:i + PAGE_ITEMS]}, separators=(",", ":"), ensure_ascii=False)
        pages.append(base64.urlsafe_b64encode(bytes(box.encrypt(page.encode("utf-8")))).rstrip(b"=").decode("ascii"))
    return pages


def write_outbox(folder, items, counts, public_key, now=None):
    """Replace the outbox. Returns how many pages it has."""
    now = now or dt.datetime.now()
    pages = seal_pages(items, public_key)
    _write_json(Path(folder) / OUTBOX_FILE, {
        "v": 1, "made": now.strftime("%Y-%m-%d %H:%M:%S"),
        "expires": (now + dt.timedelta(days=OUTBOX_DAYS)).strftime("%Y-%m-%d"),
        "counts": {k: int(counts.get(k, 0)) for k in HEAD_COUNTS}, "pages": pages})
    return len(pages)


def read_outbox(folder, page=None, today=None):
    """What waits for the website: {none: true} (and `expired` when it was too old, and is now gone); else {made,
    expires, pages, counts}, and for one page asked {page, box}. Sealed pages only."""
    try:
        raw = json.loads((Path(folder) / OUTBOX_FILE).read_text(encoding="utf-8"))
    except FileNotFoundError:
        return {"none": True}
    except (OSError, ValueError):
        raise GatesUnreadable("the gate-code outbox cannot be read") from None
    if not isinstance(raw, dict) or raw.get("v") != 1 or not isinstance(raw.get("pages"), list):
        raise GatesUnreadable("the gate-code outbox is not in a form this hub writes")
    if str(raw.get("expires") or "") < (today or dt.date.today()).isoformat():
        drop_outbox(folder)
        return {"none": True, "expired": True}
    said = raw.get("counts") if isinstance(raw.get("counts"), dict) else {}
    out = {"made": str(raw.get("made") or ""), "expires": str(raw.get("expires") or ""), "pages": len(raw["pages"]),
           "counts": {k: v for k, v in said.items() if k in HEAD_COUNTS and isinstance(v, int) and not isinstance(v, bool)}}
    if page is not None:
        if not isinstance(page, int) or isinstance(page, bool) or not 0 <= page < len(raw["pages"]):
            raise GatesError("no such page")
        out["page"], out["box"] = page, str(raw["pages"][page])
    return out


def drop_outbox(folder):
    try:
        (Path(folder) / OUTBOX_FILE).unlink()
        return True
    except OSError:
        return False


# ---------------------------------------------------------------- the commands
def scan(cfg, dry=False, say=print, fetch=True, sources=None, index=None, ask=None):
    """`gates scan`: the passages on private streets, sealed into the outbox (or, dry, only counted). Prints counts
    only and returns them. `sources` and `index` stand in for the adapter's and the place index in tests."""
    region, folder = R.load(cfg), folder_of(cfg)
    if not private_classes(region):
        raise GatesError("the region pack names no private road classes (region.json: layers.roads.classes.private)")
    private, read = load_private(folder, region)
    age = age_days(read) if read else None
    if fetch and (not private or age is None or age > ROADS_MAX_AGE_DAYS):
        say("Reading the region's private road segments (ids only) …")
        say("  %d private road segments." % fetch_private(folder, region, cfg, ask=ask, say=say))
        private, read = load_private(folder, region)
    if not private:
        raise GatesError("no private roads on file: run `python -m zorderz_hub gates roads` first")
    key = web_public_key(cfg)
    if key is None and not dry:
        raise GatesError("no website public key in the hub's settings (web_public_keys)")
    points = S.StreetPoints(folder / "points.sqlite")
    if not points:
        raise GatesError("the region's address points are not on this computer yet (python -m zorderz_hub places update)")
    opened = None
    try:
        if sources is None:
            from . import importer, places
            index = opened = places.load_index(cfg)
            read_sources = getattr(importer.adapter(cfg["adapter"]), "gate_sources", None)
            if index is None:
                raise GatesError("the region's address points are not on this computer yet (python -m zorderz_hub "
                                 "places update)")
            if read_sources is None:
                raise GatesError("this hub's source adapter cannot give invoices to the scan (gate_sources)")
            say("Reading the invoices as the import does …")
            more = {"billing_csv": cfg.get("billing_csv")} if importer._takes(read_sources, "billing_csv") else {}
            sources = read_sources(cfg["import_dir"], cfg.get("customer_list") or None, index, cfg.get("pack_dir"), **more)
        reader = jobsites.SiteReader.from_pack(cfg.get("pack_dir"), region)
        items, counts = collect(sources, points, private, reader, read_sites(sources, reader, index))
        del sources
    finally:
        points.close()
        if opened is not None:
            opened.close()
    counts["private_segments"] = len(private)
    counts["pages"] = 0
    if not dry:
        if items:
            counts["pages"] = write_outbox(folder, items, counts, key)
        else:
            drop_outbox(folder)
    del items
    say_counts(counts, say, dry)
    return counts


def say_counts(c, say, dry):
    say("Customers in the files: %(customers)d; placed on the region's map: %(placed)d; on a private street: "
        "%(on_private_roads)d." % c)
    say("Invoices: %(invoices)d; for homes and job sites on a private street: %(invoices_on_private_roads)d "
        "(%(held_job_elsewhere)d more held back: taken as the home of a customer who is a business or has a job "
        "elsewhere, or whose own words name another place)." % c)
    say("Lines that say where a job was, of all invoices: %(sites_area_home)d named only the customer's own area, a "
        "salesperson or a note, taken as the home; %(sites_placed)d named a job site that was found "
        "(%(sites_at_home)d of them at the customer's own home); %(sites_not_placed)d were left out: %(sites_other)d "
        "another property or words this cannot read, %(sites_away)d an area away from the customer's home, "
        "%(sites_address)d an address that was not found." % c)
    say("Passages that could hold a code: %(passages)d, on %(streets)d private streets." % c)
    if dry:
        say("DRY RUN: no passage was written (the private road ids may have been read again). The website's vault "
            "reader decides which are codes.")
    elif c["pages"]:
        say("Sealed for the website (pages: %d), kept %d days: an administrator brings them in from the Route "
            "Planner's codes." % (c["pages"], OUTBOX_DAYS))
    else:
        say("Nothing to send: no passage on a private street.")


def status(cfg, say=print):
    region, folder = R.load(cfg), folder_of(cfg)
    mode = settings(cfg)["mode"]
    say("Private streets and gate codes: %s." % (
        "on" if mode == "on" else 'off (set "gates": {"mode": "on"} in hub.json, then restart the hub)'))
    if not private_classes(region):
        say("The region pack names no private road classes (region.json: layers.roads.classes.private).")
    private, read = load_private(folder, region)
    say("Private road segments on file: %d%s." % (len(private), (" (read %s)" % read) if read else ""))
    ob = read_outbox(folder)
    if ob.get("none"):
        say("Gate-code outbox: none%s." % (" (expired)" if ob.get("expired") else ""))
    else:
        say("Gate-code outbox: made %s, pages %d, kept until %s." % (ob["made"], ob["pages"], ob["expires"]))
    return {"mode": mode, "private_segments": len(private), "roads_read": read, "outbox": ob}


def run_command(cfg, args, say=print):
    """Counts only are printed: never a passage, a code, a customer or an address."""
    try:
        if args.action == "status":
            status(cfg, say)
            return 0
        if settings(cfg)["mode"] != "on":
            print('gates %s: turned off on this hub (set "gates": {"mode": "on"} in hub.json)' % args.action,
                  file=sys.stderr)
            return 1
        if args.action == "roads":
            n = fetch_private(folder_of(cfg), R.load(cfg), cfg, say=say)
            say("Private road segments on file: %d. The next import counts the customers on them (python -m zorderz_hub "
                "import)." % n)
        else:
            scan(cfg, dry=bool(args.dry), say=say)
    except (GatesError, polite.Trouble) as e:
        print("gates %s: %s" % (args.action, e), file=sys.stderr)
        return 1
    except (ValueError, OSError, sqlite3.Error) as e:         # a short line, never a traceback
        print("gates %s: %s (%s)" % (args.action, type(e).__name__, str(e)[:120]), file=sys.stderr)
        return 1
    return 0


def _arguments(parser):
    parser.add_argument("action", choices=["status", "roads", "scan"])
    parser.add_argument("--dry", action="store_true", help="scan: count only; nothing is written")


# ---------------------------------------------------------------- the website's door
def _table(hub):
    """The counts of the last import, or None when none has been made."""
    table = hub.data.table(TABLE) if hub.data is not None else None
    return table if isinstance(table, pd.DataFrame) and "street_key" in table else None


def health(hub):
    """Whether the counts are ready and whether an outbox waits: nothing of the store's."""
    if settings(hub.cfg)["mode"] != "on":
        return {"gates": {"mode": "off"}, "gated_ready": False, "outbox": {"none": True}}
    try:
        ob = read_outbox(folder_of(hub.cfg))
    except GatesError:
        ob = {"unreadable": True}
    return {"gates": {"mode": "on"}, "gated_ready": _table(hub) is not None,
            "outbox": {k: ob[k] for k in ("none", "expired", "unreadable", "made", "expires", "pages") if k in ob}}


def op_gated_customers(hub, body, audit):
    """{ready, streets: [{street_key, zip, customers: n (FEW or more) | "few" | 0}]} for 1 to MAX_STREETS streets."""
    if settings(hub.cfg)["mode"] != "on":
        raise OpError("gates_off")
    streets = clean_streets(body.get("streets"))
    if streets is None:
        raise OpError("bad_request")
    table = _table(hub)
    if table is None:
        return {"ready": False, "streets": []}
    audit["n"] = len(streets)
    return {"ready": True, "streets": answer_counts(table, streets)}


def op_gates_outbox(hub, body, audit):
    """What waits for the website, and one sealed page when it asks for one (read_outbox)."""
    if settings(hub.cfg)["mode"] != "on":
        raise OpError("gates_off")
    page = body.get("page")
    if page is not None and (not isinstance(page, int) or isinstance(page, bool)):
        raise OpError("bad_request")
    try:
        return read_outbox(folder_of(hub.cfg), page=page)
    except GatesUnreadable:
        raise OpError("gates_unreadable") from None
    except GatesError:
        raise OpError("bad_request") from None


PART = Part(
    name="gates", caller="app:zch-gates", flag="gates_only",
    ops={"gated_customers": op_gated_customers, "gates_outbox": op_gates_outbox}, health=health,
    messages={"gates_off": "Private streets and gate codes are turned off on the hub computer.",
              "gates_unreadable": "The gate codes prepared on the hub computer cannot be read. Prepare them again."},
    config=DEFAULTS, at_import=at_import,
    commands=(Command("gates", "private streets: status | roads (the private road ids) | scan (the gate-code passages, "
                               "sealed for the website; --dry: counts only)", run_command, _arguments),),
)
