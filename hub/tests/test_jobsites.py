"""Where an invoice's job was, read from its own words (jobsites.py): invented areas, streets and codes.

A line is the customer's home only when every word of it is understood and its area is theirs; everything else stays
out, because filing another property's code under the customer's street is the worse mistake.
"""
import time
import unittest

import _env  # noqa: F401
from zorderz_hub import jobsites as J
from zorderz_hub import names
from zorderz_hub import region as R

AREAS = J.Areas({"Millbrook": ["Milbrook"], "Cedar Hills": [], "Harbor Point": [], "Fairview": [], "Springfield": [],
                 "Old Orchard": [], "2B Block": [], "1st Ward": []},
                zips={"00021": "Millbrook / Cedar Hills", "00022": "Fairview", "00023": "Springfield", "00027": "2B Block"},
                centres={"Millbrook": (40.800, -100.0), "Cedar Hills": (40.810, -100.0), "Harbor Point": (40.830, -100.02),
                         "Fairview": (41.2, -99.8), "Old Orchard": (40.845, -100.0)},
                short={"mb": "Millbrook", "fv": "Fairview", "2b": "2B Block"}, people=("AM", "JB", "SR", "KL", "CT", "RD"),
                too_wide=["Springfield"], zip_prefixes=["000"])
PRODUCTS = ["Garden lamps", "Benches", "Wood planters", "Brightline", "Northstar"]
READER = J.SiteReader(AREAS, harmless=["aa", "bb", "porch", "HOA", "PED"], products=PRODUCTS, capitals=["XX"])
HOME = (-100.0, 40.8, "A1")


def growth(work, once, four_times):
    """How many times longer four times as much takes, in processor time (a busy machine changes nothing): about 4 when
    the work grows with the size, about 16 when it grows with its square."""
    took = []
    for size in (once, four_times):
        t = time.process_time()
        work(size)
        took.append(time.process_time() - t)
    return took[1] / max(took[0], 0.01)


class Finds:
    """A place index that finds only what it is told to, and says what it was asked."""

    def __init__(self, **found):
        self.found, self.asked = found, []

    def locate(self, line, zip5, second=True):
        self.asked.append((line, zip5, second))
        return next((p for w, p in self.found.items() if line.lower().startswith(w.replace("_", " "))), None)


MEADOW = {"30_meadow": (-100.02, 40.82, "C1")}


def read(text, index=None, reader=READER, zip5="00021", home=HOME, town="Example City", **kw):
    return reader.read(text.split("|"), index, zip5, home, town, **kw)


def verdict(text, **kw):
    s = read(text, **kw)
    return s.where, s.why


class TheHome(unittest.TestCase):
    LINES = ["Job site: Millbrook (AM)", "Cedar Hills / JB Scheduled", "Milbrook, JB Scheduled", "MB gate #4821 (AM)",
             "(AM)", "Address: Cedar Hills", "Service address Millbrook (AM)", "Job site - Millbrook (SR/ next week appt.)",
             "Millbrook (AM) gate #4821", "Millbrook (AM) gate code 1357 press call", "GATE #4821 - Millbrook", "HOA #4821",
             "PED #4821", "MAIN #4821", "ENTRY #4821", "Millbrook 3 new garden lamps (JB)", "Dec 12 appt (AM)",
             "Millbrook next week (AM)", "Millbrook 8 high (AM)", "Millbrook - Nov. 3 (AM)", "Millbrook - 10 am (AM)",
             "Millbrook, keypad # 2580", "lockbox 4821 (AM)", "Millbrook (AM) 4821 gate", "Millbrook 4821 alarm",
             "Millbrook 4821 key", "Millbrook 4821 enter", "Millbrook 4821 then call", "Millbrook 4821 is the gate code",
             "6 garden lamps", "1 porch gate", "2 Brightline", "6 AA 2 BB", "3 sets", "2 helpers", "20 off", "450 dollars",
             "2021 job", "3 bed 2 bath", "2 large lamps", "3 car garage", "2 dogs", "Dec 12 morning", "12 Tues 10am",
             "10 thru 12", "Millbrook 12 ft wide", "*4821 call box", "gate 2 code 4821", "code 4821 then left",
             "Millbrook 2nd story (AM)", "HOA #123", "Millbrook PED #12", "Millbrook 2021 job (AM)",
             "Millbrook (AM) | Cedar Hills (JB)", "Millbrook - N side gate 4821", "Millbrook XX (AM)", "porch gate 4821",
             "Millbrook 00021 (AM)", "Location of job: Millbrook"]

    def test_the_customers_own_area_a_salesperson_or_a_note_is_the_home(self):
        index = Finds()
        for text in self.LINES:
            with self.subTest(text=text):
                self.assertEqual(verdict(text, index=index), ("home", "area"))
        self.assertEqual(index.asked, [], "no house number in any: nothing is looked up")
        self.assertEqual(verdict(""), ("home", "none"))
        self.assertEqual(verdict(" | "), ("home", "none"))

    def test_the_area_must_be_the_customers_own(self):
        for text in ("Fairview (AM)", "Millbrook (AM) | Fairview (JB)", "Job site: Fairview (JB)", "00022 (JB)",
                     "00099 (JB)"):
            with self.subTest(text=text):
                self.assertEqual(verdict(text), ("out", "away"))
        self.assertEqual(verdict("Fairview (AM)", zip5="00022"), ("home", "area"), "a name of their own ZIP")
        self.assertEqual(verdict("Fairview (AM)", zip5=""), ("out", "away"), "a ZIP that is not their own says nothing")

    def test_near_the_home_counts_only_inside_a_few_kilometres(self):
        self.assertEqual(verdict("Harbor Point (AM)", zip5="00029"), ("home", "area"), "3.7 km from the home")
        self.assertEqual(verdict("Harbor Point (AM)"), ("out", "away"), "but their own ZIP's Millbrook is nearer")
        self.assertEqual(verdict("Harbor Point (AM)", zip5="00029", home=None), ("out", "away"), "no point: not near")
        self.assertEqual(verdict("Old Orchard (AM)", zip5="00029"), ("out", "away"), "5 km: not near")
        for bad in (("x", 40.8, "A"), (float("inf"), 40.8, "A"), (None, None), (-100.0,), {"lon": -100.0}):
            with self.subTest(home=bad):
                self.assertEqual(verdict("Harbor Point (AM)", zip5="00029", home=bad), ("out", "away"))

    def test_the_customers_town_counts_only_for_a_zip_the_pack_does_not_know(self):
        self.assertEqual(verdict("Fairview (AM)", zip5="00029", home=None, town="Fairview"), ("home", "area"))
        self.assertEqual(verdict("Fairview (AM)", zip5="00021", home=None, town="Fairview"), ("out", "away"))
        self.assertEqual(verdict("Fairview (AM)", zip5="00029", home=None, town="Millbrook"), ("out", "away"))

    def test_a_name_too_wide_never_agrees(self):
        for zip5, town in (("00021", ""), ("00023", ""), ("00029", "Springfield")):       # not even as the ZIP's own name
            with self.subTest(zip5=zip5):
                self.assertEqual(verdict("Springfield (AM)", zip5=zip5, town=town, home=(-100.0, 40.8, "A")), ("out", "away"))

    def test_short_forms_with_and_without_their_dots(self):
        self.assertEqual(verdict("M.B. (AM)"), ("home", "area"))
        self.assertEqual(verdict("F.V. (AM)"), ("out", "away"))
        self.assertEqual(verdict("Millbrook 10 a.m. (AM)"), ("home", "area"))

    def test_an_area_that_starts_like_a_number(self):
        for text in ("2B Block (AM)", "Address: 2B Block (AM)", "2-B Block (AM)", "2B (AM)", "Address: 2-B Block"):
            with self.subTest(text=text):
                self.assertEqual(verdict(text, zip5="00027"), ("home", "area"))
                self.assertEqual(verdict(text), ("out", "away"))


class LeftOut(unittest.TestCase):
    OTHER = ["Harbor Point rental", "Mom\u2019s house - Millbrook (AM)", "Mom's - Millbrook", "Moms - Millbrook (AM)",
             "MIL house", "wife's house", "new house (AM)", "Realtor - Millbrook", "Escrow", "For sale",
             "Example Construction", "Example LLC", "Example Church", "Example Apartments", "rent house",
             "Owner: Alex Sample", "Sample residence", "tenent", "ABCD #1234-1", "Millbrook ABCD #1234-1", "Elm Rd (AM)",
             "Rue Example (AM)", "Example Row", "Elm Rd, Millbrook XX 00021", "corner of Elm Rd and Oak Ave",
             "#1234 Elm Rd", "No. 1234 Elm Rd", "Lot 12 Example Mill Rd", "Millbrook/1234 Elm Rd (AM)", "MB-1234 Elm Rd",
             "MB:1234 Elm Rd", "Vacation home (AM)", "HOA clubhouse", "Example Co office - Millbrook",
             "Millbrook condo (AM)", "1234 \u00c9l Elm Rd", "Tenant: call first", "Property mgmt - Millbrook",
             "Airbnb - Millbrook", "Leased - Millbrook", "Landlord: Example Co", "Rentals | Millbrook (AM)",
             "Millbrook (AM) | rental", "Rental: Millbrook (AM)", "her parents' home (AM)", "the other house",
             "Daughter\u2019s house", "Millbrook winter home", "Beach house", "Example Properties",
             # capitals that are nobody's initials; streets that cross
             "Millbrook - MIL (AM)", "MOM", "SON", "Annex", "APT 12", "LOT 45", "SP 45", "STE 100", "PM", "PMC #204", "LLC",
             "ELM ST", "5TH AVE", "HWY 7", "Millbrook - Main & 10th (AM)", "Millbrook - 2nd & Main", "off Main",
             "Millbrook \u0434\u043e\u043c \u043c\u0430\u043c\u044b", "Millbrook North RD", "Millbrook CT", "QQ Club gate 1234",
             "(QQ) (AM)", "#1201 QFT", "Millbrook (AM) BB", "Millbrook \u5bb6",
             # a line that points somewhere else; initials alone; a street glued to its number
             "Millbrook - new address (AM)", "new location", "see notes (AM)", "see address below",
             "Millbrook - see inv notes", "KL (AM)", "Millbrook 123Main", "12thSt", "Millbrook - next door (AM)",
             "Resident: call first - Millbrook (AM)", "Example High (AM)",
             # a number standing alone; letters that only look like the area's
             "Millbrook 10010 (AM)", "M\u0130LLBROOK (AM)", "Millbrook 1234567 (AM)",
             # another site by its number or letter
             "2 - Millbrook (AM)", "B - Millbrook", "Millbrook #2 (AM)", "Millbrook # 45", "A-2 - Millbrook (AM)",
             "2-A - Millbrook", "U-2 Millbrook", "Millbrook No. 2", "Millbrook #B", "Millbrook (2)", "Millbrook - B-2",
             # a product's word on its own is not a count
             "Brightline (AM)", "Shade (AM)"]

    def test_another_property_or_words_this_cannot_read(self):
        for text in self.OTHER:
            with self.subTest(text=text):
                self.assertEqual(verdict(text, index=Finds()), ("out", "other"))

    def test_a_label_can_say_it_too(self):
        for label in ("Job site (rental)", "Job Site: Rental", "Location of rental", "Address (MIL)", "Job site (tenant)",
                      "Address for Example Properties", "Job site 2", "Job site #2", "Address next door", "Job site B",
                      "Rental", "Rental Address", "Job site - Site 2"):
            with self.subTest(label=label):
                self.assertEqual(verdict(label + " - Millbrook (AM)"), ("out", "other"))
        self.assertEqual(verdict("Job site 2 Millbrook")[0], "out")

    def test_another_property_beside_an_address_stays_out(self):
        for text in ("Harbor Point rental | 30 Meadow St", "Job site: 30 Meadow St (AM) | Mom's house Harbor Point",
                     "30 Meadow St | Example Construction", "Job site: 30 Meadow St (AM) | Rental - Harbor Point"):
            with self.subTest(text=text):
                self.assertEqual(verdict(text, index=Finds(**MEADOW)), ("out", "other"))

    def test_without_a_pack_only_a_line_naming_nothing_is_the_home(self):
        bare = J.SiteReader.from_pack("/no/such/folder")
        self.assertEqual(verdict("Millbrook (AM)", reader=bare), ("out", "other"))
        self.assertEqual(verdict("gate 4821", reader=bare), ("home", "area"))
        self.assertEqual(verdict("", reader=bare), ("home", "none"))

    def test_a_pack_cannot_make_a_place_harmless(self):
        r = J.SiteReader(AREAS, harmless=["main", "rental", "Elm Rd", "house", "yard sign"], products=["House numbers"])
        for text in ("off Main", "Millbrook rental", "Millbrook house (AM)", "2 house (AM)"):
            with self.subTest(text=text):
                self.assertEqual(verdict(text, reader=r)[0], "out")
        self.assertEqual(verdict("Millbrook yard sign (AM)", reader=r), ("home", "area"))


class Addresses(unittest.TestCase):
    def test_an_address_decides_where(self):
        for text in ("30 Meadow St | Millbrook (AM)", "Job site: 30 Meadow St (AM)", "Address - 30 Meadow St, (AM)",
                     "Address 30 Meadow St (AM)", "3 garden lamps at 30 Meadow St", "30 Meadow St gate 4821",
                     "30 Meadow St, Millbrook (AM)"):
            with self.subTest(text=text):
                index = Finds(**MEADOW)
                s = read(text, index=index)
                self.assertEqual((s.where, s.point, s.words), ("site", (-100.02, 40.82, "C1"), "30 Meadow St"))
                self.assertEqual(index.asked, [("30 Meadow St", "00021", False)], "the customer's ZIP, no second look")

    def test_the_area_beside_an_address_must_be_where_it_was_found(self):
        for text in ("30 Meadow St | Fairview (JB)", "30 Meadow St, Fairview (AM)"):
            with self.subTest(text=text):
                self.assertEqual(verdict(text, index=Finds(**MEADOW)), ("out", "away"))

    def test_two_streets_or_one_not_found(self):
        self.assertEqual(verdict("Job site: 30 Meadow St & 456 Elm Way (AM)", index=Finds(**MEADOW)), ("out", "address"))
        self.assertEqual(verdict("30 Meadow St | 32 Meadow St", index=Finds(**MEADOW)), ("out", "address"))
        self.assertEqual(verdict("99 Meadow St", index=Finds(**MEADOW)), ("out", "address"))
        self.assertEqual(verdict("30 Meadow St"), ("out", "address"), "no place index: never taken for the home")

    def test_a_street_read_loosely_is_looked_up_never_taken_for_the_home(self):
        cases = {"1234 15th St (AM)": "1234 15th St", "1234 5th Ave": "1234 5th Ave", "1234-B Elm St": "1234-B Elm St",
                 "1234 1/2 Elm St": "1234 1/2 Elm St", "1234-36 Elm St": "1234-36 Elm St", "1234 Ft Example Dr": "1234 Ft Example Dr",
                 "Job site: 1234 N 3rd St (JB)": "1234 N 3rd St", "1234 French St": "1234 French St",
                 "12 Story Rd": "12 Story Rd", "1234 Elm Rd Millbrook XX 00021": "1234 Elm Rd", "1234 Gate Ct": "1234 Gate Ct",
                 "123 High St": "123 High St", "1234 Shade Tree Ln": "1234 Shade Tree Ln"}
        for text, asked in cases.items():
            with self.subTest(text=text):
                index = Finds()
                self.assertEqual(verdict(text, index=index), ("out", "address"))
                self.assertEqual([a[0] for a in index.asked], [asked])
        self.assertEqual(READER.street_in("12 x 30 Meadow St"), "30 Meadow St")
        self.assertEqual(READER.street_in("Millbrook (AM)"), "")
        self.assertEqual(READER.street_in("2B Block (AM)"), "")
        self.assertEqual(READER.street_in("1st Ward (AM)"), "", "a name that begins with a number is a place, not a house")

    def test_a_long_line_is_quick(self):
        for words, n in (("12 x ", 4000), ("1 ft ", 4000), ("gate code 1234 ", 4000), ("Elm ", 24000)):
            with self.subTest(words=words):
                self.assertLess(growth(read, words * n + "1234", words * 4 * n + "1234"), 9)

    def test_an_index_that_fails_places_nothing(self):
        class Broken:
            def locate(self, *a, **k):
                raise RuntimeError("no")
        self.assertEqual(verdict("30 Meadow St", index=Broken()), ("out", "address"))


class OtherPlaces(unittest.TestCase):
    HOME = {"key": "fox gate ct", "zip": "00021", "num": 10.0}

    def says(self, text, reader=READER):
        return reader.names_another_place([text], self.HOME)

    def test_words_that_say_the_job_is_somewhere_else(self):
        for text in ("Tenant will let you in - gate 1234", "Job at 456 Elm Way - 6 lamps", "property manager Example Co",
                     "at mom\u2019s house", "Airbnb guests", "at 1234 Les Example, gate 1357", "Tenants: gate 1357",
                     "old house gate code 1357", "listing - lockbox 1357", "escrow, lockbox 1357", "vacant, gate 1357",
                     "neighbor's gate 1357", "her daughter lives there, gate 1357",
                     "12 benches hung | Notes - job at 456 Elm Way, gate code 1357", "10 Fox Gate Ct; also 456 Elm Way",
                     "job at 456 Elm Ridge", "for sale, lockbox 1357", "new owners, gate 1357",
                     "grandma's, gate 1357", "friend\u2019s place", "guest house gate 1357", "MIL house gate 1357",
                     "his office, gate 1357", "at the rental, gate 1357", "short term rental gate 1357",
                     "2nd property gate 1357", "leased, gate 1357", "accessory unit gate 1357", "open house lockbox 1357",
                     "lockbox 1357, sellers moved out", "showings: lockbox 1357", "other house gate 1357",
                     "beach house gate 1357", "2nd home gate 1357", "Install at 456 Rue Example"):
            with self.subTest(text=text):
                self.assertTrue(self.says(text))

    def test_a_packs_own_words_for_another_place(self):
        r = J.SiteReader(AREAS, elsewhere_words=["showroom", "\u0434\u0430\u0447\u0430"])
        for text in ("Showroom, gate 1357", "\u0434\u0430\u0447\u0430 1357"):
            self.assertTrue(self.says(text, reader=r))
            self.assertFalse(self.says(text))
        self.assertFalse(self.says("showrooms gate 1357", reader=r), "a whole word")

    def test_words_that_do_not(self):
        for text in ("", "Work at 10 Fox Gate Ct, gate 1357", "Hang 3 lamps and 1 custom shelf, gate 1357",
                     "Rental rate - 2 weeks, gate 1357", "rental benches - 2 weeks", "gate code 4821, call first"):
            with self.subTest(text=text):
                self.assertFalse(self.says(text))

    def test_a_regions_own_street_words(self):
        self.assertFalse(self.says("456 Bayou Example, gate 1357"), "a number and words nobody says are a street")
        r = J.SiteReader(AREAS, products=["Bayou lamps"], street_words=["Bayou", "7th"])
        self.assertTrue(self.says("456 Bayou Example, gate 1357", reader=r))
        self.assertEqual(verdict("2 bayou (AM)", reader=r)[0], "out", "nor does a product's name make it harmless")

    def test_with_no_home_known_every_street_is_another(self):
        self.assertTrue(READER.names_another_place(["at 10 Fox Gate Ct"], None))

    def test_the_address_an_invoice_is_made_out_to(self):
        for address, elsewhere in (("55 Old Mill Ct", True), ("10 Fox Gate Ct", False), ("10 Fox Gate Court", False),
                                   ("PO Box 55", False), ("", False), (None, False), ("12 Fox Gate Ct", True)):
            with self.subTest(address=address):
                self.assertEqual(READER.billed_elsewhere(address, self.HOME), elsewhere)


class Businesses(unittest.TestCase):
    def test_a_households_organization(self):
        for org in ("Sample Family Trust", "Sample Living Trust dtd 3/4/2001", "Alex Sample", "Alex J. Sample",
                    "Sample Co-Trustee", "Sample Trust u/a/d 1/2/03", "The Sample's", "", None):
            with self.subTest(org=org):
                self.assertFalse(J.SiteReader.is_business(org, "Alex Sample"))
        self.assertFalse(J.SiteReader.is_business("O'Sample Family", "Alex O'Sample"))

    def test_a_business_by_its_organization(self):
        for org in ("Sample Family Rentals LLC", "Example Mill Property Management", "Example Living Realty",
                    "Alex Trustee Services Inc", "Alex & Jo Sample", "Sample Realty", "Sample Real Estate",
                    "Alex Sample & Associates", "Sample Interiors", "Example Outdoor Living", "Jordan Family Trust", "1234",
                    "Sample Family, L.P.", "Sample P.C.", "Sample D.D.S.", "J & J", "Sample Family Trust c/o Sample",
                    "Example Realty"):
            with self.subTest(org=org):
                self.assertTrue(J.SiteReader.is_business(org, "Alex Sample"))

    def test_a_business_by_the_customers_own_name(self):
        for name in ("Example Rentals", "Example Property Management", "Example HOA", "Example Leasing", "Example Prop Mgt",
                     "Example Townhomes", "Example Villas", "Example Glass Co", "Example Co-Op", "Sample P.C."):
            with self.subTest(name=name):
                self.assertTrue(J.SiteReader.is_business("", name))


class FromThePacks(unittest.TestCase):
    """The example packs: the areas, ZIP names, centres, initials and products they give."""

    @classmethod
    def setUpClass(cls):
        cls.addClassCleanup(R.set_current, R.current())
        cls.reader = J.SiteReader.from_pack(names.PACK_DIR, R.load({"region_dir": str(names.REGION_DIR)}))

    def test_the_packs_words(self):
        for text, zip5, want in (("Job site: Northtown (AM)", "00011", ("home", "area")),
                                 ("N Town (JB) gate #4821", "00011", ("home", "area")),
                                 ("NT gate 4821", "00011", ("home", "area")),
                                 ("Job site: Westvale (AM)", "00011", ("out", "away")),
                                 ("3 garden lamps (SR)", "00013", ("home", "area")),
                                 ("00012 (AM)", "00011", ("out", "away")),
                                 ("Example Region (AM)", "00011", ("out", "away")),
                                 ("Courtyard gate 4821", "00011", ("home", "area")),
                                 ("Second address: Northtown", "00011", ("out", "other"))):
            with self.subTest(text=text):
                self.assertEqual(verdict(text, reader=self.reader, zip5=zip5, home=None, town=""), want)

    def test_which_lines_say_where(self):
        for line, says in (("Job site: Northtown (AM)", True), ("job site: 100 Main St", True), ("Address (rental)", True),
                           ("Second address: Northtown", True), ("Stone planter install Brightline", False),
                           ("Relocation of a lamp", False), ("", False), (None, False)):
            with self.subTest(line=line):
                self.assertEqual(self.reader.is_site_line(line), says)


if __name__ == "__main__":
    unittest.main()
