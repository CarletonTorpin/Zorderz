<?php
/**
 * Module: Zorderz - Prep (Cut Queue)
 * Description: Mobile-first fabrication PREP tool for the Zorderz dashboard. Pulls a job
 *   from the configured CRM (or billing provider), parses its measurement notes with the
 *   site's Ai, and lays the pieces out on the rolls or sheets the business cuts from, with
 *   cut sheets to print. Which jobs are listed, what a piece is, its usual size, the rolls
 *   and what they cost come from the catalog and the business's settings.
 * Version:     2.9.0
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
 * ── WHERE THINGS COME FROM ────────────────────────────────────────────
 *   - Item Engine      : what a piece is called, whether it is cut here, its usual size
 *                        (`zdz_item_*` filters / ZDZ_Item_Engine). With an empty catalog a
 *                        piece is cut when it has a size and is not round.
 *   - Business Profile : the cut-sheet letterhead (`ZDZ_Business_Profile::name()`).
 *   - Connections      : the CRM (`ZDZ_Core_Nutshell`), the Ai (`ZDZ_Core_LLM`, the model
 *                        gateway), billing (`ZDZ_Core_Freshbooks`). Prep keeps no
 *                        credentials of its own.
 *   - Dispositions     : every job or piece Prep leaves out, moves or completes is announced
 *                        on `do_action( 'zdz_flow_disposition', ... )`.
 *
 * ── WHICH JOBS ────────────────────────────────────────────────────────
 * `ZPREP_Settings::queue_tag()` is a token a job's reference must carry, and
 * `ZPREP_Settings::queue_subtype()` a product line of the catalog. With neither set, every
 * job is listed.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZPREP_VERSION', '2.9.0' );
define( 'ZPREP_FILE', __FILE__ );
define( 'ZPREP_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZPREP_URL', plugin_dir_url( __FILE__ ) );
define( 'ZPREP_NONCE', 'zprep_nonce' );
define( 'ZPREP_APP_ID', 'prep' );

/**
 * The headings of the notes Prep reads from and writes to the CRM. Each is written once, here.
 *
 *   1. INBOUND measurements. Written by the Estimates app onto the lead as a note. Prep
 *      recognises the block by these markers (anywhere in the note, capitals or not).
 *        - ZPREP_CONTRACT_MEAS_MARKER  : primary marker the estimate app emits.
 *        - ZPREP_CONTRACT_MEAS_MARKER2 : secondary confirmation marker.
 *
 *   2. OUTBOUND completion. Written by Prep when a cut plan is finished, and later
 *      recognised as "already cut" so a job isn't re-queued.
 *        - ZPREP_CONTRACT_CUT_COMPLETE : the completion-note header.
 *        - ZPREP_CONTRACT_SIGNATURE    : the last line of a note Prep writes.
 */
if ( ! defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ) {
	define( 'ZPREP_CONTRACT_MEAS_MARKER', 'ZDZ Measurements' );
}
if ( ! defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ) {
	define( 'ZPREP_CONTRACT_MEAS_MARKER2', 'FULL MEASUREMENTS' );
}
if ( ! defined( 'ZPREP_CONTRACT_CUT_COMPLETE' ) ) {
	define( 'ZPREP_CONTRACT_CUT_COMPLETE', '=== Zorderz Prep — Cut Plan Complete v1 ===' );
}
if ( ! defined( 'ZPREP_CONTRACT_SIGNATURE' ) ) {
	define( 'ZPREP_CONTRACT_SIGNATURE', 'Zorderz Prep' );
}

/**
 * Other headings the notes on a lead may carry for the same two blocks (read, never written).
 * A business that keeps such notes under headings of its own adds them on this filter.
 *
 * @return array{meas:string[],cut:string[]}
 */
function zprep_contract_deprecated_aliases(): array {
	return (array) apply_filters(
		'zprep_contract_deprecated_aliases',
		array(
			'meas' => array(),
			'cut'  => array( 'Prep — Cut Plan Complete' ),
		)
	);
}

/**
 * Record one of Prep's actions in the platform's usage records ($ref a number or 0, never a
 * name). Does nothing on a theme without the usage service.
 */
function zprep_usage( string $key, int $ref = 0, array $opts = array() ): void {
	if ( class_exists( 'ZDZ_Usage' ) && method_exists( 'ZDZ_Usage', 'record' ) ) {
		ZDZ_Usage::record( ZPREP_APP_ID, $key, $ref, $opts );
	}
}

add_filter(
	'zdz_register_usage_actions',
	function ( $a ) {
		$a                 = is_array( $a ) ? $a : array();
		$a[ ZPREP_APP_ID ] = array(
			'cut_plan_computed' => __( 'Planned the cuts', 'zorderz' ),
			'cut_marked'        => __( 'Marked pieces cut', 'zorderz' ),
			'cut_completed'     => __( 'Marked a cut complete', 'zorderz' ),
			'section_saved'     => __( 'Saved field measurements', 'zorderz' ),
			'sizes_saved'       => __( 'Typed the sizes of a job', 'zorderz' ),
			'cut_sheets_printed' => __( 'Printed cut sheets', 'zorderz' ),
		);
		return $a;
	}
);

/**
 * Content-keyed asset version: module version + file mtime, so a byte change to a
 * CSS/JS asset busts caches even within one version.
 */
function zprep_asset_ver( $rel ) {
	$abs   = ZPREP_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZPREP_VERSION . '.' . $mtime : ZPREP_VERSION;
}

// ── Load the plumbing (no theme-interface dependency) ──────────────
// class-zprep-app.php implements the theme interface and is required later, inside
// after_setup_theme, once \Zorderz\Widget_App_Interface exists.
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-settings.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-notes.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-kinds.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-match.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-install-date.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-install-fallback.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-leftovers.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-nesting.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-engine.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-crm.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-parser.php' );
// The Ai that reads notes: which words and lines may leave, the roads, its settings and its Identity Pack keys.
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-words.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-codes.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-line.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-guard.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-cover.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-ai.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-reader-pack.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-ai-admin.php' );
add_filter( 'zdz_model_slots', array( 'ZPREP_AI', 'register_slot' ) );
add_filter( 'zdz_identity_pack_consumers', array( 'ZPREP_Reader_Pack', 'register' ) );
add_action( 'admin_init', array( 'ZPREP_AI_Admin', 'register' ) );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-billing.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-billing-chain.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-admin.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-dashboard.php' ); // with the classes it decides by: the list, a job's colour, its typed sizes, the job check
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-match-admin.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-cut-state.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-sections.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-upcoming.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-upcoming-admin.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-pack.php' );
ZPREP_Upcoming::init();
add_filter( 'zdz_identity_pack_consumers', array( 'ZPREP_Pack', 'register' ) );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-assignments.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-remakes.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-plan-preview.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-queue-counts.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-internal-report.php' );
// Orders from the shop: who may send one and what a photo of a page says, the notice, the requests, the settings; and
// Prep for an account in Privacy View. The last is started here: the platform's gate asks before any app has started.
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-photo-order.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-photo-shrink.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-photo-reader.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-photo-desk.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-shop-notice.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-shop-desk.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-shop-admin.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-test-jobs.php' );
zdz_app_file( ZPREP_DIR . 'includes/class-zprep-privacy-view.php' );
add_filter( 'zdz_identity_pack_consumers', array( 'ZPREP_Shop_Admin', 'register_pack' ) );
ZPREP_Shop_Notice::init();
ZPREP_Privacy_View::boot();

/** Which job tables a site should have. It changes with Prep's version, and whenever a table is added or widened. */
const ZPREP_JOB_TABLES = ZPREP_VERSION . '+marks+sizes';

/**
 * The job tables (cut state, assignments, remakes, job checks, marks, typed sizes). Created on activation and again whenever
 * the stored schema version differs, because an update dropped over an existing install does
 * not re-run activation. Schema only; nothing is seeded.
 */
function zprep_migrate_job_tables(): void {
	ZPREP_Cut_State::migrate();
	ZPREP_Sections::migrate();
	ZPREP_Assignments::migrate();
	ZPREP_Remakes::migrate();
	ZPREP_Match_Store::migrate();
	ZPREP_Marks::migrate();
	ZPREP_Job_Sizes::migrate();
	update_option( 'zprep_jobs_schema_version', ZPREP_JOB_TABLES, false );
}

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest entry).
 * Makes or widens the tables and schedules the two recurring tasks: letting go of leftovers
 * that were set aside and not used, and the billing sync (off until it is switched on).
 */
function zprep_activate() {
	ZPREP_Settings::keep_how_it_cuts();
	if ( false === get_option( 'zprep_settings' ) ) {
		add_option( 'zprep_settings', ZPREP_Settings::defaults() );
	}
	$migrate = ZPREP_DIR . 'db/migrate-leftovers.php';
	if ( file_exists( $migrate ) ) {
		require_once $migrate;
	}
	$migrate = ZPREP_DIR . 'db/migrate-internal-orders.php';
	if ( file_exists( $migrate ) ) {
		require_once $migrate;
	}
	ZPREP_Leftovers::schedule_cron();
	if ( ! wp_next_scheduled( 'zprep_billing_sync' ) ) {
		wp_schedule_event( time() + 180, 'zprep_5min', 'zprep_billing_sync' );
	}
	update_option( 'zprep_db_version', ZPREP_Leftovers::DB_VERSION, false );
	zprep_migrate_job_tables();
	update_option( 'zprep_version', ZPREP_VERSION, false );
}

/** Deactivation — clear scheduled events. Data + tables are preserved. */
function zprep_deactivate() {
	ZPREP_Leftovers::unschedule_cron();
	wp_clear_scheduled_hook( 'zprep_billing_sync' );
}

// A 5-minute recurrence for the optional billing-approval sync. Its label is translated only from init on: another
// app may ask for the schedules earlier, and WordPress 6.7+ notes translations loaded that soon.
add_filter(
	'cron_schedules',
	function ( $s ) {
		if ( ! isset( $s['zprep_5min'] ) ) {
			$s['zprep_5min'] = array( 'interval' => 300, 'display' => did_action( 'init' ) ? __( 'Every 5 minutes (Zorderz Prep)', 'zorderz' ) : 'Every 5 minutes (Zorderz Prep)' );
		}
		return $s;
	}
);

// ── Boot ───────────────────────────────────────────────────────────
add_action(
	'plugins_loaded',
	function () {
		ZPREP_Settings::keep_how_it_cuts(); // before the tables: it asks whether this site has used Prep
		// The leftovers table, on a site whose files were replaced without activating.
		ZPREP_Leftovers::maybe_upgrade();
		if ( get_option( 'zprep_jobs_schema_version' ) !== ZPREP_JOB_TABLES ) {
			zprep_migrate_job_tables();
		}
		// The remakes table gains the columns an internal order keeps, on the first request after an update.
		ZPREP_Remakes::maybe_upgrade();

		ZPREP_Dashboard::init();
		ZPREP_Match_Desk::init();                // the job check: a manager's presses
		ZPREP_Job_Desk::init();                  // a customer's job: its typed sizes, prints, and what is kept in the list
		ZPREP_Colors::init();                    // the words a colour goes by on paper
		ZPREP_Shop_Desk::init();                 // the shop's own orders: sent, taken, taken back
		ZPREP_Photo_Desk::init();                // a photo of a handwritten order, or of a run's measurement sheet
		ZPREP_Match::register_reads();           // zdz_prep_*: what a billing line or a measurement note counts as, for other apps
		ZPREP_Assignments::register_hooks();     // Prep access for a person holding a job assignment
		ZPREP_Cut_State::register_project_source(); // the "Cut state" panel on a jobs-app project
		ZPREP_Queue_Counts::init();              // prep.queue_counts

		if ( is_admin() ) {
			ZPREP_Admin::init();
			ZPREP_Match_Admin::init();     // Prep settings → the kinds of piece, the first roll, the job check
			ZPREP_Shop_Admin::init();      // Prep settings → who sends shop orders and who they go to
			ZPREP_Upcoming_Admin::init();  // Prep settings → the prep sheets, the days the shop works, who sees what is coming
			ZPREP_Internal_Report::init(); // Prep → Internal orders: the year-end page and its spreadsheet
		}

		if ( ! wp_next_scheduled( ZPREP_Leftovers::CRON_HOOK ) ) {
			ZPREP_Leftovers::schedule_cron();
		}
		if ( ! wp_next_scheduled( 'zprep_billing_sync' ) ) {
			wp_schedule_event( time() + 180, 'zprep_5min', 'zprep_billing_sync' );
		}

		// Prep's headings for other apps, with the ones a business's own notes may carry.
		add_filter(
			'zdz_prep_markers',
			function ( $markers ) {
				if ( ! is_array( $markers ) ) {
					$markers = array();
				}
				$dep                          = zprep_contract_deprecated_aliases();
				$markers['prep.cut_complete'] = array(
					'token'      => ZPREP_CONTRACT_CUT_COMPLETE,
					'signature'  => ZPREP_CONTRACT_SIGNATURE,
					'deprecated' => $dep['cut'],
				);
				$markers['prep.measurements'] = array(
					'markers'    => array( ZPREP_CONTRACT_MEAS_MARKER, ZPREP_CONTRACT_MEAS_MARKER2 ),
					'deprecated' => $dep['meas'],
				);
				return $markers;
			}
		);
	},
	20
);

add_action( 'zprep_leftovers_expire_reservations', array( 'ZPREP_Leftovers', 'cron_expire' ) );
add_action( 'zprep_billing_sync', array( 'ZPREP_Billing', 'run_approved_sync' ) );

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return; // degrade gracefully on a missing/older theme — never fatal.
		}
		zdz_app_file( ZPREP_DIR . 'includes/class-zprep-script-words.php' );
		zdz_app_file( ZPREP_DIR . 'includes/class-zprep-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( class_exists( 'ZPREP_App' ) ) {
					$apps[ ZPREP_APP_ID ] = new ZPREP_App();
				}
				return $apps;
			}
		);
	},
	20
);

