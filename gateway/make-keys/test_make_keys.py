"""Tests for make_keys.py: what it writes, who can read it, and that no secret reaches the screen.

    cd gateway/make-keys && python3 -m unittest test_make_keys
"""
import base64
import contextlib
import hashlib
import io
import json
import re
import shutil
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
sys.path.insert(0, str(HERE.parent / 'media-mirror'))
import make_keys  # noqa: E402
import zdz3d_open  # noqa: E402


class MakeKeysTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp, ignore_errors=True)

    def make(self, name, folder='keys'):
        out = io.StringIO()
        with contextlib.redirect_stdout(out):
            code = make_keys.main(['make_keys.py', name, str(self.tmp / folder)])
        return code, out.getvalue(), self.tmp / folder

    def check_private(self, folder, screen, values):
        self.assertEqual(folder.stat().st_mode & 0o777, 0o700)
        for f in folder.iterdir():
            self.assertEqual(f.stat().st_mode & 0o777, 0o600, f.name)
        for name, value in values.items():
            self.assertNotIn(value, screen)
            self.assertRegex(screen, name + r'\s+' + hashlib.sha256(value.encode()).hexdigest()[:12])

    def test_the_documents_gateway(self):
        code, screen, folder = self.make('docs')
        self.assertEqual((code, sorted(f.name for f in folder.iterdir())), (0, ['KEEP-THIS.txt', 'website.txt', 'worker-secrets.json']))
        worker = json.loads((folder / 'worker-secrets.json').read_text())
        lines = dict(re.findall(r"^define\( '([A-Z_]+)', '([^']+)' \);$", (folder / 'website.txt').read_text(), re.M))
        self.assertEqual(list(worker), ['GATE_SECRET'], 'the sealing key never goes to the gateway')
        self.assertEqual(sorted(lines), ['ZDZ_DOCS_GATE_SECRET', 'ZDZ_DOCS_GATE_URL', 'ZDZ_DOCS_KEY'])
        self.assertEqual(lines['ZDZ_DOCS_GATE_SECRET'], worker['GATE_SECRET'])
        self.assertGreaterEqual(len(worker['GATE_SECRET']), 32)
        self.assertEqual(len(base64.b64decode(lines['ZDZ_DOCS_KEY'], validate=True)), 32)
        self.assertIn(lines['ZDZ_DOCS_KEY'], (folder / 'KEEP-THIS.txt').read_text())
        self.check_private(folder, screen, {**worker, 'ZDZ_DOCS_KEY': lines['ZDZ_DOCS_KEY']})

    def test_the_media_gateway(self):
        code, screen, folder = self.make('media')
        self.assertEqual(code, 0)
        worker = json.loads((folder / 'worker-secrets.json').read_text())
        self.assertEqual((sorted(worker), len(set(worker.values()))), (['GATE_SECRET', 'MEDIA_KEK', 'MIRROR_SECRET'], 3))
        self.assertEqual((folder / 'mirror.secret').read_text().strip(), worker['MIRROR_SECRET'])
        website = (folder / 'website.txt').read_text()
        self.assertIn(worker['GATE_SECRET'], website)
        self.assertNotIn(worker['MEDIA_KEK'], website, 'the master key never goes to the website')
        self.assertNotIn(worker['MIRROR_SECRET'], website)
        # The page to keep reads back as the same key, with the fingerprint the opener shows.
        keep = (folder / 'KEEP-THIS.txt').read_text()
        written = re.search(r'^    ([0-9a-f ]+)$', keep, re.M).group(1)
        self.assertEqual(zdz3d_open.key_bytes(written).hex(), worker['MEDIA_KEK'])
        self.assertIn('fingerprint: ' + zdz3d_open.fingerprint(zdz3d_open.key_bytes(written)), keep)
        self.check_private(folder, screen, worker)

    def test_a_copy_on_paper_can_be_checked(self):
        for name, value_name in (('docs', 'ZDZ_DOCS_KEY'), ('media', 'MEDIA_KEK')):
            _, _, folder = self.make(name, name)
            keep = (folder / 'KEEP-THIS.txt').read_text()
            on_paper = re.search(r'^    (\S.*)$', keep, re.M).group(1)
            noted = re.search(r'fingerprint: ([0-9a-f]{12})', keep).group(1)
            spoiled = on_paper[:-3] + ('0' if on_paper[-3] != '0' else '1') + on_paper[-2:]
            hexadecimal = name == 'media'                       # only there are capitals the same letters
            for typed, same in ((on_paper, True), (on_paper + ' ', True), (on_paper.upper(), hexadecimal), (spoiled, False)):
                out = io.StringIO()
                with contextlib.redirect_stdout(out), mock.patch.object(make_keys.getpass, 'getpass', lambda prompt: typed):
                    self.assertEqual(make_keys.main(['make_keys.py', 'fingerprint']), 0)
                self.assertEqual(noted in out.getvalue(), same, value_name)
                self.assertNotIn(on_paper, out.getvalue())

    def test_the_check_code_proves_a_whole_copy_and_stands_in_no_file(self):
        contract = json.loads((HERE.parent / 'contract-vectors.json').read_text())
        key, want = contract['derived_key']['sealing_key'], contract['history']['check_code']
        said = '%s-%s-%s' % (want[:4], want[4:8], want[8:])
        for typed, right in ((key, True), (' ' + key[:20] + ' ' + key[20:], True), (key.rstrip('='), True),
                             ('B' + key[1:], False), (key[:-5], False), ('', False), ('0' * 64, False)):
            out = io.StringIO()
            with contextlib.redirect_stdout(out), mock.patch.object(make_keys.getpass, 'getpass', lambda prompt: typed):
                make_keys.main(['make_keys.py', 'check-code'])
            self.assertEqual(said in out.getvalue(), right, typed)
            self.assertNotIn(key.rstrip('='), out.getvalue())
        _, screen, folder = self.make('docs')
        written = json.loads((folder / 'worker-secrets.json').read_text())
        code = make_keys.docs_code(re.search(r"ZDZ_DOCS_KEY', '([^']+)'", (folder / 'website.txt').read_text()).group(1))
        self.assertRegex(code, r'^[0-9A-F]{12}$')
        self.assertNotIn(code, (screen + (folder / 'KEEP-THIS.txt').read_text() + str(written)).upper())

    def test_new_every_time_and_never_over_old_ones(self):
        _, _, first = self.make('media', 'one')
        _, _, second = self.make('media', 'two')
        self.assertNotEqual((first / 'worker-secrets.json').read_text(), (second / 'worker-secrets.json').read_text())
        before = (first / 'KEEP-THIS.txt').read_text()
        code, screen, _ = self.make('media', 'one')
        self.assertEqual((code, 'Nothing was made' in screen, (first / 'KEEP-THIS.txt').read_text()), (1, True, before))

    def test_anything_else_shows_the_help(self):
        for args in ([], ['x'], ['docs', 'a', 'b']):
            with contextlib.redirect_stdout(io.StringIO()) as out:
                self.assertEqual(make_keys.main(['make_keys.py'] + args), 2)
            self.assertIn('fingerprints only', out.getvalue())


if __name__ == '__main__':
    unittest.main()
