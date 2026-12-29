"""A chart that ran to the end of the data goes on with it.

"Revenue this year", saved or pinned on 3 May, has the dates 1 January to 3 May. Run again in June with those dates it would
leave out a month and say nothing. So the hub sends the period's own words with such a chart (`rolling`), the website keeps
them with the spec, and run_spec reads them again: this year to today, the last 30 days, everything so far, this year
beside last year. A chart whose dates were changed by hand, and one of a period that is over, keeps its dates.

    {"spec": {"periods": ["ytd"]}, "from": "2025-01-01", "to": "2025-05-03"}

`spec` holds the period fields of a version-2 spec (spec2.py); `from` and `to` are the chart's dates it goes with.
"""
import re

from . import execute
from . import periods as P
from . import spec2 as S

KEYS = ("periods", "compare", "to_date", "to_date_cut", "overlay")
KINDS = ("plain", "windows", "overlay")


def of(answer, public, anchor):
    """What the website keeps with this answer's chart, or None: its last period does not reach the end of the data."""
    if answer.kind not in KINDS or not answer.windows or max(w.end for w in answer.windows) < anchor:
        return None
    part = {k: answer.spec[k] for k in KEYS if answer.spec.get(k)}
    return {"spec": part, "from": public.get("date_from"), "to": public.get("date_to")}


def clean(raw):
    """The website's copy, checked: every field is one a spec has, or the whole is left out."""
    part = raw.get("spec") if isinstance(raw, dict) and isinstance(raw.get("spec"), dict) else None
    if part is None or set(part) - set(KEYS):
        return None
    tokens = part.get("periods")
    if not isinstance(tokens, list) or not 1 <= len(tokens) <= S.COMPARE_MAX or \
            not all(isinstance(t, str) and S.PERIOD_RE.match(t.lower()) for t in tokens):
        return None
    if part.get("compare") not in (None, *S.COMPARES) or any(part.get(k) not in (None, True, False) for k in ("to_date", "overlay")):
        return None
    cut = part.get("to_date_cut")
    if cut is not None and not (isinstance(cut, list) and len(cut) == 2 and all(isinstance(x, int) for x in cut)):
        return None
    return {"spec": {k: v for k, v in part.items() if v}, "from": raw.get("from"), "to": raw.get("to")}


_MONTHS = ["jan", "feb", "mar", "apr", "may", "jun", "jul", "aug", "sep", "oct", "nov", "dec"]


def from_title(v1):
    """The same for a chart that was saved without it: the hub wrote its title, and the end of it names the period
    ("Revenue by town, 2025 to May 3"). None where the title or the dates say something else."""
    title, a, b = str(v1.get("title") or ""), v1.get("date_from"), v1.get("date_to")
    if not b or v1.get("compare_windows"):
        return None
    m = re.search(r", (?:(\d{4})[\u2013-](\d{4}) \()?(\d{4}) to ([A-Z][a-z]{2}) (\d{1,2})\)?$", title)
    if m and m.group(4).lower() in _MONTHS and b == f"{m.group(3)}-{_MONTHS.index(m.group(4).lower()) + 1:02d}-{int(m.group(5)):02d}":
        start = m.group(1) or m.group(3)
        return {"spec": {"periods": [f"{start}..now" if m.group(1) else start]}, "from": a, "to": b} if a == f"{start}-01-01" else None
    if re.search(r", All history(?: \(\d{4}[\u2013-]" + re.escape(b[:4]) + r"\))?$", title):
        return {"spec": {"periods": ["all"]}, "from": a, "to": b}
    m = re.search(r", Last (\d{1,3}) (day|week|month)s \(", title)
    if m:
        return {"spec": {"periods": [f"last_{m.group(1)}{m.group(2)[0]}"]}, "from": a, "to": b}
    return None


def again(raw, v1, anchor, first):
    """The chart's dates now: {"from", "to", "windows" (a comparison's, or None), "rolling"} or None, when the chart keeps the
    dates it has. `raw`: the spec as the website sent it, `v1` the same made whole."""
    raw = raw if isinstance(raw, dict) else {}
    roll = clean(raw.get("rolling")) or (from_title(raw) if not raw.get("rolling") else None)
    if roll is None or (v1.get("date_from"), v1.get("date_to")) != (roll["from"], roll["to"]):
        return None                                      # a date chip was changed: the chart is that range
    compared = isinstance(raw.get("compare_windows"), dict)
    try:
        ws, _notes, _cut = execute.windows_of(S.full(roll["spec"]), anchor, first)
    except (execute.ExecuteError, P.PeriodError, ValueError):
        return None
    if (len(ws) > 1) != compared:
        return None
    dates = [w.as_spec_dates() for w in ws]
    if compared:
        as_ = "group" if raw["compare_windows"].get("as") == "group" else "period"
        a, b = (min(x[0] for x in dates), max(x[1] for x in dates)) if as_ == "group" else dates[-1]
        windows = [{"label": str(w.label)[:60], "from": x[0], "to": x[1]} for w, x in zip(ws, dates)]
    else:
        (a, b), windows = dates[0], None
    return {"from": a, "to": b, "windows": windows, "rolling": {"spec": roll["spec"], "from": a, "to": b}}
