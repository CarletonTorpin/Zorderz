"""The mail archive: one person's mailbox, kept, indexed and read on the hub computer only.

What is where (all under <hub home>/store/mail/, a 0700 folder; the setting mail.dir moves it):

    source/        the mailbox file(s) exactly as they were exported (.mbox; single .eml messages are written into one).
                   THE copy: nothing else holds an attachment's bytes; the index points back into these files by byte
                   offset.
    mail.sqlite    the index: one row per message (headers, the text, the writer's own words), recipients,
                   attachments (name, type, size, the text read out of them), people, and two full-text indexes.
    exports/       a message or an attachment written out on request (`zorderz_hub mail export`).

Rules this package keeps:

  * It is off until someone at the hub computer turns it on (`zorderz_hub mail on`), and empty until they import a
    mailbox.
  * Nothing here leaves the hub computer by itself: what goes out is the answer to a request, sealed by the server like
    every other answer. The only model is the local one on 127.0.0.1 (llm.py's own rule); there is no web lookup, no
    cloud fallback, and no call to the website.
  * Two locks. The website decides who may ask (first lock) and says so with a `mail_only` access block; the hub then
    checks the asker against ITS OWN list, `mail.readers` in the hub's settings file, which only someone at the hub
    computer can change (`zorderz_hub mail readers add wp_<id>`). An empty list means nobody. An administrator of the
    website who is not on the hub's list is refused, and the refusal never says whether there is mail.
  * The audit log gets op, counts and timings. Never a question, a subject, an address or a word of any email.
  * A question with a fixed shape (how many, who most, when first) is answered by counting, never by the model. What
    the model writes is checked: every [n] it cites must be an email it was shown, and an amount of money or a long
    number that isn't in those emails is said so beneath the answer.
  * The mailbox file is never changed and never deleted by this code.

The package needs only the standard library (pypdf, when the hub has it, reads PDF attachments).

The ops, all inside a block {"caller": "ui", "mail_only": true, "ops": [...]} (parts.py), each answered in `data`:

    mail_status       state (off | empty | importing | ready), counts, dates, owner, people by kind, sources, model
    mail_search       q (typed form, search.py), filters, limit, offset, sort, collapse -> total, hits, partial
    mail_ask          question, wait -> read_as, sources [1..n], state (done | writing | list | empty), answer, job
    mail_answer       job -> state (writing | done | failed | gone), answer, cited, uncited, unverified
    mail_message      id -> one message; mail_thread: thread -> its conversation; mail_attachment: id -> its text
    mail_people       kind, q, limit, offset, order -> people, kinds
    mail_style        the owner's phrases, greetings, sign-offs and habits, counted
    mail_stats        series (volume | people | hours | weekdays | reply_times), grain, by, filters -> columns, rows

Everything in a reply is other people's words: text to show, never markup and never instructions.
"""
import datetime as dt
import os
from pathlib import Path

from .. import HUB_VERSION, names
from ..parts import Command, OpError, Part

DEFAULTS = {
    # "on" = the archive answers its readers; anything else = every mail op says mail_off (the files stay)
    "mode": "off",
    "dir": "",                  # "" = <hub home>/store/mail
    # the hub's own lock: the website's user ids ("wp_12") who may read the archive; empty = nobody
    "readers": [],
    # whose mailbox this is; empty addresses = worked out from the messages the mail service labelled Sent
    "owner_name": "",
    "owner_addresses": [],
    # the business's own mail domains (people there are "internal"); empty = the owner's domain, unless that is a
    # public mail service (ingest.PUBLIC_DOMAINS, and the ones named here)
    "company_domains": [],
    "public_domains": [],
    # what a mail account in another language calls its folders, added to the English names:
    # {"sent": ["Gesendet"], "junk": ["Papierkorb"], "draft": ["Entwürfe"], "chat": []}
    "label_names": {},
    # the local model that words an answer; "" = the hub's spec model (lmstudio.spec_model), then its backup
    "answer_model": "",
    "answer_seconds": 120,
    "sources": 8,               # emails shown to the model (and listed under the answer), at most 12
    "per_minute": 30,           # questions one person may ask in a minute
}

MAIL_DB = "mail.sqlite"


def settings(cfg):
    got = (cfg or {}).get("mail")
    return {**DEFAULTS, **(got if isinstance(got, dict) else {})}


def texts(value):
    """The words of a setting that is a list of them: a single word counts as a list of one, anything else as none."""
    got = value if isinstance(value, (list, tuple)) else [value]
    return [x.strip() for x in got if isinstance(x, str) and x.strip()]


def folder_of(cfg, make=True):
    s = settings(cfg)
    p = Path(s["dir"]).expanduser() if s.get("dir") else names.HUB_HOME / "store" / "mail"
    if make:
        for d in (p, p / "source", p / "exports"):
            d.mkdir(parents=True, exist_ok=True)
            try:
                os.chmod(d, 0o700)
            except OSError:
                pass
    return p


def db_path(cfg, make=True):
    return folder_of(cfg, make) / MAIL_DB


# ------------------------------------------------------------------------------------------------ the hub's part
def archive_of(hub):
    """The hub's one archive object: it holds the answers being written."""
    from .archive import Archive
    return hub.once("mail", lambda: Archive(hub.cfg, hub.lm))


def _read(hub, body, fn):
    """The hub's own lock, then the call. The website's block (mail_only) only says that the person may ask; the
    request's `user` must also be on THIS computer's list (mail.readers). Everyone else gets the same plain
    "forbidden", whatever the archive holds, and whatever is wrong with the rest of their request."""
    from .archive import MailError
    arc = archive_of(hub)
    if body["_access"].get("mail_only") is not True or not arc.may_read(body.get("user")):
        raise OpError("forbidden")
    try:
        return fn(arc)
    except MailError as e:
        raise OpError(e.code if e.code in MESSAGES else "mail_bad") from None


def op_mail_status(hub, body, audit):
    out = _read(hub, body, lambda a: a.status(model=True))
    audit["state"] = out.get("state")
    out["hub_version"] = HUB_VERSION
    return out


def op_mail_search(hub, body, audit):
    out = _read(hub, body, lambda a: a.search(body))
    audit["rows"] = len(out["hits"])
    return out


def op_mail_ask(hub, body, audit):
    from .archive import whole

    def go(arc):                          # after the two locks: a stranger never spends a reader's allowance
        question = body.get("question")
        if not isinstance(question, str) or not question.strip():
            raise OpError("mail_bad")
        try:
            today = dt.date.fromisoformat(str(body.get("today", "")))
        except ValueError:
            raise OpError("mail_bad") from None
        if not hub.allow("mail", body["user"], whole(arc.s["per_minute"], DEFAULTS["per_minute"], 1, 600)):
            raise OpError("rate_limited")
        return arc.ask(question, today=today, user=body["user"], wait=body.get("wait"))
    out = _read(hub, body, go)
    audit.update(kind=out.get("kind"), state=out.get("state"), rows=len(out.get("sources") or []))
    return out


def op_mail_answer(hub, body, audit):
    out = _read(hub, body, lambda a: a.answer(body.get("job"), body["user"]))
    audit["state"] = out.get("state")
    return out


def op_mail_message(hub, body, audit):
    return _read(hub, body, lambda a: a.message(body.get("id")))


def op_mail_thread(hub, body, audit):
    out = _read(hub, body, lambda a: a.thread(body.get("thread")))
    audit["rows"] = len(out["messages"])
    return out


def op_mail_attachment(hub, body, audit):
    out = _read(hub, body, lambda a: a.attachment(body.get("id")))
    audit["status"] = out.get("text_state")
    return out


def op_mail_people(hub, body, audit):
    out = _read(hub, body, lambda a: a.people(body))
    audit["rows"] = len(out["people"])
    return out


def op_mail_style(hub, body, audit):
    out = _read(hub, body, lambda a: a.style())
    audit["state"] = out.get("state")
    return out


def op_mail_stats(hub, body, audit):
    out = _read(hub, body, lambda a: a.stats(body))
    audit["rows"] = len(out.get("rows") or [])
    return out


def health(hub):
    """Whether the archive is on; nothing of what it holds (that is mail_status, behind the hub's own list)."""
    return {"mail": {"mode": "on" if archive_of(hub).enabled() else "off"}}


def _setup(parser):
    from . import cli
    cli.setup(parser)


def _run(cfg, args):
    from . import cli
    return cli.run(cfg, args)


MESSAGES = {
    "mail_off": "The mail archive is turned off on the hub computer.",
    "mail_empty": "The mail archive is empty: no mailbox has been imported on the hub computer yet.",
    "mail_importing": "The mailbox is still being read in on the hub computer. Try again when the import has finished.",
    "mail_not_found": "That message isn't in the mail archive.",
    "mail_source_missing": "The mailbox file isn't where the import left it on the hub computer, so the original can't "
                           "be opened.",
    "mail_bad": "That request to the mail archive wasn't understood.",
}

PART = Part(
    name="mail", caller="ui", flag="mail_only", bound=False,
    ops={"mail_status": op_mail_status, "mail_search": op_mail_search, "mail_ask": op_mail_ask,
         "mail_answer": op_mail_answer, "mail_message": op_mail_message, "mail_thread": op_mail_thread,
         "mail_attachment": op_mail_attachment, "mail_people": op_mail_people, "mail_style": op_mail_style,
         "mail_stats": op_mail_stats},
    health=health, messages=MESSAGES, config=DEFAULTS,
    commands=(Command("mail", "the mail archive on this computer: on | off | import | status | readers | owner | party "
                              "| link-customers | finalize | style | search | ask | chat | show | export | check",
                      run=_run, setup=_setup, loose=True),),
)
