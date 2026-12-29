"""A source adapter for a billing system's export of invoice lines (CSV).

Any billing system that can export one row per invoice line works. Drop the CSV files into the import folder;
column names are matched loosely (case, spaces and punctuation don't matter), and only these are read:

    invoice_no   Invoice Number | Invoice # | Invoice
    issued       Date Issued | Invoice Date | Date
    status       Status | Invoice Status                (optional; "paid", "sent", "draft", "void" ...)
    customer     Client Name | Customer | Customer Name  (who the invoice is for)
    business     Organization | Company                  (optional; filled = a business customer)
    email        Email | Client Email                    (optional; matching only, never stored)
    phone        Phone | Client Phone                    (optional; matching only, never stored)
    street       Street | Address | Address Line 1       (optional; placing only, never stored)
    town         Town | City                             (optional)
    zip          Zip | Postal Code | Zip Code            (optional)
    salesperson  Salesperson | Sales Rep | Rep           (optional)
    lead_source  Lead Source | Source                    (optional)
    description  Description | Item | Line Description   (the line's text)
    qty          Qty | Quantity                          (optional)
    rate         Rate | Unit Cost | Price                (optional)
    amount       Amount | Line Total | Total             (the line's amount, in the business's own money)

How a file writes its amounts and dates ("1.234,50" or "1,234.50", 3 April or 4 March for "03/04/2026") is decided once
for the whole file (csv_formats.py); the hub's setting `billing_csv` ({"decimal": ",", "day_first": true}) decides where a
file does not. What was guessed and what could not be read is in the import log, by the file's place in the folder.

How many of a product an invoice sold follows the website's own rule (count_units()): the quantity times the "(4)" in the
line's text, or on a line of quantity 1 the number in its words ("6 x benches", stated_count.py); an option at quantity
0 and a line at no price that states no number are none; what came back is taken off. A line whose words can be read two
ways counts nothing, and the import log says so with its invoice's number.

Each line is classified with the identity pack's own words (catalog.yml `charts:`):

    products[].words      phrases that make a line that product ("first match wins", longest phrase first); looked for in
                          the line's name, and in the text under it when the name says none
    products[].units      true: the line's quantity is a count of units (count_units())
    products[].unit       what several pieces are called ("panels"), where the name does not say it (optional)
    products[].service    true: it is work, and may name what it is done to: "Rewiring, 3 benches" (optional)
    products[].priced_elsewhere   true: its own lines carry no price because it stands on another line of the job, and
                          count all the same (optional)
    products[].on_job     [{says: [words], is: another product's name}]: when a line of the invoice says one of the words, a
                          line of this product is one of the other product; the first row that fits (optional). The website's
                          items carry the same rule (class-zcc-job-rules.php)
    products[].sold_new, .only_with, .on_line, and goods   new goods or work on old ones, a pair for one price, and what else
                          a line holds, counted by the price as well from a month on (optional; goods.py says how)
    counting              a business's own words for the numbers in a line's words (optional): number_words {word: number},
                          describing_words [words that may stand between a number and a product's name], months [names],
                          work_again [verbs: work done again that the business sells, "rekey"]; a pack without
                          `work_again` counts what it did before there was one (stated_count.WORK_AGAIN_BEFORE)
    work_types[].words    phrases that make a line that work type; the work type with `default: true` (else the
                          first) when none matches
    tag_groups[].tags[].words   phrases that add the tag
    not_work_words        phrases that make a line not work (a deposit, a discount, a payment)

What is stored: code names (an HMAC of who the customer is, under the analytics key), dates, amounts, the pack's
own words for each line, the town, the ZIP and the place facts the region pack gives. Never a name, an email, a
phone number or a street: the store refuses identity-looking columns anyway (store.py).

The gate-code scan (gates.py, run by hand) also reads, in memory only: every text column of a line, a job site's
column (Job Site | Location | Service Address ...) and the notes on the invoice and the customer (SCAN_COLUMNS).
"""
import csv
import hashlib
import hmac
import io
import os
import re
import secrets
from pathlib import Path

import pandas as pd
import yaml

from .. import names
from .. import feed
from . import csv_formats, goods, stated_count

ADAPTER_NAME = "billing_csv"
READING_RULES = "5"                  # part of the fingerprint: an update that reads the same files another way re-imports them
COLUMNS = {
    "invoice_no": ["invoicenumber", "invoiceno", "invoice", "invoicenum"],
    "issued": ["dateissued", "invoicedate", "issued", "date", "issuedate"],
    "status": ["status", "invoicestatus"],
    "customer": ["clientname", "customer", "customername", "client"],
    "business": ["organization", "company", "business", "organisation"],
    "email": ["email", "clientemail", "customeremail"],
    "phone": ["phone", "clientphone", "customerphone", "phonenumber"],
    "street": ["street", "address", "addressline1", "streetaddress", "address1"],
    "town": ["town", "city"],
    "zip": ["zip", "zipcode", "postalcode", "postcode"],
    "salesperson": ["salesperson", "salesrep", "rep"],
    "lead_source": ["leadsource", "source", "referralsource"],
    "description": ["description", "item", "linedescription", "itemname", "lineitem"],
    "qty": ["qty", "quantity"],
    "rate": ["rate", "unitcost", "unitprice", "price"],
    "amount": ["amount", "linetotal", "total", "lineamount"],
}
# read by the gate-code scan alone (gate_sources): every column of these names a file has
SCAN_COLUMNS = {
    "_text": ["itemname", "item", "lineitem", "description", "itemdescription", "linedescription", "details"],
    "_site": ["jobsite", "joblocation", "jobaddress", "location", "site", "siteaddress", "serviceaddress",
              "serviceaddress1", "shiptoaddress"],
    "_notes": ["notes", "invoicenotes", "memo", "message", "comments", "terms"],
    "_customer_notes": ["clientnotes", "clientnote", "customernotes", "customernote", "privatenotes"],
}
VOID = {"void", "voided", "deleted", "cancelled", "canceled"}
DRAFT = {"draft"}
BUSINESS_WORDS = re.compile(r"\b(?:inc|llc|ltd|corp|company|co|hoa|association|management|properties|group)\b\.?", re.I)
MAX_FILE_BYTES = 200 * 1024 * 1024


class AnalyticsKeyMissing(Exception):
    """There is no analytics key: customers can't be given code names, so nothing is imported."""


# ---------------------------------------------------------------- the analytics key
def _key_path():
    return Path(names.ANALYTICS_KEY_FILE)


def analytics_key():
    """The key customer code names are made with: the env variable, else the 0600 key file. Never made here."""
    env = os.environ.get(names.ANALYTICS_KEY_ENV, "").strip()
    if env:
        return env.encode()
    p = _key_path()
    if p.is_file() and p.stat().st_size > 0:
        return p.read_bytes().strip()
    raise AnalyticsKeyMissing(f"no analytics key at {p} (run: python -m zorderz_hub keys init on a new install)")


def key_status():
    source = "env" if os.environ.get(names.ANALYTICS_KEY_ENV, "").strip() else str(_key_path())
    try:
        k = analytics_key()
    except AnalyticsKeyMissing:
        return {"state": "missing", "fingerprint": None, "source": source, "near_misses": []}
    return {"state": "ok", "fingerprint": hashlib.sha256(k).hexdigest()[:12], "source": source, "near_misses": []}


def init_analytics_key():
    """A brand-new install's key (32 random bytes, hex, 0600). Refuses to replace one."""
    p = _key_path()
    p.parent.mkdir(parents=True, exist_ok=True)
    fd = os.open(p, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, "w") as f:
        f.write(secrets.token_hex(32) + "\n")
    return key_status()["fingerprint"]


def _code(key, kind, text):
    return hmac.new(key, f"{kind}:{text}".encode("utf-8"), hashlib.sha256).hexdigest()[:16]


# ---------------------------------------------------------------- reading the export
def _norm_col(c):
    return re.sub(r"[^a-z0-9]", "", str(c or "").casefold())


def _files(import_dir):
    d = Path(import_dir) if import_dir else None
    if d is None or not d.is_dir():
        return []
    found = [p for p in d.iterdir() if p.is_file() and p.suffix.lower() == ".csv" and p.stat().st_size <= MAX_FILE_BYTES]
    return sorted(found, key=lambda p: (p.name == feed.LIVE_CSV, p))        # the website's feed after every export


def source_fingerprint(import_dir, customer_list=None):
    """Changes when any export changes (name, size, time); the watcher re-imports then."""
    h = hashlib.sha256(f"rules {READING_RULES}\n".encode())
    for p in _files(import_dir):
        st = p.stat()
        h.update(f"{p.name}|{st.st_size}|{int(st.st_mtime)}\n".encode())
    for word, extra in (("list", customer_list), ("deleted", Path(import_dir) / feed.TOMBSTONES if import_dir else None)):
        if extra and Path(extra).is_file():
            st = Path(extra).stat()
            h.update(f"{word}|{st.st_size}|{int(st.st_mtime)}\n".encode())
    return h.hexdigest()[:16]


def read_rows(import_dir, also=None, settings=None, log=None):
    """Every export's rows under the canonical column names, the last file winning for an invoice number (the website's
    live feed, feed.py, is the last), without the invoices the feed says were deleted. `also`
    ({name: [column names]}) adds, under each name, the list of what all of those columns say. Beside the text as typed
    stand `_issued`, `_cents`, `_rate` and `_qty`, read the way their file writes (csv_formats.settle(), with the hub's
    `billing_csv` settings); what was guessed or could not be read is added to `log` as {"file", "what", "text"}."""
    files = _files(import_dir)
    rows = _all_rows(files, also, settings, log)
    if not len(rows):
        return rows
    rows = _as_the_exports_say(rows[_not_deleted(rows, files, import_dir)])
    newest = rows.groupby("invoice_no")["_file"].transform("max")
    return rows[rows["_file"].eq(newest)].reset_index(drop=True)


def _all_rows(files, also=None, settings=None, log=None):
    frames = []
    for i, p in enumerate(files):
        raw = p.read_bytes().decode("utf-8-sig", errors="replace")
        rows = list(csv.DictReader(io.StringIO(raw)))
        if not rows:
            continue
        cols = {_norm_col(c): c for c in rows[0].keys()}
        pick = {}
        for canon, options in COLUMNS.items():
            for o in options:
                if o in cols:
                    pick[canon] = cols[o]
                    break
        if "invoice_no" not in pick or "amount" not in pick:
            continue
        more = {name: [cols[o] for o in options if o in cols] for name, options in (also or {}).items()}
        f = pd.DataFrame([{**{k: (r.get(v) or "").strip() for k, v in pick.items()},
                           **{k: [t for t in ((r.get(v) or "").strip() for v in vs) if t] for k, vs in more.items()}}
                          for r in rows])
        for k in COLUMNS:
            if k not in f:
                f[k] = ""
        f["_file"], f["_order"], f["_live"] = i, range(len(f)), p.name == feed.LIVE_CSV
        frames.append(f)
    if not frames:
        return pd.DataFrame(columns=list(COLUMNS) + ["_file", "_order", "_live", "_issued", "_cents", "_rate", "_qty"])
    _read_figures(frames, len(files), settings, log)
    allrows = pd.concat(frames, ignore_index=True)
    return allrows[allrows["invoice_no"].astype(str).str.strip().ne("")].reset_index(drop=True)


# what the feed does not carry: an export of the same invoice, or of the same customer, does
CONTACT = ["business", "email", "phone", "street", "town", "zip"]
OF_AN_INVOICE = ["salesperson", "lead_source"]


def _number(v):
    return str(v).strip().lstrip("0") or "0"


def _as_the_exports_say(rows):
    """The feed's rows with what the exports know: the number as they write it, the salesperson and the lead source of the
    same invoice, and the contact details of the same invoice or of the one customer of that name. Without them a
    customer would be two people, one with an email address and one with a name alone."""
    live = rows["_live"].astype(bool)
    if not live.any() or live.all():
        return rows
    exports = rows[~live].drop_duplicates("invoice_no", keep="last")
    of_invoice = {_number(r["invoice_no"]): r for r in exports.to_dict("records")}
    of_name = {}
    for r in exports.to_dict("records"):
        of_name.setdefault(" ".join(r["customer"].casefold().split()), {})[_ident(r)] = r
    of_feed = rows[live].to_dict("records")
    for r in of_feed:
        name = " ".join(r["customer"].casefold().split())
        same = of_invoice.get(_number(r["invoice_no"]))
        who = list(of_name.get(name, {}).values()) if name else []
        if same is not None:
            r["invoice_no"] = same["invoice_no"]
            r.update({c: r[c] or same[c] for c in OF_AN_INVOICE})
            if " ".join(same["customer"].casefold().split()) == name:
                who = [same]
        if len(who) == 1:
            r.update({c: r[c] or who[0][c] for c in CONTACT})
    rows = rows.copy()
    for c in ["invoice_no"] + OF_AN_INVOICE + CONTACT:
        rows.loc[live, c] = [r[c] for r in of_feed]
    return rows


def _records(rows, files):
    """One record per invoice of each file: what the feed is compared with (feed.py)."""
    out = []
    for (i, no), g in rows.groupby(["_file", "invoice_no"], sort=False):
        first = g.iloc[0]
        items = [(tuple(r["_words"]) if "_words" in g else (r["description"],), int(r["_rate"] or 0),
                  round(float(r["_qty"] or 0), 6), int(r["_cents"] or 0)) for r in g.to_dict("records")]
        out.append({"number": str(no).strip(), "status": str(first["status"]).casefold(), "name": first["customer"],
                    "issued": "" if pd.isna(first["_issued"]) else first["_issued"].strftime("%Y-%m-%d"), "items": items,
                    "total_cents": sum(x[3] for x in items), "modified": files[i].stat().st_mtime, "file": files[i].name,
                    "at": (i, no)})
    return out


def _not_deleted(rows, files, import_dir):
    """Which rows stay: an export of an invoice that was deleted after it was written goes (feed.drop_tombstoned())."""
    gone = feed.read_tombstones(import_dir)
    asked = rows["invoice_no"].map(_number).isin(gone.keys())
    keep = {r["at"] for r in feed.drop_tombstoned(_records(rows[asked], files), import_dir)} if asked.any() else set()
    return pd.Series([not a or at in keep for a, at in zip(asked, zip(rows["_file"], rows["invoice_no"]))], index=rows.index)


def invoice_records(import_dir, settings=None, live=None):
    """The invoices of the exports as the import reads them, without the feed's own file; or those of `live` alone."""
    files = [Path(live)] if live else [p for p in _files(import_dir) if p.name != feed.LIVE_CSV]
    rows = _all_rows(files, {"_words": SCAN_COLUMNS["_text"]}, settings)
    return _records(rows, files) if len(rows) else []


def _ident(r):
    """Who an invoice is for: the first of email, phone, name and ZIP. An identity: in memory only."""
    email = str(r["email"]).casefold().strip()
    phone = re.sub(r"\D", "", str(r["phone"]))[-10:]
    name = re.sub(r"\s+", " ", str(r["customer"] or r["business"]).casefold()).strip()
    return email or (phone if len(phone) >= 7 else "") or f"{name}|{str(r['zip'])[:5]}"


def _zip5(v):
    return str(v)[:5] if re.match(r"^\d{5}", str(v)) else ""


def _read_figures(frames, n_files, settings=None, log=None):
    """The amounts, quantities and dates of each file as numbers and days (in place), read the way the file writes."""
    looks = [csv_formats.look([v for c in ("amount", "rate", "qty") for v in f[c]], f["issued"]) for f in frames]
    formats, notes = csv_formats.settle(looks, settings)
    if log is not None:
        log += [{"file": "settings", "what": "setting", "text": t} for t in csv_formats.setting_problems(settings)]
    for f, how, say in zip(frames, formats, notes):
        if bool(f["_live"].iloc[0]):                     # the hub's own file: always 1234.50 and 2026-04-03
            how, say = csv_formats.Format(".", False), []
        where = f"file {int(f['_file'].iloc[0]) + 1} of {n_files}"
        for column, out, read, what in (("amount", "_cents", how.cents, "amount"), ("rate", "_rate", how.cents, "rate"),
                                        ("qty", "_qty", how.quantity, "quantity"), ("issued", "_issued", how.date, "date")):
            got = [read(v) for v in f[column]]
            f[out] = pd.Series([v for v, _ in got], index=f.index,
                               dtype="datetime64[ns]" if out == "_issued" else "object")
            bad = sum(1 for _, b in got if b)
            if bad:
                say.append(f"{bad} {what}{'' if bad == 1 else 's'} could not be read and {'is' if bad == 1 else 'are'} left out"
                           + (": the line counts in no figure." if out in ("_cents", "_issued") else "."))
        if log is not None:
            log += [{"file": where, "what": "read" if "could not" in t else "format", "text": t} for t in say]


# ---------------------------------------------------------------- the pack's words
def _catalog(pack_dir):
    p = Path(pack_dir) / "catalog.yml" if pack_dir else None
    raw = yaml.safe_load(p.read_text(encoding="utf-8")) if p and p.is_file() else {}
    return (raw or {}).get("charts") or {}


def _phrases(words):
    return sorted({str(w).casefold() for w in (words or []) if str(w).strip()}, key=len, reverse=True)


class Classifier:
    def __init__(self, catalog):
        self.products = [(str(p["name"]), _phrases(p.get("words") or [p["name"]]), bool(p.get("units")))
                         for p in catalog.get("products") or [] if isinstance(p, dict) and p.get("name")]
        wts = [w for w in catalog.get("work_types") or [] if isinstance(w, dict) and w.get("name")]
        self.work_types = [(str(w["name"]), _phrases(w.get("words"))) for w in wts]
        dflt = [w["name"] for w in wts if w.get("default")]
        self.default_work = str(dflt[0] if dflt else (wts[0]["name"] if wts else ""))
        # stored as "<group name>: <tag>" (compute reads a tag's group from it)
        self.tags = [(f"{g.get('name')}: {t['name']}", _phrases(t.get("words") or [t["name"]]))
                     for g in catalog.get("tag_groups") or [] for t in (g.get("tags") or []) if t.get("name")]
        self.not_work = _phrases(catalog.get("not_work_words"))
        self.other = str(catalog.get("other_product") or "Other")
        # what the reader of numbers in words needs
        known = [p for p in catalog.get("products") or [] if isinstance(p, dict) and p.get("name")]
        self.items = {str(p["name"]): stated_count.Item(str(p["name"]), [p["name"], *(p.get("words") or [])],
                                                        p.get("unit") or "", p.get("service") is True)
                      for p in known if str(p["name"]) != self.other}
        self.counted = {name for name, _, units in self.products if units}
        self.priced_elsewhere = {str(p["name"]) for p in known if p.get("priced_elsewhere") is True}
        self.on_job = {}
        for p in known:
            rows = [(_phrases(r.get("says")), str(r.get("is") or "")) for r in p.get("on_job") or [] if isinstance(r, dict)]
            rows = [(says, other) for says, other in rows if says and other in self.items and other != str(p["name"])]
            if rows:
                self.on_job[str(p["name"])] = rows
        own = catalog.get("counting") if isinstance(catalog.get("counting"), dict) else {}
        own = {"work_again": list(stated_count.WORK_AGAIN_BEFORE), **own}
        self.reader = stated_count.Reader(**{k: own[k] for k, kind in (
            ("number_words", dict), ("describing_words", list), ("months", list), ("work_again", list)) if isinstance(own.get(k), kind)})
        self.goods = goods.Goods(known, self.items, self.reader, catalog.get("goods"))
        self._found = {}

    @staticmethod
    def _has(text, phrase):
        return re.search(r"(?<![a-z0-9])" + re.escape(phrase) + r"(?![a-z0-9])", text) is not None

    def find(self, phrase):
        """The product a phrase names, as the reader of numbers in words asks for it, or None."""
        if phrase not in self._found:
            if len(self._found) > 20000:
                self._found.clear()
            self._found[phrase] = self.items.get(self.product(phrase)[0])
        return self._found[phrase]

    def other_on_this_job(self, text):
        """{product: the product its lines are of on a job whose lines say `text`} (products[].on_job)."""
        out = {}
        def said(word):
            word = r"[\s\-]+".join(re.escape(x) for x in re.split(r"[\s\-]+", word))
            return re.search(r"(?<![^\W_])" + word + r"(?:s|es)?(?![^\W_])", text, re.I)
        for name, rows in self.on_job.items():
            for says, other in rows:
                if any(map(said, says)):
                    out[name] = other
                    break
        return out

    def product(self, text):
        """(the product a text names, whether its units are counted, every product it names)."""
        t = str(text or "").casefold()
        product, counts, mentioned = self.other, False, []
        best = 0
        for name, phrases, units in self.products:
            for ph in phrases:
                if self._has(t, ph):
                    mentioned.append(name)
                    if len(ph) > best:
                        product, counts, best = name, units, len(ph)
                    break
        return product, counts, mentioned

    def line(self, text):
        t = str(text or "").casefold()
        product, counts, mentioned = self.product(t)
        action = self.default_work
        for name, phrases in self.work_types:
            if any(self._has(t, ph) for ph in phrases):
                action = name
                break
        tags = [name for name, phrases in self.tags if any(self._has(t, ph) for ph in phrases)]
        work = not any(self._has(t, ph) for ph in self.not_work)
        return product, counts, list(dict.fromkeys(mentioned)), action, tags, work


# ---------------------------------------------------------------- how many were sold
def text_count(text):
    """The "(4)" a line's text states, or 0. "(12x24)", "(50%)", "($600)" and "(AB)" are no counts."""
    for m in re.finditer(r"\(\s*(\d{1,3})\s*\)", str(text or ""), re.A):
        if 1 <= int(m.group(1)) <= 500:
            return int(m.group(1))
    return 0


EXTRA = re.compile(r"\b(?:free|no[ -]charge|n/c|no[ -]cost|without charge|complimentary|on the house|warranty|goodwill|courtesy|"
                   r"bonus|gift|gratis|samples?|spares?|extras?|replaced|replacements?)\b", re.I | re.ASCII)


def _in_doubt(r, ln, bracket):
    """Does the line say a number of pieces that it may not sell (stated_count.py, `doubt`)? Not where the number is the "(4)"
    of its text, which has always counted; not where the line takes back and that is all it says; and not where it only takes
    money off, because there the price of one piece decides."""
    qty, cents = float(ln["qty"]), ln.get("cents") or 0
    return r["doubt"] in ("yes", "back") and not (r["doubt"] == "back" and qty < 0) and not (qty > 0 and cents < 0) \
        and (not bracket or (r["n"] > 0 and bracket != r["n"]))


def _pieces(ln, cls):
    """How many pieces one line speaks of, before it is known what was sold: {n, parts {product: pieces} or None, said (its
    words say how many), unclear [products] (they can be read two ways), work_billed (it is work on pieces another line may
    sell), work_after (it is a sale with work in it), job (it is called after the work: Reader.bills_work()), billed (its
    quantity times the "(4)")}."""
    qty, name, text = abs(float(ln["qty"])), ln.get("name") or "", ln.get("text") or ""
    bracket = text_count(f"{name} {text}")
    out = {"n": qty * max(1, bracket), "parts": None, "said": False, "unclear": [], "work_billed": False, "work_after": False,
           "billed": qty * max(1, bracket), "job": 0}
    item = cls.items.get(ln["key"]) if cls else None
    if item is None or qty < 1e-4:
        return out
    r = cls.reader.read_line(name, text, item, cls.find) if name and text else \
        cls.reader.read(name or text, item, cls.find)
    out["job"] = cls.reader.bills_work(name, text, item) if name else cls.reader.bills_work(text, "", item)
    one = abs(qty - 1) < 1e-4
    if r["parts"]:
        total = sum(r["parts"].values())
        if _in_doubt(r, ln, 0):
            return {**out, "unclear": list(r["parts"])}
        return {**out, "n": float(total), "parts": r["parts"], "said": True} if one or abs(qty - total) < 1e-4 else \
            {**out, "unclear": list(r["parts"])}
    if one and _in_doubt(r, ln, bracket):
        return {**out, "unclear": [item.id]}
    if not one:
        if r["list"]:
            return {**out, "unclear": r["items"]}
        # "Set of 3 lamps", 2 sold: 6. The quantity of three for a set of three is one set written twice, or three sets
        return {**out, "n": qty * r["n"]} if r["sets"] and abs(qty - r["n"]) > 1e-4 else out
    if r["unclear"] or (r["n"] > 0 and bracket > 0 and not r["bracket"] and bracket != r["n"]):
        return {**out, "unclear": r["items"] or [item.id]}
    if not r["n"]:
        return {**out, "said": bracket > 0}
    billed = r["work"] and r["n"] != out["n"]
    return {**out, "n": float(r["n"]), "said": True, "work_billed": billed,
            "work_after": not billed and r["doubt"] == "after" and bracket != r["n"]}


def _with_care(ln, cls):
    """_pieces() of a priced line read with care (goods.py), with the product it is of now as `key`; `also`: {product: pieces}
    on top of it; `none`: it is work on goods that are there already, and sells none."""
    qty, amount = float(ln["qty"]), ln["cents"] / 100
    said = list(dict.fromkeys(goods.plain(ln.get(k)) for k in ("name", "text")))    # the same twice is said once
    text = "\n".join(said).strip()
    r = cls.goods.read(text, ln.get("name"), ln.get("text"), ln["key"], qty, amount)
    if r and not r["is"]:
        return {**_pieces({**ln, "key": ""}, cls), "n": 0.0, "none": True}
    ln = {**ln, "key": r["is"]} if r else ln
    if r and r["parts"]:
        return {**_pieces({**ln, "key": ""}, cls), "key": r["is"], "n": sum(r["parts"].values()), "parts": r["parts"]}
    c = {**_pieces(ln, cls), "key": ln["key"]}
    if c["unclear"] or c["parts"] or ln["key"] not in cls.items:
        return c
    if r and r["new"]:
        c["n"] = cls.goods.how_many(text, ln["key"], r["works"], qty, amount, c["n"])
    c["key"], c["also"] = cls.goods.on_top(text, ln["key"], bool(r and r["new"]), c["n"])
    return c


def _not_twice(got, lines):
    """What a line holds on top of its product is not counted there when another priced line of the invoice sells it by itself."""
    for i, c in enumerate(got):
        if c and c.get("also"):
            sold = {k for j, o in enumerate(got) if j != i and o and o["n"] > 0 and (lines[j].get("cents") or 0) > 0
                    for k in ([] if o.get("none") else [lines[j]["key"]]) + list(o["parts"] or ())}
            c["also"] = {k: n for k, n in c["also"].items() if k not in sold}


def _read_together(lines, cls, other=None, careful=False):
    """_pieces() of every line, None where the quantity is not known, and the lines with the product each is of on this job
    (`other`, Classifier.other_on_this_job()). The words are read with the product the line itself names. The lines of one
    invoice are read together, because a line with work in it can bill the work on what another line sells. Beside a priced
    line that only sells the product, "Supply and install 3 lamps" counts as billed, and "3 lamps, installed" is for a person.
    Two such lines are two sales. And a line that is called after the work and supplies nothing ("Lamp installation") is for a
    person beside any line that sells the product, whatever its quantity. `careful`: priced lines are read by goods.py."""
    lines = [ln if ln.get("qty") is None else {**ln, **{k: stated_count.prices_as_money(ln.get(k), ln["qty"], ln.get("cents")) for k in ("name", "text")}}
             for ln in lines]
    got = [None if ln.get("qty") is None else _with_care(ln, cls)
           if careful and (ln.get("cents") or 0) > 0 and ln["qty"] > 1e-4 else _pieces(ln, cls)
           for ln in lines]
    lines = [{**ln, "key": c["key"]} if c and "key" in c else ln for ln, c in zip(lines, got)]
    if other:
        lines = [{**ln, "key": other.get(ln["key"], ln["key"])} for ln in lines]
        for c in (c for c in got if c):
            c["unclear"] = list(dict.fromkeys(other.get(k, k) for k in c["unclear"]))
            for what in ("parts", "also"):
                parts = {}
                for k, n in (c.get(what) or {}).items():
                    parts[other.get(k, k)] = parts.get(other.get(k, k), 0) + n
                if parts:
                    c[what] = parts
    _not_twice(got, lines)
    jobs = {i for i, c in enumerate(got) if c and c["job"] == 2}                       # the bill for the work itself
    works = {i for i, c in enumerate(got) if c and (c["job"] or c["work_billed"] or c["work_after"])}
    priced = [(ln.get("cents") or 0) > 0 for ln in lines]

    def sold(i, but):
        """Does another priced line sell the product of line i, one that is not in `but`?"""
        key = lines[i]["key"]
        return priced[i] and any(j != i and j not in but and o is not None and priced[j] and not o["unclear"] and o["n"] > 0
                                 and (lines[j]["key"] == key or key in (o["parts"] or ())) for j, o in enumerate(got))
    beside = [i for i in sorted(works) if not got[i]["unclear"] and sold(i, jobs if i in jobs else works)]
    for i in beside:
        got[i]["n"] = got[i]["billed"]
        if got[i]["job"] or got[i]["work_after"]:
            got[i]["unclear"] = [lines[i]["key"]]
    return got, lines


def _speaks(qty, cents, work=True):
    """Do this line's words say something about the job? Not an option nobody took, not money taken off, not a deposit or a fee."""
    return bool(work and (qty is None or abs(qty) > 1e-4) and (cents or 0) >= 0)


def count_units(lines, cls=None, job_text=None, careful=False, named=None):
    """(units, look) of ONE invoice, by the rule the website counts by (Commission, the Assistant and the pay per piece:
    ZCC_Classifier::invoice_units()). `units`: for each line, in order, {product: how many it adds to that product's count},
    None where its quantity is not known. `look`: the places of the lines that count nothing until a person looks. `lines`:
    [{"key" the product, "qty" its quantity as billed, "cents" its amount, "name", "text" the text under the name}]. `cls`:
    the pack's Classifier; without one only quantities and a "(4)" are read. `job_text`: what every line of the invoice says,
    where `lines` are not all of them; a product may be another one on such a job (products[].on_job), and is counted as that.
    `careful`: priced lines are read by their price as well (goods.py). `named`: a list that is given the product each line is
    of in the end, "" for one that sells none.

      * a line counts its quantity times the "(4)" in its text; on a line of quantity 1 the number in its words counts too
        ("6 x custom table lamps"), and a line that lists several products counts each; fractions are kept;
      * a price in brackets is no number of pieces: "(240)" on a line of 240.00, or "$ (240)" (stated_count.prices_as_money());
      * a quantity of 0 is an option nobody took: none, whatever the text says;
      * a line whose words can be read two ways counts none, and a person looks; so with one that says a number of pieces and
        may not sell them: a deposit, a balance, or work that leads the line ("Repair 7 ...", "Delivery of 7 ...") without its
        supply; and with one called after work on the product ("Lamp installation"), whatever its quantity, where another
        priced line of the invoice sells it;
      * a line at no price that states no number (quantity 1, no "(4)") only describes the job: none;
      * a heading at no price that says how many, above the priced lines of the same product: when they say no number, its
        pieces, once; when they say as many, theirs alone; when they say fewer, theirs alone, and a person looks. Not when it
        says that its pieces are free ones (EXTRA), nor when it says fewer than were sold: then it counts beside them, as any
        line at no price that says a number. When what it says is not sure and the priced lines say no number, they count as
        billed and a person looks;
      * what came back is taken off: a quantity below 0, or an amount below 0 at the very price of one piece of the product
        on this invoice. Any other amount below 0 lowers the price and leaves the count alone;
      * no product counts below 0 on an invoice."""
    other = None
    if cls and cls.on_job:
        if job_text is None:
            job_text = "\n".join(f"{ln.get('name') or ''} {ln.get('text') or ''}" for ln in lines if _speaks(ln.get("qty"), ln.get("cents")))
        other = cls.other_on_this_job(job_text)
    got, lines = _read_together(lines, cls, other, careful)
    free = not careful or cls.goods.free                 # do pieces at no price count?
    if named is not None:
        named += ["" if c and c.get("none") else ln["key"] for ln, c in zip(lines, got)]
    out, look = [None if c is None else {} for c in got], set()
    sold, heads, hints, prices, maybe, back = {}, {}, {}, {}, [], []
    elsewhere = cls.priced_elsewhere if cls else ()
    for i, (ln, c) in enumerate(zip(lines, got)):
        if c is None:
            continue
        cents, qty = ln.get("cents") or 0, float(ln["qty"])
        if c.get("none"):                                # work on goods that are there already
            out[i] = {ln["key"]: 0.0}
            continue
        if c["unclear"] and cents:
            look.add(i)
            continue
        out[i] = {k: 0.0 for k in [*(c["parts"] or (ln["key"],)), *(c.get("also") or ())]}
        if c["unclear"]:                                 # at no price: it describes, and may say how many are sold below it
            for k in c["unclear"]:
                hints.setdefault(k, i)
            continue
        if not c["n"]:
            continue
        said_so = abs(qty - 1) > 1e-4 or text_count(f"{ln.get('name') or ''} {ln.get('text') or ''}") > 0
        pieces = dict(c["parts"] or {ln["key"]: c["n"]})
        for k, n in (c.get("also") or {}).items():
            pieces[k] = pieces.get(k, 0) + n
        one = -1 if c["parts"] or len(pieces) > 1 else round(abs(cents) / c["n"])   # of several on one line nobody knows what one costs
        for key, n in pieces.items():
            if cents < 0 or (not cents and qty < 0):
                (back if qty < 0 else maybe).append((i, key, n, one))
                continue
            if not cents and key not in elsewhere:
                if c["said"] and abs(qty - 1) < 1e-4 and key not in sold \
                        and not EXTRA.search(f"{ln.get('name') or ''} {ln.get('text') or ''}"):
                    heads.setdefault(key, []).append((i, n, said_so and free))
                    continue
                if not said_so or not free:
                    continue
            out[i][key] = float(n)
            sold.setdefault(key, []).append((i, n, cents, c["said"] or abs(qty - 1) > 1e-4))
            if one > 0:
                prices.setdefault(key, set()).add(one)
    for key, i in hints.items():
        rows = sold.get(key, [])
        if any(x[2] > 0 for x in rows) and key not in heads and not any(x[3] for x in rows):
            look.add(i)                                  # "17 lamps, installed" above one priced line: one, or 17?
    for key, hs in heads.items():
        rows = sold.get(key, [])
        n = sum(x[1] for x in rows)
        if len(hs) == 1 and rows and all(x[2] > 0 for x in rows) and hs[0][1] > n - 1e-4:
            # the heading of these very lines: where they say how many themselves, that was sold; where none does, it says it
            if not any(x[3] for x in rows):
                out[rows[0][0]][key] += hs[0][1] - n
                prices.setdefault(key, set()).add(round(sum(x[2] for x in rows) / hs[0][1]))
            elif hs[0][1] > n + 1e-4:
                look.add(hs[0][0])
        else:
            for i, free, says in hs:
                if says:
                    out[i][key] = float(free)
    left = {}
    for d in out:
        for key, n in (d or {}).items():
            left[key] = left.get(key, 0.0) + n
    # one cent of room: a price of one piece can be a rounded third of a line
    for i, key, n, one in back + [m for m in maybe if prices.get(m[1], set()) & {m[3] - 1, m[3], m[3] + 1}]:
        less = min(n, left.get(key, 0.0))
        left[key] = left.get(key, 0.0) - less
        out[i][key] = -less if less else 0.0
    return out, look


def _waiting_text(invoices, show=20):
    """The import log's line about the lines that wait for a person: how many, and on which invoices."""
    n, nos = len(invoices), list(dict.fromkeys(invoices))
    return (f"{n} line{'' if n == 1 else 's'} count{'s' if n == 1 else ''} no units until a person looks: the words can be read two "
            f"ways, or list something the pack does not know. Word {'it' if n == 1 else 'them'} so that {'it says' if n == 1 else 'they say'} "
            f"one number, or set the quantity. Invoice{'' if len(nos) == 1 else 's'} {', '.join(nos[:show])}"
            + (f" and {len(nos) - show} more" if len(nos) > show else "") + ".")


def _clean_text(text, limit=120):
    """The line's text with anything that could be personal taken out (numbers of 5+ digits, email and web
    addresses, phone-like runs)."""
    t = re.sub(r"\S+@\S+|https?://\S+|www\.\S+", " ", str(text or ""))
    t = re.sub(r"\+?\d[\d\s().-]{6,}\d", " ", t)
    t = re.sub(r"\d{5,}", " ", t)
    return " ".join(t.split())[:limit]


# ---------------------------------------------------------------- the people and places in the pack
def _parties(pack_dir):
    p = Path(pack_dir) / "parties.yml" if pack_dir else None
    raw = yaml.safe_load(p.read_text(encoding="utf-8")) if p and p.is_file() else {}
    ch = (raw or {}).get("charts") or {}
    people = [str(x) for x in ch.get("salespeople") or []]
    names_ = {}
    for ini, words in (ch.get("salesperson_names") or {}).items():
        for w in (words if isinstance(words, list) else [words]):
            names_[str(w).casefold()] = str(ini)
    return people, names_, str(ch.get("not_recorded") or "(not recorded)")


def _territories(pack_dir):
    p = Path(pack_dir) / "territories.yml" if pack_dir else None
    raw = yaml.safe_load(p.read_text(encoding="utf-8")) if p and p.is_file() else {}
    ch = (raw or {}).get("charts") or {}
    canon = {}
    for a in ch.get("areas") or []:
        canon[str(a).casefold()] = str(a)
    for a, vs in (ch.get("aliases") or {}).items():
        for v in vs or []:
            canon[str(v).casefold()] = str(a)
    return canon


def _salesperson(raw, people, by_name, none):
    v = str(raw or "").strip()
    if not v:
        return none
    if v in people:
        return v
    first = v.split()[0].casefold()
    return by_name.get(v.casefold()) or by_name.get(first) or none


# ---------------------------------------------------------------- build
def build(import_dir, customer_list=None, key=None, territory_index=None, place_index=None, pack_dir=None,
          part_tables=None, billing_csv=None):
    """(tables, meta) from the import folder: the clean-table contract (store.REQUIRED). `part_tables`, when given, is
    handed each customer's (code name, jobs, point) while the points are still in memory and gives back the counts the
    hub's parts keep (parts.import_tables). `billing_csv` is the hub's setting of that name: how the exports write
    amounts and dates where a file does not say (csv_formats.settle())."""
    from .. import accounts as acct
    if key is None:
        key = analytics_key()
    key = key if isinstance(key, (bytes, bytearray)) else str(key).encode()
    pack_dir = pack_dir or names.pack_dir()
    cls = Classifier(_catalog(pack_dir))
    people, by_name, none = _parties(pack_dir)
    towns = _territories(pack_dir)
    log = []
    rows = read_rows(import_dir, {"_words": SCAN_COLUMNS["_text"]}, billing_csv, log)

    # who each invoice is for: a code name from the first of email, phone, name and ZIP
    def who(r):
        return _code(key, "c", _ident(r))

    def home(r):
        st = re.sub(r"\s+", " ", str(r["street"]).casefold()).strip()
        return _code(key, "h", f"{st}|{str(r['zip'])[:5]}") if st else None

    match_accounts = acct.matchers(acct.config_path(), key)
    lines, invoices, cust_rows, to_count, said_on, lines_of = [], {}, {}, {}, {}, {}
    for r in rows.to_dict("records"):
        inv = str(r["invoice_no"]).strip()
        issued = r["_issued"]
        status = str(r["status"] or "").strip().casefold() or "sent"
        ck = who(r)
        hk = home(r) or ck
        area = towns.get(str(r["town"]).casefold().strip(), "")
        rep = _salesperson(r["salesperson"], people, by_name, none)
        product, counts, mentioned, action, tags, work = cls.line(r["description"])
        cents, qty = r["_cents"], r["_qty"]
        said = list(dict.fromkeys(r["_words"]))
        if product == cls.other and work and len(said) > 1:   # "Labor", and under it "3 garden lamps": the text says what it is
            product, counts, mentioned = cls.product(" ".join(said))
        if status in VOID or qty == 0:                   # an option left at quantity 0 is no job of its product
            work = False
        if cls.on_job:
            lines_of.setdefault(inv, []).append(len(lines))
            if _speaks(qty, cents, work):
                said_on.setdefault(inv, []).append(" ".join(said))
        if product in cls.items and work and qty is not None and cents is not None:
            to_count.setdefault(inv, []).append((len(lines), {"key": product, "qty": qty, "cents": cents, "name": said[0]
                                                              if said else "", "text": "\n".join(said[1:])}))
        lines.append({
            "line_id": f"{inv}-{len(lines) + 1}", "invoice_no": inv, "customer_key": ck, "issued": issued,
            "status": status, "description_clean": _clean_text(r["description"]), "family": product,
            "action": action, "families_mentioned": "; ".join(mentioned), "tags": "; ".join(tags),
            "inferred": "", "work": bool(work and cents is not None), "qty": qty,
            "units": qty if counts and qty is not None else None,
            "est_units": qty if counts and qty is not None else None, "est_basis": "",
            "line_cents": cents, "rate_cents": r["_rate"], "salesperson": rep, "area": area, "look": 0,
        })
        if inv not in invoices:
            invoices[inv] = {"invoice_no": inv, "customer_key": ck, "household_key": hk, "issued": issued,
                             "status": status, "lead_source": str(r["lead_source"] or "").strip(),
                             "salesperson": rep, "area": area}
        c = cust_rows.setdefault(ck, {"customer_key": ck, "household_key": hk,
                                      "is_business": bool(str(r["business"]).strip())
                                      or bool(BUSINESS_WORDS.search(str(r["customer"]))),
                                      "jobs": set(), "zip5": _zip5(r["zip"]),
                                      "account_key": None, "_street": str(r["street"]).strip()})
        if work and cents and status not in DRAFT:       # a job is an invoice that was sent
            c["jobs"].add(inv)
        if c["is_business"] and c["account_key"] is None:
            c["account_key"] = match_accounts.get(acct.norm(r["business"] or r["customer"]))

    job_text = {inv: "\n".join(texts) for inv, texts in said_on.items()}
    for inv, text in job_text.items():                   # a product that is another one on this job
        other = cls.other_on_this_job(text)
        for at in lines_of[inv] if other else ():
            ln = lines[at]
            ln["families_mentioned"] = "; ".join(dict.fromkeys(other.get(k, k) for k in ln["families_mentioned"].split("; ")))
            if ln["family"] in other:
                ln["family"] = other[ln["family"]]
                ln["units"] = ln["est_units"] = ln["qty"] if ln["family"] in cls.counted else None

    also, waiting = [], []
    for inv, asked in to_count.items():
        named, careful = [], cls.goods.applies("" if pd.isna(invoices[inv]["issued"]) else invoices[inv]["issued"].strftime("%Y-%m"))
        units, look = count_units([ln for _, ln in asked], cls, job_text.get(inv, "") if cls.on_job else None, careful, named)
        for i, ((at, ln), got) in enumerate(zip(asked, units)):
            if careful and named[i] and named[i] != lines[at]["family"]:     # read with care the line is another product
                lines[at]["family"] = named[i]
                lines[at]["units"] = lines[at]["est_units"] = lines[at]["qty"] if named[i] in cls.counted else None
            ln = {**ln, "key": lines[at]["family"]}
            if ln["key"] in cls.counted:                 # a line a person has to look at has no count: blank, never 0
                lines[at]["units"] = lines[at]["est_units"] = got.get(ln["key"], 0.0) if got else None
            also += [{"line_id": lines[at]["line_id"], "family": k, "est_units": n if k in cls.counted else None,
                      "est_cents": 0, "stated": 1} for k, n in got.items() if k != ln["key"]]
            if i in look and (ln["key"] in cls.counted or len(cls.counted & set(lines[at]["families_mentioned"].split("; ")))):
                lines[at]["look"] = 1
                waiting.append(inv)
    if waiting:
        log.append({"file": "invoice lines", "what": "count", "text": _waiting_text(waiting)})

    placed = {"customers": 0, "in_community": 0, "in_district": 0, "with_street": 0}
    customers, points = [], []
    for c in cust_rows.values():
        street = c.pop("_street")
        c["jobs"] = len(c["jobs"])
        at = None
        c["community"], c["district"] = "", ""
        c["tax_area"], c["tax_rate"], c["coast_mi"] = None, None, None
        if street and c["zip5"]:
            placed["with_street"] += 1
            if territory_index is not None:
                communities, district = territory_index.match(street, c["zip5"])
                c["community"], c["district"] = "; ".join(communities), district or ""
                placed["in_community"] += bool(communities)
                placed["in_district"] += bool(district)
            if place_index is not None:
                try:
                    at = place_index.locate(street, c["zip5"])
                    d = place_index.describe([at])[0] if at is not None else None
                except Exception:
                    d = None
                if d:
                    c["tax_area"], c["tax_rate"], c["coast_mi"] = d.get("tax_area"), d.get("tax_rate"), d.get("coast_mi")
                    placed["customers"] += 1
        customers.append(c)
        points.append((c["customer_key"], c["jobs"], at))

    line_cols = ["line_id", "invoice_no", "customer_key", "issued", "status", "description_clean", "family",
                 "action", "families_mentioned", "tags", "inferred", "work", "qty", "units", "est_units",
                 "est_basis", "line_cents", "rate_cents", "salesperson", "area", "look"]
    tables = {
        "lines_clean": pd.DataFrame(lines, columns=line_cols),
        "invoices_clean": pd.DataFrame(list(invoices.values()),
                                       columns=["invoice_no", "customer_key", "household_key", "issued", "status",
                                                "lead_source", "salesperson", "area"]),
        "customers_clean": pd.DataFrame(customers,
                                        columns=["customer_key", "household_key", "is_business", "jobs", "zip5",
                                                 "account_key", "community", "district", "tax_area",
                                                 "tax_rate", "coast_mi"]),
        # a line that lists several products with a number each: the ones beside its own (compute.allocate())
        "lot_components_clean": pd.DataFrame(also, columns=["line_id", "family", "est_units", "est_cents", "stated"]),
        "import_log_clean": pd.DataFrame(log, columns=["file", "what", "text"]),
    }
    issued = tables["lines_clean"]["issued"].dropna()
    meta = {
        "adapter": ADAPTER_NAME,
        "fingerprint": source_fingerprint(import_dir, customer_list),
        "data_as_of": issued.max().strftime("%Y-%m-%d") if len(issued) else None,
        "files": len(_files(import_dir)),
        "territories": {"in_community": placed["in_community"], "in_district": placed["in_district"],
                        "with_street": placed["with_street"]},
        "places": {"placed": placed["customers"]},
        "import_notes": [f"{n['file']}: {n['text']}" for n in log],
    }
    if part_tables is not None:
        more, said = part_tables(points)
        tables.update({k: v for k, v in more.items() if k not in tables})
        if said:
            meta["parts"] = said
    return tables, meta


# ---------------------------------------------------------------- the gate-code scan
def gate_sources(import_dir, customer_list=None, place_index=None, pack_dir=None, billing_csv=None):
    """What gates.scan reads: the customers, each placed as build() places them (the first address an invoice of theirs
    carries), and every invoice's own words (the shape is described in gates.py). Identities are in it, in memory
    only: the scan takes the passages near a code word on a private street, seals them and drops the rest."""
    rows = read_rows(import_dir, SCAN_COLUMNS, billing_csv)
    customers, invoices, row_of, inv_of = [], [], {}, {}
    for r in rows.to_dict("records"):
        who = _ident(r)
        if who not in row_of:
            row_of[who] = len(customers)
            customers.append({"name": str(r["customer"]).strip(), "organization": str(r["business"]).strip(),
                              "zip": _zip5(r["zip"]), "town": str(r["town"]).strip(), "notes": [], "point": None,
                              "_street": str(r["street"]).strip()})
        c = customers[row_of[who]]
        c["notes"] += [t for t in r["_customer_notes"] if t not in c["notes"]]
        no = str(r["invoice_no"]).strip()
        if no not in inv_of:
            issued = r["_issued"]
            inv_of[no] = {"customer": row_of[who], "date": "" if pd.isna(issued) else issued.strftime("%Y-%m-%d"),
                          "site": [], "lines": [], "notes": [], "billed_to": str(r["street"]).strip(),
                          "void": str(r["status"] or "").strip().casefold() in VOID}
            invoices.append(inv_of[no])
        inv = inv_of[no]
        line = " - ".join(dict.fromkeys(r["_text"]))
        if line:
            inv["lines"].append(line)
        for name in ("site", "notes"):
            inv[name] += [t for t in r["_" + name] if t not in inv[name]]
    for c in customers:
        street = c.pop("_street")
        if place_index is not None and street and c["zip"]:
            try:
                c["point"] = place_index.locate(street, c["zip"])
            except Exception:                        # noqa: BLE001 -- as in build(): not placed
                c["point"] = None
    return {"customers": customers, "invoices": invoices}


def suggest_accounts(import_dir, customer_list=None, min_jobs=1, limit=0):
    """(items, n): the business customers in the exports, most jobs first, for a starting accounts list."""
    from .. import accounts as acct
    rows = read_rows(import_dir)
    jobs = {}
    for r in rows.to_dict("records"):
        name = str(r["business"] or "").strip() or (str(r["customer"]).strip()
                                                    if BUSINESS_WORDS.search(str(r["customer"])) else "")
        if not name:
            continue
        k = acct.norm(name)
        e = jobs.setdefault(k, {"name": name, "other_spellings": set(), "jobs": set()})
        if name != e["name"]:
            e["other_spellings"].add(name)
        e["jobs"].add(str(r["invoice_no"]))
    items = [{"name": e["name"], "other_spellings": sorted(e["other_spellings"]), "jobs_when_listed": len(e["jobs"])}
             for e in jobs.values() if len(e["jobs"]) >= max(1, int(min_jobs or 1))]
    items.sort(key=lambda x: (-x["jobs_when_listed"], x["name"].casefold()))
    n = len(items)
    return (items[:limit] if limit else items), n
