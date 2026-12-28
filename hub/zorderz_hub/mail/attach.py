"""The words inside an attachment, so a search can find "the quote that came as a PDF".

text_of(filename, mime, data) -> (text, state). The bytes are never kept: the index stores the text and the state,
and the attachment itself stays in the mailbox file, read out again on request (archive.attachment_bytes).

state: ok | no_text (a scan, an empty file) | image | unsupported | locked (a password) | too_big | error | names
(a zip: its file list) | timeout (Reader only). Nothing here runs a macro, opens a link or unpacks an archive to disk.

An attachment is whatever a stranger chose to send, so reading one is bounded three ways:

  * every pass over the bytes is linear. The XML inside a .docx / .xlsx / .pptx / .odt is read tag by tag with one
    pattern whose parts can't trade places (_TAG), never with a lazy `(.*?)`: that is quadratic, and a few hundred bytes
    of zipped, unclosed tags would hold the import for most of a minute;
  * what is read is capped: one file inside a zip (MAX_MEMBER), all of them together (MAX_UNZIPPED), the text kept
    (MAX_TEXT), and reading stops as soon as the text is full;
  * the import reads attachments in a CHILD process (Reader) and gives each one READ_SECONDS. A PDF that sends its
    reader round in circles costs that long, is recorded as "timeout", and the child is replaced. The import carries
    on. The child has a limit on its memory where the system keeps one (CHILD_BYTES), and none of the hub's keys.
"""
import email
import email.policy
import html
import importlib
import io
import json
import logging
import os
import re
import select
import struct
import subprocess
import sys
import time
import zipfile

from .. import names
from . import parse

MAX_TEXT = 200_000               # characters kept per attachment
MAX_BYTES = 60 * 1024 * 1024     # larger attachments are listed, not read
MAX_MEMBER = 24 * 1024 * 1024    # one file inside a .docx/.xlsx (a zip can claim any size)
MAX_UNZIPPED = 48 * 1024 * 1024  # every file read out of one zipped attachment, together
MAX_MEMBERS = 250                # files looked at inside one zipped attachment
PDF_PAGES = 80
PDF_SECONDS = 25
XML_SECONDS = 20
READ_SECONDS = 45                # Reader: the whole of one attachment
START_SECONDS = 60               # Reader: for a child to come up
CHILD_BYTES = 3 * 1024 ** 3      # Reader: the child's address space (Linux; elsewhere the caps above are what holds)

_TEXT_EXT = {"txt", "csv", "tsv", "md", "log", "json", "xml", "ics", "vcf", "yml", "yaml", "ini", "sql", "srt"}
_IMAGE_EXT = {"png", "jpg", "jpeg", "gif", "bmp", "tif", "tiff", "heic", "webp", "svg"}
# one tag. Its rest begins with a space or a slash, which a name can't hold, and ends at the next '<' at the latest: a
# name, or a tag, that never ends is given up in one pass
_TAG = re.compile(r"<(/?)([A-Za-z_][\w:.-]*)((?:[\s/][^<>]*)?)>")


def _ext(filename):
    m = re.search(r"\.([A-Za-z0-9]{1,6})$", filename or "")
    return m.group(1).lower() if m else ""


def _cut(text):
    return parse.tidy(text[:MAX_TEXT * 2])[:MAX_TEXT]


class _Zip:
    """One zipped attachment, with a budget for everything read out of it."""

    def __init__(self, data):
        self.zf = zipfile.ZipFile(io.BytesIO(data))
        self.left = MAX_UNZIPPED
        self.names = self.zf.namelist()[:5000]

    def read(self, name):
        try:
            info = self.zf.getinfo(name)
        except KeyError:
            return ""
        if info.file_size > MAX_MEMBER or self.left <= 0:
            return ""
        with self.zf.open(info) as f:
            raw = f.read(min(MAX_MEMBER, self.left) + 1)[:min(MAX_MEMBER, self.left)]
        self.left -= len(raw)
        return raw.decode("utf-8", "replace")

    def close(self):
        self.zf.close()


def _runs(xml, run, para, room=MAX_TEXT):
    """The text inside every <run> element, a new line at each closing <para>: one pass, tag by tag."""
    out, size, start, deadline = [], 0, None, time.time() + XML_SECONDS
    line = []
    for n, m in enumerate(_TAG.finditer(xml)):
        closing, name = m.group(1), m.group(2)
        if name == run:
            if not closing and not m.group(3).endswith("/"):
                start = m.end()
            elif closing and start is not None:
                piece = xml[start:m.start()]
                line.append(piece)
                size += len(piece)
                start = None
        elif closing and name == para:
            if line:
                out.append("".join(line))
                line = []
        if size > room or (n % 5000 == 0 and time.time() > deadline):
            break
    if line:
        out.append("".join(line))
    return html.unescape("\n".join(out))


def _docx(data):
    z = _Zip(data)
    try:
        parts = [_runs(z.read("word/document.xml"), "w:t", "w:p")]
        size = len(parts[0])
        more = [n for n in z.names if re.fullmatch(r"word/(?:header|footer|footnotes|endnotes)\d*\.xml", n)]
        for n in more[:MAX_MEMBERS]:
            if size >= MAX_TEXT or z.left <= 0:
                break
            parts.append(_runs(z.read(n), "w:t", "w:p", MAX_TEXT - size))
            size += len(parts[-1])
    finally:
        z.close()
    return "\n".join(p for p in parts if p.strip())


def _xlsx(data):
    z = _Zip(data)
    try:
        sheets = []
        for m in _TAG.finditer(z.read("xl/workbook.xml")):
            if m.group(2) == "sheet" and not m.group(1) and len(sheets) < 200:
                a = re.search(r'\bname="([^"]*)"', m.group(3))
                if a:
                    sheets.append(a.group(1))
        cells = _runs(z.read("xl/sharedStrings.xml"), "t", "si")
    finally:
        z.close()
    cells = "\n".join(c.strip() for c in cells.split("\n") if c.strip())
    return html.unescape("Sheets: " + ", ".join(sheets) + "\n" if sheets else "") + cells


def _pptx(data):
    z = _Zip(data)
    try:
        slides = sorted((n for n in z.names if re.fullmatch(r"ppt/slides/slide\d{1,5}\.xml", n)),
                        key=lambda n: int(re.findall(r"\d+", n)[-1]))
        out, size = [], 0
        for n in slides[:MAX_MEMBERS]:
            if size >= MAX_TEXT or z.left <= 0:
                break
            out.append(_runs(z.read(n), "a:t", "a:p", MAX_TEXT - size))
            size += len(out[-1])
    finally:
        z.close()
    return "\n\n".join(o for o in out if o.strip())


def _odt(data):
    z = _Zip(data)
    try:
        xml = z.read("content.xml")
    finally:
        z.close()
    out, pos, size, deadline = [], 0, 0, time.time() + XML_SECONDS
    for n, m in enumerate(_TAG.finditer(xml)):
        piece = xml[pos:m.start()]
        if piece:
            out.append(piece)
            size += len(piece)
        if (m.group(1) and m.group(2) in ("text:p", "text:h")) or m.group(2) == "text:line-break":
            out.append("\n")
        pos = m.end()
        if size > MAX_TEXT or (n % 5000 == 0 and time.time() > deadline):
            break
    return html.unescape("".join(out))


def _zip_names(data):
    z = _Zip(data)
    try:
        return "\n".join(z.names[:500])
    finally:
        z.close()


def _rtf(data):
    text = data[:8 * 1024 * 1024].decode("cp1252", "replace")
    text = re.sub(r"\{\\(?:fonttbl|colortbl|stylesheet|info|pict|\*)[^{}]*(?:\{[^{}]*\}[^{}]*)*\}", " ", text)
    text = re.sub(r"\\par[d]?\b|\\line\b", "\n", text)
    text = re.sub(r"\\'[0-9a-fA-F]{2}", "", text)
    text = re.sub(r"\\[a-zA-Z]+-?\d* ?", "", text)
    return text.replace("{", "").replace("}", "").replace("\\", "")


def _pdf(data):
    try:
        from pypdf import PdfReader
    except ImportError:
        return "", "unsupported"
    logging.getLogger("pypdf").setLevel(logging.CRITICAL)
    reader = PdfReader(io.BytesIO(data), strict=False)
    if reader.is_encrypted:
        try:
            if not reader.decrypt(""):
                return "", "locked"
        except Exception:
            return "", "locked"
    out, started, size = [], time.time(), 0
    for i, page in enumerate(reader.pages):
        if i >= PDF_PAGES or time.time() - started > PDF_SECONDS or size > MAX_TEXT:
            break
        try:
            t = page.extract_text() or ""
        except Exception:
            t = ""
        out.append(t)
        size += len(t)
    text = _cut("\n".join(out))
    return (text, "ok") if text.strip() else ("", "no_text")


def text_of(filename, mime, data):
    """(text, state) for one attachment. Never raises."""
    ext, mime = _ext(filename), (mime or "").lower()
    if not data:
        return "", "no_text"
    if len(data) > MAX_BYTES:
        return "", "too_big"
    try:
        if ext == "pdf" or mime == "application/pdf" or data[:5] == b"%PDF-":
            return _pdf(data)
        if ext in _IMAGE_EXT or mime.startswith("image/"):
            return "", "image"
        if mime == "message/rfc822" or ext == "eml":
            inner = email.message_from_bytes(data, policy=email.policy.compat32)
            text, _, _ = parse.split_parts(inner)
            head = "\n".join(f"{h}: {parse.header(inner, h)}" for h in ("From", "To", "Date", "Subject") if inner.get(h))
            text = _cut(head + "\n\n" + text)
            return (text, "ok") if text.strip() else ("", "no_text")
        if ext in ("htm", "html") or mime == "text/html":
            text = _cut(parse.html_to_text(parse.decode(data[:8 * 1024 * 1024])))
        elif ext == "docx" or mime.endswith("wordprocessingml.document"):
            text = _cut(_docx(data))
        elif ext in ("xlsx", "xlsm") or mime.endswith("spreadsheetml.sheet"):
            text = _cut(_xlsx(data))
        elif ext == "pptx" or mime.endswith("presentationml.presentation"):
            text = _cut(_pptx(data))
        elif ext in ("odt", "ods", "odp"):
            text = _cut(_odt(data))
        elif ext == "rtf" or mime in ("application/rtf", "text/rtf"):
            text = _cut(_rtf(data))
        elif ext == "zip" or mime in ("application/zip", "application/x-zip-compressed"):
            text = _cut(_zip_names(data))
            return (text, "names") if text.strip() else ("", "no_text")
        elif ext in _TEXT_EXT or mime.startswith("text/"):
            text = _cut(parse.decode(data[:4 * MAX_TEXT]))
        else:
            return "", "unsupported"
    except Exception:
        return "", "error"
    return (text, "ok") if text.strip() else ("", "no_text")


# ------------------------------------------------------------------------------------------- the import's reader
_CHILD = ("import json, sys; a = json.loads(sys.argv[1]); sys.path[:0] = a['path']; "
          "from zorderz_hub.mail import attach; attach.serve(a['worker'], a['bytes'])")
# never in the child's environment: it reads what strangers sent
_KEYS = (names.SECRET_ENV, names.ANALYTICS_KEY_ENV, names.LMSTUDIO_TOKEN_ENV)
_READY = ("", "ready")                              # what a child says once, before its first attachment


def _read_exact(fd, n, deadline=None):
    """n bytes from a pipe, or None when it closes (or the deadline passes) first."""
    got, left = [], n
    while left > 0:
        if deadline is not None:
            wait = deadline - time.time()
            if wait <= 0 or not select.select([fd], [], [], wait)[0]:
                return None
        chunk = os.read(fd, min(1 << 20, left))
        if not chunk:
            return None
        got.append(chunk)
        left -= len(chunk)
    return b"".join(got)


def _write_all(fd, data, deadline):
    """Every byte of `data` down a pipe that never blocks; False when the deadline passes first, so a child that stops
    reading can never hold the importer."""
    view = memoryview(data)
    while view:
        wait = deadline - time.time()
        if wait <= 0 or not select.select([], [fd], [], wait)[1]:
            return False
        try:
            view = view[os.write(fd, view[:1 << 20]):]
        except BlockingIOError:
            continue
    return True


def _worker(name):
    mod, _, fn = name.partition(":")
    return getattr(importlib.import_module(mod), fn)


def _limit_memory(n):
    """At most `n` bytes of address space for this process, where the system knows such a limit: a file built to
    exhaust memory then ends in an error of its own and not in the computer's."""
    try:
        import resource
        resource.setrlimit(resource.RLIMIT_AS, (int(n), int(n)))
    except (ImportError, AttributeError, OSError, ValueError):
        pass


def serve(worker_name, max_bytes=0):
    """The child: it says it is ready, then takes one attachment at a time from stdin and gives its (text, state) on
    stdout, until stdin closes. A request is 8 bytes (two lengths), a small JSON header, then the attachment's bytes;
    a reply is 4 bytes (a length) and JSON. Nothing is pickled either way."""
    out = os.dup(1)                                 # our pipe; anything a library prints goes nowhere
    devnull = os.open(os.devnull, os.O_WRONLY)
    os.dup2(devnull, 1)
    os.dup2(devnull, 2)
    sys.stdout = sys.stderr = open(os.devnull, "w")

    def say(text, state):
        reply = json.dumps([str(text)[:MAX_TEXT], str(state)[:20]]).encode()
        os.write(out, struct.pack(">I", len(reply)) + reply)

    worker = _worker(worker_name)
    if max_bytes:
        _limit_memory(max_bytes)
    say(*_READY)
    while True:
        head = _read_exact(0, 8)
        if head is None:
            return
        n_meta, n_data = struct.unpack(">II", head)
        meta, data = _read_exact(0, n_meta), _read_exact(0, n_data)
        if meta is None or data is None:
            return
        try:
            m = json.loads(meta)
            text, state = worker(m["filename"], m["mime"], data)
        except BaseException:                       # never let one attachment end the child without an answer
            text, state = "", "error"
        say(text, state)


class Reader:
    """text_of() in a child process with a hard time limit per attachment.

        with attach.Reader() as read:
            text, state = read(filename, mime, data)

    A child that runs past `seconds`, or dies, is ended and a new one started for the next attachment; that
    attachment's state is "timeout" (or "error"). The child is this same Python started afresh (never a fork of the
    importer, and not multiprocessing, whose children re-run the parent's main program), and it says it is ready before
    it is given anything, so an attachment that kills its child is never taken for a computer where children don't
    work. Only on such a computer (no child ever came up) are attachments read in this process: slower to give up,
    never skipped."""

    def __init__(self, seconds=READ_SECONDS, worker="zorderz_hub.mail.attach:text_of", max_bytes=CHILD_BYTES):
        self.seconds, self.worker, self.max_bytes = seconds, worker, max_bytes
        self.proc = None
        self.in_process = False
        self.timeouts = self.children = 0

    def __enter__(self):
        return self

    def __exit__(self, *a):
        self.close()

    def _start(self):
        """A new child that has said it is ready; False when none came up."""
        arg = json.dumps({"path": [p for p in sys.path if p], "worker": self.worker, "bytes": self.max_bytes})
        env = {k: v for k, v in os.environ.items() if k not in _KEYS}
        try:
            self.proc = subprocess.Popen([sys.executable, "-c", _CHILD, arg], stdin=subprocess.PIPE,
                                         stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, bufsize=0, close_fds=True,
                                         env=env)
            os.set_blocking(self.proc.stdin.fileno(), False)
            up = self._answer(time.time() + START_SECONDS) == _READY
        except Exception:
            up = False
        if up:
            self.children += 1
        else:
            self._stop()
        return up

    def _stop(self, stuck=False):
        proc, self.proc = self.proc, None
        if proc is None:
            return
        if stuck:
            proc.kill()
        for f in (proc.stdin, proc.stdout):
            try:
                f.close()
            except OSError:
                pass
        try:
            proc.wait(2)                             # stdin closed: a healthy child leaves by itself
        except Exception:
            proc.kill()
            try:
                proc.wait(5)
            except Exception:
                pass

    def close(self):
        self._stop()

    def _answer(self, deadline):
        """(text, state) from the child, or None: it died, it is late, or what it said makes no sense."""
        fd = self.proc.stdout.fileno()
        head = _read_exact(fd, 4, deadline)
        n = struct.unpack(">I", head)[0] if head is not None else 0
        body = _read_exact(fd, n, deadline) if 0 < n <= MAX_TEXT * 12 + 100 else None
        if body is None:
            return None
        text, state = json.loads(body)
        return str(text)[:MAX_TEXT], str(state)[:20]

    def __call__(self, filename, mime, data):
        if not data:
            return "", "no_text"
        if len(data) > MAX_BYTES:
            return "", "too_big"
        if not self.in_process and (self.proc is None or self.proc.poll() is not None):
            self._stop()
            if not self._start():
                if self.children:                    # they work here, only not now
                    return "", "error"
                self.in_process = True
        if self.in_process:
            return _worker(self.worker)(filename, mime, data)
        deadline, got = time.time() + self.seconds, None
        try:
            fd = self.proc.stdin.fileno()
            meta = json.dumps({"filename": str(filename)[:300], "mime": str(mime)[:100]}).encode()
            if _write_all(fd, struct.pack(">II", len(meta), len(data)) + meta, deadline) \
                    and _write_all(fd, data, deadline):
                got = self._answer(deadline)
        except Exception:                            # the pipe broke: the child died of it
            got = None
        if got is not None:
            return got
        late = time.time() >= deadline and self.proc.poll() is None
        self._stop(stuck=late)
        if late:
            self.timeouts += 1
        return "", "timeout" if late else "error"
