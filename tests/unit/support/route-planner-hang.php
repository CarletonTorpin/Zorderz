<?php
/**
 * The Route Planner's small site (route-planner-logs.php) with what a door-hanger sentence, its ranking and the gate codes need:
 * the codes, sends, options and vault tables, a business with places, products and a mix of its own, and registry verbs that
 * a test answers itself.
 *
 * Every double carries the prefix ZDZ_Test_Rph_.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/route-planner-logs.php';
if ( ! defined( 'ZRP_TESTING' ) ) {
	define( 'ZRP_TESTING', true ); // a walker's routes of the day are read again each time, not once a request
}
if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'checked' ) ) {
	function checked( $a, $b = true, $echo = true ) { $r = (string) $a === (string) $b ? " checked='checked'" : ''; if ( $echo ) { echo $r; } return $r; }
}
if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $min = 0, $max = 0 ) { return random_int( (int) $min, (int) $max ); }
}
if ( ! function_exists( 'rest_sanitize_boolean' ) ) {
	function rest_sanitize_boolean( $v ) { return is_string( $v ) ? ! in_array( strtolower( $v ), array( 'false', '0', '' ), true ) : (bool) $v; }
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $len = 12, $special = true, $extra = false ) { return substr( str_repeat( md5( (string) mt_rand() ), 3 ), 0, (int) $len ); }
}
if ( ! function_exists( 'map_deep' ) ) {
	function map_deep( $v, $cb ) { return is_array( $v ) ? array_map( function ( $x ) use ( $cb ) { return map_deep( $x, $cb ); }, $v ) : call_user_func( $cb, $v ); }
}
if ( ! function_exists( 'check_admin_referer' ) ) {
	/** WordPress ends the request when the form's token is not its own. */
	function check_admin_referer( $action = -1, $arg = '_wpnonce' ) {
		if ( 'token-for-' . $action !== ( $_REQUEST[ $arg ] ?? '' ) ) {
			throw new RuntimeException( 'not this form' );
		}
		return 1;
	}
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-rph-no-theme'; }
}

/** The logs' database, with this part's tables made from the classes' own text, and MySQL's words put as SQLite writes them. */
class ZDZ_Test_Rph_DB extends ZDZ_Test_Rpl_DB {

	public function __construct( $root ) {
		parent::__construct( $root );
		$app = $root . '/zorderz-apps/apps/route-planner/includes/';
		foreach ( array( array( $app . 'class-zrp-codes.php', 't_codes', 'zrp_codes' ), array( $app . 'class-zrp-codes.php', 't_views', 'zrp_code_views' ), array( $app . 'class-zrp-plan.php', 't_sends', 'zrp_sends' ) ) as $t ) {
			if ( ! preg_match( '/self::' . $t[1] . '\(\) \. " \((.*?)\n\t*\) /s', (string) file_get_contents( $t[0] ), $m ) ) {
				throw new RuntimeException( 'no table text for ' . $t[1] );
			}
			$this->make( $t[2], $m[1] );
		}
		$vault = (string) file_get_contents( $root . '/zorderz/inc/class-zdz-sealed.php' );
		foreach ( array( 't_sealed' => 'zdz_sealed', 't_views' => 'zdz_sealed_views' ) as $fn => $name ) {
			preg_match( '/self::' . $fn . '\(\) \. "` \((.*?)\n\t*\) \$c"/s', $vault, $m );
			$this->make( $name, str_replace( '`', '', $m[1] ) );
		}
		$this->elsewhere( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT)' );
	}

	private function make( $name, $text ) {
		$cols = array();
		foreach ( preg_split( '/,\s*\n/', trim( $text ) ) as $line ) {
			$line = trim( $line );
			if ( ! preg_match( '/^(PRIMARY|UNIQUE|KEY)\b/', $line ) ) {
				$cols[] = false !== strpos( $line, 'AUTO_INCREMENT' ) ? 'id INTEGER PRIMARY KEY AUTOINCREMENT' : str_replace( ' unsigned', '', $line );
			}
		}
		$this->elsewhere( 'CREATE TABLE wp_' . $name . ' (' . implode( ', ', $cols ) . ')' );
	}

	public function query( $sql ) {
		if ( preg_match( '/^SHOW COLUMNS FROM (\w+) LIKE \'(\w+)\'/', $sql, $m ) ) {
			$sql = "SELECT name FROM pragma_table_info('{$m[1]}') WHERE name = '{$m[2]}'";
		} elseif ( preg_match( '/^SHOW TABLES LIKE \'([\w\\\\]+)\'/', $sql, $m ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . str_replace( '\\', '', $m[1] ) . "'";
		}
		return parent::query( preg_replace( '/^\s*INSERT IGNORE\s/i', 'INSERT OR IGNORE ', $sql ) );
	}

	/** Every row of a table, as text, for a test that looks for something that must not be there. */
	public function dump( $table ) { return (string) json_encode( $this->get_results( 'SELECT * FROM wp_' . $table, ARRAY_A ) ); }
}

/** A business that hangs door hangers: its places, its products, its mix. Core ships none of these. */
class ZDZ_Test_Rph {

	const OWNER  = ZDZ_Test_Rpl::OWNER;
	const ANN    = ZDZ_Test_Rpl::ANN;
	const BO     = ZDZ_Test_Rpl::BO;
	const DEVICE = ZDZ_Test_Rpl::DEVICE;
	const PV     = ZDZ_Test_Rpl::PV;

	/** The day the sentences are said on: a Wednesday. */
	const TODAY = '2026-01-07';

	const PRODUCTS = array(
		'storm_lamps' => array( 'label' => 'Storm lamps', 'words' => array( 'storm lamps', 'storm lights', 'winter lamps' ), 'charts' => 'storm' ),
		'mailboxes'       => array( 'label' => 'Mailboxes', 'words' => array( 'mailboxes', 'mailbox' ), 'charts' => 'mailbox' ),
		'garden_benches' => array( 'label' => 'Garden benches', 'words' => array( 'garden benches' ), 'charts' => '' ),
	);

	const WEIGHTS = array(
		'default' => array( 'owners' => 0.8, 'single_family' => 0.6, 'few_customers' => 0.5, 'not_hung' => 0.4, 'hazard_zone' => 0 ),
		'storm'   => array( 'older_homes' => 0.9, 'few_customers' => 0, 'product_nearby' => 0.3 ),
	);

	public static function open( $at = '2026-01-07 16:00:00' ) {
		ZDZ_Test_Rpl::open( $at );
		$GLOBALS['wpdb'] = new ZDZ_Test_Rph_DB( dirname( __DIR__, 3 ) );
		$o               = &$GLOBALS['zdz_test_options'];
		$o['zrp_db_version']                   = ZRP_DB_VERSION;
		$o[ ZDZ_Sealed::SCHEMA_OPT ]           = ZDZ_Sealed::SCHEMA;
		$o['zrp_hang_products']                = self::PRODUCTS;
		$o['zrp_hang_weights']                 = self::WEIGHTS;
		$o['zrp_jurisdictions']                = array();
		foreach ( array( 'Port Marlow', 'Northtown', 'Fort May', 'Fort May Heights', 'Maple Falls', 'Exampleton' ) as $i => $name ) {
			$o['zrp_jurisdictions'][ 'P' . $i ] = array( 'name' => $name, 'search' => 'Town of ' . $name );
		}
		ZDZ_Sealed::reset_state();
		self::verbs( array() );
	}

	public static function close() {
		ZDZ_Sealed::reset_state();
		ZDZ_Test_Rpl::close();
	}

	/**
	 * Registry verbs a test answers itself: verb => a function of the arguments. This app's own gate verb is there as the app
	 * registers it. $asked gets each call, in order: [ verb, arguments ].
	 */
	public static function verbs( array $answers, array &$asked = null ) {
		$asked = array();
		$caps  = ZRP_Hang::verbs( array() );
		foreach ( $answers as $verb => $fn ) {
			$caps[ $verb ] = array( 'verb' => $verb, 'tier' => 'viewer', 'side_effect' => false, 'needs_app' => false, 'callback' => function ( $args ) use ( $verb, $fn, &$asked ) {
				$asked[] = array( $verb, $args );
				return $fn( $args );
			} );
		}
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', function ( $all ) use ( $caps ) { return $caps; } );
		ZDZ_Capabilities::flush();
	}

	/** A code on file, written $days ago; its row id. */
	public static function code( $street_key, $zip, array $more = array() ) {
		$days = $more['days'] ?? 1;
		unset( $more['days'] );
		$GLOBALS['wpdb']->insert( 'wp_zrp_codes', $more + array( 'label' => 'Front gate', 'kind' => 'gate', 'street' => ucwords( $street_key ), 'street_key' => $street_key, 'zip' => $zip, 'sealed' => '', 'digits' => 4, 'source' => 'typed',
			'vault_id' => 0, 'created_by' => self::ANN, 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $days * 86400 ), 'fp' => '' ) );
		return $GLOBALS['wpdb']->insert_id;
	}

	/** What the reader makes of a sentence, for people it may name. */
	public static function read( $text, array $ctx = array() ) { return ZRP_Hang_Ask::read( $text, self::TODAY, $ctx + array( 'day_first' => false ) ); }

	/** The Plan tab's answer to a sentence, for the person signed in. */
	public static function answer( $text, array $zones = array(), $cut = false ) {
		return ZRP_Hang::answer( get_current_user_id(), $text, self::TODAY, array( 'what' => 'hangers', 'where' => array( 'kind' => '', 'text' => '' ) ), $zones, $cut )['plan'];
	}

	public static function post( $cb, array $params = array() ) {
		$r = call_user_func( $cb, new WP_REST_Request( $params ) );
		return is_wp_error( $r ) ? $r : $r->get_data();
	}
}

foreach ( array( 'hierarchy', 'sealed', 'ask-phrases', 'identity-pack' ) as $zdz_rph_part ) {
	require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-' . $zdz_rph_part . '.php';
}
unset( $zdz_rph_part );
require_once dirname( __DIR__, 3 ) . '/zorderz-apps/apps/doorhangers/app.php';
