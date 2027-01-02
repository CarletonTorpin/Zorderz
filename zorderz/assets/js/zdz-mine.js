/*
 * ZDZMine: what somebody who works alone has built up here, and the file they can take along (ZDZ_Setup_File).
 *
 *   on home       one line under the apps: what came in, how many customers, how many prices. It opens the same thing in full
 *   in Settings   the first part, "Your business": the setup, and the file, out and in
 *   ZDZMine.open()    the sheet
 *   ZDZMine.take()    the file: the phone's own share sheet where there is one, else a download. A page around this one may take it
 *                     instead (window.zdzTakeAway: a function of the file and its name, which answers true)
 *   ZDZMine.bring()   a file comes in: what is in it is said first, and nothing happens before "Use it"
 *
 * All words are the server's (zdzData.mine.text), and all of it is written as text, never as markup.
 */
(function () {
  'use strict';

  var d = document, w = window, M = (w.zdzData && zdzData.mine) || null, T = (M && M.text) || {};

  function ui() { return (w.ZDZ && w.ZDZ.ui) || null; }
  function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text !== undefined && text !== null) { n.textContent = text; } return n; }
  function icon(name) { var i = el('i'); i.setAttribute('data-lucide', name); i.setAttribute('aria-hidden', 'true'); return i; }
  function icons() { if (typeof w.refreshIcons === 'function') { w.refreshIcons(); } }
  function say(words) { if (typeof w.showToast === 'function') { w.showToast(words, 4000); } }
  function button(label, kind, fn) { var b = el('button', 'zdz-btn zdz-btn--' + kind, label); b.type = 'button'; b.addEventListener('click', function () { fn(b); }); return b; }
  function rest(path, body) { return ui().rest(M.url + path, body ? { method: 'POST', body: body } : {}); }
  function later(fn) { setTimeout(fn, 280); }

  /* ------------------------------------------------------------ the file, out */

  /** One file to whoever wants it: shared on a phone, else downloaded. The promise says whether it went. */
  function hand(text, name) {
    var file = null;
    try { file = new File([text], name, { type: 'application/json' }); } catch (e) { /* an old browser: the download below */ }
    var phone = typeof w.zdzDeviceClass === 'function' && w.zdzDeviceClass() === 'phone';
    if (phone && file && navigator.canShare && navigator.canShare({ files: [file] })) {
      return navigator.share({ files: [file], title: name }).then(function () { return true; }, function (e) { if (e && e.name === 'AbortError') { return false; } return load(text, name); });
    }
    return Promise.resolve(load(text, name));
  }
  function load(text, name) {
    var a = el('a'), at = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
    a.href = at;
    a.download = name;
    d.body.appendChild(a);
    a.click();
    d.body.removeChild(a);
    setTimeout(function () { URL.revokeObjectURL(at); }, 30000);
    return true;
  }

  function take() {
    if (!M || !ui()) { return; }
    var body = el('div', 'zdz-set'), got = null;
    body.appendChild(el('p', 'zdz-day-sub', T.takeSays));
    body.appendChild(el('p', 'zdz-day-sub', T.takeNot));
    var api = ui().sheet({ title: T.take, body: body, actions: [
      { label: T.close, kind: 'secondary' },
      { label: T.takeGo, kind: 'primary', onClick: function () {
        if (!got) { return rest('/file').then(function (r) { got = r; return give(); }); }
        return give();
      } }
    ] });
    // Asked for before the press, so that the phone's share sheet opens with it: it only opens right after a finger.
    rest('/file').then(function (r) { got = r; }, function () { /* asked for again with the press */ });
    function give() {
      var text = JSON.stringify(got.file, null, 1);
      if (typeof w.zdzTakeAway === 'function' && w.zdzTakeAway(text, got.name) === true) { return true; }
      return hand(text, got.name).then(function (went) { if (went) { say(T.took); } return went ? undefined : false; });
    }
    return api;
  }

  /* ------------------------------------------------------------ the file, in */

  function bring() {
    if (!M || !ui()) { return; }
    var body = el('div', 'zdz-set'), pick = el('label', 'zdz-btn zdz-btn--secondary zdz-set-pick', T.pick), x = el('input'), is = el('div', 'zdz-mine-is'), file = null, main;
    x.type = 'file';
    x.accept = '.json,application/json';
    x.className = 'zdz-set-file';
    body.appendChild(el('p', 'zdz-day-sub', T.bringSays));
    pick.appendChild(x);
    body.appendChild(pick);
    body.appendChild(is);
    var api = ui().sheet({ title: T.bring, body: body, saves: true, actions: [
      { label: T.cancel, kind: 'secondary' },
      { label: T.use, kind: 'primary', onClick: function () {
        if (!file) { throw new Error(T.first); }
        return rest('/file', { file: file }).then(function (r) { use(r); return false; });
      } }
    ] });
    main = api.el.querySelector('.zdz-sheet-actions .zdz-btn--primary');
    main.style.display = 'none';
    function use(r) {
      say((r.left || []).length ? T.leftOut.replace('%s', r.left.slice(0, 3).join(', ')) : T.brought);
      setTimeout(function () { w.location.reload(); }, (r.left || []).length ? 3500 : 900);
    }
    x.addEventListener('change', function () {
      var f = x.files && x.files[0];
      file = null;
      main.style.display = 'none';
      is.innerHTML = '';
      api.status('', '');
      if (!f) { return; }
      if (f.size > 4000000) { api.status(T.notOne, 'error'); return; }
      f.text().then(function (t) { return JSON.parse(t); }).then(function (j) { return rest('/file', { file: j, dry: true }).then(function (r) {
        file = j;
        is.appendChild(el('p', 'zdz-mine-what', T.inIt));
        var ul = el('ul', 'zdz-mine-list');
        r.says.forEach(function (s) { ul.appendChild(el('li', '', s)); });
        is.appendChild(ul);
        main.style.display = '';
      }); }).catch(function (e) { api.status((e && e.body && e.message) || T.notOne, 'error'); });
    });
    return api;
  }

  /* ------------------------------------------------------------ so far */

  function line(r, fn) {
    var b = el(fn ? 'button' : 'div', 'zdz-mine-row');
    if (fn) { b.type = 'button'; b.addEventListener('click', fn); }
    b.appendChild(el('span', 'zdz-mine-num', r.says));
    b.appendChild(el('span', 'zdz-mine-label', r.label));
    if (fn) { b.appendChild(icon('chevron-right')); }
    return b;
  }

  function opens(r, api) {
    if (r.event) { return function () { api.close('go'); later(function () { d.dispatchEvent(new CustomEvent(r.event)); }); }; }
    if (r.screen && w.ZDZSetup) { return function () { api.close('go'); later(function () { w.ZDZSetup.screen(r.screen); }); }; }
    if (r.app && typeof w.openApp === 'function') { return function () { api.close('go'); later(function () { w.openApp(r.app, r.open || undefined); }); }; }
    return null;
  }

  function open() {
    if (!M || !ui()) { return; }
    var body = el('div', 'zdz-set'), list = el('div', 'zdz-mine-rows'), api = ui().sheet({ title: T.title, body: body });
    body.appendChild(el('p', 'zdz-day-sub', T.says));
    body.appendChild(list);
    list.appendChild(el('p', 'zdz-day-sub', T.loading));
    body.appendChild(acts(api));
    rest('/so-far').then(function (r) {
      list.innerHTML = '';
      if (r.name) { api.el.querySelector('.zdz-sheet-title').textContent = r.name; }
      if (!r.rows.length) { list.appendChild(el('p', 'zdz-day-sub', T.nothing)); }
      r.rows.forEach(function (x) { list.appendChild(line(x, opens(x, api))); });
      icons();
    }, function (e) { list.innerHTML = ''; list.appendChild(el('p', 'zdz-day-sub', (e && e.message) || T.failed)); });
  }

  function acts(api) {
    var box = el('div', 'zdz-mine-acts'), go = function (fn) { return function () { if (api) { api.close('go'); later(fn); } else { fn(); } }; };
    if (w.ZDZHome) { box.appendChild(button(T.fill, 'secondary', go(function () { w.ZDZHome.setup(); }))); }
    box.appendChild(button(T.take, 'secondary', go(take)));
    if (!api) { box.appendChild(button(T.bring, 'quiet', go(bring))); }
    return box;
  }

  /* ------------------------------------------------------------ where it stands */

  /** The line under the apps. rows: as the day has them, drawn again with it. */
  function strip(rows) {
    var grid = d.getElementById('app-grid-container'), have = d.getElementById('zdz-mine');
    if (!grid || !M) { return; }
    if (!(rows || []).length) { if (have) { have.parentNode.removeChild(have); } return; }
    var b = el('button', 'zdz-mine-strip'), words = el('span', 'zdz-mine-words');
    b.type = 'button';
    b.id = 'zdz-mine';
    words.appendChild(el('span', 'zdz-mine-title', T.title));
    words.appendChild(el('span', 'zdz-day-sub', rows.slice(0, 3).map(function (r) { return r.says + ' ' + r.label; }).join(' · ')));
    b.appendChild(words);
    b.appendChild(icon('chevron-right'));
    b.addEventListener('click', open);
    if (have) { have.parentNode.replaceChild(b, have); } else { grid.parentNode.insertBefore(b, grid.nextSibling); }
    icons();
  }

  function settings() {
    var host = d.getElementById('settings-mine');
    if (!host || !M) { return; }
    host.hidden = false;
    host.appendChild(el('h4', '', T.yours));
    host.appendChild(acts(null));
  }

  w.ZDZMine = { open: open, take: take, bring: bring, strip: strip, _: { hand: hand } };
  d.addEventListener('DOMContentLoaded', function () {
    settings();
    if (w.zdzData && zdzData.home && zdzData.home.now) { strip(zdzData.home.now.built); }
  });
})();
