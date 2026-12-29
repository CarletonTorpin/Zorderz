"""Who the mailbox's owner writes with.

One row per address: its usual name, how many messages came from it and went to it, the first and last, and a KIND,
which is what turns "the mail with our customers" into something that can be counted:

    self        the owner's own addresses
    customer    on the customer list (`zorderz_hub mail link-customers`), or set by hand
    vendor      set by hand (`zorderz_hub mail party set @supplier.example vendor "Their name"`)
    internal    at one of the business's own domains
    personal    set by hand
    automated   a sender that is nearly all newsletters, receipts and notices
    other       not sorted yet

A rule set by hand for one address beats a rule for its whole domain, which beats the customer list, which beats
everything worked out. Kinds are worked out again after every import; the rules are kept.
"""
import re

from . import db, search

KINDS = ("self", "customer", "vendor", "internal", "personal", "automated", "other")
SETTABLE = ("customer", "vendor", "internal", "personal", "automated", "other")


def _pattern(text):
    t = str(text or "").strip().casefold()
    if re.fullmatch(r"@[a-z0-9.-]+\.[a-z0-9-]+", t) or re.fullmatch(r"[^@\s]+@[a-z0-9.-]+\.[a-z0-9-]+", t):
        return t
    raise ValueError("an address (casey@supplier.example) or a whole domain (@supplier.example)")


def set_rule(con, pattern, kind, label=""):
    pattern = _pattern(pattern)
    if kind == "clear":
        con.execute("DELETE FROM party_rules WHERE pattern = ?", (pattern,))
        return pattern
    if kind not in SETTABLE:
        raise ValueError("kind is one of: " + ", ".join(SETTABLE) + ", or clear")
    con.execute("INSERT INTO party_rules(pattern, kind, label, set_at) VALUES (?,?,?,?) "
                "ON CONFLICT(pattern) DO UPDATE SET kind = excluded.kind, label = excluded.label, "
                "set_at = excluded.set_at", (pattern, kind, str(label or "")[:120], db.now_iso()))
    return pattern


def rules(con):
    return [dict(r) for r in con.execute("SELECT pattern, kind, label, set_at FROM party_rules ORDER BY pattern")]


def link_customers(con, emails):
    """Mark the addresses that are on the customer list. Only the fact "is a customer" is kept: no key, no name. The
    store of the charts is de-identified on purpose, and a table of code names beside addresses would undo that."""
    emails = {str(e).strip().casefold() for e in emails if "@" in str(e)}
    con.execute("DELETE FROM known_customers")
    con.executemany("INSERT OR IGNORE INTO known_customers(addr) VALUES (?)", [(e,) for e in sorted(emails)])
    hit = con.execute("SELECT COUNT(*) FROM people p JOIN known_customers k ON k.addr = p.addr").fetchone()[0]
    return {"listed": len(emails), "in_mailbox": hit}


def rebuild(con, owners, company_domains):
    """The people table, from the messages (not spam, trash or drafts)."""
    owners, company_domains = set(owners or []), set(company_domains or [])
    con.execute("DELETE FROM people")
    stats = {}

    def slot(addr):
        return stats.setdefault(addr, {"n_from": 0, "n_to": 0, "n_auto": 0, "first": None, "last": None, "names": {}})

    def span(s, a, b):
        if a is not None:
            s["first"] = a if s["first"] is None else min(s["first"], a)
        if b is not None:
            s["last"] = b if s["last"] is None else max(s["last"], b)

    def named(s, name, n):
        if name:
            s["names"][name] = s["names"].get(name, 0) + n

    for r in con.execute("SELECT from_addr a, from_name n, COUNT(*) c, SUM(automated) au, MIN(ts) t0, MAX(ts) t1 "
                         "FROM messages WHERE junk = 0 AND draft = 0 AND chat = 0 AND from_addr != '' "
                         "AND direction = 'received' GROUP BY from_addr, from_name"):
        s = slot(r["a"])
        s["n_from"] += r["c"]
        s["n_auto"] += r["au"] or 0
        span(s, r["t0"], r["t1"])
        named(s, r["n"], r["c"])
    for r in con.execute("SELECT x.addr a, x.name n, COUNT(*) c, MIN(m.ts) t0, MAX(m.ts) t1 FROM recipients x "
                         "JOIN messages m ON m.id = x.message_id WHERE m.junk = 0 AND m.draft = 0 AND m.chat = 0 "
                         "AND m.direction = 'sent' GROUP BY x.addr, x.name"):
        s = slot(r["a"])
        s["n_to"] += r["c"]
        span(s, r["t0"], r["t1"])
        named(s, r["n"], r["c"])
    for a in owners:
        slot(a)
    for r in con.execute("SELECT from_addr a, from_name n, COUNT(*) c FROM messages WHERE direction = 'sent' "
                         "AND from_name != '' GROUP BY from_addr, from_name"):
        if r["a"] in owners:
            named(slot(r["a"]), r["n"], r["c"])
    by_addr, by_domain = {}, {}
    for r in con.execute("SELECT pattern, kind, label FROM party_rules"):
        which = by_domain if r["pattern"].startswith("@") else by_addr
        which[r["pattern"].lstrip("@")] = (r["kind"], r["label"] or "")
    customers = {r[0] for r in con.execute("SELECT addr FROM known_customers")}
    rows = []
    for addr, s in stats.items():
        domain = addr.split("@", 1)[1] if "@" in addr else ""
        name = max(s["names"].items(), key=lambda kv: (kv[1], kv[0]))[0] if s["names"] else ""
        label = ""
        if addr in owners:
            kind = "self"
        elif addr in by_addr:
            kind, label = by_addr[addr]
        elif domain in by_domain:
            kind, label = by_domain[domain]
        elif addr in customers:
            kind = "customer"
        elif domain in company_domains:
            kind = "internal"
        elif s["n_from"] and s["n_to"] == 0 and s["n_auto"] >= 0.8 * s["n_from"]:
            kind = "automated"
        else:
            kind = "other"
        rows.append((addr, name[:120], domain, kind, label, s["first"], s["last"], s["n_from"], s["n_to"], s["n_auto"]))
    con.executemany("INSERT INTO people(addr, name, domain, kind, label, first_ts, last_ts, n_from, n_to, n_auto) "
                    "VALUES (?,?,?,?,?,?,?,?,?,?)", rows)
    return len(rows)


def listing(con, kind=None, q=None, limit=50, offset=0, order="total"):
    where, args = ["1=1"], []
    if kind:
        where.append("kind = ?")
        args.append(kind)
    if q:
        low, like = search.low(q), search.like(q)
        where.append(f"(addr LIKE ? ESCAPE '\\' OR {low}(name) LIKE ? ESCAPE '\\' "
                     f"OR {low}(label) LIKE ? ESCAPE '\\')")
        args += [like, like, like]
    by = {"total": "(n_from + n_to) DESC", "recent": "last_ts DESC", "first": "first_ts ASC",
          "name": "lower(name), addr"}.get(order, "(n_from + n_to) DESC")
    total = con.execute(f"SELECT COUNT(*) FROM people WHERE {' AND '.join(where)}", args).fetchone()[0]
    rows = con.execute(f"SELECT * FROM people WHERE {' AND '.join(where)} ORDER BY {by}, addr LIMIT ? OFFSET ?",
                       args + [max(1, min(200, int(limit))), max(0, int(offset))]).fetchall()
    return {"total": total, "people": [dict(r) for r in rows]}


def kinds(con):
    return {r["kind"]: r["n"] for r in con.execute("SELECT kind, COUNT(*) n FROM people GROUP BY kind")}
