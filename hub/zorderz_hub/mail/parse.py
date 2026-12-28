"""One raw message -> the fields the index keeps.

Real mailboxes are full of broken mail: wrong charsets, dates with no zone, headers folded in the middle of a word,
HTML with no plain part. Nothing here raises on a message: a field that can't be read comes back empty and the
message's `flags` say what was wrong, so the import never loses a message without counting it.
"""
import datetime as dt
import email
import email.header
import email.policy
import email.utils
import hashlib
import re
import time
from html.parser import HTMLParser

MAX_BODY = 400_000          # characters of one message's text kept in the index
MAX_HEADER = 20_000         # characters of one header line read (decoding is quadratic in its encoded words)
MAX_ADDRESSES = 500         # people read from one To / Cc line
MAX_HTML = 3_000_000        # characters of one HTML part turned into text
HTML_SECONDS = 8
_WS = re.compile(r"[ \t\u00a0\u200b\u200c\u200d\ufeff]+")
_SUBJECT_PREFIX = re.compile(r"^\s*(?:(?:re|fw|fwd|aw|wg|sv|tr)\s*(?:\[\d+\]\s*)?[:：]\s*)+", re.I)

AUTO_LOCAL = re.compile(r"^(?:no[-_.]?reply|do[-_.]?not[-_.]?reply|donotreply|mailer-daemon|postmaster|bounces?|"
                        r"notifications?|notify|alerts?|newsletter|news|updates?|mailer|automated|auto[-_.]?confirm|"
                        r"receipts?|billing[-_.]?noreply|marketing|promo(?:tions)?)(?:[+._-].*)?$", re.I)
AUTO_LABELS = {"category promotions", "category social", "category updates", "category forums"}

# Google Takeout's own separator ("From 1789...@xxx Tue Sep 03 20:25:21 +0000 2024"). Only a message under such a line has
# its labels and its conversation number believed: Takeout writes those headers itself, above everything the sender
# wrote. In any other mailbox file they are what a stranger typed, and "Sent" would make a stranger the owner.
TAKEOUT_FROM = re.compile(rb"^From \d{6,}@xxx (?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ")

# What the mail service calls the folders that mean something here, in lower case. An account in another language
# exports its own names ("Papierkorb"): the setting mail.label_names adds them (see label_names below).
SYSTEM_LABELS = {"sent": ("sent",), "junk": ("spam", "trash"), "draft": ("draft", "drafts"), "chat": ("chat",)}


def label_names(extra=None):
    """SYSTEM_LABELS with a business's own names added: {"sent": ["Gesendet"], "junk": ["Papierkorb"], ...}."""
    out = {k: set(v) for k, v in SYSTEM_LABELS.items()}
    if isinstance(extra, dict):
        for k in out:
            more = extra.get(k)
            for name in more if isinstance(more, (list, tuple)) else ([more] if isinstance(more, str) else []):
                if isinstance(name, str) and name.strip():
                    out[k].add(name.strip().casefold())
    return out


# ------------------------------------------------------------------------------------------------------- headers
def header(msg, name):
    """One header as text: encoded words decoded, folding removed. '' when absent or unreadable."""
    try:
        raw = msg.get(name)
    except Exception:
        return ""
    if raw is None:
        return ""
    raw = str(raw)[:MAX_HEADER]
    try:
        parts = email.header.decode_header(raw)
    except Exception:
        return _one_line(str(raw))
    out = []
    for text, charset in parts:
        if isinstance(text, bytes):
            out.append(decode(text, charset))
        else:
            out.append(text)
    return _one_line("".join(out))


def _one_line(text):
    return _WS.sub(" ", str(text).replace("\r", " ").replace("\n", " ")).strip()


def decode(data, charset=None):
    """Bytes as text: the charset they claim, then the likely ones; never an error."""
    for cs in (charset, "utf-8", "cp1252"):
        if not cs:
            continue
        try:
            return data.decode(cs)
        except (LookupError, UnicodeDecodeError, ValueError):
            continue
    return data.decode("latin-1", errors="replace")


_ADDR = re.compile(r"^[^@\s<>\"',;]+@[^@\s<>\"',;]+\.[^@\s<>\"',;]+$")
_ADDRESS_MARK = re.compile(r'"(?:[^"\\]|\\.)*"|\\.|[(),;]', re.S)          # a quoted name, a comment's ends, an entry's end
_ANGLE = re.compile(r"<\s*([^<>\s]+)\s*>[\s>]*$")
MAX_ENTRY = 1_000           # characters of one entry of an address line; the address stands at its end


def _is_address(text):
    return len(text) <= 254 and bool(_ADDR.match(text))


def _entries(raw):
    """The entries of one address line, in one pass: split at every comma and semicolon outside quotes and comments."""
    start = depth = 0
    for m in _ADDRESS_MARK.finditer(raw):
        if m[0] == "(":
            depth += 1
        elif m[0] == ")":
            depth = max(0, depth - 1)
        elif m[0] in (",", ";") and not depth:
            yield raw[start:m.start()]
            start = m.end()
    yield raw[start:]


def _entry(text):
    """(display name, address) of one entry. The address between < and > is the address, whatever the name in front of it
    looks like: `info@shop.example <info@shop.example>` is everyday mail, and the library reads nothing from it."""
    text = text[-MAX_ENTRY:]
    try:
        name, addr = email.utils.parseaddr(text)
    except Exception:
        name, addr = "", ""
    m = _ANGLE.search(text)
    if m and m[1].casefold() != (addr or "").casefold() and _is_address(m[1]):
        name, addr = text[:m.start()].rstrip(" <"), m[1]
    return name or "", (addr or "").strip().casefold()


def addresses(msg, *names):
    """[(display name, address)] of the named headers, in order, no address twice. Addresses are lower-case. The library
    is handed one entry at a time: given a whole line it takes minutes over a long hostile one (it joins a group's
    members one by one), and it drops everybody on the line when a single entry is badly written."""
    out, seen, read = [], set(), 0
    for name in names:
        try:
            raws = [str(v)[:MAX_HEADER * 10] for v in (msg.get_all(name) or [])[:20]]
        except Exception:
            continue
        for entry in (e for raw in raws for e in _entries(raw)):
            read += 1
            if len(out) >= MAX_ADDRESSES or read > MAX_ADDRESSES * 4:
                return out
            disp, addr = _entry(entry)
            if addr in seen or not _is_address(addr):
                continue
            seen.add(addr)
            try:
                disp = "".join(decode(t, c) if isinstance(t, bytes) else t
                               for t, c in email.header.decode_header(disp[:500]))
            except Exception:
                pass
            disp = _one_line(disp).strip("'\" ")
            if disp.casefold() == addr:
                disp = ""
            out.append((disp[:120], addr))
    return out


def clean_id(value):
    """A Message-ID as we key on it: the text between < and >."""
    m = re.search(r"<([^<>\s]+)>", str(value or ""))
    return (m.group(1) if m else _one_line(value or "")).strip()[:300]


def subject_norm(subject):
    s = str(subject or "")
    while True:
        t = _SUBJECT_PREFIX.sub("", s)
        if t == s:
            break
        s = t
    return _WS.sub(" ", s).strip().casefold()


# --------------------------------------------------------------------------------------------------------- dates
_FROM_LINE_DATE = re.compile(rb"(Mon|Tue|Wed|Thu|Fri|Sat|Sun) (Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec) "
                             rb"+(\d{1,2}) (\d{1,2}):(\d{2})(?::(\d{2}))?(?: ([+-]\d{4}))? (\d{4})")
_MONTHS = {m: i + 1 for i, m in enumerate("Jan Feb Mar Apr May Jun Jul Aug Sep Oct Nov Dec".split())}


def _sane(d):
    return d is not None and 1985 <= d.year <= dt.datetime.now(dt.timezone.utc).year + 1


def _to_dt(text):
    try:
        d = email.utils.parsedate_to_datetime(str(text))
    except Exception:
        return None, False
    if d is None:
        return None, False
    zoned = d.tzinfo is not None
    if not zoned:
        d = d.replace(tzinfo=dt.timezone.utc)
    try:
        d.astimezone(dt.timezone.utc)
    except (OverflowError, ValueError, OSError):
        return None, False
    return (d, zoned) if _sane(d) else (None, False)


def message_date(msg, from_line=b""):
    """(epoch seconds, UTC ISO, the writer's wall-clock 'YYYY-MM-DDTHH:MM', flag). The Date header; when it is missing
    or absurd, the newest Received stamp; then the mailbox file's own From line. The flag is '' when the Date header
    was good."""
    d, zoned = _to_dt(header(msg, "Date"))
    flag = "" if d is not None and zoned else ("no_zone" if d is not None else "")
    if d is None:
        for rec in (msg.get_all("Received") or [])[:3]:
            d, zoned = _to_dt(str(rec).rsplit(";", 1)[-1])
            if d is not None:
                flag = "date_from_received"
                break
    if d is None:
        m = _FROM_LINE_DATE.search(from_line or b"")
        if m:
            try:
                d = dt.datetime(int(m.group(8)), _MONTHS[m.group(2).decode()], int(m.group(3)), int(m.group(4)),
                                int(m.group(5)), int(m.group(6) or 0), tzinfo=dt.timezone.utc)
                flag = "date_from_file"
            except ValueError:
                d = None
            if d is not None and not _sane(d):
                d = None
    if d is None:
        return None, None, None, "no_date"
    utc = d.astimezone(dt.timezone.utc)
    return int(utc.timestamp()), utc.strftime("%Y-%m-%dT%H:%M:%SZ"), d.strftime("%Y-%m-%dT%H:%M"), flag


# ---------------------------------------------------------------------------------------------------- HTML -> text
class _Text(HTMLParser):
    BLOCK = {"p", "div", "br", "tr", "li", "h1", "h2", "h3", "h4", "h5", "h6", "table", "ul", "ol", "hr", "pre",
             "section", "article", "header", "footer", "blockquote", "dd", "dt"}
    SKIP = {"script", "style", "head", "title", "noscript", "template"}

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.lines, self.cur, self.depth, self.skip = [], [], 0, 0

    def _flush(self):
        text = _WS.sub(" ", "".join(self.cur)).strip()
        self.cur = []
        self.lines.append((self.depth, text))

    def handle_starttag(self, tag, attrs):
        if tag in self.SKIP:
            self.skip += 1
            return
        if tag in self.BLOCK:
            self._flush()
        if tag == "blockquote":
            self.depth += 1
        elif tag in ("td", "th"):
            self.cur.append(" ")

    def handle_startendtag(self, tag, attrs):
        if tag in self.BLOCK:
            self._flush()

    def handle_endtag(self, tag):
        if tag in self.SKIP:
            self.skip = max(0, self.skip - 1)
            return
        if tag in self.BLOCK:
            self._flush()
        if tag == "blockquote":
            self.depth = max(0, self.depth - 1)

    def handle_data(self, data):
        if not self.skip:
            self.cur.append(data)

    def text(self):
        self._flush()
        out, blank = [], True
        for depth, line in self.lines:
            if not line:
                if not blank:
                    out.append("")
                blank = True
                continue
            out.append(("> " * min(depth, 4)) + line)
            blank = False
        return "\n".join(out).strip()


def html_to_text(html):
    """Readable text from an HTML part: no scripts or styles, a line per block, quoted blocks marked with '> '."""
    p = _Text()
    html = str(html)[:MAX_HTML]
    deadline = time.time() + HTML_SECONDS
    try:
        for i in range(0, len(html), 65536):      # in pieces, so a page the parser chokes on is given up, not waited for
            p.feed(html[i:i + 65536])
            if time.time() > deadline:
                break
        else:
            p.close()
    except Exception:
        pass
    try:
        return p.text()
    except Exception:
        return ""


def tidy(text):
    """Line ends made plain, trailing spaces off, runs of blank lines down to one."""
    text = str(text or "").replace("\r\n", "\n").replace("\r", "\n").replace("\x00", "")
    out, blank = [], False
    for line in text.split("\n"):
        line = line.replace("\u00a0", " ").rstrip()
        if not line.strip():
            if not blank and out:
                out.append("")
            blank = True
            continue
        out.append(line)
        blank = False
    while out and not out[-1]:
        out.pop()
    return "\n".join(out)


# --------------------------------------------------------------------------------------------------------- parts
def _leaves(part, depth=0):
    """The message's leaf parts. A message attached to a message (message/rfc822) is ONE leaf: its text is the
    attachment's, not this message's."""
    try:
        ctype = part.get_content_type()
    except Exception:
        ctype = "application/octet-stream"
    if ctype == "message/rfc822" and depth > 0:
        yield part
        return
    try:
        multi = part.is_multipart()
    except Exception:
        multi = False
    if multi and depth < 40:
        payload = part.get_payload()
        if isinstance(payload, list):
            for sub in payload:
                yield from _leaves(sub, depth + 1)
            return
    yield part


def _payload(part):
    try:
        if part.get_content_type() == "message/rfc822":
            inner = part.get_payload()
            if isinstance(inner, list) and inner:
                return inner[0].as_bytes()
            return b""
        data = part.get_payload(decode=True)
    except Exception:
        return b""
    if data is None:
        return b""
    return data if isinstance(data, bytes) else str(data).encode("utf-8", "replace")


def _filename(part):
    try:
        name = part.get_filename()
    except Exception:
        name = None
    if not name:
        return ""
    try:
        name = "".join(decode(t, c) if isinstance(t, bytes) else t for t, c in email.header.decode_header(str(name)))
    except Exception:
        name = str(name)
    name = _one_line(name).replace("/", "_").replace("\\", "_").strip(". ")
    return name[:200]


def split_parts(msg):
    """(text, flags, attachments). `text` is the message's own readable body: every inline text/plain part, or, when
    there is none, the HTML turned into text. attachments: [{part, filename, mime, size, sha256, inline, data}]."""
    plain, html, atts, flags = [], [], [], []
    for i, part in enumerate(_leaves(msg)):
        try:
            ctype = part.get_content_type()
        except Exception:
            ctype = "application/octet-stream"
        try:
            disp = str(part.get("Content-Disposition") or "").strip().lower()
        except Exception:
            disp = ""
        fname = _filename(part)
        is_text = ctype in ("text/plain", "text/html")
        if is_text and not disp.startswith("attachment") and not fname:
            data = _payload(part)
            try:
                cs = part.get_content_charset()
            except Exception:
                cs = None
            (plain if ctype == "text/plain" else html).append(decode(data, cs))
            continue
        if ctype.startswith("multipart/"):
            continue                              # an empty or broken container
        data = _payload(part)
        if not data and not fname:
            continue
        try:
            cid = part.get("Content-ID")
        except Exception:
            cid = None
        inline = ctype.startswith("image/") and (
            disp.startswith("inline") or (cid is not None and not disp.startswith("attachment")))
        if not fname:
            fname = {"message/rfc822": "attached message.eml", "text/calendar": "invite.ics"}.get(ctype, "")
        atts.append({"part": i, "filename": fname, "mime": ctype[:100], "size": len(data),
                     "sha256": hashlib.sha256(data).hexdigest(), "inline": 1 if inline else 0, "data": data})
    if plain and any(p.strip() for p in plain):
        text = "\n\n".join(p for p in plain if p.strip())
    elif html:
        text = "\n\n".join(html_to_text(h) for h in html)
        flags.append("html_only")
    else:
        text = ""
    text = tidy(text)
    if len(text) > MAX_BODY:
        text = text[:MAX_BODY]
        flags.append("text_cut")
    return text, flags, atts


# ----------------------------------------------------------------------------------------------- the writer's words
_ON_WROTE = re.compile(r"^\s*(?:On|El|Le|Am)\b.{4,400}(?:wrote|escribió|a écrit|schrieb)\s*:\s*$", re.I)
_CUTS = [
    re.compile(r"^\s*-{2,}\s*Original Message\s*-{2,}\s*$", re.I),
    re.compile(r"^\s*-{3,}\s*Forwarded message\s*-{3,}\s*$", re.I),
    re.compile(r"^\s*Begin forwarded message\s*:\s*$", re.I),
    re.compile(r"^\s*\d{4}[-/]\d{1,2}[-/]\d{1,2}.{0,60}<[^<>@\s]+@[^<>\s]+>\s*:\s*$"),
]
_BLOCK_FROM = re.compile(r"^\s*\*{0,2}From:\*{0,2}\s+\S", re.I)           # "From: ... / Sent: ... / To: ..." above a quote
_BLOCK_NEXT = re.compile(r"^\s*\*{0,2}(?:Sent|Date|To|Subject|Cc):\*{0,2}\s", re.I)
_SIG_DELIM = re.compile(r"^--\s?$")
_DEVICE_SIG = re.compile(r"^\s*(?:Sent from (?:my |Mail for |Yahoo|Outlook|AOL|Samsung|the all)|Get Outlook for|"
                         r"Sent via |Enviado desde mi )", re.I)


def own_text(text):
    """The words this message's writer typed: everything above the first quoted reply or forward, without lines marked
    '>', without a '-- ' signature block or a "Sent from my phone" line. '' for a bare forward."""
    lines = str(text or "").split("\n")
    cut = len(lines)
    for i, line in enumerate(lines):
        if not line.strip():
            continue
        if line.lstrip().startswith(">"):
            continue
        if any(c.match(line) for c in _CUTS):
            cut = i
            break
        if _ON_WROTE.match(line):
            cut = i
            break
        if line.lstrip()[:3].lower() in ("on ", "el ", "le ", "am ") and i + 1 < len(lines):
            joined = line.rstrip() + " " + lines[i + 1].strip()
            if _ON_WROTE.match(joined) or (i + 2 < len(lines)
                                           and _ON_WROTE.match(joined + " " + lines[i + 2].strip())):
                cut = i
                break
        if _BLOCK_FROM.match(line):
            nxt = [x for x in lines[i + 1:i + 6] if x.strip()]
            if sum(1 for x in nxt[:4] if _BLOCK_NEXT.match(x)) >= 2:
                cut = i
                break
        if re.match(r"^\s*_{10,}\s*$", line):
            nxt = [x for x in lines[i + 1:i + 4] if x.strip()]
            if nxt and _BLOCK_FROM.match(nxt[0]):
                cut = i
                break
    kept = []
    for line in lines[:cut]:
        if line.lstrip().startswith(">"):
            continue
        if _SIG_DELIM.match(line) or _DEVICE_SIG.match(line):
            break
        kept.append(line)
    return tidy("\n".join(kept))


def word_count(text):
    return len(re.findall(r"\w[\w'’-]*", str(text or "")))


# -------------------------------------------------------------------------------------------------- one message
def _labels(msg):
    raw = header(msg, "X-Gmail-Labels")
    if not raw:
        return []
    out = []
    for piece in re.findall(r'"[^"]*"|[^,]+', raw):
        piece = piece.strip().strip('"').strip()
        if piece and piece not in out:
            out.append(piece[:80])
    return out


def _automated(msg, from_addr, labels):
    try:
        if msg.get("List-Unsubscribe") or msg.get("List-Id") or msg.get("X-Auto-Response-Suppress"):
            return True
        prec = str(msg.get("Precedence") or "").strip().lower()
        if prec in {"bulk", "list", "junk", "auto_reply"}:
            return True
        auto = str(msg.get("Auto-Submitted") or "").strip().lower()
        if auto and auto != "no":
            return True
    except Exception:
        pass
    if AUTO_LOCAL.match(from_addr.split("@")[0] if from_addr else ""):
        return True
    return any(lab.casefold() in AUTO_LABELS for lab in labels)


def parse_message(raw, from_line=b"", names=None):
    """One message's bytes (without the mailbox's From line) -> a dict of everything the index keeps, plus the
    attachments' bytes under attachments[i]['data'] (the caller reads their text and drops the bytes). `names` is what
    the mail service calls its folders (label_names())."""
    names = names or SYSTEM_LABELS
    msg = email.message_from_bytes(raw, policy=email.policy.compat32)
    service = bool(TAKEOUT_FROM.match(from_line or b""))
    flags = []
    frm = addresses(msg, "From")
    from_name, from_addr = frm[0] if frm else ("", "")
    if not from_addr:
        frm = addresses(msg, "Sender", "Reply-To")
        from_name, from_addr = frm[0] if frm else (header(msg, "From")[:120], "")
        flags.append("no_from")
    to = addresses(msg, "To")
    cc = addresses(msg, "Cc")
    bcc = addresses(msg, "Bcc")
    seen = {a for _, a in to}
    cc = [(n, a) for n, a in cc if a not in seen]
    seen |= {a for _, a in cc}
    bcc = [(n, a) for n, a in bcc if a not in seen]
    subject = header(msg, "Subject")[:500]
    ts, utc, local, dflag = message_date(msg, from_line)
    if dflag:
        flags.append(dflag)
    try:
        text, tflags, atts = split_parts(msg)
    except Exception:
        text, tflags, atts = "", ["unreadable_body"], []
    flags += tflags
    own = own_text(text)
    labels = _labels(msg) if service else []
    low = {lab.casefold() for lab in labels}
    msgid = clean_id(msg.get("Message-ID") or msg.get("Message-Id") or "")
    refs = re.findall(r"<([^<>\s]+)>", str(msg.get("References") or ""))
    in_reply = clean_id(msg.get("In-Reply-To") or "") if msg.get("In-Reply-To") else ""
    service_thread = header(msg, "X-GM-THRID") if service else ""
    if service_thread:
        thread = "g:" + service_thread[:40]
    elif refs:
        thread = "r:" + refs[0][:300]
    elif in_reply:
        thread = "r:" + in_reply
    else:
        thread = "r:" + msgid if msgid else ""
    # The same message twice (a second export, a per-folder file) has the same id AND the same content; two different
    # messages that share an id (scanners, copiers and some bulk senders reuse them) do not, and both are kept.
    content = hashlib.sha256("\x1f".join([from_addr, utc or "", subject, text[:4000]]).encode("utf-8", "replace"))
    if msgid:
        dedupe = "m:" + msgid + ":" + content.hexdigest()[:16]
    else:
        flags.append("no_message_id")
        dedupe = "h:" + content.hexdigest()[:32]
    people = ([(from_name, from_addr)] if from_addr else []) + to + cc + bcc
    who = "; ".join(f"{n} <{a}>" if n else a for n, a in people)
    real = [a for a in atts if not a["inline"]]
    return {
        "msgid": msgid, "dedupe": dedupe, "thread": thread, "in_reply_to": in_reply,
        "ts": ts, "date_utc": utc, "date_local": local,
        "from_addr": from_addr, "from_name": from_name, "subject": subject, "subject_norm": subject_norm(subject),
        "labels": "|" + "|".join(labels) + "|" if labels else "",
        "lab_sent": int(bool(low & set(names["sent"]))), "junk": int(bool(low & set(names["junk"]))),
        "draft": int(bool(low & set(names["draft"]))), "chat": int(bool(low & set(names["chat"]))),
        "automated": int(_automated(msg, from_addr, labels)),
        "n_to": len(to) + len(cc) + len(bcc), "n_att": len(real), "words": word_count(own),
        "body": text, "own": own, "who": who[:4000],
        "files": "; ".join(a["filename"] for a in real if a["filename"])[:2000],
        "flags": ",".join(dict.fromkeys(flags)),
        "recipients": [(a, n, "to") for n, a in to] + [(a, n, "cc") for n, a in cc] + [(a, n, "bcc") for n, a in bcc],
        "attachments": atts,
    }
