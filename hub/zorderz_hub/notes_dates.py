"""The days a note names, worked out by rule.

Counting days is arithmetic: a rule gets it right every time, a model does not. So every day a note names is found and
dated here; the model is shown those dates and judges only whether the note means a reminder (notes.SYSTEM), and
notes.decide() keeps its answer to a day the note names.

The rules, all counted from the day the note was WRITTEN, not the day it is read:
  - "Friday", "on Fri", "by Fri", "this Friday": the coming one (a week on when it is that day today);
  - "next Friday": that day in next week (weeks start on Monday);
  - "next week": next Monday; "this week", "end of the week": Friday (today from Friday on);
  - "weekend": Saturday; "end of the month": its last day; "next month": its first day; "in 6 months";
  - "December 15", "15th of December", "on 12/15", "12/15/2026": this year's, else the next year that has it;
  - "in 3 days", "in two weeks", "a week from today"; "today", "tonight", "this afternoon", "end of day", "EOD";
  - "tomorrow" (and how it is often misspelt), "the day after tomorrow"; "on the 4th": this month's, else the next;
  - "before Christmas", "by the holidays", "by New Year's", and the days the business's pack adds (read_holidays), but
    only after a word that makes them a day: "Christmas lights" is none.

A note is free writing, so what only looks like a day is left alone:
  - "later", "after lunch" are not days; "last Friday", "every Friday", "since Monday" are not days to come;
  - a fraction is a size: "by 1/4 inch", "on 3/4 spacing", "off by 1/8" (halves to sixty-fourths, unless a year
    follows; and nothing followed by inch, ft, mm or x);
  - an ordinal is a day only when nothing it counts follows: "on the 3rd" yes, "the 3rd window" no;
  - "may", "march" and "mar" are months only with a suffix, a year, or on / by / before / due / of in front ("order 2
    may be 3 rolls"); "sat", "sun" and "wed" alone are words, not days.

A deadline is kept as one: "by X", "due X", "no later than X" is X; "before X" is the day before X, never before the day
the note was written. "until X" is no deadline ("away until Friday").

find() returns the days in the note's order: {"words", "date", "deadline": "by" | "before" | "", "kind": "near" | "day"},
"near" being today, tonight, tomorrow and the like. strong() says which one a rule may set when the model saw none.
"""
import datetime as dt
import re

DAYS = {"mon": 1, "tue": 2, "wed": 3, "thu": 4, "fri": 5, "sat": 6, "sun": 7}
MONTHS = {"jan": 1, "feb": 2, "mar": 3, "apr": 4, "may": 5, "jun": 6, "jul": 7, "aug": 8, "sep": 9, "oct": 10,
          "nov": 11, "dec": 12}
NUMS = {"a": 1, "an": 1, "one": 1, "two": 2, "three": 3, "four": 4, "five": 5, "six": 6, "seven": 7, "eight": 8,
        "nine": 9, "ten": 10, "twelve": 12, "a couple": 2, "a couple of": 2, "couple": 2, "couple of": 2, "a few": 3,
        "few": 3}

WD_LONG = r"monday|tuesday|wednesday|thursday|friday|saturday|sunday"
WD_SHORT = r"mon|tue|tues|wed|weds|thu|thur|thurs|fri|sat|sun"
MON = (r"january|jan|february|feb|march|mar|april|apr|may|june|jun|july|jul|august|aug|september|sept|sep|october|oct"
       r"|november|nov|december|dec")
AMBIGUOUS_MONTHS = {"may", "mar", "march"}
COUNT = r"\d{1,3}|a couple(?: of)?|couple(?: of)?|a few|few|a|an|one|two|three|four|five|six|seven|eight|nine|ten"
PART = r"(?: (?:morning|afternoon|evening|night|am|pm))?"
DATE_WORD = r"(?:on|by|before|due|no later than|not later than)"

# the words before a day that make it a deadline
LEAD = re.compile(r"\b(before|by|due|no later than|not later than|ahead of|prior to)\s+(?:on\s+)?(?:the\s+)?$", re.I)
# the words before a weekday that make it not a day to come
NOT_TO_COME = re.compile(r"\b(?:last|past|previous|since|every|each|this past|the other)\s+$", re.I)
# a fraction is a size, not a day: 1/2, 3/4, 5/8, 3/8 ...
FRACTION_DEN = {2, 4, 8, 16, 32, 64}
SIZE_AFTER = re.compile(r"""^\s*(?:["”″'’]|in\b|inch|inches|ft\b|feet|foot|mm\b|cm\b|x\b|spacing|gap|thick|wide|tall|"""
                        r"""off\b)""", re.I)
# an ordinal is a day only when what follows does not name a thing it counts
ORD_OK_AFTER = re.compile(r"^\s*(?:$|[,.;:!?)]|(?:of|at|to|and|for|please|then|or|so|morning|afternoon|evening|night|"
                          r"" + WD_LONG + r")\b)", re.I)

PAST = re.compile(r"\b(?:yesterday|last (?:night|week|month|year|time|" + WD_LONG + r")|ago|was|were|did|didn'?t|"
                  r"had|went|came|showed up|already|earlier today|called|ordered|talked|spoke|delivered|arrived|"
                  r"finished|installed|measured|paid|left|dropped off|picked up|got there)\b", re.I)
NOT_NEEDED = re.compile(r"\b(?:no need|not needed|no longer|never mind|nevermind|cancel(?:l?ed)?|called off|not|"
                        r"isn'?t|aren'?t|won'?t|can'?t|doesn'?t|(?:don'?t|do not)(?! forget))\b", re.I)
IF = re.compile(r"\b(?:if|unless|in case|whether|maybe|might|could)\b", re.I)
ASKS = re.compile(r"\b(?:remind|remember to|don'?t forget|do not forget|need to|needs to|have to|has to|must|gotta|"
                  r"got to|make sure|asap|call|text|email|order|buy|get|grab|pick up|drop off|bring|send|pay|renew|"
                  r"book|schedule|confirm|check|follow up|follow-up|ask|tell|measure|fix|replace|return|finish|submit|"
                  r"sign|look at|go to|stop by|swing by|meet|meeting|appointment|appt|clean|charge|reorder|restock)\b",
                  re.I)

# the holidays every install knows; a country's own come from the pack (read_holidays)
HOLIDAYS = {"christmas eve": (12, 24), "christmas": (12, 25), "xmas": (12, 25), "the holidays": (12, 25),
            "holidays": (12, 25), "new year's eve": (12, 31), "new year's day": (1, 1), "new year's": (1, 1)}
HOLIDAYS_MOST = 40
HOLIDAY_NAME = re.compile(r"^[^\W\d_][\w '&.-]{2,39}$")
NTH_DAY = re.compile(r"^(1st|2nd|3rd|4th|last) (" + WD_LONG + r") (?:of|in) (" + MON + r")$")


def read_holidays(raw):
    """The days a business's pack names (terms.yml charts.holidays), as {name: rule}: a month and a day ("12-26"), or a
    weekday of a month ("4th thursday of november", "last monday of may"). An entry nobody can read is left out."""
    out = {}
    for name, when in (raw.items() if isinstance(raw, dict) else ()):
        name = " ".join(_straight(str(name)).casefold().split())
        when = " ".join(str(when).casefold().split())
        fixed = re.match(r"^(\d{1,2})-(\d{1,2})$", when)
        nth = NTH_DAY.match(when)
        rule = None
        if fixed:
            rule = (int(fixed.group(1)), int(fixed.group(2)))
            try:
                dt.date(2024, *rule)                         # a leap year: 29 February is a day
            except ValueError:
                rule = None
        elif nth:
            n = 0 if nth.group(1) == "last" else int(nth.group(1)[0])
            rule = (MONTHS[nth.group(3)[:3]], n, DAYS[nth.group(2)[:3]])
        if rule and HOLIDAY_NAME.match(name) and len(out) < HOLIDAYS_MOST:
            out[name] = rule
    return out


def _straight(text):
    """The text with straight apostrophes: a phone types "don't" with a curly one."""
    return text.replace("\u2019", "'") if isinstance(text, str) else ""


def _plus(d, n):
    return d + dt.timedelta(days=n)


def _months(d, n):
    m = d.month - 1 + n
    y, m = d.year + m // 12, m % 12 + 1
    for day in (d.day, 30, 29, 28):
        try:
            return dt.date(y, m, day)
        except ValueError:
            continue
    return None


def _coming(d, wd):
    k = (wd - d.isoweekday() + 7) % 7
    return _plus(d, 7 if k == 0 else k)


def _next_week(d, wd):
    return _plus(d, (8 - d.isoweekday()) + (wd - 1))


def _wd(word):
    return DAYS.get(word.lower()[:3], 1)


def _count(w):
    w = w.lower().strip()
    return int(w) if w.isdigit() else NUMS.get(w, 0)


def _month_day(base, m, d, y=0):
    if 0 < y < 100:
        y += 2000
    try:
        if y:
            return dt.date(y, m, d)
    except ValueError:
        return None
    for yy in range(base.year, base.year + 9):   # this year's, else the next year that has it (29 February)
        try:
            day = dt.date(yy, m, d)
        except ValueError:
            continue
        if day >= base:
            return day
    return None


def _nth(base, n):
    for k in range(0, 3):
        y, m = base.year + (base.month - 1 + k) // 12, (base.month - 1 + k) % 12 + 1
        try:
            day = dt.date(y, m, n)
        except ValueError:
            continue
        if day >= base:
            return day
    return None


def day_of(base, rule):
    """A holiday's day by its rule, the first from `base` on: this year's, else the next year's that has it."""
    if len(rule) == 2:
        return _month_day(base, *rule)
    m, n, wd = rule
    for y in (base.year, base.year + 1):
        if n:
            first = dt.date(y, m, 1)
            day = _plus(first, (wd - first.isoweekday()) % 7 + 7 * (n - 1))
        else:
            last = _plus(dt.date(y + m // 12, m % 12 + 1, 1), -1)
            day = _plus(last, -((last.isoweekday() - wd) % 7))
        if day >= base:
            return day
    return None


def _figures(base, m, s, b, day_first):
    """A day in figures, or None for a size: 1/4 inch, on 3/4 spacing, by 1/8."""
    one, two, y = (int(m.group(1)), int(m.group(2)), int(m.group(3) or 0)) if m.group(1) else (
        int(m.group(4)), int(m.group(5)), int(m.group(6)))
    if not y and (SIZE_AFTER.match(s[b:]) or (two in FRACTION_DEN and one < two)):
        return None
    return _month_day(base, two, one, y) if day_first else _month_day(base, one, two, y)


def _rules(base, holidays, day_first):
    """(kind, pattern, how to get the day from the match and the text after it). Earlier rules win on the same words."""
    end_week = base if base.isoweekday() >= 5 else _plus(base, 5 - base.isoweekday())
    weekend = base if base.isoweekday() >= 6 else _plus(base, 6 - base.isoweekday())
    nxt = dt.date(base.year + base.month // 12, base.month % 12 + 1, 1)
    last = _plus(nxt, -1)
    named = {n.replace("'", ""): r for n, r in {**HOLIDAYS, **holidays}.items()}
    names = "|".join(re.escape(n).replace("'", "'?") for n in sorted({**HOLIDAYS, **holidays}, key=len, reverse=True))
    return [
        ("near", r"\b(?:the )?day after (?:tomorrow|tmrw|tmr)\b", lambda m, s, b: _plus(base, 2)),
        ("near", r"\b(?:tomorrow|tmrw|tmr|tomorow|tommorow|tommorrow)" + PART + r"\b", lambda m, s, b: _plus(base, 1)),
        # before "today": "a week from today" is not today
        ("day", r"\b(?:a )?week from (?:today|now)\b|\bin (?:a|one|1) week\b", lambda m, s, b: _plus(base, 7)),
        ("near", r"\b(?:today|tonight)\b(?!'s)|\bthis (?:morning|afternoon|evening)\b|\b(?:the )?end of (?:the )?day\b"
                 r"|\beod\b|\bin (?:a|an|one|\d{1,3}|half an?|a few|a couple(?: of)?|two|three|four|five|six) "
                 r"(?:hours?|hrs?|minutes?|mins?)\b", lambda m, s, b: base),
        ("day", r"\bin (" + COUNT + r") (days?|weeks?)\b",
         lambda m, s, b: _plus(base, _count(m.group(1)) * (7 if m.group(2).lower().startswith("week") else 1))
         if _count(m.group(1)) > 0 else None),
        ("day", r"\bin (" + COUNT + r"|twelve) months?\b",
         lambda m, s, b: _months(base, _count(m.group(1))) if _count(m.group(1)) > 0 else None),
        # a holiday, only after a word that makes it a day ("before Christmas"; "Christmas lights" is no day)
        ("day", r"\b(?:before|by|until|till|over|around|on|for|ahead of|prior to) (?:the )?(" + names + r")\b",
         lambda m, s, b: day_of(base, named[m.group(1).casefold().replace("'", "")])),
        ("day", r"\b(?:the )?end of (?:the |this )?week\b|\bthis week\b", lambda m, s, b: end_week),
        ("day", r"\b(?:this |the )?weekend\b", lambda m, s, b: weekend),
        ("day", r"\bnext week\b", lambda m, s, b: _next_week(base, 1)),
        ("day", r"\b(?:the )?end of (?:the |this )?month\b", lambda m, s, b: last),
        ("day", r"\bnext month\b", lambda m, s, b: nxt),
        ("day", r"\bnext (" + WD_LONG + "|" + WD_SHORT + r")\.?" + PART + r"\b",
         lambda m, s, b: _next_week(base, _wd(m.group(1)))),
        # a short weekday only after on / by / before / coming ("sat" and "sun" are words; "this sun is hot")
        ("day", r"\b(?:(?:on|by|before|coming|this coming) (" + WD_SHORT + r")\.?|(?:on |this |this coming |coming )?("
                + WD_LONG + r"|tues|weds|thurs))\b" + PART,
         lambda m, s, b: _coming(base, _wd(m.group(1) or m.group(2)))),
        ("day", r"\b(" + MON + r")\.? (\d{1,2})(st|nd|rd|th)?\b(?:,? (\d{4}))?",
         lambda m, s, b: _month_day(base, MONTHS[m.group(1).lower()[:3]], int(m.group(2)), int(m.group(4) or 0))),
        ("day", r"\b(\d{1,2})(st|nd|rd|th)? (of )?(" + MON + r")\b(?:,? (\d{4}))?",
         lambda m, s, b: _month_day(base, MONTHS[m.group(4).lower()[:3]], int(m.group(1)), int(m.group(5) or 0))),
        # figures only after on / by / due, or with a year: 1/2" screws are never January 2
        ("day", r"\b" + DATE_WORD + r" (\d{1,2})/(\d{1,2})(?:/(\d{2}|\d{4}))?(?![\d/])"
                r"|\b(\d{1,2})/(\d{1,2})/(\d{2}|\d{4})\b",
         lambda m, s, b: _figures(base, m, s, b, day_first)),
        ("day", r"\b" + DATE_WORD + r" the (\d{1,2})(?:st|nd|rd|th)\b",
         lambda m, s, b: _nth(base, int(m.group(1))) if ORD_OK_AFTER.match(s[b:]) else None),
    ]


def _ambiguous_month(m, s, a):
    """"may" / "march" / "mar" as a month only with a suffix, a year, or a date word or "of" in front."""
    word = next((g for g in m.groups() if g and g.lower() in AMBIGUOUS_MONTHS), None)
    if not word:
        return False
    if re.search(r"(?:st|nd|rd|th)\b", m.group(0), re.I) or re.search(r"\d{4}", m.group(0)):
        return False
    return not re.search(r"\b(?:on|by|before|due|of|in|until|from|since|the)\s+$", s[max(0, a - 12):a], re.I)


def find(text, base, holidays=None, day_first=False):
    """Every day the note names: [{"words", "date", "deadline", "kind"}], in the note's order.

    base: the day the note was written; a day before it (a deadline already gone) is left out. holidays: more names of
    days (read_holidays). day_first: 4/12 is 4 December, not April 12."""
    if not isinstance(text, str) or not text.strip():
        return []
    s = " ".join(_straight(text).split())
    taken = []
    found = []
    for kind, pat, fn in _rules(base, holidays or {}, day_first):
        for m in re.finditer(pat, s, re.I):
            a, b = m.span()
            if any(a < y and x < b for x, y in taken):
                continue
            if _ambiguous_month(m, s, a):
                continue
            if kind == "day" and NOT_TO_COME.search(s[max(0, a - 16):a]) and re.search(WD_LONG + "|" + WD_SHORT,
                                                                                      m.group(0), re.I):
                taken.append((a, b))   # "last Friday": not a day to come, and not to be read again by a later rule
                continue
            try:
                day = fn(m, s, b)
            except (KeyError, ValueError, OverflowError):
                day = None
            if not isinstance(day, dt.date):
                taken.append((a, b))   # a size, or an ordinal that counts a thing: these words are not a day at all
                continue
            lead = LEAD.search(s[max(0, a - 24):a])
            inner = re.match(r"(before|by|due|no later than|not later than|ahead of|prior to)\b", m.group(0), re.I)
            word = (lead.group(1) if lead else inner.group(1) if inner else "").lower()
            how = ("before" if word in ("before", "ahead of", "prior to") else "by") if word else ""
            if lead:
                a = a - len(lead.group(0))
            if how == "before":
                day = max(base, _plus(day, -1))
            if day < base:
                continue
            taken.append((a, b))
            found.append({"at": a, "words": s[a:b], "date": day, "deadline": how, "kind": kind})
    found.sort(key=lambda f: f["at"])
    return [{k: f[k] for k in ("words", "date", "deadline", "kind")} for f in found]


def past(text):
    """Is the note about something that already happened?"""
    return bool(PAST.search(_straight(text)))


def asks(text):
    """Does the note ask for something to be done?"""
    return bool(ASKS.search(_straight(text)))


def strong(text, found):
    """The one day a rule may set when the model said "none", or None.

    Only a real deadline ("by", "before", "due", "no later than"), or today / tonight / tomorrow with something to do;
    never in a note about the past, a "no need to" or an "if"; and only when the note names just one such day."""
    text = _straight(text)
    if not found or past(text) or NOT_NEEDED.search(text) or IF.search(text):
        return None
    days = {f["date"] for f in found if f["deadline"] or (f["kind"] == "near" and asks(text))}
    return min(days) if len(days) == 1 else None
