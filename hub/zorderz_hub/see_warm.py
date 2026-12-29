"""The photo reader's text reader, kept warm.

macOS lets its text recognition go cold after hours without use. The next read then takes far longer than the few seconds
a photo is given, or gets no answer at all, and every photo comes back "unavailable" until something wakes it. So one
thread in the hub's server (`serve`, never a command run by hand) uses it now and then:

  - soon after the server starts, and then whenever the text reader has not been used for see.warm_minutes (10; 0 = never), it
    runs the helper's `read` on a made-up picture, exactly as a photo is read but with far more time. A photo's own good
    read counts as use: the next beat is counted from it, so a beat is moved, never doubled;
  - when a photo finds the text reader cold (the helper hung, died or said its text reader failed), the reader tells the keeper
    (see.Reader._tell) and one warm-up starts as that read ends, so the photo's next try works. Asks made while one runs are
    served by it;
  - a warm-up that gets no answer is stopped and started again at once (WARM_TRIES): a first call that hangs is often never
    answered, while the next process is;
  - only while its helper is there: looked at again every LOOK_SECONDS, so building the helper needs no restart. The wall
    clock says when something was (after the computer slept, an overdue beat comes at the next look); how long something took
    is told by time.monotonic.

The match with the business's own photos (see_match.py) uses another part of Vision, through a tool of its own, and that is kept
warm in the same way on a beat of its own (match_beat), only while the match is in use. No photo waits for it: a match that is
cold or fails sends that photo's look the way it goes without one.

The picture has words on it: finding text and reading it may go cold apart, and a picture without words would wake only the
first. How many lines were read is kept, never what they said, and `see status` says so when it was none.

It is in nobody's way. It takes none of the reader's locks and no turn of the model, and never calls the model; it is one
thread, so one warm-up at a time; whatever goes wrong is caught and looked at again later; stop() sets a mark and returns. A
warm-up may run beside a photo's read on purpose: each helper is a process of its own, and making the photo wait would only
turn "tried and failed" into "waited and failed".

HUB_HOME/see/text-reader.json (0600) keeps times, milliseconds and a word for how it is, for `see status`; it is written again
every KEEP_SECONDS, so that a file nobody writes any more is known for one. Log lines go to standard error: the first warm-up
after a start, a change, a slow one; at most LINES_A_DAY a day, none for an ordinary beat.
"""
import json
import os
import subprocess
import sys
import threading
import time

from . import HUB_VERSION, see
from .reading import Refused

FIRST_DELAY = 5.0                       # seconds after the server starts: out of the start's own way
WARM_TRIES = (40.0, 40.0, 120.0)        # what each try of one warm-up is given
LOOK_SECONDS = 30.0                     # the longest the thread waits before it looks at its clock and the helper again
MATCH_WARM_SECONDS = 60.0               # what the match's picture tool is given
SLOW_SECONDS = 2.0                      # a warm-up this slow says the text reader had gone cold (warm: a tenth of a second)
LINES_A_DAY = 20
KEEP_SECONDS = 300.0
STATE_FILE = "text-reader.json"
STATE_MAX = 8192                        # bytes: the file is under 400; anything larger is not ours
TIMES = ("started", "every", "warmed", "ms", "used", "tried", "trying", "fails", "saved", "match_at", "match_ms")
WARM_JPEG = (see.SAMPLES / "words.jpg").read_bytes()        # a made-up picture: two lines of large print


def every_seconds(s):
    """see.warm_minutes in seconds: 0 = never; otherwise at least a minute."""
    m = float(s["warm_minutes"])
    return max(60, int(m * 60)) if m > 0 else 0


def _say(text):
    print("%s photo reader: %s" % (time.strftime("%Y-%m-%d %H:%M:%S"), text), file=sys.stderr, flush=True)


def _span(seconds):
    n = max(0, int(seconds))
    for size, word in ((172800, 86400), "day"), ((7200, 3600), "hour"), ((60, 60), "minute"):
        if n >= size[0]:
            n //= size[1]
            return "%d %s%s" % (n, word, "" if n == 1 else "s")
    return "%d second%s" % (n, "" if n == 1 else "s")


def _ago(seconds):
    return "just now" if seconds < 5 else _span(seconds) + " ago"


def _took(ms):
    return ("%.2f s" if ms < 1000 else "%.1f s") % (ms / 1000)


def _running(pid):
    """Is there a process of this number here? (It may have gone to another since: KEEP_SECONDS is looked at too.)"""
    if not isinstance(pid, int) or isinstance(pid, bool) or pid <= 0:
        return False
    try:
        os.kill(pid, 0)                          # signal 0: asks only, sends nothing
        return True
    except PermissionError:
        return True
    except (OSError, OverflowError):
        return False


class Keeper:
    def __init__(self, reader, clock=time.time, say=None, mono=time.monotonic):
        self.r, self.clock, self.mono, self.say = reader, clock, mono, say or _say
        self._wake = threading.Event()           # something to do before the wait is over: a photo asked, or stop()
        self._stopping = False
        self._asked = False                      # a photo's read found the text reader cold
        self._thread = None
        self.started = clock()
        self.every = every_seconds(reader.s)
        self.state = ""                          # "" (not tried yet) | warm | cold | failing | not_ready
        self.why = ""
        self.warmed = 0.0                        # the last good warm-up's end, how long it took, how many lines it read
        self.ms = 0
        self.lines = 0
        self.fails = 0                           # warm-ups failed in a row
        self.trying = 0.0                        # the running warm-up's start; 0 when none runs
        self._used = 0.0                         # a photo's last good text read
        self._tried = 0.0                        # the last warm-up's end, good or not
        self._kept, self._kept_at = None, 0.0    # what the file says now, and since when
        self._day, self._said = 0.0, 0           # the log's day, and its lines so far
        self._photo_said = 0.0                   # when it last said that a photo fails though the text reader is warm
        self.match = ""                          # the match's picture tool: "" (not in use) | warm | failing
        self.match_at = 0.0                      # when it was last run, for a photo or by the keeper
        self.match_ms = 0                        # how long the keeper's last run of it took

    # ---- told by the reader, in a photo's own thread: a mark each, nothing waited for
    def used(self):
        self._used = self.clock()

    def cold(self):
        self._asked = True
        self._wake.set()

    def matched(self):
        self.match_at = self.clock()

    # ---- the thread
    def start(self):
        if self._thread is None:
            self._thread = threading.Thread(target=self._loop, name="see-warm", daemon=True)
            self._thread.start()

    def stop(self):
        self._stopping = True
        self._wake.set()

    def _loop(self):
        wait = FIRST_DELAY
        while not self._stopping:
            self._wake.wait(wait)
            if self._stopping:
                return
            try:
                wait = self.step()
            except Exception as e:               # noqa: BLE001 -- nothing here may end the thread, nor make it spin
                wait = LOOK_SECONDS
                if self.why != type(e).__name__:
                    self.why = type(e).__name__
                    self._log("the keeper itself failed (%s); looked at again shortly" % self.why)

    def step(self):
        """One look: a warm-up if one is due or a photo asked for it. Returns the seconds to the next look."""
        self._wake.clear()
        asked, self._asked = self._asked, False
        s, there = self.r.s, see.helper_state(self.r.s)
        if there != "ready":
            if (self.state, self.why) != ("not_ready", there):
                self.state, self.why = "not_ready", there
                self._log("the text reader is not kept warm: " + _not_ready(there))
            self._save()
            return LOOK_SECONDS
        now = self.clock()
        # a clock set back since: used, and warmed, just now, not hours from now
        self._used, self.warmed = min(self._used, now), min(self.warmed, now)
        idle = now - max(self._tried, self._used)
        if self.state in ("cold", "failing") and self._used > self._tried:
            self.state, self.why, self.fails = "warm", "", 0
            self._log("the text reader is warm again (a photo was read)")
        # a clock set back since the last warm-up (idle under 0) is a beat due, not hours without one
        if not asked and self.state not in ("", "not_ready") and 0 <= idle < self.every:
            self.match_beat()
            self._save()
            return min(LOOK_SECONDS, max(1.0, self.every - idle))
        self.warm_up(s, asked)
        self.match_beat()
        self._save()
        return min(LOOK_SECONDS, self.every)

    def match_beat(self):
        """The match's picture tool, run on the keeper's own picture when nothing used it for `every` seconds. Its numbers go
        nowhere, and it never raises."""
        if self.state != "warm" or self._stopping:
            return                               # Vision is asleep or in trouble: the text reader first
        try:
            m = self.r.matcher()
            on = self.r.s["match"] == "on" and m.state(self.r.source.look()) == "ready"
        except Exception:                        # noqa: BLE001
            on = False
        if not on:
            self.match = ""
            return
        now = self.clock()
        self.match_at = min(self.match_at, now)  # a clock set back since
        if self.match and now - self.match_at < self.every:
            return
        t0, was = self.mono(), self.match
        try:
            # another version of the tool than the photos were read with answers too, and is of no use
            self.match = "warm" if m.prints(WARM_JPEG, MATCH_WARM_SECONDS)[0] == m.learned().made else "failing"
        except Exception:                        # noqa: BLE001
            self.match = "failing"
        self.match_at, self.match_ms = self.clock(), max(0, int(round((self.mono() - t0) * 1000)))
        if self.match != was or self.match_ms >= SLOW_SECONDS * 1000:
            self._log("the match's picture tool %s (%s)" % (
                "is warm" if self.match == "warm" else "gave no numbers for the hub's own picture, or another version's: photos are "
                "read without the match meanwhile", _took(self.match_ms)))

    def _try(self, s, seconds):
        """One try: (it answered, why not, how many lines it read)."""
        try:
            got = self.r._helper(["read", str(int(s["model_px"]))], WARM_JPEG, seconds, s).get("lines")
        except Refused as e:                     # a hang is known by what the refusal was raised from
            return False, "timeout" if isinstance(e.__context__, subprocess.TimeoutExpired) else "failed", 0
        except Exception:                        # noqa: BLE001
            return False, "failed", 0
        if not isinstance(got, list):
            return False, "failed", 0
        # none, or something else than is written there, is no failure; and what they say goes no further than this line
        return True, "", sum(isinstance(x, str) and bool(x.strip()) for x in got)

    def warm_up(self, s, asked=False):
        """The helper's `read` on the keeper's own picture, up to three tries when it gets no answer."""
        self.trying = self.clock()
        last = max(self.warmed, self._used)
        idle = ", after %s without use" % _span(self.trying - last) if last and self.trying - last >= 1 else ""
        self._save()
        t0, ok, why, read = self.mono(), False, "failed", 0
        for seconds in WARM_TRIES:
            ok, why, read = self._try(s, seconds)
            if ok or why != "timeout" or self._stopping:
                break
        now, ms, was = self.clock(), max(0, int(round((self.mono() - t0) * 1000))), self.state
        if ok:
            self.state, self.why, self.fails, self.warmed, self.ms, self.lines = "warm", "", 0, now, ms, read
            slow = ms >= SLOW_SECONDS * 1000
            if was != "warm" or slow:
                self._log("the text reader is warm%s (%s)%s%s" % (
                    " again" if was in ("cold", "failing") or slow and last else "", _took(ms), idle if slow else "",
                    "; a photo found it cold" if asked and slow else ""))
            elif asked and not 0 <= now - self._photo_said < 86400:
                self._photo_said = now           # that photo's own trouble, then: said once a day, not at its every try
                self._log("a photo got no answer from the text reader, though it is warm (%s)" % _took(ms))
        else:
            self.fails += 1
            self.state, self.why = ("cold" if why == "timeout" else "failing"), why
            if was != self.state or self.fails == 1:
                self._log("the text reader is %s%s; photos wait, and it is tried again every %s and when a photo asks" % (
                    "cold: a warm-up got no answer in %d s" % sum(WARM_TRIES) if why == "timeout" else
                    "failing: the helper could not read the hub's own made-up picture", idle, _span(self.every)))
        self._tried, self.trying = now, 0.0
        self._asked = False                      # asked while this one ran: served by it
        self._save()

    # ---- what is kept and said
    def _save(self):
        """The state file, when there is something new or every KEEP_SECONDS. One that cannot be written stops nothing."""
        new = {"started": self.started, "every": self.every, "state": self.state, "why": self.why, "warmed": self.warmed,
               "ms": self.ms, "used": self._used, "tried": self._tried, "trying": self.trying, "fails": self.fails,
               "lines": self.lines, "match": self.match, "match_at": self.match_at, "match_ms": self.match_ms}
        now = self.clock()
        if new == self._kept and 0 <= now - self._kept_at < KEEP_SECONDS:
            return
        try:
            f = see.home() / STATE_FILE
            f.parent.mkdir(parents=True, exist_ok=True)
            tmp = f.with_name(f.name + ".new")
            tmp.write_text(json.dumps(dict(new, hub=HUB_VERSION, pid=os.getpid(), saved=now)) + "\n")
            os.chmod(tmp, 0o600)
            os.replace(tmp, f)
            self._kept, self._kept_at = new, now
        except OSError:
            pass

    def _log(self, text):
        now = self.clock()
        if not 0 <= now - self._day < 86400:
            self._day, self._said = now, 0
        self._said += 1
        if self._said > LINES_A_DAY:
            return
        if self._said == LINES_A_DAY:
            text += " (no more lines on this for a day; `see status` says how it is)"
        try:
            self.say(text)
        except Exception:                        # noqa: BLE001
            pass


def start(hub):
    """The keeper of the hub's one photo reader, started; None while the reader is turned off or warm_minutes is 0."""
    reader = see.reader_of(hub)
    if reader.s["mode"] != "on" or not every_seconds(reader.s):
        return None
    reader.keeper = k = Keeper(reader)
    k.start()
    return k


# ---- for `see status`
def _not_ready(why):
    return "its helper is not ready (%s)" % (why.replace("_", " ") if why in ("missing", "stale", "not_available") else "unknown")


def read_state():
    """What the server's keeper last wrote; None when there is nothing usable, nor when something else than a small ordinary
    file stands there."""
    f = see.home() / STATE_FILE
    try:
        if not f.is_file():
            return None
        with open(f, "rb") as h:
            raw = h.read(STATE_MAX + 1)
        j = json.loads(raw.decode("utf-8")) if len(raw) <= STATE_MAX else None
    except (OSError, ValueError, RecursionError):
        return None
    if not isinstance(j, dict) or not isinstance(j.get("state"), str):
        return None
    for k in TIMES:
        v = j.get(k)
        j[k] = v if isinstance(v, (int, float)) and not isinstance(v, bool) and 0 <= v < 1e12 else 0
    return j if j["saved"] else None


def match_line(j, now=None):
    """What the keeper knows of the match's picture tool, for `see status`; "" when it knows nothing."""
    now = time.time() if now is None else now
    if not j or not _heard(j, now) or j.get("match") not in ("warm", "failing") or not j["match_at"]:
        return ""
    if j["match"] == "failing":
        return "; its picture tool FAILED on the hub's own picture %s" % _ago(now - j["match_at"])
    return "; its picture tool is warm (last used %s)" % _ago(now - j["match_at"])


def _heard(j, now):
    """Is what the file says still so? Not when the process that wrote it is gone, nor when it has written nothing for longer
    than it ever leaves the file alone."""
    longest = sum(WARM_TRIES) + LOOK_SECONDS if j["trying"] else KEEP_SECONDS + 4 * LOOK_SECONDS
    return _running(j.get("pid")) and now - j["saved"] <= longest


def line(cfg, now=None):
    """`see status`'s one line about it, from what the hub's server last wrote. Of a server that is gone it says only what was,
    never how things are."""
    now = time.time() if now is None else now
    j = read_state()
    head = "Text reading: "
    s = see.settings(cfg)
    if s["mode"] != "on" or not every_seconds(s):
        return head + "not kept warm: %s." % ("see.warm_minutes is 0" if s["mode"] == "on" else "the photo reader is off (see.mode)")
    if not j:
        return head + "not warmed yet (the hub's server does it a few seconds after it starts)."
    good = max(j["warmed"], j["used"])
    last = "; last good " + _ago(now - good) if good else ""
    if not _heard(j, now):
        return head + "not known: the hub's server may not be running (last heard from %s)%s." % (
            _ago(now - j["saved"]), last)
    if j["state"] == "not_ready":
        return head + "not kept warm: %s." % _not_ready(j.get("why"))
    if j["trying"]:
        text = "being warmed now, for %s (a cold start can take over 30 s)%s" % (_span(now - j["trying"]), last)
    elif j["state"] in ("cold", "failing"):
        text = "%s, %s%s%s; photos wait meanwhile, and the hub tries again by itself" % (
            "COLD: a warm-up got no answer in %d s" % sum(WARM_TRIES) if j["state"] == "cold" else
            "FAILING: the helper could not read the hub's own made-up picture", _ago(now - j["tried"]),
            " (%d in a row)" % j["fails"] if j["fails"] > 1 else "", last)
    elif j["state"] == "warm" and good:
        photo = "last used by a photo %s; " % _ago(now - j["used"]) if j["used"] > j["warmed"] else ""
        beat = "last warmed %s, in %s" % (_ago(now - j["warmed"]), _took(j["ms"])) if j["warmed"] else "not warmed yet"
        none = ", but it read no words on its own picture" if j["warmed"] and j.get("lines") == 0 else ""
        text = "warm; %s%s%s (every %s when no photo is read)" % (photo, beat, none, _span(j["every"]))
    else:
        text = "not warmed yet"
    return head + text + "."
