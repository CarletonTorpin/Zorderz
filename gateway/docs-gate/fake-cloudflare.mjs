/**
 * Stand-ins for the two Cloudflare services zdz-docs-gate uses, for its tests and for serve-local.mjs: a D1 database over
 * Node's own SQLite, and an R2 bucket over a Map. In memory only, no network, no packages.
 *
 * They can also misbehave on purpose. A test sets one of these and the next statement or file obeys:
 *
 *   db.before = (sql) => { … }     runs just before each statement: change a row (another request landing in between) or throw
 *   db.after  = (sql) => { … }     runs just after it took effect: throw, and the answer is lost although the change was made
 *   bucket.hold = promise          the next put stores its file and then waits for the promise
 *   bucket.failPut, bucket.throwOn (a Set of keys whose reads throw)
 */
import { DatabaseSync } from 'node:sqlite';

const readsRows = (sql) => /^\s*(SELECT|WITH|PRAGMA)\b/i.test(sql) || /\bRETURNING\b/i.test(sql);

class FakeStatement {
  constructor(d1, sql, params = []) {
    this.d1 = d1;
    this.sql = sql;
    this.params = params;
  }

  bind(...params) {
    for (const v of params) {
      // D1 refuses undefined. Booleans are refused here too, so that a column is always written as 0 or 1 on purpose.
      if (v === undefined || typeof v === 'boolean') {
        throw new Error("D1_TYPE_ERROR: Type '" + typeof v + "' not supported");
      }
    }
    return new FakeStatement(this.d1, this.sql, params);
  }

  _go() {
    if (this.d1.before) {
      this.d1.before(this.sql);
    }
    const st = this.d1.sqlite.prepare(this.sql);
    let out;
    if (readsRows(this.sql)) {
      out = { success: true, results: st.all(...this.params).map((r) => ({ ...r })), meta: { changes: 0 } };
    } else {
      const r = st.run(...this.params);
      out = { success: true, results: [], meta: { changes: Number(r.changes), last_row_id: Number(r.lastInsertRowid) } };
    }
    if (this.d1.after && !this.d1.inBatch) {
      this.d1.after(this.sql);
    }
    return out;
  }

  async first(column) {
    const row = this._go().results[0];
    return row === undefined ? null : column ? row[column] : row;
  }

  async all() {
    return this._go();
  }

  async run() {
    return this._go();
  }
}

export class FakeD1 {
  constructor() {
    this.sqlite = new DatabaseSync(':memory:');
    this.before = null;
    this.after = null;
    this.inBatch = false;
  }

  prepare(sql) {
    return new FakeStatement(this, sql);
  }

  /** One transaction: every statement or none, as D1 does it. */
  async batch(statements) {
    this.sqlite.exec('BEGIN');
    this.inBatch = true;
    const out = [];
    try {
      for (const s of statements) {
        out.push(s._go());
      }
      this.sqlite.exec('COMMIT');
    } catch (e) {
      this.sqlite.exec('ROLLBACK');
      throw e;
    } finally {
      this.inBatch = false;
    }
    if (this.after) {
      for (const s of statements) {
        this.after(s.sql);
      }
    }
    return out;
  }

  /** For tests: rows straight from the database, past the Worker. */
  rows(sql, ...params) {
    return this.sqlite.prepare(sql).all(...params).map((r) => ({ ...r }));
  }

  /** For tests: a change made straight in the database. Answers how many rows it touched. */
  exec(sql, ...params) {
    return Number(this.sqlite.prepare(sql).run(...params).changes);
  }
}

export class FakeBucket {
  constructor() {
    this.files = new Map();
    this.failPut = false;
    this.hold = null;
    this.throwOn = new Set();
  }

  async put(key, value) {
    if (this.failPut) {
      throw new Error('the bucket is down');
    }
    this.files.set(key, String(value));
    if (this.hold) {
      const wait = this.hold;
      this.hold = null;
      await wait;
    }
    return {};
  }

  async get(key) {
    if (this.throwOn.has(key)) {
      throw new Error('the bucket had an internal error');
    }
    if (!this.files.has(key)) {
      return null;
    }
    const value = this.files.get(key);
    return { text: async () => value };
  }

  async delete(key) {
    this.files.delete(key);
  }
}
