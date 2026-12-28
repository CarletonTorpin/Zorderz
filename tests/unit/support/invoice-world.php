<?php
/**
 * The world around the Invoices app, for its standalone tests (test-invoice-*.php): WordPress' functions it calls, its
 * tables in memory, a card service and a FreshBooks that behave as theirs do. The app's own classes run down to the HTTP
 * request. Nothing leaves the process.
 *
 * Each test runs in a PHP process of its own, so the names here meet no other test. Not a test file itself.
 *
 * @package Zorderz\Tests
 */

error_reporting( E_ALL & ~E_DEPRECATED );

$zdz_hooks = array();
$zdz_filters = array();
function add_filter( $hook, $fn, $prio = 10, $n = 1 ) { $GLOBALS['zdz_filters'][ $hook ][] = $fn; return true; }
function add_action( $hook, $fn, $prio = 10, $n = 1 ) { $GLOBALS['zdz_hooks'][ $hook ][] = array( $fn, $n ); return true; }
function do_action( $hook, ...$a ) {
	foreach ( $GLOBALS['zdz_hooks'][ $hook ] ?? array() as $h ) {
		$h[0]( ...array_slice( $a, 0, $h[1] ) );
	}
}
$zdz_mail = array();   // [ to, subject, body ]
function wp_mail( $to, $subject, $body, $headers = '', $files = array() ) { $GLOBALS['zdz_mail'][] = array( $to, $subject, $body ); return true; }
function wp_remote_request( $url, $args = array() ) {
	return false !== strpos( (string) $url, 'api.stripe.com' ) ? ZDZ_Test_Cards::answer( (string) $url, (array) $args ) : ZDZ_Test_Books::answer( (string) $url, (array) $args );
}
function wp_kses_post( $s ) { return (string) $s; }
function wp_generate_password( $n = 12, $a = true, $b = false ) { static $i = 0; return substr( hash( 'sha256', 'token' . ( ++$i ) ), 0, $n ); }
function admin_url( $p = '' ) { return 'https://app.example.com/wp-admin/' . $p; }
function add_option( $k, $v = '', $d = '', $autoload = null ) {
	if ( array_key_exists( $k, $GLOBALS['zdz_test_options'] ) ) { return false; }
	$GLOBALS['zdz_test_options'][ $k ] = $v;
	return true;
}
$zdz_transients = array();
function get_transient( $k ) { return $GLOBALS['zdz_transients'][ $k ] ?? false; }
function set_transient( $k, $v, $t = 0 ) { $GLOBALS['zdz_transients'][ $k ] = $v; return true; }
function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url_raw( $s ) { return (string) $s; }
function esc_html__( $s, $d = '' ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_html_e( $s, $d = '' ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_attr_e( $s, $d = '' ) { echo htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function submit_button( $t = 'Save' ) { echo '<button>' . htmlspecialchars( (string) $t ) . '</button>'; }
function wp_nonce_field( $a = -1, $n = '_wpnonce', $r = true, $echo = true ) { echo '<input type="hidden" name="_wpnonce" value="nonce">'; }
function get_date_from_gmt( $s, $f = 'Y-m-d H:i:s' ) { return gmdate( $f, (int) strtotime( $s . ' UTC' ) ); }   // this site keeps UTC
function wp_timezone() { return new DateTimeZone( 'UTC' ); }
/* a person's own settings: a name can have many rows, as in WordPress; add and delete take the value slashed, and so does the new one of an update */
$zdz_people = array();   // [ person, name, value ]
function add_user_meta( $u, $k, $v, $one = false ) { $GLOBALS['zdz_people'][] = array( (int) $u, $k, stripslashes( $v ) ); return true; }
function get_user_meta( $u, $k, $one = false ) { return array_values( array_map( static function ( $r ) { return $r[2]; }, array_filter( $GLOBALS['zdz_people'], static function ( $r ) use ( $u, $k ) { return $r[0] === (int) $u && $r[1] === $k; } ) ) ); }
function update_user_meta( $u, $k, $v, $was = '' ) {
	foreach ( $GLOBALS['zdz_people'] as &$r ) {
		if ( $r[0] === (int) $u && $r[1] === $k && $r[2] === $was ) { $r[2] = stripslashes( $v ); return true; }
	}
	return false;
}
function delete_user_meta( $u, $k, $v = '' ) {
	$n = count( $GLOBALS['zdz_people'] );
	$GLOBALS['zdz_people'] = array_values( array_filter( $GLOBALS['zdz_people'], static function ( $r ) use ( $u, $k, $v ) { return ! ( $r[0] === (int) $u && $r[1] === $k && $r[2] === stripslashes( $v ) ); } ) );
	return $n > count( $GLOBALS['zdz_people'] );
}

require __DIR__ . '/../../bootstrap-unit.php';
$zdz_log = tempnam( sys_get_temp_dir(), 'inv' );
ini_set( 'log_errors', '1' );
ini_set( 'error_log', $zdz_log );
register_shutdown_function( static function () use ( $zdz_log ) { @unlink( $zdz_log ); } );

class_alias( 'stdClass', 'PHPUnit\Framework\TestCase' );   // the shared set-up is written as a test's
require __DIR__ . '/desk-old-stubs.php';
$zdz_app = dirname( __DIR__, 3 ) . '/zorderz-apps/apps/invoice/';
require $zdz_app . 'app.php';   // the app itself, with its own hooks: a payment that comes in is mailed by them

/* ── the card service ─────────────────────────────────────────────────────── */

/**
 * It keeps its payments and what went back of them, gives the answer it gave for a key it has seen (an error too), refuses
 * that key with another request, and cancels no payment that is made, on its way, or cancelled.
 */
final class ZDZ_Test_Cards {
	public static $pays = array();
	public static $keys = array();
	/** @var array[] { id, pi, amount, status } */
	public static $refunds = array();
	/** @var array[] [ verb, path, fields, key ] */
	public static $log = array();
	/** @var array|string|null the next answer: [ code, body ], 'down', or 'lost' (it does what it is asked, and the answer is lost) */
	public static $next = null;
	/** @var string a verb and a path as a pattern: $next waits for a request like that */
	public static $when = '~~';
	/** @var callable|null runs before each request: ( verb, path ) */
	public static $on = null;
	public static $down = false;

	public static function reset(): void { self::$pays = self::$keys = self::$refunds = self::$log = array(); self::$next = self::$on = null; self::$when = '~~'; self::$down = false; }

	private static function says( int $code, array $body ): array { return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $body ) ); }

	private static function no( int $code, string $name, string $words ): array { return self::says( $code, array( 'error' => array( 'code' => $name, 'message' => $words, 'type' => 'invalid_request_error' ) ) ); }

	private static function lost(): WP_Error { return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ); }

	public static function answer( string $url, array $args ) {
		$path = (string) parse_url( $url, PHP_URL_PATH );
		parse_str( (string) ( $args['body'] ?? '' ), $f );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
		$key         = (string) ( $args['headers']['Idempotency-Key'] ?? '' );
		self::$log[] = array( $args['method'], $path, $f, $key );
		if ( self::$on ) {
			( self::$on )( $args['method'], $path );
		}
		if ( self::$down ) {
			return self::lost();
		}
		$lose = false;
		if ( null !== self::$next && preg_match( self::$when, $args['method'] . ' ' . $path ) ) {
			$n          = self::$next;
			self::$next = null;
			if ( 'lost' !== $n ) {
				$out = 'down' === $n ? self::lost() : self::says( $n[0], $n[1] );
				if ( '' !== $key && is_array( $n ) && $n[0] >= 500 ) {
					self::$keys[ $key ] = array( $path . '?' . ( $args['body'] ?? '' ), $out );
				}
				return $out;
			}
			$lose = true;
		}
		$ask = $path . '?' . ( $args['body'] ?? '' );
		if ( '' !== $key && isset( self::$keys[ $key ] ) ) {
			$out = self::$keys[ $key ][0] === $ask ? self::$keys[ $key ][1] : self::no( 400, 'idempotency_error', 'Keys for idempotent requests can only be used with the same parameters' );
			return $lose ? self::lost() : $out;
		}
		$out = self::make( $args['method'], $path, $f, $q );
		if ( '' !== $key ) {
			self::$keys[ $key ] = array( $ask, $out );
		}
		return $lose ? self::lost() : $out;
	}

	/** What went back of a payment, in the card service's own unit. */
	public static function gone( string $pi ): int {
		return (int) array_sum( array_map( static function ( $r ) use ( $pi ) { return $pi === $r['pi'] && ! in_array( $r['status'], array( 'failed', 'canceled' ), true ) ? $r['amount'] : 0; }, self::$refunds ) );
	}

	private static function make( string $verb, string $path, array $f, array $q ): array {
		if ( 'POST' === $verb && '/v1/payment_intents' === $path ) {
			$id                = 'pi_' . ( count( self::$pays ) + 1 );
			self::$pays[ $id ] = array( 'id' => $id, 'client_secret' => $id . '_secret', 'amount' => (int) $f['amount'], 'currency' => $f['currency'], 'status' => 'requires_payment_method', 'metadata' => $f['metadata'] ?? array(),
				'transfer_data' => isset( $f['transfer_data'] ) ? $f['transfer_data'] : null, 'application_fee_amount' => (int) ( $f['application_fee_amount'] ?? 0 ) );
			return self::says( 200, self::$pays[ $id ] );
		}
		if ( 'GET' === $verb && '/v1/refunds' === $path ) {
			return self::says( 200, array( 'data' => array_values( array_filter( self::$refunds, static function ( $r ) use ( $q ) { return $r['pi'] === ( $q['payment_intent'] ?? '' ); } ) ) ) );
		}
		if ( 'POST' === $verb && '/v1/refunds' === $path ) {
			$p = self::$pays[ $f['payment_intent'] ] ?? null;
			if ( ! $p ) {
				return self::no( 404, 'resource_missing', 'No such payment_intent' );
			}
			if ( (int) $f['amount'] > (int) $p['amount_received'] - self::gone( $p['id'] ) ) {
				return self::no( 400, 'charge_already_refunded', 'Refund amount is greater than unrefunded amount on charge' );
			}
			self::$refunds[] = array( 'id' => 're_' . ( count( self::$refunds ) + 1 ), 'pi' => $p['id'], 'amount' => (int) $f['amount'], 'status' => 'succeeded', 'asked' => array_diff_key( $f, array( 'payment_intent' => 1, 'amount' => 1 ) ) );
			return self::says( 200, end( self::$refunds ) );
		}
		if ( preg_match( '#^/v1/payment_intents/([^/]+)(/cancel)?$#', $path, $m ) ) {
			if ( ! isset( self::$pays[ $m[1] ] ) ) {
				return self::no( 404, 'resource_missing', 'No such payment_intent: ' . $m[1] );
			}
			if ( ! empty( $m[2] ) ) {
				if ( in_array( self::$pays[ $m[1] ]['status'], array( 'succeeded', 'processing', 'canceled' ), true ) ) {
					return self::no( 400, 'payment_intent_unexpected_state', 'You cannot cancel this PaymentIntent because it has a status of ' . self::$pays[ $m[1] ]['status'] );
				}
				self::$pays[ $m[1] ]['status'] = 'canceled';
			}
			return self::says( 200, self::$pays[ $m[1] ] );
		}
		return self::no( 400, 'unknown', 'what?' );
	}

	/** The customer pays; what the card service would then tell the site. */
	public static function pays( string $id ): array {
		self::$pays[ $id ]['status']          = 'succeeded';
		self::$pays[ $id ]['amount_received'] = self::$pays[ $id ]['amount'];
		return self::$pays[ $id ];
	}

	/** A payment somebody made by another way than this app's pay page. */
	public static function other( string $id, int $amount, string $currency, int $invoice ): array {
		self::$pays[ $id ] = array( 'id' => $id, 'client_secret' => $id . '_secret', 'amount' => $amount, 'amount_received' => $amount, 'currency' => $currency, 'status' => 'succeeded', 'metadata' => array( 'invoice_id' => $invoice ), 'transfer_data' => null, 'application_fee_amount' => 0 );
		return self::$pays[ $id ];
	}

	public static function made(): array { return array_values( array_filter( self::$log, static function ( $r ) { return 'POST' === $r[0] && '/v1/payment_intents' === $r[1]; } ) ); }
}

/* ── FreshBooks ───────────────────────────────────────────────────────────── */

/**
 * Its invoices, by id. A write replaces the whole list of lines; a line that comes back with its id stays that line; a
 * write without a date moves the invoice to today; a write is answered without the lines.
 */
final class ZDZ_Test_Books {
	/** @var array[] id => invoice */
	public static $docs = array();
	public static $clients = array();
	public static $log = array();
	/** @var array verb => [ code, body ] | 'down' | 'lost' (it is done, and the answer is lost); 'search' for a search, 'client' for a customer */
	public static $says = array();
	/** @var callable|null what else a write does to an invoice: ( invoice ): invoice */
	public static $odd = null;

	public static function answer( string $url, array $args ) {
		$verb        = $args['method'];
		$path        = (string) parse_url( $url, PHP_URL_PATH );
		$in          = json_decode( (string) ( $args['body'] ?? '' ), true );
		self::$log[] = array( $verb, $path, $in );
		preg_match( '#/(clients|invoices)(?:/(\d+))?$#', $path, $m );
		$id   = (int) ( $m[2] ?? 0 );
		$what = 'clients' === $m[1] ? 'client' : ( $id ? $verb : 'search' );
		$s    = self::$says[ $what ] ?? null;
		if ( null !== $s && 'lost' !== $s ) {
			return 'down' === $s ? new WP_Error( 'http_request_failed', 'cURL error 28' ) : array( 'response' => array( 'code' => $s[0] ), 'body' => $s[1] );
		}
		if ( 'client' === $what ) {
			return self::ok( array( 'client' => self::$clients[ $id ] ?? array() ) );
		}
		if ( 'search' === $what ) {
			parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $q );
			return self::ok( array( 'invoices' => array_values( array_filter( array_map( array( __CLASS__, 'doc' ), self::$docs ), static function ( $d ) use ( $q ) { return (string) $d['invoice_number'] === (string) $q['search']['invoice_number']; } ) ) ) );
		}
		if ( ! isset( self::$docs[ $id ] ) ) {
			return array( 'response' => array( 'code' => 404 ), 'body' => '{}' );
		}
		if ( 'PUT' === $verb ) {
			$n = 900;
			foreach ( $in['invoice']['lines'] as &$l ) {
				$l['lineid'] = $l['lineid'] ?? ++$n;
			}
			unset( $l );
			self::$docs[ $id ] = array_diff_key( $in['invoice'] + self::$docs[ $id ], array( 'amount' => 1 ) );
			self::$docs[ $id ]['create_date'] = $in['invoice']['create_date'] ?? gmdate( 'Y-m-d' );
			if ( self::$odd ) {
				self::$docs[ $id ] = ( self::$odd )( self::$docs[ $id ] );
			}
			if ( 'lost' === $s ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28' );
			}
		}
		$doc = self::doc( self::$docs[ $id ] );
		if ( false === strpos( $url, 'include[]=lines' ) ) {
			unset( $doc['lines'] );
		}
		return self::ok( array( 'invoice' => $doc ) );
	}

	private static function ok( array $result ): array { return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'response' => array( 'result' => $result ) ) ) ); }

	/** An invoice as it answers: with what its lines add up to, unless a test gave it a total. */
	public static function doc( array $d ): array {
		$sum = 0.0;
		foreach ( (array) $d['lines'] as $l ) {
			$sum += (float) $l['qty'] * (float) $l['unit_cost']['amount'];
		}
		return $d + array( 'amount' => array( 'amount' => number_format( $sum, 2, '.', '' ), 'code' => $d['currency_code'] ) );
	}

	public static function writes(): int { return count( array_filter( self::$log, static function ( $r ) { return 'GET' !== $r[0]; } ) ); }

	public static function start(): void {
		self::$log     = self::$says = array();
		self::$odd     = null;
		self::$clients = array( 501 => array( 'id' => 501, 'email' => 'Morgan@Example.com' ), 502 => array( 'id' => 502, 'email' => 'casey@example.com' ) );
		self::$docs    = array(
			7000055 => array(
				'id' => 7000055, 'invoice_number' => '1005', 'customerid' => 501, 'fname' => 'Morgan', 'lname' => 'Example', 'organization' => '', 'currency_code' => 'GBP', 'create_date' => '2026-03-02', 'vis_state' => 0,
				'lines' => array(
					array( 'lineid' => 1, 'type' => 0, 'name' => 'Table lamp', 'description' => 'brass', 'qty' => '3', 'unit_cost' => array( 'amount' => '300.00', 'code' => 'GBP' ), 'taxName1' => 'VAT', 'taxAmount1' => '20', 'taxNumber1' => 'GB 111', 'taxName2' => null, 'compounded_tax' => true, 'amount' => array( 'amount' => '900.00' ) ),
					array( 'lineid' => 2, 'type' => 0, 'name' => 'Shelf', 'description' => '12 x 24', 'qty' => '1', 'unit_cost' => array( 'amount' => '100.00', 'code' => 'GBP' ), 'expenseid' => 77 ),
				),
			),
			7000056 => array(
				'id' => 7000056, 'invoice_number' => '0001006', 'customerid' => 502, 'fname' => 'Casey', 'lname' => 'Sample', 'organization' => 'Example Shelves Ltd', 'currency_code' => 'USD', 'create_date' => '2026-03-03', 'vis_state' => 0,
				'lines' => array( array( 'lineid' => 1, 'type' => 0, 'name' => 'Shelf', 'description' => '', 'qty' => '2', 'unit_cost' => array( 'amount' => '50.00', 'code' => 'USD' ) ) ),
			),
		);
	}
}

/* ── what a test says and asks ────────────────────────────────────────────── */

$checks = 0;
$failed = array();
function is_same( $want, $got, string $what ): void {
	$GLOBALS['checks']++;
	if ( $want !== $got ) {
		$GLOBALS['failed'][] = $what . "\n     expected " . json_encode( $want, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR ) . "\n     got      " . json_encode( $got, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}
}
function has( string $needle, string $hay, string $what, bool $want = true ): void {
	$GLOBALS['checks']++;
	if ( $want !== ( false !== strpos( $hay, $needle ) ) ) {
		$GLOBALS['failed'][] = $what . ' [' . ( $want ? '' : 'not ' ) . $needle . "]\n     in " . mb_substr( $hay, 0, 900 );
	}
}
function the_end(): void {
	if ( $GLOBALS['failed'] ) {
		echo count( $GLOBALS['failed'] ) . ' of ' . $GLOBALS['checks'] . " checks failed\n - " . implode( "\n - ", $GLOBALS['failed'] ) . "\n";
		exit( 1 );
	}
	echo "OK ({$GLOBALS['checks']} checks)\n";
}

$wpdb = new ZDZ_Test_DeskOld_DB();
$zdz_src = file_get_contents( $zdz_app . 'includes/class-zic-db.php' );
foreach ( array( 't_inv' => 'wp_zic_invoices', 't_pay' => 'wp_zic_payments', 't_wh' => 'wp_zic_webhook_events' ) as $zdz_v => $zdz_t ) {
	preg_match( '/CREATE TABLE \{\$' . $zdz_v . '\} \(.*?\) \{\$charset\};/s', $zdz_src, $zdz_m );
	$wpdb->table( strtr( $zdz_m[0], array( '{$' . $zdz_v . '}' => $zdz_t, ' {$charset};' => '' ) ) );
}
$GLOBALS['zdz_test_options']      = array( 'zic_stripe_secret' => 'sk_test_example', 'zic_notify_email' => 'office@example.com', 'zic_freshbooks_account_id' => 'acc1', 'zic_freshbooks_token' => 'tok', 'admin_email' => 'admin@example.com' );
$GLOBALS['zdz_test_current_user'] = 1;
$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ) );

/** Everything as on the first day. */
function fresh(): void {
	foreach ( array( 'invoices', 'payments', 'webhook_events' ) as $t ) { $GLOBALS['wpdb']->query( 'DELETE FROM wp_zic_' . $t ); }
	$GLOBALS['wpdb']->fail = $GLOBALS['wpdb']->busy = array();
	$GLOBALS['wpdb']->before = null;
	ZDZ_Test_Cards::reset();
	ZDZ_Test_Books::start();
	$GLOBALS['zdz_mail'] = $GLOBALS['zdz_people'] = $GLOBALS['zdz_transients'] = array();
	unset( $GLOBALS['zdz_test_options']['zic_billing_numbers'] );
}
/** A new pay link, without the page around it; the row, and 'made': what ZIC_Links::create() said. */
function invoice( int $hundredths, string $cur, array $more = array() ): array {
	$r = ZIC_Links::create( $more + array( 'client_name' => 'Morgan Example', 'client_email' => 'morgan@example.com', 'description' => 'Two lamps', 'amount_cents' => $hundredths, 'currency' => $cur, 'same_client' => true ) );
	return is_wp_error( $r ) ? array( 'error' => $r ) : row( $r['id'] ) + array( 'made' => $r );
}
function row( $id ): array { return (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_zic_invoices WHERE id = ' . (int) $id ); }
function rows(): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zic_invoices ORDER BY id' ); }
function payments( $id ): array { return $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zic_payments WHERE invoice_id = ' . (int) $id . ' ORDER BY id' ); }
/** A pay page asks for its payment, as the script on it does. */
function page_asks( array $inv ) {
	return ZIC_REST::payment_intent( new class( $inv['token'] ) { private $t; public function __construct( $t ) { $this->t = $t; } public function get_param( $k ) { return 'token' === $k ? $this->t : null; } } );
}
function err( $r ): string { return $r instanceof WP_Error ? $r->get_error_code() : (string) json_encode( $r ); }
/** The card service tells the site something: its message, signed. */
function told( string $event, array $pi, ?string $sig = null, string $type = 'payment_intent.succeeded' ) {
	$raw = (string) json_encode( array( 'id' => $event, 'type' => $type, 'data' => array( 'object' => $pi ) ) );
	$GLOBALS['zdz_test_options']['zic_stripe_webhook_secret'] = 'whsec_example';
	$sig = $sig ?? 't=1772000000,v1=' . hash_hmac( 'sha256', '1772000000.' . $raw, 'whsec_example' );
	return ZIC_REST::webhook( new class( $raw, $sig ) {
		private $r;
		private $s;
		public function __construct( $r, $s ) { $this->r = $r; $this->s = $s; }
		public function get_header( $k ) { return 'stripe_signature' === $k ? $this->s : ''; }
		public function get_body() { return $this->r; }
	} );
}
/** Refund pressed beside a payment, on a page drawn now (or that showed $seen). What the page says then: [ type, text ]. */
function refund( $payment_id, string $typed, ?string $seen = null, bool $ask = false ): array {
	$p = (array) $GLOBALS['wpdb']->get_row( 'SELECT * FROM wp_zic_payments WHERE id = ' . (int) $payment_id );
	$i = (int) ( $p['invoice_id'] ?? 0 );
	return ZIC_Refunds::press( $i, (int) $payment_id, $typed, $seen ?? ZIC_Refunds::seen( payments( $i ) ), $ask );
}
