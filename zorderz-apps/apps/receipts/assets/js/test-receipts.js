/**
 * Receipts: the test receipts of an account in Privacy View (ZRCPT_Privacy_View), on the dashboard.
 *
 * The account picks a test Project, its photos, a count, a day and a colour, and gets a test receipt; its History lists
 * only its own. Its administrator sees them below the real ones, to open or remove. widget.js loads the page's parts and
 * hands this file what it needs (start()); Review & Approve is widget.js's own.
 *
 * Every request carries exactly its own fields besides "action" and "nonce": the platform lists them, and refuses one
 * more. A Project's id is text (26 characters) and goes back exactly as it came. Nothing is ever put into the page as
 * markup, and no browser dialog is used: Remove asks again on its own button.
 */
(function () {
  'use strict';

  var kit = null;     // what widget.js hands over
  var W = {};         // the words, from PHP
  var state = { project: null, photos: [], out: {}, busy: false, armed: {} };

  /* ---------------------------------------------------------------- small helpers */

  function $(id) { return document.getElementById(id); }

  function settings() { return window.zrcptWidgetData || {}; }

  /** One of PHP's sentences, with its {names} filled in. */
  function say(key, vars) {
    return String(W[key] || '').replace(/\{([a-z_]+)\}/g, function (all, name) {
      return vars && vars[name] !== undefined ? String(vars[name]) : '';
    });
  }

  /** An element: el('p', 'its classes', 'its text' or [children], { attribute: value }). Text is text, never markup. */
  function el(tag, cls, inside, attrs) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, attrs[k]); });
    if (Array.isArray(inside)) {
      inside.forEach(function (c) { if (c) e.appendChild(c); });
    } else if (inside !== undefined && inside !== null && inside !== '') {
      e.textContent = String(inside);
    }
    return e;
  }

  function press(e, fn) { e.addEventListener('click', fn); return e; }

  function fill(box, children) {
    box.textContent = '';
    children.forEach(function (c) { if (c) box.appendChild(c); });
  }

  function button(cls, text, fn) { return press(el('button', cls, text, { type: 'button' }), fn); }

  function ask(action, fields) {
    var fd = new FormData();
    Object.keys(fields || {}).forEach(function (k) { fd.append(k, String(fields[k])); });
    return kit.post(action, fd, true);   // action and nonce, and nothing of its own
  }

  /** What the server said went wrong, or our own sentence. */
  function why(res, fallback) {
    var d = res && res.data;
    if (d && typeof d === 'object' && d.message) return String(d.message);
    return typeof d === 'string' && d ? d : fallback;
  }

  function tag() { return el('span', 'zrcpt-w-badge zrcpt-w-badge-draft', say('test')); }

  /* ---------------------------------------------------------------- start */

  function start(k) {
    kit = k;
    W = (settings().words || {}).tests || {};
    if (!settings().pv) return;
    var again = $('zrcpt-w-new-after');
    if (again) press(again, function () { kit.input(); projects(); });
    var retry = $('zrcpt-w-retry');
    if (retry) press(retry, function () { kit.input(); });
    projects();
  }

  function box() { return $('zrcpt-w-pv'); }

  /* ---------------------------------------------------------------- which test Project */

  function projects() {
    var b = box();
    if (!b) return;
    state.project = null;
    var list = el('div', 'zrcpt-w-loading', say('loading'));
    fill(b, [el('h4', 'zrcpt-w-label', say('make')), el('p', 'zrcpt-w-hint', say('about')), list]);
    ask('zrcpt_pv_new', {}).then(function (res) {
      if (!res || !res.success) { list.textContent = why(res, say('no_answer')); return; }
      var d = res.data || {};
      var rows = d.projects || [];
      var out = [el('h4', 'zrcpt-w-label', say('make')), el('p', 'zrcpt-w-hint', say('about'))];
      if (!rows.length) {
        out.push(el('div', 'zrcpt-w-empty', say('no_projects')));
      } else {
        out.push(el('div', 'zrcpt-w-pv-list', rows.map(function (p) {
          return press(el('button', 'zrcpt-w-pv-project', [
            tag(), el('strong', '', p.code || p.customer), el('span', 'zrcpt-w-muted', [p.code ? p.customer : '', p.address].filter(Boolean).join(' \u00B7 '))
          ], { type: 'button', 'data-project': String(p.id) }), function () { open(String(p.id)); });
        })));
      }
      out.push(el('p', 'zrcpt-w-hint', left(d.left_today) + (d.admin ? '' : ' ' + say('no_admin'))));
      fill(b, out);
    }).catch(function () { list.textContent = say('offline'); });
  }

  function left(n) { return say('left', { n: n === undefined || n === null ? '' : n, max: settings().pvPerDay || '' }); }

  /* ---------------------------------------------------------------- one test receipt */

  function open(id) {
    var b = box();
    if (!b || !id) return;
    var back = button('zrcpt-w-btn zrcpt-w-btn-secondary zrcpt-w-pv-back', '\u2190 ' + say('projects'), projects);
    fill(b, [back, el('div', 'zrcpt-w-loading', say('loading'))]);
    ask('zrcpt_pv_new', { project_id: id }).then(function (res) {
      if (!res || !res.success) { fill(b, [back, el('div', 'zrcpt-w-lookup-error', why(res, say('no_answer')), { role: 'alert' })]); return; }
      form(b, back, res.data || {});
    }).catch(function () { fill(b, [back, el('div', 'zrcpt-w-lookup-error', say('offline'), { role: 'alert' })]); });
  }

  function form(b, back, d) {
    var p = d.project || {};
    var max = parseInt(d.max_photos, 10) || settings().pvMaxPhotos || 1;
    state.project = p;
    state.photos = (d.photos || []).map(function (x) { return { id: parseInt(x.media_id, 10) || 0, thumb: x.thumb || '', day: x.captured_at || '' }; });
    state.out = {};
    state.photos.forEach(function (x, i) { if (i >= max) state.out[x.id] = true; });
    var parts = [back,
      el('h4', 'zrcpt-w-label', [tag(), el('span', '', ' ' + [p.code, p.customer].filter(Boolean).join(' \u00B7 '))]),
      el('p', 'zrcpt-w-hint', p.address || '')];
    if (!state.photos.length) {
      fill(b, parts.concat([el('div', 'zrcpt-w-empty', say('no_photos'))]));
      return;
    }
    var units = settings().pvMaxUnits || 1;
    var materials = d.materials || [];
    var coloured = materials.some(function (m) { return m.colours.length; });   // then its colour is picked, not typed
    parts.push(
      el('p', 'zrcpt-w-label', say('photos', { max: max })),
      el('div', 'zrcpt-w-pv-photos', state.photos.map(function (x, i) { return photo(x, i, max); })),
      el('label', 'zrcpt-w-label', say('date'), { 'for': 'zrcpt-w-pv-date' }),
      el('input', 'zrcpt-w-input', '', { type: 'date', id: 'zrcpt-w-pv-date', value: d.install_date || '' }),
      el('label', 'zrcpt-w-label', say('units'), { 'for': 'zrcpt-w-pv-units' }),
      el('input', 'zrcpt-w-input', '', { type: 'number', id: 'zrcpt-w-pv-units', min: '1', max: String(units), step: '1', inputmode: 'numeric' }),
      coloured ? null : el('label', 'zrcpt-w-label', say('colour'), { 'for': 'zrcpt-w-pv-colour' }),
      coloured ? null : el('input', 'zrcpt-w-input', '', { type: 'text', id: 'zrcpt-w-pv-colour', maxlength: '31', autocomplete: 'off' }),
      el('div', '', materials.map(material)),
      el('div', 'zrcpt-w-lookup-error', '', { id: 'zrcpt-w-pv-err', role: 'alert', style: 'display:none' }),
      press(el('button', 'zrcpt-w-btn zrcpt-w-btn-primary zrcpt-w-btn-full', say('go'), { type: 'button', id: 'zrcpt-w-pv-go' }), make),
      el('p', 'zrcpt-w-hint', left(d.left_today)));
    fill(b, parts);
  }

  /** The grade and colour of one material, each at Auto until somebody picks. */
  function material(m) {
    function pick(what, list, none) {
      return el('label', '', [el('span', '', say('pick_' + what)), el('select', 'zrcpt-w-input',
        [el('option', '', say(none), { value: '' })].concat(list.map(function (x) { return el('option', '', x.title, { value: x.id }); })), { 'data-pick': what })]);
    }
    return el('fieldset', 'zrcpt-w-material', [el('legend', 'zrcpt-w-label', m.title), el('div', 'zrcpt-material-row', [
      m.grades.length ? pick('grade', m.grades, 'pick_auto') : null,
      m.grades.length > 1 ? pick('also', m.grades, 'pick_none') : null,
      m.colours.length ? pick('colour', m.colours, 'pick_auto') : null
    ])], { 'data-zrcpt-material': m.key });
  }

  /** What was picked: { material: { grade, also, colour } }. */
  function picked() {
    var out = {};
    document.querySelectorAll('#zrcpt-w-pv [data-zrcpt-material]').forEach(function (box) {
      var mine = out[box.getAttribute('data-zrcpt-material')] = {};
      box.querySelectorAll('select').forEach(function (s) { mine[s.getAttribute('data-pick')] = s.value; });
    });
    return JSON.stringify(out);
  }

  /** A photo's day, short enough for its tile ("Dec 19"), in the business's own language. */
  function shortDay(day) {
    var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(day);
    var ui = (window.ZDZ || {}).ui;
    return m ? new Date(+m[1], m[2] - 1, +m[3]).toLocaleDateString(ui && ui.locale ? ui.locale() : undefined, { month: 'short', day: 'numeric' }) : '';
  }

  /** One photo to leave out or put back: at least one stays, and at most max. */
  function photo(x, i, max) {
    var name = say('photo', { n: i + 1 });
    var b = el('button', 'zrcpt-w-pv-photo' + (state.out[x.id] ? ' zrcpt-w-pv-out' : ''), [
      x.thumb ? el('img', '', '', { src: x.thumb, alt: name, loading: 'lazy' }) : el('span', 'zrcpt-w-pv-num', String(i + 1)),
      el('span', 'zrcpt-w-muted', shortDay(x.day))
    ], { type: 'button', 'data-photo': String(x.id), 'aria-pressed': state.out[x.id] ? 'false' : 'true', 'aria-label': name });
    return press(b, function () {
      var out = !!state.out[x.id];
      if (out ? chosen().length >= max : chosen().length <= 1) return;
      state.out[x.id] = !out;
      b.className = 'zrcpt-w-pv-photo' + (out ? '' : ' zrcpt-w-pv-out');
      b.setAttribute('aria-pressed', out ? 'true' : 'false');
    });
  }

  function chosen() {
    return state.photos.map(function (x) { return x.id; }).filter(function (id) { return id > 0 && !state.out[id]; });
  }

  function value(id) { var e = $(id); return e ? String(e.value || '').trim() : ''; }

  function make() {
    if (state.busy || !state.project) return;
    var err = $('zrcpt-w-pv-err');
    function no(text) { if (err) { err.textContent = text; err.style.display = ''; } }
    if (err) err.style.display = 'none';
    var ids = chosen();
    var day = value('zrcpt-w-pv-date');
    var units = value('zrcpt-w-pv-units');
    var max = settings().pvMaxUnits || 1;
    if (!ids.length) return no(say('need_photo'));
    if (!/^\d{4}-\d{2}-\d{2}$/.test(day)) return no(say('need_date'));
    if (!/^\d+$/.test(units) || +units < 1 || +units > max) return no(say('need_units', { max: max }));
    state.busy = true;
    kit.status();
    kit.steps();
    var fields = { project_id: state.project.id, install_date: day, units: units, colour: value('zrcpt-w-pv-colour'), media_ids: ids.join(',') };
    if (document.querySelector('#zrcpt-w-pv [data-zrcpt-material]')) fields.material = picked();
    ask('zrcpt_pv_generate', fields).then(function (res) {
      state.busy = false;
      kit.stop();
      if (!res || !res.success) { kit.error(why(res, say('no_answer'))); return; }
      kit.success(res.data || {});
      var title = document.querySelector('.zrcpt-w-success-title');
      if (title) title.textContent = say('made');
      var next = $('zrcpt-w-res-next');
      if (next) fill(next, [el('div', 'zrcpt-w-res-next-line', '\u2709 ' + say('next'))]);
      kit.history();
    }).catch(function () {
      state.busy = false;
      kit.stop();
      kit.error(say('maybe'));   // the answer was lost: it may have been made
    });
  }

  /* ---------------------------------------------------------------- History */

  /** The account's History: its test receipts, which are never counted. */
  function history(into) {
    if (!into || !kit) return;
    ask('zrcpt_pv_list', {}).then(function (res) {
      if (!res || !res.success) { fill(into, [el('div', 'zrcpt-w-empty', why(res, say('no_answer')))]); return; }
      rows(into, (res.data && res.data.tests) || [], true);
    }).catch(function () { fill(into, [el('div', 'zrcpt-w-empty', say('offline'))]); });
  }

  /** Its administrator's: the same, below the real ones, to open or remove. With none, nothing is added. */
  function adminList(under) {
    if (!under || !kit) return;
    ask('zrcpt_pv_list', {}).then(function (res) {
      var list = (res && res.success && res.data && res.data.tests) || [];
      if (!list.length) return;
      var inner = el('div', '');
      under.appendChild(el('div', 'zrcpt-w-pv-admin', [el('h4', 'zrcpt-w-label', say('admin_title')), el('p', 'zrcpt-w-hint', say('admin_about')), inner]));
      rows(inner, list, false);
    }).catch(function () { /* the real History stands on its own */ });
  }

  function rows(into, list, own) {
    if (!list.length) { fill(into, [el('div', 'zrcpt-w-empty', say('none'))]); return; }
    fill(into, list.map(function (r) { return row(r, own); }));
  }

  function row(r, own) {
    var id = parseInt(r.id, 10) || 0;
    var st = r.state || {};
    var remove = el('button', 'zrcpt-w-item-del', say('remove'), { type: 'button', 'data-remove': String(id) });
    press(remove, function () { gone(id, remove); });
    if (r.unmarked) {   // its Project is no longer a test: nothing of it is known here, it can only be removed
      return item(id, [el('div', 'zrcpt-w-item-title', [el('span', '', say('unmarked') + ' '), tag()]), el('div', 'zrcpt-w-item-meta', say('unmarked_why'))], [remove]);
    }
    var badge = st.sent ? el('span', 'zrcpt-w-badge zrcpt-w-badge-sent', say(own ? 'sent' : 'sent_you'))
      : (st.approved ? el('span', 'zrcpt-w-badge zrcpt-w-badge-approved', say('approved')) : el('span', 'zrcpt-w-badge zrcpt-w-badge-draft', say('needs')));
    var when = st.sent && st.sent_at ? st.sent_at : (st.approved && st.approved_at ? st.approved_at : '');
    var actions = [remove];
    if (own) {
      actions.unshift(press(el('button', 'zrcpt-w-item-action ' + (st.sent ? 'zrcpt-w-item-action-ghost' : (st.approved ? 'zrcpt-w-item-action-send' : 'zrcpt-w-item-action-approve')),
        say(st.sent ? 'view' : (st.approved ? 'send' : 'review')), { type: 'button', 'data-review': String(id) }), function () { kit.review(id); }));
    }
    return item(id, [
      el('div', 'zrcpt-w-item-title', [el('span', '', (r.address || r.title || say('test')) + ' '), tag(), el('span', '', ' '), badge]),
      el('div', 'zrcpt-w-item-meta', [r.date, r.project_code, when].filter(Boolean).join(' \u00B7 ')),
      /^https?:\/\//.test(r.permalink || '') ? el('div', 'zrcpt-w-item-link', [el('a', 'zrcpt-w-item-link-a', [el('span', 'zrcpt-w-item-link-text', r.permalink)], { href: r.permalink, target: '_blank', rel: 'noopener' })]) : null
    ], actions);
  }

  function item(id, info, actions) {
    return el('div', 'zrcpt-w-item zrcpt-w-pv-row', [el('div', 'zrcpt-w-item-info', info), el('div', 'zrcpt-w-item-actions', actions)], { 'data-item-id': String(id) });
  }

  /** Remove, for good: the first press asks on the button itself; a second within six seconds removes. */
  function gone(id, b) {
    if (!id || b.disabled) return;
    if (!state.armed[id]) {
      state.armed[id] = setTimeout(function () { delete state.armed[id]; b.textContent = say('remove'); }, 6000);
      b.textContent = say('sure');
      return;
    }
    clearTimeout(state.armed[id]);
    delete state.armed[id];
    b.disabled = true;
    function stays(text) {
      b.disabled = false;
      b.textContent = say('remove');
      kit.note(document.querySelector('.zrcpt-w-item[data-item-id="' + id + '"]'), text, 'err');
    }
    ask('zrcpt_pv_remove', { post_id: id }).then(function (res) {
      if (res && res.success) { kit.history(); } else { stays(why(res, say('no_answer'))); }
    }).catch(function () { stays(say('still')); });
  }

  window.ZRCPTTests = { start: start, history: history, adminList: adminList };
})();
