#!/usr/bin/env python3
"""Opens a sealed media file with the master key alone: no Cloudflare, no gateway, no website.

For the day the gateway is gone and only sealed copies are left (the mirror's "sealed" mode), and to try that day out now:
a backup that has never been opened is a hope.

  zdz3d_open.py <file>.sealed <out file> [--key-file <path>]     the key is asked for, and not shown, when no file is given

The key is MEDIA_KEK as it was made and written down: 64 hex letters, spaces allowed, or base64 of 32 bytes. How the file was
sealed is in the .json beside it (the mirror writes it). For a file taken straight out of the bucket, write one yourself from
the object's custom metadata: {"k": "<the object's key>", "meta": {"v": "1", "wk": "...", "iv": "...", "n": "...", "bs": "65536"}}.

The layout is zdz-media-gate's version 1: blocks of 64 KiB, each AES-256-GCM under the file's own key (unwrapped with the
master key, AES-KW), with the block's number and the file's name and length bound into it. A block that was changed, moved or
taken from another file does not open, nor does a file that was cut short; then nothing is written.

Needs the "cryptography" package:  python3 -m pip install cryptography
"""
import base64
import getpass
import hashlib
import json
import os
import re
import sys
from pathlib import Path

BS = 65536
TAG = 16


def b64(text):
    s = re.sub(r'\s+', '', str(text)).replace('-', '+').replace('_', '/')
    return base64.b64decode(s + '=' * (-len(s) % 4))


def key_bytes(text):
    """The master key as it was written down: 64 hex letters with or without spaces, or base64 of 32 bytes. b'' if neither."""
    h = re.sub(r'\s+', '', str(text))
    if re.fullmatch(r'[0-9a-fA-F]{64}', h):
        return bytes.fromhex(h)
    try:
        raw = b64(h)
    except ValueError:
        return b''
    return raw if len(raw) == 32 else b''


def fingerprint(key):
    """The first 12 of the SHA-256 of the key's 64 hex letters: what make_keys.py showed when the key was made."""
    return hashlib.sha256(key.hex().encode()).hexdigest()[:12]


def open_file(sealed, out, key):
    """Writes the opened file, or raises. Answers its length."""
    from cryptography.hazmat.primitives.ciphers.aead import AESGCM
    from cryptography.hazmat.primitives.keywrap import aes_key_unwrap
    side = json.loads(Path(str(sealed) + '.json').read_text())
    meta, name = side.get('meta') or {}, side['k']
    if str(meta.get('v')) != '1' or int(meta.get('bs', 0)) != BS:
        raise ValueError('not a version 1 sealed file')
    n = int(meta['n'])
    file_key = AESGCM(aes_key_unwrap(key, b64(meta['wk'])))
    iv = b64(meta['iv'])[:8]
    done = 0
    with open(sealed, 'rb') as f, open(out, 'wb') as w:
        i = 0
        while done < n:
            block = f.read(min(BS, n - done) + TAG)
            plain = file_key.decrypt(iv + i.to_bytes(4, 'big'), block, ('zdz3d|v1|%s|%d|%d' % (name, i, n)).encode())
            w.write(plain)
            done += len(plain)
            i += 1
        if f.read(1):
            raise ValueError('longer than it says')
    return done


def main(argv):
    args = list(argv[1:])
    key_file = None
    if '--key-file' in args:
        at = args.index('--key-file')
        key_file = args[at + 1] if at + 1 < len(args) else ''
        del args[at:at + 2]
    if key_file == '' or len(args) != 2:
        print(__doc__)
        return 2
    text = Path(key_file).read_text() if key_file else getpass.getpass('The master key, MEDIA_KEK (not shown; spaces are fine): ')
    key = key_bytes(text)
    if not key:
        print('That is not a whole key (64 hex letters). Nothing written.')
        return 1
    try:
        import cryptography  # noqa: F401
    except ImportError:
        print('The "cryptography" package is missing:  python3 -m pip install cryptography')
        return 1
    part = args[1] + '.part'
    try:
        n = open_file(args[0], part, key)
        os.replace(part, args[1])
    except Exception as e:                # a wrong key, a changed block, no .json beside it: say so, and leave nothing half-written
        Path(part).unlink(missing_ok=True)
        print('Could not open it (%s). Nothing written. The key typed has the fingerprint %s: compare it with the one noted when the '
              'keys were made.' % (type(e).__name__, fingerprint(key)))
        return 1
    print('Opened: %d bytes.' % n)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
