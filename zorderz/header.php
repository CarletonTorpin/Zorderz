<?php
/**
 * The header for our theme
 *
 * @package Zorderz
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!DOCTYPE html>
<html <?php language_attributes(); ?> data-theme="system">
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
	<meta name="theme-color" content="#ffffff" media="(prefers-color-scheme: light)">
	<meta name="theme-color" content="#0f172a" media="(prefers-color-scheme: dark)">
	<meta name="apple-mobile-web-app-capable" content="yes">
	<meta name="apple-mobile-web-app-status-bar-style" content="default">
	<meta name="apple-mobile-web-app-title" content="<?php echo esc_attr( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.pwa.short_name', ZDZ_Business_Profile::name() ) : get_bloginfo( 'name' ) ); ?>">
	<link rel="apple-touch-icon" href="<?php echo esc_url( get_template_directory_uri() . '/assets/images/icon-192.png' ); ?>">
	<link rel="apple-touch-icon" sizes="180x180" href="<?php echo esc_url( get_template_directory_uri() . '/assets/images/apple-touch-icon-180.png' ); ?>">
	<link rel="manifest" href="<?php echo esc_url( home_url( '/zdz-manifest.json' ) ); ?>">
	<link rel="profile" href="https://gmpg.org/xfn/11">

	<?php
	/**
	 * FOUC prevention — apply the saved theme BEFORE first paint.
	 *
	 * Without this, the page renders with data-theme="system" (the HTML default)
	 * and then visibly snaps to the user's saved theme when app.js loads. The
	 * script reads localStorage synchronously in <head> so the correct theme is
	 * already on <html> before the browser lays out the body. Because this runs
	 * before any stylesheet, it's zero-cost and prevents the flash.
	 */
	?>
	<script>
	(function(){try{var t=localStorage.getItem('zdz_theme');if(t&&/^(light|dark|sunlight|system)$/.test(t)){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();
	/* larger-text pref must also apply before first paint */
	(function(){try{if(localStorage.getItem('zdz_textscale')==='lg'){document.documentElement.setAttribute('data-zdz-textscale','lg');}}catch(e){}})();
	</script>

	<?php
	/**
	 * Inline critical CSS for app shell & skeleton screen.
	 *
	 * This block renders the background color, bottom nav bar shape, and a
	 * pulsing skeleton placeholder BEFORE any external CSS or JS downloads, so
	 * on a slow connection the app's frame is there at once, not a blank screen.
	 *
	 * When app.js finishes booting and adds .zdz-ready to <body>, the skeleton
	 * hides and the real content appears. If it never does, a CSS animation in
	 * app.css shows the page after a few seconds.
	 *
	 * These styles intentionally duplicate a small subset of app.css / style.css
	 * tokens — that's the point. They must work before those files download.
	 */
	?>
	<style>
	/* ---- Skeleton: shown before JS boots ---- */
	/* :where() weighs nothing, so app.css paints the page as soon as it is there: a heavier rule here would keep this
	   color for good, and the bar at the top would stand out from the page. */
	body{margin:0;background:#F1F5F9;overflow:hidden}
	@media(prefers-color-scheme:dark){:where(html:not([data-theme="light"]):not([data-theme="sunlight"])) body{background:#020617}}
	:where(html[data-theme="dark"]) body{background:#020617}
	:where(html[data-theme="light"]) body{background:#E9EEF5}
	:where(html[data-theme="sunlight"]) body{background:#fff}
	.zdz-skeleton{position:fixed;inset:0;z-index:9999;display:flex;flex-direction:column;
	  font-family:'Inter',system-ui,-apple-system,sans-serif}
	.zdz-skel-main{flex:1;padding:60px 16px 16px}
	.zdz-skel-bar{height:14px;border-radius:7px;margin-bottom:12px;
	  background:rgba(148,163,184,.15);animation:zdz-pulse 1.8s ease-in-out infinite}
	.zdz-skel-bar.w60{width:60%}.zdz-skel-bar.w80{width:80%}.zdz-skel-bar.w45{width:45%}
	.zdz-skel-card{height:80px;border-radius:12px;margin-bottom:12px;
	  background:rgba(148,163,184,.08);animation:zdz-pulse 1.8s ease-in-out .3s infinite}
	.zdz-skel-dock{display:flex;gap:12px;margin:20px 0 24px;justify-content:center}
	.zdz-skel-dot{width:48px;height:48px;border-radius:14px;
	  background:rgba(148,163,184,.1);animation:zdz-pulse 1.8s ease-in-out .15s infinite}
	.zdz-skel-nav{position:fixed;bottom:0;left:0;right:0;height:calc(49px + env(safe-area-inset-bottom,0px));
	  padding-bottom:env(safe-area-inset-bottom,0);display:flex;align-items:center;justify-content:center;
	  background:rgba(255,255,255,.82);backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);
	  border-top:1px solid rgba(226,232,240,1)}
	@media(prefers-color-scheme:dark){
	  html:not([data-theme="light"]):not([data-theme="sunlight"]) .zdz-skel-bar{background:rgba(148,163,184,.08)}
	  html:not([data-theme="light"]):not([data-theme="sunlight"]) .zdz-skel-card{background:rgba(148,163,184,.05)}
	  html:not([data-theme="light"]):not([data-theme="sunlight"]) .zdz-skel-dot{background:rgba(148,163,184,.06)}
	  html:not([data-theme="light"]):not([data-theme="sunlight"]) .zdz-skel-nav{
	    background:rgba(30,41,59,.82);border-top-color:rgba(51,65,85,1)}
	}
	html[data-theme="dark"] .zdz-skel-bar{background:rgba(148,163,184,.08)}
	html[data-theme="dark"] .zdz-skel-card{background:rgba(148,163,184,.05)}
	html[data-theme="dark"] .zdz-skel-dot{background:rgba(148,163,184,.06)}
	html[data-theme="dark"] .zdz-skel-nav{background:rgba(30,41,59,.82);border-top-color:rgba(51,65,85,1)}
	@keyframes zdz-pulse{0%,100%{opacity:1}50%{opacity:.4}}
	/* Hide skeleton once app boots */
	body.zdz-ready .zdz-skeleton,body.zdz-ready #zdz-slow-start,body.zdz-ready #zdz-stuck-reload{display:none}
	/* Hide main content until app boots (prevents FOUC) */
	body:not(.zdz-ready) #view-main,
	body:not(.zdz-ready) #app-viewport,
	body:not(.zdz-ready) #zdz-bug-overlay,
	body:not(.zdz-ready) #zdz-install-banner,
	body:not(.zdz-ready) #toast-container{visibility:hidden;height:0;overflow:hidden}
	</style>

	<?php wp_head(); ?>
</head>

<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<?php
/**
 * A way out when the app never starts: a script that did not arrive leaves the grey bars standing, and an app on the
 * Home Screen has no reload of its own. This watcher stands in the page itself, because the files are what may be
 * missing (app.js has a rescue of its own, for an error while it runs). It offers one button after six seconds, or after
 * three when something has failed, and takes it away again when a slow phone gets there after all. While the files are
 * still on their way it only says so, and offers the button after twenty seconds: to begin again would take longer still.
 * Pages without the app have none of it.
 */
if ( wp_script_is( 'zdz-app-js', 'enqueued' ) ) :
	?>
<script>
(function () {
	var began = Date.now(), last = 0, failed = false, button = null, note = null;
	function ready() { return document.body.classList.contains('zdz-ready'); }
	function say() {
		note = document.createElement('div');
		note.id = 'zdz-slow-start';
		note.setAttribute('role', 'status');
		note.textContent = <?php echo wp_json_encode( __( 'Still loading. The first time takes the longest.', 'zorderz' ) ); ?>;
		note.style.cssText = 'position:fixed;left:16px;right:16px;bottom:calc(136px + env(safe-area-inset-bottom, 0px));z-index:2147483647;' +
			'text-align:center;color:var(--sys-text-sec, #64748B);font:500 15px/1.4 system-ui, sans-serif';
		document.body.appendChild(note);
	}
	function offer() {
		button = document.createElement('button');
		button.type = 'button';
		button.id = 'zdz-stuck-reload';
		button.textContent = <?php echo wp_json_encode( __( 'Reload', 'zorderz' ) ); ?>;
		button.style.cssText = 'position:fixed;left:50%;transform:translateX(-50%);bottom:calc(72px + env(safe-area-inset-bottom, 0px));' +
			'z-index:2147483647;min-height:48px;padding:0 28px;border:0;border-radius:999px;cursor:pointer;' +
			'background:var(--sys-brand, #5150D6);color:var(--sys-text-brand, #fff);font:700 17px/1 system-ui, sans-serif;box-shadow:0 6px 20px rgba(0,0,0,.35)';
		button.addEventListener('click', function () {
			button.disabled = true;
			button.textContent = <?php echo wp_json_encode( __( 'Loading…', 'zorderz' ) ); ?>;
			try {
				var u = new URL(window.location.href);
				u.searchParams.set('cb', Date.now().toString(36));   // past a kept copy of this same page
				window.location.replace(u.toString());
			} catch (e) { window.location.reload(); }
		});
		document.body.appendChild(button);
	}
	function fail(e) {
		var from = e && e.target && (e.target.src || e.target.href);
		if (typeof from === 'string' && from.indexOf(window.location.origin) !== 0) { return; }   // the app starts without what comes from elsewhere
		failed = true;
	}
	window.addEventListener('error', fail, true);   // "true": a file that did not load says so only on the way down
	window.addEventListener('unhandledrejection', fail);
	var look = setInterval(function () {
		if (ready()) {
			clearInterval(look);
			window.removeEventListener('error', fail, true);
			window.removeEventListener('unhandledrejection', fail);
			if (button) { button.remove(); }
			if (note) { note.remove(); }
			return;
		}
		var waited = Date.now() - began, coming = document.readyState === 'loading' && !failed;
		if (coming) { last = Date.now(); }   // the last file is in: the app has five seconds to start
		if (!note && coming && waited >= 4000) { say(); }
		if (!button && ((coming ? waited >= 20000 : (last ? Date.now() - last >= 5000 : waited >= 6000)) || (failed && waited >= 3000))) { offer(); }
	}, 1000);
})();
</script>
<?php endif; ?>

<!-- App shell skeleton — visible instantly, hidden by zdz-ready -->
<div class="zdz-skeleton" aria-hidden="true" role="presentation">
	<div class="zdz-skel-main">
		<div class="zdz-skel-bar w60"></div>
		<div class="zdz-skel-bar w45"></div>
		<div class="zdz-skel-dock">
			<div class="zdz-skel-dot"></div>
			<div class="zdz-skel-dot"></div>
			<div class="zdz-skel-dot"></div>
			<div class="zdz-skel-dot"></div>
		</div>
		<div class="zdz-skel-card"></div>
		<div class="zdz-skel-card"></div>
		<div class="zdz-skel-bar w80"></div>
		<div class="zdz-skel-bar w60"></div>
		<div class="zdz-skel-card"></div>
	</div>
	<div class="zdz-skel-nav"></div>
</div>