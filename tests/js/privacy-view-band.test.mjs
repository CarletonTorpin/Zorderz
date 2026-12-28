/*
 * The band at the foot of a Privacy View account's pages (ZDZ_Privacy_View::mask_html()), the kit's sheet
 * (zorderz/assets/css/zdz-kit.css) and the app shell (zorderz/assets/css/app.css): on a phone a sheet and the navigation
 * stand on the bottom of the screen, where the band is, so they keep their buttons and words above it. Worked out from the
 * shipped rules themselves, for a screen of 390 by 844 and others.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read } from './support/privacy-view-dom.mjs';

const css = read('zorderz/assets/css/zdz-kit.css').replace(/\/\*[\s\S]*?\*\//g, '');
const php = read('zorderz/inc/class-zdz-privacy-view.php');
const BAND = Number((/const BANNER_PX\s*=\s*(\d+);/.exec(php) || [])[1]);

/** Cuts the wide screens' block out of the kit's sheet rules: [ the rules for every screen, those from 820 px ]. */
const at = css.indexOf('@media (min-width:820px){\n  .zdz-sheet-root{');
const end = css.indexOf('\n}', at);
const every = css.slice(0, at) + css.slice(end + 2), wide = css.slice(at, end);

/** One property of the first rule for exactly this selector. */
function prop(rules, selector, name) {
  const m = new RegExp('(?:^|[\\n}])\\s*' + selector.replace(/[.]/g, '\\.') + '\\{([^}]*)\\}').exec(rules);
  assert.ok(m, 'no rule for ' + selector);
  const all = [...m[1].matchAll(/(?:^|;)\s*([a-z-]+)\s*:\s*([^;]+)/g)].filter((d) => d[1] === name);
  return all.length ? all[all.length - 1][2].trim() : null;
}

/** A length in pixels: px, calc() of sums, env() and var() with their fallbacks. */
function px(value, given) {
  let v = value;
  for (let i = 0; i < 6 && /env\(|var\(/.test(v); i++) {
    v = v.replace(/env\(([a-z-]+),([^()]*)\)|var\((--[a-z0-9-]+),([^()]*)\)/g, (m, e, ed, n, nd) => { const k = e || n, d = e ? ed : nd; return k in given ? given[k] + 'px' : d.trim(); });
  }
  const sum = v.replace(/^calc\((.*)\)$/, '$1').split('+').map((x) => x.trim());
  return sum.reduce((t, x) => { assert.match(x, /^\d+(\.\d+)?(px)?$/, value); return t + parseFloat(x); }, 0);
}

/** The last of a rule's padding, from the shorthand or its own property. */
const footPadding = () => px(prop(every, '.zdz-sheet-foot', 'padding').split(/\s+(?![^(]*\))/)[2], {});

test('the band is one line of a known height, and only a page that carries it says so', () => {
  assert.ok(BAND >= 20 && BAND <= 60, String(BAND));
  const bar = php.slice(php.indexOf("$bar = '<div id=\"' . self::BANNER_ID"), php.indexOf("{display:none!important}</style>';"));
  for (const part of ['position:fixed;left:0;right:0;bottom:0', "box-sizing:border-box;height:' . self::BANNER_PX . 'px", 'white-space:nowrap;overflow:hidden', ":root{--zdz-pv-band:' . self::BANNER_PX . 'px}"]) {
    assert.ok(bar.includes(part), part);
  }
  assert.equal((php.match(/--zdz-pv-band:/g) || []).length, 1, 'set in one place, beside the band');
  assert.ok(!/--zdz-pv-band\s*:/.test(css), 'and never by the kit');
});

test('on a phone a sheet\'s last button is wholly above the band', () => {
  assert.equal(prop(every, '.zdz-sheet-root', 'inset'), '0');
  assert.equal(prop(every, '.zdz-sheet-root', 'align-items'), 'flex-end', 'the sheet stands on the bottom of the screen');
  const pad = prop(every, '.zdz-sheet', 'padding-bottom');
  for (const [height, safe] of [[844, 0], [844, 34], [568, 0], [932, 34]]) {
    const button = height - px(pad, { '--zdz-pv-band': BAND, 'safe-area-inset-bottom': safe }) - footPadding();
    assert.ok(button <= height - BAND, `390 x ${height}, inset ${safe}: the button ends at ${button}, the band starts at ${height - BAND}`);
    assert.ok(button <= height - safe, 'and above the safe area');
    // without the band nothing has moved
    assert.equal(px(pad, { 'safe-area-inset-bottom': safe }), safe);
  }
});

test('on a wide screen a sheet stands in the middle, clear of the band, and is no taller for it', () => {
  const root = prop(wide, '.zdz-sheet-root', 'padding-bottom');
  assert.equal(px(root, {}), px(prop(wide, '.zdz-sheet-root', 'padding'), {}));
  assert.equal(px(root, { '--zdz-pv-band': BAND }), px(root, {}) + BAND);
  assert.equal(px(prop(wide, '.zdz-sheet', 'padding-bottom'), { '--zdz-pv-band': BAND }), 0);
});

/** Every value the app shell gives a property of exactly this selector, whichever screen the rule is for. */
const shell = read('zorderz/assets/css/app.css').replace(/\/\*[\s\S]*?\*\//g, '');
function values(selector, name) {
  const rx = new RegExp('(?:^|[\\n{}])\\s*' + selector.replace(/[.#>\s-]/g, (c) => (c === ' ' ? '\\s+' : '\\' + c)) + '\\s*\\{([^{}]*)\\}', 'g');
  return [...shell.matchAll(rx)].flatMap((m) => [...m[1].matchAll(/(?:^|;)\s*([a-z-]+)\s*:\s*([^;]+)/g)].filter((x) => x[1] === name).map((x) => x[2].trim().replace(/\s+/g, ' ')));
}
const tall = (v, height) => v.replace(/(\d+(?:\.\d+)?)dvh/g, (m, n) => (parseFloat(n) * height) / 100 + 'px').replace(/calc\( /, 'calc(').replace(/ \)$/, ')');

test('the app\'s own navigation, the page above it and what floats over it move up by the band, and only by it', () => {
  // the navigation (a phone's bar, twice: its first rule and the phone's own; a wide screen's side bar), the room the page
  // leaves for it, the install note, and the button that ends a reorder
  for (const [selector, name, least] of [['.bnav', 'padding-bottom', 3], ['#view-main', 'padding-bottom', 3], ['.zdz-install-banner', 'bottom', 1], ['.zdz-widget-reorder-done', 'bottom', 1]]) {
    // the side bar's first rule for a wide screen is set over by a later one for the same screens
    const all = values(selector, name).filter((v, i, list) => v !== 'var(--ref-space-2)' || i === list.length - 1);
    assert.ok(all.length >= least, selector + ': ' + all.length);
    for (const v of all) {
      for (const [height, safe] of [[844, 0], [844, 34], [900, 0]]) {
        const without = px(tall(v, height), { 'safe-area-inset-bottom': safe });
        assert.equal(px(tall(v, height), { '--zdz-pv-band': BAND, 'safe-area-inset-bottom': safe }), without + BAND, selector + ' ' + v);
      }
    }
  }
});

test('an app opened as a page, or full screen, ends where the band begins: a bar of its own at the bottom too', () => {
  for (const selector of ['.app-viewport', 'body.zdz-focus-open #dash-widget-zone > .dash-widget-container.zdz-focused']) {
    const all = values(selector, 'inset');
    assert.equal(all.length, 1, selector);
    const [top, sides, bottom] = all[0].split(/\s+(?![^(]*\))/);
    assert.equal(top, '0'); assert.equal(sides, '0');
    assert.equal(px(bottom, { '--zdz-pv-band': BAND }), BAND);
    assert.equal(px(bottom, {}), 0, 'the whole screen for everyone else');
    assert.deepEqual(values(selector, 'bottom'), [], 'no second rule sets it back');
  }
});

test('the band\'s words can be read in every theme, and on a page that carries no theme', () => {
  const style = read('zorderz/style.css').replace(/\/\*[\s\S]*?\*\//g, '');
  const ref = Object.fromEntries([...style.matchAll(/(--ref-[a-z0-9-]+)\s*:\s*(#[0-9A-Fa-f]{6})/g)].map((m) => [m[1], m[2]]));
  const hex = (v) => (/^#/.test(v) ? v : ref[/var\((--ref-[a-z0-9-]+)/.exec(v)[1]]);
  const light = (c) => { const [r, g, b] = [1, 3, 5].map((i) => parseInt(c.slice(i, i + 2), 16) / 255).map((x) => (x <= 0.03928 ? x / 12.92 : Math.pow((x + 0.055) / 1.055, 2.4))); return 0.2126 * r + 0.7152 * g + 0.0722 * b; };
  const contrast = (a, b) => { const [x, y] = [light(a), light(b)]; return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
  const bar = /background:var\(--sys-danger,(#[0-9A-F]{6})\);color:var\(--sys-on-danger,(#[0-9A-F]{6})\)/.exec(php);
  const sun = /:root\[data-theme="sunlight"\]\{--sys-on-danger:var\((--ref-[a-z0-9-]+),(#[0-9A-F]{6})\)\}/.exec(php);
  assert.ok(bar && sun);
  assert.ok(contrast(bar[1], bar[2]) >= 4.5, 'no theme');
  const themes = [...style.matchAll(/:root(?:, :root)?\[data-theme="([a-z]+)"\]\s*\{([^}]*)\}/g)].filter((m) => /--sys-error\s*:/.test(m[2]));
  assert.ok(themes.length >= 3, String(themes.length));
  for (const [, name, rules] of themes) {
    const back = hex(/--sys-error\s*:\s*([^;]+)/.exec(rules)[1].trim());
    const words = name === 'sunlight' ? ref[sun[1]] || sun[2] : bar[2];
    assert.ok(contrast(back, words) >= 4.5, `${name}: ${words} on ${back} is ${contrast(back, words).toFixed(2)}`);
  }
});
