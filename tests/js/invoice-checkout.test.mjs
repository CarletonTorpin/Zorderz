// Invoices' pay page: what its script does with the site's answer, and with what came of a press. The real script, a small page and a stand-in for the card service's.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const code = readFileSync(fileURLToPath(new URL('../../zorderz-apps/apps/invoice/assets/js/checkout.js', import.meta.url)), 'utf8');
const SAY = { off: 'not set up', down: 'could not start', look: 'could not tell', again: 'did not go through', bank: 'bank has to confirm' };
const tick = () => new Promise((r) => setTimeout(r, 5));

/** answer: the site's; confirm: what came of a press; opts.ready: does the card form come; opts.w: more of the page's own values; opts.noStripe: its script did not load */
async function page(answer, confirm, opts = {}) {
  const els = {
    'error-message': { textContent: '' },
    submit: { hidden: true, disabled: false, on: null, addEventListener(_, fn) { this.on = fn; } },
  };
  const seen = { asked: [], secret: null, mounted: null, confirmed: [], reloaded: 0 };
  const window = {
    ZIC_STRIPE_PK: 'pk_test_example', ZIC_PI_URL: 'https://example.com/pi', ZIC_TOKEN: 'tok', ZIC_RETURN: 'https://example.com/pay/tok', ZIC_THANKS: 'https://example.org/thanks', ZIC_FAILED: false, ZIC_SAY: SAY,
    location: { href: '', reload() { seen.reloaded++; } },
    ...opts.w,
  };
  const Stripe = opts.noStripe ? undefined : () => ({
    elements: (o) => {
      seen.secret = o.clientSecret;
      const on = {};
      return { create: () => ({ on: (what, fn) => { on[what] = fn; }, mount: (at) => { seen.mounted = at; (on[opts.ready === false ? 'loaderror' : 'ready'] || (() => {}))(); } }) };
    },
    confirmPayment: async (o) => { seen.confirmed.push(o); return confirm(); },
  });
  const fetch = async (url, how) => { seen.asked.push([url, JSON.parse(how.body)]); return answer(); };
  new Function('window', 'document', 'fetch', 'Stripe', code)(window, { getElementById: (id) => els[id] }, fetch, Stripe);
  await tick();
  return { els, seen, window, said: () => els['error-message'].textContent };
}
const json = (o) => () => ({ json: async () => o });
const open = json({ client_secret: 'pi_1_secret' });
const pressed = async (result) => { const p = await page(open, () => result); await p.els.submit.on(); return p; };

test('the payment the site gives is the one shown, and Pay comes with the form', async () => {
  const { els, seen, said } = await page(open);
  assert.deepEqual(seen.asked, [['https://example.com/pi', { token: 'tok' }]]);
  assert.equal(seen.secret, 'pi_1_secret');
  assert.equal(seen.mounted, '#payment-element');
  assert.equal(els.submit.hidden, false);
  assert.equal(said(), '');
});

test('a form that does not come: no button, and a plain sentence', async () => {
  const { els, said } = await page(open, null, { ready: false });
  assert.equal(els.submit.hidden, true);
  assert.equal(said(), SAY.down);
});

test('paid already: on to the thank-you page', async () => {
  const { seen, window } = await page(json({ code: 'settled', message: 'This invoice is paid already.' }));
  assert.equal(window.location.href, 'https://example.org/thanks');
  assert.equal(seen.secret, null);
});

test('nothing to pay here: the site\'s own sentence, and no button', async () => {
  for (const what of ['under_way', 'check', 'replaced', 'unavailable']) {
    const { els, seen, said, window } = await page(json({ code: what, message: 'about ' + what }));
    assert.equal(said(), 'about ' + what);
    assert.equal(els.submit.hidden, true);
    assert.equal(seen.secret, null);
    assert.equal(window.location.href, '');
  }
});

test('no answer, one that is not JSON, one nobody knows, or no card script: plain words', async () => {
  for (const [answer, opts] of [[() => { throw new Error('offline'); }], [() => ({ json: async () => { throw new Error('html'); } })], [json(null)], [json({ code: 'rest_no_route', message: 'No route was found' })], [open, { noStripe: true }]]) {
    const { els, said } = await page(answer, null, opts);
    assert.equal(said(), SAY.down);
    assert.equal(els.submit.hidden, true);
  }
  assert.equal((await page(open, null, { w: { ZIC_STRIPE_PK: '' } })).said(), SAY.off);
});

test('a card is paid right here; a bank\'s page comes back to this page, which asks how it went', async () => {
  const { seen, window } = await pressed({ paymentIntent: { status: 'succeeded' } });
  assert.equal(seen.confirmed[0].redirect, 'if_required');
  assert.equal(seen.confirmed[0].confirmParams.return_url, 'https://example.com/pay/tok');
  assert.equal(window.location.href, 'https://example.org/thanks');
  assert.equal((await pressed({ paymentIntent: { status: 'processing' } })).window.location.href, 'https://example.org/thanks');
  assert.equal((await page(open, null, { w: { ZIC_FAILED: true } })).said(), SAY.again);
});

test('what did not go through is said, and nobody is thanked for it', async () => {
  for (const [result, words] of [
    [{ error: { type: 'card_error', message: 'Your card was declined.', payment_intent: { status: 'requires_payment_method' } } }, 'Your card was declined.'],
    [{ error: { type: 'validation_error', message: 'Your card number is incomplete.' } }, 'Your card number is incomplete.'],
    [{ error: { type: 'invalid_request_error', message: 'No such payment_intent', payment_intent: { status: 'requires_payment_method' } } }, SAY.again],
    [{ error: { type: 'api_error', message: 'internal' } }, SAY.look],
    [{ paymentIntent: { status: 'requires_action' } }, SAY.bank],
    [undefined, SAY.look],
  ]) {
    const { said, window, els } = await pressed(result);
    assert.equal(said(), words);
    assert.equal(window.location.href, '');
    assert.equal(els.submit.disabled, false);
  }
  const lost = await page(open, () => { throw new Error('offline'); });
  await lost.els.submit.on();
  assert.equal(lost.said(), SAY.look);
});

test('a payment that was cancelled meanwhile: the page is loaded again and says which', async () => {
  const { seen, window } = await pressed({ error: { type: 'invalid_request_error', message: 'x', payment_intent: { status: 'canceled' } } });
  assert.equal(seen.reloaded, 1);
  assert.equal(window.location.href, '');
});

test('paid on another device in the meantime: thanked, not asked again', async () => {
  const { window } = await pressed({ error: { type: 'invalid_request_error', message: 'x', payment_intent: { status: 'succeeded' } } });
  assert.equal(window.location.href, 'https://example.org/thanks');
});

test('Pay pressed twice confirms once, and can be pressed again after a refusal', async () => {
  let done;
  const { els, seen, said } = await page(open, () => new Promise((r) => { done = r; }));
  els.submit.on(); els.submit.on();
  assert.equal(seen.confirmed.length, 1);
  done({ error: { type: 'card_error', message: 'Your card was declined.' } });
  await tick();
  assert.equal(said(), 'Your card was declined.');
  els.submit.on();
  assert.equal(seen.confirmed.length, 2);
  assert.equal(said(), '');
});
