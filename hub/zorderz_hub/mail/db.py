"""The index file (mail.sqlite): schema, connections, small helpers.

One writer at a time (the import, or a command at the hub computer) and any number of readers (the hub's request
threads), which is what WAL gives us. Every reader opens its own short connection.
"""
import json
import os
import sqlite3
import time
import urllib.parse
from pathlib import Path

SCHEMA_VERSION = 1
TOKENIZE = "porter unicode61 remove_diacritics 2"

SCHEMA = """
CREATE TABLE IF NOT EXISTS meta (k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS sources (
    id INTEGER PRIMARY KEY, path TEXT UNIQUE, size INTEGER, head TEXT, imported_to INTEGER DEFAULT 0,
    seen INTEGER DEFAULT 0, added INTEGER DEFAULT 0, duplicates INTEGER DEFAULT 0, failed INTEGER DEFAULT 0,
    started TEXT, finished TEXT);
CREATE TABLE IF NOT EXISTS messages (
    id INTEGER PRIMARY KEY,
    source_id INTEGER NOT NULL, offset INTEGER NOT NULL, length INTEGER NOT NULL,
    msgid TEXT, dedupe TEXT UNIQUE, thread TEXT, in_reply_to TEXT,
    ts INTEGER, date_utc TEXT, date_local TEXT,
    from_addr TEXT, from_name TEXT, subject TEXT, subject_norm TEXT,
    direction TEXT DEFAULT 'received',
    labels TEXT, lab_sent INTEGER DEFAULT 0, junk INTEGER DEFAULT 0, draft INTEGER DEFAULT 0, chat INTEGER DEFAULT 0,
    automated INTEGER DEFAULT 0,
    n_to INTEGER DEFAULT 0, n_att INTEGER DEFAULT 0, words INTEGER DEFAULT 0,
    body TEXT, own TEXT, who TEXT, files TEXT, flags TEXT);
CREATE INDEX IF NOT EXISTS messages_ts ON messages(ts);
CREATE INDEX IF NOT EXISTS messages_from ON messages(from_addr);
CREATE INDEX IF NOT EXISTS messages_thread ON messages(thread);
CREATE INDEX IF NOT EXISTS messages_msgid ON messages(msgid);
CREATE TABLE IF NOT EXISTS recipients (message_id INTEGER NOT NULL, addr TEXT, name TEXT, role TEXT);
CREATE INDEX IF NOT EXISTS recipients_addr ON recipients(addr);
CREATE INDEX IF NOT EXISTS recipients_msg ON recipients(message_id);
CREATE TABLE IF NOT EXISTS attachments (
    id INTEGER PRIMARY KEY, message_id INTEGER NOT NULL, part INTEGER, filename TEXT, mime TEXT, size INTEGER,
    sha256 TEXT, inline INTEGER DEFAULT 0, text TEXT, text_state TEXT);
CREATE INDEX IF NOT EXISTS attachments_msg ON attachments(message_id);
CREATE TABLE IF NOT EXISTS people (
    addr TEXT PRIMARY KEY, name TEXT, domain TEXT, kind TEXT, label TEXT,
    first_ts INTEGER, last_ts INTEGER, n_from INTEGER DEFAULT 0, n_to INTEGER DEFAULT 0, n_auto INTEGER DEFAULT 0);
CREATE INDEX IF NOT EXISTS people_kind ON people(kind);
CREATE TABLE IF NOT EXISTS party_rules (pattern TEXT PRIMARY KEY, kind TEXT, label TEXT, set_at TEXT);
CREATE TABLE IF NOT EXISTS known_customers (addr TEXT PRIMARY KEY);
CREATE VIRTUAL TABLE IF NOT EXISTS msg_fts USING fts5(
    subject, own, body, who, files, content='messages', content_rowid='id', tokenize='%s');
CREATE VIRTUAL TABLE IF NOT EXISTS att_fts USING fts5(
    filename, text, content='attachments', content_rowid='id', tokenize='%s');
""" % (TOKENIZE, TOKENIZE)


class NoArchive(Exception):
    """There is no index file yet (nothing was imported)."""


def connect(path, write=False):
    path = Path(path)
    if not write:
        if not path.exists():
            raise NoArchive(str(path))
        # read-only, so a reader can never change the index; the path is quoted (a space, a "?" or a "#" in a folder
        # name would otherwise be read as part of the address)
        con = sqlite3.connect("file:" + urllib.parse.quote(str(path.resolve())) + "?mode=ro", uri=True, timeout=15,
                              check_same_thread=False)
    else:
        new = not path.exists()
        con = sqlite3.connect(str(path), timeout=60, check_same_thread=False)
        con.execute("PRAGMA journal_mode=WAL")
        con.execute("PRAGMA synchronous=NORMAL")
        con.executescript(SCHEMA)
        if new:
            set_meta(con, "schema", SCHEMA_VERSION)
            set_meta(con, "created", now_iso())
            con.commit()
        _private(path)
    con.row_factory = sqlite3.Row
    con.create_function("fold", 1, _fold, deterministic=True)
    return con


def _fold(text):
    """SQLite's own lower() knows only a to z; this is for a name with other letters in it (search.low)."""
    return None if text is None else str(text).casefold()


def _private(path):
    for p in (path, Path(str(path) + "-wal"), Path(str(path) + "-shm")):
        try:
            if p.exists():
                os.chmod(p, 0o600)
        except OSError:
            pass


def now_iso():
    return time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())


def set_meta(con, k, v):
    con.execute("INSERT INTO meta(k, v) VALUES(?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v",
                (k, json.dumps(v, ensure_ascii=False)))


def get_meta(con, k, default=None):
    try:
        row = con.execute("SELECT v FROM meta WHERE k = ?", (k,)).fetchone()
    except sqlite3.Error:
        return default
    if row is None:
        return default
    try:
        return json.loads(row[0])
    except (TypeError, ValueError):
        return default

