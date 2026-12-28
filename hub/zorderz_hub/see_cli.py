"""`python -m zorderz_hub see ...`: the photo reader's commands on the hub computer.

    status                 is it on, which model, is the text reader there, what the pack describes and which of its pictures
                           are in place, and whether the text reader is kept warm
    build                  make the text reader's helper (macOS)
    picture NAME FILE      put one of the business's own pictures in place: a trailer's reference picture (NAME is its key in
                           the pack) or an example photo of the product look (NAME is its picture's name)
    check                  the first real reads: five made-up pictures through the text reader and the model, each twice;
                           the reader's own check; and a look at whether the model server's log keeps what it is sent
    try FOLDER             the reader on photos of the business's own, in one folder for each thing they show; counts only
    learn FOLDER           the product look's second opinion, made from photos of the business's own, one folder for each kind
                           (see_learn.py says all of it, and so does `see learn --help`); --forget throws it away

The commands work before the reader is turned on, so it can be tried first. None of them prints or keeps what the text
reader read, or what the model said beyond the form's choices; `check` shows those for made-up pictures only, `try` counts them.
They run in a process of their own: something the running hub sends the model meanwhile may share it with them.
"""
import argparse
import base64
import hashlib
import json
import os
import time
from pathlib import Path

from . import HUB_VERSION, reading, see, see_learn, see_warm
from .reading import Refused

# each made-up picture: what it shows, and what the website should make of it
SAMPLES = {"sign-ours.jpg": ("yard_sign", "our_sign"), "sign-other.jpg": ("yard_sign", "other"),
           "trailer.jpg": ("trailer", None),           # a trailer, and none of the business's own
           "notes-with-sizes.jpg": ("paperwork", "estimate_notes"), "ordinary.jpg": ("none_of_these", "other")}
SAMPLE_WORDS = ["EXAMPLE CO"]
MODEL_LOGS = Path.home() / ".lmstudio" / "server-logs"            # LM Studio's own; another server: --logs
FILE_MOST = 8 * 1024 * 1024                                       # the helper reads no more than this
PHOTOS = (".jpg", ".jpeg", ".png", ".heic")
METADATA_SIGNS = (b"Exif\x00", b"ns.adobe.com/", b"Photoshop 3.0")   # how Exif, XMP and IPTC blocks begin


def arguments(parser):
    sub = parser.add_subparsers(dest="action", required=True)
    sub.add_parser("status", help="is the photo reader ready, and with what")
    sub.add_parser("build", help="make the text reader's helper (macOS)")
    p = sub.add_parser("picture", help="put a trailer's reference picture, or an example photo, in place")
    p.add_argument("name", help="the trailer's key, or the example picture's name, in the pack's photo_look")
    p.add_argument("file")
    p.add_argument("--replace", action="store_true", help="also when one is there already")
    p = sub.add_parser("check", help="five made-up pictures, read twice each")
    p.add_argument("--logs", default=None, help="the model server's log folder (default: LM Studio's)")
    p = sub.add_parser("try", help="read photos of your own, one folder for each thing they show")
    p.add_argument("folder", help="with folders named yard_sign, paperwork, none_of_these, trailer-<key>, trailer-neither or "
                                  "kind-<key>")
    p.add_argument("--words", nargs="*", default=None, help="the words that make a sign or trailer yours (default: the pack's)")
    p = sub.add_parser("learn", help="compare photos of your products with photos of your own that you have sorted by kind",
                       description=see_learn.__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    p.add_argument("folder", nargs="?", help="with a folder for each kind; or, with --list, a copy of the uploads folder")
    p.add_argument("--list", default=None, metavar="CSV", help="which photo shows which kind, as the Media app takes it")
    p.add_argument("--try", dest="tries", type=int, default=see_learn.TRY_N, metavar="N",
                   help="how many of the photos are read with the model at the end (default: %(default)s)")
    p.add_argument("--forget", action="store_true", help="throw the match and its small copies away")


def run(cfg, args):
    if args.action == "status":
        return status(cfg)
    see_learn.tidy()
    if args.action == "build":
        return see.build_helper()
    if args.action == "picture":
        return picture(cfg, args.name, Path(args.file).expanduser(), args.replace)
    if args.action == "check":
        return check(cfg, Path(args.logs).expanduser() if args.logs else MODEL_LOGS)
    if args.action == "learn":
        if args.forget:
            return see_learn.forget_all()
        if not args.folder:
            print("Name the folder with your photos: one folder in it for each kind (`see learn --help` says how).")
            return 1
        return see_learn.learn(cfg, Path(args.folder).expanduser(), Path(args.list).expanduser() if args.list else None, args.tries)
    return try_folder(cfg, Path(args.folder).expanduser(), args.words)


def _reader(cfg, on=True):
    """A reader for one command. `on`: whatever the settings say, so that it can be tried before it is turned on."""
    from . import config
    from .llm import ModelServer
    from .pack import load_pack
    reader = see.Reader(cfg, ModelServer(cfg["lmstudio"], config.lmstudio_token(cfg)), load_pack(cfg.get("pack_dir")))
    if on:
        reader.s["mode"] = "on"
    return reader


def _text_reader(reader):
    """Is the text reader ready? A line says why not, and what to do."""
    state = see.helper_state(reader.s)
    if state != "ready":
        print("The text reader is not ready (%s). %s" % (state.replace("_", " "), "Run `python -m zorderz_hub see build` first."
              if state in ("missing", "stale") and not reader.s["helper"] else
              "Name a program that reads text in the hub's settings (see.helper): hub/README.md says how."))
    return state == "ready"


def _ready(reader):
    """The reader can be asked; otherwise a line says why not."""
    if not _text_reader(reader):
        return False
    if not reading.model_of(reader.s, reader.lm):
        print("No model is set: name one that sees pictures in the hub's settings (see.model, or lmstudio.caption_model).")
        return False
    return True


# ---------------------------------------------------------------- status
def status(cfg):
    reader = _reader(cfg, on=False)
    st, look = reader.status(), reader.source.look()
    print("Charts hub %s: photo reader %s; model %s; text reader %s." % (
        HUB_VERSION, st["mode"], st["model"] or "none", st["vision"].replace("_", " ")))
    if not look.trailers:
        print("Trailers: the pack describes none, so a trailer in a photo is never called one of yours.")
    elif st["trailer_match"] == "form":
        print("Trailers: %s, told apart by the pack's words." % ", ".join(t["key"] for t in look.trailers))
    else:
        without = [t["key"] for t in look.trailers if not reader._readable(see.reference_file(t))]
        print("Trailers: %s, told apart by a reference picture of each%s." % (
            ", ".join(t["key"] for t in look.trailers),
            "; NO picture of %s, so every trailer reads not sure (see picture)" % ", ".join(without) if without else ""))
    if not look.on:
        print("The product look: off (the pack's photo_look names no kinds).")
    else:
        there = sum(reader._readable(see.example_file(e)) for e in look.examples)
        print("The product look%s: kinds %d, questions %d; %s (%s)." % (
            " (%s)" % look.label if look.label else "", len(look.kinds), len(look.questions),
            "no example photos" if not look.examples else "all %d example photos are in place" % there
            if there == len(look.examples) else "%d of %d example photos are in place, so it asks without them (see picture)"
                                                % (there, len(look.examples)),
            look.ver(reader.s["look_px"], bool(there) and there == len(look.examples), reader.trade)))
    if look.on:
        print(match_line(reader, look))
    copies, running = see_learn.left_behind()
    if running:
        print("   `see learn` is running now.")
    elif copies:
        print("   A run of `see learn` was stopped halfway and left %d small cop%s of your photos behind. The hub throws them away when it "
              "starts, and so does any other `see` command." % (copies, "y" if copies == 1 else "ies"))
    for problem in look.problems:
        print("   left out: " + problem)
    print(see_warm.line(cfg))
    return 0 if st["vision"] == "ready" else 1


LACKS = {"learned": "its file cannot be read", "tool": "its picture tool is not built, or is another version's",
         "kinds": "the pack's kinds are others than those your photos were sorted by", "photos": "its small copies are missing",
         "check": "it was not tried with these files"}


def match_line(reader, look):
    """`see status`'s one line about the match with the business's own photos (see_match.py)."""
    head = "The match with your own photos: "
    if reader.s["match"] != "on":
        return head + "switched off (see.match)."
    m = reader.matcher()
    state = m.state(look)
    if state == "none":
        return head + ("not set up (`python -m zorderz_hub see learn` makes it from photos you have sorted by kind)."
                       if m.tool_state() != "not_available" else "not available here: it needs macOS 14 or later, or a program of "
                       "your own (see.match_helper).")
    if state != "ready":
        return head + "NOT in use: %s. Photos are read without it. `see learn` makes it again." % LACKS.get(state, state)
    tried = m.tried()
    return head + "in use (%s)%s%s." % (
        m.ver(), "; when it was tried %d of %d photos were named right with it, %d without" % (tried[1], tried[0], tried[2])
        if tried else "", see_warm.match_line(see_warm.read_state()))


# ---------------------------------------------------------------- a JPEG's blocks
def jpeg_px(data):
    """(width, height) from a JPEG's frame header; None when there is none."""
    for m, i, ln in jpeg_marks(data)[0]:
        if 0xC0 <= m <= 0xCF and m not in (0xC4, 0xC8, 0xCC) and ln and ln >= 7:
            return int.from_bytes(data[i + 7:i + 9], "big"), int.from_bytes(data[i + 5:i + 7], "big")
    return None


def jpeg_marks(data):
    """A JPEG's blocks, the whole stream through: ([(marker, where its 0xFF is, its length or None)], clean). After each
    scan's header its coded bytes are passed over to the next marker (a stuffed 0xFF00 and the restart markers are part of
    them), so a block between the scans of a progressive JPEG is in the list too. clean: the stream ends with its end marker as
    its last two bytes. Where it stops making sense the list ends (clean False)."""
    out, i, n = [], 2, len(data)
    while i < n and data[i] == 0xFF:
        while i + 1 < n and data[i + 1] == 0xFF:              # fill bytes before a marker
            i += 1
        if i + 1 >= n:
            break
        m = data[i + 1]
        if m == 0xD9:                                         # the end
            out.append((m, i, None))
            return out, i + 2 == n
        if m in (0x00, 0x01, 0xD8) or 0xD0 <= m <= 0xD7:      # no block's marker here
            break
        ln = int.from_bytes(data[i + 2:i + 4], "big") if i + 4 <= n else None
        out.append((m, i, ln))
        if ln is None or ln < 2 or i + 2 + ln > n:
            break
        i += 2 + ln
        while m == 0xDA:                                      # a scan's coded bytes, to the next marker
            j = data.find(b"\xff", i)
            if j < 0 or j + 1 >= n:
                return out, False
            i = j
            if data[j + 1] != 0x00 and not 0xD0 <= data[j + 1] <= 0xD7:
                break
            i = j + 2
    return out, False


def jpeg_metadata(data):
    """Does a JPEG carry a camera's or an editor's data (Exif or XMP, IPTC) anywhere in it? The helper's redraw has none; a
    picture that does is never put in place. Where the blocks can't be followed to the end, its marks are looked for in all of
    the bytes."""
    marks, clean = jpeg_marks(data)
    return any(m in (0xE1, 0xED) for m, _i, _ln in marks) or (not clean and any(s in data for s in METADATA_SIGNS))


def jpeg_as_is(data, px):
    """Can a JPEG go in place exactly as it is: its long edge at most `px`, and nothing in it but its header, tables, frame and
    scans? So a picture the reader was measured with stays the picture it was measured with."""
    if not data.startswith(b"\xff\xd8"):
        return False
    marks, clean = jpeg_marks(data)
    scans, frames = 0, 0
    for m, i, _ln in marks:
        if m == 0xDA:
            scans += 1
        elif m in (0xDB, 0xC4, 0xDD, 0xD9):                   # tables, a restart interval, the end
            continue
        elif scans:                                           # after the pixels start, nothing else
            return False
        elif m == 0xE0:
            if data[i + 4:i + 9] != b"JFIF\x00":
                return False
        elif 0xC0 <= m <= 0xCF and m not in (0xC8, 0xCC):
            frames += 1
        else:
            return False
    size = jpeg_px(data)
    return clean and scans > 0 and frames == 1 and bool(size) and 0 < min(size) and max(size) <= px


# ---------------------------------------------------------------- picture
def picture(cfg, name, file, replace=False):
    """A picture of the business's own, redrawn by the helper as plain pixels (or as it is, when it is plain and small enough
    already), into the hub's folder. Prints its name and size only."""
    reader = _reader(cfg)
    look = reader.source.look()
    trailer = next((t for t in look.trailers if name in (t["key"], t["picture"])), None)
    example = next((e for e in look.examples if e["picture"] == name), None)
    if trailer is None and example is None:
        names = ", ".join([t["key"] for t in look.trailers] + [e["picture"] for e in look.examples])
        print("The pack's photo_look has no trailer and no example picture named %s%s." % (
            name, " (it has: %s)" % names if names else ""))
        return 1
    there = see.reference_file(trailer) if trailer else see.example_file(example)
    dest = there if there else see.home() / "reference" / trailer["picture"] / (trailer["picture"] + ".jpg")
    if dest.is_file() and not replace:
        print("%s: a picture is already there, and is kept (--replace puts yours in its place)." % name)
        return 0
    if not _text_reader(reader):
        return 1
    px = int(reader.s["model_px"]) if trailer else see.EXAMPLE_PX
    try:
        raw = file.read_bytes() if file.stat().st_size <= FILE_MOST else b""
        # the helper reads every picture first, also one that then goes in as it is: one it cannot read is never put in place
        small = reader._small(reader._helper(["shrink", str(px)], raw, 20, reader.s))
        data = raw if jpeg_as_is(raw, px) else base64.b64decode(small.split(",", 1)[1])
    except (OSError, Refused):
        data = b""
    if not data or jpeg_metadata(data):
        print("%s: that file could not be read as a picture, so nothing was put in place." % name)
        return 1
    dest.parent.mkdir(parents=True, exist_ok=True)
    os.chmod(dest.parent, 0o700)
    tmp = dest.with_name(dest.name + ".new")
    tmp.write_bytes(data)
    os.chmod(tmp, 0o600)
    os.replace(tmp, dest)
    w, h = jpeg_px(data) or (0, 0)
    print("%s: in place, %d x %d px, %d KB." % (name, w, h, (len(data) + 1023) // 1024))
    return 0


# ---------------------------------------------------------------- check
def _url(data):
    return "data:image/jpeg;base64," + base64.b64encode(data).decode()


def check(cfg, logs=MODEL_LOGS):
    reader = _reader(cfg)
    if not _ready(reader):
        return 1
    good = same = 0
    looked = ""
    row = "   %-22s %-14s %-18s %-28s %-14s %-6s %s"
    print(row % ("made-up picture", "what", "standing", "paper / trailer", "label", "words", "seconds"))
    for name, (want, want_label) in SAMPLES.items():
        body = {"image": _url((see.SAMPLES / name).read_bytes()), "words": SAMPLE_WORDS, "kinds": list(see.KINDS), "seconds": 20}
        try:
            got = [reader.read(body) for _ in range(2)]
        except Refused as e:
            print("   %-22s not read (%s)" % (name, e))
            continue
        f, words = got[0]["form"], got[0]["words_found"]
        said = see.label(f, words, reader.source.look().trailers)
        ok = f["what"] == want and want_label in (None, said)
        good += ok
        same += (f, words) == (got[1]["form"], got[1]["words_found"])
        if got[0]["product_why"] not in ("skipped", "off"):
            looked = "%s %s, %.1f s" % (got[0]["product_why"], (got[0]["product"] or {}).get("main_kind", "without an answer"),
                                        got[0]["product_ms"] / 1000)
        print(row % (name, f["what"], f["standing"], f["paper_is"] if f["what"] == "paperwork" else f["which_trailer"], said,
                     len(words), "%.1f / %.1f%s" % (got[0]["ms"] / 1000, got[1]["ms"] / 1000, "" if ok else "   <- not as expected")))
    print("%d of %d as expected; the same answer on both reads for %d of %d." % (good, len(SAMPLES), same, len(SAMPLES)))
    if reader.source.look().on:
        print("The product look, asked about a picture with none of your products in it: %s." % (looked or "not asked"))
    # after the five reads, so a model the server had let go idle is loaded again first
    c = reader.self_check(SAMPLE_WORDS)
    print("The reader's own check (after a failure it says whose fault it was): text reader %s, model %s." % (
        "passes" if c["helper"] else "FAILS", "passes" if c["model"] else "FAILS"))
    if not (c["helper"] and c["model"]):
        print("   While it fails, no photo is read. Leave the photo reader off on the website until it passes.")
    print("What the model server's log keeps of a request: " + log_look(reader, logs))
    return 0 if c["helper"] and c["model"] else 1


def _sizes(root):
    out = {}
    for folder, _dirs, files in os.walk(root):
        for f in files:
            try:
                out[os.path.join(folder, f)] = os.path.getsize(os.path.join(folder, f))
            except OSError:
                continue
    return out


def log_look(reader, logs, wait=15):
    """One made-up picture with a made-up mark straight to the model server, then `wait` seconds of watching what its log gains.
    Only a verdict comes back: nothing of the log is shown or kept."""
    if not logs.is_dir():
        return "there is no folder %s, so nothing could be told (--logs names the one your model server writes to)." % logs
    before = _sizes(logs)
    small = _url((see.SAMPLES / "notes-with-sizes.jpg").read_bytes())
    b64 = small.split(",", 1)[1]
    mark = "MARK" + hashlib.sha256(str(time.time()).encode()).hexdigest()[:12]
    try:
        reader.lm.chat_full(reading.model_of(reader.s, reader.lm), "Answer in one word.",
                            [{"type": "text", "text": "(ref %s) Say ok." % mark}, {"type": "image_url", "image_url": {"url": small}}],
                            dict(see.SAMPLING, max_tokens=8), timeout=30)
    except Exception:                                         # noqa: BLE001
        return "the model did not answer, so nothing could be told."
    half = len(b64) // 2
    pieces = {"start": b64[:48], "middle": b64[half:half + 200], "end": b64[-200:]}
    t0, seen, found, gained = time.time(), False, set(), 0
    while not found and time.time() - t0 < wait:
        time.sleep(min(1.0, wait))
        gained = 0
        for path, size in _sizes(logs).items():
            a = before.get(path, 0)
            if size <= a:
                continue
            gained += size - a
            try:
                with open(path, "rb") as f:
                    f.seek(a)
                    chunk = f.read(min(size - a, 96 * 1024 * 1024))
            except OSError:
                continue
            chunk = chunk.replace(b"\\", b"")                 # a log that writes / as \/ still matches
            seen = seen or mark.encode() in chunk
            found |= {k for k, v in pieces.items() if v.encode() in chunk}
    if found:
        return ("THE LOG KEEPS PICTURES: it holds the %s of the made-up picture. Turn request logging off in the model server "
                "before the website is allowed to ask." % " and ".join(sorted(found)))
    if seen:
        return ("it keeps the words of a request, and the made-up picture was not found in it (it may be shortened or left out). "
                "Turn request logging off in the model server to be sure.")
    if gained:
        return "it grew by %d bytes and holds neither the words nor the picture of the request." % gained
    return "it did not grow within %d seconds (logging may be off, late, or elsewhere), so nothing could be told." % wait


# ---------------------------------------------------------------- try
def own_words(pack, look):
    """The words that make a sign or a trailer the business's own, as the hub's pack knows them."""
    words = [getattr(pack, "company_name", "")] + [w for t in look.trailers for w in t["words"]]
    return list(dict.fromkeys(w for w in words if w and len(w) <= see.WORD_LEN))[:see.WORDS_MOST]


def try_folder(cfg, folder, words=None):
    """Photos of the business's own, sorted by hand into folders, read as the website's would be: how often is each right? With
    trailers in the pack, both ways of telling them apart are counted side by side (see.trailer_match). Prints counts and writes
    them to HUB_HOME/see/; never a photo's name, or what was read on one."""
    reader = _reader(cfg)
    look = reader.source.look()
    if not _ready(reader):
        return 1
    known = {"yard_sign", "paperwork", "none_of_these", "trailer-neither"} | {"trailer-" + t["key"] for t in look.trailers} \
        | {"kind-" + k["key"] for k in look.kinds}
    groups = {d.name: sorted(p for p in d.iterdir() if p.is_file() and p.suffix.lower() in PHOTOS)
              for d in sorted(folder.iterdir() if folder.is_dir() else ()) if d.is_dir() and d.name in known}
    total = sum(len(v) for v in groups.values())
    if not total:
        print("No photos there: put them in folders named for what they show (%s)." % ", ".join(sorted(known)))
        return 1
    words = own_words(reader.pack, look) if words is None else words
    ways = ("reference", "form") if look.trailers else (reader.s["trailer_match"],)
    print("%d photos, each read %s; words that make one yours: %s" % (
        total, "both ways" if len(ways) == 2 else "once", ", ".join(words) or "none"))
    if reader.s["match"] == "on" and reader.matcher().state(look) == "ready":
        print("The match with your own photos is in use: photos it was made from come out better here than new ones will.")
    counts, both = {}, {"n": 0, "same_what": 0}
    for group, files in groups.items():
        kind, _, key = group.partition("-")
        for p in files:
            what = {}
            for way in ways:
                c = counts.setdefault(way, {}).setdefault(group, {"n": 0, "not_read": 0, "right": 0, "read_as": {}, "word_read": 0})
                c["n"] += 1
                reader.s["trailer_match"] = way
                try:
                    small = reader._small(reader._helper(["shrink", "1024"], p.read_bytes(), 20, reader.s))
                    got = reader.read({"image": small, "words": words, "seconds": 20,
                                       "kinds": ["product"] if kind == "kind" else ["sign", "trailer", "paper"]})
                except (OSError, Refused):
                    c["not_read"] += 1
                    continue
                f = got["form"]
                what[way] = f["what"]
                said = f["what"]
                if kind == "trailer" and f["what"] == "trailer":
                    said = "trailer-" + f["which_trailer"]
                elif kind == "kind":
                    said = "kind-" + got["product"]["main_kind"] if got["product"] else "no answer (%s)" % got["product_why"]
                c["right"] += said == group
                c["read_as"][said] = c["read_as"].get(said, 0) + 1
                c["word_read"] += bool(got["words_found"])
            if len(what) == 2:
                both["n"] += 1
                both["same_what"] += what["reference"] == what["form"]
    for way in ways:
        print(("With reference pictures:" if way == "reference" else "With the pack's words on the form:")
              if len(ways) == 2 else "Read as:")
        for group, c in counts[way].items():
            print("   %-24s %3d of %3d right; a word of yours read on %d; %s%s" % (
                group, c["right"], c["n"], c["word_read"],
                ", ".join("%s %d" % x for x in sorted(c["read_as"].items(), key=lambda x: -x[1])) or "none read",
                "; not read %d" % c["not_read"] if c["not_read"] else ""))
    if both["n"]:
        print("The same `what` both ways for %d of %d." % (both["same_what"], both["n"]))
    out = see.home() / ("try-%s.json" % time.strftime("%Y%m%d-%H%M%S"))
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps({"photos": total, "words": len(words), "counts": counts, "both_ways": both}, indent=1))
    print("Counts written to %s" % out)
    return 0
