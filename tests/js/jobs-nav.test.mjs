// The Jobs button of the bottom bar: there for whoever has Jobs, and not on the shared device. WordPress hands a
// script's settings over as text, so "no" arrives as "" and "yes" as "1".
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const src = fs.readFileSync(new URL('../../zorderz-apps/apps/jobs/assets/js/nav.js', import.meta.url), 'utf8');

function added(nav) {
  const bar = { items: [], querySelector: () => null, appendChild(b) { this.items.push(b); } };
  const el = () => ({ setAttribute() {}, addEventListener() {}, querySelector: () => ({}) });
  const win = { zjobNav: nav, location: { search: '' } };
  const doc = { querySelector: () => bar, createElement: el, addEventListener() {}, removeEventListener() {} };
  vm.runInNewContext(src, { window: win, document: doc, setTimeout() {}, URLSearchParams });
  return bar.items.length > 0;
}

test('the shared device has no Jobs button, everybody else has', () => {
  assert.equal(added({ canSeeJobs: '' }), false);
  assert.equal(added({ canSeeJobs: false }), false);
  assert.equal(added({ canSeeJobs: '1' }), true);
  assert.equal(added({ canSeeJobs: true }), true);
  assert.equal(added({}), true, 'a page that says nothing keeps it; the server decides');
});

test('a link to a Project waits for the app\'s panel, and opens it once', () => {
  const run = (panel, search) => {
    const opened = [];
    const on = {};
    const win = { zjobNav: { canSeeJobs: '1' }, location: { search }, openApp: (id) => opened.push([id, win.zjobOpenProject && win.zjobOpenProject.id, win.zjobOpenProject && win.zjobOpenProject.at]) };
    const doc = { querySelector: (q) => (q.includes('data-app-id="projects"') ? panel : null), addEventListener: (t, f) => { (on[t] = on[t] || []).push(f); }, removeEventListener: (t, f) => { on[t] = on[t].filter((x) => x !== f); } };
    vm.runInNewContext(src, { window: win, document: doc, setTimeout() {}, URLSearchParams });
    const early = opened.length;
    for (let i = 0; i < 2; i++) { (on.zdz_widgets_rendered || []).slice().forEach((f) => f()); }
    return [early, opened];
  };
  const id = '01J8ZQ4T7M0000000000000001';
  assert.deepEqual(run(null, '?zprj=' + id + '&at=orders'), [0, [['projects', id, 'orders']]], 'not before the panel is there');
  assert.deepEqual(run({}, '?zprj=' + id), [1, [['projects', id, '']]]);
  assert.deepEqual(run(null, ''), [0, []]);
});
