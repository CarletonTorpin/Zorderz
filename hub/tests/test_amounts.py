"""The business's currency sign and number format in the hub's own sentences (amounts.py): what is written, what is read
back out of a model's words, and what a typed question means. A hub whose settings say nothing says what it always did.
"""
import contextlib
import io
import json
import re
import unittest
from pathlib import Path
from unittest import mock

import _env  # noqa: F401
from _ledger import TODAY, job, ledger, make_hub, people
from zorderz_hub import __main__ as cli
from zorderz_hub import access, amounts, compute, config, prospect, zipfacts
from zorderz_hub.llm import numbers_ok
from zorderz_hub.mail import ask
from zorderz_hub.understand import caption, describe, execute, weatherview, zipview
from zorderz_hub.understand import read as reader

NB, Q = "\u00a0", "\u2019"
STANDARD = ("$", "1,234.56")
EURO, KRONE, FRANC, POUND = ("€", "1.234,56"), ("kr", "1 234,56"), ("CHF ", "1'234.56"), ("£", "1,234.56")
OWNER = {"caller": "ui", "ops": ["health", "vocab", "ask", "run_spec", "run_v2", "drill", "list_jobs"], "scope": None,
         "money": True, "by_person": True, "line_items": "all", "kiosk": False, "accounts": True, "invoices": "all",
         "me": "AM", "compare": True}


def cfg(how):
    return dict(zip(("currency_sign", "number_format"), how))


class Written(unittest.TestCase):
    """The business writes amounts one way for the length of a test."""

    def setUp(self):
        self.addCleanup(amounts.set_current, {})

    def writes(self, how):
        self.assertEqual(amounts.set_current(cfg(how)), [])


# ---------------------------------------------------------------- the settings
class SettingsTest(Written):
    def test_a_hub_that_says_nothing_writes_dollars_as_ever(self):
        self.assertEqual((config.DEFAULTS["currency_sign"], config.DEFAULTS["number_format"]), STANDARD)
        for empty in ({}, None, cfg(STANDARD)):
            self.assertEqual(amounts.settings(empty), (*STANDARD, []))
        amounts.set_current(cfg(EURO))
        make_hub()                                           # a settings file from before has neither: the standard ones
        self.assertTrue(amounts.standard())

    def test_the_four_formats_are_the_websites(self):
        php = Path(__file__).resolve().parents[2] / "zorderz" / "inc" / "class-zdz-business-profile.php"
        if not php.exists():
            self.skipTest("the website is not here")
        block = php.read_text(encoding="utf-8").split("const NUMBER_FORMATS = [", 1)[1].split("];", 1)[0]
        marks = {"\\u{00A0}": NB, "\\u{2019}": Q}
        theirs = {a or b: (point, marks.get(between, between)) for a, b, point, between in
                  re.findall(r"""(?:'([^']+)'|"([^"]+)")\s*=>\s*\[ '(.)', ['"](.+?)['"] \]""", block)}
        self.assertEqual(theirs, amounts.FORMATS)

    def test_a_sign_or_format_that_cannot_be_used_is_said_and_the_standard_one_stands(self):
        for sign in ("", " €", "1", "a,b", "<b>", "it's", "-", "toolongasign", "$\u202e", None, 5, ["€"]):
            with self.subTest(sign=sign):
                got = amounts.settings({"currency_sign": sign})
                self.assertEqual((got[0], len(got[2])), ("$", 1))
        for fmt in ("", "1.234", "de", None, 3, ["1,234.56"]):
            with self.subTest(format=fmt):
                got = amounts.settings({"currency_sign": "€", "number_format": fmt})
                self.assertEqual((got[0], got[1], len(got[2])), ("€", "1,234.56", 1))
        for sign in ("$", "€", "kr", "kr.", "CHF ", "R$", "zł", "US$", "د.إ"):
            self.assertEqual(amounts.settings({"currency_sign": sign})[::2], (sign, []))
        err = io.StringIO()
        with contextlib.redirect_stderr(err):
            cli.say_word_problems(make_hub(currency_sign="5", number_format="x"))
        self.assertEqual(len([x for x in err.getvalue().splitlines() if "currency_sign '5'" in x or "number_format 'x'" in x]), 2)
        self.assertEqual(make_hub(currency_sign="€", number_format="1.234,56").word_problems(), [])


# ---------------------------------------------------------------- writing
class WritingTest(Written):
    ROWS = [   # what is written, in each of the five
        (lambda: compute.total_text(12345, "revenue"), "$12,345", "€12.345", f"kr12{NB}345", f"CHF 12{Q}345", "£12,345"),
        (lambda: compute.total_text(999.5, "avg_job"), "$999.50 average job", "€999,50 average job", "kr999,50 average job", "CHF 999.50 average job", "£999.50 average job"),
        (lambda: compute.total_text(1234, "jobs"), "1,234 jobs", "1.234 jobs", f"1{NB}234 jobs", f"1{Q}234 jobs", "1,234 jobs"),
        (lambda: compute.total_text(1234.5, "units", "lamps"), "1,234.5 lamps", "1.234,5 lamps", f"1{NB}234,5 lamps", f"1{Q}234.5 lamps", "1,234.5 lamps"),
        (lambda: compute.history_text(1200, 5000, "revenue"), "includes 1,200 repeat jobs ($5,000) found from history", "includes 1.200 repeat jobs (€5.000) found from history",
         f"includes 1{NB}200 repeat jobs (kr5{NB}000) found from history", f"includes 1{Q}200 repeat jobs (CHF 5{Q}000) found from history", "includes 1,200 repeat jobs (£5,000) found from history"),
        (lambda: caption.money(259520.5), "$259,521", "€259.521", f"kr259{NB}521", f"CHF 259{Q}521", "£259,521"),
        (lambda: caption.pct(5.25), "5.2%", "5,2%", "5,2%", "5.2%", "5.2%"),
        (lambda: describe.job_size_phrase({"job_min": 1000, "job_max": 5000.01}), "jobs of $1,000 to $5,000", "jobs of €1.000 to €5.000",
         f"jobs of kr1{NB}000 to kr5{NB}000", f"jobs of CHF 1{Q}000 to CHF 5{Q}000", "jobs of £1,000 to £5,000"),
        (lambda: describe.job_size_phrase({"job_min": 2500000}), "jobs of $2.5 million or more", "jobs of €2,5 million or more", "jobs of kr2,5 million or more", "jobs of CHF 2.5 million or more", "jobs of £2.5 million or more"),
        (lambda: zipview.fmt_value(1234.5, "revenue"), "$1,234", "€1.234", f"kr1{NB}234", f"CHF 1{Q}234", "£1,234"),
        (lambda: zipfacts.fmt(1250.4, "per_sqmi"), "1,250 per sq mi", "1.250 per sq mi", f"1{NB}250 per sq mi", f"1{Q}250 per sq mi", "1,250 per sq mi"),
        (lambda: prospect._fmt(2.25, 1), "2.2", "2,2", "2,2", "2.2", "2.2"),
        (lambda: weatherview._money(1234.4), "$1,234", "€1.234", f"kr1{NB}234", f"CHF 1{Q}234", "£1,234"),
        (lambda: zipfacts.base_words("homes"), "1,000 homes", "1.000 homes", f"1{NB}000 homes", f"1{Q}000 homes", "1,000 homes"),
    ]

    def test_one_figure_in_each_business_s_way(self):
        for i, how in enumerate((STANDARD, EURO, KRONE, FRANC, POUND)):
            self.writes(how)
            for write, *said in self.ROWS:
                with self.subTest(how=how, standard=said[0]):
                    self.assertEqual(write(), said[i])

    def test_the_census_counts_in_dollars_whatever_the_business_does(self):
        self.assertEqual(zipfacts.fmt(812000, "money"), "$812,000")
        self.writes(EURO)
        self.assertEqual((zipfacts.fmt(812000, "money"), zipfacts.fmt(812000, "money", True)), ("$812.000", "$812k"))

    def test_no_sentence_writes_the_sign_by_itself(self):
        """A new sentence that puts "$" before a figure would be wrong for every business with another currency."""
        found = {}
        for f in sorted((Path(amounts.__file__).parent).rglob("*.py")):
            hits = re.findall(r'''f["'][^"'\n]*\$\{|["']\$["'] ?\+|\$%[.\d]*[fds]''', f.read_text(encoding="utf-8"))
            if hits:
                found[f.name] = len(hits)
        self.assertEqual(found, {"zipfacts.py": 2, "engine.py": 1}, "the Census's dollars, and the Ai provider's")


# ---------------------------------------------------------------- the hub's answers
class AnswersTest(Written):
    @classmethod
    def setUpClass(cls):
        towns = ("Northtown", "Southport", "Eastvale")
        cls.data = ledger([job(f"c{i % 40}", town=towns[i % 3], day=f"{2024 + i % 2}-0{1 + i % 8}-10", dollars=(480, 1234.56, 7600.25, 51000)[i % 4],
                               product=("Garden lamps", "Shelves")[i % 2], units=1.0 + i % 3) for i in range(1500)])

    def hub(self, how):
        hub = make_hub(self.data, limits={"body_bytes": 65536, "ask_per_minute_per_user": 10 ** 6, "search_limit": 50},
                       review_mode="off", **cfg(how))
        hub._ask = lambda q, access=OWNER, **kw: self.said(hub.dispatch({"op": "ask", "user": "wp_7", "today": TODAY,
                                                                          "access": access, "question": q, **kw}))
        return hub

    def said(self, reply):
        self.assertTrue(reply["ok"], reply)
        return reply["data"]

    def test_a_whole_answer_says_the_business_s_money(self):
        for how, amount in ((EURO, r"€\d{1,3}(\.\d{3})*(,\d\d)?"), (KRONE, rf"kr\d{{1,3}}({NB}\d{{3}})*(,\d\d)?"),
                            (FRANC, rf"CHF \d{{1,3}}({Q}\d{{3}})*(\.\d\d)?")):
            hub = self.hub(how)
            for q in ("revenue by town in 2024", "average job by product", "largest and smallest jobs by town", "revenue 2024 vs 2025",
                      "average revenue per month in 2024", "revenue for jobs over $5,000 by year"):
                d = hub._ask(q)
                words = [d["caption"], d["spec"]["title"], d["result"]["title_full"], *d["result"]["notes"], *d["result"]["read_as"]]
                with self.subTest(how=how, q=q):
                    self.assertNotIn("$", json.dumps(d, ensure_ascii=False))
                    self.assertRegex(" ".join(words), amount)

    def test_the_drill_panel_too(self):
        hub = self.hub(EURO)
        spec = hub._ask("revenue by town in 2024")["spec"]
        spec.pop("v2")
        d = self.said(hub.dispatch({"op": "drill", "user": "wp_7", "today": TODAY, "access": OWNER, "spec": spec, "group": "Northtown", "period": None}))
        bar = d["drill"]["bars"][0]
        self.assertRegex(bar["total_text"], r"^€\d")
        self.assertRegex(d["drill"]["title"], r" · €\d")
        self.assertEqual((bar.pop("unit"), d["drill"].pop("unit")), ("$", "$"), "the website's mark for an amount, not a word")
        self.assertNotIn("$", json.dumps(d))

    def test_somebody_without_money_reads_no_dollars_either(self):
        for how, said in ((STANDARD, "Dollar figures aren't available to you; showing jobs instead."),
                          (EURO, "Amounts aren't available to you; showing jobs instead.")):
            hub = self.hub(how)
            d = hub._ask("revenue by town in 2024", access=dict(OWNER, money=False))
            self.assertIn(said, d["result"]["notes"] + d["spec"]["assumptions"], how)
            self.assertNotIn(amounts.sign().strip(), d["caption"])
        self.writes(EURO)
        self.assertEqual(amounts.dollars(*access.COMPARE_NOTE), "Comparing salespeople shows job counts only; amounts are for your own jobs.")

    def test_a_suggestion_pressed_is_read_as_it_says(self):
        """The hub's own "Jobs over €5.000" comes back as a question."""
        for how, first in ((STANDARD, "Jobs over $5,000"), (EURO, "Jobs over €5.000"), (KRONE, f"Jobs over kr5{NB}000"), (FRANC, f"Jobs over CHF 5{Q}000")):
            hub = self.hub(how)
            d = hub._ask("big jobs")
            self.assertEqual((d["status"], d["spec"]["clarify_options"][0]), ("clarify", first))
            self.assertIn(first.replace("Jobs", "jobs"), d["spec"]["clarify_question"])
            for option, bound in zip(d["spec"]["clarify_options"], ({"job_min": 5000}, {"job_min": 10000}, {"job_max": 500})):
                f = hub._ask(option)["spec"]["filters"]
                self.assertEqual({k: f[k] for k in ("job_min", "job_max") if f.get(k) is not None}, bound, option)

    def test_the_question_is_given_back_as_it_was_typed(self):
        hub = self.hub(EURO)
        self.assertEqual(hub._ask("what are my territories?")["question"], "what are my territories?")

    def test_a_count_of_mail(self):
        asked = {"kind": "count", "filters": {}, "terms": ["lamp"], "minus": []}
        with mock.patch.object(ask.stats, "count", return_value=1250), mock.patch.object(ask.search, "run", return_value={"hits": []}):
            self.assertEqual(ask.fixed(asked, None)["answer"], "1,250 messages match.")
            self.writes(EURO)
            self.assertEqual(ask.fixed(asked, None)["answer"], "1.250 messages match.")


# ---------------------------------------------------------------- a typed question
class QuestionTest(Written):
    CASES = {
        EURO: (("jobs over €5.000", "jobs over $5,000"), ("jobs over 5.000 €", "jobs over $5,000"), ("jobs over € 1.234,50 by month", "jobs over $1,234.50 by month"),
               ("jobs between 1.000 and 5.000", "jobs between 1,000 and 5,000"), ("€500+ jobs", "$500+ jobs"), ("jobs over €5k", "jobs over $5k"), ("jobs over €1,5k", "jobs over $1.5k"),
               ("within 1,5 miles", "within 1.5 miles"), ("jobs over $5,000", "jobs over $5,000"), ("jobs over 5,000", "jobs over 5,000"), ("jobs in 2025", "jobs in 2025"),
               ("revenue for 00011, 00012", "revenue for 00011, 00012"), ("jobs on 12.10.2025", "jobs on 12.10.2025"), ("top 5, 10", "top 5, 10"), ("€2.500.000 or more", "$2,500,000 or more")),
        KRONE: (("jobs over 5 000 kr", "jobs over $5,000"), ("jobs over kr5 000", "jobs over $5,000"), (f"Jobs over kr5{NB}000", "Jobs over $5,000"), ("jobs over KR 1 234,50", "jobs over $1,234.50"),
                ("jobs in 2024 and 2025", "jobs in 2024 and 2025"), ("work in Kragero", "work in Kragero"), ("10k kr jobs", "$10k jobs")),
        FRANC: ((f"Jobs over CHF 5{Q}000", "Jobs over $5,000"), ("jobs over chf 5'000.50", "jobs over $5,000.50"), ("jobs over 5000 CHF", "jobs over $5000"), ("Alex's jobs", "Alex's jobs"), ("jobs over 5,000", "jobs over 5,000")),
        POUND: (("jobs over £5,000", "jobs over $5,000"), ("jobs over 5,000 pounds", "jobs over 5,000 pounds")),
        ("$", "1.234,56"): (("jobs over $5.000", "jobs over $5,000"), ("jobs over 5.000", "jobs over 5,000")),
        STANDARD: (("jobs over €5.000", "jobs over €5.000"), ("jobs over $5,000", "jobs over $5,000"), ("within 1,5 miles", "within 1,5 miles")),
    }

    def test_amounts_are_read_as_the_reader_knows_them(self):
        for how, cases in self.CASES.items():
            self.writes(how)
            for typed, read in cases:
                with self.subTest(how=how, typed=typed):
                    self.assertEqual(amounts.question(typed), read)
                    self.assertEqual(amounts.question(amounts.question(typed)), amounts.question(read), "read once or twice")

    def test_every_size_comes_back(self):
        """What the hub writes of a job's size, typed as a question, is that size again."""
        for how in (STANDARD, EURO, KRONE, FRANC, POUND, ("R$", "1.234,56"), ("US$", "1,234.56"), ("kr.", "1.234,56")):
            self.writes(how)
            for v in (1, 50, 500, 999.99, 1000, 1234.5, 12345.67, 250000, 1000000):
                for words in ("jobs over " + amounts.exact(v), "jobs over " + (amounts.whole(v) if v == int(v) else amounts.exact(v)) + " by month"):
                    with self.subTest(how=how, words=words):
                        self.assertEqual(reader.job_size(amounts.question(words))[0], v)


# ---------------------------------------------------------------- a model's words
class ModelsWordsTest(Written):
    def test_the_figures_in_a_sentence(self):
        self.assertIsNone(amounts.figures("$1,234.50"), "the standard way has a rule of its own")
        self.writes(EURO)
        self.assertEqual(amounts.figures("€12.345,50 from 1.250 jobs in 2025, 12,5%, Q3"), [("12.345,50", 12345.5), ("1.250", 1250.0), ("2025", 2025.0), ("12,5", 12.5)])
        self.assertEqual(amounts.figures("€5,000 and 1.5 and 12.34"), [("5,000", None), ("1.5", None), ("12.34", None)], "never taken for five thousand")
        self.writes(KRONE)
        self.assertEqual(amounts.figures(f"kr12{NB}345 or kr 12\u202f345,50"), [(f"12{NB}345", 12345.0), ("12\u202f345,50", 12345.5)])

    def test_a_caption_a_model_worded(self):
        hub = make_hub(ledger(people(12, dollars=1234.5) + people(5, "s", town="Southport", dollars=100)))
        runner = execute.Runner(hub.data, hub.pack, dict(OWNER))
        spec = reader.read("revenue by town in 2025", hub._reader_context(hub.data, TODAY)).spec
        ctx = hub._reader_context(hub.data, TODAY)
        answer = execute.run(spec, runner, ctx.anchor, ctx.first)
        good = {STANDARD: "Northtown had the most revenue, $14,814 of $15,314.", EURO: "Northtown had the most revenue, €14.814 of €15.314.",
                KRONE: f"Northtown had the most revenue, kr14{NB}814 of kr15{NB}314.", FRANC: f"Northtown had the most revenue, CHF 14{Q}814 of CHF 15{Q}314."}
        for how, text in good.items():
            self.writes(how)
            with self.subTest(how=how):
                self.assertEqual(caption.check(text, answer, hub.pack), "")
                self.assertIn(re.search(r"14.?814", text)[0], caption.template(answer, hub.pack))
                self.assertIn("is not in the facts", caption.check(text.replace("814", "815"), answer, hub.pack))
        self.writes(EURO)
        self.assertIn("the figure 14,814", caption.check("Northtown had the most revenue, €14,814.", answer, hub.pack), "€14,814 is under fifteen euros here")
        self.assertIn("the sign $", caption.check("Northtown had the most revenue, $14.814.", answer, hub.pack), "and never another currency")

    def test_the_older_caption_check_too(self):
        result = {"rows": [["2025", "Northtown", 12345.5, 10, 12345.5]], "totals": {"value": 12345.5}, "periods": ["2025"], "groups": ["Northtown"]}
        spec = {"title": "Revenue by town, 2025"}
        self.assertTrue(numbers_ok("Northtown brought in $12,345.50 in 2025.", spec, result))
        self.assertFalse(numbers_ok("Northtown brought in $12,346.50 in 2025.", spec, result))
        self.writes(EURO)
        self.assertTrue(numbers_ok("Northtown brought in €12.345,50 in 2025.", spec, result))
        for text in ("Northtown brought in €12.346,50 in 2025.", "Northtown brought in $12,345.50 in 2025.", "Northtown brought in €12,345.50 in 2025."):
            self.assertFalse(numbers_ok(text, spec, result), text)


if __name__ == "__main__":
    unittest.main()
