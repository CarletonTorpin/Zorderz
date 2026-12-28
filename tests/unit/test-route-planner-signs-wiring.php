<?php
/**
 * Route Planner's zones, bookings and Place yard signs, wired in as WordPress runs them: with the real order of hooks.
 *
 *   - An install makes their tables.
 *   - Every route is registered with a check of who may, and none is open: never the shared device, Privacy View or a visitor.
 *   - What this app calls of itself in these parts is there, with and without Park the trailer's search beside them.
 *   - The settings page draws what is there, saves what it showed, escapes what was typed and does nothing without its nonce.
 *   - An Identity Pack is told of the spacing.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook. It runs with the trailer's
 * search on the site or without it, and checks what each site has.
 * Run: php tests/unit/test-route-planner-signs-wiring.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );
set_error_handler( function ( $no, $msg, $file, $line ) {
	if ( error_reporting() & $no ) {
		throw new ErrorException( $msg, 0, $no, $file, $line );
	}
	return true;
} );

/* Hooks as WordPress runs them: by priority, then in the order they were added. */
$GLOBALS['zdz_test_rps_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['zdz_test_rps_hooks'][ $hook ][ $priority ][] = array( $cb, $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['zdz_test_rps_hooks'][ $hook ] ); }
function remove_all_filters( $hook ) { unset( $GLOBALS['zdz_test_rps_hooks'][ $hook ] ); }
function apply_filters( $hook, $value = null, ...$more ) {
	$by = $GLOBALS['zdz_test_rps_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			$value = call_user_func_array( $x[0], array_slice( array_merge( array( $value ), $more ), 0, $x[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$by = $GLOBALS['zdz_test_rps_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			call_user_func_array( $x[0], array_slice( $args, 0, $x[1] ) );
		}
	}
}

/* What an install, a route and a settings page ask of WordPress. */
function dbDelta( $sql ) { $GLOBALS['zdz_test_rps_tables'][] = preg_match( '/CREATE TABLE (\w+)/', $sql, $m ) ? $m[1] : '?'; }
function register_rest_route( $ns, $path, $args ) { foreach ( isset( $args['callback'] ) ? array( $args ) : $args as $a ) { $GLOBALS['zdz_test_rps_routes'][] = array( 'path' => $ns . $path ) + $a; } }
function wp_script_is( $h, $what = '' ) { return false; }
function wp_enqueue_script( $h, $src = '', $deps = array(), $v = '', $foot = false ) { $GLOBALS['zdz_test_rps_scripts'][ $h ] = $deps; }
function wp_enqueue_style( $h, $src = '', $deps = array(), $v = '' ) { $GLOBALS['zdz_test_rps_styles'][ $h ] = $deps; }
function wp_localize_script( ...$a ) {}
function wp_create_nonce( $a ) { return 'n'; }
function rest_url( $p = '' ) { return 'https://app.example.com/wp-json/' . $p; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_nonce_field( $a, ...$more ) { echo '<input type="hidden" name="_wpnonce" value="' . $a . '">'; }
function add_settings_error( ...$a ) {}
function settings_errors( ...$a ) {}
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== $a ) { throw new RuntimeException( 'nonce' ); } return 1; }
function checked( $a, $b = true, $echo = true ) { if ( (string) $a === (string) $b ) { echo ' checked'; } }
function selected( $a, $b = true, $echo = true ) { if ( (string) $a === (string) $b ) { echo ' selected'; } }
function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : call_user_func( $cb, $v ); }
function wp_clear_scheduled_hook( $h ) {}
function wp_next_scheduled( $h, $args = array() ) { return false; }
function wp_schedule_event( ...$a ) { return true; }
function wp_schedule_single_event( ...$a ) { return true; }
function wp_get_current_user() { return (object) array( 'ID' => (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ) ); }

require __DIR__ . '/../bootstrap-unit.php';
require __DIR__ . '/support/route-planner-signs.php';
require_once __DIR__ . '/../../zorderz/inc/class-zdz-identity-pack.php';

$checks = 0;
$failed = 0;
function zdz_test_rps_ok( $what, $is, $want = true ) {
	global $checks, $failed;
	$checks++;
	if ( $is !== $want ) {
		$failed++;
		echo 'FAILED: ' . $what . "\n  got:  " . json_encode( $is ) . "\n  want: " . json_encode( $want ) . "\n";
	}
}

/** The site as a request finds it: the small site's own answers on their hooks, the app's own where it added them as it loaded. */
function zdz_test_rps_site() {
	ZDZ_Test_RpSigns::open();
	foreach ( array_diff_key( $GLOBALS['zdz_test_filters'], array( 'query' => 1, 'zrp_default_settings' => 1, 'zrp_clean_settings' => 1 ) ) as $hook => $cb ) {
		remove_all_filters( $hook );
		add_filter( $hook, $cb, 10, 9 );
	}
}
zdz_test_rps_site();
$ann    = ZDZ_Test_RpSigns::ANN;
$owner  = ZDZ_Test_RpSigns::OWNER;
$search = class_exists( 'ZRP_Trailer' );   // is Park the trailer's search on this site?

/* ── install ─────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rps_tables'] = array();
zrp_activate();
zdz_test_rps_ok( 'an install makes the zones\' table', in_array( 'wp_zrp_zones', $GLOBALS['zdz_test_rps_tables'], true ) );
zdz_test_rps_ok( 'and the sign rules\' where they are read', in_array( 'wp_zrp_sign_rules', $GLOBALS['zdz_test_rps_tables'], true ), class_exists( 'ZRP_Sign_Rules' ) );
zdz_test_rps_ok( 'the version kept has zones and bookings', version_compare( get_option( 'zrp_db_version' ), ZRP_Zones::DB_FROM, '>=' ) && ZRP_Zones::ready() && ZRP_Book::ready() );

/* ── routes ──────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rps_routes'] = array();
ZRP_REST::init();
do_action( 'rest_api_init' );
$base = 'zorderz/v1/route-planner';
$want = array(
	'GET /zones', 'POST /zones', 'POST /zones/name', 'POST /zones/(?P<id>\d+)', 'POST /zones/(?P<id>\d+)/delete', 'POST /zones/(?P<id>\d+)/undo',
	'POST /trailer/book', 'GET /trailer/now', 'POST /mkt/(?P<id>\d+)/drop', 'POST /mkt/(?P<id>\d+)/move', 'POST /mkt/(?P<id>\d+)/cancel', 'POST /mkt/(?P<id>\d+)/leave',
	'POST /signs/ask', 'POST /signs/pick', 'POST /signs/book', 'POST /signs/home/(?P<id>\d+)/answer',
);
if ( class_exists( 'ZRP_Sign_Rules' ) ) {
	array_push( $want, 'GET /sign/rules', 'POST /sign/rules/read' );
}
$got = array();
foreach ( $GLOBALS['zdz_test_rps_routes'] as $r ) {
	$got[ $r['methods'] . ' ' . substr( $r['path'], strlen( $base ) ) ][] = $r;
}
foreach ( $want as $path ) {
	zdz_test_rps_ok( "$path is registered once", count( $got[ $path ] ?? array() ), 1 );
	$r = $got[ $path ][0];
	zdz_test_rps_ok( "$path can be called", is_callable( $r['callback'] ) );
	foreach ( array( $ann => true, $owner => true, ZDZ_Test_RpSigns::DEVICE => false, ZDZ_Test_RpSigns::PV => false, 0 => false ) as $u => $may ) {
		ZDZ_Test_Rpl::be( $u );
		zdz_test_rps_ok( "$path, who may: $u", (bool) call_user_func( $r['permission_callback'] ), $may );
	}
}

/* ── through its own routes: a drop booked, called off, its history kept ─────── */

ZDZ_Test_Rpl::be( $ann );
$id   = ZDZ_Test_RpSigns::pins( $ann, array( array( 0, 0 ) ) );
$off  = $got['POST /mkt/(?P<id>\d+)/cancel'][0]['callback']( new ZDZ_Test_Rpl_Request( array( 'id' => $id ) ) );
zdz_test_rps_ok( 'a drop called off by its route', $off->get_data()['line'], 'Called off: the signs are free again.' );
zdz_test_rps_ok( 'and its history says who', array_slice( ZDZ_Test_Rpl::history( $id ), -1 ), array( "called_off hand $ann 0 0" ) );
zdz_test_rps_ok( 'the steps My next may be sent', array_values( array_intersect( array( 'trailer_drop', 'signs_place', 'zone_goal' ), apply_filters( 'zdz_jobs_my_next_group_steps', array() ) ) ), array( 'trailer_drop', 'signs_place', 'zone_goal' ) );
zdz_test_rps_ok( 'other apps may read the zones a person\'s searches use', isset( apply_filters( 'zdz_register_capabilities', array() )['routeplanner.zones'] ) );
zdz_test_rps_ok( 'the front has yard signs to offer where they can be found', apply_filters( 'zrp_front_offers', false, $ann ), $search );
$boot = apply_filters( 'zrp_boot', array(), $ann );
zdz_test_rps_ok( 'the page\'s first answer carries the zones', array( $boot['zones']['on'], $boot['zones']['list'] ), array( 1, array() ) );
if ( $search ) {
	zdz_test_rps_ok( 'and the big button\'s words', $boot['trailer']['yard']['says'], '6 signs · 4 weeks · Small sign' );
}

/* ── the page's scripts ──────────────────────────────────────────────────────── */

zrp_enqueue_app( $ann );
$deps = $GLOBALS['zdz_test_rps_scripts']['zrp-app'];
zdz_test_rps_ok( 'the zones\' script is there before the app\'s own, with its look', in_array( 'zrp-zones', $deps, true ) && isset( $GLOBALS['zdz_test_rps_styles']['zrp-zones'] ) );
zdz_test_rps_ok( 'yard signs\' too, where corners can be found', array( in_array( 'zrp-signs', $deps, true ), isset( $GLOBALS['zdz_test_rps_styles']['zrp-signs'] ) ), array( $search, $search ) );
zdz_test_rps_ok( 'their files are there', array_values( array_filter( array( 'zones.js', 'zones.css', 'signs.js', 'signs.css' ), function ( $f ) { return ! is_file( ZRP_DIR . 'assets/' . $f ); } ) ), array() );
foreach ( array( ZDZ_Test_RpSigns::DEVICE, ZDZ_Test_RpSigns::PV, 0 ) as $u ) {
	zdz_test_rps_ok( "neither is for account $u", array_values( array_intersect( array( 'zrp-zones', 'zrp-signs' ), apply_filters( 'zrp_script_deps', array(), $u ) ) ), array() );
}

/* ── settings ────────────────────────────────────────────────────────────────── */

function zdz_test_rps_page( array $post = array() ) {
	$_POST = $post;
	ob_start();
	try {
		zrp_admin_page();
	} finally {
		$_POST = array();
		$html  = (string) ob_get_clean();
	}
	return $html;
}
function zdz_test_rps_shut( array $post ) {
	try {
		zdz_test_rps_page( $post );
	} catch ( RuntimeException $e ) {
		return 'nonce' === $e->getMessage();
	}
	return false;
}
zdz_test_rps_site();
$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'units' => 'us' ) );
ZDZ_Business_Profile::flush();
$z = ZDZ_Test_RpSigns::zone( $ann, array( 'name' => '<b>Old mill</b>', 'goal' => 3, 'promote' => 'Lamp repair' ) );
ZDZ_Test_Rpl::be( $ann );
zdz_test_rps_ok( 'only an administrator is shown the page', zdz_test_rps_page(), '' );
zdz_test_rps_page( array( 'zrp_zone_remove' => (string) $z['id'], '_wpnonce' => 'zrp_zone_remove' ) );
zdz_test_rps_ok( 'nor does a press of theirs do anything', count( ZRP_Zones::all() ), 1 );
ZDZ_Test_Rpl::be( $owner );
$html = zdz_test_rps_page();
zdz_test_rps_ok( 'the zones are listed, with whose they are and what they say', array( false !== strpos( $html, 'AE, own' ), false !== strpos( $html, 'Focus here' ), false !== strpos( $html, '0 of 3 out' ) ), array( true, true, true ) );
zdz_test_rps_ok( 'and what was typed is escaped', array( false !== strpos( $html, '&lt;b&gt;Old mill' ), false !== strpos( $html, '<b>Old mill' ) ), array( true, false ) );
zdz_test_rps_ok( 'a zone is not removed without its nonce', zdz_test_rps_shut( array( 'zrp_zone_remove' => (string) $z['id'], '_wpnonce' => 'other' ) ) );
$html = zdz_test_rps_page( array( 'zrp_zone_remove' => (string) $z['id'], '_wpnonce' => 'zrp_zone_remove' ) );
zdz_test_rps_ok( 'removed, with an Undo beside it', array( count( ZRP_Zones::all() ), false !== strpos( $html, 'name="zrp_zone_undo" value="' . $z['id'] . '"' ), false !== strpos( $html, 'No zones yet.' ) ), array( 0, true, true ) );
zdz_test_rps_ok( 'which has its own nonce too', zdz_test_rps_shut( array( 'zrp_zone_undo' => (string) $z['id'], '_wpnonce' => 'zrp_zone_remove' ) ) );
zdz_test_rps_page( array( 'zrp_zone_undo' => (string) $z['id'], '_wpnonce' => 'zrp_zone_undo' ) );
zdz_test_rps_ok( 'and brings it back', count( ZRP_Zones::all() ), 1 );
zdz_test_rps_ok( 'pressed twice it says so', false !== strpos( zdz_test_rps_page( array( 'zrp_zone_undo' => (string) $z['id'], '_wpnonce' => 'zrp_zone_undo' ) ), 'Already back:' ) );

$save = array( 'zrp_save' => '1', '_wpnonce' => 'zrp_save', 'rehang_days' => '45', 'vocab_extra' => '' );
$html = zdz_test_rps_page();
zdz_test_rps_ok( 'the signs\' settings are shown where they are found', array( false !== strpos( $html, 'name="sign_spread"' ), false !== strpos( $html, 'id="sign-rules"' ) ), array( $search, $search ) );
if ( ! $search ) {
	zdz_test_rps_page( $save + array( 'zrp_sign_units' => 'us', 'sign_spread' => '500' ) );
	zdz_test_rps_ok( 'and the spacing is kept as it was', ZRP_Sign_Find::spread() >= 100 );
} else {
	zdz_test_rps_ok( 'in feet, as the business measures', false !== strpos( $html, 'name="sign_spread" value="984"' ) );
	zdz_test_rps_page( $save );
	zdz_test_rps_ok( 'a page drawn without this part leaves it as it was', array( zrp_get_settings()['rehang_days'], ZRP_Sign_Find::spread(), zrp_get_settings()['sign_read_rules'] ), array( 45, 300, 0 ) );
	zdz_test_rps_page( $save + array( 'zrp_sign_units' => 'us', 'sign_spread' => '984', 'sign_read_rules' => '1' ) );
	zdz_test_rps_ok( 'left as shown, the spacing never drifts', array( zrp_get_settings()['sign_spread_m'], zrp_get_settings()['sign_read_rules'], zrp_get_settings()['sign_read_ahead'] ), array( 300, 1, 0 ) );
	zdz_test_rps_page( $save + array( 'zrp_sign_units' => 'us', 'sign_spread' => '1640' ) );
	zdz_test_rps_ok( 'five hundred metres, and the reading off again', array( ZRP_Sign_Find::spread(), zrp_get_settings()['sign_read_rules'] ), array( 500, 0 ) );
	zdz_test_rps_page( $save + array( 'zrp_sign_units' => 'metric', 'sign_spread' => '9999' ) );
	zdz_test_rps_ok( 'held to its limit', ZRP_Sign_Find::spread(), 2000 );

	$rule = array( 'zrp_sign_rules' => 'correct', '_wpnonce' => 'zrp_sign_rules', 'jur' => 'ex', 'area_unit' => 'sqft', 'corner' => 'allowed', 'corner_days' => '14', 'corner_area' => '4', 'home' => 'allowed', 'home_days' => '', 'home_area' => '', 'section' => 'Section 1.10', 'url' => 'https://www.exampleton.gov/code', 'note' => '<i>Asked</i> at the desk' );
	zdz_test_rps_ok( 'a place\'s rules need their own nonce', zdz_test_rps_shut( array( '_wpnonce' => 'zrp_save' ) + $rule ) );
	$html = zdz_test_rps_page( $rule );
	$e    = ZRP_Sign_Rules::effective( 'EX' );
	zdz_test_rps_ok( 'written in by hand, a place\'s rules hold', array( $e['corner_ok'], $e['corner_days'], $e['corner_sq_ft'], $e['home'], false !== strpos( $html, 'Exampleton, sign rules: done.' ) ), array( true, 14, 4.0, 'allowed', true ) );
	zdz_test_rps_ok( 'its section is a link, its note escaped', array( false !== strpos( $html, '<a href="https://www.exampleton.gov/code" target="_blank" rel="noopener noreferrer">Section 1.10</a>' ), false !== strpos( $html, '<i>Asked' ) ), array( true, false ) );
	$html = zdz_test_rps_page( array( 'zrp_sign_rules' => 'confirm', '_wpnonce' => 'zrp_sign_rules', 'jur' => 'EX' ) );
	zdz_test_rps_ok( 'with nothing read there is nothing to confirm', false !== strpos( $html, 'There is no reading to confirm yet.' ) );
	$html = zdz_test_rps_page( array( 'zrp_sign_rules' => 'read', '_wpnonce' => 'zrp_sign_rules', 'jur' => 'EX' ) );
	zdz_test_rps_ok( 'and nothing is read while reading is off', false !== strpos( $html, 'notice-error' ) );
}

/* ── an Identity Pack ────────────────────────────────────────────────────────── */

zdz_test_rps_ok( 'a pack may bring the spacing', array_values( array_filter( array_map( function ( $r ) { return $r['file'] . ' ' . $r['path']; }, apply_filters( 'zrp_pack_entries', array() ) ), function ( $x ) { return false !== strpos( $x, 'yard_signs' ); } ) ), array( 'rules marketing.yard_signs' ) );

/* ── what these parts call of the app is there ───────────────────────────────── */

$parts = 0;
foreach ( array( 'zones', 'book', 'sign-rules', 'sign-homes', 'sign-find', 'sign-find-admin' ) as $file ) {
	$code = '';
	foreach ( token_get_all( (string) file_get_contents( ZRP_DIR . 'includes/class-zrp-' . $file . '.php' ) ) as $t ) {
		$code .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : $t[1] ) : $t;
	}
	preg_match_all( '/\b(ZRP_[A-Za-z_]+)::(\$?[A-Za-z_]+)(\(?)/', $code, $m, PREG_SET_ORDER );
	foreach ( array_unique( $m, SORT_REGULAR ) as $x ) {
		if ( ! class_exists( $x[1] ) || ( ! $search && 'ZRP_Weather' === $x[1] ) ) {   // the forecast a trailer's day is chosen by comes with its search
			zdz_test_rps_ok( "$file: $x[1] comes with the trailer's search", $search, false );
			continue;
		}
		$parts++;
		zdz_test_rps_ok( "$file: $x[1]::$x[2] is there", '$' === $x[2][0] ? property_exists( $x[1], substr( $x[2], 1 ) ) : ( '(' === $x[3] ? is_callable( array( $x[1], $x[2] ) ) : ( defined( "$x[1]::$x[2]" ) || 'class' === $x[2] ) ) );
	}
	preg_match_all( "/array\\( '(ZRP_[A-Za-z_]+)', '([A-Za-z_]+)' \\)/", $code, $m, PREG_SET_ORDER );
	foreach ( $m as $x ) {
		if ( class_exists( $x[1] ) ) {
			$parts++;
			zdz_test_rps_ok( "$file: $x[1]::$x[2] is there", is_callable( array( $x[1], $x[2] ) ) );
		}
	}
}
zdz_test_rps_ok( 'and they were looked at', $parts > 80 );

echo ( $checks - $failed ) . " of $checks checks passed" . ( $search ? '' : ' (a site without Park the trailer)' ) . "\n";
exit( $failed ? 1 : 0 );
