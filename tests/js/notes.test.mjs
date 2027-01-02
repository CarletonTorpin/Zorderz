/**
 * The Notes page script: the home card, the Note sheet, a note's choices, the lists on a Project and on a marketing card,
 * and reminders from the ask bar. Its words and its idea of a reminder come from the app's own PHP, so the page and the
 * server are tested together.
 *
 * Run: node --test tests/js/notes.test.mjs
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { fromPhp, page, aNote, settle } from './support/notes-dom.mjs';

const YES = [
  'remind me to call the supplier', 'Remind me tomorrow to bring the 1/2" screws', 'Hey assistant, could you please remind me on Friday to call', 'remind everyone on the Rivera job to bring gloves',
  'set a reminder for tomorrow', 'reminder: order lamps', 'don’t let me forget the ladder', 'note to self the ladder is in the truck', 'I\'d like you to remind me to call',
  'reminder for the crew to bring the ladder', 'remind us to lock the gate', 'ok so remind me when I\'m back there to check the lamp',
];
const NO = [
  'how do I set a reminder', 'remind me what the gate code is', 'remind me where the ladder is', 'did you remind me to call', 'remind Jordan to call the yard', 'reminders are useful',
  'open notes', 'who sold the most this month', '', 'I need to remember to call',
];
const PHP = fromPhp([...YES, ...NO]);
const skip = PHP ? false : 'needs php on the path';
const CREW = [3, 9, 10];
const P = '01J8ZQ4T7M0000000000000001';
const Q = '01J8ZQ4T7M0000000000000002';
const php = () => ({ i18n: PHP.i18n, remind: PHP.remind });
const onJob = (over = {}) => aNote({ anchor: { kind: 'project', id: P, label: '1001 Example Lane', city: 'Sampletown', why: 'here' }, ...over });
const theSign = { key: 'signs:14', kind: 'signs', word: 'yard signs', label: 'Yard signs · Maple and Oak', seen: true, why: 'here', m: 12, away: '39 ft' };
/** The page, with one note open on a sheet. */
async function opened(note, answers = {}, opts = {}) {
  const p = page(php(), { answers: { znote_mine: { items: [note], more: false }, ...answers }, ...opts });
  p.notes.mine();
  await settle();
  p.top().body.querySelector('.znote-open').click();
  await settle();
  return p;
}

/* ------------------------------------------------------------------ the home card */

test('nothing for today: one line says so, and it is asked once', { skip }, async () => {
  const p = page(php(), { answers: { znote_today: { items: [], more: 0 } } });
  const w = await p.card();
  assert.equal(p.calls('znote_today').length, 1);
  assert.equal(p.calls('znote_today')[0].fields.nonce, 'the-nonce');
  assert.match(p.text(w.querySelector('.znote-today')), /^Nothing for today\./);
  p.notes.mountWidget(w);
  await settle();
  assert.equal(p.calls('znote_today').length, 1, 'mounted twice, asked once');
  assert.equal(p.located(), 0, 'the phone is not asked where it is for a list');
});

test('today\'s reminders say why they are there, whose they are and which job', { skip }, async () => {
  const items = [onJob({ id: 1, due: 'today', share: 'job' }), aNote({ id: 2, due: 'here', mine: false, author: 'JR', author_id: 8, charts: undefined, can_edit: false }), aNote({ id: 3, due: 'yesterday' })];
  const p = page(php(), { answers: { znote_today: { items, more: 4 } } });
  const w = await p.card();
  const li = w.querySelectorAll('.znote-item');
  assert.deepEqual(li.map((x) => p.text(x.querySelector('.znote-due'))), ['Today', 'You are at this job', 'Yesterday']);
  assert.match(p.text(li[0]), /Your note · Nov 23 · On the job.*1001 Example Lane, Sampletown/);
  assert.match(p.text(li[1]), /From JR/);
  assert.ok(li[1].querySelector('.zdz-person'), 'with their badge');
  assert.match(p.text(w), /4 more for today\./);
  assert.deepEqual(p.badges, [['zdz-notes', 7]], 'the ones not shown count too');
});

test('Done takes a reminder off, and Undo brings it back', { skip }, async () => {
  let done = false;
  const p = page(php(), { answers: { znote_today: () => ({ items: done ? [] : [aNote({ id: 11, due: 'today' })], more: 0 }), znote_done: (f) => { done = f.done === 1; return { done }; } } });
  const w = await p.card();
  assert.deepEqual(p.badges, [['zdz-notes', 1]], 'one waits: said on the app\'s icon, for the card may not be on the home screen');
  await p.press('Done', w);
  assert.deepEqual(p.calls('znote_done')[0].fields, { id: 11, done: 1, nonce: 'the-nonce' });
  assert.deepEqual(p.badges.at(-1), ['zdz-notes', 0], 'none waits now');
  assert.equal(w.querySelectorAll('.znote-item').length, 0);
  assert.equal(p.toasts[0].o.action, 'Undo');
  p.toasts[0].o.onAction();
  await settle();
  assert.equal(p.calls('znote_done')[1].fields.done, 0);
  assert.equal(w.querySelectorAll('.znote-item').length, 1);
  assert.deepEqual(p.badges.at(-1), ['zdz-notes', 1]);
});

test('a Today that cannot be read says so', { skip }, async () => {
  const p = page(php(), { answers: { znote_today: { refuse: 'x', status: 503 } } });
  assert.match(p.text(await p.card()), /Today's reminders could not be read just now\./);
});

test('the app coming back to the front reads Today again, and an older answer never draws over a newer one', { skip }, async () => {
  const waiting = [];
  const p = page(php(), { answers: { znote_today: () => new Promise((yes) => waiting.push(yes)) } });
  const w = await p.card();
  p.document.fire('visibilitychange');
  await settle();
  assert.equal(waiting.length, 2);
  waiting[1]({ items: [aNote({ body: 'newer', due: 'today' })], more: 0 });
  await settle();
  waiting[0]({ items: [aNote({ body: 'older', due: 'today' })], more: 0 });
  await settle();
  assert.match(p.text(w), /newer/);
  assert.doesNotMatch(p.text(w), /older/);
});

/* ------------------------------------------------------------------ writing one */

test('the Note sheet: one box; Save sends the words and the fix, and shows what was kept', { skip }, async () => {
  const saved = aNote({ id: 41, fix: 'good' });
  const p = page(php(), {
    fix: { lat: 40.11, lng: -88.2, acc: 9 },
    answers: {
      znote_today: { items: [], more: 0 },
      znote_add: { note: saved, ask: [{ id: P, label: '1001 Example Lane', city: 'Sampletown' }, { id: Q, label: '2 Maple Street', city: '' }], said: ['Amounts are not kept on a job, so they were taken out.'] },
      znote_set_anchor: () => ({ note: onJob({ id: 41, anchor: { kind: 'project', id: Q, label: '2 Maple Street', city: '', why: 'chosen' } }), said: [] }),
      znote_set_share: () => ({ note: onJob({ id: 41, share: 'job' }), said: [] }),
      znote_set_when: (f) => ({ note: onJob({ id: 41, share: 'job', when: { kind: 'date', date: f.date, words: 'On Thu, Nov 26' } }), said: [] }),
    },
  });
  await p.card();
  await p.press('Note');
  assert.match(p.text(p.top().body), /What to remember.*finds the job it is about/);
  p.top().body.querySelector('textarea').value = 'Bring the long ladder';
  await p.press('Save');
  assert.deepEqual(p.calls('znote_add')[0].fields, { body: 'Bring the long ladder', origin: 'home', project_id: '', lat: 40.11, lng: -88.2, acc: 9, nonce: 'the-nonce' });
  const s = p.top();
  assert.match(p.text(s.body), /Saved\..*Amounts are not kept on a job.*Which job is it about\?/);
  await p.pass(1);
  assert.deepEqual(s.el.querySelector('.zdz-sheet-actions').querySelectorAll('button').filter((b) => !b.hidden).map((b) => b.textContent), ['Done']);

  await p.press('2 Maple Street');
  assert.equal(p.calls('znote_set_anchor')[0].fields.project_id, Q, 'the job\'s whole id, as text');
  assert.match(p.text(s.body), /2 Maple Street \(you chose it\)/);
  await p.press('Everyone on the job');
  assert.equal(p.calls('znote_set_share')[0].fields.share, 'job');
  assert.match(p.text(s.body), /Nobody is sent a notice\./);
  assert.deepEqual(s.body.querySelectorAll('.znote-chips .znote-chip').map((b) => b.textContent), ['No reminder', 'On a day', 'On the install day', 'Next time there']);
  await p.press('On a day');
  s.body.querySelector('.znote-day').value = '2026-11-26';
  await p.press('Set the day');
  assert.deepEqual(p.calls('znote_set_when')[0].fields, { id: 41, kind: 'date', date: '2026-11-26', nonce: 'the-nonce' });
  assert.match(p.text(s.body), /On Thu, Nov 26\. It shows on your Today card, and on the Today card of each person on the job\./);
  await p.press('Done');
  assert.equal(s.open, false);
  assert.equal(p.calls('znote_add').length, 1, 'closed, not saved twice');
});

test('"None of these" leaves it on no job', { skip }, async () => {
  const p = page(php(), { answers: { znote_add: { note: aNote(), ask: [{ id: P, label: '1001 Example Lane', city: '' }], said: [] } } });
  p.notes.open({});
  await p.press('Save');
  await p.press('None of these');
  assert.match(p.text(p.top().body), /No job\. Write it from a Project to keep it there\./);
  assert.equal(p.calls('znote_set_anchor').length, 0);
});

test('a refusal keeps the sheet and the words', { skip }, async () => {
  const p = page(php(), { answers: { znote_add: { refuse: 'Write something first.' } } });
  p.notes.open({});
  await p.press('Save');
  assert.equal(p.top().error, 'Write something first.');
  assert.ok(p.top().body.querySelector('textarea'));
});

test('where no app uses a place the phone is never asked, and where none answers for jobs nothing is said of them', { skip }, async () => {
  const p = page(php(), { fix: { lat: 1, lng: 2, acc: 3 }, cfg: { jobs: 'off', place: 'off' }, answers: { znote_add: { note: aNote(), ask: [], said: [] } } });
  p.notes.open({});
  assert.match(p.text(p.top().body), /Only you see it\./);
  await p.press('Save');
  assert.equal(p.located(), 0);
  assert.deepEqual(Object.keys(p.calls('znote_add')[0].fields).sort(), ['body', 'nonce', 'origin', 'project_id']);
  assert.doesNotMatch(p.text(p.top().body), /Job|install|Who sees it|location/);
  assert.equal(p.notes.slot('project', P), '', 'no block on a Project either');
});

/* ------------------------------------------------------------------ a note, open */

test('edited and removed: Remove needs a second press', { skip }, async () => {
  const p = await opened(aNote(), { znote_edit: (f) => ({ note: aNote({ body: f.body, edited: true }), said: [] }), znote_remove: { removed: true } });
  const s = p.top();
  await p.press('Edit', s.body);
  s.body.querySelector('textarea').value = 'Bring both ladders';
  await p.press('Save', s.body);
  assert.equal(p.calls('znote_edit')[0].fields.body, 'Bring both ladders');
  assert.match(p.text(s.body), /Bring both ladders.*Nov 23 \(edited\)/);
  await p.press('Remove', s.body);
  assert.equal(p.calls('znote_remove').length, 0);
  await p.pass(4001);
  await p.press('Remove', s.body);
  assert.equal(p.calls('znote_remove').length, 0, 'four seconds later the first press is forgotten');
  await p.press('Press again to remove', s.body);
  assert.equal(p.calls('znote_remove').length, 1);
  assert.equal(p.text(s.body), 'Removed.');
});

test('"Tell the people on it" goes with the press that shares the note, or sends by itself once it is shared', { skip }, async () => {
  const cfg = { cfg: { tell: 'on' } };
  const p = await opened(onJob(), { znote_set_share: () => ({ note: onJob({ share: 'job', told: 'Nov 23' }), said: ['Told 2 people in Messages.'] }) }, cfg);
  const tick = () => p.top().body.querySelector('.znote-tell-box');
  assert.match(p.text(p.top().body), /Tell the people on it.*Tick it, then press "Everyone on the job"/);
  tick().checked = true;
  await p.press('Everyone on the job');
  assert.deepEqual([p.calls('znote_set_share')[0].fields.share, p.calls('znote_set_share')[0].fields.tell], ['job', 1]);
  assert.match(p.text(p.top().body), /Told 2 people in Messages\..*They were last told on Nov 23\./);
  assert.equal(p.calls('znote_tell').length, 0, 'once is enough');

  const q = await opened(onJob({ share: 'job' }), { znote_tell: { note: onJob({ share: 'job', told: 'Nov 23' }), said: ['Told 1 person in Messages.'] } }, cfg);
  const box = q.top().body.querySelector('.znote-tell-box');
  box.checked = true;
  box.on.change.forEach((run) => run({ target: box }));
  await settle();
  assert.equal(q.calls('znote_tell').length, 1);
  assert.match(q.text(q.top().body), /Told 1 person in Messages\./);

  const plain = await opened(onJob(), { znote_set_share: () => ({ note: onJob({ share: 'job' }), said: [] }) }, cfg);
  await plain.press('Everyone on the job');
  assert.equal('tell' in plain.calls('znote_set_share')[0].fields, false, 'not ticked, nobody is told');
  const none = await opened(onJob());
  assert.equal(none.top().body.querySelector('.znote-tell'), null, 'where no message can be sent there is no tick');
});

test('someone else\'s note has nothing to press', { skip }, async () => {
  const p = await opened(onJob({ mine: false, author: 'JR', author_id: 8, share: 'job', can_edit: false, can_remove: false, charts: undefined, when: { kind: 'date', date: '2026-11-26', words: 'On Thu, Nov 26' } }));
  assert.equal(p.top().body.querySelectorAll('button').length, 0);
  assert.match(p.text(p.top().body), /From JR.*Job 1001 Example Lane, Sampletown On Thu, Nov 26\./, 'and why it is on that job is the writer\'s to know');
});

test('a job the writer can no longer open: named nowhere, and no choice of who sees it', { skip }, async () => {
  const p = await opened(aNote({ anchor: { kind: 'project', id: '', label: '', city: '', why: '', closed: true }, mkt: theSign }));
  assert.match(p.text(p.top().body), /On a job you cannot open now/);
  assert.doesNotMatch(p.text(p.top().body), /Who sees it|install day/);
});

test('words and streets are text, never markup', { skip }, async () => {
  const evil = '<img src=x onerror="hit()"><b>bold</b>';
  const p = await opened(onJob({ body: evil, anchor: { kind: 'project', id: P, label: evil, city: evil, why: 'here' }, mkt: { ...theSign, label: evil } }));
  assert.equal(p.document.body.querySelectorAll('img, b').length, 0);
  assert.equal(p.top().body.querySelector('.znote-body').textContent, evil);
  assert.ok(p.document.markup.every((m) => !m.includes('onerror')), 'only the kit\'s own markup is ever read as markup');
});

/* ------------------------------------------------------------------ the reader */

test('a time the reader set says so, and Undo puts back what was there', { skip }, async () => {
  const charts = { reading: false, set_when: true, was: { kind: 'date', date: '2026-11-24' }, crew: false };
  const p = await opened(onJob({ when: { kind: 'install_day', date: '', words: 'On the install day, Wed, Nov 25' }, charts }), { znote_set_when: { note: onJob(), said: [] } });
  assert.match(p.text(p.sheets[0].body), /On the install day, Wed, Nov 25 · set by Charts/);
  assert.match(p.text(p.top().body), /Charts set this from the note\./);
  await p.press('Undo', p.top().body);
  assert.deepEqual(p.calls('znote_set_when')[0].fields, { id: 41, kind: 'date', date: '2026-11-24', nonce: 'the-nonce' });
  assert.doesNotMatch(p.text(p.top().body), /Charts/);
});

test('the crew is only suggested: the writer\'s press shares it, or keeps it', { skip }, async () => {
  const note = onJob({ charts: { reading: false, set_when: false, was: { kind: 'none', date: '' }, crew: true } });
  for (const [label, share] of [['Share with the job', 'job'], ['Keep it to me', 'me']]) {
    const p = await opened(note, { znote_set_share: (f) => ({ note: onJob({ share: f.share }), said: [] }) });
    assert.match(p.text(p.top().body), /Charts thinks everyone on the job should see this note\./);
    assert.equal(p.calls('znote_set_share').length, 0);
    await p.press(label, p.top().body);
    assert.equal(p.calls('znote_set_share')[0].fields.share, share);
    assert.doesNotMatch(p.text(p.top().body), /Charts thinks/);
  }
});

test('a note still being read is looked at again, twice at most, and only while its sheet is as it was', { skip }, async () => {
  const reading = { reading: true, set_when: false, was: { kind: 'none', date: '' }, crew: false };
  const read = onJob({ when: { kind: 'next_visit', date: '', words: 'The next time you are at this job' }, charts: { ...reading, reading: false, set_when: true } });
  const start = (one, more = {}) => opened(onJob({ charts: reading }), { znote_one: one, ...more });

  let p = await start({ note: read });
  await p.pass(5999);
  assert.equal(p.calls('znote_one').length, 0);
  await p.pass(1);
  assert.match(p.text(p.top().body), /The next time you are at this job\. It shows on your Today card\. Charts set this from the note\./);
  await p.pass(60000);
  assert.equal(p.calls('znote_one').length, 1, 'read: not asked again');

  p = await start({ note: onJob({ charts: reading }) });
  await p.pass(60000);
  assert.equal(p.calls('znote_one').length, 2, 'not read yet: twice, then left');

  p = await start({ note: read });
  p.top().close();
  await p.pass(60000);
  assert.equal(p.calls('znote_one').length, 0, 'a closed sheet is not looked at');

  p = await start({ note: read });
  await p.press('Edit', p.top().body);
  p.top().body.querySelector('textarea').value = 'half a sentence';
  await p.pass(60000);
  assert.equal(p.top().body.querySelector('textarea').value, 'half a sentence', 'nothing is drawn over someone typing');

  p = await start({ note: read }, { znote_set_when: { note: onJob({ when: { kind: 'install_day', date: '', words: 'On the install day' } }), said: [] } });
  await p.press('On the install day', p.top().body);
  await p.pass(60000);
  assert.equal(p.calls('znote_one').length, 0, 'a choice made meanwhile stands');
});

/* ------------------------------------------------------------------ marketing */

test('kept with a sign: named with its reason, and taken off with one press', { skip }, async () => {
  const p = await opened(onJob({ share: 'job', mkt: theSign }), { znote_set_mkt: { note: onJob({ share: 'job' }), said: [] } });
  const t = p.text(p.top().body);
  assert.match(t, /Yard signs · Maple and Oak \(written 39 ft from it\)/);
  assert.match(t, /Everyone on the job and the yard signs/);
  assert.match(t, /on its marketing card to whoever it belongs to and the owners/);
  await p.press('Not about this', p.top().body);
  assert.deepEqual(p.calls('znote_set_mkt')[0].fields, { id: 41, key: '', nonce: 'the-nonce' });
  assert.doesNotMatch(p.text(p.top().body), /yard signs/i);
});

test('the reason it is with a walk, a card or a sign', { skip }, async () => {
  const says = async (mkt) => p_text(await opened(aNote({ mkt })));
  const p_text = (p) => p.text(p.top().body.querySelector('.znote-mkt'));
  assert.match(await says({ ...theSign, kind: 'hangers', m: null, away: '', label: 'Door hangers · Northtown' }), /\(written during the walk\)/);
  assert.match(await says({ ...theSign, m: null, away: '' }), /\(written there\)/);
  const card = await says({ ...theSign, why: 'opened' });
  assert.match(card, /\(you wrote it there\)/);
  assert.doesNotMatch(card, /Not about this/);
  assert.match(p_text(await opened(aNote({ mkt: { ...theSign, why: 'opened' }, mine: false, author: 'JR', share: 'job', can_edit: false, can_remove: false, charts: undefined }))), /\(written there\)/, 'someone else\'s: not "you"');
});

test('on no job, with a sign: who sees it is asked, the job\'s reminders are not', { skip }, async () => {
  const p = await opened(aNote({ mkt: theSign, share: 'job', when: { kind: 'date', date: '2026-11-26', words: 'On Thu, Nov 26' } }));
  const t = p.text(p.top().body);
  assert.match(t, /Just you Everyone on it Shown on its marketing card/);
  assert.match(t, /and on the Today card of whoever it belongs to\./);
  assert.doesNotMatch(t, /install day|Next time there/);
});

test('a note on a job and at a sign says whose Today it reaches: the sign\'s person on a day only', { skip }, async () => {
  const both = (when) => onJob({ share: 'job', mkt: theSign, when });
  let p = await opened(both({ kind: 'date', date: '2026-11-26', words: 'On Thu, Nov 26' }));
  assert.match(p.text(p.top().body), /each person on the job and of whoever it belongs to\./);
  p = await opened(both({ kind: 'install_day', date: '', words: 'On the install day, Wed, Nov 25' }));
  assert.match(p.text(p.top().body), /and on the Today card of each person on the job\./);
});

/* ------------------------------------------------------------------ on a Project, on a marketing card */

test('a slot is markup only for a real id or key', { skip }, () => {
  const p = page(php());
  assert.equal(p.notes.slot('project', P), `<section class="znote-block" data-zdz-private data-znote-anchor="project" data-znote-key="${P}"></section>`);
  assert.match(p.notes.slot('mkt', 'signs:14'), /data-znote-anchor="mkt" data-znote-key="signs:14"/);
  for (const bad of ['', '" onclick="x', '<b>', 'a b', undefined, null, 41, {}, ['x']]) { assert.equal(p.notes.slot('project', bad), '', 'project ' + String(bad)); }
  for (const bad of ['', 'signs:0', 'signs:14"', 'SIGNS:1', 'signs', 14, null]) { assert.equal(p.notes.slot('mkt', bad), '', 'mkt ' + String(bad)); }
  assert.equal(p.notes.slot('other', P), '');
});

test('the block on a Project: its notes, "Add a note" there, and nothing at all for a job that is not theirs', { skip }, async () => {
  const seen = [];
  const p = page(php(), {
    answers: {
      znote_for_project: (f) => { seen.push(f.project_id); if (f.project_id === Q) { return { refuse: 'Not found.', status: 404 }; } return { items: [onJob({ mine: false, author: 'JR', author_id: 8, share: 'job' })], more: 3, label: '1001 Example Lane', can_add: true }; },
      znote_add: { note: onJob(), ask: [], said: [] },
    },
  });
  p.document.body.appendChild(p.document.createElement('div')).innerHTML = p.notes.slot('project', P) + p.notes.slot('project', Q);
  p.notes.mount(p.document.body);
  await settle();
  p.notes.mount(p.document.body);
  await settle();
  assert.deepEqual(seen, [P, Q], 'asked for by the whole id, once each');
  const [one, two] = p.document.body.querySelectorAll('.znote-block');
  assert.match(p.text(one), /Notes for this job.*From JR.*3 older notes are not shown\. Notes on the job show to whoever opens this Project\./);
  assert.doesNotMatch(p.text(one.querySelector('.znote-item')), /Example Lane/, 'the job is not repeated on each note');
  assert.equal(two.hidden, true);
  assert.equal(p.text(two).includes('JR'), false);
  await p.press('Add a note', one);
  assert.match(p.text(p.top().body), /It is kept with 1001 Example Lane\./);
  p.top().body.querySelector('textarea').value = 'Side gate sticks';
  await p.press('Save');
  assert.equal(p.calls('znote_add')[0].fields.project_id, P);
  assert.equal(p.calls('znote_add')[0].fields.origin, 'project');
  assert.deepEqual(seen, [P, Q, P], 'and the list is read again');
});

test('a list that cannot be read says so; one the account may not add to has no button', { skip }, async () => {
  const p = page(php(), { answers: { znote_for_project: (f) => (f.project_id === P ? { refuse: 'x', status: 503 } : { items: [], more: 0, label: 'x', can_add: false }) } });
  p.document.body.appendChild(p.document.createElement('div')).innerHTML = p.notes.slot('project', P) + p.notes.slot('project', Q);
  p.notes.mount(p.document.body);
  await settle();
  const [one, two] = p.document.body.querySelectorAll('.znote-block');
  assert.match(p.text(one), /Notes could not be read just now\./);
  assert.equal(two.querySelector('.znote-add').hidden, true);
});

test('the block on a marketing card', { skip }, async () => {
  const p = page(php(), { answers: { znote_for_mkt: { items: [aNote({ mkt: theSign })], more: 0, label: 'Yard signs · Maple and Oak', kind: 'signs', can_add: true }, znote_add: { note: aNote({ mkt: { ...theSign, why: 'opened' } }), ask: [], said: [] } } });
  p.document.body.appendChild(p.document.createElement('div')).innerHTML = p.notes.slot('mkt', 'signs:14');
  p.notes.mount(p.document.body);
  await settle();
  assert.equal(p.calls('znote_for_mkt')[0].fields.key, 'signs:14');
  const sec = p.document.body.querySelector('.znote-block');
  assert.doesNotMatch(p.text(sec.querySelector('.znote-item')), /Maple and Oak/, 'the sign is not repeated on each note');
  await p.press('Add a note', sec);
  p.top().body.querySelector('textarea').value = 'Needs a stake';
  await p.press('Save');
  const f = p.calls('znote_add')[0].fields;
  assert.deepEqual([f.mkt_key, f.origin, f.project_id], ['signs:14', 'mkt', '']);
});

/* ------------------------------------------------------------------ My notes */

test('My notes, by the page; "Show more" only when there is more; a page that failed is asked for again', { skip }, async () => {
  let fail = false;
  const p = page(php(), { answers: { znote_mine: (f) => (fail ? { refuse: 'x', status: 503 } : { items: [aNote({ id: f.pg, body: 'page ' + f.pg })], more: f.pg < 3 }) } });
  p.notes.mine();
  await settle();
  const box = p.top().body;
  assert.deepEqual(p.calls('znote_mine')[0].fields, { pg: 1, nonce: 'the-nonce' });
  fail = true;
  await p.press('Show more', box);
  assert.match(p.text(box), /could not be read/);
  fail = false;
  await p.press('Show more', box);
  await p.press('Show more', box);
  assert.deepEqual(p.calls('znote_mine').map((c) => c.fields.pg), [1, 2, 2, 3]);
  assert.equal(box.querySelector('.znote-more').hidden, true);
  assert.equal(box.querySelectorAll('.znote-item').length, 3);
});

/* ------------------------------------------------------------------ the ask bar */

test('the bar\'s row, for exactly what the server takes for a reminder', { skip }, () => {
  const p = page(php());
  const rows = [...YES, ...NO].map((q) => p.notes.askRoute(q));
  assert.deepEqual(rows.map(Boolean), PHP.yes, 'the page and the server agree on every one');
  assert.deepEqual(rows.map(Boolean), [...YES.map(() => true), ...NO.map(() => false)]);
  rows.slice(0, YES.length).forEach((r, i) => {
    assert.equal(r.kind, 'shell');
    assert.equal(r.action, 'notes.remind');
    assert.equal(r.appId, 'zdz-notes');
    assert.equal(r.icon, 'sticky-note');
    assert.equal(r.name, CREW.includes(i) ? 'Remind everyone on the job' : 'Set a reminder', YES[i]);
  });
  assert.match(rows[1].desc, /“Remind me tomorrow to bring the 1\/2" screws” · saved in Notes now; you can undo it/);
});

test('Enter saves the words as said, once, and Undo takes it off with one press', { skip }, async () => {
  const p = page(php(), {
    fix: { lat: 40.11, lng: -88.2, acc: 9 },
    answers: {
      znote_remind: { saved: true, note: onJob({ id: 31, body: 'Bring gloves', share: 'job', anchor: { kind: 'project', id: P, label: '1001 Example Lane', city: '', why: 'named' }, when: { kind: 'install_day', date: '', words: 'On the install day, Wed, Nov 25' } }), said: [], lines: ['Everyone on the job sees it on the Project. Nobody is sent a message.'], ask: [] },
      znote_remove: { removed: true },
    },
  });
  const row = p.notes.askRoute(YES[3]);
  row.run();
  row.run();
  await settle();
  await p.pass(100);
  assert.equal(p.calls('znote_remind').length, 1);
  assert.deepEqual(p.calls('znote_remind')[0].fields, { words: YES[3], project_id: '', lat: 40.11, lng: -88.2, acc: 9, nonce: 'the-nonce' });
  const t = p.text(p.top().body);
  assert.match(t, /^Reminder set\. Everyone on the job sees it on the Project\. Nobody is sent a message\./);
  assert.match(t, /Bring gloves.*1001 Example Lane \(you named it\).*Who sees it/);
  await p.press('Undo', p.top().body);
  assert.equal(p.calls('znote_remove')[0].fields.id, 31);
  assert.equal(p.text(p.top().body), 'Undone. The reminder is removed.');
});

test('a phone with no fix does not keep the reminder waiting long', { skip }, async () => {
  const p = page(php(), { answers: { znote_remind: { saved: true, note: aNote(), said: [], lines: [], ask: [] } } });
  p.notes.remind(YES[0]);
  await p.pass(2400);
  assert.equal(p.calls('znote_remind').length, 0);
  await p.pass(200);
  assert.deepEqual(Object.keys(p.calls('znote_remind')[0].fields).sort(), ['nonce', 'project_id', 'words']);
  assert.match(p.text(p.top().body), /^Saved to your notes\./);
});

test('which job? Nothing is saved until one is chosen, and the choice is sent by its whole id', { skip }, async () => {
  const p = page(php(), {
    cfg: { place: 'off' },
    answers: { znote_remind: (f) => (f.project_id ? { saved: true, note: onJob({ when: { kind: 'next_visit', date: '', words: 'x' } }), said: [], lines: [], ask: [] } : { saved: false, need: 'job', who: 'me', words: 'Use 1/2" screws', lines: [], choices: [{ id: P, label: '1001 Example Lane', city: 'Sampletown', test: false }, { id: Q, label: '2 Maple Street', city: '', test: true }, { id: 5, label: 'no id' }] }) },
  });
  p.notes.remind('remind me next time I\'m at the Rivera house to use 1/2" screws');
  await settle();
  assert.match(p.text(p.top().body), /Which job is it for\? Use 1\/2" screws.*Nothing is saved until you choose\./);
  assert.deepEqual(p.top().body.querySelectorAll('.znote-chip').map((b) => b.textContent), ['1001 Example Lane, Sampletown', '2 Maple Street · Test']);
  await p.press('2 Maple Street · Test');
  const [a, b] = p.calls('znote_remind').map((c) => c.fields);
  assert.equal(b.project_id, Q);
  assert.equal(b.words, a.words);
  assert.match(p.text(p.top().body), /^Reminder set\./);
});

test('two jobs at one address: what tells them apart stands on their buttons', { skip }, async () => {
  const two = [{ id: P, label: '12 Example Lane', city: 'Sampletown', apart: 'Dec 3, 2026' }, { id: Q, label: '12 Example Lane', city: 'Sampletown', apart: 'no install day yet' }];
  const p = page(php(), { cfg: { place: 'off' }, answers: { znote_remind: { saved: false, need: 'job', who: 'me', words: 'Call', lines: [], choices: two }, znote_add: { note: aNote(), ask: two, said: [] } } });
  p.notes.remind('remind me next time I\'m at the Rivera house to call');
  await settle();
  assert.deepEqual(p.top().body.querySelectorAll('.znote-chip').map((b) => b.textContent), ['12 Example Lane, Sampletown · Dec 3, 2026', '12 Example Lane, Sampletown · no install day yet']);
});

test('nothing to choose from, or a refusal: said in plain words', { skip }, async () => {
  let p = page(php(), { cfg: { place: 'off' }, answers: { znote_remind: { saved: false, need: 'job', who: 'job', words: 'Bring gloves', lines: [], choices: [] } } });
  p.notes.remind(YES[3]);
  await settle();
  assert.match(p.text(p.top().body), /Everyone on that job will see it\..*No job of yours to choose from\./);
  assert.equal(p.top().body.querySelectorAll('.znote-chip').length, 0);
  p = page(php(), { cfg: { place: 'off' }, answers: { znote_remind: { refuse: 'That day is not on the calendar.' } } });
  p.notes.remind('remind me on Feb 30 to call');
  await settle();
  const e = p.top().body.querySelector('.is-error');
  assert.equal(e.textContent, 'That day is not on the calendar.');
  assert.equal(e.getAttribute('role'), 'alert');
});

test('rules this browser cannot read leave the bar as it was', { skip }, () => {
  const p = page({ i18n: PHP.i18n, remind: { lead: '(', asks: '(', openers: [['(', 'me']] } });
  assert.equal(p.notes.askRoute(YES[0]), null);
  assert.equal(page({ i18n: PHP.i18n }).notes.askRoute(YES[0]), null, 'and so do rules that are not there');
});

/* ------------------------------------------------------------------ a Privacy View account */

test('in Privacy View no place is asked for or sent, and only its listed fields go', { skip }, async () => {
  const cfg = { pv: 'on', place: 'off' };
  const p = page(php(), { cfg, fix: { lat: 1, lng: 2, acc: 3 }, answers: { znote_today: { items: [aNote({ mine: false, author: 'Staff-abc', author_id: 0, can_edit: false, can_remove: false, due: 'today', charts: undefined })], more: 0 }, znote_add: { note: aNote(), ask: [], said: [] }, znote_remind: { saved: true, note: aNote(), said: [], lines: [], ask: [] } } });
  const w = await p.card();
  assert.match(p.text(w), /From Staff-abc/);
  assert.equal(w.querySelectorAll('.zdz-person').length, 0, 'a coded writer has no badge');
  assert.equal(w.querySelectorAll('.znote-done').length, 0, 'and no Done on a note it may not change');
  await p.press('Note');
  assert.match(p.text(p.top().body), /only on a Project marked as a test, or on no job.*It is kept on no job/);
  await p.press('Save');
  assert.deepEqual(Object.keys(p.calls('znote_add')[0].fields).sort(), ['body', 'nonce', 'origin', 'project_id']);
  p.notes.remind(YES[0]);
  await settle();
  assert.deepEqual(Object.keys(p.calls('znote_remind')[0].fields).sort(), ['nonce', 'project_id', 'words']);
  assert.equal(p.located(), 0);
});

test('without the theme\'s kit nothing is drawn and nothing breaks', { skip }, async () => {
  const p = page(php(), { noKit: true });
  await p.card();
  assert.equal(p.notes.open({}), null);
  assert.equal(p.notes.askRoute(YES[0]), null);
  assert.equal(p.notes.slot('project', P), '');
  p.notes.mount(p.document.body);
  p.notes.mine();
  assert.equal(p.asked.length, 0);
});

/* ------------------------------------------------------------------ somebody who works alone */

const ONE = PHP ? fromPhp([], true) : null;
const one = () => ({ i18n: ONE.i18n, remind: ONE.remind, alone: 'on' });

test('alone: nothing is said about who sees a note, a job that is none, or a place; the day it comes back on is', { skip }, async () => {
  const kept = aNote({ id: 21, body: 'Call Pat on Tuesday', fix: 'none', when: { kind: 'date', date: '2026-11-24', words: 'On Tue, Nov 24' } });
  const p = page(one(), { answers: { znote_today: { items: [], more: 0 }, znote_add: { note: kept, ask: [], said: [] } } });
  const w = await p.card();
  await p.press('Note', w);   // this page's card is the test's own; the server writes "New note" on theirs (NotesAloneTest)
  assert.match(p.text(), /Say a day in it \("call Pat on Tuesday"\), and it comes back on that day\./);
  p.top().body.querySelector('textarea').value = 'Call Pat on Tuesday';
  await p.press('Save');
  const says = p.text(p.top().el);
  assert.match(says, /On Tue, Nov 24\. It stands on your home screen that day\./);
  assert.match(says, /No reminder.*On a day/, 'and it can be taken back');
  assert.doesNotMatch(says, /Just you|Your note|No job|location/);
});

test('alone: what came up today opens from the home screen, and Done is its end', { skip }, async () => {
  const p = page(one(), { answers: { znote_today: { items: [], more: 0 }, znote_one: { note: aNote({ id: 21, body: 'Call Pat' }) }, znote_done: { done: true } } });
  await p.card();
  p.document.on.zdz_app_launch.forEach((f) => f({ detail: { appId: 'zdz-notes', options: { note: 21 } } }));
  await settle();
  assert.match(p.text(p.top().el), /Call Pat/);
  await p.press('Done', p.top().el);
  assert.deepEqual(p.calls('znote_done').map((x) => [String(x.fields.id), x.fields.done]), [['21', 1]]);
  assert.equal(p.top(), undefined);
  for (const o of [{ appId: 'jobs', options: { note: 21 } }, { appId: 'zdz-notes', options: { note: 'x' } }, { appId: 'zdz-notes' }]) { p.document.on.zdz_app_launch.forEach((f) => f({ detail: o })); }
  await settle();
  assert.equal(p.calls('znote_one').length, 1, 'nothing else opens a note');
});
