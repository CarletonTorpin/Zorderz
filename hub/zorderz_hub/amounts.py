"""How the business writes money and numbers, in the hub's own sentences.

A title, a caption, a chip and a note say figures: "total $12,345 from 1,250 jobs". Two settings (config.py) say how this
business writes them, the same two the website has (Business Profile -> Locale -> Currency sign, Number format):

    "currency_sign": "$"             right before the figure, as given: "€", "£", "kr", "CHF " (with its space)
    "number_format": "1,234.56"      or "1.234,56", "1 234,56", "1'234.56"

Left as they are, every sentence is what it always was. The website sends neither, and nothing here waits for it: a
hub's sentences follow the hub's own settings, whichever version of the website asks.

The hub's code writes a figure one way, "1,234.50", and hands it to marks(), whole() or exact(). Two functions go the
other way: figures() and strange() read a model's sentence, whose numbers must be the hub's own, written as the business
writes them; and question() writes the amounts of a typed question the one way the question reader knows, so "jobs over
€5.000" is read as "jobs over $5,000" is.

Always "$", for they are no money of the business's: the Census's figures about a ZIP code (they are US dollars), and
what an Ai provider charges (assistant/).
"""
import re
import unicodedata

# the website's four: the decimal mark, and what stands between thousands
FORMATS = {
    "1,234.56": (".", ","),
    "1.234,56": (",", "."),
    "1 234,56": (",", "\u00a0"),
    "1'234.56": (".", "\u2019"),
}
SIGN, FORMAT = "$", "1,234.56"

_now = {"sign": SIGN, "format": FORMAT}
_RUN = re.compile(r"(?<![^\W_])\d(?:[\d.,'\u2019\u00a0\u202f]*\d)?")          # digits, and the marks between them
_FIXED = re.compile(r"\$?\d{1,3}(?:,\d{3})+(?:\.\d+)?|\$\d+(?:\.\d+)?")
_TIMES = r"(?:\s?(?:k|m|thousand|grand|million)\b)?"


# ---------------------------------------------------------------- the settings
def _is_sign(s):
    """Up to eight letters, currency signs and points, and a space at its end: nothing a number is made of."""
    return isinstance(s, str) and 1 <= len(s) <= 8 and s[0] not in " .\u00a0" and \
        all(c.isalpha() or c in ". \u00a0" or unicodedata.category(c) == "Sc" for c in s)


def settings(cfg):
    """(the sign, the number format, what is wrong with them: one line each for a person to read). A value that can't be
    used counts as not set."""
    cfg, wrong = cfg or {}, []
    sign = cfg.get("currency_sign", SIGN)
    if not _is_sign(sign):
        wrong.append(f"currency_sign {str(sign)[:20]!r} can't be used as a sign (like \"€\" or \"CHF \"): amounts are "
                     f"written with {SIGN}")
        sign = SIGN
    pattern = cfg.get("number_format", FORMAT)
    if not isinstance(pattern, str) or pattern not in FORMATS:
        wrong.append(f"number_format {str(pattern)[:20]!r} is none of " + ", ".join(FORMATS) + f": numbers are written "
                     f"like {FORMAT}")
        pattern = FORMAT
    return sign, pattern, wrong


def set_current(cfg):
    """The settings the sentences are written with from here on. Returns settings()'s third part."""
    _now["sign"], _now["format"], wrong = settings(cfg)
    return wrong


def sign():
    """The sign as it stands before a figure ("CHF ")."""
    return _now["sign"]


def pattern():
    return _now["format"]


def standard():
    """Does the business write a figure as the hub's code does ("$1,234.50")?"""
    return _now["sign"] == SIGN and _now["format"] == FORMAT


# ---------------------------------------------------------------- writing
def marks(figure):
    """A figure as the code writes it ("1,234.5", "41.4 years", "12.5%") with the business's marks ("1.234,5")."""
    if _now["format"] == FORMAT:
        return figure
    point, between = FORMATS[_now["format"]]
    return figure.translate({ord(","): between, ord("."): point})


def num(n):
    """A count: "1,250"."""
    return marks(f"{n:,}")


def whole(v):
    """An amount without cents: "$12,345"."""
    return _now["sign"] + marks(f"{float(v):,.0f}")


def exact(v):
    """An amount with its cents: "$12,345.50"."""
    return _now["sign"] + marks(f"{float(v):,.2f}")


def shown(sentence):
    """One of the hub's own fixed sentences, its figures written the business's way: "Jobs over $5,000", "per 1,000
    homes". Never for a sentence that holds a name from the store or the pack."""
    return sentence if standard() else _FIXED.sub(lambda m: m[0][:-len(m[0].lstrip("$"))].replace("$", _now["sign"]) +
                                                  marks(m[0].lstrip("$")), sentence)


def dollars(said, otherwise):
    """A sentence with the word "dollar" in it (`said`) for a business whose sign is "$", the same without the word for
    any other."""
    return said if _now["sign"] == SIGN else otherwise


# ---------------------------------------------------------------- reading
def _shape():
    """One figure written the business's way: its whole part, then its decimals."""
    point, between = FORMATS[_now["format"]]
    b = {",": ",", ".": r"\.", "\u00a0": "[\u00a0\u202f]", "\u2019": "['\u2019]"}[between]
    return re.compile(rf"(\d{{1,3}}(?:{b}\d{{3}})+|\d+)(?:{re.escape(point)}(\d{{1,2}}))?")


def figures(text):
    """[(as written, its value)] of every figure in a sentence, read the business's way. The value is None when the figure
    is not written that way ("5,000" where a comma is the decimal mark), so that no check takes it for a number it knows.
    None instead of a list for a business that writes "$1,234.50": the checks have their own rule for that."""
    if standard():
        return None
    said = str(text or "")
    if _now["sign"].strip()[-1].isalpha():         # "kr1 234": the sign's letters would hide the figure
        said = re.sub(rf"(?<![^\W_]){re.escape(_now['sign'].strip())}[ \u00a0\u202f]?(?=-?\d)", " ", said)
    shape, out = _shape(), []
    for m in _RUN.finditer(said):
        got = shape.fullmatch(m[0])
        out.append((m[0], float(re.sub(r"\D", "", got[1]) + "." + (got[2] or "0")) if got else None))
    return out


def strange(text):
    """What a model's sentence has that this business does not write: a figure in another number format, or another
    currency's sign. "" when there is nothing of the kind, and for every sentence of a business that writes "$1,234.50"."""
    if standard():
        return ""
    for c in str(text or ""):
        if unicodedata.category(c) == "Sc" and c not in _now["sign"]:
            return f"the sign {c}"
    return next((f"the figure {m}" for m, v in figures(text) if v is None), "")


def question(text):
    """A typed question with its amounts written as the question reader knows them: "jobs over €5.000", "jobs over 5 000
    kr" and "jobs over CHF 5'000" are "jobs over $5,000", "within 1,5 miles" is "within 1.5 miles". What is not one of
    the business's own ways to write a number stays as it was typed."""
    if standard():
        return text
    t = str(text or "")
    own, s = _now["sign"] != SIGN, re.escape(_now["sign"].strip())
    point, between = FORMATS[_now["format"]]
    if own:
        t = re.sub(rf"(?<![^\W_]){s}\s?(?=\d)", "$", t, flags=re.I)
    if between != ",":
        b = {".": r"[.\u00a0\u202f]", "\u00a0": "[ \u00a0\u202f]", "\u2019": "['\u2019]"}[between]
        t = re.sub(rf"(?<![\w.,'\u2019])\d{{1,3}}(?:{b}\d{{3}})+(?:{re.escape(point)}\d{{1,2}})?(?![\d'\u2019]|[.,]\d)", _plain, t)
    if point == ",":
        t = re.sub(r"(?<![\w.,])(\d+),(\d{1,2})(?!\d|[.,]\d)", r"\1.\2", t)
    if own:
        t = re.sub(rf"(?<![\w.,$])(\d[\d,]*(?:\.\d+)?{_TIMES})\s?{s}(?![^\W_])", r"$\1", t, flags=re.I)
    return t


def _plain(m):
    """A grouped number as the code writes it: "1.234,50" -> "1,234.50"."""
    whole_part, _, decimals = m[0].partition(FORMATS[_now["format"]][0])
    return re.sub(r"\D", ",", whole_part) + ("." + decimals if decimals else "")
