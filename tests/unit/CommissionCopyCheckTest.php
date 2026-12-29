<?php
/**
 * Counting from Commission's invoice copy, and checking it against the billing system (ZCC_ZANA_Bridge, ZCC_Copy_Check).
 *
 *   - A trusted copy gives exactly the answer the billing system does, on every basis and for every item, without asking
 *     it, also while it is down or no longer connected.
 *   - When the copy is not trusted, only compared, too new a question, or fails, the same call reads the billing system
 *     and says why.
 *   - Only the count verb reads the copy: with it switched on and WRONG, commission, pay, locks, coverage and lists are
 *     still the billing system's.
 *   - A comparison says what differs in one word; a gate code that was sealed is never a difference.
 *   - The checks run after the answer, are limited, and keep words, dates and minutes: no figure, name or invoice number.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-coverage.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-items-sold.php';

final class CommissionCopyCheckTest extends TestCase {

	const JANUARY = array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' );
	const BOTH    = self::JANUARY + array( 'date_basis' => 'issued', 'also_paid' => true );

	/** @var ZCC_Test_Billing */
	private $billing;
	/** @var ZCC_Test_Copy_DB */
	private $db;

	protected function setUp(): void {
		$this->site( 'on' );
	}

	protected function tearDown(): void {
		ZCC_Test_Copy::tear_down();
	}

	private function site( string $switch ): void {
		list( $this->billing, $this->db ) = ZCC_Test_Copy::set_up( $switch );
		ZCC_Test_Copy::trusted( $this->billing );
	}

	private static function tally( array $payload = self::JANUARY ): array {
		return ZCC_ZANA_Bridge::unit_counts_for_zana( $payload );
	}

	/** An answer without the words that say where it came from. */
	private static function figures( array $r ): array {
		unset( $r['source'], $r['source_why'] );
		return $r;
	}

	/** What is kept about the checks of one kind. */
	private static function kept( string $which ): array {
		return (array) ZCC_Test_Copy::option( 'shadow' === $which ? ZCC_Copy_Check::SHADOW_OPTION : ZCC_Copy_Check::RECHECK_OPTION );
	}

	/* ── the same answer from the copy ───────────────────────────────────── */

	public function test_the_copy_gives_the_billing_systems_answer_without_asking_it(): void {
		foreach ( array( self::JANUARY, self::BOTH, array( 'period' => '2026-01' ), self::JANUARY + array( 'kinds' => 'widget-b', 'date_basis' => 'issued' ), array( 'period' => '2025-12' ) ) as $ask ) {
			$this->billing->asked = array();
			$copy = self::tally( $ask );
			$this->assertSame( array(), $this->billing->asked, 'the billing system is not asked' );
			$this->assertSame( array( true, 'copy', false ), array( $copy['success'], $copy['source'], isset( $copy['source_why'] ) ) );

			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
			ZCC_FreshBooks::flush_memo();
			$live = self::tally( $ask );
			$this->assertNotSame( array(), $this->billing->asked );
			$this->assertSame( 'live', $live['source'] );
			$this->assertSame( self::figures( $live ), self::figures( $copy ), json_encode( $ask ) );
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'on';
		}
	}

	public function test_it_answers_while_the_billing_system_does_not(): void {
		$this->billing->fail = 'down';
		$this->assertSame( array( 'copy', 15 ), array( self::tally()['source'], self::tally()['units_total'] ) );
		ZCC_FreshBooks::$client = null;   // no longer connected
		$this->assertFalse( ZCC_FreshBooks::is_connected() );
		$this->assertSame( 15, self::tally( self::BOTH )['units_total'] );
	}

	public function test_when_it_is_not_used_the_same_call_reads_live_and_says_why(): void {
		$expect = function ( string $why, array $ask = self::JANUARY ): void {
			ZCC_FreshBooks::flush_memo();
			$this->billing->asked = array();
			$t = self::tally( $ask );
			$this->assertSame( array( true, 'live', $why ), array( $t['success'], $t['source'], $t['source_why'] ?? null ), $why );
			$this->assertNotSame( array(), $this->billing->asked );
			if ( self::JANUARY === $ask ) {
				$this->assertSame( 15, $t['units_total'] );
			}
		};
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$expect( 'shadow' );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'on';
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 4 * 3600 );
		$expect( 'untrusted' );
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 3600 );
		$expect( 'recent', array( 'date_start' => '2026-02-05', 'date_end' => '2026-02-10' ) );
		$this->db->fail = '/^SELECT doc_json/';
		$expect( 'error' );
		$this->db->fail = '';
		$this->db->sql( "UPDATE wp_zcc_invoice_copy SET doc_json = 'cut' WHERE invoice_id = 3" );
		$expect( 'error' );
		$a = ZCC_Copy_Check::status();
		$this->assertSame( array( 0, 5, array( 'shadow' => 1, 'untrusted' => 1, 'recent' => 1, 'error' => 2 ) ), array( $a['copy'], $a['live'], $a['why'] ) );
	}

	public function test_an_answer_is_never_half_from_the_copy(): void {
		// the paid part needs invoices issued before the month; make only that read of the copy fail
		$this->db->fail = "/create_date >= '2025-10-18'/";
		$t = self::tally( self::BOTH );
		$this->assertSame( array( 'live', 'error', true ), array( $t['source'], $t['source_why'], $t['paid_basis']['success'] ) );
	}

	/* ── nothing else reads it ───────────────────────────────────────────── */

	public function test_only_the_count_verb_reads_the_copy(): void {
		// a copy that is trusted and wrong: every invoice in it paid ten times over
		foreach ( $this->db->ids() as $id ) {
			$inv = json_decode( $this->db->row( $id )['doc_json'], true );
			foreach ( $inv['lines'] as &$l ) {
				$l['qty'] = '10';
				$l['amount']['amount'] = '9999.00';
			}
			unset( $l );
			$this->db->sql( 'UPDATE wp_zcc_invoice_copy SET doc_json = ' . "'" . str_replace( "'", "''", json_encode( $inv ) ) . "'" . ' WHERE invoice_id = ' . $id );
		}
		$this->assertSame( 'copy', self::tally()['source'] );
		$this->assertGreaterThan( 15, self::tally()['units_total'], 'the count verb does read it' );

		$from = '2026-01-01';
		$to   = '2026-01-31';
		$this->assertSame( 107.5, ZCC_Test_World::commission( ZCC_Test_World::ALEX, $from, $to )['summary']['total_commission'] );
		$this->assertSame( 203.5, ZCC_Test_World::commission( ZCC_Test_World::JORDAN, $from, $to )['summary']['total_commission'] );
		$this->assertSame( 125.0, ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, $from, $to )['paycheck']['total_pay'] );
		$this->assertSame( 15, ZCC_Installer_Pay::count_units( 'ALL', $from, $to )['units_total'] );
		$this->assertSame( 800.0, ZCC_Coverage::snapshot( ZCC_FreshBooks::get_invoices( $from, $to ), '2026-02-01' )['unattributed_rev'] );
		$this->assertSame( array( '500.00' ), array_values( array_map( static function ( $i ) { return $i['lines'][0]['amount']['amount']; }, array_filter( ZCC_FreshBooks::fetch_raw( $from, $to ), static function ( $i ) { return 1 === $i['id']; } ) ) ) );
		ZCC_Items_Sold::$now = strtotime( '2026-01-31 12:00:00 UTC' );
		try {
			$this->assertSame( 11, ZCC_Items_Sold::refresh()['counts']['widget-a'] );
		} finally {
			ZCC_Items_Sold::$now = null;
		}
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$this->assertSame( 107.5, ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'period' => '2026-01' ) )['amount'] );
		$this->assertSame( 107.5, ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' )['commission'] );
	}

	public function test_a_scope_puts_back_where_it_read(): void {
		$rows = static function (): array { return array( ZCC_Test_Billing::invoice( 77, '2026-01-05', array( 'date_paid' => '2026-01-05' ) ) ); };
		$ids  = static function (): array { return array_column( ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ), 'invoice_id' ); };
		$this->assertSame( array( 77 ), ZCC_FreshBooks::with_source( 'copy', $ids, $rows ) );
		$this->assertSame( array( 13, 10, 9, 8, 2, 1, 3 ), $ids(), 'its memo never reaches a live caller' );
		$in = ZCC_FreshBooks::with_source( 'copy', static function () use ( $ids ) {
			return array( $ids(), ZCC_FreshBooks::with_source( 'live', $ids ), $ids() );
		}, $rows );
		$this->assertSame( array( array( 77 ), array( 13, 10, 9, 8, 2, 1, 3 ), array( 77 ) ), $in, 'scopes nest' );
		try {
			ZCC_FreshBooks::with_source( 'copy', static function () { throw new LogicException( 'stop' ); }, $rows );
			$this->fail( 'the exception comes through' );
		} catch ( LogicException $e ) {
			$this->assertSame( array( 13, 10, 9, 8, 2, 1, 3 ), $ids(), 'also after one' );
		}
		$this->expectException( InvalidArgumentException::class );
		ZCC_FreshBooks::with_source( 'elsewhere', $ids );
	}

	/* ── the comparison ──────────────────────────────────────────────────── */

	private static function reads( array ...$invoices ): array {
		return array( array( 'key' => 'w', 'invoices' => $invoices ) );
	}

	public function test_what_differs_in_one_word(): void {
		$a = ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'notes' => 'Call first', 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) );
		$b = ZCC_Test_Billing::invoice( 2, '2026-01-06', array( 'lines' => array( array( 'Widget B', '', 2, 200 ) ) ) );
		$r = array( 'success' => true, 'counts' => array( 'widget-a' => 1 ), 'units_total' => 1 );
		$c = static function ( array $live, array $copy, array $lr, array $cr ): array {
			$o = ZCC_Copy_Check::compare( $live, $copy, $lr, $cr );
			return array( $o['verdict'], $o['order'], $o['whole'] );
		};
		$this->assertSame( array( 'same', 'same', 'same' ), $c( self::reads( $a, $b ), self::reads( $a, $b ), $r, $r ) );
		$this->assertSame( array( 'same', 'differs', 'same' ), $c( self::reads( $a, $b ), self::reads( $b, $a ), $r, $r ), 'another order is noted, and is no difference' );
		$this->assertSame( array( 'differs ids', 'differs', 'differs' ), $c( self::reads( $a, $b ), self::reads( $a ), $r, $r ) );
		$this->assertSame( 'differs ids', $c( self::reads( $a ), array(), $r, $r )[0], 'a window one of them never read' );
		foreach ( array( array( 'date_paid' => '2026-01-09' ), array( 'v3_status' => 'partial' ), array( 'outstanding' => array( 'amount' => '1.00' ) ), array( 'lines' => array( array( 'qty' => '2' ) + $a['lines'][0] ) ) ) as $change ) {
			$this->assertSame( 'differs amounts', $c( self::reads( $a ), self::reads( $change + $a ), $r, $r )[0], json_encode( $change ) );
		}
		$this->assertSame( array( 'same', 'same', 'differs' ), $c( self::reads( $a ), self::reads( array( 'notes' => 'Call after five' ) + $a ), $r, $r ), 'notes alone: noted, and no count reads them' );
		$this->assertSame( 'differs counts', $c( self::reads( $a ), self::reads( $a ), $r, array( 'units_total' => 2 ) + $r )[0] );
	}

	public function test_a_sealed_code_is_never_a_difference(): void {
		$live = ZCC_Test_Billing::invoice( 1, '2026-01-05', array( 'notes' => 'Gate code 4821', 'lines' => array( array( 'Location', 'Springfield, gate code 4821', 1, 0 ), array( 'Widget A', '', 1, 500 ) ) ) );
		$copy = ZCC_Invoice_Copy::seal( $live );
		$r    = array( 'units_total' => 1 );
		$this->assertSame( array( 'verdict' => 'same', 'order' => 'same', 'whole' => 'same', 'sealed' => 1, 'sealed_lines' => 1 ), ZCC_Copy_Check::compare( self::reads( $live ), self::reads( $copy ), $r, $r, array( 'ZCC_Invoice_Copy', 'seal' ) ) );
		$other = array( 'date_paid' => '2026-01-09' ) + $copy;
		$this->assertSame( array( 'differs amounts', 0 ), array_values( array_intersect_key( ZCC_Copy_Check::compare( self::reads( $live ), self::reads( $other ), $r, $r, array( 'ZCC_Invoice_Copy', 'seal' ) ), array( 'verdict' => 1, 'sealed' => 1 ) ) ), 'a real difference beside it still is one' );
	}

	/* ── after a live count ──────────────────────────────────────────────── */

	public function test_a_live_count_is_checked_after_the_answer(): void {
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		self::tally( self::BOTH );
		$this->assertSame( array(), self::kept( 'shadow' ), 'nothing is compared while the person waits' );
		self::tally();
		$this->assertSame( array( 'commission.units' => 'same' ), ZCC_Copy_Check::run_queued() );
		$k = self::kept( 'shadow' );
		$this->assertSame( array( 'runs' => 1, 'same' => 1 ), $k['totals'] );
		$this->assertSame( array( 'repeat' => 1 ), $k['skipped'], 'one a request' );
		$row = ZCC_Copy_Check::rows( 'shadow' )[0];
		$this->assertSame( array( 'at' => ZCC_Test_Copy::T0 + 60, 'basis' => 'issued', 'verdict' => 'same', 'order' => 'same', 'whole' => 'same', 'from' => '2026-01-01', 'to' => '2026-01-31', 'lag_min' => 1 ), $row );
		$this->assertSame( array(), ZCC_Copy_Check::run_queued(), 'and only once' );
	}

	public function test_a_change_since_the_ledger_read_is_seen(): void {
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$cases = array(
			'differs ids'     => function () { $this->billing->put( ZCC_Test_Billing::invoice( 30, '2026-01-31', array( 'date_paid' => '2026-01-31', 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) ) ); },
			'differs amounts' => function () { unset( $this->billing->docs[30] ); $this->billing->docs[1]['lines'][0]['qty'] = '2'; },
			'same'            => function () {
				$this->billing->docs[1]['lines'][0]['qty'] = '1';
				$this->billing->docs[1]['notes']           = 'Gate code is 4821';
				ZCC_Invoice_Copy::on_items( 'invoices', array( $this->billing->docs[1] ) );
			},
		);
		foreach ( $cases as $verdict => $change ) {
			$change();
			ZCC_FreshBooks::flush_memo();
			self::tally();
			$this->assertSame( array( 'commission.units' => $verdict ), ZCC_Copy_Check::run_queued() );
		}
		$this->assertSame( 1, self::kept( 'shadow' )['totals']['sealed'], 'where only a sealed code differed' );
		$this->assertStringNotContainsString( '4821', json_encode( $GLOBALS['zdz_test_options'] ) );
	}

	public function test_a_check_that_would_slow_the_site_is_skipped_and_counted(): void {
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		self::tally();
		ZCC_Copy_Check::$request_start = microtime( true ) - 71;
		$this->assertSame( array( 'commission.units' => 'skipped late' ), ZCC_Copy_Check::run_queued() );
		ZCC_Copy_Check::$request_start = microtime( true );
		ZCC_FreshBooks::flush_memo();
		self::tally();
		ZCC_Copy_Check::$shutdown_mem = 0.000001;
		$limit = ini_set( 'memory_limit', '4G' );
		try {
			$this->assertSame( array( 'commission.units' => 'skipped memory' ), ZCC_Copy_Check::run_queued() );
		} finally {
			ini_set( 'memory_limit', $limit );
			ZCC_Copy_Check::$shutdown_mem = null;
		}

		$run  = static function () { return array( 'success' => true ); };
		$ok   = array( 'success' => true, 'error' => '' );
		$read = self::reads( ZCC_Test_Billing::invoice( 1, '2026-01-05' ) );
		$this->assertSame( 'skipped live failed', ZCC_Copy_Check::shadow_later( 'commission.units', array( 'success' => false, 'error' => 'x' ), $read, 1.0, $run ) );
		$this->assertSame( 'skipped live failed', ZCC_Copy_Check::shadow_later( 'commission.units', $ok + array( 'paid_basis' => array( 'success' => false ) ), $read, 1.0, $run ) );
		$this->assertSame( 'skipped no reads', ZCC_Copy_Check::shadow_later( 'commission.units', $ok, array(), 1.0, $run ) );
		$this->assertSame( 'skipped slow', ZCC_Copy_Check::shadow_later( 'commission.units', $ok, $read, 46.0, $run ) );
		$this->assertSame( 'skipped big', ZCC_Copy_Check::shadow_later( 'commission.units', $ok, array( array( 'key' => 'w', 'invoices' => array_fill( 0, 6001, array() ) ) ), 1.0, $run ) );
		$this->assertSame( 'off', ZCC_Copy_Check::shadow_later( 'another.verb', $ok, $read, 1.0, $run ) );
		$this->assertSame( array( 'late' => 1, 'memory' => 1, 'live_failed' => 2, 'no_reads' => 1, 'slow' => 1, 'big' => 1 ), self::kept( 'shadow' )['skipped'] );
	}

	public function test_a_copy_not_ready_is_not_compared(): void {
		ZCC_Invoice_Copy::mark_dirty( 'write' );
		$this->assertSame( 'live', self::tally()['source'] );
		$this->assertSame( array( 'commission.units' => 'not trusted dirty' ), ZCC_Copy_Check::run_queued() );
		$this->assertSame( array( 'runs' => 1, 'not trusted' => 1 ), self::kept( 'shadow' )['totals'] );
		$this->assertSame( 'not trusted dirty', ZCC_Copy_Check::rows( 'shadow' )[0]['verdict'] );
	}

	/* ── after a count from the copy ─────────────────────────────────────── */

	private static function job( array $more = array() ): array {
		return $more + array( 'date_start' => '2026-01-01', 'date_end' => '2026-01-31', 'date_basis' => 'issued', 'also_paid' => true, 'kinds' => '', 'requesting_user_id' => ZCC_Test_World::ADMIN );
	}

	public function test_a_count_from_the_copy_is_counted_again_live(): void {
		$this->assertSame( 'same', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
		$this->assertNotSame( array(), $this->billing->asked );
		$row = ZCC_Copy_Check::rows( 'recheck' )[0];
		$this->assertSame( array( 'same', 'issued', '2026-01-01', '2026-01-31' ), array( $row['verdict'], $row['basis'], $row['from'], $row['to'] ) );

		$this->assertSame( 'skipped sampled', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ), 'one every six hours' );
		ZCC_Invoice_Copy::$now += 21600;
		ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
		ZCC_FreshBooks::flush_memo();
		unset( $this->billing->docs[4] );
		$this->assertSame( 'differs ids', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
		$this->assertSame( array( 'runs' => 2, 'same' => 1, 'differs ids' => 1 ), self::kept( 'recheck' )['totals'] );
		$this->assertCount( 2, ZCC_Copy_Check::rows( 'recheck' ) );
	}

	public function test_a_recheck_never_gets_in_the_way(): void {
		ZCC_Invoice_Copy::$in_cron = false;
		$this->assertSame( 'not now', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ), 'a person never waits on one' );
		$this->assertSame( array(), self::kept( 'recheck' ) );
		ZCC_Invoice_Copy::$in_cron = true;
		$this->assertSame( 'skipped bad job', ZCC_Copy_Check::recheck_run( 'commission.units', self::job( array( 'date_end' => 'x' ) ) ) );
		$this->assertSame( 'skipped bad job', ZCC_Copy_Check::recheck_run( 'another.verb', self::job() ) );
		ZCC_Copy_Check::$request_start = microtime( true ) - 21;
		$this->assertSame( 'skipped late', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ), 'other work in this request went first' );
		ZCC_Copy_Check::$request_start = microtime( true );
		$this->db->sql( "INSERT INTO wp_options VALUES ('zana_ledger_lock', '" . time() . ".123', 'no')" );
		$this->assertSame( 'skipped ledger running', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
		$this->db->sql( 'DELETE FROM wp_options' );
		$this->assertSame( array(), $this->billing->asked, 'nothing was read ...' );
		$this->assertSame( array(), self::kept( 'recheck' )['ran_at'], '... so the six hours are not used up' );

		ZCC_Copy_Check::$budget = 0.0;
		$this->assertSame( 'skipped slow', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ), 'out of time before the first page' );
		$this->assertSame( array(), $this->billing->asked );
		$this->assertArrayHasKey( 'commission.units', self::kept( 'recheck' )['ran_at'], 'a run that began counts' );
		ZCC_Copy_Check::$budget = null;
		ZCC_Invoice_Copy::$now += 21600;
		ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
		$this->billing->fail = 'down';
		$this->assertSame( 'skipped live failed', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
		ZCC_Invoice_Copy::$now += 21600;
		$this->assertSame( 'not trusted stale', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
		$this->assertSame( 'not now', ZCC_Copy_Check::recheck_run( 'commission.units', self::job() ) );
	}

	public function test_a_deadline_ends_with_its_scope(): void {
		$stops = ZCC_FreshBooks::deadline_stops();
		$got   = ZCC_FreshBooks::with_deadline( 1.0, static function () { return array( ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ), ZCC_FreshBooks::last_error() ); } );
		$this->assertSame( array( array(), 'fetch_failed' ), $got, 'under five seconds: the page is not asked for' );
		$this->assertSame( $stops + 1, ZCC_FreshBooks::deadline_stops() );
		$this->assertCount( 7, ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ), 'outside it nothing has a limit' );
	}

	/* ── what is kept ────────────────────────────────────────────────────── */

	public function test_nothing_personal_is_kept_about_a_check(): void {
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$this->billing->docs[1]['fname'] = 'Riley';
		self::tally( self::BOTH );
		ZCC_Copy_Check::run_queued();
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'on';
		self::tally( self::BOTH );
		ZCC_Copy_Check::recheck_run( 'commission.units', self::job() );
		$kept = json_encode( array( self::kept( 'shadow' ), self::kept( 'recheck' ), ZCC_Test_Copy::option( ZCC_Copy_Check::ANSWERS_OPTION ), ZCC_Test_Copy::option( 'zcc_invoice_copy_walk' ), ZCC_Test_Copy::option( 'zcc_invoice_copy_hook' ) ) );
		foreach ( array( 'Riley', 'Example', 'Customer', 'Widget', 'widget', '1001', '1013', '500', '1800', 'counts"', 'units' . '_total' ) as $x ) {
			$this->assertStringNotContainsString( $x, $kept, $x );
		}
	}

	public function test_the_list_shows_only_words_it_knows(): void {
		$GLOBALS['zdz_test_options'][ ZCC_Copy_Check::SHADOW_OPTION ] = array( 'last' => array(
			'junk',
			array( 'at' => '5', 'verdict' => '<b>same</b>', 'basis' => 'x', 'order' => array(), 'whole' => 'maybe', 'from' => '2026-01-01x', 'to' => 'soon', 'lag_min' => 'many' ),
		) );
		$this->assertSame( array( array( 'at' => 5, 'basis' => '', 'verdict' => '', 'order' => '', 'whole' => '', 'from' => '2026-01-01', 'to' => '', 'lag_min' => null ) ), ZCC_Copy_Check::rows( 'shadow' ) );
		$GLOBALS['zdz_test_options'][ ZCC_Copy_Check::SHADOW_OPTION ] = array( 'last' => array_fill( 0, 30, array( 'at' => 1, 'verdict' => 'same' ) ) );
		$this->assertCount( 10, ZCC_Copy_Check::rows( 'shadow' ) );
	}
}
