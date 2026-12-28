<?php
/**
 * Which note on a CRM lead is which (ZPREP_Notes): the block a job is cut from, the notes that go with it, and what an
 * app wrote as opposed to a person.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-match-doubles.php';

final class PrepNotesTest extends ZPrepMatch_Case {

	const T1 = '2026-12-01T10:00:00Z';
	const T2 = '2026-12-02T10:00:00Z';
	const T3 = '2026-12-03T10:00:00Z';

	/* ------------------------------------------------------------------ the block */

	public function test_with_no_added_block_the_first_measurement_block_is_the_base(): void {
		$first  = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ) );
		$second = self::block( '1002', array( array( 'Side panel', 5, '12x24' ) ) );
		$this->assertSame( $first, ZPREP_Notes::pick_block( array( 'Gate is on the left', $first, $second ) ) );
	}

	public function test_with_no_marked_note_a_size_in_brackets_decides_then_the_first_note(): void {
		$sized = 'Three panels [12" x 24"] please';
		$this->assertSame( $sized, ZPREP_Notes::pick_block( array( 'Call first', $sized ) ) );
		$this->assertSame( 'Call first', ZPREP_Notes::pick_block( array( 'Call first', 'And then come' ) ) );
		$this->assertSame( '', ZPREP_Notes::pick_block( array() ) );
		$this->assertTrue( ZPREP_Notes::reads_as_block( $sized ) );
		$this->assertFalse( ZPREP_Notes::reads_as_block( 'Call first' ) );
	}

	public function test_the_newest_measurements_added_are_the_base_in_whatever_order_the_notes_come(): void {
		$first = self::block( '1001', array( array( 'Side panel', 3 ) ) );
		$old   = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T1 ) );
		$new   = self::block( '1001', array( array( 'Side panel', 4, '12x24' ) ), array( 'added' => self::T2 ) );
		foreach ( array( array( $first, $old, $new ), array( $new, $old, $first ), array( $old, $new, $first ) ) as $notes ) {
			$this->assertSame( $new, ZPREP_Notes::pick_block( $notes ) );
		}
	}

	public function test_a_sized_block_of_a_later_estimate_takes_the_place_of_added_measurements(): void {
		$added = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T2 ) );
		$later = self::block( '1002', array( array( 'Side panel', 6, '12x24' ) ) );
		$this->assertSame( $later, ZPREP_Notes::pick_block( array( $added, $later ) ) );
		// An earlier estimate's does not, and neither does a later one that gives no size.
		$this->assertSame( $added, ZPREP_Notes::pick_block( array( self::block( '1000', array( array( 'Side panel', 6, '12x24' ) ) ), $added ) ) );
		$this->assertSame( $added, ZPREP_Notes::pick_block( array( self::block( '1002', array( array( 'Side panel', 6 ) ) ), $added ) ) );
	}

	public function test_a_sized_block_of_the_same_estimate_takes_its_place_only_when_written_after(): void {
		$added  = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T2 ) );
		$before = self::block( '1001', array( array( 'Side panel', 6, '12x24' ) ), array( 'written' => self::T1 ) );
		$after  = self::block( '1001', array( array( 'Side panel', 7, '12x24' ) ), array( 'written' => self::T3 ) );
		$silent = self::block( '1001', array( array( 'Side panel', 8, '12x24' ) ) );
		$this->assertSame( $added, ZPREP_Notes::pick_block( array( $before, $silent, $added ) ) );
		$this->assertSame( $after, ZPREP_Notes::pick_block( array( $before, $silent, $added, $after ) ) );
	}

	/* ------------------------------------------------------------------ the notes that go with it */

	public function test_an_added_block_leaves_out_the_same_estimates_earlier_notes_and_no_others(): void {
		$first  = self::block( '1001', array( array( 'Side panel', 3 ) ) );
		$old    = self::block( '1001', array( array( 'Side panel', 2, '12x24' ) ), array( 'added' => self::T1 ) );
		$base   = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T2 ) );
		$early  = self::saved_change( array( 'Side panel: quantity changed from 2 to 3' ), array( 'estimate' => '1001', 'written' => self::T1 ) );
		$late   = self::saved_change( array( 'Side panel: quantity changed from 3 to 4' ), array( 'estimate' => '1001', 'written' => self::T3 ) );
		$nameless = self::saved_change( array( 'Side panel: quantity changed from 3 to 5' ), array( 'saved' => self::T1 ) );
		$other  = self::saved_change( array( 'Side panel: quantity changed from 1 to 2' ), array( 'estimate' => '1002' ) );
		$person = "Gate code is in the office.\n";
		$notes  = array( $first, $old, $early, $base, $late, $nameless, $other, $person, "Zorderz Prep v2 \u{00B7} cut sheet" );

		$this->assertSame( $base, ZPREP_Notes::pick_block( $notes ) );
		$this->assertSame( array( $late, $nameless, $other, trim( $person ) ), ZPREP_Notes::adjustments( $notes ) );
	}

	public function test_without_an_added_block_every_other_note_goes_with_the_base_as_before(): void {
		$first  = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ) );
		$change = self::saved_change( array( 'Side panel: quantity changed from 3 to 4' ), array( 'estimate' => '1001' ) );
		$this->assertSame( array( $change, 'One more please' ), ZPREP_Notes::adjustments( array( $first, $change, ' One more please ', "\n" ) ) );
	}

	public function test_the_reader_is_given_exactly_the_base_and_those_notes(): void {
		$first = self::block( '1001', array( array( 'Side panel', 3 ) ) );
		$base  = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T2 ) );
		$crm   = self::crm();
		$this->assertSame( $base, $crm->build_parse_input( array( $first, $base ) ) );
		$with = $crm->build_parse_input( array( $first, $base, 'One more please' ) );
		$this->assertStringContainsString( trim( $base ), $with );
		$this->assertStringContainsString( "--- Adjustment note 1 ---\nOne more please", $with );
		$this->assertStringNotContainsString( 'Adjustment note 2', $with );
		$this->assertSame( array( 'One more please' ), $crm->adjustment_notes( array( $first, $base, 'One more please' ) ) );
	}

	/* ------------------------------------------------------------------ the lines a note is read by */

	public function test_the_estimate_line_needs_its_colon_and_stands_on_a_line_of_its_own(): void {
		$this->assertSame( '1001', ZPREP_Notes::estimate_number( "x\n  Estimate #: 1001\n" ) );
		$this->assertSame( '', ZPREP_Notes::estimate_number( 'Estimate #1001 - saved by AB' ) );
		$this->assertSame( '', ZPREP_Notes::estimate_number( 'Copied from Estimate #: 1001' ) );
		// A block a person laid out may only say the words.
		$this->assertSame( '1001', ZPREP_Notes::block_number( 'Estimate #1001, side panel [12 x 24] × 2' ) );
		$this->assertSame( '1002', ZPREP_Notes::block_number( "See estimate 1001\nEstimate #: 1002" ) );
	}

	public function test_times_are_read_from_their_own_lines_only(): void {
		$b = self::block( '1001', array( array( 'Side panel', 3, '12x24' ) ), array( 'added' => self::T1, 'written' => self::T3 ) );
		$this->assertSame( self::T1, ZPREP_Notes::added_at( $b ), 'words may follow the time' );
		$this->assertSame( self::T3, ZPREP_Notes::written_at( $b ) );
		$this->assertSame( strtotime( self::T3 ), ZPREP_Notes::measured_at( $b ) );
		$plain = self::block( '1001', array( array( 'Side panel, note written: ' . self::T3, 3, '12x24' ) ) );
		$this->assertSame( 0, ZPREP_Notes::measured_at( $plain ), 'the same words inside a description are not a stamp' );
		$this->assertSame( '', ZPREP_Notes::added_at( 'Measurements added: ' . self::T1 ), 'only an added block says when it was added' );

		$this->assertSame( strtotime( self::T2 ), ZPREP_Notes::changed_at( self::saved_change( array(), array( 'saved' => self::T2, 'written' => self::T3 ) ) ) );
		$this->assertSame( strtotime( self::T3 ), ZPREP_Notes::changed_at( self::saved_change( array(), array( 'written' => self::T3 ) ) ) );
		$this->assertSame( 0, ZPREP_Notes::changed_at( self::saved_change( array( 'Side panel: quantity changed from 3 to 4' ) ) ) );
	}

	public function test_the_block_estimates_writes_is_the_block_prep_reads(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-added-measurements.php';
		$note = ZEST_Added_Measurements::build_note(
			array( 'est_num' => '1001', 'customer_name' => 'Example Co', 'added_by' => 'AB', 'added_at' => self::T1 ),
			array( array( 'description' => 'Side panel', 'sub_description' => 'north wall', 'dimensions' => '12" x 24"', 'quantity' => 3 ) )
		);
		$this->assertTrue( ZPREP_Notes::is_added_block( $note ) );
		$this->assertTrue( ZPREP_Notes::has_measurements( $note ) );
		$this->assertTrue( ZPREP_Notes::is_estimates_note( $note ) );
		$this->assertSame( '1001', ZPREP_Notes::estimate_number( $note ) );
		$this->assertSame( self::T1, ZPREP_Notes::added_at( $note ) );
	}

	/* ------------------------------------------------------------------ an app's note, or a person's */

	public function test_what_an_app_writes_by_itself_is_not_a_persons_note(): void {
		$app = array(
			'a stage change'          => '[Zorderz Prep] Auto-promoted to "Ready": billing estimate #1001 is accepted. Trigger: billing-sync/list.',
			'a review request'        => "[Surveys] Excluded from survey\nReason: asked not to be\nRecorded: today",
			'a call, no words'        => "Contact log \u{00B7} Called, left a voicemail (Alex E., Dec 1, 2026 3:15 PM)\n\nRef: zdc-12-a",
			'a contact from Leads'    => 'Contacted by phone on December 1, 2026 at 2:05 PM UTC by Alex',
			'on the way'              => '-> Sam is on the way to Example Co.',
			'running late'            => '-> Sam is running late for Example Co - may need to reschedule.',
			'handed off'              => '-> Panels component handed off to Sam as separate lead #55 (internal; not billed separately).',
			'the hand-off itself'     => "* Panels handoff assigned to Sam.\nCustomer: Example Co\nQty: 3\nInternal work split, not reflected on the customer's billing document.",
			'work done'               => "* Panels work marked complete by Sam.\nCustomer: Example Co\n2 finish photos attached (location verified on-site).\nPhoto 1: https://example.com/p/1\nAwaiting originator close-out (internal; not billed separately).",
			'a remake'                => ZPREP_Remakes::note_body( array( 'reason_code' => 'other', 'reason_text' => 'cut short' ) ),
			'which side a tap is on'  => "Estimate #: 1001\n- Sink, white\n   Team: tap on the left",
			'a follow-up'             => "=== Estimates - FOLLOW-UP ===\nEstimate #1001 - Alex - 12/1/2026 3:15 PM\nReached the customer (phone).",
			'a cut plan'              => 'Zorderz Prep v2.7.1',
		);
		foreach ( $app as $what => $note ) {
			$this->assertTrue( ZPREP_Notes::is_app_note( $note ), $what );
			$this->assertFalse( ZPREP_Notes::is_persons_note( $note ), $what );
		}
		$this->assertFalse( ZPREP_Notes::is_persons_note( self::saved_change( array( 'Terms changed' ) ) ), 'a note of the Estimates app' );
		$this->assertFalse( ZPREP_Notes::is_persons_note( " \n" ), 'nothing at all' );
	}

	public function test_words_a_person_typed_make_it_a_persons_note(): void {
		$person = array(
			'plain words'             => 'Please make two of these in sand.',
			'words under a call'      => "Contact log \u{00B7} Called, talked with them (Alex E., Dec 1, 2026 3:15 PM)\n\nWants one more side panel.\n\nRef: zdc-12-r",
			'words under a contact'   => "Contacted by phone on December 1, 2026 at 2:05 PM UTC by Alex\n\nWants one more side panel.",
			'words in a hand-off'     => "* Panels handoff assigned to Sam.\nNotes: make it four\nInternal work split, not reflected on the customer's billing document.",
			'an arrow of their own'   => '-> add 2 side panels',
			'the app named lower down' => "Alex asked about this one.\nZDZ Measurements - see below",
			'measurements in words'   => "2 measurement row(s) added to estimate 1001:\nSide panel 12 x 24",
		);
		foreach ( $person as $what => $note ) {
			$this->assertTrue( ZPREP_Notes::is_persons_note( $note ), $what );
		}
	}

	public function test_a_business_can_name_more_notes_its_apps_write(): void {
		$note = 'BOARD: moved to Friday';
		$this->assertTrue( ZPREP_Notes::is_persons_note( $note ) );
		$GLOBALS['zdz_test_filters']['zprep_app_note_patterns'] = static function ( $p ) { return array_merge( $p, array( '/\ABOARD: /', '/broken(/' ) ); };
		$this->assertFalse( ZPREP_Notes::is_persons_note( $note ) );
		$this->assertTrue( ZPREP_Notes::is_persons_note( 'Please make two.' ), 'a pattern that does not compile matches nothing' );
	}
}
