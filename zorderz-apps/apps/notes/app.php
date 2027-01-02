<?php
/**
 * Module: Zorderz - Notes
 * Description: Notes and reminders that know where, for whom and when. One box and Save: the app keeps who wrote it, when,
 *   and the job it is about, and shows a reminder on the person's Today list on the day it matters. "Just you" is the
 *   default; "Everyone on the job" puts it on the Project for whoever opens it. Reminders can be said in the ask bar in
 *   plain English ("remind me Friday to bring the long ladder to the Rivera job"). Nobody is ever sent a notice.
 * Version:     1.2.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It registers with the theme through
 * the `zdz_register_apps` filter on after_setup_theme and declines cleanly when the theme is absent.
 *
 * WHO HAS IT. The staff roles by default (sales, operator, shop, field) and the admin tier; a business that sets each
 * role's apps in its Identity Pack (org.yml) decides with that list; one person can always be denied it. Never the
 * shared device.
 *
 * WHAT IT ASKS OTHER APPS, each through a filter and each optional:
 *   Jobs                         zdz_notes_project, zdz_notes_project_candidates, zdz_notes_find_projects,
 *                                zdz_notes_at_project, zdz_notes_on_job_ids, zdz_notes_clean_for_project,
 *                                zdz_notes_project_words_to_code (ZNOTE_Notes, ZNOTE_Today, ZNOTE_Remind)
 *   Route Planner, Doorhangers   zdz_marketing_here, zdz_marketing_where, zdz_marketing_items (ZNOTE_Mkt)
 *   Charts                       zdz_charts_note_read (ZNOTE_Read), only when an administrator turns the reader on
 * With none of them, Notes is notes and dated reminders for yourself, and the phone is not asked where it is.
 *
 * WHAT IT GIVES OTHER APPS: the page object window.ZDZNotes (assets/js/notes.js): askRoute() for the ask bar, slot() and
 * mount() to draw "Notes" on a Project or on a marketing item's card.
 *
 * It has no chat verb and records no usage action: a "Just you" note is its writer's alone.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZNOTE_VERSION', '1.2.0' );
define( 'ZNOTE_APP_ID', 'zdz-notes' );
define( 'ZNOTE_NONCE', 'zdz_notes' );
define( 'ZNOTE_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZNOTE_URL', plugin_dir_url( __FILE__ ) );

zdz_app_file( ZNOTE_DIR . 'includes/class-znote-db.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-notes.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-mkt.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-today.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-pack.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-remind.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-alone.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-read.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-privacy-view.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-ajax.php' );
zdz_app_file( ZNOTE_DIR . 'includes/class-znote-settings.php' );

ZNOTE_Privacy_View::boot();   // as the file loads: the platform's gate asks before any app has started

/** A pack's voice.yml `notes` block writes the business's own words for reminders (ZNOTE_Pack). */
add_filter( 'zdz_identity_pack_consumers', array( 'ZNOTE_Pack', 'register' ) );

/** "Just you" notes stay out of the company's data file (ZNOTE_DB::export_rows). */
add_filter( 'zdz_export_table_rows', array( 'ZNOTE_DB', 'export_rows' ), 10, 2 );
add_filter( 'zdz_sealed_scan_sources', array( 'ZNOTE_DB', 'scan_sources' ), 15 );

/* -------------------------------------------------------------------------
 * Install, upgrade, the requests.
 * ---------------------------------------------------------------------- */

/** Activation (called by the bundle activator through the manifest): the tables. Nothing is seeded. */
function znote_activate() {
	ZNOTE_DB::install();
}

function znote_deactivate() {
	wp_clear_scheduled_hook( ZNOTE_Read::CRON );
}

add_action(
	'plugins_loaded',
	function () {
		ZNOTE_DB::maybe_install();   // an app replaced by upload is not re-activated
		ZNOTE_Ajax::init();
		ZNOTE_Alone::init();
		ZNOTE_Read::init();
		ZNOTE_Settings::init();
	},
	20
);

/* -------------------------------------------------------------------------
 * Who has it: everyone whose role's own list of apps holds Notes, through the platform's ADD-only per-person grant, so
 * people whose app list was written before Notes existed have it too. It comes after Safe Mode and the per-person deny
 * list, so an administrator can still take Notes away from one person.
 * ---------------------------------------------------------------------- */

add_filter( 'zdz_extra_allowed_apps', 'znote_extra_allowed_apps', 10, 2 );

function znote_extra_allowed_apps( $apps, $user_id = 0 ) {
	$apps = is_array( $apps ) ? $apps : array();
	$uid  = (int) $user_id;
	if ( $uid <= 0 || in_array( ZNOTE_APP_ID, $apps, true ) || ZNOTE_Notes::is_kiosk( $uid ) || ZNOTE_Notes::privacy_view( $uid ) ) {
		return $apps;
	}
	if ( ! class_exists( 'ZDZ_User_Roles' ) || ! method_exists( 'ZDZ_User_Roles', 'get_default_apps_for_role' ) ) {
		return $apps;
	}
	$u = get_userdata( $uid );
	foreach ( $u ? (array) $u->roles : array() as $role ) {
		$list = ZDZ_User_Roles::get_default_apps_for_role( (string) $role );
		if ( null === $list || in_array( ZNOTE_APP_ID, (array) $list, true ) ) {   // null: this role has every app
			$apps[] = ZNOTE_APP_ID;
			break;
		}
	}
	return $apps;
}

/* -------------------------------------------------------------------------
 * The home card and the page script.
 * ---------------------------------------------------------------------- */

add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return;   // degrade gracefully on a missing or older theme
		}
		zdz_app_file( ZNOTE_DIR . 'includes/class-znote-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				$apps[ ZNOTE_APP_ID ] = new ZNOTE_App();
				return $apps;
			}
		);
	},
	20
);

/**
 * The script and style wherever the app's shell is: the home card, the ask bar and an opened Project all use them. Only
 * for a person who has Notes.
 */
add_action( 'wp_enqueue_scripts', 'znote_enqueue', 20 );

function znote_enqueue() {
	if ( ! is_user_logged_in() || ( ! wp_script_is( 'zdz-app-js', 'enqueued' ) && ! wp_script_is( 'zdz-app-js', 'registered' ) ) ) {
		return;
	}
	$uid = get_current_user_id();
	if ( ! class_exists( 'ZNOTE_App' ) || ! ZNOTE_Notes::may_use( $uid ) ) {
		return;
	}
	$ver = function ( $rel ) {
		$m = @filemtime( ZNOTE_DIR . $rel );
		return $m ? ZNOTE_VERSION . '.' . $m : ZNOTE_VERSION;
	};
	$deps = array( 'zdz-app-js' );
	if ( wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' ) ) {
		$deps[] = 'zdz-kit-js';
	}
	wp_enqueue_style( 'znote-css', ZNOTE_URL . 'assets/css/notes.css', array( 'zdz-app-css' ), $ver( 'assets/css/notes.css' ) );
	wp_enqueue_script( 'znote-js', ZNOTE_URL . 'assets/js/notes.js', $deps, $ver( 'assets/js/notes.js' ), true );
	$pv = ZNOTE_Privacy_View::on( $uid );
	wp_localize_script(
		'znote-js',
		'znoteApp',
		array(
			'nonce'  => wp_create_nonce( ZNOTE_NONCE ),
			'max'    => (string) ZNOTE_Notes::MAX_LENGTH,
			'pv'     => $pv ? 'on' : 'off',
			'tell'   => ZNOTE_Notes::can_tell( get_current_user_id() ) ? 'on' : 'off', // can the people on a job be told of a note?
			'jobs'   => ZNOTE_Notes::jobs_answer() ? 'on' : 'off',                  // does an app answer for jobs?
			'place'  => ! $pv && ZNOTE_Notes::places_used() ? 'on' : 'off',         // is where a note is written of any use here?
			'alone'  => ZNOTE_Alone::on() ? 'on' : 'off',                           // nobody else is here: nothing to say about who sees a note
			'remind' => ZNOTE_Remind::for_js(),
			'i18n'   => ZNOTE_App::words(),
		)
	);
}
