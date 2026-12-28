/**
 * Zorderz Jobs - primary-nav integration.
 *
 * Injects a "Jobs" item into the theme's main nav (.bnav) right after "Apps",
 * mirroring how other apps inject nav items. Tapping it opens the
 * Jobs app via the theme's global openApp('jobs').
 *
 * Idempotent; re-tries because .bnav / other plugins' nav items can render late.
 *
 * @package Zorderz\Jobs
 */
(function () {
	'use strict';

	var cfg = window.zjobNav || {};
	// Kiosk / no-access users never get the Jobs nav (a shared device is not a person; the server still gates).
	// WordPress hands a script's settings over as text: no is "", yes is "1".
	if ('canSeeJobs' in cfg && !cfg.canSeeJobs) { return; }

	function drawIcons() {
		if (window.lucide && typeof window.lucide.createIcons === 'function') {
			try { window.lucide.createIcons(); } catch (e) { /* non-fatal */ }
		}
	}

	function inject() {
		var bnav = document.querySelector('.bnav');
		if (!bnav) { return false; }
		if (bnav.querySelector('.ni-jobs')) { return true; } // already injected

		var apps = bnav.querySelector('.ni[data-view="sv-dash"]');

		var btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'ni ni-jobs';
		var label = cfg.label || 'Jobs';
		btn.setAttribute('aria-label', label);
		btn.innerHTML = '<i data-lucide="clipboard-list"></i><span class="ni-label"></span>';
		btn.querySelector('.ni-label').textContent = label;
		btn.addEventListener('click', function (e) {
			e.preventDefault();
			// Don't let any generic .ni -> switchView handler also fire.
			e.stopImmediatePropagation();
			if (typeof window.openApp === 'function') {
				window.openApp('jobs');
			}
		});

		// Place right after the Apps item in the DOM (CSS order also enforces this).
		if (apps && apps.parentNode) {
			apps.parentNode.insertBefore(btn, apps.nextSibling);
		} else {
			bnav.appendChild(btn);
		}
		drawIcons();
		return true;
	}

	// A project link (/?zprj=<id>[&at=orders]) opens the Projects app on that project.
	function openProjectLink() {
		var id = '', at = '';
		try {
			var qs = new URLSearchParams(window.location.search);
			id = qs.get('zprj') || '';
			at = qs.get('at') || '';
		} catch (e) { return; }
		if (!id || typeof window.openApp !== 'function') { return false; }
		window.zjobOpenProject = { id: id, at: at };
		window.openApp('projects');
		return true;
	}
	// Asked for before its panel is on the page, the app would open behind the home screen: then it waits for the panels.
	var drawn = document.querySelector('.dash-widget-container[data-app-id="projects"]');
	if (!drawn || !openProjectLink()) {
		document.addEventListener('zdz_widgets_rendered', function once() {
			document.removeEventListener('zdz_widgets_rendered', once);
			openProjectLink();
		});
	}

	// Fire now + on the usual lifecycle events, plus a couple of delayed retries
	// (the bar and other plugins' nav items can render after us).
	if (!inject()) {
		document.addEventListener('DOMContentLoaded', inject);
	}
	document.addEventListener('zdz_widgets_rendered', inject);
	setTimeout(inject, 500);
	setTimeout(inject, 1500);
})();
