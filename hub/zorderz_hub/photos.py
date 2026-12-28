"""Photos of handwritten measurements, read on this computer for the website's Prep app (part "photos", op photo_read).

One request, one read: {kind, images, areas, context, seconds}.
    kind      "order": a handwritten list of pieces, a count and a size under a heading;
              "run": a measurement sheet of one long run divided into panels
    images    one to three pictures as data: URLs (JPEG, PNG or WebP), already shrunk by the website
    areas     order only: the headings the business writes such lists under, in lower case; none, and every row says "other"
    context   run only: run_height_in, run_length_in, hint
    seconds   how long the website can still wait

The pictures go to the local model with a fixed answer shape. What goes back is NUMBERS AND SET CHOICES only (check()):
    order  {names_a_customer, rows: [{area, area_text, qty, width, height, cut_mark, uncertain, read_as}], notes: [...]}
    run    {transcription, panels: [{h, w, qty, label, uncertain}]}
A page can show a customer's name, address or phone. The model is told to put a title nowhere but in label_seen, and
that field, its transcription and every heading it copied are dropped here; read_as and the run's transcription are
written from the numbers; and a note on the page sends back no words at all (masking them misses a name in lower case, a
street without a street word or a short phone number): one that asks for a piece keeps its count and size, any other
note goes.

Before the model's own words are dropped, its numbers are held against them: a row or a panel whose count or size is not in
the line the model copied off the page goes back uncertain, and Prep asks a person about it. A number the model could not
read is null and keeps its place, because a gap in a run would move every panel after it.

No picture is kept. Nothing is written to disk or cached, and the audit line holds the op, the user, the kind, how many
pictures, their size and the time, never what was on them. A question typed in Charts goes first.
"""
import base64
import binascii
import re
import time

from . import reading
from .parts import OpError, Part
from .reading import Refused, number, plain

DEFAULTS = {"mode": "off", "model": "", "seconds": 45, "slot_seconds": 5, "wait_for_charts": 4, "per_minute": 6,
            "max_images": 3, "max_image_bytes": 2 * 1024 * 1024, "max_tokens": 1500}
KINDS = ("order", "run")
OTHER = "other"
AREAS_MOST, AREA_LEN = 20, 40
MAGIC = {"image/jpeg": b"\xff\xd8\xff", "image/png": b"\x89PNG\r\n\x1a\n", "image/webp": b"RIFF"}
DATA_URL = re.compile(r"^data:(image/(?:jpeg|jpg|png|webp));base64,")
MIN_READ_SECONDS = 8           # less than this left for the model, and it is not asked
MAX_ROWS, MAX_NOTES, MAX_PANELS = 60, 10, 120
MAX_IN = 1200                  # no piece or panel is longer than 100 feet: anything bigger is a misread
MAX_QTY = 999
NOTE_WORDS = "the piece a note on the page asks for"

ORDER_SYSTEM = """You read a photo of a HANDWRITTEN ORDER for pieces to be cut, written by someone at {TRADE}.
The page lists the pieces: usually a heading for where they go{HEADINGS}, then lines of a COUNT and a SIZE, such as a
circled 12 followed by 12" x 24".

RULES
- Copy every number exactly as written. Never work out, round, swap or guess a number.
- The count is the number written first on a line, often circled. The size is WIDTH x HEIGHT in inches, in the
  order written. A size written with no inch marks (12 x 24) is still inches.
- A line belongs to the nearest heading above it.
- A check mark (a tick) beside a line means that line is ALREADY CUT. Say so in cut_mark. No tick: false.
- A note in words that asks for a piece ("1 tall shelf for ...") goes in notes, with asks_for_a_piece true and
  its count. If no size is written for it, leave its width and height out. Never make one up.
- If you cannot read a count or a size for sure, give what you read in read_as and set uncertain true. Leave a
  number out rather than guess it.
- A name, an address or a phone number on the page: do not copy it anywhere except label_seen (the title at the
  top, as written). Set names_a_customer true when the page shows a person's name, an address or a phone.

OUTPUT: JSON only, no other words, in this shape:
{"label_seen": "", "names_a_customer": false,
 "rows": [{"area": "{AREAS}", "area_text": "heading as written",
   "qty": 12, "width": 12, "height": 24, "cut_mark": true, "read_as": "(12) 12 x 24 with a tick", "uncertain": false}],
 "notes": [{"text": "the note as written", "asks_for_a_piece": true, "qty": 1, "width": null, "height": null}],
 "transcription": "the page, line by line, with no name, address or phone"}"""

RUN_SYSTEM = """You read a HANDWRITTEN measurement sheet for one long run, written by a worker at {TRADE}, and turn it into cut panels.

Vocabulary: a "run" is one long line of pieces side by side, divided into parts, called PANELS here whatever the page calls them. Each panel has a HEIGHT (usually ONE value for the whole run) and a LENGTH (along the run). All numbers are INCHES unless a foot mark (') is clearly written, in which case convert to inches.

Do TWO things, in order:
1. TRANSCRIBE the page faithfully into a short plain-text block: exactly what is written, top to bottom, including crossed-out or messy parts. Do not fix or interpret numbers here.
2. EXTRACT the panels as measurements, in the ORDER they are written (that is the order along the run: never re-sort).

Extraction rules:
- If one height is written for the whole run (e.g. "12 tall" at the top), apply it to every panel.
- "24" on its own = one panel 24 inches long at the run height. "12 x 24" = 12 tall by 24 long. "24 x3" or "24 (3)" = three panels 24 inches long.
- Ignore totals, sums, customer names, dates, prices, and arrows.
- Never guess a number. One you cannot read is null, and its panel stays in its place with uncertain true.

Output STRICT JSON ONLY, no prose, no code fence, in exactly this shape:
{"transcription":"<verbatim text of the page>","panels":[{"h":<height in inches>,"w":<length in inches>,"qty":<count>,"label":"<optional short note or empty string>","uncertain":<true or false>}]}"""

NUM = {"type": ["number", "null"]}


def _object(name, properties):
    return {"name": name, "strict": True, "schema": _shape(properties)}


def _shape(properties):
    return {"type": "object", "additionalProperties": False, "properties": properties, "required": list(properties)}


def order_schema(areas):
    """The order's answer shape; a row's area is one of the headings sent, or other."""
    return _object("order_photo", {
        "label_seen": {"type": "string"}, "names_a_customer": {"type": "boolean"},
        "rows": {"type": "array", "items": _shape({
            "area": {"type": "string", "enum": list(areas) + [OTHER]}, "area_text": {"type": "string"}, "qty": NUM,
            "width": NUM, "height": NUM, "cut_mark": {"type": "boolean"}, "read_as": {"type": "string"},
            "uncertain": {"type": "boolean"}})},
        "notes": {"type": "array", "items": _shape({
            "text": {"type": "string"}, "asks_for_a_piece": {"type": "boolean"}, "qty": NUM, "width": NUM,
            "height": NUM})},
        "transcription": {"type": "string"}})


RUN_SCHEMA = _object("run_photo", {
    "transcription": {"type": "string"},
    "panels": {"type": "array", "items": _shape({"h": NUM, "w": NUM, "qty": NUM, "label": {"type": "string"},
                                                 "uncertain": {"type": "boolean"}})}})


def settings(cfg):
    return reading.settings(cfg, "photos", DEFAULTS)


# ---------------------------------------------------------------- the request
def clean_images(raw, s):
    """The pictures as data: URLs, each checked to be the picture its header says; Refused(bad | too_big)."""
    if not isinstance(raw, list) or not raw or len(raw) > int(s["max_images"]):
        raise Refused("bad")
    out = []
    for u in raw:
        m = DATA_URL.match(u[:40]) if isinstance(u, str) else None
        if not m:
            raise Refused("bad")
        mime = "image/jpeg" if m.group(1) == "image/jpg" else m.group(1)
        b64 = u[m.end():]
        if len(b64) > int(s["max_image_bytes"]) * 4 // 3 + 8:
            raise Refused("too_big")
        try:
            data = base64.b64decode(b64, validate=True)
        except (binascii.Error, ValueError):
            raise Refused("bad") from None
        if len(data) > int(s["max_image_bytes"]):
            raise Refused("too_big")
        if not data.startswith(MAGIC[mime]) or (mime == "image/webp" and data[8:12] != b"WEBP"):
            raise Refused("bad")
        out.append("data:%s;base64,%s" % (mime, b64))
    return out


def clean_areas(raw):
    """The business's headings: short lower-case words, each once; what is not one is left out."""
    out = []
    for a in raw if isinstance(raw, list) else ():
        a = " ".join(a.split()).casefold() if isinstance(a, str) else ""
        if a and a != OTHER and len(a) <= AREA_LEN and not re.search(r'[\x00-\x1f\x7f"\\{}<>|]', a) and a not in out:
            out.append(a)
    return out[:AREAS_MOST]


def clean_request(body):
    """{kind, images (as sent), areas, height, length, hint, seconds}; Refused(bad)."""
    if body.get("kind") not in KINDS:
        raise Refused("bad")
    ctx = body.get("context") if isinstance(body.get("context"), dict) else {}
    hint = ctx.get("hint") if isinstance(ctx.get("hint"), str) else ""
    return {"kind": body["kind"], "images": body.get("images"), "areas": clean_areas(body.get("areas")),
            "height": number(ctx.get("run_height_in"), MAX_IN), "length": number(ctx.get("run_length_in"), 100000),
            "hint": hint.strip()[:500], "seconds": reading.seconds_of(body.get("seconds"))}


def system_text(r, pack=None):
    if r["kind"] == "run":
        return RUN_SYSTEM.replace("{TRADE}", reading.trade(pack))
    headings = " (%s)" % ", ".join(r["areas"]) if r["areas"] else ""
    return ORDER_SYSTEM.replace("{HEADINGS}", headings).replace("{AREAS}", "|".join(r["areas"] + [OTHER])).replace(
        "{TRADE}", reading.trade(pack))


def user_text(r):
    if r["kind"] == "order":
        return "Here is a photo of a handwritten order. Output the JSON only."
    t = "Here is the handwritten measurement sheet for one run."
    if r["height"]:
        t += ' The run height is about %s": use it for every panel unless the page clearly says otherwise.' % plain(r["height"])
    if r["length"]:
        t += ' The quoted run length is about %s".' % plain(r["length"])
    if r["hint"]:
        t += "\nThe worker also typed: " + r["hint"]
    return t + "\nTranscribe the page, then extract the panels. Output the JSON only."


# ---------------------------------------------------------------- the answer
FRACTIONS = str.maketrans({"¼": " 1/4", "½": " 1/2", "¾": " 3/4", "⅛": " 1/8", "⅜": " 3/8", "⅝": " 5/8", "⅞": " 7/8",
                           "⅓": " 1/3", "⅔": " 2/3", "⁄": "/"})
WRITTEN = re.compile(r"(?:(\d{1,4})[ \-]+)?(?<![\d.])(\d{1,2})/(\d{1,2})(?![\d.])|(\d+(?:\.\d+)?)")


def written(text):
    """The numbers in what the model copied off the page, in order: "(12) 6 1/2 x 18.5" is 12, 6.5, 18.5."""
    out = []
    for whole, top, under, n in WRITTEN.findall(text.translate(FRACTIONS) if isinstance(text, str) else ""):
        if n:
            out.append(round(float(n), 2))
        elif 0 < int(top) < int(under):
            out.append(round(int(whole or 0) + int(top) / int(under), 2))
    return out


def _at(seen, n):
    """Where a number stands among those written down; -1 when it does not."""
    return next((i for i, x in enumerate(seen) if n is not None and abs(x - n) < 0.011), -1)


def _says(text, qty, w, h):
    """Does the line the model copied hold this count and this size, the width before the height?"""
    seen = written(text)
    for i in range(len(seen)):
        rest = seen[:i] + seen[i + 1:]                     # the count is one number and the size two others
        at = _at(rest, w)
        if _at(seen[i:i + 1], qty) == 0 and at >= 0 and _at(rest[at + 1:], h) >= 0:
            return True
    return False


def _order(j, areas):
    rows = []
    for r in j.get("rows") if isinstance(j.get("rows"), list) else ():
        if not isinstance(r, dict) or len(rows) >= MAX_ROWS:
            continue
        area = str(r.get("area") or "").strip().casefold()
        q, w, h = number(r.get("qty"), MAX_QTY), number(r.get("width"), MAX_IN), number(r.get("height"), MAX_IN)
        if q is None and w is None and h is None:
            continue
        cut = r.get("cut_mark") is True
        said = "(%s) %s x %s" % tuple(plain(x) if x else "?" for x in (q, w, h))
        rows.append({"area": area if area in areas else OTHER, "area_text": "", "qty": q, "width": w, "height": h,
                     "cut_mark": cut, "uncertain": r.get("uncertain") is True or not _says(r.get("read_as"), q, w, h),
                     "read_as": said + (" with a tick" if cut else "")})
    notes = []
    for n in j.get("notes") if isinstance(j.get("notes"), list) else ():
        if isinstance(n, dict) and n.get("asks_for_a_piece") is True and len(notes) < MAX_NOTES:
            notes.append({"text": NOTE_WORDS, "asks_for_a_piece": True, "qty": number(n.get("qty"), MAX_QTY),
                          "width": number(n.get("width"), MAX_IN), "height": number(n.get("height"), MAX_IN)})
    if not rows and not notes:
        return None
    return {"names_a_customer": j.get("names_a_customer") is True, "rows": rows, "notes": notes}


def _run(j):
    panels = []
    seen = written(j.get("transcription"))
    for p in j.get("panels") if isinstance(j.get("panels"), list) else ():
        if not isinstance(p, dict) or len(panels) >= MAX_PANELS:
            continue
        h, w, unsure = number(p.get("h"), MAX_IN), number(p.get("w"), MAX_IN), p.get("uncertain") is True
        if h is None and w is None and not unsure:
            continue
        q = number(p.get("qty"), MAX_QTY)
        qty = int(q) if q and q >= 1 else 1
        there = all(_at(seen, n) >= 0 for n in (h, w) + ((qty,) if qty > 1 else ()))
        panels.append({"h": h, "w": w, "qty": qty, "label": "", "uncertain": unsure or not there})
    if not any(p["h"] and p["w"] for p in panels):
        return None
    said = ["%s x %s%s" % (plain(p["h"]) if p["h"] else "?", plain(p["w"]) if p["w"] else "?",
                           " x%d" % p["qty"] if p["qty"] > 1 else "") for p in panels]
    return {"transcription": "Read on the hub computer (height x length, inches): " + "; ".join(said), "panels": panels}


def check(reply, kind, areas=()):
    """The model's answer made safe for the website: numbers and set choices only; None when nothing in it is usable."""
    j = reply if isinstance(reply, dict) else reading.json_object(reply)
    if j is None:
        return None
    return _order(j, areas) if kind == "order" else _run(j)


class Reader:
    """One read at a time in the model, whichever of the photos or the free text (pv_scrub.py) asks."""

    def __init__(self, cfg, lm, pack=None, slot=None):
        self.lm, self.pack = lm, pack
        self.s = settings(cfg)
        self.slot = slot if slot is not None else reading.MODEL_SLOT

    def status(self):
        return {"mode": self.s["mode"], "model": reading.model_of(self.s, self.lm) or None}

    def read(self, body):
        """{kind, ..., + images, bytes, ms for the audit line}; Refused(off | bad | too_big | busy | time | model)."""
        if self.s["mode"] != "on":
            raise Refused("off")
        r = clean_request(body)
        images = clean_images(r["images"], self.s)
        model = reading.model_of(self.s, self.lm)
        if not model:
            raise Refused("model")
        # One deadline for the whole read (the wait for the slot, for a Charts question and the model), so the hub never
        # answers after the website has stopped waiting: a hub that is silent for that long is taken for one asleep, and
        # is left alone for everybody.
        budget = min(float(self.s["seconds"]), r["seconds"] or 1e9)
        deadline = time.time() + budget
        if budget < MIN_READ_SECONDS:
            raise Refused("time")
        wait = min(float(self.s["slot_seconds"]), deadline - time.time() - MIN_READ_SECONDS)
        if not self.slot.acquire(timeout=max(0.0, wait)):
            raise Refused("busy")
        try:
            reading.stand_back(self.lm, float(self.s["wait_for_charts"]), deadline - MIN_READ_SECONDS)
            left = deadline - time.time()
            if left < MIN_READ_SECONDS - 0.5:
                raise Refused("time")
            started = time.time()
            content = [{"type": "text", "text": user_text(r)}]
            content += [{"type": "image_url", "image_url": {"url": u}} for u in images]
            sampling = dict(temperature=0.1, top_p=0.8, top_k=20, min_p=0.0, presence_penalty=0.0, repeat_penalty=1.0,
                            max_tokens=int(self.s["max_tokens"]), seed=7, reasoning="off")
            try:
                got = self.lm.chat_full(model, system_text(r, self.pack), content, sampling, timeout=left, tool_calls=True,
                                        schema=order_schema(r["areas"]) if r["kind"] == "order" else RUN_SCHEMA)
            except Exception:                              # noqa: BLE001 -- whatever kept the model from answering
                raise Refused("model") from None
            out = check((got or {}).get("text", ""), r["kind"], r["areas"])
            if out is None:
                raise Refused("model")
            return {"kind": r["kind"], **out, "images": len(images), "bytes": sum(len(u) for u in images),
                    "ms": int((time.time() - started) * 1000)}
        finally:
            self.slot.release()


# ---------------------------------------------------------------- the part
CODES = {"off": "photos_off", "too_big": "photo_too_big", "busy": "photos_busy", "time": "photos_time",
         "model": "photos_model"}


def _reader(hub):
    return hub.once("photos", lambda: Reader(hub.cfg, hub.lm, hub.pack))


def health(hub):
    return {"photos": _reader(hub).status()}


def op_photo_read(hub, body, audit):
    if not hub.allow("photos", body.get("user"), settings(hub.cfg)["per_minute"]):
        raise OpError("rate_limited")
    if body.get("kind") in KINDS:
        audit["kind"] = body["kind"]
    try:
        out = _reader(hub).read(body)
    except Refused as e:
        # a photo that cannot be read is that photo's own fault (photo_bad), never "bad_request": the website takes that
        # to mean a hub without photo_read, and rests asking for every photo
        raise OpError(CODES.get(str(e), "photo_bad")) from None
    audit.update(images=out.pop("images", 0), bytes=out.pop("bytes", 0), model_ms=out.pop("ms", 0))
    return out


def body_bytes(cfg):
    s = settings(cfg)
    return {"photo_read": reading.sealed_bytes(s["max_images"] * s["max_image_bytes"])}


PART = Part(
    name="photos", caller="app:zprep", flag="photos_only", ops={"photo_read": op_photo_read}, health=health,
    messages={
        "photo_bad": "That photo could not be read.",
        "photo_too_big": "That photo is too big for the hub computer.",
        "photos_off": "Reading photos is turned off on the hub computer.",
        "photos_busy": "The hub computer is reading another photo. Try again in a moment.",
        "photos_time": "There was not enough time left for the hub computer to read the photo.",
        "photos_model": "The hub computer's model did not read the photo.",
    },
    body_bytes=body_bytes, config=DEFAULTS,
)
