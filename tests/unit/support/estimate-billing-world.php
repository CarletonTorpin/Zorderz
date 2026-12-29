<?php
/**
 * FreshBooks in memory, behind WordPress' own HTTP calls: for tests that run Estimates and the platform's FreshBooks client
 * down to the request. It refuses an estimate without a customer or a date, as it documents. Load it before the bootstrap.
 *
 * @package Zorderz\Tests
 */

final class ZDZ_Core_Settings {
	public static function secret_fields(): array { return array(); }
	public static function get_credential( string $k ): string { return (string) get_option( 'zdz_core_' . $k, '' ); }
	public static function get_ns_email(): string { return ''; }
	public static function get_ns_api_key(): string { return ''; }
	public static function get_fb_client_id(): string { return 'client'; }
	public static function get_fb_client_secret(): string { return 'secret'; }
	public static function get_fb_access_token(): string { return ZDZ_Test_FB::$on ? 'token' : ''; }
	public static function get_fb_refresh_token(): string { return 'refresh'; }
	public static function get_fb_account_id(): string { return 'acc1'; }
}

/** FreshBooks: its customers and estimates. */
final class ZDZ_Test_FB {
	public static $on      = true;
	public static $clients = array();
	public static $ests    = array();
	/** @var array[] the invoices a customer's list gives */
	public static $invoices = array();
	/** @var array[] [ verb, path, query, body ] */
	public static $log = array();
	/** @var array "VERB part of the path" => 'down' (never reached) | 'lost' (done, its answer lost) | [ code, body ] */
	public static $says = array();
	/** @var array|null [ "VERB part of the path", callable ]: what somebody else does right after the next such request was answered, once */
	public static $then = null;

	public static function reset(): void { self::$on = true; self::$then = null; self::$clients = self::$ests = self::$invoices = self::$log = self::$says = array(); }

	public static function answer( string $url, array $args ) {
		$verb = $args['method'];
		$path = (string) preg_replace( '#^/accounting/account/acc1#', '', (string) parse_url( $url, PHP_URL_PATH ) );
		parse_str( str_replace( array( '%5B', '%5D' ), array( '[', ']' ), (string) parse_url( $url, PHP_URL_QUERY ) ), $q );
		$in          = json_decode( (string) ( $args['body'] ?? '' ), true );
		self::$log[] = array( $verb, $path, $q, $in );
		$how         = null;
		foreach ( self::$says as $when => $what ) {
			list( $v, $p ) = explode( ' ', $when, 2 );
			$how           = $v === $verb && false !== strpos( $path, $p ) ? $what : $how;
		}
		if ( 'down' === $how ) {
			return new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		}
		if ( is_array( $how ) ) {
			return array( 'response' => array( 'code' => $how[0] ), 'body' => $how[1] );
		}
		$out = self::handle( $verb, $path, $q, (array) $in );
		list( $v, $p ) = explode( ' ', self::$then[0] ?? '- -', 2 );
		if ( $v === $verb && false !== strpos( $path, $p ) ) {
			$then       = self::$then[1];
			self::$then = null;
			$then();
		}
		return 'lost' === $how ? new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) : $out;
	}

	private static function ok( array $result ): array { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'response' => array( 'result' => $result ) ) ) ); }

	private static function no( int $code, int $errno, string $field ): array { return array( 'response' => array( 'code' => $code ), 'body' => json_encode( array( 'response' => array( 'errors' => array( array( 'errno' => $errno, 'field' => $field, 'message' => 'Morgan Example is not valid' ) ) ) ) ) ); }

	private static function handle( string $verb, string $path, array $q, array $in ): array {
		if ( preg_match( '#^/users/clients(?:/(\d+))?$#', $path, $m ) ) {
			if ( 'POST' === $verb ) {
				$id                   = 70 + count( self::$clients ) + 1;
				self::$clients[ $id ] = array( 'id' => $id, 'vis_state' => 0 ) + $in['client'];
				return self::ok( array( 'client' => self::$clients[ $id ] ) );
			}
			if ( isset( $m[1], self::$clients[ (int) $m[1] ] ) && 'PUT' === $verb ) {
				self::$clients[ (int) $m[1] ] = $in['client'] + self::$clients[ (int) $m[1] ];
			}
			if ( isset( $m[1] ) ) {
				return isset( self::$clients[ (int) $m[1] ] ) ? self::ok( array( 'client' => self::$clients[ (int) $m[1] ] ) ) : self::no( 404, 1012, 'userid' );
			}
			$mail = $q['search']['email'] ?? '';
			return self::ok( array( 'clients' => array_values( array_filter( self::$clients, static function ( $c ) use ( $mail ) { return false !== stripos( (string) ( $c['email'] ?? '' ), $mail ); } ) ), 'pages' => 1 ) );
		}
		if ( preg_match( '#^/estimates/estimates(?:/(\d+))?$#', $path, $m ) ) {
			if ( 'POST' === $verb ) {
				$e = $in['estimate'];
				if ( empty( $e['customerid'] ) || ! isset( self::$clients[ (int) $e['customerid'] ] ) ) { return self::no( 422, 1002, 'customerid' ); }
				if ( empty( $e['create_date'] ) ) { return self::no( 422, 1002, 'create_date' ); }
				$id                = 900 + count( self::$ests ) + 1;
				self::$ests[ $id ] = self::sum( array( 'id' => $id, 'estimate_number' => (string) ( 1000 + count( self::$ests ) + 1 ), 'vis_state' => 0 ) + $e );
				return self::ok( array( 'estimate' => self::$ests[ $id ] ) );
			}
			if ( ! isset( $m[1] ) ) {
				$po = $q['search']['po_number'] ?? '';
				return self::ok( array( 'estimates' => array_values( array_filter( self::$ests, static function ( $e ) use ( $po ) { return '' === $po || false !== stripos( (string) ( $e['po_number'] ?? '' ), $po ); } ) ), 'pages' => 1 ) );
			}
			$id = (int) $m[1];
			if ( ! isset( self::$ests[ $id ] ) ) { return self::no( 404, 1012, 'estimateid' ); }
			if ( 'PUT' === $verb ) {
				self::$ests[ $id ] = self::sum( $in['estimate'] + ( isset( $in['estimate']['create_date'] ) ? array() : array( 'create_date' => '2027-01-01' ) ) + self::$ests[ $id ] );
			}
			return self::ok( array( 'estimate' => self::$ests[ $id ] ) );
		}
		if ( '/invoices/invoices' === $path ) {
			$who = (string) ( $q['search']['customerid'] ?? '' );
			return self::ok( array( 'invoices' => array_values( array_filter( self::$invoices, static function ( $i ) use ( $who ) { return $who === (string) $i['customerid']; } ) ), 'pages' => 1 ) );
		}
		return self::no( 404, 1, 'path' );
	}

	/** Its total: each line to the cent, and each tax once on the sum of its lines. A currency without cents has none on a line either. */
	public static function sum( array $e ): array {
		$to  = in_array( $e['currency_code'] ?? 'USD', array( 'JPY', 'KRW', 'VND' ), true ) ? 0 : 2;
		$t   = 0.0;
		$tax = array();
		foreach ( (array) ( $e['lines'] ?? array() ) as $l ) {
			$line = round( round( (float) $l['qty'] * (float) $l['unit_cost']['amount'], 6 ), $to );
			$t   += $line;
			foreach ( array( 1, 2 ) as $k ) {
				if ( (float) ( $l[ 'taxAmount' . $k ] ?? 0 ) > 0 ) {
					$one         = $l[ 'taxName' . $k ] . '|' . (float) $l[ 'taxAmount' . $k ];
					$tax[ $one ] = ( $tax[ $one ] ?? 0 ) + $line;
				}
			}
		}
		foreach ( $tax as $one => $on ) {
			$t += round( round( $on * (float) substr( $one, (int) strrpos( $one, '|' ) + 1 ) / 100, 6 ), $to );
		}
		$e['amount'] = array( 'amount' => number_format( $t, 2, '.', '' ), 'code' => $e['currency_code'] ?? 'USD' );
		return $e;
	}

	/** The requests of one kind: "POST /estimates". */
	public static function asked( string $what ): array {
		list( $v, $p ) = explode( ' ', $what, 2 );
		return array_values( array_filter( self::$log, static function ( $r ) use ( $v, $p ) { return $v === $r[0] && 0 === strpos( $r[1], $p ); } ) );
	}
}
function wp_remote_request( $url, $args = array() ) { return ZDZ_Test_FB::answer( (string) $url, (array) $args ); }
function wp_remote_post( $url, $args = array() ) { return new WP_Error( 'http_request_failed', 'nobody' ); }
/** What was put on WordPress' schedule: [ hook, arguments ]. */
$zdz_cron = array();
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['zdz_cron'][] = array( $hook, $args ); return true; }
function wp_schedule_event( $at, $every, $hook, $args = array() ) { $GLOBALS['zdz_cron'][] = array( $hook, $args ); return true; }
function wp_next_scheduled( $hook, $args = array() ) { return false; }
function wp_unschedule_event( $at, $hook, $args = array() ) { return true; }
function wp_unschedule_hook( $hook ) { return 0; }
function wp_clear_scheduled_hook( $hook ) { return 0; }

/** What other apps are told: [ event, what goes with it ]; and who listens here: event => callables. One listener of zdz_client_created is broken. */
$zdz_told  = array();
$zdz_hears = array();
function do_action( $hook, ...$args ) {
	$GLOBALS['zdz_told'][] = array( $hook, $args );
	foreach ( $GLOBALS['zdz_hears'][ $hook ] ?? array() as $f ) {
		$f( ...$args );
	}
	if ( 'zdz_client_created' === $hook ) {
		throw new RuntimeException( 'a listener that fails' );
	}
}
function told( string $hook ): array { return array_column( array_filter( $GLOBALS['zdz_told'], static function ( $t ) use ( $hook ) { return $hook === $t[0]; } ), 1 ); }
