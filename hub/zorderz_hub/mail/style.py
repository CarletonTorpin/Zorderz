"""How the mailbox's owner writes: the phrases, greetings and sign-offs that come back again and again, and the habits
around them. Counted, not guessed: no model reads anything here.

Read from the mail the owner SENT (not drafts, chats, spam or automatic mail), and only from the owner's own words in
each message: quoted replies, forwards and the signature block are left out, so a phrase is the owner's, and a phrase
used in 40 messages counts 40, however often a long thread quotes it back.

    build(con)  -> the whole picture, kept in the index (meta 'style') until the next import
    load(con)   -> the kept picture, or None

Each phrase comes with how many messages use it, the years it spans, and up to three message ids to open.
"""
import collections
import datetime as dt
import math
import re
import statistics

from . import db

MAX_PHRASES = 60
CANDIDATES = 600            # first-pass phrases taken to the exact count
PRUNE_AT = 800_000          # first pass: runs seen once are dropped when the table reaches this size
_LETTER = r"[^\W\d_]"
_WORD = re.compile(rf"{_LETTER}+(?:['’]+{_LETTER}*)*")
_ENDS = tuple(".!?;:")
_DIGIT = re.compile(r"\d")
STOP = frozenset("the a an of to and in on for is it that this i you we be are was at as with your my me or if so but "
                 "have has will can do not our us from by they them their he she his her its am were been had would "
                 "there here what when which who how just up out about all any no yes".split())
SUBJECT_STOP = STOP | frozenset("re fw fwd new your you order message email mail update please thanks thank hi hello "
                                "question info information request follow following regarding today tomorrow".split())
_GREET = re.compile(r"^(hi|hello|hey|dear|good morning|good afternoon|good evening|morning|afternoon|greetings|howdy)\b"
                    r"(.{0,40}?)[,!:.—-]*$", re.I)
_NAME = rf"{_LETTER}(?:{_LETTER}|['’-]){{1,20}}"
_NAME_ONLY = re.compile(rf"^({_NAME})(?: ({_NAME}))?\s*[,:—-]$")
_CLOSE = re.compile(r"^(thanks|thank you|thanks again|many thanks|thx|best|best regards|kind regards|regards|warm regards|"
                    r"sincerely|cheers|take care|talk soon|respectfully|all the best|have a (?:great|good|nice) "
                    r"(?:day|weekend|evening|one)|appreciate it|much appreciated)\b.{0,30}$", re.I)


def _norm(line):
    return re.sub(r"\s+", " ", line.strip().casefold())


def _greeting(line):
    """'Hi Riley,' -> 'hi {name},' ; 'Riley,' -> '{name},' ; None when the line isn't a greeting."""
    s = line.strip()
    if len(s) > 60:
        return None
    m = _GREET.match(s)
    if m:
        rest = m.group(2).strip(" ,!:.-—")
        if rest and len(rest.split()) > 4:
            return None
        tail = "," if s.endswith(",") else ("!" if s.endswith("!") else "")
        return m.group(1).lower() + (" {name}" if rest else "") + tail
    m = _NAME_ONLY.match(s)
    if m and all(w[0].isupper() for w in m.groups() if w):
        return "{name}" + s[-1]
    return None


def _split(own, sig_lines):
    """(greeting or None, body lines, sign-off or None, signature block or '') of one message's own words.

    The sign-off is the last short closing line ("Thanks,", "Best regards") among the message's final lines; what
    follows it is the signature. With no closing, the lines that end many of the owner's messages are the signature."""
    lines = own.split("\n")
    while lines and not lines[-1].strip():
        lines.pop()
    filled = [i for i, x in enumerate(lines) if x.strip()]
    tail_start, signoff = len(lines), None
    for i in reversed(filled[-8:]):
        s = lines[i].strip()
        if len(s.split()) <= 4 and _CLOSE.match(s):
            signoff = _norm(s).rstrip(",.!") + ("," if s.endswith(",") else "")
            tail_start = i
            break
    if signoff is None:
        for i in reversed(filled[-8:]):
            if _norm(lines[i]) in sig_lines:
                tail_start = i
            else:
                break
    sig = "\n".join(x.strip() for x in lines[tail_start + (1 if signoff else 0):] if x.strip())
    body = lines[:tail_start]
    greeting = None
    for j, line in enumerate(body):
        if line.strip():
            greeting = _greeting(line)
            if greeting:
                body = body[j + 1:]
            break
    return greeting, body, signoff, sig


def _runs(sentence):
    """One sentence's pieces as runs of words: a number ends a run, and a sentence with a link or an address in it has
    none."""
    if any("http" in p or "@" in p or p.startswith("www.") for p in sentence):
        return []
    runs = [[]]
    for p in sentence:
        if _DIGIT.search(p):
            runs.append([])
        else:
            runs[-1] += _WORD.findall(p)
    return [r for r in runs if len(r) >= 3]


def _chunks(body_lines):
    """The message's own words as runs a phrase can live in: lower-case words, split at sentence ends (a line's end, or
    a mark at the end of a word: the dots inside a link are not one) and at numbers."""
    out = []
    for line in body_lines:
        sentence = []
        for piece in line.casefold().split():
            sentence.append(piece)
            if piece.rstrip("\"')]\u201d\u2019")[-1:] in _ENDS:
                out += _runs(sentence)
                sentence = []
        out += _runs(sentence)
    return out


def _ngrams(body_lines, lo=3, hi=6):
    """Every run of 3 to 6 words in the message (once each), except runs of nothing but filler words."""
    seen = set()
    for words in _chunks(body_lines):
        for n in range(lo, hi + 1):
            for k in range(len(words) - n + 1):
                gram = words[k:k + n]
                if all(w in STOP for w in gram):
                    continue
                seen.add(" ".join(gram))
    return seen


def _proposals(cands, longest=14):
    """Sayings longer than six words show up as overlapping six-word windows ("please write back if anything here" /
    "write back if anything here is" / ...). Propose the joins: a window, then the one window that carries on from its
    last five words and is used by about as many messages, and so on. A proposal is only a guess; the second pass
    counts it exactly."""
    by_head = {}
    for g, n in cands:
        w = g.split()
        if len(w) == 6:
            by_head.setdefault(" ".join(w[:5]), []).append((w, n))
    out = set()
    for g, n in cands:
        cur = g.split()
        if len(cur) != 6:
            continue
        while len(cur) < longest:
            nxt = [x for x, xn in by_head.get(" ".join(cur[-5:]), []) if abs(xn - n) <= max(1, 0.1 * n)]
            if len(nxt) != 1:
                break
            cur = cur + nxt[0][-1:]
            out.add(" ".join(cur))
    return out


def build(con, max_messages=None, save=True):
    """Count everything and keep it. Returns the picture (see the module docstring).

    Two passes over the sent mail. The first counts every run of 3 to 6 words (dropping one-off runs when the table
    grows large) to find the candidates; the second counts the candidates, and the longer sayings joined from them,
    EXACTLY, with their years and examples: what is shown is a true count, whatever the first pass dropped."""
    rows_sql = ("SELECT id, date_local, own, in_reply_to FROM messages WHERE direction = 'sent' AND junk = 0 "
                "AND draft = 0 AND chat = 0 AND automated = 0 AND own != '' ORDER BY id"
                + (f" LIMIT {int(max_messages)}" if max_messages else ""))
    # which lines are the signature? Lines that end many messages.
    tails, n_msgs = collections.Counter(), 0
    for r in con.execute(rows_sql):
        n_msgs += 1
        tails.update(set([_norm(x) for x in r["own"].split("\n") if x.strip()][-8:]))
    need = max(3, math.ceil(0.05 * n_msgs))
    sig_lines = {line for line, n in tails.items() if n >= need and len(line) <= 80}
    del tails
    # pass 1: candidates, and everything that isn't a phrase
    grams = collections.Counter()
    greetings, signoffs, sigs = collections.Counter(), collections.Counter(), collections.Counter()
    lengths, by_hour, by_day, years = [], [0] * 24, [0] * 7, collections.Counter()
    replies = starts = 0
    for r in con.execute(rows_sql):
        greeting, body, signoff, sig = _split(r["own"], sig_lines)
        if greeting:
            greetings[greeting] += 1
        if signoff:
            signoffs[signoff] += 1
        if sig:
            sigs[sig] += 1
        grams.update(_ngrams(body))
        if len(grams) > PRUNE_AT:
            for g in [g for g, n in grams.items() if n <= 1]:
                del grams[g]
        lengths.append(sum(len(_WORD.findall(x)) for x in body))
        if r["in_reply_to"]:
            replies += 1
        else:
            starts += 1
        if r["date_local"]:
            try:
                d = dt.datetime.strptime(r["date_local"], "%Y-%m-%dT%H:%M")
                by_hour[d.hour] += 1
                by_day[d.weekday()] += 1
                years[d.year] += 1
            except ValueError:
                pass
    min_df = max(3, math.ceil(0.004 * n_msgs))
    cands = sorted(((g, n) for g, n in grams.items() if n >= min_df),
                   key=lambda gn: (-gn[1] * (len(gn[0].split()) - 1.5), gn[0]))[:CANDIDATES]
    del grams
    short = {g for g, _ in cands}
    heads = {}
    for j in _proposals(cands):
        heads.setdefault(" ".join(j.split()[:6]), []).append(j)
    # pass 2: exact counts, years and examples for the candidates and the joined sayings
    exact, span, examples = collections.Counter(), {}, {}
    for r in con.execute(rows_sql):
        _, body, _, _ = _split(r["own"], sig_lines)
        got = _ngrams(body) & short
        if not got:
            continue
        hits, text = set(got), None
        for g in got:
            for j in heads.get(g, ()):
                if text is None:
                    text = " " + " | ".join(" ".join(w) for w in _chunks(body)) + " "
                if f" {j} " in text:
                    hits.add(j)
        year = (r["date_local"] or "")[:4]
        for g in hits:
            exact[g] += 1
            e = examples.setdefault(g, [])
            if len(e) < 3:
                e.append(r["id"])
            if year:
                a, b = span.get(g, (year, year))
                span[g] = (min(a, year), max(b, year))
    final = sorted(((g, n) for g, n in exact.items() if n >= min_df),
                   key=lambda gn: (-len(gn[0].split()), -gn[1], gn[0]))
    kept = []
    for g, n in final:                              # longest first: a shorter phrase inside a kept longer one, used
        if any(f" {g} " in f" {k} " and kn >= 0.7 * n for k, kn in kept):    # (nearly) only there, adds nothing
            continue
        kept.append((g, n))
    kept.sort(key=lambda gn: (-gn[1] * (min(len(gn[0].split()), 8) - 1.5), gn[0]))
    phrases = [{"phrase": g, "messages": n, "share": round(n / n_msgs, 4) if n_msgs else 0,
                "years": list(span.get(g, ("", ""))), "examples": examples.get(g, [])}
               for g, n in kept[:MAX_PHRASES]]
    out = {
        "built": db.now_iso(), "messages": n_msgs,
        "phrases": phrases,
        "greetings": [{"text": t, "messages": n} for t, n in greetings.most_common(12)],
        "sign_offs": [{"text": t, "messages": n} for t, n in signoffs.most_common(12)],
        "signatures": [{"text": t, "messages": n} for t, n in sigs.most_common(3) if n >= need],
        "habits": {
            "median_words": int(statistics.median(lengths)) if lengths else 0,
            "replies": replies, "new_threads": starts,
            "by_hour": by_hour, "by_weekday": by_day,
            "by_year": [[y, n] for y, n in sorted(years.items())],
        },
        "subjects_by_year": subjects(con),
        "notes": ["Counted from the owner's own words in mail they sent; quoted replies, forwards and the signature are "
                  "left out.", f"A phrase is listed when at least {min_df} messages use it."],
    }
    if save:
        db.set_meta(con, "style", out)
        con.commit()
    return out


def subjects(con, top=12):
    """The words that fill each year's subject lines (mail with people, both ways)."""
    per = {}
    for r in con.execute("SELECT substr(date_utc, 1, 4) y, subject_norm s FROM messages WHERE junk = 0 AND draft = 0 "
                         "AND chat = 0 AND automated = 0 AND ts IS NOT NULL AND subject_norm != ''"):
        c = per.setdefault(r["y"], collections.Counter())
        c.update({w for w in _WORD.findall(r["s"]) if len(w) > 2 and w not in SUBJECT_STOP})
    return [{"year": y, "words": [[w, n] for w, n in c.most_common(top) if n >= 2]} for y, c in sorted(per.items())]


def load(con):
    return db.get_meta(con, "style")
