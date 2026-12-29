/**
 * The Receipts dashboard widget: the markup the app prints and the scripts it ships (widget.js, test-receipts.js), on a
 * small page of its own (support/receipts-page.mjs).
 *
 *   the account in Privacy View   test receipts only, by its own seven requests, each with exactly its fields; a Project's
 *                                 id goes back as the text it is; Review & Approve binds to the server's hash
 *   its administrator             the real History, then the account's test receipts, to open or remove
 *   everyone else                 not one of those requests
 *   real receipts                 what to check before approving is said; the preview shows photos through the receipt's
 *                                 link and names one by its stored address; an invoice can be uploaded when none is found
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { open, printed } from './support/receipts-page.mjs';

const TEST = '01J8ZQ4T7M0000000000000001';
const HASH = 'ab'.repeat(32);
const LINK = 'https://app.example.com/receipt/amber-river-stone-lake/';
const PAGE = '<html><body><h1>A receipt</h1><div class="gallery"><div class="gallery-item"><img src="' + LINK + '?photo=aaaaaaaaaaaaaaa1" alt="1"></div></div></body></html>';
const FIELDS = {
  zrcpt_pv_list: [], zrcpt_pv_new: ['project_id'], zrcpt_pv_generate: ['project_id', 'install_date', 'units', 'colour', 'media_ids'], zrcpt_pv_detail: ['post_id'],
  zrcpt_pv_approve: ['post_id', 'confirm', 'html_hash'], zrcpt_pv_send: ['post_id'], zrcpt_pv_remove: ['post_id'],
};
const PROJECT = { id: TEST, code: 'PRJ-1001', customer: 'Test Customer Jordan <b>& Co</b>', address: '12 Example Lane' };
const ok = (data) => ({ success: true, data });
const draft = { approved: false, sent: false, can_send: true };

const account = (more = {}) => ({
  zrcpt_pv_new: (r) => ok(r.project_id === undefined ? { projects: [PROJECT], left_today: 5, admin: true } : {
    project: PROJECT, install_date: '2026-03-20', max_photos: 2, left_today: 5,
    photos: [{ media_id: 302, thumb: '', captured_at: '2026-03-20' }, { media_id: 301, thumb: 'https://app.example.com/?zdz_media=301&s=thumb', captured_at: '2026-03-20' }, { media_id: 306, thumb: 'https://app.example.com/?zdz_media=306&s=thumb', captured_at: '2026-03-19' }],
  }),
  zrcpt_pv_generate: ok({ post_id: 5001, permalink: LINK, address: '12 Example Lane', install_date: 'March 20th, 2026', units_text: '12 items', photo_count: 2, fb_linked: false, fb_error: 'Nothing went to the billing system.', state: draft, test: true }),
  zrcpt_pv_list: ok({ tests: [{ id: 5001, title: 'Test receipt', address: '12 Example Lane', date: 'Mar 20', project_code: 'PRJ-1001', permalink: LINK, state: draft, test: true }, { id: 5002, unmarked: true, state: {}, test: true }], admin: true, left_today: 4 }),
  zrcpt_pv_detail: ok({ post_id: 5001, title: 'Test receipt', address: '12 Example Lane', html: '', display_html: PAGE, html_hash: HASH, photos: [], photo_raw: {}, state: draft }),
  zrcpt_pv_approve: ok({ message: 'Test receipt approved.', state: { approved: true, approved_by: 'You', sent: false, can_send: true } }),
  zrcpt_pv_send: ok({ message: 'Sent to your administrator.', state: { approved: true, sent: true, sent_to: 'your administrator', can_send: true } }),
  zrcpt_pv_remove: ok({ removed: true, post_id: 5001 }),
  ...more,
});
const REAL = ok({ total: 1, this_month: 1, latest_date: 'Mar 2', recent: [{ id: 101, title: 'Receipt', address: '200 Sample Road', date: 'Mar 2', permalink: LINK }] });
const html = { account: printed('account'), admin: printed('admin'), staff: printed('staff', 'reader'), closed: printed('staff') };
const go = (name, run) => test(name, { skip: html.account ? false : 'PHP cannot be run here' }, run);

/** Every request of the account carries exactly its own fields, the action and the nonce. */
function exact(page) {
  for (const r of page.sent) {
    const own = Object.keys(r).filter((k) => k !== 'action' && k !== 'nonce');
    assert.ok(FIELDS[r.action], 'a request of its own: ' + r.action);
    assert.deepEqual(own.filter((k) => !FIELDS[r.action].includes(k)), [], r.action + ' carries a field that is not its own');
    assert.equal(r.nonce, 'nonce');
  }
}
async function opened(more) {
  const page = await open(html.account, account(more));
  await page.press('.zrcpt-w-pv-project');
  return page;
}
async function reviewed(page) {
  await page.press('[data-review="5001"]');
  await page.pass(1000);
}

go('the account: nothing of the generator is on its page', async () => {
  assert.deepEqual(html.account.scripts, ['test-receipts.js', 'widget.js']);
  const page = await open(html.account, account());
  for (const id of ['zrcpt-w-lookup', 'zrcpt-w-photos-drop', 'zrcpt-w-invoice-file', 'zrcpt-w-generate', 'zrcpt-w-total']) assert.equal(page.$('#' + id), null, id);
  assert.equal(page.$('[data-tab="input"]').textContent, 'New test receipt');
  assert.ok(!html.account.html.includes('wp-admin') && html.account.data.dashboardUrl === '' && html.account.data.isAdmin === '');
  assert.ok(page.$('#zrcpt-w-approve-check-wrap').textContent.includes('test receipt') && page.$('.zrcpt-w-sendconfirm-text').textContent.includes('administrator only'));
  assert.deepEqual(page.sent.map((r) => r.action).sort(), ['zrcpt_pv_list', 'zrcpt_pv_new']);
  exact(page);
});

go('the account: picks a test Project, whose id goes back as the text it is', async () => {
  const page = await opened();
  assert.equal(page.of('zrcpt_pv_new')[1].project_id, TEST);
  assert.equal(page.$$('.zrcpt-w-pv-photo').length, 3);
  assert.equal(page.$('#zrcpt-w-pv-date').value, '2026-03-20');
  assert.equal(page.$('[data-photo="302"]').querySelector('img'), null, 'a photo with no address shows its number, not a broken picture');
  assert.equal(page.$('[data-photo="302"]').querySelector('.zrcpt-w-pv-num').textContent, '1');
  assert.equal(page.$('[data-photo="302"]').querySelector('.zrcpt-w-muted').textContent, '20 Mar', 'its day, short, in the business\'s own language');
  assert.ok(page.$('#zrcpt-w-pv').textContent.includes('Test Customer Jordan <b>& Co</b>') && !page.doc.markup.some((m) => m.includes('Jordan')), 'a name is text, never markup');
  exact(page);
});

go('the account: at least one photo stays, and at most as many as allowed', async () => {
  const page = await opened();
  const on = () => page.$$('.zrcpt-w-pv-photo').filter((b) => b.getAttribute('aria-pressed') === 'true').map((b) => b.getAttribute('data-photo'));
  assert.deepEqual(on(), ['302', '301'], 'two are allowed: the newest two');
  await page.press('[data-photo="306"]');
  assert.deepEqual(on(), ['302', '301'], 'a third does not go on');
  await page.press('[data-photo="302"]');
  await page.press('[data-photo="301"]');
  assert.deepEqual(on(), ['301'], 'the last one stays');
  await page.press('[data-photo="306"]');
  assert.deepEqual(on(), ['301', '306']);
});

go('the account: nothing is sent until the count and the day are there', async () => {
  const page = await opened();
  const err = page.$('#zrcpt-w-pv-err');
  for (const units of ['', '0', '12a', '1.5', '201']) {
    page.$('#zrcpt-w-pv-units').value = units;
    await page.press('#zrcpt-w-pv-go');
    assert.ok(err.shown && err.textContent.includes('How many') === false && err.textContent.includes('1 to 200'), 'count "' + units + '": ' + err.textContent);
  }
  page.$('#zrcpt-w-pv-units').value = '12';
  page.$('#zrcpt-w-pv-date').value = '';
  await page.press('#zrcpt-w-pv-go');
  assert.ok(err.textContent.includes('date'));
  assert.equal(page.of('zrcpt_pv_generate').length, 0);
});

go('the account: makes one, with exactly its fields, and is told nothing was emailed', async () => {
  const page = await opened();
  page.$('#zrcpt-w-pv-units').value = '12';
  page.$('#zrcpt-w-pv-colour').value = ' blue ';
  await page.press('#zrcpt-w-pv-go');
  const { action, nonce, ...fields } = page.of('zrcpt_pv_generate')[0];
  assert.deepEqual(fields, { project_id: TEST, install_date: '2026-03-20', units: '12', colour: 'blue', media_ids: '302,301' });
  assert.ok(page.$('#zrcpt-w-success').shown && page.$('.zrcpt-w-success-title').textContent === 'Test receipt made');
  assert.ok(page.$('#zrcpt-w-res-next').textContent.includes('Nothing was emailed') && page.$('#zrcpt-w-res-fb').textContent.startsWith('Billing:'));
  await page.press('#zrcpt-w-new-after');
  assert.ok(page.$('#zrcpt-w-input').shown && page.of('zrcpt_pv_new').length === 3, 'New test receipt starts again at the test Projects');
  exact(page);
});

go('the account: picks the grade and colour of a material, in place of typing a colour', async () => {
  const material = { key: 'mabc', title: 'Example <b>board</b>', grades: [{ id: 'light', title: 'Light' }, { id: 'heavy', title: 'Heavy' }], colours: [{ id: 'grey', title: 'Grey' }] };
  const page = await opened({ zrcpt_pv_new: (r) => { const a = account().zrcpt_pv_new(r); if (r.project_id) a.data.materials = [material]; return a; } });
  assert.equal(page.$('#zrcpt-w-pv-colour'), null);
  assert.deepEqual(page.$$('[data-pick]').map((s) => s.querySelectorAll('option').map((o) => o.textContent).join('|')), ['Auto|Light|Heavy', 'None|Light|Heavy', 'Auto|Grey']);
  page.$('[data-pick="grade"]').value = 'heavy';
  page.$('#zrcpt-w-pv-units').value = '12';
  await page.press('#zrcpt-w-pv-go');
  assert.deepEqual(JSON.parse(page.of('zrcpt_pv_generate')[0].material), { mabc: { grade: 'heavy', also: '', colour: '' } });
  assert.ok(page.$('.zrcpt-w-material legend').textContent === 'Example <b>board</b>', 'as text');
});

go('the account: a refusal and a lost answer are said', async () => {
  const page = await opened({ zrcpt_pv_generate: { success: false, data: { message: 'At most 5 test receipts a day.' } } });
  page.$('#zrcpt-w-pv-units').value = '3';
  await page.press('#zrcpt-w-pv-go');
  assert.equal(page.$('#zrcpt-w-error-msg').textContent, 'At most 5 test receipts a day.');
  await page.press('#zrcpt-w-retry');
  assert.ok(page.$('#zrcpt-w-input').shown && page.$('#zrcpt-w-pv-units').value === '3', 'Try again keeps what it typed');
  page.answers.zrcpt_pv_generate = 'offline';
  await page.press('#zrcpt-w-pv-go');
  assert.ok(page.$('#zrcpt-w-error-msg').textContent.includes('look in History'), 'it may have been made all the same');
});

go('the account: reviews the page as its link shows it, and approves by the server\'s hash', async () => {
  const page = await open(html.account, account());
  await reviewed(page);
  assert.equal(page.$('#zrcpt-w-preview-frame').srcdoc, PAGE);
  assert.equal(page.$('#zrcpt-w-preview-frame').contentDocument.querySelectorAll('.zrcpt-rm-x').length, 0, 'no photo of a test receipt is taken off: it is made again');
  assert.ok(page.$('#zrcpt-w-approve-btn').disabled, 'not before the box is ticked');
  await page.press('#zrcpt-w-approve-check');
  await page.press('#zrcpt-w-approve-btn');
  const { action, nonce, ...fields } = page.of('zrcpt_pv_approve')[0];
  assert.deepEqual(fields, { post_id: '5001', confirm: '1', html_hash: HASH });
  assert.equal(page.$('#zrcpt-w-send-btn').textContent.trim(), 'Send to your administrator');
  await page.press('#zrcpt-w-send-btn');
  assert.equal(page.of('zrcpt_pv_send').length, 0, 'it asks first');
  await page.press('#zrcpt-w-sendconfirm-yes');
  assert.equal(page.of('zrcpt_pv_send')[0].post_id, '5001');
  assert.equal(page.$('#zrcpt-w-send-btn').textContent.trim(), 'Send to your administrator again');
  exact(page);
});

go('the account: without a hash there is no approval; without an administrator, no sending', async () => {
  const page = await open(html.account, account({ zrcpt_pv_detail: ok({ post_id: 5001, display_html: PAGE, html_hash: 'nonsense', state: draft }) }));
  await reviewed(page);
  await page.press('#zrcpt-w-approve-check');
  await page.press('#zrcpt-w-approve-btn');
  assert.equal(page.of('zrcpt_pv_approve').length, 0);
  const alone = await open(html.account, account({ zrcpt_pv_detail: ok({ post_id: 5001, display_html: PAGE, html_hash: HASH, state: { approved: true, sent: false, can_send: false } }) }));
  await reviewed(alone);
  assert.ok(alone.$('#zrcpt-w-send-btn').disabled);
});

go('the account: its History is its test receipts; Remove asks again on its own button', async () => {
  const page = await open(html.account, account());
  await page.press('[data-tab="history"]');
  const rows = page.$$('.zrcpt-w-item');
  assert.equal(rows.length, 2);
  assert.ok(rows[0].textContent.includes('12 Example Lane') && rows[0].textContent.includes('Needs approval') && rows[0].querySelector('a').href === LINK);
  assert.ok(rows[1].textContent.includes('no longer a test') && !rows[1].querySelector('a') && !rows[1].querySelector('[data-review="5002"]'), 'one whose Project is no longer a test: only to remove');
  const remove = page.$('[data-remove="5001"]');
  await page.press(remove);
  assert.ok(remove.textContent === 'Remove for good?' && page.of('zrcpt_pv_remove').length === 0);
  await page.pass(6001);
  assert.equal(remove.textContent, 'Remove', 'after six seconds it asks again');
  await page.press(remove);
  await page.press(remove);
  assert.deepEqual(page.of('zrcpt_pv_remove').map((r) => r.post_id), ['5001']);
  assert.equal(page.dialogs, 0, 'no browser dialog');
  exact(page);
});

go('its administrator: the real History, then the account\'s test receipts, to open or remove', async () => {
  assert.deepEqual(html.admin.scripts, ['houses.js', 'before.js', 'test-receipts.js', 'widget.js']);
  const page = await open(html.admin, account({ zrcpt_widget_stats: REAL }));
  const list = page.$('#zrcpt-w-recent');
  assert.ok(list.textContent.indexOf('200 Sample Road') < list.textContent.indexOf('Test receipts (Privacy View account)'));
  assert.ok(page.$('.zrcpt-w-pv-admin').querySelector('[data-remove="5001"]') && !page.$('.zrcpt-w-pv-admin').querySelector('[data-review="5001"]'));
  assert.deepEqual([...new Set(page.sent.map((r) => r.action))].filter((a) => a.startsWith('zrcpt_pv_')), ['zrcpt_pv_list']);
  const none = await open(html.admin, account({ zrcpt_widget_stats: REAL, zrcpt_pv_list: ok({ tests: [] }) }));
  assert.equal(none.$('.zrcpt-w-pv-admin'), null, 'with none, nothing is added');
  const empty = await open(html.admin, account({ zrcpt_widget_stats: ok({ total: 0, recent: [] }) }));
  assert.ok(empty.$('.zrcpt-w-pv-admin'), 'shown with no real receipts too');
});

go('everyone else: none of the account\'s requests', async () => {
  assert.deepEqual(html.staff.scripts, ['houses.js', 'before.js', 'widget.js']);
  assert.ok(!('tests' in html.staff.data.words) && !('pvPerDay' in html.staff.data));
  const page = await open(html.staff, { zrcpt_widget_stats: REAL });
  assert.deepEqual(page.sent.map((r) => r.action), ['zrcpt_widget_stats']);
  assert.ok(page.$('#zrcpt-w-lookup') && page.$('#zrcpt-w-generate') && page.$('[data-tab="input"]').textContent === 'New Receipt');
});

/* ---- real receipts ---- */

const STORED = 'https://cdn.example.com/wp-content/uploads/2026/03/photo-1772000000000.jpg';
const SHOWN = LINK + '?photo=aaaaaaaaaaaaaaa1';
const SAVED = PAGE.replace(SHOWN, STORED);
const detail = (more = {}) => ok({ post_id: 101, title: 'Receipt', address: '200 Sample Road', html: SAVED, display_html: PAGE, photo_raw: { [SHOWN]: STORED }, photos: [STORED], state: draft, ...more });

go('a real receipt: the preview shows its photos through its link, and the approval binds to the stored page', async () => {
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_receipt_detail: detail(), zrcpt_approve_receipt: ok({ state: { approved: true } }) });
  await page.press('.zrcpt-w-item-action[data-id="101"]');
  await page.pass(1000);
  assert.equal(page.$('#zrcpt-w-preview-frame').srcdoc, PAGE);
  await page.press('#zrcpt-w-approve-check');
  await page.press('#zrcpt-w-approve-btn');
  assert.equal(page.of('zrcpt_approve_receipt')[0].html_hash, createHash('sha256').update(SAVED).digest('hex'));
});

go('a real receipt: what is to be looked at stands above it before it is approved, and goes with the next one', async () => {
  let n = 0;
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_receipt_detail: () => [detail({ warnings: ['Example <b>board</b>: the records do not name the same grade.', 'And one more.'] }), detail()][n++] });
  await page.press('.zrcpt-w-item-action[data-id="101"]');
  await page.pass(1000);
  const box = page.$('#zrcpt-w-modal-check');
  assert.equal(box.style.display, '');
  assert.equal(box.children.length, 2);
  assert.ok(box.textContent.includes('Example <b>board</b>: the records'), 'the words are text');
  await page.press('#zrcpt-w-modal-close');
  await page.press('.zrcpt-w-item-action[data-id="101"]');
  await page.pass(1000);
  assert.equal(box.textContent + box.style.display, 'none');
});

go('a real receipt: a photo is taken off by its stored address, not the one shown', async () => {
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_receipt_detail: detail(), zrcpt_remove_photos: detail({ html: '<p>x</p>', display_html: '<html><body><p>x</p></body></html>', photo_raw: {}, photos: [], removed_count: 1 }) });
  await page.press('.zrcpt-w-item-action[data-id="101"]');
  await page.pass(1000);
  await page.press(page.$('#zrcpt-w-preview-frame').contentDocument.querySelector('.zrcpt-rm-x'));
  await page.press('#zrcpt-w-delconfirm-yes');
  assert.deepEqual(JSON.parse(page.of('zrcpt_remove_photos')[0].urls), [STORED]);
  assert.ok(page.$('#zrcpt-w-preview-frame').srcdoc.includes('<p>x</p>'));
});

go('with a site that sends no second address, the stored one is used as it was', async () => {
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_receipt_detail: detail({ display_html: undefined, photo_raw: [] }), zrcpt_remove_photos: detail() });
  await page.press('.zrcpt-w-item-action[data-id="101"]');
  await page.pass(1000);
  assert.equal(page.$('#zrcpt-w-preview-frame').srcdoc, SAVED);
  await page.press(page.$('#zrcpt-w-preview-frame').contentDocument.querySelector('.zrcpt-rm-x'));
  await page.press('#zrcpt-w-delconfirm-yes');
  assert.deepEqual(JSON.parse(page.of('zrcpt_remove_photos')[0].urls), [STORED]);
});

go('what Find shows of an invoice: its whole number, and the amount in the business\'s money', async () => {
  const of = (number, more = {}) => ({ type: 'invoice', is_invoice: true, selectable: true, suggested: false, number, customer_name: 'Jordan <i>Example</i>', amount: '480.00', ...more });
  const matches = [of('INV-1001'), of('A-1001', { reference: 'Gate & rail' }), of('B-1001', { amount: '0.00', receipted: { permalink: 'https://app.example.com/receipt/one-two-three-four/' } })];
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_smart_lookup: ok({ matches }) });
  page.$('#zrcpt-w-lookup-input').value = 'INV-1001';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  assert.equal(page.of('zrcpt_smart_lookup')[0].query, 'INV-1001', 'asked for as it was typed');
  assert.deepEqual(page.$$('.zrcpt-w-badge-inv').map((b) => b.textContent), ['Invoice #INV-1001', 'Invoice #A-1001', 'Invoice #B-1001']);
  assert.deepEqual(page.$$('.zrcpt-w-lookup-ref').map((r) => r.textContent), ['\u00A3480.00', 'Ref: Gate & rail \u00B7 \u00A3480.00'], 'no stray dot, and nothing where there is no sum');
  assert.equal(page.$$('.zrcpt-w-inv-flag').length, 1, 'only the one that has a receipt says so');
});

go('no invoice found: the invoice itself can be uploaded, where it can be read', async () => {
  const none = { zrcpt_widget_stats: REAL, zrcpt_smart_lookup: ok({ matches: [] }) };
  const page = await open(html.staff, none);
  page.$('#zrcpt-w-lookup-input').value = 'Jordan';
  await page.press('#zrcpt-w-lookup-btn');
  assert.ok(!page.$('#zrcpt-w-invoice-drop').shown);
  await page.press('.zrcpt-w-upload-instead');
  for (const id of ['zrcpt-w-invoice-drop', 'zrcpt-w-photos-drop', 'zrcpt-w-date', 'zrcpt-w-generate']) assert.ok(page.$('#' + id).shown, id);
  const est = await open(html.staff, { ...none, zrcpt_smart_lookup: ok({ matches: [{ type: 'estimate', number: '111', customer_name: 'Jordan', is_invoice: false }] }) });
  est.$('#zrcpt-w-lookup-input').value = 'Jordan';
  await est.press('#zrcpt-w-lookup-btn');
  assert.ok(est.$('.zrcpt-w-upload-instead'), 'only an estimate: the same offer');
  const closed = await open(html.closed, none);
  closed.$('#zrcpt-w-lookup-input').value = 'Jordan';
  await closed.press('#zrcpt-w-lookup-btn');
  assert.ok(closed.$('#zrcpt-w-lookup-error').shown && !closed.$('.zrcpt-w-upload-instead'), 'without the Ai it is not offered');
});

go('the photo check stops a receipt: the sets are placed again by the address it went by, to be answered for', async () => {
  const staff = { ...html.staff, data: { ...html.staff.data, hasMedia: '1' } };
  const photo = (status) => ({ media_id: 303, attachment_id: 903, url: STORED, thumb: STORED, place_media_id: 303, place: { status, why: '' } });
  const set = (status) => ({ id: 's1', photos: [photo(status)], photo_count: 1, date_input: '2026-03-20', selectable: true, house_status: status, needs_count: 0, houses: [] });
  const page = await open(staff, {
    zrcpt_widget_stats: REAL,
    zrcpt_smart_lookup: ok({ matches: [{ type: 'invoice', number: '118', customer_name: 'Jordan Example', is_invoice: true, selectable: true, suggested: true, lines: [], customer_detail: { address: '12 Example Lane, Springfield' } }] }),
    zrcpt_match_media: (r) => ok({ available: true, sessions: [set(r.address === '12 Example Lane, Northtown' ? 'off_site' : 'near_this')], total_photos: 1 }),
    zrcpt_upload_photo: ok({ url: STORED, id: 7, thumbnail: STORED }),
    zrcpt_generate: { success: false, data: { message: 'This receipt was not made: <b>1</b> photo.', house_address: '12 Example Lane, Northtown' } },
  });
  page.$('#zrcpt-w-lookup-input').value = 'Jordan';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  assert.deepEqual(page.of('zrcpt_match_media').map((r) => r.address), ['12 Example Lane, Springfield']);
  assert.equal(page.$('[data-wh-vouch]'), null, 'nothing to answer yet');
  page.$('#zrcpt-w-photos-file').files = [new File(['x'], 'a.jpg')];
  page.$('#zrcpt-w-photos-file').fire('change');
  await page.settle();
  await page.press('#zrcpt-w-upload-confirm');
  page.$('#zrcpt-w-date').value = '2026-03-20';
  await page.press('#zrcpt-w-generate');
  await page.settle();
  assert.equal(page.$('#zrcpt-w-error-msg').textContent, 'This receipt was not made: <b>1</b> photo.', 'said as text');
  assert.deepEqual(page.of('zrcpt_match_media').map((r) => r.address), ['12 Example Lane, Springfield', '12 Example Lane, Northtown']);
  assert.ok(page.$('[data-wh-vouch="303"]'), '"Include anyway" can be answered now');
});

/** A staff page with one set of photos under INV-1001: [media id, status, more]. */
async function withSet(photos, houseStatus, more = {}) {
  const place = (status) => ({ status, why: status === 'near_this' ? 'Only this house is near.' : `Because of ${status}.` });
  const set = () => ({
    id: 'set-1', photo_count: photos.length, date_input: '2026-03-20', selectable: true, house_status: houseStatus, needs_count: 1,
    houses: [{ key: 'inv:INV1001', label: '12 Example Lane', address: '12 Example Lane', letter: 'A', is_target: true }, { key: 'job:4', label: '200 <b>Sample</b> Road', address: '200 <b>Sample</b> Road', letter: 'B' }],
    photos: photos.map(([id, status, extra]) => ({ media_id: id, attachment_id: 900 + id, url: `https://app.example.com/${id}.jpg`, thumb: `https://app.example.com/${id}.jpg`, place_media_id: id, place: place(status), ...extra })),
  });
  const page = await open({ ...html.staff, data: { ...html.staff.data, hasMedia: '1' } }, {
    zrcpt_widget_stats: REAL,
    zrcpt_smart_lookup: ok({ matches: [{ type: 'invoice', number: 'INV-1001', customer_name: 'Jordan Example', is_invoice: true, selectable: true, suggested: true, lines: [], customer_detail: { address: '12 Example Lane, Springfield' } }] }),
    zrcpt_match_media: () => ok({ available: true, sessions: [set()], total_photos: photos.length }),
    zrcpt_file_photos: ok({ filed: 1 }), zrcpt_generate: ok({ post_id: 9, address: '12 Example Lane', state: draft, warnings: [] }), ...more,
  });
  page.$('#zrcpt-w-lookup-input').value = 'INV-1001';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  return page;
}
const opened1 = (page) => !!page.$('.zrcpt-w-sess-photos-lg');

go('a photo that cannot go on this receipt is left out of its set, says why, and cannot be put back', async () => {
  const page = await withSet([[1, 'near_this'], [2, 'filed_other'], [3, 'near_this', { used: true }]], 'this_house');
  await page.press('.zrcpt-w-sess');
  assert.deepEqual(page.$$('.zrcpt-w-ph-offlabel').map((l) => l.textContent), ['Filed to another house', 'On another receipt']);
  assert.deepEqual(page.$$('.zrcpt-w-ph-toggle').map((t) => t.getAttribute('data-mid')), ['1'], 'only the photo that can go on it has a tick to press');
  assert.ok(page.$('[data-role="count"]').textContent.startsWith('1 of 3 photos included'));
  page.$('#zrcpt-w-date').value = '2026-03-20';
  await page.press('#zrcpt-w-generate');
  const sent = page.of('zrcpt_generate')[0];
  assert.deepEqual([JSON.parse(sent.photo_data).map((p) => p.id), JSON.parse(sent.invoice_numbers)], [[901], ['INV-1001']]);
  const none = await withSet([[2, 'filed_other']], 'filed_other');
  await none.press('.zrcpt-w-sess');
  assert.equal(none.$('[data-role="count"]').textContent, 'None of these photos can go on this receipt.');
});

go('"Which house?": a button for each house, for the photos in question only, and an answer can be changed', async () => {
  const page = await withSet([[1, 'near_this'], [2, 'which_house'], [3, 'filed_other']], 'which_house');
  const names = () => page.$$('[data-wh-file]').map((b) => b.textContent);
  assert.deepEqual(names(), ['This house: 12 Example Lane', 'House B: 200 <b>Sample</b> Road', 'Neither'], 'a street line is text');
  assert.equal(page.$('.zrcpt-wh-why').textContent, 'Because of which_house.', 'the reason of a photo that is asked about, not of one that is settled');
  let kept = true;
  page.$('[data-wh-file="job:4"]').fire('keydown', { key: 'Enter', preventDefault() { kept = false; } });
  assert.ok(kept && !opened1(page), 'Enter presses the button; it does not open the set');
  await page.press('[data-wh-file="inv:INV1001"]');
  assert.ok(!opened1(page), 'and so does a tap');
  let row = page.of('zrcpt_file_photos')[0];
  assert.deepEqual([row.media_ids, row.house_key, row.house_address], ['[2]', 'inv:INV1001', '12 Example Lane']);
  assert.equal(page.of('zrcpt_match_media').length, 2, 'the sets are asked for again');

  assert.ok(page.$('.zrcpt-wh-note').textContent.startsWith('Photos left out of this receipt because they are filed to another house: 1.'));
  await page.press('[data-wh-again]');
  assert.equal(page.$('.zrcpt-wh-note').querySelectorAll('[data-wh-file]').length, 3);
  await page.press(page.$('.zrcpt-wh-note').querySelector('[data-wh-file="inv:INV1001"]'));
  row = page.of('zrcpt_file_photos')[1];
  assert.deepEqual([row.media_ids, row.house_key], ['[3]', 'inv:INV1001'], 'only the photo that had been filed away');
});

/** Find on a staff page with these invoices, and these photo sets. */
async function found(matches, more = {}) {
  const page = await open({ ...html.staff, data: { ...html.staff.data, hasMedia: '1' } }, { zrcpt_widget_stats: REAL, zrcpt_smart_lookup: ok({ matches }), zrcpt_match_media: ok({ available: true, sessions: [] }), ...more });
  page.$('#zrcpt-w-lookup-input').value = 'Example';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  return page;
}
const inv = (number, customer_id, more = {}) => ({ type: 'invoice', is_invoice: true, selectable: true, suggested: false, number, customer_id, customer_name: 'Customer ' + customer_id, lines: [], ...more });
const set = (id, mids, more = {}) => ({ id, role: 'older', photo_count: mids.length, date_display: 'Mar 20', date_input: '2026-03-20', selectable: true, photos: mids.map((m) => ({ media_id: m, attachment_id: 900 + m, url: `https://app.example.com/${m}.jpg` })), ...more });

go('invoices of several customers: said, each under the name, and only one customer\'s can be ticked', async () => {
  const page = await found([inv('111', '501'), inv('113', '502'), inv('112', '501'), inv('114', '503', { selectable: false, receipted: { permalink: LINK } })], { zrcpt_match_media: ok({ available: true, sessions: [] }) });
  assert.equal(page.$('.zrcpt-w-lookup-hint2').textContent, '4 invoices of 3 different customers. Pick one customer: a receipt is for one.');
  assert.deepEqual(page.$$('.zrcpt-w-lookup-customer').map((h) => h.textContent), ['Customer 501', 'Customer 502', 'Customer 503']);
  assert.deepEqual(page.$$('.zrcpt-w-badge-inv').map((b) => b.textContent), ['Invoice #111', 'Invoice #112', 'Invoice #113', 'Invoice #114'], 'one customer\'s after another\'s');
  const box = (i) => page.$(`.zrcpt-w-inv-cb[data-i="${i}"]`);
  const on = () => page.$$('.zrcpt-w-inv-cb:checked').map((c) => c.getAttribute('data-i')).sort();
  for (const i of [0, 2]) await page.press(box(i));
  assert.deepEqual(on(), ['0', '2'], 'two of one customer go together');
  await page.press(box(1));
  assert.deepEqual(on(), ['1'], 'another customer\'s takes the ticks off');
  await page.press('.zrcpt-w-inv-override');
  assert.deepEqual(on(), ['3'], 'and so does making one again');
  await page.press(box(0));
  await page.press('#zrcpt-w-use-invoices');
  await page.settle();
  assert.deepEqual(JSON.parse(page.of('zrcpt_match_media')[0].invoice_numbers), ['111']);
});

go('a material in grades and colours: everything at Auto, a second grade only after a first, and again as it was picked', async () => {
  const graded = printed('staff', 'grades');
  const key = graded.data_key;
  const at = (page, what) => page.$(`[data-pick="${what}"]`);
  const choose = (page, what, v) => { at(page, what).value = v; page.$('[data-zrcpt-material]').fire('change'); };
  const matches = [inv('112', '501', { suggested: true }), inv('113', '501', { selectable: false, receipted: { permalink: LINK, material: { [key]: { grade: 'heavy', also: 'light', colour: 'white' } } } })];
  const page = await open({ ...graded, data: { ...graded.data, hasMedia: '1' } }, { zrcpt_widget_stats: REAL, zrcpt_match_media: ok({ available: true, sessions: [set('s1', [1])], total_photos: 1 }), zrcpt_smart_lookup: ok({ matches }), zrcpt_generate: ok({ post_id: 9, address: '12 Example Lane', state: draft, warnings: ['Look at <b>this</b>.'], materials: ['Example board: Heavy duty, White'] }) });
  assert.equal(page.$$('[data-zrcpt-material]').length, 1, 'only a material that has any');
  assert.equal(page.$('[data-zrcpt-material]').querySelector('legend').textContent, 'Example board & co');
  assert.equal(at(page, 'also').closest('label').style.display, 'none');
  choose(page, 'grade', 'heavy');
  assert.equal(at(page, 'also').closest('label').style.display, '');
  choose(page, 'also', 'heavy');
  assert.equal(at(page, 'also').value, '', 'the same one twice is one');
  choose(page, 'also', 'light');
  choose(page, 'grade', '');
  assert.equal(at(page, 'also').value, '', 'back on Auto, nothing of the choice stays');

  page.$('#zrcpt-w-lookup-input').value = 'Example';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  await page.press('.zrcpt-w-inv-override');
  await page.press('#zrcpt-w-use-invoices');
  await page.settle();
  assert.deepEqual(['grade', 'also', 'colour'].map((w) => at(page, w).value), ['heavy', 'light', 'white'], 'a receipt made again starts from what was picked for it');
  choose(page, 'colour', 'grey');
  page.$('#zrcpt-w-date').value = '2026-03-20';
  await page.press('.zrcpt-w-sess');
  await page.press('#zrcpt-w-generate');
  await page.settle();
  const sent = page.of('zrcpt_generate')[0];
  assert.deepEqual(['grade', 'also', 'colour'].map((w) => sent[`material[${key}][${w}]`]), ['heavy', 'light', 'grey']);
  assert.equal(page.$('#zrcpt-w-res-material').textContent.trim(), 'Material: Example board: Heavy duty, White', 'what it states is said beside it');
  await page.press('#zrcpt-w-new-after');
  assert.deepEqual(['grade', 'also', 'colour'].map((w) => at(page, w).value), ['', '', ''], 'the next receipt starts at Auto');
  assert.equal(html.staff.html.includes('data-zrcpt-material'), false, 'a business without grades sees nothing of it');
});

go('several invoices of one customer: the photos of all of them are asked for', async () => {
  const page = await found([inv('112', '501'), inv('INV-2001', '501', { selectable: false, receipted: { permalink: LINK } })]);
  assert.ok(page.$('.zrcpt-w-lookup-hint2').textContent.startsWith('2 invoices for this customer.') && page.$$('.zrcpt-w-lookup-customer').length === 0);
  await page.press('.zrcpt-w-inv-cb[data-i="0"]');
  await page.press('.zrcpt-w-inv-override');
  await page.press('#zrcpt-w-use-invoices');
  await page.settle();
  const sent = page.of('zrcpt_match_media')[0];
  assert.deepEqual(JSON.parse(sent.invoice_numbers), ['112', 'INV-2001'], 'so a photo of the second one\'s own receipt is free for it');
  assert.ok(!('near_lat' in sent) && !('near_lng' in sent));
});

go('the receipts a customer has on file are said before one is made, with a warning when there are several', async () => {
  const file = (post_id, invoices, more = {}) => ({ post_id, customer_id: '501', permalink: LINK, address: '12 <b>Example</b> Lane', install_date: 'March 20th, 2026', invoices, ...more });
  const page = await found([inv('112', '501'), inv('113', '501')], { zrcpt_smart_lookup: ok({ matches: [inv('112', '501'), inv('113', '501')], customer_receipts: [file(1, ['111', 'INV-2001']), file(2, [], { address: '200 Sample Road', install_date: '', created: 'Mar 2, 2026' })] }) });
  assert.equal(page.$('.zrcpt-w-onfile-head').textContent, 'Receipts on file for this customer (2)');
  assert.ok(page.$('.zrcpt-w-onfile-warn').textContent.includes('more than one job'));
  assert.deepEqual(page.$$('.zrcpt-w-onfile-row').map((r) => r.textContent), ['Invoice #111, #INV-2001 12 <b>Example</b> Lane \u00B7 March 20th, 2026view \u2197', 'No invoice number 200 Sample Road \u00B7 Mar 2, 2026view \u2197'], 'as text');
  const one = await found([inv('112', '501'), inv('113', '502')], { zrcpt_smart_lookup: ok({ matches: [inv('112', '501'), inv('113', '502')], customer_receipts: [file(1, ['111'])] }) });
  assert.ok(one.$('.zrcpt-w-onfile') && !one.$('.zrcpt-w-onfile-warn') && one.$$('.zrcpt-w-onfile').length === 1, 'one receipt: no warning, and only under its own customer');
  const none = await found([inv('112', '501'), inv('113', '501')]);
  assert.equal(none.$('.zrcpt-w-onfile'), null);
});

go('the sets go on the receipt in the order they were chosen, and each can be moved', async () => {
  const page = await found([inv('111', '501', { suggested: true })], { zrcpt_match_media: ok({ available: true, team: true, sessions: [set('sess-0', [1, 2], { by_name: 'Riley <i>Example</i>' }), set('sess-1', [3]), set('sess-2', [4], { has_used: true, selectable: false })] }), zrcpt_generate: ok({ post_id: 9, state: draft }) });
  assert.ok(page.$('#zrcpt-w-photoset-hint').textContent.startsWith('Your team has 3 photo sets'));
  assert.equal(page.$('.zrcpt-w-sess-by').textContent, 'Taken by Riley <i>Example</i>');
  const tick = (sid) => page.press(`.zrcpt-w-sess-cb[data-sid="${sid}"]`);
  await tick('sess-1');
  assert.equal(page.$('.zrcpt-w-sess-order'), null, 'one set has no order');
  await tick('sess-0');
  const order = () => page.$$('.zrcpt-w-sess-included').map((c) => c.getAttribute('data-sid'));
  assert.deepEqual(order(), ['sess-1', 'sess-0'], 'as they were chosen, the ones on the receipt first');
  assert.deepEqual(page.$$('.zrcpt-w-sess-order span').map((x) => x.textContent), ['Set 1 of 2 on the receipt', 'Set 2 of 2 on the receipt']);
  assert.ok(page.$('.zrcpt-w-sess-move[data-sid="sess-1"][data-move="-1"]').disabled && page.$('.zrcpt-w-sess-move[data-sid="sess-0"][data-move="1"]').disabled);
  await page.press('.zrcpt-w-sess-move[data-sid="sess-0"][data-move="-1"]');
  assert.deepEqual(order(), ['sess-0', 'sess-1']);
  page.$('#zrcpt-w-date').value = '2026-03-20';
  await page.press('#zrcpt-w-generate');
  assert.deepEqual(JSON.parse(page.of('zrcpt_generate')[0].photo_data).map((p) => p.id), [901, 902, 903]);
});

go('an answer that comes late never shows under the next customer', async () => {
  const page = await found([inv('111', '501'), inv('112', '501')]);
  const real = page.win.fetch;
  let late;
  page.win.fetch = (url, o) => (o.body.get('action') === 'zrcpt_match_media' && !late ? new Promise((r) => { late = () => r({ json: () => Promise.resolve(ok({ available: true, sessions: [set('sess-0', [1])] })) }); }) : real(url, o));
  await page.press('.zrcpt-w-inv-cb[data-i="0"]');
  await page.press('#zrcpt-w-use-invoices');
  await page.press('#zrcpt-w-lookup-change');
  page.answers.zrcpt_smart_lookup = ok({ matches: [inv('113', '502')] });
  page.$('#zrcpt-w-lookup-input').value = 'other';
  await page.press('#zrcpt-w-lookup-btn'); // one invoice: taken at once
  await page.settle();
  late();
  await page.settle();
  assert.ok(page.$('#zrcpt-w-lookup-confirmed').textContent.includes('Customer 502') && page.$$('.zrcpt-w-sess').length === 0, 'the first customer\'s photos are not offered for the second');
});

go('a made receipt says what to check before it is approved, and the steps say what happens', async () => {
  let answer;
  const page = await open(html.staff, { zrcpt_widget_stats: REAL, zrcpt_smart_lookup: ok({ matches: [] }), zrcpt_upload_photo: ok({ url: STORED, id: 7, thumbnail: STORED }) });
  page.$('#zrcpt-w-lookup-input').value = 'Jordan';
  await page.press('#zrcpt-w-lookup-btn');
  await page.press('.zrcpt-w-upload-instead');
  page.$('#zrcpt-w-invoice-file').files = [new File(['x'], 'invoice.pdf', { type: 'application/pdf' })];
  page.$('#zrcpt-w-invoice-file').fire('change');
  page.$('#zrcpt-w-photos-file').files = [new File(['x'], 'a.jpg')];
  page.$('#zrcpt-w-photos-file').fire('change');
  await page.settle();
  await page.press('#zrcpt-w-upload-confirm');
  page.$('#zrcpt-w-date').value = '2026-03-20';
  const real = page.win.fetch;
  page.win.fetch = (url, o) => { const p = real(url, o); return o.body.get('action') === 'zrcpt_generate' ? new Promise((r) => { answer = () => r({ json: () => Promise.resolve(ok({ post_id: 9, address: '12 Example Lane', state: draft, warnings: ['Check the count: <b>none</b> was found.'] })) }); }) : p; };
  await page.press('#zrcpt-w-generate');
  const step = () => page.$('#zrcpt-w-status-text').textContent;
  assert.equal(step(), html.staff.data.words.steps[0]);
  await page.pass(20001);
  assert.equal(step(), html.staff.data.words.steps[1]);
  assert.ok(!/gemini|claude|opus|sonnet|gpt|llama|mistral/i.test(html.staff.data.words.steps.join(' ')), 'no step names a model');
  answer();
  await page.settle();
  const said = page.$('#zrcpt-w-res-next').querySelector('.zrcpt-w-res-warn');
  assert.ok(said && said.textContent.includes('Check the count: <b>none</b> was found.'), 'said as text');
  assert.ok(page.$('#zrcpt-w-res-next').textContent.includes('No email has been sent'));
});

const REDO = { receipted: { permalink: LINK, before: 2 }, selectable: false };
const at = (mids, times, more) => { const s = set('sess-0', mids, more); s.photos.forEach((p, i) => { p.captured_at = `2026-03-20 ${times[i]}:00`; }); return s; };
async function withSets(sessions, one = {}, more = {}) {
  const page = await found([inv('111', '501', { suggested: true, ...one })], { zrcpt_match_media: () => ok({ available: true, sessions }), zrcpt_generate: ok({ post_id: 9, state: draft }), ...more });
  if (one.receipted) { await page.press('.zrcpt-w-inv-override'); await page.press('#zrcpt-w-use-invoices'); await page.settle(); }
  page.$('#zrcpt-w-date').value = '2026-03-20';
  return page;
}
const generated = async (page) => { await page.press('#zrcpt-w-generate'); const r = page.of('zrcpt_generate').pop(); return { after: JSON.parse(r.photo_data).map((p) => p.id), before: r.before_photo_data ? JSON.parse(r.before_photo_data).map((p) => p.id) : null, clear: r.before_clear || '' }; };
const does = (d) => `[data-before="${d}"]`;
const to = (mid, where) => `.zrcpt-w-to-b[data-mid="${mid}"][data-to="${where}"]`;

go('before photos: shut and silent until somebody opens them', async () => {
  const page = await withSets([set('sess-0', [1, 2])]);
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  assert.ok(page.$('#zrcpt-w-before').textContent.startsWith('Before photos (optional)') && page.$(does('open')).textContent === 'Add before photos');
  assert.equal(page.$$('.zrcpt-w-to').length, 0, 'every photo has its one button, as ever');
  assert.deepEqual(await generated(page), { after: [901, 902], before: null, clear: '' });
});

go('before photos: a whole set, single photos to each side, and never a set by guess', async () => {
  const page = await withSets([set('sess-0', [1, 2, 3], { captured_at: '2026-03-20 15:00:00' }), set('sess-1', [4, 5], { captured_at: '2026-03-19 09:00:00' }), set('sess-2', [6], { house_status: 'off_site' })]);
  await page.press('.zrcpt-w-sess[data-sid="sess-0"]');
  await page.press(does('open'));
  assert.equal(page.$(does('set:sess-1')).getAttribute('aria-pressed'), 'false', 'nothing says that this set is of this house: it is offered, not taken');
  assert.ok(!page.$(does('set:sess-0')) && !page.$(does('set:sess-2')), 'nor one on the receipt, nor one taken elsewhere');
  await page.press(does('set:sess-1'));
  assert.equal(page.$('.zrcpt-w-before-sum').textContent, 'Before photos for this receipt: 2');
  await page.press(to(1, 'before'));
  await page.press(to(2, 'out'));
  await page.press(to(5, 'after'));
  assert.equal(page.$('[data-role="count"]').textContent, 'After: 1 \u00B7 Before: 1 \u00B7 Out: 1');
  assert.deepEqual(await generated(page), { after: [903, 905], before: [904, 901], clear: '' });
});

go('before photos: the set before it is taken by itself only when it is surely of this house', async () => {
  const page = await withSets([set('sess-0', [1], { captured_at: '2026-03-20 15:00:00', house_status: 'this_house' }), set('sess-1', [2], { captured_at: '2026-03-21 09:00:00', house_status: 'this_house' }), set('sess-2', [3], { captured_at: '2026-03-19 09:00:00', house_status: 'this_house' })]);
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  await page.press(does('open'));
  assert.equal(page.$(does('set:sess-2')).getAttribute('aria-pressed'), 'true');
  assert.equal(page.$(does('set:sess-1')).getAttribute('aria-pressed'), 'false', 'one taken later shows no before');
  await page.press(does('shut'));
  assert.deepEqual(await generated(page), { after: [901], before: null, clear: '' }, 'and shut again, nothing goes');
});

go('before photos: the earlier photos of a visit in two goes', async () => {
  const page = await withSets([at([1, 2, 3, 4], ['09:00', '09:02', '11:30', '11:31'])]);
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  await page.press(does('open'));
  assert.equal(page.$(does('split')).getAttribute('aria-pressed'), 'true');
  await page.press(does('split'));
  assert.equal(page.$('.zrcpt-w-before-sum').textContent, 'No before photos chosen yet.');
  await page.press(does('split'));
  assert.deepEqual(await generated(page), { after: [903, 904], before: [901, 902], clear: '' });
  const steady = await withSets([at([1, 2, 3], ['09:00', '09:25', '09:50'])]);
  await steady.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  await steady.press(does('open'));
  assert.equal(steady.$(does('split')), null, 'a steady round is no visit in two goes');
});

go('before photos: added here, and Generate waits for them; one that fails says so', async () => {
  let n = 0;
  const page = await withSets([set('sess-0', [1])], {}, { zrcpt_upload_photo: () => (n++ ? { success: false, data: 'Too large.' } : ok({ url: STORED, id: 77, thumbnail: STORED })) });
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  await page.press(does('open'));
  const real = page.win.fetch;
  let go2;
  page.win.fetch = (url, o) => (go2 ? real(url, o) : new Promise((r) => { go2 = () => real(url, o).then(r); }));
  page.$('#zrcpt-w-before-file').files = [new File(['x'], 'a.jpg')];
  page.$('#zrcpt-w-before-file').fire('change');
  await page.settle();
  assert.ok(page.$('#zrcpt-w-generate').disabled);
  go2();
  await page.settle();
  assert.ok(!page.$('#zrcpt-w-generate').disabled);
  page.$('#zrcpt-w-before-file').files = [new File(['x'], 'b.jpg')];
  page.$('#zrcpt-w-before-file').fire('change');
  await page.settle();
  assert.ok(page.$('#zrcpt-w-before').textContent.includes('A photo could not be added.') && page.$('.zrcpt-w-thumb.error').getAttribute('title') === 'Too large.');
  await page.press('.zrcpt-w-thumb.error .zrcpt-w-thumb-rm');
  assert.equal(page.$('.zrcpt-w-thumb.error'), null);
  assert.deepEqual(await generated(page), { after: [901], before: [77], clear: '' });
});

go('before photos: a receipt made again keeps those it has, until somebody takes them off', async () => {
  const page = await withSets([set('sess-0', [1]), set('sess-1', [2])], REDO);
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  assert.ok(page.$('#zrcpt-w-before').textContent.includes('Before photos on this receipt now: 2. They stay on it'));
  assert.equal((await generated(page)).clear, '');
  await page.press('#zrcpt-w-retry');
  await page.press(does('off'));
  assert.ok(page.$('#zrcpt-w-before').textContent.includes('will have no before photos'));
  assert.equal((await generated(page)).clear, '1');
  await page.press(does('keep'));
  assert.equal((await generated(page)).clear, '');
  await page.press(does('open'));
  assert.deepEqual(await generated(page), { after: [901], before: null, clear: '' }, 'opened with none chosen: those it has stay');
});

go('what was chosen is still chosen after "Which house?" is answered, also when the sets come under other names', async () => {
  let turn = 0;
  const house = { house_status: 'which_house', needs_count: 1, houses: [{ key: 'k', letter: 'A', address: '1 Example Lane', is_target: true, label: 'A' }] };
  const page = await found([inv('111', '501', { suggested: true })], {
    zrcpt_match_media: () => (turn++ ? ok({ available: true, sessions: [set('sess-0', [9]), set('sess-1', [1, 2, 3]), set('sess-2', [4]), set('sess-3', [5])] })
      : ok({ available: true, sessions: [set('sess-0', [1, 2, 3], { ...house, photos: [1, 2, 3].map((m) => ({ media_id: m, attachment_id: 900 + m, url: `https://app.example.com/${m}.jpg`, place_media_id: m, place: { status: m === 1 ? 'which_house' : 'near_this' } })) }), set('sess-1', [4]), set('sess-2', [5])] })),
    zrcpt_file_photos: ok({ filed: 1 }), zrcpt_generate: ok({ post_id: 9, state: draft }),
  });
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-1"]');
  await page.press('.zrcpt-w-sess[data-sid="sess-0"]');
  await page.press('.zrcpt-w-ph-toggle[data-mid="2"]');
  await page.press(does('open'));
  await page.press(does('set:sess-2'));
  await page.press(to(3, 'before'));
  await page.press('[data-wh-file="k"]');
  await page.settle();
  assert.equal(page.of('zrcpt_match_media').length, 2);
  page.$('#zrcpt-w-date').value = '2026-03-20';
  assert.deepEqual(await generated(page), { after: [904, 901], before: [905, 903], clear: '' });
});

go('"Which house?": photos can be left out of an answer, distances are said, and a filed photo says who filed it', async () => {
  const page = await withSet([[1, 'which_house'], [2, 'which_house'], [3, 'filed_this', { place: { status: 'filed_this', filed: '12 Example Lane, by Riley <b>Example</b>, Mar 20' } }]], 'which_house');
  assert.equal(page.$('.zrcpt-wh strong').textContent, 'Which house? 2 photos could be of another house.');
  assert.ok(page.$$('.zrcpt-wh-note')[0].textContent.includes('Photos that somebody filed to this house: 1.12 Example Lane, by Riley <b>Example</b>, Mar 20'));
  await page.press('[data-wh-pic="1"]');
  assert.ok(page.$('.zrcpt-wh').textContent.includes('Your answer is about 1 of 2 photos.') && page.$('[data-wh-pic="1"]').getAttribute('aria-pressed') === 'false');
  await page.press('[data-wh-pic="2"]');
  assert.ok(page.$('[data-wh-file="job:4"]').disabled, 'an answer about no photo');
  await page.press('[data-wh-pic="2"]');
  page.answers.zrcpt_file_photos = { success: false, data: { message: 'Those photos are not yours to file.' } };
  await page.press('[data-wh-file="job:4"]');
  assert.ok(page.$('[role="alert"]').textContent === 'Those photos are not yours to file.' && page.dialogs === 0 && !page.$('[data-wh-file="job:4"]').disabled, 'a refusal is said in its place');
  page.answers.zrcpt_file_photos = ok({ filed: 1 });
  await page.press('[data-wh-file="job:4"]');
  assert.deepEqual(page.of('zrcpt_file_photos').map((r) => r.media_ids), ['[2]', '[2]']);
});

go('photos to sort: a list that opens, and a set that leaves it once it is answered for', async () => {
  const place = { status: 'which_house', why: 'Too close to tell apart.' };
  const sort = (id, mids) => ({ id, date_display: 'Mar 20', needs_count: mids.length, house_status: 'which_house', photos: mids.map((m) => ({ media_id: m, place_media_id: m, url: `https://app.example.com/${m}.jpg`, place })), houses: [{ key: 'job:1', letter: 'A', address: '12 Example Lane', label: 'x', away: 'About 40 ft from the photos', exact: 'Roughly known.' }, { key: 'job:2', letter: 'B', address: '14 Example Lane', label: 'y' }] });
  const page = await open({ ...html.staff, data: { ...html.staff.data, hasMedia: '1' } }, { zrcpt_widget_stats: REAL, zrcpt_photos_to_sort: ok({ sets: [sort('sort-1', [1, 2]), sort('sort-2', [3])] }), zrcpt_file_photos: ok({ filed: 1 }) });
  await page.settle();
  const box = page.$('#zrcpt-w-sort');
  assert.ok(box.textContent.startsWith('Photos to sort (2)') && !box.querySelector('[data-wh-file]'), 'shut at first');
  await page.press('.zrcpt-w-sort-head');
  assert.equal(box.querySelector('[data-wh-file="job:1"]').textContent, 'House A: 12 Example LaneAbout 40 ft from the photos. Roughly known.');
  await page.press('[data-wh-pic="2"]');
  await page.press('[data-wh-file="job:2"]');
  assert.deepEqual(JSON.parse(page.of('zrcpt_file_photos')[0].media_ids), [1]);
  assert.ok(box.textContent.startsWith('Photos to sort (2)'), 'its other photo is still to sort');
  await page.press('[data-wh-file="job:1"]');
  assert.deepEqual(JSON.parse(page.of('zrcpt_file_photos')[1].media_ids), [2]);
  assert.ok(box.textContent.startsWith('Photos to sort (1)'));
  await page.press('[data-wh-file="none"]');
  assert.equal(box.style.display, 'none');
  const none = await open({ ...html.staff, data: { ...html.staff.data, hasMedia: '1' } }, { zrcpt_widget_stats: REAL });
  assert.equal(none.$('#zrcpt-w-sort').style.display, 'none', 'no answer, no list');
});

go('without photos: a box for it only where the business allows it, only while no photo is chosen', async () => {
  const no = await withSets([]);
  assert.ok(no.$('#zrcpt-w-no-photos') === null && no.$('#zrcpt-w-generate').disabled);
  const allowed = printed('staff', 'no-photos');
  const page = await open({ ...allowed, data: { ...allowed.data, hasMedia: '1' } }, { zrcpt_widget_stats: REAL, zrcpt_smart_lookup: ok({ matches: [inv('111', '501', { suggested: true })] }), zrcpt_match_media: ok({ available: true, sessions: [set('sess-0', [1])] }), zrcpt_generate: ok({ post_id: 9, state: draft }) });
  const shown = () => page.$('#zrcpt-w-no-photos-wrap').style.display !== 'none';
  assert.ok(!shown(), 'not before there is a job');
  page.$('#zrcpt-w-lookup-input').value = 'Example';
  await page.press('#zrcpt-w-lookup-btn');
  await page.settle();
  assert.ok(shown() && page.$('#zrcpt-w-generate').disabled);
  const tick = async () => { page.$('#zrcpt-w-no-photos').checked = true; page.$('#zrcpt-w-no-photos').fire('change'); await page.settle(); };
  await tick();
  assert.ok(!page.$('#zrcpt-w-generate').disabled);
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  assert.ok(!shown() && !page.$('#zrcpt-w-no-photos').checked, 'a photo takes the tick away');
  await page.press('.zrcpt-w-sess-cb[data-sid="sess-0"]');
  assert.ok(page.$('#zrcpt-w-generate').disabled, 'it has to be chosen again');
  await tick();
  page.$('#zrcpt-w-date').value = '';
  await page.press('#zrcpt-w-generate');
  assert.equal(page.of('zrcpt_generate').length, 0, 'no photo says the day, so somebody has to');
  assert.equal(page.$('#zrcpt-w-date-source').textContent, '(choose the day the work was done)');
  page.$('#zrcpt-w-date').value = '2026-03-20';
  page.$('#zrcpt-w-date').fire('input');
  assert.equal(page.$('#zrcpt-w-date-source').textContent, '', 'said once');
  await page.press('#zrcpt-w-generate');
  const sent = page.of('zrcpt_generate')[0];
  assert.deepEqual([sent.photo_data, sent.no_photos], ['[]', '1']);
});
