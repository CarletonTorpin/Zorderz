/**
 * Zorderz Receipts: the dashboard widget.
 *
 *   1. Find the job: a customer's name, an invoice's number, a phone number, or
 *      an email address (zrcpt_smart_lookup). Without one, an invoice can be
 *      uploaded as a file.
 *   2. Its photos: upload them (they go into the shared library too, with the
 *      customer's name) and tick that they are the right ones; or use sets of
 *      photos taken in the app (zrcpt_match_media, ZRCPT_Media): the person's
 *      own, and for the owner and administrators the whole team's. Sets, and the
 *      photos of a set, can be put in order, and photos left out.
 *   3. The date of the work, filled in from the photos.
 *   4. Generate (zrcpt_generate), then Review & Approve, then Send, from History.
 *
 * An account in Privacy View (zrcptWidgetData.pv) makes TEST receipts only, and
 *   its administrator (.pvAdmin) sees them below the real ones in History:
 *   test-receipts.js draws both, and this file hands it what it needs. Review &
 *   Approve is this one for the account too, with its own requests (act()) and
 *   the server's hash of the stored page.
 *
 * Globals (wp_localize_script):
 *   zrcptWidgetData.ajaxurl, .nonce, .dashboardUrl, .version
 *   zrcptWidgetData.hasLookup  the lookup is there
 *   zrcptWidgetData.hasMedia   the shared photo library is there
 *   zrcptWidgetData.canRead    an uploaded invoice can be read (the Ai is set up)
 *   zrcptWidgetData.words      the words this file and test-receipts.js show
 */
(function () {
  'use strict';

  /* ==================================================================
   * STATE
   * ================================================================== */

  var initialized = false;

  /** An account in Privacy View: TEST receipts only, through its own requests. */
  var PV = !!(window.zrcptWidgetData && zrcptWidgetData.pv);
  /** That account's administrator: History also lists its test receipts. */
  var PV_ADMIN = !PV && !!(window.zrcptWidgetData && zrcptWidgetData.pvAdmin);
  /** The words PHP sends (translated there). */
  var WORDS = (window.zrcptWidgetData && zrcptWidgetData.words) || {};
  /** test-receipts.js, on the pages that have it. */
  function tests() { return window.ZRCPTTests || null; }
  /** The request for one step of Review & Approve: the account's own, or the real one. */
  function act(name) {
    if (!PV) return name;
    return ({ zrcpt_receipt_detail: 'zrcpt_pv_detail', zrcpt_approve_receipt: 'zrcpt_pv_approve', zrcpt_send_receipt: 'zrcpt_pv_send' })[name] || '';
  }

  /** The photos uploaded here: [{url, id, thumb, el}] */
  var photoData = [];

  /** Number of photos currently uploading */
  var uploading = 0;

  /** Invoice file reference (null when using lookup) */
  var invoiceFile = null;

  /** The invoice picked from the lookup, or null. When several are combined, the
   *  first one: the customer is its customer. */
  var selectedLookup = null;

  /** All the invoices this receipt is for, as the lookup gave them. */
  var selectedInvoices = [];

  /** The CRM's notes about the work. */
  var lookupInstallNotes = null;

  /* Photo-set (library) state */

  /** The photo sets to choose from, for the selected job. */
  var mediaSessions = [];

  /** They are the whole team's (the server says so), not only this person's. */
  var teamPhotos = false;

  /** Counted up with every lookup, and with every job whose photos are asked for: an
   *  answer that comes after the next question is dropped, or it would show one
   *  customer's invoices or photos under another's name. */
  var lookupTurn = 0;
  var photoTurn = 0;

  /** The set that is open, with all its photos. One at a time. */
  var selectedSessionId = null;

  /** The ids of the sets that go on the receipt, in its order: their photos follow
   *  each other. A new one goes last, and each can be moved. A set whose photos are
   *  all on another receipt cannot be one. */
  var includedSetIds = [];

  /** Photos of the sets that were left out: media_id -> true. Empty again with
   *  every new lookup. */
  var photoExcluded = {};

  /** An invoice file is used instead of a lookup. */
  var manualMode = false;

  /** Was the date filled in from the photos (and not typed)? */
  var dateAutoFilled = false;

  /** "These are the photos I want" is ticked for the uploaded photos: Generate
   *  waits for it. Off again when a photo is added or taken away. */
  var uploadConfirmed = false;

  /** The order of each set's photos: set id -> [media_id, ...], as they were
   *  dragged. The receipt shows them in this order. */
  var photoOrder = {};

  /** One of the invoices has a receipt already: this makes it again, at the same
   *  link, and it needs a new approval. The buttons say so. */
  var redoMode = false;

  /** The full-screen photo viewer. */
  var lightbox = { open: false, sessionId: null, index: 0 };

  /** With a set chosen the others are folded behind "Change photo set"; true
   *  while the person has unfolded them. */
  var setPickerExpanded = false;

  /* ==================================================================
   * HELPERS
   * ================================================================== */

  function $(id) { return document.getElementById(id); }

  function esc(s) {
    var d = document.createElement('div');
    d.textContent = s || '';
    return d.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  /** One of the words PHP sent, with its {names} filled in. Plain text. */
  function word(key, vars) {
    var t = String(WORDS[key] || '');
    Object.keys(vars || {}).forEach(function (k) { t = t.split('{' + k + '}').join(String(vars[k])); });
    return t;
  }

  /** Which customer an invoice is of: the billing system's id, or the name when it gave none. */
  function customerOf(m) {
    var id = String((m && m.customer_id) || '');
    return id !== '' && id !== '0' ? 'id:' + id : 'name:' + String((m && m.customer_name) || '').trim().toLowerCase();
  }

  /** A sum in the business's money, as the page kit writes it; the bare figure without the kit. */
  function money(v) {
    var ui = (window.ZDZ || {}).ui;
    return ui && typeof ui.money === 'function' ? ui.money(v) : String(v);
  }

  function hide(el) { if (el) el.style.display = 'none'; }

  // Copy text to the clipboard with a graceful fallback, and flash the button.
  function copyTextToClipboard(text, btn) {
    function flash(ok) {
      if (!btn) return;
      var label = btn.querySelector('.zrcpt-w-item-copy-label');
      var prev = label ? label.textContent : '';
      if (label) label.textContent = ok ? 'Copied!' : 'Press \u2318C';
      btn.classList.add(ok ? 'zrcpt-w-item-copy-ok' : 'zrcpt-w-item-copy-warn');
      setTimeout(function () {
        if (label) label.textContent = prev || 'Copy';
        btn.classList.remove('zrcpt-w-item-copy-ok', 'zrcpt-w-item-copy-warn');
      }, 1600);
    }
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(function () { flash(true); }, function () { fallbackCopy(text, flash); });
        return;
      }
    } catch (e) { /* fall through */ }
    fallbackCopy(text, flash);
  }

  function fallbackCopy(text, flash) {
    try {
      var ta = document.createElement('textarea');
      ta.value = text;
      ta.setAttribute('readonly', '');
      ta.style.position = 'absolute';
      ta.style.left = '-9999px';
      document.body.appendChild(ta);
      ta.select();
      var ok = document.execCommand('copy');
      document.body.removeChild(ta);
      flash(!!ok);
    } catch (e) {
      flash(false);
    }
  }
  function show(el) { if (el) el.style.display = ''; }

  // exact: the request's own fields and "nonce" only. The platform lists each request of an account in Privacy View
  // with exactly its fields, and refuses one more.
  function ajaxPost(action, formData, exact) {
    if (!formData) formData = new FormData();
    formData.append('action', action);
    if (!exact) formData.append('_nonce', zrcptWidgetData.nonce);
    formData.append('nonce', zrcptWidgetData.nonce);
    return fetch(zrcptWidgetData.ajaxurl, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin'
    }).then(function (r) { return r.json(); });
  }

  function formatFileSize(bytes) {
    if (bytes < 1048576) return (bytes / 1024).toFixed(0) + ' KB';
    return (bytes / 1048576).toFixed(1) + ' MB';
  }

  function truncate(str, n) {
    str = String(str || '');
    return str.length > n ? str.slice(0, n - 1) + '\u2026' : str;
  }

  /* ==================================================================
   * PROGRESS STEPS
   * ================================================================== */

  // The receipt is built on this site; only an uploaded invoice is read by the Ai first, which takes longer.
  var STEPS = (WORDS.steps && WORDS.steps.length) ? WORDS.steps : ['\u2026'];

  var stepIndex = 0;
  var stepTimer = null;

  function startSteps() {
    stepIndex = 0;
    setStepText(STEPS[0]);
    stepTimer = setInterval(function () {
      stepIndex++;
      if (stepIndex < STEPS.length) {
        setStepText(STEPS[stepIndex]);
      } else {
        clearInterval(stepTimer);
        stepTimer = null;
      }
    }, 20000);
  }

  function stopSteps() {
    if (stepTimer) {
      clearInterval(stepTimer);
      stepTimer = null;
    }
  }

  function setStepText(text) {
    var el = $('zrcpt-w-status-text');
    if (el) el.textContent = text;
  }

  /* ==================================================================
   * HEIC → JPEG CONVERSION (client-side)
   * ================================================================== */

  function isHeic(file) {
    var ext = (file.name || '').split('.').pop().toLowerCase();
    return ext === 'heic' || ext === 'heif';
  }

  function convertHeicToJpeg(file) {
    return createImageBitmap(file).then(function (bmp) {
      var c = document.createElement('canvas');
      c.width = bmp.width;
      c.height = bmp.height;
      c.getContext('2d').drawImage(bmp, 0, 0);
      if (bmp.close) bmp.close();
      return new Promise(function (resolve, reject) {
        c.toBlob(function (blob) {
          if (!blob) { reject(new Error('Canvas conversion failed')); return; }
          var newName = file.name.replace(/\.(heic|heif)$/i, '.jpg');
          resolve(new File([blob], newName, { type: 'image/jpeg' }));
        }, 'image/jpeg', 0.92);
      });
    });
  }

  /* ==================================================================
   * DROPZONE WIRING
   * ================================================================== */

  function wireDropzone(el, fileInput, onFiles) {
    if (!el || !fileInput) return;

    el.addEventListener('click', function () { fileInput.click(); });

    el.addEventListener('dragover', function (e) {
      e.preventDefault();
      el.classList.add('over');
    });

    el.addEventListener('dragleave', function () {
      el.classList.remove('over');
    });

    el.addEventListener('drop', function (e) {
      e.preventDefault();
      el.classList.remove('over');
      if (e.dataTransfer.files.length) onFiles(e.dataTransfer.files);
    });

    fileInput.addEventListener('change', function () {
      if (fileInput.files.length) onFiles(fileInput.files);
    });
  }

  /* ==================================================================
   * INVOICE HANDLING
   * ================================================================== */

  function handleInvoiceFiles(files) {
    if (!files.length) return;
    invoiceFile = files[0];

    // It does not undo a job picked from the lookup: "Change" does.
    var nameEl = $('zrcpt-w-invoice-name');
    if (nameEl) {
      nameEl.textContent = '\uD83D\uDCC4 ' + invoiceFile.name + ' (' + formatFileSize(invoiceFile.size) + ')';
    }
    updateGenerateState();
  }

  /* ==================================================================
   * SMART LOOKUP
   * ================================================================== */

  function initLookup() {
    var input = $('zrcpt-w-lookup-input');
    var btn = $('zrcpt-w-lookup-btn');
    if (!input || !btn) return;

    btn.addEventListener('click', function () {
      var q = input.value.trim();
      if (q) runSmartLookup(q);
    });

    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        btn.click();
      }
    });
  }

  function runSmartLookup(query) {
    var statusEl = $('zrcpt-w-lookup-status');
    var errEl = $('zrcpt-w-lookup-error');
    var cardsEl = $('zrcpt-w-lookup-cards');

    clearLookup();

    if (statusEl) { statusEl.textContent = 'Searching\u2026'; show(statusEl); }
    if (errEl) { errEl.textContent = ''; hide(errEl); }
    if (cardsEl) { cardsEl.innerHTML = ''; }

    var fd = new FormData();
    fd.append('query', query);
    var turn = ++lookupTurn;

    ajaxPost('zrcpt_smart_lookup', fd).then(function (res) {
      if (turn !== lookupTurn) return;
      hide(statusEl);

      if (!res || !res.success) {
        if (errEl) {
          var msg = (res && res.data && res.data.message) || 'Lookup failed.';
          errEl.textContent = msg;
          offerInvoiceUpload(errEl);
          show(errEl);
        }
        return;
      }

      var matches = (res.data && res.data.matches) || [];
      if (!matches.length) {
        if (errEl) {
          errEl.textContent = 'No matches for \u201C' + query + '\u201D.';
          offerInvoiceUpload(errEl);
          show(errEl);
        }
        return;
      }

      customerReceipts = (res.data && res.data.customer_receipts) || [];
      renderLookupCards(matches);
    }).catch(function (err) {
      if (turn !== lookupTurn) return;
      hide(statusEl);
      if (errEl) {
        errEl.textContent = 'Network error: ' + err;
        show(errEl);
      }
    });
  }

  /** The receipts the customers of the last lookup have already. */
  var customerReceipts = [];

  // "Receipts on file for this customer", each with its invoices: a customer with two jobs is seen before the wrong
  // receipt is made. '' when there are none.
  function receiptsOnFileHTML(key) {
    var list = customerReceipts.filter(function (r) { return 'id:' + String(r.customer_id || '') === key; });
    if (!list.length) return '';
    return '<div class="zrcpt-w-onfile' + (list.length > 1 ? ' zrcpt-w-onfile-many' : '') + '">'
      + '<div class="zrcpt-w-onfile-head">' + esc(word('on_file', { n: list.length })) + '</div>'
      + (list.length > 1 ? '<div class="zrcpt-w-onfile-warn">\u26A0 ' + esc(word('on_file_many')) + '</div>' : '')
      + list.map(function (r) {
          var of = (r.invoices || []).length ? word('on_file_invoice', { n: r.invoices.map(function (n) { return '#' + n; }).join(', ') }) : word('on_file_no_invoice');
          var meta = [r.address, r.install_date || r.created].filter(Boolean).map(esc).join(' \u00B7 ');
          return '<div class="zrcpt-w-onfile-row"><span><strong>' + esc(of) + '</strong>' + (meta ? ' <span class="zrcpt-w-muted">' + meta + '</span>' : '') + '</span>'
            + '<a href="' + esc(r.permalink || '#') + '" target="_blank" rel="noopener">' + esc(word('on_file_view')) + ' \u2197</a></div>';
        }).join('')
      + '</div>';
  }

  // What the lookup found. Only an invoice can be ticked (an estimate is shown,
  // greyed); one without a receipt is ticked already, one that has a receipt can
  // be made again with its own button. Several of one customer make one receipt; when
  // the invoices are of several customers, each customer's stand under the name.
  function renderLookupCards(matches) {
    var cardsEl = $('zrcpt-w-lookup-cards');
    if (!cardsEl) return;

    var invoices = matches.filter(function (m) { return m.is_invoice; });
    var nonInvoices = matches.filter(function (m) { return !m.is_invoice; });
    var selectableInvoices = invoices.filter(function (m) { return m.selectable; });
    var customers = [];
    invoices.forEach(function (m) { if (customers.indexOf(customerOf(m)) === -1) customers.push(customerOf(m)); });
    var several = customers.length > 1;
    if (several) { // one customer's after another's, in the order found
      invoices = customers.reduce(function (all, c) { return all.concat(invoices.filter(function (m) { return customerOf(m) === c; })); }, []);
    }

    var html = several ? '' : receiptsOnFileHTML(customers.length ? customers[0] : customerOf(matches[0]));

    // No invoices at all \u2192 cannot generate. Be explicit about why.
    if (invoices.length === 0) {
      if (nonInvoices.some(function (m) { return (m.type === 'estimate'); })) {
        html += '<div class="zrcpt-w-lookup-warn">\u26A0 Found an estimate but no invoice. A receipt can only be made from an invoice: invoice the job in the billing system, then look it up again.</div>';
      } else {
        html += '<div class="zrcpt-w-lookup-warn">\u26A0 No matching invoice found. Try the invoice #, customer name, or phone.</div>';
      }
    } else if (customers.length > 1) {
      html += '<div class="zrcpt-w-lookup-hint2">' + esc(word('many_customers', { n: invoices.length, c: customers.length })) + '</div>';
    } else if (invoices.length > 1) {
      html += '<div class="zrcpt-w-lookup-hint2">' + invoices.length + ' invoices for this customer. '
            + (selectableInvoices.length > 1
                ? 'Pick one, or check several to combine into a single receipt.'
                : 'Suggested invoice is checked below.') + '</div>';
    }

    // The invoices. One that has a receipt gets "Redo receipt": the new one takes
    // its place at the same link and needs a new approval.
    invoices.forEach(function (m, at) {
      var i = matches.indexOf(m);
      if (several && (at === 0 || customerOf(invoices[at - 1]) !== customerOf(m))) {
        html += '<div class="zrcpt-w-lookup-customer">' + esc(m.customer_name || '(unknown)') + '</div>' + receiptsOnFileHTML(customerOf(m));
      }
      var amount = m.amount && m.amount !== '0.00' ? money(m.amount) : '';
      var already = !!m.receipted;
      var cls = 'zrcpt-w-lookup-card zrcpt-w-inv' + (already ? ' zrcpt-w-inv-receipted' : '');
      html += '<label class="' + cls + '" data-i="' + i + '">';
      html += '<span class="zrcpt-w-inv-check">'
            + '<input type="checkbox" class="zrcpt-w-inv-cb" data-i="' + i + '"'
            + (m.suggested ? ' checked' : '')
            + (already ? ' disabled' : '') + ' />'
            + '</span>';
      html += '<span class="zrcpt-w-inv-body">';
      html += '<span class="zrcpt-w-lookup-card-top"><strong>' + esc(m.customer_name || '(unknown)') + '</strong>';
      html += '<span class="zrcpt-w-badge zrcpt-w-badge-inv">Invoice #' + esc(m.number) + '</span></span>';
      if (m.customer_detail && m.customer_detail.address) {
        html += '<span class="zrcpt-w-lookup-addr">' + esc(m.customer_detail.address) + '</span>';
      }
      var refline = [m.reference ? 'Ref: ' + esc(m.reference) : '', esc(amount)].filter(Boolean).join(' \u00B7 ');
      if (refline) html += '<span class="zrcpt-w-lookup-ref">' + refline + '</span>';
      if (already) {
        html += '<span class="zrcpt-w-inv-flag">'
              +   '<span class="zrcpt-w-inv-flag-line">\u2713 Already has a receipt \u00B7 '
              +     '<a href="' + esc(m.receipted.permalink) + '" target="_blank" rel="noopener">view \u2197</a>'
              +   '</span>'
              +   '<span class="zrcpt-w-inv-flag-row">'
              +     '<button type="button" class="zrcpt-w-inv-override" data-i="' + i + '">'
              +       '<span class="zrcpt-w-inv-override-icon" aria-hidden="true">\u21BB</span> Redo receipt'
              +     '</button>'
              +     '<span class="zrcpt-w-inv-override-why">New version, same link. You\u2019ll re-approve before re-sending.</span>'
              +   '</span>'
              + '</span>';
      }
      html += '</span></label>';
    });

    // The others, greyed.
    nonInvoices.forEach(function (m) {
      var i = matches.indexOf(m);
      var label = (m.type === 'estimate') ? 'Estimate' : (m.type || 'Other');
      html += '<div class="zrcpt-w-lookup-card zrcpt-w-noninv" data-i="' + i + '">';
      html += '<div class="zrcpt-w-lookup-card-top"><strong>' + esc(m.customer_name || '(unknown)') + '</strong>';
      html += '<span class="zrcpt-w-badge zrcpt-w-badge-est">' + esc(label) + ' #' + esc(m.number) + '</span></div>';
      if (m.reason) html += '<div class="zrcpt-w-noninv-reason">' + esc(m.reason) + '</div>';
      html += '</div>';
    });

    if (invoices.length > 0) {
      html += '<button type="button" id="zrcpt-w-use-invoices" class="zrcpt-w-lookup-use">Use the selected invoices \u2192</button>';
    }

    cardsEl.innerHTML = html;
    if (invoices.length === 0) offerInvoiceUpload(cardsEl);

    // "Redo receipt" ticks the invoice and says what it will do; "Cancel redo" undoes it.
    cardsEl.querySelectorAll('.zrcpt-w-inv-override').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        var i = Number(btn.getAttribute('data-i'));
        var cb = cardsEl.querySelector('.zrcpt-w-inv-cb[data-i="' + i + '"]');
        var card = cardsEl.querySelector('.zrcpt-w-inv[data-i="' + i + '"]');
        var flag = card ? card.querySelector('.zrcpt-w-inv-flag') : null;
        if (!cb || !card || !flag) return;

        cb.disabled = false;
        cb.checked = true;
        onlyOneCustomer(cb);
        card.classList.remove('zrcpt-w-inv-receipted');
        card.classList.add('zrcpt-w-inv-redo');

        var permalink = (matches[i] && matches[i].receipted && matches[i].receipted.permalink) || '';
        flag.innerHTML =
            '<span class="zrcpt-w-inv-redo-on">'
          +   '<span class="zrcpt-w-inv-redo-row">'
          +     '<span class="zrcpt-w-inv-redo-chip">↻ Redoing</span>'
          +     '<span class="zrcpt-w-inv-redo-note">Replaces the receipt at the same link'
          +       (permalink ? ' (<a href="' + esc(permalink) + '" target="_blank" rel="noopener">current ↗</a>)' : '')
          +     '.</span>'
          +   '</span>'
          +   '<button type="button" class="zrcpt-w-inv-redo-undo" data-i="' + i + '">Cancel redo</button>'
          + '</span>';

        var undo = flag.querySelector('.zrcpt-w-inv-redo-undo');
        if (undo) {
          undo.addEventListener('click', function (ev) {
            ev.preventDefault();
            ev.stopPropagation();
            renderLookupCards(matches);
          });
        }
      });
    });

    // A receipt is for one customer: ticking one customer's invoice takes the ticks off another's.
    function onlyOneCustomer(cb) {
      var mine = customerOf(matches[Number(cb.getAttribute('data-i'))]);
      cardsEl.querySelectorAll('.zrcpt-w-inv-cb:checked').forEach(function (other) {
        if (other !== cb && customerOf(matches[Number(other.getAttribute('data-i'))]) !== mine) { other.checked = false; }
      });
    }
    cardsEl.querySelectorAll('.zrcpt-w-inv-cb').forEach(function (cb) {
      cb.addEventListener('change', function () { if (cb.checked) onlyOneCustomer(cb); });
    });

    var useBtn = $('zrcpt-w-use-invoices');
    if (useBtn) {
      useBtn.addEventListener('click', function () {
        var picked = [];
        cardsEl.querySelectorAll('.zrcpt-w-inv-cb:checked').forEach(function (cb) {
          var i = Number(cb.getAttribute('data-i'));
          if (matches[i]) picked.push(matches[i]);
        });
        if (!picked.length) {
          useBtn.textContent = 'Check at least one invoice first';
          setTimeout(function () { useBtn.textContent = 'Use the selected invoices \u2192'; }, 2500);
          return;
        }
        selectInvoiceSet(picked.filter(function (m) { return customerOf(m) === customerOf(picked[0]); }));
      });
    }

    // One invoice, and it has no receipt: taken at once.
    if (selectableInvoices.length === 1 && invoices.length === 1) {
      selectInvoiceSet([ selectableInvoices[0] ]);
    }
  }

  function selectLookupMatch(match) {
    selectedLookup = match;
    invoiceFile = null;

    var confirmedEl = $('zrcpt-w-lookup-confirmed');
    if (confirmedEl) {
      var summary = (match.customer_name || '(unknown)') + ' \u00B7 ' +
        (match.type === 'invoice' ? 'Invoice' : 'Estimate') + ' #' + match.number;
      var addr = (match.customer_detail && match.customer_detail.address) ? match.customer_detail.address : '';
      confirmedEl.innerHTML = '<div class="zrcpt-w-lookup-ok">' +
        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>' +
        '<div class="zrcpt-w-lookup-ok-text"><strong>' + esc(summary) + '</strong>' +
        (addr ? '<span class="zrcpt-w-lookup-ok-addr">' + esc(addr) + '</span>' : '') +
        '</div>' +
        ' <button type="button" id="zrcpt-w-lookup-change" class="zrcpt-w-lookup-link">Change</button>' +
        '</div>';
      show(confirmedEl);

      var changeBtn = $('zrcpt-w-lookup-change');
      if (changeBtn) changeBtn.addEventListener('click', function () {
        clearLookup();
        $('zrcpt-w-lookup-input').value = '';
        $('zrcpt-w-lookup-input').focus();
      });
    }

    // Hide the search cards
    var cardsEl = $('zrcpt-w-lookup-cards');
    if (cardsEl) cardsEl.innerHTML = '';

    var linkInput = $('zrcpt-w-link');
    if (linkInput && match.invoice_url) {
      linkInput.value = match.invoice_url;
    }

    // No invoice file is needed for a job that was looked up.
    var invSection = $('zrcpt-w-invoice-section');
    if (invSection) hide(invSection);

    show($('zrcpt-w-details'));

    // The CRM's notes about the work.
    var nsEl = $('zrcpt-w-lookup-nutshell');
    var fd = new FormData();
    fd.append('customer', JSON.stringify({
      name: match.customer_name || '',
      email: (match.customer_detail && match.customer_detail.email) || '',
      phone: (match.customer_detail && match.customer_detail.phone) || '',
      estimate_number: match.type === 'estimate' ? match.number : '',
    }));

    ajaxPost('zrcpt_pull_nutshell_install', fd).then(function (res) {
      if (!res || !res.success || selectedLookup !== match) return;
      var notes = (res.data && res.data.install_notes) || [];
      lookupInstallNotes = notes;
      if (nsEl && notes.length) {
        nsEl.innerHTML = '<span class="zrcpt-w-ns-ok">' + notes.length + ' note' + (notes.length === 1 ? '' : 's') + ' about the work found in the CRM</span>';
        show(nsEl);
      }
    }).catch(function () { /* a receipt is made without them too */ });

    loadPhotoSets(match);

    updateGenerateState();
  }

  // Take one or several invoices for one receipt. The customer and the photos are
  // looked up for the first.
  function selectInvoiceSet(invoices) {
    if (!invoices || !invoices.length) return;
    selectedInvoices = invoices.slice();

    redoMode = invoices.some(function (m) { return !!m.receipted; });
    materialStart(((invoices.filter(function (m) { return m.receipted; })[0] || {}).receipted || {}).material);

    selectLookupMatch(invoices[0]);

    var confirmedEl = $('zrcpt-w-lookup-confirmed');

    if (invoices.length > 1 && confirmedEl) {
      var nums = invoices.map(function (m) { return '#' + m.number; }).join(', ');
      var extra = document.createElement('div');
      extra.className = 'zrcpt-w-combine-note';
      extra.textContent = 'Combining ' + invoices.length + ' invoices into one receipt: ' + nums;
      confirmedEl.appendChild(extra);
    }

    if (redoMode && confirmedEl) {
      var prior = invoices.filter(function (m) { return m.receipted; });
      var note = document.createElement('div');
      note.className = 'zrcpt-w-redo-note';
      note.innerHTML = '<span class="zrcpt-w-inv-redo-chip">↻ Redo</span> '
        + 'Replaces the existing receipt: same link, re-approve before re-sending.'
        + (prior.length === 1 && prior[0].receipted.permalink
            ? ' <a href="' + esc(prior[0].receipted.permalink) + '" target="_blank" rel="noopener">current ↗</a>'
            : '');
      confirmedEl.appendChild(note);
    }

    updateGenerateState();
  }

  /* ==================================================================
   * PHOTO SETS (the photos in the shared library)
   * ================================================================== */

  // The upload is always shown; the sets below it when there are any.
  // Without sets nothing is said: uploading is what most people do.
  var lastPhotoMatch = null; // the job the photo sets were last loaded for (Which house? reloads them)

  /* What was chosen among the sets, by the photos' own numbers: after "Which house?" is answered the sets come again from
   * the server, some of them under another name. */
  function heldChoices() {
    var mids = function (s) { return (s.photos || []).map(function (p) { return p.media_id; }); };
    var out = {};
    mediaSessions.forEach(function (s) {
      (s.photos || []).forEach(function (p) { if (photoExcluded[p.media_id] && !photoBarred(p)) { out[p.media_id] = true; } });
    });
    return {
      sets: includedSessions().map(mids), open: selectedSessionId && findSession(selectedSessionId) ? mids(findSession(selectedSessionId)) : [], out: out,
      order: mediaSessions.reduce(function (all, s) { return all.concat(photoOrder[s.id] || []); }, []), all: setPickerExpanded, before: before() ? before().hold() : []
    };
  }

  function restoreChoices(held) {
    var has = function (mids) { return function (s) { return (s.photos || []).some(function (p) { return mids.indexOf(p.media_id) !== -1; }); }; };
    held.sets.forEach(function (mids) {
      mediaSessions.filter(has(mids)).forEach(function (s) { if (setIsSelectable(s) && !isIncluded(s.id)) { includedSetIds.push(s.id); } });
    });
    Object.keys(held.out).forEach(function (mid) { photoExcluded[mid] = true; });
    mediaSessions.forEach(function (s) {
      var order = held.order.filter(function (mid) { return (s.photos || []).some(function (p) { return p.media_id === mid; }); });
      if (order.length) { photoOrder[s.id] = order; }
    });
    var open = mediaSessions.filter(has(held.open))[0];
    selectedSessionId = open ? open.id : null;
    setPickerExpanded = held.all;
    if (before()) { before().restore(held.before); }
  }

  /* held: heldChoices(), when the same job's sets are asked for again. */
  function loadPhotoSets(match, held) {
    var section = $('zrcpt-w-photoset');
    var statusEl = $('zrcpt-w-photoset-status');
    var hintEl = $('zrcpt-w-photoset-hint');
    var sessionsEl = $('zrcpt-w-sessions');
    var emptyEl = $('zrcpt-w-photoset-empty');
    var libraryEl = $('zrcpt-w-library');

    if (section) show(section);
    if (sessionsEl) sessionsEl.innerHTML = '';
    if (libraryEl) hide(libraryEl);
    if (emptyEl) hide(emptyEl);
    mediaSessions = [];
    selectedSessionId = null;
    includedSetIds = [];
    photoExcluded = {};
    photoOrder = {};
    setPickerExpanded = false;
    var turn = ++photoTurn;
    if (before() && !held) { // a receipt that is made again keeps its before photos: the first of these invoices that has one says how many
      var has = selectedInvoices.filter(function (m) { return m.receipted; })[0] || match;
      before().reset(true, has && has.receipted ? has.receipted.before : 0);
    }

    // No shared library on this site: upload only.
    if (!zrcptWidgetData.hasMedia) {
      updateGenerateState();
      return;
    }

    if (statusEl) { statusEl.textContent = 'Looking for photos taken in the app\u2026'; show(statusEl); }

    var fd = new FormData();
    // Every invoice this receipt is for: the photos on the receipts of these very invoices can be used again.
    var numbers = (selectedInvoices.length ? selectedInvoices : [ match ]).map(function (m) { return String((m && m.number) || ''); }).filter(Boolean);
    if (numbers.length) {
      fd.append('invoice_numbers', JSON.stringify(numbers));
    }
    // Which house? The customer's address (already on this screen) lets the server place each photo against
    // this house; only statuses come back, never a coordinate. After a refusal, the address the check went by.
    var house = match.house_address !== undefined ? match.house_address : (match.customer_detail && match.customer_detail.address);
    if (house) fd.append('address', String(house));
    lastPhotoMatch = match;
    if (window.ZRCPTHouses && !held) { window.ZRCPTHouses.reset(); }

    ajaxPost('zrcpt_match_media', fd).then(function (res) {
      if (turn !== photoTurn) { return; }
      hide(statusEl);
      if (!res || !res.success) { return; }
      var data = res.data || {};

      mediaSessions = data.sessions || [];
      teamPhotos = !!data.team;
      photoExcluded = {};
      photoOrder = {};
      includedSetIds = [];

      // Leave out the photos the server would not take, so the preview matches
      // what will generate (the server checks them all again regardless).
      mediaSessions.forEach(function (s) {
        (s.photos || []).forEach(function (p) {
          if (p && p.media_id && photoBarred(p)) { photoExcluded[p.media_id] = true; }
        });
      });

      if (!data.available || !mediaSessions.length) {
        return;
      }

      if (libraryEl) show(libraryEl);
      if (hintEl) {
        hintEl.textContent = word((teamPhotos ? 'sets_team' : 'sets_own') + (mediaSessions.length === 1 ? '_one' : ''), { n: mediaSessions.length });
      }
      if (held) { restoreChoices(held); }
      renderSessions(mediaSessions);
      if (held) { updateGenerateState(); }
      // None is chosen by itself: a tap takes a set.
    }).catch(function () {
      if (turn === photoTurn) { hide(statusEl); }
    });
  }

  // The photo check stopped a receipt. The sets are drawn again by the address the check went by (this page may have had
  // another one, or none), so each photo it is not sure of can be answered for: "Which house?" or "Include anyway".
  function askAgain(refused) {
    if (!refused || refused.house_address === undefined || !lastPhotoMatch) return;
    lastPhotoMatch.house_address = String(refused.house_address);
    loadPhotoSets(lastPhotoMatch, heldChoices());
  }

  function showNoPhotos(message) {
    var emptyEl = $('zrcpt-w-photoset-empty');
    if (emptyEl) {
      emptyEl.textContent = message || 'Upload the photos of the work above, then generate the receipt.';
      show(emptyEl);
    }
    updateGenerateState();
  }

  function roleLabel(role) {
    if (role === 'newest') return 'Newest set';
    if (role === 'previous') return 'The set before it';
    return 'Earlier set';
  }

  /* Where a set was taken, as the server says it (a word, never a coordinate), or
   * that all its photos are on another receipt. */
  function locBadge(s) {
    if (s && s.has_used) { return ' · 🔒 already used'; }
    return s && s.has_gps ? ' · 📍 located' : '';
  }

  /** Why a photo cannot go on this receipt, in words: it is on another one, or somebody filed it to another house. '' when it can. */
  function photoBarred(p) {
    if (p && p.used) { return WORDS.photo_used || ' '; }
    return p && p.place && p.place.status === 'filed_other' ? (WORDS.photo_house || ' ') : '';
  }

  /* before.js: photos of how it looked before the work. Not on the page of an account in Privacy View. */
  function before() { return window.ZRCPTBefore || null; }

  /* Where a photo goes: 'after' (the photos of the work), 'before', or 'out'. home: where its set goes. */
  function goesTo(p, home) {
    if (photoBarred(p) || photoExcluded[p.media_id]) { return 'out'; }
    return (before() && before().choice(p.media_id)) || home;
  }

  /* How many of this set's photos go on the receipt, and the line that says so. */
  function sessUsedCount(s) {
    return (s.photos || []).filter(function (p) { return goesTo(p, 'after') === 'after'; }).length;
  }

  function sessCountLabel(s) {
    var total = (s.photos || []).length;
    var used = sessUsedCount(s);
    var early = (s.photos || []).filter(function (p) { return goesTo(p, 'after') === 'before'; }).length;
    if (before() && before().isOpen()) { return word('count_both', { a: used, b: early, o: total - used - early }); }
    if (used === total) {
      return 'All ' + total + ' photo' + (total === 1 ? '' : 's') + ' included; tap a ✓ to leave one out';
    }
    if (used === 0) {
      if ((s.photos || []).every(photoBarred)) { return WORDS.photos_none || ''; }
      return '⚠ Every photo is left out; tap a ＋ to include photos (or pick another set)';
    }
    return used + ' of ' + total + ' photos included · left-out photos won’t be on the receipt';
  }

  /* ==================================================================
   * THE OPEN SET
   * Every photo of it, large and included: a tap shows one full screen, its ✓
   * leaves it out, press and drag puts it elsewhere. The receipt gets them like
   * that.
   * ================================================================== */

  /* A set's photos in the order they were put in; one the order does not know comes last. */
  function orderedSessionPhotos(s) {
    var photos = (s && s.photos) ? s.photos.slice() : [];
    var order = s ? photoOrder[s.id] : null;
    if (!order || !order.length) return photos;
    var byId = {};
    photos.forEach(function (p) { byId[p.media_id] = p; });
    var out = [];
    order.forEach(function (mid) {
      if (byId[mid]) { out.push(byId[mid]); delete byId[mid]; }
    });
    photos.forEach(function (p) { if (byId[p.media_id]) out.push(p); });
    return out;
  }

  function ensureOrder(s) {
    if (!s) return;
    if (!photoOrder[s.id] || !photoOrder[s.id].length) {
      photoOrder[s.id] = (s.photos || []).map(function (p) { return p.media_id; });
    }
  }

  /* A small picture that does not load gives way to the photo itself, and that to
   * a plain drawing of a camera. */
  function wireThumbFallback(img, fullUrl) {
    if (!img) return;
    // The property, not a listener: the viewer uses one <img> for every photo.
    img.onerror = function () {
      if (fullUrl && img.src !== fullUrl && img.getAttribute('data-tried-full') !== '1') {
        img.setAttribute('data-tried-full', '1');
        img.src = fullUrl;
        return;
      }
      img.onerror = null;
      var cell = img.closest('.zrcpt-w-ph, .zrcpt-w-sess-thumb, .zrcpt-w-lb-imgwrap');
      if (cell) cell.classList.add('zrcpt-w-ph-broken');
      img.src = 'data:image/svg+xml;utf8,' + encodeURIComponent(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 48 48">' +
        '<rect width="48" height="48" rx="6" fill="#E2E8F0"/>' +
        '<path d="M16 18h4l2-3h4l2 3h4a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H16a2 2 0 0 1-2-2V20a2 2 0 0 1 2-2z" fill="none" stroke="#94A3B8" stroke-width="2"/>' +
        '<circle cx="24" cy="25" r="4" fill="none" stroke="#94A3B8" stroke-width="2"/></svg>'
      );
    };
  }

  /* One large photo with its number and its button: ✓ leaves it out or puts it back; with before photos on the receipt,
   * three buttons say where it goes. */
  function photoCell(p, idx, home) {
    var barred = photoBarred(p);
    var off = goesTo(p, home) === 'out';
    var three = before() && before().isOpen();
    return '<div class="zrcpt-w-ph zrcpt-w-ph-lg' + (off ? ' zrcpt-w-ph-off' : '') + '" data-mid="' + p.media_id + '" data-idx="' + idx + '"' +
      ' role="button" tabindex="0" aria-label="Photo ' + (idx + 1) + (off ? ' (left out)' : '') + ', tap to view large">' +
      '<img src="' + esc(p.thumb || p.url) + '" data-full="' + esc(p.url || '') + '" alt="" loading="lazy" draggable="false" />' +
      '<span class="zrcpt-w-ph-num" aria-hidden="true">' + (idx + 1) + '</span>' +
      (barred ? '' : three ? before().pill(p, home) : '<button type="button" class="zrcpt-w-ph-toggle' + (off ? ' zrcpt-w-ph-toggle-off' : '') + '" data-mid="' + p.media_id + '"' +
        ' aria-pressed="' + (off ? 'false' : 'true') + '"' +
        ' aria-label="' + (off ? 'Left out: tap to include this photo' : 'Included: tap to leave this photo out') + '"' +
        ' title="' + (off ? 'Left out: tap to include' : 'Included: tap to leave out') + '">' +
        (off ? '+' : '✓') +
      '</button>') +
      (off && (barred || !three) ? '<span class="zrcpt-w-ph-offlabel"' + (barred ? '' : ' aria-hidden="true"') + '>' + esc(barred || 'Left out') + '</span>' : '') +
    '</div>';
  }

  /* The photos of a grid: a tap shows one full screen, its buttons say where it goes. */
  function wireCells(grid, sid) {
    grid.querySelectorAll('img[data-full]').forEach(function (img) { wireThumbFallback(img, img.getAttribute('data-full') || ''); });
    grid.querySelectorAll('.zrcpt-w-to-b').forEach(function (b) {
      b.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        before().send(parseInt(b.getAttribute('data-mid'), 10), b.getAttribute('data-to'));
      });
    });
    grid.querySelectorAll('.zrcpt-w-ph-lg').forEach(function (cell) {
      cell.addEventListener('keydown', function (e) {
        if (e.target.closest('.zrcpt-w-to-b, .zrcpt-w-ph-toggle')) { return; }
        if (e.key === 'Enter' || e.key === ' ') {
          e.preventDefault();
          openLightbox(sid, parseInt(cell.getAttribute('data-idx'), 10) || 0);
        }
      });
    });
  }

  /* A before set's photos: the same, without the drag (their order is the set's). */
  function wireBeforeGrid(grid, sid) {
    wireCells(grid, sid);
    grid.querySelectorAll('.zrcpt-w-ph-lg').forEach(function (cell) {
      cell.addEventListener('click', function (e) {
        if (!e.target.closest('.zrcpt-w-to-b')) { openLightbox(sid, parseInt(cell.getAttribute('data-idx'), 10) || 0); }
      });
    });
  }

  function sessThumbsHTML(s, isActive) {
    if (!isActive) {
      var thumbs = (s.photos || []).slice(0, 5).map(function (p) {
        return '<div class="zrcpt-w-sess-thumb"><img src="' + esc(p.thumb || p.url) + '" data-full="' + esc(p.url || '') + '" alt="" loading="lazy" /></div>';
      }).join('');
      var moreCount = (s.photos || []).length - 5;
      if (moreCount > 0) {
        thumbs += '<div class="zrcpt-w-sess-thumb zrcpt-w-sess-more">+' + moreCount + '</div>';
      }
      return '<div class="zrcpt-w-sess-thumbs">' + thumbs + '</div>' +
        '<div class="zrcpt-w-sess-open-hint">Tap to review these photos</div>';
    }

    ensureOrder(s);
    var cells = orderedSessionPhotos(s).map(function (p, idx) { return photoCell(p, idx, 'after'); }).join('');
    return '<div class="zrcpt-w-sess-photos zrcpt-w-sess-photos-lg" data-sid="' + esc(s.id) + '">' + cells + '</div>' +
      '<div class="zrcpt-w-sess-count" data-role="count">' + esc(sessCountLabel(s)) + '</div>' +
      '<div class="zrcpt-w-sess-help">' + (before() && before().isOpen() ? esc(word('help_both')) : 'Tap a photo to see it big · tap the <strong>✓</strong> to leave one out · press &amp; drag to reorder') + '</div>';
  }

  function renderSessions(sessions) {
    var el = $('zrcpt-w-sessions');
    if (!el) return;

    // With one set open the others are folded behind "Change photo set", so that
    // Generate is near.
    var activeSession = selectedSessionId ? findSession(selectedSessionId) : null;
    // With several on the receipt, all are shown.
    var collapsed = !!(activeSession && !setPickerExpanded && includedSetIds.length <= 1);
    // Those on the receipt first, in its order; then the others.
    var toRender = collapsed ? [ activeSession ] : includedSessions().concat(sessions.filter(function (s) { return !isIncluded(s.id); }));
    var hiddenCount = collapsed ? (sessions.length - 1) : 0;

    var html = '';
    toRender.forEach(function (s) {
      var isActive = (s.id === selectedSessionId);
      var isIncl   = isIncluded(s.id);
      var selectable = setIsSelectable(s);
      var roleCls = 'zrcpt-w-sess-role-' + esc(s.role);

      // Uploaded together in the Media app: a chip says so, with the note typed then.
      var tag = '';
      if (s.is_batch) {
        tag = '<span class="zrcpt-w-sess-tag" title="' +
          esc(s.batch_note || 'These photos were uploaded together in the Media app') + '">🏷 Tagged set' +
          (s.batch_note ? ' · ' + esc(truncate(s.batch_note, 26)) : '') + '</span>';
      }

      var blockedNote = selectable ? '' : '<span class="zrcpt-w-sess-blocked">These photos are already on another receipt.</span>';

      html += '<div class="zrcpt-w-sess' + (isActive ? ' zrcpt-w-sess-active' : '') +
          (isIncl ? ' zrcpt-w-sess-included' : '') + (selectable ? '' : ' zrcpt-w-sess-blocked-card') +
          '" data-sid="' + esc(s.id) + '" role="button" tabindex="0">' +
        '<div class="zrcpt-w-sess-head">' +
          '<input type="checkbox" class="zrcpt-w-sess-cb" data-sid="' + esc(s.id) + '"' +
            (isIncl ? ' checked' : '') + (selectable ? '' : ' disabled') +
            ' aria-label="Include this photo set" />' +
          '<div class="zrcpt-w-sess-meta">' +
            '<span class="zrcpt-w-sess-role ' + roleCls + '">' + esc(roleLabel(s.role)) + '</span>' +
            tag +
            '<span class="zrcpt-w-sess-date">' + esc(s.date_display) + ' · ' + s.photo_count + ' photo' + (s.photo_count === 1 ? '' : 's') +
              locBadge(s) + '</span>' +
            (s.by_name ? '<span class="zrcpt-w-sess-by">' + esc(word('taken_by', { name: s.by_name })) + '</span>' : '') +
            setOrderHTML(s) +
            blockedNote +
            (window.ZRCPTHouses ? window.ZRCPTHouses.setHtml(s) : '') +
          '</div>' +
        '</div>' +
        sessThumbsHTML(s, isActive) +
      '</div>';
    });

    if (collapsed && hiddenCount > 0) {
      html += '<button type="button" id="zrcpt-w-sess-expand" class="zrcpt-w-sess-expand">' +
        '▸ Change photo set <span class="zrcpt-w-sess-expand-n">' + hiddenCount + ' other set' + (hiddenCount === 1 ? '' : 's') + ' hidden</span>' +
      '</button>';
    } else if (activeSession && setPickerExpanded && sessions.length > 1) {
      html += '<button type="button" id="zrcpt-w-sess-collapse" class="zrcpt-w-sess-expand">' +
        '▾ Done, hide the other sets' +
      '</button>';
    }

    el.innerHTML = html;
    if (before()) { before().draw(); }
    if (window.ZRCPTHouses) {
      window.ZRCPTHouses.wire(el, function () { if (lastPhotoMatch) { loadPhotoSets(lastPhotoMatch, heldChoices()); } });
    }

    var expandBtn = $('zrcpt-w-sess-expand');
    if (expandBtn) {
      expandBtn.addEventListener('click', function () {
        setPickerExpanded = true;
        renderSessions(mediaSessions);
      });
    }
    var collapseBtn = $('zrcpt-w-sess-collapse');
    if (collapseBtn) {
      collapseBtn.addEventListener('click', function () {
        setPickerExpanded = false;
        renderSessions(mediaSessions);
      });
    }

    el.querySelectorAll('.zrcpt-w-sess-move').forEach(function (b) {
      b.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        moveSet(b.getAttribute('data-sid'), Number(b.getAttribute('data-move')));
      });
    });

    // A set's checkbox puts it on the receipt, or takes it off, without opening it.
    el.querySelectorAll('.zrcpt-w-sess-cb').forEach(function (cb) {
      cb.addEventListener('click', function (e) { e.stopPropagation(); });
      cb.addEventListener('change', function () {
        var sid = cb.getAttribute('data-sid');
        setIncluded(sid, cb.checked);
        renderSessions(mediaSessions);
      });
    });

    el.querySelectorAll('.zrcpt-w-sess').forEach(function (card) {
      var sid = card.getAttribute('data-sid');
      card.addEventListener('click', function (e) {
        if (e.target.closest('.zrcpt-w-ph, .zrcpt-w-ph-toggle, .zrcpt-w-sess-cb, .zrcpt-w-sess-move, .zrcpt-wh')) return; // photos, checkbox and "Which house?" handle themselves
        selectSession(sid, false);
      });
      card.addEventListener('keydown', function (e) {
        if (e.target.closest('.zrcpt-w-ph, .zrcpt-w-ph-toggle, .zrcpt-w-sess-cb, .zrcpt-w-sess-move, .zrcpt-wh')) return;
        if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); selectSession(sid, false); }
      });

      card.querySelectorAll('img[data-full]').forEach(function (img) {
        wireThumbFallback(img, img.getAttribute('data-full') || '');
      });

      // The photos of the open set.
      var grid = card.querySelector('.zrcpt-w-sess-photos-lg');
      if (grid) {
        // (a) the ✓: on the receipt, or left out
        grid.querySelectorAll('.zrcpt-w-ph-toggle').forEach(function (tg) {
          tg.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            togglePhotoInSet(parseInt(tg.getAttribute('data-mid'), 10), card);
          });
        });
        // (b) the photo: full screen
        wireCells(grid, sid);
        // (c) press and drag: another place (and it tells a tap from a drag for (b))
        wireSetReorder(grid, sid, card);
      }
    });
  }

  /* Leave a photo out of the open set, or put it back; it keeps its place. */
  function togglePhotoInSet(mid, card) {
    if (!mid) return;
    if (photoExcluded[mid]) delete photoExcluded[mid];
    else photoExcluded[mid] = true;
    renderSessions(mediaSessions);
    updateGenerateState();
    syncLightboxToggle();
  }

  /* Press and drag a photo of the open set to another place, with a mouse or a
   * finger: a bar marks where it will go. A short press is a tap and opens it. On a
   * phone the page still scrolls: a drag starts with a sideways move or a long press. */
  function wireSetReorder(grid, sid, card) {
    var dragEl = null, targetEl = null, dropAfter = false;
    var startX = 0, startY = 0, dragging = false, pointerId = null;
    var pressTimer = null, suppressTap = false;
    var THRESH = 8;

    function clearMarks() {
      grid.querySelectorAll('.zrcpt-w-drop-before,.zrcpt-w-drop-after').forEach(function (c) {
        c.classList.remove('zrcpt-w-drop-before', 'zrcpt-w-drop-after');
      });
    }
    function cellFromPoint(x, y) {
      var e = document.elementFromPoint(x, y);
      return e ? e.closest('.zrcpt-w-ph-lg') : null;
    }
    function lift() {
      if (dragging || !dragEl) return;
      dragging = true;
      suppressTap = true;
      dragEl.classList.add('zrcpt-w-ph-dragging');
      try { grid.setPointerCapture(pointerId); } catch (err) {}
      if (navigator.vibrate) { try { navigator.vibrate(10); } catch (err) {} }
    }
    function reset() {
      if (pressTimer) { clearTimeout(pressTimer); pressTimer = null; }
      if (dragEl) dragEl.classList.remove('zrcpt-w-ph-dragging');
      clearMarks();
      try { grid.releasePointerCapture(pointerId); } catch (err) {}
      dragEl = null; targetEl = null; dropAfter = false; dragging = false; pointerId = null;
    }

    grid.addEventListener('pointerdown', function (e) {
      if (e.button != null && e.button !== 0) return;
      if (e.target.closest('.zrcpt-w-ph-toggle, .zrcpt-w-to-b')) return;   // buttons never drag
      var cell = e.target.closest('.zrcpt-w-ph-lg');
      if (!cell) return;
      dragEl = cell;
      pointerId = e.pointerId;
      startX = e.clientX; startY = e.clientY;
      dragging = false; suppressTap = false;
      // A long press starts a drag too.
      pressTimer = setTimeout(function () { pressTimer = null; lift(); }, 350);
    });

    grid.addEventListener('pointermove', function (e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      var dx = e.clientX - startX, dy = e.clientY - startY;
      if (!dragging) {
        if (Math.abs(dx) < THRESH && Math.abs(dy) < THRESH) return;
        // Sideways: a drag. Up or down: the page scrolls.
        if (Math.abs(dx) > Math.abs(dy)) {
          if (pressTimer) { clearTimeout(pressTimer); pressTimer = null; }
          lift();
        } else {
          reset();
          return;
        }
      }
      if (!dragging) return;
      e.preventDefault();
      var over = cellFromPoint(e.clientX, e.clientY);
      clearMarks();
      if (over && over !== dragEl && over.closest('.zrcpt-w-sess-photos-lg') === grid) {
        var r = over.getBoundingClientRect();
        dropAfter = (e.clientX - r.left) > r.width / 2;
        over.classList.add(dropAfter ? 'zrcpt-w-drop-after' : 'zrcpt-w-drop-before');
        targetEl = over;
      } else {
        targetEl = null;
      }
    });

    grid.addEventListener('pointerup', function (e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      var wasTap = !dragging && !suppressTap;
      var tappedCell = dragEl;
      var commit = dragging && targetEl && targetEl !== dragEl;
      var fromMid = commit ? parseInt(dragEl.getAttribute('data-mid'), 10) : 0;
      var toMid = commit ? parseInt(targetEl.getAttribute('data-mid'), 10) : 0;
      var after = dropAfter;
      reset();

      if (commit && fromMid && toMid) {
        commitReorder(sid, fromMid, toMid, after, card);
      } else if (wasTap && tappedCell) {
        openLightbox(sid, parseInt(tappedCell.getAttribute('data-idx'), 10) || 0);
      }
    });

    grid.addEventListener('pointercancel', function (e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      reset();
    });

    // While a photo is dragged the page does not scroll.
    grid.addEventListener('touchmove', function (e) {
      if (dragging) e.preventDefault();
    }, { passive: false });
  }

  /* Put one photo before or after another. */
  function commitReorder(sid, fromMid, toMid, after, card) {
    var s = findSession(sid);
    if (!s) return;
    ensureOrder(s);
    var order = photoOrder[sid].slice();
    var fi = order.indexOf(fromMid);
    if (fi === -1) return;
    order.splice(fi, 1);
    var ti = order.indexOf(toMid);
    if (ti === -1) { order.splice(fi, 0, fromMid); }
    else { order.splice(after ? ti + 1 : ti, 0, fromMid); }
    photoOrder[sid] = order;
    renderSessions(mediaSessions);
    var freshCard = document.querySelector('.zrcpt-w-sess[data-sid="' + sid + '"]');
    var count = freshCard ? freshCard.querySelector('[data-role="count"]') : null;
    if (count) count.textContent = sessCountLabel(s) + ' · order updated';
  }

  /* THE PHOTO VIEWER: one photo as large as the screen, with a swipe or the arrows
   * to the next, and the button that leaves it out. Made once, on <body>. */
  function buildLightbox() {
    if ($('zrcpt-w-lb')) return;
    var lb = document.createElement('div');
    lb.id = 'zrcpt-w-lb';
    lb.className = 'zrcpt-w-lb';
    lb.style.display = 'none';
    lb.innerHTML =
        '<div class="zrcpt-w-lb-backdrop"></div>'
      + '<div class="zrcpt-w-lb-panel" role="dialog" aria-modal="true" aria-label="Photo viewer">'
      +   '<button type="button" class="zrcpt-w-lb-close" aria-label="Close">✕</button>'
      +   '<div class="zrcpt-w-lb-imgwrap"><img class="zrcpt-w-lb-img" id="zrcpt-w-lb-img" alt="" draggable="false" /></div>'
      +   '<button type="button" class="zrcpt-w-lb-nav zrcpt-w-lb-prev" aria-label="Previous photo">‹</button>'
      +   '<button type="button" class="zrcpt-w-lb-nav zrcpt-w-lb-next" aria-label="Next photo">›</button>'
      +   '<div class="zrcpt-w-lb-bar">'
      +     '<span class="zrcpt-w-lb-count" id="zrcpt-w-lb-count"></span>'
      +     '<button type="button" class="zrcpt-w-lb-toggle" id="zrcpt-w-lb-toggle"></button>'
      +     '<span id="zrcpt-w-lb-to"></span>'
      +   '</div>'
      + '</div>';
    document.body.appendChild(lb);

    lb.querySelector('.zrcpt-w-lb-backdrop').addEventListener('click', closeLightbox);
    lb.querySelector('.zrcpt-w-lb-close').addEventListener('click', closeLightbox);
    lb.querySelector('.zrcpt-w-lb-prev').addEventListener('click', function () { stepLightbox(-1); });
    lb.querySelector('.zrcpt-w-lb-next').addEventListener('click', function () { stepLightbox(1); });
    lb.querySelector('#zrcpt-w-lb-toggle').addEventListener('click', function () {
      var p = lightboxPhoto();
      if (p) togglePhotoInSet(p.media_id, null);
    });

    document.addEventListener('keydown', function (e) {
      if (!lightbox.open) return;
      if (e.key === 'Escape') closeLightbox();
      else if (e.key === 'ArrowLeft') stepLightbox(-1);
      else if (e.key === 'ArrowRight') stepLightbox(1);
    });

    var sx = null, sy = null;
    var wrap = lb.querySelector('.zrcpt-w-lb-imgwrap');
    wrap.addEventListener('pointerdown', function (e) { sx = e.clientX; sy = e.clientY; });
    wrap.addEventListener('pointerup', function (e) {
      if (sx === null) return;
      var dx = e.clientX - sx, dy = e.clientY - sy;
      sx = null; sy = null;
      if (Math.abs(dx) > 40 && Math.abs(dx) > Math.abs(dy)) stepLightbox(dx < 0 ? 1 : -1);
    });
  }

  function lightboxPhoto() {
    var s = findSession(lightbox.sessionId);
    if (!s) return null;
    var photos = orderedSessionPhotos(s);
    return photos[lightbox.index] || null;
  }

  function openLightbox(sid, index) {
    buildLightbox();
    lightbox.open = true;
    lightbox.sessionId = sid;
    lightbox.index = index || 0;
    var lb = $('zrcpt-w-lb');
    if (lb) lb.style.display = '';
    document.body.classList.add('zrcpt-w-modal-open');
    paintLightbox();
  }

  function closeLightbox() {
    if (!lightbox.open) return;
    lightbox.open = false;
    var lb = $('zrcpt-w-lb');
    if (lb) lb.style.display = 'none';
    // Review & Approve may be open underneath.
    var approveModal = $('zrcpt-w-approve-modal');
    if (!approveModal || approveModal.style.display === 'none') {
      document.body.classList.remove('zrcpt-w-modal-open');
    }
  }

  function stepLightbox(delta) {
    var s = findSession(lightbox.sessionId);
    if (!s) return;
    var n = orderedSessionPhotos(s).length;
    if (!n) return;
    lightbox.index = (lightbox.index + delta + n) % n;
    paintLightbox();
  }

  function paintLightbox() {
    var p = lightboxPhoto();
    var s = findSession(lightbox.sessionId);
    if (!p || !s) { closeLightbox(); return; }
    var img = $('zrcpt-w-lb-img');
    if (img) {
      img.removeAttribute('data-tried-full');
      var wrap = img.closest('.zrcpt-w-lb-imgwrap');
      if (wrap) wrap.classList.remove('zrcpt-w-ph-broken');
      wireThumbFallback(img, p.url || '');   // (re)arm BEFORE src so errors catch
      img.src = p.url || p.thumb || '';
    }
    var count = $('zrcpt-w-lb-count');
    if (count) count.textContent = (lightbox.index + 1) + ' / ' + orderedSessionPhotos(s).length;
    syncLightboxToggle();
  }

  /* The viewer's button says what the photo is now. */
  function syncLightboxToggle() {
    if (!lightbox.open) return;
    var p = lightboxPhoto();
    var tg = $('zrcpt-w-lb-toggle');
    if (!p || !tg) return;
    var off = !!photoExcluded[p.media_id];
    tg.classList.toggle('zrcpt-w-lb-toggle-off', off);
    tg.disabled = !!photoBarred(p);
    var where = $('zrcpt-w-lb-to');
    var three = !tg.disabled && before() && before().isOpen();
    tg.style.display = three ? 'none' : '';
    if (where) {
      where.innerHTML = three ? before().pill(p, isIncluded(lightbox.sessionId) ? 'after' : 'before') : '';
      where.querySelectorAll('.zrcpt-w-to-b').forEach(function (b) {
        b.addEventListener('click', function () { before().send(p.media_id, b.getAttribute('data-to')); });
      });
    }
    tg.innerHTML = tg.disabled ? esc(photoBarred(p)) : off
      ? '＋ Left out: tap to include'
      : '✓ Included: tap to leave out';
  }

  /* May this set go on the receipt? The server says so: not one whose photos are all on another receipt. */
  function setIsSelectable(s) {
    return !s || (s.selectable !== false);
  }
  function isIncluded(sessionId) {
    return includedSetIds.indexOf(sessionId) !== -1;
  }
  function setIncluded(sessionId, on) {
    var s = findSession(sessionId);
    if (on) {
      if (!setIsSelectable(s)) { return; }        // blocked/used — never include
      if (!isIncluded(sessionId)) { includedSetIds.push(sessionId); }
      // Photos from the library or uploaded ones, not both.
      if (photoData.length) {
        photoData = [];
        var thumbsEl = $('zrcpt-w-thumbs');
        if (thumbsEl) thumbsEl.innerHTML = '';
        updatePhotoCount();
      }
    } else {
      includedSetIds = includedSetIds.filter(function (id) { return id !== sessionId; });
    }
    updateGenerateState();
  }

  function selectSession(sessionId, isAuto) {
    selectedSessionId = sessionId;
    setPickerExpanded = false;   // Choosing a set collapses the rest

    // Opening a set puts it on the receipt, unless it cannot go there: then it opens to say why.
    var reviewed = findSession(sessionId);
    if (setIsSelectable(reviewed) && !isIncluded(sessionId)) { includedSetIds.push(sessionId); }

    renderSessions(mediaSessions);

    // Photos from the library or uploaded ones, not both.
    if (photoData.length) {
      photoData = [];
      var thumbsEl = $('zrcpt-w-thumbs');
      if (thumbsEl) thumbsEl.innerHTML = '';
      updatePhotoCount();
    }

    // The day it was taken is the date of the work, unless somebody typed another.
    var session = findSession(sessionId);
    if (session && session.date_input) {
      var dateInput = $('zrcpt-w-date');
      if (dateInput && (!dateInput.value || dateAutoFilled)) {
        dateInput.value = session.date_input;
        dateAutoFilled = true;
        var srcEl = $('zrcpt-w-date-source');
        if (srcEl) srcEl.textContent = '(from photo date)';
      }
    }

    updateGenerateState();

    if (!isAuto) {
      var detailsEl = $('zrcpt-w-details');
      if (detailsEl) detailsEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }

  function findSession(sessionId) {
    for (var i = 0; i < mediaSessions.length; i++) {
      if (mediaSessions[i].id === sessionId) return mediaSessions[i];
    }
    return null;
  }

  /* The sets that go on the receipt, in its order. */
  function includedSessions() {
    return includedSetIds.map(findSession).filter(Boolean);
  }

  /* Put a set one place earlier (-1) or later (1) on the receipt. */
  function moveSet(sessionId, by) {
    var from = includedSetIds.indexOf(sessionId);
    var to = from + by;
    if (from === -1 || to < 0 || to >= includedSetIds.length) { return; }
    includedSetIds.splice(from, 1);
    includedSetIds.splice(to, 0, sessionId);
    renderSessions(mediaSessions);
    updateGenerateState();
    var again = document.querySelector('.zrcpt-w-sess-move[data-sid="' + sessionId + '"][data-move="' + by + '"]');
    if (again && !again.disabled) { again.focus(); }
  }

  /* "Set 1 of 2 on the receipt", with a button up and one down: for a set on the receipt, when there are several. */
  function setOrderHTML(s) {
    var at = includedSetIds.indexOf(s.id);
    var n = includedSetIds.length;
    if (at === -1 || n < 2) { return ''; }
    function button(by, label, sign, off) {
      return '<button type="button" class="zrcpt-w-sess-move" data-sid="' + esc(s.id) + '" data-move="' + by + '" aria-label="' + esc(word(label)) + '" title="' + esc(word(label)) + '"' + (off ? ' disabled' : '') + '>' + sign + '</button>';
    }
    return '<div class="zrcpt-w-sess-order"><span>' + esc(word('set_place', { i: at + 1, n: n })) + '</span>'
      + button(-1, 'set_earlier', '↑', at === 0) + button(1, 'set_later', '↓', at === n - 1) + '</div>';
  }

  function selectedSessionMediaIds() {
    return selectedSessionPhotos().map(function (p) { return p.media_id; }).filter(Boolean);
  }

  // The photos of the work: { url, media_id, attachment_id }, those of the receipt's sets in the order they were put in,
  // without the ones left out or sent to Before; then those of a before set that were sent to After.
  function selectedSessionPhotos() {
    var out = [];
    includedSessions().forEach(function (s) {
      orderedSessionPhotos(s).forEach(function (p) {
        if (p && p.url && goesTo(p, 'after') === 'after') { out.push(p); }
      });
    });
    return out.concat(before() ? before().moved() : []);
  }

  /* An invoice file instead of a job found by lookup. */
  function openManual(forced) {
    manualMode = true;
    var manual = $('zrcpt-w-manual');
    if (manual) show(manual);
    updateGenerateState();
  }

  // The lookup gave no invoice: the person can upload the invoice itself (a picture or a PDF), and it is read. Offered
  // only where it can be read.
  function offerInvoiceUpload(box) {
    if (!box || !zrcptWidgetData.canRead) return;
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'zrcpt-w-lookup-link zrcpt-w-upload-instead';
    b.textContent = WORDS.upload_invoice || '';
    b.addEventListener('click', function () {
      clearLookup();
      openManual(true);
      show($('zrcpt-w-photoset'));
      show($('zrcpt-w-details'));
    });
    box.appendChild(b);
  }

  function closeManual() {
    manualMode = false;
    var manual = $('zrcpt-w-manual');
    if (manual) hide(manual);
    updateGenerateState();
  }

  function clearLookup() {
    lookupTurn++;
    photoTurn++;
    selectedLookup = null;
    selectedInvoices = [];
    includedSetIds = [];
    lookupInstallNotes = null;
    mediaSessions = [];
    selectedSessionId = null;
    photoExcluded = {};
    photoOrder = {};
    redoMode = false;
    setPickerExpanded = false;
    if (before()) { before().reset(false, 0); }
    closeLightbox();
    dateAutoFilled = false;

    hide($('zrcpt-w-lookup-confirmed'));
    hide($('zrcpt-w-lookup-nutshell'));
    hide($('zrcpt-w-photoset'));
    hide($('zrcpt-w-details'));
    var invSection = $('zrcpt-w-invoice-section');
    if (invSection) show(invSection);

    var sessionsEl = $('zrcpt-w-sessions');
    if (sessionsEl) sessionsEl.innerHTML = '';
    var libraryEl = $('zrcpt-w-library');
    if (libraryEl) hide(libraryEl);
    hide($('zrcpt-w-photoset-empty'));

    var cardsEl = $('zrcpt-w-lookup-cards');
    if (cardsEl) cardsEl.innerHTML = '';

    var errEl = $('zrcpt-w-lookup-error');
    if (errEl) { errEl.textContent = ''; hide(errEl); }

    closeManual();

    var srcEl = $('zrcpt-w-date-source');
    if (srcEl) srcEl.textContent = '';

    updateGenerateState();
  }

  /* ==================================================================
   * PHOTO UPLOAD
   * ================================================================== */

  function handlePhotoFiles(files) {
    for (var i = 0; i < files.length; i++) {
      processAndUpload(files[i]);
    }
  }

  function processAndUpload(file) {
    if (isHeic(file)) {
      convertHeicToJpeg(file)
        .then(function (jpgFile) { uploadPhoto(jpgFile); })
        .catch(function () { uploadPhoto(file); });
    } else {
      uploadPhoto(file);
    }
  }

  /* Send one photo to the shared library, with the customer it is of. Answers what the server said. */
  function sendPhoto(file) {
    var fd = new FormData();
    fd.append('action', 'zrcpt_upload_photo');
    fd.append('_nonce', zrcptWidgetData.nonce);
    fd.append('photo', file);
    if (selectedLookup) {
      fd.append('customer_name', selectedLookup.customer_name || '');
      fd.append('customer_id', selectedLookup.customer_id || '');
    }
    return fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return r.json(); });
  }

  function uploadPhoto(file) {
    var idx = photoData.length;
    var obj = { url: null, id: null, thumb: null, el: null };
    photoData.push(obj);
    updatePhotoCount();
    updateGenerateState();

    var thumbsEl = $('zrcpt-w-thumbs');
    if (!thumbsEl) return;

    var thumbEl = document.createElement('div');
    thumbEl.className = 'zrcpt-w-thumb loading';
    thumbEl.innerHTML = '<img src="data:image/gif;base64,R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==" alt="Uploading…" />';
    thumbsEl.appendChild(thumbEl);
    obj.el = thumbEl;

    if (file.type && file.type.startsWith('image/')) {
      var reader = new FileReader();
      reader.onload = function (e) {
        var img = thumbEl.querySelector('img');
        if (img) img.src = e.target.result;
      };
      reader.readAsDataURL(file);
    }

    uploading++;
    updateGenerateState();

    sendPhoto(file)
      .then(function (res) {
        uploading--;
        updateGenerateState();

        if (res.success) {
          obj.url = res.data.url;
          obj.id = res.data.id;
          obj.thumb = res.data.thumbnail || res.data.url;
          // its row in the shared library, or 0
          obj.libraryId = res.data.library_id || 0;

          thumbEl.className = 'zrcpt-w-thumb';
          var imgEl = thumbEl.querySelector('img');
          if (imgEl) imgEl.src = obj.thumb;

          var rmBtn = document.createElement('button');
          rmBtn.className = 'zrcpt-w-thumb-rm';
          rmBtn.type = 'button';
          rmBtn.innerHTML = '&times;';
          rmBtn.addEventListener('click', function () {
            photoData.splice(photoData.indexOf(obj), 1);
            thumbEl.remove();
            updatePhotoCount();
            updateGenerateState();
          });
          thumbEl.appendChild(rmBtn);

          updatePhotoCount();
        } else {
          thumbEl.className = 'zrcpt-w-thumb error';
          var imgEl = thumbEl.querySelector('img');
          if (imgEl) imgEl.alt = 'Upload failed';
          thumbEl.title = (res.data && typeof res.data === 'string') ? res.data : 'Upload failed; tap to dismiss';
          thumbEl.style.cursor = 'pointer';
          thumbEl.addEventListener('click', function () {
            thumbEl.remove();
            var idx = photoData.indexOf(obj);
            if (idx > -1) photoData.splice(idx, 1);
            updatePhotoCount();
            updateGenerateState();
          });
          console.error('ZRCPT photo upload failed:', res);
          updatePhotoCount();
        }
      })
      .catch(function (err) {
        uploading--;
        thumbEl.className = 'zrcpt-w-thumb error';
        thumbEl.title = 'Network error; tap to dismiss';
        thumbEl.style.cursor = 'pointer';
        thumbEl.addEventListener('click', function () {
          thumbEl.remove();
          var idx = photoData.indexOf(obj);
          if (idx > -1) photoData.splice(idx, 1);
          updatePhotoCount();
          updateGenerateState();
        });
        console.error('ZRCPT photo upload network error:', err);
        updatePhotoCount();
        updateGenerateState();
      });
  }

  function updatePhotoCount() {
    var countEl = $('zrcpt-w-photo-count');
    var ready = photoData.filter(function (p) { return p.url; }).length;
    if (countEl) {
      if (ready === 0 && uploading === 0) {
        countEl.textContent = '';
        countEl.classList.remove('uploading');
      } else if (uploading > 0) {
        countEl.textContent = ready + ' photo' + (ready !== 1 ? 's' : '') + ' ready · ' + uploading + ' uploading…';
        countEl.classList.add('uploading');
      } else {
        countEl.textContent = ready + ' photo' + (ready !== 1 ? 's' : '') + ' ready ✔';
        countEl.classList.remove('uploading');
      }
    }
    // The tick for "these are the photos I want" shows once a photo is up, says how many
    // there are, and is off again when that changes.
    var wrap = $('zrcpt-w-upload-confirm-wrap');
    var chk = $('zrcpt-w-upload-confirm');
    var txt = $('zrcpt-w-upload-confirm-text');
    if (wrap) {
      if (ready > 0) {
        wrap.style.display = '';
        if (txt) txt.textContent = (ready !== 1 ? 'These ' + ready + ' photos are the ones' : 'This photo is the one') + ' I want to use for this receipt.';
      } else {
        wrap.style.display = 'none';
        if (chk) chk.checked = false;
        uploadConfirmed = false;
      }
    }
  }

  /* Did somebody tick that this receipt is made without photos? */
  function withoutPhotos() {
    var box = $('zrcpt-w-no-photos');
    return !!(box && box.checked);
  }

  function updateGenerateState() {
    var btn = $('zrcpt-w-generate');
    if (!btn) return;

    var readyPhotos = photoData.filter(function (p) { return p.url; }).length;
    var hasLibraryPhotos = includedSetIds.length > 0 && selectedSessionMediaIds().length > 0;
    var usingUpload = readyPhotos > 0;
    var hasPhotos = hasLibraryPhotos || usingUpload;

    // The job, or an invoice file.
    var hasSource = selectedLookup || invoiceFile;

    // Generate shows once there is one.
    if (hasSource || manualMode) {
      btn.style.display = '';
    } else {
      btn.style.display = 'none';
    }

    // Making a receipt again is said on the button. Only its text changes, not its picture.
    var wantLabel = redoMode ? 'Redo Receipt (same link)' : 'Generate Receipt';
    if (btn.getAttribute('data-label') !== wantLabel) {
      btn.setAttribute('data-label', wantLabel);
      var icon = btn.querySelector('svg');
      btn.textContent = '';
      if (icon) btn.appendChild(icon);
      btn.appendChild(document.createTextNode(' ' + wantLabel));
      btn.classList.toggle('zrcpt-w-btn-redo', redoMode);
    }

    // Where the business allows a receipt without photos: a box for it, shown and kept only while none is chosen.
    var bareWrap = $('zrcpt-w-no-photos-wrap');
    if (bareWrap) {
      bareWrap.style.display = hasSource && !hasPhotos && !uploading ? '' : 'none';
      if (hasPhotos || uploading || !hasSource) { $('zrcpt-w-no-photos').checked = false; }
    }

    // Uploaded photos need their tick; those of a set were chosen one by one.
    var confirmOk = hasLibraryPhotos || !usingUpload || uploadConfirmed;
    btn.disabled = uploading > 0 || (before() && before().busy()) || (!hasPhotos && !withoutPhotos()) || !hasSource || !confirmOk;
  }

  /* ==================================================================
   * VIEW MANAGEMENT
   * ================================================================== */

  // The answer is much shorter than the form. While they change places the panel keeps its
  // height, or everything below it on the dashboard would jump.
  function pinStageHeight() {
    var panel = $('zrcpt-w-tab-input');
    if (!panel) return;
    var h = panel.offsetHeight;
    if (h > 0) panel.style.minHeight = h + 'px';
  }
  function releaseStageHeight() {
    var panel = $('zrcpt-w-tab-input');
    if (panel) panel.style.minHeight = '';
  }

  function showInputView() {
    releaseStageHeight();
    var inputEl = $('zrcpt-w-input');
    if (inputEl) { inputEl.style.opacity = ''; inputEl.style.pointerEvents = ''; }
    show($('zrcpt-w-input'));
    hide($('zrcpt-w-status'));
    hide($('zrcpt-w-success'));
    hide($('zrcpt-w-error'));
  }

  function showStatusView() {
    // The form stays, with this over it.
    var inputEl = $('zrcpt-w-input');
    if (inputEl) {
      inputEl.style.opacity = '0.15';
      inputEl.style.pointerEvents = 'none';
    }
    show($('zrcpt-w-status'));
    hide($('zrcpt-w-success'));
    hide($('zrcpt-w-error'));

    var statusEl = $('zrcpt-w-status');
    if (statusEl) statusEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }

  /* Scroll to the answer, and only then let the panel take its own height: what gets
   * shorter is below what the person is looking at. */
  function landOnResultCard() {
    var panel = $('zrcpt-w-tab-input');
    if (!panel) { return; }
    requestAnimationFrame(function () {
      try {
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      } catch (e) {
        panel.scrollIntoView();
      }
      setTimeout(releaseStageHeight, 900);
    });
  }

  function showSuccessView(data) {
    pinStageHeight(); // hold the widget's height so the page below doesn't jump
    var inputEl = $('zrcpt-w-input');
    if (inputEl) { inputEl.style.opacity = ''; inputEl.style.pointerEvents = ''; }
    hide($('zrcpt-w-input'));
    hide($('zrcpt-w-status'));
    show($('zrcpt-w-success'));
    hide($('zrcpt-w-error'));
    landOnResultCard(); // Take the user TO the confirmation

    var addrEl = $('zrcpt-w-res-address');
    var dateEl = $('zrcpt-w-res-date');
    var unitsEl = $('zrcpt-w-res-units');
    var photosEl = $('zrcpt-w-res-photos');
    var linkEl = $('zrcpt-w-view-link');
    var fbEl = $('zrcpt-w-res-fb');
    var fbTextEl = $('zrcpt-w-res-fb-text');

    if (addrEl) addrEl.textContent = data.address || '--';
    if (dateEl) dateEl.textContent = data.install_date || '--';
    if (unitsEl) unitsEl.textContent = data.units_text || '--';
    if (photosEl) photosEl.textContent = data.photo_count || '0';
    var materialEl = $('zrcpt-w-res-material');
    if (materialEl) {
      materialEl.querySelector('span').textContent = (data.materials || []).join(' \u00B7 ');
      if ((data.materials || []).length) { show(materialEl); } else { hide(materialEl); }
    }
    if (linkEl) linkEl.href = data.permalink || '#';

    // A new receipt or one made again, and what comes next: nothing was emailed yet.
    var titleEl = document.querySelector('.zrcpt-w-success-title');
    if (titleEl) {
      titleEl.textContent = data.updated ? 'Receipt Updated' : 'Receipt Generated';
    }
    var nextEl = $('zrcpt-w-res-next');
    if (!nextEl) {
      nextEl = document.createElement('div');
      nextEl.id = 'zrcpt-w-res-next';
      nextEl.className = 'zrcpt-w-res-next';
      var panel = document.querySelector('.zrcpt-w-success-panel');
      var anchorBtn = $('zrcpt-w-view-link');
      if (panel && anchorBtn) panel.insertBefore(nextEl, anchorBtn);
    }
    if (nextEl) {
      var prevSent = data.state && data.state.prev_sent_at ? data.state.prev_sent_at : '';
      var lines = '';
      if (data.updated) {
        lines += '<div class="zrcpt-w-res-next-line">\u21bb This <strong>replaced the existing receipt</strong>: same link the customer already has.</div>';
      }
      lines += '<div class="zrcpt-w-res-next-line">\u2709 <strong>No email has been sent.</strong> Review &amp; approve the receipt, then send it from History.'
        + (prevSent ? ' (Previously sent ' + esc(prevSent) + '; it needs a fresh approval before it can be re-sent.)' : '')
        + '</div>';
      // what to check before approving: the server says it, and never guesses
      (data.warnings || []).forEach(function (w) {
        lines += '<div class="zrcpt-w-res-next-line zrcpt-w-res-warn">\u26A0 ' + esc(String(w)) + '</div>';
      });
      nextEl.innerHTML = lines;
      show(nextEl);
    }
    var reviewBtn = $('zrcpt-w-review-now');
    if (!reviewBtn) {
      reviewBtn = document.createElement('button');
      reviewBtn.id = 'zrcpt-w-review-now';
      reviewBtn.type = 'button';
      reviewBtn.className = 'zrcpt-w-btn zrcpt-w-btn-primary zrcpt-w-btn-full';
      var panel2 = document.querySelector('.zrcpt-w-success-panel');
      var anchorBtn2 = $('zrcpt-w-view-link');
      if (panel2 && anchorBtn2) panel2.insertBefore(reviewBtn, anchorBtn2);
    }
    if (reviewBtn) {
      reviewBtn.textContent = 'Review & approve now \u2192';
      reviewBtn.onclick = function () {
        if (data.post_id) openApproveModal(parseInt(data.post_id, 10));
      };
    }
    if (linkEl) {
      linkEl.classList.remove('zrcpt-w-btn-primary');
      linkEl.classList.add('zrcpt-w-btn-secondary');
      linkEl.style.marginTop = '8px';
    }

    if (fbEl && fbTextEl) {
      if (data.fb_linked) {
        fbTextEl.textContent = '\u2713 Linked to ' + (data.fb_doc_type || 'document') + ' #' + (data.fb_doc_number || '?');
        show(fbEl);
      } else if (data.fb_error) {
        fbTextEl.textContent = data.fb_error;
        show(fbEl);
      }
    }
  }

  function showErrorView(data) {
    pinStageHeight(); // hold the widget's height so the page below doesn't jump
    var inputEl = $('zrcpt-w-input');
    if (inputEl) { inputEl.style.opacity = ''; inputEl.style.pointerEvents = ''; }
    hide($('zrcpt-w-input'));
    hide($('zrcpt-w-status'));
    hide($('zrcpt-w-success'));
    show($('zrcpt-w-error'));
    landOnResultCard(); // Same landing for the error card

    var msgEl = $('zrcpt-w-error-msg');
    if (msgEl) {
      msgEl.textContent = typeof data === 'string' ? data : (data.message || 'Something went wrong.');
    }
  }

  function resetForm() {
    invoiceFile = null;
    photoData = [];
    uploading = 0;
    uploadConfirmed = false;
    selectedLookup = null;
    lookupInstallNotes = null;
    mediaSessions = [];
    selectedSessionId = null;
    photoExcluded = {};
    photoOrder = {};
    redoMode = false;
    setPickerExpanded = false;
    dateAutoFilled = false;

    var thumbsEl = $('zrcpt-w-thumbs');
    if (thumbsEl) thumbsEl.innerHTML = '';

    var invNameEl = $('zrcpt-w-invoice-name');
    if (invNameEl) invNameEl.textContent = '';

    var countEl = $('zrcpt-w-photo-count');
    if (countEl) countEl.textContent = '';

    // No date: it comes from the photos.
    var dateInput = $('zrcpt-w-date');
    if (dateInput) dateInput.value = '';
    var srcEl = $('zrcpt-w-date-source');
    if (srcEl) srcEl.textContent = '';

    var linkInput = $('zrcpt-w-link');
    if (linkInput) linkInput.value = '';

    var lookupInput = $('zrcpt-w-lookup-input');
    if (lookupInput) lookupInput.value = '';

    clearLookup(); // also hides photoset/details/manual and resets the toggle
    materialStart();

    hide($('zrcpt-w-res-fb'));

    updateGenerateState();
    showInputView();

    var lookupEl = $('zrcpt-w-lookup-input');
    if (lookupEl) setTimeout(function () { lookupEl.focus(); }, 60);
  }

  /* ==================================================================
   * GENERATE RECEIPT
   * ================================================================== */

  /* The grade and colour of a material, where the business has any: '' is Auto, and the server reads it from the job. */
  function materialFields() {
    return Array.prototype.slice.call(document.querySelectorAll('#zrcpt-widget [data-zrcpt-material] select'));
  }

  /* A second grade is asked for only once a first one is picked. */
  function materialShow() {
    document.querySelectorAll('#zrcpt-widget [data-zrcpt-material]').forEach(function (box) {
      var grade = box.querySelector('[data-pick="grade"]');
      var also = box.querySelector('[data-pick="also"]');
      if (!also) return;
      if (!grade.value || also.value === grade.value) also.value = '';
      also.querySelectorAll('option').forEach(function (o) { o.disabled = !!o.value && o.value === grade.value; });
      also.closest('label').style.display = grade.value ? '' : 'none';
    });
  }

  /* What was picked for the receipt these invoices have already, or Auto. */
  function materialStart(picked) {
    materialFields().forEach(function (f) {
      var box = f.closest('[data-zrcpt-material]');
      var mine = (picked || {})[box.getAttribute('data-zrcpt-material')] || {};
      f.value = mine[f.getAttribute('data-pick')] || '';
      if (f.selectedIndex < 0) f.value = '';   // it is no longer among the choices
    });
    materialShow();
  }

  function generateReceipt() {
    if (!invoiceFile && !selectedLookup) {
      var errHint = $('zrcpt-w-lookup-error');
      if (errHint) {
        errHint.textContent = 'Find the job first (or upload an invoice file).';
        show(errHint);
      }
      return;
    }

    var dateVal = ($('zrcpt-w-date') || {}).value || '';
    if (!dateVal) {
      var dateInput = $('zrcpt-w-date');
      if (dateInput) {
        dateInput.classList.add('zrcpt-w-input-error');
        setTimeout(function () { dateInput.classList.remove('zrcpt-w-input-error'); }, 3000);
        // Without photos nothing filled it in: say so beside it, and go there.
        if ($('zrcpt-w-date-source')) { $('zrcpt-w-date-source').textContent = word('date_needed'); }
        dateInput.focus();
      }
      return;
    }

    // Photos of the sets, or uploaded ones.
    var libraryPhotos = includedSetIds.length ? selectedSessionPhotos() : [];
    var readyPhotos = photoData.filter(function (p) { return p.url; });

    if (!libraryPhotos.length && !readyPhotos.length && !withoutPhotos()) {
      var emptyEl = $('zrcpt-w-photoset-empty');
      if (mediaSessions.length) {
        var hintEl = $('zrcpt-w-photoset-hint');
        if (hintEl) {
          hintEl.textContent = '\u26A0 Pick a photo set above (or upload photos).';
        }
      } else if (emptyEl) {
        emptyEl.textContent = 'Add at least one photo: pick a set from your library or upload below.';
        show(emptyEl);
      }
      return;
    }

    var fd = new FormData();
    fd.append('action', 'zrcpt_generate');
    fd.append('_nonce', zrcptWidgetData.nonce);
    fd.append('install_date', dateVal);
    fd.append('invoice_url', ($('zrcpt-w-link') || {}).value || '');
    materialFields().forEach(function (f) { fd.append(f.name, f.value); });

    // Uploaded photos go with their attachment id: they are filed under the receipt.
    var photoPayload = readyPhotos.map(function (p) {
      return { url: p.url, id: p.id };
    }).concat(libraryPhotos.map(function (p) {
      // A photo of the library goes with its attachment id and library: true: it stays where it is.
      return { url: p.url, id: (p.attachment_id || 0), library: true };
    }));
    fd.append('photo_data', JSON.stringify(photoPayload));
    if (!photoPayload.length) { fd.append('no_photos', '1'); }
    if (before() && selectedLookup) { before().payload(fd); }
    if (window.ZRCPTHouses) { fd.append('vouched_media_ids', JSON.stringify(window.ZRCPTHouses.vouched())); }

    // The job found by lookup: all its invoices' lines and numbers, with the first one's customer.
    if (selectedLookup) {
      var setInvoices = (selectedInvoices && selectedInvoices.length) ? selectedInvoices : [ selectedLookup ];

      var mergedLines = [];
      setInvoices.forEach(function (inv) {
        (inv.lines || []).forEach(function (ln) { mergedLines.push(ln); });
      });

      fd.append('lookup_data', JSON.stringify({
        type: selectedLookup.type,
        number: selectedLookup.number,
        customer_id: selectedLookup.customer_id,
        customer_name: selectedLookup.customer_name,
        reference: selectedLookup.reference || '',
        invoice_url: selectedLookup.invoice_url || '',
        lines: mergedLines,
        customer_detail: selectedLookup.customer_detail || {},
      }));

      fd.append('invoice_numbers', JSON.stringify(
        setInvoices.map(function (inv) { return String(inv.number); })
      ));
      fd.append('invoice_set', JSON.stringify(
        setInvoices.map(function (inv) {
          return { number: String(inv.number), type: inv.type, url: inv.invoice_url || '' };
        })
      ));

      if (lookupInstallNotes && lookupInstallNotes.length) {
        fd.append('install_notes', JSON.stringify(lookupInstallNotes));
      }
    }

    if (invoiceFile) {
      fd.append('invoice_file', invoiceFile);
    }

    showStatusView();
    startSteps();

    var genBtn = $('zrcpt-w-generate');
    if (genBtn) genBtn.disabled = true;

    fetch(zrcptWidgetData.ajaxurl, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        stopSteps();
        if (res.success) {
          showSuccessView(res.data);
          loadHistory();
        } else {
          showErrorView(res.data || 'Unknown error.');
          askAgain(res.data);
        }
      })
      .catch(function (err) {
        stopSteps();
        showErrorView('Network error: ' + (err.message || 'Please try again.'));
      })
      .finally(function () {
        if (genBtn) genBtn.disabled = false;
      });
  }

  /* ==================================================================
   * HISTORY TAB
   * ================================================================== */

  function loadHistory() {
    if (PV) {   // its own test receipts, and nothing else
      if (tests()) tests().history($('zrcpt-w-recent'));
      return;
    }
    var fd = new FormData();
    fd.append('action', 'zrcpt_widget_stats');
    fd.append('nonce', zrcptWidgetData.nonce);

    fetch(zrcptWidgetData.ajaxurl, {
      method: 'POST',
      body: fd,
      credentials: 'same-origin'
    })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (!res.success) return;
        var d = res.data;

        var totalEl = $('zrcpt-w-total');
        var monthEl = $('zrcpt-w-month');
        var latestEl = $('zrcpt-w-latest');

        if (totalEl) totalEl.textContent = d.total || '0';
        if (monthEl) monthEl.textContent = d.this_month || '0';
        if (latestEl) latestEl.textContent = d.latest_date || '\u2013';

        var recentEl = $('zrcpt-w-recent');
        if (!recentEl) return;

        if (!d.recent || d.recent.length === 0) {
          recentEl.innerHTML = '<div class="zrcpt-w-empty">No receipts yet. Generate your first one!</div>';
          if (PV_ADMIN && tests()) tests().adminList(recentEl);
          return;
        }

        var html = '';
        d.recent.forEach(function (item) {
          var displayTitle = item.address || item.title || 'Receipt';

          // Sent, approved, made again after it was sent, or not approved yet.
          var badge = '';
          if (item.sent) {
            badge = '<span class="zrcpt-w-badge zrcpt-w-badge-sent">Sent</span>';
          } else if (item.approved) {
            badge = '<span class="zrcpt-w-badge zrcpt-w-badge-approved">Approved</span>';
          } else if (item.prev_sent_at) {
            badge = '<span class="zrcpt-w-badge zrcpt-w-badge-redone">Redone: approve &amp; re-send</span>';
          } else {
            badge = '<span class="zrcpt-w-badge zrcpt-w-badge-draft">Needs approval</span>';
          }

          var sub = esc(item.date);
          if (item.sent && item.sent_at) {
            sub += ' \u00b7 Sent ' + esc(item.sent_at);
          } else if (item.approved && item.approved_by) {
            sub += ' \u00b7 Approved by ' + esc(item.approved_by);
          } else if (item.prev_sent_at) {
            sub += ' \u00b7 Previously sent ' + esc(item.prev_sent_at) + '; this redo has NOT gone out yet';
          }

          var action;
          if (item.sent) {
            action = '<button type="button" class="zrcpt-w-item-action zrcpt-w-item-action-ghost" data-act="review" data-id="' + item.id + '">View</button>';
          } else if (item.approved) {
            action = '<button type="button" class="zrcpt-w-item-action zrcpt-w-item-action-send" data-act="review" data-id="' + item.id + '">Send via email</button>';
          } else {
            action = '<button type="button" class="zrcpt-w-item-action zrcpt-w-item-action-approve" data-act="review" data-id="' + item.id + '">Review &amp; approve</button>';
          }

          // The receipt's link, to open or copy. Never the customer's email address.
          var linkRow = '';
          if (item.permalink) {
            linkRow = '<div class="zrcpt-w-item-link">'
              + '<a href="' + esc(item.permalink) + '" target="_blank" rel="noopener" class="zrcpt-w-item-link-a" title="' + esc(item.permalink) + '">'
              + '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/></svg>'
              + '<span class="zrcpt-w-item-link-text">' + esc(item.permalink) + '</span>'
              + '</a>'
              + '<button type="button" class="zrcpt-w-item-copy" data-copy="' + esc(item.permalink) + '" title="Copy link" aria-label="Copy receipt link">'
              + '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>'
              + '<span class="zrcpt-w-item-copy-label">Copy</span>'
              + '</button>'
              + '</div>';
          }

          // An open deletion request, with its reason. An administrator deletes; everyone else asks.
          var isAdmin = !!zrcptWidgetData.isAdmin;
          var delReqRow = '';
          var delBtn = '';
          if (item.del_req) {
            badge += ' <span class="zrcpt-w-badge zrcpt-w-badge-delreq">Deletion requested</span>';
            delReqRow = '<div class="zrcpt-w-delreq-line">🗑 Deletion requested by ' + esc(item.del_req.by_name)
              + (item.del_req.at ? ' on ' + esc(item.del_req.at) : '')
              + ': “' + esc(item.del_req.reason) + '”'
              + ((item.del_req.mine || isAdmin)
                  ? ' <button type="button" class="zrcpt-w-delreq-cancel" data-id="' + item.id + '">Cancel request</button>'
                  : '')
              + (isAdmin ? ' <span class="zrcpt-w-delreq-adminhint">Approve it from wp-admin → Manage Receipts (or Delete here).</span>' : '')
              + '</div>';
          }
          if (isAdmin) {
            delBtn = '<button type="button" class="zrcpt-w-item-del" data-id="' + item.id + '" title="Delete this receipt (moves to Trash; restorable in wp-admin)">Delete</button>';
          } else if (!item.del_req) {
            delBtn = '<button type="button" class="zrcpt-w-item-reqdel" data-id="' + item.id + '">Request deletion</button>';
          }

          html += '<div class="zrcpt-w-item" data-item-id="' + item.id + '">'
            + '  <div class="zrcpt-w-item-icon">'
            + '    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">'
            + '      <path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/>'
            + '      <path d="M14 8H8"/><path d="M16 12H8"/><path d="M13 16H8"/>'
            + '    </svg>'
            + '  </div>'
            + '  <div class="zrcpt-w-item-info">'
            + '    <div class="zrcpt-w-item-title">' + esc(displayTitle) + ' ' + badge + '</div>'
            + '    <div class="zrcpt-w-item-meta">' + sub + '</div>'
            + '         ' + linkRow
            + '         ' + delReqRow
            + '    <div class="zrcpt-w-delreq-form" data-role="delreq-form" style="display:none;"></div>'
            + '  </div>'
            + '  <div class="zrcpt-w-item-actions">' + action + delBtn + '</div>'
            + '</div>';
        });

        recentEl.innerHTML = html;

        recentEl.querySelectorAll('.zrcpt-w-item-action[data-act="review"]').forEach(function (btn) {
          btn.addEventListener('click', function () {
            openApproveModal(parseInt(btn.getAttribute('data-id'), 10));
          });
        });

        recentEl.querySelectorAll('.zrcpt-w-item-copy').forEach(function (btn) {
          btn.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            copyTextToClipboard(btn.getAttribute('data-copy'), btn);
          });
        });

        recentEl.querySelectorAll('.zrcpt-w-item-del').forEach(function (btn) {
          btn.addEventListener('click', function () {
            adminDeleteReceipt(parseInt(btn.getAttribute('data-id'), 10), btn);
          });
        });
        recentEl.querySelectorAll('.zrcpt-w-item-reqdel').forEach(function (btn) {
          btn.addEventListener('click', function () {
            openDeletionRequestForm(parseInt(btn.getAttribute('data-id'), 10));
          });
        });
        recentEl.querySelectorAll('.zrcpt-w-delreq-cancel').forEach(function (btn) {
          btn.addEventListener('click', function () {
            cancelDeletionRequest(parseInt(btn.getAttribute('data-id'), 10), btn);
          });
        });

        // the account's test receipts, for its administrator, below the real ones
        if (PV_ADMIN && tests()) tests().adminList(recentEl);
      })
      .catch(function () {
        var recentEl = $('zrcpt-w-recent');
        if (recentEl) {
          recentEl.innerHTML = '<div class="zrcpt-w-empty">Could not load receipts.</div>';
        }
      });
  }

  /* ==================================================================
    * DELETION
    * An administrator deletes a receipt (to the Trash; its link stops at once).
    * Everyone else asks for it, with a reason; an administrator decides in wp-admin,
    * and whoever asked can take the request back.
   * ================================================================== */

  function historyItemEl(postId) {
    return document.querySelector('.zrcpt-w-item[data-item-id="' + postId + '"]');
  }

  // A line under a row of History.
  function setItemNote(itemEl, text, kind) {
    if (!itemEl) return;
    var note = itemEl.querySelector('[data-role="row-note"]');
    if (!note) {
      note = document.createElement('div');
      note.setAttribute('data-role', 'row-note');
      note.className = 'zrcpt-w-item-note';
      var info = itemEl.querySelector('.zrcpt-w-item-info');
      if (info) info.appendChild(note);
    }
    note.className = 'zrcpt-w-item-note' + (kind ? ' zrcpt-w-item-note-' + kind : '');
    note.textContent = text || '';
    note.style.display = text ? '' : 'none';
  }

  function adminDeleteReceipt(postId, btn) {
    if (!postId) return;
    if (!window.confirm('Delete this receipt?\n\nIts customer link stops working immediately. It moves to Trash and can be restored from wp-admin → Manage Receipts.')) {
      return;
    }
    if (btn) { btn.disabled = true; btn.textContent = 'Deleting…'; }
    var fd = new FormData();
    fd.append('action', 'zrcpt_admin_delete_receipt');
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', postId);
    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res && res.success) {
          loadHistory(); // the trashed receipt drops out of the list
        } else {
          if (btn) { btn.disabled = false; btn.textContent = 'Delete'; }
          setItemNote(historyItemEl(postId), (res && res.data && res.data.message) || 'Could not delete the receipt.', 'err');
        }
      })
      .catch(function () {
        if (btn) { btn.disabled = false; btn.textContent = 'Delete'; }
        setItemNote(historyItemEl(postId), 'Network error: the receipt was NOT deleted.', 'err');
      });
  }

  function openDeletionRequestForm(postId) {
    var itemEl = historyItemEl(postId);
    if (!itemEl) return;
    var wrap = itemEl.querySelector('[data-role="delreq-form"]');
    if (!wrap) return;
    if (wrap.style.display !== 'none') { wrap.style.display = 'none'; wrap.innerHTML = ''; return; }

    wrap.innerHTML =
        '<div class="zrcpt-w-delreq-form-title">Ask the admin to delete this receipt</div>'
      + '<textarea class="zrcpt-w-delreq-reason" rows="3" maxlength="500" placeholder="Why should this receipt be deleted? (required; the admin sees this)"></textarea>'
      + '<div class="zrcpt-w-delreq-form-btns">'
      + '  <button type="button" class="zrcpt-w-delreq-send">Send request to admin</button>'
      + '  <button type="button" class="zrcpt-w-delreq-dismiss">Never mind</button>'
      + '</div>';
    wrap.style.display = '';

    var ta = wrap.querySelector('.zrcpt-w-delreq-reason');
    if (ta) setTimeout(function () { ta.focus(); }, 40);

    wrap.querySelector('.zrcpt-w-delreq-dismiss').addEventListener('click', function () {
      wrap.style.display = 'none';
      wrap.innerHTML = '';
    });
    wrap.querySelector('.zrcpt-w-delreq-send').addEventListener('click', function () {
      var reason = ta ? ta.value.replace(/^\s+|\s+$/g, '') : '';
      if (reason.length < 5) {
        setItemNote(itemEl, 'Please give a short reason (at least 5 characters); the admin needs it to decide.', 'err');
        if (ta) ta.focus();
        return;
      }
      var sendBtn = wrap.querySelector('.zrcpt-w-delreq-send');
      if (sendBtn) { sendBtn.disabled = true; sendBtn.textContent = 'Sending…'; }
      var fd = new FormData();
      fd.append('action', 'zrcpt_request_deletion');
      fd.append('nonce', zrcptWidgetData.nonce);
      fd.append('post_id', postId);
      fd.append('reason', reason);
      fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (res) {
          if (res && res.success) {
            loadHistory(); // row re-renders with the "Deletion requested" state
          } else {
            if (sendBtn) { sendBtn.disabled = false; sendBtn.textContent = 'Send request to admin'; }
            setItemNote(itemEl, (res && res.data && res.data.message) || 'Could not send the request.', 'err');
          }
        })
        .catch(function () {
          if (sendBtn) { sendBtn.disabled = false; sendBtn.textContent = 'Send request to admin'; }
          setItemNote(itemEl, 'Network error: the request was NOT sent.', 'err');
        });
    });
  }

  function cancelDeletionRequest(postId, btn) {
    if (!postId) return;
    if (btn) { btn.disabled = true; btn.textContent = 'Cancelling…'; }
    var fd = new FormData();
    fd.append('action', 'zrcpt_cancel_delete_request');
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', postId);
    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (res && res.success) {
          loadHistory();
        } else {
          if (btn) { btn.disabled = false; btn.textContent = 'Cancel request'; }
          setItemNote(historyItemEl(postId), (res && res.data && res.data.message) || 'Could not cancel the request.', 'err');
        }
      })
      .catch(function () {
        if (btn) { btn.disabled = false; btn.textContent = 'Cancel request'; }
        setItemNote(historyItemEl(postId), 'Network error: the request still stands.', 'err');
      });
  }

  /* ==================================================================
   * APPROVE & SEND MODAL
    * The person scrolls through the whole receipt and ticks a box before Approve
    * works. Sending is a step of its own, after it. The approval is for exactly the
    * page that was shown (its SHA-256): a page that changes needs a new one.
   * ================================================================== */

  var approveState = {
    postId: null,
    htmlHash: null,      // sha256 of the previewed receipt HTML
    scrolledToEnd: false,
    approved: false,
    canSend: false,
    busy: false,
    photos: [],          // Receipt photo URLs (for the remove grid)
    removeBusy: false,   // A removal request is in flight
    reorderBusy: false,  // a reorder request is in flight
    rawOf: {}            // a photo's address as shown => its address in the stored page (photo_raw)
  };

  // The preview shows display_html, where a photo loads through the receipt's own link. Removing and reordering name a
  // photo by its address in the STORED page, which is what the server compares: this gives it back.
  function storedAddress(img) {
    var shown = img ? (img.getAttribute('src') || '') : '';
    return Object.prototype.hasOwnProperty.call(approveState.rawOf, shown) ? String(approveState.rawOf[shown]) : shown;
  }
  function photoMap(d) {
    var m = d && d.photo_raw;
    return (m && typeof m === 'object' && !Array.isArray(m)) ? m : {};
  }

  // The SHA-256 of the page that was shown, or '' where this browser has none (a page without https).
  function sha256Hex(str) {
    try {
      if (window.crypto && window.crypto.subtle && window.TextEncoder) {
        var data = new TextEncoder().encode(str);
        return window.crypto.subtle.digest('SHA-256', data).then(function (buf) {
          var bytes = new Uint8Array(buf);
          var hex = '';
          for (var i = 0; i < bytes.length; i++) {
            hex += bytes[i].toString(16).padStart(2, '0');
          }
          return hex;
        });
      }
    } catch (e) { /* fall through */ }
    return Promise.resolve('');
  }

  function modalEl(id) { return document.getElementById(id); }

  function setModalMsg(text, kind) {
    var el = modalEl('zrcpt-w-modal-msg');
    if (!el) return;
    if (!text) { el.style.display = 'none'; el.textContent = ''; return; }
    el.textContent = text;
    el.className = 'zrcpt-w-modal-msg' + (kind ? ' zrcpt-w-modal-msg-' + kind : '');
    el.style.display = '';
  }

  /* ==================================================================
    * TAKING A PHOTO OFF A RECEIPT
    * Each photo in the preview gets an × (the preview is this site's own page, so
    * it can be reached). It asks first; then the server changes the receipt, the
    * preview shows the new page, and that needs its own approval.
   * ================================================================== */

  // The photo the dialog is about.
  var pendingRemoveUrl = null;

  // Put an × and a grip on every photo of the preview; none once the receipt is approved.
  function injectPhotoRemovers(doc) {
    if (!doc || !doc.body) return;

    // A receipt's own photo viewer must not open in here: it would cover the preview, and the
    // button that closes it can lie outside.
    try {
      var w = doc.defaultView;
      if (w) {
        w.openLightbox = function () {};
        w.closeLightbox = function () {};
      }
    } catch (e) { /* no-op */ }
    try {
      doc.querySelectorAll('[onclick]').forEach(function (el) {
        var oc = el.getAttribute('onclick') || '';
        if (/lightbox/i.test(oc)) { el.removeAttribute('onclick'); }
      });
    } catch (e) { /* no-op */ }

    if (approveState.approved || PV) return;  // locked: no removal UI (a test receipt is made again instead)

    if (!doc.getElementById('zrcpt-rm-style')) {
      var brand = '';   // the theme's colour, which the receipt's own page does not have
      try { brand = window.getComputedStyle(document.documentElement).getPropertyValue('--sys-brand').trim(); } catch (e) { /* below */ }
      if (!/^#[0-9a-f]{3,8}$/i.test(brand)) brand = '#5150D6';
      var st = doc.createElement('style');
      st.id = 'zrcpt-rm-style';
      st.textContent =
        // However it was written, a receipt's own photo viewer stays shut.
        '#lightbox,.lightbox,[id*="lightbox" i],[class*="lightbox" i]{display:none !important;}' +
        '.gallery-item{position:relative;cursor:grab;-webkit-user-select:none;user-select:none;' +
        'touch-action:none;transition:opacity .15s ease,transform .15s ease,box-shadow .15s ease;}' +
        '.gallery-item img{pointer-events:none;-webkit-user-drag:none;user-drag:none;}' +
        '.zrcpt-rm-x{position:absolute;top:6px;right:6px;width:30px;height:30px;' +
        'display:flex;align-items:center;justify-content:center;padding:0;margin:0;' +
        'font:700 19px/1 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;' +
        'color:#fff;background:rgba(15,23,42,.62);border:1.5px solid rgba(255,255,255,.9);' +
        'border-radius:9999px;cursor:pointer;z-index:6;-webkit-tap-highlight-color:transparent;' +
        'transition:background .15s ease,transform .15s ease;}' +
        '.zrcpt-rm-x:hover{background:#DC2626;transform:scale(1.08);}' +
        // faint: it says that photos can be dragged, and is no button
        '.zrcpt-drag-badge{position:absolute;top:6px;left:6px;width:20px;height:20px;' +
        'display:flex;align-items:center;justify-content:center;padding:0;z-index:5;' +
        'color:rgba(255,255,255,.85);background:rgba(15,23,42,.32);border-radius:9999px;pointer-events:none;' +
        'font:600 10px/1 -apple-system,BlinkMacSystemFont,sans-serif;}' +
        '.gallery-item.zrcpt-dragging{opacity:.45;transform:scale(.96);cursor:grabbing;' +
        'box-shadow:0 8px 24px rgba(0,0,0,.35);}' +
        '.gallery-item.zrcpt-drop-before{box-shadow:-4px 0 0 0 ' + brand + ';}' +
        '.gallery-item.zrcpt-drop-after{box-shadow:4px 0 0 0 ' + brand + ';}' +
        '.gallery-item.zrcpt-rm-busy{opacity:.5;pointer-events:none;}';
      (doc.head || doc.body).appendChild(st);
    }

    var items = doc.querySelectorAll('.gallery-item');
    items.forEach(function (item) {
      if (item.querySelector('.zrcpt-rm-x')) return;
      var img = item.querySelector('img');
      var url = storedAddress(img);
      if (!url) return;

      var btn = doc.createElement('button');
      btn.type = 'button';
      btn.className = 'zrcpt-rm-x';
      btn.setAttribute('aria-label', 'Remove this photo');
      btn.setAttribute('title', 'Remove this photo');
      btn.textContent = '×';
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        e.stopPropagation();
        if (approveState.removeBusy) return;
        openDeleteConfirm(url, img ? img.getAttribute('src') : '');
      });
      item.appendChild(btn);

      // A mark that photos can be dragged; the whole photo is the handle.
      var grip = doc.createElement('span');
      grip.className = 'zrcpt-drag-badge';
      grip.setAttribute('aria-hidden', 'true');
      grip.textContent = '\u2630'; // trigram/hamburger = drag grip
      item.appendChild(grip);
    });

    wirePhotoReorder(doc);
  }

  function injectPhotoRemoversIntoPreview() {
    var frame = modalEl('zrcpt-w-preview-frame');
    if (!frame) return;
    var doc = null;
    try { doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document); } catch (e) {}
    if (doc) injectPhotoRemovers(doc);
  }

  /* Drag a photo of the preview to another place, with a mouse or a finger. The new order
   * is saved when it is let go. */
  function wirePhotoReorder(doc) {
    if (approveState.approved) return;              // locked once approved
    var gallery = doc.querySelector('.gallery');
    if (!gallery || gallery.getAttribute('data-zrcpt-reorder') === '1') return;
    gallery.setAttribute('data-zrcpt-reorder', '1'); // wire once per render

    var dragEl = null, targetEl = null, dropAfter = false;
    var startX = 0, startY = 0, dragging = false, pointerId = null;
    var DRAG_THRESHOLD = 6; // px before a press becomes a drag (so taps/clicks pass through)

    function clearDropMarks() {
      doc.querySelectorAll('.zrcpt-drop-before,.zrcpt-drop-after').forEach(function (el) {
        el.classList.remove('zrcpt-drop-before', 'zrcpt-drop-after');
      });
    }

    function cellFromPoint(x, y) {
      var el = doc.elementFromPoint(x, y);
      return el ? el.closest('.gallery-item') : null;
    }

    function onPointerDown(e) {
      if (e.button != null && e.button !== 0) return;
      if (e.target && e.target.closest && e.target.closest('.zrcpt-rm-x')) return;
      if (approveState.removeBusy || approveState.reorderBusy) return;
      var cell = e.target && e.target.closest ? e.target.closest('.gallery-item') : null;
      if (!cell) return;
      dragEl = cell;
      pointerId = e.pointerId;
      startX = e.clientX; startY = e.clientY;
      dragging = false;
      // A click on the × still works.
    }

    function onPointerMove(e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      if (!dragging) {
        if (Math.hypot(e.clientX - startX, e.clientY - startY) < DRAG_THRESHOLD) return;
        dragging = true;
        dragEl.classList.add('zrcpt-dragging');
        try { gallery.setPointerCapture(pointerId); } catch (err) {}
      }
      e.preventDefault();
      var over = cellFromPoint(e.clientX, e.clientY);
      clearDropMarks();
      if (over && over !== dragEl) {
        var r = over.getBoundingClientRect();
        // The left or the right half of the photo under the finger.
        dropAfter = (e.clientX - r.left) > r.width / 2;
        over.classList.add(dropAfter ? 'zrcpt-drop-after' : 'zrcpt-drop-before');
        targetEl = over;
      } else {
        targetEl = null;
      }
    }

    function finishDrag(commit) {
      if (dragEl) dragEl.classList.remove('zrcpt-dragging');
      clearDropMarks();
      try { gallery.releasePointerCapture(pointerId); } catch (err) {}

      if (commit && dragging && dragEl && targetEl && targetEl !== dragEl) {
        if (dropAfter) {
          targetEl.parentNode.insertBefore(dragEl, targetEl.nextSibling);
        } else {
          targetEl.parentNode.insertBefore(dragEl, targetEl);
        }
        var order = [];
        gallery.querySelectorAll('.gallery-item img').forEach(function (img) {
          var u = storedAddress(img);
          if (u) order.push(u);
        });
        submitPhotoReorder(order);
      }
      dragEl = null; targetEl = null; dropAfter = false; dragging = false; pointerId = null;
    }

    function onPointerUp(e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      finishDrag(true);
    }
    function onPointerCancel(e) {
      if (!dragEl || e.pointerId !== pointerId) return;
      finishDrag(false);
    }

    gallery.addEventListener('pointerdown', onPointerDown);
    gallery.addEventListener('pointermove', onPointerMove);
    gallery.addEventListener('pointerup', onPointerUp);
    gallery.addEventListener('pointercancel', onPointerCancel);
  }

  // Save the photos' new order, and show the page as it is now.
  function submitPhotoReorder(order) {
    if (!approveState.postId || approveState.reorderBusy) return;
    if (!order || !order.length) return;
    approveState.reorderBusy = true;
    setModalMsg('Saving photo order…', '');

    var fd = new FormData();
    fd.append('action', 'zrcpt_reorder_photos');
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', approveState.postId);
    fd.append('order', JSON.stringify(order));

    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        approveState.reorderBusy = false;
        if (!res || !res.success) {
          setModalMsg((res && res.data && res.data.message) || 'Could not save the new order.', 'err');
          // Back to the order the server has.
          if (approveState.postId) reopenPreviewFromServer();
          return;
        }
        var d = res.data;
        if (d.reordered === false) { setModalMsg('', ''); return; }
        setModalMsg('Photo order saved. Re-approve the updated receipt below.', 'ok');
        reloadApproveAfterEdit(d);
      })
      .catch(function () {
        approveState.reorderBusy = false;
        setModalMsg('Network error saving the new order.', 'err');
        if (approveState.postId) reopenPreviewFromServer();
      });
  }

  // Show the receipt as the server has it.
  function reopenPreviewFromServer() {
    var pid = approveState.postId;
    if (!pid) return;
    var fd = new FormData();
    fd.append('action', act('zrcpt_receipt_detail'));
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', pid);
    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) { if (res && res.success && approveState.postId === pid) reloadApproveAfterEdit(res.data); })
      .catch(function () {});
  }


  function openDeleteConfirm(url, thumbUrl) {
    pendingRemoveUrl = url;
    var dlg = modalEl('zrcpt-w-delconfirm');
    var thumb = modalEl('zrcpt-w-delconfirm-thumb');
    if (thumb) {
      thumb.innerHTML = thumbUrl ? '<img src="' + esc(thumbUrl) + '" alt="" />' : '';
    }
    if (dlg) dlg.style.display = '';
  }

  function closeDeleteConfirm() {
    pendingRemoveUrl = null;
    var dlg = modalEl('zrcpt-w-delconfirm');
    if (dlg) dlg.style.display = 'none';
  }

  function confirmDeletePhoto() {
    if (!pendingRemoveUrl) { closeDeleteConfirm(); return; }
    var url = pendingRemoveUrl;
    closeDeleteConfirm();
    submitPhotoRemoval([url]);
  }

  // Take photos off the receipt, and show the page as it is now.
  function submitPhotoRemoval(urls) {
    if (!approveState.postId || approveState.removeBusy) return;
    if (!urls || !urls.length) return;
    approveState.removeBusy = true;

    var frame = modalEl('zrcpt-w-preview-frame');
    try {
      var doc = frame && (frame.contentDocument || (frame.contentWindow && frame.contentWindow.document));
      if (doc) {
        doc.querySelectorAll('.gallery-item img').forEach(function (img) {
          if (urls.indexOf(storedAddress(img)) !== -1) {
            var cell = img.closest('.gallery-item');
            if (cell) cell.classList.add('zrcpt-rm-busy');
          }
        });
      }
    } catch (e) {}

    setModalMsg('Removing photo…', '');

    var fd = new FormData();
    fd.append('action', 'zrcpt_remove_photos');
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', approveState.postId);
    fd.append('urls', JSON.stringify(urls));

    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        approveState.removeBusy = false;
        if (!res || !res.success) {
          injectPhotoRemoversIntoPreview(); // clears busy state via re-render path
          setModalMsg((res && res.data && res.data.message) || 'Could not remove the photo.', 'err');
          return;
        }
        var d = res.data;
        setModalMsg((d.removed_count === 1 ? 'Photo removed.' : (d.removed_count + ' photos removed.'))
          + ' Re-approve the updated receipt below.', 'ok');
        reloadApproveAfterEdit(d);
      })
      .catch(function () {
        approveState.removeBusy = false;
        setModalMsg('Network error removing the photo.', 'err');
      });
  }

  // Show the receipt after a change: it needs a new approval.
  function reloadApproveAfterEdit(d) {
    approveState.approved = false;
    approveState.canSend = !!(d.state && d.state.can_send);
    approveState.scrolledToEnd = false;
    approveState.photos = (d.photos || []).slice();
    approveState.rawOf = photoMap(d);

    var chk = modalEl('zrcpt-w-approve-check');
    if (chk) { chk.checked = false; chk.disabled = true; }
    var approveBtn = modalEl('zrcpt-w-approve-btn');
    if (approveBtn) { approveBtn.disabled = true; approveBtn.style.display = ''; }
    var sendBtn = modalEl('zrcpt-w-send-btn');
    if (sendBtn) { sendBtn.style.display = 'none'; }
    var banner = modalEl('zrcpt-w-approved-banner');
    if (banner) { banner.style.display = 'none'; banner.textContent = ''; }
    var instruct = modalEl('zrcpt-w-modal-instruct');
    if (instruct) instruct.style.display = '';
    var checkWrap = modalEl('zrcpt-w-approve-check-wrap');
    if (checkWrap) { checkWrap.style.display = ''; checkWrap.classList.remove('zrcpt-w-approve-check-ready'); }

    var frame = modalEl('zrcpt-w-preview-frame');
    if (frame) {
      frame.removeAttribute('sandbox');     // same-origin: allow injection
      frame.style.height = '';
      frame.srcdoc = d.display_html || d.html || '';
      frame.style.display = '';
    }
    bindHash(d);

    armScrollGate();
  }


  // The approval binds to the STORED page. What is shown (display_html) differs only in where its photos load from. An
  // account in Privacy View is not sent the stored page, so the server sends its hash.
  function bindHash(d) {
    var state = approveState;
    state.htmlHash = null;
    if (PV) {
      state.htmlHash = /^[a-f0-9]{64}$/.test(String(d.html_hash || '')) ? String(d.html_hash) : null;
      return;
    }
    sha256Hex(d.html || '').then(function (hex) { state.htmlHash = hex; });
  }

  // What to look at before approving: the server says it, for whoever asks. Nothing to look at: nothing is there.
  function showChecks(list) {
    var box = modalEl('zrcpt-w-modal-check');
    if (!box) return;
    box.textContent = '';
    (list || []).forEach(function (w) {
      var p = document.createElement('div');
      p.textContent = '\u26A0 ' + String(w);
      box.appendChild(p);
    });
    box.style.display = (list || []).length ? '' : 'none';
  }

  function openApproveModal(postId) {
    if (!postId) return;
    showChecks([]);
    approveState = { postId: postId, htmlHash: null, scrolledToEnd: false, approved: false, canSend: false, busy: false, photos: [], removeBusy: false, reorderBusy: false, rawOf: {} };

    var modal = modalEl('zrcpt-w-approve-modal');
    if (!modal) return;

    var chk = modalEl('zrcpt-w-approve-check');
    if (chk) { chk.checked = false; chk.disabled = true; }
    var approveBtn = modalEl('zrcpt-w-approve-btn');
    if (approveBtn) { approveBtn.disabled = true; approveBtn.style.display = ''; }
    var sendBtn = modalEl('zrcpt-w-send-btn');
    if (sendBtn) { sendBtn.style.display = 'none'; sendBtn.disabled = false; }
    var banner = modalEl('zrcpt-w-approved-banner');
    if (banner) { banner.style.display = 'none'; banner.textContent = ''; }
    var hint = modalEl('zrcpt-w-scroll-hint');
    if (hint) hint.style.display = '';
    var instruct = modalEl('zrcpt-w-modal-instruct');
    if (instruct) instruct.style.display = '';
    var checkWrap = modalEl('zrcpt-w-approve-check-wrap');
    if (checkWrap) checkWrap.classList.remove('zrcpt-w-approve-check-ready');
    setModalMsg('');

    var frame = modalEl('zrcpt-w-preview-frame');
    if (frame) { frame.style.display = 'none'; frame.removeAttribute('srcdoc'); frame.style.height = ''; }
    var loading = modalEl('zrcpt-w-preview-loading');
    if (loading) { loading.style.display = ''; loading.textContent = 'Loading receipt…'; }

    var dc0 = modalEl('zrcpt-w-delconfirm');
    if (dc0) dc0.style.display = 'none';
    pendingRemoveUrl = null;

    var sc0 = modalEl('zrcpt-w-sendconfirm');
    if (sc0) sc0.style.display = 'none';
    modal.style.display = '';
    document.body.classList.add('zrcpt-w-modal-open');

    var fd = new FormData();
    fd.append('action', act('zrcpt_receipt_detail'));
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', postId);

    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        if (approveState.postId !== postId) return;   // another receipt was opened meanwhile
        if (!res || !res.success) {
          if (loading) loading.textContent = (res && res.data && res.data.message) || 'Could not load this receipt.';
          return;
        }
        var d = res.data;
        var sub = modalEl('zrcpt-w-modal-sub');
        if (sub) sub.textContent = (d.address || d.title || 'Receipt') + (d.install_date ? ' · ' + d.install_date : '');

        // In a frame of this site's own (srcdoc, no sandbox), so the × can be put on its photos. The
        // stored page was sanitized: no script is in it.
        if (frame) {
          frame.removeAttribute('sandbox');
          frame.srcdoc = d.display_html || d.html || '<p style="font-family:sans-serif;padding:24px;">This receipt has no content.</p>';
          frame.style.display = '';
        }
        if (loading) loading.style.display = 'none';

        bindHash(d);
        showChecks(d.warnings);

        approveState.photos = (d.photos || []).slice();
        approveState.rawOf = photoMap(d);

        var st = d.state || {};
        approveState.approved = !!st.approved;
        approveState.canSend = !!st.can_send;

        if (st.approved) {
          showApprovedState(st);
        } else {
          armScrollGate();
        }
      })
      .catch(function () {
        if (loading) loading.textContent = 'Network error loading the receipt.';
      });
  }

  // Another text on a button that has a picture.
  function setSendBtnLabel(btn, label) {
    var icon = btn.querySelector('svg');
    btn.textContent = '';
    if (icon) btn.appendChild(icon);
    btn.appendChild(document.createTextNode(' ' + label));
  }

  // An approved receipt: who approved it, and Send.
  function showApprovedState(st) {
    var instruct = modalEl('zrcpt-w-modal-instruct');
    if (instruct) instruct.style.display = 'none';
    var hint = modalEl('zrcpt-w-scroll-hint');
    if (hint) hint.style.display = 'none';
    var checkWrap = modalEl('zrcpt-w-approve-check-wrap');
    if (checkWrap) checkWrap.style.display = 'none';
    var approveBtn = modalEl('zrcpt-w-approve-btn');
    if (approveBtn) approveBtn.style.display = 'none';

    var banner = modalEl('zrcpt-w-approved-banner');
    if (banner) {
      var line = '✓ Approved';
      if (st.approved_by) line += ' by ' + st.approved_by;
      if (st.approved_at) line += ' on ' + st.approved_at;
      if (st.sent) {
        line += '  ·  ✉ Sent' + (st.sent_at ? ' ' + st.sent_at : '');
      }
      banner.textContent = line;
      banner.style.display = '';
    }

    var sendBtn = modalEl('zrcpt-w-send-btn');
    if (sendBtn) {
      sendBtn.style.display = '';
      sendBtn.disabled = false;
      setSendBtnLabel(sendBtn, PV ? ((st.sent ? WORDS.send_again : WORDS.send) || '') : (st.sent ? 'Re-send via email' : 'Send via email'));
      if (PV && st.can_send === false) sendBtn.disabled = true;   // no administrator chosen: nobody to send to
    }
  }

  // Undoes the last armScrollGate(), so that no receipt counts as read because another was.
  var scrollGateCleanup = null;

  // The box can be ticked once the whole receipt was scrolled through. The frame is as high as
  // its page, so what scrolls is .zrcpt-w-preview around it.
  function armScrollGate() {
    var preview = modalEl('zrcpt-w-preview');
    var frame = modalEl('zrcpt-w-preview-frame');
    if (!preview || !frame) return;

    if (typeof scrollGateCleanup === 'function') { scrollGateCleanup(); scrollGateCleanup = null; }

    // From the top.
    approveState.scrolledToEnd = false;
    try { preview.scrollTop = 0; } catch (e) {}

    function markScrolledToEnd() {
      if (approveState.scrolledToEnd) return;
      approveState.scrolledToEnd = true;
      var chk = modalEl('zrcpt-w-approve-check');
      if (chk) chk.disabled = false;
      var checkWrap = modalEl('zrcpt-w-approve-check-wrap');
      if (checkWrap) checkWrap.classList.add('zrcpt-w-approve-check-ready');
      var hint = modalEl('zrcpt-w-scroll-hint');
      if (hint) hint.style.display = 'none';
      var endMark = modalEl('zrcpt-w-preview-end');
      if (endMark) endMark.classList.add('zrcpt-w-preview-end-reached');
    }

    function atBottom() {
      return preview.scrollTop + preview.clientHeight >= preview.scrollHeight - 24;
    }
    function onScroll() { if (atBottom()) markScrolledToEnd(); }

    preview.addEventListener('scroll', onScroll, { passive: true });

    // The height of the page in the frame, or 0 while it is not there yet. Measured again as its
    // photos load.
    function measureContentHeight() {
      try {
        var doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document);
        if (!doc || !doc.body) return 0;
        var body = doc.body, html = doc.documentElement;
        var h = Math.max(
          body.scrollHeight || 0,
          html ? html.scrollHeight : 0,
          body.offsetHeight || 0,
          html ? html.offsetHeight : 0
        );
        return h > 0 ? h : 0;
      } catch (e) { /* same-origin srcdoc — shouldn't throw */ }
      return 0;
    }

    function evaluateGate() {
      var contentH = measureContentHeight();
      // Not there yet: a page of no height is not one that was read.
      if (contentH <= 0) return;

      frame.style.height = contentH + 'px';

      injectPhotoRemoversIntoPreview();

      var visible = preview.clientHeight;
      if (contentH <= visible + 8) {
        // All of it is on screen.
        markScrolledToEnd();
      } else if (atBottom()) {
        markScrolledToEnd();
      }
    }

    var measureTimers = [];
    function scheduleMeasures() {
      [0, 120, 350, 800].forEach(function (ms) {
        measureTimers.push(setTimeout(function () {
          evaluateGate();
        }, ms));
      });
    }

    function onFrameLoad() {
      // The page cannot be measured: do not keep the person from approving.
      var doc = null;
      try { doc = frame.contentDocument || (frame.contentWindow && frame.contentWindow.document); } catch (e) {}
      if (!doc) { markScrolledToEnd(); return; }
      injectPhotoRemovers(doc);
      scheduleMeasures();
    }

    frame.addEventListener('load', onFrameLoad);

    // It may be there already.
    scheduleMeasures();

    scrollGateCleanup = function () {
      preview.removeEventListener('scroll', onScroll);
      frame.removeEventListener('load', onFrameLoad);
      measureTimers.forEach(function (t) { clearTimeout(t); });
      measureTimers = [];
    };
  }

  function closeApproveModal() {
    if (typeof scrollGateCleanup === 'function') { scrollGateCleanup(); scrollGateCleanup = null; }
    var modal = modalEl('zrcpt-w-approve-modal');
    if (modal) modal.style.display = 'none';
    document.body.classList.remove('zrcpt-w-modal-open');
    var checkWrap = modalEl('zrcpt-w-approve-check-wrap');
    if (checkWrap) checkWrap.style.display = '';
    var frame = modalEl('zrcpt-w-preview-frame');
    if (frame) { frame.style.height = ''; }
  }

  function submitApproval() {
    if (approveState.busy) return;
    var chk = modalEl('zrcpt-w-approve-check');
    if (!chk || !chk.checked) {
      setModalMsg('Please tick the box to confirm you approve this receipt.', 'err');
      return;
    }
    if (!approveState.scrolledToEnd) {
      setModalMsg('Please scroll through the whole receipt first.', 'err');
      return;
    }
    // Without the hash there is no approval: say why.
    if (!approveState.htmlHash) {
      setModalMsg('This browser can\'t approve receipts here. Please open the dashboard over a secure (https) connection and try again.', 'err');
      return;
    }
    approveState.busy = true;
    setModalMsg('');
    var approveBtn = modalEl('zrcpt-w-approve-btn');
    if (approveBtn) { approveBtn.disabled = true; }

    var fd = new FormData();
    fd.append('action', act('zrcpt_approve_receipt'));
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', approveState.postId);
    fd.append('confirm', '1');
    fd.append('html_hash', approveState.htmlHash || '');

    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        approveState.busy = false;
        if (!res || !res.success) {
          setModalMsg((res && res.data && res.data.message) || 'Could not approve. Please try again.', 'err');
          if (approveBtn) approveBtn.disabled = false;
          return;
        }
        approveState.approved = true;
        setModalMsg(res.data.message || 'Receipt approved.', 'ok');
        showApprovedState(res.data.state || { approved: true });
        loadHistory(); // refresh badges behind the modal
      })
      .catch(function () {
        approveState.busy = false;
        setModalMsg('The server did not answer. Try again.', 'err');
        if (approveBtn) approveBtn.disabled = false;
      });
  }

  function openSendConfirm() {
    if (approveState.busy) return;
    setModalMsg('');
    var cf = modalEl('zrcpt-w-sendconfirm');
    if (cf) cf.style.display = '';
    // Cancel has the focus: Enter must not send.
    var cancel = modalEl('zrcpt-w-sendconfirm-cancel');
    if (cancel) setTimeout(function () { cancel.focus(); }, 30);
  }

  function closeSendConfirm() {
    var cf = modalEl('zrcpt-w-sendconfirm');
    if (cf) cf.style.display = 'none';
  }

  function submitSend() {
    if (approveState.busy) return;
    approveState.busy = true;
    setModalMsg('');
    var sendBtn = modalEl('zrcpt-w-send-btn');
    if (sendBtn) sendBtn.disabled = true;

    var fd = new FormData();
    fd.append('action', act('zrcpt_send_receipt'));
    fd.append('nonce', zrcptWidgetData.nonce);
    fd.append('post_id', approveState.postId);

    fetch(zrcptWidgetData.ajaxurl, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (res) {
        approveState.busy = false;
        if (!res || !res.success) {
          setModalMsg((res && res.data && res.data.message) || 'Could not send. Please try again.', 'err');
          if (sendBtn) sendBtn.disabled = false;
          return;
        }
        setModalMsg(res.data.message || (PV ? '' : 'Receipt sent to the customer.'), 'ok');
        showApprovedState(res.data.state || { approved: true, sent: true });
        loadHistory();
        setTimeout(function () { closeApproveModal(); }, 1400);
      })
      .catch(function () {
        approveState.busy = false;
        setModalMsg('The server did not answer. Try again.', 'err');
        if (sendBtn) sendBtn.disabled = false;
      });
  }

  /* The review stands on <body>, or the app's bottom bar would lie over Approve and Send on a
     phone. Its colours come from :root, so they stay. */
  function portalApproveModal() {
    var modal = modalEl('zrcpt-w-approve-modal');
    if (!modal || !document.body) return;
    if (modal.parentNode === document.body) return;   // already portalled
    try {
      document.body.appendChild(modal);
      modal.setAttribute('data-zrcpt-portalled', '1');
    } catch (e) {
      // Where that cannot be done, keep it above the bar.
      reserveBottomNav(modal);
    }
  }

  /* Keep the review above the app's bottom bar, as high as that is now. */
  function reserveBottomNav(modal) {
    try {
      var nav = document.querySelector('.bnav');
      if (!nav) return;
      var h = Math.round(nav.getBoundingClientRect().height);
      if (h > 0) modal.style.bottom = h + 'px';
    } catch (e) {}
  }

  function initApproveModal() {
    var chk = modalEl('zrcpt-w-approve-check');
    if (chk) {
      chk.addEventListener('change', function () {
        var approveBtn = modalEl('zrcpt-w-approve-btn');
        if (approveBtn) approveBtn.disabled = !(chk.checked && approveState.scrolledToEnd);
      });
    }
    var approveBtn = modalEl('zrcpt-w-approve-btn');
    if (approveBtn) approveBtn.addEventListener('click', submitApproval);

    var sendBtn = modalEl('zrcpt-w-send-btn');
    if (sendBtn) sendBtn.addEventListener('click', openSendConfirm);
    var sendYes = modalEl('zrcpt-w-sendconfirm-yes');
    if (sendYes) sendYes.addEventListener('click', function () { closeSendConfirm(); submitSend(); });
    var sendNo = modalEl('zrcpt-w-sendconfirm-cancel');
    if (sendNo) sendNo.addEventListener('click', closeSendConfirm);
    var sendBd = modalEl('zrcpt-w-sendconfirm-backdrop');
    if (sendBd) sendBd.addEventListener('click', closeSendConfirm);

    var delYes = modalEl('zrcpt-w-delconfirm-yes');
    if (delYes) delYes.addEventListener('click', confirmDeletePhoto);
    var delNo = modalEl('zrcpt-w-delconfirm-cancel');
    if (delNo) delNo.addEventListener('click', closeDeleteConfirm);
    var delBackdrop = modalEl('zrcpt-w-delconfirm-backdrop');
    if (delBackdrop) delBackdrop.addEventListener('click', closeDeleteConfirm);

    var closeBtn = modalEl('zrcpt-w-modal-close');
    if (closeBtn) closeBtn.addEventListener('click', closeApproveModal);
    var cancelBtn = modalEl('zrcpt-w-modal-cancel');
    if (cancelBtn) cancelBtn.addEventListener('click', closeApproveModal);
    var backdrop = modalEl('zrcpt-w-modal-backdrop');
    if (backdrop) backdrop.addEventListener('click', closeApproveModal);
    document.addEventListener('keydown', function (e) {
      if (e.key !== 'Escape') return;
      var modal = modalEl('zrcpt-w-approve-modal');
      if (!modal || modal.style.display === 'none') return;
      // Escape closes the dialog over it first.
      var dc = modalEl('zrcpt-w-delconfirm');
      if (dc && dc.style.display !== 'none') { closeDeleteConfirm(); return; }
      var sc = modalEl('zrcpt-w-sendconfirm');
      if (sc && sc.style.display !== 'none') { closeSendConfirm(); return; }
      closeApproveModal();
    });
  }

  /* ==================================================================
   * TAB SWITCHING
   * ================================================================== */

  function initTabs() {
    var widget = $('zrcpt-widget');
    if (!widget) return;

    var tabs = widget.querySelectorAll('.zrcpt-w-tab');
    tabs.forEach(function (tab) {
      tab.addEventListener('click', function () {
        var target = tab.getAttribute('data-tab');

        tabs.forEach(function (t) { t.classList.remove('zrcpt-w-tab-active'); });
        tab.classList.add('zrcpt-w-tab-active');

        var inputPanel = $('zrcpt-w-tab-input');
        var historyPanel = $('zrcpt-w-tab-history');

        if (target === 'input') {
          show(inputPanel);
          hide(historyPanel);
        } else if (target === 'history') {
          hide(inputPanel);
          show(historyPanel);
          loadHistory();
        }
      });
    });
  }

  /* ==================================================================
    * INIT
   * ================================================================== */

  function init() {
    if (initialized) return;
    initialized = true;

    portalApproveModal();

    initTabs();

    if ((PV || PV_ADMIN) && tests()) {
      tests().start({
        post: ajaxPost, review: openApproveModal, history: loadHistory, note: setItemNote,
        input: showInputView, status: showStatusView, success: showSuccessView, error: showErrorView,
        steps: startSteps, stop: stopSteps
      });
    }
    // An account in Privacy View: its test receipts, their review, and its own History. Nothing of the real flow is
    // wired (no lookup, no photo library, no upload): each is refused to it.
    if (PV) {
      initApproveModal();
      whenShown(loadHistory);
      return;
    }

    initLookup();

    if (window.ZRCPTHouses && zrcptWidgetData.hasMedia) { whenShown(function () { window.ZRCPTHouses.sort($('zrcpt-w-sort')); }); }

    if (before()) {
      before().start({
        word: word, esc: esc, cell: photoCell, wireCell: wireBeforeGrid,
        sets: function () { return mediaSessions; }, included: includedSessions, isIncluded: isIncluded,
        ordered: orderedSessionPhotos, barred: photoBarred,
        excluded: function (mid, set) { // asked with one word, told with two
          if (set === true) { photoExcluded[mid] = true; } else if (set === false) { delete photoExcluded[mid]; }
          return !!photoExcluded[mid];
        },
        changed: function () {
          if (mediaSessions.length) { renderSessions(mediaSessions); } else { before().draw(); }
          updateGenerateState();
          syncLightboxToggle();
        },
        send: function (file) {
          return isHeic(file) ? convertHeicToJpeg(file).catch(function () { return file; }).then(sendPhoto) : sendPhoto(file);
        }
      });
    }

    wireDropzone(
      $('zrcpt-w-invoice-drop'),
      $('zrcpt-w-invoice-file'),
      handleInvoiceFiles
    );

    wireDropzone(
      $('zrcpt-w-photos-drop'),
      $('zrcpt-w-photos-file'),
      handlePhotoFiles
    );

    var genBtn = $('zrcpt-w-generate');
    if (genBtn) {
      genBtn.addEventListener('click', function (e) {
        e.preventDefault();
        generateReceipt();
      });
    }

    var retryBtn = $('zrcpt-w-retry');
    if (retryBtn) {
      retryBtn.addEventListener('click', function () {
        showInputView();
      });
    }

    var newAfterBtn = $('zrcpt-w-new-after');
    if (newAfterBtn) {
      newAfterBtn.addEventListener('click', function () {
        resetForm();
      });
    }


    // A date somebody typed stays.
    var dateInput = $('zrcpt-w-date');
    if (dateInput) {
      dateInput.addEventListener('input', function () {
        dateAutoFilled = false;
        var srcEl = $('zrcpt-w-date-source');
        if (srcEl) srcEl.textContent = '';
      });
    }


    var upConfirm = $('zrcpt-w-upload-confirm');
    if (upConfirm) {
      upConfirm.addEventListener('change', function () {
        uploadConfirmed = !!upConfirm.checked;
        updateGenerateState();
      });
    }

    if ($('zrcpt-w-no-photos')) { $('zrcpt-w-no-photos').addEventListener('change', updateGenerateState); }

    document.querySelectorAll('#zrcpt-widget [data-zrcpt-material]').forEach(function (box) { box.addEventListener('change', materialShow); });
    materialShow();

    initApproveModal();

    whenShown(loadHistory);
  }

  /** What the widget shows by itself is asked for when it comes on the screen. */
  function whenShown(load) {
    (window.zdzWhenShown || function (el, fn) { fn(); })($('zrcpt-widget'), load);
  }

  /* ==================================================================
    * START
   * ================================================================== */

  if ($('zrcpt-widget')) {
    init();
  } else {
    // The dashboard puts the widget in later.
    document.addEventListener('zdz_widgets_rendered', init, { once: true });
    document.addEventListener('DOMContentLoaded', function () {
      setTimeout(function () { if ($('zrcpt-widget')) init(); }, 500);
    });
  }

})();
