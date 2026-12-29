"""How one export writes its amounts, quantities and dates: decided once for a whole file, never cell by cell.

"1.234,50" and "1,234.50" are the same money in two countries, and "03/04/2026" is April in one and March in another. A
single cell often cannot say which it is; a file nearly always does, because some amount has cents and some date a day
above 12. So a file is looked through first (settle()), and every cell of it is read the way it settled (Format).

What settles it, first match wins:

    the decimal mark   an amount or quantity only one way of writing explains ("12,50", "1.234,50", "1,234.50")
                       the setting `decimal`; what the other files of the folder settled; else a decimal point
    the day's place    a date only one order explains ("13/04/2026" is day first)
                       the setting `day_first`; what the other files settled; dates written with points ("03.04.2026") or
                       amounts with a decimal comma mean day first; else month first

A guess is said in the import log. So is every cell that cannot be read the way its file writes: it is left out and
counted, never read as another number.

Credits: "(50.00)", "-50.00", "50.00-" and "50.00 CR" are all minus 50.
"""
import re
from collections import Counter
from decimal import ROUND_HALF_UP, Decimal, InvalidOperation

import pandas as pd

SPACES = " \u00a0\u202f\u2009"
APOSTROPHES = "'\u2019\u02bc"
MINUS = "-\u2212\u2013\u2014"
_NOTHING = {"", "n/a", "na", "none", "null", "nan", "nil"}
_ISO = re.compile(r"^\s*(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})(?!\d)")
_NUMERIC = re.compile(r"^\s*(\d{1,2})([-/.])(\d{1,2})\2(\d{4}|\d{2})(?!\d)")
_GROUPS = {".": re.compile(r"^[1-9]\d{0,2}(?:[," + SPACES + APOSTROPHES + r"]\d{2,3})*[," + SPACES + APOSTROPHES + r"]\d{3}(?:\.\d*)?$"),
           ",": re.compile(r"^[1-9]\d{0,2}(?:[." + SPACES + APOSTROPHES + r"]\d{3})+(?:,\d*)?$")}
_PLAIN = {".": re.compile(r"^\d*(?:\.\d*)?$"), ",": re.compile(r"^\d*(?:,\d*)?$")}


# ---------------------------------------------------------------- one cell
def _take_apart(text):
    """(the figure's own characters, is it below zero) of a cell, or None when it is no figure."""
    s = str(text if text is not None else "").strip()
    digits = [i for i, c in enumerate(s) if c.isdigit()]
    if not digits:
        return None
    a, b = digits[0], digits[-1] + 1
    before, core, after = s[:a], s[a:b], s[b:]
    # ".50" and "$.50" begin with their decimal mark; the point of "kr.500" belongs to the currency
    if before[-1:] in (".", ",") and before[-1:] and not before[-2:-1].isalpha():
        core, before = "0" + before[-1] + core, before[:-1]
    after = re.sub(r"^[.,][" + MINUS + r"]+", "", after.strip())           # "50,-" is fifty with no cents
    negative = ("(" in before and ")" in after) or any(c in MINUS for c in before) or \
        after.strip()[:1] in tuple(MINUS) or re.search(r"(?i)(?<![a-z])cr\.?\s*$", after) is not None or \
        re.match(r"(?i)\s*cr\b", before) is not None
    left = re.sub(r"[()\s.," + MINUS + "]", "", before + after)
    if any(not (c.isalpha() or c in "$\u20ac\u00a3\u00a5" or _is_currency(c)) for c in left):
        return None                                                            # "10%", "12 / 24": no amount
    return core, negative


def _is_currency(c):
    import unicodedata
    return unicodedata.category(c) == "Sc"


def _votes(core):
    """Which decimal mark this figure can only have: "." or ",", or None when both would do."""
    dots, commas = core.count("."), core.count(",")
    if dots and commas:
        return "." if core.rfind(".") > core.rfind(",") else ","
    mark = "." if dots else "," if commas else None
    if mark is None:
        return None
    if core.count(mark) > 1:                                                   # "1,234,567": thousands
        return "," if mark == "." else "."
    after = len(core) - core.index(mark) - 1
    head = core[:core.index(mark)]
    if after != 3 or len(head) > 3 or head in ("", "0"):
        return mark
    if any(c in core for c in SPACES + APOSTROPHES):                          # "1 234.567"
        return mark
    return None                                                                # "1,234": a thousand, or a bit over one


class Format:
    """How one file writes: the decimal mark, and whether the day stands before the month."""

    def __init__(self, decimal=".", day_first=False):
        self.decimal, self.day_first = decimal, bool(day_first)

    def number(self, text):
        """(the number, was there something that could not be read). A blank cell is (None, False)."""
        s = str(text if text is not None else "").strip()
        got = _take_apart(s)
        if got is None:
            return None, s.casefold() not in _NOTHING and re.search(r"[^\W_]", s) is not None
        core, negative = got
        if not (_PLAIN[self.decimal].match(core) or _GROUPS[self.decimal].match(core)):
            return None, True
        other = "," if self.decimal == "." else "."
        core = re.sub("[" + SPACES + APOSTROPHES + re.escape(other) + "]", "", core).replace(self.decimal, ".")
        try:
            n = Decimal(core)
        except InvalidOperation:
            return None, True
        return (-n if negative else n), False

    def cents(self, text):
        n, bad = self.number(text)
        return (None if n is None else int((n * 100).quantize(Decimal(1), rounding=ROUND_HALF_UP))), bad

    def quantity(self, text):
        n, bad = self.number(text)
        return (None if n is None else float(n)), bad

    def date(self, text):
        """(the day, was there something that could not be read)."""
        s = str(text if text is not None else "").strip()
        if s.casefold() in _NOTHING or not re.search(r"[^\W_]", s):
            return pd.NaT, False
        m = _ISO.match(s)
        if m:
            y, mo, d = (int(x) for x in m.groups())
        else:
            m = _NUMERIC.match(s)
            if not m:                                                          # "3 April 2026", "Apr 3, 2026"
                day = pd.to_datetime(s, errors="coerce", dayfirst=self.day_first)
                day = day.tz_localize(None) if getattr(day, "tzinfo", None) else day
                return (pd.NaT if pd.isna(day) else day.normalize()), bool(pd.isna(day))
            a, b, y = int(m.group(1)), int(m.group(3)), int(m.group(4))
            y += 0 if y > 99 else 2000 if y < 70 else 1900
            day_first = a > 12 if (a > 12) != (b > 12) else self.day_first     # a day above 12 speaks for itself
            d, mo = (a, b) if day_first else (b, a)
        try:
            return pd.Timestamp(year=y, month=mo, day=d), False
        except ValueError:
            return pd.NaT, True


# ---------------------------------------------------------------- one file
def look(amounts, dates):
    """What a file's own cells say: {decimal: Counter, day_first: Counter, unsure_dates, unsure_amounts, dotted}."""
    decimal, order, unsure_amounts, unsure_dates, dotted = Counter(), Counter(), 0, 0, 0
    for t in amounts:
        got = _take_apart(t)
        if got is None:
            continue
        v = _votes(got[0])
        if v:
            decimal[v] += 1
        elif "." in got[0] or "," in got[0]:
            unsure_amounts += 1
    for t in dates:
        s = str(t if t is not None else "")
        m = None if _ISO.match(s) else _NUMERIC.match(s)
        if not m:
            continue
        a, b = int(m.group(1)), int(m.group(3))
        if (a > 12) != (b > 12):
            order[a > 12] += 1
        elif a != b:                                                           # "04/04" is the same day either way
            unsure_dates += 1
            dotted += m.group(2) == "."
    return {"decimal": decimal, "day_first": order, "unsure_amounts": unsure_amounts, "unsure_dates": unsure_dates,
            "dotted": dotted}


def _setting(settings):
    """(decimal or None, day_first or None) from the hub's `billing_csv` setting; a value that is neither is no setting."""
    s = settings if isinstance(settings, dict) else {}
    decimal = s.get("decimal") if s.get("decimal") in (".", ",") else None
    return decimal, s.get("day_first") if isinstance(s.get("day_first"), bool) else None


def setting_problems(settings):
    """What is wrong with the `billing_csv` setting, for the import log: a value that can't be used counts as not set."""
    s = settings if isinstance(settings, dict) else {}
    out = []
    if s.get("decimal") not in (None, "", ".", ","):
        out.append(f"billing_csv.decimal {str(s['decimal'])[:20]!r} is neither \".\" nor \",\": it was not used.")
    if s.get("day_first") not in (None, "") and not isinstance(s["day_first"], bool):
        out.append(f"billing_csv.day_first {str(s['day_first'])[:20]!r} is neither true nor false: it was not used.")
    return out


def _most(counter):
    """The answer more cells gave; None for none, or for as many of each."""
    top = counter.most_common(2)
    return None if not top or (len(top) > 1 and top[0][1] == top[1][1]) else top[0][0]


def settle(looks, settings=None):
    """[Format], [[what to say in the import log]] for the files of a folder, from what look() saw in each."""
    want_decimal, want_order = _setting(settings)
    elsewhere_decimal = _most(sum((k["decimal"] for k in looks), Counter()))
    elsewhere_order = _most(sum((k["day_first"] for k in looks), Counter()))
    formats, notes = [], []
    for k in looks:
        say = []
        own = _most(k["decimal"])
        decimal = own or want_decimal or elsewhere_decimal or "."
        if len(k["decimal"]) > 1:
            say.append(f"Amounts are written two ways ({k['decimal']['.']} with a decimal point, {k['decimal'][',']} with a "
                       f"decimal comma). They were read with a decimal {_mark(decimal)}.")
        elif own and want_decimal and own != want_decimal:
            say.append(f"The settings say a decimal {_mark(want_decimal)}, but this file writes a decimal {_mark(own)}: it was "
                       "read as it writes.")
        elif not (own or want_decimal or elsewhere_decimal) and k["unsure_amounts"]:
            say.append(f"Amounts like 1,234 that could be read two ways: {k['unsure_amounts']}. Nothing in the file settles it. "
                       "They were read with a decimal point. Set billing_csv.decimal if that is wrong.")
        own = _most(k["day_first"])
        hint = True if k["dotted"] or decimal == "," else None
        order = next((x for x in (own, want_order, elsewhere_order, hint) if x is not None), False)
        if k["unsure_dates"]:
            if len(k["day_first"]) > 1:
                say.append(f"Dates are written two ways ({k['day_first'][True]} with the day first, {k['day_first'][False]} with "
                           f"the month first). The {k['unsure_dates']} that could be either were read {_order(order)}.")
            elif own is None and want_order is None and elsewhere_order is None:
                say.append(f"Dates like 03/04/2026 that could be read two ways: {k['unsure_dates']}. Nothing settles it. They were "
                           f"read {_order(order)}. Set billing_csv.day_first if that is wrong.")
        formats.append(Format(decimal, order))
        notes.append(say)
    return formats, notes


def _mark(decimal):
    return "comma" if decimal == "," else "point"


def _order(day_first):
    return "with the day first" if day_first else "with the month first"
