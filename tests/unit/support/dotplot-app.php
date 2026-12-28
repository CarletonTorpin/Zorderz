<?php
/**
 * Dot Plot's classes and the few WordPress words they use, for its unit tests.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, (int) $d ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'ZDP_APP_ID' ) || define( 'ZDP_APP_ID', 'dotplot' );

$zdp_root = dirname( __DIR__, 3 );
foreach ( array( 'ZDZ_Report_Spec' => 'report-spec', 'ZDZ_Report_Sources' => 'report-sources', 'Zdz_Service_Breaker' => 'service-breaker' ) as $zdp_class => $zdp_file ) {
	if ( ! class_exists( $zdp_class ) ) {
		require_once $zdp_root . '/zorderz/inc/class-zdz-' . $zdp_file . '.php';
	}
}
foreach ( array( 'access', 'marks', 'rows', 'spec', 'lock', 'grid', 'ai' ) as $zdp_file ) {
	require_once $zdp_root . '/zorderz-apps/apps/dotplot/includes/class-zdp-' . $zdp_file . '.php';
}
unset( $zdp_root, $zdp_class, $zdp_file );
