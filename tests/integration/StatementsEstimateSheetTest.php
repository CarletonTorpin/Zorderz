<?php
/**
 * The statements of an opened estimate and of the Open list, against a real database: a customer's yes and its line in the
 * notes, a paper signing taken back, the lead that waits, off the lists and back, whose estimates the list holds, and the
 * looking up by what was said.
 *
 * @package Zorderz\Tests
 */

final class StatementsEstimateSheetTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		ZEST_Follow_Clock::reset();
		ZEST_Accept_Record::$books  = static function () { return null; };
		ZEST_Accept_Crm::$scheduler = static function () {};
	}

	public function tear_down() {
		ZEST_Accept_Record::$books  = null;
		ZEST_Accept_Crm::$scheduler = null;
		ZEST_Follow_Clock::reset();
		parent::tear_down();
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'doc_type' => 'estimate', 'status' => 'created', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ) );
	}

	private function now( int $id ): array {
		return (array) ZEST_Access::row( $id );
	}

	public function test_a_yes_is_recorded_once_with_one_line_in_the_notes(): void {
		$alex  = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$empty = $this->estimate( array( 'created_by' => $alex ) );
		$words = $this->estimate( array( 'created_by' => $alex, 'notes' => "Ring twice.\nIt's by the \"gate\"." ) );
		foreach ( array( $empty, $words ) as $id ) {
			$old = $this->now( $id );
			$this->assertTrue( ZEST_Accept_Record::mark( $old, $alex )['ok'] );
			$this->assertFalse( ZEST_Accept_Record::mark( $old, $alex )['ok'], 'pressed twice at once: the row was read before the first was written' );
		}
		$this->assertSame( array( 'accepted', 'manual', (string) $alex ), array( $this->now( $words )['status'], $this->now( $words )['accepted_source'], $this->now( $words )['accepted_by'] ) );
		$this->assertMatchesRegularExpression( '/\AAccepted for the customer, recorded by AR - [^\n]+\z/', $this->now( $empty )['notes'] );
		$this->assertMatchesRegularExpression( '/\ARing twice\.\nIt\'s by the "gate"\.\nAccepted for the customer, recorded by AR - [^\n]+\z/', $this->now( $words )['notes'] );
	}

	public function test_only_an_acceptance_by_paper_is_taken_back_with_the_paper(): void {
		$paper = $this->estimate( array( 'sent_at' => '2026-01-05 10:00:00', 'status' => 'sent' ) );
		$new   = $this->estimate();
		$other = $this->estimate();
		do_action( 'zagr_signed', $paper, array( 'via' => 'paper', 'by' => 3 ) );
		do_action( 'zagr_signed', $new, array( 'via' => 'paper', 'by' => 3 ) );
		do_action( 'zagr_signed', $other, array( 'via' => 'online', 'by' => 0 ) );
		$this->assertSame( array( 'accepted', 'accepted', 'accepted' ), array( $this->now( $paper )['status'], $this->now( $new )['status'], $this->now( $other )['status'] ) );
		foreach ( array( $paper, $new, $other ) as $id ) {
			do_action( 'zagr_signature_undone', $id );
		}
		$this->assertSame( array( 'sent', 'created', 'accepted' ), array( $this->now( $paper )['status'], $this->now( $new )['status'], $this->now( $other )['status'] ) );
		$this->assertNull( $this->now( $paper )['accepted_at'] );
	}

	public function test_off_the_lists_and_back_as_what_it_was(): void {
		$casey = $this->person( 'Casey Hill', 'zdz_owner', 'CH' );
		foreach ( array( 'created' => array(), 'sent' => array( 'sent_at' => '2026-01-05 10:00:00' ), 'accepted' => array( 'accepted_at' => '2026-01-06 10:00:00' ), 'converted' => array( 'converted_invoice_id' => 4, 'accepted_at' => '2026-01-06 10:00:00' ) ) as $was => $more ) {
			$id = $this->estimate( $more + array( 'status' => $was ) );
			$this->assertTrue( ZEST_Sheet::off( $this->now( $id ), $casey, false )['ok'] );
			$this->assertSame( 'void', $this->now( $id )['status'] );
			$this->assertFalse( ZEST_Accept_Watch::stamp( $this->now( $id ), 'sync' ), 'an acceptance does not bring it back' );
			$this->assertTrue( ZEST_Sheet::off( $this->now( $id ), $casey, true )['ok'] );
			$this->assertSame( $was, $this->now( $id )['status'] );
		}
		$this->estimate( array( 'status' => 'void', 'billing_doc_id' => '7' ) );
		$this->estimate( array( 'billing_doc_id' => '8', 'crm_lead_id' => '9' ) );
		$this->estimate( array( 'pv_test' => 5 ) );
		$this->estimate( array( 'billing_doc_id' => '8' ) );
		$this->assertSame( array( 'estimates' => 5, 'billing' => 1, 'crm' => 1 ), ZEST_Sheet::counts(), 'each once: two rows of one estimate are one' );
	}

	public function test_the_open_list_and_whose_it_holds(): void {
		$alex   = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$jordan = $this->person( 'Jordan Lee', 'zdz_sales', 'JL' );
		$office = $this->person( 'Sam Hill', 'zdz_operator', 'SH' );
		$casey  = $this->person( 'Casey Hill', 'zdz_owner', 'CH' );
		$a      = $this->estimate( array( 'created_by' => $alex, 'salesperson' => 'AR', 'created_at' => '2026-01-04 10:00:00' ) );
		$sent   = $this->estimate( array( 'created_by' => $jordan, 'salesperson' => 'JL', 'status' => 'sent', 'sent_at' => '2026-01-06 10:00:00', 'created_at' => '2026-01-05 10:00:00' ) );
		$this->estimate( array( 'created_by' => $alex, 'status' => 'accepted', 'accepted_at' => '2026-01-06 10:00:00' ) );
		$this->estimate( array( 'created_by' => $alex, 'status' => 'void' ) );
		$ids = static function ( int $uid, string $which = 'open' ): array { return array_column( ZEST_Lists::reply( $uid, $which )['rows'], 'id' ); };
		$this->assertSame( array( array( $a ), array( $sent ), array(), array( $sent, $a ) ), array( $ids( $alex ), $ids( $jordan ), $ids( $office ), $ids( $casey ) ) );
		update_option( 'zest_office_sees_open', 'on' );
		$this->assertSame( array( array( $sent, $a ), array( $a ) ), array( $ids( $office ), $ids( $alex ) ), 'the office, and nobody else' );
		$this->assertSame( array(), $ids( $office, 'history' ) );
		$this->assertCount( 2, $ids( $alex, 'history' ), 'one that is off the lists is not in its salesperson\'s History' );
	}

	public function test_the_papers_that_ask_too_much_and_where_each_stands(): void {
		update_option( 'zest_deposit_house_limit', array( 'percent' => 10, 'fixed_cents' => 0 ) );
		ZEST_Deposit_Limit::reset();
		$ago  = static function ( int $days ): string { return gmdate( 'Y-m-d H:i:s', time() - 86400 * $days ); };
		$asks = array( 'notes' => 'Terms: 50% deposit required.' );
		$want = array(
			$this->estimate( $asks )                                                                             => 'draft',
			$this->estimate( $asks + array( 'status' => 'sent', 'sent_at' => $ago( 3 ) ) )                       => 'sent',
			$this->estimate( $asks + array( 'status' => 'accepted', 'accepted_at' => $ago( 2 ) ) )               => 'accepted',
			$this->estimate( $asks + array( 'status' => 'accepted', 'accepted_at' => null ) )                    => 'accepted',
		);
		$this->estimate( $asks + array( 'status' => 'accepted', 'accepted_at' => $ago( 500 ) ) );
		foreach ( array( 'declined', 'void', 'converted' ) as $st ) {
			$this->estimate( $asks + array( 'status' => $st ) );
		}
		$this->estimate( $asks + array( 'pv_test' => 5 ) );
		$this->estimate();
		$scan = new ReflectionMethod( 'ZEST_Deposit_Check', 'scan_own' );
		$scan->setAccessible( true );
		$got = array_column( $scan->invoke( null, 0 )['rows'], 'stage', 'id' );
		ksort( $got );
		$this->assertSame( $want, $got );
		$this->assertSame( array(), $scan->invoke( null, 1 )['rows'] );
		delete_option( 'zest_deposit_house_limit' );
		ZEST_Deposit_Limit::reset();
	}

	public function test_looking_up_by_a_number_or_by_words_of_a_name(): void {
		$alex = $this->person( 'Alex Reed', 'zdz_sales', 'AR' );
		$old  = $this->estimate( array( 'created_by' => $alex, 'billing_doc_num' => '0001001', 'status' => 'accepted', 'accepted_at' => '2026-01-06 10:00:00', 'created_at' => '2026-01-07 10:00:00' ) );
		$new  = $this->estimate( array( 'created_by' => $alex, 'billing_doc_num' => '0001002', 'customer_org' => '100% Example Co' ) );
		$this->estimate( array( 'created_by' => 999, 'billing_doc_num' => '0001003' ) );
		$ids = static function ( string $n, string $c ) use ( $alex ): array { return array_column( ZEST_Accept_Record::find( $alex, $n, $c ), 'id' ); };
		$this->assertSame( array( $old ), $ids( '1001', '' ) );
		$this->assertSame( array( $new, $old ), $ids( '', 'example MORGAN' ), 'the undecided one first' );
		$this->assertSame( array( $new ), $ids( '', '100%' ), 'a percent sign is a percent sign' );
		$this->assertSame( array(), $ids( '1003', '' ), 'somebody else\'s' );
		$ob = $this->estimate( array( 'created_by' => $alex, 'billing_doc_num' => '0001004', 'customer_name' => "Sam O'Sample" ) );
		$this->assertSame( array( $ob ), $ids( '', "O\u{2019}Sample" ), 'typed on a phone' );
		$this->assertSame( array(), $ids( '', 'OxSample' ) );
	}

	public function test_the_lead_waits_once_and_an_old_one_is_given_up(): void {
		global $wpdb;
		$t   = ZEST_DB::estimates_table();
		$old = $this->estimate( array( 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s', time() - 10 * 86400 ), 'crm_sync_status' => ZEST_Accept_Crm::WAITING ) );
		$new = $this->estimate( array( 'status' => 'accepted', 'accepted_at' => gmdate( 'Y-m-d H:i:s' ), 'crm_sync_status' => ZEST_Accept_Crm::WAITING ) );
		$in  = array();
		ZEST_Accept_Crm::$scheduler = static function ( $id ) use ( &$in ) { $in[] = $id; };
		ZEST_Accept_Crm::sweep();
		$this->assertSame( array( array( $new ), (string) ZEST_Accept_Crm::GAVE_UP ), array( $in, $wpdb->get_var( "SELECT crm_sync_status FROM {$t} WHERE id = {$old}" ) ) );
	}
}
