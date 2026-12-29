<?php
/**
 * What the standalone Leads tests run on: WordPress stand-ins that remember, a real SQL database (SQLite, in memory) behind
 * $wpdb, and the Leads app's own tables, made by its own upgrade routine.
 *
 * Only for a script in its own PHP process (it defines functions the unit bootstrap leaves to each test).
 *
 *   require __DIR__ . '/support/leads-groups-harness.php';   // from tests/unit/
 *   leads_harness_load( array( 'class-zl-lead-groups.php', ... ) );   // the classes a script needs, for real
 *
 * People are made with leads_person(), a search with leads_search(), and a handler is called with leads_call(), which
 * returns what it answered. Checks go through ok(); leads_harness_done() prints the total and exits 1 when one failed.
 */

error_reporting( E_ALL & ~E_DEPRECATED );
ini_set( 'display_errors', 'stderr' );

/* ── hooks that work ── */
$GLOBALS['leads_hooks'] = array();
$GLOBALS['leads_did']   = array();
function add_filter( $hook, $fn, $prio = 10, $n = 1 ) { $GLOBALS['leads_hooks'][ $hook ][ $prio ][] = array( $fn, $n ); return true; }
function add_action( $hook, $fn, $prio = 10, $n = 1 ) { return add_filter( $hook, $fn, $prio, $n ); }
function remove_all_filters( $hook ) { unset( $GLOBALS['leads_hooks'][ $hook ] ); return true; }
function has_action( $hook, $fn = false ) { return ! empty( $GLOBALS['leads_hooks'][ $hook ] ); }
function has_filter( $hook, $fn = false ) { return has_action( $hook, $fn ); }
function remove_filter( $hook, $fn, $prio = 10 ) {
	foreach ( $GLOBALS['leads_hooks'][ $hook ][ $prio ] ?? array() as $i => $f ) {
		if ( $f[0] === $fn ) {
			unset( $GLOBALS['leads_hooks'][ $hook ][ $prio ][ $i ] );
			return true;
		}
	}
	return false;
}
function apply_filters( $hook, $value = null, ...$args ) {
	$byprio = $GLOBALS['leads_hooks'][ $hook ] ?? array();
	ksort( $byprio );
	foreach ( $byprio as $fns ) {
		foreach ( $fns as $f ) {
			$value = call_user_func_array( $f[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $f[1] ) ) );
		}
	}
	return $value;
}
function do_action( $hook, ...$args ) {
	$GLOBALS['leads_did'][] = array( $hook, $args );
	$byprio = $GLOBALS['leads_hooks'][ $hook ] ?? array();
	ksort( $byprio );
	foreach ( $byprio as $fns ) {
		foreach ( $fns as $f ) {
			call_user_func_array( $f[0], array_slice( $args, 0, $f[1] ) );
		}
	}
}

/* ── options, transients, meta, people ── */
function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
function add_option( $k, $v, $d = '', $autoload = null ) { if ( array_key_exists( $k, (array) ( $GLOBALS['zdz_test_options'] ?? array() ) ) ) { return false; } return update_option( $k, $v ); }
function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
function get_transient( $k ) { return $GLOBALS['leads_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['leads_transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['leads_transients'][ $k ] ); return true; }
function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ( $single ? '' : array() ); }
function update_user_meta( $uid, $key, $v ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $v; return true; }
function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
function wp_get_current_user() {
	$u = get_userdata( get_current_user_id() ) ?: (object) array( 'ID' => 0, 'roles' => array(), 'display_name' => '', 'user_login' => '' );
	$u->first_name = $u->first_name ?? '';
	$u->last_name  = $u->last_name ?? '';
	return $u;
}
function get_users( $args = array() ) {
	$out = array();
	foreach ( array_keys( (array) ( $GLOBALS['zdz_test_user_roles'] ?? array() ) ) as $uid ) {
		$u = get_userdata( $uid );
		if ( ! empty( $args['role__in'] ) && ! array_intersect( $u->roles, (array) $args['role__in'] ) ) {
			continue;
		}
		if ( isset( $args['meta_key'] ) && 0 !== strcasecmp( (string) get_user_meta( $uid, $args['meta_key'], true ), (string) $args['meta_value'] ) ) {
			continue;   // the database compares text without case, as MySQL's usual collation does
		}
		$u->user_email = 'user' . $uid . '@example.com';
		$out[]         = 'ID' === ( $args['fields'] ?? '' ) ? (int) $uid : $u;
	}
	return isset( $args['number'] ) ? array_slice( $out, 0, (int) $args['number'] ) : $out;
}
function cache_users( $ids ) {}

/* ── small WordPress words ── */
function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return (string) $s; }
function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
function get_locale() { return 'en_US'; }
function wp_date( $f, $ts = null, $tz = null ) { return ( new DateTimeImmutable( '@' . ( $ts ?? time() ) ) )->setTimezone( $tz ?: new DateTimeZone( 'UTC' ) )->format( $f ); }
function get_gmt_from_date( $s ) { return $s; }
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
function wp_generate_password( $n = 12, $special = true, $extra = false ) { return substr( str_repeat( bin2hex( random_bytes( 16 ) ), 4 ), 0, $n ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function wp_parse_url( $u, $part = -1 ) { return parse_url( (string) $u, $part ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function wp_next_scheduled( $h ) { return 1; }
function wp_schedule_event( ...$a ) { return true; }
function wp_cache_delete( ...$a ) { return true; }
function register_activation_hook( ...$a ) {}
function register_deactivation_hook( ...$a ) {}
function get_role( $r ) { return null; }
function wp_doing_cron() { return false; }
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['leads_requests'][] = array( $url, $args );
	return isset( $GLOBALS['leads_http'] ) ? call_user_func( $GLOBALS['leads_http'], $url, $args ) : new WP_Error( 'off', 'no network in a test' );
}
function wp_remote_get( $url, $args = array() ) { return wp_remote_post( $url, $args ); }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }

/* ── a handler's answer ends it, as in WordPress ── */
class Leads_Reply extends Error {
	public $ok;
	public $data;
	public $status;
	public function __construct( $ok, $data, $status = 200 ) {
		parent::__construct( 'reply' );
		$this->ok     = $ok;
		$this->data   = $data;
		$this->status = $status;
	}
}
/** The first answer is the answer: in WordPress nothing runs after it, so a handler's own catch cannot give another. */
function leads_reply( Leads_Reply $r ): void {
	$GLOBALS['leads_first'] = $GLOBALS['leads_first'] ?? $r;
	throw $GLOBALS['leads_first'];
}
function wp_send_json_success( $d = null, $s = 200 ) { leads_reply( new Leads_Reply( true, $d, $s ) ); }
function wp_send_json_error( $d = null, $s = 200 ) { leads_reply( new Leads_Reply( false, $d, $s ) ); }
function wp_die( $m = '', $t = '', $a = array() ) { leads_reply( new Leads_Reply( null, $m, (int) ( $a['response'] ?? 200 ) ) ); }
function check_ajax_referer( $action = -1, $arg = false ) {
	if ( ( $_POST[ (string) $arg ] ?? '' ) !== 'good-' . $action ) {
		leads_reply( new Leads_Reply( false, 'bad nonce', 403 ) );
	}
	return 1;
}

/* ── the rest of the stand-ins (get_userdata, user_can, prepare-free helpers): the unit bootstrap's own ── */
$leads_tmp = sys_get_temp_dir() . '/zdz-leads-' . getmypid();
@mkdir( $leads_tmp . '/wp-admin/includes', 0777, true );
file_put_contents( $leads_tmp . '/wp-admin/includes/upgrade.php', "<?php\n" );
register_shutdown_function( function () use ( $leads_tmp ) {
	@unlink( $leads_tmp . '/wp-admin/includes/upgrade.php' );
	@rmdir( $leads_tmp . '/wp-admin/includes' );
	@rmdir( $leads_tmp . '/wp-admin' );
	@rmdir( $leads_tmp );
} );
define( 'ABSPATH', $leads_tmp . '/' );
foreach ( array( 'ARRAY_A' => 'ARRAY_A', 'OBJECT' => 'OBJECT', 'MINUTE_IN_SECONDS' => 60, 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400, 'WEEK_IN_SECONDS' => 604800 ) as $k => $v ) {
	defined( $k ) || define( $k, $v );
}
$leads_level = error_reporting( error_reporting() & ~E_WARNING );   // the bootstrap defines ABSPATH too
require dirname( __DIR__, 2 ) . '/bootstrap-unit.php';
error_reporting( $leads_level );

/* ── a $wpdb over SQLite: the app's own statements, with the few words the two databases spell differently put right ── */
class Leads_DB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $insert_id  = 0;
	public $last_error = '';
	/** @var string[] every statement as the app wrote it */
	public $log = array();
	/** @var callable|null says true for a statement that is to fail */
	public $fail = null;
	/** @var PDO */
	public $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'UTC_TIMESTAMP', function () { return gmdate( 'Y-m-d H:i:s' ); }, 0 );
		$this->pdo->sqliteCreateFunction( 'TIMESTAMPDIFF_MINUTE', function ( $a, $b ) {
			return null === $a || null === $b ? null : intdiv( strtotime( $b . ' UTC' ) - strtotime( $a . ' UTC' ), 60 );
		}, 2 );
		$this->pdo->query( 'CREATE TABLE wp_options ( option_id INTEGER PRIMARY KEY AUTOINCREMENT, option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )' );
	}
	public function get_charset_collate() { return 'DEFAULT CHARACTER SET utf8mb4'; }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i   = 0;
		$out = preg_replace_callback( '/%(%|d|s|f)/', function ( $m ) use ( &$i, $args ) {
			if ( '%' === $m[1] ) {
				return '%';
			}
			if ( ! array_key_exists( $i, $args ) ) {
				throw new LogicException( 'prepare(): too few arguments' );
			}
			$v = $args[ $i++ ];
			if ( 'd' === $m[1] ) {
				return (string) (int) $v;
			}
			return 'f' === $m[1] ? (string) (float) $v : "'" . str_replace( "'", "''", (string) $v ) . "'";
		}, $sql );
		if ( $i !== count( $args ) ) {
			throw new LogicException( 'prepare(): ' . count( $args ) . ' arguments for ' . $i . ' placeholders in ' . $sql );
		}
		return $out;
	}
	private function sqlite( string $sql ): string {
		$s = trim( $sql );
		if ( preg_match( '/^SHOW TABLES LIKE (\'.*\')$/', $s, $m ) ) {
			return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . str_replace( '\\_', '_', $m[1] );   // as MySQL reads an escaped "_"
		}
		if ( false !== strpos( $s, 'INFORMATION_SCHEMA.COLUMNS' ) && preg_match( "/TABLE_NAME = '([^']+)'.*COLUMN_NAME = '([^']+)'/s", $s, $m ) ) {
			return "SELECT COUNT(*) FROM pragma_table_info('{$m[1]}') WHERE name = '{$m[2]}'";
		}
		if ( preg_match( '/^CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`? \(/', $s ) ) {
			return self::create( $s );
		}
		$s = str_replace( array( 'START TRANSACTION', 'INSERT IGNORE' ), array( 'BEGIN', 'INSERT OR IGNORE' ), $s );
		$s = (string) preg_replace( '/TIMESTAMPDIFF\(\s*MINUTE\s*,/', 'TIMESTAMPDIFF_MINUTE(', $s );
		$s = (string) preg_replace( "/\\bLIKE '(?:[^'\\\\]|'')*\\\\(?:[^']|'')*'/", "$0 ESCAPE '\\'", $s );   // a \_ in MySQL's LIKE is the character itself
		if ( false !== strpos( $s, 'ON DUPLICATE KEY UPDATE' ) ) {
			list( $a, $b ) = explode( 'ON DUPLICATE KEY UPDATE', $s, 2 );
			$s             = $a . 'ON CONFLICT(' . ( false !== strpos( $a, 'zstock_stock' ) ? 'item_id' : ( false !== strpos( $a, 'wp_options' ) ? 'option_name' : 'freshbooks_client_id' ) ) . ') DO UPDATE SET ' . preg_replace( '/VALUES\((\w+)\)/', 'excluded.$1', $b );
		}
		return $s;
	}
	/** One MySQL CREATE TABLE as SQLite reads it: text compares without case, keys left out but the unique ones. */
	public static function create( string $s ): string {
		preg_match( '/^CREATE TABLE (?:IF NOT EXISTS )?`?(\w+)`? \((.*)\)[^)]*$/s', $s, $m );
		$cols = array();
		foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
			$line = trim( str_replace( '`', '', $line ) );
			if ( preg_match( '/^(PRIMARY KEY|KEY)\b/', $line ) ) {
				continue;
			}
			if ( preg_match( '/^UNIQUE KEY \w+ (\(.*\))$/', $line, $u ) ) {
				$cols[] = 'UNIQUE ' . $u[1];
				continue;
			}
			if ( false !== strpos( $line, 'AUTO_INCREMENT' ) ) {
				$cols[] = strtok( $line, ' ' ) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
				continue;
			}
			$line   = (string) preg_replace( '/\bunsigned\b/', '', $line );
			$line   = (string) preg_replace( '/^(\w+) (varchar\(\d+\)|\w*text)\b/', '$1 $2 COLLATE NOCASE', $line );
			$cols[] = $line;
		}
		return 'CREATE TABLE IF NOT EXISTS ' . $m[1] . ' ( ' . implode( ', ', $cols ) . ' )';
	}
	private function run( string $sql ) {
		$this->log[] = trim( (string) preg_replace( '/\s+/', ' ', $sql ) );
		if ( $this->fail && call_user_func( $this->fail, $sql ) ) {
			$this->last_error = 'made to fail';
			return false;
		}
		try {
			$this->last_error = '';
			if ( preg_match( '/^\s*ALTER TABLE `?(\w+)`?\s+(.*)$/s', $sql, $m ) ) {
				foreach ( preg_split( '/,?\s*ADD COLUMN\s+/', ' ' . $m[2], -1, PREG_SPLIT_NO_EMPTY ) as $col ) {
					if ( '' !== trim( $col ) ) {
						$col = (string) preg_replace( array( '/\s+AFTER \w+/', '/\bunsigned\b/' ), '', trim( $col ) );
						$this->pdo->query( 'ALTER TABLE ' . $m[1] . ' ADD COLUMN ' . $col );
					}
				}
				return true;
			}
			return $this->pdo->query( $this->sqlite( $sql ) );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			fwrite( STDERR, 'SQL: ' . $e->getMessage() . "\n     " . end( $this->log ) . "\n" );
			$GLOBALS['leads_sql_errors'] = ( $GLOBALS['leads_sql_errors'] ?? 0 ) + 1;
			return false;
		}
	}
	public function query( $sql ) {
		$st = $this->run( (string) $sql );
		if ( false === $st || true === $st ) {
			return $st;
		}
		$this->insert_id = (int) $this->pdo->lastInsertId();
		return $st->rowCount();
	}
	public function get_results( $sql, $output = 'OBJECT' ) {
		$st   = $this->run( (string) $sql );
		$rows = $st instanceof PDOStatement ? $st->fetchAll( PDO::FETCH_ASSOC ) : array();
		$rows = array_map( function ( $r ) {
			return array_map( function ( $v ) { return null === $v ? null : (string) $v; }, $r );   // wpdb gives text
		}, $rows );
		return 'ARRAY_A' === $output ? $rows : array_map( function ( $r ) { return (object) $r; }, $rows );
	}
	public function get_row( $sql, $output = 'OBJECT' ) { return $this->get_results( $sql, $output )[0] ?? null; }
	public function get_col( $sql ) { return array_map( function ( $r ) { return reset( $r ); }, $this->get_results( $sql, 'ARRAY_A' ) ); }
	public function get_var( $sql ) {
		$r = $this->get_row( $sql, 'ARRAY_A' );
		return $r ? reset( $r ) : null;
	}
	private static function value( $v ) { return null === $v ? 'NULL' : "'" . str_replace( "'", "''", (string) $v ) . "'"; }
	public function insert( $t, $row, $fmt = null ) {
		$n = $this->query( 'INSERT INTO ' . $t . ' (' . implode( ', ', array_keys( $row ) ) . ') VALUES (' . implode( ', ', array_map( array( __CLASS__, 'value' ), $row ) ) . ')' );
		return false === $n ? false : 1;
	}
	private static function pairs( array $row, string $glue ): string {
		$out = array();
		foreach ( $row as $k => $v ) {
			$out[] = $k . ( null === $v && ' AND ' === $glue ? ' IS NULL' : ' = ' . self::value( $v ) );
		}
		return implode( $glue, $out );
	}
	public function update( $t, $row, $where, $f = null, $wf = null ) { return $this->query( 'UPDATE ' . $t . ' SET ' . self::pairs( $row, ', ' ) . ' WHERE ' . self::pairs( $where, ' AND ' ) ); }
	public function delete( $t, $where, $f = null ) { return $this->query( 'DELETE FROM ' . $t . ' WHERE ' . self::pairs( $where, ' AND ' ) ); }
}

/** dbDelta for these tables: makes one that is missing, and adds the columns an older one lacks. */
function dbDelta( $sql ) {
	global $wpdb;
	preg_match( '/^CREATE TABLE (\w+) \(/', trim( $sql ), $m );
	if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $m[1] ) ) ) {
		$wpdb->query( $sql );
		return;
	}
	$have = array_column( $wpdb->pdo->query( 'PRAGMA table_info(' . $m[1] . ')' )->fetchAll( PDO::FETCH_ASSOC ), 'name' );
	preg_match( '/\((.*)\)[^)]*$/s', Leads_DB::create( $sql ), $body );
	foreach ( preg_split( '/, (?=\w+ )/', trim( $body[1] ) ) as $col ) {
		$name = strtok( trim( $col ), ' ' );
		if ( 'UNIQUE' !== $name && ! in_array( $name, $have, true ) ) {
			$wpdb->pdo->query( 'ALTER TABLE ' . $m[1] . ' ADD COLUMN ' . trim( $col ) );
		}
	}
}
$GLOBALS['wpdb'] = new Leads_DB();

/* ── loading, people, searches, calling ── */
const LEADS_APP = __DIR__ . '/../../../zorderz-apps/apps/leads/';
const LEADS_INC = __DIR__ . '/../../../zorderz/inc/';

/** Load the app's entry file (its tables, its settings) and these of its classes, for real. */
function leads_harness_load( array $classes, array $kernel = array( 'class-zdz-request-guard.php', 'class-zdz-service-breaker.php', 'class-zdz-business-profile.php', 'class-zdz-postcode.php' ) ): void {
	foreach ( $kernel as $f ) {
		require_once LEADS_INC . $f;
	}
	require_once LEADS_APP . 'app.php';
	foreach ( array_merge( array( 'class-zl-choices.php', 'class-zl-place.php' ), $classes ) as $f ) {   // every class may ask the first two
		require_once LEADS_APP . 'includes/' . $f;
	}
	zl_maybe_upgrade();
}

/** A person: their name, role, and what is on their account. */
function leads_person( int $id, string $name, string $role = 'zdz_sales', array $meta = array(), array $caps = array( 'zdz_access_app' ) ): int {
	$GLOBALS['zdz_test_user_roles'][ $id ] = array( $role );
	$GLOBALS['zdz_test_user_names'][ $id ] = $name;
	$GLOBALS['zdz_test_user_caps'][ $id ]  = $caps;
	$GLOBALS['zdz_test_user_meta'][ $id ]  = $meta;
	return $id;
}

/** A search and its leads: rows of what differs from an ordinary pending one. Returns [ batch id, lead ids ]. */
function leads_search( array $batch = array(), array $leads = array() ): array {
	global $wpdb;
	static $n = 0;
	$n++;
	$wpdb->insert( 'wp_zl_batches', $batch + array(
		'batch_tag' => 'FULL · Everyone · #' . $n, 'status' => 'complete', 'is_test' => 0, 'assigned_to' => '_ALL_', 'product_filter' => 'widgets',
		'city_zip_filter' => 'springfield', 'lookback_days' => 730, 'created_by' => 1, 'created_at' => '2026-03-02 15:00:00', 'total_leads' => count( $leads ),
	) );
	$bid = $wpdb->insert_id;
	$ids = array();
	foreach ( $leads as $i => $l ) {
		$k = $bid * 100 + $i;
		$wpdb->insert( 'wp_zl_leads', $l + array(
			'batch_id' => $bid, 'freshbooks_client_id' => 'c' . $k, 'first_name' => 'Casey', 'last_name' => 'Morgan ' . $k, 'email' => "c{$k}@example.com",
			'phone' => '555-0100', 'city' => 'Springfield', 'purchase_summary' => '3 widgets', 'purchase_history' => '[]', 'score' => 90 - $i, 'contact_status' => 'pending',
			'created_at' => '2026-03-02 15:05:00',
		) );
		$ids[] = $wpdb->insert_id;
	}
	return array( $bid, $ids );
}

/** Call a handler as this person, with these fields; what it answered. */
function leads_call( $fn, int $uid, array $post = array() ): Leads_Reply {
	$GLOBALS['zdz_test_current_user'] = $uid;
	$GLOBALS['leads_first']           = null;
	$_POST = $post + array( 'nonce' => 'good-zl_nonce' );
	try {
		call_user_func( $fn );
	} catch ( Leads_Reply $r ) {
		$_POST = array();
		return $r;
	}
	$_POST = array();
	return new Leads_Reply( null, '(no answer)' );
}

function leads_row( string $table, int $id ): array { return $GLOBALS['wpdb']->get_row( "SELECT * FROM wp_{$table} WHERE id = {$id}", 'ARRAY_A' ) ?? array(); }
function leads_events( int $lead ): array { return $GLOBALS['wpdb']->get_results( "SELECT * FROM wp_zl_lead_events WHERE lead_id = {$lead} ORDER BY id ASC", 'ARRAY_A' ); }

/* ── checks ── */
$GLOBALS['leads_n']   = 0;
$GLOBALS['leads_bad'] = 0;
function ok( $cond, string $what, $got = null ): void {
	$GLOBALS['leads_n']++;
	if ( ! $cond ) {
		$GLOBALS['leads_bad']++;
		echo 'FAIL ' . $what . ( func_num_args() > 2 ? '  (got ' . json_encode( $got, JSON_UNESCAPED_UNICODE ) . ')' : '' ) . "\n";
	}
}
function same( $want, $got, string $what ): void { ok( $want === $got, $what, $got ); }
function leads_harness_done( string $what ): void {
	$sql = (int) ( $GLOBALS['leads_sql_errors'] ?? 0 );
	echo $GLOBALS['leads_n'] . ' checks, ' . $GLOBALS['leads_bad'] . ' failed' . ( $sql ? ", {$sql} SQL errors" : '' ) . ": {$what}\n";
	exit( $GLOBALS['leads_bad'] || $sql ? 1 : 0 );
}
