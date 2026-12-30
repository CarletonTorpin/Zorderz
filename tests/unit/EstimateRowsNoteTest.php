<?php
/**
 * The measurement rows read from a photo when an estimate was updated: each such update is one note on the estimate's own CRM
 * lead, posted in the background, and never a new lead.
 *
 *   - in words the preparation app takes for this app's own: its heading, no price, no square bracket, no count sign, no code;
 *   - never twice: the same rows wait once, and the lead is read before a note is written again;
 *   - while the lead is still on its way the rows wait for it, and what its own block holds by then is not said again;
 *   - no lead, no CRM or a test estimate: nothing is put away and nothing is sent.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-lead-stubs.php';
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $k, $v = '', $deprecated = '', $autoload = true ) {
		if ( isset( $GLOBALS['zdz_test_options'][ $k ] ) ) {
			return false;
		}
		$GLOBALS['zdz_test_options'][ $k ] = $v;
		return true;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $k ) { unset( $GLOBALS['zdz_test_options'][ $k ] ); return true; }
}
foreach ( array( 'estimate/includes/class-zest-change-note', 'estimate/includes/class-zest-rows-note', 'prep/includes/class-zprep-notes' ) as $zdz_rowsnote_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $zdz_rowsnote_f . '.php';
}
unset( $zdz_rowsnote_f );

final class EstimateRowsNoteTest extends ZDZ_Test_DeskOld_LeadCase {

	const ROWS = array( 'Kitchen 24 x 36', 'Bath 12 x 24' );

	/** @var array[] [ key, seconds ] what waits in cron */
	private $events = array();
	private $lead   = 0;
	private $id     = 0;

	protected function setUp(): void {
		parent::setUp();
		$this->wants( false );
		$this->events                = array();
		ZEST_Rows_Note::$scheduler   = function ( string $key, int $in ): void {
			$this->events[] = array( $key, $in );
		};
		$this->lead = $this->crm->lead( array( 'description' => 'x', 'contacts' => array( array( 'id' => 41 ) ) ) )['id'];
		$this->id   = $this->estimate( array( 'crm_lead_id' => (string) $this->lead, 'crm_contact_id' => '41' ) );
	}

	protected function tearDown(): void {
		ZEST_Rows_Note::$scheduler = null;
		parent::tearDown();
	}

	private function row( int $id = 0 ): array {
		return (array) $this->db->one( 'wp_zest_estimates', 'id', $id > 0 ? $id : $this->id );
	}

	/** The rows of an update are handed in. */
	private function update( array $rows = self::ROWS, int $id = 0 ): void {
		ZEST_Rows_Note::queue( $this->row( $id ), $rows, self::ALEX );
	}

	/** Cron comes to the event that was set last. */
	private function cron_runs(): void {
		ZEST_Rows_Note::run( end( $this->events )[0] );
	}

	/** What waits, as the site keeps it. */
	private function waiting(): array {
		return array_filter( $GLOBALS['zdz_test_options'], static function ( $k ) {
			return 0 === strpos( (string) $k, ZEST_Rows_Note::KEPT );
		}, ARRAY_FILTER_USE_KEY );
	}

	public function test_each_update_is_one_note_on_the_estimates_own_lead(): void {
		$this->update();
		$this->assertSame( array(), $this->crm->calls, 'the save waits for nothing' );
		$this->assertSame( array( 1, 30 ), array( count( $this->waiting() ), $this->events[0][1] ) );
		$this->cron_runs();
		$notes = $this->crm->notes( $this->lead );
		$this->assertCount( 1, $notes );
		$l = explode( "\n", $notes[0] );
		$this->assertSame( array( '=== ZDZ Measurements - READ FROM A PHOTO ===', 'Estimate #: 1001' ), array_slice( $l, 0, 2 ) );
		$this->assertMatchesRegularExpression( '/^Note written: \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $l[2] );
		$this->assertStringStartsWith( 'Read from a photo when the estimate was updated in the Estimates app, by AA, ', $l[3] );
		$this->assertSame( array( "\u{2022} Kitchen 24 x 36", "\u{2022} Bath 12 x 24", '(Word for word, without prices. Check them against the photo.)' ), array_slice( $l, 4 ) );
		$this->assertSame( array(), $this->waiting(), 'nothing of it is kept' );
		$this->update( array( 'Hall 18 x 40' ) );
		$this->cron_runs();
		$this->assertCount( 2, $this->crm->notes( $this->lead ) );
		$this->assertSame( array( 0, 0, 1 ), array( $this->crm->asked( 'newLead' ), $this->crm->asked( 'newContact' ), count( $this->crm->leads ) ), 'one lead, one note for each' );
	}

	public function test_the_same_rows_wait_once_and_a_second_event_finds_nothing(): void {
		$this->update();
		$this->update();
		$this->assertCount( 1, $this->events );
		$this->cron_runs();
		$this->cron_runs();
		$this->assertCount( 1, $this->crm->notes( $this->lead ) );
	}

	public function test_an_answer_that_was_lost_is_not_written_twice(): void {
		$this->update();
		$this->crm->lose = array( 'newNote' );
		$this->cron_runs();
		$this->assertSame( array( 1, 1, 900 ), array( count( $this->crm->notes( $this->lead ) ), count( $this->waiting() ), end( $this->events )[1] ), 'it is there; nobody heard' );
		$this->cron_runs();
		$this->assertSame( array( 1, array() ), array( count( $this->crm->notes( $this->lead ) ), $this->waiting() ), 'the lead was read first' );
	}

	public function test_a_lead_that_cannot_be_read_gets_nothing_yet(): void {
		$this->update();
		$this->crm->on = function ( string $method ): void {   // it answers which lead it is, and then no more
			static $n = 0;
			$this->crm->dead = 'getLead' === $method && ++$n > 1 ? array( 'getLead' ) : array();
		};
		$this->cron_runs();
		$this->assertSame( array( array(), 1 ), array( $this->crm->notes( $this->lead ), count( $this->waiting() ) ), 'the note could be there already' );
	}

	public function test_a_crm_that_does_not_take_it_is_asked_again_and_not_for_ever(): void {
		$log = tempnam( sys_get_temp_dir(), 'rows' );
		$was = ini_set( 'error_log', $log );
		$this->update( array( 'Hall 18 x 40' ) );
		$this->cron_runs();
		$this->crm->leads[ $this->lead ]['notes'] = array();
		$this->events                             = array();
		$this->crm->dead                          = array( '*' );
		$this->update();
		for ( $i = 0; $i < 12; $i++ ) {
			$this->cron_runs();
		}
		ini_set( 'error_log', (string) $was );
		$said = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertSame( 1, substr_count( $said, 'are not on a CRM lead' ) );
		$this->assertSame( array_merge( array( 30 ), ZEST_Rows_Note::TRIES ), array_column( $this->events, 1 ) );
		$this->assertSame( array(), $this->waiting() );
		$this->assertStringContainsString( 'estimate row ' . $this->id . ' are not on a CRM lead: given up after 8 tries.', $said );
		$this->assertStringNotContainsString( 'Kitchen', $said, 'the log holds none of the words' );
		$this->update();
		$this->crm->dead = array();
		$this->cron_runs();
		$this->assertCount( 1, $this->crm->notes( $this->lead ), 'the same update made again is said then' );
	}

	public function test_what_never_goes(): void {
		$this->update( array( 'Kitchen [24 x 36] $450.00', "Side \u{00D7} 2, gate code 4821", '   ', array( 'x' ), str_repeat( 'a', 400 ) ) );
		$kept = json_encode( $this->waiting() );
		$this->assertStringNotContainsString( '4821', zdz_test_but_hashes( $kept ), 'a code is not even kept' );
		$this->cron_runs();
		$note = $this->crm->notes( $this->lead )[0];
		$this->assertStringContainsString( "\n\u{2022} Kitchen (24 x 36)\n\u{2022} Side x 2", $note );
		$this->assertStringContainsString( "\n\u{2022} " . str_repeat( 'a', 300 ) . "\n", $note );
		foreach ( array( '$', '[', "\u{00D7}", '4821', "\u{2022} \n" ) as $no ) {
			$this->assertStringNotContainsString( $no, zdz_test_but_hashes( $note ) );
		}
	}

	public function test_nothing_waits_without_a_lead_a_crm_or_for_a_test_estimate(): void {
		$none = $this->estimate( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );
		$this->update( self::ROWS, $none );
		$this->update( array() );
		ZEST_Nutshell::$test_client = null;
		$this->update();
		ZEST_Nutshell::$test_client = $this->crm;
		$this->without_test_mark();
		ZEST_Estimate_Lead::$privacy = 'ZDZ_Test_DeskOld_Tests';   // a site with test estimates
		$this->update();                                          // whose mark this row does not carry: nobody can say it is none
		$this->db->add_column( 'wp_zest_estimates', 'pv_test INTEGER DEFAULT 0' );
		$this->db->update( 'wp_zest_estimates', array( 'pv_test' => 9 ), array( 'id' => $this->id ) );
		$this->update();
		$this->assertSame( array( array(), array(), array() ), array( $this->waiting(), $this->events, $this->crm->calls ) );
	}

	public function test_a_lead_that_is_not_this_estimates_gets_nothing(): void {
		$this->crm->leads[ $this->lead ]['contacts'] = array( array( 'id' => 99 ) );
		$this->update();
		$this->cron_runs();
		$this->assertSame( array( array(), array() ), array( $this->crm->notes( $this->lead ), $this->waiting() ) );
		$gone = $this->estimate( array( 'crm_lead_id' => (string) $this->lead, 'crm_contact_id' => '99' ) );
		$this->update( self::ROWS, $gone );
		$this->db->delete( 'wp_zest_estimates', array( 'id' => $gone ) );
		$this->cron_runs();
		$this->assertSame( array( array(), array() ), array( $this->crm->notes( $this->lead ), $this->waiting() ), 'the estimate is gone' );
		$this->crm->leads[ $this->lead ]['contacts'] = array( array( 'id' => 41 ) );
		$this->update( array( 'Hall 18 x 40' ) );
		$this->db->update( 'wp_zest_estimates', array( 'billing_doc_num' => '1009' ), array( 'id' => $this->id ) );
		$this->cron_runs();
		$this->assertSame( array( array(), array() ), array( $this->crm->notes( $this->lead ), $this->waiting() ), 'another estimate stands under that id now' );
		$this->update();
		$this->db->fail = array( '/FROM wp_zest_estimates/' );
		$this->cron_runs();
		$this->db->fail = array();
		$this->assertCount( 1, $this->waiting(), 'a database that does not answer is no missing estimate' );
	}

	public function test_while_its_lead_is_on_its_way_they_wait_and_what_its_block_holds_is_not_said_again(): void {
		$this->wants( false, array( 'estimates' => 1 ) );
		$id = $this->estimate( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502', 'items_json' => (string) json_encode( array( array( 'description' => 'Kitchen', 'unit_price' => 111, 'quantity' => 1, 'measurements' => 'Kitchen 24 x 36' ) ) ) ) );
		ZEST_Estimate_Lead::queue( $id, '1002', '502' );
		$this->update( self::ROWS, $id );
		$this->cron_runs();
		$this->assertSame( array( 1, 900 ), array( count( $this->waiting() ), end( $this->events )[1] ), 'not known yet, so tried again' );
		$this->work( 30, 60 );
		$this->cron_runs();
		$notes = $this->crm->notes( (int) $this->row( $id )['crm_lead_id'] );
		$this->assertCount( 2, $notes );
		$this->assertStringContainsString( '1. Kitchen [Kitchen 24 x 36]', $notes[0], 'the lead was made from the updated estimate' );
		$this->assertStringContainsString( "\u{2022} Bath 12 x 24", $notes[1] );
		$this->assertStringNotContainsString( 'Kitchen', $notes[1] );
		$this->assertSame( array(), $this->waiting() );
	}

	/** What the preparation app makes of such a lead, by its own class. */
	public function test_the_preparation_app_cuts_from_the_leads_block_and_is_handed_the_rows(): void {
		$this->wants( false, array( 'estimates' => 1 ) );
		$id = $this->estimate( array( 'billing_doc_num' => '1002', 'billing_doc_id' => '502' ) );
		ZEST_Estimate_Lead::queue( $id, '1002', '502' );
		$this->work( 30 );
		$this->update( self::ROWS, $id );
		$this->cron_runs();
		$notes = $this->crm->notes( (int) $this->row( $id )['crm_lead_id'] );
		$this->assertCount( 2, $notes );
		$this->assertSame( $notes[0], ZPREP_Notes::pick_block( array_reverse( $notes ) ), 'the block, wherever the CRM lists it' );
		$this->assertSame( array( '1002', '1002' ), array_map( array( 'ZPREP_Notes', 'estimate_number' ), $notes ) );
		$this->assertSame( array( $notes[1] ), ZPREP_Notes::adjustments( $notes ), 'the rows are read on top of it' );
		$this->assertSame( array( false, false ), array_map( array( 'ZPREP_Notes', 'is_persons_note' ), $notes ), 'nobody has to look at them as at a person\'s words' );
		$this->assertFalse( ZPREP_Notes::has_measurements( $notes[1] ), 'and they never stand in the block\'s place' );
	}

	public function test_when_the_block_holds_them_all_no_note_is_written(): void {
		$this->update();
		$stamp = gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 );
		$block = "=== ZDZ Measurements - FULL MEASUREMENTS ===\nEstimate #: 1001\nNote written: {$stamp}\n\n-- LINE ITEMS (with measurements) --\n1. Widget [Kitchen 24 x 36 Bath 12 x 24] \u{00D7} 1";
		$this->crm->leads[ $this->lead ]['notes'] = array( array( 'body' => $block ) );
		$this->cron_runs();
		$this->assertCount( 1, $this->crm->notes( $this->lead ) );
		$this->update();
		$this->crm->leads[ $this->lead ]['notes'] = array( array( 'body' => str_replace( $stamp, '2026-01-01T10:00:00Z', $block ) ) );
		$this->cron_runs();
		$this->assertCount( 2, $this->crm->notes( $this->lead ), 'a block from before the update is no reason: these are new' );
	}

	public function test_one_run_at_a_time_has_them(): void {
		$this->update();
		$key             = $this->events[0][0];
		$this->db->busy  = array( ZEST_Rows_Note::KEPT . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|wp_|' . $key ) );
		$this->cron_runs();
		$this->assertSame( array( array(), 1 ), array( $this->crm->notes( $this->lead ), count( $this->waiting() ) ) );
		$this->db->busy = array();
		$this->cron_runs();
		$this->assertSame( array( 1, array() ), array( count( $this->crm->notes( $this->lead ) ), $this->db->held ) );
		ZEST_Rows_Note::run( 'anything else' );
		ZEST_Rows_Note::run( array() );
		$this->assertCount( 1, $this->crm->notes( $this->lead ) );
	}
}
