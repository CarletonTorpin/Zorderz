"""What the photo reader is told about the business (photo_look.py): the pack's block held to its shape, the form that comes of
it, and the model's answer held to that form."""
import os
import re
import tempfile
import unittest
from pathlib import Path

import _env
import yaml
from _see_fakes import LOOK, PRODUCT

from zorderz_hub import misses, names, partners
from zorderz_hub import photo_look as L


def look(text=LOOK):
    return L.Look((yaml.safe_load(text) or {}).get("photo_look"))


def changed(**kw):
    return dict(PRODUCT, **kw)


class BlockTest(unittest.TestCase):
    def test_as_it_is_written(self):
        k = look()
        self.assertEqual(k.problems, [])
        self.assertTrue(k.on)
        self.assertEqual([(t["key"], t["look"], t["picture"]) for t in k.trailers],
                         [("big", "a red one", "big"), ("small", "a blue one", "small-one")])
        self.assertEqual(k.trailers[1]["words"], ["Example Co", "Example Supply"])
        self.assertEqual([x["key"] for x in k.kinds], ["porch", "step"])
        self.assertEqual([(q["key"], [o["key"] for o in q["options"]], q["when"]) for q in k.questions],
                         [("state", ["planted", "empty"], {}), ("pot", ["metal", "wood"], {"state": ["empty"]})])
        self.assertEqual([e["picture"] for e in k.examples], ["example-1", "example-2"])

    def test_no_block_is_no_look(self):
        for raw in (None, {}, [], "yes", {"kinds": None}, {"kinds": "porch"}, {"questions": [{"key": "a"}]}):
            k = L.Look(raw)
            self.assertFalse(k.on, raw)
            self.assertEqual((k.trailers, k.questions, k.examples), ([], [], []))

    def test_what_cannot_be_used_is_left_out_and_said(self):
        k = L.Look({"kinds": [{"key": "porch"}, {"key": "Porch"}, {"key": "porch"}, {"key": "none"}, {"key": "count"}, "step",
                              {"look": "x"}, {"key": "2nd"}, {"key": "step", "look": 7}],
                    "trailers": [{"key": "neither"}, {"key": "a" * 25}, {"key": "big", "words": "Example Co",
                                                                          "picture": "../../etc/passwd"}]})
        self.assertEqual(k.kinds, [{"key": "porch", "look": ""}, {"key": "step", "look": "7"}])
        self.assertEqual([(t["key"], t["words"], t["picture"]) for t in k.trailers], [("big", ["Example Co"], "big")])
        self.assertEqual(len(k.problems), 7 + 2)
        self.assertTrue(all(p.startswith("photo_look.") for p in k.problems))

    def test_the_limits(self):
        many = [{"key": "k%d" % i} for i in range(60)]
        ask = [{"key": "q%d" % i, "options": many} for i in range(9)]
        k = L.Look({"kinds": many, "questions": ask, "trailers": many,
                    "examples": [{"picture": "p%d" % i, "words": "x"} for i in range(20)]})
        self.assertEqual((len(k.kinds), len(k.questions), len(k.questions[0]["options"]), len(k.trailers), len(k.examples)),
                         (40, 6, 8, 12, 8))

    def test_yes_and_no_as_yaml_reads_them(self):
        k = look("photo_look: {kinds: [{key: porch}], questions: [{key: open, options: [{key: yes}, {key: no}]}, "
                 "{key: why, when: {open: no}, options: [{key: stuck}]}, "
                 "{key: far, options: [{key: yes, look: no}], with_examples: {looks: {yes: on the far wall}}}]}")
        self.assertEqual([o["key"] for o in k.questions[0]["options"]], ["yes", "no"])
        self.assertEqual(k.questions[1]["when"], {"open": ["no"]})
        self.assertEqual((k.questions[2]["options"][0]["look"], k.questions[2]["sharp_looks"]), ("no", {"yes": "on the far wall"}))

    def test_a_rule_that_cannot_be_honoured_takes_its_question_along(self):
        def q(key, when=None, *options):
            return {"key": key, "when": when, "options": [{"key": o} for o in options or ("a", "b")]}
        k = L.Look({"kinds": [{"key": "porch"}], "questions": [
            q("one"), q("two", {"nobody": ["a"]}), q("three", {"two": ["a"]}), q("four", {"one": ["z"]}), q("five", {"five": ["a"]}),
            q("six", ["one"]), {"key": "seven", "options": []}]})
        self.assertEqual([x["key"] for x in k.questions], ["one"])
        k = L.Look({"kinds": [{"key": "porch"}], "questions": [q("later", {"first": "a"}), q("first"), q("none")]})
        self.assertEqual([(x["key"], x["when"]) for x in k.questions], [("later", {"first": ["a"]}), ("first", {})])

    def test_an_example_needs_its_picture_and_its_words(self):
        k = L.Look({"kinds": [{"key": "porch"}], "examples": [{"picture": "a", "words": "A."}, {"picture": "a", "words": "B."},
                                                                 {"picture": "b"}, {"words": "C."}, {"picture": "../c", "words": "C."}]})
        self.assertEqual(k.examples, [{"picture": "a", "words": "A."}])
        self.assertEqual(len(k.problems), 4)


class FormTest(unittest.TestCase):
    def test_the_form_is_the_packs(self):
        k = look()
        said = k.form()
        for line in ("- porch: clay or metal on a porch", "- step: a pot on a step",
                     "state: is main_kind planted?", "- planted: something grows in it", "- metal",
                     "pot: what the pot is made of. Only when state is empty; otherwise none."):
            self.assertIn(line, said.splitlines())
        self.assertEqual(said.count("- not_sure: you cannot tell."), 3)
        self.assertIn("a company whose work is planters on porches and steps", k.system())
        self.assertIn("a worker at a planter company.", L.Look({"kinds": [{"key": "porch"}]}).system("a planter company"))

    def test_the_sharper_words_come_with_the_examples_only(self):
        k = look()
        plain, sharp = k.form(), k.form(True)
        self.assertNotIn("above the rim", plain)
        self.assertIn("- planted: leaves stand above the rim", sharp)
        self.assertIn("- empty: only soil shows", sharp)          # no sharper words for it: the same
        self.assertIn("state: is main_kind planted? Look at the rim.", sharp)
        self.assertEqual(sharp.count("- not_sure: you cannot tell."), 3)
        k = look(LOOK.replace("looks: {planted: leaves stand above the rim}",
                              "looks: {planted: leaves stand above the rim, not_sure: the rim is out of the photo, open: x}"))
        self.assertIn("- not_sure: the rim is out of the photo", k.form(True))
        self.assertNotIn("out of the photo", k.form())
        self.assertEqual(k.problems, ["photo_look.questions (state).with_examples: open is no answer that is listed"])

    def test_what_none_of_them_looks_like(self):
        """In the pack's words, when it has some; without them the form is what it was."""
        plain = look()
        self.assertIn("\n- none: none of these can be seen.\n- not_sure: you cannot tell.\n", plain.form())
        k = look(LOOK.replace("  about:", "  none_look: only a car, a person, or a page.\n  about:"))
        self.assertEqual(k.problems, [])
        self.assertEqual(k.form(), plain.form().replace("- none: none of these can be seen.",
                                                        "- none: none of these can be seen: only a car, a person, or a page.", 1))
        self.assertNotEqual(k.ver(768), plain.ver(768))

    def test_what_a_kind_says_for_the_match_and_for_measuring(self):
        k = L.Look({"none": "None of them", "size_unit": "cm", "kinds": [
            {"key": "planter", "label": "Planter box", "sizes": ["60x90", "60 X 180.50", "60\u00d790 cm", "wide", {"size": "60x100", "spaces": 7, "often": 20},
                                                               {"size": "50x50", "spaces": 2.5}, {"size": "40x40", "often": 0}, "0x60"]},
            {"key": "bench", "looks_like": "planter"}, {"key": "fence", "looks_like": "bench"}, {"key": "arbor", "looks_like": "arbor"},
            {"key": "other", "catch_all": True, "sizes": "120x150"}]})
        self.assertEqual(k.kinds[0], {"key": "planter", "look": ""})                            # the form's own list is what it was
        self.assertEqual(k.sizes["planter"], [{"size": "60x90cm", "spaces": None, "often": 1.0}, {"size": "60x180.5cm", "spaces": None, "often": 1.0},
                                              {"size": "60x100cm", "spaces": 7, "often": 20.0}])
        self.assertEqual((k.sizes["other"][0]["size"], k.looks_like, k.catch_all), ("120x150cm", {"bench": "planter"}, {"other"}))
        self.assertEqual(len(k.problems), 5 + 2)
        self.assertEqual([k.kind_named(x) for x in ("planter", "Planter Box", "none", "none of them", "none_of_these", "shed", "")],
                         ["planter", "planter", "none", "none", "none", "", ""])

    def test_sizes_are_read_as_the_website_reads_them(self):
        """The same block stands in both packs: what the website takes is never called a mistake here."""
        sizes = ["60 x 90 cm", '24" x 36"', "12 1/2 x 24 in", "60,5 x 90", "600 mm by 900 mm", "60w x 120h", "1200 x 1800 mm"]
        k = L.Look({"size_unit": "cm", "kinds": [{"key": "planter", "sizes": sizes}]})
        self.assertEqual([r["size"] for r in k.sizes["planter"]], ["60x90cm", "61x91.4cm", "31.8x61cm", "60.5x90cm", "60x120cm", "120x180cm"])
        self.assertEqual(len(k.problems), 1)                                                    # 600 x 900 mm is there already
        for unit, long in (("mm", "1200x2400"), ("mm", "12000 x 2400")):
            k = L.Look({"size_unit": unit, "kinds": [{"key": "fence", "sizes": [long]}]})
            self.assertEqual((k.problems, len(k.sizes["fence"])), ([], 1))

    def test_a_round_one_is_passed_over_in_silence(self):
        """It is a size, and none that can be measured by its width and height."""
        k = L.Look({"round_words": ["rund"], "kinds": [{"key": "planter", "sizes": ["24 round", "18 round", "\u00d8 60 cm", "30 rund", {"size": "20 round", "often": 5}]}]})
        self.assertEqual((k.problems, k.sizes["planter"]), ([], []))

    def test_what_the_website_alone_uses_is_no_mistake(self):
        k = L.Look({"size_range": [2, 60], "round_words": ["round"], "kinds": [{"key": "planter", "usual_size": "no", "sizes": ["12 x 24", "12 x 72"]}]})
        self.assertEqual([r["size"] for r in k.sizes["planter"]], ["12x24in"])
        self.assertEqual(len(k.problems), 1)                                                    # over the longest side the business has
        k = L.Look({"size_unit": "ells", "kinds": [{"key": "planter"}]})
        self.assertEqual(k.problems, ["photo_look.size_unit: it is in, cm, or mm"])

    def test_in_which_unit(self):
        """The block's own, else inches; a size's part of the tag says its unit only when nothing else does."""
        for unit, size, kept, tag in (("cm", "60 x 90", "60x90cm", "60x90"), ("cm", "60 x 90 cm", "60x90cm", "60x90"), ("in", "60 x 90 cm", "23.62x35.43in", "23.62x35.43"),
                                      (None, "60 x 90", "60x90in", "60x90"), (None, "60 x 90 cm", "23.62x35.43in", "23.62x35.43in")):
            k = L.Look({"size_unit": unit, "kinds": [{"key": "planter", "sizes": [size]}]})
            self.assertEqual((k.problems, k.sizes["planter"][0]["size"], k.size_tag(kept)), ([], kept, tag), (unit, size))

    def test_how_things_are_measured(self):
        kinds = [{"key": "shelf", "sizes": ["60x90", "60x120", {"size": "60x100", "spaces": 7}, "60 round"]}, {"key": "fence", "sizes": ["180x90"]}]

        def look(measure, **more):
            return L.Look({"size_unit": "cm", "kinds": kinds, "measure": measure, **more})
        k = look({"parts": "boards", "spacing": 15, "kinds": ["shelf", "gone"]})
        self.assertEqual((k.problems, k.measure["run"], k.measure["kinds"]), ([], "down", ["shelf"]))
        self.assertEqual([(r["size"], r["spaces"]) for r in k.measure["sizes"]["shelf"]], [("60x90cm", 6), ("60x120cm", 8), ("60x100cm", 7)])
        k = look({"parts": "pickets", "run": "across", "spacing": 15, "kinds": "fence"})
        self.assertEqual(k.measure["sizes"], {"fence": [{"size": "180x90cm", "spaces": 12, "often": 1.0}]})
        for spacing in ("15 cm", "150 mm", "0.15 m"):                                           # a length, written as a size's side is
            self.assertEqual(look({"parts": "pickets", "run": "across", "spacing": spacing, "kinds": "fence"}).measure, k.measure)
        k = look({"parts": "boards", "kinds": ["shelf"]})                                       # no spacing: only what says its number
        self.assertEqual([r["spaces"] for r in k.measure["sizes"]["shelf"]], [None, None, 7])
        for bad in ("boards", {"kinds": ["shelf"]}, {"parts": "boards", "kinds": ["gone"]}, {"parts": "boards", "run": "round", "kinds": ["shelf"]},
                    {"parts": "boards", "spacing": -1, "kinds": ["shelf"]}, {"parts": "boards", "spacing": "wide", "kinds": ["shelf"]}):
            k = look(bad)
            self.assertEqual((k.measure, len(k.problems)), (None, 1), bad)
        self.assertEqual((look(None).measure, L.Look({"measure": {"parts": "x"}}).measure), (None, None))
        self.assertEqual(look(None).ver(768), L.Look({"kinds": [{"key": "shelf"}, {"key": "fence"}]}).ver(768))

    def test_the_websites_own_example_pack_reads_here(self):
        """Every size in the packs that ship is one for both sides."""
        root = Path(__file__).resolve().parents[2] / "zorderz" / "identity-packs"
        some = [p for p in root.glob("*/catalog.yml")]
        self.assertTrue(some)
        for p in some:
            raw = yaml.safe_load(p.read_text(encoding="utf-8")).get("photo_look")
            if raw:
                self.assertEqual([x for x in L.Look(raw).problems if "sizes" in x or "size_unit" in x], [], p.parent.name)

    def test_the_schema_is_the_forms(self):
        k = look()
        s = k.schema()["schema"]
        self.assertEqual(s["required"], ["main_kind", "kinds_seen", "count", "state", "pot"])
        self.assertEqual(set(s["required"]), set(s["properties"]))
        self.assertFalse(s["additionalProperties"])
        self.assertEqual(s["properties"]["main_kind"]["enum"], ["porch", "step", "none", "not_sure"])
        self.assertEqual(s["properties"]["kinds_seen"]["items"]["enum"], ["porch", "step"])
        self.assertEqual(s["properties"]["pot"]["enum"], ["metal", "wood", "none", "not_sure"])

    def test_what_the_model_is_shown(self):
        k = look()
        shown = [p.get("text") or p["image_url"]["url"] for p in k.content("the photo")]
        self.assertEqual(shown, [k.form(), "the photo"])
        shown = [p.get("text") or p["image_url"]["url"] for p in k.content("the photo", ["one", "two"])]
        self.assertTrue(shown[0].startswith("2 example photos come first"))
        self.assertEqual(shown[1:5], ["Example 1 is planted.", "one", "Example 2 is not planted.", "two"])
        self.assertEqual(shown[5:], [k.form(True) + L.PHOTO_LAST, "the photo"])

    def test_the_version_tells_every_change_of_the_words_apart(self):
        k = look()
        self.assertRegex(k.ver(768), r"^look1\+768\+[0-9a-f]{8}\Z")
        self.assertRegex(k.ver(768, True), r"^look1\+768\+[0-9a-f]{8}\+ex2\Z")
        self.assertEqual(k.ver(768), look().ver(768))
        others = [k.ver(768), k.ver(512), k.ver(768, True)]
        for was, now in (("clay or metal", "clay"), ("on porches and steps", "of clay"), ("[{key: metal}, ", "[")):
            others.append(look(LOOK.replace(was, now)).ver(768))
        others.append(look(LOOK.replace("Example 2 is not", "Example 2 is hardly")).ver(768, True))
        others.append(L.Look({"kinds": [{"key": "a"}]}).ver(768))
        others.append(L.Look({"kinds": [{"key": "a"}]}).ver(768, trade="a planter company"))
        self.assertEqual(len(set(others)), len(others))
        self.assertTrue(all(re.match(r"^[A-Za-z0-9._:/@+-]{1,64}\Z", v) for v in others))
        # the examples' words are not in the plain form's version, for they were not said
        self.assertEqual(look(LOOK.replace("Example 2 is not", "Example 2 is hardly")).ver(768), k.ver(768))


class AnswerTest(unittest.TestCase):
    def test_held_to_the_form(self):
        k = look()
        self.assertEqual(k.check(dict(PRODUCT)), PRODUCT)
        self.assertEqual(k.check('Here it is: {"main_kind": "step", "kinds_seen": ["step", "step"], "count": 1, "state": '
                                 '"empty", "pot": "wood"}'),
                         {"main_kind": "step", "kinds_seen": ["step"], "count": 1, "state": "empty", "pot": "wood"})
        for off in ("", "yes", [], None, {}, changed(main_kind="wall"), changed(count=21), changed(count=-1), changed(count="2"),
                    changed(count=True), changed(count=1.5), changed(kinds_seen="porch"), changed(kinds_seen=["none"]),
                    changed(kinds_seen=["porch"] * 7), changed(state="open"), changed(pot=["metal"]), changed(extra=1),
                    {x: v for x, v in PRODUCT.items() if x != "pot"}):
            self.assertIsNone(k.check(off), off)

    def test_what_does_not_apply_is_none(self):
        k = look()
        self.assertEqual(k.check(changed(pot="wood"))["pot"], "none")                  # planted: the pot is not asked
        self.assertEqual(k.check(changed(state="empty", pot="wood"))["pot"], "wood")
        self.assertEqual(k.check(changed(state="not_sure", pot="wood"))["pot"], "none")
        for nothing in ("none", "not_sure"):
            self.assertEqual(k.check(changed(main_kind=nothing, state="empty", pot="wood")),
                             {"main_kind": nothing, "kinds_seen": ["porch"], "count": 0, "state": "none", "pot": "none"})

    def test_what_hangs_on_a_question_that_does_not_apply_does_not_either(self):
        k = L.Look({"kinds": [{"key": "a"}], "questions": [
            {"key": "last", "when": {"mid": ["y"]}, "options": [{"key": "z"}]},
            {"key": "mid", "when": {"top": ["x"]}, "options": [{"key": "y"}]},
            {"key": "top", "options": [{"key": "x"}, {"key": "w"}]}]})
        said = {"main_kind": "a", "kinds_seen": [], "count": 1, "last": "z", "mid": "y"}
        self.assertEqual(k.check(dict(said, top="x"))["last"], "z")
        self.assertEqual({x: k.check(dict(said, top="w"))[x] for x in ("mid", "last")}, {"mid": "none", "last": "none"})


class SourceTest(unittest.TestCase):
    def test_read_again_when_the_file_changes(self):
        d = Path(tempfile.mkdtemp(dir=_env.BASE))
        f = d / "catalog.yml"
        s = L.Source(str(d))
        self.assertFalse(s.look().on)                                       # no file yet
        f.write_text(LOOK)
        first = s.look()
        self.assertTrue(first.on)
        self.assertIs(s.look(), first)                                      # the same file: not read again
        f.write_text(LOOK + "\n  - broken: [")
        self.assertIs(s.look(), first)                                      # half-way through an edit: the last one stands
        f.write_text(LOOK.replace("key: porch", "key: shutter"))
        os.utime(f, ns=(1, 1))
        self.assertEqual(s.look().kinds[0]["key"], "shutter")
        for text in ("- a\n- b\n", "charts: {}\n"):
            f.write_text(text)
            self.assertFalse(s.look().on)
        self.assertFalse(L.Source("").look().on)

    def test_the_example_packs_own(self):
        k = L.Source(names.PACK_DIR).look()
        self.assertEqual(k.problems, [])
        self.assertEqual((len(k.trailers), len(k.kinds), len(k.questions), len(k.examples)), (2, 3, 1, 2))


class MaskingTest(unittest.TestCase):
    def test_its_words_never_leave_a_name_in_the_clear(self):
        """The pack's words are kept in the log of missed questions. These describe pictures: they are not the charts' own."""
        d = Path(tempfile.mkdtemp(dir=_env.BASE))
        (d / "catalog.yml").write_text("charts: {products: [{name: Planter}]}\n"
                                       "photo_look: {about: the casey lid, kinds: [{key: casey, look: Casey lids}]}\n")
        self.assertEqual(misses.mask_names("Planter jobs for Casey", str(d)), "Planter jobs for [name]")
        self.assertIn("planter", partners._everyday(str(d)))
        self.assertNotIn("casey", partners._everyday(str(d)))
        self.assertNotIn("the casey lid", partners._phrases(str(d)))


if __name__ == "__main__":
    unittest.main()
