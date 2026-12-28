"""Tests for media_mirror.py and zdz3d_open.py. Random bytes only, in a scratch folder; nothing outside it is touched.

    cd gateway/media-mirror && python3 -m unittest test_media_mirror

Most tests talk to a stand-in gateway on 127.0.0.1 that misbehaves on request. The last ones run the real zdz-media-gate.js there
(skipped without Node.js) and open what it sealed (skipped without the "cryptography" package).
"""
import base64
import contextlib
import hashlib
import hmac
import importlib
import io
import json
import os
import shutil
import socket
import struct
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from unittest import mock
from urllib.parse import parse_qs, urlparse

HERE = Path(__file__).resolve().parent
sys.path.insert(0, str(HERE))
VECTORS = json.loads((HERE.parent / 'contract-vectors.json').read_text())
SECRET = 'test-mirror-secret-' + os.urandom(24).hex()

try:
    import cryptography  # noqa: F401
    HAS_CRYPTOGRAPHY = True
except ImportError:
    HAS_CRYPTOGRAPHY = False


def said(fn, *args):
    """What a command prints, and what it ends with."""
    out = io.StringIO()
    with contextlib.redirect_stdout(out):
        code = fn(*args)
    return code, out.getvalue()


class StandInGate:
    def __init__(self):
        self.objects = {}            # key -> dict(plain, sealed, meta, uploaded)
        self.secret = SECRET
        self.cut_short = set()       # answers half the file, and says that is all of it
        self.reset_mid = set()       # drops the connection in the middle of the file
        self.refuse = {}             # key -> the code it answers instead of the file
        self.list_answer = None      # what the list answers instead
        self.redirect_to = None
        self.extra = []
        self.seen = []
        self.health = None           # what /health answers instead: (code, body)

    def put(self, key, data, uploaded):
        sealed = os.urandom(len(data) + 16)
        meta = {'v': '1', 'wk': 'wrapped', 'iv': 'iv', 'n': str(len(data)), 'bs': '65536', 'u': '7'}
        self.objects[key] = {'plain': data, 'sealed': sealed, 'meta': meta, 'uploaded': uploaded}


def handler_for(gate):
    class Handler(BaseHTTPRequestHandler):
        def log_message(self, *args):
            pass

        def answer(self, code, body, headers=()):
            self.send_response(code)
            for name, value in headers:
                self.send_header(name, value)
            self.send_header('Content-Length', str(len(body)))
            self.end_headers()
            self.wfile.write(body)

        def do_GET(self):
            url = urlparse(self.path)
            gate.seen.append((self.headers.get('Host', ''), self.path))
            if self.headers.get('User-Agent', '').startswith('Python-urllib'):   # as Cloudflare can
                return self.answer(403, b'error code: 1010')
            if gate.redirect_to and url.path != '/health':
                return self.answer(302, b'', [('Location', gate.redirect_to)])
            if url.path == '/health' and gate.health:
                return self.answer(*gate.health)
            if url.path == '/health':
                return self.answer(200, json.dumps({'ok': True, 'version': '1.0.0', 'ready': {'bucket': True, 'kek': False}}).encode())
            t, n, s = (self.headers.get('X-Zdz-' + name, '') for name in ('Time', 'Nonce', 'Sig'))
            want = hmac.new(gate.secret.encode(), (t + '\n' + n + '\nGET\n' + self.path).encode(), hashlib.sha256).hexdigest()
            if not t.isdigit() or abs(time.time() - int(t)) > 300 or not hmac.compare_digest(want, s):
                return self.answer(401, b'{"ok":false,"error":"unauthorized"}')
            q = parse_qs(url.query)
            if url.path == '/mirror/list':
                if gate.list_answer is not None:
                    return self.answer(200, gate.list_answer if isinstance(gate.list_answer, bytes) else json.dumps(gate.list_answer).encode())
                keys = [k for k in sorted(gate.objects) if k > q.get('after', [''])[0]]
                page = keys[:min(3, int(q.get('limit', ['500'])[0]))]
                rows = [{'k': k, 'c': len(gate.objects[k]['sealed']), 'n': len(gate.objects[k]['plain']), 'ct': 'video/quicktime',
                         'uploaded': gate.objects[k]['uploaded']} for k in page]
                more = len(keys) > len(page)
                return self.answer(200, json.dumps({'ok': True, 'objects': rows + ([] if more else gate.extra), 'more': more}).encode())
            key = q.get('k', [''])[0]
            o = gate.objects.get(key)
            if not o or key in gate.refuse:
                return self.answer(500 if o else 404, json.dumps({'ok': False, 'error': gate.refuse.get(key, 'not_found')}).encode())
            raw = url.path == '/mirror/raw'
            data = o['sealed'] if raw else o['plain']
            if key in gate.cut_short:
                data = data[: len(data) // 2]
            if key in gate.reset_mid:
                self.send_response(200)
                self.send_header('Content-Length', str(len(data)))
                self.end_headers()
                self.wfile.write(data[: len(data) // 3])
                self.wfile.flush()
                self.connection.setsockopt(socket.SOL_SOCKET, socket.SO_LINGER, struct.pack('ii', 1, 0))   # a hard reset
                self.connection.close()
                return None
            return self.answer(200, data, [('X-Zdz-Meta', json.dumps(o['meta']))] if raw else [])
    return Handler


class MirrorTest(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.tmp, ignore_errors=True)
        umask = os.umask(0o022)
        self.addCleanup(os.umask, umask)
        env = {'ZORDERZ_MIRROR_HOME': str(self.tmp / 'home'), 'ZORDERZ_MIRROR_CONFIG_DIR': str(self.tmp / 'config'), 'ZORDERZ_MIRROR_TEST': '1',
               'no_proxy': '*', 'NO_PROXY': '*'}
        patched = mock.patch.dict(os.environ, env)
        patched.start()
        self.addCleanup(patched.stop)
        self.gate = StandInGate()
        self.server = ThreadingHTTPServer(('127.0.0.1', 0), handler_for(self.gate))
        self.server.handle_error = lambda *args: None
        threading.Thread(target=self.server.serve_forever, kwargs={'poll_interval': 0.01}, daemon=True).start()
        self.addCleanup(self.server.server_close)
        self.addCleanup(self.server.shutdown)
        import media_mirror
        self.mm = importlib.reload(media_mirror)
        self.home = self.mm.HOME
        self.mm.CONFIG_DIR.mkdir()
        self.mm.write_private(self.mm.SECRET_FILE, SECRET + '\n')
        self.settings()
        self.files = {}
        for i, size in enumerate([1, 65536, 65537, 300000, 2 * 1024 * 1024 + 7]):
            key = 'v1/2026/01/%032x.%s' % (i + 1, 'mov' if i % 2 else 'ply')
            self.files[key] = os.urandom(size)
            self.gate.put(key, self.files[key], '2026-01-15T18:00:%02d.000Z' % (10 - i))
        self.oldest = sorted(self.files)[4]                          # the last by name is the first by time

    def settings(self, **over):
        cfg = {'gate_url': 'http://127.0.0.1:%d' % self.server.server_address[1], 'min_free_gb': 0, **over}
        self.mm.CONFIG_FILE.write_text(json.dumps(cfg))

    def run_once(self):
        self.assertEqual(self.mm.run(), 0)
        return json.loads((self.home / 'status.json').read_text())

    def test_every_file_is_fetched_once_and_nothing_private_is_logged(self):
        st = self.run_once()
        self.assertEqual((st['status'], st['files_new'], st['files']), ('ok', 5, 5))
        for key, data in self.files.items():
            f = self.mm.place_for(key, 'open')
            side = json.loads(f.with_name(f.name + '.json').read_text())
            self.assertEqual(f.read_bytes(), data)
            self.assertEqual((side['k'], side['n'], side['sha256'], side['mode']), (key, len(data), hashlib.sha256(data).hexdigest(), 'open'))
            self.assertEqual(f.stat().st_mode & 0o077, 0, 'for this user only')
        log = (self.home / 'logs' / 'mirror.jsonl').read_text()
        self.assertEqual({k: json.loads(log)[k] for k in ('op', 'status', 'files_new')}, {'op': 'run', 'status': 'ok', 'files_new': 5})
        for text in (log, (self.home / 'status.json').read_text()):
            for private in [SECRET, str(self.home)] + [k.split('/')[-1][:32] for k in self.files]:
                self.assertNotIn(private, text)
        self.gate.seen.clear()
        st = self.run_once()
        self.assertEqual((st['status'], st['files_new'], st['files']), ('ok', 0, 5))
        self.assertFalse([p for _, p in self.gate.seen if not p.startswith('/mirror/list')], 'nothing is asked for twice')

    def test_the_signature_is_the_one_in_the_test_vectors(self):
        sent = {}
        v = VECTORS['signed'][2]
        with mock.patch.object(self.mm.time, 'time', lambda: float(VECTORS['time'])), \
                mock.patch.object(self.mm.secrets, 'token_urlsafe', lambda n: VECTORS['nonce']), \
                mock.patch.object(self.mm, 'opener', lambda: mock.Mock(open=lambda req, timeout: sent.update(req.header_items()))):
            self.mm.call({'gate_url': 'https://media-gate.example.workers.dev'}, VECTORS['secret'], v['over'].split('\n')[1])
        self.assertEqual(sent['X-zdz-sig'], v['sig'])
        self.assertEqual((sent['X-zdz-time'], sent['X-zdz-nonce']), (VECTORS['time'], VECTORS['nonce']))

    def test_the_sealed_mode_keeps_the_bytes_as_stored_and_how_to_open_them(self):
        self.settings(mode='sealed')
        self.assertEqual(self.run_once()['files'], 5)
        for key in self.files:
            f = self.mm.place_for(key, 'sealed')
            self.assertTrue(f.name.endswith('.sealed'))
            self.assertEqual(f.read_bytes(), self.gate.objects[key]['sealed'])
            meta = json.loads(f.with_name(f.name + '.json').read_text())['meta']
            self.assertEqual(sorted(meta), ['bs', 'iv', 'n', 'v', 'wk'])

    def test_a_sealed_copy_that_nothing_could_open_is_not_kept(self):
        self.settings(mode='sealed')
        self.gate.objects[self.oldest]['meta'] = {'v': '1'}
        st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], st['files']), ('some_failed', 'no_meta', 4))

    def test_a_deleted_file_is_kept_aside_for_a_while(self):
        self.run_once()
        gone = sorted(self.files)[2]
        del self.gate.objects[gone]
        old = self.home / 'deleted' / '20200101'
        old.mkdir(parents=True)
        (old / 'x').write_text('x')
        st = self.run_once()
        self.assertEqual((st['deleted'], st['files']), (1, 4))
        self.assertFalse(self.mm.place_for(gone, 'open').exists())
        moved = list((self.home / 'deleted').rglob(gone.split('/')[-1]))
        self.assertEqual([m.read_bytes() for m in moved], [self.files[gone]])
        self.assertTrue(moved[0].with_name(moved[0].name + '.json').exists())
        self.assertFalse(old.exists(), 'and its day goes when its time is over')

    def test_a_disk_that_would_get_too_full_is_left_alone(self):
        self.settings(min_free_gb=10 ** 9)
        st = self.run_once()
        self.assertEqual((st['status'], st['files_new'], st['files']), ('paused_low_disk', 0, 0))
        code, words = said(self.mm.status)
        self.assertEqual(code, 1)
        self.assertIn('Paused', words)

    def test_a_wrong_secret_is_said_and_nothing_is_fetched(self):
        self.gate.secret = 'another-secret-another-secret-another'
        st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], st['files']), ('error', 'unauthorized', 0))
        code, words = said(self.mm.check)
        self.assertEqual(code, 1)
        self.assertIn('NOT let in', words)
        self.assertIn(hashlib.sha256(SECRET.encode()).hexdigest()[:12], words)
        self.assertNotIn(SECRET, words)

    def test_check_says_what_is_set_and_who_can_read_the_secret(self):
        code, words = said(self.mm.check)
        self.assertEqual(code, 0)
        self.assertIn('let in', words)
        self.assertIn('gateway:           ok', words, 'it says its own name: the one Python gives itself can be turned away')
        self.assertIn('kek NO', words, 'what the gateway itself still lacks is shown too')
        self.assertNotIn('chmod', words)
        self.mm.SECRET_FILE.chmod(0o644)
        self.assertIn('chmod 600', said(self.mm.check)[1])
        for answer, why in (((503, b''), 'HTTP 503'), ((200, b'<html>'), 'its answer was not JSON'), ((200, b'[1]'), 'its answer was not JSON')):
            self.gate.health = answer
            code, words = said(self.mm.check)
            self.assertEqual((code, 'NOT ANSWERING (%s)' % why in words), (1, True), words)
        self.gate.health = None
        self.server.shutdown()
        self.server.server_close()
        self.assertIn('NOT ANSWERING (no connection)', said(self.mm.check)[1])
        self.assertEqual(self.mm.why_silent(self.mm.urllib.error.URLError(TimeoutError())), 'timed out')

    def test_a_download_that_stops_leaves_nothing_behind_and_is_tried_again(self):
        for trouble in (self.gate.cut_short, self.gate.reset_mid):
            shutil.rmtree(self.home, ignore_errors=True)
            trouble.add(self.oldest)
            st = self.run_once()
            self.assertEqual((st['status'], st['files']), ('some_failed', 4), 'the others are still copied')
            self.assertFalse(self.mm.place_for(self.oldest, 'open').exists())
            self.assertEqual(list(self.home.rglob('*.part')), [])
            trouble.clear()
            self.assertEqual(self.run_once()['status'], 'ok')
            self.assertEqual(self.mm.place_for(self.oldest, 'open').read_bytes(), self.files[self.oldest])

    def test_a_file_that_keeps_failing_goes_last(self):
        self.gate.refuse[self.oldest] = 'wrong_key'
        self.settings(max_files_per_run=1)                           # so that it stands in the way of all the others
        for _ in range(3):
            st = self.run_once()
        self.assertEqual((st['files'], st['failing'], st['last_error']), (0, 1, 'wrong_key'), 'the gateway\'s own word is kept')
        for _ in range(4):
            st = self.run_once()
        self.assertEqual((st['files'], st['failing']), (4, 1), 'it no longer holds up the rest')
        self.assertEqual(said(self.mm.status)[0], 1)

    def test_a_disk_error_on_one_file_does_not_stop_the_rest(self):
        blocker = self.mm.place_for(self.oldest, 'open')
        blocker = blocker.with_name(blocker.name + '.part')
        blocker.mkdir(parents=True)                                  # a folder where the file must go
        (blocker / 'x').write_text('x')
        st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], st['files']), ('some_failed', 'disk', 4))

    def test_a_disk_that_fills_up_in_the_middle_is_the_disk_s_fault_not_the_line_s(self):
        real = open

        def filling_up(path, mode='r', *args, **kwargs):
            f = real(path, mode, *args, **kwargs)
            if 'b' in mode:
                self.addCleanup(f.close)
                return mock.MagicMock(write=mock.Mock(side_effect=OSError(28, 'No space left on device')))
            return f
        with mock.patch.object(self.mm, 'open', filling_up, create=True):
            st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], st['files']), ('some_failed', 'disk', 0))
        self.assertEqual(list(self.home.rglob('*.part')), [])

    def test_a_crash_is_said_in_a_word_never_in_its_own(self):
        with mock.patch.object(self.mm, 'purge_deleted', mock.Mock(side_effect=RuntimeError('at /private/path'))):
            st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], st['files']), ('error', 'crash_RuntimeError', 5))
        self.assertNotIn('/private/path', (self.home / 'logs' / 'mirror.jsonl').read_text() + json.dumps(st))

    def test_a_name_outside_the_layout_is_never_written(self):
        names = ['../../evil.sh', 'v1/2026/01/../../x.mov', 'v1/2026/01/' + 'a' * 32 + '.mov\n']
        self.gate.extra = [{'k': k, 'c': 10, 'n': 10} for k in names] + ['x', {}]
        st = self.run_once()
        self.assertEqual((st['status'], st['files']), ('ok', 5), 'not even tried')
        self.assertEqual([p for p in self.tmp.rglob('*') if p.name in ('evil.sh', 'x.mov')], [])
        self.assertIsNone(self.mm.place_for('../../evil.sh', 'open'))

    def test_a_list_that_is_not_one_changes_nothing(self):
        self.run_once()
        for answer in (b'<html>an error page</html>', {'ok': True, 'objects': [], 'more': True}, {'ok': False}, [], {'ok': True, 'objects': 'x'}):
            self.gate.list_answer = answer
            st = self.run_once()
            self.assertEqual((st['status'], st['last_error'], st['files']), ('error', 'bad_answer', 5), answer)

    def test_far_fewer_files_than_before_is_held_until_a_person_says_so(self):
        self.run_once()
        for key in sorted(self.files)[:2]:                           # two of five: ordinary deletes
            del self.gate.objects[key]
        st = self.run_once()
        self.assertEqual((st['status'], st['deleted'], st['files']), ('ok', 2, 3))
        nothing = {'ok': True, 'objects': [], 'more': False}
        self.gate.list_answer = nothing
        st = self.run_once()
        self.assertEqual((st['status'], st['held'], st['files']), ('held_mass_delete', 3, 3))
        code, words = said(self.mm.status)
        self.assertEqual((code, 'release' in words, 'Held' in words), (1, True, True))
        # Released while a run is already going: the run that is going does not use it up.
        real = self.mm.purge_deleted
        with mock.patch.object(self.mm, 'purge_deleted', lambda days: (real(days), said(self.mm.release))):
            self.assertEqual(self.run_once()['status'], 'held_mass_delete')
        st = self.run_once()
        self.assertEqual((st['status'], st['deleted'], st['files']), ('ok', 3, 0))
        # And it is used up by the run that applied it: a later fault is held again.
        self.gate.list_answer = None
        self.run_once()
        self.gate.list_answer = nothing
        self.assertEqual(self.run_once()['status'], 'held_mass_delete')

    def test_many_deletes_are_held_only_beyond_half_of_a_real_number(self):
        for i in range(60):
            self.gate.put('v1/2026/02/%032x.mov' % i, b'x', '2026-02-01T00:00:00.000Z')
        self.assertEqual(self.run_once()['files'], 65)
        for i in range(32):                                          # 32 of 65: half, not more
            del self.gate.objects['v1/2026/02/%032x.mov' % i]
        self.assertEqual(self.run_once()['deleted'], 32)
        for key in sorted(self.gate.objects)[:27]:
            del self.gate.objects[key]
        st = self.run_once()
        self.assertEqual((st['status'], st['held']), ('held_mass_delete', 27))

    def test_a_hold_is_said_beside_another_trouble(self):
        self.home.mkdir()
        st = {'last_run': 'x', 'status': 'some_failed', 'held': 5}
        (self.home / 'status.json').write_text(json.dumps(st))
        self.assertIn('Held', said(self.mm.status)[1])

    def test_not_set_up(self):
        self.mm.SECRET_FILE.unlink()
        st = self.run_once()
        self.assertEqual((st['status'], st['why'], st['files']), ('not_configured', 'no secret', 0))
        self.settings(gate_url='http://media-gate.example.com')
        self.assertEqual(self.run_once()['why'], 'no gateway address', 'plain http is no address')
        self.assertEqual(said(self.mm.status)[0], 1)

    def test_only_one_run_at_a_time(self):
        self.home.mkdir()
        with open(self.home / '.lock', 'w') as other:
            self.mm.fcntl.flock(other, self.mm.fcntl.LOCK_EX)
            self.assertEqual(self.mm.run(), 0)
        self.assertFalse((self.home / 'status.json').exists())

    def test_a_signed_request_is_never_sent_on_to_another_address(self):
        elsewhere = StandInGate()
        other = ThreadingHTTPServer(('127.0.0.1', 0), handler_for(elsewhere))
        threading.Thread(target=other.serve_forever, kwargs={'poll_interval': 0.01}, daemon=True).start()
        self.addCleanup(other.server_close)
        self.addCleanup(other.shutdown)
        self.gate.redirect_to = 'http://127.0.0.1:%d/mirror/list' % other.server_address[1]
        st = self.run_once()
        self.assertEqual((st['status'], st['last_error'], elsewhere.seen), ('error', 'http_302', []))

    def test_setting_up_asks_once_and_keeps_the_secret_private(self):
        shutil.rmtree(self.mm.CONFIG_DIR)
        address = 'http://127.0.0.1:%d' % self.server.server_address[1]
        with mock.patch('builtins.input', lambda prompt: address + '/'), mock.patch.object(self.mm.getpass, 'getpass', lambda prompt: SECRET + '\n'):
            code, words = said(self.mm.init)
        self.assertEqual(code, 0, words)
        self.assertNotIn(SECRET, words)
        self.assertEqual(self.mm.read_secret(), SECRET)
        self.assertEqual((self.mm.SECRET_FILE.stat().st_mode & 0o777, self.mm.CONFIG_DIR.stat().st_mode & 0o777), (0o600, 0o700))
        self.assertEqual(json.loads(self.mm.CONFIG_FILE.read_text())['gate_url'], address)
        # Again, pressing Return twice: everything stays.
        with mock.patch('builtins.input', lambda prompt: ''), mock.patch.object(self.mm.getpass, 'getpass', lambda prompt: ''):
            self.assertEqual(said(self.mm.init)[0], 0)
        for typed, secret in (('ftp://x', ''), ('', 'short')):
            with mock.patch('builtins.input', lambda prompt: typed), mock.patch.object(self.mm.getpass, 'getpass', lambda prompt: secret):
                self.assertEqual(said(self.mm.init)[0], 1)
        self.assertEqual((self.mm.read_secret(), self.mm.load_config()['gate_url']), (SECRET, address))


@unittest.skipUnless(shutil.which('node'), 'needs Node.js')
class WholeChainTest(unittest.TestCase):
    """The real zdz-media-gate.js seals files, the mirror fetches them over HTTP, and the opener opens the sealed copies with
    nothing but the master key and the .json beside them."""

    @classmethod
    def setUpClass(cls):
        cls.dir = Path(tempfile.mkdtemp())
        cls.addClassCleanup(shutil.rmtree, cls.dir, ignore_errors=True)
        cls.gate = subprocess.Popen(['node', '--no-warnings', str(HERE.parent / 'media-gate' / 'serve-local.mjs'), '--samples'], stdout=subprocess.PIPE,
                                    stderr=subprocess.PIPE, text=True)
        cls.addClassCleanup(cls.stop)
        line = cls.gate.stdout.readline()
        if not line:
            raise unittest.SkipTest('this Node cannot run the gateway: ' + cls.gate.stderr.read()[-300:])
        cls.made = json.loads(line)
        (cls.dir / 'key.txt').write_text(' '.join(cls.made['MEDIA_KEK'][i:i + 4] for i in range(0, 64, 4)) + '\n')   # as on paper

    @classmethod
    def stop(cls):
        cls.gate.terminate()
        cls.gate.communicate(timeout=10)

    def mirrored(self, mode):
        """The folder of files after one run of the mirror, as a schedule runs it."""
        home, config = self.dir / mode, self.dir / (mode + '-config')
        if not home.exists():
            config.mkdir()
            (config / 'config.json').write_text(json.dumps({'gate_url': 'http://127.0.0.1:%d' % self.made['port'], 'mode': mode, 'min_free_gb': 0}))
            (config / 'mirror.secret').write_text(self.made['MIRROR_SECRET'])
            env = {**os.environ, 'ZORDERZ_MIRROR_HOME': str(home), 'ZORDERZ_MIRROR_CONFIG_DIR': str(config), 'ZORDERZ_MIRROR_TEST': '1', 'no_proxy': '*', 'NO_PROXY': '*'}
            for command in ('check', 'run'):
                r = subprocess.run([sys.executable, str(HERE / 'media_mirror.py'), command], env=env, capture_output=True, text=True, timeout=60)
                self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        st = json.loads((home / 'status.json').read_text())
        self.assertEqual((st['status'], st['files']), ('ok', len(self.made['samples'])))
        return home / 'files'

    def test_the_mirror_fetches_what_the_gateway_stores(self):
        files = self.mirrored('open')
        for s in self.made['samples']:
            data = (files / s['k'][3:]).read_bytes()
            self.assertEqual((len(data), hashlib.sha256(data).hexdigest()), (s['n'], s['sha256']))

    def open(self, sealed, out='out', key_file='key.txt'):
        return subprocess.run([sys.executable, str(HERE / 'zdz3d_open.py'), str(sealed), str(self.dir / out), '--key-file', str(self.dir / key_file)],
                              capture_output=True, text=True, timeout=60)

    @unittest.skipUnless(HAS_CRYPTOGRAPHY, 'needs the cryptography package')
    def test_a_sealed_copy_opens_with_the_key_alone(self):
        files = self.mirrored('sealed')
        for s in self.made['samples']:
            sealed = files / (s['k'][3:] + '.sealed')
            self.assertNotEqual(hashlib.sha256(sealed.read_bytes()).hexdigest(), s['sha256'])
            r = self.open(sealed)
            self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
            self.assertEqual(hashlib.sha256((self.dir / 'out').read_bytes()).hexdigest(), s['sha256'])
        # Called without the name to write to, it says how to be called and touches nothing.
        r = subprocess.run([sys.executable, str(HERE / 'zdz3d_open.py'), str(sealed)], capture_output=True, text=True, stdin=subprocess.DEVNULL, timeout=60)
        self.assertEqual((r.returncode, 'zdz3d_open.py <file>.sealed <out file>' in r.stdout + r.stderr, 'Traceback' in r.stderr), (2, True, False))
        # The key as base64 is the same key.
        raw = bytes.fromhex(self.made['MEDIA_KEK'])
        (self.dir / 'key.b64').write_text(base64.b64encode(raw).decode())
        self.assertEqual(self.open(sealed, key_file='key.b64').returncode, 0)

    @unittest.skipUnless(HAS_CRYPTOGRAPHY, 'needs the cryptography package')
    def test_nothing_is_written_for_a_wrong_key_or_a_copy_that_was_touched(self):
        sealed = self.mirrored('sealed') / (self.made['samples'][3]['k'][3:] + '.sealed')
        (self.dir / 'wrong.txt').write_text(os.urandom(32).hex())
        (self.dir / 'short.txt').write_text('abcd')
        kept = self.dir / 'kept'
        kept.write_text('here before')
        for key_file in ('wrong.txt', 'short.txt'):
            r = self.open(sealed, 'kept', key_file)
            self.assertEqual(r.returncode, 1)
            self.assertNotIn((self.dir / key_file).read_text(), r.stdout + r.stderr)
        self.assertIn(hashlib.sha256((self.dir / 'wrong.txt').read_bytes()).hexdigest()[:12], self.open(sealed, 'kept', 'wrong.txt').stdout, 'which key was typed')
        whole, side = sealed.read_bytes(), sealed.with_name(sealed.name + '.json').read_text()
        block = 65536 + 16
        changed = bytearray(whole)
        changed[block + 5] ^= 1
        fewer = json.loads(side)
        fewer['meta']['n'] = str(2 * 65536)
        touched = {'one bit changed': (bytes(changed), side), 'cut short': (whole[:-1], side), 'a block missing': (whole[:block] + whole[2 * block:], side),
                   'longer': (whole + b'x', side), 'blocks swapped': (whole[block:2 * block] + whole[:block] + whole[2 * block:], side),
                   'blocks cut off the end and the length lowered to match': (whole[:2 * block], json.dumps(fewer))}
        for why, (data, beside) in touched.items():
            (self.dir / 't.sealed').write_bytes(data)
            (self.dir / 't.sealed.json').write_text(beside)
            self.assertEqual(self.open(self.dir / 't.sealed', 'kept').returncode, 1, why)
        self.assertEqual(kept.read_text(), 'here before', 'a failed try never touches what was there')
        self.assertEqual(list(self.dir.glob('*.part')), [])


if __name__ == '__main__':
    unittest.main()
