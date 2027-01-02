/**
 * Notes: the page script. Publishes window.ZDZNotes:
 *
 *   mountWidget( el )            the home card: "Note", "My notes" and today's reminders, with Done
 *   open( { origin, projectId, mktKey, label, onSaved } )   the Note sheet: the words, then, saved, what the app kept and
 *                                three choices: which job, who sees it, when it comes up
 *   mine()                       My notes
 *   slot( 'project', id )        markup for "Notes for this job", safe to put in a template ('' when there is nothing to
 *   slot( 'mkt', 'signs:13' )    draw with); the same on a marketing item's card
 *                                slot( 'project', id, { job: 12 } ): opened from that job, whose own lead in the CRM a
 *                                shared note can be copied to
 *   mount( root )                fills every slot under root
 *   askRoute( q )                the ask bar's row for a reminder, or null for any other ask
 *   remind( q )                  saves the reminder in those words at once and shows what was kept, with Undo
 *
 * Everything is decided on the server (ZNOTE_Notes, ZNOTE_Today, ZNOTE_Remind); the page shows what it is sent. Text is put
 * in as text, never as markup. A Project's id is text: it is checked, quoted and passed on as it is, never made a number.
 * Every word comes from znoteApp.i18n (ZNOTE_App::words()). Without the theme's kit (ZDZ.ui) nothing is drawn.
 */
(function (w, d) {
  'use strict';
  if (w.ZDZNotes) { return; }

  var PID = /^[A-Za-z0-9_-]{1,64}$/;                        // a Project's id
  var MKT_KEY = /^[a-z][a-z0-9_-]{0,23}:[1-9]\d{0,11}$/;    // a marketing item's key
  var JOB = /^[1-9]\d{0,11}$/;                               // a job the notes are opened from

  function cfg() { return w.znoteApp || {}; }
  function pv() { return cfg().pv === 'on'; }               // an account in Privacy View: the server holds every rule
  function jobs() { return cfg().jobs === 'on'; }           // does an app answer for jobs on this site?
  function kit() {
    var ui = w.ZDZ && w.ZDZ.ui;
    return ui && typeof ui.sheet === 'function' && typeof ui.ajax === 'function' ? ui : null;
  }

  /** The words for a key; the first %s, %d takes what is put in. */
  function t(key, put) {
    var s = (cfg().i18n || {})[key];
    s = typeof s === 'string' ? s : '';
    return put === undefined ? s : s.replace(/%(?:\d\$)?[sd]/, function () { return String(put); });
  }

  function ajax(action, data) {
    var o = data || {};
    o.nonce = cfg().nonce;
    return kit().ajax(action, o);
  }
  function h(tag, cls, text) {
    var e = d.createElement(tag);
    if (cls) { e.className = cls; }
    if (text !== undefined && text !== null) { e.textContent = String(text); }
    return e;
  }
  function btn(label, kind, extra) {
    var b = h('button', 'zdz-btn zdz-btn--' + (kind || 'secondary') + (extra ? ' ' + extra : ''), label);
    b.type = 'button';
    return b;
  }
  function clear(el) { while (el && el.firstChild) { el.removeChild(el.firstChild); } }
  function err(e) { return (e && e.message) || t('failed'); }
  function say(el, text, kind) { el.textContent = text; el.className = 'znote-said' + (kind ? ' is-' + kind : ''); }
  function loader(tag, label) {
    var l = h(tag, 'znote-loading');
    var ui = kit();
    if (ui && ui.loadingHtml) { l.innerHTML = ui.loadingHtml(label); }   // the kit's own markup
    return l;
  }
  function pid(v) { return typeof v === 'string' && PID.test(v) ? v : ''; }

  /* ------------------------------------------------------------------ where the phone is */

  // Asked when the Note sheet opens, so a fix is usually there by Save. Never waited for, and asked only where some app
  // makes use of it.
  function locate() {
    var st = { fix: null };
    if (pv() || cfg().place !== 'on') { return st; }
    try {
      if (w.navigator && w.navigator.geolocation && w.isSecureContext !== false) {
        w.navigator.geolocation.getCurrentPosition(function (p) {
          if (p && p.coords) { st.fix = { lat: p.coords.latitude, lng: p.coords.longitude, acc: p.coords.accuracy }; }
        }, function () { /* refused, or no fix: the note says so */ }, { enableHighAccuracy: true, timeout: 15000, maximumAge: 30000 });
      }
    } catch (e) { /* no location */ }
    return st;
  }
  function withFix(data, fix) {
    if (fix) { data.lat = fix.lat; data.lng = fix.lng; data.acc = fix.acc; }
    return data;
  }

  /* ------------------------------------------------------------------ small pieces */

  function who(n) {
    var ui = kit();
    var s = h('span', 'znote-who');
    if (!n.mine && !pv() && ui && typeof ui.personChip === 'function') {   // in Privacy View the writer is a code, not a badge
      var known = ((w.zdzData && w.zdzData.people) || []).some(function (p) { return String(p.id) === String(n.author_id); });
      var tmp = h('span');
      tmp.innerHTML = ui.personChip(known ? n.author_id : String(n.author || '?'), { size: 'sm' });   // the kit's own markup
      if (tmp.firstChild) { s.appendChild(tmp.firstChild); }
    }
    s.appendChild(h('span', 'znote-who-t', n.mine ? t('yourNote') : t('from', n.author)));
    return s;
  }
  function jobWords(n) {
    var a = n.anchor;
    if (!a) { return ''; }
    return a.closed ? t('closedJob') : a.label + (a.city ? ', ' + a.city : '');
  }
  // A job on a button: its street and town, and what tells it from another at the same address.
  function place(c) {
    var at = c.label + (c.city ? ', ' + c.city : '');
    return c.apart ? (at ? at + ' · ' : '') + c.apart : at;
  }
  function mktWhy(n) {
    var k = n.mkt;
    if (k.why === 'opened') { return t(n.mine ? 'whyOpened' : 'there'); }
    if (k.away) { return t('away', k.away); }
    return k.kind === 'hangers' ? t('duringWalk') : t('there');
  }
  function alone() { return cfg().alone === 'on'; }   // one person runs everything: nobody else could see a note
  function meta(n, withJob, withMkt) {
    var m = h('div', 'znote-meta');
    var line = alone() ? h('span', 'znote-who') : who(n);
    var bits = [n.edited ? t('edited', n.written) : n.written];
    if (n.mine && !alone()) { bits.push(n.share === 'job' ? t('onTheJob') : t('justYou')); }
    line.appendChild(h('span', 'znote-meta-t', (alone() ? '' : '· ') + bits.join(' · ')));
    m.appendChild(line);
    if (withJob && n.anchor) { m.appendChild(h('span', 'znote-meta-job', jobWords(n))); }
    if (withMkt && n.mkt && n.mkt.label) { m.appendChild(h('span', 'znote-meta-job znote-meta-mkt', n.mkt.label)); }
    return m;
  }

  /* ------------------------------------------------------------------ the note, saved: what was kept, and three choices */

  function details(box, n, opts) {
    opts = opts || {};
    clear(box);
    var status = h('p', 'znote-said');
    status.setAttribute('role', 'status');

    // Send a change, then draw the note as the server sent it back.
    function change(b, action, data, what) {
      b.addEventListener('click', function () {
        kit().busy(b, function () {
          say(status, '');
          return ajax(action, typeof data === 'function' ? data() : data).then(function (r) {
            var next = r && r.note ? r.note : n;
            details(box, next, { said: r && r.said, ask: next.anchor ? [] : opts.ask, onChange: opts.onChange, job: opts.job });
            if (opts.onChange) { opts.onChange(next, what); }
          }, function (e) { say(status, err(e), 'error'); });
        });
      });
      return b;
    }
    function section(title, extra) {
      var s = h('div', 'znote-sec' + (extra ? ' ' + extra : ''));
      if (title) { s.appendChild(h('h4', 'znote-h', title)); }
      box.appendChild(s);
      return s;
    }

    var words = h('div', 'znote-words');
    words.appendChild(h('p', 'znote-body', n.body));
    box.appendChild(words);
    box.appendChild(meta(n, false, false));
    (opts.said || []).forEach(function (s) { box.appendChild(h('p', 'znote-said is-note', s)); });

    if (n.can_edit) {
      var eb = btn(t('edit'), 'quiet', 'zdz-btn--sm znote-edit');
      eb.addEventListener('click', function () {
        clear(words);
        var ta = h('textarea', 'znote-input');
        ta.value = n.body;
        ta.rows = 4;
        ta.maxLength = +cfg().max || 1000;
        ta.setAttribute('aria-label', t('theNote'));
        var row = h('div', 'znote-row');
        var cn = btn(t('cancel'), 'secondary', 'zdz-btn--sm');
        row.appendChild(change(btn(t('save'), 'primary', 'zdz-btn--sm znote-edit-save'), 'znote_edit', function () { return { id: n.id, body: ta.value }; }, 'edit'));
        row.appendChild(cn);
        words.appendChild(ta);
        words.appendChild(row);
        ta.focus();
        cn.addEventListener('click', function () { details(box, n, opts); });
      });
      words.appendChild(eb);
    }

    // Which job. Nothing about jobs is drawn where no app answers for them.
    var onJob = !!(n.anchor && !n.anchor.closed);
    if ((jobs() && !(alone() && !n.anchor && !(opts.ask && opts.ask.length))) || n.anchor) {
      var job = section(t('job'));
      if (n.anchor) {
        var why = { opened: t('whyOpened'), here: t('whyHere'), photos: t('whyPhotos'), chosen: t('whyChosen'), named: t('whyNamed') }[n.anchor.why] || '';
        job.appendChild(h('p', 'znote-line', jobWords(n) + (onJob && n.mine && why ? ' (' + why + ')' : '')));   // the reason is the writer's
        if (onJob && n.can_edit && n.anchor.why !== 'opened') {
          job.appendChild(change(btn(t('notThisJob'), 'quiet', 'zdz-btn--sm'), 'znote_set_anchor', { id: n.id, project_id: '' }, 'anchor'));
        }
      } else if (n.can_edit && opts.ask && opts.ask.length) {
        job.appendChild(h('p', 'znote-line', t('whichJob')));
        var chips = h('div', 'znote-chips');
        opts.ask.forEach(function (c) {
          chips.appendChild(change(btn(place(c), 'secondary', 'zdz-btn--sm znote-chip'), 'znote_set_anchor', { id: n.id, project_id: pid(c.id) }, 'anchor'));
        });
        var none = btn(t('noneOfThese'), 'quiet', 'zdz-btn--sm znote-chip');
        none.addEventListener('click', function () { details(box, n, { onChange: opts.onChange, job: opts.job }); });
        chips.appendChild(none);
        job.appendChild(chips);
      } else {
        job.appendChild(h('p', 'znote-line', t('noJob')));
      }
    }

    // The marketing it is kept with, and why
    if (n.mkt) {
      var mk = section(t('marketing'), 'znote-mkt');
      mk.appendChild(h('p', 'znote-line', n.mkt.label + ' (' + mktWhy(n) + ')'));
      if (n.can_edit && n.mkt.why !== 'opened') {
        mk.appendChild(change(btn(t('notAboutThis'), 'quiet', 'zdz-btn--sm znote-mkt-no'), 'znote_set_mkt', { id: n.id, key: '' }, 'mkt'));
      }
    }

    if (n.can_edit) {
      // Who sees it: on a job, or, on no job, kept with marketing. No choice on a job the writer can no longer open.
      if (onJob || (n.mkt && !n.anchor)) {
        if (n.charts && n.charts.crew && n.share === 'me') {   // the reader only suggests: the writer's press shares it
          var sug = section('', 'znote-charts');
          sug.appendChild(h('p', 'znote-line', t('crewAsk')));
          var sr = h('div', 'znote-row');
          sr.appendChild(change(btn(n.mkt ? t('crewYesIt') : t('crewYes'), 'primary', 'zdz-btn--sm znote-crew-yes'), 'znote_set_share', { id: n.id, share: 'job' }, 'share'));
          sr.appendChild(change(btn(t('crewNo'), 'secondary', 'zdz-btn--sm znote-crew-no'), 'znote_set_share', { id: n.id, share: 'me' }, 'share'));
          sug.appendChild(sr);
        }
        var sec = section(t('whoSees'));
        var tells = onJob && cfg().tell === 'on';
        var tick = tells ? h('input') : null;
        if (tick) { tick.type = 'checkbox'; }
        var seg = h('div', 'znote-seg');
        seg.setAttribute('role', 'group');
        seg.setAttribute('aria-label', t('whoSees'));
        var everyone = !onJob ? t('everyoneIt') : (n.mkt ? t('everyoneJobMkt', n.mkt.word) : t('everyoneJob'));
        [['me', t('justYou')], ['job', everyone]].forEach(function (o) {
          var on = n.share === o[0];
          var b = btn(o[1], on ? 'primary' : 'secondary', 'zdz-btn--sm znote-share-' + o[0]);
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
          seg.appendChild(on ? b : change(b, 'znote_set_share', function () {
            var d = { id: n.id, share: o[0] };
            if (o[0] === 'job' && tick && tick.checked) { d.tell = 1; }
            return d;
          }, 'share'));
        });
        sec.appendChild(seg);
        sec.appendChild(h('p', 'znote-hint', n.share === 'job'
          ? (!onJob ? t('seesMkt') : (n.mkt ? t('seesJobMkt') : t(tells ? 'seesJobTold' : 'seesJob')))
          : (onJob ? t('seesYouJob') : t('seesYou'))));
        if (tells) {
          // "Tell the people on it": on a note that is only the writer's, it goes with the press that shares it; on one that
          // is shared already, the tick itself sends.
          var tl = h('label', 'znote-tell');
          tick.className = 'znote-tell-box';
          tl.appendChild(tick);
          tl.appendChild(h('span', 'znote-tell-t', t('tell')));
          sec.appendChild(tl);
          sec.appendChild(h('p', 'znote-hint', n.share === 'job' ? t('tellHint') + (n.told ? ' ' + t('told', n.told) : '') : t('tellWait', everyone)));
          if (n.share === 'job') {
            tick.addEventListener('change', function () {
              if (!tick.checked || tick.disabled) { return; }
              tick.disabled = true;
              say(status, '');
              ajax('znote_tell', { id: n.id }).then(function (r) {
                if (!box.contains(tick)) { return; }   // drawn again meanwhile
                details(box, (r && r.note) || n, { said: r && r.said, onChange: opts.onChange, job: opts.job });
                if (opts.onChange) { opts.onChange((r && r.note) || n, 'tell'); }
              }, function (e) { tick.disabled = false; tick.checked = false; say(status, err(e), 'error'); });
            });
          }
        }
      }

      // Opened from a job that has a lead of its own in the CRM: a note everybody on it may read can be copied there.
      if (opts.job && onJob && n.share === 'job') {
        var crm = section(t('crm'));
        crm.appendChild(change(btn(t('crmCopy'), 'secondary', 'zdz-btn--sm znote-crm'), 'znote_copy_crm', { id: n.id, job: opts.job }, 'crm'));
        crm.appendChild(h('p', 'znote-hint', n.crm ? t('crmCopied', n.crm) : t('crmHint')));
      }

      // When it comes up
      var when = section(t('remind'));
      var kinds = [['none', t('whenNone')], ['date', t('whenDate')]];
      if (onJob) { kinds.push(['install_day', t('whenInstall')], ['next_visit', t('whenVisit')]); }
      var wc = h('div', 'znote-chips');
      var di = h('input', 'znote-input znote-day');
      var dateRow = h('div', 'znote-row znote-date');
      kinds.forEach(function (o) {
        var on = n.when.kind === o[0];
        var b = btn(o[1], on ? 'primary' : 'secondary', 'zdz-btn--sm znote-chip znote-when-' + o[0]);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        if (o[0] === 'date') {
          b.addEventListener('click', function () { dateRow.hidden = false; di.focus(); });
        } else if (!on) {
          change(b, 'znote_set_when', { id: n.id, kind: o[0] }, 'when');
        }
        wc.appendChild(b);
      });
      when.appendChild(wc);
      di.type = 'date';
      di.setAttribute('aria-label', t('theDay'));
      if (n.when.kind === 'date' && n.when.date) { di.value = n.when.date; }
      dateRow.appendChild(di);
      dateRow.appendChild(change(btn(t('setDay'), 'primary', 'zdz-btn--sm znote-set-day'), 'znote_set_when', function () { return { id: n.id, kind: 'date', date: di.value }; }, 'when'));
      dateRow.hidden = n.when.kind !== 'date';
      when.appendChild(dateRow);
      if (n.when.words) {
        var toItem = !!(n.mkt && n.when.kind === 'date');   // the item's own person is reminded on a day only
        when.appendChild(h('p', 'znote-hint', t(n.share !== 'job' ? 'shows' : (n.anchor ? (toItem ? 'showsJobMkt' : 'showsJob') : (toItem ? 'showsMkt' : 'shows')), n.when.words)));
      }
      if (n.charts && n.charts.set_when) {   // the reader chose this time: Undo puts back what was there
        var back = n.charts.was && n.charts.was.kind ? n.charts.was : { kind: 'none', date: '' };
        var undo = { id: n.id, kind: back.kind };
        if (back.kind === 'date') { undo.date = back.date; }
        var cs = h('div', 'znote-row znote-charts');
        cs.appendChild(h('span', 'znote-hint', t('chartsSet')));
        cs.appendChild(change(btn(t('undo'), 'secondary', 'zdz-btn--sm znote-charts-undo'), 'znote_set_when', undo, 'when'));
        when.appendChild(cs);
      }
      if (n.fix && !alone()) { box.appendChild(h('p', 'znote-hint znote-fix', n.fix === 'none' ? t('noFix') : t('fixKept'))); }
    } else if (n.when && n.when.words) {
      box.appendChild(h('p', 'znote-hint', n.when.words + '.'));
    }

    if (n.can_remove) {
      var rm = btn(t('remove'), 'danger', 'zdz-btn--sm znote-rm');
      var armed = false;
      rm.addEventListener('click', function () {
        if (!armed) {
          armed = true;
          rm.textContent = t('removeAgain');
          setTimeout(function () { armed = false; rm.textContent = t('remove'); }, 4000);
          return;
        }
        kit().busy(rm, function () {
          return ajax('znote_remove', { id: n.id }).then(function () {
            clear(box);
            box.appendChild(h('p', 'znote-said', t('removed')));
            if (opts.onChange) { opts.onChange(null, 'remove'); }
          }, function (e) { say(status, err(e), 'error'); });
        });
      });
      box.appendChild(rm);
    }
    box.appendChild(status);

    watchReader(box, n, opts);
  }

  // A note still being read is looked at again, quietly, twice at most, while this very drawing of it is on the page. It
  // never draws an older note over a newer one, and never while the writer is typing or choosing a day.
  function watchReader(box, n, opts) {
    var gen = box.__znoteGen = (box.__znoteGen || 0) + 1;
    if (!n.mine || !n.charts || !n.charts.reading || opts.looked) { return; }
    function here() { return box.isConnected && box.__znoteGen === gen; }
    function writing() {
      var a = d.activeElement;
      return !!(box.querySelector('textarea') || (a && box.contains(a) && /^(INPUT|TEXTAREA|SELECT)$/.test(a.tagName)));
    }
    (function look(k) {
      setTimeout(function () {
        if (!here()) { return; }
        ajax('znote_one', { id: n.id }).then(function (r) {
          var next = r && r.note;
          if (!next || !here()) { return; }
          if (!next.charts || next.charts.reading) {
            if (k < 1) { look(k + 1); }
            return;
          }
          var moved = next.when.kind !== n.when.kind || next.when.date !== n.when.date || next.charts.crew !== n.charts.crew;
          if (moved && !writing()) {
            details(box, next, { ask: opts.ask, onChange: opts.onChange, looked: true });
            if (opts.onChange) { opts.onChange(next, 'charts'); }
          }
        }, function () { /* the sheet is right as it is */ });
      }, k ? 9000 : 6000);
    }(0));
  }

  /* ------------------------------------------------------------------ the Note sheet */

  function openNote(o) {
    var ui = kit();
    if (!ui) { return null; }
    o = o || {};
    var project = pid(o.projectId);
    var mkt = MKT_KEY.test(String(o.mktKey || '')) ? String(o.mktKey) : '';
    var where = locate();
    var saved = null;
    var body = h('div', 'znote-sheet');
    var lbl = h('label', 'znote-lbl', t('whatToRemember'));
    var ta = h('textarea', 'znote-input');
    ta.id = lbl.htmlFor = 'znote-new-' + Date.now();
    ta.rows = 4;
    ta.maxLength = +cfg().max || 1000;
    ta.placeholder = t('typeIt');
    body.appendChild(lbl);
    body.appendChild(ta);
    if (pv()) { body.appendChild(h('p', 'znote-hint', t('pvOnlyTests'))); }
    body.appendChild(h('p', 'znote-hint', mkt || project
      ? (o.label ? t('keptWith', o.label) : t(mkt ? 'keptWithMkt' : 'keptWithJob'))
      : t(pv() ? 'pvNoJob' : (cfg().place === 'on' && jobs() ? 'findsJob' : 'onlyYou'))));

    var s = ui.sheet({
      title: t('note'),
      body: body,
      actions: [
        { label: t('cancel') },
        { label: t('save'), kind: 'primary', onClick: function (api) {
          if (saved) { return Promise.resolve(true); }   // the same button, now "Done": close
          var data = { body: ta.value, origin: o.origin || 'home', project_id: project };
          if (mkt) { data.mkt_key = mkt; }
          return ajax('znote_add', withFix(data, where.fix)).then(function (r) {
            saved = r.note;
            var primary = api.el.querySelector('.zdz-sheet-actions .zdz-btn--primary');
            var cancel = api.el.querySelector('.zdz-sheet-actions .zdz-btn--secondary');
            if (primary) { setTimeout(function () { primary.textContent = t('done'); }, 0); }
            if (cancel) { cancel.hidden = true; cancel.style.display = 'none'; }   // the kit's button style would show a hidden one
            var box = h('div', 'znote-saved');
            clear(api.body);
            api.body.appendChild(h('p', 'znote-said is-ok', t('saved')));
            api.body.appendChild(box);
            details(box, saved, { said: r.said, ask: r.ask || [], job: o.job, onChange: function (n) { saved = n || saved; if (o.onSaved) { o.onSaved(n); } } });
            if (o.onSaved) { o.onSaved(saved); }
            return false;   // stay open on what was kept
          });
        } }
      ]
    });
    setTimeout(function () { try { ta.focus(); } catch (e) { /* the sheet has closed */ } }, 50);
    return s;
  }

  function openOne(n, onChange, job, due) {
    var ui = kit();
    if (!ui) { return; }
    var box = h('div', 'znote-saved'), acts = [{ label: t('close'), kind: 'secondary' }];
    if (due) { acts.push({ label: t('done'), kind: 'primary', onClick: function () { return ajax('znote_done', { id: n.id, done: 1 }).then(function () { refreshToday(); return true; }); } }); }
    ui.sheet({ title: n.mine ? t('yourNote') : t('note'), body: box, actions: acts });
    details(box, n, { onChange: onChange, job: job });
  }

  // openApp( 'zdz-notes', { note: 12 } ): what came up today, pressed on the home screen of somebody who works alone. With Done.
  d.addEventListener('zdz_app_launch', function (e) {
    var x = (e && e.detail) || {}, id = x.options && JOB.test(String(x.options.note)) ? String(x.options.note) : '';
    if (x.appId !== 'zdz-notes' || !id || !kit()) { return; }
    ajax('znote_one', { id: id }).then(function (r) { if (r && r.note) { openOne(r.note, refreshToday, '', true); } }, function (er) { kit().toastError(er); });
  });

  /* ------------------------------------------------------------------ a list of notes */

  function item(n, o) {
    var li = h('li', 'znote-item' + (n.due ? ' is-due' : ''));
    var open = h('button', 'znote-open');
    open.type = 'button';
    if (n.due) { open.appendChild(h('span', 'znote-due', { today: t('today'), here: t('atThisJob'), yesterday: t('yesterday') }[n.due] || '')); }
    open.appendChild(h('span', 'znote-text', n.body));
    open.appendChild(meta(n, o.withJob !== false, o.withMkt !== false));
    if (!n.due && n.when && n.when.words) { open.appendChild(h('span', 'znote-when', n.charts && n.charts.set_when ? t('setByCharts', n.when.words) : n.when.words)); }
    open.addEventListener('click', function () { openOne(n, o.onChange, o.job); });
    li.appendChild(open);
    if (o.done && (!pv() || n.can_edit)) {   // in Privacy View, Done only on what the account may change
      var b = btn(t('done'), 'secondary', 'zdz-btn--sm znote-done');
      b.addEventListener('click', function () {
        kit().busy(b, function () {
          return ajax('znote_done', { id: n.id, done: 1 }).then(function () {
            if (li.parentNode) { li.parentNode.removeChild(li); }
            kit().toast(t('done'), { action: t('undo'), onAction: function () {
              ajax('znote_done', { id: n.id, done: 0 }).then(o.onChange, function (e) { kit().toastError(e); });
            } });
            if (o.afterDone) { o.afterDone(); }
          }, function (e) { kit().toastError(e); });
        });
      });
      li.appendChild(b);
    }
    return li;
  }

  /* ------------------------------------------------------------------ the home card */

  var cards = [];   // the Today lists on this page
  function refreshToday() {
    cards = cards.filter(function (box) { return d.contains(box); });
    cards.forEach(loadToday);
  }

  // How many reminders wait today, on the app's own icon: the card itself may not be on the home screen.
  function waiting(n) {
    var ui = kit();
    if (ui && typeof ui.needsYou === 'function') { ui.needsYou('zdz-notes', n); }
  }

  function loadToday(box) {
    if (!kit() || !box) { return; }
    var gen = box.__znoteGen = (box.__znoteGen || 0) + 1;   // only the newest look draws
    if (!box.firstChild) { box.appendChild(loader('div', t('loadingToday'))); }
    ajax('znote_today', {}).then(function (r) {
      if (box.__znoteGen !== gen) { return; }
      clear(box);
      var items = (r && r.items) || [];
      var left = items.length + ((r && +r.more) || 0);
      waiting(left);
      if (!items.length) { box.appendChild(h('p', 'znote-hint', t('todayNone'))); return; }
      box.appendChild(h('h4', 'znote-h', t('today')));
      var ul = h('ul', 'znote-list');
      items.forEach(function (n) {
        ul.appendChild(item(n, { done: true, onChange: refreshToday, afterDone: function () { left -= 1; waiting(left); if (!ul.children.length) { loadToday(box); } } }));
      });
      box.appendChild(ul);
      if (r.more) { box.appendChild(h('p', 'znote-hint', t('moreToday', r.more))); }
    }, function () {
      if (box.__znoteGen !== gen) { return; }
      clear(box);
      box.appendChild(h('p', 'znote-said is-error', t('todayFailed')));
    });
  }

  function openMine() {
    var ui = kit();
    if (!ui) { return; }
    var box = h('div', 'znote-mine-box');
    var ul = h('ul', 'znote-list');
    var more = btn(t('showMore'), 'secondary', 'zdz-btn--sm znote-more');
    var page = 1;
    more.hidden = true;
    box.appendChild(ul);
    box.appendChild(more);
    var failed = h('p', 'znote-said is-error');
    failed.hidden = true;
    box.appendChild(failed);
    ui.sheet({ title: t('myNotes'), body: box, actions: [{ label: t('close'), kind: 'secondary' }] });
    function load(reset) {
      if (reset) { page = 1; clear(ul); }
      failed.hidden = true;
      var l = loader('li', t('loading'));
      ul.appendChild(l);
      return ajax('znote_mine', { pg: page }).then(function (r) {
        ul.removeChild(l);
        (r.items || []).forEach(function (n) { ul.appendChild(item(n, { onChange: function () { load(true); refreshToday(); } })); });
        if (!ul.children.length) { ul.appendChild(h('li', 'znote-empty', t('noNotes'))); }
        more.hidden = !r.more;
      }, function () {
        ul.removeChild(l);
        if (!reset) { page -= 1; }   // the same page is asked for again
        failed.textContent = t('readFailed');
        failed.hidden = false;
      });
    }
    more.addEventListener('click', function () { page += 1; ui.busy(more, function () { return load(false); }); });
    load(true);
  }

  function mountWidget(root) {
    if (!root || root.__znote || !kit()) { return; }
    root.__znote = 1;
    var today = root.querySelector('.znote-today');
    root.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('[data-znote]') : null;
      var what = b ? b.getAttribute('data-znote') : '';
      if (what === 'new') { openNote({ origin: 'home', onSaved: refreshToday }); }
      if (what === 'mine') { openMine(); }
    });
    cards.push(today);
    loadToday(today);
  }
  // The day turns, or the app comes back to the front: read Today again.
  d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'visible') { refreshToday(); } });

  /* ------------------------------------------------------------------ "Notes" on a Project and on a marketing item's card */

  // The id and the key are checked here, so both are safe inside an attribute. "Ask chat about this" never reads the block.
  function slot(kind, id, o) {
    var key = kind === 'project' && jobs() ? pid(id) : (kind === 'mkt' && MKT_KEY.test(String(id)) ? String(id) : '');
    return key && kit() ? '<section class="znote-block" data-zdz-private data-znote-anchor="' + kind + '" data-znote-key="' + key + '"' + (kind === 'project' && o && JOB.test(o.job) ? ' data-znote-job="' + o.job + '"' : '') + '></section>' : '';
  }

  function loadBlock(sec) {
    var kind = sec.getAttribute('data-znote-anchor');
    var key = String(sec.getAttribute('data-znote-key') || '');
    var mkt = kind === 'mkt';
    var fromJob = sec.getAttribute('data-znote-job') || '';
    clear(sec);
    if (mkt ? !MKT_KEY.test(key) : !pid(key)) { sec.hidden = true; return; }
    var head = h('div', 'znote-block-head');
    head.appendChild(h('h3', 'znote-block-h', t(mkt ? 'notes' : 'notesJob')));
    var add = btn(t('addNote'), 'secondary', 'zdz-btn--sm znote-add');
    head.appendChild(add);
    var ul = h('ul', 'znote-list');
    var foot = h('p', 'znote-hint');
    sec.appendChild(head);
    sec.appendChild(ul);
    sec.appendChild(foot);
    var label = '';
    var again = function () { loadBlock(sec); };
    add.addEventListener('click', function () {
      openNote(mkt ? { origin: 'mkt', mktKey: key, label: label, onSaved: again } : { origin: 'project', projectId: key, label: label, job: fromJob, onSaved: again });
    });
    ul.appendChild(loader('li', t('loading')));
    ajax(mkt ? 'znote_for_mkt' : 'znote_for_project', mkt ? { key: key } : { project_id: key }).then(function (r) {
      clear(ul);
      label = r.label || '';
      if (r.can_add === false) { add.hidden = true; add.style.display = 'none'; }
      var items = r.items || [];
      items.forEach(function (n) { ul.appendChild(item(n, { withJob: mkt, withMkt: !mkt, job: fromJob, onChange: again })); });
      foot.textContent = items.length ? (r.more ? t('older', r.more) + ' ' : '') + t(mkt ? 'mktFoot' : 'jobFoot') : t(mkt ? 'mktEmpty' : 'jobEmpty');
    }, function (e) {
      clear(ul);
      if (e && e.status === 404) { sec.hidden = true; return; }   // not theirs, or gone: nothing is drawn
      foot.textContent = t('readFailed');
    });
  }

  function mount(root) {
    if (!root || !kit()) { return; }
    Array.prototype.forEach.call(root.querySelectorAll('.znote-block'), function (sec) {
      if (sec.__znote) { return; }
      sec.__znote = 1;
      loadBlock(sec);
    });
  }

  /* ------------------------------------------------------------------ a reminder from the ask bar */

  // The openings come from the server (ZNOTE_Remind::for_js()), so the row is offered for exactly the words the server
  // takes for a reminder. The server decides; this only offers.
  var rules = null;
  function openings() {
    if (rules) { return rules; }
    var r = cfg().remind || {};
    try {
      rules = {
        lead: new RegExp(r.lead, 'i'),
        asks: new RegExp(r.asks, 'i'),
        list: (r.openers || []).map(function (o) { return [new RegExp(o[0], 'i'), o[1]]; })
      };
    } catch (e) { rules = { lead: /^$/, asks: /^$/, list: [] }; }   // rules this browser cannot read: no row, the ask goes on as before
    return rules;
  }
  function opener(q) {
    var o = openings();
    var s = String(q || '').replace(/[\u2018\u2019`]/g, "'").replace(/[\u201C\u201D]/g, '"').replace(/\s+/g, ' ').trim().slice(0, 500);
    for (var i = 0; i < 3; i++) { s = s.replace(o.lead, '').trim(); }
    if (o.asks.test(s)) { return ''; }
    for (var k = 0; k < o.list.length; k++) { if (o.list[k][0].test(s)) { return o.list[k][1]; } }
    return '';
  }

  function askRoute(q) {
    var whom = kit() ? opener(q) : '';
    if (!whom) { return null; }
    var app = ((w.zdzData && w.zdzData.apps) || []).filter(function (a) { return a && a.id === 'zdz-notes'; })[0] || {};
    var said = String(q).replace(/\s+/g, ' ').trim();
    if (said.length > 60) { said = said.slice(0, 60) + '…'; }
    var ran = false;
    return {
      kind: 'shell',
      action: 'notes.remind',
      name: t(whom === 'job' ? 'barJob' : 'barMe'),
      desc: t('barDesc', said),
      icon: app.icon || 'bell',
      color: app.cc || '#64748B',
      ink: app.ink,
      appId: 'zdz-notes',
      run: function () { if (ran) { return; } ran = true; remindFromBar(q); }   // one row, one reminder
    };
  }

  // A fix if the phone has one within a moment; the reminder never waits long for it.
  function quickFix(ms) {
    var st = locate();
    return new Promise(function (done) {
      if (cfg().place !== 'on' || pv() || !ms) { done(st.fix); return; }
      var t0 = Date.now();
      (function wait() {
        if (st.fix || Date.now() - t0 >= ms) { done(st.fix); return; }
        setTimeout(wait, 100);
      }());
    });
  }

  function remindFromBar(q) {
    var ui = kit();
    if (!ui) { return null; }
    var box = h('div', 'znote-saved znote-remind');
    var s = ui.sheet({ title: t('reminder'), body: box, actions: [{ label: t('close'), kind: 'secondary' }] });
    function send(projectId) {
      clear(box);
      box.appendChild(loader('div', t('saving')));
      return quickFix(projectId ? 0 : 2500).then(function (fix) {
        return ajax('znote_remind', withFix({ words: String(q), project_id: projectId }, fix));
      }).then(function (r) {
        clear(box);
        if (r && r.saved && r.note) { savedView(box, r); } else if (r && r.need === 'job') { askJob(box, r, send); }
      }, function (e) {
        clear(box);
        var p = h('p', 'znote-said is-error', err(e));
        p.setAttribute('role', 'alert');
        box.appendChild(p);
      });
    }
    send('');
    return s;
  }

  function savedView(box, r) {
    var n = r.note;
    var head = h('p', 'znote-said is-ok', n.when && n.when.kind !== 'none' ? t('reminderSet') : t('savedToNotes'));
    head.setAttribute('role', 'status');
    box.appendChild(head);
    (r.lines || []).forEach(function (x) { box.appendChild(h('p', 'znote-said is-note', x)); });
    var undo = btn(t('undo'), 'secondary', 'zdz-btn--sm znote-undo');
    var inner = h('div', 'znote-saved');
    box.appendChild(undo);
    box.appendChild(inner);
    refreshToday();
    details(inner, n, { said: r.said, ask: r.ask || [], onChange: function (next, what) { n = next || n; if (what === 'remove') { undo.hidden = true; } refreshToday(); } });
    undo.addEventListener('click', function () {   // one press: it was made by one press
      kit().busy(undo, function () {
        return ajax('znote_remove', { id: n.id }).then(function () {
          clear(box);
          box.appendChild(h('p', 'znote-said', t('undone')));
          refreshToday();
        }, function (e) { box.insertBefore(h('p', 'znote-said is-error', err(e)), inner); });
      });
    });
  }

  function askJob(box, r, send) {
    var list = (r.choices || []).filter(function (c) { return c && pid(c.id); });
    box.appendChild(h('p', 'znote-line', t(r.who === 'job' ? 'whichJobAll' : 'whichJobMe')));
    box.appendChild(h('p', 'znote-body', r.words || ''));
    (r.lines || []).forEach(function (x) { box.appendChild(h('p', 'znote-said is-note', x)); });
    if (!list.length) {
      box.appendChild(h('p', 'znote-said', t('noJobs')));
      return;
    }
    var chips = h('div', 'znote-chips');
    list.forEach(function (c) {
      var name = place(c);
      var b = btn(c.test ? t('test', name) : name, 'secondary', 'zdz-btn--sm znote-chip');
      b.addEventListener('click', function () { kit().busy(b, function () { return send(c.id); }); });
      chips.appendChild(b);
    });
    box.appendChild(chips);
    box.appendChild(h('p', 'znote-hint', t('nothingYet')));
  }

  w.ZDZNotes = { mountWidget: mountWidget, slot: slot, mount: mount, open: openNote, mine: openMine, askRoute: askRoute, remind: remindFromBar };
}(window, document));
