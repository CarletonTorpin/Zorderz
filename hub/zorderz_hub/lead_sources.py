"""Lead-source groups: how customers came to the business, as a short list of channels.

People type where a customer came from in their own words ("Referred by Acme Lawn", "past cust.", "Internet",
"Install Tuesday"). The identity pack's lead_sources.yml names the groups and their words; this module applies them.
A label as typed is never kept: the hub stores its group only, so a referrer's own name can't reach a table, a chart
or a model.

    groups                {group: [words]}: a label goes to the first group one of whose words it holds
    partners              {business: [spellings]}: businesses that send work, shown by name; the group is that of the name
    not_a_source          words that make a label a note ("paid", "check", "install" ...): the source is then blank ...
    strong                ... unless the label also names a partner or one of these words: "Google paid search" is a
                          channel; "Paid online", "Installed by Sam" and "check #1234" stay notes
    existing_customers    the group of people who bought before (Core: "Existing Customer")
    referred_by_a_person  the group for "referred by <somebody>", in place of the group whose name starts with "Referral"
                          (a pack without such a group reads the label by its words like any other)

Blank stays blank (not known), with two names of the hub's own, given by store.py: a job with no source whose
household had an earlier job reads "<existing customers> - from history", and a household's first job with no source
reads NEW_UNKNOWN. A later job that does name a source still decides the household's original source.
"""
import re
from pathlib import Path

import yaml

from . import names

OTHER = "Other"
EXISTING = "Existing Customer"                         # the group of people who bought before, unless the pack names it
HISTORY = " - from history"
NEW_UNKNOWN = "First job - no source given"
SAVED_NEW_UNKNOWN = "Organic - no source given"        # its name in a chart that was saved with a hub of 2.0 or 2.1
NAME_MOST = 40                                         # characters of a group's name


def _word_re(words):
    words = sorted({str(w).strip().casefold() for w in words if str(w).strip()}, key=len, reverse=True)
    if not words:
        return None
    return re.compile(r"(?<![a-z0-9])(?:" + "|".join(re.escape(w) for w in words) + r")(?![a-z0-9])")


_CACHE = {}


def forget():
    """Drop the loaded rules (tests; a pack edited while the hub runs)."""
    _CACHE.clear()


def _load(path):
    try:
        raw = yaml.safe_load(path.read_text(encoding="utf-8"))
    except (OSError, yaml.YAMLError):
        return None
    return raw if isinstance(raw, dict) else None


def rules(pack_dir=None):
    path = Path(pack_dir or names.pack_dir()) / "lead_sources.yml"
    key = str(path)
    if key in _CACHE:
        return _CACHE[key]
    raw = _load(path) or {}
    groups = [(str(g)[:NAME_MOST], _word_re(ws or [])) for g, ws in (raw.get("groups") or {}).items()]
    partners = [(str(n)[:NAME_MOST], _word_re(list(ws or []) + [n])) for n, ws in (raw.get("partners") or {}).items()]
    # only these rescue a label that holds a note word. A strong
    # word must also be one of some group's words: the list can't invent a channel.
    group_words = {str(w).strip().casefold() for ws in (raw.get("groups") or {}).values() for w in ws or []}
    built = {"skip": _word_re(raw.get("not_a_source") or []),
             "strong": _word_re([w for w in raw.get("strong") or [] if str(w).strip().casefold() in group_words]),
             "groups": [(g, r) for g, r in groups if r is not None],
             "partners": [(n, r) for n, r in partners if r is not None],
             # the spellings as written, for masking partners from the models
             "partner_words": [(str(n)[:NAME_MOST], [str(n)] + [str(w) for w in ws or [] if str(w).strip()])
                               for n, ws in (raw.get("partners") or {}).items()],
             "existing": str(raw.get("existing_customers") or "").strip()[:NAME_MOST] or EXISTING,
             "person_group": str(raw.get("referred_by_a_person") or "").strip()[:NAME_MOST]}
    if built["groups"]:
        _CACHE[key] = built
    return built


def existing(pack_dir=None):
    """The group of people who bought before, by the pack's own name for it."""
    return rules(pack_dir)["existing"]


def history_of(group):
    """What a repeat customer's job with no source reads, from the name of the group of existing customers."""
    return group[:NAME_MOST - len(HISTORY)].rstrip() + HISTORY


def from_history(pack_dir=None):
    return history_of(existing(pack_dir))


# times, dates and numbers in a note ("2 pm", "10:30am", "#1234", "11/2"), a lone "am" or "pm" too ("Install Tues pm").
# Taken out before a channel is looked for, so that a time never reads as a channel's short name ("PM").
_NUMBERISH = re.compile(r"(?<![a-z0-9])(?:#?\d[\d/.,:\-]*(?:\s*[ap]\.?m\b\.?)?|[ap]\.?m\b\.?)(?![a-z0-9])")


def _note(low, r):
    """(text to classify, is_a_note). Any note word makes the whole label a note, unless a listed partner or one of the
    pack's `strong` words is also in it ("Google paid search", "Acme Lawn - paid"). A group's ordinary
    words (online, sign, lawn, family ...) never do that ("Paid online", "thanks family" stay notes). Numbers and times
    aside, the rescued label is then classified as usual."""
    if r["skip"] is None or not r["skip"].search(low):
        return low, False
    rest = " ".join(_NUMBERISH.sub(" ", low).split())
    strong = r.get("strong")
    if any(p.search(rest) for _, p in r["partners"]) or (strong is not None and strong.search(rest)):
        return rest, False
    return low, True


def partner_of(label, pack_dir=None):
    """A named partner business from the business's list, or ''."""
    low = " ".join(str(label or "").split()).casefold()
    if not low:
        return ""
    r = rules(pack_dir)
    low, note = _note(low, r)
    if note:
        return ""
    for name, pat in r["partners"]:
        if low == name.casefold() or pat.search(low):
            return name
    return ""


def group_of(label, pack_dir=None):
    """One label as typed → its group ('' = not a source / not recorded)."""
    text = " ".join(str(label or "").split())
    if not text:
        return ""
    r = rules(pack_dir)
    if not r["groups"]:
        return OTHER                       # no usable pack file -> fail CLOSED, never the label as typed
    low = text.casefold()
    names_ = {g for g, _ in r["groups"]} | {OTHER, history_of(r["existing"]), NEW_UNKNOWN}
    if text in names_:
        return text                        # already a group
    if text == SAVED_NEW_UNKNOWN:
        return NEW_UNKNOWN
    low, note = _note(low, r)
    if note:
        return ""
    for name, pat in r["partners"]:              # a listed partner decides the group
        if pat.search(low) and name.casefold() != low:
            g = group_of(name, pack_dir)
            if g and g != OTHER:
                return g
    for g, pat in r["groups"]:
        if g.startswith("Referral") and low.startswith("referred by "):
            return r["person_group"] or g        # referred by somebody we can't place
        if pat.search(low):
            return g
    return OTHER


def group_series(series, pack_dir=None):
    cache = {}
    def one(v):
        if v not in cache:
            cache[v] = group_of(v, pack_dir)
        return cache[v]
    return series.fillna("").astype(str).map(one)
