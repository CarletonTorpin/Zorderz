<?php
/**
 * Counting what was sold from an old copy while the billing system cannot be read.
 *
 *   - Only for an asker that says it will show how old the count is (stale_ok), only for what was sold, and only when the
 *     copy's age is the one thing against it: at most 14 days, and not for a time it knows nothing of.
 *   - The billing system is asked first, unless the asker says it has just failed; an answer of its own always wins.
 *   - Pay never: commission, pay per piece, month locks and the paid count wait for the billing system, whatever is sent.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
foreach ( array( 'copy-admin', 'items-sold', 'rest' ) as $zcc_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_part . '.php';
}

final class CommissionStaleCountTest extends TestCase {

	const JANUARY = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' );
	const SOLD    = self::JANUARY + array( 'date_basis' => 'issued', 'stale_ok' => true );
	const DAY     = 86400;

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		list( $this->billing ) = ZCC_Test_Copy::set_up( 'on' );
		ZCC_Test_Copy::trusted( $this->billing );
		$this->old( self::DAY );
		$this->billing->fail = 'down';
	}

	protected function tearDown(): void {
		ZCC_Test_Copy::tear_down();
	}

	/** The ledger last caught up this long ago. */
	private function old( int $seconds ): void {
		ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now - $seconds );
	}

	private static function ask( array $payload ): array {
		ZCC_FreshBooks::flush_memo();
		return ZCC_ZANA_Bridge::unit_counts_for_zana( $payload );
	}

	private function assertStale( array $t, string $why = '' ): void {
		$this->assertSame( array( true, 'issued', array( 'widget-b' => 4, 'widget-a' => 11 ), 15, 'copy', true ), array( $t['success'], $t['date_basis'], $t['counts'], $t['units_total'], $t['source'], $t['stale'] ?? null ), $why );
		$this->assertArrayNotHasKey( 'source_why', $t );
		$this->assertArrayNotHasKey( 'paid_basis', $t );
	}

	private function assertWaits( array $t, string $why = '' ): void {
		$this->assertSame( array( false, true, false, 0 ), array( $t['success'], $t['fetch_failed'] ?? null, isset( $t['stale'] ), $t['units_total'] ), $why );
	}

	public function test_what_was_sold_is_counted_from_the_old_copy_and_says_so(): void {
		$t = self::ask( self::SOLD );
		$this->assertStale( $t );
		$this->assertSame( ZCC_Invoice_Copy::$now - self::DAY, $t['complete_up_to'] );
		$this->assertArrayNotHasKey( 'paid_waits', $t, 'the paid count was not asked for' );
		$this->assertNotSame( array(), $this->billing->asked, 'the billing system was asked first' );
		$both = self::ask( self::SOLD + array( 'also_paid' => true ) );
		$this->assertStale( $both );
		$this->assertTrue( $both['paid_waits'] );
	}

	public function test_an_asker_that_was_just_failed_does_not_wait_again(): void {
		$this->billing->asked = array();
		$this->assertStale( self::ask( self::SOLD + array( 'billing_down' => true ) ) );
		$this->assertSame( array(), $this->billing->asked );
		// when the copy cannot stand in, the billing system is tried after all
		$this->old( 15 * self::DAY );
		$this->billing->fail = '';
		$t = self::ask( self::SOLD + array( 'billing_down' => true ) );
		$this->assertSame( array( 'live', 15, false ), array( $t['source'], $t['units_total'], isset( $t['stale'] ) ) );
	}

	public function test_an_answer_of_the_billing_system_always_wins(): void {
		$this->billing->fail = '';
		$t = self::ask( self::SOLD + array( 'also_paid' => true ) );
		$this->assertSame( array( 'live', 'untrusted', false, true ), array( $t['source'], $t['source_why'], isset( $t['stale'] ), $t['paid_basis']['success'] ) );
		// the sold count came, the paid one beside it did not: it is kept, and says so
		$this->billing->fail    = '';
		ZCC_FreshBooks::$client = new class( $this->billing ) {
			private $b;
			public function __construct( $b ) { $this->b = $b; }
			public function get_invoices( array $p ) { return '2026-01-01' === $p['search[date_min]'] ? $this->b->get_invoices( $p ) : null; }
		};
		$t = self::ask( self::SOLD + array( 'also_paid' => true ) );
		$this->assertSame( array( 'live', 15, false, false ), array( $t['source'], $t['units_total'], $t['paid_basis']['success'], isset( $t['stale'] ) ) );
	}

	public function test_an_asker_that_does_not_say_it_will_show_the_age_waits(): void {
		foreach ( array( array(), array( 'stale_ok' => false ), array( 'stale_ok' => 'maybe' ), array( 'billing_down' => true ), array( 'stale_ok' => array( true ) ) ) as $o ) {
			$this->assertWaits( self::ask( $o + self::JANUARY + array( 'date_basis' => 'issued' ) ), json_encode( $o ) );
		}
	}

	public function test_only_when_the_copys_age_is_its_one_fault(): void {
		$this->old( 14 * self::DAY );
		$this->assertStale( self::ask( self::SOLD ), '14 days' );
		$this->old( 14 * self::DAY + 1 );
		$this->assertWaits( self::ask( self::SOLD ), 'and a second' );
		$this->old( self::DAY );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$this->assertWaits( self::ask( self::SOLD ), 'only compared' );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
		$this->assertWaits( self::ask( self::SOLD ), 'switched off' );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'on';
		$this->assertStale( self::ask( self::SOLD ) );
		ZCC_Test_Copy::ledger( null );
		$this->assertWaits( self::ask( self::SOLD ), 'never caught up' );
		$this->old( self::DAY );
		ZCC_Invoice_Copy::mark_dirty( 'write' );
		$this->assertWaits( self::ask( self::SOLD ), 'something in it was not kept' );
	}

	public function test_a_copy_that_cannot_be_read_does_not_answer(): void {
		$GLOBALS['wpdb']->fail = '/^SELECT doc_json/';
		$this->assertWaits( self::ask( self::SOLD ) );
		$this->assertWaits( self::ask( self::SOLD + array( 'billing_down' => true ) ) );
	}

	public function test_not_for_a_time_the_copy_knows_nothing_of(): void {
		$this->old( 5 * self::DAY );   // complete up to 5 Feb 2026
		$this->assertWaits( self::ask( array( 'date_start' => '2026-02-06', 'date_end' => '2026-02-10' ) + self::SOLD ), 'no guess of 0' );
		$t = self::ask( array( 'date_start' => '2026-02-01', 'date_end' => '2026-02-10' ) + self::SOLD );
		$this->assertSame( array( true, 1 ), array( $t['stale'], $t['units_total'] ) );
		$ask = array( 'date_start' => '2026-01-01', 'date_end' => '2026-12-31' ) + self::SOLD;
		$two = array( array( 'from' => '2026-01-01', 'to' => '2026-01-31' ), array( 'from' => '2026-02-01', 'to' => '2026-02-28' ) );
		$this->assertSame( array( 15, 1 ), array_column( self::ask( $ask + array( 'parts' => $two ) )['parts'], 'units_total' ) );
		$this->assertCount( 3, self::ask( $ask + array( 'parts' => array_merge( $two, array( array( 'from' => '2026-12-01', 'to' => '2026-12-31' ) ) ) ) )['parts'], 'a month to come is 0 wherever it is read' );
		$week = array( array( 'from' => '2026-02-06', 'to' => '2026-02-08' ) );
		$t = self::ask( $ask + array( 'parts' => array_merge( $two, $week ) ) );
		$this->assertSame( array( true, false ), array( $t['stale'], isset( $t['parts'] ) ), 'one part it cannot know: no parts, and the total stands' );
	}

	public function test_a_recent_window_of_a_good_copy(): void {
		$this->old( 3600 );   // trusted, but over 15 minutes old
		$t = self::ask( array( 'date_start' => '2026-02-05', 'date_end' => '2026-02-10' ) + self::SOLD );
		$this->assertSame( array( true, 'copy', true ), array( $t['success'], $t['source'], $t['stale'] ) );
		$this->old( 60 );
		$this->assertArrayNotHasKey( 'stale', self::ask( self::SOLD ), 'an up to date copy answers as ever' );
	}

	/* ── never for pay ───────────────────────────────────────────────────── */

	public function test_the_paid_count_waits(): void {
		foreach ( array( array( 'date_basis' => 'paid' ), array( 'date_basis' => '' ), array( 'date_basis' => 'when paid' ), array( 'date_basis' => null ) ) as $o ) {
			foreach ( array( array(), array( 'billing_down' => true ) ) as $down ) {
				$this->assertWaits( self::ask( $o + $down + self::SOLD ), json_encode( $o ) );
			}
		}
	}

	public function test_commission_and_pay_per_piece_wait_whatever_is_sent(): void {
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$keys = array( 'stale_ok' => true, 'billing_down' => true, 'date_basis' => 'issued' ) + self::JANUARY;
		$c    = ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL' ) + $keys );
		$this->assertSame( array( false, false ), array( $c['success'], isset( $c['amount'] ) ) );
		$this->assertStringContainsString( 'could not be loaded', $c['error'] );
		$this->assertTrue( ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::JANUARY['date_start'], self::JANUARY['date_end'] )['fetch_failed'] );
		$this->assertTrue( ZCC_Installer_Pay::count_units( 'ALL', self::JANUARY['date_start'], self::JANUARY['date_end'] )['fetch_failed'] );
		$this->assertFalse( ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' )['ok'] );
		$r = ZCC_REST::units( new WP_REST_Request( array( 'period' => '2026-01' ) + $keys ) );
		$this->assertWaits( $r instanceof WP_REST_Response ? $r->get_data() : $r, 'the app\'s own screen shows no age, so it never asks' );
		ZCC_Items_Sold::$now = strtotime( '2026-01-31 12:00:00 UTC' );
		$this->assertNull( ZCC_Items_Sold::refresh() );
		ZCC_Items_Sold::$now = null;
	}

	/** Who may even say the word: the count verb and the copy itself. No file that works out money. */
	public function test_nothing_that_pays_knows_the_old_copy(): void {
		$dir   = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/';
		$knows = array();
		foreach ( array_merge( glob( $dir . '*.php' ), glob( $dir . 'includes/*.php' ) ) as $f ) {
			$code = '';
			foreach ( token_get_all( (string) file_get_contents( $f ) ) as $t ) {
				$code .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? ' ' : $t[1] ) : $t;
			}
			if ( preg_match( '/stale_ok|billing_down|stale_from|stale_answer|STALE_MAX/', $code ) ) {
				$knows[] = basename( $f );
			}
		}
		$this->assertSame( array( 'class-zcc-invoice-copy.php', 'class-zcc-paid-recent.php', 'class-zcc-zana-bridge.php' ), $knows, 'ZCC_Paid_Recent is the list of paid invoices for Surveys: no figure' );
		$m    = new ReflectionMethod( 'ZCC_ZANA_Bridge', 'commission_calc_for_zana' );
		$body = implode( '', array_slice( (array) file( (string) $m->getFileName() ), $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		$this->assertDoesNotMatchRegularExpression( '/stale|billing_down|with_source|count_plan/', $body );
	}

	/* ── how long, and what is kept ──────────────────────────────────────── */

	/** A slow day is no outage: an asker who takes an old copy waits for a request as long as any other. */
	public function test_an_old_copy_shortens_no_wait(): void {
		$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-zana-bridge.php' );
		$this->assertDoesNotMatchRegularExpression( '/with_wait|with_deadline|http_request_args|timeout/', $code );
		$this->assertFalse( method_exists( 'ZCC_FreshBooks', 'with_wait' ) );
	}

	public function test_such_an_answer_is_tallied_apart_and_never_checked_again(): void {
		$GLOBALS['zdz_test_options'][ ZCC_Copy_Check::ANSWERS_OPTION ] = array();
		self::ask( self::SOLD );
		$a = ZCC_Copy_Check::status();
		$this->assertSame( array( 0, 0, 1 ), array( $a['copy'], $a['live'], $a['stale'] ) );
		$this->assertSame( array(), ZCC_Copy_Check::run_queued() );
		$this->assertStringContainsString( '1 more came from an older copy', self::words( 'answers_words', $a ) );
		$st = ZCC_Invoice_Copy::status();
		$this->assertStringContainsString( 'says how old it is', ZCC_Copy_Admin::now_words( $st ) );
		$this->old( 15 * self::DAY );
		$this->assertStringNotContainsString( 'says how old it is', ZCC_Copy_Admin::now_words( ZCC_Invoice_Copy::status() ) );
	}

	private static function words( string $method, array $arg ): string {
		$m = new ReflectionMethod( 'ZCC_Copy_Admin', $method );
		$m->setAccessible( true );
		return (string) $m->invoke( null, $arg );
	}

	public function test_the_shared_device_and_an_account_without_the_right_get_nothing(): void {
		foreach ( array( array( 'is_kiosk' => true ), array( 'tier' => 'staff', 'requesting_user_id' => ZCC_Test_World::STAFF ) ) as $who ) {
			$t = self::ask( $who + self::SOLD );
			$this->assertSame( array( true, false, array() ), array( $t['denied'], isset( $t['stale'] ), $t['counts'] ) );
		}
	}
}
