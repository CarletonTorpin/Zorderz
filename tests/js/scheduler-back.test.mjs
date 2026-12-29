/*
 * Back on a phone with something of the Schedule open over it: the booking sheet, "Which job?", the full editor, its question
 * about a repeating appointment, a day's list, the dictation, a day's hours, and the card of connected calendars. Each closes,
 * the Schedule stays, and the next Back closes the Schedule: one entry in the history each, and none left over. The shell's
 * handler, the kit, and the app's scripts are the ones that ship.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, settle, fromPhp } from './support/schedule-page.mjs';

const PROJECT = '01J8ZQ4T7M0000000000000001';
const WIDGET = fromPhp('widget');
const CARD = '<button id="zsch-conncal-btn">C</button><div class="zsch-w-modal" id="zsch-conncal-modal" hidden><div id="zsch-conncal-list"></div><button id="zsch-conncal-close">x</button><button id="zsch-conncal-done">Done</button></div>';
const DAILY = { id: 9, title: 'Team talk', scope: 'shared', owner_user_id: 3, owner_name: 'Sam Example', participant_ids: [], start_utc: '2026-11-25T15:00:00Z', end_utc: '2026-11-25T16:00:00Z', is_all_day: false, busy_status: 'busy', location: '', body: '', attendees: [], rrule: 'FREQ=DAILY', recurrence_id: '2026-11-25 10:00:00', series_id: 9, is_instance: true };
const people = [{ user_id: 3, name: 'Sam Example', initials: 'SE', me: true, installs: true }];

async function schedule({ data = {}, routes = {}, quick = false } = {}) {
  const p = page({
    app: 'scheduler', width: 390, html: WIDGET.html + CARD, data: { ...WIDGET.page.zschVisits },
    globals: { zschData: { ...WIDGET.page.zschData, viewsV2: '', conncal: { enabled: true, providers: {} }, ...data } },
    routes: {
      '/board*': { success: true, start: '2026-11-23', today: '2026-11-25', days: [{ date: '2026-11-25', label: 'Wed Nov 25' }], people, visits: [], busy: [], hints: [], needs_day: null, can_book: true, can_search: true, can_book_others: true, read_only: false },
      '/team': { success: true, members: [{ user_id: 3, name: 'Sam Example' }] }, '/events?*': { success: true, events: [DAILY] }, '/availability*': { success: true, availability: [] },
      '/book/options*': { success: true, token: 'tok', kind: 'install', origin: { ns: 'project', ref_id: PROJECT }, place: {}, duration_min: 60, hint: null, crew_default: [3], people, can_book_others: true, booked: null, suggested: null },
      '/book/days*': { success: true, days: [{ date: '2026-11-25', label: 'Wed Nov 25', off: false, busy: [] }] }, '/connections': { success: true, accounts: [] },
      'POST /intake': async () => { await settle(quick ? 0 : 4); return { ok: true, token: 'a'.repeat(32), facts: [], prefill: { title: 'Job', owner_id: 3, duration_min: 60 }, suggest: [] }; },
      '/projects/search*': { success: true, available: true, results: [{ id: PROJECT, code: 'P-1001', name: 'Casey Example', address: '', appointment_id: 0 }] }, ...routes,
    },
  });
  p.$('#zsch-widget').box = { top: 10, bottom: 700, height: 690 };
  p.run('kit', 'visits.js', 'book.js', 'schedule-button.js', 'board.js', 'widget.js', 'connections.js');
  await settle(30);
  p.app = () => (p.win.Bridge.currentApp ? p.win.Bridge.currentApp.id : 'home');
  p.month = () => p.press('.zsch-w-tab[data-view="month"]');
  p.day = async () => { await p.month(); await p.press('.zsch-w-cell.is-today'); };
  return p;
}
const shown = (id) => (p) => !!p.$(id) && !p.$(id).hidden;

/** Each thing that lies over the Schedule: how it is opened, whether it is there, and its own button that closes it. */
const OVER = {
  'the booking sheet': [(p) => { p.win.ZSCHBook.open({ ns: 'project', ref: PROJECT }); return settle(); }, (p) => p.win.ZSCHBook.isOpen(), '.zdz-sheet-x'],
  '"Which job?"': [(p) => p.press('[data-bd="book"]'), (p) => p.win.ZSCHBook.isOpen(), '.zdz-sheet-x'],
  'the full editor': [(p) => p.press('#zsch-add'), shown('#zsch-modal'), '#zsch-modal-close'],
  'a day\'s list': [(p) => p.day(), shown('#zsch-day-modal'), '#zsch-day-done'],
  'the dictation': [(p) => p.press('#zsch-dictate'), shown('#zsch-dictate-modal'), '#zsch-dictate-cancel'],
  'the connected calendars': [(p) => p.press('#zsch-conncal-btn'), shown('#zsch-conncal-modal'), '#zsch-conncal-done'],
  'a day\'s hours': [async (p) => {
    await p.press('.zsch-w-tab[data-view="availability"]');
    await p.fire('pointerdown', { pointerId: 1, button: 0, clientX: 5, clientY: 5, pointerType: 'touch' }, p.$('#zsch-avail-grid .zsch-w-cell--avail:not(.is-out)'));
    await settle(30);
  }, (p) => !!p.$('.zsch-de-backdrop'), '.zsch-de-cancel'],
};

for (const [what, [open, there, x]] of Object.entries(OVER)) {
  test('Back closes ' + what + ' and the Schedule stays; the next Back closes the Schedule', async () => {
    const p = await schedule();
    await open(p);
    assert.equal(there(p), true, 'it is open');
    assert.deepEqual(p.entries(), ['home', 'scheduler', 'sheet']);
    await p.back();
    assert.deepEqual([there(p), p.app(), p.entries()], [false, 'scheduler', ['home', 'scheduler']]);

    await open(p);
    assert.equal(there(p), true, 'and it opens again');
    await p.press(x);
    assert.deepEqual([there(p), p.app(), p.entries()], [false, 'scheduler', ['home', 'scheduler']], 'its own button leaves nothing over');
    await p.back();
    assert.deepEqual([p.app(), p.left], ['home', false]);
  });
}

test('from a job to its booking sheet, and from a day\'s list to the editor: one entry goes on', async () => {
  const p = await schedule();
  await p.press('[data-bd="book"]');
  await p.type('.zsch-bk-q', 'casey');
  await p.press('.zsch-bk-job');
  assert.deepEqual([p.$('[data-zsch-book="go"]') !== null, p.entries()], [true, ['home', 'scheduler', 'sheet']]);
  await p.back();
  assert.deepEqual([p.win.ZSCHBook.isOpen(), p.app()], [false, 'scheduler']);

  await p.day();
  await p.press('.zsch-w-dayrow');
  assert.deepEqual([shown('#zsch-day-modal')(p), shown('#zsch-modal')(p), p.entries()], [false, true, ['home', 'scheduler', 'sheet']]);
  await p.press('#zsch-cancel');
  assert.deepEqual([shown('#zsch-modal')(p), p.app(), p.entries()], [false, 'scheduler', ['home', 'scheduler']]);
});

test('"More options": the sheet goes, the editor comes, and Back closes the editor alone, however soon it came', async () => {
  for (const quick of [false, true]) {
    const p = await schedule({ quick });
    p.win.ZSCHBook.open({ ns: 'project', ref: PROJECT });
    await settle();
    await p.press('[data-zdz-schedule-more]');
    await settle(30);
    assert.deepEqual([p.win.ZSCHBook.isOpen(), shown('#zsch-modal')(p)], [false, true]);
    await p.back();
    assert.deepEqual([shown('#zsch-modal')(p), p.app(), p.entries()], [false, 'scheduler', ['home', 'scheduler']]);
  }
});

test('the question about a repeating appointment lies over the editor: Back and Escape close it alone, and nothing is sent', async () => {
  for (const how of ['back', 'escape']) {
    const p = await schedule();
    await p.day();
    await p.press('.zsch-w-dayrow');
    await p.type('#zsch-f-title', 'Another title');
    await p.press('#zsch-save');
    assert.equal(!!p.$('.zsch-scope-ask'), true, 'it is asked');
    if (how === 'back') { await p.back(); } else { await p.key('Escape'); }
    assert.deepEqual([!!p.$('.zsch-scope-ask'), shown('#zsch-modal')(p), p.$('#zsch-f-title').value, p.entries()], [false, true, 'Another title', ['home', 'scheduler', 'sheet']], how);
    assert.equal(p.asked.some((a) => a.method !== 'GET'), false);
    await p.back();
    assert.deepEqual([shown('#zsch-modal')(p), p.app(), p.entries()], [false, 'scheduler', ['home', 'scheduler']]);
  }
});

test('another app opened over the editor: Back is that app\'s, and the editor comes back with what was typed', async () => {
  const p = await schedule();
  await p.press('#zsch-add');
  await p.type('#zsch-f-title', 'Half typed');
  p.win.Bridge.open('media');
  assert.equal(shown('#zsch-modal')(p), false, 'it does not stand over the other app');
  p.win.Bridge.open('scheduler');
  await settle();
  assert.deepEqual([shown('#zsch-modal')(p), p.$('#zsch-f-title').value], [true, 'Half typed']);
  await p.back();
  assert.deepEqual([shown('#zsch-modal')(p), p.app()], [false, 'scheduler']);

  const q = await schedule();
  await q.press('#zsch-conncal-btn');
  q.win.Bridge.open('media');
  assert.equal(shown('#zsch-conncal-modal')(q), false);
  await q.back();
  assert.deepEqual([q.app(), q.entries(), q.left], ['home', ['home'], false], 'nothing is left over');
});
