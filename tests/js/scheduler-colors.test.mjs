/*
 * The Schedule's words can be read in light, dark, and sunlight mode: 4.5 to 1 against what is behind them, reckoned
 * from the stylesheets themselves (the theme's colors, then the Schedule's own rules).
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const read = (f) => readFileSync(new URL('../../' + f, import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
const plain = (css) => css.replace(/@media[^{]*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/g, '');
const THEME = plain(read('zorderz/style.css')) + plain(read('zorderz/assets/css/app.css'));
const CSS = plain(['widget', 'board', 'connections'].map((n) => read('zorderz-apps/apps/scheduler/assets/css/' + n + '.css')).join('\n'));

/** Every declaration of the rules whose selector list names one of these, the last one winning. */
function rules(css, wanted) {
  const out = {};
  for (const [, sels, body] of css.matchAll(/([^{}]+)\{([^{}]*)\}/g)) {
    if (!sels.split(',').some((s) => wanted.includes(s.trim()))) { continue; }
    for (const d of body.split(';')) {
      const at = d.indexOf(':');
      if (at > 0) { out[d.slice(0, at).trim()] = d.slice(at + 1).trim(); }
    }
  }
  return out;
}
const own = rules(CSS, ['.zsch-w']);
const modes = Object.fromEntries(['light', 'dark', 'sunlight'].map((m) => [m, { ...rules(THEME, [':root', ':root[data-theme="' + m + '"]']), ...own }]));

/** A color as [r, g, b, a]. */
function color(value, vars, depth = 0) {
  assert.ok(depth < 12, 'a color that names itself: ' + value);
  const v = /^var\(\s*(--[\w-]+)\s*(?:,\s*([\s\S]+))?\)$/.exec(value);
  if (v) { return color(vars[v[1]] === undefined ? v[2] : vars[v[1]], vars, depth + 1); }
  if (value === 'transparent') { return [0, 0, 0, 0]; }
  const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(value);
  if (hex) { const h = hex[1].length === 3 ? [...hex[1]].map((c) => c + c).join('') : hex[1]; return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16)).concat(1); }
  const rgb = /^rgba?\(([^)]+)\)$/.exec(value);
  assert.ok(rgb, 'a color this test cannot read: ' + value);
  const n = rgb[1].split(',').map(Number);
  return [n[0], n[1], n[2], n[3] === undefined ? 1 : n[3]];
}
const over = (top, under) => [0, 1, 2].map((i) => top[i] * top[3] + under[i] * (1 - top[3])).concat(1);
const light = (c) => { const f = c.slice(0, 3).map((x) => { x /= 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4; }); return 0.2126 * f[0] + 0.7152 * f[1] + 0.0722 * f[2]; };

/** Contrast of a text rule on a stack of boxes, the outermost first. Opacity of the words and of every box counts. */
function contrast(mode, words, ...boxes) {
  const vars = modes[mode];
  let behind = color('var(--sys-surface)', vars), faint = 1;
  for (const b of boxes) {
    const r = rules(CSS, b);
    faint *= Number(r.opacity || 1);
    if (r.background) { behind = over(color(r.background, vars), behind); }
  }
  const w = rules(CSS, words);
  const ink = color(w.color || 'var(--sys-text)', vars);
  ink[3] *= faint * Number(w.opacity || 1);
  const a = light(over(ink, behind)), b = light(behind);
  return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
}

const CELL = ['.zsch-w-cell'], OUT = ['.zsch-w-cell', '.zsch-w-cell.is-out'], DAY = ['.zsch-cw-day'], DAY_OUT = ['.zsch-cw-day', '.zsch-cw-day.is-out'];
const EVT_OUT = ['.zsch-w-evt', '.zsch-w-cell.is-out .zsch-w-evt'], FIELD = ['.zsch-w-field input'];
const PAIRS = [
  ['the number of a day', ['.zsch-w-cellnum'], CELL],
  ['the number of today', ['.zsch-w-cellnum', '.zsch-w-cell.is-today .zsch-w-cellnum'], CELL],
  ['the number of a day of the other month', ['.zsch-w-cellnum'], OUT],
  ['an appointment on a day of the other month', EVT_OUT, OUT, EVT_OUT],
  ['"+3 more"', ['.zsch-w-more'], CELL],
  ['the day of the week, on a phone', ['.zsch-cw-dow'], DAY],
  ['the day of the week, other month', ['.zsch-cw-dow'], DAY_OUT],
  ['the day, on a phone', ['.zsch-cw-num'], DAY],
  ['the day, other month', ['.zsch-cw-num', '.zsch-cw-day.is-out .zsch-cw-num'], DAY_OUT],
  ['today, on a phone', ['.zsch-cw-num', '.zsch-cw-day.is-today .zsch-cw-num'], DAY],
  ['a day under the month\'s bars', ['.zsch-cs-num'], ['.zsch-cs-tick', '.zsch-cs-tick.is-out']],
  ['New appointment: the name of a box', ['.zsch-w-field'], ['.zsch-w-modal-card']],
  ['New appointment: what is typed', FIELD, FIELD],
  ['New appointment: the note about Outlook', ['.zsch-w-sync-note'], ['.zsch-w-modal-card']],
  ['Save', ['.zsch-w-btn--primary'], ['.zsch-w-btn--primary']],
  ['a chosen view', ['.zsch-w-tab.is-active'], ['.zsch-w-tab.is-active']],
  ['Team, in a day\'s list', ['.zsch-w-daytag.is-shared'], ['.zsch-w-dayrow'], ['.zsch-w-daytag.is-shared']],
  ['Mine, in a day\'s list', ['.zsch-w-daytag.is-personal'], ['.zsch-w-dayrow'], ['.zsch-w-daytag.is-personal']],
  ['clearing hours', ['.zsch-w-pill#zsch-paint-clear.is-active'], ['.zsch-w-pill#zsch-paint-clear.is-active']],
  ['day hours: an open hour', ['.zsch-de-lab'], ['.zsch-de-slot'], ['.zsch-de-slot.is-open']],
  ['day hours: a busy hour', ['.zsch-de-lab'], ['.zsch-de-slot'], ['.zsch-de-slot.is-busy']],
  ['day hours: Save', ['.zsch-de-save'], ['.zsch-de-save']],
  ['the week: Move on a visit', ['.zsch-bd-link'], ['.zsch-bd-card']],
  ['the week: no longer on the Schedule', ['.zsch-bd-former'], ['.zsch-bd-table tbody th']],
  ['connected calendars: Disconnect', ['.zsch-conncal-mini.is-danger'], ['.zsch-conncal-acct']],
];

for (const mode of Object.keys(modes)) {
  test('every word of the Schedule can be read in ' + mode + ' mode', () => {
    for (const [name, words, ...boxes] of PAIRS) {
      const c = contrast(mode, words, ...boxes);
      assert.ok(c >= 4.5, name + ': ' + c.toFixed(2) + ' to 1');
    }
  });
}
