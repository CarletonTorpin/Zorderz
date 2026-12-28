<?php
/**
 * What the site answers to a conversation with "Park the trailer", from the app's own classes and the small county of
 * tests/unit/support/route-planner-trailer.php. The page's tests play these answers back, so what the page draws is what the
 * server sends.
 *
 * Standard input: a list of steps, [ { "tag": "ask1", "call": "ask", "body": {} }, ... ]. "$ask" in a body is the last search's
 * id. Calls: boot, ask, area, pick, rules; read (a place's rules are read now); forecast (down: true or false).
 * Run: echo '[{"tag":"boot","call":"boot"}]' | php tests/js/support/route-planner-trailer.php
 */
error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', 'stderr' );
$root = dirname( __DIR__, 3 );
require $root . '/tests/bootstrap-unit.php';
require $root . '/tests/unit/support/route-planner-trailer.php';

ZDZ_Test_Rpt::open();
ZDZ_Test_Rpl::set( 'trailer_spread_m', 800 );
ZDZ_Test_Rpt::read( 'EX' );
ZDZ_Test_Rpt::read( 'ST', array( 'street' => ZDZ_Test_Rpt::says( 'Section 10.40', 1, array( 'verdict' => 'not_allowed', 'says' => 'No mobile billboards.' ) ) ), 'Section 10.40 bans parking a mobile billboard on any street.', array( array( 'url' => 'https://rules.example.org/10.40', 'title' => 'Sampletown 10.40' ) ) );

$out = array();
$ask = '';
foreach ( (array) json_decode( (string) file_get_contents( 'php://stdin' ), true ) as $step ) {
	$body = (array) ( $step['body'] ?? array() );
	if ( '$ask' === ( $body['ask'] ?? '' ) ) {
		$body['ask'] = $ask;
	}
	switch ( $step['call'] ) {
		case 'boot':
			$r = ZRP_Trailer::filter_boot( array(), ZDZ_Test_Rpl::ANN )['trailer'];
			break;
		case 'rules':
			$r = ZRP_Rules::rest_get( new WP_REST_Request( $body ) )->get_data();
			break;
		case 'read':
			ZDZ_Test_Rpt::$router->script = ZDZ_Test_Rpt::answers();
			ZRP_Rules::run( $body['jur'] );
			$r = array();
			break;
		case 'forecast':
			unset( $GLOBALS['zdz_test_transients']['zrp_wx_down'] );
			ZDZ_Test_Rpt::forecast( empty( $body['down'] ) ? false : null );
			$r = array();
			break;
		default:
			$r = ZDZ_Test_Rpt::call( $step['call'], $body );
	}
	$ask                 = 'ask' === $step['call'] && is_array( $r ) ? (string) ( $r['ask'] ?? '' ) : $ask;
	$out[ $step['tag'] ] = is_wp_error( $r ) ? array( 'refused' => $r->get_error_data()['status'], 'code' => $r->get_error_code(), 'message' => $r->get_error_message() ) : $r;
}
echo json_encode( $out );
