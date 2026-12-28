<?php
/**
 * For the standalone Surveys scripts (each its own PHP process): the platform's own billing client, service breaker and
 * capability registry, over a billing system that is answered from a script, on a clock that only moves when told to.
 * Nothing leaves the process and nothing sleeps.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

/** The site's connections, for the platform's clients that are made from them. */
class ZDZ_Core_Settings {
	public static $token = 'test-token';
	public static $crm   = 'test-key';
	public static function get_fb_client_id() { return 'id'; }
	public static function get_fb_client_secret() { return 'none'; }
	public static function get_fb_access_token() { return self::$token; }
	public static function get_fb_refresh_token() { return 'none'; }
	public static function get_fb_account_id() { return 'ACCT'; }
	public static function get_ns_email() { return 'office@example.com'; }
	public static function get_ns_api_key() { return self::$crm; }
	public static function secret_fields(): array { return array(); }
}
require __DIR__ . '/../../bootstrap-unit.php';
require __DIR__ . '/../surveys-test-doubles.php';

$GLOBALS['zsv220_log'] = (string) tempnam( sys_get_temp_dir(), 'zsv220' );
ini_set( 'error_log', $GLOBALS['zsv220_log'] );
register_shutdown_function( static function () { @unlink( $GLOBALS['zsv220_log'] ); } );
function zsv220_log(): string { return (string) file_get_contents( $GLOBALS['zsv220_log'] ); }

$GLOBALS['zsv220_pass'] = 0;
$GLOBALS['zsv220_fail'] = 0;
function ok( bool $c, string $m, $seen = null ): void {
	$GLOBALS[ $c ? 'zsv220_pass' : 'zsv220_fail' ]++;
	echo $c ? "  ok   $m\n" : "  FAIL $m" . ( null === $seen ? '' : '  [' . substr( (string) json_encode( $seen ), 0, 500 ) . ']' ) . "\n";
}
function zsv220_done(): void {
	echo "\n{$GLOBALS['zsv220_pass']} passed, {$GLOBALS['zsv220_fail']} failed\n";
	exit( $GLOBALS['zsv220_fail'] ? 1 : 0 );
}

/** The billing system: a script of answers, or, with no script, the invoices and customers below. */
class ZSV220_Billing {
	public static $now      = 1000000.0;   // the clock, in seconds
	public static $slept    = array();     // the waits asked for
	public static $plan     = array();     // one answer per request, the last one again: an answer, a callable( url, args ), or 'world'
	public static $asked    = array();     // [ url, timeout ] per request
	public static $signed   = array();     // the sign-in each request carried
	public static $renewed  = null;        // the new sign-in a renewal gives; null: it cannot be renewed
	public static $takes    = 0.0;         // seconds every request takes
	public static $invoices = array();
	public static $clients  = array();     // id => customer

	public static function now(): float { return self::$now; }
	public static function sleep( $s ): void { self::$slept[] = (int) $s; self::$now += (int) $s; }

	public static function reset( array $plan = array() ): void {
		self::$slept  = array();
		self::$asked  = array();
		self::$signed = array();
		self::$plan   = $plan;
		self::$takes  = 0.0;
		foreach ( array( 'until', 'fails', 'auth401' ) as $k ) {
			unset( $GLOBALS['zdz_test_options'][ 'zdz_breaker_surveys_billing_' . $k ] );
		}
		file_put_contents( $GLOBALS['zsv220_log'], '' );
	}

	/** Another request found the billing system down (seconds from now; a minus: the mark has run out). */
	public static function marked( int $seconds = 120 ): void {
		$GLOBALS['zdz_test_options']['zdz_breaker_surveys_billing_until'] = time() + $seconds;
	}
	public static function is_marked(): bool {
		return (int) ( $GLOBALS['zdz_test_options']['zdz_breaker_surveys_billing_until'] ?? 0 ) > time();
	}
	/** Seconds the mark still stands. */
	public static function mark_left(): int {
		return max( 0, (int) ( $GLOBALS['zdz_test_options']['zdz_breaker_surveys_billing_until'] ?? 0 ) - time() );
	}

	public static function answer( string $url, array $args ) {
		self::$asked[]  = array( $url, (float) ( $args['timeout'] ?? 0 ) );
		self::$signed[] = (string) ( $args['headers']['Authorization'] ?? '' );
		self::$now    += self::$takes;
		$a = self::$plan ? self::$plan[ min( count( self::$asked ), count( self::$plan ) ) - 1 ] : 'world';
		if ( $a instanceof Closure ) {
			$a = $a( $url, $args );
		}
		return 'world' === $a ? self::world( $url ) : $a;
	}

	/** What is there: the invoices of the window, newest first, a page at a time; one customer. */
	public static function world( string $url, int $per_page = 0 ) {
		if ( false !== strpos( $url, '/users/clients/' ) ) {
			$c = self::$clients[ self::customer( $url ) ] ?? null;
			return $c ? self::ok( array( 'client' => $c ) ) : self::no_customer();
		}
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$min  = (string) ( $q['search']['date_min'] ?? '' );
		$rows = array_values( array_filter( self::$invoices, static function ( $i ) use ( $min ) { return $i['create_date'] >= $min; } ) );
		usort( $rows, static function ( $a, $b ) { return array( $b['create_date'], $b['invoiceid'] ) <=> array( $a['create_date'], $a['invoiceid'] ); } );
		$pp   = $per_page ?: max( 1, (int) ( $q['per_page'] ?? 30 ) );
		$page = max( 1, (int) ( $q['page'] ?? 1 ) );
		return self::ok( array( 'invoices' => array_slice( $rows, ( $page - 1 ) * $pp, $pp ), 'page' => $page, 'pages' => max( 1, (int) ceil( count( $rows ) / $pp ) ) ) );
	}

	public static function customer( string $url ): int { return (int) basename( (string) parse_url( $url, PHP_URL_PATH ) ); }
	public static function is_customer( string $url ): bool { return false !== strpos( $url, '/users/clients/' ); }
	/** Requests made about customers. */
	public static function customers_asked(): int {
		return count( array_filter( self::$asked, static function ( $a ) { return self::is_customer( $a[0] ); } ) );
	}
	public static function page_of( string $url ): int { parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q ); return (int) ( $q['page'] ?? 0 ); }

	/* ── answers ── */
	public static function ok( $result ): array { return self::code( 200, (string) json_encode( array( 'response' => array( 'result' => $result ) ) ) ); }
	public static function code( int $code, string $body = '{}', array $headers = array() ): array { return array( 'response' => array( 'code' => $code ), 'body' => $body, 'headers' => $headers ); }
	public static function no_customer(): array { return self::code( 404, (string) json_encode( array( 'response' => array( 'errors' => array( array( 'errno' => 1012, 'message' => 'Client not found.' ) ) ) ) ) ); }
	public static function page( int $code = 502 ): array { return self::code( $code, '<html><head><title>502 Server Error</title></head><body bgcolor=#ffffff><h1>Error</h1><p>Please try again in 30 seconds.</body></html>' ); }
	public static function gone( string $why = 'cURL error 7: Failed to connect' ): WP_Error { return new WP_Error( 'http_request_failed', $why ); }
	/** Never answers: the try runs out its whole timeout. */
	public static function hang( array $args ): WP_Error { self::$now += (float) $args['timeout']; return self::gone( 'cURL error 28: Operation timed out' ); }
	/** An answer that takes $secs, or runs out the try's own timeout when that is shorter. */
	public static function slow( float $secs, $answer ): Closure {
		return static function ( $url, $args ) use ( $secs, $answer ) {
			if ( $secs > (float) $args['timeout'] ) {
				return self::hang( $args );
			}
			self::$now += $secs;
			$a = $answer instanceof Closure ? $answer( $url, $args ) : $answer;
			return 'world' === $a ? self::world( $url ) : $a;
		};
	}

	/** An invoice as the billing system lists it. */
	public static function invoice( int $no, int $days_ago, float $amount, float $owed = 0.0, int $customer = 0, array $more = array() ): array {
		return $more + array(
			'id' => $no, 'invoiceid' => $no, 'invoice_number' => (string) $no, 'customerid' => $customer ?: 5000 + $no,
			'create_date' => gmdate( 'Y-m-d', time() - $days_ago * 86400 ), 'vis_state' => 0, 'status' => $owed > 0 ? 2 : 4, 'v3_status' => $owed > 0 ? 'sent' : 'paid',
			'amount' => array( 'amount' => number_format( $amount, 2, '.', '' ), 'code' => 'USD' ),
			'outstanding' => array( 'amount' => number_format( $owed, 2, '.', '' ), 'code' => 'USD' ),
			'lines' => array( array( 'name' => 'Service', 'description' => 'A service call', 'qty' => '1', 'amount' => array( 'amount' => number_format( $amount, 2, '.', '' ), 'code' => 'USD' ) ) ),
		);
	}
	public static function client( int $id, array $more = array() ): array {
		return $more + array( 'id' => $id, 'fname' => 'Sam', 'lname' => 'Example', 'organization' => '', 'email' => "customer$id@example.com", 'p_city' => 'Springfield' );
	}
}

function wp_remote_request( $url, $args = array() ) { return ZSV220_Billing::answer( (string) $url, (array) $args ); }
function wp_remote_post( $url, $args = array() ) {
	$rpc = json_decode( (string) ( $args['body'] ?? '' ), true );
	if ( isset( $rpc['jsonrpc'] ) ) {   // the CRM
		$GLOBALS['zsv220_rpc'][] = $rpc['method'];
		$fixed = array( 'findUsers' => array( array( 'id' => 71 ) ), 'searchByEmail' => array( 'contacts' => array(), 'accounts' => array() ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => (string) json_encode( array( 'result' => $fixed[ $rpc['method'] ] ?? array( 'id' => 9000 + count( $GLOBALS['zsv220_rpc'] ) ) ) ) );
	}
	return ZSV220_Billing::$renewed ? array( 'response' => array( 'code' => 200 ), 'body' => (string) json_encode( ZSV220_Billing::$renewed ) ) : new WP_Error( 'http_request_failed', 'the sign-in cannot be renewed here' );
}
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
function wp_remote_retrieve_header( $r, $h ) { return is_array( $r ) ? (string) ( $r['headers'][ strtolower( (string) $h ) ] ?? '' ) : ''; }

foreach ( array( 'HOUR_IN_SECONDS' => 3600, 'DAY_IN_SECONDS' => 86400 ) as $zsv220_k => $zsv220_v ) {
	defined( $zsv220_k ) || define( $zsv220_k, $zsv220_v );
}
function get_transient( $k ) { return $GLOBALS['zdz_test_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['zdz_test_transients'][ $k ] = $v; return true; }

$zsv220_root = dirname( __DIR__, 3 );
require $zsv220_root . '/zorderz/inc/class-zdz-core-freshbooks.php';
require $zsv220_root . '/zorderz/inc/class-zdz-service-breaker.php';

/** The platform's own capability registry with the two copies on it, asked by somebody in the office who has Surveys. */
function zsv220_registry(): void {
	require_once dirname( __DIR__, 3 ) . '/zorderz/inc/class-zdz-capabilities.php';
	$GLOBALS['zdz_test_current_user']                            = 52;
	$GLOBALS['zdz_test_user_roles']                              = array( 52 => array( 'zdz_operator' ) );
	$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = array( 'ZSV220_Owners', 'register' );
	ZSV220_Owners::reset();
	ZDZ_Capabilities::flush();
}

/** The platform's billing client, signed in (or not). */
function zsv220_client( string $token = 'test-token', string $account = 'ACCT' ): ZDZ_Core_FreshBooks {
	$c = ( new ReflectionClass( 'ZDZ_Core_FreshBooks' ) )->newInstanceWithoutConstructor();
	foreach ( array( 'client_id' => 'id', 'client_secret' => 'none', 'refresh_token' => 'none', 'access_token' => $token, 'account_id' => $account ) as $k => $v ) {
		$p = new ReflectionProperty( 'ZDZ_Core_FreshBooks', $k );
		$p->setAccessible( true );
		$p->setValue( $c, $v );
	}
	return $c;
}
