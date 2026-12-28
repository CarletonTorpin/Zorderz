<?php
/**
 * Stock's widget as the app prints it, for stock-widget-screens.test.mjs: its markup and the data its script is given, as JSON.
 *
 *   php stock-widget.php <role>
 *
 * @package Zorderz\Tests
 */

$root = dirname( __DIR__, 3 );
require $root . '/tests/bootstrap-unit.php';
$out = array( 'html' => '', 'data' => array() );
if ( ! function_exists( 'wp_enqueue_style' ) ) {
	function wp_enqueue_style( ...$a ) {}
}
if ( ! function_exists( 'wp_enqueue_script' ) ) {
	function wp_enqueue_script( ...$a ) {}
}
if ( ! function_exists( 'wp_localize_script' ) ) {
	/** Like WordPress: a value of its own is sent as text ("1" and ""). */
	function wp_localize_script( $handle, $name, $data ) { $GLOBALS['out']['data'] = array_map( static function ( $v ) { return is_scalar( $v ) ? (string) $v : $v; }, $data ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $p = '' ) { return '/wp-admin/' . $p; }
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $a ) { return 'nonce'; }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = '' ) { echo esc_html( $s ); }
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $s, $d = '' ) { echo esc_attr( $s ); }
}
define( 'ZSTOCK_APP_ID', 'stock' );
define( 'ZSTOCK_NONCE', 'zstock_nonce' );
define( 'ZSTOCK_URL', '/stock/' );
define( 'ZSTOCK_VERSION', '1' );
function zstock_asset_ver( $rel ) { return '1'; }
require $root . '/zorderz/inc/interface-zdz-app.php';
require $root . '/zorderz/inc/class-zdz-user-roles.php';
foreach ( array( 'orders', 'access', 'app' ) as $one ) {
	require $root . '/zorderz-apps/apps/stock/includes/class-zstock-' . $one . '.php';
}
$GLOBALS['zdz_test_user_roles'][5] = array( (string) ( $argv[1] ?? 'zdz_tech' ) );
$out['html'] = (string) ( new ZSTOCK_App() )->render_dashboard_widget( 5 );
echo json_encode( $out );
