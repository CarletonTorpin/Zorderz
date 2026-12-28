/**
 * Zorderz Prep: the app's page.
 *
 *   the list      jobs ready to cut, the shop's own orders and remakes, and a lookup by name or number
 *   the notes     a job's measurements as they were read, to check and correct (reader-notes.js, match.js)
 *   the plan      the cut sheets the server worked out (ZPREP_Engine), drawn to scale, with the pieces, the material and
 *                 what is cut already. A sheet's pieces can be moved by hand; printing, the leftovers and the note to the
 *                 CRM all read the pieces as they then stand
 *   printing      the sheets in a full-screen view with Print, Open in a new tab and Download: inside an app's own
 *                 browser window.print() can do nothing without saying so, and the other two always work
 *   Debug mode    under the Compute button (or ?zprep_debug=1): how the packing search chose each layout
 *
 * Every sheet is drawn lengthwise: the roll's width up the page, the length that is cut along it. The rough edge of a
 * roll is one band along its far side, and nothing is taken off its length.
 */
(function () {
  'use strict';

  /* A sheet is drawn in its roll's own colour, where that has an ordinary colour's name; any other is a plain grey. */
  var SWATCH = {
    black: '#1a1a1a', white: '#f0efe8', grey: '#8d9196', gray: '#8d9196', silver: '#c3c7cb', charcoal: '#3a3d41',
    ivory: '#f3eedd', cream: '#f3eedd', beige: '#ddd0b4', tan: '#c8ab82', brown: '#5a3d28', bronze: '#5c4a33',
    red: '#a32a2a', orange: '#cf6a1c', yellow: '#e8c93a', gold: '#c9a23a', green: '#2f6b3f', blue: '#2a5a92',
    navy: '#1e2c4f', purple: '#5b3a86', pink: '#e3a3b4', clear: '#e4eaec'
  };
  /* The page behind a sheet, and the ink of what is written on that page (12.6:1). */
  var PAGE_BG = '#c8c8c8', PAGE_INK = '#1a1a1a';
  /* How a colour is drawn: the stock, the cut lines and labels on it, the band of the rough edge, and the picked piece (the
     platform's own indigo, light on dark stock and dark on light). */
  function paletteFor(color) {
    var stock = SWATCH[rollSplit(color).color] || '#6b7076';
    var lum = [1, 3, 5].map(function (i) {
      var v = parseInt(stock.substr(i, 2), 16) / 255;
      return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
    });
    var dark = 0.2126 * lum[0] + 0.7152 * lum[1] + 0.0722 * lum[2] < 0.2;
    var ink = dark ? '#ffffff' : '#222222';
    return { stock: stock, cutLine: ink, label: ink, edge: dark ? 'rgba(255,255,255,0.12)' : 'rgba(0,0,0,0.08)', selected: dark ? '#7D87FB' : '#433FBD' };
  }

  var initialized = false;
  var state = {
    source: null, match: null, customer: null, leadId: null, cachedNotes: null,
    parsed: null, measurements: [], plan: null, useLeftovers: false, reservedLeftoverIds: [],
    pendingLeads: [], batchLeadIds: [], approvedJobs: [], appliedAdjustments: false, debug: false,
    // The install date, as the server sent it with the job: {line,status,state}. Shown, and nothing else: never a gate,
    // a permission or a sort.
    install: null,
    // The best install payload seen per job key ('est:N' / 'lead:N'), merged with the same
    // precedence the server uses (install-merge.js): a known date is never replaced by a guess.
    installByKey: {},
    remake: null,   // the remake being planned (a remake card), or null
    cardRef: '',    // the queue card's own reference, for the per-job plan preview
    cardInvoice: false,   // that reference is an invoice's number: estimates and invoices are numbered apart
    billName: '',   // the name on that card's bill, where the lead it opened may carry another
    tapped: '',     // the number on the card that was tapped, also when a lookup then found its lead
    billSaid: '',   // what was brought to the billed counts in the rows on the screen (sent to a manager only)
    cutColor: null, // the colour the server settled for the whole job: { color, from, doc, missing }
    typed: null, typedUnused: null, canType: false,   // the sizes typed for this job here (job-sizes.js), and may they be typed
    bring: null,    // what goes with its ready-made pieces, by its notes
    listAll: false, listRead: false   // every job was asked for; the list has come at least once
  };

  var IM = window.ZPREP_installMerge || { merge: function (a, b) { return b || a || null; } };
  function jobKeys(j) {
    var k = [];
    if (j && j.estimate_number) k.push('est:' + j.estimate_number);
    if (j && j.lead_id) k.push('lead:' + j.lead_id);
    return k;
  }
  // Fold a payload for a job into the per-key map and return the merged answer for that job.
  function absorbInstall(keys, payload) {
    var best = null;
    keys.forEach(function (k) { best = IM.merge(best, state.installByKey[k] || null); });
    best = IM.merge(best, payload || null);
    keys.forEach(function (k) { if (best) state.installByKey[k] = best; });
    return best;
  }

  function $(id) { return document.getElementById(id); }
  function esc(s) { var d = document.createElement('div'); d.textContent = (s == null) ? '' : String(s); return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  function hide(el) { if (el) el.style.display = 'none'; }
  function show(el, type) { if (el) el.style.display = type || 'block'; }
  function post(action, data) {
    var body = new FormData();
    body.append('action', action);
    body.append('nonce', zprepWidgetData.nonce);
    Object.keys(data || {}).forEach(function (k) { var v = data[k]; body.append(k, (typeof v === 'object') ? JSON.stringify(v) : v); });
    return fetch(zprepWidgetData.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) { return window.ZPREPReader ? window.ZPREPReader.json(r) : r.json(); });
  }
  function showView(id) {
    ['zprep-w-lookup', 'zprep-w-select', 'zprep-w-match', 'zprep-w-plan'].forEach(function (pid) {
      var el = $(pid); if (el) el.style.display = (pid === id) ? 'block' : 'none';
    });
    // Scroll widget into view on every view change to prevent layout shift
    var root = $('zprep-widget');
    if (root) { setTimeout(function () { root.scrollIntoView({ behavior: 'smooth', block: 'start' }); }, 60); }
  }
  function setErr(id, msg) { var el = $(id); if (!el) return; if (msg) { el.textContent = msg; el.style.display = 'block'; } else { el.textContent = ''; el.style.display = 'none'; } }
  // The rough-edge margin of a page, in inches: 0 on a stock sheet; else the page's own (the Prep setting it was planned
  // with), else the setting, else ½". A margin set to 0 stays 0.
  function pageMargin(page) {
    if (page.stock_sheet) return 0;
    if (page.rough_edge != null && !isNaN(page.rough_edge)) return Number(page.rough_edge);
    var cfg = (zprepWidgetData.settings || {}).roughEdgeIn;
    return (cfg != null && !isNaN(cfg)) ? Number(cfg) : 0.5;
  }
  // A margin as it is printed: the common fractions as fractions (½", ¼", ¾"), any other in decimals.
  function marginLabel(gm) {
    var f = { '0.25': '¼', '0.5': '½', '0.75': '¾' }[String(Number(gm))];
    return (f || fmtIn(gm)) + '" margin';
  }
  function fmtIn(n) { if (n == null || isNaN(n)) return ''; n = Number(n); if (Math.abs(n - Math.round(n)) < 0.001) return String(Math.round(n)); return String(Number(n.toFixed(2))).replace(/\.?0+$/, ''); }

  /* ── WHICH JOB IS OPEN ──
   * `turn` moves whenever another job is opened, the open one is read again, or it is put away. Every request about a job
   * keeps the number it was sent under, and an answer that comes back under another one is dropped: it is not about the job
   * on the screen, and its sizes must never be cut for it. `computes` does the same for two plans of one job. */
  var turn = 0, computes = 0;
  function nextTurn() {
    turn++;
    hide($('zprep-w-lookup-status'));
    clearCardBusy();
    if (window.ZPREPSizes) window.ZPREPSizes.close();
    if (window.ZPREPSections) window.ZPREPSections.close();
    var b = $('zprep-w-compute'); if (b) b.textContent = 'Compute Cut Plan';
    return turn;
  }

  // Another job takes the screen. Nothing of the one before it stays: not its card, its colour or its roll, nor what was said
  // when it was finished. card: { number, invoice, name } when it was opened from a card of the list.
  function newJob(card) {
    card = card || {};
    state.remake = null; state.match = null; state.leadId = null; state.cachedNotes = null; state.batchLeadIds = [];
    state.plan = null; state.measurements = []; state.reservedLeftoverIds = []; state.install = null; state.ai = null;
    state.appliedAdjustments = false; state.billSaid = '';
    state.cardRef = card.number ? String(card.number) : ''; state.cardInvoice = !!card.invoice; state.tapped = state.cardRef;
    state.billName = card.name || '';
    state.cutColor = null; state.typed = null; state.typedUnused = null; state.canType = false; state.bring = null;
    var roll = $('zprep-w-roll-select'), color = $('zprep-w-color-select');
    if (roll) roll.value = '0';
    if (color) color.value = '';
    if ($('zprep-w-grade-select')) $('zprep-w-grade-select').value = '';
    hide($('zprep-w-sync-result'));
  }
  // What the open job's own records go by: a shop job's key; else its estimate's number, its invoice's, or its Project.
  function sourceJob() {
    if (state.remake) return state.remake.job_key;
    var c = state.customer || {};
    return String(c.job_key || c.estimate_number || '');
  }

  /* ── INSTALL DATE ──
   * The server puts it on each card as a line of words (ZPREP_Install_Date), and this page shows
   * that line: it changes neither which cards show nor their order. No date is sent as a date, so
   * an empty one can never be shown as a real one. Without the Jobs app there is no line. */
  function installLineFor(f) { return (f && f.line) ? String(f.line) : ''; }
  function installLine() { return installLineFor(state.install); }
  // A compact chip for the Ready-to-Cut card and lead picker. `.state`/`.status` drive style only.
  function installChipHtml(f) {
    var line = installLineFor(f);
    if (!line) return '';
    var known = (f && f.state === 'known');
    return '<span class="zprep-w-install-chip' + (known ? ' zprep-w-install-known' : '') + '">' +
      '<span class="zprep-w-install-lbl">Install</span> ' + esc(line) + '</span>';
  }

  /* ── APPROVED TO CUT (configured cut stage) ── */
  // Only the newest load may paint: a reload started after a shop job is marked cut must not be
  // overtaken by an older one still on its way and bring the job back.
  // o.quiet: the list stays on the screen until the new one is there, and stays when that fails. o.fresh: billing is asked
  // again, not only what was kept of it.
  var atcLoads = 0;
  function loadApprovedToCut(o) {
    o = o || {};
    var listEl = $('zprep-w-atc-list');
    var emptyEl = $('zprep-w-atc-empty');
    var statusEl = $('zprep-w-atc-status');
    if (!listEl) return;
    var mine = ++atcLoads;
    if (!o.quiet) {
      hide(emptyEl);
      listEl.innerHTML = '';
      show(statusEl, 'flex');
    }
    var ask = {};
    if (o.fresh && !inPrivacyView()) ask.fresh = '1';
    if (state.listAll && !inPrivacyView()) ask.all = '1';
    var came = function () { state.listRead = true; setTimeout(tryOpenPending, 0); };
    post('zprep_approved_to_cut', ask).then(function (res) {
      if (mine !== atcLoads) return;
      hide(statusEl);
      came();
      if (o.quiet && (!res || !res.success)) return;
      if (!res || !res.success) {
        // Fail silently-but-visibly: a calm note, never red error text, since
        // there's nothing the cutter can do about a CRM hiccup here.
        renderApprovedEmpty('Couldn’t load approved jobs right now. Use search below, or tap Reload.');
        drawMatchBox(null, []);
        return;
      }
      var d = res.data || {};
      if (d.configured === false) {
        if (zprepWidgetData.canManage || shopRights().sends) {
          // The shop's own jobs (remakes, internal orders) are made from this section's buttons and do
          // not come from the CRM, so whoever makes them keeps the section; there are just no customer jobs in it.
          renderApprovedEmpty('The CRM is not set up, so no customer jobs are listed. ' + (zprepWidgetData.canManage ? 'Remakes and internal orders' : 'The shop’s own orders') + ' still work.');
          return;
        }
        // CRM not set up — hide the whole section quietly.
        var wrap = $('zprep-w-atc'); if (wrap) wrap.style.display = 'none';
        var div = document.querySelector('.zprep-w-atc-divider'); if (div) div.style.display = 'none';
        return;
      }
      var jobs = d.jobs || [];
      jobs.forEach(function (j) { if (!isShopCard(j)) j.install_fallback = absorbInstall(jobKeys(j), j.install_fallback); });
      state.approvedJobs = jobs;
      renderApprovedToCut(jobs, d.stage || '');
      if (window.ZPREPList) window.ZPREPList.draw($('zprep-w-atc-notes'), d, {
        post: post, reload: function () { loadApprovedToCut({ quiet: true }); },
        all: inPrivacyView() ? null : function () { state.listAll = true; loadApprovedToCut({ quiet: true }); }
      });
      drawMatchBox(d.match || null, jobs);
      renderHealthNotice(d.billing_health || 'off', !!d.is_admin);
    }).catch(function () {
      if (mine !== atcLoads) return;
      hide(statusEl);
      came();
      if (o.quiet) return;
      renderApprovedEmpty('Couldn’t load approved jobs right now. Use search below, or tap Reload.');
      drawMatchBox(null, []);
    });
  }
  // The office's box under the list (match.js). Its place is on a manager's page only, as its answers are.
  function drawMatchBox(match, jobs) {
    if (window.ZPREPMatch) window.ZPREPMatch.draw($('zprep-w-atc-match'), match, jobs, { post: post, reload: function () { loadApprovedToCut(); } });
  }

  // A remake or an internal order: the shop's own job, with its own rows and no CRM lead.
  function isShopCard(j) { return !!j && (j.kind === 'remake' || j.kind === 'internal'); }
  // What this person may do with the shop's own orders, as the server sent it with the page (each request is checked again).
  // The parts that read a photo, take an order that waits and remove a job are shop-orders.js.
  function shopRights() { return zprepWidgetData.shop || {}; }
  function inPrivacyView() { return !!(zprepWidgetData.user && zprepWidgetData.user.privacy_view); }
  function mayRemove(card) { return !!zprepWidgetData.canManage || (inPrivacyView() && !!card && !!card.mine); }
  // A shop job was removed: its plan closes when it is the one on the screen, and the list is read again.
  function shopGone(card) {
    if (isShopJob() && state.remake.job_key === card.job_key) resetAll();
    loadApprovedToCut();
  }

  function renderApprovedEmpty(msg) {
    var notes = $('zprep-w-atc-notes'); if (notes) notes.textContent = '';
    var listEl = $('zprep-w-atc-list'); if (listEl) listEl.innerHTML = '';
    var moreEl = $('zprep-w-atc-more'); if (moreEl) { moreEl.style.display = 'none'; moreEl.onclick = null; }
    var emptyEl = $('zprep-w-atc-empty');
    if (emptyEl) { emptyEl.textContent = msg; show(emptyEl); }
  }

  // The billing system did not answer for this list. An administrator is told where to look; anyone
  // else gets a "Report a problem" button. The jobs of the CRM are listed all the same.
  function renderHealthNotice(health, isAdmin) {
    var el = $('zprep-w-atc-notice');
    if (!el) return;
    el.innerHTML = '';
    if (health !== 'degraded') { el.style.display = 'none'; return; }

    if (isAdmin) {
      el.className = 'zprep-w-atc-notice zprep-w-atc-notice-admin';
      el.innerHTML =
        '<strong>Billing isn’t responding.</strong> Jobs below are from the CRM and are correct; ' +
        'what is approved or billed was not checked. Look at the billing connection under <em>Zorderz → Credentials</em>, ' +
        'then tap Reload.';
      el.style.display = 'block';
    } else {
      el.className = 'zprep-w-atc-notice zprep-w-atc-notice-user';
      var msg = document.createElement('span');
      msg.textContent = 'Heads up: one of the systems (billing) isn’t responding, so this list may be missing a recently-finished job. You can still cut from it.';
      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'zprep-w-atc-report';
      btn.textContent = 'Report a problem';
      btn.onclick = function () { reportProblem(btn, health); };
      el.appendChild(msg);
      el.appendChild(btn);
      el.style.display = 'block';
    }
  }

  // The report of somebody who is not an administrator, already filled in.
  function reportProblem(btn, health) {
    btn.disabled = true; btn.textContent = 'Sending…';
    var firstJob = (state.approvedJobs && state.approvedJobs[0]) || {};
    var who = (zprepWidgetData.user && zprepWidgetData.user.name) || 'A user';
    var detail = who + ' opened the list of jobs to cut in Prep and the billing system did not answer, ' +
                 'so the list may be missing a job, or hold one that is done.';
    post('zprep_report_problem', {
      context: 'Approved-to-Cut',
      detail: detail,
      lead_id: firstJob.lead_id || 0,
      health: health || ''
    }).then(function (res) {
      if (res && res.success) {
        btn.textContent = '✓ Reported';
        var note = $('zprep-w-atc-notice');
        if (note) {
          var done = document.createElement('div');
          done.className = 'zprep-w-atc-report-done';
          done.textContent = (res.data && res.data.message) || 'Thanks, your report was sent.';
          note.appendChild(done);
        }
      } else {
        btn.disabled = false; btn.textContent = 'Report a problem';
      }
    }).catch(function () { btn.disabled = false; btn.textContent = 'Report a problem'; });
  }

  // How many jobs to show before the "Show More" button.
  var ATC_VISIBLE = 3;

  function planPreviewHtml(pv) {
    if (!pv || !(pv.pieces > 0)) return '';
    var area = 0; Object.keys(pv.area || {}).forEach(function (c) { area += Number(pv.area[c]) || 0; });
    var colors = Object.keys(pv.area || {}).filter(function (c) { return Number(pv.area[c]) > 0; });
    return '<span class="zprep-w-atc-preview">' + esc(pv.pieces + ' piece' + (pv.pieces === 1 ? '' : 's') +
      (area > 0 ? ' · ' + (Math.round(area * 10) / 10) + ' sq ft' : '') + (colors.length ? ' · ' + colors.join(' / ') : '')) + '</span>';
  }
  function assigneeHtml(j) {
    return j.assignee_name ? '<span class="zprep-w-atc-assignee">' + esc('Assigned: ' + j.assignee_name) + '</span>' : '';
  }
  function cardJobKey(j) {
    if (isShopCard(j)) return j.job_key || '';
    if (j.assign_key) return j.assign_key;   // it was given to somebody under this one
    if (j.estimate_number) return (j.billing_source === 'invoice' ? 'inv:' : 'est:') + j.estimate_number;
    return j.lead_id ? 'lead:' + j.lead_id : '';
  }
  function wrapWithAssign(btn, j) {
    if (!zprepWidgetData.canManage || !cardJobKey(j) || j.asked) return btn;   // an order that waits is taken first
    var wrap = document.createElement('div');
    wrap.className = 'zprep-w-atc-wrap';
    wrap.appendChild(btn);
    var a = document.createElement('button');
    a.type = 'button';
    a.className = 'zprep-w-btn zprep-w-btn-ghost zprep-w-atc-assign';
    a.textContent = j.assignee_id ? 'Reassign' : 'Assign';
    a.addEventListener('click', function () { openAssign(j); });
    wrap.appendChild(a);
    return wrap;
  }
  function buildRemakeCard(j) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'zprep-w-atc-card zprep-w-atc-remake';
    var n = 0; (j.measurements || []).forEach(function (m) { n += Number(m.qty) || 0; });
    btn.innerHTML =
      '<span class="zprep-w-atc-card-body">' +
        '<span class="zprep-w-atc-card-name">' + esc(j.title || 'Remake') + '</span>' +
        '<span class="zprep-w-atc-card-meta">' + esc('Remake · ' + (j.reason_label || '') + (j.parent_label ? ' · for ' + j.parent_label : '')) + '</span>' +
        assigneeHtml(j) +
      '</span>' +
      (n > 0 ? '<span class="zprep-w-atc-count">' + n + ' piece' + (n === 1 ? '' : 's') + '</span>' : '') +
      '<span class="zprep-w-atc-chev" aria-hidden="true">›</span>';
    btn.addEventListener('click', function () {
      if (inPrivacyView()) { window.ZPREPShop.cardSays(btn, 'In Privacy View, only your own test orders open.'); return; }
      openCard(j, btn);
    });
    return wrapWithAssign(btn, j);
  }

  // An internal order in the cut list: its name, then its code, what it is for, who for; marked so
  // it is told from a customer's job at a glance. No money is on the card (the server sends none).
  function buildInternalCard(j) {
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'zprep-w-atc-card zprep-w-atc-internal';
    btn.setAttribute('data-job', j.job_key || '');
    var meta = ['Internal'];
    if (j.ref_code) meta.push(j.ref_code);
    if (j.purpose_label) meta.push(j.purpose_label);
    if (j.for_whom) meta.push('for ' + j.for_whom);
    if (j.pieces_cut_before) meta.push(Number(j.pieces_cut_before) + ' cut already');
    var tags = '<span class="zprep-io-tag">Internal order</span>';
    if (j.status === 'cut' || j.status === 'done') tags += '<span class="zprep-io-tag zprep-io-tag-cut">✓ Cut</span>';
    if (j.asked) {
      // Sent by the shop, taken by nobody yet: whoever takes shop orders cuts or assigns it; its sender waits.
      tags += '<span class="zprep-io-tag' + (shopRights().takes ? ' zprep-io-tag-asked' : ' zprep-io-tag-plain') + '">' + esc(window.ZPREPShop.askedTag(j, !!shopRights().takes)) + '</span>';
    } else if (zprepWidgetData.canManage || inPrivacyView()) {
      tags += '<span class="zprep-io-tag zprep-io-tag-plain">' + esc(j.assignee_name ? '→ ' + j.assignee_name : 'Unassigned') + '</span>';
    } else if (j.assignee_name) {
      // Someone who is not a manager is sent only nobody's and their own, so a named one is theirs.
      tags += '<span class="zprep-io-tag zprep-io-tag-plain">Assigned to you</span>';
    }
    var n = Number(j.pieces) || 0;
    btn.innerHTML =
      '<span class="zprep-w-atc-card-body">' +
        '<span class="zprep-w-atc-card-name">' + esc(j.title || 'Internal order') + '</span>' +
        '<span class="zprep-w-atc-card-meta">' + esc(meta.join(' · ')) + '</span>' +
        '<span class="zprep-io-tags">' + tags + '</span>' +
      '</span>' +
      (n > 0 ? '<span class="zprep-w-atc-count">' + n + ' piece' + (n === 1 ? '' : 's') + '</span>' : '') +
      '<span class="zprep-w-atc-chev" aria-hidden="true">›</span>';
    btn.addEventListener('click', function () {
      if (inPrivacyView() && !j.mine) { window.ZPREPShop.cardSays(btn, 'In Privacy View, only your own test orders open.'); return; }
      if (j.asked) {
        if (shopRights().takes) openAccept(j);
        else window.ZPREPShop.cardSays(btn, 'This order is waiting for ' + (j.sent_to_name || 'the office') + '. It opens once they cut it or give it to someone.');
        return;
      }
      btn.disabled = true; btn.classList.add('zprep-io-busy');
      planInternal(j, {
        // Whatever comes back, the card is never left waiting.
        onSettled: function () { btn.disabled = false; btn.classList.remove('zprep-io-busy'); },
        onFail: function (m) { setErr('zprep-w-lookup-error', m); }
      });
    });
    if (j.asked && !shopRights().takes) {   // only its sender is sent one they cannot take
      var mine = document.createElement('div');
      mine.className = 'zprep-w-atc-wrap zprep-io-waits';
      mine.appendChild(btn);
      mine.appendChild(window.ZPREPShop.strip(j, { post: post, gone: function () { shopGone(j); } }));
      return mine;
    }
    return wrapWithAssign(btn, j);
  }

  function buildApprovedCard(j) {
    if (j.kind === 'internal') return buildInternalCard(j);
    if (j.kind === 'remake') return buildRemakeCard(j);
    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'zprep-w-atc-card';
    var name = j.customer || j.description || ('Lead #' + j.lead_id);
    var meta = [];
    if (j.estimate_number) meta.push((j.billing_source === 'invoice' ? 'Invoice #' : 'Est #') + esc(j.estimate_number)); // two numberings: an invoice's number can be another customer's estimate
    if (j.city) meta.push(esc(j.city));
    if (j.date) meta.push(esc(j.date));
    var metaHtml = meta.join('<span class="zprep-w-atc-sep">·</span>');
    var count = (j.cut_count > 0)
      ? ('<span class="zprep-w-atc-count">' + j.cut_count + ' piece' + (j.cut_count === 1 ? '' : 's') + '</span>')
      : '';
    // A job only the billing system knows carries a mark. A tap looks for its lead; without one it opens from billing.
    var billTag = j.billing_only
      ? '<span class="zprep-w-atc-billtag">' + esc(j.billing_note || 'Approved in billing') + '</span>'
      : '';
    var installChip = installChipHtml(j.install_fallback);
    btn.innerHTML =
      '<span class="zprep-w-atc-card-body">' +
        '<span class="zprep-w-atc-card-name">' + esc(name) + '</span>' +
        (metaHtml ? '<span class="zprep-w-atc-card-meta">' + metaHtml + '</span>' : '') +
        (installChip ? '<span class="zprep-w-atc-install-row">' + installChip + '</span>' : '') +
        planPreviewHtml(j.plan_preview) +
        (window.ZPREPList ? window.ZPREPList.area(j) : '') +
        assigneeHtml(j) +
        billTag +
        (window.ZPREPMatch ? window.ZPREPMatch.cardTag(j) : '') +
      '</span>' +
      count +
      '<span class="zprep-w-atc-chev" aria-hidden="true">›</span>';
    btn.addEventListener('click', function () {
      if (j.pv_locked) { window.ZPREPShop.cardSays(btn, 'Customer jobs do not open in Privacy View.'); return; }
      openCard(j, btn);
    });
    return wrapWithAssign(btn, j);
  }

  /* A tapped card whose job is looked for says so, and no other card opens until the answer is there. */
  var busyCard = null;
  function clearCardBusy() {
    if (!busyCard) return;
    var b = busyCard; busyCard = null;
    b.classList.remove('is-busy'); b.removeAttribute('aria-busy');
    var says = b.querySelector('.zprep-w-atc-opening'); if (says) says.parentNode.removeChild(says);
  }
  function setCardBusy(btn) {
    clearCardBusy();
    if (!btn) return;
    busyCard = btn;
    btn.classList.add('is-busy'); btn.setAttribute('aria-busy', 'true');
    var body = btn.querySelector('.zprep-w-atc-card-body') || btn, says = document.createElement('span');
    says.className = 'zprep-w-atc-opening'; says.setAttribute('role', 'status'); says.textContent = 'Opening the job…';
    body.appendChild(says);
  }
  // A card is opened, by a tap or because another app asked for its job.
  function openCard(j, btn) {
    if (busyCard) return;
    setErr('zprep-w-lookup-error', '');
    if (isShopCard(j)) { planFromLead(j); return; }
    if (j.billing_only) { openBillingCard(j, btn); return; }
    planFromLead(j);
  }
  // A card that came from billing names a document, not a lead. The server finds the job behind that very document.
  function openBillingCard(j, btn) {
    var card = { number: String(j.estimate_number || ''), invoice: j.billing_source === 'invoice', name: j.customer || '' };
    var mine = nextTurn();
    setCardBusy(btn);
    post('zprep_lookup', { query: j.customer || card.number, card_ref: card.number, card_invoice: card.invoice ? '1' : '0' }).then(function (res) {
      if (mine !== turn) return;
      clearCardBusy();
      if (!res || !res.success) { setErr('zprep-w-lookup-error', (res && res.data && res.data.message) || 'The job could not be opened.'); return; }
      takeLookup(res.data || {}, card);
    }).catch(function (err) { if (mine !== turn) return; clearCardBusy(); setErr('zprep-w-lookup-error', 'Network error: ' + err); });
  }

  function renderApprovedToCut(jobs, stageName) {
    var listEl = $('zprep-w-atc-list');
    var emptyEl = $('zprep-w-atc-empty');
    var moreEl = $('zprep-w-atc-more');
    if (!listEl) return;
    listEl.innerHTML = '';
    if (moreEl) { moreEl.style.display = 'none'; moreEl.onclick = null; }

    if (!jobs.length) {
      // Calm empty state — keep the lookup box below visible.
      renderApprovedEmpty('No approved jobs right now.');
      return;
    }
    hide(emptyEl);

    // The shop's own jobs the server pinned (open internal orders, a person's assigned remakes) come
    // first and are all shown: the fold below is for the customer jobs.
    var pinned = jobs.filter(function (j) { return !!j.pinned; });
    var rest = jobs.filter(function (j) { return !j.pinned; });
    pinned.forEach(function (j) { listEl.appendChild(buildApprovedCard(j)); });

    // The first ATC_VISIBLE (they arrive in the order they go in, soonest first), then a
    // "Show More" button reveals the rest in place.
    var shown = Math.min(ATC_VISIBLE, rest.length);
    for (var i = 0; i < shown; i++) listEl.appendChild(buildApprovedCard(rest[i]));

    var remaining = rest.length - shown;
    if (remaining > 0 && moreEl) {
      moreEl.textContent = 'Show ' + remaining + ' more';
      moreEl.style.display = 'block';
      moreEl.onclick = function () {
        for (var k = shown; k < rest.length; k++) listEl.appendChild(buildApprovedCard(rest[k]));
        moreEl.style.display = 'none';
        moreEl.onclick = null;
      };
    }
  }

  // Tap a job -> load that lead straight into the parse->plan flow. We already
  // know the lead id, so the parse step fetches notes by id (no text search).
  function planFromLead(job) {
    if (job && job.kind === 'internal') { planInternal(job); return; }
    if (job && job.kind === 'remake') { planRemake(job); return; }
    if (!job || !job.lead_id) return;
    newJob({ number: job.estimate_number });
    state.source = 'crm';
    state.leadId = job.lead_id;         // its notes are read afresh, by the lead's id
    state.install = absorbInstall(jobKeys(job), job.install_fallback);   // carry the install date to the cut sheet
    state.customer = {
      customer_id: job.customer_id || '',
      name: job.customer || '',
      email: '', phone: '', address: '',
      estimate_number: job.estimate_number || '',
      salesperson: '', total: ''
    };
    renderMatch();
    startParse();
  }

  /* ── LOOKUP ── */
  function doLookup() {
    var q = $('zprep-w-search').value.trim();
    if (!q) { setErr('zprep-w-lookup-error', 'Please enter something.'); return; }
    lookUp(q);
  }
  function lookUp(q) {
    setErr('zprep-w-lookup-error', '');
    var mine = nextTurn();
    show($('zprep-w-lookup-status'), 'flex');
    if ($('zprep-w-lookup-msg')) $('zprep-w-lookup-msg').textContent = 'Searching…';
    post('zprep_lookup', { query: q }).then(function (res) {
      if (mine !== turn) return;   // another job was opened, or searched for, meanwhile
      hide($('zprep-w-lookup-status'));
      if (!res || !res.success) { lookUpFailed((res && res.data && res.data.message) || 'Lookup failed.'); return; }
      takeLookup(res.data || {}, null);
    }).catch(function (err) { if (mine !== turn) return; hide($('zprep-w-lookup-status')); lookUpFailed('Network error: ' + err); });
  }

  // Said under the search box, and shown: another app may have asked, with the top of the list on the screen.
  function lookUpFailed(msg) { setErr('zprep-w-lookup-error', msg); inSight($('zprep-w-lookup-error')); }
  function inSight(el) { if (el && el.scrollIntoView) el.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }

  // What a search, or a card that came from billing, found: a CRM lead, several to pick from, or a job without a lead that
  // billing or the Jobs app has. card: the card that was tapped, or null.
  function takeLookup(d, card) {
    if (d.source === 'crm_multi') {
      state.source = 'crm';
      state.pendingLeads = d.leads || [];
      renderLeadPicker(d.query, state.pendingLeads, card, d.or || null);
      return;
    }
    if (d.source === 'crm') {
      newJob(card);
      state.source = 'crm';
      state.leadId = d.lead_id; state.cachedNotes = d.notes || null; state.customer = d.customer || {};
      state.install = absorbInstall(jobKeys({ lead_id: d.lead_id, estimate_number: (d.customer || {}).estimate_number }), d.install);
      renderMatch(); startParse();
      return;
    }
    var matches = d.matches || [];
    if (!matches.length) { lookUpFailed('No jobs found.'); return; }
    if (matches.length === 1) { openMatch(matches[0], d.source || 'billing', card); return; }
    renderMatchPicker(d.query, matches, d.source || 'billing');
  }
  // A job without a lead: from billing, or from the Jobs app. Its sizes are typed here, unless its lead turns up by its number.
  function openMatch(m, source, card) {
    var detail = m.customer_detail || {};
    newJob(card);
    state.source = source;
    state.match = m;
    state.install = absorbInstall(jobKeys({ estimate_number: m.number }), m.install_fallback);
    state.customer = {
      customer_id: m.customer_id || '', name: detail.name || m.customer_name || '', email: detail.email || '', phone: detail.phone || '', address: detail.address || '',
      estimate_number: m.number || '', invoice_number: m.invoice_number || '', code: m.code || '', job_key: m.job_key || '', salesperson: '', total: ''
    };
    renderMatch(); startParse();
  }

  // Where the sizes on the screen come from: the shop's own order, this page, or the notes in the CRM.
  function showOrigin() {
    var from = isShopJob() ? 'shop' : ((state.typed || (!state.leadId && state.source !== 'crm')) ? 'here' : 'crm');
    [['zprep-w-from-crm', 'crm', ''], ['zprep-w-from-here', 'here', ''], ['zprep-w-from-shop', 'shop', 'flex']].forEach(function (x) {
      var el = $(x[0]); if (!el) return;
      if (from === x[1]) show(el, x[2] || undefined); else hide(el);
    });
  }
  function renderMatch() {
    $('zprep-w-customer').innerHTML = buildCustomerCardHtml();
    // A shop job's rows are its own: there is no note to correct and none to read again.
    showOrigin();
    showView('zprep-w-match');
  }

  // The bill is made out to one name and the lead may carry another (one of them booked, the other pays): both are said.
  function names() {
    var bill = String(state.billName || '').trim(), lead = String((state.customer && state.customer.name) || '').trim();
    var same = function (x) { return x.toLowerCase().replace(/\s+/g, ' '); };
    return { first: bill || lead, lead: (bill && lead && same(bill) !== same(lead)) ? lead : '' };
  }
  // The document a job goes by, in words.
  function jobRef() {
    var c = state.customer || {};
    if (isShopJob()) return shopJobRef(state.remake);
    if (c.estimate_number) return 'Est #' + c.estimate_number;
    if (c.invoice_number) return 'Invoice #' + c.invoice_number;
    return c.code ? 'Project ' + c.code : '';
  }

  /* Build customer card HTML for reuse on plan view */
  function buildCustomerCardHtml() {
    var c = state.customer || {}, who = names(), ref = jobRef();
    return '<div class="zprep-w-customer-card"><div class="zprep-w-customer-name">' + esc(who.first || '(unknown)') + '</div>' +
      (who.lead ? '<div class="zprep-w-customer-addr">On the CRM lead: ' + esc(who.lead) + '</div>' : '') + '<div class="zprep-w-customer-meta">' +
      // A shop job has no estimate: it is named by its own reference.
      (ref ? '<span>' + esc(ref) + '</span>' : '') +
      (c.salesperson ? '<span class="zprep-w-sep">·</span><span>SP: ' + esc(c.salesperson) + '</span>' : '') +
      (c.total ? '<span class="zprep-w-sep">·</span><span>' + esc(c.total) + '</span>' : '') +
      '</div>' + (c.address ? '<div class="zprep-w-customer-addr">' + esc(c.address) + '</div>' : '') +
      (c.phone ? '<div class="zprep-w-customer-addr">☎ ' + esc(c.phone) + '</div>' : '') + '</div>';
  }

  /* ── LEAD PICKER (multi-result) ── */
  function pickerPanel() {
    var sel = $('zprep-w-select');
    if (!sel) {
      sel = document.createElement('div');
      sel.id = 'zprep-w-select';
      sel.className = 'zprep-w-panel';
      var lookup = $('zprep-w-lookup');
      if (lookup && lookup.parentNode) lookup.parentNode.insertBefore(sel, lookup.nextSibling);
    }
    return sel;
  }
  // Several jobs without a lead: an estimate and an invoice may share a number, and a customer has more than one job.
  function renderMatchPicker(query, matches, source) {
    var sel = pickerPanel();
    sel.innerHTML = '<div class="zprep-w-select-head"><h3>' + matches.length + ' jobs found for "' + esc(query) + '"</h3><p class="zprep-w-hint">Pick the one to cut.</p></div><div class="zprep-w-select-list">' +
      matches.map(function (m, i) {
        var ref = m.number ? 'Est #' + m.number : (m.invoice_number ? 'Invoice #' + m.invoice_number : (m.code ? 'Project ' + m.code : ''));
        return '<div class="zprep-w-select-card"><button type="button" class="zprep-w-select-info zprep-w-select-one" data-idx="' + i + '">' +
          '<span class="zprep-w-select-name">' + esc((m.customer_detail && m.customer_detail.name) || m.customer_name || ref) + '</span>' +
          '<span class="zprep-w-select-meta">' + esc([ref, (m.customer_detail && m.customer_detail.address) || '', m.created_at ? String(m.created_at).slice(0, 10) : ''].filter(Boolean).join(' · ')) + '</span>' +
          (installChipHtml(m.install_fallback) ? '<span class="zprep-w-select-install">' + installChipHtml(m.install_fallback) + '</span>' : '') + '</button></div>';
      }).join('') + '</div><div class="zprep-w-actions"><button type="button" id="zprep-w-select-back" class="zprep-w-btn zprep-w-btn-secondary zprep-w-btn-full">Back to Search</button></div>';
    showView('zprep-w-select');
    sel.querySelectorAll('.zprep-w-select-one').forEach(function (b) {
      b.addEventListener('click', function () { openMatch(matches[parseInt(b.getAttribute('data-idx'), 10)], source, null); });
    });
    $('zprep-w-select-back').addEventListener('click', function () { showView('zprep-w-lookup'); });
  }
  // card: the card of the list these leads were looked up for; or: that card's job without a lead, for when none of them is it.
  function renderLeadPicker(query, leads, card, or) {
    var sel = pickerPanel();

    var html = '<div class="zprep-w-select-head">' +
      '<h3>' + leads.length + (leads.length === 1 ? ' lead' : ' leads') + ' found for "' + esc(query) + '"</h3>' +
      '<p class="zprep-w-hint">' + (card ? 'The card is ' + esc((card.invoice ? 'invoice #' : 'estimate #') + card.number) + '. Which of these is its lead?' : 'Select a job to cut, or check multiple for a batch.') + '</p>' +
      '</div><div class="zprep-w-select-list">';

    leads.forEach(function (l, idx) {
      html += '<div class="zprep-w-select-card" data-idx="' + idx + '">' +
        '<label class="zprep-w-select-check"><input type="checkbox" class="zprep-w-batch-cb" data-idx="' + idx + '"></label>' +
        '<div class="zprep-w-select-info" data-idx="' + idx + '">' +
          '<div class="zprep-w-select-name">' + esc(l.customer || 'Lead #' + l.lead_id) + '</div>' +
          '<div class="zprep-w-select-meta">' +
            (l.city ? '<span>' + esc(l.city) + '</span>' : '') +
            (l.date ? '<span class="zprep-w-sep">·</span><span>' + esc(l.date) + '</span>' : '') +
            (l.cut_count ? '<span class="zprep-w-sep">·</span><span>' + l.cut_count + ' pieces</span>' : '') +
            (l.estimate_num ? '<span class="zprep-w-sep">·</span><span>Est #' + esc(l.estimate_num) + '</span>' : '') +
          '</div>' +
          (installChipHtml(l.install_fallback) ? '<div class="zprep-w-select-install">' + installChipHtml(l.install_fallback) + '</div>' : '') +
        '</div>' +
      '</div>';
    });

    html += '</div>' +
      '<div class="zprep-w-actions">' +
        '<button id="zprep-w-batch-go" class="zprep-w-btn zprep-w-btn-primary zprep-w-btn-full" style="display:none;">Cut Selected Batch</button>' +
        (or ? '<button type="button" id="zprep-w-select-none" class="zprep-w-btn zprep-w-btn-primary zprep-w-btn-full">None of these: open it without a lead</button>' : '') +
        '<button id="zprep-w-select-back" class="zprep-w-btn zprep-w-btn-secondary zprep-w-btn-full">Back to Search</button>' +
      '</div>';

    sel.innerHTML = html;
    showView('zprep-w-select');

    sel.querySelectorAll('.zprep-w-select-info').forEach(function (el) {
      el.addEventListener('click', function () {
        var idx = parseInt(el.getAttribute('data-idx'));
        selectSingleLead(leads[idx], card);
      });
    });
    if ($('zprep-w-select-none')) $('zprep-w-select-none').addEventListener('click', function () { openMatch(or, 'billing', card); });

    sel.querySelectorAll('.zprep-w-batch-cb').forEach(function (cb) {
      cb.addEventListener('change', function () {
        var checked = sel.querySelectorAll('.zprep-w-batch-cb:checked');
        var batchBtn = $('zprep-w-batch-go');
        if (checked.length > 1) {
          batchBtn.textContent = 'Cut ' + checked.length + ' Jobs as Batch';
          batchBtn.style.display = '';
        } else {
          batchBtn.style.display = 'none';
        }
      });
    });

    var batchBtn = $('zprep-w-batch-go');
    if (batchBtn) {
      batchBtn.addEventListener('click', function () {
        var checked = sel.querySelectorAll('.zprep-w-batch-cb:checked');
        var selected = [];
        checked.forEach(function (cb) { selected.push(leads[parseInt(cb.getAttribute('data-idx'))]); });
        if (selected.length > 0) selectBatchLeads(selected);
      });
    }

    var backBtn = $('zprep-w-select-back');
    if (backBtn) backBtn.addEventListener('click', function () { showView('zprep-w-lookup'); });
  }

  function selectSingleLead(lead, card) {
    newJob(card);
    state.leadId = lead.lead_id;
    state.cachedNotes = lead.notes || null;
    state.install = lead.install_fallback || null;   // carry the install date to the cut sheet
    state.customer = {
      name: lead.customer || '', email: '', phone: '',
      address: lead.city || '', estimate_number: lead.estimate_num || '',
      salesperson: '', total: ''
    };
    state.source = 'crm';
    renderMatch();
    startParse();
  }

  function selectBatchLeads(leads) {
    var allNotes = [];
    var leadIds = [];
    leads.forEach(function (l) {
      leadIds.push(l.lead_id);
      if (l.notes) allNotes = allNotes.concat(l.notes);
    });
    newJob();
    state.leadId = leadIds[0];
    state.batchLeadIds = leadIds;
    state.cachedNotes = allNotes;
    // One sheet for several jobs is needed by the first of them that goes in. The server ranks the dates; the page has only
    // their words. Without any date: the first job's line.
    var dated = leads.filter(function (l) { return typeof l.install_rank === 'number'; }).sort(function (x, y) { return x.install_rank - y.install_rank; });
    state.install = ((dated[0] || leads[0]) || {}).install_fallback || null;
    state.customer = {
      name: leads[0].customer || '', email: '', phone: '',
      address: leads[0].city || '', estimate_number: leads.map(function(l){ return l.estimate_num; }).filter(Boolean).join(', '),
      salesperson: '', total: ''
    };
    state.source = 'crm';
    renderMatch();
    startParse();
  }

  /* ── PARSE ── */
  // While a job's notes are read, its stages are shown (reading, parsing, computing), each with a
  // spinner that turns into a check, and a bar, so that the wait is seen to be work.
  var PARSE_STAGES = ['Reading notes from CRM', 'Parsing measurements', 'Computing layout'];

  function parseLoaderHTML() {
    var steps = '';
    for (var i = 0; i < PARSE_STAGES.length; i++) {
      steps += '<div class="zprep-w-stage" data-stage="' + i + '">' +
                 '<span class="zprep-w-stage-ic"><span class="zprep-w-stage-dot"></span></span>' +
                 '<span class="zprep-w-stage-lbl">' + esc(PARSE_STAGES[i]) + '</span>' +
               '</div>';
    }
    return '<div class="zprep-w-loader" role="status" aria-live="polite">' +
             '<div class="zprep-w-loader-bar"><i id="zprep-w-loader-fill"></i></div>' +
             '<div class="zprep-w-stages">' + steps + '</div>' +
           '</div>';
  }

  var CHECK_SVG = '<svg class="zprep-w-stage-check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>';

  // active = index currently working (spinner); done = number completed (checks).
  function setParseStage(active, done) {
    var fill = $('zprep-w-loader-fill');
    var stages = document.querySelectorAll('.zprep-w-stage');
    if (!stages.length) return;
    Array.prototype.forEach.call(stages, function (el) {
      var i = parseInt(el.getAttribute('data-stage'), 10);
      var ic = el.querySelector('.zprep-w-stage-ic');
      var complete = (i < done) || (done >= PARSE_STAGES.length);
      el.classList.toggle('is-active', i === active && !complete);
      el.classList.toggle('is-done', complete);
      if (complete)            ic.innerHTML = CHECK_SVG;
      else if (i === active)   ic.innerHTML = '<span class="zprep-w-stage-spin"></span>';
      else                     ic.innerHTML = '<span class="zprep-w-stage-dot"></span>';
    });
    if (fill) {
      var pct = (done >= PARSE_STAGES.length) ? 100 : ([12, 50, 84][active] || 0);
      fill.style.width = pct + '%';
    }
  }

  // What a job's notes are read with. Several jobs on one sheet are said to be so, and the number on the card that was
  // tapped goes along: a lookup may have found the job under another one.
  function parsePayload() {
    var payload = { customer: state.customer };
    if (state.leadId) payload.lead_id = state.leadId;
    if (state.cachedNotes) payload.notes = state.cachedNotes;
    if (state.batchLeadIds && state.batchLeadIds.length > 1) payload.batch = '1';
    if (state.tapped) payload.origin_card = state.tapped;
    payload.source_job = sourceJob();
    return withCard(payload);
  }
  // The card of the list a job was opened from goes along: what is done with the job is done with that card too.
  function withCard(data) {
    if (state.cardRef) { data.card_ref = state.cardRef; data.card_invoice = state.cardInvoice ? '1' : '0'; }
    return data;
  }

  function startParse() {
    var mine = nextTurn();
    $('zprep-w-measurements').innerHTML = parseLoaderHTML();
    setParseStage(0, 0); // Stage 1: Reading — begins now.
    setErr('zprep-w-parse-error', ''); $('zprep-w-compute').disabled = true;

    var payload = parsePayload();

    // Each early stage stays on the screen for a moment, so that it can be read. The last one waits
    // for the answer itself, however long that takes.
    var STAGE_READING_MS = 1900;  // hold "Reading" before advancing to "Parsing"
    var STAGE_PARSING_MS = 1900;  // minimum visible "Parsing" before the editor
    var parsingShownAt = null;

    var stillMine = function () { return mine === turn; };
    var stillMounted = function () { return !!document.querySelector('.zprep-w-stage'); };

    // Stage 2: Parsing — after a calm beat on Reading (notes are gathered/
    // assembled before the call, so Reading genuinely precedes Parsing).
    setTimeout(function () {
      if (stillMine() && stillMounted()) { setParseStage(1, 1); parsingShownAt = Date.now(); }
    }, STAGE_READING_MS);

    var finish = function (paint) {
      var apply = function () { if (stillMine()) paint(); };
      if (!stillMounted()) { apply(); return; }
      // Ensure Parsing has been visible for its minimum dwell, measured from
      // whenever it actually appeared (it may not have shown yet on a fast net).
      var showParsingThenFinish = function () {
        var shownFor = parsingShownAt ? (Date.now() - parsingShownAt) : 0;
        var wait = Math.max(0, STAGE_PARSING_MS - shownFor);
        setTimeout(function () {
          if (!stillMine()) return;
          setParseStage(2, 2);            // Stage 3 done → all checks, bar full
          setTimeout(apply, 600);          // let the final check settle, calmly
        }, wait);
      };
      if (parsingShownAt === null) {
        // Response beat the Reading dwell: show Parsing now, then hold it.
        setParseStage(1, 1); parsingShownAt = Date.now();
      }
      showParsingThenFinish();
    };

    post('zprep_parse_measurements', payload).then(function (res) {
      if (!stillMine()) return;
      if (!res || !res.success) {
        var no = (res && res.data) || {};
        if (no.lead_id) state.leadId = no.lead_id;
        state.canType = !!no.can_type;
        state.measurements = [];
        var said = function () {
          $('zprep-w-measurements').innerHTML = '';
          setErr('zprep-w-parse-error', no.can_type && !state.leadId ? '' : (no.message || 'Parse failed.'));   // a job without a lead has no notes: that is said above the form
          showOrigin();
          drawTyped(true);
        };
        if (no.can_type) said(); else finish(said);   // nothing was read: there is no work to wait for
        if (res && res.data && res.data.with_office) loadApprovedToCut(); // the list no longer holds it
        return;
      }
      state.leadId = (res.data && res.data.lead_id) || state.leadId;
      state.ai = (res.data && res.data.ai) || null;   // who read the notes, and what the Ai was not shown (reader-notes.js)
      state.plan = null;   // an earlier plan is not of these rows
      state.parsed = (res.data && res.data.parsed) || null;
      // Did the server fold in salesperson adjustment notes?
      state.appliedAdjustments = !!(res.data && res.data.applied_adjustments);
      state.billSaid = (res.data && typeof res.data.bill_said === 'string') ? res.data.bill_said : '';
      var got = res.data || {};
      state.cutColor = got.cut_color || null;
      state.typed = got.typed || null; state.typedUnused = got.typed_unused || null; state.canType = !!got.can_type;
      state.bring = got.bring || null;
      state.measurements = prepareEditableRows(state.parsed);
      var drawn = function () { showOrigin(); renderMeasurementsEditor(); drawTyped(false); $('zprep-w-compute').disabled = false; };
      if (state.typed) drawn(); else finish(drawn);   // typed sizes are read by nobody
    }).catch(function (err) {
      if (!stillMine()) return;
      finish(function () { $('zprep-w-measurements').innerHTML = ''; setErr('zprep-w-parse-error', 'Network error: ' + err); });
    });
  }


  /* ── SIZES TYPED HERE ──
   * A job without measurements in the CRM: whoever works it types them, or photographs the sheet they are on
   * (job-sizes.js). The server says whether this person may, for this job. */
  function openSizes() {
    var host = $('zprep-w-typed');
    if (!host || !window.ZPREPSizes) return;
    var mine = turn;
    window.ZPREPSizes.form(host, {
      post: post, headed: $('zprep-w-from-here').style.display !== 'none', kinds: zprepWidgetData.sizeKinds || [], colors: zprepWidgetData.colors || [], photo: !!shopRights().runPhoto,
      job: { lead_id: state.leadId || 0, source_job: sourceJob(), customer_name: names().first }, typed: state.typed,
      closed: function () { if (mine === turn) drawTyped(false); },
      saved: function () { if (mine !== turn) return; state.cachedNotes = null; startParse(); }
    });
  }
  function byWhom(t) { return (t.by ? ' by ' + t.by : '') + (t.on ? ' on ' + t.on : ''); }
  // What is said under the rows about sizes typed here. now: there are no measurements at all, so the form opens at once.
  function drawTyped(now) {
    var host = $('zprep-w-typed'); if (!host) return;
    host.textContent = ''; host.hidden = true;
    var t = state.typed, says = '', press = '';
    if (t) { says = 'Typed' + byWhom(t) + (t.photo ? ', from a photo' : '') + '.'; press = state.canType ? 'Change the sizes' : ''; }
    else if (state.typedUnused) { says = 'Sizes were typed here' + byWhom(state.typedUnused) + '. They are not used: the lead has measurements of its own now.'; }
    else if (state.canType) { if (now) { openSizes(); return; } says = 'No sizes were found in the notes.'; press = 'Type or photograph the sizes'; }
    if (!says) return;
    host.hidden = false;
    var p = document.createElement('p'); p.className = 'zprep-w-hint'; p.textContent = says; host.appendChild(p);
    if (press) {
      var b = document.createElement('button');
      b.type = 'button'; b.className = 'zprep-w-btn zprep-w-btn-secondary'; b.textContent = press;
      b.addEventListener('click', openSizes);
      host.appendChild(b);
    }
  }

  /* ── THE COLOUR TO CUT ──
   * Auto: what the job's newest invoice or estimate says, else the colour picked for this job before, else each row's own.
   * One picked here holds for the whole job; "As each row says" leaves every row its own. */
  function colorChoice() {
    var sel = $('zprep-w-color-select'), v = sel ? String(sel.value || '') : '';
    if (v === 'rows') return { color: '', from: 'rows' };
    if (v) return { color: v, from: 'picked' };
    var a = state.cutColor || {};
    return a.color ? { color: a.color, from: a.from || '' } : { color: '', from: '' };
  }

  /* ── THE GRADE OF THE MATERIAL ──
   * Only where the business keeps a material in more than one grade. A roll's colour name then stands for a colour in a grade
   * (grades.of), and the two choices together are one roll. */
  function gradeSet() { return zprepWidgetData.grades || null; }
  function rollSplit(name) {
    var g = zprepWidgetData.grades, n = String(name || '').toLowerCase();
    return (g && g.of && g.of[n]) || { color: n, grade: '' };
  }
  // The name of the roll for a colour in a grade; the two side by side when there is no such roll (the plan then says so).
  function rollName(color, grade) {
    var g = gradeSet(), name = '';
    if (!g || !grade || grade === 'usual') return color;
    Object.keys(g.of).forEach(function (n) { if (g.of[n].color === color && g.of[n].grade === grade) name = n; });
    return name || (color + ' ' + grade);
  }
  function gradeChoice() {
    var sel = $('zprep-w-grade-select'), v = sel && gradeSet() ? String(sel.value || '') : 'rows';
    if (v === 'rows') return { grade: '', from: 'rows' };
    if (v) return { grade: v, from: 'picked' };
    var kept = (state.cutColor || {}).grade || '';
    return kept ? { grade: kept, from: 'kept' } : { grade: '', from: '' };
  }
  // The roll a row is cut from, with the choices for the whole job over its own.
  function rowRoll(r) {
    var whole = colorChoice().color, grade = gradeChoice().grade;
    if (!gradeSet()) return whole || r.color;
    var own = rollSplit(r.color), all = rollSplit(whole);
    return rollName(whole ? all.color : own.color, grade || all.grade || own.grade);
  }
  // A roll's colour in words: "grey", or "grey · heavy" for a roll of a grade.
  function rollWords(name) {
    var is = rollSplit(name);
    return is.grade ? is.color + ' · ' + is.grade : String(name || '');
  }
  function gradeLine() {
    var g = gradeChoice();
    if (!g.grade || (isShopJob() && g.from !== 'picked')) return '';
    return 'Grade: ' + (g.grade === 'usual' ? gradeSet().usual : g.grade) + (g.from === 'kept' ? ' (picked for this job before)' : ' (picked here)') + '.';
  }

  function colorLine() {
    var said = colorSaid(), grade = gradeLine();
    return said + (said && grade ? ' ' : '') + grade;
  }
  function colorSaid() {
    var c = colorChoice(), a = state.cutColor || {}, said = '';
    if (isShopJob() && c.from !== 'picked') return '';
    if (c.color) {
      said = 'Cut color: ' + c.color + (c.from === 'paper' ? ' (from ' + (a.doc || 'billing') + ')' : (c.from === 'kept' ? ' (picked for this job before)' : ' (picked here)')) + '.';
      // What the notes say instead is the office's to know: whoever cuts is told one colour.
      var others = {};
      (state.typed ? (state.typed.rows || []) : state.measurements).forEach(function (r) { var own = rollSplit(r.color).color; if (own && own !== rollSplit(c.color).color) others[own] = 1; });
      if (zprepWidgetData.canManage && Object.keys(others).length) said += (state.typed ? ' The sizes typed here said ' : ' The notes said ') + Object.keys(others).join(' and ') + '.';
    }
    if (a.missing) said += (said ? ' ' : '') + 'The ' + (a.doc || 'paperwork') + ' says ' + a.missing + ', and no roll of that color is in stock.';
    return said;
  }
  function drawColorLine() {
    var el = $('zprep-w-color-line'); if (!el) return;
    var t = colorLine();
    el.textContent = t; el.style.display = t ? 'block' : 'none';
    el.className = 'zprep-w-hint zprep-w-color-line' + ((state.cutColor || {}).missing ? ' is-missing' : '');
  }
  // A roll in the list has a colour (and a grade): picking one picks them, and a choice it does not fit puts the roll back to Auto.
  function rollPicked() {
    var roll = getForceRoll(), sel = $('zprep-w-color-select'), grade = $('zprep-w-grade-select'), is = rollSplit(roll.color);
    if (roll.width && roll.color && sel) sel.value = is.color;
    if (roll.width && roll.color && grade) grade.value = is.grade || 'usual';
    colorsChanged();
  }
  function colorPicked() {
    var roll = getForceRoll(), c = colorChoice();
    if (roll.width && roll.color && rollName(rollSplit(c.color).color, gradeChoice().grade || rollSplit(c.color).grade) !== roll.color) $('zprep-w-roll-select').value = '0';
    colorsChanged();
  }
  function colorsChanged() {
    drawColorLine();
    if (state.measurements.length && document.querySelector('#zprep-w-measurements .zprep-w-m-row')) renderMeasurementsEditor();
  }

  /* What a row carries besides its size, and carries back when the plan is made: a size that is the shop's standard one
   * (nobody measured it), a size typed as the piece itself, and the size it is cut at where that is not the size it
   * shows. Two rows that differ in the first two are not one row. */
  function rowMarks(m) {
    return { size_source: m.size_source === 'standard' ? 'standard' : '', as_typed: !!m.as_typed, as_cut: !!m.as_cut, cut_w_in: m.cut_w_in, cut_h_in: m.cut_h_in };
  }
  // A row's size as the person cutting reads it: the size it is cut at, "(as cut)", and the size it is trimmed to.
  function rowSize(r) {
    var has = r.width_in != null && r.height_in != null;
    var dims = has ? fmtIn(r.width_in) + '" × ' + fmtIn(r.height_in) + '"' : 'needs dims';
    if (!r.as_cut || r.cut_w_in == null || r.cut_h_in == null) return { dims: dims, trim: '' };
    var same = has && Math.max(r.width_in, r.height_in) === Math.max(r.cut_w_in, r.cut_h_in) && Math.min(r.width_in, r.height_in) === Math.min(r.cut_w_in, r.cut_h_in);
    return {
      dims: fmtIn(r.cut_w_in) + '" × ' + fmtIn(r.cut_h_in) + '"' + asCut(r),
      trim: (has && !same && r.size_source !== 'standard') ? 'Then trim to ' + dims + '.' : ''
    };
  }
  function asCut(d) { return (d && d.as_cut) ? ' (as cut)' : ''; }

  function prepareEditableRows(parsed) {
    if (!parsed || !Array.isArray(parsed.measurements)) return [];
    var map = {};
    parsed.measurements.forEach(function (m) {
      var marks = rowMarks(m);
      var key = [m.kind, m.shape, m.color, (m.width_in != null ? Number(m.width_in).toFixed(2) : 'null'), (m.height_in != null ? Number(m.height_in).toFixed(2) : 'null'), m.customer_install ? 'ci' : 'std', marks.size_source, marks.as_typed ? 'typed' : ''].join('|');
      if (!map[key]) { map[key] = Object.assign({ kind: m.kind, shape: m.shape, color: m.color, width_in: m.width_in, height_in: m.height_in, customer_install: !!m.customer_install, qty: 0, sides: {}, confidence: m.confidence, source_line: m.source_line || '', notes: m.notes || '' }, marks); }
      map[key].qty += (m.qty || 1);
      var sl = m.side ? (/^(\d+|[A-Za-z])$/.test(m.side) ? 'Side ' + m.side : String(m.side)) : '(unspecified)';
      map[key].sides[sl] = (map[key].sides[sl] || 0) + (m.qty || 1);
    });
    return Object.keys(map).map(function (k) { return map[k]; });
  }

  function renderMeasurementsEditor() {
    var rows = state.measurements;   // one colour or grade for the whole job: every row is cut in it, and says so
    drawColorLine();
    if (!rows.length) { $('zprep-w-measurements').innerHTML = '<p class="zprep-w-hint">No measurements found in the note.</p>'; drawReaderNotes(); return; }
    var html = '';
    // Let the cutter know the quantities reflect salesperson notes,
    // not just the base measurement block, so an adjusted count isn't a surprise.
    if (state.appliedAdjustments) {
      html += '<p class="zprep-w-hint zprep-w-adj-hint">✎ ' + (state.ai && Number(state.ai.withheld) > 0
        ? 'The lead has later notes, and the Ai was not shown all of them: the rows may not hold every change those notes ask for. The line under a row says what was changed.'
        : 'The salesperson\'s adjustment notes are applied: quantities reflect the notes on the lead, not just the base estimate. The line under a row says what was changed.') + '</p>';
    }
    if (state.billSaid) html += '<p class="zprep-w-hint zprep-w-adj-hint">✎ ' + esc(state.billSaid) + '</p>';
    html += '<div class="zprep-w-m-grid">';
    rows.forEach(function (r, i) {
      var size = rowSize(r), dims = size.dims, color = rowRoll(r), pal = paletteFor(color);
      html += '<div class="zprep-w-m-row" data-idx="' + i + '"><div class="zprep-w-m-top"><span class="zprep-w-m-qty">' + esc(r.qty) + '×</span><span class="zprep-w-m-label">' + esc(kindLabel(r.kind)) + '</span><span class="zprep-w-m-dims">' + esc(dims) + '</span><span class="zprep-w-m-color" style="background:' + pal.stock + ';color:' + pal.label + '">' + esc(rollWords(color)) + '</span>' + (r.customer_install ? '<span class="zprep-w-flag-sm">CI</span>' : '') + '</div>' + (size.trim ? '<div class="zprep-w-m-notes zprep-w-m-trim">' + esc(size.trim) + '</div>' : '') + (r.notes ? '<div class="zprep-w-m-notes">' + esc(r.notes) + '</div>' : '') + '</div>';
    });
    $('zprep-w-measurements').innerHTML = html + '</div>';
    drawReaderNotes();
  }
  // What the server said about the reading itself, above the rows, or above "none found" (reader-notes.js). A shop job's
  // rows were read by nobody.
  function drawReaderNotes() {
    if (window.ZPREPReader && !state.remake) window.ZPREPReader.draw($('zprep-w-measurements'), state.ai, { debug: state.debug });
  }

  /* ── WORKSPACE + ROLL HELPERS ── */
  function getWorkspace() {
    var active = document.querySelector('#zprep-w-workspace-toggle .zprep-w-toggle-btn.active');
    return (active && active.getAttribute('data-val')) || '';
  }
  function getForceRoll() {
    var sel = $('zprep-w-roll-select');
    if (!sel || !sel.value || sel.value === '0') return { width: 0, color: '' };
    // The options are the configured rolls; each carries its own width and colour.
    var opt = sel.options[sel.selectedIndex];
    var w = opt ? parseInt(opt.getAttribute('data-width'), 10) : 0;
    return w > 0 ? { width: w, color: String(opt.getAttribute('data-color') || '') } : { width: 0, color: '' };
  }

  /* ── COMPUTE ── */
  function computeCuts() {
    if (!state.measurements.length) return;
    if (window.ZPREPSizes && window.ZPREPSizes.typing()) { setErr('zprep-w-parse-error', 'Save the sizes you typed first, or cancel them.'); return; }
    setErr('zprep-w-parse-error', '');
    var mine = turn, ask = ++computes;
    var stillMine = function () { return mine === turn && ask === computes; };
    $('zprep-w-compute').disabled = true; $('zprep-w-compute').textContent = 'Computing…';
    var flatMeasurements = [];
    state.measurements.forEach(function (r) {
      Object.keys(r.sides).forEach(function (sl) {
        flatMeasurements.push({ kind: r.kind, qty: r.sides[sl], width_in: r.width_in, height_in: r.height_in, shape: r.shape, color: r.color, side: sl.replace('Side ', '').replace('(unspecified)', ''), customer_install: r.customer_install, source_line: r.source_line, notes: r.notes, size_source: r.size_source || '', as_typed: !!r.as_typed });
      });
    });
    state.useLeftovers = !!($('zprep-w-use-leftovers') && $('zprep-w-use-leftovers').checked);
    var ws = getWorkspace();
    var roll = getForceRoll();
    if (state.remake && !roll.width && state.remake.force_roll) roll = { width: state.remake.force_roll, color: '' };
    var data = {
      measurements: flatMeasurements,
      use_leftovers: state.useLeftovers ? '1' : '0',
      source_job: sourceJob(),
      lead_id: state.remake ? 0 : (state.leadId || 0),
      customer_name: state.remake ? '' : names().first,
      customer_id: (state.customer && state.customer.customer_id) || '',
      card_ref: state.cardRef || '',
      workspace: ws,
      force_roll: roll.width,
      debug: state.debug ? '1' : '0'
    };
    var color = colorChoice();
    if (color.color && !inPrivacyView()) { data.force_color = color.color; data.force_color_from = color.from; }
    if (gradeChoice().grade && !inPrivacyView()) data.force_grade = gradeChoice().grade;
    post('zprep_compute_cuts', data).then(function (res) {
      if (!stillMine()) return;
      $('zprep-w-compute').disabled = false; $('zprep-w-compute').textContent = 'Compute Cut Plan';
      if (!res || !res.success) { setErr('zprep-w-parse-error', (res && res.data && res.data.message) || 'Compute failed.'); return; }
      state.plan = res.data;
      state.reservedLeftoverIds = (res.data.leftover_reservations || []).map(function (r) { return r.leftover_id; });
      renderPlan();
    }).catch(function (err) { if (!stillMine()) return; $('zprep-w-compute').disabled = false; $('zprep-w-compute').textContent = 'Compute Cut Plan'; setErr('zprep-w-parse-error', 'Network error: ' + err); });
  }

  /* ── SQUARE FOOTAGE HELPER ── */
  function calcTotalSqFt(plan) {
    var total = 0;
    (plan.pages || []).forEach(function (page) {
      total += (page.roll_width_in * page.sheet_length) / 144;
    });
    return Math.round(total * 10) / 10;
  }
  // The feet pulled from each roll, from the sheets as they are now: a sheet edited by hand may be longer or shorter than the plan made it.
  function materialFeet(plan, r) {
    var inches = 0;
    (plan.pages || []).forEach(function (page) {
      if (Number(page.roll_width_in) === Number(r.width) && String(page.color) === String(r.color)) inches += Number(page.sheet_length) || 0;
    });
    return inches > 0 ? Math.round(inches / 12 * 100) / 100 : r.feet;
  }
  // The sizes of one kind of piece, for the note: "[A]" for one size, "[A × 8, B × 3]" for several.
  function deliverableSizes(d) {
    var dims = Object.keys(d.dimensions || {});
    if (!dims.length) return '';
    return ' [' + dims.map(function (k) { return k + asCut(d) + (dims.length > 1 ? ' × ' + d.dimensions[k] : ''); }).join(', ') + ']';
  }
  function calcPageSqFt(page) {
    return Math.round((page.roll_width_in * page.sheet_length) / 144 * 10) / 10;
  }
  // What a cut sheet is cut from, in words: a roll (its width, its colour, and its grade where it has one) or a stock sheet.
  function pageStockLabel(page) {
    var col = rollWords(page.color).toUpperCase();
    if (page.stock_sheet) return fmtIn(page.stock_sheet.w) + '" x ' + fmtIn(page.stock_sheet.l) + '" SHEET · ' + col;
    return page.roll_width_in + '" ' + col;
  }
  // Is the job on the screen a shop job (a remake or an internal order)? Both marks must agree:
  // state.remake alone can be left over from a shop job whose plan never opened, and a customer's
  // card drawn after that must still show the customer's estimate number.
  function isShopJob() { return !!state.remake && state.source === 'remake'; }
  // How a shop job is named where a customer job shows its estimate number.
  function shopJobRef(card) {
    if (!card) return '';
    if (card.kind === 'internal') return 'Internal order' + (card.ref_code ? ' ' + card.ref_code : '');
    return 'Remake' + (card.remake_id ? ' #' + card.remake_id : '');
  }

  /* ── RENDER CUT PLAN ── */
  function renderPlan() {
    var p = state.plan; if (!p) return;
    showView('zprep-w-plan');

    var pages = p.pages || [];
    var totalSqFt = calcTotalSqFt(p);

    // The ways out stand at the top, where the customer's name is; the same presses are at the foot of the page.
    var internal = isShopJob() && state.remake.kind === 'internal';
    var planSummaryHtml = '<div class="zprep-w-topnav"><button type="button" id="zprep-w-top-back" class="zprep-w-btn zprep-w-btn-ghost">← ' + (internal ? 'Back to the list' : 'Back to the measurements') + '</button>' +
      '<button type="button" id="zprep-w-top-reset" class="zprep-w-btn zprep-w-btn-ghost">Start over</button></div>' + buildCustomerCardHtml();
    var colorSaid = colorLine();
    if (colorSaid) planSummaryHtml += '<p class="zprep-w-hint zprep-w-color-line">' + esc(colorSaid) + '</p>';

    // An internal order says what it is for and who for, and that it is the shop's own.
    if (isShopJob() && state.remake.kind === 'internal') {
      var io = state.remake;
      planSummaryHtml += '<div class="zprep-io-banner">' +
        '<strong>Internal order' + (io.ref_code ? ' · ' + esc(io.ref_code) : '') + '</strong>' + (io.purpose_label ? ': ' + esc(io.purpose_label) : '') +
        (io.for_whom ? (' · for ' + esc(io.for_whom)) : '') +
        (io.reason_text ? ('<div class="zprep-w-hint">' + esc(io.reason_text) + '</div>') : '') +
        (io.sheet ? ('<div class="zprep-w-hint">Cut from ' + esc(fmtIn(io.sheet.w)) + '" x ' + esc(fmtIn(io.sheet.l)) + '" sheets.</div>') : '') +
        (io.assignee_name ? ('<div class="zprep-w-hint">Assigned to <strong>' + esc(io.assignee_name) + '</strong></div>') : '') +
        '<div class="zprep-w-hint">The shop cutting for itself: nothing goes to the CRM or to billing.</div>' +
        '</div>';
    }

    // A remake says why it is made, what it replaces, and who has it.
    if (isShopJob() && !internal) {
      var rm = state.remake;
      planSummaryHtml += '<div class="zprep-io-banner"><strong>Remake</strong>' + (rm.reason_label ? ': ' + esc(rm.reason_label) : '') + (rm.reason_text ? ' · ' + esc(rm.reason_text) : '') +
        (rm.parent_label ? '<div class="zprep-w-hint">Replaces pieces of an earlier job: ' + esc(rm.parent_label) + '</div>' : '') +
        (rm.standard_note ? '<div class="zprep-w-hint">' + esc(rm.standard_note) + '</div>' : '') +
        (rm.assignee_name ? '<div class="zprep-w-hint">Assigned to <strong>' + esc(rm.assignee_name) + '</strong></div>' : '') +
        '<div class="zprep-w-hint">A record of the shop: nothing is billed for it.</div></div>';
    }

    if (isShopJob() && mayRemove(state.remake)) planSummaryHtml += '<div id="zprep-io-remove-top"></div>';

    planSummaryHtml += '<div class="zprep-w-summary-grid"><div><strong>' + (p.summary.total_pieces || 0) + '</strong><span>Pieces</span></div><div><strong>' + pages.length + '</strong><span>Cut Sheet' + (pages.length !== 1 ? 's' : '') + '</span></div><div><strong>' + totalSqFt + '</strong><span>Sq Ft Used</span></div></div>' +
      (p.warnings && p.warnings.length ? '<div class="zprep-w-warnings">' + p.warnings.map(function(w){return '<div class="zprep-w-warn">' + esc(w) + '</div>';}).join('') + '</div>' : '');

    $('zprep-w-plan-summary').innerHTML = planSummaryHtml;
    $('zprep-w-top-back').addEventListener('click', backFromPlan);
    $('zprep-w-top-reset').addEventListener('click', resetAll);
    var gone = $('zprep-io-remove-top');
    if (gone) { var onScreen = state.remake; gone.appendChild(window.ZPREPShop.removeJob(onScreen, { post: post }, function () { shopGone(onScreen); })); }

    // One size of label for all the sheets on the screen.
    var screenFont = computeGlobalFont(pages);

    var pagesHtml = '';
    pages.forEach(function (page, idx) {
      var svg = renderNestingSVG(page, false, { fontIn: screenFont });
      var sqft = calcPageSqFt(page);
      var delHtml = (page.deliverables || []).map(function(d){ return '<div class="zprep-w-page-del">• ' + esc(d.qty) + ' × ' + esc(d.label) + (d.dims ? ' [' + esc(d.dims) + asCut(d) + ']' : '') + '</div>'; }).join('');
      // A page of a stock-sheet plan is one sheet: it is named by the sheet's size, not by a roll and a
      // length to pull, and its layout is not dragged (a sheet cannot be made longer).
      pagesHtml += '<div class="zprep-w-page-card"><div class="zprep-w-page-header"><strong>' + esc(pageStockLabel(page)) + '</strong><span>Sheet ' + (idx+1) + ' of ' + pages.length + '</span></div><div class="zprep-w-page-meta">' + (page.stock_sheet ? 'One sheet' : ('Cut ' + fmtIn(page.sheet_length) + '" (' + page.linear_feet.toFixed(1) + ' ft)')) + ' · ' + page.piece_count + ' pcs · ' + sqft + ' sq ft</div><div class="zprep-w-diagram" tabindex="0" role="button" aria-label="Tap to enlarge">' + svg + '</div>' + (page.stock_sheet ? '' : '<div class="zprep-w-page-cardactions"><button type="button" class="zprep-w-editbtn" data-idx="' + idx + '">✎ Edit layout</button></div>') + '<div class="zprep-w-page-deliverables">' + delHtml + '</div>' + (window.ZPREPSections ? window.ZPREPSections.pageExtra(page) : '') + '</div>';
    });
    $('zprep-w-pages').innerHTML = pagesHtml;
    document.querySelectorAll('#zprep-w-pages .zprep-w-diagram').forEach(function(d){ d.addEventListener('click', function(){ openModal(d.innerHTML); }); });
    document.querySelectorAll('#zprep-w-pages .zprep-w-editbtn').forEach(function(b){ b.addEventListener('click', function(e){ e.stopPropagation(); openSheetEditor(parseInt(b.getAttribute('data-idx'), 10)); }); });

    var delFullHtml = (p.deliverables || []).map(function(d){
      var dimsStr = Object.keys(d.dimensions || {}).map(function(k){ return esc(k) + asCut(d) + ' × ' + d.dimensions[k]; }).join(', ');
      var badge = d.not_cut ? '<span class="zprep-w-flag-sm zprep-w-flag-premade">READY-MADE · NOT CUT</span>' : '';
      var why = (d.not_cut && d.not_cut_reason) || (d.as_cut && d.note) || '';
      var reason = why ? '<div class="zprep-w-deliverable-sub zprep-w-deliverable-note">' + esc(why) + '</div>' : '';
      return '<label class="zprep-w-deliverable' + (d.not_cut ? ' zprep-w-deliverable-notcut' : '') + '"><input type="checkbox"><div><strong>' + esc(d.qty) + ' × ' + esc(d.label) + '</strong>' + badge + (dimsStr ? '<div class="zprep-w-deliverable-sub">' + dimsStr + '</div>' : '') + reason + '</div></label>' +
        (window.ZPREPSections ? window.ZPREPSections.runButton(d) : '');
    }).join('');
    var ready = readyMade(p);
    if (ready) {
      delFullHtml += '<div class="zprep-w-ready"><strong>Goes with the job: ' + ready.qty + ' ready-made ' + (ready.qty === 1 ? 'piece' : 'pieces') + '</strong>' +
        '<div class="zprep-w-hint">Not cut here. Put ' + (ready.qty === 1 ? 'it' : 'them') + ' with the cut pieces, so that nothing is left behind.' + (ready.bring.length ? ' Bring too: <strong>' + esc(ready.bring.join(', ')) + '</strong>.' : '') + '</div></div>';
    }
    if (window.ZPREPSections && !state.remake) {
      delFullHtml += '<button type="button" class="zprep-w-btn zprep-w-btn-secondary zprep-sec-open" data-run-dims="">Field measurements</button>';
    }
    $('zprep-w-deliverables').innerHTML = delFullHtml;
    document.querySelectorAll('#zprep-w-deliverables .zprep-sec-open').forEach(function (b) {
      b.addEventListener('click', function () { openSections(b.getAttribute('data-run-dims') || ''); });
    });

    // The material, as an area: no money is shown on this page.
    var costHtml = '<table class="zprep-w-cost-table"><tbody>';
    (p.material_cost && p.material_cost.rolls || []).forEach(function(r){
      // A stock-sheet row counts sheets, not feet of a roll.
      if (r.sheets) { costHtml += '<tr><td>' + esc(r.label) + '</td><td>' + esc(r.sheets) + ' sheet' + (Number(r.sheets) !== 1 ? 's' : '') + '</td><td>' + esc(r.sq_ft) + ' sq ft</td></tr>'; return; }
      var feet = materialFeet(p, r);
      var sqft = Math.round(feet * ((Number(r.width) || 0) / 12) * 10) / 10;
      costHtml += '<tr><td>' + esc(r.label) + '</td><td>' + esc(feet) + ' ft</td><td>' + sqft + ' sq ft</td></tr>';
    });
    costHtml += '<tr class="zprep-w-cost-total"><td colspan="2">Total</td><td>' + totalSqFt + ' sq ft</td></tr></tbody></table>';
    $('zprep-w-cost').innerHTML = costHtml;

    renderCutState(p.cut_state || null);
    // An internal order was not reviewed on the measurements screen (its rows are the order's own), so
    // the way back from its plan is the list.
    var backBtn = $('zprep-w-back-to-match');
    if (backBtn) backBtn.textContent = (isShopJob() && state.remake.kind === 'internal') ? 'Back to the list' : 'Back to Measurements';
    renderDebugUI();
  }

  // The ready-made pieces of a plan, and what the business brings with them, by what this job's notes say; null: there are none.
  function readyMade(p) {
    var qty = (p.deliverables || []).reduce(function (n, d) { return n + (d.not_cut && !d.is_run ? (parseInt(d.qty, 10) || 0) : 0); }, 0);
    return qty > 0 ? { qty: qty, bring: state.bring || zprepWidgetData.bring || [] } : null;
  }

  /* ── FIELD MEASUREMENTS (sections of a long run) ── */
  function openSections(dims) {
    if (!window.ZPREPSections || state.remake) return;
    var mine = turn;
    window.ZPREPSections.open({
      post: post,
      job: { lead_id: state.leadId || 0, source_job: sourceJob() },
      colors: (zprepWidgetData.colors || []),
      run: dims ? { dims: dims } : null,
      photo: !!shopRights().runPhoto,
      comma: !!(zprepWidgetData.settings || {}).decimalComma,
      done: function () { if (mine === turn && state.measurements && state.measurements.length) { computeCuts(); } }
    });
  }

  /* ── CUT STATE ──
   * What has been cut on this job (shop pieces; field runs when the plan has them). A shop job (a
   * remake or an internal order) has no CRM lead to send to, so its plan offers "Mark as cut" instead
   * (shopDoneBar()). */
  function renderCutState(cs) {
    var host = $('zprep-w-cutstate');
    if (!host) {
      host = document.createElement('div');
      host.id = 'zprep-w-cutstate';
      host.className = 'zprep-w-cutstate';
      var sum = $('zprep-w-plan-summary');
      if (sum && sum.parentNode) sum.parentNode.insertBefore(host, sum.nextSibling);
    }
    var html = '';
    if (cs && cs.headline) html += '<div class="zprep-w-cutstate-line">' + esc(cs.headline) + '</div>';
    host.innerHTML = html;
    host.style.display = html ? 'block' : 'none';
    var sync = $('zprep-w-sync');
    if (sync) { sync.style.display = state.remake ? 'none' : ''; sync.textContent = syncLabel(); }
    shopDoneBar();
  }

  /* ── REMAKES ──
   * A remake carries its own rows, so tapping it plans directly (no CRM lookup). Its rows are behind the plan, one press
   * back, and stand under what went wrong when it cannot be planned. */
  function planRemake(r) {
    if (!r) return;
    nextTurn();
    newJob();
    state.remake = r;
    state.source = 'remake';
    state.customer = { name: r.title || '', email: '', phone: '', address: '', estimate_number: '', salesperson: '', total: '' };
    renderMatch();
    state.measurements = prepareEditableRows({ measurements: r.measurements || [] });
    renderMeasurementsEditor();
    $('zprep-w-compute').disabled = !state.measurements.length;
    if (state.measurements.length) computeCuts();
  }

  function postForm(action, data) { return post(action, data).then(function (res) { return res || {}; }); }

  function optionList(list, chosen, blank) {
    var h = blank != null ? '<option value="">' + esc(blank) + '</option>' : '';
    list.forEach(function (o) { h += '<option value="' + esc(o.v) + '"' + (String(o.v) === String(chosen) ? ' selected' : '') + '>' + esc(o.t) + '</option>'; });
    return h;
  }

  var USERS = null;
  function withUsers(cb) {
    if (USERS) { cb(USERS); return; }
    postForm('zprep_users_list', {}).then(function (res) { USERS = (res.success && res.data && res.data.users) || []; cb(USERS); });
  }

  function openAssign(j) {
    withUsers(function (users) {
      var key = cardJobKey(j);
      openModal('<div class="zprep-w-form"><h3>Assign this job</h3>' +
        '<p class="zprep-w-hint">' + esc(j.title || j.customer || key) + '</p>' +
        '<label class="zprep-w-label" for="zprep-as-user">Person</label>' +
        '<select id="zprep-as-user" class="zprep-w-input">' + optionList(users.map(function (u) { return { v: u.id, t: u.name + (u.role_label ? ' (' + u.role_label + ')' : '') }; }), j.assignee_id || '', 'Choose…') + '</select>' +
        '<div class="zprep-w-form-row"><button type="button" id="zprep-as-save" class="zprep-w-btn zprep-w-btn-primary">Assign</button>' +
        (j.assignee_id ? ' <button type="button" id="zprep-as-clear" class="zprep-w-btn zprep-w-btn-ghost">Unassign</button>' : '') + '</div>' +
        '<div id="zprep-as-msg" class="zprep-w-error" style="display:none;"></div></div>');
      $('zprep-as-save').addEventListener('click', function () {
        var uid = $('zprep-as-user').value;
        if (!uid) { setErr('zprep-as-msg', 'Choose a person.'); return; }
        postForm('zprep_assign', { job_key: key, assignee_id: uid, job_label: j.title || j.customer || '' }).then(function (res) {
          if (!res.success) { setErr('zprep-as-msg', (res.data && res.data.message) || 'Could not assign.'); return; }
          closeModal(); loadApprovedToCut();
        });
      });
      var clr = $('zprep-as-clear');
      if (clr) clr.addEventListener('click', function () {
        postForm('zprep_unassign', { job_key: key }).then(function (res) {
          if (!res.success) { setErr('zprep-as-msg', (res.data && res.data.message) || 'Could not unassign.'); return; }
          closeModal(); loadApprovedToCut();
        });
      });
    });
  }

  var RM = { reasons: {}, colors: [], widths: [] };
  function rmRowHtml(v) {
    v = v || {};
    // The kinds the business cuts; one that a pasted list or an older remake names stays, under its own word.
    var kinds = (ioForm().kinds || []).map(function (k) { return { v: k.id, t: k.label }; }), kind = v.kind || 'custom';
    if (!kinds.some(function (k) { return k.v === kind; })) kinds.push({ v: kind, t: kindLabel(kind) });
    var colorOpts = optionList(RM.colors.map(function (c) { return { v: c, t: c }; }), v.color || '', 'Job color');
    return '<div class="zprep-rm-row">' +
      '<input class="zprep-w-input zprep-rm-qty" type="number" min="1" value="' + esc(v.qty || 1) + '" aria-label="Quantity">' +
      '<select class="zprep-w-input zprep-rm-kind" aria-label="Kind">' + optionList(kinds, kind) + '</select>' +
      '<input class="zprep-w-input zprep-rm-w" type="number" step="0.01" value="' + esc(v.width === '' ? '' : (v.width || '')) + '" placeholder="W" aria-label="Width (in)">' +
      '<input class="zprep-w-input zprep-rm-h" type="number" step="0.01" value="' + esc(v.height === '' ? '' : (v.height || '')) + '" placeholder="H" aria-label="Height (in)">' +
      '<select class="zprep-w-input zprep-rm-color" aria-label="Color">' + colorOpts + '</select>' +
      '<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-rm-del" aria-label="Remove row">×</button>' +
      '<input class="zprep-w-input zprep-rm-notes" type="text" maxlength="191" value="' + esc(v.notes || '') + '" placeholder="Note for this row (optional)" aria-label="Note"></div>';
  }
  function rmCollect() {
    var out = [];
    document.querySelectorAll('#zprep-rm-rows .zprep-rm-row').forEach(function (row) {
      out.push({
        qty: row.querySelector('.zprep-rm-qty').value, kind: row.querySelector('.zprep-rm-kind').value,
        width: row.querySelector('.zprep-rm-w').value, height: row.querySelector('.zprep-rm-h').value,
        color: row.querySelector('.zprep-rm-color').value, notes: row.querySelector('.zprep-rm-notes').value
      });
    });
    return out;
  }
  function rmSetRows(rows) {
    var host = $('zprep-rm-rows'); if (!host) return;
    host.innerHTML = (rows && rows.length ? rows : [{}]).map(rmRowHtml).join('');
  }
  function openRemakes() {
    postForm('zprep_remakes_list', {}).then(function (res) {
      if (!res.success) return;
      var d = res.data || {};
      RM.reasons = d.reasons || {}; RM.colors = d.colors || []; RM.widths = d.widths || [];
      withUsers(function (users) {
        var reasons = Object.keys(RM.reasons).map(function (k) { return { v: k, t: RM.reasons[k] }; });
        var list = (d.remakes || []).filter(function (r) { return r.kind !== 'internal'; }).map(function (r) {
          return '<div class="zprep-rm-item" data-id="' + esc(r.remake_id) + '"><strong>' + esc(r.title) + '</strong> · ' + esc(r.reason_label) +
            ' · <em>' + esc(r.status) + '</em>' + (r.assignee_name ? ' · ' + esc(r.assignee_name) : '') +
            ' <button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-rm-st" data-st="done">Done</button></div>';
        }).join('');
        openModal('<div class="zprep-w-form"><h3>Remakes</h3>' +
          '<label class="zprep-w-label" for="zprep-rm-parent">The original job: estimate # (optional)</label>' +
          '<div class="zprep-w-search-row"><input id="zprep-rm-parent" class="zprep-w-input" type="text" maxlength="40"><button type="button" id="zprep-rm-find" class="zprep-w-btn zprep-w-btn-ghost">Find the customer</button></div>' +
          '<div id="zprep-rm-found" class="zprep-w-hint" role="status"></div>' +
          '<label class="zprep-w-label" for="zprep-rm-customer">Customer / job</label><input id="zprep-rm-customer" class="zprep-w-input" type="text">' +
          '<label class="zprep-w-label" for="zprep-rm-label">What the original job is called (optional)</label><input id="zprep-rm-label" class="zprep-w-input" type="text" maxlength="191">' +
          '<label class="zprep-w-label" for="zprep-rm-reason">Reason</label><select id="zprep-rm-reason" class="zprep-w-input">' + optionList(reasons, 'other') + '</select>' +
          '<input id="zprep-rm-reason-text" class="zprep-w-input" type="text" placeholder="Details (optional)">' +
          '<label class="zprep-w-label" for="zprep-rm-note">A note for whoever cuts it (optional)</label><textarea id="zprep-rm-note" class="zprep-w-input" rows="2" maxlength="2000"></textarea>' +
          '<label class="zprep-w-label" for="zprep-rm-color">Color</label><select id="zprep-rm-color" class="zprep-w-input">' + optionList(RM.colors.map(function (c) { return { v: c, t: c }; }), '', 'From the rows') + '</select>' +
          '<label class="zprep-w-label" for="zprep-rm-roll">Roll width</label><select id="zprep-rm-roll" class="zprep-w-input">' + optionList(RM.widths.map(function (w) { return { v: w, t: w + '"' }; }), '', zprepWidgetData.autoRoll || 'Auto') + '</select>' +
          '<label class="zprep-w-label" for="zprep-rm-paste">Paste a cut list (optional)</label><textarea id="zprep-rm-paste" class="zprep-w-input" rows="3"></textarea>' +
          '<button type="button" id="zprep-rm-read" class="zprep-w-btn zprep-w-btn-ghost">Read the rows</button>' +
          '<div id="zprep-rm-rows"></div><button type="button" id="zprep-rm-add" class="zprep-w-btn zprep-w-btn-ghost">Add a row</button>' +
          '<label class="zprep-w-label" for="zprep-rm-assignee">Assign to (optional)</label><select id="zprep-rm-assignee" class="zprep-w-input">' + optionList(users.map(function (u) { return { v: u.id, t: u.name }; }), '', 'Nobody') + '</select>' +
          '<div class="zprep-w-form-row"><button type="button" id="zprep-rm-create" class="zprep-w-btn zprep-w-btn-primary">Add remake</button></div>' +
          '<div id="zprep-rm-msg" class="zprep-w-error" style="display:none;"></div>' +
          (list ? '<h4>Open remakes</h4>' + list : '') + '</div>');
        rmSetRows([]);
        // The number names the customer, so that nobody types the name: asked once for each number, and never over a name
        // somebody typed.
        var asked = '', filled = '';
        var find = function (pressed) {
          var n = $('zprep-rm-parent').value.replace(/^[\s#]+|\s+$/g, ''), who = $('zprep-rm-customer'), out = $('zprep-rm-found');
          if (!n || (n === asked && !pressed)) return;
          asked = n; out.textContent = 'Looking…';
          postForm('zprep_remake_customer', { number: n }).then(function (r) {
            if (asked !== n || $('zprep-rm-customer') !== who) return;   // another number was typed, or the form is closed
            if (!r.success) { out.textContent = (r.data && r.data.message) || 'Not found. Type the customer.'; return; }
            var name = (r.data && r.data.customer) || '';
            out.textContent = 'Est #' + n + ' is ' + name + '\u2019s.';
            if (!who.value.trim() || who.value === filled) { who.value = name; filled = name; }
          }).catch(function () { if (asked === n && $('zprep-rm-found') === out) out.textContent = 'Network error. Type the customer.'; });
        };
        $('zprep-rm-find').addEventListener('click', function () { find(true); });
        $('zprep-rm-parent').addEventListener('change', function () { find(false); });
        $('zprep-rm-add').addEventListener('click', function () { var host = $('zprep-rm-rows'); host.insertAdjacentHTML('beforeend', rmRowHtml({})); });
        $('zprep-rm-rows').addEventListener('click', function (e) { if (e.target.classList.contains('zprep-rm-del')) { var row = e.target.closest('.zprep-rm-row'); if (row) row.remove(); } });
        $('zprep-rm-read').addEventListener('click', function () {
          var txt = $('zprep-rm-paste').value.trim(); if (!txt) { setErr('zprep-rm-msg', 'Paste some text first.'); return; }
          var b = $('zprep-rm-read'); b.disabled = true; b.textContent = 'Reading…';
          postForm('zprep_remake_parse', { text: txt }).then(function (r) {
            b.disabled = false; b.textContent = 'Read the rows';
            if (!r.success) { setErr('zprep-rm-msg', (r.data && r.data.message) || 'Could not read that.'); return; }
            setErr('zprep-rm-msg', window.ZPREPReader ? window.ZPREPReader.said(r.data.ai) : '');   // what the Ai was not shown
            rmSetRows(r.data.pieces || []);
            if (r.data.parent && r.data.parent.type === 'est' && !$('zprep-rm-parent').value) { $('zprep-rm-parent').value = r.data.parent.num; find(false); }
          }).catch(function () { b.disabled = false; b.textContent = 'Read the rows'; setErr('zprep-rm-msg', 'Network error.'); });
        });
        $('zprep-rm-create').addEventListener('click', function () {
          var parent = $('zprep-rm-parent').value.replace(/^[\s#]+|\s+$/g, ''), go = $('zprep-rm-create');
          go.disabled = true;
          postForm('zprep_remake_create', {
            customer_label: $('zprep-rm-customer').value, parent_job_key: parent ? 'est:' + parent : '', parent_label: $('zprep-rm-label').value.trim() || (parent ? 'Est #' + parent : ''),
            reason_code: $('zprep-rm-reason').value, reason_text: $('zprep-rm-reason-text').value, standard_note: $('zprep-rm-note').value,
            color: $('zprep-rm-color').value, force_roll: $('zprep-rm-roll').value || 0,
            pieces: rmCollect(), assignee_id: $('zprep-rm-assignee').value || 0
          }).then(function (r) {
            go.disabled = false;
            if (!r.success) { setErr('zprep-rm-msg', (r.data && r.data.message) || 'Could not add the remake.'); return; }
            closeModal(); loadApprovedToCut();
          }).catch(function () { go.disabled = false; setErr('zprep-rm-msg', 'Network error. The remake was not added.'); });
        });
        document.querySelectorAll('.zprep-rm-item').forEach(function (item) {
          var r = (d.remakes || []).filter(function (x) { return String(x.remake_id) === item.getAttribute('data-id'); })[0];
          if (r) item.appendChild(window.ZPREPShop.removeJob(r, { post: post }, function () { item.remove(); shopGone(r); }));
        });
        document.querySelectorAll('.zprep-rm-st').forEach(function (b) {
          b.addEventListener('click', function () {
            var item = b.closest('.zprep-rm-item');
            postForm('zprep_remake_set_status', { remake_id: item.getAttribute('data-id'), status: b.getAttribute('data-st') }).then(function (r) {
              if (r.success) { item.remove(); loadApprovedToCut(); }
            });
          });
        });
      });
    });
  }

  /* ══════════════════════════════════════════════════════════════════
   * INTERNAL ORDERS
   *
   * Work the shop cuts for itself. An internal order is a shop job like a remake (its own rows, no CRM
   * lead, nothing sent to billing), with a purpose, who it is for, and the stock it is cut from: sheets
   * of a stated size, or a roll. What the form offers (purposes, kinds of piece, a starting sheet size)
   * is the business's own and arrives from the server. No money is shown in this app: what a piece
   * would sell for is typed on the form and read only by the year-end page. Nothing here uses a browser
   * alert or confirm.
   * ══════════════════════════════════════════════════════════════════ */

  // For a value inside an attribute (esc() leaves quotes alone).
  function ioAttr(s) { return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;'); }
  // Only the ok / err mark changes: the element keeps its other classes.
  function ioSay(el, text, kind) { if (!el) return; el.classList.remove('ok', 'err'); if (kind) el.classList.add(kind); el.textContent = text || ''; }
  function ioHoursText(h) { var n = Number(h); if (isNaN(n)) return ''; return String(Math.round(n * 100) / 100); }
  var ioCards = [];

  // A card the server just sent replaces the copies the lists hold, so opening the job again shows
  // what was saved.
  function ioRemember(card) {
    if (!card || !card.job_key) return;
    [state.approvedJobs, ioCards].forEach(function (list) {
      if (!list) return;
      for (var i = 0; i < list.length; i++) {
        if (list[i] && list[i].job_key === card.job_key) { if (list[i].pinned) card.pinned = true; list[i] = card; }
      }
    });
  }

  // An internal order is planned from its own saved rows and stock (the server reads them from the
  // order, whatever the request carries), so opening one goes straight to its plan. opts.onOk() runs
  // when the plan is in hand; opts.onFail(message) is told a failure; opts.onSettled() runs when the
  // reply is in, whatever it was. A reply that lands after another job was opened is dropped: it is not
  // that job's plan.
  function planInternal(card, opts) {
    if (!card || !card.job_key) return;
    opts = opts || {};
    var mine = card.job_key, at = nextTurn();
    var stillMine = function () { return at === turn && isShopJob() && state.remake.job_key === mine; };
    var settled = function () { if (opts.onSettled) opts.onSettled(); };
    var failed = function (message) {
      if (!stillMine()) return;
      state.remake = null; state.source = null;
      if (opts.onFail) opts.onFail(message); else setErr('zprep-w-lookup-error', message);
    };
    newJob();
    state.remake = card;
    state.source = 'remake';
    state.customer = { name: card.title || '', email: '', phone: '', address: '', estimate_number: '', salesperson: '', total: '' };
    setErr('zprep-w-lookup-error', '');
    post('zprep_compute_cuts', {
      measurements: [],
      use_leftovers: '0',
      source_job: mine,
      lead_id: 0,
      customer_name: '',
      customer_id: '',
      card_ref: '',
      force_roll: card.force_roll || 0,
      debug: state.debug ? '1' : '0'
    }).then(function (res) {
      settled();
      if (!res || !res.success) { failed((res && res.data && res.data.message) || 'Could not open this order.'); return; }
      if (!stillMine()) return;
      state.plan = res.data;
      if (opts.onOk) opts.onOk();
      renderPlan();
    }).catch(function (err) { settled(); failed('Network error: ' + err); });
  }

  /* The bar under a shop job's plan, where a customer job has "Send to CRM": "Mark as cut" (with "Not
   * cut yet" to take it back) and, on an internal order, the hours spent. */
  function shopDoneBar() {
    var bar = $('zprep-io-donebar');
    var sync = $('zprep-w-sync');
    if (!isShopJob() || !state.plan || !state.remake.remake_id) { if (bar && bar.parentNode) bar.parentNode.removeChild(bar); return; }
    if (!bar) {
      if (!sync || !sync.parentNode) return;
      bar = document.createElement('div'); bar.id = 'zprep-io-donebar'; bar.className = 'zprep-io-donebar';
      sync.parentNode.insertBefore(bar, sync);
    }
    var card = state.remake;
    var myId = String(card.remake_id);
    // A reply belongs to the job that asked. If another job is on the screen when it lands, it is dropped.
    var mine = function () { return isShopJob() && String(state.remake.remake_id) === myId; };
    var cs = (state.plan && state.plan.cut_state) || {};
    var cut = (cs.state === 'complete');
    var internal = (card.kind === 'internal');
    // Hours typed and not yet saved survive a redraw of the bar for the same job (Mark as cut redraws it).
    var oldIn = $('zprep-io-hours-in');
    var typed = (oldIn && bar.getAttribute('data-id') === myId) ? oldIn.value : null;
    bar.setAttribute('data-id', myId);
    var shown = (typed !== null) ? typed : (card.labor_set ? ioHoursText(card.labor_hours) : '');
    var html = '';
    if (internal && !inPrivacyView()) {   // a test order's time is nobody's work
      html += '<div class="zprep-io-hours">' +
        '<label for="zprep-io-hours-in">Hours spent on this order</label>' +
        '<div class="zprep-io-hours-row"><input id="zprep-io-hours-in" type="number" inputmode="decimal" min="0" max="1000" step="0.25" class="zprep-w-input" value="' + ioAttr(shown) + '">' +
        '<button type="button" id="zprep-io-hours-save" class="zprep-w-btn zprep-w-btn-secondary">Save hours</button></div>' +
        '<div id="zprep-io-hours-msg" class="zprep-io-msg" role="status">' + (card.labor_set ? ('Entered' + (card.labor_by_name ? ' by ' + esc(card.labor_by_name) : '') + '.') : 'Typed by a person; the app does not time the work.') + '</div>' +
        '</div>';
    }
    html += cut
      ? '<div class="zprep-io-cutline"><span class="zprep-io-state is-cut">✓ Marked as cut</span><button type="button" id="zprep-io-uncut" class="zprep-w-btn zprep-w-btn-secondary">Not cut yet</button></div>'
      : '<button type="button" id="zprep-io-markcut" class="zprep-w-btn zprep-w-btn-primary zprep-w-btn-full">✓ Mark as cut</button>';
    html += '<div id="zprep-io-cut-msg" class="zprep-io-msg" role="status"></div>';
    bar.innerHTML = html;
    if (mayRemove(card)) bar.appendChild(window.ZPREPShop.removeJob(card, { post: post }, function () { shopGone(card); }));

    var press = function (btn, undo) {
      if (!btn) return;
      btn.addEventListener('click', function () {
        var was = btn.textContent; btn.disabled = true; btn.textContent = 'Saving…';
        post('zprep_remake_mark_cut', { remake_id: card.remake_id, undo: undo ? '1' : '0' }).then(function (res) {
          var d = (res && res.success && res.data) || null;
          if (d && d.remake) ioRemember(d.remake);
          // The list behind the plan is read again: the job leaves it (or comes back).
          if (d && (d.changed || d.complete)) loadApprovedToCut();
          if (!mine()) return;
          if (!d) { btn.disabled = false; btn.textContent = was; ioSay($('zprep-io-cut-msg'), (res && res.data && res.data.message) || 'That was not saved.', 'err'); return; }
          if (d.remake) state.remake = d.remake;
          if (state.plan && d.cut_state) state.plan.cut_state = d.cut_state;
          renderCutState(state.plan ? state.plan.cut_state : null);   // redraws this bar too
          var m = $('zprep-io-cut-msg');
          if (d.refused) ioSay(m, d.refused, 'err');
          else if (undo) ioSay(m, 'Put back to not cut.', 'ok');
          else if (d.complete) ioSay(m, 'Recorded as cut by you.', 'ok');
          else if (d.nothing) ioSay(m, 'Nothing to mark: this job has no pieces on its plan.', 'err');
          else ioSay(m, 'The bench pieces are marked. Some long pieces are still to cut.', 'ok');
        }).catch(function () { if (!mine()) return; btn.disabled = false; btn.textContent = was; ioSay($('zprep-io-cut-msg'), 'Network error. That was not saved.', 'err'); });
      });
    };
    press($('zprep-io-markcut'), false);
    press($('zprep-io-uncut'), true);

    var hs = $('zprep-io-hours-save');
    if (hs) hs.addEventListener('click', function () {
      var inp = $('zprep-io-hours-in'); var msg = $('zprep-io-hours-msg');
      var v = inp ? String(inp.value).trim() : '';
      if (v === '' || isNaN(Number(v)) || Number(v) < 0) { ioSay(msg, 'Type the hours as a number.', 'err'); return; }
      hs.disabled = true;
      post('zprep_internal_set_labor', { remake_id: card.remake_id, hours: v }).then(function (res) {
        var d = (res && res.success && res.data) || null;
        if (d && d.remake) ioRemember(d.remake);
        if (!mine()) return;
        hs.disabled = false;
        if (!d) { ioSay(msg, (res && res.data && res.data.message) || 'The hours were not saved.', 'err'); return; }
        if (d.remake) state.remake = d.remake;
        ioSay(msg, 'Saved: ' + ioHoursText(state.remake.labor_hours || 0) + ' h' + (state.remake.labor_by_name ? ', entered by ' + state.remake.labor_by_name : '') + '.', 'ok');
      }).catch(function () { if (!mine()) return; hs.disabled = false; ioSay(msg, 'Network error. The hours were not saved.', 'err'); });
    });
  }

  function ioForm() { return zprepWidgetData.internal || { purposes: [], kinds: [], sheet: null, widths: [], reportUrl: '' }; }
  // The form has two owners: a manager's order is open as it is saved; the shop's is SENT, and waits for the person shop
  // orders go to. The shop's asks for no price (that figure is the office's), and starts from a roll and the photo.
  var ioShop = false;
  var ioPhoto = null;          // the photo part of the form (shop-orders.js), where a photo can be read
  var ioStockChosen = false;   // the person picked the stock themselves: a photo read afterwards leaves it alone
  function ioVal(id) { var e = $(id); return e ? String(e.value).trim() : ''; }
  function ioAutoRoll() { return zprepWidgetData.autoRoll || ''; }
  // The stock as the form holds it now, in words.
  function ioFormStock() {
    var st = ioVal('zprep-io-stock') || 'sheet';
    return window.ZPREPShop.stockWords(st === 'sheet' ? { w: ioVal('zprep-io-sheet-w'), l: ioVal('zprep-io-sheet-l') } : null, st, ioAutoRoll());
  }

  function ioRowHtml() {
    var kinds = (ioForm().kinds || []).map(function (k) { return '<option value="' + ioAttr(k.id) + '">' + esc(k.label) + '</option>'; }).join('');
    return '<div class="zprep-io-row">' +
      '<label class="zprep-io-f zprep-io-f-kind"><span>Kind</span><select class="zprep-w-input zprep-io-v-kind">' + kinds + '</select></label>' +
      '<label class="zprep-io-f"><span>Qty</span><input class="zprep-w-input zprep-io-v-qty" type="number" inputmode="numeric" min="1" value="1"></label>' +
      '<label class="zprep-io-f"><span>Width, in.</span><input class="zprep-w-input zprep-io-v-w" type="number" inputmode="decimal" step="0.25" min="0"></label>' +
      '<label class="zprep-io-f"><span>Height, in.</span><input class="zprep-w-input zprep-io-v-h" type="number" inputmode="decimal" step="0.25" min="0"></label>' +
      (ioShop ? '' : '<label class="zprep-io-f"><span>Would sell for, each</span><input class="zprep-w-input zprep-io-v-sell" type="number" inputmode="decimal" step="0.01" min="0" placeholder="optional"></label>') +
      '<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-io-v-del" aria-label="Remove this row">×</button>' +
      '<label class="zprep-io-f zprep-io-f-notes"><span>Notes</span><input class="zprep-w-input zprep-io-v-notes" type="text" maxlength="191"></label>' +
      '<label class="zprep-io-f-cut"><input class="zprep-io-v-cut" type="checkbox"> Already cut (counted, not planned again)</label>' +
      '</div>';
  }

  function ioShellHtml() {
    var f = ioForm();
    var purposes = (f.purposes || []).map(function (p) { return { v: p.key, t: p.label }; });
    // With one purpose on file there is nothing to pick: it is the one.
    var purposeHtml = '<select id="zprep-io-purpose" class="zprep-w-input">' + optionList(purposes, purposes.length === 1 ? purposes[0].v : '', purposes.length === 1 ? null : 'Pick one…') + '</select>';
    var stock = [{ v: 'sheet', t: 'Sheets' }, { v: '0', t: zprepWidgetData.autoRoll ? 'A roll. ' + zprepWidgetData.autoRoll : 'A roll (picked for you)' }].concat((f.widths || []).map(function (w) { return { v: String(w), t: w + '" roll' }; }));
    var colors = (zprepWidgetData.colors || []).map(function (c) { return { v: c, t: c }; });
    var sw = f.sheet ? fmtIn(f.sheet.w) : '', sl = f.sheet ? fmtIn(f.sheet.l) : '';
    var to = shopRights().to || 'the office';
    var photo = shopRights().photo ? '<div id="zprep-io-photo"></div>' : '';
    return '<div class="zprep-w-form zprep-io-mgr">' +
      (inPrivacyView()
        ? '<h3>Make a test order</h3><p class="zprep-w-hint">Only you and your administrator see it. It never reaches the shop, and it is counted nowhere.</p>'
        : (ioShop
          ? '<h3>Send an order to ' + esc(to) + '</h3><p class="zprep-w-hint">Something the shop needs cut. It goes to ' + esc(to) + ', who cuts it or gives it to someone. Nothing goes to the CRM or to billing.</p>'
          : '<h3>Internal orders</h3><p class="zprep-w-hint">Work the shop cuts for itself. Nothing goes to the CRM or to billing.</p>')) +

      (ioShop && photo ? '<h4>Photo of the order</h4>' + photo : '') +
      '<h4>New order</h4>' +
      '<label class="zprep-w-label" for="zprep-io-name">Order name</label>' +
      '<input id="zprep-io-name" type="text" class="zprep-w-input" maxlength="191">' +
      '<label class="zprep-w-label" for="zprep-io-purpose">What it is for</label>' + purposeHtml +
      '<label class="zprep-w-label" for="zprep-io-for">Who it is for (optional)</label>' +
      '<input id="zprep-io-for" type="text" class="zprep-w-input" maxlength="191">' +
      '<label class="zprep-w-label" for="zprep-io-why">Why (a line for the record, optional)</label>' +
      '<input id="zprep-io-why" type="text" class="zprep-w-input" maxlength="255">' +

      '<h4>Cut from</h4>' +
      '<label class="zprep-w-label" for="zprep-io-stock">Stock</label>' +
      '<select id="zprep-io-stock" class="zprep-w-input">' + optionList(stock, ioShop ? '0' : 'sheet') + '</select>' +
      '<div id="zprep-io-sheetsize"' + (ioShop ? ' style="display:none"' : '') + '><span class="zprep-w-label">Sheet size, inches</span>' +
        '<div class="zprep-io-sheetrow"><input id="zprep-io-sheet-w" type="number" inputmode="numeric" min="1" max="120" step="1" class="zprep-w-input" value="' + ioAttr(sw) + '" aria-label="Sheet width, inches"><span>×</span>' +
        '<input id="zprep-io-sheet-l" type="number" inputmode="decimal" min="1" max="120" step="0.5" class="zprep-w-input" value="' + ioAttr(sl) + '" aria-label="Sheet length, inches"></div></div>' +
      '<label class="zprep-w-label" for="zprep-io-color">Color</label>' +
      '<select id="zprep-io-color" class="zprep-w-input">' + optionList(colors, colors.length ? colors[0].v : '') + '</select>' +

      '<h4>Pieces</h4>' +
      (ioShop ? '' : photo) +
      // One box: a photo stays in sight beside its own rows, and never over the orders listed below.
      '<div><div id="zprep-io-rows">' + ioRowHtml() + '</div>' +
      '<button type="button" id="zprep-io-addrow" class="zprep-w-btn zprep-w-btn-ghost">Add a row</button>' +
      '<div id="zprep-io-sure"></div></div>' +
      '<div id="zprep-io-msg" class="zprep-io-msg" role="status"></div>' +
      '<div class="zprep-w-form-row"><button type="button" id="zprep-io-save" class="zprep-w-btn zprep-w-btn-primary">' + esc(ioSaveLabel()) + '</button></div>' +

      // The list of orders is a manager's: the shop's own are cards in the list behind this window.
      (ioShop ? '' : '<h4>Orders</h4><div id="zprep-io-list"><p class="zprep-w-hint">Loading…</p></div>') +
      (f.reportUrl ? '<p class="zprep-w-hint"><a href="' + ioAttr(f.reportUrl) + '">Year-end totals and the spreadsheet</a></p>' : '') +
      '</div>';
  }

  function ioSaveLabel() { return ioShop ? 'Send to ' + (shopRights().to || 'the office') : 'Save order'; }

  function openInternal() {
    ioShop = !zprepWidgetData.canManage;
    if (ioShop && !shopRights().sends) return;
    ioPhoto = null; ioStockChosen = false;
    openModal(ioShellHtml());
    var stock = $('zprep-io-stock');
    // The sheet-size boxes show only while Sheets is the stock.
    var stockBox = function () { var box = $('zprep-io-sheetsize'); if (box) box.style.display = (stock.value === 'sheet') ? '' : 'none'; };
    if (stock) stock.addEventListener('change', function () { ioStockChosen = true; stockBox(); });
    ['zprep-io-sheet-w', 'zprep-io-sheet-l'].forEach(function (id) { var e = $(id); if (e) e.addEventListener('input', function () { ioStockChosen = true; }); });
    if ($('zprep-io-photo')) ioPhoto = window.ZPREPShop.form({
      photo: $('zprep-io-photo'), sure: $('zprep-io-sure'), rows: $('zprep-io-rows'),
      addRow: function () { $('zprep-io-rows').insertAdjacentHTML('beforeend', ioRowHtml()); return $('zprep-io-rows').lastElementChild; },
      name: $('zprep-io-name'), purpose: $('zprep-io-purpose'), purposes: ioForm().purposes,
      stockChosen: function () { return ioStockChosen; },
      toRoll: function () { stock.value = '0'; stockBox(); },   // what somebody writes down by hand is production, cut from a roll
      stockWords: ioFormStock, post: post
    });
    var add = $('zprep-io-addrow');
    if (add) add.addEventListener('click', function () { $('zprep-io-rows').insertAdjacentHTML('beforeend', ioRowHtml()); });
    // One listener on the holder removes a row, whichever row it is (and never the last one).
    var holder = $('zprep-io-rows');
    if (holder) holder.addEventListener('click', function (e) {
      var b = e.target && e.target.closest ? e.target.closest('.zprep-io-v-del') : null; if (!b) return;
      if (holder.querySelectorAll('.zprep-io-row').length > 1) { var row = b.closest('.zprep-io-row'); if (row) row.remove(); }
    });
    var save = $('zprep-io-save'); if (save) save.addEventListener('click', ioSubmit);
    if (!ioShop) ioReloadList();
  }

  function ioCollectRows() {
    var out = [];
    document.querySelectorAll('#zprep-io-rows .zprep-io-row').forEach(function (r) {
      var qty = parseInt(r.querySelector('.zprep-io-v-qty').value, 10) || 0; if (qty <= 0) return;
      out.push({
        kind: r.querySelector('.zprep-io-v-kind').value || 'custom',
        qty: qty,
        width: r.querySelector('.zprep-io-v-w').value,
        height: r.querySelector('.zprep-io-v-h').value,
        color: '',
        notes: r.querySelector('.zprep-io-v-notes').value,
        sell_each: r.querySelector('.zprep-io-v-sell') ? r.querySelector('.zprep-io-v-sell').value : '',
        cut_before: (r.querySelector('.zprep-io-v-cut') || {}).checked ? '1' : ''
      });
    });
    return out;
  }

  function ioSubmit() {
    var g = ioVal;
    var msg = $('zprep-io-msg'); ioSay(msg, '');
    var stock = g('zprep-io-stock') || 'sheet';
    var sheet = (stock === 'sheet');
    var args = {
      kind: 'internal',
      customer_label: g('zprep-io-name'),
      purpose_code: g('zprep-io-purpose'),
      for_whom: g('zprep-io-for'),
      reason_text: g('zprep-io-why'),
      color: g('zprep-io-color'),
      stock: sheet ? 'sheet' : 'roll',
      force_roll: sheet ? '0' : stock,
      sheet_w: sheet ? g('zprep-io-sheet-w') : '',
      sheet_l: sheet ? g('zprep-io-sheet-l') : '',
      pieces: ioCollectRows()
    };
    // The server checks all of this again; these only save a round trip.
    if (!args.customer_label) { ioSay(msg, 'Give the order a name.', 'err'); return; }
    if (!args.purpose_code) { ioSay(msg, 'Pick what the order is for.', 'err'); return; }
    if (sheet && (!(Number(args.sheet_w) > 0) || !(Number(args.sheet_l) > 0))) { ioSay(msg, 'The sheet size needs a width and a length.', 'err'); return; }
    // A question about a row read from a photo is answered before anything else, and the rows are compared with the photo.
    var problem = ioPhoto ? ioPhoto.problem() : '';
    if (problem) { ioSay(msg, problem, 'err'); return; }
    if (ioPhoto) { var more = ioPhoto.args(); Object.keys(more).forEach(function (k) { args[k] = more[k]; }); }
    if (!args.pieces.length) { ioSay(msg, 'Add at least one row.', 'err'); return; }
    if (args.pieces.some(function (v) { return !(Number(v.width) > 0) || !(Number(v.height) > 0); })) { ioSay(msg, 'Every row needs a width and a height.', 'err'); return; }
    var save = $('zprep-io-save'); if (save) { save.disabled = true; save.textContent = ioShop ? 'Sending…' : 'Saving…'; }
    var done = function () { if (save) { save.disabled = false; save.textContent = ioSaveLabel(); } };
    var not = ioShop ? 'The order was not sent.' : 'The order was not saved.';
    post(ioShop ? 'zprep_internal_shop_create' : 'zprep_remake_create', args).then(function (res) {
      done();
      if (!res || !res.success) { ioSay(msg, (res && res.data && res.data.message) || not, 'err'); return; }
      var c = (res.data && res.data.remake) || {};
      // What it is cut from, from the saved order itself, so a wrong stock is seen before anything is cut.
      var from = window.ZPREPShop.stockWords(window.ZPREPShop.asTyped(c.sheet, args.sheet_w, args.sheet_l), c.force_roll, ioAutoRoll());
      ioSay(msg, ioShop
        ? 'Sent to ' + (shopRights().to || 'the office') + (c.ref_code ? ' as ' + c.ref_code : '') + ', cut from ' + from + '. It waits in your list until they cut it or give it to someone.'
        : 'Saved' + (c.ref_code ? ' as ' + c.ref_code : '') + ', cut from ' + from + '. Assign it below, or open its plan.', 'ok');
      if (ioPhoto) ioPhoto.clear();
      // Clear what was typed, keep the stock choices (the next order is usually cut from the same).
      ['zprep-io-name', 'zprep-io-for', 'zprep-io-why'].forEach(function (id) { var e = $(id); if (e) e.value = ''; });
      var ps = $('zprep-io-purpose'); if (ps && ps.options.length > 1) ps.value = '';
      var holder = $('zprep-io-rows'); if (holder) holder.innerHTML = ioRowHtml();
      if (!ioShop) ioReloadList();
      loadApprovedToCut();
    }).catch(function () { done(); ioSay(msg, 'Network error. ' + not, 'err'); });
  }

  function ioReloadList() {
    var host = $('zprep-io-list'); if (host) host.innerHTML = '<p class="zprep-w-hint">Loading…</p>';
    postForm('zprep_remakes_list', {}).then(function (res) {
      if (!res.success) { if ($('zprep-io-list')) $('zprep-io-list').innerHTML = '<p class="zprep-w-hint">Couldn’t load the orders.</p>'; return; }
      ioCards = ((res.data && res.data.remakes) || []).filter(function (c) { return c.kind === 'internal'; });
      withUsers(ioRenderList);
    }).catch(function () { if ($('zprep-io-list')) $('zprep-io-list').innerHTML = '<p class="zprep-w-hint">Couldn’t load the orders.</p>'; });
  }

  function ioCardLine(c) {
    var bits = [];
    if (c.purpose_label) bits.push(esc(c.purpose_label));
    if (c.for_whom) bits.push('for ' + esc(c.for_whom));
    bits.push(c.sheet ? (esc(fmtIn(c.sheet.w)) + '" × ' + esc(fmtIn(c.sheet.l)) + '" sheets') : (c.force_roll ? esc(String(c.force_roll)) + '" roll' : 'roll'));
    bits.push(esc(String(c.pieces || 0)) + ' piece' + (Number(c.pieces) === 1 ? '' : 's') + (c.pieces_cut_before ? ' (' + Number(c.pieces_cut_before) + ' cut already)' : ''));
    return bits.join(' · ');
  }

  function ioRenderList(users) {
    var host = $('zprep-io-list'); if (!host) return;
    if (!ioCards.length) { host.innerHTML = '<p class="zprep-w-hint">No internal orders yet. Add one above.</p>'; return; }
    users = users || [];
    host.innerHTML = ioCards.map(function (c) {
      var cut = (c.status === 'cut' || c.status === 'done');
      var people = optionList(users.map(function (u) { return { v: u.id, t: u.name + (u.role_label ? ' (' + u.role_label + ')' : '') }; }), c.assignee_id || '', 'Pick a person…');
      return '<div class="zprep-io-item" data-job="' + ioAttr(c.job_key) + '" data-id="' + ioAttr(c.remake_id) + '">' +
        '<div class="zprep-io-item-title">' + esc(c.title) + (c.ref_code ? ' <span class="zprep-io-ref">' + esc(c.ref_code) + '</span>' : '') +
          '<span class="zprep-io-state' + (cut ? ' is-cut' : '') + '">' + (cut ? 'Cut' : (c.asked ? 'Waiting to be taken' : 'Not cut yet')) + '</span></div>' +
        '<div class="zprep-w-hint">' + ioCardLine(c) + (c.reason_text ? ' · ' + esc(c.reason_text) : '') + '</div>' +
        // An order the shop sent is taken first, in its own panel: nothing is assigned or opened from here until then.
        (c.asked ? '<div class="zprep-io-item-actions"><button type="button" class="zprep-w-btn zprep-w-btn-primary zprep-io-take">Cut it or give it to someone</button>' +
          '<span class="zprep-w-hint">Sent by ' + esc(c.sent_by_name || 'the shop') + '.</span></div>' :
        '<div class="zprep-io-item-actions">' +
          '<select class="zprep-w-input zprep-io-assignee" aria-label="Who cuts it">' + people + '</select>' +
          '<button type="button" class="zprep-w-btn zprep-w-btn-primary zprep-io-assign">' + (c.assignee_id ? 'Reassign' : 'Assign') + '</button>' +
          (c.assignee_id ? '<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-io-unassign">Unassign</button>' : '') +
          '<button type="button" class="zprep-w-btn zprep-w-btn-ghost zprep-io-open">Open plan</button>' +
        '</div>') +
        '<div class="zprep-io-item-msg zprep-io-msg" role="status">' + (c.assignee_name ? 'Assigned to ' + esc(c.assignee_name) + '.' : '') + '</div>' +
      '</div>';
    }).join('');
    ioWireList();
  }

  function ioWireList() {
    document.querySelectorAll('#zprep-io-list .zprep-io-item').forEach(function (row) {
      var job = row.getAttribute('data-job');
      var card = ioCards.filter(function (x) { return x.job_key === job; })[0] || null;
      var say = function (t, k) { ioSay(row.querySelector('.zprep-io-item-msg'), t, k); };
      var a = row.querySelector('.zprep-io-assign');
      if (a) a.addEventListener('click', function () {
        var sel = row.querySelector('.zprep-io-assignee'); var uid = parseInt(sel && sel.value, 10) || 0;
        if (uid <= 0) { say('Pick a person first.', 'err'); return; }
        var was = a.textContent; a.disabled = true; a.textContent = 'Assigning…';
        postForm('zprep_assign', { job_key: job, assignee_id: uid, job_label: card ? card.title : '', reason: 'internal' }).then(function (res) {
          if (!res.success) { a.disabled = false; a.textContent = was; say((res.data && res.data.message) || 'It was not assigned.', 'err'); return; }
          ioReloadList(); loadApprovedToCut();
        }).catch(function () { a.disabled = false; a.textContent = was; say('Network error. It was not assigned.', 'err'); });
      });
      var u = row.querySelector('.zprep-io-unassign');
      if (u) u.addEventListener('click', function () {
        u.disabled = true;
        postForm('zprep_unassign', { job_key: job }).then(function (res) {
          if (!res.success) { u.disabled = false; say((res.data && res.data.message) || 'It was not unassigned.', 'err'); return; }
          ioReloadList(); loadApprovedToCut();
        }).catch(function () { u.disabled = false; say('Network error.', 'err'); });
      });
      var o = row.querySelector('.zprep-io-open');
      if (o) o.addEventListener('click', function () {
        if (!card) return;
        o.disabled = true; say('Opening the plan…');
        planInternal(card, {
          onSettled: function () { o.disabled = false; say(''); },
          onOk: function () { closeModal(); },
          onFail: function (m) { say(m, 'err'); }
        });
      });
      var t = row.querySelector('.zprep-io-take');
      if (t && card) t.addEventListener('click', function () { openAccept(card); });
      if (card) row.appendChild(window.ZPREPShop.removeJob(card, { post: post }, function () { ioReloadList(); shopGone(card); }));
    });
  }

  // An order the shop sent is taken in a panel of its own: cut it oneself, or give it to somebody.
  function openAccept(card) {
    openModal('<div id="zprep-io-accept"></div>');
    window.ZPREPShop.accept($('zprep-io-accept'), card, {
      post: post, fmt: fmtIn, kindLabel: kindLabel, users: withUsers, mayRemove: mayRemove(card),
      taken: function (c) { ioRemember(c); loadApprovedToCut(); },
      gone: function () { closeModal(); shopGone(card); }
    });
  }

  /* ═══════════════════════════════════════════════════════════════════
   * DEBUG MODE
   *
   * A toggle (off by default; also auto-on with ?zprep_debug=1 in the URL) that,
   * after a Compute, shows the packer's reasoning: trials run, time, the winning
   * search parameters, the score breakdown (sheets / T-junctions / waste / cuts),
   * and per-sheet metrics. A "Copy report" button copies a plain-text summary so
   * the user can paste exactly what happened when reporting a good/bad layout.
   * The panel is put next to the sheet cards.
   * ═══════════════════════════════════════════════════════════════════ */
  function renderDebugUI() {
    // Keep the persistent toggle's checkbox in sync with state (e.g. when
    // ?zprep_debug=1 pre-enabled it).
    var chk = $('zprep-w-debug-check');
    if (chk && chk.checked !== !!state.debug) chk.checked = !!state.debug;

    var pagesEl = $('zprep-w-pages'); if (!pagesEl || !pagesEl.parentNode) return;
    var host = pagesEl.parentNode;

    // The report panel, made anew each time.
    var panel = $('zprep-w-debug-panel'); if (panel) panel.remove();
    if (!state.debug) return;
    var dbg = state.plan && state.plan.debug;

    panel = document.createElement('details');
    panel.id = 'zprep-w-debug-panel';
    panel.className = 'zprep-w-debug-panel';
    // Collapsed by default — opens only when the user clicks the summary.
    panel.open = false;

    if (!dbg) {
      panel.innerHTML = '<summary class="zprep-w-debug-head">🔍 Packing report</summary>' +
        '<div class="zprep-w-debug-body">Recompute to generate the report (debug data is produced at Compute time).</div>';
      host.appendChild(panel);
      return;
    }

    // Reasoning HTML (rendered as readable bullets, above the raw metrics).
    var reasoningHtml = '';
    (dbg.groups || []).forEach(function (g) {
      if (g && g.ok && g.reasoning && g.reasoning.length) {
        reasoningHtml += '<div class="zprep-w-debug-rgroup">' + esc(g.group || '') + '</div>';
        g.reasoning.forEach(function (r) {
          reasoningHtml += '<div class="zprep-w-debug-rline"><span class="zprep-w-debug-rtag">' + esc((r.stage || '').toUpperCase()) + '</span>' + esc(r.note) + '</div>';
        });
      }
    });

    var report = buildDebugReport(dbg);
    panel.innerHTML =
      '<summary class="zprep-w-debug-head">🔍 Packing report &amp; reasoning <span class="zprep-w-debug-hint">(tap to open)</span></summary>' +
      '<div class="zprep-w-debug-inner">' +
        (reasoningHtml ? '<div class="zprep-w-debug-section">Reasoning &amp; trade-offs</div>' + reasoningHtml : '') +
        '<div class="zprep-w-debug-section">Full report <button type="button" id="zprep-w-debug-copy" class="zprep-w-debug-copy">Copy report</button></div>' +
        '<pre class="zprep-w-debug-body">' + esc(report) + '</pre>' +
      '</div>';
    host.appendChild(panel);
    $('zprep-w-debug-copy').addEventListener('click', function (e) {
      e.preventDefault();
      var t = report;
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(t).then(function(){ flashCopied(); }, function(){ fallbackCopy(t); });
      } else { fallbackCopy(t); }
    });
  }

  function flashCopied() { var b = $('zprep-w-debug-copy'); if (!b) return; var o = b.textContent; b.textContent = 'Copied ✓'; setTimeout(function(){ b.textContent = o; }, 1500); }
  function fallbackCopy(t) { try { var ta = document.createElement('textarea'); ta.value = t; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); document.body.removeChild(ta); flashCopied(); } catch (e) {} }

  // Build a plain-text packing report the user can paste into a bug note.
  function buildDebugReport(dbg) {
    var L = [];
    L.push(((zprepWidgetData.contract && zprepWidgetData.contract.signature) || 'Prep') + ': packing report');
    L.push('version: ' + (dbg.version || '?') + '  ·  workspace: ' + (dbg.workspace || '?') + '  ·  force_roll: ' + (dbg.force_roll || 'auto'));
    if (state.customer) L.push('job: ' + (state.customer.name || '') + (state.customer.estimate_number ? '  (Est #' + state.customer.estimate_number + ')' : ''));
    L.push('');
    (dbg.groups || []).forEach(function (g, gi) {
      if (!g || !g.ok) { L.push('group ' + (g && g.group ? g.group : gi) + ': ' + ((g && g.reason) || 'no layout')); L.push(''); return; }
      L.push('── group: ' + g.group + ' ──');
      L.push('pieces: ' + g.piece_count + '  ·  types: ' + g.type_count + '  ·  usable width: ' + g.usable_w + '"  ·  max len: ' + g.max_len + '"');
      L.push('search: ' + g.trials_run + ' trials in ' + g.elapsed_ms + 'ms (seed ' + g.seed + ')');
      if (g.winner) L.push('winner: trial #' + g.winner.trial + ' [' + g.winner.order_kind + ']  orient=' + g.winner.orient_mode + '  strip-fill=' + (g.winner.strip_fill ? 'on' : 'off'));
      if (g.winner && g.winner.order) L.push('  order: ' + g.winner.order);
      var b = g.score_breakdown || {};
      L.push('score: ' + g.score + '  →  sheets=' + b.sheets + '  T-junctions=' + b.t_junctions + '  waste=' + b.waste_sqin + 'sqin  cuts=' + b.cuts + '  not-long-across=' + b.not_long_across);
      L.push('sheets (' + g.sheets + '):');
      (g.per_sheet || []).forEach(function (s, si) {
        L.push('  #' + (si + 1) + ': ' + s.pieces + 'pc [' + (s.types || []).join('+') + ']  len=' + s.len + '"  T-junc=' + s.t_junctions + '  cuts=' + s.cuts + '  waste=' + s.waste_pct + '%');
      });
      // Reasoning / thinking — why the search chose this layout, sheet by sheet.
      if (g.reasoning && g.reasoning.length) {
        L.push('');
        L.push('reasoning:');
        g.reasoning.forEach(function (r) {
          var tag = (r.stage || '').toUpperCase();
          L.push('  • [' + tag + '] ' + r.note);
        });
      }
      L.push('');
    });
    L.push('(end of report)');
    return L.join('\n');
  }

  /**
   * Compute one label font size (in SVG inch-units) that fits every
   * piece across an array of pages. Used so labels are a consistent size both
   * within a sheet and across sheets. Mirrors the per-piece fit math in
   * renderNestingSVG, then takes the global minimum.
   */
  function computeGlobalFont(pages) {
    var f = 6.0;
    (pages || []).forEach(function (pg) {
      (pg.pieces || []).forEach(function (p) {
        var pw = p.h, ph = p.w;   // drawn lengthwise, as renderNestingSVG() draws it
        var chars = String(p.label).length || 1;
        var rotate = ph > pw * 1.8;
        var byH = rotate ? pw * 0.55 : ph * 0.55;
        var byW = (rotate ? ph : pw) * 0.85 / (chars * 0.62);
        var fit = Math.min(byH, byW);
        if (fit < f) f = fit;
      });
    });
    return Math.max(0.8, Math.min(6.0, f));
  }

  /* ═══════════════════════════════════════════════════════════════════
   * SHEET LAYOUT EDITOR
   *
   * Lets the user fine-tune one sheet's layout by hand: click a piece to lift
   * it, drag to reposition, Ctrl/Alt/right-click to rotate 90° CW, then click
   * (or Save) to keep. Placement SNAPS to a 0.5" grid and to existing piece
   * edges (best-practice alignment), and overlaps are blocked at save. Edits
   * write back to state.plan.pages[idx].pieces and recompute the sheet's
   * length/area, so print, leftovers, and CRM all use the adjusted layout.
   * Cancel/Esc reverts. (Coordinates are plan-space: x = across the width,
   * y = along the length. The editor draws landscape — same mapping as
   * renderNestingSVG — so x→vertical, y→horizontal on screen.) A piece stays on
   * its own sheet.
   * ═══════════════════════════════════════════════════════════════════ */
  var EDIT = null; // active editor state

  function openSheetEditor(idx) {
    if (!state.plan || !state.plan.pages || !state.plan.pages[idx]) return;
    var page = state.plan.pages[idx];
    var rollW = page.roll_width_in;
    var gm = pageMargin(page); // a stock sheet has no rough edge to keep off
    var usableW = rollW - gm; // pieces live in across ∈ [0, usableW]
    var GRID = 0.5;

    // Deep-copy pieces so Cancel can revert cleanly.
    var working = (page.pieces || []).map(function (p) {
      return { x: +p.x, y: +p.y, w: +p.w, h: +p.h, label: p.label, kind: p.kind, rot: !!p.rot };
    });

    EDIT = { idx: idx, page: page, rollW: rollW, gm: gm, usableW: usableW, grid: GRID,
             pieces: working, sel: -1, maxLen: null };

    // The longest sheet the plan allows on this roll; never less than the sheet already is.
    EDIT.maxLen = Math.max(Number(page.max_length_in) || 0, Number(page.sheet_length) || 0);

    var html =
      '<div class="zprep-ed">' +
        '<div class="zprep-ed-head">' +
          '<strong>Edit layout · Sheet ' + (idx + 1) + ' (' + esc(rollW) + '" ' + esc(String(page.color).toUpperCase()) + ')</strong>' +
          '<div class="zprep-ed-hint">Click a piece to lift it · drag to move · double-click (or Ctrl/Alt/right-click) to rotate 90° · click again to drop</div>' +
        '</div>' +
        '<div id="zprep-ed-canvas" class="zprep-ed-canvas"></div>' +
        '<div class="zprep-ed-actions">' +
          '<button type="button" id="zprep-ed-rotate" class="zprep-w-btn zprep-w-btn-secondary" disabled>↻ Rotate 90°</button>' +
          '<button type="button" id="zprep-ed-reset" class="zprep-w-btn zprep-w-btn-secondary">Reset</button>' +
          '<span class="zprep-ed-spacer"></span>' +
          '<button type="button" id="zprep-ed-cancel" class="zprep-w-btn zprep-w-btn-secondary">Cancel</button>' +
          '<button type="button" id="zprep-ed-save" class="zprep-w-btn zprep-w-btn-primary">Save layout</button>' +
        '</div>' +
        '<div id="zprep-ed-warn" class="zprep-ed-warn"></div>' +
      '</div>';
    openModal(html);

    drawEditor();

    $('zprep-ed-rotate').addEventListener('click', function () { if (EDIT.sel >= 0) rotateSelected(); });
    $('zprep-ed-reset').addEventListener('click', function () {
      EDIT.pieces = (EDIT.page.pieces || []).map(function (p) { return { x:+p.x,y:+p.y,w:+p.w,h:+p.h,label:p.label,kind:p.kind,rot:!!p.rot }; });
      EDIT.sel = -1; drawEditor();
    });
    $('zprep-ed-cancel').addEventListener('click', function () { EDIT = null; closeModal(); });
    $('zprep-ed-save').addEventListener('click', saveEditor);
  }

  function edMetrics() {
    var maxLen = 0, cnt = 0;
    EDIT.pieces.forEach(function (p) { maxLen = Math.max(maxLen, p.y + p.h); cnt++; });
    return { len: Math.round(maxLen * 100) / 100, count: cnt };
  }

  function drawEditor() {
    var pad = 4;
    var m = edMetrics();
    var drawLen = Math.max(m.len, 6);
    var drawW = drawLen, drawH = EDIT.rollW; // landscape
    var svgW = drawW + pad * 2, svgH = drawH + pad * 2;
    var pal = paletteFor(EDIT.page.color);
    var fontIn = Math.max(1.2, Math.min(3.0, EDIT.rollW / 12));

    var s = '<svg id="zprep-ed-svg" viewBox="0 0 ' + svgW + ' ' + svgH + '" xmlns="http://www.w3.org/2000/svg" style="width:100%;height:auto;display:block;touch-action:none;background:' + PAGE_BG + ';">';
    s += '<rect x="' + pad + '" y="' + pad + '" width="' + drawW + '" height="' + drawH + '" fill="' + pal.stock + '" stroke="' + pal.cutLine + '" stroke-width="0.2"/>';
    s += '<rect x="' + pad + '" y="' + (pad + EDIT.usableW) + '" width="' + drawW + '" height="' + EDIT.gm + '" fill="' + pal.edge + '"/>';
    for (var gx = 0; gx <= drawLen + 1e-6; gx += EDIT.grid * 4) {
      s += '<line x1="' + (pad + gx) + '" y1="' + pad + '" x2="' + (pad + gx) + '" y2="' + (pad + EDIT.rollW) + '" stroke="' + pal.cutLine + '" stroke-width="0.03" opacity="0.18"/>';
    }
    for (var gy = 0; gy <= EDIT.rollW + 1e-6; gy += EDIT.grid * 4) {
      s += '<line x1="' + pad + '" y1="' + (pad + gy) + '" x2="' + (pad + drawLen) + '" y2="' + (pad + gy) + '" stroke="' + pal.cutLine + '" stroke-width="0.03" opacity="0.18"/>';
    }
    EDIT.pieces.forEach(function (p, i) {
      var rx = pad + p.y, ry = pad + p.x, rw = p.h, rh = p.w;
      var selected = (i === EDIT.sel);
      var fill = selected ? (pal.selected) : pal.stock;
      var fop = selected ? '0.35' : '1';
      s += '<g class="zprep-ed-piece" data-i="' + i + '" style="cursor:grab;">';
      s += '<rect x="' + rx + '" y="' + ry + '" width="' + rw + '" height="' + rh + '" fill="' + fill + '" fill-opacity="' + fop + '" stroke="' + (selected ? (pal.selected) : pal.cutLine) + '" stroke-width="' + (selected ? '0.4' : '0.15') + '"/>';
      var cx = rx + rw / 2, cy = ry + rh / 2, vert = rh > rw * 1.4;
      var t = vert ? ' transform="rotate(-90 ' + cx + ' ' + cy + ')"' : '';
      s += '<text x="' + cx + '" y="' + cy + '" font-family="Inter,sans-serif" font-size="' + fontIn.toFixed(2) + '" font-weight="800" fill="' + pal.label + '" text-anchor="middle" dominant-baseline="middle"' + t + '>' + esc(p.label) + '</text>';
      s += '</g>';
    });
    s += '<text x="' + (pad - 1.6) + '" y="' + (pad + EDIT.rollW / 2) + '" font-family="Inter" font-size="1.4" font-weight="700" fill="' + PAGE_INK + '" text-anchor="middle" transform="rotate(-90 ' + (pad - 1.6) + ' ' + (pad + EDIT.rollW / 2) + ')">' + fmtIn(EDIT.rollW) + '" wide</text>';
    s += '<text x="' + (pad + drawLen / 2) + '" y="' + (pad - 1.4) + '" font-family="Inter" font-size="1.4" font-weight="700" fill="' + PAGE_INK + '" text-anchor="middle">Cut ' + fmtIn(m.len) + '"</text>';
    s += '</svg>';

    $('zprep-ed-canvas').innerHTML = s;
    $('zprep-ed-rotate').disabled = (EDIT.sel < 0);

    var svg = $('zprep-ed-svg');
    svg.querySelectorAll('.zprep-ed-piece').forEach(function (g) {
      g.addEventListener('pointerdown', onPiecePointerDown);
      g.addEventListener('dblclick', function (e) { e.preventDefault(); EDIT.sel = parseInt(g.getAttribute('data-i'), 10); rotateSelected(); });
      g.addEventListener('contextmenu', function (e) { e.preventDefault(); EDIT.sel = parseInt(g.getAttribute('data-i'), 10); rotateSelected(); });
    });
  }

  function edPointToPlan(evt) {
    var svg = $('zprep-ed-svg'); if (!svg) return null;
    var pt = svg.createSVGPoint(); pt.x = evt.clientX; pt.y = evt.clientY;
    var ctm = svg.getScreenCTM(); if (!ctm) return null;
    var loc = pt.matrixTransform(ctm.inverse());
    var pad = 4;
    return { along: loc.x - pad, across: loc.y - pad };
  }

  var edDrag = null;
  function onPiecePointerDown(e) {
    e.preventDefault();
    var i = parseInt(e.currentTarget.getAttribute('data-i'), 10);
    EDIT.sel = i;
    var p = EDIT.pieces[i];
    var pl = edPointToPlan(e);
    edDrag = { i: i, grabAlong: pl ? (pl.along - p.y) : 0, grabAcross: pl ? (pl.across - p.x) : 0, moved: false };
    drawEditor();
    window.addEventListener('pointermove', onEdPointerMove);
    window.addEventListener('pointerup', onEdPointerUp);
  }

  function onEdPointerMove(e) {
    if (!edDrag) return;
    var pl = edPointToPlan(e); if (!pl) return;
    var p = EDIT.pieces[edDrag.i];
    var rawx = pl.across - edDrag.grabAcross;
    var rawy = pl.along - edDrag.grabAlong;
    // Edge-snap first (flush contact / alignment wins over grid quantization).
    var snapped = edEdgeSnap(edDrag.i, rawx, rawy);
    var nx = snapped.x, ny = snapped.y;
    // If an axis didn't catch an edge, fall back to the 0.5" grid on that axis.
    if (Math.abs(nx - rawx) < 1e-6) nx = Math.round(rawx / EDIT.grid) * EDIT.grid;
    if (Math.abs(ny - rawy) < 1e-6) ny = Math.round(rawy / EDIT.grid) * EDIT.grid;
    nx = Math.max(0, Math.min(nx, EDIT.usableW - p.w));
    ny = Math.max(0, Math.min(ny, EDIT.maxLen - p.h));
    p.x = Math.round(nx * 100) / 100; p.y = Math.round(ny * 100) / 100;
    edDrag.moved = true;
    drawEditor();
    edShowOverlapWarning();
  }

  function onEdPointerUp() {
    window.removeEventListener('pointermove', onEdPointerMove);
    window.removeEventListener('pointerup', onEdPointerUp);
    edDrag = null;
    edShowOverlapWarning();
  }

  // Snap the moving piece so it sits FLUSH against neighbors (no gap, no
  // overlap) and aligns to shared edges. We consider, on each axis:
  //   • CONTACT: my far edge → neighbor's near edge, and my near edge →
  //     neighbor's far edge (pieces butt together edge-to-edge);
  //   • ALIGN:   my near edge → neighbor's near edge, my far edge → far edge;
  //   • ORIGIN:  my near edge → 0 (sheet edge).
  // The closest candidate within TOL wins on each axis; TOL is larger than the
  // grid step so a deliberate "almost touching" drag clicks into contact rather
  // than leaving a half-grid gap.
  function edEdgeSnap(i, nx, ny) {
    var TOL = 1.0; // inches; > grid (0.5) so contact beats grid quantization
    var p = EDIT.pieces[i];

    // Across axis (x): candidate positions for p.x.
    var xCand = [ 0 ];                                  // sheet left edge
    // Along axis (y): candidate positions for p.y.
    var yCand = [ 0 ];

    EDIT.pieces.forEach(function (q, j) {
      if (j === i) return;
      // Only snap to a neighbor on a given axis if the pieces actually overlap
      // on the OTHER axis (so they could touch), within a little slack.
      var overX = (p.x < q.x + q.w + TOL) && (p.x + p.w > q.x - TOL);
      var overY = (p.y < q.y + q.h + TOL) && (p.y + p.h > q.y - TOL);

      if (overY) {
        // place my left at q.right (contact), my right at q.left (contact),
        // my left at q.left (align), my right at q.right (align)
        xCand.push(q.x + q.w);          // contact: my left edge butts q's right
        xCand.push(q.x - p.w);          // contact: my right edge butts q's left
        xCand.push(q.x);                // align lefts
        xCand.push(q.x + q.w - p.w);    // align rights
      }
      if (overX) {
        yCand.push(q.y + q.h);          // contact: my top butts q's bottom
        yCand.push(q.y - p.h);          // contact: my bottom butts q's top
        yCand.push(q.y);                // align tops
        yCand.push(q.y + q.h - p.h);    // align bottoms
      }
    });

    nx = edClosest(nx, xCand, TOL);
    ny = edClosest(ny, yCand, TOL);
    return { x: nx, y: ny };
  }

  // Return the candidate closest to v within tol, else v unchanged.
  function edClosest(v, cands, tol) {
    var best = v, bestd = tol + 1e-9;
    for (var k = 0; k < cands.length; k++) {
      var c = cands[k];
      if (c < -1e-6) continue;            // never snap to a negative position
      var d = Math.abs(v - c);
      if (d < bestd) { bestd = d; best = c; }
    }
    return best;
  }

  function rotateSelected() {
    var p = EDIT.pieces[EDIT.sel]; if (!p) return;
    var nw = p.h, nh = p.w;
    if (nw > EDIT.usableW + 1e-6) { edWarn('Can\'t rotate: piece would exceed the ' + fmtIn(EDIT.usableW) + '" usable width.'); return; }
    p.w = nw; p.h = nh; p.rot = !p.rot;
    p.x = Math.max(0, Math.min(p.x, EDIT.usableW - p.w));
    p.y = Math.max(0, Math.min(p.y, EDIT.maxLen - p.h));
    p.x = Math.round(p.x * 100) / 100; p.y = Math.round(p.y * 100) / 100;
    drawEditor();
    edShowOverlapWarning();
  }

  function edOverlaps() {
    var bad = [];
    var P = EDIT.pieces;
    for (var a = 0; a < P.length; a++) for (var b = a + 1; b < P.length; b++) {
      var ox = Math.min(P[a].x + P[a].w, P[b].x + P[b].w) - Math.max(P[a].x, P[b].x);
      var oy = Math.min(P[a].y + P[a].h, P[b].y + P[b].h) - Math.max(P[a].y, P[b].y);
      if (ox > 1e-6 && oy > 1e-6) bad.push([a, b]);
    }
    return bad;
  }

  function edShowOverlapWarning() {
    var bad = edOverlaps();
    if (bad.length) edWarn(bad.length + ' overlapping piece' + (bad.length > 1 ? 's' : '') + '; adjust before saving.');
    else { var w = $('zprep-ed-warn'); if (w) w.textContent = ''; }
  }

  function edWarn(msg) { var w = $('zprep-ed-warn'); if (w) w.textContent = msg; }

  function saveEditor() {
    if (edOverlaps().length) { edWarn('Resolve overlaps before saving.'); return; }
    var oob = EDIT.pieces.some(function (p) {
      return p.x < -1e-6 || p.x + p.w > EDIT.usableW + 1e-6 || p.y < -1e-6 || p.y + p.h > EDIT.maxLen + 1e-6;
    });
    if (oob) { edWarn('Some pieces are out of bounds.'); return; }

    var page = state.plan.pages[EDIT.idx];
    var m = edMetrics();
    page.pieces = EDIT.pieces.map(function (p) { return { x:p.x,y:p.y,w:p.w,h:p.h,label:p.label,kind:p.kind,rot:!!p.rot }; });
    page.piece_count = m.count;
    page.sheet_length = m.len;
    page.linear_feet = Math.round((m.len / 12) * 100) / 100;
    page.edited = true;

    EDIT = null;
    closeModal();
    renderPlan();
  }

  function renderNestingSVG(page, forPrint, opts) {
    opts = opts || {};
    var rollW = page.roll_width_in;
    var sheetLen = page.sheet_length;
    var color = page.color;
    var gm = pageMargin(page); // a stock sheet has no rough edge to keep off
    var pal = paletteFor(color);
    // The roll's width goes up the page and the length that is cut along it, for every roll, on the
    // screen and on paper: long sheets then use the width of the page.
    var pad = forPrint ? 5 : 3.5;
    var drawW = sheetLen, drawH = rollW;
    var svgW = drawW + pad * 2;
    var svgH = drawH + pad * 2;

    var pieces = page.pieces || [];

    // ── UNIFORM LABEL FONT (one size for the whole sheet) ──
    // For each piece, find the largest font (in SVG inch-units) that fits
    // both its width and height (accounting for rotation when tall+narrow),
    // then take the smallest across all pieces so every label fits.
    var CHAR_W = 0.62;          // bold sans-serif advance ratio
    var FONT_MIN = 0.8, FONT_MAX = 6.0;
    var uniformFont = (opts.fontIn != null) ? opts.fontIn : FONT_MAX;
    if (opts.fontIn == null) {
      pieces.forEach(function (p) {
        var pw = p.h, ph = p.w;
        var chars = String(p.label).length || 1;
        var rotate = ph > pw * 1.8;
        var byH, byW;
        if (rotate) { byH = pw * 0.55; byW = (ph * 0.85) / (chars * CHAR_W); }
        else        { byH = ph * 0.55; byW = (pw * 0.85) / (chars * CHAR_W); }
        var fit = Math.min(byH, byW);
        if (fit < uniformFont) uniformFont = fit;
      });
      uniformFont = Math.max(FONT_MIN, Math.min(FONT_MAX, uniformFont));
    }

    // ── Rendered width: standardized scale on print, fill-width on screen ──
    var styleW = 'width:100%';
    if (forPrint && opts.refDim && opts.refPaperIn) {
      // inches of paper per inch of material, fixed for the whole job.
      var ratio = opts.refPaperIn / opts.refDim;
      var paperW = (svgW * ratio);
      styleW = 'width:' + paperW.toFixed(3) + 'in';
    }

    var svg = '<svg viewBox="0 0 ' + svgW + ' ' + svgH + '" xmlns="http://www.w3.org/2000/svg" style="background:' + PAGE_BG + ';' + styleW + ';display:block;" aria-label="Cut plan">';

    // Roll rectangle
    svg += '<rect x="' + pad + '" y="' + pad + '" width="' + drawW + '" height="' + drawH + '" fill="' + pal.stock + '" stroke="' + pal.cutLine + '" stroke-width="0.2"/>';

    // The rough edge, along the far side. None on a stock sheet (gm is 0), and so no label.
    svg += '<rect x="' + pad + '" y="' + (pad + rollW - gm) + '" width="' + drawW + '" height="' + gm + '" fill="' + pal.edge + '"/>';
    if (gm > 0) svg += '<text x="' + (pad + drawW + 0.5) + '" y="' + (pad + rollW - gm/2) + '" font-family="Inter,Helvetica,sans-serif" font-size="1.2" fill="' + PAGE_INK + '" opacity="0.75" dominant-baseline="middle">' + marginLabel(gm) + '</text>';

    // Pieces — all labels at the single uniform font size.
    pieces.forEach(function (p) {
      var px = pad + p.y, py = pad + p.x, pw = p.h, ph = p.w;

      svg += '<rect x="' + px + '" y="' + py + '" width="' + pw + '" height="' + ph + '" fill="' + pal.stock + '" stroke="' + pal.cutLine + '" stroke-width="0.15"/>';

      var label = esc(p.label);
      var cx = px + pw / 2;
      var cy = py + ph / 2;
      var doRotate = ph > pw * 1.8;
      var fs = uniformFont.toFixed(2);

      if (doRotate) {
        svg += '<text x="' + cx + '" y="' + cy + '" font-family="Inter,Helvetica,sans-serif" font-size="' + fs + '" font-weight="900" fill="' + pal.label + '" text-anchor="middle" dominant-baseline="middle" transform="rotate(-90 ' + cx + ' ' + cy + ')">' + label + '</text>';
      } else {
        svg += '<text x="' + cx + '" y="' + cy + '" font-family="Inter,Helvetica,sans-serif" font-size="' + fs + '" font-weight="900" fill="' + pal.label + '" text-anchor="middle" dominant-baseline="middle">' + label + '</text>';
      }
    });

    // Dimension callouts (a roll is cut to this length; a stock sheet simply is this long)
    var dimFont = forPrint ? 1.4 : 1.6;
    var lenLabel = page.stock_sheet ? (fmtIn(sheetLen) + '" long') : ('Cut ' + fmtIn(sheetLen) + '"');
    svg += '<text x="' + (pad - 1.5) + '" y="' + (pad + rollW/2) + '" font-family="Inter,Helvetica,sans-serif" font-size="' + dimFont + '" font-weight="700" fill="' + PAGE_INK + '" text-anchor="middle" transform="rotate(-90 ' + (pad-1.5) + ' ' + (pad+rollW/2) + ')">' + fmtIn(rollW) + '" wide</text>';
    svg += '<text x="' + (pad + sheetLen/2) + '" y="' + (pad - 1.5) + '" font-family="Inter,Helvetica,sans-serif" font-size="' + dimFont + '" font-weight="700" fill="' + PAGE_INK + '" text-anchor="middle">' + lenLabel + '</text>';

    // Cut-here dashed line
    svg += '<line x1="' + (pad + sheetLen) + '" y1="' + pad + '" x2="' + (pad + sheetLen) + '" y2="' + (pad + rollW) + '" stroke="' + PAGE_INK + '" stroke-width="0.3" stroke-dasharray="1.5 0.8"/>';

    svg += '</svg>';
    return svg;
  }

  function openModal(contentHtml) { $('zprep-w-modal-content').innerHTML = contentHtml; show($('zprep-w-modal'), 'flex'); }
  function closeModal() { EDIT = null; hide($('zprep-w-modal')); }

  /* ── FINISHED ──
   * The bench work of this job is done. Its note goes to the CRM lead; a job without a lead is recorded here alone. The list
   * is then read again, quietly, and the job has left it. */
  function syncLabel() { return state.leadId ? '✓ Finished · Send to CRM' : '✓ Finished'; }
  function syncCRM() {
    var btn = $('zprep-w-sync'), out = $('zprep-w-sync-result');
    if (!state.leadId && !sourceJob()) { out.innerHTML = '<span class="zprep-w-err-text">No CRM lead linked.</span>'; show(out); return; }
    var body = buildSyncNoteBody(), mine = turn, lead = state.leadId, who = names().first || jobRef();
    btn.disabled = true; btn.textContent = lead ? 'Posting note…' : 'Saving…';
    var after = function (html, trouble) {
      btn.disabled = false; btn.textContent = syncLabel();
      if (mine === turn) { out.innerHTML = html; show(out); inSight(out); return; }
      if (trouble) noteOpen('Not finished: ' + who + '. ' + trouble);   // another job is on the screen by now: said, but not about that one
    };
    post('zprep_sync_crm', withCard({ lead_id: lead || 0, body: body, reserved_leftover_ids: state.reservedLeftoverIds || [], source_job: sourceJob() })).then(function (res) {
      var d = (res && res.data) || {};
      if ((res && res.success) || d.cut) loadApprovedToCut({ quiet: true });
      if (!res || !res.success) { var why = d.message || 'Sync failed.'; after('<span class="zprep-w-err-text">' + esc(why) + '</span>', why); return; }
      // Note always posted here (a failed note comes back as res.success=false).
      var okMsg = d.here ? '✓ Recorded as cut.' : '✓ Note posted to CRM lead #' + esc(lead) + '.';
      var html, warn = '';
      if (d.here) {
        html = '<span class="zprep-w-ok-text">' + okMsg + '</span>';
      } else if (d.advance_ok && d.new_stage) {
        // Stage moved (or was already past the cut stage) — all good.
        html = '<span class="zprep-w-ok-text">' + okMsg + ' Pipeline → "' + esc(d.new_stage) + '".</span>';
      } else if (d.advance_status === 'at_last_stage') {
        // Benign: no stage after the current one. Note the fact, no alarm.
        html = '<span class="zprep-w-ok-text">' + okMsg + ' (Already at the final pipeline stage.)</span>';
      } else {
        // The stage genuinely did NOT move — make it unmissable so the
        // cutter knows to advance the lead by hand instead of assuming it moved.
        warn = 'The note is on the lead, but its pipeline stage did not advance. Please move it forward in the CRM.';
        html = '<span class="zprep-w-ok-text">' + okMsg + '</span>'
             + '<div class="zprep-w-warn-text zprep-w-sync-warn">⚠ The pipeline stage did <strong>not</strong> advance automatically. Please move this lead forward in CRM.</div>';
      }
      if (mine === turn) state.reservedLeftoverIds = [];
      after(html, warn);
    }).catch(function (err) { after('<span class="zprep-w-err-text">Network error: ' + esc(err) + '</span>', 'Network error.'); });
  }

  function buildSyncNoteBody() {
    var p = state.plan; if (!p) return ''; var c = state.customer || {};
    var C = zprepWidgetData.contract || {};
    var lines = [C.cutComplete || '=== Cut Plan Complete ==='];
    if (c.name) lines.push('Customer: ' + c.name);
    if (c.address) lines.push('Address: ' + c.address);
    if (c.estimate_number) lines.push('Estimate #: ' + c.estimate_number);
    else if (c.invoice_number) lines.push('Invoice #: ' + c.invoice_number);
    lines.push('Cut by: ' + (zprepWidgetData.user && zprepWidgetData.user.name || 'Unknown'));
    var il = installLine();
    if (il) lines.push('Install: ' + il);
    lines.push('Date cut: ' + new Date().toLocaleDateString());
    lines.push('', '── Pieces Cut ──');
    var notCutList = [];
    (p.deliverables || []).forEach(function(d){
      var entry = '• ' + d.qty + ' × ' + d.label + deliverableSizes(d);
      if (d.not_cut) { notCutList.push(entry); } else { lines.push(entry); }
    });
    if (notCutList.length) {
      lines.push('', '── Goes with the order, not cut here ──');
      notCutList.forEach(function(e){ lines.push(e); });
    }
    lines.push('', '── Material Used ──');
    var totalSqFt = calcTotalSqFt(p);
    (p.material_cost && p.material_cost.rolls || []).forEach(function(r){ lines.push(r.label + ': ' + (r.sheets ? r.feet : materialFeet(p, r)) + ' ft'); });
    lines.push('Total: ' + totalSqFt + ' sq ft');
    lines.push('', (C.signature || 'Prep') + ' v' + zprepWidgetData.version);
    return lines.join('\n');
  }

  /* ── PRINT ──
   * The cut sheets as a page of their own. Every sheet is drawn at one scale, so that the same width
   * looks the same on every page and two sheets can be compared at a glance. A long pull is printed
   * shortened to the page: it has its tape marks. */
  // Told to the server, which lets a paid job whose sheets are printed leave the list. Printing never waits for it, nor fails by it.
  function recordPrint() {
    if (state.remake || inPrivacyView() || (!state.leadId && !sourceJob())) return;
    post('zprep_mark_printed', withCard({ lead_id: state.leadId || 0, source_job: sourceJob() })).catch(function () {});
  }
  function doPrint() {
    if (!state.plan || !state.plan.pages) return;
    recordPrint();
    var pages = state.plan.pages;
    var c = state.customer || {};

    // One scale for the job: the largest at which every sheet fits the space a page leaves for it (paper on
    // its side: ten inches across, and the height its cut list and signature line leave a drawing).
    var sheets = pages.filter(function (pg) { return !pg.compressed; });
    var refPaperIn = 10.0, paperHighIn = drawingHighIn(sheets.length ? sheets : pages, ((state.plan && state.plan.deliverables) || []).filter(function (d) { return d.not_cut; })), pad = 5;
    var refDim = 0;
    (sheets.length ? sheets : pages).forEach(function (pg) {
      refDim = Math.max(refDim, pg.sheet_length + pad * 2, (pg.roll_width_in + pad * 2) * refPaperIn / paperHighIn);
    });

    // ── Single uniform label font across ALL sheets ──
    var globalFont = computeGlobalFont(pages);

    var html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Cut Sheets · ' + esc(names().first || 'Prep') + '</title><style>';
    html += buildPrintCSS(paperHighIn);
    html += '</style></head><body>';

    // What comes ready made is on no sheet. The last page lists it, so that the paper says it goes
    // with the order and is not cut here.
    var planDeliv = (state.plan && state.plan.deliverables) || [];
    var notCutDeliv = planDeliv.filter(function(d){ return d.not_cut; });
    var bring = (readyMade(state.plan) || { bring: [] }).bring, who = names(), refWords = jobRef();

    pages.forEach(function (page, idx) {
      var svg = renderNestingSVG(page, true, { refDim: refDim, refPaperIn: refPaperIn, fontIn: globalFont });
      var sqft = calcPageSqFt(page);
      var delHtml = (page.deliverables || []).map(function(d){ return '<label class="zprep-pc-del"><input type="checkbox"> ' + esc(d.qty) + ' × ' + esc(d.label) + (d.dims ? ' [' + esc(d.dims) + asCut(d) + ']' : '') + '</label>'; }).join('');

      var premadeHtml = '';
      if (idx === pages.length - 1 && notCutDeliv.length) {
        premadeHtml = '<div class="zprep-print-premade"><strong>GOES WITH THE ORDER, NOT CUT HERE:</strong>' +
          notCutDeliv.map(function(d){
            return '<label class="zprep-pc-del"><input type="checkbox"> ' + esc(d.qty) + ' × ' + esc(d.label) + esc(deliverableSizes(d)) + '</label>';
          }).join('') +
          '<div class="zprep-print-premade-note">Bought ready-made.' + (bring.length ? ' Bring too: ' + esc(bring.join(', ')) + '.' : '') + '</div></div>';
      }

      // The install date, in the server's words; no line when there is none.
      var installRow = installLine() ? ('<div><strong>Install:</strong> ' + esc(installLine()) + '</div>') : '';
      html += '<div class="zprep-print-page">' +
        '<div class="zprep-print-header"><h1>' + esc(zprepWidgetData.letterhead || '') + ' · CUT SHEET</h1></div>' +
        '<div class="zprep-print-job"><div><strong>' + (isShopJob() ? 'Job:' : 'Customer:') + '</strong> ' + esc(who.first) + (who.lead ? ' (on the CRM lead: ' + esc(who.lead) + ')' : '') + '</div><div><strong>' + (isShopJob() || !c.estimate_number ? 'Ref:' : 'Est #:') + '</strong> ' + esc(isShopJob() || !c.estimate_number ? (refWords || '–') : c.estimate_number) + '</div><div><strong>Address:</strong> ' + esc(c.address||'') + '</div><div><strong>Salesperson:</strong> ' + esc(c.salesperson||'') + '</div><div><strong>Phone:</strong> ' + esc(c.phone||'') + '</div>' + installRow + '<div><strong>Printed:</strong> ' + new Date().toLocaleDateString() + '</div></div>' +
        '<div class="zprep-print-roll"><strong>' + esc(pageStockLabel(page)) + '</strong> · Sheet ' + (idx+1) + ' of ' + pages.length + (page.stock_sheet ? (' · one sheet (' + sqft + ' sq ft)') : (' · Cut ' + fmtIn(page.sheet_length) + '" (' + page.linear_feet.toFixed(1) + ' ft · ' + sqft + ' sq ft)')) + '</div>' +
        '<div class="zprep-print-svg">' + svg + '</div>' +
        '<div class="zprep-print-checklist"><strong>CUT LIST:</strong>' + delHtml + '</div>' +
        (window.ZPREPSections ? window.ZPREPSections.pageExtra(page) : '') +
        premadeHtml +
        '<div class="zprep-print-cost">Material: ' + (page.stock_sheet ? ('one ' + esc(fmtIn(page.stock_sheet.w)) + '" x ' + esc(fmtIn(page.stock_sheet.l)) + '" sheet, ' + esc(page.color)) : (page.linear_feet.toFixed(1) + ' ft of ' + page.roll_width_in + '" ' + esc(page.color))) + ', ' + sqft + ' sq ft</div>' +
        '<div class="zprep-print-signoff"><div>Cut by: <span class="zprep-sig-line"></span></div><div>Date cut: <span class="zprep-sig-line"></span></div></div>' +
        '<div class="zprep-print-footer">v' + zprepWidgetData.version + ' · ' + esc((zprepWidgetData.contract && zprepWidgetData.contract.signature) || 'Prep') + '</div></div>';
    });

    // Nothing prints by itself: inside an app's own browser window.print() can do nothing and say
    // nothing. The sheets are shown full screen with three buttons, two of which always work.
    html += '</body></html>';

    showPrintOverlay(html, c);
  }

  // The sheets full screen, with Print, Open in a new tab and Download.
  function showPrintOverlay(html, c) {
    var prior = document.getElementById('zprep-print-overlay');
    if (prior && prior.parentNode) prior.parentNode.removeChild(prior);

    var fname = 'cut-sheets-' + ((c && c.name) || 'prep').replace(/\s+/g, '-').toLowerCase() + '.html';

    var overlay = document.createElement('div');
    overlay.id = 'zprep-print-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;z-index:2147483600;background:rgba(15,23,42,0.94);display:flex;flex-direction:column;';

    var bar = document.createElement('div');
    bar.style.cssText = 'flex:0 0 auto;display:flex;gap:8px;align-items:center;padding:10px 12px;background:#0f172a;border-bottom:1px solid #334155;flex-wrap:wrap;';
    bar.innerHTML =
      '<strong style="color:#e2e8f0;font:600 14px Inter,system-ui,sans-serif;margin-right:auto;">Cut Sheets · ' + esc((c && c.name) || 'Prep') + '</strong>' +
      '<button id="zprep-po-print"  style="font:600 13px Inter,system-ui,sans-serif;padding:9px 14px;border-radius:8px;border:0;background:var(--sys-brand,#5150D6);color:var(--sys-text-brand,#fff);cursor:pointer;">🖨 Print</button>' +
      '<button id="zprep-po-open"   style="font:600 13px Inter,system-ui,sans-serif;padding:9px 14px;border-radius:8px;border:1px solid #475569;background:#1e293b;color:#e2e8f0;cursor:pointer;">Open in new tab</button>' +
      '<button id="zprep-po-save"   style="font:600 13px Inter,system-ui,sans-serif;padding:9px 14px;border-radius:8px;border:1px solid #475569;background:#1e293b;color:#e2e8f0;cursor:pointer;">Download</button>' +
      '<button id="zprep-po-close"  style="font:600 13px Inter,system-ui,sans-serif;padding:9px 14px;border-radius:8px;border:1px solid #475569;background:#1e293b;color:#e2e8f0;cursor:pointer;">Close</button>';
    overlay.appendChild(bar);

    var hint = document.createElement('div');
    hint.style.cssText = 'flex:0 0 auto;color:#94a3b8;font:400 12px Inter,system-ui,sans-serif;padding:6px 12px;background:#0f172a;border-bottom:1px solid #1e293b;';
    hint.textContent = 'If Print does nothing on this device, tap “Open in new tab” and use your browser/OS print or share (AirPrint).';
    overlay.appendChild(hint);

    var frame = document.createElement('iframe');
    frame.id = 'zprep-print-frame';
    frame.title = 'Cut sheets preview';
    frame.style.cssText = 'flex:1 1 auto;width:100%;border:0;background:#fff;';
    overlay.appendChild(frame);

    document.body.appendChild(overlay);

    // Load the print HTML into the visible iframe.
    var loaded = false;
    try {
      if ('srcdoc' in frame) { frame.srcdoc = html; }
      else { var d = frame.contentWindow.document; d.open(); d.write(html); d.close(); }
      loaded = true;
    } catch (e) { loaded = false; }

    // Keep a blob URL around for Open / Save (and as a fallback if srcdoc failed).
    var blobUrl = null;
    try { blobUrl = URL.createObjectURL(new Blob([html], { type: 'text/html' })); } catch (e) {}
    if (!loaded && blobUrl) { frame.src = blobUrl; }

    var cleanup = function () {
      if (blobUrl) { try { URL.revokeObjectURL(blobUrl); } catch (e) {} }
      if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
      document.removeEventListener('keydown', onKey);
    };
    var onKey = function (e) { if (e.key === 'Escape') cleanup(); };
    document.addEventListener('keydown', onKey);

    document.getElementById('zprep-po-close').addEventListener('click', cleanup);

    document.getElementById('zprep-po-print').addEventListener('click', function () {
      // The frame, then this window, then a tab of its own: whichever can print here.
      var tried = false;
      try { if (frame.contentWindow && typeof frame.contentWindow.print === 'function') { frame.contentWindow.focus(); frame.contentWindow.print(); tried = true; } } catch (e) {}
      if (!tried) { try { if (typeof window.print === 'function') { window.print(); tried = true; } } catch (e) {} }
      if (!tried && blobUrl) { try { window.open(blobUrl, '_blank'); } catch (e) {} }
    });

    document.getElementById('zprep-po-open').addEventListener('click', function () {
      if (!blobUrl) { try { blobUrl = URL.createObjectURL(new Blob([html], { type: 'text/html' })); } catch (e) {} }
      var w = null;
      try { w = window.open(blobUrl || 'about:blank', '_blank'); } catch (e) {}
      if (!w && blobUrl) {
        // Popup blocked: navigate via a transient anchor (OS often intercepts).
        var a = document.createElement('a'); a.href = blobUrl; a.target = '_blank'; a.rel = 'noopener';
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
      } else if (w && !blobUrl) {
        try { w.document.open(); w.document.write(html); w.document.close(); } catch (e) {}
      }
    });

    document.getElementById('zprep-po-save').addEventListener('click', function () {
      try {
        if (!blobUrl) blobUrl = URL.createObjectURL(new Blob([html], { type: 'text/html' }));
        var a = document.createElement('a'); a.href = blobUrl; a.download = fname;
        document.body.appendChild(a); a.click(); document.body.removeChild(a);
      } catch (e) {}
    });
  }

  // How high a drawing can be, in inches, so that each sheet and its signature line stay on one page: the paper, less what
  // is printed around the drawing, less the longest cut list (two columns of about 55 letters). `ready` is listed on the last page.
  function drawingHighIn(pages, ready) {
    function rows(list, words) {
      var n = 0;
      for (var i = 0; i < list.length; i += 2) n += Math.max.apply(null, list.slice(i, i + 2).map(function (d) { return Math.ceil(words(d).length / 55); }));
      return n * 0.31;
    }
    var most = 0;
    pages.forEach(function (pg, i) {
      var h = rows(pg.deliverables || [], function (d) { return d.qty + ' × ' + d.label + ' [' + (d.dims || '') + ']' + asCut(d); });
      if (i === pages.length - 1 && ready && ready.length) h += 0.85 + rows(ready, function (d) { return d.qty + ' × ' + d.label + deliverableSizes(d); });
      most = Math.max(most, h);
    });
    var paper = (zprepWidgetData.settings || {}).paper === 'A4' ? 7.67 : 7.9;
    return Math.max(2.4, Math.min(4.5, Math.round((paper - 4 - most) * 100) / 100));
  }

  function buildPrintCSS(highIn) {
    return 'body{margin:0;padding:0;font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#fff;color:#000;}' +
      '.zprep-print-page{padding:.2in .35in;max-width:10.3in;margin:0 auto;page-break-after:always;break-after:page;}' +
      '.zprep-print-page:last-child{page-break-after:avoid;break-after:avoid;}' +
      '.zprep-print-header{border-bottom:3px solid #000;padding-bottom:.08in;margin-bottom:.12in;}' +
      '.zprep-print-header h1{font-size:14pt;font-weight:900;text-transform:uppercase;letter-spacing:.06em;margin:0;}' +
      '.zprep-print-job{display:grid;grid-template-columns:1fr 1fr;gap:2pt 16pt;font-size:10pt;margin-bottom:.1in;line-height:1.5;}' +
      '.zprep-print-roll{font-size:12pt;padding:6pt 10pt;background:#eee;border:2px solid #000;border-radius:4pt;margin-bottom:.12in;}' +
      // A drawing's width is set on it (one scale for the job); its height never takes it off the page.
      '.zprep-print-svg{background:#c8c8c8;padding:.08in;margin-bottom:.1in;border-radius:2pt;text-align:center;}' +
      '.zprep-print-svg svg{height:auto!important;display:inline-block;max-width:100%;max-height:' + (highIn || 4.5) + 'in;}' +
      '.zprep-print-checklist,.zprep-print-premade{display:grid;grid-template-columns:1fr 1fr;column-gap:.2in;}' +
      '.zprep-print-checklist strong,.zprep-print-premade strong,.zprep-print-premade-note{grid-column:1/-1;}' +
      '.zprep-print-checklist{font-size:11pt;line-height:2;margin-bottom:.1in;}' +
      '.zprep-pc-del{display:block;cursor:default;}' +
      '.zprep-pc-del input[type="checkbox"]{transform:scale(1.6);margin-right:.1in;vertical-align:middle;}' +
      '.zprep-print-cost{font-size:10pt;padding:4pt 0;border-top:1px solid #999;margin-bottom:.15in;}' +
      '.zprep-print-premade{font-size:11pt;line-height:2;margin:.05in 0 .12in;padding:.08in;border:1px dashed #555;border-radius:4pt;}' +
      '.zprep-print-premade-note{font-size:9pt;font-style:italic;color:#555;line-height:1.3;margin-top:4pt;}' +
      '.zprep-print-signoff{display:flex;gap:.5in;font-size:10pt;margin-top:.2in;border-top:2px solid #000;padding-top:.08in;}' +
      '.zprep-sig-line{display:inline-block;width:2in;border-bottom:1px solid #999;margin-left:4pt;}' +
      '.zprep-print-footer{font-size:8pt;color:#888;text-align:right;margin-top:.1in;}' +
      '@page{margin:.3in;size:' + ((zprepWidgetData.settings || {}).paper === 'A4' ? 'A4' : 'letter') + ' landscape;}';
  }

  // A kind's name: the one the server sent (the catalog's, or Prep's own list), else the word itself, written out.
  function kindLabel(t) {
    if (!t) return 'Piece';
    var m = zprepWidgetData.kindLabels || {};
    if (m[t]) return m[t];
    return String(t).replace(/[_-]+/g, ' ').replace(/\b\w/g, function (ch) { return ch.toUpperCase(); });
  }

  function resetAll() {
    // Sizes that were typed and not saved are not thrown away by one press.
    if (window.ZPREPSizes && window.ZPREPSizes.typing()) {
      askBar('The sizes you typed for this job are not saved.', 'Throw them away', 'Keep typing', function () { window.ZPREPSizes.close(); resetAll(); });
      return;
    }
    nextTurn();
    newJob();
    // The list of jobs stays on the screen through a reset, so what it was drawn from is kept with it.
    state = { source:null, match:null, customer:null, leadId:null, cachedNotes:null, parsed:null, measurements:[], plan:null, useLeftovers:false, reservedLeftoverIds:[], pendingLeads:[], batchLeadIds:[], approvedJobs: state.approvedJobs || [], appliedAdjustments:false, debug:false, install:null, installByKey: state.installByKey || {}, remake:null, cardRef:'', cardInvoice:false, billName:'', tapped:'', billSaid:'', cutColor:null, typed:null, typedUnused:null, canType:false, bring:null, listAll: !!state.listAll, listRead: !!state.listRead };
    if ($('zprep-w-search')) $('zprep-w-search').value = ''; setErr('zprep-w-lookup-error', ''); showView('zprep-w-lookup');
  }

  function backFromPlan() {
    // An internal order has no measurements screen (its rows are the order's own): back is the list.
    showView(isShopJob() && state.remake.kind === 'internal' ? 'zprep-w-lookup' : 'zprep-w-match');
  }

  /* ── A JOB ANOTHER APP ASKS FOR ──
   * "Start in Prep" on a person's next steps opens Prep with { lead_id, estimate_number }. Once the list is here, the job's
   * card is opened as a tap would open it; a job that is not in the list is looked up as a person would. It opens nothing a
   * person could not open by hand: every request keeps its own checks. A job that is open here is never swapped without a
   * question. */
  var pendingOpen = null, pendingTries = 0, pendingTimer = null;
  function wantOpen(opts) {
    opts = opts || {};
    var lead = parseInt(opts.lead_id, 10) || 0;
    var est = String(opts.estimate_number || '').replace(/[^A-Za-z0-9#\/\-]/g, '').slice(0, 64);
    if (!/\d/.test(est)) est = '';
    if (!lead && !est) return false;
    pendingOpen = { lead: lead, est: est };
    tryOpenPending();
    return true;
  }
  function tryOpenPending() {
    if (!pendingOpen || !initialized || !state.listRead) return;
    if (busyCard) {   // a tapped card is still opening: this one waits for it, for ten seconds
      if (pendingTimer) return;
      if (++pendingTries <= 40) pendingTimer = setTimeout(function () { pendingTimer = null; tryOpenPending(); }, 250);
      else { pendingOpen = null; pendingTries = 0; noteOpen('Prep is still opening the last job. Try again in a moment.'); }
      return;
    }
    pendingTries = 0;
    var want = pendingOpen; pendingOpen = null;
    if (jobOpenHere()) {
      if (sameJobOpen(want)) return;
      var what = want.est ? 'Est #' + want.est : 'lead #' + want.lead;
      askBar('You asked to open ' + what + '. The job that is open stays until you choose.', 'Start over on ' + what, 'Keep this job', function () {
        if (window.ZPREPSizes) window.ZPREPSizes.close();
        closeModal(); resetAll();
        pendingOpen = want; tryOpenPending();
      });
      return;
    }
    var jobs = (state.approvedJobs || []).filter(function (j) { return !isShopCard(j); });
    var hit = jobs.filter(function (j) { return want.lead && Number(j.lead_id) === want.lead; })[0] ||
      jobs.filter(function (j) { return want.est && String((j.billing_source === 'invoice' ? j.estimate_behind : j.estimate_number) || '') === want.est; })[0];
    if (hit) { openCard(hit, null); return; }
    // Somebody who works only the jobs given to them opens only those: they could not reach another by a tap either.
    if (zprepWidgetData.queueMode === 'assignee') { noteOpen('That job is not on your list. Your list shows the jobs assigned to you.'); return; }
    if (want.est) { var box = $('zprep-w-search'); if (box) box.value = want.est; lookUp(want.est); return; }
    planFromLead({ lead_id: want.lead, customer: '', estimate_number: '' });
  }
  // Is a job open here, or something typed that a swap would lose?
  function jobOpenHere() {
    var lk = $('zprep-w-lookup'), md = $('zprep-w-modal'), sec = document.getElementById('zprep-sec-panel');
    return !!(lk && lk.style.display === 'none') || !!(md && md.style.display !== 'none') || !!(sec && !sec.hidden) || !!(window.ZPREPSizes && window.ZPREPSizes.typing());
  }
  function sameJobOpen(want) {
    var c = state.customer || {};
    return !!((want.lead && Number(state.leadId) === want.lead) || (want.est && !isShopJob() && String(c.estimate_number || '') === want.est));
  }
  // One line at the top of the page, and a question there with two answers. No browser dialog is used.
  function noteOpen(text) {
    var root = $('zprep-widget'), old = $('zprep-w-open-ask');
    if (old) old.parentNode.removeChild(old);
    if (!root || !text) return null;
    var bar = document.createElement('div'), says = document.createElement('span'), x = document.createElement('button');
    bar.id = 'zprep-w-open-ask'; bar.className = 'zprep-w-open-ask'; bar.setAttribute('role', 'status');
    says.textContent = text; bar.appendChild(says);
    x.type = 'button'; x.className = 'zprep-w-btn zprep-w-btn-ghost'; x.textContent = 'OK';
    x.addEventListener('click', function () { noteOpen(''); });
    bar.appendChild(x);
    root.insertBefore(bar, root.firstChild);
    return bar;
  }
  function askBar(text, go, keep, run) {
    var bar = noteOpen(text); if (!bar) return;
    bar.lastChild.textContent = keep;
    var b = document.createElement('button');
    b.type = 'button'; b.className = 'zprep-w-btn zprep-w-btn-primary'; b.textContent = go;
    b.addEventListener('click', function () { noteOpen(''); run(); });
    bar.insertBefore(b, bar.lastChild);
    inSight(bar);
  }

  function init() {
    if (initialized) return; var root = $('zprep-widget'); if (!root) return; initialized = true;
    // Debug mode can be pre-enabled with ?zprep_debug=1 (handy for field reports).
    try { if (/[?&]zprep_debug=1\b/.test(window.location.search)) state.debug = true; } catch (e) {}
    var dchk = $('zprep-w-debug-check');
    if (dchk) {
      dchk.checked = !!state.debug;
      dchk.addEventListener('change', function (e) {
        state.debug = e.target.checked;
        // The review's own Debug lines (who read the notes, why a line was held) follow the box at once.
        if (state.measurements && state.measurements.length && document.querySelector('#zprep-w-measurements .zprep-w-m-row')) renderMeasurementsEditor();
        // If a plan is already computed, recompute so the engine returns the
        // trace (and to refresh it); otherwise it'll be included on next Compute.
        if (isShopJob() && state.remake.kind === 'internal' && state.plan) planInternal(state.remake);
        else if (state.plan && state.measurements && state.measurements.length) computeCuts();
        else { var p = $('zprep-w-debug-panel'); if (p && !state.debug) p.remove(); }
      });
    }
    var atcReload = $('zprep-w-atc-reload');
    if (atcReload) atcReload.addEventListener('click', function () { loadApprovedToCut({ fresh: true }); });
    (window.zdzWhenShown || function (el, fn) { fn(); })(root, function () { loadApprovedToCut(); });
    var lookupBtn = $('zprep-w-lookup-btn');   // absent for a person who works only assigned jobs
    if (lookupBtn) lookupBtn.addEventListener('click', doLookup);
    var searchBox = $('zprep-w-search');
    if (searchBox) searchBox.addEventListener('keydown', function(e){ if (e.key==='Enter') doLookup(); });
    if (searchBox) searchBox.addEventListener('input', function(){ state.tapped = ''; });   // what is typed is no card's
    var rmBtn = $('zprep-w-remakes-btn');
    if (rmBtn) rmBtn.addEventListener('click', openRemakes);
    ['zprep-w-internal-btn', 'zprep-w-shop-btn'].forEach(function (id) {   // a manager's button, or the one of somebody who may send an order
      var b = $(id); if (b) b.addEventListener('click', openInternal);
    });
    $('zprep-w-refresh-notes').addEventListener('click', function () {
      if (window.ZPREPSizes && window.ZPREPSizes.typing()) { askBar('The sizes you typed for this job are not saved.', 'Throw them away', 'Keep typing', startParse); return; }
      startParse();
    });
    $('zprep-w-compute').addEventListener('click', computeCuts);
    $('zprep-w-reset').addEventListener('click', resetAll);
    $('zprep-w-sync').addEventListener('click', syncCRM);
    $('zprep-w-back-to-match').addEventListener('click', backFromPlan);
    var rollSel = $('zprep-w-roll-select'), colorSel = $('zprep-w-color-select');
    if (rollSel) rollSel.addEventListener('change', rollPicked);
    if (colorSel) colorSel.addEventListener('change', colorPicked);
    if ($('zprep-w-grade-select')) $('zprep-w-grade-select').addEventListener('change', colorPicked);
    $('zprep-w-modal-close').addEventListener('click', closeModal);
    $('zprep-w-modal').addEventListener('click', function(e){ if (e.target===$('zprep-w-modal')||e.target.classList.contains('zprep-w-modal-bg')) closeModal(); });
    document.addEventListener('keydown', function(e){ if (e.key==='Escape' && $('zprep-w-modal').style.display!=='none') closeModal(); });
    var printBtn = $('zprep-w-print'); if (printBtn) printBtn.addEventListener('click', doPrint);

    // Workspace toggle buttons
    var wsToggle = $('zprep-w-workspace-toggle');
    if (wsToggle) {
      wsToggle.querySelectorAll('.zprep-w-toggle-btn').forEach(function (btn) {
        btn.addEventListener('click', function () {
          wsToggle.querySelectorAll('.zprep-w-toggle-btn').forEach(function (b) { b.classList.remove('active'); });
          btn.classList.add('active');
        });
      });
    }
  }

  window.zprepOpenJob = wantOpen;
  document.addEventListener('zdz_app_launch', function (e) {
    var d = (e && e.detail) || {};
    if (d.appId === 'prep') wantOpen(d.options);
  });

  if ($('zprep-widget')) { init(); } else {
    document.addEventListener('zdz_widgets_rendered', init, { once: true });
    document.addEventListener('DOMContentLoaded', function(){ setTimeout(function(){ if ($('zprep-widget')) init(); }, 500); });
  }
})();
