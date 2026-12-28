"""Where an invoice's job was, read from the invoice's own words.

Most jobs are at the customer's home; a landlord's, a property manager's or a daughter's is not. Many businesses write
where the job was as a line of the invoice: "Job site: Northtown", "Address: 100 Main St". gates.py uses this
module to decide under which street a gate code written on an invoice is filed, and there the two mistakes are not
equal: a rental's code filed under the landlord's own street hands the wrong code to whoever walks that street, while
a code left out costs a phone call. So a line is taken for the customer's home by an allow-list, never by a list of
exceptions:

  * a house number and a street: the job was there. The street is looked up among the region's address points and an
    area written beside it must be near it. Two streets, or one that is not found: the invoice is left out;
  * no street: the home, but only when every word of the line is understood (an area of the pack, a salesperson's
    initials, a code and how to use it, a count, a day or a time, a few harmless words) and every area and ZIP it
    names is the customer's own;
  * anything else (another property, an area away from home, "Job site 2", a word this cannot read): left out.

What a business writes is its own: the identity pack's document-conventions.yml may say, under `charts.site_lines`,

    labels            the words such a line starts with (Core: job site, service address, address, location ...)
    elsewhere_labels  the ones that say the job was not at the customer's home (Core: rental, rental address)
    short_names       short forms written for the pack's areas, {short form: area}
    too_wide          names too wide to place a job by (the region itself, a county)
    harmless_words    further words that say nothing about where (in any language); one of up to three letters counts only
                      after a number, or as it stands when it is written in capitals here (HOA)
    elsewhere_words   further words that say, in a line or a note, that the job is at another place

The areas, their other spellings, their centres and the ZIPs' names are the pack's territories.yml, the initials its
parties.yml, and a product of its catalog.yml is a count after a number ("3 garden lamps"). A word that could be a
place (a street type, "main", "rental", "house") never becomes harmless, whatever a pack lists.

Nothing here is kept or logged. Do not "help" by adding place-like words to the lists below: each one is a way for
another property's code to reach the customer's own street.
"""
import math
import re
from dataclasses import dataclass
from pathlib import Path

import yaml

from . import streets as S

NEAR_KM = 4.0                    # an area whose centre is this near the customer's home may be theirs
LABELS = ("job site", "jobsite", "site address", "service address", "address", "location", "job location")
ELSEWHERE_LABELS = ("rental", "rental address")


@dataclass(frozen=True)
class Site:
    """Where one invoice's job was. where: "home", "site" (placed: `point`, `words`) or "out" (not known, or not the
    home); why: "none" (no line said), "area", "address", "other" (words this cannot read, another property), "away"
    (an area that is not the customer's)."""
    where: str
    why: str
    point: tuple = None
    words: str = ""


# ---------------------------------------------------------------- words
# what a site line may hold beside its area and still be the home: codes and how to use them, counts, days and times,
# scheduling, payment, a few roles
NOTE_WORDS = frozenset("""
gate gates gated code codes pin pins combo combination lockbox lock box key keys keypad keyless pad alarm alm
disarm arm call callbox calling press push enter entry entrance access guard directory intercom buzz
buzzer ring bell text texting phone cell ph number num no first then before after arrive arriving arrival upon when if
please pls use using is are was will be the a an at to for on in of by with and or from it its this that
pedestrian front back rear side left right north south east west upper lower top bottom garage door doors
community visitor visitors vendor vendors contractor contractors service delivery owner owners
homeowner homeowners wife husband customer cust worker workers helper helpers person people off dollars dollar bed beds bath baths car cars
thru through until till wide tall long min mins hr hrs cash chk check
pd referral ref warranty callback re
schedule scheduled sched sch appt appts appointment confirmed confirm tentative asap today tomorrow tonight
week weeks day days morning afternoon evening noon early late time times
mon monday tue tues tuesday wed weds wednesday thu thur thurs thursday fri friday sat saturday sun sunday jan
january feb february mar march apr april may jun june jul july aug august sep sept september oct october nov
november dec december
small large xlarge medium med existing set sets pet pets
dog dogs cat cats sq ft feet foot inch inches total pcs pieces only all both each per ladder story stories
storey floor job jobs install installs installed installation repair repairs measure measured measurement quote
quoted estimate est bid done complete completed paid deposit balance invoice inv ok okay fyi
""".split())
CAPITALS = frozenset({"ASAP"})                    # capitals that are nobody's initials and harmless beside an area
_AFTER_NUMBER = frozenset({"am", "pm", "new", "high"})
_COUNT_WORDS = frozenset({"new", "small", "large", "xlarge", "medium", "med", "existing", "custom", "double", "single"})
_AFTER_ORDINAL = frozenset({"story", "stories", "storey", "floor", "gate", "time", "visit", "trip", "call", "appt",
                            "try", "attempt"})
_BEFORE_MAIN = frozenset({"gate", "gates", "entrance", "entry", "door", "#"})
_AFTER_CODE = frozenset({"gate", "gates", "code", "codes", "alarm", "key", "keys", "lockbox", "box", "pin", "enter",
                         "press", "push", "call", "then", "is", "first", "#", "am", "pm"})
_AFTER_NEXT = frozenset({"week", "weeks", "day", "days", "month", "time", "visit", "trip", "appt", "monday", "tuesday",
                         "wednesday", "thursday", "friday", "saturday", "sunday", "mon", "tue", "tues", "wed", "thu",
                         "thur", "thurs", "fri", "sat", "sun"})
# initials that are also street types are somebody's only in parentheses
_STREETY = frozenset({"CT", "RD", "SW", "ST", "DR", "LN", "PL", "AV", "AVE", "WY", "CIR", "TER", "HWY", "BL"})

_TYPES = (r"st|street|rd|road|ave|av|avenue|dr|drive|ln|lane|ct|court|cir|circle|way|pl|place|blvd|boulevard|ter|"
          r"terrace|trl|trail|pkwy|parkway|loop|row|glen|gln|pt|point|sq|square|hwy|highway|cv|cove|xing|hts|heights")
# words that start a street's name (a region pack adds its own: generic_street_words)
_PREFIXES = "|".join(S.FIRST_WORDS)
# words that could be a place or another property: never harmless, whoever lists them
PLACE_LIKE = frozenset((_TYPES + "|" + _PREFIXES).split("|")) | frozenset("""
ridge crest knoll hills hill oaks canyon valley park lake beach mountain desert
main old new next other see below corner notes note address location site
house houses home homes condo condos unit units apt apartment apartments townhome townhomes villa villas cabin cottage
farm ranch lodge estate estates building bldg lot space suite office shop store church school clubhouse club
ste sp resident residence property properties rental rentals rent rented renter renters tenant tenants landlord landlords
lease leased listing escrow vacant realtor realtors sale seller sellers showing showings staging annex guest
mom dad mother father parent parents daughter son sister brother neighbor neighbour friend aunt uncle cousin
grandma grandpa grandmother grandfather stepmom stepdad mil his her their
""".split())

_TOKEN = re.compile(r"[A-Za-z\u00C0-\u024F\u0400-\u04FF\u4E00-\u9FFF]+(?:['\u2019\u2018`][A-Za-z\u00C0-\u024F]+)?"
                    r"|\d+[A-Za-z]*|\S")
_DOTTED = re.compile(r"(?<![A-Za-z0-9])[A-Za-z0-9](?:[.\-][A-Za-z0-9])+\.?(?![A-Za-z0-9])")
_SEPARATOR = re.compile(r":|\s[-\u2013\u2014]\s|^\s*[-\u2013\u2014]|\s[-\u2013\u2014]$|[\u2013\u2014]")

# words in an invoice's other lines, its notes or the customer's notes that say the job is about another place. A bare
# "rental" counts, except before a word that makes it a charge or one of the business's own products (%s)
_OTHER_PLACE = (
    r"(?<![A-Za-z])(?:tenn?ants?|renters?|landlords?|rental\s+(?:property|unit|house|home|condo|address)|"
    r"old\s+(?:house|home|address|place)|previous\s+(?:house|home|address)|listing|escrow|vacant|realtors?|"
    r"for\s+sale|new\s+owners?|guest\s*house|open\s+house|leased?|(?:other|2nd|second)\s+property|"
    r"sellers?|showings?|staging|annex|accessory\s+(?:dwelling|unit)|in[- ]law\s+(?:unit|suite|apartment)|"
    r"(?:the\s+)?other\s+(?:house|home|place|condo|unit)|(?:2nd|second)\s+(?:house|home|place|condo)|"
    r"(?:beach|lake|summer|winter|vacation|weekend|mountain|desert)\s+(?:house|home|condo|place|cabin)|"
    r"rentals?(?!\s+(?:rates?|fees?|charges?|periods?|equipment|units?\s+of%s)(?![A-Za-z]))|"
    r"propert(?:y|ies)\s+manag\w*|property\s+mgmt|prop\.?\s*mgmt|air\s*bnb|vrbo|"
    r"vacation\s+(?:rental|home|house|property)|(?:second|2nd)\s+home|investment\s+property|"
    r"(?:mom|dad|mother|father|parents?|daughter|son|sister|brother|in[- ]laws?)(?:['\u2019]s|s['\u2019]|s)?\s+"
    r"(?:house|home|place|condo)|(?:neighbou?r|grandma|grandpa|grandmother|grandfather|stepmom|stepdad|"
    r"stepmother|stepfather|friend|aunt|uncle|cousin|mom|dad|mother|father|"
    r"daughter|son|sister|brother)['\u2019]s|mil\s+(?:house|unit)|(?:his|her|their)\s+office|"
    r"(?:her|his|their)\s+(?:daughter|son|mother|father|mom|dad))(?![A-Za-z])")

# a customer that is a business (a realtor, a property manager, a builder, an association): its jobs are at its
# clients' homes, so its own address is no home for a code
BUSINESS = re.compile(
    r"(?<![A-Za-z])(?:llc|inc|corp|corporation|co(?!-?trustees?)|company|propert(?:y|ies)|realty|realtors?|rentals?|"
    r"management|mgmt|investments?|services|hoa|association|assn|group|partners|holdings|enterprises|builders?|"
    r"construction|homes|ltd|lp|llp|pllc|pc|dds|dmd|cpa|re|leasing|escrow|brokers?|brokerage|apartments?|"
    r"condominiums?|villas|townhomes|mgt|pm|staging|contractors?|remodel(?:ing|ers)?|development|developers?|estates)"
    r"(?![A-Za-z])", re.I)
_HOUSEHOLD = frozenset("the and of family families trust trusts trustee trustees living revocable irrevocable "
                       "estate residence dated dtd mr mrs ms dr jr sr ii iii co".split())

# a house number and what follows it, loosely ("100 15th St", "100-B Main St", "100 1/2 Main St", "100-36 Main St")
_ADDRESS = re.compile(
    r"(?<![\w#/:*.$-])(\d{1,6}(?:-?[A-Za-z](?![A-Za-z])|-\d{1,5}|\s+1/2)?)\s+(?!(?:am|pm|a\.m|p\.m)\b)"
    r"((?:[NSEW]\.?\s+)?(?:\d{1,3}(?:st|nd|rd|th)(?![A-Za-z])|[A-Za-z])[\w.' -]{0,60})", re.I)
# what makes the number before it a count, a time, a code or a note, not a house number (%s: the pack's products)
_NOT_A_STREET = (
    r"(?:new|small|large|xlarge|medium|med|existing|custom|double|single|sets?|workers?|helpers?|people|"
    r"off|dollars?|bucks|percent|jobs?|beds?|baths?|bedrooms?|garage|cars?|dogs?|cats?|pets?|high|wide|tall|"
    r"long|stor(?:y|ey|ies|eys)|hrs?|hours?|mins?|minutes?|days?|weeks?|months?|yrs?|years?|feet|foot|"
    r"ft(?=\s*(?:$|\d|x\b|[^\w\s]|wide|tall|long|high|by\b))|inch(?:es)?|pcs?|pieces?|total|times|appts?|"
    r"appointments?|sched(?:uled)?|at|with|and|or|for|to|on|by|of|in|is|then|thru|through|until|till|after|before|"
    r"morning|afternoon|evening|noon|night|mon|monday|tue|tues|tuesday|wed|wednesday|thu|thur|thurs|thursday|fri|"
    r"friday|sat|saturday|sunday|call|text|cell|ph|press|push|enter|gate|gates|codes?|pin|combo|alarm|key|keys|"
    r"keypad|lockbox|box|first|x%s)(?![A-Za-z])")
# a street type soon after the number: an address, whatever its first word ("100 French St")
_STREET_TYPE = re.compile(r"^(?:\S+\s+){0,2}(?:" + _TYPES + r")\b\.?", re.I)
_CUT_AFTER_TYPE = re.compile(r"^(.*?\b(?:" + _TYPES + r")\b\.?)(?:\s|$)", re.I)
# a number and words that are a street and not a count of something: a street type in them, or a street's first word (%s)
_STREET_SHAPE = (r"(?<![A-Za-z])(?:" + _TYPES + r"|ridge|crest|knoll|hills|oaks|canyon)(?![A-Za-z])"
                 r"|^\S+\s+(?:[NSEW]\.?\s+)?(?:" + _PREFIXES + r"%s)(?![A-Za-z])")
# a number right after a code word, a road or a unit is not a house number ("gate 4821", "Hwy 7", "space 45")
_NUMBER_OF = re.compile(
    r"(?<![A-Za-z])(?:codes?|pin|combo|combination|gate|gc|lock\s*-?\s*box|lb|key\s*-?\s*(?:box|pad)|keypad|alarm|"
    r"disarm|call\s*-?\s*box|box|intercom|door|garage|access|entry|clicker|remote|hwy|highway|route|rte|sr|"
    r"interstate|unit|apt|space|sp|lot|ste|suite|no\.?|number|#|\*)\W{0,3}(?:(?:code|is|number|no\.?|#)\W{0,3}){0,2}$",
    re.I)
# "2 - Northtown", "B - ...", "Northtown #2", "No. 2", "(2)", "B-2": another site by its number or letter
_NUMBERED = re.compile(r"\s*(?:\d{1,3}|[A-Za-z]|[A-Za-z]\d{1,3}|\d{1,3}[A-Za-z])\s*(?:[-,(:]|$)")
_NUMBERED_INSIDE = re.compile(r"\(\s*\d{1,3}\s*\)|(?<![A-Za-z0-9])[A-Za-z]-\d{1,3}(?!\d)|\d{1,3}-[A-Za-z](?![A-Za-z])")
_NUMBER_SIGN = re.compile(r"(?:#|(?<![A-Za-z])no(?![A-Za-z])\.?|(?<![A-Za-z])number(?![A-Za-z]))\s?(?:\d{1,3}(?!\d)|"
                          r"[A-Za-z](?![A-Za-z]))", re.I)


def _join_dotted(text):
    """"N.T." -> "NT", "L.P." -> "LP", "2-B" -> "2B": short forms read the same with and without their dots."""
    return _DOTTED.sub(lambda m: re.sub(r"[.\-]", "", m.group(0)), str(text or ""))


def _norm(name):
    return re.sub(r"\s+", " ", str(name or "").strip()).casefold()


def _key(name):
    return _norm(_join_dotted(name))


def _phrase(words, sep=r"\s+"):
    return re.escape(words).replace(r"\ ", sep).replace(" ", sep)


# ---------------------------------------------------------------- areas
class Areas:
    """The areas a line may name (the pack's towns, their other spellings and short forms), where each is, and the
    salespeople whose initials a line may carry: enough to say whether a line names the customer's own area."""

    def __init__(self, names=None, zips=None, centres=None, short=None, people=(), too_wide=(), zip_prefixes=()):
        """names {area: [other spellings]}; zips {zip5: "Area / Area"}; centres {area: (lat, lon)}."""
        spell = {}
        for area, others in (names or {}).items():
            if not area or str(area).startswith("("):
                continue
            spell.setdefault(_key(area), area)
            for w in others or []:
                if len(_key(w)) > 2:                     # two letters are also a count's ("2 pc") or somebody's
                    spell.setdefault(_key(w), area)
        known = {_key(a): a for a in (names or {})}
        for w, area in (short or {}).items():
            if _key(area) in known and _key(w):
                spell.setdefault(_key(w), known[_key(area)])
        for w in too_wide or ():
            if _key(w):
                spell.setdefault(_key(w), str(w))
        self._spell = spell
        self.names = frozenset(spell.values())
        self.zips = {str(z).zfill(5): {spell.get(_key(n), n.strip()) for n in str(v or "").split("/") if n.strip()}
                     for z, v in (zips or {}).items()}
        self.zip_prefixes = tuple(str(p) for p in zip_prefixes or () if str(p))
        self.centres = {}
        for k, v in (centres or {}).items():
            try:
                lat, lon = float(v[0]), float(v[1])
            except (TypeError, ValueError, IndexError, KeyError):
                continue
            if math.isfinite(lat) and math.isfinite(lon):
                self.centres[k] = (lat, lon)
        self.people = frozenset(str(p) for p in people or () if p)
        self.too_wide = frozenset(_key(a) for a in too_wide or ())
        alts = sorted(spell, key=len, reverse=True)
        self._rx = self._any(alts)
        # a name that begins with a number ("1st Ward", "2B Block"): taken out before a number is read as a unit or a site
        units = [w for w in alts if re.match(r"\d{1,3}(?:[a-z]|st|nd|rd|th)(?![a-z])", w)]
        self._unit_rx = self._any(units, hyphen=True)
        self._unit_name_rx = self._any([w for w in units if " " in w], hyphen=True)

    @staticmethod
    def _any(words, hyphen=False):
        if not words:
            return None
        body = "|".join(re.sub(r"^(\d+)", r"\1-?", _phrase(w)) if hyphen else _phrase(w) for w in words)
        return re.compile(r"(?<![A-Za-z0-9])(" + body + r")(?![A-Za-z0-9])", re.I)

    def find(self, text):
        """(the areas a text names, the text with them taken out); dotted short forms are read joined."""
        text = _join_dotted(text)
        if self._rx is None:
            return [], text
        found = []

        def take(m):
            area = self._spell.get(_key(m.group(1)))
            if area is None:                             # letters that only look like the area's: a word not known
                return m.group(0)
            found.append(area)
            return " "
        return found, self._rx.sub(take, text)

    def without_units(self, text):
        return self._unit_rx.sub(" ", text) if self._unit_rx is not None else text

    def is_zip(self, text):
        """Is a five-digit number standing alone a ZIP: one of the pack's, or one with the region's prefix?"""
        return bool(re.fullmatch(r"\d{5}", text)) and (text in self.zips or
                                                       bool(self.zip_prefixes) and text.startswith(self.zip_prefixes))

    @staticmethod
    def _km(a, b):
        lat1, lon1, lat2, lon2 = map(math.radians, (a[0], a[1], b[0], b[1]))
        h = math.sin((lat2 - lat1) / 2) ** 2 + math.cos(lat1) * math.cos(lat2) * math.sin((lon2 - lon1) / 2) ** 2
        return 6371.0 * 2 * math.asin(math.sqrt(h))

    def agrees(self, area, zip5, home=None, town=""):
        """Is an area the customer's own: a name of their ZIP; within NEAR_KM of their home's point (lon, lat, ...) and
        nearer than their own ZIP's areas; or, only when the pack does not know their ZIP, their town? A name that is
        too wide to say where never is."""
        if area.startswith("zip:"):
            return bool(zip5) and area[4:] == zip5
        if _key(area) in self.too_wide:
            return False
        own = self.zips.get(zip5 or "", ())
        if area in own:
            return True
        if _key(town) and (zip5 or "") not in self.zips and _key(town) not in self.too_wide \
                and (self._spell.get(_key(town)) == area or _key(town) == _key(area)):
            return True
        c = self.centres.get(area)
        if not home or not c:
            return False
        try:
            here = (float(home[1]), float(home[0]))
            if not (math.isfinite(here[0]) and math.isfinite(here[1])):
                return False
            d = self._km(here, c)
            nearest = [self._km(here, self.centres[n]) for n in own if n in self.centres]
        except (TypeError, ValueError, IndexError, KeyError):
            return False
        return d <= NEAR_KM and (not nearest or d <= min(nearest))


# ---------------------------------------------------------------- the reader
class SiteReader:
    """Reads a business's site lines (see the module's own text). Built from the packs; nothing about a customer is
    kept in it."""

    def __init__(self, areas=None, labels=None, elsewhere_labels=None, harmless=(), products=(), capitals=(),
                 street_words=(), elsewhere_words=(), code_words=()):
        self.areas = areas or Areas()
        self.code_words = tuple(code_words or ())            # for the passages (gates.py)
        starts = {_norm(w) for w in street_words or () if re.fullmatch(r"[^\W\d_]+", _norm(w))}
        self.place_like = PLACE_LIKE | starts
        self._street_shape = re.compile(_STREET_SHAPE % "".join("|" + re.escape(w) for w in sorted(starts)), re.I)
        labels = [_norm(w) for w in (LABELS if labels is None else labels) if _norm(w)]
        elsewhere = [_norm(w) for w in (ELSEWHERE_LABELS if elsewhere_labels is None else elsewhere_labels) if _norm(w)]
        self._line_rx = self._starts(labels + elsewhere)
        self._label_rx = self._starts(labels + elsewhere + ["site"])      # "Job site - Site 2": a label in a label
        self._elsewhere_rx = self._starts(elsewhere)
        own = self._safe(harmless)
        sold = self._safe(products)
        self.words = NOTE_WORDS | {w for w in own if len(w) > 3}
        self.short = {w for w in own | sold if len(w) <= 3} | _AFTER_NUMBER
        self.products = {w for w in sold if len(w) > 3}
        short = {str(c) for c in harmless or () if re.fullmatch(r"[A-Z]{2,4}", str(c or ""))
                 and str(c).lower() not in self.place_like}
        self.capitals = CAPITALS | short | {str(c) for c in capitals or () if re.fullmatch(r"[A-Z]{2,3}", str(c or ""))}
        self._of_a_gate = re.compile(r"(?:%s)\W*$" % "|".join(["main", "entry", *sorted(map(str.lower, short))]), re.I)
        counted = sorted(self.words - NOTE_WORDS | self.products | (self.short - _AFTER_NUMBER), key=len, reverse=True)
        more = "".join("|" + re.escape(w) + "s?" for w in counted)
        self._not_a_street = re.compile(_NOT_A_STREET % more, re.I)
        away = [_phrase(w) for w in sorted({_norm(w) for w in elsewhere_words or ()} - {""}, key=len, reverse=True)]
        self._other_place = re.compile(
            _OTHER_PLACE % more + (r"|(?<![^\W\d_])(?:%s)(?![^\W\d_])" % "|".join(away) if away else ""), re.I)
        people = sorted(map(re.escape, self.areas.people), key=len, reverse=True)
        self._people_rx = re.compile(r"\(\s*(?:%s)(?![A-Za-z])" % "|".join(people)) if people else None

    @staticmethod
    def _starts(words):
        if not words:
            return re.compile(r"(?!)")
        words = sorted(set(words), key=len, reverse=True)
        return re.compile(r"\s*(?:%s)(?![A-Za-z])" % "|".join(_phrase(w, r"\s*") for w in words), re.I)

    def _safe(self, phrases):
        """The single words of a pack's phrases, in small letters, less any that could be a place."""
        out = set()
        for p in phrases or ():
            for w in re.findall(r"[a-z\u00e0-\u024f]+", str(p or "").casefold()):
                if len(w) > 1 and w not in self.place_like:
                    out.add(w)
        return out

    @classmethod
    def from_pack(cls, pack_dir, region=None):
        """The reader of a hub's own packs. A pack that cannot be read gives one that knows no area, no initials and no
        product: only a line that names nothing at all is then the home."""
        def section(name):
            try:
                raw = yaml.safe_load((Path(pack_dir) / f"{name}.yml").read_text(encoding="utf-8"))
                got = (raw or {}).get("charts")
            except (OSError, ValueError, TypeError, AttributeError, yaml.YAMLError):
                return {}
            return got if isinstance(got, dict) else {}
        terr, people, catalog = section("territories"), section("parties"), section("catalog")
        papers = section("document-conventions")
        lines = papers.get("site_lines")
        lines = lines if isinstance(lines, dict) else {}

        def listed(d, key):
            v = d.get(key)
            return [str(x) for x in v if x is not None] if isinstance(v, (list, tuple)) else None

        def table(d, key):
            v = d.get(key)
            return v if isinstance(v, dict) else {}
        aliases = table(terr, "aliases")
        names = {a: [str(w) for w in (aliases.get(a) or [])] for a in listed(terr, "areas") or []}
        prefixes = (region.data.get("zip_prefixes") or ()) if region is not None else ()
        areas = Areas(names, table(terr, "zips"), table(terr, "places"), table(lines, "short_names"),
                      listed(people, "salespeople") or (), listed(lines, "too_wide") or (), prefixes)
        sold = []
        for item in (catalog.get("products") or []) + (catalog.get("work_types") or []) + \
                [t for g in catalog.get("tag_groups") or [] for t in ((g or {}).get("tags") or [])]:
            if isinstance(item, dict):
                sold += [item.get("name")] + list(item.get("words") or [])
        return cls(areas, listed(lines, "labels"), listed(lines, "elsewhere_labels"), listed(lines, "harmless_words"),
                   sold, [region.state] if region is not None else (),
                   (region.data.get("generic_street_words") or ()) if region is not None else (),
                   listed(lines, "elsewhere_words"), listed(papers, "code_words"))

    # ------------------------------------------------------------ lines
    def is_site_line(self, text):
        """Does a line of an invoice say where the job was (does it start with one of the business's labels)?"""
        return self._line_rx.match(str(text or "")) is not None

    def _peel(self, part):
        """(is it a label for another place?, is the label numbered?, the areas the label names, the words after it)."""
        elsewhere = numbered = False
        named, words = [], part
        for _ in range(3):
            m = self._label_rx.match(words)
            if m is None:
                break
            elsewhere = elsewhere or self._elsewhere_rx.match(words) is not None
            tail = words[m.end():]
            cut = _SEPARATOR.search(tail)
            label, rest = (tail[:cut.start()], tail[cut.end():]) if cut else ("", tail)
            if label.strip() and self.street_in(label):       # "Address 100 Main St (AM)": the address, not a label
                label, rest = "", tail
            if label.strip():                                 # "Job site (rental): ...", "Job site 2: ..."
                found, unknown = self._read(label)
                named += found
                elsewhere = elsewhere or bool(unknown)
                numbered = numbered or bool(re.search(r"[\d#]|(?<![A-Za-z])[A-Za-z](?![A-Za-z])",
                                                      self.areas.without_units(label)))
            elif cut is None and re.match(r"\s*(?:\d|#|[A-Za-z](?![A-Za-z]))", self.areas.without_units(rest)):
                numbered = True                               # "Job site 2 Northtown"
            words = rest
        return elsewhere, numbered, named, words

    def _another_by_number(self, words):
        plain = self.areas.without_units(words)
        joined = self.areas.without_units(_join_dotted(words))
        if _NUMBERED.match(plain) or _NUMBERED.match(joined) or _NUMBERED_INSIDE.search(plain):
            return True
        return any(not _NUMBER_OF.search(words[max(0, m.start() - 40):m.start()])
                   and not self._of_a_gate.search(words[max(0, m.start() - 12):m.start()])
                   for m in _NUMBER_SIGN.finditer(words))

    def _read(self, text):
        """(the areas a line names, the words in it this does not understand)."""
        found, rest = self.areas.find(text)
        if self._people_rx is not None:                       # "(AM)", "(JB / next week)": the initials, taken out
            rest = self._people_rx.sub("(", rest)
        toks = _TOKEN.findall(rest)
        nexts, word = [""] * len(toks), ""
        for i in range(len(toks) - 1, -1, -1):                # the next word after each token, in one pass
            nexts[i] = word
            if toks[i][0].isalnum():
                word = toks[i].casefold()
        unknown = []
        counting = False                                      # inside "3 new garden lamps": a count and what of
        for i, tok in enumerate(toks):
            prev = toks[i - 1] if i else ""
            low, after = tok.casefold(), nexts[i]
            if tok[0].isdigit():
                counting = False
                if re.fullmatch(r"\d+(?:st|nd|rd|th)", tok, re.I):
                    if after not in _AFTER_ORDINAL:
                        unknown.append(tok)                   # "2nd & Main": a street
                elif not re.fullmatch(r"\d+(?:am|pm|a|p|x|ft|in|s|k|pcs|hrs?|mins?)?", tok, re.I):
                    unknown.append(tok)                       # "100Main": a street glued to its number
                elif _NUMBER_OF.search(" ".join(toks[max(0, i - 3):i])) or prev in ("#", "*"):
                    pass                                      # a code: "gate 4821", "#4821"
                elif self.areas.is_zip(tok):
                    found.append("zip:" + tok)
                elif re.fullmatch(r"\d{4,}", tok) and not re.fullmatch(r"(?:19|20)\d{2}", tok) \
                        and after not in _AFTER_CODE:
                    unknown.append(tok)                       # a long number standing alone
                else:
                    counting = len(tok) <= 4
                continue
            if not tok[0].isalpha():
                counting = counting and tok in "-/&\"'"
                continue
            if len(tok) == 1 and tok.isascii():
                continue
            if tok in self.areas.people and tok not in _STREETY and found:
                continue                                      # initials beside an area; alone they may be a place
            if tok in self.capitals or low in self.words:
                continue
            if low in self.short and prev[:1].isdigit():
                continue                                      # "10 am", "3 new", "8 high"
            if counting and (low in self.products or low in _COUNT_WORDS):
                continue                                      # "3 garden lamps"
            if low == "next" and after in _AFTER_NEXT:
                continue                                      # "next week", never "next door"
            if low == "main" and (toks[i + 1:i + 2] == ["#"] or after in _BEFORE_MAIN):
                continue                                      # "main gate"
            unknown.append(tok)
        return found, unknown

    # ------------------------------------------------------------ one invoice
    def read(self, parts, index=None, zip5="", home=None, town="", lookup_zip=None):
        """A Site for the lines (or the export's own column) that say where one invoice's job was. `index` places an
        address (places.PlaceIndex); zip5 is the customer's own ZIP ("" when it was worked out from something else),
        lookup_zip the one an address is looked up with (default: zip5); home their point (lon, lat, parcel)."""
        parts = [p.strip(" |\t\r\n") for p in parts or []]
        parts = [p for p in parts if p]
        found, named, other = [], [], False
        for part in parts:
            elsewhere, numbered, areas, words = self._peel(part)
            streets = list(self.streets_in(words))
            if elsewhere or (numbered and not streets):
                other = True
                continue
            named += areas
            if streets:
                found += streets
                named += self.areas.find(words)[0]
            elif self._another_by_number(words):
                other = True
            else:
                got, unknown = self._read(words)
                named += got
                other = other or bool(unknown)
        if other:
            return Site("out", "other")
        if not found:
            if all(self.areas.agrees(a, zip5, home, town) for a in named):
                return Site("home", "area" if parts else "none")
            return Site("out", "away")
        spelled = {re.sub(r"[^a-z0-9]+", " ", w.casefold()).strip() for w in found}
        if len(spelled) != 1 or index is None:
            return Site("out", "address")
        try:
            hit = index.locate(found[0], zip5 if lookup_zip is None else lookup_zip, second=False)
        except Exception:                                     # noqa: BLE001 -- an index that fails places nothing
            hit = None
        if not hit:
            return Site("out", "address")
        if any(not self.areas.agrees(a, "", home=hit) for a in named if not a.startswith("zip:")):
            return Site("out", "away")                        # "100 Main St, Westvale": found in another area
        return Site("site", "address", tuple(hit[:3]), found[0])

    # ------------------------------------------------------------ streets and other places in any text
    def streets_in(self, text):
        """Every house number and street in a text, in order, each cut after its street type."""
        pos, text = 0, str(text or "")
        while True:
            m = _ADDRESS.search(text, pos)
            if not m:
                return
            rest, start = m.group(2), m.start(1)
            pos = start + len(m.group(1))
            if _NUMBER_OF.search(text[max(0, start - 40):start]) \
                    or (self._not_a_street.match(rest) and not _STREET_TYPE.match(rest)) \
                    or self._names_area(text, start):
                continue
            cut = _CUT_AFTER_TYPE.match(rest)
            rest = cut.group(1) if cut else rest
            yield (m.group(1) + " " + rest).strip().rstrip(" -\u2013\u2014,;:/").strip()

    def _names_area(self, text, start):
        """Is the number at `start` the start of an area's name ("1st Ward")?"""
        rx = self.areas._unit_name_rx
        return rx is not None and rx.match(text, start) is not None

    def street_in(self, text):
        """The first house number and street in a text, or ""."""
        return next(self.streets_in(text), "")

    def other_street(self, text, home):
        """Does a text name a house number and street that is not the home's (the region's street there,
        streets.StreetPoints.street_of)? With no home known, any street is another one."""
        return any(not (home and S.names_it(home, words))
                   for words in self.streets_in(text) if self._street_shape.search(words))   # not "1 custom shelf"

    def names_another_place(self, texts, home):
        """Does any of the texts say the job or the customer is about another place: a tenant, a landlord, a rental, a
        parent's house, a house number and street that is not the home's?"""
        return any(self._other_place.search(t) or self.other_street(t, home) for t in texts if t)

    def billed_elsewhere(self, address, home):
        """Is an invoice made out to a house number and street that is not the home's? A PO box is no street."""
        return any(not (home and S.names_it(home, words)) for words in self.streets_in(address))

    # ------------------------------------------------------------ who the customer is
    @staticmethod
    def is_business(organization, name=""):
        """Is a customer a business rather than a household: a business word in the organization or the name, or an
        organization that is not wholly the customer's own name and a trust's words ("Example Family Trust")?"""
        org, name = _join_dotted(organization).strip(), _join_dotted(name)
        if BUSINESS.search(org + " " + name):
            return True
        return bool(org) and not household(organization, re.findall(r"[A-Za-z\u00C0-\u024F]+", str(name or "")))


def household(organization, names=()):
    """Is an organization a household's: every word of it the customer's own name, a trust's word, a number or "&"? An
    allow-list, so "Example Real Estate" is a business even for a customer named Example."""
    own = {str(n).casefold() for n in names if len(str(n)) > 1}
    org = re.sub(r"(?<![A-Za-z])(?:u/a/d|u/t/a|u/d/t|f/b/o)(?![A-Za-z])", " ", str(organization or ""), flags=re.I)
    org = _join_dotted(org)                                   # not "c/o": there the address is only where mail goes
    words = re.findall(r"[A-Za-z\u00C0-\u024F]+|\d+|[^\s\w]", org)
    if not any(w[0].isalpha() for w in words) or BUSINESS.search(org):
        return False
    initials = 0
    for w in words:
        low = w.casefold()
        if not w[0].isalnum() or w.isdigit() or low in _HOUSEHOLD or low in own or low.rstrip("s") in own:
            continue
        if len(w) == 1 and initials == 0:                     # one initial, or the "s" of "Example's"; not "J & J"
            initials += 1
            continue
        return False
    return True
