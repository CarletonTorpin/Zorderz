/*
 * What a press can be sure of, in every app (zdz-kit.js, "presses"): it is heard at once, it is for what stood there when the
 * finger came down, and two presses that ask the same question ask it once.
 * Run: node --test tests/js/kit-press.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const TWO = '<main><button id="a" class="b">Pick a day</button><button id="b" class="b" role="tab">Later</button><label id="l">Also this<input id="i" type="checkbox"></label></main>';

/** A page with the kit. finger(): one press of a person, at a place. ask(): a request the test answers itself. */
function start(html = TWO) {
  const open = [];
  const p = page({ html, globals: { fetch: () => new Promise((yes, no) => open.push({ yes, no })) } }).run('zorderz/assets/js/zdz-kit.js');
  const at = (id) => p.doc.getElementById(id);
  const finger = (el, more = {}) => {
    const e = Object.assign(new PageEvent('click', { bubbles: true, cancelable: true }), { isTrusted: true, detail: 1, clientX: 100, clientY: 300, timeStamp: p.clock.now }, more);
    el.dispatchEvent(e);
    return !e.defaultPrevented;
  };
  return { p, at, finger, open, kit: p.win.ZDZ.ui, heard: (el) => el.classList.contains('zdz-heard') };
}

test('a button that shows nothing of its own is dimmed while the server is asked, and not for an answer that comes at once', async () => {
  const s = start();
  s.at('a').addEventListener('click', () => { s.p.win.fetch('/x').then(() => {}, () => {}); });
  s.finger(s.at('a'));
  await s.p.after(100);
  assert.equal(s.heard(s.at('a')), false, 'most answers are there by now');
  await s.p.after(60);
  assert.equal(s.heard(s.at('a')), true);
  s.open.shift().yes({});
  await s.p.after(1);
  assert.equal(s.heard(s.at('a')), false);

  await s.p.after(1000);
  s.finger(s.at('a'));
  await s.p.after(50);
  s.open.shift().yes({});
  await s.p.after(500);
  assert.equal(s.heard(s.at('a')), false, 'a quick one never flickers');

  s.finger(s.at('a'));
  await s.p.after(200);
  s.open.shift().no(new Error('no signal'));
  await s.p.after(1);
  assert.equal(s.heard(s.at('a')), false, 'nor does it stay when nothing comes back');
});

test('two requests of one press: dimmed until both are in', async () => {
  const s = start();
  s.at('a').addEventListener('click', () => { s.p.win.fetch('/x'); s.p.win.fetch('/y'); });
  s.finger(s.at('a'));
  await s.p.after(200);
  s.open.shift().yes({});
  await s.p.after(1);
  assert.equal(s.heard(s.at('a')), true);
  s.open.shift().yes({});
  await s.p.after(1);
  assert.equal(s.heard(s.at('a')), false);
});

test('what shows for itself that it was heard is left alone: busy, other words, disabled, a tab', async () => {
  const s = start('<button id="a">Save</button><button id="b">Start</button><button id="c">Go on</button><button id="d" role="tab">Later</button><a id="e" href="#">Call</a>');
  s.at('a').addEventListener('click', () => { s.kit.busy(s.at('a'), () => s.p.win.fetch('/x')); });
  s.at('b').addEventListener('click', () => { s.at('b').textContent = 'Started'; s.p.win.fetch('/x'); });
  s.at('c').addEventListener('click', () => { s.at('c').disabled = true; s.p.win.fetch('/x'); });
  ['d', 'e'].forEach((id) => s.at(id).addEventListener('click', () => { s.p.win.fetch('/x'); }));
  for (const id of ['a', 'b', 'c', 'd', 'e']) {
    s.finger(s.at(id));
    await s.p.after(1000);
    assert.equal(s.heard(s.at(id)), false, id);
  }
  assert.equal(s.open.length, 5);
});

test('a request of the page itself dims nothing', async () => {
  const s = start();
  s.finger(s.at('a'));
  await s.p.after(400);
  s.p.win.fetch('/every-minute');
  await s.p.after(400);
  assert.equal(s.heard(s.at('a')), false);
  s.at('a').click();   // a script presses it
  s.p.win.fetch('/x');
  await s.p.after(400);
  assert.equal(s.heard(s.at('a')), false);
});

test('the second of two quick presses is not for the sheet the first one brought', async () => {
  const s = start();
  let why = '', sheet = null, pressed = 0;
  s.at('a').addEventListener('click', () => { pressed++; sheet = s.kit.sheet({ title: 'When do you go?', onClose: (r) => { why = r; } }); });
  s.finger(s.at('a'));
  await s.p.after(180);
  assert.equal(s.finger(s.p.$('.zdz-sheet-backdrop')), false, 'dropped');
  assert.equal(why, '');
  await s.p.after(100);
  s.finger(s.p.$('.zdz-sheet-x'));
  assert.equal(why, '', 'nor the third');
  await s.p.after(600);
  s.finger(s.p.$('.zdz-sheet-backdrop'));
  assert.equal(why, 'backdrop', 'a press of its own closes it');
  assert.equal(pressed, 1);
});

test('a press somewhere else right after the first one counts', async () => {
  const s = start();
  let why = '';
  s.at('a').addEventListener('click', () => { s.kit.sheet({ title: 'Add apps', onClose: (r) => { why = r; } }); });
  s.finger(s.at('a'));
  await s.p.after(200);
  s.finger(s.p.$('.zdz-sheet-x'), { clientX: 360, clientY: 90 });
  assert.equal(why, 'close');
});

test('another button under the finger is not pressed along, the same one drawn again is', async () => {
  const s = start('<div id="host"></div>');
  const host = s.at('host'), did = [];
  const draw = (words, next) => {
    host.innerHTML = '';
    const b = s.p.doc.createElement('button');
    b.textContent = words;
    b.addEventListener('click', () => { did.push(words); next(); });
    host.appendChild(b);
  };
  draw('Start', () => draw('Finish', () => {}));
  s.finger(host.firstChild);
  await s.p.after(200);
  s.finger(host.firstChild);
  assert.deepEqual(did, ['Start'], 'Finish waits for a press of its own');

  await s.p.after(1000);
  did.length = 0;
  const again = () => draw('Next', again);
  draw('Next', again);
  for (let i = 0; i < 3; i++) { s.finger(host.firstChild); await s.p.after(150); }
  assert.deepEqual(did, ['Next', 'Next', 'Next']);
});

test('pictures and edges without words are told apart by what they are', async () => {
  const s = start('<img id="small" class="thumb"><img id="large" class="full"><button id="one" class="step"><svg></svg></button><button id="two" class="step"><svg></svg></button>');
  s.finger(s.at('small'));
  await s.p.after(150);
  assert.equal(s.finger(s.at('large')), false);
  await s.p.after(1000);
  s.finger(s.at('one'));
  await s.p.after(150);
  assert.equal(s.finger(s.at('two')), true, 'a step drawn again');
});

test('a label and its box are one press, and a press by a key or a script is nobody else\'s', async () => {
  const s = start();
  const box = s.at('i');
  s.at('l').control = box;
  s.finger(s.at('l'));
  assert.equal(s.finger(box), true, 'the browser presses the box for the label');
  await s.p.after(200);
  assert.equal(s.finger(s.at('l')), true);

  await s.p.after(1000);
  s.finger(s.at('a'));
  assert.equal(s.finger(s.at('b'), { detail: 0 }), true, 'Enter on what has the focus now');
  s.finger(s.at('a'));
  let clicked = 0;
  s.at('b').addEventListener('click', () => { clicked++; });
  s.at('b').click();
  assert.equal(clicked, 1);
});

test('the same question twice within a moment is one question, and both who asked hear how it ended', async () => {
  const s = start();
  const ended = [], ask = (name, title = 'Change the visit', body = 'Who is it for?') => s.kit.sheet({ title, body, onClose: (why) => { ended.push(name + ' ' + why); } });
  const first = ask('first');
  await s.p.after(200);
  assert.equal(ask('second') === first, true);
  assert.equal(s.p.$$('.zdz-sheet').length, 1);
  ask('third', 'Change the visit', 'Somebody else?');
  assert.equal(s.p.$$('.zdz-sheet').length, 2, 'another question is another one');
  s.p.$$('.zdz-sheet-x')[1].click();
  first.close('action');
  await s.p.after(1);
  assert.deepEqual(ended, ['third close', 'first action', 'second action']);

  await s.p.after(500);
  ask('a');
  await s.p.after(5000);
  ask('b');
  assert.equal(s.p.$$('.zdz-sheet').length, 2, 'later it was meant');
});
