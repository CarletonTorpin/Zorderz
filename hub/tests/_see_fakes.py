"""Stand-ins for the photo reader's tests: the text reader's helper, a model that also answers the reader's own check, a clock
that moves when it is told to, and a home folder and a pack of its own for each test."""
import base64
import hashlib
import json
import subprocess
import tempfile
import types
import unittest
from pathlib import Path

import _env
from _fakes import FakeLM

from zorderz_hub import names, see
from zorderz_hub.pack import Pack

JPEG = b"\xff\xd8\xff\xe0" + b"\x00" * 300
WORDS = ["Example Co", "Example Supply"]
LOOK = """
photo_look:
  label: The planter look
  about: planters on porches and steps
  trailers:
    - {key: big, label: The big one, words: [Example Co], look: a red one}
    - {key: small, words: [Example Co, Example Supply], look: a blue one, picture: small-one}
  kinds:
    - {key: porch, look: clay or metal on a porch}
    - {key: step, look: a pot on a step}
  questions:
    - key: state
      ask: is main_kind planted?
      options: [{key: planted, look: something grows in it}, {key: empty, look: only soil shows}]
      with_examples: {ask: "is main_kind planted? Look at the rim.", looks: {planted: leaves stand above the rim}}
    - key: pot
      ask: what the pot is made of.
      when: {state: [empty]}
      options: [{key: metal}, {key: wood}]
  examples:
    - {picture: example-1, words: Example 1 is planted.}
    - {picture: example-2, words: Example 2 is not planted.}
"""


def url(data=JPEG):
    return "data:image/jpeg;base64," + base64.b64encode(data).decode()


def req(**kw):
    return {"image": url(), "words": list(WORDS), "kinds": ["sign", "trailer", "paper"], "seconds": 18, **kw}


def form(what="yard_sign", standing="in_the_ground", paper_is="not_paperwork", has_sizes="not_paperwork", **kw):
    return {"what": what, "words_seen": [], "standing": standing, "paper_is": paper_is, "has_sizes": has_sizes, **kw}


TRAILER = form("trailer", "not_a_sign")
NOWHERE = form("none_of_these", "not_a_sign")
PRODUCT = {"main_kind": "porch", "kinds_seen": ["porch"], "count": 2, "state": "planted", "pot": "none"}


def copy_of(data, px):
    """The helper's redraw of a picture: another JPEG, which says what it was made of and how large it is."""
    return b"\xff\xd8\xff\xe0" + ("%s %s" % (px, hashlib.sha256(data).hexdigest())).encode()


def says(text):
    return types.SimpleNamespace(stdout=text.encode() if isinstance(text, str) else text, returncode=0)


class Helper:
    """`read` gives `lines` and a small copy, `shrink` the copy alone. bad: pictures it says it cannot read; hangs: pictures it
    never answers for; answer: what it prints instead for any picture but the check's own; well: is the check's own read?"""

    def __init__(self, lines=(), bad=(), hangs=(), answer=None, well=True):
        self.lines, self.bad, self.hangs, self.answer, self.well = list(lines), set(bad), set(hangs), answer, well
        self.calls = []

    def __call__(self, args, input=None, capture_output=True, timeout=None):
        self.calls.append({"args": args[1:], "input": input, "timeout": timeout})
        check = input == see.PROBE_JPEG
        if input in self.hangs or (check and not self.well):
            raise subprocess.TimeoutExpired("helper", timeout)
        if input in self.bad:
            return says('{"ok": false, "why": "picture"}\n')
        if self.answer is not None and not check:
            return says(self.answer)
        got = {"ok": True, "small": base64.b64encode(copy_of(input, args[2])).decode()}
        return says(json.dumps(dict(got, ms=1, lines=self.lines) if args[1] == "read" else got) + "\n")

    def asked(self, *args):
        return [c for c in self.calls if c["args"][:len(args)] == list(args)]


class SeeLM(FakeLM):
    """FakeLM, with the reader's own check (the form about the made-up picture) answered apart while the model is `healthy`."""
    healthy = True

    def __init__(self, *replies):
        super().__init__(*replies)
        self.checks = []

    def chat_full(self, model, system, user, sampling, schema=None, timeout=None, **kw):
        if isinstance(user, list) and any((x.get("image_url") or {}).get("url") == see.PROBE_URL for x in user):
            self.checks.append({"system": system, "user": user, "schema": schema, "sampling": sampling, "timeout": timeout, **kw})
            if not (self.healthy() if callable(self.healthy) else self.healthy):
                raise RuntimeError("offline")
            said = dict(NOWHERE, which_trailer="neither")
            return {"text": json.dumps({k: said[k] for k in schema["schema"]["required"]}), "ms": 1, "finish": "stop"}
        return super().chat_full(model, system, user, sampling, schema, timeout, **kw)


class Clock:
    """Stands in for the time module, and is a clock to call: it moves only when it is told to."""

    def __init__(self, now=1_800_000_000.0):
        self.now = self.start = now

    def __call__(self):
        return self.now

    time = monotonic = __call__

    def sleep(self, seconds):
        self.now += seconds

    @property
    def at(self):
        """Seconds since the test began, to the tenth."""
        return round(self.now - self.start, 1)


class Home(unittest.TestCase):
    """A home folder and a pack of its own for each test."""
    look = LOOK

    def setUp(self):
        self.d = Path(tempfile.mkdtemp(dir=_env.BASE))
        self.addCleanup(setattr, names, "HUB_HOME", names.HUB_HOME)
        names.HUB_HOME = self.d / "home"
        self.pack_dir = self.d / "pack"
        self.pack_dir.mkdir()
        (self.pack_dir / "catalog.yml").write_text(self.look)
        self.pack = Pack(company_name="Example Co", caption_description="a planter company", source=str(self.pack_dir))

    def reader(self, lm=None, run=None, **settings):
        return see.Reader({"see": {"mode": "on", "helper": "/bin/sh", **settings}}, lm or SeeLM(), self.pack,
                          run=run or Helper())

    def picture(self, *parts):
        """One of the business's own pictures, put in its place in the hub's folder. Its bytes say which it is."""
        f = names.HUB_HOME.joinpath("see", *parts)
        f.parent.mkdir(parents=True, exist_ok=True)
        f.write_bytes(b"\xff\xd8\xff\xe0" + "/".join(parts).encode())
        return f.read_bytes()

    def references(self):
        return [self.picture("reference", "big", "a.jpg"), self.picture("reference", "small-one", "b.jpeg")]

    def examples(self):
        return [self.picture("look", "example-1.jpg"), self.picture("look", "example-2.jpg")]

    def refused(self, r, body=None):
        with self.assertRaises(see.Refused) as e:
            r.read(req() if body is None else body)
        return str(e.exception)
