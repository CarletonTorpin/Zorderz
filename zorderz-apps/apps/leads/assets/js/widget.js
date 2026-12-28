/**
 * Zorderz Leads: the widget on the home screen.
 *
 *   the figures       ready to email, not yet contacted, new and contacted this week
 *   Find leads        the filters of a search. It runs on the server: this page asks how far it is, every three seconds
 *   Lead groups       the searches somebody filed, one screen for the list and one for a group (see LEAD GROUPS below)
 *   the leads         the searches with their leads on cards, or for a salesperson the leads that are in no group
 *   Team leads        for administrators: each salesperson's leads, and the CRM's own queue
 *
 * On a card a lead is emailed, called, marked, skipped, or forwarded to a colleague. Each lead waits only for its own
 * request (leadBusy), so leads are worked while a search runs.
 *
 * app.php gives the page its data (zlWidgetData): who this is, what they may do (features; hasPerm()), the salespeople, the
 * look-backs, and the words of the plain email. The server checks every request again.
 */
(function () {
    'use strict';

    /* ================================================================
     *  STATE
     * ================================================================ */
    var initDone       = false;
    var isRunning      = false;
    var currentBatchId = null;
    var pollTimerId    = null;  // Background generation polling timer
    var pollGen        = 0;     // which watch of a search is the current one (a reply to an earlier one is dropped)
    // The Lead groups screens (see LEAD GROUPS below; declared here because init() runs before that part is reached).
    var lg = { inited: false, scope: 'mine', data: null, openGroupId: null, group: null, users: null, usersP: null, listSeq: 0, groupSeq: 0, myLeadsShown: false };
    var LG_LAUNCH_FOCUS_MS = 260;   // opened onto a group: scroll to it after the theme's own launch scroll (150 ms)

    /* ================================================================
     *  HELPERS
     * ================================================================ */

    /**
     * getElementById shorthand.
     * @param {string} id
     * @returns {HTMLElement|null}
     */
    function $(id) {
        return document.getElementById(id);
    }

    /**
     * Basic XSS escape for untrusted strings before HTML insertion.
     * @param {*} str
     * @returns {string}
     */
    function escHtml(str) {
        if (str === null || str === undefined) {
            return '';
        }
        var s = String(str);
        var map = {
            '&': '&amp;',
            '<': '&lt;',
            '>': '&gt;',
            '"': '&quot;',
            "'": '&#039;'
        };
        return s.replace(/[&<>"']/g, function (c) {
            return map[c];
        });
    }

    /**
     * Relative date formatting.
     * Returns "Today", "Yesterday", "Xd ago", or "Mon D".
     * @param {string} dateStr
     * @returns {string}
     */
    function formatDate(dateStr) {
        if (!dateStr) {
            return '';
        }
        var d;
        try {
            d = new Date(dateStr);
            if (isNaN(d.getTime())) {
                return escHtml(dateStr);
            }
        } catch (e) {
            return escHtml(dateStr);
        }
        var now    = new Date();
        var today  = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        var target = new Date(d.getFullYear(), d.getMonth(), d.getDate());
        var diff   = Math.floor((today - target) / 86400000);

        if (diff === 0) { return 'Today'; }
        if (diff === 1) { return 'Yesterday'; }
        if (diff > 1 && diff <= 30) { return diff + 'd ago'; }

        return dayText(d, { month: 'short', day: 'numeric' });
    }

    /** A date in the business's own order and words (its Locale), as the options ask: "Dec 9", "9 Dec". */
    function dayText(d, options) {
        var locale = (window.zdzData && window.zdzData.locale) || undefined;
        try { return d.toLocaleString(locale, options); } catch (e) { return d.toLocaleString([], options); }
    }

    /** The business's currency sign. */
    function moneySign() {
        if (window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.sign === 'function') { return window.ZDZ.ui.sign(); }
        return (window.zdzData && window.zdzData.currencySign) || '$';
    }

    /**
     * Capitalize first letter.
     * @param {string} str
     * @returns {string}
     */
    function ucfirst(str) {
        if (!str) { return ''; }
        return str.charAt(0).toUpperCase() + str.slice(1);
    }

    /**
     * Permission check — returns true when the feature string is present
     * in zlWidgetData.features.
     * @param {string} feature
     * @returns {boolean}
     */
    function hasPerm(feature) {
        if (typeof zlWidgetData === 'undefined' || !zlWidgetData.features) {
            return false;
        }
        return zlWidgetData.features.indexOf(feature) !== -1;
    }

    /**
     * Check if the current user is in the sales view.
     * @returns {boolean}
     */
    function isSalesView() {
        return lgFlag(lgData().isSales);
    }

    /* ================================================================
     *  A QUESTION ON THE SCREEN
     * ================================================================ */

    /**
     * Ask something: a title, a sentence, a text field if wanted, and two buttons.
     *
     * @param {Object}   opts
     * @param {string}   opts.title
     * @param {string}   opts.message
     * @param {boolean}  [opts.input=false]         Show a text input.
     * @param {string}   [opts.inputPlaceholder='']
     * @param {string}   [opts.confirmText='Confirm']
     * @param {string}   [opts.cancelText='Cancel']
     * @param {Function} [opts.onConfirm]           Receives inputValue when input is shown.
     * @param {Function} [opts.onCancel]
     */
    function showModal(opts) {
        opts = opts || {};
        var title            = opts.title || '';
        var message          = opts.message || '';
        var showInput        = !!opts.input;
        var inputPlaceholder = opts.inputPlaceholder || '';
        var confirmText      = opts.confirmText || 'Confirm';
        var cancelText       = opts.cancelText || 'Cancel';
        var onConfirm        = typeof opts.onConfirm === 'function' ? opts.onConfirm : function () {};
        var onCancel         = typeof opts.onCancel  === 'function' ? opts.onCancel  : function () {};

        // Tear down any previous modal
        removeModal();

        // Overlay
        var overlay = document.createElement('div');
        overlay.id = 'zl-modal-overlay';
        overlay.style.cssText =
            'position:fixed;top:0;left:0;width:100%;height:100%;' +
            'background:rgba(0,0,0,0.5);z-index:999999;display:flex;' +
            'align-items:center;justify-content:center;';

        // Dialog box
        var box = document.createElement('div');
        box.id = 'zl-modal-box';
        box.style.cssText =
            'background:var(--sys-surface,#fff);color:var(--sys-text,#1d2327);border:1px solid var(--sys-border,transparent);' +
            'border-radius:12px;padding:24px;max-width:420px;width:90%;box-sizing:border-box;box-shadow:0 4px 24px rgba(0,0,0,0.2);';

        var html = '';
        if (title) {
            html += '<h3 style="margin:0 0 12px;font-size:16px;color:inherit;">' +
                    escHtml(title) + '</h3>';
        }
        if (message) {
            html += '<p style="margin:0 0 16px;font-size:14px;color:var(--sys-text-sec,#50575e);line-height:1.5;">' +
                    escHtml(message) + '</p>';
        }
        if (showInput) {
            html += '<input type="text" id="zl-modal-input" placeholder="' +
                    escHtml(inputPlaceholder) +
                    '" style="width:100%;min-height:44px;padding:8px 10px;border:1px solid var(--sys-border,#c3c4c7);' +
                    'background:var(--sys-surface,#fff);color:inherit;border-radius:8px;font-size:16px;margin-bottom:16px;box-sizing:border-box;" />';
        }
        html += '<div style="display:flex;justify-content:flex-end;gap:8px;">';
        html += '<button id="zl-modal-cancel" style="min-height:44px;padding:6px 16px;border:1px solid var(--sys-border,#c3c4c7);' +
                'background:var(--sys-bg-alt,#f0f0f1);border-radius:8px;cursor:pointer;font-size:14px;color:inherit;">' +
                escHtml(cancelText) + '</button>';
        html += '<button id="zl-modal-confirm" style="min-height:44px;padding:6px 16px;border:none;' +
                'background:var(--sys-brand,#5150D6);color:var(--sys-text-inv,#fff);border-radius:8px;cursor:pointer;font-size:14px;font-weight:600;">' +
                escHtml(confirmText) + '</button>';
        html += '</div>';

        box.innerHTML = html;
        overlay.appendChild(box);
        document.body.appendChild(overlay);

        /* ---- internal callbacks ----------------------------------- */
        function doConfirm() {
            var val = '';
            if (showInput) {
                var inp = $('zl-modal-input');
                val = inp ? inp.value : '';
            }
            removeModal();
            document.removeEventListener('keydown', onKey);
            onConfirm(val);
        }

        function doCancel() {
            removeModal();
            document.removeEventListener('keydown', onKey);
            onCancel();
        }

        function onKey(e) {
            if (e.key === 'Escape') { doCancel(); }
        }

        /* ---- bind ------------------------------------------------- */
        var confirmBtn = $('zl-modal-confirm');
        var cancelBtn  = $('zl-modal-cancel');
        if (confirmBtn) { confirmBtn.addEventListener('click', doConfirm); }
        if (cancelBtn)  { cancelBtn.addEventListener('click', doCancel); }

        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) { doCancel(); }
        });

        document.addEventListener('keydown', onKey);

        // Focus the input when present, otherwise focus Confirm
        if (showInput) {
            var inp = $('zl-modal-input');
            if (inp) {
                inp.focus();
                inp.addEventListener('keydown', function (e) {
                    if (e.key === 'Enter') { e.preventDefault(); doConfirm(); }
                });
            }
        } else if (confirmBtn) {
            confirmBtn.focus();
        }
    }

    /**
     * Remove an open modal overlay from the DOM.
     */
    function removeModal() {
        var el = $('zl-modal-overlay');
        if (el && el.parentNode) { el.parentNode.removeChild(el); }
    }

    /* ================================================================
     *  PROGRESS UI
     * ================================================================ */

    /**
     * Show the progress panel with a label and percentage bar.
     * @param {string} label
     * @param {number} pct  0-100
     */
    function showProgress(label, pct) {
        var panel = $('zl-progress-panel');
        if (!panel) { return; }
        panel.style.display = 'block';

        var labelEl = $('zl-progress-label');
        if (labelEl) { labelEl.textContent = label || ''; }

        var p = Math.max(0, Math.min(100, Math.round(pct || 0)));

        var pctEl = $('zl-progress-pct');
        if (pctEl) { pctEl.textContent = p + '%'; }

        var barEl = $('zl-progress-bar');
        if (barEl) { barEl.style.width = p + '%'; }
    }

    /**
     * Hide the progress panel.
     */
    function hideProgress() {
        var panel = $('zl-progress-panel');
        if (panel) { panel.style.display = 'none'; }
    }

    /**
     * Append a timestamped message to the log div.
     * Auto-scrolls to bottom and trims to 200 lines.
     * @param {string} text
     */
    function logMsg(text, quiet) {
        var log = $('zl-log');
        if (!log) { return; }
        // a quiet line is recorded without opening the
        // log panel, so a routine action (deleting a batch) doesn't push the page.
        if (!quiet) { log.style.display = 'block'; }

        var line = document.createElement('div');
        line.className = 'zl-w-log-line';

        var ts = new Date();
        var hh = String(ts.getHours()).padStart(2, '0');
        var mm = String(ts.getMinutes()).padStart(2, '0');
        var ss = String(ts.getSeconds()).padStart(2, '0');
        line.textContent = '[' + hh + ':' + mm + ':' + ss + '] ' + text;
        log.appendChild(line);

        // Trim to 200 lines
        while (log.children.length > 200) {
            log.removeChild(log.firstChild);
        }

        // Auto-scroll
        log.scrollTop = log.scrollHeight;
    }

    /**
     * Clear all lines from the log div.
     */
    function clearLog() {
        var log = $('zl-log');
        if (!log) { return; }
        log.innerHTML = '';
        log.style.display = 'none';
    }

    /* ================================================================
     *  REQUESTS
     * ================================================================ */

    var AJAX_TIMEOUT_MS = 360000;   // 6 minutes
    var AJAX_MAX_RETRIES = 2;

    /**
     * One request to the server. A gateway's error (502, 503, 504) and a lost connection are tried twice more, after one and
     * two seconds, unless the caller says never.
     *
     * @param {string} action  WordPress AJAX action name
     * @param {Object} [data]  Additional key/value pairs
     * @param {Object} [opts]  retries (0: something that must not be done twice is never sent again by itself), timeoutMs
     * @returns {Promise<Object>}
     */
    function ajaxPost(action, data, opts) {
        var maxRetries = (opts && typeof opts.retries === 'number') ? opts.retries : AJAX_MAX_RETRIES;
        var timeoutMs  = (opts && typeof opts.timeoutMs === 'number') ? opts.timeoutMs : AJAX_TIMEOUT_MS;

        function attempt(retryCount) {
            return new Promise(function (resolve, reject) {

                /* ---- build FormData -------------------------------- */
                var fd = new FormData();
                fd.append('action', action);
                fd.append('nonce', zlWidgetData.nonce);

                if (data && typeof data === 'object') {
                    var keys = Object.keys(data);
                    for (var i = 0; i < keys.length; i++) {
                        var k = keys[i];
                        var v = data[k];
                        if (v === null || v === undefined) { continue; }
                        if (typeof v === 'object') {
                            fd.append(k, JSON.stringify(v));
                        } else {
                            fd.append(k, v);
                        }
                    }
                }

                /* ---- abort controller / timeout -------------------- */
                var controller = null;
                var signal     = undefined;
                var timerId    = null;

                if (typeof AbortController !== 'undefined') {
                    controller = new AbortController();
                    signal     = controller.signal;
                    timerId    = setTimeout(function () { controller.abort(); }, timeoutMs);
                }

                /* ---- fetch ----------------------------------------- */
                var fetchOpts = {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: fd
                };
                if (signal) { fetchOpts.signal = signal; }

                fetch(zlWidgetData.ajaxurl, fetchOpts)
                    .then(function (response) {
                        if (timerId) { clearTimeout(timerId); }

                        /* retryable status codes */
                        var code = response.status;
                        if ((code === 502 || code === 503 || code === 504) &&
                            retryCount < maxRetries) {
                            var delay = Math.pow(2, retryCount) * 1000;
                            logMsg('HTTP ' + code + '; retrying in ' + (delay / 1000) + 's…');
                            return wait(delay).then(function () {
                                return attempt(retryCount + 1);
                            }).then(resolve, reject);
                        }

                        if (!response.ok) {
                            return response.json().catch(function () { return null; }).then(function (r) {
                                var said = r && r.data ? (typeof r.data === 'string' ? r.data : String(r.data.message || '')) : '';
                                var httpError = new Error(said || ('HTTP ' + code + ': ' + response.statusText));
                                httpError.status = code;   // a 4xx was refused before anything was done
                                httpError.said = said;     // why, in the server's words, when it gave any
                                throw httpError;
                            });
                        }
                        return response.json();
                    })
                    .then(function (result) {
                        if (result !== undefined) { resolve(result); }
                    })
                    .catch(function (err) {
                        if (timerId) { clearTimeout(timerId); }

                        var retryable = (
                            err.name === 'AbortError' ||
                            err.message === 'Failed to fetch' ||
                            (err.message && err.message.indexOf('NetworkError') !== -1)
                        );
                        if (retryable && retryCount < maxRetries) {
                            var delay = Math.pow(2, retryCount) * 1000;
                            logMsg('Network error (' + err.message + '); retrying in ' +
                                   (delay / 1000) + 's…');
                            return wait(delay).then(function () {
                                return attempt(retryCount + 1);
                            }).then(resolve, reject);
                        }

                        reject(err);
                    });
            });
        }

        return attempt(0);
    }

    /**
     * Simple setTimeout-based Promise delay.
     * @param {number} ms
     * @returns {Promise<void>}
     */
    function wait(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    /* ================================================================
     *  UI STATE HELPERS
     * ================================================================ */

    /**
     * Working leads never waits on a search. The lead groups, a pick in progress and every lead's card are left alone by
     * disableActions() and enableActions(): each lead keeps its own busy state (leadSetBusy). Nothing in them can act on
     * the search that is running: the server refuses that.
     */
    function inWorkZone(el) {
        return !!(el && el.closest && el.closest('#zl-lg, .zl-lg-pick, .zl-lg-done, .zl-w-lead-card, .zl-btn-open-group'));
    }

    /**
     * Disable every interactive element inside the widget but the lead work (inWorkZone).
     */
    function disableActions() {
        var els = document.querySelectorAll(
            '#zl-widget-wrap button, #zl-widget-wrap select, #zl-widget-wrap input');
        for (var i = 0; i < els.length; i++) {
            if (inWorkZone(els[i])) { continue; }
            els[i].disabled = true;
        }
    }

    /**
     * Re-enable interactive elements and re-apply permission gating. A button busy with its own request (setBtnBusy) stays
     * as it is until that request ends, and so does the lead work.
     */
    function enableActions() {
        var els = document.querySelectorAll(
            '#zl-widget-wrap button, #zl-widget-wrap select, #zl-widget-wrap input');
        for (var i = 0; i < els.length; i++) {
            if (els[i].getAttribute('aria-busy') === 'true' || inWorkZone(els[i])) { continue; }
            els[i].disabled = false;
        }
        applyPermissions();
    }

    /* ================================================================
     *  STATS
     * ================================================================ */

    /**
     * The four figures.
     */
    function loadStats() {
        ajaxPost('zl_widget_summary', {})
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data) { return; }
                var d = resp.data;

                var map = {
                    'zl-stat-ready':          d.ready_to_email,
                    'zl-stat-untouched':      d.not_contacted,
                    'zl-stat-newweek':        d.new_this_week,
                    'zl-stat-contactedweek':  d.contacted_this_week
                };
                var ids = Object.keys(map);
                for (var i = 0; i < ids.length; i++) {
                    var el = $(ids[i]);
                    if (!el) { continue; }
                    var val = (map[ids[i]] !== undefined && map[ids[i]] !== null)
                        ? parseInt(map[ids[i]], 10) : 0;
                    if (isNaN(val)) { val = 0; }
                    animateCount(el, val);
                }
                updateMyLeadCounts(d.my_leads);   // the banner's number, after every lead worked
            })
            .catch(function (err) {
                logMsg('Stats load error: ' + err.message);
            });
    }

    /**
     * Small count-up animation for stat tiles. Respects
     * prefers-reduced-motion (sets the final value immediately).
     */
    function animateCount(el, target) {
        var reduce = window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        if (reduce || target <= 0) { el.textContent = String(target); return; }
        var start = 0;
        var dur   = 500;
        var t0    = null;
        function step(ts) {
            if (t0 === null) { t0 = ts; }
            var p = Math.min(1, (ts - t0) / dur);
            // ease-out
            var eased = 1 - Math.pow(1 - p, 3);
            el.textContent = String(Math.round(start + (target - start) * eased));
            if (p < 1) { requestAnimationFrame(step); }
            else { el.textContent = String(target); }
        }
        requestAnimationFrame(step);
    }

    /* ================================================================
     *  NOTHING MOVES WHILE IT WORKS
     *
     *  A button keeps its size while it is busy (.is-busy, .zl-btn-busy),
     *  and what is said about it goes into a slot that has its room already.
     * ================================================================ */

    /**
     * Put a button into the busy state without resizing it.
     * @param {HTMLElement} btn
     */
    function setBtnBusy(btn) {
        if (!btn) { return; }
        // Lock current box size so the spinner swap can't reflow neighbors.
        var r = btn.getBoundingClientRect();
        if (r && r.width)  { btn.style.minWidth  = Math.ceil(r.width)  + 'px'; }
        if (r && r.height) { btn.style.minHeight = Math.ceil(r.height) + 'px'; }
        btn.classList.add('is-busy', 'zl-btn-busy');
        btn.setAttribute('aria-busy', 'true');
        btn.disabled = true;
    }

    /**
     * Clear the busy state.
     * @param {HTMLElement} btn
     */
    function clearBtnBusy(btn) {
        if (!btn) { return; }
        btn.classList.remove('is-busy', 'zl-btn-busy');
        btn.removeAttribute('aria-busy');
        btn.disabled = false;
        btn.style.minWidth = '';
        btn.style.minHeight = '';
    }

    /**
     * Show a message in a pre-reserved inline status slot (no reflow). The
     * slot is created adjacent to `anchorEl` once and reused. Also mirrors
     * the message into a visually-hidden live region for screen readers.
     * @param {HTMLElement} anchorEl  Element after which the slot sits.
     * @param {string}      msg
     * @param {string}      [tone]    'ok' | 'err' | '' (neutral)
     */
    function showInlineStatus(anchorEl, msg, tone) {
        if (!anchorEl) { return; }
        var slot = anchorEl.parentNode &&
            anchorEl.parentNode.querySelector(':scope > .zl-inline-status');
        if (!slot) {
            slot = document.createElement('div');
            slot.className = 'zl-inline-status';
            // Reserve space immediately so first reveal doesn't shift.
            if (anchorEl.nextSibling) {
                anchorEl.parentNode.insertBefore(slot, anchorEl.nextSibling);
            } else {
                anchorEl.parentNode.appendChild(slot);
            }
        }
        slot.textContent = msg || '';
        slot.style.color = (tone === 'err')
            ? 'var(--sys-color-error, #EF4444)'
            : (tone === 'ok' ? 'var(--sys-color-success, #10B981)' : 'var(--sys-text-sec, #475569)');
        // Reveal via opacity only (class drives the transition).
        if (msg) { slot.classList.add('is-visible'); }
        else { slot.classList.remove('is-visible'); }

        // Screen-reader live region (created once, appended to the widget).
        var live = document.getElementById('zl-sr-live');
        if (!live) {
            live = document.createElement('div');
            live.id = 'zl-sr-live';
            live.className = 'zl-sr-live';
            live.setAttribute('aria-live', 'polite');
            live.setAttribute('role', 'status');
            var wrap = $('zl-widget-wrap');
            if (wrap) { wrap.appendChild(live); }
        }
        if (live && msg) { live.textContent = msg; }
    }

    /** How to try once more: Refresh stands with the search buttons, which not everybody has. */
    function tryAgain() {
        var refresh = $('zl-btn-refresh') && (hasPerm('can_generate_test') || hasPerm('can_generate_full'));
        return refresh ? 'Tap Refresh to try again.' : 'Open Leads again to try once more.';
    }

    /**
     * The searches, one row each. One that still runs is watched again from here.
     */
    function loadBatches() {
        if (!hasPerm('view_batch_history')) { return; }

        var container = $('zl-batch-list');
        if (!container) { return; }
        container.innerHTML =
            '<div class="zl-w-loading">Loading searches&hellip;</div>';

        ajaxPost('zl_widget_batches', {})
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data) {
                    container.innerHTML =
                        '<div class="zl-w-empty">No searches yet.</div>';
                    return;
                }
                var batches = resp.data.batches;
                if (!Array.isArray(batches) || batches.length === 0) {
                    container.innerHTML =
                        '<div class="zl-w-empty">No searches yet.</div>';
                    return;
                }
                renderBatchList(batches, container);
                if (isRunning) { disableActions(); }   // drawn again while a search runs: its actions stay held

                // The newest one that still runs is watched again: this page may have been closed meanwhile.
                if (!isRunning) {
                    for (var ri = 0; ri < batches.length; ri++) {
                        var bs = (batches[ri].status || '').toLowerCase();
                        if (bs === 'generating' || bs === 'running' || bs === 'in_progress') {
                            var resumeId = batches[ri].id || batches[ri].batch_id;
                            if (resumeId) {
                                currentBatchId = resumeId;
                                isRunning = true;
                                disableActions();
                                showProgress('Search #' + resumeId + ' is still running…', 0);
                                logMsg('Following search #' + resumeId);
                                pollBatchProgress(resumeId);
                                break;
                            }
                        }
                    }
                }
            })
            .catch(function (err) {
                container.innerHTML =
                    '<div class="zl-w-empty" style="color:var(--sys-tint-error-fg,#991B1B);">Error: ' +
                    escHtml(err.message) + '</div>';
            });
    }

    /**
     * Render batch rows into a container element.
     * @param {Array}       batches
     * @param {HTMLElement}  container
     */
    function renderBatchList(batches, container) {
        var html = '';
        for (var i = 0; i < batches.length; i++) {
            var b = batches[i];

            var batchId    = b.id || b.batch_id || '';
            var tag        = b.batch_tag || '';
            var assignedTo = b.assigned_label || b.assigned_to || '';
            var total      = b.total_leads || 0;
            var contacted  = b.contacted_count || 0;
            var status     = b.status || 'unknown';
            var date       = b.created_at || '';
            var isTest     = (tag && tag.toLowerCase().indexOf('test') !== -1) ||
                             b.is_test === true || b.is_test === 1 || b.is_test === '1';
            var aiSummary  = b.ai_summary || '';
            var isRunningBatch = (status === 'generating' || status === 'running' || status === 'in_progress');

            html += '<div class="zl-w-batch-row' + (isRunningBatch ? ' is-running' : '') + '" data-batch-id="' + escHtml(batchId) + '">';

            if (isRunningBatch) {
                html += '<div class="zl-batch-running-hint">This search is running; it is watched here</div>';
            }

            /* -- header (accessible accordion control) ------------ */
            var leadsDomId = 'zl-batch-leads-' + escHtml(batchId);
            html += '<div class="zl-w-batch-row-header zl-batch-header" data-batch-id="' + escHtml(batchId) +
                    '" role="button" tabindex="0" aria-expanded="false" aria-controls="' + leadsDomId + '">';

            // left
            html += '<div style="display:flex;align-items:center;gap:8px;flex:1;min-width:0;">';
            html += '<span class="zl-w-batch-toggle zl-expand-arrow" aria-hidden="true">' +
                    '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>' +
                    '</span>';

            if (tag) {
                var tagCls = isTest ? 'zl-w-batch-tag zl-w-badge-test' : 'zl-w-batch-tag';
                html += '<span class="' + tagCls + '">' + escHtml(tag) + '</span>';
            }
            if (assignedTo) {
                html += '<span style="font-size:12px;color:var(--sys-text-sec,#475569);white-space:nowrap;' +
                        'overflow:hidden;text-overflow:ellipsis;">' + escHtml(assignedTo) + '</span>';
            }
            html += '<span class="zl-w-batch-count">' +
                    contacted + '/' + total + ' leads</span>';
            html += '</div>';

            // right
            html += '<div class="zl-w-batch-actions">';
            html += statusBadge(status);
            html += '<span class="zl-w-batch-date">' +
                    escHtml(lgWhen(date)) + '</span>';

            // A filed search says what it was filed as and to whom, and opens its group; one that is done and not filed can
            // be filed (its group's queue then sends each picked lead to the CRM).
            if (b.filed === true) {
                html += '<span class="zl-lg-filedtag">Filed · ' + escHtml(b.premise || 'Lead group') +
                        (b.owner_name ? ' · ' + escHtml(b.owner_name) : '') + '</span>';
                html += '<button type="button" class="zl-w-btn zl-w-btn-outline zl-w-btn-sm zl-btn-open-group" data-group-id="' +
                        escHtml(batchId) + '">Open group</button>';
            } else if (b.can_file === true) {
                html += '<button type="button" class="zl-w-btn zl-w-btn-outline zl-w-btn-sm zl-btn-file-jobs" data-batch-id="' +
                        escHtml(batchId) + '" title="Pick the leads to work, and file them as a lead group">' + lgFileWords() + '</button>';
            }
            if (b.can_delete !== false) {
                html += '<button type="button" class="zl-w-btn zl-w-btn-sm zl-btn-delete-batch" data-batch-id="' + escHtml(batchId) + '"' +
                        (b.filed === true ? ' data-filed="1"' : '') +
                        ' style="background:var(--ref-red-600,#DC2626);color:#fff;" title="Delete this search" aria-label="Delete this search">&times;</button>';
            }
            html += '<span class="zl-batch-hint" aria-hidden="true">Tap to view</span>';
            html += '</div>';
            html += '</div>'; // /header

            /* -- expandable leads area ---------------------------- */
            html += '<div class="zl-w-leads-container zl-batch-leads" id="zl-batch-leads-' + escHtml(batchId) +
                    '" style="display:none;"></div>';

            if (aiSummary && aiSummary.length > 10) {
                var summaryId = 'zl-ai-summary-' + escHtml(batchId);
                html += '<div style="padding:0 12px 8px;">';
                html += '<button class="zl-ai-toggle" data-target="' + summaryId + '">';
                html += '<span class="zl-ai-toggle-arrow">▸</span> Ai summary</button>';
                html += '<div class="zl-ai-summary" id="' + summaryId + '">' + escHtml(aiSummary) + '</div>';
                html += '</div>';
            }

            html += '</div>'; // /batch-row
        }

        container.innerHTML = html;
        bindBatchEvents(container);
    }

    /**
     * Produce an inline status badge.
     * @param {string} status
     * @returns {string}
     */
    function statusBadge(status) {
        var statusMap = {
            complete:    'zl-w-status-complete',
            completed:   'zl-w-status-complete',
            finalized:   'zl-w-status-complete',
            running:     'zl-w-status-generating',
            in_progress: 'zl-w-status-generating',
            pending:     'zl-w-status-generating',
            failed:      'zl-w-status-failed',
            error:       'zl-w-status-failed',
            no_matches:  'zl-w-status-nomatch',
            test:        'zl-w-badge-test'
        };
        // An empty result is neutral, not red — and reads 'No matches'.
        var labelMap = { no_matches: 'No matches' };
        var cls = statusMap[status] || '';
        var label = labelMap[status] || ucfirst(status);
        return '<span class="zl-w-batch-status' + (cls ? ' ' + cls : '') + '">' +
               escHtml(label) + '</span>';
    }

    /**
     * Attach click handlers to batch headers and action buttons.
     * @param {HTMLElement} container
     */
    function bindBatchEvents(container) {

        /* expand / collapse (click + keyboard, since headers are role=button) */
        var headers = container.querySelectorAll('.zl-batch-header');
        for (var i = 0; i < headers.length; i++) {
            headers[i].addEventListener('click', handleHeaderClick);
            headers[i].addEventListener('keydown', handleHeaderKeydown);
        }

        /* delete */
        var delBtns = container.querySelectorAll('.zl-btn-delete-batch');
        for (var j = 0; j < delBtns.length; j++) {
            delBtns[j].addEventListener('click', handleDeleteClick);
        }

        /* file it (the pick panel, in the batch's own row), and open the group of a filed one */
        var fileBtns = container.querySelectorAll('.zl-btn-file-jobs');
        for (var fj = 0; fj < fileBtns.length; fj++) {
            fileBtns[fj].addEventListener('click', handleFileClick);
        }
        var openBtns = container.querySelectorAll('.zl-btn-open-group');
        for (var og = 0; og < openBtns.length; og++) {
            openBtns[og].addEventListener('click', function (e) {
                e.stopPropagation();
                lgShowGroup(this.getAttribute('data-group-id'), true);
            });
        }

        /* the Ai summary, shown and put away */
        var aiToggles = container.querySelectorAll('.zl-ai-toggle');
        for (var m = 0; m < aiToggles.length; m++) {
            aiToggles[m].addEventListener('click', function (e) {
                e.stopPropagation();
                var targetId = this.getAttribute('data-target');
                var target = document.getElementById(targetId);
                if (target) {
                    target.classList.toggle('open');
                    this.classList.toggle('open');
                }
            });
        }
    }

    function handleHeaderClick(e) {
        if (e.target.tagName === 'BUTTON' || (e.target.closest && e.target.closest('button'))) { return; }
        var bid = this.getAttribute('data-batch-id');
        toggleBatchLeads(bid, this);
    }

    function handleHeaderKeydown(e) {
        if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
            // Don't hijack activation of a focused inner button.
            if (e.target.tagName === 'BUTTON') { return; }
            e.preventDefault();
            var bid = this.getAttribute('data-batch-id');
            toggleBatchLeads(bid, this);
        }
    }

    function handleDeleteClick(e) {
        e.stopPropagation();
        deleteBatch(this.getAttribute('data-batch-id'), this.getAttribute('data-filed') === '1');
    }

    /** Pick & file from a batch's row: its lead area opens and holds the pick panel. */
    function handleFileClick(e) {
        e.stopPropagation();
        var bid  = this.getAttribute('data-batch-id');
        var host = $('zl-batch-leads-' + bid);
        if (!host) { return; }
        var header = host.parentNode ? host.parentNode.querySelector('.zl-batch-header') : null;
        host.style.display = 'block';
        host.style.maxHeight = 'none';
        host.style.opacity = '1';
        host.dataset.loaded = '1';
        if (header) { header.classList.add('is-open'); header.setAttribute('aria-expanded', 'true'); }
        lgOpenPick(bid, host);
    }

    /**
     * Expand or collapse a batch's lead section.
     * @param {string}      batchId
     * @param {HTMLElement}  headerEl
     */
    function toggleBatchLeads(batchId, headerEl) {
        var div   = $('zl-batch-leads-' + batchId);
        if (!div) { return; }

        var reduce = window.matchMedia &&
            window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        var isClosed = (div.style.display === 'none' || div.style.display === '');

        if (isClosed) {
            /* ---- OPEN ---- */
            div.style.display = 'block';
            if (headerEl) {
                headerEl.classList.add('is-open');
                headerEl.setAttribute('aria-expanded', 'true');
            }
            if (!div.dataset.loaded) { loadBatchLeads(batchId); }

            if (reduce) { return; } // no animation; content just appears

            // Animate from 0 → measured height, then release to auto so
            // late-loading async content (lead cards) isn't clipped.
            div.classList.add('zl-animating');
            div.style.maxHeight = '0px';
            div.style.opacity = '0';
            // Force reflow so the start state is committed before transition.
            // eslint-disable-next-line no-unused-expressions
            div.offsetHeight;
            requestAnimationFrame(function () {
                div.style.maxHeight = Math.max(div.scrollHeight, 400) + 'px';
                div.style.opacity = '1';
            });
            // After the transition, drop the cap so the panel can grow with
            // async lead cards / expanding details.
            var release = function () {
                div.style.maxHeight = 'none';
                div.classList.remove('zl-animating');
                div.removeEventListener('transitionend', release);
            };
            div.addEventListener('transitionend', release);
            // (transitionend does not always come)
            setTimeout(release, 400);
        } else {
            /* ---- CLOSE ---- */
            if (headerEl) {
                headerEl.classList.remove('is-open');
                headerEl.setAttribute('aria-expanded', 'false');
            }
            if (reduce) {
                div.style.display = 'none';
                return;
            }
            // Animate current height → 0, then hide.
            div.classList.add('zl-animating');
            div.style.maxHeight = div.scrollHeight + 'px';
            // eslint-disable-next-line no-unused-expressions
            div.offsetHeight;
            requestAnimationFrame(function () {
                div.style.maxHeight = '0px';
                div.style.opacity = '0';
            });
            var done = function () {
                div.style.display = 'none';
                div.style.maxHeight = '';
                div.style.opacity = '';
                div.classList.remove('zl-animating');
                div.removeEventListener('transitionend', done);
            };
            div.addEventListener('transitionend', done);
            setTimeout(done, 400);
        }
    }

    /* ================================================================
     *  BATCH LEADS (expand view)
     * ================================================================ */

    /**
     * Fetch leads for a specific batch and render lead cards.
     * @param {string} batchId
     */
    function loadBatchLeads(batchId) {
        var div = $('zl-batch-leads-' + batchId);
        if (!div) { return; }
        div.innerHTML =
            '<div class="zl-w-loading">Loading leads&hellip;</div>';

        ajaxPost('zl_get_batch_leads', { batch_id: batchId })
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data) {
                    div.innerHTML =
                        '<div class="zl-w-empty">No leads found.</div>';
                    div.dataset.loaded = '1';
                    return;
                }
                var leads = resp.data.leads;
                if (!Array.isArray(leads) || leads.length === 0) {
                    div.innerHTML =
                        '<div class="zl-w-empty">No leads in this search.</div>';
                    div.dataset.loaded = '1';
                    return;
                }
                // A search still running may yet drop its leads: they are shown, not worked.
                var bst = resp.data.batch && resp.data.batch.status ? String(resp.data.batch.status) : '';
                var stillRunning = (bst === 'running' || bst === 'generating');
                renderLeadCards(leads, div, batchId, stillRunning);
                if (stillRunning) {
                    div.insertAdjacentHTML('afterbegin', '<div class="zl-w-empty">This search is still running. Its leads can be worked once it has finished.</div>');
                }
                div.dataset.loaded = '1';
            })
            .catch(function (err) {
                div.innerHTML =
                    '<div class="zl-w-empty" style="color:var(--sys-tint-error-fg,#991B1B);">Error: ' +
                    escHtml(err.message) + '</div>';
            });
    }

    /**
     * Render lead cards.
     * @param {Array}       leads
     * @param {HTMLElement}  container
     * @param {string}      batchId
     * @param {boolean}     [noActions]  Show the leads without the buttons to work them.
     */
    function renderLeadCards(leads, container, batchId, noActions) {
        var html = '';
        for (var i = 0; i < leads.length; i++) {
            html += buildLeadCard(leads[i], batchId, !!noActions);
        }
        container.innerHTML = html;
        bindLeadEvents(container);
    }


    /* ---- card builder -------------------------------------------- */

    /** Is this invoice line no purchase (a discount, a deposit, the tax)? The words are the business's own, from the settings. */
    function notBought(name) {
        var line = String(name).toLowerCase(), words = lgData().ignoredLines || [], apart = /[^a-z0-9]/;
        for (var i = 0; i < words.length; i++) {
            for (var at = words[i] ? line.indexOf(words[i]) : -1; at !== -1; at = line.indexOf(words[i], at + 1)) {
                var end = at + words[i].length;
                if (!apart.test(words[i].slice(-1)) && line.charAt(end) === 's') { end++; }
                if ((at === 0 || apart.test(line.charAt(at - 1))) &&
                    (end >= line.length || apart.test(words[i].slice(-1)) || apart.test(line.charAt(end)))) { return true; }
            }
        }
        return false;
    }

    /**
     * What a card shows of a lead, and its buttons. buildLeadCard() below adds how far it is, its notes and forwarding.
     * @param {Object} lead
     * @param {string} batchId
     * @param {boolean} [noActions]  Leave out the row of buttons (a lead being picked, or of a search still running).
     * @returns {string}
     */
    function leadCardBase(lead, batchId, noActions) {
        var leadId          = lead.id || '';
        var firstName       = lead.first_name || '';
        var lastName        = lead.last_name || '';
        var name            = (firstName + ' ' + lastName).trim();
        if (!name) { name = lead.organization || 'Customer'; }
        var score           = lead.score !== undefined ? Math.round(parseFloat(lead.score)) : 0;
        var contactStatus   = lead.contact_status || 'pending';
        var location        = lead.city || '';   // the whole place: "Springfield, IL 62704"
        var email           = lead.email || '';
        var phone           = lead.phone || '';
        var purchaseSummary = lead.purchase_summary || '';
        var purchaseHist    = lead.purchase_history || '';
        var spNotes         = lead.salesperson_notes || '';
        var isSkipped       = (contactStatus === 'skipped');
        var isContacted     = (contactStatus === 'contacted');

        // What they bought, and the day of the first of it
        var purchaseDate    = '';
        var purchaseItems   = [];
        try {
            var parsed = typeof purchaseHist === 'string' ? JSON.parse(purchaseHist) : purchaseHist;
            if (Array.isArray(parsed)) {
                purchaseItems = parsed;
                for (var pi = 0; pi < parsed.length; pi++) {
                    if (parsed[pi].date && parsed[pi].name && !notBought(parsed[pi].name)) {
                        if (!purchaseDate || parsed[pi].date < purchaseDate) {
                            purchaseDate = parsed[pi].date;
                        }
                    }
                }
            }
        } catch (e) { /* not valid JSON */ }

        var h = '';
        h += '<div class="zl-w-lead-card' + (isSkipped ? ' zl-skipped' : '') + (isContacted ? ' zl-contacted' : '') +
             '" data-lead-id="' + escHtml(leadId) + '" data-batch-id="' + escHtml(batchId) + '">';

        /* ─── HEADER: Score + Name + Location + Status ─────────── */
        h += '<div class="zl-lc-header">';

        // Score badge with meaningful label
        var scoreClass = score >= 70 ? 'high' : (score >= 50 ? 'mid' : 'low');
        var scoreMeaning = score >= 80 ? 'Very promising' : (score >= 70 ? 'Strong prospect' : (score >= 50 ? 'Worth a check-in' : 'Lower priority'));
        h += '<div class="zl-lc-score-wrap">';
        h += '<div class="zl-lc-score ' + scoreClass + '">' + score + '</div>';
        h += '<div class="zl-lc-score-label">' + escHtml(scoreMeaning) + '</div>';
        h += '</div>';

        h += '<div class="zl-lc-identity">';
        h += '<div class="zl-lc-name">' + escHtml(name) + '</div>';
        if (location) {
            h += '<div class="zl-lc-location">' + escHtml(location) + '</div>';
        }
        h += '</div>';

        // Status chip
        var statusLabel = isSkipped ? 'Skipped' : (isContacted ? 'Contacted' : 'Pending');
        var statusClass = isSkipped ? 'skipped' : (isContacted ? 'contacted' : 'pending');
        h += '<div class="zl-lc-status ' + statusClass + '">' + statusLabel + '</div>';
        h += '</div>';

        /* ─── WHAT THEY BOUGHT ────────────────────────────────── */
        if (purchaseSummary) {
            h += '<div class="zl-lc-why">';
            h += '<span class="zl-lc-why-label">Purchased:</span> ' + escHtml(purchaseSummary);
            if (purchaseDate) {
                h += ' <span class="zl-lc-date">(' + escHtml(purchaseDate) + ')</span>';
            }
            h += '</div>';
        }

        /* ─── CALL-BACK DAY, set when a call was logged ────────── */
        var callOn = lcMonD(lead.callback_on);
        if (callOn) {
            h += '<div class="zl-lc-callback">Call back ' + escHtml(callOn) + '</div>';
        }

        /* ─── ACTION ROW: Email / Call / Log call / Contacted / Skip ──────── */
        if (!noActions) {
        h += '<div class="zl-lc-actions">';
        callBack[String(leadId)] = String(lead.callback_on || '');   // the call panel starts with it

        // Email: a draft written for this customer, in the card's panel. None for one who asked not to be emailed.
        if (email && hasPerm('view_contact_info')) {
            var ids  = ' data-lead-id="' + escHtml(leadId) + '" data-batch-id="' + escHtml(batchId) + '"';
            var mine = mailOf(leadId);
            mine.to  = lgPv() ? '' : email;   // a Privacy View account's leads carry stand-ins, and it has no mail app
            mine.who = { first: String(firstName).trim(), summary: purchaseSummary, date: purchaseDate };
            if (lgFlag(lead.no_email)) {
                h += '<span class="zl-lc-noemail">Asked not to be emailed</span>';
                if (lgFlag(lead.no_email_undo)) { h += '<button type="button" class="zl-lc-btn zl-lc-emailok zl-btn-email-allow"' + ids + '>Allow email</button>'; }
            } else {
                h += '<button type="button" class="zl-lc-btn zl-lc-email zl-btn-email"' + ids + ' title="Email ' + escHtml(name) + '">';
                h += '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/></svg>';
                h += ' Email</button>';
            }
        }

        // Phone button: the link opens the dialer, and the card asks how the call went
        if (phone && hasPerm('view_contact_info') && !lgPv()) {
            h += '<a href="tel:' + escHtml(phone.replace(/[^+\d]/g, '')) + '" class="zl-lc-btn zl-lc-phone zl-btn-call" data-call-lead="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '" title="Call ' + escHtml(name) + '">';
            h += '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.127.96.361 1.903.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.907.339 1.85.573 2.81.7A2 2 0 0 1 22 16.92z"/></svg>';
            h += ' Call</a>';
        }

        // Log call: how a call went, wherever it was made from
        if (hasPerm('can_mark_contacted')) {
            h += '<button type="button" class="zl-lc-btn zl-lc-logcall zl-btn-log-call" data-lead-id="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '">Log call</button>';
        }

        // Contacted button
        if (hasPerm('can_mark_contacted') && !isContacted) {
            h += '<button class="zl-lc-btn zl-lc-contacted zl-btn-contacted" data-lead-id="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '">✓ Contacted</button>';
        }

        // Skip button — one-click, no dialog
        if (hasPerm('can_mark_contacted') && !isSkipped && !isContacted) {
            h += '<button class="zl-lc-btn zl-lc-skip zl-btn-skip-instant" data-lead-id="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '">Skip</button>';
        }
        if (isSkipped) {
            h += '<button class="zl-lc-btn zl-lc-unskip zl-btn-unskip" data-lead-id="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '">Undo Skip</button>';
        }

        // Create now: for a lead that never reached the CRM (the server says which)
        var recoverable = (lead.crm_recoverable === 1 || lead.crm_recoverable === '1' || lead.crm_recoverable === true);
        if (recoverable && hasPerm('can_sync_nutshell')) {
            h += '<button class="zl-lc-btn zl-lc-recover zl-btn-recover" data-lead-id="' + escHtml(leadId) +
                 '" data-batch-id="' + escHtml(batchId) + '" title="This lead never reached the CRM. Create it there now; it is never made twice.">Create now</button>';
        }

        h += '</div>';
        // The card's own panel, opened by a button of its row (the email, or "How did it go?")
        h += '<div class="zl-lc-panel" data-panel-lead="' + escHtml(leadId) + '" hidden></div>';
        }

        /* ─── PURCHASE HISTORY ─────────────────────────────────── */
        if (purchaseItems.length > 0) {
            h += '<details class="zl-lc-purchase">';
            h += '<summary>Purchase History (' + purchaseItems.length + (purchaseItems.length === 1 ? ' item' : ' items') + ')</summary>';
            h += '<div class="zl-lc-purchase-list">';
            for (var p = 0; p < purchaseItems.length; p++) {
                var item = purchaseItems[p];
                var itemName = item.name || '';
                if (notBought(itemName)) { continue; }
                var itemDesc = item.description || '';
                var itemQty  = Number(item.qty) || 1;
                var itemAmt  = item.amount || 0;
                var itemDate = item.date || '';
                h += '<div class="zl-lc-purchase-item">';
                h += '<div class="zl-lc-pi-name">' + escHtml(itemName);
                if (itemQty > 0 && itemQty !== 1) { h += ' <span class="zl-lc-pi-qty">×' + escHtml(window.ZDZ && window.ZDZ.ui && window.ZDZ.ui.typedNumber ? window.ZDZ.ui.typedNumber(itemQty) : String(itemQty)) + '</span>'; }
                h += '</div>';
                if (itemDesc) {
                    h += '<div class="zl-lc-pi-desc">' + escHtml(itemDesc.substring(0, 80)) + (itemDesc.length > 80 ? '…' : '') + '</div>';
                }
                h += '<div class="zl-lc-pi-meta">';
                if (itemDate) { h += '<span>' + escHtml(itemDate) + '</span>'; }
                if (itemAmt > 0) { h += '<span>' + escHtml(moneySign()) + Number(itemAmt).toLocaleString() + '</span>'; }
                h += '</div>';
                h += '</div>';
            }
            h += '</div></details>';
        }

        /* ─── NOTES ────────────────────────────────────────────── */
        if (spNotes) {
            h += '<details class="zl-lc-sp-notes">';
            h += '<summary>Notes</summary>';
            h += '<div class="zl-lc-sp-body">' + escHtml(spNotes) + '</div>';
            h += '</details>';
        }

        h += '</div>'; // /lead-card
        return h;
    }

    /**
     * The plain email to a past customer, used when no draft can be written for them (mailFailed). Its sentences come from the
     * server (zlWidgetData.emailVoice, the zl_email_voice filter), with the marks {name} {product} {time} {signName} {phone}.
     * A name or a phone that is not known leaves its line out. opts.pick: which of the openings and offers, so that one lead's
     * email reads the same each time.
     */
    function buildCheckInEmail(firstName, purchaseSummary, purchaseDate, opts) {
        var name  = firstName || 'there';
        var wd    = (typeof zlWidgetData !== 'undefined') ? zlWidgetData : {};
        var voice = wd.emailVoice || {};

        var signName = wd.userEmailName || '';
        var phone    = wd.userPhone || wd.companyPhone || '';

        var rawProduct = '';
        var productFilter = (opts && opts.lastProductFilter) ? opts.lastProductFilter : '';
        if (productFilter) {
            rawProduct = productFilter;
        } else if (purchaseSummary) {
            var items = purchaseSummary.split(',');
            for (var i = 0; i < items.length; i++) {
                var item = items[i].trim();
                if (item && !notBought(item)) {
                    rawProduct = item; break;
                }
            }
        }
        var productPhrase = humanizeProduct(rawProduct);
        var timeRef       = humanizeTimeRef(purchaseDate);

        var openers = (voice.openers && voice.openers.length) ? voice.openers
            : ['It’s been {time} since we completed your order.'];
        var offers  = (voice.offers && voice.offers.length) ? voice.offers
            : ['If there’s anything else we can help with, I’d be glad to take a look.'];

        var v = Math.abs(parseInt((opts && opts.pick) || 0, 10) || 0);
        function fill(s) {
            return String(s)
                .replace(/\{product\}/g, productPhrase)
                .replace(/\{time\}/g, timeRef)
                .replace(/\{name\}/g, name)
                .replace(/\{signName\}/g, signName)
                .replace(/\{phone\}/g, phone);
        }

        var body = 'Hi ' + name + ',\n\n';
        body += fill(openers[v % openers.length]) + '\n\n';
        body += fill(offers[v % offers.length]);
        if (signName) { body += '\n\n' + signName; }
        if (phone)    { body += (signName ? '\n' : '\n\n') + phone; }
        return body;
    }

    /**
     * What to call a purchase in an email: the business's own phrase for it (zlWidgetData.productHumanize, { match, phrase }
     * each, the first that fits; the zl_product_humanize_map filter), else "the items we provided" (the voice's
     * fallback_product). An invoice line is never quoted as it stands.
     */
    function humanizeProduct(raw) {
        var wd = (typeof zlWidgetData !== 'undefined') ? zlWidgetData : {};
        var fallback = (wd.emailVoice && wd.emailVoice.fallback_product)
            ? wd.emailVoice.fallback_product : 'the items we provided';
        if (!raw) { return fallback; }
        var p = String(raw).toLowerCase()
             .replace(/\(x?\d+\)/g, ' ')
             .replace(/\b\d{4}[\/\-]\d{1,2}([\/\-]\d{1,2})?\b/g, ' ')
             .replace(/[#|]+/g, ' ')
             .replace(/\s{2,}/g, ' ')
             .trim();
        var map = (wd.productHumanize && wd.productHumanize.length) ? wd.productHumanize : [];
        for (var i = 0; i < map.length; i++) {
            var m = (map[i] && map[i].match) ? String(map[i].match).toLowerCase() : '';
            if (m && p.indexOf(m) !== -1) { return map[i].phrase || fallback; }
        }
        return fallback;
    }

    /**
     * How long ago, the way a person says it.
     */
    function humanizeTimeRef(purchaseDate) {
        if (!purchaseDate) { return 'a little while'; }
        var d = new Date(purchaseDate);
        if (isNaN(d.getTime())) { return 'a little while'; }
        var now = new Date();
        var months = Math.round((now - d) / (30 * 24 * 60 * 60 * 1000));

        if (months <= 1)  { return 'about a month'; }
        if (months <= 3)  { return 'a few months'; }
        if (months <= 6)  { return 'several months'; }
        if (months <= 11) { return 'nearly a year'; }
        if (months <= 14) { return 'about a year'; }
        if (months <= 30) { return 'a couple of years'; }
        if (months <= 48) { return 'a few years'; }
        return 'quite a while';
    }

    /**
     * Create now: make a lead in the CRM that never got there.
     * @param {string} leadId
     * @param {string} batchId
     * @param {HTMLElement} btn
     */
    function recoverLead(leadId, batchId, btn) {
        if (!leadId) { return; }
        if (btn) { btn.disabled = true; btn.textContent = 'Creating\u2026'; }
        ajaxPost('zl_retry_lead', { lead_id: leadId })
            .then(function (resp) {
                var d = (resp && resp.data) ? resp.data : {};
                if (resp && resp.success) {
                    if (btn) {
                        btn.textContent = (d.action === 'adopted') ? '\u2713 It was there' : '\u2713 Created';
                        btn.classList.add('zl-lc-recover-done');
                    }
                    logMsg('Lead ' + leadId + ': ' + (d.label || 'created in the CRM.'));
                    setTimeout(function () { reloadBatchLeads(batchId); }, 800);
                } else {
                    var label = (d && d.label) ? d.label : (extractMsg(resp) || 'The CRM did not take it.');
                    var retryable = !(d && d.retryable === false);
                    if (btn) {
                        btn.disabled = !retryable;   // a wrong sign-in is not tried away
                        btn.textContent = retryable ? 'Try again' : label;
                    }
                    logMsg('Lead ' + leadId + ' is not in the CRM: ' + label);
                }
            })
            .catch(function (err) {
                if (btn) { btn.disabled = false; btn.textContent = 'Try again'; }
                logMsg('The connection failed: ' + err.message);
            });
    }

    /** The buttons leadCardBase() draws. */
    function bindLeadButtons(container) {

        /* Something to say about a lead whose card has just been drawn again (leadNotes) */
        Object.keys(leadNotes).forEach(function (id) {
            var there = Array.prototype.some.call(container.querySelectorAll('.zl-lc-btn[data-lead-id]'), function (b) {
                return b.getAttribute('data-lead-id') === id;
            });
            if (there) {
                var note = leadNotes[id];
                delete leadNotes[id];
                leadSay(id, note.msg, note.tone);
            }
        });

        /* Email: the draft for this customer; Allow email: for one who had asked not to be emailed */
        Array.prototype.forEach.call(container.querySelectorAll('.zl-btn-email, .zl-btn-email-allow'), function (b) {
            b.addEventListener('click', function (e) {
                e.stopPropagation();
                var lid = b.getAttribute('data-lead-id'), bid = b.getAttribute('data-batch-id');
                if (b.classList.contains('zl-btn-email-allow')) { noEmail(lid, bid, false); }
                else { lcToggle(b.closest('.zl-w-lead-card'), 'mail', lid, bid); }
            });
        });

        /* Call (the link still opens the dialer) and Log call: "How did it go?" */
        var callBtns = container.querySelectorAll('.zl-btn-call, .zl-btn-log-call');
        for (var cb = 0; cb < callBtns.length; cb++) {
            callBtns[cb].addEventListener('click', function (e) {
                e.stopPropagation();
                var card   = this.closest('.zl-w-lead-card');
                var dialed = this.classList.contains('zl-btn-call');
                if (dialed && !hasPerm('can_mark_contacted')) { return; }
                var panel = lcPanel(card);
                if (dialed && panel && !panel.hidden && panel.getAttribute('data-kind') === 'call') { return; }   // calling again keeps it open
                lcToggle(card, 'call', this.getAttribute(dialed ? 'data-call-lead' : 'data-lead-id'), this.getAttribute('data-batch-id'));
            });
        }

        /* Create now */
        var rBtns = container.querySelectorAll('.zl-btn-recover');
        for (var ri = 0; ri < rBtns.length; ri++) {
            rBtns[ri].addEventListener('click', function (e) {
                e.stopPropagation();
                recoverLead(this.getAttribute('data-lead-id'), this.getAttribute('data-batch-id'), this);
            });
        }

        /* Contacted */
        var cBtns = container.querySelectorAll('.zl-btn-contacted');
        for (var i = 0; i < cBtns.length; i++) {
            cBtns[i].addEventListener('click', function (e) {
                e.stopPropagation();
                markContacted(
                    this.getAttribute('data-lead-id'),
                    this.getAttribute('data-batch-id')
                );
            });
        }

        /* Skip: the card dims at once, and offers Undo */
        var sInstBtns = container.querySelectorAll('.zl-btn-skip-instant');
        for (var si = 0; si < sInstBtns.length; si++) {
            sInstBtns[si].addEventListener('click', function (e) {
                e.stopPropagation();
                var btn = this;
                var lid = btn.getAttribute('data-lead-id');
                var bid = btn.getAttribute('data-batch-id');
                var card = btn.closest('.zl-w-lead-card') || document.querySelector('[data-lead-id="' + lid + '"]');
                if (!card) return;
                if (leadBusy[lid]) { return; }   // this lead's last request is still out
                leadBusy[lid] = true;

                // 1. Add skipped class (dims the card)
                card.classList.add('zl-skipped');

                // 2. Update status chip
                var chip = card.querySelector('.zl-lc-status');
                if (chip) {
                    chip.className = 'zl-lc-status skipped';
                    chip.textContent = 'SKIPPED';
                }

                // 3. Replace the actions row with just an Undo button, and put its open panel away
                lcClose(lcPanel(card));
                var actionsRow = card.querySelector('.zl-lc-actions');
                if (actionsRow) {
                    actionsRow.innerHTML =
                        '<button class="zl-lc-btn zl-lc-unskip zl-btn-unskip-live" ' +
                        'data-lead-id="' + lid + '" data-batch-id="' + bid + '">↩ Undo Skip</button>';

                    // Bind the undo button immediately
                    var undoBtn = actionsRow.querySelector('.zl-btn-unskip-live');
                    if (undoBtn) {
                        undoBtn.addEventListener('click', function (ue) {
                            ue.stopPropagation();
                            var uBtn = this;
                            uBtn.disabled = true;
                            uBtn.textContent = 'Restoring…';

                            ajaxPost('zl_update_contact_status', {
                                lead_id: lid,
                                contact_status: 'pending',
                                contact_notes: ''
                            }).then(function () {
                                loadStats();
                                lgRefreshAfterAction(bid);   // a clean card, wherever it is shown
                            }).catch(function () {
                                uBtn.disabled = false;
                                uBtn.textContent = '↩ Undo Skip';
                            });
                        });
                    }
                }

                // 4. Collapse the purchase history and other expandable content
                var details = card.querySelectorAll('details');
                for (var di = 0; di < details.length; di++) {
                    details[di].removeAttribute('open');
                }

                // 5. Fire AJAX to persist the skip
                ajaxPost('zl_update_contact_status', {
                    lead_id: lid,
                    contact_status: 'skipped',
                    contact_notes: ''
                }).then(function (resp) {
                    delete leadBusy[lid];
                    if (!resp || !resp.success) {
                        // refused (its search still running, not this person's lead): drawn again as it is, and said
                        lcNote(lid, 'Not skipped: ' + extractMsg(resp), 'err', true);
                        lgRefreshAfterAction(bid);
                        return;
                    }
                    loadStats();
                    if (lgGroupIsOpen(bid)) { lgShowGroup(bid, false); }   // its counts, and Close or Reopen
                }).catch(function (err) {
                    delete leadBusy[lid];
                    lcNote(lid, 'Not skipped: ' + (err && err.message ? err.message : 'the connection failed') + '.', 'err', true);
                    lgRefreshAfterAction(bid);
                });
            });
        }

        /* Undo Skip — for cards that loaded from server as skipped */
        var unskipBtns = container.querySelectorAll('.zl-btn-unskip');
        for (var ui = 0; ui < unskipBtns.length; ui++) {
            unskipBtns[ui].addEventListener('click', function (e) {
                e.stopPropagation();
                var btn = this;
                var lid = btn.getAttribute('data-lead-id');
                var bid = btn.getAttribute('data-batch-id');

                btn.disabled = true;
                btn.textContent = 'Restoring…';

                ajaxPost('zl_update_contact_status', {
                    lead_id: lid,
                    contact_status: 'pending',
                    contact_notes: ''
                }).then(function () {
                    loadStats();
                    lgRefreshAfterAction(bid);   // a clean card, wherever it is shown
                }).catch(function () {
                    btn.disabled = false;
                    btn.textContent = '↩ Undo Skip';
                });
            });
        }

    }

    /* ================================================================
     *  LEAD ACTIONS
     * ================================================================ */

    /*
     * One lead's own busy state: while its request is out, that lead's buttons wait and everything else goes on, a search
     * running included. leadBusy holds the leads with a request out; leadNotes what to say about a lead once its card has
     * been drawn again.
     */
    var leadBusy  = {};
    var leadNotes = {};
    var callBack  = {};   // lead id -> its call-back day ('Y-m-d' or ''), as the list says

    /** This lead's buttons, wherever its card is shown. */
    function leadBtns(leadId) {
        var out = [], all = document.querySelectorAll('#zl-widget-wrap .zl-lc-btn[data-lead-id]');
        for (var i = 0; i < all.length; i++) {
            if (String(all[i].getAttribute('data-lead-id')) === String(leadId)) { out.push(all[i]); }
        }
        return out;
    }

    /** Its request is out, or back: its buttons are held (dimmed, their words still there) or free again. */
    function leadSetBusy(leadId, on) {
        leadBtns(leadId).forEach(function (b) {
            b.disabled = !!on;
            if (on) { b.setAttribute('aria-busy', 'true'); } else { b.removeAttribute('aria-busy'); }
        });
        if (on) { leadBusy[leadId] = true; } else { delete leadBusy[leadId]; }
    }

    /** Say something about a lead beside its buttons (tone 'err' or 'ok'), and in the log. False when it has none on screen. */
    function leadSay(leadId, msg, tone) {
        logMsg(msg, true);
        var bs = leadBtns(leadId);
        if (!bs.length) { return false; }
        showInlineStatus(bs[0].closest('.zl-lc-actions') || bs[0].parentNode, msg, tone || 'err');
        return true;
    }

    /** The same, now if the lead's buttons are shown, else (or with `later`) once its card is drawn again. */
    function lcNote(leadId, msg, tone, later) {
        if (later || !leadSay(leadId, msg, tone)) { leadNotes[leadId] = { msg: msg, tone: tone || 'err' }; }
    }

    /* ---- the card's panel -------------------------------------------- */

    var LC_OUTCOMES = [['talked', 'Talked with them'], ['left_message', 'Left a message'], ['no_answer', 'No answer'], ['wrong_number', 'Wrong number']];

    /** A 'Y-m-d' as "Dec 9" ('' when it is not a day). It is a day, so no time zone moves it. */
    function lcMonD(ymd) {
        var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(String(ymd || ''));
        if (!m) { return ''; }
        var d = new Date(Date.UTC(+m[1], +m[2] - 1, +m[3]));
        if (d.getUTCMonth() !== +m[2] - 1 || d.getUTCDate() !== +m[3]) { return ''; }
        return dayText(d, { timeZone: 'UTC', month: 'short', day: 'numeric' });
    }

    /** This device's day as 'Y-m-d', so many days on. */
    function lcYmd(plusDays) {
        var d = new Date();
        d.setDate(d.getDate() + (plusDays || 0));
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    function lcPanel(card) { return card ? card.querySelector('.zl-lc-panel') : null; }

    function lcSay(panel, msg, tone) {
        var m = panel ? panel.querySelector('.zl-lc-mail-msg') : null;
        if (!m) { return; }
        m.textContent = msg || '';
        m.className = 'zl-lc-mail-msg' + (tone === 'err' ? ' is-err' : (tone === 'ok' ? ' is-ok' : ''));
    }

    function lcClose(panel) {
        if (!panel) { return; }
        panel.hidden = true;
        panel.innerHTML = '';
        panel.removeAttribute('data-kind');
        panel.onclick = null;
    }

    /** Open the card's panel of this kind, or close it when it is the one open. Never while the lead's request is out. */
    function lcToggle(card, kind, leadId, batchId) {
        var panel = lcPanel(card);
        if (!panel || !leadId || leadBusy[leadId]) { return; }
        if (!panel.hidden && panel.getAttribute('data-kind') === kind) { lcClose(panel); return; }
        if (kind === 'call') { callOpen(panel, leadId, batchId); } else { mailOpen(panel, leadId, batchId, false); }
    }

    /* ---- the email ---------------------------------------------------- */

    /*
     * Email opens the card's panel with a draft the server wrote for this one customer: To, Subject and Message, then Send, or
     * Open in Mail and Sent it.
     *
     *   Send              five seconds in the row of buttons, with Undo, and only then the one request. It is never made again
     *                     by itself. The five seconds stop, and the card says so, the moment it cannot be seen: drawn again,
     *                     its search folded, the app put away, the page hidden.
     *   it may have gone  is said, never tried again: "It went" or "It didn't go" where this person can say, else Close.
     *   their edits       stay with the draft while the page is open: Email shows it again, and Try another asks first.
     *   within a day      the server says when this customer was emailed. "Send another anyway" sends after the same seconds.
     *   no draft          the business's plain email, for the person's own mail app, when the server offers it.
     *
     * The server checks all of it again: this is only what the person sees. A Privacy View account reads its draft and sends
     * exactly that one, to its administrator. A customer who asked not to be emailed has no Email button at all.
     */
    var LC_COUNTDOWN_S = 5;
    var LC_SUBJECT_MAX = 200;
    var LC_BODY_MAX    = 10000;
    var LC_GAP         = /\[[^\]\n]{1,40}\]/;   // "[name]": left open by the writer
    /*
     * A lead's email as this page knows it, by lead id:
     *   to, who          its address, for Open in Mail ('' for a Privacy View account); first name, purchase and its day, for the plain email
     *   d, subject, body the server's draft (null: none), and what the two fields hold now
     *   opened, handed   Open in Mail was pressed; the words the mail app was given
     *   unsure           the number of an email of theirs that may have gone (-1: not one this card can settle)
     *   recent           the number of the email they had within a day, once the server spoke of it
     *   count            the five seconds that are running
     */
    var mails = {};

    function mailOf(leadId) {
        var k = String(leadId);
        if (!mails[k]) { mails[k] = { to: '', who: { first: '', summary: '', date: '' }, d: null, count: null }; }
        return mails[k];
    }
    /** The draft is done with: sent, closed, or written anew. */
    function mailForget(leadId, d) {
        var m = mailOf(leadId);
        m.d = d || null;
        m.subject = d ? String(d.subject || '') : '';
        m.body    = d ? String(d.body || '') : '';
        m.opened  = false;
        m.handed  = null;
        m.unsure  = 0;
        m.recent  = 0;
    }

    /** What a request that was refused before anything was done said: the server's words, or that the page is too old. '' for any other failure. */
    function refusedWords(err, then) {
        if (!err || !(err.status >= 400 && err.status < 500)) { return ''; }
        return err.said || ('this page has expired. ' + then);
    }
    function failedWords(err) { return refusedWords(err, 'Reload it and try again.') || 'the connection failed. Try again.'; }

    /** Can the person not see this panel? It left the page, takes no room (its search is folded), or its app was put away. */
    function lcOutOfSight(panel) {
        if (!panel.isConnected || !panel.getClientRects().length) { return true; }
        try { if (window.getComputedStyle(panel).visibility === 'hidden') { return true; } } catch (e) { /* noop */ }
        var parked = panel.closest('.zdz-parked');
        return !!parked && !parked.classList.contains('zdz-parked-live');
    }

    function mailHref(leadId, subject, body) {
        // a mail app drops a lone line feed, and the paragraphs with it: each is written as CR LF
        return 'mailto:' + encodeURIComponent(mailOf(leadId).to) + '?subject=' + encodeURIComponent(subject) +
               '&body=' + encodeURIComponent(String(body).replace(/\r\n|\r|\n/g, '\r\n'));
    }

    /** The plain email. The same one for a lead every time, so that marking it as sent twice is seen as one. */
    function mailPlain(leadId) {
        var who = mailOf(leadId).who, n = parseInt(leadId, 10) || 0;
        var voice = lgData().emailVoice || {};
        var subjects = voice.subjects && voice.subjects.length ? voice.subjects : ['Checking in, {name}'];
        var filter = $('zl-filter-product');
        return {
            subject: String(subjects[n % subjects.length]).replace(/\{name\}/g, who.first).replace(/^[\s,]+|[\s,]+$/g, ''),
            body: buildCheckInEmail(who.first, who.summary, who.date, { lastProductFilter: filter ? filter.value : '', pick: n })
        };
    }

    function mailBtn(leadId, cls, words) {
        return '<button type="button" class="zl-lc-btn ' + cls + '" data-lead-id="' + escHtml(String(leadId)) + '">' + escHtml(words) + '</button>';
    }
    var MAIL_CLOSE = '<button type="button" class="zl-lc-btn zl-lc-mail-close">Close</button>';   // no lead id: never held
    /** "They asked not to be emailed", for whoever may say it. */
    function mailStopLink() {
        return lgPv() ? '' : '<button type="button" class="zl-lc-mail-link zl-lc-mail-noemail">They asked not to be emailed</button>';
    }

    /** The panel holds only this, and Close. Pressing Email starts again. */
    function mailSay(panel, msg, tone) {
        panel.removeAttribute('data-kind');
        panel.innerHTML = '<div class="zl-lc-mail"><div class="zl-lc-mail-msg" role="status"></div><div class="zl-lc-mail-acts">' + MAIL_CLOSE + '</div></div>';
        panel.onclick = function (e) { if (e.target.closest('.zl-lc-mail-close')) { e.stopPropagation(); lcClose(panel); } };
        lcSay(panel, msg, tone);
    }

    /** Email: the lead's draft as it was left, or a new one. */
    function mailOpen(panel, leadId, batchId, again) {
        var m = mailOf(leadId);
        if (leadBusy[leadId] || m.count) { return; }
        panel.hidden = false;
        panel.setAttribute('data-kind', 'mail');
        if (m.d && !again) {
            // What the server said is some minutes old: Send asks it again. Open in Mail waits no longer (Sent it is checked too).
            if (m.unsure === -1) { m.unsure = 0; }
            if (m.d.heads_up) { m.d.heads_up.hold = false; }
            m.recent = 0;
            mailRender(panel, leadId, batchId);
            return;
        }
        panel.onclick = null;
        panel.innerHTML = '<div class="zl-lc-mail"><div class="zl-lc-mail-msg" role="status">Writing a draft…</div></div>';
        leadSetBusy(leadId, true);
        ajaxPost('zl_draft_email', { lead_id: leadId, again: again ? 1 : 0 }, { retries: 0, timeoutMs: 120000 })
            .then(function (resp) {
                leadSetBusy(leadId, false);
                var d = resp && resp.data && typeof resp.data === 'object' ? resp.data : {};
                if (resp && resp.success && d.draft_id) {
                    mailForget(leadId, d);
                    if (panel.isConnected) { mailRender(panel, leadId, batchId); }
                    else { lcNote(leadId, 'The draft is written. Press Email to see it.', 'ok'); }
                    return;
                }
                mailFailed(panel, leadId, batchId, extractMsg(resp), d);
            })
            .catch(function (err) {
                leadSetBusy(leadId, false);
                mailFailed(panel, leadId, batchId, failedWords(err), {});
            });
    }

    /**
     * No draft. The last one, with its edits, is shown again when there is one. Else, when the server offers it (d.fallback),
     * the plain email for the person's own mail app, with what Send would have said about this customer (d.heads_up).
     */
    function mailFailed(panel, leadId, batchId, why, d) {
        var m = mailOf(leadId);
        if (!panel.isConnected) { lcNote(leadId, 'No draft: ' + why, 'err'); return; }
        if (m.d) {
            mailRender(panel, leadId, batchId);
            lcSay(panel, 'No other draft: ' + why, 'err');
            return;
        }
        if (d.no_email) { mailSay(panel, why, 'err'); return; }
        var heads = d.heads_up && d.heads_up.message ? d.heads_up : null;
        if (!d.fallback || !m.to || lgPv()) { mailSay(panel, 'No draft: ' + why, 'err'); return; }
        var plain = heads && heads.hold ? null : mailPlain(leadId);
        var h = '<div class="zl-lc-mail"><div class="zl-lc-mail-msg is-err" role="status">' + escHtml('No draft: ' + why) + '</div>';
        if (heads) { h += '<div class="zl-lc-mail-why">' + escHtml(heads.message) + '</div>'; }
        if (plain) { h += '<div class="zl-lc-mail-learn">You can still email them from your mail app, with the usual check-in.</div>'; }
        h += '<div class="zl-lc-mail-acts">';
        if (plain) {
            h += '<a class="zl-lc-btn zl-lc-mail-open" href="' + escHtml(mailHref(leadId, plain.subject, plain.body)) + '">Open in Mail</a>';
            h += mailBtn(leadId, 'zl-lc-mail-logged', 'Sent it');
        }
        h += MAIL_CLOSE + '</div>' + mailStopLink() + '</div>';
        panel.innerHTML = h;
        var logged = panel.querySelector('.zl-lc-mail-logged');
        if (logged) { logged.hidden = true; }   // until the mail app was opened
        panel.onclick = function (e) {
            var t = e.target.closest('.zl-lc-mail-close, .zl-lc-mail-open, .zl-lc-mail-logged, .zl-lc-mail-noemail');
            if (!t) { return; }
            e.stopPropagation();
            if (t.classList.contains('zl-lc-mail-open')) { logged.hidden = false; return; }   // the link opens the mail app
            if (leadBusy[leadId]) { return; }
            if (t.classList.contains('zl-lc-mail-close')) { lcClose(panel); }
            else if (t.classList.contains('zl-lc-mail-noemail')) { noEmail(leadId, batchId, true); }
            else { mailLog(panel, leadId, batchId, { lead_id: leadId, subject: plain.subject }); }
        };
    }

    /** The row of buttons as it stands. After Open in Mail, "Sent it" and "Send from here instead" take Send's place. */
    function mailActs(leadId) {
        var m = mailOf(leadId), send = m.d.send || {}, held = m.d.heads_up && m.d.heads_up.hold && !m.opened, h = '';
        var byApp = !!m.d.mail_app && !!m.to && !lgPv() && !held;   // held: another email to them is going out right now
        if (m.unsure) {
            if (m.unsure > 0 && !lgPv()) { h += mailBtn(leadId, 'zl-lc-mail-went', 'It went') + mailBtn(leadId, 'zl-lc-mail-notgone', 'It didn\'t go'); }
            return h + MAIL_CLOSE;
        }
        if (send.ready && !(byApp && m.opened)) {
            if (m.recent) { h += mailBtn(leadId, 'zl-lc-mail-anyway', 'Send another anyway'); }
            h += mailBtn(leadId, 'zl-lc-mail-send', send.label || 'Send');
        }
        if (byApp) {
            h += '<a class="zl-lc-btn zl-lc-mail-open" href="' + escHtml(mailHref(leadId, m.subject, m.body)) + '">Open in Mail</a>';
            if (m.opened) {
                h += mailBtn(leadId, 'zl-lc-mail-logged', 'Sent it');
                if (send.ready) { h += '<button type="button" class="zl-lc-mail-link zl-lc-mail-here">Send from here instead</button>'; }
            }
        }
        return h + mailBtn(leadId, 'zl-lc-mail-again', 'Try another') + MAIL_CLOSE;
    }

    /** The row of buttons and the two fields as they stand (after the five seconds, a refusal, an email that may have gone). */
    function mailShow(panel, leadId) {
        var m = mailOf(leadId), fixed = m.unsure || !!m.d.read_only || lgPv();
        panel.querySelector('.zl-lc-mail-acts').innerHTML = mailActs(leadId);
        panel.querySelector('.zl-lc-mail-subject').readOnly = !!fixed;
        panel.querySelector('.zl-lc-mail-body').readOnly = !!fixed;
    }

    function mailRender(panel, leadId, batchId) {
        var m = mailOf(leadId), d = m.d, send = d.send || {}, pv = lgPv() || !!d.read_only;
        var heads = d.heads_up && d.heads_up.message && !pv ? d.heads_up.message : '';
        var learn = [];
        if (!pv && parseInt(d.rules_used, 10) > 0) { learn.push('Uses ' + parseInt(d.rules_used, 10) + ' of your writing rules.'); }
        if (!pv && d.learns === true) { learn.push('Your edits here teach your drafts over time.'); }
        var h = '<div class="zl-lc-mail">';
        h += '<div class="zl-lc-mail-to"><b>To</b> ' + escHtml(d.to_label || '') + '</div>';
        h += '<label class="zl-lc-mail-field"><span>Subject</span><input type="text" class="zl-lc-mail-subject" maxlength="' + LC_SUBJECT_MAX + '" value="' + escHtml(m.subject) + '"></label>';
        h += '<label class="zl-lc-mail-field"><span>Message</span><textarea class="zl-lc-mail-body" rows="10">' + escHtml(m.body) + '</textarea></label>';
        if (d.unique && d.unique.close) { h += '<div class="zl-lc-mail-why">This one reads close to another email in this group. Try another, or edit it.</div>'; }
        if (learn.length) { h += '<div class="zl-lc-mail-learn">' + learn.join(' ') + '</div>'; }
        if (!send.ready) { h += '<div class="zl-lc-mail-why">' + escHtml(send.why || 'Sending from here is not set up.') + '</div>'; }
        if (heads) { h += '<div class="zl-lc-mail-why">' + escHtml(heads) + '</div>'; }
        h += '<div class="zl-lc-mail-acts"></div><div class="zl-lc-mail-msg" role="status" aria-live="polite" tabindex="-1"></div>';
        h += (d.mail_app ? mailStopLink() : '') + '</div>';
        panel.innerHTML = h;
        mailShow(panel, leadId);
        if (m.unsure) { lcSay(panel, 'It may have gone. Check your Sent folder before sending again.', 'err'); }
        panel.querySelector('.zl-lc-mail').addEventListener('input', function () { mailKeep(panel, leadId); });
        panel.onclick = function (e) { mailPress(e, panel, leadId, batchId); };
    }

    /** What the person wrote stays with the draft, and Open in Mail follows it. */
    function mailKeep(panel, leadId) {
        var m = mailOf(leadId), a = panel.querySelector('.zl-lc-mail-open');
        m.subject = panel.querySelector('.zl-lc-mail-subject').value;
        m.body = panel.querySelector('.zl-lc-mail-body').value;
        if (a) { a.setAttribute('href', mailHref(leadId, m.subject, m.body)); }
    }

    function mailPress(e, panel, leadId, batchId) {
        var m = mailOf(leadId), t = e.target.closest('button, a');
        if (!t || !panel.contains(t) || !m.d) { return; }
        e.stopPropagation();
        var is = function (c) { return t.classList.contains('zl-lc-mail-' + c); };
        if (is('undo')) { mailStop(leadId, 'undo'); return; }
        if (t.disabled || leadBusy[leadId] || m.count) {
            if (is('open')) { e.preventDefault(); }
            return;
        }
        mailKeep(panel, leadId);
        if (is('close')) { delete leadNotes[leadId]; lcClose(panel); }
        else if (is('send')) { mailStart(panel, leadId, batchId, 0); }
        else if (is('anyway')) { mailStart(panel, leadId, batchId, m.recent); }
        else if (is('open')) {
            // The link opens the mail app; what it was given is what "Sent it" records.
            m.handed = { subject: m.subject, body: m.body };
            m.opened = true;
            setTimeout(function () { if (m.opened && panel.isConnected && !m.count) { mailShow(panel, leadId); } }, 0);
            lcSay(panel, 'Once it has gone from your mail app, press Sent it.', '');
        }
        else if (is('here')) {
            showModal({
                title: 'Did your mail app send it?',
                message: 'If it did, press Sent it.',
                confirmText: 'No, send from here',
                onConfirm: function () {
                    m.opened = false;
                    if (panel.isConnected && m.d) { mailShow(panel, leadId); lcSay(panel, '', ''); }
                }
            });
        }
        else if (is('logged')) {
            mailLog(panel, leadId, batchId, { lead_id: leadId, draft_id: m.d.draft_id, subject: m.handed ? m.handed.subject : null, body: m.handed ? m.handed.body : null });
        }
        else if (is('went')) { mailLog(panel, leadId, batchId, { lead_id: leadId, draft_id: m.unsure, went: 1 }); }
        else if (is('notgone')) { mailLog(panel, leadId, batchId, { lead_id: leadId, draft_id: m.unsure, went: 0 }); }
        else if (is('noemail')) { noEmail(leadId, batchId, true); }
        else if (is('again')) {
            var edited = m.subject !== String(m.d.subject || '') || m.body !== String(m.d.body || '');
            var goes = edited ? ', and your edits go.' : '.';
            var another = function () { mailOpen(panel, leadId, batchId, true); };
            if (m.opened) {
                showModal({ title: 'Did your mail app send it?', message: 'If it did, press Sent it. Otherwise a new draft takes its place' + goes, confirmText: 'No, write another', onConfirm: another });
            } else if (edited) {
                showModal({ title: 'Replace your edits?', message: 'Try another writes a new draft in place of this one' + goes, confirmText: 'Replace', cancelText: 'Keep editing', onConfirm: another });
            } else {
                another();
            }
        }
    }

    /** Send: what can be checked here, then the five seconds. `after`: the number of the email of today this one is to follow all the same. */
    function mailStart(panel, leadId, batchId, after) {
        var m = mailOf(leadId), pv = lgPv() || !!m.d.read_only;
        var subject = m.subject.trim(), body = m.body.trim();
        if (!subject || !body) { lcSay(panel, 'Write a subject and a message first.', 'err'); return; }
        if (subject.length > LC_SUBJECT_MAX || body.length > LC_BODY_MAX) { lcSay(panel, 'The subject is at most 200 characters and the message at most 10,000.', 'err'); return; }
        // (in an account's draft the brackets are its stand-ins for a name or a phone, not gaps; the stored one is sent)
        if (!pv && LC_GAP.test(subject + '\n' + body)) { lcSay(panel, 'Fill in or take out the [bracketed] part before sending.', 'err'); return; }
        var count = { left: LC_COUNTDOWN_S, panel: panel, subject: subject, body: body, after: after, timer: null };
        leadSetBusy(leadId, true);   // the lead's other buttons wait; Undo is not one of them
        delete leadNotes[leadId];
        m.count = count;
        panel.querySelector('.zl-lc-mail-subject').readOnly = true;
        panel.querySelector('.zl-lc-mail-body').readOnly = true;
        lcSay(panel, '', '');
        panel.querySelector('.zl-lc-mail-acts').innerHTML = '<span class="zl-lc-mail-count" role="status" aria-live="assertive">Sending in ' + count.left + '…</span>' +
            '<button type="button" class="zl-lc-btn zl-lc-mail-undo">Undo</button>';
        panel.querySelector('.zl-lc-mail-undo').focus();
        count.timer = setInterval(function () {
            if (m.count !== count) { clearInterval(count.timer); return; }
            if (lcOutOfSight(panel)) { mailStop(leadId, 'hidden'); return; }
            count.left -= 1;
            if (count.left > 0) { panel.querySelector('.zl-lc-mail-count').textContent = 'Sending in ' + count.left + '…'; return; }
            clearInterval(count.timer);
            m.count = null;
            mailSend(panel, leadId, batchId, count);
        }, 1000);
    }

    /** The five seconds end without sending: Undo ('undo'), or the card could not be seen ('hidden'). Said on the card. */
    function mailStop(leadId, why) {
        var m = mailOf(leadId), count = m.count;
        if (!count) { return; }
        clearInterval(count.timer);
        m.count = null;
        leadSetBusy(leadId, false);
        if (!count.panel.isConnected) {
            lcNote(leadId, 'Not sent: the list was drawn again before the 5 seconds were up. Press Email to send it.', 'err');
            return;
        }
        mailShow(count.panel, leadId);
        if (why === 'undo') {
            lcSay(count.panel, 'Not sent.', '');
            count.panel.querySelector('.zl-lc-mail-msg').focus();   // Undo is gone; no keyboard comes up for this
            return;
        }
        var words = 'Not sent: the card was out of sight before the 5 seconds were up. Press Send to send it.';
        lcSay(count.panel, words, 'err');
        leadNotes[leadId] = { msg: words, tone: 'err' };   // and again beside its buttons, should the card be drawn anew
    }
    function mailStopAll() { Object.keys(mails).forEach(function (id) { mailStop(id, 'hidden'); }); }
    window.addEventListener('pagehide', mailStopAll);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'hidden') { mailStopAll(); } });

    /** The one request, after the five seconds. */
    function mailSend(panel, leadId, batchId, count) {
        var m = mailOf(leadId), data = { lead_id: leadId, draft_id: m.d.draft_id };
        if (!lgPv()) {
            data.subject = count.subject;
            data.body = count.body;
            if (count.after) { data.resend = 1; data.resend_after = count.after; }
        }
        panel.querySelector('.zl-lc-mail-acts').innerHTML = '<span class="zl-lc-mail-count" role="status">Sending…</span>';
        var notSent = function (words) { mailShow(panel, leadId); lcSay(panel, words, 'err'); };
        ajaxPost('zl_send_lead_email', data, { retries: 0, timeoutMs: 90000 })
            .then(function (resp) {
                var r = resp && resp.data && typeof resp.data === 'object' ? resp.data : {};
                if (resp && resp.success) {
                    mailDone(leadId, batchId, r.via === 'test_admin' ? 'TEST sent to your administrator. Nothing went to the customer.' : 'Sent from your mailbox.');
                    return;
                }
                leadSetBusy(leadId, false);
                if (r.unsure) {
                    m.unsure = parseInt(r.draft_id, 10) || -1;
                    notSent(extractMsg(resp));
                } else if (r.closed) {   // that draft is done with
                    mailForget(leadId);
                    mailSay(panel, 'Not sent: ' + extractMsg(resp), 'err');
                } else if (r.recent && !lgPv()) {   // emailed within a day: the person decides
                    m.recent = parseInt(r.recent_id, 10) || 0;
                    notSent(extractMsg(resp));
                } else {
                    notSent('Not sent: ' + extractMsg(resp));
                }
            })
            .catch(function (err) {
                leadSetBusy(leadId, false);
                var refused = refusedWords(err, 'Copy your message if you changed it, then reload the page.');
                if (refused) { notSent('Not sent: ' + refused); return; }
                // It may have reached the server. Send pressed again is told there how it stands: the same draft never goes twice.
                m.unsure = -1;
                notSent('The connection dropped while sending, so it may have gone. ' + (lgPv() ? 'Ask your administrator.' : 'Check your Sent folder before sending again.'));
            });
    }

    /** It went, or is marked so: said once its card is drawn again. Its buttons stay held until then, so nothing is pressed twice. */
    function mailDone(leadId, batchId, words) {
        delete leadBusy[leadId];
        mailForget(leadId);
        lcNote(leadId, words, 'ok', true);
        loadStats();
        lgRefreshAfterAction(batchId);
    }

    /** "Sent it" after the mail app; or, for one that may have gone, whether it did (data.went 1 or 0). */
    function mailLog(panel, leadId, batchId, data) {
        leadSetBusy(leadId, true);
        ajaxPost('zl_log_email', data, { retries: 0 })
            .then(function (resp) {
                var r = resp && resp.data && typeof resp.data === 'object' ? resp.data : {};
                if (resp && resp.success && data.went !== 0) {
                    mailDone(leadId, batchId, data.went === 1 ? 'Marked as sent from your mailbox.' : 'Marked as emailed.');
                    return;
                }
                leadSetBusy(leadId, false);
                if (resp && resp.success) {
                    mailForget(leadId);
                    mailSay(panel, 'Marked as not sent. Press Email to write it again.', 'ok');
                } else if (r.unsure && mailOf(leadId).d) {
                    mailOf(leadId).unsure = parseInt(r.draft_id, 10) || -1;
                    mailShow(panel, leadId);
                    lcSay(panel, extractMsg(resp), 'err');
                } else {
                    lcSay(panel, 'Not marked: ' + extractMsg(resp), 'err');
                }
            })
            .catch(function (err) {
                leadSetBusy(leadId, false);
                lcSay(panel, 'Not marked: ' + failedWords(err), 'err');
            });
    }

    /** The customer asked not to be emailed, or may be again. Asked first: it holds for their address, on every lead. */
    function noEmail(leadId, batchId, on) {
        if (leadBusy[leadId] || mailOf(leadId).count) { return; }
        showModal({
            title: on ? 'Stop emailing this customer?' : 'Email this customer again?',
            message: on
                ? 'They asked not to be emailed. Nobody can email them from Leads any more, for this lead or a later one.'
                : 'They had asked not to be emailed. Change this only if they said they may be.',
            confirmText: on ? 'Stop emailing' : 'They may be emailed',
            onConfirm: function () {
                if (leadBusy[leadId]) { return; }
                leadSetBusy(leadId, true);
                ajaxPost('zl_no_email', { lead_id: leadId, on: on ? 1 : 0 }, { retries: 0 })
                    .then(function (resp) {
                        if (resp && resp.success) {
                            mailDone(leadId, batchId, on ? 'Noted: this customer is not emailed any more.' : 'This customer may be emailed again.');
                            return;
                        }
                        leadSetBusy(leadId, false);
                        leadSay(leadId, 'Not saved: ' + extractMsg(resp), 'err');
                    })
                    .catch(function (err) {
                        leadSetBusy(leadId, false);
                        leadSay(leadId, 'Not saved: ' + failedWords(err), 'err');
                    });
            }
        });
    }

    /* ---- "How did it go?" -------------------------------------------- */

    function callOpen(panel, leadId, batchId) {
        var id  = escHtml(String(leadId));
        var min = lcYmd(0), max = lcYmd(365);
        var day = String(callBack[String(leadId)] || '');
        if (day && (day < min || day > max)) { day = ''; }   // a day that has passed is not offered again
        var h = '<div class="zl-lc-call"><div class="zl-lc-call-title">How did it go?</div>';
        h += '<div class="zl-lc-call-outs" role="group" aria-label="How did it go?">';
        LC_OUTCOMES.forEach(function (o) {
            h += '<button type="button" class="zl-lc-call-out" data-outcome="' + o[0] + '" aria-pressed="false">' + o[1] + '</button>';
        });
        h += '</div>';
        h += '<label class="zl-lc-mail-field"><span>Note (optional)</span><input type="text" class="zl-lc-call-note" maxlength="300"></label>';
        // It starts with the lead's call-back day, so an empty one is a choice (Clear is beside it).
        h += '<div class="zl-lc-mail-field"><label for="zl-lc-call-date-' + id + '">Call back on (optional)</label><div class="zl-lc-call-daterow">' +
             '<input type="date" id="zl-lc-call-date-' + id + '" class="zl-lc-call-date" min="' + min + '" max="' + max + '" value="' + escHtml(day) + '">' +
             '<button type="button" class="zl-lc-mail-link zl-lc-call-clear">Clear</button></div></div>';
        h += '<div class="zl-lc-mail-acts"><button type="button" class="zl-lc-btn zl-lc-call-save" data-lead-id="' + id + '">Save</button>' +
             '<button type="button" class="zl-lc-btn zl-lc-call-cancel">Cancel</button></div>';
        h += '<div class="zl-lc-mail-msg" role="status" aria-live="polite"></div></div>';
        panel.hidden = false;
        panel.setAttribute('data-kind', 'call');
        panel.innerHTML = h;
        panel.onclick = function (e) {
            var t = e.target && e.target.closest ? e.target.closest('.zl-lc-call-out, .zl-lc-call-save, .zl-lc-call-cancel, .zl-lc-call-clear') : null;
            if (!t || !panel.contains(t)) { return; }
            e.stopPropagation();
            if (t.classList.contains('zl-lc-call-cancel')) {
                if (!leadBusy[leadId]) { lcClose(panel); }
            } else if (t.classList.contains('zl-lc-call-clear')) {
                panel.querySelector('.zl-lc-call-date').value = '';
            } else if (t.classList.contains('zl-lc-call-out')) {
                var outs = panel.querySelectorAll('.zl-lc-call-out');
                for (var i = 0; i < outs.length; i++) {
                    outs[i].classList.toggle('is-on', outs[i] === t);
                    outs[i].setAttribute('aria-pressed', outs[i] === t ? 'true' : 'false');
                }
                lcSay(panel, '', '');
            } else {
                callSave(panel, leadId, batchId);
            }
        };
    }

    /** Log it: once, never sent again by itself. The lead's buttons are held until its card is drawn again. */
    function callSave(panel, leadId, batchId) {
        if (leadBusy[leadId]) { return; }
        var on = panel.querySelector('.zl-lc-call-out.is-on');
        if (!on) { lcSay(panel, 'Pick how the call went.', 'err'); return; }
        var day = String(panel.querySelector('.zl-lc-call-date').value || '');
        leadSetBusy(leadId, true);
        ajaxPost('zl_log_call', {
            lead_id: leadId,
            outcome: on.getAttribute('data-outcome'),
            note: panel.querySelector('.zl-lc-call-note').value.trim(),
            callback_on: day
        }, { retries: 0 })
            .then(function (resp) {
                if (!resp || !resp.success) {
                    leadSetBusy(leadId, false);
                    lcSay(panel, 'Not logged: ' + extractMsg(resp), 'err');
                    return;
                }
                delete leadBusy[leadId];
                day = resp.data && resp.data.lead ? String(resp.data.lead.callback_on || '') : day;
                callBack[String(leadId)] = day;
                lcNote(leadId, 'Call logged' + (lcMonD(day) ? '; call back ' + lcMonD(day) : '') + '.', 'ok', true);
                loadStats();
                lgRefreshAfterAction(batchId);
            })
            .catch(function (err) {
                leadSetBusy(leadId, false);
                var refused = refusedWords(err, 'Reload it, then log the call.');
                lcSay(panel, refused ? 'Not logged: ' + refused : 'The connection failed, so it may not be logged. Look at the lead again before you log it twice.', 'err');
            });
    }

    /**
     * Mark a lead contacted, with a note if there is one.
     * @param {string} leadId
     * @param {string} batchId
     */
    function markContacted(leadId, batchId) {
        if (leadBusy[leadId]) { return; }

        showModal({
            title: 'Mark as contacted',
            message: 'Add a note, if there is something to say:',
            input: true,
            inputPlaceholder: 'Contact note (optional)',
            confirmText: 'Mark contacted',
            cancelText: 'Cancel',
            onConfirm: function (note) {
                if (leadBusy[leadId]) { return; }
                leadSetBusy(leadId, true);

                ajaxPost('zl_update_contact_status', {
                    lead_id: leadId,
                    contact_status: 'contacted',
                    contact_notes: note || '',
                    contact_channel: 'phone'
                })
                .then(function (resp) {
                    // done: its buttons stay held until the card is drawn again, so it is not pressed twice
                    if (resp && resp.success) { delete leadBusy[leadId]; } else { leadSetBusy(leadId, false); }
                    if (resp && resp.success) {
                        logMsg('Lead ' + leadId + ' marked as contacted.', true);
                        var wb = resp.data && resp.data.writeback;
                        if (wb && wb.queued) {
                            logMsg('The CRM is told shortly (queued).', true);
                        }
                        reloadBatchLeads(batchId);
                        loadStats();
                    } else {
                        leadSay(leadId, 'Not marked: ' + extractMsg(resp), 'err');
                    }
                })
                .catch(function (err) {
                    leadSetBusy(leadId, false);
                    leadSay(leadId, 'Not marked: ' + err.message, 'err');
                });
            }
        });
    }

    /**
     * Force-reload the leads panel for a given batch.
     * @param {string} batchId
     */
    function reloadBatchLeads(batchId) {
        lgRefreshAfterAction(batchId);
    }

    /**
     * Extract an error message from a WP AJAX response.
     * @param {Object} resp
     * @returns {string}
     */
    function extractMsg(resp) {
        if (resp && resp.data && resp.data.message) { return resp.data.message; }
        if (resp && resp.data && typeof resp.data === 'string') { return resp.data; }
        return 'Unknown error';
    }

    /* ================================================================
     *  BATCH ACTIONS
     * ================================================================ */

    /**
     * Take a batch's row out of the list; false when it is the last one, or not there.
     * @param {string} batchId
     */
    function removeBatchRow(batchId) {
        var list = $('zl-batch-list');
        if (!list) { return false; }
        var rows = list.querySelectorAll('.zl-w-batch-row');
        var row = null;
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].getAttribute('data-batch-id') === String(batchId)) { row = rows[i]; break; }
        }
        if (!row) { return false; }
        if (rows.length <= 1) { return false; }
        row.parentNode.removeChild(row);
        return true;
    }

    /**
     * Delete a batch after custom modal confirmation.
     * @param {string}  batchId
     * @param {boolean} [filed]  It is a lead group somebody works.
     */
    function deleteBatch(batchId, filed) {
        if (isRunning) { return; }

        showModal({
            title: 'Delete this search?',
            message: (filed ? 'This search is filed as a lead group: its leads and the history of what was done with them go too. What the CRM has stays there. ' : '') +
                     'The search and all its leads are deleted for good.',
            confirmText: 'Delete',
            cancelText: 'Cancel',
            onConfirm: function () {
                isRunning = true;
                disableActions();
                logMsg('Deleting search ' + batchId + '…', true);

                ajaxPost('zl_delete_batch', { batch_id: batchId })
                    .then(function (resp) {
                        isRunning = false;
                        enableActions();
                        if (resp && resp.success) {
                            logMsg('Search ' + batchId + ' deleted.', true);
                            // Remove the deleted row in place instead of
                            // re-rendering the whole list (which jumped the page and
                            // collapsed any batch the person had open). Only an
                            // emptied list is reloaded, to show its empty state.
                            if (!removeBatchRow(batchId)) { loadBatches(); }
                            loadStats();
                            lgCloseOtherPicks(batchId, null);
                            if (lgGroupIsOpen(batchId)) { lgBackToList(false); } else { lgLoadGroups(); }
                        } else {
                            logMsg('Delete error: ' + extractMsg(resp));
                        }
                    })
                    .catch(function (err) {
                        isRunning = false;
                        enableActions();
                        logMsg('Delete error: ' + err.message);
                    });
            }
        });
    }

    /* ================================================================
     *  SYNC CRM
     * ================================================================ */

    /**
     * The CRM's status of every lead.
     */
    function syncCRM() {
        if (isRunning) { return; }
        isRunning = true;
        disableActions();
        showProgress('Reading the CRM…', 0);
        logMsg('Reading the CRM…');

        ajaxPost('zl_sync_nutshell', {})
            .then(function (resp) {
                isRunning = false;
                hideProgress();
                enableActions();
                if (resp && resp.success) {
                    logMsg((resp.data && resp.data.message) || 'The CRM was read.');
                    loadStats();
                    loadBatches();
                } else {
                    logMsg('The CRM could not be read: ' + extractMsg(resp));
                }
            })
            .catch(function (err) {
                isRunning = false;
                hideProgress();
                enableActions();
                logMsg('The CRM could not be read: ' + err.message);
            });
    }

    /* ================================================================
     *  A SEARCH
     * ================================================================ */

    /**
     * Start a search with the filters as they stand. The server does the work; pollBatchProgress() watches it.
     *
     * @param {boolean} isTest
     */
    function startGeneration(isTest) {
        /* ---- re-entry guard ----------------------------------- */
        if (isRunning) {
            logMsg('A search is already running.');
            return;
        }
        isRunning      = true;
        currentBatchId = null;

        var oldPick = $('zl-pick-panel');   // the last search's pick panel goes; it is in Lead groups, under Searches to file
        if (oldPick) { oldPick.hidden = true; oldPick.innerHTML = ''; }

        disableActions();
        clearLog();
        showProgress(
            isTest ? 'Starting a test search…' : 'Starting a full search…',
            0
        );
        logMsg(isTest ? 'Starting a test search…' : 'Starting a full search…');

        /* ---- capture filter state ----------------------------- */
        var spEl  = $('zl-filter-salesperson');
        var lbEl  = $('zl-filter-lookback');
        var pfEl  = $('zl-filter-product');
        var czEl  = $('zl-filter-city-zip');
        var smEl  = $('zl-filter-spend-min');
        var sxEl  = $('zl-filter-spend-max');

        var filters = {
            // a salesperson has no list to choose from: their own code
            salesperson:        spEl ? spEl.value : (zlWidgetData.spCode || ''),
            lookback_days:      lbEl ? lbEl.value : '',
            product_filter:     pfEl ? pfEl.value.trim() : '',
            city_zip_filter:    czEl ? czEl.value.trim() : '',
            spend_min:          smEl ? (parseFloat(smEl.value) || 0) : 0,
            spend_max:          sxEl ? (parseFloat(sxEl.value) || 0) : 0,
            is_test:            isTest ? 1 : 0
        };

        logMsg('Filters: Salesperson=' + (filters.salesperson || 'All') +
               ', Lookback=' + (filters.lookback_days ? filters.lookback_days + ' days' : 'Default'));
        if (filters.product_filter) {
            logMsg('Product filter: "' + filters.product_filter + '"');
        }
        if (filters.city_zip_filter) {
            logMsg('Place: "' + filters.city_zip_filter + '"');
        }
        if (filters.spend_min > 0 || filters.spend_max > 0) {
            logMsg('Spent: ' + moneySign() + filters.spend_min + ' to ' +
                   (filters.spend_max > 0 ? moneySign() + filters.spend_max : 'no limit'));
        }

        /* ---- start it ----------------------------------------- */

        ajaxPost('zl_start_background', filters)
            .then(function (resp) {
                if (!resp || !resp.success) {
                    throw new Error(extractMsg(resp) || 'try again');
                }
                var d = resp.data || {};
                currentBatchId = d.batch_id || null;
                if (!currentBatchId) {
                    throw new Error('try again');
                }
                logMsg('Search #' + currentBatchId + ' started. It runs on the server; you may close this page.');
                pollBatchProgress(currentBatchId);
            })
            .catch(function (err) { generationError('The search could not be started: ' + err.message); });
    }

    /**
     * Watch a search: ask every three seconds until it ends.
     * @param {number} batchId
     */
    function pollBatchProgress(batchId) {
        if (pollTimerId) {
            clearInterval(pollTimerId);
            pollTimerId = null;
        }

        var lastLoggedMessage = '';
        var gen = ++pollGen;   // a reply to an earlier watch, or one that comes after the end, is dropped
        // Nothing heard for a while: said in a banner, and the search is watched on.
        var stallBanner = null;

        function clearStallBanner() {
            if (stallBanner && stallBanner.parentNode) {
                stallBanner.parentNode.removeChild(stallBanner);
            }
            stallBanner = null;
        }
        /** What the banner says: how long it has been quiet, when it is given up on, and that leads can be worked meanwhile. */
        function stallText(lastHeartbeatS, deadAfterS) {
            var t = 'Nothing heard from this search for ' + lastHeartbeatS + 's. Still watching…';
            if (deadAfterS > 0) {
                t += ' If it stays silent for ' + Math.round(deadAfterS / 60) + ' minutes it is closed out and you can run another.';
            }
            return t + ' Your lead groups work meanwhile.';
        }
        function showStallBanner(lastHeartbeatS, deadAfterS) {
            if (stallBanner) {
                var txt = stallText(lastHeartbeatS, deadAfterS);
                var msg = stallBanner.querySelector('.zl-stall-msg');
                if (msg) msg.textContent = txt;
                return;
            }
            stallBanner = document.createElement('div');
            stallBanner.className = 'zl-stall-banner';
            var msg = document.createElement('span');
            msg.className = 'zl-stall-msg';
            msg.textContent = stallText(lastHeartbeatS, deadAfterS);
            stallBanner.appendChild(msg);
            var host = $('zl-progress-panel');
            if (host) { host.appendChild(stallBanner); }
        }

        function doPoll() {
            ajaxPost('zl_poll_batch_progress', { batch_id: batchId })
                .then(function (resp) {
                    if (gen !== pollGen) { return; }
                    if (!resp || !resp.success) {
                        logMsg('How far it is could not be read: ' + extractMsg(resp));
                        return;
                    }
                    var d = resp.data || {};
                    var pct     = d.pct || 0;
                    var message = d.message || '';
                    var status  = d.status || 'unknown';
                    var step    = d.step || '';

                    showProgress(message, pct);

                    // the log gets each sentence once
                    if (message && message !== lastLoggedMessage) {
                        logMsg('[' + step + ' ' + pct + '%] ' + message);
                        lastLoggedMessage = message;
                    }

                    if (d.stalled && status !== 'complete' && status !== 'error') {
                        showStallBanner(d.last_heartbeat_s || 0, parseInt(d.dead_after_s, 10) || 0);
                    } else {
                        clearStallBanner();
                    }

                    if (status === 'complete' || status === 'no_matches' || status === 'error') {
                        pollGen++;   // the end: a reply still on its way is dropped
                    }
                    if (status === 'complete') {
                        clearInterval(pollTimerId);
                        pollTimerId = null;
                        clearStallBanner();
                        generationComplete(batchId);
                    } else if (status === 'no_matches') {
                        clearInterval(pollTimerId);
                        pollTimerId = null;
                        clearStallBanner();
                        generationNoMatches(batchId, message);
                    } else if (status === 'error') {
                        clearInterval(pollTimerId);
                        pollTimerId = null;
                        clearStallBanner();
                        // Closed out by the server because it had gone silent: said as it is, and its row drawn as it is now.
                        if (d.closed_out) { generationError(message, true); loadBatches(); }
                        else { generationError(message); }
                    }
                })
                .catch(function (err) {
                    logMsg('The connection failed (' + err.message + '); trying again.');
                });
        }

        doPoll();
        pollTimerId = setInterval(doPoll, 3000);
    }

    /* ---- completion / error ----------------------------------- */

    function generationComplete(batchId) {
        if (pollTimerId) {
            clearInterval(pollTimerId);
            pollTimerId = null;
        }
        showProgress('The search is complete.', 100);
        logMsg('Search ' + batchId + ' is complete.');
        isRunning      = false;
        currentBatchId = null;
        enableActions();
        loadStats();
        loadBatches();
        // Next: pick the leads to work, name the group, file it. (Filed already when it was run for one salesperson.)
        var pickHost = $('zl-pick-panel');
        if (pickHost && batchId) { lgOpenPick(batchId, pickHost); }
        lgLoadGroups();
    }

    /**
     * A search that matched nobody ended well: the message says which filter left everybody out.
     */
    function generationNoMatches(batchId, message) {
        if (pollTimerId) {
            clearInterval(pollTimerId);
            pollTimerId = null;
        }
        var msg = message || 'No matches: no customer met all of the filters.';
        showProgress(msg, 100);
        logMsg('No matches: ' + msg);
        isRunning      = false;
        currentBatchId = null;
        enableActions();
        loadStats();
        loadBatches();
    }

    /** A search that ended without a result; `plain`: said as it is, not as an error to look up in the log. */
    function generationError(message, plain) {
        if (pollTimerId) {
            clearInterval(pollTimerId);
            pollTimerId = null;
        }
        logMsg(message);
        showProgress(plain ? message : 'The search stopped. The reason is in the log below.', 0);
        isRunning      = false;
        currentBatchId = null;
        enableActions();
    }

    /* ================================================================
     *  PERMISSION GATING
     * ================================================================ */

    /**
     * Show or hide UI elements based on the user's feature array.
     */
    function applyPermissions() {
        // (app.php leaves out the filters a salesperson has no use for)
        toggleEl('zl-btn-test',      hasPerm('can_generate_test'));
        toggleEl('zl-btn-full',      hasPerm('can_generate_full'));
        toggleEl('zl-btn-sync',      hasPerm('can_sync_nutshell'));
        toggleEl('zl-panel-leads',   hasPerm('view_batch_history'));

        if (!hasPerm('can_generate_test') && !hasPerm('can_generate_full')) {
            toggleEl('zl-panel-generate', false);
        }

        // Apply sales view styling adjustments
        if (isSalesView()) {
            applySalesView();
        }
    }

    /**
     * What differs for a salesperson who may search: the list is "My Leads", and its newest search is open.
     */
    function applySalesView() {
        if (lgRepMode()) { return; }   // their lead groups come first

        var sectionTitle = $('zl-batch-section-title');
        if (sectionTitle) {
            sectionTitle.textContent = 'My Leads';
        }

        setTimeout(function () {
            var firstHeader = document.querySelector('.zl-batch-header');
            if (firstHeader) {
                var bid = firstHeader.getAttribute('data-batch-id');
                if (bid) {
                    toggleBatchLeads(bid, firstHeader);
                }
            }
        }, 1500);
    }

    /**
     * Toggle an element's display based on a boolean.
     * @param {string}  id
     * @param {boolean} visible
     */
    function toggleEl(id, visible) {
        var el = $(id);
        if (!el) { return; }
        el.style.display = visible ? '' : 'none';
    }

    /* ================================================================
     *  DROPDOWN POPULATION
     * ================================================================ */

    /**
     * Populate the salesperson select from zlWidgetData.salespeople.
     */
    function populateSalespersonDropdown() {
        var sel = $('zl-filter-salesperson');
        if (!sel) { return; }

        sel.innerHTML = '<option value="all">All salespeople</option>';

        if (typeof zlWidgetData === 'undefined' || !zlWidgetData.salespeople) { return; }
        var list = zlWidgetData.salespeople;
        for (var i = 0; i < list.length; i++) {
            var opt   = document.createElement('option');
            opt.value = list[i].code || '';
            var label = list[i].name || list[i].code || '';
            if (list[i].territories) { label += ' (' + list[i].territories + ')'; }
            opt.textContent = label;
            sel.appendChild(opt);
        }

        // The person's own code is chosen when it is one of the list; else everybody, and a hint says why.
        var spCode  = zlWidgetData.spCode || '';
        var hasCode = false;
        if (spCode) {
            for (var oi = 0; oi < sel.options.length; oi++) {
                if (sel.options[oi].value === spCode) { hasCode = true; break; }
            }
        }
        sel.value = hasCode ? spCode : 'all';
        var unlinkedHint = document.getElementById('zl-sp-unlinked-hint');
        if (unlinkedHint) unlinkedHint.hidden = !(spCode && !hasCode);
    }

    /**
     * Populate the lookback select from zlWidgetData.lookback.
     */
    function populateLookbackDropdown() {
        var sel = $('zl-filter-lookback');
        if (!sel) { return; }

        sel.innerHTML = '<option value="">Default</option>';

        if (typeof zlWidgetData === 'undefined' || !zlWidgetData.lookback) { return; }
        var list = zlWidgetData.lookback;
        for (var i = 0; i < list.length; i++) {
            var opt   = document.createElement('option');
            opt.value = list[i].value !== undefined ? list[i].value : '';
            opt.textContent = list[i].label || String(list[i].value) || '';
            sel.appendChild(opt);
        }
    }

    /* ================================================================
     *  EVENT BINDING
     * ================================================================ */

    /**
     * Attach all top-level widget event listeners.
     */
    function bindWidgetEvents() {

        /* Test generation */
        var testBtn = $('zl-btn-test');
        if (testBtn) {
            testBtn.addEventListener('click', function () {
                if (isRunning) { return; }
                startGeneration(true);
            });
        }

        /* Full generation (confirm first) */
        var fullBtn = $('zl-btn-full');
        if (fullBtn) {
            fullBtn.addEventListener('click', function () {
                if (isRunning) { return; }
                showModal({
                    title: 'Run a full search?',
                    message: 'It may take several minutes. You can work leads meanwhile.',
                    confirmText: 'Search',
                    cancelText: 'Cancel',
                    onConfirm: function () { startGeneration(false); }
                });
            });
        }

        /* Sync CRM */
        var syncBtn = $('zl-btn-sync');
        if (syncBtn) {
            syncBtn.addEventListener('click', function () {
                if (isRunning) { return; }
                syncCRM();
            });
        }

        /* Refresh */
        var refreshBtn = $('zl-btn-refresh');
        if (refreshBtn) {
            refreshBtn.addEventListener('click', function () {
                loadStats();
                loadMyLeads();
                if (hasPerm('view_batch_history')) { loadBatches(); }
                lgLoadGroups();
            });
        }

        /* Clear log */
        var clearBtn = $('zl-btn-clear-log');
        if (clearBtn) {
            clearBtn.addEventListener('click', clearLog);
        }

        /* Admin link */
        var adminLink = $('zl-admin-link');
        if (adminLink && typeof zlWidgetData !== 'undefined' && zlWidgetData.adminUrl) {
            adminLink.href = zlWidgetData.adminUrl;
        }

        /* "Ready to Email": to the leads, with the newest search open */
        var readyTile = $('zl-stat-tile-ready');
        if (readyTile) {
            var activateReady = function () {
                var section = $('zl-batch-section-title') || $('zl-batch-list');
                var firstHeader = document.querySelector('.zl-batch-header');
                if (firstHeader && !firstHeader.classList.contains('is-open')) {
                    var bid = firstHeader.getAttribute('data-batch-id');
                    if (bid) { toggleBatchLeads(bid, firstHeader); }
                }
                var scrollTarget = firstHeader ||
                    document.querySelector('.zl-w-panel') || section;
                if (scrollTarget && scrollTarget.scrollIntoView) {
                    try {
                        scrollTarget.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    } catch (e) { scrollTarget.scrollIntoView(true); }
                }
            };
            readyTile.addEventListener('click', activateReady);
            readyTile.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                    e.preventDefault();
                    activateReady();
                }
            });
        }
    }

    /* ================================================================
     *  INIT
     * ================================================================ */

    /**
     * Fill the widget in, once, when its data and its markup are both there.
     */
    function init() {
        if (initDone) { return; }

        /* prerequisite: localized data must exist */
        if (typeof zlWidgetData === 'undefined') { return; }

        /* prerequisite: widget container must be in the DOM */
        if (!$('zl-widget-wrap')) { return; }

        initDone = true;

        /* populate dropdowns */
        populateSalespersonDropdown();
        populateLookbackDropdown();

        /* permission gating */
        applyPermissions();

        /* bind events */
        bindWidgetEvents();

        /* the lead groups, for everyone; what the widget shows is asked for when it is on the screen */
        lgInit(true);
        (window.zdzWhenShown || function (el, fn) { fn(); })($('zl-widget-wrap'), function () {
            loadStats();
            loadMyLeads();                 // a salesperson's own leads that are in no group
            if (hasPerm('view_batch_history')) {
                loadBatches();
            }
            lgLoadGroups();
        });

    }

    /* ================================================================
     *  WHEN TO START: now if the widget is on the page already, when the
     *  app has drawn its widgets, or when the page is ready
     * ================================================================ */
    init();

    document.addEventListener('zdz_widgets_rendered', function () {
        init();
    });

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            init();
        });
    } else {
        init();
    }

    /* ================================================================
     *  OPENED FROM THE DOCK: the widget's top comes into view
     *
     *  For an app on the home screen the theme scrolls its container to the
     *  middle of the screen, 150 ms after `zdz_app_launch`. This widget is
     *  tall, so that would show its middle: a moment later it is scrolled
     *  to its top. The event is not stopped, because the theme's change of
     *  view and its highlight still have to happen.
     * ================================================================ */
    var ZL_APP_ID = 'leads';

    function isLaunchTarget(detail) {
        if (!detail) { return false; }
        var slug = detail.appId || detail.app || detail.id || detail.slug || '';
        slug = String(slug).toLowerCase();
        return slug === ZL_APP_ID;
    }

    function scrollToTop() {
        var target =
            document.querySelector('.dash-widget-container[data-app-id="' + ZL_APP_ID + '"]') ||
            document.querySelector('.dash-widget-container .zl-w') ||
            document.getElementById('zl-widget-wrap');
        if (!target) { return; }
        if (target.id === 'zl-widget-wrap') {
            target = target.closest('.dash-widget-container') || target;
        }
        setTimeout(function () {
            try {
                target.scrollIntoView({ behavior: 'smooth', block: 'start', inline: 'nearest' });
            } catch (e) {
                target.scrollIntoView(true);
            }
        }, 220);
    }

    document.addEventListener('zdz_app_launch', function (ev) {
        if (isLaunchTarget(ev && ev.detail)) {
            // { view: 'my-leads' } ("N leads to contact" on the home screen): the person's leads, read again
            var detail = (ev && ev.detail) || {};
            var view   = detail.view || (detail.options && detail.options.view) || '';
            // { group_id: N } ("Open the leads" on My next) opens that group. Then the scroll is to the group, and not to the
            // widget's top, which would come later and win.
            var gid    = parseInt((detail.options && detail.options.group_id) || detail.group_id || 0, 10) || 0;
            if (gid > 0) {
                init();
                lgInit();
                lgShowGroup(gid, LG_LAUNCH_FOCUS_MS);
                return;
            }
            if (String(view) !== 'my-leads') { scrollToTop(); }
            if (String(view) === 'my-leads') {
                init();
                loadMyLeads();
            }
            // The list of groups, for everyone.
            if (String(view) === 'my-leads') {
                init();
                lgInit();
                lgBackToList(LG_LAUNCH_FOCUS_MS);
            }
        }
    });

    /* ================================================================
     *  ACCORDION PANEL TOGGLES
     * ================================================================ */

    function initPanelToggles() {
        var panels = document.querySelectorAll('.zl-w-panel-header');
        for (var i = 0; i < panels.length; i++) {
            panels[i].addEventListener('click', function () {
                var panel = this.closest('.zl-w-panel');
                if (!panel) return;
                panel.classList.toggle('collapsed');
                panel.classList.toggle('expanded');
            });
        }
    }

    /* ================================================================
     *  A LEAD'S NOTES
     * ================================================================ */

    function loadLeadNotes(leadId, container) {
        container.innerHTML = '<div class="zl-w-loading" style="font-size:12px;">Loading notes…</div>';
        ajaxPost('zl_get_lead_notes', { lead_id: leadId })
            .then(function (resp) {
                if (!resp || !resp.success) {
                    container.innerHTML = '<em style="font-size:12px;color:#6b7280;">Could not load notes.</em>';
                    return;
                }
                var notes = resp.data.notes || [];
                var localNotes = resp.data.local_notes || [];
                var html = '';
                var nsLead = resp.data.ns_lead_id || '';
                if (nsLead) {
                    html += '<div class="zl-notes-meta"><strong>Lead in the CRM:</strong> #' + escHtml(nsLead) + '</div>';
                }
                if (notes.length > 0) {
                    for (var i = 0; i < notes.length; i++) {
                        var n = notes[i];
                        var dateStr = n.date ? escHtml(noteDay(n.date)) : '';
                        var author = n.author ? escHtml(n.author) : '';
                        html += '<div style="padding:4px 0;border-bottom:1px solid var(--ref-gray-100,#f3f4f6);font-size:12px;">';
                        if (dateStr) html += '<strong>' + dateStr + '</strong> ';
                        if (author) html += '<span style="color:#6b7280;">' + author + '</span> ';
                        html += escHtml(n.text || '');
                        html += '</div>';
                    }
                } else {
                    html += '<em style="font-size:12px;color:#6b7280;">' + (resp.data.unread ? 'The CRM did not answer, so its notes could not be read. Try again in a minute.' : 'The CRM has no notes yet.') + '</em>';
                }
                if (localNotes.length > 0) {
                    for (var j = 0; j < localNotes.length; j++) {
                        var ln = localNotes[j];
                        html += '<div style="padding:4px 0;font-size:12px;color:#6b7280;">';
                        html += '<strong>' + escHtml(ln.author || 'Note') + ':</strong> ' + escHtml(ln.text || '');
                        html += '</div>';
                    }
                }
                container.innerHTML = html;
            })
            .catch(function () {
                container.innerHTML = '<em style="font-size:12px;color:var(--sys-tint-error-fg,#991B1B);">Error loading notes.</em>';
            });
    }

    /* ================================================================
     *  FORWARDING TO A COLLEAGUE
     * ================================================================ */

    var _teamMembersCache = null;

    function loadTeamMembers(selectEl) {
        if (_teamMembersCache) {
            populateTeamSelect(selectEl, _teamMembersCache);
            return;
        }
        selectEl.innerHTML = '<option value="">Loading team…</option>';
        ajaxPost('zl_get_team_members', {})
            .then(function (resp) {
                if (resp && resp.success && Array.isArray(resp.data)) {
                    _teamMembersCache = resp.data;
                    populateTeamSelect(selectEl, resp.data);
                } else {
                    teamLoadFailed(selectEl);
                }
            })
            .catch(function () { teamLoadFailed(selectEl); });
    }

    /** The list of colleagues could not be read: a tap tries again. */
    function teamLoadFailed(selectEl) {
        selectEl.innerHTML = '<option value="">Couldn\u2019t load team; tap to retry</option>';
        var retry = function () {
            selectEl.removeEventListener('mousedown', retry);
            selectEl.removeEventListener('focus', retry);
            _teamMembersCache = null;
            loadTeamMembers(selectEl);
        };
        selectEl.addEventListener('mousedown', retry);
        selectEl.addEventListener('focus', retry);
    }

    function populateTeamSelect(selectEl, members) {
        var html = '<option value="">Select team member…</option>';
        for (var i = 0; i < members.length; i++) {
            var m = members[i];
            html += '<option value="' + m.id + '">' + escHtml(m.name) + '</option>';
        }
        selectEl.innerHTML = html;
    }

    function submitForward(leadId, recipientId, noteText, isTask, successCb) {
        ajaxPost('zl_forward_note', {
            lead_id: leadId,
            recipient_id: recipientId,
            note_text: noteText,
            is_task: isTask ? 1 : 0
        }).then(function (resp) {
            if (resp && resp.success) {
                if (successCb) successCb(resp.data);
            } else {
                alert('Forward failed: ' + (resp && resp.data ? resp.data : 'Unknown error'));
            }
        }).catch(function (err) {
            alert('Forward failed: ' + err.message);
        });
    }

    function loadForwardHistory(leadId, container) {
        ajaxPost('zl_get_forwards', { lead_id: leadId })
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data || resp.data.length === 0) {
                    container.innerHTML = '';
                    return;
                }
                var html = '<div class="zl-fwd-history-title">Forwarded (' + resp.data.length + ')</div>';
                for (var i = 0; i < resp.data.length; i++) {
                    var f = resp.data[i];
                    html += '<div class="zl-fwd-history-item">';
                    html += '→ ' + escHtml(f.recipient_name || 'Unknown') + ' on ' + escHtml(lgTime(f.created_at));
                    html += ' <span style="color:' + (f.status === 'completed' ? 'var(--sys-tint-success-fg,#065F46)' : 'var(--sys-tint-warning-fg,#92400E)') + ';">[' + escHtml(f.status) + ']</span>';
                    if (f.status === 'pending' && f.is_task) {
                        html += ' <button class="zl-fwd-complete-btn" data-forward-id="' + f.id + '" style="font-size:11px;padding:2px 6px;cursor:pointer;">Mark done</button>';
                    }
                    html += '</div>';
                }
                container.innerHTML = html;

                var completeBtns = container.querySelectorAll('.zl-fwd-complete-btn');
                for (var j = 0; j < completeBtns.length; j++) {
                    completeBtns[j].addEventListener('click', function () {
                        var fwdId = this.getAttribute('data-forward-id');
                        ajaxPost('zl_mark_forward_complete', { forward_id: fwdId })
                            .then(function () { loadForwardHistory(leadId, container); });
                    });
                }
            });
    }

    /* ================================================================
     *  THE WHOLE CARD: its buttons, its notes, forwarding
     * ================================================================ */

    function bindLeadEvents(container) {
        if (!container) { return; }
        bindLeadButtons(container);

        // Its notes, read the first time they are opened
        var noteHints = container.querySelectorAll('.zl-notes-hint');
        for (var i = 0; i < noteHints.length; i++) {
            noteHints[i].addEventListener('click', function (e) {
                e.stopPropagation();
                var leadId = this.getAttribute('data-lead-id');
                var panel = container.querySelector('.zl-notes-panel[data-lead-id="' + leadId + '"]');
                if (!panel) return;
                if (panel.classList.contains('open')) {
                    panel.classList.remove('open');
                } else {
                    panel.classList.add('open');
                    if (!panel.dataset.loaded) {
                        var notesBody = panel.querySelector('.zl-notes-body');
                        if (notesBody) {
                            loadLeadNotes(leadId, notesBody);
                            panel.dataset.loaded = '1';
                        }
                    }
                }
            });
        }

        // Forward
        var fwdTriggers = container.querySelectorAll('.zl-fwd-trigger');
        for (var j = 0; j < fwdTriggers.length; j++) {
            fwdTriggers[j].addEventListener('click', function (e) {
                e.stopPropagation();
                var leadId = this.getAttribute('data-lead-id');
                var form = container.querySelector('.zl-fwd-form[data-lead-id="' + leadId + '"]');
                if (!form) return;
                form.style.display = form.style.display === 'none' ? 'block' : 'none';
                if (form.style.display === 'block') {
                    var sel = form.querySelector('.zl-fwd-recipient');
                    if (sel && sel.options.length <= 1) {
                        loadTeamMembers(sel);
                    }
                    var historyEl = container.querySelector('.zl-fwd-history[data-lead-id="' + leadId + '"]');
                    if (historyEl) {
                        loadForwardHistory(leadId, historyEl);
                    }
                }
            });
        }

        var fwdSends = container.querySelectorAll('.zl-fwd-send');
        for (var k = 0; k < fwdSends.length; k++) {
            fwdSends[k].addEventListener('click', function (e) {
                e.stopPropagation();
                var leadId = this.getAttribute('data-lead-id');
                var form = this.closest('.zl-fwd-form');
                if (!form) return;
                var sel = form.querySelector('.zl-fwd-recipient');
                var taskChk = form.querySelector('.zl-fwd-task-check');
                var previewEl = form.querySelector('.zl-fwd-preview');
                var recipientId = sel ? sel.value : '';
                var noteText = previewEl ? previewEl.textContent : '';
                var isTask = taskChk ? taskChk.checked : false;
                if (!recipientId) return;
                submitForward(leadId, recipientId, noteText, isTask, function (data) {
                    var bar = form.previousElementSibling; // .zl-fwd-bar
                    if (bar) {
                        bar.innerHTML = '<span style="color:var(--sys-tint-success-fg,#065F46);font-size:12px;">Forwarded to ' + escHtml(data.recipient_name || 'your colleague') + '</span>';
                    }
                    form.style.display = 'none';
                });
            });
        }

        var fwdCancels = container.querySelectorAll('.zl-fwd-cancel');
        for (var m = 0; m < fwdCancels.length; m++) {
            fwdCancels[m].addEventListener('click', function (e) {
                e.stopPropagation();
                var form = this.closest('.zl-fwd-form');
                if (form) form.style.display = 'none';
            });
        }

        // Send waits for somebody to send it to
        var fwdRecipients = container.querySelectorAll('.zl-fwd-recipient');
        for (var n = 0; n < fwdRecipients.length; n++) {
            fwdRecipients[n].addEventListener('change', function () {
                var form = this.closest('.zl-fwd-form');
                if (!form) return;
                var sendBtn = form.querySelector('.zl-fwd-send');
                if (sendBtn) sendBtn.disabled = !this.value;
            });
        }

    }

    /**
     * A lead's card: leadCardBase(), then how far the lead is, its notes, and forwarding it.
     * @param {Object} lead
     * @param {string} batchId
     * @param {boolean} [noActions]
     * @returns {string}
     */
    function buildLeadCard(lead, batchId, noActions) {
        var base = leadCardBase(lead, batchId, noActions);
        var leadId = lead.id || '';

        var hasCRM = lead.nutshell_lead_id && lead.nutshell_lead_id !== '';
        var isContacted = lead.contact_status === 'contacted';
        var isSkipped = lead.contact_status === 'skipped';
        var isClosed = lead.contact_status === 'closed';

        var pipHtml = '<div class="zl-pip-steps">';
        pipHtml += '<span class="zl-pip-step done"><span class="zl-pip-step-dot"></span>Generated</span>';
        pipHtml += '<span class="zl-pip-connector ' + (hasCRM ? 'done' : '') + '"></span>';
        pipHtml += '<span class="zl-pip-step ' + (hasCRM ? 'done' : '') + '"><span class="zl-pip-step-dot"></span>In CRM</span>';
        pipHtml += '<span class="zl-pip-connector ' + (isContacted ? 'done' : isSkipped ? 'warn' : '') + '"></span>';
        pipHtml += '<span class="zl-pip-step ' + (isContacted ? 'done' : isSkipped ? 'skipped' : '') + '"><span class="zl-pip-step-dot"></span>' + (isSkipped ? 'Skipped' : 'Contacted') + '</span>';
        pipHtml += '<span class="zl-pip-connector ' + (isClosed ? 'done' : '') + '"></span>';
        pipHtml += '<span class="zl-pip-step ' + (isClosed ? 'done' : '') + '"><span class="zl-pip-step-dot"></span>Closed</span>';
        pipHtml += '</div>';

        // (a Privacy View account asks for no notes)
        var notesHtml = lgPv() ? '' : '<div class="zl-notes-hint" data-lead-id="' + escHtml(leadId) + '">Notes and forwarding</div>';
        notesHtml += '<div class="zl-notes-panel" data-lead-id="' + escHtml(leadId) + '">';
        notesHtml += '<div class="zl-notes-body">Loading…</div>';

        // Forward bar + form (if user has permission)
        if (hasPerm('can_forward_note')) {
            notesHtml += '<div class="zl-fwd-bar">';
            notesHtml += '<button class="zl-fwd-btn zl-fwd-trigger" data-lead-id="' + escHtml(leadId) + '" type="button">Forward</button>';
            notesHtml += '</div>';
            notesHtml += '<div class="zl-fwd-form" data-lead-id="' + escHtml(leadId) + '" style="display:none;">';
            notesHtml += '<div class="zl-fwd-form-header">Forward to a colleague</div>';
            notesHtml += '<select class="zl-fwd-recipient" data-lead-id="' + escHtml(leadId) + '"><option value="">Loading team…</option></select>';
            notesHtml += '<label class="zl-fwd-task-label"><input type="checkbox" class="zl-fwd-task-check" /> Mark as task (requires completion)</label>';
            notesHtml += '<div class="zl-fwd-preview">' + escHtml(((lead.first_name || '') + ' ' + (lead.last_name || '')).trim() + ', ' + (lead.city || '') + ': ' + (lead.purchase_summary || '')) + '</div>';
            notesHtml += '<div class="zl-fwd-actions">';
            notesHtml += '<button class="zl-fwd-send" data-lead-id="' + escHtml(leadId) + '" type="button" disabled>Send</button>';
            notesHtml += '<button class="zl-fwd-cancel" type="button">Cancel</button>';
            notesHtml += '</div></div>';
            notesHtml += '<div class="zl-fwd-history" data-lead-id="' + escHtml(leadId) + '"></div>';
        }

        notesHtml += '</div>';

        var lastClose = base.lastIndexOf('</div>');
        if (lastClose !== -1) {
            return base.substring(0, lastClose) + pipHtml + notesHtml + '</div>';
        }
        return base + pipHtml + notesHtml;
    }

    /* ================================================================
     *  A SALESPERSON'S OWN LEADS (zlWidgetData.isRepMode)
     *
     *  Somebody who is no lead admin has their lead groups above. A lead that was assigned to them by itself, or before there
     *  were groups, is in none: "Earlier leads" lists those, so every lead the banner counts can be found. The server decides
     *  which are theirs. The panel is on the page for them only, and shows itself when there is something in it.
     * ================================================================ */

    /**
     * The person's leads that are in no group, on the same cards.
     */
    function loadMyLeads() {
        var container = $('zl-my-leads');
        if (!container || !lgRepMode() || lgPv()) { return; }
        lg.myLeadsShown = true;

        ajaxPost('zl_my_leads', { only: 'all', ungrouped: 1 })
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data) { throw new Error('leads'); }
                var leads = resp.data.leads || [];
                // (they come from several searches, so none is named)
                if (leads.length) { renderLeadCards(leads, container, ''); } else { container.innerHTML = ''; }
                toggleEl('zl-panel-mine', leads.length > 0);
                if (resp.data.counts) {
                    updateMyLeadCounts(resp.data.counts);
                }
            })
            .catch(function () {
                container.innerHTML = '<div class="zl-w-empty" style="padding:16px;opacity:.7;">Could not load your leads. ' + tryAgain() + '</div>';
                toggleEl('zl-panel-mine', true);
            });
    }

    /**
     * The number on the "leads to contact" banner, after every reading of the figures or the list.
     * @param {Object} counts { new_today, open_pending, total }
     */
    function updateMyLeadCounts(counts) {
        if (!counts) { return; }
        if (typeof zlWidgetData !== 'undefined') {
            zlWidgetData.myLeadCounts = counts;
        }
        var countEl = $('zl-w-leadbanner-count');
        var banner  = $('zl-w-leadbanner');
        if (!countEl || !banner || typeof counts.open_pending === 'undefined') { return; }
        var open = parseInt(counts.open_pending, 10) || 0;
        countEl.textContent = open;
        banner.classList.toggle('zl-w-leadbanner--active', open > 0);
        banner.classList.toggle('zl-w-leadbanner--clear', open === 0);
    }

    /* ================================================================
     *  TEAM LEADS, for administrators
     *  Two views: the leads assigned to each salesperson, and the CRM's own queue with "Create stub" (an estimate still to be
     *  priced). The Estimates app does the work (zest_list_assigned_leads, zest_list_ns_leads, zest_lead_to_stub), so these
     *  requests carry its nonce (zlWidgetData.teamLeads.nonce), which the page has only when the panel is shown. What the
     *  person may not see is taken out on the server. Read the first time the panel is opened.
     * ================================================================ */
    var tl = { inited: false, loaded: false, mode: 'team', team: null, ns: null };

    /* Through the theme's kit (ZDZ.ui.ajax: one request, never repeated for a POST, plain-words errors), answered in
       the {success, data} shape the views below read. */
    function tlPost(action, data) {
        var cfg = (window.zlWidgetData && zlWidgetData.teamLeads) || null;
        if (!cfg || !cfg.nonce) return Promise.resolve({ success: false, data: 'Team leads are not available here.' });
        var ui = (window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.ajax === 'function') ? window.ZDZ.ui : null;
        if (!ui) return Promise.resolve({ success: false, data: 'This needs a newer Zorderz theme. Reload the app.' });
        var body = { nonce: cfg.nonce };
        Object.keys(data || {}).forEach(function (k) { body[k] = data[k]; });
        return ui.ajax(action, body, { timeout: 60000 }).then(function (d) {
            return { success: true, data: d };
        }, function (err) {
            var d0 = err && err.body && err.body.data;
            var msg = (typeof d0 === 'string' && d0) ? d0 : ((d0 && (d0.message || d0.error)) || (err && err.message) || 'Couldn’t load leads.');
            return { success: false, data: msg };
        });
    }

    /* Money in the business's own currency (Business Profile locale.currency, passed as teamLeads.currency). */
    function tlMoney(n) {
        var cfg = (window.zlWidgetData && zlWidgetData.teamLeads) || {};
        var cur = String(cfg.currency || 'USD');
        try {
            return Number(n || 0).toLocaleString(cfg.locale || undefined, { style: 'currency', currency: cur });
        } catch (e) {
            return cur + ' ' + Number(n || 0).toFixed(2);
        }
    }

    /** The day of a note from the CRM: its moment, where it says its zone, on this device's clock; otherwise its day as written. */
    function noteDay(at) {
        var d = /[Zz]$|[+-]\d\d:?\d\d$/.test(String(at)) ? new Date(at) : null;
        return d && !isNaN(d.getTime()) ? dayText(d, { month: 'short', day: 'numeric', year: 'numeric' }) : String(at).substring(0, 10);
    }

    /** How long ago a time was; one that names no zone ('Y-m-d H:i:s') is UTC, as this app keeps them. */
    function tlAgo(dateStr) {
        if (!dateStr) return '';
        var at = String(dateStr).replace(' ', 'T');
        var then = new Date(/[Zz]$|[+-]\d\d:?\d\d$/.test(at) ? at : at + 'Z');
        if (isNaN(then.getTime())) return String(dateStr);
        var diff = Math.floor((Date.now() - then.getTime()) / 1000);
        if (diff < 60) return 'just now';
        if (diff < 3600) return Math.floor(diff / 60) + 'm ago';
        if (diff < 86400) return Math.floor(diff / 3600) + 'h ago';
        if (diff < 604800) return Math.floor(diff / 86400) + 'd ago';
        return then.toLocaleDateString();
    }

    function tlList() { return $('zl-tl-list'); }

    function tlSay(cls, text) {
        var list = tlList();
        if (list) list.innerHTML = '<div class="' + cls + '">' + escHtml(text) + '</div>';
    }

    function tlSetMode(mode) {
        if (mode !== 'team' && mode !== 'ns') return;
        tl.mode = mode;
        var btns = document.querySelectorAll('#zl-panel-team .zl-tl-mode');
        for (var i = 0; i < btns.length; i++) {
            var on = btns[i].getAttribute('data-mode') === mode;
            btns[i].classList.toggle('zl-tl-mode-active', on);
            btns[i].setAttribute('aria-pressed', on ? 'true' : 'false');
        }
        var title = $('zl-tl-title'), sp = $('zl-tl-sp'), linkWrap = $('zl-tl-showlinked-wrap');
        if (mode === 'team') {
            if (title) title.textContent = 'Assigned leads by salesperson';
            if (linkWrap) linkWrap.style.display = 'none';
            tlLoadTeam(false);
        } else {
            if (title) title.textContent = 'CRM leads, newest 20';
            if (sp) sp.style.display = 'none';
            if (linkWrap) linkWrap.style.display = '';
            tlLoadNs(false);
        }
    }

    function tlLoadTeam(force) {
        if (tl.team && !force) { tlBuildSpFilter(); tlRenderTeam(); return; }
        tlSay('zl-w-loading', 'Loading team leads…');
        tlPost('zest_list_assigned_leads', {}).then(function (resp) {
            if (!resp || !resp.success) { tlSay('zl-tl-empty', (resp && resp.data && String(resp.data)) || 'Couldn’t load leads.'); return; }
            tl.team = resp.data || {};
            if (tl.mode !== 'team') return;
            tlBuildSpFilter();
            tlRenderTeam();
        }).catch(function () { tlSay('zl-tl-empty', 'Network error loading leads.'); });
    }

    function tlBuildSpFilter() {
        var sel = $('zl-tl-sp');
        if (!sel || !tl.team) return;
        var groups = tl.team.groups || [];
        if (groups.length < 2 || tl.mode !== 'team') { sel.style.display = 'none'; return; }
        var cur = sel.value;
        var html = '<option value="">All salespeople</option>';
        groups.forEach(function (g) {
            html += '<option value="' + escHtml(String(g.user_id)) + '">' + escHtml(g.salesperson) + ' (' + (g.leads || []).length + ')</option>';
        });
        sel.innerHTML = html;
        sel.value = cur || '';
        sel.style.display = '';
    }

    function tlRenderTeam() {
        var list = tlList();
        if (!list || !tl.team) return;
        var groups = tl.team.groups || [];
        if (!groups.length) {
            tlSay('zl-tl-empty', tl.team.zl_active
                ? 'No assigned leads yet. Assign leads to a salesperson and they show up here.'
                : 'The lead tables are not set up yet, so there are no assigned leads to show.');
            return;
        }
        var sel = $('zl-tl-sp');
        var who = sel ? sel.value : '';
        var html = '';
        groups.forEach(function (g) {
            if (who && String(g.user_id) !== who) return;
            var leads = g.leads || [];
            var n = leads.length;
            html += '<div class="zl-tl-group"><div class="zl-tl-group-h">' + escHtml(g.salesperson) +
                ' <span class="zl-tl-group-n">' + n + ' lead' + (n === 1 ? '' : 's') +
                (g.pending ? ' · ' + escHtml(String(g.pending)) + ' pending' : '') + '</span></div>';
            leads.forEach(function (l) { html += tlCard(l); });
            html += '</div>';
        });
        list.innerHTML = html || '<div class="zl-tl-empty">No leads for that salesperson.</div>';
    }

    function tlPipeline(hasCRM, contacted, skipped, closed) {
        function step(label, done, extra) {
            return '<span class="zl-tl-pip-step' + (done ? ' done' : '') + (extra ? ' ' + extra : '') + '">' +
                '<span class="zl-tl-pip-dot"></span>' + label + '</span>';
        }
        function conn(done) { return '<span class="zl-tl-pip-conn' + (done ? ' done' : '') + '"></span>'; }
        return '<div class="zl-tl-pip">' + step('Generated', true) + conn(hasCRM) + step('In CRM', hasCRM) +
            conn(contacted || skipped) + step(skipped ? 'Skipped' : 'Contacted', contacted || skipped, skipped ? 'skipped' : '') +
            conn(closed) + step('Closed', closed) + '</div>';
    }

    function tlPurchases(ph) {
        if (!ph) return '';
        var items = ph;
        if (typeof ph === 'string') { try { items = JSON.parse(ph); } catch (e) { return ''; } }
        if (!Array.isArray(items) || !items.length) return '';
        var body = items.slice(0, 8).map(function (it) {
            var meta = [it.date, (it.amount != null && it.amount !== '' ? tlMoney(it.amount) : '')].filter(Boolean).map(escHtml).join(' · ');
            return '<div class="zl-tl-pi"><span class="zl-tl-pi-name">' + escHtml(it.name || it.description || 'Item') + '</span>' +
                (meta ? '<span class="zl-tl-pi-meta">' + meta + '</span>' : '') + '</div>';
        }).join('');
        return '<details class="zl-tl-hist"><summary>Purchase history (' + items.length + ')</summary>' +
            '<div class="zl-tl-hist-body">' + body + '</div></details>';
    }

    function tlCard(l) {
        var name = ((l.first_name || '') + ' ' + (l.last_name || '')).trim() || (l.name || l.customer_name || 'Lead');
        var loc = [l.city, l.state].filter(Boolean).join(', ');
        var score = parseInt(l.score, 10) || 0;
        var scoreCls = score >= 70 ? 'high' : (score >= 40 ? 'mid' : 'low');
        var status = String(l.contact_status || 'pending').toLowerCase().replace(/[^a-z_-]/g, '');
        var statusLabel = status.charAt(0).toUpperCase() + status.slice(1);
        var hasCRM = !!(l.nutshell_lead_id && String(l.nutshell_lead_id).length && String(l.nutshell_lead_id) !== '0');
        var contacted = (status === 'contacted' || status === 'closed');
        var skipped = (status === 'skipped');
        var closed = (status === 'closed');
        var acts = '';
        if (l.email) acts += '<a class="zl-tl-btn" href="mailto:' + escHtml(l.email) + '">Email</a>';
        if (l.phone) acts += '<a class="zl-tl-btn" href="tel:' + escHtml(String(l.phone).replace(/[^0-9+]/g, '')) + '">Call</a>';
        var nsUrl = l.nutshell_url || (hasCRM ? ('https://app.nutshell.com/lead/' + encodeURIComponent(l.nutshell_lead_id)) : '');
        if (nsUrl && /^https:\/\//.test(nsUrl)) acts += '<a class="zl-tl-btn zl-tl-btn-ns" href="' + escHtml(nsUrl) + '" target="_blank" rel="noopener">Open in the CRM ↗</a>';
        return '<div class="zl-tl-card"><div class="zl-tl-card-head">' +
            '<span class="zl-tl-score zl-tl-score-' + scoreCls + '">' + score + '</span>' +
            '<div class="zl-tl-id"><div class="zl-tl-name">' + escHtml(name) + '</div>' +
            (loc ? '<div class="zl-tl-loc">' + escHtml(loc) + '</div>' : '') + '</div>' +
            '<span class="zl-tl-status zl-tl-status-' + status + '">' + escHtml(statusLabel) + '</span></div>' +
            (l.purchase_summary ? '<div class="zl-tl-why">' + escHtml(l.purchase_summary) + '</div>' : '') +
            tlPurchases(l.purchase_history) + tlPipeline(hasCRM, contacted, skipped, closed) +
            (acts ? '<div class="zl-tl-acts">' + acts + '</div>' : '') + '</div>';
    }

    function tlLoadNs(force) {
        if (tl.ns && !force) { tlRenderNs(); return; }
        tlSay('zl-w-loading', 'Loading the CRM\'s leads…');
        tlPost('zest_list_ns_leads', {}).then(function (resp) {
            if (!resp || !resp.success) { tlSay('zl-tl-empty', (resp && resp.data && String(resp.data)) || 'Couldn’t load leads.'); return; }
            tl.ns = resp.data || {};
            if (tl.mode === 'ns') tlRenderNs();
        }).catch(function () { tlSay('zl-tl-empty', 'Network error loading leads.'); });
    }

    function tlRenderNs(flash) {
        var list = tlList();
        if (!list || !tl.ns) return;
        var leads = (tl.ns.leads || []).slice();
        var cb = $('zl-tl-showlinked');
        var showLinked = !!(cb && cb.checked);
        var hiddenLinked = leads.filter(function (l) { return l.linked; }).length;
        if (!showLinked) leads = leads.filter(function (l) { return !l.linked; });
        var head = flash ? '<div class="zl-tl-success" role="status">' + escHtml(flash) + '</div>' : '';
        if (!leads.length) {
            list.innerHTML = head + '<div class="zl-tl-empty">No open leads are waiting in the CRM.' +
                (hiddenLinked && !showLinked ? '<br><span class="zl-tl-hint">' + hiddenLinked + ' already linked; tick “Show linked”.</span>' : '') + '</div>';
            return;
        }
        var opts = '<option value="">Assign to…</option>';
        (tl.ns.assignables || []).forEach(function (a) {
            opts += '<option value="' + escHtml(String(a.id)) + '"' + (a.id === tl.ns.current_user ? ' selected' : '') + '>' + escHtml(a.label) + '</option>';
        });
        var html = head;
        leads.forEach(function (l) {
            var meta = [];
            if (l.number) meta.push('Lead #' + escHtml(String(l.number)));
            meta.push(escHtml(tlAgo(l.created_at)));
            if (l.milestone) meta.push(escHtml(l.milestone));
            var appt = l.appt_label
                ? '<span class="zl-tl-appt">' + escHtml(l.appt_label) + '</span>'
                : '<span class="zl-tl-appt zl-tl-appt-none">No appointment</span>';
            var linked = l.linked ? '<span class="zl-tl-linked">Est #' + escHtml(String(l.linked.est_num || '?')) + '</span>' : '';
            html += '<div class="zl-tl-row" data-lead-id="' + escHtml(String(l.id)) + '">' +
                '<div class="zl-tl-row-main"><div class="zl-tl-row-name">' + escHtml(l.name || 'Unknown lead') + linked + '</div>' +
                '<div class="zl-tl-row-meta">' + meta.join(' · ') + '</div><div class="zl-tl-row-appt">' + appt + '</div></div>' +
                (l.linked
                    ? '<div class="zl-tl-row-acts"><span class="zl-tl-done">Has an estimate ✓</span></div>'
                    : '<div class="zl-tl-row-acts"><select class="zl-tl-select zl-tl-assignee" aria-label="Assign to">' + opts + '</select>' +
                      '<button type="button" class="zl-tl-create" title="A stub is an estimate without prices yet">Create stub</button></div>') +
                '</div>';
        });
        list.innerHTML = html;
    }

    function tlCreateStub(row, btn) {
        if (!row || btn.disabled) return;
        var sel = row.querySelector('.zl-tl-assignee');
        var assignee = sel ? sel.value : '';
        if (!assignee) {
            btn.textContent = 'Pick a salesperson';
            setTimeout(function () { btn.textContent = 'Create stub'; }, 1600);
            return;
        }
        btn.disabled = true;
        btn.textContent = 'Creating…';
        row.classList.add('is-loading');
        tlPost('zest_lead_to_stub', { lead_id: row.getAttribute('data-lead-id'), assignee_id: assignee }).then(function (resp) {
            if (!resp || !resp.success) {
                row.classList.remove('is-loading');
                btn.disabled = false;
                btn.textContent = 'Create stub';
                var note = row.querySelector('.zl-tl-error');
                if (!note) { note = document.createElement('div'); note.className = 'zl-tl-error'; row.appendChild(note); }
                note.textContent = (resp && resp.data && String(resp.data)) || 'Could not create the stub.';
                return;
            }
            var d = resp.data || {};
            var msg = '✓ Estimate #' + (d.estimate_num || '?') + ' created for ' + (d.customer_name || 'the customer') +
                ', assigned to ' + (d.assignee || 'the salesperson') + '. It is under Needs pricing in Estimates.';
            tl.ns = null;
            tl.team = null;
            tlPost('zest_list_ns_leads', {}).then(function (r2) {
                if (r2 && r2.success) { tl.ns = r2.data || {}; }
                if (tl.mode === 'ns' && tl.ns) tlRenderNs(msg); else tlSay('zl-tl-success', msg);
            }).catch(function () { tlSay('zl-tl-success', msg); });
        }).catch(function () {
            row.classList.remove('is-loading');
            btn.disabled = false;
            btn.textContent = 'Create stub';
        });
    }

    function initTeamLeads() {
        var panel = $('zl-panel-team');
        if (tl.inited || !panel || !(window.zlWidgetData && zlWidgetData.teamLeads)) return;
        tl.inited = true;
        var header = $('zl-panel-team-header');
        if (header) header.addEventListener('click', function () {
            // The accordion toggle (initPanelToggles) runs on the same click; read the state after it.
            setTimeout(function () {
                if (!tl.loaded && panel.classList.contains('expanded')) { tl.loaded = true; tlSetMode(tl.mode); }
            }, 0);
        });
        panel.addEventListener('click', function (e) {
            var t = e.target;
            var mode = t.closest ? t.closest('.zl-tl-mode') : null;
            if (mode) { tlSetMode(mode.getAttribute('data-mode')); return; }
            if (t.id === 'zl-tl-refresh') { if (tl.mode === 'team') tlLoadTeam(true); else tlLoadNs(true); return; }
            var create = t.closest ? t.closest('.zl-tl-create') : null;
            if (create) tlCreateStub(create.closest('.zl-tl-row'), create);
        });
        var sp = $('zl-tl-sp');
        if (sp) sp.addEventListener('change', tlRenderTeam);
        var cb = $('zl-tl-showlinked');
        if (cb) cb.addEventListener('change', function () { tlRenderNs(); });
    }

    /* ================================================================
     *  LEAD GROUPS
     *
     *  A search becomes a lead group when someone picks the leads to work, names it and files it. Three screens:
     *   - Pick the leads to work: after a search, from a batch's row, or from Searches to file. Every lead is ticked, the
     *     server suggests the name, and a lead admin says who gets it.
     *   - The list of groups (a lead admin: Mine or All), with the searches still to file.
     *   - One group: its header (Rename; Reassign for a lead admin; Close or Reopen) and its leads, on the same cards as
     *     everywhere else, each with who has it, the last thing done with it and whether it is in the CRM.
     *
     *  The server decides who sees and may do what; the buttons here only follow. For a Privacy View account
     *  (zlWidgetData.pv) nothing but its own is asked for: no All, no person, no list of leads outside a group.
     * ================================================================ */
    // (lg, the state of these screens, is declared with the widget's other state at the top: init() runs before this part)

    /** A yes or no from the page's data, where wp_localize_script() writes true as "1" and false as "". */
    function lgFlag(v) { return v === true || v === 1 || v === '1'; }
    function lgData() { return typeof zlWidgetData !== 'undefined' ? zlWidgetData : {}; }
    function lgPv() { return lgFlag(lgData().pv); }
    /** Does this person see only the leads assigned to them? */
    function lgRepMode() { return lgFlag(lgData().isRepMode); }
    function lgIsAdmin() { return lgFlag(lgData().isLeadAdmin); }
    function lgCanAll() { return lgIsAdmin() && !lgPv(); }
    function lgMe() { return parseInt(lgData().userId, 10) || 0; }
    /** Does the Jobs app show a filed group on its owner's My next? */
    function lgInJobs() { return lgFlag(lgData().jobs); }
    function lgFileWords() { return lgInJobs() ? 'File to Jobs' : 'File the group'; }
    function lgRoot() { return $('zl-lg'); }
    function lgGroupIsOpen(id) {
        return lg.openGroupId !== null && String(lg.openGroupId) === String(id) && !!$('zl-lg-group-' + id);
    }

    /** A lead of this search changed: draw it again wherever it is shown (the open group, its batch's row, the person's own list). */
    function lgRefreshAfterAction(bid) {
        var inGroup = !!bid && lgGroupIsOpen(bid);
        if (inGroup) { lgShowGroup(bid, false); }
        var row = bid ? $('zl-batch-leads-' + bid) : null;
        if (row) {
            var shown = row.dataset.loaded && row.style.display !== 'none' && row.style.display !== '';
            row.dataset.loaded = '';
            if (shown || !inGroup) { loadBatchLeads(bid); }
        }
        if (!inGroup && lg.myLeadsShown) { loadMyLeads(); }
    }

    /** "7 to contact · 2 done · 1 skipped" */
    function lgCountsLine(g) {
        var t = (parseInt(g.open, 10) || 0) + ' to contact · ' + (parseInt(g.contacted, 10) || 0) + ' done';
        var skipped = parseInt(g.skipped, 10) || 0;
        return skipped ? t + ' · ' + skipped + ' skipped' : t;
    }
    /** How it went, in the server's words; '' until there is something to say. */
    function lgHowLine(g) {
        var how = (g && g.how) || {};
        var any = ['emailed', 'calls', 'skipped', 'callbacks'].some(function (k) { return (parseInt(how[k], 10) || 0) > 0; });
        return any && typeof how.text === 'string' && how.text ? 'How it went: ' + how.text : '';
    }
    /** A UTC time ('Y-m-d H:i:s') as "Today", "3d ago", "Dec 5" ... */
    function lgWhen(utc) { return utc ? formatDate(String(utc).replace(' ', 'T') + 'Z') : ''; }
    /** ... and with its hour, on this device: "Dec 5, 9:14 AM". */
    function lgTime(utc) {
        var d = new Date(String(utc || '').replace(' ', 'T') + 'Z');
        return isNaN(d.getTime()) ? '' : dayText(d, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    }
    function lgSay(text, cls) {
        var root = lgRoot();
        if (root) { root.innerHTML = '<div class="' + (cls || 'zl-lg-empty') + '">' + escHtml(text) + '</div>'; }
    }
    function lgMsg(scope, text, tone) {
        var m = scope ? scope.querySelector('.zl-lg-msg') : null;
        if (!m) { return; }
        m.textContent = text || '';
        m.className = 'zl-lg-msg' + (tone === 'err' ? ' is-err' : (tone === 'ok' ? ' is-ok' : ''));
    }

    function lgInit(later) {
        var root = lgRoot();
        if (lg.inited || !root) { return; }
        lg.inited = true;
        root.addEventListener('click', lgOnClick);
        root.addEventListener('change', lgOnChange);
        var banner = $('zl-w-leadbanner');   // "7 leads to contact": to the groups
        if (banner) { banner.addEventListener('click', function () { lgBackToList(true); }); }
        if (!later) { lgLoadGroups(); }
    }

    /* ---- the list ---------------------------------------------------- */

    function lgLoadGroups() {
        if (!lg.inited || !lgRoot()) { return; }
        var seq = ++lg.listSeq;
        ajaxPost('zl_groups_list', { scope: lgCanAll() ? lg.scope : 'mine' })
            .then(function (resp) {
                if (seq !== lg.listSeq) { return; }
                if (!resp || !resp.success || !resp.data) {
                    if (lg.openGroupId === null) { lgSay(extractMsg(resp)); }
                    return;
                }
                lg.data = resp.data;
                if (lg.openGroupId === null) { lgRenderList(); }
            })
            .catch(function (err) {
                if (seq === lg.listSeq && lg.openGroupId === null) { lgSay((err && err.said) || 'Could not load the groups. ' + tryAgain()); }
            });
    }

    function lgRenderList() {
        var root = lgRoot();
        if (!root) { return; }
        lg.openGroupId = null;
        lg.group = null;
        var d = lg.data || {};
        // A pick in progress, or "Filed to ...", stays as it is while the list below it is drawn again.
        if (!$('zl-lg-listbody') || !root.contains($('zl-lg-listbody'))) {
            root.innerHTML = '<div id="zl-lg-modeslot" hidden></div><div id="zl-lg-pickhost" class="zl-lg-pickwrap" hidden></div>' +
                             '<div id="zl-lg-listbody" class="zl-lg-listbody"></div>';
        }
        if (lgCanAll()) {
            $('zl-lg-modeslot').innerHTML = '<div class="zl-lg-modebar" role="group" aria-label="Whose groups">' + ['mine', 'all'].map(function (scope) {
                var on = lg.scope === scope;
                return '<button type="button" class="zl-lg-mode' + (on ? ' is-on' : '') + '" data-lg-scope="' + scope + '" aria-pressed="' + (on ? 'true' : 'false') + '">' +
                       (scope === 'mine' ? 'Mine' : 'All') + '</button>';
            }).join('') + '</div>';
            $('zl-lg-modeslot').hidden = false;
        }
        var unfiled = Array.isArray(d.unfiled) ? d.unfiled : [];
        var groups  = Array.isArray(d.groups) ? d.groups : [];
        var h = '';
        if (unfiled.length) {
            h += '<div class="zl-lg-sub">Searches to file</div>';
            unfiled.forEach(function (b) {
                var n = parseInt(b.total_leads, 10) || 0;
                h += '<div class="zl-lg-unfiled"><div class="zl-lg-unfiled-main">' +
                     '<div class="zl-lg-unfiled-tag">' + escHtml(b.batch_tag || ('Search #' + b.id)) + '</div>' +
                     '<div class="zl-lg-meta">' + n + ' lead' + (n === 1 ? '' : 's') + (b.created_at ? ' · ' + escHtml(lgWhen(b.created_at)) : '') + '</div></div>' +
                     '<button type="button" class="zl-lg-btn zl-lg-btn-primary" data-lg-pick="' + (parseInt(b.id, 10) || 0) + '">Pick &amp; file</button></div>';
            });
        }
        if (groups.length) {
            if (unfiled.length) { h += '<div class="zl-lg-sub">Groups</div>'; }
            groups.forEach(function (g) {
                var how = lgHowLine(g);
                h += '<button type="button" class="zl-lg-row' + (g.closed ? ' is-closed' : '') + '" data-lg-open="' + (parseInt(g.id, 10) || 0) + '">' +
                     '<span class="zl-lg-row-text"><span class="zl-lg-row-premise">' + escHtml(g.premise) + (g.is_test ? ' <span class="zl-w-badge-test">Test</span>' : '') + '</span>' +
                     '<span class="zl-lg-row-meta">' + (g.owner_name ? escHtml(g.owner_name) + ' · ' : '') + escHtml(lgCountsLine(g)) +
                     (g.filed_at ? ' · ' + escHtml(lgWhen(g.filed_at)) : '') + (g.closed ? ' · Closed' : '') + '</span>' +
                     (how ? '<span class="zl-lg-row-how">' + escHtml(how) + '</span>' : '') + '</span>' +
                     '<span class="zl-lg-row-go" aria-hidden="true">›</span></button>';
            });
        } else if (!unfiled.length) {
            h += '<div class="zl-lg-empty">' + (hasPerm('can_generate_test') || hasPerm('can_generate_full')
                ? 'No lead groups yet. Run a search, pick the leads to work, and file them.'
                : 'No lead groups yet. Leads filed to you show up here.') + '</div>';
        }
        $('zl-lg-listbody').innerHTML = h;
    }

    /** Open the Lead groups panel and scroll to it, after so many ms (80 when it is only "true"). */
    function lgFocus(delay) {
        var panel = $('zl-panel-groups');
        if (panel && panel.classList.contains('collapsed')) {
            panel.classList.remove('collapsed');
            panel.classList.add('expanded');
        }
        lgScrollTo(panel || lgRoot(), typeof delay === 'number' && delay > 0 ? delay : 80);
    }

    function lgScrollTo(el, delay) {
        if (!el) { return; }
        setTimeout(function () {
            try { el.scrollIntoView({ behavior: 'smooth', block: 'start' }); } catch (e) { el.scrollIntoView(true); }
        }, delay);
    }

    /** `focus`: true (scroll to it) or the number of ms to wait before that. */
    function lgBackToList(focus) {
        lg.openGroupId = null;
        lg.group = null;
        if (lg.data) { lgRenderList(); } else { lgSay('Loading groups…', 'zl-w-loading'); }
        lgLoadGroups();
        if (focus) { lgFocus(focus); }
    }

    /* ---- one group --------------------------------------------------- */

    function lgShowGroup(id, focus) {
        id = parseInt(id, 10) || 0;
        var root = lgRoot();
        if (!root || id <= 0) { return; }
        lgInit();
        var again = lgGroupIsOpen(id);   // drawn again: what is there stays until the new one comes
        lg.openGroupId = id;
        if (!again) { lgSay('Opening the group…', 'zl-w-loading'); }
        if (focus) { lgFocus(focus); }
        var seq = ++lg.groupSeq;
        var fail = function (words) {
            if (seq !== lg.groupSeq || String(lg.openGroupId) !== String(id)) { return; }
            root.innerHTML = lgBackBtn() + '<div class="zl-lg-empty">' + escHtml(words) + '</div>';
        };
        ajaxPost('zl_group_leads', { group_id: id })
            .then(function (resp) {
                var d = resp && resp.success ? resp.data : null;
                if (!d || !d.group || !d.group.id) { fail(extractMsg(resp)); return; }
                if (seq === lg.groupSeq && String(lg.openGroupId) === String(id)) { lgRenderGroup(d); }
            })
            .catch(function () { fail('Could not open the group. Check the connection and try again.'); });
    }

    function lgBackBtn() {
        return '<button type="button" class="zl-lg-back" data-lg-back="1">← Lead groups</button>';
    }

    /** Rename, close, reopen: its owner, or a lead admin (the server checks again). */
    function lgMay(g) {
        return g.view !== 'own_leads' && (lgIsAdmin() || (parseInt(g.owner_user_id, 10) || 0) === lgMe());
    }

    function lgRenderGroup(d) {
        var root = lgRoot(), g = d.group;
        lg.group = g;
        var gid = parseInt(g.id, 10) || 0;
        var how = lgHowLine(g);
        var h = lgBackBtn();
        h += '<div class="zl-lg-head" id="zl-lg-group-' + gid + '">';
        h += '<div class="zl-lg-title">' + escHtml(g.premise) + (g.closed ? ' <span class="zl-lg-closed">Closed</span>' : '') + '</div>';
        h += '<div class="zl-lg-meta">' + (g.owner_name ? 'Owner: ' + escHtml(g.owner_name) + ' · ' : '') + escHtml(lgCountsLine(g)) +
             (g.view === 'own_leads' ? ' · only your leads in it' : '') + '</div>';
        if (how) { h += '<div class="zl-lg-how">' + escHtml(how) + '</div>'; }
        if (lgMay(g)) {
            h += '<div class="zl-lg-acts"><button type="button" class="zl-lg-btn" data-lg-form-open="rename">Rename</button>' +
                 (lgIsAdmin() ? '<button type="button" class="zl-lg-btn" data-lg-form-open="reassign">Reassign</button>' : '') +
                 '<button type="button" class="zl-lg-btn" data-lg-state="' + (g.closed ? 'open' : 'closed') + '">' + (g.closed ? 'Reopen' : 'Close') + '</button></div>';
            h += lgForm('rename', 'Name', '<input type="text" class="zl-lg-input" maxlength="120" value="' + escHtml(g.premise) + '">');
            if (lgIsAdmin()) {
                h += lgForm('reassign', 'Give the group to', '<select class="zl-lg-select zl-lg-owner-select"><option value="">Loading…</option></select>');
            }
        }
        h += '<div class="zl-lg-msg" role="status"></div></div>';
        var leads = Array.isArray(d.leads) ? d.leads : [];
        h += '<div class="zl-lg-leads" id="zl-lg-leads-' + gid + '">';
        if (!leads.length) { h += '<div class="zl-lg-empty">No leads in this group.</div>'; }
        leads.forEach(function (l) { h += lgCard(l, g); });
        h += '</div>';
        root.innerHTML = h;
        bindLeadEvents(root.querySelector('.zl-lg-leads'));
        if (lgIsAdmin()) { lgFillUserSelects(root, g); }
    }

    /** One of the header's small forms: a field, Save and Cancel. */
    function lgForm(which, label, field) {
        return '<div class="zl-lg-form" data-lg-form="' + which + '" hidden><label class="zl-lg-field"><span>' + label + '</span>' + field + '</label>' +
               '<div class="zl-lg-formacts"><button type="button" class="zl-lg-btn zl-lg-btn-primary" data-lg-save="' + which + '">Save</button>' +
               '<button type="button" class="zl-lg-btn" data-lg-cancel="1">Cancel</button></div></div>';
    }

    /** The lead's card, with who has it, the last thing done with it, its way into the CRM, and a lead admin's Reassign. */
    function lgCard(l, g) {
        var x = '<div class="zl-lg-leadmeta">';
        if (l.assigned_name) { x += '<div class="zl-lg-assignee">Assigned to <strong>' + escHtml(l.assigned_name) + '</strong></div>'; }
        var e = l.last_event;
        if (e && e.detail) { x += '<div class="zl-lg-last">' + (e.at ? escHtml(lgTime(e.at)) + ' · ' : '') + escHtml(e.detail) + '</div>'; }
        var crm = String(l.ns_state || '');
        if (crm === 'queued' || crm === 'creating') { x += '<div class="zl-lg-ns">Adding to the CRM…</div>'; }
        else if (crm === 'failed') { x += '<div class="zl-lg-ns is-bad">Not in the CRM. A lead admin should look at it.</div>'; }
        if (lgIsAdmin() && g.view !== 'own_leads' && String(l.contact_status || 'pending') === 'pending') {
            x += '<label class="zl-lg-field zl-lg-field-inline"><span>Reassign</span><select class="zl-lg-select zl-lg-lead-reassign" data-lead-id="' +
                 (parseInt(l.id, 10) || 0) + '" data-current="' + (parseInt(l.assigned_user_id, 10) || 0) + '"><option value="">Loading…</option></select></label>';
        }
        x += '</div>';
        var card = buildLeadCard(l, g.id);
        var at   = card.lastIndexOf('</div>');
        return card.substring(0, at) + x + '</div>';
    }

    /** The people leads can be given to. A good answer is kept; a failed one is asked for again next time. */
    function lgUsers() {
        if (lg.users) { return Promise.resolve(lg.users); }
        if (!lg.usersP) {
            lg.usersP = ajaxPost('zl_get_assignable_users', {})
                .then(function (resp) {
                    lg.usersP = null;
                    if (resp && resp.success && resp.data && Array.isArray(resp.data.users)) { lg.users = resp.data.users; }
                    return lg.users || [];
                })
                .catch(function () { lg.usersP = null; return []; });
        }
        return lg.usersP;
    }

    /** The <option>s: `selected` is chosen, `blank` is a first empty choice, `withMe` adds me when I am not among them. */
    function lgOptions(list, selected, blank, withMe) {
        var me = lgMe(), haveMe = false, h = '';
        list.forEach(function (u) {
            var id = parseInt(u.id, 10) || 0;
            if (!id) { return; }
            haveMe = haveMe || id === me;
            var label = String(u.name || ('User #' + id));
            if (id === me && label !== 'You') { label += ' (me)'; }
            h += '<option value="' + id + '"' + (id === selected ? ' selected' : '') + '>' + escHtml(label) + '</option>';
        });
        if (withMe && !haveMe && me) { h = '<option value="' + me + '"' + (me === selected ? ' selected' : '') + '>Me</option>' + h; }
        return (blank ? '<option value="">' + escHtml(blank) + '</option>' : '') + h;
    }

    /** Who may own a group: people who can open this app. */
    function lgOwners(list) { return list.filter(function (u) { return u.can_own_group !== false; }); }

    function lgFillUserSelects(root, g) {
        lgUsers().then(function (list) {
            var i, owners = root.querySelectorAll('.zl-lg-owner-select'), one = root.querySelectorAll('.zl-lg-lead-reassign');
            for (i = 0; i < owners.length; i++) { owners[i].innerHTML = lgOptions(lgOwners(list), parseInt(g.owner_user_id, 10) || 0, 'Choose a person…', false); }
            for (i = 0; i < one.length; i++) { one[i].innerHTML = lgOptions(list, -1, 'Choose a person…', false); }
        });
    }

    /* ---- presses ------------------------------------------------------ */

    function lgOnClick(e) {
        var root = lgRoot();
        var t = e.target && e.target.closest
            ? e.target.closest('[data-lg-scope],[data-lg-pick],[data-lg-open],[data-lg-back],[data-lg-form-open],[data-lg-state],[data-lg-save],[data-lg-cancel]')
            : null;
        if (!t || !root || !root.contains(t)) { return; }
        var head = t.closest('.zl-lg-head');
        if (t.hasAttribute('data-lg-scope')) {
            lgSetScope(t.getAttribute('data-lg-scope'));
        } else if (t.hasAttribute('data-lg-pick')) {
            lgOpenPick(t.getAttribute('data-lg-pick'), $('zl-lg-pickhost'));
            lgScrollTo($('zl-lg-pickhost'), 80);   // it opens above the list, so it may be out of sight
        } else if (t.hasAttribute('data-lg-open')) {
            lgShowGroup(t.getAttribute('data-lg-open'), false);
        } else if (t.hasAttribute('data-lg-back')) {
            lgBackToList(false);
        } else if (t.hasAttribute('data-lg-form-open')) {
            lgToggleForm(head, t.getAttribute('data-lg-form-open'));
        } else if (t.hasAttribute('data-lg-cancel')) {
            lgToggleForm(head, '');
        } else if (t.hasAttribute('data-lg-state')) {
            lgUpdate(t, head, { group_state: t.getAttribute('data-lg-state') });
        } else if (t.getAttribute('data-lg-save') === 'rename') {
            var name = head.querySelector('.zl-lg-input').value.trim();
            if (!name) { lgMsg(head, 'Give the group a name.', 'err'); return; }
            lgUpdate(t, head, { premise: name });
        } else {
            var who = parseInt(head.querySelector('.zl-lg-owner-select').value, 10) || 0;
            if (!who) { lgMsg(head, 'Pick who gets the group.', 'err'); return; }
            lgUpdate(t, head, { owner_user_id: who });
        }
    }

    function lgSetScope(scope) {
        if (scope === lg.scope || (scope !== 'mine' && !lgCanAll())) { return; }
        lg.scope = scope;
        lg.data  = null;
        lgRenderList();   // the two buttons as they are now
        $('zl-lg-listbody').innerHTML = '<div class="zl-w-loading">Loading groups…</div>';
        lgLoadGroups();
    }

    /** Show one of the header's forms, or none (''). */
    function lgToggleForm(head, which) {
        var forms = head.querySelectorAll('.zl-lg-form');
        for (var i = 0; i < forms.length; i++) {
            forms[i].hidden = forms[i].getAttribute('data-lg-form') !== which || !forms[i].hidden;   // the same button again closes it
            if (!forms[i].hidden) {
                var field = forms[i].querySelector('input,select');
                if (field) { field.focus(); }
            }
        }
        lgMsg(head, '', '');
    }

    function lgUpdate(btn, head, fields) {
        var gid = lg.group ? parseInt(lg.group.id, 10) || 0 : 0;
        if (!gid || btn.disabled) { return; }
        var data = { group_id: gid };
        Object.keys(fields).forEach(function (k) { data[k] = fields[k]; });
        setBtnBusy(btn);
        ajaxPost('zl_group_update', data)
            .then(function (resp) {
                clearBtnBusy(btn);
                if (!resp || !resp.success) { lgMsg(head, extractMsg(resp), 'err'); return; }
                lgShowGroup(gid, false);   // a reassigned group's leads went with it: drawn again
                lgLoadGroups();
                loadStats();
            })
            .catch(function () {
                clearBtnBusy(btn);
                lgMsg(head, 'Could not change the group. Check the connection and try again.', 'err');
            });
    }

    /** A lead admin gives one lead to someone else. */
    function lgOnChange(e) {
        var sel = e.target;
        if (!sel || !sel.classList || !sel.classList.contains('zl-lg-lead-reassign')) { return; }
        var who = parseInt(sel.value, 10) || 0;
        var lid = parseInt(sel.getAttribute('data-lead-id'), 10) || 0;
        var gid = lg.group ? lg.group.id : 0;
        if (!who || !lid || !gid) { return; }
        if (who === (parseInt(sel.getAttribute('data-current'), 10) || 0)) { sel.value = ''; return; }
        var fail = function (words) {
            sel.disabled = false;
            sel.value = '';
            if (!leadSay(lid, words, 'err')) { lgMsg(lgRoot().querySelector('.zl-lg-head'), words, 'err'); }
        };
        sel.disabled = true;
        ajaxPost('zl_assign_leads', { lead_ids: [lid], assignee_id: who })
            .then(function (resp) {
                if (!resp || !resp.success) { fail('Not reassigned: ' + extractMsg(resp)); return; }
                lgRefreshAfterAction(gid);
                loadStats();
            })
            .catch(function (err) { fail('Not reassigned: ' + (err && err.message ? err.message : 'the connection failed') + '.'); });
    }

    /* ---- Pick the leads to work ---------------------------------------- */

    /**
     * One pick panel per search at a time. Any other one for it (after a search, in the list of groups, in its batch's row)
     * goes: the batch's row shows its leads again, the other two are emptied.
     */
    function lgCloseOtherPicks(batchId, host) {
        var picks = document.querySelectorAll('.zl-lg-pick[data-batch-id="' + (parseInt(batchId, 10) || 0) + '"]');
        for (var i = 0; i < picks.length; i++) {
            var h = picks[i].parentNode;
            if (!h || h === host) { continue; }
            if (h.id === 'zl-batch-leads-' + batchId) {
                h.dataset.loaded = '';
                loadBatchLeads(batchId);
            } else {
                h.innerHTML = '';
                h.hidden = true;
            }
        }
    }

    function lgOpenPick(batchId, host) {
        batchId = parseInt(batchId, 10) || 0;
        if (!host || !batchId) { return; }
        lgCloseOtherPicks(batchId, host);
        var seq = lgClaimHost(host);
        host.hidden = false;
        host.innerHTML = '<div class="zl-w-loading">Loading the leads to pick…</div>';
        ajaxPost('zl_get_batch_leads', { batch_id: batchId })
            .then(function (resp) {
                if (!lgHostIs(host, seq)) { return; }
                var d = resp && resp.success ? resp.data : null;
                if (!d) {
                    host.innerHTML = '<div class="zl-lg-empty">' + escHtml(extractMsg(resp)) + '</div>';
                    return;
                }
                var b = d.batch || {};
                var leads = Array.isArray(d.leads) ? d.leads : [];
                if (b.filed_at) {
                    host.innerHTML = lgFiledLine(b.owner_name, b.owner_user_id, b.premise, batchId, null);
                    lgBindDone(host);
                } else if (!d.can_file) {
                    if (host.id === 'zl-pick-panel' || host.id === 'zl-lg-pickhost') { host.hidden = true; host.innerHTML = ''; }
                    else if (leads.length) { renderLeadCards(leads, host, batchId); }
                    else { host.innerHTML = '<div class="zl-w-empty">No leads in this search.</div>'; }
                } else if (!leads.length) {
                    host.innerHTML = '<div class="zl-lg-empty">This search found no leads to file.</div>';
                } else {
                    lgRenderPick(host, batchId, leads, d.suggested_premise || '');
                }
            })
            .catch(function () {
                if (lgHostIs(host, seq)) { host.innerHTML = '<div class="zl-lg-empty">Could not load the leads. Check the connection and try again.</div>'; }
            });
    }
    /** Two searches picked one after the other into the same place: only the last one's leads may be drawn there. */
    function lgClaimHost(host) { host.lgSeq = (host.lgSeq || 0) + 1; return host.lgSeq; }
    function lgHostIs(host, seq) { return host.lgSeq === seq; }

    function lgRenderPick(host, batchId, leads, suggested) {
        lgCloseOtherPicks(batchId, host);   // one opened elsewhere meanwhile goes too
        var n = leads.length;
        var file = '<button type="button" class="zl-w-btn zl-w-btn-primary zl-lg-file">' + lgFileWords() + '</button>';
        var h = '<div class="zl-lg-pick" data-batch-id="' + batchId + '">';
        h += '<div class="zl-lg-pick-head"><div class="zl-lg-title">Pick the leads to work</div>' +
             '<div class="zl-lg-meta"><span class="zl-lg-pick-n">' + n + ' of ' + n + ' picked</span> · ' +
             '<button type="button" class="zl-lg-link zl-lg-pick-toggle">Untick all</button></div></div>';
        h += '<label class="zl-lg-field"><span>Name the group</span><input type="text" class="zl-lg-input zl-lg-premise" maxlength="120" value="' + escHtml(suggested) + '"></label>';
        if (lgIsAdmin()) {
            h += '<label class="zl-lg-field"><span>Assign to</span><select class="zl-lg-select zl-lg-pick-owner"><option value="' + lgMe() + '">Me</option></select></label>';
        }
        h += file + '<div class="zl-lg-msg" role="status"></div><div class="zl-lg-pick-cards">';
        leads.forEach(function (l) {
            // no Email, Call or Contacted here: a lead is worked once it is filed
            h += '<div class="zl-lg-pickcard"><label class="zl-lg-chk"><input type="checkbox" class="zl-lg-pick-cb" value="' + (parseInt(l.id, 10) || 0) + '" checked>' +
                 '<span>Work this lead</span></label>' + buildLeadCard(l, batchId, true) + '</div>';
        });
        h += '</div>' + (n > 3 ? file : '') + '</div>';
        host.innerHTML = h;
        var pick = host.querySelector('.zl-lg-pick');
        bindLeadEvents(pick.querySelector('.zl-lg-pick-cards'));
        pick.addEventListener('change', function (e) {
            if (e.target && e.target.classList && e.target.classList.contains('zl-lg-pick-cb')) { lgPickCount(pick); }
        });
        pick.addEventListener('click', function (e) {
            var t = e.target && e.target.closest ? e.target.closest('.zl-lg-pick-toggle, .zl-lg-file') : null;
            if (!t) { return; }
            e.stopPropagation();
            if (t.classList.contains('zl-lg-file')) { lgFile(pick, batchId, host); return; }
            var cbs = pick.querySelectorAll('.zl-lg-pick-cb');
            var all = Array.prototype.every.call(cbs, function (c) { return c.checked; });
            for (var i = 0; i < cbs.length; i++) { cbs[i].checked = !all; }
            lgPickCount(pick);
        });
        if (lgIsAdmin()) {
            lgUsers().then(function (list) {
                var sel = pick.querySelector('.zl-lg-pick-owner');
                if (sel && list.length) { sel.innerHTML = lgOptions(lgOwners(list), lgMe(), '', true); }
            });
        }
    }

    /** How many are picked; the ones that are not look so. */
    function lgPickCount(pick) {
        var cbs = pick.querySelectorAll('.zl-lg-pick-cb'), on = 0;
        for (var i = 0; i < cbs.length; i++) {
            if (cbs[i].checked) { on++; }
            var card = cbs[i].closest('.zl-lg-pickcard');
            if (card) { card.classList.toggle('is-off', !cbs[i].checked); }
        }
        pick.querySelector('.zl-lg-pick-n').textContent = on + ' of ' + cbs.length + ' picked';
        pick.querySelector('.zl-lg-pick-toggle').textContent = on === cbs.length ? 'Untick all' : 'Tick all';
    }

    function lgFile(pick, batchId, host) {
        var ids = [], btns = pick.querySelectorAll('.zl-lg-file');
        Array.prototype.forEach.call(pick.querySelectorAll('.zl-lg-pick-cb'), function (c) {
            var id = parseInt(c.value, 10) || 0;
            if (c.checked && id > 0) { ids.push(id); }
        });
        if (!ids.length) { lgMsg(pick, 'Tick at least one lead to work.', 'err'); return; }
        var data  = { batch_id: batchId, lead_ids: ids, premise: pick.querySelector('.zl-lg-premise').value.trim() };
        var sel   = pick.querySelector('.zl-lg-pick-owner');
        var owner = sel ? (parseInt(sel.value, 10) || 0) : 0;
        if (owner > 0) { data.owner_user_id = owner; }
        var done = function () { Array.prototype.forEach.call(btns, clearBtnBusy); };
        Array.prototype.forEach.call(btns, setBtnBusy);
        lgMsg(pick, 'Filing…', '');
        ajaxPost('zl_file_group', data)
            .then(function (resp) {
                if (!resp || !resp.success || !resp.data) {
                    done();
                    if (resp && resp.data && resp.data.filed) {   // filed meanwhile, on another screen: shown filed, with its group
                        lgOpenPick(batchId, host);
                        lgLoadGroups();
                        return;
                    }
                    lgMsg(pick, extractMsg(resp), 'err');
                    return;
                }
                var r = resp.data;
                var inBatches = !!(host.closest && host.closest('#zl-batch-list'));
                host.innerHTML = lgFiledLine(r.owner_name, owner > 0 ? owner : lgMe(), r.premise, r.group_id, r);
                lgBindDone(host);
                if (inBatches) { lgRowFiled(host.closest('.zl-w-batch-row')); }
                loadStats();
                lgLoadGroups();
                loadMyLeads();
                if (!inBatches && hasPerm('view_batch_history')) { loadBatches(); }
            })
            .catch(function () {
                done();
                lgMsg(pick, 'Could not file it. Check the connection and try again.', 'err');
            });
    }

    /** A batch's row, filed from there: nothing to file any more, and Delete says what would go with it. */
    function lgRowFiled(row) {
        var file = row ? row.querySelector('.zl-btn-file-jobs') : null;
        var del  = row ? row.querySelector('.zl-btn-delete-batch') : null;
        if (file) { file.parentNode.removeChild(file); }
        if (del) { del.setAttribute('data-filed', '1'); }
    }

    /** "Filed to Jordan's Jobs · Widgets · Springfield", with Open group; `r`, the reply just received, adds what was left out. */
    function lgFiledLine(ownerName, ownerId, premise, gid, r) {
        var mine  = (parseInt(ownerId, 10) || 0) === lgMe() || !ownerName;
        var whose = mine ? (lgInJobs() ? 'your Jobs' : 'you') : escHtml(ownerName) + (lgInJobs() ? '’s Jobs' : '');
        var left  = r ? (parseInt(r.already, 10) || 0) : 0;
        return '<div class="zl-lg-done" role="status"><span>' + (r ? '✓ ' : '') + 'Filed to ' + whose + ' · ' + escHtml(premise || 'Lead group') + '</span>' +
               (left ? '<span class="zl-lg-done-note">' + left + ' lead' + (left === 1 ? ' was' : 's were') + ' left out: already in another open group or given out recently.</span>' : '') +
               '<button type="button" class="zl-w-btn zl-w-btn-outline zl-w-btn-sm zl-lg-open-filed" data-group-id="' + (parseInt(gid, 10) || 0) + '">Open group</button></div>';
    }

    function lgBindDone(host) {
        var b = host.querySelector('.zl-lg-open-filed');
        if (b) {
            b.addEventListener('click', function (e) {
                e.stopPropagation();
                lgShowGroup(this.getAttribute('data-group-id'), true);
            });
        }
    }

    function initPanels() {
        initPanelToggles();
        initTeamLeads();
    }

    if ($('zl-widget-wrap')) {
        initPanels();
    } else {
        document.addEventListener('zdz_widgets_rendered', initPanels);
    }

})();
