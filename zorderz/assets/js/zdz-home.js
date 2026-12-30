/*
 * ZDZHome: the top of the home screen for a business that chose what stands on it.
 *
 *   the question   "Who is this for?", once, on a site that has not begun (zdzData.home.ask)
 *   the day        the next visit, what needs doing, what is owed and what waits for a yes, "New estimate", and the first
 *                  steps (zdzData.home.day). Drawn with the page from zdzData.home.now, asked again (GET home/day) when an
 *                  app is closed or the person comes back to the page
 *   Add apps       the tile that ends the grid, and its sheet: which apps stand on home (ZDZHome.add())
 *
 * What is on it is the server's (ZDZ_Home_Start and the apps, on the filter zdz_home_day). Text from the server is written
 * as text, never as markup; its words are zdzData.home.text.
 */
(function () {
  'use strict';

  var d = document;
  var H = (window.zdzData && zdzData.home) || {};
  var T = H.text || {};
  var KEEP_MS = 60000;      // coming back within a minute does not ask again
  var asked = 0;            // the last time the day was asked for
  var turn = 0;             // an answer to an earlier ask is not drawn over a later one

  function ui() { return (window.ZDZ && ZDZ.ui) || null; }
  function el(tag, cls, text) {
    var n = d.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined && text !== null) { n.textContent = text; }
    return n;
  }
  function btn(label, kind, fn) {
    var b = el('button', 'zdz-btn zdz-btn--' + kind, label);
    b.type = 'button';
    if (fn) { b.addEventListener('click', function () { fn(b); }); }
    return b;
  }
  function icon(name) { var i = el('i'); i.setAttribute('data-lucide', name); i.setAttribute('aria-hidden', 'true'); return i; }
  function icons() { if (typeof window.refreshIcons === 'function') { window.refreshIcons(); } }
  function say(words) { if (typeof window.showToast === 'function') { window.showToast(words, 4000); } }
  function rest(path, body) {
    return ui().rest(H.url + path, body ? { method: 'POST', body: body } : {});
  }
  function has(id) { return (zdzData.apps || []).some(function (a) { return a.id === id; }); }
  function open(app, options) { if (app && typeof window.openApp === 'function') { window.openApp(app, options || undefined); } }
  function standalone() { return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) || window.navigator.standalone === true; }
  function onPhone() { return typeof window.zdzDeviceClass === 'function' ? window.zdzDeviceClass() === 'phone' : /iphone|android/i.test(navigator.userAgent); }

  /* ------------------------------------------------------------ where it stands */

  function host() {
    var have = d.getElementById('zdz-day');
    if (have) { return have; }
    var sv = d.getElementById('sv-dash'), top = d.getElementById('dash-top');
    if (!sv) { return null; }
    var box = el('section', 'zdz-day');
    box.id = 'zdz-day';
    if (top && top.nextSibling) { sv.insertBefore(box, top.nextSibling); } else { sv.appendChild(box); }
    return box;
  }

  /* ------------------------------------------------------------ the question */

  function drawAsk(box) {
    box.innerHTML = '';
    var card = el('div', 'zdz-day-card zdz-ask-who');
    card.appendChild(el('h3', '', T.askTitle));
    card.appendChild(el('p', 'zdz-day-sub', T.askLead));
    [['alone', T.alone, T.aloneSays], ['team', T.team, T.teamSays]].forEach(function (w) {
      var b = el('button', 'zdz-who');
      b.type = 'button';
      b.appendChild(el('span', 'zdz-who-name', w[1]));
      b.appendChild(el('span', 'zdz-day-sub', w[2]));
      b.addEventListener('click', function () {
        card.querySelectorAll('button').forEach(function (x) { x.disabled = true; });
        ui().busy(b, function () { return rest('/choice', { who: w[0] }); }).then(function () { window.location.reload(); }, function () {
          card.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
          say(T.failed);
        });
      });
      card.appendChild(b);
    });
    box.appendChild(card);
  }

  /* ------------------------------------------------------------ the day */

  function when(v) {
    if (v.started) { return T.now + ' · ' + T.started; }
    var day = v.near === 'today' ? T.today : (v.near === 'tomorrow' ? T.tomorrow : v.day);
    return T.next + ' ' + day + ', ' + v.time;
  }

  function visitCard(v, later) {
    var card = el('div', 'zdz-day-card zdz-day-visit');
    card.appendChild(el('div', 'zdz-day-when', when(v)));
    card.appendChild(el('h3', '', v.name || v.what));
    if (v.name && v.what) { card.appendChild(el('p', 'zdz-day-sub', v.what)); }
    if (v.address) { card.appendChild(el('p', 'zdz-day-sub', v.address)); }
    var row = el('div', 'zdz-day-acts');
    if (v.act && !v.started) {
      row.appendChild(btn(v.act.label, 'primary', function (b) {
        ui().busy(b, function () { return ui().ajax(v.act.action, v.act.data); }).then(function () { load(true); }, function (e) { say((e && e.message) || T.failed); });
      }));
    }
    row.appendChild(btn(T.open, v.act && !v.started ? 'secondary' : 'primary', function () { open(v.app, v.open); }));
    if (v.address && typeof window.zdzMapsUrl === 'function') {
      row.appendChild(link(T.directions, window.zdzMapsUrl(v.address, { directions: true }), true));
    }
    if (v.phone) { row.appendChild(link(T.call, 'tel:' + String(v.phone).replace(/[^\d+*#,;]/g, ''))); }
    card.appendChild(row);
    if (later > 0) { card.appendChild(el('p', 'zdz-day-sub zdz-day-later', String(T.later).replace('%d', later))); }
    return card;
  }
  function link(label, href, away) {
    var a = el('a', 'zdz-btn zdz-btn--secondary', label);
    a.href = href;
    if (away) { a.target = '_blank'; a.rel = 'noopener'; }
    return a;
  }

  function freeCard() {
    var card = el('div', 'zdz-day-card zdz-day-free');
    card.appendChild(el('h3', '', T.free));
    card.appendChild(el('p', 'zdz-day-sub', T.freeSays));
    return card;
  }

  function tile(t) {
    var K = ui(), b = el('button', 'zdz-day-tile'), n = Number(t.value) || 0;
    b.type = 'button';
    b.appendChild(el('span', 'zdz-day-num', t.money ? (K ? K.money(n) : n.toFixed(2)) : String(n)));
    b.appendChild(el('span', 'zdz-day-sub', t.label));
    b.addEventListener('click', function () { open(t.app, t.open); });
    return b;
  }

  function note(n) {
    var b = el('button', 'zdz-day-note');
    b.type = 'button';
    b.appendChild(el('span', '', n.text));
    b.appendChild(icon('chevron-right'));
    b.addEventListener('click', function () { open(n.app, n.open); });
    return b;
  }

  /* the first steps: the server's, and "on your phone", which only the phone knows */
  function hiddenKey() { return 'zdz_steps_off_' + (zdzData.userId || 0); }
  function steps(list) {
    try { if (localStorage.getItem(hiddenKey())) { return null; } } catch (e) { /* storage blocked */ }
    var all = (list || []).slice();
    if (!all.length) { return null; }
    if (onPhone()) { all.push({ key: 'phone', label: T.phone, done: standalone() }); }
    if (!all.some(function (s) { return !s.done; })) { return null; }
    var card = el('div', 'zdz-day-card zdz-day-steps'), top = el('div', 'zdz-day-steps-top'), ol = el('ul', '');
    top.appendChild(el('h3', '', T.steps));
    top.appendChild(btn(T.hide, 'quiet zdz-btn--sm', function () {
      try { localStorage.setItem(hiddenKey(), '1'); } catch (e) { /* only for now */ }
      if (card.parentNode) { card.parentNode.removeChild(card); }
    }));
    card.appendChild(top);
    all.forEach(function (s) {
      var li = el('li', s.done ? 'is-done' : ''), b = el(s.done ? 'span' : 'button', 'zdz-step');
      b.appendChild(icon(s.done ? 'circle-check' : 'circle'));
      b.appendChild(el('span', '', s.label));
      if (s.done) {
        b.appendChild(el('span', 'zdz-step-said', T.done));
      } else {
        b.type = 'button';
        b.appendChild(icon('chevron-right'));
        b.addEventListener('click', function () { step(s); });
      }
      li.appendChild(b);
      ol.appendChild(li);
    });
    card.appendChild(ol);
    return card;
  }
  function step(s) {
    if (s.key === 'clock' && window.ZDZClock && window.ZDZClock.ask()) { return; }
    if (s.key === 'phone') { var how = d.getElementById('zdz-install-how'); if (how) { how.click(); } return; }
    if (s.settings) {
      if (typeof window.switchView === 'function') { window.switchView('sv-settings'); }
      var at = d.getElementById(s.settings);
      if (at) { setTimeout(function () { at.scrollIntoView({ block: 'start' }); }, 60); }
      return;
    }
    if (s.app) { open(s.app, s.open); return; }
    if (s.url) { window.location.href = s.url; }
  }

  function draw(day) {
    var box = host();
    if (!box || !day) { return; }
    box.innerHTML = '';
    var first = steps(day.steps);
    if (day.visit) { box.appendChild(visitCard(day.visit, day.later)); } else if (!first) { box.appendChild(freeCard()); }
    (day.notes || []).forEach(function (n) { box.appendChild(note(n)); });
    if ((day.tiles || []).length) {
      var row = el('div', 'zdz-day-tiles');
      day.tiles.forEach(function (t) { row.appendChild(tile(t)); });
      box.appendChild(row);
    }
    if (has('estimate-creator')) {
      box.appendChild(btn(T.newOne, 'primary zdz-btn--block zdz-day-new', function () { open('estimate-creator', { tab: 'new' }); }));
    }
    if (first) { box.appendChild(first); }
    icons();
  }

  function load(now) {
    if (!H.day || !ui() || (!now && Date.now() - asked < KEEP_MS)) { return; }
    asked = Date.now();
    var mine = ++turn;
    rest('/day').then(function (day) { if (mine === turn) { draw(day); } }, function () { /* the last one stays */ });
  }

  /* ------------------------------------------------------------ Add apps */

  function addTile() {
    if (!H.may) { return ''; }
    return '<button class="app-ic zdz-add-apps" onclick="ZDZHome.add()"><div class="ic"><i data-lucide="plus"></i></div><span class="nm">' + T.add.replace(/[&<>"]/g, '') + '</span></button>';
  }

  function appRow(a, app) {
    var l = el('label', 'zdz-app-row'), box = el('input'), words = el('span', 'zdz-app-words'), plate = el('span', 'zdz-app-plate');
    box.type = 'checkbox';
    box.checked = !!a.on;
    box.value = a.id;
    box.setAttribute('role', 'switch');
    plate.style.background = app.cc || '';
    plate.style.color = app.ink || '#fff';
    plate.appendChild(icon(app.icon || 'square'));
    words.appendChild(el('span', 'zdz-app-name', typeof window.zdzNameText === 'function' ? window.zdzNameText(app.nm) : app.nm));
    words.appendChild(el('span', 'zdz-day-sub', a.needs ? String(T.needs).replace('%s', a.needs) + '.' : (app.desc || '')));
    l.appendChild(plate);
    l.appendChild(words);
    l.appendChild(box);
    return l;
  }

  function add() {
    if (!H.may || !ui()) { return; }
    var byId = {}, body = el('div', 'zdz-add-body');
    (zdzData.apps || []).forEach(function (a) { byId[a.id] = a; });
    body.appendChild(el('p', 'zdz-day-sub', T.addLead));
    var group = function (title, rows) {
      if (!rows.length) { return; }
      body.appendChild(el('h3', 'zdz-add-title', title));
      rows.forEach(function (a) { body.appendChild(appRow(a, byId[a.id])); });
    };
    var list = (H.list || []).filter(function (a) { return byId[a.id]; });
    group(T.ready, list.filter(function (a) { return !a.team && !a.needs; }).sort(function (a, b) { return (a.start || 99) - (b.start || 99); }));
    group(T.connect, list.filter(function (a) { return !a.team && a.needs; }));
    group(T.forTeam, list.filter(function (a) { return a.team; }));
    var day = el('label', 'zdz-app-row zdz-app-row--day'), dayBox = el('input'), dayWords = el('span', 'zdz-app-words');
    dayBox.type = 'checkbox';
    dayBox.checked = !!H.day;
    dayBox.setAttribute('role', 'switch');
    dayWords.appendChild(el('span', 'zdz-app-name', T.dayTop));
    dayWords.appendChild(el('span', 'zdz-day-sub', T.dayTopSays));
    day.appendChild(dayWords);
    day.appendChild(dayBox);
    body.insertBefore(day, body.children[1] || null);
    if (H.alone) {   // the question is asked once; this is the way back from "Just me"
      var hired = btn(T.hired, 'secondary', function (b) {
        ui().busy(b, function () { return rest('/choice', { who: 'team' }); }).then(function () { say(T.saved); window.location.reload(); }, function () { say(T.failed); });
      });
      hired.classList.add('zdz-add-hired');
      body.appendChild(hired);
      body.appendChild(el('p', 'zdz-day-sub', T.hiredSays));
    }

    var save = function (apps) {
      return rest('/apps', { apps: apps, day: dayBox.checked }).then(function () { say(T.saved); window.location.reload(); return false; }, function (e) { throw new Error((e && e.message) || T.failed); });
    };
    ui().sheet({
      title: T.addTitle,
      body: body,
      actions: [
        { label: T.every, kind: 'secondary', onClick: function () { return save('all'); } },
        { label: T.save, kind: 'primary', onClick: function () {
          var on = Array.prototype.filter.call(body.querySelectorAll('.zdz-app-row:not(.zdz-app-row--day) input'), function (x) { return x.checked; }).map(function (x) { return x.value; });
          if (!on.length) { throw new Error(T.one); }
          // the apps that were there keep their places; the new ones follow
          var was = (H.apps || []).filter(function (id) { return on.indexOf(id) !== -1; });
          return save(was.concat(on.filter(function (id) { return was.indexOf(id) === -1; })));
        } }
      ]
    });
    icons();
  }

  /* ------------------------------------------------------------ start */

  window.ZDZHome = { add: add, addTile: addTile, load: load, _: { draw: draw, when: when } };

  d.addEventListener('DOMContentLoaded', function () {
    var box = (H.ask || H.day) ? host() : null;
    if (!box) { return; }
    if (H.ask) { drawAsk(box); return; }
    draw(H.now);
    asked = Date.now();
    d.addEventListener('zdz_app_blur', function () { setTimeout(function () { load(true); }, 300); });
    d.addEventListener('visibilitychange', function () { if (!d.hidden) { load(false); } });
  });
})();
