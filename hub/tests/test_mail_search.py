"""The mail archive: finding, counting and the owner's writing (mail/search.py, stats.py, style.py)."""
import contextlib
import datetime as dt
import shutil
import statistics
import tempfile
import time
import unittest
from pathlib import Path

import _env
import mail_fixture as F
from zorderz_hub.mail import db, ingest, people, search, stats, style


def setUpModule():
    global M
    M = F.made()


def find(q, **kw):
    t, m, f = search.parse_query(q)
    with M.con() as c:
        return search.run(c, t, m, f, **kw)


def total(q):
    """How many messages (not conversations)."""
    return find(q, collapse=False)["total"]


def subjects(r):
    return [h["subject"] for h in r["hits"]]


class SearchTest(unittest.TestCase):
    def test_words_rank_and_conversations_collapse(self):
        r = find("foldaway")
        self.assertEqual((r["total"], r["matched"]), (1, "all"))             # one conversation; spam, draft, chat out
        self.assertEqual(r["hits"][0]["matches_in_thread"], 3)
        self.assertEqual(total("foldaway"), 3)
        self.assertEqual(find("foldaway in:anywhere")["total"], 4)
        self.assertEqual(subjects(find("foldaway in:spam")), ["You won the foldaway lottery"])
        self.assertEqual(subjects(find("foldaway in:trash")), ["You won the foldaway lottery"])
        self.assertEqual(subjects(find("foldaway in:drafts")), ["Follow up"])
        self.assertEqual(subjects(find("foldaway in:chat")), ["Chat with Jordan"])

    def test_every_word_first_then_any(self):
        r = find("quote desk banana")
        self.assertEqual((r["matched"], r["hits"][0]["subject"]), ("any", "Desk quote"))
        self.assertEqual(find("freight prepaid")["matched"], "all")
        self.assertEqual(find("zzzznothing")["total"], 0)

    def test_word_endings_and_accents(self):
        self.assertEqual({h["subject"] for h in find("measurement")["hits"]},        # "measurements", "to measure"
                         {"Corner measurements", "Re: Desk quote"})
        self.assertEqual({h["subject"] for h in find("cafe")["hits"]}, {"Lamp remote – café corner",
                                                                       "Corner measurements"})

    def test_phrase_and_minus(self):
        self.assertEqual(find('"phone you Thursday"')["total"], 2)
        self.assertEqual(find('"you phone"')["total"], 0)
        self.assertEqual(total("shelf -spare"), total("shelf"))
        self.assertEqual(total("lamp -bracket"), total("lamp") - 1)

    def test_inside_attachments(self):
        hit = find('"door code"')["hits"][0]
        self.assertEqual((hit["subject"], hit["where"], hit["attachment"]["filename"]),
                         ("Fwd: Finish spec", "attachment", "Delivery checklist.docx"))
        self.assertIn(search.MARK_A + "door code" + search.MARK_B, hit["snippet"])
        for word, name in (("crates", "notes.txt"), ("varnish", "attached message.eml"), ("IMG_0002", "photos.zip")):
            self.assertEqual(find(word)["hits"][0]["attachment"]["filename"], name)

    def test_filters(self):
        self.assertEqual(subjects(find("from:casey has:attachment")),
                         ["Order confirmation 1111", "New shipping terms and 2019 price list"])
        self.assertEqual(subjects(find("file:xlsx")), ["Order confirmation 1111"])
        self.assertEqual(find("file:logo")["total"], 0)                      # the inline logo isn't an attachment
        for q, n in (("to:jordan", 4), ("with:jordan", 5), ("from:supply.example", 3), ("subject:schedule", 2),
                     ("kind:internal", 5), ("kind:automated", 3), ("label:important", 1), ("in:inbox", 12),
                     ("in:sent", M.facts["sent"])):
            self.assertEqual(total(q), n, q)
        self.assertEqual(total("in:sent") + total("in:received"), total(""))

    def test_dates(self):
        for q, n in (("year:2018", 4), ("after:2021", 2), ("before:2018-05-02", 2), ("on:2019-03-04", 2),
                     ("after:2019-06 before:2019-07", 3)):
            self.assertEqual(total(q), n, q)
        self.assertEqual(total("year:2019 year:nonsense after:13/45"), total("year:2019"))
        newest = find("with:riley", sort="newest", collapse=False)["hits"]
        self.assertEqual([h["ts"] for h in newest], sorted((h["ts"] for h in newest), reverse=True))
        worded = find("desk", sort="oldest", collapse=False)["hits"]
        self.assertEqual([h["ts"] for h in worded], sorted(h["ts"] for h in worded))
        self.assertEqual([search.day(x) for x in ("2019", "2019-02", "2019/02/03", "2019-13", "1890", "soon", None)],
                         [dt.date(2019, 1, 1), dt.date(2019, 2, 1), dt.date(2019, 2, 3), None, None, None, None])
        self.assertEqual([search.day(x, end=True) for x in ("2019", "2019-12", "2019-12-31")], [dt.date(2020, 1, 1)] * 3)

    def test_nothing_typed_is_grammar(self):
        for q in ('") OR 1=1 --', "NEAR(desk quote)", "desk*", 'subject:"', "a AND OR NOT b", "col:umn : x",
                  "'; DROP TABLE messages; --", '"unclosed', "(((", "from:' OR '1'='1", "\x00\x01", "-", "--", '""', "*",
                  "^desk", "{desk}", "desk + quote"):
            self.assertIsInstance(find(q)["total"], int, q)
        with M.con() as c:
            self.assertEqual(c.execute("SELECT COUNT(*) FROM messages").fetchone()[0], M.facts["unique"])
        for q in ("from:%", "from:_iley", "file:%", "label:%", "subject:%"):      # LIKE's wildcards are letters here
            self.assertEqual(total(q), 0, q)
        self.assertEqual(total("from:riley"), 3)

    def test_typed_marks_are_letters(self):
        d = Path(tempfile.mkdtemp(prefix="mail-marks-", dir=_env.BASE)) / "mail.sqlite"
        shutil.copy(M.db, d)
        with contextlib.closing(db.connect(d, write=True)) as c:
            c.execute("UPDATE messages SET subject = '100% oak_board \\ back', from_name = 'Riley_Z 50%' "
                      "WHERE msgid = 'm1@home.example'")
            c.execute("UPDATE attachments SET filename = 'price_list 100%.pdf' WHERE filename LIKE '%.pdf'")
            c.execute("UPDATE people SET name = 'Riley_Z 50%', label = 'A_B 9%' WHERE addr = ?", (F.RILEY,))
            c.execute("UPDATE people SET name = 'Élodie Ünal' WHERE addr = ?", (F.ROBIN,))
            c.commit()
        with contextlib.closing(db.connect(d)) as c:
            def n(q):
                t, m, f = search.parse_query(q)
                return search.run(c, t, m, f, collapse=False)["total"]
            # a typed % or _ finds the mail that has that very mark, and only that mail
            for q, want in (("subject:100%", 1), ("subject:oak_board", 1), ("subject:oakxboard", 0),
                            ("subject:oak%board", 0), ('subject:"board \\ back"', 1), ("subject:10_%", 0),
                            ("file:price_list", 1), ("file:100%", 1), ("file:price%pdf", 0), ("file:pricexlist", 0),
                            ("from:riley_z", 3), ("from:50%", 3), ("from:riley%z", 0), ("from:a_b", 3), ("from:9%", 3),
                            ("from:axb", 0)):
                self.assertEqual(n(q), want, q)
            self.assertEqual([people.listing(c, q=q)["total"] for q in ("riley_z", "riley%z", "9%")], [1, 0, 1])
            # a capital that is not A to Z is found however it is typed
            self.assertEqual([n("from:élodie"), n("from:ÜNAL"), people.listing(c, q="élodie")["total"]], [2, 2, 1])
            # a quote inside a word is part of the word: it never ends the string and lets OR in
            self.assertEqual(n('zzzznothing"OR"desk'), 0)
            self.assertEqual(n('zzzznothing" OR "desk'), n("zzzznothing desk"))
            self.assertEqual(search.match_expr(['a"b', 'c d']), '"a""b" AND "c d"')
            self.assertEqual(search.match_expr(["x\x00y"], ['m"\x1f']), '("x y") NOT "m"" "')
            # a NUL, a pile of minus words: an answer, not an error
            self.assertEqual(n("desk\x00"), n("desk"))
            self.assertIsInstance(n("desk " + " ".join(f"-w{i}" for i in range(300))), int)
            self.assertIsInstance(n(" ".join(f"w{i}" for i in range(300))), int)
            self.assertEqual(search.match_expr(["desk"], [f"w{i}" for i in range(300)]).count("NOT"), search.MAX_MINUS)

    def test_paging(self):
        a = find("with:riley", collapse=False, limit=5)
        b = find("with:riley", collapse=False, limit=5, offset=5)
        self.assertEqual((a["total"], len(a["hits"])), (12, 5))
        self.assertFalse({h["id"] for h in a["hits"]} & {h["id"] for h in b["hits"]})


class StatsTest(unittest.TestCase):
    def test_volume_adds_up(self):
        with M.con() as c:
            n = stats.count(c)
            v = stats.volume(c, "year", "direction")
            self.assertEqual([r[0] for r in v["rows"]], ["2018", "2019", "2020", "2021"])
            self.assertEqual((sum(r[3] for r in v["rows"]), sum(r[1] for r in v["rows"])), (n, M.facts["sent"]))
            k = stats.volume(c, "year", "kind")
            self.assertEqual(sum(r[-1] for r in k["rows"]), n)
            self.assertEqual(sum(r[k["columns"].index("automated")] for r in k["rows"]), 3)
            months = stats.volume(c, "month", None)
            self.assertEqual(sum(r[1] for r in months["rows"]), n)
            self.assertIn(["2019-03", 4], months["rows"])
            _, _, f = search.parse_query("with:riley year:2019")
            self.assertEqual(stats.volume(c, "year", None, f)["rows"], [["2019", stats.count(c, f)]])

    def test_top_people(self):
        with M.con() as c:
            t = stats.top_people(c)
            both = stats.top_people(c, kind=["internal", "automated"])
            short = stats.top_people(c, limit=2)
        self.assertEqual(t["rows"][0], ["Riley Example", F.RILEY, "other", 3, 9, 12, "2018-05-01", "2020-06-17"])
        self.assertNotIn(F.OWNER, [r[1] for r in t["rows"]])
        self.assertEqual((both["title"], {r[2] for r in both["rows"]}),
                         ("Who the mail was with: automatic senders and coworkers", {"internal", "automated"}))
        self.assertEqual((len(short["rows"]), short["notes"]), (2, ["6 people in all; the top 2 shown."]))

    def test_reply_times(self):
        hours = [(11 * 60 + 30 - (9 * 60 + 12)) / 60, 0.75, 2.0, 0.5, 3.0]    # m2, m4, m6, m9, m17 after what they answer
        with M.con() as c:
            rows = {r[0]: r for r in stats.reply_times(c)["rows"]}
        self.assertEqual(rows["2019"][1:3], [3, round(statistics.median(hours[:3]), 1)])
        self.assertEqual(rows["2020"][1:3], [2, round(statistics.median(hours[3:]), 1)])

    def test_hours_and_days(self):
        with M.con() as c:
            h = {r[0]: r[1] for r in stats.hours(c)["rows"]}
            d = {r[0]: r[1] for r in stats.weekdays(c)["rows"]}
            days = [dt.date.fromisoformat(r[0][:10]).strftime("%A") for r in c.execute(
                "SELECT date_local FROM messages WHERE direction = 'sent' AND junk = 0 AND draft = 0 AND chat = 0")]
        self.assertEqual((sum(h.values()), h["16:00"]), (M.facts["sent"], 12))
        self.assertEqual(d, {day: days.count(day) for day in stats.WEEKDAYS})     # as Python's calendar has them

    def test_first_and_last(self):
        with M.con() as c:
            _, _, f = search.parse_query("from:robin")
            s = stats.span(c, f)
            self.assertIsNone(stats.span(c, f, ["zzzznothing"]))
        self.assertEqual((s["count"], s["first"]["subject"], s["last"]["subject"]),
                         (2, "Old note", "Lamp remote – café corner"))


class StyleTest(unittest.TestCase):
    def test_phrases_are_the_owners_own(self):
        by = {p["phrase"]: p for p in M.style["phrases"]}
        said = "Please write back if anything here is unclear."
        with M.con() as c:
            own = c.execute("SELECT COUNT(*) FROM messages WHERE direction = 'sent' AND junk = 0 AND draft = 0 "
                            "AND own LIKE ?", (f"%{said}%",)).fetchone()[0]
            anywhere = c.execute("SELECT COUNT(*) FROM messages WHERE body LIKE ?", (f"%{said}%",)).fetchone()[0]
        # two replies quote that sentence back: neither is counted
        self.assertEqual((own, anywhere), (16, 18))
        self.assertEqual(by["please write back if anything here is unclear"]["messages"], own)
        self.assertEqual((by["i'll phone you"]["messages"], by["i'll phone you"]["years"]), (8, ["2019", "2021"]))
        self.assertEqual(len(by["i'll phone you"]["examples"]), 3)
        for p in by:
            self.assertNotIn("example co", p)                                # the signature is not a phrase
            self.assertNotIn("alex sample", p)
        self.assertEqual(M.style["messages"], M.facts["sent"])               # every sent message with words of its own

    def test_greetings_and_sign_offs(self):
        self.assertEqual({x["text"]: x["messages"] for x in M.style["greetings"]}, {"hi {name},": 19, "hello {name},": 2})
        self.assertEqual({x["text"]: x["messages"] for x in M.style["sign_offs"]}, {"thanks,": 17, "best,": 4})
        self.assertEqual(M.style["signatures"][0]["text"], "Alex\nAlex Sample\nExample Co\n555-0100")

    def test_habits(self):
        h = M.style["habits"]
        self.assertEqual((h["replies"], h["replies"] + h["new_threads"]), (5, M.style["messages"]))
        self.assertEqual(sum(h["by_hour"]), M.style["messages"])
        self.assertEqual(h["by_year"], [[2018, 3], [2019, 9], [2020, 7], [2021, 2]])

    def test_it_is_kept_until_other_mail_was_sent(self):
        d = Path(tempfile.mkdtemp(prefix="mail-style-", dir=_env.BASE)) / "mail.sqlite"
        shutil.copy(M.db, d)

        def kept():
            with contextlib.closing(db.connect(d)) as c:
                return style.load(c)
        self.assertEqual(kept(), M.style)
        ingest.finalize(d, {})
        self.assertEqual(kept(), M.style)                                    # nothing changed
        with contextlib.closing(db.connect(d, write=True)) as c:
            c.execute("UPDATE messages SET lab_sent = 1 WHERE msgid = 'm1@home.example'")
            c.commit()
        ingest.finalize(d, {})
        self.assertIsNone(kept())                                            # one more is the owner's: count again

    def test_a_number_ends_a_phrase_and_a_link_leaves_its_sentence_out(self):
        self.assertEqual(style._chunks(["We ship on Monday the 12x24 boards for you. (It's all in the van.) See you there",
                                        "See http://shop.example/a.b for the rest.", "Write to alex@shop.example for more.",
                                        "Look at www.shop.example for the list. One two; three four five", "", "so"]),
                         [["we", "ship", "on", "monday", "the"], ["boards", "for", "you"], ["it's", "all", "in", "the", "van"],
                          ["see", "you", "there"],
                          ["three", "four", "five"]])
        t = time.process_time()
        style._chunks(["a" * 60_000 + " " + "=" * 60_000])                   # one word without an end: one pass
        self.assertLess(time.process_time() - t, 10)

    def test_the_parts_of_a_message(self):
        def parts(text, sig=()):
            g, body, s, tail = style._split(text, set(sig))
            return g, [x for x in body if x.strip()], s, tail
        self.assertEqual(parts("Hi Riley,\n\nAll set for Monday.\n\nThanks,\nAlex\n\nAlex Sample\nExample Co"),
                         ("hi {name},", ["All set for Monday."], "thanks,", "Alex\nAlex Sample\nExample Co"))
        g, _, s, sig = parts("Thanks for the quick reply on the board order, that helps a lot.\nSee you then")
        self.assertEqual((g, s, sig), (None, None, ""))
        self.assertEqual(parts("Riley,\nok\nAlex Sample\nExample Co", ["alex sample", "example co"]),
                         ("{name},", ["ok"], None, "Alex Sample\nExample Co"))
        self.assertEqual([style._greeting(x) for x in ("Zoë,", "maybe,", "Dear all!", "Hi", "Hi there you old friend of mine,")],
                         ["{name},", None, "dear {name}!", "hi", None])


if __name__ == "__main__":
    unittest.main()
