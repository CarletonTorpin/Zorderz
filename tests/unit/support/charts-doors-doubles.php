<?php
/**
 * Stand-ins for the tests of Charts' narrow doors: the few WordPress functions they touch (guarded, on the same globals
 * the other suites use), a hub that keeps every call it gets, and an audit table that keeps every row.
 *
 * Invented data only.
 *
 * @package Zorderz\Tests
 */

foreach ( array( 'ZCH_WEB_PARTY' => 'zorderz-site', 'ZCH_HUB_PARTY' => 'charts-hub', 'ZDZ_REST_NS' => 'zorderz/v1', 'ZCH_APP_ID' => 'charts', 'ZCH_OPTION' => 'zch_settings', 'ZCH_TABLE_AUDIT' => 'zch_audit', 'ZCH_SLUG' => 'zorderz-charts', 'ZCH_REST_BASE' => '/charts' ) as $zdz_test_doors_k => $zdz_test_doors_v ) {
	if ( ! defined( $zdz_test_doors_k ) ) {
		define( $zdz_test_doors_k, $zdz_test_doors_v );
	}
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
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return (int) ( $GLOBALS['zdz_test_current_user'] ?? 0 ); }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) { return gmdate( (string) $format, null === $timestamp ? time() : (int) $timestamp ); }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook, $cb = false ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
if ( ! function_exists( 'wp_doing_ajax' ) ) {
	function wp_doing_ajax() { return (bool) apply_filters( 'wp_doing_ajax', defined( 'DOING_AJAX' ) && DOING_AJAX ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}

$zdz_test_doors_dir = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/charts/includes/';
foreach ( array( 'envelope', 'config', 'access', 'hub-client', 'store', 'door', 'notes', 'photos', 'pv', 'see', 'gates', 'walk', 'agg-shape', 'agg' ) as $zdz_test_doors_f ) {
	require_once $zdz_test_doors_dir . 'class-zch-' . $zdz_test_doors_f . '.php';
}

if ( ! class_exists( 'ZDZ_Test_Doors_Hub' ) ) {
	/** The hub: keeps every call, answers health from $health and everything else from $answer (a reply or a callable). */
	final class ZDZ_Test_Doors_Hub {
		public $last_ms = 4;
		public $calls   = array();
		public $asked   = array();          // the health calls, apart.
		public $health;
		public $answer;
		/** @var ZCH_Envelope|null this site's own key, for pages sealed to it. */
		public $env = null;

		public function __construct( $answer = null, array $row = array() ) {
			$this->answer = $answer;
			$this->health = array( 'ok' => true, 'data' => array( 'status' => 'ok' ) + $row );
		}
		public function call( $op, array $body, $user, $today, $timeout = 0 ) {
			$one = array( 'op' => $op, 'body' => $body, 'user' => $user, 'today' => $today, 'timeout' => $timeout );
			if ( 'health' === $op ) {
				$this->asked[] = $one;
				return $this->health;
			}
			$this->calls[] = $one;
			return is_callable( $this->answer ) ? call_user_func( $this->answer, $op, $body ) : $this->answer;
		}
		public function open_sealed( $box ) {
			try {
				return $this->env ? $this->env->open_sealed( $box ) : null;
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		/** How often it was spoken to at all. */
		public function spoken(): int { return count( $this->calls ) + count( $this->asked ); }
	}

	/** The database: every row written is kept; nothing is ever found. */
	final class ZDZ_Test_Doors_DB {
		public $prefix = 'wp_';
		public $rows   = array();
		public function insert( $table, $row, $fmt = null ) {
			$this->rows[] = array( $table, $row );
			return 1;
		}
	}
}

/** A site with nobody signed in, an empty memory, and $hub on the other end. */
function zdz_test_doors_start( $hub ): void {
	$GLOBALS['zdz_test_user_roles']   = array(
		1 => array( 'administrator' ),
		2 => array( 'zdz_sales' ),
		3 => array( 'zdz_owner' ),           // the account in Privacy View.
		4 => array( 'zdz_tech' ),
		5 => array( 'zdz_general' ),         // the shared device.
	);
	$GLOBALS['zdz_test_user_meta']    = array( 3 => array( 'zdz_privacy_view' => '1' ) );
	$GLOBALS['zdz_test_user_caps']    = array();
	$GLOBALS['zdz_test_transients']   = array();
	$GLOBALS['zdz_test_options']      = array();
	$GLOBALS['zdz_test_filters']      = array();
	$GLOBALS['zdz_test_current_user'] = 0;
	$GLOBALS['wpdb']                  = new ZDZ_Test_Doors_DB();
	ZCH_Hub_Client::$instead          = $hub;
	ZCH_Store::$settings              = array();
	ZCH_Config::$stored               = array();
	ZCH_Access::flush();
}

function zdz_test_doors_stop(): void {
	ZCH_Hub_Client::$instead = null;
	ZCH_Store::$settings     = null;
	ZCH_Config::$stored      = null;
	ZCH_Access::flush();
	unset( $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_transients'],
		$GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
}

/** What the hub says when it is asleep, or refuses with a code. */
function zdz_test_doors_error( string $code ): array {
	return array( 'ok' => false, 'error' => array( 'code' => $code ) );
}

/** Everything written to the audit table, as one string. */
function zdz_test_doors_audit(): string {
	return (string) json_encode( $GLOBALS['wpdb']->rows );
}
