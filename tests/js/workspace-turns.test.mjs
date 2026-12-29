/*
 * The Ai Workspace page (assets/workspace.js): a question asked while another turn runs in a conversation this page does
 * not show, and what the line under the text field says once the answer is there.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { page } from './support/mini-dom.mjs';

async function open(site) {
  const asked = [];
  const fetch = async (url, how) => {
    const path = url.replace('/ws/', ''), method = (how && how.method) || 'GET';
    asked.push(method + ' ' + path);
    const [status, data] = site(method + ' ' + path);
    return { ok: status < 400, status, json: async () => data };
  };
  const p = page({ html: '<div id="zaw-app" class="zaw"></div>', globals: { ZAW_CONFIG: { root: '/ws/', nonce: 'n', ready: true, granted: true, owner: true, cap: 1 }, fetch } });
  p.run('zorderz-apps/apps/ai-workspace/assets/workspace.js');
  p.doc.dispatchEvent(new p.win.Event('DOMContentLoaded'));
  await p.after(30);
  const ask = async (q) => { p.$('.zaw-input').value = q; p.$('.zaw-form').dispatchEvent(new p.win.Event('submit')); await p.after(30); };
  return { p, asked, ask };
}

const turn = (more) => ({ turn_id: 't1', conv: 'c1', state: 'running', final: false, question: 'The first one.', answer: '', progress: [], ...more });

test('a turn that runs somewhere else is shown, with its Stop, and the new question is kept', async () => {
  const w = await open((what) => ({
    'GET thread': [200, { conversations: [{ conv_key: 'c1', updated: '2026-03-04 10:00:00', turns: 1 }] }],
    'GET thread?conv=c1': [200, { turns: [turn()] }],
    'POST turn': [409, { code: 'busy', message: 'One turn at a time.', data: { status: 409, conv: 'c1' } }],
  }[what] || [200, {}]));
  assert.match(w.p.$('.zaw-thread').textContent, /No messages yet/);
  await w.ask('The second one.');
  assert.match(w.p.$('.zaw-thread').textContent, /The first one\./);
  assert.equal(w.p.$('.zaw-stop').hidden, false);
  assert.equal(w.p.$('.zaw-input').value, 'The second one.');
  assert.equal(w.p.$('.zaw-msg').textContent, 'One turn at a time.');
});

test('what was said while the runner was away goes when the answer is there', async () => {
  const w = await open((what) => ({
    'GET thread': [200, { conversations: [] }],
    'POST turn': [200, { ...turn({ state: 'queued' }), runner: 'down' }],
    'GET turn/t1': [200, turn({ state: 'done', final: true, answer: 'Here.' })],
  }[what] || [200, {}]));
  await w.ask('The first one.');
  assert.match(w.p.$('.zaw-msg').textContent, /not running right now/);
  await w.p.after(1600);
  assert.match(w.p.$('.zaw-thread').textContent, /Here\./);
  assert.equal(w.p.$('.zaw-msg').textContent, '');
});
