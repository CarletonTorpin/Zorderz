<?php
/**
 * Scheduler — free and busy by day, and the week by person.
 *
 *   - days() counts everything that keeps somebody busy (theirs, what they help on, a connected calendar, painted
 *     time), gives times only, and marks a whole day painted busy as a day off. The visit being moved is not counted.
 *   - A repeating appointment counts at each occurrence, a moved one at its new time, a cancelled one not at all.
 *   - The board shows a colleague's personal appointment as busy time, a linked visit by its street and town, and the
 *     shared device nothing about anybody's own calendar.
 *   - Work without a visit is listed only when an app answers for it; a suggested day set aside stays away until
 *     another day is suggested.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerWeekBoardTest extends ZSchBk_Case {

	private function busy_on( string $ymd, array $ids, int $exclude = 0 ): array {
		$res = ZSCH_Booking::days( self::ALEX, $ids, $ymd, 1, $exclude );
		$this->assertSame( $ymd, $res['days'][0]['date'] );
		return $res['days'][0]['busy'];
	}

	/* ── free and busy ─────────────────────────────────────────────────────── */

	public function test_the_days_offered_are_the_businesss_working_days(): void {
		$days = ZSCH_Booking::days( self::ALEX, array( self::SAM ), '2027-01-01', 6 )['days'];   // a Friday
		$this->assertSame( array( '2027-01-01', '2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08' ), array_column( $days, 'date' ) );
		$this->assertSame( 'Fri Jan 1', $days[0]['label'] );
		$GLOBALS['zdz_test_options']['zsch_visits'] = array( 'days' => array( 6, 7 ) );
		$this->assertSame( array( '2027-01-02', '2027-01-03', '2027-01-09' ), array_column( ZSCH_Booking::days( self::ALEX, array(), '2027-01-01', 3 )['days'], 'date' ) );
		$this->assertCount( 21, ZSCH_Booking::days( self::ALEX, array(), '', 500 )['days'], 'and never more than three weeks of them' );
	}

	public function test_one_day_asked_for_is_that_day_whichever_it_is(): void {
		$sat = '2027-01-02';
		$this->row( array( 'start' => "$sat 09:00:00", 'end' => "$sat 10:00:00" ) );
		$this->assertSame( array( array( 'start' => '09:00', 'end' => '10:00' ) ), $this->busy_on( $sat, array( self::SAM ) ), 'a Saturday somebody picked by its date' );
	}

	public function test_everything_that_keeps_somebody_busy_counts_and_nothing_says_what_it_is(): void {
		$d    = self::workday();
		$this->row( array( 'owner_user_id' => self::SAM, 'calendar_scope' => 'personal', 'title' => 'Private thing', 'start' => "$d 09:00:00", 'end' => "$d 10:00:00" ) );
		$help = $this->row( array( 'owner_user_id' => self::RILEY, 'title' => 'Riley\'s visit', 'start' => "$d 09:30:00", 'end' => "$d 11:00:00" ) );
		$this->put_on( $help, self::SAM );
		$this->row( array( 'owner_user_id' => self::RILEY, 'title' => 'Not his', 'start' => "$d 13:00:00", 'end' => "$d 14:00:00" ) );
		$this->row( array( 'owner_user_id' => self::SAM, 'busy_status' => 'free', 'start' => "$d 15:00:00", 'end' => "$d 16:00:00" ) );
		$this->row( array( 'owner_user_id' => self::SAM, 'status' => 'cancelled', 'start' => "$d 15:00:00", 'end' => "$d 16:00:00" ) );
		$this->db->insert( 'wp_zsch_availability', array( 'owner_user_id' => self::SAM, 'kind' => 'busy', 'start_utc' => self::utc( "$d 17:00:00" ), 'end_utc' => self::utc( "$d 18:00:00" ), 'is_all_day' => 0, 'time_zone' => self::ZONE, 'note' => 'Dentist', 'source' => 'manual' ) );
		$this->db->insert( 'wp_zsch_availability', array( 'owner_user_id' => self::SAM, 'kind' => 'open', 'start_utc' => self::utc( "$d 06:00:00" ), 'end_utc' => self::utc( "$d 07:00:00" ), 'is_all_day' => 0, 'time_zone' => self::ZONE, 'note' => '', 'source' => 'manual' ) );
		$this->assertSame( array( array( 'start' => '09:00', 'end' => '11:00' ), array( 'start' => '17:00', 'end' => '18:00' ) ), $this->busy_on( $d, array( self::SAM ) ) );
		$text = (string) json_encode( ZSCH_Booking::days( self::JORDAN, array( self::SAM ), $d, 1 ) );
		$this->assertStringNotContainsString( 'Private', $text );
		$this->assertStringNotContainsString( 'Dentist', $text );
		$this->assertSame( array( array( 'start' => '09:30', 'end' => '11:00' ), array( 'start' => '13:00', 'end' => '14:00' ) ), $this->busy_on( $d, array( self::RILEY ) ) );
		$this->assertSame( array( array( 'start' => '09:00', 'end' => '10:00' ), array( 'start' => '17:00', 'end' => '18:00' ) ), $this->busy_on( $d, array( self::SAM ), $help ), 'the visit being moved is not in its own way' );
	}

	public function test_a_whole_day_painted_busy_is_a_day_off(): void {
		$d = self::workday();
		$this->db->insert( 'wp_zsch_availability', array( 'owner_user_id' => self::SAM, 'kind' => 'busy', 'start_utc' => self::utc( "$d 00:00:00" ), 'end_utc' => self::utc( "$d 23:59:59" ), 'is_all_day' => 1, 'time_zone' => self::ZONE, 'note' => '', 'source' => 'manual' ) );
		$days = ZSCH_Booking::days( self::ALEX, array( self::SAM, self::RILEY ), $d, 2 )['days'];
		$this->assertTrue( $days[0]['off'] );
		$this->assertFalse( $days[1]['off'] );
		$this->assertFalse( ZSCH_Booking::days( self::ALEX, array( self::RILEY ), $d, 1 )['days'][0]['off'] );

		// The week says "Off" for it, and "Busy all day" for an appointment that takes the whole day.
		$this->row( array( 'owner_user_id' => self::RILEY, 'calendar_scope' => 'personal', 'is_all_day' => 1, 'start' => "$d 00:00:00", 'end' => "$d 23:59:59" ) );
		$busy = array_column( ZSCH_Booking::board( self::ALEX, $d, 1 )['busy'], null, 'user_id' );
		$this->assertTrue( $busy[ self::SAM ]['off'] );
		$this->assertSame( array( true, false ), array( $busy[ self::RILEY ]['all_day'], isset( $busy[ self::RILEY ]['off'] ) ) );
	}

	public function test_people_who_are_not_on_the_team_are_not_looked_up(): void {
		$d = self::workday();
		$this->row( array( 'owner_user_id' => self::CASEY, 'start' => "$d 09:00:00", 'end' => "$d 10:00:00" ) );
		$this->row( array( 'owner_user_id' => self::DEVICE, 'start' => "$d 09:00:00", 'end' => "$d 10:00:00" ) );
		$this->assertSame( array(), $this->busy_on( $d, array( self::CASEY, self::DEVICE, 999, 0, -1 ) ) );
	}

	public function test_a_repeating_appointment_is_busy_at_each_occurrence_and_a_moved_one_at_its_new_time(): void {
		$first = new DateTime( self::workday( 1 ) );
		$d1    = $first->format( 'Y-m-d' );
		$d8    = $first->modify( '+7 days' )->format( 'Y-m-d' );
		$d15   = $first->modify( '+7 days' )->format( 'Y-m-d' );
		$this->row( array( 'owner_user_id' => self::SAM, 'rrule' => 'FREQ=WEEKLY', 'uid' => 'weekly@app.example.com', 'start' => "$d1 09:00:00", 'end' => "$d1 10:00:00", 'exdate' => "$d15 09:00:00" ) );
		$moved = $this->row( array( 'owner_user_id' => self::SAM, 'uid' => 'moved@app.example.com', 'series_uid' => 'weekly@app.example.com', 'recurrence_id' => "$d8 09:00:00", 'start' => "$d8 13:00:00", 'end' => "$d8 14:00:00" ) );
		$this->assertSame( array( array( 'start' => '09:00', 'end' => '10:00' ) ), $this->busy_on( $d1, array( self::SAM ) ) );
		$this->assertSame( array( array( 'start' => '13:00', 'end' => '14:00' ) ), $this->busy_on( $d8, array( self::SAM ) ), 'at its new time only' );
		$this->assertSame( array(), $this->busy_on( $d15, array( self::SAM ) ), 'a cancelled occurrence is free' );
		$this->assertNotSame( 0, $moved );
	}

	public function test_somebody_taken_off_one_occurrence_is_free_then(): void {
		$first  = new DateTime( self::workday( 1 ) );
		$d1     = $first->format( 'Y-m-d' );
		$d8     = $first->modify( '+7 days' )->format( 'Y-m-d' );
		$master = $this->row( array( 'owner_user_id' => self::RILEY, 'rrule' => 'FREQ=WEEKLY', 'uid' => 'crew@app.example.com', 'start' => "$d1 09:00:00", 'end' => "$d1 10:00:00" ) );
		$this->put_on( $master, self::SAM );
		$this->row( array( 'owner_user_id' => self::RILEY, 'uid' => 'crew2@app.example.com', 'series_uid' => 'crew@app.example.com', 'recurrence_id' => "$d8 09:00:00", 'start' => "$d8 09:00:00", 'end' => "$d8 10:00:00" ) );
		$this->assertCount( 1, $this->busy_on( $d1, array( self::SAM ) ) );
		$this->assertSame( array(), $this->busy_on( $d8, array( self::SAM ) ) );
		$this->assertCount( 1, $this->busy_on( $d8, array( self::RILEY ) ) );
	}

	public function test_a_visit_over_midnight_is_cut_at_the_day(): void {
		$d = self::workday();
		$n = ( new DateTime( $d ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$this->row( array( 'owner_user_id' => self::SAM, 'start' => "$d 22:00:00", 'end' => "$n 02:00:00" ) );
		$GLOBALS['zdz_test_options']['zsch_visits'] = array( 'days' => array( 1, 2, 3, 4, 5, 6, 7 ) );
		$days = ZSCH_Booking::days( self::ALEX, array( self::SAM ), $d, 2 )['days'];
		$this->assertSame( array( array( 'start' => '22:00', 'end' => '24:00' ) ), $days[0]['busy'] );
		$this->assertSame( array( array( 'start' => '00:00', 'end' => '02:00' ) ), $days[1]['busy'] );
	}

	/* ── the board ─────────────────────────────────────────────────────────── */

	private function week_of( string $ymd ): array {
		return array( ( new DateTime( $ymd ) )->modify( '-1 day' )->format( 'Y-m-d' ), 3 );
	}

	private function board( int $uid, string $around ): array {
		list( $start, $days ) = $this->week_of( $around );
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZSCH_Booking::board( $uid, $start, $days );
	}

	public function test_a_week_starts_where_the_site_says_and_the_server_says_what_day_it_is(): void {
		$b = ZSCH_Booking::board( self::ALEX );
		$this->assertCount( 7, $b['days'] );
		$this->assertSame( '1', ( new DateTime( $b['start'] ) )->format( 'N' ), 'Monday' );
		$this->assertSame( ( new DateTime( 'today', new DateTimeZone( self::ZONE ) ) )->format( 'Y-m-d' ), $b['today'] );
		$this->assertContains( $b['today'], array_column( $b['days'], 'date' ) );
		$GLOBALS['zdz_test_options']['start_of_week'] = 0;
		$this->assertSame( '7', ( new DateTime( ZSCH_Booking::board( self::ALEX )['start'] ) )->format( 'N' ), 'Sunday' );
		$this->assertCount( 14, ZSCH_Booking::board( self::ALEX, '2027-01-04', 99 )['days'] );
	}

	public function test_the_board_names_a_linked_visit_by_its_place_and_shows_others_time_as_busy(): void {
		$d    = self::workday();
		$old  = $this->row( array( 'title' => 'Casey Example, panels', 'start' => "$d 08:00:00", 'end' => "$d 09:00:00", 'visit_kind' => 'install' ) );
		$this->linked[ self::PROJECT . '|install' ] = $old;
		$team = $this->row( array( 'owner_user_id' => self::RILEY, 'title' => 'Team meeting', 'start' => "$d 10:00:00", 'end' => "$d 11:00:00" ) );
		$this->put_on( $team, self::SAM );
		$this->row( array( 'owner_user_id' => self::RILEY, 'calendar_scope' => 'personal', 'title' => 'Private thing', 'start' => "$d 12:00:00", 'end' => "$d 13:00:00" ) );
		$this->row( array( 'owner_user_id' => self::JORDAN, 'calendar_scope' => 'personal', 'title' => 'My own', 'start' => "$d 12:00:00", 'end' => "$d 13:00:00" ) );

		$b      = $this->board( self::JORDAN, $d );
		$visits = array_column( $b['visits'], null, 'id' );
		$this->assertSame( '12 Sample Street, Springfield', $visits[ $old ]['title'] );
		$this->assertSame( array( self::PROJECT, 'P-1001', 'install' ), array( $visits[ $old ]['project_id'], $visits[ $old ]['project_code'], $visits[ $old ]['kind'] ) );
		$this->assertTrue( $visits[ $old ]['can_move'], 'the office may move a booked visit' );
		$this->assertSame( array( 'Team meeting', 'other', null, false ), array( $visits[ $team ]['title'], $visits[ $team ]['kind'], $visits[ $team ]['project_id'], $visits[ $team ]['can_move'] ) );
		$this->assertSame( array( self::RILEY, self::SAM ), $visits[ $team ]['crew'] );
		$this->assertContains( 'My own', array_column( $b['visits'], 'title' ) );
		$this->assertContains( array( 'user_id' => self::RILEY, 'date' => $d, 'start' => '12:00', 'end' => '13:00', 'all_day' => false ), $b['busy'] );
		$this->assertStringNotContainsString( 'Private thing', (string) json_encode( $b ) );
		$this->assertStringNotContainsString( 'Casey', (string) json_encode( $b['visits'] ) );
		$boss = $this->board( self::ALEX, $d );
		$this->assertStringNotContainsString( 'Private thing', (string) json_encode( $boss ), 'not to an administrator either' );
	}

	public function test_the_board_reads_well_when_nobody_answers_about_projects(): void {
		unset( $GLOBALS['zdz_test_filters']['zsch_board_appointment_projects'], $GLOBALS['zdz_test_filters']['zsch_booked_for_origin'] );
		$res = $this->book( self::JORDAN, array( 'crew' => array( self::SAM ) ) );
		$b   = $this->board( self::JORDAN, self::workday() );
		$v   = $b['visits'][0];
		$this->assertSame( '12 Sample Street, Springfield', $v['title'], 'the place, without the kind in front of it' );
		$this->assertSame( 'install', $v['kind'] );
		$this->assertNull( $v['project_id'] );
		$this->assertSame( self::PROJECT, $res['appointment']['project_id'], 'the sheet that booked it knew' );
		$this->assertNull( $b['needs_day'], 'nobody can say: nothing is claimed' );
		$this->assertSame( array(), $b['hints'] );
	}

	public function test_a_visit_of_somebody_without_the_schedule_keeps_a_row(): void {
		$d  = self::workday();
		$id = $this->row( array( 'owner_user_id' => self::CASEY, 'visit_kind' => 'install', 'title' => 'Install · 12 Sample Street, Springfield' ) );
		$b  = $this->board( self::ALEX, $d );
		$this->assertSame( array( $id ), array_column( $b['visits'], 'id' ) );
		$this->assertSame( 'Casey Example', array_column( $b['people'], 'name', 'user_id' )[ self::CASEY ] ?? '', 'or nobody would see it' );
		$this->assertArrayNotHasKey( self::CASEY, array_column( $this->board( self::ALEX, self::workday( 6 ) )['people'], 'name', 'user_id' ), 'and only in that week' );
	}

	public function test_a_visit_of_a_deleted_account_keeps_a_row_and_says_so(): void {
		$d = self::workday();
		$this->row( array( 'owner_user_id' => 987, 'title' => 'Install' ) );
		$p = array_column( $this->board( self::ALEX, $d )['people'], null, 'user_id' );
		$this->assertSame( 'Someone who left', $p[987]['name'] ?? '' );
		$this->assertTrue( $p[987]['gone'] ?? false, 'the screen keeps the words whole' );
		$this->assertArrayNotHasKey( 'gone', $p[ self::ALEX ] );
	}

	public function test_everybody_a_visit_names_has_a_row_and_who_has_no_schedule_any_more_is_marked(): void {
		$d    = self::workday();
		$led  = $this->row( array( 'owner_user_id' => self::CASEY, 'visit_kind' => 'install', 'title' => 'Install · 12 Sample Street, Springfield' ) );
		$this->put_on( $led, self::SAM );
		$help = $this->row( array( 'owner_user_id' => self::SAM, 'visit_kind' => 'install', 'title' => 'Install · 34 Sample Street, Northtown', 'start' => "$d 13:00:00", 'end' => "$d 14:00:00" ) );
		$this->put_on( $help, 987 );
		$this->row( array( 'owner_user_id' => self::CASEY, 'calendar_scope' => 'personal', 'title' => 'Private thing', 'start' => "$d 16:00:00", 'end' => "$d 17:00:00" ) );
		$b = $this->board( self::ALEX, $d );
		$p = array_column( $b['people'], null, 'user_id' );
		$this->assertTrue( $p[ self::CASEY ]['former'] ?? false, 'the lead of a visit a colleague still helps on is missed' );
		$this->assertTrue( $p[987]['former'] ?? false, 'and so is a helper who left' );
		$this->assertArrayNotHasKey( 'former', $p[ self::SAM ] );
		$this->assertSame( array_unique( array_column( $b['people'], 'user_id' ) ), array_column( $b['people'], 'user_id' ), 'one row each' );
		$this->assertNotContains( self::CASEY, array_column( $b['busy'], 'user_id' ), 'their own calendar is nobody\'s here any more' );
		$this->assertNotContains( 987, array_column( $b['busy'], 'user_id' ) );
	}

	public function test_the_shared_device_sees_visits_and_nothing_of_anyones_own(): void {
		$d = self::workday();
		$this->row( array( 'title' => 'Team meeting' ) );
		$this->row( array( 'calendar_scope' => 'personal', 'title' => 'Private thing', 'start' => "$d 12:00:00", 'end' => "$d 13:00:00" ) );
		$this->db->insert( 'wp_zsch_availability', array( 'owner_user_id' => self::SAM, 'kind' => 'busy', 'start_utc' => self::utc( "$d 17:00:00" ), 'end_utc' => self::utc( "$d 18:00:00" ), 'is_all_day' => 0, 'time_zone' => self::ZONE, 'note' => '', 'source' => 'manual' ) );
		$GLOBALS['zdz_test_filters']['zsch_board_needs_day'] = function () { return array( array( 'project_id' => self::PROJECT, 'street' => '12 Sample Street' ) ); };
		$b = $this->board( self::DEVICE, $d );
		$this->assertTrue( $b['read_only'] );
		$this->assertSame( array( false, false ), array( $b['can_book'], $b['can_book_others'] ) );
		$this->assertCount( 1, $b['visits'] );
		$this->assertFalse( $b['visits'][0]['can_move'] );
		$this->assertSame( array( array(), array(), array() ), array( $b['busy'], $b['hints'], $b['needs_day'] ) );
	}

	public function test_an_appointment_over_midnight_is_a_card_on_each_day(): void {
		$d = self::workday();
		$n = ( new DateTime( $d ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$id = $this->row( array( 'start' => "$d 20:00:00", 'end' => "$n 06:00:00" ) );
		$cards = array_values( array_filter( $this->board( self::ALEX, $d )['visits'], static function ( $v ) use ( $id ) { return $v['id'] === $id; } ) );
		$this->assertSame( array( array( $d, '20:00', '24:00' ), array( $n, '00:00', '06:00' ) ), array_map( static function ( $v ) { return array( $v['date'], $v['start'], $v['end'] ); }, $cards ) );
	}

	/* ── work without a visit ──────────────────────────────────────────────── */

	private function sold( array $hint ): void {
		$GLOBALS['zdz_test_filters']['zsch_board_needs_day'] = function ( $list ) use ( $hint ) {
			$list[] = array( 'project_id' => self::PROJECT, 'code' => 'P-1001', 'street' => '12 Sample Street', 'city' => 'Springfield', 'kind_label' => 'Panels', 'sold_on' => '2026-11-02', 'stage' => 'install', 'hint' => $hint );
			$list[] = array( 'project_id' => '../etc', 'street' => 'not an id' );
			$list[] = 'nonsense';
			return $list;
		};
	}

	public function test_a_suggested_day_shows_in_its_week_until_somebody_sets_it_aside(): void {
		$d = self::workday();
		$this->sold( array( 'date' => $d, 'time' => '9:00', 'assignee_user_id' => self::SAM, 'basis' => 'Written on the invoice' ) );
		$b = $this->board( self::JORDAN, $d );
		$this->assertCount( 1, $b['needs_day'] );
		$this->assertSame( array( self::PROJECT, 'Mon Nov 2', 'install' ), array( $b['needs_day'][0]['project_id'], $b['needs_day'][0]['sold_label'], $b['needs_day'][0]['stage'] ) );
		$this->assertSame( array( self::PROJECT, $d, '09:00', self::SAM ), array( $b['hints'][0]['project_id'], $b['hints'][0]['date'], $b['hints'][0]['start'], $b['hints'][0]['assignee_user_id'] ) );

		$this->assertFalse( ZSCH_Booking::dismiss_hint( self::SAM, self::PROJECT, $d )['success'], 'for everyone, so only somebody who books for others' );
		$this->assertFalse( ZSCH_Booking::dismiss_hint( self::JORDAN, '', $d )['success'] );
		$this->assertFalse( ZSCH_Booking::dismiss_hint( self::JORDAN, self::PROJECT, 'soon' )['success'] );
		$this->assertTrue( ZSCH_Booking::dismiss_hint( self::JORDAN, self::PROJECT, $d )['success'] );
		$b = $this->board( self::ALEX, $d );
		$this->assertSame( array(), $b['hints'] );
		$this->assertCount( 1, $b['needs_day'], 'the job still needs a day' );
		$next = ( new DateTime( $d ) )->modify( '+1 day' )->format( 'Y-m-d' );
		$this->sold( array( 'date' => $next ) );
		$this->assertSame( $next, $this->board( self::ALEX, $d )['hints'][0]['date'], 'another day is a new suggestion' );
	}

	/* ── free time for the sheet ───────────────────────────────────────────── */

	public function test_a_colleagues_visit_does_not_take_your_free_time(): void {
		$d = self::workday();
		for ( $i = 1; $i <= 20; $i++ ) {
			$day = self::workday( $i );
			$this->row( array( 'owner_user_id' => self::RILEY, 'start' => "$day 00:00:00", 'end' => "$day 23:00:00" ) );
		}
		$sam   = Zsch_Suggest::open_slots( self::ALEX, array( 'owner_id' => self::SAM, 'duration_min' => 120 ) );
		$riley = Zsch_Suggest::open_slots( self::ALEX, array( 'owner_id' => self::RILEY, 'duration_min' => 120 ) );
		$this->assertNotSame( array(), $sam );
		$this->assertLessThanOrEqual( ( new DateTime( $d ) )->modify( '+3 days' )->format( 'Y-m-d' ), substr( $sam[0]['start_local'], 0, 10 ) );
		foreach ( $riley as $slot ) {
			$this->assertSame( ( new DateTime( 'today', new DateTimeZone( self::ZONE ) ) )->format( 'Y-m-d' ), substr( $slot['start_local'], 0, 10 ), 'only what is left of today' );
		}
	}
}
