"""What a photo shows, read on this computer for the website's Media app (part "see", op see_read).

Media keeps the business's photos. For each new one it may ask the hub what the photo shows, so that the app that keeps
that kind of record can be offered the next step: log a yard sign, log a trailer, start from a page of measurements.

One request, one read: {image, words, kinds, seconds}.
    image    one JPEG as a data: URL, already redrawn by the website (upright, small, no metadata), 2 MB at most
    words    the business's own words that can stand on a sign or a trailer (its names), at most 20
    kinds    the uses that are not off (sign, trailer, paper, product). Only `product` changes what is asked: the same
             photo gets the same reading whatever else is switched on
    seconds  how long the website can still wait

TWO READERS, each for what it does well.
  1. A text reader reads the printed words on the picture. "Ours" is decided here alone: one of the business's words
     counts when its letters and digits stand, in order, in the text that was read. A model asked the same question ticks
     a familiar name on a stranger's sign. On macOS the text reader is Apple's Vision, through a small helper this computer
     builds itself (see_helper.swift, `see build`); anywhere else it is a program the settings name (see.helper), or it is
     not available and the reader says so. The text it read goes no further than this module: only which of the business's
     words were found leaves it.
  2. The local model fills in a short closed form about a small copy: what (yard sign, trailer, paperwork, none of these,
     not sure), whether a sign stands in the ground, what kind of paper it is, whether it holds measurements.

WHICH TRAILER. The pack may describe the business's trailers (photo_look.py). see.trailer_match says how they are told apart:
    "reference"  (the default) when the form says trailer AND one of its words was read, a second request shows the photo
                 beside one reference picture of each trailer (HUB_HOME/see/reference/<picture>/). Every other photo is asked
                 exactly the same form. Without a picture of every trailer the answer is not_sure.
    "form"       one more question on the same form, with the pack's words for each trailer. One request a photo, but the
                 form of every photo then changes with the trailers' words.
`see try` measures both on photos of the business's own.

THE PRODUCT LOOK. When `product` is asked and the first form placed the photo nowhere, a second form asks about the
business's own products, whose kinds and questions come from its pack, on a somewhat larger copy and in a turn of its own.
Example photos the pack names go first when all of them are at hand. A product look that cannot be had keeps the first
reading and is never the photo's fault; product_why says why there is none, product_ver which words were asked.

THE MATCH. Once `see learn` has learned from the business's own labelled photos, the product look has a second opinion
(see_match.py): the photo is put upright, compared with those photos, and where the model names another kind than they do it
looks once more, at a few of them; for things with evenly spaced parts their number says the size (photo_measure.py). Without
the match, for whatever reason, the look is what it is above, word for word, and product_ver says which it was.

ALONE IN THE MODEL. A read holds the model's exclusive turn (llm.ModelTurns), at most MODEL_HOLD seconds, so nothing else the
hub sends is in the model beside a photo and the same photo gets the same answer. A question typed in Charts goes first.

WHOSE FAULT A FAILURE IS. The website gives a photo a few tries. So this computer's trouble must never cost one ("unavailable",
"not_ready", "busy": the try is given back), and no single photo may hold the queue for ever ("bad", "too_big", "vision",
"model": the photo's own). After any failure the reader checks itself with the photo's own request on a made-up picture: the
helper's `read`, and the model asked exactly as the photo was. (A simpler check passes while every photo's request fails, and
would blame every photo.)
    the check fails          this computer's trouble. The photo is remembered: its next read checks first, and does not try
                             the photo while the check still fails. When the check passed just before the photo and fails
                             just after it, SUSPECT_CHARGE times, the photo itself is what breaks the reader: its own.
    the check passes, and    the helper said this picture cannot be read, or the answer was off the form: the photo's own at
                             once, because the same photo gets the same answer;
                             the request hung, died or failed: a strike, the photo's own at the third.
Strikes are kept in memory, under a hash of the copy.

Nothing is kept or logged: not the picture (the helper reads it from its standard input, and nothing is written to disk),
not the text read on it, not what the model said. The audit line holds the op, the bytes and how long each reader took.
"""
import base64
import binascii
import hashlib
import json
import os
import re
import shutil
import subprocess
import sys
import threading
import time
import unicodedata
from pathlib import Path

from . import HUB_VERSION, names, photo_look, photo_measure, reading, see_match
from .llm import ModelTurns
from .parts import Command, OpError, Part
from .reading import Refused

DEFAULTS = {
    "mode": "off",
    "model": "",               # "" = the hub's caption model
    "helper": "",              # "" = the text reader `see build` makes on macOS; else a program of your own that speaks the
                               # same words (hub/README.md): a path, or a list (the program and its first arguments)
    "languages": [],           # what the text reader reads, as language tags ("en-US"); [] = its own default
    "seconds": 20,             # the most one read may take here, whatever the website says it can wait
    "turn_seconds": 4,         # the longest wait for the model to come free
    "wait_for_charts": 3,      # the longest a read stands back for a waiting Charts question
    "per_minute": 20,          # reads a minute (Media reads a few photos every few minutes)
    "max_bytes": 2 * 1024 * 1024,
    "model_px": 512,           # the long edge of the copy the first form is asked about
    "max_tokens": 400,         # the filled form takes about 60
    "vision_seconds": 8,       # the most the text reader gets for one photo
    "trailer_match": "reference",
    "look_px": 768,            # the product look's copy: what tells products apart is often small
    "look_tokens": 400,
    "match": "on",             # the product look's second opinion, once `see learn` has made it; "off": without it
    "match_helper": "",        # "" = the picture tool `see learn` makes on macOS; else a program of your own (see_prints.swift
                               # says what it has to answer): a path, or a list
    "warm_minutes": 10,        # the text reader is warmed when unused this long (see_warm.py); 0 = never
}
KINDS = ("sign", "trailer", "paper", "product")
WORDS_MOST, WORD_LEN = 20, 40
WORD_MIN_LETTERS = 5           # on purpose: a shorter word stands inside other words, and is never matched
MIN_READ_SECONDS = 4           # less than this left for the model, and it is not asked
MODEL_HOLD = 6.0               # the longest the first form holds the model, both requests together
SECOND_MIN = 2.0               # less than this left of MODEL_HOLD: no second request (which_trailer stays not_sure)
PROBE_SECONDS = 3.0            # kept at the end of every read for the reader's own check after a failure
STRIKES = 3
SUSPECT_CHARGE = 2
REMEMBERED = 200               # photos remembered for either
PICTURE_SECONDS = 3.0          # the most one of the business's own pictures is given to be read
PICTURE_RETRY = 600            # one that could not be read is tried again after 10 minutes
LOOK_HOLD = 5.0                # the longest the product look holds the model
LOOK_MIN = 3.0                 # less than this left before the check's own seconds: no product look
LOOK_EXAMPLES_MIN = 4.5        # less than this: no example photos, whose first read takes longer
EXAMPLE_PX = 512
MATCH_HOLD = 8.0               # the longest the product look holds it with a second look in it (ModelTurns.SHARED_WAIT is 9)
SECOND_LOOK_MIN = 4.5          # less than this left of that: no second look, which reads up to six more pictures
PARTS_HOLD = 4.5               # the longest the two questions about evenly spaced parts hold the model, in a turn of their own
PARTS_MIN = 2.0                # less than this left before the check's own seconds: neither is asked
PARTS_AGAIN_MIN = 1.6          # less than this left after the first: the second is not
LOOK_AFTER = ("none_of_these", "not_sure")        # the first form's answers that get a product look
DATA_URL = re.compile(r"^data:image/(?:jpeg|jpg);base64,")
LANGUAGE = re.compile(r"^[A-Za-z]{2,3}(?:-[A-Za-z0-9]{2,8}){0,3}\Z")
SAMPLES = Path(__file__).resolve().parent / "samples"
PROBE_JPEG = (SAMPLES / "check.jpg").read_bytes()              # a made-up picture: sky, grass and a green box
PROBE_URL = "data:image/jpeg;base64," + base64.b64encode(PROBE_JPEG).decode()

# ---------------------------------------------------------------------------------------------- the closed form
FORM_VERSION = "photo1"        # this form's shape and words
WHAT = ["yard_sign", "trailer", "paperwork", "none_of_these", "not_sure"]
STANDING = ["in_the_ground", "not_in_the_ground", "not_sure", "not_a_sign"]
PAPER_IS = ["handwritten_notes", "printed_form_filled_by_hand", "printed_form", "receipt_or_invoice", "other",
            "not_paperwork"]
HAS_SIZES = ["yes", "no", "not_paperwork"]
KEYS = ["what", "words_seen", "standing", "paper_is", "has_sizes"]
NEITHER, NOT_SURE = photo_look.NEITHER, photo_look.NOT_SURE

SYSTEM = (
    "You fill in a short form about ONE photo taken by a worker at {TRADE}.\n"
    "Look at the photo and fill in the form. Answer with the form only. Do not describe the photo.\n"
    "Do not guess. When you cannot tell, choose not_sure."
)
# words_seen is asked and its answer is dropped: "ours" is the text reader's to say
USER = (
    "THE FORM\n"
    "\n"
    "what: the main thing the photo shows.\n"
    "- yard_sign: a small advertising sign of the kind staked into a lawn or a roadside.\n"
    "- trailer: a towed trailer (a utility, cargo or advertising trailer), parked or hitched.\n"
    "- paperwork: a sheet of paper, a form, a receipt or a notebook page that fills most of the photo.\n"
    "- none_of_these: anything else, such as a building, a room, a tool, a person, or a car or truck with no trailer.\n"
    "- not_sure: you cannot tell.\n"
    "\n"
    "words_seen: from this list, the words you can actually READ, letter by letter, printed on the sign or on the "
    "trailer: {WORDS}.\n"
    "Leave it empty when you cannot read any of them, and when what is not yard_sign or trailer. Never tick a word "
    "because the sign merely looks like one of ours.\n"
    "\n"
    "standing: for a yard sign only.\n"
    "- in_the_ground: the sign is planted upright in soil or grass.\n"
    "- not_in_the_ground: it is lying down, leaning on a wall, in a stack, held in a hand, inside a vehicle, or shown "
    "on a screen.\n"
    "- not_sure.\n"
    "- not_a_sign: use this when what is not yard_sign.\n"
    "\n"
    "paper_is: for paperwork only.\n"
    "- handwritten_notes\n"
    "- printed_form_filled_by_hand\n"
    "- printed_form: nothing on it is handwritten.\n"
    "- receipt_or_invoice\n"
    "- other\n"
    "- not_paperwork: use this when what is not paperwork.\n"
    "\n"
    "has_sizes: for paperwork only. yes when the page has measurements written on it, such as widths and heights (for "
    "example 12 x 24). Otherwise no. Use not_paperwork when what is not paperwork."
)
WHICH_FORM = (
    "which_trailer: for a trailer only. Our own trailers are:\n"
    "{TRAILERS}\n"
    "- neither: a trailer that is none of these. Also use neither when what is not trailer.\n"
    "- not_sure: it looks like one of ours, but you cannot tell which."
)
REF_SYSTEM = (
    "You compare trailers in photos. Answer with the form only. Do not describe the photos.\n"
    "Do not guess. When you cannot tell, choose not_sure."
)
REF_USER = (
    "Picture 1 is a photo a worker took. {PICTURES}\n"
    "which_trailer: is the trailer in picture 1 the same trailer as in one of the other pictures, or neither? Its banner "
    "may show different words, and it may be seen from another side or farther away.\n"
    "{TRAILERS}\n- neither: it is none of these trailers.\n- not_sure"
)
# greedy: the same photo gets the same answer; reasoning is the model server's own switch for thinking first
SAMPLING = dict(temperature=0, top_p=1, top_k=1, repeat_penalty=1.0, seed=7, presence_penalty=0.0, reasoning="off")


def settings(cfg):
    s = reading.settings(cfg, "see", DEFAULTS, zero_is_off=("warm_minutes",))
    raw = cfg.get("see") if isinstance(cfg, dict) else None
    for name in ("helper", "match_helper"):
        own = raw.get(name) if isinstance(raw, dict) else None
        if isinstance(own, (list, tuple)) and own and all(isinstance(x, str) and x for x in own):
            s[name] = list(own)
    langs = s["languages"] if isinstance(s["languages"], (list, tuple)) else ()
    s["languages"] = [x for x in langs if isinstance(x, str) and LANGUAGE.match(x)][:8]
    if s["trailer_match"] not in ("form", "reference"):
        s["trailer_match"] = DEFAULTS["trailer_match"]
    s["match"] = "off" if isinstance(raw, dict) and raw.get("match") in ("off", False) else "on"
    return s


def home():
    return Path(names.HUB_HOME) / "see"


# ---------------------------------------------------------------------------------------------- the text reader's helper
def helper_source():
    return Path(__file__).resolve().parent / "see_helper.swift"


def built_helper():
    return home() / "bin" / "see-helper"


def helper_command(s):
    """The helper as it is run: the program the settings name, else the one built here."""
    own = s.get("helper")
    return list(own) if isinstance(own, list) else [own] if own else [str(built_helper())]


def _sha(p):
    return hashlib.sha256(Path(p).read_bytes()).hexdigest()


def helper_state(s):
    """"ready"; of the one built here also "stale" (built from another version of its source) and "missing"; "not_available"
    where it can't be built (Vision is macOS's) and the settings name no program."""
    if s.get("helper"):
        return "ready" if shutil.which(helper_command(s)[0]) else "missing"
    p = built_helper()
    if not (p.is_file() and os.access(p, os.X_OK)):
        return "missing" if sys.platform == "darwin" else "not_available"
    try:
        return "ready" if p.with_name(p.name + ".sha").read_text().strip() == _sha(helper_source()) else "stale"
    except OSError:
        return "stale"


def build_helper(say=print):
    """`see build`: compile see_helper.swift on this computer. Returns 0 when it is built."""
    if sys.platform != "darwin":
        say("The built-in text reader is Apple's Vision, which is part of macOS. On this computer name a program of your own "
            "in the hub's settings (see.helper): hub/README.md says what it has to answer.")
        return 2
    return build_swift(helper_source(), built_helper(), "the text reader's helper", say)


def build_swift(source, out, what, say=print):
    """One Swift file compiled on this computer, and a note beside it of which version it was. Returns 0 when it is built."""
    try:
        tools = subprocess.run(["xcode-select", "-p"], capture_output=True, text=True, timeout=20).returncode == 0
    except (OSError, subprocess.SubprocessError):
        tools = False
    swiftc = shutil.which("swiftc") if tools else None
    if not swiftc:
        say("%s needs Apple's Command Line Tools to be built, and they are not installed on this computer (in Terminal: "
            "xcode-select --install)." % (what[0].upper() + what[1:]))
        return 2
    out.parent.mkdir(parents=True, exist_ok=True)
    os.chmod(out.parent, 0o700)
    tmp = out.with_name(out.name + ".new")
    try:
        p = subprocess.run([swiftc, "-O", "-swift-version", "5", "-o", str(tmp), str(source)],
                           capture_output=True, text=True, timeout=900)
    except (OSError, subprocess.SubprocessError) as e:
        say("The helper did not build (%s)." % type(e).__name__)
        return 1
    if p.returncode != 0 or not tmp.is_file():
        say("The helper did not build. The compiler said:")
        for line in ((p.stderr or "") + (p.stdout or "")).splitlines()[:12]:
            say("   " + line[:200])
        return 1
    os.chmod(tmp, 0o700)
    os.replace(tmp, out)
    out.with_name(out.name + ".sha").write_text(_sha(source))
    say("Built %s: %s" % (what, out))
    return 0


# ---------------------------------------------------------------------------------------------- the request
def norm(s):
    """The letters and digits of a text (and $), without case or accents."""
    return "".join(c for c in unicodedata.normalize("NFKD", str(s).casefold()) if c.isalnum() or c == "$")


def clean_words(raw):
    """The words as sent: trimmed, at most 20 of 40 characters, each once; Refused(bad)."""
    if raw is None:
        return []
    if not isinstance(raw, list) or len(raw) > WORDS_MOST:
        raise Refused("bad")
    out, seen = [], set()
    for w in raw:
        if not isinstance(w, str):
            raise Refused("bad")
        w = re.sub(r"\s+", " ", w).strip()
        if not w or len(w) > WORD_LEN or any(ord(c) < 32 for c in w):
            raise Refused("bad")
        if norm(w) not in seen:
            seen.add(norm(w))
            out.append(w)
    return out


def clean_image(raw, s):
    """The JPEG's bytes; Refused(bad | too_big)."""
    m = DATA_URL.match(raw[:40]) if isinstance(raw, str) else None
    if not m:
        raise Refused("bad")
    b64 = raw[m.end():]
    if len(b64) > int(s["max_bytes"]) * 4 // 3 + 8:
        raise Refused("too_big")
    try:
        data = base64.b64decode(b64, validate=True)
    except (binascii.Error, ValueError):
        raise Refused("bad") from None
    if not data.startswith(b"\xff\xd8\xff"):
        raise Refused("bad")
    if len(data) > int(s["max_bytes"]):
        raise Refused("too_big")
    return data


def clean_request(body, s):
    kinds = body.get("kinds", [])
    if not isinstance(kinds, list) or len(kinds) > 2 * len(KINDS) or any(k not in KINDS for k in kinds):
        raise Refused("bad")
    return {"image": clean_image(body.get("image"), s), "words": clean_words(body.get("words")),
            "seconds": reading.seconds_of(body.get("seconds")), "kinds": list(dict.fromkeys(kinds))}


def words_found(lines, words):
    """The words whose letters and digits stand, in order, in the text that was read, as they were sent."""
    hay = norm(" ".join(x for x in lines if isinstance(x, str)))
    return [w for w in words if len(norm(w)) >= WORD_MIN_LETTERS and norm(w) in hay]


# ---------------------------------------------------------------------------------------------- the first form
class FirstForm:
    """The first form as one read asks it. `trailers`: the business's trailers when they are asked about on this form (the
    "form" way), else none."""

    def __init__(self, words, trailers=(), trade="a company"):
        self.words, self.keys = list(words), [t["key"] for t in trailers]
        self.system = SYSTEM.replace("{TRADE}", trade)
        self.text = USER.replace("{WORDS}", "; ".join('"%s"' % w for w in words))
        props = {"what": {"type": "string", "enum": WHAT},
                 "words_seen": {"type": "array", "maxItems": len(self.words),
                                "items": {"type": "string", "enum": self.words or [""]}},
                 "standing": {"type": "string", "enum": STANDING},
                 "paper_is": {"type": "string", "enum": PAPER_IS},
                 "has_sizes": {"type": "string", "enum": HAS_SIZES}}
        if self.keys:
            self.text += "\n\n" + WHICH_FORM.replace("{TRAILERS}", trailer_lines(trailers))
            props["which_trailer"] = {"type": "string", "enum": self.keys + [NEITHER, NOT_SURE]}
        self.schema = {"name": "photo_form", "strict": True, "schema": {
            "type": "object", "additionalProperties": False, "properties": props, "required": list(props)}}

    def content(self, url):
        return [{"type": "text", "text": self.text}, {"type": "image_url", "image_url": {"url": url}}]

    def check(self, got):
        """The model's answer held to the form: exactly its keys, each a value of the form; None otherwise. words_seen has
        to be the form's and is then dropped; has_sizes is yes or no."""
        if not got or got.get("finish") == "length":
            return None
        j = reading.json_object(got.get("text", ""))
        if j is None or set(j) != set(self.schema["schema"]["required"]):
            return None
        if j["what"] not in WHAT or j["standing"] not in STANDING or j["paper_is"] not in PAPER_IS \
                or j["has_sizes"] not in HAS_SIZES or not isinstance(j["words_seen"], list) \
                or any(w not in self.words for w in j["words_seen"]):
            return None
        out = {"what": j["what"], "standing": j["standing"], "paper_is": j["paper_is"],
               "has_sizes": "yes" if j["has_sizes"] == "yes" else "no"}
        if self.keys:
            if j["which_trailer"] not in self.keys + [NEITHER, NOT_SURE]:
                return None
            out["which_trailer"] = j["which_trailer"]
        return out


def trailer_lines(trailers, words=True):
    return "\n".join("- %s%s" % (t["key"], ": " + t["look"] if words and t["look"] else "") for t in trailers)


def compare_text(trailers):
    """The second request's words: the photo beside one reference picture of each trailer."""
    pictures = " ".join("Picture %d is our trailer %s." % (n, t["key"]) for n, t in enumerate(trailers, 2))
    return REF_USER.replace("{PICTURES}", pictures).replace("{TRAILERS}", trailer_lines(trailers, words=False))


def compare_schema(trailers):
    return {"name": "which_trailer", "strict": True, "schema": {
        "type": "object", "additionalProperties": False, "required": ["which_trailer"],
        "properties": {"which_trailer": {"type": "string", "enum": [t["key"] for t in trailers] + [NEITHER, NOT_SURE]}}}}


def check_which(got, trailers):
    j = reading.json_object(got.get("text", "")) if got and got.get("finish") != "length" else None
    allowed = [t["key"] for t in trailers] + [NEITHER, NOT_SURE]
    return j["which_trailer"] if j is not None and set(j) == {"which_trailer"} and j["which_trailer"] in allowed else None


def label(form, found, trailers=()):
    """What the website makes of a reading (Media's own label), for the commands that show readings."""
    what = form.get("what")
    if what == NOT_SURE:
        return "not_sure"
    if what == "yard_sign" and form.get("standing") == "in_the_ground" and found:
        return "our_sign"
    if what == "trailer" and found and form.get("which_trailer") in [t["key"] for t in trailers]:
        return "our_trailer"
    if what == "paperwork" and form.get("paper_is") in ("handwritten_notes", "printed_form_filled_by_hand"):
        return "estimate_notes"
    return "other"


# ---------------------------------------------------------------------------------------------- the business's pictures
def reference_file(trailer):
    """The reference picture of a trailer: the first JPEG by name in HUB_HOME/see/reference/<picture>/; None without one."""
    d = home() / "reference" / trailer["picture"]
    try:
        files = [p for p in d.iterdir() if p.is_file() and p.suffix.lower() in (".jpg", ".jpeg")] if d.is_dir() else []
    except OSError:
        return None
    return min(files, key=lambda p: p.name.lower()) if files else None


def example_file(example):
    return home() / "look" / (example["picture"] + ".jpg")


# ---------------------------------------------------------------------------------------------- the reader
class Reader:
    """One photo at a time, alone in the model; a question waiting in Charts goes first."""

    def __init__(self, cfg, lm, pack=None, run=None, match_run=None):
        self.lm, self.pack = lm, pack
        self.s = settings(cfg)
        self.trade = reading.trade(pack)
        self.source = photo_look.Source(getattr(pack, "source", "") or None, str(cfg.get("number_format") or "").endswith(",56"))
        self._run = run or subprocess.run        # the tests stand in for the helper here
        self._match_run, self._matcher = match_run, None             # and for the picture tool; see_match.Matcher
        self._pictures = {}                      # (path, time, size, px) -> (as the model is shown it, or None; when)
        self._lock = threading.Lock()
        self._one = threading.Lock()             # one photo at a time
        self._strikes = {}                       # a photo's hash -> its strikes
        self._suspects = {}                      # a photo's hash -> (which reader failed its check after it, times seen)
        self.keeper = None                       # see_warm.Keeper, in the hub's server only
        self.turns = getattr(lm, "turns", None) or ModelTurns()

    def status(self):
        return {"mode": self.s["mode"], "model": reading.model_of(self.s, self.lm) or None,
                "vision": helper_state(self.s), "trailer_match": self.s["trailer_match"],
                "product": "on" if self.source.look().on else "off"}

    def first_form(self, words, look, s=None):
        s = s or self.s
        return FirstForm(words, look.trailers if s["trailer_match"] == "form" else (), self.trade)

    def reader_ver(self, look, s=None):
        """Which words photos are read with. The last part changes with every change of the form or of the trailers."""
        way = (s or self.s)["trailer_match"]
        asked = trailer_lines(look.trailers) if way == "form" else compare_text(look.trailers) if look.trailers else ""
        return "%s+hub-%s+trailer-%s+%s" % (FORM_VERSION, HUB_VERSION, way, photo_look.words_tag(
            SYSTEM.replace("{TRADE}", self.trade), USER, asked))

    def _tell(self, what):
        """Tell the keeper, when there is one, that this read used the text reader or found it cold. It sets a mark; nothing
        is waited for, and nothing here can fail the read."""
        if self.keeper is not None:
            try:
                getattr(self.keeper, what)()
            except Exception:                              # noqa: BLE001
                pass

    # ---- the helper
    def _helper(self, args, data, timeout, s):
        """One JSON answer from the helper. Refused("vision") when it says THIS picture could not be read (why "picture");
        Refused("unavailable") when it hung, died, said nothing usable or its text reader failed (why "reader");
        Refused("not_ready") when it is not there to run."""
        if args[0] == "read" and s["languages"]:
            args = args + [",".join(s["languages"])]
        try:
            p = self._run(helper_command(s) + args, input=data, capture_output=True, timeout=max(1.0, timeout))
        except subprocess.TimeoutExpired:
            raise Refused("unavailable") from None
        except OSError:
            raise Refused("not_ready") from None
        try:
            # split on the newline byte only: str.splitlines would also split on a U+2028 inside the JSON
            j = json.loads((p.stdout or b"").strip().split(b"\n")[0].decode("utf-8", "replace"))
        except (ValueError, RecursionError):
            raise Refused("unavailable") from None
        if not isinstance(j, dict) or j.get("ok") is not True:
            raise Refused("vision" if isinstance(j, dict) and j.get("why") == "picture" else "unavailable")
        return j

    @staticmethod
    def _small(j):
        """The helper's small copy as a data: URL; Refused("unavailable") when there is none."""
        b = j.get("small")
        try:
            data = base64.b64decode(b, validate=True) if isinstance(b, str) else b""
        except (binascii.Error, ValueError):
            data = b""
        if not data.startswith(b"\xff\xd8\xff"):
            raise Refused("unavailable")
        return "data:image/jpeg;base64," + b

    # ---- the reader's own check: only after a failure, and never inside the model's turn
    def _helper_ok(self, deadline, s):
        """Does the helper read a made-up picture right now, its text reader and its redraw both, called as for a photo?"""
        left = min(PROBE_SECONDS, deadline - time.time())
        if left < 0.5:
            return False
        try:
            j = self._helper(["read", str(int(s["model_px"]))], PROBE_JPEG, left, s)
            self._small(j)
            return isinstance(j.get("lines"), list)
        except Refused:
            return False

    def _model_ok(self, model, deadline, s, form):
        """Does the model fill in this very form about a made-up picture right now?"""
        left = min(PROBE_SECONDS, deadline - time.time())
        if left < 0.5:
            return False
        try:
            return form.check(self.lm.chat_full(model, form.system, form.content(PROBE_URL),
                                                dict(SAMPLING, max_tokens=int(s["max_tokens"])), schema=form.schema,
                                                timeout=left, tool_calls=True)) is not None
        except Exception:                                  # noqa: BLE001
            return False

    def self_check(self, words=()):
        """The reader's own check, run now, for `see check`: {"helper": bool, "model": bool}."""
        s, model = self.s, reading.model_of(self.s, self.lm)
        form = self.first_form(clean_words(list(words)), self.source.look())
        h = helper_state(s) == "ready" and self._helper_ok(time.time() + PROBE_SECONDS, s)
        return {"helper": h, "model": bool(model) and self._model_ok(model, time.time() + PROBE_SECONDS, s, form)}

    def _strike(self, key):
        """One more outright failure of this photo while the reader passes its own check; True at STRIKES (then forgotten)."""
        with self._lock:
            n = self._strikes.pop(key, 0) + 1
            if n >= STRIKES:
                return True
            self._strikes[key] = n
            while len(self._strikes) > REMEMBERED:
                self._strikes.pop(next(iter(self._strikes)))
            return False

    def _down(self, key, part, pre_ok, code):
        """The reader fails its own check after this photo: its own trouble, unless the same check passed just before this
        photo and that has now happened SUSPECT_CHARGE times. The count goes on only for the reader that was checked just
        before: the other one failing now, for everybody, is an outage and never this photo's."""
        with self._lock:
            was, n = self._suspects.pop(key, (part, 0))
            n = n + 1 if (was == part and pre_ok) else (n if was == part else 0)
            if n >= SUSPECT_CHARGE:
                return code
            self._suspects[key] = (part, n)
            while len(self._suspects) > REMEMBERED:
                self._suspects.pop(next(iter(self._suspects)))
        return "unavailable"

    # ---- the business's own pictures, as the model is shown them
    def _picture(self, path, px, keep, deadline, s):
        """One picture redrawn by the helper (plain pixels, nothing of the file's metadata), kept in memory until its file
        changes; None when it cannot be had now. One the helper cannot read, or hangs on, or that is too large is not tried
        again for PICTURE_RETRY; one this read has no time for (`keep` seconds have to stay for the model) is not held
        against it."""
        try:
            st = path.stat()
            if not path.is_file():
                return None
        except OSError:
            return None
        key = (str(path), st.st_mtime_ns, st.st_size, px)
        with self._lock:
            got = self._pictures.get(key)
        if got and (got[0] or time.time() - got[1] < PICTURE_RETRY):
            return got[0]
        url = None
        if st.st_size <= int(s["max_bytes"]):
            full = min(PICTURE_SECONDS, float(s["vision_seconds"]))
            if deadline - time.time() - keep - PROBE_SECONDS < full:
                return None
            try:
                url = self._small(self._helper(["shrink", str(px)], path.read_bytes(), full, s))
            except Refused as e:
                if str(e) == "not_ready":
                    return None
            except OSError:
                return None
        with self._lock:
            self._pictures = {k: v for k, v in self._pictures.items() if (k[0], k[3]) != (key[0], px)}
            self._pictures[key] = (url, time.time())
        return url

    def _all_pictures(self, paths, px, keep, deadline, s):
        """Every one of them, or None."""
        got = []
        for p in paths:
            url = self._picture(p, px, keep, deadline, s) if p else None
            if url is None:
                return None
            got.append(url)
        return got or None

    def _readable(self, path):
        """Is the picture there, and not one that could not be read a moment ago?"""
        try:
            st = path.stat() if path and path.is_file() else None
        except OSError:
            st = None
        if st is None:
            return False
        with self._lock:
            got = [v for k, v in self._pictures.items() if k[:3] == (str(path), st.st_mtime_ns, st.st_size)]
        return not any(url is None and time.time() - when < PICTURE_RETRY for url, when in got)

    def references_in_place(self, look):
        return bool(look.trailers) and all(self._readable(reference_file(t)) for t in look.trailers)

    def examples_in_place(self, look):
        return bool(look.examples) and all(self._readable(example_file(e)) for e in look.examples)

    # ---- the model
    def _call(self, model, system, content, schema, left, tokens):
        """One request in the model, whose exclusive turn the caller holds; None when it failed outright."""
        try:
            return self.lm.chat_full(model, system, content, dict(SAMPLING, max_tokens=int(tokens)), schema=schema,
                                     timeout=max(0.5, left), tool_calls=True, turn_held=True) or {}
        except Exception:                                  # noqa: BLE001
            return None

    # ---- the match with the business's own photos
    def matcher(self):
        """see_match.Matcher for this computer's folder and the settings' picture tool."""
        own = self.s["match_helper"]
        if self._matcher is None or (self._matcher.home, self._matcher.own) != (home(), own):
            self._matcher = see_match.Matcher(home(), own, self._match_run)
        return self._matcher

    def _match(self, image, seconds, look, s):
        """The Match of this photo, or None: switched off, not set up, no time, or it failed. It never raises: that a match
        cannot be had is no photo's fault, and the look then does without."""
        if s["match"] != "on":
            return None
        try:
            m = self.matcher()
            if m.state(look) != "ready":
                return None
            got = m.match(image, seconds)
            self._tell("matched")
            return got
        except Exception:                                  # noqa: BLE001
            return None

    def _second_look(self, model, form, like, small, look, sharp, hold, s):
        """Inside the look's own turn: the model named another kind than the business's own photos put first, so it looks once
        more, at photos of just those two kinds. The form it then fills in; the first one when they agree, when there is no
        time, or when this look fails. It never raises."""
        try:
            two = like.second(form["main_kind"], look)
            if not two or hold - time.time() < SECOND_LOOK_MIN:
                return form
            got = self._call(model, look.system(self.trade), see_match.content(two[0], two[1], look, sharp, small),
                             see_match.narrowed(look.schema(), two[0]), hold - time.time(), s["look_tokens"])
            again = None if not got or got.get("finish") == "length" else look.check(got.get("text", ""))
            if not again or again["main_kind"] not in two[0]:
                return form
            learned = like.learned
            return form if learned.column(again["main_kind"]) == learned.column(form["main_kind"]) else again
        except Exception:                                  # noqa: BLE001
            return form

    def boxes(self, model, like, image, small, measure, most, end, again):
        """The two questions about evenly spaced parts, in a turn the caller holds: (the box, the count in it, the count in the
        second box), each None when it cannot be had. again(box, count): is the second one worth asking?"""
        system = photo_measure.SYSTEM.replace("{WHO}", self.trade)

        def asked(url, area=None):
            got = self._call(model, system, [{"type": "text", "text": photo_measure.ask(measure, bool(area))},
                                             {"type": "image_url", "image_url": {"url": url}}],
                             photo_measure.SCHEMA, end - time.time(), photo_measure.TOKENS)
            where = photo_measure.box(got.get("text", ""), area) if got and got.get("finish") != "length" else None
            return where, photo_measure.measure(like.grey, where, measure["run"], most) if where else None

        where, one = asked(small)
        two = None
        if where and again(where, one) and end - time.time() >= PARTS_AGAIN_MIN and getattr(self.lm, "waiting", 0) == 0:
            area = photo_measure.around(where)
            try:
                two = asked(like.matcher.cut(image, area, 1.0), area)[1]
            except ValueError:                             # the piece cannot be had: the first box counts alone
                pass
        return where, one, two

    def _parts(self, model, said, form, like, image, small, look, deadline):
        """For a kind with evenly spaced parts: (the form, the size to suggest, or ""). The model says where the thing is; its
        shape and its parts there say which of those kinds it is (see_match.settle, with `said`, the form as the model filled it
        in), and how many there are, its size. In a short turn of its own; a question in Charts goes first. When it cannot be
        told, the form as it was and no size. It never raises."""
        size, measure, learned = "", look.measure, like.learned
        try:
            left = deadline - PROBE_SECONDS - time.time()
            if like.grey is None or left < PARTS_MIN or getattr(self.lm, "waiting", 0) > 0 \
                    or not self.turns.acquire_exclusive(model, left - PARTS_MIN):
                return form, ""
            try:
                chart = photo_measure.Chart(measure["sizes"] if learned.sizes_ok else {}, learned.box_off, learned.box_wide)

                def again(where, one):
                    nonlocal form
                    ratio = photo_measure.shape(like.grey, where)
                    form = see_match.settle(said, like.scores, learned, look, learned.parts(ratio, one))
                    return form["main_kind"] in chart.kinds()
                where, one, two = self.boxes(model, like, image, small, measure, chart.most,
                                             min(deadline - PROBE_SECONDS, time.time() + PARTS_HOLD), again)
                if where:
                    size = chart.size(form["main_kind"], one, two, photo_measure.shape(like.grey, where))
            finally:
                self.turns.release_exclusive(model)
        except Exception:                                  # noqa: BLE001
            pass
        return form, size

    def _product_look(self, model, image, look, deadline, s):
        """The second form, after the first reading is safe: (form or None, why, ms, ver), why being read | time | shrink |
        busy | call | form. It never raises, is never held against the photo and runs no check of its own (the first form
        was just answered). ver says which words the model was sent, and what else the look had: "+m" and what was learned,
        "+u" and the quarters to the right that put the photo upright, "+s" and a size."""
        t0 = time.time()
        plain, sharp = (look.ver(s["look_px"], x, self.trade) for x in (False, True))

        def left():
            return deadline - time.time() - PROBE_SECONDS

        def none(why, ver=plain):
            return None, why, int((time.time() - t0) * 1000), ver

        if left() < LOOK_MIN + 0.5:
            return none("time")
        like = self._match(image, left() - LOOK_EXAMPLES_MIN - 0.5, look, s)      # never into the time of the look itself
        if like and like.image:                            # it came sideways or upside down: from here on, as it should stand
            image = like.image
        try:
            small = self._small(self._helper(["shrink", str(int(s["look_px"]))], image,
                                             min(float(s["vision_seconds"]), left() - LOOK_MIN), s))
        except Refused:
            return none("shrink")
        examples = self._all_pictures([example_file(e) for e in look.examples], EXAMPLE_PX, LOOK_EXAMPLES_MIN, deadline, s)
        reading.stand_back(self.lm, float(s["wait_for_charts"]), deadline - PROBE_SECONDS - LOOK_MIN)
        wait = min(float(s["turn_seconds"]), left() - LOOK_MIN)
        if wait < 0:
            return none("time")
        if not self.turns.acquire_exclusive(model, wait):
            return none("busy")
        try:
            if left() < LOOK_EXAMPLES_MIN:
                examples = None                            # no time for their longer read: the plain form, this once
            hold = time.time() + min(left(), MATCH_HOLD)
            got = self._call(model, look.system(self.trade), look.content(small, examples), look.schema(),
                             min(left(), LOOK_HOLD), s["look_tokens"])
            form = None if got is None or got.get("finish") == "length" else look.check(got.get("text", ""))
            if form and like:
                form = self._second_look(model, form, like, small, look, bool(examples), hold, s)
        finally:
            self.turns.release_exclusive(model)
        ver = sharp if examples else plain
        if like:
            ver += "+" + like.ver + ("+u%d" % like.turn if like.turn else "")
        if got is None:
            return none("call", ver)
        if form and like:
            said, form = form, see_match.settle(form, like.scores, like.learned, look)
            if look.measure and form["main_kind"] in look.measure["kinds"]:
                form, size = self._parts(model, said, form, like, image, small, look, deadline)
                ver += "+s" + look.size_tag(size) if size else ""
        return (form, "read", int((time.time() - t0) * 1000), ver) if form else none("form", ver)

    def _which_trailer(self, model, small, look, found, pictures, left):
        """The second request of the "reference" way: which of the business's trailers is this? not_sure whenever it cannot be
        asked or answered. Only the trailers that carry one of the words that were read can be it."""
        have = {norm(w) for w in found}
        at = [i for i, t in enumerate(look.trailers) if not t["words"] or have & {norm(w) for w in t["words"]}]
        if not (have and at and pictures) or left < SECOND_MIN:
            return NOT_SURE
        some = [look.trailers[i] for i in at]
        content = [{"type": "text", "text": compare_text(some)}]
        content += [{"type": "image_url", "image_url": {"url": u}} for u in [small] + [pictures[i] for i in at]]
        return check_which(self._call(model, REF_SYSTEM, content, compare_schema(some), left, self.s["max_tokens"]),
                           some) or NOT_SURE

    # ---- one read
    def read(self, body):
        """{form, words_found, reader_ver, model, ms, + product, product_why, product_ver when it was asked, + bytes,
        vision_ms, model_ms, product_ms for the audit line};
        Refused(off | not_ready | bad | too_big | busy | time | unavailable | vision | model)."""
        s = self.s
        if s["mode"] != "on":
            raise Refused("off")
        if helper_state(s) != "ready":
            raise Refused("not_ready")
        r = clean_request(body, s)
        model = reading.model_of(s, self.lm)
        if not model:
            raise Refused("not_ready")
        look = self.source.look()                          # one set of words for the whole read
        first = self.first_form(r["words"], look)
        started = time.time()
        budget = min(float(s["seconds"]), r["seconds"] or 1e9)
        deadline = started + budget
        if budget < MIN_READ_SECONDS + PROBE_SECONDS + 1:
            raise Refused("time")
        if not self._one.acquire(timeout=max(0.0, min(float(s["turn_seconds"]), budget - 8))):
            raise Refused("busy")
        try:
            out = self._read(r, s, look, first, model, started, deadline)
        finally:
            self._one.release()
        out.update(reader_ver=self.reader_ver(look), model=model, ms=int((time.time() - started) * 1000),
                   bytes=len(r["image"]))
        return out

    def _read(self, r, s, look, first, model, started, deadline):
        key = hashlib.sha256(r["image"]).hexdigest()[:16]
        # 0. a photo after which the reader last failed its own check: that check first
        with self._lock:
            suspect = self._suspects.get(key)
        pre_ok = False
        if suspect:
            pre_ok = self._helper_ok(deadline, s) if suspect[0] == "helper" else self._model_ok(model, deadline, s, first)
            if not pre_ok:
                if suspect[0] == "helper":
                    self._tell("cold")
                raise Refused("unavailable")
        # 1. the text reader, and the small copy; before the model's turn, for it does not use the model
        try:
            j = self._helper(["read", str(int(s["model_px"]))], r["image"],
                             min(float(s["vision_seconds"]), deadline - time.time() - MIN_READ_SECONDS - PROBE_SECONDS), s)
            lines = j.pop("lines", None)
            found = words_found(lines if isinstance(lines, list) else [], r["words"])
            lines = None                                   # the text that was read goes no further than this line
            small = self._small(j)
            self._tell("used")
        except Refused as e:
            said = str(e)
            if said == "not_ready":
                raise
            if not self._helper_ok(deadline, s):
                code = self._down(key, "helper", pre_ok, "vision")
            else:
                code = "vision" if said == "vision" or self._strike(key) else "unavailable"
            if "unavailable" in (said, code):
                self._tell("cold")                         # after the check, which has the helper to itself
            raise Refused(code) from None
        vision_ms = int((time.time() - started) * 1000)
        by_picture = s["trailer_match"] == "reference" and look.trailers
        pictures = self._all_pictures([reference_file(t) for t in look.trailers], int(s["model_px"]), MIN_READ_SECONDS,
                                      deadline, s) if by_picture else None
        # 2. a question waiting in Charts goes first; 3. the model, alone: held at most MODEL_HOLD, never into the check's seconds
        reading.stand_back(self.lm, float(s["wait_for_charts"]), deadline - MIN_READ_SECONDS - PROBE_SECONDS - 1)
        wait = min(float(s["turn_seconds"]), deadline - time.time() - MIN_READ_SECONDS - PROBE_SECONDS)
        if wait < 0 or not self.turns.acquire_exclusive(model, wait):
            raise Refused("busy")                          # the model was at other work: no photo's fault
        try:
            t_model = time.time()
            hold = min(deadline - PROBE_SECONDS, t_model + MODEL_HOLD)
            got = self._call(model, first.system, first.content(small), first.schema, hold - time.time(), s["max_tokens"])
            form = first.check(got)
            if form is not None and not first.keys:
                form["which_trailer"] = NEITHER if form["what"] != "trailer" else self._which_trailer(
                    model, small, look, found, pictures, hold - time.time())
            model_ms = int((time.time() - t_model) * 1000)
        finally:
            self.turns.release_exclusive(model)
        if form is None:                                   # the check comes after the model was let go
            if not self._model_ok(model, deadline, s, first):
                raise Refused(self._down(key, "model", pre_ok, "model"))
            raise Refused("model" if got is not None or self._strike(key) else "unavailable")
        with self._lock:                                   # read: nothing is held against it any more
            self._strikes.pop(key, None)
            self._suspects.pop(key, None)
        out = {"form": form, "words_found": found, "vision_ms": vision_ms, "model_ms": model_ms}
        # 4. the product look, only when it was asked and the first form placed the photo nowhere
        if "product" in r["kinds"]:
            product, why, ms, ver = None, "skipped", 0, look.ver(s["look_px"], False, self.trade) if look.on else ""
            if form["what"] in LOOK_AFTER:
                why = "off"
                if look.on:
                    product, why, ms, ver = self._product_look(model, r["image"], look, deadline, s)
            out.update(product=product, product_why=why, product_ver=ver, product_ms=ms)
        return out


# ---------------------------------------------------------------------------------------------- the part
CODES = {"off": "see_off", "not_ready": "see_not_ready", "too_big": "see_too_big", "busy": "see_busy", "time": "see_time",
         "unavailable": "see_unavailable", "vision": "see_vision", "model": "see_model"}


def reader_of(hub):
    """The hub's one photo reader: every photo goes through it."""
    return hub.once("see", lambda: Reader(hub.cfg, hub.lm, hub.pack))


def health(hub):
    return {"see": reader_of(hub).status()}


def op_see_read(hub, body, audit):
    if not hub.allow("see", body.get("user"), settings(hub.cfg)["per_minute"]):
        raise OpError("rate_limited")
    try:
        out = reader_of(hub).read(body)
    except Refused as e:
        # a photo that cannot be read is that photo's own fault (see_bad), never "bad_request": the website takes that to
        # mean a hub without see_read, and rests asking for every photo
        raise OpError(CODES.get(str(e), "see_bad")) from None
    # bytes and milliseconds only: never a picture, the text on it, or anything that would tell what it showed
    audit.update({k: out.pop(k) for k in ("bytes", "vision_ms", "model_ms", "product_ms") if k in out})
    return out


def body_bytes(cfg):
    return {"see_read": reading.sealed_bytes(settings(cfg)["max_bytes"])}


def _start(hub):
    from . import see_learn, see_warm
    see_learn.tidy()
    return see_warm.start(hub)


def _arguments(parser):
    from . import see_cli
    see_cli.arguments(parser)


def _run(cfg, args):
    from . import see_cli
    return see_cli.run(cfg, args)


PART = Part(
    name="see", caller="app:zml", flag="see_only", ops={"see_read": op_see_read}, health=health,
    messages={
        "see_bad": "That photo could not be read.",
        "see_too_big": "That photo is too big for the hub computer.",
        "see_off": "Reading what photos show is turned off on the hub computer.",
        "see_not_ready": "The hub computer's photo reader is not set up yet (its text reader or its model).",
        "see_busy": "The hub computer is reading another photo. Try again in a moment.",
        "see_time": "There was not enough time left for the hub computer to read the photo.",
        "see_vision": "The hub computer's text reader could not read the photo.",
        "see_unavailable": "The hub computer cannot read photos right now (its model or text reader is not answering).",
        "see_model": "The hub computer's model did not read the photo.",
    },
    body_bytes=body_bytes, config=DEFAULTS, start=_start,
    commands=(Command("see", "the photo reader: status, build its text reader, add your own pictures, check it, try it on "
                             "photos of yours", run=_run, setup=_arguments),),
)
