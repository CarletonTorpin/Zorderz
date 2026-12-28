"""The phrase book: every phrase Charts knows, with what it means.

Built once per pack from the core lexicon and the pack's own files (catalog, parties,
territories, lead_sources, terms.yml). match() reads a prepared question left to right and
takes the longest known phrase at each place; a word already read as part of a date is skipped.
"""
import re
from dataclasses import dataclass, field
from pathlib import Path

import yaml

from .. import region
from ..weather import hot_day
from . import lexicon as L
from .text import words_of

MONTHS = {"january": 1, "jan": 1, "february": 2, "feb": 2, "march": 3, "mar": 3, "april": 4, "apr": 4,
          "may": 5, "june": 6, "jun": 6, "july": 7, "jul": 7, "august": 8, "aug": 8, "september": 9,
          "sept": 9, "sep": 9, "october": 10, "oct": 10, "november": 11, "nov": 11, "december": 12, "dec": 12}
OTHERS = ["other", "others", "all other", "all others", "the rest", "rest", "everything else", "each other",
          "other types", "other sources", "other channels", "other referral sources", "all the other",
          "every other", "anything else", "all other types"]
EXCLUDE = ["exclude", "excludes", "excluding", "except", "except for", "without", "not including",
           "leave out", "leaving out", "minus", "other than", "but not", "omit", "omitting", "ignore",
           "ignoring", "drop", "remove", "excluding ones"]
EXTRA_KNOWN = ("revenue jobs units customers average items item sold sell sales installed "
               "install installs referral referred refer company companies partner partners lead leads source "
               "sources salesperson salespeople town towns city cities product products year years month months "
               "week weeks quarter quarters day days season seasons summer winter spring fall autumn compare "
               "compared versus each every total number decade since through last this same point time today "
               "now date dates side stacked line chart pie table busiest best most top share percent growth "
               "trend weekly monthly yearly quarterly daily repairs installations neighborhoods "
               "region regions category categories types type styles style sales person people").split()


def unit_words(pack):
    """The pack's own nouns for units (mappings.yml measure_words.units, a comma list), "units" left out."""
    text = str(((getattr(pack, "text", None) or {}).get("measure_words") or {}).get("units") or "")
    words = {w.strip().casefold() for w in re.sub(r'\(.*?\)|"[^"]*"', "", text).split(",")}
    return sorted(w for w in words if re.fullmatch(r"[a-z]+(?: [a-z]+)?", w) and w not in ("unit", "units"))


@dataclass(frozen=True)
class Meaning:
    kind: str
    value: object = None
    data: tuple = ()          # frozen (key, value) pairs

    def get(self, key, default=None):
        for k, v in self.data:
            if k == key:
                return v
        return default


@dataclass
class Hit:
    start: int                # token index
    end: int                  # one past the last token
    meaning: Meaning
    phrase: str

    @property
    def kind(self):
        return self.meaning.kind

    @property
    def value(self):
        return self.meaning.value


def _freeze(d):
    out = []
    for k, v in d.items():
        if isinstance(v, list):
            v = tuple(v)
        out.append((k, v))
    return tuple(out)


@dataclass
class Terms:
    phrases: dict = field(default_factory=dict)      # first word -> [(words, Meaning)] longest first
    known_words: frozenset = frozenset()
    never_correct: frozenset = frozenset()
    products: list = field(default_factory=list)
    tags: list = field(default_factory=list)
    tag_group_of: dict = field(default_factory=dict)  # tag -> group key
    work_types: list = field(default_factory=list)
    areas: list = field(default_factory=list)
    salespeople: list = field(default_factory=list)
    person_names: dict = field(default_factory=dict)  # lower name -> [initials]
    source_groups: list = field(default_factory=list)
    partners: list = field(default_factory=list)
    regions_undefined: list = field(default_factory=list)
    product_detail_split: dict = field(default_factory=dict)
    company_names: list = field(default_factory=list)
    problems: list = field(default_factory=list)      # pack entries skipped (never guessed)

    # ------------------------------------------------------------ building
    def add(self, phrase, meaning, replace=False):
        words = phrase if isinstance(phrase, tuple) else words_of(phrase)
        if not words:
            return
        bucket = self.phrases.setdefault(words[0], [])
        for i, (w, m) in enumerate(bucket):
            if w == words:
                if replace:
                    bucket[i] = (words, meaning)
                return                      # first meaning registered wins
        bucket.append((words, meaning))
        bucket.sort(key=lambda x: -len(x[0]))

    def finish(self):
        known = set(L.STOPWORDS) | set(MONTHS) | set(EXTRA_KNOWN)
        for bucket in self.phrases.values():
            for words, _ in bucket:
                known.update(w for w in words if w.isalpha())
        self.known_words = frozenset(known)
        return self

    # ------------------------------------------------------------ matching
    def match(self, prepared, skip=frozenset(), drop=frozenset()):
        """drop: phrases not to match this time (a shorter phrase, or none, takes the words)."""
        toks = [t.text for t in prepared.tokens]
        hits, i = [], 0
        while i < len(toks):
            if i in skip:
                i += 1
                continue
            got = None
            for words, meaning in self.phrases.get(toks[i], []):
                n = len(words)
                if drop and " ".join(words) in drop:
                    continue
                if tuple(toks[i:i + n]) == words and not any(j in skip for j in range(i, i + n)):
                    got = Hit(i, i + n, meaning, " ".join(words))
                    break
            if got:
                hits.append(got)
                i = got.end
            else:
                i += 1
        return hits


# ------------------------------------------------------------ a word read from the words around it
# Some words mean different things in different questions: "services" can be everything a business sells ("revenue from
# our services") or one kind of its work ("service calls"). An entry of terms.yml may say which words around its phrase
# decide what it means:
#
#   next / prev           words right after / right before the phrase that make the entry apply. They win over
#                         everything below: "service JOBS" is that kind of work even after "which"
#   not_next / not_prev   words right after / before that say it is not this entry: the phrase is then the grouping its
#                         `otherwise` names
#   alone: false          with none of those beside it, the entry does not apply either. The phrase is then `otherwise`
#                         only when nothing else in the question groups it or narrows it to a product, a tag or a work
#                         type (read.py drops it there; it was read, so the question stays complete)
#   stop_next / stop_prev words right after / before that make the phrase something Charts has no meaning for: it is
#                         left unread ("customer services")
#
# The entry's `context` and `unless` come first: when they stop it, none of this changes it. These hold for every
# entry with `otherwise`, whatever its lists say (resolve()):
#
#   * A word right before a measure, a grouping or a time word describes it ("top SERVICE towns", "best SERVICE month"):
#     `not_prev` does not count there, except after each, every, type(s) of, kind(s) of, sort(s) of ("each service
#     revenue" asks about each one). "service's" (typed with 's) is the grouping.
#   * A phrase that is left out ("revenue excluding services"), compared with another phrase that sets the same kind of
#     filter ("services vs new installs", "new vs services") or listed beside one ("services and installs", "services,
#     installs and repairs", "installs plus services") is the entry: a grouping can't be left out or compared.
#   * "not just <a term>" and its other wordings ("instead of just repairs", "rather than repairs", "I don't want only
#     repairs", "not repairs only", "don't filter to repairs", "not repairs" beside "all services") take that term's
#     filter away: the words are read, and nothing is filtered by them. "not just X but Y", with Y a filter of the same
#     kind, keeps both.
#   * A term that is also a measure word and is stopped by its `unless` is that measure.
#   * `prev` may skip one of the / our / my ("only the services").
def _beside(toks, at, phrases, after):
    for words in phrases or ():
        n = len(words)
        got = tuple(toks[at:at + n]) if after else tuple(toks[max(0, at - n):at]) if at - n >= 0 else ()
        if got == tuple(words):
            return words
    return None


def _has_phrase(text, words):
    return any(re.search(r"(?<![\w])" + re.escape(w) + r"(?![\w])", text) for w in words)


_ARTICLES = frozenset({"the", "our", "my"})
# after these a following measure or time word is what is asked of each one: "each service revenue"
_ASKS_WHICH = frozenset({("each",), ("every",), ("type", "of"), ("types", "of"), ("kind", "of"), ("kinds", "of"),
                         ("sort", "of"), ("sorts", "of")})


def _stopped_by_unless(m, text):
    return bool(m.get("unless") and _has_phrase(text, m.get("unless")))


def sense(hit, toks, text="", prepared=None):
    """What a term hit means here: "apply" (the entry's filters), "stop" (nothing: unread, as a failed context),
    "group" (its `otherwise` grouping, said outright) or "group_weak" (that grouping only if nothing else groups)."""
    m = hit.meaning
    if hit.kind != "term":
        return "apply"
    if _stopped_by_unless(m, text) or (m.get("context") and not _has_phrase(text, m.get("context"))):
        return "stop"
    rules = any(m.get(k) for k in ("next", "prev", "not_next", "not_prev", "stop_next", "stop_prev")) or \
        m.get("alone", True) is False
    if not rules:
        return "apply"
    if _beside(toks, hit.end, m.get("stop_next"), True) or _beside(toks, hit.start, m.get("stop_prev"), False):
        return "stop"
    if _beside(toks, hit.end, m.get("next"), True) or _beside(toks, hit.start, m.get("prev"), False) or \
            (hit.start >= 1 and toks[hit.start - 1] in _ARTICLES and          # "only THE services"
             _beside(toks, hit.start - 1, m.get("prev"), False)):
        return "apply"
    other = m.get("otherwise") or ""
    typed = str(getattr(prepared, "question", "") or "").lower().replace("\u2019", "'")
    if other and typed and re.search(r"(?<![\w'])" + re.escape(hit.phrase) + r"'s(?!\w)", typed):
        return "group"                      # "service's revenue": each one's ("'s" is not a token)
    described = hit.end < len(toks) and toks[hit.end] in DESCRIBED      # "top service TOWNS"
    before = _beside(toks, hit.start, m.get("not_prev"), False)
    if _beside(toks, hit.end, m.get("not_next"), True) or \
            (before and (not described or tuple(before) in _ASKS_WHICH)):
        return "group" if other else "stop"
    if m.get("alone", True) is False:
        return "group_weak" if other else "stop"
    return "apply"


# A word right before one of these describes it: a measure, a grouping or a time word. Verbs that are also measure
# words ("made", "brings in") are not here: "which service brought in the most" asks which service.
_VERBS = frozenset("made make makes earn earned earns bill billed brought brings bring count times how".split())
DESCRIBED = frozenset(
    {w for ws in L.MEASURE_WORDS.values() for w in ws if w.isalpha() and w not in _VERBS} |
    {w for k, ws in L.DIMENSION_WORDS.items() if k != "product" for w in ws if w.isalpha()} |   # "service CATEGORY" asks which
    set("day days week weeks month months quarter quarters year years season seasons".split()))
_ONLY = frozenset({"just", "only", "merely", "simply"})
_NEGATION = frozenset({"not", "don't", "dont", "doesn't", "doesnt", "didn't", "didnt", "never"})
_INSTEAD = frozenset({("instead", "of"), ("rather", "than")})
_LIMIT = frozenset({"filter", "limit", "restrict", "narrow"})
_EVERYTHING = frozenset({"all", "every", "everything"})
# words that put two phrases side by side in a list, or set them against each other; a ",", "+" or "/" typed between
# them counts too, and "&" is read as "and"
_JOIN_WORDS = frozenset({("and",), ("or",), ("nor",), ("plus",), ("as", "well", "as"), ("along", "with"),
                         ("and", "also"), ("together", "with")})
_VS_WORDS = frozenset({("vs",), ("v",), ("versus",), ("against",), ("compared", "to"), ("compared", "with")})
_MEASURE_OF = {w: k for k, ws in L.MEASURE_WORDS.items() for w in ws}


def _filters_of(m):
    return {k for k in ("products", "tags", "work_types") if m.get(k)}


def joined(a, b, prepared, against=False):
    """Are hits a and b side by side in a list (nothing between them but and / or / plus / "as well as" / "along
    with", or a ",", "+" or "/" typed between them)? With `against`, also across vs / versus / against / compared
    to."""
    if a.start > b.start:
        a, b = b, a
    pt = getattr(prepared, "tokens", None) or []
    if a.end > b.start or b.start > len(pt):
        return False
    if a.end == b.start:
        gaps = getattr(prepared, "gaps", None) or []
        return b.start < len(gaps) and bool(re.search(r"[,+/]", gaps[b.start]))
    now = tuple(t.text for t in pt[a.end:b.start])
    typed = tuple((t.corrected_from or t.text) for t in pt[a.end:b.start])      # "as well as" ("well" is read "sell")
    words = _JOIN_WORDS | (_VS_WORDS if against else frozenset())
    return now in words or typed in words


def _everything_said(hits, toks):
    """ "all services", "every service", "all of our services", "everything ... services": said of a term that can be
    a grouping (its `otherwise`)."""
    starts = [h.start for h in hits if h.kind == "term" and h.meaning.get("otherwise")]
    return any(t in _EVERYTHING and any(i < at < i + 5 for at in starts) for i, t in enumerate(toks))


def _set_against(h, hits, toks, prepared=None, senses=None):
    """Is this term set against, or put beside, another phrase that sets the same kind of filter? ("services vs new
    installs", "new vs services", "services and installs", "services/installs", "services, installs and repairs")"""
    keys = _filters_of(h.meaning)
    text = getattr(prepared, "text", None) or " ".join(toks)
    senses = {} if senses is None else senses
    vs = [o for o in hits if o.kind == "vs"]

    def sv(o):                              # each hit's reading, once per question
        if id(o) not in senses:
            senses[id(o)] = sense(o, toks, text, prepared)
        return senses[id(o)]

    # another phrase that sets the same kind of filter, and is read as such here (the "new" of "new vs existing
    # customers" is stopped by its own `unless`, and is no work type there, unless it faces this one across a vs)
    others = [o for o in hits if o is not h and o.kind == "term" and not o.meaning.get("otherwise")
              and _filters_of(o.meaning) & keys and (sv(o) != "stop" or _facing(h, o, vs))]
    if not others:
        return False
    if any(o.kind in ("vs", "compare_lead") for o in hits) or "v" in toks:     # "v" is typed for "vs" too
        return True
    return any(joined(h, o, prepared) for o in others)    # never "new install services" (installing them)


def _facing(h, o, vs):
    """ "new vs services": the two phrases with only a "vs" between them."""
    return any((o.end == v.start and v.end == h.start) or (h.end == v.start and v.end == o.start) for v in vs)


def _left_out(h, hits):
    """Is this term after an exclusion word, in its clause (no grouping word between)? "revenue excluding services"."""
    for e in hits:
        if e.kind == "exclude" and e.end <= h.start and \
                not any(x.kind in ("split_intro", "dim", "typeword") and e.end <= x.start < h.start for x in hits):
            return True
    return False


def _not_only(hits, toks, prepared, sv):
    """The terms whose filter "not just" (and its other wordings) takes away: {id(hit): (start, end, kept)}. `kept`:
    "not just X but Y" with Y a term of the same kind and no "all services": X stays a filter, and only the words "not
    just" are read (start..X's start)."""
    covered = {}
    for h in hits:
        for i in range(h.start, h.end):
            covered[i] = h
    every = _everything_said(hits, toks)
    terms = [h for h in hits if h.kind == "term" and _filters_of(h.meaning)]
    out = {}
    for h in terms:
        j = h.start - 1
        if j >= 0 and toks[j] in _ARTICLES:
            j -= 1                          # "not just THE repairs", "instead of OUR repairs"
        lead, end, only = None, h.end, False
        if j >= 0 and toks[j] in _ONLY:
            only = True
            if j >= 1 and toks[j - 1] in _NEGATION:
                lead = j - 1                # "not just repairs", "don't just ..."
            elif j >= 2 and tuple(toks[j - 2:j]) in _INSTEAD:
                lead = j - 2                # "instead of just repairs", "rather than only repairs"
            else:                           # "I don't want just repairs": a negation a few plain words before
                for k in range(j - 1, max(-1, j - 5), -1):
                    if k in covered:
                        break
                    if toks[k] in _NEGATION:
                        lead = k
                        break
        elif j >= 1 and tuple(toks[j - 1:j + 1]) in _INSTEAD:
            lead = j - 1                    # "all services instead of repairs"
        elif j >= 0 and toks[j] == "not" and h.end < len(toks) and toks[h.end] in ("only", "just"):
            lead, end = j, h.end + 1        # "all services, not repairs only"
        elif j >= 1 and toks[j] in ("to", "by", "on") and (
                toks[j - 1] in _LIMIT or (j >= 2 and toks[j - 1] in ("it", "this", "that") and toks[j - 2] in _LIMIT)):
            v = j - 1 if toks[j - 1] in _LIMIT else j - 2
            if v >= 1 and toks[v - 1] in _NEGATION:
                lead = v - 1                # "don't filter to repairs", "do not limit it to repairs"
        elif j >= 0 and toks[j] == "not" and every and not h.meaning.get("otherwise"):
            lead = j                        # "Not repairs. All services."
        if lead is None:
            continue
        if lead >= 1 and toks[lead] == "not" and toks[lead - 1] in ("do", "does", "did"):
            lead -= 1
        kept = False
        if only and not every:              # "not just repairs but installs too"
            kept = any(o.start >= h.end and o is not h and _filters_of(o.meaning) & _filters_of(h.meaning)
                       and sv(o) != "stop" and (not o.meaning.get("otherwise") or sv(o) == "apply") for o in terms)
        out[id(h)] = (lead, h.start if kept else end, kept)
        if kept:
            continue
        last = h                            # "not only repairs and installs": the list goes with it
        for o in sorted(terms, key=lambda x: x.start):
            if o.start >= last.end and _filters_of(o.meaning) and joined(last, o, prepared) and id(o) not in out:
                out[id(o)] = (last.end, o.end, False)
                last = o
            elif o.start >= last.end:
                break
    return out


def resolve(hits, prepared):
    """The hits with each term read from the words around it (sense()): one meant as a grouping becomes that grouping
    word ("dim"), so everything that reads the hits sees what it was taken as, never the filter it was not. "not just
    <term>" becomes a "not_only" hit (read, no filter)."""
    toks = [t.text for t in prepared.tokens]
    text = prepared.text
    senses = {}

    def sv(o):                              # each hit's reading, once per question
        if id(o) not in senses:
            senses[id(o)] = sense(o, toks, text, prepared)
        return senses[id(o)]

    gone = _not_only(hits, toks, prepared, sv)
    spans = [(a, b) for a, b, _k in gone.values()]
    vs = [o for o in hits if o.kind == "vs"]
    out = []
    for h in hits:
        if id(h) in gone:
            a, b, kept = gone[id(h)]
            out.append(Hit(a, b, Meaning("not_only", None, _freeze({"of": "" if kept else h.phrase, "kept": kept})),
                           " ".join(toks[a:b])))
            if kept:
                out.append(h)
            continue
        if any(a <= h.start < b for a, b in spans):
            continue                        # "not" / "just" are the not-only phrase's own words
        how = sv(h) if h.kind == "term" else "apply"
        if how == "stop" and _stopped_by_unless(h.meaning, text):
            # "new vs services": facing another term of the same kind across a vs, it is read after all
            if any(o is not h and o.kind == "term" and _filters_of(o.meaning) & _filters_of(h.meaning)
                   and _facing(h, o, vs) and sv(o) != "stop" for o in hits):
                h = Hit(h.start, h.end, Meaning(h.kind, h.value, tuple(
                    (k, v) for k, v in h.meaning.data if k != "unless")), h.phrase)
                senses[id(h)] = how = sense(h, toks, text, prepared)
            elif h.phrase in _MEASURE_OF:   # "which service brought in the most": the measure, not the tag
                out.append(Hit(h.start, h.end, Meaning("measure", _MEASURE_OF[h.phrase]), h.phrase))
                continue
        if how in ("group", "group_weak") and (_left_out(h, hits) or _set_against(h, hits, toks, prepared, senses)):
            how = "apply"
        if how in ("group", "group_weak"):
            m = h.meaning
            out.append(Hit(h.start, h.end, Meaning("dim", m.get("otherwise"), _freeze({
                "weak": how == "group_weak", "note": m.get("otherwise_note") or "", "sense_of": h.phrase,
                "instead_of": tuple((k, tuple(m.get(k))) for k in sorted(_filters_of(m)))})), h.phrase))
        else:
            out.append(h)
    return out


def _load_yaml(path, problems):
    try:
        return (yaml.safe_load(Path(path).read_text()) or {}) if path and Path(path).exists() else {}
    except Exception as e:                    # the hub goes on without the file's words, and says so
        problems.append(f"{Path(path).name}: could not be read ({type(e).__name__}); none of its words are used")
        return {}


def _not_in_charts(raw, problems):
    """The pack's own words for what its Charts cannot count (terms.yml not_in_charts: words, say, fallback), in the
    shape of lexicon.UNSUPPORTED. An entry that says nothing is reported, not used."""
    out = []
    for e in raw.get("not_in_charts") or []:
        e = e if isinstance(e, dict) else {}
        words = [str(w).lower() for w in e.get("words") or [] if str(w).strip()]
        say, fallback = str(e.get("say") or "").strip(), str(e.get("fallback") or "none")
        if not words or not say or fallback not in L.FALLBACKS:
            problems.append(f"terms.yml not_in_charts {words[:1]}: it needs words, a sentence to say, and a fallback of "
                            f"{', '.join(L.FALLBACKS)}")
            continue
        out.append((words, say, fallback))
    return out


def _fact_words(reg):
    """[(ZIP fact, its words)] for the facts this region can have: one that comes from a layer the region pack does not
    name is no fact here, and its words are left unread."""
    said = reg.data.get("words") or {}
    sightings = reg.layer("sightings")
    out = []
    for key, words in L.ZIP_FACT_WORDS.items():
        if key in L.FACT_LAYERS and not any(reg.has(x) for x in L.FACT_LAYERS[key]):
            continue
        words = [str(w).lower() for w in said.get(L.FACT_REGION_WORDS.get(key)) or []] or \
            [w.replace("{events}", reg.label("events")).replace("{event}", reg.label("event")).lower() for w in words]
        if key == "sightings_q8":
            words += [str(k).lower() for k in sightings.spec.get("kinds") or []]
        out.append((key, words))
    return out


def _region_vocabulary(reg):
    """The single words the region pack uses for its own things: known words, never taken for a mistyped one."""
    said = reg.data.get("words") or {}
    texts = [w for ws in said.values() for w in (ws if isinstance(ws, list) else [])] + list(reg.data.get("seasons") or {}) + \
        [v for v in (reg.data.get("labels") or {}).values() if isinstance(v, str)]
    return {w for t in texts for w in re.findall(r"[a-z]+", str(t).lower()) if len(w) > 2}


def build(pack, pack_dir=None):
    """The phrase book for this pack and the current region. Unknown names in terms.yml are reported, not used."""
    t = Terms()
    pack_dir = Path(pack_dir or getattr(pack, "source", "") or ".")
    products = list(getattr(pack, "products", []) or [])
    t.products, t.work_types = products, list(getattr(pack, "work_types", []) or [])
    t.tags = list(getattr(pack, "tags", []) or [])
    for g in getattr(pack, "tag_groups", []) or []:
        for name in g["tags"]:
            t.tag_group_of[name] = g["key"]
    t.areas = [a for a in (getattr(pack, "areas", []) or []) if not a.startswith("(")]
    t.salespeople = list(getattr(pack, "salespeople", []) or [])

    terms_raw = (_load_yaml(pack_dir / "terms.yml", t.problems).get("charts") or {})
    ls_raw = _load_yaml(pack_dir / "lead_sources.yml", t.problems)

    # 1. Pack terms (highest priority after dates).
    for entry in terms_raw.get("terms") or []:
        words = [str(w).lower() for w in entry.get("words") or []]
        prods = [p for p in entry.get("products") or [] if p in products]
        tags = [x for x in entry.get("tags") or [] if x in t.tags]
        wts = [w for w in entry.get("work_types") or [] if w in t.work_types]
        bad = [p for p in entry.get("products") or [] if p not in products] + \
              [x for x in entry.get("tags") or [] if x not in t.tags] + \
              [w for w in entry.get("work_types") or [] if w not in t.work_types]
        if bad:
            t.problems.append(f"terms.yml {words[:1]}: unknown name(s) {bad}")
            continue
        # the words around the phrase (next / prev / not_next / not_prev / alone ...) and what it means when they say it
        # is not this entry (otherwise: a grouping, read the way "products" is). See sense().
        otherwise = str(entry.get("otherwise") or "")
        if otherwise and otherwise not in L.DIMENSION_WORDS:
            t.problems.append(f"terms.yml {words[:1]}: unknown grouping {otherwise!r} in otherwise")
            continue
        near = {k: [words_of(str(x)) for x in entry.get(k) or [] if words_of(str(x))]
                for k in ("next", "prev", "not_next", "not_prev", "stop_next", "stop_prev")}
        odd = [x for k in ("next", "prev", "not_next", "not_prev", "stop_next", "stop_prev") for x in entry.get(k) or []
               if not isinstance(x, str)]
        if odd:                                          # YAML reads a bare no / yes / on as true or false
            t.problems.append(f"terms.yml {words[:1]}: put {odd!r} in quotes (a word, not true / false)")
            continue
        alone = entry.get("alone", True)
        if not isinstance(alone, bool):                  # "false" as a string is a typo, never a guess
            t.problems.append(f"terms.yml {words[:1]}: alone must be true or false, not {alone!r}")
            continue
        meaning = Meaning("term", None, _freeze({
            "products": prods, "tags": tags, "work_types": wts,
            "customer_type": entry.get("customer_type") or "", "repeat": bool(entry.get("repeat")),
            "note": entry.get("note") or "",
            "context": [str(c).lower() for c in entry.get("context") or []],
            "unless": [str(c).lower() for c in entry.get("unless") or []],
            **near, "alone": alone,
            "otherwise": otherwise, "otherwise_note": str(entry.get("otherwise_note") or "")}))
        for w in words:
            t.add(w, meaning)
    # Exact catalog names always work too.
    for p in products:
        t.add(p, Meaning("term", None, _freeze({"products": [p], "tags": [], "work_types": [],
                                                 "customer_type": "", "repeat": False, "note": "",
                                                 "context": [], "unless": []})))
    area_names = {x.lower() for x in t.areas}
    for x in t.tags:
        if x.lower() in area_names:
            continue                     # a town name is a town first; terms.yml says when it's a product
        t.add(x, Meaning("term", None, _freeze({"products": [], "tags": [x], "work_types": [],
                                                 "customer_type": "", "repeat": False, "note": "",
                                                 "context": [], "unless": []})))
    for w in t.work_types:
        t.add(w, Meaning("term", None, _freeze({"products": [], "tags": [], "work_types": [w],
                                                 "customer_type": "", "repeat": False, "note": "",
                                                 "context": [], "unless": []})))

    # 2. Lead sources (question words), partners, people, places.
    from .. import lead_sources as LS                          # the names every label is sorted under
    groups = [str(g) for g in (ls_raw.get("groups") or {})]
    groups += [g for g in (LS.history_of(str(ls_raw.get("existing_customers") or "").strip() or LS.EXISTING),
                           LS.NEW_UNKNOWN, LS.OTHER) if g not in groups]
    t.source_groups = groups
    for group, words in (terms_raw.get("sources") or {}).items():
        group = LS.NEW_UNKNOWN if group == LS.SAVED_NEW_UNKNOWN else group
        if group not in groups:
            t.problems.append(f"terms.yml sources: unknown group {group}")
            continue
        for w in words or []:
            t.add(str(w).lower(), Meaning("source", group))
    for g in groups:
        if g != LS.OTHER:
            t.add(g.lower(), Meaning("source", g))
    for name, spellings in (ls_raw.get("partners") or {}).items():
        t.partners.append(name)
        for w in [name] + list(spellings or []):
            t.add(str(w).lower(), Meaning("partner", name))
    for n in range(1, 31):                              # what partners.mask() leaves for the model
        t.add(("partner", str(n)), Meaning("partner_ph", f"Partner {n}"))
    for n in range(1, 10):                              # what accounts.mask() leaves
        t.add(("account", str(n)), Meaning("account_ph", f"ACCOUNT_{n}"))
    for initials, names in (getattr(pack, "salesperson_names", {}) or {}).items():
        for n in names:
            key = n.lower()
            t.person_names.setdefault(key, [])
            if initials not in t.person_names[key]:
                t.person_names[key].append(initials)
    for key, initials in t.person_names.items():
        t.add(key, Meaning("person", tuple(initials), _freeze({"name": key.title()})))
    for initials in t.salespeople:
        t.add(initials.lower(), Meaning("initials", initials))
    for a in t.areas:
        t.add(a.lower(), Meaning("area", a))
    for a, variants in (getattr(pack, "aliases", {}) or {}).items():
        for v in variants:
            t.add(str(v).lower(), Meaning("area", a))
    for short, a in (terms_raw.get("area_short") or {}).items():
        if a in t.areas:
            t.add(str(short).lower(), Meaning("area", a))
    # a region the pack draws (territories.yml regions / region_words) is read as one; only a word in
    # regions_undefined that the pack does NOT draw still asks "which towns?".
    drawn = {str(k).casefold() for k in (getattr(pack, "regions", {}) or {})} | set((getattr(pack, "region_words", {}) or {}).keys())
    for r in drawn:
        t.add(r, Meaning("region", r))
        if not r.startswith("the "):
            t.add("the " + r, Meaning("region", r))
    t.regions_undefined = [str(r).lower() for r in terms_raw.get("regions_undefined") or [] if str(r).lower() not in drawn]
    for r in t.regions_undefined:
        t.add(r, Meaning("region_undefined", r))
    t.product_detail_split = dict(terms_raw.get("product_detail_split") or {})
    t.company_names = list(terms_raw.get("company_names") or [getattr(pack, "company_name", "")])

    # 3. Core words.
    for kind_value, words in L.MEASURE_WORDS.items():
        for w in words:
            t.add(w, Meaning("measure", kind_value))
    for w in L.HOW_MANY:
        t.add(w, Meaning("howmany"))
    for dim, words in L.DIMENSION_WORDS.items():
        for w in words:
            t.add(w, Meaning("dim", dim))
    # two kinds of work named together ("service vs new install") split by kind of work, where the pack says which two
    si = (getattr(pack, "text", None) or {}).get("service_install") or {}
    if {si.get("service"), si.get("install")} <= set(t.work_types):
        for w in si.get("words") or L.SERVICE_INSTALL_WORDS:
            t.add(str(w).casefold(), Meaning("dim", "work_type", _freeze({"two_kinds": True})))
    group_keys = {g["key"] for g in (getattr(pack, "tag_groups", None) or [])}
    for g in (getattr(pack, "tag_groups", None) or []):
        name = str(g.get("name") or g["key"]).casefold()
        for w in [*(g.get("words") or []), name, name + "s"]:
            t.add(str(w).casefold(), Meaning("dim", "tag_" + g["key"]))
    for key, words in L.DETAIL_SPLIT_WORDS.items():
        if key not in group_keys:
            continue
        for w in words:
            t.add(w, Meaning("dim", "tag_" + key))
    # the pack's own words for units ("lamps", "benches"): a measure, and "<word> per job". One that also names a product
    # counts that product's units, and so does a product whose name ends in one: "how many garden lamps"
    own = unit_words(pack)
    named = {" ".join(words): m for bucket in t.phrases.values() for words, m in bucket
             if m.kind == "term" and m.get("products") and m.get("alone", True) is not False
             and not any(m.get(k) for k in ("context", "unless", "next", "prev", "not_next", "not_prev", "stop_next", "stop_prev"))
             and any(" ".join(words) == w or " ".join(words).endswith(" " + w) for w in own)}
    for w in sorted({*own, *named}):
        data = named[w].data if w in named else ()
        for ph in (w, "number of " + w, "how many " + w, w + " installed", "total number of " + w, w + " count"):
            t.add(ph, Meaning("measure", "units", data))
        for ph in (w + " per job", w + " per each job", "number of " + w + " per job"):
            t.add(ph, Meaning("units_per_job", None, data))
    for w in L.TYPE_WORDS:
        t.add(w, Meaning("typeword"))
    for w in L.SPLIT_INTRO:
        t.add(w, Meaning("split_intro"))
    for g, words in L.GRAIN_WORDS.items():
        for w in words:
            t.add(w, Meaning("grain", g))
    for g, words in L.DATE_PART_WORDS.items():
        for w in words:
            t.add(w, Meaning("date_part", g))
    for w in L.TREND_WORDS:
        t.add(w, Meaning("trend"))
    for w in L.COMPARE_SPLITTERS:
        t.add(w, Meaning("vs"))
    for w in L.COMPARE_LEAD:
        t.add(w, Meaning("compare_lead"))
    for w in L.RANK_TOP:
        t.add(w, Meaning("rank", "top"))
    for w in L.RANK_BOTTOM:
        t.add(w, Meaning("rank", "bottom"))
    for ct, words in L.CHART_WORDS.items():
        for w in words:
            t.add(w, Meaning("chart", ct))
    for o, words in L.ORIENTATION_WORDS.items():
        for w in words:
            t.add(w, Meaning("orientation", o))
    for lab, words in L.LABEL_WORDS.items():
        for w in words:
            t.add(w, Meaning("labels", lab))
    for w in L.SHARE_WORDS:
        t.add(w, Meaning("share"))
    for w in L.AVG_PER_PERIOD:
        t.add(w, Meaning("avg_per_period"))
    for w in L.UNITS_PER_JOB:
        t.add(w, Meaning("units_per_job"))
    for w in L.REPEAT_WORDS:
        t.add(w, Meaning("repeat"))
    for w in L.NEW_CUSTOMER_WORDS:
        t.add(w, Meaning("new_customers"))
    for w in L.JOBS_PER_CUSTOMER:
        t.add(w, Meaning("jobs_per_customer"))
    for words, reason, fallback in L.UNSUPPORTED + _not_in_charts(terms_raw, t.problems):
        for w in words:
            t.add(w, Meaning("unsupported", reason, _freeze({"fallback": fallback})))
    for w in L.ZIP_WORDS:
        t.add(w, Meaning("zip"))
    hot = f"{hot_day():g}"                              # "days over 90", in the region's own degrees
    for var, words in L.WEATHER_WORDS.items():
        for w in words:
            t.add(w.replace("{hot}", hot), Meaning("weather", var))
    for w in L.WEATHER_VIEW_WORDS:
        t.add(w, Meaning("weather_view"))
    for key, words in _fact_words(region.current()):
        for w in words:
            t.add(w, Meaning("zipfact", key))
    for w in L.ZIP_PROFILE_WORDS:
        t.add(w, Meaning("zip_profile"))
    for w in L.CUSTOMER_NAME_WORDS:
        t.add(w, Meaning("customer_names"))
    for w in OTHERS:
        t.add(w, Meaning("others"))
    for w in EXCLUDE:
        t.add(w, Meaning("exclude"))
    for w in L.TO_DATE_WORDS:
        t.add(w, Meaning("to_date"))
    for w in L.PRIOR_YEAR:
        t.add(w, Meaning("prior_year"))
    for w in L.PRIOR_PERIOD:
        t.add(w, Meaning("prior_period"))
    for w in L.FOLLOWUP_WORDS:
        t.add(w, Meaning("followup"))
    t.never_correct = frozenset({i.lower() for i in t.salespeople} | L.COMMON_WORDS | _region_vocabulary(region.current()))
    return t.finish()
