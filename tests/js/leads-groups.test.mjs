/**
 * The Leads page script: lead groups, the call log, and working leads while a search runs.
 *
 *   node --test tests/js/leads-groups.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { bootLeads } from './support/leads-dom.mjs';

const RIGHTS = ['can_generate_test', 'can_generate_full', 'view_batch_history', 'can_mark_contacted', 'view_contact_info', 'can_sync_nutshell'];
const ADMIN = { userId: 1, isLeadAdmin: true, features: RIGHTS };
const SELLER = { userId: 2, isLeadAdmin: false, isRepMode: true, features: RIGHTS };

const lead = (id, more = {}) => ({
  id, batch_id: 41, first_name: 'Casey', last_name: 'Blake ' + id, email: `c${id}@example.com`, phone: '555-0100', city: 'Springfield', score: 80,
  purchase_summary: 'Bought 4 widgets', purchase_history: '[]', contact_status: 'pending', nutshell_lead_id: '', callback_on: null, ...more,
});
const group = (more = {}) => ({
  id: 41, premise: 'Widgets · Springfield', is_test: 0, owner_user_id: 2, owner_name: 'Jordan', filed_at: '2026-03-02 17:14:00', total: 2, open: 1, contacted: 1, skipped: 0,
  closed: false, view: 'all', how: { emailed: 0, calls: 0, skipped: 0, callbacks: 0, text: 'Nothing yet' }, ...more,
});
const batch = (id, more = {}) => ({
  id, batch_tag: 'FULL · Everyone · #' + id, status: 'complete', is_test: 0, assigned_label: 'Everyone', total_leads: 3, contacted_count: 0, created_at: '2026-03-02 17:00:00',
  filed: false, premise: '', owner_name: '', can_file: true, can_delete: true, ...more,
});

/** A page with one group (41, Jordan's) and one search to file (42). */
function boot(data, answers = {}) {
  return bootLeads({
    data,
    answers: {
      zl_widget_summary: { ready_to_email: 3, not_contacted: 4, new_this_week: 5, contacted_this_week: 1 },
      zl_widget_batches: { batches: [batch(41, { filed: true, premise: 'Widgets · Springfield', owner_name: 'Jordan', can_file: false }), batch(42)] },
      zl_groups_list: { scope: 'mine', groups: [group()], unfiled: [{ id: 42, batch_tag: 'FULL · Everyone · #42', status: 'complete', total_leads: 3, created_at: '2026-03-02 17:30:00' }] },
      zl_group_leads: {
        group: group(),
        leads: [
          lead(1, { assigned_user_id: 2, assigned_name: 'Jordan', ns_state: 'queued', last_event: { at: '2026-03-02 17:14:00', actor_name: 'Alex', detail: 'Assigned to Jordan by Alex' } }),
          lead(2, { assigned_user_id: 3, assigned_name: 'Sam', contact_status: 'contacted', ns_state: 'failed' }),
        ],
      },
      zl_get_batch_leads: p => ({ batch: { id: +p.batch_id, status: 'complete', filed_at: null }, leads: [lead(4, { batch_id: 42 }), lead(5, { batch_id: 42 }), lead(6, { batch_id: 42 })], can_file: true, suggested_premise: 'Check-ins' }),
      zl_get_assignable_users: { users: [{ id: 2, name: 'Jordan', can_own_group: true }, { id: 3, name: 'Sam', can_own_group: true }, { id: 4, name: 'Robin', can_own_group: false }] },
      zl_file_group: { group_id: 42, filed: 3, dropped: 0, already: 0, crm: 'queued', premise: 'Check-ins', owner_name: 'Alex' },
      zl_update_contact_status: { updated: true, writeback: {}, group: '' },
      zl_log_call: p => ({ logged: true, outcome: p.outcome, lead: { id: +p.lead_id, contact_status: 'contacted', callback_on: p.callback_on || '' }, group: '' }),
      ...answers,
    },
  });
}
const RUNNING = { batch_id: 90, pct: 20, step: 'enrich', status: 'running', stalled: false, dead_after_s: 600, message: 'Enriching 11 customers...', warnings: [] };
const held = (page, selector) => page.$$(selector).map(b => b.disabled);

test('a lead admin sees Mine and All, the searches to file and the groups', async () => {
  const page = boot(ADMIN);
  await page.settle();
  assert.deepEqual(page.$$('.zl-lg-mode').map(b => b.textContent), ['Mine', 'All'], 'the flags arrive as "1" and "", and are read as such');
  assert.equal(page.text('.zl-lg-unfiled-tag'), 'FULL · Everyone · #42');
  assert.equal(page.text('.zl-lg-row-premise'), 'Widgets · Springfield');
  assert.match(page.text('.zl-lg-row-meta'), /^Jordan · 1 to contact · 1 done · /);
  assert.equal(page.$('.zl-lg-row-how'), null, 'nothing has happened yet, so nothing is said about how it went');
  page.set('zl_groups_list', { groups: [group({ how: { calls: 2, text: '2 calls (2 no answer)' }, closed: true })], unfiled: [] });
  await page.click('[data-lg-scope="all"]');
  assert.equal(page.sent('zl_groups_list').at(-1).scope, 'all');
  assert.equal(page.text('.zl-lg-row-how'), 'How it went: 2 calls (2 no answer)');
  assert.match(page.text('.zl-lg-row-meta'), /Closed$/);
  assert.deepEqual(page.$$('.zl-lg-mode').map(b => b.getAttribute('aria-pressed')), ['false', 'true']);
});

test('a salesperson sees their own groups, and files only to themselves', async () => {
  const page = boot(SELLER, { zl_get_assignable_users: { fail: 'Unauthorized' } });
  await page.settle();
  assert.equal(page.$$('.zl-lg-mode').length, 0);
  assert.deepEqual(page.sent('zl_groups_list').map(p => p.scope), ['mine']);
  await page.click('[data-lg-pick="42"]');
  assert.equal(page.$('.zl-lg-pick-owner'), null, 'no Assign to');
  await page.click('.zl-lg-file');
  assert.deepEqual(Object.keys(page.sent('zl_file_group')[0]).sort(), ['action', 'batch_id', 'lead_ids', 'nonce', 'premise']);
  assert.equal(page.sent('zl_get_assignable_users').length, 0);
});

test('for a Privacy View account only its own is asked for', async () => {
  const page = boot({ ...ADMIN, userId: 7, pv: true });
  await page.settle();
  await page.launch({ appId: 'leads', view: 'my-leads' });
  assert.equal(page.$$('.zl-lg-mode').length, 0);
  assert.ok(page.sent('zl_groups_list').every(p => p.scope === 'mine'));
  assert.equal(page.sent('zl_my_leads').length, 0);
});

test('picking: every lead ticked, a name from the server, no way to work a lead yet; then it is filed', async () => {
  const page = boot(ADMIN, { zl_file_group: { group_id: 42, filed: 2, dropped: 1, already: 0, crm: 'queued', premise: 'Check-ins', owner_name: 'Jordan' } });
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.tick(100);
  assert.deepEqual(page.doc.scrolls, ['zl-lg-pickhost:start'], 'it opens above the list, and is brought into view');
  assert.equal(page.$('#zl-lg-pickhost .zl-lg-premise').value, 'Check-ins');
  assert.equal(page.text('.zl-lg-pick-n'), '3 of 3 picked');
  assert.equal(page.$$('.zl-lg-pickcard .zl-lc-name').length, 3);
  assert.equal(page.$$('.zl-lg-pickcard .zl-lc-actions, .zl-lg-pickcard .zl-lc-panel').length, 0, 'no Email, Call, Contacted or Skip on a lead being picked');
  assert.deepEqual(page.$$('.zl-lg-pick-owner option').map(o => o.textContent), ['Me', 'Jordan', 'Sam'], 'who can own a group: people who can open the app');
  await page.choose('.zl-lg-pick-cb[value="5"]', false);
  assert.equal(page.text('.zl-lg-pick-n'), '2 of 3 picked');
  assert.equal(page.$$('.zl-lg-pickcard')[1].classList.contains('is-off'), true);
  page.type('.zl-lg-premise', '  Bought last summer ');
  await page.choose('.zl-lg-pick-owner', '2');
  await page.click('.zl-lg-file');
  const sent = page.sent('zl_file_group')[0];
  assert.deepEqual([sent.batch_id, sent.lead_ids, sent.premise, sent.owner_user_id], ['42', '[4,6]', 'Bought last summer', '2']);
  assert.equal(page.text('.zl-lg-done span'), '✓ Filed to Jordan’s Jobs · Check-ins');
  await page.click('.zl-lg-open-filed');
  assert.equal(page.sent('zl_group_leads')[0].group_id, '42');
});

test('picking none files nothing; Tick all and Untick all', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.click('.zl-lg-pick-toggle');
  assert.deepEqual([page.text('.zl-lg-pick-n'), page.text('.zl-lg-pick-toggle')], ['0 of 3 picked', 'Tick all']);
  await page.click('.zl-lg-file');
  assert.equal(page.text('.zl-lg-pick .zl-lg-msg'), 'Tick at least one lead to work.');
  assert.equal(page.sent('zl_file_group').length, 0);
  await page.click('.zl-lg-pick-toggle');
  assert.equal(page.text('.zl-lg-pick-n'), '3 of 3 picked');
});

test('without the Jobs app it is filed to a person, and nothing speaks of Jobs', async () => {
  const page = boot({ ...ADMIN, jobs: false });
  await page.settle();
  assert.equal(page.text('.zl-btn-file-jobs'), 'File the group');
  await page.click('[data-lg-pick="42"]');
  assert.equal(page.text('.zl-lg-file'), 'File the group');
  await page.click('.zl-lg-file');
  assert.equal(page.text('.zl-lg-done span'), '✓ Filed to you · Check-ins');
  assert.doesNotMatch(page.$('#zl-widget-wrap').textContent, /Jobs/);
});

test('one pick panel per search: opening it in the batch\'s row closes the one in the list', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.click('.zl-btn-file-jobs[data-batch-id="42"]');
  assert.deepEqual(page.$$('.zl-lg-pick').map(p => p.parentNode.id), ['zl-batch-leads-42']);
  assert.deepEqual([page.$('#zl-lg-pickhost').hidden, page.$('#zl-lg-pickhost').innerHTML], [true, '']);
  await page.click('.zl-lg-file');
  assert.equal(page.text('#zl-batch-leads-42 .zl-lg-done span'), '✓ Filed to your Jobs · Check-ins');
  assert.equal(page.$('.zl-btn-file-jobs[data-batch-id="42"]'), null, 'its row has nothing to file any more');
  await page.click('.zl-btn-delete-batch[data-batch-id="42"]');
  assert.match(page.text('#zl-modal-box'), /filed as a lead group/);
});

test('filed meanwhile on another screen: shown filed, with its group', async () => {
  const page = boot(ADMIN, { zl_file_group: { fail: { message: 'This search is filed already.', filed: true } } });
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  page.set('zl_get_batch_leads', { batch: { id: 42, status: 'complete', filed_at: '2026-03-02 18:00:00', premise: 'Filed elsewhere', owner_name: 'Sam', owner_user_id: 3 }, leads: [], can_file: false });
  await page.click('.zl-lg-file');
  assert.equal(page.text('#zl-lg-pickhost .zl-lg-done span'), 'Filed to Sam’s Jobs · Filed elsewhere');
  assert.ok(page.$('#zl-lg-pickhost .zl-lg-open-filed'));
});

test('the filed line says how many leads were left out', async () => {
  const page = boot(ADMIN, { zl_file_group: { group_id: 42, filed: 1, dropped: 0, already: 2, crm: 'queued', premise: 'Check-ins', owner_name: 'Alex' } });
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.click('.zl-lg-file');
  assert.equal(page.text('.zl-lg-done-note'), '2 leads were left out: already in another open group or given out recently.');
});

test('a refused filing is said where it was pressed, and can be pressed again', async () => {
  const page = boot(ADMIN, { zl_file_group: { fail: 'Every picked lead is already in another open group or was given out recently, so nothing was filed.' } });
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.click('.zl-lg-file');
  assert.match(page.text('.zl-lg-pick .zl-lg-msg'), /^Every picked lead/);
  assert.deepEqual(held(page, '.zl-lg-file'), [false]);
});

test('File waits for its own request only, and is sent once', async () => {
  const page = boot(ADMIN, { zl_file_group: { hold: true, then: { group_id: 42, filed: 3, already: 0, premise: 'Check-ins', owner_name: 'Alex' } } });
  await page.settle();
  await page.click('.zl-btn-file-jobs[data-batch-id="42"]');
  await page.click('#zl-batch-leads-42 .zl-lg-file');
  await page.click('.zl-btn-delete-batch[data-batch-id="41"]');
  page.set('zl_delete_batch', { fail: 'No.' });
  await page.click('#zl-modal-confirm');   // its answer frees the widget's buttons again
  assert.deepEqual(held(page, '#zl-batch-leads-42 .zl-lg-file'), [true]);
  await page.click('#zl-batch-leads-42 .zl-lg-file');
  assert.equal(page.sent('zl_file_group').length, 1);
  await page.release();
  assert.ok(page.$('.zl-lg-done'));
});

test('one group: who has each lead, what was last done, its way into the CRM; Rename, Reassign, Close', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('[data-lg-open="41"]');
  assert.equal(page.text('.zl-lg-title'), 'Widgets · Springfield');
  assert.equal(page.text('.zl-lg-meta'), 'Owner: Jordan · 1 to contact · 1 done');
  assert.deepEqual(page.$$('.zl-lg-assignee').map(e => e.textContent), ['Assigned to Jordan', 'Assigned to Sam']);
  assert.match(page.text('.zl-lg-last'), /· Assigned to Jordan by Alex$/);
  assert.deepEqual(page.$$('.zl-lg-ns').map(e => e.textContent), ['Adding to the CRM…', 'Not in the CRM. A lead admin should look at it.']);
  assert.equal(page.$$('.zl-lg-lead-reassign').length, 1, 'only a lead still to contact is given to someone else');
  await page.click('[data-lg-form-open="rename"]');
  page.type('.zl-lg-form .zl-lg-input', ' ');
  await page.click('[data-lg-save="rename"]');
  assert.equal(page.text('.zl-lg-head .zl-lg-msg'), 'Give the group a name.');
  page.type('.zl-lg-form .zl-lg-input', 'Check-ins');
  page.set('zl_group_update', group({ premise: 'Check-ins' }));
  await page.click('[data-lg-save="rename"]');
  await page.click('[data-lg-form-open="reassign"]');
  await page.choose('.zl-lg-owner-select', '3');
  await page.click('[data-lg-save="reassign"]');
  await page.click('[data-lg-state="closed"]');
  assert.deepEqual(page.sent('zl_group_update').map(({ action, nonce, ...f }) => f), [{ group_id: '41', premise: 'Check-ins' }, { group_id: '41', owner_user_id: '3' }, { group_id: '41', group_state: 'closed' }]);
  await page.choose('.zl-lg-lead-reassign', '3');
  assert.deepEqual([page.sent('zl_assign_leads')[0].lead_ids, page.sent('zl_assign_leads')[0].assignee_id], ['[1]', '3']);
  assert.equal(page.sent('zl_group_leads').length, 5, 'and the group is drawn again after each');
});

test('someone with only some leads of a group works them, and does not change the group', async () => {
  const page = boot({ ...SELLER, userId: 3 }, { zl_group_leads: { group: group({ view: 'own_leads', open: 1, contacted: 0 }), leads: [lead(2, { assigned_user_id: 3, assigned_name: 'Sam' })] } });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  assert.match(page.text('.zl-lg-meta'), /only your leads in it$/);
  assert.equal(page.$$('.zl-lg-acts').length, 0);
  assert.ok(page.$('.zl-btn-log-call'));
});

test('a group that cannot be opened says why, and Lead groups goes back', async () => {
  const page = boot(SELLER, { zl_group_leads: { fail: 'That group is not one you can open.' } });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  assert.equal(page.text('#zl-lg .zl-lg-empty'), 'That group is not one you can open.');
  await page.click('[data-lg-back]');
  assert.ok(page.$('.zl-lg-row'));
});

test('the list of people is asked for again after it failed', async () => {
  const page = boot(ADMIN, { zl_get_assignable_users: (p, n) => (n === 1 ? { fail: 'Try again.' } : { users: [{ id: 3, name: 'Sam' }] }) });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  await page.click('[data-lg-back]');
  await page.click('[data-lg-open="41"]');
  assert.deepEqual(page.$$('.zl-lg-lead-reassign option').map(o => o.textContent), ['Choose a person…', 'Sam']);
});

test('opened onto a group, or onto the list, the last scroll is to the groups; opened plainly, to the top', async () => {
  for (const [detail, opened, last] of [
    [{ appId: 'leads', options: { group_id: 41 } }, 1, 'zl-panel-groups:start'],
    [{ appId: 'leads', view: 'my-leads' }, 0, 'zl-panel-groups:start'],
    [{ appId: 'leads' }, 0, 'dash-widget-container:start'],
  ]) {
    const page = boot(ADMIN);
    await page.settle();
    await page.launch(detail);
    await page.tick(1000);
    assert.deepEqual(page.doc.scrolls, [last]);
    assert.equal(page.$$('#zl-lg-group-41').length, opened);
  }
  const page = boot(ADMIN);
  await page.launch({ appId: 'jobs', options: { group_id: 41 } });
  await page.tick(1000);
  assert.deepEqual(page.doc.scrolls, [], 'another app\'s launch is not ours');
});

test('a call: how it went, a note, a day to call back; said on the card once it is drawn again', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('[data-lg-open="41"]');
  await page.click('.zl-lg-leads .zl-btn-log-call[data-lead-id="1"]');
  const card = '.zl-w-lead-card[data-lead-id="1"] ';
  assert.deepEqual(page.$$(card + '.zl-lc-call-out').map(b => b.textContent), ['Talked with them', 'Left a message', 'No answer', 'Wrong number']);
  await page.click(card + '.zl-lc-call-save');
  assert.equal(page.text(card + '.zl-lc-mail-msg'), 'Pick how the call went.');
  await page.click(card + '[data-outcome="talked"]');
  await page.click(card + '[data-outcome="left_message"]');
  assert.deepEqual(page.$$(card + '.zl-lc-call-out').map(b => b.getAttribute('aria-pressed')), ['false', 'true', 'false', 'false'], 'one answer');
  page.type(card + '.zl-lc-call-note', ' Back on Friday ');
  page.type(card + '.zl-lc-call-date', '2026-12-09');
  page.set('zl_log_call', { hold: true, then: { logged: true, outcome: 'left_message', lead: { id: 1, contact_status: 'contacted', callback_on: '2026-12-09' } } });
  await page.click(card + '.zl-lc-call-save');
  assert.ok(held(page, card + 'button.zl-lc-btn[data-lead-id="1"]').every(Boolean), 'that lead\'s buttons wait');
  assert.deepEqual(held(page, '.zl-btn-log-call[data-lead-id="2"]'), [false], 'and no other lead\'s');
  await page.click(card + '.zl-lc-call-save');
  await page.release();
  const sent = page.sent('zl_log_call');
  assert.equal(sent.length, 1);
  assert.deepEqual([sent[0].lead_id, sent[0].outcome, sent[0].note, sent[0].callback_on], ['1', 'left_message', 'Back on Friday', '2026-12-09']);
  assert.equal(page.text(card + '.zl-inline-status'), 'Call logged; call back Dec 9.');
  assert.equal(page.sent('zl_group_leads').length, 2, 'the group is read again');
  assert.ok(held(page, card + '.zl-lc-btn').every(d => !d));
});

test('a call that was not logged says so, and is never sent twice by itself', async () => {
  for (const [answer, words] of [
    [{ fail: 'Pick a call-back day from today to a year from now.' }, 'Not logged: Pick a call-back day from today to a year from now.'],
    [{ http: 403 }, 'Not logged: this page has expired. Reload it, then log the call.'],
    [{ gone: true }, 'The connection failed, so it may not be logged. Look at the lead again before you log it twice.'],
    [{ http: 503 }, 'The connection failed, so it may not be logged. Look at the lead again before you log it twice.'],
  ]) {
    const page = boot(ADMIN, { zl_log_call: answer });
    await page.settle();
    await page.click('[data-lg-open="41"]');
    await page.click('.zl-btn-log-call[data-lead-id="1"]');
    await page.click('[data-outcome="no_answer"]');
    await page.click('.zl-lc-call-save');
    await page.tick(10000);
    assert.equal(page.text('.zl-lc-mail-msg'), words);
    assert.equal(page.sent('zl_log_call').length, 1);
    assert.deepEqual(held(page, '.zl-lc-call-save'), [false]);
  }
});

test('the call-back day a lead has is offered, one that has passed is not; Call opens the same panel and keeps it open', async () => {
  const day = n => { const d = new Date(); d.setDate(d.getDate() + n); return [d.getFullYear(), String(d.getMonth() + 1).padStart(2, '0'), String(d.getDate()).padStart(2, '0')].join('-'); };
  const page = boot(ADMIN, { zl_group_leads: { group: group(), leads: [lead(1, { callback_on: day(3) }), lead(2, { callback_on: day(-3) })] } });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  assert.equal(page.$$('.zl-lc-callback').length, 2, 'both say it');
  const one = '.zl-w-lead-card[data-lead-id="1"] ', two = '.zl-w-lead-card[data-lead-id="2"] ';
  await page.click(one + '.zl-btn-call');
  await page.click(two + '.zl-btn-log-call');
  assert.deepEqual([page.$(one + '.zl-lc-call-date').value, page.$(two + '.zl-lc-call-date').value], [day(3), '']);
  await page.click(one + '.zl-lc-call-clear');
  assert.equal(page.$(one + '.zl-lc-call-date').value, '');
  await page.click(one + '.zl-btn-call');
  assert.equal(page.$(one + '.zl-lc-panel').hidden, false, 'pressing Call again dials again');
  await page.click(one + '.zl-btn-log-call');
  assert.equal(page.$(one + '.zl-lc-panel').hidden, true, 'pressing Log call again closes it');
});

test('a day is written the business\'s way', async () => {
  const page = bootLeads({ data: ADMIN, zdzData: { locale: 'en-GB', currencySign: '£' }, answers: {
    zl_groups_list: { groups: [], unfiled: [] },
    zl_group_leads: { group: group(), leads: [lead(1, { callback_on: '2026-12-09', purchase_history: '[{"date":"2025-06-01","name":"Widget","qty":4,"amount":111}]' })] },
  } });
  await page.settle();
  await page.launch({ appId: 'leads', options: { group_id: 41 } });
  assert.equal(page.text('.zl-lc-callback'), 'Call back 9 Dec');
  assert.match(page.text('.zl-lc-pi-meta'), /£111$/);
});

test('half of what somebody bought is said', async () => {
  const page = boot(ADMIN, {
    zl_groups_list: { groups: [], unfiled: [] },
    zl_group_leads: { group: group(), leads: [lead(1, { purchase_history: JSON.stringify([2.5, 0.5, 1, 4, 0].map((qty, i) => ({ date: '2025-06-01', name: 'Widget ' + i, qty, amount: 11 }))) })] },
  });
  await page.settle();
  await page.launch({ appId: 'leads', options: { group_id: 41 } });
  assert.deepEqual([...page.$$('.zl-lc-pi-name')].map((n) => n.textContent), ['Widget 0 ×2.5', 'Widget 1 ×0.5', 'Widget 2', 'Widget 3 ×4', 'Widget 4']);
});

test('nothing a customer or a group is called can become markup', async () => {
  const evil = '<img src=x onerror=alert(1)>';
  const page = boot(ADMIN, {
    zl_groups_list: { groups: [group({ premise: evil, owner_name: evil, how: { calls: 1, text: evil } })], unfiled: [{ id: 42, batch_tag: evil, total_leads: 1 }] },
    zl_group_leads: { group: group({ premise: evil, owner_name: evil }), leads: [lead(1, { last_name: evil, assigned_name: evil, last_event: { at: '2026-03-02 17:14:00', detail: evil } })] },
    zl_file_group: { group_id: 42, filed: 1, already: 0, premise: evil, owner_name: evil },
    zl_get_assignable_users: { users: [{ id: 3, name: evil }] },
  });
  await page.settle();
  await page.click('[data-lg-pick="42"]');
  await page.choose('.zl-lg-pick-owner', '3');
  await page.click('.zl-lg-file');
  assert.equal(page.$$('img').length, 0);
  await page.click('[data-lg-open="41"]');
  assert.equal(page.$$('img').length, 0);
  assert.ok(page.text('.zl-lg-title').includes(evil));
});

/* ── while a search runs ── */

test('leads are worked while a search runs, and the search is not let go of', async () => {
  const page = boot(ADMIN, { zl_start_background: { batch_id: 90, background: true }, zl_poll_batch_progress: RUNNING, zl_update_contact_status: { hold: true, then: { updated: true, writeback: { queued: true } } } });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  await page.click('#zl-btn-test');
  assert.deepEqual(held(page, '#zl-btn-test, #zl-btn-full'), [true, true], 'one search at a time');
  assert.ok(held(page, '.zl-btn-file-jobs, .zl-btn-delete-batch').every(Boolean), 'the batches wait');
  assert.ok(held(page, '#zl-lg button, .zl-btn-open-group').every(d => !d), 'the groups do not');
  await page.click('.zl-lg-leads .zl-btn-contacted[data-lead-id="1"]');
  page.type('#zl-modal-input', 'Asked for a quote');
  await page.click('#zl-modal-confirm');
  assert.ok(held(page, '.zl-lc-btn[data-lead-id="1"]').every(Boolean) && held(page, '.zl-lc-btn[data-lead-id="2"]').every(d => !d), 'only that lead\'s buttons wait');
  await page.click('.zl-lg-leads .zl-btn-contacted[data-lead-id="1"]');
  assert.equal(page.$('#zl-modal-confirm'), null, 'a second press does nothing');
  await page.release();
  const sent = page.sent('zl_update_contact_status');
  assert.deepEqual([sent.length, sent[0].lead_id, sent[0].contact_status, sent[0].contact_notes], [1, '1', 'contacted', 'Asked for a quote']);
  assert.deepEqual(held(page, '#zl-btn-test, #zl-btn-full'), [true, true], 'the search still runs, and its buttons still wait');
  await page.tick(3000);
  assert.ok(page.sent('zl_poll_batch_progress').length >= 2, 'and is still watched');
});

test('a failed Contacted is said beside that lead', async () => {
  const page = boot(SELLER, { zl_update_contact_status: { fail: 'You can only act on leads assigned to you.' } });
  await page.settle();
  await page.click('[data-lg-open="41"]');
  await page.click('.zl-lg-leads .zl-btn-contacted[data-lead-id="1"]');
  await page.click('#zl-modal-confirm');
  assert.equal(page.text('.zl-w-lead-card[data-lead-id="1"] .zl-inline-status'), 'Not marked: You can only act on leads assigned to you.');
  assert.ok(held(page, '.zl-lc-btn[data-lead-id="1"]').every(d => !d));
});

test('Skip: at once, and its group\'s counts follow; refused, it is drawn as it is and said', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('[data-lg-open="41"]');
  page.set('zl_group_leads', { group: group({ open: 0, skipped: 1, closed: true }), leads: [lead(1, { contact_status: 'skipped' })] });
  await page.click('.zl-btn-skip-instant[data-lead-id="1"]');
  assert.equal(page.text('.zl-lg-meta'), 'Owner: Jordan · 0 to contact · 1 done · 1 skipped');
  assert.equal(page.text('[data-lg-state]'), 'Reopen');

  const other = boot(ADMIN, { zl_update_contact_status: { fail: 'This search is still running. Work its leads once it has finished.' } });
  await other.settle();
  await other.click('[data-lg-open="41"]');
  await other.click('.zl-btn-skip-instant[data-lead-id="1"]');
  assert.equal(other.$('.zl-w-lead-card[data-lead-id="1"]').classList.contains('zl-skipped'), false);
  assert.equal(other.text('.zl-w-lead-card[data-lead-id="1"] .zl-inline-status'), 'Not skipped: This search is still running. Work its leads once it has finished.');
});

test('a search that has gone quiet says when it is given up on, where its progress is', async () => {
  let poll = { ...RUNNING, stalled: true, last_heartbeat_s: 200 };
  const page = boot(ADMIN, { zl_widget_batches: (p, n) => ({ batches: [batch(90, { status: n === 1 ? 'running' : 'failed', can_file: false }), batch(42)] }), zl_poll_batch_progress: () => poll });
  await page.settle();
  assert.equal(page.sent('zl_poll_batch_progress').length, 1, 'a search still running when the page opens is watched again');
  assert.equal(page.$('.zl-stall-banner').parentNode.id, 'zl-progress-panel');
  assert.match(page.text('.zl-stall-banner'), /200s.*silent for 10 minutes it is closed out.*lead groups work meanwhile/);
  poll = { ...RUNNING, status: 'error', step: 'error', pct: 0, closed_out: true, message: 'This search stopped before it finished, so it has been closed out.' };
  await page.tick(3000);
  assert.equal(page.text('#zl-progress-label'), 'This search stopped before it finished, so it has been closed out.');
  assert.doesNotMatch(page.$('#zl-log').textContent, /ERROR|pipeline/);
  assert.equal(page.$('.zl-stall-banner'), null);
  assert.deepEqual(held(page, '#zl-btn-test'), [false], 'another can be run');
  assert.equal(page.$$('.zl-w-batch-row.is-running').length, 0, 'its row is read again');
  const asked = page.sent('zl_poll_batch_progress').length;
  await page.tick(9000);
  assert.equal(page.sent('zl_poll_batch_progress').length, asked, 'and it is no longer watched');
});

test('a late reply from a watch that has ended changes nothing', async () => {
  const page = boot(ADMIN, { zl_start_background: { batch_id: 90 }, zl_poll_batch_progress: (p, n) => (n === 1 ? { hold: true, then: RUNNING } : { ...RUNNING, status: 'complete', pct: 100, message: 'Complete! 3 leads found.' }) });
  await page.settle();
  await page.click('#zl-btn-test');
  await page.tick(3000);
  assert.equal(page.text('#zl-progress-label'), 'The search is complete.');
  await page.release();
  assert.equal(page.text('#zl-progress-label'), 'The search is complete.');
});

test('a search that is done is offered to pick and file at once; the next search clears that', async () => {
  const page = boot(ADMIN, { zl_start_background: { batch_id: 42 }, zl_poll_batch_progress: { ...RUNNING, status: 'complete', pct: 100, message: 'Complete! 3 leads found.' } });
  await page.settle();
  await page.click('#zl-btn-test');
  assert.equal(page.$('.zl-lg-pick').parentNode.id, 'zl-pick-panel');
  page.set('zl_poll_batch_progress', RUNNING);
  await page.click('#zl-btn-test');
  assert.deepEqual([page.$('#zl-pick-panel').hidden, page.$('#zl-pick-panel').innerHTML], [true, '']);
});

test('one that was run for a salesperson is filed already, and says to whom', async () => {
  const page = boot(ADMIN, {
    zl_start_background: { batch_id: 43 }, zl_poll_batch_progress: { ...RUNNING, status: 'complete', pct: 100, message: 'Complete!' },
    zl_get_batch_leads: { batch: { id: 43, status: 'complete', filed_at: '2026-03-02 18:00:00', premise: 'Widgets · Northtown', owner_name: 'Jordan', owner_user_id: 2 }, leads: [lead(9)], can_file: false },
  });
  await page.settle();
  await page.click('#zl-btn-test');
  assert.equal(page.text('#zl-pick-panel .zl-lg-done span'), 'Filed to Jordan’s Jobs · Widgets · Northtown');
});

test('a running search\'s own leads are shown, not worked; filing another is possible meanwhile', async () => {
  const page = boot(ADMIN, {
    zl_widget_batches: { batches: [batch(90, { status: 'running', can_file: false }), batch(42)] }, zl_poll_batch_progress: RUNNING,
    zl_get_batch_leads: p => (p.batch_id === '90' ? { batch: { id: 90, status: 'running', filed_at: null }, leads: [lead(7, { batch_id: 90 })], can_file: false }
      : { batch: { id: 42, status: 'complete', filed_at: null }, leads: [lead(4, { batch_id: 42 })], can_file: true, suggested_premise: 'Check-ins' }),
  });
  await page.settle();
  await page.click('.zl-batch-header[data-batch-id="90"]');
  assert.match(page.text('#zl-batch-leads-90'), /^This search is still running\. Its leads can be worked once it has finished\./);
  assert.deepEqual([page.$$('#zl-batch-leads-90 .zl-w-lead-card').length, page.$$('#zl-batch-leads-90 .zl-lc-btn').length], [1, 0]);
  await page.click('[data-lg-pick="42"]');
  await page.click('#zl-lg-pickhost .zl-lg-file');
  assert.equal(page.sent('zl_file_group').length, 1);
  assert.ok(held(page, '.zl-btn-file-jobs, .zl-btn-delete-batch').every(Boolean), 'the batches, drawn again, still wait');
});

test('a filed search is deleted with a word about its history, and its open group goes from the screen', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('.zl-btn-open-group[data-group-id="41"]');
  await page.click('.zl-btn-delete-batch[data-batch-id="41"]');
  assert.match(page.text('#zl-modal-box'), /filed as a lead group: its leads and the history of what was done with them go too/);
  page.set('zl_groups_list', { groups: [], unfiled: [] });
  await page.click('#zl-modal-confirm');
  assert.equal(page.$('#zl-lg-group-41'), null);
  assert.equal(page.text('#zl-lg-listbody'), 'No lead groups yet. Run a search, pick the leads to work, and file them.');
  const page2 = boot(ADMIN, { zl_widget_batches: { batches: [batch(42, { can_delete: false })] } });
  await page2.settle();
  assert.equal(page2.$('.zl-btn-delete-batch'), null, 'only whoever may delete one is offered to');
});

test('the banner counts what is left, and opens the groups', async () => {
  const page = boot(SELLER, { zl_widget_summary: (p, n) => ({ my_leads: { new_today: 0, open_pending: n === 1 ? 7 : 0, total: 9 } }) });
  await page.settle();
  assert.equal(page.text('#zl-w-leadbanner-count'), '7');
  await page.click('#zl-w-leadbanner');
  await page.tick(200);
  assert.deepEqual(page.doc.scrolls, ['zl-panel-groups:start']);
  await page.click('[data-lg-open="41"]');
  await page.click('.zl-btn-skip-instant[data-lead-id="1"]');
  assert.equal(page.text('#zl-w-leadbanner-count'), '0');
  assert.equal(page.$('#zl-w-leadbanner').classList.contains('zl-w-leadbanner--clear'), true);
});

test('Refresh reads the groups again too', async () => {
  const page = boot(ADMIN);
  await page.settle();
  await page.click('#zl-btn-refresh');
  assert.equal(page.sent('zl_groups_list').length, 2);
});

test('without the search buttons there is no Refresh, so nobody is sent to it', async () => {
  const down = { zl_groups_list: { http: 500 }, zl_my_leads: { http: 500 } };
  const tech = boot({ ...SELLER, features: ['view_contact_info'] }, down);
  await tech.settle();
  assert.equal(tech.text('#zl-lg').trim(), 'Could not load the groups. Open Leads again to try once more.');
  assert.equal(tech.text('#zl-my-leads').trim(), 'Could not load your leads. Open Leads again to try once more.');
  assert.equal(tech.$('#zl-panel-leads').style.display, 'none', 'nor is the list shown that is never loaded');
  const seller = boot(SELLER, down);
  await seller.settle();
  assert.equal(seller.text('#zl-lg').trim(), 'Could not load the groups. Tap Refresh to try again.');
  assert.notEqual(seller.$('#zl-panel-leads').style.display, 'none');
});

test('a refusal is said in the server’s words, not as a failure to load', async () => {
  const page = boot(SELLER, { zl_groups_list: { http: 403, said: 'Not available to this account.' } });
  await page.settle();
  assert.equal(page.text('#zl-lg').trim(), 'Not available to this account.');
});

test('a salesperson’s leads that are in no group are listed as Earlier leads, when there are any', async () => {
  const page = boot(SELLER, { zl_my_leads: { leads: [lead(8), lead(9)], counts: { new_today: 0, open_pending: 7, total: 9 } } });
  await page.settle();
  assert.deepEqual(page.sent('zl_my_leads').map(p => [p.only, String(p.ungrouped)]), [['all', '1']]);
  assert.match(page.$('#zl-my-leads').textContent, /Casey Blake 8[\s\S]*Casey Blake 9/);
  assert.notEqual(page.$('#zl-panel-mine').style.display, 'none');
  const none = boot(SELLER, { zl_my_leads: { leads: [], counts: { open_pending: 1 } } });
  await none.settle();
  assert.equal(none.$('#zl-panel-mine').style.display, 'none');
  const admin = boot(ADMIN);
  await admin.settle();
  assert.equal(admin.sent('zl_my_leads').length, 0, 'an administrator has the full list');
});
