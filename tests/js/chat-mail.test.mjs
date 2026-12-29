/*
 * "What did Alex send me?" in the chat (chat-kit.js reads the messages, chat-mail.js draws them):
 *
 *   - each message is a line that opens; its number is the one "reply to #1" means; its words are text, never HTML;
 *   - the full email and the pictures come from the Email app's own doors, when asked for, once a press;
 *   - what cannot be read is never on the screen as code; Copy gives the words;
 *   - Privacy View and the shared device ask for nothing.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, answered } from './support/chat-page.mjs';

const MAILS = { open: false, items: [
  { id: 71, subject: 'The <b>gate</b>', date: 'May 3, 2:10 pm', from: 'Alex Example', body: 'Hi,\nhere are the pictures.', att: 1 },
  { id: 72, subject: '', date: 'May 1, 9:00 am', from: 'Alex Example', body: '', att: 0 },
] };
const said = (data) => '📬 Here\'s what **Alex Example** sent you, 2 messages:\n\n[ZIB_MAIL]' + JSON.stringify(data) + '[/ZIB_MAIL]\n\n_To answer one of these, say "reply to #1"._';
const I18N = { mailFrom: 'from %s', mailTo: 'to %s', mailNoSubject: '(no subject)', mailNoText: 'No text of its own.', mailFull: 'View full email', mailFullFailed: 'Not loaded.', mailFiles: 'View attachments', mailFilesFailed: 'No files.', mailNoFiles: 'None.', mailFileOnly: '%s (open it in Email)', mailPictureLarge: 'Show the picture large', mailPictureGone: '%s could not be loaded.' };
const CHAT = { mailUrl: '/inbox', features: { mail: true }, i18n: I18N };

async function shown(data, replies = {}, chat = {}) {
  const p = page({ ...answered(typeof data === 'string' ? data : said(data)), ...replies }, { scripts: ['chat-mail.js'], chat: { ...CHAT, ...chat } });
  await p.ask('What did Alex send me?');
  await p.poll();
  return p;
}

test('each message is a line that opens, with its number, who and when, and its words as text', async () => {
  const p = await shown(MAILS);
  const rows = p.box().querySelectorAll('.zana-mail-item');
  assert.equal(rows.length, 2);
  assert.equal(rows[0].querySelector('.zana-mail-subject').textContent, '#1 The <b>gate</b>');
  assert.equal(rows[0].querySelector('.zana-mail-meta').textContent, 'from Alex Example · May 3, 2:10 pm');
  assert.equal(rows[0].querySelector('.zana-mail-body').textContent, 'Hi,\nhere are the pictures.');
  assert.equal(rows[0].getAttribute('open'), null, 'closed until it is opened');
  assert.equal(rows[1].querySelector('.zana-mail-subject').textContent, '#2 (no subject)');
  assert.equal(rows[1].querySelector('.zana-mail-body').textContent, 'No text of its own.');
  assert.equal(rows[0].querySelectorAll('b').length, 0);
  assert.doesNotMatch(p.box().textContent, /ZIB_MAIL|"items"|\{/);
  assert.match(p.box().textContent, /reply to #1/);
});

test('one message alone is open', async () => {
  const p = await shown({ open: true, items: [{ id: 3, subject: 'Hello', to: 'Jordan Example', body: 'Hi.' }] });
  const row = p.box().querySelector('.zana-mail-item');
  assert.equal(row.getAttribute('open'), '');
  assert.equal(row.querySelector('.zana-mail-meta').textContent, 'to Jordan Example');
});

test('the full email replaces the preview; when it does not come the button is there again', async () => {
  const p = await shown(MAILS, { 'GET /inbox/message/71': [new Error('away'), { ok: true, message: { body_text: 'Hi,\nhere are the pictures.\n\nAll the best' } }] });
  const row = p.box().querySelectorAll('.zana-mail-item')[0];
  const press = async () => { row.querySelectorAll('button').find((b) => /full/i.test(b.textContent)).click(); await p.settle(); };
  await press();
  assert.equal(row.querySelector('.zana-mail-err').textContent, 'Not loaded.');
  await press();
  assert.equal(row.querySelector('.zana-mail-body').textContent, 'Hi,\nhere are the pictures.\n\nAll the best');
  assert.equal(row.querySelector('.zana-mail-err'), null);
  assert.equal(row.querySelectorAll('button').some((b) => /full/i.test(b.textContent)), false);
});

test('pictures are shown in place and open large; another file is named; one that does not come is said', async () => {
  const p = await shown(MAILS, {
    'GET /inbox/message/71/attachments': [{ ok: true, images: [{ att_id: 'A/1', name: 'gate.jpg' }, { att_id: 'B', name: 'door.jpg' }, { att_id: 'C', name: 'page.html' }], others: [{ name: 'plan.pdf' }] }],
    'GET /inbox/message/71/attachment?att=A%2F1': [{ ok: true, content_type: 'image/jpeg', data_b64: 'QUJD' }],
    'GET /inbox/message/71/attachment?att=B': [new Error('gone')],
    'GET /inbox/message/71/attachment?att=C': [{ ok: true, content_type: 'text/html', data_b64: 'QUJD' }],
  });
  const row = p.box().querySelectorAll('.zana-mail-item')[0];
  row.querySelectorAll('button').find((b) => /attachments/i.test(b.textContent)).click();
  await p.settle();
  const files = row.querySelector('.zana-mail-files');
  const pics = files.querySelectorAll('button');
  assert.equal(pics.length, 1);
  assert.equal(pics[0].querySelector('img').src, 'data:image/jpeg;base64,QUJD');
  assert.match(files.textContent, /door\.jpg could not be loaded\./);
  assert.match(files.textContent, /page\.html could not be loaded\./, 'only a picture is ever drawn');
  assert.match(files.textContent, /plan\.pdf \(open it in Email\)/);
  pics[0].click();
  assert.equal(p.sheets.length, 1);
  assert.equal(p.sheets[0].body.src, 'data:image/jpeg;base64,QUJD');
  assert.equal(p.box().querySelectorAll('.zana-mail-item')[1].querySelectorAll('button').some((b) => /attachments/i.test(b.textContent)), false, 'a message without files offers none');
});

test('what cannot be read is never shown as code', async () => {
  for (const text of ['Here:\n[ZIB_MAIL]{"items":[{"subject"[/ZIB_MAIL]\nDone.', 'Here:\n[ZIB_MAIL]{"items":[{"subject":"x"', 'Here:\n[ZIB_MAIL]{"items":[]}[/ZIB_MAIL]', 'Here:\n[ZXX_THING]{"a":1}[/ZXX_THING]\nDone.', 'Here:\n[ZXX_THING:7][{"a":1}]']) {
    const p = await shown(text);
    assert.doesNotMatch(p.box().textContent, /ZIB_MAIL|ZXX_THING|\{|"/, text);
    assert.match(p.box().textContent, /Here:/);
  }
});

test('a very long list of messages is drawn whole, not cut in the middle of its data', async () => {
  const items = Array.from({ length: 8 }, (x, i) => ({ id: i + 1, subject: 'No ' + (i + 1), from: 'Alex', body: 'word '.repeat(2500) }));
  const p = await shown({ items });
  assert.equal(p.box().querySelectorAll('.zana-mail-item').length, 8);
  assert.match(p.box().textContent, /reply to #1/);
});

test('a site without the Email app, and an account that may not open records, gets the words and no button', async () => {
  for (const chat of [{ mailUrl: '' }, { features: {} }]) {
    const p = await shown(MAILS, {}, chat);
    assert.equal(p.box().querySelectorAll('.zana-mail-item').length, 2);
    assert.equal(p.box().querySelector('.zana-mail-card').querySelectorAll('button').length, 0);
  }
});

test('Copy gives the messages\' words', async () => {
  const p = await shown(MAILS);
  const text = p.win.ZanaChatKit.plainText(said(MAILS));
  assert.match(text, /1\. The <b>gate<\/b> · Alex Example · May 3, 2:10 pm\nHi,\nhere are the pictures\./);
  assert.doesNotMatch(text, /ZIB_MAIL|"items"/);
});
