/**
 * Zorderz Analytics — messages out of the person's own mailbox, in a chat answer.
 *
 * "What did Alex send me?" is answered by the Email app with a list of messages (chat-kit.js reads it: a card of kind
 * `mail`). Each one is a line with its number, subject, who and when; opened, it shows its words. "View full email" and
 * "View attachments" ask the Email app's own doors, which give a person nothing but their own messages. Pictures are
 * shown in place and open large; any other file is named, to be opened in Email.
 *
 * Every word of a message is written as text, never as HTML.
 */
(function () {
  'use strict';

  var CFG = window.zanaChat || {};
  var I18N = CFG.i18n || {};

  function t(key, fallback) { return I18N[key] ? String(I18N[key]) : (fallback || ''); }
  function put(text, value) { return String(text).split('%s').join(value); }
  function h(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text != null) { e.textContent = String(text); }
    return e;
  }
  function btn(text) {
    var b = h('button', 'zdz-btn zdz-btn--secondary zdz-btn--sm', text);
    b.type = 'button';
    return b;
  }

  /** May the page ask for a message at all? Not on the shared device, not in Privacy View, not without the Email app. */
  function canAsk() { return !!(CFG.mailUrl && CFG.features && CFG.features.mail && window.ZanaChat && window.ZanaChat.rest); }
  function ask(path) { return window.ZanaChat.rest(String(CFG.mailUrl) + path, { retry: 0 }); }

  /** A button that asks once at a time: work() draws what came; when it fails the button is there again, with a line. */
  function press(button, holder, work, failed) {
    button.addEventListener('click', function () {
      if (button.disabled) { return; }
      var was = button.textContent;
      var old = holder.querySelector('.zana-mail-err');
      if (old) { old.remove(); }
      button.disabled = true;
      button.textContent = t('loading', 'Loading…');
      work().catch(function () {
        button.disabled = false;
        button.textContent = was;
        var e = h('p', 'zana-mail-err', failed);
        e.setAttribute('role', 'status');
        holder.appendChild(e);
      });
    });
  }

  function one(m, n, open) {
    var box = h('details', 'zana-mail-item');
    if (open) { box.open = true; box.setAttribute('open', ''); }
    var sum = h('summary', 'zana-mail-sum');
    sum.appendChild(h('span', 'zana-mail-subject', '#' + n + ' ' + (m.subject || t('mailNoSubject', '(no subject)'))));
    var meta = [m.who ? put(m.got ? t('mailFrom', 'from %s') : t('mailTo', 'to %s'), m.who) : '', m.date].filter(Boolean).join(' · ');
    if (meta) { sum.appendChild(h('span', 'zana-mail-meta', meta)); }
    var first = m.body.split('\n').map(function (x) { return x.trim(); }).filter(Boolean)[0] || '';
    if (first) { sum.appendChild(h('span', 'zana-mail-first', first.length > 120 ? first.slice(0, 120) + '…' : first)); }
    box.appendChild(sum);

    var words = h('div', 'zana-mail-body', m.body || t('mailNoText', ''));
    box.appendChild(words);
    if (!m.id || !canAsk()) { return box; }
    var acts = h('div', 'zana-card-actions');
    var full = btn(t('mailFull', 'View full email'));
    press(full, acts, function () {
      return ask('/message/' + m.id).then(function (r) {
        var text = r && r.message && typeof r.message.body_text === 'string' ? r.message.body_text : '';
        if (!text) { throw new Error('empty'); }
        words.textContent = text;
        words.classList.add('is-full');
        full.remove();
      });
    }, t('mailFullFailed'));
    acts.appendChild(full);
    if (m.files) {
      var files = btn(t('mailFiles', 'View attachments'));
      var shown = h('div', 'zana-mail-files');
      press(files, acts, function () {
        return ask('/message/' + m.id + '/attachments').then(function (r) { drawFiles(shown, m.id, r || {}); files.remove(); });
      }, t('mailFilesFailed'));
      acts.appendChild(files);
      box.appendChild(acts);
      box.appendChild(shown);
      return box;
    }
    box.appendChild(acts);
    return box;
  }

  function drawFiles(into, id, r) {
    var pics = Array.isArray(r.images) ? r.images : [];
    var rest = Array.isArray(r.others) ? r.others : [];
    into.textContent = '';
    if (!pics.length && !rest.length) { into.appendChild(h('p', 'zana-card-note', t('mailNoFiles'))); }
    pics.forEach(function (p) {
      var name = String((p && p.name) || t('mailPicture', 'Picture'));
      var b = h('button', 'zana-mail-pic');
      b.type = 'button';
      b.disabled = true;
      b.setAttribute('aria-label', t('mailPictureLarge', 'Show the picture large') + ': ' + name);
      var img = h('img');
      img.alt = name;
      b.appendChild(img);
      into.appendChild(b);
      ask('/message/' + id + '/attachment?att=' + encodeURIComponent(String((p && p.att_id) || ''))).then(function (d) {
        if (!d || !d.ok || !d.data_b64 || !/^image\/[a-z0-9.+-]+$/i.test(String(d.content_type || ''))) { throw new Error('none'); }
        img.src = 'data:' + d.content_type + ';base64,' + d.data_b64;
        b.disabled = false;
        b.addEventListener('click', function () { large(img.src, name); });
      }).catch(function () {
        into.insertBefore(h('p', 'zana-card-note', put(t('mailPictureGone', '%s'), name)), b);
        b.remove();
      });
    });
    rest.forEach(function (o) { into.appendChild(h('p', 'zana-card-note', put(t('mailFileOnly', '%s'), String((o && o.name) || '')))); });
  }

  /** The picture at the size of the screen, on the kit's sheet: Back and Close put it away. */
  function large(src, name) {
    var k = window.ZDZ && window.ZDZ.ui;
    if (!k || !k.sheet) { return; }
    var big = h('img', 'zana-mail-large');
    big.src = src;
    big.alt = name;
    k.sheet({ title: name, body: big, actions: [{ label: t('close', 'Close') }] });
  }

  window.ZanaCards = window.ZanaCards || {};
  window.ZanaCards.mail = function (c) {
    var box = h('div', 'zana-card zana-mail-card');
    c.items.forEach(function (m, i) { box.appendChild(one(m, i + 1, c.open)); });
    return box;
  };
})();
