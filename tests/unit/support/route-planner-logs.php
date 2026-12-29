<?php
/**
 * A small site for the Route Planner's trailer and yard-sign logs: people, photos, roads and a database in memory.
 *
 * The database answers as WordPress's own does where the logs depend on it: every query passes the "query" filter, an
 * UPDATE that changes nothing says 0, values come back as text, a second row for a unique key is refused, and a text
 * longer than its column is refused before it is sent. Its tables are read from the classes that declare them.
 * Every stand-in is guarded and reads the globals the other suites share; every double carries the prefix ZDZ_Test_Rpl_.
 *
 * @package Zorderz\Tests
 */

$zdz_rpl_root = dirname( __DIR__, 3 );
foreach ( array( 'ARRAY_A' => 'ARRAY_A', 'OBJECT' => 'OBJECT', 'DAY_IN_SECONDS' => 86400, 'HOUR_IN_SECONDS' => 3600, 'MINUTE_IN_SECONDS' => 60, 'WP_CONTENT_DIR' => sys_get_temp_dir() . '/zdz-rpl-no-content' ) as $zdz_rpl_k => $zdz_rpl_v ) {
	if ( ! defined( $zdz_rpl_k ) ) {
		define( $zdz_rpl_k, $zdz_rpl_v );
	}
}
unset( $zdz_rpl_k, $zdz_rpl_v );

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'is_user_logged_in' ) ) {
	function is_user_logged_in() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ) > 0; }
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ''; }
}
if ( ! function_exists( 'update_user_meta' ) ) {
	function update_user_meta( $uid, $key, $value ) { $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] = $value; return true; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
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
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() { return new DateTimeZone( 'UTC' ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $u ) { return (string) $u; }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $a, $b = true, $echo = true ) { if ( (string) $a === (string) $b ) { echo ' selected'; } }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'sanitize_file_name' ) ) {
	function sanitize_file_name( $s ) { return preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $s ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $s ) { return is_string( $s ) ? trim( $s ) : ''; }
}
if ( ! function_exists( 'absint' ) ) {
	function absint( $n ) { return abs( (int) $n ); }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $part = -1 ) { return parse_url( (string) $url, $part ); }
}

/**
 * $wpdb over SQLite. $log keeps the statements sent. $fail: a pattern; a query it matches fails. $race: called with a query
 * just before it is sent, for another request writing in between.
 */
class ZDZ_Test_Rpl_DB {
	public $prefix        = 'wp_';
	public $options       = 'wp_options';
	public $users         = 'wp_users';
	public $usermeta      = 'wp_usermeta';
	public $insert_id     = 0;
	public $rows_affected = 0;
	public $num_rows      = 0;
	public $num_queries   = 0;
	public $last_error    = '';
	public $last_query    = '';
	public $last_result   = array();
	public $is_mysql      = null;
	public $log           = array();
	public $fail          = '';
	public $race          = null;

	protected $check_current_query = true;

	private $pdo;
	private $widths = array();

	public function __construct( $root ) {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'LAST_INSERT_ID', function () { return (int) $this->pdo->lastInsertId(); }, 0 );
		$app = $root . '/zorderz-apps/apps/route-planner/includes/';
		$mkt = (string) file_get_contents( $app . 'class-zrp-mkt.php' );
		$this->declared( $mkt, 't_place', array( 'wp_zrp_placements', 'wp_zrp_pv_placements' ) );
		$this->declared( $mkt, 't_sign', array( 'wp_zrp_signs', 'wp_zrp_pv_signs' ) );
		$this->declared( (string) file_get_contents( $app . 'class-zrp-events.php' ), 't', array( 'wp_zrp_events' ) );
		$this->declared( (string) file_get_contents( $app . 'class-zrp-rules.php' ), 't', array( 'wp_zrp_trailer_rules' ) );
		$this->declared( (string) file_get_contents( $app . 'class-zrp-see.php' ), 't_ask', array( 'wp_zrp_asks' ) );
		if ( preg_match( '/CREATE TABLE IF NOT EXISTS `\{\$table\}` \((.*?)\n\t*\) \{\$charset\};/s', (string) file_get_contents( $root . '/zorderz/inc/class-zdz-user-media.php' ), $m ) ) {
			$this->table( 'wp_zdz_user_media', str_replace( '`', '', $m[1] ) );
		}
	}

	/** Tables from a class's own dbDelta() text. */
	private function declared( $php, $fn, array $names ) {
		if ( ! preg_match( '/(?:self|static)::' . $fn . '\(\) \. " \((.*?)\n\t*\) \$c;"/s', $php, $m ) ) {
			throw new RuntimeException( 'no table text for ' . $fn );
		}
		foreach ( $names as $name ) {
			$this->table( $name, $m[1] );
		}
	}

	private function table( $name, $text ) {
		$cols = array();
		foreach ( preg_split( '/,\s*\n/', trim( $text ) ) as $line ) {
			$line = trim( $line );
			if ( preg_match( '/^UNIQUE KEY \w+ \(([^)]*)\)/', $line, $m ) ) {
				$cols[] = 'UNIQUE (' . $m[1] . ')';
			} elseif ( ! preg_match( '/^(PRIMARY|KEY)\b/', $line ) ) {
				if ( preg_match( '/^(\w+) varchar\((\d+)\)/', $line, $m ) ) {
					$this->widths[ $name ][ $m[1] ] = (int) $m[2];
				}
				$line   = preg_match( '/AUTO_INCREMENT/', $line ) ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : str_replace( ' unsigned', '', $line );
				$cols[] = $line;
			}
		}
		$this->pdo->exec( 'CREATE TABLE ' . $name . ' (' . implode( ', ', $cols ) . ')' ); // sentinel:allow test fixture: the pattern is test data or a stand-in, never run against input
	}

	/* WordPress lets its protected members be read, and refuses to have this one set from outside. */
	public function __get( $name ) { return $this->$name; }
	public function __set( $name, $value ) {
		if ( 'check_current_query' !== $name ) {
			$this->$name = $value;
		}
	}

	public function get_charset_collate() { return ''; }
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function suppress_errors( $on = true ) { return false; }

	private function quote( $v ) {
		return null === $v ? 'NULL' : ( is_int( $v ) || is_bool( $v ) ? (string) (int) $v : ( is_float( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ) );
	}

	public function prepare( $sql, ...$args ) {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? array_values( $args[0] ) : $args;
		$i    = 0;
		$out  = preg_replace_callback( '/%([dsfF%])/', function ( $m ) use ( &$i, $args ) {
			if ( '%' === $m[1] ) {
				return '%';
			}
			if ( ! array_key_exists( $i, $args ) ) {
				throw new RuntimeException( 'prepare(): a placeholder without its value' );
			}
			$v = $args[ $i++ ];
			return 'd' === $m[1] ? (string) (int) $v : ( 's' === $m[1] ? $this->pdo->quote( (string) $v ) : sprintf( '%F', (float) $v ) );
		}, $sql );
		if ( $i !== count( $args ) ) {
			throw new RuntimeException( 'prepare(): a value without its placeholder' );
		}
		return $out;
	}

	public function query( $sql ) {
		$GLOBALS['wp_current_filter'][] = 'query';
		$sql = apply_filters( 'query', $sql );
		array_pop( $GLOBALS['wp_current_filter'] );
		if ( ! $sql ) {
			$this->insert_id = 0;
			return false;
		}
		$this->last_result   = array();
		$this->last_query    = $sql;
		$this->last_error    = '';
		$this->rows_affected = 0;
		$this->num_rows      = 0;
		if ( $this->race ) {
			call_user_func( $this->race, $sql, $this );
		}
		$this->num_queries++;
		$this->log[] = $sql;
		$insert      = (bool) preg_match( '/^\s*(insert|replace)\s/i', $sql );
		try {
			if ( '' !== $this->fail && preg_match( $this->fail, $sql ) ) {
				throw new PDOException( 'made to fail' );
			}
			if ( ! $insert && ! preg_match( '/^\s*(update|delete)\s/i', $sql ) ) {
				foreach ( $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ) as $r ) {
					$this->last_result[] = array_map( function ( $v ) { return null === $v ? null : (string) $v; }, $r );
				}
				$this->num_rows = count( $this->last_result );
				return $this->num_rows;
			}
			$this->rows_affected = $this->write( $sql );
			if ( $insert ) {
				$this->insert_id = (int) $this->pdo->lastInsertId();
			}
			return $this->rows_affected;
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			if ( $insert ) {
				$this->insert_id = 0;
			}
			return false;
		}
	}

	/** Rows an UPDATE changed, as MySQL counts them: one set to what it already was does not count. */
	private function write( $sql ) {
		if ( ! preg_match( '/^\s*update\s+(\w+)/i', $sql, $m ) ) {
			$sql = preg_replace( '/^\s*insert\s+ignore\s/i', 'INSERT OR IGNORE ', $sql );   // how SQLite writes it
			return $this->pdo->exec( $sql ); // sentinel:allow test fixture: the pattern is test data or a stand-in, never run against input
		}
		$rows = function () use ( $m ) { return array_column( $this->pdo->query( 'SELECT * FROM ' . $m[1] )->fetchAll( PDO::FETCH_ASSOC ), null, 'id' ); };
		$was  = $rows();
		$this->pdo->exec( $sql ); // sentinel:allow test fixture: the pattern is test data or a stand-in, never run against input
		$now = $rows();
		return count( array_filter( array_keys( $now ), function ( $id ) use ( $was, $now ) { return $was[ $id ] !== $now[ $id ]; } ) );
	}

	/** A write another request makes: straight to the table, seen by nobody here. */
	public function elsewhere( $sql ) { return $this->pdo->exec( $sql ); } // sentinel:allow test fixture: the pattern is test data or a stand-in, never run against input

	public function get_results( $sql, $out = OBJECT ) {
		if ( false === $this->query( $sql ) ) {
			return ARRAY_A === $out ? array() : null;
		}
		return ARRAY_A === $out ? $this->last_result : array_map( function ( $r ) { return (object) $r; }, $this->last_result );
	}
	public function get_row( $sql, $out = OBJECT ) {
		$r = $this->get_results( $sql, $out );
		return $r ? $r[0] : null;
	}
	public function get_col( $sql ) { return array_map( function ( $r ) { return array_values( $r )[0]; }, (array) $this->get_results( $sql, ARRAY_A ) ); }
	public function get_var( $sql ) {
		$r = $this->get_col( $sql );
		return $r ? $r[0] : null;
	}

	private function fits( $table, array $data ) {
		foreach ( $data as $k => $v ) {
			if ( is_string( $v ) && isset( $this->widths[ $table ][ $k ] ) && mb_strlen( $v ) > $this->widths[ $table ][ $k ] ) {
				$this->last_error = 'The value for ' . $k . ' may be too long';
				return false;
			}
		}
		return true;
	}

	public function insert( $table, $data, $format = null ) {
		$this->insert_id = 0;
		return $this->fits( $table, $data ) ? $this->query( 'INSERT INTO `' . $table . '` (`' . implode( '`, `', array_keys( $data ) ) . '`) VALUES (' . implode( ', ', array_map( array( $this, 'quote' ), $data ) ) . ')' ) : false;
	}

	public function update( $table, $data, $where, $format = null, $wformat = null ) {
		$set = array();
		foreach ( $data as $k => $v ) {
			$set[] = $k . ' = ' . $this->quote( $v );
		}
		return $this->fits( $table, $data ) ? $this->query( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . $this->where( $where ) ) : false;
	}

	public function delete( $table, $where, $wformat = null ) { return $this->query( 'DELETE FROM ' . $table . ' WHERE ' . $this->where( $where ) ); }

	private function where( array $where ) {
		return implode( ' AND ', array_map( function ( $k, $v ) { return null === $v ? $k . ' IS NULL' : $k . ' = ' . $this->quote( $v ); }, array_keys( $where ), $where ) );
	}
}

/** A request with a file in it. */
class ZDZ_Test_Rpl_Request extends WP_REST_Request {
	private $files;
	public function __construct( array $params = array(), array $files = array() ) {
		parent::__construct( $params );
		$this->files = $files;
	}
	public function get_file_params() { return $this->files; }
}

/* The media library's own functions. A test that uses them asks ZDZ_Test_Rpl::uploads() first. */
if ( ! function_exists( 'media_handle_upload' ) ) {
	function media_handle_upload( $field, $post = 0, $data = array(), $over = array() ) { return ZDZ_Test_Rpl::$attachment; }
}
if ( ! function_exists( 'wp_get_original_image_path' ) ) {
	function wp_get_original_image_path( $id ) { return ZDZ_Test_Rpl::$file; }
}
if ( ! function_exists( 'get_attached_file' ) ) {
	function get_attached_file( $id ) { return ''; }
}
if ( ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id ) { return 'https://app.example.com/wp-content/uploads/' . (int) $id . '.jpg'; }
}
if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
	function wp_get_attachment_image_url( $id, $size = '' ) { return 'https://app.example.com/wp-content/uploads/' . (int) $id . '-300.jpg'; }
}
if ( ! function_exists( 'wp_delete_attachment' ) ) {
	function wp_delete_attachment( $id, $force = false ) { ZDZ_Test_Rpl::$deleted[] = (int) $id; return true; }
}
if ( ! function_exists( 'wp_check_filetype' ) ) {
	function wp_check_filetype( $name ) {
		$ext = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		$mt  = array( 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'heic' => 'image/heic', 'png' => 'image/png', 'pdf' => 'application/pdf' )[ $ext ] ?? false;
		return array( 'ext' => $mt ? $ext : false, 'type' => $mt );
	}
}

/** The site: who is on it, what it sells, its roads, and photos taken on it. */
class ZDZ_Test_Rpl {

	const OWNER  = 3;    // the admin tier
	const ANN    = 8;    // sales
	const BO     = 9;    // sales
	const DEVICE = 7;    // the shared device
	const PV     = 12;   // an account in Privacy View

	const PROJECT = '01J8ZQ4T7M0000000000000001';

	public static $attachment = 0;
	public static $file       = '';
	public static $deleted    = array();

	/** The site as every test finds it, at $at (UTC). */
	public static function open( $at = '2026-01-05 16:00:00' ) {
		$root = dirname( __DIR__, 3 );
		$GLOBALS['wpdb']                  = new ZDZ_Test_Rpl_DB( $root );
		$GLOBALS['wp_current_filter']     = array();
		$GLOBALS['zdz_test_options']      = array(
			'zrp_db_version'    => ZRP_DB_VERSION,
			'zdz_media_schema'  => 6,
			'zrp_settings'      => array(
				'trailer_signs' => "Rug cleaning\nLamp repair",
				'mkt_trailers'  => array(
					'big'  => array( 'name' => 'Big trailer', 'brand' => 'Example Co', 'length_ft' => 20, 'color' => '#0072B2', 'banner' => 'Lamp repair', 'active' => 1 ),
					'demo' => array( 'name' => 'Demo trailer', 'active' => 1 ),
					'old'  => array( 'name' => 'Old trailer', 'active' => 0 ),
				),
			),
			'zrp_sign_designs'  => array(
				'corner' => array( 'name' => 'Corner sign', 'brand' => 'Example Co', 'promotes' => 'Lamp repair', 'owned' => 3, 'w_in' => 24, 'h_in' => 12, 'measured' => 1, 'active' => 1 ),
				'yard'   => array( 'name' => 'Small sign', 'promotes' => 'Rug cleaning', 'owned' => '', 'active' => 1 ),
			),
			'zrp_jurisdictions' => array( 'EX' => array( 'name' => 'Exampleton', 'search' => 'Town of Exampleton' ) ),
		);
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::OWNER => array( 'administrator' ), self::ANN => array( 'zdz_sales' ), self::BO => array( 'zdz_sales' ), self::DEVICE => array( 'zdz_general' ), self::PV => array( 'administrator' ) );
		$GLOBALS['zdz_test_user_names']   = array( self::OWNER => 'Olive Owner', self::ANN => 'Ann Example', self::BO => 'Bo Sample', self::PV => 'Test Account' );
		foreach ( array( self::ANN, self::BO, self::DEVICE ) as $u ) {
			$GLOBALS['zdz_test_user_meta'][ $u ]['zdz_allowed_apps'] = array( 'route-planner' );
		}
		$GLOBALS['zdz_test_user_meta'][ self::PV ][ ZDZ_Privacy_View::META ] = '1';
		$GLOBALS['zdz_test_filters'] = array(
			'query'              => function ( $sql ) { return ZRP_Events::sealed( ZRP_Events::observe( $sql ) ); },
			'zdz_photo_as_proof' => function ( $x, $v ) { return array( 'ok' => 'camera' === ( $v['verdict'] ?? '' ), 'why' => (string) ( $v['why'] ?? 'Not taken with the app\'s camera.' ) ); },
		);
		self::settings();
		self::$attachment = 0;
		self::$file       = '';
		self::$deleted    = array();
		ZRP_Mkt::$pv      = false;
		ZRP_Signs::$memo  = null;
		foreach ( array( 'rows' => array(), 'pending' => null, 'stmt' => null, 'cache' => array(), 'counts' => null, 'ctx' => null, 'depth' => 0, 'busy' => false, 'last' => 0 ) as $k => $v ) {
			$r = new ReflectionProperty( 'ZRP_Events', $k );
			$r->setAccessible( true );
			$r->setValue( null, $v );
		}
		ZDZ_Capabilities::flush();
		if ( method_exists( 'ZDZ_Business_Profile', 'flush' ) ) {
			ZDZ_Business_Profile::flush();
		}
		self::at( $at );
		self::be( self::ANN );
	}

	/** The settings of each part, joined to the app's as its boot() joins them. */
	private static function settings() {
		foreach ( array( 'default_settings', 'clean_settings' ) as $fn ) {
			$GLOBALS['zdz_test_filters'][ 'zrp_' . $fn ] = function ( $s ) use ( $fn ) {
				foreach ( array( 'ZRP_Mkt', 'ZRP_Trailer' ) as $part ) {
					$s = $part::$fn( $s );
				}
				return $s;
			};
		}
	}

	public static function close() {
		foreach ( array( 'zdz_test_options', 'zdz_test_transients', 'zdz_test_user_meta', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_filters', 'zdz_test_current_user', 'wp_current_filter' ) as $k ) {
			unset( $GLOBALS[ $k ] );
		}
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['wpdb']             = new ZDZ_Test_Empty_DB();
		ZRP_Mkt::$now                = null;
		ZRP_Mkt::$pv                 = false;
		ZDZ_Capabilities::flush();
	}

	public static function at( $utc ) { ZRP_Mkt::$now = strtotime( $utc . ' UTC' ); }
	public static function later( $seconds ) { ZRP_Mkt::$now += (int) $seconds; }
	public static function be( $uid ) { $GLOBALS['zdz_test_current_user'] = (int) $uid; }
	public static function filter( $hook, callable $fn ) { $GLOBALS['zdz_test_filters'][ $hook ] = $fn; }

	/** One setting of this app changed. */
	public static function set( $key, $value ) { $GLOBALS['zdz_test_options']['zrp_settings'][ $key ] = $value; }

	/** The media functions here are this file's own, not another suite's. */
	public static function uploads() {
		foreach ( array( 'media_handle_upload', 'wp_get_original_image_path', 'get_attached_file', 'wp_delete_attachment', 'wp_check_filetype' ) as $f ) {
			if ( __FILE__ !== ( new ReflectionFunction( $f ) )->getFileName() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A photo in the media library, taken now by $uid at a point; its id. $more: privacy, captured_at, uid (its capture id),
	 * for (what the camera was opened for), verdict, why, acc.
	 */
	public static function photo( $uid, $lat, $lng, array $more = array() ) {
		$meta = array( 'provenance' => array( 'verdict' => $more['verdict'] ?? 'camera', 'why' => $more['why'] ?? '' ) );
		if ( isset( $more['for'] ) ) {
			$meta['for'] = $more['for'];
		}
		if ( isset( $more['acc'] ) ) {
			$meta['gps_accuracy'] = $more['acc'];
		}
		$m = ZDZ_User_Media::save( array(
			'user_id'     => $uid,
			'file_url'    => 'https://app.example.com/wp-content/uploads/photo.jpg',
			'filename'    => 'photo.jpg',
			'source_app'  => 'zdz-camera',
			'source_ref'  => isset( $more['uid'] ) ? 'photo:uid:' . $more['uid'] : '',
			'privacy'     => $more['privacy'] ?? 'team',
			'captured_at' => array_key_exists( 'captured_at', $more ) ? $more['captured_at'] : ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d H:i:s' ),
			'gps_lat'     => $lat,
			'gps_lng'     => $lng,
			'meta'        => $meta,
		) );
		return (int) $m['id'];
	}

	public static function media( $id ) { return $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_zdz_user_media WHERE id = ' . (int) $id, ARRAY_A ); }

	/** A route, called as the page calls it: inside its history, as the person signed in. */
	public static function post( $cb, array $params = array(), array $files = array() ) {
		$r = call_user_func( ZRP_Events::wrap( array( 'ZRP_Mkt', $cb ) ), new ZDZ_Test_Rpl_Request( $params, $files ) );
		return is_wp_error( $r ) ? $r : $r->get_data();
	}

	/** A log made by $uid: its item. */
	public static function log( $uid, $kind, array $params = array() ) {
		self::be( $uid );
		$r = self::post( 'rest_log', array( 'kind' => $kind ) + $params );
		return is_wp_error( $r ) ? $r : $r['item'];
	}

	/** A photo of a log, arriving from the camera; the photo's id. */
	public static function shoot( $uid, $pid, $kind, $lat, $lng, array $more = array() ) {
		$mid = self::photo( $uid, $lat, $lng, $more );
		ZRP_Mkt::camera_saved( $mid, ZRP_Mkt::cam( $kind, ( 'sign_photo' === $kind ? 's' : 'p' ) . $pid ), $uid, json_decode( self::media( $mid )['meta_json'], true )['provenance'] );
		return $mid;
	}

	/** Roads as the region gives them: Example Pkwy running north along one meridian, crossed by Model Rd and Sample Ln. */
	public static function roads( array $segments = null ) {
		$segments = $segments ?? array(
			array( 'id' => 1, 'name' => 'Example Pkwy', 'path' => array( array( 40.0, -90.0 ), array( 40.002, -90.0 ) ), 'fnode' => 1, 'tnode' => 2, 'major' => true, 'left_jurisdiction' => 'EX', 'right_jurisdiction' => 'OT' ),
			array( 'id' => 2, 'name' => 'Model Rd', 'path' => array( array( 40.0, -90.003 ), array( 40.0, -90.0 ) ), 'fnode' => 3, 'tnode' => 1, 'left_jurisdiction' => 'EX', 'right_jurisdiction' => 'EX' ),
			array( 'id' => 3, 'name' => 'Sample Ln', 'path' => array( array( 40.002, -90.0 ), array( 40.002, -89.997 ) ), 'fnode' => 2, 'tnode' => 4, 'left_jurisdiction' => 'OT', 'right_jurisdiction' => 'OT' ),
		);
		self::filter( 'zdz_register_capabilities', function ( $caps ) use ( $segments ) {
			return array( 'doorhangers.area_roads' => array( 'verb' => 'doorhangers.area_roads', 'tier' => 'staff', 'side_effect' => false, 'needs_app' => false, 'callback' => function ( $a ) use ( $segments ) {
				$GLOBALS['zdz_test_rpl_roads_read'] = ( $GLOBALS['zdz_test_rpl_roads_read'] ?? 0 ) + 1;
				return array( 'success' => true, 'segments' => $segments );
			} ) );
		} );
		$GLOBALS['zdz_test_rpl_roads_read'] = 0;
		ZDZ_Capabilities::flush();
	}

	/** Team Roles keeps the vehicles: rows of zdz_company_vehicles, and who may take which (key => list of people). */
	public static function team( array $rows, array $may = array(), $driving = null ) {
		self::filter( 'zdz_company_vehicles', function ( $x, $a ) use ( $rows ) {
			return array_values( array_filter( $rows, function ( $r ) use ( $a ) { return ( '' === ( $a['kind'] ?? '' ) || $r['kind'] === $a['kind'] ) && ( ! empty( $a['off'] ) || $r['on'] ); } ) );
		} );
		self::filter( 'zdz_person_can', function ( $x, $uid, $what ) use ( $may, $driving ) {
			if ( 0 === strpos( $what, 'vehicle:' ) ) {
				$can = in_array( $uid, $may[ substr( $what, 8 ) ] ?? array(), true );
				return array( 'can' => $can, 'level' => $can ? 'can' : 'cannot', 'why' => '' );
			}
			return null === $driving ? $x : array( 'can' => $driving, 'level' => $driving ? 'can' : 'cannot', 'why' => '' );
		} );
	}

	public static function vehicle( $key, $name, $on = true, array $more = array() ) {
		return $more + array( 'key' => $key, 'kind' => 'trailer', 'kind_label' => 'Trailer', 'name' => $name, 'brand' => '', 'length_ft' => 0.0, 'on' => $on, 'assigned' => '' );
	}

	/** A log as it is now, for someone looking at this app's own page. */
	public static function item( $pid, $uid = self::ANN ) { return ZRP_Mkt::shape( ZRP_Mkt::get( $pid ), $uid, true ); }

	/** Every row of the history, oldest first: "act via who sign photo". */
	public static function history( $pid = 0 ) {
		return array_map( function ( $e ) { return $e['act'] . ' ' . $e['via'] . ' ' . $e['user_id'] . ' ' . $e['sign_id'] . ' ' . $e['media_id']; },
			$GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zrp_events' . ( $pid ? ' WHERE placement_id = ' . (int) $pid : '' ) . ' ORDER BY id', ARRAY_A ) );
	}
}

foreach ( array( 'business-profile', 'capabilities', 'user-media', 'privacy-view' ) as $zdz_rpl_part ) {
	require_once $zdz_rpl_root . '/zorderz/inc/class-zdz-' . $zdz_rpl_part . '.php';
}
unset( $zdz_rpl_part );
require_once $zdz_rpl_root . '/zorderz-apps/apps/route-planner/app.php';
unset( $zdz_rpl_root );
