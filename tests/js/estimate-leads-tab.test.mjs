/*
 * The Leads tab of Estimates (assets/js/leads-tab.js) on a small stand-in page: a person's leads are cards, "Start an
 * estimate" puts the customer in the New estimate box without losing what stands there, a late answer changes nothing, and an
 * administrator's press makes one $0 estimate for the person that was picked.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

const WORDS = { mine: 'My leads', queue: 'Waiting in the CRM', loading: 'Loading', failed: 'That did not work.', nomine: 'No leads are assigned to you.', noqueue: 'No open leads.', is_pending: 'not yet contacted',
  has: 'Estimate #%s', start: 'Start an estimate', another: 'Start another estimate', call: 'Call', email: 'Email', number: 'Lead #%s', noappt: 'no appointment', who: 'Give it to…', pickone: 'Pick who gets this lead.',
  make: 'Make a $0 estimate', making: 'Making…', made: 'Estimate #%1$s is made for %2$s.' };
const LEAD = { id: 7, first_name: 'Avery', last_name: '<b>Example</b>', city: 'Northtown', phone: '555-0101', email: '', contact_status: 'pending', purchase_summary: '3 lamps', estimate: '' };

function open(answers, { mine = 1, queue = 0 } = {}) {
  const sent = [];
  const p = page({ globals: { zestLeads: { words: WORDS }, zestWidget: { ajaxurl: '/ajax', nonce: 'n' }, fetch: async (url, o) => {
    const f = Object.fromEntries(o.body);
    sent.push(f);
    const a = typeof answers[f.action] === 'function' ? await answers[f.action](f) : answers[f.action];
    return { json: async () => a };
  } } });
  p.doc.body.innerHTML = '<div id="zest-widget"><button class="zest-w-tab" data-tab="open"></button><button class="zest-w-tab" data-tab="new"></button><button class="zest-w-tab" data-tab="leads"></button>'
    + '<textarea id="zest-input"></textarea><div class="zest-w-panel" data-panel="leads" data-mine="' + mine + '" data-queue="' + queue + '"></div></div>';
  p.run('zorderz-apps/apps/estimate/assets/js/leads-tab.js');
  const tab = (n) => p.$('.zest-w-tab[data-tab="' + n + '"]').click();
  return { p, sent, tab, panel: () => p.$('.zest-w-panel[data-panel="leads"]'), input: () => p.doc.getElementById('zest-input'), of: (a) => sent.filter((f) => f.action === a), settle: () => p.after(10) };
}

test('the person\'s leads are cards, and what they are not shown has no button', async () => {
  const ui = open({ zest_my_leads: { success: true, data: { leads: [LEAD, { ...LEAD, id: 8, phone: '', estimate: '1001' }] } } });
  ui.tab('leads');
  await ui.settle();
  const cards = ui.p.$$('.zest-lead');
  assert.equal(cards.length, 2);
  assert.match(cards[0].textContent, /Avery <b>Example<\/b>/, 'a name is text, never markup');
  assert.match(cards[0].textContent, /Northtown · not yet contacted/);
  assert.equal(cards[0].querySelector('a').getAttribute('href') || cards[0].querySelector('a').href, 'tel:5550101');
  assert.equal(cards[1].querySelector('a'), null);
  assert.match(cards[1].textContent, /Estimate #1001/);
  assert.match(cards[1].textContent, /Start another estimate/);
  assert.equal(ui.p.$('.zest-leads-view'), null, 'one view needs no switch');
});

test('an estimate starts with the customer on the first line, and keeps what was typed', async () => {
  let pressed = 0;
  const ui = open({ zest_my_leads: { success: true, data: { leads: [LEAD] } }, zest_lead_start: { success: true, data: { text: 'Avery Example, 555-0101, Northtown' } } });
  ui.p.$('.zest-w-tab[data-tab="new"]').addEventListener('click', () => { pressed++; });
  ui.input().value = '2 lamps';
  ui.tab('leads');
  await ui.settle();
  ui.p.$('.zest-lead button').click();
  await ui.settle();
  assert.equal(ui.of('zest_lead_start')[0].lead, '7');
  assert.equal(ui.input().value, 'Avery Example, 555-0101, Northtown\n2 lamps');
  assert.equal(pressed, 1);
  ui.tab('leads');
  await ui.settle();
  ui.p.$('.zest-lead button').click();
  await ui.settle();
  assert.equal(ui.input().value, 'Avery Example, 555-0101, Northtown\n2 lamps', 'a second start of the same lead writes the line once');
});

test('an answer that arrives after another tab was opened writes nothing', async () => {
  let let_go;
  const ui = open({ zest_my_leads: { success: true, data: { leads: [LEAD] } }, zest_lead_start: () => new Promise((r) => { let_go = r; }) });
  ui.tab('leads');
  await ui.settle();
  ui.p.$('.zest-lead button').click();
  ui.tab('open');
  let_go({ success: true, data: { text: 'Avery Example' } });
  await ui.settle();
  assert.equal(ui.input().value, '');
});

test('an administrator gives a waiting lead to somebody, once', async () => {
  const data = { current_user: 3, assignables: [{ id: 5, label: 'Jordan Example (JE)' }], leads: [
    { id: 90, name: 'Sam Example', number: '12', milestone: 'New', appt_label: '', linked: null }, { id: 91, name: 'Robin Example', number: '', milestone: '', appt_label: 'Fri', linked: { est_num: '1002' } } ] };
  const ui = open({ zest_list_ns_leads: { success: true, data }, zest_lead_to_stub: { success: true, data: { estimate_num: '1003', assignee: 'Jordan Example (JE)', message: '' } } }, { mine: 0, queue: 1 });
  let told = 0;
  ui.p.doc.getElementById('zest-widget').addEventListener('zest_open_changed', () => { told++; });
  ui.tab('leads');
  await ui.settle();
  const [one, two] = ui.p.$$('.zest-lead');
  assert.match(one.textContent, /Lead #12 · New · no appointment/);
  assert.equal(two.querySelector('button'), null, 'a lead with an estimate gets no second one');
  one.querySelector('button').click();
  await ui.settle();
  assert.match(one.textContent, /Pick who gets this lead\./);
  assert.equal(ui.of('zest_lead_to_stub').length, 0);
  one.querySelector('select').value = '5';
  one.querySelector('button').click();
  one.querySelector('button').click();
  await ui.settle();
  assert.equal(ui.of('zest_lead_to_stub').length, 1);
  assert.deepEqual([ui.of('zest_lead_to_stub')[0].lead_id, ui.of('zest_lead_to_stub')[0].assignee_id], ['90', '5']);
  assert.match(one.textContent, /Estimate #1003 is made for Jordan Example \(JE\)\./);
  assert.equal(one.querySelector('button'), null);
  assert.equal(told, 1, 'Open is read again');
});

test('a refusal is said, and an empty list is not a fault', async () => {
  const ui = open({ zest_my_leads: { success: false, data: { message: 'The Leads app is not open to you.' } } });
  ui.tab('leads');
  await ui.settle();
  assert.match(ui.panel().textContent, /The Leads app is not open to you\./);
  const none = open({ zest_my_leads: { success: true, data: { leads: [] } } });
  none.tab('leads');
  await none.settle();
  assert.match(none.panel().textContent, /No leads are assigned to you\./);
});
