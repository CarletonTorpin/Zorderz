<?php
/**
 * What a sent document leaves behind on this site: its row in Estimates, an invoice's link to its estimate, the CRM lead's
 * hand-off and the agreement that is due; and the lists of what a run could not finish.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupRowsTest extends DeskCatchupCase {

	private function rows(): array { return array_values( $GLOBALS['wpdb']->rows ); }

	private function row( array $r ): int {
		$id                            = count( $GLOBALS['wpdb']->rows ) + 1;
		$GLOBALS['wpdb']->rows[ $id ] = $r + array( 'id' => $id, 'billing_doc_id' => '', 'billing_doc_num' => '', 'billing_cust_id' => '', 'customer_email' => 'alex.morgan@example.com', 'customer_name' => 'Alex Morgan', 'accepted_at' => null, 'status' => 'created', 'billing_invoice_id' => '', 'billing_invoice_num' => '' );
		return $id;
	}

	private function pending( string $list ): array { return (array) DeskLine::option( $list ); }

	/* ─────────────────────────── the estimate's row ─────────────────────────── */

	public function test_a_sent_estimate_has_the_row_estimates_would_have_given_it(): void {
		DeskLine::writes_codes();
		$d = DeskLine::doc( 'DESK-E-0304-RWAA', array(
			'row'      => array( 'emailed_at' => '2026-03-04T17:00:00Z', 'created_at' => '2026-03-04T16:00:00Z', 'status' => 'emailed' ),
			'customer' => array( 'company' => 'Example Co', 'street2' => 'Unit 2' ),
		) );
		DeskLine::run();
		$this->assertCount( 1, $this->rows() );
		$r = $this->rows()[0];
		$this->assertSame(
			array( 'Alex Morgan', 'Example Co', 'alex.morgan@example.com', '555-0100', '1 Example Way, Unit 2', 'Springfield', 'NY', '12345', '5000' ),
			array( $r['customer_name'], $r['customer_org'], $r['customer_email'], $r['customer_phone'], $r['customer_street'], $r['customer_city'], $r['customer_state'], $r['customer_zip'], $r['billing_cust_id'] )
		);
		$this->assertSame( array( '5001', '9000', 1, 'created', 'estimate', 'REF-1002' ), array( $r['billing_doc_id'], $r['billing_doc_num'], $r['billing_status'], $r['status'], $r['doc_type'], $r['reference'] ) );
		$this->assertSame( array( 'SB', 7 ), array( $r['salesperson'], $r['created_by'] ) );
		$this->assertSame( array( '2026-03-04 16:00:00', '2026-03-04 17:00:00', null ), array( $r['created_at'], $r['sent_at'], $r['accepted_at'] ) );
		$items = json_decode( $r['items_json'], true );
		$this->assertSame( array( 2, 2 ), array( count( $items ), $r['item_count'] ) );
		$this->assertSame( array( 'Location', 'Widgets' ), array_column( $items, 'description' ) );
		$this->assertSame( DeskLineBooks::created( 'estimates' )[0]['data']['estimate']['notes'], $r['notes'], 'the notes as they were sent' );
		$this->assertDone( $d );
	}

	/** The row says when it was made at the desk; that it reached the billing system only now, and at what price, is noted beside it. */
	public function test_the_estimates_lists_are_told_what_it_comes_to_there(): void {
		DeskLine::doc( 'DESK-E-0304-RWAH' );
		DeskLine::run();
		$this->assertCount( 1, $this->rows() );
		$said = $GLOBALS['zdz_test_options']['zest_est_said']['of']['5001'];
		$this->assertSame( array( 250.0, 0 ), array( $said[1], $said[2] ) );
		$this->assertStringNotContainsString( 'could not be', $this->logged() );
	}

	public function test_one_that_was_never_emailed_has_no_day_it_was_sent(): void {
		DeskLine::doc( 'DESK-E-0304-RWAB' );
		DeskLine::run();
		$this->assertArrayNotHasKey( 'sent_at', $this->rows()[0] );
	}

	public function test_never_a_second_row(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RWAC' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->all_well();
		$this->row( array( 'billing_doc_id' => '5001', 'billing_doc_num' => '9000' ) );
		DeskLine::again( $d );
		DeskLine::later();
		$this->assertDone( $d );
		$this->assertCount( 1, $this->rows() );
	}

	public function test_an_invoice_has_no_row_of_its_own(): void {
		DeskLine::invoice( 'DESK-I-0304-RWAD' );
		DeskLine::run();
		$this->assertSame( array(), $this->rows() );
	}

	public function test_a_row_that_cannot_be_added_is_finished_by_a_later_run(): void {
		$d                     = DeskLine::doc( 'DESK-E-0304-RWAE' );
		$GLOBALS['wpdb']->fail = 'INSERT wp_zest_estimates';
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertArrayHasKey( $d, $this->pending( ZEST_Desk_Catchup::ROW_PENDING ) );
		$this->assertStringNotContainsStringIgnoringCase( 'morgan', $this->logged() );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( 1, DeskLine::later()['rows'] );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( array(), $this->pending( ZEST_Desk_Catchup::ROW_PENDING ) );
	}

	public function test_a_row_added_later_names_the_salesperson_it_was_sent_with(): void {
		$d                     = DeskLine::doc( 'DESK-E-0304-RWAF' );
		$GLOBALS['wpdb']->fail = 'INSERT wp_zest_estimates';
		DeskLine::run();
		$GLOBALS['wpdb']->fail                                  = '';
		$GLOBALS['zdz_test_options']['zest_desk_for_override'] = array( $d => 8 );
		DeskLine::later();
		$this->assertSame( array( 'SB', 7 ), array( $this->rows()[0]['salesperson'], $this->rows()[0]['created_by'] ) );
	}

	public function test_a_run_that_dies_between_the_two_leaves_the_row_for_the_next(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RWAG' );
		DeskLineBooks::$fault = static function ( $m, $p, $q, $x ) {
			if ( 'PUT' === $m ) {
				throw new RuntimeException( 'the host ended the request' );
			}
			return null;
		};
		DeskLine::run();
		$this->assertDone( $d );
		$this->assertSame( array( true, true ), array( isset( $this->pending( ZEST_Desk_Catchup::ROW_PENDING )[ $d ] ), isset( $this->pending( ZEST_Desk_Catchup::REF_PENDING )[ $d ] ) ), 'both were noted before anything was recorded done' );
		$this->all_well();
		$r = DeskLine::later();
		$this->assertSame( array( 1, 1 ), array( $r['rows'], $r['refs'] ) );
	}

	/** @dataProvider not_it_any_more */
	public function test_a_row_still_to_add_of_a_document_that_is_no_longer_it( array $now ): void {
		$d                     = DeskLine::doc( 'DESK-E-0304-RWAH' );
		$GLOBALS['wpdb']->fail = 'INSERT wp_zest_estimates';
		DeskLine::run();
		$GLOBALS['wpdb']->fail     = '';
		DeskLineStore::$docs[ $d ] = array_merge( DeskLineStore::$docs[ $d ], $now );
		DeskLine::later();
		$this->assertSame( array( array(), array() ), array( $this->rows(), $this->pending( ZEST_Desk_Catchup::ROW_PENDING ) ) );
		$this->assertCount( 1, DeskLine::notes( 'row_not_added' ) );
	}

	public static function not_it_any_more(): array {
		return array( 'entered by hand' => array( array( 'fb_id' => 'manual' ) ), 'voided' => array( array( 'fb_state' => 'void', 'status' => 'void' ) ) );
	}

	/* ─────────────────────────── lists that wait ─────────────────────────── */

	/** One entry whose document waits: when it is looked at again. */
	public function test_a_waiting_entry_is_left_alone_longer_and_longer_and_ends_after_a_week(): void {
		$d = DeskLine::doc( 'DESK-E-0304-RWBA', array( 'row' => array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'refused: x' ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::ROW_PENDING ] = array( $d => array( 'fb_id' => '5001', 'number' => 'DESK-E-0304-RWBA', 'tries' => 0, 'at' => DeskLine::$now ) );
		$gaps = array();
		for ( $n = 0; $n < 7; $n++ ) {
			DeskLine::later( 0 === $n ? 0 : 1 + (int) $gaps[ $n - 1 ] );
			$e      = $this->pending( ZEST_Desk_Catchup::ROW_PENDING )[ $d ];
			$gaps[] = $e['gap'];
			$this->assertSame( 0, $e['tries'] );
		}
		$this->assertSame( array( 900, 1800, 3600, 7200, 14400, 14400, 14400 ), $gaps );
		$n = count( DeskLineStore::calls( 'doc.get' ) );
		DeskLine::later( 300 );
		$this->assertCount( $n, DeskLineStore::calls( 'doc.get' ), 'not asked while it rests' );
		DeskLine::later( 7 * 86400 );
		$this->assertSame( array(), $this->pending( ZEST_Desk_Catchup::ROW_PENDING ) );
		$this->assertCount( 1, DeskLine::notes( 'row_not_added' ) );
	}

	public function test_waiting_ones_do_not_keep_a_ready_one_waiting(): void {
		$list = array();
		foreach ( range( 1, 12 ) as $n ) {
			$w          = DeskLine::doc( 'DESK-E-0304-WT' . 'ABCDEFGHJKMN'[ $n - 1 ] . 'A', array( 'row' => array( 'fb_state' => 'check', 'fb_checked' => 1 ) ) );
			$list[ $w ] = array( 'fb_id' => (string) ( 6000 + $n ), 'number' => 'x', 'tries' => 0, 'at' => DeskLine::$now );
		}
		$ready          = DeskLine::doc( 'DESK-E-0304-RWBB', array( 'row' => array( 'fb_state' => 'done', 'fb_id' => '6100', 'fb_number' => '9100', 'fb_client_id' => '5000' ) ) );
		$list[ $ready ] = array( 'fb_id' => '6100', 'number' => 'DESK-E-0304-RWBB', 'tries' => 0, 'at' => DeskLine::$now );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::ROW_PENDING ] = $list;
		DeskLine::run();
		$this->assertCount( 1, $this->rows() );
		$this->assertCount( 12, $this->pending( ZEST_Desk_Catchup::ROW_PENDING ) );
	}

	public function test_all_the_lists_together_ask_the_store_twenty_times_at_most(): void {
		$rows  = array();
		$refs  = array();
		$links = array();
		foreach ( range( 0, 17 ) as $n ) {
			$w           = DeskLine::doc( 'DESK-E-0304-MA' . 'ABCDEFGHJKMNPQRSTU'[ $n ] . 'A', array( 'row' => array( 'fb_state' => 'check', 'fb_checked' => 1 ) ) );
			$rows[ $w ]  = array( 'fb_id' => (string) ( 6000 + $n ), 'number' => 'x', 'tries' => 0, 'at' => DeskLine::$now );
			$refs[ $w ]  = $rows[ $w ] + array( 'kind' => 'estimate', 'reference' => '1001', 'date' => '' );
			$links[ $w ] = array( 'est_fb_id' => '1', 'inv_fb_id' => (string) ( 6000 + $n ), 'inv_number' => '', 'number' => 'x', 'tries' => 0, 'at' => DeskLine::$now );
		}
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::ROW_PENDING ]  = $rows;
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::REF_PENDING ]  = $refs;
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::LINK_PENDING ] = $links;
		$new = DeskLine::doc( 'DESK-E-0304-RWBC' );
		DeskLine::run();
		$this->assertDone( $new, 'what is new still goes' );
		$this->assertLessThanOrEqual( 20, count( DeskLineStore::calls( 'doc.get' ) ) );
	}

	public function test_a_list_past_its_length_says_what_it_dropped(): void {
		foreach ( range( 1, 201 ) as $n ) {
			$this->call( 'ref_pend', 'd_' . $n, 'estimate', (string) $n, 'DESK-E-0304-RWBD', '1001-' . $n, '2026-03-04', '', false );
		}
		$this->assertCount( 200, $this->pending( ZEST_Desk_Catchup::REF_PENDING ) );
		$this->assertSame( 'd_2', array_key_first( $this->pending( ZEST_Desk_Catchup::REF_PENDING ) ) );
		$this->assertCount( 1, DeskLine::notes( 'reference_not_set' ) );
	}

	public function test_a_store_that_fails_on_one_document_only_costs_that_one_a_try(): void {
		$a = DeskLine::doc( 'DESK-E-0304-RWBE', array( 'row' => array( 'fb_state' => 'done', 'fb_id' => '6001' ) ) );
		$b = DeskLine::doc( 'DESK-E-0304-RWBF', array( 'row' => array( 'fb_state' => 'done', 'fb_id' => '6002', 'fb_number' => '9002' ) ) );
		foreach ( array( 'body_missing' => array( 1, 1 ), 'unreachable' => array( 0, 0 ) ) as $error => $want ) {
			$GLOBALS['wpdb']->rows = array();
			$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::ROW_PENDING ] = array( $a => array( 'fb_id' => '6001', 'number' => 'x', 'tries' => 0, 'at' => DeskLine::$now ), $b => array( 'fb_id' => '6002', 'number' => 'y', 'tries' => 0, 'at' => DeskLine::$now ) );
			DeskLineStore::$fault = static function ( $op, $x ) use ( $a, $error ) {
				return 'doc.get' === $op && $a === $x['id'] ? $error : null;
			};
			DeskLine::later();
			$p = $this->pending( ZEST_Desk_Catchup::ROW_PENDING );
			$this->assertSame( $want[0], $p[ $a ]['tries'], $error );
			$this->assertSame( $a, array_key_last( $p ), 'it goes to the end' );
		}
	}

	/* ─────────────────────────── an invoice and its estimate ─────────────────────────── */

	/** A desk estimate that is done, and its row. Returns [ desk id, billing id ]. */
	private function estimate( string $number = 'DESK-E-0304-SRCA', array $o = array() ): array {
		$d = DeskLine::doc( $number, $o );
		DeskLine::run();
		$this->assertDone( $d );
		return array( $d, (string) DeskLine::row( $d )['fb_id'] );
	}

	private function made_from( ?string $doc, ?string $bill, string $number = 'DESK-I-0304-SRCB', array $o = array() ): string {
		return DeskLine::invoice( $number, array( 'row' => array( 'from_doc' => (string) $doc, 'from_fb' => $bill ) + ( $o['row'] ?? array() ), 'body' => array( 'from_doc' => (string) $doc, 'from_fb' => (string) $bill ) ) + $o );
	}

	public function test_an_invoice_is_linked_to_the_desk_estimate_it_came_from(): void {
		$e = DeskLine::doc( 'DESK-E-0304-SRCA' );
		$i = $this->made_from( $e, null );
		DeskLine::run();
		$this->assertDone( $e );
		$this->assertDone( $i );
		$made = DeskLineBooks::created( 'invoices' )[0]['data']['invoice'];
		$this->assertSame( array( 5001, '5000' ), array( $made['estimateid'], (string) $made['customerid'] ), 'the estimate first, then the invoice on its customer' );
		$r = $this->rows()[0];
		$this->assertSame( array( DeskLine::row( $i )['fb_id'], DeskLine::row( $i )['fb_number'], 'converted' ), array( $r['billing_invoice_id'], $r['billing_invoice_num'], $r['status'] ) );
		$this->assertCount( 1, DeskLineBooks::$clients );
	}

	public function test_a_row_that_has_an_invoice_keeps_it(): void {
		list( $e )                                          = $this->estimate();
		$GLOBALS['wpdb']->rows[1]['billing_invoice_id'] = '4242';
		$i = $this->made_from( $e, null );
		DeskLine::later();
		$this->assertDone( $i );
		$this->assertSame( '4242', $this->rows()[0]['billing_invoice_id'] );
	}

	public function test_an_invoice_from_an_estimate_of_the_billing_system(): void {
		$this->row( array( 'billing_doc_id' => '6123', 'billing_doc_num' => '1001', 'billing_cust_id' => '7001' ) );
		DeskLineBooks::$clients[ 7001 ] = array( 'id' => 7001, 'vis_state' => 0, 'email' => 'alex.morgan@example.com' );
		$i = $this->made_from( null, '1001' );
		DeskLine::run();
		$this->assertDone( $i );
		$made = DeskLineBooks::created( 'invoices' )[0]['data']['invoice'];
		$this->assertSame( array( 6123, '7001' ), array( $made['estimateid'], (string) $made['customerid'] ) );
		$this->assertSame( DeskLine::row( $i )['fb_id'], $this->rows()[0]['billing_invoice_id'] );
	}

	public function test_a_number_this_site_does_not_know_links_to_nothing(): void {
		$i = $this->made_from( null, '4040' );
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertArrayNotHasKey( 'estimateid', DeskLineBooks::created( 'invoices' )[0]['data']['invoice'] );
	}

	public function test_another_customers_estimate_is_neither_linked_nor_waited_for(): void {
		$e = DeskLine::doc( 'DESK-E-0304-SRCC', array( 'row' => array( 'fb_state' => 'sending', 'fb_at' => DeskLineStore::iso() ) ) );
		$i = $this->made_from( $e, null, 'DESK-I-0304-SRCD', array( 'customer' => array( 'name' => 'Casey Robin', 'first' => 'Casey', 'last' => 'Robin', 'email' => 'casey.robin@example.com' ) ) );
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertArrayNotHasKey( 'estimateid', DeskLineBooks::created( 'invoices' )[0]['data']['invoice'] );
	}

	public function test_an_invoice_waits_for_its_estimate_however_long_that_takes(): void {
		$e = DeskLine::doc( 'DESK-E-0304-SRCE', array( 'customer' => array( 'email' => '' ) ) );
		$i = $this->made_from( $e, null, 'DESK-I-0304-SRCF', array( 'customer' => array( 'email' => '' ) ) );
		for ( $n = 0; $n < 6; $n++ ) {
			DeskLine::later();
			$this->assertBack( $i, 'source_not_ready' );
		}
		$this->assertNothingWritten();
	}

	/** @dataProvider estimates_in_trouble */
	public function test_an_invoice_whose_estimate_waits_for_a_person_does_too( array $o, string $code ): void {
		$e = DeskLine::doc( 'DESK-E-0304-SRCG', $o );
		$i = $this->made_from( $e, null, 'DESK-I-0304-SRCH' );
		$b = DeskLine::doc( 'DESK-E-0304-SRCJ' );
		if ( 'estimate_unreadable' === $code ) {
			unset( DeskLineStore::$bodies[ $e ] );
			DeskLineStore::$no_body = array( $e );
			DeskLineStore::$fault   = static function ( $op, $a ) use ( $e ) {
				return 'doc.get' === $op && $e === $a['id'] ? 'body_missing' : null;
			};
		}
		DeskLine::run();
		$this->assertChecked( $i, $code );
		$this->assertNothingWritten( 'invoices' );
		$this->assertDone( $b, 'the line goes on' );
	}

	public static function estimates_in_trouble(): array {
		return array(
			'it is in "Check by hand"' => array( array( 'row' => array( 'fb_state' => 'check', 'fb_checked' => 1, 'fb_note' => 'refused: x' ) ), 'estimate_in_check' ),
			'it has no salesperson'    => array( array( 'body' => array( 'for' => array( 'uid' => 99 ) ) ), 'estimate_in_check' ),
			'its text is lost'         => array( array(), 'estimate_unreadable' ),
		);
	}

	public function test_an_estimate_that_is_gone_counts_and_ends_with_a_person(): void {
		$i = $this->made_from( 'd_' . str_repeat( 'z', 20 ), null, 'DESK-I-0304-SRCK' );
		DeskLine::run();
		$this->assertBack( $i, 'source_not_ready' );
		DeskLine::later();
		DeskLine::later();
		$this->assertChecked( $i, 'source_not_ready' );
		$this->assertNothingWritten( 'invoices' );
	}

	public function test_a_store_that_does_not_answer_about_the_estimate_costs_nothing_three_times(): void {
		list( $e ) = $this->estimate();
		$i         = $this->made_from( $e, null, 'DESK-I-0304-SRCM' );
		DeskLineStore::$fault = static function ( $op, $a ) use ( $e ) {
			return 'doc.get' === $op && $e === $a['id'] ? 'timeout' : null;
		};
		for ( $n = 0; $n < 3; $n++ ) {
			$this->assertSame( 'store_unreachable', DeskLine::later()['why'] );
			$this->assertBack( $i, 'source_not_ready' );
		}
		$b = DeskLine::doc( 'DESK-E-0304-SRCN' );
		DeskLine::later();
		$this->assertDone( $b, 'then it counts, and the run goes on' );
		DeskLine::later();
		DeskLine::later();
		$this->assertChecked( $i, 'source_not_ready' );
		$this->assertNothingWritten( 'invoices' );
	}

	public function test_refused_with_the_link_it_goes_once_more_without(): void {
		list( $e ) = $this->estimate();
		$i         = $this->made_from( $e, null );
		$this->fault( static function ( $m, $p, $q, $d ) {
			return 'POST' === $m && isset( $d['invoice']['estimateid'] );
		}, 'before', DeskLineBooks::refusal( 422, 1012, 'estimateid' ) );
		DeskLine::later();
		$this->assertDone( $i );
		$this->assertCount( 1, DeskLineBooks::$invoices );
		$this->assertCount( 2, DeskLineBooks::created( 'invoices' ) );
		$n = DeskLine::notes( 'not_linked' );
		$this->assertCount( 1, $n );
		$this->assertStringContainsString( '#9000', $n[0]['message'] );
		$this->assertSame( '', $this->rows()[0]['billing_invoice_id'], 'nor is its row told of it' );
	}

	public function test_refused_without_the_link_too_it_is_tried_twice_and_no_more(): void {
		list( $e ) = $this->estimate();
		$i         = $this->made_from( $e, null );
		$this->create_fails( 'invoices', 'before', DeskLineBooks::refusal() );
		DeskLine::later();
		$this->assertChecked( $i, 'refused' );
		$this->assertCount( 2, DeskLineBooks::created( 'invoices' ) );
	}

	public function test_not_plainly_refused_with_the_link_it_never_goes_again(): void {
		list( $e ) = $this->estimate();
		$i         = $this->made_from( $e, null );
		$this->create_fails( 'invoices', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::later();
		$this->assertChecked( $i, 'unknown' );
		$this->assertCount( 1, DeskLineBooks::created( 'invoices' ) );
	}

	public function test_an_estimate_whose_row_comes_later_hears_of_its_invoice_then(): void {
		$GLOBALS['wpdb']->fail = 'INSERT wp_zest_estimates';
		$e = DeskLine::doc( 'DESK-E-0304-SRCP' );
		$i = $this->made_from( $e, null );
		DeskLine::run();
		$this->assertDone( $i );
		$this->assertArrayHasKey( $i, $this->pending( ZEST_Desk_Catchup::LINK_PENDING ) );
		$GLOBALS['wpdb']->fail = '';
		DeskLine::later();
		$this->assertSame( DeskLine::row( $i )['fb_id'], $this->rows()[0]['billing_invoice_id'] );
		$this->assertSame( array(), $this->pending( ZEST_Desk_Catchup::LINK_PENDING ) );
	}

	public function test_an_estimate_that_never_gets_a_row(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-SRCQ', array( 'row' => array( 'fb_state' => 'done', 'fb_id' => '6200' ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::LINK_PENDING ] = array( $i => array( 'est_fb_id' => '6100', 'inv_fb_id' => '6200', 'inv_number' => '9200', 'number' => 'DESK-I-0304-SRCQ', 'tries' => 0, 'at' => DeskLine::$now ) );
		for ( $n = 0; $n < 10; $n++ ) {
			DeskLine::later();
		}
		$this->assertSame( array(), $this->pending( ZEST_Desk_Catchup::LINK_PENDING ) );
		$this->assertCount( 1, DeskLine::notes( 'row_not_linked' ) );
	}

	/* ─────────────────────────── the CRM lead ─────────────────────────── */

	public function test_the_lead_worker_is_told_once_with_the_billing_systems_own_total(): void {
		$d = DeskLine::doc( 'DESK-E-0304-CRMA' );
		DeskLine::run();
		DeskLine::later();
		DeskLine::later();
		$this->assertCount( 1, DeskLineLead::$told );
		$this->assertSame( array( $d, 'DESK-E-0304-CRMA', '5001', '9000', 1, '250.00' ), array_merge( array_slice( DeskLineLead::$told[0], 0, 5 ), array( DeskLineLead::$told[0][6] ) ) );
	}

	public function test_no_row_no_lead_yet(): void {
		$GLOBALS['wpdb']->fail = 'INSERT wp_zest_estimates';
		DeskLine::doc( 'DESK-E-0304-CRMB' );
		DeskLine::run();
		$this->assertSame( array(), DeskLineLead::$told );
		$GLOBALS['wpdb']->fail = '';
		DeskLine::later();
		$this->assertCount( 1, DeskLineLead::$told );
		$this->assertSame( '', DeskLineLead::$told[0][6], 'the desk\'s own total then' );
	}

	public function test_an_invoice_makes_no_lead(): void {
		DeskLine::invoice( 'DESK-I-0304-CRMC' );
		DeskLine::run();
		$this->assertSame( array(), DeskLineLead::$told );
	}

	/* ─────────────────────────── an agreement that is due ─────────────────────────── */

	/** An approved estimate with a payment schedule in its notes. */
	private function approved( string $number, string $notes = "Hello\nPAYMENT SCHEDULE\n1. 50%", array $row = array() ): string {
		return DeskLine::doc( $number, array( 'body' => array( 'notes' => $notes ), 'row' => $row + array( 'approved_at' => '2026-03-04T10:00:00Z', 'fb_accept' => 'waiting' ) ) );
	}

	public function test_an_approved_estimate_with_a_schedule_needs_its_agreement_said_once(): void {
		DeskLinePaper::$schedule = true;
		$this->approved( 'DESK-E-0304-AGRA' );
		DeskLine::run();
		DeskLine::later();
		$n = DeskLine::notes( 'agreement_due' );
		$this->assertCount( 1, $n );
		$this->assertStringContainsString( '#9000', $n[0]['message'] );
	}

	/** @dataProvider no_agreement */
	public function test_no_agreement_is_due( bool $wanted, string $notes, array $row ): void {
		DeskLinePaper::$schedule = $wanted;
		$this->approved( 'DESK-E-0304-AGRB', $notes, $row );
		DeskLine::run();
		DeskLine::later();
		$this->assertCount( 0, DeskLine::notes( 'agreement_due' ) );
	}

	public static function no_agreement(): array {
		return array(
			'the business does not use them' => array( false, 'PAYMENT SCHEDULE', array() ),
			'its notes hold no schedule'     => array( true, 'Hello', array() ),
			'nobody approved it'             => array( true, 'PAYMENT SCHEDULE', array( 'approved_at' => null, 'fb_accept' => '' ) ),
		);
	}

	public function test_approved_after_it_was_sent_its_agreement_is_due_then(): void {
		DeskLinePaper::$schedule = true;
		$d                       = $this->approved( 'DESK-E-0304-AGRC', 'PAYMENT SCHEDULE', array( 'approved_at' => null, 'fb_accept' => '' ) );
		DeskLine::run();
		$this->assertCount( 0, DeskLine::notes( 'agreement_due' ) );
		DeskLineStore::$docs[ $d ] = array_merge( DeskLineStore::$docs[ $d ], array( 'approved_at' => '2026-03-05T10:00:00Z', 'fb_accept' => 'waiting' ) );
		DeskLine::later();
		$this->assertCount( 1, DeskLine::notes( 'agreement_due' ) );
		DeskLine::later();
		$this->assertCount( 1, DeskLine::notes( 'agreement_due' ) );
	}
}
