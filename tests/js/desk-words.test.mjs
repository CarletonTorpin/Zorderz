/*
 * The words on the Document desk's screens: the script's own table and the server's (ZEST_Desk_Screen_Words) say the same,
 * every word is used and every word used is there, and all of them keep the house style.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read, rules, desk, DESK } from './support/desk-page.mjs';

const { words } = await rules();
const WORDS = JSON.parse(JSON.stringify(words)), KEYS = Object.keys(WORDS);

test('the script and the server hold the same words, in the same order', () => {
  const php = read('zorderz-apps/apps/estimate/includes/class-zest-desk-screen-words.php'), there = {};
  for (const m of php.matchAll(/^\t\t\t'([a-z0-9_]+)' => __\( '((?:[^'\\]|\\.)*)', 'zorderz' \),$/gm)) { there[m[1]] = m[2].replace(/\\(['\\])/g, '$1'); }
  assert.deepEqual(there, WORDS);
  assert.deepEqual(Object.keys(there), KEYS);
  // a sentence with a blank tells its translator what goes in it
  const bare = [...php.matchAll(/^(.*)\n\t\t\t'([a-z0-9_]+)' => __\( '[^\n]*%(?:\d\$)?s/gm)].filter((m) => !/translators: /.test(m[1])).map((m) => m[2]);
  assert.deepEqual(bare, []);
});

test('every word the screens use is there, and every word there is used', () => {
  const from = DESK.indexOf('var WORDS = {'), code = DESK.slice(0, from) + DESK.slice(DESK.indexOf('\n\t};', from));
  const texts = new Set([...code.matchAll(/'((?:[^'\\\n]|\\.)*)'/g)].map((m) => m[1]));
  const has = (k) => Object.hasOwn(WORDS, k), kinds = ['estimate', 'invoice'];
  const missing = [...code.matchAll(/\b(say|sayFor|hasWords)\('([a-z0-9_]+)'(?=[,)])/g)].flatMap((m) => (m[1] === 'sayFor' ? kinds.map((k) => m[2] + '_' + k) : [m[2]])).filter((k) => !has(k));
  assert.deepEqual(missing, []);

  // names put together from a part in the code and a part that comes with an answer
  const list = (name) => [...new RegExp(name + ' = \\[([^\\]]*)\\]').exec(code)[1].matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
  const families = {
    tab_: ['estimate', 'invoice', 'earlier'], old_s_: ['draft', 'sent', 'viewed', 'replied', 'accepted', 'invoiced', 'archived', 'declined'], old_accept_: ['waiting', 'done', 'failed'], accept_: ['waiting', 'done', 'failed'],
    old_mark_: ['marked', 'draft'], sched_: ['off', 'test', 'on'], sched_a_: ['off', 'test', 'on', 'absent'], count_: ['waiting', 'sending', 'done', 'check'], resend_from_: ['file', 'last', 'desk'], plan_how_: ['override', 'for', 'maker'],
    old_copy_: kinds.flatMap((k) => [k, k + '_at']), dep_over_: kinds.flatMap((k) => [k, k + '_limit']), send_: list('SEND_WHY'), run_: [...list('RUN_COUNTS'), ...list('RUN_WHY')],
    note_: ['no_salesperson', 'estimate_in_check', 'salesperson_mixed', 'no_email_client', 'invoice_gone', 'tried_before', 'interrupted', 'body_missing', 'extra_fields_refused', 'date_moved', 'date_put_back', 'not_emailed', 'no_email',
      'lead_not_made', 'lead_two', 'lead_not_finished', 'agreement_due'],
    problem_: ['no_salesperson', 'no_email_no_client', 'estimate_not_sent_yet', 'not_a_desk_document', 'cannot_unlock', 'estimate_unreadable', 'salesperson_mixed', 'plan_failed', 'picked_email_differs', 'linked_mismatch', 'deposit_over'],
  };
  const made = Object.entries(families).flatMap(([part, rest]) => { assert.ok(texts.has(part), part + ' is not in the code'); return rest.map((r) => part + r); })
    .concat(['opened', 'viewed', 'engaged'].flatMap((l) => ['_once', '_times'].flatMap((n) => [l + n, l + n + '_at'])), ['dep_maybe_limit', 'dep_message_limit', 'streak_one_off', 'streak_many_off']);
  assert.deepEqual(made.filter((k) => !has(k)), []);
  const used = new Set([...texts, ...made, ...[...texts].flatMap((t) => kinds.map((k) => t + '_' + k))]);
  assert.deepEqual(KEYS.filter((k) => !used.has(k)), []);
});

test('the words keep the house style', () => {
  for (const [k, w] of Object.entries(WORDS)) {
    assert.doesNotMatch(w, /[\u2013\u2014]/, k + ': no long dashes');
    assert.doesNotMatch(w, /\bAI\b|\bai\b/, k);
    assert.doesNotMatch(w, /<|&[a-z]+;/, k + ': text only');
    assert.doesNotMatch(w, / {2}|\s$/, k);
    const n = [...w.matchAll(/%(\d)\$s/g)].map((m) => +m[1]), plain = (w.match(/%s/g) || []).length;
    assert.ok(plain <= 1 && (plain === 0 || n.length === 0), k + ': one blank without a number, or all with one');
    assert.deepEqual([...new Set(n)].sort(), Array.from({ length: Math.max(0, ...n) }, (x, i) => i + 1), k);
    for (const token of w.match(/\{[^}]*\}/g) || []) { assert.ok(['{billing}', '{Billing}', '{postcode}', '{region}', '{phone}'].includes(token), k + ' ' + token); }
  }
});

test('a site\'s own language is used where the server sent it, and a blank is filled in once', async () => {
  const p = await desk({ list: () => ({ docs: [], next: null }) }, { words: { title: 'Bureau', new_estimate: 'Nouveau devis', none_estimate: '', wrong: 5 }, boot: { billing: { connected: true, name: 'example books %s {region}' } } });
  assert.match(p.text(), /^Bureau/);
  assert.ok(p.offers('Nouveau devis'));
  assert.match(p.text(), /No estimates here yet\./, 'one with no words of its own stays in English');
  const say = p.win.ZESTDesk.say;
  assert.equal(say('save_unlooked', 'It said %2$s {billing}.', '1001'), 'It said %2$s {billing}. It may have saved as 1001, so it is not saved again from here. Look in the list first; what you typed stays on this device.');
  assert.equal(say('send_billing_down'), 'Example books %s {region} is not answering; nothing was sent.', 'a name at the start of a sentence takes a capital');
  assert.equal(say('region'), 'State');
  assert.equal(say('no_such_word'), 'no_such_word');
});
