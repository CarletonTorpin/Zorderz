/*
 * The home screen's ask bar, the parts that live on the page (zorderz/assets/js/app.js):
 *
 *   - closing the bar empties its rows, and Enter on an empty bar presses nothing, so a reminder is never saved twice;
 *   - Enter is spent on the row it presses, and an Enter that ends a word still being composed presses nothing;
 *   - Notes is asked first, from the words as they were said, and its failure never stops the bar;
 *   - dictation's slips are put back once, before anything reads the ask, while what quotes the person keeps their words;
 *   - a launch row for a whole sentence fires with no launch verb, hands the sentence to its app and keeps the chat's row
 *     under it; a row that fires only because the ask starts with its word gives way to it, and keeps the chat's row too;
 *   - without a chat (the shared device as it ships) nothing leads to one, a quick answer still shows, and an Enter that
 *     finds nothing says so.
 *
 * The rules here are a small made-up set; the server's real ones run through the same page code in
 * tests/unit/AskBarDictationTest.php.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { askBar, read, run } from './support/page.mjs';

const row = (id, re, more = {}) => Object.assign({ ids: [id], re, verb: 'Open', require_verb: false, ctx: '', key: '', icon: 'box', cc: '#0072B2' }, more);
const SENTENCE = row('walks', '^(?!how\\b).*?\\bplan (?:\\w+ )?walks\\b', { verb: 'Plan', anywhere: true, pass: 'ask' });
const PHRASES = {
  launchVerb: '\\b(open|show|new|check)\\b', fuzzyVerbs: ['open', 'show', 'check'], commAggregate: '\\breport\\b',
  launch: [row('scheduler', '\\b(schedules?|scheduling)\\b', { ctx: 'period', key: 'focus' }), row('internal-messaging', '\\b(messages?)\\b', { require_verb: true }), SENTENCE],
  ctx: { for: '\\bfor\\s+([A-Za-z]+)', for_trim: '\\s+\\btoday\\b.*$', for_lead: '^the\\s+', period: '\\b(today|tomorrow)\\b' },
  repair: [{ id: 'messages', re: '\\b((?:open|check)\\s+)(?:massages)()(?!\\w)', to: '$1messages$2' }, { id: 'broken', re: '(?<=x', to: '$1y$2' }, null],
};
const APPS = ['scheduler', 'internal-messaging', 'walks', 'sales-analytics', 'zdz-camera'].map((id) => ({ id, nm: { scheduler: 'Schedule', 'internal-messaging': 'Messages', walks: 'Walks', 'sales-analytics': 'Assistant', 'zdz-camera': 'Camera' }[id], icon: 'box', cc: '#0072B2', springboard: id === 'sales-analytics' ? false : undefined }));
const CHAT = 'Ask the assistant';
const bar = (extra, phrases = PHRASES, apps = APPS) => askBar({ apps, askPhrases: phrases }, extra);

test('an action empties the bar and its rows, and Enter on the empty bar presses nothing', () => {
  const b = bar();
  b.type('open the schedule');
  assert.equal(b.enter().opened.length, 1);
  assert.equal(b.input.value, '');
  assert.equal(b.results.innerHTML, '', 'no row is left to press again');
  const again = b.enter();
  assert.equal(again.opened.length, 1, 'the second Enter opened nothing more');
  assert.equal(again.spent, true);

  // even with a row left in the list from before
  b.results.innerHTML = '<button class="cmd-item" onclick="openApp(\'walks\')">';
  b.input.value = '   ';
  assert.equal(b.enter().opened.length, 1);
});

test('Enter is spent on the row it presses, and not while a word is being composed', () => {
  const b = bar();
  b.type('open the schedule for today');
  assert.equal(b.enter({ isComposing: true }).opened.length, 0);
  assert.equal(b.enter({ keyCode: 229 }).opened.length, 0);
  const r = b.enter();
  assert.equal(r.spent, true, 'or a browser would send the same key press on to the page that opened');
  assert.deepEqual(JSON.parse(JSON.stringify(r.opened)), [['scheduler', { source: 'orchestrator', focus: 'today' }]]);
});

test('an app whose name is being typed comes before the assistant', () => {
  const b = bar();
  assert.deepEqual(b.type('mess').slice(0, 2), ['Messages', CHAT]);
  assert.deepEqual(JSON.parse(JSON.stringify(b.enter().opened.map((o) => o[0]))), ['internal-messaging']);
  assert.equal(b.type('m')[0], CHAT, 'one letter is no name');
  assert.equal(b.type('messages from alex')[0], CHAT, 'and neither is a sentence');
  const two = bar({}, PHRASES, [...APPS, { id: 'routes', nm: 'Route Planner', icon: 'box', cc: '#0072B2' }]);
  assert.equal(two.type('planner')[0], 'Route Planner', 'a later word of the name');
  assert.equal(two.type('pl')[0], CHAT, 'but not two letters of it');
  assert.equal(two.type('lanner')[0], CHAT, 'nor its middle');
});

test('Notes is asked first, from the words as said', () => {
  const heard = [];
  const notes = { askRoute: (q) => { heard.push(q); return /^remind me\b/i.test(q) ? { kind: 'shell', action: 'notes.remind', name: 'Set a reminder', desc: '', icon: 'bell', color: '#000', run: () => heard.push('saved') } : null; } };
  const b = bar({ ZDZNotes: notes });
  assert.deepEqual(b.type('Remind me to  plan three walks today').slice(0, 2), ['Set a reminder', CHAT], 'before the sentence row, with the chat still under it');
  b.enter();
  assert.deepEqual(heard, ['Remind me to plan three walks today', 'saved']);
  heard.length = 0;
  assert.equal(b.type('open massages')[0], 'Open Messages', 'not a reminder: the ask goes on');
  assert.deepEqual(heard, ['open massages'], 'Notes hears what was said, not what the bar read');

  const broken = bar({ ZDZNotes: { askRoute() { throw new Error('x'); } } });
  assert.equal(broken.type('open the schedule')[0], 'Open Schedule');
  assert.equal(bar({ ZDZNotes: {} }).type('open the schedule')[0], 'Open Schedule', 'an older Notes with no such door');
  assert.equal(bar({ ZDZNotes: { askRoute: () => ({ kind: 'route', run() {} }) } }).type('open the schedule')[0], 'Open Schedule', 'only a row that can run');
});

test('a slip is read as the word meant; what quotes the person keeps their words', () => {
  const b = bar();
  assert.equal(b.type('open massages')[0], 'Open Messages');
  assert.deepEqual(b.enter().opened.map((o) => o[0]), ['internal-messaging']);

  assert.equal(b.type('massages about the Example job')[0], CHAT, 'a word on its own is left as said');
  const noMessages = bar({}, PHRASES, APPS.filter((a) => a.id !== 'internal-messaging'));
  assert.equal(noMessages.type('Check massages from Alex')[0], CHAT);
  assert.equal(noMessages.descs()[0], '"Check massages from Alex"', 'the chat\'s row shows what was said');
  assert.equal(noMessages.chat(), 'Check massages from Alex', '... and that is what the chat is asked');
  b.type('who can check massages');
  assert.deepEqual(b.looked, ['who can check massages'], 'the quick answer is asked in the field\'s own words');
  assert.ok(b.needles.every((n) => n === 'who can check messages'), 'the list of app names reads the word meant');

  assert.equal(b.type('take a photo labeled check massages')[0], 'Open Camera, label photos "check massages"', 'a label is what was said');
  const old = bar({}, Object.assign({}, PHRASES, { repair: undefined }));
  assert.equal(old.type('open massages')[0], CHAT, 'no list on the page: the ask is read as said');
  assert.equal(old.chat(), 'open massages');
});

test('a whole sentence\'s row fires with no launch verb and hands the sentence over', () => {
  const b = bar();
  const said = '  Hey, let\'s  plan three walks for the Example job by 4:30 PM, OK?  ';
  assert.deepEqual(b.type(said).slice(0, 2), ['Plan Walks', CHAT], 'the chat stays under it');
  const r = b.enter();
  assert.deepEqual(JSON.parse(JSON.stringify(r.opened)), [['walks', { source: 'orchestrator', ask: 'Hey, let\'s plan three walks for the Example job by 4:30 PM, OK?' }]]);
  assert.equal(b.type('how do we plan walks')[0], CHAT, 'the row\'s own pattern says what is a question');
  assert.equal(b.type('open the schedule and plan three walks')[0], 'Open Schedule', 'a launch verb keeps the order of the table');

  const without = bar({}, PHRASES, APPS.filter((a) => a.id !== 'walks'));
  assert.equal(without.type(said)[0], CHAT, 'only for someone who has the app');
  const plain = Object.assign({}, SENTENCE); delete plain.pass;
  const c = bar({}, Object.assign({}, PHRASES, { launch: [plain] }));
  c.type('we plan walks');
  assert.deepEqual(JSON.parse(JSON.stringify(c.enter().opened)), [['walks', { source: 'orchestrator' }]], 'the words go only to a row that asks for them');
});

test('at most 300 characters are handed over, and none is cut in half', () => {
  const b = bar();
  const head = 'plan three walks ';
  b.type(head + 'x'.repeat(299 - head.length) + '\u{1F600} and more');
  const ask = b.enter().opened[0][1].ask;
  assert.equal(Array.from(ask).length, 300);
  assert.ok(ask.endsWith('\u{1F600}'));
  b.type(head + 'x'.repeat(300 - head.length) + '\u{1F600}');
  assert.equal(b.enter().opened[0][1].ask, head + 'x'.repeat(300 - head.length));
});

test('a row that fires only on its first word gives way to a sentence, and never takes the chat away', () => {
  const b = bar();
  assert.equal(b.type('scheduling: plan two walks')[0], 'Plan Walks');
  const without = bar({}, PHRASES, APPS.filter((a) => a.id !== 'walks'));
  assert.deepEqual(without.type('scheduling: plan two walks').slice(0, 2), ['Open Schedule', CHAT], 'with no app for the sentence it opens as before');
  assert.deepEqual(b.type('scheduling conflicts this week?').slice(0, 2), ['Open Schedule', CHAT], 'it may be a question, so the chat stays listed');
  assert.equal(b.type('open the schedule')[1] === CHAT, false, 'a plain command is a plain command');
});

test('without a chat no row leads to it, and a quick answer still has its place', () => {
  const b = bar({}, PHRASES, APPS.filter((a) => a.id !== 'sales-analytics'));
  const none = b.type('what does a fence cost');
  assert.equal(none.includes(CHAT), false);
  assert.match(b.results.innerHTML, /id="zdz-quick-answer"/);
  assert.equal(b.enter().opened.length, 0);
  b.type('open the schedule');
  assert.doesNotMatch(b.results.innerHTML, /zdz-quick-answer/, 'a command is no question');
});

test('on the shared device a question for the chat is only that: nothing says it would be drafted', () => {
  const b = askBar({ apps: APPS, askPhrases: PHRASES, userRole: 'zdz_general' });
  assert.equal(b.type('write an email to Alex Example about the order').includes(CHAT), true);
  assert.match(askBar({ apps: APPS, askPhrases: PHRASES }).type('write an email to Alex Example about the order')[0], /^Draft an email/);
});

const inline = (apps, results = '') => {
  const els = { 'zdz-inline-answer': { innerHTML: '' } };
  const opened = [];
  const ctx = run(read('zorderz/assets/js/app.js'), ['escapeHtml', 'zdzHasChat', 'zdzChatLink', 'zdzNoAnswer', 'zdzQaKey', 'zdzQaState', 'zdzQaNone', 'zdzQaRender', 'zdzInlineHandoff'], {
    zdzData: { apps }, document: { getElementById: (id) => els[id] || null }, closeCmdPalette() {}, openApp: (id) => opened.push(id),
  });
  return { ctx, els, opened, results: { querySelector: () => results || null } };
};

test('the cards under the ask bar offer the chat only where there is one', () => {
  const answer = { result: { html: '<p>12</p>' } };
  const mount = { innerHTML: '' };
  const some = inline([{ id: 'sales-analytics' }]);
  some.ctx.zdzQaRender(mount, answer, 'how many');
  assert.match(mount.innerHTML, /Explore more/);
  assert.equal(some.ctx.zdzQaNone(mount, some.results), false, 'the bar goes on to the chat');
  some.ctx.zdzInlineHandoff({});
  assert.deepEqual(some.opened, ['sales-analytics']);

  const none = inline([{ id: 'jobs' }]);
  none.ctx.zdzQaRender(mount, answer, 'how many');
  assert.match(mount.innerHTML, /12/);
  assert.doesNotMatch(mount.innerHTML, /Explore more/);
  assert.equal(none.ctx.zdzQaNone(mount, none.results), true);
  assert.match(mount.innerHTML, /No answer to that here/);
  none.ctx.zdzInlineHandoff({});
  assert.deepEqual(none.opened, []);
  assert.match(none.els['zdz-inline-answer'].innerHTML, /No answer to that here/);
  assert.equal(inline([{ id: 'jobs' }], 'a row').ctx.zdzQaNone(mount, { querySelector: () => ({}) }), false, 'an app of that name is still opened');
});
