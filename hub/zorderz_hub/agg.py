"""Totals only: real figures for one caller that may see nothing else.

An administrator can give an account on the website a level at which Charts answers it with totals and with nothing
row-level: no name, no address, no invoice, no customer key, no list of records, and no figure about fewer than five
customers. This module is the whole of what such a caller can reach on the hub. It is a part (parts.py) with a block
of its own (`agg_only`), a second and separate path beside Charts' own, not a restricted version of it, so nothing the
Charts page can do reaches this caller by default. It is off until the hub's settings say otherwise:

    "agg": {"mode": "on", "min_customers": 5, "start": "2000-01"}

  * clean()    a version-2 spec is rebuilt from an allow-list: five measures, one period, a time split of none, year or
               month, one grouping (town, ZIP code, product or a tag group), and filters by place, product, work type,
               tag, paid / unpaid and job size. Any other key or value is a refusal, never a best guess.
  * guard()    a question that asks for a list, a name, a single job or a download is refused before it is read.
  * explain()  a question the reader read completely is answered only when the spec that runs accounts for every phrase
               the reader took, every other word asks for nothing, and nothing stands where a name stands.
  * figures()  the hub's own selection and grouping, then the small-group rule: every cell knows how many people are in
               it, and a cell with fewer than the least number is not in the answer in any form. "Nobody" and "one to
               four" so look the same everywhere, and a whole question about either answers "fewer than 5" and nothing
               else, as does one that cannot be counted.
  * windows    whole months only: periods are month tokens or longer (PERIOD), the last whole month is worked out from
               the store's build date and this computer's clock and the first is fixed (data_through(), START), never
               from an invoice's date, and a job size is one of JOB_SIZES. Any finer step, moved a little at a time,
               would read out single invoices.
  * Scan       every piece of free text in a reply is scanned for contact details, long numbers, codes, and capitalised
               words that are not the pack's or Charts' own.

Every refusal is the same sentence, whatever its reason; the reason goes to the audit line as a short code. Every reply
takes a fixed time (wait_out()), so how long an answer took says nothing either.

What is left out on purpose:

  * a median, a largest or a smallest job: each is one real invoice's amount;
  * a model: a question is read by the rules only, and one they cannot place word for word is refused;
  * a guard across questions. One answer taken from another can still show a small group's figure (a town's total, then
    its ZIP codes). Inside ONE answer no two figures give a smaller group's (_total()). A business that does not accept
    that leaves the level off, or raises `min_customers`.
"""
import collections
import copy
import dataclasses
import datetime as dt
import logging
import math
import re
import time

from . import HUB_VERSION, amounts, compute, misses
from .parts import OpError, Part
from .understand import describe, periods as P, spec2 as S

_log = logging.getLogger("zorderz_hub.agg")

MIN_CUSTOMERS = 5                  # the smallest group that ever has a figure; the settings can raise it, never lower it
REFUSAL = "Not available at this access level"
SMALL = "fewer than 5"
CALLER_PER_MINUTE = 60             # every request of this caller together, whatever user id it names


def small_label(n=MIN_CUSTOMERS):
    """What a group below the least size reads as: "fewer than 5", or the higher number the hub is set to."""
    return "fewer than %d" % max(MIN_CUSTOMERS, int(n or 0))


def note_small(n=MIN_CUSTOMERS):
    """Said with EVERY table, whatever is in it: it must not tell whether any group was left out."""
    return "A group with %s customers is never listed here and is in no total." % small_label(n)


DEADLINE_SECONDS = 1.0             # a question and a spec: every reply waits until this much time has passed, since a
                                   # count of nobody is a few milliseconds faster than a count of a few
FLOOR_SECONDS = 0.25               # every other reply takes a whole number of these, at least one: a refusal made before
                                   # the question is read takes as long as one made after
MAX_CELLS = 4000                   # a bigger table is refused as too big, not cut: a cut table is a partial list
MAX_LIST = 40                      # values in one filter
MAX_QUESTION = 300
# A job-size bound is one of these and nothing between: two bounds a cent apart differ by one invoice, and a search
# over the bound would read out invoice totals one by one.
JOB_SIZES = (100, 250, 500, 750, 1000, 1500, 2000, 2500, 3000, 4000, 5000, 7500, 10000, 15000, 20000, 25000, 50000,
             100000)
_BLANK = frozenset({"", "nan", "none", "null", "nat", "<na>"})     # a customer key that names nobody

MEASURES = ("jobs", "customers", "units", "revenue", "avg_job")
MONEY_MEASURES = frozenset({"revenue", "avg_job"})
GRAINS = ("none", "year", "month")
LIST_FILTERS = ("areas", "zips", "regions", "products", "work_types", "tags")
EXCLUDES = ("exclude_areas", "exclude_products", "exclude_work_types", "exclude_tags")
MONEY_FILTERS = ("job_min", "job_max")
KEYS = ("intent", "measure", "periods", "grain", "split", "filters")
# A period here is a month or longer. The hub's own tokens also name one day, one week and "the last n days": with
# those, two totals a day apart would differ by one day's jobs, which is often one invoice.
_YM = r"(?:19|20)[0-9]{2}(?:-(?:q[1-4]|h[12]|winter|spring|summer|fall|(?:0[1-9]|1[0-2])))?"
# "mtd" and "qtd" are the running month and quarter: never whole months, so not periods here
PERIOD = re.compile(r"^(?:all|ytd|this_year|last_[0-9]{1,3}[my]|" + _YM +
                    r"|(?:" + _YM + r"|start)?\.\.(?:" + _YM + r"|now|today)?)$")
# how a chart is drawn or ranked: the reader writes these, and nothing here draws or ranks
IGNORED = ("chart_type", "orientation", "labels", "top_n", "rank", "share")
V1_FILTERS = frozenset(LIST_FILTERS + EXCLUDES + MONEY_FILTERS + ("payment",))

MEASURE_LABEL = {"jobs": "Jobs", "customers": "Distinct customers", "units": "Units", "revenue": "Revenue",
                 "avg_job": "Average job"}
GRAIN_LABEL = {"none": "No time split", "year": "By year", "month": "By month"}
SPLIT_LABEL = {"none": "No grouping", "area": "Town", "zip": "ZIP code", "product": "Product"}
ALL_YEARS = "All years"
OTHER = "(other)"                  # what a group is called when its own name is not one of the pack's

NOTE_SMALL = note_small()
NOTE_OVERLAP = "A job can carry several details, so these groups overlap."
NOTE_PRODUCTS = "A job covering two products counts once under each product."
NOTE_NO_TOTAL = "There is no total for this table: a job or a customer can be in more than one of its groups."
NOTE_UNITS = "Units include estimates where a line has one price for a whole lot."
NOTE_NO_UNITS = "Some jobs have no unit count; they are left blank, not zero."
TOO_BIG = "That is too many groups to show at once. Narrow the dates or take one grouping off."


# ---------------------------------------------------------------- the hub's own switch
# The first month this level counts from: a fixed date, or the setting, and NEVER anything worked out from the data. A
# start taken from the oldest invoice would put that invoice's month into every "all history" label and into which
# early periods are refused. Months before the first invoice are simply months with nobody in them.
START = (2000, 1)
CONFIG = {"mode": "off", "min_customers": MIN_CUSTOMERS, "start": "%04d-%02d" % START}


def start_of(setting):
    """The first day counted: the setting "YYYY-MM" or "YYYY" when given, else START. ValueError for a setting nobody
    can read (the level is then off)."""
    if setting is None:
        return dt.date(START[0], START[1], 1)
    m = re.fullmatch(r"\s*((?:19|20)[0-9]{2})(?:-(0[1-9]|1[0-2]))?\s*", str(setting))
    if not m:
        raise ValueError("start")
    return dt.date(int(m.group(1)), int(m.group(2) or 1), 1)


def settings(cfg):
    """{"mode": "on" | "off", "min_customers": n, "start": date} from the settings' "agg" section. On only when it SAYS
    on: a missing section, " off", false and a typo are all off. The least group can be raised, never lowered below
    MIN_CUSTOMERS; a fraction is rounded up, and a number or a start nobody can read turns the level off rather than
    falling back to less than was meant."""
    raw = (cfg or {}).get("agg")
    if raw is True or isinstance(raw, str):
        raw = {"mode": "on" if raw is True else raw}
    if not isinstance(raw, dict):
        raw = {}
    off = {"mode": "off", "min_customers": MIN_CUSTOMERS, "start": start_of(None)}
    try:
        least = raw.get("min_customers", MIN_CUSTOMERS)
        if isinstance(least, bool):
            raise ValueError("a yes/no is not a number")
        off["min_customers"] = max(MIN_CUSTOMERS, min(1_000_000, math.ceil(float(str(least).strip()))))
        off["start"] = start_of(raw.get("start"))
    except (TypeError, ValueError, OverflowError):
        return off
    mode = raw.get("mode")
    on = isinstance(mode, str) and mode.strip().lower() == "on"
    return {**off, "mode": "on" if on else "off"}


# ---------------------------------------------------------------- the question guard
# A question that asks for rows, for one record or for a way out of the page. These are refused before anything reads
# the question: the reader would answer several of them with a count ("list the customers in Northtown" reads as
# customers by year), which is harmless and is not what was asked. Lower-cased text; whole words.
_ROWS = re.compile(
    r"\b(?:list|lists|listing|listed|enumerate|itemi[sz]e|roster|directory|names?|named|"
    r"address(?:es)?|phone\s+numbers?|phones|e-?mail\s+address(?:es)?|e-?mails|contacts?|"
    r"export(?:s|ed)?|download(?:s|ed)?|csv|spreadsheet|excel|"
    r"search|look\s?up|drill(?:\s?down)?|details?\s+(?:of|for|on)|line\s+items?|invoice\s+lines?|"
    r"gate\s+codes?|lock\s?box(?:es)?|alarm\s+codes?|pass\s?codes?|access\s+codes?|key\s?pad|notes?|"
    r"invoice\s+(?:numbers?|nos?\.?|ids?|#)|estimate\s+(?:numbers?|nos?\.?|ids?|#)|customer\s+(?:keys?|ids?|numbers?)|"
    r"which\s+(?:customers?|clients?|people|person|homeowners?|households?|invoices?|estimates?|payments?|jobs?)|"
    r"(?:each|every|per|by|individual|single|specific|one)\s+(?:customer|client|person|homeowner|household|invoice|"
    r"estimate|payment)s?|"
    r"(?:each|every|individual|single|specific)\s+(?:job|sale|order|ticket)s?|"
    r"(?:top|best|biggest|largest|smallest|worst)\s+(?:\d+\s+)?(?:customers?|clients?|people|homeowners?|households?))\b")
# "who" asks for a person when it leads the question ("who are our customers in Northtown", "tell me who paid"); inside
# one it is only a joining word ("customers who have a paid job"), and that question is an ordinary count
_WHO = re.compile(r"(?:^|[.?!;:]\s*)\s*(?:and\s+|so\s+|but\s+|ok(?:ay)?\s*,?\s+)?(?:who|whom|whose)\b|"
                  r"\b(?:tell|show|see|know|say|find|give)\s+(?:me\s+|us\s+)?(?:who|whom|whose)\b")
_ONE_RECORD = re.compile(
    r"\b(?:median|medians|maximum|minimum|max|min|outliers?|"
    # "the biggest job", and with what kind of job between them: "biggest bench jobs" (never across "by", "in",
    # "for", "of" or "per": "biggest towns by jobs" ranks towns)
    r"(?:largest|biggest|smallest|highest|lowest|priciest|cheapest|most\s+expensive|least\s+expensive)\s+"
    r"(?:(?!(?:by|in|for|of|per|and|or)\b)[a-z0-9'$,.%/-]+\s+){0,3}?"
    r"(?:job|jobs|invoice|invoices|sale|sales|order|orders|ticket|tickets|estimate|estimates|payment|"
    r"payments))\b")
# one record pointed at: "that customer", "this job", "the last job in Northtown", "the same invoice"
_ONE_OF = re.compile(
    r"\b(?:that|this|the\s+same|a\s+certain|a\s+particular|a\s+single|"
    r"(?:the|our|my)\s+(?:very\s+)?(?:first|last|latest|newest|oldest|next|previous|most\s+recent|earliest|only))\s+"
    r"(?:customer|client|person|homeowner|household|invoice|estimate|payment|job|sale|order|ticket)\b")
# what a question may hold beyond plain English letters, digits and punctuation: typographic quotes and dashes
_PLAIN_EXTRA = frozenset("\u2018\u2019\u201c\u201d\u2013\u2014\u2026\u00a0")
_NUMBERED = re.compile(r"(?:#\s*\d|\b(?:invoice|estimate|inv|est)\.?\s*#?\s*\d{2,}|"
                       # one record by its number: "job 2025", "customer 4", "order no. 77", "ticket id 9"
                       r"\b(?:job|invoice|estimate|customer|client|order|ticket|account|sale|payment)\s+"
                       r"(?:(?:number|num|no|id|nr)\b\.?\s*)?#?\s*\d|"
                       r"\b(?:jobs|invoices|estimates|customers|clients|orders|tickets|accounts)\s+(?:number|num|no|id|nr)\b|"
                       # a number named as a number after any word: "revenue id 2025"
                       r"\b(?:numbers?|nums?|nos?|ids?|nrs?)\b\.?\s*#?\s*\d)")
# a window with one open side: "after 2020", "before March", "up to last month", "until 2022". Does it take its year or
# month in? The reader has one answer and the asker another, so it is not answered either way ("since 2020" and "from
# 2020 to 2022" are read as people mean them)
_ONE_SIDED = re.compile(r"\b(?:after|before|until|till|prior\s+to|up\s+to(?!\s+\$)|as\s+of|earlier\s+than|later\s+than|"
                        r"no\s+later\s+than|not\s+after|not\s+before)\b")
# "since the start of 2020", "2020 on", "in 2020 and onward": the reader reads them as 2020 alone
_ON_FROM = re.compile(r"\b(?:start|beginning|begin|end|middle)\s+of\b|"
                      r"\b(?:19|20)[0-9]{2}\s+(?:and\s+)?(?:on|onwards?|forwards?|and\s+(?:later|after|beyond|since))\b")
# a day or a week is never a period at this level; the reader would drop the word and answer for all history
_SHORT = re.compile(r"\b(?:today|todays|tonight|yesterday|yesterdays|tomorrow|daily|weekly|nightly|hourly|"
                    r"(?:this|last|past|previous|next|per|by|each|every|a|one|the)\s+(?:day|week|weekend|night|morning|"
                    r"afternoon|evening|hour)s?|days?|weeks?|weekends?|"
                    r"mondays?|tuesdays?|wednesdays?|thursdays?|fridays?|saturdays?|sundays?)\b")
# one period at a time here: a comparison ("2024 vs 2025", "compared to last year") is another answer
_COMPARE = re.compile(r"\b(?:vs\.?|versus|compare[ds]?|comparing|comparisons?|against)(?![a-z])")
# Signs that carry a meaning the reader drops ("jobs != Northtown", "revenue 2025 -Northtown", "2025+", "2020.."):
# refused wherever they stand. A dash only between two letters or digits ("2025-03", "year-to-date"); "/" only in
# "w/o"; "+" only at the end of an amount ("$500+", "$10k+ jobs"), never after a year; ".." and "..." never.
_AMOUNT_PLUS = re.compile(r"(\$[0-9][0-9,]*(?:\.[0-9]+)?k?|\b[0-9][0-9,]*k)\+(?=\s|$)")
_SIGNS = re.compile(r"[!~=<>*+\\|^&#@()\[\]{}\"`\u201c\u201d\u2026]|\.\s*\.|(?<![a-z0-9])[-\u2013\u2014]|[-\u2013\u2014](?![a-z0-9])|(?<!\bw)/|/(?!o\b)")


def guard(question):
    """Why this question is refused before it is read ("letters", "signs", "numbered", "rows", "who", "one_record",
    "short", "compare", "window"), or None."""
    q = str(question or "").lower().strip()
    if any(ord(c) > 127 and c not in _PLAIN_EXTRA for c in q) or any(ord(c) < 32 or ord(c) == 127 for c in q):
        # the reader reads plain English words only: a name in another script, a fraction sign or an invisible
        # character would be dropped and the rest answered
        return "letters"
    if _SIGNS.search(_AMOUNT_PLUS.sub(r"\1", q)):
        return "signs"
    if _NUMBERED.search(q):
        return "numbered"
    if _ROWS.search(q):
        return "rows"
    if _WHO.search(q):
        return "who"
    if _ONE_RECORD.search(q) or _ONE_OF.search(q):
        return "one_record"
    if _SHORT.search(q):
        return "short"
    if _COMPARE.search(q):
        return "compare"
    if _ONE_SIDED.search(q) or _ON_FROM.search(q):
        return "window"
    return None


_NUM = re.compile(r"(?<![A-Za-z0-9_.])\$?([0-9][0-9,]*(?:\.[0-9]+)?)(?![A-Za-z0-9_])")


def numbers_placed(question, spec):
    """Is every number in the question in what was read? The reader drops a number it has no place for ("customer
    12345", the day of "2025-03-14", "top 5"), and the answer would then be for a question nobody asked. A number is
    placed when it is in the period, a ZIP code, a job-size bound or one of the pack's own values."""
    text = str(question or "")
    period = str(spec.get("period", ""))
    for m in list(re.finditer(r"(?<![0-9A-Za-z_.-])((?:19|20)[0-9]{2})-(0[1-9]|1[0-2])(?![0-9A-Za-z_-])", text)):
        if m.group(0) not in re.findall(r"(?:19|20)[0-9]{2}-(?:0[1-9]|1[0-2])", period):
            return False                  # a month written as digits that is not the period that was read
        text = text.replace(m.group(0), " ", 1)
    said = [(m.group(1).replace(",", "").rstrip("."), m.group(0).startswith("$")) for m in _NUM.finditer(text)]
    if not said:
        return True
    return all(_number_placed(n, spec, amount) for n, amount in said)


def _number_placed(n, spec, amount=False):
    """One number as typed ("2025", "2,000", "00011"): is it in what was read? As a whole value: a year of the period
    or the count of "the last n months", a ZIP code, a job-size bound, or a number that stands alone in one of the
    pack's own values. Never as part of another number ("110" is not in "00110"), and never as the digits of a month
    the question named in words. A number typed with a dollar sign (`amount`) is placed only as a job-size bound."""
    n = str(n).replace(",", "").lstrip("$").rstrip(".")
    try:
        x = float(n)
    except ValueError:
        return False
    if x != x or x in (float("inf"), float("-inf")):
        return False
    f = spec.get("filters") or {}
    if x in {float(f[k]) for k in MONEY_FILTERS if f.get(k) is not None}:
        return True
    if amount:
        return False                      # "$2025" is an amount: never the year 2025, a ZIP code or a count of months
    period = str(spec.get("period", ""))
    counted = {int(y) for y in re.findall(r"(?<![0-9])((?:19|20)[0-9]{2})(?![0-9])", period)}      # its years
    for c, unit in re.findall(r"last_([0-9]{1,3})([my])", period):                                   # "the last 12 months"
        counted.add(int(c))
        if unit == "m" and int(c) % 12 == 0:
            counted.add(int(c) // 12)                    # "the last 2 years" is read as the last 24 months
    if x == int(x) and int(x) in counted:
        return True
    pieces = set()
    for k in LIST_FILTERS + EXCLUDES:
        for v in f.get(k) or []:
            # a number that stands alone in the value ("Paint 50%" has 50); "2B Block" has none: its 2 is part of a word
            pieces.update(re.findall(r"(?<![0-9A-Za-z.])[0-9]+(?:\.[0-9]+)?(?![0-9A-Za-z])",
                                     re.sub(r"(?<=[0-9]),(?=[0-9])", "", str(v))))
    return n in pieces


# ---------------------------------------------------------------- is the question explained by the spec?
# The hub's reader is forgiving: it drops the words it has no use for, corrects typing, and takes some phrases without
# doing anything with them. On the Charts page that helps. Here every one of those would be a wrong answer given with a
# straight face: "customers with MORE THAN ONE job" as every customer, "revenue for WILL" as the company's, "jobs EXCEPT
# 2025" as 2025. So the rule is turned round. The reader says everything it did (Reading.hits, .tokens, .time_tokens,
# .skipped), and a question is answered only when ALL of this holds:
#   * every phrase the reader took is in the spec that will run: a measure word is THE measure, a grouping word is THE
#     grouping, a town or product is in the filters, an "except" has something it left out, a "top" or a "by" has a
#     grouping to work on; a phrase of any other kind (a salesperson, a share, "only", "instead", weather ...) is not
#     answered at all;
#   * the measure was said (a question of nothing but small words is not "revenue, all history");
#   * every word no phrase took is on HARMLESS: a short list of words that ask for nothing;
#   * a number no phrase took is a ZIP code the spec filters by;
#   * a word typed with a capital inside the question is one of the pack's own (a town, a product, a tag), part of the
#     date, or a word the reader took that is nobody's name ("Revenue by Town"): "revenue for An" and "jobs Bill 2025"
#     name somebody (NAMELIKE: the reader's own words that are also people's names);
#   * nothing stands where a name stands: after "for", "from", "to", "with", "of" or "by", a word that asks for nothing,
#     a second word for the same measure, or a ranking or chart word, with nothing after it that it could belong to
#     ("revenue for bill in 2025", "jobs for best by town", "revenue for an in 2025").
# What this cannot do: tell a name typed without a capital from a word the reader has another use for ("jobs for may" is
# the month). The answer is then for what the title and the chips say, which is always everything that was counted;
# nothing about the person is in it.
HARMLESS = frozenset("""
a an the of in on at for our we is are was were be been am do does did done have has had having
it its what what's whats which how's hows please show showing shows give tell get got see let let's lets
and or with total totals count counts number numbers amount amounts overall altogether all whole entire any
chart charts graph graphs plot display draw figure figures stats statistics data view find
sale sales sell sells selling sold make made
distinct unique different during within across as
we're we've weve it's
""".split())
# Not on it, though they ask for nothing by their grammar: "my" and "i" ("jobs i sold" is one person's work, answered
# with the company's), "id", "company" (a customer type), "there" (a place this level has no context for), "need",
# "like", "look", "know", "about" (asked as something else), "can", "could", "would" (a guess answered as the actual
# figure), and any word for a kind of product.
# words about the shape of the answer: nothing to ask for unless the answer has groups or a time split
SHAPE_WORDS = frozenset("break breakdown broken down split group grouped separate separated".split())
PROPER_KINDS = frozenset({"area", "region", "term"})        # phrases that are the pack's own names
_ACRONYMS = frozenset({"zip", "ytd", "q1", "q2", "q3", "q4"})
# words the reader takes as a measure, a ranking or a kind of chart that are also first names or surnames: typed with a
# capital inside a question, each is taken for the name. (A grouping word is not here: "by Brand" is answered only when
# the answer IS grouped by brand, and its title says so.)
NAMELIKE = frozenset("bill gross count sale sales money job best max min peak record top line ring stack pie table donut".split())
# "customers with a paid JOB", "customers who had JOBS": the job is the condition that makes somebody a customer here,
# not a second thing to count. Only right after one of these words; "customers with many jobs" is not this.
_JOB_CONDITION = frozenset({"a", "the", "paid", "unpaid", "had", "have", "has", "having", "with", "any", "some"})
_NAME_AFTER = frozenset({"for", "from", "to", "with", "of", "by"})          # "... for <a name>"
# the payment words this level reads as they are meant; "money in", "unbilled", "overdue" and "partly paid" are read as
# paid or unpaid on the Charts page and are neither
PAY_PLAIN = frozenset({"paid", "unpaid", "un paid", "not paid", "not yet paid", "fully paid", "that paid", "who paid",
                       "that have paid", "who have paid"})
_STEP_OVER = frozenset({"measure", "grain", "dim", "typeword", "split_intro", "trend", "howmany"})
_DATE_LEAD = frozenset({"the", "a", "an", "all", "any", "of", "in", "during", "for", "whole", "entire", "first",
                        "second", "third", "fourth", "last", "1st", "2nd", "3rd", "4th", "half", "quarter"})
_EXCLUDE_WORD = re.compile(r"\b(?:except|excluding|exclude[sd]?|without|w/o|minus|omit\w*|leav\w*\s+out|other\s+than|"
                           r"not\s+including|but\s+not|apart\s+from|aside\s+from|ignor\w*|drop\w*|remov\w*)\b")
_SIZE_WORD = re.compile(r"\$\s?[0-9]|\b[0-9][0-9,]*\s?k\b|\b(?:over|under|above|below|more\s+than|less\s+than|at\s+least|"
                        r"bigger\s+than|smaller\s+than|grand|thousand|hundred|bucks|dollars?)\b")
_PLURAL = frozenset({"jobs", "sales", "orders", "invoices", "tickets", "projects"})
_NAME_BEFORE = frozenset({"in", "by", "for", "during", "per", "since", "from", "and", "or"})
_ARTICLES = frozenset({"a", "an", "the", "our", "my", "all", "any", "its", "your"})


def _styled(tokens):
    """Is the question typed in capitals or Title Case ("JOBS IN 2025", "Jobs By Town In 2025"), so that a capital means
    nothing in it? Every word capitalised, or most of three or more. The other rules still hold for it."""
    words = [typed for _text, typed in tokens if typed[:1].isalpha()]
    caps = sum(1 for w in words if w[:1].isupper())
    return (len(words) >= 2 and caps == len(words)) or (len(words) >= 3 and caps / len(words) > 0.6)


def explain(reading, spec, pack=None):
    """Why a question the reader read completely is still not answered at this level, as a short code for the audit
    line, or None when the spec that will run accounts for all of it (see the rule above). `reading` is the reader's
    own account (understand/read.py Reading: hits, tokens, time_tokens, skipped); `spec` is clean()'s."""
    hits = sorted((h for h in (getattr(reading, "hits", None) or []) if isinstance(h, dict)),
                  key=lambda h: int(h.get("start", 0)))
    tokens = [(str(t[0]), str(t[1])) for t in (getattr(reading, "tokens", None) or [])]
    time_tok = set(getattr(reading, "time_tokens", None) or [])
    f = spec.get("filters") or {}
    measure, split, grain = spec["measure"], spec["split"], spec["grain"]
    cut = split != "none" or grain != "none"
    left_out = any(f.get(k) for k in EXCLUDES)
    said_measure = False
    in_hit, one_word, measures_at = {}, {}, []
    sized = f.get("job_min") is not None or f.get("job_max") is not None

    def fold(values):
        return {str(v).casefold() for v in values or []}
    for h in hits:
        kind, value = h.get("kind"), h.get("value")
        start, end = int(h.get("start", 0)), int(h.get("end", 0))
        for i in range(start, end):
            in_hit[i] = kind
        if end - start == 1:
            one_word[start] = kind
        if kind == "measure":
            before = tokens[start - 1][0] if 0 < start <= len(tokens) else ""
            if value == "avg_job" and (set(str(h.get("phrase", "")).split()) & _PLURAL or
                                       (end < len(tokens) and tokens[end][0] in ("per", "a", "each", "every"))):
                return "average"            # "average jobs per month" asks for a count, not the average invoice
            if value == "customers" and measure == "customers" and said_measure:
                return "measure"            # "customers who were customers in 2025 and 2026": both years, not a table
            if value == measure:
                if said_measure and (end - start == 1 and str(h.get("phrase", "")) in NAMELIKE or
                                     any(one_word.get(a) == "measure" and tokens[a][0] in NAMELIKE for a in measures_at)):
                    return "name"           # "Bill revenue in 2025", "BILL REVENUE 2025"
                said_measure = True
                measures_at.append(start)
            elif value == "jobs" and measure == "customers" and before in _JOB_CONDITION:
                pass                        # "customers with a paid JOB": the job makes somebody a customer here
            elif value == "jobs" and sized:
                pass                        # "revenue from JOBS over $5,000": the jobs are what the size is of
            else:
                return "measure"            # a second measure ("customer revenue", "revenue by job")
        elif kind == "howmany":
            pass
        elif kind in ("dim", "typeword"):
            if not (value == split or (value == "area" and split == "zip")):
                return "grouping"
        elif kind == "zip":
            if split != "zip" and not f.get("zips"):
                return "grouping"
        elif kind == "split_intro":
            if not cut:
                return "grouping"           # "by", "for each" with nothing after it that this level groups by
        elif kind == "grain":
            if value != grain:
                return "grain"
        elif kind == "trend":
            if grain == "none":
                return "grain"
        elif kind == "rank":
            if not cut or value == "bottom":
                return "rank"               # the least of a table that leaves its small groups out is not the least
        elif kind == "area":
            if str(value).casefold() not in fold(f.get("areas")) | fold(f.get("exclude_areas")):
                return "value"
        elif kind == "region":
            if str(value).casefold() not in fold(f.get("regions")):
                return "value"
        elif kind == "term":
            named = False
            for key in ("products", "tags", "work_types"):
                for v in h.get(key) or []:
                    named = True
                    if str(v).casefold() not in fold(f.get(key)) | fold(f.get("exclude_" + key)):
                        return "value"
            if not named or h.get("customer_type"):
                return "term"
        elif kind == "exclude":
            if not left_out:
                return "exclude"            # "except", "excluding", "without" with nothing this level can leave out
        elif kind in ("chart", "orientation"):
            if end - start == 1 and str(h.get("phrase", "")) in NAMELIKE:
                return "name"               # "Ring jobs 2025", "Stack jobs 2025": a one-word chart word can be a name
            # how it is drawn: nothing here draws
        elif kind == "labels":
            if value == "percent":
                return "share"
        elif kind == "special_payment":
            if str(h.get("phrase", "")).lower() not in PAY_PLAIN or value != f.get("payment"):
                return "payment"
        elif kind == "to_date":
            if spec["period"] not in ("ytd", "this_year") and not str(spec["period"]).endswith(("..", "..now", "..today")):
                return "period"
        else:
            return ("said_" + str(kind))[:40]
    if not said_measure:
        return "no_measure"
    # After "except", "excluding", "without" ..., EVERY town, product, detail or work type said later in the question
    # must be left out, all its values ("jobs excluding Northtown and unpaid" would otherwise leave Northtown out and
    # count only the unpaid). Nothing of a region, a ZIP code, the payment or a date is ever left out here, so any of
    # those after an exclude word refuses.
    ex_at = [int(h.get("end", 0)) for h in hits if h.get("kind") == "exclude"]
    if ex_at:
        after = min(ex_at)
        for i in sorted(t for t in time_tok if t >= after):
            prev = i - 1
            while prev >= after and prev not in time_tok and (tokens[prev][0] in _DATE_LEAD or
                                                              in_hit.get(prev) in _STEP_OVER):
                prev -= 1                   # "... and the first quarter of 2025", "... and the jobs in 2025"
            if prev == after - 1 or (prev not in time_tok and 0 <= prev < len(tokens)
                                     and tokens[prev][0] in ("and", "or", "nor", "plus", "also", "with")):
                return "exclude"            # "jobs except 2025", "revenue excluding Northtown and 2025" (not "... in 2025")
        if (f.get("job_min") is not None or f.get("job_max") is not None):
            raw_q = str(getattr(reading, "question", "") or "")
            q = raw_q.lower()
            ex = _EXCLUDE_WORD.search(q)
            sizes = [m.start() for m in _SIZE_WORD.finditer(q)]
            try:
                from .understand import read as _read_mod
                js = _read_mod.job_size(raw_q, pack)
                sizes += [int(a) for a, _b in ((js or (None, None, []))[2] or [])]
            except Exception:                                 # noqa: BLE001
                return "exclude"            # cannot tell where the size stands: not answered
            if ex and sizes and max(sizes) > ex.start():
                return "exclude"            # "jobs excluding Northtown jobs over $500": the size stands after it
        for x in hits:
            if int(x.get("start", 0)) < after:
                continue
            k = x.get("kind")
            if k == "area":
                if str(x.get("value")).casefold() not in fold(f.get("exclude_areas")):
                    return "exclude"
            elif k == "term":
                for key in ("products", "tags", "work_types"):
                    for v in x.get(key) or []:
                        if str(v).casefold() not in fold(f.get("exclude_" + key)):
                            return "exclude"
            elif k in ("region", "zip") or str(k).startswith("special_"):
                return "exclude"
        zips = {str(z) for z in f.get("zips") or []}
        if zips and any(tokens[j][0] in zips for j in range(after, len(tokens))):
            return "exclude"                # "jobs excluding Northtown 00011": a ZIP code is never left out here
    styled = _styled(tokens)
    for i, (text, typed) in enumerate(tokens):
        if i == 0 or styled or not typed[:1].isupper() or typed == "I":
            continue
        if i in time_tok or in_hit.get(i) in PROPER_KINDS:
            continue
        if typed.isupper() and text in _ACRONYMS:
            continue
        if i in in_hit and text not in NAMELIKE:
            continue                        # "Revenue by Town in 2025": a word the reader took, and nobody's name
        return "name"                       # a capital on a word no phrase took ("An", "Will"), or on a name-like one
    left = {int(item[2]): str(item[0]).lower() for item in getattr(reading, "skipped", None) or []
            if isinstance(item, (list, tuple)) and len(item) > 2}
    for i, (text, _typed) in enumerate(tokens):
        # where a name stands: "<for|from|to|with|of|by> WORD <end | in | by | a date ...>"
        if i == 0 or tokens[i - 1][0] not in _NAME_AFTER or i in time_tok:
            continue
        nxt = tokens[i + 1][0] if i + 1 < len(tokens) else None
        last = nxt is None or nxt in _NAME_BEFORE or in_hit.get(i + 1) in ("split_intro", "grain", "trend")
        dated = i + 1 in time_tok
        if i in left and left[i] in HARMLESS:
            if last or (dated and left[i] not in _ARTICLES):
                return "name"               # "revenue for an in 2025", "jobs for do", "jobs for see 2025"
        elif one_word.get(i) in ("rank", "chart", "orientation", "labels", "trend") and (last or dated):
            return "name"                   # "jobs for best by town", "jobs for pie in 2025"
        elif one_word.get(i) == "measure" and i in measures_at and (last or dated) and any(at < i for at in measures_at):
            return "name"                   # "revenue for bill in 2025"
    zips = collections.Counter(str(z) for z in f.get("zips") or [])
    for item in getattr(reading, "skipped", None) or []:
        text, _typed, at = (list(item) + ["", 0])[:3] if isinstance(item, (list, tuple)) else (item, item, 0)
        t = str(text).lower().replace("\u2019", "'").strip("'")
        if not t:
            continue
        if re.fullmatch(r"\$?[0-9][0-9,]*(?:\.[0-9]+)?", t):
            n = t.lstrip("$").replace(",", "")
            if zips[n] <= 0:
                return "number"             # a number nothing took, and no ZIP code of the spec
            zips[n] -= 1
        elif any(c.isdigit() for c in t):
            return "unread"                 # "5th", "10023rd"
        elif t in HARMLESS:
            pass
        elif t in ("many", "much") and int(at) > 0 and tokens[int(at) - 1][0] == "how":
            pass
        elif t in ("me", "us") and int(at) > 0 and tokens[int(at) - 1][0] in ("show", "give", "tell", "let", "get", "send"):
            pass                            # "show me", "give us"; never "jobs me sold"
        elif t in SHAPE_WORDS and cut:
            pass
        elif t == "from" and in_hit.get(int(at) + 1) in ("measure", "term", "area", "region") and \
                not (int(at) > 0 and tokens[int(at) - 1][0] in SHAPE_WORDS):
            pass                            # "revenue from garden lamps", "customers from Northtown"
        elif t in ("that", "who", "whose") and in_hit.get(int(at) - 1) == "measure":
            pass                            # a joining word: "jobs that are unpaid", "customers who have a paid job"
        else:
            return "unread"
    return None


# ---------------------------------------------------------------- the spec
class Before(Exception):
    """A period that ends before the first month counted here: answered exactly as a period with nobody in it, never
    refused, so that neither tells where the data starts. `window` is the period as asked, for the title."""

    def __init__(self, window):
        super().__init__("before")
        self.window = window


class Refused(Exception):
    """A request this level does not answer. `code` goes to the audit line; the caller hears only REFUSAL."""

    def __init__(self, code):
        super().__init__(code)
        self.code = code


def _tag_splits(pack):
    return ["tag_" + g["key"] for g in getattr(pack, "tag_groups", None) or []]


def splits(pack):
    out = ["none", "area"]
    if getattr(pack, "zips", None):
        out.append("zip")
    return out + ["product"] + _tag_splits(pack)


def split_label(pack, split):
    if split in SPLIT_LABEL:
        return SPLIT_LABEL[split]
    return pack.tag_group_for_split(split) or split[4:].replace("_", " ").capitalize()


def clean(raw, pack, anchor, first, money=True):
    """The spec this level runs, rebuilt from the allow-list: {intent, measure, period, grain, split, filters}. Raises
    Refused for any key, value or shape outside it. Nothing is dropped quietly except the keys that only say how a
    chart is drawn (IGNORED), and a "map" of towns is read as what it counts: jobs by ZIP code."""
    if not isinstance(raw, dict) or not raw or len(raw) > 24:
        raise Refused("shape")
    for k in raw:
        if k not in KEYS and k not in IGNORED:
            raise Refused("key_" + k if k in S.KEYS else "key")
    if raw.get("share") or raw.get("labels") in ("percent", "value_percent"):
        raise Refused("share")                             # a share is a different answer from the figures here
    measure = raw.get("measure", S.DEFAULTS["measure"])
    if measure not in MEASURES:
        raise Refused("measure")
    if measure in MONEY_MEASURES and not money:
        raise Refused("money")
    periods = raw.get("periods", list(S.DEFAULTS["periods"]))
    if isinstance(periods, str):
        periods = [periods]
    if not isinstance(periods, list) or len(periods) != 1 or not isinstance(periods[0], str):
        raise Refused("periods")
    token = periods[0].strip().lower()
    if not token.isascii() or not S.PERIOD_RE.match(token) or not PERIOD.match(token) or token == "..":
        raise Refused("periods")
    grain = raw.get("grain") or "none"
    if grain not in GRAINS:
        raise Refused("grain")
    split = raw.get("split") or "none"
    if split == "area" and raw.get("chart_type") == "map" and getattr(pack, "zips", None):
        split = "zip"
    if not isinstance(split, str) or split not in splits(pack):
        raise Refused("split")
    intent = raw.get("intent") or "chart"
    if intent not in ("chart", "number"):
        raise Refused("intent")
    rf = raw.get("filters")
    if rf is None:
        rf = {}
    if not isinstance(rf, dict) or len(rf) > 16:
        raise Refused("filters")
    filters = {}
    for k, v in rf.items():
        if k in LIST_FILTERS or k in EXCLUDES:
            if v in (None, [], ""):
                continue
            if not isinstance(v, list) or len(v) > MAX_LIST or \
                    not all(isinstance(x, str) and 0 < len(x) <= 80 for x in v):
                raise Refused("filter_" + k)
            filters[k] = list(dict.fromkeys(_own_spelling(pack, k, x) for x in v))
        elif k == "payment":
            if v in (None, "", "any"):
                continue
            if v not in ("paid", "unpaid"):
                raise Refused("filter_payment")
            filters[k] = v
        elif k in MONEY_FILTERS:
            if v is None:
                continue
            if not money:
                raise Refused("money")
            if isinstance(v, bool) or not isinstance(v, (int, float)) or v != v or float(v) not in JOB_SIZES:
                raise Refused("job_size")
            filters[k] = float(v)
        else:
            raise Refused("filter")
    spec = {"intent": "number" if grain == "none" and split == "none" else "chart", "measure": measure,
            "period": token, "grain": grain, "split": split, "filters": filters}
    # every value from the pack's own lists, every period one the data can answer: the hub's own check
    problems = S.check(_v2(spec), pack, anchor, first)
    if problems:
        raise Refused("value")
    return spec


def _own_values(pack):
    """filter -> {the value as anyone might type it (lower case, single spaces): the pack's own spelling}"""
    got = getattr(pack, "_agg_values", None)
    if got is None:
        def table(values):
            return {" ".join(str(v).split()).casefold(): str(v) for v in values or []}
        zips = getattr(pack, "zips", None) or {}
        got = {"areas": table(pack.areas), "regions": table(getattr(pack, "regions", None) or {}),
               "products": table(pack.products), "work_types": table(pack.work_types),
               "tags": table(getattr(pack, "tags", None) or []),
               "zips": {str(z): str(z) for z in zips if re.fullmatch(r"[0-9]{5}", str(z))}}
        try:
            pack._agg_values = got
        except Exception:                                     # noqa: BLE001
            pass
    return got


def _own_spelling(pack, key, value):
    """One filter value as the pack spells it, or a refusal: nothing a caller typed is ever said back as typed."""
    table = _own_values(pack).get(key[8:] if key.startswith("exclude_") else key) or {}
    own = table.get(" ".join(str(value).split()).casefold())
    if own is None:
        raise Refused("value")
    return own


def wait_out(started, now=None, sleep=None, step=None, deadline=0.0):
    """Sleep until the reply has taken a whole number of `step`s (FLOOR_SECONDS) since `started`, at least one, or until
    `deadline` when it is still to come. Returns the seconds slept. A step of 0 waits for nothing."""
    step = FLOOR_SECONDS if step is None else step
    if not step or step <= 0:
        return 0.0
    took = max(0.0, (now if now is not None else time.time()) - started)
    if deadline and took < deadline:
        wait = deadline - took                # an answer: the same deadline whatever was counted
        (sleep or time.sleep)(wait)
        return wait
    target = max(1, math.ceil(took / step - 1e-9)) * step
    wait = max(0.0, target - took)
    if wait > 0:
        (sleep or time.sleep)(wait)
    return wait


def hub_today():
    """This computer's own date. The date a request carries comes from the website; this one is the hub's own."""
    return dt.date.today()


def data_through(meta, here):
    """The last COMPLETE day the store covers, or None when nobody can say.

    By the clock alone, never by what the invoices say: the day before the store was last built (meta built_at; an
    import holds every invoice dated before the day it ran), and never later than the day before this computer's date
    `here`. If the newest invoice's date decided, one job dated the 30th, or its absence, would make that month whole or
    not, and two requests a day apart would tell the day of one invoice.

    A store built today from an OLD export is therefore taken to run through yesterday: its last months read low, or
    "fewer than 5". That is for Charts' own "data as of" and the hub's self-check to say, not for this level to work out
    from single invoices. A store with no build date covers nothing this level can vouch for: every question is refused
    until an import has run (store.save() always writes one)."""
    try:
        built = dt.date.fromisoformat(str((meta or {}).get("built_at") or "")[:10])
    except (ValueError, TypeError):
        return None
    return min(built, here) - dt.timedelta(days=1)


def month_before(day):
    """The last day of the month before `day`'s month: the last month that is over on that day."""
    return dt.date(day.year, day.month, 1) - dt.timedelta(days=1)


def window_of(period, today, end, first, behind=False):
    """The window one period token counts, inside the whole-month span [first, end]. "ytd" and "this_year" are the
    asker's year (`today`), not the year of the last whole month: in January they would otherwise read as last year.
    Every other token is read against the span's end, where "the last n months" are the last n whole ones, unless the
    store is `behind` (its last whole month is older than the month before the asker's day): they are then refused,
    never quietly counted for older months. Raises Refused when no whole month of the period is in the span."""
    token = str(period).strip().lower()
    asked = str(today.year) if token in ("ytd", "this_year") else token
    if behind and token.startswith("last_"):
        raise Refused("period")
    try:
        w = P.resolve(asked, end, first)
    except (P.PeriodError, ValueError, OverflowError):
        raise Refused("period") from None
    if w.end < first:
        raise Before(w)
    if w.start > w.end or w.start < first:
        raise Refused("period")
    label = w.label
    if token == "all":
        set_start = first != dt.date(START[0], START[1], 1)
        label = "All history (" + (first.strftime("%b %Y") + " to " if set_start else "to ") + w.end.strftime("%b %Y") + ")"
    elif token == "last_1m":
        label = "Last month (" + P._span_label(w.start, w.end) + ")"          # not "Last 1 months"
    elif token == "last_1y":
        label = "Last year (" + str(w.start.year) + ")"                       # not "2025-2025"
    if ".." in asked and (w.partial or w.end < (w.natural_end or w.end)):
        # a range that runs past the last whole month is named for what is counted ("Sep 2026", not "Sep-Dec 2026")
        label = P._to_now_label(w.start, w.end) if asked.endswith(("..", "..now", "..today")) else P._span_label(w.start, w.end)
    return P.Window(w.start, w.end, label, token, w.partial, w.natural_end)


def whole_months(through, first, today=None):
    """The data's span cut to whole months: (the last day of the last complete month, the first day of the first).

    The end is the last month that is over both by what the store covers (`through`, data_through()) and, when `today`
    is given, on the asker's day. The start is `first` (start_of()), or the month after it if it is not a month's first
    day. Refused when there is no whole month between them."""
    if through is None or first is None:
        raise Refused("no_months")
    month_end = (dt.date(through.year + (through.month == 12), through.month % 12 + 1, 1) - dt.timedelta(days=1))
    end = through if through == month_end else dt.date(through.year, through.month, 1) - dt.timedelta(days=1)
    if today is not None:
        end = min(end, month_before(today))
    start = first if first.day == 1 else dt.date(first.year + (first.month == 12), first.month % 12 + 1, 1)
    if start > end:
        raise Refused("no_months")
    return end, start


def _v2(spec):
    """The same spec in the hub's own version-2 words (ZIP codes are a map of towns there)."""
    out = {"intent": spec["intent"], "measure": spec["measure"], "periods": [spec["period"]], "grain": spec["grain"]}
    if spec["split"] == "zip":
        out["split"], out["chart_type"] = "area", "map"
    elif spec["split"] != "none":
        out["split"] = spec["split"]
    if spec["filters"]:
        out["filters"] = copy.deepcopy(spec["filters"])
    return out


def public(spec):
    """What a caller sends back to run the same figures again: only what differs from the defaults."""
    out = {"measure": spec["measure"]}
    if spec["period"] != "all":
        out["periods"] = [spec["period"]]
    if spec["grain"] != "none":
        out["grain"] = spec["grain"]
    if spec["split"] != "none":
        out["split"] = spec["split"]
    if spec["filters"]:
        out["filters"] = copy.deepcopy(spec["filters"])
    return out


def to_v1(spec, pack, window):
    """The version-1 spec compute reads, with nothing in it this level did not ask for by name."""
    v1 = S.to_v1(_v2(spec), pack, window, None, grain=spec["grain"])
    v1["facet"], v1["top_n"] = "none", 0
    for k in ("windows", "window_as", "merge_groups", "keep_groups"):
        v1.pop(k, None)
    f = v1.get("filters") or {}
    base = compute.base_spec(pack).get("filters") or {}
    for k, v in f.items():                                 # the allow-list once more, on what will run
        if k not in V1_FILTERS and v != base.get(k):
            raise Refused("v1_filter")
    return v1


# ---------------------------------------------------------------- the figures
def _once(rows):
    """Each line once: a tag grouping puts a line carrying two tags of the group in two cells."""
    return rows[~rows.index.duplicated(keep="first")] if not rows.index.is_unique else rows


def _value(agg, measure):
    v = agg.get(measure) if isinstance(agg, dict) else agg[measure]
    return compute._clean_number(v, measure in MONEY_MEASURES)


def who_of_customer(data):
    """customer key -> the key the small-group rule counts by. The hub counts a customer as one ROW of the customer list
    (customer_key); two rows of one person share a household_key. A cell of five rows that are three people is not a
    group of five, so the rule counts households where the store has them, and the row's own key where it does not. The
    figures shown stay the hub's own (rows), so a number here is the number the Charts page shows."""
    got = getattr(data, "_agg_who", None)
    if got is None:
        cust = getattr(data, "customers", None)
        got = {}
        if cust is not None and "household_key" in cust and "customer_key" in cust:
            for k, h in zip(cust["customer_key"].astype(str), cust["household_key"]):
                if h is not None and h == h and str(h).strip():
                    got[k] = "h:" + str(h)
        try:
            data._agg_who = got
        except Exception:                                     # noqa: BLE001 -- a frozen stand-in: just don't cache
            pass
    return got


def figures(data, pack, v1, measure, split, money=True, min_customers=MIN_CUSTOMERS, max_cells=MAX_CELLS, label=None):
    """Count one spec under the small-group rule. Returns a dict with `state`:

      "small"    the whole question is about fewer than `min_customers` people (or nobody): no figure at all
      "too_big"  more cells would show than `max_cells`: nothing is shown (a cut table would be a partial list)
      "ok"       cells [[period, group, value, False]] of the cells that SHOW, periods, groups, total (or None), flags;
                 and for the audit line alone: shown, hidden

    A cell shows when at least `min_customers` DISTINCT people are in it (who_of_customer(); for dollars and units, the
    people whose own amount in it is above zero). A cell that does not show is not in the answer in any form: no row, no
    count of such cells, no place in an order, no note that depends on it. A table in which NO cell shows is "small",
    exactly as a question about nobody is.

    `label` turns a group's own name into the name that leaves (Scan.label). It is applied BEFORE the counting, so two
    groups that leave under one name are one group, counted and ordered as one. `total` is _total()'s."""
    import pandas as pd
    min_customers = max(MIN_CUSTOMERS, int(min_customers or 0))
    rows = compute.select(data, pack, v1)
    if rows.empty:
        return {"state": "small"}
    rows = rows.reset_index(drop=True)
    rows, _overlap, empty = compute.group_rows(data, pack, v1, rows, [], [])
    if empty is not None or rows.empty:
        return {"state": "small"}
    rows["period"] = compute._period(rows["issued"], v1["time_grain"]).astype(str)
    rows["group"] = rows["group"].astype(str)
    if label is not None:
        names = {g: str(label(g)) for g in rows["group"].unique()}
        rows["group"] = rows["group"].map(names)
    # a line is in a cell once: two groups that leave under one name are one group, and a line that carries the same tag
    # twice is counted once in its cell, as it is in every total
    line = pd.Series(rows.index.astype(str), index=rows.index)
    rows = rows[~(line + "\x00" + rows["period"] + "\x00" + rows["group"]).duplicated(keep="first")]
    who = who_of_customer(data)
    keys = rows["customer_key"].astype(str)
    blank = keys.str.strip().str.casefold().isin(_BLANK) | rows["customer_key"].isna()
    rows["_who"] = keys.map(lambda k: who.get(k, k)) if who else keys
    rows = rows.copy()
    real = ~blank & ~rows["_who"].astype(str).str.strip().str.casefold().isin(_BLANK)
    # a line with no customer is in no figure at this level: counted as nobody toward the five with its dollars in the
    # figure, it could be the whole amount of a group of five people with $0 jobs
    rows = rows[real].copy()
    if rows.empty:
        return {"state": "small"}
    # there is no separate check of the whole question: a refund in a hidden cell must not decide whether another cell
    # shows. A table in which no cell has five people is "small" below.
    people = _people_by_cell(rows, measure)
    table = compute._aggregate(rows, ["period", "group"])
    table["_people"] = [int(people.get((p, g), 0)) for p, g in zip(table["period"].astype(str), table["group"])]
    show = table[table["_people"] >= min_customers]
    hidden = int(len(table) - len(show))
    if len(show) > max_cells:
        return {"state": "too_big", "cells": int(len(show))}
    flags = {"overlap": split.startswith("tag_"), "products": split == "product" and measure not in ("revenue", "units"),
             "estimated": False, "blank_units": False, "no_total": False}
    if show.empty:
        return {"state": "small"}
    cells, by_group = [], collections.defaultdict(float)
    for p, g, v in zip(show["period"].astype(str), show["group"], show[measure]):
        val = compute._clean_number(v, measure in MONEY_MEASURES)
        cells.append([p, g, val, False])
        by_group[g] += float(val or 0)
    periods = sorted({c[0] for c in cells})
    groups = sorted(by_group, key=lambda g: (-by_group[g], g))
    order = {g: i for i, g in enumerate(groups)}
    pos = {p: i for i, p in enumerate(periods)}
    cells.sort(key=lambda c: (pos[c[0]], order[c[1]]))
    shown = {(c[0], c[1]) for c in cells}
    kept = rows[[(p, g) in shown for p, g in zip(rows["period"].astype(str), rows["group"])]]
    total = _total(kept, measure, split, money, min_customers, len(cells), show)
    # the notes are about the cells that show, and nothing else: one worked out from every row would say something of a
    # cell that is not there
    flags["estimated"] = bool(measure == "units" and "estimated" in kept and kept["estimated"].any())
    flags["blank_units"] = bool(measure == "units" and kept["units"].isna().any())
    # said for every table of this kind with two rows or more, whatever is in it: it depends on the question alone
    flags["no_total"] = bool(total is None and len(cells) > 1)
    return {"state": "ok", "cells": cells, "periods": periods, "groups": groups, "total": total,
            "shown": len(cells), "hidden": hidden, "flags": flags}


def _contribution(measure):
    """The column whose value a person must hold to count toward the five for this measure: a dollar figure is about the
    people whose dollars are in it, a unit count about those whose units are (four customers with $0 jobs and one invoice
    are no "revenue of five customers")."""
    return "cents" if measure in MONEY_MEASURES else ("units" if measure == "units" else None)


def _counting_people(rows, measure, col=None):
    """The people (households) who count toward the five in `rows`: everyone with a job, or for a dollar or unit figure
    everyone whose own total of it there is above zero (a credit that nets to $0 or less counts for nobody)."""
    import pandas as pd
    col = col or _contribution(measure)
    if col is None:
        return set(rows["_who"])
    per = pd.to_numeric(rows[col], errors="coerce").fillna(0).groupby(rows["_who"]).sum()
    return set(per[per.round(6) > 0].index)


def _people_by_cell(rows, measure):
    """{(period, group): how many people count toward the five in that cell} (see _counting_people())."""
    import pandas as pd
    col = _contribution(measure)
    if col is None:
        return rows.groupby(["period", "group"], sort=False)["_who"].nunique()
    v = pd.to_numeric(rows[col], errors="coerce").fillna(0)
    per = v.groupby([rows["period"], rows["group"], rows["_who"]], sort=False).sum()
    per = per[per.round(6) > 0]                # a credit or a refund is not a paying customer
    return per.groupby(level=[0, 1], sort=False).size()


def _sum_of(show, measure):
    """The cells that show, added up: the total where nothing can sit in two cells."""
    import numpy as np
    jobs = int(show["jobs"].sum())
    if measure == "jobs":
        return jobs
    if measure == "units":
        u = show["units"].sum(min_count=1)
        return None if u != u else compute._clean_number(float(compute.round_units(u)), False)
    cents = int(round(float(show["revenue"].sum()) * 100))
    if measure == "revenue":
        return compute._clean_number(cents / 100, True)
    return compute._clean_number(float(compute._avg_dollars(np.array([cents]), np.array([jobs]))[0]), True) if jobs else None


def _total(kept, measure, split, money, min_customers, n_cells, show=None):
    """The total of the cells that show, or None.

    One cell: its own figure, with the jobs, customers and revenue of that same group.

    More than one cell, and nothing can sit in two of them by construction (a job has one town, one ZIP code and one
    date; a line has one product): the cells' own sum. It says nothing the cells do not already say.

    More than one cell, and something CAN sit in two (distinct customers in any table; any tag grouping; jobs or the
    average job by product): NO total, ever. A total that counts each job, line or customer once gives two figures away
    with the cells beside it: the cells added up minus the total is what sits in two cells, and the total minus ONE cell
    is everybody who is not in that cell, which can be one customer (customers 6 and 11 with a total of 12 is exactly one
    customer of the first year who is not in the second). So inside one answer every figure is about a group of at least
    `min_customers` people, and no two of its figures give a smaller group's."""
    part = compute._aggregate(_once(kept), [])
    value = _value(part, measure)
    if n_cells == 1:
        out = {"value": value, "customers": int(part["customers"]), "jobs": int(part["jobs"])}
        if money and len(_counting_people(kept, "revenue")) >= min_customers:
            # the group's dollars only when five of its people have dollars in them
            out["revenue"] = compute._clean_number(part["revenue"], True)
        return out
    if overlaps(measure, split):
        return None
    return {"value": _sum_of(show, measure) if show is not None else value}


def overlaps(measure, split):
    """Can one job, line or customer sit in two cells of this table? Distinct customers always can (a customer has jobs
    in two years, two towns, two products); a tag grouping always can (a line carries two tags of the group); by product
    a JOB can (it covers two products), a line cannot."""
    return measure == "customers" or str(split).startswith("tag_") or (split == "product" and measure in ("jobs", "avg_job"))


# ---------------------------------------------------------------- the scan
_MARK = re.compile(r"\[(email|link|phone|address|number|code|name|word)\]")
_FRAME = """
Measure Dates Products Details Work Towns Region ZIP codes Left out Job size Jobs Split Assumed Read All history years
Last days weeks months Distinct customers Units Revenue Average job Customers No time split grouping Town Product By
year month Paid Unpaid invoices only Not available at this access level Groups Largest Smallest Total of the groups
shown fewer than Some One Each Nothing Fewer Data through That is too many Narrow take off code to or more less under
whole invoice estimated each counted once Q1 Q2 Q3 Q4 Winter Spring Summer Fall
"""


def _published(pack):
    """Every value of the lists this level publishes (op_agg_vocab): towns, ZIP places, regions, products, work types,
    tags and the tag groups' names."""
    lists = [getattr(pack, k, None) or [] for k in ("products", "work_types", "areas", "tags")]
    lists.append(list((getattr(pack, "zips", None) or {}).values()))
    lists.append(list(getattr(pack, "regions", None) or {}))
    lists.append([g.get("name", "") for g in getattr(pack, "tag_groups", None) or []])
    return [str(v) for values in lists for v in values]


def known_words(pack):
    """The words a reply may hold capitalised: the lists this level publishes, Charts' common words (misses._COMMON) and
    the fixed words of this module's and describe's own sentences. NOT every word of the pack's files: those hold the
    salespeople's names, the referring companies and the named accounts, and a name that is in a file is not a word this
    level may say."""
    words = set(misses._COMMON)
    words.update(w.casefold() for w in misses._WORD.findall(_FRAME + " " + amounts.sign()))
    for text in list(MEASURE_LABEL.values()) + list(GRAIN_LABEL.values()) + list(SPLIT_LABEL.values()) + \
            list(describe.MEASURE.values()) + list(describe.SPLIT.values()) + list(compute.MONTHS) + \
            [note_small(), NOTE_OVERLAP, NOTE_PRODUCTS, NOTE_NO_TOTAL, NOTE_UNITS, NOTE_NO_UNITS, TOO_BIG,
             REFUSAL, SMALL, ALL_YEARS, "(unknown)", "(other)", "All jobs", str(compute.NO_ZIP), str(compute.UNKNOWN)]:
        words.update(w.casefold() for w in misses._WORD.findall(text))
    for v in _published(pack):
        words.update(w.casefold() for w in misses._WORD.findall(v))
    return frozenset(words)


def _mask_names(text, known):
    """misses.mask_names with this module's own word list: a capitalised word nobody knows becomes [name]."""
    text = misses._HONORIFIC.sub("[name]", text)

    def one(m):
        w = m.group(0)
        if not w[0].isupper():
            return w
        core = re.sub(r"['’]s$", "", w)
        b = core.casefold()
        if b in known or all(p in known for p in re.split(r"[-'’]", b) if p):
            return w
        return "[name]" + w[len(core):]

    return misses._NAMES_RUN.sub("[name]", misses._WORD.sub(one, text))


def known_labels(pack):
    """The group names a reply may show exactly as they are: the pack's own lists, the hub's "00011 Northtown" for each
    ZIP the pack names, and the fixed names compute gives a group with no value. Any other name leaves as OTHER
    (Scan.label), so a group named after something that is not vocabulary never leaves under its own name."""
    out = {"All jobs", "(unknown)", "(other)", compute.NO_ZIP, compute.UNKNOWN}
    for k in ("products", "work_types", "areas", "tags"):
        out.update(str(v) for v in getattr(pack, k, None) or [])
    out.update(str(r) for r in getattr(pack, "regions", None) or {})
    zips = getattr(pack, "zips", None) or {}
    out.update(compute.zip_label(pack, z) for z in zips)
    out.update(str(v) for v in zips.values())
    return frozenset(out)


class Scan:
    """The scan over one reply's free text. `hits` counts what was replaced, by kind: never the text."""

    def __init__(self, known, labels=frozenset()):
        self.known = known
        self.labels = labels
        self.hits = collections.Counter()

    def text(self, value, limit=300):
        before = str(value if value is not None else "")
        out = before
        for pat, rep in misses._REDACT:
            out = pat.sub(rep, out)
        out = _mask_names(out, self.known)
        if out != before:
            self.hits.update(collections.Counter(_MARK.findall(out)) - collections.Counter(_MARK.findall(before)))
        return out[:limit]

    def label(self, value, split):
        """A group's name as it leaves. One of the pack's own (known_labels) leaves as it is. A ZIP label is the hub's
        own "00011 Northtown": the five digits are the group, and the place after them leaves only when it is the pack's
        own. ANY other name leaves as OTHER, whole: a name made only of everyday words ("Will May") would pass a
        word-by-word scan. Spaces at the ends and doubled spaces are not a second group."""
        s = " ".join(str(value if value is not None else "").split())
        if s in self.labels:
            return s[:80]
        if split == "zip" and re.fullmatch(r"[0-9]{5}(?: .*)?", s):
            rest = s[6:]
            return s[:5] + ((" " + rest) if rest and rest in self.labels else "")
        if s:
            self.hits["name"] += 1
        return OTHER

    def counts(self):
        return {k: int(v) for k, v in sorted(self.hits.items()) if v > 0}


# ---------------------------------------------------------------- words for a reply
def money(v):
    v = float(v)
    return amounts.whole(v) if v == int(v) else amounts.exact(v)


def say(value, measure):
    """A figure as a person reads it: "$12,345.50", "1,234"."""
    if value is None:
        return ""
    if measure in MONEY_MEASURES:
        return money(value)
    v = float(value)
    return amounts.num(int(v)) if v == int(v) else amounts.marks(f"{v:,.2f}")


def period_label(window):
    if window.token == "all" and str(window.label).startswith("All history"):
        return ALL_YEARS + str(window.label)[len("All history"):]           # "All years (Jun 2015 to Sep 2026)"
    return window.label


def chips(spec, pack, window):
    """The reading as short labels, in a fixed order: what is counted, when, where and what, then how it is cut."""
    f = spec["filters"]
    out = [{"k": "measure", "label": MEASURE_LABEL[spec["measure"]]}, {"k": "when", "label": period_label(window)}]
    for k, word in (("areas", "town"), ("regions", "region"), ("zips", "zip"), ("products", "product"),
                    ("work_types", "work"), ("tags", "detail")):
        for v in f.get(k) or []:
            out.append({"k": word, "label": ("ZIP " + v) if k == "zips" else str(v)})
    for k in EXCLUDES:
        for v in f.get(k) or []:
            out.append({"k": "not", "label": "Not " + str(v)})
    if f.get("payment") in ("paid", "unpaid"):
        out.append({"k": "payment", "label": "Paid invoices only" if f["payment"] == "paid" else "Unpaid invoices only"})
    js = describe.job_size_phrase(f)
    if js:
        out.append({"k": "size", "label": js[0].upper() + js[1:]})
    if spec["split"] != "none":
        out.append({"k": "split", "label": "By " + split_label(pack, spec["split"]).lower()
                    if spec["split"] != "zip" else "By ZIP code"})
    if spec["grain"] != "none":
        out.append({"k": "grain", "label": GRAIN_LABEL[spec["grain"]]})
    return out


def caption(spec, got, split, min_customers=MIN_CUSTOMERS):
    """One plain sentence from the cells that show. Never a word about a cell that does not (not even how many)."""
    measure = spec["measure"]
    shown = [c for c in got["cells"] if not c[3] and c[2] is not None]
    if len(shown) < 2:
        return ""                                          # one figure is the answer; the title says what it is
    top = max(shown, key=lambda c: (float(c[2]), c[1]))
    name = ("ZIP " + top[1][:5]) if split == "zip" and re.match(r"[0-9]{5}", top[1]) else top[1]
    if spec["split"] != "none" and spec["grain"] == "none":
        return f"Largest: {name}, {say(top[2], measure)}."
    if spec["split"] == "none":
        return f"Largest: {top[0]}, {say(top[2], measure)}."
    return ""


# ---------------------------------------------------------------- the part: what the website can ask
def refuse(audit, code):
    """The one refusal of this level. The reason goes to the audit line as a short code, never to the caller."""
    audit["agg"] = {"state": "refused", "why": str(code)[:40]}
    audit["rows"] = 0
    return {"status": "not_available", "message": REFUSAL, "meta": {"hub_version": HUB_VERSION}}


def _scan(hub):
    """A scan for one reply. The words it may hold capitalised, and the group names that are the pack's own, are worked
    out once for the pack that is loaded."""
    kept = hub.once("agg words", dict)
    if kept.get("pack") is not hub.pack:
        kept.update(words=known_words(hub.pack), labels=known_labels(hub.pack), pack=hub.pack)
    return Scan(kept["words"], kept["labels"])


def _asked_today(body):
    """The asker's day: the request's `today`, never later than this computer's own date."""
    here = hub_today()
    try:
        return min(dt.date.fromisoformat(str((body or {}).get("today", ""))), here)
    except ValueError:
        return here


def _context(hub, data, body):
    """(the reader's context, the last day of the last whole month, the first day of the first, the asker's day, is the
    store behind).

    The reader reads "last month" and "this year" against the asker's day, as a person means them; what it reads is then
    counted only inside the whole-month span (data_through(), start_of(), whole_months()). The store is behind when its
    last whole month is older than the month before the asker's day."""
    today = _asked_today(body)
    ctx = hub._reader_context(data, today.isoformat())
    end, first = whole_months(data_through(data.meta, hub_today()), settings(hub.cfg)["start"], today)
    return dataclasses.replace(ctx, anchor=today, first=first), end, first, today, end < month_before(today)


def _allow(hub, body):
    """The caller's limit (every request of this caller together, so a new user id each time is no way round it) AND the
    person's. Both are this level's own: a user id the caller names never uses up, or reads, the budget of the same id
    on Charts' ordinary paths."""
    each = max(1, min(CALLER_PER_MINUTE, int(hub.limiter.per_minute)))
    return hub.allow("agg caller", (body.get("_access") or {}).get("caller"), CALLER_PER_MINUTE) and \
        hub.allow("agg", body.get("user"), each)


def _reader_on(hub):
    return hub.terms is not None and hub.reader_mode == "on"


def health(hub):
    """Is this computer ready to answer at this level: the switch, the least group, whether there is data at all, and
    whether questions in words can be read. Nothing of the store's, and not how fresh it is."""
    st = settings(hub.cfg)
    return {"status": "ok" if hub.data is not None and hub.pack.configured else
                      ("not_configured" if not hub.pack.configured else "no_data"),
            "agg": {"mode": st["mode"], "min_customers": st["min_customers"], "reader": _reader_on(hub)}}


def op_agg_vocab(hub, body, audit):
    """The closed lists a spec at this level may use. The pack's own words (products, towns, ZIP names, tags), never a
    salesperson, an account, a lead source or a referring company."""
    if not hub.pack.configured:
        raise OpError("not_configured")
    if not _allow(hub, body):
        raise OpError("rate_limited")
    st = settings(hub.cfg)
    if st["mode"] != "on":
        return refuse(audit, "off")
    dollars = bool(body["_access"].get("agg_money"))
    pack = hub.pack
    scan = _scan(hub)
    data = hub._data()
    years, through = [], None
    try:
        _ctx, end, first, _today, _behind = _context(hub, data, body)
        years, through = [int(first.year), int(end.year)], end.isoformat()
    except Refused:
        pass
    except Exception as e:                                    # noqa: BLE001 -- a date nobody can read: the refusal
        _log.warning("agg vocab: no span (%s)", type(e).__name__)
        return refuse(audit, "span")
    zips = getattr(pack, "zips", None) or {}
    out = {
        "status": "ok",
        "min_customers": st["min_customers"],
        "measures": [{"key": m, "label": MEASURE_LABEL[m]} for m in MEASURES if dollars or m not in MONEY_MEASURES],
        "grains": [{"key": g, "label": GRAIN_LABEL[g]} for g in GRAINS],
        "splits": [{"key": s, "label": scan.text(split_label(pack, s), 60)} for s in splits(pack)],
        "filters": {
            "areas": [scan.text(a, 80) for a in pack.areas],
            "regions": [scan.text(r, 80) for r in (getattr(pack, "regions", None) or {})],
            "zips": sorted(str(z) for z in zips if re.fullmatch(r"\d{5}", str(z))),
            # the place name a ZIP code's group carries ("00011 Northtown"): the pack's own
            "zip_places": sorted({scan.text(n, 80) for n in zips.values() if isinstance(n, str) and n.strip()}),
            "products": [scan.text(p_, 80) for p_ in pack.products],
            "work_types": [scan.text(w, 80) for w in pack.work_types],
            "tags": [{"group": scan.text(g["name"], 60), "split": "tag_" + g["key"],
                      "tags": [scan.text(t, 80) for t in g["tags"]]} for g in pack.tag_groups],
            "payment": ["any", "paid", "unpaid"],
            "job_size": dollars,
            "job_sizes": list(JOB_SIZES) if dollars else [],              # a bound is one of these, nothing between
        },
        "periods": ["all", "ytd", "this_year", "last_<n>m", "last_<n>y", "YYYY", "YYYY-q1..q4",
                    "YYYY-h1|h2", "YYYY-winter|spring|summer|fall", "YYYY-MM", "A..B"],       # whole months (PERIOD)
        "years": years,
        "through": through,                                   # the last day this level counts: the end of a whole month
        "reader": _reader_on(hub),
    }
    if scan.counts():
        audit["agg"] = {"state": "vocab", "scrubbed": scan.counts()}
    return out


def op_agg_ask(hub, body, audit):
    """A question in words, read by the rules only. It is answered when the spec that runs accounts for every phrase the
    reader took and every other word is one that asks for nothing (explain()), and what it reads to is on this level's
    allow-list; anything else is the one refusal. No model is asked.

    The question is read as typed: a refusal whenever it held a named account's name would tell that the account exists.
    An account is never a filter at this level, and a name the reader does not know is refused anyway. The miss log keeps
    only why a question was refused, never a word of it."""
    if not hub.pack.configured:
        raise OpError("not_configured")
    question = body.get("question")
    if not isinstance(question, str):
        raise OpError("bad_request")
    try:
        question.encode("utf-8")
    except UnicodeError:                                      # half a surrogate pair: nothing can read it
        raise OpError("bad_request") from None
    # one plain space between words and none at the ends (a tab or a line break inside is refused by the guard)
    question = re.sub(r" {2,}", " ", question.strip())
    if not question or len(question) > MAX_QUESTION:
        raise OpError("bad_request")
    audit["question"] = question
    question = amounts.question(question)                     # its amounts as the reader knows them
    user = str(body.get("user", ""))[:40]
    if not _allow(hub, body):
        raise OpError("rate_limited")
    if settings(hub.cfg)["mode"] != "on":
        return refuse(audit, "off")
    data = hub._data()
    why = guard(question)
    if why:
        hub._miss("unsupported", user, "", None, None, agg=why)
        return refuse(audit, why)
    if not _reader_on(hub):
        return refuse(audit, "reader_off")
    from .understand import read as read_mod
    try:
        reading = read_mod.read(question, _context(hub, data, body)[0], previous=None)
    except Refused as e:
        return refuse(audit, e.code)
    except Exception as e:                                    # noqa: BLE001 -- the reader never takes the level down
        _log.warning("agg reader failed: %s", type(e).__name__)
        return refuse(audit, "reader_error")
    audit["reader"] = reading.status
    if reading.status != "complete" or (reading.spec or {}).get("intent") not in ("chart", "number"):
        code = "unread" if reading.status == "partial" else "unsupported"
        hub._miss("partly_read" if reading.status == "partial" else "unsupported", user, "", None, None, agg=code)
        return refuse(audit, code)
    if reading.corrections:
        # a word the reader "corrected" may have been a name ("mary" read as "many"): the answer would be for the whole
        # company with the name quietly dropped. At this level a question is answered as typed or not at all.
        hub._miss("unsupported", user, "", None, None, agg="corrected")
        return refuse(audit, "corrected")
    raw = dict(reading.spec)
    if not getattr(reading, "grain_said", False) and not getattr(reading, "trend", False):
        # the reader's default for "how many ... in all years" is a chart by year; at this level a question that names
        # no time split gets one figure for its period (a by-year table hides the small years, and is not what was asked)
        raw["grain"] = "none"
    return _answer(hub, raw, body, audit, "ask", user=user, reading=reading, said=question)


def op_agg_run(hub, body, audit):
    """A spec written from this level's closed lists (op_agg_vocab), run as written or refused."""
    if not hub.pack.configured:
        raise OpError("not_configured")
    raw = body.get("spec")
    if not isinstance(raw, dict) or not raw:
        raise OpError("bad_request")
    if not _allow(hub, body):
        raise OpError("rate_limited")
    if settings(hub.cfg)["mode"] != "on":
        return refuse(audit, "off")
    hub._data()
    return _answer(hub, raw, body, audit, "spec")


def _answer(hub, raw, body, audit, source, user="", said=None, reading=None):
    """One spec, counted and written as this level's reply. `said` is the question whose numbers must all have been
    placed (numbers_placed()) and `reading` the reader's own account of what it did with each word (explain()). Anything
    that goes wrong on the way is the one refusal, never "internal"."""
    try:
        return _answer_spec(hub, raw, body, audit, source, user, said, reading)
    except OpError:
        raise
    except Exception as e:                                    # noqa: BLE001
        _log.warning("agg answer failed: %s", type(e).__name__)
        audit.pop("agg", None)
        out = refuse(audit, "error")
        audit["agg"]["error"] = type(e).__name__[:40]
        return out


def _answer_spec(hub, raw, body, audit, source, user, said, reading):
    from .understand import execute
    st = settings(hub.cfg)
    least = st["min_customers"]
    dollars = bool(body["_access"].get("agg_money"))
    data = hub._data()
    before = None
    try:
        _ctx, anchor, first, today, behind = _context(hub, data, body)
        spec = clean(raw, hub.pack, anchor, first, dollars)
        if said is not None and not numbers_placed(said, spec):
            raise Refused("number")
        if reading is not None:
            why = explain(reading, spec, hub.pack)
            if why:
                raise Refused(why)
        try:
            window = window_of(spec["period"], today, anchor, first, behind)
        except Before as b:
            before = window = b.window                        # before the first month counted: as a period with nobody
        v1 = to_v1(spec, hub.pack, window)
    except Refused as e:
        if said is not None:
            hub._miss("unsupported", user, "", None, None, agg=e.code)
        return refuse(audit, e.code)
    except (P.PeriodError, ValueError, OverflowError):
        return refuse(audit, "period")                        # a period nothing can be counted for ("0000")
    failed = None
    scan = _scan(hub)
    try:
        got = {"state": "small"} if before is not None else \
            figures(data, hub.pack, v1, spec["measure"], spec["split"], dollars, least,
                    label=lambda g: scan.label(g, spec["split"]))
    except Exception as e:                                    # noqa: BLE001
        # whatever goes wrong while counting reads as "fewer than 5", exactly as nobody and a few do: an error that only
        # an empty (or only a non-empty) selection raises would otherwise tell the two apart
        _log.warning("agg figures failed: %s", type(e).__name__)
        failed = type(e).__name__
        got = {"state": "small"}
    shown_as = execute.Answer(S.full(_v2(spec)), v1, {"zips": {}} if spec["split"] == "zip" else {}, [window], "plain")
    # how the spec reads, from the spec alone: no "Assumed ..." and no "Read x as y", which say the asker's own words back
    base = {"title": scan.text(describe.title(shown_as, hub.pack), 200),
            "chips": [{"k": c["k"], "label": scan.text(c["label"], 80)} for c in chips(spec, hub.pack, window)],
            "read_as": [scan.text(x, 200) for x in describe.read_as(shown_as, [])][:10], "spec": public(spec),
            "measure": {"key": spec["measure"], "label": MEASURE_LABEL[spec["measure"]]},
            "split": {"key": spec["split"], "label": scan.text(split_label(hub.pack, spec["split"]), 60)},
            "grain": {"key": spec["grain"], "label": GRAIN_LABEL[spec["grain"]]}}
    audit["rows"] = 0
    if got["state"] == "small":
        out = {"status": "small", "message": small_label(least), **base}
        audit["agg"] = {"state": "small"}
        if failed:
            audit["agg"]["error"] = failed[:40]
    elif got["state"] == "too_big":
        out = {"status": "too_big", "message": TOO_BIG, **base}
        audit["agg"] = {"state": "too_big", "cells": got.get("cells")}
    else:
        flags = got["flags"]
        notes = [note for on, note in ((spec["split"] != "none" or spec["grain"] != "none", note_small(least)),
                                       (flags["overlap"], NOTE_OVERLAP),
                                       (flags["products"] and not flags["overlap"], NOTE_PRODUCTS),
                                       (flags["no_total"], NOTE_NO_TOTAL), (flags["estimated"], NOTE_UNITS),
                                       (flags["blank_units"], NOTE_NO_UNITS)) if on]
        out = {"status": "ok", "intent": spec["intent"], **base,
               "caption": scan.text(caption(spec, got, spec["split"], least), 300),
               "notes": [scan.text(n, 300) for n in notes],
               "columns": ["period", "group", "value", "small"], "rows": [list(c) for c in got["cells"]],
               "periods": list(got["periods"]), "groups": list(got["groups"]),
               "total": got["total"], "small_label": small_label(least)}
        # how many cells show and how many do not is for the hub owner's log only: the reply never says
        audit["agg"] = {"state": "ok", "hidden": got["hidden"], "shown": got["shown"]}
        audit["rows"] = len(got["cells"])
    if scan.counts():
        audit["agg"]["scrubbed"] = scan.counts()
    # the last day counted (a month's end); never the newest invoice's own date, and never how long it took
    out["meta"] = {"hub_version": HUB_VERSION, "through": anchor.isoformat(), "min_customers": least, "source": source}
    audit.update(model="agg", reader=audit.get("reader", source))
    return out


def finish(started, op):
    """Every reply to this caller takes a fixed time, "forbidden" and an error too: an answer until the deadline, any
    other reply a whole number of short steps."""
    wait_out(started, deadline=DEADLINE_SECONDS if op in ("ask", "run_v2") else 0.0)


PART = Part(name="agg", caller="app:zch-agg", flag="agg_only",
            ops={"vocab": op_agg_vocab, "ask": op_agg_ask, "run_v2": op_agg_run}, health=health,
            # `money` in the block is the website's word on dollars at this level; the ordinary right stays off, so no
            # general path of the hub could show one
            extra=lambda raw: {"agg_money": raw.get("money") is True},
            config=CONFIG, finish=finish)
