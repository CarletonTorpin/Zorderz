/**
 * Zorderz Analytics — an estimate opened in the chat, with what the person may do on it.
 *
 * Under the paper: "Change" turns the quantities and prices into boxes, "Send to customer" asks for the email the Estimates
 * app sends, "Change in words" starts a message about it. Save and Send write nothing: each asks the server for a Confirm card
 * (POST action/hold), which says line by line what would happen, and only its press does it. After that the estimate is read
 * again. The server decides what may be changed and says why something may not (the Estimates app's own rules).
 *
 * Every word is written as text, never as HTML.
 */
(function () {
  'use strict';

  var CFG = window.zanaChat || {};
  var I18N = CFG.i18n || {};
  var C = window.ZanaChat;
  if (!C || typeof C.on !== 'function') { return; }

  function t(key, fallback) { return I18N[key] ? String(I18N[key]) : (fallback || ''); }
  function h(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) { e.className = cls; }
    if (text != null) { e.textContent = String(text); }
    return e;
  }
  function btn(cls, text) {
    var b = h('button', 'zdz-btn ' + cls, text);
    b.type = 'button';
    return b;
  }
  /** A number as the person types one: with their own decimal mark, where the kit knows it. */
  function typed(v) {
    var k = window.ZDZ && window.ZDZ.ui;
    return v == null ? '' : (k && k.typedNumber ? k.typedNumber(v) : String(v));
  }

  C.on('estimate', function (mount, card, again) {
    var can = card.can || {};
    var box = h('div', 'zana-est');
    box.setAttribute('data-no-linkify', '1');
    if (card.note) { box.appendChild(h('p', 'zana-card-note', card.note)); }
    var acts = h('div', 'zana-card-actions');
    var held = h('div', 'zana-est-held');
    held.setAttribute('aria-live', 'polite');
    var change = null, send = null;
    if (can.qty || can.rate) {
      change = btn('zdz-btn--secondary', t('estChange', 'Change'));
      change.addEventListener('click', function () { edit(); });
      acts.appendChild(change);
    }
    if (can.send) {
      send = btn('zdz-btn--secondary', t('estSend', 'Send to customer'));
      send.addEventListener('click', function () { hold('estimate.send', {}, send); });
      acts.appendChild(send);
    }
    if (can.qty || can.rate) {
      var words = btn('zdz-btn--quiet', t('estWords', 'Change in words'));
      words.addEventListener('click', function () { C.type(t('estWordsStart', 'Change estimate #%s: ').replace('%s', card.number)); });
      acts.appendChild(words);
    }
    if (acts.childNodes.length) { box.appendChild(acts); }
    box.appendChild(held);
    if (!box.childNodes.length) { return; }
    mount.appendChild(box);

    /** Ask for a change: what comes back is a Confirm card, or why not. */
    function hold(verb, args, button) {
      if (button.disabled) { return; }
      button.disabled = true;
      held.textContent = '';
      args.estimate_number = card.number;
      C.api('/action/hold', { method: 'POST', body: { session_id: C.sessionId(), verb: verb, args: args }, retry: 0 }).then(function (r) {
        button.disabled = false;
        C.draw(held, String((r && r.answer) || t('notDone', 'That did not go through.')));
      }, function (e) {
        button.disabled = false;
        held.textContent = '';
        var line = h('p', 'zana-card-note', (e && e.message) || t('notDone', 'That did not go through.'));
        line.setAttribute('role', 'alert');
        held.appendChild(line);
      });
    }
    held.__zanaDone = function (ok, kind) { if (ok && kind === 'confirm') { setTimeout(again, 2500); } };

    function edit() {
      if (box.querySelector('.zana-est-edit')) { return; }
      held.textContent = '';
      acts.hidden = true;
      var form = h('form', 'zana-est-edit');
      var rows = [];
      (card.lines || []).forEach(function (l, i) {
        var row = h('div', 'zana-est-line');
        row.appendChild(h('span', 'zana-est-name', l.name));
        var one = { line: i };
        [['qty', can.qty, l.qty, t('estQty', 'Quantity')], ['rate', can.rate, l.rate, t('estPrice', 'Price')]].forEach(function (f) {
          if (!f[1] || f[2] == null) { return; }
          var label = h('label', 'zana-est-box');
          label.appendChild(h('span', null, f[3]));
          var inp = h('input');
          inp.type = 'text';
          inp.setAttribute('inputmode', 'decimal');
          inp.setAttribute('aria-label', f[3] + ': ' + l.name);
          inp.value = typed(f[2]);
          label.appendChild(inp);
          row.appendChild(label);
          one[f[0]] = { box: inp, was: inp.value };
        });
        rows.push(one);
        form.appendChild(row);
      });
      var bar = h('div', 'zana-card-actions');
      var save = h('button', 'zdz-btn zdz-btn--primary', t('save', 'Save'));
      save.type = 'submit';
      var no = btn('zdz-btn--quiet', t('cancel', 'Cancel'));
      no.addEventListener('click', function () { form.remove(); held.textContent = ''; acts.hidden = false; });
      bar.appendChild(save);
      bar.appendChild(no);
      form.appendChild(bar);
      form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        var changes = [];
        rows.forEach(function (r) {
          ['qty', 'rate'].forEach(function (k) {
            var f = r[k];
            if (f && String(f.box.value).trim() !== f.was) { changes.push({ type: k, line: r.line, to: String(f.box.value).trim() }); }
          });
        });
        hold('estimate.modify', { base: card.base, changes: changes }, save);   // with nothing changed, the server says so
      });
      box.insertBefore(form, held);
      var first = form.querySelector('input');
      if (first) { try { first.focus(); } catch (e) { /* not focusable yet */ } }
    }
  });

  // The Confirm card under an estimate was pressed: the estimate as it is now, once its answer was read.
  C.on('settled', function (box, ok, kind) {
    var n = box;
    while (n && !n.__zanaDone) { n = n.parentNode; }
    if (n) { n.__zanaDone(ok, kind); }
  });
})();
