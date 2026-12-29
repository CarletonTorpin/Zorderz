/*
 * ZDZPvAsk -- "Ask to see" under a photo's placeholder, for an account in Privacy View.
 *
 * Such an account sees every photo as a grey placeholder. Under one, an app places this bar:
 * ZDZPvAsk.mount(el, photoId, { onAllowed(untilTs, askId), onEnded() }), and ZDZPvAsk.unmount(el) takes it away.
 *
 *   Ask to see -> one line of why (at most 200 characters) -> Send -> "Asked. Waiting."
 *   -> the administrator chosen on Zorderz, Privacy View allows it for an hour, or denies it, on their side
 *   -> "Allowed until 3:40 PM" and onAllowed(untilTs, askId): the app loads the photo's full-size address with
 *      zdz_pva=<askId> added, the one address the photo server sends it at (redrawn from its pixels); every other address
 *      of the photo keeps the placeholder -> when the hour ends, or it is taken back (read again every 20 seconds while it
 *      is allowed), onEnded(): the app goes back to the plain address, the placeholder.
 *
 * It sends only the theme's two requests the gate lists for the account (zdz_pv_ask: media_id and reason;
 * zdz_pv_ask_state: media_id), by POST to admin-ajax.php with nothing in the address, with the page's nonce. It keeps
 * nothing in the browser. Its words come from the page (zdzPvAskText: ZDZ_Privacy_Asks::ask_words()). The server holds
 * every rule; this only draws them.
 */
(function (w, d) {
  'use strict';

  function data() { return w.zdzData || {}; }
  /* the flag arrives as WordPress writes a true: "1" (false: ""); any other word that is not a plain "no" counts too */
  function on() {
    var v = data().privacyView;
    return v === true || v === 1 || (typeof v === 'string' && v !== '' && v !== '0' && v.toLowerCase() !== 'false');
  }

  var POLL_MS = 15000;          // while an ask waits, its state is read again this often
  var LIVE_MS = 20000;          // and while it is allowed, so Take back reaches an open page within about 20 seconds
  var WAIT_MS = 15000;          // a request that has not answered by then has failed
  var RETRY_MS = 10000;         // after a failed read: again in 10 s, doubling to at most 2 minutes
  var POLL_FOR_MS = 30 * 60000; // and for this long; opening the photo again starts anew
  var MAX = 200;

  var TEXT = w.zdzPvAskText && typeof w.zdzPvAskText === 'object' ? w.zdzPvAskText : {};
  var REFUSED = TEXT.refused && typeof TEXT.refused === 'object' ? TEXT.refused : {};

  function word(k) { return typeof TEXT[k] === 'string' ? TEXT[k] : ''; }
  function refusal(k) { return typeof k === 'string' && Object.prototype.hasOwnProperty.call(REFUSED, k) ? String(REFUSED[k]) : ''; }

  function time(ts) {
    var k = w.ZDZ && w.ZDZ.ui;
    try { return new Date(ts * 1000).toLocaleTimeString(k && k.locale ? k.locale() : [], { hour: 'numeric', minute: '2-digit' }); } catch (e) { return ''; }
  }

  /* one of the theme's two requests: a form POST to admin-ajax.php, its answer read as text (a host's wall answers HTML) */
  function post(action, fields) {
    var url = String(data().ajaxUrl || '/wp-admin/admin-ajax.php');
    if (url.indexOf('?') !== -1) { url = url.slice(0, url.indexOf('?')); }   // the gate refuses a field in the address
    var ctl = typeof AbortController !== 'undefined' ? new AbortController() : null;
    var timer = ctl ? setTimeout(function () { try { ctl.abort(); } catch (e) { /* gone */ } }, WAIT_MS) : null;
    var done = function () { if (timer) { clearTimeout(timer); timer = null; } };
    var body = new URLSearchParams();
    body.append('action', action);
    body.append('nonce', String(data().nonce || ''));
    Object.keys(fields).forEach(function (k) { body.append(k, String(fields[k])); });
    return w.fetch(url, {
      method: 'POST', credentials: 'same-origin', cache: 'no-store',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(), signal: ctl ? ctl.signal : undefined
    }).then(function (r) {
      return r.text().then(function (t) {
        done();
        var j = null;
        try { j = JSON.parse(t); } catch (e) { j = null; }
        if (!j || typeof j !== 'object') { throw new Error('not data'); }
        return j;
      });
    }).then(function (j) { return j; }, function (e) { done(); throw e; });
  }

  function el(tag, cls, text) {
    var n = d.createElement(tag);
    if (cls) { n.className = cls; }
    if (text != null) { n.textContent = text; }
    return n;
  }

  function button(cls, text) {
    var b = el('button', 'zdz-btn ' + cls, text);
    b.type = 'button';
    return b;
  }

  function stop(st) {
    if (st.timer) { clearTimeout(st.timer); st.timer = null; }
  }

  function live(st) { return st.el && st.el._zdzPvAsk === st; }

  function draw(st) {
    var box = st.el;
    box.textContent = '';
    box.classList.add('zdz-pvask');
    var row = el('div', 'zdz-pvask-row');
    st.say = el('span', 'zdz-pvask-say', word('checking'));
    st.say.setAttribute('role', 'status');
    st.say.setAttribute('aria-live', 'polite');
    st.go = button('zdz-btn--secondary zdz-pvask-go', word('ask'));
    st.go.hidden = true;
    row.appendChild(st.say);
    row.appendChild(st.go);
    var form = el('div', 'zdz-pvask-form');
    form.hidden = true;
    st.why = el('input', 'zdz-pvask-why');
    st.why.type = 'text';
    st.why.maxLength = MAX;
    st.why.setAttribute('aria-label', word('why'));
    st.why.placeholder = word('why');
    st.why.autocomplete = 'off';
    st.send = button('zdz-btn--primary zdz-pvask-send', word('send'));
    st.cancel = button('zdz-btn--quiet zdz-pvask-cancel', word('cancel'));
    form.appendChild(st.why);
    form.appendChild(st.send);
    form.appendChild(st.cancel);
    st.form = form;
    box.appendChild(row);
    box.appendChild(form);

    st.go.addEventListener('click', function () {
      st.form.hidden = false;
      st.go.hidden = true;
      try { st.why.focus(); } catch (e) { /* not focusable yet */ }
    });
    st.cancel.addEventListener('click', function () {
      st.form.hidden = true;
      st.why.value = '';
      paint(st, st.last);
    });
    st.why.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') { e.preventDefault(); sendAsk(st); }
    });
    st.send.addEventListener('click', function () { sendAsk(st); });
  }

  /* characters as the server counts them (code points, not UTF-16 units) */
  function chars(s) { return Array.from ? Array.from(s).length : s.length; }

  function sendAsk(st) {
    if (st.sending) { return; }
    var why = String(st.why.value || '').replace(/\s+/g, ' ').trim();
    if (!why || chars(why) > MAX) { st.say.textContent = refusal('reason'); return; }
    st.sending = true;
    st.send.disabled = true;
    var gen = st.gen;
    post('zdz_pv_ask', { media_id: st.id, reason: why }).then(function (j) {
      if (!live(st) || gen !== st.gen) { return; }
      if (j.success) {
        st.form.hidden = true;
        st.why.value = '';
        st.since = Date.now();
        st.say.textContent = word('asked');   // at once; the state read that follows says the same, or more
        refresh(st);
      } else {
        st.say.textContent = refusal(j.data && j.data.why) || word('error');
      }
    }, function () {
      if (live(st) && gen === st.gen) { st.say.textContent = word('error'); }
    }).then(function () {
      st.sending = false;
      if (st.send) { st.send.disabled = false; }
    });
  }

  function refresh(st) {
    stop(st);
    var gen = ++st.gen;
    post('zdz_pv_ask_state', { media_id: st.id }).then(function (j) {
      if (!live(st) || gen !== st.gen) { return; }
      paint(st, j && j.success ? j.data : null);
    }, function () {
      if (live(st) && gen === st.gen) { paint(st, null); }
    });
  }

  /* the photo goes back to its placeholder: said once, when an approval's address was in use */
  function ended(st) {
    var was = st.allowedUntil || st.askId;
    st.allowedUntil = 0;
    st.askId = 0;
    if (was && typeof st.opts.onEnded === 'function') {
      try { st.opts.onEnded(); } catch (e) { /* the app's own */ }
    }
  }

  function paint(st, s) {
    if (!live(st)) { return; }
    st.last = s;
    stop(st);
    if (!s) {
      // no answer (a host's wall, a dropped connection, a signed-out page, a read that hung): never keep an approval's
      // address up without a fresh "allowed" -- back to the placeholder, and ask again
      st.say.textContent = word('error');
      st.go.hidden = true;
      ended(st);
      st.fails = (st.fails || 0) + 1;
      st.timer = setTimeout(function () { refresh(st); }, Math.min(120000, RETRY_MS * Math.pow(2, Math.min(st.fails - 1, 4))));
      return;
    }
    st.fails = 0;
    if (s.why === 'not_askable' || s.why === 'not_ready') {
      ended(st);
      st.el.hidden = true;   // nothing to ask for here: the bar is not drawn at all
      return;
    }
    st.el.hidden = false;
    var status = String(s.status || 'none');
    if (status === 'allowed' && s.until_ts > 0 && s.ask_id > 0 && s.until_ts * 1000 > Date.now()) {
      var until = Number(s.until_ts), ask = Number(s.ask_id);
      var fresh = st.allowedUntil !== until || st.askId !== ask;
      st.allowedUntil = until;
      st.askId = ask;
      st.say.textContent = word('allowed').replace('%s', time(until));
      if (fresh && typeof st.opts.onAllowed === 'function') {
        try { st.opts.onAllowed(until, ask); } catch (e) { /* the app's own */ }
      }
      // look again soon (Take back), and just after the hour ends
      var left = until * 1000 - Date.now();
      st.timer = setTimeout(function () { refresh(st); }, Math.max(2000, Math.min(left + 2000, LIVE_MS)));
    } else {
      ended(st);
      var bits = [];
      if (status !== 'none' && word(status)) { bits.push(word(status)); }   // asked, denied, lapsed, expired, taken back
      if (s.can_ask) { bits.push(status === 'none' ? word('lead') : word('again')); }
      else if (s.why && s.why !== 'already_asked' && s.why !== 'already_allowed' && refusal(s.why)) { bits.push(refusal(s.why)); }
      st.say.textContent = bits.length ? bits.join(' ') : word('lead');
      if (status === 'asked' && Date.now() - (st.since || Date.now()) < POLL_FOR_MS) {
        st.timer = setTimeout(function () { refresh(st); }, POLL_MS);
      }
    }
    st.go.hidden = !s.can_ask || !st.form.hidden;
  }

  function unmount(box) {
    var st = box && box._zdzPvAsk;
    if (!st) { return; }
    stop(st);
    st.gen++;
    box._zdzPvAsk = null;
    box.textContent = '';
    box.classList.remove('zdz-pvask');
  }

  function mount(box, photoId, opts) {
    if (!box || !on()) { return null; }
    unmount(box);
    var id = parseInt(photoId, 10);
    if (!(id > 0)) { box.hidden = true; return null; }
    var st = { el: box, id: id, opts: opts || {}, gen: 0, timer: null, since: Date.now(), allowedUntil: 0, askId: 0, last: null };
    box._zdzPvAsk = st;
    draw(st);
    box.hidden = false;
    refresh(st);
    return st;
  }

  w.ZDZPvAsk = { mount: mount, unmount: unmount };
})(window, document);
