<?php
/**
 * The stage for this app's photo and note tests (test-photos-*.php, test-notes-anchor.php): a small WordPress, the real
 * classes of the platform and of this app, and a real database, so every query under test really runs.
 *
 * The database is SQLite in memory. To run the same tests on MySQL or MariaDB, name a scratch database whose tables may
 * be dropped:
 *     ZJOB_TEST_DSN='mysql:unix_socket=/path/mysqld.sock;dbname=scratch' ZJOB_TEST_USER=… ZJOB_TEST_PASS=… php test-photos-match.php
 *
 * Everyone and everywhere in these tests is made up. A Project's id is a 26-character text id, as on a real site.
 *
 * @package Zorderz\Jobs
 */

error_reporting( E_ALL );
ini_set( 'error_log', '/dev/null' );
ini_set( 'display_errors', '1' );
date_default_timezone_set( 'UTC' );

$zjob_kit_dir = sys_get_temp_dir() . '/zjob-kit-' . getmypid() . '/';
@mkdir( $zjob_kit_dir . 'wp-admin/includes', 0700, true );
file_put_contents( $zjob_kit_dir . 'wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function( static function () use ( $zjob_kit_dir ) {
	@unlink( $zjob_kit_dir . 'wp-admin/includes/upgrade.php' );
	@rmdir( $zjob_kit_dir . 'wp-admin/includes' );
	@rmdir( $zjob_kit_dir . 'wp-admin' );
	@rmdir( $zjob_kit_dir );
} );
define( 'ABSPATH', $zjob_kit_dir );
require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-doc-number.php';
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'ZJOB_NONCE', 'zjob_nonce' );

/* ── Counting ── */
$GLOBALS['ok'] = 0;
$GLOBALS['no'] = array();
function ok( $c, string $what, $got = null ): void {
	if ( $c ) {
		$GLOBALS['ok']++;
		return;
	}
	$GLOBALS['no'][] = $what;
	echo '  FAIL ' . $what . ( null !== $got ? '  -- ' . substr( (string) json_encode( $got ), 0, 600 ) : '' ) . "\n";
}
function same( $want, $got, string $what ): void {
	ok( $want === $got, $what, array( 'want' => $want, 'got' => $got ) );
}
function section( string $t ): void {
	echo $t . "\n";
}
function finish(): void {
	echo $GLOBALS['ok'] . ' passed, ' . count( $GLOBALS['no'] ) . " failed\n";
	exit( $GLOBALS['no'] || ! $GLOBALS['ok'] ? 1 : 0 );
}

/* ── A small WordPress ── */
$GLOBALS['filters'] = array();
$GLOBALS['options'] = array();
$GLOBALS['temp']    = array();
$GLOBALS['me']      = 0;
$GLOBALS['tz']      = 'America/New_York';
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['filters'][ $h ][ $p ][] = array( $cb, $n ); ksort( $GLOBALS['filters'][ $h ] ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function remove_all_filters( $h ) { unset( $GLOBALS['filters'][ $h ] ); }
function has_filter( $h, $cb = false ) { return ! empty( $GLOBALS['filters'][ $h ] ); }
function apply_filters( $h, $v = null, ...$a ) {
	foreach ( $GLOBALS['filters'][ $h ] ?? array() as $list ) {
		foreach ( $list as $r ) {
			$v = call_user_func_array( $r[0], array_slice( array_merge( array( $v ), $a ), 0, $r[1] ) );
		}
	}
	return $v;
}
function do_action( $h, ...$a ) {
	foreach ( $GLOBALS['filters'][ $h ] ?? array() as $list ) {
		foreach ( $list as $r ) {
			call_user_func_array( $r[0], array_slice( $a, 0, $r[1] ) );
		}
	}
}
function __( $s, $d = null ) { return $s; }
function _n( $a, $b, $n, $d = null ) { return 1 === (int) $n ? $a : $b; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_url_raw( $u ) { return (string) $u; }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function sanitize_text_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
function sanitize_textarea_field( $s ) { return sanitize_text_field( $s ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_unslash( $v ) { return $v; }
function wp_json_encode( $v, $o = 0 ) { return json_encode( $v, $o ); }
function wp_salt( $s = 'auth' ) { return 'test-salt-' . $s; }
function wp_generate_password( $n = 12, $x = true, $y = false ) { return substr( str_repeat( 'x', 64 ), 0, $n ); }
function wp_timezone() { return new DateTimeZone( $GLOBALS['tz'] ); }
function wp_get_upload_dir() { return array( 'baseurl' => 'https://app.example.com/wp-content/uploads', 'basedir' => '/nowhere' ); }
function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
function add_query_arg( $a, $u ) { return $u . ( false === strpos( $u, '?' ) ? '?' : '&' ) . http_build_query( $a ); }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function current_time( $t, $gmt = 0 ) { return 'mysql' === $t ? gmdate( 'Y-m-d H:i:s' ) : ( in_array( $t, array( 'timestamp', 'U' ), true ) ? time() : ( new DateTimeImmutable( 'now', $gmt ? new DateTimeZone( 'UTC' ) : wp_timezone() ) )->format( $t ) ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $d; }
function update_option( $k, $v, $a = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $x = '', $a = null ) { return array_key_exists( $k, $GLOBALS['options'] ) ? false : update_option( $k, $v ); }
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['temp'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['temp'][ $k ] = $v; return true; }
function get_current_user_id() { return $GLOBALS['me']; }
function is_wp_error( $x ) { return $x instanceof WP_Error; }
function wp_next_scheduled( $h ) { return false; }
function wp_schedule_event( ...$a ) { return true; }
class WP_Error {
	private $c; private $m; private $d;
	public function __construct( $c = '', $m = '', $d = '' ) { $this->c = $c; $this->m = $m; $this->d = $d; }
	public function get_error_code() { return $this->c; }
	public function get_error_message() { return $this->m; }
	public function get_error_data() { return $this->d; }
}
/** What a request answered: wp_send_json_* ends the request, so here it throws. */
class Answer extends Exception {
	public $ok; public $data; public $code_;
	public function __construct( $ok, $data, $code ) { parent::__construct( 'answer' ); $this->ok = $ok; $this->data = $data; $this->code_ = (int) $code; }
}
function wp_send_json_success( $d = null, $c = 200 ) { throw new Answer( true, $d, $c ); }
function wp_send_json_error( $d = null, $c = 400 ) { throw new Answer( false, $d, $c ); }
function check_ajax_referer( $a, $k = '_wpnonce' ) { if ( 'good' !== ( $_POST[ $k ] ?? '' ) ) { throw new Answer( false, array( 'message' => 'bad nonce' ), 403 ); } return 1; }
/** Ask one of the app's requests as a person: the Answer it ended with. */
function ask( callable $handler, int $uid, array $post, string $nonce = 'good' ): Answer {
	$was            = $GLOBALS['me'];
	$GLOBALS['me']  = $uid;
	$_POST          = $post + array( 'nonce' => $nonce );
	flush_all();
	try {
		$handler();
	} catch ( Answer $a ) {
		return $a;
	} finally {
		$GLOBALS['me'] = $was;
		$_POST         = array();
	}
	return new Answer( false, 'nothing was answered', 0 );
}

/* ── The people ── */
const MORGAN = 21; // runs the business
const ALEX   = 31; // sells
const JORDAN = 32; // sells
const CASEY  = 33; // the office
const RILEY  = 41; // the shop
const QUINN  = 42; // the shop
const SAM    = 45; // works in the field
const ROBIN  = 46; // works in the field
const DEVIN  = 47; // leads Robin
const BLAKE  = 48; // works in the field
const DEVICE = 51; // the shared device
const VIEWER = 77; // a Privacy View account
$GLOBALS['people'] = array(
	MORGAN => array( 'Morgan Example', array( 'zdz_owner' ) ),
	ALEX   => array( 'Alex Example', array( 'zdz_sales' ) ),
	JORDAN => array( 'Jordan Example', array( 'zdz_sales' ) ),
	CASEY  => array( 'Casey Example', array( 'zdz_operator' ) ),
	RILEY  => array( 'Riley Example', array( 'zdz_mfg' ) ),
	QUINN  => array( 'Quinn Example', array( 'zdz_mfg' ) ),
	SAM    => array( 'Sam Example', array( 'zdz_tech' ) ),
	ROBIN  => array( 'Robin Example', array( 'zdz_tech' ) ),
	DEVIN  => array( 'Devin Example', array( 'zdz_tech' ) ),
	BLAKE  => array( 'Blake Example', array( 'zdz_tech' ) ),
	DEVICE => array( 'Shared Device', array( 'zdz_general' ) ),
	VIEWER => array( 'Viewer Example', array( 'administrator' ) ),
);
$GLOBALS['meta']    = array( DEVIN => array( 'zdz_crew_members' => array( ROBIN ), 'zdz_data_permissions' => array( 'lead_crew' => 'allow' ) ) );
$GLOBALS['no_app']  = array(); // "person:app" => true
$GLOBALS['pv']      = array( VIEWER );
$GLOBALS['partner'] = 0; // the administrator that account may message
function get_userdata( $id ) {
	$u = $GLOBALS['people'][ (int) $id ] ?? null;
	return $u ? (object) array( 'ID' => (int) $id, 'display_name' => $u[0], 'roles' => $u[1], 'user_email' => 'person' . (int) $id . '@example.com' ) : false;
}
function get_user_meta( $id, $k, $single = false ) { return $GLOBALS['meta'][ (int) $id ][ $k ] ?? ''; }
$GLOBALS['roster'] = array(); // the people a list of users gives
function get_users( $a = array() ) {
	$in = array_filter( $GLOBALS['roster'], static function ( $id ) use ( $a ) { return empty( $a['role__in'] ) || array_intersect( (array) $a['role__in'], get_userdata( $id )->roles ); } );
	return array_values( 'ID' === ( $a['fields'] ?? '' ) ? $in : array_map( 'get_userdata', $in ) );
}
$GLOBALS['caps'] = array(); // what everybody's role allows, beside these two rules of WordPress: administrators may manage, and a role is a capability of its own name
function user_can( $u, $c ) {
	$x = get_userdata( is_object( $u ) ? $u->ID : $u );
	return $x && ( in_array( $c, $x->roles, true ) || ( 'manage_options' === $c && in_array( 'administrator', $x->roles, true ) ) || in_array( $c, $GLOBALS['caps'], true ) );
}
function current_user_can( $c ) { return user_can( $GLOBALS['me'], $c ); }
class ZDZ_Privacy_View {
	public static function is_on( $u = null ) { return in_array( null === $u ? $GLOBALS['me'] : (int) $u, $GLOBALS['pv'], true ); }
	public static function staff( $u ) { return 'Staff-' . (int) $u; }
	public static function customer( $n ) { return 'Customer-A'; }
	public static function street( $s ) { return 'Street-A'; }
	public static function doc( $k, $n ) { return 'Doc-' . $k; }
	const META = 'zdz_privacy_view';
	public static function dm_partner() { return $GLOBALS['partner']; }
	public static function test_mark() { return 'Test'; }
	public static function is_test_name( $n ) { return 1 === preg_match( '/\Atest\b/i', (string) $n ); }
}
class ZDZ_Plugin_API { public static function user_can_access_app( $u, $app ) { return empty( $GLOBALS['no_app'][ (int) $u . ':' . $app ] ); } }
class ZDZ_Business_Profile { public static $metric = true; public static function metric() { return self::$metric; } public static function get( $k, $d = null ) { return $d; } public static function date_text( $f ) { return $f; } public static function date_format() { return 'M j, Y'; } }
class ZEST_DB { public static function estimates_table() { return 'wp_zest_estimates'; } public static function invoices_table() { return 'wp_zest_invoices'; } }

/* ── The database ── */
class Kit_DB {
	public $prefix = 'wp_'; public $options = 'wp_options'; public $last_error = ''; public $insert_id = 0;
	public $log  = array();
	public $fail = '';   // a query holding this text cannot be read
	private $pdo; private $lite;
	public function __construct() {
		$dsn        = (string) getenv( 'ZJOB_TEST_DSN' );
		$this->pdo  = '' === $dsn ? new PDO( 'sqlite::memory:' ) : new PDO( $dsn, (string) getenv( 'ZJOB_TEST_USER' ), (string) getenv( 'ZJOB_TEST_PASS' ) );
		$this->lite = '' === $dsn;
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT );
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		if ( ! $this->lite ) {
			// As WordPress connects: without the modes it takes out (wpdb::set_sql_mode()), and here with another collation than the
			// tables have, as on a site that was moved from one host to another.
			$this->pdo->query( "SET NAMES utf8mb4 COLLATE utf8mb4_general_ci, time_zone = '+00:00'" );
			$modes = array_diff( explode( ',', strtoupper( (string) $this->pdo->query( 'SELECT @@SESSION.sql_mode' )->fetchColumn() ) ), array( 'NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_ZERO_IN_DATE' ) );
			$this->pdo->query( 'SET SESSION sql_mode=' . $this->pdo->quote( implode( ',', $modes ) ) );
			echo 'on ' . $this->pdo->query( 'SELECT VERSION()' )->fetchColumn() . "\n";
			return;
		}
		// Functions MySQL has and SQLite (or an older one) has not.
		if ( version_compare( (string) $this->pdo->query( 'SELECT sqlite_version()' )->fetchColumn(), '3.44', '<' ) ) {
			$this->pdo->sqliteCreateFunction( 'CONCAT', static function ( ...$x ) { return implode( '', $x ); } );
		}
		$this->pdo->sqliteCreateFunction( 'CHAR_LENGTH', static function ( $s ) { return null === $s ? null : mb_strlen( (string) $s ); }, 1 );
		$this->pdo->sqliteCreateFunction( 'SUBSTRING_INDEX', static function ( $s, $d, $n ) {
			$x = explode( (string) $d, (string) $s );
			return implode( (string) $d, $n < 0 ? array_slice( $x, (int) $n ) : array_slice( $x, 0, (int) $n ) );
		}, 3 );
		// Named locks (nobody else is here to hold one) and sums with dates, for the calendar's own queries.
		foreach ( array( 'GET_LOCK' => 2, 'RELEASE_LOCK' => 1 ) as $f => $n ) {
			$this->pdo->sqliteCreateFunction( $f, static function () { return 1; }, $n );
		}
		$this->pdo->sqliteCreateFunction( 'KIT_LATER', static function ( $at, $s ) { return null === $at ? null : gmdate( 'Y-m-d H:i:s', strtotime( $at . ' UTC' ) + (int) $s ); }, 2 );
		$this->pdo->sqliteCreateFunction( 'UNIX_TIMESTAMP', static function ( $t ) { return strtotime( $t . ' UTC' ); }, 1 );
	}
	public function engine(): string { return $this->lite ? 'sqlite' : 'mysql'; }
	public function get_charset_collate() { return $this->lite ? '' : 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $q, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? array_values( $a[0] ) : $a;
		if ( preg_match_all( '/%[sdf]/', $q ) !== count( $a ) ) {
			throw new LogicException( 'placeholders and values do not match: ' . $q );
		}
		$i = 0;
		return preg_replace_callback( '/%[sdf]/', function ( $m ) use ( &$i, $a ) {
			$v = $a[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? sprintf( '%F', (float) $v ) : $this->pdo->quote( (string) $v ) );
		}, $q );
	}
	private function run( string $q ) {
		$this->last_error = '';
		$this->log[]      = $q;
		if ( '' !== $this->fail && false !== strpos( $q, $this->fail ) ) {
			$this->last_error = 'refused';
			return false;
		}
		if ( $this->lite && preg_match( "/^\s*SHOW TABLES LIKE ('[^']+')\s*$/", $q, $m ) ) {
			$q = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = {$m[1]}";
		}
		if ( $this->lite ) {
			$q = 'START TRANSACTION' === trim( $q ) ? 'BEGIN' : preg_replace( '/^\s*INSERT IGNORE /', 'INSERT OR IGNORE ', $q );
			if ( preg_match( '/\A(\s*INSERT)( INTO .*?)\sON DUPLICATE KEY UPDATE\s/s', $q, $m ) ) { // every column is written each time, so the whole row is replaced
				$q = $m[1] . ' OR REPLACE' . $m[2];
			}
		}
		if ( $this->lite ) {
			$q = preg_replace( array( '/GREATEST\(/i', '/DATE_ADD\(\s*([a-z_.]+)\s*,\s*INTERVAL\s*(.+?)\s*SECOND\s*\)/i' ), array( 'max(', 'KIT_LATER( $1, $2 )' ), $q );
			$q = preg_replace_callback( '/\A\s*(?:DESCRIBE|SHOW COLUMNS FROM)\s+`?(\w+)`?(?:\s+LIKE\s+(\'[^\']*\'))?\s*\z/i', static function ( $m ) {
				return "SELECT name, name AS Field FROM pragma_table_info('{$m[1]}')" . ( isset( $m[2] ) ? " WHERE name = {$m[2]}" : '' );
			}, $q );
		}
		if ( $this->lite ) { // SQLite's LIKE has no escape character of its own
			$q = preg_replace( "/( LIKE '(?:[^']|'')*')/", "$1 ESCAPE '\\'", $q );
		}
		$st = $this->pdo->query( $q );
		if ( ! $st ) {
			$this->last_error = implode( ' ', $this->pdo->errorInfo() );
			if ( false === strpos( $this->last_error, 'UNIQUE' ) && false === strpos( $this->last_error, 'Duplicate' ) ) {
				echo '  SQL ' . $this->last_error . "\n      " . substr( preg_replace( '/\s+/', ' ', $q ), 0, 400 ) . "\n";
				$GLOBALS['no'][] = 'a query failed';
			}
		}
		return $st;
	}
	public function get_results( $q, $o = OBJECT ) {
		$st = $this->run( (string) $q );
		$r  = $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
		return ARRAY_A === $o ? $r : array_map( static function ( $x ) { return (object) $x; }, $r );
	}
	public function get_row( $q, $o = OBJECT ) { return $this->get_results( $q, $o )[0] ?? null; }
	public function get_var( $q ) { $st = $this->run( (string) $q ); $v = $st ? $st->fetchColumn() : false; return false === $v ? null : $v; }
	public function get_col( $q, $x = 0 ) { $st = $this->run( (string) $q ); return $st ? $st->fetchAll( PDO::FETCH_COLUMN ) : array(); }
	public function query( $q ) { $st = $this->run( (string) $q ); return $st ? $st->rowCount() : false; }
	private function lit( $v ): string { return null === $v ? 'NULL' : ( is_bool( $v ) ? (string) (int) $v : ( is_float( $v ) ? sprintf( '%.10F', $v ) : ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ) ) ); }
	public function insert( $t, $d, $f = null ) {
		$n = $this->query( "INSERT INTO `{$t}` (`" . implode( '`,`', array_keys( $d ) ) . '`) VALUES (' . implode( ',', array_map( array( $this, 'lit' ), $d ) ) . ')' );
		$this->insert_id = $n ? (int) $this->pdo->lastInsertId() : 0;
		return $n ? 1 : false;
	}
	public function update( $t, $d, $w, $f = null, $wf = null ) {
		$set = array();
		$has = array();
		foreach ( $d as $k => $v ) { $set[] = "`{$k}` = " . $this->lit( $v ); }
		foreach ( $w as $k => $v ) { $has[] = "`{$k}` " . ( null === $v ? 'IS NULL' : '= ' . $this->lit( $v ) ); }
		return $this->query( "UPDATE `{$t}` SET " . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $has ) );
	}
	public function delete( $t, $w, $f = null ) {
		$has = array();
		foreach ( $w as $k => $v ) { $has[] = "`{$k}` " . ( null === $v ? 'IS NULL' : '= ' . $this->lit( $v ) ); }
		return $this->query( "DELETE FROM `{$t}` WHERE " . implode( ' AND ', $has ) );
	}
	/** Make a table from the app's own CREATE TABLE text; SQLite gets the same columns, defaults and unique keys. */
	public function make( string $sql ): void {
		preg_match( '/\ACREATE\s+TABLE\s+(\S+)\s*\((.*)\)([^)]*)\z/s', trim( $sql ), $m );
		if ( ! $this->lite ) {
			$this->pdo->query( "DROP TABLE IF EXISTS {$m[1]}" );
			$this->query( rtrim( $sql, "; \n" ) );
			return;
		}
		$cols = array();
		$keys = array();
		foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^PRIMARY KEY\s+\(([^)]*)\)/i', $line, $k ) || preg_match( '/^UNIQUE KEY\s+\w+\s*\(([^)]*)\)/i', $line, $k ) ) {
				$keys[] = $k[1];
			} elseif ( ! preg_match( '/^KEY\s/i', $line ) && preg_match( '/^(`?\w+`?)\s+(.*)$/s', $line, $c ) ) {
				if ( false !== stripos( $c[2], 'AUTO_INCREMENT' ) ) {
					$cols[] = $c[1] . ' INTEGER PRIMARY KEY AUTOINCREMENT';
					continue;
				}
				$cols[] = $c[1] . ' ' . ( preg_match( '/INT/i', $c[2] ) ? 'INTEGER' : ( preg_match( '/DECIMAL|FLOAT/i', $c[2] ) ? 'REAL' : 'TEXT' ) )
					. ( preg_match( "/DEFAULT\s+('(?:[^']|'')*'|-?[0-9.]+|NULL|CURRENT_TIMESTAMP)/i", $c[2], $d ) ? ' DEFAULT ' . $d[1] : '' );
			}
		}
		$this->pdo->query( "DROP TABLE IF EXISTS {$m[1]}" );
		$this->pdo->query( sprintf( 'CREATE' . ' TABLE %s (%s)', $m[1], implode( ', ', $cols ) ) );
		foreach ( $keys as $i => $k ) {
			$this->pdo->query( "CREATE UNIQUE INDEX {$m[1]}_k{$i} ON {$m[1]} ({$k})" );
		}
	}
}
function dbDelta( $sql ) { foreach ( (array) $sql as $s ) { $GLOBALS['wpdb']->make( $s ); } return array(); }
$GLOBALS['wpdb'] = $wpdb = new Kit_DB();

/* ── The real classes ── */
$zdz_root = dirname( __DIR__, 4 );
foreach ( array( 'hierarchy', 'data-permissions', 'geocoder', 'user-media', 'plain-words' ) as $c ) {
	require_once $zdz_root . '/zorderz/inc/class-zdz-' . $c . '.php';
}
$zjob = dirname( __DIR__ ) . '/includes/';
foreach ( array( 'flow/class-zdz-ulid', 'flow/class-zdz-flow-db', 'flow/class-zdz-flow-refs', 'flow/class-zdz-flow', 'class-zjob-db', 'class-zjob-jobs', 'class-zjob-handoff', 'class-zjob-events', 'class-zjob-rules', 'class-zjob-job-stage',
	'class-zjob-scope', 'class-zjob-project-pv-test', 'class-zjob-project', 'class-zjob-project-visibility', 'class-zjob-project-resolver', 'class-zjob-project-people', 'class-zjob-project-refs', 'class-zjob-repair-log', 'class-zjob-project-homes',
	'class-zjob-privacy-view', 'class-zjob-projects-ajax', 'class-zjob-my-next', 'class-zjob-install-date', 'class-zjob-appointment-link',
	'class-zjob-project-locate', 'class-zjob-project-mine', 'class-zjob-photo-relevance', 'class-zjob-project-photos', 'class-zjob-project-media', 'class-zjob-media', 'class-zjob-photo-match', 'class-zjob-parcels',
	'class-zjob-photo-places', 'class-zjob-installs', 'class-zjob-map-point', 'class-zjob-notes-anchor', 'class-zjob-marketing-photos', 'class-zjob-accept-notice', 'class-zjob-project-parts' ) as $c ) {
	require_once $zjob . $c . '.php';
}
class ZJOB_Projects_App { const APP_ID = 'projects'; }
function zjob_component_label( $k ) { return ucfirst( (string) $k ); }

/* ── The tables, made by the app's own installers ── */
Zdz_Flow_DB::install();
ZJOB_DB::install();
ZJOB_Events::ensure_schema();
ZJOB_Project_People::install();
ZJOB_Repair_Log::install();
ZJOB_Project_Locate::install();
ZJOB_Project_Media::install();
ZJOB_Media::install();
ZJOB_Parcels::install();
ZJOB_Photo_Places::install();
ZJOB_Project_PV_Test::install();
ZJOB_Project_Marks::install();
ZJOB_Part_Stage::install();
$wpdb->make( "CREATE TABLE wp_options (
	option_id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	option_name VARCHAR(191) NOT NULL DEFAULT '',
	option_value LONGTEXT NULL,
	autoload VARCHAR(20) NOT NULL DEFAULT 'yes',
	PRIMARY KEY  (option_id),
	UNIQUE KEY option_name (option_name)
) " . $wpdb->get_charset_collate() . ';' );
$wpdb->make( "CREATE TABLE wp_zdz_user_media (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	file_url VARCHAR(500) NOT NULL DEFAULT '',
	thumbnail_url VARCHAR(500) NOT NULL DEFAULT '',
	filename VARCHAR(255) NOT NULL DEFAULT '',
	media_type VARCHAR(40) NOT NULL DEFAULT 'photo',
	source_app VARCHAR(60) NOT NULL DEFAULT '',
	source_ref VARCHAR(190) NOT NULL DEFAULT '',
	title VARCHAR(255) NOT NULL DEFAULT '',
	description TEXT NULL,
	privacy VARCHAR(20) NOT NULL DEFAULT 'private',
	wp_attachment_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
	share_token VARCHAR(64) NOT NULL DEFAULT '',
	meta_json LONGTEXT NULL,
	created_at DATETIME NULL DEFAULT NULL,
	updated_at DATETIME NULL DEFAULT NULL,
	captured_at DATETIME NULL DEFAULT NULL,
	gps_lat DECIMAL(10,7) NULL DEFAULT NULL,
	gps_lng DECIMAL(10,7) NULL DEFAULT NULL,
	PRIMARY KEY  (id)
) " . $wpdb->get_charset_collate() . ';' );
$wpdb->make( "CREATE TABLE wp_zdz_places (
	id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
	addr_hash CHAR(40) NOT NULL DEFAULT '',
	address_raw VARCHAR(255) NOT NULL DEFAULT '',
	address_norm VARCHAR(255) NOT NULL DEFAULT '',
	matched_address VARCHAR(255) NOT NULL DEFAULT '',
	lat DECIMAL(10,7) NULL DEFAULT NULL,
	lng DECIMAL(10,7) NULL DEFAULT NULL,
	precision_level VARCHAR(24) NOT NULL DEFAULT '',
	provider VARCHAR(48) NOT NULL DEFAULT '',
	status VARCHAR(16) NOT NULL DEFAULT 'ok',
	attempts INT NOT NULL DEFAULT 0,
	hit_count INT NOT NULL DEFAULT 0,
	last_attempt_at DATETIME NULL DEFAULT NULL,
	created_at DATETIME NULL DEFAULT NULL,
	updated_at DATETIME NULL DEFAULT NULL,
	PRIMARY KEY  (id),
	UNIQUE KEY addr_hash (addr_hash)
) " . $wpdb->get_charset_collate() . ';' );
$GLOBALS['options'][ ZDZ_Geocoder::SCHEMA_OPTION ] = ZDZ_Geocoder::SCHEMA_VERSION;
$wpdb->make( "CREATE TABLE wp_zest_estimates (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	customer_name VARCHAR(200) NOT NULL DEFAULT '',
	customer_org VARCHAR(200) NOT NULL DEFAULT '',
	customer_street VARCHAR(200) NOT NULL DEFAULT '',
	customer_city VARCHAR(100) NOT NULL DEFAULT '',
	customer_state VARCHAR(50) NOT NULL DEFAULT '',
	customer_zip VARCHAR(20) NOT NULL DEFAULT '',
	customer_phone VARCHAR(50) NOT NULL DEFAULT '',
	salesperson VARCHAR(50) NOT NULL DEFAULT '',
	doc_number VARCHAR(50) NOT NULL DEFAULT '',
	billing_doc_num VARCHAR(50) NOT NULL DEFAULT '',
	doc_type VARCHAR(20) NOT NULL DEFAULT 'estimate',
	status VARCHAR(20) NOT NULL DEFAULT 'created',
	converted_invoice_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
	notes TEXT NULL,
	input_text LONGTEXT NULL,
	items_json LONGTEXT NULL,
	billing_doc_id VARCHAR(50) NOT NULL DEFAULT '',
	billing_invoice_id VARCHAR(50) NOT NULL DEFAULT '',
	billing_invoice_num VARCHAR(50) NOT NULL DEFAULT '',
	accepted_at DATETIME NULL DEFAULT NULL,
	created_at DATETIME NULL DEFAULT NULL,
	PRIMARY KEY  (id)
) " . $wpdb->get_charset_collate() . ';' );
$wpdb->make( "CREATE TABLE wp_zsch_appointments (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	owner_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	status VARCHAR(20) NOT NULL DEFAULT 'confirmed',
	start_utc DATETIME NULL DEFAULT NULL,
	deleted_at DATETIME NULL DEFAULT NULL,
	PRIMARY KEY  (id)
) " . $wpdb->get_charset_collate() . ';' );

add_filter( 'zdz_work_item_ref_namespaces', array( 'Zjob_Project', 'register_namespaces' ) );
add_filter( 'zdz_flow_definitions', array( 'Zjob_Project', 'register_definition' ) );
add_filter( 'zdz_media_viewer_can_view', array( 'ZJOB_Project_Photos', 'allow_granted' ), 10, 3 );

/* ── Making a world ── */

/** Forget everything kept for the request, as a new request does. */
function flush_all(): void {
	ZDZ_Data_Permissions::flush_cache();
	ZDZ_Geocoder::flush();
	ZJOB_Scope::flush_memo();
	ZJOB_Project_Locate::flush_memo();
	ZJOB_Project_Media::flush_memo();
	ZJOB_Media::flush_memo();
	ZJOB_Photo_Relevance::flush_memo(); // and the ties, the placements and the lots
	ZJOB_Notes_Anchor::flush_memo();
	ZJOB_Project_PV_Test::flush_memo();
}
/** A point some metres north and east of another. */
function away( array $p, float $north, float $east = 0.0 ): array {
	return array( $p[0] + $north / 111320.0, $p[1] + $east / ( 111320.0 * cos( deg2rad( $p[0] ) ) ) );
}
/** The address cache knows where this address is. */
function place( string $address, array $at, string $matched = '', string $precision = 'rooftop' ): void {
	global $wpdb;
	$wpdb->delete( 'wp_zdz_places', array( 'addr_hash' => ZDZ_Geocoder::hash( $address ) ) );
	$wpdb->insert( 'wp_zdz_places', array( 'addr_hash' => ZDZ_Geocoder::hash( $address ), 'address_raw' => $address, 'address_norm' => ZDZ_Geocoder::normalize_string( $address ),
		'matched_address' => '' !== $matched ? $matched : $address, 'lat' => $at[0], 'lng' => $at[1], 'precision_level' => $precision, 'provider' => 'test', 'status' => 'ok', 'updated_at' => '2026-10-01 00:00:00' ) );
	ZDZ_Geocoder::flush();
}
/** An estimate, and the Project made from it: [ estimate id, project id ]. */
function quote( int $by, string $name, string $street, array $more = array() ): array {
	global $wpdb;
	$wpdb->insert( 'wp_zest_estimates', $more + array( 'customer_name' => $name, 'customer_street' => $street, 'customer_city' => 'Springfield', 'customer_state' => 'NY', 'customer_zip' => '10001',
		'doc_number' => '', 'created_by' => $by, 'created_at' => '2026-10-01 09:00:00' ) );
	$eid = $wpdb->insert_id;
	$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => $eid, 'created_by' => $by ) );
	$wpdb->update( 'wp_zdz_work_items', array( 'created_at' => $more['created_at'] ?? '2026-10-01 09:00:00' ), array( 'id' => $pid ) );
	return array( $eid, $pid );
}
/** A job of an estimate. */
function job( int $eid, int $by, int $worker, string $name, string $address, array $more = array() ): int {
	global $wpdb;
	$wpdb->insert( 'wp_zdz_jobs', $more + array( 'component' => 'service', 'customer_name' => $name, 'customer_address' => $address, 'created_by' => $by, 'assigned_user_id' => $worker,
		'estimate_id' => $eid, 'status' => 'open', 'created_at' => '2026-10-02 09:00:00', 'updated_at' => '2026-10-02 09:00:00' ) );
	return $wpdb->insert_id;
}
/** A photo: whose, where, when, and anything else that is not a plain private camera photo. */
function photo( int $by, ?array $at, string $when = '2026-10-10 10:00:00', array $more = array() ): int {
	global $wpdb;
	static $n = 0;
	$n++;
	if ( isset( $more['meta'] ) ) {
		$more['meta_json'] = json_encode( $more['meta'] );
		unset( $more['meta'] );
	}
	$wpdb->insert( 'wp_zdz_user_media', $more + array( 'user_id' => $by, 'file_url' => 'https://app.example.com/wp-content/uploads/raw-' . $n . '.jpg', 'filename' => 'raw-' . $n . '.jpg', 'media_type' => 'photo',
		'source_app' => 'zdz-camera', 'privacy' => 'private', 'title' => 'Photo ' . $n, 'share_token' => str_repeat( 'a', 26 ) . sprintf( '%06d', $n ), 'captured_at' => $when, 'created_at' => $when, 'updated_at' => $when,
		'gps_lat' => $at ? $at[0] : null, 'gps_lng' => $at ? $at[1] : null ) );
	return $wpdb->insert_id;
}
/** Confirm somebody on a step, as the app stores it. */
function on_step( string $pid, string $role, int $uid ): void {
	$GLOBALS['wpdb']->insert( ZJOB_Project_People::table(), array( 'project_id' => $pid, 'role' => $role, 'user_id' => $uid, 'confirmed_by' => MORGAN, 'confirmed_at' => '2026-10-03 09:00:00' ) );
}
/** The Route Planner's answer about its photos. */
function planner_says( array $about, bool $unread = false ): void {
	remove_all_filters( 'zjob_photo_projects' );
	add_filter( 'zjob_photo_projects', static function ( $out, $ids ) use ( $about, $unread ) {
		foreach ( $about as $mid => $a ) {
			$out[ $mid ] = $a;
		}
		$out['answered'][] = 'zdz-route-planner';
		if ( $unread ) {
			$out['unread'] = true;
		}
		return $out;
	}, 10, 2 );
}
/** Sorted photo ids of a panel's items. */
function ids( $r ): array {
	$x = array_map( 'intval', array_column( is_array( $r ) ? ( $r['items'] ?? ( $r['media'] ?? array() ) ) : array(), 'media_id' ) );
	sort( $x );
	return $x;
}
/** Everything stored, as one string, to see that a read wrote nothing. */
function stored(): string {
	$out = '';
	foreach ( array( 'wp_zdz_user_media', 'wp_zdz_job_media', 'wp_zdz_project_media', 'wp_zdz_photo_places', 'wp_zdz_jobs', 'wp_zdz_work_items', 'wp_zdz_job_events' ) as $t ) {
		$out .= json_encode( $GLOBALS['wpdb']->get_results( "SELECT * FROM {$t}", ARRAY_A ) );
	}
	return md5( $out );
}

/** Every card of a person's Projects list, page after page, whatever section it is in. */
function whole_list( int $uid, string $view = 'all', bool $due = false ): array {
	$r = ZJOB_Projects_Ajax::list_reply( $uid, $view, $due );
	foreach ( $r['sections'] ?? array() as $s ) {
		$have = count( array_filter( $r['rows'], static function ( $row ) use ( $s ) { return $row['section'] === $s['section']; } ) );
		while ( $have < $s['n'] ) {
			$more = ZJOB_Projects_Ajax::list_reply( $uid, $view, $due, array( 'stage' => $s['section'], 'offset' => $have ) )['rows'];
			if ( ! $more ) {
				break;
			}
			$r['rows'] = array_merge( $r['rows'], $more );
			$have     += count( $more );
		}
	}
	return $r;
}
