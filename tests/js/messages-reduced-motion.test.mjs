/*
 * With Reduce Motion on, a message ("Saved", Undo, an error) is still seen. One element carries both classes: app.css's
 * .toast starts it invisible and lets an animation show it; the kit takes that animation away for people who asked for
 * less motion, so the same rule has to say what a shown message looks like.
 */
import test from 'node:test';
import assert from 'node:assert/strict';
import { read } from './support/page.mjs';

const strip = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const rules = (css, sel) => [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].filter((m) => m[1].split(',').map((s) => s.trim()).includes(sel)).map((m) => m[2].replace(/\s+/g, ''));
/** What stands inside each "less motion" block, up to its own closing brace. */
function calm(css) {
  return css.split('@media (prefers-reduced-motion:reduce){').slice(1).map((rest) => {
    let depth = 1, i = 0;
    while (depth && i < rest.length) { depth += rest[i] === '{' ? 1 : (rest[i] === '}' ? -1 : 0); i++; }
    return rest.slice(0, i - 1);
  });
}

test('a shown message is visible and still; a closing one is hidden', () => {
  const app = strip(read('zorderz/assets/css/app.css'));
  assert.ok(rules(app, '.toast').some((r) => /(^|;)opacity:0(;|$)/.test(r)), 'the element starts invisible');
  const body = calm(strip(read('zorderz/assets/css/zdz-kit.css'))).find((b) => b.includes('.zdz-toast'));
  assert.ok(rules(body, '.zdz-toast').some((r) => r.includes('animation-name:none')));
  const shown = rules(body, '.zdz-toast').join(';'), gone = rules(body, '.zdz-toast.out').join(';');
  assert.ok(shown.includes('opacity:1') && shown.includes('transform:none'), 'shown at once, where it belongs');
  assert.ok(gone.includes('opacity:0'));
  assert.ok(body.indexOf('.zdz-toast.out{opacity:0}') > body.indexOf('.zdz-toast{opacity:1'), 'and the closing rule wins');
});
