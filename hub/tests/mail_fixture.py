"""An invented mailbox for the mail archive's tests, and the archive made from it once for all of them.

Nobody here exists: every person is a placeholder name at a reserved .example domain, every figure and order number is
invented. The file is written the way Google Takeout writes one (.mbox, a "From " line per message, X-Gmail-Labels,
X-GM-THRID), with the broken mail a real mailbox has: no Message-ID, no Date, an unknown charset, HTML only, a
duplicate, a reply that quotes in the "From: / Sent: / To:" style, a forward attached as a message, an inline logo, and
a body line that starts with "From ".

    build(path) -> facts   writes the mailbox and returns what the tests should find in it
    made()                 the mailbox imported, finalized and with its phrases counted (once per run)
"""
import contextlib
import datetime as dt
import functools
import hashlib
import io
import tempfile
import types
import zipfile
from email.message import EmailMessage
from email.utils import format_datetime
from pathlib import Path

import _env

OWNER = "alex@shop.example"
OWNER_OLD = "alex.sample@mail.example"
RILEY = "riley@home.example"                 # a customer
CASEY = "casey@supply.example"               # a vendor
JORDAN = "jordan@shop.example"               # a coworker
ROBIN = "robin.invented@mail.example"        # another customer
NAMES = {OWNER: "Alex Sample", OWNER_OLD: "Alex Sample", RILEY: "Riley Example", CASEY: "Casey Placeholder",
         JORDAN: "Jordan Fictional", ROBIN: "Robin Invented"}
SIG = "Alex Sample\nExample Co\n555-0100"
ZONE = dt.timezone(dt.timedelta(hours=-8))
PRICE_LIST = ["Example Supply price list 2019", "Oak board 12 x 24: $111.50", "Freight is prepaid on orders over $999"]


def tiny_pdf(lines):
    """A one-page PDF whose text is `lines` (enough for pypdf to read back)."""
    def esc(s):
        return s.replace("\\", "\\\\").replace("(", "\\(").replace(")", "\\)")
    content = "BT /F1 12 Tf 72 720 Td " + " ".join(f"({esc(x)}) Tj 0 -16 Td" for x in lines) + " ET"
    objs = ["<< /Type /Catalog /Pages 2 0 R >>", "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R "
            "/Resources << /Font << /F1 5 0 R >> >> >>",
            f"<< /Length {len(content)} >>\nstream\n{content}\nendstream",
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>"]
    out, offs = b"%PDF-1.4\n", []
    for i, o in enumerate(objs, 1):
        offs.append(len(out))
        out += f"{i} 0 obj\n{o}\nendobj\n".encode("latin-1")
    xref = len(out)
    out += f"xref\n0 {len(objs) + 1}\n0000000000 65535 f \n".encode()
    for o in offs:
        out += f"{o:010d} 00000 n \n".encode()
    out += f"trailer\n<< /Size {len(objs) + 1} /Root 1 0 R >>\nstartxref\n{xref}\n%%EOF\n".encode()
    return out


def zipped(members, how=zipfile.ZIP_STORED):
    """A zip (which is what a .docx or an .xlsx is) with these (name, content) members."""
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", how) as z:
        for name, content in members:
            z.writestr(name, content)
    return buf.getvalue()


def tiny_docx(paragraphs):
    return zipped([("word/document.xml", "<w:document><w:body>" + "".join(
        f"<w:p><w:r><w:t>{p}</w:t></w:r></w:p>" for p in paragraphs) + "</w:body></w:document>")])


def tiny_xlsx(sheet, cells):
    return zipped([("xl/workbook.xml", f'<workbook><sheets><sheet name="{sheet}" sheetId="1"/></sheets></workbook>'),
                   ("xl/sharedStrings.xml", "<sst>" + "".join(f"<si><t>{c}</t></si>" for c in cells) + "</sst>")])


PNG = bytes.fromhex("89504e470d0a1a0a0000000d49484452000000010000000108060000001f15c4890000000d4944415478da63fcffff3f03"
                    "00050001a5f645400000000049454e44ae426082")


def slow_text_of(filename, mime, data):
    """For the attachment reader's tests (it runs in the child process): one that never finishes, one that kills its
    process, one that eats memory, one that looks for the hub's keys."""
    import os
    import time
    if filename.startswith("slow"):
        time.sleep(60)
    if filename.startswith("dies"):
        os._exit(3)
    if filename.startswith("eats"):
        return "x" * (8 * 1024 ** 3), "ok"
    if filename.startswith("env"):
        return " ".join(sorted(k for k in os.environ if k.startswith("ZORDERZ_HUB_"))), "ok"
    return "read: " + filename, "ok"


def reader(seconds=60.0, **kw):
    """The importer's attachment reader with slow_text_of in its child: patient with every attachment (a test must not
    depend on how busy its computer is) but the ones that never finish."""
    from zorderz_hub.mail import attach

    class Reader(attach.Reader):
        def __call__(self, filename, mime, data):
            self.seconds = 0.4 if filename.startswith("slow") else seconds
            return super().__call__(filename, mime, data)
    return Reader(worker="mail_fixture:slow_text_of", **kw)


def plain(i, body="hello", mid="", subject=None, frm=CASEY, to=OWNER, labels=None, blank=True, line=None, extra=()):
    """One message as mailbox bytes with Takeout's own From line (or `line`), by hand, for the import's edge cases."""
    head = [line or f"From 1{i:018d}@xxx Mon Jan 01 00:00:{i % 60:02d} +0000 2024",
            f"From: {NAMES.get(frm, '')} <{frm}>", f"To: {to}", f"Subject: {subject or 'Note %d' % i}",
            f"Date: Mon, 01 Jan 2024 00:00:{i % 60:02d} +0000"]
    if mid is not None:
        head.append(f"Message-ID: <{mid or 'p%d@note.example' % i}>")
    if labels:
        head.append("X-Gmail-Labels: " + ",".join(labels))
    head += list(extra)
    return ("\n".join(head) + "\n\n" + body + "\n" + ("\n" if blank else "")).encode()


def when(y, mo, d, h=9, mi=0):
    return dt.datetime(y, mo, d, h, mi, tzinfo=ZONE)


def make(frm, to, subject, body, date, mid=None, thrid=None, labels=None, cc=None, reply_to=None, refs=None, html=None,
         atts=None, headers=None, date_header=True):
    def said(a):
        return f"{NAMES[a]} <{a}>" if a in NAMES else a
    m = EmailMessage()
    m["From"] = said(frm)
    m["To"] = ", ".join(said(t) for t in to)
    if cc:
        m["Cc"] = ", ".join(said(t) for t in cc)
    m["Subject"] = subject
    if date_header:
        m["Date"] = format_datetime(date)
    if mid:
        m["Message-ID"] = f"<{mid}>"
    if reply_to:
        m["In-Reply-To"] = f"<{reply_to}>"
    if refs:
        m["References"] = " ".join(f"<{r}>" for r in refs)
    if thrid:
        m["X-GM-THRID"] = str(thrid)
    if labels:
        m["X-Gmail-Labels"] = ",".join(labels)
    for k, v in (headers or {}).items():
        m[k] = v
    if html is not None and body is None:
        m.set_content(html, subtype="html")
    else:
        m.set_content(body)
        if html is not None:
            m.add_alternative(html, subtype="html")
    for a in atts or []:
        if a.get("message") is not None:
            m.add_attachment(a["message"])
        elif a.get("inline"):
            m.add_attachment(a["data"], maintype=a["type"][0], subtype=a["type"][1], filename=a["name"],
                             disposition="inline", cid="<logo@shop.example>")
        else:
            m.add_attachment(a["data"], maintype=a["type"][0], subtype=a["type"][1], filename=a["name"])
    return m.as_bytes()


def quoting(text, quoted_from, quoted_date, quoted):
    q = "\n".join("> " + x for x in quoted.split("\n"))
    return f"{text}\n\nOn {quoted_date} {quoted_from} wrote:\n{q}\n"


def sent_body(name, middle, close="Thanks,", greet="Hi"):
    return f"{greet} {name},\n\n{middle}\n\nPlease write back if anything here is unclear.\n\n{close}\nAlex\n\n{SIG}\n"


def build(path):
    """Write the mailbox. Returns facts the tests check against."""
    out, n = [], [0]

    def add(raw, date, escape=True):
        n[0] += 1
        lines = raw.replace(b"\r\n", b"\n").split(b"\n")
        if escape:
            lines = [(b">" + x) if x.startswith(b"From ") else x for x in lines]
        stamp = date.astimezone(dt.timezone.utc).strftime("%a %b %d %H:%M:%S +0000 %Y")
        out.append(f"From {1600000000000 + n[0]}@xxx {stamp}\n".encode() + b"\n".join(lines).rstrip(b"\n") + b"\n\n")

    def post(frm, to, subject, body, date, *a, **kw):
        add(make(frm, to, subject, body, date, *a, **kw), date)

    # --- a customer's quote, four messages, conversation 1001
    q1 = "Hi Alex, could you quote a foldaway desk for our hallway? The space is 12 x 24.\nThanks, Riley"
    post(RILEY, [OWNER], "Desk quote", q1 + "\n", when(2019, 3, 4, 9, 12), "m1@home.example", 1001, ["Inbox", "Important"])
    b2 = sent_body("Riley", "Thanks for writing. The foldaway desk for a 12 x 24 space comes to $1,111 delivered.")
    post(OWNER, [RILEY], "Re: Desk quote",
         quoting(b2.rstrip(), "Riley Example <riley@home.example>", "Mon, Mar 4, 2019 at 9:12 AM", q1),
         when(2019, 3, 4, 11, 30), "m2@shop.example", 1001, ["Sent"], reply_to="m1@home.example")
    post(RILEY, [OWNER], "Re: Desk quote",
         quoting("That works for us. Please go ahead.\nRiley", "Alex Sample <alex@shop.example>",
                 "Mon, Mar 4, 2019 at 11:30 AM", b2.rstrip()),
         when(2019, 3, 5, 8, 0), "m3@home.example", 1001, ["Inbox"], reply_to="m2@shop.example")
    post(OWNER, [RILEY], "Re: Desk quote",
         sent_body("Riley", "Great, you are on the calendar. I'll phone you Thursday morning to measure."),
         when(2019, 3, 5, 8, 45), "m4@shop.example", 1001, ["Sent"], cc=[JORDAN], reply_to="m3@home.example")

    # --- a vendor changes shipping terms: a PDF price list; a reply that quotes below "From: / Sent: / To:" lines
    b5 = "Alex, starting July 1 freight is prepaid only on orders over $999. The price list is attached.\nCasey"
    post(CASEY, [OWNER], "New shipping terms and 2019 price list", b5 + "\n", when(2019, 6, 10, 10, 0),
         "m5@supply.example", 1002, ["Inbox"], atts=[{"data": tiny_pdf(PRICE_LIST), "type": ("application", "pdf"),
                                                      "name": "Example price list 2019.pdf"}])
    b6 = sent_body("Casey", "Thanks for the notice. Can you hold the old terms for the order I placed last week?")
    post(OWNER, [CASEY], "Re: New shipping terms and 2019 price list", b6, when(2019, 6, 10, 12, 0), "m6@shop.example",
         1002, ["Sent"], reply_to="m5@supply.example")
    b7 = ("Yes, last week's order ships under the old terms.\nCasey\n\nFrom: Alex Sample <alex@shop.example>\n"
          "Sent: Monday, June 10, 2019 12:00 PM\nTo: Casey Placeholder\n"
          "Subject: Re: New shipping terms and 2019 price list\n\n" + b6)
    post(CASEY, [OWNER], "RE: New shipping terms and 2019 price list", b7, when(2019, 6, 11, 7, 30),
         "m7@supply.example", 1002, ["Inbox"], reply_to="m6@shop.example")

    # --- a coworker
    post(JORDAN, [OWNER], "Schedule for Thursday", "Alex, the Thursday delivery moved to 10am.\nJordan\n",
         when(2020, 1, 15, 8, 0), "m8@shop.example", 1003, ["Inbox"])
    post(OWNER, [JORDAN], "Re: Schedule for Thursday", "Hi Jordan,\n\nGot it. I'll phone you first.\n\nThanks,\nAlex\n",
         when(2020, 1, 15, 8, 30), "m9@shop.example", 1003, ["Sent"], reply_to="m8@shop.example")

    # --- automatic mail
    post("Example Promo <noreply@promo.example>", [OWNER], "Weekend deals on tools", None, when(2019, 11, 25, 6, 0),
         "m10@promo.example", 1004, ["Inbox", "Category Promotions"],
         html="<html><head><style>p{color:red}</style></head><body><p>Half off every clamp this weekend.</p></body>"
              "</html>", headers={"List-Unsubscribe": "<mailto:unsub@promo.example>"})
    for k, (mo, num, amt) in enumerate(((2, "1001", "11.50"), (3, "1002", "12.25"))):
        post("Example Parts Billing <billing@parts.example>", [OWNER], f"Your receipt #{num}",
             f"Total charged: ${amt}\nOrder {num}\n", when(2020, mo, 1, 7, 0), f"m1{k + 1}@parts.example", 1005 + k,
             ["Inbox", "Category Updates"], headers={"Precedence": "bulk"})

    # --- spam, a draft, a chat
    post("winner@lottery.example", [OWNER], "You won the foldaway lottery", "Claim your foldaway prize now.\n",
         when(2020, 5, 5), "m13@lottery.example", 1007, ["Spam"])
    post(OWNER, [RILEY], "Follow up", "Hi Riley,\n\nJust checking in on the foldaway desk.\n", when(2020, 5, 6),
         "m14@shop.example", 1008, ["Drafts"])
    post(JORDAN, [OWNER], "Chat with Jordan", "lunch? the noodle place by the foldaway shop\n", when(2020, 5, 7),
         "m15@shop.example", 1009, ["Chat"])

    # --- HTML only, with a quoted block and a script; a subject with an accent and a dash
    html16 = ("<html><body><p>Hello Alex,</p><p>The remote of the reading lamp stopped working after the storm.</p>"
              "<blockquote>You said the warranty covers the remote.</blockquote><script>steal()</script></body></html>")
    post(ROBIN, [OWNER], "Lamp remote – café corner", None, when(2020, 7, 20, 9, 0), "m16@mail.example", None,
         ["Inbox"], html=html16)
    post(OWNER, [ROBIN], "Re: Lamp remote – café corner",
         sent_body("Robin", "Sorry about that. The warranty covers the lamp and the remote. I'll phone you Friday to "
                            "arrange the swap."),
         when(2020, 7, 20, 12, 0), "m17@shop.example", None, ["Sent"], reply_to="m16@mail.example",
         refs=["m16@mail.example"])

    # --- no Message-ID, no Date: the mailbox's own From line dates it; a body line that starts with "From "
    add(make(ROBIN, [OWNER], "Old note", "Thanks for the visit.\n\nFrom the window you can see the new shelf.\nRobin\n",
             when(2018, 2, 2), None, 1010, ["Inbox"], date_header=False), when(2018, 2, 2, 10, 0))
    # --- the first message again (a second export): a duplicate
    post(RILEY, [OWNER], "Desk quote", q1 + "\n", when(2019, 3, 4, 9, 12), "m1@home.example", 1001, ["Inbox", "Important"])
    # --- an unknown charset with a cp1252 byte
    add(b"From: Riley Example <riley@home.example>\nTo: alex@shop.example\nSubject: Corner measurements\n"
        b"Date: Tue, 06 Aug 2019 10:00:00 -0500\nMessage-ID: <m20@home.example>\nX-GM-THRID: 1011\n"
        b"X-Gmail-Labels: Inbox\nContent-Type: text/plain; charset=\"x-unknown\"\nContent-Transfer-Encoding: 8bit\n\n"
        b"Caf\xe9 corner measurements are 11 x 11.\nA line that is not a new message:\n"
        b"From casey@supply.example Mon Jun 10 10:00:00 2019\nRiley\n",
        dt.datetime(2019, 8, 6, 15, 0, tzinfo=dt.timezone.utc), escape=False)

    # --- a forward: a message attached to a message, a Word file, and an inline logo
    inner = EmailMessage()
    inner["From"] = "Casey Placeholder <casey@supply.example>"
    inner["To"] = "alex@shop.example"
    inner["Subject"] = "Finish spec"
    inner["Date"] = format_datetime(when(2020, 9, 1))
    inner.set_content("The outdoor finish must be a clear matte varnish.\n")
    docx = tiny_docx(["Delivery checklist", "Confirm the door code with the customer before arrival"])
    word = ("application", "vnd.openxmlformats-officedocument.wordprocessingml.document")
    post(OWNER, [JORDAN], "Fwd: Finish spec", "Hi Jordan,\n\nSee the attached spec and checklist.\n\nBest,\nAlex\n",
         when(2020, 9, 2, 14, 0), "m21@shop.example", 1012, ["Sent"],
         atts=[{"message": inner}, {"data": docx, "type": word, "name": "Delivery checklist.docx"},
               {"data": PNG, "type": ("image", "png"), "name": "logo.png", "inline": True}])
    # --- a spreadsheet, a zip and a text file
    sheet = ("application", "vnd.openxmlformats-officedocument.spreadsheetml.sheet")
    post(CASEY, [OWNER], "Order confirmation 1111", "Alex, confirmation attached.\nCasey\n", when(2020, 10, 5, 9, 0),
         "m22@supply.example", 1013, ["Inbox"],
         atts=[{"data": tiny_xlsx("Order", ["Oak board 12x24", "Hinge set 111"]), "name": "order-1111.xlsx",
                "type": sheet},
               {"data": zipped([("IMG_0001.jpg", b"x"), ("IMG_0002.jpg", b"x")]), "type": ("application", "zip"),
                "name": "photos.zip"},
               {"data": b"Leave the crates at the side door.\n", "type": ("text", "plain"), "name": "notes.txt"}])

    # --- the owner's everyday sent mail: the phrases, greetings and sign-offs the style counts
    plan = [
        (RILEY, "The new shelves are in. I'll phone you Monday to go over the drawer.", "Thanks,", "Hi", (2019, 4, 2)),
        (ROBIN, "Your lamp arrived. I'll phone you Tuesday to go over the bracket.", "Thanks,", "Hi", (2019, 5, 7)),
        (CASEY, "The last board had a knot. I'll phone you Wednesday to go over the stock.", "Thanks,", "Hi",
         (2019, 7, 9)),
        (RILEY, "The hinge is on order and should land next week.", "Thanks,", "Hi", (2019, 8, 13)),
        (ROBIN, "The remote needs a new battery cover and that is on its way.", "Best,", "Hello", (2019, 9, 17)),
        (JORDAN, "The van is booked for the big delivery and the ramp is fixed.", "Thanks,", "Hi", (2019, 10, 22)),
        (RILEY, "The second desk went out clean. I'll phone you Friday to go over the finish.", "Thanks,", "Hi",
         (2020, 2, 4)),
        (CASEY, "We are low on castors again so please send two boxes.", "Best,", "Hi", (2020, 3, 10)),
        (ROBIN, "The corner shelf is done and the lamp is quiet now.", "Thanks,", "Hello", (2020, 4, 14)),
        (RILEY, "The spare drawer is ready for pickup at the shop.", "Thanks,", "Hi", (2020, 6, 16)),
        (CASEY, "The invoice for the boards matches what we received.", "Thanks,", "Hi", (2021, 1, 12)),
        (ROBIN, "The spring visit is booked. I'll phone you Thursday to go over the shelves.", "Best,", "Hi",
         (2021, 3, 9)),
    ]
    for k, (to, middle, close, greet, (y, mo, d)) in enumerate(plan):
        post(OWNER, [to], f"Update {k + 1}", sent_body(NAMES[to].split()[0], middle, close, greet),
             when(y, mo, d, 16, 5), f"s{k + 1}@shop.example", 2000 + k, ["Sent"])
    # --- three from the owner's older address
    for k in range(3):
        post(OWNER_OLD, [RILEY], f"Estimate {k + 1}",
             f"Hi Riley,\n\nEstimate number {k + 1} is on its way.\n\nThanks,\nAlex\n", when(2018, 5, 1 + k),
             f"o{k + 1}@mail.example", 3000 + k, ["Sent"])

    Path(path).write_bytes(b"".join(out))
    return {"written": n[0], "unique": n[0] - 1,
            # the quote (2), the vendor, the coworker, the lamp, the forward, the plan, the old address
            "sent": 2 + 1 + 1 + 1 + 1 + len(plan) + 3}


@functools.lru_cache(maxsize=None)
def made():
    """The invented mailbox, imported once: .mbox, .sha, .facts, .folder, .db, .imported, .finalized, .style, and
    .con() for a connection that closes itself."""
    from zorderz_hub.mail import db, ingest, style
    base = Path(tempfile.mkdtemp(prefix="mail-", dir=_env.BASE))
    mbox = base / "export" / "All mail Including Spam and Trash.mbox"
    mbox.parent.mkdir()
    facts = build(mbox)
    folder = base / "archive"
    folder.mkdir()
    dbfile = folder / "mail.sqlite"
    imported = ingest.import_file(dbfile, mbox, say=None)
    finalized = ingest.finalize(dbfile, {})
    with contextlib.closing(db.connect(dbfile, write=True)) as con:
        counted = style.build(con)
    return types.SimpleNamespace(mbox=mbox, sha=hashlib.sha256(mbox.read_bytes()).hexdigest(), facts=facts,
                                 folder=folder, db=dbfile, imported=imported, finalized=finalized, style=counted,
                                 con=lambda: contextlib.closing(db.connect(dbfile)))


# ------------------------------------------------------------------------------------------ a hub that has the archive
MAIL_OPS = ["mail_status", "mail_search", "mail_ask", "mail_answer", "mail_message", "mail_thread", "mail_attachment",
            "mail_people", "mail_style", "mail_stats"]
READER = {"caller": "ui", "mail_only": True, "ops": ["health"] + MAIL_OPS, "kiosk": False}
ALEX, SAM, STRANGER = "wp_7", "wp_1", "wp_9"           # the two on the hub's list, and somebody who isn't
TODAY = "2026-11-12"


class FakeModel:
    """The local model server's stand-in: it gives `replies` one after another, then it is down."""
    spec_model, backup_model, caption_model = "main-model", "backup-model", "backup-model"

    def __init__(self, replies=()):
        self.replies, self.prompts, self.asked = list(replies), [], []

    def models(self):
        return ["main-model", "backup-model"]

    def chat_full(self, model, system, user, sampling, schema=None, timeout=None, tool_calls=False):
        self.prompts.append((system, user))
        self.asked.append(model)
        r = self.replies.pop(0) if self.replies else RuntimeError("offline")
        if isinstance(r, Exception):
            raise r
        return {"text": r, "ms": 3, "finish": "stop"}


def hub_with(readers=(ALEX, SAM), lm=None, path=None, **mail):
    """A hub whose archive is the invented one, on, with these readers. `path`: the settings file it reads instead."""
    from zorderz_hub import config, ops
    from zorderz_hub.audit import Audit
    from zorderz_hub.pack import load_pack
    cfg = config.load(path or _env.BASE / "no-settings.json")
    if path is None:
        cfg.pop("_path")
    cfg.update(check_keys=False, store=str(_env.BASE / "no-store.sqlite"),
               audit_log=str(_env.BASE / "mail-audit.jsonl"))
    for part in ("places", "areas", "weather", "zipfacts"):
        cfg[part]["mode"] = "off"
    cfg["mail"].update({"dir": str(made().folder), **({} if path else {"mode": "on", "readers": list(readers)}), **mail})
    return ops.Hub(cfg, load_pack(cfg["pack_dir"]), lm or FakeModel(), Audit(cfg["audit_log"]))


def call(hub, op, user=ALEX, access=READER, **body):
    """One request as the sealed server hands it over; the reply must be one it can seal."""
    import json
    out = hub.dispatch({"op": op, "user": user, "today": TODAY, "access": access, **body})
    json.dumps(out, allow_nan=False)
    return out


def collect(hub, asked, user=ALEX, seconds=60):
    """The answer the model was writing for an ask()."""
    import time
    end = time.time() + seconds
    while time.time() < end:
        got = call(hub, "mail_answer", user=user, job=asked["job"])["data"]
        if got["state"] != "writing":
            return got
        time.sleep(0.02)
    raise AssertionError("the answer never arrived")
