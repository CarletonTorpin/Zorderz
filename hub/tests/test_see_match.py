"""The product look's second opinion (see_match.py): the photo put upright and compared with the business's own labelled photos, a
second look where the two readers differ, and the two weighed. Without it the look is what it was, word for word."""
import base64
import copy
import json
import subprocess
import time
import unittest
from unittest import mock

import numpy as np

import _env  # noqa: F401
import _match_fakes as F
from _match_fakes import COLUMNS, DIM, KINDS, MADE, PIECE_URL, TURNED, Matched, Tool, answer, ident, looks, small_copy
from _see_fakes import JPEG, NOWHERE, Clock, Helper, SeeLM, copy_of, form, req, url
from zorderz_hub import llm, photo_look, reading, see, see_match, see_warm

PLANTER = {"main_kind": "planter", "kinds_seen": ["planter"], "count": 2, "state": "painted", "made_of": "none"}
BENCH = {"main_kind": "bench", "kinds_seen": ["bench"], "count": 1, "state": "bare", "made_of": "wood"}
NONE = {"main_kind": "none", "kinds_seen": [], "count": 0, "state": "none", "made_of": "none"}


def texts(call):
    return [x["text"] if x["type"] == "text" else x["image_url"]["url"] for x in call["user"]]


class Reads(Matched):
    def ask(self, *replies, tool=None, helper=None, seconds=18, lm=None, **settings):
        """One read of a photo the first form places nowhere, the product look answered with `replies`."""
        self.lm = lm or SeeLM(NOWHERE, *replies)
        self.r = self.reader(self.lm, helper, tool, **settings)
        return self.r.read(req(kinds=["product"], seconds=seconds))

    def base(self, sharp=False):
        return self.its_look().ver(768, sharp, "a planter company")

    def tag(self):
        return self.base() + "+" + self.matcher().ver()


class NumbersTest(Reads):
    """The picture tool's answer: read as it is, or not at all."""

    def test_read_as_it_is(self):
        x = np.random.default_rng(1).normal(size=(22, DIM)).astype(np.float32)
        t = Tool(x)
        version, got, grey, ways, jpeg = self.matcher(t).prints(b"photo", 5)
        self.assertEqual((version, grey, jpeg, ways.shape), ((22, DIM, 2), None, None, (4, DIM)))
        self.assertTrue(np.array_equal(got, x) and np.array_equal(ways[0], x[0]))
        self.assertEqual(t.calls, [{"args": [], "input": b"photo", "timeout": 5}])             # on its standard input, never a file

    def test_one_row_a_photo(self):
        x = np.random.default_rng(2).normal(size=(22, DIM)).astype(np.float32)
        n = x / np.linalg.norm(x, axis=1, keepdims=True)
        got = see_match.photo_numbers(x)
        for part, want in zip(np.split(got, 4), (n[0], n[1:10].mean(0), n[10:22].mean(0), n.max(0))):
            self.assertTrue(np.allclose(part, want, atol=1e-6))

    def test_anything_else_is_no_answer(self):
        x = looks("planter")
        bad, empty = x.copy(), x.copy()
        bad[3, 7], empty[5] = np.nan, 0
        for why, tool in (("failed", {"out": answer(x, views=21)}), ("failed", {"out": answer(x, dim=32)}),
                          ("failed", {"out": answer(x, revision="2")}), ("failed", {"out": answer(x, None, None)[:-4]}),
                          ("failed", {"out": answer(bad)}), ("failed", {"out": answer(empty)}), ("failed", {"out": b""}),
                          ("failed", {"out": b"no\n"}), ("failed", {"out": b"[1]\n"}), ("failed", {"out": b'{"ok": false}\n'}),
                          ("picture", {"out": b'{"ok": false, "why": "picture"}\n'}), ("reader", {"out": b'{"ok": false, "why": "reader"}\n'}),
                          ("time", {"fails": subprocess.TimeoutExpired("see-prints", 3)}), ("tool", {"fails": FileNotFoundError("gone")})):
            with self.assertRaises(ValueError) as e:
                self.matcher(Tool(x, **tool)).prints(b"photo", 3)
            self.assertEqual(str(e.exception), why, tool)

    def test_another_version_of_the_tool_is_never_compared(self):
        for out in (answer(looks("bench", 40), revision=3), answer(np.ones((22, 256), np.float32))):
            self.assertRaises(ValueError, self.matcher(Tool(out=out)).match, b"photo", 5)
            got = self.ask(PLANTER, tool=Tool(out=out))
            self.assertEqual((got["product"], got["product_ver"]), (PLANTER, self.base()))

    def test_the_grey_picture_must_be_whole(self):
        grey = np.arange(24, dtype=np.uint8).reshape(4, 6)
        x = looks("planter", 40)
        whole = answer(x, grey)
        for out, ok in ((whole, True), (whole[:-1], False), (whole + b"z", False), (answer(x, grey, grey=[6, 1025]), False),
                        (answer(x, grey, grey=[6.0, 4]), False), (answer(x, grey, grey="no"), False), (answer(x, grey, jpeg="1"), False)):
            got = self.matcher(Tool(out=out)).match(b"photo", 5)
            self.assertEqual((got.grey is not None, got.rank[0]), (ok, "planter"), out[:80])       # the match itself does not need it


class UprightTest(Reads):
    """A photo that came sideways or upside down is put upright before anything looks at it."""

    def test_which_way_up(self):
        for t in range(4):
            tool = Tool(looks("planter", 40), needs=t)
            got = self.matcher(tool).match(b"photo", 5)
            self.assertEqual((got.turn, got.image), (t, TURNED if t else None))
            self.assertEqual([c["args"] for c in tool.calls], [[]] + ([["--turn", str(t)]] if t else []))
            self.assertEqual({c["input"] for c in tool.calls}, {b"photo"})                       # the photo as it came, both times

    def test_the_four_positions_say_it_together(self):
        got = self.matcher().learned()
        rng = np.random.default_rng(4)
        for _ in range(200):
            w = np.abs(rng.normal(size=(4, DIM))).astype(np.float32)
            v = w / np.linalg.norm(w, axis=1, keepdims=True)
            needs = [sum(v[k, 122 + (t - k) % 4] for k in range(4)) / 4 for t in range(4)]
            t = int(np.argmax(needs))
            self.assertEqual(got.turn(w * 7), t if needs[t] - needs[0] >= 0.3 else 0)

    def test_not_sure_is_upright(self):
        self.learned(up_least=[0, 9, 0.1, 9])
        self.assertEqual([self.matcher(Tool(looks("planter", 40), needs=t)).match(b"photo", 5).turn for t in range(4)], [0, 0, 2, 0])
        for out in (answer(looks("planter", 40), None, None), answer(looks("planter", 40), None, 2)[:-4],
                    answer(looks("planter", 40), None, 2, turns=2)):                               # or not told
            got = self.matcher(Tool(out=out)).match(b"photo", 5)
            self.assertEqual((got.turn, got.image), (0, None))

    def test_what_counts_is_the_upright_photo_and_the_model_sees_it_too(self):
        """Upside down it looks like a bench; upright it is a planter."""
        got = self.ask(PLANTER, tool=Tool(looks("bench", 40), needs=2, upright=looks("planter", 40)))
        self.assertEqual((got["product"], got["product_ver"]), (PLANTER, self.tag() + "+u2"))
        self.assertEqual(len(self.lm.calls), 2)                                                 # they agree: no second look
        self.assertEqual(texts(self.lm.calls[1])[-1], url(copy_of(TURNED, 768)))

    def test_when_it_cannot_be_put_upright_it_is_read_without_the_match(self):
        x = looks("bench", 40)
        for again in (subprocess.TimeoutExpired("see-prints", 3), OSError("no"), b"no", answer(x, None, None), answer(x, None, None, b"no photo")):
            got = self.ask(PLANTER, tool=Tool(x, needs=2, again=again))
            self.assertEqual((got["product"], got["product_ver"], len(self.lm.calls)), (PLANTER, self.base(), 2), again)
            self.assertEqual(texts(self.lm.calls[1])[-1], url(copy_of(JPEG, 768)))


class OrderTest(Matched):
    """Which kind the business's own photos put first, and which of them the model may be shown."""

    def match(self, x, **kw):
        return self.matcher(Tool(x)).match(b"photo", 5, **kw)

    def test_the_kinds_in_order(self):
        for k in COLUMNS:
            got = self.match(looks(k, 40))
            self.assertEqual((got.rank[0], sorted(got.rank), len(got.scores)), (k, sorted(COLUMNS), 6))

    def test_worked_out_by_hand(self):
        got = self.matcher().learned()
        rng = np.random.default_rng(3)
        for _ in range(60):
            like, scores, may = rng.uniform(-1, 1, len(MADE)), rng.normal(size=6), rng.random(len(MADE)) < 0.7
            by = {}
            for i in np.flatnonzero(may):
                k = F.column(MADE[i][0])
                by[k] = max(by.get(k, -9), float(like[i]) + float(scores[COLUMNS.index(k)]))
            self.assertEqual(got.order(scores, like, may), sorted(by, key=lambda k: -by[k]))
            two = list(rng.permutation(COLUMNS)[:2])
            own = [sorted((float(like[i]), int(i)) for i in np.flatnonzero(may) if MADE[i][0] == k)[-3:] for k in two]
            self.assertEqual(got.two(like, may, two), [i for _v, i in sorted(own[0] + own[1])])

    def test_none_of_its_own_place_when_the_businesss_own_are_tried(self):
        two = self.match(looks("planter", 0)).second("bench", self.its_look())                     # photo 0 itself is a planter, place 0
        self.assertEqual(len(two[1]), 6)
        two = self.match(looks("planter", 0), leave=0).second("bench", self.its_look())
        self.assertEqual(len(two[1]), 4)                                                        # two places left for each of the two
        self.assertNotIn(small_copy(0), [base64.b64decode(u.split(",")[1]) for _w, u in two[1]])

    def test_between_which_two(self):
        look, got = self.its_look(), self.match(looks("fence", 40))
        for said in ("fence", "tall_fence"):                                                      # one that is compared as it is the same
            self.assertIsNone(got.second(said, look))
        self.assertEqual(got.second("arbor", look)[0], ["arbor", "fence"])
        second = [k for k in got.rank if k != "other"][1]
        self.assertEqual([got.second(said, look)[0] for said in ("not_sure", "other")], [[second, "fence"]] * 2)
        got = self.match(looks("other", 40))                                                    # a catch-all is no kind to choose
        self.assertEqual(got.rank[0], "other")
        self.assertNotIn("other", got.second("not_sure", look)[0] + got.second("fence", look)[0])

    def test_a_kind_without_photos_is_the_models_to_say(self):
        got = self.match(looks("fence", 40))
        self.assertIsNone(got.second("shed", self.its_look()))
        shed = dict(PLANTER, main_kind="shed", kinds_seen=["shed"])
        self.assertIs(see_match.settle(shed, [9.0] * 6, got.learned, self.its_look()), shed)

    def test_the_words(self):
        look = self.its_look()
        self.assertEqual(see_match.example_words("bench", "state=bare;made_of=wood", look),
                         "main_kind = bench, state = bare, made_of = wood. It shows bench (a long seat for two or three); state: the bare wood or metal shows.")
        self.assertEqual(see_match.example_words("none", "", look), "main_kind = none. It shows none (none of these can be seen).")
        self.assertEqual(see_match.example_words("arbor", "state=gone;colour=red", look), "main_kind = arbor. It shows arbor (an arch to walk through).")

    def test_the_photos_and_the_file_may_change_under_a_read(self):
        """Learned again while a photo is read: its examples are those of what it was compared with, or none."""
        got = self.match(looks("planter", 40))
        F.learn_by_hand(self.folder, self.its_look(), made=list(reversed(MADE)))
        for _words, u in got.second("bench", self.its_look())[1]:
            n = int(base64.b64decode(u.split(",")[1]).split()[-1])
            self.assertIn(MADE[n][0], ("planter", "bench"))


class SettleTest(Matched):
    """The model's word and the numbers together: the word stands unless the numbers speak clearly for another kind."""

    def settle(self, said, parts=None, **scores):
        return see_match.settle(said, [float(scores.get(k, -1.0)) for k in COLUMNS], self.matcher().learned(), self.its_look(), parts)

    def test_the_models_word_stands(self):
        for scores in ({}, {"planter": 0.4}, {"bench": -1 + see_match.SAY - 0.01}, {"planter": 0.2, "none": 0.2 + see_match.SAY - 0.01}):
            self.assertIs(self.settle(PLANTER, **scores), PLANTER)

    def test_a_catch_all_weighs_little(self):
        other = dict(PLANTER, main_kind="other", kinds_seen=["other"])
        self.assertIs(self.settle(other, planter=-1 + see_match.SAY_CATCH_ALL - 0.01), other)      # nothing else fits it
        self.assertEqual(self.settle(other, planter=-1 + see_match.SAY_CATCH_ALL + 0.01)["main_kind"], "planter")

    def test_clearly_another_kind(self):
        was = copy.deepcopy(PLANTER)
        out = self.settle(PLANTER, bench=see_match.SAY - 1 + 0.01)
        self.assertEqual(out, dict(PLANTER, main_kind="bench", kinds_seen=["bench", "planter"]))
        self.assertEqual(PLANTER, was)                                                            # the model's own answer is not written over

    def test_clearly_none(self):
        self.assertEqual(self.settle(PLANTER, none=see_match.SAY), NONE)

    def test_one_the_model_did_not_see_or_was_not_sure_of(self):
        want = {"main_kind": "arbor", "kinds_seen": ["arbor"], "count": 1, "state": "not_sure", "made_of": "none"}
        self.assertEqual(self.settle(NONE, arbor=see_match.SAY), want)                            # made_of hangs on a state nobody knows
        self.assertEqual(self.settle(dict(NONE, main_kind="not_sure"), arbor=-0.5), want)         # its "not sure" weighs nothing

    def test_without_photos_of_none_only_a_clear_word_makes_a_kind_of_not_sure(self):
        F.learn_by_hand(self.folder, self.its_look(), [x for x in MADE if x[0] != "none"], columns=COLUMNS[:5])
        got, unsure = self.matcher().learned(), dict(NONE, main_kind="not_sure")
        self.assertEqual(got.columns, COLUMNS[:5])
        self.assertIs(see_match.settle(unsure, [-0.1] * 5, got, self.its_look()), unsure)
        self.assertEqual(see_match.settle(unsure, [-0.1, 0.1, -1, -1, -1], got, self.its_look())["main_kind"], "bench")
        self.assertIs(see_match.settle(NONE, [2.0] * 5, got, self.its_look()), NONE)

    def test_shape_and_parts(self):
        """They choose among the kinds that have them, and only once one of those is what comes out."""
        fits = {"planter": -1.0, "fence": -0.1}
        self.assertEqual(self.settle(PLANTER, fits, planter=0.0, fence=0.4)["main_kind"], "fence")     # 1.2 - 1.0 against 0.4 - 0.1
        self.assertIs(self.settle(PLANTER, fits, planter=0.0, fence=0.2), PLANTER)
        self.assertIs(self.settle(PLANTER, None, planter=0.0, fence=0.4), PLANTER)
        arbor = dict(PLANTER, main_kind="arbor")
        self.assertIs(self.settle(arbor, fits, fence=0.1), arbor)
        self.assertEqual(self.settle(PLANTER, fits, none=see_match.SAY)["main_kind"], "none")

    def test_a_name_of_its_own_stays(self):
        tall = dict(PLANTER, main_kind="tall_fence")
        self.assertIs(self.settle(tall, fence=0.5), tall)

    def test_whatever_comes_out_is_on_the_form(self):
        rng, look, got = np.random.default_rng(5), self.its_look(), self.matcher().learned()
        for kind in [k["key"] for k in look.kinds] + ["none", "not_sure"]:
            for _ in range(20):
                said = look.check({"main_kind": kind, "kinds_seen": [str(k) for k in rng.permutation(KINDS[:6])[:int(rng.integers(0, 7))]],
                                   "count": int(rng.integers(0, 21)), "state": str(rng.choice(["painted", "bare", "not_sure"])),
                                   "made_of": str(rng.choice(["metal", "wood", "none"]))})
                out = see_match.settle(said, list(rng.normal(-0.5, 1.0, 6)), got, look)
                self.assertEqual(look.check(out), out)


class SecondLookTest(Reads):
    """The model is asked as before; where the business's own photos put another kind first it looks once more, at those two."""

    def as_before(self, c, sharp=False):
        look = self.its_look()
        self.assertEqual((c["system"], c["schema"]), (look.system("a planter company"), look.schema()))
        self.assertLessEqual(c["timeout"], see.LOOK_HOLD)
        if not sharp:
            self.assertEqual(texts(c), [look.form(), url(copy_of(JPEG, 768))])

    def test_they_agree(self):
        got = self.ask(BENCH)
        self.assertEqual((len(self.lm.calls), got["product"], got["product_why"], got["product_ver"]), (2, BENCH, "read", self.tag()))
        self.as_before(self.lm.calls[1])
        self.assertEqual([c["input"] for c in self.tool.calls], [JPEG])                          # the photo itself, once

    def test_they_differ(self):
        got = self.ask(PLANTER, BENCH)
        self.assertEqual((len(self.lm.calls), got["product"], got["product_ver"]), (3, BENCH, self.tag()))
        first, second = self.lm.calls[1:]
        self.as_before(first)
        want = copy.deepcopy(first["schema"])
        want["schema"]["properties"]["main_kind"]["enum"] = ["planter", "bench"]
        self.assertEqual(second["schema"], want)
        self.assertEqual((second["system"], second["sampling"], second["turn_held"]), (first["system"], first["sampling"], True))
        shown = self.shown(second)
        self.assertEqual(sorted(MADE[n][0] for n in shown), ["bench"] * 3 + ["planter"] * 3)
        self.assertEqual(MADE[shown[-1]][0], "bench")                                            # the most alike last
        said, look = texts(second), self.its_look()
        self.assertTrue(said[0].startswith("6 example photos come first"))
        self.assertIn("It shows one of two things: planter (a box with a plant in it), or bench (a long seat for two or three).", said[0])
        for i, n in enumerate(shown):
            self.assertEqual(said[1 + 2 * i], "Example %d: %s" % (i + 1, see_match.example_words(MADE[n][0], MADE[n][1], look)))
        self.assertEqual(said[-2:], [look.form() + photo_look.PHOTO_LAST, url(copy_of(JPEG, 768))])

    def test_the_first_answer_confirmed_stays_as_it_was(self):
        got = self.ask(PLANTER, dict(PLANTER, count=7, state="bare"))
        self.assertEqual((len(self.lm.calls), got["product"]), (3, PLANTER))
        tall = dict(PLANTER, main_kind="tall_fence", kinds_seen=["tall_fence"])                      # and a name of its own is kept
        got = self.ask(tall, dict(PLANTER, main_kind="fence"))
        self.assertEqual((len(self.lm.calls), got["product"]), (3, tall))

    def test_not_sure_the_first_time_or_only_a_catch_all(self):
        for word in ("not_sure", "other"):
            got = self.ask(dict(PLANTER, main_kind=word), BENCH)
            two = self.lm.calls[2]["schema"]["schema"]["properties"]["main_kind"]["enum"]
            self.assertEqual((two[1], len(set(two)), "other" in two, got["product"]), ("bench", 2, False, BENCH))

    def test_one_that_cannot_be_had(self):
        for bad in (RuntimeError("odd"), "not the form", dict(BENCH, main_kind="arbor"), {"form": BENCH, "_finish": "length"}):
            got = self.ask(PLANTER, bad)
            self.assertEqual((len(self.lm.calls), got["product"], got["product_why"], self.lm.checks), (3, PLANTER, "read", []), bad)
            self.assertTrue(self.r.turns.acquire_exclusive("example-model", 0))                  # let go, whatever happened

    def test_no_photo_of_one_kind_can_be_shown(self):
        for data in (b"", b"GIF89a", b"\xff\xd8\xff" + b"z" * (see_match.COPY_MAX + 1)):
            for n, (k, _a, _p) in enumerate(MADE):
                if k == "planter":
                    (self.photos / (ident(n) + ".jpg")).write_bytes(data)
            got = self.ask(PLANTER, BENCH)
            self.assertEqual((len(self.lm.calls), got["product"], got["product_ver"]), (2, PLANTER, self.tag()))

    def test_one_that_cannot_be_read_is_left_out(self):
        (self.photos / (ident(0) + ".jpg")).write_bytes(b"no")
        got = self.ask(PLANTER, BENCH)
        self.assertEqual((len(self.shown(self.lm.calls[2])), got["product"]), (5, BENCH))

    def test_beside_the_packs_example_photos(self):
        self.examples()
        got = self.ask(PLANTER, BENCH)
        self.assertEqual(got["product_ver"], self.base(True) + "+" + self.matcher().ver())
        self.assertEqual(texts(self.lm.calls[2])[-2], self.its_look().form(True) + photo_look.PHOTO_LAST)     # in the same words

    def test_the_numbers_speak_clearly(self):
        """The model says planter, twice; the photos say bench, very clearly."""
        self.assertEqual(self.ask(PLANTER, PLANTER)["product"], PLANTER)
        self.learned(clearly=1.0)
        got = self.ask(PLANTER, PLANTER)
        self.assertEqual((got["product"]["main_kind"], got["product_ver"]), ("bench", self.tag()))
        self.assertEqual(self.ask(PLANTER, PLANTER, match="off")["product"], PLANTER)                  # never without a match

    def test_a_look_that_fails_gets_no_second(self):
        for bad, why in (("not the form", "form"), (dict(PLANTER, main_kind="shed"), "form"), ({"form": PLANTER, "_finish": "length"}, "form"),
                         (RuntimeError("odd"), "call")):
            got = self.ask(bad, BENCH)
            self.assertEqual((len(self.lm.calls), got["product"], got["product_why"], got["product_ver"]), (2, None, why, self.tag()))


class WithoutTest(Reads):
    """Without the match the look is what it was, word for word, and product_ver says so."""

    def old_way(self, **kw):
        """The model says planter, and the match would put bench first."""
        got = self.ask(PLANTER, BENCH, **kw)
        c, look = self.lm.calls[1], self.its_look()
        self.assertEqual((len(self.lm.calls), got["product"], got["product_why"], got["product_ver"]), (2, PLANTER, "read", self.base()))
        self.assertEqual((texts(c), c["system"], c["schema"]), ([look.form(), url(copy_of(JPEG, 768))], look.system("a planter company"), look.schema()))
        self.assertLessEqual(c["timeout"], see.LOOK_HOLD)
        self.assertEqual(sorted(got), sorted(super().reader(SeeLM(NOWHERE, PLANTER), match="off").read(req(kinds=["product"]))))
        return got

    def state(self):
        return self.matcher().state(self.its_look())

    def test_in_place(self):
        self.assertEqual(self.state(), "ready")
        self.assertEqual(self.ask(PLANTER, BENCH)["product"], BENCH)

    def test_switched_off(self):
        for off in ("off", False):
            self.old_way(match=off)
            self.assertEqual(self.tool.calls, [])
        self.assertEqual(self.ask(PLANTER, BENCH, match="something")["product"], BENCH)              # a setting nobody knows is the default

    def test_nothing_was_learned(self):
        (self.folder / see_match.LEARNED).unlink()
        self.old_way()
        self.assertEqual((self.state(), self.tool.calls), ("none", []))

    def test_a_file_that_is_not_whole(self):
        good = (self.folder / see_match.LEARNED).read_bytes()
        for data in (b"no", good[:-200], good[:300]):
            (self.folder / see_match.LEARNED).write_bytes(data)
            self.old_way()
            self.assertEqual(self.state(), "learned")

    def test_a_file_that_does_not_hold_together(self):
        for bad in ({"up_mean": np.zeros(7)}, {"up_weight": np.zeros((DIM, 3))}, {"up_least": np.zeros(4)}, {"weight": np.zeros((5, 6))},
                    {"bias": np.zeros(5)}, {"bias": np.full(6, np.nan)}, {"z": np.zeros((3, 30))}, {"box_wide": [0, 0.1]}, {"box_off": [0.1]},
                    dict(F.PARTS, parts=["planter", "shed"]), dict(F.PARTS, parts_scale=np.zeros(6)), dict(F.PARTS, parts_weight=np.zeros((7, 3)))):
            F.learn_by_hand(self.folder, self.its_look(), **bad)
            self.assertEqual(self.state(), "learned", list(bad))
        with mock.patch.object(F, "ident", lambda n: "../../outside" if n == 0 else ident(n)):   # a name is a hash, never a path
            F.learn_by_hand(self.folder, self.its_look())
        self.assertEqual(self.state(), "learned")

    def test_never_tried_or_tried_with_other_files(self):
        mark = self.folder / see_match.MARK
        for text in (None, "", "[]", "no", '{"learned": "no"}'):
            mark.unlink() if text is None else mark.write_text(text)
            self.old_way()
            self.assertEqual(self.state(), "check")
        self.matcher().checked()
        self.assertEqual(self.ask(PLANTER, BENCH)["product"], BENCH)
        F.learn_by_hand(self.folder, self.its_look(), clearly=0.2)                                # learned again since, and not tried
        self.old_way()
        self.assertEqual(self.tool.calls, [])

    def test_the_packs_kinds_are_others_now(self):
        for was, now in (("key: arbor,", "key: shed,"), ("key: tall_fence,", "key: high_wall,")):
            (self.pack_dir / "catalog.yml").write_text(self.look.replace(was, now))
            self.old_way()
            self.assertEqual(self.state(), "kinds")
        (self.pack_dir / "catalog.yml").write_text(self.look.replace("  questions:", "    - {key: shed, look: a box in a shed}\n  questions:"))
        self.assertEqual(self.state(), "ready")                                                 # one more: the photos know nothing of it yet

    def test_too_few_copies(self):
        for n in range(2):                                                                      # 17 of 19
            (self.photos / (ident(n) + ".jpg")).unlink()
        self.old_way()
        self.assertEqual(self.state(), "photos")
        for p in self.photos.iterdir():
            p.unlink()
        self.photos.rmdir()
        self.old_way()
        self.assertEqual(self.state(), "photos")

    def test_the_tool_fails(self):
        for kw in ({"fails": subprocess.TimeoutExpired("see-prints", 3)}, {"out": b"no"}, {"fails": OSError("no")}, {"fails": RuntimeError("odd")},
                   {"out": b'{"ok": false, "why": "reader"}\n'}):
            self.old_way(tool=Tool(looks("bench"), **kw))

    def test_the_tool_built_here(self):
        """On a Mac, of this very source; elsewhere there is none, and the settings may name one."""
        m = see_match.Matcher(self.see)
        with mock.patch.object(see_match.sys, "platform", "linux"):
            self.assertEqual((m.tool_state(), m.state(self.its_look())), ("not_available", "tool"))
        with mock.patch.object(see_match.sys, "platform", "darwin"):
            self.assertEqual(m.tool_state(), "missing")
            m.tool().parent.mkdir(parents=True)
            m.tool().write_text("#!/bin/sh\n")
            m.tool().chmod(0o700)
            self.assertEqual(m.tool_state(), "stale")
            m.tool().with_name("see-prints.sha").write_text(see._sha(see_match.TOOL_SOURCE))
            self.assertEqual((m.tool_state(), m.state(self.its_look())), ("ready", "check"))      # it was tried with another tool
            m.checked()
            self.assertEqual(m.state(self.its_look()), "ready")
        self.assertEqual(see_match.Matcher(self.see, "/no/such/program").tool_state(), "missing")
        self.assertEqual(see_match.Matcher(self.see, ["/bin/sh", "tool.py"]).command(), ["/bin/sh", "tool.py"])

    def test_nothing_is_fetched_and_nothing_ships(self):
        """The picture reading comes with the computer, and what is learned is made on it."""
        here = see_match.TOOL_SOURCE.parent
        for f in ("see_match.py", "see_learn.py", "photo_measure.py", "see_prints.swift"):
            text = (here / f).read_text(encoding="utf-8")
            for word in ("urllib", "import requests", "socket", "URLSession", "http://", "import torch", "onnx"):
                self.assertNotIn(word, text, f)
        self.assertEqual([p.name for p in here.parent.rglob("*.npz")], [])

    def test_a_photo_the_first_form_placed_is_never_matched(self):
        r = self.reader(SeeLM(form(), NOWHERE))
        self.assertEqual(r.read(req(kinds=["product"]))["product_why"], "skipped")
        self.assertNotIn("product", r.read(req()))                                              # nor one whose product was not asked
        self.assertEqual(self.tool.calls, [])

    def test_nothing_of_it_leaves_or_is_kept(self):
        before = sorted((str(p), p.stat().st_mtime_ns) for p in self.see.rglob("*"))
        got = self.ask(PLANTER, BENCH)
        self.assertNotIn(ident(3), json.dumps(got))
        self.assertRegex(got["product_ver"], r"^[a-z0-9.+-]{1,64}\Z")
        self.assertEqual(sorted((str(p), p.stat().st_mtime_ns) for p in self.see.rglob("*")), before)


class TimeTest(Reads):
    """The match never takes the time the look needs; the second look has its hold, and is never started late."""

    def test_the_limits(self):
        self.assertGreater(llm.ModelTurns.SHARED_WAIT, see.MATCH_HOLD)                           # whoever waits meanwhile waits longer
        self.assertGreater(see.MATCH_HOLD, see.LOOK_HOLD)

    def timed(self, *seconds, replies=(PLANTER, BENCH), budget=15, tool=None):
        """A model that takes this long over each request, on a clock that moves by itself. (the answer, how long it took)."""
        clock = Clock()

        class Slow(SeeLM):
            def chat_full(m, *a, **kw):
                n = len(m.calls)
                got = super().chat_full(*a, **kw)
                clock.now += min(kw["timeout"], seconds[n] if n < len(seconds) else 0)
                return got
        if tool:
            tool.clock = clock
        with mock.patch.object(see, "time", clock), mock.patch.object(reading, "time", clock), mock.patch.object(see_match, "time", clock):
            r = self.reader(Slow(NOWHERE, *replies), tool=tool)
            r.lm.turns = r.turns
            held, real = [], r.turns.acquire_exclusive
            r.turns.acquire_exclusive = lambda *a: (held.append(1), real(*a))[1]
            out = r.read(req(kinds=["product"], seconds=budget))
        self.lm, self.held = r.lm, len(held)
        self.assertLess(clock.at, budget - see.PROBE_SECONDS + 0.1)
        return out

    def test_both_looks_in_one_turn(self):
        out = self.timed(1, 2, 4)
        self.assertEqual((out["product"], len(self.lm.calls), self.held), (BENCH, 3, 2))          # the first form's turn, and the look's
        self.assertLessEqual(2 + self.lm.calls[2]["timeout"], see.MATCH_HOLD + 0.01)

    def test_a_slow_first_look_gets_no_second(self):
        out = self.timed(1, see.MATCH_HOLD - see.SECOND_LOOK_MIN + 0.1)
        self.assertEqual((out["product"], len(self.lm.calls), out["product_ver"]), (PLANTER, 2, self.tag()))

    def test_little_time_left_gets_no_second(self):
        out = self.timed(0, 2.4, budget=9.7)
        self.assertEqual((out["product"], len(self.lm.calls), out["product_ver"]), (PLANTER, 2, self.tag()))

    def test_little_time_and_the_match_is_not_tried(self):
        out = self.timed(1.5, budget=9.4)
        self.assertEqual((out["product"], out["product_ver"], self.tool.calls), (PLANTER, self.base(), []))

    def test_a_slow_tool_is_given_up(self):
        out = self.timed(1, 1, tool=Tool(looks("bench"), takes=60))
        self.assertEqual((out["product"], out["product_ver"]), (PLANTER, self.base()))
        self.assertLessEqual(self.tool.calls[0]["timeout"], see_match.SECONDS)

    def test_the_whole_read_stays_within_the_websites_seconds(self):
        out = self.timed(1.8, 2.2, 60, tool=Tool(looks("bench", 40), takes=1.5))
        self.assertEqual((out["product"], out["product_why"], len(self.lm.calls)), (BENCH, "read", 3))

    def test_the_tool_runs_outside_the_turn(self):
        test, held = self, []

        class Watched(Tool):
            def __call__(t, *a, **kw):
                held.append(bool(test.r.turns._held))
                return super().__call__(*a, **kw)
        self.r = self.reader(SeeLM(NOWHERE, PLANTER, BENCH), tool=Watched(looks("bench", 40)))
        self.r.read(req(kinds=["product"]))
        self.assertEqual(held, [False])


class PartsTest(Reads):
    """Things with evenly spaced parts: the model says where, the rest is arithmetic. In the pack, or not at all."""
    look = F.LOOK + F.MEASURE

    def setUp(self):
        super().setUp()
        from test_photo_measure import boxed, boards
        self.boxed, (self.grey, self.box) = boxed, boards(8)

    def boards(self, *replies, said=PLANTER, like="planter", grey=None, **kw):
        replies = replies or (self.boxed(self.box), self.boxed(self.box, True))
        tool = Tool(looks(like, 40), grey=self.grey if grey is None else grey, cut=kw.pop("cut", None), needs=kw.pop("needs", 0))
        return self.ask(said, *replies, tool=tool, **kw)

    def test_in_a_read(self):
        got = self.boards()
        self.assertEqual((got["product"], got["product_ver"]), (PLANTER, self.tag() + "+s60x120"))    # 8 spaces of 15
        self.assertRegex(got["product_ver"], r"\+s(\d{1,3}(?:\.\d{1,2})?x\d{1,3}(?:\.\d{1,2})?)\Z")
        one, two = self.lm.calls[2:]
        measure = self.its_look().measure
        self.assertEqual([texts(c) for c in (one, two)], [[see.photo_measure.ask(measure), url(copy_of(JPEG, 768))],
                                                          [see.photo_measure.ask(measure, True), PIECE_URL]])
        self.assertIn("a fence or a wooden box: boards, one above the other", texts(one)[0])
        self.assertEqual({c["system"] for c in (one, two)}, {"You look at photos for a planter company. Answer only with the JSON asked for."})
        self.assertTrue(one["turn_held"] and two["turn_held"])
        cut = self.tool.calls[1]
        self.assertEqual((cut["args"], cut["input"]), (["--cut"] + [str(v) for v in see.photo_measure.around(see.photo_measure.box(
            json.dumps(self.boxed(self.box))))], JPEG))

    def test_not_in_the_pack_not_measured(self):
        (self.pack_dir / "catalog.yml").write_text(F.LOOK)
        self.assertEqual((self.boards()["product_ver"], len(self.lm.calls)), (self.tag(), 2))

    def test_no_match_no_size(self):
        self.assertEqual((self.boards(match="off")["product_ver"], len(self.lm.calls)), (self.base(), 2))

    def test_only_the_kinds_that_have_parts(self):
        bench = dict(BENCH)
        self.assertEqual((self.boards(said=bench, like="bench")["product"], len(self.lm.calls)), (bench, 2))

    def test_the_piece_is_cut_from_the_upright_photo(self):
        got = self.boards(needs=1)
        self.assertEqual(got["product_ver"], self.tag() + "+u1+s60x120")
        self.assertEqual([c["input"] for c in self.tool.calls], [JPEG, JPEG, TURNED])

    def test_shape_and_parts_may_say_another_kind(self):
        """The model says fence, and so do the photos, a little; taller than wide and with eight boards it is a planter, and this its size."""
        self.learned(**F.PARTS)
        fence = dict(PLANTER, main_kind="fence", kinds_seen=["fence"])
        got = self.boards(said=fence, like="fence")
        self.assertEqual((got["product"]["main_kind"], got["product_ver"]), ("planter", self.tag() + "+s60x120"))
        fits = self.matcher().learned().parts
        self.assertGreater(fits(0.6, (8.1, 1.0))["planter"], fits(0.6, (8.1, 1.0))["fence"])
        self.assertGreater(fits(2.0, (3.5, 1.0))["fence"], fits(2.0, (3.5, 1.0))["planter"])
        self.assertIsNone(self.matcher(Tool(looks("fence", 40))).match(b"photo", 5).second("planter", self.its_look()))  # no second look between them

    def test_between_two_measured_kinds_that_nothing_tells_apart_there_is_a_second_look(self):
        self.assertEqual(self.matcher(Tool(looks("fence", 40))).match(b"photo", 5).second("planter", self.its_look())[0], ["planter", "fence"])

    def test_no_size_and_nothing_else_changes(self):
        blank = np.full((1024, 768), 128, np.uint8)
        one, two = self.boxed(self.box), self.boxed(self.box, True)
        for said, grey, calls in (((RuntimeError("odd"),), None, 3), (("no",), None, 3), (({"bbox_2d": [5, 5, 4, 4]},), None, 3),
                                  ((one, two), blank, 4), (({"form": one, "_finish": "length"},), None, 3)):
            got = self.boards(*said, grey=grey)
            self.assertEqual((got["product"], got["product_why"], got["product_ver"], len(self.lm.calls)), (PLANTER, "read", self.tag(), calls), said)
            self.assertTrue(self.r.turns.acquire_exclusive("example-model", 0))
        got = self.ask(PLANTER, tool=Tool(looks("planter", 40)))                                     # a tool that gives no grey picture
        self.assertEqual((len(self.lm.calls), got["product_ver"]), (2, self.tag()))
        self.learned(sizes_ok=0)                                                                # they came out wrong when it was tried
        self.assertEqual(self.boards()["product_ver"], self.tag())

    def test_without_the_second_box_the_first_counts_alone(self):
        one, two = self.boxed(self.box), self.boxed(self.box, True)
        for second in (RuntimeError("odd"), "no", {"bbox_2d": [5, 5, 4, 4]}, {"form": two, "_finish": "length"}):
            got = self.boards(one, second)
            self.assertEqual((len(self.lm.calls), got["product_ver"]), (4, self.tag() + "+s60x120"), second)
        for cut in (OSError("no"), subprocess.TimeoutExpired("see-prints", 1), b"", b'{"ok": false, "why": "picture"}\n',
                    b'{"ok": true, "jpeg": 9}\n' + F.PIECE, b'{"ok": true, "jpeg": 2}\nno'):
            got = self.boards(one, two, cut=cut)                                                # the piece cannot be had: nothing more is asked
            self.assertEqual((len(self.lm.calls), got["product_ver"]), (3, self.tag() + "+s60x120"), cut)

    def test_a_question_in_charts_goes_first(self):
        test = self

        class LM(SeeLM):
            def chat_full(m, *a, **kw):
                got = super().chat_full(*a, **kw)
                m.waiting = 1 if len(m.calls) == test.when else 0
                return got
        for self.when, calls, size in ((3, 3, "+s60x120"), (2, 2, "")):                          # during the first question; before it
            lm = LM(NOWHERE, PLANTER, self.boxed(self.box), self.boxed(self.box, True))
            got = self.boards(lm=lm)
            self.assertEqual((len(lm.calls), got["product_ver"]), (calls, self.tag() + size))

    def test_the_time_for_it(self):
        """A look, a second look, then the two questions, each slow; the read still ends in time, and the last question is the first
        to go."""
        clocked = TimeTest.timed
        replies = (PLANTER, PLANTER, self.boxed(self.box), self.boxed(self.box, True))
        for seconds, calls in (((1.6, 1.9, 4.2, 1.5, 1.6), 5), ((2.4, 2.4, 4.3, 1.6, 1.6), 4)):
            out = clocked(self, *seconds, replies=replies, tool=Tool(looks("bench", 40), takes=0.3, grey=self.grey))
            self.assertEqual((out["product"], out["product_ver"], len(self.lm.calls)), (PLANTER, self.tag() + "+s60x120", calls))


class WarmTest(Matched):
    """The hub's keeper runs the picture tool too, when nothing has used it for ten minutes."""

    def setUp(self):
        super().setUp()
        self.clock, self.said = Clock(), []
        self.r = self.reader(None, Helper(["WARM UP"]), Tool(looks("planter")))
        self.k = see_warm.Keeper(self.r, clock=self.clock, say=self.said.append, mono=self.clock)
        self.r.keeper = self.k

    def test_a_beat_of_its_own(self):
        self.k.step()
        self.assertEqual([(c["args"], c["input"]) for c in self.tool.calls], [([], see_warm.WARM_JPEG)])     # never a photo
        self.assertEqual((self.k.match, len(self.said)), ("warm", 2))
        for seconds, runs in ((590, 1), (20, 2)):
            self.clock.now += seconds
            self.k.step()
            self.assertEqual((len(self.tool.calls), len(self.said)), (runs, 2))                  # no line for an ordinary beat

    def test_a_photos_match_counts_as_use_and_a_photo_without_one_does_not(self):
        self.k.step()
        self.clock.now += 500
        self.r.lm = SeeLM(NOWHERE, BENCH)
        self.assertIn("+m", self.r.read(req(kinds=["product"]))["product_ver"])
        n = len(self.tool.calls)
        for seconds, runs in ((400, n), (250, n + 1)):
            self.clock.now += seconds
            self.k.used()                                                                       # the text reader was, not the tool
            self.k.step()
            self.assertEqual(len(self.tool.calls), runs)

    def test_not_in_use_not_run(self):
        (self.folder / see_match.MARK).unlink()
        self.k.step()
        self.assertEqual((self.tool.calls, self.k.match), ([], ""))
        self.matcher().checked()
        self.r.s["match"] = "off"
        self.clock.now += 700
        self.k.step()
        self.assertEqual(self.tool.calls, [])

    def test_failing_is_said_once_and_stops_nothing(self):
        self.tool.fails = subprocess.TimeoutExpired("see-prints", 60)
        for _ in range(5):
            self.k.step()
            self.clock.now += 700
        self.assertEqual((self.k.match, self.k.state), ("failing", "warm"))
        self.assertEqual(len([x for x in self.said if "picture tool" in x]), 1, self.said)
        self.tool.fails = None
        self.k.step()
        self.assertEqual((self.k.match, "is warm" in self.said[-1]), ("warm", True))

    def test_another_version_of_the_tool_is_said(self):
        self.tool.out = answer(looks("planter"), revision=3)
        self.k.step()
        self.assertEqual(self.k.match, "failing")
        self.assertIn("another version's", self.said[-1])

    def test_while_the_text_reader_is_cold_it_is_left_alone(self):
        self.r._run = Helper(answer='{"ok": false, "why": "reader"}')
        self.k.step()
        self.assertEqual((self.k.state, self.tool.calls), ("failing", []))

    def test_what_status_says(self):
        self.k.step()
        j = see_warm.read_state()
        self.assertEqual((j["match"], j["match_at"]), ("warm", self.clock.now))
        self.assertEqual(see_warm.match_line(j, self.clock.now + 60), "; its picture tool is warm (last used 1 minute ago)")
        self.assertIn("FAILED", see_warm.match_line(dict(j, match="failing"), self.clock.now + 60))
        for gone in (None, dict(j, match=7), dict(j, match_at=0)):
            self.assertEqual(see_warm.match_line(gone, self.clock.now), "")
        self.assertEqual(see_warm.match_line(j, self.clock.now + 90000), "")                    # the hub's server is not there


del Matched, Reads                                                          # they hold no tests of their own


if __name__ == "__main__":
    unittest.main()
