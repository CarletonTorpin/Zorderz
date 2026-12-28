/*
 * Map links (zorderz/assets/js/app.js: zdzMapsUrl, and the contact card that uses it).
 *
 * Apple Maps looks an address up near wherever the device thinks it is, and a device without GPS can be wrong by a
 * country. So on an Apple device a checked map point is pinned, with the address as its label; words alone say the
 * business's country after them when it has given one; a point that is not one, or a town's, is never used. Google's links
 * take the words as they are, and a business that sends addresses to another service gets no Apple pin behind its back.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read, run } from './support/page.mjs';

const SRC = read('zorderz/assets/js/app.js');
const APPLE = {
  'an iPad on iOS 12': 'Mozilla/5.0 (iPad; CPU OS 12_0 like Mac OS X) AppleWebKit/605.1.15 Version/12.0 Mobile/15E148 Safari/604.1',
  'an iPad asking for the desktop site': 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/15.6 Safari/605.1.15',
  'an iPhone': 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 Version/26.1 Mobile/15E148 Safari/604.1',
  'the app on the Home Screen': 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148',
};
const OTHER = {
  'an Android phone': 'Mozilla/5.0 (Linux; Android 15) AppleWebKit/537.36 Chrome/141.0.0.0 Mobile Safari/537.36',
  'a Windows computer': 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/141.0.0.0 Safari/537.36',
};
const ADDR = '100 Example St, Springfield, ST 12345';
const ENC = encodeURIComponent(ADDR);
const PT = { lat: 12.345678, lng: -98.765432 };
const US = { name: 'United States', known: ['united states', 'usa', 'us', 'united kingdom', 'uk', 'mexico', 'canada'] };
const page = (ua, more = {}) => run(SRC, ['escapeHtml', 'zdzHasChat', 'zdzChatLink', 'zdzMapsUrl', 'zdzMapPoint', 'zdzMapsWords', 'zdzSecondaryChip', 'zdzContactActions', 'renderInlineContact'],
  Object.assign({ navigator: { userAgent: ua }, zdzInlineHandoff() {} }, more));

test('on an Apple device a checked point is pinned, with the address as its label', () => {
  for (const [who, ua] of Object.entries(APPLE)) {
    const p = page(ua, { zdzMapsCountry: US });
    assert.equal(p.zdzMapsUrl(ADDR, { point: PT }), 'https://maps.apple.com/?ll=12.345678,-98.765432&q=' + ENC, who);
    assert.equal(p.zdzMapsUrl(ADDR, { point: PT, directions: true }), 'https://maps.apple.com/?daddr=12.345678,-98.765432', who);
    assert.equal(p.zdzMapsUrl(ADDR, { point: { lat: '12.3456781', lng: '-98.7654321' } }), 'https://maps.apple.com/?ll=12.345678,-98.765432&q=' + ENC, 'numbers sent as text; six places');
    assert.equal(p.zdzMapsUrl(ADDR, PT), 'https://maps.apple.com/?ll=12.345678,-98.765432&q=' + ENC, 'a point handed over on its own');
  }
});

test('words alone say the business\'s country, once', () => {
  const p = page(APPLE['an iPad on iOS 12'], { zdzMapsCountry: US });
  assert.equal(p.zdzMapsUrl(ADDR), 'https://maps.apple.com/?q=' + encodeURIComponent(ADDR + ', United States'));
  assert.equal(p.zdzMapsUrl(ADDR, { directions: true }), 'https://maps.apple.com/?daddr=' + encodeURIComponent(ADDR + ', United States'));
  assert.equal(p.zdzMapsUrl('Springfield'), 'https://maps.apple.com/?q=' + encodeURIComponent('Springfield, United States'));
  for (const a of [ADDR + ', United States', ADDR + ', USA.', ADDR + ' U.S.A.', ADDR + ' US', 'Calle Ejemplo 5, México', '10 Example St, Sampletown, Canada', 'Sampletown, united kingdom ']) {
    assert.equal(p.zdzMapsUrl(a), 'https://maps.apple.com/?q=' + encodeURIComponent(a.trim()), 'a country already there is left alone: ' + a);
  }
  assert.equal(p.zdzMapsUrl('100 Example St, Examplecampus'), 'https://maps.apple.com/?q=' + encodeURIComponent('100 Example St, Examplecampus, United States'), 'a word that only ends in "us" is not a country');
  assert.equal(p.zdzMapsUrl('100 Example St, Sampletown, New Mexico'), 'https://maps.apple.com/?q=' + encodeURIComponent('100 Example St, Sampletown, New Mexico, United States'), 'a region that ends like a country is not one');
  assert.equal(page(APPLE['an iPhone']).zdzMapsUrl(ADDR), 'https://maps.apple.com/?q=' + ENC, 'a business that has not said its country: nothing is guessed');
});

test('a point that is not one is never pinned', () => {
  const p = page(APPLE['an iPhone']);
  for (const [why, bad] of Object.entries({ none: null, empty: {}, zero: { lat: 0, lng: 0 }, 'lat 95': { lat: 95, lng: 1 }, 'lng 200': { lat: 1, lng: 200 }, text: { lat: 'abc', lng: '1' },
    blank: { lat: '', lng: '' }, 'blank lat': { lat: '', lng: '1' }, 'null lat': { lat: null, lng: 1 }, 'no lng': { lat: 1 }, 'a string': '1,2', NaN: { lat: NaN, lng: 1 }, Infinity: { lat: Infinity, lng: 1 } })) {
    assert.equal(p.zdzMapsUrl(ADDR, { point: bad }), 'https://maps.apple.com/?q=' + ENC, why);
  }
  assert.equal(p.zdzMapsUrl('', { point: PT }), '', 'no address, no link');
  assert.equal(p.zdzMapsUrl('  ', { point: PT, directions: true }), '');
});

test('Google\'s links take the words as they are, point or not', () => {
  for (const [who, ua] of Object.entries(OTHER)) {
    const p = page(ua, { zdzMapsCountry: US });
    for (const point of [undefined, PT]) {
      assert.equal(p.zdzMapsUrl(ADDR, { point }), 'https://www.google.com/maps/search/?api=1&query=' + ENC, who);
      assert.equal(p.zdzMapsUrl(ADDR, { point, directions: true }), 'https://www.google.com/maps/dir/?api=1&destination=' + ENC, who);
    }
  }
});

test('a business that uses another map service gets no Apple pin behind its back', () => {
  const own = { appleSearch: 'https://maps.example.com/find?a=', appleDirections: 'https://maps.example.com/go?a=', applePin: '', applePinDirections: '' };
  const p = page(APPLE['an iPhone'], { zdzMapsProviders: own });
  assert.equal(p.zdzMapsUrl(ADDR, { point: PT }), 'https://maps.example.com/find?a=' + ENC);
  assert.equal(p.zdzMapsUrl(ADDR, { point: PT, directions: true }), 'https://maps.example.com/go?a=' + ENC);
  const pinned = page(APPLE['an iPhone'], { zdzMapsProviders: Object.assign({}, own, { applePin: 'https://maps.example.com/pin?at={point}&name={label}' }) });
  assert.equal(pinned.zdzMapsUrl('$& ' + ADDR, { point: PT }), 'https://maps.example.com/pin?at=12.345678,-98.765432&name=' + encodeURIComponent('$& ' + ADDR), 'its own pinned form, filled in as written');
});

test('the contact card pins the house, and a town is only ever words', () => {
  const card = (ua, contact, more) => {
    const mount = { innerHTML: '' };
    page(ua, more).renderInlineContact(mount, { render: 'card', contact }, {});
    return [...mount.innerHTML.matchAll(/href="([^"]*)"/g)].map((m) => m[1].replace(/&amp;/g, '&'));
  };
  const who = { name: 'Alex Example', phone: '555-0142', address: ADDR, city: 'Springfield', map: PT };
  const links = card(APPLE['an iPad on iOS 12'], who, { zdzMapsCountry: US });
  assert.ok(links.includes('https://maps.apple.com/?ll=12.345678,-98.765432&q=' + ENC));
  assert.ok(links.includes('https://maps.apple.com/?daddr=12.345678,-98.765432'));
  assert.ok(links.includes('tel:5550142'));
  const town = card(APPLE['an iPad on iOS 12'], { name: 'Alex Example', phone: '555-0142', city: 'Springfield', map: PT }, { zdzMapsCountry: US });
  assert.ok(town.includes('https://maps.apple.com/?q=' + encodeURIComponent('Springfield, United States')));
  assert.ok(town.every((l) => !l.includes('12.345678')), 'the point is the street\'s, never the town\'s');
  assert.ok(card(OTHER['an Android phone'], who).includes('https://www.google.com/maps/dir/?api=1&destination=' + ENC));
});
