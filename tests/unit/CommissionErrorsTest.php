<?php
/**
 * "Errors and omissions" on the Commission settings (ZCC_Errors::compare() and what it is made of): what a month's page is,
 * what was locked and what was only shown, each kind of problem and what is none, the sums, the marks, and what one invoice
 * looks like beside what the app said of it. Every person, number, and sum here is made up.
 *
 * @package Zorderz\Commission
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, null === $ts ? time() : $ts ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-period.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-statement.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-invoice-copy.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-errors.php';

final class CommissionErrorsTest extends TestCase {

	const PEOPLE = array(
		7 => array( 'name' => 'Alex Reed', 'code' => 'AR', 'rate' => 10.0, 'earns' => true ),
		8 => array( 'name' => 'Jordan Lee', 'code' => 'JL', 'rate' => null, 'earns' => true ),
		9 => array( 'name' => 'Sam Moss', 'code' => 'SM', 'rate' => 5.0, 'earns' => false ),
		5 => array( 'name' => 'Bo Hall', 'code' => 'BH', 'rate' => null, 'job' => true, 'earns' => true ),   // so much a job
	);

	private $saved = array();
	private $aid   = 0;

	protected function setUp(): void {
		foreach ( array( 'zdz_test_options' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options'] = array( 'date_format' => 'M j, Y', 'time_format' => 'g:i a' );
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $k => $v ) {
			$GLOBALS[ $k ] = $v;
		}
		ZDZ_Business_Profile::flush();
	}

	/* ── what the app kept ── */

	private static function noon( string $day ): int { return (int) strtotime( $day . ' 18:00:00 UTC' ); }

	/** One page of one month: its invoices as [ id => what differs from a plain sale of 1,000 at 100 ]. */
	private function page( int $uid, string $month, string $made, array $inv, array $flags = array(), string $start = '', string $end = '' ): array {
		$rows = array();
		foreach ( $inv as $id => $more ) {
			$rows[ $id ] = $more + array( 'num' => (string) $id, 'cust' => 'Example Co', 'comm' => 100.0, 'gross' => 1000.0, 'cogs' => 0.0, 'disc' => 0.0, 'net_billed' => 1000.0, 'net' => 1000.0, 'from' => 0.0, 'to' => 1.0, 'paid_on' => $month . '-10', 'dated' => true, 'owed' => 0.0, 'locked' => false );
		}
		return array( 'aid' => ++$this->aid, 'uid' => $uid, 'by' => 1, 'month' => $month, 'start' => $start ?: $month . '-01', 'end' => $end ?: ZCC_Period::month_end( $month ), 'at' => self::noon( $made ), 'inv' => $rows, 'flags' => $flags );
	}

	private static function lock( int $uid, string $month, int $id, float $comm = 100.0, array $more = array() ): array {
		return $more + array( 'uid' => $uid, 'month' => $month, 'id' => $id, 'num' => (string) $id, 'cust' => 'Example Co', 'comm' => $comm, 'from' => 0.0, 'to' => 1.0, 'at' => self::noon( gmdate( 'Y-m-05', strtotime( $month . '-15 +1 month' ) ) ), 'by' => 1 );
	}

	/** One invoice as the billing system has it now: paid in full on a day, sold by 7. */
	private static function doc( int $id, string $paid_on, array $more = array() ): array {
		$people = $more['people'] ?? array( 7 );
		return $more + array( 'num' => (string) $id, 'cust' => 'Example Co', 'vis' => 0, 'amount' => 1000.0, 'owed' => 0.0, 'paid' => 1000.0, 'paid_on' => $paid_on, 'issued' => '2026-02-20', 'counts_on' => '' !== $paid_on ? $paid_on : '2026-02-20', 'month' => substr( '' !== $paid_on ? $paid_on : '2026-02-20', 0, 7 ), 'disc' => 0.0, 'pays' => true,
			'people' => $people, 'named' => $people, 'codes' => array( 'AR' ), 'reason' => $people ? '' : 'It names no salesperson.', 'hint' => 0, 'open' => false );
	}

	private static $unopened = array();

	private static function find( array $pages, array $locks, array $docs, bool $whole = true, array $waits = array() ): array {
		$out = array();
		foreach ( ZCC_Errors::compare( self::PEOPLE, $pages, $locks, $docs, $whole, '2026-09', $waits, self::$unopened ) as $i ) {
			$out[ $i['key'] ] = $i;
		}
		return $out;
	}

	/* ── which pages count ── */

	public function test_which_calculations_are_a_months_page(): void {
		$this->assertSame( array( '2026-03' ), ZCC_Errors::months_for( '2026-03-01', '2026-03-31', '2026-03-31' ), 'made on its last day' );
		$this->assertSame( array(), ZCC_Errors::months_for( '2026-03-01', '2026-03-31', '2026-03-30' ), 'the month was not over' );
		$this->assertSame( array( '2026-03' ), ZCC_Errors::months_for( '2026-03-01', '2026-03-20', '2026-03-20' ) );
		$this->assertSame( array(), ZCC_Errors::months_for( '2026-03-01', '2026-03-19', '2026-04-20' ), 'too few days of it' );
		$this->assertSame( array( '2026-04' ), ZCC_Errors::months_for( '2026-03-27', '2026-04-26', '2026-05-01' ), 'the month most of its days are in' );
		$this->assertSame( array( '2026-01', '2026-02', '2026-03' ), ZCC_Errors::months_for( '2026-01-01', '2026-03-31', '2026-04-02' ), 'a quarter is a page of each month' );
		$this->assertSame( array( '2026-01', '2026-02' ), ZCC_Errors::months_for( '2026-01-01', '2026-03-31', '2026-03-15' ), 'and the last of them was not over' );
		$this->assertSame( array(), ZCC_Errors::months_for( '', '2026-03-31', '2026-04-15' ) );
		$this->assertSame( array(), ZCC_Errors::months_for( '2026-03-31', '2026-03-01', '2026-04-15' ) );
	}

	public function test_a_page_of_the_whole_month_wins_over_part_of_it(): void {
		$part  = $this->page( 7, '2026-03', '2026-04-01', array(), array(), '2026-02-27', '2026-03-27' );
		$whole = $this->page( 7, '2026-03', '2026-04-02', array() );
		$other = $this->page( 8, '2026-03', '2026-04-03', array(), array(), '2026-03-05', '2026-03-31' );
		$this->assertSame( array( $whole, $other ), ZCC_Errors::month_pages( array( $other, $part, $whole ) ), 'the oldest first; another person\'s part of a month stays' );
	}

	public function test_what_a_kept_calculation_says_month_by_month(): void {
		$row = static function ( int $id, array $more ): array { return $more + array( 'invoice_id' => $id, 'invoice_number' => 'A-' . $id, 'commission_amount' => 10, 'gross_billed' => 100, 'net_billed' => 100 ); };
		$got = ZCC_Errors::page_facts( (string) json_encode( array(
			$row( 1, array( 'month' => '2026-01' ) ),
			$row( 2, array( 'month' => '2026-02', 'share_from' => 0, 'share_to' => 0.4, 'ledger_status' => 'finalized' ) ),
			$row( 2, array( 'month' => '2026-02', 'share_from' => 0.4, 'share_to' => 1, 'ledger_status' => 'draft' ) ),
			$row( 3, array( 'date_paid' => '2026-01-09' ) ),
			$row( 4, array( 'date_completed' => '2026-02-09 10:00:00' ) ),
			$row( 5, array( 'month' => '2026-03' ) ),
			$row( 0, array( 'month' => '2026-01' ) ),
		) ), (string) json_encode( array(
			array( 'invoice' => 'A-2', 'description' => 'Lamp', 'reason' => 'No size.', 'severity' => 'warning' ),
			array( 'invoice' => 'A-9', 'reason' => 'Whose?', 'held' => true, 'severity' => 'warning' ),
			array( 'invoice' => 'A-1', 'reason' => 'Usual size.', 'severity' => 'info' ),
			array( 'reason' => 'No plan.' ),
		) ), array( '2026-01', '2026-02' ), true );
		$this->assertSame( array( '2026-01' => array( 1, 3 ), '2026-02' => array( 2, 4 ) ), array_map( static function ( $m ) { return array_keys( $m['inv'] ); }, $got ), 'an older row goes by the day it was paid, else written' );
		$this->assertSame( array( 20.0, 0.0, 1.0, false ), array( $got['2026-02']['inv'][2]['comm'], $got['2026-02']['inv'][2]['from'], $got['2026-02']['inv'][2]['to'], $got['2026-02']['inv'][2]['locked'] ), 'two parts in one month are one sight' );
		$this->assertSame( array( array( 'A-1', false, false ) ), array_map( static function ( $f ) { return array( $f['num'], $f['held'], $f['asks'] ); }, $got['2026-01']['flags'] ) );
		$this->assertSame( array( array( 'A-2', false, true ), array( 'A-9', true, true ) ), array_map( static function ( $f ) { return array( $f['num'], $f['held'], $f['asks'] ); }, $got['2026-02']['flags'] ) );
		$one = ZCC_Errors::page_facts( (string) json_encode( array( $row( 3, array( 'date_paid' => '2026-02-01' ) ) ) ), '', array( '2026-01' ), false );
		$this->assertSame( array( 3 ), array_keys( $one['2026-01']['inv'] ), 'one month: everything on it is of it' );
		$this->expectException( RuntimeException::class );
		ZCC_Errors::page_facts( 'cut off', '', array( '2026-01' ), false );
	}

	/* ── counted in two months ── */

	public function test_a_sale_in_two_months(): void {
		$half = array( 'paid_on' => '', 'owed' => 400.0 );
		$p    = array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => $half ) ), $this->page( 7, '2026-04', '2026-05-02', array( 11 => array( 'comm' => 120.0 ) ) ) );
		$got  = self::find( $p, array(), array( 11 => self::doc( 11, '2026-04-10' ) ) );
		$this->assertSame( array( 'twice|7|11' ), array_keys( $got ) );
		$i = $got['twice|7|11'];
		$this->assertSame( array( 220.0, 120.0, 100.0, 'over', 'Alex Reed', 'Example Co', 'February 2026 and April 2026' ), array( $i['said'], $i['right'], $i['diff'], $i['dir'], $i['name'], $i['cust'], $i['when'] ), 'the month it was paid in keeps it' );
		$this->assertSame( 'It was part-paid when February 2026 was opened on Mar 2, 2026, and that month is not locked. It was written on Feb 20, 2026 and paid on Apr 10, 2026, so it belongs in April 2026.', $i['why'] );
		$this->assertCount( 2, $i['seen'] );

		$got = self::find( $p, array(), array(), false );
		$this->assertSame( array( 100.0, 120.0 ), array( $got['twice|7|11']['right'], $got['twice|7|11']['diff'] ), 'without the invoice, the first month keeps it' );
		$this->assertStringEndsWith( 'It is kept in February 2026, where it was first counted.', $got['twice|7|11']['why'] );
	}

	public function test_a_month_that_was_locked_is_what_was_locked(): void {
		$half  = array( 'paid_on' => '', 'owed' => 400.0 );
		$pages = array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => $half, 12 => array() ) ), $this->page( 7, '2026-04', '2026-05-02', array( 12 => array() ) ) );
		$docs  = array( 11 => self::doc( 11, '2026-04-10' ), 12 => self::doc( 12, '2026-04-10' ) );
		$this->assertSame( array( 'twice|7|12' ), array_keys( self::find( $pages, array(), $docs ) ) );
		$this->assertSame( array(), self::find( $pages, array( self::lock( 7, '2026-02', 11 ) ), $docs ), 'the month was locked without the second one after that page: nobody was paid it there' );
		$both = self::find( $pages, array( self::lock( 7, '2026-02', 12 ), self::lock( 7, '2026-04', 12 ) ), $docs );
		$this->assertSame( array( 'twice|7|12' ), array_keys( $both ) );
		$this->assertStringContainsString( 'February 2026 was locked with it on Mar 5, 2026.', $both['twice|7|12']['why'] );
		$late = array( $this->page( 7, '2026-02', '2026-03-20', array( 12 => array( 'comm' => 90.0 ) ) ), $pages[1] );
		$this->assertSame( 90.0, self::find( $late, array( self::lock( 7, '2026-02', 11 ) ), $docs )['twice|7|12']['diff'], 'a page since the lock counts again' );
		$redo = array( $this->page( 7, '2026-02', '2026-03-20', array( 12 => array( 'comm' => 999.0 ) ) ), $pages[1] );
		$this->assertSame( 100.0, self::find( $redo, array( self::lock( 7, '2026-02', 12 ) ), $docs )['twice|7|12']['diff'], 'but what is locked of a sale stands' );
	}

	public function test_the_parts_of_a_sale_add_up(): void {
		$docs = array( 11 => self::doc( 11, '2026-04-10' ) );
		$part = static function ( float $a, float $b ) { return array( 'comm' => round( 100 * ( $b - $a ), 2 ), 'from' => $a, 'to' => $b ); };
		$two  = function ( array $one, array $other ): array { return array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => $one ) ), $this->page( 7, '2026-04', '2026-05-02', array( 11 => $other ) ) ); };
		$this->assertSame( array(), self::find( $two( $part( 0, 0.4 ), $part( 0.4, 1 ) ), array(), $docs ), 'the first part, and the rest' );
		$got = self::find( $two( $part( 0, 0.4 ), $part( 0, 1 ) ), array(), $docs );
		$this->assertSame( array( 140.0, 100.0, 40.0 ), array( $got['twice|7|11']['said'], $got['twice|7|11']['right'], $got['twice|7|11']['diff'] ), 'a part, and then all of it' );
		$got = self::find( $two( $part( 0, 0.4 ), $part( 0.2, 1 ) ), array(), $docs );
		$this->assertSame( 20.0, $got['twice|7|11']['diff'], 'only what was counted again' );
		$this->assertSame( 0.5, ZCC_Errors::overlap( array( array( 0.6, 1.0 ), array( 0.0, 0.2 ), array( 0.1, 0.3 ) ), 0.0, 0.8 ), 'each part once' );
	}

	public function test_a_page_that_lost_the_sale_and_a_credit(): void {
		$p   = array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => array( 'paid_on' => '2026-02-20' ) ) ), $this->page( 7, '2026-02', '2026-06-02', array() ), $this->page( 7, '2026-04', '2026-05-02', array( 11 => array() ) ) );
		$got = self::find( $p, array(), array( 11 => self::doc( 11, '2026-04-10' ) ) );
		$this->assertStringContainsString( 'February 2026 had it on Mar 2, 2026, paid on Feb 20, 2026. It was gone from February 2026 when that was opened again on Jun 2, 2026.', $got['twice|7|11']['why'] );
		$p[0]['inv'][11] = array( 'dated' => false, 'paid_on' => '' ) + $p[0]['inv'][11];
		$this->assertStringContainsString( 'That page kept no day of payment', self::find( $p, array(), array( 11 => self::doc( 11, '2026-04-10' ) ) )['twice|7|11']['why'] );
		$c = array( 'comm' => -50.0 );
		$p = array( $this->page( 7, '2026-03', '2026-04-02', array( 12 => $c ) ), $this->page( 7, '2026-04', '2026-05-02', array( 12 => $c ) ) );
		$this->assertSame( -50.0, self::find( $p, array(), array( 12 => self::doc( 12, '2026-04-10' ) ) )['twice|7|12']['diff'], 'a credit counted twice is too little' );
	}

	/* ── the discount ── */

	public function test_a_discount_that_was_added(): void {
		$added = array( 'disc' => -200.0, 'net_billed' => 1200.0, 'net' => 1000.0, 'comm' => 100.0 );
		$docs  = array( 11 => self::doc( 11, '2026-03-10', array( 'disc' => 200.0 ) ) );
		$got   = self::find( array( $this->page( 7, '2026-03', '2026-04-02', array( 11 => $added ) ) ), array(), $docs );
		$i     = $got['discount|7|11'];
		$this->assertSame( array( 100.0, 60.0, 40.0, 'March 2026' ), array( $i['said'], $i['right'], $i['diff'], $i['when'] ) );
		$this->assertSame( 'The customer got $200.00 off. The app counted $1,200.00 for this sale and should have counted $800.00.', $i['why'] );
		$right = array( 'disc' => 200.0, 'net_billed' => 800.0, 'net' => 600.0, 'comm' => 60.0 );
		$again = array( $this->page( 7, '2026-03', '2026-04-02', array( 11 => $added ) ), $this->page( 7, '2026-03', '2026-04-20', array( 11 => $right ) ) );
		$got   = self::find( $again, array(), $docs )['discount|7|11'];
		$this->assertSame( array( 100.0, 60.0, 40.0 ), array( $got['said'], $got['right'], $got['diff'] ), 'the page is right since; what was paid by the one before is not' );
		$this->assertStringEndsWith( 'March 2026 was opened again on Apr 20, 2026 and has it right since. That changes the page, not what was paid by the one before.', $got['why'] );
		$this->assertSame( array(), self::find( $again, array( self::lock( 7, '2026-03', 11, 60.0, array( 'at' => self::noon( '2026-04-21' ) ) ) ), $docs ), 'locked after that, so it is what was paid' );
		$tiers = $added;
		$mine  = array( 11 => self::doc( 11, '2026-03-10', array( 'disc' => 200.0, 'people' => array( 8 ), 'named' => array( 8 ) ) ), 12 => self::doc( 12, '2026-03-10', array( 'disc' => 200.0, 'people' => array( 5 ), 'named' => array( 5 ) ) ) );
		$got   = self::find( array( $this->page( 8, '2026-03', '2026-04-02', array( 11 => $tiers ) ), $this->page( 5, '2026-03', '2026-04-02', array( 12 => $tiers ) ) ), array(), $mine );
		$this->assertSame( array( 'discount|8|11' ), array_keys( $got ), 'a bonus for each job does not follow the sum of the invoice' );
		$this->assertSame( array( null, 0.0 ), array( $got['discount|8|11']['right'], $got['discount|8|11']['diff'] ), 'tiers: no sum is made up' );
		$this->assertStringEndsWith( 'They are not paid by a plain percentage, so what that did to their commission is only seen by opening the month again.', $got['discount|8|11']['why'] );
		$lock = array( self::lock( 7, '2026-03', 11 ) );
		$this->assertSame( 40.0, self::find( array( $again[0], $this->page( 7, '2026-03', '2026-04-20', array( 11 => array( 'locked' => true ) ) ) ), $lock, $docs )['discount|7|11']['diff'], 'locked as it was: the page before the lock says how' );
		$seen = array( $this->page( 7, '2026-03', '2026-04-20', array( 11 => array( 'locked' => true, 'cogs' => 300.0, 'net' => 900.0, 'comm' => 90.0 ) ) ) );
		$got  = self::find( $seen, array( self::lock( 7, '2026-03', 11, 90.0 ) ), $docs );
		$this->assertSame( array( 40.0, 'The customer got $200.00 off. The app counted $1,200.00 for this sale and should have counted $800.00.' ), array( $got['discount|7|11']['diff'], $got['discount|7|11']['why'] ), 'only ever seen locked: it is still in the net' );
		$seen[0]['inv'][11]['net'] = 700.0;
		$this->assertSame( array(), self::find( $seen, array( self::lock( 7, '2026-03', 11, 90.0 ) ), $docs ), 'and there it is not' );
	}

	/* ── never paid ── */

	public function test_counted_and_never_paid(): void {
		$pages = array( $this->page( 7, '2026-03', '2026-04-02', array( 11 => array(), 12 => array(), 13 => array(), 14 => array(), 15 => array(), 16 => array( 'comm' => 0.0 ) ) ), $this->page( 7, '2026-04', '2026-05-02', array( 11 => array() ) ) );
		$not   = array( 'owed' => 1000.0, 'paid' => 0.0, 'pays' => false );
		$docs  = array(
			12 => self::doc( 12, '', array( 'vis' => 1 ) + $not ),
			13 => self::doc( 13, '', array( 'vis' => 1, 'paid' => 30.0 ) + $not ),
			14 => self::doc( 14, '', $not ),
			15 => self::doc( 15, '', array( 'pays' => true ) + $not ),
		);
		$got = self::find( $pages, array(), $docs );
		$this->assertSame( array( 'unpaid|7|11', 'unpaid|7|12', 'unpaid|7|13', 'unpaid|7|14' ), array_keys( $got ), 'one this business pays on before it is paid is no problem, and one at nothing neither' );
		$this->assertSame( array( 200.0, 0.0, 200.0, 'March 2026 and April 2026' ), array( $got['unpaid|7|11']['said'], $got['unpaid|7|11']['right'], $got['unpaid|7|11']['diff'], $got['unpaid|7|11']['when'] ), 'all of it, and not listed as counted twice as well' );
		$this->assertSame( array(
			'The billing system has no such invoice any more.',
			'The invoice was deleted in the billing system, and nothing was ever paid on it.',
			'The invoice was deleted in the billing system. $30.00 had been paid on it.',
			'Nothing is paid on it: $1,000.00 is still owed.',
		), array_column( $got, 'why' ) );
		$this->assertSame( array( 'twice|7|11' ), array_keys( self::find( $pages, array(), $docs, false ) ), 'never said of a copy that is not whole' );
	}

	/* ── the locks ── */

	public function test_locked_for_the_wrong_person_or_in_another_month(): void {
		$theirs = array( 'people' => array( 8 ), 'named' => array( 8 ) );
		$locks  = array( self::lock( 7, '2026-03', 11 ), self::lock( 7, '2026-03', 12 ), self::lock( 7, '2026-05', 13 ), self::lock( 7, '2026-02', 14 ), self::lock( 7, '2026-05', 15, 40.0, array( 'to' => 0.4 ) ), self::lock( 7, '2026-05', 16, 0.0 ), self::lock( 7, '2026-05', 17 ) );
		$docs   = array(
			11 => self::doc( 11, '2026-03-10', $theirs ), 12 => self::doc( 12, '2026-03-10' ), 13 => self::doc( 13, '2026-03-10' ), 14 => self::doc( 14, '2026-03-10' ), 15 => self::doc( 15, '2026-03-10' ), 16 => self::doc( 16, '2026-03-10' ),
			17 => self::doc( 17, '2026-05-10', array( 'people' => array(), 'named' => array() ) ),
		);
		$got = self::find( array(), $locks, $docs );
		$this->assertSame( array( 'wrong_person|7|11|2026-03', 'wrong_month|7|13|2026-05' ), array_keys( $got ), 'the month it was written in is right for a part-paid one, a part has a month of its own, and a sale that names nobody is on the Review tab' );
		$this->assertSame( 'It is locked for Alex Reed. The invoice is the sale of Jordan Lee.', $got['wrong_person|7|11|2026-03']['why'] );
		$this->assertSame( 'It was paid on Mar 10, 2026 and is locked in May 2026.', $got['wrong_month|7|13|2026-05']['why'] );
		$this->assertSame( array( 'look', 0.0 ), array( $got['wrong_month|7|13|2026-05']['dir'], $got['wrong_month|7|13|2026-05']['diff'] ) );
		$twice = self::find( array( $this->page( 7, '2026-03', '2026-04-02', array( 13 => array() ) ) ), array( self::lock( 7, '2026-05', 13 ) ), array( 13 => $docs[13] ) );
		$this->assertSame( array( 'twice|7|13' ), array_keys( $twice ), 'said once' );
	}

	/* ── paid, and on nobody's page ── */

	public function test_paid_and_on_nobodys_page(): void {
		$flag  = array( 'num' => '16', 'what' => 'Lamp', 'why' => 'No size.', 'held' => true, 'asks' => true );
		$pages = array( $this->page( 7, '2026-03', '2026-04-02', array( 10 => array() ), array( $flag ) ), $this->page( 8, '2026-03', '2026-04-02', array() ), $this->page( 9, '2026-03', '2026-04-02', array() ), $this->page( 7, '2026-08', '2026-09-02', array() ) );
		$no    = array( 'people' => array(), 'named' => array() );
		$docs  = array(
			10 => self::doc( 10, '2026-03-10' ),
			11 => self::doc( 11, '2026-03-20' ),
			12 => self::doc( 12, '2026-04-02', array( 'month' => '2026-03', 'counts_on' => '2026-03-31' ) ),
			13 => self::doc( 13, '2026-03-20', $no ),
			14 => self::doc( 14, '2026-03-20', array( 'hint' => 7 ) + $no ),
			15 => self::doc( 15, '2026-03-20', array( 'people' => array( 7, 8 ), 'named' => array( 7, 8 ) ) ),
			16 => self::doc( 16, '2026-03-20' ),
			17 => self::doc( 17, '2026-02-20' ),
			18 => self::doc( 18, '2026-09-01' ),
			19 => self::doc( 19, '2026-03-20', array( 'people' => array( 9 ), 'named' => array( 9 ) ) ),
			20 => self::doc( 20, '2026-05-20', array( 'people' => array( 8 ), 'named' => array( 8 ) ) ),
			26 => self::doc( 26, '2026-05-21' ),
			21 => self::doc( 21, '', array( 'owed' => 100.0, 'paid' => 900.0, 'month' => '2026-03' ) ),
			22 => self::doc( 22, '2026-03-20', array( 'vis' => 1 ) ),
			23 => self::doc( 23, '2026-03-20', array( 'people' => array(), 'named' => array( 7, 8 ) ) ),
			24 => self::doc( 24, '2026-09-01', $no ),
			25 => self::doc( 25, '2026-02-20', $no ),
		);
		$got = self::find( $pages, array( self::lock( 8, '2026-03', 23 ) ), $docs );
		$this->assertSame( array( 'missed|7|26', 'missed|7|11', 'missed|7|12', 'missed|7|14', 'missed|7|15', 'missed|8|15', 'missed|0|13' ), array_keys( $got ),
			'not one that is on a page or in question there, before the first page or in a month that is not over, of somebody without commission, in a month behind their last page, part-paid, deleted, or locked for one of two it may belong to' );
		$this->assertSame( array( 0.0, 100.0, 100.0, 'under', 'Paid Mar 20, 2026' ), array( $got['missed|7|11']['said'], $got['missed|7|11']['right'], $got['missed|7|11']['diff'], $got['missed|7|11']['dir'], $got['missed|7|11']['when'] ), 'their rate on the whole invoice' );
		$this->assertSame( 'It is their sale, and March 2026 did not have it when it was last opened (Apr 2, 2026). Open that month again to see whether it does now. The invoice is $1,000.00.', $got['missed|7|11']['why'] );
		$this->assertSame( 'No page of theirs covers the day it was paid. The invoice is $1,000.00.', $got['missed|7|26']['why'], 'a day between two of their pages' );
		$this->assertSame( 'It was paid on or after the day March 2026 was last opened (Apr 2, 2026). The invoice is $1,000.00.', $got['missed|7|12']['why'] );
		$this->assertSame( array( 'Nobody', null, 0.0, 'It names no salesperson. The invoice is $1,000.00.' ), array( $got['missed|0|13']['name'], $got['missed|0|13']['right'], $got['missed|0|13']['diff'], $got['missed|0|13']['why'] ) );
		$this->assertSame( array( 100.0, 'It names no salesperson. Its words have the initials of Alex Reed. The invoice is $1,000.00.' ), array( $got['missed|7|14']['diff'], $got['missed|7|14']['why'] ) );
		$this->assertSame( array( null, 0.0 ), array( $got['missed|7|15']['right'], $got['missed|7|15']['diff'] ), 'a shared sale has no plain sum' );
		$this->assertSame( array(), self::find( $pages, array(), $docs, false ), 'never said of a copy that is not whole' );
	}

	/* ── part-paid, and what the app was not sure about ── */

	public function test_part_paid_in_a_month_that_is_not_locked(): void {
		$half  = array( 'paid_on' => '', 'owed' => 400.0 );
		$pages = array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => $half, 12 => $half ) ) );
		$now   = array( 'owed' => 400.0, 'paid' => 600.0 );
		$got   = self::find( $pages, array( self::lock( 7, '2026-02', 12 ) ), array( 11 => self::doc( 11, '', $now ), 12 => self::doc( 12, '', $now ) ) );
		$this->assertSame( array(), $got, 'the month is locked, and the other one was not in it' );
		$got = self::find( $pages, array(), array( 11 => self::doc( 11, '', $now ), 12 => self::doc( 12, '2026-03-10' ) ) );
		$this->assertSame( array( 'part|7|11' ), array_keys( $got ) );
		$this->assertSame( array( 'look', 100.0, 0.0, '$600.00 is paid and $400.00 is still owed. It counts in February 2026, and is not locked there.' ), array( $got['part|7|11']['dir'], $got['part|7|11']['said'], $got['part|7|11']['diff'], $got['part|7|11']['why'] ) );
	}

	public function test_what_the_last_page_of_a_month_asked(): void {
		$flag  = static function ( string $num, array $more = array() ): array { return $more + array( 'num' => $num, 'what' => 'Lamp', 'why' => 'No size.', 'held' => false, 'asks' => true ); };
		$pages = array(
			$this->page( 7, '2026-02', '2026-03-02', array(), array( $flag( '10' ) ) ),
			$this->page( 7, '2026-02', '2026-03-03', array( 11 => array() ), array( $flag( '11' ), $flag( '11', array( 'why' => 'No cost.' ) ), $flag( '12', array( 'held' => true ) ), $flag( '13', array( 'asks' => false ) ) ) ),
			$this->page( 7, '2026-03', '2026-04-03', array(), array( $flag( '14' ) ) ),
		);
		$got = self::find( $pages, array( self::lock( 7, '2026-03', 20, 0.0 ) ), array() , false );
		$this->assertSame( array( 'unsure|7|11|2026-02|11' ), array_keys( $got ), 'the last page only; what waits is on the Review tab, and a locked month was looked at' );
		$this->assertCount( 2, self::find( $pages, array( self::lock( 7, '2026-03', 20, 0.0, array( 'at' => self::noon( '2026-04-02' ) ) ) ), array(), false ), 'but not a page since' );
		$this->assertSame( array( 'Lamp: No size. Lamp: No cost.', 100.0, 'Example Co' ), array( $got['unsure|7|11|2026-02|11']['why'], $got['unsure|7|11|2026-02|11']['said'], $got['unsure|7|11|2026-02|11']['cust'] ) );
	}

	public function test_somebody_elses_sale_on_a_page_and_the_order(): void {
		$pages = array( $this->page( 7, '2026-02', '2026-03-02', array( 11 => array(), 12 => array(), 13 => array( 'comm' => 300.0 ) ) ), $this->page( 7, '2026-04', '2026-05-02', array( 11 => array(), 12 => array(), 13 => array() ) ) );
		$docs  = array( 11 => self::doc( 11, '2026-04-10', array( 'people' => array( 8 ), 'named' => array( 8 ) ) ), 12 => self::doc( 12, '2026-04-10' ), 13 => self::doc( 13, '2026-04-10' ) );
		$got   = self::find( $pages, array(), $docs );
		$this->assertSame( array( 'twice|7|13', 'twice|7|12', 'wrong_person|7|11|2026-04', 'wrong_person|7|11|2026-02' ), array_keys( $got ), 'the largest first; of a sale of somebody else only that it is' );
		$this->assertSame( array( 'It is on Alex Reed\'s page of February 2026 (opened Mar 2, 2026). The invoice is the sale of Jordan Lee.', 100.0, 0.0, 'look' ), array( $got['wrong_person|7|11|2026-02']['why'], $got['wrong_person|7|11|2026-02']['said'], $got['wrong_person|7|11|2026-02']['diff'], $got['wrong_person|7|11|2026-02']['dir'] ) );
		$again = array( $this->page( 7, '2026-02', '2026-06-02', array( 12 => array(), 13 => array( 'comm' => 300.0 ) ) ) );
		$this->assertArrayNotHasKey( 'wrong_person|7|11|2026-02', self::find( array_merge( $pages, $again ), array(), $docs ), 'gone from that page since' );
		$docs[11]['open'] = true;
		$this->assertArrayNotHasKey( 'wrong_person|7|11|2026-04', self::find( $pages, array(), $docs ), 'nobody has one of its codes any more: it may have been theirs' );
	}

	public function test_only_a_part_was_counted_and_money_given_back(): void {
		$part  = static function ( float $a, float $b ): array { return array( 'comm' => round( 100 * ( $b - $a ), 2 ), 'from' => $a, 'to' => $b ); };
		$docs  = array( 11 => self::doc( 11, '2026-05-20' ) );
		$march = $this->page( 7, '2026-03', '2026-04-02', array( 11 => $part( 0, 0.4 ) ) );
		$june  = $this->page( 7, '2026-06', '2026-07-02', array() );
		$got   = self::find( array( $march, $june ), array( self::lock( 7, '2026-03', 11, 40.0, array( 'to' => 0.4 ) ) ), $docs );
		$this->assertSame( array( 'missed|7|11' ), array_keys( $got ) );
		$this->assertSame( array( 60.0, 60.0, 'Only 40% of it was counted (March 2026), and the rest is paid since. No page of theirs covers the day it was paid. The invoice is $1,000.00.' ), array( $got['missed|7|11']['right'], $got['missed|7|11']['diff'], $got['missed|7|11']['why'] ) );
		$this->assertSame( array(), self::find( array( $march, $this->page( 7, '2026-05', '2026-06-02', array( 11 => $part( 0.4, 1 ) ) ), $june ), array(), $docs ), 'the rest is on a page' );
		$back = array( 11 => self::doc( 11, '', array( 'owed' => 900.0, 'paid' => 100.0, 'month' => '2026-03' ) ) );
		$got  = self::find( array( $this->page( 7, '2026-03', '2026-04-02', array( 11 => array() ) ) ), array( self::lock( 7, '2026-03', 11 ) ), $back );
		$this->assertSame( array( 'part|7|11' ), array_keys( $got ) );
		$this->assertSame( 'It was paid in full when March 2026 was locked. Now $100.00 is paid and $900.00 is owed on it: was money given back?', $got['part|7|11']['why'] );
		$half = array( 'paid_on' => '', 'owed' => 600.0 );
		$this->assertSame( array(), self::find( array( $this->page( 7, '2026-03', '2026-04-02', array( 11 => $half ) ) ), array( self::lock( 7, '2026-03', 11 ) ), $back ), 'one that was part-paid when it was locked is what it was' );
	}

	public function test_gone_when_the_month_was_opened_again(): void {
		$pages = array( $this->page( 7, '2026-03', '2026-04-01', array( 11 => array(), 12 => array( 'paid_on' => '', 'owed' => 600.0 ) ) ), $this->page( 7, '2026-03', '2026-04-20', array() ), $this->page( 7, '2026-05', '2026-06-02', array() ) );
		$got   = self::find( $pages, array(), array( 11 => self::doc( 11, '', array( 'owed' => 1000.0, 'paid' => 0.0, 'pays' => false ) ), 12 => self::doc( 12, '2026-04-15' ) ) );
		$this->assertSame( array( 'unpaid|7|11', 'missed|7|12' ), array_keys( $got ) );
		$this->assertSame( 'Nothing is paid on it: $1,000.00 is still owed. It was gone from March 2026 when that was opened again on Apr 20, 2026.', $got['unpaid|7|11']['why'] );
		$this->assertSame( 'It was gone from March 2026 when that was opened again on Apr 20, 2026. No page of theirs covers the day it was paid. The invoice is $1,000.00.', $got['missed|7|12']['why'], 'no page as it stands now has it' );
	}

	public function test_whose_it_is_waits_or_was_somebody_who_left(): void {
		$no    = array( 'people' => array(), 'named' => array() );
		$docs  = array( 11 => self::doc( 11, '2026-03-20', $no ), 12 => self::doc( 12, '2026-03-20', $no ), 13 => self::doc( 13, '2026-03-20', $no ), 14 => self::doc( 14, '2026-03-20', array( 'people' => array( 8 ), 'named' => array( 8 ) ) ) );
		$pages = array( $this->page( 7, '2026-03', '2026-04-02', array() ), $this->page( 6, '2026-03', '2026-04-02', array( 12 => array() ) ) );
		$this->assertSame( array( 'missed|0|11', 'missed|0|13' ), array_keys( self::find( $pages, array(), $docs ) ), '12 is on the page of somebody who has no pay plan any more' );
		$this->assertSame( array( array( 'uid' => 8, 'id' => 14, 'day' => '2026-03-20' ) ), self::$unopened, 'nobody ever opened a page of theirs' );
		$this->assertSame( array( 'missed|0|13' ), array_keys( self::find( $pages, array(), $docs, true, array( 11 => true ) ) ), 'the Review tab has it already' );
	}

	/* ── the marks ── */

	public function test_a_mark_holds_until_the_sum_moves(): void {
		$item = array( 'key' => 'twice|7|11', 'k' => 'twice', 'uid' => 7, 'dir' => 'over', 'diff' => 100.0 );
		$GLOBALS['zdz_test_options'][ ZCC_Errors::MARKS ] = array( 'twice|7|11' => array( 'state' => 'written_off', 'note' => 'Agreed', 'uid' => 1, 'who' => 'Robin', 'at' => self::noon( '2026-06-01' ), 'sum' => 99.2 ) );
		$got = ZCC_Errors::with_marks( array( $item, array( 'key' => 'twice|7|12' ) + $item ) );
		$this->assertSame( array( false, array( 'label' => 'Written off', 'note' => 'Agreed', 'who' => 'Robin', 'at' => 'Jun 1, 2026', 'moved' => false ) ), array( $got[0]['open'], $got[0]['mark'] ) );
		$this->assertSame( array( true, null ), array( $got[1]['open'], $got[1]['mark'] ) );
		$got = ZCC_Errors::with_marks( array( array( 'diff' => 101.0 ) + $item ) );
		$this->assertSame( array( true, true ), array( $got[0]['open'], $got[0]['mark']['moved'] ), 'by more than one' );
		$look = array( 'key' => 'unsure|7|11|2026-03|11', 'k' => 'unsure', 'uid' => 7, 'dir' => 'look', 'diff' => 0.0, 'sig' => 'abc' );
		$GLOBALS['zdz_test_options'][ ZCC_Errors::MARKS ][ $look['key'] ] = array( 'state' => 'looked', 'note' => '', 'uid' => 1, 'who' => 'Robin', 'at' => self::noon( '2026-06-01' ), 'sum' => 0.0, 'sig' => 'abc' );
		$this->assertSame( array( false, true ), array_column( ZCC_Errors::with_marks( array( $look, array( 'sig' => 'other' ) + $look ) ), 'open' ), 'where there is no sum, another remark opens it again' );
		$page = ZCC_Errors::for_page( array( 'v' => 'x', 'items' => array( $item + array( 'seen' => array( 1 ), 'locks' => array( 1 ), 'sort' => 'x' ), array( 'key' => 'twice|7|12' ) + $item ), 'copy' => array( 'ok' => false ), 'pages' => 2 ) );
		$this->assertSame( array( 1, 1, 100.0, true ), array( $page['kinds'][0]['open'], $page['kinds'][0]['done'], $page['kinds'][0]['sum'], $page['kinds'][0]['said'] ), 'the sum is of the open ones' );
		$unsaid = static function ( array $copy, string $note = '' ): array {
			$kinds = ZCC_Errors::for_page( array( 'items' => array(), 'copy' => $copy, 'unopened' => $note, 'pages' => 2 ) )['kinds'];
			return array( array_values( array_column( array_filter( $kinds, static function ( $k ) { return ! $k['said']; } ), 'k' ) ), array_filter( array_column( $kinds, 'note', 'k' ) ) );
		};
		$this->assertSame( array( array( 'unpaid', 'missed', 'wrong_person', 'wrong_month', 'part' ), array() ), $unsaid( array( 'ok' => false, 'read' => false ) ), 'what cannot be said without the copy' );
		$this->assertSame( array( 'unpaid', 'missed', 'part' ), $unsaid( array( 'ok' => false, 'read' => true ) )[0], 'or with one that is not whole' );
		$this->assertSame( array( array(), array( 'missed' => 'Not looked at.' ) ), $unsaid( array( 'ok' => true, 'read' => true ), 'Not looked at.' ) );
		$this->assertArrayNotHasKey( 'unopened', $page );
		$this->assertArrayNotHasKey( 'seen', $page['items'][0] );
		$this->assertArrayNotHasKey( 'v', $page );
	}

	/* ── one invoice ── */

	public function test_the_app_beside_the_invoice(): void {
		$doc = array( 'lines' => array( array( 'name' => 'Lamp', 'description' => 'Hall, 12 in', 'qty' => 2, 'amount' => 900.0 ), array( 'name' => 'Rail', 'description' => '', 'qty' => 1, 'amount' => 100.0 ), array( 'name' => 'Note', 'description' => 'Ring twice', 'qty' => 1, 'amount' => 0.0 ) ), 'totals' => array( 'subtotal' => 1000.0 ) );
		$app = array(
			array( 'description' => 'Lamp Hall, 12 in', 'amount' => 900.0, 'commissionable' => true, 'cogs' => 300.0, 'how' => array( 'steps' => array( 'Two at $150.00.' ) ) ),
			array( 'description' => 'Old shelf', 'amount' => 50.0, 'commissionable' => false, 'how' => array( 'steps' => array() ) ),
		);
		$rows = ZCC_Errors::line_rows( $app, $doc );
		$this->assertSame( array( "Lamp\nHall, 12 in", 2, 900.0, false, 'Counted at $900.00. Two at $150.00.', 300.0, false ), array_values( $rows[0] ) );
		$this->assertSame( array( 'Rail', 1, 100.0, false, 'Left out', null, true ), array_values( $rows[1] ) );
		$this->assertSame( array( 'Left out: no price', false ), array( $rows[2]['did'], $rows[2]['left'] ) );
		$this->assertSame( array( 'Old shelf', null, null, true, 'Earns no commission.', null, true ), array_values( $rows[3] ), 'a line the invoice does not have now' );

		$it   = array( 'k' => 'twice', 'when' => 'February 2026 and April 2026', 'said' => 200.0, 'right' => 100.0, 'uid' => 7 );
		$s    = array( 'uid' => 7, 'dated' => true, 'cogs' => 0.0, 'net' => 950.0, 'disc' => -200.0, 'gross' => 950.0, 'net_billed' => 1150.0, 'paid_on' => '', 'owed' => 400.0, 'locked' => false, 'comm' => 100.0 );
		$f    = self::doc( 11, '2026-04-10', array( 'disc' => 200.0 ) );
		$told = static function ( array $rows ): array { return array_map( static function ( $r ) { return array( $r['app'], $r['inv'], $r['differs'] ); }, array_column( $rows, null, 'what' ) ); };
		$got  = $told( ZCC_Errors::compare_rows( $it, $s, $app, $doc, $f ) );
		$this->assertSame( array( '$950.00', '$1,000.00', true ), $got['The lines, added up'] );
		$this->assertSame( array( 'Added $200.00', '$200.00 off', true ), $got['Discount'] );
		$this->assertSame( array( 'Part-paid, $400.00 owed', 'Paid in full on Apr 10, 2026', true ), $got['Paid'] );
		$this->assertSame( array( 'February 2026 and April 2026', 'April 2026', true ), $got['Month'] );
		$this->assertSame( array( '$200.00', 'Should be $100.00', true ), $got['Commission'] );
		$this->assertFalse( $got['Salesperson'][2] );
		$got = $told( ZCC_Errors::compare_rows( array( 'k' => '', 'said' => null, 'right' => null, 'when' => '' ) + $it, array( 'locked' => true ) + $s, $app, $doc, array( 'people' => array( 8 ), 'owed' => 1000.0, 'paid' => 0.0 ) + $f ) );
		$this->assertSame( array( 'A locked sale keeps no discount', '$200.00 off', false ), $got['Discount'] );
		$this->assertSame( array( 'Locked: the app stopped looking', 'Nothing paid, $1,000.00 owed', true ), $got['Paid'] );
		$this->assertSame( array( '$100.00', '', false ), $got['Commission'] );
		$this->assertTrue( $got['Salesperson'][2] );
		$this->assertArrayNotHasKey( 'Month', $got );
		$got = $told( ZCC_Errors::compare_rows( array( 'k' => 'missed', 'said' => 0.0, 'right' => 100.0 ) + $it, null, array(), $doc, array( 'disc' => 0.0 ) + $f ) );
		$this->assertSame( array( 'Not on any page', '$1,000.00', false ), $got['The lines, added up'] );
		$this->assertSame( array( '$0.00', 'Up to $100.00, before costs', true ), $got['Commission'] );
		$this->assertSame( array( 'Nobody', true ), array( $got['Salesperson'][0], $got['Salesperson'][2] ) );
		$this->assertArrayNotHasKey( 'Discount', $got );
	}

	/** It reads: the file asks for no calculation, and writes nothing but its own options. */
	public function test_nothing_here_calculates_or_changes_a_record(): void {
		$code = (string) preg_replace( '~/\*.*?\*/|//[^\n]*~s', '', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-errors.php' ) );
		$this->assertSame( 0, preg_match( '/ZCC_Calc_Engine::calculate|work_out|upsert_entry|finalize_invoices|->(?:insert|update|delete|replace|query)\(|update_user_meta|(?:INSERT|UPDATE|DELETE) /', $code ) );
		preg_match_all( '/(?:update_option|set_transient)\( ([^,]+),/', $code, $m );
		$this->assertSame( array( 'self::MARKS', 'self::OPEN', 'self::CACHE' ), $m[1] );
	}
}
