/*
 * The rows of the Item Engine's forms: one more, one less, and the numbers a pricing method uses.
 * Run: node --test tests/js/item-form.test.mjs
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { page, PageEvent } from './support/mini-dom.mjs';

const made = (i, id, qty, was = '') => `<div class="zie-row"><input type="hidden" name="item[made][${i}][was]" value="${was}"><select name="item[made][${i}][item_id]"><option value="">Pick</option><option value="board"${id === 'board' ? ' selected' : ''}>Board</option></select><input type="text" name="item[made][${i}][qty]" value="${qty}"><button type="button" data-zie-remove hidden>Remove</button></div>`;
const fact = (i, name, value) => `<div class="zie-row"><input type="hidden" name="scheme[price][row][${i}][was]" value="${name}"><input type="text" name="scheme[price][row][${i}][name]" value="${name}"><input type="text" name="scheme[price][row][${i}][value]" value="${value}"><select name="scheme[price][row][${i}][kind]"><option value="text">Words</option><option value="number" selected>A number</option></select><button type="button" data-zie-remove hidden>Remove</button></div>`;
const html = '<div class="zie-rows" id="made" data-zie-next="2">' + made(0, 'board', '2', '0:board') + made(1, '', '') + '<button type="button" data-zie-add hidden>Add</button></div>'
  + '<div class="zie-rows" id="facts" data-zie-next="2">' + fact(0, 'markup', '2') + fact(1, '', '') + '<button type="button" data-zie-add hidden>Add</button></div>'
  + '<select id="zie-method"><option value="flat">One price</option><option value="per_area" selected>By area</option><option value="tiered">In steps</option></select>'
  + '<div id="amount" data-zie-for="flat"><input type="text" value=""></div><div id="rate" data-zie-for="per_unit per_area"><input type="text" value=""></div>'
  + '<div id="steps" data-zie-for="tiered"><input type="hidden" value="0"><input type="text" value=""></div><div id="old" data-zie-for="tiered"><input type="text" value="30"></div>';

const open = () => page({ html }).run('zorderz/assets/js/zdz-item-form.js');
const names = (p, sel) => p.$$(sel + ' [name]').map((b) => b.getAttribute('name'));

test('the buttons are there only with the script, and a new row is empty and has a number of its own', () => {
  const p = open();
  assert.equal(p.$('[data-zie-add]').hidden, false);
  p.$('#made [data-zie-add]').click();
  p.$('#made [data-zie-add]').click();
  const rows = p.$$('#made .zie-row');
  assert.equal(rows.length, 4);
  assert.deepEqual(names(p, '#made').slice(6), ['item[made][2][was]', 'item[made][2][item_id]', 'item[made][2][qty]', 'item[made][3][was]', 'item[made][3][item_id]', 'item[made][3][qty]']);
  assert.deepEqual([...rows[3].querySelectorAll('[name]')].map((b) => b.value), ['', '', '']);
  assert.equal(p.$('#made').lastElementChild.hasAttribute('data-zie-add'), true, 'the button stays at the end');

  p.$('#facts .zie-row [data-zie-remove]').click();
  assert.equal(p.$$('#facts .zie-row').length, 1);
  p.$('#facts [data-zie-add]').click();
  assert.equal(names(p, '#facts')[4], 'scheme[price][row][2][was]', 'only the number of the row changes');
  assert.equal(p.$$('#facts select')[1].value, 'number', 'what a new value usually is stays picked');
});

test('the last row is emptied, not taken away', () => {
  const p = open();
  p.$$('#made [data-zie-remove]')[1].click();
  p.$('#made [data-zie-remove]').click();
  assert.equal(p.$$('#made .zie-row').length, 1);
  assert.deepEqual(p.$$('#made [name]').map((b) => b.value), ['', '', '']);
});

test('a pricing method shows what it uses, and never hides what holds something', () => {
  const p = open(), shown = () => ['amount', 'rate', 'steps', 'old'].filter((id) => !p.$('#' + id).hidden);
  assert.deepEqual(shown(), ['rate', 'old']);
  const m = p.$('#zie-method');
  m.value = 'tiered';
  m.dispatchEvent(new PageEvent('change', { bubbles: true }));
  assert.deepEqual(shown(), ['steps', 'old']);
});
