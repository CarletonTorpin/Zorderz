<?php
/**
 * Route Planner's trailer and yard-sign logs, wired in as WordPress runs them: with the real order of hooks.
 *
 *   - An install makes the tables; the account's own test tables only where that screen is there.
 *   - Every route is registered with a check of who may log, and none is open.
 *   - The page's first answer, the lists other apps ask for and the app grant all come through their own hooks.
 *   - The history is written by the watcher at its real place among the "query" filters, a write outside any route when the
 *     request ends, and the reading of a photo is told when its sign, or its whole drop, is undone.
 *   - The settings page draws and saves these settings, escapes what was typed, and keeps what it did not show.
 *   - Everything these logs call in another part of the app is there wherever that part is.
 *   - A card says what the place's own code says; the account in Privacy View is never told which person set it.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook.
 * Run: php tests/unit/test-route-planner-logs-wiring.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );
set_error_handler( function ( $no, $msg, $file, $line ) {
	if ( error_reporting() & $no ) {
		throw new ErrorException( $msg, 0, $no, $file, $line );
	}
	return true;
} );

/* Hooks as WordPress runs them: by priority, then in the order they were added. */
$GLOBALS['zdz_test_rpl_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['zdz_test_rpl_hooks'][ $hook ][ $priority ][] = array( $cb, $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['zdz_test_rpl_hooks'][ $hook ] ); }
function remove_all_filters( $hook ) { unset( $GLOBALS['zdz_test_rpl_hooks'][ $hook ] ); }
function apply_filters( $hook, $value = null, ...$more ) {
	$by = $GLOBALS['zdz_test_rpl_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			$value = call_user_func_array( $x[0], array_slice( array_merge( array( $value ), $more ), 0, $x[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$by = $GLOBALS['zdz_test_rpl_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			call_user_func_array( $x[0], array_slice( $args, 0, $x[1] ) );
		}
	}
}

/* What an install, a route and a settings page ask of WordPress. */
function dbDelta( $sql ) { $GLOBALS['zdz_test_rpl_tables'][] = preg_match( '/CREATE TABLE (\w+)/', $sql, $m ) ? $m[1] : '?'; }
function register_rest_route( $ns, $path, $args ) { $GLOBALS['zdz_test_rpl_routes'][ $ns . $path ] = isset( $args['callback'] ) ? array( $args ) : $args; }
function wp_script_is( $h, $what = '' ) { return 'zml-exifr' === $h; }
function wp_enqueue_script( $h, $src = '', $deps = array(), $v = '', $foot = false ) { $GLOBALS['zdz_test_rpl_scripts'][ $h ] = $deps; }
function wp_enqueue_style( $h, $src = '', $deps = array(), $v = '' ) { $GLOBALS['zdz_test_rpl_styles'][ $h ] = $deps; }
function wp_localize_script( ...$a ) {}
function wp_create_nonce( $a ) { return 'n'; }
function rest_url( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_nonce_field( $a, ...$more ) { echo '<input type="hidden" name="_wpnonce" value="' . $a . '">'; }
function add_settings_error( ...$a ) {}
function settings_errors( ...$a ) {}
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== $a ) { throw new RuntimeException( 'nonce' ); } return 1; }
function checked( $a, $b = true, $echo = true ) { if ( (string) $a === (string) $b ) { echo ' checked'; } }
function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : call_user_func( $cb, $v ); }
function wp_clear_scheduled_hook( $h ) {}
function wp_get_current_user() { return (object) array( 'ID' => (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ) ); }

require __DIR__ . '/../bootstrap-unit.php';
require __DIR__ . '/support/route-planner-logs.php';

$checks = 0;
$failed = 0;
function zdz_test_rpl_ok( $what, $is, $want = true ) {
	global $checks, $failed;
	$checks++;
	if ( $is !== $want ) {
		$failed++;
		echo 'FAILED: ' . $what . "\n  got:  " . json_encode( $is ) . "\n  want: " . json_encode( $want ) . "\n";
	}
}

/** The site as a request finds it. The app's own hooks are the ones it added as it loaded. */
function zdz_test_rpl_site() {
	ZDZ_Test_Rpl::open();
	foreach ( array_diff_key( $GLOBALS['zdz_test_filters'], array( 'query' => 1, 'zrp_default_settings' => 1, 'zrp_clean_settings' => 1 ) ) as $hook => $cb ) {
		remove_all_filters( $hook );
		add_filter( $hook, $cb, 10, 9 );
	}
}
zdz_test_rpl_site();
$ann   = ZDZ_Test_Rpl::ANN;
$owner = ZDZ_Test_Rpl::OWNER;

/* ── install ─────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpl_tables'] = array();
zrp_activate();
zdz_test_rpl_ok( 'an install makes the three tables', array_values( array_intersect( $GLOBALS['zdz_test_rpl_tables'], array( 'wp_zrp_placements', 'wp_zrp_signs', 'wp_zrp_events' ) ) ), array( 'wp_zrp_events', 'wp_zrp_placements', 'wp_zrp_signs' ) );
zdz_test_rpl_ok( 'and no table for a screen that is not there', in_array( 'wp_zrp_pv_signs', $GLOBALS['zdz_test_rpl_tables'], true ), class_exists( 'ZRP_Privacy_View' ) );
zdz_test_rpl_ok( 'the version kept is the one with the history', version_compare( get_option( 'zrp_db_version' ), ZRP_Events::DB, '>=' ) );

/* ── routes ──────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpl_routes'] = array();
ZRP_REST::init();
do_action( 'rest_api_init' );
$mkt = array_filter( $GLOBALS['zdz_test_rpl_routes'], function ( $k ) { return false !== strpos( $k, '/route-planner/mkt' ); }, ARRAY_FILTER_USE_KEY );
zdz_test_rpl_ok( 'the routes are registered', count( $mkt ) >= 11 );
foreach ( $mkt as $path => $list ) {
	foreach ( $list as $r ) {
		zdz_test_rpl_ok( "$path asks who may log", $r['permission_callback'], array( 'ZRP_Mkt', 'may_rest' ) );
		zdz_test_rpl_ok( "$path can be called", is_callable( $r['callback'] ) );
	}
}
foreach ( array( $ann => true, $owner => true, ZDZ_Test_Rpl::DEVICE => false, ZDZ_Test_Rpl::PV => false, 0 => false ) as $u => $may ) {
	ZDZ_Test_Rpl::be( $u );
	zdz_test_rpl_ok( "who may log: $u", call_user_func( $mkt['zorderz/v1/route-planner/mkt/log'][0]['permission_callback'] ), $may );
}

/* ── the hooks other apps use ────────────────────────────────────────────────── */

ZDZ_Test_Rpl::be( $ann );
$log  = $mkt['zorderz/v1/route-planner/mkt/log'][0]['callback'];
$made = $log( new ZDZ_Test_Rpl_Request( array( 'kind' => 'signs' ) ) )->get_data()['item'];
$mid  = ZDZ_Test_Rpl::photo( $ann, 40.0, -90.0 );
do_action( 'zcam_photo_for', $mid, ZRP_Mkt::cam( 'sign', 'p' . $made['id'] ), $ann, array( 'verdict' => 'camera' ) );
zdz_test_rpl_ok( 'a photo from the camera is linked', ZDZ_Test_Rpl::item( 1 )['count']['live'], 1 );
zdz_test_rpl_ok( 'Projects asks for the items', array_column( apply_filters( 'zdz_marketing_items', array(), $ann, array( 'days' => 30 ) ), 'key' ), array( 'signs:1' ) );
zdz_test_rpl_ok( 'and for the Log buttons', array_column( apply_filters( 'zdz_marketing_actions', array(), $ann ), 'key' ), array( 'trailer', 'signs' ) );
zdz_test_rpl_ok( 'and where one stood', apply_filters( 'zdz_marketing_where', null, $ann, 'signs:1' )['proof'], array( $mid ) );
zdz_test_rpl_ok( 'Notes asks what stands here', array_column( apply_filters( 'zdz_marketing_here', array(), array( 'lat' => 40.0, 'lng' => -90.0 ), '' ), 'key' ), array( 'signs:1' ) );
zdz_test_rpl_ok( 'Jobs asks whose Project a photo is', apply_filters( 'zjob_photo_projects', array(), array( $mid ) ), array( 'answered' => array( 'zdz-route-planner' ) ) );
zdz_test_rpl_ok( 'and which steps may be sent', in_array( 'signs_pickup', apply_filters( 'zdz_jobs_my_next_group_steps', array() ), true ) );
zdz_test_rpl_ok( 'and for the steps', is_array( apply_filters( 'zdz_jobs_my_next_groups', array(), $ann ) ) );
$boot = apply_filters( 'zrp_boot', array( 'vocab' => array() ), $ann );
zdz_test_rpl_ok( 'the page\'s first answer carries the panel', array( isset( $boot['vocab'] ), count( $boot['marketing']['list']['items'] ) ), array( true, 1 ) );
add_filter( 'zdz_marketing_where', function ( $x, $u, $key ) { return 'walk:1' === $key ? array( 'key' => $key, 'spans' => array( array( 'name' => 'x', 'at' => array( 40.0, -90.0, 50 ), 'from' => '2026-01-05 15:00:00', 'to' => '2026-01-05 17:00:00' ) ), 'never' => array() ) : $x; }, 20, 3 );
$GLOBALS['wpdb']->elsewhere( 'UPDATE wp_zrp_signs SET at_home = 1' );
zdz_test_rpl_ok( 'a home\'s photo is held back from any app\'s answer, last of all', apply_filters( 'zdz_marketing_where', null, $ann, 'walk:1' )['never'], array( $mid ) );

/* ── the history, at its real place among the filters ────────────────────────── */

zdz_test_rpl_ok( 'a route\'s and the camera\'s writes are kept', ZDZ_Test_Rpl::history(), array( "logged hand $ann 0 0", "sign_logged hand $ann 1 $mid" ) );
$told = array();
add_action( 'zdz_see_taken_back', function ( $m ) use ( &$told ) { $told[] = $m; } );
$undo = $mkt['zorderz/v1/route-planner/mkt/sign/(?P<sid>\d+)'][0]['callback'];
$undo( new ZDZ_Test_Rpl_Request( array( 'sid' => 1, 'act' => 'undo' ) ) );
zdz_test_rpl_ok( 'the reading of a photo is told when its sign is undone', $told, array( $mid ) );
$log( new ZDZ_Test_Rpl_Request( array( 'kind' => 'signs' ) ) );
$two = array( ZDZ_Test_Rpl::shoot( $ann, 2, 'sign', 40.0, -90.0 ), ZDZ_Test_Rpl::shoot( $ann, 2, 'sign', 40.001, -90.0 ) );
$told = array();
$mkt['zorderz/v1/route-planner/mkt/(?P<id>\d+)/undo'][0]['callback']( new ZDZ_Test_Rpl_Request( array( 'id' => 2 ) ) );
sort( $told );
zdz_test_rpl_ok( 'and of every sign when its whole drop is', $told, $two );
$GLOBALS['wpdb']->insert( ZRP_Mkt::t_place(), array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => $ann, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) );
$before = count( ZDZ_Test_Rpl::history() );
do_action( 'shutdown' );
zdz_test_rpl_ok( 'a write outside any route is kept when the request ends', array( $before, array_slice( ZDZ_Test_Rpl::history(), -1 ) ), array( count( ZDZ_Test_Rpl::history() ) - 1, array( "logged hand $ann 0 0" ) ) );
add_filter( 'query', function ( $sql ) { return 0 === strpos( $sql, 'UPDATE wp_zrp_placements SET state' ) ? '' : $sql; }, 2000 );
$GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 3 ) );
do_action( 'shutdown' );
zdz_test_rpl_ok( 'a write a later filter empties is not', count( ZDZ_Test_Rpl::history() ), $before + 1 );
unset( $GLOBALS['zdz_test_rpl_hooks']['query'][2000] );

/* ── the app grant, after the app's own ──────────────────────────────────────── */

zdz_test_rpl_ok( 'with no vehicles anywhere nobody gets the app this way', apply_filters( 'zdz_extra_allowed_apps', array(), ZDZ_Test_Rpl::BO ), array() );
add_filter( 'zdz_company_vehicles', function () { return array( ZDZ_Test_Rpl::vehicle( 'trailer_big', 'Big trailer' ) ); }, 10, 2 );
add_filter( 'zdz_person_can', function ( $x, $u ) { return array( 'can' => ZDZ_Test_Rpl::BO === $u, 'level' => 'can', 'why' => '' ); }, 10, 3 );
zdz_test_rpl_ok( 'whoever may take a trailer holds the app', array( apply_filters( 'zdz_extra_allowed_apps', array(), ZDZ_Test_Rpl::BO ), apply_filters( 'zdz_extra_allowed_apps', array(), $ann ) ), array( array( 'route-planner' ), array() ) );
remove_all_filters( 'zdz_company_vehicles' );
remove_all_filters( 'zdz_person_can' );

/* ── the page ────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpl_scripts'] = array();
$GLOBALS['zdz_test_rpl_styles']  = array();
zrp_enqueue_app( $ann );
zdz_test_rpl_ok( 'the panel loads before the app, with the photo reader Media brings', array( in_array( 'zrp-mkt', $GLOBALS['zdz_test_rpl_scripts']['zrp-app'], true ), $GLOBALS['zdz_test_rpl_scripts']['zrp-mkt'], isset( $GLOBALS['zdz_test_rpl_styles']['zrp-mkt'] ) ), array( true, array( 'zml-exifr' ), true ) );

/* ── settings ────────────────────────────────────────────────────────────────── */

function zdz_test_rpl_page( array $post ) {
	$_POST = $post;
	ob_start();
	zrp_admin_page();
	$_POST = array();
	return (string) ob_get_clean();
}
zdz_test_rpl_site();
ZDZ_Test_Rpl::be( $ann );
zdz_test_rpl_ok( 'only an administrator is shown the page', zdz_test_rpl_page( array() ), '' );
ZDZ_Test_Rpl::be( $owner );
$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['name'] = '<b>"Corner"</b>';
$GLOBALS['wpdb']->insert( 'wp_zrp_placements', array( 'kind' => 'signs', 'user_id' => 8, 'state' => 'out', 'jur' => 'ZZ', 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00' ) );
$GLOBALS['wpdb']->insert( 'wp_zrp_signs', array( 'placement_id' => 1, 'user_id' => 8, 'state' => 'missing', 'design' => 'corner', 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00' ) );
$html = zdz_test_rpl_page( array() );
foreach ( array( 'name="trailer_signs"', 'name="tr[big][name]"', 'name="tr_new[name]"', 'name="sd[corner][name]"', 'name="sd_new[name]"', 'name="sign_home_days"', 'name="zrp_places"', 'EX | Exampleton | Town of Exampleton', 'name="zrp_sign_replaced" value="corner"', 'not named yet: ZZ' ) as $has ) {
	zdz_test_rpl_ok( "the page shows $has", false !== strpos( $html, $has ) );
}
zdz_test_rpl_ok( 'what was typed is escaped', array( false !== strpos( $html, '&lt;b&gt;&quot;Corner&quot;&lt;/b&gt;' ), false !== strpos( $html, '<b>"Corner"' ) ), array( true, false ) );
$post = array(
	'zrp_save' => '1', '_wpnonce' => 'zrp_save', 'rehang_days' => '45', 'vocab_extra' => '', 'record' => '1',
	'trailer_signs' => "Deck repair\nFence painting", 'sign_home_days' => '7', 'sign_world_days' => '21',
	'tr_unit' => 'ft', 'tr' => array( 'big' => array( 'name' => 'Big trailer', 'length' => '21', 'active' => '1' ) ), 'tr_new' => array( 'name' => 'Box trailer' ),
	'sd_unit' => 'in', 'sd' => array( 'corner' => array( 'name' => 'Corner sign', 'w' => '12', 'h' => '24', 'active' => '1' ) ), 'sd_new' => array( 'name' => '' ),
	'zrp_places' => "ZZ | Northtown",
);
zdz_test_rpl_page( $post );
$s = zrp_get_settings();
zdz_test_rpl_ok( 'saved', array( $s['rehang_days'], ZRP_Mkt::promote(), $s['sign_home_days'], array_keys( ZRP_Mkt::trailers() ), ZRP_Mkt::trailers()['big']['length_ft'] ), array( 45, array( 'Deck repair', 'Fence painting' ), 7, array( 'big', 'demo', 'old', 'box_trailer' ), 21.0 ) );
zdz_test_rpl_ok( 'the designs and the places too', array( ZRP_Signs::designs()['corner']['h_in'], array_keys( ZRP_Signs::designs() ), zrp_trailer_jurisdictions() ), array( 24.0, array( 'corner', 'yard' ), array( 'ZZ' => array( 'name' => 'Northtown', 'search' => 'Northtown' ) ) ) );
zdz_test_rpl_page( array( 'zrp_save' => '1', '_wpnonce' => 'zrp_save', 'rehang_days' => '60' ) );
zdz_test_rpl_ok( 'a page drawn without these parts leaves them as they were', array( zrp_get_settings()['rehang_days'], ZRP_Mkt::promote(), count( ZRP_Mkt::trailers() ), count( ZRP_Signs::designs() ), zrp_get_settings()['sign_home_days'] ), array( 60, array( 'Deck repair', 'Fence painting' ), 4, 2, 7 ) );
$html = zdz_test_rpl_page( array( 'zrp_sign_replaced' => 'corner', '_wpnonce' => 'zrp_sign_replaced' ) );
zdz_test_rpl_ok( 'Replaced takes the sign off the count', array( false !== strpos( $html, 'Marked replaced. 0 still missing.' ), ZRP_Signs::stock( 'corner' )['missing'] ), array( true, 0 ) );
$shut = false;
try {
	ob_start();
	zdz_test_rpl_page( array( 'zrp_sign_replaced' => 'corner', '_wpnonce' => 'other' ) );
} catch ( RuntimeException $e ) {
	$shut = 'nonce' === $e->getMessage();
}
while ( ob_get_level() ) {
	ob_end_clean();
}
zdz_test_rpl_ok( 'and never without its own nonce', $shut );

/* ── the other parts of the app ──────────────────────────────────────────────── */

$parts = 0;
foreach ( array( 'mkt', 'signs', 'events', 'mkt-admin' ) as $file ) {
	$code = '';
	foreach ( token_get_all( (string) file_get_contents( __DIR__ . '/../../zorderz-apps/apps/route-planner/includes/class-zrp-' . $file . '.php' ) ) as $t ) {
		$code .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : $t[1] ) : $t;
	}
	preg_match_all( '/\b(ZRP_[A-Za-z_]+)::([A-Za-z_]+)(\(?)/', $code, $m, PREG_SET_ORDER );
	foreach ( array_unique( $m, SORT_REGULAR ) as $x ) {
		if ( class_exists( $x[1] ) ) {
			$parts++;
			zdz_test_rpl_ok( "$x[1]::$x[2] is there", '(' === $x[3] ? is_callable( array( $x[1], $x[2] ) ) : defined( "$x[1]::$x[2]" ) );
		}
	}
}
zdz_test_rpl_ok( 'and they were looked at', $parts > 30 );

/* ── what a place's own code says, on a card ─────────────────────────────────── */

if ( ! class_exists( 'ZRP_Rules' ) && ! class_exists( 'ZRP_Sign_Rules' ) ) {
	class ZRP_Rules {
		public static $rule = array();
		public static $read = array();
		public static function early( array $codes ) { self::$read = array_merge( self::$read, $codes ); }
		public static function effective( $jur ) { return self::$rule; }
		public static function line( array $e ) { return 'Trailers up to ' . $e['max_hours'] . ' h, ' . $e['by']; }
	}
	class ZRP_Sign_Rules {
		public static $rule = array();
		public static function ensure( $jur ) {}
		public static function effective( $jur ) { return self::$rule; }
		public static function line( array $e ) { return 'Signs at corners allowed, ' . $e['by']; }
		public static function fits( array $e, $area, $where, $measured ) { return array( $area <= 1, $area <= 1 ? 'fits' : 'too big' ); }
	}
	ZRP_Rules::$rule      = array( 'street' => 'allowed', 'overnight' => 'allowed', 'max_hours' => 72, 'stay_stated' => true, 'by' => 'set by OO', 'person' => array( 'by' => $owner, 'how' => 'set' ) );
	ZRP_Sign_Rules::$rule = array( 'corner' => 'allowed', 'corner_ok' => true, 'home_ok' => true, 'line' => 'Signs at corners allowed, confirmed by OO', 'home_line' => 'At a home, with the owner\'s OK', 'by' => 'confirmed by OO', 'person' => array( 'by' => $owner, 'how' => 'confirmed' ) );
	zdz_test_rpl_site();
	ZDZ_Test_Rpl::roads();
	add_filter( 'zdz_register_capabilities', $GLOBALS['zdz_test_filters']['zdz_register_capabilities'] );
	ZDZ_Capabilities::flush();
	ZDZ_Test_Rpl::log( $ann, 'trailer' );
	ZDZ_Test_Rpl::shoot( $ann, 1, 'trailer_start', 40.0005, -90.0001 );
	ZDZ_Test_Rpl::log( $ann, 'signs', array( 'design' => 'corner' ) );
	ZDZ_Test_Rpl::shoot( $ann, 2, 'sign', 40.0005, -90.0001 );
	$card = ZDZ_Test_Rpl::item( 1 );
	zdz_test_rpl_ok( 'a trailer stays as long as the place allows, and its card says the rule and who set it', array( ZRP_Mkt::get( 1 )['due_why'], $card['due_at'], $card['line'], ZRP_Rules::$read ), array( 'rule', '2026-01-08T16:00', 'Trailers up to 72 h, set by OO', array( 'EX' ) ) );
	zdz_test_rpl_ok( 'a sign\'s card says the rule at corners, and that its design is too big there', ZDZ_Test_Rpl::item( 2 )['rules'], array( array( 'jur' => 'EX', 'where' => 'corner', 'line' => 'Signs at corners allowed, confirmed by OO', 'fit' => 'too big', 'fits' => false, 'ok' => true ) ) );
	list( $trailer, $drop, $sign ) = array( ZRP_Mkt::get( 1 ), ZRP_Mkt::get( 2 ), ZRP_Mkt::sign( 1 ) );
	$GLOBALS['wpdb']->elsewhere( 'INSERT INTO wp_zrp_pv_signs SELECT * FROM wp_zrp_signs' );
	ZRP_Mkt::$pv = true;
	$said = array( ZRP_Mkt::shape( $trailer, ZDZ_Test_Rpl::PV, true )['line'], ZRP_Mkt::shape( $drop, ZDZ_Test_Rpl::PV, true )['rules'] );
	ZRP_Mkt::$pv = false;
	zdz_test_rpl_ok( 'the account in Privacy View is told the same rules as the team\'s, nobody named, no size of the business\'s signs', $said, array( 'Trailers up to 72 h, set by the team', array( array( 'jur' => 'EX', 'where' => 'corner', 'line' => 'Signs at corners allowed, confirmed by the team', 'fit' => '', 'fits' => true, 'ok' => true ) ) ) );
	ZRP_Sign_Rules::$rule = array( 'corner' => 'not_allowed', 'corner_ok' => false, 'line' => 'No signs at corners, read by Ai', 'person' => null ) + ZRP_Sign_Rules::$rule;
	zdz_test_rpl_ok( 'where no sign may stand it is said, never refused', array( ZDZ_Test_Rpl::item( 2 )['rules'][0]['line'], ZDZ_Test_Rpl::item( 2 )['count']['live'] ), array( 'No signs at corners, read by Ai Logged anyway: pick it up soon.', 1 ) );
}

echo ( $checks - $failed ) . " of $checks checks passed\n";
exit( $failed ? 1 : 0 );
