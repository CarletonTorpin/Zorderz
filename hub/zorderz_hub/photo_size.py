"""The size of a product as people write it: 60 x 90, 60 x 90 cm, 12 1/2" x 24", 600 mm by 900 mm, 40w x 90h, 60 round.

The website's Media app reads the same sizes from the same pack and the same lists (ZML_Photo_Size), so both keep to one table,
tests/fixtures/photo-sizes.json: what one takes the other takes, as the same size. What can be read in two ways is not read.

A size is kept as width x height and its unit, "60x90cm", or by the one measure of a round thing, "60cm round". A number without a
unit is in the look's (photo_look.size_unit), and one in another unit is turned into it.
"""
import math
import re

MM = {"in": 25.4, "cm": 10.0, "mm": 1.0}
NAMES = {**dict.fromkeys(("in", "inch", "inches", '"'), "in"),
         **dict.fromkeys(("cm", "cms", "centimeter", "centimeters", "centimetre", "centimetres"), "cm"),
         **dict.fromkeys(("mm", "mms", "millimeter", "millimeters", "millimetre", "millimetres"), "mm"),
         **dict.fromkeys(("m", "meter", "meters", "metre", "metres"), "m")}
PLACES = {"in": 2, "cm": 1, "mm": 0}            # how finely a length that was turned into this unit is kept
LONGEST_MM = 15240.0                            # 50 feet, where the pack says no size_range
TYPED_MOST = 60                                 # bytes
ROUND = ("round", "diameter", "dia", "across", "\u00f8", "\u2300")
SAME = {"\u00d7": "x", "\u2715": "x", "''": '"', "\u201d": '"', "\u201c": '"', "\u2033": '"',
        **dict.fromkeys("\u2010\u2011\u2012\u2013\u2014\u2212", "-"),
        "\u00bd": " 1/2", "\u00bc": " 1/4", "\u00be": " 3/4", "\u215b": " 1/8", "\u215c": " 3/8", "\u215d": " 5/8", "\u215e": " 7/8"}
_PART = r"([0-9]{1,2})/([0-9]{1,2})"
_SIDE = re.compile(r"(?:([0-9]{1,5}(?:\.[0-9]{1,3})?)(?:[ -]+%s)?|%s) ?(%s)?\.? ?(?:(w|wide|width)|(h|high|height|tall))?\.?" % (
    _PART, _PART, "|".join(sorted(map(re.escape, NAMES), key=len, reverse=True))))
_KEPT = re.compile(r"([0-9.]+)x([0-9.]+)(?:in|cm|mm)")


def _half_up(v, places):
    return math.floor(v * 10 ** places + 0.5 + 1e-9) / 10 ** places


def _number(v):
    return ("%.2f" % v).rstrip("0").rstrip(".")


def sides(size):
    """(width, height) of a size as it is kept; None for a round one, and for none."""
    m = _KEPT.fullmatch(size)
    return (float(m.group(1)), float(m.group(2))) if m else None


def is_round(size):
    return size.endswith(" round")


class Reader:
    """How one business writes its sizes. unit: what a number without one is in; rounds: its own words for "round"; comma: it
    writes 1.234,56; limits: the shortest and the longest side a size may have, in the unit."""

    def __init__(self, unit="in", rounds=(), comma=False, limits=None):
        self.unit, self.comma = unit, comma
        self.limits = limits or (0.0, LONGEST_MM / MM[unit])
        words = sorted({str(w).lower() for w in rounds if str(w).strip()} | set(ROUND), key=len, reverse=True)
        self._round = "(%s)" % "|".join(map(re.escape, words))

    def _plain(self, v):
        """Lower case, one kind of x, of quotes and of dashes, fractions in figures, and a point for the decimal mark. A comma before
        one or two digits is one everywhere; before three only the business's own mark is: the other stands between thousands."""
        if not isinstance(v, str) or len(v.encode("utf-8", "replace")) > TYPED_MOST:
            return None
        t = v.lower()
        for a, b in SAME.items():
            t = t.replace(a, b)
        if self.comma:
            t = re.sub(r"(?<=[0-9])\.(?=[0-9]{3}(?![0-9]))", "?", t)
            t = re.sub(r"(?<=[0-9]),(?=[0-9]{3}(?![0-9]))", ".", t)
        t = re.sub(r"(?<=[0-9]),(?=[0-9]{1,2}(?![0-9]))", ".", t)
        return " ".join(t.split())

    @staticmethod
    def _side(t):
        """One side: (how long, its unit or "", "w" or "h" where it says which, or ""); None when it is none."""
        m = _SIDE.fullmatch(t)
        if not m:
            return None
        whole, up, down = m.group(1), m.group(2) or m.group(4), m.group(3) or m.group(5)
        if up and not (0 < int(up) < int(down) and "." not in (whole or "")):
            return None                                      # no part of a whole, or one beside a decimal
        return float(whole or 0) + (int(up) / int(down) if up else 0), NAMES.get(m.group(6), ""), "w" if m.group(7) else "h" if m.group(8) else ""

    def _across(self, t):
        """The one measure of a round thing; None when the text says none."""
        m = re.fullmatch(r"(.+?) ?%s\.?" % self._round, t)
        text, word = m.groups() if m else ("", "")
        if not m:
            m = re.fullmatch(r"%s ?(.+)" % self._round, t)
            if not m:
                return None
            word, text = m.groups()
        side = self._side(text)
        if word in ("diameter", "dia") and text.endswith(" in"):
            named = self._side(text[:-3])                    # "60 cm in diameter"; "60 in diameter" only where inches are meant anyway
            side = named if named and named[1] else side if self.unit == "in" else None
        return side if side and not side[2] else None

    def _parse(self, v):
        """([the sides], is it round), "" for no size, or None for what can't be read."""
        t = self._plain(v)
        if not t:
            return t
        one = self._across(t)
        if one:
            return [one], True
        two = [self._side(x) for x in re.split(r" ?(?:x|by) ?", t)]
        if len(two) != 2 or None in two or (two[0][2] and two[0][2] == two[1][2]):
            return None
        a, b = two
        a, b = (a[0], a[1] or b[1], a[2]), (b[0], b[1] or a[1], b[2])       # a unit that is said once is that of both
        return [b, a] if a[2] == "h" or b[2] == "w" else [a, b], False

    def _turned(self, side):
        n, unit, _which = side
        if unit in ("", self.unit):
            return n
        return _half_up(n * (1000.0 if unit == "m" else MM[unit]) / MM[self.unit], PLACES[self.unit])

    def read(self, v):
        """A size as it is kept; "" for none, None when it does not read as one."""
        got = self._parse(v)
        if not got:
            return got
        n = [_half_up(self._turned(s), 2) for s in got[0]]
        if min(n) <= 0 or min(n) < self.limits[0] or max(n) > self.limits[1]:
            return None
        return "x".join(map(_number, n)) + self.unit + (" round" if got[1] else "")

    def said(self, v):
        """Does a size say its unit itself?"""
        got = self._parse(v)
        return bool(got) and any(s[1] for s in got[0])

    def length(self, v):
        """One length in the look's unit, from a number or a text with or without a unit; None when it is none."""
        if isinstance(v, (int, float)) and not isinstance(v, bool):
            side = (float(v), "", "")
        else:
            t = self._plain(v)
            side = self._side(t) if t else None
        n = self._turned(side) if side and not side[2] else 0
        return n if 0 < n < 1e9 else None
