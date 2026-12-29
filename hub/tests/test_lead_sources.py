"""How a lead-source label is sorted: by the configured identity pack, with the pack's own name for existing customers."""
import tempfile
import unittest
from pathlib import Path

import _env  # noqa: F401
from zorderz_hub import compute, lead_sources as LS, names

PACK = """
not_a_source: [paid]
strong: [poster]
existing_customers: Bought before
referred_by_a_person: Told by somebody
groups:
  Bought before: [regular]
  Posters: [poster]
  Referrals: [referral, referred]
  Told by somebody: [friend]
partners:
  Example Garden Club: [garden club]
"""


class LeadSourcesTest(unittest.TestCase):
    def setUp(self):
        d = tempfile.TemporaryDirectory()
        self.addCleanup(d.cleanup)
        (Path(d.name) / "lead_sources.yml").write_text(PACK, encoding="utf-8")
        self.addCleanup(names.use_pack, None)
        self.addCleanup(LS.forget)
        LS.forget()
        names.use_pack({"pack_dir": d.name})

    def test_the_configured_folder_is_the_one_that_is_read(self):
        self.assertEqual([LS.group_of(x) for x in ("a poster downtown", "regular", "google ads")],
                         ["Posters", "Bought before", "Other"])
        self.assertEqual(LS.partner_of("from the garden club"), "Example Garden Club")
        names.use_pack(None)
        self.assertEqual(LS.group_of("google ads"), "Google Ads", "the example pack without a setting")

    def test_the_packs_name_for_existing_customers(self):
        self.assertEqual((LS.existing(), LS.from_history()), ("Bought before", "Bought before - from history"))
        self.assertEqual(LS.group_of("Bought before - from history"), "Bought before - from history")
        self.assertEqual(len(LS.history_of("x" * 60)), LS.NAME_MOST)
        self.assertIn("bought before - from history", compute._with_history({"bought before"}))

    def test_a_chart_saved_with_the_older_name(self):
        self.assertIn(LS.NEW_UNKNOWN.casefold(), compute._with_history({LS.SAVED_NEW_UNKNOWN.casefold()}))

    def test_referred_by_somebody_we_cannot_place(self):
        self.assertEqual(LS.group_of("Referred by Alex"), "Told by somebody")
        self.assertEqual(LS.group_of("Poster, referred by Alex"), "Posters", "its own source comes first")
        self.assertEqual(LS.group_of("a referral"), "Referrals")

    def test_a_pack_without_a_referral_group_reads_the_label_by_its_words(self):
        with tempfile.TemporaryDirectory() as d:
            (Path(d) / "lead_sources.yml").write_text(
                "referred_by_a_person: Friends\ngroups:\n  Friends: [friend, referral]\n  Fair: [fair]\n", encoding="utf-8")
            self.assertEqual([LS.group_of(x, d) for x in ("Referred by Alex", "referred by a friend", "referred by the fair", "a referral")],
                             ["Other", "Friends", "Fair", "Friends"])
        self.assertEqual(LS.group_of("Referred by a referral club"), "Told by somebody")

    def test_the_older_name_of_a_first_job(self):
        self.assertEqual(LS.group_of(LS.SAVED_NEW_UNKNOWN), LS.NEW_UNKNOWN)

    def test_a_note_is_no_source(self):
        self.assertEqual([LS.group_of(x) for x in ("paid by a friend", "poster, paid", "paid 2 pm")], ["", "Posters", ""])


if __name__ == "__main__":
    unittest.main()
