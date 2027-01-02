/*
 * A visit that somebody who works alone books before there is an estimate (zorderz-apps/apps/jobs/assets/js/book.js): the first
 * box takes a name or a customer's whole message, a time that is taken is asked about, the customer can be told at once from the
 * phone in their hand, and a finished visit leads on.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page, read } from './support/mini-dom.mjs';

const php = read('zorderz-apps/apps/jobs/includes/class-zjob-book.php');
const TEXT = Object.fromEntries([...php.matchAll(/^\t{3}'(\w+)'\s*=> __\( '((?:[^'\\]|\\.)*)', 'zorderz' \)/gm)].map((m) => [m[1], m[2].replace(/\\'/g, "'")]));
const words = (n) => (n ? n.textContent.replace(/\u00a0/g, ' ') : '');
const PAT = { name: 'Pat Example', phone: '701 555 0123', email: '', street: '22 Oak Ave', city: 'Fargo', state: 'ND', zip: '58102' };

function site(o = {}) {
  const asked = [], opened = [], said = [], need = [];
  const reply = {
    zest_people: { people: o.people || [] }, zest_read_person: { person: {}, what: '' },
    zjob_book: { id: 7, when: 'Tuesday, January 5 at 10:00 AM', name: 'Pat Example', first: 'Pat', phone: '701 555 0123' },
    zjob_visit: { id: 7, when: 'Tuesday, January 5 at 10:00 AM', text: 'Hi Pat, this is Jo from Oak Street Handyman.', person: PAT, what: 'Fix the back gate', work: 'Fix the back gate', done: true, took: '1 h 20 min', estimate: 0 },
    zjob_billed: {}, ...o.reply,
  };
  const p = page({ now: new Date(2027, 0, 4, 9, 5).getTime(), globals: {
    zdzData: { locale: 'en-US', currencySign: '$', l10n: { decimal: '.', thousands: ',' }, setup: { named: !!o.named } }, zjob: { nonce: 'j', step: '15', usual: '09:00', usual_min: '60' }, zestWidget: { nonce: 'e' }, zjobBook: { text: TEXT },
    openApp: (id, x) => opened.push([id, x]), showToast: (t) => said.push(t),
    ZDZSetup: { need: (what, above, why) => { need.push([what, why]); return Promise.resolve(false); } },
  } });
  p.run('zorderz/assets/js/zdz-kit.js');
  p.win.ZDZ.ui.ajax = (a, d) => { asked.push([a, { ...d }]); const r = reply[a]; const v = typeof r === 'function' ? r(d, asked.filter((x) => x[0] === a).length) : r; return v instanceof Error ? Promise.reject(v) : Promise.resolve(v); };
  p.run('zorderz-apps/apps/jobs/assets/js/book.js');
  const sheet = () => [...p.doc.querySelectorAll('.zdz-sheet')].pop();
  const press = async (t, ms = 60) => { const b = [...sheet().querySelectorAll('button')].filter((x) => words(x).startsWith(t)).pop(); assert.ok(b, 'no button "' + t + '" in: ' + words(sheet())); b.click(); await p.after(ms); };
  const box = (name) => sheet().querySelector('[name="' + name + '"]');
  const type = async (name, v) => { box(name).value = v; box(name).dispatchEvent(new p.win.Event('input')); box(name).dispatchEvent(new p.win.Event('change')); await p.after(300); };
  const book = async (detail) => { p.doc.dispatchEvent(new p.win.CustomEvent('zjob_book', { detail })); await p.after(10); };
  const sent = (a) => asked.filter((x) => x[0] === a).map((x) => x[1]);
  return { p, asked, opened, said, need, sheet, press, box, type, book, sent, B: p.win.ZJOBBook };
}
const no = (message, body) => Object.assign(new Error(message), { body });

test('a name, a day, and a time are enough, and the button says what it does', async () => {
  const s = site();
  await s.book({ day: '2027-01-05', time: '10:00' });
  assert.match(words(s.sheet()), /^Book a visit.*Who is it for\?.*Day.*Time.*How long.*Phone.*Address.*\(optional\).*What is it about\?.*\(optional\)/s, 'who and when first: on a phone both stand above "Book it"');
  await s.type('name', 'Pat Example');
  await s.press('Book it', 400);
  assert.deepEqual(s.sent('zjob_book'), [{ nonce: 'j', name: 'Pat Example', phone: '', address: '', what: '', email: '', start_local: '2027-01-05 10:00', duration_min: '60', sure: 0 }]);
  assert.equal(s.sent('zest_read_person').length, 0, 'a name is a name: nobody has to read it');
});

test('a whole message goes where it belongs, and what somebody typed themselves stays', async () => {
  const s = site({ reply: { zest_read_person: { person: { ...PAT, email: 'pat@example.com' }, what: 'The back gate does not close' } } });
  await s.book({});
  await s.type('name', 'Hi, Pat Example here, 701 555 0123. 22 Oak Ave, Fargo, ND 58102. The back gate does not close.');
  assert.deepEqual([s.box('name').value, s.box('phone').value, s.box('address').value, s.box('what').value], ['Pat Example', '701 555 0123', '22 Oak Ave, Fargo, ND 58102', 'The back gate does not close']);
  await s.press('Book it', 400);
  assert.equal(s.sent('zjob_book')[0].email, 'pat@example.com', 'the address for letters is kept, also without a box for it');
  const mine = site({ reply: { zest_read_person: { person: PAT, what: 'The gate' } } });
  await mine.book({});
  await mine.type('what', 'Look at the fence');
  await mine.type('name', 'Pat Example 701 555 0123');
  assert.equal(mine.box('what').value, 'Look at the fence');
  const none = site({ reply: { zest_read_person: new Error('no signal') } });
  await none.book({});
  await none.type('name', 'Pat 701 555 0123');
  assert.equal(none.box('name').value, 'Pat 701 555 0123', 'nothing typed is lost when nobody could read it');
});

test('customers they know stand under the name, and a tap fills in the rest', async () => {
  const s = site({ people: [PAT] });
  await s.book({});
  await s.type('name', 'Pa');
  await s.press('Pat Example');
  assert.deepEqual([s.box('name').value, s.box('phone').value, s.box('address').value], ['Pat Example', '701 555 0123', '22 Oak Ave, Fargo, ND 58102']);
  assert.equal(s.sheet().querySelectorAll('.zjbk-chip').length, 0, 'and the offer is gone');
});

test('a time that is taken is a question; the second press books it, and a changed time asks again', async () => {
  const s = site({ reply: { zjob_book: (d) => (d.sure ? { id: 7, when: 'w', name: 'Pat', phone: '' } : no('You have Riley Reed at 10:00 AM then. Book it anyway?', { data: { taken: true } })) } });
  await s.book({ day: '2027-01-05', time: '10:00' });
  await s.type('name', 'Pat Example');
  await s.press('Book it');
  assert.match(words(s.sheet()), /You have Riley Reed at 10:00 AM then\. Book it anyway\?.*Book it anyway$/s);
  await s.type('time', '11:00');
  assert.ok([...s.sheet().querySelectorAll('button')].some((b) => words(b) === 'Book it'), 'another time is another question');
  await s.press('Book it');
  await s.press('Book it anyway', 400);
  assert.deepEqual(s.sent('zjob_book').map((d) => [d.start_local, d.sure]), [['2027-01-05 10:00', 0], ['2027-01-05 11:00', 0], ['2027-01-05 11:00', 1]]);
});

test('where a gate code could not be kept, that is said: with the booking, and when it is typed later', async () => {
  const note = 'The code was not kept: this site cannot lock it away yet. Write it down.';
  const s = site({ named: true, reply: { zjob_book: { id: 7, when: 'Tuesday, January 5 at 10:00 AM', name: 'Pat Example', first: 'Pat', phone: '701 555 0123', text: 'Hi Pat', note } } });
  await s.book({ day: '2027-01-05', time: '10:00' });
  await s.type('name', 'Pat Example');
  await s.press('Book it', 400);
  assert.deepEqual(s.said, [note]);
  const fine = site({ named: true });
  await fine.book({ day: '2027-01-05', time: '10:00' });
  await fine.type('name', 'Pat Example');
  await fine.press('Book it', 400);
  assert.deepEqual(fine.said, [], 'else there is nothing to say about it');
});

test('what is missing is said at its box, and a time that is over is asked about before anything is sent', async () => {
  const s = site({ reply: { zjob_book: no('Type who it is for: a name or a phone number.', { data: { field: 'name' } }) } });
  await s.book({ day: '2027-01-05', time: '10:00' });
  await s.p.after(500);
  s.box('phone').focus();
  await s.press('Book it');
  assert.match(words(s.sheet()), /Type who it is for/);
  assert.ok(s.p.doc.activeElement === s.box('name'), 'and the finger is there');
  const past = site();
  await past.book({ day: '2027-01-04', time: '07:00' });
  await past.type('name', 'Pat');
  await past.press('Book it');
  assert.equal(past.sent('zjob_book').length, 0);
});

test('today begins at the next half hour; late in the day a visit is for tomorrow', async () => {
  const s = site();
  await s.book({});
  assert.deepEqual([s.box('day').value, s.box('time').value], ['2027-01-04', '09:30']);
  const late = site();
  late.p.clock.now = new Date(2027, 0, 4, 17, 10).getTime();
  await late.book({});
  assert.deepEqual([late.box('day').value, late.box('time').value], ['2027-01-05', '09:00']);
});

test('then the customer can be told: the words stand there to be read, and Messages opens with them', async () => {
  const s = site();
  await s.book({ day: '2027-01-05', time: '10:00', person: PAT });
  await s.press('Book it', 700);
  assert.deepEqual(s.need, [['name', 'So your text to Pat says who is coming.']], 'who it is from is asked for with the reason it has here');
  assert.match(words(s.sheet()), /^Tell Pat\?/);
  const box = s.sheet().querySelector('textarea'), a = s.sheet().querySelector('a');
  assert.match(a.href, /^sms:7015550123\?&body=Hi%20Pat/);
  box.value = 'See you Tuesday';
  box.dispatchEvent(new s.p.win.Event('input'));
  assert.match(a.href, /body=See%20you%20Tuesday$/, 'what was changed is what goes');
  const silent = site({ reply: { zjob_book: { id: 7, when: 'w', name: 'Pat', phone: '' } } });
  await silent.book({ day: '2027-01-05', time: '10:00', person: { name: 'Pat' } });
  await silent.press('Book it', 700);
  assert.equal(silent.sent('zjob_visit').length, 0, 'without a number there is nobody to tell');
});

test('once it is known who they are, the words come with the booking and stand there at once', async () => {
  const s = site({ named: true, reply: { zjob_book: { id: 7, when: 'Tuesday, January 5 at 10:00 AM', name: 'Pat Example', first: 'Pat', phone: '701 555 0123', text: 'Hi Pat, this is Jo.' } } });
  await s.book({ day: '2027-01-05', time: '10:00', person: PAT });
  await s.press('Book it', 290);
  assert.match(words(s.sheet()), /^Tell Pat\?/);
  assert.equal(s.sheet().querySelector('textarea').value, 'Hi Pat, this is Jo.');
  for (const [name, first] of [['The Millers', 'The Millers'], ['Mrs. Jane Adeyemi', 'Mrs. Adeyemi']]) {
    const t = site({ named: true, reply: { zjob_book: { id: 8, when: 'w', name, first, phone: '701 555 0124', text: 'x' } } });
    await t.book({ day: '2027-01-05', time: '10:00', person: { name, phone: '701 555 0124' } });
    await t.press('Book it', 290);
    assert.ok(words(t.sheet()).startsWith('Tell ' + first + '?'), 'whoever is called so, and no first word of it');
  }
  const moved = site({ named: true, reply: { zjob_visit: SEES, zjob_move: (d) => ({ id: 7, when: 'w', name: 'Pat Example', first: 'Pat', phone: '701 555 0123', moved: true, text: 'how: ' + d.how }) } });
  await moved.B.when(7);
  await moved.type('day', '2027-01-07');
  await moved.press('Save', 290);
  assert.equal(moved.sheet().querySelector('textarea').value, 'how: moved');
  assert.deepEqual([s.sent('zjob_visit').length, moved.sent('zjob_visit').length], [0, 1], 'nobody is asked a second time');
});

test('their own time is a press away, and goes to the Schedule with the day', async () => {
  const s = site();
  await s.book({ day: '2027-01-06' });
  await s.press('Block time for yourself', 400);
  assert.deepEqual(s.opened.map(([id, x]) => [id, x.own]), [['scheduler', '2027-01-06']]);
  const known = site();
  await known.book({ person: PAT });
  assert.doesNotMatch(words(known.sheet()), /Block time/, 'a customer is not their own time');
});

test('a finished visit leads on: what was done is billed first, what was looked at is priced first', async () => {
  const s = site();
  await s.B.next(7);
  await s.p.after(10);
  assert.match(words(s.sheet()), /^What comes next for Pat Example\?.*It took 1 h 20 min\..*Make the invoice.*Write the estimate.*Book another visit.*Nothing more/s);
  await s.press('Make the invoice', 400);
  const [app, x] = s.opened[0];
  assert.deepEqual([app, x.tab, x.what, x.billed, x.person.name], ['estimate-creator', 'new', 'Fix the back gate', 7, 'Pat Example']);
  const looked = site({ reply: { zjob_visit: { id: 7, person: PAT, what: 'Look at the back gate', work: '', done: true, took: '', estimate: 0 } } });
  await looked.B.next(7);
  await looked.p.after(10);
  assert.match(words(looked.sheet()), /Write the estimate.*Make the invoice/s);
  await looked.press('Write the estimate', 400);
  assert.deepEqual([looked.opened[0][1].billed, looked.opened[0][1].what], [0, '']);
});

test('home asks again what comes next: right there, until it is answered', async () => {
  const ask = async (s) => { s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zjob_next', { detail: { job: 7 } })); await s.p.after(20); };
  const s = site({ reply: { zjob_settled: { ok: true } } });
  let drawn = 0;
  s.p.win.ZDZHome = { load: () => { drawn++; } };
  await ask(s);
  assert.match(words(s.sheet()), /^What comes next for Pat Example\?/);
  await s.press('Nothing more', 400);
  assert.deepEqual([s.sent('zjob_settled'), drawn, s.opened.length], [[{ nonce: 'j', id: 7 }], 1, 0]);
  const back = site();
  await ask(back);
  await back.press('Book another visit', 400);
  back.box('day').value = '2027-01-08';
  await back.press('Book it', 400);
  assert.deepEqual(back.sent('zjob_book').map((x) => [x.name, x.after]), [['Pat Example', 7]], 'the one they come back for is answered by it');
});

test('work from an estimate has one next step, and a job that is not finished has none', async () => {
  const s = site({ reply: { zjob_visit: { id: 7, person: PAT, what: 'Hang shelves\nFix the door', work: 'x', done: true, took: '', estimate: 12 } } });
  await s.B.next(7);
  await s.p.after(10);
  assert.match(words(s.sheet()), /^Make the invoice now\?.*Hang shelves · Fix the door/s);
  await s.press('Make the invoice', 400);
  assert.deepEqual([s.opened[0][1].estimate_id, s.opened[0][1].do], [12, 'bill']);
  const open = site({ reply: { zjob_visit: { id: 7, person: PAT, done: false } } });
  await open.B.next(7);
  assert.equal(open.sheet(), undefined);
});

test('that the work was written up never stands in the way of the invoice', async () => {
  const s = site({ reply: { zjob_billed: new Error('no signal') } });
  await s.B.billed(7, 12);
  assert.deepEqual(s.sent('zjob_billed'), [{ nonce: 'j', id: 7, estimate_id: 12 }]);
});

/* ---- another day, or not at all */

const SEES = { id: 7, when: 'Tuesday, January 5 at 10:00 AM', day: '2027-01-05', time: '10:00', min: 45, person: PAT, what: 'Fix the back gate\nand the lamp', text: 'booked', done: false, estimate: 0 };

test('another day is asked for as a visit is booked, with what it has now, and the customer hears it is now on', async () => {
  const s = site({ reply: { zjob_visit: (d) => ({ ...SEES, text: d.how === 'moved' ? 'Your visit is now on Thursday.' : 'booked' }), zjob_move: { id: 7, when: 'Thursday, January 7 at 10:00 AM', name: 'Pat Example', first: 'Pat', phone: '701 555 0123', moved: true } } });
  await s.B.when(7);
  assert.match(words(s.sheet()), /^Change the visit.*Who is it for\?.*Day.*Time.*How long.*Phone.*Address.*What is it about\?.*No day yet.*Save$/s, 'all of the visit, as it was booked');
  assert.deepEqual([s.box('name').value, s.box('phone').value, s.box('what').value], ['Pat Example', '701 555 0123', 'Fix the back gate and the lamp']);
  const long = s.sheet().querySelector('select');
  assert.deepEqual([s.box('day').value, s.box('time').value, long.value, words(long.querySelectorAll('option')[1])], ['2027-01-05', '10:00', '45', '45 minutes'], 'it stays as long as it was');
  await s.type('day', '2027-01-07');
  await s.press('Save', 700);
  assert.deepEqual(s.sent('zjob_move'), [{ nonce: 'j', id: 7, how: 'moved', start_local: '2027-01-07 10:00', duration_min: '45', sure: 0 }], 'what nobody touched does not go along');
  assert.match(words(s.sheet()), /^Tell Pat\?.*Moved to Thursday, January 7 at 10:00 AM/s);
  assert.equal(s.sheet().querySelector('textarea').value, 'Your visit is now on Thursday.');
});

test('what is taken is asked about once there too, and a visit without a day gets one', async () => {
  let n = 0;
  const s = site({ reply: { zjob_visit: { ...SEES, day: '', time: '', min: 0 }, zjob_move: (d) => { n++; return d.sure ? { id: 7, when: 'x', name: '', phone: '' } : no('You have Riley Reed at 10:00 am then. Book it anyway?', { data: { taken: true } }); } } });
  await s.B.when(7);
  assert.doesNotMatch(words(s.sheet()), /No day yet|Save/);
  await s.press('Book it');
  assert.match(words(s.sheet()), /You have Riley Reed at 10:00 am then\./);
  await s.type('time', '11:00');
  assert.ok([...s.sheet().querySelectorAll('button')].some((b) => words(b) === 'Book it'), 'another time is another question');
  await s.press('Book it');
  await s.press('Book it anyway', 400);
  assert.equal(n, 3);
  assert.equal(s.p.doc.querySelectorAll('.zdz-sheet').length, 0, 'nobody to write to: no further sheet');
});

test('"No day yet" takes it off the calendar, and a code is never shown to anybody', async () => {
  const s = site({ reply: { zjob_visit: SEES, zjob_clear_schedule: {} } });
  await s.B.when(7);
  await s.press('No day yet', 400);
  assert.deepEqual([s.sent('zjob_clear_schedule').length, s.p.doc.querySelectorAll('.zdz-sheet').length, s.said], [1, 0, ['It has no day now.']]);
  const bad = site({ reply: { zjob_visit: SEES, zjob_clear_schedule: new Error('not_permitted') } });
  await bad.B.when(7);
  await bad.press('No day yet');
  assert.match(words(bad.sheet()), /That did not save\. Try again\./);
  assert.doesNotMatch(words(bad.sheet()), /not_permitted/);
  const gone = site({ reply: { zjob_visit: new Error('That job is not there any more.') } });
  await gone.B.when(7);
  assert.deepEqual([gone.p.doc.querySelectorAll('.zdz-sheet').length, gone.said], [0, ['That job is not there any more.']]);
});

test('a visit that is off: the customer who still waits for somebody can be told, in words that fit whoever called it off', async () => {
  const s = site({ reply: { zjob_off: { id: 7, name: 'Pat Example', first: 'Pat', phone: '701 555 0123', tell: 'Hi Pat, your visit on Tuesday is cancelled.' } } });
  await s.B.off(7);
  await s.p.after(10);
  assert.match(words(s.sheet()), /^Tell Pat\?/);
  assert.match(s.sheet().querySelector('a').href, /^sms:7015550123\?&body=Hi%20Pat/);
  const past = site({ reply: { zjob_off: { id: 7, name: 'Pat', phone: '701 555 0123', tell: '' } } });
  await past.B.off(7);
  await past.p.after(10);
  assert.deepEqual([past.p.doc.querySelectorAll('.zdz-sheet').length, past.said], [0, ['The visit is cancelled.']]);
});

test('something that was done beside the job goes on the estimate before the invoice is made', async () => {
  const s = site({ reply: { zjob_visit: { ...SEES, done: true, estimate: 12, took: '' } } });
  await s.B.next(7);
  await s.press('Add something first', 400);
  assert.deepEqual(JSON.parse(JSON.stringify(s.opened)), [['estimate-creator', { estimate_id: 12, do: 'add' }]]);
});

test('a wrong number or another address is put right in the same place, and nobody has to be told', async () => {
  const s = site({ reply: { zjob_visit: { ...SEES, address: '22 Oak Ave, Fargo, ND 58102' }, zjob_move: { id: 7, when: 'w', name: 'Pat Example', first: 'Pat', phone: '701 555 0199', moved: false } } });
  s.p.clock.now = new Date(2027, 0, 6, 9, 5).getTime();   // and its day is over: that is no reason to ask for another one
  await s.B.when(7);
  s.box('day').value = '2027-01-05';
  await s.type('phone', '701 555 0199');
  await s.type('address', '24 Oak Ave, Fargo, ND 58102');
  await s.press('Save', 700);
  assert.deepEqual(s.sent('zjob_move').map((x) => [x.name, x.phone, x.address, x.what, x.start_local]), [[undefined, '701 555 0199', '24 Oak Ave, Fargo, ND 58102', undefined, '2027-01-05 10:00']]);
  assert.deepEqual([s.p.doc.querySelectorAll('.zdz-sheet').length, s.said], [0, ['Saved.']]);
  const paper = site({ reply: { zjob_visit: { ...SEES, estimate: 12 } } });
  await paper.B.when(7);
  assert.equal(paper.box('what'), null, 'what an estimate says is changed there');
});

test('enough for today: the hours stop, the next day is asked for, and the customer hears that they come back', async () => {
  const s = site({ reply: { zjob_pause: {}, zjob_visit: (d) => ({ ...SEES, text: d.how === 'on' ? 'I will be back on Wednesday.' : 'booked', took: '2 h' }), zjob_move: { id: 7, when: 'Wednesday', name: 'Pat Example', first: 'Pat', phone: '701 555 0123', moved: true } } });
  await s.B.pause(7);
  await s.p.after(10);
  assert.match(words(s.sheet()), /^When do you go on\?.*Pat Example · Fix the back gate.*2 h so far\..*No day yet.*Book it$/s);
  assert.deepEqual([s.sent('zjob_pause'), s.box('day').value, s.box('time').value], [[{ nonce: 'j', id: 7 }], '2027-01-05', '10:00'], 'tomorrow, at the same time');
  await s.press('Book it', 700);
  assert.equal(s.sheet().querySelector('textarea').value, 'I will be back on Wednesday.');
  const no = site({ reply: { zjob_pause: new Error('moved') } });
  await no.B.pause(7);
  assert.deepEqual([no.p.doc.querySelectorAll('.zdz-sheet').length, no.said], [0, ['That did not save. Try again.']]);
});

test('work of an earlier day that nobody finished: it is done, or it goes on, and who just began another job is asked nothing more', async () => {
  const over = async (s, detail) => { s.p.doc.dispatchEvent(new s.p.win.CustomEvent('zjob_over', { detail: { job: 7, ...detail } })); await s.p.after(20); };
  const goes = site({ reply: { zjob_pause: {}, zjob_visit: { ...SEES, day: '2027-01-03', time: '14:00' } } });
  await over(goes, { done: false, home: true });
  assert.match(words(goes.sheet()), /^When do you go on\?/);
  assert.deepEqual([goes.box('day').value, goes.box('time').value], ['2027-01-04', '09:30'], 'today, if there is still time');
  const done = site({ reply: { zjob_worker_complete: {}, zjob_visit: { ...SEES, done: true, work: 'Fix the back gate' } } });
  await over(done, { done: true, home: true });
  assert.deepEqual(done.sent('zjob_worker_complete'), [{ nonce: 'j', id: 7 }]);
  assert.match(words(done.sheet()), /^What comes next for Pat Example\?/);
  for (const d of [true, false]) {
    const busy = site({ reply: { zjob_worker_complete: {}, zjob_pause: {} } });
    await over(busy, { done: d, home: false });
    assert.deepEqual([busy.sent(d ? 'zjob_worker_complete' : 'zjob_pause').length, busy.p.doc.querySelectorAll('.zdz-sheet').length], [1, 0]);
  }
});

test('a customer with only an email address is told by email, from here', async () => {
  const s = site({ reply: { zjob_book: { id: 7, when: 'Tuesday', name: 'Pat Example', first: 'Pat', phone: '', email: 'pat@example.com' }, zjob_tell: { message: 'Sent to pat@example.com.' } } });
  await s.book({ day: '2027-01-05', time: '10:00', person: { name: 'Pat Example', email: 'pat@example.com' } });
  await s.press('Book it', 700);
  assert.deepEqual(s.need, [['name', 'So your email to Pat says who is coming.']]);
  assert.match(words(s.sheet()), /^Tell Pat\?.*It goes to pat@example\.com by email\./s);
  assert.equal(s.sheet().querySelector('a'), null, 'there is no number for Messages');
  s.sheet().querySelector('textarea').value = 'See you Tuesday';
  await s.press('Send it', 400);
  assert.deepEqual([s.sent('zjob_tell'), s.said], [[{ nonce: 'j', id: 7, how: '', to: 'pat@example.com', text: 'See you Tuesday' }], ['Booked for Tuesday', 'Sent to pat@example.com.']]);
});

test('an invoice that was made for a deposit: it goes out at the end, and one that is out is asked about', async () => {
  const end = async (bill) => { const s = site({ reply: { zjob_visit: { ...SEES, done: true, estimate: 12, bill } } }); await s.B.next(7); await s.p.after(10); return s; };
  const made = await end({ owed: 140, says: '$140.00', sent: false });
  assert.match(words(made.sheet()), /^Send the invoice now\?.*\$140\.00 is still to come\..*Later.*Send the invoice$/s);
  await made.press('Send the invoice', 400);
  const sent = await end({ owed: 140, says: '$140.00', sent: true });
  assert.match(words(sent.sheet()), /^Did they pay\?.*Not yet.*Record a payment$/s);
  await sent.press('Record a payment', 400);
  assert.deepEqual([made.opened[0][1].do, sent.opened[0][1].do], ['bill', 'paid']);
  const paid = await end({ owed: 0, says: '$0.00', sent: true });
  assert.deepEqual([paid.p.doc.querySelectorAll('.zdz-sheet').length, paid.said], [0, ['It is done, and it is paid.']]);
});
