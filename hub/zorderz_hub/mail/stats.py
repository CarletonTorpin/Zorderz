"""Counting the mailbox: the tables behind a chart and the answers with a fixed shape.

Every function gives {"title", "columns", "rows", "notes"}: rows a chart can draw as they are. Counts are of messages
that aren't spam, trash, drafts or chats (search.where's default), under the same filters a search takes, so
"customers, 2019" means the same thing in a chart as in the list under it.
"""
import datetime as dt
import statistics

from .. import amounts
from . import search

KIND_ORDER = ("customer", "vendor", "internal", "personal", "other", "automated")
_PRIO = ("CASE p.kind WHEN 'customer' THEN 1 WHEN 'vendor' THEN 2 WHEN 'internal' THEN 3 WHEN 'personal' THEN 4 "
         "WHEN 'other' THEN 5 WHEN 'automated' THEN 6 ELSE 9 END")
# who a message was WITH, as one kind: the sender's for mail that came in; for mail the owner sent, the most
# business-like kind among the people it went to (a customer on the line makes it customer mail)
PARTY = (f"CASE WHEN m.direction = 'sent' THEN COALESCE((SELECT MIN({_PRIO}) FROM recipients r "
         f"JOIN people p ON p.addr = r.addr WHERE r.message_id = m.id AND p.kind != 'self'), 5) "
         f"ELSE COALESCE((SELECT {_PRIO} FROM people p WHERE p.addr = m.from_addr), 5) END")
_KIND_OF = {1: "customer", 2: "vendor", 3: "internal", 4: "personal", 5: "other", 6: "automated", 9: "other"}
WEEKDAYS = ("Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday")
REPLY_DAYS = 30
PEOPLE_COLUMNS = ("person", "address", "kind", "from them", "to them", "total", "first", "last")


def _period(grain):
    return "substr(m.date_utc, 1, 7)" if grain == "month" else "substr(m.date_utc, 1, 4)"


def count(con, filters=None, terms=(), minus=()):
    """How many messages match (words too, when given: every word)."""
    wsql, wargs = search.where(filters)
    expr = search.match_expr(terms, minus)
    if expr:
        n = con.execute(f"SELECT COUNT(*) FROM msg_fts JOIN messages m ON m.id = msg_fts.rowid "
                        f"WHERE msg_fts MATCH ? AND {wsql}", [expr] + wargs).fetchone()[0]
    else:
        n = con.execute(f"SELECT COUNT(*) FROM messages m WHERE {wsql}", wargs).fetchone()[0]
    return int(n)


def span(con, filters=None, terms=(), minus=()):
    """The first and the last matching message: {"first": {...}, "last": {...}, "count"} (list form), or None."""
    wsql, wargs = search.where(filters)
    expr = search.match_expr(terms, minus)
    base = (f"FROM msg_fts JOIN messages m ON m.id = msg_fts.rowid WHERE msg_fts MATCH ? AND {wsql}" if expr
            else f"FROM messages m WHERE {wsql}")
    args = ([expr] if expr else []) + wargs
    n = con.execute(f"SELECT COUNT(*) {base} AND m.ts IS NOT NULL", args).fetchone()[0]
    if not n:
        return None
    a = con.execute(f"SELECT m.id {base} AND m.ts IS NOT NULL ORDER BY m.ts ASC, m.id LIMIT 1", args).fetchone()[0]
    b = con.execute(f"SELECT m.id {base} AND m.ts IS NOT NULL ORDER BY m.ts DESC, m.id LIMIT 1", args).fetchone()[0]
    first, last = search.describe(con, [a]), search.describe(con, [b])
    return {"count": int(n), "first": first[0] if first else None, "last": last[0] if last else None}


def volume(con, grain="year", by="direction", filters=None):
    """Messages per year or month, split by which way they went (`direction`), by who they were with (`kind`), or not
    split."""
    wsql, wargs = search.where(filters)
    per = _period(grain)
    notes = []
    undated = con.execute(f"SELECT COUNT(*) FROM messages m WHERE {wsql} AND m.ts IS NULL", wargs).fetchone()[0]
    if undated:
        notes.append(f"{amounts.num(undated)} messages have no readable date and aren't in this chart.")
    if by == "direction":
        rows = {}
        for r in con.execute(f"SELECT {per} p, m.direction d, COUNT(*) n FROM messages m WHERE {wsql} "
                             f"AND m.ts IS NOT NULL GROUP BY p, d ORDER BY p", wargs):
            way = "sent" if r["d"] == "sent" else "received"
            rows.setdefault(r["p"], {"sent": 0, "received": 0})[way] += r["n"]
        return {"title": f"Messages by {grain}: sent and received", "columns": [grain, "sent", "received", "total"],
                "rows": [[p, v["sent"], v["received"], v["sent"] + v["received"]] for p, v in sorted(rows.items())],
                "notes": notes}
    if by == "kind":
        rows = {}
        for r in con.execute(f"SELECT {per} p, {PARTY} k, COUNT(*) n FROM messages m WHERE {wsql} "
                             f"AND m.ts IS NOT NULL GROUP BY p, k ORDER BY p", wargs):
            rows.setdefault(r["p"], dict.fromkeys(KIND_ORDER, 0))[_KIND_OF.get(r["k"], "other")] += r["n"]
        notes.append("A message counts once, under who it was with: the sender for mail that came in; for mail sent, "
                     "a customer among the people it went to makes it customer mail, then vendor, then the rest.")
        return {"title": f"Messages by {grain}: who they were with",
                "columns": [grain] + list(KIND_ORDER) + ["total"],
                "rows": [[p] + [v[k] for k in KIND_ORDER] + [sum(v.values())] for p, v in sorted(rows.items())],
                "notes": notes}
    rows = [[r["p"], r["n"]] for r in con.execute(
        f"SELECT {per} p, COUNT(*) n FROM messages m WHERE {wsql} AND m.ts IS NOT NULL GROUP BY p ORDER BY p", wargs)]
    return {"title": f"Messages by {grain}", "columns": [grain, "messages"], "rows": rows, "notes": notes}


def top_people(con, filters=None, limit=15, kind=None, terms=(), minus=()):
    """Who the owner wrote with most, counted on the messages the filters (and the words, when given) keep: mail from
    each person plus mail the owner sent to them. `kind`: one kind or several. The owner's own addresses are never in
    the list."""
    wsql, wargs = search.where(filters)
    expr = search.match_expr(terms, minus)
    if expr:                                         # the words asked for narrow the count too
        wsql += " AND m.id IN (SELECT rowid FROM msg_fts WHERE msg_fts MATCH ?)"
        wargs = wargs + [expr]
    kinds = {kind} if isinstance(kind, str) else set(kind or ())
    limit = max(1, min(50, int(limit)))
    title = "Who the mail was with" + (": " + " and ".join(PLURAL[k] for k in sorted(kinds)) if kinds else "")
    got = {}
    for r in con.execute(f"SELECT m.from_addr a, COUNT(*) n, MIN(m.ts) t0, MAX(m.ts) t1 FROM messages m WHERE {wsql} "
                         f"AND m.direction = 'received' AND m.from_addr != '' GROUP BY m.from_addr", wargs):
        got[r["a"]] = {"from": r["n"], "to": 0, "t0": r["t0"], "t1": r["t1"]}
    for r in con.execute(f"SELECT r.addr a, COUNT(*) n, MIN(m.ts) t0, MAX(m.ts) t1 FROM messages m JOIN recipients r "
                         f"ON r.message_id = m.id WHERE {wsql} AND m.direction = 'sent' GROUP BY r.addr", wargs):
        g = got.setdefault(r["a"], {"from": 0, "to": 0, "t0": None, "t1": None})
        g["to"] += r["n"]
        lo = [x for x in (g["t0"], r["t0"]) if x is not None]
        hi = [x for x in (g["t1"], r["t1"]) if x is not None]
        g["t0"], g["t1"] = (min(lo) if lo else None), (max(hi) if hi else None)
    info = {}
    for chunk in search.chunks(sorted(got), 500):
        for p in con.execute(f"SELECT addr, name, kind, label FROM people WHERE addr IN ({','.join('?' * len(chunk))})",
                             chunk):
            info[p["addr"]] = p
    rows = []
    for addr, g in got.items():
        p = info.get(addr)
        k = p["kind"] if p else "other"
        if k == "self" or (kinds and k not in kinds):
            continue
        name = (p["label"] or p["name"]) if p else ""
        rows.append([name or addr, addr, k, g["from"], g["to"], g["from"] + g["to"], date_of(g["t0"]),
                     date_of(g["t1"])])
    rows.sort(key=lambda r: (-r[5], r[1]))
    notes = [f"{amounts.num(len(rows))} people in all; the top {limit} shown."] if len(rows) > limit else []
    return {"title": title, "columns": list(PEOPLE_COLUMNS), "rows": rows[:limit], "notes": notes}


# a kind in the plural, as a title and a reading say it
PLURAL = {"customer": "customers", "vendor": "vendors", "internal": "coworkers", "personal": "personal contacts",
          "automated": "automatic senders", "other": "others", "self": "the owner"}


def date_of(ts):
    return dt.datetime.fromtimestamp(ts, dt.timezone.utc).strftime("%Y-%m-%d") if ts is not None else None


def hours(con, filters=None):
    """Mail the owner sent, by hour of the day on the writer's own clock (the Date header's time zone)."""
    f = dict(filters or search.empty_filters(), **{"in": "sent"})
    wsql, wargs = search.where(f)
    got = dict.fromkeys(range(24), 0)
    for r in con.execute(f"SELECT CAST(substr(m.date_local, 12, 2) AS INTEGER) h, COUNT(*) n FROM messages m "
                         f"WHERE {wsql} AND m.date_local IS NOT NULL AND m.automated = 0 GROUP BY h", wargs):
        if r["h"] in got:
            got[r["h"]] += r["n"]
    return {"title": "Mail sent, by hour of the day", "columns": ["hour", "sent"],
            "rows": [[f"{h:02d}:00", n] for h, n in got.items()],
            "notes": ["The writer's own clock, from each message's Date line."]}


def weekdays(con, filters=None):
    f = dict(filters or search.empty_filters(), **{"in": "sent"})
    wsql, wargs = search.where(f)
    got = [0] * 7
    for r in con.execute(f"SELECT CAST(strftime('%w', substr(m.date_local, 1, 10)) AS INTEGER) d, COUNT(*) n "
                         f"FROM messages m WHERE {wsql} AND m.date_local IS NOT NULL AND m.automated = 0 GROUP BY d",
                         wargs):
        if r["d"] is not None:
            got[(r["d"] + 6) % 7] += r["n"]                     # SQLite: 0 = Sunday
    return {"title": "Mail sent, by day of the week", "columns": ["day", "sent"],
            "rows": [[WEEKDAYS[i], n] for i, n in enumerate(got)], "notes": []}


def reply_times(con, filters=None, grain="year"):
    """How long the owner took to answer: each sent message that answers a received one (In-Reply-To), within 30 days.
    Median and the slow tenth, in hours, per year."""
    f = dict(filters or search.empty_filters(), **{"in": "sent"})
    wsql, wargs = search.where(f)
    per = _period(grain)
    got = {}
    for r in con.execute(f"SELECT {per} p, (m.ts - q.ts) d FROM messages m JOIN messages q ON q.msgid = m.in_reply_to "
                         f"WHERE {wsql} AND m.in_reply_to != '' AND q.msgid != '' AND q.direction = 'received' "
                         f"AND q.junk = 0 AND q.automated = 0 AND m.ts IS NOT NULL AND q.ts IS NOT NULL "
                         f"AND m.ts > q.ts AND m.ts - q.ts < {REPLY_DAYS * 86400}", wargs):
        got.setdefault(r["p"], []).append(r["d"] / 3600.0)
    rows = []
    for p in sorted(got):
        v = sorted(got[p])
        rows.append([p, len(v), round(statistics.median(v), 1), round(v[min(len(v) - 1, int(0.9 * len(v)))], 1)])
    return {"title": f"Time to reply, by {grain}", "columns": [grain, "replies", "median hours", "slowest tenth, hours"],
            "rows": rows, "notes": [f"Replies to mail from people (not notices), answered within {REPLY_DAYS} days."]}


SERIES = {"volume": volume, "people": top_people, "hours": hours, "weekdays": weekdays, "reply_times": reply_times}
