"""The second reader of Privacy View, on this computer (part "pv_scrub", op pv_scrub).

An account in Privacy View is sent codes in place of names, streets and phone numbers. The website's own rules do that
first, for everything they know. What can slip past them is free text: a name nobody listed, written in lower case, or a
short phone number ("1 long piece for ... at 111 ..., call 555-0199"). Such texts may be sent here, already coded, before
the account is shown them.

{texts: [...], seconds} goes in; the local model lists the names, streets, phones, emails and gate codes in each text;
and only what is FOUND, exactly, in the text that was sent comes back, as places: [[start, end, kind], ...] per text, in
characters. No words, no text, no guesses. So the website can only HIDE more with an answer; a model that answers with
words of its own changes nothing, because they are in no text and make no place. A text the model left out, or an answer
that is not what was asked for, is no answer at all, and the website hides the texts.

Nothing is kept: no file, no cache; the audit line holds how many texts, their length, how many places and the time,
never a text or a place. A question typed in Charts goes first.
"""
import json
import re
import time

from . import reading
from .parts import OpError, Part
from .reading import Refused

# max_chars: a batch stays well under the 64 KB a sealed request may be (UTF-8 in JSON, then the envelope's base64)
DEFAULTS = {"mode": "off", "model": "", "seconds": 20, "slot_seconds": 3, "wait_for_charts": 3, "per_minute": 30,
            "max_texts": 40, "max_chars_each": 2000, "max_chars": 10000, "max_tokens": 900}
MIN_READ_SECONDS = 4
KINDS = ("name", "street", "phone", "email", "code")
MIN_FOUND = 3          # a place shorter than this is not hidden: it would hide every "a" and "Mr"
COVER_ALL = 0.6        # a text whose places cover more than this much of it is hidden whole
PRODUCTS_SAID = 12     # how many of the business's product names the model is told are ordinary words

SYSTEM = (
    "You find personal details in short texts from the app of {TRADE}, so they can be hidden before an assistant reads "
    "them. In each text, list EVERY exact piece that is: a person's name (first, last, nickname, initials with a surname; "
    "in ANY case, even all lower case or misspelt), a customer's or a company's name, a street address or a house number "
    "with its street, a phone number (any length), an e-mail address, or a gate or door code. Copy each piece EXACTLY as "
    "it is written in the text, letter for letter. Do not list sizes, counts, colors, product or trade words{PRODUCTS}, "
    "dates, towns, or ordinary words. If a text has none, give it an empty list. Answer only with the JSON asked for.")

SCHEMA = {"name": "pv_scrub", "strict": True, "schema": {
    "type": "object", "additionalProperties": False,
    "properties": {"items": {"type": "array", "items": {
        "type": "object", "additionalProperties": False,
        "properties": {"i": {"type": "integer"},
                       "found": {"type": "array", "items": {
                           "type": "object", "additionalProperties": False,
                           "properties": {"text": {"type": "string"}, "kind": {"type": "string", "enum": list(KINDS)}},
                           "required": ["text", "kind"]}}},
        "required": ["i", "found"]}}},
    "required": ["items"]}}


def settings(cfg):
    return reading.settings(cfg, "pv_scrub", DEFAULTS)


def system_text(pack=None):
    """The instructions, with the business's trade and a few of its product names (both from the hub's pack)."""
    products = [" ".join(str(p).split()) for p in (getattr(pack, "products", None) or [])][:PRODUCTS_SAID]
    said = " (%s)" % ", ".join(p for p in products if p) if any(products) else ""
    return SYSTEM.replace("{PRODUCTS}", said).replace("{TRADE}", reading.trade(pack))


def clean_request(body, s):
    """The texts as sent, checked: strings only, within the limits. Refused(bad | too_big)."""
    texts = body.get("texts")
    if not isinstance(texts, list) or not texts or not all(isinstance(t, str) for t in texts):
        raise Refused("bad")
    if len(texts) > int(s["max_texts"]) or any(len(t) > int(s["max_chars_each"]) for t in texts) \
            or sum(len(t) for t in texts) > int(s["max_chars"]):
        raise Refused("too_big")
    return {"texts": texts, "seconds": reading.seconds_of(body.get("seconds"))}


def user_text(texts):
    lines = ["Texts, one per line as JSON: {\"i\": number, \"t\": text}."]
    lines += [json.dumps({"i": i, "t": t}, ensure_ascii=False) for i, t in enumerate(texts)]
    lines.append('Answer: {"items": [{"i": number, "found": [{"text": exact piece, "kind": one of '
                 + ", ".join(KINDS) + "}]}]} with one item for every text.")
    return "\n".join(lines)


def places(reply, texts):
    """The model's answer turned into places in the texts sent: [[start, end, kind], ...] per text.

    A piece makes a place only where it stands in its own text, in any case, at every spot it occurs; anything else is
    dropped. None when the answer is not the JSON asked for or leaves a text out: a text nobody looked at is not clean."""
    j = reply if isinstance(reply, dict) else reading.json_object(reply)
    if j is None or not isinstance(j.get("items"), list):
        return None
    out = [[] for _ in texts]
    seen = set()
    for it in j["items"]:
        i, found = (it.get("i"), it.get("found")) if isinstance(it, dict) else (None, None)
        if isinstance(i, bool) or not isinstance(i, int) or not 0 <= i < len(texts) or not isinstance(found, list):
            continue
        seen.add(i)
        for f in found:
            piece = f.get("text") if isinstance(f, dict) else None
            if not isinstance(piece, str):
                continue
            piece = piece.strip()
            if len(piece) < MIN_FOUND or not re.search(r"\w", piece):
                continue
            kind = f.get("kind") if f.get("kind") in KINDS else "name"
            out[i] += [[m.start(), m.end(), kind] for m in re.finditer(re.escape(piece), texts[i], re.I)]
    if len(seen) != len(texts):
        return None
    for i, t in enumerate(texts):
        out[i] = _merge(out[i])
        if t and sum(e - s for s, e, _ in out[i]) > COVER_ALL * len(t):
            out[i] = [[0, len(t), "all"]]          # nearly all of it is somebody's details: the whole text is hidden
    return out


def _merge(spans):
    """Places in order, those that touch or overlap joined; the first one's kind stays."""
    out = []
    for s, e, k in sorted(spans, key=lambda x: (x[0], -x[1])):
        if out and s <= out[-1][1]:
            out[-1][1] = max(out[-1][1], e)
        else:
            out.append([s, e, k])
    return out


class Scrubber:
    """One batch at a time, in the same slot as the photos of forms (reading.MODEL_SLOT)."""

    def __init__(self, cfg, lm, pack=None, slot=None):
        self.lm = lm
        self.s = settings(cfg)
        self.system = system_text(pack)
        self.slot = slot if slot is not None else reading.MODEL_SLOT

    def status(self):
        return {"mode": self.s["mode"], "model": reading.model_of(self.s, self.lm) or None}

    def scrub(self, body):
        """{places, + texts, chars, found, ms for the audit line}; Refused(off | bad | too_big | busy | time | model)."""
        if self.s["mode"] != "on":
            raise Refused("off")
        r = clean_request(body, self.s)
        model = reading.model_of(self.s, self.lm)
        if not model:
            raise Refused("model")
        budget = min(float(self.s["seconds"]), r["seconds"] or 1e9)           # one deadline for all of it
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
            sampling = dict(temperature=0.0, top_p=0.8, top_k=20, min_p=0.0, presence_penalty=0.0, repeat_penalty=1.0,
                            max_tokens=int(self.s["max_tokens"]), seed=7, reasoning="off")
            try:
                got = self.lm.chat_full(model, self.system, user_text(r["texts"]), sampling, schema=SCHEMA, timeout=left,
                                        tool_calls=True)
            except Exception:                              # noqa: BLE001 -- whatever kept the model from answering
                raise Refused("model") from None
            out = places((got or {}).get("text", ""), r["texts"])
            if out is None:
                raise Refused("model")
            return {"places": out, "texts": len(r["texts"]), "chars": sum(len(t) for t in r["texts"]),
                    "found": sum(len(p) for p in out), "ms": int((time.time() - started) * 1000)}
        finally:
            self.slot.release()


# ---------------------------------------------------------------- the part
CODES = {"off": "pv_off", "too_big": "pv_too_big", "busy": "pv_busy", "time": "pv_time", "model": "pv_model"}


def _scrubber(hub):
    return hub.once("pv_scrub", lambda: Scrubber(hub.cfg, hub.lm, hub.pack))


def health(hub):
    return {"pv_scrub": _scrubber(hub).status()}


def op_pv_scrub(hub, body, audit):
    if not hub.allow("pv_scrub", body.get("user"), settings(hub.cfg)["per_minute"]):
        raise OpError("rate_limited")
    try:
        out = _scrubber(hub).scrub(body)
    except Refused as e:
        # texts that cannot be checked are that request's own fault (pv_bad), never "bad_request": the website takes that
        # to mean a hub without pv_scrub, and rests asking
        raise OpError(CODES.get(str(e), "pv_bad")) from None
    audit.update(texts=out.pop("texts", 0), chars=out.pop("chars", 0), found=out.pop("found", 0),
                 model_ms=out.pop("ms", 0))
    return out


PART = Part(
    name="pv_scrub", caller="app:zdz-privacy-view", flag="pv_only", ops={"pv_scrub": op_pv_scrub}, health=health,
    messages={
        "pv_bad": "That text could not be checked.",
        "pv_too_big": "Too much text to check at once.",
        "pv_off": "Checking text is turned off on the hub computer.",
        "pv_busy": "The hub computer is checking other text. Try again in a moment.",
        "pv_time": "There was not enough time left for the hub computer to check the text.",
        "pv_model": "The hub computer's model did not check the text.",
    },
    config=DEFAULTS,
)
