"""Stand-ins the readers' tests share: a model that answers what it is told, and a hub without a store."""
import json

import _env
from zorderz_hub import config, ops
from zorderz_hub.pack import load_pack


class FakeLM:
    """The model client: gives back `replies` one by one (a text, a dict written as JSON, an exception to raise, or
    {"_finish": why, "form": reply}) and remembers what it was asked."""
    caption_model = "example-model"
    backup_model = ""

    def __init__(self, *replies):
        self.replies = list(replies)
        self.calls = []
        self.waiting = 0

    def chat_full(self, model, system, user, sampling, schema=None, timeout=None, **kw):
        self.calls.append({"model": model, "system": system, "user": user, "sampling": sampling, "schema": schema,
                           "timeout": timeout, **kw})
        r = self.replies.pop(0) if self.replies else RuntimeError("offline")
        if isinstance(r, Exception):
            raise r
        finish = "stop"
        if isinstance(r, dict) and "_finish" in r:
            finish, r = r["_finish"], r["form"]
        return {"text": r if isinstance(r, str) else json.dumps(r), "ms": 1, "finish": finish}


class Lines:
    """The audit log, kept in memory."""

    def __init__(self):
        self.lines = []

    def write(self, **fields):
        self.lines.append(fields)


def make_hub(lm, **sections):
    """A hub with no store and the example pack; `sections` are laid over its settings ({"notes": {"mode": "on"}})."""
    config.write_default()
    cfg = config.load()
    cfg.update(check_keys=False, store=str(_env.BASE / "no-store.sqlite"), audit_log=str(_env.BASE / "fakes-audit.jsonl"))
    for name in ("places", "areas", "weather", "zipfacts"):
        cfg[name]["mode"] = "off"
    for name, section in sections.items():
        cfg[name] = {**(cfg.get(name) or {}), **section}
    return ops.Hub(cfg, load_pack(cfg["pack_dir"]), lm, Lines())


def block(caller, flag, *own_ops, **kw):
    """The sealed access block the website sends for one part."""
    return {"caller": caller, flag: True, "ops": ["health", *own_ops], "scope": [], "money": False, "by_person": False,
            "line_items": "none", "kiosk": False, "accounts": False, "invoices": "none", "me": None, "compare": False, **kw}


# every op of the hub's own that a part's block must never reach
STORE_OPS = ("ask", "run_spec", "run_v2", "vocab", "invoice", "list_jobs", "search_lines", "data_status", "put_counts",
             "survey_submit", "assistant_turn", "flag")
