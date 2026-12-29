/*
 * The sheet an ask to see a photo opens, on an administrator's page only.
 *
 * An account in Privacy View asked to see one photo. The one notice goes to the administrator chosen on Zorderz, Privacy
 * View and opens /?zdz_pv_ask=<id>. This shows them the photo as THEY see it, when it was taken and by whom, the account's
 * reason, and two buttons: Allow for 1 hour, or Deny. Under them: what was shown may stay in the account's chat. An
 * approval can be ended early here (Take back) or on the Privacy View page. The server decides who may press what
 * (GET zorderz/v1/privacy-view/asks/<id>, POST .../decide and .../take-back); this only draws it. Every word from the
 * record is set as text, never as HTML. Its own words come from the page (zdzPvDecideText: ZDZ_Privacy_Asks::decide_words()).
 */
(function (w, d) {
  'use strict';

  var TEXT = w.zdzPvDecideText && typeof w.zdzPvDecideText === 'object' ? w.zdzPvDecideText : {};
  function word(k, v) {
    var t = typeof TEXT[k] === 'string' ? TEXT[k] : '';
    return v == null ? t : t.replace('%s', function () { return String(v); });
  }

  function askId() {
    var m = /[?&]zdz_pv_ask=(\d{1,12})(?:[&#]|$)/.exec(String(w.location.search || ''));
    return m ? parseInt(m[1], 10) : 0;
  }

  /* the address no longer carries the ask, so a reload or Back does not open the sheet again */
  function forget() {
    try {
      var u = new URL(w.location.href);
      u.searchParams.delete('zdz_pv_ask');
      w.history.replaceState(w.history.state, '', u.pathname + u.search + u.hash);
    } catch (e) { /* an old browser: the address stays */ }
  }

  function when(ts, timeOnly) {
    if (!(ts > 0)) { return ''; }
    var k = w.ZDZ && w.ZDZ.ui;
    var l = k && k.locale ? k.locale() : [];
    try {
      var dt = new Date(ts * 1000);
      return timeOnly ? dt.toLocaleTimeString(l, { hour: 'numeric', minute: '2-digit' })
        : dt.toLocaleString(l, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    } catch (e) { return ''; }
  }

  function el(tag, cls, text) {
    var n = d.createElement(tag);
    if (cls) { n.className = cls; }
    if (text != null) { n.textContent = text; }
    return n;
  }

  function statusLine(a) {
    if (a.status === 'allowed') { return word('allowed', when(a.until_ts, true)); }
    if (a.status === 'asked' && !a.can_decide && (a.notified || a.decider)) { return word('waits_for', a.notified || a.decider); }
    return /^(asked|lapsed|expired|denied|taken_back)$/.test(String(a.status)) ? word(a.status) : '';
  }

  function body(a) {
    var b = el('div', 'zdz-pvdecide');
    if (a.photo && a.photo.url) {
      var img = el('img', 'zdz-pvdecide-img');
      img.alt = word('picture');
      img.src = a.photo.url;
      img.decoding = 'async';
      b.appendChild(img);
    } else {
      b.appendChild(el('p', 'zdz-pvdecide-gone', word('gone')));
    }
    var dl = el('dl', 'zdz-pvdecide-facts');
    function fact(k, v) { if (!v) { return; } dl.appendChild(el('dt', '', k)); dl.appendChild(el('dd', '', v)); }
    if (a.photo) {
      fact(word('taken'), [when(a.photo.taken_ts), a.photo.taken_by ? word('by', a.photo.taken_by) : ''].filter(Boolean).join(' '));
      if (a.photo.private) { fact(word('now'), word('private')); }
    }
    fact(word('asked_by'), [a.account, when(a.asked_ts)].filter(Boolean).join(', '));
    fact(word('why'), a.reason ? '“' + a.reason + '”' : '');
    b.appendChild(dl);
    var st = statusLine(a);
    if (st) { b.appendChild(el('p', 'zdz-pvdecide-status', st)); }
    b.appendChild(el('p', 'zdz-pvdecide-warn', a.warning || word('warning')));
    return b;
  }

  function show(k, a) {
    var path = 'zorderz/v1/privacy-view/asks/' + (parseInt(a.id, 10) || 0);
    var done = function (r) {
      if (r && k.toast) { k.toast(statusLine(r) || word('done')); }
      return r;
    };
    var send = function (what, fields) { return function () { return k.rest(path + what, { method: 'POST', body: fields }).then(done); }; };
    var actions = [{ label: word('close'), kind: 'secondary' }];
    if (a.can_decide) {
      actions = [
        { label: word('allow'), kind: 'primary', onClick: send('/decide', { decision: 'allow' }) },
        { label: word('deny'), kind: 'secondary', onClick: send('/decide', { decision: 'deny' }) }
      ];
    } else if (a.can_take_back) {
      actions = [
        { label: word('take_back'), kind: 'secondary', onClick: send('/take-back', {}) },
        { label: word('close'), kind: 'quiet' }
      ];
    }
    k.sheet({ title: word('title'), body: body(a), actions: actions });
  }

  function open(id) {
    var k = w.ZDZ && w.ZDZ.ui;
    if (!k || !k.sheet || !k.rest) { return; }
    k.rest('zorderz/v1/privacy-view/asks/' + (parseInt(id, 10) || 0), { method: 'GET' }).then(function (a) {
      if (a && a.id) { show(k, a); }
    }, function (e) {
      if (k.toast) { k.toast((e && e.message) || word('failed'), { kind: 'error' }); }
    });
  }

  function start() {
    var id = askId();
    if (!id) { return; }
    forget();
    open(id);
  }

  w.ZDZPvDecide = { open: open };
  if (d.readyState === 'complete') { start(); } else { w.addEventListener('load', start); }
})(window, document);
