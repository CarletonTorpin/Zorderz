<?php
/**
 * The Company Data file, made on one site and read in on another.
 *
 * The real ZDZ_Data_Portability and ZDZ_Company_Data over two small SQLite databases and two folders of files, with
 * WordPress stood in for:
 *   - no key, no locked value, no private row and no trail is anywhere in the file, whatever its name and however deep;
 *   - a long table is read a page at a time and every row is in the file once; a table that cannot be read to its end makes
 *     no file at all;
 *   - on the other site every row, setting, person, photo and document is there again, with the old site's addresses changed;
 *   - what has no place there is counted, what a crafted file tries is refused, a file of an earlier version is read.
 *
 * It runs in a process of its own (CompanyDataFileTest runs it).
 *
 * Run: php tests/unit/test-company-data-file.php
 */
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlite', PDO::getAvailableDrivers(), true ) || ! class_exists( 'ZipArchive' ) || ! function_exists( 'openssl_encrypt' ) ) {
	echo "SKIPPED: this PHP has no SQLite, no zip or no OpenSSL.\n";
	exit( 0 );
}
error_reporting( E_ALL );
ini_set( 'error_log', '/dev/null' );
$raised = array();
set_error_handler( function ( $no, $msg, $file, $line ) use ( &$raised ) {
	if ( error_reporting() & $no ) {
		$raised[] = basename( $file ) . ':' . $line . ' ' . $msg;
	}
	return true;
} );
define( 'ABSPATH', __DIR__ . '/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'DAY_IN_SECONDS', 86400 );
$pass = 0;
$fail = 0;
function ok( $c, $w, $d = null ) {
	global $pass, $fail;
	if ( $c ) {
		$pass++;
		echo "  ok    $w\n";
	} else {
		$fail++;
		echo "  FAIL  $w" . ( null !== $d ? ' -- ' . substr( (string) json_encode( $d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 0, 900 ) : '' ) . "\n";
	}
}

/* ------------------------------------------------------------------ a site: its database, its people, its files */

final class Fx_Site {
	public $prefix = 'wp_', $options = 'wp_options', $posts = 'wp_posts', $users = 'wp_users', $last_error = '', $insert_id = 0;
	public $url, $dir, $salt, $asked = array(), $fail_on = '', $meta = array( 'user' => array(), 'post' => array() ), $types = array(), $roles = array();
	/** @var array<string,array<string,array>> table => column => [ Type, Null, Default, Key ] */
	public $facts = array();
	/** @var array<string,array> table => unique columns */
	public $unique = array();
	private $pdo;

	public function __construct( string $url, string $dir, string $salt ) {
		$this->url  = $url;
		$this->dir  = $dir;
		$this->salt = $salt;
		$this->pdo  = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( PDO::ATTR_STRINGIFY_FETCHES, true );
		mkdir( $dir . '/uploads', 0777, true );
		$this->make( 'options', array( 'option_id' => 'bigint PRI', 'option_name' => 'varchar(191) UNI', 'option_value' => 'longtext', 'autoload' => 'varchar(20)' ) );
		// WordPress gives every column of these two a default
		$plain = static function ( string $cols ): array { return array( 'ID' => 'bigint PRI' ) + array_fill_keys( explode( ' ', $cols ), 'varchar(255) =' ); };
		$this->make( 'users', $plain( 'user_login user_pass user_nicename user_email user_url user_registered user_activation_key user_status display_name' ) );
		$this->make( 'posts', $plain( 'post_author post_date post_date_gmt post_modified post_modified_gmt post_title post_excerpt post_status post_name post_parent post_mime_type guid post_content post_type menu_order' ) );
	}

	/** "column" => "type[ NULL][ PRI|UNI][ =default]" */
	public function make( string $bare, array $cols ): void {
		$sql = array();
		foreach ( $cols as $c => $def ) {
			$null = false !== strpos( $def, ' NULL' );
			$key  = preg_match( '/ (PRI|UNI)\b/', $def, $m ) ? $m[1] : '';
			$dflt = preg_match( '/ =(.*)$/', $def, $m ) ? $m[1] : null;
			$type = strtok( $def, ' ' );
			$this->facts[ 'wp_' . $bare ][ $c ] = array( 'Field' => $c, 'Type' => $type, 'Null' => $null ? 'YES' : 'NO', 'Default' => $dflt, 'Key' => $key );
			if ( $key ) {
				$this->unique[ 'wp_' . $bare ][] = $c;
			}
			$sql[] = "`$c` " . ( 'PRI' === $key && 'bigint' === $type ? 'INTEGER PRIMARY KEY' : 'TEXT' . ( $null ? '' : ' NOT NULL' ) . ( null !== $dflt ? " DEFAULT '$dflt'" : '' ) . ( $key ? ' UNIQUE' : '' ) );
		}
		$this->pdo->query( "CREATE TABLE `wp_$bare` (" . implode( ', ', $sql ) . ')' );
	}

	public function add( string $bare, array ...$rows ): void {
		foreach ( $rows as $r ) {
			$this->pdo->prepare( "REPLACE INTO `wp_$bare` (`" . implode( '`,`', array_keys( $r ) ) . '`) VALUES (' . implode( ',', array_fill( 0, count( $r ), '?' ) ) . ')' )->execute( array_values( $r ) );
		}
	}

	private function run( string $sql ): array {
		$this->last_error = '';
		$this->asked[]    = $sql;
		if ( 'SHOW TABLES' === $sql ) {
			return array_map( static function ( $t ) { return array( $t ); }, array_keys( $this->facts ) );
		}
		if ( preg_match( '/^SHOW COLUMNS FROM `(\w+)`$/', $sql, $m ) ) {
			return array_values( $this->facts[ $m[1] ] ?? array() );
		}
		if ( preg_match( '/^SHOW INDEX FROM `(\w+)`$/', $sql, $m ) ) {
			return array_map( static function ( $c ) { return array( 'Non_unique' => '0', 'Column_name' => $c ); }, $this->unique[ $m[1] ] ?? array() );
		}
		if ( '' !== $this->fail_on && false !== strpos( $sql, $this->fail_on ) ) {
			$this->last_error = 'the connection was lost';
			return array();
		}
		try {
			return $this->pdo->query( preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql ) )->fetchAll( PDO::FETCH_ASSOC );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage() . ' in ' . $sql;
			return array();
		}
	}

	public function get_results( $sql, $o = null ) { return $this->run( $sql ); }
	public function get_col( $sql, $i = 0 ) { return array_map( static function ( $r ) use ( $i ) { return array_values( $r )[ $i ]; }, $this->run( $sql ) ); }
	public function get_row( $sql, $o = null ) { return $this->run( $sql )[0] ?? null; }
	public function get_var( $sql ) { $r = $this->run( $sql ); return $r ? array_values( $r[0] )[0] : null; }
	public function query( $sql ) { return count( $this->run( $sql ) ); }
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $sql, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		return preg_replace_callback( '/%[sd]/', static function ( $m ) use ( &$a ) { $v = array_shift( $a ); return '%d' === $m[0] ? (string) (int) $v : "'" . str_replace( "'", "''", (string) $v ) . "'"; }, $sql );
	}
	public function replace( $table, $row ) {
		$this->last_error = '';
		$this->asked[]    = "REPLACE $table";
		try {
			foreach ( $row as $c => $v ) {
				if ( null === $v && 'NO' === ( $this->facts[ $table ][ $c ]['Null'] ?? '' ) ) {
					throw new PDOException( "Column '$c' cannot be null" ); // MySQL's answer: SQLite would take the default
				}
			}
			$this->add( substr( $table, 3 ), $row );
			return 1;
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
	public function rows( string $bare ): array { return $this->pdo->query( "SELECT * FROM `wp_$bare` ORDER BY 1" )->fetchAll( PDO::FETCH_ASSOC ); }
}

/* ------------------------------------------------------------------ WordPress, stood in for */
$filters = array();
function apply_filters( $h, $v = null, ...$a ) { return isset( $GLOBALS['filters'][ $h ] ) ? $GLOBALS['filters'][ $h ]( $v, ...$a ) : $v; }
function add_action( ...$a ) {}
function add_filter( ...$a ) {}
function do_action( $h, ...$a ) { $GLOBALS['did'][] = $h; }
function __( $s, $d = '' ) { return $s; }
function _n( $a, $b, $n, $d = '' ) { return 1 === (int) $n ? $a : $b; }
function wp_salt( $s = 'auth' ) { return $GLOBALS['wpdb']->salt . $s; }
function home_url( $p = '' ) { return $GLOBALS['wpdb']->url . $p; }
function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
function sanitize_title( $s ) { return preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ); }
function get_bloginfo( $x ) { return '7'; }
function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function is_serialized( $v ) { return is_string( $v ) && ( 'b:0;' === $v || ( preg_match( '/^[aOsibd]:/', $v ) && false !== @unserialize( $v, array( 'allowed_classes' => false ) ) ) ); } // sentinel:allow WordPress's own function, stood in for here; no class is ever made
function maybe_unserialize( $v ) { return is_serialized( $v ) ? unserialize( $v, array( 'allowed_classes' => false ) ) : $v; } // sentinel:allow WordPress's own function, stood in for here; no class is ever made
function wp_slash( $v ) { return is_array( $v ) ? array_map( 'wp_slash', $v ) : ( is_string( $v ) ? addslashes( $v ) : $v ); }
function wp_unslash( $v ) { return is_array( $v ) ? array_map( 'wp_unslash', $v ) : ( is_string( $v ) ? stripslashes( $v ) : $v ); }
function get_option( $k, $d = false ) { global $wpdb; $r = $wpdb->get_results( $wpdb->prepare( 'SELECT option_value FROM wp_options WHERE option_name = %s', $k ) ); return $r ? maybe_unserialize( $r[0]['option_value'] ) : $d; }
function update_option( $k, $v, $auto = null ) { global $wpdb; $wpdb->add( 'options', array( 'option_name' => $k, 'option_value' => is_array( $v ) ? serialize( $v ) : (string) $v, 'autoload' => false === $auto ? 'off' : 'on' ) ); return true; }
function delete_option( $k ) { global $wpdb; $wpdb->query( $wpdb->prepare( 'DELETE FROM wp_options WHERE option_name = %s', $k ) ); }
function wp_get_upload_dir() { global $wpdb; return array( 'baseurl' => $wpdb->url . '/wp-content/uploads', 'basedir' => $wpdb->dir . '/uploads' ); }
function wp_mkdir_p( $d ) { return is_dir( $d ) || mkdir( $d, 0777, true ); }
function wp_tempnam( $n ) { return $GLOBALS['temps'][] = tempnam( $GLOBALS['tmp'], 'fx' ); }
function wp_check_filetype( $f ) { $e = strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ); $t = array( 'pdf' => 'application/pdf', 'png' => 'image/png', 'txt' => 'text/plain' ); return array( 'ext' => isset( $t[ $e ] ) ? $e : false, 'type' => $t[ $e ] ?? false ); }
function get_posts( $q ) { global $wpdb; $r = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM wp_posts WHERE post_type = %s ORDER BY ID', $q['post_type'] ) ); return 'ids' === ( $q['fields'] ?? '' ) ? array_column( $r, 'ID' ) : array_map( static function ( $x ) { return (object) $x; }, $r ); }
function wp_delete_post( $id, $all = false ) { global $wpdb; $wpdb->query( $wpdb->prepare( 'DELETE FROM wp_posts WHERE ID = %d', $id ) ); }
function get_post_type_object( $t ) { return 'attachment' === $t ? (object) array( 'labels' => (object) array( 'name' => 'Media' ) ) : null; }
function number_format_i18n( $n ) { return number_format( $n ); }
function get_post_types( ...$a ) { return array( 'zrcpt_receipt' => 'zrcpt_receipt', 'zbx_card' => 'zbx_card', 'zbx_card_test' => 'zbx_card_test', 'other' => 'other' ); }
function get_taxonomies( ...$a ) { return array(); }
function taxonomy_exists( $t ) { return false; }
function update_meta_cache( ...$a ) {}
function wp_cache_delete( ...$a ) {}
function wp_cache_flush() {}
function clean_user_cache( $id ) {}
function fx_meta( $what, $id, $k = '', $one = false ) { global $wpdb; $m = $wpdb->meta[ $what ][ $id ] ?? array(); if ( '' === $k ) { return array_map( static function ( $l ) { return array_map( static function ( $v ) { return is_array( $v ) ? serialize( $v ) : $v; }, $l ); }, $m ); } return $one ? ( $m[ $k ][0] ?? '' ) : ( $m[ $k ] ?? array() ); }
function get_user_meta( $id, $k = '', $one = false ) { return fx_meta( 'user', $id, $k, $one ); }
function get_post_meta( $id, $k = '', $one = false ) { return fx_meta( 'post', $id, $k, $one ); }
function add_user_meta( $id, $k, $v ) { $GLOBALS['wpdb']->meta['user'][ $id ][ $k ][] = wp_unslash( $v ); }
function delete_user_meta( $id, $k ) { unset( $GLOBALS['wpdb']->meta['user'][ $id ][ $k ] ); }
function add_post_meta( $id, $k, $v ) { $GLOBALS['wpdb']->meta['post'][ $id ][ $k ][] = wp_unslash( $v ); }
function update_post_meta( $id, $k, $v ) { $GLOBALS['wpdb']->meta['post'][ $id ][ $k ] = array( wp_unslash( $v ) ); }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['wpdb']->meta['post'][ $id ][ $k ] ); }
function wp_get_attachment_metadata( $id ) { return fx_meta( 'post', $id, '_wp_attachment_metadata', true ); }
function wp_hash_password( $p ) { return 'hash:' . $p; }
function wp_generate_password( ...$a ) { return 'made-up'; }
class WP_User {
	public $roles;
	private $id;
	public function __construct( $id ) { $this->id = $id; $this->roles = $GLOBALS['wpdb']->roles[ $id ] ?? array(); }
	public function set_role( $r ) { $this->roles = $GLOBALS['wpdb']->roles[ $this->id ] = array_filter( array( $r ) ); }
	public function add_role( $r ) { $this->roles[] = $r; $GLOBALS['wpdb']->roles[ $this->id ] = $this->roles; }
}
/** The Credentials page, with one key on it. */
class ZDZ_Core_Credentials {
	public static function services() { return array( 'poe' => array( 'canonical' => array( 'api_key' => 'zdz_core_poe_api_key' ) ) ); }
	public static function current_values( $svc ) { return array( 'api_key' => ZDZ_Core_Crypto::plain( (string) get_option( 'zdz_core_poe_api_key', '' ) ) ); }
}

$root = dirname( __DIR__, 2 );
require $root . '/zorderz/inc/class-zdz-core-crypto.php';
require $root . '/zorderz/inc/class-zdz-data-portability.php';
function fx( string $m, ...$a ) { $r = new ReflectionMethod( 'ZDZ_Data_Portability', $m ); $r->setAccessible( true ); return $r->invokeArgs( null, $a ); }

$tmp = sys_get_temp_dir() . '/zdz-fx-' . bin2hex( random_bytes( 6 ) );
mkdir( $tmp );
$temps = array();
register_shutdown_function( static function () use ( $tmp ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? rmdir( (string) $f ) : unlink( (string) $f );
	}
	rmdir( $tmp );
} );

/* ------------------------------------------------------------------ what a made-up app says of its records */
$calls = array();
$lists = array(
	'boxes' => array(
		'label'    => 'Boxes',
		'names'    => array( 'zbx_' ),
		'tables'   => array( 'zbx_line' => array( 'queue', 'Boxes on their way.' ) ),
		'columns'  => array( 'zbx_walks.track_json' => array( 'trail', 'The walk itself.' ) ),
		'rows'     => array( 'zbx_tags' => array( 'scope', array( 'global' ), 'mail', 'A person\'s own tags.' ), 'zbx_visits' => array( 'pv_test', array( '0', '' ), 'test', 'Test visits.' ) ),
		'belongs'  => array( 'zbx_guests' => array( 'visit_id' => 'zbx_visits' ), 'zbx_seats' => array( 'guest_id' => 'zbx_guests' ) ),
		'held'     => array( 'zbx_tri*' => 'test' ),
		'posts'    => array( 'zbx_card_test' => array( 'test', 'Test cards.' ) ),
		'takes'    => array( 'zbx_card' => array( '_open_since' => array( static function ( $id ) { return 20 === $id ? '2025-01-01' : 'shut'; }, 'shut' ) ) ),
		'settings' => array( 'zbx_cursor' => array( 'state', 'How far it was read.' ) ),
		'goes'     => array( 'zbx_private_key' => 'How to tell the right code.', '_share_token' => 'The customer has it.', 'zbx_walks.token' => 'The customer has it.' ),
		'parts'    => array( 'zbx_private_key' => array( 'w' => 'left at the other site' ) ),
		'files'    => array( 'shelf' => array( 'dir' => static function () { return $GLOBALS['wpdb']->dir . '/shelf'; }, 'types' => array( 'pdf', 'box' ) ) ),
		'make'     => array( 'zbx_late' => static function () { $GLOBALS['calls'][] = 'make'; $GLOBALS['wpdb']->make( 'zbx_late', array( 'id' => 'bigint PRI', 'word' => 'varchar(50)' ) ); } ),
		'before'   => array( 'zbx_walks' => static function () { $GLOBALS['calls'][] = 'before:' . count( $GLOBALS['wpdb']->rows( 'zbx_walks' ) ); } ),
		'again'    => array( 'zbx_walks' => array( 'zbx_looked' ) ),
		'older'    => array( 'zbx_boxes' => static function ( array $row ): array { return array( 'n' => (int) ( $row['n'] ?? 0 ) * 100 ) + $row; } ),
		'renamed'  => array( 'zbx_homes' => array( 'plot' => 'lot' ) ),
		'as_is'    => array( 'zbx_signed' ),
		'marks'    => array( '_page_hash' => '_page' ),
	),
);
$filters['zdz_export_app_data']   = static function () { return $GLOBALS['lists']; };
$filters['zdz_export_table_rows'] = static function ( $rows, $bare ) { return 'zbx_notes' === $bare ? array_values( array_filter( $rows, static function ( $r ) { return 'team' === $r['share']; } ) ) : $rows; };
$tables                           = array(
	'zbx_boxes'  => array( 'id' => 'bigint PRI', 'job_key' => 'varchar(40) UNI', 'words' => 'text NULL', 'n' => 'int =0' ),
	'zbx_walks'  => array( 'id' => 'bigint PRI', 'token' => 'varchar(64)', 'api_token' => 'varchar(64)', 'photo' => 'varchar(255)', 'track_json' => 'longtext', 'at' => 'datetime' ),
	'zbx_places' => array( 'project_id' => 'char(26) PRI', 'place' => 'varchar(50)' ),
	'zbx_notes'  => array( 'id' => 'bigint PRI', 'share' => 'varchar(10)', 'body' => 'text' ),
	'zbx_tags'   => array( 'id' => 'bigint PRI', 'scope' => 'varchar(10)', 'name' => 'varchar(20)' ),
	'zbx_visits' => array( 'id' => 'bigint PRI', 'pv_test' => 'int NULL', 'what' => 'varchar(50)' ),
	'zbx_guests' => array( 'id' => 'bigint PRI', 'visit_id' => 'bigint NULL', 'name' => 'varchar(50)' ),
	'zbx_seats'  => array( 'id' => 'bigint PRI', 'guest_id' => 'bigint', 'word' => 'varchar(50)' ),
	'zbx_line'   => array( 'id' => 'bigint PRI', 'what' => 'varchar(50)' ),
	'zbx_signed' => array( 'id' => 'bigint PRI', 'paper' => 'text' ),
	'zbx_gone'   => array( 'id' => 'bigint PRI', 'word' => 'varchar(50)' ),
	'zqq_other'  => array( 'id' => 'bigint PRI' ),
);

/* ------------------------------------------------------------------ the old site */
$a = new Fx_Site( 'https://old.example.com', $tmp . '/a', 'salt-a-' );
$b = new Fx_Site( 'https://new.example.com/shop', $tmp . '/b', 'salt-b-' );
foreach ( $tables as $bare => $cols ) {
	$a->make( $bare, $cols );
	if ( 'zbx_gone' !== $bare && 'zqq_other' !== $bare ) {
		$b->make( $bare, $cols );
	}
}
$a->make( 'zbx_late', array( 'id' => 'bigint PRI', 'word' => 'varchar(50)' ) );
$wpdb = $a;
ZDZ_Company_Data::reset();
$F = ZDZ_Core_Crypto::FIXED;
$P = ZDZ_Core_Crypto::PAIR;
$hidden = array(
	'the key'                   => 'poe-made-up-key/0123456789',
	'a whole setting, locked'   => ZDZ_Core_Crypto::encode( 'made-up whole', $P ),
	'deep in a setting, locked' => ZDZ_Core_Crypto::encode( 'made-up deep one', $F ),
	'a vault mark'              => 'v1s:' . base64_encode( random_bytes( 60 ) ),
	'another vault mark'        => 'c1s:gcZ32xqKGWVfrYukMtYJMQ/RX2/2/RgRF6DWGtTr14GTGOABWc/tPcfPu663G6xY/oRvTYCwCXYz6QiR', // no long run without a slash, and JSON writes each as "\/"
	'the app key\'s mark'       => 'zdzk1:0a1b2c3d:' . base64_encode( random_bytes( 48 ) ),
	'a sealed code'             => 'v1:' . base64_encode( random_bytes( 48 ) ),
	'locked in a cell'          => ZDZ_Core_Crypto::encode( 'made-up cell', $P ),
	'locked in a sentence'      => ZDZ_Core_Crypto::encode( 'made-up sentence', $F ),
	'a trail'                   => '[[1.23456,2.34567,1700000000]]',
	'a private note'            => 'only for me: buy a present',
	'a person\'s own tag'       => 'my own tag',
	'a sign-in code'            => 'made-up-code-hash',
	'a reset link'              => 'made-up-reset',
	'an unnamed token'          => 'made-up-api-token',
	'a wrapped key'             => base64_encode( str_repeat( 'wrapped!', 9 ) ),
	'a line of the queue'       => 'on its way',
	'a test visit'              => 'tried out by Robin',
	'who came to it'            => 'Robin the tester',
	'where they sat'            => 'the seat tried out',
	'a test card'               => 'a card tried out',
	'a hidden client secret'    => 'made-up-client-secret',
);
$up = $a->url . '/wp-content/uploads';
update_option( 'zdz_core_poe_api_key', ZDZ_Core_Crypto::encode( $hidden['the key'], $F ) );
update_option( 'zbx_words', $hidden['a whole setting, locked'] );
update_option( 'zbx_settings', array( 'color' => 'blue', 'client_id' => 1001, 'deep' => array( 'x' => $hidden['deep in a setting, locked'], 'client_secret' => $hidden['a hidden client secret'], 'logo' => $up . '/2026/11/logo.png' ) ), false );
update_option( 'zbx_marks', array( $hidden['a vault mark'], $hidden['the app key\'s mark'], 'word' ) );
update_option( 'zbx_private_key', array( 'v' => 1, 'w' => $hidden['a wrapped key'], 'fp' => 'aaaa' ) );
update_option( 'zbx_cursor', '777' );
update_option( 'zbx_db_version', '1.0' );
update_option( 'zbx_looked', 'yes' );
update_option( 'siteurl', $a->url );
update_option( 'blogname', 'Example Co' );
for ( $i = 1; $i <= 1203; $i++ ) {
	$a->add( 'zbx_boxes', array( 'id' => $i, 'job_key' => 'job-' . $i, 'words' => 'box ' . $i, 'n' => $i ) );
}
$a->add( 'zbx_boxes',
	array( 'id' => 2001, 'job_key' => 'job-2001', 'words' => $hidden['locked in a cell'], 'n' => 1 ),
	array( 'id' => 2002, 'job_key' => 'job-2002', 'words' => 'the key is ' . $hidden['the key'] . ', keep it', 'n' => 1 ),
	array( 'id' => 2003, 'job_key' => 'job-2003', 'words' => '{"a":"' . str_replace( '/', '\/', $hidden['another vault mark'] ) . '","b":"kept"}', 'n' => 1 ),
	array( 'id' => 2004, 'job_key' => 'job-2004', 'words' => 'pasted:' . $hidden['locked in a sentence'] . ' and more', 'n' => 1 ),
	array( 'id' => 2005, 'job_key' => 'job-2005', 'words' => serialize( array( 'at' => $up . '/2026/11/list.pdf', 'code' => $hidden['a sealed code'], 'n' => 3 ) ), 'n' => 1 ),
	array( 'id' => 2006, 'job_key' => 'job-2006', 'words' => 'a1:' . base64_encode( str_repeat( 'business key', 4 ) ), 'n' => 1 )
);
$a->add( 'zbx_walks', array( 'id' => 1, 'token' => 'customer-link', 'api_token' => $hidden['an unnamed token'], 'photo' => $up . '/2026/11/walk%201.png', 'track_json' => $hidden['a trail'], 'at' => '2026-11-01 10:00:00' ) );
$a->add( 'zbx_places', array( 'project_id' => '01HZX3V8J9QW2N4R6T8Y0B1C2D', 'place' => 'Springfield' ), array( 'project_id' => '007', 'place' => 'Northtown' ) );
$a->add( 'zbx_notes', array( 'id' => 1, 'share' => 'me', 'body' => $hidden['a private note'] ), array( 'id' => 2, 'share' => 'team', 'body' => 'bring the ladder' ) );
$a->add( 'zbx_tags', array( 'id' => 1, 'scope' => 'global', 'name' => 'urgent' ), array( 'id' => 2, 'scope' => 'user', 'name' => $hidden['a person\'s own tag'] ) );
$a->add( 'zbx_visits', array( 'id' => 1, 'pv_test' => 0, 'what' => 'measure' ), array( 'id' => 2, 'pv_test' => 7, 'what' => $hidden['a test visit'] ), array( 'id' => 3, 'pv_test' => null, 'what' => 'install' ) );
$a->add( 'zbx_guests', array( 'id' => 1, 'visit_id' => 1, 'name' => 'Casey' ), array( 'id' => 2, 'visit_id' => 2, 'name' => $hidden['who came to it'] ), array( 'id' => 3, 'visit_id' => null, 'name' => 'Quinn' ) );
$a->add( 'zbx_seats', array( 'id' => 1, 'guest_id' => 1, 'word' => 'left' ), array( 'id' => 2, 'guest_id' => 2, 'word' => $hidden['where they sat'] ) );
$a->add( 'zbx_line', array( 'id' => 1, 'what' => $hidden['a line of the queue'] ) );
$a->add( 'zbx_signed', array( 'id' => 1, 'paper' => 'see ' . $up . '/2026/11/list.pdf' ) );
$a->add( 'zbx_gone', array( 'id' => 1, 'word' => 'one' ), array( 'id' => 2, 'word' => 'two' ) );
$a->add( 'zbx_late', array( 'id' => 5, 'word' => 'late' ) );
$a->add( 'zqq_other', array( 'id' => 1 ) );
$a->add( 'users', array( 'ID' => 2, 'user_login' => 'sam', 'user_pass' => 'hash:sam', 'user_nicename' => 'sam', 'user_email' => 'sam@example.com', 'user_url' => '', 'user_registered' => '2026-01-01 00:00:00', 'user_activation_key' => '17:' . $hidden['a reset link'], 'user_status' => 0, 'display_name' => 'Sam' ) );
$a->roles[2]        = array( 'zdz_field' );
$a->meta['user'][2] = array( 'zdz_signin_codes' => array( $hidden['a sign-in code'] ), 'zbx_note' => array( 'said "yes" \\ then left', array( 'j' => '{"a":"b\/c"}' ) ), 'zdz_privacy_view' => array( '1' ), 'nickname' => array( 'Sam' ) );
$put                = static function ( string $path, string $body ) { wp_mkdir_p( dirname( $path ) ); file_put_contents( $path, $body ); };
foreach ( array( '2026/11/photo.png', '2026/11/photo-150x150.png', '2026/11/list.pdf', '2026/11/walk 1.png', '2026/11/logo.png', '2026/11/not-asked-for.pdf' ) as $f ) {
	$put( $a->dir . '/uploads/' . $f, "file $f" );
}
foreach ( array( 'one.pdf', 'deep/two.box', 'run.php', 'run.php.pdf', '.hidden.pdf', 'other.txt' ) as $f ) {
	$put( $a->dir . '/shelf/' . $f, "file $f" );
}
$a->add( 'posts',
	array( 'ID' => 10, 'post_author' => 2, 'post_date' => '2026-11-01 10:00:00', 'post_date_gmt' => '2026-11-01 10:00:00', 'post_title' => 'photo', 'post_excerpt' => '', 'post_status' => 'inherit', 'post_name' => 'photo', 'post_parent' => 0, 'post_mime_type' => 'image/png', 'guid' => $up . '/2026/11/photo.png', 'post_content' => '', 'post_type' => 'attachment', 'menu_order' => 0 ),
	array( 'ID' => 11, 'post_author' => 2, 'post_date' => '2026-11-01 10:00:00', 'post_date_gmt' => '2026-11-01 10:00:00', 'post_title' => 'Receipt 1001', 'post_excerpt' => '', 'post_status' => 'publish', 'post_name' => 'r', 'post_parent' => 0, 'post_mime_type' => '', 'guid' => '', 'post_content' => '', 'post_type' => 'zrcpt_receipt', 'menu_order' => 0 ),
	array( 'ID' => 12, 'post_author' => 2, 'post_date' => '2026-11-01 10:00:00', 'post_date_gmt' => '2026-11-01 10:00:00', 'post_title' => 'Receipt 1002', 'post_excerpt' => '', 'post_status' => 'publish', 'post_name' => 'r2', 'post_parent' => 0, 'post_mime_type' => '', 'guid' => '', 'post_content' => '', 'post_type' => 'zrcpt_receipt', 'menu_order' => 0 )
);
foreach ( array( 20 => array( 'zbx_card', 'card one' ), 21 => array( 'zbx_card', 'card two' ), 22 => array( 'zbx_card_test', $hidden['a test card'] ) ) as $id => $c ) {
	$a->add( 'posts', array( 'ID' => $id, 'post_type' => $c[0], 'post_title' => $c[1], 'post_status' => 'publish', 'post_date' => '2026-10-01 10:00:00', 'post_date_gmt' => '2026-10-01 17:00:00', 'post_modified' => '2026-10-05 10:00:00', 'post_modified_gmt' => '2026-10-05 17:00:00' ) );
}
$page               = '<img src="' . $up . '/2026/11/photo.png">';
$a->meta['post'][10] = array( '_wp_attached_file' => array( '2026/11/photo.png' ), '_wp_attachment_metadata' => array( array( 'file' => '2026/11/photo.png', 'sizes' => array( 'thumbnail' => array( 'file' => 'photo-150x150.png' ) ) ) ), '_zbx_box' => array( '7' ), '_zbx_api_token' => array( 'made-up-file-token' ), '_else' => array( 'x' ) );
$a->meta['post'][11] = array( '_page' => array( $page ), '_page_hash' => array( hash( 'sha256', $page ) ), '_share_token' => array( 'maple-river-stone' ), '_pay_token' => array( 'made-up-pay-token' ) );
$a->meta['post'][12] = array( '_page' => array( $page ), '_page_hash' => array( hash( 'sha256', 'as it was approved' ) ) );
$hidden['a file\'s token'] = 'made-up-file-token';
$hidden['a post\'s token'] = 'made-up-pay-token';

/* ------------------------------------------------------------------ the file */
echo "The file\n";
$a->asked = array();
$made     = fx( 'make_file' );
$file     = $tmp . '/file.zip';
rename( $made['path'], $file );
$zip = new ZipArchive();
$zip->open( $file );
$names = array();
$all   = '';
for ( $i = 0; $i < $zip->numFiles; $i++ ) {
	$names[] = $zip->getNameIndex( $i );
	$all    .= $zip->getFromIndex( $i ) . "\n";
}
sort( $names );
$bundle = json_decode( $zip->getFromName( 'zorderz-data.json' ), true );
$lines  = static function ( string $bare ) use ( $zip ) { return array_map( static function ( $l ) { return json_decode( $l, true ); }, array_filter( explode( "\n", (string) $zip->getFromName( "tables/$bare.jsonl" ) ) ) ); };
$found  = array();
foreach ( $hidden as $what => $v ) {
	foreach ( array( $v, str_replace( '/', '\/', $v ) ) as $x ) {
		if ( false !== strpos( $all, $x ) ) {
			$found[ $what ] = 1;
		}
	}
}
ok( array() === $found, count( $hidden ) . ' keys, locked values, private words and trails are nowhere in it', array_keys( $found ) );
ok( 'zorderz-data-old-example-com-' === substr( $made['name'], 0, 29 ) && '.zip' === substr( $made['name'], -4 ), 'it is named after the site' );
$boxes = $lines( 'zbx_boxes' );
ok( range( 1, 1203 ) === array_map( 'intval', array_slice( array_column( $boxes, 'id' ), 0, 1203 ) ) && 1209 === count( $boxes ), 'every row of a long table is in it once, in order', count( $boxes ) );
$reads = preg_grep( '/^SELECT \* FROM `wp_zbx_boxes`/', $a->asked );
ok( 3 === count( $reads ) && ! preg_grep( '/LIMIT 500$/', $reads, PREG_GREP_INVERT ), 'and it was read 500 rows at a time', array_values( $reads ) );
ok( 'job-7' === $boxes[6]['job_key'], 'what a row is found by ("job_key") is no key of a lock, and goes' );
$by = array_column( $boxes, 'words', 'id' );
ok( null === $by[2001] && 'the key is ' . ZDZ_Data_Portability::KEY_WORDS . ', keep it' === $by[2002] && '{"a":"","b":"kept"}' === $by[2003] && 'pasted: and more' === $by[2004], 'only the locked value and the key are taken out of a text, the rest stays readable', array_slice( $by, -6, null, true ) );
ok( array( 'at' => $up . '/2026/11/list.pdf', 'code' => '', 'n' => 3 ) === maybe_unserialize( $by[2005] ), 'a serialized cell still opens after something was taken out of it', $by[2005] );
ok( 0 === strpos( (string) $by[2006], 'a1:' ), 'what the business itself holds the key to goes as it is' );
$walk = $lines( 'zbx_walks' )[0];
ok( '' === $walk['track_json'] && '' === $walk['api_token'] && 'customer-link' === $walk['token'], 'a trail and a token go out empty; the link a customer has goes', $walk );
ok( array( '007', '01HZX3V8J9QW2N4R6T8Y0B1C2D' ) === array_column( $lines( 'zbx_places' ), 'project_id' ), 'a Project\'s number is text and stays as it is written' );
ok( array( '2' ) === array_column( $lines( 'zbx_notes' ), 'id' ) && array( 'urgent' ) === array_column( $lines( 'zbx_tags' ), 'name' ), 'rows an app holds back are not in it' );
ok( 'own' === ZDZ_Company_Data::held( 'zbx_notes' ) && 'test' === ZDZ_Company_Data::held( 'zbx_trials' ), 'what an app holds back by itself is a person\'s own, unless its list says that it is a test' );
ok( 1 === ( $bundle['left']['boxes']['own']['zbx_notes'] ?? 0 ) && 1 === ( $bundle['left']['boxes']['mail']['zbx_tags'] ?? 0 ) && in_array( 'zbx_notes (1 private rows)', $bundle['excluded']['items'], true ), 'and it says how many they were', $bundle['left']['boxes'] );
ok( array( '1', '3' ) === array_column( $lines( 'zbx_visits' ), 'id' ) && array( 'Casey', 'Quinn' ) === array_column( $lines( 'zbx_guests' ), 'name' ) && array( 'left' ) === array_column( $lines( 'zbx_seats' ), 'word' ), 'a test record stays, and so does everything that hangs on it' );
ok( array( 'zbx_visits' => 1, 'zbx_guests' => 1, 'zbx_seats' => 1, 'zbx_card_test' => 1 ) == ( $bundle['left']['boxes']['test'] ?? 0 ), 'and they are counted among what stayed', $bundle['left']['boxes']['test'] ?? 0 );
// an app that counts its own tests out, as the Schedule does, and one that cannot tell just now
$filters['zdz_export_table_count'] = static function ( $n, $bare ) {
	if ( 'zbx_seats' === $bare ) {
		throw new RuntimeException( 'not now' );
	}
	return 'zbx_visits' === $bare ? $n - 1 : $n;
};
$told = ZDZ_Data_Portability::manifest_counts();
unset( $filters['zdz_export_table_count'] );
ok( array( 2, 2, 1, 1, 1 ) === array( $told['tables']['zbx_visits'], $told['tables']['zbx_guests'], $told['tables']['zbx_seats'], $told['tables']['zbx_notes'] - 1, $told['tables']['zbx_tags'] ) && array( 'zrcpt_receipt' => 2, 'zbx_card' => 2 ) === $told['post_types'], 'the page that offers the file counts none of them either', array( $told['tables'], $told['post_types'] ) );
$cards = array_column( $bundle['post_types']['zbx_card'], null, 'ID' );
ok( array( '2025-01-01' ) === $cards[20]['meta']['_open_since'] && array( 'shut' ) === $cards[21]['meta']['_open_since'] && '2026-10-05 17:00:00' === $cards[20]['post_modified_gmt'], 'a record takes along what its app says of it, and when it was last changed', $cards[20] );
ok( ! in_array( 'tables/zbx_line.jsonl', $names, true ) && ! isset( $bundle['manifest']['tables']['zbx_line'] ) && ! isset( $bundle['manifest']['tables']['zqq_other'] ), 'a table that stays, or that no app knows, is not in it' );
ok( array( 'zqq_other' ) === ZDZ_Data_Portability::unknown_tables(), 'the page can name the table no app knows' );
$o = $bundle['options'];
ok( ! isset( $o['zbx_words'] ) && ! isset( $o['zdz_core_poe_api_key'] ) && ! isset( $o['zbx_cursor'] ) && ! isset( $o['zbx_db_version'] ) && ! isset( $o['siteurl'] ), 'no locked setting, no key, no mark of this one site, nothing of WordPress\' own', array_keys( $o ) );
ok( array( 'color' => 'blue', 'client_id' => 1001, 'deep' => array( 'x' => '', 'client_secret' => null, 'logo' => $up . '/2026/11/logo.png' ) ) === $o['zbx_settings'], 'a setting goes without what is locked inside it; a customer\'s number is no key', $o['zbx_settings'] );
ok( array( 'v' => 1, 'w' => 'left at the other site', 'fp' => 'aaaa' ) === $o['zbx_private_key'], 'a key\'s record goes without the key', $o['zbx_private_key'] );
ok( in_array( 'zbx_settings', $bundle['not_autoloaded'], true ) && ! in_array( 'zbx_marks', $bundle['not_autoloaded'], true ), 'it says which settings are only read when they are asked for' );
$sam = $bundle['users'][0];
ok( 'hash:sam' === $sam['user_pass'] && '' === $sam['user_activation_key'] && ! isset( $sam['meta']['zdz_signin_codes'] ) && array( '1' ) === $sam['meta']['zdz_privacy_view'], 'a person goes with their password and with what limits them, without a sign-in under way', $sam );
$photo = $bundle['attachments'][0]['meta'];
ok( '7' === $photo['_zbx_box'] && ! isset( $photo['_zbx_api_token'] ) && ! isset( $photo['_else'] ), 'a photo keeps the marks of its app', $photo );
ok( isset( $bundle['post_types']['zrcpt_receipt'][0]['meta']['_share_token'] ) && ! isset( $bundle['post_types']['zrcpt_receipt'][0]['meta']['_pay_token'] ), 'a token goes only where an app says that a customer has it' );
$want = array( 'files/boxes/shelf/deep/two.box', 'files/boxes/shelf/one.pdf', 'uploads/2026/11/list.pdf', 'uploads/2026/11/logo.png', 'uploads/2026/11/photo-150x150.png', 'uploads/2026/11/photo.png', 'uploads/2026/11/walk 1.png' );
ok( $want === array_values( preg_grep( '#^(?:files|uploads)/#', $names ) ), 'the media library, every file a row points to, and the app\'s own folder; no program, nothing hidden, nothing nobody points to', array_values( preg_grep( '#^(?:files|uploads)/#', $names ) ) );
ok( 1209 + 1 + 2 + 1 + 1 + 1 + 2 + 1 + ( 2 + 2 + 1 ) + 2 === $made['summary']['areas']['boxes']['rows'] && 2 === $made['summary']['areas']['boxes']['files'] && 1 === $made['summary']['people'] && 1 <= $made['summary']['keys'], 'the page can say what is in it, app by app', $made['summary']['areas'] );
ok( array() === array_filter( $temps, static function ( $t ) { return is_file( $t ); } ), 'no temporary file is left lying about' );

$a->fail_on = '`wp_zbx_boxes` WHERE `id` > 1000';
$temps      = array();
$why        = '';
try {
	fx( 'make_file' );
} catch ( RuntimeException $e ) {
	$why = $e->getMessage();
}
$a->fail_on = '';
ok( 'The table zbx_boxes could not be read to its end.' === $why, 'a table that cannot be read to its end makes no file: a short one would look whole', $why );
ok( array() === array_filter( $temps, static function ( $t ) { return is_file( $t ); } ), 'and leaves nothing behind either' );

/* ------------------------------------------------------------------ on the new site */
echo "On the new site\n";
$wpdb = $b;
update_option( 'zbx_looked', 'yes' );
$run  = static function ( string $path, bool $dry = false ) { return fx( 'import_file', $path, '.zip' === substr( $path, -4 ), $dry ); };
$was  = array( $b->rows( 'options' ), $b->rows( 'zbx_boxes' ), $b->rows( 'users' ), $b->rows( 'posts' ) );
$b->asked = array();
list( $notice, $r ) = $run( $file, true );
ok( 'success' === $notice['type'] && 1209 === $r['tables']['zbx_boxes'] && 1 === $r['users'] && 5 === $r['media_files'] && array( 'boxes' => 2 ) === $r['files'], 'the trial run counts what would come in', $r );
ok( $was === array( $b->rows( 'options' ), $b->rows( 'zbx_boxes' ), $b->rows( 'users' ), $b->rows( 'posts' ) ) && array() === $calls && ! is_dir( $b->dir . '/shelf' ) && array() === glob( $b->dir . '/uploads/*' ) && ! preg_grep( '/^(?:REPLACE|DELETE|INSERT|UPDATE)/', $b->asked ), 'and writes nothing' );
ok( ! in_array( 'zdz_company_data_imported', $GLOBALS['did'] ?? array(), true ), 'nor tells anybody that the data is in' );
list( $notice, $r ) = $run( $file );
ok( in_array( 'zdz_company_data_imported', $GLOBALS['did'] ?? array(), true ), 'once it is in, the parts of the platform that look at records once are told' );
$new = $b->url . '/wp-content/uploads';
ok( 1209 === count( $b->rows( 'zbx_boxes' ) ) && $r['tables']['zbx_boxes'] === 1209 && array() === $r['lost'] && array() === $r['short'] && array() === $r['errors'], 'every row is in', array( $r['lost'], $r['short'], $r['errors'] ) );
$by = array_column( $b->rows( 'zbx_boxes' ), 'words', 'id' );
ok( array( 'at' => $new . '/2026/11/list.pdf', 'code' => '', 'n' => 3 ) === maybe_unserialize( $by[2005] ), 'an address inside a serialized cell is the new site\'s, and the cell opens', $by[2005] );
ok( $new . '/2026/11/walk%201.png' === $b->rows( 'zbx_walks' )[0]['photo'] && $new . '/2026/11/logo.png' === get_option( 'zbx_settings' )['deep']['logo'], 'addresses in rows and settings are the new site\'s' );
ok( 'see ' . $up . '/2026/11/list.pdf' === $b->rows( 'zbx_signed' )[0]['paper'], 'a signed paper is left word for word' );
ok( array( '007', '01HZX3V8J9QW2N4R6T8Y0B1C2D' ) === array_column( $b->rows( 'zbx_places' ), 'project_id' ), 'a Project keeps its number' );
ok( array( 'zbx_gone' => 2 ) === $r['missing'], 'rows this site has no table for are counted, not dropped in silence', $r['missing'] );
ok( array( 'before:0', 'make' ) === array_intersect( array( 'before:0', 'make' ), $calls ) && 2 === count( $calls ) && 'late' === ( $b->rows( 'zbx_late' )[0]['word'] ?? '' ), 'a table an app makes late is made; what must happen before the first row does, once', $calls );
ok( false === get_option( 'zbx_looked', false ), 'a mark that says "looked at" is taken off, so that the app looks at the new rows' );
ok( array( 'v' => 1, 'w' => 'left at the other site', 'fp' => 'aaaa' ) === get_option( 'zbx_private_key' ), 'the key\'s record came along' );
ok( 'off' === array_column( $b->rows( 'options' ), 'autoload', 'option_name' )['zbx_settings'] && 'on' === array_column( $b->rows( 'options' ), 'autoload', 'option_name' )['zbx_marks'], 'a setting read only when asked for stays one' );
ok( array( 'zbx_note' => array( 'said "yes" \\ then left', array( 'j' => '{"a":"b\/c"}' ) ), 'zdz_privacy_view' => array( '1' ), 'nickname' => array( 'Sam' ) ) === $b->meta['user'][2] && array( 'zdz_field' ) === $b->roles[2], 'a person is there with their role, and every backslash of their words', $b->meta['user'][2] );
ok( 'file 2026/11/photo.png' === file_get_contents( $b->dir . '/uploads/2026/11/photo.png' ) && 'file one.pdf' === file_get_contents( $b->dir . '/shelf/one.pdf' ) && 'file deep/two.box' === file_get_contents( $b->dir . '/shelf/deep/two.box' ) && is_file( $b->dir . '/shelf/.htaccess' ), 'the files are in their places, and a new folder of an app is shut' );
$page_new = str_replace( $up, $new, $page );
ok( $page_new === $b->meta['post'][11]['_page'][0] && hash( 'sha256', $page_new ) === $b->meta['post'][11]['_page_hash'][0], 'an approved page with a new address is still the approved one' );
ok( hash( 'sha256', 'as it was approved' ) === $b->meta['post'][12]['_page_hash'][0], 'one that was changed after its approval is not made good' );
$cards = array_column( $b->rows( 'posts' ), null, 'ID' );
ok( '2026-10-05 17:00:00' === $cards[20]['post_modified_gmt'] && array( '2025-01-01' ) === $b->meta['post'][20]['_open_since'] && ! isset( $cards[22] ), 'a record is as old as it was, and has its app\'s word with it', $cards[20] );
$again = $run( $file );
ok( 1209 === count( $b->rows( 'zbx_boxes' ) ) && array( 'zbx_private_key' ) === $again[1]['kept'], 'reading it in twice changes nothing; a key\'s record this site has is not touched', $again[1]['kept'] );

/* ------------------------------------------------------------------ what a crafted file tries */
echo "A crafted file\n";
$craft = static function ( array $b, array $more = array() ) use ( $tmp ) {
	static $n = 0;
	$path = $tmp . '/craft' . ++$n . '.zip';
	$z    = new ZipArchive();
	$z->open( $path, ZipArchive::CREATE );
	$z->addFromString( 'zorderz-data.json', json_encode( $b ) );
	foreach ( $more as $name => $body ) {
		$z->addFromString( $name, $body );
	}
	$z->close();
	return $path;
};
$head  = array( 'zorderz_data_bundle' => array( 'format_version' => 2, 'source_url' => 'https://old.example.com', 'uploads_dir' => '/', 'folders' => array( 'boxes/shelf' => '/var' ) ) );
$other = 'v1s:' . base64_encode( random_bytes( 60 ) );
$r     = $run( $craft( $head + array(
	'options'     => array( 'siteurl' => 'https://bad.example.com', 'default_role' => 'administrator', 'zbx_db_version' => '9', 'zbx_cursor' => '1', 'zdz_core_poe_api_key' => 'theirs', 'zbx_words' => $other, 'zbx_fine' => array( 'a' => $other, 'b' => '/var/log and /x' ) ),
	'wp_settings' => array( 'siteurl' => 'https://bad.example.com' ),
	'users'       => array( array( 'ID' => 3, 'user_login' => 'riley', 'user_pass' => 'hash:r', 'user_activation_key' => 'open', 'roles' => array( 'zdz_field' ), 'meta' => array( 'zdz_signin_codes' => array( 'x' ), 'session_tokens' => array( 'x' ), 'zdz_privacy_view_level' => array( 'all' ) ) ) ),
	'attachments' => array( array( 'ID' => 30, 'meta' => array( '_wp_attached_file' => '../../wp-config.php' ) ), array( 'ID' => 31, 'post_title' => 'fine', 'meta' => array( '_wp_attached_file' => '2026/11/ok.png', '_wp_attachment_metadata' => array( 'file' => '2026/11/ok.png', 'sizes' => array( 'a' => array( 'file' => '../../../wp-config.php' ), 'b' => array( 'file' => 'ok-1.png' ) ) ), '_edit_lock' => 'x' ) ) ),
	'post_types'  => array( 'page' => array( array( 'ID' => 40, 'post_title' => 'x' ) ), 'zbx_card_test' => array( array( 'ID' => 41, 'post_title' => 'x' ) ) ),
	'manifest'    => array( 'tables' => array( 'zbx_boxes' => 9 ) ),
), array(
	'tables/zbx_boxes.jsonl'          => '{"id":"3001","job_key":"job-3001","words":"' . $other . '","n":"1","no_such_column":"x"}' . "\nnot a line\n" . '{"id":"3002","job_key":"job-3002","words":["a","list"],"n":"2"}' . "\n",
	'tables/users.jsonl'              => '{"ID":"1","user_login":"x"}' . "\n",
	'tables/zbx_line.jsonl'           => '{"id":"9","what":"x"}' . "\n",
	'tables/zbx_walks.jsonl'          => '{"id":"9","token":"t","api_token":"theirs","photo":"","track_json":"[[1,2]]","at":"2026-01-01 00:00:00"}' . "\n",
	'tables/zbx_tags.jsonl'           => '{"id":"9","scope":"user","name":"theirs"}' . "\n",
	'uploads/2026/11/ok.png'          => 'ok',
	'uploads/shell.php'               => 'x',
	'uploads/../out.png'              => 'x',
	'files/boxes/shelf/ok.pdf'        => 'ok',
	'files/boxes/shelf/shell.php'     => 'x',
	'files/boxes/shelf/shell.php.pdf' => 'x',
	'files/boxes/shelf/../../out.pdf' => 'x',
	'files/boxes/shelf/.htaccess.pdf' => 'x',
	'files/nobody/shelf/one.pdf'      => 'x',
) ) )[1];
ok( 'https://bad.example.com' !== get_option( 'siteurl', '' ) && false === get_option( 'default_role', false ) && false === get_option( 'zbx_db_version', false ) && false === get_option( 'zbx_cursor', false ) && false === get_option( 'zdz_core_poe_api_key', false ), 'no setting of WordPress, no version mark, no key is written', $r['skipped'] );
ok( false === get_option( 'zbx_words', false ) && array( 'a' => '', 'b' => '/var/log and /x' ) === get_option( 'zbx_fine' ), 'a value another site locked is refused; a folder as common as "/var" is no address to change', get_option( 'zbx_fine' ) );
$by = array_column( $b->rows( 'zbx_boxes' ), 'words', 'id' );
ok( null === $by[3001] && null === $by[3002] && 4 === $r['refused'], 'so is one in a row, and a list where a text belongs', array( $by[3001] ?? '?', $r['refused'] ) );
ok( array( 'zbx_boxes' => 1 ) === $r['lost'] && array( 'zbx_boxes' => 6 ) === $r['short'], 'a damaged line and rows that are missing from the file are told', array( $r['lost'], $r['short'] ) );
ok( ! array_filter( $b->rows( 'users' ), static function ( $u ) { return 'x' === $u['user_login']; } ) && array() === $b->rows( 'zbx_line' ) && 1 === count( $b->rows( 'zbx_tags' ) ), 'no row reaches a table of WordPress, one that stays, or one of a person\'s own' );
$w = array_column( $b->rows( 'zbx_walks' ), null, 'id' )[9];
ok( '' === $w['api_token'] && '' === $w['track_json'] && 't' === $w['token'], 'a column that stays is written empty', $w );
$u = array_column( $b->rows( 'users' ), null, 'ID' )[3];
ok( '' === $u['user_activation_key'] && array() === ( $b->meta['user'][3] ?? array() ), 'nobody comes in with a sign-in, a session or a higher level', $b->meta['user'][3] ?? array() );
ok( ! isset( $b->meta['post'][30] ) && array( '_wp_attached_file' => array( '2026/11/ok.png' ), '_wp_attachment_metadata' => array( array( 'file' => '2026/11/ok.png', 'sizes' => array( 'b' => array( 'file' => 'ok-1.png' ) ) ) ) ) === $b->meta['post'][31], 'no attachment points out of the uploads', $b->meta['post'][31] ?? null );
ok( is_file( $b->dir . '/shelf/ok.pdf' ) && is_file( $b->dir . '/uploads/2026/11/ok.png' ) && ! is_file( $b->dir . '/uploads/shell.php' ) && ! is_file( $b->dir . '/shelf/shell.php' ) && ! is_file( $b->dir . '/shelf/shell.php.pdf' ) && ! is_file( $b->dir . '/shelf/.htaccess.pdf' ) && ! is_file( $b->dir . '/out.pdf' ) && ! is_file( $b->dir . '/out.png' ) && ! is_file( dirname( $b->dir ) . '/out.pdf' ), 'no program, nothing hidden and no path out of a folder is written' );
ok( array( 'boxes' => 4, 'nobody' => 1 ) === $r['files_left'], 'and the files left over are counted', $r['files_left'] );
ok( ! array_filter( $b->rows( 'posts' ), static function ( $p ) { return in_array( $p['post_type'], array( 'page', 'zbx_card_test' ), true ); } ), 'no page of WordPress is written, and no record of a kind that stays' );

/* ------------------------------------------------------------------ a number that something else has */
echo "A number that is taken\n";
$b->add( 'posts', array( 'ID' => 60, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'The owner\'s page' ) );
$b->add( 'posts', array( 'ID' => 61, 'post_type' => 'post', 'post_status' => 'auto-draft', 'post_title' => 'Auto Draft' ) );
$b->add( 'posts', array( 'ID' => 62, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Begun' ) );
$photo = static function ( $id ) { return array( 'ID' => $id, 'post_title' => 'photo ' . $id, 'meta' => array( '_wp_attached_file' => '2026/11/' . $id . '.png' ) ); };
$file  = $craft( $head + array( 'attachments' => array( $photo( 60 ), $photo( 61 ), $photo( 63 ) ), 'post_types' => array( 'zbx_card' => array( array( 'ID' => 62, 'post_title' => 'a card' ) ) ) ) );
$kinds = static function () use ( $b ) { return array_intersect_key( array_column( $b->rows( 'posts' ), 'post_type', 'ID' ), array( 60 => 1, 61 => 1, 62 => 1, 63 => 1 ) ); };
$before = $kinds();
$trial  = $run( $file, true )[1];
ok( $before === $kinds(), 'a trial run moves nothing', $kinds() );
$r = $run( $file )[1];
ok( array( 'attachment' => 1, 'zbx_card' => 1 ) === $r['taken'] && $r['taken'] === $trial['taken'] && 2 === $r['attachments'] && 2 === $trial['attachments'], 'what finds its number taken is counted, and a trial run counts the same', array( $r['taken'], $trial['taken'], $r['attachments'], $trial['attachments'] ) );
ok( array( 60 => 'page', 61 => 'attachment', 62 => 'page', 63 => 'attachment' ) === $kinds(), 'a page stays, also one that was only begun; an empty draft makes way', $kinds() );
ok( 0 === strpos( fx( 'say_taken', $r['taken'], false ), 'Left out, because a page or a post of this site already has their number: Media (1), zbx_card (1).' ) && 0 === strpos( fx( 'say_taken', $r['taken'], true ), 'Would be left out' ), 'and the page says so', fx( 'say_taken', $r['taken'], false ) );

/* ------------------------------------------------------------------ files of other versions */
echo "Other versions\n";
$words = $run( $craft( array( 'zorderz_data_bundle' => array( 'format_version' => 3 ) ) ) );
ok( 'error' === $words[0]['type'] && null === $words[1] && false !== strpos( $words[0]['msg'], 'newer version' ), 'a file of a newer version is refused, and says so', $words[0] );
$words = $run( $craft( array( 'x' => 1 ) ) );
ok( 'error' === $words[0]['type'] && null === $words[1], 'and a file that is something else' );
$c = new Fx_Site( 'https://third.example.com', $tmp . '/c', 'salt-c-' );
foreach ( array( 'zbx_boxes', 'zbx_walks' ) as $bare ) {
	$c->make( $bare, $tables[ $bare ] );
}
$c->make( 'zbx_homes', array( 'id' => 'bigint PRI', 'plot' => 'varchar(20) =' ) );
$wpdb = $c;
$json = $tmp . '/earlier.json';
file_put_contents( $json, json_encode( array(
	'zorderz_data_bundle' => array( 'format_version' => 1, 'zorderz_version' => '2.1.2', 'source_url' => 'https://old.example.com/' ),
	'options'             => array( 'zbx_settings' => array( 'logo' => 'https://old.example.com/wp-content/uploads/l.png', 'also' => 'http://old.example.com/wp-content/uploads-2/l.png' ) ),
	'tables'              => array(
		'zbx_boxes' => array( array( 'id' => '1', 'job_key' => 'job-1', 'words' => 'https:\/\/old.example.com\/wp-content\/uploads\/a.pdf', 'n' => null ), array( 'id' => '5', 'job_key' => 'job-5', 'words' => 'five', 'n' => '7' ), array( 'id' => '2', 'job_key' => null, 'words' => 'x', 'n' => '2' ) ),
		'zbx_walks' => array( array( 'id' => '1', 'token' => null, 'api_token' => null, 'photo' => 'http://old.example.com/wp-content/uploads/w.png', 'track_json' => '[[1,2]]', 'at' => '2026-01-01 00:00:00' ) ),
		'zbx_homes' => array( array( 'id' => '1', 'lot' => 'A-7' ), array( 'id' => '2', 'lot' => 'B-1', 'plot' => 'B-2' ), array( 'id' => '3' ) ),
	),
	'post_types'          => array( 'zbx_card' => array( array( 'ID' => 20, 'post_title' => 'card one', 'post_date' => '2026-10-01 10:00:00', 'post_date_gmt' => '2026-10-01 17:00:00', 'meta' => array() ) ) ),
) ) );
$r = $run( $json )[1];
ok( array( 'A-7', 'B-2', '' ) === array_column( $c->rows( 'zbx_homes' ), 'plot' ), 'a column under the name it had fills the one it is now', $c->rows( 'zbx_homes' ) );
$x = $c->rows( 'zbx_boxes' );
ok( '2.1.2' === $r['from_version'], 'whoever is told that the data is in is told of which version the site was', $r['from_version'] );
ok( true === $r['older'] && 2 === count( $x ) && '0' === $x[0]['n'] && 'https:\/\/third.example.com\/wp-content\/uploads\/a.pdf' === $x[0]['words'], 'a file of an earlier version comes in, a column it left empty with the column\'s own value', $x );
ok( '700' === $x[1]['n'] && '7' === array_column( $b->rows( 'zbx_boxes' ), 'n', 'id' )[7], 'a row of an earlier version is written the way this version keeps it, one of this version as it is', $x[1] );
ok( array( 'shut' ) === $c->meta['post'][20]['_open_since'] && '2026-10-01 17:00:00' === $c->rows( 'posts' )[0]['post_modified_gmt'], 'where such a file says nothing of a record, the safe word stands', $c->meta['post'][20] ?? null );
ok( array( 'zbx_boxes' => 1 ) === $r['lost'], 'a row that came without what it is found by is counted: two such rows would replace one another', $r['lost'] );
ok( 'https://third.example.com/wp-content/uploads/w.png' === $c->rows( 'zbx_walks' )[0]['photo'] && '' === $c->rows( 'zbx_walks' )[0]['track_json'] && '' === $c->rows( 'zbx_walks' )[0]['token'], 'its addresses are changed too, and what stays today stayed then', $c->rows( 'zbx_walks' ) );
ok( array( 'logo' => 'https://third.example.com/wp-content/uploads/l.png', 'also' => 'http://old.example.com/wp-content/uploads-2/l.png' ) === get_option( 'zbx_settings' ), 'an address that only begins like the uploads is left alone', get_option( 'zbx_settings' ) );

ok( array() === $raised, 'and PHP had nothing to complain about', $raised );
$zip->close();
echo $fail ? "$fail FAILED, $pass passed.\n" : "All $pass file assertions passed.\n";
exit( $fail ? 1 : 0 );
