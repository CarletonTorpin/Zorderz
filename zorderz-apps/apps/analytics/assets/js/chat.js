/**
 * Zorderz Analytics — the Chat surface.
 *
 * Injects the permanent bottom "Chat" nav item and its sub-view (the theme marks the spot in front-page.php), and
 * exposes window.ZanaChat.open() so the ask bar, the home tiles, Messages' "From your chat" and the digest deep-link land
 * here. Talks to the REST routes under zorderz/v1 (a Privacy View account: admin-ajax only, its replies mask themselves).
 *
 * Every label comes from zanaChat.i18n; the assistant is called by the name the business's voice pack gives it, else
 * "the assistant".
 *
 * An answer is drawn from its words with a small, safe subset of markdown (chat-kit.js parses; this file builds DOM
 * nodes and text nodes only, so nothing in an answer is ever read as HTML). The server writes a few cards into an
 * answer (chat-kit.js lists them); each is drawn here:
 *   - a Confirm card: a change an app would make, held until the person presses Confirm or Cancel, run once;
 *   - a direct message drafted for a teammate, held on the server and sent only by the person's Send press, then the
 *     thread itself docked under the answer; a post drafted for a team channel, posted only by the Post press;
 *   - messages out of the person's own mailbox, opened in place (chat-mail.js draws them);
 *   - an email draft: Open in Email (the Email app's composer, filled in), Open in Mail and Copy; the chat never sends;
 *   - "Open in Charts" buttons with a small chart of the same rows, and "Open in <app>" buttons;
 *   - a page of this site, opened in the app;
 *   - an invoice or estimate opened under its own line;
 *   - a link to one of the person's own earlier chats.
 * While an answer is being written it can be stopped, and the next message can be typed: it waits its turn.
 * A feature whose server side is not installed (zanaChat.features) draws nothing at all: never a button that fails.
 * The shared device has this page only where the business lets it ask (zanaChat.sharedAsks): one chat for everybody who
 * stands there, starter questions, no list of chats, and "New chat" deletes what was said, after asking. A Privacy View account gets no button that writes. While a customer looks at
 * the screen (zanaChat.customerView, turned on in a new chat) the server hands the page no earlier chat and no feature.
 */
(function () {
  'use strict';

  var CFG = window.zanaChat || {};
  var I18N = CFG.i18n || {};
  var F = CFG.features || {};
  var K = window.ZanaChatKit;
  var state = { sessionId: 0, sending: false, booted: false, loadingId: 0, loadedAt: 0, title: '', flash: null, pushOn: false, job: 0, day: '' };
  var waiting = [];   // messages typed while an answer is being written: { text, el }, sent in turn once it is there
  var favorites = null;   // the person's favorite questions, once read: [{ id, text }]
  var held = {};      // Confirm card id -> { busy } | { done: {ok, msg} } (kept across redraws of the same answer)
  var hooks = {};     // what another script of this app adds (ZanaChat.on(), at the end of this file)
  var dmSent = {};    // answer id -> { conversation_id, display_name, target, dock } (this page's sends, and the server's record)
  // wp_localize_script hands top-level values over as strings: numbers are read once, here.
  var POLL_MS = parseInt(CFG.pollMs, 10) || 1500;
  var MAX_POLL_MS = parseInt(CFG.maxPollMs, 10) || 180000;
  var CONFIRM_TTL = parseInt(CFG.confirmTtl, 10) || 600;
  var NO_WRITES = !!(CFG.privacyView || CFG.isKiosk);
  var SHARED = !!(CFG.isKiosk && CFG.sharedAsks);   // the shared device, and it may ask
  var NO_ASK = !!(CFG.isKiosk && !SHARED);
  var SHARED_LOOK_MS = 300000;                      // how often its page looks whether the chat was deleted meanwhile
  var MAX_WAITING = 3;
  var MAX_FILES = 5;            // beside one question, as the server keeps them
  var MAX_FILE = 5 * 1048576;   // each
  var picked = [];              // the files in the box: { id (0 until the server has read it), name, reading }

  if (!K) { return; }   // the helpers did not load (a stale cache): no half-drawn chat

  function t(key, fallback) { return (I18N[key] != null && I18N[key] !== '') ? String(I18N[key]) : (fallback || ''); }
  function kit() { return (window.ZDZ && window.ZDZ.ui) || null; }

  function h(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text != null) { e.textContent = String(text); }
    return e;
  }
  function btn(cls, text, label) {
    var b = h('button', cls, text);
    b.type = 'button';
    if (label) { b.setAttribute('aria-label', label); b.title = label; }
    return b;
  }
  function icon(name) {
    var i = document.createElement('i');
    i.setAttribute('data-lucide', name);
    i.setAttribute('aria-hidden', 'true');
    return i;
  }
  function icons() { if (window.lucide && typeof lucide.createIcons === 'function') { try { lucide.createIcons(); } catch (e) { /* icons are decoration */ } } }
  function toast(text, kind) {
    var k = kit();
    if (k && k.toast) { k.toast(text, kind ? { kind: kind } : {}); }
  }
  function appIds() {
    var d = window.zdzData || {};
    return (d.apps || []).map(function (a) { return a && a.id; }).filter(Boolean);
  }
  function appName(id) {
    var d = window.zdzData || {};
    var a = (d.apps || []).filter(function (x) { return x && x.id === id; })[0];
    return (a && (a.nm || a.name)) || id;
  }
  function bridge() { return (window.Bridge && typeof window.Bridge.loadApp === 'function') ? window.Bridge : null; }

  /* ── the server ────────────────────────────────────────────────────────────────────────────────── */

  // The chat's REST routes, and another app's door by its whole address (rest): the kit's request (a 502 page, a
  // timeout or a lost signal becomes a plain sentence).
  function isForm(b) { return typeof FormData !== 'undefined' && b instanceof FormData; }
  function api(path, opts) { return rest((CFG.apiUrl || '') + path, opts); }
  function rest(url, opts) {
    return once(url, opts).catch(function (e) {
      // A page that stays open for a day asks with a key that has run out. WordPress refuses that before anything is read or
      // done, so the request goes once more with a new one.
      if (String((e && e.body) || '').indexOf('rest_cookie_invalid_nonce') < 0 || typeof window.zdzFreshNonce !== 'function') { throw e; }
      return window.zdzFreshNonce().then(function (n) { CFG.nonce = n.nonce; return once(url, opts); }, function () { throw e; });
    });
  }
  function once(url, opts) {
    opts = opts || {};
    var k = kit();
    if (k && k.rest) {
      return k.rest(url, { method: opts.method || 'GET', body: opts.body, timeout: opts.timeout, retry: opts.retry, headers: { 'X-WP-Nonce': CFG.nonce || '' } });
    }
    return fetch(url, {
      method: opts.method || 'GET',
      credentials: 'same-origin',
      headers: isForm(opts.body) ? { 'X-WP-Nonce': CFG.nonce || '' } : { 'X-WP-Nonce': CFG.nonce || '', 'Content-Type': 'application/json' },
      body: isForm(opts.body) ? opts.body : opts.body ? JSON.stringify(opts.body) : undefined
    }).then(function (r) {
      return r.json().then(function (j) {
        if (!r.ok) { var e = new Error((j && j.message) || t('error')); e.status = r.status; throw e; }
        return j;
      });
    });
  }

  // admin-ajax (a Privacy View account's only road, and the chat's own actions): the reply's data, or an Error whose
  // message is the server's sentence. Never retried: a press that reached the server is not sent twice.
  function ajax(action, fields) {
    var body = { nonce: CFG.ajaxNonce || '' };
    Object.keys(fields || {}).forEach(function (k) { body[k] = fields[k]; });
    var k = kit();
    if (k && k.ajax) { return k.ajax(action, body, { retry: 0, timeout: 60000 }); }
    var p = new URLSearchParams();
    p.append('action', action);
    Object.keys(body).forEach(function (k2) { p.append(k2, String(body[k2])); });
    return fetch(CFG.ajaxUrl || '', { method: 'POST', credentials: 'same-origin', body: p })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res && res.success) { return res.data || {}; }
        var d = res && res.data;
        var e = new Error((d && typeof d === 'object' && d.message) || (typeof d === 'string' && d) || t('error'));
        e.body = res;
        throw e;
      });
  }
  function errText(e, fallback) { return (e && e.message) ? String(e.message) : (fallback || t('error')); }

  /* ── nav item and sub-view ─────────────────────────────────────────────────────────────────────── */

  function ensureNav() {
    var nav = document.querySelector('nav.bnav');
    if (!nav || nav.querySelector('.ni-chat')) { return; }
    var b = h('button', 'ni ni-chat');
    b.appendChild(icon('message-circle'));
    b.appendChild(h('span', 'ni-label', t('title', 'Chat')));
    b.setAttribute('data-view', 'sv-chat');
    b.setAttribute('aria-label', t('title', 'Chat'));
    b.addEventListener('click', function () { showChat(); });
    nav.appendChild(b);
    icons();
  }

  function headBtn(cls, iconName, label) {
    var b = btn('zana-head-btn ' + cls, null, label);
    b.appendChild(icon(iconName));
    return b;
  }

  function ensureSubview() {
    var have = document.getElementById('sv-chat');
    if (have) { return have; }
    var host = document.querySelector('.app-shell') || document.getElementById('view-main') || document.body;
    var sv = h('div', 'sub-view zana-chat zdz-fullwidth');
    sv.id = 'sv-chat';
    sv.setAttribute('role', 'main');

    var head = h('div', 'zana-head');
    var title = h('h4', 'zana-title', t('title', 'Chat'));
    title.id = 'zana-title';
    head.appendChild(title);
    var acts = h('div', 'zana-head-actions');
    var bNew = headBtn('zana-new', 'square-pen', t('newChat', 'New chat'));
    bNew.addEventListener('click', function () { if (SHARED) { sharedNew(); } else { newChat(true); } });
    acts.appendChild(bNew);
    if (!CFG.customerView && !CFG.isKiosk) {
      var bList = headBtn('zana-chats', 'history', t('chats', 'Chats'));
      bList.addEventListener('click', openChats);
      acts.appendChild(bList);
    }
    if (F.memory && !CFG.isKiosk) {
      var bMem = headBtn('zana-about', 'user-round', t('aboutYou', 'About you'));
      bMem.addEventListener('click', openMemory);
      acts.appendChild(bMem);
    }
    if (F.favorites) {
      var bFav = headBtn('zana-favorites', 'star', t('favorites', 'Favorite questions'));
      bFav.addEventListener('click', openFavorites);
      acts.appendChild(bFav);
    }
    var bell = headBtn('zana-bell', 'bell', t('bellOff', 'Turn on notifications'));
    bell.hidden = true;   // shown once this device's state is read and the chat's answers can be pushed
    acts.appendChild(bell);
    head.appendChild(acts);
    sv.appendChild(head);

    var notes = h('div', 'zana-notes');
    if (CFG.isKiosk) { notes.appendChild(h('p', 'zana-note', SHARED ? t('sharedNote', 'Everybody here can read this chat.') : t('kioskNote'))); }
    if (CFG.customerView) {
      var band = h('div', 'zana-note zana-customer-note');
      band.appendChild(h('span', null, String(CFG.customerView)));
      var bOff = btn('zana-customer-off', t('customerOff', 'Turn off'));
      bOff.addEventListener('click', function () { customerView(false, bOff); });
      band.appendChild(bOff);
      notes.appendChild(band);
    }
    if (CFG.privacyView) { notes.appendChild(h('p', 'zana-note zana-pv-note', t('pvNote'))); }
    if (!CFG.isKiosk && !CFG.customerView && (CFG.allowancePct || 0) >= 80) { notes.appendChild(h('p', 'zana-note', t('allowance'))); }
    if (notes.childNodes.length) { sv.appendChild(notes); }

    var box = h('div', 'zana-messages');
    box.id = 'zana-messages';
    box.setAttribute('role', 'log');
    box.setAttribute('aria-live', 'polite');
    sv.appendChild(box);

    var form = h('form', 'zana-form');
    form.id = 'zana-form';
    var ta = document.createElement('textarea');
    ta.id = 'zana-input';
    ta.rows = 1;
    ta.placeholder = t('placeholder');
    ta.setAttribute('aria-label', t('placeholder') || t('title', 'Chat'));
    ta.setAttribute('enterkeyhint', 'send');
    var send = h('button', 'zana-send');
    send.type = 'submit';
    send.setAttribute('aria-label', t('send', 'Send'));
    send.appendChild(icon('arrow-up'));
    send.appendChild(h('span', 'zana-send-label', t('send', 'Send')));
    send.disabled = true;
    if (F.files) { sv.appendChild(filePicker(form)); }
    form.appendChild(ta);
    form.appendChild(send);
    sv.appendChild(form);
    host.appendChild(sv);

    if (NO_ASK) {
      form.hidden = true;   // the shared device may not ask: no input to type into
    }
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      submitTyped();
    });
    ta.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && e.keyCode !== 229) {
        e.preventDefault();
        submitTyped();
      }
    });
    ta.addEventListener('input', function () { sizeInput(ta); updateSend(); });
    welcome(box);
    wireBell(bell);
    icons();
    return sv;
  }

  /* Customer view on or off: the server decides what the page may hold, so the page is loaded anew, with the chat open. */
  function customerView(on, button, who) {
    if (button) { button.disabled = true; }
    var body = { on: !!on };
    if (who) { body.customer = { id: who.id, name: who.name }; }
    return api('/customer-view', { method: 'POST', body: body, retry: 0, timeout: who ? 90000 : undefined }).then(function () {
      window.location.hash = 'zana-chat';
      window.location.reload();
    }, function (e) {
      if (button) { button.disabled = false; }
      if (!who) { toast(errText(e), 'error'); return false; }
      throw e;
    });
  }

  /* Who looks on (zanaChat.customerOwn): found, picked, and read while the screen is still the person's own. */
  function askCustomer(button) {
    var k = kit();
    if (!CFG.customerOwn || !k || !k.sheet) { customerView(true, button); return; }
    var body = h('div', 'zana-who');
    body.appendChild(h('p', 'zana-mem-intro', t('whoHelp', 'Their own estimates and invoices are read now.')));
    var form = h('form', 'zana-mem-add zana-who-form');
    var name = h('input', 'zana-chats-find');
    name.type = 'text';
    name.maxLength = 120;
    name.placeholder = t('whoName', 'Customer\'s name');
    name.setAttribute('aria-label', t('whoName', 'Customer\'s name'));
    name.setAttribute('autocomplete', 'off');
    name.setAttribute('data-zdz-typed', 'no');   // a look-up: nothing is lost with it
    var find = h('button', 'zdz-btn zdz-btn--primary', t('whoFind', 'Find'));
    find.type = 'submit';
    form.appendChild(name);
    form.appendChild(find);
    body.appendChild(form);
    var status = h('p', 'zana-mem-status');
    status.setAttribute('role', 'status');
    body.appendChild(status);
    var list = h('div', 'zana-who-list');
    body.appendChild(list);
    var asked = 0;
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var typed = (name.value || '').trim();
      if (typed.length < 2) { name.focus(); return; }
      var mine = ++asked;   // the answer to an earlier name never lands under a later one
      list.textContent = '';
      status.textContent = t('loading', 'Loading\u2026');
      api('/customer-view/find', { method: 'POST', body: { name: typed }, retry: 0 }).then(function (r) {
        if (mine !== asked) { return; }
        var who = (r && r.customers) || [];
        status.textContent = who.length ? '' : t('whoNone', 'No customer of that name.');
        who.forEach(function (c) { list.appendChild(one(c)); });
      }, function (e) {
        if (mine === asked) { status.textContent = errText(e); }
      });
    });
    function one(c) {
      var b = btn('zdz-btn zdz-btn--secondary zana-who-one', c.name + (c.city ? ' \u00b7 ' + c.city : ''));
      b.addEventListener('click', function () {
        asked++;
        var all = [].slice.call(list.children).concat([find]);
        all.forEach(function (x) { x.disabled = true; });
        status.textContent = t('whoReading', 'Reading their estimates and invoices\u2026');
        customerView(true, null, c).catch(function (e) {
          all.forEach(function (x) { x.disabled = false; });
          status.textContent = errText(e);
        });
      });
      return b;
    }
    k.sheet({
      title: t('whoTitle', 'Which customer looks on?'),
      body: body,
      actions: [{ label: t('whoSkip', 'Go on without a name'), onClick: function () { asked++; return customerView(true); } }, { label: t('cancel', 'Cancel') }],
    });
    name.focus();
  }
  function isCustomerWord(text) {
    var w = String(CFG.customerWord || '');
    return !!w && text.toLowerCase().replace(/\s+/g, ' ').replace(/^[\s.!]+|[\s.!]+$/g, '') === w;
  }

  function sizeInput(ta) {
    ta.style.height = 'auto';
    ta.style.height = Math.min(ta.scrollHeight, 160) + 'px';
  }
  function updateSend() {
    var ta = document.getElementById('zana-input');
    var b = document.querySelector('#zana-form .zana-send');
    if (b && ta) { b.disabled = !(ta.value || '').trim() && !ready().length; }
  }
  function submitTyped() {
    var ta = document.getElementById('zana-input');
    if (!ta) { return; }
    var text = (ta.value || '').trim();
    if (!text && !picked.length) { return; }
    if (picked.some(function (f) { return f.reading; })) { toast(t('filesWait', 'A file is still being read. Send again in a moment.')); return; }
    if (!text && !ready().length) { return; }
    if (state.sending && waiting.length >= MAX_WAITING) { toast(t('waitingFull', 'Three messages are waiting already. Yours is still in the box.')); return; }
    text = withFiles(text);
    ta.value = '';
    sizeInput(ta);
    updateSend();
    if (state.sending && !isCustomerWord(text)) { waitInLine(text); } else { send(text); }
  }

  /* The empty chat: a line, and the business's starter questions (if it lists any), a few at a time. The ones nothing
     records yet weigh less (zanaChat.promptWeights), so over time they are offered about a quarter as often. */
  function welcome(box) {
    box.textContent = '';
    state.day = '';
    var w = h('div', 'zana-empty');
    w.appendChild(h('p', 'zana-empty-line', t('empty')));
    if (F.favorites) {
      var favs = h('div', 'zana-favs');
      w.appendChild(favs);
      readFavorites().then(function (rows) { if (favs.isConnected !== false) { drawFavorites(favs, rows); } }, function () { /* the starters are enough */ });
    }
    var pool = Array.isArray(CFG.starters) ? CFG.starters.filter(function (q) { return typeof q === 'string' && q.trim(); }) : [];
    if (pool.length && !NO_ASK) {
      var list = h('div', 'zana-starters');
      K.weightedPick(pool, 3, function (q) { return q; }, CFG.promptWeights || {}).forEach(function (q) {
        var b = btn('zana-starter', q);
        b.addEventListener('click', function () { send(q); });
        list.appendChild(b);
      });
      w.appendChild(list);
    }
    if (!CFG.isKiosk && !CFG.customerView && !CFG.privacyView && !CFG.noAi) {
      var cust = btn('zana-customer', null);
      cust.appendChild(icon('presentation'));
      cust.appendChild(h('span', null, t('customerView', 'Show this screen to a customer')));
      cust.addEventListener('click', function () { askCustomer(cust); });
      w.appendChild(cust);
      icons();
    }
    box.appendChild(w);
  }

  function showChat() {
    ensureSubview();
    // The chat takes the screen: a page or document open over the app shell is closed first (its Back entry spent).
    var B = window.Bridge;
    try { if (B && B.docOpen && typeof B.closeDoc === 'function') { B.closeDoc(false); } } catch (e) { /* nothing open */ }
    try { if (B && B.currentApp && typeof B.closeApp === 'function') { B.closeApp(); } } catch (e2) { /* nothing open */ }
    document.querySelectorAll('.sub-view').forEach(function (v) { v.classList.remove('active'); });
    document.querySelectorAll('.bnav .ni').forEach(function (n) { n.classList.remove('active'); });
    var sv = document.getElementById('sv-chat');
    if (sv) { sv.classList.add('active'); }
    document.body.classList.add('zdz-away');   // as the theme's switchView() does: "Install" is Home's and would lie over the message box
    var b = document.querySelector('.ni-chat');
    if (b) { b.classList.add('active'); }
    if (SHARED) { sharedLook(); }
  }

  /* ── the shared device's one chat ──────────────────────────────────────────────────────────────── */

  /**
   * The chat that is open on this device, as the server has it: shown when the page has none yet, and cleared from the page
   * once it was deleted (a day after it was begun, or by "New chat" on another tablet with the same account). It never
   * touches a question being typed or answered.
   */
  function sharedLook() {
    var ta = document.getElementById('zana-input');
    if (state.sending || (ta && ta.value)) { return Promise.resolve(); }
    var was = state.sessionId;
    return api('/sessions').then(function (r) {
      var c = ((r && r.sessions) || [])[0];
      if (state.sending || state.sessionId !== was || (ta && ta.value)) { return; }
      if (c && c.id !== was) { loadSession(c.id); } else if (!c && was) { newChat(false); }
    }, function () { /* the next look, or the next question, sets it right */ });
  }
  /** "New chat" deletes what was said here, so it asks first; with nothing said there is nothing to ask. */
  function sharedNew() {
    var k = kit();
    if (!state.sessionId && !state.sending) { newChat(true); return; }
    var clear = function () {
      return api('/shared-device/clear', { method: 'POST', body: {}, retry: 0 }).then(function () { newChat(true); });
    };
    if (!k || !k.sheet) { clear().catch(function (e) { toast(errText(e), 'error'); }); return; }
    k.sheet({
      title: t('newChat', 'New chat'),
      body: h('p', null, t('sharedNewAsk', 'Start a new chat? What was said here is deleted.')),
      actions: [{ label: t('sharedNewYes', 'Delete and start new'), kind: 'primary', onClick: clear }, { label: t('cancel', 'Cancel') }]
    });
  }

  function setTitle(text) {
    state.title = String(text || '').slice(0, 80);
    var el = document.getElementById('zana-title');
    if (el) { el.textContent = state.title || t('title', 'Chat'); }
  }

  /* ── opening a chat ────────────────────────────────────────────────────────────────────────────── */

  /**
   * The ask bar, a home tile, Messages' "From your chat" and the digest link land here. A session opens that chat; a
   * prompt alone starts a new chat with it (a question asked from elsewhere is its own conversation).
   */
  function open(options) {
    options = options || {};
    showChat();
    var sid = parseInt(options.session, 10) || 0;
    if (sid > 0 && !options.prompt) { loadSession(sid); return; }
    if (options.prompt) {
      var words = String(options.prompt).slice(0, 4000);
      if (state.sending) {
        // a turn is still running: the question waits in the box, never lost and never sent into the wrong chat
        var ta = document.getElementById('zana-input');
        if (ta) { ta.value = words; sizeInput(ta); updateSend(); }
        return;
      }
      if (sid > 0) { state.sessionId = sid; } else if (!SHARED) { newChat(false); }   // the shared device has one chat, and goes on in it
      send(words);
    }
  }

  // The person moves to another chat while an answer is being written: it is saved in its own chat, and this one is free.
  function leaveTurn() {
    state.sending = false;
    state.job = 0;
    keepWaiting();
    updateSend();
  }

  function newChat(focus) {
    leaveTurn();
    state.sessionId = 0;
    state.loadingId = 0;
    setTitle('');
    var box = document.getElementById('zana-messages');
    if (box) { welcome(box); }
    hook('chat', null);
    if (focus) {
      var ta = document.getElementById('zana-input');
      if (ta && !NO_ASK) { try { ta.focus(); } catch (e) { /* not focusable yet */ } }
    }
  }

  function loadSession(id) {
    id = parseInt(id, 10) || 0;
    if (id <= 0) { return; }
    if (state.loadingId === id && state.sessionId === id && Date.now() - state.loadedAt < 2000) { return; }   // the hash and the app shell both ask
    state.loadingId = id;
    state.loadedAt = Date.now();
    state.sessionId = id;
    leaveTurn();
    var load = CFG.privacyView ? ajax('zana_load_session', { session_id: id }) : api('/session/' + id);
    load.then(function (res) {
      var box = document.getElementById('zana-messages');
      if (!box || state.sessionId !== id) { return; }
      box.textContent = '';
      state.day = '';
      if (res && res.title) { setTitle(res.title); }
      var msgs = (res && res.messages) || [];
      msgs.forEach(function (m) {
        appendMsg(m.role, m.body != null ? m.body : m.content, {
          id: m.id || 0, verdict: m.verdict, createdAt: K.parseTime(m.created_at), history: true
        });
      });
      if (!msgs.length) { welcome(box); }
      hook('chat', { id: id, sharing: (res && res.sharing) || null });
      if (res && res.turn) { waitFor(res.turn); }
      scrollEnd(true);
    }).catch(function (e) {
      toast(errText(e), 'error');
    });
  }

  /* ── a turn ────────────────────────────────────────────────────────────────────────────────────── */

  /** The thinking bubble under a question. The turn it stands for holds the lock until its answer is here. */
  function thinking() {
    state.sending = true;
    updateSend();
    var pending = appendMsg('assistant', t('thinking', '…'), { pending: true });
    state.turn = (state.turn || 0) + 1;
    if (pending) { pending.__zanaTurn = state.turn; }
    return pending;
  }

  /* While an answer is written: a few questions that go with the one that was asked. Only when it takes a while, and gone
     as soon as the answer is there or something waits in line. Pressed, one waits like a message that was typed. */
  var WHILE_MS = 4000;
  function offerWhile(asked, pending) {
    var subjects = Array.isArray(CFG.waitQuestions) ? CFG.waitQuestions : [];
    if (!subjects.length || !pending) { return; }
    setTimeout(function () {
      if (!pending.isConnected || !state.sending || pending.__zanaTurn !== state.turn || waiting.length || !pending.classList.contains('zana-pending')) { return; }
      dropWhile();
      var before = [].map.call(pending.parentNode.querySelectorAll('.zana-msg-user'), function (m) { return m.__zanaAsked || ''; });
      var list = K.goesWith(asked, subjects, CFG.starters, before, 3, CFG.promptWeights || {});
      if (!list.length) { return; }
      var w = h('div', 'zana-while');
      w.id = 'zana-while';
      w.appendChild(h('p', 'zana-while-line', t('whileWait', 'While you wait')));
      list.forEach(function (q) {
        var b = btn('zana-starter zana-while-one', q);
        b.addEventListener('click', function () { dropWhile(); send(q); });
        w.appendChild(b);
      });
      var box = pending.parentNode;
      var atEnd = box.scrollHeight - box.scrollTop - box.clientHeight < 160;
      box.insertBefore(w, pending.nextSibling);
      if (atEnd) { scrollEnd(true); }   // somebody who reads further up is not moved
    }, WHILE_MS);
  }
  function dropWhile() {
    var w = document.getElementById('zana-while');
    if (w) { w.remove(); }
  }

  /** A chat opened again whose last question has no answer yet: its turn is still running on the server, or it failed. */
  function waitFor(job) {
    var pending = thinking();
    watchAway(job);
    canStop(job, pending);
    pollTurn(job, pending, Date.now(), { limit: MAX_POLL_MS, extendedFor: 1 });
  }

  /* ── stopping an answer, and the messages that wait for it ── */

  /** The Stop button under the thinking bubble: only on a turn that runs in the background, where it can be reached. */
  function canStop(job, pending) {
    state.job = job;
    if (pending) { pending.__zanaJob = job; stopRow(pending); }
  }
  function stopRow(pending) {
    if (!pending.__zanaJob || CFG.privacyView) { return; }
    var row = h('div', 'zana-stop-row');
    var b = btn('zdz-btn zdz-btn--secondary zdz-btn--sm zana-stop', t('stop', 'Stop'), t('stopAnswer', 'Stop this answer'));
    b.addEventListener('click', function () { stopTurn(pending, b); });
    row.appendChild(b);
    pending.appendChild(row);
  }
  function stopTurn(pending, b) {
    var job = pending.__zanaJob;
    if (!job || pending.__zanaStopping) { return; }
    pending.__zanaStopping = true;
    b.disabled = true;
    api('/turn/' + job + '/stop', { method: 'POST', body: {}, retry: 0 }).then(function (r) {
      if (r && r.stopped) {
        if (away.job === job) { endAway(); }
        finish(pending, r.answer || t('stopped', 'Stopped.'), { verdict: 'ok', createdAt: Date.now() }, r);
        return;
      }
      pending.__zanaStopping = false;   // it had ended already: its answer is on its way here
    }, function (e) {
      pending.__zanaStopping = false;
      var again = pending.querySelector('.zana-stop');
      if (again) { again.disabled = false; }
      toast(errText(e), 'error');
    });
  }

  /** A message typed while an answer is being written: shown as waiting, sent when the answer is there. */
  function waitInLine(text) {
    var box = document.getElementById('zana-messages');
    if (!box) { return; }
    var el = h('div', 'zana-msg zana-msg-user zana-waiting');
    dropWhile();
    var words = splitFiles(text);
    el.appendChild(h('div', 'zana-waiting-text', words.words));
    fileNames(el, words.files);
    var foot = h('div', 'zana-waiting-foot');
    foot.appendChild(h('span', null, t('waiting', 'Waiting for the answer above')));
    var item = { text: text, el: el };
    var back = btn('zdz-btn zdz-btn--quiet zdz-btn--sm zana-waiting-back', t('waitingBack', 'Take back'));
    back.addEventListener('click', function () {
      if (waiting.indexOf(item) < 0) { return; }
      waiting = waiting.filter(function (x) { return x !== item; });
      el.remove();
      intoBox([text]);
    });
    foot.appendChild(back);
    el.appendChild(foot);
    box.appendChild(el);
    waiting.push(item);
    scrollEnd(true);
  }
  /** The next waiting message goes, now that the answer before it is here. */
  function sendNext() {
    if (state.sending || !waiting.length) { return; }
    var item = waiting.shift();
    item.el.remove();
    send(item.text);
  }
  /** Words given back to the box, under whatever is typed there already: nothing typed is lost. */
  function intoBox(words) {
    var ta = document.getElementById('zana-input');
    if (!ta || !words.length) { return; }
    words = words.map(function (w) {
      var s = splitFiles(w);
      s.files.forEach(function (f) { if (picked.length < MAX_FILES) { picked.push({ id: f.id, name: f.name }); } });
      return s.words;
    });
    drawPicked();
    ta.value = [(ta.value || '').trim()].concat(words).filter(Boolean).join('\n');
    sizeInput(ta);
    updateSend();
  }
  /** Another chat is opened, or no answer came: what waits is not sent somewhere else, it goes back to the box. */
  function keepWaiting() {
    if (!waiting.length) { return; }
    var words = waiting.map(function (x) { x.el.remove(); return x.text; });
    waiting = [];
    intoBox(words);
    toast(t('waitingKept', 'Your waiting message is back in the box.'));
  }

  function send(text) {
    if (NO_ASK) { return; }
    text = String(text || '').trim();
    if (!text) { return; }
    if (isCustomerWord(text)) {   // never shown, never sent
      if (CFG.customerView) { customerView(false); } else { askCustomer(null); }
      return;
    }
    if (state.sending) {
      if (waiting.length >= MAX_WAITING) { intoBox([text]); } else { waitInLine(text); }
      return;
    }
    var box = document.getElementById('zana-messages');
    var empty = box && box.querySelector('.zana-empty');
    if (empty) { empty.remove(); }
    if (!state.sessionId) { setTitle((typed(text) || t('untitled', 'Chat')).slice(0, 60)); }
    var mine = appendMsg('user', text, { createdAt: Date.now() });
    if (mine) { mine.__zanaAsked = typed(text); }
    var pending = thinking();
    offerWhile(typed(text), pending);
    // The async road (enqueue, then ask about the turn) so a slow turn cannot time out at the gateway; the
    // synchronous route whenever that is off or fails. A Privacy View account uses admin-ajax.
    if (CFG.privacyView) {
      sendAjax(text, pending);
    } else if (CFG.async) {
      sendAsync(text, pending);
    } else {
      sendSync(text, pending);
    }
  }

  /**
   * The answer replaces the thinking bubble and the lock is released. When the person moved to another chat while the
   * turn ran (its bubble is gone), the answer is not drawn here: it is saved in its own chat, which shows it when opened.
   */
  function release(pending) {
    // only the turn that holds the lock releases it (an older turn ending late never frees a newer one's)
    if (!pending || pending.__zanaTurn === state.turn) { state.sending = false; state.job = 0; updateSend(); }
  }
  function finish(pending, body, meta, r) {
    release(pending);
    if (!pending || !pending.isConnected) { return; }
    dropWhile();
    var before = state.sessionId;
    if (r) { afterAnswer(r); }
    if (SHARED && before && state.sessionId !== before) {   // the chat before was deleted meanwhile: only the new one is shown
      loadSession(state.sessionId);
      return;
    }
    var after = pending.nextSibling;
    pending.parentNode.removeChild(pending);
    meta = meta || {};
    meta.fresh = true;
    meta.before = after;   // above the messages that wait
    appendMsg('assistant', body, meta);
    answerArrived();
    sendNext();
  }

  // Answers the server works out by rule from the business's own records, with no model call.
  var INSTANT_ROUTES = ['hours', 'app_read', 'ledger', 'quick'];
  function metaOf(r) {
    r = r || {};
    return {
      verdict: r.verdict,
      id: parseInt(r.message_id, 10) || 0,
      createdAt: K.parseTime(r.created_at) || Date.now(),
      instant: r.instant === true || INSTANT_ROUTES.indexOf(String(r.route || '')) !== -1
    };
  }
  function afterAnswer(r) {
    if (r && r.session_id) { state.sessionId = parseInt(r.session_id, 10) || state.sessionId; }
    if (r && r.title) { setTitle(r.title); }
  }

  function sendSync(text, pending) {
    api('/chat', {
      method: 'POST',
      body: asked(text),
      timeout: MAX_POLL_MS
    }).then(function (res) {
      finish(pending, (res && (res.answer || res.error)) || t('error', '…'), metaOf(res), res);
    }).catch(function (e) {
      finish(pending, errText(e), { verdict: 'refuse' });
    });
  }

  function sendAjax(text, pending) {
    ajax('zana_send_message', { message: text, session_id: state.sessionId || 0 }).then(function (res) {
      finish(pending, (res && (res.answer || res.message || res.response)) || t('error', '…'), metaOf(res), res);
    }).catch(function (e) {
      finish(pending, errText(e), { verdict: 'refuse' });
    });
  }

  // Enqueue, then ask about the turn. An answer the server worked out at once from stored data comes back in the
  // enqueue reply itself (no job): it is drawn right away.
  function sendAsync(text, pending) {
    api('/chat/enqueue', {
      method: 'POST',
      body: asked(text)
    }).then(function (res) {
      if (res && !res.job && (res.answer || res.response)) {
        return finish(pending, res.answer || res.response, metaOf(res), res);
      }
      if (!res || res.ok === false || !res.job) { return sendSync(text, pending); }
      watchAway(res.job);
      if (pending.isConnected) { canStop(res.job, pending); }
      pollTurn(res.job, pending, Date.now(), { limit: MAX_POLL_MS, extendedFor: 1 });
    }).catch(function () {
      sendSync(text, pending);
    });
  }

  /**
   * A turn still running when the person leaves the app: the server is asked to push "your answer is ready" when it
   * ends (only when this device receives the chat's answers); coming back before it ends takes the request back.
   */
  var away = { job: 0, asked: false, fn: null };
  function watchAway(job) {
    endAway();
    if (!F.notify || !job) { return; }
    away.job = job;
    away.fn = function () {
      if (!away.job) { return; }
      var want = !!document.hidden;
      if (want === away.asked || (want && !state.pushOn)) { return; }
      away.asked = want;
      api('/turn/' + away.job + '/notify', { method: 'POST', body: { notify: want }, retry: 0 }).catch(function () { /* the answer still shows here */ });
    };
    document.addEventListener('visibilitychange', away.fn);
  }
  function endAway() {
    if (away.fn) { document.removeEventListener('visibilitychange', away.fn); }
    away = { job: 0, asked: false, fn: null };
  }

  function pollTurn(job, pending, startedAt, budget) {
    var every = POLL_MS;
    if (!pending || !pending.isConnected) {
      // the person opened another chat: this turn's answer is saved in its own chat
      if (away.job === job) { endAway(); }
      release(pending);
      return;
    }
    api('/turn/' + job).then(function (res) {
      if (!pending.isConnected || pending.__zanaStopping) { return pending.isConnected ? setTimeout(function () { pollTurn(job, pending, startedAt, budget); }, every) : release(pending); }
      if (!res || res.ok === false) {
        return finish(pending, t('error', '…'), { verdict: 'refuse' });
      }
      var r = res.result || {};
      // a turn the server carried into a fresh request earns more time
      if (typeof res.attempt === 'number' || typeof r.attempt === 'number') {
        budget = K.pollLimit(MAX_POLL_MS, res.attempt || r.attempt, budget.extendedFor);
      }
      if (res.status === 'done' || res.status === 'error' || res.status === 'stopped') {
        if (away.job === job) { away.asked = false; endAway(); }
        return finish(pending, r.answer || res.error || (res.status === 'stopped' ? t('stopped', 'Stopped.') : t('error', '…')), metaOf(r), r);
      }
      drawPartial(pending, res.partial);
      if (Date.now() - startedAt > budget.limit) { return stopPolling(pending); }
      setTimeout(function () { pollTurn(job, pending, startedAt, budget); }, every);
    }).catch(function () {
      if (Date.now() - startedAt > budget.limit) { return stopPolling(pending); }
      setTimeout(function () { pollTurn(job, pending, startedAt, budget); }, every);
    });
  }

  /**
   * What the answer says so far, in the thinking bubble, with a line that says it is still being written. Drawn again
   * only when there is more of it. aria-busy keeps a screen reader waiting for the finished answer, which is a message
   * of its own.
   */
  function drawPartial(pending, text) {
    if (!text || typeof text !== 'string' || !pending || pending.__zanaPartial === text) { return; }
    pending.__zanaPartial = text;
    pending.setAttribute('aria-busy', 'true');
    pending.classList.add('zana-streaming');
    fillAnswer(pending, text, { partial: true });
    pending.appendChild(h('div', 'zana-writing', t('writing', 'Still writing…')));
    stopRow(pending);
    scrollEnd();
  }

  // The time is up: the turn is still running on the server and will be saved in this chat, so say so and stop.
  function stopPolling(pending) {
    endAway();
    release(pending);
    dropWhile();
    if (pending) {
      pending.classList.remove('zana-pending', 'zana-streaming');
      pending.removeAttribute('aria-busy');
      pending.textContent = t('timeout', '…');
    }
    keepWaiting();
  }

  /* An answer that arrives while the app is in the background: the tab's title says so until it is looked at. */
  function answerArrived() {
    if (!document.hidden || state.flash) { return; }
    var orig = document.title;
    var on = false;
    var word = t('answerReady', 'Answer ready');
    state.flash = setInterval(function () {
      on = !on;
      document.title = on ? '● ' + word : orig;
    }, 1200);
    var stop = function () {
      if (document.hidden) { return; }
      clearInterval(state.flash);
      state.flash = null;
      document.title = orig;
      document.removeEventListener('visibilitychange', stop);
    };
    document.addEventListener('visibilitychange', stop);
  }

  /* ── drawing a message ─────────────────────────────────────────────────────────────────────────── */

  function scrollEnd(force) {
    var box = document.getElementById('zana-messages');
    if (!box) { return; }
    var near = box.scrollHeight - box.scrollTop - box.clientHeight < 160;
    if (force || near) { box.scrollTop = box.scrollHeight; }
  }

  function appendMsg(role, body, meta) {
    var box = document.getElementById('zana-messages');
    if (!box) { return null; }
    meta = meta || {};
    var empty = box.querySelector('.zana-empty');
    if (empty) { empty.remove(); }
    var mine = role !== 'assistant';
    var msg = h('div', 'zana-msg zana-msg-' + (mine ? 'user' : 'assistant') + (meta.pending ? ' zana-pending' : ''));
    if (meta.id) { msg.setAttribute('data-message-id', String(meta.id)); }
    if (mine || meta.pending) {
      userWords(msg, String(body || ''));
      if (mine) { footOf(msg, String(body || ''), meta); }
    } else {
      fillAnswer(msg, String(body || ''), meta);
    }
    if (!meta.pending && meta.createdAt) { dayLine(box, meta.createdAt, meta.before); }
    if (meta.before && meta.before.parentNode === box) { box.insertBefore(msg, meta.before); } else { box.appendChild(msg); }
    scrollEnd(!meta.history || mine);
    return msg;
  }

  /** What the person typed, without what an app's card shared with it (its fence and the words around it are for the model). */
  function typed(body) {
    body = splitFiles(body).words;
    var at = body.indexOf('ZDZ-DATA-START');
    return at < 0 ? body : body.slice(0, at).trim();
  }

  /* ── files with a question ── */

  /** A question and the files its last line names ([ZANA_FILES:12|prices.csv;13|notes.md], as the server keeps them). */
  function splitFiles(body) {
    body = String(body || '');
    var m = /\s*\[ZANA_FILES:([^\]\n]*)\]/.exec(body);
    if (!m) { return { words: body, files: [] }; }
    return {
      words: body.slice(0, m.index) + body.slice(m.index + m[0].length),
      files: m[1].split(';').map(function (x) { var i = x.indexOf('|'); return { id: parseInt(x, 10) || 0, name: i < 0 ? '' : x.slice(i + 1) }; }).filter(function (f) { return f.id > 0 && f.name; })
    };
  }
  /** What the server is sent for a question: its words, and its files by number. */
  function asked(text) {
    var s = splitFiles(text);
    var out = { message: s.words, session_id: state.sessionId || 0 };
    if (s.files.length) { out.files = s.files.map(function (f) { return f.id; }); }
    return out;
  }
  function ready() { return picked.filter(function (f) { return f.id; }); }
  /** The words with the picked files named at their end; the files are then the question's. */
  function withFiles(text) {
    var got = ready();
    if (!got.length) { return text; }
    picked = [];
    drawPicked();
    return (text || (got.length > 1 ? t('filesAsk', 'What do these files say?') : t('fileAsk', 'What does this file say?'))) +
      '\n\n[ZANA_FILES:' + got.map(function (f) { return f.id + '|' + f.name; }).join(';') + ']';
  }
  function fileNames(host, files) {
    if (!files.length) { return; }
    var list = h('ul', 'zana-files');
    list.setAttribute('aria-label', t('filesOf', 'Files with this question'));
    files.forEach(function (f) { var li = h('li', 'zana-file'); li.appendChild(icon('paperclip')); li.appendChild(h('span', 'zana-file-name', f.name)); list.appendChild(li); });
    host.appendChild(list);
  }

  /** The button that adds files, and the row that shows them until the question goes. Each is read by the server at once. */
  function filePicker(form) {
    var row = h('ul', 'zana-files zana-picked');
    row.id = 'zana-picked';
    row.hidden = true;
    row.setAttribute('aria-live', 'polite');
    var inp = document.createElement('input');
    inp.type = 'file';
    inp.id = 'zana-file-input';
    inp.multiple = true;
    inp.accept = CFG.fileTypes || '';
    inp.hidden = true;
    inp.addEventListener('change', function () {
      Array.prototype.slice.call(inp.files || []).forEach(addFile);
      inp.value = '';   // the same file can be picked again
    });
    var b = btn('zana-attach', null, t('addFiles', 'Add files'));
    b.title = t('addFiles', 'Add files');
    b.appendChild(icon('paperclip'));
    b.addEventListener('click', function () { inp.click(); });
    form.appendChild(inp);
    form.appendChild(b);
    return row;
  }
  function addFile(file) {
    if (picked.length >= MAX_FILES) { toast(t('filesMax', 'Five files at most with one question.'), 'error'); return; }
    if (file.size > MAX_FILE) { toast(file.name + ': ' + t('fileTooBig', 'A file may have at most 5 MB.'), 'error'); return; }
    var one = { id: 0, name: file.name, reading: true };
    picked.push(one);
    drawPicked();
    var form = new FormData();
    form.append('file', file);
    api('/files', { method: 'POST', body: form, retry: 0, timeout: 120000 }).then(function (r) {
      one.reading = false;
      if (!r || !r.file) { throw new Error(t('notDone', 'That did not go through.')); }
      one.id = r.file.id;
      one.name = r.file.name;
      if (picked.indexOf(one) < 0) { dropFile(one); }   // taken off while it was on its way
      drawPicked();
    }).catch(function (e) {
      var there = picked.indexOf(one) >= 0;
      picked = picked.filter(function (x) { return x !== one; });
      drawPicked();
      if (there) { toast(file.name + ': ' + errText(e), 'error'); }
    });
  }
  function dropFile(f) { if (f.id) { api('/files/' + f.id, { method: 'DELETE', retry: 0 }).catch(function () { /* it goes by itself in time */ }); } }
  function drawPicked() {
    var row = document.getElementById('zana-picked');
    if (!row) { return; }
    row.textContent = '';
    row.hidden = !picked.length;
    picked.forEach(function (f) {
      var li = h('li', 'zana-file' + (f.reading ? ' zana-file-reading' : ''));
      li.appendChild(icon('paperclip'));
      li.appendChild(h('span', 'zana-file-name', f.name));
      if (f.reading) { li.appendChild(h('span', 'zana-file-state', t('fileReading', 'Reading…'))); }
      var x = btn('zana-file-x', null, t('fileRemove', 'Take this file off') + ': ' + f.name);
      x.appendChild(icon('x'));
      x.addEventListener('click', function () {
        picked = picked.filter(function (y) { return y !== f; });
        dropFile(f);
        drawPicked();
      });
      li.appendChild(x);
      row.appendChild(li);
    });
    updateSend();
    icons();
    scrollEnd();   // the row takes room from the chat: what was at its end stays in sight
  }

  /** The person's own message: their words, and what they shared from a card folded under them, to look at when they like. */
  function userWords(msg, body) {
    var words = typed(body);
    var given = splitFiles(body);
    msg.textContent = words;
    fileNames(msg, given.files);
    body = given.words;
    if (words === body) { return; }
    var shared = body.slice(body.indexOf('ZDZ-DATA-START')).replace(/^ZDZ-DATA-START[^\n]*\n?/, '').replace(/\s*ZDZ-DATA-END\s*$/, '');
    var name = /^Widget: (.+)$/m.exec(shared);
    var box = h('details', 'zana-shared');
    box.appendChild(h('summary', null, t('sharedCard', 'Shared with the question: %s').replace('%s', name ? name[1] : t('sharedApp', 'a card'))));
    box.appendChild(h('div', null, shared));
    msg.appendChild(box);
  }

  /** Draw an answer's words and cards into msg (again, for a partial answer that grows). */
  function fillAnswer(msg, body, meta) {
    meta = meta || {};
    msg.textContent = '';
    var x = K.extractCards(body, window.location.origin, CFG.sitePages);
    var content = h('div', 'zana-msg-body');
    var ctx = { cards: x.cards, docs: x.docs, meta: meta, msg: msg };
    K.parseBlocks(x.text).forEach(function (b) { var n = block(b, ctx); if (n) { content.appendChild(n); } });
    msg.appendChild(content);
    if (meta.partial) { return; }
    // the server's word for how the checks went is for code: the person reads a plain mark, or none
    var held = String(meta.verdict || '');
    var mark = /^[a-z]+$/.test(held) ? t('verdict_' + held) : '';
    if (mark) { msg.appendChild(h('span', 'zana-verdict zana-verdict-' + held, mark)); }
    // An answer worked out by code from the business's own records: say so, so its speed reads as intended. Only when
    // it arrives, never on a reload.
    if (meta.instant && meta.fresh) { msg.appendChild(h('div', 'zana-instant', t('instant', '⚡ Instant · worked out from your records, no Ai step'))); }
    msg.appendChild(actionsRow(body, meta));
    // Address links, last, over the answer's own words (never inside a draft or a card).
    try { linkifyAddresses(content); } catch (e) { /* the words stay as they are */ }
  }

  /** Words from the server with the cards in them, drawn into a place of their own (a Confirm card under an estimate). */
  function drawWords(host, body) {
    var x = K.extractCards(body, window.location.origin, CFG.sitePages);
    var ctx = { cards: x.cards, docs: x.docs, meta: { fresh: true, createdAt: Date.now() }, msg: host };
    host.textContent = '';
    K.parseBlocks(x.text).forEach(function (b) { var n = block(b, ctx); if (n) { host.appendChild(n); } });
    scrollEnd();
  }

  /* ── when it was said ── */

  function timeWords(ms) {
    if (Date.now() - ms < 60000) { return t('justNow', 'Just now'); }
    return new Date(ms).toLocaleTimeString(CFG.locale || undefined, { hour: 'numeric', minute: '2-digit' });
  }
  function dayWords(ms) {
    var d = new Date(ms), now = new Date();
    var days = Math.round((new Date(now.getFullYear(), now.getMonth(), now.getDate()) - new Date(d.getFullYear(), d.getMonth(), d.getDate())) / 86400000);
    if (days === 0) { return t('today', 'Today'); }
    if (days === 1) { return t('yesterday', 'Yesterday'); }
    var how = { weekday: 'short', month: 'short', day: 'numeric' };
    if (d.getFullYear() !== now.getFullYear()) { how.year = 'numeric'; }
    return d.toLocaleDateString(CFG.locale || undefined, how);
  }
  /** The day and the time: "Yesterday, 2:10 PM"; "Just now" for a minute. */
  function whenWords(ms) {
    return Date.now() - ms < 60000 ? timeWords(ms) : dayWords(ms) + ', ' + timeWords(ms);
  }
  /** The time under a message; "Just now" becomes the time once a minute has gone by (tick). */
  function timeNode(ms) {
    var n = document.createElement('time');
    n.className = 'zana-time';
    n.textContent = timeWords(ms);
    n.setAttribute('datetime', new Date(ms).toISOString());
    if (Date.now() - ms < 60000) { fresh.push({ el: n, at: ms }); if (!ticking) { ticking = setInterval(tick, 15000); } }
    return n;
  }
  var fresh = [], ticking = null;
  function tick() {
    fresh = fresh.filter(function (x) {
      if (x.el.isConnected === false) { return false; }
      x.el.textContent = timeWords(x.at);
      return Date.now() - x.at < 60000;
    });
    if (!fresh.length) { clearInterval(ticking); ticking = null; }
  }
  /** A line with the day, where a chat goes on to another day. */
  function dayLine(box, ms, before) {
    var d = new Date(ms), key = d.getFullYear() + '-' + d.getMonth() + '-' + d.getDate();
    if (key === state.day) { return; }
    state.day = key;
    var line = h('div', 'zana-day');
    line.appendChild(h('span', null, dayWords(ms)));
    if (before && before.parentNode === box) { box.insertBefore(line, before); } else { box.appendChild(line); }
  }

  /** Under the person's own message: its time, and a star that keeps the question. */
  function footOf(msg, body, meta) {
    var words = typed(body);
    if (!meta.createdAt && !F.favorites) { return; }
    var foot = h('div', 'zana-msg-foot');
    if (F.favorites && words) { foot.appendChild(starFor(words)); }
    if (meta.createdAt) { foot.appendChild(timeNode(meta.createdAt)); }
    msg.appendChild(foot);
  }

  /* ── favorite questions ── */

  var readingFavorites = null;   // one read for all who ask at once
  function readFavorites() {
    if (favorites) { return Promise.resolve(favorites); }
    if (!readingFavorites) {
      readingFavorites = api('/favorites').then(function (r) {
        readingFavorites = null;
        if (!favorites) { favorites = (r && r.favorites) || []; }
        return favorites;
      }, function (e) { readingFavorites = null; throw e; });
    }
    return readingFavorites;
  }
  function favoriteOf(words) {
    var w = String(words).replace(/\s+/g, ' ').trim().slice(0, 200).toLowerCase();
    return (favorites || []).filter(function (f) { return String(f.text).toLowerCase() === w; })[0] || null;
  }
  function starFor(words) {
    var b = btn('zana-star', null);
    var paint = function () {
      var on = !!favoriteOf(words);
      b.textContent = '';
      b.appendChild(icon('star'));
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
      var label = on ? t('favoriteOff', 'Remove from favorite questions') : t('favoriteOn', 'Keep as a favorite question');
      b.setAttribute('aria-label', label);
      b.title = label;
      icons();
    };
    paint();
    readFavorites().then(paint, function () { /* the star stays empty */ });
    b.addEventListener('click', function () {
      if (b.disabled) { return; }
      b.disabled = true;
      var had = favoriteOf(words);
      var work = had ? dropFavorite(had) : api('/favorites', { method: 'POST', body: { text: words }, retry: 0 }).then(function (r) {
        if (r && r.favorite && !(favorites || []).some(function (f) { return f.id === r.favorite.id; })) { favorites = (favorites || []).concat([r.favorite]).slice(-20); }
      });
      work.then(function () { b.disabled = false; paint(); }, function (e) { b.disabled = false; toast(errText(e), 'error'); });
    });
    return b;
  }
  function dropFavorite(f) {
    return api('/favorites/' + f.id, { method: 'DELETE', retry: 0 }).then(function () {
      favorites = (favorites || []).filter(function (x) { return x.id !== f.id; });
    });
  }
  /** The person's favorite questions over an empty chat, the newest first: three, and all of them on a press. */
  function drawFavorites(host, rows) {
    host.textContent = '';
    if (!rows.length) { return; }
    var list = h('div', 'zana-starters zana-fav-list');
    var newest = rows.slice().reverse();
    var draw = function (n) {
      list.textContent = '';
      newest.slice(0, n).forEach(function (f) {
        var b = btn('zana-starter zana-fav', f.text);
        b.addEventListener('click', function () { send(f.text); });
        list.appendChild(b);
      });
      if (newest.length > 3) {
        var all = n > 3;
        var more = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', all ? t('favoritesFewer', 'Show fewer') : t('favoritesAll', 'Show all %d').replace('%d', String(newest.length)));
        more.addEventListener('click', function () { draw(all ? 3 : newest.length); });
        list.appendChild(more);
      }
    };
    draw(3);
    host.appendChild(list);
  }
  function openFavorites() {
    var k = kit();
    if (!k || !k.sheet) { return; }
    var body = h('div', 'zana-fav-sheet');
    var list = h('ul', 'zana-mem-list');
    list.appendChild(h('li', 'zana-mem-empty', t('loading', 'Loading…')));
    body.appendChild(list);
    var sh = k.sheet({ title: t('favorites', 'Favorite questions'), body: body, actions: [{ label: t('close', 'Close') }] });
    var draw = function () {
      list.textContent = '';
      if (!favorites.length) { list.appendChild(h('li', 'zana-mem-empty', t('favoritesNone', 'None yet. Press the star under a question of yours to keep it here.'))); return; }
      favorites.slice().reverse().forEach(function (f) {
        var li = h('li', 'zana-fav-row');
        var ask = btn('zana-chat-row', f.text);
        ask.addEventListener('click', function () { sh.close('action'); send(f.text); });
        li.appendChild(ask);
        var del = btn('zdz-btn zdz-btn--secondary zana-mem-del', t('memDelete', 'Delete'), t('favoriteOff', 'Remove from favorite questions'));
        del.addEventListener('click', function () {
          var work = dropFavorite(f).then(draw, function (e) { toast(errText(e), 'error'); });
          if (k.busy) { k.busy(del, work); }
        });
        li.appendChild(del);
        list.appendChild(li);
      });
    };
    readFavorites().then(draw, function (e) { list.textContent = ''; list.appendChild(h('li', 'zana-mem-empty', errText(e))); });
  }

  function actionsRow(body, meta) {
    var row = h('div', 'zana-msg-actions');
    var copy = btn('zdz-btn zdz-btn--quiet zdz-btn--sm zana-act', t('copy', 'Copy'));
    copy.addEventListener('click', function () {
      var text = K.plainText(body);
      var done = function () { copy.textContent = t('copied', 'Copied'); setTimeout(function () { copy.textContent = t('copy', 'Copy'); }, 2000); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(done, function () { toast(t('copyFailed', 'Copy did not work here.'), 'error'); });
      }
    });
    row.appendChild(copy);
    if (meta && meta.createdAt) { row.appendChild(timeNode(meta.createdAt)); }
    return row;
  }

  /* ── markdown blocks to DOM ────────────────────────────────────────────────────────────────────── */

  function block(b, ctx) {
    var n, i;
    switch (b.t) {
      case 'p':
        n = h('p');
        b.lines.forEach(function (line, k) { if (k) { n.appendChild(document.createElement('br')); } inlineInto(n, line, ctx); });
        return n;
      case 'h':
        n = h('h' + Math.min(6, Math.max(3, b.level + 2)), 'zana-h');
        inlineInto(n, b.c, ctx);
        return n;
      case 'ul':
      case 'ol':
        n = document.createElement(b.t);
        if (b.t === 'ol' && b.start > 1) { n.setAttribute('start', String(b.start)); }
        b.items.forEach(function (it) { var li = document.createElement('li'); inlineInto(li, it, ctx); n.appendChild(li); });
        return n;
      case 'code':
        n = document.createElement('pre');
        n.appendChild(h('code', null, b.v));
        return n;
      case 'quote':
        n = document.createElement('blockquote');
        b.blocks.forEach(function (x) { var c = block(x, ctx); if (c) { n.appendChild(c); } });
        return n;
      case 'hr':
        return document.createElement('hr');
      case 'table':
        var wrap = h('div', 'zana-table-wrap');
        var tbl = document.createElement('table');
        var thead = document.createElement('thead');
        var tr = document.createElement('tr');
        b.head.forEach(function (c, k) { var th = document.createElement('th'); if (b.align[k]) { th.style.textAlign = b.align[k]; } inlineInto(th, c, ctx); tr.appendChild(th); });
        thead.appendChild(tr);
        tbl.appendChild(thead);
        var tb = document.createElement('tbody');
        // a "#1001" in a column headed Invoice or Estimate opens that document under its row
        var kinds = K.tableDocKinds(b.head.map(K.inlineText));
        b.rows.forEach(function (row) {
          var r = document.createElement('tr');
          for (i = 0; i < b.head.length; i++) {
            var td = document.createElement('td');
            if (b.align[i]) { td.style.textAlign = b.align[i]; }
            var cellText = K.inlineText(row[i] || []).trim();
            if (cellText.length <= 18) { td.className = 'zana-td-short'; }   // a date, a name, or an amount stays on one line; the table is moved sideways instead
            var ref = kinds[i] && /^#[\p{L}\p{N}./_:-]{1,40}$/u.test(cellText) ? K.docRef(cellText, kinds[i]) : null;
            if (ref) { td.appendChild(docOpener({ kind: ref.kind, number: ref.number, text: cellText })); } else { inlineInto(td, row[i] || [], ctx); }
            r.appendChild(td);
          }
          tb.appendChild(r);
        });
        tbl.appendChild(tb);
        wrap.appendChild(tbl);
        return wrap;
      case 'card':
        return card(ctx.cards[b.i], ctx);
    }
    return null;
  }

  function inlineInto(parent, toks, ctx) {
    (toks || []).forEach(function (tk) {
      var n;
      switch (tk.t) {
        case 'text': parent.appendChild(document.createTextNode(tk.v)); return;
        case 'br': parent.appendChild(document.createElement('br')); return;
        case 'strong': n = document.createElement('strong'); inlineInto(n, tk.c, ctx); parent.appendChild(n); return;
        case 'em': n = document.createElement('em'); inlineInto(n, tk.c, ctx); parent.appendChild(n); return;
        case 'del': n = document.createElement('del'); inlineInto(n, tk.c, ctx); parent.appendChild(n); return;
        case 'code': parent.appendChild(h('code', null, tk.v)); return;
        case 'chg': parent.appendChild(h('span', 'zana-chg zana-chg-' + tk.dir, tk.v)); return;
        case 'link': parent.appendChild(link(tk, ctx)); return;
        case 'doc': parent.appendChild(docOpener(ctx.docs[tk.i], ctx.meta)); return;
      }
    });
  }

  /**
   * A link in an answer. A page of this site (a document in the library, a project page) opens in the app's document
   * layer, where the app's sign-in holds; anything else opens in a new tab. The address was checked by the helpers
   * (https, mailto, tel, or this site only).
   */
  function link(tk, ctx) {
    var a = document.createElement('a');
    a.setAttribute('href', tk.href);
    inlineInto(a, tk.c, ctx);
    var chat = /^#zana-session=(\d+)$/.exec(tk.href);
    if (chat) {
      a.className = 'zana-link';
      a.addEventListener('click', function (e) { e.preventDefault(); setTitle(a.textContent || ''); loadSession(chat[1]); });
      return a;
    }
    var site = K.safeSiteUrl(tk.href, window.location.origin);
    if (site) {
      a.className = K.isVaultHref(tk.href, window.location.origin) ? 'zana-link zana-vault-link' : 'zana-link';
      a.addEventListener('click', function (e) {
        if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || (typeof e.button === 'number' && e.button !== 0)) { return; }
        var B = window.Bridge;
        if (B && typeof B.openDoc === 'function') {
          e.preventDefault();
          if (!B.openDoc(site, (a.textContent || '').slice(0, 80))) { window.open(site, '_blank', 'noopener'); }
        }
      });
    } else if (/^https:/i.test(tk.href)) {
      a.setAttribute('target', '_blank');
      a.setAttribute('rel', 'noopener nofollow');
    }
    return a;
  }

  /* ── cards ─────────────────────────────────────────────────────────────────────────────────────── */

  function card(c, ctx) {
    if (!c) { return null; }
    var n = null;
    try {
      if (c.k === 'confirm') { n = confirmCard(c.id, ctx.meta, c.app); }
      else if (c.k === 'dm' || c.k === 'post') { n = draftCard(c, ctx.meta); }
      else if (c.k === 'email') { n = emailCard(c); }
      else if (c.k === 'chips') { n = chipsCard(c.items); }
      else if (c.k === 'page') { n = pageCard(c, ctx.meta); }
      else if (window.ZanaCards && typeof window.ZanaCards[c.k] === 'function') { n = window.ZanaCards[c.k](c, ctx); }   // a card another script of this app draws
    } catch (e) {
      // A card the browser cannot build (an email draft whose words will not go into a mail link) is shown as its
      // words, and the answer's other cards still draw.
      n = (c.k === 'email') ? wordsCard(c) : null;
    }
    if (n) { n.setAttribute('data-no-linkify', '1'); }
    if (n) { hook('card', n, c, ctx.meta); }
    return n;
  }

  /** An email draft as its words only (no button): To, Subject and the text, each as plain text. */
  function wordsCard(c) {
    var box = h('div', 'zana-card zana-email-card');
    if (c.to) { box.appendChild(h('div', 'zana-email-line', t('emailTo', 'To') + ': ' + c.to)); }
    if (c.subject) { box.appendChild(h('div', 'zana-email-line', t('emailSubject', 'Subject') + ': ' + c.subject)); }
    box.appendChild(h('div', 'zana-draft-body', c.body));
    return box;
  }

  function settledLine(ok, msg) {
    var d = h('div', 'zana-card-done ' + (ok ? 'is-ok' : 'is-bad'), (ok ? '✓ ' : '⚠️ ') + String(msg || (ok ? t('done', 'Done.') : t('notDone', 'That did not go through.'))));
    d.setAttribute('role', 'status');
    return d;
  }

  /**
   * A held change. Nothing has happened until the person presses Confirm; Confirm runs it once (the server claims the
   * hold before it runs anything; the page keeps the press's state, so a redraw of the same answer never offers it
   * again). A card older than the hold's life is drawn as expired. app: the app where the person can finish it themselves
   * ("Open in Email"). Privacy View and the shared device: no buttons.
   */
  function confirmCard(id, meta, app) {
    var box = h('div', 'zana-card zana-confirm-card');
    box.setAttribute('data-confirm-id', id);
    if (NO_WRITES) {
      box.appendChild(h('p', 'zana-card-note', t('confirmNoWrite', 'Changes cannot be made from this account.')));
      return box;
    }
    var st = held[id];
    if (st && st.done) { box.appendChild(settledLine(st.done.ok, st.done.msg)); return box; }
    if (st && st.busy) { box.appendChild(h('p', 'zana-card-note', t('working', 'Working on this now…'))); return box; }
    if (meta && meta.createdAt && K.confirmExpired(meta.createdAt, CONFIRM_TTL, Date.now())) {
      box.classList.add('is-expired');
      box.appendChild(h('p', 'zana-card-note', t('expiredCard', 'This confirmation has expired and nothing was run. Ask again and it will be set up fresh.')));
      return box;
    }
    var row = h('div', 'zana-card-actions');
    var ok = btn('zdz-btn zdz-btn--primary', t('confirm', 'Confirm'));
    var no = btn('zdz-btn zdz-btn--quiet', t('cancel', 'Cancel'));
    var note = h('p', 'zana-card-note');
    note.setAttribute('aria-live', 'polite');
    row.appendChild(ok);
    var there = null;
    if (app && bridge() && appIds().indexOf(app) !== -1) {
      there = btn('zdz-btn zdz-btn--secondary', t('openIn', 'Open in %s').replace('%s', appName(app)));
      there.addEventListener('click', function () { press('open'); });
      row.appendChild(there);
    }
    row.appendChild(no);
    box.appendChild(row);
    box.appendChild(note);
    function lock(on) { [ok, there, no].forEach(function (b) { if (b) { b.disabled = on; } }); }
    function press(kind) {
      if (held[id] && (held[id].busy || held[id].done)) { return; }
      held[id] = { busy: true };
      lock(true);
      note.textContent = t('working', 'Working on this now…');
      api('/action/' + id + '/' + kind, { method: 'POST', body: { session_id: state.sessionId || 0 }, retry: 0, timeout: 60000 }).then(function (res) {
        var good = !!(res && res.success);
        var msg = String((res && res.message) || (kind === 'cancel' ? t('cancelled', 'Cancelled. Nothing was changed.') : t('expired', '')));
        if (kind === 'open' && !good && !(res && res.spent)) {   // the app did not take it: Confirm is there as before
          held[id] = null;
          lock(false);
          note.textContent = msg;
          return;
        }
        held[id] = { done: { ok: good, msg: msg } };
        box.textContent = '';
        box.appendChild(settledLine(good, msg));
        if (good && kind !== 'cancel') { afterConfirm(res, box); }
        hook('settled', box, good, kind);
      }).catch(function (e) {
        // The hold is claimed once on the server, so pressing again is safe: a hold already used answers "expired".
        held[id] = null;
        lock(false);
        note.textContent = errText(e);
      });
    }
    ok.addEventListener('click', function () { press('confirm'); });
    no.addEventListener('click', function () { press('cancel'); });
    return box;
  }

  /** What a confirmed change hands back to open: the estimate it made or changed, the Email app's composer, a mail program, or another app's page. */
  function afterConfirm(res, box) {
    var B = bridge();
    var doc = res.document;
    if (doc && doc.kind === 'estimate' && F.docs && !box.closest('.zana-doc-wrap')) {   // on the estimate's own card it is there already
      var line = h('p', 'zana-card-note');
      line.appendChild(docOpener({ kind: 'estimate', number: String(doc.number), text: t('estimate', 'Estimate') + ' #' + doc.number }));
      box.appendChild(line);
    }
    var oa = res.open_app || null;
    if (oa && B && /^[a-z0-9-]{2,40}$/.test(String(oa.app || '')) && /^[a-f0-9]{32}$/.test(String(oa.handoff || ''))) {
      try { B.loadApp(String(oa.app), { handoff: String(oa.handoff) }); return; } catch (e) { /* fall through */ }
    }
    if (oa && B && /^[a-z0-9-]{2,40}$/.test(String(oa.app || '')) && appIds().indexOf(String(oa.app)) !== -1) {
      var opts = K.cleanOpenOptions(oa.options || {});
      if (opts) {
        var go = btn('zdz-btn zdz-btn--secondary zana-open-app', t('openIn', 'Open in %s').replace('%s', appName(String(oa.app))));
        go.addEventListener('click', function () { try { B.loadApp(String(oa.app), opts); } catch (e) { /* the app is gone */ } });
        box.appendChild(go);
      }
    }
    if (/^mailto:/i.test(String(res.open_href || ''))) { window.location.href = String(res.open_href); }
  }

  /**
   * A message drafted for a teammate, or a post drafted for a team channel, held on the server under its id. Send, or
   * Post, is the person's press; the server checks the hold, the person and the recipient again and hands it to Messages,
   * once. Once sent, a teammate's thread is docked under the answer, and a post says where it stands. A draft without an
   * id is copied. The shared device reads Messages only.
   */
  function draftCard(c, meta) {
    var isDm = c.k === 'dm';
    var box = h('div', 'zana-card zana-draft-card' + (isDm ? ' zana-dm-card' : ' zana-post-card'));
    var who = isDm ? (c.name || '@' + c.target) : '#' + c.channel;
    var sent = isDm && meta && meta.id && dmSent[meta.id + ':' + c.id];
    if (sent && !CFG.isKiosk) { dmDock(box, sent, false); return box; }
    var head = h('div', 'zana-card-head');
    head.appendChild(h('span', 'zana-card-kicker', (isDm ? t('draftTo', 'Draft message to %s') : t('draftFor', 'Draft for %s')).replace('%s', who)));
    head.appendChild(h('span', 'zana-card-app', t('messagesApp', 'Messages')));
    box.appendChild(head);
    box.appendChild(h('div', 'zana-draft-body', c.body));
    var acts = h('div', 'zana-card-actions');
    box.appendChild(acts);
    if (CFG.isKiosk) {
      acts.appendChild(h('span', 'zana-card-note', t('readOnlyMessages', 'Messages is read-only on this shared device.')));
      return box;
    }
    if (!F.dm || !c.id) {
      acts.appendChild(h('span', 'zana-card-note', t('copyToSend', 'Copy it to send it yourself.')));
      var cp = btn('zdz-btn zdz-btn--secondary', t('copy', 'Copy'));
      cp.addEventListener('click', function () { copyText(c.body, cp); });
      acts.appendChild(cp);
      return box;
    }
    var goWords = (isDm ? t('sendTo', 'Send to %s') : t('postTo', 'Post in %s')).replace('%s', who);
    var go = btn('zdz-btn zdz-btn--primary', goWords);
    var no = btn('zdz-btn zdz-btn--quiet', t('cancel', 'Cancel'));
    acts.appendChild(go);
    acts.appendChild(no);
    go.addEventListener('click', function () {
      if (go.disabled) { return; }
      go.disabled = true;
      no.disabled = true;
      go.textContent = t('sending', 'Sending\u2026');
      ajax('zana_confirm_zim_dm', { id: c.id, session_id: state.sessionId || 0 }).then(function (d) {
        d = d || {};
        if (isDm && (parseInt(d.conversation_id, 10) || 0) > 0) {
          var info = { conversation_id: parseInt(d.conversation_id, 10), display_name: String(d.display_name || c.name || ''), target: c.target, dock: d.dock !== false };
          if (meta && meta.id) { dmSent[meta.id + ':' + c.id] = info; }
          dmDock(box, info, true);
          return;
        }
        box.textContent = '';
        box.appendChild(settledLine(true, String(d.message || t('dmSent', 'Sent.'))));
        var cid = parseInt(d.conversation_id, 10) || 0;
        if (cid > 0) {
          var see = btn('zdz-btn zdz-btn--secondary zana-open-app', t('openInMessages', 'Open in Messages'));
          see.addEventListener('click', function () { openThread(cid); });
          box.appendChild(see);
        }
      }).catch(function (e) {
        var code = e && e.body && e.body.data && e.body.data.code;
        if (code === 'already_sent') {
          // sent before (another tab, a retry after a lost answer): nothing is sent twice
          box.textContent = '';
          box.appendChild(settledLine(true, errText(e)));
          return;
        }
        go.disabled = false;
        no.disabled = false;
        go.textContent = goWords;
        var old = box.querySelector('.zana-card-error');
        if (old) { old.remove(); }
        var er = h('div', 'zana-card-error', '\u26A0\uFE0F ' + errText(e));
        er.setAttribute('role', 'alert');
        box.appendChild(er);
      });
    });
    no.addEventListener('click', function () {
      box.textContent = '';
      box.appendChild(h('div', 'zana-card-note', t('draftCancelled', 'Draft cancelled.')));
    });
    return box;
  }

  /* The sent message, docked: a line saying where it went, Open in Messages, and the thread (Messages draws it). */
  var dockObserver = null;
  function dmDock(box, info, justSent) {
    var cid = parseInt(info.conversation_id, 10) || 0;
    var who = String(info.display_name || (info.target ? '@' + info.target : ''));
    box.className = 'zana-card zana-dm-dock';
    box.setAttribute('data-no-linkify', '1');
    box.textContent = '';
    var head = h('div', 'zana-dock-head');
    head.setAttribute('role', 'status');
    var said = h('span', 'zana-dock-said');
    said.appendChild(h('span', 'zana-dock-tick', '✓ '));
    said.appendChild(document.createTextNode(t('sentToIn', 'Sent to %s in Messages').split('%s')[0]));
    said.appendChild(h('strong', null, who || t('teammate', 'your teammate')));
    said.appendChild(document.createTextNode(t('sentToIn', 'Sent to %s in Messages').split('%s')[1] || ''));
    var openB = btn('zdz-btn zdz-btn--secondary zana-dock-open', t('openInMessages', 'Open in Messages'));
    openB.addEventListener('click', function () { openThread(cid); });
    head.appendChild(said);
    head.appendChild(openB);
    box.appendChild(head);
    var src = K.dockSrc(CFG.homeUrl, cid);
    if (!info.dock || !src) { box.classList.add('is-plain'); return; }
    var frame = document.createElement('iframe');
    frame.className = 'zana-dock-frame';
    frame.title = t('threadWith', 'Your messages with %s').replace('%s', who || t('teammate', 'your teammate'));
    frame.setAttribute('loading', justSent ? 'eager' : 'lazy');
    frame.src = src;
    box.appendChild(frame);
    // A dock scrolled out of view tells Messages so, and Messages stops asking the server for it.
    if (typeof IntersectionObserver === 'function') {
      if (!dockObserver) {
        dockObserver = new IntersectionObserver(function (entries) {
          entries.forEach(function (en) {
            try { en.target.contentWindow && en.target.contentWindow.postMessage({ type: 'zim-embed-visibility', visible: !!en.isIntersecting }, window.location.origin); } catch (e) { /* gone */ }
          });
        });
      }
      dockObserver.observe(frame);
      frame.addEventListener('load', function () { if (dockObserver) { dockObserver.unobserve(frame); dockObserver.observe(frame); } });
    }
  }

  /** Open a thread: whoever hosts Messages beside the chat answers the event; else the Team tab; else the Messages app. */
  function openThread(cid) {
    var handled = false;
    try {
      var ev = new CustomEvent('zana-open-team-thread', { detail: { conversation_id: cid }, cancelable: true });
      handled = !window.dispatchEvent(ev);
    } catch (e) { handled = false; }
    if (handled) { return; }
    var frame = document.getElementById('zim-team-tab-frame');
    var tab = document.getElementById('ni-team');
    if (frame && tab) {
      var live = frame.getAttribute('src') && frame.getAttribute('src') !== 'about:blank';
      if (live) {
        try { frame.contentWindow.postMessage({ type: 'zim-embed-open-conversation', conversation_id: cid }, window.location.origin); } catch (e2) { /* gone */ }
      } else if (frame.dataset && frame.dataset.src) {
        frame.dataset.src = frame.dataset.src.replace(/([?&])c=\d+&?/, '$1').replace(/[?&]$/, '') + '&c=' + cid;
      }
      tab.click();
      return;
    }
    var B = bridge();
    if (B) { try { B.loadApp('internal-messaging', { conversation_id: cid }); } catch (e3) { /* not installed */ } }
  }

  function copyText(text, button) {
    if (!(navigator.clipboard && navigator.clipboard.writeText)) { return; }
    navigator.clipboard.writeText(String(text || '')).then(function () {
      var was = button.textContent;
      button.textContent = t('copied', 'Copied');
      setTimeout(function () { button.textContent = was; }, 2000);
    }, function () { toast(t('copyFailed', 'Copy did not work here.'), 'error'); });
  }

  /**
   * A draft is about to open. Where the business waits some days between two emails to one customer, the server is asked
   * whether this one was written to inside them, and the person decides on the card; one question for one card. An
   * answer that does not come holds nobody up.
   */
  function beforeOpening(c, box, go, stay) {
    if (!F.emailRest || c.asked) { go(); return; }
    var old = box.querySelector('.zana-card-ask');
    if (old) { old.remove(); }
    api('/email/check', { method: 'POST', body: { to: c.to, name: c.name || '', subject: c.subject }, retry: 0, timeout: 8000 }).then(function (r) {
      if (!r || !r.ask) { go(); return; }
      var ask = h('div', 'zana-card-ask');
      ask.setAttribute('role', 'alert');
      ask.appendChild(h('p', 'zana-card-note', String(r.ask)));
      var row = h('div', 'zana-card-ask-row');
      var yes = btn('zdz-btn zdz-btn--primary zdz-btn--sm', t('openAnyway', 'Open anyway'));
      yes.addEventListener('click', function () { ask.remove(); c.asked = true; go(); });
      var no = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', t('notNow', 'Not now'));
      no.addEventListener('click', function () { ask.remove(); });
      row.appendChild(yes);
      row.appendChild(no);
      ask.appendChild(row);
      box.appendChild(ask);
      if (typeof ask.scrollIntoView === 'function') { ask.scrollIntoView({ block: 'center' }); }
      if (stay) { stay(); }
    }, go);
  }
  /** The draft was opened to be sent: kept once for a card, so that the next email to this customer can be asked about. */
  function noteOpened(c) {
    if (!F.emailSent || NO_WRITES || c.noted || !(c.to || c.name)) { return; }
    c.noted = true;
    c.asked = true;
    api('/email/sent', { method: 'POST', body: { to: c.to, name: c.name || '', subject: c.subject }, retry: 0 }).catch(function () { c.noted = false; });
  }

  /**
   * An email draft: To and Subject, the words, then Open in Email (the Email app's composer, filled in, when this site
   * has it), Open in Mail (always offered, filled in) and Copy. The chat never sends an email.
   */
  function emailCard(c) {
    var box = h('div', 'zana-card zana-email-card');
    var head = h('div', 'zana-card-head');
    head.appendChild(h('span', 'zana-card-kicker', t('emailDraft', 'Email draft')));
    box.appendChild(head);
    if (c.to) { box.appendChild(h('div', 'zana-email-line', t('emailTo', 'To') + ': ' + c.to)); }
    if (c.subject) { box.appendChild(h('div', 'zana-email-line', t('emailSubject', 'Subject') + ': ' + c.subject)); }
    box.appendChild(h('div', 'zana-draft-body', c.body));
    var mt = K.mailtoFor(c.to, c.subject, c.body);
    var acts = h('div', 'zana-card-actions');
    if (F.compose && !NO_WRITES) {
      var ib = btn('zdz-btn zdz-btn--primary', t('openInEmail', 'Open in Email'));
      ib.addEventListener('click', function () {
        if (ib.disabled) { return; }
        ib.disabled = true;
        beforeOpening(c, box, function () {
          api('/compose', { method: 'POST', body: { to: c.to, subject: c.subject, body: c.body }, retry: 0 }).then(function (r) {
            ib.disabled = false;
            var B = bridge();
            if (r && r.mode === 'inbox' && B && /^[a-f0-9]{32}$/.test(String(r.token || '')) && /^[a-z0-9-]{2,40}$/.test(String(r.app || ''))) {
              noteOpened(c);
              B.loadApp(String(r.app), { handoff: String(r.token) });
              return;
            }
            if (r && /^mailto:/i.test(String(r.href || ''))) { noteOpened(c); window.location.href = String(r.href); return; }
            toast(t('error'), 'error');
          }, function (e) { ib.disabled = false; toast(errText(e), 'error'); });
        }, function () { ib.disabled = false; });
      });
      acts.appendChild(ib);
    }
    var a = h('a', 'zdz-btn ' + (F.compose && !NO_WRITES ? 'zdz-btn--secondary' : 'zdz-btn--primary'), mt.hasAddress ? t('openInMail', 'Open in Mail') : t('openInMailAdd', 'Open in Mail (add recipient)'));
    a.setAttribute('href', mt.url);
    a.setAttribute('target', '_blank');
    a.setAttribute('rel', 'noopener');
    a.addEventListener('click', function (e) {
      if (!F.emailRest || NO_WRITES || c.asked) { noteOpened(c); return; }   // the link itself opens the mail program
      e.preventDefault();
      beforeOpening(c, box, function () { noteOpened(c); window.location.href = a.getAttribute('href'); });
    });
    acts.appendChild(a);
    var cp = btn('zdz-btn zdz-btn--secondary', t('copy', 'Copy'));
    cp.addEventListener('click', function () { copyText((c.subject ? c.subject + '\n\n' : '') + c.body, cp); });
    acts.appendChild(cp);
    box.appendChild(acts);
    return box;
  }

  /* "Open in Charts" and "Open in <app>" buttons, with a small chart of each chart's rows above them (at most four). */
  function chipsCard(items) {
    var box = h('div', 'zana-chips-card');
    var B = bridge();
    var ids = appIds();
    var drawn = 0;
    items.forEach(function (it) {
      if (it.kind === 'chart' && it.mini && drawn < 4) {
        var m = K.miniModel(it.mini);
        if (m) {
          var mb = h('div', 'zana-mini');
          mb.appendChild(h('div', 'zana-mini-cap', it.label.replace(/^\s*\S+\s*/, '')));
          mb.appendChild(miniSvg(m, it.mini));
          if (m.key) { mb.appendChild(miniKey(m)); }
          box.appendChild(mb);
          drawn++;
        }
      }
    });
    var row = h('div', 'zana-chips');
    items.forEach(function (it) {
      var b;
      if (it.kind === 'chart') {
        if (!B || ids.indexOf('charts') === -1) { return; }
        b = btn('zdz-btn zdz-btn--secondary zana-chip', it.label);
        if (it.title) { b.title = it.title; }
        b.addEventListener('click', function () {
          var p = K.chartsPrompt(it.spec);
          if (p) { try { B.loadApp('charts', { prompt: p }); } catch (e) { /* Charts is gone */ } }
        });
      } else if (it.kind === 'say') {
        if (CFG.isKiosk) { return; }
        b = btn('zdz-btn zdz-btn--secondary zana-chip', it.label);
        b.addEventListener('click', function () { send(it.say); });
      } else if (it.kind === 'app') {
        if (!B || ids.indexOf(it.app) === -1) { return; }
        b = btn('zdz-btn zdz-btn--secondary zana-chip', it.label);
        b.addEventListener('click', function () { try { B.loadApp(it.app, it.options); } catch (e) { /* the app is gone */ } });
      }
      if (b) { row.appendChild(b); }
    });
    if (row.childNodes.length) { box.appendChild(row); }
    return box.childNodes.length ? box : null;
  }

  var SVGNS = 'http://www.w3.org/2000/svg';
  function svgEl(tag, attrs) {
    var e = document.createElementNS(SVGNS, tag);
    Object.keys(attrs || {}).forEach(function (k) { e.setAttribute(k, String(attrs[k])); });
    return e;
  }
  /** The small chart, from the helpers' shapes. Colours: the brand for the first series, then steps of the text. */
  function miniSvg(m) {
    var svg = svgEl('svg', { viewBox: '0 0 ' + m.W + ' ' + m.H, 'class': 'zana-mini-svg' + (m.kind === 'h' ? ' is-h' : ''), role: 'img', 'aria-label': t('miniLabel', 'A small chart of the rows under this answer') });
    if (m.kind === 'h') {
      m.rows.forEach(function (r) {
        var lab = svgEl('text', { x: r.x - 6, y: r.ty, 'text-anchor': 'end', 'class': 'zana-mini-text' });
        lab.textContent = r.label;
        svg.appendChild(lab);
        var rect = svgEl('rect', { x: r.x, y: r.y, width: r.w, height: r.h, 'class': 'zana-mini-s0' });
        var tt = svgEl('title');
        tt.textContent = r.title;
        rect.appendChild(tt);
        svg.appendChild(rect);
        var v = svgEl('text', { x: r.x + r.w + 4, y: r.ty, 'class': 'zana-mini-text' });
        v.textContent = r.value;
        svg.appendChild(v);
      });
      return svg;
    }
    var g = svgEl('g');
    m.series.forEach(function (s) {
      if (s.points) {
        g.appendChild(svgEl('polyline', { points: s.points, fill: 'none', 'class': 'zana-mini-line zana-mini-s' + s.shade, 'stroke-width': 1.8 }));
        return;
      }
      s.rects.forEach(function (r) {
        var rect = svgEl('rect', { x: r.x, y: r.y, width: r.w, height: r.h, 'class': 'zana-mini-s' + s.shade });
        var tt = svgEl('title');
        tt.textContent = r.title;
        rect.appendChild(tt);
        g.appendChild(rect);
      });
    });
    svg.appendChild(g);
    m.labels.forEach(function (l) {
      var tx = svgEl('text', { x: l.x, y: l.y, 'text-anchor': l.anchor, 'class': 'zana-mini-text' });
      tx.textContent = l.text;
      svg.appendChild(tx);
    });
    return svg;
  }
  function miniKey(m) {
    var key = h('div', 'zana-mini-key');
    m.series.forEach(function (s) {
      var it = h('span', 'zana-mini-k');
      it.appendChild(h('i', 'zana-mini-sw zana-mini-s' + s.shade));
      it.appendChild(document.createTextNode(' ' + s.label));
      key.appendChild(it);
    });
    return key;
  }

  /**
   * A page the person asked to see, as a button. A page of this site opens in the app's document layer by itself when
   * the answer arrives (never on a reload). One of the business's website opens in a new tab, and only on a press: a
   * browser refuses a tab nobody pressed for.
   */
  function pageCard(c, meta) {
    var B = window.Bridge;
    var openIt = function () {
      if (B && typeof B.openDoc === 'function' && B.openDoc(c.url, c.title)) { return; }
      window.open(c.url, '_blank', 'noopener');
    };
    var b = btn('zdz-btn zdz-btn--secondary zana-page-open', t('openPage', 'Open %s').replace('%s', c.title));
    b.insertBefore(icon('external-link'), b.firstChild);
    b.addEventListener('click', openIt);
    if (meta && meta.fresh && K.safeSiteUrl(c.url, window.location.origin)) { setTimeout(openIt, 60); }
    var box = h('div', 'zana-page-card');
    box.appendChild(b);
    setTimeout(icons, 0);
    return box;
  }

  /* ── an invoice or estimate, opened under its line ─────────────────────────────────────────────── */

  function docOpener(d, meta) {
    if (!d) { return document.createTextNode(''); }
    var k = kit();
    if (!F.docs || CFG.isKiosk || !k || !k.paper) { return document.createTextNode(d.text); }
    var b = btn('zana-doc-link', d.text);
    b.setAttribute('aria-expanded', 'false');
    b.addEventListener('click', function () { toggleDoc(b, d); });
    if (d.open && meta && meta.fresh) { setTimeout(function () { if (b.isConnected && !b.__zanaDoc) { toggleDoc(b, d); } }, 0); }   // the one it was asked for, as the answer arrives
    return b;
  }

  /** Where an opened document goes: under the link's own row, list item or line. Returns {holder, mount}. */
  function docSlot(link) {
    var mount = h('div', 'zana-doc-wrap');
    mount.setAttribute('aria-live', 'polite');
    var tr = link.closest('tr');
    if (tr && tr.parentNode) {
      var cells = 0;
      Array.prototype.forEach.call(tr.children, function (c) { cells += Number(c.colSpan || 1); });
      var row = h('tr', 'zana-doc-row');
      var cell = h('td', 'zana-doc-cell');
      cell.setAttribute('colspan', String(Math.max(1, cells)));
      cell.appendChild(mount);
      row.appendChild(cell);
      tr.parentNode.insertBefore(row, tr.nextSibling);
      return { holder: row, mount: mount };
    }
    var li = link.closest('li');
    if (li) { li.appendChild(mount); return { holder: mount, mount: mount }; }
    var blockEl = link.closest('p, blockquote, h3, h4, h5, h6');
    if (blockEl && blockEl.parentNode) {
      var top = link;
      while (top.parentNode && top.parentNode !== blockEl) { top = top.parentNode; }
      var n = top.nextSibling;
      while (n && !(n.nodeType === 1 && n.tagName === 'BR')) { n = n.nextSibling; }
      if (n) { blockEl.insertBefore(mount, n.nextSibling); } else { blockEl.parentNode.insertBefore(mount, blockEl.nextSibling); }
      return { holder: mount, mount: mount };
    }
    link.parentNode.insertBefore(mount, link.nextSibling);
    return { holder: mount, mount: mount };
  }

  function toggleDoc(link, d) {
    var open = link.__zanaDoc;
    if (open && open.holder && open.holder.parentNode) {
      open.holder.parentNode.removeChild(open.holder);
      link.__zanaDoc = null;
      link.setAttribute('aria-expanded', 'false');
      return;
    }
    var slot = docSlot(link);
    var seq = (link.__zanaSeq || 0) + 1;
    link.__zanaSeq = seq;
    link.__zanaDoc = slot;
    link.setAttribute('aria-expanded', 'true');
    var still = function () { return link.__zanaDoc === slot && link.__zanaSeq === seq; };
    var close = function () {
      if (slot.holder.parentNode) { slot.holder.parentNode.removeChild(slot.holder); }
      if (link.__zanaDoc === slot) { link.__zanaDoc = null; link.setAttribute('aria-expanded', 'false'); }
    };
    var k = kit();
    slot.mount.appendChild(k.paperGhost ? k.paperGhost(t('opening', 'Opening %s…').replace('%s', d.text)) : h('p', 'zana-card-note', t('opening', 'Opening %s…').replace('%s', d.text)));
    api('/invoice-doc?kind=' + encodeURIComponent(d.kind) + '&number=' + encodeURIComponent(d.number), { retry: 0 }).then(function (res) {
      if (!still()) { return; }
      slot.mount.textContent = '';
      var doc = res && res.ok && res.doc;
      if (!doc) { throw new Error((res && typeof res.message === 'string' && res.message) || t('docClosed', 'That one could not be opened.')); }
      var opts = { label: (d.kind === 'estimate' ? t('estimate', 'Estimate') : t('invoice', 'Invoice')) + ' ' + d.text };
      if (F.docLink && d.kind === 'invoice' && doc.can_share && !doc.draft) {
        opts.copy = function () {
          return api('/invoice-link', { method: 'POST', body: { number: d.number }, retry: 0 }).then(function (r) {
            if (r && r.ok && typeof r.link === 'string') { return r.link; }
            throw { text: (r && typeof r.message === 'string' && r.message) || t('noLink', 'No customer link came back just now. Try again in a minute.') };
          }, function (e) { throw { text: errText(e) }; });
        };
      }
      slot.mount.appendChild(k.paper(doc, opts));
      // an estimate of the Estimates app says what the person may change on it (chat-estimate.js)
      if (res.card) { hook('estimate', slot.mount, res.card, function () { if (still()) { close(); toggleDoc(link, d); } }); }
      var x = btn('zana-doc-close', '×', t('close', 'Close'));
      x.addEventListener('click', close);
      slot.mount.insertBefore(x, slot.mount.firstChild);
    }).catch(function (e) {
      if (!still()) { return; }
      slot.mount.textContent = '';
      var bar = h('div', 'zana-doc-bar');
      bar.appendChild(h('span', 'zana-card-note', errText(e, t('docClosed', 'That one could not be opened.'))));
      var x = btn('zana-doc-close', '×', t('close', 'Close'));
      x.addEventListener('click', close);
      bar.appendChild(x);
      slot.mount.appendChild(bar);
    });
  }

  /* ── About you (the assistant's sentences about this person) ─────────────────────────────────────── */

  /**
   * The sentences the assistant keeps about this person, each with its date and a Delete button (a Privacy View
   * account reads its list only). A sentence is added here, or by telling the assistant "remember that I…"; all of them
   * can be deleted at once, after one question.
   */
  function openMemory() {
    var k = kit();
    if (!k || !k.sheet) { return; }
    var body = h('div', 'zana-mem');
    body.appendChild(h('p', 'zana-mem-intro', t('memIntro', 'Short sentences the assistant keeps about you, so its answers fit how you work. Each one is yours to delete.')));
    var list = h('ul', 'zana-mem-list');
    body.appendChild(list);
    var status = h('p', 'zana-mem-status');
    status.setAttribute('role', 'status');
    body.appendChild(status);
    var canDelete = F.memoryDelete && !NO_WRITES;
    var all = btn('zdz-btn zdz-btn--secondary zana-mem-all', t('memDeleteAll', 'Delete all'));
    all.hidden = true;
    function count() { all.hidden = !(canDelete && list.querySelector('.zana-mem-item')); }
    if (F.memoryAdd && !NO_WRITES) {
      var form = h('form', 'zana-mem-add');
      var words = document.createElement('textarea');
      words.rows = 2;
      words.maxLength = 200;
      words.placeholder = t('memAddHint', 'For example: likes short answers with a table');
      words.setAttribute('aria-label', t('memAdd', 'Add a sentence about yourself'));
      form.appendChild(words);
      var add = h('button', 'zdz-btn zdz-btn--primary', t('memAddButton', 'Add'));
      add.type = 'submit';
      form.appendChild(add);
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var text = (words.value || '').trim();
        if (!text || add.disabled) { return; }
        add.disabled = true;
        status.textContent = '';
        api('/memory', { method: 'POST', body: { text: text }, retry: 0 }).then(function (r) {
          add.disabled = false;
          if (!r || !r.sentence) { status.textContent = t('notDone', 'That did not go through.'); return; }
          words.value = '';
          if (!list.querySelector('.zana-mem-item')) { list.textContent = ''; }
          list.appendChild(row(r.sentence));
          count();
        }, function (er) { add.disabled = false; status.textContent = errText(er); });   // the words stay in the box
      });
      body.insertBefore(form, list);
    }
    if (canDelete) {
      all.addEventListener('click', function () {
        if (!all.__zanaAsk) {   // the first press asks, in place; the second does it
          all.__zanaAsk = true;
          all.textContent = t('deleteSure', 'Yes, delete');
          status.textContent = t('memDeleteAsk', 'Delete every sentence about you? This cannot be undone.');
          return;
        }
        var work = api('/memory', { method: 'DELETE', retry: 0 }).then(function () {
          status.textContent = t('deleted', 'Deleted.');
          empty();
          count();
        }, function (er) { status.textContent = errText(er); });
        all.__zanaAsk = false;
        all.textContent = t('memDeleteAll', 'Delete all');
        if (k.busy) { k.busy(all, work); }
      });
      body.appendChild(all);
    }
    function empty(words) {
      list.textContent = '';
      list.appendChild(h('li', 'zana-mem-empty', words || t('memEmpty', 'Nothing saved about you yet.')));
    }
    function row(m) {
      var li = h('li', 'zana-mem-item');
      li.appendChild(h('p', 'zana-mem-text', String(m.text || m.fact_value || '')));
      var meta = h('div', 'zana-mem-meta');
      if (m.created_at) { meta.appendChild(h('span', 'zana-mem-date', String(m.created_at).slice(0, 10))); }
      var id = parseInt(m.id, 10) || 0;
      if (canDelete && id > 0) {
        var del = btn('zdz-btn zdz-btn--secondary zana-mem-del', t('memDelete', 'Delete'));
        del.addEventListener('click', function () {
          var work = api('/memory/' + id, { method: 'DELETE', retry: 0 }).then(function (r) {
            if (r && r.deleted) {
              li.remove();
              if (!list.querySelector('.zana-mem-item')) { empty(); }
              count();
            } else {
              status.textContent = t('notDone', 'That did not go through.');
            }
          }, function (er) { status.textContent = errText(er); });
          if (k.busy) { k.busy(del, work); }
        });
        meta.appendChild(del);
      }
      li.appendChild(meta);
      return li;
    }
    k.sheet({ title: t('aboutYou', 'About you'), body: body, actions: [{ label: t('close', 'Close') }] });
    hook('memory', body);
    empty(t('loading', 'Loading\u2026'));
    var load = CFG.privacyView ? ajax('zana_list_memories', {}) : api('/memory');
    load.then(function (d) {
      var rows = (d && (d.sentences || d.memories)) || [];
      if (!rows.length) { empty(d && d.enabled === false ? t('memOff', '') : ''); return; }
      list.textContent = '';
      rows.forEach(function (m) { list.appendChild(row(m)); });
      count();
    }, function (er) { empty(errText(er)); });
  }

  /* ── earlier chats ─────────────────────────────────────────────────────────────────────────────── */

  /**
   * The person's own chats: the pinned ones first, then the newest, a page at a time; a search over their names and all
   * that was said in them. Each has a menu: rename, pin, delete; "Select" deletes many at once, after one question. A
   * Privacy View account reads its newest chats and opens one, nothing more (its request may carry no other field).
   */
  function openChats() {
    var k = kit();
    if (!k || !k.sheet) { return; }
    var edit = !!F.chatList;
    var body = h('div', 'zana-chats-sheet');
    var bar = h('div', 'zana-chats-bar');
    var find = document.createElement('input');
    find.type = 'search';
    find.className = 'zana-chats-find';
    find.placeholder = t('findChats', 'Search your chats');
    find.setAttribute('aria-label', t('findChats', 'Search your chats'));
    var pick = btn('zdz-btn zdz-btn--quiet zdz-btn--sm zana-chats-pick', t('select', 'Select'));
    if (edit) { bar.appendChild(find); bar.appendChild(pick); body.appendChild(bar); }
    hook('chats', body, function () { load(true); });
    var list = h('ul', 'zana-chat-list');
    body.appendChild(list);
    var more = btn('zdz-btn zdz-btn--secondary zana-chats-more', t('moreChats', 'Show more'));
    more.hidden = true;
    body.appendChild(more);
    var many = h('div', 'zana-chats-many');
    many.hidden = true;
    var manyDel = btn('zdz-btn zdz-btn--danger zana-chats-del', t('deleteChats', 'Delete %d').replace('%d', '0'));
    many.appendChild(manyDel);
    // the question before a delete, and what came of it, stay in sight over a long list
    var foot = h('div', 'zana-chats-foot');
    var status = h('p', 'zana-mem-status');
    status.setAttribute('role', 'status');
    foot.appendChild(status);
    foot.appendChild(many);
    body.appendChild(foot);
    var sh = k.sheet({ title: t('chats', 'Chats'), body: body, actions: [{ label: t('close', 'Close') }] });

    var view = { q: '', shown: 0, run: 0, picking: false, picked: {} };
    function line(words) { list.textContent = ''; list.appendChild(h('li', 'zana-mem-empty', words)); }
    function pickedIds() { return Object.keys(view.picked).map(Number); }
    function paintMany() {
      many.hidden = !view.picking;
      var n = pickedIds().length;
      manyDel.textContent = t('deleteChats', 'Delete %d').replace('%d', String(n));
      manyDel.disabled = !n;
      pick.textContent = view.picking ? t('cancel', 'Cancel') : t('select', 'Select');
    }
    // an answer to an older question (letters typed since) is not drawn
    function load(fresh) {
      var run = ++view.run;
      if (fresh) { view.shown = 0; line(t('loading', 'Loading…')); }
      more.hidden = true;
      var ask = CFG.privacyView ? ajax('zana_list_sessions', {})
        : api('/sessions?offset=' + view.shown + (view.q ? '&search=' + encodeURIComponent(view.q) : ''));
      ask.then(function (res) {
        if (run !== view.run) { return; }
        var rows = (res && res.sessions) || [];
        if (fresh) { list.textContent = ''; }
        if (fresh && !rows.length) { line(view.q ? t('noFound', 'No chat holds those words.') : t('noChats', 'No earlier chats yet.')); return; }
        rows.forEach(function (c) { list.appendChild(row(c)); });
        view.shown += rows.length;
        more.hidden = CFG.privacyView || !(res && res.more);
        icons();
      }, function (e) {
        if (run !== view.run) { return; }
        if (fresh) { line(errText(e)); } else { status.textContent = errText(e); more.hidden = false; }
      });
    }
    function gone(ids) {
      ids.forEach(function (id) {
        var li = list.children && Array.prototype.filter.call(list.children, function (x) { return x.__zanaChat === id; })[0];
        if (li) { li.remove(); view.shown--; }
        delete view.picked[id];
        if (state.sessionId === id) { newChat(false); }   // the chat behind the list is one of them
      });
      if (view.shown <= 0) { load(true); }
      paintMany();
    }
    function remove(ids, from) {
      var ask = ids.length === 1 ? t('deleteAsk1', 'Delete this chat? This cannot be undone.') : t('deleteAskN', 'Delete these %d chats? This cannot be undone.').replace('%d', String(ids.length));
      if (from.__zanaAsk !== ids.join()) {   // the first press asks, in place; the second does it
        from.__zanaAsk = ids.join();
        status.textContent = ask;
        from.textContent = t('deleteSure', 'Yes, delete');
        return;
      }
      from.__zanaAsk = '';
      var work = api('/sessions/delete', { method: 'POST', body: { ids: ids }, retry: 0 }).then(function (r) {
        status.textContent = t('deleted', 'Deleted.');
        gone((r && r.deleted) || []);
        if (view.picking) { view.picking = false; view.picked = {}; paintMany(); redraw(); }
      }, function (e) { status.textContent = errText(e); from.textContent = t('memDelete', 'Delete'); paintMany(); });
      if (k.busy) { k.busy(from, work); }
    }
    function redraw() { Array.prototype.forEach.call(list.children, function (li) { if (li.__zanaDraw) { li.__zanaDraw(); } }); icons(); }

    function row(c) {
      var li = h('li', 'zana-chat-item');
      li.__zanaChat = parseInt(c.id, 10) || 0;
      li.__zanaDraw = function () { draw(''); };
      function draw(mode) {
        li.textContent = '';
        if (mode === 'name') { return nameBox(); }
        var b = btn('zana-chat-row');
        var name = h('span', 'zana-chat-row-title');
        if (c.pinned) { var p = icon('pin'); p.className = 'zana-chat-pin'; name.appendChild(p); }
        name.appendChild(document.createTextNode(String(c.title || t('untitled', 'Chat'))));
        b.appendChild(name);
        hook('chatRow', b, c);
        if (c.said) { b.appendChild(h('span', 'zana-chat-row-said', c.said)); }
        if (c.updated_at) { b.appendChild(h('span', 'zana-chat-row-meta', whenWords(K.parseTime(c.updated_at)))); }
        if (view.picking) {
          b.setAttribute('role', 'checkbox');
          b.setAttribute('aria-checked', view.picked[li.__zanaChat] ? 'true' : 'false');
        }
        b.addEventListener('click', function () {
          if (view.picking) {
            if (view.picked[li.__zanaChat]) { delete view.picked[li.__zanaChat]; } else { view.picked[li.__zanaChat] = true; }
            b.setAttribute('aria-checked', view.picked[li.__zanaChat] ? 'true' : 'false');
            manyDel.__zanaAsk = '';
            status.textContent = '';
            paintMany();
            return;
          }
          sh.close('action');
          setTitle(c.title || '');
          loadSession(c.id);
        });
        li.appendChild(b);
        if (!edit || view.picking) { return; }
        var acts = h('div', 'zana-chat-acts');
        if (mode === 'menu') {
          var ren = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', t('rename', 'Rename'));
          ren.addEventListener('click', function () { draw('name'); });
          var pin = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', c.pinned ? t('unpin', 'Unpin') : t('pin', 'Pin'));
          pin.addEventListener('click', function () {
            var work = api('/session/' + c.id + '/pin', { method: 'POST', body: { pinned: !c.pinned }, retry: 0 }).then(function () { load(true); }, function (e) { status.textContent = errText(e); });
            if (k.busy) { k.busy(pin, work); }
          });
          var del = btn('zdz-btn zdz-btn--quiet zdz-btn--sm zana-chat-del', t('memDelete', 'Delete'));
          del.addEventListener('click', function () { remove([li.__zanaChat], del); });
          [ren, pin].forEach(function (x) { acts.appendChild(x); });
          hook('chatMenu', acts, c, function (words) { status.textContent = words || ''; draw(''); icons(); });
          acts.appendChild(del);
        }
        var dots = btn('zana-chat-menu', null, t('chatMenu', 'Rename, pin, or delete'));
        dots.appendChild(icon(mode === 'menu' ? 'x' : 'ellipsis-vertical'));
        dots.setAttribute('aria-expanded', mode === 'menu' ? 'true' : 'false');
        dots.addEventListener('click', function () { status.textContent = ''; draw(mode === 'menu' ? '' : 'menu'); icons(); });
        li.appendChild(dots);
        if (mode === 'menu') { li.appendChild(acts); }
      }
      function nameBox() {
        var f = h('form', 'zana-chat-name');
        var inp = document.createElement('input');
        inp.type = 'text';
        inp.maxLength = 80;
        inp.value = String(c.title || '');
        inp.setAttribute('aria-label', t('chatName', 'The chat\'s name'));
        f.appendChild(inp);
        var ok = h('button', 'zdz-btn zdz-btn--primary zdz-btn--sm', t('save', 'Save'));
        ok.type = 'submit';
        f.appendChild(ok);
        var no = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', t('cancel', 'Cancel'));
        no.addEventListener('click', function () { draw(''); icons(); });
        f.appendChild(no);
        f.addEventListener('submit', function (ev) {
          ev.preventDefault();
          var words = (inp.value || '').trim();
          if (!words || ok.disabled) { return; }
          ok.disabled = true;
          api('/session/' + c.id + '/title', { method: 'POST', body: { title: words }, retry: 0 }).then(function (r) {
            c.title = (r && r.title) || words;
            if (state.sessionId === li.__zanaChat) { setTitle(c.title); }
            draw('');
            icons();
          }, function (e) { ok.disabled = false; status.textContent = errText(e); });
        });
        li.appendChild(f);
        try { inp.focus(); inp.select(); } catch (e) { /* not focusable yet */ }
      }
      draw('');
      return li;
    }

    more.addEventListener('click', function () { load(false); });
    pick.addEventListener('click', function () { view.picking = !view.picking; view.picked = {}; manyDel.__zanaAsk = ''; status.textContent = ''; paintMany(); redraw(); });
    manyDel.addEventListener('click', function () { remove(pickedIds(), manyDel); });
    var typing = null;
    find.addEventListener('input', function () {
      clearTimeout(typing);
      typing = setTimeout(function () {
        var q = (find.value || '').trim();
        if (q === view.q) { return; }
        view.q = q;
        load(true);
      }, 300);
    });
    load(true);
  }

  /* ── notifications for the chat's answers ──────────────────────────────────────────────────────── */

  /**
   * The bell is the app's one switch (ZDZPush: notices, Messages and the chat's answers on this device, the state
   * Settings → Notifications shows). It is shown only when this person's answers can be pushed here (a "chat"
   * channel), and it shows this device's real state, never the browser's permission alone.
   */
  function wireBell(bell) {
    var P = window.ZDZPush;
    if (!P || typeof P.status !== 'function' || CFG.isKiosk || CFG.privacyView) { return; }
    var on = false;
    function paint(st) {
      var has = !!(st && st.channels && st.channels.some(function (c) { return c.channel === 'chat'; }));
      bell.hidden = !has;
      state.pushOn = has && P.channelOn(st, 'chat');   // a turn left running can be pushed when it ends (watchAway)
      if (!has) { return; }
      on = P.channelOn(st, 'chat');
      bell.setAttribute('aria-pressed', on ? 'true' : 'false');
      var label = on ? t('bellOn', 'Notifications are on for this device (tap to turn off)') : t('bellOff', 'Turn on notifications');
      bell.setAttribute('aria-label', label);
      bell.title = label;
      bell.textContent = '';
      bell.appendChild(icon(on ? 'bell-ring' : 'bell-off'));
      icons();
    }
    P.status().then(paint, function () { /* stays hidden */ });
    window.addEventListener('zdz-push-change', function (ev) { if (ev && ev.detail) { paint(ev.detail); } });
    bell.addEventListener('click', function () {
      // enable() asks for permission first, inside this tap (a phone refuses a prompt that is not from one)
      var work = on ? P.disable({ toast: true, source: 'chat' }) : P.enable({ toast: true, source: 'chat' });
      Promise.resolve(work).then(function (st) { if (st) { paint(st); } }, function () { P.status().then(paint, function () {}); });
    });
  }

  /* ── address linkifier ─────────────────────────────────────────────────────────────────────────── */
  // Address-shaped text in an ANSWER becomes a map link through the one shared helper, window.zdzMapsUrl(). A two-pass
  // walk over TEXT NODES ONLY (never a regex on markup). Precision over recall: a house number is always required;
  // street types are strong (abbreviations, may end bare), weak (full words, need a direction, unit or city/ZIP after
  // them) and words written before the name ("120 Rue Example"). It never touches a link, code, a button or any draft or
  // card (DRAFT_SEL), so a link can never be baked into the words of a message a later press sends. The visible text is
  // set with textContent. Common words of many countries are the default (FIRST is ZDZ_Sealed::STREET_FIRST); a region's
  // own come on window.zdzStreetGrammar (ZDZ_Maps::street_grammar(): the knowledge pack's street-first words, or the
  // zdz_street_grammar filter).
  var SKIP_TAGS = { A: 1, CODE: 1, PRE: 1, SCRIPT: 1, STYLE: 1, TEXTAREA: 1, BUTTON: 1, KBD: 1, SAMP: 1, SVG: 1 };
  var DRAFT_SEL = '.zana-card, .zana-draft-card, .zana-chips-card, .zana-doc-wrap, .zdz-draft-card, [data-draft], [data-draft-card], [data-no-linkify]';

  var ADDR_RE = (function () {
    var G = (typeof window !== 'undefined' && window.zdzStreetGrammar) || {};
    function esc1(s) { return String(s).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
    function alt(a) { return a.map(esc1).join('|'); }
    var STRONG = G.strong || ['St', 'Ave', 'Av', 'Blvd', 'Rd', 'Dr', 'Ln', 'Ct', 'Pl', 'Ter', 'Cir', 'Hwy', 'Pkwy', 'Pky', 'Trl', 'Sq', 'Wy', 'Xing', 'Cv', 'Pt'];
    var WEAK = G.weak || ['Street', 'Avenue', 'Boulevard', 'Road', 'Drive', 'Lane', 'Court', 'Place', 'Terrace', 'Circle', 'Highway', 'Parkway', 'Trail', 'Square', 'Way', 'Crossing', 'Cove', 'Point'];
    var FIRST = G.first || ['Avenida', 'Calle', 'Camino', 'Carrer', 'Paseo', 'Piazza', 'Plaza', 'Rua', 'Rue', 'Strada', 'Via', 'Vía', 'Viale'];
    var DIR = '(?:N|S|E|W|NE|NW|SE|SW|North|South|East|West|Northeast|Northwest|Southeast|Southwest)';
    var UNIT = '(?:#\\s?[0-9A-Za-z\\-]+|(?:Apt|Ste|Suite|Unit|Bldg|Fl|Floor|Rm|No)\\.?\\s?[0-9A-Za-z\\-]+)';
    var CITYZIP = ',\\s?[A-Za-z][A-Za-z.\'\\- ]{1,38}?(?:\\s+[A-Z]{2})?\\s+\\d{5}(?:-\\d{4})?';
    var HOUSE = '\\d{1,6}(?:[\\-\\u2013]\\d{1,4})?[A-Za-z]?';
    var TOK = '(?:[A-Z][A-Za-z.\'\\-]*|\\d{1,3}(?:st|nd|rd|th))';
    var NAME = TOK + '(?:\\s+' + TOK + '){0,3}';
    // (?![A-Za-z]) so a type never matches as the start of a longer word ("St" inside "Street", "Way" inside "Wayne").
    var STRONG_RE = '(?:' + alt(STRONG) + ')(?![A-Za-z])\\.?';
    var WEAK_RE = '(?:' + alt(WEAK) + ')(?![A-Za-z])';
    var FIRST_RE = '(?:' + alt(FIRST) + ')(?![A-Za-z])';
    var TAIL = '(?:\\s+' + DIR + '\\b|\\s+' + UNIT + '|\\s*' + CITYZIP + ')';
    var pat =
      '\\b(?:' +
        (FIRST.length ? '(?:' + HOUSE + '\\s+' + FIRST_RE + '\\s+' + NAME + '(?:\\s+' + DIR + '\\b)?(?:' + TAIL + ')?)|' : '') +
        '(?:' + HOUSE + '\\s+(?:' + DIR + '\\s+)?' + NAME + '\\s+' + STRONG_RE + '(?:\\s+' + DIR + '\\b)?(?:' + TAIL + ')?)' +
        '|' +
        // weak: the tail is required (keeps "3 First Place" a ranking)
        '(?:' + HOUSE + '\\s+(?:' + DIR + '\\s+)?' + NAME + '\\s+' + WEAK_RE + TAIL + ')' +
      ')';
    return new RegExp(pat, 'g');
  })();

  // Refuse runaway captures and a count phrase ("3 First Place", "1 Second Prize": a ranking, not an address).
  function passesGuards(s) {
    if (!s || s.length > 140) { return false; }
    if (!/\d/.test(s)) { return false; }
    if (/^\d+\s+(First|Second|Third|Fourth|Fifth|Sixth|Seventh|Eighth|Ninth|Tenth)\s+(Place|Pl|Prize)\b/i.test(s) && !/\d{5}/.test(s)) {
      return false;
    }
    return true;
  }

  // A map address through the shared helper; the same rule here when the theme's helper is not on the page.
  function addrUrl(addr) {
    if (typeof window !== 'undefined' && typeof window.zdzMapsUrl === 'function') {
      return window.zdzMapsUrl(addr);
    }
    var q = encodeURIComponent(String(addr == null ? '' : addr).trim());
    if (!q) { return ''; }
    var ua = (typeof navigator !== 'undefined' && navigator.userAgent) || '';
    return /iPhone|iPad|iPod|Macintosh/i.test(ua)
      ? 'https://maps.apple.com/?q=' + q
      : 'https://www.google.com/maps/search/?api=1&query=' + q;
  }

  function eachAddressMatch(text, cb) {
    ADDR_RE.lastIndex = 0;
    var m;
    while ((m = ADDR_RE.exec(text))) {
      if (m[0] === '') { ADDR_RE.lastIndex++; continue; }
      if (passesGuards(m[0])) { cb(m[0], m.index); }
    }
  }

  // Pure helper (and a test seam): the address strings a text yields.
  function matchAddresses(text) {
    var out = [];
    eachAddressMatch(String(text == null ? '' : text), function (s) { out.push(s); });
    return out;
  }

  function inSkippedSubtree(node, root) {
    for (var el = node.parentNode; el && el.nodeType === 1; el = el.parentNode) {
      var tn = el.tagName ? String(el.tagName).toUpperCase() : '';
      if (SKIP_TAGS[tn]) { return true; }
      if (el.matches && el.matches(DRAFT_SEL)) { return true; }
      if (el === root) { break; }
    }
    return false;
  }

  function linkifyTextNode(node) {
    var text = node.nodeValue;
    var frag = null, last = 0;
    eachAddressMatch(text, function (matched, index) {
      var url = addrUrl(matched.replace(/\s+/g, ' ').trim());
      if (!url) { return; }
      if (!frag) { frag = document.createDocumentFragment(); }
      if (index > last) { frag.appendChild(document.createTextNode(text.slice(last, index))); }
      var a = document.createElement('a');
      a.setAttribute('href', url);
      a.setAttribute('target', '_blank');
      a.setAttribute('rel', 'noopener');
      a.className = 'zana-addr-link';
      a.textContent = matched;
      frag.appendChild(a);
      last = index + matched.length;
    });
    if (frag) {
      if (last < text.length) { frag.appendChild(document.createTextNode(text.slice(last))); }
      if (node.parentNode) { node.parentNode.replaceChild(frag, node); }
    }
  }

  function linkifyAddresses(root) {
    if (!root || typeof document === 'undefined' || !document.createTreeWalker) { return; }
    if (root.nodeType === 1 && root.closest && root.closest(DRAFT_SEL)) { return; }
    var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT, {
      acceptNode: function (n) {
        if (!n.nodeValue) { return NodeFilter.FILTER_REJECT; }
        ADDR_RE.lastIndex = 0;
        if (!ADDR_RE.test(n.nodeValue)) { return NodeFilter.FILTER_REJECT; }
        if (inSkippedSubtree(n, root)) { return NodeFilter.FILTER_REJECT; }
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var targets = [], tn;
    while ((tn = walker.nextNode())) { targets.push(tn); }
    for (var i = 0; i < targets.length; i++) { linkifyTextNode(targets[i]); }
  }

  /* ── start ─────────────────────────────────────────────────────────────────────────────────────── */

  /**
   * Every way into the chat lands here. The shell's own launcher (Bridge.loadApp) would draw this app as an empty page
   * of its own, so the chat claims its launches: Messages' "From your chat", Charts' "Ask the chat" and any other app
   * that opens it by id reach open() with their options, as the home screen's openApp() already does.
   */
  function claimLaunches() {
    var B = window.Bridge;
    if (!B || typeof B.loadApp !== 'function' || B.loadApp.__zanaChat) { return; }
    var shell = B.loadApp;
    var mine = function (appId, options) {
      if (appId === (CFG.appId || 'sales-analytics')) { open(options || {}); return; }
      return shell.apply(this, arguments);
    };
    mine.__zanaChat = true;
    B.loadApp = mine;
  }

  function init() {
    if (state.booted) { return; }
    state.booted = true;
    claimLaunches();
    ensureNav();
    ensureSubview();
    // The digest / recall deep link: #zana-session=<id>; a tapped "your answer
    // is ready" notification: ?zana_session=<id> (taken out of the address once read, so a reload starts at home).
    var m = (window.location.hash || '').match(/#zana-session=(\d+)/);
    var q = (window.location.search || '').match(/[?&]zana_session=(\d+)/);
    if (q && window.history && typeof window.history.replaceState === 'function') {
      try {
        var rest = window.location.search.replace(/([?&])zana_session=\d+&?/, '$1').replace(/[?&]$/, '');
        window.history.replaceState(window.history.state, '', window.location.pathname + rest + window.location.hash);
      } catch (e) { /* the address stays */ }
    }
    if (m || q) { open({ session: parseInt((m || q)[1], 10) }); return; }
    if (SHARED) {
      setInterval(sharedLook, SHARED_LOOK_MS);
      document.addEventListener('visibilitychange', function () { if (!document.hidden) { sharedLook(); } });
    }
    if ((window.location.hash || '') === '#zana-chat') {   // back from turning customer view on or off
      showChat();
      try { window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search); } catch (e2) { /* the address stays */ }
    }
  }

  window.ZanaChat = { open: open, showChat: showChat, ajax: ajax, newChat: newChat };
  // For a card another script of this app draws: the chat's REST request, a message sent as the person, an answer redrawn.
  window.ZanaChat.api = api;
  window.ZanaChat.rest = rest;
  window.ZanaChat.send = send;
  window.ZanaChat.fill = fillAnswer;
  window.ZanaChat.draw = drawWords;
  window.ZanaChat.when = whenWords;
  // The start of a message put in the box for the person to go on with, after whatever stands there.
  window.ZanaChat.type = function (words) {
    var ta = document.getElementById('zana-input');
    if (!ta) { return; }
    ta.value = [(ta.value || '').trim(), String(words)].filter(Boolean).join('\n');
    sizeInput(ta);
    updateSend();
    try { ta.focus(); } catch (e) { /* not focusable yet */ }
  };
  // The address matcher and linkifier, for the test harness and for another surface that wants them.
  window.ZanaChat.matchAddresses = matchAddresses;
  window.ZanaChat.linkifyAddresses = linkifyAddresses;
  // Another script of this app may add to a drawn card, to the "About you" sheet, or under an opened estimate, and hears of a
  // pressed Confirm card: ZanaChat.on('card' | 'memory' | 'estimate' | 'settled', fn). In the list of chats it may add over
  // the list ('chats'), to a chat's row ('chatRow') and to its menu ('chatMenu'); 'chat' says which chat is shown now
  // ({ id, sharing }, as the server gave it), or null for a new one. What it adds is its own; if it throws, what is drawn stays as it was.
  function hook(name, a, b, c) {
    (hooks[name] || []).forEach(function (fn) { try { fn(a, b, c); } catch (e) { /* the add-on's own trouble */ } });
  }
  window.ZanaChat.on = function (name, fn) { if (typeof fn === 'function') { (hooks[name] = hooks[name] || []).push(fn); } };
  window.ZanaChat.sessionId = function () { return state.sessionId || 0; };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
