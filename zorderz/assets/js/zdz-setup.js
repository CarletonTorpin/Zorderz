/*
 * ZDZSetup: what a business tells Zorderz about itself, on the front (ZDZ_Setup).
 *
 *   ZDZSetup.open(steps)      "Fill it all in": the list of parts, and each part as one short screen. Save goes to the next
 *                             that is not done, Skip goes past it. Every part is saved by itself, so leaving loses nothing.
 *   ZDZSetup.screen(key)      one part alone; a promise of true (saved) or false (not now)
 *   ZDZSetup.need('name')     before something goes to a customer: asks what the business is called, once. The promise always
 *                             ends, saved or not: nothing is held up by it.
 *   ZDZSetup.keep(rows, usual) remembers prices that were typed on an estimate: [{ name, price }]; usual: those of the list that
 *                             cost something else from now on: [{ id, price }]
 *   ZDZSetup.after(host, way) one small question once something went well (an estimate is on its way): the logo, the address, how
 *                             they are paid, or a way to pay that was just used. One a day at the most; "Not now" rests it.
 *   ZDZSetup.tax(name, pct)   the first tax this business charges
 *   ZDZSetup.may()            may this person?
 *   ZDZSetup.left()           how many of the things that stand on the paper are still empty
 *
 * All words are the server's (zdzData.setup.text), and all of it is written as text, never as markup.
 */
(function () {
  'use strict';

  var d = document, w = window;
  var S = (w.zdzData && w.zdzData.setup) || null;
  var T = (S && S.text) || {};
  var ASKED = 'zdz_setup_asked_';   // said "not now" to a question, on this device
  var AGAIN = 'zdz_setup_again';    // the page starts again in the middle (a new password)

  function ui() { return (w.ZDZ && w.ZDZ.ui) || null; }
  function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined && text !== null) { n.textContent = text; } return n; }
  function icon(name) { var i = el('i'); i.setAttribute('data-lucide', name); i.setAttribute('aria-hidden', 'true'); return i; }
  function icons() { if (typeof w.refreshIcons === 'function') { w.refreshIcons(); } }
  function say(words) { if (typeof w.showToast === 'function') { w.showToast(words, 3500); } }
  function fill(s) { var a = Array.prototype.slice.call(arguments, 1), n = 0; return String(s || '').replace(/%(?:(\d)\$)?[sd]/g, function (m, at) { return String(a[at ? at - 1 : n++]); }); }
  function rest(path, body) { return ui().rest(S.url + path, body ? { method: 'POST', body: body } : {}); }
  function button(label, kind, fn) { var b = el('button', 'zdz-btn zdz-btn--' + kind, label); b.type = 'button'; b.addEventListener('click', function () { fn(b); }); return b; }
  function mark(key, on) { try { if (on) { w.localStorage.setItem(key, '1'); } return !!w.localStorage.getItem(key); } catch (e) { return !!on; } }
  function money(n) { var K = ui(); return K && K.money ? K.money(n) : String(n); }

  /** A field with its label above it. */
  function field(o) {
    var l = el('label', 'zdz-set-field' + (o.half ? ' is-half' : '')), head = el('span', 'zdz-set-label', o.label), x = el('input', 'zdz-set-input');
    if (o.maybe) { head.appendChild(el('span', 'zdz-set-maybe', ' (' + T.optional + ')')); }
    x.type = o.type || 'text';
    x.value = o.value || '';
    if (o.like) { x.placeholder = o.like; }
    if (o.auto) { x.autocomplete = o.auto; }
    if (o.mode) { x.inputMode = o.mode; }
    x.maxLength = o.max || 200;
    x.name = o.name || '';
    l.appendChild(head);
    l.appendChild(x);
    return { node: l, input: x };
  }

  /* ------------------------------------------------------------ the screens: { title, says, draw(body, data, h), save() } */

  var SCREENS = {
    business: function (brief) {
      var f = {};
      return {
        title: T.whoTitle, says: T.whoSays,
        draw: function (body, data) {
          var b = data.business || {};
          f.name = field({ label: T.name, value: b.name, like: T.nameLike, auto: 'organization', name: 'name', max: 120 });
          f.phone = field({ label: T.phone, value: b.phone, type: 'tel', mode: 'tel', auto: 'tel', name: 'phone', max: 40 });
          f.email = field({ label: T.email, value: b.email, type: 'email', mode: 'email', auto: 'email', name: 'email', maybe: true });
          f.me = field({ label: T.me, value: b.me, like: T.meLike, auto: 'given-name', name: 'me', max: 60, maybe: true });
          (brief ? [f.name, f.phone, f.me] : [f.name, f.phone, f.email, f.me]).forEach(function (x) { body.appendChild(x.node); });
        },
        save: function () { var v = { name: f.name.input.value, phone: f.phone.input.value, me: f.me.input.value }; if (!brief) { v.email = f.email.input.value; } return rest('/business', v); }
      };
    },
    address: function () {
      var f = {};
      return {
        title: null, says: T.addressSays,
        draw: function (body, data) {
          var a = data.address || {}, L = data.labels || {}, grid = el('div', 'zdz-set-grid');
          f.street = field({ label: T.street, value: a.street, auto: 'address-line1', name: 'street' });
          f.locality = field({ label: T.city, value: a.locality, auto: 'address-level2', name: 'locality' });
          f.region = field({ label: L.region, value: a.region, auto: 'address-level1', name: 'region', half: true });
          f.postal = field({ label: L.postal, value: a.postal, auto: 'postal-code', name: 'postal', half: true });
          f.country = field({ label: T.country, value: a.country, auto: 'country-name', name: 'country', maybe: true });
          Object.keys(f).forEach(function (k) { grid.appendChild(f[k].node); });
          body.appendChild(grid);
        },
        save: function () { var v = {}; Object.keys(f).forEach(function (k) { v[k] = f[k].input.value; }); return rest('/address', v); }
      };
    },
    logo: function () {
      var file = null, had = false;
      return {
        title: null, says: T.logoSays,
        draw: function (body, data, h) {
          var pic = el('div', 'zdz-set-logo'), img = el('img'), pick = el('label', 'zdz-btn zdz-btn--secondary zdz-set-pick', data.logo ? T.logoOther : T.logoPick), x = el('input');
          had = !!data.logo;
          img.alt = '';
          pic.hidden = !had;
          if (had) { img.src = data.logo; }
          x.type = 'file';
          x.accept = 'image/png,image/jpeg,image/webp';
          x.className = 'zdz-set-file';
          x.addEventListener('change', function () {
            file = (x.files && x.files[0]) || null;
            if (!file) { return; }
            if (img.src && img.src.indexOf('blob:') === 0) { URL.revokeObjectURL(img.src); }
            img.src = URL.createObjectURL(file);
            pic.hidden = false;
            pick.firstChild.nodeValue = T.logoOther;
            h.status('', '');
          });
          pic.appendChild(img);
          pick.appendChild(x);
          body.appendChild(pic);
          body.appendChild(pick);
        },
        save: function () {
          if (!file) { if (had) { return Promise.resolve(null); } return Promise.reject(new Error(T.logoFirst)); }
          return smaller(file).then(function (blob) { var f = new FormData(); f.append('logo', blob, 'logo'); return ui().rest(S.url + '/logo', { method: 'POST', body: f }); });
        }
      };
    },
    prices: function () {
      var f = {}, list = null, now = null, row = null, form = null, h = null;
      function draw(prices) {
        list.innerHTML = '';
        if (!prices.length) { list.appendChild(el('p', 'zdz-day-sub', T.none)); }
        prices.forEach(function (p) {
          var b = el(p.plain ? 'button' : 'div', 'zdz-set-price');
          b.appendChild(el('span', 'zdz-set-price-name', p.name));
          b.appendChild(el('span', 'zdz-set-price-of', p.price !== null ? money(p.price) : (p.plain ? T.unpriced : T.worked)));
          if (p.plain) {
            b.type = 'button';
            b.setAttribute('aria-label', fill(T.edit, p.name) + ', ' + (p.price !== null ? money(p.price) : T.unpriced));
            b.addEventListener('click', function () { edit(p); });
          }
          list.appendChild(b);
        });
      }
      function edit(p) {
        now = p;
        f.name.input.value = p ? p.name : '';
        f.price.input.value = p && p.price !== null ? typed(p.price) : '';
        row.innerHTML = '';
        row.appendChild(button(p ? T.change : T.add, 'secondary', function (b) { put(b); }));
        if (p) {
          var sure = false;
          row.appendChild(button(T.remove, 'quiet', function (b) {
            if (!sure) { sure = true; b.textContent = T.removeSure; return; }   // asked once: there is no way back from it
            work(b, rest('/price/remove', { id: p.id })).catch(function () { /* said */ });
          }));
          row.appendChild(button(T.cancel, 'quiet', function () { edit(null); }));
          form.scrollIntoView({ block: 'nearest' });
          f.price.input.focus();
        }
        h.typed();
      }
      function work(b, sent) {
        h.status('', '');
        return ui().busy(b, function () { return sent; }).then(function (r) { edit(null); draw(r.prices || []); h.took(r); if (b) { f.name.input.focus(); } return r; }, function (e) { h.status((e && e.message) || T.failed, 'error'); throw e; });
      }
      function put(b) { return work(b, rest('/price', { id: now ? now.id : '', name: f.name.input.value, price: f.price.input.value })).catch(function () { /* said */ }); }
      return {
        title: null, says: T.pricesSays,
        draw: function (body, data, api) {
          h = api;
          form = el('form', 'zdz-set-add');
          f.name = field({ label: T.what, like: T.whatLike, name: 'what', max: 120 });
          f.price = field({ label: T.price, like: typed(150), mode: 'decimal', name: 'price', max: 14 });
          row = el('div', 'zdz-set-row');
          var go = el('button', 'zdz-set-enter'); go.type = 'submit'; go.tabIndex = -1; go.setAttribute('aria-hidden', 'true');
          [f.name.node, f.price.node, row, go].forEach(function (x) { form.appendChild(x); });
          form.addEventListener('submit', function (e) { e.preventDefault(); e.stopPropagation(); put(row.querySelector('button')); });
          list = el('div', 'zdz-set-list');
          list.setAttribute('aria-live', 'polite');
          body.appendChild(form);
          body.appendChild(list);
          edit(null);
          draw(data.prices || []);
        },
        // Each price is saved as it is added; one that still stands in the boxes goes with "Save".
        save: function () {
          if (!f.name.input.value.trim() && !f.price.input.value.trim()) { return Promise.resolve(null); }
          return rest('/price', { id: now ? now.id : '', name: f.name.input.value, price: f.price.input.value });
        }
      };
    },
    pay: function () {
      var boxes = [], other = null, due = null;
      return {
        title: null, says: T.paySays,
        draw: function (body, data) {
          var on = data.pay || [], known = T.ways || [], set = el('div', 'zdz-set-ways');
          known.concat(on.filter(function (x) { return known.indexOf(x) === -1; })).forEach(function (way) {
            var l = el('label', 'zdz-set-way'), x = el('input');
            x.type = 'checkbox';
            x.value = way;
            x.checked = on.indexOf(way) !== -1;
            l.appendChild(x);
            l.appendChild(el('span', '', way));
            set.appendChild(l);
            boxes.push(x);
          });
          other = field({ label: T.payOther, like: T.payLike, name: 'other', max: 40, maybe: true });
          body.appendChild(set);
          body.appendChild(other.node);
          if (typeof data.due === 'number') {
            var when = el('label', 'zdz-set-field'), all = [0, 7, 14, 30];
            if (all.indexOf(data.due) === -1) { all.push(data.due); all.sort(function (a, b) { return a - b; }); }
            due = el('select', 'zdz-set-input');
            all.forEach(function (n) { var o = el('option', '', n ? fill(n === 1 ? T.dueIn1 : T.dueIn, n) : T.dueNow); o.value = String(n); o.selected = n === data.due; due.appendChild(o); });
            when.appendChild(el('span', 'zdz-set-label', T.due));
            when.appendChild(due);
            body.appendChild(when);
          }
        },
        save: function () {
          var send = { ways: boxes.filter(function (x) { return x.checked; }).map(function (x) { return x.value; }).concat(other.input.value.split(',')) };
          if (due) { send.due = parseInt(due.value, 10); }
          return rest('/pay', send);
        }
      };
    },
    clock: function () {
      var sel = null;
      return {
        title: null, says: T.clockSays,
        draw: function (body, data) {
          var l = el('label', 'zdz-set-field'), mine = data.zone || zone(), all = zones();
          sel = el('select', 'zdz-set-input');
          if (mine && all.indexOf(mine) === -1) { all.unshift(mine); }
          all.forEach(function (z) { var o = el('option', '', z.replace(/_/g, ' ').replace(/\//g, ', ')); o.value = z; o.selected = z === mine; sel.appendChild(o); });
          l.appendChild(el('span', 'zdz-set-label', T.zone));
          l.appendChild(sel);
          body.appendChild(l);
          if (data.zone) { body.appendChild(el('p', 'zdz-day-sub', T.clockMoves)); }   // a visit is kept as a moment: another clock shows it at another hour
        },
        save: function () { return rest('/clock', { zone: sel.value }); }
      };
    }
  };

  function typed(n) { var K = ui(), s = String(Math.round(n * 100) % 100 ? n.toFixed(2) : n); return K && K.typedNumber ? K.typedNumber(s) : s; }
  function zone() { try { return String(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { return ''; } }
  function zones() {
    var own = [];
    try { own = Intl.supportedValuesOf('timeZone').slice(); } catch (e) { own = ['America/New_York', 'America/Chicago', 'America/Denver', 'America/Phoenix', 'America/Los_Angeles', 'America/Anchorage', 'Pacific/Honolulu', 'America/Toronto', 'Europe/London', 'Europe/Berlin', 'Australia/Sydney', 'Pacific/Auckland']; }
    return own.concat(own.indexOf('UTC') === -1 ? ['UTC'] : []);
  }

  /** A picture from a phone has several megabytes: a logo needs no more than 1,200 dots. A WebP becomes a PNG, which the PDF can hold. */
  function smaller(file) {
    return new Promise(function (done) {
      if ((file.size < 600000 && file.type !== 'image/webp') || !w.URL || !d.createElement('canvas').getContext) { done(file); return; }
      var img = new Image(), at = URL.createObjectURL(file);
      img.onload = function () {
        var k = Math.min(1, 1200 / Math.max(img.naturalWidth, img.naturalHeight)), c = d.createElement('canvas');
        c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
        try { c.getContext('2d').drawImage(img, 0, 0, c.width, c.height); c.toBlob(function (b) { URL.revokeObjectURL(at); done(b || file); }, file.type === 'image/jpeg' ? 'image/jpeg' : 'image/png', 0.9); } catch (e) { done(file); }
      };
      img.onerror = function () { URL.revokeObjectURL(at); done(file); };
      img.src = at;
    });
  }

  /* ------------------------------------------------------------ the sheet */

  /** Can this step be filled in here? The others lead elsewhere (a step an add-on brought along). */
  function mine(s) { return !!SCREENS[s.screen]; }

  /** One sheet for everything. alone: only that part, and it closes when that is done. */
  function sheet(o) {
    var K = ui(), body = el('div', 'zdz-set'), cur = null, at = -1, walk = false, warned = false, steps = (o.steps || []).slice(), data = null, saved = false, changed = false, api, more, main, title;
    var h = {
      status: function (t, k) { api.status(t, k); },
      typed: function () { api.saved(); },
      took: function (r) { took(r); changed = true; }
    };
    api = K.sheet({
      title: o.alone ? T.whoTitle : T.all,
      body: body,
      above: o.above || null,
      actions: [{ label: T.skip, kind: 'secondary', onClick: function () { return past(); } }, { label: T.save, kind: 'primary', onClick: function () { return on(); } }],
      onClose: function () { if (changed && o.changed) { o.changed(steps); } if (o.closed) { o.closed(saved); } }
    });
    var foot = api.el.querySelectorAll('.zdz-sheet-actions .zdz-btn');
    more = foot[0]; main = foot[1];
    title = api.el.querySelector('.zdz-sheet-title');

    /* The button at the bottom right carries the business's own letters from here on, and its logo once there is one. */
    function corner(r) {
      var b = d.getElementById('bnav-logo'), img, now, own;
      if (!b) { return; }
      img = b.querySelector('img'); own = b.querySelector('.bnav-logo-text');
      if (r.logo && b.classList.contains('is-one')) {
        if (!img) {
          img = el('img'); img.id = 'bnav-logo-img'; img.alt = '';
          now = b.querySelector('.bnav-logo-text,svg,i');
          if (now) { b.replaceChild(img, now); } else { b.insertBefore(img, b.firstChild); }
        }
        img.src = r.logo;
      } else if (r.initials && r.named !== false && !img) {
        now = own ? null : b.querySelector('svg,i');
        if (now) { own = el('span', 'bnav-logo-text'); b.replaceChild(own, now); }
        if (own) { own.textContent = r.initials; }
      }
    }
    function took(r) {
      if (!r) { return; }
      if (r.steps) { r.steps.forEach(function (n) { steps.forEach(function (s) { if (s.key === n.key) { s.done = n.done; s.says = n.says; } }); }); }
      if (r.named !== undefined) { S.named = r.named; }
      if (w.zdzCallMe && (r.me || r.called)) { w.zdzCallMe(r.me, r.called); }
      (r.steps || []).forEach(function (p) { if (p.key === 'pay' && p.done) { S.pays = true; } });
      if (r.left !== undefined) { S.left = r.left; }
      if (r.empty) { S.empty = r.empty; }
      corner(r);
      data = null;   // what a screen shows is asked for again
    }
    function get() { return data ? Promise.resolve(data) : rest('').then(function (r) { data = r; return r; }); }
    function clear() { body.innerHTML = ''; api.status('', ''); api.body.scrollTop = 0; }

    /** Is there a screen left to go through? */
    function todo() { return steps.some(function (s) { return !s.done && mine(s); }); }

    function list() {
      var done = steps.filter(function (s) { return s.done; }).length;
      cur = null; at = -1;
      clear();
      title.textContent = T.all;
      body.appendChild(el('p', 'zdz-day-sub', done === steps.length ? T.ready : T.allSays));
      var bar = el('div', 'zdz-set-bar'), in_ = el('span');
      in_.style.width = Math.round(100 * done / Math.max(1, steps.length)) + '%';
      bar.appendChild(in_);
      body.appendChild(bar);
      body.appendChild(el('p', 'zdz-set-count', fill(T.progress, done, steps.length)));
      var ul = el('ul', 'zdz-set-steps');
      steps.forEach(function (s, i) {
        var li = el('li', s.done ? 'is-done' : ''), b = el('button', 'zdz-step'), words = el('span', '');
        b.type = 'button';
        b.appendChild(icon(s.done ? 'circle-check' : 'circle'));
        words.appendChild(el('span', '', s.label));
        if (s.says) { words.appendChild(el('span', 'zdz-set-said', s.says)); }
        b.appendChild(words);
        b.appendChild(icon('chevron-right'));
        b.addEventListener('click', function () { walk = false; show(i); });
        li.appendChild(b);
        ul.appendChild(li);
      });
      body.appendChild(ul);
      if (o.hide) {
        var off = el('div', 'zdz-set-off');
        off.appendChild(button(T.hide, 'quiet', function () { o.hide(); api.close('hidden'); }));
        off.appendChild(el('p', 'zdz-day-sub', T.hideSays));
        body.appendChild(off);
      }
      more.textContent = T.close;
      main.textContent = todo() ? T.go : T.done;
      icons();
    }

    function show(i) {
      var s = steps[i];
      at = i;
      if (!mine(s)) { api.close('elsewhere'); if (o.other) { o.other(s); } return; }
      cur = SCREENS[s.screen](o.alone);
      warned = false;
      clear();
      title.textContent = cur.title || s.label;
      if (o.why || cur.says) { body.appendChild(el('p', 'zdz-day-sub zdz-set-lead', o.why || cur.says)); }
      more.textContent = o.alone ? T.later : (walk ? T.skip : T.back);
      main.textContent = T.save;
      var wait = el('p', 'zdz-day-sub', T.loading), here = cur;
      body.appendChild(wait);
      return get().then(function (r) {
        if (cur !== here) { return; }
        body.removeChild(wait);
        here.draw(body, r, h);
        here.ready = true;
        api.saved();
        icons();
      }, function () { if (cur === here) { wait.textContent = T.failed; } });
    }

    /** The next one that is not done, after this one; then the list. Whoever picked one from the list goes back to it. */
    function next() {
      if (!walk) { list(); return; }
      for (var n = 1; n <= steps.length; n++) {
        var i = at + n;
        if (i < steps.length && !steps[i].done && mine(steps[i])) { show(i); return; }   // what leads out of this sheet stands on the list
      }
      list();
    }
    function past() {
      if (o.alone || !cur) { return true; }
      if (!warned && api.typed && api.typed()) { warned = true; api.status(T.unsaved, 'error'); return false; }
      api.saved();
      next();
      return false;
    }
    function on() {
      if (!cur) {
        if (!todo()) { return true; }
        at = -1;
        walk = true;
        next();
        return false;
      }
      warned = false;
      if (!cur.ready) { show(at); return false; }   // it never came: ask for it once more
      return cur.save().then(function (r) {
        took(r);
        api.saved();
        saved = changed = true;
        if (o.alone) { say(T.saved); return true; }
        next();
        return false;
      }, function (e) {
        var at_ = e && e.body && e.body.data && e.body.data.field, bad = at_ && body.querySelector('[name="' + at_ + '"]');
        if (bad) { bad.focus(); }
        throw new Error((e && e.message) || T.failed);
      });
    }
    api.el.addEventListener('keydown', function (e) {   // Enter in a field is "Save", as in any form
      if (e.key === 'Enter' && e.target.tagName === 'INPUT' && e.target.type !== 'checkbox' && e.target.type !== 'file' && !(e.target.form)) { e.preventDefault(); main.click(); }
    });

    if (o.alone) { show(0); } else { list(); }
    return api;
  }

  /* ------------------------------------------------------------ for the others */

  function may() { return !!(S && ui()); }

  var opening = false;   // pressed twice while the first one is on its way
  function open(steps, more) {
    if (!may() || opening) { return; }
    var go = function (all) { opening = false; sheet(Object.assign({ steps: all }, more || {})); };
    if (steps && steps.length) { go(steps.map(function (s) { return Object.assign({}, s); })); return; }
    opening = true;
    rest('').then(function (r) { go(r.steps.map(function (s) { return Object.assign({ screen: s.key }, s); })); }, function () { opening = false; say(T.failed); });
  }

  /* why: the reason as it is where somebody stands ("So the text to Riley says who is coming."), in place of the screen's own. */
  function screen(key, above, why) {
    return new Promise(function (done) {
      if (!may() || !SCREENS[key]) { done(false); return; }
      sheet({ alone: true, steps: [{ key: key, screen: key, label: (S.parts || {})[key] || '', done: false }], closed: done, above: above, why: why });
    });
  }

  /** What a paper needs before it goes to a customer ('name': what the business is called; 'pay': how they pay it). Asked once, and nothing waits for the answer. */
  function need(what, above, why) {
    if (!may() || (what === 'name' ? S.named : what !== 'pay' || S.pays) || mark(ASKED + what)) { return Promise.resolve(false); }
    return screen(what === 'pay' ? 'pay' : 'business', above, why).then(function (saved) { if (!saved) { mark(ASKED + what, true); } return saved; });
  }

  function keep(rows, usual) {
    rows = rows || [];
    usual = usual || [];
    if (!may() || !(rows.length + usual.length)) { return Promise.resolve(0); }
    return rest('/prices', usual.length ? { list: rows, usual: usual } : { list: rows }).then(function (r) { if (r.kept) { say(fill(T.kept, r.kept)); } return r.kept || 0; }, function () { return 0; });
  }

  /* One small question after something went well. What was asked when is kept on this device. */
  var AFTER = 'zdz_setup_after', REST_D = 14;
  function notes(set) {
    try { if (set) { w.localStorage.setItem(AFTER, JSON.stringify(set)); } return JSON.parse(w.localStorage.getItem(AFTER) || '{}') || {}; } catch (e) { return set || { day: today() }; }   // storage refused: nothing is asked twice, so nothing is asked
  }
  function today() { var t = new Date(); return t.getFullYear() + '-' + (t.getMonth() + 1) + '-' + t.getDate(); }
  function after(host, way) {
    if (!may() || !host) { return false; }
    var n = notes(), off = n.off || {}, now = Date.now(), rests = function (k) { return off[k] && now - off[k] < REST_D * 86400000; };
    var ask = null;
    if (way && !rests('way:' + way)) {
      ask = { key: 'way:' + way, says: fill(T.afterWay, way), go: T.afterWayGo, run: function () { return rest('/pay/add', { way: way }).then(function (r) { S.pays = true; S.left = r.left; S.empty = r.empty; say(T.saved); return true; }); } };
    } else if (n.day !== today()) {
      (S.empty || []).some(function (k) {
        var words = { logo: [T.afterLogo, T.afterLogoGo], address: [T.afterAddress, T.afterAddressGo], pay: [T.afterPay, T.afterPayGo] }[k];
        if (!words || rests(k)) { return false; }
        ask = { key: k, says: words[0], go: words[1], run: function () { return screen(k, host.closest ? host.closest('.zest-sheet-wrap') : null); } };
        return true;
      });
    }
    if (!ask) { return false; }
    n.day = today();
    notes(n);
    var box = el('div', 'zdz-set-after'), row = el('div', 'zdz-set-after-row');
    var gone = function (rest_) { if (rest_) { var m = notes(); m.off = m.off || {}; m.off[ask.key] = Date.now(); notes(m); } if (box.parentNode) { box.parentNode.removeChild(box); } };
    box.appendChild(el('p', 'zdz-set-after-q', ask.says));
    row.appendChild(button(ask.go, 'secondary', function (b) { ui().busy(b, ask.run).then(function (done) { gone(!done); }, function (e) { say((e && e.message) || T.failed); }); }));
    row.appendChild(button(T.later, 'quiet', function () { gone(true); }));
    box.appendChild(row);
    host.appendChild(box);
    return true;
  }

  function tax(name, percent) { return may() ? rest('/tax', { name: name, percent: percent }) : Promise.reject(new Error(T.failed)); }

  w.ZDZSetup = { after: after, tax: tax, left: function () { return may() ? (S.left || 0) : 0; }, open: open, screen: screen, need: need, keep: keep, may: may, text: T, again: function () { try { w.sessionStorage.setItem(AGAIN, '1'); } catch (e) { /* it is found under Settings */ } }, _: { smaller: smaller, zones: zones } };

  d.addEventListener('DOMContentLoaded', function () {
    try { if (may() && w.sessionStorage.getItem(AGAIN)) { w.sessionStorage.removeItem(AGAIN); setTimeout(function () { w.ZDZHome && w.ZDZHome.setup ? w.ZDZHome.setup() : open(); }, 400); } } catch (e) { /* storage blocked */ }
  });
})();
