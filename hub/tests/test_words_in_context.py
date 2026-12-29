"""Words read from the words around them: "services" is everything a business sells or one kind of its work, and the
rest of the question says which (terms.yml next / prev / not_next / not_prev / alone / otherwise; understand/terms.py)."""
import contextlib
import io
import shutil
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
import yaml
from _ledger import make_hub
from _reader import NEW, PACK_DIR, REPAIR, context, filters
from zorderz_hub import __main__ as cli
from zorderz_hub import region
from zorderz_hub.pack import load_pack
from zorderz_hub.understand import read as R
from zorderz_hub.understand import review
from zorderz_hub.understand import terms as TM
from zorderz_hub.understand.text import nearest, prepare

NOTE = "read as everything sold"
CTX = context()


def setUpModule():
    context()                       # loads the example region again: another test module may have loaded one of its own


def read(question, previous=None):
    return R.read(question, CTX, previous=previous)


def then(first, question):
    return read(question, previous=read(first).spec)


class EverythingSold(unittest.TestCase):
    def test_what_the_business_sells_is_by_product(self):
        for q in ("revenue from services in 2025", "our services", "revenue for all of our services in 2025",
                  "revenue from products and services in 2025", "which services sold the most in 2025",
                  "revenue by service in 2025", "jobs for each service in 2025", "services breakdown 2025",
                  "what service sold best in 2025", "revenue from services by year", "services in Northtown in 2025",
                  "each service revenue 2025", "service's revenue 2025", "service categories 2025",
                  "Revenue By Services In 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.spec.get("split"), filters(r, "work_types")), ("complete", "product", []),
                                 r.unread)
                self.assertTrue(any(NOTE in a for a in r.assumptions), r.assumptions)

    def test_it_reads_as_products_does(self):
        for q in ("revenue from services in 2025", "which services sold best in 2025", "top services in 2025",
                  "revenue by services by month in 2025"):
            with self.subTest(q=q):
                self.assertEqual(read(q).spec, read(q.replace("services", "products")).spec)

    def test_another_grouping_wins(self):
        for q, split in (("revenue from services by town in 2025", "area"),
                         ("revenue from services by brand in 2025", "tag_brand"),
                         ("revenue from services by sales tax area in 2025", "tax_area")):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.spec.get("split"), r.spec.get("facet")), ("complete", split, None))
                self.assertEqual(filters(r, "work_types"), [])
        r = read("revenue by services by town in 2025")                  # said outright: both are kept
        self.assertEqual((r.spec.get("split"), r.spec.get("facet")), ("product", "area"))

    def test_not_just_repairs(self):
        for q in ("all services, not just repairs", "not just repairs, all services",
                  "all services instead of just repairs", "I don't want just repairs. Show all services for 2025",
                  "all services rather than repairs", "all services, not repairs only", "Not repairs. All services. 2025",
                  "don't filter to repairs, show all services", "all services, and not only repairs and installs"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.spec.get("split"), filters(r, "work_types")), ("complete", "product", []),
                                 r.unread)
        r = read("not just repairs but installs too")                    # both kinds of work are meant
        self.assertEqual((r.status, sorted(filters(r, "work_types"))), ("complete", [NEW, REPAIR]))
        r = read("not only garden lamps but also mailboxes 2025")
        self.assertEqual(sorted(filters(r, "products")), ["Garden lamps", "Mailboxes"])

    def test_service_area_is_where_the_business_works(self):
        for q in ("revenue by service area in 2025", "jobs by service areas", "top service areas 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.spec.get("split"), filters(r, "work_types")), ("complete", "area", []))
        r = read("jobs in our service area in 2025")                     # every town together
        self.assertEqual((r.status, r.spec.get("split"), r.spec.get("filters")), ("complete", None, None))


class OneKindOfWork(unittest.TestCase):
    def test_repair_work_stays_repair_work(self):
        for q in ("service jobs in 2025", "service calls in 2025", "service work revenue 2025", "service revenue 2025",
                  "jobs that were services in 2025", "repairs and services revenue 2025", "revenue from repairs in 2025",
                  "which service jobs were in Northtown in 2025", "each service visit in 2025", "only services in 2025",
                  "just our services 2025", "services only 2025", "how many of our jobs are services",
                  "top service towns 2025", "best service month in 2025", "any service revenue in Midvale"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, filters(r, "work_types")), ("complete", [REPAIR]), r.unread)
                self.assertNotEqual(r.spec.get("split"), "product")
                self.assertFalse(any(NOTE in a for a in r.assumptions), r.assumptions)

    def test_left_out_is_that_work(self):
        for q in ("revenue excluding services 2025", "jobs without services in 2025", "revenue other than services 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual(r.spec.get("filters"), {"exclude_work_types": [REPAIR]})
        r = read("revenue excluding Northtown by services in 2025")      # only in the exclusion's own clause
        self.assertEqual((r.spec.get("split"), r.spec.get("filters")), ("product", {"exclude_areas": ["Northtown"]}))
        r = read("services except repairs in 2025")                      # and no note under a chart that leaves it out
        self.assertEqual((r.spec.get("split"), r.spec.get("filters")), ("product", {"exclude_work_types": [REPAIR]}))
        self.assertFalse(any(NOTE in a for a in r.assumptions))

    def test_set_against_or_beside_other_work(self):
        for q in ("services vs new installations 2025", "services compared with new installs 2025", "new vs services 2025",
                  "service vs new install revenue by year"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.spec.get("split"), sorted(filters(r, "work_types"))), ("work_type", [NEW, REPAIR]))
        for q in ("services and installs 2025", "services/installs 2025", "services, installs 2025", "installs plus services",
                  "services + installs", "services as well as installs", "services & installs 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual(sorted(filters(r, "work_types")), [NEW, REPAIR])
                self.assertNotEqual(r.spec.get("split"), "product")
        self.assertEqual(filters(read("revenue from new install services in 2025"), "work_types"), [NEW])
        self.assertEqual(filters(read("new vs existing customers by year"), "work_types"), [])     # "new" customers

    def test_beside_a_product_it_is_not_read(self):
        for q in ("garden lamps and services 2025", "garden lamps vs services 2025", "garden lamps, services 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.unread), ("partial", ["services"]))
        self.assertEqual(read("garden lamp services in 2025").status, "complete")       # services for garden lamps

    def test_customer_service_is_nothing_charts_has(self):
        for q in ("customer services 2025", "customer service revenue"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, filters(r, "work_types"), r.spec.get("split")), ("partial", [], None))


class FollowUps(unittest.TestCase):
    def test_everything_sold_now(self):
        for q in ("same for services", "what about services", "now all services"):
            r = then("revenue from repairs in 2025", q)
            with self.subTest(q=q):
                self.assertEqual((filters(r, "work_types"), r.spec.get("split")), ([], "product"))
        r = then("garden lamps revenue 2025", "now all services")
        self.assertEqual((r.spec.get("split"), r.spec.get("filters")), ("product", None))
        r = then("service calls by month 2025", "and services")
        self.assertEqual((r.spec.get("grain"), filters(r, "work_types")), ("month", []))
        r = then("revenue by town 2025", "same for services")            # the grouping on screen stays
        self.assertEqual((r.spec.get("split"), r.spec.get("filters")), ("area", None))

    def test_what_this_question_names_stays(self):
        r = then("revenue by product 2025", "just services")
        self.assertEqual(filters(r, "work_types"), [REPAIR])
        r = then("revenue by town 2025", "garden lamp services")
        self.assertEqual(filters(r, "products"), ["Garden lamps"])


class TheEntries(unittest.TestCase):
    """The keys work for any word of any pack."""

    def build(self, *entries):
        d = Path(tempfile.mkdtemp(prefix="zorderz-hub-terms-"))
        self.addCleanup(shutil.rmtree, d, True)
        raw = yaml.safe_load((PACK_DIR / "terms.yml").read_text(encoding="utf-8"))
        raw["charts"]["terms"] = list(entries) + raw["charts"]["terms"]
        (d / "terms.yml").write_text(yaml.safe_dump(raw), encoding="utf-8")
        shutil.copy(PACK_DIR / "lead_sources.yml", d / "lead_sources.yml")
        terms = TM.build(load_pack(PACK_DIR), d)
        return terms, context(terms)

    def test_the_example_pack_has_no_problem(self):
        self.assertEqual(CTX.terms.problems, [])

    def test_next_alone_and_otherwise(self):
        _t, ctx = self.build({"words": ["widget"], "products": ["Garden lamps"], "next": ["jobs"], "alone": False})
        self.assertEqual(R.read("widget jobs in 2025", ctx).spec.get("filters"), {"products": ["Garden lamps"]})
        r = R.read("widget revenue in 2025", ctx)                        # no `otherwise`: the word stays unread
        self.assertEqual((r.status, r.unread), ("partial", ["widget"]))
        _t, ctx = self.build({"words": ["gadget"], "products": ["Garden lamps"], "not_prev": ["by"], "otherwise": "area"})
        self.assertEqual(R.read("gadget revenue in 2025", ctx).spec.get("filters"), {"products": ["Garden lamps"]})
        r = R.read("revenue by gadget in 2025", ctx)
        self.assertEqual((r.spec.get("split"), r.spec.get("filters")), ("area", None))

    def test_context_unless_and_stop_words_come_first(self):
        _t, ctx = self.build({"words": ["gizmo"], "products": ["Garden lamps"], "context": ["workshop"],
                              "not_prev": ["by"], "otherwise": "area"},
                             {"words": ["widget"], "products": ["Garden lamps"], "stop_prev": ["toy"]})
        r = R.read("revenue by gizmo in 2025", ctx)
        self.assertEqual((r.status, r.unread, r.spec.get("split")), ("partial", ["gizmo"], None))
        self.assertIn("widget", R.read("toy widget revenue in 2025", ctx).unread)
        self.assertEqual(R.read("widget revenue in 2025", ctx).status, "complete")

    def test_a_measure_word_its_unless_stops_is_the_measure(self):
        _t, ctx = self.build({"words": ["brought in"], "tags": ["Painted"], "unless": ["brought in the most"]})
        r = R.read("which product brought in the most in 2025", ctx)
        self.assertEqual((r.status, r.spec.get("measure"), r.spec.get("filters")), ("complete", "revenue", None))
        self.assertEqual(R.read("jobs brought in 2025", ctx).spec.get("filters"), {"tags": ["Painted"]})

    def test_strict_values(self):
        terms, _ctx = self.build({"words": ["asastring"], "products": ["Garden lamps"], "alone": "false"},
                                 {"words": ["abareno"], "products": ["Garden lamps"], "prev": [False, "fine"]},
                                 {"words": ["badgroup"], "products": ["Garden lamps"], "otherwise": "made up"})
        self.assertEqual([[w in p for p in terms.problems].count(True) for w in ("asastring", "abareno", "badgroup")],
                         [1, 1, 1], terms.problems)
        for w in ("asastring", "abareno", "badgroup"):
            self.assertNotIn(w, terms.phrases)

    def test_a_person_is_told_what_was_left_out(self):
        """An entry the hub can't use is named when the hub starts, and so is a file it can't read."""
        def told(change):
            d = Path(tempfile.mkdtemp(prefix="zorderz-hub-told-")) / "pack"
            self.addCleanup(shutil.rmtree, d.parent, True)
            shutil.copytree(PACK_DIR, d)
            text = (d / "terms.yml").read_text(encoding="utf-8")
            (d / "terms.yml").write_text(change(text), encoding="utf-8")
            err = io.StringIO()
            with contextlib.redirect_stderr(err):
                cli.say_word_problems(make_hub(pack_dir=str(d)))
            return err.getvalue().splitlines()
        self.assertEqual(told(lambda t: t), [])
        said = told(lambda t: t.replace("alone: false\n", 'alone: "no"\n'))
        self.assertEqual(said, ["zorderz-hub: terms.yml ['services']: alone must be true or false, not 'no'"])
        said = told(lambda t: t + "\n  broken: [\n")
        self.assertEqual(said, ["zorderz-hub: terms.yml: could not be read (ParserError); none of its words are used"])
        said = told(lambda t: t.replace("  terms:\n", "  terms:\n    - only words\n", 1))
        self.assertEqual(said, ["zorderz-hub: the question reader is off: the identity pack's words could not be read"])

    def test_a_long_question_reads_each_word_once(self):
        calls, real = [], TM.sense
        TM.sense = lambda *a, **k: calls.append(1) or real(*a, **k)
        try:
            prep = prepare("services and installs and repairs, garden lamps, services vs new installs " * 60,
                           CTX.terms.known_words, CTX.terms.never_correct)
            hits = CTX.terms.match(prep)
            TM.resolve(hits, prep)
        finally:
            TM.sense = real
        self.assertLessEqual(len(calls), 2 * len(hits))


class AroundTheReader(unittest.TestCase):
    def test_what_the_reader_did_is_reported(self):
        r = read("revenue by services in 2025")
        self.assertEqual([h for h in r.hits if h["phrase"] == "services"],
                         [{"kind": "dim", "phrase": "services", "start": 2, "end": 3, "value": "product"}])
        r = read("how many unpaid jobs of ours by town over time")
        self.assertTrue(any(h["kind"] == "special_payment" and h["value"] == "unpaid" for h in r.hits), r.hits)
        self.assertTrue(r.trend)
        self.assertEqual([w[0] for w in r.skipped], ["of", "ours"])
        r = read("Jobs by month in 2025")
        self.assertEqual((r.grain_said, [r.tokens[i][0] for i in r.time_tokens]), (True, ["2025"]))
        r = read("all services, not just repairs")
        self.assertTrue(any(h["kind"] == "not_only" and h["phrase"] == "not just repairs" for h in r.hits), r.hits)

    def test_the_models_guard_reads_the_same_way(self):
        def said(q):
            return review.said_values(q, CTX.terms)
        self.assertNotIn(REPAIR.casefold(), said("revenue from our services in 2025"))
        self.assertIn(REPAIR.casefold(), said("service jobs in 2025"))
        self.assertIn("no work type", load_pack(PACK_DIR).spec_prompt())

    def test_distinct_unique_and_different_ask_for_nothing_more(self):
        for q in ("distinct customers in 2025", "how many unique customers in 2025", "different customers in 2025"):
            r = read(q)
            with self.subTest(q=q):
                self.assertEqual((r.status, r.spec.get("measure")), ("complete", "customers"))
                self.assertEqual(r.corrections, [])
        for typed in ("district", "differing"):                          # and are never what a typo becomes
            self.assertNotIn(typed, [c[0] for c in read(typed + " revenue 2025").corrections])

    def test_a_typo_that_ends_in_s_is_the_plural(self):
        known = frozenset({"service", "services", "show", "shop"})
        self.assertEqual([nearest(w, known) for w in ("servics", "servicse", "servce", "shown")],
                         ["services", "services", "service", "show"])
        self.assertEqual(prepare("services, installs + repairs").gaps, ["", ", ", " + "])

    def test_place_names_with_a_coast_word_are_the_packs(self):
        self.assertEqual(filters(read("jobs inland in 2025"), "coast_sides"), ["Inland"])
        r = read("jobs in the inland ridge in 2025")                     # region.json coast_names
        self.assertEqual(filters(r, "coast_sides"), [])
        pack = load_pack(PACK_DIR)
        pack.areas = list(pack.areas) + ["Harbor Coast"]
        pack.aliases = {**pack.aliases, "Harbor Coast": ["Harbour Coastal"]}
        ctx = context(TM.build(pack, PACK_DIR), pack)
        for q in ("jobs in Harbor Coast in 2025", "jobs in harbour coastal in 2025"):
            r = R.read(q, ctx)
            with self.subTest(q=q):
                self.assertEqual((filters(r, "areas"), filters(r, "coast_sides")), (["Harbor Coast"], []))
        self.assertEqual(region.Region(".", {"coast_names": ["a", " "]}).coast_names, ["a"])


if __name__ == "__main__":
    unittest.main()
