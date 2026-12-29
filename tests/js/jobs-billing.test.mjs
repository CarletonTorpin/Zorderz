/**
 * Billing on an opened Project (its invoices, the invoice its material orders go by, the supplier invoices matched to it),
 * and the estimates under the search that are only in the billing system.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, El } from './support/jobs-dom.mjs';

// The test page's elements only grow at the end; the offers stand right after the list.
if (!El.prototype.insertBefore) {
  Object.defineProperty(El.prototype, 'nextSibling', { get() { const all = this.parentNode.childNodes; return all[all.indexOf(this) + 1] || null; } });
  El.prototype.insertBefore = function (n, before) { this.appendChild(n); if (before) { this.childNodes.pop(); this.childNodes.splice(this.childNodes.indexOf(before), 0, n); } return n; };
}

const APP = 'zorderz-apps/apps/jobs/assets/js/';
const PID = '01J8ZQ4T7M0000000000000001';
const ok = (data) => ({ success: true, data });
const no = (message) => ({ success: false, data: { message } });

const invoice = (more = {}) => ({ number: '1001', title: 'Invoice 1001', state: 'part', word: 'Part paid', note: 'issued Fri Nov 27', money: [['Total', '$500.00'], ['Paid', '$200.00'], ['Still due', '$300.00']], events: [{ day: 'Nov 28', what: 'Payment of $200.00' }], ...more });
const supplier = (more = {}) => ({ id: 4, supplier: 'Supplier A', number: '77', day: 'Nov 20', amount: '$90.00', po: 'QX-1001', how: '', may_undo: true, ...more });
const part = (more = {}) => ({ invoices: [invoice()], say: '', as_of: 'The billing system as of Fri Nov 27, 2:10 pm.', suppliers: [], po: null, ...more });
const offer = (id, more = {}) => ({ id, title: 'Estimate 2001', customer: 'Alex Reed', city: 'Springfield', day: 'Nov 3', status: 'Accepted', seller: 'QX', same_name: false, ...more });

async function hub({ billing = null, answers = {}, readOnly = false, open = !!billing } = {}) {
  const launched = [];
  const p = page({
    scripts: [APP + 'projects.js', APP + 'part-billing.js'],
    answers: {
      zdz_jobs_projects_list: ok({ rows: [{ id: PID, code: 'P-1', status: 'open', customer: 'Casey Exampleton', install: {}, orders: {}, parts: [] }], follow: null }),
      zdz_jobs_project_detail: (d) => ok({ project: { id: d.project_id, code: 'P-1', status: 'open', customer_name: 'Casey Exampleton' }, install: { line: '', status: 'unscheduled' }, jobs: [], people: [], said: null, home: null, gate: null, next: null, orders: { orders: [], forms: [], kinds: {} }, parts: billing ? { billing } : {} }),
      ...answers,
    },
    globals: { zjobProjects: { ajaxurl: '/ajax', nonce: 'n1', readOnly } },
  });
  p.doc.addEventListener('zdz_app_launch', (e) => launched.push(e.detail));
  p.doc.body.innerHTML = '<div class="zprj" id="zjob-projects"><div class="zprj-bar"><button class="zprj-tab is-active" data-view="mine">Mine</button><button class="zprj-tab" data-view="all">All</button><input class="zprj-search"></div><div class="zprj-list"></div><div class="zprj-detail" hidden></div><div class="zprj-desk" hidden></div></div>';
  await p.tell('zdz_widgets_rendered');
  if (open) { await p.click(p.doc.querySelector('.zprj-card')); }
  p.launched = launched;
  p.det = p.doc.querySelector('.zprj-detail');
  p.part = () => p.det.querySelector('.zprj-part[data-part-name="billing"]');
  p.offers = () => p.doc.querySelectorAll('.zprj-offer');
  p.type = async (text, ms = 400) => {
    const box = p.doc.querySelector('.zprj-search');
    box.value = text;
    box.dispatchEvent({ type: 'input', target: box, preventDefault() {}, stopPropagation() {} });
    await p.pass(ms);
  };
  return p;
}

test('each invoice with its money and its days, in the server\'s words, as text', async () => {
  const p = await hub({ billing: part({ invoices: [invoice(), invoice({ title: 'Invoice <b>2</b>', state: '', word: 'Made', note: '', money: [], events: [], none: 'Nothing <i>yet</i>.' })] }) });
  const bills = p.part().querySelectorAll('.zprj-bill');
  assert.equal(p.part().querySelector('h4').textContent, 'Billing');
  assert.deepEqual(bills.map((b) => b.getAttribute('data-state')), ['part', 'known']);
  assert.match(bills[0].textContent, /Invoice 1001Part paidissued Fri Nov 27Total\$500\.00Paid\$200\.00Still due\$300\.00Nov 28: Payment of \$200\.00/);
  assert.equal(bills[1].querySelector('strong').textContent, 'Invoice <b>2</b>');
  assert.match(bills[1].textContent, /Nothing <i>yet<\/i>\.$/, 'why there is no line, as text');
  assert.match(p.part().textContent, /as of Fri Nov 27/);
  assert.equal(p.part().querySelectorAll('button').length, 0, 'nothing to press where there is nothing to decide');
});

test('no invoice yet: what the server says and nothing else; nothing known: no section', async () => {
  let p = await hub({ billing: part({ invoices: [], say: 'Not invoiced yet.' }) });
  assert.match(p.part().textContent, /^BillingNot invoiced yet\./);
  p = await hub({ billing: part({ invoices: null, as_of: '', suppliers: [supplier()] }) });
  assert.deepEqual(p.part().querySelectorAll('h4').map((x) => x.textContent), ['Supplier invoices for this job']);
});

test('made while the billing system was silent: said, with nothing else to show', async () => {
  const p = await hub({ billing: part({ invoices: null, waits: 'The rest <b>follows</b>.' }) });
  assert.match(p.part().textContent, /^BillingThe rest <b>follows<\/b>\.$/);
});

test('two invoices: the orders go by the one somebody chooses, sent once, and a refusal is said', async () => {
  let answer = no('Only the people who work on this job\'s orders can choose this.');
  const p = await hub({ billing: part({ po: { numbers: ['1001', '1014'], number: '1001' } }), answers: { zjob_po_invoice: () => answer } });
  const use = () => p.part().querySelectorAll('[data-bill="po"]');
  assert.deepEqual(use().map((b) => b.getAttribute('data-number')), ['1014'], 'the one in use has no button');
  await p.click(use()[0]);
  assert.match(p.part().querySelector('[data-bill-msg="po"]').textContent, /Only the people who work/);
  assert.equal(use()[0].disabled, false, 'it can be tried again');
  answer = ok({ done: true });
  const reads = p.to('zdz_jobs_project_detail').length;
  const b = use()[0];
  b.dispatchEvent({ type: 'click', target: b, preventDefault() {}, stopPropagation() {} });
  await p.click(b);
  assert.equal(p.to('zjob_po_invoice').length, 2, 'the second press of the same moment sends nothing');
  const { project_id: id, number } = p.to('zjob_po_invoice')[1];
  assert.deepEqual([id, number], [PID, '1014']);
  assert.equal(p.to('zdz_jobs_project_detail').length, reads + 1, 'and the Project is read again');
});

test('a supplier invoice comes off the job only after a second press', async () => {
  const p = await hub({ billing: part({ suppliers: [supplier(), supplier({ id: 5, number: '78', may_undo: false })] }), answers: { zjob_supinv: ok({}) } });
  const row = (id) => p.part().querySelector('[data-bill-row="' + id + '"]');
  assert.match(row(4).textContent, /^Supplier A 77 · Nov 20 · \$90\.00 · PO QX-1001/);
  assert.equal(row(5).querySelector('button'), null);
  await p.click(row(4).querySelector('[data-bill="ask"]'));
  assert.equal(p.to('zjob_supinv').length, 0);
  assert.match(row(4).textContent, /Take this invoice off the job\?/);
  await p.click(row(4).querySelector('[data-bill="keep"]'));
  assert.equal(row(4).querySelector('[data-bill="off"]'), null, 'as it was');
  await p.click(row(4).querySelector('[data-bill="ask"]'));
  await p.click(row(4).querySelector('[data-bill="off"]'));
  const sent = p.to('zjob_supinv');
  assert.deepEqual(sent.map((x) => [x.op, x.id]), [['unmatch', '4']]);
});

test('an account that only reads is shown the list and no button', async () => {
  const p = await hub({ readOnly: true, billing: part({ po: { numbers: ['1001', '1014'], number: '' }, suppliers: [supplier()] }) });
  assert.equal(p.part().querySelectorAll('button').length, 0);
  await p.type('alex reed');
  assert.equal(p.to('zjob_billing_offers').length, 0);
});

test('the search also finds what is only in the billing system: asked once typing stops, and a late answer is dropped', async () => {
  const waiting = [];
  const p = await hub({ answers: { zjob_billing_offers: (d) => new Promise((r) => waiting.push([d.q, r])) } });
  await p.type('al', 400);
  assert.equal(waiting.length, 0, 'two letters are not enough');
  await p.type('ale', 100);
  await p.type('alex', 400);
  assert.deepEqual(waiting.map((w) => w[0]), ['alex']);
  await p.type('alex reed', 400);
  waiting[1][1](ok({ rows: [offer('91', { customer: 'Alex <i>Reed', same_name: true })] }));
  await p.settle();
  waiting[0][1](ok({ rows: [offer('90'), offer('91')] }));
  await p.settle();
  assert.deepEqual(p.offers().map((b) => b.getAttribute('data-offer')), ['91']);
  assert.match(p.offers()[0].textContent, /Alex <i>ReedMake it a projectSpringfieldEstimate 2001 · Nov 3 · Accepted · QXThere is a project for this name already/);
  await p.type('', 10);
  assert.equal(p.offers().length, 0, 'an empty box offers nothing');
  await p.type('7', 400);
  assert.equal(waiting.length, 3, 'a document\'s number is enough, however short');
});

test('one press makes the Project and opens it; a second press meanwhile does nothing', async () => {
  let done;
  const p = await hub({ answers: { zjob_billing_offers: ok({ rows: [offer('90'), offer('91')] }), zjob_project_from_billing: () => new Promise((r) => { done = r; }) } });
  await p.type('alex');
  await p.click(p.offers()[0]);
  assert.match(p.offers()[0].textContent, /Making the project/);
  assert.ok(p.offers().every((b) => b.disabled));
  await p.click(p.offers()[1]);
  assert.deepEqual(p.to('zjob_project_from_billing').map((x) => x.estimate), ['90']);
  done(ok({ project_id: PID, code: 'P-9', made: true }));
  await p.settle();
  assert.deepEqual(p.offers().map((b) => b.getAttribute('data-offer')), ['91']);
  assert.deepEqual(p.launched.map((x) => [x.appId, x.options.project_id]), [['projects', PID]]);
  assert.deepEqual(p.to('zdz_jobs_project_detail').map((x) => x.project_id), [PID], 'the page opens it');
});

test('when the billing system does not answer nothing is made, and the row says so', async () => {
  const p = await hub({ answers: { zjob_billing_offers: ok({ rows: [offer('90')] }), zjob_project_from_billing: no('The billing system did not answer, so nothing was made.') } });
  await p.type('alex');
  await p.click(p.offers()[0]);
  assert.equal(p.launched.length, 0);
  assert.match(p.offers()[0].querySelector('[role="alert"]').textContent, /nothing was made/);
  assert.equal(p.offers()[0].disabled, false);
});
