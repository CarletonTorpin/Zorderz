/* The Charts card of an account in Privacy View: totals, and nothing else.
 *
 * It talks to four requests and nothing else: zch_pv_health, zch_pv_vocab, zch_pv_ask (question) and zch_pv_run (spec).
 * What comes back is a figure, or a table of figures by group and by period. A group of fewer than the least number of
 * customers has no figure here: asked about on its own it reads "fewer than 5", and in a table it is not listed at all (a
 * place in a table with no figure reads "fewer than 5" whether it holds a few customers or none).
 *
 * Everything drawn is written as text (textContent). Nothing on this card opens a record or keeps anything. Money, numbers
 * and dates are written the business's way, by the platform's kit (ZDZ.ui).
 */
(function () {
  'use strict';

  var C = window.zchAgg || {};
  var ACTIONS = { health: 'zch_pv_health', vocab: 'zch_pv_vocab', ask: 'zch_pv_ask', run: 'zch_pv_run' };
  var FIELDS = { health: [], vocab: [], ask: ['question'], run: ['spec'] };
  var REFUSAL = 'Not available at this access level';
  var NO_ANSWER = 'Charts did not answer. Try again.';
  var MONEY = { revenue: true, avg_job: true };
  var WIDE_PERIODS = 6;      // more periods than this: one short table for each period, not a table to scroll
  var MAX_QUESTION = 300;
  var LEAST = 5;

  function kit() { return (window.ZDZ && window.ZDZ.ui) ? window.ZDZ.ui : null; }

  function el(tag, attrs, kids) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      var v = attrs[k];
      if (v == null || v === false) { return; }
      if (k === 'text') { n.textContent = String(v); }
      else if (k === 'class') { n.className = String(v); }
      else if (k === 'on') { Object.keys(v).forEach(function (ev) { n.addEventListener(ev, v[ev]); }); }
      else { n.setAttribute(k, v === true ? '' : String(v)); }
    });
    (kids || []).forEach(function (c) { if (c) { n.appendChild(c); } });
    return n;
  }

  function clear(n) { while (n.firstChild) { n.removeChild(n.firstChild); } }

  /** One of the four requests, with only its own fields. Resolves with the reply's data; rejects with a sentence. */
  function send(what, fields) {
    var action = ACTIONS[what];
    var k = kit();
    if (!action || !C.ajaxUrl || !C.nonce) { return Promise.reject(new Error(REFUSAL)); }
    if (!k || !k.post) { return Promise.reject(new Error('Charts needs the current version of Zorderz. Reload the app.')); }
    var body = new URLSearchParams();
    body.append('action', action);
    body.append('nonce', C.nonce);
    FIELDS[what].forEach(function (f) {
      if (fields && typeof fields[f] === 'string') { body.append(f, fields[f]); }
    });
    // 45 seconds, not the kit's 30: one request can wait for the hub twice (the answer, then the word lists) and then for
    // Privacy View's own check of the reply. The server's waits add up to less than this.
    return k.post(C.ajaxUrl, body, { ajaxAuth: true, timeout: 45000 }).catch(function (e) {
      var b = e && e.body;
      if (typeof b === 'string') { try { b = JSON.parse(b); } catch (x) { b = null; } }
      var d = (b && typeof b === 'object' && b.data && typeof b.data === 'object') ? b.data : {};
      throw new Error(String(d.message || (e && e.message) || NO_ANSWER));
    });
  }

  /* ------------------------------------------------------------------ words and numbers */

  function least(min) { return Math.max(LEAST, parseInt(min, 10) || LEAST); }
  function fewer(min) { return 'fewer than ' + least(min); }

  function plain(value) {
    var k = kit();
    return value.toLocaleString(k && k.locale ? k.locale() : 'en-US', { maximumFractionDigits: 2 });
  }

  function money(value, places) {
    var k = kit();
    return k && k.money ? k.money(value, places) : '$' + value.toLocaleString('en-US', { minimumFractionDigits: places, maximumFractionDigits: places });
  }

  function figure(value, measure) {
    if (typeof value !== 'number' || !isFinite(value)) { return ''; }
    return MONEY[measure] ? money(value, 2) : plain(value);
  }

  function day(ymd) { var k = kit(); return k && k.ymd ? k.ymd(ymd) : ymd; }

  /** One group's other figures, beside the one that was asked for: its jobs, its customers, its revenue. */
  function alsoWords(total, measure) {
    if (!total || typeof total !== 'object') { return ''; }
    var parts = [];
    if (measure !== 'jobs' && typeof total.jobs === 'number') { parts.push(plain(total.jobs) + (total.jobs === 1 ? ' job' : ' jobs')); }
    if (measure !== 'customers' && typeof total.customers === 'number') { parts.push(plain(total.customers) + (total.customers === 1 ? ' customer' : ' customers')); }
    if (measure !== 'revenue' && typeof total.revenue === 'number') { parts.push(money(total.revenue, 2) + ' revenue'); }
    return parts.length ? 'The same group: ' + parts.join(' \u00b7 ') : '';
  }

  // A table whose groups can overlap has no total (the site sends none), so there are only two kinds of total line.
  function totalWords(measure) {
    return measure === 'avg_job' ? 'Average job across the groups shown' : 'Total of the groups shown';
  }

  /* ------------------------------------------------------------------ the answer */

  function shows(row) { return !row[3] && typeof row[2] === 'number'; }
  function cell(row, measure, min) { return shows(row) ? figure(row[2], measure) : fewer(min); }

  /** A table of label and figure, with a bar for each figure that shows. rows: [label, -, figure, small]. */
  function listTable(head, rows, measure, min) {
    var top = rows.reduce(function (m, r) { return shows(r) && r[2] > m ? r[2] : m; }, 0);
    var body = el('tbody');
    rows.forEach(function (r) {
      var bar = null;
      if (shows(r)) {
        bar = el('span', { class: 'zcha-bar', 'aria-hidden': 'true' });
        if (top > 0) { bar.style.width = Math.max(1, Math.round(100 * Math.max(0, r[2]) / top)) + '%'; }
      }
      body.appendChild(el('tr', { class: shows(r) ? '' : 'zcha-small' }, [
        el('th', { scope: 'row', text: r[0] }),
        el('td', { class: 'zcha-num', text: cell(r, measure, min) }),
        el('td', { class: 'zcha-barcell' }, [bar])
      ]));
    });
    return el('table', { class: 'zcha-table' }, [
      el('thead', {}, [el('tr', {}, [el('th', { scope: 'col', text: head[0] }), el('th', { scope: 'col', class: 'zcha-num', text: head[1] }), el('th', { class: 'zcha-barcell', 'aria-hidden': 'true' })])]),
      body
    ]);
  }

  /** Groups down, periods across: only for a few periods. */
  function crossTable(d, rows, periods, groups, min) {
    var by = {};
    rows.forEach(function (r) { by[r[0] + '\u0001' + r[1]] = r; });
    var head = el('tr', {}, [el('th', { scope: 'col', text: d.split.label || 'Group' })]);
    periods.forEach(function (p) { head.appendChild(el('th', { scope: 'col', class: 'zcha-num', text: p })); });
    var body = el('tbody');
    groups.forEach(function (g) {
      var tr = el('tr', {}, [el('th', { scope: 'row', text: g })]);
      periods.forEach(function (p) {
        // no row for this group in this period: no figure either way, so it reads the same as a small group
        var r = by[p + '\u0001' + g] || [p, g, null, true];
        tr.appendChild(el('td', { class: 'zcha-num' + (shows(r) ? '' : ' zcha-small'), text: cell(r, d.measure.key, min) }));
      });
      body.appendChild(tr);
    });
    return el('table', { class: 'zcha-table zcha-cross' }, [el('thead', {}, [head]), body]);
  }

  /** Does any period-and-group pair come twice (two groups that read the same once their names were hidden)? */
  function repeats(rows) {
    var seen = {};
    return rows.some(function (r) {
      var k = String(r[0]) + '\u0001' + String(r[1]);
      if (seen[k]) { return true; }
      seen[k] = true;
      return false;
    });
  }

  /** A reply's row [period, group, figure, small] as listTable reads one. */
  function byGroup(r) { return [r[1], null, r[2], r[3]]; }
  function byPeriod(r) { return [r[0], null, r[2], r[3]]; }

  function texts(list) { return (Array.isArray(list) ? list : []).filter(function (x) { return typeof x === 'string' && x; }); }
  function para(cls, text) { return el('p', { class: cls, text: text }); }

  /** The figures of an answer, whichever way they are best read. */
  function drawFigures(box, d, rows) {
    var min = d.min_customers, key = d.measure.key, group = d.split.label || 'Group';
    var periods = texts(d.periods), groups = texts(d.groups);
    if (rows.length === 1 && periods.length <= 1 && groups.length <= 1) {
      box.appendChild(para('zcha-figure' + (shows(rows[0]) ? '' : ' zcha-small'), cell(rows[0], key, min)));
      box.appendChild(para('zcha-unit', d.measure.label + (groups[0] && groups[0] !== 'All jobs' ? ' \u00b7 ' + groups[0] : '')));
      var also = alsoWords(d.total, key);
      if (also) { box.appendChild(para('zcha-also', also)); }
    } else if (periods.length <= 1) {
      box.appendChild(listTable([group, d.measure.label], rows.map(byGroup), key, min));
    } else if (groups.length <= 1) {
      box.appendChild(listTable(['Period', d.measure.label], rows.map(byPeriod), key, min));
    } else if (periods.length <= WIDE_PERIODS && !repeats(rows)) {
      // a table that can be wider than the card: an area of its own that scrolls sideways and takes the keyboard
      box.appendChild(el('div', { class: 'zcha-scroll', tabindex: '0', role: 'region', 'aria-label': group + ' by period, a table that scrolls sideways' },
        [crossTable(d, rows, periods, groups, min)]));
    } else {
      // many periods, or two groups under one name (a table with one line a group would lose one of them): a short table
      // for each period, every row on a line of its own
      periods.filter(function (p, i) { return periods.indexOf(p) === i; }).forEach(function (p) {
        var own = rows.filter(function (r) { return r[0] === p; }).map(byGroup);
        if (!own.length) { return; }
        box.appendChild(el('h5', { class: 'zcha-period', text: p }));
        box.appendChild(listTable([group, d.measure.label], own, key, min));
      });
    }
    if (rows.length > 1 && d.total && typeof d.total.value === 'number') {
      box.appendChild(para('zcha-total', totalWords(key) + ': ' + figure(d.total.value, key)));
    }
    if (typeof d.caption === 'string' && d.caption) { box.appendChild(para('zcha-caption', d.caption)); }
    texts(d.notes).forEach(function (n) { box.appendChild(para('zcha-note', n)); });
  }

  function drawAnswer(box, d) {
    clear(box);
    if (!d || typeof d !== 'object') { box.appendChild(para('zcha-msg', NO_ANSWER)); return; }
    var small = d.status === 'small';
    if (d.status !== 'ok' && !small) { box.appendChild(para('zcha-msg', String(d.message || REFUSAL))); return; }
    if (!d.measure || typeof d.measure.key !== 'string' || !d.split || typeof d.split !== 'object' || !(small || Array.isArray(d.rows))) {
      box.appendChild(para('zcha-msg', NO_ANSWER));
      return;
    }
    if (typeof d.title === 'string' && d.title) { box.appendChild(el('h4', { class: 'zcha-title', text: d.title })); }
    var chips = (Array.isArray(d.chips) ? d.chips : []).filter(function (c) { return c && typeof c.label === 'string' && c.label; });
    if (chips.length) {
      box.appendChild(el('ul', { class: 'zcha-chips', 'aria-label': 'What was counted' }, chips.map(function (c) {
        return el('li', { class: 'zcha-chip', text: c.label });
      })));
    }
    var rows = small ? [] : d.rows.filter(function (r) { return Array.isArray(r) && r.length === 4; });
    if (rows.length) {
      drawFigures(box, d, rows);
    } else {
      // the whole question is about fewer than the least group, or no group of its table has that many: the hub answers
      // both the same way, so one sentence says both
      box.appendChild(para('zcha-figure zcha-small', fewer(d.min_customers)));
      box.appendChild(para('zcha-note', 'No group of ' + least(d.min_customers) + ' or more customers here, so there is no figure to show.'));
    }
    var read = texts(d.read_as);
    if (read.length) { box.appendChild(para('zcha-read', 'Read as: ' + read.join(' \u00b7 '))); }
    if (d.meta && typeof d.meta.date === 'string' && d.meta.date) {
      box.appendChild(para('zcha-foot', 'Data through ' + day(d.meta.date) + '. A group of ' + fewer(d.min_customers) + ' customers never has a figure here.'));
    }
  }

  /* ------------------------------------------------------------------ the card */

  function option(value, label) { return el('option', { value: value, text: label }); }

  /** The entries of a list that are { key, label } with words in both. */
  function pairs(list) {
    return (Array.isArray(list) ? list : []).filter(function (x) { return x && typeof x === 'object' && typeof x.key === 'string' && x.key && typeof x.label === 'string' && x.label; });
  }

  function picker(label, name, options) {
    var s = el('select', { class: 'zcha-select', name: name, 'aria-label': label }, options);
    return { node: el('label', { class: 'zcha-pick' }, [el('span', { class: 'zcha-pick-label', text: label }), s]), value: function () { return s.value; } };
  }
  function keyed(list) { return pairs(list).map(function (x) { return option(x.key, x.label); }); }
  function named(any, list) { return [option('', any)].concat(texts(list).map(function (x) { return option(x, x); })); }

  function years(v) {
    var y = Array.isArray(v.years) ? v.years : [];
    return y.length === 2 && typeof y[0] === 'number' && typeof y[1] === 'number' ? y : null;
  }

  function periodOptions(v) {
    var out = [option('all', 'All years'), option('this_year', 'This year'), option('ytd', 'Year to date'), option('last_12m', 'Last 12 months')];
    var y = years(v);
    for (var n = y ? y[1] : 0; y && n >= y[0] && out.length < 60; n--) { out.push(option(String(n), String(n))); }
    return out;
  }

  function Card(root) {
    this.root = root;
    this.answer = el('div', { class: 'zcha-answer', role: 'status', 'aria-live': 'polite' });
    this.busy = false;
    this.start();
  }

  Card.prototype.say = function (text) {
    clear(this.answer);
    this.answer.appendChild(para('zcha-msg', text));
  };

  /** Charts did not open (the hub asleep, the level off): the sentence, and a way to try again without reloading. */
  Card.prototype.closed = function (text) {
    var self = this;
    if (!this.root.contains(this.answer)) {      // build() had begun and could not finish: the sentence still needs its place
      clear(this.root);
      this.root.appendChild(this.answer);
    }
    this.say(text);
    this.answer.appendChild(el('button', { class: 'zcha-go zcha-again', type: 'button', text: 'Try again', on: { click: function () { self.start(); } } }));
  };

  Card.prototype.start = function () {
    var self = this;
    if (this.opening) { return; }
    this.opening = true;
    clear(this.root);
    this.root.appendChild(this.answer);
    this.say('Opening Charts\u2026');
    send('health').then(function (h) {
      if (!h || h.status !== 'ok') { self.closed(String((h && h.message) || REFUSAL)); return null; }
      return send('vocab');
    }).then(function (v) {
      if (!v) { return; }
      if (v.status !== 'ok' || !pairs(v.measures).length) { self.closed(String(v.message || REFUSAL)); return; }
      // lists this card cannot draw read as "did not answer", with the way to try again: never half a card
      try { self.build(v); } catch (x) { self.closed(NO_ANSWER); }
    }).catch(function (e) { self.closed(String((e && e.message) || NO_ANSWER)); })
      .then(function () { self.opening = false; });
  };

  /**
   * One request at a time. While one is out every control of the card is off (so a second press cannot be taken for a new
   * question), and when it is back they are on again and the keyboard is where it was. ask: a function that sends the
   * request. A reply this card cannot draw reads as "did not answer": the card never stays busy.
   */
  Card.prototype.work = function (button, ask) {
    var self = this;
    if (this.busy) { return; }
    this.busy = true;
    this.root.classList.add('is-busy');
    this.root.setAttribute('aria-busy', 'true');
    var controls = Array.prototype.slice.call(this.root.querySelectorAll('button, input, select')).filter(function (c) { return !c.disabled; });
    controls.forEach(function (c) { c.disabled = true; });
    this.say('Working\u2026');
    var done = function () {
      self.busy = false;
      self.root.classList.remove('is-busy');
      self.root.removeAttribute('aria-busy');
      controls.forEach(function (c) { c.disabled = false; });
      if (!document.activeElement || document.activeElement === document.body) { try { button.focus(); } catch (x) { /* nothing to focus */ } }
    };
    var out;
    try { out = Promise.resolve(ask()); } catch (x) { out = Promise.reject(new Error(NO_ANSWER)); }
    out.then(function (d) {
      var box = el('div', {});
      try { drawAnswer(box, d); } catch (x) { clear(box); box.appendChild(para('zcha-msg', NO_ANSWER)); }
      clear(self.answer);
      while (box.firstChild) { self.answer.appendChild(box.firstChild); }
    }, function (e) { self.say(String((e && e.message) || NO_ANSWER)); }).then(done, done);
  };

  /** The ask box: one question in words. */
  Card.prototype.askForm = function (v) {
    var self = this, y = years(v);
    var input = el('input', { class: 'zcha-input', type: 'text', name: 'zcha_question', maxlength: MAX_QUESTION, autocomplete: 'off',
      'aria-label': 'Ask Charts for a total', placeholder: 'How many customers had a paid job' + (y ? ' in ' + y[1] : ' this year') + '?' });
    var go = el('button', { class: 'zcha-go', type: 'submit', text: 'Ask' });
    return el('form', { class: 'zcha-ask', on: { submit: function (ev) {
      ev.preventDefault();
      var q = input.value.replace(/\s+/g, ' ').trim();
      if (!q) { input.focus(); return; }
      self.work(go, function () { return send('ask', { question: q.slice(0, MAX_QUESTION) }); });
    } } }, [input, go]);
  };

  /** The pickers: one total, built from the hub's own lists. */
  Card.prototype.buildForm = function (v) {
    var self = this;
    var f = (v.filters && typeof v.filters === 'object') ? v.filters : {};
    var sizes = (Array.isArray(f.job_sizes) ? f.job_sizes : []).filter(function (x) { return typeof x === 'number' && x > 0; });
    var p = {
      measure: picker('Count', 'zcha_measure', keyed(v.measures)),
      split: picker('Group by', 'zcha_split', keyed(v.splits)),
      grain: picker('Over time', 'zcha_grain', keyed(v.grains)),
      period: picker('Period', 'zcha_period', periodOptions(v)),
      town: picker('Town', 'zcha_town', named('Any town', f.areas)),
      product: picker('Product', 'zcha_product', named('Any product', f.products)),
      paid: picker('Payment', 'zcha_paid', [option('any', 'Paid or not'), option('paid', 'Paid only'), option('unpaid', 'Unpaid only')])
    };
    if (sizes.length) {
      p.size = picker('Job size', 'zcha_size', [option('', 'Any size')].concat(sizes.map(function (x) { return option(String(x), money(x, 0) + ' or more'); })));
    }
    var show = el('button', { class: 'zcha-go zcha-show', type: 'submit', text: 'Show' });
    return el('form', { class: 'zcha-build', 'aria-label': 'Build a total', on: { submit: function (ev) {
      ev.preventDefault();
      var spec = { measure: p.measure.value() }, filters = {};
      if (p.period.value() !== 'all') { spec.periods = [p.period.value()]; }
      ['grain', 'split'].forEach(function (k) { if (p[k].value() && p[k].value() !== 'none') { spec[k] = p[k].value(); } });
      if (p.town.value()) { filters.areas = [p.town.value()]; }
      if (p.product.value()) { filters.products = [p.product.value()]; }
      if (p.paid.value() !== 'any') { filters.payment = p.paid.value(); }
      if (p.size && p.size.value()) { filters.job_min = parseFloat(p.size.value()); }
      if (Object.keys(filters).length) { spec.filters = filters; }
      self.work(show, function () { return send('run', { spec: JSON.stringify(spec) }); });
    } } }, Object.keys(p).map(function (k) { return p[k].node; }).concat([show]));
  };

  Card.prototype.build = function (v) {
    clear(this.root);
    if (v.ask) { this.root.appendChild(this.askForm(v)); }
    this.root.appendChild(this.buildForm(v));
    this.root.appendChild(this.answer);
    this.say('Totals only. A group of ' + fewer(v.min_customers) + ' customers never has a figure here.');
  };

  function init() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-zch-agg]'), function (n) {
      if (!n.__zcha) { n.__zcha = new Card(n); }
    });
  }

  document.addEventListener('zdz_widgets_rendered', init);
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
})();
