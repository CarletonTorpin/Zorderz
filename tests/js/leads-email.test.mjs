/**
 * The Leads page script: an email to a lead, from its card.
 *
 *   node --test tests/js/leads-email.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { bootLeads } from './support/leads-dom.mjs';

const RIGHTS = ['can_mark_contacted', 'view_contact_info', 'view_batch_history'];
const lead = (id, more = {}) => ({
  id, batch_id: 41, first_name: 'Casey', last_name: 'Sample', email: `c${id}@example.com`, phone: '555-0100', city: 'Springfield', score: 80,
  purchase_summary: '2 widgets', purchase_history: '[]', contact_status: 'pending', callback_on: null, no_email: 0, no_email_undo: 0, ...more,
});
const GROUP = { id: 41, premise: 'Widgets', is_test: 0, owner_user_id: 2, owner_name: 'Jordan', filed_at: '2026-03-02 17:14:00', total: 2, open: 2, contacted: 0, skipped: 0, closed: false, view: 'all', how: {} };
const draft = (more = {}) => ({
  draft_id: 7, lead_id: 1, subject: 'Your widgets', body: 'Hi Casey,\n\nHow are the widgets?\n\nJordan', to_label: 'Casey Sample <c1@example.com>', send: { ready: true, why: '', label: 'Send' },
  mail_app: true, heads_up: null, read_only: false, unique: { compared: 1, retried: false, close: false }, voice_state: 'full', rules_used: 0, learns: false, ...more,
});
const SENT = { sent: true, via: 'inbox', at: '2026-03-02 17:20:00', draft_id: 7, edited: false, lead: { id: 1, contact_status: 'contacted', callback_on: '' }, group: '' };
const LOGGED = { logged: true, via: 'mail_app', draft_id: 7, lead: { id: 1, contact_status: 'contacted', callback_on: '' }, group: '' };

/** A page with group 41 open: leads 1 and 2. */
async function open(answers = {}, data = {}, leads = [lead(1), lead(2, { first_name: 'Riley' })]) {
  const page = bootLeads({
    data: { userId: 2, features: RIGHTS, userEmailName: 'Jordan', userPhone: '555-0142', emailVoice: { subjects: ['Hello, {name}', 'Checking in, {name}'], openers: ['It’s been {time}.'], offers: ['Anything else we can do?'], fallback_product: 'your order' }, ...data },
    answers: {
      zl_widget_summary: {}, zl_widget_batches: { batches: [] }, zl_groups_list: { scope: 'mine', groups: [GROUP], unfiled: [] }, zl_group_leads: { group: GROUP, leads },
      zl_draft_email: draft(), zl_send_lead_email: SENT, zl_log_email: LOGGED, zl_no_email: p => ({ lead_id: +p.lead_id, no_email: +p.on, no_email_undo: +p.on }), ...answers,
    },
  });
  await page.settle();
  await page.click('.zl-lg-row');
  return page;
}
const EMAIL = '.zl-btn-email[data-lead-id="1"]';
const panel = (page, id = 1) => page.$(`.zl-lc-panel[data-panel-lead="${id}"]`);
const buttons = page => panel(page).querySelectorAll('.zl-lc-mail-acts button, .zl-lc-mail-acts a').filter(b => !b.hidden).map(b => b.textContent.trim());
const said = page => page.text('.zl-lc-panel .zl-lc-mail-msg');
const only = (post, ...fields) => assert.deepEqual(Object.keys(post).sort(), ['action', 'nonce', ...fields].sort());

test('Email: a draft for this customer, asked for once; pressed again it closes, and opens again as it was left', async () => {
  const page = await open({ zl_draft_email: { hold: true, then: draft({ rules_used: 3, learns: true }) } });
  await page.click(EMAIL);
  assert.equal(said(page), 'Writing a draft…');
  assert.ok(page.$$('.zl-lc-btn[data-lead-id="1"]').every(b => b.disabled), 'this lead waits');
  assert.ok(page.$$('.zl-lc-btn[data-lead-id="2"]').every(b => !b.disabled), 'the others do not');
  await page.release();
  const p = page.sent('zl_draft_email')[0];
  only(p, 'lead_id', 'again');
  assert.deepEqual([p.lead_id, p.again], ['1', '0']);
  assert.equal(page.text('.zl-lc-mail-to'), 'To Casey Sample <c1@example.com>');
  assert.deepEqual([page.$('.zl-lc-mail-subject').value, page.$('.zl-lc-mail-body').value], ['Your widgets', 'Hi Casey,\n\nHow are the widgets?\n\nJordan']);
  assert.deepEqual(buttons(page), ['Send', 'Open in Mail', 'Try another', 'Close']);
  assert.equal(page.text('.zl-lc-mail-learn'), 'Uses 3 of your writing rules. Your edits here teach your drafts over time.');
  assert.equal(page.$$('.zl-lc-mail-why').length, 0);
  page.type('.zl-lc-mail-body', 'Hi Casey, mine now.');
  await page.click(EMAIL);
  assert.equal(panel(page).hidden, true);
  await page.click(EMAIL);
  assert.equal(page.$('.zl-lc-mail-body').value, 'Hi Casey, mine now.', 'what was written is still there');
  assert.equal(page.sent('zl_draft_email').length, 1);
});

test('without learning nothing is said about it; a draft close to another in the group says so', async () => {
  const page = await open({ zl_draft_email: draft({ unique: { compared: 4, retried: true, close: true } }) });
  await page.click(EMAIL);
  assert.equal(page.$$('.zl-lc-mail-learn').length, 0);
  assert.match(page.text('.zl-lc-mail-why'), /^This one reads close to another email in this group\./);
});

test('Send: five seconds with Undo in reach, then one request with what the fields hold; said once the card is drawn again', async () => {
  const page = await open();
  await page.click(EMAIL);
  page.type('.zl-lc-mail-subject', ' Your two widgets ');
  await page.click('.zl-lc-mail-send');
  assert.equal(page.text('.zl-lc-mail-count'), 'Sending in 5…');
  assert.ok(page.doc.activeElement.classList.contains('zl-lc-mail-undo'), 'Undo has the focus');
  assert.deepEqual([page.$('.zl-lc-mail-subject').readOnly, page.$('.zl-lc-mail-body').readOnly], [true, true]);
  assert.ok(page.$$('.zl-lc-btn[data-lead-id="1"]').every(b => b.disabled));
  assert.equal(page.$('.zl-lc-mail-undo').disabled, false);
  await page.click(EMAIL);
  await page.tick(4000);
  assert.equal(page.text('.zl-lc-mail-count'), 'Sending in 1…');
  assert.equal(page.sent('zl_send_lead_email').length, 0, 'nothing went yet');
  await page.tick(1000);
  const p = page.sent('zl_send_lead_email');
  assert.equal(p.length, 1);
  only(p[0], 'lead_id', 'draft_id', 'subject', 'body');
  assert.deepEqual([p[0].lead_id, p[0].draft_id, p[0].subject, p[0].body], ['1', '7', 'Your two widgets', 'Hi Casey,\n\nHow are the widgets?\n\nJordan']);
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Sent from your mailbox.');
  assert.equal(page.sent('zl_group_leads').length, 2, 'the group is read again');
  await page.tick(20000);
  assert.equal(page.sent('zl_send_lead_email').length, 1);
  await page.click(EMAIL);
  assert.equal(page.sent('zl_draft_email').length, 2, 'the next one is written anew');
});

test('Undo: nothing goes, and it can be sent later', async () => {
  const page = await open();
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-send');
  await page.tick(4900);
  await page.click('.zl-lc-mail-undo');
  await page.tick(20000);
  assert.equal(page.sent('zl_send_lead_email').length, 0);
  assert.equal(said(page), 'Not sent.');
  assert.ok(page.doc.activeElement.classList.contains('zl-lc-mail-msg'), 'the focus is not lost');
  assert.deepEqual([buttons(page), page.$('.zl-lc-mail-body').readOnly, page.$('.zl-lc-mail-send').disabled], [['Send', 'Open in Mail', 'Try another', 'Close'], false, false]);
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  assert.equal(page.sent('zl_send_lead_email').length, 1);
});

test('the five seconds stop the moment the card cannot be seen, and the card says so', async () => {
  const ways = {
    'the page is hidden': page => page.hide(),
    'the page goes': page => page.leave(),
    'the app is put away': page => { page.$('.dash-widget-container').classList.add('zdz-parked'); },
    'what holds it is folded': page => { page.$('.zl-w-lead-card').parentNode.style.display = 'none'; },
  };
  for (const [name, go] of Object.entries(ways)) {
    const page = await open();
    await page.click(EMAIL);
    await page.click('.zl-lc-mail-send');
    await page.tick(3000);
    go(page);
    await page.tick(20000);
    assert.equal(page.sent('zl_send_lead_email').length, 0, name);
    assert.equal(said(page), 'Not sent: the card was out of sight before the 5 seconds were up. Press Send to send it.', name);
    assert.ok(buttons(page).includes('Send'), name);
  }
  const live = await open();
  await live.click(EMAIL);
  live.$('.dash-widget-container').classList.add('zdz-parked', 'zdz-parked-live');
  await live.click('.zl-lc-mail-send');
  await live.tick(5000);
  assert.equal(live.sent('zl_send_lead_email').length, 1, 'an app kept live is in sight');
});

test('drawn again while it counts: not sent, said on the new card, and the draft is kept', async () => {
  const page = await open();
  await page.click(EMAIL);
  page.type('.zl-lc-mail-body', 'My own words.');
  await page.click('.zl-lc-mail-send');
  await page.tick(2000);
  await page.click('.zl-btn-skip-instant[data-lead-id="2"]');
  await page.tick(20000);
  assert.equal(page.sent('zl_send_lead_email').length, 0);
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Not sent: the list was drawn again before the 5 seconds were up. Press Email to send it.');
  await page.click(EMAIL);
  assert.equal(page.$('.zl-lc-mail-body').value, 'My own words.');
});

test('what cannot go is said before the seconds begin', async () => {
  const page = await open();
  await page.click(EMAIL);
  for (const [body, words] of [['  ', 'Write a subject and a message first.'], ['Hi [name], hello', 'Fill in or take out the [bracketed] part before sending.'], ['x'.repeat(10001), 'The subject is at most 200 characters and the message at most 10,000.']]) {
    page.type('.zl-lc-mail-body', body);
    await page.click('.zl-lc-mail-send');
    assert.equal(said(page), words);
    assert.equal(page.$('.zl-lc-mail-count'), null);
  }
  await page.tick(10000);
  assert.equal(page.sent('zl_send_lead_email').length, 0);
});

test('Try another: at once when nothing was changed, and never over their own words without asking', async () => {
  const page = await open({ zl_draft_email: (p, n) => draft({ draft_id: 6 + n, body: 'Draft ' + n }) });
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-again');
  assert.deepEqual(page.sent('zl_draft_email').map(p => p.again), ['0', '1']);
  assert.equal(page.$('.zl-lc-mail-body').value, 'Draft 2');
  page.type('.zl-lc-mail-body', 'Mine');
  await page.click('.zl-lc-mail-again');
  assert.match(page.text('#zl-modal-box'), /^Replace your edits\?Try another writes a new draft in place of this one, and your edits go\./);
  await page.click('#zl-modal-cancel');
  assert.equal(page.$('.zl-lc-mail-body').value, 'Mine');
  await page.click('.zl-lc-mail-again');
  await page.click('#zl-modal-confirm');
  assert.equal(page.$('.zl-lc-mail-body').value, 'Draft 3');
  page.type('.zl-lc-mail-body', 'Mine again');
  page.set('zl_draft_email', { fail: { message: 'Today\'s 40 drafts are written. More tomorrow.', fallback: true, heads_up: null } });
  await page.click('.zl-lc-mail-again');
  await page.click('#zl-modal-confirm');
  assert.equal(said(page), 'No other draft: Today\'s 40 drafts are written. More tomorrow.');
  assert.equal(page.$('.zl-lc-mail-body').value, 'Mine again', 'the last one is still here, with its edits');
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  assert.equal(page.sent('zl_send_lead_email')[0].draft_id, '9');
});

test('emailed within a day: the server says when, and a second one goes only on their word, after the same seconds', async () => {
  const page = await open({ zl_send_lead_email: (p, n) => (n === 1 ? { fail: { message: 'This customer was emailed less than a day ago (Mar 2, 9:14 AM). Send another only if you mean to.', recent: true, recent_id: 55 } } : SENT) });
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  assert.match(said(page), /^This customer was emailed less than a day ago/);
  assert.deepEqual(buttons(page).slice(0, 2), ['Send another anyway', 'Send']);
  await page.click('.zl-lc-mail-anyway');
  assert.equal(page.text('.zl-lc-mail-count'), 'Sending in 5…');
  await page.tick(5000);
  const p = page.sent('zl_send_lead_email');
  assert.equal(p.length, 2);
  only(p[1], 'lead_id', 'draft_id', 'subject', 'body', 'resend', 'resend_after');
  assert.deepEqual([p[1].resend, p[1].resend_after], ['1', '55']);
});

test('one that may have gone is never sent again from here: they say whether it went', async () => {
  const MAYBE = { fail: { message: 'It may have gone. Check your Sent folder before sending again.', unsure: true, draft_id: 7 } };
  for (const [button, went, words] of [['.zl-lc-mail-went', '1', null], ['.zl-lc-mail-notgone', '0', 'Marked as not sent. Press Email to write it again.']]) {
    const page = await open({ zl_send_lead_email: MAYBE });
    await page.click(EMAIL);
    await page.click('.zl-lc-mail-send');
    await page.tick(5000);
    assert.match(said(page), /^It may have gone\./);
    assert.deepEqual(buttons(page), ['It went', 'It didn\'t go', 'Close']);
    assert.equal(page.$('.zl-lc-mail-body').readOnly, true);
    await page.click('.zl-lc-mail-close');
    await page.click(EMAIL);
    assert.deepEqual(buttons(page), ['It went', 'It didn\'t go', 'Close'], 'nor after closing the panel');
    await page.click(button);
    const p = page.sent('zl_log_email')[0];
    only(p, 'lead_id', 'draft_id', 'went');
    assert.deepEqual([p.draft_id, p.went], ['7', went]);
    if (words) {
      assert.equal(said(page), words);
      await page.click(EMAIL);
      assert.equal(page.sent('zl_draft_email').length, 2, 'Email writes a new one at once');
    } else {
      assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Marked as sent from your mailbox.');
    }
  }
});

test('an email of a colleague\'s to them that may have gone cannot be settled here: only Close, and Send asks again', async () => {
  const page = await open({ zl_send_lead_email: { fail: { message: 'An email to this customer may still be going out, or may have gone.', unsure: true, draft_id: 0 } } });
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  assert.deepEqual(buttons(page), ['Close']);
  await page.click('.zl-lc-mail-close');
  await page.click(EMAIL);
  assert.ok(buttons(page).includes('Send'));
});

test('the connection drops while it goes: it may have gone, and is asked for once; a refusal is not sent, in the server\'s words', async () => {
  const page = await open({ zl_send_lead_email: { gone: true } });
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-send');
  await page.tick(60000);
  assert.equal(page.sent('zl_send_lead_email').length, 1);
  assert.equal(said(page), 'The connection dropped while sending, so it may have gone. Check your Sent folder before sending again.');
  assert.deepEqual(buttons(page), ['Close']);
  for (const [answer, words] of [
    [{ http: 403 }, 'Not sent: this page has expired. Copy your message if you changed it, then reload the page.'],
    [{ http: 403, said: 'Unauthorized' }, 'Not sent: Unauthorized'],
    [{ fail: 'Your email app is not connected.' }, 'Not sent: Your email app is not connected.'],
    [{ fail: { message: 'This customer asked not to be emailed.', no_email: true } }, 'Not sent: This customer asked not to be emailed.'],
  ]) {
    const p = await open({ zl_send_lead_email: answer });
    await p.click(EMAIL);
    await p.click('.zl-lc-mail-send');
    await p.tick(5000);
    assert.equal(said(p), words);
    assert.ok(buttons(p).includes('Send'));
    assert.equal(p.sent('zl_send_lead_email').length, 1);
  }
  for (const http of [500, 504]) {
    const p = await open({ zl_send_lead_email: { http } });
    await p.click(EMAIL);
    await p.click('.zl-lc-mail-send');
    await p.tick(60000);
    assert.match(said(p), /it may have gone/);
    assert.equal(p.sent('zl_send_lead_email').length, 1, 'never again by itself');
  }
});

test('a draft that can no longer be sent is let go of: Email writes a new one', async () => {
  const page = await open({ zl_send_lead_email: { fail: { message: 'That draft can no longer be sent. Press Email to write a new one.', closed: true } } });
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  assert.deepEqual([said(page), buttons(page)], ['Not sent: That draft can no longer be sent. Press Email to write a new one.', ['Close']]);
  await page.click(EMAIL);
  assert.equal(page.sent('zl_draft_email').length, 2);
});

test('Open in Mail: their mail app gets the words as they stand; then Sent it, or sending from here after all', async () => {
  const page = await open();
  await page.click(EMAIL);
  page.type('.zl-lc-mail-subject', 'Two & more');
  assert.equal(page.$('.zl-lc-mail-open').getAttribute('href'), 'mailto:c1%40example.com?subject=Two%20%26%20more&body=Hi%20Casey%2C%0D%0A%0D%0AHow%20are%20the%20widgets%3F%0D%0A%0D%0AJordan');
  await page.click('.zl-lc-mail-open');
  await page.tick(0);
  assert.deepEqual(buttons(page), ['Open in Mail', 'Sent it', 'Send from here instead', 'Try another', 'Close'], 'Send steps aside');
  assert.equal(said(page), 'Once it has gone from your mail app, press Sent it.');
  await page.click('.zl-lc-mail-again');
  assert.match(page.text('#zl-modal-box'), /^Did your mail app send it\?If it did, press Sent it\. Otherwise a new draft takes its place, and your edits go\./);
  await page.click('#zl-modal-cancel');
  await page.click('.zl-lc-mail-here');
  await page.click('#zl-modal-confirm');
  assert.ok(buttons(page).includes('Send') && !buttons(page).includes('Sent it'));
  await page.click('.zl-lc-mail-open');
  await page.tick(0);
  page.type('.zl-lc-mail-body', 'Written after the mail app had it');
  await page.click('.zl-lc-mail-logged');
  const p = page.sent('zl_log_email')[0];
  only(p, 'lead_id', 'draft_id', 'subject', 'body');
  assert.deepEqual([p.draft_id, p.subject, p.body], ['7', 'Two & more', 'Hi Casey,\n\nHow are the widgets?\n\nJordan'], 'what the mail app was given');
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Marked as emailed.');
  assert.equal(page.sent('zl_send_lead_email').length, 0);
});

test('what stands in the way is said beside the draft; while another is going out, Open in Mail waits', async () => {
  const page = await open({ zl_draft_email: draft({ heads_up: { message: 'Another email to this customer is going out right now. Try again in a minute.', hold: true } }) });
  await page.click(EMAIL);
  assert.match(page.text('.zl-lc-mail-why'), /^Another email to this customer/);
  assert.deepEqual(buttons(page), ['Send', 'Try another', 'Close']);
  await page.click(EMAIL);
  await page.click(EMAIL);
  assert.deepEqual(buttons(page), ['Send', 'Open in Mail', 'Try another', 'Close'], 'opened again later it is offered; the server checks');
  const off = await open({ zl_draft_email: draft({ send: { ready: false, why: 'Connect your email in the Email app to send from here. Open in Mail works now.', label: 'Send' }, heads_up: { message: 'This customer was emailed less than a day ago.', hold: false } }) });
  await off.click(EMAIL);
  assert.deepEqual(buttons(off), ['Open in Mail', 'Try another', 'Close']);
  assert.deepEqual(off.$$('.zl-lc-mail-why').map(e => e.textContent), ['Connect your email in the Email app to send from here. Open in Mail works now.', 'This customer was emailed less than a day ago.']);
});

test('no draft: the business\'s plain email for their mail app, when the server offers it', async () => {
  const page = await open({ zl_draft_email: { fail: { message: 'Drafting needs the app\'s Ai, which is not set up here.', fallback: true, heads_up: { message: 'This customer was emailed less than a day ago.', hold: false } } } });
  await page.click(EMAIL);
  assert.equal(said(page), 'No draft: Drafting needs the app\'s Ai, which is not set up here.');
  assert.equal(page.text('.zl-lc-mail-why'), 'This customer was emailed less than a day ago.');
  assert.deepEqual(buttons(page), ['Open in Mail', 'Close'], 'Sent it comes once it was opened');
  const href = decodeURIComponent(page.$('.zl-lc-mail-open').getAttribute('href'));
  assert.equal(href, 'mailto:c1@example.com?subject=Checking in, Casey&body=Hi Casey,\r\n\r\nIt’s been a little while.\r\n\r\nAnything else we can do?\r\n\r\nJordan\r\n555-0142');
  await page.click('.zl-lc-mail-open');
  await page.click('.zl-lc-mail-logged');
  const p = page.sent('zl_log_email')[0];
  only(p, 'lead_id', 'subject');
  assert.deepEqual([p.lead_id, p.subject], ['1', 'Checking in, Casey']);
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Marked as emailed.');

  const held = await open({ zl_draft_email: { fail: { message: 'The Ai took too long.', fallback: true, heads_up: { message: 'Another email is going out right now.', hold: true } } } });
  await held.click(EMAIL);
  assert.deepEqual(buttons(held), ['Close']);
});

test('no draft and nothing to offer: said, and Email tries again', async () => {
  for (const [answer, words] of [
    [{ fail: 'You can only act on leads assigned to you.' }, 'No draft: You can only act on leads assigned to you.'],
    [{ fail: { message: 'This customer asked not to be emailed.', no_email: true } }, 'This customer asked not to be emailed.'],
    [{ gone: true }, 'No draft: the connection failed. Try again.'],
    [{ http: 403 }, 'No draft: this page has expired. Reload it and try again.'],
  ]) {
    const page = await open({ zl_draft_email: answer });
    await page.click(EMAIL);
    await page.tick(30000);
    assert.equal(said(page), words);
    assert.deepEqual(buttons(page), ['Close']);
    assert.equal(page.sent('zl_draft_email').length, 1, 'asked once');
    page.set('zl_draft_email', draft());
    await page.click(EMAIL);
    assert.equal(page.$('.zl-lc-mail-subject').value, 'Your widgets');
  }
});

test('a draft that comes after the list was drawn again is kept, and said on the card', async () => {
  const page = await open({ zl_draft_email: { hold: true, then: draft() } });
  await page.click(EMAIL);
  await page.click('.zl-btn-skip-instant[data-lead-id="2"]');
  await page.release();
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'The draft is written. Press Email to see it.');
  await page.click(EMAIL);
  assert.equal(page.$('.zl-lc-mail-subject').value, 'Your widgets');
  assert.equal(page.sent('zl_draft_email').length, 1);
});

test('asked not to be emailed: no Email button, and only whoever may take it back is offered that', async () => {
  const page = await open({}, {}, [lead(1, { no_email: 1, no_email_undo: 1 }), lead(2, { no_email: 1 }), lead(3)]);
  assert.deepEqual(page.$$('.zl-lc-noemail').map(e => e.textContent), ['Asked not to be emailed', 'Asked not to be emailed']);
  assert.deepEqual(page.$$('.zl-btn-email').map(b => b.getAttribute('data-lead-id')), ['3']);
  assert.deepEqual(page.$$('.zl-btn-email-allow').map(b => b.getAttribute('data-lead-id')), ['1']);
  await page.click('.zl-btn-email-allow');
  assert.equal(page.sent('zl_no_email').length, 0, 'asked first');
  assert.match(page.text('#zl-modal-box'), /Change this only if they said they may be\./);
  await page.click('#zl-modal-confirm');
  const p = page.sent('zl_no_email')[0];
  only(p, 'lead_id', 'on');
  assert.deepEqual([p.lead_id, p.on], ['1', '0']);
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'This customer may be emailed again.');
});

test('"They asked not to be emailed", from the draft: asked first, noted, and drawn again; a refusal is said', async () => {
  const page = await open();
  await page.click(EMAIL);
  await page.click('.zl-lc-mail-noemail');
  await page.click('#zl-modal-cancel');
  assert.equal(page.sent('zl_no_email').length, 0);
  await page.click('.zl-lc-mail-noemail');
  await page.click('#zl-modal-confirm');
  assert.deepEqual([page.sent('zl_no_email')[0].on, page.sent('zl_group_leads').length], ['1', 2]);
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'Noted: this customer is not emailed any more.');
  const no = await open({ zl_no_email: { fail: 'That could not be saved. Try again.' } });
  await no.click(EMAIL);
  await no.click('.zl-lc-mail-noemail');
  await no.click('#zl-modal-confirm');
  assert.equal(no.text('.zl-w-lead-card .zl-inline-status'), 'Not saved: That could not be saved. Try again.');
  assert.equal(no.$('.zl-lc-mail-send').disabled, false);
});

test('a Privacy View account reads its draft, sends exactly that one, and has no mail app, phone or list of its own', async () => {
  const mine = draft({ to_label: 'Customer K4 <hidden-email>', subject: 'Your [name] widgets', read_only: true, mail_app: false, learns: false, send: { ready: true, why: '', label: 'Send TEST to your administrator' } });
  const page = await open({ zl_draft_email: mine, zl_send_lead_email: { ...SENT, via: 'test_admin' } }, { pv: true });
  assert.equal(page.$$('.zl-btn-call, .zl-notes-hint').length, 0, 'no phone to call, no notes to ask for');
  await page.click(EMAIL);
  assert.deepEqual(buttons(page), ['Send TEST to your administrator', 'Try another', 'Close']);
  assert.deepEqual([page.$('.zl-lc-mail-subject').readOnly, page.$('.zl-lc-mail-body').readOnly, page.$('.zl-lc-mail-noemail')], [true, true, null]);
  await page.click('.zl-lc-mail-send');
  await page.tick(5000);
  only(page.sent('zl_send_lead_email')[0], 'lead_id', 'draft_id');
  assert.equal(page.text('.zl-w-lead-card .zl-inline-status'), 'TEST sent to your administrator. Nothing went to the customer.');
  const maybe = await open({ zl_draft_email: mine, zl_send_lead_email: { fail: { message: 'It may have gone.', unsure: true } } }, { pv: true });
  await maybe.click(EMAIL);
  await maybe.click('.zl-lc-mail-send');
  await maybe.tick(5000);
  assert.deepEqual(buttons(maybe), ['Close']);
  assert.equal(maybe.sent('zl_log_email').length, 0);
});

test('nothing in a draft can become markup', async () => {
  const bad = '"><img src="x" onerror="1"><b>';
  const page = await open({ zl_draft_email: draft({ to_label: bad, subject: bad, body: '</textarea>' + bad, send: { ready: false, why: bad, label: bad }, heads_up: { message: bad, hold: false } }) });
  await page.click(EMAIL);
  assert.equal(panel(page).querySelectorAll('img, script').length, 0);
  assert.equal(page.$('.zl-lc-mail-body').value, '</textarea>' + bad);
  const send = await open({ zl_draft_email: draft({ send: { ready: true, why: '', label: bad } }) });
  await send.click(EMAIL);
  assert.equal(send.$('.zl-lc-mail-send').textContent, bad);
  assert.equal(panel(send).querySelectorAll('img').length, 0);
  const none = await open({ zl_draft_email: { fail: { message: bad, fallback: true, heads_up: { message: bad, hold: false } } } });
  await none.click(EMAIL);
  assert.equal(panel(none).querySelectorAll('img').length, 0);
  assert.ok(buttons(none).includes('Open in Mail'));
});

test('someone who may not see contact details has no Email button; Skip puts an open draft away', async () => {
  const page = await open({}, { features: ['can_mark_contacted'] });
  assert.equal(page.$$('.zl-btn-email, .zl-btn-call, .zl-lc-noemail').length, 0);
  const p = await open({ zl_group_leads: { hold: false, group: GROUP, leads: [lead(1)] } });
  await p.click(EMAIL);
  p.set('zl_update_contact_status', { hold: true });
  await p.click('.zl-btn-skip-instant[data-lead-id="1"]');
  assert.equal(panel(p).hidden, true);
});

test('the words of a refusal are shown, whatever its status', async () => {
  const page = await open({}, { features: [...RIGHTS, 'can_generate_test'] });
  page.set('zl_start_background', { http: 429, said: { message: 'In Privacy View, at most 10 test searches run a day. Try again tomorrow.' } });
  await page.click('#zl-btn-test');
  assert.match(page.$('#zl-log').textContent, /at most 10 test searches run a day/);
});
