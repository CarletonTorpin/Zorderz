<?php
/**
 * Stand-ins for the tests of Doorhangers' streets, gates and routes.
 *
 *   ZDhW_DB     a $wpdb whose SQL really runs, on an in-memory SQLite database, with Doorhangers' tables made from the
 *               app's own CREATE TABLE text, so a column the code writes and the tables lack fails a test.
 *   ZDhW_Map    a made-up regional map service: three streets of a small grid, answered in the provider's own field names
 *               through the platform's outbound call. It keeps every question it was asked.
 *   ZDhW_Case   a team, the tables and the map, put up before each test and taken down after it.
 *
 * And the few WordPress functions these classes call that the shared bootstrap does not define, each only when no other
 * test file has defined it, each keeping to the suite's globals.
 *
 * @package Zorderz\Tests
 */

defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
defined( 'OBJECT' ) || define( 'OBJECT', 'OBJECT' );
defined( 'MINUTE_IN_SECONDS' ) || define( 'MINUTE_IN_SECONDS', 60 );
defined( 'HOUR_IN_SECONDS' ) || define( 'HOUR_IN_SECONDS', 3600 );
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
defined( 'WEEK_IN_SECONDS' ) || define( 'WEEK_IN_SECONDS', 604800 );

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key, $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( strip_tags( $s ) ) : ''; }
}
if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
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
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return substr( str_repeat( md5( (string) mt_rand() ), 3 ), 0, (int) $len ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'date_i18n' ) ) {
	function date_i18n( $format, $ts = false, $gmt = false ) { return gmdate( (string) $format, false === $ts ? time() : (int) $ts ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}
if ( ! function_exists( 'wp_script_is' ) ) {
	function wp_script_is( $handle, $list = 'enqueued' ) { return in_array( $handle, (array) ( $GLOBALS['zdz_test_scripts'] ?? array() ), true ); }
}
if ( ! function_exists( 'wp_add_inline_script' ) ) {
	function wp_add_inline_script( $handle, $data, $position = 'after' ) { $GLOBALS['zdz_test_inline'][] = array( $handle, $data, $position ); return true; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}

$zdhw_root = dirname( __DIR__, 3 );
require_once $zdhw_root . '/zorderz/inc/class-zdz-user-roles.php';
require_once $zdhw_root . '/zorderz/inc/class-zdz-privacy-view.php';
require_once $zdhw_root . '/zorderz/inc/class-zdz-capabilities.php';
require_once $zdhw_root . '/zorderz/inc/class-zdz-outbound.php';
require_once $zdhw_root . '/zorderz/inc/class-zdz-identity-pack.php';
require_once $zdhw_root . '/zorderz-apps/apps/doorhangers/app.php';
unset( $zdhw_root );

if ( ! class_exists( 'ZDhW_DB' ) ) {
	class ZDhW_DB {
		public $prefix     = 'wp_';
		public $options    = 'wp_options';
		public $usermeta   = 'wp_usermeta';
		public $last_error = '';
		public $insert_id  = 0;
		/** @var string[] every statement run, in order */
		public $log = array();
		/** @var PDO */
		private $pdo;

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:' );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );   // $wpdb's values are text
			$dir = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/doorhangers/includes/class-zdh-';
			foreach ( array( 'db', 'nosolicit', 'gates' ) as $f ) {
				$this->make_tables( (string) file_get_contents( $dir . $f . '.php' ) );
			}
		}

		/** The app's own CREATE TABLE statements, as tables. */
		private function make_tables( string $php ): void {
			$names = array( '$drops' => 'wp_zdh_drops', '$addr' => 'wp_zdh_addresses', '$streets' => 'wp_zdh_streets' );
			preg_match_all( '/"CREATE TABLE (\$\w+) \((.*?)\n\t\t\) /s', $php, $all, PREG_SET_ORDER );
			foreach ( $all as $m ) {
				$table = $names[ $m[1] ] ?? ( false !== strpos( $php, 'class ZDH_Gates' ) ? 'wp_zdh_gate_reports' : 'wp_zdh_nosolicit' );
				$cols  = array();
				foreach ( explode( "\n", $m[2] ) as $line ) {
					if ( ! preg_match( '/^\s*([a-z_]+) (\w+)(.*?),?\s*$/', $line, $c ) || 'PRIMARY' === $c[1] ) {
						continue;
					}
					$auto   = false !== strpos( $c[3], 'AUTO_INCREMENT' );
					$type   = preg_match( '/int/i', $c[2] ) ? 'INTEGER' : ( 'decimal' === $c[2] ? 'REAL' : 'TEXT' );
					$def    = preg_match( "/DEFAULT ('[^']*'|-?[0-9.]+)/", $c[3], $d ) ? ' DEFAULT ' . $d[1] : '';
					$cols[] = $c[1] . ' ' . ( $auto ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : $type . $def );
				}
				$this->pdo->query( "CREATE TABLE $table (" . implode( ', ', $cols ) . ')' );
			}
		}

		public function prepare( $sql, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = $args[0];
			}
			$i = 0;
			return preg_replace_callback( '/%[dsf]/', function ( $m ) use ( &$i, $args ) {
				$v = $args[ $i++ ] ?? '';
				if ( '%s' === $m[0] ) {
					return $this->pdo->quote( (string) $v );
				}
				return '%d' === $m[0] ? (string) (int) $v : (string) (float) $v;
			}, $sql );
		}
		public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
		public function get_charset_collate() { return ''; }

		private function run( string $sql ) {
			$this->log[]      = $sql;
			$this->last_error = '';
			return $this->pdo->query( $sql );   // a statement that cannot run fails the test
		}
		public function get_var( $sql ) {
			$row = $this->run( (string) $sql )->fetch( PDO::FETCH_NUM );
			return $row ? $row[0] : null;
		}
		public function get_col( $sql ) { return $this->run( (string) $sql )->fetchAll( PDO::FETCH_COLUMN, 0 ); }
		public function get_row( $sql, $output = OBJECT ) {
			$row = $this->run( (string) $sql )->fetch( PDO::FETCH_ASSOC );
			return $row ? ( ARRAY_A === $output ? $row : (object) $row ) : null;
		}
		public function get_results( $sql, $output = OBJECT ) {
			return array_map( function ( $row ) use ( $output ) { return ARRAY_A === $output ? $row : (object) $row; }, $this->run( (string) $sql )->fetchAll( PDO::FETCH_ASSOC ) );
		}
		public function query( $sql ) { return $this->run( (string) $sql )->rowCount(); }

		private function lit( $v ): string {
			if ( null === $v ) {
				return 'NULL';
			}
			return is_int( $v ) || is_float( $v ) ? (string) $v : ( is_bool( $v ) ? (string) (int) $v : $this->pdo->quote( (string) $v ) );
		}
		private function pairs( array $data, string $glue ): string {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[] = $k . ( ( null === $v && ' AND ' === $glue ) ? ' IS NULL' : ' = ' . $this->lit( $v ) );
			}
			return implode( $glue, $out );
		}
		public function insert( $table, $data, $format = null ) {
			$this->run( "INSERT INTO $table (" . implode( ', ', array_keys( $data ) ) . ') VALUES (' . implode( ', ', array_map( array( $this, 'lit' ), array_values( $data ) ) ) . ')' );
			$this->insert_id = (int) $this->pdo->lastInsertId();
			return 1;
		}
		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			return $this->run( "UPDATE $table SET " . $this->pairs( $data, ', ' ) . ' WHERE ' . $this->pairs( $where, ' AND ' ) )->rowCount();
		}
		public function delete( $table, $where, $where_format = null ) {
			return $this->run( "DELETE FROM $table WHERE " . $this->pairs( $where, ' AND ' ) )->rowCount();
		}
	}
}

if ( ! class_exists( 'ZDhW_Map' ) ) {
	/**
	 * A made-up town near latitude 40, longitude -100, postal codes 00001 and 00002:
	 *
	 *   Oak St      two blocks north (segments 501, 502), a local street, six houses
	 *   Maple Ave   one block east (503), a collector busy by its road class, three houses
	 *   Elm Ct      one block (504), a private street, two houses
	 *   Main Rd     one block (505), a major road, no houses
	 *
	 * Its field names are its own (HOUSE_NO, SEG_KIND ...), so a class that forgot to translate one finds nothing.
	 */
	class ZDhW_Map {
		/** @var array[] every question asked: [ layer, parameters ] */
		public $asked = array();
		/** @var string[] layers that are down now ('addresses', 'roads', 'counts') */
		public $down = array();
		/** @var array[] roads and houses as the provider's own features */
		public $roads  = array();
		public $houses = array();
		/** @var array|null the grouped count's rows, when a test wants its own */
		public $counts = null;

		const SOURCE = array(
			'label'        => 'Example Region',
			'base'         => 'https://gis.example.com/arcgis/rest/services/',
			'layers'       => array( 'addresses' => 'Addr_Points', 'roads' => 'Road_Lines', 'zips' => 'Postal' ),
			'fields'       => array(
				'addresses' => array( 'number' => 'HOUSE_NO', 'name' => 'ST_NAME', 'suffix' => 'ST_TYPE', 'zip' => 'POSTCODE', 'community' => 'TOWN', 'segment' => 'ROAD_ID' ),
				'roads'     => array( 'segment' => 'ROAD_ID', 'name' => 'ST_NAME', 'suffix' => 'ST_TYPE', 'from_node' => 'A_NODE', 'to_node' => 'B_NODE', 'road_class' => 'CLASS',
					'segment_class' => 'SEG_KIND', 'subdivision' => 'PLAT', 'left_jurisdiction' => 'L_TOWN', 'right_jurisdiction' => 'R_TOWN', 'speed' => 'LIMIT_MPH', 'length' => 'LEN_FT' ),
			),
			'road_kinds'   => array( 'M1' => 'major', 'C1' => 'collector', 'N1' => 'local', 'P1' => 'private' ),
			'busy_classes' => array( 'A' ),
		);

		public function __construct() {
			$this->roads = array(
				self::road( 501, 'OAK', 'ST', 1, 2, array( array( -100.0001, 39.9999 ), array( -100.0001, 40.0010 ) ), array( 'SEG_KIND' => 'N1', 'CLASS' => 'L', 'PLAT' => 9101, 'L_TOWN' => 'SP', 'R_TOWN' => 'SP', 'LIMIT_MPH' => 25, 'LEN_FT' => 400.4 ) ),
				self::road( 502, 'OAK', 'ST', 2, 3, array( array( -100.0001, 40.0010 ), array( -100.0001, 40.0021 ) ), array( 'SEG_KIND' => 'N1', 'CLASS' => 'L' ) ),
				self::road( 503, 'MAPLE', 'AVE', 3, 4, array( array( -100.0001, 40.0021 ), array( -99.9985, 40.0021 ) ), array( 'SEG_KIND' => 'C1', 'CLASS' => 'A', 'L_TOWN' => 'SP', 'R_TOWN' => 'nt', 'LIMIT_MPH' => 30, 'LEN_FT' => 450 ) ),
				self::road( 504, 'ELM', 'CT', 4, 5, array( array( -99.9985, 40.0021 ), array( -99.9985, 40.0030 ) ), array( 'SEG_KIND' => 'P1', 'CLASS' => '<b>', 'PLAT' => -3, 'L_TOWN' => '<i>x', 'LIMIT_MPH' => 'x', 'LEN_FT' => 'long' ) ),
				self::road( 505, 'MAIN', 'RD', 4, 6, array( array( -99.9985, 40.0021 ), array( -99.9985, 40.0005 ) ), array( 'SEG_KIND' => 'M1', 'CLASS' => 'B', 'LIMIT_MPH' => 45 ) ),
			);
			foreach ( array( 100, 102, 104 ) as $i => $n ) {
				$this->houses[] = self::house( $n, 'OAK', 'ST', 501, 40.0002 + $i * 0.0003, -100.0 );
				$this->houses[] = self::house( $n + 100, 'OAK', 'ST', 502, 40.0012 + $i * 0.0003, -100.0 );
				$this->houses[] = self::house( $n + 200, 'MAPLE', 'AVE', 503, 40.0020, -99.9999 + $i * 0.0004 );
			}
			$this->houses[] = self::house( 11, 'ELM', 'CT', 504, 40.0024, -99.9984 );
			$this->houses[] = self::house( 13, 'ELM', 'CT', 504, 40.0027, -99.9984 );
		}

		public static function road( $id, $name, $type, $a, $b, array $path, array $more = array() ): array {
			return array( 'attributes' => $more + array( 'ROAD_ID' => $id, 'ST_NAME' => $name, 'ST_TYPE' => $type, 'A_NODE' => $a, 'B_NODE' => $b ), 'geometry' => array( 'paths' => array( $path ) ) );
		}
		public static function house( $n, $name, $type, $road, $lat, $lng, $zip = '00001', $town = 'SAMPLETOWN' ): array {
			return array( 'attributes' => array( 'HOUSE_NO' => $n, 'ST_NAME' => $name, 'ST_TYPE' => $type, 'POSTCODE' => $zip, 'TOWN' => $town, 'ROAD_ID' => $road ), 'geometry' => array( 'x' => $lng, 'y' => $lat ) );
		}

		/** The outbound call: which layer, and the answer in the provider's own shape. */
		public function answer( $url, array $args ): array {
			$b     = (array) ( $args['body'] ?? array() );
			$layer = false !== strpos( $url, '/Addr_Points/' ) ? ( isset( $b['outStatistics'] ) ? 'counts' : 'addresses' ) : ( false !== strpos( $url, '/Road_Lines/' ) ? 'roads' : 'other' );
			$this->asked[] = array( $layer, $b );
			if ( in_array( $layer, $this->down, true ) ) {
				return array( 'response' => array( 'code' => 'counts' === $layer ? 200 : 500 ), 'body' => 'counts' === $layer ? '{"error":{"code":400,"message":"Unable to complete operation."}}' : '' );
			}
			if ( 'counts' === $layer ) {
				$rows = $this->counts;
				if ( null === $rows ) {
					$by = array();
					foreach ( $this->houses as $h ) {
						$by[ $h['attributes']['ROAD_ID'] ] = ( $by[ $h['attributes']['ROAD_ID'] ] ?? 0 ) + 1;
					}
					$rows = array();
					foreach ( $by as $id => $n ) {
						$rows[] = array( 'attributes' => array( 'ROAD_ID' => $id, 'N' => $n ) );   // a provider may shout its names
					}
				}
				return array( 'response' => array( 'code' => 200 ), 'body' => (string) json_encode( array( 'features' => $rows ) ) );
			}
			$where = (string) ( $b['where'] ?? '' );
			$list  = 'addresses' === $layer ? $this->houses : ( 'roads' === $layer ? $this->roads : array() );
			$list  = array_values( array_filter( $list, function ( $f ) use ( $where ) {
				if ( preg_match( "/POSTCODE = '(\d+)'/", $where, $m ) && $f['attributes']['POSTCODE'] !== $m[1] ) {
					return false;
				}
				return ! preg_match( '/ST_NAME/', $where ) || (bool) preg_match( "/'%?" . $f['attributes']['ST_NAME'] . "%?'/", $where );
			} ) );
			return array( 'response' => array( 'code' => 200 ), 'body' => (string) json_encode( array( 'features' => $list ) ) );
		}

		/** The questions asked of one layer. */
		public function questions( string $layer ): array {
			return array_values( array_map( function ( $q ) { return $q[1]; }, array_filter( $this->asked, function ( $q ) use ( $layer ) { return $q[0] === $layer; } ) ) );
		}
	}
}

if ( ! class_exists( 'ZDhW_Case' ) ) {
	/**
	 *   1 Alex    an administrator
	 *   2 Jordan  holds Doorhangers
	 *   3 Sam     holds Doorhangers
	 *   4 Riley   does not hold it, may ask the staff verbs
	 *   5         the shared device
	 *   6 Casey   an account with no rung at all (an outside account)
	 */
	abstract class ZDhW_Case extends PHPUnit\Framework\TestCase {

		const ALEX   = 1;
		const JORDAN = 2;
		const SAM    = 3;
		const RILEY  = 4;
		const DEVICE = 5;
		const CASEY  = 6;

		/** @var ZDhW_DB */
		protected $db;
		/** @var ZDhW_Map */
		protected $map;
		/** @var array[] verbs of other apps: verb => [ 'answer' => mixed, 'asked' => arguments[] ] */
		protected $verbs = array();
		private $kept    = array();

		const USED = array( 'wpdb', 'zdz_test_options', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_user_caps', 'zdz_test_user_meta', 'zdz_test_current_user', 'zdz_test_filters', 'zdz_test_transients', 'zdz_test_users', 'zdz_test_scripts', 'zdz_test_inline' );

		protected function setUp(): void {
			foreach ( self::USED as $g ) {
				$this->kept[ $g ] = array_key_exists( $g, $GLOBALS ) ? $GLOBALS[ $g ] : null;
			}
			$this->db    = new ZDhW_DB();
			$this->map   = new ZDhW_Map();
			$this->verbs = array();

			$GLOBALS['wpdb']                = $this->db;
			$GLOBALS['zdz_test_options']    = array(
				ZDH_Geo::SOURCE_OPTION => ZDhW_Map::SOURCE,
				'zdh_settings'         => array( 'osm_fallback' => 0 ),
			);
			$GLOBALS['zdz_test_transients'] = array();
			$GLOBALS['zdz_test_user_roles'] = array(
				self::ALEX   => array( 'administrator' ),
				self::JORDAN => array( 'zdz_operator' ),
				self::SAM    => array( 'zdz_operator' ),
				self::RILEY  => array( 'zdz_mfg' ),
				self::DEVICE => array( ZDZ_User_Roles::SHARED_DEVICE_ROLE ),
				self::CASEY  => array( 'subscriber' ),
			);
			$GLOBALS['zdz_test_user_names'] = array( self::ALEX => 'Alex Example', self::JORDAN => 'Jordan Example', self::SAM => 'Sam Example', self::RILEY => 'Riley Example', self::DEVICE => 'Shop tablet', self::CASEY => 'Casey Example' );
			$GLOBALS['zdz_test_user_caps']  = array();
			// who holds which app, said for the platform's own check too (it is only there when the whole suite runs)
			$GLOBALS['zdz_test_user_meta']  = array(
				self::JORDAN => array( 'zdz_allowed_apps' => array( 'doorhangers' ) ),
				self::SAM    => array( 'zdz_allowed_apps' => array( 'doorhangers' ) ),
				self::RILEY  => array( 'zdz_allowed_apps' => array( 'prep' ) ),
				self::CASEY  => array( 'zdz_allowed_apps' => array( 'prep' ) ),
			);
			$GLOBALS['zdz_test_filters']    = array(
				'zdz_register_capabilities' => function ( $caps ) {
					$caps = ZDH_Bridge::register( (array) $caps );
					foreach ( array_keys( $this->verbs ) as $verb ) {
						$caps[ $verb ] = array( 'verb' => $verb, 'provider' => 'example', 'app' => 'example', 'tier' => 'viewer', 'needs_app' => false, 'side_effect' => false, 'summary' => 'a stand-in',
							'callback' => function ( $args ) use ( $verb ) {
								$this->verbs[ $verb ]['asked'][] = $args;
								return $this->verbs[ $verb ]['answer'];
							} );
					}
					return $caps;
				},
			);
			ZDZ_Outbound::$resolve   = function () { return array( '198.51.100.30' ); };
			ZDZ_Outbound::$transport = function ( $how, $method, $url, $args ) { return $this->map->answer( (string) $url, (array) $args ); };
			ZDZ_Capabilities::flush();
			self::forget_signs();
			$this->act_as( self::JORDAN );
		}

		protected function tearDown(): void {
			ZDZ_Outbound::$resolve   = null;
			ZDZ_Outbound::$transport = null;
			foreach ( $this->kept as $g => $v ) {
				if ( null === $v ) {
					unset( $GLOBALS[ $g ] );
				} else {
					$GLOBALS[ $g ] = $v;
				}
			}
			ZDZ_Capabilities::flush();
			self::forget_signs();
		}

		/** The No Soliciting list is read once a request: a test is a request of its own. */
		private static function forget_signs(): void {
			$p = new ReflectionProperty( 'ZDH_NoSolicit', 'cache' );
			$p->setAccessible( true );
			$p->setValue( null, null );
		}

		protected function act_as( int $uid ): void {
			$GLOBALS['zdz_test_current_user'] = $uid;
		}

		/** Another app's read verb answers this from now on (null: that app is not here). */
		protected function verb( string $verb, $answer ): void {
			if ( null === $answer ) {
				unset( $this->verbs[ $verb ] );
			} else {
				$this->verbs[ $verb ] = array( 'answer' => $answer, 'asked' => array() );
			}
			ZDZ_Capabilities::flush();
		}

		protected function invoke( int $uid, string $verb, array $args ): array {
			$this->act_as( $uid );
			return ZDZ_Capabilities::invoke( $verb, $args );
		}

		/** A route with houses, saved as the app saves one. */
		protected function route( string $status, array $o = array(), ?array $houses = null, ?array $streets = null ): int {
			$houses  = $houses ?? array( array( '11', 'Elm Ct', '00001', 40.0024, -99.9984 ) );
			$streets = $streets ?? array( array( 'Elm Ct', '00001' ) );
			$rows    = array();
			foreach ( $houses as $i => $h ) {
				$rows[] = array( 'number' => $h[0], 'unit' => '', 'street' => $h[1], 'full' => $h[0] . ' ' . $h[1] . ', Sampletown', 'city' => 'Sampletown', 'state' => 'EX', 'zip' => $h[2], 'lat' => $h[3], 'lng' => $h[4],
					'source' => 'region', 'confidence' => 'verified', 'seg' => 504, 'parcel' => '', 'walk' => $h[5] ?? 1, 'walk_order' => $i + 1 );
			}
			return ZDH_DB::insert_drop( array_merge( array(
				'drop_date' => '2026-04-10', 'drop_time' => '', 'delivered_by' => 'Jordan Example', 'delivered_by_uid' => self::JORDAN, 'hanger_type' => 'Standard', 'service' => '', 'quantity' => null,
				'city' => 'Sampletown', 'state' => 'EX', 'zip' => '00001', 'county' => '', 'streets_summary' => $streets[0][0] ?? '', 'description' => '', 'notes' => '', 'lat' => 40.0, 'lng' => -100.0,
				'marker_color' => '#e74c3c', 'attachment_ids' => array(), 'geometry' => array( 'segments' => array(), 'region' => null, 'strokes' => array() ), 'analysis' => array(),
				'status' => $status, 'hanger_side' => '', 'revisit_days' => 90, 'method' => 'map', 'name' => 'Example route',
			), $o ), $rows, array_map( function ( $s ) { return array( 'street' => $s[0], 'city' => 'Sampletown', 'zip' => $s[1], 'coverage' => 'full', 'low' => null, 'high' => null, 'count' => 1 ); }, $streets ) );
		}

		protected static function data( $r ) {
			return $r instanceof WP_REST_Response ? $r->get_data() : $r;
		}
		protected static function err( $r ): string {
			return $r instanceof WP_Error ? (string) $r->get_error_code() : '';
		}
		protected static function http( $r ): int {
			return $r instanceof WP_Error ? (int) ( $r->get_error_data()['status'] ?? 0 ) : 0;
		}
		/** 'Y-m-d H:i:s' this many seconds from now, by the site's clock. */
		protected static function clock( int $seconds ): string {
			return gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) + $seconds );
		}
	}
}
