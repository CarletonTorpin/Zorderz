/**
 * The script on a customer's page of an estimate or invoice: "viewed" once after the page has loaded, "engaged" once on the
 * first real scroll, each posted to the page's own address with the page's token, and nothing else.
 *
 *   node --test tests/js/desk-view.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const FILE = fileURLToPath(new URL('../../zorderz-apps/apps/estimate/assets/js/desk-view.js', import.meta.url));
const SRC = readFileSync(FILE, 'utf8');
const URL_ = 'https://app.example.com/estimate/' + 'k'.repeat(43) + '/';

/** A page: its attributes, its height, whether it has loaded, and what the browser can do. */
function page({ attrs = { 'data-pt': 'a'.repeat(64), 'data-v': '3', 'data-url': URL_ }, height = 2000, ready = 'loading', beacon = true, fetch = true, start = 0 } = {}) {
	const on = {};
	const out = { beacons: [], fetches: [], touched: [] };
	const w = {
		pageYOffset: start,
		addEventListener(name, f) { (on[name] = on[name] || []).push(f); },
		removeEventListener(name, f) { on[name] = (on[name] || []).filter((x) => x !== f); },
	};
	class FormData { constructor() { this.fields = {}; } append(k, v) { this.fields[k] = v; } }
	w.navigator = beacon === null ? {} : { sendBeacon(url, fd) { if (beacon === 'throws') { throw new Error('no'); } out.beacons.push([url, fd.fields]); return beacon; } };
	if (fetch) { w.fetch = (url, o) => { out.fetches.push([url, o]); return Promise.reject(new Error('offline')); }; }
	for (const k of ['localStorage', 'sessionStorage']) {
		Object.defineProperty(w, k, { get() { out.touched.push(k); return {}; } });
	}
	const document = {
		body: attrs ? { getAttribute: (k) => attrs[k] ?? null, scrollHeight: height } : null,
		documentElement: { scrollHeight: height, scrollTop: 0 },
		readyState: ready,
	};
	Object.defineProperty(document, 'cookie', { get() { out.touched.push('cookie'); return ''; }, set() { out.touched.push('cookie'); } });
	const ctx = vm.createContext({ window: w, document, FormData, Math });
	vm.runInContext(SRC, ctx);
	return {
		out,
		load() { (on.load || []).slice().forEach((f) => f()); },
		scroll(y) { w.pageYOffset = y; (on.scroll || []).slice().forEach((f) => f()); },
		listening: (name) => (on[name] || []).length,
	};
}
const levels = (list) => list.map((b) => b[1].level);

test('viewed once, after the page has loaded, with the page\'s own token', () => {
	const p = page();
	assert.equal(p.out.beacons.length, 0, 'not before it has loaded');
	p.load();
	p.load();
	assert.deepEqual(p.out.beacons, [[URL_, { act: 'seen', level: 'viewed', pt: 'a'.repeat(64), v: '3' }]]);
	assert.equal(p.out.fetches.length, 0);
});

test('a page that has loaded already is viewed at once', () => {
	assert.deepEqual(levels(page({ ready: 'complete' }).out.beacons), ['viewed']);
});

test('engaged once, on the first real scroll', () => {
	const p = page();
	p.load();
	p.scroll(60);
	p.scroll(100);
	assert.deepEqual(levels(p.out.beacons), ['viewed'], 'a nudge is not reading');
	p.scroll(101);
	p.scroll(900);
	assert.deepEqual(levels(p.out.beacons), ['viewed', 'engaged']);
	assert.equal(p.listening('scroll'), 0, 'and it stops listening');
});

test('a short page needs a quarter of its height', () => {
	const p = page({ height: 200 });
	p.load();
	p.scroll(50);
	assert.deepEqual(levels(p.out.beacons), ['viewed']);
	p.scroll(51);
	assert.deepEqual(levels(p.out.beacons), ['viewed', 'engaged']);
});

test('a page reopened part-way down counts from where it opened', () => {
	const p = page({ start: 700 });
	p.load();
	p.scroll(760);
	assert.deepEqual(levels(p.out.beacons), ['viewed']);
	p.scroll(801);
	assert.deepEqual(levels(p.out.beacons), ['viewed', 'engaged']);
});

test('without a beacon it is a fetch that outlives the page, and a failure is nothing', async () => {
	for (const beacon of [null, false, 'throws']) {
		const p = page({ beacon });
		p.load();
		assert.equal(p.out.fetches.length, 1, String(beacon));
		const [url, o] = p.out.fetches[0];
		assert.equal(url, URL_);
		assert.deepEqual([o.method, o.keepalive, o.credentials, o.redirect], ['POST', true, 'same-origin', 'manual']);
		assert.deepEqual(o.body.fields, { act: 'seen', level: 'viewed', pt: 'a'.repeat(64), v: '3' });
	}
	const p = page({ beacon: null, fetch: false });
	p.load();
	await new Promise((r) => setImmediate(r));
	assert.equal(p.out.fetches.length, 0);
});

test('a page without its token (a preview, a notice) sends nothing', () => {
	for (const attrs of [{}, { 'data-pt': 'x' }, { 'data-url': URL_ }, null]) {
		const p = page({ attrs, ready: 'complete' });
		p.load();
		p.scroll(500);
		assert.deepEqual([p.out.beacons.length, p.out.fetches.length], [0, 0]);
	}
});

test('it keeps nothing in the browser, and any browser can read it', () => {
	const p = page();
	p.load();
	p.scroll(500);
	assert.deepEqual(p.out.touched, []);
	const code = SRC.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
	assert.doesNotMatch(code, /=>|\blet\b|\bconst\b|\bclass\b|`|\.\.\.|\?\.|\?\?/);
	assert.doesNotMatch(code, /innerHTML|document\.write|eval|location|cookie|Storage/);
});
