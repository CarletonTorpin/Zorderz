/*
 * The home screen before anything has been opened (zorderz/assets/js/app.js): the "Suggested" apps are the head of the
 * role's own list (ZDZ_For_You, filter zdz_for_you_defaults), and a role with no tile set has no strip of numbers.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { read } from './support/privacy-view-dom.mjs';

function lift(src, name) {
  const i = src.indexOf('\nfunction ' + name + '(');
  assert.ok(i !== -1, 'no function ' + name);
  return src.slice(i + 1, src.indexOf('\n}', i) + 2);
}

function run(names, ctx) {
  const src = read('zorderz/assets/js/app.js');
  ctx.window = ctx;
  vm.createContext(ctx);
  vm.runInContext(names.map((n) => lift(src, n)).join('\n'), ctx);
  return ctx;
}

test('the suggested apps are the first four of what the role opens at work', () => {
  const work = ['jobs', 'scheduler', 'zdz-camera', 'zdz-notes', 'hours'];
  const c = run(['zdzForYouData', 'zdzStartApps'], { zdzData: { forYou: { hours: {}, work, off: [] } } });
  assert.deepEqual([...c.zdzStartApps()], work.slice(0, 4));
  c.zdzData.forYou = null;   // the shared device has no list
  assert.deepEqual([...c.zdzStartApps()], []);
});

test('a role with a tile set gets its strip, a role without one gets none', () => {
  const drawn = [], el = { style: { display: '' } };
  const c = run(['renderQuickStats', 'zdzKpiSetFor'], {
    state: { role: 'zdz_sales' }, document: { getElementById: () => el },
    zdzKpiDrawSet: (e, set) => { e.style.display = ''; drawn.push(set); }, zdzKpiStoredOrder: () => null,
  });
  c.renderQuickStats();
  for (const role of ['zdz_general', 'subscriber']) {
    c.state.role = role;
    c.renderQuickStats();
    assert.equal(el.style.display, 'none', role);
  }
  c.state.role = 'zdz_owner';
  c.renderQuickStats();
  assert.deepEqual([drawn, el.style.display], [['sales', 'company'], '']);
});
