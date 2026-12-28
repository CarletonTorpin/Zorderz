/**
 * Zorderz Analytics: sharing a chat with the administrators, on the chat's page.
 *
 * On the page only where the business allows it (Zorderz → Chat), and only for whom the server says so (zanaSharing: share,
 * read). For everybody who may share:
 *   - in the list of chats, "Sharing": all of one's chats on or off, and who of the administrators opened which chat, when;
 *   - in a chat's menu, "Share" and "Stop sharing" for that one; a shared chat says "Shared" under its name;
 *   - over a shared chat a band that says so, with who opened it last and a way to stop.
 * For an administrator, "Shared with you" in the same place: the people who share, their chats, and one chat to read. There is
 * nothing to press in a chat somebody shared: it is read here and nowhere else.
 *
 * Sharing is asked about once in plain words before it starts; stopping is done at once. The server decides everything
 * (ZANA_Chat_Sharing); what stands here is only what it said. Every word is written as text, never as HTML.
 */
(function () {
  'use strict';

  var CFG = window.zanaSharing || {};
  var I18N = CFG.i18n || {};
  var C = window.ZanaChat;
  if (!C || typeof C.on !== 'function' || !(CFG.share || CFG.read)) { return; }
  var all = !!CFG.all && CFG.all !== '0';   // this person shares every chat

  function t(key) { return I18N[key] != null ? String(I18N[key]) : ''; }
  function kit() { return (window.ZDZ && window.ZDZ.ui) || null; }
  function h(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text != null) { e.textContent = String(text); }
    return e;
  }
  function btn(cls, text) {
    var b = h('button', cls, text);
    b.type = 'button';
    return b;
  }
  function post(path, body) { return C.api(path, { method: 'POST', body: body, retry: 0 }); }
  function say(e) { return e && e.message ? String(e.message) : ''; }
  function when(iso) {
    var ms = Date.parse(iso || '');
    return isNaN(ms) ? '' : C.when(ms);
  }
  function openedBy(o) { return t('openedBy').replace('%1$s', o.who).replace('%2$s', when(o.at)); }
  /** A question before something starts: its words, and the one button that does it. */
  function ask(words, go, run) {
    var k = kit();
    if (k && k.sheet) { k.sheet({ title: t('title'), body: h('p', null, words), actions: [{ label: go, kind: 'primary', onClick: run }, { label: t('cancel') }] }); }
  }

  /* ── over the chat that is open ── */

  var band = null;
  /** chat: what the server said of it ({ id, sharing: { shared, all, opened } }), or null for a new one. */
  function paint(chat) {
    if (band) { band.remove(); band = null; }
    var s = (chat && chat.sharing) || (all ? { shared: true, all: true, opened: [] } : null);
    var box = document.getElementById('zana-messages');
    if (!CFG.share || !s || !box || !box.parentNode) { return; }
    band = h('div', 'zana-note zana-customer-note zana-share-note');
    var words = h('span', null, !s.shared ? t('bandOff') : s.all ? t('bandAll') : t('band'));
    (s.opened || []).slice(0, 1).forEach(function (o) { words.appendChild(h('span', 'zana-share-opened', openedBy(o))); });
    band.appendChild(words);
    if (s.shared) {
      var b = btn('zana-customer-off', s.all ? t('button') : t('unshare'));
      b.addEventListener('click', function () {
        if (s.all) { sharing(); return; }
        b.disabled = true;
        post('/session/' + chat.id + '/share', { shared: false }).then(function () { paint({ id: chat.id, sharing: { shared: false, opened: s.opened } }); }, function (e) { b.disabled = false; toast(say(e)); });
      });
      band.appendChild(b);
    }
    box.parentNode.insertBefore(band, box);
  }
  function toast(words) { var k = kit(); if (k && k.toast) { k.toast(words, { kind: 'error' }); } }
  /** The chat behind the list may be the one that was just shared, or not any more. */
  function repaint(id, shared) { if (C.sessionId() === id) { paint({ id: id, sharing: shared || all ? { shared: true, all: all, opened: [] } : null }); } }

  C.on('chat', paint);
  if (all) { paint(null); }

  /* ── the list of chats ── */

  C.on('chats', function (body, reload) {
    var row = h('div', 'zana-share-bar');
    if (CFG.share) {
      var mine = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', t('button'));
      mine.addEventListener('click', function () { sharing(reload); });
      row.appendChild(mine);
    }
    if (CFG.read) {
      var read = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', t('readButton'));
      read.addEventListener('click', reading);
      row.appendChild(read);
    }
    body.appendChild(row);
  });
  if (CFG.share) {
    C.on('chatRow', function (row, chat) {
      if (chat.shared || all) { row.appendChild(h('span', 'zana-chat-row-meta zana-share-mark', t('shared'))); }
    });
    C.on('chatMenu', function (acts, chat, done) {
      if (all) { return; }   // every chat is shared: it is stopped for all of them, under "Sharing"
      var on = !!chat.shared;
      var b = btn('zdz-btn zdz-btn--quiet zdz-btn--sm', on ? t('unshare') : t('share'));
      var run = function () {
        return post('/session/' + chat.id + '/share', { shared: !on }).then(function (r) {
          chat.shared = !!(r && r.shared);
          repaint(parseInt(chat.id, 10) || 0, chat.shared);
          done('');
        });
      };
      b.addEventListener('click', function () {
        if (!on) { ask(t('askOne'), t('shareOne'), run); return; }
        b.disabled = true;
        run().catch(function (e) { b.disabled = false; done(say(e)); });
      });
      acts.appendChild(b);
    });
  }

  /* ── "Sharing": one's own ── */

  function sharing(changed) {
    var k = kit();
    if (!k || !k.sheet) { return; }
    var body = h('div', 'zana-share-sheet');
    var state = h('p', 'zana-mem-intro', t('loading'));
    var acts = h('div', 'zana-card-actions');
    var list = h('div');
    [state, acts, list].forEach(function (x) { body.appendChild(x); });
    k.sheet({ title: t('title'), body: body, actions: [{ label: t('close') }] });
    function draw(r) {
      all = !!r.all;
      state.textContent = all ? t('allOn') : r.one ? t('someOn').replace('%d', String(r.one)) : t('noneOn');
      acts.textContent = '';
      if (all || r.one) {
        var off = btn('zdz-btn zdz-btn--secondary', t('stopAll'));
        off.addEventListener('click', function () { off.disabled = true; set(false).catch(function (e) { off.disabled = false; state.textContent = say(e); }); });
        acts.appendChild(off);
      }
      if (!all) {
        var on = btn('zdz-btn zdz-btn--secondary', t('shareAll'));
        on.addEventListener('click', function () { ask(t('askAll'), t('shareAll'), function () { return set(true); }); });
        acts.appendChild(on);
      }
      list.textContent = '';
      list.appendChild(h('h3', 'zana-share-h', t('openedHead')));
      var rows = r.opened || [];
      if (!rows.length) { list.appendChild(h('p', 'zana-mem-empty', t('openedNone'))); return; }
      var ul = h('ul', 'zana-chat-list');
      rows.forEach(function (o) {
        var li = h('li', 'zana-mem-item');
        li.appendChild(h('div', null, o.title || t('untitled')));
        li.appendChild(h('div', 'zana-mem-meta', openedBy(o)));
        ul.appendChild(li);
      });
      list.appendChild(ul);
    }
    function set(on) {
      return post('/sharing', { all: on }).then(function (r) {
        draw(r || {});
        paint(all ? null : { id: C.sessionId(), sharing: null });
        if (changed) { changed(); }   // the list behind says which are shared
      });
    }
    C.api('/sharing').then(draw, function (e) { state.textContent = say(e); });
  }

  /* ── "Shared with you": an administrator reads ── */

  function reading() {
    var k = kit();
    if (!k || !k.sheet) { return; }
    var body = h('div', 'zana-share-read');
    k.sheet({ title: t('readTitle'), body: body, actions: [{ label: t('close') }] });
    var run = 0;
    /** One screen of the sheet: what leads back, its name, and a line until its rows are there. */
    function screen(back, name) {
      run++;
      body.textContent = '';
      if (back) {
        var b = btn('zdz-btn zdz-btn--quiet zdz-btn--sm zana-share-back', t('back'));
        b.addEventListener('click', back);
        body.appendChild(b);
      }
      if (name) { body.appendChild(h('h3', 'zana-share-h', name)); }
      var place = h('div');
      place.setAttribute('aria-live', 'polite');
      place.appendChild(h('p', 'zana-mem-empty', t('loading')));
      body.appendChild(place);
      return place;
    }
    /** Asks the server and draws its answer, unless another screen was opened meanwhile. */
    function load(path, place, draw) {
      var mine = ++run;
      C.api(path).then(function (r) { if (mine === run) { place.textContent = ''; draw(r || {}); } }, function (e) { if (mine === run) { place.textContent = ''; place.appendChild(h('p', 'zana-mem-empty', say(e))); } });
    }
    function rowOf(title, meta, go) {
      var li = h('li', 'zana-chat-item');
      var b = btn('zana-chat-row');
      b.appendChild(h('span', 'zana-chat-row-title', title));
      b.appendChild(h('span', 'zana-chat-row-meta', meta));
      b.addEventListener('click', go);
      li.appendChild(b);
      return li;
    }
    function people() {
      var place = screen(null, '');
      body.insertBefore(h('p', 'zana-mem-intro', t('readIntro')), place);
      load('/shared', place, function (r) {
        var rows = r.people || [];
        if (!rows.length) { place.appendChild(h('p', 'zana-mem-empty', t('readNone'))); return; }
        var ul = h('ul', 'zana-chat-list');
        rows.forEach(function (p) {
          ul.appendChild(rowOf(p.name, [t('chats').replace('%d', String(p.chats)), when(p.last)].filter(Boolean).join(' · '), function () { chats(p); }));
        });
        place.appendChild(ul);
      });
    }
    function chats(p) {
      var place = screen(people, p.name);
      var find = document.createElement('input');
      find.type = 'search';
      find.className = 'zana-chats-find';
      find.placeholder = t('find');
      find.setAttribute('aria-label', t('find'));
      body.insertBefore(find, place);
      var look = function () {
        var q = (find.value || '').trim();
        load('/shared/' + p.id + (q ? '?search=' + encodeURIComponent(q) : ''), place, function (r) {
          var rows = r.chats || [];
          if (!rows.length) { place.appendChild(h('p', 'zana-mem-empty', t('noChats'))); return; }
          var ul = h('ul', 'zana-chat-list');
          rows.forEach(function (c) { ul.appendChild(rowOf(c.title || t('untitled'), [when(c.updated_at), t('messages').replace('%d', String(c.messages))].filter(Boolean).join(' · '), function () { one(p, c); })); });
          place.appendChild(ul);
        });
      };
      var typing = null, last = '';
      find.addEventListener('input', function () {
        clearTimeout(typing);
        typing = setTimeout(function () { var q = (find.value || '').trim(); if (q !== last) { last = q; look(); } }, 400);
      });
      look();
    }
    function one(p, c) {
      var place = screen(function () { chats(p); }, p.name + ': ' + (c.title || t('untitled')));
      load('/shared/chat/' + c.id, place, function (r) {
        (r.messages || []).forEach(function (m) {
          var mine = m.role !== 'assistant';
          var box = h('div', 'zana-share-said' + (mine ? ' is-person' : ''));
          box.appendChild(h('div', 'zana-share-who', (mine ? r.name : t('assistant')) + ' · ' + when(m.created_at)));
          var words = h('div', 'zana-msg-body');
          if (mine) { words.className += ' is-typed'; words.textContent = m.body; } else { C.draw(words, m.body); }
          box.appendChild(words);
          place.appendChild(box);
        });
      });
    }
    people();
  }
})();
