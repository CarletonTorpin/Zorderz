<?php
/**
 * An answer of the billing system that holds no list of invoices is a read that failed, on every road Commission reads by.
 *
 *   - A maintenance page sent as a good answer, an empty body, JSON of another shape: never "there are none", so no count
 *     of 0, no empty paycheck, no invoice "that does not exist", no history read to its end.
 *   - An empty list, in its place, is a real "none".
 *   - A limit on how long a read may wait never touches the sign-in's own request.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
foreach ( array( 'coverage', 'rest', 'items-sold' ) as $zcc_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_part . '.php';
}

/** A billing system that gives the same answer to everything. */
final class ZCC_Late_One_Answer {
	private $answer;
	/** @var int */
	public $asked = 0;
	public function __construct( $answer ) { $this->answer = $answer; }
	public function is_configured(): bool { return true; }
	public function get_invoices( array $p ) { $this->asked++; return $this->answer; }
	public function api_request( string $method, string $path ) { $this->asked++; return $this->answer; }
	public function list_page( string $what, array $search, int $page = 1, int $timeout = 30 ): array {
		$this->asked++;
		return array( 'items' => is_array( $this->answer ) ? $this->answer : null, 'pages' => 1, 'total' => 0 );
	}
}

final class CommissionFailedReadTest extends TestCase {

	const FROM = '2026-01-01', TO = '2026-01-31';

	protected function setUp(): void {
		ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
	}

	protected function tearDown(): void {
		ZCC_Items_Sold::$now = null;
		ZCC_Test_World::tear_down();
	}

	public function no_list(): array {
		$in = static function ( $result ): array { return array( 'response' => array( 'result' => $result ) ); };
		return array(
			'a maintenance page (no JSON)'       => array( null ),
			'an empty body, an empty object'     => array( json_decode( '{}', true ) ),
			'text'                               => array( 'We will be back soon' ),
			'another shape'                      => array( array( 'status' => 'maintenance' ) ),
			'a list of words'                    => array( array( 'maintenance' ) ),
			'a list of something else'           => array( array( array( 'message' => 'Try later' ) ) ),
			'an envelope without a result'       => array( array( 'response' => array() ) ),
			'a result without the list'          => array( $in( array( 'page' => 1, 'pages' => 0, 'total' => 0 ) ) ),
			'a result with no list in its place' => array( $in( array( 'invoices' => null ) ) ),
			'an error where the list goes'       => array( $in( array( 'invoices' => array( 'error' => 'busy' ) ) ) ),
			'words where the list goes'          => array( $in( array( 'invoices' => array( 'busy' ) ) ) ),
			'a list beside an error'             => array( array( 'response' => array( 'errors' => array( array( 'message' => 'x' ) ), 'result' => array( 'invoices' => array() ) ) ) ),
		);
	}

	/** @dataProvider no_list */
	public function test_no_list_is_never_none( $answer ): void {
		$c = ZCC_FreshBooks::$client = new ZCC_Late_One_Answer( $answer );
		foreach ( array( array(), array( 'date_basis' => 'issued', 'also_paid' => true ) ) as $more ) {
			$t = ZCC_ZANA_Bridge::unit_counts_for_zana( $more + array( 'date_start' => self::FROM, 'date_end' => self::TO ) );
			$this->assertSame( array( false, true, '' ), array( $t['success'], $t['fetch_failed'] ?? false, $t['message'] ) );
		}
		$this->assertTrue( ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO )['fetch_failed'] );
		$calc = ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertSame( array( false, false ), array( $calc['success'], isset( $calc['amount'] ) ) );
		$this->assertSame( 'zcc_unreadable', ZCC_REST::coverage( new WP_REST_Request( array( 'period' => '2026-01' ) ) )->get_error_code() );
		$this->assertSame( 'zcc_unreadable', ZCC_REST::ai_propose( new WP_REST_Request( array( 'period' => '2026-01' ) ) )->get_error_code(), 'not "no line is unclear"' );
		$this->assertFalse( ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' )['ok'] );
		ZCC_Items_Sold::$now = strtotime( '2026-01-31 12:00:00 UTC' );
		$this->assertNull( ZCC_Items_Sold::refresh(), 'the home tiles keep what they had' );
		$this->assertGreaterThan( 5, $c->asked );
	}

	/** Three pages are named; what comes after the first is what $later makes of it. */
	private static function paged( ZCC_Test_Billing $b, callable $later ): object {
		return new class( $b, $later ) {
			public $asked = array();
			private $b, $later;
			public function __construct( $b, $later ) { $this->b = $b; $this->later = $later; }
			public function is_configured() { return true; }
			public function get_invoices( array $p ) {
				$this->asked[] = (int) $p['page'];
				$r = $this->b->get_invoices( $p );
				if ( (int) $p['page'] > 1 ) {
					$r['response']['result'] = ( $this->later )( (int) $p['page'], $r['response']['result'] );
				}
				return $r;
			}
		};
	}

	public function test_a_list_cut_short_is_a_failed_read(): void {
		$b           = ZCC_Test_World::set_up();
		$b->per_page = 1;
		foreach ( array( 1, 2, 3 ) as $id ) {
			$b->put( ZCC_Test_Billing::invoice( $id, '2026-01-10', array( 'date_paid' => '2026-01-12', 'lines' => array( array( 'Widget A (AL)', '', 7, 700 ) ) ) ) );
		}
		$ask = static function (): array {
			ZCC_FreshBooks::flush_memo();
			$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO, 'date_basis' => 'issued' ) );
			return array( $t['success'], $t['units_total'] );
		};
		$empty = static function (): array { return array( 'invoices' => array() ); };
		ZCC_FreshBooks::$client = self::paged( $b, $empty );
		$this->assertSame( array( false, 0 ), $ask(), 'the second of three pages is empty and names no pages' );
		$this->assertTrue( ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO )['fetch_failed'] );
		ZCC_FreshBooks::$client = self::paged( $b, static function ( int $page, array $r ): array { return array( 'pages' => 2 ) + $r; } );
		$this->assertSame( array( true, 21 ), $ask(), 'a later page that names fewer does not end the list' );
		$this->assertSame( array( 1, 2, 3 ), ZCC_FreshBooks::$client->asked );
		ZCC_FreshBooks::$client = self::paged( $b, static function ( int $page, array $r ) use ( $empty ): array { return 3 === $page ? array( 'pages' => 2 ) + $empty() : $r; } );
		$this->assertSame( array( true, 14 ), $ask(), 'the last page can have emptied while the others were read' );
		ZCC_FreshBooks::$client = self::paged( $b, static function ( int $page, array $r ) use ( $empty ): array { return 3 === $page ? $empty() : $r; } );
		$this->assertSame( array( false, 0 ), $ask(), 'an empty last page that does not say so is half an answer: pay short by a page looks like pay' );
		$many = array_fill( 0, ZCC_FreshBooks::PER_PAGE, ZCC_Test_Billing::invoice( 9, '2026-01-10' ) );
		foreach ( array( array( array( 'invoices' => $many ), false ), array( array( 'invoices' => $many, 'pages' => 1 ), true ), array( array( 'invoices' => array( $many[0] ) ), true ) ) as $x ) {
			ZCC_FreshBooks::$client = new ZCC_Late_One_Answer( array( 'response' => array( 'result' => $x[0] ) ) );
			$this->assertSame( $x[1], $ask()[0], 'a full page has to say whether more follow' );
		}
	}

	public function test_coverage_of_nothing_connected_is_no_row_of_zeros(): void {
		ZCC_FreshBooks::$client = null;
		$r                      = ZCC_REST::coverage( new WP_REST_Request( array( 'period' => '2026-01' ) ) );
		$this->assertSame( array( 'zcc_not_connected', 503 ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
	}

	public function test_the_copy_does_not_step_over_a_day_cut_short(): void {
		list( $billing, $db ) = ZCC_Test_Copy::set_up( 'on' );
		try {
			for ( $i = 1; $i <= 250; $i++ ) {
				$billing->put( ZCC_Test_Billing::invoice( $i, '2025-09-09' ) );   // one day of three pages
			}
			ZCC_FreshBooks::$client = new class( $billing ) {
				private $b;
				public $cut = true;
				public function __construct( $b ) { $this->b = $b; }
				public function is_configured() { return true; }
				public function list_page( ...$a ) { return $this->cut && 2 === (int) $a[2] ? array( 'items' => array(), 'pages' => 1, 'total' => 0 ) : $this->b->list_page( ...$a ); }
			};
			for ( $k = 0; $k < 12; $k++ ) {
				$r = ZCC_Invoice_Copy::walk_step();
			}
			$this->assertSame( array( 'no_answer', 0 ), array( $r['note'], ZCC_Invoice_Copy::walk()['done_at'] ), 'it stays at that page' );
			ZCC_FreshBooks::$client->cut = false;
			ZCC_Test_Copy::walk();
			$this->assertSame( array( '', 250 ), array( ZCC_Invoice_Copy::why_code(), count( $db->ids() ) ) );
		} finally {
			ZCC_Test_Copy::tear_down();
		}
	}

	public function test_an_empty_list_is_a_real_none(): void {
		foreach ( array( array( 'response' => array( 'result' => array( 'invoices' => array(), 'pages' => 0 ) ) ), array( 'invoices' => array() ) ) as $answer ) {
			ZCC_FreshBooks::flush_memo();
			ZCC_FreshBooks::$client = new ZCC_Late_One_Answer( $answer );
			$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO ) );
			$this->assertSame( array( true, 0, '' ), array( $t['success'], $t['units_total'], $t['error'] ) );
		}
	}

	public function test_a_list_without_its_envelope_is_still_read(): void {
		$one = ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'date_paid' => '2026-01-05', 'lines' => array( array( 'Widget A', '', 2, 500 ) ) ) );
		foreach ( array( array( $one ), array( 'invoices' => array( $one ), 'pages' => 1 ) ) as $answer ) {
			ZCC_FreshBooks::flush_memo();
			ZCC_FreshBooks::$client = new ZCC_Late_One_Answer( $answer );
			$this->assertSame( 2, ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => self::FROM, 'date_end' => self::TO ) )['units_total'] );
		}
	}

	/* ── one invoice, opened in the app ──────────────────────────────────── */

	private static function said( callable $look ) {
		try {
			$inv = $look();
			return null === $inv ? 'none' : (int) $inv['id'];
		} catch ( RuntimeException $e ) {
			return 'unreadable';
		}
	}

	/** @dataProvider no_list */
	public function test_an_invoice_is_not_said_to_be_missing_when_it_could_not_be_looked_for( $answer ): void {
		$this->assertSame( 'unreadable', self::said( static function () use ( $answer ) { return ZCC_FreshBooks::numbered( $answer, '1007' ); } ), 'by number' );
		$this->assertSame( 'unreadable', self::said( static function () use ( $answer ) { return ZCC_FreshBooks::invoice_in( $answer ); } ), 'by id' );
	}

	public function test_one_invoice_that_is_there_and_one_that_is_not(): void {
		$inv = ZCC_Test_Billing::invoice( 7, '2026-01-05' );
		$in  = static function ( array $result ): array { return array( 'response' => array( 'result' => $result ) ); };
		$err = static function ( int $no, string $words ): array { return array( 'response' => array( 'errors' => array( array( 'errno' => $no, 'message' => $words ) ) ) ); };
		$one = static function ( $answer ) { return self::said( static function () use ( $answer ) { return ZCC_FreshBooks::invoice_in( $answer ); } ); };
		$num = static function ( array $invoices ) use ( $in ) { return self::said( static function () use ( $in, $invoices ) { return ZCC_FreshBooks::numbered( $in( array( 'invoices' => $invoices ) ), '1007' ); } ); };
		$this->assertSame( array( 7, 'none', 'unreadable' ), array( $one( $in( array( 'invoice' => $inv ) ) ), $one( $err( 1012, 'Invoice not found.' ) ), $one( $err( 1003, 'The server is busy.' ) ) ), 'only the billing system itself says there is none' );
		$this->assertSame( array( 7, 'none', 'none', 'none' ), array( $num( array( $inv ) ), $num( array() ), $num( array( array( 'vis_state' => 1 ) + $inv ) ), $num( array( array( 'invoice_number' => '10071' ) + $inv ) ) ) );
		$this->assertSame( 8, $num( array( array( 'vis_state' => 2 ) + $inv, array( 'id' => 8, 'invoiceid' => 8, 'invoice_number' => '0001007' ) + $inv ) ), 'the live one before an archived one' );
	}

	public function test_an_invoice_is_not_missing_because_nothing_is_connected(): void {
		ZCC_FreshBooks::$client = new stdClass();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$a = ZCC_Invoice_View::answer( ZCC_Test_World::ADMIN, '1007', 'review' );
		$this->assertSame( array( false, 'unreadable' ), array( $a['ok'], $a['why'] ) );
	}

	/* ── the invoice copy ────────────────────────────────────────────────── */

	public function test_the_copy_never_calls_itself_complete_on_an_answer_without_a_list(): void {
		list( $billing ) = ZCC_Test_Copy::set_up( 'on' );
		try {
			foreach ( array( null, array( 'maintenance' ), array( 'error' => 'busy' ), array( array( 'id' => 1 ), 'cut off' ) ) as $answer ) {
				ZCC_FreshBooks::$client = new ZCC_Late_One_Answer( $answer );
				$r = ZCC_Invoice_Copy::walk_step();
				$w = ZCC_Invoice_Copy::walk();
				$this->assertSame( array( 'no_answer', true, 0, 'loading' ), array( $r['note'], $r['more'], $w['done_at'], ZCC_Invoice_Copy::why_code() ) );
			}
			ZCC_FreshBooks::$client = $billing;
			ZCC_Test_Copy::walk();
			$this->assertSame( '', ZCC_Invoice_Copy::why_code(), 'and it carries on where it stood' );
		} finally {
			ZCC_Test_Copy::tear_down();
		}
	}

	/* ── how long a read may wait ────────────────────────────────────────── */

	public function test_the_sign_in_is_never_cut_short(): void {
		$cut = static function ( string $url, $had = 30 ) {
			$args = ZCC_FreshBooks::shorter_wait( null === $had ? array() : array( 'timeout' => $had ), $url, 8.0 );
			return $args['timeout'] ?? null;
		};
		$this->assertSame( array( 8.0, 8.0, 5.0 ), array( $cut( 'https://api.example.com/accounting/account/a/invoices/invoices?page=1' ), $cut( 'https://api.example.com/x', null ), $cut( 'https://api.example.com/x', 5 ) ) );
		foreach ( array( 'https://api.example.com/auth/oauth/token', 'https://login.example.com/oauth2/v4/token', 'https://api.example.com/token?x=1' ) as $url ) {
			$this->assertSame( 30, $cut( $url ), $url );
		}
		$this->assertSame( 8.0, $cut( 'https://api.example.com/auth/api/v1/users/me' ), 'an ordinary read whose address has "auth" in it' );
	}
}
