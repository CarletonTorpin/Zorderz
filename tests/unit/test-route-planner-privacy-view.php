<?php
/**
 * Route Planner for an account in Privacy View, as WordPress and the platform's own gate run it.
 *
 *   - Closed: the gate lets no request of this app by, the app refuses each itself, and the account has no card.
 *   - Open: ten requests, each exactly as its page sends it. One field, a file, the address or another method more: refused.
 *   - The app's own lock behind the gate, whatever the gate is told: every other request of the app, its settings page and
 *     every REST route, in any letters; and nobody else is touched by it.
 *   - The one handler: who asks, the page's nonce, the answer coded, plain words for a failure and nothing of what failed.
 *   - What reaches its screen: every reply passes the platform's last filter as it was sent, with the names of the
 *     business's places readable there and nowhere else.
 *   - The card is the panel and the account's own script: no map, no survey, no REST address, no name.
 *   - The switch is drawn and saved with the settings form, by whoever may change settings, with that form's nonce.
 *   - Its test logs reach its own lists and its administrator's; a place's rule names nobody.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook.
 * Run: php tests/unit/test-route-planner-privacy-view.php
 */

require __DIR__ . '/support/route-planner-hooks.php';

/** What a request ended with. */
class ZDZ_Test_Rpv_End extends Exception {
	public $status;
	public $body;
	public function __construct( $status, $body ) { parent::__construct( 'end' ); $this->status = $status; $this->body = $body; }
}
function wp_send_json_success( $data = null, $status = 200 ) { throw new ZDZ_Test_Rpv_End( $status ?: 200, $data ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new ZDZ_Test_Rpv_End( $status, $data ); }
function wp_die( $message = '', $title = '', $args = array() ) { throw new ZDZ_Test_Rpv_End( is_array( $args ) ? ( $args['response'] ?? 500 ) : 500, $message ); }
function wp_create_nonce( $a ) { return 'n-' . $a . '-' . get_current_user_id(); }
function check_ajax_referer( $a, $arg = false, $stop = true ) { return ( $_REQUEST[ $arg ] ?? '' ) === wp_create_nonce( $a ) ? 1 : false; }
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== wp_create_nonce( $a ) ) { throw new ZDZ_Test_Rpv_End( 403, 'nonce' ); } return 1; }
function wp_nonce_field( $a, ...$more ) { echo '<input type="hidden" name="_wpnonce" value="' . wp_create_nonce( $a ) . '">'; }
function add_settings_error( ...$a ) {}
function settings_errors( ...$a ) {}
function nocache_headers() { $GLOBALS['zdz_test_rpv_nocache'] = true; }
function wp_doing_ajax() { return ! empty( $GLOBALS['zdz_test_filters']['wp_doing_ajax'] ); }   // the request builder's switch
function wp_script_is( $h, $what = '' ) { return 'zdz-kit-js' === $h; }
function wp_enqueue_script( $h, $src = '', $deps = array(), $v = '', $foot = false ) { $GLOBALS['zdz_test_rpv_page'][ $h ] = array( basename( (string) $src ), $deps ); }
function wp_enqueue_style( $h, $src = '', $deps = array(), $v = '' ) { $GLOBALS['zdz_test_rpv_page'][ $h . ':css' ] = array( basename( (string) $src ), $deps ); }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['zdz_test_rpv_page'][ '=' . $name ] = $data; }
function rest_url( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function register_rest_route( $ns, $path, $args ) { $GLOBALS['zdz_test_rpv_routes'][] = '/' . $ns . $path; }
function dbDelta( $sql ) { $GLOBALS['zdz_test_rpv_tables'][] = preg_match( '/CREATE TABLE (\w+)/', $sql, $m ) ? $m[1] : '?'; }
function checked( $a, $b = true, $echo = true ) { if ( (string) $a === (string) $b ) { echo ' checked'; } }
function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : call_user_func( $cb, $v ); }
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id() ); }

require __DIR__ . '/../bootstrap-unit.php';
require __DIR__ . '/support/route-planner-logs.php';
require __DIR__ . '/support/privacy-view-gate-doubles.php';
require_once __DIR__ . '/../../zorderz/inc/interface-zdz-app.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-plugin-api.php';
zdz_test_rps_database();
do_action( 'after_setup_theme' );   // the app's card is registered here

$pv    = ZDZ_Test_Rpl::PV;
$owner = ZDZ_Test_Rpl::OWNER;
$ann   = ZDZ_Test_Rpl::ANN;
$ok    = 'zdz_test_rps_ok';
$ten   = ZRP_Privacy_View::FIELDS;
$apps  = apply_filters( 'zdz_register_apps', array() );
$card  = end( $apps );

$site = function ( $mode = 'on' ) use ( $owner ) {
	ZDZ_Test_Kpv_Request::reset();
	ZDZ_Test_Rpl::open();
	$GLOBALS['wpdb'] = new ZDZ_Test_Rps_DB( dirname( __DIR__, 2 ) );
	zdz_test_rps_take_hooks();
	$GLOBALS['zdz_test_options'][ ZRP_Privacy_View::MODE_OPTION ] = $mode;
	$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::DM_OPTION ]   = $owner;
	$GLOBALS['zdz_test_users'] = array( (object) array( 'ID' => $owner, 'display_name' => 'Olive Owner', 'user_login' => 'olive', 'roles' => array( 'administrator' ) ) );
	ZDZ_Test_Kpv_Request::set( 'staff', null );   // the team's names are read once a request
	ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
	ZDZ_Test_Rpl::be( ZDZ_Test_Rpl::PV );
};
/** Runs a request to its end: array( status, body ), or null when nothing ended it. */
$end = function ( callable $fn ) {
	try {
		$fn();
	} catch ( ZDZ_Test_Rpv_End $e ) {
		return array( (int) $e->status, $e->body );
	}
	return null;
};
$sent = function ( $action, array $fields = array() ) { return array( 'action' => $action, 'nonce' => wp_create_nonce( ZRP_Privacy_View::NONCE ) ) + $fields; };
/** admin-ajax.php for whoever is signed in: admin_init, then the action's own handlers. The platform's gate is asked apart. */
$ajax = function ( $action, array $fields = array(), array $o = array(), array $get = array(), array $files = array() ) use ( $end, $sent ) {
	ZDZ_Test_Kpv_Request::build( 'ajax', $get, $o['post'] ?? $sent( $action, $fields ), $o, $files );
	return $end( function () use ( $action ) {
		do_action( 'admin_init' );
		do_action( 'wp_ajax_' . $action );
	} );
};
$rows = function ( $t ) { return (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_' . $t ); };
$said = function ( $r ) { return is_array( $r ) ? array( $r[0], $r[1]['code'] ?? 'ok' ) : $r; };

/* ── an install ──────────────────────────────────────────────────────────────── */

$site();
$GLOBALS['zdz_test_rpv_tables'] = array();
zrp_activate();
$made = $GLOBALS['zdz_test_rpv_tables'];
$ok( 'an install makes the account\'s own two tables, and the one of questions', array_values( array_intersect( array( 'wp_zrp_pv_placements', 'wp_zrp_pv_signs', 'wp_zrp_asks' ), $made ) ), array( 'wp_zrp_pv_placements', 'wp_zrp_pv_signs', 'wp_zrp_asks' ) );
$ok( '... beside the team\'s', array_diff( array( 'wp_zrp_placements', 'wp_zrp_signs', 'wp_zrp_events' ), $made ), array() );
$ok( 'and the switch between them is as it was', ZRP_Mkt::$pv, false );
$ok( 'the version kept is one that has them', version_compare( get_option( 'zrp_db_version' ), ZRP_See::DB, '>=' ) );

/* ── closed ──────────────────────────────────────────────────────────────────── */

foreach ( array( 'off', '1', '' ) as $mode ) {
	$site( $mode );
	foreach ( array_keys( $ten ) as $a ) {
		$ok( "closed ($mode): the platform refuses $a", ZDZ_Test_Kpv_Request::hit( 'ajax', array(), $sent( $a ) ), "ajax:$a" );
		$ok( "... and so does the app", $said( $ajax( $a ) ), array( 403, 'zdz_privacy_view' ) );
	}
	$ok( 'closed: no card', $card->render_dashboard_widget( $pv ), null );
	$ok( 'closed: the app is not on its list of apps', ZDZ_Privacy_View::app_allowed( 'route-planner' ), false );
	$ok( 'closed: nothing on its administrator\'s list', apply_filters( 'zdz_marketing_items', array(), $owner, array() ), array() );
}

/* ── open: what the platform lets by ─────────────────────────────────────────── */

$site();
foreach ( $ten as $a => $fields ) {
	$all = array_fill_keys( $fields, '1' );
	$ok( "$a, as its page sends it", ZDZ_Test_Kpv_Request::hit( 'ajax', array(), $sent( $a, $all ) ), '' );
	foreach ( array( 'lat', 'lng', 'acc', 'user_id', 'page', 'option_page' ) as $extra ) {
		$ok( "$a with $extra", ZDZ_Test_Kpv_Request::hit( 'ajax', array(), $sent( $a, $all + array( $extra => '1' ) ) ), "ajax-field:$a:$extra" );
	}
	$ok( "$a by GET", ZDZ_Test_Kpv_Request::hit( 'ajax', $sent( $a, $all ) ), 'ajax-method:GET' );
	$ok( "$a with a word in the address", '' !== ZDZ_Test_Kpv_Request::hit( 'ajax', array( 'page' => 'x' ), $sent( $a, $all ) ) );
	$ok( "$a with a file", '' !== ZDZ_Test_Kpv_Request::hit( 'ajax', array(), $sent( $a, $all ), array(), array( 'photo' => array( 'name' => 'a.jpg' ) ) ) );
}
foreach ( array( 'zrp_codes_reveal', 'zrp_save', 'zrp_pv_everything' ) as $a ) {
	$ok( "$a stays refused by the platform", ZDZ_Test_Kpv_Request::hit( 'ajax', array(), $sent( $a ) ), "ajax:$a" );
}
$ok( 'its list of apps has this one', ZDZ_Privacy_View::app_allowed( 'route-planner' ) );
$ok( 'the settings page is not one of its screens', '' !== ZDZ_Test_Kpv_Request::hit( 'admin', array( 'page' => 'zrp-settings' ), array(), array( 'page' => 'admin.php', 'uri' => '/wp-admin/admin.php?page=zrp-settings' ) ) );

/* No REST route of the app, whoever adds one. */
$GLOBALS['zdz_test_rpv_routes'] = array();
ZRP_REST::init();
do_action( 'rest_api_init' );
$routes = array_unique( array_map( function ( $r ) { return preg_replace( '/\(\?P<\w+>[^)]*\)/', '1', $r ); }, $GLOBALS['zdz_test_rpv_routes'] ) );
$ok( 'this app has routes to refuse', count( $routes ) > 20 );
add_filter( 'zdz_privacy_view_allowed_rest', function ( $list ) use ( $routes ) { return array_merge( $list, $routes, array( '/zorderz/v1/route-planner-of-another/x' ) ); }, 50 );
class ZDZ_Test_Rpv_Request { private $r; public function __construct( $r ) { $this->r = $r; } public function get_route() { return $this->r; } }
foreach ( $routes as $r ) {
	foreach ( array( $r, strtoupper( $r ) ) as $way ) {
		$no = apply_filters( 'rest_pre_dispatch', null, null, new ZDZ_Test_Rpv_Request( $way ) );
		$ok( "$way is refused by the app", is_wp_error( $no ) ? array( $no->get_error_code(), $no->get_error_data()['status'] ) : $no, array( 'zdz_privacy_view', 403 ) );
	}
	$ok( "$r stays off the platform's list", ZDZ_Privacy_View::rest_allowed( $r, 'GET' ), false );
}
$ok( 'another route is not this app\'s to refuse', apply_filters( 'rest_pre_dispatch', 'as it was', null, new ZDZ_Test_Rpv_Request( '/zorderz/v1/notifications/unread-count' ) ), 'as it was' );
remove_all_filters( 'zdz_privacy_view_allowed_rest' );
add_filter( 'zdz_privacy_view_allowed_rest', array( 'ZRP_Privacy_View', 'allowed_rest' ), PHP_INT_MAX );
foreach ( array( $ann, $owner, 0 ) as $u ) {
	ZDZ_Test_Rpl::be( $u );
	$ok( "nobody else is touched by it: $u", apply_filters( 'rest_pre_dispatch', 'as it was', null, new ZDZ_Test_Rpv_Request( '/zorderz/v1/route-planner/mkt' ) ), 'as it was' );
}

/* ── the app's own lock, with no gate before it ──────────────────────────────── */

$site();
$no = array( 403, array( 'code' => 'zdz_privacy_view', 'message' => 'Not available in Privacy View.' ) );
foreach ( array( 'zrp_codes_reveal', 'ZRP_Save', 'zrp', 'zrp_pv_', 'zrp_pv_log2' ) as $a ) {
	$ok( "the app itself refuses $a", $ajax( $a ), $no );
}
foreach ( $ten as $a => $fields ) {
	$ok( "$a with a place", $ajax( $a, array( 'lat' => '40.0' ) ), $no );
	$ok( "$a by GET", $ajax( $a, array(), array( 'post' => array(), 'method' => 'GET' ), $sent( $a ) ), $no );
	$ok( "$a with a word in the address", $ajax( $a, array(), array(), array( 'uids' => '8' ) ), $no );
	$ok( "$a with a file", $ajax( $a, array(), array(), array(), array( 'photo' => array( 'name' => 'a.jpg' ) ) ), $no );
}
$ok( 'nothing was written by any of it', array( $rows( 'zrp_pv_placements' ), $rows( 'zrp_placements' ), $rows( 'zrp_events' ) ), array( 0, 0, 0 ) );
$ok( 'another app\'s request is not this app\'s to refuse', $ajax( 'zest_pv_list' ), null );
$page = function ( $slug ) use ( $end ) {
	ZDZ_Test_Kpv_Request::build( 'admin', array( 'page' => $slug ) );
	return $end( function () { do_action( 'admin_init' ); } );
};
foreach ( array( 'zrp-settings', 'ZRP-Settings', 'zrp-anything' ) as $slug ) {
	$ok( "its page $slug is closed", $page( $slug ), array( 403, 'Not available in Privacy View.' ) );
}
$ok( 'another page is not', $page( 'zdz-llm-usage' ), null );
foreach ( array( $ann, $owner ) as $u ) {
	ZDZ_Test_Rpl::be( $u );
	$ok( "a team member's settings page and requests go on: $u", array( $page( 'zrp-settings' ), $ajax( 'zrp_codes_reveal' ) ), array( null, null ) );
}

/* ── the handler ─────────────────────────────────────────────────────────────── */

$site();
ZDZ_Test_Rpl::set( 'trailer_signs', "Rug cleaning\nAsk Olive Owner" );
$GLOBALS['zdz_test_rpv_nocache'] = false;
$r = $ajax( 'zrp_pv_boot' );
$ok( 'its page starts', array( $r[0], $r[1]['pv'], $r[1]['camera'], $r[1]['list']['items'] ), array( 200, 1, 0, array() ) );
$ok( 'and is never kept by a browser', $GLOBALS['zdz_test_rpv_nocache'] );
$ok( 'what a colleague wrote comes coded, a town does not', array( strpos( json_encode( $r[1] ), 'Olive' ), $r[1]['promote'][0], $r[1]['cities'][0]['name'] ), array( false, 'Rug cleaning', 'Exampleton' ) );
ZDZ_Test_Kpv_Request::set( 'coder', null );
$ok( 'with nothing to code it, nothing a colleague wrote is shown', array_unique( $ajax( 'zrp_pv_boot' )[1]['promote'] ), array( '[not shown in Privacy View]' ) );
ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
$r = $ajax( 'zrp_pv_log', array( 'kind' => 'signs', 'city' => 'EX', 'promoting' => 'Rug cleaning', 'client' => 'abcdefgh12' ) );
$id = $r[1]['item']['id'];
$ok( 'it logs', array( $r[0], $r[1]['item']['title'], $rows( 'zrp_pv_placements' ), $rows( 'zrp_placements' ), $rows( 'zrp_events' ) ), array( 200, 'Test Customer yard signs', 1, 0, 0 ) );
$ok( 'a test photo', $ajax( 'zrp_pv_test_photo', array( 'id' => (string) $id, 'role' => 'sign' ) )[1]['item']['count']['live'], 1 );
$ok( 'a log that is not there', $said( $ajax( 'zrp_pv_one', array( 'id' => '99' ) ) ), array( 404, 'not_found' ) );
$ok( 'a kind that is not one', $said( $ajax( 'zrp_pv_log', array( 'kind' => 'balloon' ) ) ), array( 400, 'kind' ) );
$ok( 'a list where one word belongs is not read', $said( $ajax( 'zrp_pv_log', array( 'kind' => array( 'signs' ) ) ) ), array( 400, 'kind' ) );
$ok( 'an old page: reload it, and nothing is done', array( $said( $ajax( 'zrp_pv_remove', array(), array( 'post' => array( 'action' => 'zrp_pv_remove', 'nonce' => 'n-wp_rest-12', 'id' => (string) $id ) ) ) ), $rows( 'zrp_pv_placements' ) ), array( array( 403, 'nonce' ), 1 ) );
$ok( 'without a nonce the same', $said( $ajax( 'zrp_pv_remove', array(), array( 'post' => array( 'action' => 'zrp_pv_remove', 'id' => (string) $id ) ) ) ), array( 403, 'nonce' ) );
$GLOBALS['wpdb']->race = function ( $sql ) { if ( 0 === strpos( $sql, 'SELECT * FROM wp_zrp_pv_placements' ) ) { throw new RuntimeException( 'table wp_zrp_pv_placements is broken' ); } };
$r = $ajax( 'zrp_pv_list' );
$ok( 'a failure says only that it failed', $r, array( 500, array( 'code' => 'failed', 'message' => 'That did not go through. Try again.' ) ) );
$ok( '... and the team\'s tables are back in place', array( ZRP_Mkt::$pv, ZRP_Mkt::t_place() ), array( false, 'wp_zrp_placements' ) );
$GLOBALS['wpdb']->race = null;
foreach ( array( $owner, $ann, 0 ) as $u ) {
	ZDZ_Test_Rpl::be( $u );
	$ok( "nobody else is told more than that, with whatever nonce: $u", $said( $ajax( 'zrp_pv_list', array(), array( 'post' => array( 'action' => 'zrp_pv_list', 'nonce' => 'old' ) ) ) ), array( 403, 'not_account' ) );
	$ok( "only the account is answered: $u", array( $said( $ajax( 'zrp_pv_list' ) ), $said( $ajax( 'zrp_pv_log', array( 'kind' => 'signs' ) ) ), $rows( 'zrp_pv_placements' ) ), array( array( 403, 'not_account' ), array( 403, 'not_account' ), 1 ) );
}

/* ── what reaches its screen ─────────────────────────────────────────────────── */

/** A reply as the platform's last filter, which reads every answer the account is sent, leaves it. */
$filtered = function ( $data ) { return json_decode( ZDZ_Privacy_View::mask_response( json_encode( array( 'success' => true, 'data' => $data ), JSON_UNESCAPED_UNICODE ), 'application/json' ), true )['data']; };
$towns    = array( 'EX' => 'Exampleton', 'NT' => 'Northtown', 'SP' => 'Springfield', 'A1' => 'Fort Example', 'A2' => 'St. Example', 'A3' => "O'Example", 'A4' => 'Example-on-the-Hill', 'A5' => 'Exampleton (north side)', 'A6' => 'Upper Example under the Hill', 'A7' => 'Village of Sample Hills' );
$settle   = function () use ( $site, $towns ) {
	$site();
	$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = array_map( function ( $n ) { return array( 'name' => $n ); }, $towns );
	ZDZ_Privacy_View::flush();   // a new request reads the platform's lists again
	ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
};
$settle();
$got  = array();
$replies = array();
$step    = function ( $what, array $fields = array() ) use ( $ajax, $filtered, $ok, &$got, &$replies ) {
	$r         = $ajax( 'zrp_pv_' . $what, $fields );
	$replies[] = $r[1];
	$ok( "$what " . json_encode( $fields ) . ' reaches the screen as it was sent', $filtered( $r[1] ), json_decode( json_encode( $r[1] ), true ) );
	$got[ $what ] = true;
	return $r[1];
};
$ok( 'the list of places is the business\'s own', count( $step( 'boot' )['cities'] ), count( $towns ) );
$t = (string) $step( 'log', array( 'kind' => 'trailer', 'city' => 'A2' ) )['item']['id'];
$step( 'test_photo', array( 'id' => $t, 'role' => 'start' ) );
$step( 'pickup', array( 'id' => $t ) );
$d = (string) $step( 'log', array( 'kind' => 'signs', 'city' => 'A6' ) )['item']['id'];
$step( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) );
$x = $step( 'test_photo', array( 'id' => $d, 'role' => 'sign' ) )['item'];
$step( 'sign', array( 'sid' => (string) $x['signs'][0]['id'], 'act' => 'missing' ) );
$ok( 'a sign that was not there is not taken off the list too', $step( 'sign', array( 'sid' => (string) $x['signs'][0]['id'], 'act' => 'undo' ) )['code'], 'too_late' );
$step( 'change', array( 'id' => $d, 'city' => 'SP', 'promoting' => 'Lamp repair' ) );
$step( 'list' );
$step( 'one', array( 'id' => $d ) );
$step( 'one', array( 'id' => '99' ) );
$step( 'undo', array( 'id' => $t ) );
$step( 'remove', array( 'id' => $d ) );
$GLOBALS['wpdb']->race = function ( $sql ) { if ( 0 === strpos( $sql, 'SELECT * FROM wp_zrp_pv_placements' ) ) { throw new RuntimeException( 'broken' ); } };
$ok( 'and a failure is a sentence too', $step( 'list' )['code'], 'failed' );
$GLOBALS['wpdb']->race = null;
$say = array();
array_walk_recursive( $replies, function ( $v, $k ) use ( &$say ) {
	if ( in_array( $k, array( 'line', 'label', 'missing_what', 'note', 'hint', 'message' ), true ) && preg_match( "~\A[\p{L} ,.'&/()-]{3,60}\z~u", (string) $v ) && preg_match_all( '~\p{L}+~u', (string) $v ) > 1 && false === strpos( (string) $v, 'Test Customer' ) ) {
		$say[ $v ] = true;
	}
} );
$ok( 'every sentence of the app\'s own in them is one the platform was told of', array_values( array_diff( array_keys( $say ), ZRP_Privacy_View::app_phrases( array() ) ) ), array() );
$ok( 'and there were some', count( $say ) > 6 );
$ok( '... every one of the ten', array_diff( array_map( function ( $a ) { return substr( $a, 7 ); }, array_keys( $ten ) ), array_keys( $got ) ), array() );

$settle();
$ajax( 'zrp_pv_log', array( 'kind' => 'signs', 'city' => 'SP' ) );
$ajax( 'zrp_pv_test_photo', array( 'id' => '1', 'role' => 'sign' ) );
$ajax( 'zrp_pv_log', array( 'kind' => 'signs', 'city' => 'A1' ) );
$ajax( 'zrp_pv_test_photo', array( 'id' => '2', 'role' => 'sign' ) );
ZDZ_Test_Rpl::later( 40 * 86400 );
ZDZ_Test_Rpl::be( $pv );
ZDZ_Privacy_View::flush();
ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
ZDZ_Test_Kpv_Request::build( 'ajax', array(), array( 'action' => 'zjob_my_next', 'nonce' => 'n' ) );
$ok( 'in another app\'s request a town of one word is still what may be somebody\'s name', $filtered( array( 'city' => 'Springfield' ) ), array( 'city' => '[name]' ) );
$steps = apply_filters( 'zdz_jobs_my_next_groups', array(), $pv );
$ok( 'My next leaves such a town out, and nothing of a step is coded', array( array_column( $steps, 'why' ), $filtered( $steps ) ), array( array( 'Test Customer corner 1, Fort Example', 'Test Customer corner 1' ), json_decode( json_encode( $steps ), true ) ) );
$items = apply_filters( 'zdz_marketing_items_pv', array(), $pv, array() );
$ok( 'and so do Projects\' rows', array( array_column( $items, 'city' ), $filtered( $items ) ), array( array( 'Fort Example', '' ), json_decode( json_encode( $items ), true ) ) );
$ok( 'its administrator reads them all', array_column( apply_filters( 'zdz_marketing_items', array(), $owner, array() ), 'city' ), array( 'Fort Example', 'Springfield' ) );
ZDZ_Test_Rpl::be( $ann );
ZDZ_Test_Kpv_Request::build( 'ajax', array(), $sent( 'zrp_pv_boot' ) );
$ok( 'nobody else\'s request adds a word', apply_filters( 'zdz_privacy_view_words', array( 'words' => array( 'x' ), 'phrases' => array() ) ), array( 'words' => array( 'x' ), 'phrases' => array() ) );
$site( 'off' );
ZDZ_Test_Kpv_Request::build( 'ajax', array(), $sent( 'zrp_pv_boot' ) );
$ok( 'nor does the account\'s while it is closed', apply_filters( 'zdz_privacy_view_words', array() ), array() );

/* ── what other apps ask ─────────────────────────────────────────────────────── */

$site();
$ajax( 'zrp_pv_log', array( 'kind' => 'signs', 'city' => 'EX' ) );
$ajax( 'zrp_pv_test_photo', array( 'id' => '1', 'role' => 'sign' ) );

$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_pv_signs SET due_at = '2026-01-05 10:00:00'" );
$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_pv_placements SET due_at = '2026-01-05 10:00:00'" );
ZDZ_Test_Rpl::log( $ann, 'signs' );
$keys = function ( $hook, $u ) { return array_column( apply_filters( $hook, array(), $u, array() ), 'key' ); };
$ok( 'Projects asks for the account\'s, and for the team\'s', array( $keys( 'zdz_marketing_items_pv', $pv ), $keys( 'zdz_marketing_items', $pv ), $keys( 'zdz_marketing_items_pv', $ann ), $keys( 'zdz_marketing_items', $ann ) ), array( array( 'signs:1' ), array(), array(), array( 'signs:1' ) ) );
$ok( 'its administrator sees both, each under a key of its own', $keys( 'zdz_marketing_items', $owner ), array( 'signs:1', 'pvtest:1' ) );
$row = apply_filters( 'zdz_marketing_items', array(), $owner, array() )[1];
$ok( '... and can press nothing on the test', array( $row['open'], $row['next'], $row['mine'], $row['test'], $row['title'] ), array( null, null, false, 1, 'Test Customer yard signs' ) );
$ok( '... not among only his own', $keys( 'zdz_marketing_items', $owner ) === array_column( apply_filters( 'zdz_marketing_items', array(), $owner, array( 'mine' => 1 ) ), 'key' ), false );
$GLOBALS['zdz_test_options'][ ZDZ_Privacy_View::DM_OPTION ] = 0;
$ok( 'with nobody chosen, nobody but the account', $keys( 'zdz_marketing_items', $owner ), array( 'signs:1' ) );
$step = apply_filters( 'zdz_jobs_my_next_groups', array(), $pv );
$ok( 'My next has its step, which opens this app and never a camera', array( count( $step ), $step[0]['step'], $step[0]['label'], $step[0]['start'], $step[0]['project']['id'] ), array( 1, 'signs_pickup', 'Pick up Test Customer yard signs', array( 'app' => 'route-planner', 'options' => array( 'mkt' => 1, 'do' => 'pickup' ), 'label' => 'Start' ), '' ) );
$ok( 'and no Log button of the team\'s is offered to it', apply_filters( 'zdz_marketing_actions', array(), $pv ), array() );
$ok( 'nor where anything stood, nor what stands here', array( apply_filters( 'zdz_marketing_where', null, $pv, 'signs:1' ), apply_filters( 'zdz_marketing_here', array(), array( 'lat' => 40.0, 'lng' => -90.0 ), '' ) ), array( null, array() ) );

/* ── the card ────────────────────────────────────────────────────────────────── */

$site();
ZDZ_Test_Rpl::be( $ann );
$GLOBALS['zdz_test_rpv_page'] = array();
$html = (string) $card->render_dashboard_widget( $ann );
$ok( 'a team member has the app, and none of the account\'s page', array( isset( $GLOBALS['zdz_test_rpv_page']['zrp-app'] ), isset( $GLOBALS['zdz_test_rpv_page']['zrp-pv'] ) ), array( true, false ) );
ZDZ_Test_Rpl::be( $pv );
$GLOBALS['zdz_test_rpv_page'] = array();
$html = (string) $card->render_dashboard_widget( $pv );
$load = $GLOBALS['zdz_test_rpv_page'];
$ok( 'the account\'s card loads the panel and its own script', array_map( function ( $x ) { return $x[0]; }, array_filter( $load, function ( $k ) { return '=' !== $k[0]; }, ARRAY_FILTER_USE_KEY ) ), array( 'zrp-app:css' => 'app.css', 'zrp-mkt:css' => 'marketing.css', 'zrp-mkt' => 'marketing.js', 'zrp-pv' => 'pv.js' ) );
$ok( '... in order, with the kit', $load['zrp-pv'][1], array( 'zdz-kit-js', 'zrp-mkt' ) );
$ok( 'told three things', $load['=ZRP_PV'], array( 'ajax' => 'https://app.example.com/wp-admin/admin-ajax.php', 'nonce' => 'n-zrp_pv-' . $pv, 'fields' => $ten ) );
$ok( 'and nothing of REST, of a map or of a person anywhere on it', preg_match( '~wp-json|wp_rest|leaflet|Olive|Owner|' . preg_quote( 'zorderz/v1', '~' ) . '~i', $html . json_encode( $load ) ), 0 );
$ok( 'the element its script looks for', array( substr_count( $html, 'id="zrp-app"' ), substr_count( $html, 'data-zdz-ask="off"' ) ), array( 1, 1 ) );
$GLOBALS['zdz_test_user_roles'][ $pv ] = array( 'zdz_general' );
$ok( 'never on the shared device', $card->render_dashboard_widget( $pv ), null );
$GLOBALS['zdz_test_user_roles'][ $pv ] = array( 'administrator' );
add_filter( 'zdz_privacy_view_allowed_apps', function () { return array( 'projects' ); }, 99 );
$ok( 'nor where the platform has taken the app off its list', $card->render_dashboard_widget( $pv ), null );

/* ── the switch ──────────────────────────────────────────────────────────────── */

$site( 'off' );
$settings = function ( array $post = array() ) use ( $end ) {
	$_POST = $post;
	$html  = '';
	ob_start();
	$stop = $end( function () { zrp_admin_page(); } );
	$html = (string) ob_get_clean();
	$_POST = array();
	return $stop ? $stop : $html;
};
$mode = function () { return get_option( ZRP_Privacy_View::MODE_OPTION ); };
$form = function ( $value, array $more = array() ) { return $more + array( 'zrp_save' => '1', '_wpnonce' => wp_create_nonce( 'zrp_save' ), 'rehang_days' => '90', 'zrp_privacy_view_mode' => $value ); };
ZDZ_Test_Rpl::be( $owner );
$html = $settings();
$ok( 'the settings draw it, closed', array( substr_count( $html, 'name="zrp_privacy_view_mode"' ), substr_count( $html, '<option value="off" selected>' ), substr_count( $html, '<option value="on" selected>' ) ), array( 1, 1, 0 ) );
$html = $settings( $form( 'on' ) );
$ok( 'an administrator opens it', array( $mode(), substr_count( $html, '<option value="on" selected>' ) ), array( 'on', 1 ) );
$settings( array( 'zrp_save' => '1', '_wpnonce' => wp_create_nonce( 'zrp_save' ), 'rehang_days' => '60' ) );
$ok( 'a form without it leaves it', array( $mode(), zrp_get_settings()['rehang_days'] ), array( 'on', 60 ) );
$ok( 'a form with another nonce changes nothing', array( $settings( $form( 'off', array( '_wpnonce' => 'n-other-3' ) ) )[0], $mode() ), array( 403, 'on' ) );
foreach ( array( 'yes', '1', '' ) as $word ) {
	$settings( $form( 'on' ) );
	$settings( $form( $word ) );
	$ok( "anything but on is off: $word", $mode(), 'off' );
}
ZDZ_Test_Rpl::be( $ann );
$ok( 'nobody else can', array( $settings( $form( 'on' ) ), $mode() ), array( '', 'off' ) );
$_POST = $form( 'on' );
ZRP_Privacy_View::admin_posted( array() );
$_POST = array();
$ok( '... not by the hook either', $mode(), 'off' );

/* ── the other parts of the app ──────────────────────────────────────────────── */

$parts = 0;
foreach ( array( 'see', 'privacy-view' ) as $file ) {
	$code = '';
	foreach ( token_get_all( (string) file_get_contents( __DIR__ . '/../../zorderz-apps/apps/route-planner/includes/class-zrp-' . $file . '.php' ) ) as $t ) {
		$code .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : $t[1] ) : $t;
	}
	preg_match_all( '/\b(ZRP_[A-Za-z_]+)::([A-Za-z_]+)(\(?)/', $code, $m, PREG_SET_ORDER );
	foreach ( array_unique( $m, SORT_REGULAR ) as $x ) {
		if ( class_exists( $x[1] ) ) {
			$parts++;
			$ok( "$x[1]::$x[2] is there", '(' === $x[3] ? is_callable( array( $x[1], $x[2] ) ) : defined( "$x[1]::$x[2]" ) );
		}
	}
}
$ok( 'and they were looked at', $parts > 40 );

/* ── a place's rule names nobody ─────────────────────────────────────────────── */

if ( ! class_exists( 'ZRP_Rules' ) && ! class_exists( 'ZRP_Sign_Rules' ) ) {
	class ZRP_Rules {
		public static $asked = 0;
		public static function early( array $codes ) { self::$asked++; }
		public static function effective( $jur ) { return array( 'street' => 'not_allowed', 'overnight' => 'allowed', 'max_hours' => 72, 'stay_stated' => true, 'by' => 'set by OO', 'person' => array( 'by' => 3, 'how' => 'set' ) ); }
		public static function line( array $e ) { return 'Trailers up to ' . $e['max_hours'] . ' h, ' . $e['by'] . '.'; }
	}
	class ZRP_Sign_Rules {
		public static $asked = 0;
		public static function ensure( $jur ) { self::$asked++; }
		public static function effective( $jur ) { return array( 'corner' => 'allowed', 'corner_ok' => true, 'home_ok' => true, 'line' => 'Signs at corners allowed, confirmed by OO', 'home_line' => 'At a home', 'by' => 'confirmed by OO', 'person' => array( 'by' => 3, 'how' => 'confirmed' ) ); }
		public static function line( array $e ) { return 'Signs at corners allowed, ' . $e['by']; }
		public static function fits( array $e, $area, $where, $measured ) { return array( false, 'too big' ); }
	}
}
if ( property_exists( 'ZRP_Rules', 'asked' ) ) {
	$site();
	$t = $ajax( 'zrp_pv_log', array( 'kind' => 'trailer', 'city' => 'EX' ) )[1]['item']['id'];
	$t = $ajax( 'zrp_pv_test_photo', array( 'id' => (string) $t, 'role' => 'start' ) )[1]['item'];
	$ok( 'a test trailer is due by the place\'s rule, which is said as the team\'s', array( $t['due_at'], $t['line'] ), array( '2026-01-08T16:00', 'Trailers up to 72 h, set by the team. Logged anyway: move it soon.' ) );
	$d = $ajax( 'zrp_pv_log', array( 'kind' => 'signs', 'city' => 'EX' ) )[1]['item']['id'];
	$d = $ajax( 'zrp_pv_test_photo', array( 'id' => (string) $d, 'role' => 'sign' ) )[1]['item'];
	$ok( 'and so are its signs, with nothing of the business\'s own sizes', array( $d['rules'][0]['line'], $d['rules'][0]['fit'], $d['rules'][0]['fits'] ), array( 'Signs at corners allowed, confirmed by the team', '', true ) );
	$ok( 'no reading of a place\'s rules is started for a test', array( ZRP_Rules::$asked, ZRP_Sign_Rules::$asked ), array( 0, 0 ) );
}

zdz_test_rps_done();
