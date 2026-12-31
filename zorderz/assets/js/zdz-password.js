/*
 * Settings → Password: the second way in, for a site that has it turned on (ZDZ_Password_Signin). Says whether one is set,
 * and opens a sheet to set one: the person's own words, or five random ones made for them. The rule is the server's; its
 * answer is said in the sheet. Nothing typed here is kept in the browser.
 */
(function () {
  'use strict';

  var d = document;
  var P = (window.zdzData && zdzData.password) || null;

  function el(tag, cls, text) { var n = d.createElement(tag); if (cls) { n.className = cls; } if (text) { n.textContent = text; } return n; }
  function rest(path, body) { return ZDZ.ui.rest(P.url + path, { method: 'POST', body: body || {} }); }

  function draw() {
    var host = d.getElementById('settings-password');
    if (!host || !P || !window.ZDZ || !ZDZ.ui) { return; }
    var T = P.text;
    host.hidden = false;
    host.innerHTML = '';
    host.appendChild(el('h4', '', T.title));
    host.appendChild(el('p', 'zdz-day-sub', (P.has ? T.isSet + ' ' : '') + T.why));
    var b = el('button', 'btn btn-outline w-full', P.has ? T.change : T.set);
    b.type = 'button';
    b.style.marginTop = '12px';
    b.addEventListener('click', function () { ask(); });
    host.appendChild(b);
  }

  /** before: called when it is saved, before the page starts again. */
  function ask(before) {
    var T = P.text, body = el('form', 'zdz-pw-sheet'), label = el('label', '', T.box), box = el('input'), user = el('input'), row = el('div', 'zdz-pw-row'), keep = el('p', 'zdz-day-sub', T.keep);
    // the phone's own password keeper needs to know whose it is
    user.type = 'email'; user.autocomplete = 'username'; user.value = P.email || ''; user.hidden = true; user.tabIndex = -1;
    box.type = 'password'; box.id = 'zdz-pw-new'; box.autocomplete = 'new-password'; box.maxLength = 128; box.setAttribute('autocapitalize', 'none'); box.setAttribute('autocorrect', 'off'); box.spellcheck = false;
    label.htmlFor = box.id;
    var show = el('button', 'zdz-btn zdz-btn--secondary', T.show), make = el('button', 'zdz-btn zdz-btn--secondary', T.make);
    show.type = make.type = 'button';
    function seen(on) { box.type = on ? 'text' : 'password'; show.textContent = on ? T.hide : T.show; }
    show.addEventListener('click', function () { seen(box.type === 'password'); });
    make.addEventListener('click', function () { ZDZ.ui.busy(make, function () { return rest('/suggest'); }).then(function (r) { box.value = r.password; seen(true); sheet.status('', ''); }, function (e) { sheet.status(e.message, 'error'); }); });
    body.appendChild(user);
    body.appendChild(label);
    body.appendChild(box);
    body.appendChild(el('p', 'zdz-day-sub', String(T.rule).replace('%d', P.min)));
    row.appendChild(make);
    row.appendChild(show);
    body.appendChild(row);
    body.appendChild(keep);
    var save = function () {
      return rest('/set', { password: box.value }).then(function () {
        if (window.showToast) { window.showToast(T.saved); }
        if (typeof before === 'function') { before(); }
        setTimeout(function () { window.location.reload(); }, 600);   // this device has a new sign-in: the page starts again with it
      });
    };
    var sheet = ZDZ.ui.sheet({ title: P.has ? T.change : T.set, body: body, actions: [{ label: T.cancel, kind: 'secondary' }, { label: T.save, kind: 'primary', onClick: save }] });
    body.addEventListener('submit', function (e) { e.preventDefault(); var go = sheet.el.querySelector('.zdz-btn--primary'); if (go) { go.click(); } });
    setTimeout(function () { box.focus(); }, 300);
  }

  window.ZDZPassword = { ask: ask, may: function () { return !!P; } };
  d.addEventListener('DOMContentLoaded', draw);
})();
