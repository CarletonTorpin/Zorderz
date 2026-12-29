<?php
/**
 * Estimates: raising the count of a piece the preparation app makes asks the size of each extra one, and writes it into
 * the measurements on the CRM lead (ZEST_FB_Sizes, ZEST_Added_Measurements::extend_block()).
 *
 *   Asked only when the preparation app answers and the change will reach the CRM; a size that cannot be read stops the
 *   save before anything is written; "Not measured yet" is an answer.
 *   A new block only when it holds everything: no other change waiting, the paper the job is checked against, the billing
 *   system still as saved, and the preparation app's own count adding up. Otherwise the size stays in the change note, and
 *   the history says why.
 *   Never read twice: the block goes first, and only a note whose block is on the lead carries the two lines that say so.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';

final class EstimateExtraPieceTest extends TestCase {

	const SALES = 2;
	const LEAD  = 4401;

	/** @var ZDZ_Test_EstBook_DB */
	private $db;
	/** @var ZDZ_Test_EstBook_Billing */
	private $fb;
	/** @var ZDZ_Test_EstBook_Crm */
	private $crm;
	/** @var ZDZ_Test_EstBook_Prep */
	private $prep;

	protected function setUp(): void {
		$this->db = zdz_test_estbook_start( array( self::SALES => array( 'zdz_sales', 'AB' ) ) );
		$this->fb                    = new ZDZ_Test_EstBook_Billing();
		$this->crm                   = new ZDZ_Test_EstBook_Crm();
		$this->prep                  = new ZDZ_Test_EstBook_Prep();
		ZEST_Billing_Doc::$account   = 'acc1';
		ZEST_Billing_Doc::$transport = $this->fb;
		ZEST_Nutshell::$test_client  = $this->crm;
		$GLOBALS['zdz_test_options']['zest_change_notes_mode'] = 'on';
		$this->fb->add( 'estimate', 501, '1001', array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget', 'Black', 5, 100 ), array( 'Gadget', '', 2, 80 ), array( 'Delivery', '', 1, 50 ) ) );
		$this->db->estimate( array( 'billing_doc_id' => '501', 'salesperson' => 'AB', 'crm_lead_id' => (string) self::LEAD, 'crm_contact_id' => '88' ) );
		$this->crm->leads[ self::LEAD ] = array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 88 ) ), 'notes' => array( array( 'body' => self::block() ) ) );
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	/** The measurements as "Add measurements" writes them: five widgets, two gadgets. */
	private static function block( string $est = '1001', array $items = array() ): string {
		return ZEST_Added_Measurements::build_note(
			array( 'est_num' => $est, 'customer_name' => 'Morgan Example', 'added_at' => '2026-01-05T08:00:00Z', 'added_by' => 'AB' ),
			$items ?: array(
				array( 'description' => 'Widget', 'sub_description' => 'Black', 'dimensions' => '12" x 24"', 'quantity' => 5, 'notes' => 'Round corners' ),
				array( 'description' => 'Gadget', 'dimensions' => '10" x 10"', 'quantity' => 2 ),
			),
			array( 'https://example.com/photo-1' )
		);
	}

	private function save( array $changes, $sizes = array(), string $kind = 'estimate', string $id = '501', string $batch = '' ): array {
		static $n = 0;
		$batch = '' !== $batch ? $batch : str_pad( dechex( ++$n ), 32, 'b' );
		$doc   = $this->fb->docs[ $kind ][ $id ];
		$r     = ZEST_Billing_View::save( $kind, $id, ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), $batch, '', $changes, self::SALES, $sizes );
		return array( $batch, $r[0], $r[1] );
	}

	private static function raise( string $to = '6', int $line = 1 ): array {
		return array( array( 'type' => 'qty', 'line' => $line, 'to' => $to ) );
	}

	private static function sized( int $line, array ...$sizes ): array {
		return array( (string) $line => array( 'sizes' => $sizes ) );
	}

	private function kept( string $batch ): ?array {
		return $GLOBALS['zdz_test_options'][ ZEST_FB_Sizes::OPT_PREFIX . $batch ] ?? null;
	}

	private function run_note( string $batch, string $again = '' ): string {
		ZEST_Change_Note::run( $batch, $again );
		return (string) ( $this->kept( $batch )['state'] ?? '' );
	}

	private function changes(): array {
		return $this->crm->notes( self::LEAD, 'CHANGES SAVED' );
	}

	/** The measurement blocks this app wrote for a raised count. */
	private function blocks(): array {
		return array_values( array_filter( $this->crm->notes( self::LEAD, 'FULL MEASUREMENTS' ), static function ( $n ) { return false !== strpos( $n, ZEST_Added_Measurements::RAISED_MARK ); } ) );
	}

	private function prep( string $what, $arg ) {
		return apply_filters( 'zdz_prep_' . $what, null, $arg );
	}

	private function paper_tally( string $kind = 'estimate', string $id = '501' ): array {
		return $this->prep( 'lines_tally', ZEST_Line_Edits::lines_from_doc( $this->fb->docs[ $kind ][ $id ] ) );
	}

	/* ------------------------------------------------------------------ the block (pure) */

	public function test_the_block_with_one_more_piece(): void {
		$ctx = array( 'est_num' => '1001', 'added_at' => '2026-01-06T18:00:00Z', 'added_by' => 'AB', 'mark' => 'abcdef012345' );
		$new = ZEST_Added_Measurements::extend_block( self::block(), array( array( 'text' => 'Widget - Black', 'w' => 20.5, 'h' => 10.0, 'qty' => 1 ) ), $ctx );
		$l   = explode( "\n", $new );
		$this->assertSame( ZEST_Added_Measurements::header(), $l[0] );
		$this->assertStringContainsString( "\n2. Gadget [10\" x 10\"] \u{00D7} 2\n3. Widget - Black [20.5\" x 10\"] \u{00D7} 1\n", $new, 'numbered on, after the last row' );
		$this->assertStringContainsString( "\u{00D7} 5\n   Note: Round corners\n", $new, 'the rows that were there stay as they were' );
		$this->assertLessThan( strpos( $new, 'https://example.com/photo-1' ), strpos( $new, '3. Widget' ), 'the photos after the rows' );
		$this->assertSame( array( 1, 1, 1 ), array( substr_count( $new, 'Measurements added:' ), substr_count( $new, "\n(" . 'Written when' ), substr_count( $new, 'Estimate #:' ) ) );
		$this->assertStringContainsString( "\nMeasurements added: 2026-01-06T18:00:00Z by AB\n", $new );
		$this->assertStringNotContainsString( 'were NOT changed', $new, 'what the older block said of itself is not true of this one' );
		$this->assertSame( array( 'gadget' => 2, 'widget' => 6 ), $this->prep( 'block_tally', $new )['types'] );
		$two = ZEST_Added_Measurements::extend_block( $new, array( array( 'text' => 'Gadget', 'w' => 10.25, 'h' => 5, 'qty' => 2 ) ), array( 'added_at' => '2026-01-07T18:00:00Z', 'mark' => 'fedcba' ) + $ctx );
		$this->assertStringContainsString( "\n4. Gadget [10.25\" x 5\"] \u{00D7} 2\n", $two );
		$this->assertSame( array( 1, 1, 1 ), array( substr_count( $two, 'Measurements added:' ), substr_count( $two, ZEST_Added_Measurements::RAISED_MARK ), substr_count( $two, 'Written when' ) ), 'extended again: one time, one mark, one reason' );
	}

	/** Only a block that is positively this app's, for this estimate, with rows to add to. */
	public function test_a_block_it_may_not_add_to(): void {
		$x   = array( array( 'text' => 'Widget', 'w' => 20, 'h' => 10, 'qty' => 1 ) );
		$ctx = array( 'est_num' => '1001', 'added_at' => '2026-01-06T18:00:00Z' );
		$e   = array( 'ZEST_Added_Measurements', 'extend_block' );
		$this->assertSame( '', $e( self::block( '1009' ), $x, $ctx ), 'another estimate\'s' );
		$this->assertSame( '', $e( self::block( '10011' ), $x, $ctx ) );
		$this->assertSame( '', $e( "Widgets, two of them [20\" x 10\"] \u{00D7} 2\nEstimate #: 1001", $x, $ctx ), 'a person\'s note' );
		$this->assertSame( '', $e( ZEST_Added_Measurements::header() . "\nEstimate #: 1001\nTotal of 4 widgets", $x, $ctx ), 'no section of rows' );
		$this->assertSame( '', $e( self::block(), array( array( 'text' => 'Widget', 'w' => 0, 'h' => 8, 'qty' => 1 ) ), $ctx ) );
		$this->assertSame( '', $e( self::block(), $x, array( 'est_num' => '' ) + $ctx ) );
		$this->assertSame( 'Widget (20 x 10) x 2 - side', ZEST_Added_Measurements::row_words( "Widget [20 x 10] \u{00D7} 2", 'side $40.00' ) );
	}

	/* ------------------------------------------------------------------ the save */

	public function test_which_lines_ask(): void {
		$doc  = $this->fb->docs['estimate']['501'];
		$page = ZEST_Billing_View::payload( $doc, 'estimate', self::SALES );
		$this->assertSame( array( '', 'widget', 'gadget', '' ), array_column( $page['lines'], 'piece' ) );
		$this->assertSame( array( 1.0, 240.0 ), $page['size_limits'] );
		$this->prep->on = false;
		$page = ZEST_Billing_View::payload( $doc, 'estimate', self::SALES );
		$this->assertSame( array( '', '', '', '' ), array_column( $page['lines'], 'piece' ), 'the preparation app does not answer: nothing asks' );
		$this->prep->on = true;
		$GLOBALS['zdz_test_options']['zest_change_notes_mode'] = 'off';
		$page = ZEST_Billing_View::payload( $doc, 'estimate', self::SALES );
		$this->assertSame( array( '', '', '', '' ), array_column( $page['lines'], 'piece' ), 'changes are not told to the CRM: a size would go nowhere' );
	}

	public function test_a_save_that_asks_nothing_is_what_it_was(): void {
		foreach ( array( 'lowered' => self::raise( '4' ), 'not a piece' => self::raise( '2', 3 ), 'a price' => array( array( 'type' => 'rate', 'line' => 1, 'to' => '90' ) ), 'a page that sends no size' => self::raise( '6' ) ) as $what => $c ) {
			list( $b, $ok, $r ) = $this->save( $c, 'a page that sends no size' === $what ? array() : self::sized( 1, array( '20', '10' ) ) );
			$this->assertTrue( $ok, $what );
			$this->assertNull( $this->kept( $b ), $what );
			$this->assertSame( '', $r['sizes'], $what );
		}
	}

	public function test_a_size_that_cannot_be_read_stops_the_save(): void {
		foreach ( array(
			'no size'       => array( self::sized( 1 ), 'give the size of the extra piece' ),
			'one of two'    => array( self::sized( 1, array( '20', '10' ), array( '20', '10' ) ), 'give the size of the extra piece' ),
			'words'         => array( self::sized( 1, array( 'wide', '10' ) ), 'two numbers in inches, from 1 to 240' ),
			'nothing'       => array( self::sized( 1, array( '', '10' ) ), 'two numbers in inches' ),
			'too small'     => array( self::sized( 1, array( '0.5', '10' ) ), 'two numbers in inches' ),
			'too large'     => array( self::sized( 1, array( '241', '10' ) ), 'two numbers in inches' ),
			'three places'  => array( self::sized( 1, array( '20.125', '10' ) ), 'two numbers in inches' ),
			'an expression' => array( self::sized( 1, array( '1e2', '10' ) ), 'two numbers in inches' ),
			'not a shape'   => array( array( '1' => 'x' ), 'was not understood' ),
		) as $what => $c ) {
			list( $b, $ok, $r ) = $this->save( self::raise(), $c[0] );
			$this->assertFalse( $ok, $what );
			$this->assertStringContainsString( $c[1], $r['message'], $what );
			$this->assertSame( array( 0, null ), array( $this->fb->puts(), $this->kept( $b ) ), $what . ': before anything was written' );
		}
		$this->assertStringContainsString( '50 extra pieces at most', $this->save( self::raise( '60' ), self::sized( 1, array( '20', '10' ) ) )[2]['message'] );
		$this->assertTrue( $this->save( self::raise( '60' ), array( '1' => array( 'skip' => true ) ) )[1], '"Not measured yet" saves' );
	}

	public function test_a_business_sets_its_own_smallest_and_largest(): void {
		$GLOBALS['zdz_test_options'][ ZEST_FB_Sizes::LIMITS_OPT ] = array( 'min_inches' => 6, 'max_inches' => 48 );
		$this->assertStringContainsString( 'from 6 to 48', $this->save( self::raise(), self::sized( 1, array( '50', '10' ) ) )[2]['message'] );
		$GLOBALS['zdz_test_options'][ ZEST_FB_Sizes::LIMITS_OPT ] = array( 'min_inches' => 60, 'max_inches' => 48 );
		$this->assertSame( array( 1.0, 240.0 ), ZEST_FB_Sizes::limits(), 'limits that make no sense are not limits' );
	}

	/* ------------------------------------------------------------------ the note run */

	public function test_the_piece_joins_the_measurements(): void {
		list( $b, $ok, $r ) = $this->save( self::raise(), self::sized( 1, array( '30', '15.5' ) ) );
		$this->assertTrue( $ok );
		$this->assertStringContainsString( 'open the document again', strtolower( $r['sizes'] ), 'the page promises no more than it knows' );
		$this->assertSame( 'waiting', $this->kept( $b )['state'] );
		$this->assertSame( 'written', $this->run_note( $b ) );
		$this->assertCount( 1, $this->changes() );
		$this->assertCount( 1, $this->blocks() );
		$this->assertStringContainsString( "\n3. Widget - Black [30\" x 15.5\"] \u{00D7} 1\n", $this->blocks()[0] );
		$note = $this->changes()[0];
		$this->assertMatchesRegularExpression( '/\nChange saved: \S+Z\nEstimate #: 1001\nNote written: \S+Z\n/', $note, 'its block is on the lead: the two lines, before anything typed' );
		$this->assertStringContainsString( "\nSize of the extra piece on line 2 (Widget): 30 x 15.5 in.\n", $note );
		$this->assertStringNotContainsString( '[', $note );
		$this->assertStringNotContainsString( "\u{00D7}", $note );
		$all = $this->crm->notes( self::LEAD );
		$this->assertLessThan( array_search( $note, $all, true ), array_search( $this->blocks()[0], $all, true ), 'the block first' );
		$pick = $this->prep( 'measurement_block', $all );
		$this->assertSame( $this->blocks()[0], $pick['block'], 'the preparation app reads the new one' );
		$this->assertTrue( ZEST_FB_Sizes::same( $pick['tally'], $this->paper_tally() ), 'and it agrees with the paper' );
		$this->assertSame( array(), $this->prep( 'reader_adjustments', $all ), 'nobody is handed the change on top of the block that holds it' );
		$this->assertSame( 'Size added to the measurements on the CRM lead.', ZEST_Billing_View::history( 'estimate', '501' )[0]['sizes'] );
		$this->run_note( $b );
		$this->assertCount( 3, $this->crm->notes( self::LEAD ), 'run again: nothing twice' );
	}

	public function test_several_pieces_of_several_sizes(): void {
		$b = $this->save( array_merge( self::raise( '8' ), self::raise( '3', 2 ) ), self::sized( 1, array( '30', '15.5' ), array( 30, 15.5 ), array( '40', '20' ) ) + self::sized( 2, array( '5', '5' ) ) )[0];
		$this->assertSame( 'written', $this->run_note( $b ) );
		$this->assertStringContainsString( "\n3. Widget - Black [30\" x 15.5\"] \u{00D7} 2\n4. Widget - Black [40\" x 20\"] \u{00D7} 1\n5. Gadget [5\" x 5\"] \u{00D7} 1\n", $this->blocks()[0], 'equal sizes of one line together' );
		$this->assertStringContainsString( 'Sizes of the 3 extra pieces on line 2 (Widget): 30 x 15.5 in, 30 x 15.5 in, 40 x 20 in.', $this->changes()[0] );
	}

	public function test_not_measured_yet(): void {
		list( $b, , $r ) = $this->save( self::raise(), array( '1' => array( 'skip' => true ) ) );
		$this->assertStringContainsString( 'not measured yet', $r['sizes'] );
		$this->assertSame( 'skipped', $this->run_note( $b ) );
		$this->assertSame( array(), $this->blocks() );
		$this->assertStringContainsString( 'Not measured yet: the extra piece on line 2 (Widget).', $this->changes()[0] );
	}

	/** Each reason no block goes: the change note still does, without the two lines, with the size in words. */
	private function only_in_the_note( string $state, string $batch ): void {
		$this->assertSame( $state, $this->run_note( $batch ) );
		$this->assertSame( array(), $this->blocks(), $state );
		$note = $this->changes()[ count( $this->changes() ) - 1 ];
		$this->assertStringContainsString( ' in.', $note, $state );
		$this->assertStringNotContainsString( "\nNote written:", $note, $state . ': it is read on top of the measurements, as a change to apply' );
		$this->assertContains( $note, $this->prep( 'reader_adjustments', $this->crm->notes( self::LEAD ) ), $state );
		$this->assertNotSame( '', ZEST_FB_Sizes::history_words( $batch ), $state );
	}

	public function test_a_lead_with_no_measurements(): void {
		$this->crm->leads[ self::LEAD ]['notes'] = array();
		$this->only_in_the_note( 'no_block', $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	public function test_measurements_that_did_not_agree_before(): void {
		$this->crm->leads[ self::LEAD ]['notes'] = array( array( 'body' => self::block( '1001', array( array( 'description' => 'Widget', 'dimensions' => '12" x 24"', 'quantity' => 3 ), array( 'description' => 'Gadget', 'dimensions' => '10" x 10"', 'quantity' => 2 ) ) ) ) );
		$this->only_in_the_note( 'differs', $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	public function test_a_save_that_changed_more_than_counts(): void {
		$this->only_in_the_note( 'not_counts', $this->save( array_merge( self::raise(), array( array( 'type' => 'text', 'line' => 3, 'field' => 'description', 'to' => 'Blue' ) ) ), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	public function test_a_save_that_also_lowered_a_count(): void {
		$this->only_in_the_note( 'mixed', $this->save( array_merge( self::raise(), self::raise( '1', 2 ) ), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	public function test_a_job_checked_against_its_invoice(): void {
		$this->prep->paper = array( 'paper' => 'invoice', 'number' => '7001' );
		$this->only_in_the_note( 'other_paper', $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	/** Once an estimate has its invoice, the invoice is what the job is made from. */
	public function test_an_estimate_that_already_has_its_invoice(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->fb->docs['estimate']['501']['ui_status'] = 'invoiced';
		$this->only_in_the_note( 'other_paper', $b );
		foreach ( array( array( 'v3_status' => 'Invoiced' ), array( 'invoiced' => 'true' ), array( 'status' => 6 ), array( 'status' => '6' ) ) as $yes ) {
			$this->assertTrue( ZEST_Billing_Doc::is_invoiced( $yes ), json_encode( $yes ) );
		}
		foreach ( array( array(), array( 'status' => 5, 'ui_status' => 'accepted', 'invoiced' => false ), array( 'invoiced' => 'false' ), array( 'status' => array( 6 ), 'invoiced' => array( 1 ) ) ) as $no ) {
			$this->assertFalse( ZEST_Billing_Doc::is_invoiced( $no ), json_encode( $no ) );
		}
	}

	public function test_a_piece_the_preparation_app_would_count_as_something_else(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$as = $GLOBALS['zdz_test_filters']['zdz_prep_block_tally'];
		$GLOBALS['zdz_test_filters']['zdz_prep_block_tally'] = static function ( $was, $block ) use ( $as ) {
			$t = $as( $was, $block );
			return false === strpos( (string) $block, ZEST_Added_Measurements::RAISED_MARK ) ? $t : array( 'total' => 8, 'types' => array( 'widget' => 5, 'gadget' => 3 ), 'bundle' => false );
		};
		$this->only_in_the_note( 'not_counted', $b );
	}

	public function test_the_preparation_app_silent_at_the_run(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->prep->on = false;
		$this->assertSame( 'no_prep', $this->run_note( $b ) );
		$this->assertCount( 1, $this->changes() );
		$this->assertSame( array(), $this->blocks() );
	}

	/** Two pieces with no named kind may be two products, so a count that holds any cannot be checked. */
	public function test_pieces_with_no_named_kind_cannot_be_counted(): void {
		$this->fb->add( 'estimate', 501, '1001', array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget', 'Black', 5, 100 ), array( 'Trim', '', 2, 80 ) ) );
		$this->only_in_the_note( 'unnamed', $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] );
		$t = array( 'total' => 2, 'types' => array( 'other' => 2 ), 'bundle' => false );
		$this->assertFalse( ZEST_FB_Sizes::same( $t, $t ) );
		$this->assertFalse( ZEST_FB_Sizes::adds_up( $t, array( 'total' => 3, 'types' => array( 'other' => 3 ) ), array( 'other' => 1 ) ) );
		// the same when only the measurements hold such a piece
		$this->fb->add( 'estimate', 501, '1001', array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget', 'Black', 5, 100 ) ) );
		$this->crm->leads[ self::LEAD ]['notes'] = array( array( 'body' => self::block( '1001', array( array( 'description' => 'Widget', 'dimensions' => '12" x 24"', 'quantity' => 5 ), array( 'description' => 'Trim', 'dimensions' => '10" x 10"', 'quantity' => 1 ) ) ) ) );
		$this->only_in_the_note( 'unnamed', $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] );
	}

	/** A count changed twice before the first note went: neither block would hold both changes. */
	public function test_two_saves_before_either_note(): void {
		$a = $this->save( self::raise( '6' ), self::sized( 1, array( '20', '10' ) ) )[0];
		$b = $this->save( self::raise( '3', 2 ), self::sized( 2, array( '5', '5' ) ) )[0];
		$this->only_in_the_note( 'moved', $a );
		$this->only_in_the_note( 'pending', $b );
		$this->assertCount( 2, $this->prep( 'reader_adjustments', $this->crm->notes( self::LEAD ) ), 'both are read, with their sizes' );
	}

	public function test_one_save_after_another(): void {
		$this->assertSame( 'written', $this->run_note( $this->save( self::raise( '6' ), self::sized( 1, array( '20', '10' ) ) )[0] ) );
		$this->assertSame( 'written', $this->run_note( $this->save( self::raise( '3', 2 ), self::sized( 2, array( '5', '5' ) ) )[0] ) );
		$new = $this->prep( 'measurement_block', $this->crm->notes( self::LEAD ) );
		$this->assertStringContainsString( "\n3. Widget - Black [20\" x 10\"] \u{00D7} 1\n4. Gadget [5\" x 5\"] \u{00D7} 1\n", $new['block'], 'the second stands on the first, though they were saved in one second' );
		$this->assertTrue( ZEST_FB_Sizes::same( $new['tally'], $this->paper_tally() ) );
	}

	/** A lead read right after a post may not show it yet: this app remembers the block it just wrote. */
	public function test_a_lead_that_does_not_show_the_last_block_yet(): void {
		$this->run_note( $this->save( self::raise( '6' ), self::sized( 1, array( '20', '10' ) ) )[0] );
		$this->crm->leads[ self::LEAD ]['notes'] = array( array( 'body' => self::block() ), array( 'body' => $this->changes()[0] ) );   // the first change's note is there, its block is not
		$this->assertSame( 'written', $this->run_note( $this->save( self::raise( '3', 2 ), self::sized( 2, array( '5', '5' ) ) )[0] ) );
		$this->assertStringContainsString( '[20" x 10"]', $this->blocks()[0] );
	}

	/** The piece was measured and added by hand before the count was raised: nothing is added twice. */
	public function test_measurements_that_already_hold_the_piece_are_confirmed(): void {
		$this->crm->leads[ self::LEAD ]['notes'] = array( array( 'body' => self::block( '1001', array( array( 'description' => 'Widget', 'dimensions' => '12" x 24"', 'quantity' => 6 ), array( 'description' => 'Gadget', 'dimensions' => '10" x 10"', 'quantity' => 2 ) ) ) ) );
		$this->assertSame( 'confirmed', $this->run_note( $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0] ) );
		$this->assertSame( array( 'gadget' => 2, 'widget' => 6 ), $this->prep( 'block_tally', $this->blocks()[0] )['types'] );
		$this->assertTrue( ZEST_Added_Measurements::is_confirmed( $this->blocks()[0] ) );
		$this->assertSame( array(), $this->prep( 'reader_adjustments', $this->crm->notes( self::LEAD ) ) );
	}

	public function test_an_invoice_raised_goes_to_its_estimates_lead(): void {
		$this->fb->add( 'invoice', 801, '7001', array( array( 'Widget', 'Black', 5, 100 ), array( 'Gadget', '', 2, 80 ) ), array( 'estimateid' => '501' ) );
		$this->prep->paper = array( 'paper' => 'invoice', 'number' => '7001' );
		$b = $this->save( self::raise( '6', 0 ), self::sized( 0, array( '20', '10' ) ), 'invoice', '801' )[0];
		$this->assertSame( 'written', $this->run_note( $b ) );
		$this->assertStringContainsString( "\nEstimate #: 1001\n", $this->blocks()[0] );
		$this->assertStringContainsString( "\nInvoice #: 7001\n", $this->blocks()[0] );
		$this->prep->paper = array( 'paper' => 'invoice', 'number' => '7002' );
		$b = $this->save( self::raise( '7', 0 ), self::sized( 0, array( '20', '10' ) ), 'invoice', '801' )[0];
		$this->assertSame( 'other_paper', $this->run_note( $b ), 'a second invoice is what the job is checked against' );
	}

	/* ------------------------------------------------------------------ the CRM does not answer */

	public function test_a_block_the_crm_refuses_is_given_up_and_the_note_goes(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->crm->next = array( 'refuse' );
		$this->only_in_the_note( 'unanswered', $b );
	}

	public function test_a_block_whose_answer_was_lost_is_found_on_the_lead(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->crm->next = array( 'lose' );
		$this->assertSame( 'written', $this->run_note( $b ) );
		$this->assertCount( 1, $this->blocks() );
		$this->assertStringContainsString( "\nNote written:", $this->changes()[0] );
	}

	/** The answer is lost and the lead cannot be read: the note waits rather than be read wrong. */
	public function test_a_note_waits_when_nobody_can_say_whether_its_block_is_there(): void {
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->crm->next        = array( 'lose' );
		$this->crm->reads       = 0;
		$this->crm->blind_after = 2;   // the lead is found, then read for the block; after that the CRM is gone
		$this->assertSame( 'post_unknown', $this->run_note( $b ) );
		$this->assertSame( array(), $this->changes() );
		$this->crm->blind_after = 0;
		$this->assertSame( 'written', $this->run_note( $b, 'refused' ) );
		$this->assertSame( array( 1, 1 ), array( count( $this->blocks() ), count( $this->changes() ) ), 'nothing twice' );
		$this->assertStringContainsString( "\nNote written:", $this->changes()[0] );
	}

	public function test_no_lead_and_then_one(): void {
		$lead = $this->crm->leads;
		$this->crm->leads = array( self::LEAD => array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 99 ) ) ) );
		$b = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) )[0];
		$this->assertSame( 'no_lead', $this->run_note( $b ) );
		$this->crm->leads = $lead;
		ZEST_Change_Note::retell( 'estimate', '501', $this->fb->docs['estimate']['501'] );
		$this->assertSame( array( 'written', 1, 1 ), array( $this->kept( $b )['state'], count( $this->blocks() ), count( $this->changes() ) ) );
	}

	/* ------------------------------------------------------------------ the billing system's own answer */

	/** What it stored is not what was sent: no block claims to match it. */
	public function test_a_save_that_reads_back_differently(): void {
		$this->fb->rewrite = static function ( $d ) { $d['lines'][1]['qty'] = '7'; return $d; };
		list( $b, $ok, $r ) = $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ) );
		$this->assertTrue( $ok );
		$this->assertFalse( $r['verified'] );
		$this->assertSame( 'moved', $this->kept( $b )['state'] );
	}

	public function test_the_same_save_with_other_sizes_is_another_save(): void {
		$b = str_repeat( 'e', 32 );
		$this->assertTrue( $this->save( self::raise(), self::sized( 1, array( '20', '10' ) ), 'estimate', '501', $b )[1] );
		$doc = $this->fb->docs['estimate']['501'];
		$r   = ZEST_Billing_View::save( 'estimate', '501', ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), $b, '', self::raise(), self::SALES, self::sized( 1, array( '25', '10' ) ) );
		$this->assertFalse( $r[0] );
		$this->assertStringContainsString( 'already made with different changes', $r[1]['message'] );
		$this->assertSame( 1, $this->fb->puts() );
	}
}
