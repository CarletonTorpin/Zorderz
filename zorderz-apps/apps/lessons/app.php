<?php
/**
 * Module: Zorderz - Lessons
 * Description: Each person's own training page, one tap away. An administrator gives a person the
 *   address of their page (Zorderz, Lessons pages); that person gets the Lessons app, with one
 *   button that opens it. Someone with no page set does not have the app. Administrators see which
 *   pages are set.
 * Version:     1.0.0
 * Author:      Zorderz
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: zorderz
 * Requires PHP: 8.0
 *
 * This is a bundled app module (loaded by zorderz-apps.php), not a standalone plugin. It
 * registers with the theme through the `zdz_register_apps` filter on after_setup_theme and
 * declines cleanly when the theme is absent.
 *
 * WHAT IT KEEPS
 *   One address a person, in their user meta (ZLES_Pages). A page must be https and on a site the
 *   business uses: this one, the domains in its Business Profile, or one an administrator listed.
 *   A page may ask for a password of its own; nothing here stores, shows or sends one.
 *
 * Never on the shared device, and never for an account in Privacy View, whatever is saved for it.
 * Nobody has a page until an administrator sets one.
 *
 * @package Zorderz\Lessons
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

define( 'ZLES_VERSION', '1.0.0' );
define( 'ZLES_APP_ID', 'zdz-lessons' );
define( 'ZLES_DIR', plugin_dir_path( __FILE__ ) );

zdz_app_file( ZLES_DIR . 'includes/class-zles-pages.php' );
zdz_app_file( ZLES_DIR . 'includes/class-zles-admin.php' );

/** In an Identity Pack: rules.yml `lessons.allowed_hosts`. */
add_filter( 'zdz_identity_pack_consumers', array( 'ZLES_Pages', 'register_pack' ) );

/**
 * The app is given to exactly the people who have a page, through the platform's ADD-only per-person
 * grant: it comes after Safe Mode and the per-person deny list. Administrators have every app anyway.
 */
add_filter( 'zdz_extra_allowed_apps', 'zles_extra_allowed_apps', 10, 2 );
function zles_extra_allowed_apps( $apps, $user_id = 0 ) {
	$apps = is_array( $apps ) ? $apps : array();
	$uid  = is_object( $user_id ) ? (int) ( $user_id->ID ?? 0 ) : (int) $user_id;
	if ( ! in_array( ZLES_APP_ID, $apps, true ) && ZLES_Pages::may_open( $uid ) ) {
		$apps[] = ZLES_APP_ID;
	}
	return $apps;
}

ZLES_Admin::init();

/** The dashboard app (theme interface: after_setup_theme). */
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return; // degrade gracefully on a missing or older theme
		}
		zdz_app_file( ZLES_DIR . 'includes/class-zles-widget-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				$apps[ ZLES_APP_ID ] = new ZLES_Widget_App();
				return $apps;
			}
		);
	},
	20
);
