"""Made-up sales for the tests of the totals-only level (agg.py): a store built in memory from a list of jobs."""
import datetime as dt
import itertools

import _env  # noqa: F401
import pandas as pd
from zorderz_hub import config
from zorderz_hub.audit import Audit
from zorderz_hub.llm import ModelServer
from zorderz_hub.ops import Hub
from zorderz_hub.pack import load_pack
from zorderz_hub.store import Data

TODAY = "2025-09-15"                    # the day this computer and the asker have, for every test
BUILT = "2025-09-15T02:10:00"           # the store was built that morning
ZIP = {"Northtown": "00011", "Southport": "00012", "Eastvale": "00013", "Westvale": "00014", "Midvale": "00015"}


def job(customer, day="2025-06-10", town="Northtown", product="Garden lamps", dollars=100.0, units=1.0, tags="",
        work="Installation", status="paid", number=None, zip5=None, household=None, guessed=False):
    """One job of one line. guessed: its units are an estimate (a bid for the whole lot), not a count."""
    return dict(customer=customer, day=day, town=town, product=product, dollars=dollars, units=units, tags=tags,
                work=work, status=status, number=number, zip5=zip5, household=household, guessed=guessed)


def people(n, prefix="c", **kw):
    """One job each for n customers."""
    return [job(f"{prefix}{i}", **kw) for i in range(n)]


def ledger(jobs, built=BUILT):
    """store.Data from jobs. Jobs with the same `number` are lines of one invoice."""
    count = itertools.count(1001)
    lines, invoices, customers = [], {}, {}
    for i, j in enumerate(jobs):
        no = str(j["number"] or next(count))
        issued = pd.Timestamp(j["day"])
        lines.append({"line_id": str(i), "invoice_no": no, "customer_key": j["customer"], "issued": issued,
                      "status": j["status"], "description_clean": "", "family": j["product"], "action": j["work"],
                      "families_mentioned": j["product"], "tags": j["tags"], "inferred": "", "work": True, "qty": j["units"],
                      "units": None if j["guessed"] else j["units"], "est_units": j["units"],
                      "est_basis": "lot" if j["guessed"] else "",
                      "line_cents": int(round(j["dollars"] * 100)), "salesperson": "AM", "area": j["town"]})
        invoices.setdefault(no, {"invoice_no": no, "customer_key": j["customer"], "issued": issued, "status": j["status"],
                                 "lead_source": "", "partner": "", "original_source": "", "salesperson": "AM",
                                 "area": j["town"]})
        c = customers.setdefault(j["customer"], {"customer_key": j["customer"], "household_key": None, "is_business": False,
                                                 "jobs": 0, "zip5": "", "account_key": None})
        c["jobs"] += 1
        c["zip5"] = j["zip5"] if j["zip5"] is not None else ZIP.get(j["town"], "")
        c["household_key"] = j["household"] or c["household_key"]
    frame = pd.DataFrame(lines)
    frame["line_cents"] = pd.array(frame["line_cents"], dtype="Int64")
    for c in ("units", "est_units", "qty"):
        frame[c] = pd.to_numeric(frame[c], errors="coerce").astype(float)
    empty = pd.DataFrame()
    meta = {"data_as_of": max(j["day"] for j in jobs)}
    if built is not None:
        meta["built_at"] = built
    return Data(lines=frame, invoices=pd.DataFrame(list(invoices.values())),
                customers=pd.DataFrame(list(customers.values())), lot_parts=empty, unplaced=empty, import_log=empty,
                failures=empty, meta=meta)


_logs = itertools.count(1)


def make_hub(data=None, **settings):
    """A hub over a made-up store, with its own logs and nothing downloaded."""
    config.write_default()
    cfg = config.load()
    home = _env.BASE / "agg" / str(next(_logs))
    cfg.update(check_keys=False, store=str(home / "none.sqlite"), audit_log=str(home / "audit.jsonl"), **settings)
    for part in ("places", "areas", "weather", "zipfacts"):
        cfg[part] = dict(cfg[part], mode="off")
    hub = Hub(cfg, load_pack(cfg["pack_dir"]), ModelServer({"url": "http://127.0.0.1:9"}, token=""), Audit(cfg["audit_log"]))
    hub.data = data
    return hub


def day(text):
    return dt.date.fromisoformat(text)
