<?php
/**
 * A small site for the Estimates app's stand-alone tests (a PHP process of their own): the app runs as it ships, from its
 * app.php, with working hooks and requests that end where WordPress ends them.
 *
 *   tables    made by the app's own install from its own schema, over an in-memory SQLite database (Est_Site_DB)
 *   people    est_site_people( [ id => [ role, code, name, email ] ] ); as_user( id )
 *   requests  est_site_post( action, fields ) runs admin_init and the action's handlers, as admin-ajax.php does
 *   the way out  what leaves the site is kept, not sent: est_site_mail(), est_site_calls(), est_site_fired()
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

$GLOBALS['est_site'] = array( 'hooks' => array(), 'fired' => array(), 'mail' => array(), 'calls' => array(), 'cron' => array(), 'seen' => array() );

/* ── hooks ── */
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['est_site']['hooks'][ $hook ][ $priority ][] = array( $cb, $args );
	ksort( $GLOBALS['est_site']['hooks'][ $hook ] );
	return true;
}
function add_action( ...$a ) { return add_filter( ...$a ); }
function remove_filter( $hook, $cb, $priority = 10 ) {
	foreach ( $GLOBALS['est_site']['hooks'][ $hook ][ $priority ] ?? array() as $i => $h ) {
		if ( $h[0] === $cb ) {
			unset( $GLOBALS['est_site']['hooks'][ $hook ][ $priority ][ $i ] );
			return true;
		}
	}
	return false;
}
function remove_action( ...$a ) { return remove_filter( ...$a ); }
function has_filter( $hook, $cb = false ) { return (bool) array_filter( $GLOBALS['est_site']['hooks'][ $hook ] ?? array() ); }
function has_action( ...$a ) { return has_filter( ...$a ); }
function apply_filters( $hook, $value = null, ...$rest ) {
	foreach ( $GLOBALS['est_site']['hooks'][ $hook ] ?? array() as $at ) {
		foreach ( $at as $h ) {
			$value = call_user_func_array( $h[0], array_slice( array_merge( array( $value ), $rest ), 0, $h[1] ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['est_site']['fired'][] = $hook;
	foreach ( $GLOBALS['est_site']['hooks'][ $hook ] ?? array() as $at ) {
		foreach ( $at as $h ) {
			call_user_func_array( $h[0], array_slice( $args, 0, $h[1] ) );
		}
	}
}
function do_action_ref_array( $hook, $args ) { do_action( $hook, ...$args ); }

/* ── requests ── */
final class Est_Site_Reply extends Exception {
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
function wp_send_json_success( $data = null, $status = 200 ) { throw new Est_Site_Reply( true, $data, $status ); }
function wp_send_json_error( $data = null, $status = 200 ) { throw new Est_Site_Reply( false, $data, $status ); }
function wp_die( $message = '', $title = '', $args = array() ) { throw new Est_Site_Reply( null, $message, is_int( $title ) ? $title : ( $args['response'] ?? 500 ) ); }
function check_ajax_referer( $action = -1, $arg = false, $die = true ) {
	$ok = 'nonce-' . $action === ( $_REQUEST[ (string) $arg ] ?? '' );
	if ( ! $ok && $die ) {
		wp_die( -1, 403 );
	}
	return $ok ? 1 : false;
}
function wp_verify_nonce( $nonce, $action = -1 ) { return 'nonce-' . $action === $nonce ? 1 : false; }
function wp_create_nonce( $action = -1 ) { return 'nonce-' . $action; }
function wp_doing_ajax() { return ! empty( $GLOBALS['est_site']['ajax'] ); }
function wp_doing_cron() { return ! empty( $GLOBALS['est_site']['in_cron'] ); }
function wp_hash( $data, $scheme = 'auth' ) { return hash_hmac( 'md5', $data, 'example-salt-' . $scheme ); }

/* ── people ── */
function get_userdata( $uid ) {
	$u = $GLOBALS['est_site']['people'][ (int) $uid ] ?? null;
	return $u ? (object) array( 'ID' => (int) $uid, 'roles' => array( $u[0] ), 'display_name' => $u[2], 'user_login' => 'user' . (int) $uid, 'user_email' => $u[3] ) : false;
}
function get_user_by( $field, $value ) {
	foreach ( array_keys( $GLOBALS['est_site']['people'] ) as $id ) {
		$u = get_userdata( $id );
		if ( ( 'id' === strtolower( $field ) && (int) $value === $id ) || ( 'email' === $field && $value === $u->user_email ) || ( 'login' === $field && $value === $u->user_login ) ) {
			return $u;
		}
	}
	return false;
}
function wp_get_current_user() { return get_userdata( get_current_user_id() ) ?: (object) array( 'ID' => 0, 'roles' => array(), 'display_name' => '', 'user_email' => '' ); }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function is_user_logged_in() { return get_current_user_id() > 0; }
function as_user( int $uid ): void { $GLOBALS['zdz_test_current_user'] = $uid; }
/** @param array $people id => [ role, short code, name, email ] */
function est_site_people( array $people ): void {
	$GLOBALS['est_site']['people'] = $people;
	foreach ( $people as $id => $p ) {
		$GLOBALS['zdz_test_user_roles'][ $id ] = array( $p[0] );
		$GLOBALS['zdz_test_user_names'][ $id ] = $p[2];
		$GLOBALS['zdz_test_user_meta'][ $id ]  = '' !== $p[1] ? array( 'zdz_user_initials' => $p[1] ) : array();
		$GLOBALS['zdz_test_users'][]           = (object) array( 'ID' => $id, 'roles' => array( $p[0] ), 'display_name' => $p[2], 'user_email' => $p[3] );
	}
}

/* ── options, transients, events ── */
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function add_option( $k, $v = '', $d = '', $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $GLOBALS['zdz_test_options'][ $k ] ?? $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
function wp_next_scheduled( $hook, $args = array() ) { return time() + 60; }
function wp_schedule_event( ...$a ) { return true; }
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['est_site']['cron'][] = $hook; return true; }
function wp_clear_scheduled_hook( ...$a ) { return 0; }

/* ── the way out ── */
/** What WordPress's own mailer hands to phpmailer_init, as far as recipients go. */
final class Est_Site_Mailer {
	public $to = array();
	public function getAllRecipientAddresses() { return array_fill_keys( $this->to, true ); }
	public function clearAllRecipients() { $this->to = array(); }
	public function addAddress( $a, $name = '' ) { $this->to[] = $a; return true; }
	public function addCC( $a, $name = '' ) { $this->to[] = $a; return true; }
	public function addBCC( $a, $name = '' ) { $this->to[] = $a; return true; }
}
function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
	$a = apply_filters( 'wp_mail', compact( 'to', 'subject', 'message', 'headers', 'attachments' ) );
	$m = new Est_Site_Mailer();
	array_map( array( $m, 'addAddress' ), is_array( $a['to'] ) ? $a['to'] : explode( ',', (string) $a['to'] ) );
	foreach ( (array) $a['headers'] as $h ) {
		if ( preg_match( '/^\s*b?cc\s*:\s*(.+)$/i', (string) $h, $c ) ) {
			$m->addCC( trim( $c[1] ) );
		}
	}
	do_action( 'phpmailer_init', $m );
	if ( ! empty( $GLOBALS['est_site']['mail_fails'] ) || ! $m->to ) {
		return false;
	}
	$GLOBALS['est_site']['mail'][] = array( 'to' => $m->to, 'subject' => $a['subject'], 'body' => $a['message'], 'headers' => (array) $a['headers'] );
	return true;
}
function wp_remote_request( $url, $args = array() ) { $GLOBALS['est_site']['calls'][] = array( 'url' => $url, 'args' => $args ); return new WP_Error( 'off', 'Nothing leaves this process.' ); }
function wp_remote_post( $url, $args = array() ) { return wp_remote_request( $url, array( 'method' => 'POST' ) + $args ); }
function wp_remote_get( $url, $args = array() ) { return wp_remote_request( $url, $args ); }
function wp_safe_remote_post( $url, $args = array() ) { return wp_remote_post( $url, $args ); }
function wp_safe_remote_get( $url, $args = array() ) { return wp_remote_request( $url, $args ); }
function est_site_mail(): array { return $GLOBALS['est_site']['mail']; }
function est_site_calls(): array { return $GLOBALS['est_site']['calls']; }
/** The events fired since $from (a count of them) whose name starts with this app's or the platform's prefix, the platform's plumbing left out. */
function est_site_fired( int $from = 0 ): array {
	return array_values( array_filter( array_slice( $GLOBALS['est_site']['fired'], $from ), static function ( $h ) {
		return preg_match( '/^(?:zest|zdz|zjob|zagr)_/', $h ) && 0 !== strpos( $h, 'zdz_privacy' );
	} ) );
}

/* ── text ── */
function _x( $s, $context = '', $d = null ) { return $s; }
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return str_replace( '&', '&#038;', (string) $s ); }
function esc_url_raw( $s, $p = null ) { return (string) $s; }
function esc_html__( $s, $d = null ) { return esc_html( $s ); }
function esc_attr__( $s, $d = null ) { return esc_attr( $s ); }
function esc_html_e( $s, $d = null ) { echo esc_html( $s ); }
function esc_attr_e( $s, $d = null ) { echo esc_attr( $s ); }
function wp_kses_post( $s ) { return (string) $s; }
function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, null === $ts ? time() : (int) $ts ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function is_admin() { return false; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }

/* ── the page ── */
function wp_enqueue_style( ...$a ) {}
function wp_enqueue_script( $h, ...$a ) { $GLOBALS['est_site']['scripts'][] = $h; }
function wp_script_is( $h, $list = 'enqueued' ) { return 'zdz-kit-js' === $h; }
function wp_localize_script( $h, $name, $data ) { $GLOBALS['est_site']['config'] = $data; }
function register_rest_route( ...$a ) { return true; }
function register_setting( ...$a ) {}

/* ── WordPress itself: a folder of its own, for the schema file the install asks for ── */
$est_site_wp = sys_get_temp_dir() . '/zdz-est-site-' . getmypid();
@mkdir( $est_site_wp . '/wp-admin/includes', 0700, true );
file_put_contents( $est_site_wp . '/wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function( static function () use ( $est_site_wp ) {
	@unlink( $est_site_wp . '/wp-admin/includes/upgrade.php' );
	foreach ( array( '/wp-admin/includes', '/wp-admin', '' ) as $d ) {
		@rmdir( $est_site_wp . $d );
	}
} );
define( 'ABSPATH', $est_site_wp . '/' );
error_reporting( E_ALL & ~E_DEPRECATED & ~E_WARNING );   // the bootstrap sets ABSPATH too
require dirname( __DIR__, 2 ) . '/bootstrap-unit.php';
error_reporting( E_ALL & ~E_DEPRECATED );
define( 'WEEK_IN_SECONDS', 604800 );
define( 'OBJECT', 'OBJECT' );
require_once __DIR__ . '/privacy-stubs.php';

/**
 * A $wpdb over SQLite that runs the app's own statements, the few words the two databases spell differently put right.
 * `fail`: a function that says true of a statement that is to fail. `held`: lock names somebody else has. `named`: false
 * for a database with no named locks, which answers such a question with neither 1 nor 0. `log`: every statement as the
 * app wrote it.
 */
final class Est_Site_DB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $users      = 'wp_users';
	public $usermeta   = 'wp_usermeta';
	public $posts      = 'wp_posts';
	public $insert_id  = 0;
	public $last_error = '';
	public $log        = array();
	public $held       = array();
	public $mine       = array();
	public $named      = true;
	public $fail       = null;
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'NOW', static function () { return gmdate( 'Y-m-d H:i:s' ); }, 0 );
		$this->pdo->sqliteCreateFunction( 'CONCAT', static function ( ...$p ) { return implode( '', $p ); } );
		$this->pdo->sqliteCreateFunction( 'IF', static function ( $c, $a, $b ) { return $c ? $a : $b; }, 3 );
		$this->pdo->sqliteCreateFunction( 'GET_LOCK', function ( $n ) {
			if ( in_array( $n, $this->held, true ) ) { return 0; }
			$this->mine[] = $n;
			return 1;
		}, 2 );
		$this->pdo->sqliteCreateFunction( 'RELEASE_LOCK', function ( $n ) { $this->mine = array_values( array_diff( $this->mine, array( $n ) ) ); return 1; }, 1 );
		$this->pdo->query( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )' );
	}
	public function get_charset_collate() { return ''; }
	public function suppress_errors( $on = true ) { return false; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$i    = 0;
		return preg_replace_callback( '/%[dsfF]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : ( '%s' === $m[0] ? $this->pdo->quote( (string) $v ) : (string) (float) $v );
		}, $sql );
	}
	/** The columns of a table; none when it is not there. */
	public function columns( string $table ): array {
		return array_map( static function ( $c ) { return (string) $c['name']; }, $this->pdo->query( 'PRAGMA table_info(' . preg_replace( '/\W/', '', $table ) . ')' )->fetchAll( PDO::FETCH_ASSOC ) );
	}
	private function put( string $sql ): string {
		$sql = preg_replace( array( '/^\s*START TRANSACTION\s*$/i', '/^\s*INSERT IGNORE INTO/i', "/TRIM\(LEADING '0' FROM (\w+)\)/", '/AS UNSIGNED\s*\)/i', '/AS CHAR\s*\)/i', '/DATE_SUB\(NOW\(\), INTERVAL (\d+) DAY\)/' ), array( 'BEGIN', 'INSERT OR IGNORE INTO', "LTRIM($1, '0')", 'AS INTEGER)', 'AS TEXT)', "datetime('now','-$1 day')" ), $sql );
		return (string) preg_replace( "/(LIKE '(?:[^']|'')*\\\\(?:[^']|'')*')/", "$1 ESCAPE '\\'", $sql );
	}
	private function run( string $sql ) {
		$this->log[]      = $sql;
		$this->last_error = '';
		if ( $this->fail && ( $this->fail )( $sql ) ) {
			$this->last_error = 'gone away';
			return null;
		}
		if ( preg_match( "/^\s*SHOW TABLES LIKE '([^']+)'/i", $sql, $m ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . stripslashes( $m[1] ) . "'";
		} elseif ( preg_match( '/^\s*SHOW TABLES\s*$/i', $sql ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite%'";
		} elseif ( preg_match( "/^\s*SHOW COLUMNS FROM `?(\w+)`?(?: LIKE '([^']+)')?/i", $sql, $m ) ) {
			$sql = "SELECT name AS Field FROM pragma_table_info('" . $m[1] . "')" . ( isset( $m[2] ) ? " WHERE name = '" . $m[2] . "'" : '' );
		} elseif ( ! $this->named && preg_match( '/^\s*SELECT (?:GET|RELEASE)_LOCK/i', $sql ) ) {
			$sql = "SELECT '1=1'";
		}
		try {
			return $this->pdo->query( $this->put( $sql ) );
		} catch ( PDOException $e ) {
			$this->last_error                 = $e->getMessage();
			$GLOBALS['est_site']['broken'][]  = $e->getMessage() . ' in ' . preg_replace( '/\s+/', ' ', $sql );
			return null;
		}
	}
	public function get_results( $sql, $out = OBJECT ) {
		$st   = $this->run( (string) $sql );
		$rows = $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
		return ARRAY_A === $out ? $rows : array_map( static function ( $r ) { return (object) $r; }, $rows );
	}
	public function get_row( $sql, $out = OBJECT ) { $r = $this->get_results( $sql, $out ); return $r ? $r[0] : null; }
	public function get_col( $sql ) { return array_map( static function ( $r ) { return reset( $r ); }, $this->get_results( $sql, ARRAY_A ) ); }
	public function get_var( $sql ) { $c = $this->get_col( $sql ); return $c ? $c[0] : null; }
	public function query( $sql ) {
		$st = $this->run( (string) $sql );
		return $st ? $st->rowCount() : false;
	}
	private function value( $v ): string { return null === $v ? 'NULL' : ( is_int( $v ) || is_bool( $v ) || is_float( $v ) ? (string) ( is_bool( $v ) ? (int) $v : $v ) : $this->pdo->quote( (string) $v ) ); }
	public function insert( $table, $data, $fmt = null ) {
		$n = $this->query( 'INSERT INTO ' . $table . ' (' . implode( ',', array_keys( $data ) ) . ') VALUES (' . implode( ',', array_map( array( $this, 'value' ), array_values( $data ) ) ) . ')' );
		if ( $n ) {
			$this->insert_id = (int) $this->pdo->lastInsertId();
		}
		return $n;
	}
	private function pairs( array $data, string $glue ): string {
		return implode( $glue, array_map( function ( $k, $v ) { return $k . ' = ' . $this->value( $v ); }, array_keys( $data ), array_values( $data ) ) );
	}
	public function update( $table, $data, $where, $fmt = null, $wfmt = null ) { return $this->query( 'UPDATE ' . $table . ' SET ' . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) ); }
	public function delete( $table, $where, $fmt = null ) { return $this->query( 'DELETE FROM ' . $table . ' WHERE ' . $this->pairs( $where, ' AND ' ) ); }
}

/** WordPress's schema function: makes the table, or adds the columns it has not got. */
function dbDelta( $sql ) {
	global $wpdb;
	if ( ! preg_match( '/CREATE TABLE (\w+) \((.*)\)[^)]*$/s', (string) $sql, $m ) ) {
		return array();
	}
	$cols = array();
	foreach ( preg_split( '/,\s*\n/', $m[2] ) as $line ) {
		$line = trim( preg_replace( '/\s+/', ' ', $line ) );
		if ( '' === $line || preg_match( '/^(?:PRIMARY|UNIQUE|KEY|INDEX|FULLTEXT)\b/i', $line ) || ! preg_match( '/^`?(\w+)`? (\w+)(?:\([^)]*\))?(.*)$/', $line, $c ) ) {
			continue;
		}
		$type = preg_match( '/INT$/i', $c[2] ) ? 'INTEGER' : ( preg_match( '/^(?:DECIMAL|FLOAT|DOUBLE)$/i', $c[2] ) ? 'REAL' : 'TEXT' );
		$cols[ $c[1] ] = false !== stripos( $c[3], 'AUTO_INCREMENT' ) ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : $type . str_ireplace( 'UNSIGNED', '', $c[3] );
	}
	$have = $wpdb->columns( $m[1] );
	if ( ! $have ) {
		$wpdb->query( "CREATE TABLE {$m[1]} ( " . implode( ', ', array_map( static function ( $k, $v ) { return $k . ' ' . $v; }, array_keys( $cols ), $cols ) ) . ' )' );
		return array();
	}
	foreach ( array_diff_key( $cols, array_flip( $have ) ) as $k => $v ) {
		$wpdb->query( "ALTER TABLE {$m[1]} ADD COLUMN {$k} {$v}" );
	}
	return array();
}

/** The site: the platform's classes, the app's own file and everything it loads, and its tables. */
function est_site_boot( array $people ): Est_Site_DB {
	$root = dirname( __DIR__, 3 );
	est_site_people( $people );
	$GLOBALS['wpdb'] = new Est_Site_DB();
	foreach ( array( 'user-roles', 'hierarchy', 'data-permissions', 'capabilities', 'doc-conventions', 'privacy-view', 'plugin-api' ) as $c ) {
		require_once $root . '/zorderz/inc/class-zdz-' . $c . '.php';
	}
	require_once $root . '/zorderz/inc/interface-zdz-app.php';
	require_once $root . '/zorderz-apps/apps/estimate/app.php';
	ZEST_DB::install();
	do_action( 'plugins_loaded' );
	return $GLOBALS['wpdb'];
}

/** One admin-ajax request of the person signed in: { ok, data, status }. $get: the fields in the address. */
function est_site_post( string $action, array $fields = array(), array $get = array() ): Est_Site_Reply {
	$nonce    = array_key_exists( 'nonce', $fields ) ? array() : array( 'nonce' => 'nonce-' . ZEST_NONCE );
	$_POST    = array_filter( array( 'action' => $action ) + $fields + $nonce, static function ( $v ) { return null !== $v; } );
	$_GET     = $get;
	$_REQUEST = $_POST + $_GET;
	$GLOBALS['est_site']['ajax'] = true;
	try {
		do_action( 'admin_init' );
		do_action( ( is_user_logged_in() ? 'wp_ajax_' : 'wp_ajax_nopriv_' ) . $action );
		return new Est_Site_Reply( null, '0', 400 );   // WordPress's own answer where nothing is hooked
	} catch ( Est_Site_Reply $r ) {
		return $r;
	} finally {
		$_POST = $_GET = $_REQUEST = $_FILES = array();
		$GLOBALS['est_site']['ajax'] = false;
	}
}

$GLOBALS['est_site']['pass'] = 0;
$GLOBALS['est_site']['fail'] = 0;
function ok( bool $c, string $m, $seen = null ): void {
	$GLOBALS['est_site'][ $c ? 'pass' : 'fail' ]++;
	echo ( $c ? '  ok   ' : '  FAIL ' ) . $m . ( $c || null === $seen ? '' : '   [' . substr( (string) json_encode( $seen, JSON_UNESCAPED_UNICODE ), 0, 500 ) . ']' ) . "\n";
}
function same( $want, $got, string $m ): void { ok( $want === $got, $m, $got ); }
/** The last line, and the exit code. */
function est_site_done( string $name ): void {
	$broken = array_values( array_unique( $GLOBALS['est_site']['broken'] ?? array() ) );
	ok( ! $broken, 'every statement ran', array_slice( $broken, 0, 3 ) );
	echo "\n{$name}: {$GLOBALS['est_site']['pass']} passed, {$GLOBALS['est_site']['fail']} failed\n";
	exit( $GLOBALS['est_site']['fail'] ? 1 : 0 );
}
