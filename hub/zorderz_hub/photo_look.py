"""What the photo reader (see.py) is told about this business: `photo_look` in the pack's catalog.yml.

The same block stands in the website's Identity Pack, which holds what a person sees (names, tags, vehicles); here it is
the reader's instructions. Both sides keep the same closed lists, checked by the same rules: an entry that cannot be used
is left out (and named by `python -m zorderz_hub see status`), the rest stands. With no block there are no trailers to
tell apart and no product look, and the reader does the rest of its work.

    photo_look:
      trailers:                      # the business's trailers the reader can tell apart
        - {key: big, words: [Example Co], look: a red one, picture: big}
      about: planters on porches and steps
      kinds:                         # what the product look can answer; none: no product look
        - {key: porch, look: clay or metal on a porch}
      none_look: only a car, a person or a page     # what photos without any of them show; words for the answer `none`
      questions:                     # what else is asked of the product in the photo
        - key: state
          ask: is main_kind planted?
          when: {}                   # {another question: [answers]}: asked only then, else the answer is none
          options: [{key: planted, look: something grows in it}, {key: empty, look: only soil shows}]
          with_examples: {ask: "...", looks: {planted: "...", not_sure: "..."}}    # sharper words, used only beside the examples
      examples:                      # photos shown first, each with what is true of it
        - {picture: example-1, words: "Example 1 is planted: leaves stand above the rim."}

For the second opinion from the business's own labelled photos (see_match.py, `see learn`) an entry of `kinds` may also say:

        looks_like: porch            # too few photos to be told apart from that kind by looks: compared as if it were that one
        catch_all: true              # "anything else of the sort": an answer that says little
        sizes: [60x90, 60x120]       # width x height, the usual one first; or {size: 60x180, spaces: 12, often: 5}

A size may be written the ways people write one (photo_size.py). A round one is the website's to offer; it can't be measured by its
width and height, and is passed over here. `size_unit` says what a number without a unit is in (in, cm, or mm; without it inches).

For things with evenly spaced parts (pickets, shelf boards, rungs) the block may say how they are measured in a photo
(photo_measure.py). Without it nothing is measured:

      size_unit: cm
      measure:
        parts: shelf boards          # what they are, several of them
        look: a bookcase             # the thing they are part of, in a few words
        run: down                    # down: one above the other; across: side by side
        spacing: 15                  # from one to the next, in the unit of the sizes
        kinds: [bookcase]            # the kinds that have them

`none` and `not_sure` are answers to every question and never a business's own words.
"""
import hashlib
import re
from pathlib import Path

import yaml

from . import photo_size, reading

KINDS_MOST, QUESTIONS_MOST, OPTIONS_MOST, TRAILERS_MOST, EXAMPLES_MOST = 40, 6, 8, 12, 8
KEY = re.compile(r"^[a-z][a-z0-9_]{0,31}\Z")
TRAILER_KEY = re.compile(r"^[a-z][a-z0-9_]{0,23}\Z")
PICTURE = re.compile(r"^[A-Za-z0-9][A-Za-z0-9._-]{0,63}\Z")
NONE, NOT_SURE, NEITHER = "none", "not_sure", "neither"
FIXED = ("main_kind", "kinds_seen", "count")
RESERVED = frozenset({NONE, NOT_SURE, NEITHER, *FIXED})
TEXT_MOST = 600
COUNT_MOST = 20
SIZES_MOST = 40
SEEN_MOST = 6
VERSION = "look1"                    # this form's shape and its fixed words

SYSTEM = ("You fill in a short form about ONE photo taken by a worker at {WHO}. Look at the photo and fill in the form. "
          "Answer with the form only. Do not describe the photo. Do not guess: when you cannot tell, choose not_sure.")
EXAMPLES_FIRST = ("{N} first, each with what is true of it. They are NOT the photo to fill the form for. The photo to "
                  "fill the form for is the LAST one.")
PHOTO_LAST = "\n\nThe photo to fill the form for:"


def _line(v, most=TEXT_MOST):
    """One line of plain words. YAML reads a bare yes or no as true or false: it is the word again here."""
    if isinstance(v, bool):
        v = "yes" if v else "no"
    return " ".join(str(v).split())[:most].strip() if isinstance(v, (str, int, float)) else ""


def _key(v):
    return ("yes" if v else "no") if isinstance(v, bool) else v.strip() if isinstance(v, str) else ""


def _amount(v):
    """A number above 0, or None."""
    if isinstance(v, bool) or not isinstance(v, (int, float)):
        return None
    return float(v) if 0 < v < 1e9 else None


def _items(v):
    return list(v) if isinstance(v, (list, tuple)) else [] if v is None or v == "" else [v]


class Look:
    """A photo_look block held to its shape: trailers, kinds, questions, examples, and `problems`, one line for every
    entry that was left out. What a person sees of it (labels, tags, vehicles) is the website's."""

    def __init__(self, raw=None, comma=False):
        """raw: the block; comma: the business writes 1.234,56."""
        self.problems = []
        raw = raw if isinstance(raw, dict) else {}
        self.label = _line(raw.get("label"), 60)              # the product look's name, for `see status`
        self.about = _line(raw.get("about"))
        self.none_look = _line(raw.get("none_look")).rstrip(".")
        self.trailers = [
            {"key": k, "look": _line(r.get("look")),
             "words": [w for w in (_line(x, 40) for x in _items(r.get("words"))) if w],
             "picture": r["picture"] if isinstance(r.get("picture"), str) and PICTURE.match(r["picture"]) else k}
            for k, r in self._entries(raw.get("trailers"), "trailers", TRAILERS_MOST, TRAILER_KEY)]
        self.kinds = [{"key": k, "look": _line(r.get("look"))}
                      for k, r in self._entries(raw.get("kinds"), "kinds", KINDS_MOST, KEY)]
        self.questions = self._questions(raw.get("questions")) if self.kinds else []
        self.examples = self._examples(raw.get("examples")) if self.kinds else []
        # for the match with the business's own photos, and for measuring; no word of the form comes from these
        self.none = _line(raw.get("none"), 60)
        self.reader, self._tags = self._size_reader(raw, comma), {}
        self.labels, self.looks_like, self.catch_all, self.sizes = {}, {}, set(), {}
        self._more(raw.get("kinds"))
        self.measure = self._measure(raw.get("measure")) if self.kinds and raw.get("measure") else None

    @property
    def on(self):
        """Is there a product look?"""
        return bool(self.kinds)

    # ---- reading the block
    def _out(self, where, why):
        self.problems.append("photo_look.%s: %s" % (where, why))

    def _entries(self, raw, where, most, shape):
        """[(key, entry)]: the usable entries of a list, each key once, at most `most`."""
        got = []
        for i, r in enumerate(_items(raw), 1):
            k = _key(r.get("key")) if isinstance(r, dict) else ""
            if len(got) >= most:
                self._out(where, "only the first %d are used" % most)
                break
            if not shape.match(k):
                self._out("%s #%d" % (where, i), "its key must be lower-case letters, digits and _, a letter first")
            elif k in RESERVED:
                self._out("%s #%d" % (where, i), "the key %s has a meaning of its own" % k)
            elif k in [x for x, _r in got]:
                self._out("%s #%d" % (where, i), "the key %s is used twice" % k)
            else:
                got.append((k, r))
        return got

    def _questions(self, raw):
        qs = []
        for k, r in self._entries(raw, "questions", QUESTIONS_MOST, KEY):
            options = [{"key": o, "look": _line(x.get("look")), "label": _line(x.get("label"), 60)}
                       for o, x in self._entries(r.get("options"), "questions (%s).options" % k, OPTIONS_MOST, KEY)]
            if not options:
                self._out("questions (%s)" % k, "it has no answer it could get")
                continue
            sharp = r.get("with_examples") if isinstance(r.get("with_examples"), dict) else {}
            looks = {_key(o): _line(t) for o, t in (sharp.get("looks") if isinstance(sharp.get("looks"), dict) else {}).items()}
            for o in sorted(set(looks) - {x["key"] for x in options} - {NOT_SURE}):
                self._out("questions (%s).with_examples" % k, "%s is no answer that is listed" % (o or "one"))
            when = r.get("when") or {}
            qs.append({"key": k, "label": _line(r.get("label"), 60), "ask": _line(r.get("ask")), "options": options, "when": when,
                       "sharp_ask": _line(sharp.get("ask")),
                       "sharp_looks": {o: t for o, t in looks.items() if t}})
        return self._whens(qs)

    def _whens(self, qs):
        """`when` holds only with questions and answers that are listed. A question whose rule cannot be honoured is left
        out, and so is one that hung on it: asked without its rule, it would be asked where it does not apply."""
        while True:
            lists = {q["key"]: [o["key"] for o in q["options"]] for q in qs}
            for q in qs:
                raw = q["when"]
                rule = {_key(o): [_key(a) for a in _items(answers)] for o, answers in raw.items()} \
                    if isinstance(raw, dict) else None
                if rule is None or any(o == q["key"] or not answers or set(answers) - set(lists.get(o, ()))
                                       for o, answers in rule.items()):
                    self._out("questions (%s).when" % q["key"], "it names a question or an answer that is not listed")
                    qs = [x for x in qs if x is not q]
                    break
                q["when"] = rule
            else:
                return qs

    def _examples(self, raw):
        got = []
        for i, r in enumerate(_items(raw), 1):
            if len(got) >= EXAMPLES_MOST:
                self._out("examples", "only the first %d are used" % EXAMPLES_MOST)
                break
            name = r.get("picture") if isinstance(r, dict) else None
            words = _line(r.get("words")) if isinstance(r, dict) else ""
            if not isinstance(name, str) or not PICTURE.match(name) or not words or name in [e["picture"] for e in got]:
                self._out("examples #%d" % i, "it needs a picture's name of its own and the words said with it")
                continue
            got.append({"picture": name, "words": words})
        return got

    def _more(self, raw):
        """What else the entries of `kinds` say: labels, looks_like, catch_all, sizes. A kind stays without what can't be used."""
        keys, seen = [k["key"] for k in self.kinds], set()
        for r in _items(raw):
            k = _key(r.get("key")) if isinstance(r, dict) else ""
            if k not in keys or k in seen:
                continue
            seen.add(k)
            self.labels[k] = _line(r.get("label"), 60)
            if r.get("catch_all") is True:
                self.catch_all.add(k)
            like = _key(r.get("looks_like"))
            if like in keys and like != k:
                self.looks_like[k] = like
            elif r.get("looks_like"):
                self._out("kinds (%s).looks_like" % k, "it names no other kind")
            self.sizes[k] = self._sizes(r.get("sizes"), k)
        for k in [k for k, like in self.looks_like.items() if like in self.looks_like]:
            self._out("kinds (%s).looks_like" % k, "the kind it names looks like another one itself")
            del self.looks_like[k]

    def _size_reader(self, raw, comma):
        """How the business writes its sizes (photo_size.Reader)."""
        unit = _key(raw.get("size_unit")).lower()
        self.unit_said = unit in photo_size.MM
        if raw.get("size_unit") not in (None, "") and not self.unit_said:
            self._out("size_unit", "it is in, cm, or mm")
        unit = unit if self.unit_said else "in"
        limits = [photo_size.Reader(unit, comma=comma).length(x) for x in _items(raw.get("size_range"))]
        good = len(limits) == 2 and None not in limits and limits[0] < limits[1]
        return photo_size.Reader(unit, [w for w in _items(raw.get("round_words")) if isinstance(w, str)], comma, tuple(limits) if good else None)

    def _sizes(self, raw, kind):
        """[{size: "60x90cm", spaces: a whole number or None, often: a number}], each size once, without the round ones."""
        got = []
        for r in _items(raw)[:SIZES_MOST]:
            more = r if isinstance(r, dict) else {}
            text = more.get("size") if more else r
            size = self.reader.read(text)
            if size and photo_size.is_round(size):
                continue
            spaces, often = more.get("spaces"), _amount(more.get("often", 1))
            whole = isinstance(spaces, int) and not isinstance(spaces, bool) and 0 < spaces < 1000
            if not size or (spaces is not None and not whole) or not often or size in [g["size"] for g in got]:
                self._out("kinds (%s).sizes" % kind, "a size is width x height, each once (60x90), or {size: 60x90, spaces: 6, often: 5}")
                continue
            if self.unit_said or not self.reader.said(text):
                self._tags[size] = size[:-2]
            got.append({"size": size, "spaces": spaces, "often": often})
        return got

    def size_tag(self, size):
        """A size as product_ver says it: digits only, in the look's unit; with its unit only where the pack does not say in general
        which that is and wrote it beside this size."""
        return self._tags.get(size, size)

    def _measure(self, raw):
        """How things with evenly spaced parts are measured, or None: {parts, look, run, kinds, sizes: {kind: [size, ..]}}, each
        size with the number of spaces it has."""
        raw = raw if isinstance(raw, dict) else {}
        parts, run = _line(raw.get("parts"), 60), _key(raw.get("run")) or "down"
        kinds = [k for k in (_key(x) for x in _items(raw.get("kinds"))) if k in [x["key"] for x in self.kinds]]
        spacing = self.reader.length(raw["spacing"]) if raw.get("spacing") is not None else 0.0
        why = "it needs `parts`, what the evenly spaced parts are" if not parts else \
            "`run` is down or across" if run not in ("down", "across") else \
            "`spacing` is a length above 0" if spacing is None else \
            "`kinds` names no kind that is listed" if not kinds else ""
        if why:
            self._out("measure", why)
            return None
        sizes = {}
        for k in dict.fromkeys(kinds):
            for r in self.sizes.get(k, ()):
                wide, tall = photo_size.sides(r["size"])
                n = r["spaces"] or (round((tall if run == "down" else wide) / spacing) if spacing else None)
                sizes.setdefault(k, []).append(dict(r, spaces=n))
        return {"parts": parts, "look": _line(raw.get("look"), 200) or "the thing with these parts", "run": run,
                "kinds": list(dict.fromkeys(kinds)), "sizes": sizes}

    def kind_named(self, text):
        """The kind of this name, by its key or by its label as it is on screen; NONE for none of them; "" for no kind."""
        t = _key(text) if isinstance(text, bool) else _line(text, 80)
        keys = [k["key"] for k in self.kinds]
        if t in keys or t == NONE:
            return t
        low = t.casefold()
        for k in keys:
            if low and low in (k.casefold(), self.labels.get(k, "").casefold()):
                return k
        return NONE if low and low in (NONE, "none_of_these", self.none.casefold()) else ""

    def none_words(self):
        """What the answer `none` means: told that a car is none of the kinds, a model names one on a photo of a car less often."""
        return "none of these can be seen" + (": " + self.none_look if self.none_look else "")

    # ---- what the model is asked
    def system(self, trade="a company"):
        return SYSTEM.replace("{WHO}", "a company whose work is " + self.about if self.about else trade)

    def form(self, with_examples=False):
        """The form's words; `with_examples`: with each question's sharper words, where the pack has some. Those are never
        used without the example photos: words that strict alone make a model see the other answer everywhere."""
        lines = ["THE FORM", "", "main_kind: the kind the photo is mainly of.", *_choices(self.kinds),
                 "- none: %s." % self.none_words(), "- not_sure: you cannot tell.", "",
                 "kinds_seen: every kind from the list above that can be seen anywhere in the photo (not none or not_sure).", "",
                 "count: how many of main_kind can be seen in the photo. 0 when main_kind is none or not_sure."]
        for q in self.questions:
            sharp = q["sharp_looks"] if with_examples else {}
            ask = (q["sharp_ask"] if with_examples else "") or q["ask"] or "which of these is true of main_kind?"
            rule = " and ".join("%s is %s" % (o, " or ".join(a)) for o, a in q["when"].items())
            lines += ["", "%s: %s%s" % (q["key"], ask, " Only when %s; otherwise none." % rule if rule else ""),
                      *_choices([{"key": o["key"], "look": sharp.get(o["key"]) or o["look"]} for o in q["options"]]),
                      "- none: use this when main_kind is none or not_sure%s." % (", and when the question does not apply"
                                                                                 if rule else ""),
                      "- not_sure: %s" % (sharp.get(NOT_SURE) or "you cannot tell.")]
        return "\n".join(lines)

    def schema(self):
        keys = [k["key"] for k in self.kinds]
        props = {"main_kind": {"type": "string", "enum": keys + [NONE, NOT_SURE]},
                 "kinds_seen": {"type": "array", "maxItems": SEEN_MOST, "items": {"type": "string", "enum": keys}},
                 "count": {"type": "integer", "minimum": 0, "maximum": COUNT_MOST}}
        for q in self.questions:
            props[q["key"]] = {"type": "string", "enum": [o["key"] for o in q["options"]] + [NONE, NOT_SURE]}
        return {"name": "photo_look", "strict": True, "schema": {
            "type": "object", "additionalProperties": False, "properties": props, "required": list(props)}}

    def content(self, photo, examples=None):
        """The user message: the example photos with their words (data URLs, in order) when there are any, then the form,
        then the photo."""
        parts = []
        if examples:
            n = "%d example photo%s" % (len(examples), " comes" if len(examples) == 1 else "s come")
            parts.append({"type": "text", "text": EXAMPLES_FIRST.replace("{N}", n)})
            for e, url in zip(self.examples, examples):
                parts += [{"type": "text", "text": e["words"]}, {"type": "image_url", "image_url": {"url": url}}]
        text = self.form(True) + PHOTO_LAST if examples else self.form()
        return parts + [{"type": "text", "text": text}, {"type": "image_url", "image_url": {"url": photo}}]

    def ver(self, px, with_examples=False, trade="a company"):
        """Which words a photo was asked with: "look1+768+1a2b3c4d", and "+ex4" when four examples went first. The middle
        part changes with every change of the pack's words, so two readings can be told apart by it."""
        said = [self.system(trade), self.form(with_examples)] + ([e["words"] for e in self.examples] if with_examples else [])
        return "%s+%d+%s%s" % (VERSION, int(px), words_tag(*said), "+ex%d" % len(self.examples) if with_examples else "")

    # ---- the answer
    def check(self, reply):
        """The model's answer held to the form: exactly its keys, each a value of the lists, the count a whole number from
        0 to 20, kinds_seen each once; None otherwise. A question that does not apply (its `when`, or no kind) is none."""
        j = reply if isinstance(reply, dict) else reading.json_object(reply)
        lists = {q["key"]: [o["key"] for o in q["options"]] + [NONE, NOT_SURE] for q in self.questions}
        kinds = [k["key"] for k in self.kinds]
        if j is None or set(j) != {*FIXED, *lists} or j["main_kind"] not in kinds + [NONE, NOT_SURE]:
            return None
        n, seen = j["count"], j["kinds_seen"]
        if isinstance(n, bool) or not isinstance(n, int) or not 0 <= n <= COUNT_MOST:
            return None
        if not isinstance(seen, list) or len(seen) > SEEN_MOST or any(k not in kinds for k in seen):
            return None
        if any(j[k] not in answers for k, answers in lists.items()):
            return None
        there = j["main_kind"] in kinds
        got = {k: j[k] if there else NONE for k in lists}
        while True:                                       # a question that hung on one that does not apply does not either
            gone = [q["key"] for q in self.questions if got[q["key"]] != NONE
                    and any(got[o] not in answers for o, answers in q["when"].items())]
            if not gone:
                break
            got.update({k: NONE for k in gone})
        return {"main_kind": j["main_kind"], "kinds_seen": list(dict.fromkeys(seen)), "count": n if there else 0, **got}


def _choices(entries):
    return ["- %s: %s" % (e["key"], e["look"]) if e["look"] else "- %s" % e["key"] for e in entries]


def words_tag(*said):
    """Eight characters that change with any of the words said."""
    return hashlib.sha256("\x00".join(said).encode("utf-8", "replace")).hexdigest()[:8]


class Source:
    """The pack's block, read again when catalog.yml changes, so its words can be worked on without a restart. While the file
    cannot be read (half-way through an edit), the last one that could stands."""

    def __init__(self, pack_dir, comma=False):
        self.path, self.comma = Path(pack_dir) / "catalog.yml" if pack_dir else None, comma
        self._stamp, self._look = None, Look()

    def look(self):
        try:
            st = self.path.stat() if self.path else None
            stamp = (st.st_mtime_ns, st.st_size) if st else None
        except OSError:
            return self._look
        if stamp is not None and stamp != self._stamp:
            try:
                raw = yaml.safe_load(self.path.read_text(encoding="utf-8"))
                self._look = Look(raw.get("photo_look") if isinstance(raw, dict) else None, self.comma)
            except (OSError, ValueError, yaml.YAMLError):
                pass
            self._stamp = stamp
        return self._look
