<?php
/**
 * Scheduler: what a change made in Outlook may change here, when the company's sync reads a mailbox.
 *
 *   - Whose appointment it is, and who sees it, are never Outlook's to say.
 *   - Of a visit made here for the team, Outlook holds a copy: it says when, where, and that it is off. The title, the
 *     notes, and busy or free stay as they were made here.
 *   - An appointment that came from Outlook stays Outlook's in all of them, and so does a private one made here.
 *   - Outlook sends the first 255 characters of the notes. Longer notes that begin with them are the same notes and stay
 *     whole, and are not sent back until somebody changes them here.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerOutlookPullTest extends ZSchBk_Case {

	/** The sweep reads one event of a person's mailbox, on 1 March 2027, 3 to 4 PM UTC unless $ev says otherwise. */
	private function pull( int $id, array $ev = array(), int $owner = self::SAM ): array {
		if ( ! $this->db->get_var( "SELECT id FROM wp_zsch_graph_map WHERE appointment_id = {$id}" ) ) {
			$this->db->insert( 'wp_zsch_graph_map', array( 'appointment_id' => $id, 'graph_user' => 'user@example.com', 'graph_event_id' => 'ev-' . $id ) );
		}
		ZSCH_Appointments::reconcile_from_graph( $owner, 'user@example.com', array( $ev + array(
			'id' => 'ev-' . $id, 'subject' => 'Changed in Outlook', 'bodyPreview' => 'Written in Outlook', 'location' => array( 'displayName' => '34 Sample Street, Northtown' ), 'showAs' => 'free', 'lastModifiedDateTime' => '2099-01-01T00:00:00Z',
			'start' => array( 'dateTime' => '2027-03-01T15:00:00', 'timeZone' => 'UTC' ), 'end' => array( 'dateTime' => '2027-03-01T16:30:00', 'timeZone' => 'UTC' ),
		) ) );
		return $this->raw( $id );
	}

	private function made( array $over = array() ): int {
		return $this->row( $over + array( 'title' => 'Install · 12 Sample Street, Springfield', 'body' => 'Bring the ladder', 'location' => '12 Sample Street, Springfield', 'busy_status' => 'busy', 'status' => 'confirmed', 'visit_kind' => 'install', 'duration' => 'PT1H' ) );
	}

	private static function some( array $row, string ...$keys ): array {
		return array_map( static function ( $k ) use ( $row ) { return (string) $row[ $k ]; }, $keys );
	}

	public function test_a_team_visit_takes_the_time_and_the_place_and_nothing_else(): void {
		$row = $this->pull( $this->made() );
		$this->assertSame( array( '2027-03-01 15:00:00', '2027-03-01 16:30:00', 'PT1H30M', '34 Sample Street, Northtown' ), self::some( $row, 'start_utc', 'end_utc', 'duration', 'location' ) );
		$this->assertSame( array( 'Install · 12 Sample Street, Springfield', 'Bring the ladder', 'busy', 'shared', (string) self::SAM ), self::some( $row, 'title', 'body', 'busy_status', 'calendar_scope', 'owner_user_id' ) );
	}

	public function test_a_copy_that_names_no_place_leaves_the_place(): void {
		$this->assertSame( '12 Sample Street, Springfield', $this->pull( $this->made(), array( 'location' => array( 'displayName' => '' ) ) )['location'], 'whoever goes there drives by it' );
		$own = $this->made( array( 'calendar_scope' => 'personal', 'visit_kind' => '' ) );
		$this->assertSame( '', $this->pull( $own, array( 'location' => array( 'displayName' => '' ) ) )['location'], 'on a private one it was taken out there' );
	}

	public function test_a_team_meeting_made_here_is_a_team_visit_too_and_one_from_outlook_is_not(): void {
		$here = $this->pull( $this->made( array( 'visit_kind' => '', 'title' => 'Team meeting' ) ) );
		$this->assertSame( array( 'Team meeting', 'Bring the ladder', 'busy' ), self::some( $here, 'title', 'body', 'busy_status' ) );
		$there = $this->pull( $this->made( array( 'visit_kind' => '', 'title' => 'Team meeting', 'created_by' => 0 ) ) );
		$this->assertSame( array( 'Changed in Outlook', 'Written in Outlook', 'free', 'shared' ), self::some( $there, 'title', 'body', 'busy_status', 'calendar_scope' ), 'but still for everybody, if somebody here made it so' );
	}

	public function test_a_private_appointment_follows_outlook_in_all_but_whose_it_is(): void {
		$row = $this->pull( $this->made( array( 'calendar_scope' => 'personal', 'visit_kind' => '', 'title' => 'Dentist' ) ) );
		$this->assertSame( array( 'Changed in Outlook', 'Written in Outlook', 'free', 'personal', (string) self::SAM ), self::some( $row, 'title', 'body', 'busy_status', 'calendar_scope', 'owner_user_id' ) );
	}

	public function test_a_mailbox_never_takes_an_appointment_from_its_owner(): void {
		foreach ( array( array(), array( 'calendar_scope' => 'personal', 'visit_kind' => '' ), array( 'created_by' => 0 ) ) as $kind ) {
			$row = $this->pull( $this->made( $kind + array( 'owner_user_id' => self::RILEY ) ), array(), self::SAM );
			$this->assertSame( (string) self::RILEY, $row['owner_user_id'], 'a copy left behind in a colleague\'s mailbox' );
		}
	}

	public function test_what_is_cancelled_in_outlook_is_cancelled_here(): void {
		$this->assertNotNull( $this->pull( $this->made(), array( 'isCancelled' => true ) )['deleted_at'] );
	}

	public function test_long_notes_stay_whole(): void {
		$long = "Gate code 4711.\nThe dog is friendly.  " . str_repeat( 'Second floor, last door on the left. ', 12 );
		$own  = $this->made( array( 'calendar_scope' => 'personal', 'visit_kind' => '', 'body' => trim( $long ) ) );
		$cut  = mb_substr( str_replace( array( "\n", '  ' ), array( "\r\n", ' ' ), $long ), 0, 255 );
		$row  = $this->pull( $own, array( 'bodyPreview' => $cut ) );
		$this->assertSame( trim( $long ), $row['body'], 'Outlook sent the first 255 characters of them' );
		$map = $this->db->get_row( "SELECT * FROM wp_zsch_graph_map WHERE appointment_id = {$own}", ARRAY_A );
		$this->assertFalse( ZSCH_Appointments::body_is_ours( $row['body'], $map['pulled_body_hash'] ), 'what somebody added there after that is not written over' );
		$this->assertTrue( ZSCH_Appointments::body_is_ours( $row['body'] . ' And ring twice.', $map['pulled_body_hash'] ), 'until they are changed here' );
		$this->assertSame( trim( $long ), $this->pull( $own, array( 'bodyPreview' => $cut ) )['body'], 'and the next sweep leaves them, too' );
	}

	public function test_notes_that_were_shortened_or_changed_in_outlook_are_taken(): void {
		$long = str_repeat( 'Second floor, last door on the left. ', 12 );
		$own  = array( 'calendar_scope' => 'personal', 'visit_kind' => '', 'body' => $long );
		$this->assertSame( 'Second floor, last door', $this->pull( $this->made( $own ), array( 'bodyPreview' => 'Second floor, last door' ) )['body'], 'a short one is all there is' );
		$other = mb_substr( 'First floor. ' . $long, 0, 255 );
		$this->assertSame( trim( $other ), $this->pull( $this->made( $own ), array( 'bodyPreview' => $other ) )['body'] );
		$from = $this->made( array( 'created_by' => 0, 'visit_kind' => '', 'calendar_scope' => 'personal', 'body' => $other ) );
		$this->assertSame( trim( $other ), $this->pull( $from, array( 'bodyPreview' => $other ) )['body'] );
		$map = $this->db->get_row( "SELECT * FROM wp_zsch_graph_map WHERE appointment_id = {$from}", ARRAY_A );
		$this->assertFalse( ZSCH_Appointments::body_is_ours( trim( $other ), $map['pulled_body_hash'] ), 'a preview of its own text is never sent back to Outlook' );
	}

	public function test_our_notes_on_a_team_visit_are_still_ours_to_send(): void {
		$id = $this->made();
		$this->pull( $id );
		$map = $this->db->get_row( "SELECT * FROM wp_zsch_graph_map WHERE appointment_id = {$id}", ARRAY_A );
		$this->assertTrue( ZSCH_Appointments::body_is_ours( 'Bring the ladder', $map['pulled_body_hash'] ) );
	}

	public function test_the_change_log_says_what_the_sync_changed_and_no_more(): void {
		$id = $this->made();
		$this->pull( $id );
		$this->assertEqualsCanonicalizing( array( 'start_utc', 'end_utc', 'duration', 'location' ), $this->db->get_col( "SELECT field FROM wp_zsch_change_log WHERE appointment_id = {$id}" ) );
	}
}
