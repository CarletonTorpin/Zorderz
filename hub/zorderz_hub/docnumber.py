"""What the number of an invoice or an estimate can look like: the website's rule (class-zdz-doc-number.php), said once here
for every part of the hub. A business numbers its paper its own way: "1042", "INV-7", "2026/0014", "A_12", "N\u00ba 12".

1 to 40 characters: letters and digits of any language, and between them a space or one of . / _ - : # and the signs for
"number". It holds at least one letter or digit, and no space at either end. One with spaces has a digit and at most three
words, the first of them not only zeros: "see the paper file" is a sentence.
"""
import re

_PART = r"[^\W_]|[ ./_:#\u2116\u00b0-]"
PATTERN = re.compile(rf"(?=.*[^\W_])(?!0+ )(?:(?=[^ ]+\Z)|(?=.*\d)(?=[^ ]+(?: [^ ]+){{1,2}}\Z))(?:{_PART}){{1,40}}")
# One line of an invoice: its number, and which line it is.
LINE = re.compile(rf"(?=.*[^\W_])(?:{_PART}){{1,46}}")


def ok(number):
    return isinstance(number, str) and PATTERN.fullmatch(number) is not None


def key(number):
    """The number without the zeros in front ("0001042" is invoice 1042); None when it is none."""
    s = str(number or "").strip()
    return (s.lstrip("0") or "0") if ok(s) else None


def line_ok(line_id):
    return isinstance(line_id, str) and LINE.fullmatch(line_id) is not None
