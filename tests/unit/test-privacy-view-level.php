<?php
/**
 * The level "Aggregate figures" of an account in Privacy View, and the chat's switch in it (ZDZ_Privacy_View_Level), over
 * WordPress's own order of writing user meta: its filters, its actions, its cache, and a database that can say no.
 *
 *   - One reader each: exactly 'aggregate' while Privacy View is on; the chat is totals only unless the switch says 'off'.
 *   - One writer each: an administrator acting as themselves, never for their own account; what is said is what is stored.
 *   - Every other write of either value is refused; a removal is allowed, and told when it changed something.
 *   - The level goes with its Privacy View, however that is switched, and never comes back with it.
 *   - Before any plugin loads, every Privacy View account the cookies name must be at the level.
 *
 * It needs user meta functions with WordPress's hooks, which the unit suite's stand-ins do not have, so it runs in a
 * process of its own (PrivacyViewLevelTest runs it).
 *
 * Run: php tests/unit/test-privacy-view-level.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
error_reporting( E_ALL );
ini_set( 'error_log', '/dev/null' );
$raised = array();
set_error_handler( function ( $no, $msg, $file, $line ) use ( &$raised ) {
	$raised[] = basename( $file ) . ':' . $line . ' ' . $msg;
	return true;
} );

define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
$pass = 0;
$fail = 0;
function ok( $c, $w, $d = null ) {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok    $w\n";
	} else {
		$fail++;
		echo "  FAIL  $w" . ( null !== $d ? ' -- ' . substr( (string) json_encode( $d, JSON_UNESCAPED_UNICODE ), 0, 700 ) : '' ) . "\n";
	}
}

/* ------------------------------------------------------------------ hooks */
$HOOKS = array();
function add_filter( $hook, $cb, $prio = 10, $n = 1 ) {
	global $HOOKS;
	$HOOKS[ $hook ][ $prio ][] = array( $cb, $n );
	ksort( $HOOKS[ $hook ] );
	return true;
}
function add_action( $hook, $cb, $prio = 10, $n = 1 ) { return add_filter( $hook, $cb, $prio, $n ); }
function apply_filters( $hook, $v = null, ...$a ) {
	global $HOOKS;
	foreach ( $HOOKS[ $hook ] ?? array() as $list ) {
		foreach ( $list as $c ) {
			$v = call_user_func_array( $c[0], array_slice( array_merge( array( $v ), $a ), 0, $c[1] ) );
		}
	}
	return $v;
}
function do_action( $hook, ...$a ) {
	global $HOOKS;
	foreach ( $HOOKS[ $hook ] ?? array() as $list ) {
		foreach ( $list as $c ) {
			call_user_func_array( $c[0], array_slice( $a, 0, $c[1] ) );
		}
	}
}
function has_filter( $hook ) { global $HOOKS; return isset( $HOOKS[ $hook ] ); }

/* ------------------------------------------------------------------ user meta, written the way WordPress writes it */
/** The rows of the meta table; $STUCK keeps a key's rows as they are whatever is asked (a database that says no). */
final class ZDZ_Test_Lvl_Db {
	public $users      = 'wp_users';
	public $usermeta   = 'wp_usermeta';
	public $prefix     = 'wp_';
	public $last_error = '';
	public $rows       = array();
	public $stuck      = array();
	public $silent     = false;   // no answer at all
	public $logins     = array( 9 => 'viewer', 8 => 'second', 7 => 'morgan' );
	private $next      = 1;
	public function prepare( $sql, ...$a ) { return array( $sql, $a ); }
	public function get_col( $q ) {
		list( $sql, $a ) = $q;
		$out = array();
		foreach ( $this->rows as $r ) {
			if ( $r[1] === $a[0] && $r[2] === $a[1] ) {
				$out[] = $r[3];
			}
		}
		return $out;
	}
	public function get_results( $q ) {
		if ( $this->silent ) {
			$this->last_error = 'gone away';
			return array();
		}
		list( $sql, $a ) = $q;
		$out = array();
		foreach ( $this->rows as $r ) {
			if ( $r[2] === $a[0] && $r[3] === $a[1] ) {
				$out[] = array( 'id' => (string) $r[1], 'login' => $this->logins[ $r[1] ] ?? 'user' . $r[1] );
			}
		}
		return $out;
	}
	public function add( $uid, $key, $v ) {
		if ( in_array( $key, $this->stuck, true ) ) {
			return 0;
		}
		$this->rows[ $this->next ] = array( $this->next, (int) $uid, $key, $v );
		return $this->next++;
	}
	public function ids( $uid, $key ) {
		return array_keys( array_filter( $this->rows, function ( $r ) use ( $uid, $key ) { return ( 0 === (int) $uid || $r[1] === (int) $uid ) && 0 === strcasecmp( $r[2], $key ); } ) );
	}
}
$wpdb  = new ZDZ_Test_Lvl_Db();
$CACHE = array();
function wp_cache_delete( $id, $group = '' ) { global $CACHE; unset( $CACHE[ $id ] ); return true; }
function get_user_meta( $uid, $key, $single = false ) {
	global $wpdb, $CACHE;
	if ( ! isset( $CACHE[ $uid ] ) ) {
		$CACHE[ $uid ] = array();
		foreach ( $wpdb->rows as $r ) {
			if ( $r[1] === (int) $uid ) {
				$CACHE[ $uid ][ $r[2] ][] = $r[3];
			}
		}
	}
	$all = $CACHE[ $uid ][ $key ] ?? array();
	return $single ? ( $all[0] ?? '' ) : $all;
}
function add_user_meta( $uid, $key, $v, $unique = false ) {
	global $wpdb;
	$check = apply_filters( 'add_user_metadata', null, $uid, $key, $v, $unique );
	if ( null !== $check ) {
		return $check;
	}
	do_action( 'add_user_meta', $uid, $key, $v );
	$id = $wpdb->add( $uid, $key, $v );
	wp_cache_delete( $uid );
	do_action( 'added_user_meta', $id, $uid, $key, $v );
	return $id;
}
function update_user_meta( $uid, $key, $v, $prev = '' ) {
	global $wpdb;
	$check = apply_filters( 'update_user_metadata', null, $uid, $key, $v, $prev );
	if ( null !== $check ) {
		return (bool) $check;
	}
	$ids = $wpdb->ids( $uid, $key );
	if ( ! $ids ) {
		return add_user_meta( $uid, $key, $v );
	}
	if ( 1 === count( $ids ) && $wpdb->rows[ $ids[0] ][3] === $v ) {
		return false;   // the same value again: WordPress writes nothing and says nothing
	}
	foreach ( $ids as $id ) {
		do_action( 'update_user_meta', $id, $uid, $key, $v );
	}
	foreach ( $ids as $id ) {
		if ( ! in_array( $wpdb->rows[ $id ][2], $wpdb->stuck, true ) ) {
			$wpdb->rows[ $id ][3] = $v;
		}
	}
	wp_cache_delete( $uid );
	foreach ( $ids as $id ) {
		do_action( 'updated_user_meta', $id, $uid, $key, $v );
	}
	return true;
}
function delete_metadata( $type, $uid, $key, $v = '', $all = false ) {
	global $wpdb, $CACHE;
	$ids = $wpdb->ids( $all ? 0 : $uid, $key );
	if ( ! $ids ) {
		return false;
	}
	do_action( 'delete_user_meta', $ids, $uid, $key, $v );
	foreach ( $ids as $id ) {
		if ( ! in_array( $wpdb->rows[ $id ][2], $wpdb->stuck, true ) ) {
			unset( $wpdb->rows[ $id ] );
		}
	}
	$CACHE = array();
	do_action( 'deleted_user_meta', $ids, $uid, $key, $v );
	return true;
}
function delete_user_meta( $uid, $key, $v = '' ) { return delete_metadata( 'user', $uid, $key, $v ); }
function get_metadata_by_mid( $type, $id ) { global $wpdb; $r = $wpdb->rows[ $id ] ?? null; return $r ? (object) array( 'umeta_id' => $r[0], 'user_id' => $r[1], 'meta_key' => $r[2], 'meta_value' => $r[3] ) : false; }
function update_metadata_by_mid( $type, $id, $v, $key = false ) {
	global $wpdb;
	$check = apply_filters( 'update_user_metadata_by_mid', null, $id, $v, $key );
	if ( null !== $check ) {
		return (bool) $check;
	}
	$wpdb->rows[ $id ][3] = $v;
	if ( is_string( $key ) ) {
		$wpdb->rows[ $id ][2] = $key;
	}
	wp_cache_delete( $wpdb->rows[ $id ][1] );
	return true;
}

/* ------------------------------------------------------------------ people, the page, the logs */
$ME     = 7;
$CAPS   = array( 7 => array( 'manage_options', 'edit_users' ), 4 => array( 'manage_options', 'edit_users' ), 9 => array( 'manage_options' ), 3 => array( 'edit_users' ), 8 => array() );
$NAMES  = array( 7 => 'Morgan', 4 => 'Robin', 9 => 'Privacy Account', 8 => 'Second Account', 3 => 'Casey' );
$SHARED = array();
$ALERTS = array();
$AUDIT  = array();
$OPTS   = array();
function get_current_user_id() { global $ME; return $ME; }
function user_can( $u, $cap ) { global $CAPS; $id = is_object( $u ) ? (int) $u->ID : (int) $u; return in_array( $cap, $CAPS[ $id ] ?? array(), true ); }
function current_user_can( $cap ) { return user_can( get_current_user_id(), $cap ); }
function get_userdata( $id ) { global $NAMES; return isset( $NAMES[ $id ] ) ? (object) array( 'ID' => $id, 'display_name' => $NAMES[ $id ], 'user_login' => strtolower( $NAMES[ $id ] ), 'roles' => array() ) : false; }
function get_users( $q = array() ) {
	global $NAMES, $wpdb, $CAPS;
	$out = array();
	foreach ( $NAMES as $id => $n ) {
		if ( isset( $q['meta_key'] ) && ! array_filter( $wpdb->rows, function ( $r ) use ( $id, $q ) { return $r[1] === $id && $r[2] === $q['meta_key'] && $r[3] === $q['meta_value']; } ) ) {
			continue;
		}
		if ( isset( $q['capability'] ) && ! in_array( $q['capability'], $CAPS[ $id ] ?? array(), true ) ) {
			continue;
		}
		$out[] = (object) array( 'ID' => $id, 'display_name' => $n );
	}
	return $out;
}
function get_option( $k, $d = false ) { global $OPTS; return $OPTS[ $k ] ?? $d; }
function update_option( $k, $v ) { global $OPTS; $OPTS[ $k ] = $v; return true; }
function delete_option( $k ) { global $OPTS; unset( $OPTS[ $k ] ); return true; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_nonce_field( $a, $n = '_wpnonce' ) { echo '<input type="hidden" name="' . $n . '" value="nonce-' . $a . '">'; }
function wp_verify_nonce( $n, $a ) { return $n === 'nonce-' . $a ? 1 : false; }
function check_admin_referer( $a ) {
	if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $a ) {
		throw new RuntimeException( 'nonce: ' . $a );
	}
	return 1;
}
final class ZDZ_User_Roles {
	public static function is_shared_device( $id ) { global $SHARED; return in_array( (int) $id, $SHARED, true ); }
}
final class ZDZ_Alert_Router {
	public static function send( $type, $to, $title, $words, $src = array() ) { global $ALERTS; $ALERTS[] = array( $type, $to, $title, $words, $src ); return array( 'in_app' ); }
}
final class ZDZ_Admin_Dashboard {
	public static function log_action( $uid, $type, $detail = '' ) { global $AUDIT; $AUDIT[] = array( $uid, $type, $detail ); }
}

require dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-privacy-view.php';
ZDZ_Privacy_View_Level::boot();

const LEVEL = 'zdz_privacy_view_level';
const CHAT  = 'zdz_privacy_view_chat';
const FLAG  = 'zdz_privacy_view';

/** A new request: only the two accounts' Privacy View on, unless told otherwise; nothing said yet. */
function fresh( array $rows = array( array( 9, FLAG, '1' ) ) ) {
	global $wpdb, $CACHE, $ALERTS, $AUDIT, $ME, $SHARED;
	$wpdb->rows   = array();
	$wpdb->stuck  = array();
	$wpdb->silent = false;
	$CACHE        = array();
	foreach ( $rows as $r ) {
		$wpdb->add( $r[0], $r[1], $r[2] );
	}
	$ALERTS = array();
	$AUDIT  = array();
	$ME     = 7;
	$SHARED = array();
	$_POST  = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	ZDZ_Privacy_View_Level::forget();
}
/** What is stored under a key for an account: a list. */
function stored( $uid, $key ) { global $wpdb; return array_values( array_map( function ( $r ) { return $r[3]; }, array_filter( $wpdb->rows, function ( $r ) use ( $uid, $key ) { return $r[1] === $uid && $r[2] === $key; } ) ) ); }
/** Whom the last change was told to. */
function told() { global $ALERTS; $t = array_map( function ( $a ) { return $a[1]; }, $ALERTS ); sort( $t ); return $t; }

echo "\n== one reader each ==\n";
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ), array( 8, LEVEL, 'aggregate' ) ) );
ok( 'aggregate' === ZDZ_Privacy_View::level( 9 ), 'Privacy View on and the exact word stored: the level' );
ok( '' === ZDZ_Privacy_View::level( 8 ), 'the word stored with Privacy View off means nothing' );
ok( '' === ZDZ_Privacy_View::level( 0 ) && '' === ZDZ_Privacy_View::level(), 'nobody, and the signed-in administrator: no level' );
$bad = array();
foreach ( array( 'Aggregate', 'aggregate ', ' aggregate', 'AGGREGATE', '1', '', true, array( 'aggregate' ) ) as $v ) {
	fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, $v ) ) );
	if ( '' !== ZDZ_Privacy_View::level( 9 ) ) {
		$bad[] = $v;
	}
}
ok( ! $bad, 'any other stored value is no level', $bad );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
$ME = 9;
ok( ZDZ_Privacy_View::chat_aggregate( 9 ) && ZDZ_Privacy_View::chat_aggregate() && ZDZ_Privacy_View::chat_aggregate( '9' ), 'at the level with no switch stored, the chat is totals only (on by default), by id and for the signed-in account' );
ok( ! ZDZ_Privacy_View::chat_aggregate( -9 ), 'a negative id is nobody' );
$bad = array();
foreach ( array( 'off' => false, 'OFF' => true, 'off ' => true, '0' => true, 'no' => true, 'on' => true, '' => true ) as $v => $want ) {
	fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ), array( 9, CHAT, (string) $v ) ) );
	if ( $want !== ZDZ_Privacy_View::chat_aggregate( 9 ) ) {
		$bad[] = $v;
	}
}
ok( ! $bad, 'only exactly "off" turns the switch off; every other value is on', $bad );
fresh( array( array( 9, FLAG, '1' ), array( 9, CHAT, '' ) ) );
ok( ! ZDZ_Privacy_View::chat_aggregate( 9 ), 'without the level the chat is never totals only' );

echo "\n== who may set it ==\n";
fresh();
$said = ZDZ_Privacy_View::set_level( 9, 'aggregate' );
ok( array( 'aggregate' ) === stored( 9, LEVEL ) && 0 === strpos( $said, 'Aggregate figures is on' ), 'an administrator, acting as themselves, turns it on', $said );
ok( array( 4, 7 ) === told(), 'every administrator is told, never the account itself', $ALERTS );
ok( 1 === count( $AUDIT ) && array( 7, 'privacy_view_level' ) === array_slice( $AUDIT[0], 0, 2 ) && 'Account #9: aggregate figures on' === $AUDIT[0][2], 'and one line is logged', $AUDIT );
ok( false !== strpos( $ALERTS[0][3], 'Privacy Account' ) && false !== strpos( $ALERTS[0][3], 'Morgan' ) && false !== strpos( $ALERTS[0][3], 'turn Aggregate figures off' ), 'the notice names the account, who did it, and what to do about it', $ALERTS[0] );
$cases = array(
	'a team member who may edit people but not manage the site' => array( 3, array(), array( array( 9, FLAG, '1' ) ) ),
	'the account itself'                                        => array( 9, array(), array( array( 9, FLAG, '1' ) ) ),
	'another account in Privacy View'                           => array( 4, array(), array( array( 9, FLAG, '1' ), array( 4, FLAG, '1' ) ) ),
	'the shared device'                                         => array( 7, array( 7 ), array( array( 9, FLAG, '1' ) ) ),
	'nobody'                                                    => array( 0, array(), array( array( 9, FLAG, '1' ) ) ),
);
foreach ( $cases as $who => $c ) {
	fresh( $c[2] );
	list( $ME, $SHARED ) = array( $c[0], $c[1] );
	$said = ZDZ_Privacy_View::set_level( 9, 'aggregate' );
	ok( array() === stored( 9, LEVEL ) && 0 === strpos( $said, 'Not changed: only an administrator' ) && ! $ALERTS, $who . ': not changed, and nobody is told otherwise', $said );
}
fresh( array( array( 7, FLAG, '1' ) ) );
$ME = 4;
fresh( array() );
ok( 0 === strpos( ZDZ_Privacy_View::set_level( 7, 'aggregate' ), 'Not changed: only' ), 'never for one\'s own account' );
ok( 0 === strpos( ZDZ_Privacy_View::set_level( 9, 'aggregate' ), 'Not changed: Aggregate figures needs Privacy View on' ) && ! stored( 9, LEVEL ), 'never without Privacy View' );
fresh();
ok( 'Not changed: that is not a level.' === ZDZ_Privacy_View::set_level( 9, 'everything' ) && 'Not changed: that is not a level.' === ZDZ_Privacy_View::set_level( 9, array( 'aggregate' ) ) && ! stored( 9, LEVEL ), 'nor to anything that is not a level' );
ok( 'Nothing to change.' === ZDZ_Privacy_View::set_level( 9, '' ) && ! $ALERTS, 'off when it is off: nothing written, nobody told' );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
$said = ZDZ_Privacy_View::set_level( 9, '' );
ok( ! stored( 9, LEVEL ) && 'Aggregate figures is off for this account.' === $said && array( 4, 7 ) === told(), 'turned off, and told', $said );

echo "\n== what is said is what is stored ==\n";
fresh();
$wpdb->stuck = array( LEVEL );
$said = ZDZ_Privacy_View::set_level( 9, 'aggregate' );
ok( false !== strpos( $said, 'still off' ) && ! $ALERTS && '' === ZDZ_Privacy_View::level( 9 ), 'a write the database refused is said, and nobody hears it was turned on', $said );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
$wpdb->stuck = array( LEVEL );
$said = ZDZ_Privacy_View::set_level( 9, '' );
ok( false !== strpos( $said, 'still on' ) && ! $ALERTS && 'aggregate' === ZDZ_Privacy_View::level( 9 ), 'nor that it was turned off', $said );
fresh( array( array( 9, FLAG, '1' ), array( 9, CHAT, 'off' ) ) );
$wpdb->stuck = array( CHAT );
$said = ZDZ_Privacy_View::set_level( 9, 'aggregate' );
ok( false !== strpos( $said, 'chat switch is still off' ) && false !== strpos( $ALERTS[0][3], 'chat switch is still off' ), 'a chat switch left off that could not be cleared is said, on the page and in the notice', array( $said, $ALERTS[0] ?? null ) );

echo "\n== the chat's switch ==\n";
fresh( array( array( 9, FLAG, '1' ), array( 9, CHAT, 'off' ) ) );
ZDZ_Privacy_View::set_level( 9, 'aggregate' );
ok( ! stored( 9, CHAT ) && ZDZ_Privacy_View::chat_aggregate( 9 ), 'the level always starts with the chat on totals only: a switch left off is cleared' );
$ALERTS = array();
$said   = ZDZ_Privacy_View::set_chat( 9, false );
ok( array( 'off' ) === stored( 9, CHAT ) && ! ZDZ_Privacy_View::chat_aggregate( 9 ) && 0 === strpos( $said, 'The chat is not totals only' ) && array( 4, 7 ) === told(), 'an administrator takes it off, and every administrator is told', $said );
ok( 'Nothing to change.' === ZDZ_Privacy_View::set_chat( 9, 'off' ), 'off again: nothing to change' );
$said = ZDZ_Privacy_View::set_chat( 9, 'on' );
ok( ! stored( 9, CHAT ) && ZDZ_Privacy_View::chat_aggregate( 9 ) && 0 === strpos( $said, 'The chat is totals only' ), 'and on: nothing is stored, the narrow way', $said );
fresh();
ok( 0 === strpos( ZDZ_Privacy_View::set_chat( 9, false ), 'Not changed: the chat switch can be turned off only' ) && ! stored( 9, CHAT ), 'it cannot be turned off without the level' );
ok( 0 === strpos( ZDZ_Privacy_View::set_chat( 9, 'maybe' ), 'Not changed: that is not a setting' ), 'nor set to anything else' );
$ME = 9;
ok( 0 === strpos( ZDZ_Privacy_View::set_chat( 9, true ), 'Not changed: only an administrator' ), 'nor by the account itself' );

echo "\n== no other writer ==\n";
fresh();
$ways = array(
	'update_user_meta'      => function () { update_user_meta( 9, LEVEL, 'aggregate' ); },
	'add_user_meta'         => function () { add_user_meta( 9, LEVEL, 'aggregate' ); },
	'the key in capitals'   => function () { update_user_meta( 9, strtoupper( LEVEL ), 'aggregate' ); },
	'the key with a space'  => function () { update_user_meta( 9, LEVEL . ' ', 'aggregate' ); },
	'the chat\'s switch'    => function () { update_user_meta( 9, CHAT, 'off' ); },
	'a row by its id'       => function () { global $wpdb; $id = $wpdb->add( 9, 'example_note', 'x' ); update_metadata_by_mid( 'user', $id, 'aggregate', LEVEL ); },
);
foreach ( $ways as $w => $fn ) {
	fresh();
	$fn();
	ok( ! stored( 9, LEVEL ) && ! stored( 9, CHAT ) && ! stored( 9, strtoupper( LEVEL ) ) && ! stored( 9, LEVEL . ' ' ) && '' === ZDZ_Privacy_View::level( 9 ), $w . ': refused', $wpdb->rows );
}
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ), array( 9, CHAT, 'off' ) ) );
update_user_meta( 9, CHAT, 'on' );
ok( array( 'off' ) === stored( 9, CHAT ), 'even the narrow way is not written by other code' );
update_user_meta( 9, 'example_note', 'x' );
ok( array( 'x' ) === stored( 9, 'example_note' ), 'any other value is written as always' );

echo "\n== the level goes with its Privacy View ==\n";
foreach ( array( 'removed' => function () { delete_user_meta( 9, FLAG ); }, 'written off' => function () { update_user_meta( 9, FLAG, '' ); } ) as $how => $fn ) {
	fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
	$fn();
	ok( ! stored( 9, LEVEL ) && 1 <= count( $ALERTS ) && false !== strpos( $ALERTS[0][2], 'because Privacy View was switched' ), 'Privacy View ' . $how . ' by other code: the level is gone, and that is told', array( $wpdb->rows, $ALERTS ) );
	$ALERTS = array();
	update_user_meta( 9, FLAG, '1' );
	ok( '' === ZDZ_Privacy_View::level( 9 ) && ! $ALERTS, '... and Privacy View back on brings no level with it, and no notice' );
}
fresh( array( array( 9, LEVEL, 'aggregate' ) ) );
update_user_meta( 9, FLAG, '1' );
ok( ! stored( 9, LEVEL ) && '' === ZDZ_Privacy_View::level( 9 ), 'a level left from before never comes with Privacy View' );
fresh( array( array( 9, LEVEL, 'junk' ) ) );
update_user_meta( 9, FLAG, '1' );
ok( ! stored( 9, LEVEL ) && ! $ALERTS, '... nor does anything else left there, and nobody is told of a level that never was one' );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
update_user_meta( 9, FLAG, 1 );
ok( array( 'aggregate' ) === stored( 9, LEVEL ) && ! $ALERTS, 'a write that leaves Privacy View as it was changes nothing' );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ), array( 8, FLAG, '1' ), array( 8, LEVEL, 'aggregate' ) ) );
delete_metadata( 'user', 0, FLAG, '', true );
ok( ! stored( 9, LEVEL ) && ! stored( 8, LEVEL ), 'every account\'s flag removed at once: every level goes', $wpdb->rows );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
$wpdb->stuck = array( LEVEL );
delete_user_meta( 9, FLAG );
ok( $ALERTS && false !== strpos( $ALERTS[0][2], 'still on' ), 'a level that could not be removed is told as still on', $ALERTS );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
delete_user_meta( 9, LEVEL );
ok( ! stored( 9, LEVEL ) && $ALERTS && false !== strpos( $ALERTS[0][2], 'removed by other code' ), 'the level\'s own row removed by other code: allowed, and told', $ALERTS );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
do_action( 'delete_user', 9 );
delete_user_meta( 9, LEVEL );
delete_user_meta( 9, FLAG );
do_action( 'deleted_user', 9 );
ok( ! stored( 9, LEVEL ) && ! $ALERTS, 'an account being deleted takes its level with it, and nobody is told' );

echo "\n== the profile screen ==\n";
$save = function ( $uid, array $post ) {
	$_POST = array( 'zdz_privacy_view_nonce' => 'nonce-zdz_privacy_view_' . $uid ) + $post;
	ZDZ_Privacy_View::profile_save( $uid );
	$err = new class() { public $said = array(); public function add( $c, $m ) { $this->said[] = $m; } };
	do_action( 'user_profile_update_errors', $err, true, (object) array( 'ID' => $uid ) );
	return $err->said;
};
fresh( array() );
$e = $save( 9, array( FLAG => '1', LEVEL => 'aggregate' ) );
ok( array( '1' ) === stored( 9, FLAG ) && array( 'aggregate' ) === stored( 9, LEVEL ) && ! $e, 'both boxes ticked: both on', array( $wpdb->rows, $e ) );
$e = $save( 9, array( FLAG => '1' ) );
ok( ! stored( 9, LEVEL ) && array( '1' ) === stored( 9, FLAG ) && ! $e, 'the level\'s box cleared: off, Privacy View stays' );
$save( 9, array( FLAG => '1', LEVEL => 'aggregate' ) );
$e = $save( 9, array( LEVEL => 'aggregate' ) );
ok( ! stored( 9, FLAG ) && ! stored( 9, LEVEL ) && ! $e, 'Privacy View cleared: the level goes, whatever its box says' );
fresh( array( array( 9, LEVEL, 'aggregate' ) ) );
$save( 9, array( FLAG => '1' ) );
ok( '' === ZDZ_Privacy_View::level( 9 ), 'a level left from before does not come back with the tick' );
fresh( array( array( 9, FLAG, '1' ) ) );
$ME = 3;
$e  = $save( 9, array( FLAG => '1', LEVEL => 'aggregate' ) );
ok( ! stored( 9, LEVEL ) && 1 === count( $e ) && false !== strpos( $e[0], 'only an administrator' ), 'someone who may edit people but not manage the site: the level is not changed, and the screen says so', $e );
$e = $save( 9, array() );
ok( ! stored( 9, FLAG ) && ! $e, '... but may still switch Privacy View itself off' );
fresh( array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ) ) );
$ME = 3;
$save( 9, array() );
ok( ! stored( 9, FLAG ) && ! stored( 9, LEVEL ), '... and the level goes with it' );
fresh();
$_POST = array( 'zdz_privacy_view_nonce' => array( 'nonce-zdz_privacy_view_9' ), LEVEL => 'aggregate', FLAG => '1' );
ZDZ_Privacy_View::profile_save( 9 );
ok( ! stored( 9, LEVEL ), 'a nonce that is a list is no nonce' );
ob_start();
ZDZ_Privacy_View::profile_field( (object) array( 'ID' => 9 ) );
$h = (string) ob_get_clean();
ok( false !== strpos( $h, 'name="zdz_privacy_view_level" value="aggregate"' ) && false !== strpos( $h, 'name="zdz_privacy_view_nonce"' ), 'the profile draws both boxes and the nonce' );

echo "\n== Zorderz → Privacy View ==\n";
$page = function ( array $post = array() ) {
	$_POST                     = $post;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	ob_start();
	try {
		ZDZ_Privacy_View_Level::render();
	} finally {
		$out = (string) ob_get_clean();
	}
	return $out;
};
fresh();
$h = $page();
ok( false !== strpos( $h, 'Turn on Aggregate figures' ) && false !== strpos( $h, 'No passkey is required of it, so Charts stays closed' ) && false === strpos( $h, 'The chat: totals only.</strong>' ), 'an account without the level: its button, and that Charts stays closed without a passkey' );
$h = $page( array( '_wpnonce' => 'nonce-zdz_pv_level_9', 'zdz_pv_level_uid' => '9', 'zdz_pv_level_to' => 'aggregate' ) );
ok( array( 'aggregate' ) === stored( 9, LEVEL ) && false !== strpos( $h, 'Aggregate figures is on for this account' ) && false !== strpos( $h, 'Take the chat off totals only' ), 'the button turns it on, says so, and the chat\'s button appears', $wpdb->rows );
$h = $page( array( '_wpnonce' => 'nonce-zdz_pv_chat_9', 'zdz_pv_chat_uid' => '9', 'zdz_pv_chat_to' => 'off' ) );
ok( array( 'off' ) === stored( 9, CHAT ) && false !== strpos( $h, 'Set the chat to totals only' ), 'the chat\'s button takes it off' );
$h = $page( array( '_wpnonce' => 'nonce-zdz_pv_level_9', 'zdz_pv_level_uid' => '9', 'zdz_pv_level_to' => '' ) );
ok( ! stored( 9, LEVEL ), 'and off again' );
$threw = '';
try {
	$page( array( '_wpnonce' => 'nonce-zdz_pv_level_8', 'zdz_pv_level_uid' => '9', 'zdz_pv_level_to' => 'aggregate' ) );
} catch ( RuntimeException $x ) {
	$threw = $x->getMessage();
}
ok( 'nonce: zdz_pv_level_9' === $threw && ! stored( 9, LEVEL ), 'another account\'s nonce is no nonce', $threw );
$SHARED = array( 7 );
$h      = $page();
ok( false === strpos( $h, '<button' ) && false !== strpos( $h, 'Only an administrator signed in as themselves' ), 'someone who may not set it gets no button' );

echo "\n== the second reader's switch, and the test customer's mark ==\n";
$part = function ( $class, $fn, array $post = array() ) {
	$_POST                     = $post;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	$m = new ReflectionMethod( $class, $fn );
	$m->setAccessible( true );
	ob_start();
	try {
		$m->invoke( null );
	} finally {
		$out = (string) ob_get_clean();
	}
	return $out;
};
fresh();
$net = array( '_wpnonce' => 'nonce-zdz_pv_net' );
$h   = $part( 'ZDZ_Privacy_View_Net', 'render' );
ok( ! ZDZ_Privacy_View_Net::on() && false !== strpos( $h, 'The second reader is off.' ) && false !== strpos( $h, 'No app on this site connects it to a hub yet' ), 'off by default, and the page says that no app connects it to a hub' );
add_filter( 'zdz_charts_pv_scrub', function ( $x ) { return $x; } );
$h = $part( 'ZDZ_Privacy_View_Net', 'render', $net + array( 'zdz_pv_net_to' => 'on' ) );
ok( ZDZ_Privacy_View_Net::on() && false !== strpos( $h, 'The second reader is on.' ) && false === strpos( $h, 'No app on this site' ) && false !== strpos( $h, 'Turn it off' ), 'an administrator acting as themselves switches it on' );
ok( array( 7, 'privacy_view_second_reader', 'The second reader was turned on' ) === end( $AUDIT ), 'and the audit log says who did', $AUDIT );
$rows = count( $AUDIT );
foreach ( array( 'anything', 'ON', '', array( 'off' ) ) as $word ) {
	$part( 'ZDZ_Privacy_View_Net', 'render', $net + array( 'zdz_pv_net_to' => $word ) );
	ok( ZDZ_Privacy_View_Net::on(), 'a word that is neither "on" nor "off" changes nothing: ' . json_encode( $word ) );
}
$part( 'ZDZ_Privacy_View_Net', 'render', $net + array( 'zdz_pv_net_to' => 'on' ) );
ok( $rows === count( $AUDIT ), 'nor does the word it already stands at' );
$part( 'ZDZ_Privacy_View_Net', 'render', $net + array( 'zdz_pv_net_to' => 'off' ) );
ok( ! ZDZ_Privacy_View_Net::on() && 'The second reader was turned off' === end( $AUDIT )[2], '"off" switches it off, on record' );
foreach ( array( 'a team member' => 3, 'the account itself' => 9 ) as $who => $id ) {
	$ME = $id;
	$h  = $part( 'ZDZ_Privacy_View_Net', 'render', $net + array( 'zdz_pv_net_to' => 'on' ) );
	ok( ! ZDZ_Privacy_View_Net::on() && false === strpos( $h, '<button' ), $who . ' does not, and gets no button' );
}
$ME    = 7;
$threw = '';
try {
	$part( 'ZDZ_Privacy_View_Net', 'render', array( 'zdz_pv_net_to' => 'on' ) );
} catch ( RuntimeException $x ) {
	$threw = $x->getMessage();
}
ok( 'nonce: zdz_pv_net' === $threw && ! ZDZ_Privacy_View_Net::on(), 'nor anyone without its nonce' );
$mark = array( '_wpnonce' => 'nonce-zdz_pv_test_mark' );
$h    = $part( 'ZDZ_Privacy_View', 'render_test_mark', $mark + array( 'zdz_pv_test_mark' => ' Practice  Person ' ) );
ok( 'Practice Person' === ZDZ_Privacy_View::test_mark() && false !== strpos( $h, 'Saved.' ), 'the test customer\'s mark is saved, held to its shape', $OPTS );
$h = $part( 'ZDZ_Privacy_View', 'render_test_mark', $mark + array( 'zdz_pv_test_mark' => 'ab' ) );
ok( 'Practice Person' === ZDZ_Privacy_View::test_mark() && false !== strpos( $h, 'Not saved' ), 'one that is no mark is not, and the page says why' );
$part( 'ZDZ_Privacy_View', 'render_test_mark', $mark + array( 'zdz_pv_test_mark' => '' ) );
ok( 'Test Customer' === ZDZ_Privacy_View::test_mark() && ! isset( $OPTS['zdz_test_mark'] ), 'cleared: the apps\' own setting, or the usual words' );

echo "\n== before any plugin loads ==\n";
$all = array( array( 9, FLAG, '1' ), array( 9, LEVEL, 'aggregate' ), array( 8, FLAG, '1' ) );
fresh( $all );
ok( ZDZ_Privacy_View_Level::every_named( array( 'Viewer' ) ), 'the one account the cookies name is at the level' );
ok( ! ZDZ_Privacy_View_Level::every_named( array( 'viewer', 'second' ) ), 'a second named account that is not: no' );
ok( ZDZ_Privacy_View_Level::every_named( array( 'viewer', 'morgan', 'nobody-here' ) ), 'names that are no Privacy View account say nothing' );
ok( ! ZDZ_Privacy_View_Level::every_named( array( 'morgan' ) ) && ! ZDZ_Privacy_View_Level::every_named( array() ), 'no Privacy View account named: no' );
$wpdb->silent = true;
ok( ! ZDZ_Privacy_View_Level::every_named( array( 'viewer' ) ), 'no answer from the database: no' );

echo "\n== with a passkey service on the site ==\n";
if ( ! class_exists( 'ZDZ_Passkey', false ) ) {   // from here on, not from the start of the file
	final class ZDZ_Passkey {
		public static $may = true; public static $told = array();
		public static function may_manage( $u ) { return self::$may; }
		public static function required( $u ) { return true; }
		public static function changed( ...$a ) { self::$told[] = $a; }
	}
}
fresh();
ZDZ_Privacy_View::set_level( 9, 'aggregate' );
ok( ! $ALERTS && 1 === count( ZDZ_Passkey::$told ) && array( 9, 'aggregate figures on' ) === array_slice( ZDZ_Passkey::$told[0], 0, 2 ) && false === ZDZ_Passkey::$told[0][4], 'it keeps the account\'s event log and tells the administrators', ZDZ_Passkey::$told );
ZDZ_Passkey::$told = array();
delete_user_meta( 9, FLAG );
ok( 1 === count( ZDZ_Passkey::$told ) && true === ZDZ_Passkey::$told[0][4], 'a change made by other code is told as the site\'s own', ZDZ_Passkey::$told );
ZDZ_Passkey::$may = false;
fresh();
ok( 0 === strpos( ZDZ_Privacy_View::set_level( 9, 'aggregate' ), 'Not changed: only' ), 'and it has the last word on who acts as themselves' );
ok( false !== strpos( $page(), 'A passkey is required of it.' ), 'the page says a passkey is required' );

ok( ! $raised, 'PHP raised nothing through all of it', $raised );
echo $fail ? "\n$pass passed, $fail failed\n" : "\nAll {$pass} level assertions passed.\n";
exit( $fail ? 1 : 0 );
