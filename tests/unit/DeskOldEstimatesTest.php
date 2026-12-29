<?php
/**
 * The Document desk's older estimates: what one looks like opened, where it stands, and when it may be sent again.
 *
 *   - its lines, notes, terms, customer and money come from Estimates' own newest row, access codes cut;
 *   - it stands where the more advanced of the row and the assistant's ledger says; an acceptance recorded only here (a
 *     person's, or the customer's on the desk's page) is never shown as the billing system's word;
 *   - only an open one is sent again: not deleted, archived, accepted, declined, without prices, with amounts apart from
 *     its lines, out of date, or over the deposit limit; what could not be read refuses;
 *   - the list and its search: newest first, capped lists say so, deleted ones are left out, those who see all also get
 *     the ones made in the billing system itself.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-old-stubs.php';

final class DeskOldEstimatesTest extends ZDZ_Test_DeskOld_Case {

	private function doc( string $id = '501', int $uid = self::ALEX ): ?array {
		$this->again();
		return ZEST_Desk_Old::doc( $uid, 'estimate', $id );
	}

	/** Why it can't be sent again: the code, or ''. */
	private function why( string $id = '501' ): string {
		$d = $this->doc( $id, self::CASEY );
		$this->assertIsArray( $d );
		$no = ZEST_Desk_Old::refusal( $d, 'send' );
		if ( null !== $no ) {
			$this->assertNotSame( '', $no['message'] );
		}
		return null === $no ? '' : $no['code'];
	}

	/* ── the document ────────────────────────────────────────────────── */

	public function test_an_estimate_opens_from_its_own_newest_row(): void {
		$this->estimate( array( 'items_json' => self::items( 'AA', 50 ) ) );
		$this->estimate( array( 'customer_name' => "Robin  de\tExample", 'reference' => '00001-W', 'terms' => 'Net 30', 'notes' => "Call first.\nGate code: 4821" ) );
		$d = $this->doc();
		$this->assertSame( 'Robin', $d['customer']['first'] );
		$this->assertSame( 'de Example', $d['customer']['last'] );
		$this->assertSame( 'morgan@example.com', $d['email'] );
		$this->assertSame( '1001', $d['number'] );
		$this->assertSame( '77', $d['client_id'] );
		$this->assertSame( 22200, $d['amount_cents'], 'the newest row, two at 111' );
		$this->assertSame( 'Net 30', $d['terms'] );
		$this->assertSame( '00001-W', $d['reference'] );
		$this->assertSame( '2026-01-05', $d['issued'] );
		$this->assertStringNotContainsString( '4821', json_encode( array_diff_key( $d, array( 'row' => 1 ) ) ) );
		$this->assertStringContainsString( 'Call first.', $d['notes'] );
		$widget = $d['lines'][ count( $d['lines'] ) - 1 ];
		$this->assertSame( array( 'name' => 'Widget', 'description' => 'Blue, 12x24', 'qty' => '2', 'rate_cents' => 11100, 'amount_cents' => 22200 ), $widget );
		$this->assertTrue( $d['open'] );
		$this->assertTrue( $d['sent_here'] );
		$this->assertSame( 'estimates_row', $d['source'] );
	}

	public function test_the_apps_own_tax_is_no_amount_apart_from_the_lines(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-tax.php';
		$items = json_decode( self::items( '', 111 ), true );
		foreach ( $items as $i => $l ) {
			$items[ $i ]['tax'] = array( array( 'VAT', 20 ) );
		}
		$this->estimate( array( 'items_json' => json_encode( $items ), 'tax_amount' => '44.40' ) );   // 222.00 x 20%
		$d = $this->doc();
		$this->assertSame( array( 22200, 26640, false ), array( $d['subtotal_cents'], $d['amount_cents'], $d['adjusted'] ) );
		$this->assertNotSame( 'adjusted', $this->why(), 'the desk can show it' );
		$body = ZEST_Desk_Old::body_of( self::ALEX, $d, 'morgan@example.com', 'DESK-E-0105-ABCD' );
		$this->assertSame( 26640, ZEST_Desk_Old::seen_cents( $body ) );
		$this->assertSame( array( array( 'VAT', 20.0 ) ), $body['old_lines'][ count( $body['old_lines'] ) - 1 ]['tax'] );
		$this->estimate( array( 'items_json' => json_encode( $items ), 'tax_amount' => '44.40', 'shipping_amount' => '5.00' ) );
		$this->assertSame( 'adjusted', $this->why(), 'shipping still stands apart' );
	}

	public function test_a_missing_address_or_client_comes_from_the_site_copies(): void {
		$this->estimate( array( 'customer_email' => '', 'billing_cust_id' => '' ) );
		$this->assertSame( '', $this->doc()['email'] );
		$this->ledger_estimate( '501' );
		$this->db->insert( 'wp_zest_client_index', array( 'client_id' => 77, 'email' => 'robin@example.com', 'synced_at' => '2026-01-01 00:00:00' ) );
		$d = $this->doc();
		$this->assertSame( '77', $d['client_id'], 'the ledger keeps the client' );
		$this->assertSame( 'robin@example.com', $d['email'] );
	}

	/* ── where it stands ─────────────────────────────────────────────── */

	public function test_the_more_advanced_of_the_row_and_the_ledger_says_where_it_stands(): void {
		$cases = array(
			// row's status, ledger's row (null: none) => status, open
			array( array( 'status' => 'created', 'sent_at' => null ), null, 'draft', true ),
			array( array( 'status' => 'created' ), null, 'sent', true ),
			array( array( 'status' => 'sent' ), array( 'status_label' => 'viewed' ), 'viewed', true ),
			array( array( 'status' => 'sent' ), array( 'status_label' => 'Replied' ), 'replied', true ),
			array( array( 'status' => 'sent' ), array( 'status_label' => 'draft' ), 'sent', true ),
			array( array( 'status' => 'sent' ), array( 'accepted' => 1 ), 'accepted', false ),
			array( array( 'status' => 'sent' ), array( 'accepted' => 1, 'invoiced' => 1 ), 'invoiced', false ),
			array( array( 'status' => 'accepted', 'accepted_source' => 'watch' ), null, 'accepted', false ),
			array( array( 'status' => 'converted' ), null, 'invoiced', false ),
			array( array( 'status' => 'declined' ), null, 'declined', false ),
			array( array( 'status' => 'sent' ), array( 'vis_state' => 2 ), 'archived', false ),
			array( array( 'status' => 'accepted' ), array( 'vis_state' => 2 ), 'accepted', false ),
			array( array( 'status' => 'sent' ), array( 'status_label' => 'a new word' ), 'sent', true ),
		);
		foreach ( $cases as $i => $c ) {
			$id = (string) ( 700 + $i );
			$this->estimate( $c[0] + array( 'billing_doc_id' => $id ) );
			if ( null !== $c[1] ) {
				$this->ledger_estimate( $id, $c[1] );
			}
			$d = $this->doc( $id );
			$this->assertSame( $c[2], $d['status'], 'case ' . $i );
			$this->assertSame( $c[3], $d['open'], 'case ' . $i );
		}
		$list = array_column( ZEST_Desk_Old::estimates( self::ALEX )['rows'], null, 'fb_id' );
		foreach ( $cases as $i => $c ) {
			$this->assertSame( $c[2], $list[ 700 + $i ]['status'], 'the list says the same, case ' . $i );
			$this->assertSame( $c[3], $list[ 700 + $i ]['open'], 'the list says the same, case ' . $i );
		}
	}

	public function test_an_acceptance_recorded_only_here_is_not_the_billing_systems_word(): void {
		$desk = array( 'approved_at' => '2026-01-07T10:00:00Z', 'fb_accept' => 'waiting' );
		$this->estimate( array( 'status' => 'accepted', 'accepted_at' => '2026-01-07 10:00:00', 'accepted_source' => 'desk' ) );
		$d = $this->doc();
		$this->assertSame( 'accepted', $d['status'], 'it is accepted: it leaves the open ones' );
		$this->assertFalse( $d['open'] );
		$this->assertSame( 'sent', ZEST_Desk_Old::shown_status( $d, $desk ), 'the billing system has not been told yet' );
		$this->assertSame( 'accepted', ZEST_Desk_Old::shown_status( $d, array( 'fb_accept' => 'done' ) + $desk ) );
		$this->assertFalse( ZEST_Desk_Old::marked_here( $d, $desk ), 'the customer approved it, no person marked it' );
		$this->assertFalse( ZEST_Desk_Old::fb_copy_accepted( '501' ) );

		$this->estimate( array( 'billing_doc_id' => '502', 'status' => 'accepted', 'accepted_at' => '2026-01-07 10:00:00', 'accepted_source' => 'manual', 'accepted_by' => self::ALEX ) );
		$d = $this->doc( '502' );
		$this->assertSame( 'sent', ZEST_Desk_Old::shown_status( $d, null ) );
		$this->assertTrue( ZEST_Desk_Old::marked_here( $d, null ), 'a person marked it accepted in Estimates' );
		$this->ledger_estimate( '502', array( 'accepted' => 1 ) );
		$d = $this->doc( '502' );
		$this->assertSame( 'accepted', ZEST_Desk_Old::shown_status( $d, null ), 'now the billing system says it too' );
		$this->assertFalse( ZEST_Desk_Old::marked_here( $d, null ) );
		$this->assertTrue( ZEST_Desk_Old::fb_copy_accepted( '502' ) );
	}

	public function test_one_deleted_in_the_billing_system_is_not_there(): void {
		$this->estimate();
		$this->ledger_estimate( '501', array( 'vis_state' => 1 ) );
		$this->assertNull( $this->doc() );
		$this->assertFalse( ZEST_Desk_Old::read_failed() );
		$this->assertSame( array(), ZEST_Desk_Old::estimates( self::CASEY )['rows'] );
	}

	/* ── may it be sent again? ───────────────────────────────────────── */

	public function test_an_open_estimate_may_be_sent_again(): void {
		$this->estimate();
		$this->assertSame( '', $this->why() );
		$this->ledger_estimate( '501', array( 'amount' => '222.01' ) );
		$this->assertSame( '', $this->why(), 'one cent of rounding is no change' );
	}

	/** A price changed from here is not always in the ledger, and one changed there is heard before the ledger reads it: the later word counts. */
	public function test_the_billing_systems_latest_word_says_whether_the_copy_is_the_document(): void {
		$inc = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/';
		if ( ! class_exists( 'ZEST_Last_Word' ) ) {
			require_once $inc . 'class-zest-last-word.php';
		}
		if ( ! class_exists( 'ZEST_Billing_Doc' ) ) {
			require_once $inc . 'class-zest-billing-doc.php';
		}
		$was = array( ZEST_Billing_Doc::$account, ZEST_Billing_Doc::$transport );
		ZEST_Billing_Doc::$account   = 'acc1';
		ZEST_Billing_Doc::$transport = static function () { return null; };
		$heard = static function ( $total, string $at, string $id = '501', int $vis = 0 ): void {
			$GLOBALS['zdz_test_options']['zest_est_said'] = array( 'since' => '2026-01-01 00:00:00', 'of' => array( $id => array( $at, $total, $vis ) ) );
		};
		try {
			$this->estimate();   // 222.00
			$heard( 250.0, '2025-12-01 10:00:00' );
			$this->assertSame( '', $this->why(), 'said before this copy was made' );
			$heard( 250.0, '2026-02-01 10:00:00' );
			$this->assertSame( 'stale', $this->why(), 'its price was changed there, and this app heard of it before any ledger' );
			$this->ledger_estimate( '501', array( 'amount' => '222.00', 'synced_at' => '2026-01-20 00:00:00' ) );
			$this->assertSame( 'stale', $this->why(), 'the ledger read it before that' );
			$this->assertTrue( ZEST_Desk_Old::changed_since( 'estimate', 22200, ZEST_Desk_Old::est_now( array( '501' ) )['501'] ), 'one on the desk already is shown as changed' );
			$this->ledger_estimate( '501', array( 'amount' => '222.00', 'synced_at' => '2026-02-02 00:00:00' ) );
			$this->assertSame( '', $this->why(), 'the ledger read it after that: it was changed back' );

			$this->ledger_estimate( '501', array( 'amount' => '180.00', 'synced_at' => '2026-01-20 00:00:00' ) );
			$heard( 222.0, '2026-02-01 10:00:00' );
			$this->assertSame( '', $this->why(), 'changed from here; the ledger never heard of it, and the copy is the document' );
			$heard( null, '2026-02-01 10:00:00' );
			$this->assertSame( '', $this->why(), 'this app put its own price there after the ledger read it: noted without one, and the row\'s price stands' );
			$heard( null, '2026-01-10 10:00:00' );
			$this->assertSame( 'stale', $this->why(), '... and the ledger read it after that' );
			$heard( 222.0, '2026-02-01 10:00:00', '501', 1 );
			$this->assertNull( $this->doc(), 'deleted there since the ledger read it' );
			$heard( 222.0, '2026-02-01 10:00:00', '501', 2 );
			$this->assertSame( 'not_open', $this->why(), 'archived there' );
			$this->db->query( "UPDATE wp_zest_estimates SET updated_at = '2026-02-03 00:00:00'" );
			$this->assertSame( '', $this->why(), 'and worked on here since' );
			$this->db->query( "UPDATE wp_zest_estimates SET updated_at = '2026-01-05 00:00:00'" );
			$this->ledger_estimate( '501', array( 'amount' => '222.00', 'vis_state' => 1, 'synced_at' => '2026-01-20 00:00:00' ) );
			$heard( 222.0, '2026-02-01 10:00:00' );
			$this->assertSame( '', $this->why(), 'deleted there when the ledger read it, and brought back' );
			$this->db->query( 'DELETE FROM wp_zana_ledger_estimates' );
			$heard( 222.0, '2026-02-01 10:00:00', '501', 1 );
			$this->assertNull( $this->doc(), 'no ledger at all' );
			$this->ledger_estimate( '501', array( 'amount' => '180.00', 'synced_at' => '2026-01-20 00:00:00' ) );
			$heard( 222.0, '2025-12-01 10:00:00' );
			$this->assertSame( 'stale', $this->why(), 'said before this copy was made' );
			$heard( 222.0, '2026-02-01 10:00:00', '777' );
			$this->assertSame( 'stale', $this->why(), 'said of another estimate' );
		} finally {
			list( ZEST_Billing_Doc::$account, ZEST_Billing_Doc::$transport ) = $was;
			unset( $GLOBALS['zdz_test_options']['zest_est_said'] );
		}
	}

	public function test_what_is_not_open_whole_and_up_to_date_is_refused(): void {
		$cases = array(
			'accepted' => array( array( 'status' => 'accepted' ), null ),
			'declined' => array( array( 'status' => 'declined' ), null ),
			'not_open' => array( array(), array( 'vis_state' => 2 ) ),
			'zero'     => array( array( 'items_json' => self::items( 'AA', 0 ) ), null ),
			'no_lines' => array( array( 'items_json' => '[]' ), null ),
			'adjusted' => array( array( 'discount_type' => 'percent', 'discount_value' => '10' ), null ),
			'stale'    => array( array(), array( 'amount' => '250.00' ) ),
		);
		$n = 800;
		foreach ( $cases as $code => $c ) {
			$id = (string) $n++;
			$this->estimate( $c[0] + array( 'billing_doc_id' => $id ) );
			if ( null !== $c[1] ) {
				$this->ledger_estimate( $id, $c[1] );
			}
			$this->assertSame( $code, $this->why( $id ) );
		}
	}

	public function test_a_declined_follow_up_closes_it_until_it_is_reopened(): void {
		$row = $this->estimate();
		$this->db->insert( 'wp_zest_followups', array( 'estimate_id' => $row, 'billing_doc_id' => '501', 'state' => 'done', 'declined' => 1 ) );
		$this->assertSame( 'declined', $this->why() );
		$this->assertSame( 'declined', $this->doc()['status'] );
		$this->db->insert( 'wp_zest_followups', array( 'estimate_id' => $row, 'billing_doc_id' => '501', 'state' => 'withdrawn', 'declined' => 0 ) );
		$this->assertSame( 'declined', $this->why(), 'a withdrawn ask is not an answer' );
		$this->db->insert( 'wp_zest_followups', array( 'estimate_id' => $row, 'billing_doc_id' => '501', 'state' => 'open', 'declined' => 0 ) );
		$this->assertSame( '', $this->why() );
	}

	public function test_what_could_not_be_read_refuses_and_a_ledger_that_is_not_here_does_not(): void {
		$this->estimate();
		foreach ( array( '/FROM wp_zana_ledger_estimates/', "/SHOW TABLES LIKE 'wp_zana_ledger_estimates'/", '/FROM wp_zest_followups/' ) as $broken ) {
			$this->db->fail = array( $broken );
			$this->assertSame( 'unchecked', $this->why(), $broken );
		}
		$this->db->fail = array();
		$this->db->drop( 'wp_zana_ledger_estimates' );
		$this->assertSame( '', $this->why() );
	}

	public function test_a_deposit_over_the_limit_is_refused_as_estimates_own_send_refuses_it(): void {
		$this->estimate( array( 'notes' => 'We need a 60% deposit to start.' ) );
		$this->assertSame( '', $this->why(), 'no limit in force: nothing to refuse' );
		$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 10, 'fixed_cents' => 100000 );
		$no = ZEST_Desk_Old::refusal( $this->doc(), 'send' );
		$this->assertSame( 'deposit_over', $no['code'] );
		$this->assertStringContainsString( '60%', $no['message'] );
		$this->assertStringContainsString( '#1001', $no['message'] );
		$this->estimate( array( 'notes' => 'We need a 10% deposit to start.' ) );
		$this->assertSame( '', $this->why() );
	}

	public function test_no_payment_is_recorded_on_an_estimate(): void {
		$this->estimate();
		$this->assertSame( 'not_invoice', ZEST_Desk_Old::refusal( $this->doc(), 'pay' )['code'] );
	}

	/* ── the list ────────────────────────────────────────────────────── */

	public function test_a_list_row_says_what_the_screen_shows_and_no_more(): void {
		$this->estimate( array( 'tax_amount' => '10.00', 'customer_name' => "Morgan\nExample" ) );
		$r = ZEST_Desk_Old::estimates( self::ALEX );
		$this->assertSame( array(
			'kind' => 'estimate', 'fb_id' => '501', 'number' => '1001', 'customer' => 'Morgan Example', 'total' => '232.00', 'issued' => '2026-01-05', 'sp' => '', 'area' => '', 'item' => 'Location',
			'status' => 'sent', 'fb_word' => 'sent', 'acc_manual' => false, 'open' => true, 'fb_only' => false,
		), $r['rows'][0] );
		$this->assertFalse( $r['more'] );
		$this->assertFalse( $r['capped'] );
	}

	public function test_only_the_newest_row_of_an_estimate_is_listed_newest_first(): void {
		$this->estimate( array( 'billing_doc_num' => '1001' ) );
		$this->estimate( array( 'billing_doc_id' => '502', 'billing_doc_num' => '1002' ) );
		$this->estimate( array( 'billing_doc_num' => '1001-R' ) );
		$this->assertSame( array( '1001-R', '1002' ), array_column( ZEST_Desk_Old::estimates( self::ALEX )['rows'], 'number' ) );
	}

	public function test_a_search_looks_at_the_number_and_the_customer_of_their_own_only(): void {
		$this->estimate();
		$this->estimate( array( 'billing_doc_id' => '502', 'billing_doc_num' => '1002', 'customer_name' => 'Devin Sample', 'customer_org' => 'Example Co' ) );
		$this->estimate( array( 'billing_doc_id' => '503', 'billing_doc_num' => '1003', 'customer_name' => 'Devin Sample', 'created_by' => self::CASEY, 'salesperson' => 'JJ', 'items_json' => self::items( 'JJ' ) ) );
		$found = function ( int $uid, string $q ) {
			$this->again();
			return array_column( ZEST_Desk_Old::estimates( $uid, $q )['rows'], 'fb_id' );
		};
		$this->assertSame( array( '502' ), $found( self::ALEX, 'devin' ) );
		$this->assertSame( array( '502' ), $found( self::ALEX, 'example co' ) );
		$this->assertSame( array( '501' ), $found( self::ALEX, '1001' ) );
		$this->assertSame( array( '503', '502' ), $found( self::CASEY, 'devin' ) );
		$this->assertSame( array(), $found( self::ALEX, '%' ), 'a sign is looked for as itself' );
	}

	public function test_a_long_list_is_cut_and_says_so(): void {
		for ( $i = 0; $i <= ZEST_Desk_Old::FIND_MAX; $i++ ) {
			$this->estimate( array( 'billing_doc_id' => (string) ( 2000 + $i ), 'billing_doc_num' => (string) ( 2000 + $i ) ) );
		}
		$r = ZEST_Desk_Old::estimates( self::ALEX, 'morgan' );
		$this->assertCount( ZEST_Desk_Old::FIND_MAX, $r['rows'] );
		$this->assertTrue( $r['more'] );
		$this->assertFalse( $r['capped'] );
		$this->assertCount( ZEST_Desk_Old::FIND_MAX + 1, ZEST_Desk_Old::estimates( self::ALEX )['rows'] );
	}

	public function test_those_who_see_all_also_get_the_ones_made_in_the_billing_system(): void {
		$this->estimate();
		ZDZ_Test_DeskOld_Book::$billing_only = array( array( 'fb_estimate_id' => '77001', 'fb_estimate_num' => '1700', 'customer_name' => 'Jamie Sample', 'total' => 55.5, 'est_date' => '2026-01-02', 'sp_code' => 'AA', 'area' => 'Northtown', 'main_item' => 'Widget', 'fb_status' => 3 ) );
		$all = ZEST_Desk_Old::estimates( self::CASEY )['rows'];
		$this->assertSame( array( '501', '77001' ), array_column( $all, 'fb_id' ) );
		$this->assertTrue( $all[1]['fb_only'] );
		$this->assertSame( array( '55.50', 'viewed', true ), array( $all[1]['total'], $all[1]['status'], $all[1]['open'] ) );
		$this->assertCount( 1, ZEST_Desk_Old::estimates( self::ALEX )['rows'], 'nobody else' );
		$this->assertCount( 1, ZEST_Desk_Old::estimates( self::CASEY, '1700' )['rows'] );
		$this->assertCount( 0, ZEST_Desk_Old::estimates( self::CASEY, 'nobody' )['rows'] );
		$this->assertNull( ZEST_Desk_Old::doc( self::CASEY, 'estimate', '77001' ), 'the site has no lines of it to open' );
	}

	/* ── a send from the desk ────────────────────────────────────────── */

	public function test_a_re_send_stamps_the_newest_row_once_and_never_over_a_newer_one(): void {
		$this->estimate( array( 'sent_at' => '2026-01-05 11:00:00' ) );
		$new = $this->estimate( array( 'status' => 'updated', 'sent_at' => null ) );
		$this->assertSame( array( $new, true ), ZEST_Desk_Old::stamp_desk_send( '501', '2026-01-08 09:00:00' ) );
		$row = $this->db->one( 'wp_zest_estimates', 'id', $new );
		$this->assertSame( array( '2026-01-08 09:00:00', 'sent' ), array( $row['sent_at'], $row['status'] ), 'it reads as after Estimates\' own Send' );
		$this->assertSame( array( $new, false ), ZEST_Desk_Old::stamp_desk_send( '501', '2026-01-08 09:00:00' ) );
		$this->assertSame( array( $new, false ), ZEST_Desk_Old::stamp_desk_send( '501', '2026-01-07 09:00:00' ) );
		$this->assertSame( array( 0, false ), ZEST_Desk_Old::stamp_desk_send( '999', '2026-01-08 09:00:00' ) );
		$this->assertSame( array( 0, false ), ZEST_Desk_Old::stamp_desk_send( '501', 'yesterday' ) );
	}

	public function test_a_re_send_never_takes_an_accepted_estimate_back_and_loses_to_a_newer_send_on_another_row(): void {
		$old = $this->estimate( array( 'status' => 'accepted' ) );
		$this->assertTrue( ZEST_Desk_Old::stamp_desk_send( '501', '2026-01-08 09:00:00' )[1] );
		$this->assertSame( 'accepted', $this->db->one( 'wp_zest_estimates', 'id', $old )['status'] );
		$this->estimate( array( 'sent_at' => null ) );
		$this->assertFalse( ZEST_Desk_Old::stamp_desk_send( '501', '2026-01-07 09:00:00' )[1], 'the other row has a newer send' );
	}
}
