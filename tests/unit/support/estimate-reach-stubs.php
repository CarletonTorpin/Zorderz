<?php
/**
 * Shared stand-ins for the tests of where an open estimate stands, and of the emails, texts and calls made from its row:
 * the follow-up tests' team and database (estimate-followup-stubs.php) with this app's newer columns and its drafts'
 * table, the classes as they ship, and a stand-in for the Ai that keeps what it was asked.
 *
 *   $GLOBALS['zdz_test_transients']  what set_transient() kept
 *   ZDZ_Test_Reach_Ai                ZEST_Reach_Words::$llm: answers in order, and every request in ->asked
 *
 * Not a test itself.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/estimate-followup-stubs.php';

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
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_create_nonce' ) ) {
	function wp_create_nonce( $a = -1 ) { return 'nonce'; }
}

$zdz_reach_root = dirname( __DIR__, 3 );
require_once $zdz_reach_root . '/zorderz/inc/class-zdz-business-profile.php';
foreach ( array( 'follow-clock', 'reach-words', 'reach', 'reach-ajax', 'follow-lines', 'accept-watch', 'client-index', 'contract-address' ) as $zdz_reach_f ) {
	require_once $zdz_reach_root . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_reach_f . '.php';
}
unset( $zdz_reach_root, $zdz_reach_f );

if ( ! class_exists( 'ZDZ_Test_Reach_Ai' ) ) {
	/** The Ai, for ZEST_Reach_Words::$llm: gives its answers in order (the last one again when they run out). */
	final class ZDZ_Test_Reach_Ai {
		/** @var array each: { subject, body }, a WP_Error, or a whole router answer */
		public $answers = array();
		/** @var array[] every request: [ role, request, ctx ] */
		public $asked = array();

		public function __construct( ...$answers ) {
			$this->answers = $answers;
		}

		public function __invoke( $role, $request, $ctx ) {
			$this->asked[] = array( $role, $request, $ctx );
			$a             = count( $this->answers ) > 1 ? array_shift( $this->answers ) : ( $this->answers[0] ?? null );
			return is_array( $a ) && ! isset( $a['json'] ) && ! isset( $a['text'] ) ? array( 'json' => $a, 'text' => '', 'model' => 'example-model' ) : $a;
		}

		/** What the Ai was told on ask $i: the rules, then the one message. */
		public function told( int $i = 0 ): string {
			$r = $this->asked[ $i ][1];
			return $r['system_prefix'] . "\n" . $r['system'] . "\n" . $r['messages'][0]['content'];
		}
	}
}

if ( ! function_exists( 'zdz_test_reach_people' ) ) {
	/** The team (id => [ role, code ]) over a fresh database, with the follow-up rhythm switched on. */
	function zdz_test_reach_people( array $people ): ZDZ_Test_EstFu_DB {
		$db = zdz_test_estfu_people( $people );
		$db->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN billing_status INTEGER DEFAULT 1' );
		$db->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN billing_status_at TEXT' );
		$db->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN accepted_by INTEGER DEFAULT 0' );
		$db->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN accepted_source TEXT DEFAULT \'\'' );
		$db->query( 'CREATE TABLE wp_zest_reach ( id INTEGER PRIMARY KEY AUTOINCREMENT, estimate_id INTEGER DEFAULT 0, user_id INTEGER DEFAULT 0, kind TEXT DEFAULT \'\', stage TEXT DEFAULT \'\','
			. ' state TEXT DEFAULT \'failed\', first_name TEXT DEFAULT \'\', subject TEXT DEFAULT \'\', body TEXT NOT NULL, ai_subject TEXT DEFAULT \'\', ai_body TEXT NOT NULL, close_to INTEGER DEFAULT 0,'
			. ' to_addr TEXT DEFAULT \'\', edited INTEGER DEFAULT 0, model TEXT DEFAULT \'\', created_at TEXT, sent_at TEXT )' );
		$db->query( 'CREATE TABLE ' . ZEST_Client_Index::table() . ' ( client_id INTEGER PRIMARY KEY, fname TEXT DEFAULT \'\', lname TEXT DEFAULT \'\', email TEXT DEFAULT \'\', mob_phone TEXT DEFAULT \'\', home_phone TEXT DEFAULT \'\', bus_phone TEXT DEFAULT \'\', p_street2 TEXT DEFAULT \'\' )' );
		$GLOBALS['zdz_test_options'] = array(
			'zest_db_version'      => ZEST_DB::DB_VERSION,
			'zest_follow_rhythm'   => array( 'enabled' => true ),
			'zdz_business_profile' => array( 'identity' => array( 'trading_name' => 'Example Co', 'industry' => 'field service' ), 'contact' => array( 'address' => array( 'locality' => 'Springfield', 'country' => 'US' ) ) ),
		);
		$GLOBALS['zdz_test_transients'] = array();
		// The Ai's deadline counts from the request's start: here each test is a request of its own.
		$GLOBALS['zdz_test_reach_started'] = $GLOBALS['zdz_test_reach_started'] ?? ( $_SERVER['REQUEST_TIME_FLOAT'] ?? null );
		$_SERVER['REQUEST_TIME_FLOAT']     = microtime( true );
		zdz_test_reach_flush();
		return $db;
	}

	function zdz_test_reach_flush(): void {
		ZEST_Follow_Clock::reset();
		ZDZ_Business_Profile::flush();
		ZEST_Reach_Words::$llm     = null;
		ZEST_Reach_Words::$invoker = null;
		ZEST_Reach_Words::$clock   = null;
		ZEST_Reach::$now           = null;
	}

	function zdz_test_reach_teardown(): void {
		if ( isset( $GLOBALS['zdz_test_reach_started'] ) ) {
			$_SERVER['REQUEST_TIME_FLOAT'] = $GLOBALS['zdz_test_reach_started'];
		}
		unset( $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_doing'], $GLOBALS['zdz_test_reach_started'] );
		zdz_test_estfu_teardown();
		zdz_test_reach_flush();
	}

	/** The UTC time $days days (and $minutes minutes) ago, as the tables keep it. */
	function zdz_test_reach_ago( int $days, int $minutes = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 - $minutes * 60 );
	}
}
