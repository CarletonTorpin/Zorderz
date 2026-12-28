/*
 * Prep's page for tests that press its buttons: the shipped scripts, run whole over the markup its PHP class prints, with a
 * made-up site behind them that keeps every request.
 *
 *   const s = prep( { data: { ... }, answers: { action: fields => reply data | Error | { fail: 'why', more: { ... } } } } );
 *   await s.ready;   s.$( '#id' )   s.press( element | selector )   s.type( element, text )   s.pick( input, files )
 *   s.sent           [ [ action, fields ], ... ]; a JSON field is parsed
 */
import { page, read, Element } from './mini-dom.mjs';

if (!('options' in Element.prototype)) { Object.defineProperty(Element.prototype, 'options', { get() { return this.querySelectorAll('option'); } }); }
if (!('selectedIndex' in Element.prototype)) { Object.defineProperty(Element.prototype, 'selectedIndex', { get() { return Math.max(0, this.querySelectorAll('option').map((o) => o.value).indexOf(this.value)); } }); }

const DIR = 'zorderz-apps/apps/prep/';
const CLASS = read(DIR + 'includes/class-zprep-app.php');
const SHELL = CLASS.slice(CLASS.indexOf('<div class="zprep-w'), CLASS.indexOf('return (string) ob_get_clean();')).replace(/<\?php[\s\S]*?\?>/g, '').replace(/<\?php[\s\S]*$/, '');
const SCRIPTS = ['reader-notes', 'install-merge', 'photo', 'shop-orders', 'sections', 'match', 'job-sizes', 'list-notes', 'widget'];

/** What the server says of a person who runs the shop. */
export const DATA = {
  ajaxurl: '/ajax', nonce: 'n', queueMode: 'manager', canManage: true, version: 'x', settings: {}, letterhead: '', colors: ['grey', 'sand'],
  kindLabels: { lamp: 'Lamp' }, autoRoll: '', contract: {}, reader: {}, user: { name: 'Alex', is_admin: true, privacy_view: false },
  shop: { photo: true, runPhoto: true, sends: false, takes: true, to: 'the office' },
  internal: {
    purposes: [{ key: 'general', label: 'Internal use', customer: false }, { key: 'theirs', label: 'A customer’s job', customer: true }],
    kinds: [{ id: 'lamp', label: 'Lamp' }, { id: 'custom', label: 'Custom' }], sheet: null, widths: [40, 60], reportUrl: '',
  },
};
/** ... and of somebody the settings let send an order. */
export const SENDER = { queueMode: 'team', canManage: false, user: { name: 'Jordan', is_admin: false, privacy_view: false }, shop: { photo: true, runPhoto: true, sends: true, takes: false, to: 'Sam' } };

export const ORDER = {
  kind: 'internal', remake_id: 4, job_key: 'remake:4', title: 'Jig covers', ref_code: 'INT-GEN-26-004', purpose_label: 'Internal use', for_whom: '', reason_text: '', pieces: 6,
  pieces_cut_before: 0, status: 'open', assignee_id: 0, assignee_name: '', asked: false, pinned: true, sheet: null, force_roll: 0, mine: false,
  measurements: [{ kind: 'lamp', qty: 6, width_in: 12, height_in: 24, notes: '' }],
};
export const PLAN = { summary: { total_pieces: 6 }, pages: [], deliverables: [], material_cost: { rolls: [] }, warnings: [], cut_state: { state: 'none' } };

export function prep(o = {}) {
  const sent = [];
  const answers = { zprep_approved_to_cut: () => ({ configured: true, jobs: o.jobs || [], stage: '' }), zprep_remakes_list: () => ({ remakes: o.orders || [], reasons: {}, colors: [], widths: [] }), zprep_users_list: () => ({ users: [{ id: 3, name: 'Sam', role_label: 'Shop' }] }), ...o.answers };
  const fetch = async (url, req) => {
    const fields = {};
    for (const [k, v] of req.body.entries()) { if (k !== 'action' && k !== 'nonce') { try { fields[k] = JSON.parse(v); fields[k] = typeof fields[k] === 'object' ? fields[k] : v; } catch (e) { fields[k] = v; } } }
    const action = req.body.get('action');
    sent.push([action, fields]);
    const r = answers[action] ? await answers[action](fields) : { fail: 'nobody answers ' + action };
    if (r instanceof Error) { throw r; }
    const said = JSON.stringify(r.fail ? { success: false, data: { message: r.fail, ...r.more } } : { success: true, data: r });
    return { status: 200, text: async () => said, json: async () => JSON.parse(said) };
  };
  /** A picture opens a moment after it is given its address, unless its file is called "broken". */
  class Picture {
    set src(u) { this.address = u; const f = p.urls.made.find((x) => x.u === u).b; setImmediate(() => { if (/broken/.test(f.name)) { this.onerror(); } else { this.width = 3200; this.height = 2400; this.onload(); } }); }
  }
  const data = { ...DATA, ...o.data };
  const p = page({ html: SHELL, globals: { fetch, Image: Picture, zprepWidgetData: data } });
  p.$$('[style]').forEach((e) => { if (/display:\s*none/.test(e.getAttribute('style'))) { e.style.display = 'none'; } }); // as the markup starts
  SCRIPTS.forEach((s) => p.run(DIR + 'assets/js/' + s + '.js'));
  const find = (x) => { const e = typeof x === 'string' ? p.$(x) : x; if (!e) { throw new Error('not on the page: ' + x); } return e; };
  return {
    p, sent, data, answers, $: p.$, $$: p.$$, after: p.after,
    ready: p.after(100),
    of: (action) => sent.filter((x) => x[0] === action).map((x) => x[1]),
    async press(x) { find(x).click(); await p.after(0); },
    async type(x, text) { const e = find(x); e.value = String(text); e.dispatchEvent(new p.win.Event('input', { bubbles: true })); await p.after(0); },
    async tick(x, on = true) { const e = find(x); e.checked = on; e.dispatchEvent(new p.win.Event('input', { bubbles: true })); e.dispatchEvent(new p.win.Event('change', { bubbles: true })); await p.after(0); },
    async choose(x, value) { const e = find(x); e.value = String(value); e.dispatchEvent(new p.win.Event('change', { bubbles: true })); await p.after(0); },
    async pick(x, ...names) { const e = find(x); e.files = names.map((n) => new File(['x'], n, { type: /\.txt$/.test(n) ? 'text/plain' : 'image/jpeg' })); e.dispatchEvent(new p.win.Event('change', { bubbles: true })); await p.after(5); },
  };
}
