/**
 * The Leads page of the WordPress admin: a customer's name on a lead's card.
 *
 *   node --test tests/js/leads-admin-page.test.mjs
 *
 * The script runs as it ships, over a small stand-in for jQuery that keeps what is written into a page.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import vm from 'node:vm';
import { read } from './support/mini-dom.mjs';

/** Open search 1 with these leads: the HTML of its cards. */
function cards(leads) {
  const on = {}, wrote = {};
  const el = (sel) => new Proxy({}, { get: (_, k) => {
    if (k === 'on') { return (type, target, fn) => { on[type + ' ' + target] = fn; return el(sel); }; }
    if (k === 'data') { return () => 1; }
    if (k === 'is') { return () => false; }
    if (k === 'html') { return (h) => { wrote[sel] = h; return el(sel); }; }
    if (k === 'length') { return 1; }
    return () => el(sel);
  } });
  const $ = (sel) => (typeof sel === 'function' ? sel() : el(sel));
  $.extend = Object.assign;
  $.trim = (s) => String(s || '').trim();
  $.post = $.ajax = (...a) => {
    const o = typeof a[0] === 'object' ? a[0] : { success: a[2] };
    const done = { success: true, data: { batch: {}, leads } };
    if (o.success) { o.success(done); }
    const chain = { done: (f) => { f(done); return chain; }, fail: () => chain, always: () => chain };
    return chain;
  };
  const text = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  const document = { createTextNode: (s) => ({ s: String(s) }), createElement: () => { const d = { innerHTML: '', appendChild(n) { d.innerHTML += text(n.s); } }; return d; } };
  const window = { zlData: { ajaxUrl: '/ajax', nonce: 'n' } };
  vm.runInNewContext(read('zorderz-apps/apps/leads/assets/js/dashboard.js'), { window, document, jQuery: $, zlData: window.zlData, setTimeout, clearTimeout, setInterval, clearInterval, console, confirm: () => true, prompt: () => '', alert() {} });
  on['click .zl-toggle-btn'].call({});
  return wrote['#zl-leads-container-1'];
}
const lead = (more) => ({ id: 5, score: 80, contact_status: 'pending', first_name: 'Shay', last_name: "O'Sample", organization: '', ...more });

test('a company that only repeats the name is not shown beside it, an apostrophe or not', () => {
  for (const [first, last, org] of [['Shay', "O'Sample", "Shay O'Sample"], ['Casey', 'Morgan', ' casey morgan '], ['Robin', 'Oak & Sons', 'Robin Oak & Sons']]) {
    assert.doesNotMatch(cards([lead({ first_name: first, last_name: last, organization: org })]), /zl-card-org/, org);
  }
  assert.match(cards([lead({ organization: "O'Sample Catering" })]), /<span class="zl-card-org">\(O&#39;Sample Catering\)<\/span>/, 'another one is');
  assert.match(cards([lead({ first_name: null, organization: 'Example Co' })]), /<strong>O&#39;Sample<\/strong>/, 'nothing is written for a name that is not there');
});

test('a name stays text wherever it stands', () => {
  const html = cards([lead({ first_name: '"><img src=x onerror=alert(1)>', email: 'a"onmouseover="x@example.com', phone: "5'5" })]);
  assert.doesNotMatch(html, /<img/);
  assert.doesNotMatch(html, /"onmouseover="/);
  assert.match(html, /tel:5&#39;5"/);
});
