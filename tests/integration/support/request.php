<?php
/**
 * One request to a test site, in a PHP process of its own, as a web server would run it. The integration bootstrap uses
 * it to install Zorderz and to update an older site, step by step, before the tests start.
 *
 *   php request.php <test library> <config file> <step> <answer file>
 *
 * Steps:
 *   install    The theme is made the active theme and a wp-admin page is opened; then the apps are activated, as the
 *              Plugins screen does it (their file is loaded and the activation hook is called, in one request).
 *   page       A wp-admin page of a site with both active.
 *   new-files  The same, after the files of both were replaced by another version's: every app's activation runs again.
 *   first-use  A page on which every table is asked for that is only made when something first needs it.
 *   fixture    No Zorderz yet: the tables, options and rows of an older version are put in the empty WordPress.
 *
 * The answer file holds { done, log, defined }: whether the request came to its end, every statement with its error and
 * warnings, and every table definition given to dbDelta() (ZDZ_DB_Watch). The step fixture adds { rows }: what the old
 * site has in its tables.
 *
 * @package Zorderz\Tests
 */

if ( 'cli' !== PHP_SAPI || 5 !== $argc ) {
	exit( 2 );
}
list( , $zdz_tests_dir, $zdz_config, $zdz_step, $zdz_answer ) = $argv;

define( 'WP_ADMIN', true );
define( 'DISABLE_WP_CRON', true );

require $zdz_config;
require_once $zdz_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/db-watch.php';
require_once __DIR__ . '/site.php';
require_once __DIR__ . '/old-site.php';

tests_reset__SERVER();
$_SERVER['REQUEST_URI'] = '/wp-admin/index.php';
$PHP_SELF               = '/wp-admin/index.php';
$_SERVER['PHP_SELF']    = $PHP_SELF;

$zdz_said = array( 'done' => false, 'log' => array(), 'defined' => array() );
register_shutdown_function(
	function () use ( &$zdz_said, $zdz_answer ) {
		if ( function_exists( 'remove_filter' ) ) {
			$zdz_said['log']     = ZDZ_DB_Watch::stop();
			$zdz_said['defined'] = ZDZ_DB_Watch::defined();
		}
		file_put_contents( $zdz_answer, json_encode( $zdz_said, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION ) );
	}
);

$zdz_load = array( 'install' => 'load_new_theme', 'fixture' => 'load_nothing' );
tests_add_filter( 'muplugins_loaded', array( 'ZDZ_Test_Site', $zdz_load[ $zdz_step ] ?? 'load' ) );
if ( 'new-files' === $zdz_step ) {
	tests_add_filter( 'muplugins_loaded', array( 'ZDZ_Test_Site', 'forget_the_apps_version' ), 1 );
}

require ABSPATH . 'wp-settings.php';

if ( 'fixture' === $zdz_step ) {
	$zdz_said['rows'] = ZDZ_Old_Site::put( (string) getenv( 'ZDZ_TEST_OLD_VERSION' ) );
} else {
	ZDZ_Test_Site::admin_page();
}
if ( 'install' === $zdz_step ) {
	ZDZ_Test_Site::activate_apps();
}
if ( 'first-use' === $zdz_step ) {
	ZDZ_Test_Site::use_everything_once();
}
$zdz_said['done'] = true;
