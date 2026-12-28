<?php
/**
 * Copies of appointments in people's own calendars: the statements about them, on the tables a site really has. What the
 * providers are asked is tested in zorderz-apps/apps/scheduler/tests/test-own-calendar.php; here they never answer.
 *
 * @package Zorderz\Tests
 */

final class StatementsOwnCalendarTest extends ZDZ_Database_Case {

	private $sam;
	private $feed;

	public function set_up() {
		parent::set_up();
		update_option( 'zsch_connected_cals', 'yes' );
		update_option( 'zsch_conncal_config', array( 'google_client_id' => 'g' ) );
		update_option( 'zsch_google_secret', 's' );
		update_option( ZSCH_Writeback::FLAG_OPTION, 'yes' );
		add_filter( 'pre_http_request', array( $this, 'nobody_answers' ), 1, 3 );
		ZSCH_Writeback::flush();
		$this->sam  = $this->person( 'Sam Example', 'zdz_tech' );
		$this->feed = $this->calendar( $this->sam );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'nobody_answers' ), 1 );
		ZSCH_Writeback::flush();
		delete_transient( 'zsch_writeback_filled' );
		parent::tear_down();
	}

	public function nobody_answers() {
		return new WP_Error( 'http_request_failed', 'no line' );
	}

	private function calendar( int $uid ): int {
		$account = ZSCH_Connections::upsert_account( $uid, 'google', 'g-' . $uid, 'person@example.com', 'openid https://www.googleapis.com/auth/calendar.events', array( 'access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600 ) );
		$feed    = (int) ZSCH_Connections::enable_feed( $uid, $account, 'main', 'Main', '' );
		ZSCH_Connections::set_writeback_feed( $uid, $feed );
		return $feed;
	}

	private function visit( int $owner, int $in_days, array $more = array() ): int {
		static $n = 0;
		return $this->put( 'zsch_appointments', $more + array(
			'uid' => 'own-' . ( ++$n ) . '@example.com', 'title' => 'A visit', 'owner_user_id' => $owner, 'created_by' => $owner, 'status' => 'confirmed', 'time_zone' => 'UTC',
			'start_utc' => gmdate( 'Y-m-d 10:00:00', time() + $in_days * DAY_IN_SECONDS ), 'end_utc' => gmdate( 'Y-m-d 11:00:00', time() + $in_days * DAY_IN_SECONDS ),
			'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ),
		) );
	}

	private function states(): array {
		global $wpdb;
		return $wpdb->get_col( 'SELECT state FROM ' . self::t( 'zsch_writeback_map' ) . ' ORDER BY id' );
	}

	/** One copy a calendar, on a new site and on one brought up from an older version, whose key had no day in it. */
	public function test_the_key_has_the_day_of_a_series_in_it(): void {
		global $wpdb;
		foreach ( array_merge( array( $wpdb->prefix ), array_values( ZDZ_Test_Site::$old ) ) as $prefix ) {
			$key = array();
			foreach ( (array) $wpdb->get_results( "SHOW INDEX FROM `{$prefix}zsch_writeback_map`", ARRAY_A ) as $r ) {
				if ( 'idx_wb_copy' === $r['Key_name'] ) {
					$key[ (int) $r['Seq_in_index'] ] = $r['Column_name'];
					$this->assertSame( 0, (int) $r['Non_unique'] );
				}
			}
			ksort( $key );
			$this->assertSame( array( 'appointment_id', 'feed_id', 'occurrence' ), array_values( $key ), $prefix );
			$this->assertSame( 'writeback_detail', $wpdb->get_var( "SHOW COLUMNS FROM `{$prefix}zsch_calendar_feeds` LIKE 'writeback_detail'" ), $prefix );
		}
	}

	public function test_a_copy_is_asked_for_once_however_often_it_is_asked_for(): void {
		$id = $this->visit( $this->sam, 2 );
		ZSCH_Writeback::sync_appointment( $id );
		ZSCH_Writeback::sync_appointment( $id );
		$this->assertSame( array( 'pending' ), $this->states() );
		$this->assertSame( '1', $this->value( 'SELECT rev FROM ' . self::t( 'zsch_writeback_map' ) ), 'the second wish is counted' );
		$this->assertSame( array( $id => array( $this->sam => 'pending' ) ), ZSCH_Writeback::states_map( array( $id, 999 ) ) );
		$this->assertSame( array( 'pending', 'off' ), array( ZSCH_Participants::owner_state( $id ), ZSCH_Participants::owner_state( 999 ) ), 'the editor says it of whoever it belongs to' );
		$this->assertSame( 1, ZSCH_Writeback::status_for_user( $this->sam )['pending'] );

		global $wpdb;
		$wpdb->update( self::t( 'zsch_appointments' ), array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $id ) );
		ZSCH_Writeback::on_deleted( $id );
		$this->assertSame( array( 'cancelling' ), $this->states() );
		ZSCH_Writeback::after_reply();
		$this->assertSame( array(), $this->states(), 'it was never there, so nobody is asked and the row goes' );
	}

	public function test_a_request_that_gets_no_answer_waits_and_keeps_count(): void {
		ZSCH_Writeback::sync_appointment( $this->visit( $this->sam, 2 ) );
		ZSCH_Writeback::after_reply();
		global $wpdb;
		$row = $wpdb->get_row( 'SELECT * FROM ' . self::t( 'zsch_writeback_map' ) );
		$this->assertSame( array( 'pending', '1' ), array( $row->state, $row->attempts ) );
		$this->assertGreaterThan( gmdate( 'Y-m-d H:i:s' ), $row->next_attempt_at );
		$this->assertStringContainsString( 'http_request_failed', $row->last_error );
		ZSCH_Writeback::wake( (int) $this->value( 'SELECT account_id FROM ' . self::t( 'zsch_calendar_feeds' ) . ' WHERE id = %d', $this->feed ) );
		$this->assertNull( $this->value( 'SELECT next_attempt_at FROM ' . self::t( 'zsch_writeback_map' ) ), 'connected again: at once' );
	}

	public function test_a_deleted_entry_is_not_asked_for_again(): void {
		global $wpdb;
		$id = $this->visit( $this->sam, 2 );
		ZSCH_Writeback::sync_appointment( $id );
		$wpdb->update( self::t( 'zsch_writeback_map' ), array( 'state' => 'orphan' ), array( 'appointment_id' => $id ) );
		ZSCH_Writeback::on_updated( $id );
		$this->assertSame( array( 'orphan' ), $this->states() );
	}

	public function test_a_persons_own_choice_takes_only_what_they_own_and_are_not_on(): void {
		$other = $this->person( 'Riley Example', 'zdz_tech' );
		$mine  = $this->visit( $this->sam, 2 );
		$put   = $this->visit( $other, 3 );
		$this->put( 'zsch_participants', array( 'appointment_id' => $put, 'user_id' => $this->sam, 'added_at' => self::utc_now() ) );
		ZSCH_Writeback::sync_appointment( $mine );
		ZSCH_Writeback::sync_appointment( $put );
		$this->assertSame( array( 'pending', 'pending' ), $this->states() );
		$this->assertSame( array( 'cancelling' => 1 ), ZSCH_Writeback::set_own( $this->sam, false ) );
		$this->assertSame( array( 'cancelling', 'pending' ), $this->states() );
	}

	/** What is missing in the calendar, the wider of the two reads: a series is asked for day by day. */
	public function test_everything_to_come_is_asked_for_and_the_days_of_a_series(): void {
		$this->visit( $this->sam, 2 );
		$this->visit( $this->sam, -30 );
		$this->visit( $this->sam, 1, array( 'rrule' => 'FREQ=DAILY;COUNT=3', 'series_until_utc' => gmdate( 'Y-m-d 10:00:00', time() + 3 * DAY_IN_SECONDS ) ) );
		$this->assertSame( 4, ZSCH_Writeback::fill( $this->sam ) );
		$this->assertSame( 0, ZSCH_Writeback::fill( $this->sam ), 'and once' );
		$this->assertSame( '3', $this->value( 'SELECT COUNT(DISTINCT occurrence) FROM ' . self::t( 'zsch_writeback_map' ) . " WHERE occurrence <> ''" ) );
	}

	public function test_the_twice_a_day_look_and_the_switch(): void {
		global $wpdb;
		$row = array( 'feed_id' => $this->feed, 'target_user_id' => $this->sam );
		$this->put( 'zsch_writeback_map', $row + array( 'appointment_id' => 1, 'state' => 'error', 'attempts' => 6 ) );
		$this->put( 'zsch_writeback_map', $row + array( 'appointment_id' => 2, 'state' => 'synced', 'occurrence' => '2020-01-01 09:00:00' ) );
		$this->put( 'zsch_writeback_map', $row + array( 'appointment_id' => 3, 'state' => 'synced', 'external_event_id' => 'kept' ) );
		if ( ! ZDZ_DB_Watch::is_sqlite() ) { // the look at what is missing needs a server's own functions
			self::call( 'ZSCH_Writeback', 'fill_everybody' );
			$this->assertSame( array( 'pending', 'synced' ), $this->states(), 'one more try, and a day long past is off the list' );
		}
		$this->assertSame( array( 'kept' => true ), ZSCH_Writeback::ids_in_feed( $this->feed ) );
		$this->assertTrue( ZSCH_Writeback::is_own_writeback( array( 'id' => 'kept' ) ) );
		$this->assertFalse( ZSCH_Writeback::is_own_writeback( array( 'id' => 'theirs' ) ) );
		ZSCH_Writeback::catch_up();
		$this->assertNotContains( 'synced', $this->states() );
		$this->assertSame( array( $this->sam ), ZSCH_Connections::people_with_copies() );
	}

	public function test_a_calendar_that_is_forgotten_leaves_no_row(): void {
		$this->put( 'zsch_writeback_map', array( 'appointment_id' => 1, 'feed_id' => $this->feed, 'target_user_id' => $this->sam, 'state' => 'synced', 'external_event_id' => 'there', 'content_hash' => 'x' ) );
		$this->assertTrue( ZSCH_Connections::disable_feed( $this->sam, $this->feed ) );
		$this->assertSame( array(), $this->states() );
		$this->assertSame( 1, ZSCH_Writeback::left_behind(), 'nobody answered: the person is told that one is still there' );
	}

	private static function utc_now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}
}
