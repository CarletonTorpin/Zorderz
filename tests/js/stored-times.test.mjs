/**
 * The times the scripts print. An app stores a time in UTC, or in the site's own time, and says no zone with it; the script
 * that shows it knows which. The phone here is in Chicago, on the evening of December 31, when it is January 1 in UTC.
 */
process.env.TZ = 'America/Chicago';
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

const NOW = Date.UTC(2027, 0, 1, 1, 20);   // 7:20 p.m. on December 31 in Chicago
const ZONE = { 'America/Chicago': -360, 'Asia/Tokyo': 540 };

/** Functions of a script, cut out by their names, on a clock that stands still. */
function from(file, names, globals = {}) {
  const src = readFileSync(new URL('../../' + file, import.meta.url), 'utf8');
  const code = names.map((name) => {
    const m = new RegExp('^([\\t ]*)function ' + name + '\\(', 'm').exec(src);
    assert.ok(m, file + ' has ' + name + '()');
    return src.slice(m.index, src.indexOf('\n' + m[1] + '}\n', m.index) + m[1].length + 2);
  }).join('\n');
  class At extends Date {
    constructor(...a) { super(...(a.length ? a : [NOW])); }
    static now() { return NOW; }
  }
  const ctx = { Date: At, String, Number, Math, isNaN, isFinite, parseInt, ...globals };
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(code, ctx);
  return ctx;
}
const plain = (s) => String(s).replace(/[\u202f\u00a0]/g, ' ');

test('the clock of this test is the one it says', () => {
  assert.equal(new Date(NOW).getTimezoneOffset(), 360);
  assert.equal(new Date(NOW).getDate(), 31);
});

test('Leads: a stored time is UTC', () => {
  const L = from('zorderz-apps/apps/leads/assets/js/widget.js', ['dayText', 'tlAgo', 'noteDay', 'lgTime'], { zdzData: { locale: 'en-US' } });
  assert.equal(L.tlAgo('2027-01-01 01:19:30'), 'just now');
  assert.equal(L.tlAgo('2026-12-31 22:20:00'), '3h ago');
  assert.equal(L.tlAgo('2026-12-31T16:20:00-06:00'), '3h ago', 'one that names its zone');
  assert.equal(plain(L.lgTime('2027-01-01 01:14:00')), 'Dec 31, 7:14 PM');
  assert.equal(plain(L.noteDay('2027-01-01T01:14:00Z')), 'Dec 31, 2026');
  assert.equal(L.noteDay('2027-01-01'), '2027-01-01', 'a day is a day everywhere');
});

test('Jobs: a finish photo says the hour this phone shows', () => {
  const J = from('zorderz-apps/apps/jobs/assets/js/widget.js', ['wallClock']);
  assert.equal(J.wallClock(new Date(NOW)), '2026-12-31 19:20:00');
});

test('Jobs: today and tomorrow are the days of the hour that is shown', () => {
  const J = from('zorderz-apps/apps/jobs/assets/js/widget.js', ['parseUtc', 'dayNo', 'jobDayGroup'], { Intl });
  const at = (utc, tz) => J.jobDayGroup({ status: 'open', scheduled_appt_id: 7, scheduled_start_utc: utc, scheduled_tz: tz }).key;
  assert.equal(at('2027-01-01 04:00:00', 'America/Chicago'), 'today');       // 10 p.m. this evening
  assert.equal(at('2027-01-01 17:00:00', 'America/Chicago'), 'tomorrow');
  assert.equal(at('2027-01-01 03:00:00', 'Asia/Tokyo'), 'today', 'noon on January 1 in Tokyo, where it is January 1');
  assert.equal(at('2026-12-31 14:00:00', 'Asia/Tokyo'), 'overdue', 'the evening of December 31 there is over');
  assert.equal(at('2027-01-01 04:00:00', ''), 'today', 'no zone kept: this phone\'s');
});

test('the galleries: a photo\'s time is the site\'s, also on a phone in another zone', () => {
  for (const file of ['camera/assets/js/widget.js', 'media/assets/js/media.js', 'sketch/assets/js/widget.js']) {
    const names = file.startsWith('media') ? ['parseDate', 'siteNow', 'timeAgo'] : ['siteNow', 'timeAgo'];
    for (const [zone, stored] of [['America/Chicago', '2026-12-31 19:15:00'], ['Asia/Tokyo', '2027-01-01 10:15:00']]) {
      const g = from('zorderz-apps/apps/' + file, names, { zdzData: { siteOffsetMin: ZONE[zone] } });
      assert.equal(g.timeAgo(stored), '5m ago', file + ', a site in ' + zone);
    }
    assert.equal(from('zorderz-apps/apps/' + file, names).timeAgo('2026-12-31 19:15:00'), '5m ago', file + ', where the page does not say the zone');
  }
});

test('Route Planner: a drive, a note, and a route sent are shown on this phone\'s clock', () => {
  const R = from('zorderz-apps/apps/route-planner/assets/app.js', ['stamp']);
  assert.equal(plain(R.stamp('2027-01-01 01:14:00')), 'Dec 31, 7:14 PM');
  assert.equal(plain(R.stamp('2027-01-01T01:14:00Z')), 'Dec 31, 7:14 PM');
  assert.equal(R.stamp(''), '');
});

test('Prep: a leftover is as old as it is', () => {
  const P = from('zorderz-apps/apps/prep/assets/js/leftovers-admin.js', ['madeAt']);
  assert.equal(plain(P.madeAt('2027-01-01 01:14:00')), 'Dec 31, 2026, 7:14 PM');
});

test('Dot Plot: which day is today is the server\'s to say, never the phone\'s', () => {
  const js = readFileSync(new URL('../../zorderz-apps/apps/dotplot/assets/js/widget.js', import.meta.url), 'utf8');
  assert.ok(!/new Date\(\s*\)/.test(js), 'no date of the phone\'s own');
});
