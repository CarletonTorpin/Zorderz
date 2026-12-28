"""What the hub's readers share. A note (notes.py), a photo of a form (photos.py), what a photo shows (see.py) and free
text on its way to somebody who may not see names (pv_scrub.py) are each read by the local model on this computer, never
by a service outside it. Each is a part of the hub (parts.py), off until the business turns it on.

They keep the same rules: one deadline for the whole request; a question typed in Charts goes first; the model's answer
is held to a closed shape and anything else is refused; and nothing that was read is kept, logged or said in an error.
"""
import json
import re
import threading
import time


class Refused(ValueError):
    """A reader's refusal in one short word ("off", "bad", "busy", "time", "model" ...). The part turns it into an error
    code of its own. It never holds anything of what was sent or read."""


# One photo of a form, or one batch of free text, at a time in the model.
MODEL_SLOT = threading.Semaphore(1)


def settings(cfg, name, defaults, zero_is_off=()):
    """A part's section of the hub's settings over its defaults.

    mode is "on" only when the settings say exactly that. A number nobody can read, or one of zero or less, is the
    default (0 or false turns off what `zero_is_off` names): a slip in the settings is never a failure blamed on every
    note or photo."""
    s = dict(defaults)
    raw = cfg.get(name) if isinstance(cfg, dict) else None
    if isinstance(raw, dict):
        s.update({k: v for k, v in raw.items() if k in defaults})
    for k, d in defaults.items():
        if isinstance(d, bool):
            s[k] = s[k] if isinstance(s[k], bool) else d
        elif isinstance(d, (int, float)):
            s[k] = _amount(s[k], d, k in zero_is_off)
        elif isinstance(d, str) and not isinstance(s[k], str):
            s[k] = d
    s["mode"] = "on" if s.get("mode") == "on" else "off"
    return s


def _amount(v, default, zero_ok):
    if isinstance(v, bool):
        v = -1 if v else 0
    try:
        x = float(v)
    except (TypeError, ValueError):
        return default
    if not (0 < x < 1e9 or (x == 0 and zero_ok)):          # not a number at all compares false too
        return default
    return int(x) if x == int(x) else x


def model_of(s, lm):
    """The model a reader asks: its own setting, else the hub's caption model, else the backup. "" when none is set."""
    for name in (s.get("model"), getattr(lm, "caption_model", ""), getattr(lm, "backup_model", "")):
        if isinstance(name, str) and name.strip():
            return name.strip()
    return ""


def trade(pack):
    """The business in a few words, for a model's instructions: the pack's profile.yml charts.caption_description ("an
    outdoor furniture company"), else "a company"."""
    said = " ".join(str(getattr(pack, "caption_description", "") or "").split()).rstrip(".")
    return said[:160] if said else "a company"


def json_object(text):
    """The one JSON object in a model's reply; words or a code fence around it are passed over. None when there is none."""
    t = str(text or "").strip()
    fenced = re.search(r"```(?:json)?\s*(\{.*\})\s*```", t, re.S)
    if fenced:
        t = fenced.group(1)
    a, b = t.find("{"), t.rfind("}")
    if a < 0 or b <= a:
        return None
    try:
        j = json.loads(t[a:b + 1])
    except (ValueError, RecursionError):
        return None
    return j if isinstance(j, dict) else None


def stand_back(lm, seconds, until):
    """A question typed in Charts goes first: wait while one waits for the model, at most `seconds`, never past `until`."""
    held = time.time()
    while getattr(lm, "waiting", 0) > 0 and time.time() < until and time.time() - held < seconds:
        time.sleep(0.25)


def seconds_of(raw):
    """How long the website says it can still wait; 0 when it did not say."""
    if isinstance(raw, bool):
        return 0.0
    try:
        x = float(raw or 0)
    except (TypeError, ValueError):
        return 0.0
    return x if 0 < x < 1e6 else 0.0


def number(v, top):
    """A positive number no bigger than `top`, to two places; None for anything else."""
    if isinstance(v, bool):
        return None
    try:
        x = float(v)
    except (TypeError, ValueError):
        return None
    return round(x, 2) if 0 < x <= top else None


def plain(x):
    """A number as it is written: 12, 5.5, 22.25."""
    return ("%.2f" % x).rstrip("0").rstrip(".")


def sealed_bytes(raw):
    """How large the sealed request may be that brings `raw` bytes of pictures. They travel as base64 inside JSON, and the
    envelope writes that as base64 once more; the rest is room for the other fields."""
    return int(raw) * 16 // 9 + 256 * 1024
