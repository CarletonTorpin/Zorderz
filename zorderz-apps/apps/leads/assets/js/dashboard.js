/**
 * Zorderz Leads: the Leads page of the WordPress admin.
 *
 *   a search     its filters go to the server, which does the work; this page asks every three seconds how far it is
 *   its leads    shown when its row is opened; marked contacted or skipped, or made in the CRM when they never got there
 *   the rest     read the CRM's status, delete a search, send a test search's leads to the CRM
 *
 * zlData (class-zl-dashboard.php) has the address of the requests and their nonce.
 */
(function ($) {
    'use strict';

    // ── The search that runs ──────────────────────────────────────────
    var isRunning = false;
    var startTime = null;

    /** Hold the form while a search runs, or free it. */
    function hold(on) {
        isRunning = on;
        $('#zl-btn-test, #zl-btn-full, #zl-salesperson, #zl-lookback, #zl-product-filter, #zl-city-zip, #zl-spend-min, #zl-spend-max').prop('disabled', on);
    }

    /** The business's currency sign. */
    function moneySign() {
        if (window.ZDZ && window.ZDZ.ui && typeof window.ZDZ.ui.sign === 'function') { return window.ZDZ.ui.sign(); }
        return (window.zdzData && window.zdzData.currencySign) || '$';
    }

    // ── Generation buttons ────────────────────────────────────────────

    /** A test: three leads, none of them made in the CRM. */
    $(document).on('click', '#zl-btn-test', function () {
        if (isRunning) return;
        startGeneration(true);
    });

    $(document).on('click', '#zl-btn-full', function () {
        if (isRunning) return;
        if (!confirm('Run a full search? The leads of a salesperson\'s search are filed to them and made in the CRM.')) return;
        startGeneration(false);
    });

    /**
     * Start a search with the filters as they stand.
     *
     * @param {boolean} isTest
     */
    function startGeneration(isTest) {
        var min = parseFloat($('#zl-spend-min').val()) || 0;
        var max = parseFloat($('#zl-spend-max').val()) || 0;
        var filters = {
            salesperson: $('#zl-salesperson').val(),
            is_test: isTest ? 1 : 0,
            lookback_days: parseInt($('#zl-lookback').val(), 10) || 0,
            product_filter: $.trim($('#zl-product-filter').val()),
            city_zip_filter: $.trim($('#zl-city-zip').val()),
            spend_min: min,
            spend_max: max
        };
        startTime = Date.now();
        hold(true);

        $('#zl-progress').show();
        setProgress(0);
        clearLog();
        log((isTest ? 'Test search' : 'Full search') + ' for ' + $.trim($('#zl-salesperson option:selected').text()));
        if (filters.product_filter) { log('Product filter: "' + filters.product_filter + '"'); }
        if (filters.city_zip_filter) { log('Place: "' + filters.city_zip_filter + '"'); }
        if (min > 0 || max > 0) { log('Spent: ' + moneySign() + min + ' to ' + (max > 0 ? moneySign() + max : 'no limit')); }
        log('Look back: ' + $.trim($('#zl-lookback option:selected').text()));

        ajaxPost('zl_start_background', filters, function (data) {
            log('Search #' + data.batch_id + ' started. It runs on the server; you may close this page.');
            setProgress(5);
            pollBatchProgress(data.batch_id);
        });
    }

    /** Watch a search: ask every three seconds until it ends. */
    var _pollTimer = null;
    var _lastPollMsg = '';
    function pollBatchProgress(batchId) {
        if (_pollTimer) { clearInterval(_pollTimer); _pollTimer = null; }
        _lastPollMsg = '';

        var lastStalledAt = 0;

        function doPoll() {
            $.post(zlData.ajaxUrl, {
                action: 'zl_poll_batch_progress',
                nonce: zlData.nonce,
                batch_id: batchId
            }, function (resp) {
                if (!resp || !resp.success) { return; }
                var d = resp.data || {};
                var pct    = d.pct || 0;
                var msg    = d.message || '';
                var status = d.status || 'unknown';
                var step   = d.step || '';

                setProgress(pct);

                // the log gets each sentence once
                if (msg && msg !== _lastPollMsg) {
                    log('[' + step + ' ' + pct + '%] ' + msg + elapsed());
                    _lastPollMsg = msg;
                }

                if (d.stalled && status !== 'complete' && status !== 'error') {
                    var now = Date.now();
                    if (now - lastStalledAt > 30000) {
                        log('Nothing heard for ' + (d.last_heartbeat_s || 0) + 's. Still watching.');
                        lastStalledAt = now;
                    }
                }

                if (status === 'complete') {
                    clearInterval(_pollTimer);
                    _pollTimer = null;
                    generationComplete();
                } else if (status === 'no_matches') {
                    clearInterval(_pollTimer);
                    _pollTimer = null;
                    setProgress(100);
                    hold(false);
                    setTimeout(function () { location.reload(); }, 4000);
                } else if (status === 'error') {
                    clearInterval(_pollTimer);
                    _pollTimer = null;
                    hold(false);
                }
            }).fail(function () {
                log('The connection failed; trying again.');
            });
        }

        doPoll();
        _pollTimer = setInterval(doPoll, 3000);
    }

    /** It is done: the page is read again, with the search in its list. */
    function generationComplete() {
        hold(false);
        setTimeout(function () {
            location.reload();
        }, 4000);
    }

    /** How long it has taken, " [42s]". */
    function elapsed() {
        if (!startTime) return '';
        var s = Math.round((Date.now() - startTime) / 1000);
        return ' [' + s + 's]';
    }

    // ── AJAX Helper ───────────────────────────────────────────────────

    /**
     * One request. A gateway's error (502, 503, 504) and a timeout are tried twice more, after 5 and 10 seconds.
     *
     * @param {string}   action
     * @param {object}   data
     * @param {function} onSuccess
     * @param {function} [onError]  without it the error goes to the log, and the form is freed
     */
    function ajaxPost(action, data, onSuccess, onError) {
        var maxRetries = 2;
        var retryDelay = 5000;

        function attemptRequest(attempt) {
            var payload = $.extend({}, data, { action: action, nonce: zlData.nonce });

            $.ajax({
                url: zlData.ajaxUrl,
                type: 'POST',
                data: payload,
                timeout: 360000,
                success: function (response) {
                    if (response.success) {
                        onSuccess(response.data);
                    } else {
                        var msg = response.data || 'Unknown error';
                        if (typeof onError === 'function') {
                            onError(msg);
                        } else {
                            log('Error: ' + msg);
                            hold(false);
                        }
                    }
                },
                error: function (xhr, status, error) {
                    var httpStatus = xhr ? xhr.status : 0;

                    var isRetryable = (httpStatus === 502 || httpStatus === 503 || httpStatus === 504 || status === 'timeout');
                    if (isRetryable && attempt < maxRetries) {
                        var reason = status === 'timeout' ? 'Request timed out' : 'HTTP ' + httpStatus;
                        var delaySec = (retryDelay * Math.pow(2, attempt)) / 1000;
                        log(reason + '; retrying in ' + delaySec + 's (attempt ' + (attempt + 2) + '/' + (maxRetries + 1) + ')…');
                        setTimeout(function () {
                            attemptRequest(attempt + 1);
                        }, retryDelay * Math.pow(2, attempt));
                        return;
                    }

                    var msg = '';

                    if ((!httpStatus || httpStatus === 0) && status === 'error') {
                        msg = 'the connection was lost';
                    } else {
                        msg = error || status || 'Request failed';
                    }

                    // The server's own words, when it gave any
                    if (xhr && xhr.responseText) {
                        try {
                            var resp = JSON.parse(xhr.responseText);
                            if (resp && resp.data) msg = resp.data;
                        } catch (e) {
                            // no answer of ours
                        }
                    }
                    if (httpStatus && httpStatus > 0) {
                        msg += ' [HTTP ' + httpStatus + ']';
                    }
                    if (typeof onError === 'function') {
                        onError(msg);
                    } else {
                        log('The request failed: ' + msg);
                        hold(false);
                    }
                }
            });
        }

        attemptRequest(0);
    }

    // ── Progress UI ───────────────────────────────────────────────────

    function setProgress(pct) {
        $('#zl-progress-bar').css('width', pct + '%').text(pct + '%');
    }

    function clearLog() {
        $('#zl-progress-log').empty();
    }

    /** A line of the log. The latest 300 are kept. */
    function log(msg) {
        var $log = $('#zl-progress-log');
        $log.append('<div class="zl-log-line">' + escapeHtml(msg) + '</div>');

        var $lines = $log.children('.zl-log-line');
        if ($lines.length > 300) {
            $lines.slice(0, $lines.length - 300).remove();
        }

        $log.scrollTop($log[0].scrollHeight);
    }

    /** Text for HTML. */
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** A JSON text's value, or null. */
    function safelyParseJSON(jsonStr) {
        if (!jsonStr) return null;
        try {
            return JSON.parse(jsonStr);
        } catch (e) {
            return null;
        }
    }

    // ── A search's leads ──────────────────────────────────────────────
    $(document).on('click', '.zl-toggle-btn', function () {
        var batchId = $(this).data('batch-id');
        var $leadsRow = $('#zl-leads-' + batchId);
        var $btn = $(this);

        if ($leadsRow.is(':visible')) {
            $leadsRow.hide();
            $btn.text('▶');
        } else {
            $leadsRow.show();
            $btn.text('▼');
            loadBatchLeads(batchId);
        }
    });

    function loadBatchLeads(batchId) {
        var $container = $('#zl-leads-container-' + batchId);

        ajaxPost('zl_get_batch_leads', { batch_id: batchId }, function (data) {
            if (!data.leads || data.leads.length === 0) {
                $container.html('<p class="zl-empty-state">No leads in this search.</p>');
                return;
            }

            var html = '';

            if (data.batch && data.batch.ai_summary) {
                html += '<div class="zl-ai-summary"><strong>Ai summary:</strong> ' + escapeHtml(data.batch.ai_summary) + '</div>';
            }

            data.leads.forEach(function (lead, idx) {
                var scoreClass = lead.score >= 70 ? 'zl-score-high' : (lead.score >= 40 ? 'zl-score-med' : 'zl-score-low');
                var statusClass = lead.contact_status === 'contacted' ? 'zl-contacted' : (lead.contact_status === 'skipped' ? 'zl-skipped' : 'zl-pending');
                var plainName = ((lead.first_name || '') + ' ' + (lead.last_name || '')).trim();
                var fullName = escapeHtml(plainName);

                html += '<div class="zl-lead-card" data-lead-id="' + lead.id + '">';

                html += '<div class="zl-card-header">';
                html += '<span class="zl-score ' + scoreClass + '">' + parseFloat(lead.score).toFixed(0) + '</span>';
                html += '<div class="zl-card-name">';
                html += '<strong>' + fullName + '</strong>';
                // a company, unless it is the person's own name again
                if (lead.organization && lead.organization.trim().toLowerCase() !== plainName.toLowerCase()) {
                    html += ' <span class="zl-card-org">(' + escapeHtml(lead.organization) + ')</span>';
                }
                html += '</div>';
                html += '<span class="zl-contact-status ' + statusClass + '">' + escapeHtml(ucfirst(lead.contact_status)) + '</span>';
                
                // the CRM's status
                var nsStatus = lead.nutshell_status ? lead.nutshell_status.toLowerCase() : 'open';
                var nsStatusClass = 'zl-ns-open';
                if (nsStatus === 'won') nsStatusClass = 'zl-ns-won';
                else if (nsStatus === 'lost') nsStatusClass = 'zl-ns-lost';
                else if (nsStatus === 'cancelled') nsStatusClass = 'zl-ns-cancelled';
                if (lead.nutshell_status) {
                    html += '<span class="zl-ns-status-badge ' + nsStatusClass + '">' + escapeHtml(ucfirst(lead.nutshell_status)) + '</span>';
                }

                html += '<div class="zl-card-actions">';
                if (lead.contact_status !== 'contacted') {
                    html += '<button class="button button-small zl-mark-contacted" data-lead-id="' + lead.id + '">✓ Contacted</button> ';
                }
                if (lead.contact_status !== 'skipped') {
                    html += '<button class="button button-small zl-mark-skipped" data-lead-id="' + lead.id + '">✕ Skip</button>';
                }
                
                // Create now: a lead that never reached the CRM
                if ((lead.crm_recoverable === 1 || lead.crm_recoverable === '1' || lead.crm_recoverable === true) && !lead.nutshell_lead_id) {
                    html += ' <button class="button button-small zl-recover-lead" data-lead-id="' + lead.id + '" title="This lead never reached the CRM. Create it there now; it is never made twice.">Create now</button>';
                }

                if (lead.nutshell_lead_id) {
                    html += ' <a href="https://app.nutshell.com/lead/' + lead.nutshell_lead_id + '" target="_blank" class="button button-small zl-nutshell-link">Open in the CRM ↗</a>';
                }
                
                html += '</div>';
                html += '</div>';

                if (lead.city) {
                    html += '<div class="zl-card-location">' + escapeHtml(lead.city) + '</div>';
                }

                html += '<div class="zl-card-contact">';
                if (lead.email && lead.no_email) html += escapeHtml(lead.email) + ' (asked not to be emailed)';
                else if (lead.email) html += '<a href="mailto:' + escapeHtml(lead.email) + '">' + escapeHtml(lead.email) + '</a>';
                if (lead.email && lead.phone) html += ' &nbsp;|&nbsp; ';
                if (lead.phone) html += '<a href="tel:' + escapeHtml(lead.phone) + '">' + escapeHtml(lead.phone) + '</a>';
                if (lead.nutshell_lead_id) html += ' &nbsp;|&nbsp; CRM lead #' + escapeHtml(lead.nutshell_lead_id);
                html += '</div>';

                html += '<div class="zl-card-section">';
                html += '<span class="zl-card-label">What they bought:</span> ';
                html += escapeHtml(lead.purchase_summary || 'Nothing is listed.');
                html += '</div>';

                if (lead.nutshell_interests) {
                    html += '<div class="zl-card-section">';
                    html += '<span class="zl-card-label">From the CRM:</span> ';
                    html += escapeHtml(lead.nutshell_interests);
                    html += '</div>';
                }

                if (lead.contact_notes) {
                    html += '<div class="zl-card-section zl-card-notes">';
                    html += '<span class="zl-card-label">Notes:</span> ' + escapeHtml(lead.contact_notes);
                    html += '</div>';
                }

                if (lead.salesperson_notes) {
                    html += '<div class="zl-sp-notes">';
                    html += '<div class="zl-collapsible-toggle">Notes <span>▼</span></div>';
                    html += '<div class="zl-collapsible-content" style="display:none;">' + escapeHtml(lead.salesperson_notes) + '</div>';
                    html += '</div>';
                }

                if (lead.purchase_history) {
                    var ph = safelyParseJSON(lead.purchase_history);
                    if (ph && ph.length > 0) {
                        html += '<div class="zl-purchase-history">';
                        html += '<div class="zl-collapsible-toggle">Purchase history <span>▼</span></div>';
                        html += '<div class="zl-collapsible-content" style="display:none;"><ul>';
                        ph.forEach(function(item) {
                            var desc = item.description || item.name || 'Item';
                            var amt = item.amount !== undefined ? parseFloat(item.amount).toFixed(2) : '0.00';
                            var dt = item.date || item.created_at || '';
                            html += '<li><strong>' + escapeHtml(dt) + '</strong>: ' + escapeHtml(desc) + ' (' + escapeHtml(moneySign() + amt) + ')</li>';
                        });
                        html += '</ul></div></div>';
                    }
                }

                if (lead.nutshell_custom_fields) {
                    var cf = safelyParseJSON(lead.nutshell_custom_fields);
                    if (cf && Object.keys(cf).length > 0) {
                        html += '<div class="zl-custom-fields">';
                        html += '<div class="zl-collapsible-toggle">The CRM\'s own fields <span>▼</span></div>';
                        html += '<div class="zl-collapsible-content" style="display:none;"><ul>';
                        for (var key in cf) {
                            html += '<li><strong>' + escapeHtml(key) + ':</strong> ' + escapeHtml(String(cf[key])) + '</li>';
                        }
                        html += '</ul></div></div>';
                    }
                }

                html += '</div>'; // end card
            });
            $container.html(html);
        });
    }

    // ── Collapsible toggles ───────────────────────────────────────────
    $(document).on('click', '.zl-collapsible-toggle', function() {
        var $content = $(this).next('.zl-collapsible-content');
        $content.slideToggle(200);
        var $icon = $(this).find('span');
        if ($icon.text() === '▼') $icon.text('▲');
        else $icon.text('▼');
    });

    // ── The CRM's status ──────────────────────────────────────────────
    $(document).on('click', '#zl-btn-sync-nutshell', function() {
        var $btn = $(this);
        $btn.prop('disabled', true);
        
        var $progress = $('#zl-sync-progress');
        if(!$progress.length) {
            $btn.after('<span id="zl-sync-progress" style="margin-left:10px;color:#2271b1;font-weight:600;">Reading the CRM…</span>');
            $progress = $('#zl-sync-progress');
        } else {
            $progress.text('Reading the CRM…').css('color', '#2271b1').show();
        }

        ajaxPost('zl_sync_nutshell', {}, function(data) {
            $btn.prop('disabled', false);
            $progress.text(data.message || 'The CRM was read.').css('color', '#065f46').delay(5000).fadeOut();
            
            // the searches that are open are drawn again
            $('.zl-toggle-btn').each(function() {
                if ($(this).text() === '▼') {
                    loadBatchLeads($(this).data('batch-id'));
                }
            });
        }, function(err) {
            $btn.prop('disabled', false);
            $progress.text('Error: ' + err).css('color', '#991b1b');
        });
    });

    // ── Lead actions ──────────────────────────────────────────────────

    $(document).on('click', '.zl-mark-contacted', function () {
        var leadId = $(this).data('lead-id');
        var notes = prompt('Add a note (optional):') || '';
        updateContactStatus(leadId, 'contacted', notes);
    });

    $(document).on('click', '.zl-mark-skipped', function () {
        var leadId = $(this).data('lead-id');
        updateContactStatus(leadId, 'skipped', '');
    });

    /** Create now: make a lead in the CRM that never got there. */
    $(document).on('click', '.zl-recover-lead', function () {
        var $btn = $(this);
        var leadId = $btn.data('lead-id');
        recoverLead(leadId, $btn);
    });

    function recoverLead(leadId, $btn) {
        if (!leadId) { return; }
        $btn.prop('disabled', true).text('Creating\u2026');
        var $row = $('[data-lead-id="' + leadId + '"]').closest('.zl-leads-container');
        var batchId = $row.length ? $row.attr('id').replace('zl-leads-container-', '') : null;
        ajaxPost('zl_retry_lead', { lead_id: leadId },
            function (data) {
                var action = (data && data.action) ? data.action : 'created';
                $btn.text(action === 'adopted' ? '✓ It was there' : '✓ Created');
                log('Lead ' + leadId + ': ' + ((data && data.label) || 'created in the CRM.'));
                if (batchId) { setTimeout(function () { loadBatchLeads(batchId); }, 800); }
            },
            function (data) {
                var label = (data && data.label) ? data.label : (typeof data === 'string' ? data : 'The CRM did not take it.');
                var retryable = !(data && data.retryable === false);
                $btn.prop('disabled', !retryable).text(retryable ? 'Try again' : label);
                log('Lead ' + leadId + ' is not in the CRM: ' + label);
            }
        );
    }

    function updateContactStatus(leadId, status, notes) {
        ajaxPost('zl_update_contact_status', {
            lead_id: leadId,
            contact_status: status,
            contact_notes: notes
        }, function () {
            var $row = $('[data-lead-id="' + leadId + '"]').closest('.zl-leads-container');
            var batchId = $row.attr('id').replace('zl-leads-container-', '');
            loadBatchLeads(batchId);
        });
    }

    // ── Delete a search ──────────────────────────────────────────────
    $(document).on('click', '.zl-delete-batch', function () {
        var $btn = $(this);
        var batchId = $btn.data('batch-id');
        var leadCount = parseInt($btn.data('lead-count'), 10) || 0;
        var batchTag = $btn.data('batch-tag') || 'Search #' + batchId;

        var msg = 'Delete "' + batchTag + '"';
        if (leadCount > 0) {
            msg += ' and its ' + leadCount + ' lead' + (leadCount !== 1 ? 's' : '') + '?\n\n';
            msg += 'A later search may then find these customers again.';
        } else {
            msg += '?\n\nIt has no leads.';
        }
        if (!confirm(msg)) return;

        ajaxPost('zl_delete_batch', { batch_id: batchId }, function () {
            $btn.closest('tr').fadeOut(300, function () { $(this).remove(); });
            $('#zl-leads-' + batchId).fadeOut(300, function () { $(this).remove(); });
        });
    });

    // ── A test search's leads, to the CRM after all ─────────────────
    $(document).on('click', '.zl-send-to-nutshell', function () {
        var batchId = $(this).data('batch-id');
        if (!confirm('Make every lead of this test search in the CRM?\n\nThey become real leads there, and their cool-down starts.')) return;

        var $btn = $(this);
        $btn.prop('disabled', true).text('Sending…');
        sendTestToNutshell(batchId, 0, $btn, 0, 0);
    });

    /** Five leads a request, at most ten requests. */
    function sendTestToNutshell(batchId, offset, $btn, totalCreated, attempts) {
        if (attempts >= 10) {
            $btn.text('Send to the CRM').prop('disabled', false).removeClass('button-disabled');
            alert(totalCreated + ' leads were sent. The others were not taken by the CRM; try again later.');
            loadBatchLeads(batchId);
            return;
        }

        ajaxPost('zl_send_test_to_nutshell', { batch_id: batchId, offset: offset }, function (data) {
            var running = totalCreated + (data.created || 0);
            if (data.done) {
                $btn.text('✓ Sent (' + running + ')').addClass('button-disabled').prop('disabled', true);
                loadBatchLeads(batchId);
            } else {
                sendTestToNutshell(batchId, data.next_offset, $btn, running, attempts + 1);
            }
        }, function (errorMsg) {
            $btn.text('Send to the CRM').prop('disabled', false).removeClass('button-disabled');
            if (totalCreated > 0) {
                alert(totalCreated + (totalCreated === 1 ? ' lead was' : ' leads were') + ' sent, then:\n\n' + errorMsg);
            } else {
                alert('No lead was sent to the CRM:\n\n' + errorMsg);
            }
            loadBatchLeads(batchId);
        });
    }

    // ── Utility ───────────────────────────────────────────────────────

    function ucfirst(str) {
        if (!str) return '';
        return str.charAt(0).toUpperCase() + str.slice(1);
    }

})(jQuery);