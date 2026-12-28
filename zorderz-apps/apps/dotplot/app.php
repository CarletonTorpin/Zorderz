<?php
/**
 * Module: Zorderz - Dot Plot
 * Description: Rows are people or jobs, columns are days, and a dot is something that happened. What a dot can mean is
 *   named by the apps, each for the records it keeps, on the platform's register of report sources. A plot can be put
 *   together in a form or asked for in words, saved for the team, and put away again.
 * Version:     1.2.0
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
 * Its parts:
 *   ZDP_Access  who opens it, whose rows a person sees, and who sees marks about money
 *   ZDP_Marks   what a dot can mean (each app's class-*-dotplot-source.php), and how many there were by row and day
 *   ZDP_Rows    what a row is: people here, jobs in the Jobs app
 *   ZDP_Spec    what a plot is, checked field by field
 *   ZDP_Grid    a plot in, rows and dots out
 *   ZDP_Plots   the saved ones (table zdp_plots)
 *   ZDP_Ai      a sentence in, a proposed plot out (ZDZ_LLM_Road; the app holds no key)
 *
 * An event of the Flow outbox can be plotted too: a source with event types on the filter zdz_report_sources.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
require_once dirname( __DIR__, 2 ) . '/class-loader.php';

// ── Constants ──────────────────────────────────────────────────────
define( 'ZDP_VERSION', '1.2.0' );
define( 'ZDP_FILE', __FILE__ );
define( 'ZDP_DIR', plugin_dir_path( __FILE__ ) );
define( 'ZDP_URL', plugin_dir_url( __FILE__ ) );
define( 'ZDP_NONCE', 'zdp_nonce' );
define( 'ZDP_APP_ID', 'dotplot' );

/**
 * Content-keyed asset version: module version + file mtime, so a byte change to a CSS/JS asset
 * busts caches even within one version.
 */
function zdp_asset_ver( $rel ) {
	$abs   = ZDP_DIR . ltrim( (string) $rel, '/' );
	$mtime = @filemtime( $abs );
	return $mtime ? ZDP_VERSION . '.' . $mtime : ZDP_VERSION;
}

// ── Load the plumbing (this app OWNS its own require block) ─────────
// class-zdp-app.php implements the theme interface and is required later, inside
// after_setup_theme, once \Zorderz\Widget_App_Interface exists.
foreach ( array( 'db', 'access', 'marks', 'rows', 'spec', 'lock', 'grid', 'plots', 'ai', 'script-words', 'rest' ) as $zdp_part ) {
	zdz_app_file( ZDP_DIR . 'includes/class-zdp-' . $zdp_part . '.php' );
}
unset( $zdp_part );

/** Activation (called by the zorderz-apps bundle activator via the manifest entry): the table of saved plots. */
function zdp_activate() {
	ZDP_DB::install();
	update_option( 'zdp_version', ZDP_VERSION, false );
}
add_action( 'plugins_loaded', array( 'ZDP_DB', 'maybe_install' ), 20 ); // an app replaced by upload is not activated again

/** Deactivation: nothing is scheduled, and the saved plots stay. */
function zdp_deactivate() {}

// ── REST routes (zorderz/v1 via ZDZ_REST_NS) ───────────────────────
add_action( 'rest_api_init', array( 'ZDP_Rest', 'register_routes' ) );

// ── Dashboard app registration (theme interface — after_setup_theme) ──
add_action(
	'after_setup_theme',
	function () {
		if ( ! interface_exists( '\Zorderz\Widget_App_Interface' ) ) {
			return; // without the theme there is no app to register
		}
		zdz_app_file( ZDP_DIR . 'includes/class-zdp-app.php' );
		add_filter(
			'zdz_register_apps',
			function ( $apps ) {
				if ( class_exists( 'ZDP_App' ) ) {
					$apps[ ZDP_APP_ID ] = new ZDP_App();
				}
				return $apps;
			}
		);
	},
	20
);

