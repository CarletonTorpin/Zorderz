<?php
/**
 * "Park the trailer", wired in as WordPress runs it: with the real order of hooks.
 *
 *   - An install makes the table that keeps what each place's rules were read to say.
 *   - Every route is registered with the app's own check of who may use it, and none is open.
 *   - The page's first answer and its script are there when the front has something to offer, and not otherwise.
 *   - Reading ahead is scheduled once while it is on and cleared when it is off; one place is read at a time, from the
 *     five-minute look to the row that is kept.
 *   - The settings page draws and saves these settings, escapes what was typed, keeps what it did not show, and takes a
 *     person's word for a place's rules, with its own nonce, from the admin tier only.
 *   - Where the site keeps zones and books trailers ahead, a search looks in the focus zones first, keeps out of the others,
 *     and keeps what each card stood for. Where other parts read door-hanger and yard-sign sentences, they are handed them.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook.
 * Run: php tests/unit/test-route-planner-trailer-wiring.php
 */

error_reporting( E_ALL & ~E_DEPRECATED );
set_error_handler( function ( $no, $msg, $file, $line ) {
	if ( error_reporting() & $no ) {
		throw new ErrorException( $msg, 0, $no, $file, $line );
	}
	return true;
} );

/* Hooks as WordPress runs them: by priority, then in the order they were added. */
$GLOBALS['zdz_test_rpt_hooks'] = array();
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['zdz_test_rpt_hooks'][ $hook ][ $priority ][] = array( $cb, $args ); return true; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { return add_filter( $hook, $cb, $priority, $args ); }
function has_filter( $hook, $cb = false ) { return ! empty( $GLOBALS['zdz_test_rpt_hooks'][ $hook ] ); }
function remove_all_filters( $hook ) { unset( $GLOBALS['zdz_test_rpt_hooks'][ $hook ] ); }
function apply_filters( $hook, $value = null, ...$more ) {
	$by = $GLOBALS['zdz_test_rpt_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			$value = call_user_func_array( $x[0], array_slice( array_merge( array( $value ), $more ), 0, $x[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$by = $GLOBALS['zdz_test_rpt_hooks'][ $hook ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $x ) {
			call_user_func_array( $x[0], array_slice( $args, 0, $x[1] ) );
		}
	}
}

/* What an install, a route, a page and a settings page ask of WordPress. */
function dbDelta( $sql ) { $GLOBALS['zdz_test_rpt_tables'][] = preg_match( '/CREATE TABLE (\w+)/', $sql, $m ) ? $m[1] : '?'; }
function register_rest_route( $ns, $path, $args ) { $GLOBALS['zdz_test_rpt_routes'][ $ns . $path ] = isset( $args['callback'] ) ? array( $args ) : $args; }
function wp_script_is( $h, $what = '' ) { return false; }
function wp_enqueue_script( $h, $src = '', $deps = array(), $v = '', $foot = false ) { $GLOBALS['zdz_test_rpt_scripts'][ $h ] = $deps; }
function wp_enqueue_style( $h, $src = '', $deps = array(), $v = '' ) { $GLOBALS['zdz_test_rpt_styles'][ $h ] = $deps; }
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
function wp_get_current_user() { return (object) array( 'ID' => (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ) ); }

/** Doorhangers' settings: whether the open street map may be asked. */
function zdh_get_settings() { return array( 'osm_fallback' => $GLOBALS['zdz_test_rpt_osm'] ?? 1 ); }

/* Its scheduler. */
$GLOBALS['zdz_test_rpt_cron'] = array();
function wp_next_scheduled( $h, $args = array() ) { foreach ( $GLOBALS['zdz_test_rpt_cron'] as $e ) { if ( $h === $e[0] && $args === $e[1] ) { return $e[2]; } } return false; }
function wp_schedule_event( $t, $every, $h, $args = array() ) { $GLOBALS['zdz_test_rpt_cron'][] = array( $h, $args, $t, $every ); return true; }
function wp_schedule_single_event( $t, $h, $args = array() ) { $GLOBALS['zdz_test_rpt_cron'][] = array( $h, $args, $t, '' ); return true; }
function wp_clear_scheduled_hook( $h, $args = array() ) { $GLOBALS['zdz_test_rpt_cron'] = array_values( array_filter( $GLOBALS['zdz_test_rpt_cron'], function ( $e ) use ( $h ) { return $h !== $e[0]; } ) ); }
function spawn_cron() { $GLOBALS['zdz_test_rpt_spawned'] = ( $GLOBALS['zdz_test_rpt_spawned'] ?? 0 ) + 1; }

require __DIR__ . '/../bootstrap-unit.php';
require __DIR__ . '/support/route-planner-trailer.php';

$checks = 0;
$failed = 0;
function zdz_test_rpt_ok( $what, $is, $want = true ) {
	global $checks, $failed;
	$checks++;
	if ( $is !== $want ) {
		$failed++;
		echo 'FAILED: ' . $what . "\n  got:  " . json_encode( $is ) . "\n  want: " . json_encode( $want ) . "\n";
	}
}

/** The site as a request finds it. The app's own hooks are the ones it added as it loaded. */
function zdz_test_rpt_site() {
	ZDZ_Test_Rpt::open();
	zdz_test_rpt_filters();
	$GLOBALS['zdz_test_rpt_cron'] = array();
}
function zdz_test_rpt_filters() {
	foreach ( array_diff_key( $GLOBALS['zdz_test_filters'], array( 'query' => 1, 'zrp_default_settings' => 1, 'zrp_clean_settings' => 1 ) ) as $hook => $cb ) {
		remove_all_filters( $hook );
		add_filter( $hook, $cb, 10, 9 );
	}
	ZDZ_Capabilities::flush();
}
/** What was scheduled of one hook: [ [ args, how often ] ]. */
function zdz_test_rpt_due( $hook ) {
	return array_values( array_map( function ( $e ) { return array( $e[1], $e[3] ); }, array_filter( $GLOBALS['zdz_test_rpt_cron'], function ( $e ) use ( $hook ) { return $hook === $e[0]; } ) ) );
}
zdz_test_rpt_site();
$ann   = ZDZ_Test_Rpl::ANN;
$owner = ZDZ_Test_Rpl::OWNER;

/* ── install ─────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpt_tables'] = array();
zrp_activate();
zdz_test_rpt_ok( 'an install makes the table of places\' rules, once', count( array_keys( $GLOBALS['zdz_test_rpt_tables'], 'wp_zrp_trailer_rules', true ) ), 1 );
zdz_test_rpt_ok( 'the version kept is one that has it', version_compare( get_option( 'zrp_db_version' ), '1.2.0', '>=' ) );

/* ── routes ──────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpt_routes'] = array();
ZRP_REST::init();
do_action( 'rest_api_init' );
$routes = array();
foreach ( array( 'ask' => 'POST', 'area' => 'POST', 'pick' => 'POST', 'rules' => 'GET', 'rules/read' => 'POST' ) as $r => $how ) {
	$found = $GLOBALS['zdz_test_rpt_routes'][ 'zorderz/v1/route-planner/trailer/' . $r ][0] ?? array();
	zdz_test_rpt_ok( "trailer/$r is registered, asks who may use the app, and can be called", array( $found['methods'] ?? '', $found['permission_callback'] ?? null, is_callable( $found['callback'] ?? null ) ), array( $how, array( 'ZRP_REST', 'may' ), true ) );
	$routes[ $r ] = $found['callback'];
}
foreach ( array( $ann => true, $owner => true, ZDZ_Test_Rpl::DEVICE => false, ZDZ_Test_Rpl::PV => false, 0 => false ) as $u => $may ) {
	ZDZ_Test_Rpl::be( $u );
	zdz_test_rpt_ok( "who may: $u", ZRP_REST::may(), $may );
}
ZDZ_Test_Rpl::be( $ann );

/* ── the page ────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rpt_scripts'] = array();
$GLOBALS['zdz_test_rpt_styles']  = array();
zrp_enqueue_app( $ann );
zdz_test_rpt_ok( 'the front\'s script loads before the app, with its style sheet after the app\'s', array( in_array( 'zrp-trailer', $GLOBALS['zdz_test_rpt_scripts']['zrp-app'], true ), $GLOBALS['zdz_test_rpt_scripts']['zrp-trailer'], $GLOBALS['zdz_test_rpt_styles']['zrp-trailer'] ), array( true, array(), array( 'zrp-app' ) ) );
$boot = apply_filters( 'zrp_boot', array( 'vocab' => array() ), $ann );
zdz_test_rpt_ok( 'the page\'s first answer says what the front needs', array( isset( $boot['vocab'], $boot['marketing'] ), array_intersect_key( $boot['trailer'], array_flip( array( 'park', 'ready', 'rules', 'schools', 'says', 'booking' ) ) ) ),
	array( true, array( 'park' => 1, 'ready' => 1, 'rules' => 1, 'schools' => 1, 'says' => '3 spots · schools + entrances · 2 days · Rug cleaning', 'booking' => $boot['trailer']['booking'] ) ) );
foreach ( array_keys( ZRP_Mkt::trailers() ) as $k ) {
	$GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers'][ $k ]['active'] = 0;
}
$boot = apply_filters( 'zrp_boot', array(), $ann );
$more = (bool) apply_filters( 'zrp_front_offers', false, $ann );
zdz_test_rpt_ok( 'with no trailer on, the front is there only for what another part has', array( isset( $boot['trailer'] ), in_array( 'zrp-trailer', apply_filters( 'zrp_script_deps', array(), $ann ), true ) ), array( $more, $more ) );
add_filter( 'zrp_front_offers', function ( $x, $uid ) use ( $ann ) { return $x || $ann === $uid; }, 10, 2 );
$boot = apply_filters( 'zrp_boot', array(), $ann );
zdz_test_rpt_ok( 'and then without Park the trailer', array( $boot['trailer']['park'], in_array( 'zrp-trailer', apply_filters( 'zrp_script_deps', array(), $ann ), true ) ), array( 0, true ) );
remove_all_filters( 'zrp_front_offers' );
zdz_test_rpt_site();
$GLOBALS['zdz_test_options']['zrp_school_layer'] = array();
zdz_test_rpt_ok( 'no layer of the region\'s own: the open street map, where Doorhangers may ask it', array( ZRP_Schools::source(), apply_filters( 'zrp_boot', array(), $ann )['trailer']['schools'] ), array( 'osm', 1 ) );
$GLOBALS['zdz_test_rpt_osm'] = 0;
$boot = apply_filters( 'zrp_boot', array(), $ann )['trailer'];
$a    = ZDZ_Test_Rpt::call( 'ask', array( 'near' => array( 'schools', 'entrances' ) ) );
zdz_test_rpt_ok( 'no school map at all: schools are not offered, and a search that asks for them says why', array( $boot['schools'], $boot['says'], $a['set']['near'], $a['notes'] ), array( 0, '3 spots · entrances · 2 days · Rug cleaning', array( 'entrances' ), array( 'No school map is set for this site, so schools are not part of this search.' ) ) );
$GLOBALS['zdz_test_rpt_osm'] = 1;

/* ── reading ahead ───────────────────────────────────────────────────────────── */

$look = 'zrp_trailer_rules_ahead';
$read = 'zrp_trailer_read_rules';
zdz_test_rpt_site();
do_action( 'init' );
zdz_test_rpt_ok( 'off until it is turned on', zdz_test_rpt_due( $look ), array() );
ZDZ_Test_Rpl::set( 'trailer_read_ahead', 1 );
do_action( 'init' );
do_action( 'init' );
zdz_test_rpt_ok( 'on: a look every five minutes, scheduled once', zdz_test_rpt_due( $look ), array( array( array(), 'zrp_5min' ) ) );
zdz_test_rpt_ok( 'as often as WordPress is told', apply_filters( 'cron_schedules', array() )['zrp_5min']['interval'], 300 );
do_action( $look );
do_action( $look );
zdz_test_rpt_ok( 'one place at a time is asked for', zdz_test_rpt_due( $read ), array( array( array( 'EX' ), '' ) ) );
ZDZ_Test_Rpt::$router->script = ZDZ_Test_Rpt::answers();
do_action( $read, 'EX' );
$e = ZRP_Rules::effective( 'EX' );
zdz_test_rpt_ok( 'the reading is made, checked and kept', array( $e['status'], $e['street'], $e['bookable'], $e['section'], count( ZDZ_Test_Rpt::$router->calls ) ), array( 'done', 'allowed', true, 'Section 45.21', 2 ) );
zdz_test_rpt_ok( 'as nobody in particular, for this app', array( ZDZ_Test_Rpt::$router->calls[0]['ctx']['user_id'], ZDZ_Test_Rpt::$router->calls[0]['ctx']['caller'] ), array( 0, 'route-planner' ) );
do_action( $read, 'EX' );
zdz_test_rpt_ok( 'a second event for it reads nothing', count( ZDZ_Test_Rpt::$router->calls ), 2 );
do_action( $look );
zdz_test_rpt_ok( 'then the next place', zdz_test_rpt_due( $read ), array( array( array( 'EX' ), '' ), array( array( 'NT' ), '' ) ) );
do_action( 'zrp_deactivate' );
zdz_test_rpt_ok( 'turned off with the app', zdz_test_rpt_due( $look ), array() );
do_action( 'init' );
ZDZ_Test_Rpl::set( 'trailer_read_rules', 0 );
do_action( 'init' );
zdz_test_rpt_ok( 'and with the switch that lets the Ai read at all', zdz_test_rpt_due( $look ), array() );
do_action( $read, 'NT' );
zdz_test_rpt_ok( 'a reading still waiting is not made then', array( count( ZDZ_Test_Rpt::$router->calls ), ZRP_Rules::effective( 'NT' )['wait'] ), array( 2, false ) );

/* ── settings ────────────────────────────────────────────────────────────────── */

function zdz_test_rpt_page( array $post ) {
	$_POST = $post;
	ob_start();
	zrp_admin_page();
	$_POST = array();
	return (string) ob_get_clean();
}
/** One row of the table of rules, as words. */
function zdz_test_rpt_row( $html, $jur ) {
	return preg_match( '#<tr>(?:(?!</tr>).)*<code>' . $jur . '</code>.*?</tr>#s', substr( $html, (int) strpos( $html, 'id="trailer-rules"' ) ), $m ) ? $m[0] : '';
}
zdz_test_rpt_site();
ZDZ_Test_Rpl::be( $ann );
zdz_test_rpt_ok( 'only an administrator is shown the page', zdz_test_rpt_page( array() ), '' );
ZDZ_Test_Rpl::be( $owner );
$GLOBALS['zdz_test_options']['zrp_jurisdictions']['ST']['name'] = '<b>"Sampletown"</b>';
ZDZ_Test_Rpt::read( 'EX' );
$html = zdz_test_rpt_page( array() );
foreach ( array( 'name="trailer_gust" value="20"', 'name="trailer_spread" value="0.3"', 'name="trailer_evening" value="20"', 'name="trailer_read_rules" value="1"  checked', 'name="trailer_read_ahead" value="1" >', 'name="rules_region_words"', '<option value="EX" >Exampleton</option>', 'Schools come from: Example school map.', 'Section 45.21</a>', 'value="read">Read again<', 'value="confirm"' ) as $has ) {
	zdz_test_rpt_ok( "the page shows $has", false !== strpos( $html, $has ) );
}
zdz_test_rpt_ok( 'a name is escaped wherever it stands', array( substr_count( $html, '<b>"Sampletown"' ), substr_count( $html, '&lt;b&gt;&quot;Sampletown&quot;&lt;/b&gt;' ) >= 3 ), array( 0, true ) );
$row = zdz_test_rpt_row( $html, 'EX' );
zdz_test_rpt_ok( 'a place\'s row says what was read, who read it, and links the page', array( strpos( $row, 'Allowed' ) > 0, strpos( $row, 'Not 1 am to 5 am' ) > 0, strpos( $row, 'read by Ai, ' ) > 0, strpos( $row, 'href="' . ZDZ_Test_Rpt::PAGE . '" target="_blank" rel="noopener noreferrer"' ) > 0 ), array( true, true, true, true ) );
zdz_test_rpt_ok( 'one nobody has read says so', strpos( zdz_test_rpt_row( $html, 'NT' ), 'Not read yet' ) > 0 );
zdz_test_rpt_ok( 'and none of it is said to be the law', array( strpos( $html, 'This is not legal advice' ) > 0, preg_match( '/\b(?:is|are) legal\b|\blawful\b/i', $html ) ), array( true, 0 ) );

$save = array( 'zrp_save' => '1', '_wpnonce' => 'zrp_save', 'rehang_days' => '45', 'vocab_extra' => '', 'record' => '1' );
zdz_test_rpt_page( $save + array( 'zrp_trailer_units' => 'us', 'trailer_gust' => '18.5', 'trailer_spread' => '1', 'trailer_weight' => '1200', 'trailer_evening' => '19', 'trailer_rules_cap_usd' => '0.5', 'trailer_reread_days' => '90', 'trailer_read_rules' => '1', 'trailer_read_ahead' => '1', 'rules_region_words' => 'portable sign on a trailer', 'rules_default_place' => 'nt' ) );
$kept = array( 'trailer_gust_mph' => 18.5, 'trailer_spread_m' => 1609, 'trailer_weight_lb' => 1200, 'trailer_evening' => 19, 'trailer_rules_cap_usd' => 0.5, 'trailer_reread_days' => 90, 'trailer_read_rules' => 1, 'trailer_read_ahead' => 1, 'rules_region_words' => 'portable sign on a trailer', 'rules_default_place' => 'NT' );
$now  = function () use ( $kept ) { return array_merge( $kept, array_intersect_key( zrp_get_settings(), $kept ) ); };
zdz_test_rpt_ok( 'saved', $now(), $kept );
$html = zdz_test_rpt_page( array() );
zdz_test_rpt_ok( 'and shown as it was typed', array( strpos( $html, 'name="trailer_gust" value="18.5"' ) > 0, strpos( $html, 'name="trailer_spread" value="1"' ) > 0, strpos( $html, '<option value="NT"  selected>' ) > 0 ), array( true, true, true ) );
zdz_test_rpt_page( $save );
zdz_test_rpt_ok( 'a page drawn without these parts leaves them as they were', array( $now(), zrp_get_settings()['rehang_days'], count( ZRP_Mkt::trailers() ) ), array( $kept, 45, 3 ) );
$shut = 0;
foreach ( array( 'zrp_save' => array( 'zrp_trailer_units' => 'us', 'trailer_gust' => '1' ) + $save, 'zrp_rules' => array( 'zrp_rules' => 'confirm', 'jur' => 'EX' ) ) as $form ) {
	$level = ob_get_level();
	try {
		zdz_test_rpt_page( array( '_wpnonce' => 'other' ) + $form );
	} catch ( RuntimeException $x ) {
		$shut += 'nonce' === $x->getMessage() ? 1 : 0;
	}
	while ( ob_get_level() > $level ) {
		ob_end_clean();
	}
}
zdz_test_rpt_ok( 'neither form without its own nonce', array( $shut, $now(), ZRP_Rules::effective( 'EX' )['by'] ), array( 2, $kept, 'read by Ai' ) );

$press = array( '_wpnonce' => 'zrp_rules' );
$html  = zdz_test_rpt_page( $press + array( 'zrp_rules' => 'confirm', 'jur' => 'EX' ) );
zdz_test_rpt_ok( 'Confirm: the reading stands as the person\'s word', array( strpos( $html, 'Exampleton: done.' ) > 0, strpos( zdz_test_rpt_row( $html, 'EX' ), 'confirmed by OO, ' ) > 0 ), array( true, true ) );
$html = zdz_test_rpt_page( $press + array( 'zrp_rules' => 'correct', 'jur' => 'NT', 'street' => 'not_allowed', 'max_hours' => '0', 'overnight' => 'unclear', 'from' => '', 'to' => '', 'corner_unit' => 'ft', 'corner' => '0', 'section' => 'Section 12', 'url' => 'javascript:alert(1)', 'note' => 'Asked at the <i>town hall</i>' ) );
$row  = zdz_test_rpt_row( $html, 'NT' );
zdz_test_rpt_ok( 'Write them in: a person\'s word for a place never read, its link only when it is https', array( strpos( $row, 'Not allowed' ) > 0, strpos( $row, 'set by OO, ' ) > 0, strpos( $row, 'Section 12' ) > 0, strpos( $html, 'javascript:' ), strpos( $row, '<i>' ) ), array( true, true, true, false, false ) );
zdz_test_rpt_page( $press + array( 'zrp_rules' => 'read', 'jur' => 'EX' ) );
zdz_test_rpt_ok( 'Read again: one reading waits', zdz_test_rpt_due( $read ), array( array( array( 'EX' ), '' ) ) );
$html = zdz_test_rpt_page( $press + array( 'zrp_rules' => 'read', 'jur' => 'QQ' ) );
zdz_test_rpt_ok( 'a place on no list is refused in words', strpos( $html, 'That place is not on the list.' ) > 0 );
$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = array();
zdz_test_rpt_ok( 'no places named yet: said, with where to name them', strpos( zdz_test_rpt_page( array() ), 'No place is named yet. Fill in Names of places above' ) > 0 );

/* ── zones, booking, and the other jobs' readers, where the site has them ────── */

if ( class_exists( 'ZRP_Zones' ) || class_exists( 'ZRP_Book' ) || class_exists( 'ZRP_Hang' ) || class_exists( 'ZRP_Sign_Find' ) ) {
	echo "Zones, booking, door-hanger and yard-sign sentences: the app's own parts are here, and their own tests cover them.\n";
} else {
	class ZRP_Zones {
		const EDGE_M = 30;
		public static $list = array();
		public static $one  = false;   // at() answers a zone, not a list of them
		public static function visible( $uid ) { return self::$list; }
		public static function pick( array $zs, $id ) { return array_column( $zs, null, 'id' )[ (int) $id ] ?? null; }
		public static function named( array $zs, $place, $sentence = '' ) {
			foreach ( $zs as $z ) {
				if ( 'focus' === $z['kind'] && false !== stripos( $place . ' ' . $sentence, $z['name'] ) ) {
					return $z;
				}
			}
			return null;
		}
		public static function where_of( array $z ) { return array( 'kind' => 'zone', 'text' => $z['name'], 'zone' => $z['id'] ); }
		public static function label( $name ) { return $name . ' zone'; }
		public static function promotes( array $z ) { return (string) $z['promote']; }
		public static function inside( array $z, $lat, $lng, $edge = 0 ) {
			$b = $z['box'];
			$d = $edge / 85000;
			return $lat >= $b['ymin'] - $d && $lat <= $b['ymax'] + $d && $lng >= $b['xmin'] - $d && $lng <= $b['xmax'] + $d;
		}
		public static function at( array $zs, $lat, $lng ) {
			$out = array( 'keepout' => array(), 'focus' => array() );
			foreach ( $zs as $z ) {
				if ( self::inside( $z, $lat, $lng, self::EDGE_M ) ) {
					$out[ $z['kind'] ][] = $z;
				}
			}
			return self::$one ? array_map( function ( $l ) { return $l[0] ?? null; }, $out ) : $out;
		}
		public static function tiles( array $z, $max, $half_lat, $half_lng ) {
			$b   = $z['box'];
			$out = array();
			$nx  = max( 1, (int) ceil( ( $b['xmax'] - $b['xmin'] ) / ( 2 * $half_lng ) - 1e-9 ) );
			for ( $i = 0; $i < min( $nx, $max ); $i++ ) {
				$c     = array( ( $b['ymin'] + $b['ymax'] ) / 2, ( $b['xmin'] + $b['xmax'] ) / 2 + ( 2 * $i - $nx + 1 ) * $half_lng );
				$out[] = array( 'center' => $c, 'box' => array( 'xmin' => $c[1] - $half_lng, 'ymin' => $c[0] - $half_lat, 'xmax' => $c[1] + $half_lng, 'ymax' => $c[0] + $half_lat ), 'cover' => 1 );
			}
			return $out;
		}
		public static function overlay( array $zs, array $boxes ) { return array_map( function ( $z ) { return array( 'id' => $z['id'] ); }, $zs ); }
		public static function boot( $uid ) { return array( 'on' => 1, 'team' => 0, 'list' => array_map( function ( $z ) { return array( 'id' => $z['id'], 'name' => $z['name'] ); }, self::$list ) ); }
	}
	class ZRP_Book {
		public static $here = null;
		public static function ready() { return true; }
		public static function options( $uid ) { return array( 'on' => 1, 'for' => (int) $uid ); }
		public static function recent_here( $lat, $lng ) { return self::$here; }
	}
	/** A zone around one entrance of the county, $half degrees each way. */
	function zdz_test_rpt_zone( $id, $where, $name, array $more = array(), $half = 0.003 ) {
		$c = array( 40.001, ZDZ_Test_Rpt::AT[ $where ] );
		return $more + array( 'id' => $id, 'name' => $name, 'kind' => 'focus', 'team' => false, 'promote' => '', 'city' => 'Exampleton', 'box' => array( 'xmin' => $c[1] - $half, 'ymin' => $c[0] - $half, 'xmax' => $c[1] + $half, 'ymax' => $c[0] + $half ) );
	}
	$streets = function ( $pick ) { return array_column( $pick['spots'], 'street' ); };
	$open    = function ( array $zones ) use ( $ann ) {
		zdz_test_rpt_site();
		ZRP_Zones::$list = $zones;
		ZRP_Zones::$one  = false;
		ZRP_Book::$here  = null;
		foreach ( array( 'EX', 'NT' ) as $j ) {
			ZDZ_Test_Rpt::read( $j );
		}
		ZDZ_Test_Rpl::be( $ann );
	};

	$old  = zdz_test_rpt_zone( 12, 'C', 'Old Town', array( 'promote' => 'Lamp repair', 'team' => true, 'city' => 'Northtown' ) );
	$hill = zdz_test_rpt_zone( 13, 'A', 'Mill Hill', array( 'kind' => 'keepout' ) );

	$open( array( $old ) );
	zdz_test_rpt_ok( 'the big button says that focus zones come first', array( ZRP_Trailer::front_says( $ann ), apply_filters( 'zrp_boot', array(), $ann )['trailer']['zones']['list'] ), array( '3 spots · schools + entrances · 2 days · focus zones · Rug cleaning', array( array( 'id' => 12, 'name' => 'Old Town' ) ) ) );
	list( $a, $p ) = ZDZ_Test_Rpt::search();
	zdz_test_rpt_ok( 'a zone\'s area is read first, then the ranker\'s', array( array_column( $a['areas'], 'name' ), array_column( $a['areas'], 'zone' ), $a['notes'], $a['zones'] ), array( array( 'Old Town', 'Example Heights', 'Sample Park' ), array( 12, 0, 0 ), array( 'Looked in your focus zone first: Old Town.' ), array( array( 'id' => 12, 'name' => 'Old Town', 'team' => true ) ) ) );
	$s = $p['spots'][0];
	zdz_test_rpt_ok( 'its spot comes first, though another scores higher, and says so after the reason that leads', array( $s['street'], $s['score'] < $p['spots'][1]['score'], $s['reasons'][0]['k'], $s['reasons'][1]['text'], $s['zone'] ), array( 'Test Ave', true, 'entrance', 'In Old Town, one of the team\'s focus zones.', array( 'id' => 12, 'name' => 'Old Town', 'team' => true, 'promote' => 'Lamp repair' ) ) );
	zdz_test_rpt_ok( 'it promotes what its zone asks for; the others what the person last used', array( array_column( $p['spots'], 'sign' ), in_array( 'Promotes Lamp repair: Old Town asks for it.', array_column( $s['reasons'], 'text' ), true ), $p['zones'] ), array( array( 'Lamp repair', 'Rug cleaning', 'Rug cleaning' ), true, array( array( 'id' => 12 ) ) ) );
	list( , $p ) = ZDZ_Test_Rpt::search( array( 'sign' => 'Rug cleaning' ) );
	zdz_test_rpt_ok( 'a sign tapped in this search wins', array( $p['spots'][0]['sign'], in_array( 'Old Town asks for Lamp repair; this search says Rug cleaning.', array_column( $p['spots'][0]['reasons'], 'text' ), true ) ), array( 'Rug cleaning', true ) );

	$open( array( $hill ) );
	foreach ( array( false, true ) as $one ) {
		ZRP_Zones::$one = $one;
		list( , $p )    = ZDZ_Test_Rpt::search();
		zdz_test_rpt_ok( 'nothing inside a Keep out, and it is said' . ( $one ? ' (one zone, not a list)' : '' ), array( in_array( 'Example Pkwy', $streets( $p ), true ), in_array( 'Spots inside a Keep out zone were left out: Mill Hill.', $p['notes'], true ), count( $p['spots'] ) ), array( false, true, 3 ) );
	}

	$open( array( $old, $hill ) );
	list( $a, $p ) = ZDZ_Test_Rpt::search( array( 'where' => 'zone:12' ) );
	zdz_test_rpt_ok( 'one zone asked for: its own area, only spots inside it, its sign everywhere', array( array_column( $a['areas'], 'name' ), $a['set']['where'], $a['set']['sign'], $a['says'], $streets( $p ) ), array( array( 'Old Town' ), array( 'kind' => 'zone', 'text' => 'Old Town', 'zone' => 12 ), 'Lamp repair', '3 spots · schools + entrances · 2 days · Old Town zone · Lamp repair', array( 'Test Ave' ) ) );
	zdz_test_rpt_ok( 'the big button does the same again', ZRP_Trailer::front_says( $ann ), '3 spots · schools + entrances · 2 days · Old Town zone · Lamp repair' );
	list( $a ) = ZDZ_Test_Rpt::search( array( 'text' => 'park the trailer in Old Town with the rug cleaning sign' ) );
	zdz_test_rpt_ok( 'its name in a sentence is the zone, and a sign said wins', array( $a['set']['where']['zone'], $a['set']['sign'], $a['set']['said'] ), array( 12, 'Rug cleaning', true ) );
	foreach ( array( 'zone:99', 'zone:13' ) as $where ) {
		$r = ZDZ_Test_Rpt::call( 'ask', array( 'where' => $where ) );
		zdz_test_rpt_ok( "no search in $where: gone, or a Keep out", array( $r->get_error_code(), $r->get_error_data()['status'] ), array( 'zone', 404 ) );
	}
	ZRP_Zones::$list = array( zdz_test_rpt_zone( 12, 'C', 'Old Town', array(), 0.06 ) );
	$a = ZDZ_Test_Rpt::call( 'ask', array( 'where' => 'zone:12' ) );
	zdz_test_rpt_ok( 'a zone too big for one search: three parts of it, and it is said', array( count( $a['areas'] ), $a['notes'] ), array( 3, array( 'Old Town is bigger than one search reads: the 3 parts that hold most of it were looked at.' ) ) );
	ZRP_Zones::$list = array( $old );
	$a = ZDZ_Test_Rpt::call( 'ask', array( 'where' => 'zone:12' ) );
	ZDZ_Test_Rpt::call( 'area', array( 'ask' => $a['ask'], 'key' => 'a0' ) );
	foreach ( array( array( array(), 404 ), array( array( array( 'kind' => 'keepout' ) + $old ), 409 ) ) as $x ) {
		ZRP_Zones::$list = $x[0];
		$r               = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
		zdz_test_rpt_ok( 'a zone changed since the search gives no spots: ' . $x[1], array( $r->get_error_code(), $r->get_error_data()['status'] ), array( 'zone', $x[1] ) );
	}
	zdz_test_rpt_ok( 'and the last search\'s zone is dropped once it is gone', ZRP_Trailer::last( $ann )['where'], array( 'kind' => '', 'text' => '' ) );

	$open( array( $old ) );
	ZDZ_Test_Rpt::$rank = array( 'success' => false, 'error' => 'down', 'message' => 'No answer.' );
	list( $a, $p ) = ZDZ_Test_Rpt::search();
	zdz_test_rpt_ok( 'with no ranker answering, a focus zone still gives its spots, and the ones beside it after them', array( array_column( $a['areas'], 'name' ), $streets( $p ), array_map( function ( $s ) { return $s['zone']['id'] ?? 0; }, $p['spots'] ), $a['notes'][0] ), array( array( 'Old Town' ), array( 'Test Ave', 'Spare Blvd' ), array( 12, 0 ), 'The census was not read for the focus zones (No answer).' ) );

	$open( array() );
	ZRP_Book::$here = array( 'days' => 3 );
	list( $a, $p )  = ZDZ_Test_Rpt::search();
	$fresh          = array_column( $p['spots'][0]['reasons'], 'text', 'k' )['fresh'];
	zdz_test_rpt_ok( 'booking: the page is told who may, and a card says where the trailer stood lately', array( $p['booking'], $p['book'], $fresh, $p['spots'][0]['parts']['fresh'] ), array( true, array( 'on' => 1, 'for' => $ann ), 'The trailer was parked near here 3 days ago.', 0.5 ) );
	ZRP_Book::$here = array( 'booked' => 'Mon, Jan 5, 9 am' );
	$p              = ZDZ_Test_Rpt::call( 'pick', array( 'ask' => $a['ask'] ) );
	zdz_test_rpt_ok( 'or is booked already', array_column( $p['spots'][0]['reasons'], 'text', 'k' )['fresh'], 'Already booked near here for Mon, Jan 5, 9 am.' );
	$kept = get_transient( 'zrp_tr_' . $a['ask'] . '_cards' );
	$s    = $p['spots'][0];
	$c    = $kept['cards'][ $s['id'] ];
	zdz_test_rpt_ok( 'what a booking takes is kept for this person, not sent by the page', array( $kept['uid'], array_keys( $kept['cards'] ), array_keys( $c ) ), array( $ann, array_column( array_merge( $p['spots'], $p['spares'] ), 'id' ), array( 'id', 'lat', 'lng', 'where', 'jur', 'day', 'start', 'hours', 'end', 'sign', 'schools' ) ) );
	zdz_test_rpt_ok( 'the same spot, day and hours as on the card', array( $c['lat'], $c['lng'], $c['day'], $c['start'], $c['hours'], $c['sign'], $c['jur'], $c['schools'] ), array( $s['lat'], $s['lng'], $s['day'], $s['start'], $s['hours'], $s['sign'], 'EX', true ) );
	zdz_test_rpt_ok( 'and never longer than half an hour', ZRP_Trailer::ASK_S, 1800 );

	class ZRP_Hang {
		public static function answer( ...$a ) { return array( 'ok' => true, 'route' => 'plan', 'asked' => array( $a[0], $a[1], $a[2], $a[3]['what'], count( $a[4] ), $a[5] ) ); }
	}
	class ZRP_Sign_Find {
		public static function boot( $uid ) { return array( 'on' => 1 ); }
		public static function ask( $req, array $read ) { return rest_ensure_response( array( 'ok' => true, 'route' => 'signs', 'text' => $req->get_param( 'text' ), 'read' => $read['what'] ) ); }
	}
	ZRP_Zones::$list = array( $old );
	zdz_test_rpt_ok( 'a door-hanger sentence is answered by the part that plans routes', ZDZ_Test_Rpt::call( 'ask', array( 'text' => 'hang door hangers in Northtown', 'cut' => 1 ) )['asked'], array( $ann, 'hang door hangers in Northtown', ZRP_Plan::today(), 'hangers', 1, true ) );
	zdz_test_rpt_ok( 'a yard-sign one by the part that places them', ZDZ_Test_Rpt::call( 'ask', array( 'text' => 'put out six yard signs in Northtown' ) ), array( 'ok' => true, 'route' => 'signs', 'text' => 'put out six yard signs in Northtown', 'read' => 'signs' ) );
	zdz_test_rpt_ok( 'and the front is told that yard signs are there', apply_filters( 'zrp_boot', array(), $ann )['trailer']['yard'], array( 'on' => 1 ) );
}

ZDZ_Test_Rpt::close();
echo ( $checks - $failed ) . " of $checks checks passed\n";
exit( $failed ? 1 : 0 );
