<?php
/**
 * Module: Zorderz - Commission
 * Description: Deterministic commission + piece-rate payroll for the Zorderz
 *   dashboard. Reads HOW people are paid from the theme's Compensation Core
 *   service (ZDZ_Compensation) and WHAT the business sells from the Item Engine
 *   (products, subtypes, aliases, costs, and the cross-app counts contract).
 *   Rates, tiers, piece rates, costs, product minimums, and plans are the
 *   business's to enter; until then nothing is paid and the screen says so.
 *   No Ai in any pay path. Consumes ZDZ_Core_FreshBooks for
 *   invoices, ZDZ_Party for the roster, ZDZ_Data_Permissions for tiered
 *   visibility, and publishes a cross-app bridge (ZCC_ZANA_Bridge) so analytics
 *   and the chat orchestrator can ask for a commission figure or a unit tally.
 * Version:     1.3.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone
 * plugin. It registers with the theme through the `zdz_register_apps` filter on
 * after_setup_theme and declines cleanly when the theme is absent.
 *
 * CORE-SERVICE BINDINGS:
 *   - Compensation : ZDZ_Compensation — commission structures, tiers, split
 *                    policies, piece rates, product minimums, ledger kinds,
 *                    pay calendar, payability gate, attribution precedence.
 *   - Item Engine  : product classification + costs via the zdz_item_* filters
 *                    (`zdz_item_classify` / `zdz_item_match` / `zdz_item_get`),
 *                    counts via the item_keyed_v2 contract. Empty catalog ⇒
 *                    nothing is matched, nothing carries a cost.
 *   - FreshBooks   : ZDZ_Core_FreshBooks for invoices.
 *   - Party        : ZDZ_Party roster; the short code is the `initials` key,
 *                    matched case-insensitively.
 *
 * SAFETY FLOOR (never weakened): commission is earned only on collected money
 * and the provider's own paid-filter is never trusted; commission and piece-rate
 * pay go only to the person the sale or job is attributed to, and an invoice with
 * nobody (or people its records disagree on) is a review item, never paid to a
 * default; an inferred rep is never payable; an unresolvable share pays zero-
 * and-flags; a locked month never changes; costs and margins are shown only to
 * the administrator tier; an Ai answer is only a proposal a person confirms; the
 * shared kiosk hard-refuses any commission figure. Nothing is silent — every
 * drop is a logged disposition.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZCC_VERSION', '1.3.0' );
define( 'ZCC_DB_VERSION', '1.7.0' );
define( 'ZCC_FILE', __FILE__ );
define( 'ZCC_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZCC_URL', plugin_dir_url( __FILE__ ) );
define( 'ZCC_NONCE', 'zcc_nonce' );
define( 'ZCC_APP_ID', 'commission-calculator' ); // matches the theme's label map + role grants — NEVER change

/**
 * The chat/orchestrator commission marker. Protocol tokens live in ONE constant,
 * referenced by the bridge + parser, never typed twice.
 */
if ( ! defined( 'ZCC_CALC_MARKER' ) ) {
	define( 'ZCC_CALC_MARKER', '[ZCC_CALC]' );
}

/** REST base — the single namespace constant; never type the literal twice. */
if ( ! defined( 'ZCC_REST_NS' ) ) {
	define( 'ZCC_REST_NS', defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1' );
}

/** Content-keyed asset version: module version + file mtime. */
function zcc_asset_ver( $rel ) {
	$abs   = ZCC_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZCC_VERSION . '.' . $mtime : ZCC_VERSION;
}

/* ==================================================================
 * ITEM ENGINE BINDING HELPERS
 *
 * Every product decision flows through these. They prefer the Item Engine
 * static API, fall back to the zdz_item_* filters, and answer "nothing" on an
 * empty catalog: this module has no list of products of its own.
 * ================================================================== */

/** Classify free text to an item id (a "kind"), or '' when unresolved/empty catalog. */
function zcc_item_classify( string $text ): string {
	if ( class_exists( 'ZDZ_Item_Engine' ) ) {
		$id = ZDZ_Item_Engine::classify( $text );
		return is_string( $id ) ? $id : '';
	}
	$id = apply_filters( 'zdz_item_classify', null, $text );
	return is_string( $id ) ? $id : '';
}

/** Match free text to a full item array, or null. */
function zcc_item_match( string $text ) {
	if ( class_exists( 'ZDZ_Item_Engine' ) ) {
		return ZDZ_Item_Engine::match( $text );
	}
	$m = apply_filters( 'zdz_item_match', null, $text, [] );
	return is_array( $m ) ? $m : null;
}

/** Fetch one item by id, or null. */
function zcc_item_get( string $item_id ) {
	if ( $item_id === '' ) {
		return null;
	}
	if ( class_exists( 'ZDZ_Item_Engine' ) ) {
		return ZDZ_Item_Engine::get( $item_id );
	}
	$i = apply_filters( 'zdz_item_get', null, $item_id );
	return is_array( $i ) ? $i : null;
}

/** Every item that is in use: id => item. */
function zcc_items(): array {
	return class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [];
}

/** The Item Engine content version, folded into classification caches. 0 when absent. */
function zcc_item_engine_version(): int {
	if ( class_exists( 'ZDZ_Item_Engine' ) ) {
		return (int) ZDZ_Item_Engine::version();
	}
	return (int) apply_filters( 'zdz_item_engine_version', 0 );
}

// ── Load the classes with no theme-interface dependency ────────────
// class-zcc-app.php implements the theme interface, so it is required later,
// inside after_setup_theme, once that interface exists.
zdz_app_file( ZCC_DIR . 'includes/class-zcc-reading.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-period.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-coverage.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-line-size.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-log.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-book.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-places.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-line-map.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-job-rules.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-goods.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-classifier.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-freshbooks.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-split.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-ledger.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-audit.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-rep-overrides.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-shared-code.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-visibility.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-attribution.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-review.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-material-cost.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-recheck.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-held.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-calc-engine.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-statement.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-month-lock.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-invoice-view.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-ai.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-installer-pay.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-pieces-check.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-self-test.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-zana-bridge.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-items-sold.php' );
ZCC_Items_Sold::init();
// The app's own copy of the invoices, off until an administrator switches it on; what checks it, and who may read it.
zdz_app_file( ZCC_DIR . 'includes/class-zcc-invoice-copy.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-copy-check.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-copy-admin.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-invoice-copy-bridge.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-paid-recent.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-errors.php' );   // where a commission may have been counted wrong, for administrators
zdz_app_file( ZCC_DIR . 'includes/class-zcc-dotplot-source.php' );   // what Dot Plot may show of commission
ZCC_Invoice_Copy::init();
ZCC_Copy_Check::init();
ZCC_Paid_Recent::init();
ZCC_Errors::init();
zdz_app_file( ZCC_DIR . 'includes/class-zcc-rest.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-sales.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-pay-rules.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-file.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-effect.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-cost-admin.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-goods-admin.php' );
zdz_app_file( ZCC_DIR . 'includes/class-zcc-admin.php' );

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest).
 * Creates the tables. Nothing is
 * scheduled: a month is locked by the person who pays it (ZCC_Month_Lock). The home
 * screen's item counts are made by one background event, asked for only when read.
 */
function zcc_activate() {
	zcc_migrate();
}

/** Bring the app's tables to ZCC_DB_VERSION. Every step may run again: it only adds what is missing. */
function zcc_migrate() {
	$from = (string) get_option( 'zcc_db_version', '' );
	foreach ( [ '1.0.0', '1.2.0', '1.3.0' ] as $step ) {   // the tables, then the ledger's old one-row-an-invoice key, then the history of the costs
		$migration = ZCC_DIR . 'db/migrate-' . $step . '.php';
		$run       = 'zcc_migrate_' . str_replace( '.', '_', $step );
		if ( file_exists( $migration ) ) {
			require_once $migration;
			if ( function_exists( $run ) ) {
				$run();
			}
		}
	}
	ZCC_Invoice_Copy::install();   // db/migrate-1.1.0.php: an empty table until the copy is switched on
	if ( false === get_option( ZCC_Invoice_Copy::SWITCH_OPTION, false ) ) {
		add_option( ZCC_Invoice_Copy::SWITCH_OPTION, 'off' );   // autoloaded, so no request looks up an option that is not there
	}
	if ( '' !== $from && version_compare( $from, '1.2.0', '<' ) ) {
		ZCC_Reading::keep_work_again();   // a site that runs already keeps its counts; a new one starts without
	}
	if ( '' !== $from && version_compare( $from, '1.5.0', '<' ) ) {
		did_action( 'init' ) ? ZCC_Rep_Overrides::name_people() : add_action( 'init', [ 'ZCC_Rep_Overrides', 'name_people' ], 30 );   // who has which code is the theme's to say, and it comes later
	}
	update_option( 'zcc_db_version', ZCC_DB_VERSION, false );
}

/** Deactivation — clear scheduled events (data is preserved; tables are NOT dropped). */
function zcc_deactivate() {
	if ( class_exists( 'ZCC_Ledger' ) ) {
		ZCC_Ledger::unschedule_cron();
	}
	if ( class_exists( 'ZCC_Items_Sold' ) ) {
		ZCC_Items_Sold::unschedule();
	}
	ZCC_Invoice_Copy::on_deactivate();
	ZCC_Errors::on_deactivate();
}

// ── Self-heal schema + boot components ─────────────────────────────
add_action( 'plugins_loaded', function () {
	// Self-heal on any file-overwrite / fresh copy that skipped activation.
	if ( get_option( 'zcc_db_version' ) !== ZCC_DB_VERSION ) {
		zcc_migrate();
	}
}, 6 );

add_action( 'init', function () {
	if ( class_exists( 'ZCC_Admin' ) ) {
		ZCC_Admin::init();
	}
	ZCC_Shared_Code::init();
} );

// Months are locked by the person who pays them, never on a timer. A site that had 1.x may still
// have that version's monthly lock event scheduled: it is cleared here, and nothing listens to it.
add_action( 'admin_init', function () {
	if ( function_exists( 'wp_next_scheduled' ) && wp_next_scheduled( 'zcc_monthly_finalize' ) && class_exists( 'ZCC_Ledger' ) ) {
		ZCC_Ledger::unschedule_cron();
	}
} );

add_filter( 'zdz_identity_pack_consumers', [ 'ZCC_Reading', 'register_pack' ] );
add_filter( 'zdz_identity_pack_consumers', [ 'ZCC_Cost_File', 'register_pack' ] );
add_filter( 'zdz_identity_pack_consumers', [ 'ZCC_Goods_Admin', 'register_pack' ] );

// Recorded attribution from Territories (a confirmed decision for the invoice's estimate).
add_filter( 'zcc_attribution_people', [ 'ZCC_Attribution', 'territories_people' ], 10, 3 );
add_filter( 'zcc_attribution_people', [ 'ZCC_Attribution', 'estimate_people' ], 20, 3 );

add_action( 'rest_api_init', function () {
	if ( class_exists( 'ZCC_REST' ) ) {
		ZCC_REST::register_routes();
	}
} );

// ── Orchestrator capability registration (chat verbs) ──────────────
add_action( 'plugins_loaded', function () {
	add_filter( 'zdz_register_capabilities', function ( $caps ) {
		if ( class_exists( 'ZCC_ZANA_Bridge' ) ) {
			$caps['commission.calc'] = [
				'callable'   => [ 'ZCC_ZANA_Bridge', 'commission_calc_for_zana' ],
				'descriptor' => ZCC_ZANA_Bridge::get_capability_descriptor(),
			];
			$caps['commission.units'] = [
				'callable'   => [ 'ZCC_ZANA_Bridge', 'unit_counts_for_zana' ],
				'descriptor' => ZCC_ZANA_Bridge::get_units_capability_descriptor(),
			];
		}
		return $caps;
	} );

	// The chat engine learns this module's marker token from one map.
	add_filter( 'zdz_chat_markers', function ( $markers ) {
		if ( ! is_array( $markers ) ) {
			$markers = [];
		}
		$markers['commission.calc'] = [ 'token' => ZCC_CALC_MARKER, 'deprecated' => [] ];
		return $markers;
	} );
}, 20 );

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action( 'after_setup_theme', function () {
	if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) && ! interface_exists( '\Zorderz\App_Interface' ) ) {
		return; // no theme, or one without these interfaces
	}
	zdz_app_file( ZCC_DIR . 'includes/class-zcc-app.php' );
	add_filter( 'zdz_register_apps', function ( $apps ) {
		if ( class_exists( 'ZCC_App' ) ) {
			$apps[ ZCC_APP_ID ] = new ZCC_App();
		}
		return $apps;
	} );
}, 20 );

// ── Front-end assets ────────────────────────────────────────────────
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() || ! is_front_page() ) {
		return;
	}
	wp_enqueue_style( 'zcc-widget', ZCC_URL . 'assets/css/widget.css', [ 'zdz-app-css' ], zcc_asset_ver( 'assets/css/widget.css' ) );
	wp_enqueue_script( 'zcc-widget', ZCC_URL . 'assets/js/widget.js', [ 'zdz-app-js', 'zdz-kit-js' ], zcc_asset_ver( 'assets/js/widget.js' ), true );
	wp_localize_script( 'zcc-widget', 'zccCfg', [
		'restUrl' => esc_url_raw( rest_url( ZCC_REST_NS . '/commission/' ) ),
		'nonce'   => wp_create_nonce( 'wp_rest' ),
		'appId'   => ZCC_APP_ID,
	] );
	if ( ZCC_Visibility::may_see_sales( get_current_user_id() ) ) {
		wp_enqueue_script( 'zcc-sales', ZCC_URL . 'assets/js/sales.js', [ 'zcc-widget' ], zcc_asset_ver( 'assets/js/sales.js' ), true );
		wp_localize_script( 'zcc-sales', 'zccSales', [ 'postcode' => class_exists( 'ZDZ_Postcode' ) && ZDZ_Postcode::used() ? (string) ZDZ_Business_Profile::postcode_label() : '' ] );
	}
	zdz_app_file( ZCC_DIR . 'includes/class-zcc-script-words.php' );
	ZCC_Script_Words::send( 'zcc-widget' );
}, 20 );

