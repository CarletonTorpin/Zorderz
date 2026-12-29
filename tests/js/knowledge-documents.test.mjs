/*
 * The Knowledge app's page script (knowledge/assets/js/widget.js), run whole over a small page with a made-up site behind it.
 *
 *   - an older answer never fills the list that a newer question asked for, and a long list goes on with "Show more";
 *   - a document that is no price source reads "Off" (the database sends "0", which is true in JavaScript);
 *   - what the Ai says about one file is never put on another, nor over what the person typed meanwhile;
 *   - whoever filed a document that was not read has it read again, and why something did not work is said on the page;
 *   - a press beside the form keeps what is in it, and an answer that never came says where to look.
 *
 * Run: node --test tests/js/knowledge-documents.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, read, PageEvent } from './support/mini-dom.mjs';

const JS = 'zorderz-apps/apps/knowledge/assets/js/widget.js';
const made = new Set([...read(JS).matchAll(/<\w+[^>]*? id="([\w-]+)"/g)].map((m) => m[1]).concat(['zkv-more', 'zkv-again']));
const ids = [...new Set([...read(JS).matchAll(/getElementById\('([\w-]+)'\)/g)].map((m) => m[1]))].filter((id) => !made.has(id) && !['zkv-vault', 'zkv-loading', 'zkv-doc-list'].includes(id));
const tag = (id) => (/category$/.test(id) ? 'select' : /title$|search-input|apikey|model$/.test(id) && id !== 'zkv-modal-title' && id !== 'zkv-detail-title' ? 'input' : /description|context|paste-input/.test(id) ? 'textarea' : /file-input/.test(id) ? 'input' : 'div');
const HTML = '<div id="zkv-vault">' + ids.map((id) => { const t = tag(id); return t === 'input' ? `<input id="${id}">` : `<${t} id="${id}"></${t}>`; }).join('')
  + '<input type="radio" name="zkv-visibility" value="all_employees" checked><div id="zkv-doc-list"><div id="zkv-loading"></div></div></div>';

const row = (id, more = {}) => ({ id, title: 'Paper ' + id, status: 'indexed', mime_type: 'text/plain', file_url: '#', is_private: '0', file_size: '10', ...more });

/** The app open. `site.answer` gives the answer to one request, or a promise of it. */
async function open(answer, zkv = {}, more = {}, html = HTML) {
  const said = [], asked = [];
  const p = page({
    html,
    globals: {
      zkvData: { ajaxUrl: '/ajax', nonce: 'n', maxUpload: 5e7, isAdmin: true, userId: 7, wpAdmin: '0', ...zkv },
      ...more,
      alert: (t) => said.push(t),
      fetch: async (url, o) => {
        const q = Object.fromEntries([...o.body.entries()]);
        asked.push(q);
        const a = await answer(q, asked);
        if (a === undefined) { return { ok: true, json: async () => ({ success: true, data: q.action === 'zkv_get_categories' ? [] : { documents: [], total: 0 } }) }; }
        if (a === 'lost') { throw new TypeError('Failed to fetch'); }
        return { ok: true, json: async () => a };
      },
    },
  }).run(JS);
  await p.after();
  const $ = (id) => p.doc.getElementById(id);
  const titles = () => p.$$('.zkv-doc-title').map((e) => e.textContent.trim());
  const type = (id, v) => { $(id).value = v; $(id).dispatchEvent(new PageEvent('input', { bubbles: true })); };
  const pick = (...names) => { $('zkv-file-input').files = names.map((n) => new File(['x'], n)); $('zkv-file-input').dispatchEvent(new PageEvent('change', { bubbles: true })); };
  return { p, $, titles, type, pick, said, asked };
}

test('an older answer never fills the list a newer question asked for', async () => {
  const wait = {};
  const a = await open((q) => (q.action === 'zkv_search' ? new Promise((r) => { wait[q.query] = () => r({ success: true, data: [row(q.query === 'pa' ? 1 : 2)] }); }) : undefined));
  a.type('zkv-search-input', 'pa');
  await a.p.after(400);
  a.type('zkv-search-input', 'paper 2');
  await a.p.after(400);
  wait['paper 2'](); await a.p.after();
  wait.pa(); await a.p.after();
  assert.deepEqual(a.titles(), ['Paper 2']);
});

test('a long list goes on with Show more, and no answer says so with a way to try again', async () => {
  let lost = false;
  const a = await open((q) => (q.action !== 'zkv_list_documents' ? undefined : lost ? 'lost' : { success: true, data: { total: 25, pages: 2, documents: Array.from({ length: +q.page === 1 ? 20 : 5 }, (x, i) => row((+q.page - 1) * 20 + i + 1)) } }));
  assert.equal(a.titles().length, 20);
  a.$('zkv-more').click(); await a.p.after();
  assert.equal(a.titles().length, 25);
  assert.equal(new Set(a.titles()).size, 25);
  assert.equal(a.$('zkv-more').style.display, 'none');
  lost = true;
  a.type('zkv-search-input', ' '); await a.p.after(400);
  assert.match(a.$('zkv-doc-list').textContent, /No connection/);
  lost = false;
  a.$('zkv-again').click(); await a.p.after();
  assert.equal(a.titles().length, 20);
});

test('a document that is no price source reads Off, and one the Ai has not read says so', async () => {
  const a = await open((q) => (q.action === 'zkv_list_documents' ? { success: true, data: { total: 1, documents: [row(5, { status: 'failed' })] } }
    : q.action === 'zkv_get_document' ? { success: true, data: row(5, { status: 'failed', processing_error: 'The Ai is not set up yet.', is_pricing_authority: '0', uploaded_by: '7' }) } : undefined));
  assert.match(a.$('zkv-doc-list').textContent, /Not read by the Ai/);
  a.p.$('.zkv-doc-card').click(); await a.p.after();
  assert.equal(a.$('zkv-pricing-toggle-btn').textContent, 'Off');
  assert.match(a.$('zkv-detail-body').textContent, /The Ai is not set up yet\. It is kept/);
});

/** One document open, for an administrator or for somebody else. */
async function opened(doc, more = () => undefined, zkv = {}) {
  const a = await open((q) => (q.action === 'zkv_list_documents' ? { success: true, data: { total: 1, documents: [row(5, doc)] } }
    : q.action === 'zkv_get_document' ? { success: true, data: row(5, { uploaded_by: '7', ...doc }) } : more(q)), zkv);
  a.p.$('.zkv-doc-card').click(); await a.p.after();
  return a;
}

test('whoever filed a document that was not read has it read again, and is told how that went', async () => {
  const say = [{ success: false, data: 'The Ai is busy right now.' }, { success: true, data: { goes_on: '2 of its 5 parts are read', message: 'It is a long one: 2 of its 5 parts are read, and the rest is being read now.' } }, 'lost'];
  const a = await opened({ status: 'failed', may_retry: 1, processing_error: 'The Ai\'s budget for this month is used up.' }, (q) => (q.action === 'zkv_reindex' ? say.shift() : undefined), { isAdmin: false });
  assert.match(a.$('zkv-detail-body').textContent, /budget for this month is used up/);
  const btn = () => a.$('zkv-reindex-btn');
  assert.match(btn().textContent, /Read it again/);
  btn().click(); await a.p.after();
  assert.match(a.$('zkv-reindex-msg').textContent, /did not read it\. The Ai is busy right now\./);
  assert.equal(btn().disabled, false);
  btn().click(); await a.p.after();
  assert.match(a.$('zkv-reindex-msg').textContent, /^It is a long one: 2 of its 5 parts/);
  btn().click(); await a.p.after();
  assert.match(a.$('zkv-reindex-msg').textContent, /^No answer\. It may still be read/);
  assert.equal(a.said.length, 0, 'said on the page');
  const b = await opened({ status: 'failed', may_retry: 0 }, undefined, { isAdmin: false });
  assert.equal(b.$('zkv-reindex-btn'), null);
});

test('an administrator who has a document read again sees at once what was found', async () => {
  let read = false;
  const a = await open((q) => (q.action === 'zkv_reindex' ? (read = true, { success: true, data: { goes_on: '' } })
    : q.action === 'zkv_check_chunks' ? { success: true, data: { chunk_count: 1 } }
      : q.action === 'zkv_list_documents' ? { success: true, data: { total: 1, documents: [row(5, { status: read ? 'indexed' : 'failed' })] } }
        : q.action === 'zkv_get_document' ? { success: true, data: row(5, read ? { synopsis: 'Two years on every lamp.', uploaded_by: '7' } : { status: 'failed', processing_error: 'The Ai is busy right now.', uploaded_by: '7' }) } : undefined));
  a.p.$('.zkv-doc-card').click(); await a.p.after();
  assert.match(a.$('zkv-detail-body').textContent, /The Ai has not read this document/);
  a.$('zkv-reindex-btn').click(); await a.p.after();
  assert.doesNotMatch(a.$('zkv-detail-body').textContent, /has not read this document/);
  assert.match(a.$('zkv-detail-body').textContent, /Two years on every lamp\./);
  assert.equal(a.$('zkv-reindex-msg').textContent, 'The Ai has read it again.');
  assert.match(a.$('zkv-reindex-btn').textContent, /Re-index/);
  assert.doesNotMatch(a.$('zkv-doc-list').textContent, /Not read by the Ai/);
});

test('one piece of a PDF is one chunk', async () => {
  for (const [n, words] of [[1, '1 content chunk'], [3, '3 content chunks']]) {
    const a = await opened({ mime_type: 'application/pdf', synopsis: 'x' }, (q) => (q.action === 'zkv_check_chunks' ? { success: true, data: { chunk_count: n } } : undefined));
    assert.equal(a.$('zkv-chunk-status').textContent, '\u2705 ' + words);
  }
});

test('Re-index All reads every document again, not the newest page of them', async () => {
  const all = Array.from({ length: 53 }, (x, i) => row(i + 1, i === 4 ? { is_private: '1' } : {}));
  const a = await open((q) => (q.action === 'zkv_list_documents' ? { success: true, data: { total: 53, pages: Math.ceil(53 / +q.per_page), documents: all.slice((+q.page - 1) * +q.per_page, +q.page * +q.per_page) } }
    : q.action === 'zkv_reindex' ? { success: +q.document_id !== 7, data: {} } : undefined), {}, { confirm: () => true });
  a.$('zkv-reindex-all-btn').click(); await a.p.after(200);
  const read = a.asked.filter((q) => q.action === 'zkv_reindex').map((q) => +q.document_id);
  assert.equal(new Set(read).size, 52);
  assert.ok(!read.includes(5), 'a Private one is not read');
  assert.match(a.said.join(), /Read by the Ai: 51\. Not read: 1\./);
});

test('a document that keeps its old finding says how the last reading went', async () => {
  const a = await opened({ synopsis: 'About lamps.', processing_error: 'Only 2 of its 3 parts could be read.' });
  assert.match(a.$('zkv-detail-body').textContent, /About lamps\.The last reading: Only 2 of its 3 parts could be read\./);
});

test('why a document cannot be a price source is said, and a quote mark in a title stays one', async () => {
  const a = await opened({ is_pricing_authority: '0', title: 'Door 36" wide', processing_error: null }, (q) => (q.action === 'zkv_toggle_pricing' ? { success: false, data: 'Only a document filed under “Price lists” can be a price source.' } : undefined));
  a.$('zkv-pricing-toggle-btn').click(); await a.p.after();
  assert.equal(a.$('zkv-pricing-toggle-btn').textContent, 'Off');
  assert.match(a.$('zkv-pricing-msg').textContent, /Only a document filed under/);
  assert.equal(a.$('zkv-rename-title').getAttribute('value'), 'Door 36" wide');
});

test('what the Ai says about one file is never put on another, or over what was typed', async () => {
  const wait = [];
  const a = await open((q) => (q.action === 'zkv_preanalyze' ? new Promise((r) => { wait.push((title) => r({ success: true, data: { temp_key: 'key-' + title, suggestions: { title } } })); }) : undefined));
  a.$('zkv-upload-btn').click();
  a.pick('first.txt'); await a.p.after();
  a.$('zkv-file-remove').click();
  a.pick('second.txt'); await a.p.after();
  wait[0]('First'); await a.p.after();
  assert.equal(a.$('zkv-title').value, '');
  assert.deepEqual(a.asked.filter((q) => q.action === 'zkv_discard_temp').map((q) => q.temp_key), ['key-First'], 'its copy is taken back');
  a.type('zkv-title', 'My own title');
  wait[1]('Second'); await a.p.after();
  assert.equal(a.$('zkv-title').value, 'My own title');
  a.$('zkv-submit-upload').click(); await a.p.after();
  const sent = a.asked.find((q) => q.action === 'zkv_upload_document');
  assert.deepEqual([sent.temp_key, sent.title, sent.title_edited], ['key-Second', 'My own title', '1']);
});

test('a press beside the form keeps it, and no answer says where to look', async () => {
  const a = await open((q) => (q.action === 'zkv_upload_document' ? 'lost' : undefined));
  const form = a.$('zkv-upload-modal');
  a.$('zkv-upload-btn').click();
  a.type('zkv-description', 'the signed copy');
  form.click();
  assert.notEqual(form.style.display, 'none');
  a.pick('one.txt'); await a.p.after();
  a.$('zkv-submit-upload').click(); await a.p.after();
  assert.match(a.said.join(), /Look in the list before you send it again/);
  a.$('zkv-modal-close').click();
  assert.equal(form.style.display, 'none');
});

test('whoever may not upload has no button, and an empty list does not send them to one', async () => {
  const without = HTML.replace(/<div id="zkv-upload-btn"><\/div>/, '');
  assert.notEqual(without, HTML);
  const no = await open(() => undefined, { mayUpload: '' }, {}, without);
  assert.match(no.$('zkv-doc-list').textContent, /No documents yet\.$/);
  const yes = await open(() => undefined, { mayUpload: '1' });
  assert.match(yes.$('zkv-doc-list').textContent, /No documents yet\. Tap Upload to add one!$/);
});
