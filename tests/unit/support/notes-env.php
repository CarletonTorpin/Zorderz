<?php
/**
 * A small WordPress for the stand-alone Notes tests (test-notes-*.php): each runs in its own PHP process, so it can stand
 * in for WordPress itself. A real SQL database (SQLite in memory) made from the app's own CREATE TABLE statements; hooks
 * with priorities; a clock that is set; the platform's own access classes; and stand-ins for the apps Notes asks:
 *
 *   NT_Jobs        the Jobs app's answers. Its Projects have ids of the real shape. Every one gives the same number when it
 *                  is cast to one, so code that made a number of an id would mix them all up.
 *   NT_Marketing   the marketing apps' answers.
 *   NT_Charts      the reader's door.
 *   ZDZ_Privacy_View   on for the accounts in $on; its coder can be made to fail.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DOING_AJAX', true );

$GLOBALS['NT'] = array(
	'now' => strtotime( '2026-11-23 21:00:00 UTC' ),   // Monday, three in the afternoon in Chicago
	'opt' => array(), 'tr' => array(), 'filters' => array(), 'actions' => array(), 'cron' => array(), 'enq' => array(), 'loc' => array(),
	'uid' => 0, 'nonce_ok' => true, 'nonce_seen' => array(), 'meta' => array(),
	'roles' => array(
		7 => array( 'zdz_tech' ), 8 => array( 'zdz_sales' ), 9 => array( 'zdz_operator' ), 12 => array( 'zdz_mfg' ), 14 => array( 'zdz_tech' ),
		20 => array( 'zdz_owner' ), 21 => array( 'zdz_admin' ), 30 => array( 'zdz_general' ), 40 => array( 'subscriber' ),
	),
);
$GLOBALS['NT']['meta'][14] = array( 'zdz_denied_apps' => array( 'zdz-notes' ) );                  // an administrator took it away
$GLOBALS['NT']['meta'][8]  = array( 'zdz_allowed_apps' => array( 'leads' ), 'zdz_user_initials' => 'JR' );   // an app list written before Notes existed
$GLOBALS['NT']['meta'][7]  = array( 'zdz_user_initials' => 'AR' );

/* ------------------------------------------------------------------ hooks, options, people */

function add_filter( $h, $cb, $prio = 10, $n = 1 ) { $GLOBALS['NT']['filters'][ $h ][ $prio ][] = array( $cb, $n ); return true; }
function add_action( $h, $cb, $prio = 10, $n = 1 ) { return add_filter( $h, $cb, $prio, $n ); }
function has_filter( $h ) { return ! empty( $GLOBALS['NT']['filters'][ $h ] ); }
function apply_filters( $h, $v = null, ...$a ) {
	$by = $GLOBALS['NT']['filters'][ $h ] ?? array();
	ksort( $by );
	foreach ( $by as $list ) {
		foreach ( $list as $f ) {
			$v = call_user_func_array( $f[0], array_slice( array_merge( array( $v ), $a ), 0, max( 1, $f[1] ) ) );
		}
	}
	return $v;
}
function do_action( $h, ...$a ) { apply_filters( $h, null, ...$a ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['NT']['opt'] ) ? $GLOBALS['NT']['opt'][ $k ] : $d; }
function update_option( $k, $v, $auto = null ) { $GLOBALS['NT']['opt'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['NT']['opt'][ $k ] ); return true; }
function get_transient( $k ) { $t = $GLOBALS['NT']['tr'][ $k ] ?? null; return $t && $t[1] > $GLOBALS['NT']['now'] ? $t[0] : false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['NT']['tr'][ $k ] = array( $v, $GLOBALS['NT']['now'] + $ttl ); return true; }
function delete_transient( $k ) { unset( $GLOBALS['NT']['tr'][ $k ] ); return true; }
function get_current_user_id() { return $GLOBALS['NT']['uid']; }
function is_user_logged_in() { return $GLOBALS['NT']['uid'] > 0; }
function get_userdata( $uid ) { $r = $GLOBALS['NT']['roles'][ (int) $uid ] ?? null; return null === $r ? false : (object) array( 'ID' => (int) $uid, 'roles' => $r, 'display_name' => 'Person ' . (int) $uid ); }
function get_user_meta( $uid, $k = '', $one = false ) { return $GLOBALS['NT']['meta'][ (int) $uid ][ $k ] ?? ( $one ? '' : array() ); }
function user_can( $uid, $cap ) { return 'manage_options' === $cap && in_array( 'administrator', (array) ( $GLOBALS['NT']['roles'][ (int) $uid ] ?? array() ), true ); }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Example Co' : ''; }
function _n( $a, $b, $n, $d = null ) { return 1 === (int) $n ? $a : $b; }
function __( $s, $d = null ) { return $s; }
function esc_html__( $s, $d = null ) { return htmlspecialchars( $s, ENT_QUOTES ); }
function esc_html_e( $s, $d = null ) { echo esc_html__( $s ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function selected( $on, $is = true, $echo = true ) { $s = $on === $is ? ' selected="selected"' : ''; if ( $echo ) { echo $s; } return $s; }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_json_encode( $v, $o = 0 ) { return json_encode( $v, $o ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }
function wp_parse_url( $u, $c = -1 ) { return parse_url( (string) $u, $c ); }
function home_url( $p = '' ) { return 'https://app.example.com' . $p; }
function get_locale() { return 'en_US'; }
function plugin_dir_path( $f ) { return dirname( $f ) . '/'; }
function plugin_dir_url( $f ) { return 'https://app.example.com/wp-content/plugins/zorderz-apps/apps/' . basename( dirname( $f ) ) . '/'; }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function register_setting( $group, $name, $args = array() ) { $GLOBALS['NT']['settings'][ $name ] = array( $group, $args ); }
function wp_timezone() { return new DateTimeZone( 'America/Chicago' ); }
function wp_date( $f, $ts = null, $tz = null ) { return ( new DateTimeImmutable( '@' . ( $ts ?? $GLOBALS['NT']['now'] ) ) )->setTimezone( $tz ?? wp_timezone() )->format( $f ); }
function wp_create_nonce( $a ) { return 'nonce-' . $a; }
function wp_script_is( $h, $what = 'enqueued' ) { return in_array( $h, array( 'zdz-app-js', 'zdz-kit-js' ), true ); }
function wp_enqueue_script( $h, ...$a ) { $GLOBALS['NT']['enq'][] = $h; }
function wp_enqueue_style( $h, ...$a ) { $GLOBALS['NT']['enq'][] = $h; }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['NT']['loc'][ $name ] = $data; }
function wp_next_scheduled( $h ) { return $GLOBALS['NT']['cron'][ $h ] ?? false; }
function wp_schedule_single_event( $ts, $h ) { $GLOBALS['NT']['cron'][ $h ] = $ts; return true; }
function wp_unschedule_event( $ts, $h ) { unset( $GLOBALS['NT']['cron'][ $h ] ); return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['NT']['cron'][ $h ] ); return 1; }

/** What a request answered. */
final class NT_Reply extends Exception {
	public $ok, $data, $status;
	public function __construct( bool $ok, $data, int $status ) { parent::__construct( 'reply' ); $this->ok = $ok; $this->data = $data; $this->status = $status; }
}
function wp_send_json_success( $data = null, $status = 200 ) { throw new NT_Reply( true, json_decode( json_encode( $data ), true ), (int) $status ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new NT_Reply( false, json_decode( json_encode( $data ), true ), (int) $status ); }
function check_ajax_referer( $action, $field = false ) {
	$GLOBALS['NT']['nonce_seen'] = array( $action, $field );
	if ( ! $GLOBALS['NT']['nonce_ok'] ) {
		throw new NT_Reply( false, -1, 403 );
	}
	return 1;
}

/* ------------------------------------------------------------------ the database */

/** $wpdb over SQLite: what Notes uses of it. $break names a word; a statement holding it fails, as a broken table would. */
final class NT_DB {
	public $prefix = 'wp_', $insert_id = 0, $last_error = '', $break = '', $log = array();
	private $pdo, $quiet = false;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
	}
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function suppress_errors( $on = true ) { $was = $this->quiet; $this->quiet = $on; return $was; }
	public function prepare( $sql, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		$i = 0;
		$n = preg_match_all( '/%[dsf]/', $sql );
		if ( $n !== count( $a ) ) {
			throw new RuntimeException( "prepare(): $n places, " . count( $a ) . " values: $sql" );
		}
		return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $a ) {
			$v = $a[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? (string) (float) $v : $this->pdo->quote( (string) $v ) );
		}, $sql );
	}
	private function run( string $sql ) {
		$this->last_error = '';
		$this->log[]      = $sql;
		try {
			if ( '' !== $this->break && false !== strpos( $sql, $this->break ) ) {
				throw new RuntimeException( 'broken' );
			}
			return $this->pdo->query( $sql );
		} catch ( Throwable $e ) {
			$this->last_error = $e->getMessage();
			return null;
		}
	}
	public function query( $sql ) { $s = $this->run( $sql ); return $s ? $s->rowCount() : false; }
	public function get_results( $sql, $o = null ) { $s = $this->run( $sql ); return $s ? $s->fetchAll( PDO::FETCH_ASSOC ) : array(); }
	public function get_row( $sql, $o = null ) { return $this->get_results( $sql )[0] ?? null; }
	public function get_col( $sql ) { return array_map( static function ( $r ) { return reset( $r ); }, $this->get_results( $sql ) ); }
	public function get_var( $sql ) { $r = $this->get_row( $sql ); return $r ? reset( $r ) : null; }
	private function lit( $v ) { return null === $v ? 'NULL' : $this->pdo->quote( (string) $v ); }
	public function insert( $t, $row ) {
		$s = $this->run( "INSERT INTO $t (" . implode( ',', array_keys( $row ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'lit' ), $row ) ) . ')' );
		$this->insert_id = $s ? (int) $this->pdo->lastInsertId() : 0;
		return $s ? 1 : false;
	}
	private function pairs( array $row, string $by, bool $where ) {
		return implode( $by, array_map( function ( $k, $v ) use ( $where ) { return $where && null === $v ? "$k IS NULL" : "$k = " . $this->lit( $v ); }, array_keys( $row ), $row ) );
	}
	public function update( $t, $set, $where ) { return $this->query( "UPDATE $t SET " . $this->pairs( $set, ', ', false ) . ' WHERE ' . $this->pairs( $where, ' AND ', true ) ); }
	public function delete( $t, $where ) { return $this->query( "DELETE FROM $t WHERE " . $this->pairs( $where, ' AND ', true ) ); }
	/** One CREATE TABLE as dbDelta takes it, made in SQLite's words. */
	public function make( string $sql ) {
		if ( ! preg_match( '/CREATE TABLE (\S+) \(\n(.*)\n\)/s', $sql, $m ) ) {
			throw new RuntimeException( 'not a CREATE TABLE as dbDelta reads one' );
		}
		$cols = array();
		foreach ( explode( ",\n", $m[2] ) as $line ) {
			$line = trim( str_replace( ' unsigned', '', $line ) );
			if ( 0 === strpos( $line, 'KEY ' ) || 'PRIMARY KEY  (id)' === $line ) {
				continue;
			}
			$cols[] = false !== strpos( $line, 'AUTO_INCREMENT' ) ? strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT' : $line;
		}
		foreach ( (array) ( $GLOBALS['NT']['no_columns'] ?? array() ) as $c ) {
			$cols = array_values( array_filter( $cols, static function ( $l ) use ( $c ) { return 0 !== strpos( $l, $c . ' ' ); } ) );
		}
		$this->pdo->query( "DROP TABLE IF EXISTS {$m[1]}" );
		$this->pdo->query( "CREATE TABLE {$m[1]} (" . implode( ', ', $cols ) . ')' );
	}
}
function dbDelta( $sql ) { $GLOBALS['wpdb']->make( $sql ); return array(); }
$GLOBALS['wpdb'] = new NT_DB();

/* ------------------------------------------------------------------ the platform */

$nt_root = dirname( __DIR__, 3 );
require_once $nt_root . '/zorderz/inc/interface-zdz-app.php';
foreach ( array( 'user-roles', 'plugin-api', 'hierarchy', 'business-profile', 'ask-phrases', 'ask-actions', 'identity-pack', 'doc-number' ) as $nt_f ) {
	require_once $nt_root . '/zorderz/inc/class-zdz-' . $nt_f . '.php';
}
require_once $nt_root . '/zorderz-apps/apps/jobs/includes/flow/class-zdz-ulid.php';

/** Privacy View as Notes meets it. */
final class ZDZ_Privacy_View {
	public static $on = array(), $broken = false;
	private static function code( $what, $v ) { if ( self::$broken ) { throw new RuntimeException( 'no coder' ); } return $what . '-' . substr( md5( strtolower( (string) $v ) ), 0, 6 ); }
	public static function is_on( $uid = null ) { return in_array( null === $uid ? get_current_user_id() : (int) $uid, self::$on, true ); }
	public static function app_allowed( $app ) { return in_array( $app, apply_filters( 'zdz_privacy_view_allowed_apps', array( 'sales-analytics' ), get_current_user_id() ), true ); }
	public static function customer( $n ) { return self::code( 'Cust', $n ); }
	public static function street( $n ) { return self::code( 'street', $n ); }
	public static function staff( $n ) { return self::code( 'Staff', $n ); }
	public static function whole_addresses( $s ) {
		$s = (string) preg_replace( '~https?://\S+~i', '[link]', (string) $s );
		return (string) preg_replace_callback( '/[^\s<>]+@[^\s<>]+\.[a-z]{2,}/iu', static function ( $m ) { return self::code( 'mail', $m[0] ); }, $s );
	}
	public static function mask_prose( $s ) { self::code( 'x', 'x' ); return str_replace( 'Jordan', 'Cust-prose', $s ); }
}

/* ------------------------------------------------------------------ the apps Notes asks */

final class NT_Jobs {
	/** id => label, city, open (who may open it), on (who is on it), at (who their photos of today put there), day, marked, test, names, streets, answers (an id to answer with instead) */
	public static $p = array(), $cands = array(), $find = array(), $clean = true, $asked = array();
	public static function id( int $n ): string { return '01J8ZQ4T7M' . sprintf( '%016d', $n ); }
	public static function add( int $n, array $row ): string {
		$id             = self::id( $n );
		self::$p[ $id ] = $row + array( 'label' => "$n Example Lane", 'city' => 'Sampletown', 'open' => array(), 'on' => array(), 'at' => array(), 'day' => '', 'marked' => false, 'names' => array(), 'streets' => array() );
		return $id;
	}
	private static function seen( string $what, $pid ) { self::$asked[] = $what; if ( ! is_string( $pid ) ) { throw new RuntimeException( "$what was asked with an id that is not text" ); } }
	public static function on(): void {
		add_filter( 'zdz_notes_project', static function ( $v, $pid, $uid ) {
			self::seen( 'project', $pid );
			$p = self::$p[ $pid ] ?? null;
			return $p && in_array( $uid, $p['open'], true ) ? array( 'id' => $p['answers'] ?? $pid, 'label' => $p['label'], 'city' => $p['city'], 'install_day' => $p['day'], 'on_job' => in_array( $uid, $p['on'], true ), 'test' => $p['test'] ?? $p['marked'], 'marked_test' => $p['marked'], 'code' => $p['code'] ?? '' ) : null;
		}, 10, 3 );
		add_filter( 'zdz_notes_project_candidates', static function ( $v, $uid, $point ) { self::$asked[] = 'candidates'; return self::$cands; }, 10, 3 );
		add_filter( 'zdz_notes_find_projects', static function ( $v, $uid, $words, $number = '' ) { self::$asked[] = 'find:' . $words . ( '' !== $number ? " ($number)" : '' ); return is_callable( self::$find ) ? call_user_func( self::$find, $words, $number ) : self::$find; }, 10, 4 );
		add_filter( 'zdz_notes_at_project', static function ( $v, $uid, $pid ) { self::seen( 'at', $pid ); return in_array( $uid, self::$p[ $pid ]['at'] ?? array(), true ); }, 10, 3 );
		add_filter( 'zdz_notes_on_job_ids', static function ( $v, $uid ) {
			return array_keys( array_filter( self::$p, static function ( $p ) use ( $uid ) { return in_array( $uid, $p['on'], true ); } ) );
		}, 10, 2 );
		add_filter( 'zdz_notes_clean_for_project', static function ( $v, $text, $pid ) {
			self::seen( 'clean', $pid );
			if ( ! self::$clean ) {
				return null;
			}
			$no_money = preg_replace( '/\$\s?\d[\d,.]*/', '', $text );
			$no_code  = preg_replace( '/\bcode (is )?#?\d{3,6}\b/i', 'code [sealed]', $no_money );
			return array( 'text' => trim( preg_replace( '/ {2,}/', ' ', $no_code ) ), 'amounts' => $no_money !== $text, 'sealed' => $no_code !== $no_money );
		}, 10, 3 );
		add_filter( 'zdz_notes_project_words_to_code', static function ( $v, $pid, $uid ) { self::seen( 'words', $pid ); return array( 'names' => self::$p[ $pid ]['names'] ?? array(), 'streets' => self::$p[ $pid ]['streets'] ?? array() ); }, 10, 3 );
	}
}

final class NT_Marketing {
	/** key => label, see (who may see it), mine (whose it is) */
	public static $items = array(), $here = array(), $asked = 0, $throw = false;
	public static function on(): void {
		add_filter( 'zdz_marketing_here', static function ( $v, $point, $now ) { self::$asked++; if ( self::$throw ) { throw new RuntimeException( 'x' ); } return self::$here; }, 10, 3 );
		add_filter( 'zdz_marketing_where', static function ( $v, $uid, $key ) {
			if ( self::$throw ) { throw new RuntimeException( 'x' ); }
			$i = self::$items[ $key ] ?? null;
			return $i && in_array( $uid, $i['see'], true ) ? array( 'key' => $i['answers'] ?? $key, 'kind' => strtok( $key, ':' ), 'label' => $i['label'], 'mine' => in_array( $uid, $i['mine'] ?? array(), true ) ) : null;
		}, 10, 3 );
		add_filter( 'zdz_marketing_items', static function ( $v, $uid, $args ) {
			self::$asked++;
			$out = array();
			foreach ( self::$items as $k => $i ) { if ( in_array( $uid, $i['mine'] ?? array(), true ) ) { $out[] = array( 'key' => $k, 'mine' => true ); } }
			return $out;
		}, 10, 3 );
	}
}

final class NT_Charts {
	public static $sent = array(), $answer = null;
	public static function on(): void {
		add_filter( 'zdz_charts_note_read', static function ( $v, $uid, $note ) { self::$sent[] = array( 'uid' => $uid ) + $note; return is_callable( self::$answer ) ? call_user_func( self::$answer, $note ) : self::$answer; }, 10, 3 );
	}
}

/* ------------------------------------------------------------------ helpers */

/** Make a request as this person, with these fields. */
function ask( int $uid, string $action, array $fields = array() ): NT_Reply {
	$GLOBALS['NT']['uid'] = $uid;
	$_POST = $_REQUEST = array_map( 'strval', $fields ) + array( 'action' => $action, 'nonce' => 'x' );
	ZNOTE_Notes::flush_memo();
	try {
		do_action( 'admin_init' );
		do_action( 'wp_ajax_' . $action );
	} catch ( NT_Reply $r ) {
		return $r;
	}
	throw new RuntimeException( "$action answered nothing" );
}
/** The last act of a request: what WordPress runs once the reply is out. */
function end_request(): void { $f = $GLOBALS['NT']['filters']['shutdown'] ?? array(); unset( $GLOBALS['NT']['filters']['shutdown'] ); foreach ( $f as $list ) { foreach ( $list as $c ) { call_user_func( $c[0] ); } } }
function row_of( int $id ): ?array { return $GLOBALS['wpdb']->get_row( "SELECT * FROM wp_zdz_notes WHERE id = $id" ); }
function put_row( int $id, array $set ): void { $GLOBALS['wpdb']->update( 'wp_zdz_notes', $set, array( 'id' => $id ) ); }
/** Write a note and give back its id. */
function note( int $uid, string $body, array $fields = array() ): int {
	$r = ask( $uid, 'znote_add', array( 'body' => $body, 'origin' => 'home' ) + $fields );
	if ( ! $r->ok ) { throw new RuntimeException( 'not saved: ' . json_encode( $r->data ) ); }
	return (int) $r->data['note']['id'];
}
/** A day this many days from today, in the site's own time. */
function day( int $plus ): string { return ( new DateTimeImmutable( '@' . $GLOBALS['NT']['now'] ) )->setTimezone( wp_timezone() )->modify( sprintf( '%+d days', $plus ) )->format( 'Y-m-d' ); }
function later( int $seconds ): void { $GLOBALS['NT']['now'] += $seconds; ZNOTE_Notes::flush_memo(); }
function today_of( int $uid ): array { $r = ask( $uid, 'znote_today' ); $out = array(); foreach ( $r->data['items'] ?? array() as $n ) { $out[ $n['id'] ] = $n['due']; } return $out; }

$GLOBALS['nt_checks'] = 0;
$GLOBALS['nt_failed'] = 0;
function check( bool $ok, string $what, $got = null ): void {
	$GLOBALS['nt_checks']++;
	if ( ! $ok ) {
		$GLOBALS['nt_failed']++;
		echo "FAIL: $what", null === $got ? '' : "\n      got: " . json_encode( $got, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
	}
}
function finish(): void {
	echo $GLOBALS['nt_checks'], ' checks, ', $GLOBALS['nt_failed'], " failed\n";
	exit( $GLOBALS['nt_failed'] ? 1 : 0 );
}

/* ------------------------------------------------------------------ the app itself */

require_once $nt_root . '/zorderz-apps/apps/notes/app.php';
ZNOTE_Notes::$clock  = static function () { return $GLOBALS['NT']['now']; };
ZNOTE_Read::$finish  = static function () { return true; };
do_action( 'plugins_loaded' );
do_action( 'after_setup_theme' );
do_action( 'init' );
unset( $nt_root, $nt_f );
