<?php
/**
 * Module: Zorderz - Estimates
 * Description: Ai-assisted estimates: dictate, photograph or type one; the app reads it,
 *   prices it from the catalog, and drafts an estimate in the billing system and a lead in
 *   the CRM. What the Ai is told is put together for each call from the Business Profile,
 *   the Item Engine's catalog and prices, the roster and the business's own rules. How the
 *   business writes its paperwork (its own first and last lines, rounding, reference codes) is applied to the finished estimate by ZDZ_Doc_Conventions.
 * Version:     1.35.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin.
 * It registers with the theme through the `zdz_register_apps` filter on
 * after_setup_theme and declines cleanly when the theme is absent.
 *
 * CORE-SERVICE BINDINGS (the static class when it is loaded, else its filters; with an
 * empty catalog or roster nothing is matched and nobody is named):
 *   - Item Engine       : the catalog, other words for its items, sizes, and prices:
 *                         `zdz_item_classify`, `zdz_item_match`, `zdz_item_get`,
 *                         `zdz_item_kinds`, `zdz_pricing_resolve` (ZEST_Catalog).
 *   - Doc Conventions   : ZDZ_Doc_Conventions applied on OUTPUT (location line, provenance
 *                         line, closing line, rounding, reference grammar, casing).
 *   - Party             : selectable people + short codes (key `initials`, case-insensitive)
 *                         via ZDZ_Party. Per-user notation profile is party meta.
 *   - Connections       : billing (ZDZ_Core_FreshBooks + ZDZ_Token_Service), CRM
 *                         (ZDZ_Core_Nutshell), Ai (ZDZ_Core_Poe): the theme owns the
 *                         credentials and addresses; this app stores no secret.
 *   - Ai model roles    : a call asks for a ROLE (parse, fallback), answered by
 *                         `zdz_ai_model_role`; the platform's Ai router (ZDZ_Core_LLM) where
 *                         it is set up (ZEST_Router_Client), the chat gateway otherwise.
 *   - Price book        : ZDZ_Price_Book prices its families' lines, offers two choices as two
 *                         options, and grants one-use entitlements (ZEST_Price_Book_Lines).
 *   - Agreements        : ZAGR_API (guarded): the payment schedule, Approve's agreement and the
 *                         business's signature, paper signings, the deposit limit of the job's
 *                         legal packs (ZEST_Deposit_Limit).
 *   - Sealed codes      : ZDZ_Sealed: gate and lockbox codes never leave in plain text.
 *   - Document desk     : ZEST_Desk, off until an administrator turns it on: estimates, invoices and payments on the
 *                         business's own document store (ZEST_Docs_Gate, the documents gateway), with or without a
 *                         billing system. Optional: a sealed history of the billing system beside it (ZEST_History_Copy).
 *
 * SAFETY FLOOR: nothing silent — every drop/skip/fallback is logged. Never trust the model
 * for a side effect: chat verbs draft → preview → confirm → re-verify server-side, are
 * ownership-checked, and are hard-refused for the shared kiosk.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

/* ── Identity ──────────────────────────────────────────────────────── */
define( 'ZEST_VERSION', '1.35.0' );
define( 'ZEST_FILE', __FILE__ );
define( 'ZEST_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZEST_URL', plugin_dir_url( __FILE__ ) );
define( 'ZEST_NONCE', 'zest_nonce' );
// App id matches the theme's role grants + plugin-api label map ('estimate-creator').
define( 'ZEST_APP_ID', 'estimate-creator' );

/**
 * Chat/orchestrator protocol markers. Protocol tokens live in ONE place, referenced
 * by the bridge + parser + JS through this map and published via `zdz_chat_markers`
 * — never typed twice.
 */
if ( ! defined( 'ZEST_MARKER_CREATE' ) ) {
	define( 'ZEST_MARKER_CREATE', '[ZDZ_EST_CREATE]' );
	define( 'ZEST_MARKER_UPDATE', '[ZDZ_EST_UPDATE]' );
	define( 'ZEST_MARKER_SEND', '[ZDZ_EST_SEND]' );
	define( 'ZEST_MARKER_STUB', '[ZDZ_EST_STUB]' );
	define( 'ZEST_MARKER_LOOKUP', '[ZDZ_EST_LOOKUP]' );
	define( 'ZEST_MARKER_WIDGET', '[ZDZ_EST_WIDGET]' );
	define( 'ZEST_MARKER_LIST', '[ZDZ_EST_LIST]' );
	define( 'ZEST_MARKER_LEAD', '[ZDZ_EST_LEAD]' );
	define( 'ZEST_MARKER_ATTACH_EMAIL', '[ZDZ_EST_ATTACH_EMAIL]' );
}

/** Content-keyed asset version: module version + file mtime, so a byte change busts caches. */
function zest_asset_ver( $rel ) {
	$abs   = ZEST_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZEST_VERSION . '.' . $mtime : ZEST_VERSION;
}

/**
 * The Ai model for a ROLE ('parse' | 'fallback'), as the filter `zdz_ai_model_role` answers.
 *
 * @param string $role parse|fallback.
 * @return string Model id, or '' to defer to the provider client default.
 */
function zest_ai_model( string $role ): string {
	return (string) apply_filters( 'zdz_ai_model_role', '', $role, ZEST_APP_ID );
}

/**
 * The chat markers this module speaks, published to the chat engine as one map.
 *
 * @return array<string,array{token:string,deprecated:array}>
 */
function zest_markers(): array {
	// A verb's marker is a block: "[NAME]…[/NAME]" around the verb's JSON arguments, which the chat app runs through the
	// verb registry (a write waits for the person's Confirm). `verb` names the registry verb it stands for.
	$block = static function ( string $tok ): string {
		return $tok . '…' . str_replace( '[', '[/', $tok );
	};
	return array(
		'estimate.create'       => array( 'verb' => 'estimate.create', 'token' => $block( ZEST_MARKER_CREATE ), 'deprecated' => array() ),
		'estimate.modify'       => array( 'verb' => 'estimate.modify', 'token' => $block( ZEST_MARKER_UPDATE ), 'deprecated' => array() ),
		'estimate.send'         => array( 'verb' => 'estimate.send', 'token' => $block( ZEST_MARKER_SEND ), 'deprecated' => array() ),
		'estimate.stub'         => array( 'verb' => 'estimate.stub', 'token' => $block( ZEST_MARKER_STUB ), 'deprecated' => array() ),
		'estimate.lookup'       => array( 'verb' => 'estimate.lookup', 'token' => $block( ZEST_MARKER_LOOKUP ), 'deprecated' => array() ),
		'estimate.widget'       => array( 'token' => ZEST_MARKER_WIDGET, 'deprecated' => array() ),
		'estimate.list'         => array( 'token' => ZEST_MARKER_LIST, 'deprecated' => array() ),
		'estimate.lead'         => array( 'token' => ZEST_MARKER_LEAD, 'deprecated' => array() ),
		'estimate.attach_email' => array( 'verb' => 'estimate.attach_email', 'token' => $block( ZEST_MARKER_ATTACH_EMAIL ), 'deprecated' => array() ),
	);
}

/* ── Load classes with no theme-interface dependency ─────────────────── */
zdz_app_file( ZEST_DIR . 'includes/interface-zest-ai-provider.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-db.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-billing.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-catalog.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-poe-client.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-freshbooks.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-nutshell.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-crm-lead-settings.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-engine.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-progress.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-readings.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-background.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-zana-bridge.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-admin.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-code-gate.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-dashboard.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-territories.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-doc-renderer.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-deposit-limit.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-deposit-floor.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-deposit-rule.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-access.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-salesperson.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-access-requests.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-billing-doc.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-own-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-rounded.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-changes.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-lost-answer.php' );   // a change there that got no answer
zdz_app_file( ZEST_DIR . 'includes/class-zest-contract-address.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-payment-plan.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-tax.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-same-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-line-taxes.php' );   // a tax of the billing system stays on its line
zdz_app_file( ZEST_DIR . 'includes/class-zest-whole-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-terms-note.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-deposit-check.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-price-book-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-warranty-note.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sale-form.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sale-paper.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-paper-signing.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-approve.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sealed.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-edit-token.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-line-edits.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-client-index.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-client-contacts.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-router-client.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-accept-watch.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-accept-record.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-rights.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sheet.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sheet-customer.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-doc-words.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-paper-upload.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-doc-reader.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-settings.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-paper-settings.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-pack.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-line-options.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-pairs.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-added-measurements.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-side-notes.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-sizes.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-making.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-measurements-add.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-picked.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-returning-client.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-screen-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-put-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-known-here.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-usual.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-customers.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-crm-keep.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-estimate-photos.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-lead-stub.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-billing-view.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-book.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-book-ajax.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-change-note.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-fb-sizes.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-outside-watch.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-outside-pass.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-change-settings.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-reassign.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-followup.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-followup-ajax.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-follow-clock.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-reach-words.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-reach-sold.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-reach.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-reach-ajax.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-follow-lines.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-last-word.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-lists.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-privacy-view.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-desk.php' );   // the Document desk, with everything it is made of
zdz_app_file( ZEST_DIR . 'includes/class-zest-away.php' );   // Estimates while the billing system does not answer, and without one
zdz_app_file( ZEST_DIR . 'includes/class-zest-later.php' );   // and what is told to it when it answers again
zdz_app_file( ZEST_DIR . 'includes/class-zest-away-client.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-desk-door.php' );   // from an opened estimate or invoice to the desk
zdz_app_file( ZEST_DIR . 'includes/class-zest-estimate-lead.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-rows-note.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-lead-queue.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-own-invoice.php' );   // the site's own invoice, emailed and marked paid from its estimate
zdz_app_file( ZEST_DIR . 'includes/class-zest-home-day.php' );   // what is owed and what waits for a yes, on the day at the top of home
zdz_app_file( ZEST_DIR . 'includes/class-zest-accept-crm.php' );
zdz_app_file( ZEST_DIR . 'includes/class-zest-dotplot-source.php' );   // what Dot Plot may show of estimates

// Estimates for an account in Privacy View: hooked now, as the files load, so the platform's gate (which runs before
// any app boots) finds the app's own part whenever it asks.
ZEST_Privacy_View::boot();

/** REST routes of this app are an administrator's, and never an account's in Privacy View. */
function zest_rest_admin_only() {
	return current_user_can( 'manage_options' ) && ! ZEST_Privacy_View::on();
}

/** The printable pages show a customer's own details: never to an account in Privacy View. */
function zest_no_privacy_view_page() {
	if ( ZEST_Privacy_View::on() ) {
		wp_die( esc_html__( 'Not available in Privacy View.', 'zorderz' ), 403 );
	}
}

/**
 * The app's main actions, counted in the Usage view where each succeeded (ZDZ_Usage::record, which applies the
 * usage-records consent and keeps the item's id only, never a name).
 */
add_filter( 'zdz_register_usage_actions', function ( $a ) {
	$a = is_array( $a ) ? $a : array();
	$a[ ZEST_APP_ID ] = array(
		'estimate_created'         => __( 'Created an estimate', 'zorderz' ),
		'estimate_resent'          => __( 'Re-sent an existing estimate', 'zorderz' ),
		'estimate_edited'          => __( 'Edited an estimate', 'zorderz' ),
		'estimate_approved'        => __( 'Approved an estimate', 'zorderz' ),
		'estimate_sent'            => __( 'Sent an estimate', 'zorderz' ),
		'estimate_accepted'        => __( 'Recorded an acceptance', 'zorderz' ),
		'estimate_signed_on_paper' => __( 'Recorded a paper signing', 'zorderz' ),
	);
	return $a;
} );

if ( ! function_exists( 'zest_usage' ) ) {
	/** Record one of this app's actions; $ref the item's id or 0. Nothing at all without the platform's usage records. */
	function zest_usage( $key, $ref = 0, $opts = array() ) {
		if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
			ZDZ_Usage::record( ZEST_APP_ID, (string) $key, $ref, (array) $opts );
		}
	}
}

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest entry).
 * Creates or upgrades the tables and grants the tile to eligible users.
 */
function zest_activate() {
	ZEST_DB::install();
	zest_grant_tile_to_all_eligible_users();

	// An operator types an estimate in for somebody else, without prices: the salesperson prices it.
	$operator = get_role( 'zdz_operator' );
	if ( $operator && ! $operator->has_cap( 'zest_create_zero_estimates' ) ) {
		$operator->add_cap( 'zest_create_zero_estimates' );
	}

	if ( ! wp_next_scheduled( 'zest_daily_sync' ) ) {
		wp_schedule_event( time() + 3600, 'twicedaily', 'zest_daily_sync' );
	}
}

/** Deactivation — clear scheduled events + our transients (data + tables preserved). */
function zest_deactivate() {
	wp_clear_scheduled_hook( 'zest_daily_sync' );
	if ( function_exists( 'wp_unschedule_hook' ) ) {
		wp_unschedule_hook( ZEST_Followup_Ajax::CRON );   // CRM notes still waiting stay on their rows
	}
	ZEST_Change_Note::unschedule();   // a CRM note not posted yet stays on its history rows
	ZEST_Outside_Pass::unschedule();
	ZEST_Rows_Note::unschedule();
	ZEST_Crm_Keep::unschedule();
	ZEST_Lead_Queue::unschedule();
	ZEST_Away::unschedule();
	ZEST_Client_Index::unschedule();
	ZEST_Accept_Watch::unschedule();
	ZEST_Accept_Crm::unschedule();
	ZEST_Line_Options::unschedule();
	ZEST_Desk::unschedule();
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_zest\_%' OR option_name LIKE '\_transient\_timeout\_zest\_%'" );
}

/** Grant the tile to every user with app access unless explicitly denied. Idempotent. */
function zest_grant_tile_to_all_eligible_users() {
	$users = get_users( array( 'fields' => array( 'ID' ), 'capability' => 'zdz_access_app', 'number' => -1 ) );
	foreach ( $users as $u ) {
		zest_grant_tile_to_user( (int) $u->ID );
	}
}

function zest_grant_tile_to_user( $user_id ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return;
	}
	if ( ! user_can( $user_id, 'manage_options' ) && ! user_can( $user_id, 'zdz_access_app' ) ) {
		return;
	}
	$denied = get_user_meta( $user_id, 'zdz_denied_apps', true );
	if ( is_array( $denied ) && in_array( ZEST_APP_ID, $denied, true ) ) {
		return;
	}
	$allowed = get_user_meta( $user_id, 'zdz_allowed_apps', true );
	if ( ! is_array( $allowed ) ) {
		$allowed = array();
	}
	if ( ! in_array( ZEST_APP_ID, $allowed, true ) ) {
		$allowed[] = ZEST_APP_ID;
		update_user_meta( $user_id, 'zdz_allowed_apps', $allowed );
	}
}

add_action( 'zdz_person_apps_set', 'zest_grant_tile_to_user' ); // a new account, or a new role
add_action( 'wp_login', function ( $user_login, $user ) {
	if ( $user instanceof WP_User ) {
		zest_grant_tile_to_user( $user->ID );
	}
}, 10, 2 );

/* ── Boot ────────────────────────────────────────────────────────────── */
add_action( 'plugins_loaded', function () {
	// Self-heal the schema on any file-overwrite / fresh copy that skipped activation.
	ZEST_DB::maybe_upgrade();

	$engine = new ZEST_Estimate_Engine();
	ZEST_Dashboard::boot( $engine );
	ZEST_Background::boot( $engine );
	ZEST_ZANA_Bridge::init();
	ZEST_Admin::init();
	ZEST_Salesperson::boot();
	ZEST_Sealed::boot();
	ZEST_Access_Requests::init();
	ZEST_Deposit_Check::init();
	ZEST_Sale_Form::init();
	ZEST_Sale_Paper::init();
	ZEST_Paper_Signing::init();
	ZEST_Approve::init();
	ZEST_Own_Mail::init();
	ZEST_Own_Text::init();
	ZEST_Edit_Token::init();
	ZEST_Line_Edits::init();
	ZEST_Client_Index::init();
	ZEST_Client_Contacts::init();
	ZEST_Accept_Watch::init();
	ZEST_Accept_Record::init();
	ZEST_Accept_Crm::init();
	ZEST_Rights::init();
	ZEST_Sheet::init();
	ZEST_Sheet_Customer::init();
	ZEST_Paper_Upload::init();
	ZEST_Doc_Reader::init();
	ZEST_Settings::init();
	ZEST_Paper_Settings::init();
	ZEST_Tax::init();
	ZEST_Line_Taxes::init();
	ZEST_Pack::init();
	ZEST_Line_Options::init();
	ZEST_Pairs::init();
	ZEST_Measurements_Add::init();
	ZEST_Readings::init();
	ZEST_Reading_Photos::init();
	ZEST_Screen_Lines::init();
	ZEST_Put_Lines::init();
	ZEST_Known_Here::init();
	ZEST_Usual::init();
ZEST_Customers::init();
	add_filter( 'zest_parse_input', array( 'ZEST_Any_Words', 'gates' ), 5 );   // "fix the gate 200" is a price, before codes are cut
	ZEST_Estimate_Photos::init();
	ZEST_Crm_Keep::init();
	ZEST_Billing_View::init();
	ZEST_Book_Ajax::init();
	ZEST_Change_Note::init();
	add_action( 'zest_daily_sync', array( 'ZEST_FB_Sizes', 'prune' ) );
	ZEST_Outside_Pass::init();
	ZEST_Change_Settings::init();
	ZEST_Making::init();
	ZEST_Reassign::init();
	ZEST_Followup_Ajax::init();
	ZEST_Reach_Ajax::init();
	ZEST_Follow_Lines::init();
	ZEST_Last_Word::init();
	ZEST_Desk::init();
	ZEST_Away::init();
	ZEST_Later::init();
	ZEST_Crm_Lead_Settings::init();
	ZEST_Estimate_Lead::init();
	ZEST_Lead_Queue::init();
	ZEST_Home_Day::init();
	ZEST_Own_Invoice::init();
	ZEST_Rows_Note::init();

	// Publish this module's chat markers to the orchestrator as one map.
	add_filter( 'zdz_chat_markers', function ( $markers ) {
		if ( ! is_array( $markers ) ) {
			$markers = array();
		}
		return array_merge( $markers, zest_markers() );
	} );

	// The chat's verbs on the platform's registry: flat rows with their tier, whether they write, and a summary
	// (ZEST_ZANA_Bridge::verbs()). A write runs only on the person's Confirm.
	add_filter( 'zdz_register_capabilities', function ( $caps ) {
		$caps = is_array( $caps ) ? $caps : array();
		if ( class_exists( 'ZEST_ZANA_Bridge' ) ) {
			foreach ( ZEST_ZANA_Bridge::verbs() as $verb => $row ) {
				$caps[ $verb ] = $row;
			}
		}
		return $caps;
	} );

	// Contribute estimate-creation dates to the theme's activity-streak calculator.
	add_filter( 'zdz_user_active_dates', function ( $dates, $user_id ) {
		return ZEST_DB::active_dates( (array) $dates, (int) $user_id );
	}, 10, 2 );
	add_action( 'zest_estimate_saved', array( 'ZEST_DB', 'tell_made' ), 30, 2 );   // their personal bests
}, 20 );

/* ── Daily billing→CRM reconcile ──────────────────────────────────────── */
add_action( 'zest_daily_sync', function () {
	if ( class_exists( 'ZEST_Dashboard' ) && method_exists( 'ZEST_Dashboard', 'cron_sync_estimates' ) ) {
		ZEST_Dashboard::cron_sync_estimates();
	}
} );

/* ── The printable document, and the import of one ── */
/** A paper as a PDF file, as ZEST_Own_Mail::pdf() makes it, and the end of the request; nothing when there is none: then the page shows the paper itself. */
function zest_show_pdf( array $pdf ): void {
	if ( empty( $pdf['ok'] ) ) {
		return;
	}
	nocache_headers();
	header( 'Content-Type: application/pdf' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'Content-Disposition: inline; filename="' . $pdf['name'] . '"' );   // letters, digits, and hyphens alone
	echo $pdf['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a PDF file, drawn from escaped strings (ZEST_Desk_Pdf)
	exit;
}
// A logged-in, access-gated printable page for an estimate: /?zest_doc=<id>.
// No rewrite rules needed. The renderer escapes its own inputs.
add_action( 'template_redirect', function () {
	if ( ! isset( $_GET['zest_doc'] ) ) {
		return;
	}
	$id = (int) $_GET['zest_doc'];
	if ( ! is_user_logged_in() ) {
		auth_redirect();
	}
	zest_no_privacy_view_page();
	$ok = current_user_can( 'manage_options' );
	if ( ! $ok && is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
		$ok = ZDZ_Plugin_API::user_can_access_app( get_current_user_id(), ZEST_APP_ID );
	}
	if ( ! $ok ) {
		wp_die( esc_html__( 'Access denied.', 'zorderz' ), 403 );
	}
	if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
		wp_die( 'Document renderer unavailable.' );
	}
	if ( ! ZEST_Access::may_print( 'estimate', $id, get_current_user_id() ) ) {
		wp_die( esc_html__( 'This document is not yours to open. You can ask an administrator for access to it.', 'zorderz' ), 403 );
	}
	if ( isset( $_GET['pdf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page that is read, as the printed one
		$row = ZEST_Access::row( $id, get_current_user_id() );
		zest_show_pdf( $row ? ZEST_Own_Mail::pdf( ZEST_Doc_Renderer::from_estimate_row( $row ) ) : array( 'ok' => false ) );
	}
	$html = ZEST_Doc_Renderer::render_estimate( $id );
	if ( '' === $html ) {
		status_header( 404 );
		wp_die( 'Document not found.' );
	}
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- renderer escapes inputs
	exit;
} );

// Generic document importer (admin). The seam the manual PDF-import pipeline feeds:
// POST a normalized document JSON, get an estimate row that preserves its number,
// date and totals verbatim. POST {ns}/estimate/import  (wp_rest nonce).
add_action( 'rest_api_init', function () {
	$ns = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
	register_rest_route( $ns, '/estimate/import', array(
		'methods'             => 'POST',
		'permission_callback' => 'zest_rest_admin_only',
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
				return new WP_Error( 'zest_no_renderer', 'Renderer unavailable.', array( 'status' => 500 ) );
			}
			$doc = $req->get_json_params();
			if ( ! is_array( $doc ) || empty( $doc ) ) {
				$maybe = $req->get_param( 'doc' );
				if ( is_string( $maybe ) ) {
					$doc = json_decode( $maybe, true );
				}
			}
			if ( ! is_array( $doc ) || empty( $doc ) ) {
				return new WP_Error( 'zest_bad_doc', 'Missing or invalid document.', array( 'status' => 400 ) );
			}
			$coded = ZEST_Code_Gate::of_estimate( $doc );
			if ( '' !== $coded ) {
				return new WP_Error( 'zest_coded', $coded, array( 'status' => 400 ) );
			}
			$id = ZEST_Doc_Renderer::import_estimate( $doc );
			if ( ! $id ) {
				return new WP_Error( 'zest_insert_failed', 'Insert failed.', array( 'status' => 500 ) );
			}
			return array( 'ok' => true, 'id' => $id, 'view' => home_url( '/?zest_doc=' . $id ) );
		},
	) );

	// Sync alternative to the async parse queue (mode:'import'): parse extracted PDF text
	// into the canonical $doc VERBATIM (no pricing, no catalog). A thin wrapper over the
	// engine's parse_document(); the async queue is the primary path. Admin only. This is
	// NOT a side effect — a human still reviews + confirms before /estimate|invoice/import.
	register_rest_route( $ns, '/estimate/parse', array(
		'methods'             => 'POST',
		'permission_callback' => 'zest_rest_admin_only',
		'callback'            => function ( WP_REST_Request $req ) {
			$text = (string) $req->get_param( 'text' );
			if ( '' === trim( $text ) ) {
				return new WP_Error( 'zest_no_text', 'No text to parse.', array( 'status' => 400 ) );
			}
			$kind   = sanitize_key( (string) $req->get_param( 'kind' ) );
			$engine = new ZEST_Estimate_Engine();
			return $engine->parse_document( $text, array(
				'kind'    => in_array( $kind, array( 'estimate', 'invoice' ), true ) ? $kind : '',
				'user_id' => get_current_user_id(),
			) ); // { ok, doc, warnings, error }
		},
	) );

	// Render a draft $doc to printable HTML for the import review panel. Pure render —
	// no DB write, no import. Admin only.
	register_rest_route( $ns, '/estimate/preview', array(
		'methods'             => 'POST',
		'permission_callback' => 'zest_rest_admin_only',
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
				return new WP_Error( 'zest_no_renderer', 'Renderer unavailable.', array( 'status' => 500 ) );
			}
			$params = $req->get_json_params();
			$params = is_array( $params ) ? $params : array();
			$doc    = ( isset( $params['doc'] ) && is_array( $params['doc'] ) ) ? $params['doc'] : $params;
			if ( ! is_array( $doc ) || empty( $doc ) ) {
				return new WP_Error( 'zest_bad_doc', 'Missing or invalid document.', array( 'status' => 400 ) );
			}
			return array( 'ok' => true, 'html' => ZEST_Doc_Renderer::preview_html( $doc ) );
		},
	) );
} );

/* ── Invoice document view + estimate→invoice convert + payments ── */
// Printable invoice at /?zest_inv=<id> (logged-in + access-gated), same renderer.
add_action( 'template_redirect', function () {
	if ( ! isset( $_GET['zest_inv'] ) ) {
		return;
	}
	$id = (int) $_GET['zest_inv'];
	if ( ! is_user_logged_in() ) {
		auth_redirect();
	}
	zest_no_privacy_view_page();
	$ok = current_user_can( 'manage_options' );
	if ( ! $ok && is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
		$ok = ZDZ_Plugin_API::user_can_access_app( get_current_user_id(), ZEST_APP_ID );
	}
	if ( ! $ok ) {
		wp_die( esc_html__( 'Access denied.', 'zorderz' ), 403 );
	}
	if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
		wp_die( 'Document renderer unavailable.' );
	}
	if ( ! ZEST_Access::may_print( 'invoice', $id, get_current_user_id() ) ) {
		wp_die( esc_html__( 'This document is not yours to open. You can ask an administrator for access to it.', 'zorderz' ), 403 );
	}
	if ( isset( $_GET['pdf'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a page that is read, as the printed one
		$inv = ZEST_Own_Invoice::invoice( $id );
		zest_show_pdf( $inv ? ZEST_Own_Mail::pdf( ZEST_Doc_Renderer::from_invoice_row( $inv ) ) : array( 'ok' => false ) );
	}
	$html = ZEST_Doc_Renderer::render_invoice( $id );
	if ( '' === $html ) {
		status_header( 404 );
		wp_die( 'Invoice not found.' );
	}
	header( 'Content-Type: text/html; charset=utf-8' );
	echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- renderer escapes inputs
	exit;
} );

// Invoice endpoints (admin, wp_rest nonce): import an invoice, convert an estimate,
// record a payment. Kept intentionally minimal — document + payment tracking only.
add_action( 'rest_api_init', function () {
	$ns    = defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1';
	$admin = 'zest_rest_admin_only';

	register_rest_route( $ns, '/invoice/import', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
				return new WP_Error( 'zest_no_renderer', 'Renderer unavailable.', array( 'status' => 500 ) );
			}
			$doc = $req->get_json_params();
			if ( ! is_array( $doc ) || empty( $doc ) ) {
				return new WP_Error( 'zest_bad_doc', 'Missing or invalid document.', array( 'status' => 400 ) );
			}
			$coded = ZEST_Code_Gate::of_estimate( $doc );
			if ( '' !== $coded ) {
				return new WP_Error( 'zest_coded', $coded, array( 'status' => 400 ) );
			}
			$id = ZEST_Doc_Renderer::import_invoice( $doc );
			return $id ? array( 'ok' => true, 'id' => $id, 'view' => home_url( '/?zest_inv=' . $id ) )
				: new WP_Error( 'zest_insert_failed', 'Insert failed.', array( 'status' => 500 ) );
		},
	) );

	register_rest_route( $ns, '/estimate/(?P<id>\d+)/convert', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
				return new WP_Error( 'zest_no_renderer', 'Renderer unavailable.', array( 'status' => 500 ) );
			}
			$eid  = (int) $req->get_param( 'id' );
			$opts = (array) ( $req->get_json_params() ?: array() );
			$row  = ZEST_Access::row( $eid );
			if ( $row && ! (int) ( $row['converted_invoice_id'] ?? 0 ) && class_exists( 'ZEST_Desk_Door' ) && isset( ZEST_Desk_Door::for_row( $row, 'local', (int) get_current_user_id() )['what']['doc'] ) ) {
				return new WP_Error( 'zest_on_desk', __( 'The Document desk has this estimate and makes its invoice. Open the estimate and press "Make its invoice, or save a PDF".', 'zorderz' ), array( 'status' => 409 ) );
			}
			$inv  = ZEST_Doc_Renderer::convert_estimate_to_invoice( $eid, $opts );
			return $inv ? array( 'ok' => true, 'estimate_id' => $eid, 'invoice_id' => $inv, 'view' => home_url( '/?zest_inv=' . $inv ) )
				: new WP_Error( 'zest_convert_failed', 'Conversion failed (estimate not found?).', array( 'status' => 400 ) );
		},
	) );

	// The customer's own tax number on one estimate or invoice.
	foreach ( array( 'estimate', 'invoice' ) as $kind ) {
		register_rest_route( $ns, '/' . $kind . '/(?P<id>\d+)/tax-number', array(
			'methods'             => 'POST',
			'permission_callback' => $admin,
			'callback'            => function ( WP_REST_Request $req ) use ( $kind ) {
				$b = (array) ( $req->get_json_params() ?: array() );
				return class_exists( 'ZEST_Doc_Renderer' ) && ZEST_Doc_Renderer::set_customer_tax_no( $kind, (int) $req->get_param( 'id' ), $b['tax_no'] ?? '' )
					? array( 'ok' => true ) : new WP_Error( 'zest_not_saved', __( 'It could not be saved. Load the page again and look.', 'zorderz' ), array( 'status' => 400 ) );
			},
		) );
	}

	register_rest_route( $ns, '/invoice/(?P<id>\d+)/payment', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $req ) {
			if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
				return new WP_Error( 'zest_no_renderer', 'Renderer unavailable.', array( 'status' => 500 ) );
			}
			$iid = (int) $req->get_param( 'id' );
			$b   = (array) ( $req->get_json_params() ?: array() );
			$res = ZEST_Doc_Renderer::record_payment( $iid, $b['amount'] ?? 0, $b['method'] ?? 'other', $b['note'] ?? '', $b['received_at'] ?? '' );
			return ! empty( $res['ok'] ) ? $res : new WP_Error( 'zest_payment_failed', 'amount' === ( $res['error'] ?? '' ) ? 'A payment needs an amount.' : ( 'not_saved' === ( $res['error'] ?? '' ) ? 'The payment could not be saved just now.' : 'Payment failed (invoice not found?).' ), array( 'status' => 'not_saved' === ( $res['error'] ?? '' ) ? 503 : 400 ) );
		},
	) );
} );

/* ── Estimates & Invoices management console: /?zdz_docs=1 ────────────── */
// Staff-usable page: lists estimates + invoices with View/Print, Convert, and
// Record-Payment, wired to the invoice REST endpoints. Self-contained (does not
// touch the app widget JS). View is app-access-gated; the write actions themselves
// re-check manage_options server-side at the REST layer.
add_action( 'template_redirect', function () {
	if ( ! isset( $_GET['zdz_docs'] ) ) {
		return;
	}
	if ( ! is_user_logged_in() ) {
		auth_redirect();
	}
	zest_no_privacy_view_page();
	$ok = current_user_can( 'manage_options' );
	if ( ! $ok && is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
		$ok = ZDZ_Plugin_API::user_can_access_app( get_current_user_id(), ZEST_APP_ID );
	}
	if ( ! $ok ) {
		wp_die( esc_html__( 'Access denied.', 'zorderz' ), 403 );
	}
	if ( ! class_exists( 'ZEST_Doc_Renderer' ) ) {
		wp_die( 'Document renderer unavailable.' );
	}
	if ( ! ZEST_Access::may_print( 'all', 0, get_current_user_id() ) ) {
		wp_die( esc_html__( 'Only an administrator can open the list of all documents.', 'zorderz' ), 403 );
	}
	header( 'Content-Type: text/html; charset=utf-8' );
	echo ZEST_Doc_Renderer::render_console(); // phpcs:ignore WordPress.Security.EscapeOutput -- renderer escapes inputs
	exit;
} );

/* ── Dashboard app registration (theme interface — after_setup_theme) ─── */
add_action( 'after_setup_theme', function () {
	if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
		return; // no theme, or one without this interface
	}
	zdz_app_file( ZEST_DIR . 'includes/class-zest-script-words.php' );
	zdz_app_file( ZEST_DIR . 'includes/class-zest-app.php' );
	add_filter( 'zdz_register_apps', function ( $apps ) {
		if ( class_exists( 'ZEST_App' ) ) {
			$apps[ ZEST_APP_ID ] = new ZEST_App();
		}
		return $apps;
	} );
}, 20 );

/* ── The states of an estimate, for the platform's Flow services ────────
 * Declared here for whoever asks (`zdz_flow_definitions`); the app itself goes by its own
 * `status` column and the billing system's status. accepted ≠ invoiced ≠ paid are three
 * DISTINCT states (an answer that presents "accepted" as invoiced reads as confident and is
 * wrong). Keys are (system, entity, external_id), never a bare document number (estimate
 * #12 ≠ invoice #12).
 */
add_filter( 'zdz_outside_ai_towns', static function ( $list ) {   // territories.yml postal_cities: postcode => [ stored name, postal city ]
	$map = get_option( ZEST_Contract_Address::POSTAL_OPT, array() );
	$out = is_array( $list ) ? $list : array();
	foreach ( is_array( $map ) ? $map : array() as $row ) {
		$out = array_merge( $out, array_filter( (array) $row, 'is_string' ) );
	}
	return $out;
} );
add_filter( 'zdz_work_item_ref_namespaces', function ( $list ) {
	$list = is_array( $list ) ? $list : array();
	// system => entity; the substrate keys on (system, entity, external_id).
	foreach ( array( 'estimate' => 'document', 'fb_estimate' => 'document', 'fb_invoice' => 'document' ) as $system => $entity ) {
		$list[] = $system . '/' . $entity;
	}
	return $list;
} );

add_filter( 'zdz_flow_definitions', function ( $registry ) {
	$registry = is_array( $registry ) ? $registry : array();
	if ( isset( $registry['estimate'] ) ) {
		return $registry; // the business's own wins
	}
	$registry['estimate'] = array(
		'work_type'   => 'estimate',
		'version'     => 1,
		'states'      => array(
			array( 'id' => 'draft', 'initial' => true ),
			array( 'id' => 'sent' ),
			array( 'id' => 'accepted' ),
			array( 'id' => 'declined' ),
			array( 'id' => 'invoiced' ),
			array( 'id' => 'paid' ),
			array( 'id' => 'void' ),
		),
		'transitions' => array(
			array( 'id' => 'send',    'from' => 'draft',    'to' => 'sent' ),
			array( 'id' => 'accept',  'from' => 'sent',     'to' => 'accepted' ),
			array( 'id' => 'decline', 'from' => 'sent',     'to' => 'declined' ),
			array( 'id' => 'invoice', 'from' => 'accepted', 'to' => 'invoiced' ),
			array( 'id' => 'pay',     'from' => 'invoiced', 'to' => 'paid' ),
			array( 'id' => 'void',    'to' => 'void' ), // *→void — legal from any state
		),
	);
	return $registry;
} );
