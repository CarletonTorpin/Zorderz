/*
 * ZDZHome: the top of the home screen for a business that chose what stands on it.
 *
 *   the question   "Who is this for?", once, on a site that has not begun (zdzData.home.ask)
 *   the day        the next visit, what needs doing, what is owed and what waits for a yes, "New estimate", and one line
 *                  about the setup (zdzData.home.day; ZDZHome.setup() opens it, zdz-setup.js). Drawn with the page from zdzData.home.now, asked again (GET home/day) when an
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

  function zone() { try { return String(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { return ''; } }

  function drawAsk(box) {
    box.innerHTML = '';
    d.body.classList.add('zdz-asks');   // one question, and nothing to choose from under it: the answer decides what is there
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
        ui().busy(b, function () { return rest('/choice', { who: w[0], zone: zone() }); }).then(function () { window.location.reload(); }, function () {
          card.querySelectorAll('button').forEach(function (x) { x.disabled = false; });
          d.body.classList.remove('zdz-asks');   // it does not get through: the apps are there all the same
          say(T.failed);
        });
      });
      card.appendChild(b);
    });
    box.appendChild(card);
    var mine = window.zdzData && zdzData.mine;   // tried somewhere else before: the file they took along answers all of it
    if (mine && window.ZDZMine) {
      var file = btn(mine.text.bringAsk, 'quiet', function () { window.ZDZMine.bring(); });
      file.classList.add('zdz-ask-file');
      box.appendChild(file);
    }
  }

  /* ------------------------------------------------------------ the day */

  function when(v) {
    if (v.started) { return T.now + ' · ' + T.started; }
    var day = v.near === 'today' ? T.today : (v.near === 'tomorrow' ? T.tomorrow : v.day);
    return T.next + ' ' + day + ', ' + v.time;
  }

  function visitCard(v, later, after) {
    var card = el('div', 'zdz-day-card zdz-day-visit');
    card.appendChild(el('div', 'zdz-day-when', when(v)));
    card.appendChild(el('h3', '', v.name || v.what));
    if (v.name && v.what) { card.appendChild(el('p', 'zdz-day-sub', v.what)); }
    if (v.address) { card.appendChild(el('p', 'zdz-day-sub', v.address)); }
    var row = el('div', 'zdz-day-acts');
    var act = v.act && !v.started && !(H.alone && v.near !== 'today') ? v.act : null;   // nobody starts Monday's work from here on a Friday: that is one press further, on the job
    if (act) {
      row.appendChild(btn(act.label, 'primary', function (b) {
        ui().busy(b, function () { return ui().ajax(act.action, act.data); })
          .then(function () { load(true); if (act.did) { d.dispatchEvent(new CustomEvent(act.did, { detail: { job: v.job } })); } }, function (e) { say((e && e.message) || T.failed); });
      }));
    }
    var then = v.started && v.then && v.then.label ? v.then : null;   // it is going on: what comes next is to finish it
    if (then) { row.appendChild(btn(then.label, 'primary', function () { open(v.app, then.open); })); }
    row.appendChild(btn(T.open, then || act ? 'secondary' : 'primary', function () { open(v.app, v.open); }));
    if (v.address && typeof window.zdzMapsUrl === 'function') {
      row.appendChild(link(T.directions, window.zdzMapsUrl(v.address, { directions: true }), true));
    }
    if (v.phone) { row.appendChild(link(T.call, 'tel:' + String(v.phone).replace(/[^\d+*#,;]/g, ''))); }
    card.appendChild(row);
    (after || []).forEach(function (n) {   // what follows, in a line each
      var b = el('button', 'zdz-day-after');
      b.type = 'button';
      b.appendChild(el('span', 'zdz-day-sub', (n.near === 'today' ? '' : n.day + ', ') + n.time));
      b.appendChild(el('span', '', n.name));
      b.addEventListener('click', function () { open(n.app, n.open); });
      card.appendChild(b);
    });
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
    b.addEventListener('click', function () {
      if (n.event) { d.dispatchEvent(new CustomEvent(n.event, { detail: n.open || {} })); return; }   // the app answers right here, over home
      open(n.app, n.open);
    });
    return b;
  }

  /*
   * The setup: never in the way. On a site without an estimate one card says that somebody can start; after that it is one
   * line, until everything is filled in or somebody takes it off. What a step is and where it leads: ZDZ_Home_Start.
   */
  function S() { return (window.ZDZSetup && ZDZSetup.may()) ? ZDZSetup.text : null; }
  function hiddenKey() { return 'zdz_steps_off_' + (zdzData.userId || 0); }
  function off() { try { return !!localStorage.getItem(hiddenKey()); } catch (e) { return false; } }
  /** Every part of the setup: the server's, and "on your phone", which only the phone knows. Work in an app is none. */
  function parts(list) {
    var all = (list || []).filter(function (s) { return !s.app; });
    if (all.length && onPhone() && d.getElementById('zdz-install-how')) { all.push({ key: 'phone', label: T.phone, done: standalone() }); }
    return all;
  }
  function steps(list) {
    var t = S(), all = parts(list), begun = !(list || []).some(function (s) { return s.app && !s.done; }), done = all.filter(function (s) { return s.done; }).length;
    if (!t || off() || !all.length || done === all.length) { return null; }
    if (!begun) {
      var card = el('div', 'zdz-day-card zdz-day-start');
      card.appendChild(el('h3', '', t.start));
      card.appendChild(el('p', 'zdz-day-sub', t.startSays));
      card.appendChild(btn(t.all, 'secondary', function () { setup(list); }));
      return card;
    }
    var row = el('button', 'zdz-day-setup');
    row.type = 'button';
    row.appendChild(el('span', '', t.all));
    row.appendChild(el('span', 'zdz-day-sub', String(t.progress).replace('%1$d', done).replace('%2$d', all.length)));
    row.appendChild(icon('chevron-right'));
    row.addEventListener('click', function () { setup(list); });
    return row;
  }
  /** "Fill it all in", from home, from Settings, or once more after the page started again. */
  var coming = false;
  function setup(list) {
    if (!S() || coming) { return; }
    var go = function (all) {
      coming = false;
      ZDZSetup.open(parts(all), {
        hide: H.day && !off() ? function () { try { localStorage.setItem(hiddenKey(), '1'); } catch (e) { /* only for now */ } load(true); } : null,
        changed: function () { if (H.day) { load(true); } },
        other: elsewhere
      });
    };
    if (list && list.length) { go(list); return; }
    if (H.day) { coming = true; rest('/day').then(function (day) { go(day.steps); }, function () { coming = false; ZDZSetup.open(null, { other: elsewhere }); }); return; }
    ZDZSetup.open(null, { other: elsewhere });
  }
  function elsewhere(s) {
    if (s.key === 'password' && window.ZDZPassword) { ZDZPassword.ask(ZDZSetup.again); return; }
    if (s.key === 'phone') { var how = d.getElementById('zdz-install-how'); if (how) { how.click(); } return; }
    if (s.settings) {
      if (typeof window.switchView === 'function') { window.switchView('sv-settings'); }
      var at = d.getElementById(s.settings);
      if (at) { setTimeout(function () { at.scrollIntoView({ block: 'start' }); }, 60); }
      return;
    }
    if (s.url) { window.location.href = s.url; }
  }

  /** A site from before "Just me" set the clock may still go by world time: then every visit stands at the wrong hour. */
  function clockNote(list) {
    var t = S(), tz = zone(), open_ = (list || []).some(function (s) { return s.key === 'clock' && !s.done; });
    if (!t || !open_ || !tz || /^(Etc\/|GMT|UTC|UCT|Zulu|Universal)/i.test(tz)) { return null; }
    var b = el('button', 'zdz-day-note');
    b.type = 'button';
    b.appendChild(el('span', '', t.clockAsk));
    b.appendChild(icon('chevron-right'));
    b.addEventListener('click', function () { ZDZSetup.screen('clock').then(function (saved) { if (saved) { window.location.reload(); } }); });
    return b;
  }

  function draw(day) {
    var box = host();
    if (!box || !day) { return; }
    box.innerHTML = '';
    var first = steps(day.steps);
    var fresh = first && first.classList.contains('zdz-day-start');   // before the first estimate there is no calendar to speak of
    if (day.visit) { box.appendChild(visitCard(day.visit, day.later, day.after)); } else if (!fresh) { box.appendChild(freeCard()); }
    if (H.alone) {   // what somebody comes to begin stands right under what is next: an estimate, and what an app adds ("Book a visit"), which it opens itself on its event
      var starts = el('div', 'zdz-day-starts');
      if (has('estimate-creator')) { starts.appendChild(btn(T.newOne, 'primary zdz-day-new', function () { open('estimate-creator', { tab: 'new' }); })); }
      (day.buttons || []).forEach(function (b) { starts.appendChild(btn(b.label, 'secondary zdz-day-new', function () { d.dispatchEvent(new CustomEvent(b.event, { detail: {} })); })); });
      if (starts.children.length) { box.appendChild(starts); }
    }
    var world = clockNote(day.steps);
    if (world) { box.appendChild(world); }
    var todo = day.notes || [], show = Math.min(3, todo.length);   // the most pressing ones; the rest a press away
    todo.slice(0, show).forEach(function (n) { box.appendChild(note(n)); });
    if (todo.length > show) {
      var rest_ = btn(String(T.moreNotes).replace('%d', todo.length - show), 'quiet', function () {
        todo.slice(show).forEach(function (n) { box.insertBefore(note(n), rest_); });
        box.removeChild(rest_);
        icons();
      });
      rest_.classList.add('zdz-day-more');
      box.appendChild(rest_);
    }
    if ((day.tiles || []).length) {
      var row = el('div', 'zdz-day-tiles');
      day.tiles.forEach(function (t) { row.appendChild(tile(t)); });
      box.appendChild(row);
    }
    if (!H.alone && has('estimate-creator')) {
      box.appendChild(btn(T.newOne, 'primary zdz-btn--block zdz-day-new', function () { open('estimate-creator', { tab: 'new' }); }));
    }
    if (first) { box.appendChild(first); }
    if (window.ZDZMine) { window.ZDZMine.strip(day.built); }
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
    words.appendChild(el('span', 'zdz-day-sub', a.needs ? String(T.needs).replace('%s', a.needs) + '.' : (a.says || app.desc || '')));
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
    var ready = list.filter(function (a) { return !a.team && !a.needs; }).sort(function (a, b) { return (a.start || a.place || 99) - (b.start || b.place || 99); });
    if (H.alone) {   // whoever presses "Add apps" looks for what is not there yet
      group(T.canAdd, ready.filter(function (a) { return !a.on; }));
      group(T.onNow, ready.filter(function (a) { return a.on; }));
    } else { group(T.ready, ready); }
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
    if (H.alone) { body.appendChild(day); } else { body.insertBefore(day, body.children[1] || null); }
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
      title: H.alone ? T.add : T.addTitle,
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

  window.ZDZHome = { add: add, addTile: addTile, load: load, setup: setup, _: { draw: draw, when: when } };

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
