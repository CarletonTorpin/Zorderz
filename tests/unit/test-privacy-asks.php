<?php
/**
 * ZDZ_Privacy_Asks: an account in Privacy View asks to see one photo; one administrator allows it for an hour, or denies it.
 *
 * The real class, its migration and the real ZDZ_Privacy_View over a small SQLite database, with WordPress stood in for:
 *   - who may ask, for which photo, with what reason; the limits; an ask nobody answers lapses;
 *   - one notice, of fixed words, to the one administrator chosen on the page; only they decide, once;
 *   - an approval opens that photo, for that account, for an hour, at its own address alone; it can be taken back at once;
 *   - the account's two requests, the administrator's three routes, and what each may learn;
 *   - when the chosen administrator changes, what still waits goes to the new one.
 *
 * It runs in a process of its own (PrivacyAsksTest runs it).
 *
 * Run: php tests/unit/test-privacy-asks.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) ) {
	echo "SKIPPED: this PHP has no SQLite.\n";
	exit( 0 );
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
define( 'ZDZ_REST_NS', 'zorderz/v1' );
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

/* ------------------------------------------------------------------ WordPress, stood in for */
final class ZDZ_Test_Asks_Db {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $insert_id  = 0;
	public $locked     = false;
	public $named      = true;   // has this database MySQL's named locks?
	public $locks      = array();
	public $options    = 'wp_options';
	private $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->query( 'CREATE TABLE wp_zdz_user_media ( id INTEGER PRIMARY KEY, user_id INTEGER, privacy TEXT, media_type TEXT, wp_attachment_id INTEGER, file_url TEXT, thumbnail_url TEXT, share_token TEXT, created_at TEXT, updated_at TEXT, captured_at TEXT, title TEXT, filename TEXT )' );
		$this->pdo->query( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )' );
	}
	public function prepare( $sql, ...$a ) {
		$i = 0;
		return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $a ) { $v = $a[ $i++ ]; return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v ); }, $sql );
	}
	private function run( $sql ) {
		$this->last_error = '';
		if ( preg_match( "/SELECT (GET_LOCK|RELEASE_LOCK)\( '([^']+)'/", $sql, $m ) ) {
			$this->locks[] = array( $m[1], $m[2] );
			return array( array( 'x' => $this->named ? ( 'GET_LOCK' === $m[1] && $this->locked ? '0' : '1' ) : '1=1' ) );   // what WordPress's SQLite layer answers
		}
		$sql = str_replace( 'INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql );
		if ( preg_match( "/SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) {
			return $this->run( "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '{$m[1]}'" );
		}
		if ( preg_match( '/^\s*CREATE TABLE/', $sql ) ) {   // the columns of the real statement, in SQLite's words
			$sql = preg_replace( array( '/BIGINT\(20\) UNSIGNED NOT NULL AUTO_INCREMENT/', '/BIGINT\(20\) UNSIGNED/', '/PRIMARY KEY \(`id`\),/', '/,\s*KEY `\w+` \([^)]*\)/', '/`id` INTEGER/' ), array( 'INTEGER', 'INTEGER', '', '', '`id` INTEGER PRIMARY KEY' ), $sql );
			$sql = preg_replace( '/,\s*\)/', ')', preg_replace( '/,\s*,/', ',', $sql ) );
		}
		try {
			$st = $this->pdo->query( $sql );
			return 0 === strpos( ltrim( $sql ), 'SELECT' ) ? $st->fetchAll( PDO::FETCH_ASSOC ) : $st->rowCount();
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
	public function query( $sql ) { return $this->run( $sql ); }
	public function get_results( $sql, $how = null ) { $r = $this->run( $sql ); return is_array( $r ) ? $r : array(); }
	public function get_row( $sql, $how = null ) { $r = $this->get_results( $sql ); return $r ? $r[0] : null; }
	public function get_var( $sql ) { $r = $this->get_row( $sql ); return $r ? reset( $r ) : null; }
	public function insert( $t, array $row, $f = null ) {
		$n = $this->run( "INSERT INTO {$t} (" . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_map( function ( $v ) { return $this->pdo->quote( (string) $v ); }, $row ) ) . ')' );
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $n;
	}
	public function update( $t, array $set, array $where, $f = null, $g = null ) { return 1; }
	public function get_charset_collate() { return ''; }
	public function suppress_errors( $x ) { return false; }
	public function get_col( $q ) { return array(); }
}
$wpdb    = new ZDZ_Test_Asks_Db();
$HOOKS   = array();
$OPTS    = array();
$ME      = 9;
$META    = array( 9 => array( 'zdz_privacy_view' => '1' ), 8 => array( 'zdz_privacy_view' => '1' ) );
$PEOPLE  = array( 7 => array( 'Morgan', true ), 4 => array( 'Robin', true ), 9 => array( 'Privacy Account', true ), 8 => array( 'Second Account', false ), 3 => array( 'Casey', false ), 6 => array( 'Shop Tablet', true ) );
$SENT    = array();
$ROUTES  = array();
$SHOWN   = array( 101, 102, 103, 104, 105, 106, 107 );   // the photos the example app shows the account
$ASKABLE = function ( $ok, $row, $uid ) { global $SHOWN; return $ok || ( 9 === $uid || 8 === $uid ) && in_array( (int) $row['id'], $SHOWN, true ); };
final class ZDZ_Test_Asks_Sent extends Exception { public $ok; public $data; public $status; public function __construct( $ok, $data, $status ) { parent::__construct( 'sent' ); $this->ok = $ok; $this->data = $data; $this->status = $status; } }
function add_action( $h, $cb, $p = 10, $n = 1 ) { global $HOOKS; $HOOKS[ $h ][] = $cb; return true; }
function add_filter( $h, $cb, $p = 10, $n = 1 ) { return add_action( $h, $cb, $p, $n ); }
function do_action( $h, ...$a ) { global $HOOKS; foreach ( $HOOKS[ $h ] ?? array() as $cb ) { call_user_func_array( $cb, $a ); } }
function apply_filters( $h, $v = null, ...$a ) {
	global $HOOKS, $ASKABLE;
	if ( 'zdz_privacy_view_askable' === $h ) {
		return null === $ASKABLE ? $v : $ASKABLE( $v, ...$a );
	}
	foreach ( $HOOKS[ $h ] ?? array() as $cb ) {
		$v = $cb( $v, ...$a );
	}
	return $v;
}
function get_option( $k, $d = false ) { global $OPTS; return $OPTS[ $k ] ?? $d; }
function update_option( $k, $v ) { global $OPTS; $old = $OPTS[ $k ] ?? null; $OPTS[ $k ] = $v; do_action( null === $old ? 'add_option_' . $k : 'update_option_' . $k, null === $old ? $k : $old, $v ); return true; }
function delete_option( $k ) { global $OPTS; unset( $OPTS[ $k ] ); return true; }
function get_current_user_id() { global $ME; return $ME; }
function get_user_meta( $u, $k, $s = false ) { global $META; return $META[ $u ][ $k ] ?? ''; }
function user_can( $u, $cap ) { global $PEOPLE; return 'manage_options' === $cap && ! empty( $PEOPLE[ (int) $u ][1] ); }
function current_user_can( $cap ) { return user_can( get_current_user_id(), $cap ); }
function get_userdata( $u ) { global $PEOPLE; return isset( $PEOPLE[ $u ] ) ? (object) array( 'ID' => $u, 'display_name' => $PEOPLE[ $u ][0], 'roles' => array() ) : false; }
function wp_verify_nonce( $n, $a ) { return $n === 'nonce-' . $a ? 1 : false; }
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== 'nonce-' . $a ) { throw new RuntimeException( 'nonce' ); } return 1; }
function wp_nonce_field( $a ) { echo '<input name="_wpnonce" value="nonce-' . $a . '">'; }
function wp_send_json_success( $d = null, $s = 200 ) { throw new ZDZ_Test_Asks_Sent( true, $d, $s ); }
function wp_send_json_error( $d = null, $s = 200 ) { throw new ZDZ_Test_Asks_Sent( false, $d, $s ); }
function register_rest_route( $ns, $r, $a ) { global $ROUTES; $ROUTES[ $ns . $r ] = $a; }
function rest_ensure_response( $x ) { return $x; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function wp_unslash( $s ) { return $s; }
function absint( $n ) { return abs( (int) $n ); }
function add_query_arg( $a, $u ) { return $u . '?' . http_build_query( $a ); }
function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
final class WP_Error {
	public $code; public $message; public $data;
	public function __construct( $c = '', $m = '', $d = '' ) { $this->code = $c; $this->message = $m; $this->data = $d; }
	public function get_error_message() { return $this->message; }
}
final class ZDZ_User_Roles { public static function is_shared_device( $u ) { return 6 === (int) $u; } }
final class ZDZ_User_Media {
	const TABLE = 'zdz_user_media';
	public static function secure_url( array $row, $size = 'full' ) { return 'https://app.example.com/?zdz_media=' . $row['id'] . '&t=' . $row['share_token'] . ( 'thumb' === $size ? '&s=thumb' : '' ); }
}
final class ZDZ_Alert_Router { public static function send( $type, $to, $title, $words, $src = array() ) { global $SENT; $SENT[] = compact( 'type', 'to', 'title', 'words', 'src' ); return array( 'in_app' ); } }
/** A REST request, as a route's callback is handed it. */
final class ZDZ_Test_Asks_Rest implements ArrayAccess {
	private $p; private $json;
	public function __construct( array $p, $json = null ) { $this->p = $p; $this->json = $json; }
	public function get_json_params() { return $this->json; }
	public function get_params() { return $this->p; }
	#[\ReturnTypeWillChange]
	public function offsetExists( $k ) { return isset( $this->p[ $k ] ); }
	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) { return $this->p[ $k ] ?? null; }
	#[\ReturnTypeWillChange]
	public function offsetSet( $k, $v ) { $this->p[ $k ] = $v; }
	#[\ReturnTypeWillChange]
	public function offsetUnset( $k ) { unset( $this->p[ $k ] ); }
}

$INC = dirname( __DIR__, 2 ) . '/zorderz';
require $INC . '/inc/class-zdz-privacy-view.php';
require $INC . '/inc/class-zdz-privacy-asks.php';
require $INC . '/db/migrate-privacy-asks.php';
ZDZ_Privacy_Asks::boot();

$photo = function ( $id, $privacy = 'team', $type = 'photo' ) {
	global $wpdb;
	$wpdb->insert( 'wp_zdz_user_media', array( 'id' => $id, 'user_id' => 3, 'privacy' => $privacy, 'media_type' => $type, 'wp_attachment_id' => 0, 'file_url' => 'https://app.example.com/f' . $id . '.jpg', 'thumbnail_url' => '', 'share_token' => 'tok' . $id . str_repeat( 'x', 24 ),
		'created_at' => '2026-01-02 09:00:00', 'updated_at' => '', 'captured_at' => 101 === $id ? '2026-01-01 08:00:00' : '', 'title' => 'Alex Riley front door', 'filename' => 'alex-riley.jpg' ) );
};
foreach ( array( 101 => array(), 102 => array( 'private' ), 103 => array( 'team', 'video' ), 104 => array( 'team', 'document' ), 105 => array( 'public', 'sketch' ), 106 => array(), 107 => array( 'team', 'image' ) ) as $id => $a ) {
	$photo( $id, ...$a );
}
$T0                     = 1767261600;   // a moment in January 2026
ZDZ_Privacy_Asks::$now  = $T0;
$ask                    = function ( $uid, $media, $why = 'to check the colour' ) { return ZDZ_Privacy_Asks::ask( $uid, $media, $why ); };
$row                    = function ( $id ) { global $wpdb; return $wpdb->get_row( 'SELECT * FROM wp_zdz_privacy_asks WHERE id = ' . (int) $id ); };
$all                    = function () { global $wpdb; return $wpdb->get_results( 'SELECT * FROM wp_zdz_privacy_asks' ); };
/** What the photo server is told about a photo, asked for by an address with this approval number and size. */
$served = function ( $media, $pva = null, $size = null ) {
	$_GET = array_filter( array( 'zdz_media' => (string) $media, 'zdz_pva' => $pva, 's' => $size ), function ( $v ) { return null !== $v; } );
	$_GET = array_map( function ( $v ) { return is_int( $v ) ? (string) $v : $v; }, $_GET );
	$r    = apply_filters( 'zdz_privacy_view_real_photo', false, array( 'id' => $media ) );
	$_GET = array();
	return $r;
};

echo "\n== before the table is there ==\n";
$OPTS['zdz_privacy_view_dm_to'] = 7;
ok( ! ZDZ_Privacy_Asks::ready() && 'not_ready' === $ask( 9, 101 )['why'] && false === $served( 101, 1 ), 'nothing can be asked or opened' );
ok( false === ZDZ_Privacy_View::ajax_allowed( 'zdz_pv_ask' ), 'and the gate lists neither request' );
zdz_migrate_privacy_asks();
ok( ZDZ_Privacy_Asks::ready() && array() === $all(), 'the migration makes it', $wpdb->last_error );
zdz_migrate_privacy_asks();
ok( ZDZ_Privacy_View::ajax_allowed( 'zdz_pv_ask' ) && ZDZ_Privacy_View::ajax_allowed( 'zdz_pv_ask_state' ), 'and both requests open' );
ok( array( 'action', 'nonce', 'media_id', 'reason' ) === ZDZ_Privacy_View::ajax_keys( 'zdz_pv_ask' ), 'each with exactly its fields' );

echo "\n== who asks, for what ==\n";
foreach ( array( 'an administrator' => 7, 'a team member' => 3, 'nobody' => 0 ) as $who => $u ) {
	ok( 'not_account' === $ask( $u, 101 )['why'], $who . ' does not ask' );
}
$r = $ask( 9, 101, "to check\nthe colour\u{202E} on the left" );
ok( true === $r['ok'], 'the account asks for a team photo', $r );
$a = $row( $r['id'] );
ok( array( 'asked', 9, 101, 'photo', 7, 'to check the colour on the left' ) === array( $a['state'], (int) $a['account_id'], (int) $a['media_id'], $a['kind'], (int) $a['notify_to'], $a['reason'] ), 'recorded, its reason one line of plain text', $a );
ok( 1 === count( $SENT ) && 7 === $SENT[0]['to'] && 'privacy_view_ask' === $SENT[0]['type'] && '/?zdz_pv_ask=' . $r['id'] === $SENT[0]['src']['url'] && 9 === $SENT[0]['src']['sender_id'], 'one notice, to the chosen administrator', $SENT );
$said = (string) json_encode( $SENT );
ok( false === stripos( $said, 'riley' ) && false === strpos( $said, 'check the colour' ) && false === strpos( $said, 'tok101' ) && false === strpos( $said, 'Privacy Account' ), 'of fixed words: no title, file, key, reason or name', $said );
ok( 'already_asked' === $ask( 9, 101 )['why'], 'the same photo while it waits: no' );
ok( true === $ask( 8, 101 )['ok'], 'another account in Privacy View asks on its own' );
foreach ( array( 'a private photo' => 102, 'a clip' => 103, 'a document' => 104, 'one that is not there' => 999, 'no number' => 0 ) as $what => $m ) {
	ok( 'not_askable' === $ask( 9, $m )['why'], $what . ' cannot be asked for' );
}
$SHOWN = array( 101 );
ok( 'not_askable' === $ask( 9, 106 )['why'], 'nor one no app shows the account' );
$ASKABLE = function () { return 1; };
ok( 'not_askable' === $ask( 9, 106 )['why'], 'only exactly true counts' );
$ASKABLE = function () { return true; };
ok( 'not_askable' === $ask( 9, 102 )['why'] && 'not_askable' === $ask( 9, 103 )['why'], 'an app that says yes to everything opens no private photo, and no clip' );
$ASKABLE = function ( $ok, $row, $uid ) { global $SHOWN; return in_array( (int) $row['id'], $SHOWN, true ); };
$SHOWN   = range( 101, 140 );
foreach ( array( 'empty' => '', 'spaces' => " \n ", 'too long' => str_repeat( 'a', 201 ), 'marks nobody sees' => "\u{200B}\u{2800}", 'only stops' => '...', 'a list' => array( 'x' ), 'not UTF-8' => "\xC3\x28" ) as $what => $why ) {
	ok( 'reason' === $ask( 9, 106, $why )['why'], 'a reason that is ' . $what . ': no' );
}
ok( str_repeat( 'é', 200 ) === ZDZ_Privacy_Asks::clean_reason( str_repeat( 'é', 200 ) ), 'two hundred characters, not bytes' );

echo "\n== who decides ==\n";
$id = (int) $r['id'];
foreach ( array( 'another administrator' => 4, 'the account itself, an administrator' => 9, 'a team member' => 3, 'the shared device' => 6, 'nobody' => 0 ) as $who => $u ) {
	ok( 'not_decider' === ZDZ_Privacy_Asks::decide( $id, $u, 'allow' )['why'] && 'asked' === $row( $id )['state'], $who . ' does not' );
}
ok( 'not_decider' === ZDZ_Privacy_Asks::decide( 999, 4, 'allow' )['why'], 'and learns nothing about whether an ask is there' );
$OPTS['zdz_privacy_view_dm_to'] = 4;
ok( 'not_decider' === ZDZ_Privacy_Asks::decide( $id, 4, 'allow' )['why'], 'an administrator who chose themselves cannot allow an ask whose notice went to another' );
ok( 'not_decider' === ZDZ_Privacy_Asks::decide( $id, 7, 'allow' )['why'], 'nor the first one while no longer the one chosen' );
$OPTS['zdz_privacy_view_dm_to'] = 9;
ok( 0 === ZDZ_Privacy_Asks::decider(), 'an account in Privacy View is never the one who decides' );
$OPTS['zdz_privacy_view_dm_to'] = 7;
ok( 'bad' === ZDZ_Privacy_Asks::decide( $id, 7, 'maybe' )['why'], 'only allow or deny' );
$wpdb->query( "UPDATE wp_zdz_user_media SET privacy = 'private' WHERE id = 101" );
ok( 'not_askable' === ZDZ_Privacy_Asks::decide( $id, 7, 'allow' )['why'] && 'asked' === $row( $id )['state'], 'a photo made private since cannot be allowed; the ask still waits' );
$v = ZDZ_Privacy_Asks::view( $id, 7 );
ok( false === $v['can_decide'] && true === $v['photo']['private'], 'and the sheet offers no Allow', $v );
$wpdb->query( "UPDATE wp_zdz_user_media SET privacy = 'team' WHERE id = 101" );

echo "\n== what an approval opens ==\n";
ok( false === $served( 101, $id ), 'before it is allowed: the placeholder' );
ok( array( 'ok' => true, 'status' => 'allowed' ) === ZDZ_Privacy_Asks::decide( $id, 7, 'allow' ), 'the chosen administrator allows it' );
$a = $row( $id );
ok( 7 === (int) $a['decided_by'] && $T0 + 3600 === ZDZ_Privacy_Asks::ts( $a['until_at'] ), 'by them, until an hour from now', $a );
ok( true === $served( 101, $id ), 'at the approval\'s own address: the photo' );
ok( false === $served( 101 ) && false === $served( 101, $id, 'thumb' ) && false === $served( 101, $id, '' ), 'at its plain address, or any smaller size: the placeholder' );
ok( false === $served( 101, $id + 500 ) && false === $served( 101, 'x' . $id ) && false === $served( 101, '0' . $id ) && false === $served( 106, $id ), 'another number, or another photo: the placeholder' );
foreach ( array( 'another account in Privacy View' => 8, 'an administrator' => 7 ) as $who => $u ) {
	$ME = $u;
	ok( false === $served( 101, $id ), $who . ' gets nothing from it' );
}
$ME = 9;
ok( true === apply_filters( 'zdz_privacy_view_real_photo', true, array( 'id' => 106 ) ), 'another app\'s yes stays a yes' );
ok( false === ZDZ_Privacy_Asks::real_photo( false, 'x' ), 'no row: no' );
$again = ZDZ_Privacy_Asks::decide( $id, 7, 'deny' );
ok( 'decided' === $again['why'] && 'allowed' === $again['status'] && 'allowed' === $row( $id )['state'], 'a second decision changes nothing' );
ok( 'decided' === ZDZ_Privacy_Asks::decide( $id, 7, 'allow' )['why'] && $T0 + 3600 === ZDZ_Privacy_Asks::ts( $row( $id )['until_at'] ), 'nor does it stretch the hour' );
ok( 'already_allowed' === $ask( 9, 101 )['why'], 'asking again while it is allowed: no' );
$wpdb->query( "UPDATE wp_zdz_user_media SET privacy = 'private' WHERE id = 101" );
ok( false === $served( 101, $id ), 'made private within the hour: the placeholder' );
$wpdb->query( "UPDATE wp_zdz_user_media SET privacy = 'team' WHERE id = 101" );
ZDZ_Privacy_Asks::$now = $T0 + 3599;
ok( true === $served( 101, $id ), 'a second before the hour ends: the photo' );
ZDZ_Privacy_Asks::$now = $T0 + 3600;
ok( false === $served( 101, $id ) && 'expired' === ZDZ_Privacy_Asks::state_of( $row( $id ) ), 'when it ends: the placeholder' );
ok( 'not_live' === ZDZ_Privacy_Asks::take_back( $id, 7 )['why'], 'nothing is left to take back' );
ZDZ_Privacy_Asks::$now = $T0 + 60;
foreach ( array( 'the account' => 9, 'a team member' => 3, 'the shared device' => 6 ) as $who => $u ) {
	ok( 'not_admin' === ZDZ_Privacy_Asks::take_back( $id, $u )['why'], $who . ' takes nothing back' );
}
ok( array( 'ok' => true, 'status' => 'taken_back' ) === ZDZ_Privacy_Asks::take_back( $id, 4 ) && false === $served( 101, $id ) && 4 === (int) $row( $id )['taken_back_by'], 'any administrator ends an approval at once' );
ok( 'not_again_yet' === $ask( 9, 101 )['why'], 'a photo taken back is not asked for again that day' );
$d = $ask( 9, 106 )['id'];
ok( 'denied' === ZDZ_Privacy_Asks::decide( $d, 7, 'deny' )['status'] && false === $served( 106, $d ) && 'not_again_yet' === $ask( 9, 106 )['why'], 'denied: the placeholder, and not again that day' );
ZDZ_Privacy_Asks::$now = $T0 + 60 + 86401;
$l = $ask( 9, 106 );
ok( true === $l['ok'], 'a day later it may ask again', $l );
ZDZ_Privacy_Asks::$now += 86401;
ok( 'lapsed' === ZDZ_Privacy_Asks::state_of( $row( $l['id'] ) ) && 'decided' === ZDZ_Privacy_Asks::decide( $l['id'], 7, 'allow' )['why'], 'an ask nobody answered lapses, and cannot be allowed any more' );
ok( true === $ask( 9, 106 )['ok'], 'and the photo may be asked for again' );

echo "\n== the limits ==\n";
ZDZ_Privacy_Asks::$now += 5 * 86400;
$T1 = ZDZ_Privacy_Asks::$now;
for ( $i = 110; $i <= 135; $i++ ) {
	$photo( $i );
}
$got = array();
for ( $i = 110; $i < 115; $i++ ) {
	$got[] = $ask( 9, $i );
}
ok( 5 === count( array_filter( array_column( $got, 'ok' ) ) ) && 'limit_waiting' === $ask( 9, 115 )['why'], 'five wait at once, not six' );
$s = ZDZ_Privacy_Asks::state_for( 9, 115 );
ok( false === $s['can_ask'] && 'limit_waiting' === $s['why'], 'and the button says so before it is pressed', $s );
ZDZ_Privacy_Asks::decide( $got[0]['id'], 7, 'deny' );
$sixth = $ask( 9, 115 );
ok( true === $sixth['ok'], 'one answered: the next may be asked' );
foreach ( array_merge( array_slice( $got, 1 ), array( $sixth ) ) as $g ) {
	ZDZ_Privacy_Asks::decide( $g['id'], 7, 'deny' );
}
$n = 6;
for ( $i = 116; $i <= 135; $i++ ) {
	$q = $ask( 9, $i );
	if ( empty( $q['ok'] ) ) {
		break;
	}
	$n++;
	ZDZ_Privacy_Asks::decide( $q['id'], 7, 'deny' );
}
ok( 20 === $n && 'limit_day' === $q['why'], 'twenty in a day', array( $n, $q ) );
ok( true === $ask( 8, 116 )['ok'], 'another account\'s day is its own' );
ZDZ_Privacy_Asks::$now = $T1 + 86401;
ok( true === $ask( 9, 135 )['ok'], 'the next day it may ask again' );
$wpdb->locked = true;
ok( 'busy' === $ask( 9, 134 )['why'], 'while another of its requests holds the lock: busy' );
$rows = function () { global $wpdb; return $wpdb->get_results( 'SELECT option_name, option_value, autoload FROM wp_options' ); };
ok( array() === $rows(), 'and a lock that is another request\'s is never taken another way' );
$wpdb->locked = false;

echo "\n== a database with no named locks ==\n";
$wpdb->named = false;
$now         = ZDZ_Privacy_Asks::$now;
$wpdb->query( "INSERT INTO wp_options (option_name, option_value, autoload) VALUES ('zdz_pv_ask_lock_9', '" . ( $now - 5 ) . "', 'no')" );
ok( 'busy' === $ask( 9, 134 )['why'] && 1 === count( $rows() ), 'another request\'s row, five seconds old: busy, and the row stays' );
$wpdb->query( "UPDATE wp_options SET option_value = '" . ( $now - 31 ) . "'" );
$q = $ask( 9, 134 );
ok( true === $q['ok'], 'a row left by a request that died gives way', $q );
ok( array() === $rows(), 'and the lock is given up when the ask is written', $rows() );
ok( 'already_asked' === $ask( 9, 134 )['why'] && array() === $rows(), 'given up as well when the ask is refused' );
ZDZ_Privacy_Asks::decide( $q['id'], 7, 'deny' );
$wpdb->named = true;

$names        = array_unique( array_column( $wpdb->locks, 1 ) );
ok( 2 === count( array_filter( $names, function ( $x ) { return 1 === preg_match( '/^zdz_pv_ask_[0-9a-f]{29}_[89]$/', $x ); } ) ) && max( array_map( 'strlen', $names ) ) <= 64, 'one lock an account, named for this site\'s own table', $names );
$OPTS['zdz_privacy_view_dm_to'] = 0;
ok( 'nobody' === $ask( 9, 133 )['why'] && 'nobody' === ZDZ_Privacy_Asks::state_for( 9, 133 )['why'], 'with nobody chosen there is nobody to ask' );

echo "\n== the chosen administrator changes ==\n";
$OPTS['zdz_privacy_view_dm_to'] = 7;
ZDZ_Privacy_Asks::$now += 3 * 86400;
$w1   = $ask( 9, 110 )['id'];
$w2   = $ask( 9, 111 )['id'];
$SENT = array();
update_option( 'zdz_privacy_view_dm_to', 4 );
ok( array( 4, 4 ) === array_column( $SENT, 'to' ) && 4 === (int) $row( $w1 )['notify_to'] && 4 === (int) $row( $w2 )['notify_to'], 'what still waits goes to the new one, with a notice each', $SENT );
ok( 'allowed' === ZDZ_Privacy_Asks::decide( $w1, 4, 'allow' )['status'] && 'not_decider' === ZDZ_Privacy_Asks::decide( $w2, 7, 'allow' )['why'], 'who answers it now' );
$SENT = array();
update_option( 'zdz_privacy_view_dm_to', 0 );
ok( ! $SENT, 'nobody chosen: nothing is sent' );
unset( $OPTS['zdz_privacy_view_dm_to'] );
update_option( 'zdz_privacy_view_dm_to', 7 );
ok( array( 7 ) === array_column( $SENT, 'to' ), 'the first choice made on a new option counts too', $SENT );

echo "\n== the account's two requests ==\n";
$send = function ( $fn, array $post, $uid = 9 ) {
	global $ME;
	$ME    = $uid;
	$_POST = $post + array( 'nonce' => 'nonce-wp_rest' );
	try {
		ZDZ_Privacy_Asks::$fn();
	} catch ( ZDZ_Test_Asks_Sent $s ) {
		return array( $s->ok, $s->data, $s->status );
	} finally {
		$ME    = 9;
		$_POST = array();
	}
	return null;
};
$s = $send( 'ajax_state', array( 'media_id' => '110' ) );
ok( true === $s[0] && 'allowed' === $s[1]['status'] && $w1 === $s[1]['ask_id'] && ZDZ_Privacy_Asks::$now + 3600 === $s[1]['until_ts'], 'its state: allowed, until when, and the number its address carries', $s );
$s = $send( 'ajax_state', array( 'media_id' => '111' ) );
ok( 'asked' === $s[1]['status'] && ! isset( $s[1]['ask_id'] ) && false === $s[1]['can_ask'], 'while it waits, no number', $s );
ok( array( false, 403, 'nonce' ) === array( ( $s = $send( 'ajax_state', array( 'media_id' => '110', 'nonce' => 'x' ) ) )[0], $s[2], $s[1]['why'] ), 'a nonce that does not hold: 403' );
ok( array( false, 403, 'not_account' ) === array( ( $s = $send( 'ajax_ask', array( 'media_id' => '112', 'reason' => 'x' ), 7 ) )[0], $s[2], $s[1]['why'] ), 'anyone else\'s: 403' );
ok( array( true, array( 'status' => 'asked', 'media_id' => 112 ) ) === array_slice( $send( 'ajax_ask', array( 'media_id' => '112', 'reason' => 'to see the corner' ) ), 0, 2 ), 'an ask: its state only' );
foreach ( array( '112x', array( '112' ), '', '-112' ) as $bad ) {
	ok( 'not_askable' === ( $send( 'ajax_ask', array( 'media_id' => $bad, 'reason' => 'x' ) )[1]['why'] ?? '' ), 'a number written as ' . json_encode( $bad ) . ' is no photo' );
}
ok( $send( 'ajax_state', array( 'media_id' => '102' ) )[1]['why'] === $send( 'ajax_state', array( 'media_id' => '999' ) )[1]['why'], 'a photo it may not ask for reads like one that is not there' );

echo "\n== the administrator's side ==\n";
do_action( 'rest_api_init' );
$base = 'zorderz/v1/privacy-view/asks/(?P<id>\d+)';
ok( array( $base, $base . '/decide', $base . '/take-back' ) === array_keys( $ROUTES ) && array( 'GET', 'POST', 'POST' ) === array_column( $ROUTES, 'methods' ), 'three routes' );
$may = function ( $route, $uid ) { global $ROUTES, $ME; $ME = $uid; $r = (bool) call_user_func( $ROUTES[ $route ]['permission_callback'] ); $ME = 9; return $r; };
ok( array( true, true, false, false, false ) === array_map( function ( $u ) use ( $may, $base ) { return $may( $base, $u ); }, array( 7, 4, 9, 3, 6 ) ), 'read by administrators: never the account, a team member or the shared device' );
ok( array( true, false, false ) === array_map( function ( $u ) use ( $may, $base ) { return $may( $base . '/decide', $u ); }, array( 7, 4, 9 ) ), 'decided by the chosen one' );
ok( false === ZDZ_Privacy_View::rest_allowed( '/zorderz/v1/privacy-view/asks/1', 'GET' ), 'and none of them is on the account\'s list' );
$ME = 7;
$v  = ZDZ_Privacy_Asks::rest_one( new ZDZ_Test_Asks_Rest( array( 'id' => $w2 ) ) );
ok( 'asked' === $v['status'] && 'Privacy Account' === $v['account'] && 'Casey' === $v['photo']['taken_by'] && false !== strpos( $v['photo']['url'], 'zdz_media=111' ) && true === $v['can_decide'], 'the sheet: who asks, why, the photo as they see it', $v );
ok( 1767254400 === ZDZ_Privacy_Asks::view( $id, 7 )['photo']['taken_ts'], 'when it was taken, not when it was sent' );
$r = ZDZ_Privacy_Asks::rest_decide( new ZDZ_Test_Asks_Rest( array( 'id' => $w2 ), array( 'decision' => 'allow' ) ) );
ok( 'allowed' === $r['status'] && true === $r['can_take_back'], 'Allow', $r );
$r = ZDZ_Privacy_Asks::rest_decide( new ZDZ_Test_Asks_Rest( array( 'id' => $w2 ), array( 'decision' => 'allow' ) ) );
ok( $r instanceof WP_Error && 409 === $r->data['status'] && 'allowed' === $r->data['state'], 'a second Allow: 409, and what it is now' );
$r = ZDZ_Privacy_Asks::rest_take_back( new ZDZ_Test_Asks_Rest( array( 'id' => $w2 ) ) );
ok( 'taken_back' === $r['status'], 'Take back' );
ok( 404 === ZDZ_Privacy_Asks::rest_one( new ZDZ_Test_Asks_Rest( array( 'id' => 99999 ) ) )->data['status'], 'an ask that is not there: 404' );
$page = function ( array $post = array() ) {
	$_POST                     = $post;
	$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
	ob_start();
	try {
		ZDZ_Privacy_Asks::render_admin();
	} finally {
		$h = (string) ob_get_clean();
	}
	$_POST = array();
	return $h;
};
$w3 = ( $all() )[ count( $all() ) - 1 ]['id'];
$h  = $page();
ok( false !== strpos( $h, 'id="zdz-pv-ask-' . $w3 . '"' ) && false !== strpos( $h, 'Allow for 1 hour' ) && false !== strpos( $h, 'taken back by Morgan' ), 'the record lists them, with its buttons' );
$h = $page( array( '_wpnonce' => 'nonce-zdz_pv_ask_act', 'zdz_pv_ask_id' => $w3, 'zdz_pv_ask_act' => 'deny' ) );
ok( 'denied' === $row( $w3 )['state'] && false !== strpos( $h, 'Denied.' ), 'and its Deny denies' );
$ME = 4;
ok( false === strpos( $page(), 'Allow for 1 hour' ), 'another administrator sees the record without them' );
$ME = 9;
ok( '' === $page(), 'the account sees nothing of it' );
ok( null === ZDZ_Privacy_Asks::view( $w3, 9 ), 'nor of any ask' );

echo "\n== its words, on the account's own page ==\n";
$coder = new class() { public function encode( $t ) { return $t; } public function names_only( $t ) { return $t; } public function open( $c ) { return null; } public function index() { return array( 'ledger' => array(), 'other' => array() ); } };   // (no customer in it: the name rule alone reads the words)
$p     = new ReflectionProperty( 'ZDZ_Privacy_View', 'coder' );
$p->setAccessible( true );
$p->setValue( null, $coder );
$words = ZDZ_Privacy_Asks::ask_words();
ZDZ_Privacy_View::new_view( 'Bcdf' );
$masked = json_decode( (string) ZDZ_Privacy_View::mask_json_text( (string) json_encode( $words ) ), true );
ok( $words === $masked, 'every word of the bar is sent as written (none is read as a name)', array_diff_assoc( array_filter( (array) $masked, 'is_string' ), array_filter( $words, 'is_string' ) ) );

ok( ! $raised, 'PHP raised nothing through all of it', $raised );
echo $fail ? "\n$pass passed, $fail failed\n" : "\nAll {$pass} ask assertions passed.\n";
exit( $fail ? 1 : 0 );
