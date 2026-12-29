<?php
/**
 * Team Roles' doors: who may open the app, ask it, read it and change it, with the app's own entry file loaded and the
 * platform's real role, permission, crew and Privacy View classes.
 *
 *   - the card and every REST route: staff read, the admin tier changes, never the shared device;
 *   - a crew lead sees a crew member's row and history, without who may take which vehicle, and a page of that history is
 *     full even when the newest rows are vehicle marks;
 *   - an account in Privacy View: closed until an administrator opens the app; then its three requests with their nonce,
 *     and nothing else: no other request, no REST route in any case of letters, no settings page, no answer from the
 *     chat's roles.who_can. When the check itself fails, an account counts as one;
 *   - other apps get the vehicles and the answers through the two filters.
 *
 * Standalone (its own PHP process: it needs working hooks, and reply helpers that end a request).
 * Run: php tests/unit/test-team-roles-doors.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );

/* Working hooks, before the bootstrap's stand-ins. */
$GLOBALS['rl_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['rl_hooks'][ $hook ][ $priority ][] = array( $cb, $args );
	ksort( $GLOBALS['rl_hooks'][ $hook ] );
	return true;
}
function add_action( ...$a ) { return add_filter( ...$a ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	foreach ( $GLOBALS['rl_hooks'][ $hook ] ?? array() as $at ) {
		foreach ( $at as $h ) {
			$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, $h[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	foreach ( $GLOBALS['rl_hooks'][ $hook ] ?? array() as $at ) {
		foreach ( $at as $h ) {
			call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
		}
	}
}
require __DIR__ . '/../bootstrap-unit.php';

/** A request that ended: a JSON reply, or wp_die(). */
final class RL_End extends Exception {
	public $ok;
	public $data;
	public $status;
	public function __construct( $ok, $data, $status ) {
		parent::__construct( 'ended' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = (int) $status;
	}
}
function wp_send_json_success( $data = null, $status = 200 ) { throw new RL_End( true, $data, $status ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new RL_End( false, $data, $status ); }
function wp_die( $message = '', $title = '', $args = array() ) { throw new RL_End( null, $message, $args['response'] ?? 500 ); }
function check_ajax_referer( $action = -1, $arg = false, $die = true ) { return 'nonce-' . $action === ( $_POST[ $arg ] ?? '' ) ? 1 : false; }
function wp_create_nonce( $action = -1 ) { return 'nonce-' . $action; }
function wp_doing_ajax() { return ! empty( $GLOBALS['rl_ajax'] ); }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function get_user_meta( $uid, $key, $single = false ) {
	if ( ! empty( $GLOBALS['rl_meta_fails'] ) ) {
		throw new RuntimeException( 'the database is away' );
	}
	return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? '';
}
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $d = '', $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $GLOBALS['zdz_test_options'][ $k ] ?? $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
function wp_script_is( $h, $list = 'enqueued' ) { return true; }
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( ...$a ) { $GLOBALS['rl_scripts'][ $a[0] ] = (array) ( $a[2] ?? array() ); }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['rl_config'] = $data; }
function register_rest_route( $ns, $route, $args ) { $GLOBALS['rl_routes'][ $ns . $route ] = $args; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function rest_sanitize_boolean( $v ) { return in_array( $v, array( true, 1, '1', 'true' ), true ); }

const ALEX   = 61; // sales, leads a crew
const JORDAN = 62; // tech, in Alex's crew
const SAM    = 63; // tech
const RILEY  = 64; // the shared device
const CASEY  = 65; // owner
const ROBIN  = 67; // not on the team
const PV     = 70; // an account in Privacy View with an administrator's role
const MORGAN = 71;
const DEVIN  = 72;

$GLOBALS['zdz_test_user_roles'] = array( ALEX => array( 'zdz_sales' ), JORDAN => array( 'zdz_tech' ), SAM => array( 'zdz_tech' ), RILEY => array( 'zdz_general' ), CASEY => array( 'zdz_owner' ), ROBIN => array( 'subscriber' ), PV => array( 'administrator' ), MORGAN => array( 'zdz_operator' ), DEVIN => array( 'zdz_mfg' ) );
$GLOBALS['zdz_test_user_names'] = array( ALEX => 'Alex Example', JORDAN => 'Jordan Example', SAM => 'Sam Example', RILEY => 'Riley', CASEY => 'Casey Example', ROBIN => 'Robin', PV => 'Assistant', MORGAN => 'Morgan Example', DEVIN => 'Devin Example' );
$GLOBALS['zdz_test_users']      = array();
foreach ( $GLOBALS['zdz_test_user_roles'] as $id => $roles ) {
	$GLOBALS['zdz_test_users'][] = (object) array( 'ID' => $id, 'roles' => $roles, 'display_name' => $GLOBALS['zdz_test_user_names'][ $id ] );
}
$GLOBALS['zdz_test_user_meta'] = array(
	PV     => array( 'zdz_privacy_view' => '1' ),
	ALEX   => array( 'zdz_data_permissions' => array( 'lead_crew' => 'allow' ), 'zdz_crew_members' => array( JORDAN ) ),
	JORDAN => array( 'zdz_reports_to' => ALEX ),
);
$GLOBALS['zdz_test_options'] = array( 'zro_db_version' => '1.0.0' );

$root = dirname( __DIR__, 2 );
foreach ( array( 'user-roles', 'hierarchy', 'data-permissions', 'capabilities', 'privacy-view', 'plugin-api' ) as $c ) {
	require_once $root . '/zorderz/inc/class-zdz-' . $c . '.php';
}
require_once $root . '/zorderz/inc/interface-zdz-app.php';
require $root . '/zorderz-apps/apps/team-roles/app.php';

ZRO_DB::memory( true );
ZRO_Abilities::use_catalog( function () {
	return array( 'gadget' => array( 'id' => 'gadget', 'display_name' => 'Gadget', 'active' => true, 'sort_order' => 1, 'attributes' => array(), 'aliases' => array(), 'sellable' => 'standalone', 'parent_item_id' => '' ) );
} );

/* The card's settings for one person, in a process of its own (a page's script is set up once). */
if ( 'card' === ( $argv[1] ?? '' ) ) {
	update_option( 'zro_privacy_view_mode', $argv[3] ?? 'off' );
	do_action( 'after_setup_theme' );
	$html = apply_filters( 'zdz_register_apps', array() )['team-roles']->render_dashboard_widget( (int) $argv[2] );
	echo json_encode( array( 'html' => null === $html ? null : strlen( $html ), 'config' => $GLOBALS['rl_config'] ?? null, 'scripts' => $GLOBALS['rl_scripts'] ?? null ) );
	exit( 0 );
}

$pass = 0; $fail = 0;
function ok( bool $c, string $m, $why = null ): void {
	global $pass, $fail;
	if ( $c ) { $pass++; echo "  ok   $m\n"; } else { $fail++; echo "  FAIL $m" . ( null === $why ? '' : '   [' . substr( (string) json_encode( $why ), 0, 400 ) . ']' ) . "\n"; }
}
function as_user( int $uid ): void { $GLOBALS['zdz_test_current_user'] = $uid; }
function card( int $uid, string $mode = 'off' ): array {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' card ' . (int) $uid . ' ' . escapeshellarg( $mode );
	return (array) json_decode( (string) shell_exec( $cmd ), true ); // sentinel:allow runs this test file itself; every argument is escaped
}
/** One admin-ajax request: the app's lock (admin_init), then the handler WordPress would run. Null: nobody answered. */
function ajax( int $uid, array $post, string $method = 'POST', array $get = array(), array $files = array() ) {
	as_user( $uid );
	$_POST = $post; $_GET = $get; $_REQUEST = array_merge( $get, $post ); $_FILES = $files; $_SERVER['REQUEST_METHOD'] = $method;
	$GLOBALS['rl_ajax'] = true;
	try {
		do_action( 'admin_init' );
		do_action( 'wp_ajax_' . ( $_REQUEST['action'] ?? '' ) );
		return null;
	} catch ( RL_End $e ) {
		return $e;
	} finally {
		$GLOBALS['rl_ajax'] = false;
		$_POST = array(); $_GET = array(); $_REQUEST = array(); $_FILES = array();
	}
}
function rest( string $route ) {
	return new class( $route ) {
		private $r;
		public function __construct( $r ) { $this->r = $r; }
		public function get_route() { return $this->r; }
	};
}
function register_setting( ...$a ) { $GLOBALS['rl_settings'][ $a[1] ] = $a[2]; }

do_action( 'plugins_loaded' );
do_action( 'rest_api_init' );
$routes = $GLOBALS['rl_routes'];
$grid   = 'zorderz/v1/team-roles/grid';

$big   = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Big trailer', 'assigned_to' => JORDAN ), CASEY )['key'];
$small = ZRO_Vehicles::add( array( 'kind' => 'trailer', 'name' => 'Side trailer' ), CASEY )['key'];
$drive = ZRO_Vehicles::set_general( ZRO_Vehicles::GENERAL_ADD, CASEY );
ZRO_DB::set( ALEX, $drive, 'can', '', '', CASEY );

echo "== the REST routes\n";
ok( isset( $routes[ $grid ], $routes['zorderz/v1/team-roles/vehicle'], $routes['zorderz/v1/team-roles/vehicle/rule'] ), 'the routes are there', array_keys( $routes ) );
$who = array( 'staff' => array( ALEX, JORDAN, SAM ), 'admin' => array( CASEY ), 'nobody' => array( RILEY, ROBIN, PV, 0 ) );
foreach ( $routes as $path => $r ) {
	$reads = 'GET' === $r['methods'];
	$may   = function ( $uid ) use ( $r ) { as_user( $uid ); return (bool) call_user_func( $r['permission_callback'] ); };
	$right = array_filter( $who['admin'], $may ) === $who['admin'] && ! array_filter( $who['nobody'], $may ) && ( $reads ? array_filter( $who['staff'], $may ) === $who['staff'] : ! array_filter( $who['staff'], $may ) );
	ok( $right, ( $reads ? 'staff read ' : 'only the admin tier changes ' ) . $path );
}

echo "== a crew lead\n";
as_user( ALEX );
ZRO_DB::set( JORDAN, 'gadget__install', 'can', 'ladder partner', '', CASEY );
foreach ( array( 'can', 'cannot', 'can', 'cannot' ) as $level ) {
	ZRO_DB::set( JORDAN, 'vehicle:' . $small, $level, '', '', CASEY, 'grid', '', true );
}
$g    = ZRO_REST::grid( new WP_REST_Request() );
$jrow = array_values( array_filter( $g['people'], function ( $p ) { return JORDAN === $p['id']; } ) );
ok( 2 === count( $g['people'] ) && 'crew' === $g['scope'] && $jrow, 'sees the crew member\'s row', array_column( $g['people'], 'id' ) );
ok( array( ALEX ) === array_keys( (array) $g['vehicles']['may'] ), 'what each may take: their own only', array_keys( (array) $g['vehicles']['may'] ) );
ok( array( 'gadget__install' ) === array_keys( (array) ( $jrow[0]['cells'] ?? array() ) ), 'none of the crew member\'s vehicle marks, which would say who has which', $jrow[0]['cells'] ?? null );
$h = ZRO_REST::history( new WP_REST_Request( array( 'user' => JORDAN, 'limit' => 1 ) ) );
ok( ! is_wp_error( $h ) && array( 'Gadget · Install' ) === array_column( $h['rows'], 'ability' ) && false === $h['more'], 'a page of the crew member\'s history: full, though the four newest rows are vehicle marks', $h );
$h = ZRO_REST::history( new WP_REST_Request( array( 'user' => SAM ) ) );
ok( is_wp_error( $h ) && 'forbidden' === $h->get_error_code(), 'nobody outside the crew' );
as_user( JORDAN );
$h = ZRO_REST::history( new WP_REST_Request() );
ok( 5 === count( $h['rows'] ), 'the crew member reads their own vehicle marks', array_column( $h['rows'], 'ability' ) );
as_user( CASEY );
$h = ZRO_REST::history( new WP_REST_Request( array( 'user' => JORDAN, 'limit' => 2 ) ) );
ok( array( 'Side trailer', 'Side trailer' ) === array_column( $h['rows'], 'ability' ) && true === $h['more'], 'and so does an owner', $h['rows'] );

echo "== other apps\n";
$l = apply_filters( 'zdz_company_vehicles', null, array( 'kind' => 'trailer', 'for' => ALEX ) );
ok( array( false, true ) === array_column( $l, 'may' ) && false === strpos( json_encode( $l ), 'Jordan' ), 'zdz_company_vehicles: may and why for one person, naming nobody', $l );
ok( true === apply_filters( 'zdz_person_can', null, JORDAN, 'vehicle:' . $big )['can'] && false === apply_filters( 'zdz_person_can', null, SAM, 'vehicle:' . $big )['can'], 'zdz_person_can for a vehicle' );
ok( true === apply_filters( 'zdz_person_can', null, ALEX, 'drive_company_vehicle' )['can'], 'and for driving in general' );

echo "== the shared device and people outside the team\n";
ok( ! ZDZ_Plugin_API::user_can_access_app( RILEY, 'team-roles' ) && ! ZDZ_Plugin_API::user_can_access_app( ROBIN, 'team-roles' ) && ZDZ_Plugin_API::user_can_access_app( SAM, 'team-roles' ), 'staff hold the app; they do not' );
ok( null === card( RILEY )['html'] && null === card( ROBIN )['html'], 'no card' );
$c = card( SAM );
ok( $c['html'] > 0 && 'team-roles' === $c['config']['appId'] && 'zorderz/v1/team-roles/' === $c['config']['restPath'] && ! isset( $c['config']['pv'] ), 'a technician\'s card, over the REST routes', $c['config'] );
ok( in_array( 'zro-vehicles', $c['scripts']['zro-app'] ?? array(), true ), 'the page\'s script comes after the vehicles\' own', $c['scripts'] );

echo "== an account in Privacy View: closed\n";
$ask = array( 'action' => 'zro_pv_grid', 'nonce' => 'nonce-zro_pv' );
ok( null === card( PV )['html'], 'no card until an administrator opens the app' );
ok( ! ZDZ_Plugin_API::user_can_access_app( PV, 'team-roles' ), 'the platform does not list it, whatever the account\'s role' );
$r = ajax( PV, $ask );
ok( $r && false === $r->ok && 403 === $r->status && 'zdz_privacy_view' === $r->data['code'], 'its own request is refused too', $r );

echo "== opened\n";
do_action( 'admin_init' );
ok( isset( $GLOBALS['rl_settings']['zro_privacy_view_mode'] ) && 'off' === $GLOBALS['rl_settings']['zro_privacy_view_mode']['default'] && 'off' === call_user_func( $GLOBALS['rl_settings']['zro_privacy_view_mode']['sanitize_callback'], 'anything' ), 'the switch is a setting, off unless it says on' );
update_option( 'zro_privacy_view_mode', 'on' );
$c = card( PV, 'on' );
ok( $c['html'] > 0 && '1' === $c['config']['pv'] && 0 === $c['config']['userId'] && '' === $c['config']['isAdmin'] && ! isset( $c['config']['restPath'] ) && array_keys( ZRO_Privacy_View::FIELDS ) === array_keys( $c['config']['fields'] ), 'its card: three requests and their fields; no REST path, no id, no admin', $c['config'] );
$r = ajax( PV, $ask );
ok( $r && true === $r->ok && 1 === $r->data['pv'] && 'You' === $r->data['people'][0]['name'], 'the page', $r ? $r->data : null );
ok( $r && false === strpos( json_encode( $r->data ), 'Example' ), 'with no one\'s name in it' );
$r = ajax( PV, array( 'nonce' => 'nonce-old' ) + $ask );
ok( $r && 403 === $r->status && 'nonce' === $r->data['code'], 'a stale nonce: refused' );
$r = ajax( PV, $ask + array( 'user' => '61' ) );
ok( $r && 403 === $r->status && 'zdz_privacy_view' === $r->data['code'], 'one field more: refused before it is read' );
$r = ajax( PV, array(), 'GET', $ask );
ok( $r && 403 === $r->status, 'by GET: refused' );
$r = ajax( PV, $ask, 'POST', array(), array( 'photo' => array( 'name' => 'a.jpg' ) ) );
ok( $r && 403 === $r->status, 'with a file: refused' );
$r = ajax( PV, $ask, 'POST', array( 'for' => '61' ) );
ok( $r && 403 === $r->status, 'with something in the address: refused' );
foreach ( array( 'zro_cell', 'ZRO_ANYTHING', 'zro' ) as $a ) {
	$r = ajax( PV, array( 'action' => $a, 'nonce' => 'nonce-zro_pv' ) );
	ok( $r && 403 === $r->status && 'zdz_privacy_view' === $r->data['code'], "any other request of the app ($a): refused" );
}
ok( null === ajax( PV, array( 'action' => 'other_app_read' ) ), 'another app\'s request is not this lock\'s to refuse' );
ok( null === ajax( SAM, array( 'action' => 'zro_anything' ) ), 'nobody else\'s request is touched' );
foreach ( array( CASEY, SAM, 0 ) as $u ) {
	$r = ajax( $u, $ask );
	ok( $r && 403 === $r->status && 'not_account' === $r->data['code'], "the three answer such an account only: user $u is refused" );
}
$r = ajax( PV, array( 'action' => 'zro_pv_vehicle', 'nonce' => 'nonce-zro_pv', 'kind' => 'trailer', 'name' => 'event trailer', 'length_ft' => '20', 'on' => '1' ) );
ok( $r && true === $r->ok && 't1' === $r->data['test_vehicles'][0]['key'], 'a test vehicle of its own', $r ? $r->data : null );
$r = ajax( PV, array( 'action' => 'zro_pv_vehicle_remove', 'nonce' => 'nonce-zro_pv', 'vehicle' => $big ) );
ok( $r && false === $r->ok && 404 === $r->status && ZRO_Vehicles::get( $big ), 'never one of the company\'s' );
$r = ajax( PV, array( 'action' => 'zro_pv_vehicle', 'nonce' => 'nonce-zro_pv', 'name' => array( 'x' ) ) );
ok( $r && true === $r->ok && 'trailer' === $r->data['test_vehicles'][1]['bare'], 'a name that is no text is no name', $r ? $r->data : null );
ok( 2 === count( apply_filters( 'zro_pv_vehicles', null, PV ) ) && array() === apply_filters( 'zro_pv_vehicles', null, CASEY ), 'the Route Planner gets them for the account alone' );

echo "== nothing else of the app\n";
foreach ( array( '/zorderz/v1/team-roles/grid', '/ZORDERZ/v1/Team-Roles/cell', 'zorderz/v1/team-roles/vehicle/rule' ) as $path ) {
	as_user( PV );
	$e = apply_filters( 'rest_pre_dispatch', null, null, rest( $path ) );
	ok( is_wp_error( $e ) && 403 === $e->get_error_data()['status'], "$path: refused to it" );
	as_user( SAM );
	ok( null === apply_filters( 'rest_pre_dispatch', null, null, rest( $path ) ), 'and untouched for a technician' );
}
as_user( PV );
ok( null === apply_filters( 'rest_pre_dispatch', null, null, rest( '/zorderz/v1/consent' ) ), 'another route is not this lock\'s' );
as_user( PV );
$_GET = array( 'page' => 'zro-settings' );
$died = 0;
try { do_action( 'admin_init' ); } catch ( RL_End $e ) { $died = $e->status; }
ok( 403 === $died, 'the settings page: closed to it' );
as_user( CASEY );
$died = 0;
try { do_action( 'admin_init' ); } catch ( RL_End $e ) { $died = $e->status; }
ok( 0 === $died, 'and open to an owner' );
$_GET = array();
$verb = apply_filters( 'zdz_register_capabilities', array() )['roles.who_can'];
$say  = function ( $uid ) use ( $verb, $drive ) { return call_user_func( $verb['callback'], array( 'requesting_user_id' => $uid, 'ability' => $drive ) ); };
ok( empty( $say( PV )['success'] ) && false === strpos( json_encode( $say( PV ) ), 'Alex' ), 'the chat\'s roles.who_can gives it no names', $say( PV ) );
ok( false !== strpos( $say( SAM )['message'], 'Alex Example' ), 'and a technician gets the answer', $say( SAM ) );

echo "== when the check itself fails\n";
$GLOBALS['rl_meta_fails'] = true;
ok( true === zro_is_privacy_view( CASEY ) && ! zro_user_is_admin( CASEY ), 'an account counts as one in Privacy View, so it changes nothing' );
$GLOBALS['rl_meta_fails'] = false;
ok( false === zro_is_privacy_view( CASEY ) && zro_user_is_admin( CASEY ), 'and not when the check works' );

echo "\n$pass passed, $fail failed\n";
exit( $fail ? 1 : 0 );
