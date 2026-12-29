<?php
/**
 * Module: Zorderz - Stock (Inventory)
 * Description: OPTIONAL (beta) inventory app for the Zorderz dashboard. Tracks raw-material
 *   and parts stock against an immutable ledger (event sourcing). Supplier orders arrive as
 *   Incoming — typed in, from an uploaded invoice, or from supplier order mail — and stock goes
 *   up only when a person taps Received. Can take what paid jobs used off the stock, by each
 *   catalog item's Bill of Materials (its Item Engine `consumes[]`). Low stock, counts, a usage
 *   forecast and an ask-bar lookup (quantities only). What is stocked comes from the catalog,
 *   and who supplies it from the supplier list on the settings page.
 * Version:     1.5.0-beta
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin.
 * It registers with the theme through the `zdz_register_apps` filter on after_setup_theme
 * and declines cleanly when the theme is absent.
 *
 * ── WHERE THINGS COME FROM ───────────────────────────────────────────
 *   - The catalog is the Item Engine's: what a business stocks, its SKUs, unit nouns, when to
 *     order and how much, and what each item is made of (`consumes[]`). Stock keeps none of it.
 *     With an empty catalog every list is empty and nothing breaks; the Item Engine's sample
 *     catalog is loaded only when an administrator asks for it.
 *   - Billed jobs come from the billing system, or from another source on the
 *     `zstock_consumption_invoices` filter (ZSTOCK_Sweep).
 *   - A supplier's invoice is read by the site's Ai (ZDZ_LLM_Road). The keys of the Ai and of
 *     billing are the site's own, under Zorderz → Credentials.
 *   - Every request asks ZDZ_Plugin_API::user_can_access_app(). The plain `zdz_access_app`
 *     capability is not enough: every role has it, the shared device's too.
 *   - Costs, order totals, and the value of the stock go to the owner and administrators only, unless
 *     the business opens them (ZSTOCK_Access).
 *
 * PREFIX:  zstock_  ·  CLASSES: ZSTOCK_* (module-local, not theme services)
 * TABLES:  wp_zstock_ledger, wp_zstock_stock, wp_zstock_supplier_orders,
 *          wp_zstock_order_items, wp_zstock_sync_log
 * APP ID:  stock   ·  THEME: registers via `zdz_register_apps` on after_setup_theme.
 *
 * Kill switch: define('ZSTOCK_DISABLE', true) in wp-config.php to load nothing.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// Kill switch (optional/beta module). Returning leaves the rest of the bundle untouched.
if ( defined( 'ZSTOCK_DISABLE' ) && ZSTOCK_DISABLE ) {
	return;
}

// ── Constants ──────────────────────────────────────────────────────
define( 'ZSTOCK_VERSION', '1.5.0-beta' );
define( 'ZSTOCK_DB_VERSION', '1.5.0' );
define( 'ZSTOCK_FILE', __FILE__ );
define( 'ZSTOCK_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZSTOCK_URL', plugin_dir_url( __FILE__ ) );
define( 'ZSTOCK_APP_ID', 'stock' );
define( 'ZSTOCK_NONCE', 'zstock_nonce' );

// ── Small helpers ──────────────────────────────────────────────────
if ( ! function_exists( 'zstock_log' ) ) {
	/** Log a disposition (nothing is silent). Verbose only under WP_DEBUG. */
	function zstock_log( $msg ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( '[ZStock] ' . ( is_string( $msg ) ? $msg : print_r( $msg, true ) ) );
		}
	}
}

if ( ! function_exists( 'zstock_safe' ) ) {
	/** Wrap a callable so a throw is logged rather than fatal (beta safety). */
	function zstock_safe( $callable ) {
		return function () use ( $callable ) {
			try {
				return call_user_func_array( $callable, func_get_args() );
			} catch ( \Throwable $e ) {
				zstock_log( 'safe-catch: ' . $e->getMessage() );
				return null;
			}
		};
	}
}

/**
 * Content-keyed asset version: module version + file mtime, so a byte change to a CSS/JS asset
 * busts caches even within one version.
 */
function zstock_asset_ver( $rel ) {
	$mtime = @filemtime( ZSTOCK_DIR . ltrim( (string) $rel, '/' ) );
	return $mtime ? ZSTOCK_VERSION . '.' . $mtime : ZSTOCK_VERSION;
}

/**
 * The Ai model to use: the platform's model registry (its `chat` slot). No model name is written here; '' means none is
 * configured, and the callers then say the Ai is not set up.
 */
function zstock_default_model() {
	return class_exists( 'ZDZ_Model_Registry' ) && is_callable( array( 'ZDZ_Model_Registry', 'model_for' ) ) ? (string) ZDZ_Model_Registry::model_for( 'chat' ) : '';
}

/**
 * What the Ai is told about whose invoice it reads, from the Business Profile; "the business" while
 * the profile is empty.
 *
 * @return string e.g. "Acme Co, a field-service business" or "the business"
 */
function zstock_business_descriptor() {
	if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
		return 'the business';
	}
	$name     = trim( (string) ZDZ_Business_Profile::name() );
	$industry = trim( (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) );
	if ( '' === $name ) {
		return '' !== $industry ? 'a ' . $industry . ' business' : 'the business';
	}
	return '' !== $industry ? $name . ', a ' . $industry . ' business' : $name;
}

// ── Load module classes (wrapped; a fatal in one must not take the bundle down) ──
$zstock_includes = array(
	'includes/class-zstock-db.php',
	'includes/class-zstock-catalog.php',
	'includes/class-zstock-orders.php',
	'includes/class-zstock-access.php',
	'includes/class-zstock-suppliers.php',
	'includes/class-zstock-lookup.php',
	'includes/class-zstock-engine.php',
	'includes/class-zstock-sweep.php',
	'includes/class-zstock-own.php',
	'includes/class-zstock-admin.php',
	'includes/class-zstock-dashboard.php',
);
foreach ( $zstock_includes as $zstock_rel ) {
	$zstock_path = ZSTOCK_DIR . $zstock_rel;
	try {
		if ( file_exists( $zstock_path ) ) {
			zdz_app_file( $zstock_path );
		}
	} catch ( \Throwable $e ) {
		zstock_log( 'require failed: ' . $zstock_rel . ' :: ' . $e->getMessage() );
	}
}

/* ═══════════════════════════════════════════════════════════════════════════
 * ACTIVATION / DEACTIVATION (exposed to the bundle manifest)
 * ═══════════════════════════════════════════════════════════════════════════
 * zorderz-apps.php calls these by name. They make the tables and put nothing in them.
 */
function zstock_activate() {
	if ( class_exists( 'ZSTOCK_DB' ) ) {
		ZSTOCK_DB::install();
	}
	zstock_reschedule_sync();
	update_option( 'zstock_db_version', ZSTOCK_DB_VERSION, false );
}

function zstock_deactivate() {
	wp_clear_scheduled_hook( 'zstock_consumption_sweep' );
}

/** (Re)schedule the auto consumption sweep to match the admin's interval setting. */
function zstock_reschedule_sync() {
	wp_clear_scheduled_hook( 'zstock_consumption_sweep' );
	if ( ! get_option( 'zstock_auto_sync', '' ) ) {
		return;
	}
	$interval = (string) get_option( 'zstock_sync_interval', 'daily' );
	if ( ! in_array( $interval, array( 'hourly', 'twicedaily', 'daily' ), true ) ) {
		$interval = 'daily';
	}
	wp_schedule_event( time() + 900, $interval, 'zstock_consumption_sweep' );
}

// ── Self-heal the schema on any file-overwrite / fresh copy that skipped activation ──
add_action(
	'plugins_loaded',
	function () {
		if ( class_exists( 'ZSTOCK_DB' ) ) {
			ZSTOCK_DB::maybe_upgrade();
		}
	},
	5
);

/** In an Identity Pack: rules.yml, who sees costs; parties.yml, the suppliers. */
add_filter( 'zdz_identity_pack_consumers', array( 'ZSTOCK_Access', 'register_pack' ) );

// ── Boot the AJAX + admin surfaces ──
add_action(
	'plugins_loaded',
	zstock_safe(
		function () {
			if ( class_exists( 'ZSTOCK_Dashboard' ) ) {
				ZSTOCK_Dashboard::init();
			}
			if ( class_exists( 'ZSTOCK_Admin' ) ) {
				ZSTOCK_Admin::init();
			}
			if ( class_exists( 'ZSTOCK_Own' ) && class_exists( 'ZSTOCK_Sweep' ) ) {
				ZSTOCK_Own::init(); // which invoices this site changed itself, for the next read of billed jobs
			}
			if ( class_exists( 'ZSTOCK_Suppliers' ) ) {
				ZSTOCK_Suppliers::register(); // the supplier list for the Email app, and supplier mail -> Incoming
			}
			if ( class_exists( 'ZSTOCK_Lookup' ) ) {
				ZSTOCK_Lookup::register(); // stock.lookup for the ask bar (quantities only)
			}
		}
	),
	20
);

// The switch is on but nothing is planned (it was ticked for the first time, or the site was moved): plan it.
add_action(
	'init',
	zstock_safe(
		function () {
			if ( get_option( 'zstock_auto_sync', '' ) && ! wp_next_scheduled( 'zstock_consumption_sweep' ) ) {
				zstock_reschedule_sync();
			}
		}
	)
);

// ── Auto consumption sweep (billed jobs → stock deductions) ──
add_action(
	'zstock_consumption_sweep',
	zstock_safe(
		function () {
			if ( class_exists( 'ZSTOCK_Engine' ) ) {
				ZSTOCK_Engine::run_consumption_sweep();
			}
		}
	)
);

/* ═══════════════════════════════════════════════════════════════════════════
 * THEME INTEGRATION — DASHBOARD APP TILE
 * ═══════════════════════════════════════════════════════════════════════════
 * The theme's interfaces are not defined until after_setup_theme (WordPress loads plugins before
 * themes). Deps missing → the app declines to register rather than failing.
 */
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\\Zorderz\\Widget_App_Interface' ) ) {
			return;
		}
		zdz_app_file( ZSTOCK_DIR . 'includes/class-zstock-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( is_array( $apps ) && class_exists( 'ZSTOCK_App' ) ) {
					$apps[ ZSTOCK_APP_ID ] = new ZSTOCK_App();
				}
				return $apps;
			}
		);
	},
	20
);
