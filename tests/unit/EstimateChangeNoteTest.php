<?php
/**
 * Estimates: a change saved in the app is told to the estimate's CRM lead (ZEST_Change_Note).
 *
 *   Off until a business switches it on. One note per save, posted from cron, on the lead that is positively this
 *   estimate's (an invoice's goes to the estimate it was made from), in words the preparation app can read: the line's
 *   name, no price, no square bracket, no multiplication sign, never translated.
 *   Never lost and never twice: refused by the CRM it is tried again; when only the answer was lost, the lead is read
 *   first; no lead at all is said, and "Tell the CRM again" tries it when somebody asks.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';

final class EstimateChangeNoteTest extends TestCase {

	const OWNER  = 1;
	const SALES  = 2;
	const OTHER  = 3;
	const SHARED = 4;
	const LEAD   = 4401;

	/** @var ZDZ_Test_EstBook_DB */
	private $db;
	/** @var ZDZ_Test_EstBook_Billing */
	private $fb;
	/** @var ZDZ_Test_EstBook_Crm */
	private $crm;

	protected function setUp(): void {
		$this->db = zdz_test_estbook_start( array( self::OWNER => array( 'zdz_owner', 'CC' ), self::SALES => array( 'zdz_sales', 'AB' ), self::OTHER => array( 'zdz_sales', 'CD' ), self::SHARED => array( 'zdz_general', '' ) ) );
		$this->fb                    = new ZDZ_Test_EstBook_Billing();
		$this->crm                   = new ZDZ_Test_EstBook_Crm();
		ZEST_Billing_Doc::$account   = 'acc1';
		ZEST_Billing_Doc::$transport = $this->fb;
		ZEST_Nutshell::$test_client  = $this->crm;
		$this->mode( 'on' );
		$this->fb->add( 'estimate', 501, '1001', array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget [12x24]', 'Black', 5, 100 ), array( 'Fitting', '', 1, 50 ) ) );
		$this->db->estimate( array( 'billing_doc_id' => '501', 'salesperson' => 'AB', 'crm_lead_id' => (string) self::LEAD, 'crm_contact_id' => '88' ) );
		$this->crm->leads[ self::LEAD ] = array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 88 ) ), 'notes' => array() );
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
	}

	private function mode( string $m ): void {
		$GLOBALS['zdz_test_options']['zest_change_notes_mode'] = $m;
	}

	/** A save as the page makes one; returns its batch. */
	private function save( array $changes, string $reason = '', string $kind = 'estimate', string $id = '501' ): string {
		static $n = 0;
		$batch = str_pad( dechex( ++$n ), 32, 'a' );
		$doc   = $this->fb->docs[ $kind ][ $id ];
		$r     = ZEST_Billing_View::save( $kind, $id, ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] ), $batch, $reason, $changes, self::SALES );
		$this->assertTrue( $r[0], json_encode( $r[1] ) );
		return $batch;
	}

	private function state( string $batch ): int {
		return (int) $this->db->get_var( "SELECT crm_lead FROM wp_zest_line_changes WHERE batch = '{$batch}'" );
	}

	private function lead_notes(): array {
		return $this->crm->notes( self::LEAD );
	}

	const RAISE = array( array( 'type' => 'qty', 'line' => 1, 'to' => '6' ) );

	/* ------------------------------------------------------------------ */

	public function test_off_until_a_business_switches_it_on(): void {
		unset( $GLOBALS['zdz_test_options']['zest_change_notes_mode'] );
		$b = $this->save( self::RAISE );
		$this->assertSame( ZEST_Change_Note::NONE, $this->state( $b ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_estbook_cron'], 'nothing waits, nothing is sent' );
		ZEST_Change_Note::run( $b );
		$this->assertSame( array(), $this->lead_notes() );
		$h = ZEST_Billing_View::history( 'estimate', '501' )[0];
		$this->assertSame( array( 'Line 2 (Widget (12x24)): quantity 5 to 6', '' ), array( $h['what'], $h['crm'] ), 'the app\'s own history has it, by the line\'s name' );
	}

	public function test_test_customers_only(): void {
		$this->mode( 'test' );
		$this->assertFalse( ZEST_Change_Note::wanted( $this->fb->docs['estimate']['501'] ) );
		$this->assertTrue( ZEST_Change_Note::wanted( array( 'fname' => 'Test', 'lname' => 'Customer' ) + $this->fb->docs['estimate']['501'] ) );
	}

	public function test_one_note_with_what_changed_who_and_why(): void {
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '6' ), array( 'type' => 'rate', 'line' => 2, 'to' => '65' ) ), "They want one\nmore for $20 [side]" );
		$this->assertSame( ZEST_Change_Note::QUEUED, $this->state( $b ) );
		$this->assertSame( array( array( $b, 5, '', 0 ) ), $GLOBALS['zdz_test_estbook_cron'], 'from cron: the CRM never holds up a save' );
		$this->assertSame( array(), $this->lead_notes() );
		ZEST_Change_Note::run( $b );
		$this->assertCount( 1, $this->lead_notes() );
		$l = explode( "\n", $this->lead_notes()[0] );
		$this->assertSame( '=== ZDZ Measurements - CHANGES SAVED ===', $l[0] );
		$this->assertStringStartsWith( "Estimate #1001 \u{00B7} saved by AB \u{00B7} ", $l[1] );
		$this->assertMatchesRegularExpression( '/^Change saved: \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $l[2] );
		$this->assertSame( array( "\u{2022} Line 2 (Widget (12x24)): quantity 5 to 6", "\u{2022} Line 3 (Fitting): its price changed", 'Why: They want one more for (side)', '(Saved in the Estimates app.)' ), array_slice( $l, 3 ), 'no price, no square bracket' );
		$this->assertStringNotContainsString( "\nEstimate #:", $this->lead_notes()[0], 'the two lines that go with a measurements block are not there: there is no block' );
		$this->assertSame( self::LEAD, $this->state( $b ) );
		ZEST_Change_Note::run( $b );
		ZEST_Change_Note::run( $b, 'refused', 1 );
		$this->assertCount( 1, $this->lead_notes(), 'run again: nothing twice' );
		$this->assertSame( 'On the CRM lead.', ZEST_Billing_View::history( 'estimate', '501' )[0]['crm'] );
	}

	/** The preparation app reads the counts out of the note's own sentences: every shape a change can take. */
	public function test_the_words_of_every_change(): void {
		$row = static function ( string $type, string $before, string $after, array $more = array() ): array {
			return $more + array( 'line_no' => 3, 'type' => $type, 'field' => 'description', 'before' => $before, 'after' => $after );
		};
		$this->assertSame( array(
			'Line 3 (Widget x 2): quantity 5 to 6',
			'Line 3: its price changed',
			'Line 3: "Black" to "White"',
			'Line 3: description now reads "Now 20 x 10 (side)"',
			'Line 3: name now reads "Gadget"',
			'Line 3 removed: Widget',
			'Line 3 added: Gadget',
		), ZEST_Line_Edits::note_lines( array(
			$row( 'qty', '5', '6', array( 'label' => "Widget \u{00D7} 2" ) ),
			$row( 'rate', '$100.00', '$90.00' ),
			$row( 'option', 'Black', 'White' ),
			$row( 'text', 'Before', 'Now 20 x 10 [side] $40.00' ),
			$row( 'text', 'Widget', 'Gadget', array( 'field' => 'name' ) ),
			$row( 'remove', 'Widget', '' ),
			$row( 'add', '', 'Gadget' ),
		) ) );
	}

	public function test_a_refused_note_is_tried_again(): void {
		$b = $this->save( self::RAISE );
		$this->crm->next = array( 'refuse' );
		ZEST_Change_Note::run( $b );
		$this->assertSame( ZEST_Change_Note::REFUSED, $this->state( $b ) );
		$this->assertSame( array( $b, 900, 'refused', 1 ), end( $GLOBALS['zdz_test_estbook_cron'] ) );
		$this->assertStringContainsString( 'It is tried again', ZEST_Billing_View::history( 'estimate', '501' )[0]['crm'] );
		ZEST_Change_Note::run( $b, 'refused', 1 );
		$this->assertCount( 1, $this->lead_notes() );
		$this->assertSame( self::LEAD, $this->state( $b ) );
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '7' ) ) );
		$this->crm->next = array( 'refuse' );
		$waiting = count( $GLOBALS['zdz_test_estbook_cron'] );
		ZEST_Change_Note::run( $b, 'refused', count( ZEST_Change_Note::TRIES ) );
		$this->assertCount( $waiting, $GLOBALS['zdz_test_estbook_cron'], 'not for ever: after the last try it waits for a person' );
	}

	public function test_a_crm_that_cannot_be_read_is_not_a_missing_lead(): void {
		$b = $this->save( self::RAISE );
		list( $this->crm->reads, $this->crm->blind_after ) = array( 1, 1 );
		ZEST_Change_Note::run( $b );
		$this->assertSame( ZEST_Change_Note::REFUSED, $this->state( $b ), 'nobody knows yet, so it is tried again' );
		$this->assertSame( 'refused', end( $GLOBALS['zdz_test_estbook_cron'] )[2] );
		$this->crm->blind_after = 0;
		ZEST_Change_Note::run( $b, 'refused', 1 );
		$this->assertCount( 1, $this->lead_notes() );
	}

	public function test_a_note_whose_answer_was_lost_is_not_posted_twice(): void {
		$b = $this->save( self::RAISE );
		$this->crm->next = array( 'lose' );
		ZEST_Change_Note::run( $b );
		$this->assertSame( ZEST_Change_Note::REFUSED, $this->state( $b ), 'as far as the app knows' );
		$this->assertCount( 1, $this->lead_notes() );
		ZEST_Change_Note::run( $b, 'refused', 1 );
		$this->assertCount( 1, $this->lead_notes(), 'the lead was read first' );
		$this->assertSame( self::LEAD, $this->state( $b ) );
	}

	/** Two saves by one person in one minute share a heading: one never passes for the other. */
	public function test_two_notes_in_one_minute_are_two_notes(): void {
		$a = $this->save( self::RAISE );
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '7' ) ) );
		ZEST_Change_Note::run( $a );
		$this->crm->next = array( 'refuse' );
		ZEST_Change_Note::run( $b );
		ZEST_Change_Note::run( $b, 'refused', 1 );
		$this->assertCount( 2, $this->lead_notes() );
	}

	public function test_a_note_that_comes_after_a_later_change_says_so(): void {
		$a = $this->save( self::RAISE );
		$this->crm->next = array( 'refuse' );
		ZEST_Change_Note::run( $a );
		ZEST_Change_Note::run( $this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '4' ) ) ) );
		ZEST_Change_Note::run( $a, 'refused', 1 );
		$this->assertStringContainsString( '(Posted late. A later change to this estimate is already noted on this lead', $this->lead_notes()[1] );
	}

	public function test_no_lead_is_said_and_a_person_can_try_again(): void {
		$lead = $this->crm->leads;
		$this->crm->leads = array( self::LEAD => array( 'id' => self::LEAD, 'contacts' => array( array( 'id' => 99 ) ), 'notes' => array() ) );   // somebody else's
		$b = $this->save( self::RAISE );
		ZEST_Change_Note::run( $b );
		$this->assertSame( array( ZEST_Change_Note::NO_LEAD, array() ), array( $this->state( $b ), $this->lead_notes() ), 'never written on a lead that is not positively this estimate\'s' );
		$this->assertCount( 1, $GLOBALS['zdz_test_estbook_cron'], 'not tried again by itself' );
		$this->assertSame( 1, ZEST_Change_Note::untold( 'estimate', '501', $this->fb->docs['estimate']['501'] ) );
		$this->mode( 'off' );
		$this->assertSame( 0, ZEST_Change_Note::untold( 'estimate', '501', $this->fb->docs['estimate']['501'] ), 'a business that switched the notes off is not asked about old ones' );
		$this->mode( 'on' );
		$this->assertStringContainsString( 'still did not reach the CRM', ZEST_Change_Note::retell( 'estimate', '501', $this->fb->docs['estimate']['501'] )['message'] );
		$this->crm->leads = $lead;
		$r = ZEST_Change_Note::retell( 'estimate', '501', $this->fb->docs['estimate']['501'] );
		$this->assertSame( array( 'The CRM has it now.', 0, 'On the CRM lead.' ), array( $r['message'], $r['untold'], $r['history'][0]['crm'] ) );
	}

	/** An invoice's change goes to the lead of the estimate it was made from, and names both. */
	public function test_an_invoices_change(): void {
		$this->fb->add( 'invoice', 801, '7001', array( array( 'Widget', '', 5, 100 ) ), array( 'estimateid' => '501' ) );
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 0, 'to' => '6' ) ), '', 'invoice', '801' );
		ZEST_Change_Note::run( $b );
		$this->assertStringContainsString( 'Invoice #7001 (estimate #1001)', $this->lead_notes()[0] );
		$this->assertStringContainsString( "\u{2022} On invoice #7001: Line 1 (Widget): quantity 5 to 6", $this->lead_notes()[0] );
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 0, 'to' => '7' ) ), '', 'invoice', '801' );
		$this->fb->down = true;
		ZEST_Change_Note::run( $b );
		$this->assertSame( ZEST_Change_Note::REFUSED, $this->state( $b ), 'the billing system did not say which estimate: tried again, not "no lead"' );
	}

	/** An estimate made in the billing system itself has no row here, and so no lead anybody here knows of. */
	public function test_an_estimate_without_a_row_has_no_lead(): void {
		$this->fb->add( 'estimate', 601, '1002', array( array( 'Location', 'Springfield - (AB)', 1, 0 ), array( 'Widget', '', 1, 10 ) ) );
		$this->crm->leads[5501] = array( 'id' => 5501, 'notes' => array( array( 'body' => 'Estimate #1002 sent' ) ) );
		$b = $this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '2' ) ), '', 'estimate', '601' );
		ZEST_Change_Note::run( $b );
		$this->assertSame( ZEST_Change_Note::NO_LEAD, $this->state( $b ) );
		$this->assertCount( 1, $this->crm->notes( 5501 ), 'a lead is never looked for by its words' );
	}

	public function test_an_access_code_never_leaves(): void {
		$this->assertTrue( ZEST_Sealed::on(), 'codes can be found and cut here' );
		$b = $this->save( self::RAISE, 'One more, the gate code is 4821' );
		ZEST_Change_Note::run( $b );
		$this->assertCount( 1, $this->lead_notes() );
		$this->assertStringNotContainsString( '4821', $this->lead_notes()[0] );
		$this->assertStringContainsString( 'One more', $this->lead_notes()[0], 'the reason itself is kept' );
	}

	/** Whoever may not open the document may not ask for its notes either. */
	public function test_who_may_tell_the_crm_again(): void {
		$ask = static function ( int $uid ): ?array {
			return zdz_test_estbook_ajax( array( 'ZEST_Change_Note', 'ajax_retell' ), $uid, array( 'kind' => 'estimate', 'id' => '501' ) );
		};
		foreach ( array( self::OTHER, self::SHARED, 0 ) as $uid ) {
			$this->assertFalse( $ask( $uid )[0], 'user ' . $uid );
		}
		$this->assertStringContainsString( 'shared device', $ask( self::SHARED )[1]['message'], 'refused for what it is, before the document is even read' );
		$this->assertStringContainsString( 'your own', $ask( self::OTHER )[1]['message'] );
		$r = $ask( self::SALES );
		$this->assertTrue( $r[0], json_encode( $r[1] ) );
	}

	/** What was changed is shown with the document, one save together; the amounts only to someone who sees prices. */
	public function test_the_document_shows_its_changes(): void {
		$this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '6' ), array( 'type' => 'rate', 'line' => 1, 'to' => '90' ) ), 'One more' );
		$this->save( array( array( 'type' => 'qty', 'line' => 1, 'to' => '7' ) ) );
		$doc = $this->fb->docs['estimate']['501'];
		$c   = ZEST_Billing_View::changes_of( $doc, 'estimate', true );
		$this->assertSame( array( 'history', 'outside', 'untold' ), array_keys( $c ) );
		$h = $c['history'];
		$this->assertSame( array( 'Line 2 (Widget (12x24)): quantity 6 to 7', 'Line 2 (Widget (12x24)): price $100.00 to $90.00', 'Line 2 (Widget (12x24)): quantity 5 to 6' ), array_column( $h, 'what' ) );
		$this->assertSame( array( true, false ), array( $h[1]['save'] === $h[2]['save'], $h[0]['save'] === $h[1]['save'] ) );
		$this->assertDoesNotMatchRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $h[0]['when'], 'a time as the team reads one, not as the database keeps it' );
		$blind = ZEST_Billing_View::changes_of( $doc, 'estimate', false )['history'];
		$this->assertSame( 'Line 2 (Widget (12x24)): price changed', $blind[1]['what'] );
		$this->assertStringNotContainsString( '$', json_encode( $blind ) );
		$GLOBALS['zdz_test_options']['zest_change_notes_mode'] = 'on';
		$r = zdz_test_estbook_ajax( array( 'ZEST_Line_Edits', 'ajax_load' ), self::SALES, array( 'id' => '1' ) );
		$this->assertTrue( $r[0], json_encode( $r[1] ) );
		$this->assertSame( array( 'estimate', '501', 3, 2 ), array( $r[1]['changes']['kind'], $r[1]['changes']['id'], count( $r[1]['changes']['history'] ), count( array_unique( array_column( $r[1]['changes']['history'], 'save' ) ) ) ), 'the app\'s own editor shows them too' );
	}

	/** A table not upgraded yet still keeps the change: a save is never refused for the name of its line. */
	public function test_a_table_without_the_new_columns_still_records_the_change(): void {
		$this->db->in->query( 'ALTER TABLE wp_zest_line_changes RENAME COLUMN line_label TO old_label' );
		$this->db->in->query( 'ALTER TABLE wp_zest_line_changes RENAME COLUMN crm_lead TO old_lead' );
		$this->save( self::RAISE );
		$h = ZEST_Billing_View::history( 'estimate', '501' );
		$this->assertSame( 'Line 2: quantity 5 to 6', $h[0]['what'] );
		$this->assertSame( array(), $GLOBALS['zdz_test_estbook_cron'] );
	}

	/** The app's own editor: whose the estimate is, the token its screen was given, and the estimate as that screen showed it. */
	public function test_what_the_apps_own_editor_refuses(): void {
		$doc  = $this->fb->docs['estimate']['501'];
		$post = function ( int $uid, array $over = array() ) use ( $doc ): array {
			$GLOBALS['zdz_test_current_user'] = $uid;
			return zdz_test_estbook_ajax( array( 'ZEST_Line_Edits', 'ajax_save' ), $uid, $over + array(
				'id' => '1', 'token' => ZEST_Edit_Token::issue( $uid, 1 ), 'base' => ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), '' ), 'changes' => json_encode( self::RAISE ), 'batch' => str_repeat( 'e', 48 ),
			) );
		};
		foreach ( array( self::OTHER, self::SHARED, 0 ) as $uid ) {
			$this->assertFalse( $post( $uid )[0], 'user ' . $uid );
		}
		foreach ( array( '', 'made up', ZEST_Edit_Token::issue( self::OWNER, 1 ) ) as $token ) {
			$r = $post( self::SALES, array( 'token' => $token ) );
			$this->assertSame( array( false, 'token' ), array( $r[0], $r[1]['code'] ?? '' ) );
		}
		$r = $post( self::SALES, array( 'base' => str_repeat( 'a', 64 ) ) );
		$this->assertSame( array( false, 'changed' ), array( $r[0], $r[1]['code'] ?? '' ), 'it changed since the screen was opened' );
		$this->assertSame( array( 0, array() ), array( $this->fb->puts(), ZEST_Billing_View::history( 'estimate', '501' ) ) );
		$this->assertTrue( $post( self::SALES )[0] );
		$this->assertSame( 1, $this->fb->puts() );
	}

	/** The app's own editor saves the same document the same way: one history, one note, one answer to a retry. */
	public function test_the_apps_own_editor_saves_the_same_way(): void {
		$row  = ZEST_Access::row( 1 );
		$GLOBALS['zdz_test_current_user'] = self::SALES;
		$doc  = $this->fb->docs['estimate']['501'];
		$post = array( 'id' => '1', 'token' => ZEST_Edit_Token::issue( self::SALES, 1 ), 'base' => ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), '' ), 'changes' => json_encode( self::RAISE ), 'reason' => 'One more', 'batch' => str_repeat( 'd', 48 ) );
		$r    = zdz_test_estbook_ajax( array( 'ZEST_Line_Edits', 'ajax_save' ), self::SALES, $post );
		$this->assertTrue( $r[0], json_encode( $r[1] ) );
		$this->assertSame( 1, $this->fb->puts() );
		$h = ZEST_Billing_View::history( 'estimate', '501' );
		$this->assertSame( array( 'One more', 'On its way to the CRM lead.' ), array( $h[0]['reason'], $h[0]['crm'] ) );
		$again = zdz_test_estbook_ajax( array( 'ZEST_Line_Edits', 'ajax_save' ), self::SALES, array( 'token' => ZEST_Edit_Token::issue( self::SALES, 1 ) ) + $post );
		$this->assertTrue( $again[0], 'the answer was lost and Save was pressed again: the first answer' );
		$this->assertSame( 1, $this->fb->puts(), 'and no second write' );
		$this->assertSame( (string) $row['billing_doc_id'], '501' );
	}
}
