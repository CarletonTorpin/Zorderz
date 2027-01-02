<?php
/**
 * Module: Zorderz - Jobs
 * Description: Field-job engine and Projects hub for the Zorderz dashboard. Track your jobs to do and
 *   hand a job COMPONENT of a mixed order to a specialist as a separate, tracked
 *   sub-job — recorded in the app and (when a CRM is configured) as a child lead,
 *   and DELIBERATELY invisible on the customer's billing document. Two-party
 *   photo-gated completion, with a recorded single-party attestation path for a solo
 *   operator. Consumes the theme's crew-lead hierarchy (ZDZ_Hierarchy), party roster
 *   (ZDZ_Party), media store (ZDZ_User_Media) and geocoder (ZDZ_Media_Geocoder).
 * Version:     1.28.0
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
 * CORE-SERVICE BINDINGS
 *   - Item Engine : the business's catalog names the kinds of job, through
 *                   `zdz_default_job_component` (the default kind, else 'other'),
 *                   `zdz_job_components` (the list), `zdz_job_classify_component` and
 *                   `zdz_job_detect_brand`.
 *   - Flow        : every disposition is fired on `zdz_flow_disposition`.
 *   - On site     : `zdz_job_location_verified` decides whether a finish was at the
 *                   address; without it the phone's stated accuracy does. The theme
 *                   geocoder names the place.
 *   - Party       : worker roster + code resolution via ZDZ_Party.
 *   - Rules       : how long a finished job waits for its sign-off, how many finish photos
 *                   it needs and the like are settings (ZJOB_Rules).
 *
 * PUBLISHED FOR OTHER APPS (behind class_exists, so a missing jobs app degrades, never errors):
 *   ZJOB_Install_Date  for_leads, for_estimate_numbers, for_lead, for_project, pick, paper_line, is_scheduled,
 *                      visible_rows, reconcile_lead_refs, on_appointment_changed, on_appointment_deleted, flush_memo.
 *   ZJOB_Scope         for_user, can_see, sp_codes_for, code_for_new_job, scope_predicate, label, project_label.
 *   ZJOB_Project       (Zjob_Project) get, jobs_for, list_for, refresh_status, ensure_for_estimate.
 *   ZJOB_Project_Refs  get, put, project_for, for_project.
 *   ZJOB_Handoff       get, create, record_event, actor_can_manage, actor_can_schedule, actor_can_close,
 *                      user_can_hand_off, set_status, change_status, clear_schedule, is_scheduled, list_for.
 * Material orders (ZJOB_Project_Orders), the go sign for ordering (ZJOB_Order_Gate), supplier invoices matched by PO
 * (ZJOB_Supplier_Invoices), "Log a repair" (ZJOB_Repair_Log), the access-code vault consumer (ZJOB_Sealed) and the
 * notices through the platform's alert router (ZJOB_Accept_Notice) live beside them.
 *
 * SAFETY FLOOR: two-party photo-gated completion is preserved. A SOLO operator may
 * satisfy it with a RECORDED single-party attestation, raised to a distinct
 * assurance level (single_party_attested — never laundered into two_party) and
 * logged as a disposition.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZJOB_VERSION', '1.28.0' );
define( 'ZJOB_FILE', __FILE__ );
define( 'ZJOB_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZJOB_URL', plugin_dir_url( __FILE__ ) );
define( 'ZJOB_NONCE', 'zjob_nonce' );
define( 'ZJOB_APP_ID', 'jobs' );

/**
 * The chat/orchestrator handoff marker. Protocol tokens live in ONE constant,
 * referenced by the bridge and exposed via `zdz_job_markers` — never typed twice.
 */
if ( ! defined( 'ZJOB_MARKER' ) ) {
	define( 'ZJOB_MARKER', '[ZDZ_JOB_HANDOFF]' );
}

/**
 * Content-keyed asset version: module version + the file mtime, so a byte change to
 * a CSS/JS asset busts caches even within one version.
 */
function zjob_asset_ver( $rel ) {
	$abs   = ZJOB_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZJOB_VERSION . '.' . $mtime : ZJOB_VERSION;
}

/**
 * The default kind of job: the catalog's first kind (`zdz_default_job_component`), else 'other'.
 */
function zjob_default_component(): string {
	$c = sanitize_key( (string) apply_filters( 'zdz_default_job_component', 'other' ) );
	return $c !== '' ? $c : 'other';
}

/**
 * The kinds of job (key => label): the catalog's (`zdz_job_components`), else service and other.
 *
 * @return array<string,string>
 */
function zjob_components(): array {
	$default = array(
		'service' => __( 'Service', 'zorderz' ),
		'other'   => __( 'Other', 'zorderz' ),
	);
	$map = apply_filters( 'zdz_job_components', $default );
	if ( ! is_array( $map ) || empty( $map ) ) {
		return $default;
	}
	$out = array();
	foreach ( $map as $k => $v ) {
		$k = sanitize_key( (string) $k );
		if ( $k !== '' ) {
			$out[ $k ] = (string) $v;
		}
	}
	return $out ?: $default;
}

/** Friendly label for a component key (from the kind list; humanized fallback). */
function zjob_component_label( $key ): string {
	$key = sanitize_key( (string) $key );
	if ( $key === '' ) {
		return __( 'Job', 'zorderz' );
	}
	$map = zjob_components();
	if ( isset( $map[ $key ] ) ) {
		return $map[ $key ];
	}
	return ucwords( str_replace( array( '_', '-' ), ' ', $key ) );
}

// ── Load the classes that carry no theme-interface dependency ──────
// The dashboard-app class (class-zjob-app.php) implements the theme interface, so it
// is required later, inside after_setup_theme, once the theme has defined it.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-db.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-jobs.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-nutshell.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-crm.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-notify.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-scheduler.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-user-log.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-photos.php' );
// Who sets a job's time, and who asks for another one.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-set-time.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-ajax.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-chat-bridge.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-admin.php' );
// The published faces other apps use, the vault consumer and the notices.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-handoff.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-sealed.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-accept-notice.php' );

// Test Projects of a Privacy View account, and who they are for: every list and gate below asks it.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-pv-test.php' );
ZJOB_Project_PV_Test::init();

// The Flow substrate: work items, their log and their references.
zdz_app_file( ZJOB_DIR . 'includes/flow/class-zdz-ulid.php' );
zdz_app_file( ZJOB_DIR . 'includes/flow/class-zdz-flow-db.php' );
zdz_app_file( ZJOB_DIR . 'includes/flow/class-zdz-flow-refs.php' );
zdz_app_file( ZJOB_DIR . 'includes/flow/class-zdz-flow.php' );
// The job history substrate (events, notes, scope; self-booting schema).
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-scope.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-events.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-notes.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-job-history.php' );
// What a job hears before its visit (the shop is done, the customer said yes, the stage in the CRM), and the opened job.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-job-stage.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-lead-source.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-job-sheet.php' );
ZJOB_Job_Stage::init();
ZJOB_Lead_Source::init();
ZJOB_Job_Sheet::init();

// Projects (the estimate-shaped container over the Flow substrate; app-local).
// init() only registers filters/subscribers (guarded); it seeds nothing and is safe to
// call at load, before after_setup_theme, so the flow definition/namespaces/derive-state
// filters and the audit-seam subscriber are in place before any request touches Flow.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-signal.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-visibility.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-tile-grant.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-resolver.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-sweep.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-geo-backfill.php' );
// Kinds of project (the business's own list) and the people on a project, by step.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-types.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-people.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-installer-suggest.php' );
if ( class_exists( 'ZJOB_Project_People' ) ) {
	ZJOB_Project_People::init();
}
// What a Project points at; material orders and their go sign; supplier invoices; logged repairs; the Projects hub.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-refs.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-order-gate.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-orders.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-order-paper.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-pack.php' );
add_filter( 'zdz_identity_pack_consumers', array( 'ZJOB_Pack', 'register' ) );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-supplier-invoices.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-materials-desk.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-repair-log.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-privacy-view.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-projects-ajax.php' );
// Where a quote stands with its customer (asked of Estimates).
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-follow.php' );
// My next (each person's open steps) and the home tiles' counts read from it.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-my-next.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-next.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-my-counts.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-home-day.php' );   // the person's own jobs, on the day at the top of home
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-usual.php' );      // the hour, the length, and the addresses their own jobs say by themselves
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-book.php' );       // a visit that somebody who works alone books before there is an estimate
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-installed-counts.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-upcoming.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-homes.php' );
// The parts of an opened Project and of its card, each with a class and a script of its own.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-project-parts.php' );
ZJOB_Privacy_View::boot();
ZJOB_Sealed::boot();
ZJOB_Set_Time::boot();
ZJOB_Accept_Notice::init();
ZJOB_Order_Gate::init();
ZJOB_Project_Orders::init();
ZJOB_Order_Paper::init();
ZJOB_Supplier_Invoices::init();
ZJOB_Materials_Desk::init();
ZJOB_Repair_Log::init();
ZJOB_Projects_Ajax::init();
ZJOB_My_Next::init();
ZJOB_Admin_People::init();
ZJOB_My_Counts::init();
ZJOB_Home_Day::init();
ZJOB_Usual::init();
ZJOB_Book::init();
ZJOB_Installed_Counts::init();
ZJOB_Upcoming::init();
ZJOB_Project_Homes::init();
// The install-date resolver (the published boundary Prep and the Scheduler read), the appointment
// links, the visits behind them and the scheduling context handed to the Scheduler.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-install-date.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-appointment-link.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-visits.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-paperwork.php' ); // the day of the work, read out of the estimates and invoices kept here
ZJOB_Paperwork::init();
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-schedule-context.php' );
// What the Schedule's week board and booking sheet ask about Projects.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-board.php' );
ZJOB_Board::init();
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-dotplot-source.php' );   // what Dot Plot may show of jobs
// Photos on jobs and Projects: whose they are, which house each is of, who may see it; notes; the point a map link
// opens on; the houses worked at.
foreach ( array( 'project-locate', 'project-mine', 'photo-relevance', 'project-photos', 'project-media', 'media', 'photo-match', 'parcels', 'photo-places', 'installs', 'map-point', 'notes-anchor', 'marketing-photos' ) as $zjob_file ) {
	zdz_app_file( ZJOB_DIR . 'includes/class-zjob-' . $zjob_file . '.php' );
}
unset( $zjob_file );
ZJOB_Project_Locate::init();
ZJOB_Project_Photos::init();
ZJOB_Project_Media::init();
ZJOB_Media::init();
ZJOB_Parcels::init();
ZJOB_Photo_Places::init();
ZJOB_Installs::init();
ZJOB_Notes_Anchor::init();
ZJOB_Marketing_Photos::init();
// The Marketing side of Projects, and who gets the small Marketing card on the home screen.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-marketing.php' );
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-marketing-rules.php' );
ZJOB_Marketing::init();
ZJOB_Marketing_Rules::init();
// Homes where finished work could carry a yard sign, for the app that places the signs.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-sign-homes.php' );
ZJOB_Sign_Homes::init();
// "Service finished?", asked once after Done in the camera.
zdz_app_file( ZJOB_DIR . 'includes/class-zjob-ask-finished.php' );
ZJOB_Project_Parts::boot();
ZJOB_Ask_Finished::init();
if ( class_exists( 'Zjob_Project' ) && method_exists( 'Zjob_Project', 'init' ) ) {
	Zjob_Project::init();
}
if ( class_exists( 'Zjob_Install_Date' ) && method_exists( 'Zjob_Install_Date', 'init' ) ) {
	Zjob_Install_Date::init();
}
if ( class_exists( 'Zjob_Schedule_Context' ) && method_exists( 'Zjob_Schedule_Context', 'init' ) ) {
	Zjob_Schedule_Context::init();
}
if ( class_exists( 'Zjob_Geo_Backfill' ) && method_exists( 'Zjob_Geo_Backfill', 'init' ) ) {
	Zjob_Geo_Backfill::init();
}

/**
 * Activation (called by the zorderz-apps bundle activator via the manifest entry).
 * Creates/upgrades the tables and grants the tile to eligible users.
 */
function zjob_activate() {
	ZJOB_DB::install();
	if ( class_exists( 'ZJOB_Project_People' ) && method_exists( 'ZJOB_Project_People', 'install' ) ) {
		ZJOB_Project_People::install();
	}
	zjob_install_project_tables();
	zjob_install_photo_tables();
	ZJOB_Project_PV_Test::install();
	if ( class_exists( 'ZJOB_User_Log' ) && method_exists( 'ZJOB_User_Log', 'install' ) ) {
		ZJOB_User_Log::install();
	}
	zjob_grant_tile_to_all_eligible_users();

	if ( ! wp_next_scheduled( 'zjob_heartbeat' ) ) {
		wp_schedule_event( time() + 3600, 'hourly', 'zjob_heartbeat' );
	}
	if ( ! wp_next_scheduled( 'zjob_close_sweep' ) ) {
		wp_schedule_event( time() + 900, 'daily', 'zjob_close_sweep' );
	}

	update_option( 'zjob_db_version', ZJOB_DB::DB_VERSION );
}

/** The tables of material orders, supplier invoices, logged repairs, people's marks, where each Project stands, Projects kept apart from their home, and what happened to their invoices (dbDelta: safe to run again). */
function zjob_install_project_tables() {
	ZJOB_Project_Orders::install();
	ZJOB_Supplier_Invoices::install();
	ZJOB_Repair_Log::install();
	ZJOB_Project_Marks::install();
	ZJOB_Part_Stage::install();
	ZJOB_Part_Homes::install();
	ZJOB_Billing_History::install();
}

/** The tables of photos on jobs and Projects, of where Projects are and of property lots (dbDelta: safe to run again). */
function zjob_install_photo_tables() {
	ZJOB_Project_Locate::install();
	ZJOB_Project_Media::install();
	ZJOB_Media::install();
	ZJOB_Parcels::install();
	ZJOB_Photo_Places::install();
}

/** Deactivation — clear our scheduled events (data is preserved; tables are NOT dropped). */
function zjob_deactivate() {
	wp_clear_scheduled_hook( 'zjob_heartbeat' );
	wp_clear_scheduled_hook( 'zjob_close_sweep' );
	wp_clear_scheduled_hook( 'zjob_project_sweep' );
	wp_unschedule_hook( ZJOB_Job_Stage::HOOK );
	wp_clear_scheduled_hook( ZJOB_Project_Locate::HOOK );
	wp_clear_scheduled_hook( ZJOB_Photo_Places::HOOK );
	wp_clear_scheduled_hook( ZJOB_Billing_History::HOOK );
	wp_unschedule_hook( ZJOB_Ask_Finished::HOOK );
}

/**
 * Grant the Jobs tile and the Projects hub to every user with `zdz_access_app` (unless explicitly
 * denied; the Projects hub never to the shared device). Idempotent. See ZJOB_Tile_Grant.
 */
function zjob_grant_tile_to_all_eligible_users() {
	$users = get_users( array(
		'fields'     => array( 'ID' ),
		'capability' => 'zdz_access_app',
		'number'     => -1,
	) );
	foreach ( $users as $u ) {
		zjob_grant_tile_to_user( (int) $u->ID );
	}
}

/** Grant to one user. Hooked on wp_login so users created/promoted later also get the tiles. */
function zjob_grant_tile_to_user( $user_id ) {
	ZJOB_Tile_Grant::grant( (int) $user_id );
}

add_action( 'zdz_person_apps_set', 'zjob_grant_tile_to_user' ); // a new account, or a new role

/** For WordPress's "Delete Users" page (ZDZ_Leaving_Person): the jobs still open on this person. */
add_filter( 'zdz_person_open_work', function ( $lines, $user_id = 0 ) {
	global $wpdb;
	if ( class_exists( 'ZJOB_DB' ) ) {
		$n = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZJOB_DB::table() . " WHERE assigned_user_id = %d AND status IN ('open','in_progress','pending_close')", (int) $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table's name is ours
		if ( $n > 0 ) {
			/* translators: %d: how many */
			$lines[] = sprintf( _n( '%d open job', '%d open jobs', $n, 'zorderz' ), $n );
		}
	}
	return $lines;
}, 10, 2 );

add_action( 'wp_login', function ( $user_login, $user ) {
	if ( $user instanceof WP_User ) {
		zjob_grant_tile_to_user( $user->ID );
	}
}, 10, 2 );

/** Admin view (Tools -> Activity Log). Guarded so a theme-level owner can supersede. */
add_action( 'admin_menu', function () {
	if ( class_exists( 'ZJOB_User_Log' ) && method_exists( 'ZJOB_User_Log', 'admin_menu' ) ) {
		ZJOB_User_Log::admin_menu();
	}
} );

// ── Boot ───────────────────────────────────────────────────────────
add_action( 'plugins_loaded', function () {
	// Self-heal the schema on any file-overwrite / fresh copy that skipped activation.
	ZJOB_DB::maybe_upgrade();
	if ( ! ZJOB_Project_Orders::up_to_date() || ! ZJOB_Supplier_Invoices::ready() || ! ZJOB_Repair_Log::current() || ! ZJOB_Part_Homes::ready() || ! ZJOB_Project_Marks::ready() || ! ZJOB_Part_Stage::ready() || ! ZJOB_Billing_History::ready() ) {
		zjob_install_project_tables();
	}
	if ( ! ZJOB_Project_Locate::ready() || ! ZJOB_Project_Media::ready() || ! ZJOB_Media::ready() || ! ZJOB_Parcels::ready() || ! ZJOB_Photo_Places::ready() ) {
		zjob_install_photo_tables();
	}
	if ( ! ZJOB_Project_PV_Test::ready() ) {
		ZJOB_Project_PV_Test::install();
	}
	if ( ! ZJOB_Project_People::ready() ) {
		ZJOB_Project_People::install();
	}
	if ( class_exists( 'ZJOB_User_Log' ) && method_exists( 'ZJOB_User_Log', 'maybe_install' ) ) {
		ZJOB_User_Log::maybe_install();
	}

	if ( class_exists( 'ZJOB_Photos' ) ) {
		ZJOB_Photos::init();
	}
	ZJOB_AJAX::init();

	// The budgeted "every estimate is a Project" sweep: registers its 15-min schedule +
	// cron callback and self-heals the event if unscheduled. It NEVER unschedules itself.
	if ( class_exists( 'Zjob_Project_Sweep' ) ) {
		Zjob_Project_Sweep::init();
	}

	// Admin settings screen (Settings -> Zorderz Jobs), incl. the single-operator toggle.
	// Admin requests only; hooks admin_menu/admin_init so it must register before those fire.
	if ( is_admin() && class_exists( 'ZJOB_Admin' ) ) {
		new ZJOB_Admin();
		zdz_app_file( ZJOB_DIR . 'includes/class-zjob-order-forms-admin.php' );
		ZJOB_Order_Forms_Admin::init();
		zdz_app_file( ZJOB_DIR . 'includes/class-zjob-parcels-admin.php' );
		ZJOB_Parcels_Admin::init();
		zdz_app_file( ZJOB_DIR . 'includes/class-zjob-practice.php' );
		ZJOB_Practice::init();
	}

	// Publish the chat's verbs to the registry: handing a part of a job to somebody, and where a Project stands.
	add_filter( 'zdz_register_capabilities', function ( $caps ) {
		if ( class_exists( 'ZJOB_Chat_Bridge' ) ) {
			$caps['jobs.handoff'] = array(
				'callable'   => array( 'ZJOB_Chat_Bridge', 'handoff_from_chat' ),
				'descriptor' => ZJOB_Chat_Bridge::get_capability_descriptor(),
			);
			$caps['jobs.project_lookup'] = array(
				'callable'   => array( 'ZJOB_Chat_Bridge', 'project_lookup' ),
				'descriptor' => ZJOB_Chat_Bridge::project_lookup_descriptor(),
			);
		}
		return $caps;
	} );

	// Expose this module's marker token(s) to the chat engine via one map (never a
	// literal).
	add_filter( 'zdz_job_markers', function ( $markers ) {
		if ( ! is_array( $markers ) ) {
			$markers = array();
		}
		$markers['jobs.handoff'] = array(
			'token'      => ZJOB_MARKER,
			'deprecated' => array(),
		);
		return $markers;
	} );
}, 20 );

// ── Front-end nav + Estimates-app bridge injection ────────────────
add_action( 'wp_enqueue_scripts', function () {
	if ( ! is_user_logged_in() || ! is_front_page() ) {
		return;
	}
	// Depend on the theme app css/js so the nav markup + window.openApp() exist first.
	wp_enqueue_style(
		'zjob-nav',
		ZJOB_URL . 'assets/css/nav.css',
		array( 'zdz-app-css' ),
		zjob_asset_ver( 'assets/css/nav.css' )
	);
	wp_enqueue_script(
		'zjob-nav',
		ZJOB_URL . 'assets/js/nav.js',
		array( 'zdz-app-js' ),
		zjob_asset_ver( 'assets/js/nav.js' ),
		true
	);
	$uid      = get_current_user_id();
	$is_kiosk = class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid );
	wp_localize_script( 'zjob-nav', 'zjobNav', array(
		'canSeeJobs' => ! $is_kiosk && ( ! ZJOB_Privacy_View::on() || ZJOB_Privacy_View::open() ),
		'appId'      => ZJOB_APP_ID,
		'label'      => __( 'Jobs', 'zorderz' ),   // the bottom bar's word, in the site's language
	) );
	// Cross-app bridge so the Estimates app can call "create jobs from estimate lines".
	wp_localize_script( 'zjob-nav', 'zjob', array(
		'ajaxurl'    => admin_url( 'admin-ajax.php' ),
		'nonce'      => wp_create_nonce( ZJOB_NONCE ),
		'canHandoff' => class_exists( 'ZJOB_Jobs' ) && ! ZJOB_Privacy_View::on() && ZJOB_Jobs::user_can_hand_off( $uid ),
		'components' => function_exists( 'zjob_components' ) ? zjob_components() : array( 'other' => 'Other' ),
		'bookkeeping' => ZJOB_AJAX::bookkeeping_lines(),
		// One person runs everything: an estimate becomes one job, with its time, in one sheet (estimate-bridge.js).
		'solo'        => class_exists( 'ZJOB_Jobs' ) && ZJOB_Jobs::solo(),
		'me'          => $uid,
	) + ZJOB_Usual::learned( ZJOB_AJAX::usual_visit() ) );
	wp_enqueue_style(
		'zjob-estimate-bridge',
		ZJOB_URL . 'assets/css/estimate-bridge.css',
		array( 'zjob-nav' ),
		zjob_asset_ver( 'assets/css/estimate-bridge.css' )
	);
	wp_enqueue_script(
		'zjob-estimate-bridge',
		ZJOB_URL . 'assets/js/estimate-bridge.js',
		array( 'zjob-nav' ),
		zjob_asset_ver( 'assets/js/estimate-bridge.js' ),
		true
	);
	ZJOB_Ask_Finished::assets( $uid );
	ZJOB_Book::assets( (int) $uid );
}, 20 );

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action( 'after_setup_theme', function () {
	// ZJOB_App implements \Zorderz\Widget_App_Interface, so require it only once that
	// interface exists — degrade gracefully (never fatal) on a missing/older theme.
	if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
		return;
	}
	zdz_app_file( ZJOB_DIR . 'includes/class-zjob-app.php' );
	zdz_app_file( ZJOB_DIR . 'includes/class-zjob-projects-app.php' );
	zdz_app_file( ZJOB_DIR . 'includes/class-zjob-marketing-card.php' );
	add_filter( 'zdz_register_apps', function ( $apps ) {
		if ( class_exists( 'ZJOB_App' ) ) {
			$apps[ ZJOB_APP_ID ] = new ZJOB_App();
		}
		if ( class_exists( 'ZJOB_Projects_App' ) ) {
			$apps[ ZJOB_Projects_App::APP_ID ] = new ZJOB_Projects_App();
		}
		if ( class_exists( 'ZJOB_Marketing_Card' ) ) {
			$apps[ ZJOB_Marketing_Card::APP_ID ] = new ZJOB_Marketing_Card();
		}
		return $apps;
	} );
}, 20 );

// ── Crons ──────────────────────────────────────────────────────────
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'zjob_heartbeat' ) ) {
		wp_schedule_event( time() + 3600, 'hourly', 'zjob_heartbeat' );
	}
	if ( ! wp_next_scheduled( 'zjob_close_sweep' ) ) {
		wp_schedule_event( time() + 900, 'daily', 'zjob_close_sweep' );
	}
} );

add_action( 'zjob_heartbeat', function () {
	error_log( 'Zorderz Jobs ACTIVE - version ' . ZJOB_VERSION );
} );

/**
 * Daily auto-close sweep. Auto-closes any pending_close job whose (possibly extended)
 * close deadline has passed — as the SYSTEM, attributed and logged as a disposition
 * (job_auto_closed / assurance system_auto), retiring its CRM child lead the same
 * not-a-sale way a manual close does. The window is a configurable rule (default 60
 * days); the deadline can be pushed out with a written reason, so this only fires on
 * jobs nobody chose to keep open.
 */
add_action( 'zjob_close_sweep', function () {
	if ( ! class_exists( 'ZJOB_Jobs' ) ) {
		return;
	}
	$due = ZJOB_Jobs::due_for_auto_close( 50 );
	foreach ( $due as $row ) {
		$res = ZJOB_Jobs::close_job( (int) $row['id'], 0, true );
		if ( ! empty( $res['ok'] ) && class_exists( 'ZJOB_CRM' ) ) {
			ZJOB_CRM::provider()->close_child_lead( $row, 0, true );
		}
	}
	if ( ! empty( $due ) ) {
		error_log( sprintf( 'Zorderz Jobs: auto-close sweep closed %d job(s) past the %d-day window.', count( $due ), ZJOB_Jobs::close_max_days() ) );
	}
} );

/** The actions this app counts in the platform's Usage view (a number at most, never a name). */
add_filter( 'zdz_register_usage_actions', function ( $a ) {
	$a = is_array( $a ) ? $a : array();
	$a['jobs'] = array_merge( (array) ( $a['jobs'] ?? array() ), array(
		'order_started' => __( 'Started a material order', 'zorderz' ),
		'order_placed'  => __( 'Marked a material order ordered', 'zorderz' ),
		'repair_logged' => __( 'Logged a repair', 'zorderz' ),
		'project_marked_installed' => __( 'Marked a project\'s work finished', 'zorderz' ),
		'project_closed_out'       => __( 'Closed out a project', 'zorderz' ),
	) );
	return $a;
} );
