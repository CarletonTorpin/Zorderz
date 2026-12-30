<?php
/**
 * Plugin Name: Zorderz Apps
 * Plugin URI:  https://zorderz.org
 * Description: The Zorderz app bundle - 32 apps (Camera, Media, Sketch Pad, Messaging, Notes, Quick-ID, Game, Invoices, Knowledge, Scheduler, Jobs, Surveys, Stock, Leads, Prep, Receipts, Estimates, Agreements, Commission, Chat, Dot Plot, Email, Mailbox Identity, Charts, Ai Workspace, Doorhangers, Route Planner, Hours, Security Monitor, Team Roles, Territories, Lessons). Requires the Zorderz theme, which provides the dashboard, roles, permissions, shared media store, Item Engine and Core services these apps register into.
 * Version:     2.2.1
 * Author:      Zorderz
 * Author URI:  https://zorderz.com
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires at least: 6.5
 * Requires PHP: 8.0
 * Update URI:  https://zorderz.org/
 *
 * ── What this is ──────────────────────────────────────────────────────
 * The apps ship as one plugin rather than many, so an install is two
 * artifacts: the theme (the platform) and this bundle (the apps). Each app
 * still lives in its own directory under apps/ and keeps its own version,
 * constants and assets — bundling changes packaging, not architecture.
 *
 * Versioning: the theme and this bundle share one number. The apps' own version
 * constants are internal and drive each app's table steps; they are not the
 * release number.
 *
 * Each app registers itself with the theme through the `zdz_register_apps`
 * filter on `after_setup_theme`. An app whose dependencies are missing
 * declines to register rather than failing, so a partial install degrades
 * to fewer tiles instead of a broken dashboard.
 *
 * ── Load order ────────────────────────────────────────────────────────
 * The theme must load first: it defines ZDZ_User_Media, ZDZ_User_Roles,
 * ZDZ_Plugin_API and the `zorderz/v1` REST namespace. WordPress loads
 * plugins before themes, which is why every app defers its real work to
 * `after_setup_theme` or later. Do not move that work to plugins_loaded.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Bundle release version — the single number the theme and this bundle share in
 * lockstep, read from this file's own "Version:" header. The in-place-upgrade
 * gate on `init` (below) re-runs every app's activation when it differs from the
 * stored `zdz_apps_version` option, so a second copy of the number that somebody
 * forgot to raise would skip that without a word. The literal is only a fallback
 * for the rare boot where get_file_data() is not yet available.
 */
if ( ! defined( 'ZDZ_APPS_VERSION' ) ) {
	$zdz_apps_ver = '2.2.1';
	if ( function_exists( 'get_file_data' ) ) {
		$zdz_apps_hdr = get_file_data( __FILE__, array( 'Version' => 'Version' ) );
		if ( ! empty( $zdz_apps_hdr['Version'] ) ) {
			$zdz_apps_ver = $zdz_apps_hdr['Version'];
		}
		unset( $zdz_apps_hdr );
	}
	define( 'ZDZ_APPS_VERSION', $zdz_apps_ver );
	unset( $zdz_apps_ver );
}
define( 'ZDZ_APPS_FILE', __FILE__ );
define( 'ZDZ_APPS_DIR', plugin_dir_path( __FILE__ ) );
require_once ZDZ_APPS_DIR . 'php-jit.php'; // before any other file: PHP's JIT is off for Zorderz where the server runs it in the mode that gives wrong answers
require_once ZDZ_APPS_DIR . 'team-files.php'; // how every app stores a file the team made: private, under a random name
require_once ZDZ_APPS_DIR . 'table-collation.php'; // a new table can be compared with the ones that are there
require_once ZDZ_APPS_DIR . 'named-locks.php'; // a site on SQLite has the locks that MySQL has
require_once ZDZ_APPS_DIR . 'class-zdz-doc-number.php'; // what an invoice's number can look like
require_once ZDZ_APPS_DIR . 'asset-times.php'; // a changed script or style has a new address
require_once ZDZ_APPS_DIR . 'boot-reads.php'; // what every request reads, read once
require_once ZDZ_APPS_DIR . 'theme-match.php'; // the theme beside these apps is of the same release
require_once ZDZ_APPS_DIR . 'update-once.php'; // after an update, one request does the work
if ( zdz_apps_wait_for_theme() ) {
	return;   // the theme is another one, or too old for them: they start with the first request beside the right one, which also brings their tables up to date
}
ZDZ_Boot_Reads::together();
ZDZ_Update_Once::begin( get_option( 'zdz_apps_version' ), ZDZ_APPS_VERSION );

/**
 * Where debug capture writes. Never a fixed, guessable path under wp-content: the file
 * holds runtime diagnostics, so it goes in a directory named from the site's own salt,
 * with deny-all rules for Apache and an index guard. (nginx ignores .htaccess; the random
 * directory name is what protects it there.)
 */
function zdz_apps_debug_log_path(): string {
	$content = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
	$seed    = ( defined( 'AUTH_SALT' ) ? AUTH_SALT : '' ) . ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . 'zdz-debug-log';
	$dir     = $content . '/zorderz-logs-' . substr( hash( 'sha256', $seed ), 0, 24 );
	if ( ! is_dir( $dir ) ) {
		@mkdir( $dir, 0750, true );
	}
	if ( is_dir( $dir ) ) {
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			@file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}
	return $dir . '/zorderz-debug.log';
}

/**
 * Optional runtime capture of PHP error_log() output to a readable file.
 *
 * Many managed hosts send PHP's error_log to syslog and keep no
 * wp-content/debug.log, so what the platform writes with error_log() cannot be
 * read as a file. When an administrator turns this on (the zdz_debug_capture
 * option, through the diagnostics endpoint), error_log() writes to a file the
 * debug-log reader finds. Off by default. Applied as early as possible, so it
 * catches the whole request.
 */
if ( function_exists( 'get_option' ) && get_option( 'zdz_debug_capture' ) ) {
	@ini_set( 'log_errors', '1' );
	@ini_set( 'error_log', zdz_apps_debug_log_path() );
}

/**
 * The bundled apps, in load order.
 *
 * `activate` names a function to call on plugin activation, if the app has
 * first-run work (table creation, seeding, cron scheduling). Apps that
 * self-heal on load leave it null.
 */
function zdz_apps_manifest() {
	return [
		'camera' => [
			'label'      => 'Camera',
			'file'       => 'apps/camera/app.php',
			'activate'   => null,
			'deactivate' => 'zcam_deactivate',
		],
		'media' => [
			'label'      => 'Media',
			'file'       => 'apps/media/app.php',
			'activate'   => null,
			'deactivate' => 'zml_deactivate',
		],
		'sketch' => [
			'label'      => 'Sketch Pad',
			'file'       => 'apps/sketch/app.php',
			'activate'   => null,
			'deactivate' => null,
		],
		'messaging' => [
			'label'      => 'Messaging',
			'file'       => 'apps/messaging/app.php',
			'activate'   => 'zim_activate',
			'deactivate' => 'zim_deactivate',
		],
		'notes' => [
			'label'      => 'Notes',
			'file'       => 'apps/notes/app.php',
			'activate'   => 'znote_activate',
			'deactivate' => 'znote_deactivate',
		],
		'quickid' => [
			'label'      => 'Quick-ID',
			'file'       => 'apps/quickid/app.php',
			'activate'   => null,
			'deactivate' => null,
		],
		'game' => [
			'label'      => 'Game',
			'file'       => 'apps/game/app.php',
			'activate'   => 'zg_activate',
			'deactivate' => null,
		],
		'invoice' => [
			'label'      => 'Invoices',
			'file'       => 'apps/invoice/app.php',
			'activate'   => 'zic_activate',
			'deactivate' => 'zic_deactivate',
		],
		'knowledge' => [
			'label'      => 'Knowledge',
			'file'       => 'apps/knowledge/app.php',
			'activate'   => 'zkv_activate',
			'deactivate' => 'zkv_deactivate',
		],
		'scheduler' => [
			'label'      => 'Scheduler',
			'file'       => 'apps/scheduler/app.php',
			'activate'   => 'zsch_activate',
			'deactivate' => 'zsch_deactivate',
		],
		'jobs' => [
			'label'      => 'Jobs',
			'file'       => 'apps/jobs/app.php',
			'activate'   => 'zjob_activate',
			'deactivate' => 'zjob_deactivate',
		],
		'surveys' => [
			'label'      => 'Surveys',
			'file'       => 'apps/surveys/app.php',
			'activate'   => 'zsv_activate',
			'deactivate' => 'zsv_deactivate',
		],
		'stock' => [
			'label'      => 'Stock',
			'file'       => 'apps/stock/app.php',
			'activate'   => 'zstock_activate',
			'deactivate' => 'zstock_deactivate',
		],
		'leads' => [
			'label'      => 'Leads',
			'file'       => 'apps/leads/app.php',
			'activate'   => 'zl_activate',
			'deactivate' => null,
		],
		'prep' => [
			'label'      => 'Prep',
			'file'       => 'apps/prep/app.php',
			'activate'   => 'zprep_activate',
			'deactivate' => 'zprep_deactivate',
		],
		'receipts' => [
			'label'      => 'Receipts',
			'file'       => 'apps/receipts/app.php',
			'activate'   => 'zrcpt_activate',
			'deactivate' => 'zrcpt_deactivate',
		],
		'estimate' => [
			'label'      => 'Estimates',
			'file'       => 'apps/estimate/app.php',
			'activate'   => 'zest_activate',
			'deactivate' => 'zest_deactivate',
		],
		'agreements' => [
			'label'      => 'Agreements',
			'file'       => 'apps/agreements/app.php',
			'activate'   => 'zagr_activate',
			'deactivate' => 'zagr_deactivate',
		],
		'commission' => [
			'label'      => 'Commission',
			'file'       => 'apps/commission/app.php',
			'activate'   => 'zcc_activate',
			'deactivate' => 'zcc_deactivate',
		],
		'analytics' => [
			'label'      => 'Chat',
			'file'       => 'apps/analytics/app.php',
			'activate'   => 'zana_activate',
			'deactivate' => 'zana_deactivate',
		],
		'dotplot' => [
			'label'      => 'Dot Plot',
			'file'       => 'apps/dotplot/app.php',
			'activate'   => 'zdp_activate',
			'deactivate' => 'zdp_deactivate',
		],
		'inbox' => [
			'label'      => 'Email',
			'file'       => 'apps/inbox/app.php',
			'activate'   => 'zib_activate',
			'deactivate' => 'zib_deactivate',
		],
		'mailbox-identity' => [
			'label'      => 'Mailbox Identity',
			'file'       => 'apps/mailbox-identity/app.php',
			'activate'   => null,
			'deactivate' => null,
		],
		'charts' => [
			'label'      => 'Charts',
			'file'       => 'apps/charts/app.php',
			'activate'   => 'zch_activate',
			'deactivate' => 'zch_deactivate',
		],
		'ai-workspace' => [
			'label'      => 'Ai Workspace',
			'file'       => 'apps/ai-workspace/app.php',
			'activate'   => 'zaw_activate',
			'deactivate' => 'zaw_deactivate',
		],
		'doorhangers' => [
			'label'      => 'Doorhangers',
			'file'       => 'apps/doorhangers/app.php',
			'activate'   => 'zdh_activate',
			'deactivate' => null,
		],
		'route-planner' => [
			'label'      => 'Route Planner',
			'file'       => 'apps/route-planner/app.php',
			'activate'   => 'zrp_activate',
			'deactivate' => 'zrp_deactivate',
		],
		'hours' => [
			'label'      => 'Hours',
			'file'       => 'apps/hours/app.php',
			'activate'   => 'zhr_activate',
			'deactivate' => 'zhr_deactivate',
		],
		'security-monitor' => [
			'label'      => 'Security Monitor',
			'file'       => 'apps/security-monitor/app.php',
			'activate'   => 'zsm_activate',
			'deactivate' => 'zsm_deactivate',
		],
		'team-roles' => [
			'label'      => 'Team Roles',
			'file'       => 'apps/team-roles/app.php',
			'activate'   => 'zro_activate',
			'deactivate' => 'zro_deactivate',
		],
		'territories' => [
			'label'      => 'Territories',
			'file'       => 'apps/territories/app.php',
			'activate'   => 'zter_activate',
			'deactivate' => 'zter_deactivate',
		],
		'lessons' => [
			'label'      => 'Lessons',
			'file'       => 'apps/lessons/app.php',
			'activate'   => null,
			'deactivate' => null,
		],
	];
}

/**
 * Load the apps.
 *
 * Wrapped per app: a fatal in one module must not take down the others or
 * the dashboard. A failure is logged and surfaced as an admin notice rather
 * than a white screen, because a stranger's first install is exactly where
 * that matters.
 */
foreach ( zdz_apps_manifest() as $slug => $app ) {
	$path = ZDZ_APPS_DIR . $app['file'];
	if ( ! file_exists( $path ) ) {
		continue;
	}
	try {
		require_once $path;
	} catch ( \Throwable $e ) {
		error_log( sprintf( '[Zorderz Apps] %s failed to load: %s', $slug, $e->getMessage() ) );
		add_action(
			'admin_notices',
			function () use ( $app, $e ) {
				printf(
					'<div class="notice notice-error"><p><strong>Zorderz:</strong> the %s app could not load. %s</p></div>',
					esc_html( $app['label'] ),
					esc_html( $e->getMessage() )
				);
			}
		);
	}
}

/**
 * Company Data (Tools -> Zorderz Data): what each app says of its own records, in apps/<app>/company-data.php. Asked for
 * only when a file is made or read back, and whether or not the app itself could start: its records are there either way.
 */
add_filter(
	'zdz_export_app_data',
	function ( $areas ) {
		$areas = is_array( $areas ) ? $areas : array();
		foreach ( zdz_apps_manifest() as $slug => $app ) {
			$file = ZDZ_APPS_DIR . 'apps/' . $slug . '/company-data.php';
			$said = is_readable( $file ) ? include $file : null;
			if ( is_array( $said ) ) {
				$areas[ $slug ] = $said + array( 'label' => $app['label'] );
			}
		}
		return $areas;
	}
);

/**
 * Zorderz -> Turned off as it ships (ZDZ_Turned_Off, the theme): what of each app waits for a switch or a value, in
 * apps/<app>/turned-off.php. Asked for only when that page is opened; an app that did not start is not on it.
 */
add_filter(
	'zdz_turned_off',
	function ( $groups ) {
		$groups = is_array( $groups ) ? $groups : array();
		foreach ( zdz_apps_manifest() as $slug => $app ) {
			$file = ZDZ_APPS_DIR . 'apps/' . $slug . '/turned-off.php';
			$rows = is_readable( $file ) ? include $file : null;
			if ( is_array( $rows ) ) {
				$groups[ $slug ] = array( 'label' => $app['label'], 'rows' => $rows );
			}
		}
		return $groups;
	}
);

/**
 * Activation — run every bundled app's first-run work.
 *
 * The sub-modules call register_activation_hook( __FILE__, … ) themselves,
 * but WordPress only fires that for a plugin's own main file, so those never
 * run once bundled. Delegating here is what keeps them working.
 */
register_activation_hook(
	__FILE__,
	function () {
		foreach ( zdz_apps_manifest() as $slug => $app ) {
			if ( $app['activate'] && function_exists( $app['activate'] ) ) {
				try {
					call_user_func( $app['activate'] );
				} catch ( \Throwable $e ) {
					error_log( sprintf( '[Zorderz Apps] %s activation failed: %s', $slug, $e->getMessage() ) );
				}
			}
		}
		update_option( 'zdz_apps_version', ZDZ_APPS_VERSION, false );
		flush_rewrite_rules();
	}
);

register_deactivation_hook(
	__FILE__,
	function () {
		foreach ( zdz_apps_manifest() as $slug => $app ) {
			if ( $app['deactivate'] && function_exists( $app['deactivate'] ) ) {
				try {
					call_user_func( $app['deactivate'] );
				} catch ( \Throwable $e ) {
					error_log( sprintf( '[Zorderz Apps] %s deactivation failed: %s', $slug, $e->getMessage() ) );
				}
			}
		}
	}
);

/**
 * Version bump — re-run activation work when the bundle is updated in place
 * (uploading a new zip over an existing install does not fire activation).
 *
 * It runs late on init, like the activation hook above runs after WordPress has
 * loaded: the apps' activation work registers post types, adds rewrite rules and
 * flushes them, and before init WordPress has no rewrite object yet (an
 * add_rewrite_rule() fails and a flush does nothing) and may not load
 * translations. Late on init, every app's own registrations are in place, so the
 * one flush at the end writes complete rules.
 */
add_action(
	'init',
	function () {
		if ( get_option( 'zdz_apps_version' ) === ZDZ_APPS_VERSION ) {
			ZDZ_Update_Once::end();
			return;
		}
		foreach ( zdz_apps_manifest() as $slug => $app ) {
			if ( $app['activate'] && function_exists( $app['activate'] ) ) {
				try {
					call_user_func( $app['activate'] );
				} catch ( \Throwable $e ) {
					error_log( sprintf( '[Zorderz Apps] %s upgrade failed: %s', $slug, $e->getMessage() ) );
				}
			}
		}
		update_option( 'zdz_apps_version', ZDZ_APPS_VERSION, false );
		flush_rewrite_rules();
		ZDZ_Update_Once::end();
		// A site that had 1.x with debug capture on has a log anybody can open: wp-content/zorderz-debug.log.
		$open_log = ( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content' ) . '/zorderz-debug.log';
		if ( is_file( $open_log ) ) {
			@unlink( $open_log );
		}
	},
	99
);

/**
 * Admin diagnostics — read the site's debug / PHP error log.
 *
 * A read-only, manage_options-gated REST endpoint that returns the tail of
 * the site's log so functional issues (502s, failed model calls, indexing) can be
 * diagnosed from the actual runtime, not guessed. It probes the usual locations
 * (wp-content/debug.log, PHP's ini error_log, and any *.log beside wp-content) and
 * returns the newest readable one plus a list of everything it checked.
 *
 *   GET {ZDZ_REST_NS}/diagnostics/debug-log?bytes=200000   (X-WP-Nonce: wp_rest)
 */
add_action(
	'rest_api_init',
	function () {
		$ns = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
		register_rest_route(
			$ns,
			'/diagnostics/debug-log',
			array(
				'methods'             => 'GET',
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'callback'            => 'zdz_apps_read_debug_log',
			)
		);
	}
);

function zdz_apps_read_debug_log( $request ) {
	// Toggle runtime capture (see the note at the top of this file).
	$cap = $request->get_param( 'capture' );
	if ( 'on' === $cap ) {
		update_option( 'zdz_debug_capture', '1', false );
		@ini_set( 'log_errors', '1' );
		@ini_set( 'error_log', zdz_apps_debug_log_path() );
		error_log( '[zorderz] debug capture enabled at ' . gmdate( 'c' ) );
	} elseif ( 'off' === $cap ) {
		update_option( 'zdz_debug_capture', '', false );
	}

	$bytes = (int) $request->get_param( 'bytes' );
	if ( $bytes <= 0 ) {
		$bytes = 200000;
	}
	$bytes = max( 1024, min( 2000000, $bytes ) );

	$content_dir = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ( ABSPATH . 'wp-content' );
	$cands = array(
		$content_dir . '/debug.log',
		zdz_apps_debug_log_path(),
		(string) ini_get( 'error_log' ),
		ABSPATH . 'error_log',
		dirname( ABSPATH ) . '/logs/php_errorlog',
		dirname( $content_dir ) . '/logs/php_errorlog',
	);
	foreach ( array( $content_dir, dirname( $content_dir ), untrailingslashit( ABSPATH ) ) as $d ) {
		foreach ( (array) @glob( rtrim( (string) $d, '/' ) . '/*.log' ) as $g ) {
			$cands[] = $g;
		}
	}
	$cands = array_values( array_unique( array_filter( $cands ) ) );

	$checked    = array();
	$best       = '';
	$best_score = -1;
	foreach ( $cands as $p ) {
		$readable = @is_file( $p ) && @is_readable( $p );
		$sz       = $readable ? (int) @filesize( $p ) : 0;
		$mt       = $readable ? (int) @filemtime( $p ) : 0;
		$checked[] = array(
			'path'     => $p,
			'readable' => (bool) $readable,
			'size'     => $sz,
			'mtime'    => $mt ? gmdate( 'Y-m-d H:i:s', $mt ) : '',
		);
		if ( $readable ) {
			$score = ( basename( $p ) === 'debug.log' ? 10000000000 : 0 ) + $mt;
			if ( $score > $best_score ) {
				$best_score = $score;
				$best       = $p;
			}
		}
	}

	$tail = '';
	$size = 0;
	if ( '' !== $best ) {
		$size = (int) @filesize( $best );
		$fh   = @fopen( $best, 'rb' );
		if ( $fh ) {
			if ( $size > $bytes ) {
				@fseek( $fh, -$bytes, SEEK_END );
			}
			$tail = (string) stream_get_contents( $fh );
			@fclose( $fh );
		}
	}

	return array(
		'path'           => $best,
		'size'           => $size,
		'returned_bytes' => strlen( $tail ),
		'candidates'     => $checked,
		'wp_debug'       => defined( 'WP_DEBUG' ) ? (bool) WP_DEBUG : false,
		'wp_debug_log'   => defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : false,
		'ini_error_log'  => (string) ini_get( 'error_log' ),
		'capture'        => (bool) get_option( 'zdz_debug_capture' ),
		'tail'           => $tail,
	);
}
