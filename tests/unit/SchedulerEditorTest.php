<?php
/**
 * Scheduler — what the appointment editor asks: who can be added and whether each is free at a time, who is on a new
 * appointment from the start, and whether the box for email invitations is there.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-editor.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/scheduler/includes/class-zsch-past-visits.php';

final class SchedulerEditorTest extends ZSchBk_Case {

	private static function when( string $time, int $n = 1 ): string {
		return self::workday( $n ) . ' ' . $time;
	}

	private static function states( array $rows ): array {
		return array_map( static function ( $r ) { return $r['state'] . ( isset( $r['start'] ) ? ' ' . $r['start'] . '-' . $r['end'] : '' ); }, $rows );
	}

	/* ── the time in the form ──────────────────────────────────────────────── */

	public function test_the_forms_two_fields_are_read_as_a_span_or_not_at_all(): void {
		$this->assertSame( array( '2026-03-10 09:00', '2026-03-10 10:30' ), ZSCH_Editor::span( '2026-03-10T09:00', '2026-03-10 10:30:00' ) );
		$this->assertSame( array( '2026-03-10 00:00', '2026-03-11 23:59' ), ZSCH_Editor::span( '2026-03-10', '2026-03-11' ), 'whole days' );
		foreach ( array( array( '2026-03-10T10:00', '2026-03-10T10:00' ), array( '2026-03-10T10:00', '2026-03-09T10:00' ), array( '', '2026-03-10' ), array( '2026-02-30', '2026-03-10' ), array( '2026-03-10T25:00', '2026-03-11' ), array( '2026-03-01', '2026-06-01' ), array( "2026-03-10' OR 1", '2026-03-11' ) ) as $bad ) {
			$this->assertNull( ZSCH_Editor::span( $bad[0], $bad[1] ), implode( ' to ', $bad ) );
		}
	}

	/* ── free or busy ──────────────────────────────────────────────────────── */

	public function test_each_person_is_free_or_busy_by_what_they_own_or_are_on(): void {
		$own = $this->row( array( 'calendar_scope' => 'personal', 'title' => 'Dentist' ) );                                   // Sam, 9 to 10, his own
		$on  = $this->row( array( 'owner_user_id' => self::ALEX, 'start' => self::when( '09:30:00' ), 'end' => self::when( '11:00:00' ) ) );
		$this->put_on( $on, self::RILEY );
		$this->row( array( 'owner_user_id' => self::JORDAN, 'busy_status' => 'free' ) );
		$ids = array( self::SAM, self::RILEY, self::JORDAN, self::ALEX );
		$got = ZSCH_Booking::free_at( $ids, self::when( '09:00' ), self::when( '10:00' ) );
		$this->assertSame( array( self::SAM => 'busy 09:00-10:00', self::RILEY => 'busy 09:30-11:00', self::JORDAN => 'free', self::ALEX => 'busy 09:30-11:00' ), self::states( $got ) );
		$this->assertStringNotContainsString( 'Dentist', (string) json_encode( $got ), 'when, never what' );
		$this->assertSame( array( self::SAM => 'free', self::RILEY => 'busy 09:30-11:00' ), self::states( ZSCH_Booking::free_at( array( self::SAM, self::RILEY ), self::when( '10:00' ), self::when( '11:00' ) ) ), 'one that ends as this begins is not in the way' );
		$this->assertSame( array( self::RILEY => 'free' ), self::states( ZSCH_Booking::free_at( array( self::RILEY ), self::when( '09:00' ), self::when( '10:00' ), $on ) ), 'the appointment being edited does not count against its own people' );
		$this->assertSame( 'free', ZSCH_Booking::free_at( array( self::SAM ), self::when( '09:00', 2 ), self::when( '10:00', 2 ) )[ self::SAM ]['state'], 'another day' );
		$this->assertGreaterThan( 0, $own );
		$this->assertSame( array(), ZSCH_Booking::free_at( array(), self::when( '09:00' ), self::when( '10:00' ) ) );
	}

	public function test_a_painted_day_is_a_day_off_and_painted_hours_are_busy(): void {
		foreach ( array( array( self::SAM, 1, '00:00:00', '23:59:59' ), array( self::RILEY, 0, '09:00:00', '12:00:00' ) ) as list( $uid, $whole, $a, $z ) ) {
			$this->db->insert( 'wp_zsch_availability', array( 'owner_user_id' => $uid, 'kind' => 'busy', 'start_utc' => self::utc( self::when( $a ) ), 'end_utc' => self::utc( self::when( $z ) ), 'is_all_day' => $whole, 'time_zone' => self::ZONE, 'note' => 'Away', 'source' => 'manual', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );
		}
		$this->row( array() ); // and Sam has a meeting on his day off
		$got = ZSCH_Booking::free_at( array( self::SAM, self::RILEY ), self::when( '09:00' ), self::when( '10:00' ) );
		$this->assertSame( array( self::SAM => 'off 00:00-24:00', self::RILEY => 'busy 09:00-12:00' ), self::states( $got ) );
		$this->assertSame( 'free', ZSCH_Booking::free_at( array( self::RILEY ), self::when( '13:00' ), self::when( '14:00' ) )[ self::RILEY ]['state'] );
	}

	public function test_the_picker_holds_whoever_may_be_added_by_name_and_never_the_shared_device(): void {
		$this->row( array() );
		$rows = ZSCH_Editor::people( self::JORDAN, self::when( '09:00' ), self::when( '10:00' ) );
		$ids  = array_column( $rows, 'user_id' );
		$this->assertNotContains( self::DEVICE, $ids );
		foreach ( $ids as $uid ) {
			$this->assertTrue( ZSCH_Participants::may_be_added( $uid ), "the door would take $uid" );
		}
		$names = array_column( $rows, 'name' );
		$sorted = $names;
		sort( $sorted );
		$this->assertSame( $sorted, $names );
		$by = array_column( $rows, null, 'user_id' );
		$this->assertSame( array( 'busy', 'free' ), array( $by[ self::SAM ]['state'], $by[ self::RILEY ]['state'] ) );
		$this->assertTrue( $by[ self::JORDAN ]['me'] );
		$this->assertNotSame( '', $by[ self::SAM ]['initials'] );
		$this->assertSame( '', array_column( ZSCH_Editor::people( self::JORDAN, 'soon', '' ), null, 'user_id' )[ self::SAM ]['state'], 'no time read: nobody is called free' );
	}

	/* ── on it from the start ──────────────────────────────────────────────── */

	public function test_the_people_picked_for_a_new_appointment_are_on_it_and_nobody_else_can_be_slipped_in(): void {
		$this->assertSame( array( 4, 3 ), ZSCH_Editor::ids( array( '4', 3, 4, 0, -1, 'x', array( 9 ) ) ) );
		$this->assertSame( array(), ZSCH_Editor::ids( '4,3' ) );
		$this->assertCount( ZSCH_Editor::MAX_PEOPLE, ZSCH_Editor::ids( range( 1, 200 ) ) );
		$res = ZSCH_Appointments::create( self::SAM, array( 'title' => 'Look at the job', 'start_local' => self::when( '13:00:00' ), 'end_local' => self::when( '14:00:00' ), 'time_zone' => self::ZONE ), array(),
			array( 'participant_user_ids' => ZSCH_Editor::ids( array( self::RILEY, self::DEVICE, self::SAM ) ) ) );
		$this->assertTrue( $res['success'] );
		$this->assertSame( array( self::RILEY ), $res['appointment']['participant_ids'], 'the shared device is nobody, and the owner is on it anyway' );
	}

	/* ── invite by email ───────────────────────────────────────────────────── */

	/** What the page then holds: tests/js/scheduler-editor.test.mjs. */
	public function test_the_box_for_email_invitations_is_there_until_the_business_takes_it_off(): void {
		$this->assertTrue( ZSCH_Editor::invites() );
		$GLOBALS['zdz_test_options'][ ZSCH_Editor::OPT_INVITES ] = 'no';
		$this->assertFalse( ZSCH_Editor::invites() );
	}

	public function test_a_pack_says_it_with_true_or_false(): void {
		$this->assertArrayHasKey( 'scheduler-appointments', ZSCH_Editor::pack_consumer( array() ) );
		foreach ( array( array( true, 'yes' ), array( false, 'no' ) ) as list( $say, $kept ) ) {
			$plan = ZSCH_Editor::plan_pack( array( 'appointments' => array( 'invite_by_email' => $say ) ) );
			$this->assertSame( array( array( ZSCH_Editor::OPT_INVITES, $kept ) ), array_map( static function ( $w ) { return array( $w['option'], $w['value'] ); }, $plan['writes'] ) );
			$this->assertSame( array(), $plan['refused'] );
		}
		foreach ( array( array( 'appointments' => array( 'invite_by_email' => 'maybe' ) ), array( 'appointments' => array( 'colour' => 'blue' ) ), array( 'appointments' => 'no' ) ) as $bad ) {
			$plan = ZSCH_Editor::plan_pack( $bad );
			$this->assertSame( array(), $plan['writes'] );
			$this->assertCount( 1, $plan['refused'] );
		}
	}

	public function test_a_pack_names_the_words_of_a_visit_that_is_not_the_work(): void {
		$plan = ZSCH_Editor::plan_pack( array( 'appointments' => array( 'look_words' => array( 'Estimate', 'Walk-through' ) ) ) );
		$this->assertSame( array( ZSCH_Past_Visits::OPT_LOOK, array( 'estimate', 'walk through' ) ), array( $plan['writes'][0]['option'], $plan['writes'][0]['value'] ) );
		foreach ( array( 'estimate', array(), array( 'x' ), array( 'quote', 'Quote' ) ) as $bad ) {
			$plan = ZSCH_Editor::plan_pack( array( 'appointments' => array( 'look_words' => $bad ) ) );
			$this->assertSame( array( 0, 1 ), array( count( $plan['writes'] ), count( $plan['refused'] ) ) );
		}
	}
}
