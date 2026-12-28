<?php
/**
 * Stand-ins for the tests of booked visits, test visits and the week board.
 *
 *   ZSchBk_DB     a $wpdb whose SQL really runs, on an in-memory SQLite database, so a test reads back what the class
 *                 under test wrote, through the class's own queries. The few MySQL-only words those queries use
 *                 (GET_LOCK, DATE_ADD, UNIX_TIMESTAMP, DESCRIBE, SHOW TABLES and SHOW COLUMNS) are answered here.
 *                 Its make() makes a table from the app's own CREATE TABLE text, or widens one that is there, as an
 *                 update does. dbDelta() is defined nowhere: other tests count on there being none.
 *   ZSchBk_Case   a team, the scheduler's tables, and a Projects app that answers what the Schedule asks.
 *
 * The WordPress functions these classes call beyond the shared bootstrap keep to the suite's globals, and each is
 * defined only when no other test file has defined it.
 *
 * @package Zorderz\Tests
 */

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
defined( 'OBJECT' ) || define( 'OBJECT', 'OBJECT' );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
defined( 'ZDZ_REST_NS' ) || define( 'ZDZ_REST_NS', 'zorderz/v1' );

if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( ...$a ) { return true; }
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( ...$a ) { return true; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $k ) { unset( $GLOBALS['zdz_test_transients'][ $k ] ); return true; }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $s ) { return is_string( $s ) ? trim( $s ) : ''; }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
if ( ! function_exists( 'wp_list_pluck' ) ) {
	function wp_list_pluck( $list, $field ) {
		return array_map( static function ( $r ) use ( $field ) { return is_object( $r ) ? $r->$field : $r[ $field ]; }, (array) $list );
	}
}
if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( (array) $defaults, (array) $args ); }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() { return false; }
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ) > 0; }
}

$zschbk_root = dirname( __DIR__, 3 );
if ( ! function_exists( 'zsch_beacon_decide' ) ) {
	require_once $zschbk_root . '/zorderz-apps/apps/scheduler/app.php';
}
// Not the data permissions: other tests count on that class not being there. Who books for others is said by a filter
// here, and read from the real class in zorderz-apps/apps/scheduler/tests/test-who-books.php, in its own process.
foreach ( array( 'business-profile', 'user-roles', 'for-you', 'privacy-view', 'identity-pack' ) as $zschbk_f ) {
	require_once $zschbk_root . '/zorderz/inc/class-zdz-' . $zschbk_f . '.php';
}
foreach ( array( 'settings', 'tzdata', 'duration', 'identity', 'rrule', 'recurrence', 'series', 'series-write', 'graph', 'mailboxes', 'sync', 'participants', 'availability',
	'appointments', 'suggest', 'intake', 'writeback', 'zana-bridge', 'widget', 'rest', 'visits', 'pv-test', 'booking', 'time-ask', 'privacy-view' ) as $zschbk_f ) {
	require_once $zschbk_root . '/zorderz-apps/apps/scheduler/includes/class-zsch-' . $zschbk_f . '.php';
}
unset( $zschbk_root, $zschbk_f );

if ( ! class_exists( 'ZSchBk_DB' ) ) {
	class ZSchBk_DB {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
		public $usermeta   = 'wp_usermeta';
		public $last_error = '';
		public $insert_id  = 0;
		/** @var string[] every statement run, in order. */
		public $log = array();
		/** @var array<string,string> lock name => who holds it ('me', or anything else for somebody else). */
		public $locks = array();
		/** @var bool false: a database that has no GET_LOCK. */
		public $has_locks = true;
		/** @var bool true: DESCRIBE does not answer. */
		public $describe_fails = false;
		/** @var PDO */
		private $pdo;

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
			$this->pdo->sqliteCreateFunction( 'zsch_add_seconds', static function ( $at, $s ) {
				return null === $at ? null : gmdate( 'Y-m-d H:i:s', strtotime( $at . ' UTC' ) + (int) $s );
			}, 2 );
			$this->pdo->sqliteCreateFunction( 'UNIX_TIMESTAMP', static function ( $t ) {
				return strtotime( $t . ' UTC' );
			}, 1 );
		}

		public function prepare( $sql, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ] ?? '';
				return '%s' === $m[0] ? $this->pdo->quote( (string) $v ) : ( '%d' === $m[0] ? (string) (int) $v : (string) (float) $v );
			}, $sql );
		}
		public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
		public function get_charset_collate() { return ''; }

		/** @return PDOStatement|null null when the statement failed (last_error says why), as $wpdb reports it. */
		private function run( string $sql ) {
			$this->log[]      = $sql;
			$this->last_error = '';
			if ( preg_match( "/^\s*SELECT\s+(GET_LOCK|RELEASE_LOCK|IS_USED_LOCK)\('([^']+)'/i", $sql, $m ) ) {
				return $this->lock( strtoupper( $m[1] ), $m[2] );
			}
			if ( preg_match( '/^\s*DESCRIBE `([^`]+)`/i', $sql, $m ) ) {
				if ( $this->describe_fails ) {
					$this->last_error = 'gone away';
					return null;
				}
				$sql = "SELECT name FROM pragma_table_info('{$m[1]}')";
			} elseif ( preg_match( "/^\s*SHOW TABLES LIKE\s+('[^']*')/i", $sql, $m ) ) {
				$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = {$m[1]}";
			} elseif ( preg_match( "/^\s*SHOW COLUMNS FROM `([^`]+)` LIKE\s+('[^']*')/i", $sql, $m ) ) {
				$sql = "SELECT name FROM pragma_table_info('{$m[1]}') WHERE name = {$m[2]}";
			}
			$sql = (string) preg_replace( '/GREATEST\(/i', 'max(', $sql );
			$sql = (string) preg_replace( '/DATE_ADD\(\s*([a-z_.]+)\s*,\s*INTERVAL\s*(.+?)\s*SECOND\s*\)/i', 'zsch_add_seconds( $1, $2 )', $sql );
			try {
				return $this->pdo->query( $sql );
			} catch ( PDOException $e ) {
				$msg              = $e->getMessage();
				$this->last_error = false !== strpos( $msg, 'UNIQUE constraint' ) ? "Duplicate entry 'x' for key 'y'" : $msg;
				return null;
			}
		}

		private function lock( string $fn, string $name ) {
			if ( ! $this->has_locks ) {
				return $this->pdo->query( 'SELECT NULL' );
			}
			$holder = $this->locks[ $name ] ?? '';
			if ( 'IS_USED_LOCK' === $fn ) {
				return $this->pdo->query( 'me' === $holder ? 'SELECT 1' : 'SELECT 0' );
			}
			if ( 'RELEASE_LOCK' === $fn ) {
				if ( 'me' === $holder ) {
					unset( $this->locks[ $name ] );
				}
				return $this->pdo->query( 'SELECT 1' );
			}
			if ( '' !== $holder && 'me' !== $holder ) {
				return $this->pdo->query( 'SELECT 0' );
			}
			$this->locks[ $name ] = 'me';
			return $this->pdo->query( 'SELECT 1' );
		}

		private static function shaped( array $row, $output ) { return ARRAY_A === $output ? $row : (object) $row; }

		public function get_var( $sql ) {
			$st  = $this->run( (string) $sql );
			$row = $st ? $st->fetch( PDO::FETCH_NUM ) : false;
			return $row ? $row[0] : null;
		}
		public function get_col( $sql, $x = 0 ) {
			$st = $this->run( (string) $sql );
			return $st ? $st->fetchAll( PDO::FETCH_COLUMN, (int) $x ) : array();
		}
		public function get_row( $sql, $output = OBJECT ) {
			$st  = $this->run( (string) $sql );
			$row = $st ? $st->fetch( PDO::FETCH_ASSOC ) : false;
			return $row ? self::shaped( $row, $output ) : null;
		}
		public function get_results( $sql, $output = OBJECT ) {
			$st  = $this->run( (string) $sql );
			$out = array();
			foreach ( $st ? $st->fetchAll( PDO::FETCH_ASSOC ) : array() as $row ) {
				$out[] = self::shaped( $row, $output );
			}
			return $out;
		}
		public function query( $sql ) {
			$st = $this->run( (string) $sql );
			return $st ? $st->rowCount() : false;
		}

		private function lit( $v ): string {
			if ( null === $v ) {
				return 'NULL';
			}
			return ( is_int( $v ) || is_float( $v ) ) ? (string) $v : $this->pdo->quote( is_bool( $v ) ? (string) (int) $v : (string) $v );
		}
		private function pairs( array $data, string $glue ): string {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[] = '`' . $k . '` ' . ( ( null === $v && ' AND ' === $glue ) ? 'IS NULL' : '= ' . $this->lit( $v ) );
			}
			return implode( $glue, $out );
		}
		public function insert( $table, $data, $format = null ) {
			$cols = implode( ', ', array_map( static function ( $c ) { return '`' . $c . '`'; }, array_keys( $data ) ) );
			$st   = $this->run( "INSERT INTO `{$table}` ({$cols}) VALUES (" . implode( ', ', array_map( array( $this, 'lit' ), array_values( $data ) ) ) . ')' );
			if ( ! $st ) {
				return false;
			}
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			$st = $this->run( "UPDATE `{$table}` SET " . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) );
			return $st ? $st->rowCount() : false;
		}
		public function delete( $table, $where, $where_format = null ) {
			$st = $this->run( "DELETE FROM `{$table}` WHERE " . $this->pairs( $where, ' AND ' ) );
			return $st ? $st->rowCount() : false;
		}

		/** The columns a table has now, in order. */
		public function columns( string $table ): array {
			return array_column( $this->pdo->query( "PRAGMA table_info(`{$table}`)" )->fetchAll( PDO::FETCH_ASSOC ), 'name' );
		}

		/** Make the tables a migration file declares, or add the columns and keys that are missing. */
		public function make( string $file ): void {
			preg_match_all( '/CREATE TABLE \{\$p\}(\w+) \((.*?)\n\t\t\) \{\$charset\};/s', (string) file_get_contents( $file ), $all, PREG_SET_ORDER );
			foreach ( $all as $m ) {
				$table   = $this->prefix . $m[1];
				$columns = array();
				$indexes = array();
				foreach ( preg_split( '/,\s*\n/', trim( $m[2] ) ) as $line ) {
					$line = trim( $line );
					if ( 0 === stripos( $line, 'PRIMARY KEY' ) ) {
						continue;
					}
					if ( preg_match( '/^(UNIQUE\s+)?KEY\s+(\w+)\s*\((.*)\)$/i', $line, $k ) ) {
						$indexes[ $k[2] ] = array( '' !== $k[1], preg_replace( '/\(\d+\)/', '', $k[3] ) );
						continue;
					}
					if ( ! preg_match( '/^(\w+)\s+(.*)$/s', $line, $c ) ) {
						continue;
					}
					if ( false !== stripos( $c[2], 'AUTO_INCREMENT' ) ) {
						$columns[ $c[1] ] = 'INTEGER PRIMARY KEY AUTOINCREMENT';
						continue;
					}
					$type             = preg_match( '/int\(/i', $c[2] ) ? 'INTEGER' : 'TEXT';
					$columns[ $c[1] ] = $type . ( preg_match( "/DEFAULT\s+('[^']*'|-?[0-9]+|NULL)/i", $c[2], $d ) ? ' DEFAULT ' . $d[1] : '' );
				}
				$have = $this->columns( $table );
				if ( ! $have ) {
					$defs = array();
					foreach ( $columns as $name => $spec ) {
						$defs[] = "`{$name}` {$spec}";
					}
					$this->pdo->query( "CREATE TABLE `{$table}` (" . implode( ', ', $defs ) . ')' );
				}
				foreach ( $have ? $columns : array() as $name => $spec ) {
					if ( ! in_array( $name, $have, true ) ) {
						$this->pdo->query( "ALTER TABLE `{$table}` ADD COLUMN `{$name}` {$spec}" );
					}
				}
				foreach ( $indexes as $name => $ix ) {
					$this->pdo->query( 'CREATE ' . ( $ix[0] ? 'UNIQUE ' : '' ) . "INDEX IF NOT EXISTS `{$table}__{$name}` ON `{$table}` ({$ix[1]})" );
				}
			}
		}
	}
}

if ( ! class_exists( 'ZSchBk_Case' ) ) {
	/**
	 * A business in Springfield with its scheduler tables, on New York time:
	 *
	 *   1 Alex     an administrator                         books for anyone
	 *   2 Jordan   sales                                    books for anyone, without being an administrator
	 *   3 Sam      a crew member                            books for himself
	 *   4 Riley    a crew member
	 *   5          the shared device                        books nobody, and is nobody to book
	 *   6 Casey    no access to the Schedule
	 *   7          an account in Privacy View, with the owner's role
	 *   8 Blake    the administrator that account may message
	 *
	 * Projects are strings, as they are on a site: PROJECT (an install), QUOTE (a visit before the sale) and
	 * TEST (the account's own test Project). "Now" is the real clock, so days are counted from today.
	 */
	abstract class ZSchBk_Case extends PHPUnit\Framework\TestCase {

		const ALEX   = 1;
		const JORDAN = 2;
		const SAM    = 3;
		const RILEY  = 4;
		const DEVICE = 5;
		const CASEY  = 6;
		const PV     = 7;
		const BLAKE  = 8;

		const PROJECT = '01J8ZQ4T7M0000000000000001';
		const QUOTE   = '01J8ZQ4T7M0000000000000002';
		const TEST    = '01J8ZQ4T7M0000000000000003';
		const ZONE    = 'America/New_York';

		const GLOBALS_USED = array( 'wpdb', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_user_caps', 'zdz_test_user_meta',
			'zdz_test_users', 'zdz_test_current_user', 'zdz_test_filters', 'zdz_test_transients' );

		/** @var ZSchBk_DB */
		protected $db;
		/** @var array<string,array> what the Projects app says about each Project. */
		protected $projects = array();
		/** @var array<string,int> "<project>|<kind>" => the appointment it is linked to. */
		protected $linked = array();
		private $kept = array();

		protected function setUp(): void {
			foreach ( self::GLOBALS_USED as $g ) {
				$this->kept[ $g ] = array_key_exists( $g, $GLOBALS ) ? $GLOBALS[ $g ] : null;
			}
			$this->db        = new ZSchBk_DB();
			$GLOBALS['wpdb'] = $this->db;
			foreach ( array( '1.0.0', '1.6.0', '1.9.0', '1.10.0', '1.11.0', '1.13.0' ) as $v ) {
				$this->db->make( ZSCH_PLUGIN_DIR . 'db/migrate-' . $v . '.php' );
			}
			$GLOBALS['zdz_test_options'] = array(
				'zsch_graph_config'         => array( 'default_tz' => self::ZONE ),
				'zsch_pv_test_col'          => 1,
				'zdz_privacy_view_dm_to'    => self::BLAKE,
			);
			$GLOBALS['zdz_test_user_roles'] = array(
				self::ALEX => array( 'administrator' ), self::JORDAN => array( 'zdz_sales' ), self::SAM => array( 'zdz_tech' ), self::RILEY => array( 'zdz_tech' ),
				self::DEVICE => array( 'zdz_general' ), self::CASEY => array( 'subscriber' ), self::PV => array( 'zdz_owner' ), self::BLAKE => array( 'administrator' ),
			);
			$GLOBALS['zdz_test_user_names'] = array(
				self::ALEX => 'Alex Example', self::JORDAN => 'Jordan Example', self::SAM => 'Sam Example', self::RILEY => 'Riley Example',
				self::DEVICE => 'Shop tablet', self::CASEY => 'Casey Example', self::PV => 'Robin Example', self::BLAKE => 'Blake Example',
			);
			$GLOBALS['zdz_test_user_caps'] = array();
			foreach ( array( self::JORDAN, self::SAM, self::RILEY, self::DEVICE ) as $uid ) {
				$GLOBALS['zdz_test_user_caps'][ $uid ] = array( 'zdz_access_app' );
			}
			$GLOBALS['zdz_test_user_caps'][ self::PV ] = array( 'manage_options', 'zdz_access_app' );
			$GLOBALS['zdz_test_user_meta']             = array( self::PV => array( 'zdz_privacy_view' => '1' ) );
			$GLOBALS['zdz_test_users']                 = array();
			foreach ( $GLOBALS['zdz_test_user_names'] as $id => $name ) {
				$GLOBALS['zdz_test_users'][] = (object) array( 'ID' => $id, 'display_name' => $name, 'user_login' => 'user' . $id, 'roles' => $GLOBALS['zdz_test_user_roles'][ $id ] );
			}
			$GLOBALS['zdz_test_current_user'] = self::ALEX;
			$GLOBALS['zdz_test_transients']   = array();
			$this->projects                   = array(
				self::PROJECT => array( 'kind' => 'install', 'address' => '12 Sample Street, Springfield, NY 10001', 'code' => 'P-1001', 'owner' => self::SAM ),
				self::QUOTE   => array( 'kind' => 'visit', 'address' => '34 Sample Street, Northtown', 'code' => 'P-1002', 'owner' => 0 ),
				self::TEST    => array( 'kind' => 'install', 'address' => '56 Sample Street, Sampletown', 'code' => 'P-1003', 'owner' => 0, 'pv' => self::PV ),
			);
			$this->linked                 = array();
			$GLOBALS['zdz_test_filters']  = array(
				'zdz_compose_context'             => array( $this, 'compose' ),
				'zsch_booked_for_origin'          => array( $this, 'booked_for' ),
				'zsch_board_appointment_projects' => array( $this, 'links' ),
				'zsch_is_booker'                  => static function ( $ok, $uid ) { return $ok || self::JORDAN === $uid; },
			);
			$this->flush();
		}

		protected function tearDown(): void {
			foreach ( $this->kept as $g => $v ) {
				if ( null === $v ) {
					unset( $GLOBALS[ $g ] );
				} else {
					$GLOBALS[ $g ] = $v;
				}
			}
			$_POST = array();
			$this->flush();
		}

		/** Forget what the classes kept for the last request. */
		protected function flush(): void {
			ZSCH_Visits::flush();
			ZSCH_Privacy_View::flush();
			ZDZ_Business_Profile::flush();
			ZDZ_Privacy_View::flush();
			if ( class_exists( 'ZDZ_Party', false ) ) {
				// Another test file loaded the real roster: give it this team, so it does not look for WP_User objects.
				$base = array();
				foreach ( (array) ( $GLOBALS['zdz_test_user_names'] ?? array() ) as $id => $name ) {
					if ( self::DEVICE !== $id ) {
						$base[] = array( 'id' => $id, 'name' => $name, 'initials' => '', 'role' => '', '_email' => 'user' . $id . '@example.com' );
					}
				}
				$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' );
				$memo->setAccessible( true );
				$memo->setValue( null, isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof ZSchBk_DB ? array( 'base' => $base ) : array() );
			}
			if ( class_exists( 'ZDZ_Person_Color', false ) ) {
				ZDZ_Person_Color::flush();
			}
		}

		/* ── the Projects app, answering ───────────────────────────── */

		/** zdz_compose_context, as the Projects app answers it: silence for a Project it does not know. */
		public function compose( $bundle, $context ) {
			$p = $this->projects[ $context['ref_id'] ?? '' ] ?? null;
			if ( 'project' !== ( $context['ns'] ?? '' ) || null === $p || in_array( (int) $context['actor'], $p['closed_to'] ?? array(), true ) ) {
				return $bundle;
			}
			$have = $this->linked[ $context['ref_id'] . '|' . $p['kind'] ] ?? 0;
			if ( $have > 0 ) {
				return array( 'origin' => array( 'ns' => 'project', 'ref_id' => $context['ref_id'] ), 'refused' => 'already_booked', 'appt_id' => $have, 'error' => 'That job is on the calendar already.' );
			}
			$out = array(
				'origin'  => array( 'ns' => 'project', 'ref_id' => $context['ref_id'] ),
				'prefill' => array( 'title' => 'Casey Example', 'location' => $p['address'], 'owner_id' => $p['owner'], 'duration_min' => $p['minutes'] ?? 120, 'kind' => $p['kind'] ) + ( $p['prefill'] ?? array() ),
				'suggest' => array( 'user_id' => $p['installer'] ?? 0 ),
				'facts'   => array_merge( array( array( 'label' => 'code', 'value' => $p['code'] ) ), $p['facts'] ?? array() ),
			);
			if ( isset( $p['pv'] ) ) {
				$out['pv_test'] = $p['pv'];
			}
			return $out;
		}

		public function booked_for( $id, $ns = '', $ref = '', $viewer = 0, $kind = '' ) {
			return $this->linked[ $ref . '|' . $kind ] ?? $id;
		}

		public function links( $map, $ids = array(), $viewer = 0 ) {
			foreach ( $this->linked as $key => $appt ) {
				list( $pid, $kind ) = explode( '|', $key );
				if ( in_array( $appt, $ids, true ) ) {
					$place        = ZSCH_Booking::place_from_address( $this->projects[ $pid ]['address'] );
					$map[ $appt ] = array( 'project_id' => $pid, 'code' => $this->projects[ $pid ]['code'], 'street' => $place['street'], 'city' => $place['city'], 'kind' => $kind );
				}
			}
			return $map;
		}

		/* ── shorthand ─────────────────────────────────────────────── */

		/** The nth weekday (Monday to Friday) after today, as Y-m-d on the business's clock. */
		protected static function workday( int $n = 1 ): string {
			$d = new DateTime( 'today', new DateTimeZone( self::ZONE ) );
			while ( $n > 0 ) {
				$d->modify( '+1 day' );
				if ( (int) $d->format( 'N' ) <= 5 ) {
					$n--;
				}
			}
			return $d->format( 'Y-m-d' );
		}

		/** The same day, for a stand-in declared outside a test. */
		public static function soon(): string {
			return self::workday();
		}

		protected static function utc( string $local ): string {
			return ( new DateTime( $local, new DateTimeZone( self::ZONE ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}

		/** Open a sheet for a Project as this person, and give its answer. */
		protected function sheet( int $uid, string $project = self::PROJECT ): array {
			$GLOBALS['zdz_test_current_user'] = $uid;
			return ZSCH_Booking::options( $uid, 'project', $project );
		}

		/** Open a sheet and press Book. */
		protected function book( int $uid, array $in = array(), string $project = self::PROJECT ): array {
			$o = $this->sheet( $uid, $project );
			$this->assertNotSame( '', (string) ( $o['token'] ?? '' ), (string) ( $o['error'] ?? '' ) );
			return ZSCH_Booking::book( $uid, $in + array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '14:00', 'end' => '16:00', 'crew' => array( $uid ), 'client_request_id' => 'key-' . bin2hex( random_bytes( 6 ) ) ) );
		}

		/** An appointment written straight to the table; start and end are local times. */
		protected function row( array $over ): int {
			$at  = self::workday();
			$row = $over + array(
				'owner_user_id' => self::SAM, 'calendar_scope' => 'shared', 'title' => 'Team meeting', 'body' => '', 'location' => '', 'start' => $at . ' 09:00:00', 'end' => $at . ' 10:00:00',
				'time_zone' => self::ZONE, 'uid' => bin2hex( random_bytes( 6 ) ) . '@app.example.com', 'created_by' => $over['owner_user_id'] ?? self::SAM, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00',
			);
			$row['start_utc'] = self::utc( $row['start'] );
			$row['end_utc']   = self::utc( $row['end'] );
			unset( $row['start'], $row['end'] );
			$this->db->insert( 'wp_zsch_appointments', $row );
			return $this->db->insert_id;
		}

		protected function put_on( int $appt, int $uid ): void {
			$this->db->insert( 'wp_zsch_participants', array( 'appointment_id' => $appt, 'user_id' => $uid, 'added_by' => 1, 'added_at' => '2026-01-01 00:00:00', 'removed_at' => null ) );
		}

		/** A test visit of the account's, made the only way one can be. */
		protected function test_visit( int $actor = self::PV, array $over = array() ): int {
			$res = ZSCH_PV_Test::create( $actor, $over + array(
				'title' => 'Install · 56 Sample Street, Sampletown', 'location' => '56 Sample Street, Sampletown', 'body' => 'Bring the ladder',
				'start_local' => self::workday() . ' 10:00:00', 'end_local' => self::workday() . ' 12:00:00', 'time_zone' => self::ZONE, 'calendar_scope' => 'shared', 'owner_id' => self::PV,
			), self::PV, array(), array( 'visit_kind' => 'install' ) );
			$this->assertTrue( ! empty( $res['success'] ), (string) ( $res['error'] ?? '' ) );
			return (int) $res['id'];
		}

		protected function raw( int $id ): array {
			return (array) ZSCH_Appointments::get_raw( $id );
		}

		/** The window of one local day, in UTC. */
		protected static function day( string $ymd ): array {
			return array( self::utc( $ymd . ' 00:00:00' ), self::utc( $ymd . ' 23:59:59' ) );
		}
	}
}
