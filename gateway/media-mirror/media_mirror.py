#!/usr/bin/env python3
"""The business's own copy of what the media gateway stores, on a computer it controls.

Run every ten minutes or so (cron, systemd or launchd: see gateway/README.md), it asks the media gateway for the list of
stored files and fetches each one it does not have yet. It only ever pulls: no port is opened here, and nothing in the
store is changed.

  mode "open"    (the default) the files themselves; this computer's own disk encryption protects them
  mode "sealed"  the bytes as the bucket holds them, and how to open them; only the master key opens them (zdz3d_open.py)

A file deleted from the store moves to deleted/<day>/ and is removed keep_deleted_days later (30). A run fetches nothing that
would leave less than min_free_gb (40) free on the disk, and moves nothing when the store suddenly lists far fewer files than
are here: that is more likely a fault than a decision, so it holds until a person says it is right (release).

  media_mirror.py init      set it up: the gateway's address and the mirror's secret, asked for and not shown
  media_mirror.py run       one pass (what the schedule runs)
  media_mirror.py check     the settings, the gateway's health, and whether it lets this computer in
  media_mirror.py status    the last run, in words; ends with 1 when somebody should look
  media_mirror.py release   after a hold that is right: the next run goes on

Settings and the secret: ~/.config/zorderz-media-mirror/ (config.json, mirror.secret), or ZORDERZ_MIRROR_CONFIG_DIR.
Files, logs and state: ~/zorderz-media-mirror/, or ZORDERZ_MIRROR_HOME. status.json and logs/mirror.jsonl hold fixed words and
numbers only: never a file's name or key, a path, or the secret.

Python 3.9 or newer on macOS or Linux; the standard library only (certifi is used when it is there).
"""
import getpass
import hashlib
import hmac
import http.client
import json
import os
import re
import secrets
import shutil
import ssl
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from datetime import datetime, timezone
from functools import lru_cache
from pathlib import Path

try:
    import fcntl
except ImportError:                       # Windows
    fcntl = None

VERSION = '1.0.0'
AGENT = 'zorderz-media-mirror/' + VERSION
CONFIG_DIR = Path(os.environ.get('ZORDERZ_MIRROR_CONFIG_DIR') or Path.home() / '.config' / 'zorderz-media-mirror')
HOME = Path(os.environ.get('ZORDERZ_MIRROR_HOME') or Path.home() / 'zorderz-media-mirror')
CONFIG_FILE = CONFIG_DIR / 'config.json'
SECRET_FILE = CONFIG_DIR / 'mirror.secret'
DEFAULTS = {'gate_url': '', 'mode': 'open', 'min_free_gb': 40, 'keep_deleted_days': 30, 'max_files_per_run': 200, 'max_run_s': 540}
KEY_RE = re.compile(r'^v1/(\d{4})/(\d{2})/([0-9a-f]{32})\.([a-z0-9]{1,5})\Z')
WORD_RE = re.compile(r'^[a-z_]{1,24}\Z')
CHUNK = 1024 * 1024
HOLD_OVER = 25                            # moving more files than this at once, and more than half of them, is held


def now_iso():
    return datetime.now(timezone.utc).astimezone().isoformat(timespec='seconds')


def write_private(path, text):
    """A small file only this user can read, replaced in one step."""
    tmp = path.with_name(path.name + '.part')
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600)
    with os.fdopen(fd, 'w') as f:
        f.write(text)
        f.flush()
        os.fsync(f.fileno())
    os.replace(tmp, path)


def read_json(path):
    try:
        got = json.loads(path.read_text())
        return got if isinstance(got, dict) else {}
    except (OSError, ValueError):
        return {}


def gate_address(text):
    """The gateway's address when it is one (https, a host, no path), else ''."""
    u = str(text or '').strip().rstrip('/')
    if re.match(r'^https://[A-Za-z0-9.\-]+(:\d+)?\Z', u):
        return u
    # the tests' own stand-in gateway
    return u if os.environ.get('ZORDERZ_MIRROR_TEST') == '1' and re.match(r'^http://127\.0\.0\.1:\d+\Z', u) else ''


def load_config():
    cfg = dict(DEFAULTS)
    cfg.update({k: v for k, v in read_json(CONFIG_FILE).items() if k in DEFAULTS})
    cfg['gate_url'] = gate_address(cfg['gate_url'])
    cfg['mode'] = 'sealed' if cfg.get('mode') == 'sealed' else 'open'
    for k in ('min_free_gb', 'keep_deleted_days', 'max_files_per_run', 'max_run_s'):
        try:
            cfg[k] = max(0, float(cfg[k]) if k == 'min_free_gb' else int(cfg[k]))
        except (TypeError, ValueError):
            cfg[k] = DEFAULTS[k]
    return cfg


def read_secret():
    try:
        s = SECRET_FILE.read_text().strip()
    except OSError:
        return None
    return s if len(s) >= 32 else None


def fingerprint(s):
    """The first 12 of its SHA-256: enough to compare two copies of a secret without showing either."""
    return hashlib.sha256(s.encode()).hexdigest()[:12] if s else ''


class DiskError(OSError):
    """Writing to this computer's disk failed (full, or not allowed): said 'disk', never 'dropped'."""


class GateError(Exception):
    def __init__(self, word, code=0):
        super().__init__(word)
        self.word = word
        self.code = code


class NoRedirect(urllib.request.HTTPRedirectHandler):
    """The gateway never sends anyone elsewhere, so a redirect is refused: a signed request goes to its address only."""

    def redirect_request(self, *args, **kwargs):
        return None


@lru_cache(maxsize=1)
def opener():
    try:
        import certifi
        context = ssl.create_default_context(cafile=certifi.where())
    except ImportError:
        context = ssl.create_default_context()
    return urllib.request.build_opener(NoRedirect, urllib.request.HTTPSHandler(context=context))


def why_refused(e):
    """The gateway's own word for a refusal (its answers are {"error": "<code>"}), else the status number."""
    if e.code == 401:
        return 'unauthorized'
    try:
        word = json.loads(e.read(2048).decode()).get('error', '')
    except (OSError, ValueError, AttributeError, http.client.HTTPException):
        word = ''
    return word if isinstance(word, str) and WORD_RE.match(word) else 'http_%d' % e.code


def why_silent(e):
    """In a few words, why the gateway gave no answer that can be read."""
    if isinstance(e, urllib.error.HTTPError):
        return 'HTTP %d' % e.code
    if isinstance(e, TimeoutError) or isinstance(getattr(e, 'reason', None), TimeoutError):
        return 'timed out'
    if isinstance(e, (ValueError, AttributeError)):
        return 'its answer was not JSON'
    return 'no connection'


def call(cfg, secret, path_q, timeout=60):
    """A signed GET to the gateway's /mirror door: the signature covers the time, a nonce, and the path with its query."""
    t = str(int(time.time()))
    nonce = secrets.token_urlsafe(24)
    sig = hmac.new(secret.encode(), (t + '\n' + nonce + '\nGET\n' + path_q).encode(), hashlib.sha256).hexdigest()
    headers = {'X-Zdz-Time': t, 'X-Zdz-Nonce': nonce, 'X-Zdz-Sig': sig, 'User-Agent': AGENT}
    try:
        return opener().open(urllib.request.Request(cfg['gate_url'] + path_q, headers=headers), timeout=timeout)
    except urllib.error.HTTPError as e:
        raise GateError(why_refused(e), e.code)
    except (urllib.error.URLError, OSError, http.client.HTTPException):
        raise GateError('unreachable')


def list_all(cfg, secret):
    """Every stored file, page by page. Anything that is not clearly the whole list is an error, never a short list."""
    out, after = [], ''
    for _ in range(1000):
        q = '/mirror/list?limit=1000' + ('&after=' + urllib.parse.quote(after, safe='') if after else '')
        try:
            with call(cfg, secret, q) as r:
                j = json.loads(r.read().decode())
        except (OSError, http.client.HTTPException):
            raise GateError('dropped')
        except ValueError:
            raise GateError('bad_answer')                    # an error page instead of the list
        if not isinstance(j, dict) or not j.get('ok') or not isinstance(j.get('objects', []), list):
            raise GateError('bad_answer')
        objs = [o for o in j.get('objects') or [] if isinstance(o, dict)]
        if j.get('more') and not objs:
            raise GateError('bad_answer')                    # "more" with nothing on the page is not the end of the list
        out.extend(objs)
        if not j.get('more'):
            return out
        after = str(objs[-1].get('k', ''))
    raise GateError('too_many')


def place_for(key, mode):
    """Where a stored file goes here. None for a key outside the store's layout: it is never written anywhere."""
    m = KEY_RE.match(key or '')
    if not m:
        return None
    year, month, name, ext = m.groups()
    return HOME / 'files' / year / month / (name + '.' + ext + ('.sealed' if mode == 'sealed' else ''))


def local_index():
    """Every file held here, by its key in the store (from the .json beside each file, which is written last)."""
    found = {}
    base = HOME / 'files'
    if not base.exists():
        return found
    for side in base.rglob('*.json'):
        key = read_json(side).get('k', '')
        f = side.with_suffix('')
        if isinstance(key, str) and KEY_RE.match(key) and f.exists():
            found[key] = f
    return found


def free_gb(path):
    path.mkdir(parents=True, exist_ok=True)
    return shutil.disk_usage(str(path)).free / 1e9


def fetch(cfg, secret, o):
    """One file into place: streamed to a .part beside it, its size checked, then renamed. Answers the bytes written."""
    key, mode = o['k'], cfg['mode']
    dest = place_for(key, mode)
    dest.parent.mkdir(parents=True, exist_ok=True)
    part = dest.with_name(dest.name + '.part')
    want = int(o['c']) if mode == 'sealed' else int(o['n'])
    digest = hashlib.sha256()
    got = 0
    path_q = ('/mirror/raw?k=' if mode == 'sealed' else '/mirror/open?k=') + urllib.parse.quote(key, safe='')
    try:
        f = open(part, 'wb')                                 # this disk first: a failure here is the disk's, not the line's
        try:
            with f, call(cfg, secret, path_q, timeout=300) as r:
                meta = r.headers.get('X-Zdz-Meta') if mode == 'sealed' else None
                while True:
                    chunk = r.read(CHUNK)
                    if not chunk:
                        break
                    try:
                        f.write(chunk)
                        f.flush()                            # so that a full disk is noticed here, for the last piece too
                    except OSError as e:
                        raise DiskError(str(e))
                    digest.update(chunk)
                    got += len(chunk)
                    if got > want:
                        break
                try:
                    os.fsync(f.fileno())
                except OSError as e:
                    raise DiskError(str(e))
        except DiskError:
            raise
        except (OSError, http.client.HTTPException):         # a reset, a stall, a cut
            raise GateError('dropped')
        if got != want:
            raise GateError('short_read')
        side = {'k': key, 'n': int(o['n']), 'c': int(o['c']), 'ct': o.get('ct', ''), 'uploaded': o.get('uploaded', ''),
                'sha256': digest.hexdigest(), 'mode': mode, 'mirrored_at': now_iso(), 'v': VERSION}
        if mode == 'sealed':
            m = json.loads(meta or '{}')
            side['meta'] = {k: m[k] for k in ('v', 'wk', 'iv', 'n', 'bs') if k in m}
            if not side['meta'].get('wk'):
                raise GateError('no_meta')                   # nothing says how to open it: a copy nobody could ever use
        os.replace(part, dest)
        write_private(dest.with_name(dest.name + '.json'), json.dumps(side, indent=1))
        return got
    finally:
        try:
            if part.is_file():
                part.unlink()
        except OSError:
            pass


def write_status(st):
    write_private(HOME / 'status.json', json.dumps(st, indent=1))
    logs = HOME / 'logs'
    logs.mkdir(parents=True, exist_ok=True)
    line = {'ts': st['last_run'], 'op': 'run', 'status': st['status']}
    line.update({k: st.get(k, 0) for k in ('files_new', 'bytes_new', 'deleted', 'files', 'took_ms')})
    with open(logs / 'mirror.jsonl', 'a') as f:
        f.write(json.dumps(line) + '\n')


def purge_deleted(days):
    base = HOME / 'deleted'
    if not base.exists():
        return
    cut = time.strftime('%Y%m%d', time.localtime(time.time() - days * 86400))
    for d in base.iterdir():
        if d.is_dir() and re.match(r'^\d{8}\Z', d.name) and d.name < cut:
            shutil.rmtree(d, ignore_errors=True)


def fetch_new(cfg, secret, objects, here, state, st, started):
    """The files that are not here yet, oldest first, within this run's time, its number of files and the disk's room."""
    listed = {o['k'] for o in objects}
    fails = {k: v for k, v in state.get('fails', {}).items() if k in listed and k not in here}
    # A file that failed three runs running goes after the rest, so that one bad file never holds up the others.
    todo = sorted((o for o in objects if o['k'] not in here), key=lambda o: (fails.get(o['k'], 0) >= 3, str(o.get('uploaded', '')), o['k']))
    for o in todo[: cfg['max_files_per_run']]:
        if time.time() - started > cfg['max_run_s']:
            st['status'] = 'more_next_run'
            break
        try:
            need = (int(o['c']) if cfg['mode'] == 'sealed' else int(o['n'])) / 1e9
            if free_gb(HOME) - need < cfg['min_free_gb']:
                st['status'] = 'paused_low_disk'
                break
            st['bytes_new'] += fetch(cfg, secret, o)
            st['files_new'] += 1
            fails.pop(o['k'], None)
        except (GateError, ValueError, KeyError, TypeError, OSError) as e:
            st['status'] = 'some_failed'
            st['last_error'] = e.word if isinstance(e, GateError) else ('disk' if isinstance(e, OSError) else 'bad_answer')
            fails[o['k']] = fails.get(o['k'], 0) + 1
    state['fails'] = fails
    st['failing'] = sum(1 for v in fails.values() if v >= 3)
    if len(todo) > cfg['max_files_per_run'] and st['status'] == 'ok':
        st['status'] = 'more_next_run'
    return listed


def move_deleted(listed, st):
    """Files the store no longer lists go to deleted/<day>/, unless so many go at once that it looks like a fault."""
    here = local_index()
    gone = [k for k in here if k not in listed]
    release_file = HOME / 'release'                          # a file of its own: a run never writes it, so one typed mid-run is kept
    try:
        released = time.time() - release_file.stat().st_mtime < 86400
    except OSError:
        released = False
    if gone and not released and (not listed or len(gone) > max(HOLD_OVER, len(here) // 2)):
        st['held'] = len(gone)
        if st['status'] == 'ok':
            st['status'] = 'held_mass_delete'
        gone = []
    day = time.strftime('%Y%m%d')
    for k in gone:
        f = here[k]
        dest = HOME / 'deleted' / day / f.relative_to(HOME / 'files')
        dest.parent.mkdir(parents=True, exist_ok=True)
        os.replace(f, dest)
        os.replace(f.with_name(f.name + '.json'), dest.with_name(dest.name + '.json'))
        st['deleted'] += 1
    if released:                                             # used up by this run: a later fault is held again
        try:
            release_file.unlink()
        except OSError:
            pass


def run():
    os.umask(0o077)                                          # what is copied here is for this user only
    HOME.mkdir(parents=True, exist_ok=True)
    lock = open(HOME / '.lock', 'w')
    try:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        lock.close()
        return 0                                             # the last run is still going; it will finish the work
    started = time.time()
    for stale in (HOME / 'files').rglob('*.part') if (HOME / 'files').exists() else []:
        try:
            stale.unlink()                                   # left by a run that was stopped; this run holds the lock
        except OSError:
            pass                                             # that one file fails below, the rest go on
    cfg = load_config()
    st = {'version': VERSION, 'last_run': now_iso(), 'mode': cfg['mode'], 'status': 'ok', 'files_new': 0, 'bytes_new': 0, 'deleted': 0}
    state = read_json(HOME / 'state.json')
    try:
        secret = read_secret()
        if not cfg['gate_url'] or not secret:
            st['status'] = 'not_configured'
            st['why'] = 'no gateway address' if not cfg['gate_url'] else 'no secret'
            return 0
        objects = [o for o in list_all(cfg, secret) if KEY_RE.match(str(o.get('k', '')))]
        listed = fetch_new(cfg, secret, objects, local_index(), state, st, started)
        move_deleted(listed, st)
        purge_deleted(cfg['keep_deleted_days'])
    except GateError as e:
        st['status'] = 'error'
        st['last_error'] = e.word
    except Exception as e:                                   # said in a word, never a message, which can hold a path
        st['status'] = 'error'
        st['last_error'] = 'crash_' + type(e).__name__
    finally:
        try:
            write_private(HOME / 'state.json', json.dumps(state))
        except OSError:
            pass
        held = local_index()
        st['files'] = len(held)
        st['bytes'] = sum(f.stat().st_size for f in held.values())
        st['free_gb'] = round(free_gb(HOME), 1)
        st['took_ms'] = int((time.time() - started) * 1000)
        write_status(st)
        fcntl.flock(lock, fcntl.LOCK_UN)
        lock.close()
    return 0


def release():
    HOME.mkdir(parents=True, exist_ok=True)
    (HOME / 'release').write_text(now_iso() + '\n')
    print('Released: the next run moves what the store no longer lists to deleted/ (kept %d days).' % load_config()['keep_deleted_days'])
    return 0


def init(address=''):
    """The settings and the secret, asked for once. What is there already is kept unless a new value is typed."""
    CONFIG_DIR.mkdir(parents=True, exist_ok=True)
    os.chmod(CONFIG_DIR, 0o700)
    cfg = {**DEFAULTS, **{k: v for k, v in read_json(CONFIG_FILE).items() if k in DEFAULTS}}
    typed = address or input('The media gateway\'s address%s: ' % (' [%s]' % cfg['gate_url'] if cfg['gate_url'] else ' (https://...)'))
    if typed.strip():
        if not gate_address(typed):
            print('That is not an https address of a gateway. Nothing was changed.')
            return 1
        cfg['gate_url'] = gate_address(typed)
    typed = getpass.getpass('MIRROR_SECRET, as set on the gateway (not shown%s): ' % ('; Return keeps the one here' if read_secret() else '')).strip()
    if typed:
        if len(typed) < 32:
            print('A secret has at least 32 characters. Nothing was changed.')
            return 1
        write_private(SECRET_FILE, typed + '\n')
    write_private(CONFIG_FILE, json.dumps(cfg, indent=1) + '\n')
    return check()


def check():
    cfg = load_config()
    secret = read_secret()
    print('media mirror %s' % VERSION)
    print('  files go to:       %s (mode: %s)' % (HOME, cfg['mode']))
    print('  gateway address:   %s' % (cfg['gate_url'] or 'NOT SET (%s)' % CONFIG_FILE))
    print('  secret:            %s' % ('set, fingerprint ' + fingerprint(secret) if secret else 'NOT SET (%s)' % SECRET_FILE))
    if secret and SECRET_FILE.stat().st_mode & 0o077:
        print('                     other users of this computer can read it: chmod 600 %s' % SECRET_FILE)
    print('  free space:        %.0f GB (keeps %g GB free)' % (free_gb(HOME), cfg['min_free_gb']))
    if not cfg['gate_url']:
        return 1
    try:
        # Under our own name, like every other call: Cloudflare can turn away the name Python gives itself.
        with opener().open(urllib.request.Request(cfg['gate_url'] + '/health', headers={'User-Agent': AGENT}), timeout=10) as r:
            h = json.loads(r.read(65536).decode())
        ready = h.get('ready') if isinstance(h.get('ready'), dict) else {}
        print('  gateway:           %s, version %s; %s' % ('ok' if h.get('ok') else 'NOT OK', h.get('version', '?'),
                                                           ', '.join('%s %s' % (k, 'yes' if v else 'NO') for k, v in ready.items())))
    except (OSError, ValueError, AttributeError, http.client.HTTPException) as e:
        print('  gateway:           NOT ANSWERING (%s)' % why_silent(e))
        return 1
    if not secret:
        return 1
    try:
        with call(cfg, secret, '/mirror/list?limit=1') as r:
            json.loads(r.read().decode())
    except (GateError, OSError, ValueError, http.client.HTTPException) as e:
        word = e.word if isinstance(e, GateError) else 'no clear answer'
        print('  this computer:     NOT let in (%s)%s' % (word, ': the secret here and MIRROR_SECRET on the gateway must be the same' if word == 'unauthorized' else ''))
        return 1
    print('  this computer:     let in')
    return 0


WORDS = {
    'not_configured': 'Not set up yet: run  media_mirror.py init.',
    'held_mass_delete': 'Held: the store listed far fewer files than are here (%(held)s would have moved), so nothing was moved. '
                        'If those files were really deleted, run  media_mirror.py release.  If not, look at the gateway and its bucket first.',
    'paused_low_disk': 'Paused: the disk would fall under the space it keeps free.',
    'more_next_run': 'There is more to copy: the next run goes on.',
    'some_failed': 'Some files did not come through; they are tried again next run.',
}


def status():
    s = read_json(HOME / 'status.json')
    if not s:
        print('No run yet.')
        return 1
    print('Last run %s: %s. %d new, %d moved to deleted; %d files here (%.2f GB); %.0f GB free.' % (
        s.get('last_run', '?'), s.get('status', '?'), s.get('files_new', 0), s.get('deleted', 0), s.get('files', 0), s.get('bytes', 0) / 1e9, s.get('free_gb', 0)))
    said = [s.get('status')] + (['held_mass_delete'] if s.get('held') and s.get('status') != 'held_mass_delete' else [])
    for word in said:
        if word in WORDS:
            print('  ' + WORDS[word] % {'held': s.get('held', '?')})
    if s.get('failing'):
        print('  Files that have failed three runs running: %d. They are tried after the rest. The reason is below.' % s['failing'])
    if s.get('why') or s.get('last_error'):
        print('  ' + str(s.get('why') or s.get('last_error')))
    return 0 if s.get('status') in ('ok', 'more_next_run') and not s.get('failing') else 1


def main(argv):
    if fcntl is None:
        print('The media mirror runs on macOS or Linux. On Windows, run it inside the Windows Subsystem for Linux.')
        return 2
    command = argv[1] if len(argv) > 1 else 'run'
    if command == 'init':
        return init(argv[2] if len(argv) > 2 else '')
    known = {'run': run, 'check': check, 'status': status, 'release': release}
    if command not in known:
        print(__doc__)
        return 0 if command in ('help', '-h', '--help') else 2
    return known[command]()


if __name__ == '__main__':
    sys.exit(main(sys.argv))
