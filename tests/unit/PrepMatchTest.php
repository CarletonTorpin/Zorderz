<?php
/**
 * A job held against its invoice or estimate (ZPREP_Match): how the two are counted, which of them is the newer record, what
 * code may settle by itself, and what waits for a person. Every name and number here is made up.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepMatchTest extends ZPrepMatch_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->kinds();
		$this->check_on();
	}

	private static function when(): int {
		return (int) strtotime( self::MEASURED );
	}
	private static function side( array $pieces, array $more = array() ): array {
		return ZPREP_Match::lead_side( array_merge( array( self::measured( $pieces ) ), $more ) );
	}
	private static function compare( array $bill, ?array $lead, ?int $rows = null, bool $answered = true ): array {
		return ZPREP_Match::compare( $bill, $lead, $answered, $rows, self::when() + 30 * self::DAY );
	}

	/* ------------------------------------------------------------------ the settings */

	public function test_nothing_is_checked_or_hidden_until_it_is_switched_on(): void {
		$off = ZPREP_Match::clean_settings( null );
		$this->assertSame( array( 'on' => false, 'decide' => 'newer', 'cover' => true, 'hide' => false ), $off );
		$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array( 'hide' => true );
		$this->assertFalse( ZPREP_Match::on() );
		$this->assertFalse( ZPREP_Match::hide_on(), 'nothing is hidden by a check that does not run' );
		$this->assertSame( array( 'on' => true, 'decide' => 'newer', 'cover' => false, 'hide' => true ), ZPREP_Match::clean_settings( array( 'on' => '1', 'decide' => 'anything', 'cover' => '0', 'hide' => 'yes' ) ) );
	}

	/* ------------------------------------------------------------------ counting */

	public function test_a_piece_taken_off_the_order_is_not_cut(): void {
		$this->kinds();
		$l = static function ( string $name, $qty ) { return array( 'name' => $name, 'description' => '', 'qty' => $qty ); };
		$this->assertSame( array( 'side' => 2 ), ZPREP_Match::tally_lines( array( $l( 'Side panel', 3 ), $l( 'Side panel', -1 ) ) )['types'] );
		$this->assertSame( array( 'side' => 2, 'top' => 1 ), ZPREP_Match::tally_lines( array( $l( 'Side panel', -2 ), $l( 'Side panel', 3 ), $l( 'Table top', 1 ), $l( 'Side panel', 1 ) ) )['types'], 'in any order, over two lines, its own kind only' );
		$none = ZPREP_Match::tally_lines( array( $l( 'Side panel', 1 ), $l( 'Side panel', -3 ), $l( 'Total of 4 panels', 0 ) ) );
		$this->assertSame( array( 0, array(), false ), array( $none['total'], $none['types'], $none['bundle'] ), 'never below none, and the words do not bring them back' );
		$this->assertSame( array( 'side' => 3 ), ZPREP_Match::tally_lines( array( $l( 'Side panel', 3 ), $l( 'Side panel', 0 ) ) )['types'] );
	}

	public function test_both_records_are_counted_by_one_rule(): void {
		$bill = ZPREP_Match::tally_lines( self::lines( array( 'Side panel' => 2, 'Table top' => 6 ) ) );
		$this->assertSame( array( 'total' => 8, 'types' => array( 'side' => 2, 'top' => 6 ), 'bundle' => false ), $bill, 'the address and the installation are not pieces' );
		$this->assertSame( $bill, ZPREP_Match::tally_block( self::measured( array( 'Table top' => 6, 'Side panel' => 2 ) ) ) );
		$this->assertSame( '2 × Side panel, 6 × Table top', ZPREP_Kinds::words( $bill ) );
		$this->assertSame( array( array( 'index' => 2, 'kind' => 'side', 'qty' => 2 ) ), ZPREP_Match::cut_pieces_of_lines( self::lines( array( 'Side panel' => 2 ) ) ) );
		$this->assertSame( 3, ZPREP_Match::tally_lines( array( array( 'name' => 'Side panel', 'quantity' => '2.6' ) ) )['total'], 'the count under its other name' );
	}

	public function test_a_size_written_with_the_same_sign_is_not_a_count(): void {
		foreach ( array( '1. Side panel [12" x 24"] × 3', 'Side panel [12" × 24"] × 3', 'Side panel 12" × 24" × 3', 'Side panel × 3 (12" × 24")', 'Side panel 12 x 24 × 3' ) as $line ) {
			$this->assertSame( array( array( 'kind' => 'side', 'qty' => 3 ) ), ZPREP_Match::block_rows( $line ), $line );
		}
		$this->assertSame( array(), ZPREP_Match::block_rows( "Side panel [12 x 24]\nSide panel × 0" ), 'no count, no piece' );
	}

	/** A person who adds a line to the note types an x, not the sign the app writes. */
	public function test_a_count_typed_with_a_plain_x_counts(): void {
		foreach ( array( '3. Side panel [12" x 24"] x 3', 'Side panel [12 x 24] x3', 'Side panel [12" x 24"] X 3, grey, by the door', 'Side panel 12" x 24" x 3', 'side panel x 3', 'Side panel, grey x 3.' ) as $line ) {
			$this->assertSame( array( array( 'kind' => 'side', 'qty' => 3 ) ), ZPREP_Match::block_rows( $line ), $line );
		}
		foreach ( array( 'Side panel [12" x 24"]', 'Side panel 12 x 24', 'Side panel 12" x 24', 'Side panel 12 x 24 x 36', 'Side panel 12" x 24" x 36"', 'Side panel 12" x 24" x 3 in', 'Side panel x 24"', 'Side panel for the 4x4 post', 'Side panel, model X 20',
			'   Note: like the side panel x 3', '   Team: side panel [12 x 24] x 3', '* Side panel x 3', 'Side panel x 0' ) as $line ) {
			$this->assertSame( array(), ZPREP_Match::block_rows( $line ), $line );
		}
		$this->assertSame( array( array( 'kind' => 'side', 'qty' => 2 ) ), ZPREP_Match::block_rows( "1. Side panel - like the old one x 3 [12\" x 24\"] \u{D7} 2" ), 'the app\'s own count is the count' );

		$block = self::measured( array( 'Table top' => 4, 'Side panel' => 2 ) );
		$this->assertSame( array( 'side' => 2, 'top' => 5 ), ZPREP_Match::tally_block( $block . "\n3. Table top [10\" x 20\"] x 1" )['types'], 'so a job with one more is not taken for one that matches its bill' );
	}

	public function test_a_document_that_only_says_how_many_in_all(): void {
		$t = ZPREP_Match::tally_lines( array( array( 'name' => 'Panels, made to fit', 'description' => 'Total of 14 panels', 'qty' => 1 ) ) );
		$this->assertSame( array( 'total' => 14, 'types' => array(), 'bundle' => true ), $t );
		$this->assertTrue( ZPREP_Match::same( $t, ZPREP_Match::tally( array( array( 'kind' => 'side', 'qty' => 14 ) ) ) ), 'it agrees with any fourteen' );
		$this->assertFalse( ZPREP_Match::same( $t, ZPREP_Match::tally( array( array( 'kind' => 'side', 'qty' => 13 ) ) ) ) );
		$this->assertFalse( ZPREP_Match::same( ZPREP_Match::tally( array( array( 'kind' => 'side', 'qty' => 2 ), array( 'kind' => 'top', 'qty' => 6 ) ) ), ZPREP_Match::tally( array( array( 'kind' => 'side', 'qty' => 1 ), array( 'kind' => 'top', 'qty' => 7 ) ) ) ), 'the same total of other kinds is not the same' );
		$this->assertSame( array( 'total' => 0, 'types' => array(), 'bundle' => false ), ZPREP_Match::tally_lines( array() ) );
	}

	public function test_what_prep_read_is_counted_without_ready_made_units_and_the_spare_sheet(): void {
		$this->catalog( array( 'ready' => array( 'panels', 'Ready frame', array( 'is_fabricated' => false ) ) ) );
		$this->assertSame( 3, ZPREP_Match::rows_total( array(
			array( 'kind' => 'side', 'qty' => 2, 'source_line' => 'Side panel [12 x 24]' ),
			array( 'kind' => 'custom', 'qty' => 1 ),
			array( 'kind' => 'custom', 'qty' => 5, 'source_line' => 'Ready frame, small' ),
			array( 'kind' => 'ready', 'qty' => 3 ),
			array( 'kind' => ZPREP_Kinds::SHEET, 'qty' => 1 ),
			array( 'kind' => 'side', 'qty' => 0 ),
			'not a row',
		) ) );
	}

	/* ------------------------------------------------------------------ the notes' side */

	public function test_the_notes_side_of_a_job(): void {
		$s = self::side( array( 'Side panel' => 2, 'Table top' => 6 ) );
		$this->assertSame( array( '1001', true, 8, 0, '' ), array( $s['est'], $s['has_block'], $s['tally']['total'], $s['people'], $s['people_fp'] ) );
		$this->assertSame( array( 'side' => 1, 'top' => 1 ), $s['lines'] );
		$this->assertSame( self::when(), $s['m_at'] );

		$apps = array( '[Zorderz Prep] Auto-promoted to "Ready".', self::saved_change( array( 'Terms changed' ) ), "  \n", 42, array( 'not' => 'a note' ) );
		$this->assertSame( ZPREP_Match::lead_fp( $s ), ZPREP_Match::lead_fp( self::side( array( 'Side panel' => 2, 'Table top' => 6 ), $apps ) ), 'what the apps wrote beside it does not move the record' );

		$with = self::side( array( 'Side panel' => 2 ), array( "Please  call first.\nThen come round the back; the gate is on the left, past the shed with the green door, and mind the dog." ) );
		$this->assertSame( 1, $with['people'] );
		$this->assertStringStartsWith( 'Please call first. Then come', $with['snips'][0] );
		$this->assertSame( ZPREP_Match::SNIP, mb_strlen( $with['snips'][0] ) );

		$none = ZPREP_Match::lead_side( array( 'Call first' ) );
		$this->assertFalse( $none['has_block'] );
		$this->assertSame( 1, $none['people'], 'the only note is a person\'s, not a block' );
	}

	public function test_a_size_or_a_colour_edited_later_moves_the_record_and_a_new_time_on_it_does_not(): void {
		$fp   = static function ( string $words, string $size, array $stamps ): string {
			return ZPREP_Match::lead_fp( ZPREP_Match::lead_side( array( self::block( '1001', array( array( $words, 2, $size ) ), $stamps ) ) ) );
		};
		$base = $fp( 'Side panel, grey', '12x24', array( 'written' => self::MEASURED ) );
		$this->assertSame( $base, $fp( 'Side panel, grey', '12x24', array( 'written' => '2026-11-12T16:00:00Z' ) ) );
		$this->assertNotSame( $base, $fp( 'Side panel, grey', '12x22', array( 'written' => self::MEASURED ) ) );
		$this->assertNotSame( $base, $fp( 'Side panel, sand', '12x24', array( 'written' => self::MEASURED ) ) );
	}

	public function test_the_count_changes_the_estimates_app_noted_are_read(): void {
		$t     = '2026-11-12T10:00:00Z';
		$at    = strtotime( $t );
		$notes = array(
			self::saved_change( array(
				'Line 3 (Side panel): quantity 5 to 6',
				"\u{2022} Table top: quantity 4 \u{2192} 2",
				'On invoice #5001: Shelf: quantity changed from 1 to 3',
				'- Added: Base panel (quantity 2)',
				'* Removed: Side panel, north (quantity 1)',
				'Line 7: quantity 1 to 2',
				'Line 4 removed: something',
				'Line 5 added: something else',
				'Terms: 1 to 2',
				'Side panel: quantity changed from 5 to 5',
				'Delivery: quantity changed from 1 to 2',
			), array( 'saved' => $t ) ),
			self::saved_change( array( 'Side panel: quantity changed from 1 to 2' ), array( 'written' => $t ), 'CHANGED IN BILLING' ),
			self::saved_change( array( 'Side panel: quantity changed from 1 to 8' ) ), // no time: it cannot say which record is newer
			'Side panel: quantity changed from 1 to 8',                                  // a person's note is never read
		);
		$vague = array( 'at' => $at, 'kind' => '', 'delta' => 0 );
		$this->assertSame(
			array(
				array( 'at' => $at, 'kind' => 'side', 'delta' => 1 ), array( 'at' => $at, 'kind' => 'top', 'delta' => -2 ), array( 'at' => $at, 'kind' => 'shelf', 'delta' => 2 ),
				array( 'at' => $at, 'kind' => 'base', 'delta' => 2 ), array( 'at' => $at, 'kind' => 'side', 'delta' => -1 ), $vague, $vague, $vague,
				array( 'at' => $at, 'kind' => 'side', 'delta' => 1 ),
			),
			ZPREP_Match::change_events( $notes )
		);
	}

	/* ------------------------------------------------------------------ the bill's side */

	public function test_the_newest_invoice_of_the_estimate_is_the_bill(): void {
		$ix = ZPREP_Match::index_lists(
			array( self::est_row( '1001', '77', array( 'Side panel' => 2 ) ) ),
			array(
				self::inv_row( '5002', '77', array( 'Side panel' => 3 ), array( 'updated' => '2026-11-20 10:00:00' ) ),
				self::inv_row( '5001', '77', array( 'Side panel' => 8 ), array( 'updated' => '2026-11-12 10:00:00' ) ),
				self::inv_row( '1001', '0', array( 'Shelf' => 5 ), array( 'customer_name' => 'Sample Works' ) ),
			)
		);
		$d = ZPREP_Match::doc_side( array( 'estimate_number' => '1001' ), $ix );
		$this->assertSame( array( '1001', '5002', 3, true, false ), array( $d['est_number'], $d['inv_number'], $d['inv']['total'], $d['read'], $d['inv_unread'] ) );
		$this->assertSame( 'invoice #5002', ZPREP_Match::paper( $d ) );
		// A card an invoice brought into the queue is traced to its estimate, and that estimate's newest invoice.
		$d = ZPREP_Match::doc_side( array( 'estimate_number' => '5001', 'billing_source' => 'invoice', 'billing_estimateid' => '77' ), $ix );
		$this->assertSame( array( '1001', '5002' ), array( $d['est_number'], $d['inv_number'] ) );
	}

	public function test_an_invoices_number_on_a_card_counts_only_for_the_same_customer(): void {
		$ix = ZPREP_Match::index_lists( array(), array( self::inv_row( '1042', '', array( 'Side panel' => 2 ), array( 'customer_name' => 'Alex Example' ) ) ) );
		$this->assertTrue( ZPREP_Match::doc_side( array( 'estimate_number' => '1042', 'customer' => 'Alex Example' ), $ix )['read'] );
		$this->assertFalse( ZPREP_Match::doc_side( array( 'estimate_number' => '1042', 'customer' => 'Jordan Sample' ), $ix )['read'], 'estimates and invoices are numbered apart' );
	}

	public function test_a_card_whose_number_billing_does_not_know_is_found_by_its_measurements(): void {
		$ix = ZPREP_Match::index_lists( array( self::est_row( '1001', '77', array( 'Side panel' => 2 ) ) ), array() );
		$this->assertTrue( ZPREP_Match::doc_for( array( 'estimate_number' => '' ), self::side( array( 'Side panel' => 2 ) ), $ix )['read'] );
		$this->assertFalse( ZPREP_Match::doc_for( array( 'estimate_number' => '' ), null, $ix )['read'] );
	}

	public function test_a_list_row_with_no_counts_is_not_read_and_an_invoice_not_seen_is_not_no_invoice(): void {
		$old = self::est_row( '1001', '77', array( 'Side panel' => 2 ) );
		unset( $old['pieces'] );
		$this->assertFalse( ZPREP_Match::doc_side( array( 'estimate_number' => '1001' ), ZPREP_Match::index_lists( array( $old ), array() ) )['read'] );
		$sent = self::est_row( '1001', '77', array( 'Side panel' => 2 ), array( 'invoice_statuses' => array( 'sent' ) ) );
		$d    = ZPREP_Match::doc_side( array( 'estimate_number' => '1001' ), ZPREP_Match::index_lists( array( $sent ), array() ) );
		$this->assertTrue( $d['inv_unread'] );
		$c = self::compare( $d, self::side( array( 'Side panel' => 2 ) ) );
		$this->assertSame( array( ZPREP_Match::CANT, array( 'inv_unread' ) ), array( $c['answer'], $c['codes'] ), 'never matched on the estimate alone' );
	}

	/* ------------------------------------------------------------------ the answer */

	public function test_two_records_that_agree_match(): void {
		$both = array( 'Side panel' => 2, 'Table top' => 6 );
		$c    = self::compare( self::bill( $both ), self::side( $both ) );
		$this->assertSame( array( ZPREP_Match::MATCHED, array(), array(), array(), 'estimate #1001', 8 ), array( $c['answer'], $c['codes'], $c['diffs'], $c['follows'], $c['paper'], $c['billed'] ) );
		$this->assertSame( 'invoice #5001', self::compare( self::bill( $both, $both ), self::side( $both ) )['paper'] );
		$this->assertSame( ZPREP_Match::MATCHED, self::compare( self::bill( $both ), self::side( $both ), 8 )['answer'], 'and Prep read as many' );
		$c = self::compare( self::bill( $both ), self::side( $both ), 7 );
		$this->assertSame( array( 'rows' ), $c['codes'] );
		$this->assertSame( array( 'Prep read 7 pieces from the notes. The job should come to 8 pieces.' ), $c['diffs'] );
	}

	public function test_what_cannot_be_checked_is_never_matched(): void {
		$s    = self::side( array( 'Side panel' => 2 ) );
		$bill = self::bill( array( 'Side panel' => 2 ) );
		$none = ZPREP_Match::doc_side( array( 'estimate_number' => '1001' ), ZPREP_Match::index_lists( array(), array() ) );
		foreach ( array(
			array( array( 'bill_down' ), self::compare( $bill, $s, null, false ) ),
			array( array( 'bill_none' ), self::compare( $none, $s ) ),
			array( array( 'bill_no_pieces' ), self::compare( self::bill( array() ), $s ) ),
			array( array( 'lead_none' ), self::compare( $bill, null ) ),
			array( array( 'lead_no_block' ), self::compare( $bill, ZPREP_Match::lead_side( array( 'Call first' ) ) ) ),
			array( array( 'bill_down', 'lead_none' ), self::compare( $bill, null, null, false ) ),
		) as $case ) {
			$this->assertSame( ZPREP_Match::CANT, $case[1]['answer'] );
			$this->assertSame( $case[0], $case[1]['codes'] );
			$this->assertCount( count( $case[0] ), $case[1]['diffs'] );
		}
		$this->assertSame( array( 'no_pieces' ), self::compare( $bill, ZPREP_Match::lead_side( array( self::block( '1001', array( array( 'Something', 2 ) ) ) ) ) )['codes'] );
	}

	public function test_a_persons_note_always_waits_and_nothing_is_added_to_such_a_job(): void {
		$this->spare_sheet();
		$note = 'She wants one more on the north side.';
		$c    = self::compare( self::bill( array( 'Side panel' => 2 ) ), self::side( array( 'Side panel' => 2 ), array( $note ) ) );
		$this->assertSame( array( 'note' ), $c['codes'] );
		$c = self::compare( self::bill( array( 'Side panel' => 2, 'Base panel' => 4 ) ), self::side( array( 'Side panel' => 2 ), array( $note ) ) );
		$this->assertSame( array( 'count', 'note' ), $c['codes'] );
		$this->assertSame( array( array(), 0, array() ), array( $c['add'], $c['sheet'], $c['follows'] ) );
		$this->assertStringNotContainsString( 'dded', implode( ' ', $c['diffs'] ), 'and nothing is said to have been' );
	}

	public function test_the_fingerprint_is_of_the_record_and_a_release_is_of_its_differences_too(): void {
		$both = array( 'Side panel' => 2, 'Table top' => 6 );
		$base = self::compare( self::bill( $both ), self::side( $both ) );
		$this->assertNotSame( $base['fp'], self::compare( self::bill( array( 'Side panel' => 3, 'Table top' => 6 ) ), self::side( $both ) )['fp'] );
		$this->assertNotSame( $base['fp'], self::compare( self::bill( $both, $both ), self::side( $both ) )['fp'], 'an invoice made since' );
		$this->assertNotSame( $base['fp'], self::compare( self::bill( $both ), self::side( $both, array( 'Call first' ) ) )['fp'] );
		$seven = self::compare( self::bill( $both ), self::side( $both ), 7 );
		$this->assertSame( $base['fp'], $seven['fp'] );
		$this->assertNotSame( $seven['release_fp'], self::compare( self::bill( $both ), self::side( $both ), 5 )['release_fp'] );
	}

	public function test_an_estimate_that_differs_from_its_invoice(): void {
		$new = array( 'Side panel' => 3 );
		$c   = self::compare( self::bill( array( 'Side panel' => 2 ), $new ), self::side( $new ) );
		$this->assertSame( ZPREP_Match::MATCHED, $c['answer'] );
		$this->assertSame( array( 'Estimate #1001 says 2 × Side panel. Invoice #5001 says 3 × Side panel. The invoice is the newer of the two, so it is the one used.' ), $c['follows'] );
		foreach ( array( '2026-11-24 10:00:00', '2026-11-10 23:00:00', '' ) as $estimate_updated ) {
			$c = self::compare( self::bill( array( 'Side panel' => 2 ), $new, array(), array( 'est_updated' => $estimate_updated ) ), self::side( $new ) );
			$this->assertSame( array( 'est_inv' ), $c['codes'], 'changed after its invoice, or a time that cannot be read: a person looks' );
		}
	}

	/* ------------------------------------------------------------------ which record is newer */

	private static function newer( array $seen, array $dates = array(), array $notes = array(), array $billed = array( 'Side panel' => 3, 'Table top' => 6 ), ?array $est = null ): array {
		$defaults = array( 'inv_created' => '2026-11-10', 'inv_updated' => '2026-11-10 17:00:00' );
		return ZPREP_Match::newer( self::bill( $est ?? array( 'Side panel' => 1 ), $billed, $seen, array_merge( $defaults, $dates ) ), self::side( array( 'Side panel' => 2, 'Table top' => 6 ), $notes ), self::when() + 30 * self::DAY );
	}

	public function test_the_measurements_are_newer_only_when_that_is_sure(): void {
		$n = self::newer( array( 'since' => self::when() - self::DAY ) );
		$this->assertSame( array( 'notes', false ), array( $n['who'], $n['hold'] ), 'Prep had seen the bill as it is before they were written' );
		$this->assertStringContainsString( 'The measurements are the newer record', $n['said'] );
		$this->assertSame( 'notes', self::newer( array(), array( 'inv_updated' => '2026-11-10 03:00:00' ) )['who'], 'billing\'s own "updated" is well before them' );
		$n = self::newer( array(), array( 'inv_updated' => '2026-11-10 05:00:00' ) );
		$this->assertSame( 'bill', $n['who'], 'within hours of them it is not trusted that closely' );
		$this->assertStringContainsString( 'could not be told', $n['said'] );
	}

	public function test_the_bill_is_newer(): void {
		$n = self::newer( array( 'since' => self::when() + 2 * self::DAY, 'prev' => self::when() + self::DAY ) );
		$this->assertStringContainsString( 'its count changed after the measurements were written', $n['said'] );
		$n = self::newer( array(), array( 'inv_created' => '2026-11-14' ) );
		$this->assertStringContainsString( 'it was made after the measurements were written', $n['said'] );
		$n = self::newer( array(), array( 'inv_created' => '2026-11-14', 'est_created' => '2026-11-01' ), array(), array( 'Side panel' => 3 ), array( 'Side panel' => 3 ) );
		$this->assertStringContainsString( 'could not be told', $n['said'], 'the estimate that first carried the count was made before' );
		$note = self::saved_change( array( 'Side panel: quantity changed from 2 to 3' ), array( 'saved' => '2026-11-12T10:00:00Z' ) );
		$n    = self::newer( array(), array(), array( $note ) );
		$this->assertStringContainsString( 'the Estimates app noted a change to it', $n['said'] );
		$this->assertSame( 'The Estimates app\'s change notes on the lead say the same.', $n['cross'] );
		$n = self::newer( array(), array(), array( $note, self::saved_change( array( 'Removed: Table top (quantity 6)' ), array( 'saved' => '2026-11-12T10:00:00Z' ) ) ) );
		$this->assertStringContainsString( 'do not add up', $n['cross'] );
		$n = self::newer( array(), array(), array( self::saved_change( array( 'Line 3: quantity 2 to 3' ), array( 'saved' => '2026-11-12T10:00:00Z' ) ) ) );
		$this->assertSame( array( 'bill', '' ), array( $n['who'], $n['cross'] ), 'a change that cannot be added up still says the bill moved' );
	}

	public function test_two_sure_signs_that_contradict_each_other_are_not_a_sure_sign(): void {
		$note = self::saved_change( array( 'Side panel: quantity changed from 2 to 3' ), array( 'saved' => '2026-11-12T10:00:00Z' ) );
		$n    = self::newer( array( 'since' => self::when() - self::DAY ), array(), array( $note ) );
		$this->assertSame( 'bill', $n['who'] );
		$this->assertStringContainsString( 'could not be told', $n['said'] );
	}

	public function test_measurements_that_do_not_say_when_or_say_a_time_to_come_are_never_the_newer(): void {
		$bill = self::bill( null, array( 'Side panel' => 3 ), array( 'since' => 1 ) );
		foreach ( array( array(), array( 'written' => '2031-01-01T00:00:00Z' ) ) as $stamps ) {
			$this->assertSame( 'bill', ZPREP_Match::newer( $bill, ZPREP_Match::lead_side( array( self::measured( array( 'Side panel' => 2 ), '1001', $stamps ) ) ), self::when() )['who'] );
		}
	}

	public function test_newer_measurements_of_other_kinds_are_held_for_a_person(): void {
		$seen = array( 'since' => self::when() - self::DAY );
		$this->assertTrue( self::newer( $seen, array(), array(), array( 'Side panel' => 2, 'Table top' => 6, 'Base panel' => 1 ) )['hold'] );
		$c = self::compare( self::bill( null, array( 'Side panel' => 2, 'Something [1 x 2]' => 2 ), $seen ), ZPREP_Match::lead_side( array( self::block( '1001', array( array( 'Side panel', 2, '12x24' ), array( 'Another thing', 1, '10x10' ) ), array( 'written' => self::MEASURED ) ) ) ) );
		$this->assertSame( array( 'count' ), $c['codes'], '"other" is not one kind of piece' );
		$this->assertStringContainsString( 'a person checks which is right', $c['diffs'][0] );
	}

	/* ------------------------------------------------------------------ what code settles */

	public function test_a_count_that_differs_follows_the_newer_record(): void {
		$bill = static function ( array $seen ): array { return self::bill( null, array( 'Side panel' => 3, 'Table top' => 6 ), $seen, array( 'inv_created' => '2026-11-10', 'inv_updated' => '2026-11-10 17:00:00' ) ); };
		$side = self::side( array( 'Side panel' => 2, 'Table top' => 6 ) );

		$c = self::compare( $bill( array( 'since' => self::when() - self::DAY ) ), $side );
		$this->assertSame( array( ZPREP_Match::MATCHED, 'notes', array(), 8, 8 ), array( $c['answer'], $c['took'], $c['plan'], $c['want'], $c['base'] ) );
		$this->assertStringContainsString( 'Invoice #5001 says 3 × Side panel, 6 × Table top. The measurements say 2 × Side panel, 6 × Table top.', $c['follows'][0] );
		$this->assertStringContainsString( 'Prep cuts the measurements. The bill is not what is being cut', $c['follows'][0] );
		$this->assertSame( array( 'rows' ), self::compare( $bill( array( 'since' => self::when() - self::DAY ) ), $side, 9 )['codes'], 'what Prep read is then held to the measurements' );

		$c = self::compare( $bill( array( 'since' => self::when() + self::DAY ) ), $side );
		$this->assertSame( array( ZPREP_Match::MATCHED, 'bill', array( 'side' => 3 ), 9, 9 ), array( $c['answer'], $c['took'], $c['plan'], $c['want'], $c['base'] ) );
		$this->assertStringContainsString( 'Prep cuts the billed count at that size', $c['follows'][0] );
		$this->assertStringContainsString( 'could not be told', $c['follows'][0] );
	}

	public function test_what_decides_can_be_the_bill_or_nothing(): void {
		$bill = self::bill( null, array( 'Side panel' => 3 ), array( 'since' => self::when() - self::DAY ) );
		$side = self::side( array( 'Side panel' => 2 ) );
		$this->check_on( array( 'decide' => 'billing' ) );
		$c = self::compare( $bill, $side );
		$this->assertSame( array( 'bill', array( 'side' => 3 ) ), array( $c['took'], $c['plan'] ), 'whichever is newer' );
		$this->check_on( array( 'decide' => 'office' ) );
		$c = self::compare( $bill, $side );
		$this->assertSame( array( ZPREP_Match::DIFFERS, array( 'count' ), array() ), array( $c['answer'], $c['codes'], $c['plan'] ) );
		$this->assertSame( array( 'est_inv' ), self::compare( self::bill( array( 'Side panel' => 1 ), array( 'Side panel' => 2 ) ), $side )['codes'], 'and an estimate that differs from its invoice waits too' );
	}

	public function test_code_changes_a_count_only_where_there_is_one_size_it_can_be(): void {
		$side  = static function ( array $rows ): array { return ZPREP_Match::lead_side( array( self::block( '1001', $rows ) ) ); };
		$tally = static function ( array $p ): array { return ZPREP_Match::tally_lines( self::lines( $p ) ); };
		$one   = $side( array( array( 'Side panel', 2, '12x24' ), array( 'Table top', 6, '20x15' ) ) );
		$this->assertSame( array( 'side' => 3 ), ZPREP_Match::follow_plan( $tally( array( 'Side panel' => 3, 'Table top' => 6 ) ), $one ) );
		$this->assertSame( array( 'side' => 1 ), ZPREP_Match::follow_plan( $tally( array( 'Side panel' => 1, 'Table top' => 6 ) ), $one ) );
		$this->assertNull( ZPREP_Match::follow_plan( $tally( array( 'Side panel' => 3, 'Table top' => 5 ) ), $one ), 'one up and one down is likelier a line typed as the wrong kind' );
		$this->assertNull( ZPREP_Match::follow_plan( $tally( array( 'Side panel' => 2 ) ), $one ), 'a kind that is not billed at all' );
		$two = $side( array( array( 'Side panel', 1, '12x24' ), array( 'Side panel', 1, '10x10' ) ) );
		$this->assertNull( ZPREP_Match::follow_plan( $tally( array( 'Side panel' => 3 ) ), $two ), 'two sizes: which one is the extra?' );
		$other = $side( array( array( 'Something', 1, '12x24' ) ) );
		$this->assertNull( ZPREP_Match::follow_plan( $tally( array( 'Something [12 x 24]' => 2 ) ), $other ), '"other" is not one kind of piece' );
	}

	/** settle(), said as [ plan, add, sheet, over, bare ]. */
	private static function settled( array $billed, array $measured, array $lines = array(), bool $newer = false, bool $bundle = false ): array {
		$rows  = static function ( array $kinds ): array { $out = array(); foreach ( $kinds as $k => $n ) { $out[] = array( 'kind' => $k, 'qty' => $n ); } return $out; };
		$lead  = array( 'tally' => ZPREP_Match::tally( $rows( $measured ) ), 'lines' => $lines + array_fill_keys( array_keys( $measured ), 1 ) );
		return array_values( ZPREP_Match::settle( ZPREP_Match::tally( $rows( $billed ), $bundle ), $lead, $newer ) );
	}

	public function test_a_piece_billed_with_no_size(): void {
		$this->spare_sheet();
		$this->assertSame( array( array( 'side' => 3 ), array(), 0, false, 0 ), self::settled( array( 'side' => 3, 'top' => 6 ), array( 'side' => 2, 'top' => 6 ) ), 'its own size, given on one line' );
		$this->assertSame( array( array(), array( 'base' => 4 ), 0, false, 0 ), self::settled( array( 'side' => 2, 'base' => 4 ), array( 'side' => 2 ) ), 'the standard size of its kind' );
		$this->assertSame( array( array(), array(), 2, false, 0 ), self::settled( array( 'side' => 2, 'shelf' => 2 ), array( 'side' => 2 ) ), 'a kind that has to be measured: the spare sheet' );
		$this->assertSame( array( array(), array(), 1, false, 0 ), self::settled( array( 'side' => 3 ), array( 'side' => 2 ), array( 'side' => 2 ) ), 'a kind measured in two sizes' );
		$this->assertSame( array( array(), array(), 1, false, 0 ), self::settled( array( 'other' => 3 ), array( 'other' => 2 ) ), 'one more "other"' );
		$this->assertSame( array( array( 'side' => 3 ), array( 'base' => 6 ), 2, false, 0 ), self::settled( array( 'side' => 3, 'base' => 6, 'shelf' => 2 ), array( 'side' => 2 ) ), 'all three on one job' );
		$this->assertSame( array( array(), array(), 3, false, 0 ), self::settled( array( 'other' => 11 ), array( 'side' => 2, 'top' => 6 ), array(), false, true ), 'a bill that only says eleven in all' );
	}

	public function test_no_piece_is_taken_out_by_code_on_a_doubtful_job(): void {
		$this->spare_sheet();
		$this->assertSame( array( array( 'side' => 1 ), array(), 0, false, 0 ), self::settled( array( 'side' => 1, 'top' => 6 ), array( 'side' => 3, 'top' => 6 ) ), 'fewer, in one size: brought down' );
		$this->assertTrue( self::settled( array( 'side' => 1 ), array( 'side' => 3 ), array( 'side' => 2 ) )[3], 'fewer, in two sizes: a person looks' );
		$this->assertTrue( self::settled( array( 'side' => 3 ), array( 'side' => 3, 'top' => 1 ) )[3], 'measured and not billed: a person looks' );
		$this->assertSame( array( array(), array(), 1, true, 0 ), self::settled( array( 'side' => 3, 'top' => 5 ), array( 'side' => 2, 'top' => 6 ) ), 'one up and one down: no row is changed, and the one that may be missing is covered' );
		$this->assertSame( array( array(), array( 'base' => 1 ), 0, true, 0 ), self::settled( array( 'side' => 1, 'base' => 1 ), array( 'side' => 2 ) ), 'nothing is brought down where something else is added' );
	}

	public function test_newer_measurements_keep_their_own_counts(): void {
		$this->spare_sheet();
		$this->assertSame( array( array(), array( 'base' => 4 ), 0, false, 0 ), self::settled( array( 'side' => 5, 'base' => 4 ), array( 'side' => 2 ), array(), true ) );
		$this->assertSame( array( array(), array(), 1, false, 0 ), self::settled( array( 'side' => 2, 'other' => 2 ), array( 'side' => 3, 'other' => 1 ), array(), true ) );
	}

	public function test_with_no_spare_sheet_set_up_such_a_job_waits(): void {
		$this->assertSame( array( array(), array( 'base' => 4 ), 0, true, 2 ), self::settled( array( 'side' => 2, 'base' => 4, 'shelf' => 2 ), array( 'side' => 2 ) ), 'what has a standard size is still covered' );
		$c = self::compare( self::bill( null, array( 'Side panel' => 2, 'Shelf' => 2 ) ), self::side( array( 'Side panel' => 2 ) ) );
		$this->assertSame( array( 'count' ), $c['codes'] );
		$this->assertStringContainsString( '2 more pieces are billed than the measurements give a size for.', $c['diffs'][0] );
	}

	public function test_a_job_brought_whole_by_code_says_what_was_done(): void {
		$this->spare_sheet();
		$bill = self::bill( null, array( 'Side panel' => 2, 'Table top' => 6, 'Base panel' => 4, 'Shelf' => 2 ) );
		$side = self::side( array( 'Side panel' => 2, 'Table top' => 6 ) );
		$c    = self::compare( $bill, $side );
		$this->assertSame( array( ZPREP_Match::MATCHED, 'bill', array( 'base' => 4 ), 2, 12, 8 ), array( $c['answer'], $c['took'], $c['add'], $c['sheet'], $c['want'], $c['base'] ) );
		$this->assertStringContainsString( 'Billed and not in the measurements: 4 × Base panel. Added at the standard size, to be trimmed on site.', $c['follows'][0] );
		$this->assertStringContainsString( 'One sheet goes with the job for them, just in case: Spare sheet, 40" × 24".', $c['follows'][0] );
		$this->assertSame( array(), self::compare( $bill, $side, 12 )['codes'], 'the spare sheet is not one of the pieces' );
		$this->assertSame( array( 'rows' ), self::compare( $bill, $side, 14 )['codes'] );

		$this->check_on( array( 'cover' => false ) );
		$c = self::compare( $bill, $side );
		$this->assertSame( array( array( 'count' ), array(), 0 ), array( $c['codes'], $c['add'], $c['sheet'] ), 'switched off, such a job waits' );
	}

	public function test_newer_measurements_that_leave_something_out_are_cut_and_the_rest_is_covered(): void {
		$this->spare_sheet();
		$bill = self::bill( null, array( 'Side panel' => 5, 'Base panel' => 4 ), array( 'since' => self::when() - self::DAY ) );
		$c    = self::compare( $bill, self::side( array( 'Side panel' => 2 ) ) );
		$this->assertSame( array( ZPREP_Match::MATCHED, 'notes', array( 'base' => 4 ), array(), 6 ), array( $c['answer'], $c['took'], $c['add'], $c['plan'], $c['want'] ) );
		$this->assertStringContainsString( 'Prep cuts the measurements.', $c['follows'][0] );
	}

	/* ------------------------------------------------------------------ the rows */

	private static function read_row( string $words, int $qty, array $over = array() ): array {
		return array_merge( array( 'kind' => 'custom', 'qty' => $qty, 'width_in' => 12, 'height_in' => 24, 'shape' => 'rectangle', 'color' => 'sand', 'source_line' => $words, 'notes' => '' ), $over );
	}

	public function test_a_row_is_brought_to_the_billed_count_only_when_it_is_surely_that_row(): void {
		$rows = array( self::read_row( 'Side panel [12 x 24]', 2 ), self::read_row( 'Table top [12 x 24]', 6 ) );
		list( $new, $n ) = ZPREP_Match::follow_rows( $rows, array( 'side' => 3 ), 'invoice #5001', array( 'side' => 2, 'top' => 6 ) );
		$this->assertSame( array( 1, 3, 6 ), array( $n, $new[0]['qty'], $new[1]['qty'] ) );
		$this->assertSame( 'Quantity 2 to 3, as billed on invoice #5001.', $new[0]['adjustment'] );

		$this->assertSame( array( $rows, 0 ), ZPREP_Match::follow_rows( $rows, array( 'shelf' => 3 ), 'x', array( 'shelf' => 1 ) ), 'no row is of that kind' );
		$twice = array( self::read_row( 'Side panel [12 x 24]', 1 ), self::read_row( 'Side panel [12 x 24]', 1 ) );
		$this->assertSame( array( $twice, 0 ), ZPREP_Match::follow_rows( $twice, array( 'side' => 3 ), 'x', array( 'side' => 2 ) ), 'two are' );
		$moved = array( self::read_row( 'Side panel [12 x 24]', 4 ) );
		$this->assertSame( array( $moved, 0 ), ZPREP_Match::follow_rows( $moved, array( 'side' => 3 ), 'x', array( 'side' => 2 ) ), 'a later note moved it already' );
	}

	public function test_the_kind_of_a_row_is_its_lines_then_its_own(): void {
		$this->assertSame( 'side', ZPREP_Match::row_kind( array( 'kind' => 'top', 'source_line' => 'Side panel, north' ) ) );
		$this->assertSame( 'top', ZPREP_Match::row_kind( array( 'kind' => 'top', 'notes' => 'near the side panel' ) ) );
		$this->assertSame( 'side', ZPREP_Match::row_kind( array( 'kind' => 'side_panel' ) ) );
		$this->assertSame( '', ZPREP_Match::row_kind( array( 'kind' => 'custom' ) ) );
	}

	public function test_the_rows_code_adds(): void {
		$this->spare_sheet();
		$rows = ZPREP_Match::cover_rows( array( 'base' => 4 ), 2, 'sand', true, 'invoice #5001' );
		$this->assertSame( array( 'base', 4, 20.0, 10.0, 'sand', 'standard' ), array( $rows[0]['kind'], $rows[0]['qty'], $rows[0]['width_in'], $rows[0]['height_in'], $rows[0]['color'], $rows[0]['size_source'] ) );
		$this->assertSame( 'On the invoice, not in the measurements: standard size, trimmed on site.', $rows[0]['notes'] );
		$this->assertSame( array( ZPREP_Kinds::SHEET, 1, 40.0, 24.0 ), array( $rows[1]['kind'], $rows[1]['qty'], $rows[1]['width_in'], $rows[1]['height_in'] ) );
		$this->assertStringStartsWith( 'Just in case: 2 more pieces are on the invoice', $rows[1]['notes'] );
		$this->assertStringStartsWith( 'Just in case: 1 more piece is on the estimate', ZPREP_Match::cover_rows( array(), 1, 'sand', false, 'estimate #1001' )[0]['notes'] );
		$this->assertSame( 4, ZPREP_Match::rows_total( $rows ), 'the sheet is not one of the job\'s pieces' );
		$plan = ( new ZPREP_Engine() )->compute_plan( $rows );
		$this->assertSame( array(), $plan['dropped'] );
		$this->assertSame( array( 'Base panel', 'Spare sheet' ), array_column( $plan['deliverables'], 'label' ) );

		$this->assertSame( 'sand', ZPREP_Match::main_color( array( array( 'color' => 'Sand', 'qty' => 3 ), array( 'color' => 'grey', 'qty' => 2 ) ) ) );
		$this->assertSame( 'grey', ZPREP_Match::main_color( array() ) );
	}

	public function test_a_card_shows_what_the_job_will_be(): void {
		$this->spare_sheet();
		$side = self::side( array( 'Side panel' => 2 ) );
		$c    = self::compare( self::bill( null, array( 'Side panel' => 3, 'Shelf' => 1 ) ), $side );
		$this->assertSame( array( 'side' => 3 ), $c['plan'] );
		$this->assertSame( 4, ZPREP_Match::follow_card( array( 'cut_count' => 2 ), $c, $side )['cut_count'], 'three, and the sheet' );
		$old = array( 'cut_count' => 2, 'plan_preview' => array( 'pieces' => 2, 'area' => array() ) );
		$this->assertArrayNotHasKey( 'plan_preview', ZPREP_Match::follow_card( $old, $c, $side ), 'a plan of the old count gives way' );
		$own = array( 'cut_count' => 2, 'plan_preview' => array( 'pieces' => 7, 'area' => array() ) );
		$this->assertSame( $own, ZPREP_Match::follow_card( $own, $c, $side ), 'any other is somebody\'s later work' );
		$now = array( 'cut_count' => 2, 'plan_preview' => array( 'pieces' => 4, 'area' => array() ) );
		$this->assertSame( array( 'cut_count' => 4, 'plan_preview' => $now['plan_preview'] ), ZPREP_Match::follow_card( $now, $c, $side ) );
		$same = self::compare( self::bill( array( 'Side panel' => 2 ) ), $side );
		$this->assertSame( array( 'cut_count' => 9 ), ZPREP_Match::follow_card( array( 'cut_count' => 9 ), $same, $side ) );
	}

	/* ------------------------------------------------------------------ keys and queues */

	public function test_what_a_job_is_kept_under(): void {
		$this->assertSame( 'est:1001', ZPREP_Match::job_key( '1001', 7 ) );
		$this->assertSame( 'lead:7', ZPREP_Match::job_key( '', 7, '5001' ) );
		$this->assertSame( 'card:5001', ZPREP_Match::job_key( '', 0, '5001' ) );
		$this->assertSame( '', ZPREP_Match::job_key( '', 0 ) );
		$this->assertSame( 'est:1001 DROP', ZPREP_Match::job_key( "1001'; DROP" ) );
		$this->assertSame( '', ZPREP_Match::job_key( str_repeat( '9', 41 ) ), 'too long to be a number' );
	}

	public function test_two_cards_under_one_number_that_do_not_agree_are_neither_right(): void {
		$ix   = ZPREP_Match::index_lists( array( self::est_row( '1001', '77', array( 'Side panel' => 2 ) ) ), array() );
		$a    = self::card( '1001', 1, array( self::measured( array( 'Side panel' => 2 ) ) ) );
		$b    = self::card( '1001', 2, array( self::measured( array( 'Side panel' => 3 ) ) ) );
		$both = ZPREP_Match::check_cards( array( $a, $b ), $ix, true, array(), array(), self::when() );
		foreach ( $both as $c ) {
			$this->assertSame( array( array( 'dup' ), false, true, false ), array( $c['codes'], $c['ok'], $c['kept'], ZPREP_Match::can_release( $c ) ) );
		}
		$twice = ZPREP_Match::check_cards( array( $a, array( 'lead_id' => 2 ) + $a ), $ix, true, array(), array(), self::when() );
		$this->assertSame( array( true, true, false, true ), array( $twice[0]['ok'], $twice[1]['ok'], $twice[0]['kept'], $twice[1]['kept'] ), 'the same record twice is one, kept once' );
	}

	public function test_a_card_with_nothing_to_know_it_by_and_a_possible_job(): void {
		$ix = ZPREP_Match::index_lists( array(), array() );
		$c  = ZPREP_Match::check_cards( array( array( 'lead_id' => 0, 'estimate_number' => '' ), array( 'estimate_number' => '5001', 'billing_possible' => true ) ), $ix, true, array(), array(), self::when() );
		$this->assertSame( array( 0 ), array_keys( $c ), 'a possible job is shown as before, and is not checked' );
		$this->assertSame( array( array( 'no_key' ), false ), array( $c[0]['codes'], ZPREP_Match::can_release( $c[0] ) ) );
	}

	/* ------------------------------------------------------------------ what other apps may ask */

	public function test_other_apps_are_answered_only_while_the_check_is_on(): void {
		$block = self::block( '1001', array( array( 'Side panel', 2, '12x24' ) ), array( 'added' => self::MEASURED ) );
		$saved = self::saved_change( array( 'Side panel: quantity changed from 1 to 2' ), array( 'saved' => self::MEASURED ) );
		$ask   = static function () use ( $block, $saved ): array {
			return array(
				'kind'   => ZPREP_Match::read_piece_kind( null, 'Side panel — grey' ),
				'none'   => ZPREP_Match::read_piece_kind( null, 'Delivery' ),
				'block'  => ZPREP_Match::read_measurement_block( null, array( 'Call first', $block, $saved ) ),
				'empty'  => ZPREP_Match::read_measurement_block( null, array( 'Call first' ) ),
				'tally'  => ZPREP_Match::read_block_tally( null, $block ),
				'lines'  => ZPREP_Match::read_lines_tally( null, self::lines( array( 'Side panel' => 2 ) ) ),
				'reader' => ZPREP_Match::read_reader_adjustments( null, array( $block, $saved, ' Call first ' ) ),
				'paper'  => ZPREP_Match::read_paper( null, '1001' ),
			);
		};
		$tally = array( 'total' => 2, 'types' => array( 'side' => 2 ), 'bundle' => false );
		$zero  = array( 'total' => 0, 'types' => array(), 'bundle' => false );
		$this->assertSame(
			array(
				'kind'   => 'side',
				'none'   => '',
				'block'  => array( 'block' => $block, 'est' => '1001', 'added_at' => self::MEASURED, 'm_at' => self::when(), 'tally' => $tally ),
				'empty'  => array( 'block' => '', 'est' => '', 'added_at' => '', 'm_at' => 0, 'tally' => $zero ),
				'tally'  => $tally,
				'lines'  => $tally,
				'reader' => array( $saved, 'Call first' ),
				'paper'  => null,
			),
			$ask()
		);
		$this->assertNull( ZPREP_Match::read_lines_tally( null, 'not lines' ) );
		$GLOBALS['zdz_test_options'][ ZPREP_Match::OPT ] = array( 'on' => false );
		$this->assertSame( array( null ), array_values( array_unique( $ask(), SORT_REGULAR ) ), 'off: every question stays unanswered' );
	}
}
