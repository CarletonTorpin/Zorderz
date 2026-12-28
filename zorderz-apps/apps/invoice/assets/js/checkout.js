/*
 * The pay page's script. The site gives the invoice's one payment (the same one however often, and on however many
 * devices, this page is opened), the card service's own form is shown for it, and what came of a press is said.
 *
 * A card is paid right here. A bank's own page comes back to this page, which asks the site how it went: nobody is thanked
 * who pressed Cancel there. The card service's own words are shown only for what a customer can put right (a card that was
 * declined, a number typed wrong).
 */
(async function () {
  var SAY = window.ZIC_SAY || {};
  var errEl = document.getElementById('error-message');
  var button = document.getElementById('submit');
  function say(words) { if (errEl) errEl.textContent = words || ''; }
  function paid() { window.location.href = window.ZIC_THANKS; }

  if (!window.ZIC_STRIPE_PK || !window.ZIC_PI_URL) { say(SAY.off); return; }
  var j = {}, stripe = null;
  try {
    stripe = Stripe(window.ZIC_STRIPE_PK);
    var resp = await fetch(window.ZIC_PI_URL, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ token: window.ZIC_TOKEN })
    });
    j = (await resp.json()) || {};
  } catch (e) {}
  /* Paid on another device, or just now on a bank's own page: nothing to pay here. */
  if (j.code === 'settled') { paid(); return; }
  if (!stripe || !j.client_secret) {
    say(['under_way', 'check', 'replaced', 'unavailable'].indexOf(j.code) > -1 && j.message ? j.message : SAY.down);
    return;
  }
  var elements = stripe.elements({ clientSecret: j.client_secret });
  var form = elements.create('payment');
  form.on('ready', function () { button.hidden = false; });   /* not before there is something to fill in */
  form.on('loaderror', function () { button.hidden = true; say(SAY.down); });
  form.mount('#payment-element');
  if (window.ZIC_FAILED) say(SAY.again);

  button.addEventListener('click', async function () {
    if (button.disabled) return;
    button.disabled = true;
    say('');
    var r = {};
    try {
      r = (await stripe.confirmPayment({
        elements: elements,
        redirect: 'if_required',
        confirmParams: { return_url: window.ZIC_RETURN }
      })) || {};
    } catch (e) {}
    var err = r.error || {};
    var state = (r.paymentIntent || err.payment_intent || {}).status;
    if (state === 'succeeded' || state === 'processing') { paid(); return; }
    if (state === 'canceled') { window.location.reload(); return; }   /* a newer link took its place, or it was paid elsewhere: the page says which */
    var open = ['requires_payment_method', 'requires_action', 'requires_confirmation'].indexOf(state) > -1;   /* not paid, says the card service itself: a bank's check that failed or was closed, too */
    if (state === 'requires_action' && !r.error) say(SAY.bank);
    else if (['card_error', 'validation_error'].indexOf(err.type) > -1 && err.message) say(err.message);
    else say(open ? SAY.again : SAY.look);
    button.disabled = false;
  });
})();
