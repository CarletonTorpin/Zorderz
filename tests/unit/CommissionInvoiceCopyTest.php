<?php
/**
 * Commission's own copy of the billing system's invoices (ZCC_Invoice_Copy).
 *
 *   - Off is the default and what every unknown word means; while off nothing is stored, read, noted or scheduled.
 *   - No gate or door code is ever written in plain text; an older read never replaces a newer one; a write that fails is
 *     counted, never thrown into the ledger, and the copy is walked again.
 *   - The walk through the history runs in a background job only, reads the main, archived and deleted lists window by
 *     window, picks up where it stopped, and stores every invoice exactly once.
 *   - The copy is trusted only when the walk finished, nothing was missed since, and the ledger is up to date.
 *   - A read of the copy answers what the live read of the same window does, and throws instead of answering nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';

final class CommissionInvoiceCopyTest extends TestCase {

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
	}

	private static function inv( int $id, string $issued = '2026-01-05', array $o = array() ): array {
		return ZCC_Test_Billing::invoice( $id, $issued, $o + array( 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) );
	}

	/* ── the switch ──────────────────────────────────────────────────────── */

	public function test_anything_but_a_word_it_knows_is_off(): void {
		foreach ( array( '', 'off', 'no', '0', 'false', 'disabled', 'onn', 'please', 'live', false, null, array( 'on' ) ) as $v ) {
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = $v;
			$this->assertSame( 'off', ZCC_Invoice_Copy::switch_state(), json_encode( $v ) );
			$this->assertSame( 'off', ZCC_Invoice_Copy::may_answer() );
			$this->assertSame( 'off', ZCC_Invoice_Copy::why_code() );
		}
		unset( $GLOBALS['zdz_test_options']['zcc_invoice_copy'] );
		$this->assertTrue( ZCC_Invoice_Copy::off(), 'never set' );
		foreach ( array( 'on', ' ON ', 'yes', '1', 'true', true ) as $v ) {
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = $v;
			$this->assertSame( 'on', ZCC_Invoice_Copy::switch_state() );
		}
		foreach ( array( 'shadow', 'Paused' ) as $v ) {
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = $v;
			$this->assertTrue( ZCC_Invoice_Copy::shadow_only() );
			$this->assertSame( 'shadow', ZCC_Invoice_Copy::may_answer() );
		}
	}

	public function test_while_off_nothing_is_stored_read_or_noted(): void {
		$this->site( 'off' );
		$before = $GLOBALS['zdz_test_options'];
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 1 ) ) );
		$this->assertSame( 'off', ZCC_Invoice_Copy::heartbeat() );
		ZCC_Invoice_Copy::heartbeat_before_pass();
		ZCC_Invoice_Copy::ensure_scheduled();
		$this->assertSame( array( 'ran' => false, 'more' => false, 'note' => 'off' ), ZCC_Invoice_Copy::walk_step() );
		$this->assertSame( array(), $this->db->log, 'not one query' );
		$this->assertSame( array(), $this->billing->asked, 'not one page' );
		$this->assertSame( $before, $GLOBALS['zdz_test_options'], 'not one option' );
	}

	public function test_switching_it(): void {
		$this->site( 'off' );
		$this->assertFalse( ZCC_Invoice_Copy::set_switch( 'maybe' )['ok'] );
		$this->assertSame( 'off', ZCC_Test_Copy::option( 'zcc_invoice_copy' ), 'an unknown word changes nothing' );

		$this->assertSame( array( 'ok' => true, 'state' => 'shadow', 'error' => '' ), ZCC_Invoice_Copy::set_switch( 'shadow' ) );
		$this->assertSame( ZCC_Test_Copy::T0, ZCC_Test_Copy::option( 'zcc_invoice_copy_hb' ), 'listening from now' );
		$this->assertSame( 0, ZCC_Invoice_Copy::dirty()['last'], 'a first time: nothing was missed' );
		ZCC_Test_World::january( $this->billing );
		ZCC_Test_Copy::walk();
		ZCC_Invoice_Copy::$now += 60;
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );

		$this->assertTrue( ZCC_Invoice_Copy::set_switch( 'on' )['ok'] );
		$this->assertSame( '', ZCC_Invoice_Copy::may_answer(), 'from compare only to on: the copy stays trusted' );
		$this->assertTrue( ZCC_Invoice_Copy::set_switch( 'off' )['ok'] );
		$this->assertCount( 14, $this->db->ids(), 'the rows stay until they are deleted' );

		ZCC_Invoice_Copy::$now += 86400;
		ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
		$this->assertTrue( ZCC_Invoice_Copy::set_switch( 'on' )['ok'] );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code(), 'a day was not heard: the history is walked again' );
		ZCC_Invoice_Copy::$now += 1;
		ZCC_Test_Copy::walk();
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
	}

	public function test_deleting_what_it_stored(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		$this->assertFalse( ZCC_Invoice_Copy::forget()['ok'], 'only while it is off' );
		$this->assertCount( 14, $this->db->ids() );
		ZCC_Invoice_Copy::set_switch( 'off' );
		$this->assertTrue( ZCC_Invoice_Copy::forget()['ok'] );
		$this->assertSame( array(), $this->db->ids() );
		foreach ( array_keys( $GLOBALS['zdz_test_options'] ) as $k ) {
			if ( 0 === strpos( $k, 'zcc_invoice_copy' ) ) {
				$this->assertContains( $k, array( 'zcc_invoice_copy', 'zcc_invoice_copy_db' ), $k . ' is left behind' );
			}
		}
		ZCC_Invoice_Copy::set_switch( 'on' );
		$this->assertSame( 'loading', ZCC_Invoice_Copy::why_code(), 'it starts again from nothing' );
	}

	/* ── sealing and writing ─────────────────────────────────────────────── */

	public function test_no_code_is_ever_written_in_plain_text(): void {
		$inv = self::inv( 1, '2026-01-05', array(
			'notes'  => 'Ring first. Gate code is 4821, then the lockbox 7735.',
			'terms'  => 'Alarm code 6620',
			'street' => '12 Example St, gate code #9031',
			'extra'  => array( 'deep' => array( 'er' => 'the keypad code is 5518' ) ),
			'lines'  => array( array( 'Location', 'Springfield (AL), gate code 4147', 1, 0 ), array( 'Storm lamp #2040', 'Widget A 12 x 24', 2, 500 ) ),
		) );
		$this->assertSame( 1, ZCC_Invoice_Copy::store( array( $inv ), 'hook' )['written'] );
		$all = $this->db->dump();
		foreach ( array( '4821', '7735', '6620', '9031', '5518', '4147' ) as $code ) {
			$this->assertStringNotContainsString( $code, $all );
		}
		$got = ZCC_Invoice_Copy::series( '', '' )[0];
		$this->assertStringContainsString( ZDZ_Sealed::label( 'gate' ), $got['notes'] );
		$this->assertStringStartsWith( 'Ring first.', $got['notes'], 'the other words stay' );
		$this->assertSame( 'Springfield (AL), ' . ZDZ_Sealed::label( 'gate' ), $got['lines'][0]['description'] );
		$this->assertSame( $inv['lines'][1], $got['lines'][1], 'a size is not a code' );
		foreach ( array( 'invoiceid', 'amount', 'create_date', 'customerid', 'status' ) as $k ) {
			$this->assertSame( $inv[ $k ], $got[ $k ], $k );
		}
	}

	public function test_a_newer_read_replaces_an_older_one_never_the_other_way(): void {
		$put = static function ( string $updated, float $owed, string $source = 'hook' ): array {
			return ZCC_Invoice_Copy::store( array( self::inv( 1, '2026-01-05', array( 'updated' => $updated, 'owed' => $owed ) ) ), $source );
		};
		$tally = static function ( string $k ): array {
			return array_merge( array( 'written' => 0, 'same' => 0, 'older' => 0, 'skipped' => 0, 'failed' => 0 ), array( $k => 1 ) );
		};
		$owed = function (): string { return json_decode( $this->db->row( 1 )['doc_json'], true )['outstanding']['amount']; };
		$this->assertSame( $tally( 'written' ), $put( '2026-01-10 10:00:00', 500 ) );
		$this->assertSame( $tally( 'same' ), $put( '2026-01-10 10:00:00', 500 ), 'an identical read writes nothing' );
		$this->assertSame( $tally( 'older' ), $put( '2026-01-09 10:00:00', 900, 'walk' ) );
		$this->assertSame( '500.00', $owed() );
		$this->assertSame( $tally( 'written' ), $put( '2026-01-11 10:00:00', 0 ) );
		$this->assertSame( '0.00', $owed() );
		$this->assertSame( $tally( 'written' ), $put( '2026-01-11 10:00:00', 50 ), 'the same minute: the newest read wins' );
		$this->assertSame( $tally( 'written' ), $put( '', 60 ), 'no time given: the newest read wins' );
		$this->assertSame( '60.00', $owed() );
		$this->assertSame( array( 1 ), $this->db->ids() );
	}

	public function test_a_page_with_repeats_and_junk(): void {
		$r = ZCC_Invoice_Copy::store( array( self::inv( 1 ), 'junk', array( 'notes' => 'no id' ), self::inv( 2 ), self::inv( 1, '2026-01-05', array( 'notes' => 'the later one' ) ) ), 'walk' );
		$this->assertSame( array( 'written' => 2, 'same' => 0, 'older' => 0, 'skipped' => 2, 'failed' => 0 ), $r );
		$this->assertSame( 'the later one', json_decode( $this->db->row( 1 )['doc_json'], true )['notes'] );
		$row = $this->db->row( 2 );
		$this->assertSame( array( '2026-01-05', 'paid', '4', '0', '2026-01-05 12:00:00', 'walk', (string) ZCC_Test_Copy::T0 ),
			array( $row['create_date'], $row['v3_status'], $row['status'], $row['vis_state'], $row['fb_updated'], $row['source'], $row['stored_at'] ) );
		ZCC_Invoice_Copy::store( array( self::inv( 3, 'someday' ) ), 'hook' );
		$this->assertNull( $this->db->row( 3 )['create_date'], 'a date that is not one is none' );
	}

	public function test_a_day_that_does_not_exist_is_no_day(): void {
		$r = ZCC_Invoice_Copy::store( array( ZCC_Test_Billing::invoice( 1, '0000-00-00' ), ZCC_Test_Billing::invoice( 2, '2026-02-30' ), ZCC_Test_Billing::invoice( 3, '' ), ZCC_Test_Billing::invoice( 4, '2028-02-29' ) ), 'hook' );
		$this->assertSame( array( 4, 0 ), array( $r['written'], $r['failed'] ), 'each is kept' );
		$this->assertSame( array( null, null, null, '2028-02-29' ), array_map( function ( $id ) { return $this->db->row( $id )['create_date']; }, array( 1, 2, 3, 4 ) ) );
	}

	public function test_any_text_fits_any_database(): void {
		$inv = self::inv( 1, '2026-01-05', array( 'fname' => "Zo\u{00EB}", 'notes' => "Merci \u{1F600} a/b \"c\"" ) );
		ZCC_Invoice_Copy::store( array( $inv ), 'hook' );
		$json = $this->db->row( 1 )['doc_json'];
		$this->assertSame( 1, preg_match( '/^[\x20-\x7e]+$/D', $json ), 'plain ASCII' );
		$this->assertStringContainsString( 'a/b', $json );
		$this->assertSame( $inv, ZCC_Invoice_Copy::series( '', '' )[0], 'and read back as it was' );
	}

	public function test_a_write_that_fails_is_counted_and_never_printed(): void {
		$this->db->fail = '/^(INSERT|UPDATE) /';
		$this->assertSame( 1, ZCC_Invoice_Copy::store( array( self::inv( 1 ) ), 'hook' )['failed'] );
		$this->assertNotContains( false, $this->db->quiet_at_write, 'the database never prints a customer\'s row' );
		$this->assertFalse( $this->db->quiet, 'its own setting is put back' );
		$this->db->fail = '/^SELECT invoice_id, fb_updated/';
		$this->assertSame( 2, ZCC_Invoice_Copy::store( array( self::inv( 1 ), self::inv( 2 ) ), 'hook' )['failed'], 'what is held could not be read: nothing is written' );
		$this->assertSame( array(), $this->db->ids() );
	}

	public function test_automatically_paid_invoices_are_noticed(): void {
		$this->assertSame( 0, ZCC_Invoice_Copy::autopaid_held() );
		ZCC_Invoice_Copy::store( array( self::inv( 1 ), self::inv( 2, '2026-01-06', array( 'v3_status' => 'autopaid' ) ) ), 'hook' );
		ZCC_Invoice_Copy::$now += 100;
		ZCC_Invoice_Copy::store( array( self::inv( 3, '2026-01-07', array( 'v3_status' => 'auto-paid' ) ) ), 'hook' );
		$this->assertSame( 2, ZCC_Invoice_Copy::autopaid_held() );
		$this->assertSame( ZCC_Test_Copy::T0, ZCC_Invoice_Copy::status()['autopaid_at'], 'when the first one came' );
	}

	/* ── the ledger's hook ───────────────────────────────────────────────── */

	public function test_the_ledgers_pages_are_kept(): void {
		ZCC_Invoice_Copy::on_items( 'estimates', array( self::inv( 9 ) ) );
		$this->assertSame( array(), $this->db->ids(), 'estimates are not invoices' );
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 1 ), self::inv( 2 ) ) );
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 2 ), self::inv( 3 ) ) );
		$this->assertSame( array( 1, 2, 3 ), $this->db->ids() );
		$this->assertSame( 'hook', $this->db->row( 3 )['source'] );
		$h = ZCC_Test_Copy::option( 'zcc_invoice_copy_hook' );
		$this->assertSame( array( 2, 3, 1 ), array( $h['pages'], $h['written'], $h['same'] ) );
		$this->assertSame( 0, ZCC_Invoice_Copy::dirty()['last'] );
	}

	public function test_a_page_that_cannot_be_kept_never_stops_the_ledger(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		$this->db->fail = '/^INSERT /';
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 50 ) ) );
		$this->assertSame( 'write', ZCC_Invoice_Copy::dirty()['why'] );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code() );
		$this->assertTrue( ZCC_Invoice_Copy::walk_due() );

		$this->db->fail = '';
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 51 ) ) );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code(), 'a later good page does not cover the missed one' );
		$this->billing->put( self::inv( 50 ), self::inv( 51 ) );
		ZCC_Invoice_Copy::$now += 200;
		ZCC_Test_Copy::walk();
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
		$this->assertContains( 50, $this->db->ids() );

		unset( $GLOBALS['zdz_test_options']['zcc_invoice_copy_db'] );
		$this->db->fail = '/SHOW TABLES/';
		$GLOBALS['wpdb'] = null;   // no database at all
		ZCC_Invoice_Copy::on_items( 'invoices', array( self::inv( 52 ) ) );
		$this->assertSame( 'table', ZCC_Invoice_Copy::dirty()['why'] );
	}

	/* ── the walk ────────────────────────────────────────────────────────── */

	public function test_the_walk_reads_every_list_from_the_first_day_to_next_year(): void {
		ZCC_Test_World::january( $this->billing );
		$this->billing->put( self::inv( 20, '1994-03-01' ), self::inv( 21, '2026-01-02', array( 'vis_state' => 2 ) ), self::inv( 22, '2027-06-30' ), self::inv( 23, '2028-01-01' ) );
		$this->assertSame( 1, ZCC_Test_Copy::walk(), 'one step is enough for so few' );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 20, 21, 22 ), $this->db->ids(), 'active, archived and deleted, to the end of next year' );
		foreach ( array( 0, 2, 1 ) as $i => $vis ) {
			$list = array_values( array_filter( $this->billing->asked, static function ( $a ) use ( $vis ) { return $vis === $a[2]; } ) );
			$this->assertSame( '1990-01-01', $list[0][0] );
			$this->assertSame( '2027-12-31', end( $list )[1] );
			for ( $k = 1, $n = count( $list ); $k < $n; $k++ ) {
				$this->assertSame( gmdate( 'Y-m-d', strtotime( $list[ $k - 1 ][1] . ' UTC' ) + 86400 ), $list[ $k ][0], 'each window starts the day after the last one' );
			}
		}
		$w = ZCC_Invoice_Copy::walk();
		$this->assertFalse( $w['active'] );
		$this->assertSame( array( ZCC_Test_Copy::T0, 1, count( $this->billing->asked ) ), array( $w['done_at'], $w['walks'], $w['requests'] ) );
		$this->assertSame( array( 'ran' => false, 'more' => false, 'note' => 'nothing to do' ), ZCC_Invoice_Copy::walk_step(), 'and then it rests' );
	}

	public function test_a_window_with_more_than_a_page_is_read_smaller(): void {
		for ( $i = 1; $i <= 340; $i++ ) {
			$this->billing->put( self::inv( $i, gmdate( 'Y-m-d', strtotime( '2025-03-01 UTC' ) + 86400 * intdiv( $i, 6 ) ) ) );
		}
		for ( $i = 1001; $i <= 1250; $i++ ) {
			$this->billing->put( self::inv( $i, '2025-09-09' ) );   // one day with more than two pages
		}
		ZCC_Test_Copy::walk();
		$this->assertCount( 590, $this->db->ids(), 'every one, once' );
		$pages = array();
		foreach ( $this->billing->asked as $a ) {
			if ( $a[3] > 1 ) {
				$this->assertSame( $a[0], $a[1], 'only a single day is ever paged through' );
				$pages[] = $a[3];
			}
		}
		$this->assertSame( array( 2, 3 ), $pages );
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
	}

	public function test_it_runs_in_the_background_only_and_never_beside_the_ledger(): void {
		ZCC_Test_World::january( $this->billing );
		ZCC_Invoice_Copy::$in_cron = false;
		$this->assertFalse( ZCC_Invoice_Copy::walk_step()['ran'], 'a request a person waits on' );
		ZCC_Invoice_Copy::$in_cron = true;
		ZCC_Invoice_Copy::$staging = true;
		$this->assertFalse( ZCC_Invoice_Copy::walk_step()['more'], 'a staging copy of the site' );
		ZCC_Invoice_Copy::$staging     = false;
		ZCC_Invoice_Copy::$ledger_here = false;
		$this->assertFalse( ZCC_Invoice_Copy::walk_step()['more'], 'nothing would keep the copy current' );
		ZCC_Invoice_Copy::$ledger_here = true;

		$this->db->sql( "INSERT INTO wp_options VALUES ('zana_ledger_lock', '" . time() . ".123', 'no')" );
		$r = ZCC_Invoice_Copy::walk_step();
		$this->assertSame( array( false, true ), array( $r['ran'], $r['more'] ), 'the ledger is reading: the next step waits' );
		$this->assertSame( array(), $this->billing->asked );
		$this->db->sql( "UPDATE wp_options SET option_value = '" . ( time() - 400 ) . ".123' WHERE option_name = 'zana_ledger_lock'" );
		$this->assertTrue( ZCC_Invoice_Copy::walk_step()['ran'], 'a lock its owner left behind does not hold it up for ever' );
	}

	public function test_one_step_at_a_time(): void {
		ZCC_Test_World::january( $this->billing );
		$this->db->sql( "INSERT INTO wp_options VALUES ('zcc_invoice_copy_lock', '" . time() . ".1', 'no')" );
		$this->assertSame( 'another step is running', ZCC_Invoice_Copy::walk_step()['note'] );
		$this->db->sql( "UPDATE wp_options SET option_value = '" . ( time() - 301 ) . ".1'" );
		$this->assertTrue( ZCC_Invoice_Copy::walk_step()['ran'], 'a step the host stopped is taken over' );
		$this->assertNull( $this->db->get_var( "SELECT option_value FROM wp_options WHERE option_name = 'zcc_invoice_copy_lock'" ), 'and the lock is given back' );
	}

	public function test_a_step_picks_up_where_the_last_one_stopped(): void {
		ZCC_Test_World::january( $this->billing );
		ZCC_Invoice_Copy::$max_requests = 1;
		$steps = ZCC_Test_Copy::walk( 200 );
		$this->assertSame( count( $this->billing->asked ), $steps, 'one request a step' );
		$this->assertSame( $this->billing->asked, array_values( array_unique( $this->billing->asked, SORT_REGULAR ) ), 'no window is read twice' );
		$this->assertCount( 14, $this->db->ids() );
		ZCC_Invoice_Copy::$budget = 1.0;
		ZCC_Invoice_Copy::mark_dirty( 'write' );
		$this->assertFalse( ZCC_Invoice_Copy::walk_step()['ran'], 'too little time left for a request' );
	}

	public function test_the_billing_system_failing_leaves_the_place(): void {
		ZCC_Test_World::january( $this->billing );
		ZCC_Invoice_Copy::$max_requests = 3;
		ZCC_Invoice_Copy::walk_step();
		$at = ZCC_Invoice_Copy::walk();
		$this->billing->fail = 'down';
		for ( $i = 1; $i <= 5; $i++ ) {
			$this->assertSame( array( 'ran' => false, 'more' => true, 'note' => 'no_answer' ), ZCC_Invoice_Copy::walk_step() );
		}
		$w = ZCC_Invoice_Copy::walk();
		$this->assertSame( array( $at['from'], $at['list_i'], 5, 'no_answer' ), array( $w['from'], $w['list_i'], $w['fail_streak'], $w['last_error'] ) );
		$this->assertSame( 'loading', ZCC_Invoice_Copy::why_code() );
		$this->billing->fail = '';
		ZCC_Test_Copy::walk( 200 );
		$this->assertCount( 14, $this->db->ids() );
		$this->assertSame( array( 0, '' ), array( ZCC_Invoice_Copy::walk()['fail_streak'], ZCC_Invoice_Copy::walk()['last_error'] ) );
	}

	public function test_what_failed_while_it_walked_needs_one_more_walk(): void {
		ZCC_Test_World::january( $this->billing );
		$this->db->fail = '/^INSERT INTO wp_zcc_invoice_copy .*\bExample\b/s';
		$this->assertSame( 'write', ZCC_Invoice_Copy::walk_step()['note'] );
		$this->assertSame( array(), $this->db->ids() );
		$this->db->fail = '';
		ZCC_Invoice_Copy::$now += 120;
		$this->assertTrue( ZCC_Invoice_Copy::walk_step()['more'], 'this walk began before the failure' );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code() );
		ZCC_Invoice_Copy::$now += 120;
		ZCC_Test_Copy::walk();
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
		$this->assertSame( 2, ZCC_Invoice_Copy::walk()['walks'] );
	}

	public function test_another_billing_account_begins_anew(): void {
		ZCC_Invoice_Copy::$account = 'first';
		ZCC_Test_Copy::trusted( $this->billing );
		$this->assertSame( array( 'first', '' ), array( ZCC_Invoice_Copy::walk()['account'], ZCC_Invoice_Copy::why_code() ) );
		ZCC_Invoice_Copy::$account = '';
		$this->assertSame( '', ZCC_Invoice_Copy::why_code(), 'disconnected for a while: still the same business' );

		ZCC_Invoice_Copy::$account = 'second';
		$this->assertSame( array( 'dirty', 'untrusted', true ), array( ZCC_Invoice_Copy::why_code(), ZCC_Invoice_Copy::may_answer(), ZCC_Invoice_Copy::walk_due() ), 'not one more answer from the first' );
		$this->assertStringContainsString( 'Another account', ZCC_Invoice_Copy::why_not() );
		$this->billing->docs = array();
		$this->billing->put( ZCC_Test_Billing::invoice( 71, '2026-01-05', array( 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) ) );
		$this->db->fail = '/^DELETE FROM wp_zcc_invoice_copy/';
		$this->assertSame( array( 'write', 14 ), array( ZCC_Invoice_Copy::walk_step()['note'], count( $this->db->ids() ) ) );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code() );
		$this->db->fail = '';
		ZCC_Invoice_Copy::$max_requests = 1;
		ZCC_Invoice_Copy::walk_step();
		$this->assertSame( array( 'loading', array() ), array( ZCC_Invoice_Copy::why_code(), $this->db->ids() ), 'the first one is gone before anything is read' );

		ZCC_Invoice_Copy::$account = 'third';   // and once more, half way through
		ZCC_Invoice_Copy::$max_requests = null;
		ZCC_Test_Copy::walk();
		$w = ZCC_Invoice_Copy::walk();
		$this->assertSame( array( 'third', 1, '', array( 71 ) ), array( $w['account'], $w['walks'], ZCC_Invoice_Copy::why_code(), $this->db->ids() ) );
	}

	public function test_where_the_history_begins_only_changes_how_many_requests(): void {
		$ids = array();
		$ask = array();
		foreach ( array( 1996, 2024, null ) as $from ) {
			$this->site( 'on' );
			ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0, array( 'loaded_from' => $from ) );
			for ( $i = 0; $i < 90; $i++ ) {
				$this->billing->put( self::inv( $i + 1, ( 1996 + intdiv( $i, 3 ) ) . '-07-01' ) );
			}
			ZCC_Test_Copy::walk( 40 );
			$ids[] = $this->db->ids();
			$ask[] = count( $this->billing->asked );
		}
		$this->assertSame( $ids[0], $ids[1] );
		$this->assertSame( $ids[0], $ids[2] );
		$this->assertCount( 90, $ids[0] );
		$this->assertLessThan( $ask[0], $ask[1] );
	}

	/* ── trust ───────────────────────────────────────────────────────────── */

	public function test_why_it_is_not_trusted(): void {
		$check = function ( string $code ): void {
			$this->assertSame( $code, ZCC_Invoice_Copy::why_code() );
			$this->assertSame( '' === $code, ZCC_Invoice_Copy::trusted() );
			$words = ZCC_Invoice_Copy::why_not();
			$this->assertSame( '' === $code, '' === $words, $code );
			$this->assertDoesNotMatchRegularExpression( '/\x{2013}|\x{2014}/u', $words );
		};
		unset( $GLOBALS['zdz_test_options']['zcc_invoice_copy_db'] );
		$check( 'no table' );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy_db'] = ZCC_Invoice_Copy::SCHEMA;
		ZCC_Invoice_Copy::$ledger_here = false;
		$check( 'no analytics' );
		ZCC_Invoice_Copy::$ledger_here = true;
		$check( 'loading' );
		ZCC_Test_World::january( $this->billing );
		ZCC_Invoice_Copy::$max_requests = 2;
		ZCC_Invoice_Copy::walk_step();
		$check( 'loading' );
		$this->assertStringContainsString( 'list 1 of 3', ZCC_Invoice_Copy::why_not() );
		ZCC_Invoice_Copy::$max_requests = null;
		ZCC_Test_Copy::walk();
		$check( '' );
		ZCC_Test_Copy::ledger( null );
		$check( 'not caught up' );
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 10800 );
		$check( '' );
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 10801 );
		$check( 'stale' );
		$this->assertSame( 'untrusted', ZCC_Invoice_Copy::may_answer() );
		ZCC_Invoice_Copy::mark_dirty( 'write' );
		$check( 'dirty' );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
		$check( 'off' );
	}

	public function test_when_the_ledger_caught_up(): void {
		foreach ( array( '2026-02-10 11:00:00' => 1770721200, 1770721200 => 1770721200, '1770721200' => 1770721200, 'yesterday' => null, '' => null, 0 => null ) as $v => $want ) {
			ZCC_Test_Copy::ledger( null, array( 'caught_up_at' => $v ) );
			$this->assertSame( $want, ZCC_Invoice_Copy::caught_up_at(), json_encode( $v ) );
		}
	}

	public function test_a_question_about_the_last_few_days(): void {
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 901 );
		$this->assertTrue( ZCC_Invoice_Copy::recent_window( '2026-02-03', '2026-02-10' ) );
		$this->assertTrue( ZCC_Invoice_Copy::recent_window( '2026-02-08', '2026-02-28' ), 'and beyond today' );
		$this->assertFalse( ZCC_Invoice_Copy::recent_window( '2026-02-02', '2026-02-10' ), 'more than a week' );
		$this->assertFalse( ZCC_Invoice_Copy::recent_window( '2026-02-08', '2026-02-09' ), 'over yesterday' );
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 - 900 );
		$this->assertFalse( ZCC_Invoice_Copy::recent_window( '2026-02-08', '2026-02-10' ), 'the ledger has just caught up' );
	}

	/* ── the heartbeat ───────────────────────────────────────────────────── */

	public function test_a_read_nobody_heard_walks_the_history_again(): void {
		$t0 = ZCC_Test_Copy::T0;
		$this->assertSame( 'first', ZCC_Invoice_Copy::heartbeat() );
		ZCC_Invoice_Copy::$now = $t0 + 299;
		$this->assertSame( 'wait', ZCC_Invoice_Copy::heartbeat(), 'at most every five minutes' );
		ZCC_Invoice_Copy::$now = $t0 + 300;
		ZCC_Test_Copy::ledger( $t0 + 5000 );
		$this->assertSame( 'beat', ZCC_Invoice_Copy::heartbeat(), 'before any walk there is nothing to miss, and a stamp from the future is another clock' );

		ZCC_Test_Copy::ledger( $t0 );
		ZCC_Test_World::january( $this->billing );
		ZCC_Test_Copy::walk();
		$hb                    = $t0 + 300;
		ZCC_Invoice_Copy::$now = $hb + 7200;
		ZCC_Test_Copy::ledger( $hb + 900 );
		$this->assertSame( 'beat', ZCC_Invoice_Copy::heartbeat(), 'fifteen minutes after the last one is still heard' );
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );

		$hb                    = ZCC_Invoice_Copy::$now;
		ZCC_Invoice_Copy::$now = $hb + 7200;
		ZCC_Test_Copy::ledger( $hb + 100, array( 'last_ok' => gmdate( 'Y-m-d H:i:s', $hb + 901 ) ) );
		$this->assertSame( 'missed', ZCC_Invoice_Copy::heartbeat() );
		$d = ZCC_Invoice_Copy::dirty();
		$this->assertSame( array( 'missed', $hb, $hb + 901 ), array( $d['why'], $d['from'], $d['to'] ) );
		$this->assertSame( 'dirty', ZCC_Invoice_Copy::why_code() );
		$this->assertStringContainsString( 'may have missed an hourly read', ZCC_Invoice_Copy::why_not() );
		ZCC_Invoice_Copy::$now += 200;
		ZCC_Test_Copy::walk();
		ZCC_Test_Copy::ledger( ZCC_Invoice_Copy::$now );
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
	}

	public function test_an_old_process_does_not_cry_wolf(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		ZCC_Invoice_Copy::$now = ZCC_Test_Copy::T0 + 7200;
		ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 + 7000 );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy_hb'] = ZCC_Test_Copy::T0;   // what this long process loaded at its start ...
		$this->db->sql( "INSERT INTO wp_options VALUES ('zcc_invoice_copy_hb', '" . ( ZCC_Test_Copy::T0 + 6900 ) . "', 'yes')" );   // ... and what others wrote since
		$this->assertSame( 'beat', ZCC_Invoice_Copy::heartbeat() );
		$this->assertSame( '', ZCC_Invoice_Copy::why_code() );
	}

	public function test_the_heartbeat_is_fresh_just_before_the_ledgers_pass(): void {
		ZCC_Invoice_Copy::heartbeat();
		ZCC_Invoice_Copy::$now += 200;
		ZCC_Invoice_Copy::heartbeat_before_pass();
		$this->assertSame( ZCC_Test_Copy::T0 + 200, ZCC_Test_Copy::option( 'zcc_invoice_copy_hb' ) );
	}

	/* ── reading ─────────────────────────────────────────────────────────── */

	public function test_a_read_answers_what_the_live_read_does(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		foreach ( array( array( '2026-01-01', '2026-01-31' ), array( '2025-10-18', '2026-01-31' ), array( '2026-01-22', '2026-01-22' ), array( '2024-01-01', '2024-12-31' ) ) as $w ) {
			$this->assertSame( ZCC_FreshBooks::fetch_raw( $w[0], $w[1] ), ZCC_Invoice_Copy::series( $w[0], $w[1] ), $w[0] );
		}
		$this->assertCount( 13, ZCC_Invoice_Copy::series( '', '' ), 'no bound: everything but the deleted one' );
		$this->assertSame( array( 2 ), array_column( ZCC_Invoice_Copy::series( '2026-01-01', '2026-01-31', 'partial' ), 'id' ) );
	}

	public function test_it_returns_archived_invoices_only_where_the_main_list_does(): void {
		$this->billing->put( self::inv( 1 ), self::inv( 2, '2026-01-06', array( 'vis_state' => 2 ) ) );
		ZCC_Test_Copy::walk();
		$this->assertSame( array( 0 ), ZCC_Invoice_Copy::main_list_vis() );
		$this->assertSame( array( 1 ), array_column( ZCC_Invoice_Copy::series( '', '' ), 'id' ) );

		$this->site( 'on' );
		$this->billing->main_vis = array( 0, 2 );
		$this->billing->put( self::inv( 1 ), self::inv( 2, '2026-01-06', array( 'vis_state' => 2 ) ) );
		ZCC_Test_Copy::walk();
		$this->assertSame( array( 0, 2 ), ZCC_Invoice_Copy::main_list_vis() );
		$this->assertSame( array( 2, 1 ), array_column( ZCC_Invoice_Copy::series( '', '' ), 'id' ) );
	}

	public function test_it_keeps_the_billing_systems_own_order(): void {
		$a = array( 'create_date' => '2026-01-05', 'id' => 7, 'invoice_number' => '0100' );
		$b = array( 'create_date' => '2026-01-04', 'id' => 9, 'invoice_number' => '0099' );
		$c = array( 'create_date' => '2026-01-05', 'id' => 6, 'invoice_number' => '0101' );
		$this->assertLessThan( 0, ZCC_Invoice_Copy::order_compare( 'date_id', $a, $b ), 'the newest date first' );
		$this->assertGreaterThan( 0, ZCC_Invoice_Copy::order_compare( 'id', $a, $b ), 'the newest id first' );
		$this->assertLessThan( 0, ZCC_Invoice_Copy::order_compare( 'date_id', $a, $c ) );
		$this->assertGreaterThan( 0, ZCC_Invoice_Copy::order_compare( 'date_number', $a, $c ), 'the highest number first' );
		$this->assertSame( 'date_id', ZCC_Invoice_Copy::order_rule(), 'nothing seen yet' );

		// a billing system that lists by the newest id alone
		ZCC_Invoice_Copy::$fb = new class() {
			public function list_invoices_page( array $s, int $page, int $timeout ): array {
				$docs = empty( $s['vis_state'] ) && $s['date_min'] <= '2026-01-04' && $s['date_max'] >= '2026-01-20'
					? array( ZCC_Test_Billing::invoice( 9, '2026-01-04' ), ZCC_Test_Billing::invoice( 8, '2026-01-20' ), ZCC_Test_Billing::invoice( 5, '2026-01-10' ) ) : array();
				return array( 'invoices' => $docs, 'pages' => 1, 'total' => count( $docs ) );
			}
		};
		ZCC_Test_Copy::walk();
		$this->assertSame( 'id', ZCC_Invoice_Copy::order_rule() );
		$this->assertSame( array( 9, 8, 5 ), array_column( ZCC_Invoice_Copy::series( '', '' ), 'id' ) );
	}

	public function test_a_copy_that_cannot_be_read_never_answers_nothing(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		$throws = function (): bool {
			try {
				ZCC_Invoice_Copy::series( '2026-01-01', '2026-01-31' );
				return false;
			} catch ( RuntimeException $e ) {
				return true;
			}
		};
		$this->assertFalse( $throws() );
		$this->db->fail = '/^SELECT doc_json/';
		$this->assertTrue( $throws(), 'the database failed' );
		$this->db->fail = '';
		$limit = ini_set( 'memory_limit', '4G' );
		ZCC_Invoice_Copy::$read_mem = 0.0;
		$this->assertTrue( $throws(), 'more invoices than there is room for' );
		ZCC_Invoice_Copy::$read_mem = null;
		$this->assertFalse( $throws() );
		ini_set( 'memory_limit', $limit );
		$this->db->sql( "UPDATE wp_zcc_invoice_copy SET doc_json = '{\"id\":1,' WHERE invoice_id = 1" );
		$this->assertTrue( $throws(), 'a row cut short' );
		unset( $GLOBALS['zdz_test_options']['zcc_invoice_copy_db'] );
		$this->assertTrue( $throws(), 'not set up' );
	}

	public function test_what_the_screen_is_told(): void {
		ZCC_Test_Copy::trusted( $this->billing );
		$st = ZCC_Invoice_Copy::status();
		$this->assertSame( array( 'on', '', '', 14, ZCC_Test_Copy::T0, '', ZCC_Test_Copy::T0 ), array( $st['switch'], $st['may_answer'], $st['code'], $st['rows'], $st['history_at'], $st['walking'], $st['caught_up_at'] ) );
		$this->db->fail = '/COUNT/';
		$this->assertNull( ZCC_Invoice_Copy::status()['rows'], 'not known is not none' );
	}
}
