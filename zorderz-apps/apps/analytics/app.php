<?php
/**
 * Module: Zorderz - Analytics (Chat)
 * Description: The conversational assistant — the "Chat" surface of the Zorderz dashboard. Ask a question in plain
 *   language; the assistant assembles its instructions at runtime from the Business Profile, the Item Engine catalog,
 *   the Party roster, the price book and the rendered rule set, asks the model through the platform's one Ai router
 *   (ZDZ_Core_LLM, customer details coded before anything leaves), and passes every reply through the single outbound
 *   gate (ZDZ_Answer_Authority) so it states facts only. What it may ask an app to do goes through the verb registry
 *   (ZDZ_Capabilities): a lookup is answered by the app, a change waits for a person's Confirm press.
 * Version:     1.6.0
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
 * Activation creates the tables only. The instructions are generated from what the business has set up in the Core
 * services; until it has, the assistant is called "the assistant" and says what it cannot answer.
 *
 * WHAT IS HERE: the runtime instruction builder (with the router's cache marks), the router road with each person's
 * daily allowance, plain-text math, the names check, chat actions through the verb registry with the Confirm card, the
 * referral panel over Territories' cases, the Privacy View road (self-masking replies and the pseudonym route), the
 * session store, the synchronous turn and the async turn queue; the stored-data ledger (a read-only copy of the billing
 * system's and the CRM's records, kept by the kernel's billing and CRM connectors) and what reads it (home figures,
 * the ask bar's quick answers, sales and lead-source answers, the invoice view, measured sizes from the measurement
 * notes); the chat's rule routes and channels (mail, "About you", answer times, the Chat answers notification, Charts,
 * Hours, Route Planner, pages, library links, the message card, company facts); deep research, off until an
 * administrator switches it on. The answer checks are the kernel's one outbound gate (ZDZ_Answer_Authority).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZANA_VERSION', '1.6.0' );
define( 'ZANA_FILE', __FILE__ );
define( 'ZANA_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZANA_URL', plugin_dir_url( __FILE__ ) );
define( 'ZANA_NONCE', 'zana_nonce' );

/**
 * The app's id in the theme: ZDZ_User_Roles grants it, ZDZ_Plugin_API labels it, and the home figures and the
 * digest's links open it.
 */
define( 'ZANA_APP_ID', 'sales-analytics' );

/** Content-keyed asset version so a byte change busts caches within a version. */
function zana_asset_ver( $rel ) {
	$abs   = ZANA_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZANA_VERSION . '.' . $mtime : ZANA_VERSION;
}

// ── Load includes ──────────────────────────────────────────────────
zdz_app_file( ZANA_DIR . 'includes/class-zana-markers.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-db.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-allowance.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-llm-client.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-plain-math.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-actions.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-pseudonym-route.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-prompt-builder.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-second-look.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-customer-view.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-customer-own.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-chat.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-chat-list.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-chat-sharing.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-favorites.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-attach.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-background.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-rest.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-ajax.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-referrals.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-identity.php' );

// The chat while its screen is shown to a customer: the switch, and the doors it closes.
add_action( 'plugins_loaded', array( 'ZANA_Customer_View', 'init' ), 20 );

// A person lets the administrators read a chat of theirs, or all, where the business allows it (Zorderz → Chat; off).
add_action( 'plugins_loaded', array( 'ZANA_Chat_Sharing', 'init' ), 20 );

// How the assistant sounds and each person's daily Ai allowance, from an Identity Pack (preview, apply, revert).
add_filter( 'zdz_identity_pack_consumers', array( 'ZANA_Identity', 'register' ) );

// ── The stored-data ledger (BEGIN) ──────────────────────────────────
// A copy of the billing system's invoices, estimates and payments and the CRM's leads and lead notes, kept in step by
// an hourly read-only sync (never on a staging copy), and what reads it: the home figures (verb ledger.home_figures),
// the ask bar's quick answers (verb ask.quick), sales / estimates / money owed / customers answers, lead sources,
// accepted estimates never invoiced, the chat's DATA LEDGER block, and the invoice view. The contract other parts of the
// app use is listed on ZANA_Ledger, ZANA_Ledger_Answers, ZANA_Home_Figures, ZANA_Quick_Answers and ZANA_Invoice_Doc.
foreach ( array( 'ledger-rules', 'ledger-enrich', 'ledger-store', 'ledger-own', 'ledger', 'ledger-access', 'ledger-periods', 'ledger-figures',
	'lead-sources', 'ledger-answers', 'ledger-reports', 'billing-gaps', 'home-figures', 'quick-answers',
	'invoice-state', 'invoice-doc', 'my-figures', 'pay-methods', 'stage-times', 'doc-route', 'customer-block', 'survey-block', 'ledger-admin', 'measurements' ) as $zana_ledger_part ) {
	zdz_app_file( ZANA_DIR . 'includes/class-zana-' . $zana_ledger_part . '.php' );
}
unset( $zana_ledger_part );
// Prices and counts, answered by code: the published price book and the counting verb (asked first in ZANA_Routes).
zdz_app_file( ZANA_DIR . 'includes/class-zana-price-route.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-count-words.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-count-route.php' );
// The shared device: no chat, no tile, and every door closed, until the business lets it ask (Zorderz → Chat; off). Then a
// small chat of its own: counts, prices, and know-how, from a short list of sources and nothing else.
zdz_app_file( ZANA_DIR . 'includes/class-zana-shop-counts.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-shared-device.php' );
add_action( 'plugins_loaded', array( 'ZANA_Shared_Device', 'init' ), 20 );
add_action(
	'plugins_loaded',
	function () {
		ZANA_Ledger::boot();          // tables, the hourly sync, the jobs app's invoice-number answer
		ZANA_Home_Figures::init();    // ledger.home_figures
		ZANA_Quick_Answers::init();   // ask.quick
		ZANA_Ledger_Reports::init();  // the chat's DATA LEDGER block (zdz_analytics_data_context)
		ZANA_Ledger_Admin::init();    // the Settings panel, "Sync now", the ledger's REST routes
		ZANA_Measurements::init();    // measured sizes from the measurement notes, on the ask bar (the chat asks it in ZANA_Routes)
		ZANA_Price_Route::boot();     // short price questions from the published price book: the ask bar's words (asked in ZANA_Routes and ask.quick)
		ZANA_Count_Route::boot();     // how many pieces were sold, from the counting verb: beside the ledger block (asked first in ZANA_Routes)
	},
	20
);
// ── The stored-data ledger (END) ────────────────────────────────────

// ── Answers from the site's own copy (BEGIN) ────────────────────────
// The chat reads the ledger's copy before the billing system: whole answers by rule, and the figures of the date range a
// question names, with how far the copy reaches (ZANA_Copy_First). The Leads app asks the same copy for a shortlist of
// customers before it searches (ZANA_Lead_Shortlist, verb ledger.lead_customers).
// While the billing system cannot be read (ZANA_Billing_Down) the copy stands in for it, up to two weeks old, and the server
// prints under the answer how old it is (ZANA_Copy_Age); a question about pay waits (ZANA_Staff_Pay).
zdz_app_file( ZANA_DIR . 'includes/class-zana-copy-first.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-lead-shortlist.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-dotplot-source.php' );   // what Dot Plot may show of invoices
add_action(
	'plugins_loaded',
	function () {
		ZANA_Copy_First::init();      // the chat's figures for a date range (zdz_analytics_data_context)
		ZANA_Pay_Methods::init();     // payments received by method: the ask bar, and the model's data
		ZANA_Stage_Times::init();     // how long the steps from an estimate to its payment take: the ask bar, and the model's data
		ZANA_Customer_Block::init();  // what is on file for the customer a question names (the same seam)
		ZANA_Survey_Block::init();    // how the surveys and reviews went, for a question about them (the same seam)
		ZANA_My_Figures::init();      // a salesperson's own counts, for someone who does not see the company's figures (the same seam)
		ZANA_Lead_Shortlist::init();  // ledger.lead_customers
	},
	21
);
// ── Answers from the site's own copy (END) ──────────────────────────

// ── A chat of totals only (BEGIN) ───────────────────────────────────
// An account in Privacy View at the level "Aggregate figures" is answered by Charts' door for that level and by nothing
// else; every other source, model, page and background run of this app refuses it (ZANA_Agg_Lane).
zdz_app_file( ZANA_DIR . 'includes/class-zana-agg-lane.php' );
ZANA_Agg_Lane::boot();
// ── A chat of totals only (END) ─────────────────────────────────────
zdz_app_file( ZANA_DIR . 'includes/class-zana-surface.php' );

// ── Records from Charts (BEGIN) ─────────────────────────────────────
// The chat reads the business's own invoice lines and job lists through the Charts app's charts.records verb, for the
// people Charts lets see line items and only while the business shares records with the assistant (ZANA_Records); and
// it notes a name the question writes two ways (ZANA_Name_Variants). No table and no option of its own.
zdz_app_file( ZANA_DIR . 'includes/class-zana-name-variants.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-records.php' );
// ── Records from Charts (END) ───────────────────────────────────────

// ── An answer that fits one call's cost (BEGIN) ─────────────────────
// A call the Ai router refuses as over its per-call cap is asked once more with its biggest data block cut to fit, and
// the answer says part of the data was left out (ZANA_Data_Fit, used by ZANA_LLM_Client and the chat).
zdz_app_file( ZANA_DIR . 'includes/class-zana-data-fit.php' );
// ── An answer that fits one call's cost (END) ───────────────────────

// ── An answer shown as it is written (BEGIN) ────────────────────────
// While a turn runs in the background, the lines its answer has finished are shown in the chat, and the checked answer
// takes their place (ZANA_Live_Answer; the runner and the turn's status are ZANA_Background's).
zdz_app_file( ZANA_DIR . 'includes/class-zana-live-answer.php' );
// ── An answer shown as it is written (END) ──────────────────────────

// ── Which figures to read, from the quick model (BEGIN) ─────────────
// For a question about figures the quick model names the charts or records to read, and the answer model writes from
// them; without a plan the answer model decides (ZANA_Turn_Planner, asked in ZANA_Chat).
zdz_app_file( ZANA_DIR . 'includes/class-zana-turn-planner.php' );
// ── Which figures to read, from the quick model (END) ───────────────

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest).
 * Creates the tables; no business data is written.
 */
function zana_activate() {
	ZANA_DB::install();
	ZANA_Referrals::maybe_install();
	ZANA_Feeds::maybe_install();
	zana_grant_tile_to_all_eligible_users();
	update_option( 'zana_db_version', ZANA_DB::DB_VERSION, false );
}

/** Deactivation: the scheduled work stops (each class schedules its own again when the app is back); the data is kept. */
function zana_deactivate() {
	ZANA_Ledger::clear_scheduled();
	ZANA_Feeds::clear_scheduled();
	foreach ( array( 'zana_cleanup_stale_jobs', ZANA_Turn_Timings::CRON, ZANA_User_Memory::HOOK_WEEKLY, ZANA_User_Memory::HOOK_STEP, ZANA_Digest::CRON, ZANA_Shared_Device::CRON ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}
}

/** Grant the tile to every eligible user (idempotent). Admin-class roles bypass the meta. */
function zana_grant_tile_to_all_eligible_users() {
	$users = get_users(
		array(
			'fields'     => array( 'ID' ),
			'capability' => 'zdz_access_app',
			'number'     => -1,
		)
	);
	foreach ( $users as $u ) {
		zana_grant_tile_to_user( (int) $u->ID );
	}
}

/** Grant to one user. */
function zana_grant_tile_to_user( $user_id ) {
	$user_id = (int) $user_id;
	if ( $user_id <= 0 ) {
		return;
	}
	if ( ! ( user_can( $user_id, 'manage_options' ) || user_can( $user_id, 'zdz_access_app' ) ) ) {
		return;
	}
	$denied = get_user_meta( $user_id, 'zdz_denied_apps', true );
	if ( is_array( $denied ) && in_array( ZANA_APP_ID, $denied, true ) ) {
		return;
	}
	$allowed = get_user_meta( $user_id, 'zdz_allowed_apps', true );
	if ( ! is_array( $allowed ) ) {
		$allowed = array();
	}
	if ( ! in_array( ZANA_APP_ID, $allowed, true ) ) {
		$allowed[] = ZANA_APP_ID;
		update_user_meta( $user_id, 'zdz_allowed_apps', $allowed );
	}
}

add_action( 'zdz_person_apps_set', 'zana_grant_tile_to_user' ); // a new account, or a new role
add_action(
	'wp_login',
	function ( $user_login, $user ) {
		if ( $user instanceof WP_User ) {
			zana_grant_tile_to_user( $user->ID );
		}
	},
	10,
	2
);

// ── Boot ───────────────────────────────────────────────────────────
add_action(
	'plugins_loaded',
	function () {
		ZANA_DB::maybe_upgrade();
		ZANA_REST::init();
		ZANA_Ajax::init();          // the admin-ajax road (a Privacy View account's only road), self-masking replies
		ZANA_Allowance::boot();     // each person's daily Ai allowance (Zorderz → Settings)
		ZANA_Referrals::init();     // "Needs a referral" over Territories' cases; its verbs on the registry
		// The background turn runner (loopback + cleanup cron). Registered on every
		// load so the loopback admin-ajax handler exists when that request arrives.
		ZANA_Background::boot();
	},
	20
);

// ── Front-end: inject the Chat nav item + surface ──────────────────
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! is_user_logged_in() || ! is_front_page() ) {
			return;
		}
		if ( ZANA_Shared_Device::is( get_current_user_id() ) && ! ZANA_Shared_Device::serves( get_current_user_id() ) ) {
			return;   // the shared device may not ask: no Chat tab, and a link that lands in the chat stays at home
		}
		// Depend on the theme app css/js so the nav markup + sub-view machinery exist, and on the kit (its buttons,
		// sheets, toasts, requests and the document paper) and the phone-notification switch when the theme has them.
		wp_enqueue_style(
			'zana-chat',
			ZANA_URL . 'assets/css/chat.css',
			wp_style_is( 'zdz-kit-css', 'registered' ) ? array( 'zdz-app-css', 'zdz-kit-css' ) : array( 'zdz-app-css' ),
			zana_asset_ver( 'assets/css/chat.css' )
		);
		// The chat's pure helpers (markdown subset, the server's cards, the small chart): no DOM, tested on their own.
		wp_enqueue_script(
			'zana-chat-kit',
			ZANA_URL . 'assets/js/chat-kit.js',
			array(),
			zana_asset_ver( 'assets/js/chat-kit.js' ),
			true
		);
		$chat_deps = array( 'zdz-app-js', 'zana-chat-kit' );
		foreach ( array( 'zdz-bridge-js', 'zdz-kit-js', 'zdz-push-js' ) as $theme_js ) {
			if ( wp_script_is( $theme_js, 'registered' ) ) {
				$chat_deps[] = $theme_js;
			}
		}
		wp_enqueue_script(
			'zana-chat',
			ZANA_URL . 'assets/js/chat.js',
			$chat_deps,
			zana_asset_ver( 'assets/js/chat.js' ),
			true
		);
		// Messages out of the person's own mailbox, drawn as cards (their words are the chat's: zanaChat.i18n).
		wp_enqueue_script( 'zana-chat-mail', ZANA_URL . 'assets/js/chat-mail.js', array( 'zana-chat' ), zana_asset_ver( 'assets/js/chat-mail.js' ), true );
		// What the person may do on an estimate opened in the chat (the Estimates app says what: verb estimate.card).
		wp_enqueue_script( 'zana-chat-estimate', ZANA_URL . 'assets/js/chat-estimate.js', array( 'zana-chat' ), zana_asset_ver( 'assets/js/chat-estimate.js' ), true );
		$uid      = get_current_user_id();
		$is_kiosk = ZANA_LLM_Client::is_shared_device( (int) $uid );
		$sharing  = ZANA_Chat_Sharing::page_config( (int) $uid );
		if ( $sharing['share'] || $sharing['read'] ) {
			wp_enqueue_script( 'zana-chat-sharing', ZANA_URL . 'assets/js/chat-sharing.js', array( 'zana-chat' ), zana_asset_ver( 'assets/js/chat-sharing.js' ), true );
			wp_localize_script( 'zana-chat-sharing', 'zanaSharing', $sharing );
		}
		$pv       = class_exists( 'ZANA_Pseudonym_Route' ) && ZANA_Pseudonym_Route::is_on( (int) $uid );
		$customer = ! $is_kiosk && ZANA_Customer_View::on( (int) $uid );
		$surface  = ZANA_Surface::config( (int) $uid, (bool) $is_kiosk, (bool) $pv, $customer );
		// The referral panel: for someone who may work the cases (never the shared device, Demo Mode or Privacy View).
		$referrals = ! $customer && class_exists( 'ZANA_Referrals' ) && '' === ZANA_Referrals::refusal( (int) $uid );
		if ( $referrals ) {
			wp_enqueue_script(
				'zana-referrals',
				ZANA_URL . 'assets/js/referrals.js',
				wp_script_is( 'zdz-kit-js', 'registered' ) ? array( 'zana-chat', 'zdz-kit-js' ) : array( 'zana-chat' ),
				zana_asset_ver( 'assets/js/referrals.js' ),
				true
			);
		}
		wp_localize_script(
			'zana-chat',
			'zanaChat',
			array(
				'apiUrl'      => esc_url_raw( rest_url( ZDZ_REST_NS . '/analytics' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				// The Email app's own doors, which show a person their own messages only.
				'mailUrl'     => class_exists( 'ZIB_REST' ) ? esc_url_raw( rest_url( ZDZ_REST_NS . ZIB_REST::ROUTE_BASE ) ) : '',
				'appId'       => ZANA_APP_ID,
				'isKiosk'     => (bool) $is_kiosk,
				// The shared device may ask here (else this page has no chat at all): one chat, no list, nothing that writes.
				'sharedAsks'  => $is_kiosk && ZANA_Shared_Device::serves( (int) $uid ),
				// A Privacy View account uses the admin-ajax road (its replies mask themselves) and gets no button that writes.
				'privacyView' => (bool) $pv,
				'ajaxUrl'     => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
				'ajaxNonce'   => wp_create_nonce( ZANA_NONCE ),
				'referrals'   => (bool) $referrals,
				// Somebody who turned Territories off (User Management, Permissions) sees the button only while a case waits.
				'referralsAsked' => (bool) $referrals && in_array( 'territories', (array) get_user_meta( (int) $uid, 'zdz_denied_apps', true ), true ),
				// No Ai model yet: there are no answers to show to a customer either.
				'noAi'        => ! empty( $surface['no_ai'] ),
				// The screen is shown to a customer: what the page says while it is, and the word that turns it on and off.
				'customerView' => $customer ? ZANA_Customer_View::said( (int) $uid ) : '',
				'customerWord' => $is_kiosk || $pv ? '' : ZANA_Customer_View::word(),
				'customerOwn'  => ! $customer && ! $is_kiosk && ! $pv && ZANA_Customer_Own::may( (int) $uid ),   // ask who looks on first
				'allowancePct' => class_exists( 'ZANA_Allowance' ) ? ZANA_Allowance::used_percent( (int) $uid ) : 0,
				// Async turn queue: submit → poll, so a slow turn cannot 502. The client
				// falls back to the sync /chat route if this is false or if enqueue fails.
				'async'       => ! $pv && ! $is_kiosk && (bool) apply_filters( 'zana_async_enabled', true ),
				'pollMs'      => 1500,
				// Headroom over the turn's time budget so a slow-but-completing turn still resolves via a poll.
				'maxPollMs'   => 210000,
				// The surface's own settings: which of its features the server answers, the starter questions, the hold's
				// life for a Confirm card, and where the docked message thread lives (ZANA_Surface::config()).
				'features'      => $surface['features'],
				'starters'      => $surface['starters'],
				'waitQuestions' => $is_kiosk || $pv || $customer || ! class_exists( 'ZANA_Waiting' ) ? array() : ZANA_Waiting::for_user( (int) $uid ),   // offered while an answer is written
				'promptWeights' => $surface['weights'],
				'confirmTtl'    => $surface['confirm_ttl'],
				'homeUrl'       => esc_url_raw( home_url( '/' ) ),
				// The pages of the business's own website that the chat may open, by their whole address.
				'sitePages'     => $pv || ! class_exists( 'ZANA_Page_Nav' ) ? array() : ZANA_Page_Nav::addresses(),
				// the endings the file window offers: text, and pictures and PDFs where an administrator lets them go to the Ai
				'fileTypes'     => class_exists( 'ZANA_Attach' ) ? ZANA_Attach::accept() : '',
				'locale'        => str_replace( '_', '-', (string) preg_replace( '/^([a-z]{2,3}(?:_[A-Z]{2})?).*$/', '$1', determine_locale() ) ),
				'i18n'        => $surface['i18n'] + array(
					'title'        => __( 'Chat', 'zorderz' ),
					/* translators: %s: the assistant's name ("the assistant" unless the business named it) */
					'placeholder'  => sprintf( __( 'Ask %s…', 'zorderz' ), class_exists( 'ZANA_Prompt_Builder' ) ? ZANA_Prompt_Builder::assistant_name() : __( 'the assistant', 'zorderz' ) ),
					'send'         => __( 'Send', 'zorderz' ),
					'thinking'     => __( 'Thinking…', 'zorderz' ),
					'writing'      => __( 'Still writing… Figures are checked when the answer is done.', 'zorderz' ),
					'kioskNote'    => __( 'The assistant is not available on the shared device.', 'zorderz' ),
					'pvNote'       => __( 'Privacy View: names and numbers are shown as codes, and nothing can be changed from here.', 'zorderz' ),
					'empty'        => __( 'Ask a question to get started.', 'zorderz' ),
					'timeout'      => __( 'This is taking longer than usual. Your answer will appear in this conversation when it\'s ready.', 'zorderz' ),
					'error'        => __( 'Something went wrong. Please try again.', 'zorderz' ),
					'confirm'      => __( 'Confirm', 'zorderz' ),
					'cancel'       => __( 'Cancel', 'zorderz' ),
					'working'      => __( 'Working…', 'zorderz' ),
					'expired'      => __( 'That preview has expired. Ask again and I\'ll show it again.', 'zorderz' ),
					'allowance'    => __( 'You have used most of today\'s Ai allowance for the chat.', 'zorderz' ),
					'refTitle'     => __( 'Needs a referral', 'zorderz' ),
					'refEmpty'     => __( 'Nothing needs a referral right now.', 'zorderz' ),
					'refFind'      => __( 'Find a provider', 'zorderz' ),
					'refTryAgain'  => __( 'Try again', 'zorderz' ),
					'refSearching' => __( 'Searching…', 'zorderz' ),
					'refVet'       => __( 'Mark Vetted', 'zorderz' ),
					'refEmail'     => __( 'Press to email this customer', 'zorderz' ),
					'refClose'     => __( 'Close without emailing', 'zorderz' ),
					'refCloseAsk'  => __( 'The case closes without an email to the customer. Territories keeps a record that it was closed.', 'zorderz' ),
					'refKeep'      => __( 'Keep it open', 'zorderz' ),
					'refUnread'    => __( 'The search brought no list that can be used. It does not count; try again.', 'zorderz' ),
					'refNone'      => __( 'The search found no company with a website or phone. You can search again.', 'zorderz' ),
					/* translators: %s: what the business calls a postal code */
					'refHint'      => sprintf( __( 'One web search, with only the %s, the place and the kind of work.', 'zorderz' ), ZDZ_Business_Profile::postcode_word() ),
					'refCheck'     => __( 'Found by a web search: call or look before you trust it, then mark the one you checked Vetted.', 'zorderz' ),
					'refNote'      => __( 'Note (optional): who you spoke to, what they do', 'zorderz' ),
					'refVetted'    => __( 'Vetted', 'zorderz' ),
					'refNotSaved'  => __( 'The estimate app has not saved this stub yet, so there is no customer to write to.', 'zorderz' ),
					'refStillRun'  => __( 'The search may still be running. Close this panel and open it again in a minute to see what it found.', 'zorderz' ),
					'refWhere'     => __( 'where it was found', 'zorderz' ),
					'refShadow'    => __( 'Shadow', 'zorderz' ),
					'refTest'      => __( 'Test', 'zorderz' ),
				),
			)
		);
	},
	20
);

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\App_Interface' ) ) {
			return;
		}
		zdz_app_file( ZANA_DIR . 'includes/class-zana-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( class_exists( 'ZANA_App' ) ) {
					$apps[ ZANA_APP_ID ] = new ZANA_App();
				}
				return $apps;
			}
		);
	},
	20
);

// ── Expose this module's marker tokens via one map (never a literal) ──
add_action(
	'plugins_loaded',
	function () {
		add_filter(
			'zdz_chat_markers',
			function ( $markers ) {
				if ( ! is_array( $markers ) ) {
					$markers = array();
				}
				return array_merge( $markers, ZANA_Markers::map() );
			}
		);
	},
	21
);

/* ── Answering one email from the chat (BEGIN) ──────────────────────────────────────────────────────────
 * "reply to #1" under a list of the person's own mail, or "write a response to the latest email from Alex": the
 * inbox app hands over the one email the person picked and the chat drafts the answer (ZANA_Mail_Reply decides and
 * cleans, ZANA_Mail_Reply_Route runs the turn). The draft opens in the person's own mail; the chat never sends.
 */
zdz_app_file( ZANA_DIR . 'includes/class-zana-mail-reply.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-mail-reply-route.php' );
add_action( 'plugins_loaded', array( 'ZANA_Mail_Reply_Route', 'boot' ), 23 );
/* ── Answering one email from the chat (END) ──────────────────────────────────────────────────────────── */

/* ── Answer rules, how a person writes, and replies in a Messages thread (BEGIN) ────────────────────────────────────
 * Three rules every answer is written under (documents that state facts; infer, quantify, qualify, cite; audience and
 * tone) and the blank fact entries that go with them; style rules earned from a staff member's edits to the drafts
 * written for them ("About you" → "How you write", Edit on a draft card, the verb writing.voice_for for other apps);
 * and the assistant answering in a Privacy View account's Messages thread when the administrator chosen for it writes
 * there (off until a daily line is set).
 */
zdz_app_file( ZANA_DIR . 'includes/class-zana-answer-rules.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-fact-starters.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-style-memory.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-writing-voice.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-pv-dm-agent.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-drafts-page.php' );

ZANA_Answer_Rules::boot();   // on the rule registry before anything reads it
ZANA_Writing_Voice::boot();  // on the capability registry before anything reads it

add_action(
	'plugins_loaded',
	function () {
		ZANA_Style_Memory::boot();
		ZANA_PV_DM_Agent::boot();
		ZANA_Drafts_Page::boot();
	},
	23
);
/* ── Answer rules, how a person writes, and replies in a Messages thread (END) ───────────────────────────────────── */

/* ── Deep research (BEGIN) ──────────────────────────────────────────────────────────────────────────────────────────
 * A long answer the chat works out in steps (ZANA_Research): a plan the person starts, questions to the business's own
 * data and to the web, a check of outside facts against independent sites, then a write-up. Off until an administrator
 * switches it on (Zorderz → Deep research). Its table is made when the first run starts.
 */
foreach ( array( 'web-vetting', 'research-settings', 'research-store', 'research-activity', 'research-gate', 'research-tools', 'research', 'research-rest' ) as $zana_research_part ) {
	zdz_app_file( ZANA_DIR . 'includes/class-zana-' . $zana_research_part . '.php' );
}
unset( $zana_research_part );
add_action(
	'plugins_loaded',
	function () {
		ZANA_Research::boot();            // its kind of job on the platform's step runner
		ZANA_Research_REST::init();       // how a run stands, Start and Stop
		ZANA_Research_Settings::boot();   // Zorderz → Deep research; its limits from an Identity Pack
	},
	22
);
add_action(
	'wp_enqueue_scripts',
	function () {
		if ( ! wp_script_is( 'zana-chat', 'enqueued' ) ) {
			return;   // the chat is not on this page
		}
		wp_enqueue_style( 'zana-research', ZANA_URL . 'assets/css/research.css', array( 'zana-chat' ), zana_asset_ver( 'assets/css/research.css' ) );
		wp_enqueue_script( 'zana-research', ZANA_URL . 'assets/js/research.js', array( 'zana-chat' ), zana_asset_ver( 'assets/js/research.js' ), true );
		wp_localize_script( 'zana-research', 'zanaResearch', ZANA_Research_Settings::page_config( (int) get_current_user_id() ) );
	},
	21
);
/* ── Deep research (END) ─────────────────────────────────────────────────────────────────────────────────────────── */

/* ── The chat's routes and channels (BEGIN) ─────────────────────────────────────────────────────────────────────────
 * Mailbox questions answered by the inbox app, "About you", answer times, the "Chat answers" notification channel,
 * Charts as the calculator, the Hours / Route Planner / page / Team Roles routes, library links, access codes cut,
 * direct-message cards, email drafts opened in the Email app, the business's facts and the chat's settings page.
 * Their tables are made (and remade after an upload) by zana_more_install().
 */
foreach ( array(
	'mail-compose', 'mail-relevance', 'mail-recall', 'mail-followup', 'mail-crossuser', 'mail-continuation',
	'email-turn', 'email-cooldown', 'mail-route', 'compose', 'user-memory', 'turn-timings', 'push', 'charts-tool',
	'hours-route', 'plan-routes', 'page-nav', 'vault-links', 'sealed', 'app-reads', 'project-route', 'dm-card',
	'company-facts', 'starters', 'waiting', 'web-note', 'routes', 'rest-more', 'settings',
) as $zana_more ) {
	zdz_app_file( ZANA_DIR . 'includes/class-zana-' . $zana_more . '.php' );
}
unset( $zana_more );
zdz_app_file( ZANA_DIR . 'includes/class-zana-facts-file.php' );   // the business's facts as one file, under their list in the settings
zdz_app_file( ZANA_DIR . 'includes/class-zana-estimates-file.php' );   // the estimates of a span of dates as a file, on the same page
zdz_app_file( ZANA_DIR . 'includes/class-zana-digest.php' );   // an email about one's own chats, for the administrator who asks for it
// What advertising cost and who visited the website: two connections that are off until they are set (ZANA_Feed_Link), read
// once a night into this site's own tables (ZANA_Feeds), for the chat's questions about them (ZANA_Feed_Block).
zdz_app_file( ZANA_DIR . 'includes/class-zana-feed-link.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-feeds.php' );
zdz_app_file( ZANA_DIR . 'includes/class-zana-feed-block.php' );

define( 'ZANA_MORE_DB_VERSION', '1' );

/** The tables of the chat's routes and channels. Idempotent (dbDelta). */
function zana_more_install() {
	ZANA_User_Memory::install();
	ZANA_Turn_Timings::install();
	ZANA_Push::install();
	ZANA_Email_Cooldown::install();
	ZANA_Company_Facts::install();
	update_option( 'zana_more_db_version', ZANA_MORE_DB_VERSION, false );
}

add_action(
	'plugins_loaded',
	function () {
		if ( get_option( 'zana_more_db_version' ) !== ZANA_MORE_DB_VERSION ) {
			zana_more_install();   // activation, or a bundle replaced by upload (never re-activated)
		}
		ZANA_REST_More::init();
		ZANA_Chat_List::init();
		ZANA_Favorites::init();
		ZANA_Attach::init();
		ZANA_Push::boot();
		ZANA_Sealed::boot();
		ZANA_DM_Card::boot();
		ZANA_Compose::boot();
		ZANA_Settings::boot();
		ZANA_Facts_File::boot();
		ZANA_Estimates_File::boot();
		ZANA_Digest::boot();
		ZANA_Feed_Link::boot();
		ZANA_Feeds::boot();
		ZANA_Feed_Block::boot();
		add_action( ZANA_User_Memory::HOOK_WEEKLY, array( 'ZANA_User_Memory', 'weekly_start' ) );
		add_action( ZANA_User_Memory::HOOK_STEP, array( 'ZANA_User_Memory', 'step' ) );
		add_action( ZANA_Turn_Timings::CRON, array( 'ZANA_Turn_Timings', 'prune' ) );
		if ( is_admin() || wp_doing_cron() ) {
			ZANA_User_Memory::schedule();
			ZANA_Turn_Timings::schedule();
		}
	},
	22
);

/* ── The chat's routes and channels (END) ─────────────────────────────────────────────────────────────────────── */
