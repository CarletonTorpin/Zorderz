"""The hub's parts: what a module adds to the hub, declared in one place by the module itself.

Charts is the hub's own work (ops.py). Everything else the hub does for the website is a PART: a narrow door on
the sealed channel with one caller, one block, its own ops, and none of the store's rights. A module describes its
part with one object:

    from .parts import Command, OpError, Part

    PART = Part(name="notes", caller="app:znotes", flag="notes_only", ops={"note_read": op_note_read},
                health=health, messages={"note_bad": "That note could not be read."})

and the hub does the rest: access.py reads the caller's block, ops.py answers its ops and its `health`, server.py
lets its larger requests in, config.py knows its settings, __main__.py offers its commands and starts what runs
beside the server, and the import hands it the customers' points while they are still in memory. Nothing else has to be edited to add
a part, and a hub without a part's module works as before.

What a part can rely on, and what holds for every part whatever it declares (access.parse, ops.Hub.dispatch):

  * its block is answered by its own ops and its own `health` only; no other handler of the hub is ever reached;
  * its ops never ride an ordinary block, a bot, another app or the scheduled job;
  * its block holds no right to anything of the store's: no figures, no scope, no names, no line items;
  * a caller that is bound to its block (the default) gets nothing without it, and a block this hub does not know is
    refused rather than read as an ordinary one.

A part's handlers are `fn(hub, body, audit) -> dict`; `body["_access"]` is the parsed block. They refuse with
OpError(code), where the code is one of the hub's own or one in the part's `messages`.
"""
import copy
import importlib
import json
import re
import sys
import threading
from dataclasses import dataclass, field

# The modules that may bring a part, in the order their commands are listed. One that is not in this hub is left out
# without a word; one that is here and can't be loaded is named on stderr and left out (its caller then gets nothing).
MODULES = ("agg", "notes", "photos", "pv_scrub", "see", "gates", "walkfacts", "mail")

NAME = re.compile(r"^[a-z][a-z0-9_]{0,30}$")
FLAG = re.compile(r"^[a-z][a-z0-9]{0,30}(?:_[a-z0-9]+)*_only$")
CALLER = re.compile(r"^(?:ui|app:[a-z0-9_-]{1,40})$")
TABLE = re.compile(r"^[a-z][a-z0-9_]{0,40}_clean$")
COMMAND = re.compile(r"^[a-z][a-z0-9-]{0,30}$")
# the hub's own narrow blocks (access.py) and its own bound caller
HUB_FLAGS = frozenset({"survey_only", "public_only", "assistant_only"})
HUB_CALLERS = frozenset({"app:ai-workspace"})


class OpError(Exception):
    """An op's refusal: a short code whose plain sentence is in ops.MESSAGES or in a part's `messages`."""

    def __init__(self, code):
        super().__init__(code)
        self.code = code


class PartError(Exception):
    """A part that is not declared as it has to be. It is left out of the hub; the reason is for the developer."""


@dataclass(frozen=True)
class Command:
    """One command of a part: `python -m zorderz_hub <name> ...`. `setup(parser)` adds its arguments, `run(cfg, args)`
    returns the exit code. `loose`: plain words left over after an option are appended to `args.args` (a question typed
    without quotes; argparse before Python 3.12 does not take them)."""
    name: str
    help: str
    run: object
    setup: object = None
    loose: bool = False


@dataclass(frozen=True)
class Part:
    name: str                                       # unique; also its section in the hub's settings
    caller: str = ""                                # "app:<slug>", "ui" (the person at the screen) or "" (commands only)
    flag: str = ""                                  # "<word>_only": the block is this part's when it is true
    ops: dict = field(default_factory=dict)         # {wire op: fn(hub, body, audit) -> dict}
    health: object = None                           # fn(hub) -> dict, merged into {"status", "hub_version"}
    messages: dict = field(default_factory=dict)    # {error code: plain sentence}
    bound: object = None                            # None: true for an app, false for "ui". True: denied without the flag
    extra: object = None                            # fn(raw block) -> {key: value} also kept in the parsed block
    body_bytes: object = None                       # {op: bytes} or fn(cfg) -> {op: bytes}: larger sealed requests
    config: object = None                           # its settings section's defaults (a dict)
    commands: tuple = ()                            # Command objects
    start: object = None                            # fn(hub) beside the server -> object with stop(), or None
    at_import: object = None                        # fn(cfg, placed) -> ({"<x>_clean": DataFrame}, meta dict)
    finish: object = None                           # fn(started, op) after every reply to this part's block

    @property
    def is_bound(self):
        return self.caller != "ui" if self.bound is None else bool(self.bound)


_lock = threading.RLock()
_parts = {}                      # name -> Part, in the order they came
_problems = []                   # [(module, short reason)]
_loaded = False


# ---------------------------------------------------------------- registering
def _check(p, known):
    """PartError when `p` can't stand beside the parts in `known` (or at all)."""
    if not isinstance(p, Part):
        raise PartError("PART is not a parts.Part")
    if not NAME.match(str(p.name)):
        raise PartError(f"bad name {p.name!r}")
    if p.name in known:
        raise PartError(f"there is already a part named {p.name}")
    if not p.caller:
        if p.flag or p.ops or p.health or p.extra or p.body_bytes or p.finish:
            raise PartError(f"{p.name}: a block needs a caller")
    else:
        if not CALLER.match(str(p.caller)) or p.caller in HUB_CALLERS:
            raise PartError(f"{p.name}: bad caller {p.caller!r}")
        if not FLAG.match(str(p.flag)) or p.flag in HUB_FLAGS:
            raise PartError(f"{p.name}: bad flag {p.flag!r}")
        if p.caller == "ui" and p.is_bound:
            raise PartError(f"{p.name}: the person at the screen has a block of their own; bound must be False")
    own = _hub_ops()
    for op, fn in dict(p.ops).items():
        if not NAME.match(str(op)) or op == "health" or not callable(fn):
            raise PartError(f"{p.name}: bad op {op!r}")
        if op not in own and any(op in q.ops for q in known.values()):
            raise PartError(f"{p.name}: another part has the op {op}")
    for q in known.values():
        if p.flag and q.flag == p.flag:
            raise PartError(f"{p.name}: {q.name} has the flag {p.flag}")
        if p.caller and q.caller == p.caller and (p.is_bound or q.is_bound):
            raise PartError(f"{p.name}: {q.name} has the caller {p.caller}")
    hub_words = _hub_messages()
    for code, text in dict(p.messages).items():
        if not NAME.match(str(code)) or not isinstance(text, str) or not text.strip():
            raise PartError(f"{p.name}: bad message {code!r}")
        said = hub_words.get(code) or next((q.messages[code] for q in known.values() if code in q.messages), None)
        if said is not None and said != text:
            raise PartError(f"{p.name}: the code {code} already means something else")
    taken = {c.name for q in known.values() for c in q.commands}
    for c in p.commands:
        if not isinstance(c, Command) or not COMMAND.match(str(c.name)) or not callable(c.run) or c.name in taken:
            raise PartError(f"{p.name}: bad command {getattr(c, 'name', c)!r}")
        taken.add(c.name)
    for name in ("health", "extra", "start", "at_import", "finish"):
        fn = getattr(p, name)
        if fn is not None and not callable(fn):
            raise PartError(f"{p.name}: {name} is not a function")
    if p.config is not None and not isinstance(p.config, dict):
        raise PartError(f"{p.name}: config is not a section")
    if p.body_bytes is not None and not (callable(p.body_bytes) or isinstance(p.body_bytes, dict)):
        raise PartError(f"{p.name}: body_bytes is neither a dict nor a function")


def _hub_ops():
    from . import access
    return access.ALL_OPS


def _hub_messages():
    from . import ops
    return ops.MESSAGES


def register_ops(module):
    """Take in what `module` declares as PART: one Part, or a tuple of them. Returns the parts taken in; all of them
    or none. PartError says what is wrong with the declaration."""
    got = getattr(module, "PART", None)
    found = tuple(got) if isinstance(got, (list, tuple)) else ((got,) if got is not None else ())
    if not found:
        raise PartError(f"{getattr(module, '__name__', module)} declares no PART")
    with _lock:
        known = dict(_parts)
        for p in found:
            _check(p, known)
            known[p.name] = p
        for p in found:
            _parts[p.name] = p
    return found


def unregister(name):
    """Take a part off again (tests)."""
    with _lock:
        _parts.pop(name, None)


def _problem(module, why):
    _problems.append((module, why))
    print(f"zorderz-hub: the part '{module}' is left out: {why}", file=sys.stderr, flush=True)


def load():
    """Load every part this hub has, once. A part that can't be loaded never stops the hub."""
    global _loaded
    if _loaded:
        return
    with _lock:
        if _loaded:
            return
        _loaded = True
        for m in MODULES:
            full = f"{__package__}.{m}"
            try:
                module = importlib.import_module(full)
            except ModuleNotFoundError as e:
                if e.name != full:
                    _problem(m, f"it needs the module {e.name}")
                continue
            except Exception as e:                           # noqa: BLE001
                _problem(m, type(e).__name__)
                continue
            try:
                register_ops(module)
            except PartError as e:
                _problem(m, str(e))


# ---------------------------------------------------------------- asking
def registered():
    """The parts of this hub, as a tuple."""
    load()
    with _lock:
        return tuple(_parts.values())


def get(name):
    """The part by that name, or None."""
    if not isinstance(name, str) or not name:
        return None
    load()
    return _parts.get(name)


def problems():
    """[(module, why)]: the parts this hub has and could not load."""
    load()
    return list(_problems)


def own_ops():
    """The op names that belong to parts alone (never one of the hub's own): refused in every ordinary block."""
    hub_ops = _hub_ops()
    return {op for p in registered() for op in p.ops if op not in hub_ops}


def message(code):
    """A part's sentence for an error code, or None."""
    for p in registered():
        if code in p.messages:
            return p.messages[code]
    return None


# ---------------------------------------------------------------- access.py: whose block is this?
def _is_flag(key, value):
    return isinstance(key, str) and key.endswith("_only") and value is not None and value is not False


def block_of(raw, caller):
    """Which part a sealed `access` block belongs to: None (an ordinary block, or one of the hub's own narrow ones),
    a Part, or False (deny). A flag no part here knows, two flags at once, a flag that is not exactly true, a flag with
    another caller, and a bound caller without its flag are all False."""
    flags = [k for k, v in raw.items() if _is_flag(k, v)]
    theirs = [k for k in flags if k not in HUB_FLAGS]
    if not theirs:
        return False if any(p.is_bound and p.caller == caller for p in registered() if p.caller) else None
    if len(flags) != 1 or raw[theirs[0]] is not True:
        return False
    part = next((p for p in registered() if p.flag == theirs[0]), None)
    return part if part is not None and part.caller == caller else False


def extra_of(part, raw):
    """The further keys a part keeps from its raw block; {} when it wants none or can't read them."""
    if part.extra is None:
        return {}
    try:
        got = part.extra(raw)
    except Exception:                                         # noqa: BLE001 -- unreadable: nothing extra is kept
        return {}
    return dict(got) if isinstance(got, dict) else {}


# ---------------------------------------------------------------- server.py: larger requests
def body_limits(cfg):
    """{op: bytes} for the ops whose sealed request may be larger than limits.body_bytes."""
    out = {}
    for p in registered():
        if p.body_bytes is None:
            continue
        try:
            got = p.body_bytes(cfg) if callable(p.body_bytes) else p.body_bytes
            out.update({op: int(n) for op, n in dict(got).items() if op in p.ops and int(n) > 0})
        except Exception:                                     # noqa: BLE001 -- the ordinary limit holds then
            continue
    return out


# ---------------------------------------------------------------- config.py: settings
def config_defaults():
    """{part name: its settings section}, for the parts that declare one."""
    return {p.name: json.loads(json.dumps(p.config)) for p in registered() if p.config is not None}


# ---------------------------------------------------------------- the import
def import_tables(cfg, placed):
    """What the parts make of the customers' points at an import: ({table: DataFrame}, {part name: meta}).

    `placed` is [(customer_key, jobs, point)], `point` being the place index's answer or None. The points exist only
    here: what a part returns holds counts, never a place of one customer, and the store refuses a column whose name
    suggests an identity. A part that fails is a line in the meta and never fails the import."""
    from . import store
    tables, meta = {}, {}
    for p in registered():
        if p.at_import is None:
            continue
        try:
            got, said = p.at_import(cfg, copy.copy(placed))
            got = dict(got or {})
            for name, frame in got.items():
                if not TABLE.match(str(name)) or name in store.REQUIRED or name in tables:
                    raise PartError("bad table name")
                if store.identity_columns(frame):
                    raise PartError("identity-looking column")
            tables.update(got)
            meta[p.name] = said if isinstance(said, dict) else {}
        except Exception as e:                                # noqa: BLE001
            meta[p.name] = {"error": type(e).__name__}
    return tables, meta


# ---------------------------------------------------------------- __main__.py: commands and what runs beside the server
def commands():
    """Every part's commands, as a tuple."""
    return tuple(c for p in registered() for c in p.commands)


def start_all(hub):
    """Start what the parts run beside the server. Returns what has to be stopped again; one that can't start is a
    line on stderr."""
    out = []
    for p in registered():
        if p.start is None:
            continue
        try:
            keeper = p.start(hub)
        except Exception as e:                                # noqa: BLE001
            print(f"zorderz-hub: '{p.name}' did not start beside the server ({type(e).__name__})", file=sys.stderr,
                  flush=True)
            continue
        if keeper is not None:
            out.append(keeper)
    return out


def stop_all(keepers):
    for k in keepers:
        try:
            k.stop()
        except Exception:                                     # noqa: BLE001 -- the server is ending either way
            pass
