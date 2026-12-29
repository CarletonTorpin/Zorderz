"""The number of pieces an invoice line says in its words: "6 x custom table lamps", "Total of 9 lamps", "(1) set of 3
lamps", "2 floor lamps, 3 desk lamps and a shelf".

The website reads the same (ZCC_Stated_Count in the Commission app), so that one invoice has one number there and here.
This follows it step by step, with the same names: change neither alone. tests/unit/support/sold-rule.json holds both to
the same words and the same answers, and tests/test_stated_count.py compares the two on made-up lines.

What is a count: a number (or one to twenty in words) that begins what is said and stands right before the product's own
name in the plural, with at most a few plain describing words between; "6 x lamp" and "lamp x 6"; "2 sets of 3 lamps".
Never a size, a price, a share, a date, a "two story", a room number, or what the product is for ("4 lamps for 4 tables").
What can be read two ways (a list with something the pack does not know, "5 lamps, 2 white lamps") is `unclear`: it counts
nothing and is said. What says no number says 0, and the line's quantity stands as billed.

Only what the line sells: one order can be billed twice (a deposit and a balance), and a bill can be for work on pieces that
were sold elsewhere. So a number beside words of payment, or led by work, is in `doubt`: "50% deposit, 7 table lamps",
"Delivery, 7 table lamps", "Repair 7 table lamps", "Install 7 table lamps". "Supply and install 7 table lamps" and "7 table
lamps, installed" sell them.

Work done again ("Rekey 3 locks") is work on pieces that are there already, unless the business sells that work and says so
(`work_again`): then the line counts like any other, as it is billed.

The words are English, with the pack's own product words in any language. A business adds its own in the pack
(catalog.yml `charts: counting:`), as it does on the website: `work_again` stands there under Commission's "Reading
invoices", the others are the filters `zcc_number_words` and `zcc_describing_words`.

Words in, numbers out: nothing is stored and nothing is logged here.
"""
import re
import unicodedata

MAX = 99                     # a number in words above this is a lot sold as one, a model or a price
BETWEEN = 4                  # at most this many describing words between a number and the name

NUMBERS = {"one": 1, "two": 2, "three": 3, "four": 4, "five": 5, "six": 6, "seven": 7, "eight": 8, "nine": 9, "ten": 10,
           "eleven": 11, "twelve": 12, "thirteen": 13, "fourteen": 14, "fifteen": 15, "sixteen": 16, "seventeen": 17,
           "eighteen": 18, "nineteen": 19, "twenty": 20}
MONTHS = (r"january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|"
          r"apr|jun|jul|aug|sept?|oct|nov|dec")

# what a number before it measures
MEASURE = (r"inch(?:es)?|ft|feet|foot|yds?|yards?|mm|cm|m|km|mil|mils|sq|lbs?|kg|g|oz|w|watts?|v|volts?|amps?|k|"
           r"gal|gallons?|l|lit(?:er|re)s?|ml|cl|quarts?|qts?|pints?|tons?|tonnes?|hp|psi|btus?|rpm|gb|tb|mb|mp|"
           r"mah|miles?|mph|acres?|count|ct|carats?|karats?|gauge|ga|ply|hours?|hrs?|h|minutes?|mins?|days?|"
           r"weeks?|months?|years?|yrs?|am|pm|stor(?:y|ies|ey|eys)|percent|degrees?")

# what a number after it only names: "option 2", "side 4"
LABEL = (r"no|nr|number|option|phase|side|unit|step|model|type|size|series|version|building|bldg|suite|apt|"
         r"apartment|gate|code|story|floor|level|room|lot|page|ref|invoice|estimate|po|job|bay|zip")

# after one of these a number says where, or for what, and not how many were sold
BEFORE = (
    "for", "per", "on", "in", "over", "at", "to", "into", "onto", "from", "between", "behind", "under", "above",
    "near", "beside", "by", "with", "without", "except", "like", "than", "until", "least", "most", "fits",
    "covers", "covering", "holds", "matches", "matching", "of", "or", "not", "was", "were",
)

# may stand between a number and its name; so may a word that ends in "ed" ("painted")
DESCRIBING = (
    "white", "black", "grey", "gray", "silver", "gold", "golden", "brown", "red", "blue", "green", "yellow",
    "orange", "pink", "purple", "beige", "cream", "ivory", "bronze", "brass", "chrome", "copper", "nickel",
    "clear", "matte", "satin", "dark", "bright", "small", "medium", "large", "big", "little", "tall", "short",
    "long", "wide", "narrow", "mini", "jumbo", "giant", "round", "square", "oval", "flat", "upper", "lower",
    "left", "right", "front", "rear", "back", "side", "top", "bottom", "inside", "outside", "indoor", "outdoor",
    "interior", "exterior", "wood", "wooden", "oak", "pine", "walnut", "maple", "cherry", "birch", "teak",
    "bamboo", "metal", "steel", "stainless", "iron", "aluminum", "aluminium", "glass", "plastic", "vinyl",
    "leather", "cotton", "linen", "wool", "silk", "paper", "ceramic", "stone", "marble", "granite", "rubber",
    "used", "old", "vintage", "antique", "standard", "regular", "basic", "deluxe", "premium", "modern",
    "classic", "plain", "matching", "double", "replacement", "spare", "additional", "extra", "assorted",
    "various", "wall", "ceiling", "floor", "desk", "kitchen", "office", "garden",
)

# may stand before a number that counts, beside the product's own name and the words for work on it
LEAD = (
    "a", "the", "total", "lot", "of", "set", "sets", "new", "custom", "supply", "supplied", "sale", "sold",
    "made", "make", "build", "built", "order", "ordered", "qty", "quantity", "~",
)

# describing words that say nothing about which sort: "3 separate lamps"
NEUTRAL = ("separate", "individual", "custom", "new", "total", "such", "identical", "single", "different", "~")

# the pieces a plural of any product may be called by
PIECES = ("pieces", "pcs", "units")

# counted in a list, but nothing that is sold
NO_THING = (r"rooms?|bedrooms?|bathrooms?|floors?|levels?|sides?|walls?|corners?|trips?|visits?|times?|people|"
            r"persons?|men|man|coats?|colou?rs?|sizes?|sorts?|kinds?|types?|options?|phases?|locations?|places?|"
            r"areas?|spots?|holes?|screws?|bolts?|nails?|bulbs?|keys?|ones?|left|right|more|extra|others?")

# beside a number these say that the line may bill the pieces a second time, or pieces that somebody else supplied
DOUBT = (r"deposits?|down ?payments?|payments?|pre-?pay(?:s|ing|ments?)?|install?ments?|partial|final (?:bill|"
         r"billing|invoice|half|draw|due)|final(?= \||$)|(?:first|second) half|half (?:now|down|up[ -]?front|"
         r"due|payments?)|remaining|remainder|rest (?:due|now|later|on|upon|to follow)|retainer|milestones?|"
         r"part \d+|up[ -]?front|(?:on|upon|at) completion|to start|(?<!self )(?<!soft )closing|quoted|shown|"
         r"billed|taken|(?:\d+!?|~|pay|paid|bill|rest|others?) later|(?:less|minus) \d+|(?:suppli|"
         r"furnish)ed by|(?:customer|client|owner)s?[ -](?:suppli|furnish)ed")

# the same, read in the line as it is written: "payment 1 of 2", "50% now", "1/2 down", "2nd half", "stage 2"
SHARE = (r"\b\d+\s+of\s+\d+\b|\d\s*%\s*(?:now|down|due|up[ -]?front|on)\b|\b(?:1st|2nd)\s+half\b|"
         r"(?:(?<![\d\/.])1\/[234]|½|⅓|¼)\s*(?:now|down|due|up[ -]?front|payment|deposit|paid|on (?:order|"
         r"completion|delivery|approval|signing))\b|(?:^|[,(\n-])\s*(?:1\/[234]|½|⅓|¼)\s*(?=[()\n]|$)|"
         r"\b(?:stage|phase|draw)\s*#?\s*(?:\d+|one|two|three|four)\b")

# "balance" and "progress" say so with a word of payment beside them, before the product or its number, or at the end of
# the line; not "balance weights", "progress photos"
OWED = (r"(?:balance|progress) (?:due|owed|owing|outstanding|unpaid|open|pay|payable|payments?|paid|bill|"
        r"billed|billing|invoiced?|claims?|draws?|deposit|remaining|later|now|on|upon|at|after|of (?:payment|"
        r"the|order|account|contract|invoice|job)|to (?:pay|be|follow))|(?:due|pay|payment|paid|final|"
        r"outstanding|unpaid|open|half|bill|billing|invoice) (?:balance|progress)|(?:balance|"
        r"progress)(?: (?:of|on|for|the))*(?= (?:\d|@))|(?:balance|progress)(?= \||$)")

# no balance is no doubt, and neither is one that holds a lamp up
NOT_OWED = (r"(?:no|zero|nil|without)(?: (?:remaining|further|open|outstanding))? balance(?: (?:due|owed|owing|"
            r"remaining|left|outstanding))?|(?:counter|color|colour|white|in) balance")

# work that often comes with a sale
SETTING = (r"instal(?:l|ls|led|ling|lations?)|deliver(?:s|ed|ing|y|ies)?|labou?r|fit(?:s|ted|ting)?|mount(?:s|ed|"
           r"ing)?|assembl(?:e|es|ed|ing|y)|set-? ?up|hang|hanging|hung|paint(?:s|ed|ing)?|pick-? ?up")

# work on pieces that are there already
MENDING = (r"repair(?:s|ed|ing)?|remov(?:e|es|ed|ing|als?)|clean(?:s|ed|ing|up)?|servic(?:e|es|ed|ing)|haul(?:s|"
           r"ed|ing)?|mov(?:e|es|ed|ing)")

# doing something again: "rewire", "re-anchored"; not "replacement", which describes a piece that is sold
AGAIN = (r"re-\w+|redid|re(?:anchor|arrang|assembl|attach|bolt|build|built|cabl|calibrat|carpet|caulk|cement|coat|"
         r"condition|configur|connect|cover|cut|decorat|design|do|fasten|fill|finish|fit|fix|fram|fresh|"
         r"furbish|glaz|glu|grout|hab|hang|hing|hung|inspect|install|instat|key|lamp|level|lin|locat|lock|mad|mak|mesh|model|"
         r"mount|nail|new|novat|open|order|pack|paint|panel|patch|pip|plac|plaster|plumb|point|polish|position|"
         r"pot|program|purpos|roof|rout|sand|screen|seal|seat|secur|set|shap|shingl|siz|solder|spray|stain|stock|stor|string|strung|"
         r"styl|surfac|test|thread|tighten|til|touch|trim|tun|upholster|us|varnish|wax|weav|weld|wir|work|"
         r"wrap)[a-z]?(?:e|es|ed|ing|s|als?|ations?|ions?)?")

# how such a verb ends, after its stem: "rekey", "rekeys", "rekeyed", "rekeying"
AGAIN_ENDS = r"[a-z]?(?:e|es|ed|ing|s|als?|ations?|ions?)?"

# trades' words for work done again: with a pack that has no `work_again`, a line with one counts as it is billed
WORK_AGAIN_BEFORE = (
    "rebolt", "recable", "recarpet", "recaulk", "recoat", "reframe", "reglaze", "regrout", "rehang", "rehinge",
    "rekey", "relamp", "remesh", "repaint", "repanel", "repipe", "replaster", "replumb", "repoint", "repot",
    "reroof", "resand", "rescreen", "reseal", "reshingle", "resolder", "restain", "restring", "resurface",
    "rethread", "retile", "reupholster", "revarnish", "rewax", "reweave", "reweld", "rewire", "rewrap")

# what was taken back: no doubt on a line that takes back
BACK = (r"returns?|returned|returning|(?:came|brought|sent|given) back")

# after the number these are part of the sale ("7 table lamps, installed"), unless another line sells the pieces
DONE = (r"instal(?:l|ls|led|ling|lations?)|deliver(?:s|ed|ing|y|ies)?")

# after the number these say that the pieces were there already: nobody sells a "repaired" lamp. Not "clean lines",
# "service included", a "repair kit"
MENDED = (r"(?:repair(?:s|ed|ing)?|remov(?:e|es|ed|ing|als?)|cleaned|cleaning|servic(?:ed|ing)|hauled|hauling|"
          r"haul|moved|moving)(?! (?:kits?|cloths?|instructions?|manual)(?: |$))")

# what was done again to a piece that is sold ("refurbished"), or to something else ("kitchen remodeling")
SOLD_AGAIN = (r"re-?(?:furbish|condition|model|decorat|design|novat|open|order|new|us)")

# before the number these say that the line sells the pieces, whatever is done with them as well
SELLS = (r"suppl(?:y|ies|ied|ying)|sells?|selling|sold|sales?|furnish(?:es|ed|ing)?|new(?! (?:york|jersey|"
         r"england|hampshire|mexico|orleans|haven|zealand|delhi|castle|london)(?: |$))")

# work on a product: such a line speaks of pieces another line may already sell
WORK = (r"install\w*|deliver\w*|fit(?:ting|ted)?|assembl\w*|set-?\s?up|remov\w*|mov(?:e|es|ed|ing)|repair\w*|"
        r"mount\w*|hang|hanging|hung|labou?r|service|servicing|clean\w*|restor\w*|refinish\w*|paint\w*|"
        r"haul\w*|pick-?\s?up")

# after a count these say that it may not have been sold
NOT_SOLD = (r"(?:^| )(?:not (?:yet|incl(?:uded)?|sold|taken|needed|ordered|wanted|approved)|excluded|optional|declined|"
            r"cancell?ed)(?: |$)")


_BMP = [chr(i) for i in range(0x10000)]
# a letter, for a pattern: \w without digits, the underscore and the likes of a half, a square and a Roman numeral
L = r"[^\W\d_" + "".join(c for c in _BMP if unicodedata.category(c) in ("No", "Nl")) + "]"
SIGN = "[" + "".join(re.escape(c) for c in _BMP if unicodedata.category(c) == "Sc") + "]"
A = re.ASCII                 # where the website's own pattern reads bytes: \b, \d, \s and \w are the plain ones
del _BMP

_ANY = re.compile(r"\d", A)
_COUNT = re.compile(r"(\d{1,3})(!?)", A)
_AFTER = re.compile(r"(?:x ?)?(\d{1,3})(!?)", A)
_OF = re.compile(r"(\d{1,2})!?", A)
_WORK = re.compile(rf"(?:^| )(?:{WORK})(?: |$)", A)
_NOT_SOLD = re.compile(NOT_SOLD, A)
_NO_THING = (re.compile(rf"(?:^| )(?:{NO_THING})$", A), re.compile(rf"(?=\w*s |people |men )(?:{NO_THING}) ", A))
# a number that stands after a word, and does not say where or for what
_OWN_NUMBER = re.compile(rf"(?:^| )(?!(?:{'|'.join(BEFORE)}) )\S+ \d{{1,3}}!?(?: |$)", A)
_BACK, _DONE, _ORDERED, _SELLS, _SUPPLIES = (re.compile(rf"(?:^| )(?:{w})(?: |$)", A) for w in (
    BACK, DONE, "ordered", SELLS, rf"(?!new)(?:{SELLS})|parts(?: and)? labou?r"))
_SHARE = re.compile(SHARE, A | re.I)
_NOT_OWED = re.compile(rf"(?:^| )(?:{NOT_OWED})(?= |$)", A)
_AGAIN_VERB = re.compile(rf"re-?{L}{{2,}}", re.I)
_CODE = re.compile(rf"\(\s*{L}{{1,3}}(?:\s*[/,&+]\s*{L}{{1,3}})*\s*\)(?=\s*(?:\n|$))")              # a salesperson's
_SETTING = re.compile(SETTING, A)
_NEW = re.compile(r"\d+!? (?:x )?(?:[^@\d| ]+ ){0,3}new (?:[^@\d| ]+ ){0,3}@", A)
_NO_PIECES = (                                                                                             # in this order
    (re.compile(r"\d+!? (?:x )?sets? of (?=\d)", A), ""),
    (re.compile(r"(^| )\d+!? (?:[^@| ]+ )?(?!(?:left|right|more|extra|ones?|others?)(?: |$))"
                rf"(?:{NO_THING})(?= |$)", A), r"\1"),                                                      # rooms, trips, men
    (re.compile(rf"((?:^| )(?:{'|'.join(w for w in BEFORE if w != 'of')})) \d+!?(?= |$)", A), r"\1"),      # "for 4 tables"
    (re.compile(r" +", A), " "))
_ED = re.compile(rf"{L}{{3,}}ed")
_SPLIT = re.compile(r"(\s-\s|\s/\s|:|\.(?=\s|$)|[(),;&+\n]|"
                    r"\b(?:and|plus|including|incl|of which|to include|consisting of|made up of)\b\.?)")
_SAME = (("!", " "), ("~", " "), ("\r", ""), ("\t", " "), ("\u00a0", " "), ("\u00d7", "x"), ("\u2019", "'"), ("\u2018", "'"),
         ("\u2032", "'"), ("\u201c", '"'), ("\u201d", '"'), ("\u2033", '"'), ("\u2013", " - "), ("\u2014", " - "))


_SIGNED = re.compile(rf"(?<!\d)(?<!\d\s){SIGN}\s*\(\s*(\d{{1,3}})\s*\)|\(\s*(\d{{1,3}})\s*\)\s*{SIGN}(?!\s*\d)", A)
MONEY = "(¤%s)"                # the sign that stands for any currency
_BRACKET = re.compile(r"\(\s*(\d{1,3})\s*\)", A)


def prices_as_money(text, qty, cents):
    """The text with a price in brackets written as one: "Table lamp (240)" on a line of 240.00, or of two at 240.00 each, and
    "$ (240)", become "(¤240)". That is money to every reader of numbers, and no number of pieces."""
    text = str(text or "")
    if "(" not in text:
        return text
    text, cents = _SIGNED.sub(lambda m: MONEY % (m[1] or m[2]), text), abs(cents or 0)

    def price(m):
        n = 100 * int(m[1])
        return MONEY % int(m[1]) if n == cents or abs(n * abs(qty) - cents) < 0.5 else m[0]
    return _BRACKET.sub(price, text) if cents else text


class _Work:
    """The patterns for work in a line. `sold`: the work done again that the business sells ("rekey"), which is left out."""

    def __init__(self, sold=()):
        stems = "|".join(re.escape(re.sub(r"e$", "", w.lower())) for w in sold)
        again = rf"(?!(?:{stems}){AGAIN_ENDS}(?: |$))(?:{AGAIN})" if stems else AGAIN
        led = rf"{SETTING}|{MENDING}|{again}"
        # something done again to the pieces themselves ("rewired"), after the number
        redone = rf"(?!{SOLD_AGAIN})(?=\S+(?:ed|ing|hung|built)(?: |$))(?:{again})"
        self.doubt = re.compile(rf"(?:^| )(?:{DOUBT}|{OWED}|(?:{led}) only)(?: |$)", A)
        self.mended = re.compile(rf"(?:^| )(?:{MENDED}|{redone})(?: |$)", A)
        self.describing = re.compile(rf"(^| )(?:(?=\S+ed )(?:{again})|rebuilt|remade|painted|mounted|fitted|assembled|hanging) "
                                     r"(?=(?:[^@\d| ]+ ){0,2}@)", A)
        self.name_leads = re.compile(rf"(?:{led})(?: |$)", A)
        self.name_ends = re.compile(rf" (?!{SOLD_AGAIN}|painted$)({led})$", A)                             # "bench, painted" is a sort
        self.leads = re.compile(rf"(?:[^\d]*\| )?({led}) (?:[^\d]* )?(?=\d)", A)                          # it begins the line
        self.before_number = re.compile(rf"(?:^| )({led})(?: (?:of|the|all|away|up|\|))* (?=\d+!?(?: |$))", A)


def _name(s):
    return re.sub(r"[\s-]+", " ", str(s or "").lower()).strip()


def _spaced(name):
    """A name as a pattern in which a space may be a hyphen."""
    return r"[\s-]+".join(re.escape(w) for w in name.split(" "))


def _without_digits(s):
    """A name's digits as the letter of no number: "5 light chandelier" -> "# light chandelier"."""
    return re.sub(r"\d+", "#", s)


def _forms(n):
    """(the name as it may be written for one, for several)."""
    one, many = [n], []
    if n.endswith("ves"):
        one = [n[:-3] + "f", n[:-3] + "fe"]
    elif re.search(r"[^aeiou]ies$", n):
        one = [n[:-3] + "y"]
    elif re.search(r"(?:s|x|z|ch|sh)es$", n):
        one = [n[:-2], n[:-1]]
    elif re.search(r"[^s]s$", n):
        one = [n[:-1]]
    if one != [n]:
        return one, [n, n + "es"]            # written for several already, or ends in an s of its own ("canvas")
    many = [n + end for end in ("s", "es", "n", "en")]
    if re.search(r"[^aeiou]y$", n):
        many.append(n[:-1] + "ies")
    if re.search(r"fe?$", n):
        many.append(re.sub(r"fe?$", "ves", n))
    return one, many


class Item:
    """A product as the reader needs it. `names`: every phrase that names it; `unit`: what several pieces of it are called
    ("panels"); `service`: it is work, and may name what it is done to."""

    def __init__(self, id, names, unit="", service=False):
        self.id, self.service = id, bool(service)
        any_, many_, last, self.numbered = [], [], list(PIECES), []
        self.unit = [_name(unit).split(" ")] if _name(unit) else []
        if _name(unit):
            last.append(_name(unit))
        for raw in names:
            n = _name(raw)
            if len(n) < 2:
                continue
            if _ANY.search(n):
                self.numbered.append(n)
                n = _without_digits(n)
            one, many = _forms(n)
            any_ += one + many
            many_ += many
            head, space, end = n.rpartition(" ")
            if space and len(end) > 2:
                last += _forms(end)[1]
        self.last_words = set(last) - set(PIECES)
        self.said = [re.compile(rf"(?<!{L})(?<![\d#]){_spaced(n)}(?!{L})(?!\d)") for n in
                     (" ".join(x) for x in self._longest(any_))]
        self.any, self.many, self.last = (self._longest(x) for x in (any_, many_, last))
        self.numbered = sorted(dict.fromkeys(self.numbered), key=lambda s: -len(s.encode()))

    @staticmethod
    def _longest(names):
        return [n.split(" ") for n in sorted(dict.fromkeys(names), key=lambda s: -len(s.encode()))]


def _name_at(w, at, names):
    """How many words of `w` from `at` on are one of these names, 0 for none."""
    for n in names:
        if w[at:at + len(n)] == n:
            return len(n)
    return 0


def _names_it(words, item):
    return any(_name_at(words, at, item.any) for at in range(len(words)))


def _fits(n):
    return 0 < n <= MAX


def _says_work(words):
    return _WORK.search(" ".join(words)) is not None


def _get(w, i):
    return w[i] if 0 <= i < len(w) else ""


def _is_thing(phrase):
    """Is this phrase, which the pack does not know, a thing that is sold, and not a room, a coat of paint or a screw?"""
    return not _NO_THING[0].search(phrase) and not _NO_THING[1].match(phrase)


def nothing(**more):
    """What read() gives back: `n` pieces of the product, 0 when the words say none; `parts` {product: pieces} when the line
    lists several; `unclear`: it can be read two ways; `items`: the known products of an unclear line; `list`: it is unclear
    because it lists several things; `sets`: n is so many to a set; `bracket`: the number stood in brackets; `work`: the line
    speaks of work on the product before it says the number; `doubt`: a number is said, and the line may not sell those
    pieces: "yes"; "back" when they were taken back; "after" when the work in it stands after the number, so that it sells
    them unless another line of the invoice does (_doubt())."""
    return {"n": 0, "parts": {}, "unclear": False, "items": [], "list": False, "sets": False, "bracket": False,
            "work": False, "doubt": "", **more}


def _marked(plain, items):
    """Words and numbers alone; "@" the product, "|" the end of a line. A salesperson's code at the end of one is left out."""
    plain, last = _CODE.sub(" ", plain), []
    for item in items:
        last += [" ".join(w) for w in item.last]
        for name in item.said:
            plain = name.sub(" @ ", plain)
    s = re.sub(r"(?:[^\w@#!~|-]|_)+", " ", plain.replace("|", " ").replace("\n", " | ")).strip()
    return re.sub(rf"(^| )(?:{'|'.join(re.escape(w) for w in last)})(?= |$)", r"\1@", s)


_CALLED_FOR = re.compile(r"(^| )service calls? (?=@ [0-9])")


def _doubt(text, plain, items, work):
    """May the line not sell the pieces it gives a number of? What a product is called says nothing ("Window cleaning" is that
    service). `items`: the products the line speaks of. Then:

      * words of payment in parts (DOUBT, OWED, SHARE), and work "only": "yes";
      * work decides where it leads: it begins the line, or stands right before the number ("Install 7 ...", "Delivery of 7
        ..."): "yes", unless the line says before the number that it sells them ("Supply and install 7 ..."), or they are new;
      * after the number, mending is work on pieces that were there already ("7 table lamps repaired"): "yes". Being installed
        or delivered is part of the sale ("7 table lamps, installed"): "after". Not when a second number of pieces stands
        there ("7 table lamps, 4 delivered"): "yes";
      * taken back, and nothing else: "back". "" when nothing says any of this."""
    s = _marked(plain, items)
    if all(i.service for i in items):
        s = _CALLED_FOR.sub(r"\1", s)                             # "Service call: lamp rewiring 2 lamps": the work is what is sold
    if work.doubt.search(_NOT_OWED.sub("", s)) or _SHARE.search(text):
        return "yes"
    s = work.describing.sub(r"\1", s)                            # "refurbished table lamps": what they are
    for pattern, to in _NO_PIECES:
        s = pattern.sub(to, s)
    s = s.strip()
    for m in [m for m in (work.leads.match(s), ) if m] + list(work.before_number.finditer(s)):
        if not _SELLS.search(s[:m.end()]) and not (_SETTING.fullmatch(m.group(1)) and _NEW.match(s, m.end())):
            return "yes"
    number = _ANY.search(s)
    at = number.start() if number else len(s)
    if work.mended.search(s[at:]) and not _SELLS.search(s[:at]):
        return "yes"
    after = _DONE.search(s[at:]) is not None
    if (after or _ORDERED.search(s[at:])) and len(re.findall(r"(?:^| )\d+!?(?= |$)", s, A)) > 1:
        return "yes"
    return "back" if _BACK.search(s) else "after" if after else ""


class Reader:
    """Reads lines with the shared words and a business's own: `number_words` {word: number}, `describing_words` [word],
    `months` [name of a month in its own language], `work_again` [verb: work done again that it sells, "rekey"]."""

    def __init__(self, number_words=None, describing_words=None, months=None, work_again=()):
        self.sold_again = [w.strip().lower() for w in work_again or () if isinstance(w, str) and _AGAIN_VERB.fullmatch(w.strip())]
        self._work = _Work(self.sold_again)
        self.numbers = dict(NUMBERS)
        for w, n in (number_words or {}).items():
            if isinstance(w, str) and w.strip() and isinstance(n, int) and not isinstance(n, bool) and n > 0:
                self.numbers[w.strip().lower()] = n
        self.describing = set(DESCRIBING) | {w.strip().lower() for w in describing_words or [] if isinstance(w, str)}
        own = "|".join(re.escape(w) for w in self.numbers)
        self._words = re.compile(rf"(?<!{L})(?:{own})(?!{L})", re.I)
        self._number = re.compile(rf"(?<!{L})(?<![\d-])({own})(?!{L})(?!\d)")
        month = MONTHS + "".join("|" + re.escape(m.lower()) for m in months or [] if isinstance(m, str) and m)
        num = r"\d+(?:[ -]\d+/\d+|/\d+|[.,]\d+)?"
        dim = num + r"""\s*(?:"|''|'|(?:inch(?:es)?|in|ft|feet|foot|cm|mm|m)\b\.?)?"""
        self._no_counts = [re.compile(p, f) for p, f in (
            (rf"{SIGN}\s*\d[\d.,]*|(?<![\d.,])\d[\d.,]*\s*{SIGN}", 0),                             # a price
            (r"\b\d{4}-\d{1,2}-\d{1,2}\b|\b\d{1,2}([/.-])\d{1,2}\1\d{2,4}\b", A),                  # a date
            (rf"\b(?:{month})\b\.?\s+\d{{1,2}}(?:st|nd|rd|th)?\b|"
             rf"\b\d{{1,2}}(?:st|nd|rd|th|\.)?\s+(?:of\s+)?(?:{month})\b", 0),
            (r"\+?\b\d{3}[-. ]\d{3}[-. ]\d{4}\b", A),                                              # a phone
            (rf"{dim}\s*(?:x|by)\s*{dim}(?:\s*(?:x|by)\s*{dim})*", A),                             # a size
            (r"(?:\b\d+[ -])?\b\d+/\d+\b", A),                                                     # 5/8
            (r"\b\d+[.,]\d+\b|\b\d{4,}\b", A),
            (r"\b\d+(?:-|\s+(?:to|or|of)\s+)\d+\b", A),                                            # 4-6, 2 or 3, 2 of 3
            (rf"""\b\d+\s*(?:"|''|'(?!{L})|%|\u00b0|-?\s?(?:{MEASURE})\b(?!')|"""
             r"in\b\.?(?!\s+(?:the|a|an|all|each|every|total|stock)\b))", 0),
            (r"\b\d+(?:st|nd|rd|th)\b", A),
            (rf"\b\d+-(?={L})(?:{L}|-)+", 0),                                                      # 3-light, 2-drawer
            (rf"(?:\b(?:{LABEL})\b\.? *#? *|# *)\d+\b", A))]

        self._colon = re.compile(rf"(?<={L})\s*:\s*(\d{{1,3}})(?:\s*(?:{'|'.join(PIECES)})\b)?(?=\s*(?:$|[,;.\n(]))"
                                 r"(?!\s*,\s*\d+\s*(?:$|[,;.\n]|and\b))")

    # ------------------------------------------------------------ one line
    def read_line(self, name, text, item, find):
        """What a line says whose name and text stand apart. A number both say in the same words counts once; where both say a
        number and it is not that, and the two together would come to more than either, the line can be read two ways."""
        if _name(name) == _name(text):
            return self.read(name, item, find)
        both = self.read(f"{name}\n{text}", item, find)
        if not both["n"] and not both["parts"] and not both["unclear"]:
            return both

        def says(r):
            return r["parts"] or ({item.id: r["n"]} if r["n"] else {})
        a, b = self.read(name, item, find), self.read(text, item, find)
        one, two = says(a), says(b)
        if not one or not two:
            return both
        if one == two and self._same_words(name, text, item):
            said = {a["doubt"], b["doubt"]}            # each by itself: together they hold the number twice
            return {**a, "doubt": next(d for d in ("yes", "back", "after", "") if d in said)}
        if any(n > max(one.get(k, 0), two.get(k, 0)) for k, n in says(both).items()):
            items = list({**one, **two})
            return nothing(unclear=True, items=items, list=len(items) > 1)
        return both

    def bills_work(self, name, text, item):
        """Is a line called after work on the product, with no word that it supplies it: "Table lamp installation",
        "Installation" with the product under it, "Labor to install table lamps"? 2: beside another line that sells the product
        it bills no pieces, whatever its quantity. 1 when the name only ends in "installed" or "delivered": that is a sale too,
        unless a plain line sells the product. 0: no; "Table lamp, painted" says which sort it is, as "painted table lamp" does."""
        s = _marked(self._plain(name or text, item.numbered), [item])
        if _SUPPLIES.search(s + " " + _marked(self._plain(text, item.numbered), [item])):
            return 0
        s = self._work.describing.sub(r"\1", s).rstrip(" ~")
        if self._work.name_leads.match(s):
            return 2
        m = self._work.name_ends.search(s)
        return 0 if not m else 1 if m.group(1) in ("installed", "delivered") else 2

    def _same_words(self, a, b, item):
        """Of the words that stand with their numbers: does one of the two say nothing that the other does not say too?"""
        def words(s):
            return {w for c in self._chunks(self._plain(s, item.numbered).replace("!", ""))
                    if not c["aside"] and any(re.fullmatch(r"\d+", w, A) for w in c["words"])
                    for w in c["words"] if w not in ("x", "~")}
        a, b = words(a), words(b)
        return a <= b or b <= a

    def read(self, text, item, find):
        """What one line says of `item`, the product it was matched to (nothing()). `find`: a phrase -> the Item it names, or
        None."""
        text = str(text or "")
        if not _ANY.search(text) and not self._words.search(text):
            return nothing()                                      # most lines
        plain = self._plain(text, item.numbered)
        if not _ANY.search(plain):
            return nothing()
        chunks = self._chunks(plain)

        # the things the line lists: "2 floor lamps", "3 desk lamps", "a shelf"
        things, listed = {}, False
        for i, c in enumerate(chunks):
            phrase = "" if c["aside"] else self._listed_thing(c["words"], listed)
            if not phrase:
                continue
            listed = True
            it = item if "#" in phrase and _name_at(phrase.split(" "), 0, item.any) else find(phrase)
            things[i] = (phrase, it)
        known = {it.id: it for _, it in things.values() if it}
        if len(known) > 1:
            parts = self._parts(chunks, things, known, find)
            if parts is None:
                return nothing(items=list(known), unclear=True, list=True)
            return nothing(items=list(known), parts=parts, doubt=_doubt(text, plain, known.values(), self._work))
        if known and item.id not in known and item.service and self._named_before(chunks, next(iter(things)), item):
            return nothing()                                      # "Lamp rewiring, 3 lamps": one service, and what it is done to
        if known and (item.id not in known or self._something_else(chunks, things, item)):
            return nothing(unclear=True, items=[item.id], list=True)

        counts = self._counts(dict(enumerate(chunks)), item)
        n = self._together(counts)
        if n is None:
            return nothing(unclear=True, items=[item.id])
        if n and self._another_item(chunks, things, item, find):
            return nothing(unclear=True, items=[item.id], list=True)
        # "Final payment for 7 table lamps": no count of what is sold, but a number
        doubt = _doubt(text, plain, [item], self._work) if counts or self._counts(dict(enumerate(chunks)), item, True) else ""
        if not n:
            return nothing(doubt=doubt)
        return nothing(n=n, doubt=doubt, sets=any(c["sets"] for c in counts), bracket=any(c["bracket"] for c in counts),
                       work=counts[0]["work"])

    @staticmethod
    def _another_item(chunks, things, item, find):
        """Does the line give a number of another product too, where no list says so: "Table lamp x 2, floor lamp x 3"?"""
        for i, c in enumerate(chunks):
            said = " ".join(c["words"])
            if i in things or c["aside"] or not _OWN_NUMBER.search(said):
                continue
            it = find(said)
            if it and it.id != item.id and not _names_it(c["words"], item):
                return True
        return False

    # ------------------------------------------------------------ the words, without what is no count
    def _plain(self, s, numbered):
        """Lower case, numbers in figures, "~" for every number that counts no pieces, "6!" for a number in brackets."""
        s = re.sub(r"(?<=\d)\u2013(?=\d)", "-", s.lower())
        for a, b in _SAME:
            s = s.replace(a, b)
        for name in numbered:                                     # "5 light chandelier" is that product's name
            s = re.sub(rf"(?<!{L})(?<!\d){_spaced(name)}(?!\d)", lambda m, n=name: _without_digits(n), s)
        s = self._number.sub(lambda m: str(self.numbers[m.group(1)]), s)
        for p in self._no_counts:
            s = p.sub(" ~ ", s)
        s = re.sub(r"\(\s*(\d{1,3})\s*\)", r" \1! ", s, flags=A)
        s = re.sub(r"\b(\d+)\s+\1!", r"\1!", s, flags=A)                     # "six (6)"
        s = re.sub(r"\b(\d{1,3})!?\s*x\b(?!\s*\d)", r"\1 x ", s, flags=A)    # "6x", "6 x"
        s = self._colon.sub(r" x \1", s)                                     # "Table lamps: 7"
        return re.sub(rf"\b(\d{{1,3}})(?={L}{{4}})", r"\1 ", s)              # "6table lamps"

    @staticmethod
    def _chunks(s):
        """The words between commas, "and", dashes, full stops and brackets: [{words, sep, aside}]. sep, what stands before
        it: "and" (and, plus, &, +), "," (a comma, a semicolon, a new line before a number), "-" (a dash, a colon, a full
        stop, a bracket, "including": what follows describes), "" for the first. aside: it stands in brackets."""
        out, sep, line, deep = [], "", False, 0
        for k, p in enumerate(_SPLIT.split(s)):
            if k % 2:
                p = p.strip(" .") or ("\n" if p == "\n" else ".")
                deep = deep + 1 if p == "(" else max(0, deep - 1) if p == ")" else deep
                kind = "and" if p in ("and", "plus", "&", "+") else "," if p in (",", ";", "/", "\n") else "-"
                sep = "-" if "-" in (sep, kind) else kind if not sep or kind == "and" else sep       # ", and" is an "and"
                line = line or p == "\n"
                continue
            words = [w for w in re.split(r'[\s"]+', p.replace("-", " ").strip(" \t\n\r\0\x0b")) if w]
            if words:
                if line and not re.match(r"\d", words[0], A):
                    sep = "-"
                out.append({"words": words, "sep": (sep or ",") if out else "", "aside": deep > 0})
                sep, line = "", False
        return out

    # ------------------------------------------------------------ numbers that count the product
    def _counts(self, chunks, item, loose=False):
        """Every number that counts this product: [{n, chunk, sep, total, plain (no word says which sort), sets, bracket,
        work}]. `chunks`: {place: chunk}. `loose`: also one that stands before the name and says where, or for what."""
        out, work = [], False
        for aside in (False, True):                    # what stands in brackets counts only when nothing outside does
            for i, c in chunks.items():
                if c["aside"] is aside:
                    out += [{"chunk": i, "sep": c["sep"], **one} for one in self._counts_in(c["words"], item, work, loose)]
                    work = work or _says_work(c["words"])
            if out:
                break
        return out

    def _counts_in(self, w, item, work, loose):
        out, total, i = [], "total" in w or "altogether" in w, -1

        def one(n, plain, sets, bracket, said):
            out.append({"n": n, "total": total, "plain": plain, "sets": sets, "bracket": bracket, "work": bool(said)})
        while i + 1 < len(w):
            i += 1
            size = _name_at(w, i, item.any)
            if size:
                x = 2 if _get(w, i + size) == "x" else 1
                nxt = i + size + x
                m = _AFTER.fullmatch(" ".join(w[i + size:i + size + x]))
                if m and (m.group(2) or w[i + size][0] == "x") and _fits(int(m.group(1))) \
                        and _get(w, nxt) not in ("set", "sets", "x") and not _name_at(w, nxt, item.any) \
                        and not _name_at(w, nxt, item.last):
                    one(int(m.group(1)), True, False, bool(m.group(2)), work)        # "lamp x 6", "lamps (6)"
                    i = nxt - 1
                    continue
            m = _COUNT.fullmatch(w[i])
            if not m or not _fits(int(m.group(1))):
                continue
            n, j, sets = int(m.group(1)), i + 1, False
            bracket = free = bool(m.group(2))     # one name for all of them is enough: "(6) table lamp", "6 x table lamp"
            if _get(w, j) == "x":
                free = True
                j += 1
            of = _OF.fullmatch(_get(w, j + 2)) if _get(w, j) in ("set", "sets") and _get(w, j + 1) == "of" else None
            if of:
                n *= int(of.group(1))
                j += 3
                free = sets = True
            k = (2 if _get(w, j + 1) == "of" else 1) if _get(w, j) in PIECES else 0
            if k and _name_at(w, j + k, item.any):
                free = True                                       # "7 pcs table lamp"
                j += k
            before, said = _get(w, i - 1), work or _says_work(w[:i])
            if not free and not loose and not self._leads(w[:i], item):
                continue                                          # "Series S 15 lamps": what the number belongs to is not said
            if before == "of" and _get(w, i - 2) in ("set", "sets"):
                free = sets = True                                # "Set of 3 table lamps"
            elif not loose and before in BEFORE and not (before == "of" and (said or _get(w, i - 2) in ("total", "lot", "sale", "supply"))):
                continue
            plain = True
            for k in range(BETWEEN + 1):
                at = j + k
                if at >= len(w):
                    break
                size = _name_at(w, at, item.any if free or n == 1 else item.many)
                weak = _name_at(w, at, item.last) if not size and plain else 0
                if weak and not self._alone(w[:i], w[at + weak:], item) \
                        and not (not loose and k == 0 and _name_at(w, at, item.unit) and self._named_right_before(w, i, item)):
                    weak = 0
                if size or weak:
                    to = at + (size or weak)
                    if self._each_of(w[to:to + 3], item) or _NOT_SOLD.search(" ".join(w[to:])):
                        n = 0                                     # "3 lamps per room": how many rooms is not said
                    one(n, plain, sets, bracket, said)
                    i = to - 1
                    break
                if w[at] not in NEUTRAL:
                    plain = False
                    if not self._describes(w[at]):
                        break
        return out

    @staticmethod
    def _leads(before, item):
        """Is all that stands before a number the product's name, work on it, or words that lead up to a count?"""
        i = 0
        while i < len(before):
            size = _name_at(before, i, item.any)
            if not size and before[i] not in LEAD and not _says_work([before[i]]):
                return False
            i += size or 1
        return True

    def _named_right_before(self, w, at, item):
        """Does what is said up to word ``at`` end in the product's own name, with nothing before it but words that lead up
        to a count? Then the pieces after the number are the product's, whatever else is said of them: "Rewire 2 lamps on
        site" for a product called "rewire" that is counted in lamps."""
        for i in range(at):
            if _name_at(w, i, item.any) == at - i:
                return self._leads(w[:i], item)
        return False

    def _describes(self, word):
        return word in self.describing or _ED.fullmatch(word) is not None

    @staticmethod
    def _alone(before, after, item):
        """"9 lamps" for a table lamp counts only when nothing else is said with it: before it at most the product's own name,
        or "total of", after it nothing."""
        return not set(before[_name_at(before, 0, item.any):]) - {"total", "of", "a", "set", "sets", "~"} \
            and not set(after) - {"total", "in", "altogether", "~"}

    @staticmethod
    def _each_of(after, item):
        """Do the words after "3 lamps" say so many to each of something: "per room", "in each hall"? A price does not."""
        at = 1 if _get(after, 0) in ("per", "each", "every") else \
            2 if _get(after, 0) in ("in", "on", "for", "at") and _get(after, 1) in ("each", "every") else 0
        return at > 0 and at < len(after) and after[at] not in ("piece", "unit", "pc", "~") \
            and not _name_at(after, at, item.any)

    @staticmethod
    def _together(c):
        """One number out of all that count the product: 0 when none does, None when they can be read two ways."""
        n = [x["n"] for x in c]
        if not c or 0 in n:
            return None if c else 0
        totals = {x["n"] for x in c if x["total"]}
        if totals:
            return totals.pop() if len(totals) == 1 else None
        rest = sum(n) - n[0]
        if not rest:
            return n[0]
        seps = ["," if b["chunk"] == a["chunk"] else b["sep"] for a, b in zip(c, c[1:])]
        if seps[0] == "-":
            # "5 lamps - 2 white lamps and 3 black lamps". Not "5 lamps - 3 lamps": five, or three?
            return n[0] if c[0]["plain"] and (rest == n[0] or (rest < n[0] and not c[1]["plain"])) else None
        if "-" in seps:
            return None
        if rest == n[0] and len(c) > 2:
            return n[0] if c[0]["plain"] else None                      # "5 lamps, 2 white lamps and 3 black lamps"
        two_ways = rest < n[0] and c[0]["plain"] and not c[1]["plain"] and seps[0] == ","
        return None if two_ways else sum(n)                             # "5 lamps, 2 white lamps": 5 or 7?

    # ------------------------------------------------------------ several things on one line
    @staticmethod
    def _listed_thing(w, listed):
        """The thing a list names here ("3 desk lamps for the office" -> "desk lamps"), or "" when these words count none."""
        if not _COUNT.fullmatch(w[0]) and not (listed and w[0] in ("a", "an")):
            return ""
        i = 2 if _get(w, 1) == "x" else 1
        if _get(w, i) in ("set", "sets") and _get(w, i + 1) == "of":
            i += 3 if re.fullmatch(r"\d+!?", _get(w, i + 2), A) else 2
        phrase = []
        for x in w[i:]:
            if x in BEFORE or x == "each" or _ANY.search(x):
                break
            if x != "~":
                phrase.append(x)
        phrase = " ".join(phrase)
        return phrase if re.search(rf"{L}{{3}}", phrase) else ""

    @staticmethod
    def _named_before(chunks, first, item):
        """Is the product named, without a number, before the list begins?"""
        return any(_names_it(c["words"], item) for c in chunks[:first])

    def _something_else(self, chunks, things, item):
        """The line counts one known product. Does it list something else that the pack does not know, so that the line is not
        about this product alone? Something listed before it ("2 stools and a shelf"), or another sort of the same thing ("2
        floor lamps, 3 desk lamps"). Anything else after it is a detail of the product."""
        seen = dash = False
        for i, c in enumerate(chunks):
            dash = dash or c["sep"] == "-"
            phrase, it = things.get(i, ("", None))
            if it:
                seen, dash = True, False       # since the product was named, has a dash begun to describe it?
            if it or not phrase or not _is_thing(phrase):
                continue
            words = phrase.split(" ")
            if not seen and self._same_list(chunks, things, i):
                return True
            sort = [x for x in words[:-1] if x not in NEUTRAL]
            if not sort or words[-1] not in item.last_words:
                continue
            if not dash or any(not self._describes(x) for x in sort):
                return True                    # ("5 table lamps - 2 white lamps ...": after a dash that is a detail)
        return False

    @staticmethod
    def _same_list(chunks, things, i):
        """Does the list go on from this chunk to a known product with commas and "and" alone?"""
        for j in range(i + 1, len(chunks)):
            if chunks[j]["sep"] == "-":
                return False
            if things.get(j, ("", None))[1]:
                return True
        return False

    def _parts(self, chunks, things, known, find):
        """Each product of a list with its number; None when one of them is not known, or has no number of its own."""
        own = {}
        for i, c in enumerate(chunks):
            if i in things:
                phrase, it = things[i]
                if it:
                    own.setdefault(it.id, {})[i] = c
                elif _is_thing(phrase):
                    return None
            elif not c["aside"]:
                said = " ".join(c["words"])
                if _OWN_NUMBER.search(said):
                    return None                # "Hall 2 floor lamps, 3 desk lamps": a number that stands in no list
                it = find(said)
                if it and it.id not in known:
                    return None                # "2 floor lamps, table lamp, 3 shelves": one of them says no number
        out = {}
        for id_, mine in own.items():
            mine = {i: {**c, "words": ["1"] + c["words"][1:]} if c["words"][0] in ("a", "an") else c
                    for i, c in mine.items()}
            counts = self._counts(mine, known[id_])
            n = self._together(counts)
            if not n or len(counts) != len(mine):
                return None
            out[id_] = n
        return out
