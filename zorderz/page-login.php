<?php
/**
 * Template Name: Zorderz Login
 *
 * Handles three modes:
 *   1. Bridge interstitial (Safari → tells user to open PWA)
 *   2. Normal login with PWA polling (generates request_id, polls for bridge token)
 *   3. Normal login without polling (non-PWA context, desktop, etc.)
 *
 * When the app is opened cold from the home screen, a short code is the fallback way in.
 *
 * @package Zorderz
 */

// A sign-in form's key, or one person's code: no page cache keeps a copy.
if ( class_exists( 'ZDZ_Form_Keys' ) ) {
	ZDZ_Form_Keys::not_kept();
}

// ── Bridge interstitial mode ────────────────────────────────────────────
// This fires when Safari redirects here after Magic Login validates the token.
// The user is already authenticated in Safari. We show a confirmation with
// a login code for the PWA, and optionally write a bridge token
// to CacheStorage as a supplemental mechanism.
$is_bridge = ! empty( $_GET['magic-login-bridge'] ) && $_GET['magic-login-bridge'] === '1';

if ( $is_bridge ) {
	$bridge_token = isset( $_GET['bridge_token'] ) ? sanitize_text_field( $_GET['bridge_token'] ) : '';
	$request_id   = isset( $_GET['request_id'] ) ? sanitize_text_field( $_GET['request_id'] ) : '';
	$bridge_code  = isset( $_GET['bridge_code'] ) ? sanitize_text_field( $_GET['bridge_code'] ) : '';
	$is_cold_start = empty( $request_id );
	// The page this sign-in started from (a vault document, say). This browser is signed in
	// now, so it can open right here; the Home Screen app steps stay below.
	$bridge_next = class_exists( 'ZDZ_Login_Next' ) ? ZDZ_Login_Next::clean( isset( $_GET['zdz_next'] ) ? wp_unslash( (string) $_GET['zdz_next'] ) : '' ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- ZDZ_Login_Next::clean() keeps only a same-site path matching ^/[A-Za-z0-9/_.-]*$ and returns '' for anything else

	// The login/bridge card is white, so it wants the DARK-ink wide lockup: the
	// Business Profile's, else a logo set in the Customizer.
	$login_logo_url = '';
	if ( class_exists( 'ZDZ_Business_Profile' ) ) {
		$login_logo_url = ZDZ_Business_Profile::logo( 'wide', 'light' )['url'];
	}
	if ( '' === $login_logo_url ) {
		$logo_light     = get_theme_mod( 'zdz_logo_light', '' );
		$logo_dark      = get_theme_mod( 'zdz_logo_dark', '' );
		$custom_logo_id = get_theme_mod( 'custom_logo' );
		$login_logo_url = $logo_dark
			?: ( $custom_logo_id ? wp_get_attachment_image_url( $custom_logo_id, 'full' ) : ( $logo_light ?: '' ) );
	}

	// Brand ramp top colour, for the browser-chrome tint and as the gradient's
	// resolved default: the Business Profile's ramp, else the platform's own
	// (--ref-brand-600, #433FBD).
	$brand_top = '#433FBD';
	if ( class_exists( 'ZDZ_Business_Profile' ) ) {
		$ramp = ZDZ_Business_Profile::get( 'brand.ramp', array() );
		if ( is_array( $ramp ) && ! empty( $ramp['600'] ) && preg_match( '/^#([A-Fa-f0-9]{3}){1,2}$/', (string) $ramp['600'] ) ) {
			$brand_top = (string) $ramp['600'];
		}
	}

	// Minimal header — no full get_header() to avoid skeleton/SPA shell overhead.
	?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
	<meta name="theme-color" content="<?php echo esc_attr( $brand_top ); ?>">
	<meta name="robots" content="noindex, nofollow">
	<title><?php esc_html_e( 'Login Successful · Zorderz', 'zorderz' ); ?></title>
	<style>
		/* Brand ramp base — this standalone view loads no theme CSS. The Business
		   Profile :root overrides printed below, when present, re-skin it. */
		:root{--ref-brand-600:#433FBD;--ref-brand-900:#1D1D56;--ref-brand-950:#11123A}
		*{box-sizing:border-box;margin:0;padding:0}
		body{
			font-family:system-ui,-apple-system,BlinkMacSystemFont,'Segoe UI',sans-serif;
			background:linear-gradient(145deg,var(--ref-brand-600, #2563eb) 0%,var(--ref-brand-900, #1e3a8a) 50%,var(--ref-brand-950, #172554) 100%);
			min-height:100vh;display:flex;align-items:center;justify-content:center;
			padding:24px 16px;color:#111827;
		}
		.bridge-card{
			background:#fff;border-radius:20px;padding:40px 28px 32px;
			width:100%;max-width:360px;box-shadow:0 25px 60px rgba(0,0,0,.35);
			text-align:center;
		}
		.bridge-logo{margin-bottom:24px}
		.bridge-logo img{display:block;margin:0 auto;max-width:180px;max-height:60px;
			width:auto;height:auto;object-fit:contain}
		.bridge-icon{
			width:64px;height:64px;margin:0 auto 20px;
			background:#ECFDF5;border-radius:50%;display:flex;
			align-items:center;justify-content:center;
		}
		.bridge-icon svg{color:#047857;width:32px;height:32px}
		.bridge-title{font-size:20px;font-weight:700;margin-bottom:8px;color:#111827}
		.bridge-next{margin:4px 0 22px}
		.bridge-next-btn{display:block;width:100%;padding:14px 18px;border-radius:12px;background:#2563eb;color:#fff;
			font-size:16px;font-weight:700;text-decoration:none;text-align:center}
		.bridge-next-btn:active{background:#1d4ed8}
		.bridge-next-sub{font-size:13px;color:#6b7280;margin-top:8px;line-height:1.4}
		.bridge-sub{font-size:15px;color:#6b7280;line-height:1.5;margin-bottom:24px}
		.bridge-home-hint{
			display:inline-flex;align-items:center;gap:8px;
			background:#F0F9FF;border:1px solid #BAE6FD;border-radius:12px;
			padding:14px 20px;font-size:14px;font-weight:500;color:#0369A1;
		}
		.bridge-home-hint svg{width:20px;height:20px;flex-shrink:0}
		.bridge-note{font-size:12px;color:#9ca3af;margin-top:20px;line-height:1.4}
		.bridge-version{font-size:11px;color:#9ca3af;margin-top:16px}
		.bridge-code-wrap{margin:20px 0 4px;text-align:center}
		.bridge-code-label{font-size:13px;font-weight:500;color:#6b7280;margin-bottom:10px;text-transform:uppercase;letter-spacing:0.5px}
		.bridge-code{
			display:inline-block;font-size:36px;font-weight:800;letter-spacing:8px;
			color:#111827;background:#F9FAFB;border:2px solid #E5E7EB;
			border-radius:14px;padding:14px 24px;font-family:'SF Mono',ui-monospace,monospace;
			-webkit-user-select:all;user-select:all;
		}
		.bridge-code-expire{font-size:12px;color:#9ca3af;margin-top:8px}
		.bridge-or{font-size:12px;color:#d1d5db;margin:16px 0;text-transform:uppercase;letter-spacing:1px}
		/* Copy button */
		.bridge-copy-btn{
			display:inline-flex;align-items:center;gap:6px;
			margin-top:10px;padding:10px 20px;
			background:#EEF2FF;border:1px solid #C7D2FE;border-radius:10px;
			font-size:14px;font-weight:600;color:#4338CA;
			cursor:pointer;font-family:inherit;
			transition:background 150ms;
		}
		.bridge-copy-btn:active{background:#C7D2FE}
		.bridge-copy-btn svg{width:16px;height:16px}
		/* Step-by-step instructions */
		.bridge-steps{
			text-align:left;margin:20px 0 8px;
		}
		.bridge-step{
			display:flex;align-items:flex-start;gap:12px;
			margin-bottom:14px;font-size:14px;color:#374151;line-height:1.5;
		}
		.bridge-step-num{
			flex:0 0 28px;height:28px;border-radius:50%;
			background:#EEF2FF;color:#4338CA;font-weight:700;font-size:13px;
			display:flex;align-items:center;justify-content:center;
		}
		/* Swipe animation */
		.bridge-swipe-hint{
			display:flex;align-items:center;justify-content:center;
			margin:16px 0 8px;opacity:0.7;
		}
		.bridge-swipe-hand{
			animation:bridge-swipe 2s ease-in-out infinite;
			font-size:28px;
		}
		@keyframes bridge-swipe{
			0%,100%{transform:translateY(0)}
			50%{transform:translateY(-12px)}
		}
		@media(max-width:420px){
			body{padding:16px 12px}
			.bridge-card{padding:32px 20px 24px;border-radius:16px}
		}
	</style>
<?php if ( class_exists( 'ZDZ_Business_Profile' ) ) { ZDZ_Business_Profile::print_css_variables(); } ?>
</head>
<body>
<div class="bridge-card">
	<div class="bridge-logo">
		<?php if ( $login_logo_url ) : ?>
			<img src="<?php echo esc_url( $login_logo_url ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
		<?php else : ?>
			<strong style="font-size:22px;"><?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ) ); ?></strong>
		<?php endif; ?>
	</div>

	<div class="bridge-icon">
		<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5">
			<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
		</svg>
	</div>

	<div class="bridge-title">You're logged in!</div>
	<?php if ( $bridge_next ) : ?>
		<div class="bridge-next">
			<a class="bridge-next-btn" href="<?php echo esc_url( home_url( $bridge_next ) ); ?>"><?php esc_html_e( 'Open what you were opening', 'zorderz' ); ?></a>
			<div class="bridge-next-sub"><?php esc_html_e( 'It opens here in this browser. To use the Home Screen app instead, follow the steps below.', 'zorderz' ); ?></div>
		</div>
	<?php endif; ?>

	<?php if ( $bridge_code ) : ?>
		<?php
		$code_display = substr( $bridge_code, 0, 3 ) . ' ' . substr( $bridge_code, 3 );
		?>

		<div class="bridge-code-wrap">
			<div class="bridge-code-label">Your login code</div>
			<div class="bridge-code" id="bridge-code-value"><?php echo esc_html( $code_display ); ?></div>
			<div class="bridge-code-expire">Expires in 5 minutes</div>
			<button type="button" class="bridge-copy-btn" id="bridge-copy-btn" onclick="navigator.clipboard.writeText('<?php echo esc_js( $bridge_code ); ?>').then(function(){document.getElementById('bridge-copy-btn').innerHTML='<svg viewBox=&quot;0 0 24 24&quot; fill=&quot;none&quot; stroke=&quot;currentColor&quot; stroke-width=&quot;2.5&quot;><path d=&quot;M20 6L9 17l-5-5&quot;/></svg> Copied!';})">
				<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="9" y="9" width="13" height="13" rx="2"/><path d="M5 15H4a2 2 0 01-2-2V4a2 2 0 012-2h9a2 2 0 012 2v1"/></svg>
				Copy Code
			</button>
		</div>

		<div class="bridge-steps">
			<div class="bridge-step">
				<span class="bridge-step-num">1</span>
				<span><strong>Swipe up</strong> from the bottom of your screen to go to your Home Screen</span>
			</div>
			<div class="bridge-step">
				<span class="bridge-step-num">2</span>
				<span>Tap the <strong><?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'brand.pwa.short_name', ZDZ_Business_Profile::name() ) : get_bloginfo( 'name' ) ); ?></strong> app icon</span>
			</div>
			<div class="bridge-step">
				<span class="bridge-step-num">3</span>
				<span><?php echo wp_kses( __( 'Tap <strong>"Already have a code?"</strong>, then enter your email and the code above', 'zorderz' ), array( 'strong' => array() ) ); ?></span>
			</div>
		</div>

		<div class="bridge-swipe-hint">
			<span class="bridge-swipe-hand">👆</span>
		</div>

	<?php else : ?>
		<div class="bridge-sub">Open Zorderz from your Home Screen to continue. Your app will log in automatically.</div>

		<div class="bridge-home-hint">
			<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
				<path stroke-linecap="round" stroke-linejoin="round" d="m3 12 9-9 9 9M5 10v10a1 1 0 001 1h3m10-11v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1"/>
			</svg>
			Tap your Home Screen icon
		</div>
	<?php endif; ?>

	<p class="bridge-note">You can close this Safari tab after switching.</p>

	<div class="bridge-version">
		<?php echo esc_html( 'Zorderz v' . ( wp_get_theme()->get( 'Version' ) ?: ( defined( 'ZDZ_THEME_VER_FLOOR' ) ? ZDZ_THEME_VER_FLOOR : '' ) ) ); ?>
	</div>
</div>

<?php if ( $bridge_token ) : ?>
<script>
/**
 * Write the bridge token to CacheStorage as a best-effort supplemental mechanism.
 * Note: On modern iOS (16+), CacheStorage is isolated between Safari and the
 * standalone PWA, so this may not be picked up. The primary mechanisms are:
 *   - REST API polling (warm start)
 *   - Short login code (cold start)
 * It still helps on an iOS version that shares CacheStorage.
 */
(function(){
	try {
		if ('caches' in window) {
			caches.open('zdz-bridge-v1').then(function(cache) {
				var body = JSON.stringify({
					bridge_token: <?php echo wp_json_encode( $bridge_token ); ?>,
					request_id: <?php echo wp_json_encode( $request_id ); ?>,
					timestamp: Date.now()
				});
				var response = new Response(body, {
					headers: { 'Content-Type': 'application/json' }
				});
				cache.put('/_zdz-bridge-token', response);
			}).catch(function(){});
		}
	} catch(e) {}
})();
</script>
<?php endif; ?>

</body>
</html>
	<?php
	exit; // Stop WordPress from rendering anything else
}

// ── Normal login mode ───────────────────────────────────────────────────
// Redirect if already logged in: to the page that sent them here (ZDZ_Login_Next: ?zdz_next= or
// the cookie), else home.
if ( is_user_logged_in() ) {
	wp_safe_redirect( class_exists( 'ZDZ_Login_Next' ) ? ZDZ_Login_Next::url_or( home_url( '/' ) ) : home_url( '/' ) );
	exit;
}

// Remember where this sign-in should end up. Carried in the magic-link redirect_to (below) AND a
// short cookie, so the code claim and the PWA bridge find it too.
$zdz_login_next = class_exists( 'ZDZ_Login_Next' ) ? ZDZ_Login_Next::remember( ZDZ_Login_Next::from_request() ) : '';

// Same resolution as the bridge card above: white surface, so dark ink.
// Business Profile first, then the Customizer.
$login_logo_url = '';
if ( class_exists( 'ZDZ_Business_Profile' ) ) {
	$login_logo_url = ZDZ_Business_Profile::logo( 'wide', 'light' )['url'];
}
if ( '' === $login_logo_url ) {
	$logo_light     = get_theme_mod( 'zdz_logo_light', '' );
	$logo_dark      = get_theme_mod( 'zdz_logo_dark', '' );
	$custom_logo_id = get_theme_mod( 'custom_logo' );
	$login_logo_url = $logo_dark
		?: ( $custom_logo_id ? wp_get_attachment_image_url( $custom_logo_id, 'full' ) : ( $logo_light ?: '' ) );
}

// Build the redirect_to URL with bridge request_id placeholder.
// The JS will replace __REQUEST_ID__ with the actual UUID before the form submits.
$bridge_redirect = add_query_arg( 'zdz_bridge_request_id', '__ZDZ_REQUEST_ID__', home_url( '/' ) );
if ( '' !== $zdz_login_next ) {
	$bridge_redirect = add_query_arg( 'zdz_next', rawurlencode( $zdz_login_next ), $bridge_redirect );
}

// The same title at every address: the sign-in page answers all of them, and tells nothing of what is there.
add_filter(
	'document_title_parts',
	static function () {
		return array(
			'title' => __( 'Sign in', 'zorderz' ),
			'site'  => class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ),
		);
	},
	PHP_INT_MAX
);

// We include the header so WP enqueues styles/scripts, then overlay everything.
get_header(); ?>

<style>
	/* Full-screen takeover: a gradient on the brand ramp (falls back to blue) */
	.zdz-login-takeover {
		position: fixed;
		inset: 0;
		z-index: 999999;
		background: linear-gradient(145deg, var(--ref-brand-600, #2563eb) 0%, var(--ref-brand-900, #1e3a8a) 50%, var(--ref-brand-950, #172554) 100%);
		display: flex;
		align-items: center;
		justify-content: center;
		padding: 24px 16px;
		font-family: system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
		font-size: 16px;
		line-height: 1.5;
		color: #111827;
		/* Prevent iOS overscroll bounce */
		overflow: auto;
		-webkit-overflow-scrolling: touch;
	}

	/* ---- Card ---- */
	.login-card {
		background: #ffffff;
		border-radius: 24px;
		padding: 44px 32px 36px;
		width: 100%;
		max-width: 440px;
		box-shadow: 0 25px 60px rgba(0,0,0,0.35);
		text-align: center;
		overflow: hidden;
	}
	/* Guarantee containment of every child element */
	.login-card *,
	.login-card *::before,
	.login-card *::after {
		box-sizing: border-box !important;
		max-width: 100% !important;
	}

	/* ---- Logo ---- */
	.login-logo {
		margin-bottom: 28px;
	}
	.login-logo img {
		display: block;
		margin: 0 auto;
		max-width: 180px;
		max-height: 60px;
		width: auto;
		height: auto;
		object-fit: contain;
	}
	/* SVG fallback icon */
	.login-logo .logo-mark {
		width: 52px;
		height: 52px;
		color: var(--ref-brand-600, #2563eb);
		margin: 0 auto 10px;
	}
	.login-logo h1 {
		font-size: 22px;
		font-weight: 700;
		margin: 8px 0 2px;
		color: #111827;
	}
	.login-logo p {
		font-size: 13px;
		color: #6b7280;
		margin: 0;
	}

	/* ---- Magic Login overrides — containment & contrast ---- */
	.magic-login-section {
		text-align: left;
		width: 100%;
		overflow: hidden;
	}
	/* Force ALL text inside Magic Login plugin to high-contrast dark */
	.magic-login-section,
	.magic-login-section p,
	.magic-login-section span,
	.magic-login-section div,
	.magic-login-section label,
	.magic-login-section .description,
	.magic-login-section .magic-login-form p,
	.magic-login-section .magic-login-form span,
	.magic-login-section .magic-login-form label,
	.magic-login-section .magic-login-form .description {
		color: #374151 !important;
		font-size: 16px !important;
		line-height: 1.5 !important;
	}
	.magic-login-section label {
		display: block !important;
		font-size: 17px !important;
		font-weight: 600 !important;
		margin-bottom: 8px !important;
		color: #111827 !important;
	}
	.magic-login-section a {
		color: var(--ref-brand-600, #2563eb) !important;
		text-decoration: underline !important;
		font-size: 14px !important;
	}
	/* Inputs */
	.magic-login-section input[type="email"],
	.magic-login-section input[type="text"],
	.magic-login-section .magic-login-form input[type="email"],
	.magic-login-section .magic-login-form input[type="text"] {
		display: block !important;
		width: 100% !important;
		padding: 16px 18px !important;
		border: 2px solid #d1d5db !important;
		border-radius: 14px !important;
		font-size: 18px !important;
		min-height: 58px !important;
		box-sizing: border-box !important;
		margin: 0 0 14px 0 !important;
		background: #f9fafb !important;
		color: #111827 !important;
	}
	.magic-login-section input[type="email"]:focus,
	.magic-login-section input[type="text"]:focus,
	.magic-login-section .magic-login-form input[type="email"]:focus,
	.magic-login-section .magic-login-form input[type="text"]:focus {
		border-color: var(--ref-brand-600, #2563eb) !important;
		outline: none !important;
		background: #ffffff !important;
		box-shadow: 0 0 0 3px color-mix(in srgb, var(--ref-brand-600, #2563eb) 15%, transparent) !important;
	}
	/* Submit button */
	.magic-login-section input[type="submit"],
	.magic-login-section button[type="submit"],
	.magic-login-section button,
	.magic-login-section .magic-login-form input[type="submit"],
	.magic-login-section .magic-login-form button {
		display: block !important;
		width: 100% !important;
		padding: 18px !important;
		border: none !important;
		border-radius: 14px !important;
		font-size: 18px !important;
		font-weight: 700 !important;
		min-height: 58px !important;
		cursor: pointer !important;
		text-align: center !important;
		background: var(--ref-brand-600, #2563eb) !important;
		color: #ffffff !important;
		margin: 4px 0 0 0 !important;
		box-sizing: border-box !important;
	}
	.magic-login-section input[type="submit"]:hover,
	.magic-login-section button[type="submit"]:hover,
	.magic-login-section .magic-login-form input[type="submit"]:hover,
	.magic-login-section .magic-login-form button:hover {
		background: var(--ref-brand-900, #1d4ed8) !important;
	}
	/* Plugin form wrapper containment */
	.magic-login-section form,
	.magic-login-section .magic-login-form {
		width: 100% !important;
		max-width: 100% !important;
		margin: 0 !important;
		padding: 0 !important;
		overflow: hidden !important;
	}
	/* No left or right border from the sign-in plugin's own styles */
	.magic-login-section *,
	.magic-login-section .magic-login-form * {
		border-left-style: none !important;
		border-right-style: none !important;
	}
	/* Re-apply borders only on inputs and buttons */
	.magic-login-section input[type="email"],
	.magic-login-section input[type="text"],
	.magic-login-section .magic-login-form input[type="email"],
	.magic-login-section .magic-login-form input[type="text"] {
		border-style: solid !important;
	}

	/* ---- PWA bridge: "Check your email" polling state ---- */
	.zdz-bridge-polling {
		display: none;
		text-align: center;
		padding: 8px 0;
	}
	.zdz-bridge-polling.active {
		display: block;
	}
	.zdz-bridge-polling .polling-icon {
		width: 48px; height: 48px; margin: 0 auto 16px;
		color: var(--ref-brand-600, #2563eb);
	}
	.zdz-bridge-polling h3 {
		font-size: 18px; font-weight: 600; color: #111827; margin: 0 0 8px;
	}
	.zdz-bridge-polling p {
		font-size: 14px !important; color: #6b7280 !important; margin: 0 0 4px !important;
		line-height: 1.5 !important;
	}
	.zdz-bridge-spinner {
		display: inline-block; width: 20px; height: 20px; margin-top: 12px;
		border: 2.5px solid #E5E7EB; border-top-color: var(--ref-brand-600, #2563eb);
		border-radius: 50%; animation: zdz-spin 0.8s linear infinite;
	}
	@keyframes zdz-spin { to { transform: rotate(360deg); } }
	.zdz-bridge-status {
		font-size: 12px !important; color: #9ca3af !important; margin-top: 8px !important;
	}

	/* ---- Footer ---- */
	.login-version {
		margin-top: 20px;
		font-size: 11px;
		color: #9ca3af;
	}
	.login-fallback {
		color: #6b7280;
		font-size: 14px;
		margin: 0;
	}

	/* ---- Mobile polish ---- */
	@media (max-width: 420px) {
		.zdz-login-takeover {
			padding: 16px 12px;
		}
		.login-card {
			padding: 28px 20px 24px;
			border-radius: 16px;
		}
	}

	/* ---- Login code entry ---- */
	.zdz-code-toggle {
		display: block;
		width: 100%;
		text-align: center;
		margin-top: 16px;
		font-size: 13px;
		color: #6b7280;
		cursor: pointer;
		background: none;
		border: none;
		padding: 8px;
		font-family: inherit;
	}
	.zdz-code-toggle:hover {
		color: var(--ref-brand-600, #2563eb);
		text-decoration: underline;
	}
	/* "Already have a code?": quiet, beneath the email box. Hidden once the code box is shown. */
	.zdz-have-code-link {
		display: block;
		width: 100%;
		text-align: center;
		margin-top: 14px;
		font-size: 14px;
		color: #6b7280;
		cursor: pointer;
		background: none;
		border: none;
		padding: 8px;
		font-family: inherit;
	}
	.zdz-have-code-link:hover {
		color: var(--ref-brand-600, #2563eb);
		text-decoration: underline;
	}
	.zdz-have-code-block.active {
		display: block !important;
	}
	.zdz-code-entry {
		display: none;
		text-align: center;
		padding: 4px 0;
	}
	.zdz-code-entry.active {
		display: block;
	}
	.zdz-code-entry-label {
		font-size: 17px;
		font-weight: 600;
		color: #374151;
		margin-bottom: 14px;
	}
	.zdz-code-input {
		display: block;
		width: 100%;
		padding: 18px;
		border: 2px solid #d1d5db;
		border-radius: 14px;
		font-size: 32px;
		font-weight: 800;
		letter-spacing: 8px;
		text-align: center;
		min-height: 64px;
		box-sizing: border-box;
		margin: 0 0 14px;
		background: #f9fafb;
		color: #111827;
		font-family: 'SF Mono', ui-monospace, monospace;
	}
	.zdz-code-input:focus {
		border-color: var(--ref-brand-600, #2563eb);
		outline: none;
		background: #fff;
		box-shadow: 0 0 0 3px color-mix(in srgb, var(--ref-brand-600, #2563eb) 15%, transparent);
	}
	.zdz-code-submit {
		display: block;
		width: 100%;
		padding: 18px;
		border: none;
		border-radius: 14px;
		font-size: 18px;
		font-weight: 700;
		min-height: 58px;
		cursor: pointer;
		text-align: center;
		background: var(--ref-brand-600, #6366F1);
		color: #fff;
		font-family: inherit;
	}
	.zdz-code-submit:hover { background: var(--ref-brand-900, #1d4ed8); }
	.zdz-code-submit:disabled { background: #93c5fd; cursor: not-allowed; }
	.zdz-code-error {
		font-size: 13px;
		color: #dc2626;
		margin-top: 8px;
		display: none;
	}
	.zdz-code-back {
		display: inline-block;
		margin-top: 12px;
		font-size: 13px;
		color: #6b7280;
		cursor: pointer;
		background: none;
		border: none;
		padding: 4px 8px;
		font-family: inherit;
	}
	.zdz-code-back:hover { color: var(--ref-brand-600, #2563eb); text-decoration: underline; }
</style>

<div class="zdz-login-takeover">
	<div class="login-card">
		<div class="login-logo">
			<?php if ( $login_logo_url ) : ?>
				<img src="<?php echo esc_url( $login_logo_url ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>">
			<?php else : ?>
				<!-- Shield Check Icon (fallback when no logo uploaded) -->
				<svg class="logo-mark" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
					<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
				</svg>
				<h1><?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ) ); ?></h1>
				<p><?php echo esc_html( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::get( 'identity.tagline', get_bloginfo( 'description' ) ) : get_bloginfo( 'description' ) ); ?></p>
			<?php endif; ?>
		</div>

		<?php
		$zdz_link_login = function_exists( 'magic_login' ) || shortcode_exists( 'magic_login_form' );   // the plugin that signs in by a link in an email: optional, the code below needs nothing
		$zdz_pw_login   = class_exists( 'ZDZ_Password_Signin' ) && ZDZ_Password_Signin::on();
		?>

		<!-- The email-link form, hidden until "Use email login instead" is pressed: the
		     code below is the way in this page offers first. The shortcode is rendered
		     either way, because "Send me a code" fills its email from it. -->
		<div id="zdz-login-form-wrap" style="display:none;">
		<?php if ( $zdz_link_login ) : ?>
			<div class="magic-login-section">
				<?php echo do_shortcode( '[magic_login_form redirect_to="' . esc_url( $bridge_redirect ) . '"]' ); ?>
			</div>
		<?php else : ?>
			<p class="login-fallback"><?php esc_html_e( 'Login is currently unavailable. Please contact your administrator.', 'zorderz' ); ?></p>
		<?php endif; ?>
		</div>

		<!-- The way back to the code from the email-link form; hidden while the code is shown. -->
		<button type="button" class="zdz-code-toggle" id="zdz-code-toggle" style="display:none;">Have a login code? Or send one instead →</button>

		<!-- Sign-in by code, shown first (`active`), in the order a person does it: ask for a
		     code by email, then enter it. One input on screen at a time: the box for the code
		     stays closed behind "Already have a code?" until it is wanted. -->
		<div class="zdz-code-entry active" id="zdz-code-entry">

			<!-- Step 1: enter your email, and an email with a code is sent. -->
			<div id="zdz-otp-section" style="text-align:center;">
				<div class="zdz-code-entry-label">Enter your email to get a login code</div>
				<input type="email" class="zdz-otp-email" id="zdz-otp-email" placeholder="Enter your email"
					autocomplete="email" autocapitalize="none" inputmode="email"
					style="display:block;width:100%;padding:16px 18px;border:2px solid #d1d5db;border-radius:14px;font-size:18px;min-height:58px;box-sizing:border-box;margin:0 0 10px;background:#f9fafb;color:#111827;">
				<button type="button" class="zdz-otp-send" id="zdz-otp-send"
					style="display:block;width:100%;padding:18px;border:none;border-radius:14px;font-size:18px;font-weight:700;min-height:58px;cursor:pointer;text-align:center;background:var(--ref-brand-600, #6366F1);color:#fff;font-family:inherit;">
					Send me a code
				</button>
				<div class="zdz-otp-error" id="zdz-otp-error" style="font-size:14px;color:#dc2626;margin-top:8px;display:none;"></div>
			</div>

			<!-- Opens the box for the code below; hidden while that box is open. -->
			<button type="button" class="zdz-have-code-link" id="zdz-have-code-link">Already have a code?</button>

			<!-- The way in when the sign-in email can't arrive: a backup address, or a one-time code a person
			     gives. Its help stays closed until asked for, so the screen still opens with one input. -->
			<button type="button" class="zdz-have-code-link" id="zdz-no-mail-link" style="margin-top:2px;"><?php esc_html_e( 'Email not arriving?', 'zorderz' ); ?></button>
			<div id="zdz-no-mail-help" style="display:none;text-align:left;font-size:14px;line-height:1.5;color:#374151;background:#f3f4f6;border-radius:12px;padding:12px 14px;margin-top:8px;">
				<strong><?php esc_html_e( 'If your work email is down:', 'zorderz' ); ?></strong>
				<ol style="margin:6px 0 0 18px;padding:0;">
					<?php if ( $zdz_pw_login ) : ?>
					<li><?php echo wp_kses( __( 'Use your <strong>password</strong>, if you set one. The button is below.', 'zorderz' ), array( 'strong' => array() ) ); ?></li>
					<?php endif; ?>
					<li><?php echo wp_kses( __( 'Type your <strong>backup address</strong> in the box above and press Send me a code, if one has been set up for you.', 'zorderz' ), array( 'strong' => array() ) ); ?></li>
					<?php if ( ! class_exists( 'ZDZ_Home_Start' ) || ! ZDZ_Home_Start::only_one() ) : // with nobody else here, nobody can give one ?>
					<li><?php echo wp_kses( class_exists( 'ZDZ_Home_Start' ) && ZDZ_Home_Start::alone() ? __( 'Or ask whoever set this up for you for a <strong>one-time sign-in code</strong> (8 digits), and enter it below with your email.', 'zorderz' ) : __( 'Or ask the person who looks after sign-in for your team for a <strong>one-time sign-in code</strong> (8 digits), and enter it below with your email.', 'zorderz' ), array( 'strong' => array() ) ); ?></li>
					<?php endif; ?>
				</ol>
			</div>

			<!-- Step 2 — enter the code. Collapsed by default so only ONE
			     input shows on load; revealed by the links above or by sending a code. -->
			<div class="zdz-have-code-block" id="zdz-have-code-block" style="display:none;margin-top:18px;padding-top:18px;border-top:1px solid #e5e7eb;">
				<div class="zdz-code-entry-label" id="zdz-have-code-label" style="font-size:18px;font-weight:600;margin-bottom:12px;"><?php esc_html_e( 'Enter your code', 'zorderz' ); ?></div>
				<!-- A code is claimed with the email it is for. When the email is already known (typed above, or
				     remembered for this tab) it is one line of text; otherwise it is a box. -->
				<div id="zdz-code-for" style="display:none;font-size:14px;color:#6b7280;margin-bottom:10px;word-break:break-all;"><?php esc_html_e( 'Code for', 'zorderz' ); ?> <strong id="zdz-code-for-email"></strong>
					<button type="button" id="zdz-code-for-change" style="background:none;border:none;padding:4px 6px;font-size:14px;color:var(--ref-brand-600, #2563eb);cursor:pointer;font-family:inherit;"><?php esc_html_e( 'change', 'zorderz' ); ?></button></div>
				<input type="email" id="zdz-code-email" placeholder="<?php esc_attr_e( 'Your email', 'zorderz' ); ?>" autocomplete="email" autocapitalize="none" inputmode="email"
					style="display:none;width:100%;padding:14px 16px;border:2px solid #d1d5db;border-radius:14px;font-size:17px;min-height:52px;box-sizing:border-box;margin:0 0 10px;background:#f9fafb;color:#111827;">
				<!-- Six digits (an emailed code) or eight (a code a person gave), shown in two groups: nine characters. -->
				<input type="text" class="zdz-code-input" id="zdz-code-input"
					inputmode="numeric" pattern="[0-9 ]*" maxlength="9"
					placeholder="<?php esc_attr_e( 'Code', 'zorderz' ); ?>" autocomplete="one-time-code">
				<button type="button" class="zdz-code-submit" id="zdz-code-submit" disabled>Log In</button>
				<div class="zdz-code-error" id="zdz-code-error"></div>
			</div>

			<?php if ( $zdz_link_login ) : ?>
			<!-- Secondary escape hatch: reveal the email/link login form. Only where a plugin brings that form. -->
			<button type="button" class="zdz-code-back" id="zdz-code-back">Use email login instead</button>
			<?php endif; ?>
			<?php if ( $zdz_pw_login ) : ?>
			<button type="button" class="zdz-have-code-link" id="zdz-pw-link" style="margin-top:2px;"><?php esc_html_e( 'Use a password', 'zorderz' ); ?></button>
			<?php endif; ?>
		</div>

		<?php if ( $zdz_pw_login ) : ?>
		<!-- The second way in (ZDZ_Password_Signin): in place of the code, never beside it, so one thing is asked at a time. -->
		<form id="zdz-pw-form" style="display:none;text-align:center;" novalidate>
			<div class="zdz-code-entry-label"><?php esc_html_e( 'Sign in with your password', 'zorderz' ); ?></div>
			<input type="email" id="zdz-pw-email" name="email" autocomplete="username" autocapitalize="none" inputmode="email" placeholder="<?php esc_attr_e( 'Your email', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Your email', 'zorderz' ); ?>"
				style="display:block;width:100%;padding:16px 18px;border:2px solid #d1d5db;border-radius:14px;font-size:18px;min-height:58px;box-sizing:border-box;margin:0 0 10px;background:#f9fafb;color:#111827;">
			<input type="password" id="zdz-pw" name="password" autocomplete="current-password" autocapitalize="none" autocorrect="off" spellcheck="false" placeholder="<?php esc_attr_e( 'Password', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Password', 'zorderz' ); ?>"
				style="display:block;width:100%;padding:16px 18px;border:2px solid #d1d5db;border-radius:14px;font-size:18px;min-height:58px;box-sizing:border-box;margin:0 0 6px;background:#f9fafb;color:#111827;">
			<label style="display:flex;align-items:center;gap:8px;min-height:44px;font-size:15px;color:#374151;"><input type="checkbox" id="zdz-pw-show" style="width:20px;height:20px;"> <?php esc_html_e( 'Show the password', 'zorderz' ); ?></label>
			<button type="submit" class="zdz-code-submit" id="zdz-pw-go"><?php esc_html_e( 'Sign in', 'zorderz' ); ?></button>
			<div class="zdz-code-error" id="zdz-pw-error" role="alert"></div>
			<button type="button" class="zdz-have-code-link" id="zdz-pw-back"><?php esc_html_e( 'Get a code by email instead', 'zorderz' ); ?></button>
		</form>
		<script>
		(function () {
			var form = document.getElementById('zdz-pw-form'), entry = document.getElementById('zdz-code-entry'), link = document.getElementById('zdz-pw-link');
			var mail = document.getElementById('zdz-pw-email'), pw = document.getElementById('zdz-pw'), go = document.getElementById('zdz-pw-go'), err = document.getElementById('zdz-pw-error');
			if (!form || !entry || !link) { return; }
			var label = go.textContent;
			function say(words) { err.textContent = words || ''; err.style.display = words ? 'block' : 'none'; }
			link.addEventListener('click', function () {
				var typed = document.getElementById('zdz-otp-email');
				if (!mail.value && typed) { mail.value = typed.value.trim(); }
				entry.style.display = 'none';
				form.style.display = 'block';
				(mail.value ? pw : mail).focus();
			});
			document.getElementById('zdz-pw-back').addEventListener('click', function () { form.style.display = 'none'; entry.style.display = ''; pw.value = ''; say(''); });
			document.getElementById('zdz-pw-show').addEventListener('change', function () { pw.type = this.checked ? 'text' : 'password'; });
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				if (go.disabled) { return; }
				say('');
				go.disabled = true;
				go.textContent = <?php echo wp_json_encode( __( 'Signing in…', 'zorderz' ) ); ?>;
				var wrong = function (words) { go.disabled = false; go.textContent = label; say(words); };
				fetch(<?php echo wp_json_encode( esc_url_raw( rest_url( ZDZ_REST_NS . '/password/sign-in' ) ) ); ?>, {
					method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify({ email: mail.value.trim(), password: pw.value })
				}).then(function (r) { return r.json(); }).then(function (d) {
					if (d && d.success) { window.location.href = d.redirect; return; }
					wrong((d && d.message) || <?php echo wp_json_encode( __( 'That did not work. Try again.', 'zorderz' ) ); ?>);
				}).catch(function () { wrong(<?php echo wp_json_encode( __( 'No connection. Check your signal and try again.', 'zorderz' ) ); ?>); });
			});
		})();
		</script>
		<?php endif; ?>

		<!-- Polling state (shown only after the email/link form is used in PWA) -->
		<div id="zdz-bridge-polling" class="zdz-bridge-polling">
			<div class="polling-icon">
				<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
					<path stroke-linecap="round" stroke-linejoin="round" d="M21.75 6.75v10.5a2.25 2.25 0 01-2.25 2.25h-15a2.25 2.25 0 01-2.25-2.25V6.75m19.5 0A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25m19.5 0v.243a2.25 2.25 0 01-1.07 1.916l-7.5 4.615a2.25 2.25 0 01-2.36 0L3.32 8.91a2.25 2.25 0 01-1.07-1.916V6.75"/>
				</svg>
			</div>
			<h3>Check your email</h3>
			<p>We sent a 6-digit login code to your email.<br>Enter it above and you'll be logged in here.</p>
			<div class="zdz-bridge-spinner"></div>
			<div class="zdz-bridge-status" id="zdz-bridge-status">Waiting for your code…</div>
		</div>

		<div class="login-version">
			<?php echo esc_html( 'Zorderz v' . ( wp_get_theme()->get( 'Version' ) ?: ( defined( 'ZDZ_THEME_VER_FLOOR' ) ? ZDZ_THEME_VER_FLOOR : '' ) ) ); ?>
		</div>
	</div>
</div>

<script>
/**
 * PWA Magic Login Bridge — Client-side polling.
 *
 * When running in standalone PWA mode on iOS, this script:
 * 1. Generates a request_id (UUID) and injects it into the form's redirect_to
 * 2. Calls /zorderz/v1/magic-link-init with the request_id + email
 * 3. After form submission, shows a polling UI
 * 4. Polls /zorderz/v1/magic-link-status every 2.5s for the bridge token
 * 5. On token received, calls /zorderz/v1/magic-link-claim to set auth cookie
 * 6. Reloads the page → user is now authenticated in the PWA
 *
 * Also checks CacheStorage on load for a bridge token written by Safari.
 */
(function() {
	'use strict';

	var isStandalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
		|| (window.navigator && window.navigator.standalone === true);

	var apiBase = <?php echo wp_json_encode( esc_url_raw( rest_url( ZDZ_REST_NS . '/' ) ) ); ?>;

	// ── A code is claimed with the email it is for ──
	// The email typed to ask for a code is remembered for this tab only (sessionStorage: a shared device does not
	// keep it), so coming back from the mail app to a reloaded page does not ask for it twice.
	var zdzLoginText = <?php
		echo wp_json_encode( array(
			'checkEmail' => __( 'Check your email, then enter the code', 'zorderz' ),
			'needEmail'  => __( 'Enter your email with the code.', 'zorderz' ),
			'sendCode'   => __( 'Send me a code', 'zorderz' ),
		) );
	?>;
	function zdzLooksLikeEmail(v) { return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v || ''); }
	// Kept for 15 minutes at most, and dropped on sign-in or "Use email login instead", so the next person at a shared
	// device is not shown the last one's address.
	function zdzRememberEmail(v) { try { if (zdzLooksLikeEmail(v)) window.sessionStorage.setItem('zdz_login_email', JSON.stringify({ e: v, t: Date.now() })); } catch (e) {} }
	function zdzForgetEmail() { try { window.sessionStorage.removeItem('zdz_login_email'); } catch (e) {} }
	function zdzRememberedEmail() {
		try {
			var kept = JSON.parse(window.sessionStorage.getItem('zdz_login_email') || 'null');
			if (kept && typeof kept.e === 'string' && Date.now() - kept.t < 15 * 60 * 1000) return kept.e;
			zdzForgetEmail();
		} catch (e) {}
		return '';
	}
	function zdzKnownEmail() {
		var el = document.getElementById('zdz-otp-email');
		var v  = el ? el.value.trim() : '';
		if (zdzLooksLikeEmail(v)) return v;
		v = zdzRememberedEmail();
		return zdzLooksLikeEmail(v) ? v : '';
	}
	// Show the email beside the code box: a line of text when it is known, a box when it is not (or after "change").
	function zdzRefreshCodeEmail(forceBox) {
		var line = document.getElementById('zdz-code-for');
		var name = document.getElementById('zdz-code-for-email');
		var box  = document.getElementById('zdz-code-email');
		if (!line || !name || !box) return;
		var known = zdzKnownEmail();
		if (forceBox) box.setAttribute('data-open', '1');
		if (known && box.getAttribute('data-open') !== '1') {
			name.textContent = known;
			line.style.display = '';
			box.style.display = 'none';
		} else {
			line.style.display = 'none';
			box.style.display = 'block';
			if (!box.value && known) box.value = known;
		}
	}
	// The email a claim sends: the box when it is showing, else the known one.
	function zdzEmailForClaim() {
		var box = document.getElementById('zdz-code-email');
		if (box && box.style.display !== 'none') return box.value.trim();
		return zdzKnownEmail();
	}

	// ── Unified login flow ──
	// The email of the Magic Login form carries the code too (a wp_mail filter adds it), so once that
	// form is sent the page opens the box for the code. "Send me a code" asks for a code alone.
	function initOTPMode() {
		var otpSection = document.getElementById('zdz-otp-section');
		var codeToggle = document.getElementById('zdz-code-toggle');
		var otpEmail   = document.getElementById('zdz-otp-email');
		var otpSend    = document.getElementById('zdz-otp-send');
		var otpError   = document.getElementById('zdz-otp-error');

		if (!otpSend) return;

		// Pre-fill the OTP email from the main magic login form
		function syncEmail() {
			var mainInput = document.querySelector('.magic-login-section input[type="email"], .magic-login-section input[name="log"]');
			if (mainInput && mainInput.value && otpEmail) {
				otpEmail.value = mainInput.value;
			}
		}

		// Once the email-link form is sent, show the box for the code (the email holds both)
		var magicForms = document.querySelectorAll('.magic-login-section form, .magic-login-form');
		magicForms.forEach(function(form) {
			form.addEventListener('submit', function() {
				syncEmail();
				zdzRememberEmail(otpEmail ? otpEmail.value.trim() : '');   // the claim sends it with the code
				setTimeout(function() {
					var entry     = document.getElementById('zdz-code-entry');
					var formWrap  = document.getElementById('zdz-login-form-wrap');
					var toggle    = document.getElementById('zdz-code-toggle');
					var codeInput = document.getElementById('zdz-code-input');
					var haveBlock = document.getElementById('zdz-have-code-block');
					var haveLink  = document.getElementById('zdz-have-code-link');
					var haveLabel = document.getElementById('zdz-have-code-label');

					if (entry && formWrap) {
						formWrap.style.display = 'none';
						if (toggle) toggle.style.display = 'none';
						entry.classList.add('active');
						// A code is on the way: hide the request form and open the box for it.
						if (otpSection) otpSection.style.display = 'none';
						if (haveLink) haveLink.style.display = 'none';
						if (haveBlock) { haveBlock.style.display = 'block'; haveBlock.classList.add('active'); }
						if (haveLabel) haveLabel.textContent = zdzLoginText.checkEmail;
						zdzRefreshCodeEmail();
						if (codeInput) codeInput.focus();
					}
				}, 1200);
			});
		});

		// Sync email when toggle is clicked too
		if (codeToggle) {
			codeToggle.addEventListener('click', syncEmail);
		}

		// "Send me a code"
		otpSend.addEventListener('click', function() {
			var email = otpEmail ? otpEmail.value.trim() : '';
			if (!email) {
				if (otpEmail) otpEmail.focus();
				return;
			}

			otpSend.disabled = true;
			otpSend.textContent = 'Sending code…';
			if (otpError) otpError.style.display = 'none';

			fetch(apiBase + 'magic-link-send-code', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify({ email: email })
			})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data && data.success) {
					otpSection.style.display = 'none';
					var entry = document.getElementById('zdz-code-entry');
					if (entry) entry.classList.add('active');
					// A code is on the way: open the box for it and say to check the email.
					var haveLink  = document.getElementById('zdz-have-code-link');
					var haveBlock = document.getElementById('zdz-have-code-block');
					var haveLabel = document.getElementById('zdz-have-code-label');
					if (haveLink) haveLink.style.display = 'none';
					if (haveBlock) { haveBlock.style.display = 'block'; haveBlock.classList.add('active'); }
					if (haveLabel) { haveLabel.textContent = zdzLoginText.checkEmail; }
					zdzRememberEmail(email);   // the claim sends it with the code
					zdzRefreshCodeEmail();
					var codeInput = document.getElementById('zdz-code-input');
					if (codeInput) codeInput.focus();
				} else {
					var msg = (data && data.message) ? data.message : 'Could not send code. Please try again.';
					if (otpError) { otpError.textContent = msg; otpError.style.display = 'block'; }
					otpSend.textContent = 'Send me a code';
					otpSend.disabled = false;
				}
			})
			.catch(function() {
				if (otpError) { otpError.textContent = 'Connection error. Please try again.'; otpError.style.display = 'block'; }
				otpSend.textContent = 'Send me a code';
				otpSend.disabled = false;
			});
		});

		if (otpEmail) {
			otpEmail.addEventListener('keydown', function(e) {
				if (e.key === 'Enter') { e.preventDefault(); otpSend.click(); }
			});
		}
	}

	// ── CacheStorage bridge check (runs on every load) ──────────────
	// If Safari wrote a bridge token to CacheStorage, try to claim it.
	function checkCacheStorageBridge() {
		if (!('caches' in window)) return;
		try {
			caches.open('zdz-bridge-v1').then(function(cache) {
				return cache.match('/_zdz-bridge-token');
			}).then(function(response) {
				if (!response) return;
				return response.json();
			}).then(function(data) {
				if (!data || !data.bridge_token) return;
				// Clean up the cache entry
				caches.open('zdz-bridge-v1').then(function(cache) {
					cache.delete('/_zdz-bridge-token');
				});
				// Attempt to claim
				claimBridgeToken(data.bridge_token);
			}).catch(function() {});
		} catch(e) {}
	}

	// Run CacheStorage check immediately
	checkCacheStorageBridge();

	// ── UUID v4 generator ──────────────────────────────────────────
	function uuid4() {
		if (window.crypto && window.crypto.randomUUID) {
			return window.crypto.randomUUID();
		}
		return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function(c) {
			var r = (Math.random() * 16) | 0;
			var v = c === 'x' ? r : (r & 0x3) | 0x8;
			return v.toString(16);
		});
	}

	// ── Claim a bridge token ───────────────────────────────────────
	function claimBridgeToken(token) {
		fetch(apiBase + 'magic-link-claim', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			credentials: 'same-origin',
			body: JSON.stringify({ bridge_token: token })
		})
		.then(function(r) { return r.json(); })
		.then(function(data) {
			if (data && data.success) {
				var statusEl = document.getElementById('zdz-bridge-status');
				if (statusEl) statusEl.textContent = 'Logging you in…';
				setTimeout(function() {
					window.location.href = data.redirect || <?php echo wp_json_encode( home_url( '/' ) ); ?>;
				}, 300);
			}
		})
		.catch(function() {});
	}

	// ── Login code entry (works in both standalone and browser) ──
	function initCodeEntry() {
		var toggle    = document.getElementById('zdz-code-toggle');
		var entry     = document.getElementById('zdz-code-entry');
		var formWrap  = document.getElementById('zdz-login-form-wrap');
		var codeInput = document.getElementById('zdz-code-input');
		var submitBtn = document.getElementById('zdz-code-submit');
		var errorEl   = document.getElementById('zdz-code-error');
		var backBtn   = document.getElementById('zdz-code-back');
		var haveLink  = document.getElementById('zdz-have-code-link');
		var haveBlock = document.getElementById('zdz-have-code-block');

		if (!toggle || !entry || !codeInput || !submitBtn) return;

		// "Already have a code?" opens the box for the code.
		if (haveLink && haveBlock) {
			haveLink.addEventListener('click', function() {
				haveBlock.style.display = 'block';
				haveBlock.classList.add('active');
				haveLink.style.display = 'none';
				zdzRefreshCodeEmail();
				codeInput.focus();
			});
		}

		// "Email not arriving?" says what to do and opens the code box.
		var noMailLink = document.getElementById('zdz-no-mail-link');
		var noMailHelp = document.getElementById('zdz-no-mail-help');
		if (noMailLink && noMailHelp && haveBlock) {
			noMailLink.addEventListener('click', function() {
				noMailHelp.style.display = 'block';
				noMailLink.style.display = 'none';
				haveBlock.style.display = 'block';
				haveBlock.classList.add('active');
				if (haveLink) haveLink.style.display = 'none';
				// After "Send me a code" the request box is hidden: bring it back, so a backup address can be typed.
				var otpSection = document.getElementById('zdz-otp-section');
				var otpSend    = document.getElementById('zdz-otp-send');
				if (otpSection) otpSection.style.display = '';
				if (otpSend) { otpSend.disabled = false; otpSend.textContent = zdzLoginText.sendCode; }
				zdzRefreshCodeEmail();
			});
		}
		var codeForChange = document.getElementById('zdz-code-for-change');
		if (codeForChange) {
			codeForChange.addEventListener('click', function() {
				zdzRefreshCodeEmail(true);
				var box = document.getElementById('zdz-code-email');
				if (box) box.focus();
			});
		}

		// Toggle: show code entry, hide email form
		toggle.addEventListener('click', function() {
			formWrap.style.display = 'none';
			toggle.style.display = 'none';
			entry.classList.add('active');
			codeInput.focus();
		});

		// "Use email login instead": show the email-link form in place of the code.
		if (backBtn) {
			backBtn.addEventListener('click', function() {
				entry.classList.remove('active');
				if (formWrap) formWrap.style.display = '';
				// Offer the way back to code entry.
				if (toggle) toggle.style.display = '';
				errorEl.style.display = 'none';
				codeInput.value = '';
				submitBtn.disabled = true;
				// Close the box for the code, so coming back starts with one input again.
				if (haveBlock) { haveBlock.style.display = 'none'; haveBlock.classList.remove('active'); }
				if (haveLink) haveLink.style.display = '';
				// ... and put the help away and forget the email, so the next person at this device starts clean.
				if (noMailHelp) noMailHelp.style.display = 'none';
				if (noMailLink) noMailLink.style.display = '';
				zdzForgetEmail();
				var emailBox = document.getElementById('zdz-code-email');
				if (emailBox) { emailBox.value = ''; emailBox.removeAttribute('data-open'); }
			});
		}

		// Format the code as it is typed or pasted. Six digits (an emailed code) read "123 456"; eight digits (a code
		// a person gave) read "1234 5678". Everything but digits is dropped.
		function zdzShowCode(text, pasted) {
			text = String(text || '');
			// Pasted text may carry more than the code ("... 123 456. It expires in 5 minutes"): take the first group
			// that reads as a code, eight digits before six.
			var grp = pasted ? (text.match(/(?:^|\D)(\d{4})[ -]?(\d{4})(?!\d)/) || text.match(/(?:^|\D)(\d{3})[ -]?(\d{3})(?!\d)/)) : null;
			var raw = grp ? grp[1] + grp[2] : text.replace(/\D/g, '').substring(0, 8);
			var cut = raw.length > 6 ? 4 : 3;
			codeInput.value = raw.length > cut ? raw.substring(0, cut) + ' ' + raw.substring(cut) : raw;
			submitBtn.disabled = !(raw.length === 6 || raw.length === 8);
		}
		codeInput.addEventListener('input', function() {
			zdzShowCode(this.value);
			errorEl.style.display = 'none';
		});

		// Paste handler: clean up pasted codes
		codeInput.addEventListener('paste', function(e) {
			e.preventDefault();
			zdzShowCode((e.clipboardData || window.clipboardData).getData('text'), true);
		});

		// Submit: call the code-claim endpoint
		submitBtn.addEventListener('click', function() {
			var raw = codeInput.value.replace(/\D/g, '');
			if (raw.length !== 6 && raw.length !== 8) return;

			// The email goes with the code. No email: ask for it, send nothing.
			var claimEmail = zdzEmailForClaim();
			if (!zdzLooksLikeEmail(claimEmail)) {
				zdzRefreshCodeEmail(true);
				errorEl.textContent = zdzLoginText.needEmail;
				errorEl.style.display = 'block';
				var emailBox = document.getElementById('zdz-code-email');
				if (emailBox) emailBox.focus();
				return;
			}
			zdzRememberEmail(claimEmail);

			submitBtn.disabled = true;
			submitBtn.textContent = 'Verifying…';
			errorEl.style.display = 'none';

			fetch(apiBase + 'magic-link-code-claim', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json' },
				credentials: 'same-origin',
				body: JSON.stringify({ code: raw, email: claimEmail })
			})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data && data.success) {
					zdzForgetEmail();   // not left for the next person at this device
					submitBtn.textContent = 'Success!';
					setTimeout(function() {
						window.location.href = data.redirect || <?php echo wp_json_encode( home_url( '/' ) ); ?>;
					}, 300);
				} else {
					var msg = (data && data.message) ? data.message : 'Invalid or expired code. Try again.';
					errorEl.textContent = msg;
					errorEl.style.display = 'block';
					submitBtn.textContent = 'Log In';
					submitBtn.disabled = false;
					codeInput.value = '';
					codeInput.focus();
				}
			})
			.catch(function() {
				errorEl.textContent = 'Something went wrong. Please try again.';
				errorEl.style.display = 'block';
				submitBtn.textContent = 'Log In';
				submitBtn.disabled = false;
			});
		});

		// Enter key submits the code
		codeInput.addEventListener('keydown', function(e) {
			if (e.key === 'Enter' && !submitBtn.disabled) {
				e.preventDefault();
				submitBtn.click();
			}
		});
	}

	// ── Suppress iOS/Safari password autofill on the Magic Login email field ──
	// The email field is rendered by the [magic_login_form] shortcode (a 3rd-party
	// plugin), so we can't set attributes on it in markup — we adjust the rendered
	// element here instead. WordPress login fields use name="log", the canonical
	// "username" signal that makes Safari aggressively offer saved-password / Strong
	// Password autofill. We can't rename it (the form submits on name="log"), but we
	// CAN de-signal it: set a benign autocomplete, mark it not-a-password, and add
	// the common password-manager ignore hints.
	//
	// NOTE: iOS Safari deliberately resists suppressing password autofill on
	// login-looking fields (Apple ignores autocomplete="off" there by design), so
	// this REDUCES the prompt but is not guaranteed to eliminate it on every iOS
	// build. It does NOT touch the code field (#zdz-code-input), which intentionally
	// keeps autocomplete="one-time-code" so the OTP can still be offered.
	function suppressMagicLoginAutofill() {
		var fields = document.querySelectorAll(
			'.magic-login-section input[type="email"], .magic-login-section input[name="log"], .magic-login-section input[type="text"]'
		);
		fields.forEach(function(el) {
			// Never alter the OTP code input.
			if (el.id === 'zdz-code-input') return;
			el.setAttribute('autocomplete', 'off');
			el.setAttribute('autocorrect', 'off');
			el.setAttribute('autocapitalize', 'none');
			el.setAttribute('spellcheck', 'false');
			// Explicit "this is not a credential field" hints for password managers.
			el.setAttribute('data-1p-ignore', '');   // 1Password
			el.setAttribute('data-lpignore', 'true'); // LastPass
			el.setAttribute('data-bwignore', '');     // Bitwarden
		});
	}

	// Init code entry on DOM ready (runs for all contexts)
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() {
			suppressMagicLoginAutofill();
			initCodeEntry();
			initOTPMode();
		});
	} else {
		suppressMagicLoginAutofill();
		initCodeEntry();
		initOTPMode();
	}


	// ── Only set up polling if running as standalone PWA ───────────
	if (!isStandalone) return;

	var requestId = uuid4();
	var pollTimer = null;
	var pollCount = 0;
	var MAX_POLLS = 120; // 120 × 2.5s = 5 minutes

	// Inject request_id into the Magic Login form's redirect_to hidden field
	function injectRequestId() {
		var forms = document.querySelectorAll('.magic-login-section form, .magic-login-form');
		forms.forEach(function(form) {
			// Find existing redirect_to field or the form action
			var redirectInput = form.querySelector('input[name="redirect_to"]');
			if (redirectInput) {
				var val = redirectInput.value;
				val = val.replace('__ZDZ_REQUEST_ID__', requestId);
				redirectInput.value = val;
			}
			// Also try the action URL
			if (form.action && form.action.indexOf('__ZDZ_REQUEST_ID__') !== -1) {
				form.action = form.action.replace('__ZDZ_REQUEST_ID__', requestId);
			}
		});
	}

	// Get the email from the form
	function getEmailFromForm() {
		var input = document.querySelector('.magic-login-section input[type="email"], .magic-login-section input[name="log"]');
		return input ? input.value.trim() : '';
	}

	// Start polling
	function startPolling() {
		var pollingDiv = document.getElementById('zdz-bridge-polling');
		var formWrap = document.getElementById('zdz-login-form-wrap');
		if (pollingDiv) pollingDiv.classList.add('active');
		if (formWrap) formWrap.style.display = 'none';

		function doPoll() {
			pollCount++;
			if (pollCount > MAX_POLLS) {
				clearInterval(pollTimer);
				var statusEl = document.getElementById('zdz-bridge-status');
				if (statusEl) statusEl.textContent = 'Link expired. Please try again.';
				if (pollingDiv) pollingDiv.classList.remove('active');
				if (formWrap) formWrap.style.display = '';
				return;
			}

			fetch(apiBase + 'magic-link-status?request_id=' + encodeURIComponent(requestId), {
				credentials: 'same-origin'
			})
			.then(function(r) { return r.json(); })
			.then(function(data) {
				if (data && data.status === 'ready' && data.bridge_token) {
					clearInterval(pollTimer);
					var statusEl = document.getElementById('zdz-bridge-status');
					if (statusEl) statusEl.textContent = 'Link verified! Logging you in…';
					claimBridgeToken(data.bridge_token);
				}
			})
			.catch(function() {});
		}

		pollTimer = setInterval(doPoll, 2500);

		// Resume polling when the PWA becomes visible again.
		// iOS suspends JS timers when the app is backgrounded (user switches
		// to email to tap the link). When they come back, the intervals may
		// have been paused. This listener fires an immediate poll on return.
		document.addEventListener('visibilitychange', function() {
			if (document.visibilityState === 'visible' && pollCount <= MAX_POLLS && pollCount > 0) {
				doPoll(); // Immediate check on return
			}
		});
	}

	// Intercept Magic Login form submission
	function interceptFormSubmit() {
		var forms = document.querySelectorAll('.magic-login-section form, .magic-login-form');
		forms.forEach(function(form) {
			form.addEventListener('submit', function() {
				var email = getEmailFromForm();
				if (!email) return; // Let normal validation handle it

				// Call init endpoint
				fetch(apiBase + 'magic-link-init', {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					credentials: 'same-origin',
					body: JSON.stringify({ request_id: requestId, email: email })
				}).catch(function() {});

				// Start polling after a brief delay (let the form submit complete)
				setTimeout(startPolling, 1500);
			});
		});
	}

	// Initialize on DOM ready
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function() {
			injectRequestId();
			interceptFormSubmit();
		});
	} else {
		injectRequestId();
		interceptFormSubmit();
	}
})();
</script>

<?php get_footer(); ?>
