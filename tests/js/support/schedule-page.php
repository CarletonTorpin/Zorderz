<?php
/**
 * What the server hands the Schedule's page, for the page-script tests: `words` (the booking sheet's and the week
 * board's), `widget` (the calendar's HTML and what its script reads; `widget-no-invites`: with the box for email
 * addresses taken off; `widget-one`: for somebody who works alone) or `fields` (what each request of an account in
 * Privacy View may carry), from the app's own classes.
 * Run: php tests/js/support/schedule-page.php words
 */
error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', 'stderr' );
$root = dirname( __DIR__, 3 );
require $root . '/tests/bootstrap-unit.php';
defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );

/** Define what the bootstrap has not. */
$need = array(
	'register_activation_hook'   => static function () { return true; },
	'register_deactivation_hook' => static function () { return true; },
	'wp_enqueue_style'           => static function () { return true; },
	'wp_enqueue_script'          => static function () { return true; },
	'wp_script_is'               => static function () { return false; },
	'esc_html_e'                 => static function ( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'esc_attr_e'                 => static function ( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'esc_attr'                   => static function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'esc_html'                   => static function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); },
	'esc_js'                     => static function ( $s ) { return (string) $s; },
	'esc_url'                    => static function ( $s ) { return (string) $s; },
	'esc_url_raw'                => static function ( $s ) { return (string) $s; },
	'wp_parse_args'              => static function ( $a, $d = array() ) { return array_merge( (array) $d, (array) $a ); },
	'get_current_user_id'        => static function () { return (int) $GLOBALS['zdz_test_current_user']; },
	'admin_url'                  => static function ( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; },
	'rest_url'                   => static function ( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; },
	'wp_create_nonce'            => static function ( $a = -1 ) { return 'nonce'; },
	'wp_timezone_string'         => static function () { return 'America/New_York'; },
	// As WordPress does: a value at the top is text on the page, whatever it was here.
	'wp_localize_script'         => static function ( $handle, $name, $data ) {
		$GLOBALS['page'][ $name ] = array_map( static function ( $v ) { return is_scalar( $v ) ? (string) $v : $v; }, $data );
		return true;
	},
);
$GLOBALS['stand_ins'] = $need;
foreach ( array_keys( $need ) as $f ) {
	if ( ! function_exists( $f ) ) {
		eval( "function $f( ...\$a ) { return \$GLOBALS['stand_ins']['$f']( ...\$a ); }" ); // sentinel:allow a stand-in for each function named in the list above, never run against input
	}
}

require $root . '/zorderz-apps/apps/scheduler/app.php';
foreach ( array( 'settings', 'rest', 'appointments', 'visits', 'booking', 'pv-test', 'privacy-view', 'book-assets', 'editor', 'widget' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $f . '.php';
}
$GLOBALS['zdz_test_current_user'] = 3;
$GLOBALS['zdz_test_user_roles']   = array( 3 => array( 'zdz_tech' ) );
$GLOBALS['zdz_test_user_caps']    = array( 3 => array( 'zdz_access_app' ) );
$GLOBALS['page']                  = array();
if ( in_array( $argv[1] ?? '', array( 'widget', 'widget-no-invites', 'widget-one' ), true ) ) {
	if ( 'widget-one' === $argv[1] ) {
		/** What Jobs answers for somebody who works alone. */
		final class ZJOB_Book { // phpcs:ignore Generic.Classes.OpeningBraceSameLine, Universal.Files.SeparateFunctionsFromOO -- a stand-in
			public static function on( int $uid ): bool { return true; }
		}
	}
	if ( 'widget-no-invites' === $argv[1] ) {
		$GLOBALS['zdz_test_options'][ ZSCH_Editor::OPT_INVITES ] = 'no';
	}
	$html = ( new ZSCH_Widget() )->render_dashboard_widget( 3, 'inline' );
	echo json_encode( array( 'html' => $html, 'page' => $GLOBALS['page'] ) );
} elseif ( 'fields' === ( $argv[1] ?? '' ) ) {
	echo json_encode( ZSCH_Privacy_View::FIELDS );
} else {
	echo json_encode( ZSCH_Book_Assets::words() );
}
