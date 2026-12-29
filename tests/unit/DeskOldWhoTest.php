<?php
/**
 * The Document desk's older documents: who sees which, in the lists and when one is opened.
 *
 *   - those who see everyone's data (the administrator tier, the office) see all; the shared device nothing;
 *   - a salesperson an estimate that one of its rows makes theirs (made, named on it, granted), never one an
 *     administrator removed them from, on any of its rows; a code two people share names nobody;
 *   - an invoice made from such an estimate, or one that names their code when they may make estimates;
 *   - a list holds exactly what opens, whichever way a code is written;
 *   - a read that failed is "could not be read", never "no", and is not remembered.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-old-stubs.php';

final class DeskOldWhoTest extends ZDZ_Test_DeskOld_Case {

	/** The ids a person's list of estimates holds. */
	private function listed( int $uid, string $q = '' ): array {
		$this->again();
		$r = ZEST_Desk_Old::estimates( $uid, $q );
		$this->assertTrue( $r['ok'], $this->db->last_error );
		return array_column( $r['rows'], 'fb_id' );
	}

	private function invoices( int $uid, string $q = '' ): array {
		$this->again();
		$r = ZEST_Desk_Old::invoices( $uid, $q );
		$this->assertTrue( $r['ok'], $r['why'] . ' ' . $this->db->last_error );
		return array_column( $r['rows'], 'fb_id' );
	}

	public function test_an_estimate_is_its_makers_and_everyones_who_sees_all(): void {
		$this->estimate();
		foreach ( array( self::ALEX, self::CASEY, self::SAM ) as $uid ) {
			$this->assertTrue( ZEST_Desk_Old::may_see_estimate( $uid, '501' ), 'person ' . $uid );
			$this->assertNotNull( ZEST_Desk_Old::doc( $uid, 'estimate', '501' ), 'person ' . $uid );
			$this->assertSame( array( '501' ), $this->listed( $uid ), 'person ' . $uid );
		}
		foreach ( array( self::JORDAN, self::RILEY, 0, 999 ) as $uid ) {
			$this->assertFalse( ZEST_Desk_Old::may_see_estimate( $uid, '501' ), 'person ' . $uid );
			$this->assertNull( ZEST_Desk_Old::doc( $uid, 'estimate', '501' ), 'person ' . $uid );
			$this->assertFalse( ZEST_Desk_Old::read_failed() );
		}
		$this->assertSame( array(), $this->listed( self::JORDAN ) );
	}

	public function test_a_code_names_its_one_holder_however_it_is_written(): void {
		$ways = array(
			array( 'salesperson' => 'JJ' ),
			array( 'salesperson' => 'AA & JJ' ),
			array( 'items_json' => self::items( 'JJ' ) ),
			array( 'items_json' => self::items( 'jj' ) ),
			array( 'items_json' => self::items( 'J.J.' ) ),
			array( 'items_json' => self::items( 'KK/JJ' ) ),
			array( 'items_json' => self::items( 'KK, JJ and LL' ) ),
			array( 'items_json' => (string) json_encode( array( array( 'name' => 'Property location', 'description' => "Northtown\n(JJ)", 'unit_cost' => array( 'amount' => 0 ), 'qty' => 1 ) ) ) ),
			array( 'notes' => "Call first.\nSubmitted by: JJ (blue van)" ),
			array( 'notes' => 'submitted by:   jj' ),
		);
		foreach ( $ways as $i => $over ) {
			$this->estimate( $over + array( 'billing_doc_id' => (string) ( 600 + $i ), 'created_by' => self::CASEY, 'salesperson' => '', 'items_json' => self::items( 'KK' ), 'notes' => '' ) );
		}
		$want = array_map( 'strval', range( 609, 600 ) );
		foreach ( $want as $id ) {
			$this->assertTrue( ZEST_Desk_Old::may_see_estimate( self::JORDAN, $id ), 'estimate ' . $id );
		}
		$this->assertSame( $want, $this->listed( self::JORDAN ), 'the list holds exactly what opens' );
	}

	public function test_words_that_only_contain_a_code_are_not_a_code(): void {
		$this->estimate( array( 'created_by' => self::CASEY, 'salesperson' => 'AAA', 'items_json' => self::items( 'KK', 111, 'Aardvark (AA) location mat' ), 'notes' => 'See AA, please.' ) );
		$this->assertFalse( ZEST_Desk_Old::may_see_estimate( self::ALEX, '501' ) );
		$this->assertSame( array(), $this->listed( self::ALEX ) );
	}

	public function test_a_code_two_people_share_names_nobody(): void {
		$this->estimate( array( 'created_by' => self::CASEY, 'salesperson' => 'QQ', 'items_json' => self::items( 'QQ' ) ) );
		foreach ( array( self::BLAKE, self::ROBIN ) as $uid ) {
			$this->assertFalse( ZEST_Desk_Old::may_see_estimate( $uid, '501' ) );
			$this->assertSame( array(), $this->listed( $uid ) );
		}
	}

	public function test_an_administrators_grant_opens_it_and_a_removal_closes_it_on_any_row(): void {
		$first = $this->estimate( array( 'created_by' => self::CASEY, 'salesperson' => '', 'items_json' => self::items( 'KK' ) ) );
		$this->estimate( array( 'created_by' => self::ALEX ) );   // a newer row of the same billing estimate
		$GLOBALS['zdz_test_user_meta'][ self::JORDAN ][ ZEST_Access_Requests::META ] = array( 'row:' . $first => array( 'row' => $first ) );
		$this->again();
		$this->assertTrue( ZEST_Desk_Old::may_see_estimate( self::JORDAN, '501' ), 'granted by one of its rows' );
		$this->assertSame( array( '501' ), $this->listed( self::JORDAN ) );
		$this->assertTrue( ZEST_Desk_Old::may_see_estimate( self::ALEX, '501' ) );

		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZEST_Access_Requests::REVOKED ] = array( 'row:' . $first => array( 'row' => $first ) );
		$this->again();
		$this->assertFalse( ZEST_Desk_Old::may_see_estimate( self::ALEX, '501' ), 'removed from one of its rows: not even as its maker' );
		$this->assertSame( array(), $this->listed( self::ALEX ) );
	}

	/**
	 * In a process of its own: it needs the platform's data permissions, which other suites test the absence of.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_administrator_without_others_data_sees_only_their_own(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		$this->estimate();
		foreach ( array( self::CASEY, self::SAM ) as $uid ) {
			$GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_data_permissions'] = array( 'view_others_data' => 'deny' );
		}
		ZDZ_Data_Permissions::flush_cache();
		foreach ( array( self::CASEY, self::SAM ) as $uid ) {
			$this->assertFalse( ZEST_Desk_Old::may_see_estimate( $uid, '501' ), 'person ' . $uid );
		}
	}

	public function test_without_the_estimates_app_there_are_none_and_never_for_the_shared_device(): void {
		$this->estimate();
		foreach ( array( self::ALEX, self::CASEY ) as $uid ) {
			$this->assertTrue( ZEST_Desk_Old::allowed( $uid ), 'person ' . $uid );
		}
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_allowed_apps'] = array( 'document-desk' );
		$this->again();
		$this->assertFalse( ZEST_Desk_Old::allowed( self::ALEX ), 'their maker, with the desk and without Estimates' );
		$this->assertTrue( ZEST_Desk_Old::allowed( self::JORDAN ) );
		foreach ( array( self::RILEY, 0, 999 ) as $uid ) {
			$this->assertFalse( ZEST_Desk_Old::allowed( $uid ), 'person ' . $uid );
		}
	}

	public function test_one_nobody_made_is_nobodys_and_not_theirs_who_is_not_signed_in(): void {
		$this->estimate( array( 'created_by' => 0, 'salesperson' => '', 'items_json' => self::items( 'KK' ) ) );
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( 'estimateid' => '501' ) );
		foreach ( array( 0, self::ALEX ) as $uid ) {
			$this->assertSame( array( array(), array() ), array( $this->listed( $uid ), $this->invoices( $uid ) ), 'person ' . $uid );
			$this->assertFalse( ZEST_Desk_Old::may_see_estimate( $uid, '501' ) );
			$this->assertFalse( ZEST_Desk_Old::may_see_invoice( $uid, '901' ) );
		}
		$this->assertSame( array( '501' ), $this->listed( self::CASEY ) );
	}

	public function test_a_site_that_never_had_a_billing_system_has_no_older_documents(): void {
		$this->assertFalse( ZEST_Desk_Old::allowed( self::CASEY ) );
		$this->estimate( array( 'billing_doc_id' => '' ) );   // one this site numbers itself
		$this->again();
		$this->assertFalse( ZEST_Desk_Old::allowed( self::CASEY ) );
		$this->ledger_invoice( '901' );
		$this->again();
		$this->assertTrue( ZEST_Desk_Old::allowed( self::CASEY ), 'the ledger of one it had' );
		$this->assertTrue( ZEST_Desk_Old::allowed( self::ALEX ) );
	}

	public function test_copies_that_could_not_be_looked_at_hide_nothing(): void {
		$this->db->fail = array( '/SELECT 1 FROM wp_zest_estimates/' );
		$this->assertTrue( ZEST_Desk_Old::allowed( self::CASEY ) );
	}

	public function test_a_test_record_and_an_invoice_row_are_never_an_older_estimate(): void {
		$this->db->add_column( 'wp_zest_estimates', 'pv_test INTEGER' );
		ZEST_Desk_Old::$privacy = 'ZDZ_Test_DeskOld_Tests';
		$this->estimate( array( 'pv_test' => 9 ) );
		$this->estimate( array( 'billing_doc_id' => '502', 'doc_type' => 'invoice' ) );
		$this->estimate( array( 'billing_doc_id' => '503', 'status' => 'void' ) );
		$this->estimate( array( 'billing_doc_id' => '' ) );
		$this->assertSame( array(), $this->listed( self::CASEY ) );
		foreach ( array( '501', '502', '503' ) as $id ) {
			$this->assertNull( ZEST_Desk_Old::doc( self::CASEY, 'estimate', $id ) );
		}
	}

	/* ── invoices ────────────────────────────────────────────────────── */

	public function test_an_invoice_follows_the_estimate_it_was_made_from(): void {
		$this->estimate();
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( 'estimateid' => '501' ) );
		ZDZ_Test_DeskOld_Bridge::$by_estimate = array( '501' => array( '901' ) );
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ) );
		$this->assertFalse( ZEST_Desk_Old::may_see_invoice( self::JORDAN, '901' ) );
		$this->assertSame( array( '901' ), $this->invoices( self::ALEX ) );
		$this->assertSame( array(), $this->invoices( self::JORDAN ) );
		$this->assertSame( array( '901' ), $this->invoices( self::CASEY ) );
	}

	public function test_an_invoice_that_names_their_code_is_theirs_when_they_may_make_estimates(): void {
		$lines = array( array( 'name' => 'Location', 'description' => 'Springfield - (JJ)', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ), 'amount' => array( 'amount' => '0' ) ) );
		$this->ledger_invoice( '901' );
		$this->copy( '901', array( 'lines' => $lines ) );
		$this->ledger_invoice( '902', array( 'rep_code' => 'JJ', 'invoice_number' => '2002' ) );
		$this->copy( '902' );
		$this->ledger_invoice( '903', array( 'rep_code' => 'JJ', 'rep_inferred' => 1, 'invoice_number' => '2003' ) );   // a guess names nobody
		$this->copy( '903' );
		ZDZ_Test_DeskOld_Bridge::$by_code = array( 'JJ' => array( '901' ) );
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::JORDAN, '901' ) );
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::JORDAN, '902' ) );
		$this->assertFalse( ZEST_Desk_Old::may_see_invoice( self::JORDAN, '903' ) );
		$this->assertEqualsCanonicalizing( array( '901', '902' ), $this->invoices( self::JORDAN ) );
		$GLOBALS['zdz_test_user_meta'][ self::JORDAN ]['zest_can_create_estimate'] = '0';
		$this->again();
		$this->assertFalse( ZEST_Desk_Old::may_see_invoice( self::JORDAN, '901' ) );
		$this->assertSame( array(), $this->invoices( self::JORDAN ) );
	}

	public function test_someone_removed_from_the_estimate_does_not_see_its_invoice_by_their_code(): void {
		$id = $this->estimate( array( 'created_by' => self::CASEY ) );
		$this->ledger_invoice( '901', array( 'rep_code' => 'AA' ) );
		$this->copy( '901', array( 'estimateid' => '501' ) );
		ZDZ_Test_DeskOld_Bridge::$by_estimate = array( '501' => array( '901' ) );
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ) );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ][ ZEST_Access_Requests::REVOKED ] = array( 'row:' . $id => array( 'row' => $id ) );
		$this->again();
		$this->assertFalse( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ) );
		$this->assertSame( array(), $this->invoices( self::ALEX ) );
	}

	public function test_the_row_that_names_its_invoice_leads_to_it(): void {
		$this->db->add_column( 'wp_zest_estimates', "billing_invoice_id TEXT DEFAULT ''" );
		$this->estimate( array( 'billing_invoice_id' => '901', 'status' => 'converted' ) );
		$this->ledger_invoice( '901' );
		$this->copy( '901' );
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ) );
		$this->assertSame( array( '901' ), $this->invoices( self::ALEX ) );
	}

	/* ── what could not be read ──────────────────────────────────────── */

	public function test_a_failed_read_is_never_no_and_is_not_remembered(): void {
		$this->estimate();
		$this->db->fail = array( '/FROM wp_zest_estimates/' );
		$this->assertNull( ZEST_Desk_Old::may_see_estimate( self::ALEX, '501' ) );
		$this->assertTrue( ZEST_Desk_Old::read_failed() );
		$this->assertFalse( ZEST_Desk_Old::may_see( self::ALEX, 'estimate', '501' ), 'for this look only' );
		$this->assertNull( ZEST_Desk_Old::doc( self::ALEX, 'estimate', '501' ) );
		$this->assertTrue( ZEST_Desk_Old::read_failed() );
		$this->assertFalse( ZEST_Desk_Old::estimates( self::ALEX )['ok'] );
		$this->assertSame( 'read_failed', ZEST_Desk_Old::estimates( self::ALEX )['why'] );
		$this->db->fail = array();
		$this->assertTrue( ZEST_Desk_Old::may_see_estimate( self::ALEX, '501' ), 'the next look reads again' );
		$this->assertTrue( ZEST_Desk_Old::may_see( self::ALEX, 'estimate', '501' ) );
	}

	public function test_an_invoice_whose_copy_does_not_answer_is_not_decided_from_another_copy(): void {
		$this->ledger_invoice( '901', array( 'rep_code' => 'AA' ) );
		ZDZ_Test_DeskOld_Book::$saved     = array( '901' => array( 'invoice_number' => '2001', 'lines' => array(), 'estimateid' => '' ) );
		ZDZ_Test_DeskOld_Bridge::$copies  = null;
		$this->assertNull( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ) );
		$this->assertTrue( ZEST_Desk_Old::read_failed() );
		$this->assertSame( 'read_failed', ZEST_Desk_Old::invoices( self::ALEX )['why'] );
		ZDZ_Test_DeskOld_Bridge::$copies = array();
		$this->assertTrue( ZEST_Desk_Old::may_see_invoice( self::ALEX, '901' ), 'no whole copy: the ledger and the charts\' feed' );
	}

	public function test_an_id_that_is_none_asks_nothing(): void {
		$this->db->log = array();
		foreach ( array( '', '0', 'a b', "1' OR '1'='1", str_repeat( '9', 70 ), 'manual' ) as $id ) {
			$this->assertFalse( ZEST_Desk_Old::may_see_estimate( self::ALEX, $id ) );
			$this->assertNull( ZEST_Desk_Old::doc( self::CASEY, 'estimate', $id ) );
			$this->assertNull( ZEST_Desk_Old::doc( self::CASEY, 'invoice', $id ) );
		}
		$this->assertNull( ZEST_Desk_Old::doc( self::CASEY, 'invoice', 'inv_1' ), 'the copies keep whole-number ids only' );
		$this->assertSame( array(), $this->db->log );
	}
}
