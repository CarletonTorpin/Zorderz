/*
 * Home's card for a site whose time zone nobody has set (ZDZ_Site_Clock): what the site's clock says, what this device
 * says, and a button that gives the site the device's zone. Loaded only while the card is due.
 */
(function (w, d) {
  'use strict';
  var C = w.zdzClockCard || {}, T = C.t || {};

  function fill(s) {
    var a = Array.prototype.slice.call(arguments, 1), n = 0;
    return String(s || '').replace(/%(?:(\d)\$)?s/g, function (m, at) { return String(a[at ? at - 1 : n++]); });
  }
  function zone() {
    try { return String(Intl.DateTimeFormat().resolvedOptions().timeZone || ''); } catch (e) { return ''; }
  }
  function clock(tz) {
    var lang = (w.zdzData && w.zdzData.locale) || undefined;
    try { return new Date().toLocaleTimeString(lang, { hour: 'numeric', minute: '2-digit', timeZone: tz }); } catch (e) { return ''; }
  }
  function el(tag, cls, text) { var e = d.createElement(tag); e.className = cls || ''; if (text) { e.textContent = text; } return e; }
  function toast(text) { if (typeof w.showToast === 'function') { w.showToast(text); } }

  function send(tz) {
    return w.fetch(C.url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': (w.zdzData && w.zdzData.nonce) || '' },
      body: JSON.stringify({ zone: tz })
    }).then(function (r) {
      if (!r.ok) { throw new Error(String(r.status)); }
      toast(fill(T.done, tz.replace(/_/g, ' ')));
      setTimeout(function () { w.location.reload(); }, 1500); // what stands on the page was drawn by the old clock
    });
  }
  function set(tz, box) {
    box.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
    return send(tz).then(function () { box.remove(); }, function () {
      box.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
      toast(T.failed);
    });
  }

  function known(tz) { return !!tz && !/^(Etc\/|GMT|UTC|UCT|Zulu|Universal)/i.test(tz); } // a device on world time knows no better
  function both(tz) {
    var name = tz.replace(/_/g, ' '), here = clock(tz), there = clock('UTC');
    return here === there ? fill(T.together, name) : fill(T.apart, there, here, name);
  }

  /** The same question in a sheet, for the first steps of a chosen home (zdz-home.js). false: not here, use the step's address. */
  function ask() {
    var tz = zone(), K = w.ZDZ && w.ZDZ.ui, body = el('div', '');
    var tell = function (z) { return send(z).catch(function () { throw new Error(T.failed); }); };
    if (!known(tz) || !K || !K.sheet) { return false; }
    body.appendChild(el('p', '', both(tz)));
    var other = el('a', '', T.other), line = el('p', '');
    other.href = C.settings || '#';
    line.appendChild(other); body.appendChild(line);
    K.sheet({ title: T.title, body: body, actions: [
      { label: T.keep, kind: 'secondary', onClick: function () { return tell('UTC'); } },
      { label: fill(T.use, tz.replace(/_/g, ' ')), kind: 'primary', onClick: function () { return tell(tz); } }
    ] });
    return true;
  }
  w.ZDZClock = { ask: ask };

  function draw() {
    var tz = zone(), dash = d.getElementById('sv-dash'), top = d.getElementById('dash-top');
    if (C.card === '0' || !dash || !known(tz) || d.getElementById('zdz-site-clock')) { return; }
    var name = tz.replace(/_/g, ' ');
    var box = el('section', 'zdz-tour-offer'), text = el('div', 'zdz-tour-offer-text'), bar = el('div', 'zdz-tour-bar');
    box.id = 'zdz-site-clock';
    box.setAttribute('aria-label', T.title || '');
    text.appendChild(el('p', 'zdz-tour-offer-title', T.title));
    text.appendChild(el('p', 'zdz-tour-offer-body', both(tz)));
    var use = el('button', 'zdz-tour-btn zdz-tour-btn-primary', fill(T.use, name)), other = el('a', 'zdz-tour-link', T.other), keep = el('button', 'zdz-tour-link', T.keep);
    use.type = keep.type = 'button';
    use.addEventListener('click', function () { set(tz, box); });
    keep.addEventListener('click', function () { set('UTC', box); });
    other.href = C.settings || '#';
    bar.appendChild(use); bar.appendChild(other); bar.appendChild(keep);
    box.appendChild(text); box.appendChild(bar);
    if (top && top.parentNode === dash) { dash.insertBefore(box, top.nextSibling); } else { dash.insertBefore(box, dash.firstChild); }
  }

  if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', draw); } else { draw(); }
}(window, document));
