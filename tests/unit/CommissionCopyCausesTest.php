<?php
/**
 * Why the invoice copy and the billing system differ (ZCC_Copy_Check::causes()), and how the checks keep and show it.
 *
 *   - One cause for each invoice that differs, the worst of its windows: what the copy missed is its fault; what changed
 *     since it caught up, what the calendar changed, and what the billing system changed without a new time are not.
 *   - Nothing is guessed: a time that cannot be read, or that a night in autumn has twice, is "not clear".
 *   - A re-check asks for at most three single invoices; a check after a live count asks for none.
 *   - Causes, counts and minutes are kept and shown: never a name, a number of an invoice or an amount.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-copy-admin.php';

final class CommissionCopyCausesTest extends TestCase {

	/** The copy caught up on 5 Dec 2026, 11:00 UTC = 6:00 in the billing system's zone; "now" is an hour later. */
	const CAUGHT = 1796468400, NOW = 1796472000;

	protected function setUp(): void {
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'] );
	}

	/** One invoice, last changed on 1 Dec, sent and unpaid. */
	private static function inv( array $o = array(), int $id = 7 ): array {
		return ZCC_Test_Billing::invoice( $id, '2026-12-01', $o + array( 'updated' => '2026-12-01 09:00:00', 'v3_status' => 'sent', 'status' => 2, 'owed' => 300, 'lines' => array( array( 'Widget A', '', 3, 300 ) ) ) );
	}

	private static function read( ?array $inv, string $key = 'w' ): array {
		return array( array( 'key' => $key, 'invoices' => array_values( array_filter( array( $inv ) ) ) ) );
	}

	/** The one cause of a pair: "missed 40" with the minutes, else the word. */
	private static function cause( ?array $live, ?array $copy, array $o = array() ): string {
		$same = static function ( array $i ): array { return $i; };
		$o   += array( 'held' => static function (): array { return array(); } );   // the copy holds nothing outside its windows
		$c    = ZCC_Copy_Check::causes( self::read( $live ), self::read( $copy ), $same, array_key_exists( 'caught', $o ) ? $o['caught'] : self::CAUGHT, $o['now'] ?? self::NOW, $o['live_first'] ?? false, $o['held'], $o['ask'] ?? null );
		return implode( ' ', array_keys( $c['why'] ) ) . ( null === $c['missed_min'] ? '' : ' ' . $c['missed_min'] );
	}

	public function causes(): array {
		$paid = array( 'v3_status' => 'paid', 'status' => 4, 'date_paid' => '2026-12-05', 'owed' => 0 );
		$at   = static function ( string $when, array $o = array() ): array { return self::inv( array( 'updated' => $when ) + $o ); };
		$was  = self::inv();
		return array(
			'paid at 5:20, before the copy caught up at 6:00' => array( 'missed 40', $at( '2026-12-05 05:20:00', $paid ), $was ),
			'made at 5:20, and the copy has none'             => array( 'missed 40', $at( '2026-12-05 05:20:00' ), null ),
			'paid at 6:30, after it'                          => array( 'newer', $at( '2026-12-05 06:30:00', $paid ), $was ),
			'made at 6:30'                                    => array( 'newer', $at( '2026-12-05 06:30:00' ), null ),
			'changed a minute before it caught up'            => array( 'newer', $at( '2026-12-05 05:59:00', $paid ), $was ),
			'overdue since the date passed'                   => array( 'overdue', self::inv( array( 'v3_status' => 'overdue' ) ), $was ),
			'viewed, and no new time'                         => array( 'status', self::inv( array( 'v3_status' => 'viewed' ) ), $was ),
			'no longer overdue, and no new time'              => array( 'status', $was, self::inv( array( 'v3_status' => 'overdue' ) ) ),
			'paid, and no new time'                           => array( 'silent', self::inv( $paid ), $was ),
			'another quantity, and no new time'               => array( 'silent', self::inv( array( 'lines' => array( array( 'Widget A', '', 4, 300 ) ) ) ), $was ),
			'only the copy lists it, and nobody asked'        => array( 'unclear', null, $was ),
			'the copy is newer than a read made after it'     => array( 'unclear', $was, $at( '2026-12-05 05:00:00', $paid ) ),
			'a time that is none'                             => array( 'unclear', $at( 'yesterday', $paid ), $was ),
			'the copy\'s time is none'                        => array( 'unclear', $at( '2026-12-05 05:20:00', $paid ), $at( '' ) ),
			'a time ten minutes ahead of now'                 => array( 'unclear', $at( '2026-12-05 07:10:00', $paid ), $was ),
			'a time three minutes ahead of now: two clocks'   => array( 'newer', $at( '2026-12-05 07:03:00', $paid ), $was ),
		);
	}

	/** @dataProvider causes */
	public function test_each_difference_has_one_cause( string $cause, ?array $live, ?array $copy ): void {
		$this->assertSame( $cause, self::cause( $live, $copy ) );
	}

	public function test_what_the_copy_got_while_the_check_ran_is_no_fault(): void {
		$paid = self::inv( array( 'v3_status' => 'paid', 'updated' => '2026-12-05 05:00:00' ) );
		$this->assertSame( 'older', self::cause( self::inv(), $paid, array( 'live_first' => true ) ), 'the live answer was read first' );
	}

	public function test_never_caught_up_is_not_clear(): void {
		$this->assertSame( 'unclear', self::cause( self::inv( array( 'updated' => '2026-12-05 05:20:00' ) ), null, array( 'caught' => null ) ) );
	}

	public function test_the_copys_own_rows_are_looked_in(): void {
		$paid = self::inv( array( 'v3_status' => 'paid', 'date_paid' => '2026-12-05', 'updated' => '2026-12-05 05:00:00' ) );
		$held = static function ( array $doc ): callable { return static function ( array $ids ) use ( $doc ): array { return array_fill_keys( $ids, $doc ); }; };
		$this->assertSame( 'missed 60', self::cause( $paid, null, array( 'held' => $held( self::inv() ) ) ), 'it holds the unpaid version, which its paid window does not list' );
		$this->assertSame( 'list', self::cause( $paid, null, array( 'held' => $held( $paid ) ) ), 'it holds the same: archived, say' );
		$this->assertSame( 'unclear', self::cause( $paid, null, array( 'held' => null ) ), 'nobody looked' );
		$this->expectException( LogicException::class );
		self::cause( $paid, null, array( 'held' => static function () { throw new LogicException( 'unreadable' ); } ) );   // never "the copy has none"
	}

	public function test_an_invoice_only_the_copy_lists_is_asked_for_once(): void {
		$was   = self::inv( array( 'v3_status' => 'paid', 'date_paid' => '2026-12-02' ) );
		$asked = 0;
		$ask   = static function ( $now ) use ( &$asked ): callable { return static function ( string $id ) use ( $now, &$asked ) { $asked++; return $now; }; };
		$undone = self::inv( array( 'updated' => '2026-12-05 05:00:00' ) );
		$this->assertSame( 'missed 60', self::cause( null, $was, array( 'ask' => $ask( $undone ) ) ), 'the payment was taken back, and the copy never heard' );
		$this->assertSame( 'unclear', self::cause( null, $was, array( 'ask' => $ask( null ) ) ) );
		$this->assertSame( 'unclear', self::cause( null, $was, array( 'ask' => $ask( self::inv( array(), 8 ) ) ) ), 'another invoice is no answer' );
		$asked = 0;
		$two   = array_merge( self::read( null ), self::read( null, 'w2' ) );
		$c     = ZCC_Copy_Check::causes( $two, array_merge( self::read( $was ), self::read( $was, 'w2' ) ), static function ( $i ) { return $i; }, self::CAUGHT, self::NOW, false, null, $ask( $undone ) );
		$this->assertSame( array( array( 'missed' => 1 ), 1 ), array( $c['why'], $asked ), 'two windows, one invoice, one question' );
	}

	public function test_the_worst_cause_of_an_invoices_windows_and_the_longest_miss(): void {
		$same  = static function ( $i ) { return $i; };
		$early = self::inv( array( 'v3_status' => 'partial', 'updated' => '2026-12-05 02:00:00' ), 8 );
		$late  = self::inv( array( 'v3_status' => 'paid', 'updated' => '2026-12-05 05:20:00' ) );
		$c     = ZCC_Copy_Check::causes( array( array( 'key' => 'w', 'invoices' => array( $late, $early, self::inv( array( 'v3_status' => 'overdue' ), 9 ) ) ) ), array( array( 'key' => 'w', 'invoices' => array( self::inv(), self::inv( array(), 8 ), self::inv( array(), 9 ) ) ) ), $same, self::CAUGHT, self::NOW, false );
		$this->assertSame( array( 'why' => array( 'missed' => 2, 'overdue' => 1 ), 'missed_min' => 240 ), $c, 'worst first' );
		$this->assertSame( array( 'why' => array( 'unclear' => 1 ), 'missed_min' => null ), ZCC_Copy_Check::causes( self::read( self::inv() ), self::read( self::inv() ), $same, self::CAUGHT, self::NOW, false ), 'nothing shows where: never no reason at all' );
		$this->assertSame( array( 'unclear' => 1 ), ZCC_Copy_Check::causes( self::read( self::inv() ), self::read( self::inv(), 'other' ), $same, self::CAUGHT, self::NOW, false )['why'], 'other windows were read' );
	}

	public function test_a_night_that_has_an_hour_twice(): void {
		$night = strtotime( '2026-11-01 06:10:00 UTC' );   // 1:10 in the zone, after the clocks went back
		$was   = self::inv( array( 'updated' => '2026-10-30 09:00:00' ) );
		$at    = static function ( string $when ): array { return self::inv( array( 'updated' => $when, 'v3_status' => 'paid' ) ); };
		$o     = array( 'caught' => $night, 'now' => $night + 3600 );
		$this->assertSame( 'unclear', self::cause( $at( '2026-11-01 01:40:00' ), $was, $o ), 'before the catch-up or after it: nobody can say' );
		$this->assertSame( 'missed 40', self::cause( $at( '2026-11-01 00:30:00' ), $was, array( 'caught' => strtotime( '2026-11-01 05:10:00 UTC' ) ) + $o ), '00:30 comes once' );
		$this->assertSame( 'unclear', self::cause( $at( '2026-11-01 01:20:00' ), self::inv( array( 'updated' => '2026-11-01 01:20:00' ) ), $o ), 'the same clock time may be an hour apart' );
	}

	public function test_the_billing_systems_zone(): void {
		$at = static function ( $v ): ?int { return ZCC_Copy_Check::changed_at( array( 'updated' => $v ) ); };
		$this->assertSame( array( strtotime( '2026-12-05 11:30:00 UTC' ), strtotime( '2026-07-05 10:30:00 UTC' ) ), array( $at( '2026-12-05 06:30:00' ), $at( '2026-07-05 06:30:00' ) ) );
		foreach ( array( '2026-12-05', null, array(), '2026-13-45 99:99:99', "2026-12-05 06:30:00\n x" ) as $bad ) {
			$this->assertNull( $at( $bad ), json_encode( $bad ) );
		}
		$GLOBALS['zdz_test_filters']['zcc_billing_updated_zone'] = static function () { return 'UTC'; };
		$this->assertSame( strtotime( '2026-12-05 06:30:00 UTC' ), $at( '2026-12-05 06:30:00' ), 'a billing system with another zone' );
		$GLOBALS['zdz_test_filters']['zcc_billing_updated_zone'] = static function () { return 'Nowhere/Here'; };
		$this->assertNull( $at( '2026-12-05 06:30:00' ), 'a zone that is none: no time, so not clear' );
	}

	/* ── on a site ───────────────────────────────────────────────────────── */

	private static function kept( string $option ): array {
		return (array) ZCC_Test_Copy::option( $option );
	}

	/** The ledger caught up at T0 = 10 Feb 2026, noon UTC = 7:00 in the billing system's zone; "now" is a minute later. */
	private function site( string $switch, callable $do ): void {
		list( $billing, $db ) = ZCC_Test_Copy::set_up( $switch );
		ZCC_Test_Copy::trusted( $billing );
		try {
			$do( $billing, $db );
		} finally {
			ZCC_Test_Copy::tear_down();
		}
	}

	private const JOB = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'date_basis' => 'issued', 'also_paid' => true );

	public function test_a_check_after_a_live_count_keeps_why(): void {
		$this->site( 'shadow', function ( ZCC_Test_Billing $billing ): void {
			$billing->docs[4]['v3_status'] = 'overdue';
			$billing->docs[1] = array( 'date_paid' => '', 'v3_status' => 'sent', 'updated' => '2026-02-10 06:15:00' ) + $billing->docs[1];
			$billing->docs[1]['v3_status'] = 'sent';
			ZCC_ZANA_Bridge::unit_counts_for_zana( self::JOB );
			$billing->asked = array();
			$this->assertSame( array( 'commission.units' => 'differs ids' ), ZCC_Copy_Check::run_queued() );
			$this->assertSame( array(), $billing->asked, 'a person\'s request asks for nothing more' );
			$row = ZCC_Copy_Check::rows( 'shadow' )[0];
			$this->assertSame( array( array( 'missed' => 1, 'overdue' => 1 ), 'differs', 45 ), array( $row['why'], $row['answer'], $row['missed_min'] ) );
			$this->assertSame( array( 'missed' => 1 ), ZCC_Copy_Check::status()['shadow']['why'], 'a check is tallied under its worst cause' );
			$this->assertSame( 'Missed by the copy: 1 (' . ZCC_Invoice_Copy::ago( 45 * 60 ) . ' before it was up to date). Marked overdue by the date: 1. The count differed.', ZCC_Copy_Admin::why_differs_words( $row ) );
			$this->assertStringContainsString( 'Why they differed, by the worst cause of each check: Missed by the copy: 1.', ZCC_Copy_Admin::tally_words( ZCC_Copy_Check::status()['shadow'] ) );
			$kept = json_encode( self::kept( ZCC_Copy_Check::SHADOW_OPTION ) );
			foreach ( array( 'Example', 'Widget', '1001', '1004', '500', '900' ) as $x ) {
				$this->assertStringNotContainsString( $x, $kept, $x );
			}
		} );
	}

	public function test_a_check_that_found_the_same_keeps_no_reason(): void {
		$this->site( 'shadow', function (): void {
			ZCC_ZANA_Bridge::unit_counts_for_zana( self::JOB );
			$this->assertSame( array( 'commission.units' => 'same' ), ZCC_Copy_Check::run_queued() );
			$this->assertArrayNotHasKey( 'why', ZCC_Copy_Check::rows( 'shadow' )[0] );
			$this->assertSame( '', ZCC_Copy_Admin::why_differs_words( ZCC_Copy_Check::rows( 'shadow' )[0] ) );
			$this->assertStringNotContainsString( 'Why', ZCC_Copy_Admin::tally_words( ZCC_Copy_Check::status()['shadow'] ) );
		} );
	}

	public function test_a_recheck_asks_for_what_only_the_copy_lists(): void {
		$this->site( 'on', function ( ZCC_Test_Billing $billing ): void {
			// archived a day before the copy caught up, and the copy still lists it: an invoice it missed
			$billing->docs[4] = array( 'vis_state' => 2, 'updated' => '2026-02-09 07:00:00' ) + $billing->docs[4];
			$this->assertSame( 'differs ids', ZCC_Copy_Check::recheck_run( 'commission.units', self::JOB ) );
			$one = array_values( array_filter( $billing->asked, static function ( $a ) { return 'one' === $a[0]; } ) );
			$this->assertSame( array( array( 'one', 4 ) ), $one );
			$row = ZCC_Copy_Check::rows( 'recheck' )[0];
			$this->assertSame( array( array( 'missed' => 1 ), 1440 ), array( $row['why'], $row['missed_min'] ) );
		} );
	}

	public function test_a_recheck_asks_for_three_at_most_and_none_when_time_is_up(): void {
		$this->site( 'on', function ( ZCC_Test_Billing $billing ): void {
			foreach ( array( 4, 7, 9, 11, 13 ) as $id ) {
				unset( $billing->docs[ $id ] );
			}
			ZCC_Copy_Check::recheck_run( 'commission.units', self::JOB );
			$this->assertCount( ZCC_Copy_Check::ASK_MAX, array_filter( $billing->asked, static function ( $a ) { return 'one' === $a[0]; } ) );
			$this->assertSame( array( 'unclear' => 5 ), ZCC_Copy_Check::rows( 'recheck' )[0]['why'], 'gone from the billing system: it does not say when' );
			ZCC_Invoice_Copy::$now += 21600;
			ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
			ZCC_FreshBooks::flush_memo();
			$billing->asked         = array();
			ZCC_Copy_Check::$budget = ZCC_FreshBooks::DEADLINE_MIN_S + 0.9;
			ZCC_Copy_Check::recheck_run( 'commission.units', self::JOB );
			$this->assertSame( array(), array_filter( $billing->asked, static function ( $a ) { return 'one' === $a[0]; } ) );
		} );
	}

	public function test_the_copys_rows_by_id(): void {
		$this->site( 'on', function ( ZCC_Test_Billing $billing, ZCC_Test_Copy_DB $db ): void {
			$this->assertSame( array( 1, 6 ), array_keys( ZCC_Invoice_Copy::held_docs( array( '1', 6, 0, -4, 999, 'x' ) ) ), 'a deleted one too; what it does not hold is left out' );
			$this->assertSame( array(), ZCC_Invoice_Copy::held_docs( array() ) );
			$db->fail = '/SELECT invoice_id, doc_json/';
			$this->expectException( RuntimeException::class );
			ZCC_Invoice_Copy::held_docs( array( 1 ) );
		} );
	}

	public function test_the_list_shows_only_causes_it_knows(): void {
		$this->site( 'on', function (): void {
			$GLOBALS['zdz_test_options'][ ZCC_Copy_Check::RECHECK_OPTION ] = array( 'why' => array( 'missed' => 'many', 'newer' => 2 ), 'last' => array( array( 'at' => 1, 'verdict' => 'differs ids', 'why' => array( '<b>' => 3, 'newer' => 2, 'missed' => 1, 'list' => -1 ), 'answer' => '<i>', 'missed_min' => 'long' ) ) );
			$row = ZCC_Copy_Check::rows( 'recheck' )[0];
			$this->assertSame( array( array( 'missed' => 1, 'newer' => 2 ), '', null ), array( $row['why'], $row['answer'], $row['missed_min'] ) );
			$this->assertSame( array( 'newer' => 2 ), ZCC_Copy_Check::status()['recheck']['why'] );
			$this->assertSame( ZCC_Copy_Check::CAUSES, array_keys( ZCC_Copy_Admin::causes() ), 'a name and a meaning for each, in the same order' );
		} );
	}
}
