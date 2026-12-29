"""Reading dates in a question: periods, comparisons, "to date", months across years.

Everything here is pure text work: it turns the words into period tokens that periods.py
resolves against the data date. "Last month" and "this week" are the asker's: they go by today, even when the data ends
earlier; a period that starts after the data does is said to have none yet. Tokens:
  "A..B" (A, B any of the above, or "now")   "ytd" "qtd" "mtd"
  "last_90d" "last_12w" "last_12m" "last_10y"   "all"
"""
import datetime as dt
import re
from dataclasses import dataclass, field

from . import lexicon as L
from . import periods as P
from .terms import MONTHS

YEAR = r"(?:19[89]\d|20\d\d)"
_MONTH_NAMES = sorted(MONTHS, key=len, reverse=True)
MONTH = r"(?:" + "|".join(_MONTH_NAMES) + r")"
NUMWORDS = {"a": 1, "an": 1, "one": 1, "two": 2, "three": 3, "four": 4, "five": 5, "six": 6, "seven": 7,
            "eight": 8, "nine": 9, "ten": 10, "eleven": 11, "twelve": 12, "fifteen": 15, "twenty": 20,
            "thirty": 30, "sixty": 60, "ninety": 90, "couple": 2, "few": 3}
NUM = r"(?:\d{1,3}|" + "|".join(sorted(NUMWORDS, key=len, reverse=True)) + r")"
ORD = {"first": 1, "1st": 1, "second": 2, "2nd": 2, "third": 3, "3rd": 3, "fourth": 4, "4th": 4}
UNIT = {"day": "d", "days": "d", "week": "w", "weeks": "w", "month": "m", "months": "m", "quarter": "q",
        "quarters": "q", "year": "y", "years": "y"}
SEASONS = {"winter": "winter", "spring": "spring", "summer": "summer", "fall": "fall", "autumn": "fall"}
SEASON_MONTHS = {"winter": (12, 1, 2), "spring": (3, 4, 5), "summer": (6, 7, 8), "fall": (9, 10, 11)}
EACH_YEAR = re.compile(r"\b(?:each|every|per|all|across (?:all |every |each )?(?:the )?)\s*years?\b|"
                       r"\b(?:by|per) year\b|\byear by year\b|\byearly\b|\bannually\b|\bacross every year\b|"
                       r"\bacross years\b|\bevery year\b|\bover the years\b|\bin all years\b")


def _num(s):
    s = s.strip()
    return int(s) if s.isdigit() else NUMWORDS.get(s, 0)


@dataclass
class TimeItem:
    kind: str            # period | range | relative | months | compare | todate | all | grain | season_part
    token: str = ""
    start: int = 0       # char span in prepared text
    end: int = 0
    months: tuple = ()
    end_day: int = 0
    note: str = ""


@dataclass
class When:
    items: list = field(default_factory=list)
    periods: list = field(default_factory=list)     # period tokens, chronological
    compare: str = ""                               # prior_year | prior_period
    to_date: bool = False
    to_date_day: tuple = ()                         # (month, day) when the question names the cut-off
    months: list = field(default_factory=list)      # month-of-year filter
    each_year: bool = False                         # "each year", "every year", "across years"
    vs_between_periods: bool = False
    grain_hint: str = ""                            # from "last 12 weeks" → week, etc.
    future: list = field(default_factory=list)      # years with no data yet
    notes: list = field(default_factory=list)
    spans: list = field(default_factory=list)       # (start, end) char spans read


def _last_complete_month(anchor):
    first = anchor.replace(day=1)
    nxt = (first + dt.timedelta(days=32)).replace(day=1)
    if anchor == nxt - dt.timedelta(days=1):
        return anchor.year, anchor.month
    prev = first - dt.timedelta(days=1)
    return prev.year, prev.month


def most_recent(month_or_months, today, anchor=None):
    """The most recent year in which these month(s) have fully ended by today, and which the data (`anchor`: its last day)
    has reached."""
    several = isinstance(month_or_months, (list, tuple))
    first, last = (min(month_or_months), max(month_or_months)) if several else (month_or_months, month_or_months)
    y, m = _last_complete_month(today)
    y = y if last <= m else y - 1
    if anchor is not None and dt.date(y, first, 1) > anchor:
        y = anchor.year if anchor.month >= first else anchor.year - 1
    return y


class Reader:
    def __init__(self, text, anchor, today, day_first=False):
        self.text, self.anchor, self.today, self.day_first = text, anchor, today, day_first
        self.taken = []
        self.w = When()

    # ------------------------------------------------------------ helpers
    def free(self, a, b):
        return all(b <= s or a >= e for s, e in self.taken)

    def take(self, m, item=None, group=0):
        a, b = m.start(group), m.end(group)
        self.taken.append((a, b))
        self.w.spans.append((a, b))
        if item is not None:
            item.start, item.end = a, b
            self.w.items.append(item)
        return item

    def each(self, pattern, flags=0):
        for m in re.finditer(pattern, self.text, flags):
            if self.free(m.start(), m.end()):
                yield m

    # ------------------------------------------------------------ the passes, most specific first
    def run(self):
        t = self.text
        if EACH_YEAR.search(t):
            self.w.each_year = True
        self.compare_phrases()
        self.to_date_phrases()
        self.spans()                        # "since June 15", "from March 2025 to June 2025", "before 2025"
        self.single_days()                  # "March 10", "3/10/2025"
        self.month_ranges()
        self.named_spans()                  # "the holidays", the region's seasons before the four seasons
        self.seasons()
        self.quarters()
        self.halves()
        self.month_years()
        self.year_ranges()
        self.since()
        self.relative()
        self.all_time()
        self.year_lists()
        self.single_years()
        self.lone_months()
        self.lately()                       # "lately", "recently", "trending" with no period named
        return self.finish()

    def compare_phrases(self):
        words = sorted(L.PRIOR_YEAR, key=len, reverse=True)
        for m in self.each(r"\b(?:" + "|".join(re.escape(w) for w in words) + r")\b"):
            self.take(m, TimeItem("compare", "prior_year"))
            self.w.compare = "prior_year"
        words = sorted(L.PRIOR_PERIOD, key=len, reverse=True)
        for m in self.each(r"\b(?:" + "|".join(re.escape(w) for w in words) + r")\b"):
            self.take(m, TimeItem("compare", "prior_period"))
            self.w.compare = self.w.compare or "prior_period"

    def to_date_phrases(self):
        for m in self.each(r"\b(?:so far this year|this year to date|year[ -]to[ -]date|ytd|so far in "
                           r"(?:20\d\d|this year)|this year so far)\b"):
            self.take(m, TimeItem("relative", "ytd"))
        for m in self.each(r"\b(?:quarter[ -]to[ -]date|qtd|this quarter so far)\b"):
            self.take(m, TimeItem("relative", "qtd"))
        for m in self.each(r"\b(?:month[ -]to[ -]date|mtd|this month so far)\b"):
            self.take(m, TimeItem("relative", "mtd"))
        for m in self.each(r"\b(?:normali[sz]e\w*|same window|same date range|same part of the year|"
                           r"like[ -]for[ -]like|apples to apples|to the same date|same days)\b"):
            self.take(m, TimeItem("todate"))
            self.w.to_date = True

    # ---- one end of a stretch of time: a day, a month, a quarter or a year, as people write it
    _DAY = r"(?:0?[1-9]|[12]\d|3[01])"
    _END = (r"(?:(?P<iy{0}>" + YEAR + r")-(?P<im{0}>0[1-9]|1[0-2])(?:-(?P<id{0}>0[1-9]|[12]\d|3[01]))?"
            r"|(?P<na{0}>\d{{1,2}})(?P<ns{0}>[/.-])(?P<nb{0}>\d{{1,2}})(?P=ns{0})(?P<ny{0}>" + YEAR + r")"
            r"|(?P<mm{0}>" + MONTH + r")(?: (?:the )?(?P<md{0}>" + _DAY + r")(?:st|nd|rd|th)?(?![\d%$]))?(?: (?:of )?(?P<my{0}>" + YEAR + r"))?"
            r"|(?P<dd{0}>" + _DAY + r")(?:st|nd|rd|th)? (?:of )?(?P<dm{0}>" + MONTH + r")(?: (?P<dy{0}>" + YEAR + r"))?"
            r"|(?:(?P<qn{0}>q[1-4])(?: (?:of )?(?P<qy{0}>" + YEAR + r"))?)|(?P<yy{0}>" + YEAR + r")|(?P<now{0}>today|yesterday))")

    def _end(self, m, i):
        """What one end says: (year or None, month, day), the parts it does not name being None; None = no such day."""
        g = m.groupdict()
        got = lambda k: g.get(f"{k}{i}")                                                # noqa: E731
        num = lambda k: int(got(k)) if got(k) else None                                 # noqa: E731
        if got("now"):
            d = self.today - dt.timedelta(days=got("now") == "yesterday")
            return d.year, d.month, d.day
        if got("na"):
            a, b = num("na"), num("nb")
            first = got("ns") == "." or a > 12 or (self.day_first and b <= 12)          # the day stands first
            y, mo, d = num("ny"), b if first else a, a if first else b
            if a <= 12 and b <= 12 and a != b and got("ns") != ".":
                self.w.notes.append(f"{a}/{b}/{y} read as {self._say(y, mo, d)}")
        elif got("qn"):
            y, mo, d = num("qy"), int(got("qn")[1]) * 3 - 2, "q"
        elif got("mm"):
            y, mo, d = num("my"), MONTHS[got("mm")], num("md")
        elif got("dm"):
            y, mo, d = num("dy"), MONTHS[got("dm")], num("dd")
        elif got("yy"):
            y, mo, d = num("yy"), None, None
        else:
            y, mo, d = num("iy"), num("im"), num("id")
        if isinstance(d, int):
            try:
                dt.date(y or 2024, mo, d)
            except (ValueError, TypeError):
                return None
        return y, mo, d

    @staticmethod
    def _say(y, mo, d):
        return f"{dt.date(y, mo, d):%b} {d}, {y}" if isinstance(d, int) else f"{dt.date(y, mo, 1):%b %Y}"

    @staticmethod
    def _token(y, mo, d):
        if mo is None:
            return str(y)
        if d == "q":
            return f"{y}-Q{(mo + 2) // 3}"
        return f"{y}-{mo:02d}" + (f"-{d:02d}" if d else "")

    def _begun(self, mo, d):
        """The most recent year in which this day, or this month, had begun by today."""
        y = self.today.year
        return y if (mo, d if isinstance(d, int) else 1) <= (self.today.month, self.today.day) else y - 1

    _GROWTH = re.compile(r"\b(?:compar\w*|gr[eo]w\w*|increas\w*|decreas\w*|declin\w*|chang\w*|went (?:up|down)|differ\w*|vs|versus)\b")
    _MORE = r"(?!\s*(?:,|/|and|&|or|vs|versus|compared|against)\s*(?:" + MONTH + r"|" + YEAR + r"|q[1-4])\b)"

    def spans(self):
        """A stretch of time with an end that is a day, a month or a quarter. "from 2024 to 2025" and "March to June" (every
        year's) are read further on."""
        two = self._END.format(1), self._END.format(2)
        for m in self.each(r"\b(?:(?P<word>from|between|starting(?: from| in| on)?|beginning(?: in| on)?)\s+)?(?:the\s+)?" +
                           two[0] + r"\s*(?P<sep>-|\bto\b|\bthrough\b|\buntil\b|\btill\b|\band\b)\s*(?:the\s+)?" + two[1] + r"(?!\w)"):
            word, sep = m.group("word") or "", m.group("sep")
            if (sep == "and") != (word == "between") or (word != "between" and self._GROWTH.search(self.text)):
                continue                                           # "how did it change from March 2025 to June 2025": two months
            a, b = self._end(m, 1), self._end(m, 2)
            if not a or not b or (a[1] is None and b[1] is None) or m.group("now1"):
                continue
            (y1, m1, d1), (y2, m2, d2) = a, b
            if not y1 and not y2:
                if not isinstance(d1, int) and not isinstance(d2, int) and word != "between":
                    continue                                       # "March to June": those months, every year
                y1 = self._begun(m1, d1)
                y2 = y1 if (m2, d2 or 28) >= (m1, d1 or 1) else y1 + 1
                self.w.notes.append(f"Read as {self._say(y1, m1, d1)} to {self._say(y2, m2, d2)} (name a year for another)")
            at = lambda mo, d: (mo or 1, d if isinstance(d, int) else 1)                # noqa: E731
            if not y1:
                y1 = y2 if at(m1, d1) <= at(m2 or 12, d2 or 28) else y2 - 1
            if not y2:
                y2 = y1 if at(m2, d2 or 28) >= at(m1, d1) else y1 + 1
            left, right = self._token(y1, m1, d1), "now" if m.group("now2") == "today" else self._token(y2, m2, d2)
            if right != "now" and P._natural(left, self.anchor, self.anchor)[0] > P._natural(right, self.anchor, self.anchor)[1]:
                left, right = right, left                          # "from June to March 2025", typed the wrong way round
            self.take(m, TimeItem("range", f"{left}..{right}"))
        one = self._END.format(1)
        for m in self.each(r"\b(?P<word>since|after|starting(?: from| in| on)?|beginning(?: in| on)?|as of|from)\s+(?:the\s+)?" +
                           one + r"(?P<on>\s+(?:on|onwards?|forward))?(?!\w)" + self._MORE):
            word = m.group("word")
            e = self._end(m, 1)
            if not e or m.group("now1") or (word == "from" and not m.group("on")) or (e[1] is None and word != "after"):
                continue                                           # "revenue from March 2025" is that month's
            y, mo, d = e
            if not y:
                y = self._begun(mo, d)
                self.w.notes.append(f"Read as since {self._say(y, mo, d)} (name a year for another)" if word != "after" else
                                    f"Read as after {self._say(y, mo, d)} (name a year for another)")
            left = self._token(y, mo, d)
            if word == "after":                                    # "after June 2025" starts in July
                nxt = P._natural(left, self.anchor, self.anchor)[1] + dt.timedelta(days=1)
                left = str(nxt.year) if mo is None else nxt.isoformat() if isinstance(d, int) else f"{nxt:%Y-%m}"
            self.take(m, TimeItem("range", f"{left}..now"))
        for m in self.each(r"\b(?P<word>before|prior to|until|till|up to|up until|through)\s+(?:the\s+)?(?:end of\s+)?" + one +
                           r"(?!\w)" + self._MORE):
            e = self._end(m, 1)
            if not e or m.group("now1"):
                continue
            y, mo, d = e
            if not y:
                y = self._begun(mo, d)
                self.w.notes.append(f"Read as {m.group('word')} {self._say(y, mo, d)} (name a year for another)")
            right = self._token(y, mo, d)
            if m.group("word") in ("before", "prior to"):               # "before June 2025" ends with May
                last = P._natural(right, self.anchor, self.anchor)[0] - dt.timedelta(days=1)
                right = str(last.year) if mo is None else last.isoformat() if isinstance(d, int) else f"{last:%Y-%m}"
            self.take(m, TimeItem("range", f"start..{right}"))

    def single_days(self):
        """One day: "March 10", "10 March 2025", "3/10/2025", "2025-03-10"."""
        ranked = re.compile(r"\b(?:top|bottom|best|worst|big|biggest|last|past|previous|next|first|over|under|about)$")
        for m in self.each(r"\b(?:on\s+)?(?:the\s+)?" + self._END.format(1) + r"(?!\w)"):
            if not (m.group("na1") or m.group("md1") or m.group("dd1") or m.group("id1")):
                continue
            if m.group("dd1") and ranked.search(self.text[:m.start()].rstrip()):
                continue                                           # "top 10 March customers"
            e = self._end(m, 1)
            if not e:                                              # February 30: the month is what can be shown
                mo = MONTHS.get(m.group("mm1") or m.group("dm1") or "")
                y = m.group("my1") or m.group("dy1")
                if mo and y:
                    day = m.group("md1") or m.group("dd1")
                    self.w.notes.append(f"{dt.date(2024, mo, 1):%B} has no day {day}, so this is all of {self._say(int(y), mo, None)}")
                    self.take(m, TimeItem("period", f"{y}-{mo:02d}"))
                continue
            y, mo, d = e
            if not y:
                y = self._begun(mo, d)
                self.w.notes.append(f"Read as {self._say(y, mo, d)} (name a year for another)")
            self.take(m, TimeItem("period", self._token(y, mo, d)))

    def month_ranges(self):
        pat = (r"\b(?:from\s+)?(" + MONTH + r")\s*(?:-|to|through|thru|until|till)\s*(" + MONTH +
               r")(?:\s+(\d{1,2})(?:st|nd|rd|th)?)?(?:\s+(?:of\s+)?(" + YEAR + r"))?(?:\s+(zone|window|period))?\b")
        for m in self.each(pat):
            a, b = MONTHS[m.group(1)], MONTHS[m.group(2)]
            months = tuple(range(a, b + 1)) if a <= b else tuple(list(range(a, 13)) + list(range(1, b + 1)))
            day = int(m.group(3)) if m.group(3) else 0
            if m.group(4):
                y = int(m.group(4))
                y0 = y if a <= b else y - 1
                end = f"{y}-{b:02d}-{day:02d}" if day else f"{y}-{b:02d}"
                self.take(m, TimeItem("range", f"{y0}-{a:02d}..{end}", months=months))
            else:
                self.take(m, TimeItem("months", months=months, end_day=day))

    # the months these words mean, every year: the holidays, and the seasons the region pack names (region.json seasons:
    # {"flood season": [3, 5]}). "last holiday season" / "this flood season" pin one year; "July 4th holiday" is not the
    # winter holidays.
    HOLIDAYS = r"\b(?:(last|this|past|previous)\s+)?(?:the\s+)?holiday(?:s|\s+season|\s+time|\s+months)?\b"
    _OTHER_HOLIDAY = re.compile(r"(?:4th|fourth|july|independence\s+day|labor\s+day|memorial\s+day|easter|"
                                r"presidents?'?\s+day|mlk|martin\s+luther\s+king(?:\s+jr\.?)?\s+day|veterans\s+day|"
                                r"columbus\s+day|mother'?s\s+day|father'?s\s+day|spring\s+break|summer)"
                                r"(?:\s+(?:day|weekend))?\s*$")

    @staticmethod
    def region_seasons():
        """[(pattern, months, note)] of the region's own seasons; one whose months are no months is left out."""
        import calendar
        from .. import region as R
        said, out = R.current().data.get("seasons"), []
        for name, span in (said.items() if isinstance(said, dict) else ()):
            try:
                a, b = int(span[0]), int(span[1])
            except (TypeError, ValueError, IndexError, KeyError):
                continue
            words = str(name).casefold().split()
            if not words or not (1 <= a <= 12 and 1 <= b <= 12):
                continue
            months = tuple(range(a, b + 1)) if a <= b else tuple(list(range(a, 13)) + list(range(1, b + 1)))
            out.append((r"\b(?:(last|this|past|previous)\s+)?(?:the\s+)?" + r"\s+".join(map(re.escape, words)) + r"\b", months,
                        f"{str(name)[:1].upper()}{str(name)[1:]} = {calendar.month_name[a]}\u2013{calendar.month_name[b]}"))
        return out

    def named_spans(self):
        for pat, months, note in self.region_seasons() + [(self.HOLIDAYS, (11, 12), "The holidays = November\u2013December")]:
            for m in self.each(pat):
                if "holiday" in m.group(0) and self._OTHER_HOLIDAY.search(self.text[max(0, m.start() - 40):m.start()].strip()):
                    continue                               # "July 4th holiday", "Labor Day holiday weekend"
                a, b = months[0], months[-1]
                if m.group(1) in ("last", "past", "previous"):
                    y = most_recent(b, self.today, self.anchor)
                    self.take(m, TimeItem("range", f"{y}-{a:02d}..{y}-{b:02d}", months=months))
                    note_y = f"{note}, {y}"
                elif m.group(1) == "this":
                    y = self.today.year
                    self.take(m, TimeItem("range", f"{y}-{a:02d}..{y}-{b:02d}", months=months))
                    note_y = f"{note}, {y}"
                else:
                    self.take(m, TimeItem("months", months=months))
                    note_y = f"{note}, each year"
                if note_y not in self.w.notes:
                    self.w.notes.append(note_y)

    # "lately" reaches back 24 months when nothing else names a period. Not when the
    # question is by year ("trending year over year", "trending by year"): that's a comparison of years.
    LATELY = r"\b(?:lately|recently|of\s+late|these\s+days|nowadays|in\s+recent\s+(?:months|times)|trending)\b"
    _BY_YEAR = re.compile(r"\b(?:year\s+over\s+year|year-over-year|yoy|by\s+year|per\s+year|each\s+year|every\s+year|"
                          r"yearly|annual(?:ly)?|year\s+by\s+year)\b")

    def lately(self):
        hits = list(self.each(self.LATELY))
        if not hits:
            return
        if self._BY_YEAR.search(self.text) or \
                any(i.kind in ("period", "range", "relative", "all", "yearlist", "months") for i in self.w.items):
            for m in hits:
                self.take(m)                             # read, but the named period (or years) stands
            return
        for m in hits:
            self.take(m, TimeItem("relative", "last_24m"))
        self.w.notes.append("Lately = the last 24 months")

    def seasons(self):
        pat = r"\b(?:(last|this|past|previous)\s+)?(winter|spring|summer|fall|autumn)(?:\s+(?:of\s+)?(" + YEAR + r"))?\b"
        for m in self.each(pat):
            season = SEASONS[m.group(2)]
            if m.group(3):
                tok = f"{m.group(3)}-{season}"
            elif m.group(1) or not self._season_is_part():
                y = self._recent_season_year(season, this=(m.group(1) == "this"))
                tok = f"{y}-{season}"
                self.w.notes.append(f"{season.title()} read as the most recent one that has ended ({y})"
                                    if m.group(1) != "this" else f"This {season} = {y}")
            else:
                continue                       # "which season", "by season": a date part, read later
            self.take(m, TimeItem("period", tok))
            # "summer 2025 (June through August)": the months restate the season
            after = self.text[m.end():m.end() + 40]
            mm = re.match(r"\s*(?:\(\s*)?(" + MONTH + r")\s*(?:-|to|through|thru)\s*(" + MONTH + r")\s*\)?", after)
            if mm:
                a = m.end() + mm.start()
                b = m.end() + mm.end()
                self.taken.append((a, b))
                self.w.spans.append((a, b))
                self.w.items = [i for i in self.w.items if not (i.kind == "months" and a <= i.start < b)]

    def _season_is_part(self):
        return bool(re.search(r"\b(?:which|what|each|every|by|per)\s+seasons?\b|\bseasons\b|\bseasonal", self.text))

    def _recent_season_year(self, season, this=False):
        a = self.today
        months = SEASON_MONTHS[season]
        end_month = months[-1]
        y = a.year
        if this:
            return y
        # the season's end date in year y (winter ends in Feb of y)
        end = dt.date(y, end_month, 28 if end_month == 2 else 30 if end_month in (6, 9, 11) else 31)
        y = y if end <= a else y - 1
        while dt.date(y - 1 if season == "winter" else y, months[0], 1) > self.anchor:      # the data has not got there
            y -= 1
        return y

    _LISTED = re.compile(r"^(?:\s*(?:,|/|-|and|&|or|vs|versus)?\s*(?:" + MONTH + r"|q[1-4]|first|second|third|fourth|1st|2nd|3rd|4th|"
                         r"quarter|half)\b)+\s+(?:of\s+)?(" + YEAR + r")\b")

    def _listed_year(self, end):
        """ "March and April 2024", "Q1 vs Q2 2024": the year said once, after the last of them, or None."""
        m = self._LISTED.match(self.text[end:])
        return int(m.group(1)) if m else None

    def quarters(self):
        pat = (r"\b(?:q([1-4])|(first|second|third|fourth|1st|2nd|3rd|4th)\s+quarter)(?:\s*(?:of\s+)?(?:the\s+)?"
               r"(?:year\s+)?(" + YEAR + r"))?\b|\b(" + YEAR + r")\s*-?\s*q([1-4])\b")
        for m in self.each(pat):
            if m.group(4):
                y, q = int(m.group(4)), int(m.group(5))
            else:
                q = int(m.group(1)) if m.group(1) else ORD[m.group(2)]
                listed = self._listed_year(m.end())
                if m.group(3) or listed:
                    y = int(m.group(3) or listed)
                else:
                    y = most_recent((q * 3 - 2, q * 3), self.today, self.anchor)
                    self.w.notes.append(f"Q{q} read as the most recent one that has ended (Q{q} {y})")
            self.take(m, TimeItem("period", f"{y}-Q{q}"))

    def halves(self):
        pat = (r"\b(?:h([12])|(first|second|1st|2nd)\s+half)(?:\s+(?:of\s+)?(?:the\s+year\s+)?(?:of\s+)?(" +
               YEAR + r"))?\b")
        for m in self.each(pat):
            h = int(m.group(1)) if m.group(1) else ORD[m.group(2)]
            if m.group(3):
                y = int(m.group(3))
            else:
                y = most_recent((h * 6 - 5, h * 6), self.today, self.anchor)
                self.w.notes.append(f"H{h} read as the most recent one that has ended ({y})")
            self.take(m, TimeItem("period", f"{y}-H{h}"))

    def month_years(self):
        pat = r"\b(" + MONTH + r")\s+(?:(\d{1,2})(?:st|nd|rd|th)?\s+)?(?:of\s+)?(" + YEAR + r")\b"
        for m in self.each(pat):
            mo, y = MONTHS[m.group(1)], int(m.group(3))
            if m.group(2):
                self.take(m, TimeItem("period", f"{y}-{mo:02d}-{int(m.group(2)):02d}"))
            else:
                self.take(m, TimeItem("period", f"{y}-{mo:02d}"))
        for m in self.each(r"\b(" + YEAR + r")-(0[1-9]|1[0-2])\b"):
            self.take(m, TimeItem("period", f"{m.group(1)}-{m.group(2)}"))

    def year_ranges(self):
        end_words = r"now|today|present|date|current|this year|the present"
        pat = (r"\b(?:from\s+)?(" + YEAR + r")\s*(?:-|to|through|thru|until|till)\s*(" + YEAR + r"|" +
               end_words + r")\b")
        for m in self.each(pat):
            a, b = m.group(1), m.group(2)
            if not re.fullmatch(YEAR, b):
                b = "now"
            self.take(m, TimeItem("range", f"{a}..{b}"))
        pat2 = r"\bbetween\s+(" + YEAR + r")\s+and\s+(" + YEAR + r")\b"
        for m in self.each(pat2):
            self.take(m, TimeItem("range", f"{m.group(1)}..{m.group(2)}"))

    def since(self):
        pat = r"\b(?:since|from|after|starting(?:\s+in)?|beginning(?:\s+in)?|as of)\s+(" + YEAR + r")\b" + \
            r"(?!\s*(?:,|and|&|or)\s*" + YEAR + r")"            # "from 2025 and 2026" is a list
        for m in self.each(pat):
            self.take(m, TimeItem("range", f"{m.group(1)}..now"))

    def relative(self):
        a, d_ = self.today, self.anchor
        # "last 12 months", "past 90 days", "previous 3 years", "last two years"
        pat = r"\b(?:the\s+)?(?:last|past|previous|prior|trailing)\s+(" + NUM + r")\s+(days?|weeks?|months?|quarters?|years?)\b"
        for m in self.each(pat):
            n, u = _num(m.group(1)), UNIT[m.group(2)]
            if n <= 0:
                continue
            if u == "q":
                n, u = n * 3, "m"
            self.take(m, TimeItem("relative", f"last_{n}{u}"))
        # "last 365" (no unit)
        for m in self.each(r"\b(?:the\s+)?(?:last|past|previous)\s+(\d{2,3})\b(?!\s*(?:jobs|invoices|customers))"):
            n = int(m.group(1))
            u = "d" if n > 24 else "m"
            self.take(m, TimeItem("relative", f"last_{n}{u}"))
            self.w.notes.append(f"\"Last {n}\" read as the last {n} {'days' if u == 'd' else 'months'}")
        for m in self.each(r"\b(?:the\s+)?(?:last|past|previous)\s+decade\b"):
            self.take(m, TimeItem("relative", "last_10y"))
        for m in self.each(r"\b(?:the\s+last|the\s+past|past|trailing|over\s+the\s+last)\s+(?:year|12 months|twelve months)\b"):
            self.take(m, TimeItem("relative", "last_12m"))
        y, mo = a.year, a.month
        iso = a.isocalendar()
        for m in self.each(r"\b(?:last|previous)\s+year\b"):
            self.take(m, TimeItem("period", str(y - 1)))
            self.w.notes.append(f"Last year = {y - 1}")
        for m in self.each(r"\b(?:this|current)\s+year\b"):
            self.take(m, TimeItem("relative", "ytd" if y == d_.year else str(y)))
        for m in self.each(r"\b(?:last|previous)\s+month\b"):
            py, pm = (y, mo - 1) if mo > 1 else (y - 1, 12)
            self.take(m, TimeItem("period", f"{py}-{pm:02d}"))
        for m in self.each(r"\b(?:this|current)\s+month\b"):
            self.take(m, TimeItem("relative", "mtd" if (y, mo) == (d_.year, d_.month) else f"{y}-{mo:02d}"))
        for m in self.each(r"\b(?:last|previous)\s+quarter\b"):
            q = (mo - 1) // 3 + 1
            py, pq = (y, q - 1) if q > 1 else (y - 1, 4)
            self.take(m, TimeItem("period", f"{py}-Q{pq}"))
        for m in self.each(r"\b(?:this|current)\s+quarter\b"):
            q = (mo - 1) // 3 + 1
            self.take(m, TimeItem("relative", "qtd" if (y, q) == (d_.year, (d_.month - 1) // 3 + 1) else f"{y}-Q{q}"))
        for m in self.each(r"\b(?:last|previous)\s+week\b"):
            d = a - dt.timedelta(days=7)
            iy, iw, _ = d.isocalendar()
            self.take(m, TimeItem("period", f"{iy}-W{iw:02d}"))
        for m in self.each(r"\b(?:this|current)\s+week\b"):
            self.take(m, TimeItem("period", f"{iso[0]}-W{iso[1]:02d}"))
        for word, day in (("today", a), ("yesterday", a - dt.timedelta(days=1))):
            for m in self.each(r"\b" + word + r"\b(?!')"):
                before = self.text[:m.start()].rstrip()
                if re.search(r"\b(?:to|until|till|through|thru|up to|as of|since|by|and|vs|versus)$|[-\u2013]$", before) and \
                        word == "today":
                    continue                       # "from May to today": where a range ends, and the data ends it anyway
                self.take(m, TimeItem("period", day.isoformat()))
        for m in self.each(r"\b(?:next|coming|upcoming)\s+(?:month|year|quarter|week|season)\b"):
            self.take(m, TimeItem("future", "next"))
            self.w.future.append("next")

    def all_time(self):
        for m in self.each(r"\b(?:for\s+)?(?:all[ -]time|of all time|all history|all of history|in history|ever|"
                           r"since (?:we started|the (?:beginning|start)|day one|inception)|all years|"
                           r"all the years|whole history|entire history)\b"):
            self.take(m, TimeItem("all", "all"))

    def year_lists(self):
        sep = r"\s*(?:,|and|vs\.?|versus|or|compared (?:to|with)|against|&|then|to)?\s*"
        pat = r"\b(" + YEAR + r")((?:" + sep + YEAR + r"\b)+)"
        for m in self.each(pat):
            years = [m.group(1)] + re.findall(YEAR, m.group(2))
            if len(set(years)) < 2:
                continue
            between = m.group(0)
            self.take(m, TimeItem("yearlist", ",".join(years),
                                  note="vs" if re.search(r"vs|versus|compared|against", between) else ""))

    def single_years(self):
        for m in self.each(r"\b(" + YEAR + r")\b"):
            self.take(m, TimeItem("period", m.group(1)))

    # "May revenue", "dec jobs": the month's
    _MONTHS_OWN = re.compile(r"\s+(?:revenue|sales|jobs|invoices|orders|customers|units|numbers|totals?|figures|billing)\b")

    def lone_months(self):
        # A month name with no year: across years ("December each year"), or the most recent one.
        pat = r"\b(?:(in|for|during|of|last|this|every|each)\s+)?(" + MONTH + r")\b"
        for m in self.each(pat):
            word = m.group(2)
            listed = self._listed_year(m.end())
            if word in ("may", "mar", "dec", "jun", "sep", "aug") and not m.group(1) and not self.w.each_year and not listed \
                    and not self._MONTHS_OWN.match(self.text[m.end():]):
                continue                      # "may" the verb, "dec" the abbreviation of something else
            mo = MONTHS[word]
            if self.w.each_year or m.group(1) in ("every", "each"):
                self.take(m, TimeItem("months", months=(mo,)))
            elif listed:
                self.take(m, TimeItem("period", f"{listed}-{mo:02d}"))
            else:
                y = most_recent(mo, self.today, self.anchor) if m.group(1) != "this" else self.today.year
                self.take(m, TimeItem("period", f"{y}-{mo:02d}"))
                self.w.notes.append(f"{word.title()} read as {dt.date(y, mo, 1):%B %Y}, the most recent "
                                    f"one that has ended (name a year for another)")

    # ------------------------------------------------------------ putting it together
    def finish(self):
        w = self.w
        items = sorted(w.items, key=lambda i: i.start)
        periods, months = [], []
        for it in items:
            if it.kind in ("period", "range", "relative", "all"):
                periods.append(it.token)
            elif it.kind == "yearlist":
                periods.extend(it.token.split(","))
                if it.note == "vs":
                    w.vs_between_periods = True
            elif it.kind == "months":
                months.extend(it.months)
                if it.end_day:
                    w.to_date_day = (max(it.months), it.end_day)
            if it.kind == "relative" and it.token.endswith("w"):
                w.grain_hint = "week"
        if "all" in periods and len(periods) > 1:
            periods = [p for p in periods if p != "all"]
        seen, out = set(), []
        for p in periods:
            if p not in seen:
                seen.add(p)
                out.append(p)
        w.periods = out
        w.months = sorted(set(months))
        if w.months and w.to_date_day:
            w.to_date = True
        # vs between two date expressions ("Q3 2025 vs Q3 2024", "September 2026 compared to September 2025")
        # the word has to sit between the date expressions, or lead straight into the first one ("compare
        # 2024 and 2025"). A "vs" between two towns or regions earlier in the sentence ("north side vs east side
        # jobs by month across 2024 and 2025") is not a comparison of years.
        dated = [i for i in items if i.kind in ("period", "range", "relative", "yearlist")]
        if len(out) >= 2 and dated:
            first, last = min(i.start for i in dated), max(i.end for i in dated)
            for m in re.finditer(r"\b(?:vs|versus|compared|compare|against|side by side)\b", self.text):
                between = first <= m.start() <= last
                # leading: "compare 2024 and 2025", "compare the years 2024 and 2025", "compare revenue in 2024 and
                # 2025" -- but not "compare north side and east side jobs across 2024 and 2025", where the things
                # compared (an "and", "or", "vs" or a comma) come before the dates.
                gap = self.text[m.end():first]
                leads = m.end() <= first and m.group(0) in ("compare", "compared", "side by side") and len(gap) <= 48 \
                    and re.search(r"\b(?:and|or|vs|versus|v|against|with|to)\b|[,/&]", gap) is None
                if between or leads:
                    w.vs_between_periods = True
                    break
        for p in out:
            m = re.match(r"^(\d{4})", p)
            if m and int(m.group(1)) > self.anchor.year:
                w.future.append(m.group(1))
            elif re.match(r"^\d{4}-", p):
                try:
                    P.resolve(p.split("..")[0], self.anchor, dt.date(self.anchor.year - 100, 1, 1))
                except P.PeriodError as e:                 # "this week" on a Monday, "Oct 2026" with data to September
                    w.future.append(str(e).removeprefix("no data yet for "))
                except ValueError:
                    pass                                   # no such day: said where the spec is checked
        return w


def read_dates(text, anchor, today=None, day_first=False):
    """`day_first`: "3/10/2025" is 3 October (the hub's setting for its billing exports)."""
    return Reader(text, anchor, today or anchor, day_first).run()
