<?php
/**
 * Estimates: is an estimate still open, and what does it come to, by whoever said it last (ZEST_Last_Word), and what the
 * lists make of it (ZEST_Lists, ZEST_Book_Ajax, ZEST_Follow_Clock).
 *
 *   Each estimate counts once: the newest of its rows speaks for it, and a decision on any of them is one on all.
 *   Only while it is open: accepted, invoiced, deleted or archived there is not, nor one that a ledger which has caught up
 *   does not hold; a ledger that cannot know says nothing.
 *   By its last price: what the billing system answered last, wherever the price was changed.
 *   One the billing system never took stands apart; one it sent itself rests and ages like the others.
 *   Without a billing system every estimate stays on the list, with its own price.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-reach-stubs.php';
require_once __DIR__ . '/support/estimate-book-stubs.php';
if ( ! class_exists( 'ZANA_Ledger' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-ledger.php';
}

final class EstimateLastWordTest extends TestCase {

	const OWNER = 1;
	const SALES = 2;

	/** @var ZDZ_Test_EstBook_DB */
	private $db;

	protected function setUp(): void {
		$this->db = zdz_test_estbook_start( array( self::OWNER => array( 'zdz_owner', 'CC' ), self::SALES => array( 'zdz_sales', 'AB' ) ) );
		foreach ( array( 'billing_status INTEGER DEFAULT 1', 'billing_status_at TEXT', 'accepted_by INTEGER DEFAULT 0', 'accepted_source TEXT DEFAULT \'\'' ) as $col ) {
			$this->db->in->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
		}
		$GLOBALS['zdz_test_options']['zest_db_version'] = '1.29.0';
		ZEST_Follow_Clock::reset();
		$this->connected( true );
	}

	protected function tearDown(): void {
		ZEST_Accept_Watch::$transport = null;
		zdz_test_estbook_end();
		ZEST_Follow_Clock::reset();
	}

	private function connected( bool $on ): void {
		ZEST_Billing_Doc::$account   = $on ? 'acc1' : '';
		ZEST_Billing_Doc::$transport = $on ? static function () { return null; } : null;
	}

	private static function ago( float $days ): string {
		return gmdate( 'Y-m-d H:i:s', (int) ( time() - $days * 86400 ) );
	}

	/** An estimate of this app's, made $days ago, at $price. */
	private function estimate( string $billing, float $days = 30, float $price = 100, array $more = array() ): int {
		return $this->db->estimate( $more + array(
			'billing_doc_id' => $billing, 'billing_doc_num' => $billing, 'created_at' => self::ago( $days ), 'status' => 'created', 'salesperson' => 'AB', 'created_by' => self::SALES, 'customer_email' => 'morgan@example.com',
			'items_json'     => (string) json_encode( array( array( 'description' => 'Widget', 'sub_description' => '', 'unit_price' => $price, 'quantity' => 1 ) ) ),
		) );
	}

	/** A ledger that has read its history back to $from, and every change made until $caught days ago. */
	private function ledger( float $caught = 0.01, array $more = array() ): void {
		$GLOBALS['zdz_test_options']['zana_ledger_state']['estimates'] = $more + array( 'done' => true, 'rows' => 9, 'loaded_from' => (int) gmdate( 'Y' ) - 3, 'caught_up_at' => self::ago( $caught ) );
	}

	private function rows(): array {
		return $this->db->get_results( 'SELECT * FROM wp_zest_estimates ORDER BY id DESC' );
	}

	/** look() for every row there is. */
	private function look(): array {
		ZEST_Follow_Clock::reset();
		return ZEST_Last_Word::look( $this->rows() );
	}

	private static function short( array $one ): array {
		return array( $one['why'], $one['vis'], $one['older'] );
	}

	private static function heard( string $id, $total, float $days = 0, int $vis = 0, int $same = 0 ): void {
		ZEST_Last_Word::heard( array( $id => array( 'id' => $id, 'vis_state' => $vis, 'amount' => null === $total ? null : array( 'amount' => (string) $total, 'code' => 'USD' ) ) ), (int) ( time() - $days * 86400 ), $same );
	}

	private static function said( string $id ): ?array {
		return $GLOBALS['zdz_test_options']['zest_est_said']['of'][ $id ] ?? null;
	}

	/** The Open list as this person gets it: number => total. */
	private static function open( int $uid = self::OWNER ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		ZEST_Follow_Clock::reset();
		return array_column( ZEST_Lists::reply( $uid, 'open' )['rows'], 'total', 'number' );
	}

	/* ------------------------------------------------------------------ once */

	public function test_several_rows_of_one_estimate_are_one_and_the_newest_speaks(): void {
		$a = $this->estimate( '501', 30, 100 );
		$b = $this->estimate( '501', 20, 150 );
		$c = $this->estimate( '501', 10, 200 );
		$d = $this->estimate( '502', 5, 50 );
		$this->assertSame( array( $a => $c, $b => $c, $c => 0, $d => 0 ), $this->sorted( array_map( static function ( $o ) { return $o['older']; }, $this->look() ) ) );
		$this->assertSame( array( 502 => 50.0, 501 => 200.0 ), self::open() );
		$reply = ZEST_Lists::reply( self::OWNER, 'open' );
		$this->assertArrayNotHasKey( 'left', $reply, 'the same estimate is not one that was left out' );
		$all = array_column( ZEST_Lists::reply( self::OWNER, 'history' )['rows'], null, 'id' );
		$this->assertCount( 4, $all, 'every row stands in History' );
		$this->assertSame( array( $c, $c ), array( $all[ $a ]['older'], $all[ $b ]['older'] ) );
		$this->assertArrayNotHasKey( 'older', $all[ $c ] );
		$this->assertSame( 100.0, $all[ $a ]['total'], 'as it was' );
	}

	private function sorted( array $a ): array {
		ksort( $a );
		return $a;
	}

	public function test_estimates_without_a_billing_id_are_never_taken_for_one(): void {
		$this->estimate( '', 30, 100 );
		$this->estimate( '', 20, 200 );
		$this->assertSame( array( 0, 0 ), array_column( $this->look(), 'older' ) );
	}

	public function test_one_off_the_lists_speaks_only_when_there_is_no_other(): void {
		$a = $this->estimate( '501', 30 );
		$b = $this->estimate( '501', 10, 100, array( 'status' => 'void' ) );
		$c = $this->estimate( '502', 10, 100, array( 'status' => 'void' ) );
		$this->assertSame( array( $a => 0, $b => $a, $c => 0 ), $this->sorted( array_map( static function ( $o ) { return $o['older']; }, $this->look() ) ) );
	}

	public function test_a_decision_on_any_row_is_one_on_the_estimate(): void {
		$this->estimate( '501', 30, 100, array( 'status' => 'accepted', 'accepted_at' => self::ago( 3 ) ) );
		$this->estimate( '501', 10, 100 );
		$this->estimate( '502', 10, 80 );
		$this->assertSame( array( 502 => 80.0 ), self::open(), 'accepted on the older row' );
		$this->assertSame( array( 'done' => 1 ), ZEST_Lists::reply( self::OWNER, 'open' )['left'] );
	}

	/* ------------------------------------------------------------------ only while it is open */

	/** What the ledger holds of it => [ why, vis ]. */
	public static function ledgers(): array {
		return array(
			'sent'     => array( array( 'status_label' => 'sent' ), '', 0 ),
			'accepted' => array( array( 'accepted' => 1 ), 'done', 0 ),
			'invoiced' => array( array( 'accepted' => 1, 'invoiced' => 1 ), 'done', 0 ),
			'deleted'  => array( array( 'vis_state' => 1 ), 'gone', 1 ),
			'archived' => array( array( 'vis_state' => 2 ), 'gone', 2 ),
			'accepted, then deleted' => array( array( 'accepted' => 1, 'vis_state' => 1 ), 'gone', 1 ),
		);
	}

	/** @dataProvider ledgers */
	public function test_what_the_ledger_says( array $holds, string $why, int $vis ): void {
		$id = $this->estimate( '501' );
		$this->db->ledger_estimate( 501, $holds + array( 'synced_at' => self::ago( 1 ) ) );
		$this->assertSame( array( $why, $vis, 0 ), self::short( $this->look()[ $id ] ) );
		$this->assertSame( '' === $why ? 1 : 0, count( self::open() ) );
		$row = ZEST_Book_Ajax::estimates( self::OWNER )['rows'][0];
		$this->assertSame( array( '' === $why, 100.0 ), array( $row['open'], $row['total'] ) );
		$this->connected( false );
		$this->assertSame( array( $why, $vis, 0 ), self::short( $this->look()[ $id ] ), 'what was said for certain stays said' );
	}

	public function test_one_put_away_there_and_worked_on_here_since_is_open(): void {
		$old = $this->estimate( '501', 30, 100, array( 'updated_at' => self::ago( 3 ) ) );
		$new = $this->estimate( '502', 30, 100, array( 'updated_at' => self::ago( 1 ) ) );
		$out = $this->estimate( '503', 30, 100, array( 'sent_at' => self::ago( 1 ), 'status' => 'sent' ) );
		foreach ( array( 501, 502, 503 ) as $b ) {
			$this->db->ledger_estimate( $b, array( 'vis_state' => 2, 'synced_at' => self::ago( 2 ) ) );
		}
		$at = $this->look();
		$this->assertSame( array( 'gone', '', '' ), array( $at[ $old ]['why'], $at[ $new ]['why'], $at[ $out ]['why'] ) );
	}

	public function test_the_later_of_the_two_says_whether_it_is_there(): void {
		$id = $this->estimate( '501' );
		$this->db->ledger_estimate( 501, array( 'vis_state' => 1, 'synced_at' => self::ago( 2 ) ) );
		self::heard( '501', 100, 1 );
		$this->assertSame( '', $this->look()[ $id ]['why'], 'brought back there since the ledger read it' );
		self::heard( '501', 100, 0, 1 );
		$this->assertSame( array( 'gone', 1, 0 ), self::short( $this->look()[ $id ] ), 'the billing system\'s own answer, before the ledger hears of it' );
	}

	public function test_one_that_a_ledger_which_has_caught_up_does_not_hold_was_deleted(): void {
		$id = $this->estimate( '501', 30 );
		$this->db->ledger_estimate( 900 );
		$this->ledger();
		$this->assertSame( array( 'gone', 1, 0 ), self::short( $this->look()[ $id ] ) );
		$this->assertSame( array(), self::open() );
		$reply = ZEST_Lists::reply( self::OWNER, 'open' );
		$this->assertSame( array( 'gone' => 1 ), $reply['left'] );
		$this->assertArrayNotHasKey( 'left', ZEST_Lists::reply( self::SALES, 'open' ), 'a salesperson\'s own list only holds what is open' );
	}

	/** The ways a ledger cannot know that an estimate is not there any more. */
	public static function no_word(): array {
		$y = (int) gmdate( 'Y' );
		return array(
			'its history is not read yet'      => array( 0.01, array( 'done' => false ), 30 ),
			'it holds nothing'                 => array( 0.01, array( 'rows' => 0 ), 30 ),
			'it never caught up'               => array( 0.01, array( 'caught_up_at' => null ), 30 ),
			'it stopped four days ago'         => array( 4, array(), 30 ),
			'it does not say from which year'  => array( 0.01, array( 'loaded_from' => null ), 30 ),
			'the estimate is older than it'    => array( 0.01, array( 'loaded_from' => $y - 1 ), 900 ),
			'the estimate was made a day ago'  => array( 0.01, array(), 1 ),
			'it was made after it caught up'   => array( 2.5, array(), 2 ),
		);
	}

	/** @dataProvider no_word */
	public function test_a_ledger_that_cannot_know_says_nothing( float $caught, array $state, float $days ): void {
		$id = $this->estimate( '501', $days );
		$this->db->ledger_estimate( 900 );
		$this->ledger( $caught, $state );
		$this->assertSame( array( '', 0, 0 ), self::short( $this->look()[ $id ] ) );
	}

	public function test_nor_does_one_that_cannot_be_read_or_that_heard_of_it_lately(): void {
		$id = $this->estimate( '501' );
		$this->ledger();
		self::heard( '501', 100, 1 );
		$this->assertSame( '', $this->look()[ $id ]['why'], 'the billing system itself spoke of it yesterday' );
		unset( $GLOBALS['zdz_test_options']['zest_est_said'] );
		$this->assertSame( 'gone', $this->look()[ $id ]['why'] );
		$this->db->broken = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( '', $this->look()[ $id ]['why'], 'a read that failed is no word' );
		$this->assertNull( ZEST_Book::says( array( '501' ) ) );
		$this->db->broken      = array();
		$this->db->in->missing = array( 'wp_zana_ledger_estimates' );
		$this->assertSame( '', $this->look()[ $id ]['why'], 'no copy at all' );
		$this->db->in->missing = array();
		$this->db->in->query( "UPDATE wp_zest_estimates SET billing_doc_id = 'DOC-12'" );
		$this->assertSame( '', $this->look()[ $id ]['why'], 'an id the ledger could never hold' );
	}

	/* ------------------------------------------------------------------ by its last price */

	public function test_the_last_word_on_the_price_wherever_it_was_changed(): void {
		$id = $this->estimate( '501', 30, 100 );
		$this->assertSame( array( 501 => 100.0 ), self::open(), 'nobody has said another' );
		$this->db->ledger_estimate( 501, array( 'amount' => 70, 'synced_at' => self::ago( 0 ) ) );
		$this->assertSame( array( 501 => 100.0 ), self::open(), 'the ledger\'s amount is not a last word' );
		self::heard( '501', 125.5, 2 );
		$this->assertSame( array( 501 => 125.5 ), self::open(), 'changed in the billing system' );
		$this->assertSame( 125.5, ZEST_Book_Ajax::estimates( self::OWNER )['rows'][0]['total'] );
		self::heard( '501', 130, 3 );
		$this->assertSame( array( 501 => 125.5 ), self::open(), 'an answer to an earlier question is not the last word' );
		ZEST_Last_Word::on_saved( 'estimate', '501', array( 'id' => 501, 'amount' => array( 'amount' => '90.00' ) ) );
		$this->assertSame( array( 501 => 90.0 ), self::open(), 'changed here, and taken there' );
		ZEST_Last_Word::on_saved( 'invoice', '501', array( 'id' => 501, 'amount' => array( 'amount' => '7.00' ) ) );
		$this->assertSame( array( 501 => 90.0 ), self::open(), 'an invoice with the same id is another document' );
		$this->connected( false );
		$this->assertSame( array( 501 => 100.0 ), self::open(), 'without a billing system the price is this app\'s own' );
		$this->assertSame( $id, (int) $this->rows()[0]['id'] );
	}

	public function test_a_newer_row_is_a_later_word_than_an_older_answer(): void {
		$this->estimate( '501', 1, 300 );
		self::heard( '501', 100, 2 );
		$this->assertSame( array( 501 => 300.0 ), self::open() );
	}

	public function test_no_price_is_no_word_on_it_and_nothing_is_a_price(): void {
		$this->estimate( '501', 30, 100 );
		$this->estimate( '502', 30, 100 );
		self::heard( '501', null );
		self::heard( '502', 0 );
		$this->assertSame( array( 502 => 0.0, 501 => 100.0 ), self::open() );
		$this->assertSame( array( true, false ), array_column( ZEST_Lists::reply( self::OWNER, 'open' )['rows'], 'needs_price' ) );
	}

	public function test_no_amount_for_somebody_who_may_not_see_prices(): void {
		$this->estimate( '501' );
		self::heard( '501', 4321 );
		$GLOBALS['zdz_test_filters']['zest_field_permissions'] = static function ( $p ) { return array( 'view_pricing' => false ) + $p; };
		$this->assertStringNotContainsString( '4321', json_encode( array( ZEST_Lists::reply( self::OWNER, 'open' ), ZEST_Lists::reply( self::OWNER, 'history' ), ZEST_Book_Ajax::estimates( self::OWNER ) ) ) );
	}

	/* ------------------------------------------------------------------ what is kept */

	public function test_the_same_word_is_not_written_again_and_a_new_one_is(): void {
		self::heard( '501', 100, 0.02 );
		$first = self::said( '501' );
		self::heard( '501', 100, 0, 0, ZEST_Last_Word::SAME_S );
		$this->assertSame( $first, self::said( '501' ), 'said half an hour ago' );
		self::heard( '501', 101, 0, 0, ZEST_Last_Word::SAME_S );
		$this->assertSame( 101.0, self::said( '501' )[1] );
		self::heard( '501', 101, 0, 2, ZEST_Last_Word::SAME_S );
		$this->assertSame( 2, self::said( '501' )[2], 'put away since' );
	}

	public function test_only_so_many_are_kept_and_the_newest_are(): void {
		$docs = array();
		for ( $i = 1; $i <= ZEST_Last_Word::MAX; $i++ ) {
			$docs[ (string) $i ] = array( 'amount' => array( 'amount' => '5' ) );
		}
		ZEST_Last_Word::heard( $docs, time() - 600 );
		self::heard( '7000', 9 );
		$this->assertCount( ZEST_Last_Word::MAX, $GLOBALS['zdz_test_options']['zest_est_said']['of'] );
		$this->assertSame( 9.0, self::said( '7000' )[1] );
	}

	public function test_what_is_no_document_is_not_kept(): void {
		ZEST_Last_Word::heard( array( '501' => null, 'a b' => array( 'amount' => 5 ) ), time() );
		ZEST_Last_Word::seen( null, time() );
		ZEST_Last_Word::seen( array( 'amount' => 5 ), time() );
		$this->assertSame( array(), $GLOBALS['zdz_test_options']['zest_est_said']['of'] ?? array() );
		ZEST_Last_Word::seen( array( 'estimateid' => 77, 'amount' => '5.25' ), time() );
		$this->assertSame( 5.25, self::said( '77' )[1] );
	}

	/** It stands beside a save that is done: a word that cannot be kept must not make the save look undone. */
	public function test_a_word_that_cannot_be_kept_stops_nothing(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $sql, ...$a ) { return $sql; }
			public function get_var( $sql ) { throw new RuntimeException( 'the database went away' ); }
		};
		$log = (string) tempnam( sys_get_temp_dir(), 'zest-said' );
		$was = ini_set( 'error_log', $log );
		self::heard( '501', 100 );
		ini_set( 'error_log', (string) $was );
		$this->assertStringContainsString( 'could not be kept (RuntimeException)', (string) file_get_contents( $log ) );
		unlink( $log );
		$this->assertNull( self::said( '501' ) );
	}

	public function test_an_account_in_privacy_view_leaves_no_trace(): void {
		$GLOBALS['zdz_test_current_user'] = self::SALES;
		$GLOBALS['zdz_test_user_meta'][ self::SALES ]['zdz_privacy_view'] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertTrue( ZEST_Privacy_View::on() );
		self::heard( '501', 100 );
		$this->assertNull( self::said( '501' ) );
	}

	public function test_the_watch_keeps_each_total_it_reads(): void {
		$this->estimate( '501', 5, 100 );
		$this->estimate( '502', 5, 100 );
		ZEST_Accept_Watch::$transport = static function () {
			return array( 'response' => array( 'result' => array( 'estimates' => array(
				array( 'id' => 501, 'status' => 2, 'vis_state' => 0, 'amount' => array( 'amount' => '140.00' ) ),
				array( 'id' => 502, 'status' => 1, 'vis_state' => 1, 'amount' => array( 'amount' => '60.00' ) ),
				array( 'id' => 999, 'status' => 1, 'amount' => array( 'amount' => '1.00' ) ),
			) ) ) );
		};
		ZEST_Accept_Watch::run();
		$this->assertSame( array( 140.0, 1 ), array( self::said( '501' )[1], self::said( '502' )[2] ) );
		$this->assertNull( self::said( '999' ), 'not one of ours' );
		$this->assertSame( array( 501 => 140.0 ), self::open() );
	}

	public function test_a_document_that_was_opened_shows_its_price_on_the_list(): void {
		$this->estimate( '501', 5, 100 );
		ZEST_Billing_Doc::$transport = static function () {
			return array( 'response' => array( 'result' => array( 'estimate' => array( 'amount' => array( 'amount' => '210.00', 'code' => 'USD' ) ) + ZDZ_Test_EstFu_Billing::doc() ) ) );
		};
		ZEST_Book_Ajax::open_doc( 'estimate', '501', '', self::OWNER, true );
		$this->assertSame( array( 501 => 210.0 ), self::open() );
	}

	/* ------------------------------------------------------------------ apart */

	public function test_one_the_billing_system_never_took_stands_apart(): void {
		self::heard( '900', 1, 10 );   // the billing system has been heard here for ten days
		$apart = $this->estimate( '', 5, 100 );
		$old   = $this->estimate( '', 20, 200 );
		$sent  = $this->estimate( '', 5, 300, array( 'sent_at' => self::ago( 4 ), 'status' => 'sent' ) );
		$took  = $this->estimate( '501', 5, 400 );
		$at    = $this->look();
		$this->assertSame( array( true, false, false, false ), array( $at[ $apart ]['apart'], $at[ $old ]['apart'], $at[ $sent ]['apart'], $at[ $took ]['apart'] ), 'not one from before there was a billing system, nor one that went to the customer' );
		$rows = array_column( ZEST_Lists::reply( self::OWNER, 'open' )['rows'], null, 'id' );
		$this->assertCount( 4, $rows, 'it is still on the list' );
		$this->assertSame( array( true, null, null, null ), array( $rows[ $apart ]['apart'] ?? null, $rows[ $old ]['apart'] ?? null, $rows[ $sent ]['apart'] ?? null, $rows[ $took ]['apart'] ?? null ) );
		$book = array_column( ZEST_Book_Ajax::estimates( self::OWNER )['rows'], null, 'id' );
		$this->assertSame( array( true, true ), array( $book[ $apart ]['apart'], $book[ $apart ]['open'] ) );
		$this->connected( false );
		$this->assertFalse( $this->look()[ $apart ]['apart'], 'without a billing system there is nothing to be missing from' );
	}

	public function test_nothing_is_apart_where_the_billing_system_was_never_heard(): void {
		$id = $this->estimate( '', 5 );
		$this->assertFalse( $this->look()[ $id ]['apart'] );
	}

	/* ------------------------------------------------------------------ without a billing system */

	public function test_without_a_billing_system_nothing_leaves_the_list(): void {
		$this->connected( false );
		$this->db->in->missing = array( 'wp_zana_ledger_estimates' );
		$this->estimate( '', 5, 10 );
		$this->estimate( '', 900, 20 );
		$this->estimate( '501', 30, 30 );
		$this->estimate( '', 1, 40, array( 'status' => 'sent', 'sent_at' => self::ago( 1 ) ) );
		$reply = ZEST_Lists::reply( self::OWNER, 'open' );
		$this->assertSame( 100.0, array_sum( array_column( $reply['rows'], 'total' ) ) );
		$this->assertSame( array( false, 4 ), array( isset( $reply['left'] ), count( array_filter( $reply['rows'], static function ( $r ) { return empty( $r['apart'] ); } ) ) ) );
		$this->ledger();   // a copy left from when there was one says nothing of what it lacks
		$this->db->in->missing = array();
		$this->assertCount( 4, ZEST_Lists::reply( self::OWNER, 'open' )['rows'] );
	}

	/* ------------------------------------------------------------------ the overview, the follow-ups */

	public function test_the_overview_counts_what_the_open_list_counts_and_says_what_is_left_out(): void {
		$this->estimate( '501', 30, 100 );
		$new = $this->estimate( '501', 20, 150 );
		$won = $this->estimate( '502', 20, 70 );
		$del = $this->estimate( '503', 20, 60 );
		$no  = $this->estimate( '504', 20, 50, array( 'status' => 'declined' ) );
		foreach ( array( 501 => array(), 502 => array( 'accepted' => 1 ), 503 => array( 'vis_state' => 1 ), 504 => array( 'vis_state' => 1 ) ) as $b => $holds ) {
			$this->db->ledger_estimate( $b, $holds + array( 'synced_at' => self::ago( 1 ) ) );
		}
		$r    = ZEST_Book_Ajax::estimates( self::OWNER );
		$rows = array_column( $r['rows'], null, 'id' );
		$this->assertSame( array( $new ), array_keys( array_filter( $rows, static function ( $x ) { return $x['open']; } ) ) );
		$this->assertSame( array( 'done' => 1, 'gone' => 1 ), $r['left'], 'a declined one was no longer open here either' );
		$this->assertSame( array( 'Accepted', 5, 'Deleted in billing' ), array( $rows[ $won ]['word'], $rows[ $won ]['st'], $rows[ $del ]['word'] ) );
		$this->assertFalse( $rows[ $no ]['open'] );
		$words = array_column( ZEST_Lists::reply( self::OWNER, 'history' )['rows'], 'word', 'id' );
		$this->assertSame( array( 'Accepted', 'Deleted in billing', 'Deleted in billing' ), array( $words[ $won ], $words[ $del ], $words[ $no ] ) );
	}

	public function test_nobody_is_told_to_follow_up_one_that_is_not_there(): void {
		$GLOBALS['zdz_test_options']['zest_follow_rhythm'] = array( 'enabled' => '1' );
		ZEST_Follow_Clock::reset();
		$this->assertTrue( ZEST_Follow_Clock::on() );
		$sent = array( 'status' => 'sent', 'sent_at' => self::ago( 12 ), 'billing_status' => 3 );
		$here = $this->estimate( '501', 13, 100, $sent );
		$gone = $this->estimate( '502', 13, 100, $sent );
		$this->assertEqualsCanonicalizing( array( $here, $gone ), ZEST_Follow_Clock::due_ids() );
		$this->db->ledger_estimate( 502, array( 'vis_state' => 1 ) );
		ZEST_Follow_Clock::forget_due();
		$this->assertSame( array( $here ), ZEST_Follow_Clock::due_ids() );
		$GLOBALS['zdz_test_current_user'] = self::OWNER;
		$won = $this->estimate( '503', 13, 100, array( 'status' => 'accepted', 'accepted_at' => self::ago( 1 ) ) + $sent );
		$got = ZEST_Follow_Lines::filter( array(), self::OWNER, array( $here, $gone, $won ), false );
		$this->assertSame( array( $here => 'due' ), array_diff( array_map( static function ( $l ) { return $l['stage']; }, $got['rows'] ), array( 'closed' ) ), 'nor does another app show a line under it' );
	}

	/** Sent from the billing system's own screen: this app never heard, and the estimate ages all the same. */
	public function test_one_the_billing_system_sent_itself_rests_like_the_others(): void {
		$old  = $this->estimate( '501', 200 );
		$new  = $this->estimate( '502', 5 );
		$not  = $this->estimate( '503', 200 );
		$this->db->ledger_estimate( 501, array( 'est_date' => substr( self::ago( 190 ), 0, 10 ) ) );
		$this->db->ledger_estimate( 502, array( 'est_date' => substr( self::ago( 4 ), 0, 10 ), 'status_label' => 'viewed' ) );
		$this->db->ledger_estimate( 503, array( 'status_label' => 'draft', 'est_date' => substr( self::ago( 190 ), 0, 10 ) ) );
		$at    = $this->look();
		$draft = array( 'stage' => 'draft', 'due' => false, 'on_list' => true, 'line' => 'Not sent', 'back_on' => '', 'keep' => 'x' );
		$now   = ZEST_Last_Word::rest_sent_there( array( $old => $draft, $new => $draft, $not => $draft ), $at );
		$this->assertSame( array( false, 'x' ), array( $now[ $old ]['on_list'], $now[ $old ]['keep'] ), 'it rests, and the rest of its line stays' );
		$this->assertNotSame( 'Not sent', $now[ $old ]['line'] );
		$this->assertSame( array( $draft, $draft ), array( $now[ $new ], $now[ $not ] ), 'a new one is never put on the list by a day that was only read, and a draft was never sent' );
		$own = array( 'stage' => 'due' ) + $draft;
		$this->assertSame( array( $old => $own ), ZEST_Last_Word::rest_sent_there( array( $old => $own ), $at ), 'one that this app sent goes by its own day' );
	}

	public function test_the_ledgers_word_moves_the_words_of_a_row_on(): void {
		$row = array( 'status' => 'created', 'billing_status' => 1 );
		$say = static function ( array $at, array $more = array() ) use ( $row ) { return ZEST_Lists::word( $more + $row, $at + ZEST_Last_Word::AS_NEW ); };
		$this->assertSame( array( 'Viewed', 'Replied', 'Accepted', 'Invoiced' ), array( $say( array( 'st' => 3 ) ), $say( array( 'st' => 4 ) ), $say( array( 'st' => 5 ) ), $say( array( 'st' => 6 ) ) ) );
		$this->assertSame( 'Replied', $say( array( 'st' => 2 ), array( 'billing_status' => 4 ) ), 'never back' );
		$this->assertSame( array( 'Archived', 'Deleted in billing', 'Off the lists' ), array( $say( array( 'why' => 'gone', 'vis' => 2 ) ), $say( array( 'why' => 'gone', 'vis' => 1 ) ), $say( array( 'why' => 'gone', 'vis' => 1 ), array( 'status' => 'void' ) ) ) );
	}
}
