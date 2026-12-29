#!/usr/bin/env python3
"""Makes the secrets that a gateway and the website share. On this computer only: nothing is sent anywhere.

  make_keys.py docs  [folder]     the documents gateway: its signing secret, and the key the website seals with
  make_keys.py media [folder]     the media gateway: its signing secret, the mirror's secret, and the master key
  make_keys.py fingerprint        only says the fingerprint of a key you type (it is not shown): is the copy on paper right?
  make_keys.py check-code         only says the check code of the documents key (ZDZ_DOCS_KEY) as you type it from a copy of
                                  yours: the website asks for that code before it turns the history of your billing on

The first two make a new folder that only you can open (in your home folder unless you name one; not on a synced Desktop), holding:

  worker-secrets.json   for the Worker:   npx wrangler secret bulk worker-secrets.json,  or paste each value in the dashboard
  website.txt           for the website:  the lines for wp-config.php
  KEEP-THIS.txt         the one key that must never be lost: into a password manager, and onto paper
  mirror.secret         (media) for the computer that keeps the copy: media_mirror.py init asks for it

On the screen there are fingerprints only (the first 12 of a value's SHA-256), which are safe to write down: compare them with
the ones the website, the mirror and zdz3d_open.py show. Delete the folder once every value is in its place.
"""
import base64
import getpass
import hashlib
import json
import os
import re
import secrets
import sys
import time
from pathlib import Path


def fingerprint(value):
    return hashlib.sha256(value.encode()).hexdigest()[:12]


def docs():
    gate = secrets.token_hex(32)
    key = base64.b64encode(secrets.token_bytes(32)).decode()
    return {
        'values': {'GATE_SECRET': gate, 'ZDZ_DOCS_KEY': key},
        'worker': {'GATE_SECRET': gate},
        'website': [('ZDZ_DOCS_GATE_URL', 'https://<your documents gateway>'), ('ZDZ_DOCS_GATE_SECRET', gate), ('ZDZ_DOCS_KEY', key)],
        'keep': ('ZDZ_DOCS_KEY', key, 'The website seals every customer\'s name, address, lines and notes with this key before they reach the store.\n'
                 'Without it nothing in the store can be read again. It belongs on the website, and never on the gateway.'),
    }


def media():
    gate, mirror, master = secrets.token_hex(32), secrets.token_hex(32), secrets.token_hex(32)
    return {
        'values': {'GATE_SECRET': gate, 'MIRROR_SECRET': mirror, 'MEDIA_KEK': master},
        'worker': {'GATE_SECRET': gate, 'MIRROR_SECRET': mirror, 'MEDIA_KEK': master},
        'website': [('ZDZ_MEDIA_GATE_URL', 'https://<your media gateway>'), ('ZDZ_MEDIA_GATE_SECRET', gate)],
        'keep': ('MEDIA_KEK', ' '.join(master[i:i + 4] for i in range(0, 64, 4)), 'The master key: every stored file is locked with it. Without it none of them opens again.\n'
                 'It is 64 letters, 0-9 and a-f only; the spaces do not matter. Never put another one on the gateway once files\n'
                 'are stored: the files stored before would no longer open.'),
        'mirror': mirror,
    }


def write(path, text):
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, 'w') as f:
        f.write(text)


def check_copy():
    """The fingerprint of a key as somebody typed it from paper: spaces are left out, and hex may be in capitals."""
    typed = re.sub(r'\s+', '', getpass.getpass('The key (not shown): '))
    if re.fullmatch(r'[0-9a-fA-F]{64}', typed):
        typed = typed.lower()
    print('%d characters, fingerprint %s' % (len(typed), fingerprint(typed)))
    return 0


def docs_code(typed):
    """The check code of a documents key: '' when it is not a whole key. It is no fingerprint and stands in no file made here, on
    purpose: only somebody who has the whole key in hand can say it, and it cannot be turned back into the key."""
    try:
        key = base64.b64decode(typed + '=' * (-len(typed) % 4), validate=True)
    except ValueError:
        return ''
    return hashlib.sha256(b'zdz-docs-key-check|' + base64.b64encode(key)).hexdigest()[:12].upper() if len(key) == 32 else ''


def check_code():
    code = docs_code(re.sub(r'\s+', '', getpass.getpass('ZDZ_DOCS_KEY, from your copy (not shown): ')))
    if not code:
        print('That is not a whole documents key (44 characters, the last one is =). Look at your copy again.')
        return 1
    print('This is a whole key. Its check code is %s-%s-%s.' % (code[:4], code[4:8], code[8:]))
    print('Do the same with your other copy: the two codes must be the same.')
    return 0


def main(argv):
    makers = {'docs': docs, 'media': media}
    if argv[1:] == ['fingerprint']:
        return check_copy()
    if argv[1:] == ['check-code']:
        return check_code()
    if len(argv) not in (2, 3) or argv[1] not in makers:
        print(__doc__)
        return 2
    name = argv[1]
    folder = Path(argv[2]) if len(argv) == 3 else Path.home() / ('zorderz-%s-gateway-keys-%s' % (name, time.strftime('%Y%m%d-%H%M%S')))
    try:
        folder.mkdir(mode=0o700)          # a new folder only: earlier keys are never written over
    except OSError as e:
        print('Could not make %s (%s). Nothing was made.' % (folder, e.strerror))
        return 1
    made = makers[name]()
    key_name, key_text, why = made['keep']
    write(folder / 'worker-secrets.json', json.dumps(made['worker'], indent=2) + '\n')
    write(folder / 'website.txt', 'Lines for wp-config.php, above "That\'s all, stop editing":\n\n'
          + ''.join("define( '%s', '%s' );\n" % line for line in made['website']))
    write(folder / 'KEEP-THIS.txt', '%s\n\n    %s\n\nfingerprint: %s\n\n%s\n' % (key_name, key_text, fingerprint(made['values'][key_name]), why))
    if 'mirror' in made:
        write(folder / 'mirror.secret', made['mirror'] + '\n')
    print('Made in %s:' % folder)
    for f in sorted(folder.iterdir()):
        print('  ' + f.name)
    print('Fingerprints (safe to write down):')
    for value_name, value in made['values'].items():
        print('  %-14s %s' % (value_name, fingerprint(value)))
    print('Keep %s in a password manager and on paper. Delete the folder once every value is in its place.' % key_name)
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
