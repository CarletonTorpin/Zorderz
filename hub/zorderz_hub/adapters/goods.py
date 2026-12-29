"""A priced invoice line read with care: did it sell new goods, or is it work on goods that are there already? How many, what
else does it hold, and which of two makes?

The words of a line do not always settle that. "Lamp, rewired" names a lamp and sells none; "double lamp" at 260 is two on a
line of quantity 1. The price can, together with a few facts about a product that only the business knows. The website reads
the same (ZCC_Goods in the Commission app), so that one invoice has one number of pieces there and here. This follows it step
by step, with the same names: change neither alone. The rows `goods` in tests/unit/support/sold-rule.json hold both to one
answer, and tests/test_goods.py compares the two on made-up invoices.

What the identity pack says of it (catalog.yml `charts:`):

    products[].sold_new   {from, with_work_from, ask_from, pair_from}: what one new piece sells for, in the business's money.
                          For less than `from` a line sold none; beside a word of work, one was sold from `with_work_from` on;
                          from `pair_from` "double" or "pair" is two pieces. (`ask_from` is the website's alone)
    products[].only_with  [words]: the product's name counts only beside one of these; it is a place, or an everyday word, too
    products[].on_line    [{says: [words], is: another product's name}] and [{says: [words], adds: a product's name, each:
                          true}]: what else a line of it can hold; with not_before: [words] and unless: [words]
    goods                 {from: "2027-01", free_pieces: count or skip, work_words: [words], pair_words: [words]}: from which
                          month the pieces are counted so, by the day an invoice was issued; without `from` never. Set it as
                          on the website: Commission settings, "Goods on invoices", "Pieces and the pay per piece, from"

The website can also leave work at the customer's place out of the pay by the piece (its settings `site_from`, `site_words`,
`site_items`). That is no key here: such pieces are sold like any others, and the hub counts what was sold.

Words and numbers in, numbers out: nothing is stored and nothing is logged here.
"""
import math
import re

from . import stated_count as S

L = S.L
NOT_AFTER, NOT_BEFORE = rf"(?<!{L})(?<![0-9])", rf"(?!{L})(?![0-9])"          # a whole word: nothing it goes on from, or into

# work on goods that are there already, beside doing something again (stated_count.AGAIN); not "adjustable", not "fixed"
WORK = (r"repair(?:s|ed|ing)?|servic(?:e|es|ed|ing)|svc|adjust(?:s|ed|ing|ments?)?|maintenance|maintain(?:s|ed|ing)?|"
        r"fix(?:es|ing)?|mend(?:s|ed|ing)?|clean(?:ed|ing)|tune[ -]?ups?|refurbish(?:es|ing|ment)?|recondition(?:s|ing)?")

# the same words where they are part of a sale
NO_WORK = (r"(?:free|includes?|including|incl\.?) (?:\w+ ){0,2}servic\w+|servic\w+ (?:included|plan|contract|agreement)|"
           r"(?:repair|cleaning|service) (?:kits?|cloths?|instructions?|manual)")

# before a product's name: the piece is an old one, or is taken away
AWAY = (r"old|existing|remov(?:e|es|ed|ing|als?)|(?:take|takes|took|taking) (?:off|down|out|away)|dispos(?:e|es|ed|ing|al)|"
        r"haul(?:s|ed|ing)?|get rid")

# between those words and the name: anything that does not begin something else
UP_TO = r"(?:(?! (?:new|and|with|install\w*|supply|supplies|put|add) )[^.,;:/|+&()]){0,30}"

# after a name: it is a street or a place, and no product
STREET = (r"alley|avenue|ave|beach|boulevard|blvd|circle|cir|court|ct|crescent|drive|dr|heights|highway|hwy|"
          r"lane|ln|parkway|pkwy|place|pl|road|rd|springs|street|st|terrace|ter|trail|way")

DOUBLE = r"dbls?|dble|doubles?"
PAIR = r"pairs?|sets?(?! of \d)|twins?"

# who brings a thing: it is not on the bill
BROUGHT = (r"(?:will|to) (?:purchase|buy|bring|supply|provide)|(?:customer|client|owner)(?:'?s)? (?:own|supplied|provided)|"
           r"(?:supplied|provided|brought|bought) by (?:the )?(?:customer|client|owner)")

MONTH = re.compile(r"[0-9]{4}-(?:0[1-9]|1[0-2])")
_SIGNS = (("\u2019", "'"), ("\u2018", "'"), ("\u201c", '"'), ("\u201d", '"'), ("\u00d7", "x"), ("\u2013", " | "),
          ("\u2014", " | "), ("\u00a0", " "), ("\r", ""))
_AGAIN = re.compile(rf"(?:{S.AGAIN})", re.A)


def word_list(v):
    """A list of words, or a text with commas between them: small letters, single spaces, each once."""
    out = []
    for w in v if isinstance(v, (list, tuple)) else re.split(r"[,\n]", str(v)) if isinstance(v, str) else []:
        w = " ".join(str(w).split()).lower()[:60] if isinstance(w, (str, int, float)) else ""
        if w and w not in out:
            out.append(w)
    return out[:40]


def any_of(words):
    """Any of these words, in one or in several, a space standing for a hyphen as well, as a pattern; "" for none."""
    if not words:
        return ""
    return "(?:" + "|".join(r"[\s\-]+".join(re.escape(x) for x in w.replace("-", " ").split()) for w in words) + ")(?:s|es)?"


def plain(s):
    """A line's words with a space at both ends, small letters, one spelling of the signs, and "re wire" as "re-wire"."""
    s = str(s or "").lower()
    for a, b in _SIGNS:
        s = s.replace(a, b)
    s = re.sub(r"\s+", " ", re.sub(r"\s*\n\s*", " | ", s))
    s = re.sub(rf"(?<!{L})(?<![0-9])re(?: ?- ?| )({L}{{3,}})", lambda m: "re-" + m[1] if _AGAIN.fullmatch("re" + m[1]) else m[0], s)
    return f" {s.strip()} "


def _prices(v):
    out = {}
    for k in ("from", "with_work_from", "ask_from", "pair_from"):
        n = v.get(k) if isinstance(v, dict) else None
        try:
            n = float(n) if n is not None and not isinstance(n, bool) else 0.0
        except (TypeError, ValueError):
            n = 0.0
        if 0 < n <= 1000000:
            out[k] = round(n, 2)
    return out


class Facts:
    """What is known of one product."""

    def __init__(self, product):
        p = _prices(product.get("sold_new"))
        self.least = p.get("from", 0.0)
        self.with_work, self.pair = p.get("with_work_from"), p.get("pair_from")
        self.priced = bool(p)
        self.only_with = word_list(product.get("only_with"))
        self.on_line = []
        for r in product.get("on_line") or []:
            to = "adds" if isinstance(r, dict) and r.get("adds") else "is"
            says = word_list(r.get("says")) if isinstance(r, dict) else []
            if says and str(r.get(to) or ""):
                self.on_line.append({"says": says, to: str(r[to]), "each": bool(r.get("each")),
                                     "not_before": word_list(r.get("not_before")), "unless": word_list(r.get("unless"))})
        self.on_line = self.on_line[:20]


class Goods:
    """Reads priced lines with care: `products` the pack's own rows, `items` {name: stated_count.Item}, `reader` the reader of
    numbers in words, `catalog` the `goods` part of the pack."""

    def __init__(self, products, items, reader, settings=None):
        own = settings if isinstance(settings, dict) else {}
        month = str(own.get("from") or "").strip()
        self.start = month if MONTH.fullmatch(month) else ""
        self.free = own.get("free_pieces") != "skip"
        self.items, self.reader = items, reader
        self.facts = {str(p["name"]): Facts(p) for p in products if str(p["name"]) in items}
        sold = "|".join(re.escape(re.sub(r"e$", "", w)) for w in reader.sold_again)       # work done again that the business sells is a sale
        no = S.SOLD_AGAIN + (rf"|(?:{sold}){S.AGAIN_ENDS}{NOT_BEFORE}" if sold else "")
        self.work = (any_of(word_list(own.get("work_words"))) + "|" if word_list(own.get("work_words")) else "") + \
            rf"(?!{no})(?a:{S.AGAIN})|{WORK}"
        self._pair = f"{DOUBLE}|{PAIR}" + ("|" + any_of(word_list(own.get("pair_words"))) if word_list(own.get("pair_words")) else "")
        self._works = self._word(self.work)
        self._no_work = re.compile(rf"{NOT_AFTER}(?a:{NO_WORK}){NOT_BEFORE}")
        up_to = f"(?a:{UP_TO})$"
        self._away = re.compile(rf"{NOT_AFTER}(?:{AWAY}){NOT_BEFORE}{up_to}")
        self._worked_on = re.compile(rf"{NOT_AFTER}(?:{self.work}){NOT_BEFORE}{up_to}")
        self._other_work = re.compile(rf"{NOT_AFTER}(?:{self.work}){NOT_BEFORE}[^.,;:/|+&()]{{0,40}}$")
        self._begins = re.compile(rf"(?:(?!{L}).)*(?:{self.work}){NOT_BEFORE}", re.S)
        self._names = []                                 # (product, first word, pattern)
        for p in products:
            name = str(p["name"])
            if name not in items:
                continue
            forms = []
            for n in [name, *(p.get("words") or [])]:
                n = S._name(n)
                if len(n) > 1:
                    one, many = S._forms(n)
                    forms += one + many
            for n in dict.fromkeys(forms):
                self._names.append((name, n.split(" ")[0], re.compile(rf"{NOT_AFTER}{S._spaced(n)}{NOT_BEFORE}")))

    @staticmethod
    def _word(pattern):
        return re.compile(rf"{NOT_AFTER}(?:{pattern}){NOT_BEFORE}")

    def applies(self, issued):
        """Are the pieces of an invoice of this month ("2027-01", or a whole day) counted with care?"""
        return bool(self.start) and str(issued or "")[:7] >= self.start

    def _named(self, s, service):
        """The products a text names, in the order they stand: [(name, at, end)]; the ones that are work, or the others. A name
        inside a longer one is no name of its own."""
        hits = [(name, m.start(), m.end()) for name, first, pattern in self._names
                if self.items[name].service is service and first in s for m in pattern.finditer(s)]
        out = []
        for h in sorted(hits, key=lambda h: (h[1] - h[2], h[1], h[0])):
            if all(h[2] <= o[1] or o[2] <= h[1] for o in out):
                out.append(h)
        return sorted(out, key=lambda h: h[1])

    def _speaks_of_work(self, s, hits):
        """Does the text, without the names in it, speak of work on goods?"""
        for _, at, end in reversed(hits):
            s = f"{s[:at]}@{s[end:]}"
        return self._works.search(self._no_work.sub(" ", s)) is not None

    @staticmethod
    def _is_a_place(s, before, after, with_):
        """Is a name no product where it stands: a street, or, when it needs other words beside it, without them or after "in"
        and "near"?"""
        if re.match(rf" (?:{STREET}){NOT_BEFORE}", after):
            return True
        if not with_ or re.match(rf" (?:with |w/|(?:{with_}){NOT_BEFORE})", after):
            return False
        return not Goods._word(with_).search(s) or re.search(r" (?:in|near|at|location) (?:: |\| )*$", before) is not None

    def read(self, text, head, sub, key, qty, amount):
        """What the careful reading makes of a priced line, or None when it adds nothing to the product `key` the words name:
        {is: the product the line is now ("" none), new, parts {product: pieces} (two makes), works: it speaks of work}."""
        s, one = plain(text), abs(abs(qty) - 1) < 1e-4
        hits, each = self._named(s, False), amount / max(1.0, abs(qty))
        goods, there, gone = {}, set(), set()
        for name, at, end in hits:
            f = self.facts[name]
            if not f.priced and not f.only_with:
                continue
            if self._is_a_place(s, s[:at], s[end:], any_of(f.only_with)):
                gone.add(name)
            elif self._away.search(s[:at]):
                there.add(name)
            elif f.priced:
                goods[name] = goods.get(name, False) or not self._worked_on.search(s[:at])        # worked on by itself?
        gone -= set(goods) | there
        goods = [k for k, v in goods.items() if v] or list(goods)      # "re-wire the Alta, new Brio lamp": the Brio is sold
        item = self.items.get(key)
        works = self._speaks_of_work(s, hits) or bool(item and item.service)
        new = {"is": key, "new": True, "parts": {}, "works": False}
        was = key in gone
        if was:                                          # a street or a town here: what else does the line name?
            other = sorted((h for h in hits if h[0] not in gone), key=lambda h: h[1] - h[2])
            key = other[0][0] if other else ""
            item = self.items.get(key)
        if goods:
            least = [(self.facts[g].with_work or math.inf) if works else self.facts[g].least for g in goods]
            n = max(1, self._number_before(s, goods[0])) if works and one else 1
            if each / n >= least[0] - 0.005:
                if len(goods) > 1 and each >= sum(least) - 0.005 and min(least) > 0:
                    return {**new, "is": goods[0], "parts": dict.fromkeys(goods, max(1.0, abs(qty))), "works": works}
                return {**new, "is": goods[0], "works": works}
            if item is None or key in goods or key in there or item.service:
                return self._work_on(s)
        if key in there:
            return self._work_on(s)
        if item and not item.service and not self.facts[key].priced and works and self._called_after_work(s, head, sub):
            return self._work_on(s)
        return {**new, "is": key, "new": bool(item and not item.service)} if was else None

    def _work_on(self, s):
        """Goods that are there already: the work the line names, or no product."""
        hits = sorted(self._named(s, True), key=lambda h: h[1] - h[2])
        return {"is": hits[0][0] if hits else "", "new": False, "parts": {}, "works": True}

    def _called_after_work(self, s, head, sub):
        """Is a line called after work: the work stands in its name, or begins the text? Not when it says that it supplies."""
        if self._word(S.SELLS).search(s):
            return False
        name = plain(head if str(head or "").strip() else s)
        return self._speaks_of_work(name, self._named(name, False)) or self._begins.match(plain(sub)) is not None

    def how_many(self, text, key, works, qty, amount, said):
        """How many new pieces of a product, when the price has a word in it. `said`: what the quantity and the number in the
        words come to."""
        f, q, s = self.facts[key], abs(qty), plain(text)
        one, each = abs(q - 1) < 1e-4, amount / max(1.0, q)
        least = (f.with_work or 0.0) if works else f.least

        def fits(n):
            return least <= 0 or each / n >= least - 0.005
        if f.pair is not None and q > 0:
            two = self._word(self._pair)
            if one and self._word("triples?").search(s) and fits(3):
                return 3.0
            if two.search(s) and each >= f.pair - 0.005:
                return 2 * q
            # "for a double desk" says where it goes, and "single" that it is one
            it = re.sub(rf"{NOT_AFTER}(?:for|on|in|over|into|at) (?:(?:{L}|['-])+ ){{0,2}}(?:{DOUBLE}){NOT_BEFORE}", " ", s)
            if one and least <= 0 and said < 2 and self._word(DOUBLE).search(it) and not self._word("singles?").search(s):
                return 2.0                               # nothing speaks against the words
        if not one:
            return said
        if said > 1:
            return said if fits(said) else 1.0
        n = self._number_before(s, key) if least > 0 else 0
        return float(n) if n > 1 and fits(n) else said

    def _number_before(self, s, key):
        """ "5 new white Alta": a number, words that describe, and the product's name, in one or in several. 0: none."""
        numbers = "|".join(S.NUMBERS)
        for name, at, _ in self._named(s, self.items[key].service):
            m = re.search(rf"(?<!{L})(?<![0-9.,/$#x-])([0-9]{{1,2}}|{numbers}) ((?:(?:{L}|-)+ ){{0,4}})$", s[:at]) if name == key else None
            if m and all(self.reader._describes(w) or w in S.NEUTRAL or w in self.facts[key].only_with for w in m[2].split()):
                return S.NUMBERS.get(m[1]) or int(m[1])
        return 0

    def on_top(self, text, key, new, n):
        """What a line of this product holds beside it: (the product it is then, {product: pieces} on top)."""
        rows, out, also = self.facts[key].on_line if key in self.facts else [], key, {}
        if not rows:
            return out, also
        s, fits = plain(text), set()
        brought = self._word(BROUGHT).search(s) is not None
        words = sorted(((i, w) for i, r in enumerate(rows) for w in r["says"]), key=lambda x: (-len(x[1].encode()), x[0]))
        for i, w in words:                               # "extra large" before "large"
            r = rows[i]
            if i in fits or ("adds" in r and brought) or (r["unless"] and self._word(any_of(r["unless"])).search(s)):
                continue
            stop = rf"(?! (?:(?:{L}|[0-9-])+ )?{any_of(r['not_before'])}{NOT_BEFORE})" if r["not_before"] else ""
            for m in reversed(list(re.finditer(rf"(?<!{L})(?<![0-9-]){any_of([w])}{NOT_BEFORE}{stop}", s))):
                before = s[:m.start()]
                if re.search(rf"{NOT_AFTER}(?:no|not|without|w/o) (?:the |a |an |any )?$", before) \
                        or (new and "adds" in r and self._other_work.search(before)):
                    continue
                fits.add(i)
                s = before + "~" * (m.end() - m.start()) + s[m.end():]
        for i, r in enumerate(rows):
            to = r.get("adds") or r.get("is")
            if i not in fits or to not in self.items:
                continue                                 # a row that names a product the pack does not have does nothing
            if "adds" in r:
                also[to] = also.get(to, 0) + (n if r["each"] else 1)
            elif out == key:
                out = to
        return out, also
