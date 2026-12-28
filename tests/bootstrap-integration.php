<?php
/**
 * Bootstrap for Zorderz INTEGRATION tests: what needs a real WordPress (roles, users, options) and a real database
 * ($wpdb). Requires the WordPress PHPUnit test library, installed by bin/install-wp-tests.sh (see the CI job
 * "integration").
 *
 * Zorderz is installed and loaded the way a site does it: the theme is made the active theme, the apps are activated in
 * a request of their own, and the tests run in a request with both active (support/site.php). Every statement of those
 * requests is kept, with its error and its warnings, for SchemaTest.
 *
 * On a developer's machine without a database server the library may point at a WordPress with the SQLite drop-in. A
 * test that needs MySQL or MariaDB then says so and skips itself; on a real server nothing is skipped.
 *
 *   WP_TESTS_DIR                     the test library (default: <temp>/wordpress-tests-lib)
 *   WP_TESTS_PHPUNIT_POLYFILLS_PATH  Yoast's PHPUnit Polyfills (default: vendor/yoast/phpunit-polyfills)
 *
 * @package Zorderz\Tests
 */

// Load Composer's autoloader so the Yoast PHPUnit Polyfills library (which the WordPress test
// bootstrap requires) is available before we hand off to the WP Core bootstrap. Also point WP
// at the Polyfills explicitly, so it is found whether or not autoloading has already run.
$_zdz_autoload = dirname( __DIR__ ) . '/vendor/autoload.php';
if ( file_exists( $_zdz_autoload ) ) {
	require_once $_zdz_autoload;
}
if ( ! defined( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' ) ) {
	$_zdz_polyfills = getenv( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH' );
	define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', $_zdz_polyfills ? $_zdz_polyfills : dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );
}

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir ) {
	$_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

$_zdz_config = defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ? WP_TESTS_CONFIG_FILE_PATH : $_tests_dir . '/wp-tests-config.php';

require_once $_tests_dir . '/includes/functions.php';
require_once __DIR__ . '/integration/support/db-watch.php';
require_once __DIR__ . '/integration/support/site.php';
require_once __DIR__ . '/integration/support/old-site.php';

// The site: an empty WordPress, Zorderz installed on it, and its first requests. Beside it, a site of each older version
// there is a fixture for, updated by putting today's files over it.
ZDZ_Test_Site::make( $_tests_dir, $_zdz_config );
foreach ( ZDZ_Old_Site::versions() as $_zdz_version ) {
	ZDZ_Test_Site::make_old( $_tests_dir, $_zdz_config, $_zdz_version );
}

// This process is that site's next request.
putenv( 'WP_TESTS_SKIP_INSTALL=1' );
tests_add_filter( 'muplugins_loaded', array( 'ZDZ_Test_Site', 'load' ) );

require $_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/integration/support/case.php';

// On a server this site was moved: WordPress connects with another collation than the tables have. A statement that lets the
// connection's collation in (CAST( id AS CHAR ) beside a text column) is refused there, and here.
if ( ! ZDZ_DB_Watch::is_sqlite() ) {
	$GLOBALS['wpdb']->collate = ZDZ_Old_Site::CAME_WITH; // each test class connects again with it
}
