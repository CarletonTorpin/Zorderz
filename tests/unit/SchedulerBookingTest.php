<?php
/**
 * Scheduler — booking a visit: who may, what the sheet offers, and what is written.
 *
 *   - Anybody who can write books for themselves; an administrator and anyone who may hand out jobs books for the
 *     whole team; the shared device books nobody and cannot be booked. One sentence for "no such person" and "not
 *     yours to book".
 *   - A booked visit belongs to the person who is going, not to the one who pressed Book, and its helpers are on it.
 *   - What the visit is for and where it is come from the sheet's token, never from the request; the token is spent
 *     only by a booking that succeeded; a press sent again answers with the visit the first one made.
 *   - One visit per Project and kind: a second sheet is refused, and two presses at once cannot both book.
 *   - A move keeps the lead and changes the helpers; whoever may book for the lead may move or cancel a BOOKED visit,
 *     and nobody else's meeting.
 *   - The words on the calendar are the business's; a customer's name is never among them.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerBookingTest extends ZSchBk_Case {

	/* ── who may book for whom ─────────────────────────────────────────────── */

	public function test_who_may_book_for_whom(): void {
		foreach ( array( self::ALEX, self::JORDAN ) as $uid ) {
			$this->assertTrue( ZSCH_Booking::is_booker( $uid ), "user $uid books for others" );
			$this->assertTrue( ZSCH_Booking::may_book_for( $uid, self::SAM ) );
		}
		$this->assertFalse( ZSCH_Booking::is_booker( self::SAM ), 'a field tech books for himself only' );
		$this->assertTrue( ZSCH_Booking::may_book_for( self::SAM, self::SAM ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::SAM, self::RILEY ) );
		$this->assertFalse( ZSCH_Booking::is_booker( self::DEVICE ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::DEVICE, self::DEVICE ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::ALEX, self::DEVICE ), 'a device is not a person to send' );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::ALEX, self::CASEY ), 'nor is somebody without the Schedule' );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::ALEX, 999 ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( 0, self::SAM ) );
	}

	public function test_a_site_may_widen_who_books_but_never_to_the_shared_device_or_a_stranger(): void {
		$GLOBALS['zdz_test_filters']['zsch_is_booker'] = static function () { return true; };
		$this->assertTrue( ZSCH_Booking::is_booker( self::SAM ) );
		$this->assertFalse( ZSCH_Booking::is_booker( self::DEVICE ) );
		$GLOBALS['zdz_test_filters']['zsch_may_book_for'] = static function () { return true; };
		$this->assertTrue( ZSCH_Booking::may_book_for( self::SAM, self::RILEY ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::DEVICE, self::SAM ) );
		$this->assertFalse( ZSCH_Booking::may_book_for( self::SAM, self::CASEY ) );
		$GLOBALS['zdz_test_filters']['zsch_may_book_for'] = static function () { return false; };
		$this->assertFalse( ZSCH_Booking::may_book_for( self::ALEX, self::SAM ), 'or narrow it' );
	}

	/* ── the sheet ─────────────────────────────────────────────────────────── */

	public function test_the_sheet_offers_the_job_the_people_and_a_free_time(): void {
		$o = $this->sheet( self::JORDAN );
		$this->assertTrue( $o['success'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $o['token'] );
		$this->assertSame( 'install', $o['kind'] );
		$this->assertSame( array( 'ns' => 'project', 'ref_id' => self::PROJECT ), $o['origin'], 'the id is a string, as it came' );
		$this->assertSame( '12 Sample Street', $o['place']['street'] );
		$this->assertSame( 'Springfield', $o['place']['city'] );
		$this->assertSame( 120, $o['duration_min'] );
		$this->assertSame( array( self::SAM ), $o['crew_default'], 'the person the job names' );
		$this->assertTrue( $o['can_book_others'] );
		$this->assertNull( $o['hint'] );
		$this->assertNull( $o['booked'] );
		$ids = array_column( $o['people'], 'user_id' );
		$this->assertNotContains( self::DEVICE, $ids );
		$this->assertNotContains( self::CASEY, $ids );
		$this->assertSame( array( self::RILEY, self::SAM ), array_slice( $ids, 0, 2 ), 'installers first, then by name' );
		$this->assertSame( array( true, true, false ), array_slice( array_column( $o['people'], 'installs' ), 0, 3 ) );
		$free = new DateTime( $o['suggested']['date'] . ' ' . $o['suggested']['start'], new DateTimeZone( self::ZONE ) );
		$this->assertGreaterThanOrEqual( time() - 60, $free->getTimestamp(), 'never a time that has gone' );
		$this->assertLessThanOrEqual( 5, (int) $free->format( 'N' ), 'on a working day' );
		$this->assertSame( $free->modify( '+120 minutes' )->format( 'H:i' ), $o['suggested']['end'] );
		$this->assertStringNotContainsString( 'Casey', (string) json_encode( $o ), 'no customer name reaches the page' );
	}

	public function test_a_visit_before_the_sale_starts_with_the_person_booking(): void {
		$o = $this->sheet( self::JORDAN, self::QUOTE );
		$this->assertSame( 'visit', $o['kind'] );
		$this->assertSame( array( self::JORDAN ), $o['crew_default'] );
	}

	public function test_an_install_with_nobody_named_asks_unless_the_booker_installs(): void {
		$this->projects[ self::PROJECT ]['owner'] = 0;
		$this->assertSame( array(), $this->sheet( self::JORDAN )['crew_default'], 'an empty crew is honest' );
		$this->assertSame( array( self::SAM ), $this->sheet( self::SAM )['crew_default'] );
	}

	public function test_a_suggested_day_fills_the_sheet_and_books_nothing(): void {
		$day = self::workday( 3 );
		$this->projects[ self::PROJECT ]['prefill']   = array( 'start_local' => $day . ' 09:30:00', 'end_local' => $day . ' 11:30:00' );
		$this->projects[ self::PROJECT ]['installer'] = self::RILEY;
		$this->projects[ self::PROJECT ]['facts']     = array( array( 'label' => 'Basis', 'value' => 'Written on the invoice' ) );
		$h = $this->sheet( self::JORDAN )['hint'];
		$this->assertSame( array( 'date' => $day, 'start' => '09:30', 'end' => '11:30', 'assignee_user_id' => self::RILEY, 'basis' => 'Written on the invoice' ), $h );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
	}

	public function test_a_job_somebody_may_not_open_answers_with_one_sentence_and_keeps_nothing(): void {
		$none = $this->sheet( self::SAM, '01J8ZQ4T7M0000000000000009' );
		$this->projects[ self::PROJECT ]['closed_to'] = array( self::SAM );
		$shut = $this->sheet( self::SAM );
		$this->assertFalse( $none['success'] );
		$this->assertSame( $none, $shut, 'no such job and not yours are one answer' );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'] );
		$this->assertFalse( ZSCH_Booking::options( self::SAM, 'project', 'x y; DROP' )['success'] );
		$this->assertFalse( ZSCH_Booking::options( self::DEVICE, 'project', self::PROJECT )['success'], 'the shared device books nothing' );
	}

	/* ── what is written ───────────────────────────────────────────────────── */

	public function test_a_booked_visit_is_the_installers_with_its_helpers_on_it(): void {
		$res = $this->book( self::JORDAN, array( 'crew' => array( self::SAM, self::RILEY ), 'note' => 'Gate on the left' ) );
		$this->assertTrue( $res['success'], (string) ( $res['error'] ?? '' ) );
		$row = $this->raw( $res['appointment']['id'] );
		$this->assertSame( (string) self::SAM, $row['owner_user_id'], 'the person going, not the one who pressed Book' );
		$this->assertSame( (string) self::JORDAN, $row['created_by'] );
		$this->assertSame( 'shared', $row['calendar_scope'] );
		$this->assertSame( 'install', $row['visit_kind'] );
		$this->assertSame( '0', $row['pv_test'] );
		$this->assertSame( self::utc( self::workday() . ' 14:00:00' ), $row['start_utc'] );
		$this->assertSame( self::utc( self::workday() . ' 16:00:00' ), $row['end_utc'] );
		$this->assertSame( 'Install · 12 Sample Street, Springfield', $row['title'] );
		$this->assertSame( '12 Sample Street, Springfield, NY 10001', $row['location'], 'the full address stays where it is navigated from' );
		$this->assertStringContainsString( 'P-1001', $row['body'] );
		$this->assertStringContainsString( 'Gate on the left', $row['body'] );
		$this->assertStringNotContainsString( 'Casey', $row['title'] . $row['body'] . $row['location'], 'never the customer' );
		$this->assertSame( array( self::RILEY ), ZSCH_Participants::participant_ids( (int) $row['id'] ) );
		$this->assertStringContainsString( '2 to 4 PM', $res['line'] );
		$this->assertStringEndsWith( '· SE, RE', $res['line'], 'the lead first' );
		$this->assertSame( self::PROJECT, $res['appointment']['project_id'] );
	}

	public function test_what_and_where_come_from_the_sheet_never_from_the_request(): void {
		$o   = $this->sheet( self::JORDAN );
		$res = ZSCH_Booking::book( self::JORDAN, array(
			'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ),
			'title' => 'Something else', 'location' => 'Elsewhere', 'visit_kind' => 'visit', 'pv_test' => self::PV, 'origin' => array( 'ns' => 'project', 'ref_id' => self::QUOTE ),
		) );
		$row = $this->raw( $res['appointment']['id'] );
		$this->assertSame( array( 'Install · 12 Sample Street, Springfield', 'install', '0' ), array( $row['title'], $row['visit_kind'], $row['pv_test'] ) );
		$this->assertFalse( ZSCH_Booking::book( self::JORDAN, array( 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ) ) )['success'], 'no sheet, no visit' );
	}

	public function test_another_persons_sheet_is_not_yours_to_press(): void {
		$o   = $this->sheet( self::JORDAN );
		$res = ZSCH_Booking::book( self::SAM, array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ) ) );
		$this->assertFalse( $res['success'] );
		$this->assertStringContainsString( 'expired', $res['error'] );
		$this->assertTrue( ZSCH_Booking::book( self::JORDAN, array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ) ) )['success'], 'and it was not spent' );
	}

	public function test_a_press_sent_again_answers_with_the_first_visit(): void {
		$o  = $this->sheet( self::JORDAN );
		$in = array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ), 'client_request_id' => 'press-0001-aaaa' );
		$a  = ZSCH_Booking::book( self::JORDAN, $in );
		$b  = ZSCH_Booking::book( self::JORDAN, $in );
		$this->assertTrue( $a['success'] && $b['success'] );
		$this->assertTrue( $b['replayed'] );
		$this->assertSame( $a['appointment']['id'], $b['appointment']['id'] );
		$this->assertSame( '1', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
		$other = ZSCH_Booking::book( self::ALEX, array( 'token' => '' ) + $in );
		$this->assertFalse( $other['success'], 'somebody else with the same key gets nothing' );
	}

	public function test_a_refused_press_leaves_the_sheet_good(): void {
		$o  = $this->sheet( self::JORDAN );
		$in = array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '16:00', 'end' => '14:00', 'crew' => array( self::SAM ) );
		$this->assertSame( 'The end has to be after the start.', ZSCH_Booking::book( self::JORDAN, $in )['error'] );
		$this->assertTrue( ZSCH_Booking::book( self::JORDAN, array( 'end' => '18:00' ) + $in )['success'], 'corrected and pressed again' );
		$this->assertStringContainsString( 'expired', ZSCH_Booking::book( self::JORDAN, array( 'end' => '18:00' ) + $in )['error'], 'once booked, it is spent' );
	}

	/** @dataProvider bad_times */
	public function test_a_day_or_a_time_that_is_wrong_says_which( array $in, string $says ): void {
		$res = $this->book( self::JORDAN, $in + array( 'crew' => array( self::SAM ) ) );
		$this->assertFalse( $res['success'] );
		$this->assertStringContainsString( $says, $res['error'] );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
	}

	public function bad_times(): array {
		return array(
			'no day'        => array( array( 'date' => '' ), 'Pick a day' ),
			'not a day'     => array( array( 'date' => '2026-02-30' ), 'Pick a day' ),
			'a past day'    => array( array( 'date' => '2020-01-06' ), 'has passed' ),
			'years ahead'   => array( array( 'date' => '2099-01-05' ), 'too far ahead' ),
			'no start'      => array( array( 'start' => 'noon' ), 'Pick a start time' ),
			'no end'        => array( array( 'end' => '' ), 'Pick an end time' ),
			'too early'     => array( array( 'start' => '05:30' ), 'Times run from 6 AM to 7 PM, every 30 minutes' ),
			'too late'      => array( array( 'end' => '19:30' ), 'Times run from' ),
			'off the grid'  => array( array( 'start' => '14:10' ), 'every 30 minutes' ),
			'the same time' => array( array( 'start' => '14:00', 'end' => '14:00' ), 'after the start' ),
			'an array'      => array( array( 'date' => array( 'x' ) ), 'Pick a day' ),
		);
	}

	public function test_people_who_may_not_be_sent_get_one_sentence(): void {
		$this->assertSame( 'Choose who is going.', $this->book( self::JORDAN, array( 'crew' => array() ) )['error'] );
		$say = ZSCH_Booking::not_that_person();
		foreach ( array( array( 999 ), array( self::DEVICE ), array( self::CASEY ), array( self::SAM, self::DEVICE ), array( self::SAM, 999 ) ) as $crew ) {
			$this->assertSame( $say, $this->book( self::JORDAN, array( 'crew' => $crew ) )['error'], json_encode( $crew ) );
		}
		$this->assertSame( $say, $this->book( self::SAM, array( 'crew' => array( self::RILEY ) ) )['error'], 'a tech books his own visits' );
		$this->assertTrue( $this->book( self::SAM, array( 'crew' => array( self::SAM, self::RILEY ) ) )['success'], 'and may bring somebody along' );
	}

	/* ── one visit per Project and kind ────────────────────────────────────── */

	public function test_a_second_sheet_for_the_same_job_is_refused_and_names_the_first(): void {
		$two = $this->sheet( self::ALEX );
		$one = $this->book( self::JORDAN, array( 'crew' => array( self::SAM ) ) );
		$this->linked[ self::PROJECT . '|install' ] = $one['appointment']['id'];
		$GLOBALS['zdz_test_current_user']            = self::ALEX;
		$res = ZSCH_Booking::book( self::ALEX, array( 'token' => $two['token'], 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::RILEY ) ) );
		$this->assertFalse( $res['success'] );
		$this->assertStringContainsString( 'already has a visit booked for ' . ZSCH_Visits::day_label( self::workday() ) . ', 2 to 4 PM', $res['error'] );
		$this->assertSame( '1', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
	}

	public function test_a_second_visit_is_refused_even_when_only_the_composer_knows(): void {
		unset( $GLOBALS['zdz_test_filters']['zsch_booked_for_origin'], $GLOBALS['zdz_test_filters']['zsch_board_appointment_projects'] );
		$two = $this->sheet( self::ALEX );
		$one = $this->book( self::JORDAN, array( 'crew' => array( self::SAM ) ) );
		$this->linked[ self::PROJECT . '|install' ] = $one['appointment']['id'];
		$res = ZSCH_Booking::book( self::ALEX, array( 'token' => $two['token'], 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::RILEY ) ) );
		$this->assertStringContainsString( 'already has a visit booked', $res['error'] );
		$again = $this->sheet( self::ALEX );
		$this->assertSame( $one['appointment']['id'], $again['booked']['appt_id'], 'and Book opens that visit to move it' );
	}

	public function test_a_job_closed_to_somebody_since_the_sheet_opened_is_not_booked(): void {
		$o = $this->sheet( self::SAM );
		$this->projects[ self::PROJECT ]['closed_to'] = array( self::SAM );
		$res = ZSCH_Booking::book( self::SAM, array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ) ) );
		$this->assertSame( 'That is not available on your account.', $res['error'] );
	}

	public function test_two_presses_at_once_cannot_both_book(): void {
		$o    = $this->sheet( self::JORDAN );
		$name = 'zsch_book_' . md5( 'wp_' . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|project|' . self::PROJECT . '|install' );
		$this->db->locks[ $name ] = 'somebody else';
		$in  = array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::SAM ) );
		$res = ZSCH_Booking::book( self::JORDAN, $in );
		$this->assertStringContainsString( 'Someone else is booking this job right now', $res['error'] );
		unset( $this->db->locks[ $name ] );
		$this->assertTrue( ZSCH_Booking::book( self::JORDAN, $in )['success'], 'nothing was spent' );
		$this->assertArrayNotHasKey( $name, $this->db->locks, 'and the lock was given back' );
	}

	public function test_a_database_without_locks_still_books(): void {
		$this->db->has_locks = false;
		$this->assertTrue( $this->book( self::JORDAN, array( 'crew' => array( self::SAM ) ) )['success'] );
	}

	/* ── move and cancel ───────────────────────────────────────────────────── */

	private function booked( array $crew = array( self::SAM ) ): int {
		$res = $this->book( self::JORDAN, array( 'crew' => $crew ) );
		$id  = (int) $res['appointment']['id'];
		$this->linked[ self::PROJECT . '|install' ] = $id;
		return $id;
	}

	public function test_a_booked_job_opens_in_move_mode_and_makes_no_token(): void {
		$id = $this->booked( array( self::SAM, self::RILEY ) );
		$n  = count( $GLOBALS['zdz_test_transients'] );
		$o  = $this->sheet( self::ALEX );
		$this->assertSame( '', $o['token'] );
		$this->assertSame( array( 'appt_id' => $id, 'date' => self::workday(), 'start' => '14:00', 'end' => '16:00', 'crew' => array( self::SAM, self::RILEY ), 'can_move' => true, 'asks' => false, 'set_words' => '', 'stays' => '', 'ask' => null ), $o['booked'] );
		$this->assertCount( $n, $GLOBALS['zdz_test_transients'] );
		$this->assertFalse( $this->sheet( self::RILEY )['booked']['can_move'], 'a helper sees it and cannot move it' );
	}

	public function test_a_move_keeps_the_lead_and_changes_the_helpers(): void {
		$id  = $this->booked( array( self::SAM, self::RILEY ) );
		$res = ZSCH_Booking::move( self::ALEX, $id, array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '11:30', 'crew' => array( self::SAM, self::JORDAN ) ) );
		$this->assertTrue( $res['success'], (string) ( $res['error'] ?? '' ) );
		$this->assertStringStartsWith( 'Moved to ' . ZSCH_Visits::day_label( self::workday( 2 ) ) . ', 9 to 11:30 AM', $res['line'] );
		$row = $this->raw( $id );
		$this->assertSame( self::utc( self::workday( 2 ) . ' 09:00:00' ), $row['start_utc'] );
		$this->assertSame( (string) self::SAM, $row['owner_user_id'] );
		$this->assertSame( array( self::JORDAN ), ZSCH_Participants::participant_ids( $id ) );
		$this->assertSame( 'install', $row['visit_kind'] );
		$hand = ZSCH_Booking::move( self::ALEX, $id, array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::RILEY ) ) );
		$this->assertStringContainsString( 'cancel it and book again', $hand['error'] );
		$own = array( 'date' => self::workday( 3 ), 'start' => '09:00', 'end' => '10:00' );
		$this->assertSame( 'zsch_must_ask', ZSCH_Booking::move( self::SAM, $id, $own )['code'], 'the person going asks about a time somebody else set' );
		$GLOBALS['zdz_test_filters']['zsch_time_rule'] = static function () { return 'free'; };
		$this->assertTrue( ZSCH_Booking::move( self::SAM, $id, $own )['success'], 'and moves it where the business lets everybody move their own' );
	}

	public function test_a_visit_somebody_else_moved_meanwhile_is_not_moved_back_unseen(): void {
		$id   = $this->booked( array( self::SAM ) );
		$row  = ZSCH_Booking::options( self::ALEX, '', '', $id )['booked'];
		$was  = $row['date'] . ' ' . $row['start'] . ' ' . $row['end'];
		$mine = array( 'date' => self::workday( 3 ), 'start' => '13:00', 'end' => '15:00', 'was' => $was );
		$this->assertTrue( ZSCH_Booking::move( self::JORDAN, $id, array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '11:00', 'was' => $was ) )['success'] );
		$res = ZSCH_Booking::move( self::ALEX, $id, $mine );
		$this->assertFalse( $res['success'] );
		$this->assertStringContainsString( 'it is on ' . ZSCH_Visits::day_label( self::workday( 2 ) ) . ', 9 to 11 AM', $res['error'] );
		$this->assertSame( self::utc( self::workday( 2 ) . ' 09:00:00' ), $this->raw( $id )['start_utc'], 'it stays where the other one put it' );
		$this->assertTrue( ZSCH_Booking::move( self::ALEX, $id, array( 'was' => $res['was'] ) + $mine )['success'], 'a second press, knowing it, moves it' );
	}

	public function test_who_may_move_and_cancel_a_booked_visit(): void {
		$id = $this->booked();
		$in = array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00' );
		$this->assertSame( 'You can\'t move this visit.', ZSCH_Booking::move( self::RILEY, $id, $in )['error'] );
		$this->assertSame( 'You can\'t cancel this visit.', ZSCH_Booking::cancel( self::RILEY, $id )['error'] );
		$this->assertFalse( ZSCH_Booking::cancel( self::DEVICE, $id )['success'] );
		$this->assertTrue( ZSCH_Booking::cancel( self::JORDAN, $id )['success'] );
		$this->assertStringContainsString( 'not there any more', ZSCH_Booking::cancel( self::JORDAN, $id )['error'] );
		$this->assertStringContainsString( 'not there any more', ZSCH_Booking::move( self::JORDAN, $id, $in )['error'] );
		$this->assertStringContainsString( 'not there any more', ZSCH_Booking::move( self::JORDAN, 12345, $in )['error'] );
	}

	public function test_a_visit_whose_lead_has_no_schedule_any_more_is_cancelled_and_not_moved(): void {
		$id = $this->booked( array( self::SAM, self::RILEY ) );
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'subscriber' );
		$GLOBALS['zdz_test_user_caps'][ self::SAM ]  = array();
		$o = ZSCH_Booking::options( self::ALEX, '', '', $id );
		$this->assertNotContains( self::SAM, array_column( $o['people'], 'user_id' ), 'the sheet sees by this that the lead is gone' );
		$this->assertSame( self::SAM, $o['booked']['crew'][0] );
		foreach ( array( array( self::SAM ), array( self::RILEY ), array() ) as $crew ) {
			$no = ZSCH_Booking::move( self::ALEX, $id, array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00', 'crew' => $crew ) );
			$this->assertSame( 'Whoever it was booked for is no longer on the Schedule. Cancel it, and book it again for somebody else.', $no['error'] );
		}
		$this->assertTrue( ZSCH_Booking::cancel( self::ALEX, $id )['success'] );
	}

	public function test_what_the_database_says_goes_into_the_log_and_not_to_a_person(): void {
		$o = $this->sheet( self::JORDAN );
		$this->db->query( 'CREATE TRIGGER no_room BEFORE INSERT ON wp_zsch_appointments BEGIN SELECT RAISE( ABORT, \'Data too long for column title\' ); END' );
		$this->db->query( 'CREATE TRIGGER no_hours BEFORE INSERT ON wp_zsch_availability BEGIN SELECT RAISE( ABORT, \'Data too long for column note\' ); END' );
		$log = tempnam( sys_get_temp_dir(), 'zsch' );
		$was = ini_set( 'error_log', $log );
		$no  = ZSCH_Booking::book( self::JORDAN, array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '14:00', 'end' => '16:00', 'crew' => array( self::SAM ), 'client_request_id' => 'key-000000000001' ) );
		$off = ZSCH_Availability::create( self::SAM, array( 'kind' => 'busy', 'start_local' => self::workday() . ' 09:00:00', 'end_local' => self::workday() . ' 10:00:00', 'time_zone' => self::ZONE ) );
		ini_set( 'error_log', (string) $was );
		$this->assertSame( 'The appointment could not be saved. Try again in a minute.', $no['error'] );
		$this->assertSame( 'That time could not be saved. Try again in a minute.', $off['error'] );
		$wrote = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertStringContainsString( 'column title', $wrote, 'whoever looks after the site finds it there' );
		$this->assertStringContainsString( 'column note', $wrote );
	}

	public function test_a_visit_that_cannot_be_read_back_is_not_called_a_failure(): void {
		$o   = $this->sheet( self::JORDAN );
		$in  = array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '14:00', 'end' => '16:00', 'crew' => array( self::SAM ), 'client_request_id' => 'key-000000000002' );
		$hide = new class( $this->db ) extends ZSchBk_DB {
			public $real;
			public $hides = true;
			public function __construct( $real ) { $this->real = $real; }
			public function __get( $k ) { return $this->real->$k; }
			public function get_row( $sql, $output = OBJECT ) { return $this->hides && false !== strpos( $sql, 'SELECT * FROM wp_zsch_appointments WHERE id =' ) ? null : $this->real->get_row( $sql, $output ); }
			public function prepare( $sql, ...$a ) { return $this->real->prepare( $sql, ...$a ); }
			public function get_var( $sql ) { return $this->real->get_var( $sql ); }
			public function get_col( $sql, $x = 0 ) { return $this->real->get_col( $sql, $x ); }
			public function get_results( $sql, $output = OBJECT ) { return $this->real->get_results( $sql, $output ); }
			public function query( $sql ) { return $this->real->query( $sql ); }
			public function insert( $t, $d, $f = null ) { $r = $this->real->insert( $t, $d, $f ); $this->insert_id = $this->real->insert_id; return $r; }
			public function update( $t, $d, $w, $f = null, $wf = null ) { return $this->real->update( $t, $d, $w, $f, $wf ); }
			public function delete( $t, $w, $wf = null ) { return $this->real->delete( $t, $w, $wf ); }
		};
		$GLOBALS['wpdb'] = $hide;
		$no = ZSCH_Booking::book( self::JORDAN, $in );
		$this->assertSame( 'The visit may have been booked. Look at the week before you try again.', $no['error'] );
		$hide->hides = false;
		$again = ZSCH_Booking::book( self::JORDAN, $in );
		$this->assertTrue( $again['success'], 'the same press again answers with the visit that was made' );
		$this->assertTrue( $again['replayed'] );
		$this->assertSame( '1', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ), 'and there is one' );
	}

	public function test_booking_for_others_does_not_reach_their_other_appointments(): void {
		$meeting  = $this->row( array( 'title' => 'Install · not a booking, only a title' ) );
		$personal = $this->row( array( 'calendar_scope' => 'personal', 'title' => 'Personal', 'visit_kind' => 'install' ) );
		foreach ( array( $meeting, $personal ) as $id ) {
			$this->assertFalse( ZSCH_Appointments::can_modify( self::JORDAN, $this->raw( $id ) ) );
			$this->assertTrue( ZSCH_Appointments::can_modify( self::SAM, $this->raw( $id ) ) );
			$this->assertTrue( ZSCH_Appointments::can_modify( self::ALEX, $this->raw( $id ) ), 'an administrator still may' );
		}
		$this->assertStringContainsString( 'not there any more', ZSCH_Booking::move( self::JORDAN, $personal, array() )['error'], 'nor learn that it exists' );
	}

	public function test_a_repeating_appointment_is_changed_from_the_calendar(): void {
		$id = $this->row( array( 'rrule' => 'FREQ=WEEKLY', 'visit_kind' => 'install' ) );
		$this->assertStringContainsString( 'repeating', ZSCH_Booking::move( self::ALEX, $id, array( 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00' ) )['error'] );
		$this->assertStringContainsString( 'repeating', ZSCH_Booking::cancel( self::ALEX, $id )['error'] );
	}

	/* ── the full editor keeps the same rule ───────────────────────────────── */

	public function test_an_owner_is_honoured_for_a_shared_appointment_the_actor_may_book(): void {
		$at = array( 'title' => 'T', 'start_local' => self::workday() . ' 09:00', 'end_local' => self::workday() . ' 10:00', 'time_zone' => self::ZONE, 'owner_id' => self::RILEY );
		$owner = function ( int $actor, string $scope ) use ( $at ) {
			return (int) $this->raw( (int) ZSCH_Appointments::create( $actor, $at + array( 'calendar_scope' => $scope ) )['id'] )['owner_user_id'];
		};
		$this->assertSame( self::RILEY, $owner( self::JORDAN, 'shared' ) );
		$this->assertSame( self::JORDAN, $owner( self::JORDAN, 'personal' ), 'nobody writes on a colleague\'s own calendar' );
		$this->assertSame( self::SAM, $owner( self::SAM, 'shared' ), 'a tech cannot put it on somebody else' );
		$this->assertSame( self::RILEY, $owner( self::ALEX, 'personal' ), 'an administrator as before' );
	}

	public function test_no_request_field_can_make_a_booked_visit(): void {
		$res = ZSCH_Appointments::create( self::JORDAN, array(
			'title' => 'T', 'start_local' => self::workday() . ' 09:00', 'end_local' => self::workday() . ' 10:00', 'calendar_scope' => 'shared',
			'visit_kind' => 'install', 'kind' => 'install', 'pv_test' => self::PV, 'participant_user_ids' => array( self::RILEY ),
		) );
		$row = $this->raw( $res['id'] );
		$this->assertSame( array( '', '0' ), array( $row['visit_kind'], $row['pv_test'] ) );
		$this->assertSame( array(), ZSCH_Participants::participant_ids( $res['id'] ) );
		ZSCH_Appointments::update( self::JORDAN, $res['id'], array( 'visit_kind' => 'install', 'pv_test' => self::PV, 'title' => 'U' ) );
		$row = $this->raw( $res['id'] );
		$this->assertSame( array( 'U', '', '0' ), array( $row['title'], $row['visit_kind'], $row['pv_test'] ) );
	}

	public function test_a_key_that_names_somebody_elses_appointment_answers_nothing_of_it(): void {
		$this->row( array( 'owner_user_id' => self::SAM, 'calendar_scope' => 'personal', 'title' => 'Private thing', 'client_request_id' => 'guess-able-key' ) );
		$res = ZSCH_Appointments::create( self::JORDAN, array(
			'title' => 'T', 'start_local' => self::workday() . ' 09:00', 'end_local' => self::workday() . ' 10:00', 'calendar_scope' => 'shared', 'owner_id' => self::SAM, 'client_request_id' => 'guess-able-key',
		) );
		$this->assertFalse( $res['success'] );
		$this->assertStringNotContainsString( 'Private thing', (string) json_encode( $res ) );
	}

	/* ── names, places, kinds ──────────────────────────────────────────────── */

	/** @dataProvider addresses */
	public function test_an_address_as_its_street_and_its_town( string $address, string $street, string $city ): void {
		$p = ZSCH_Booking::place_from_address( $address );
		$this->assertSame( array( $street, $city ), array( $p['street'], $p['city'] ) );
	}

	public function addresses(): array {
		return array(
			array( '12 Sample Street, Springfield, NY 10001', '12 Sample Street', 'Springfield' ),
			array( '12 Sample Street, Springfield NY 10001-1234', '12 Sample Street', 'Springfield' ),
			array( '12 Sample Street,  Unit 4, Springfield', '12 Sample Street', 'Springfield' ),
			array( '12 Sample Street, Springfield SW1A 1AA', '12 Sample Street', 'Springfield' ),
			array( '12 Sample Street, Springfield ON K1A 0B1', '12 Sample Street', 'Springfield' ),
			array( '12 Sample Street, Springfield NSW 2000', '12 Sample Street', 'Springfield' ),
			array( 'Sample Street 12, 10115 Springfield', 'Sample Street 12', 'Springfield' ),
			array( '12 Sample Street, NY 10001', '12 Sample Street', '' ),
			array( '12 Sample Street, 10001', '12 Sample Street', '' ),
			array( '12 Sample Street', '12 Sample Street', '' ),
			array( '', '', '' ),
		);
	}

	public function test_a_kind_is_known_by_its_row_and_not_by_its_words(): void {
		$GLOBALS['zdz_test_options']['zsch_visits'] = array( 'kinds' => array( 'visit' => array( 'label' => 'Site survey' ) ) );
		$res = $this->book( self::JORDAN, array( 'crew' => array( self::JORDAN ) ), self::QUOTE );
		$row = $this->raw( $res['appointment']['id'] );
		$this->assertSame( 'Site survey · 34 Sample Street, Northtown', $row['title'] );
		$this->assertSame( 'visit', ZSCH_Booking::kind_of_row( $row ) );
		$GLOBALS['zdz_test_options']['zsch_visits'] = array();
		$this->assertSame( 'visit', ZSCH_Booking::kind_of_row( $row ), 'relabelled again: the row still says so' );
		$this->assertSame( 'install', ZSCH_Booking::kind_of_row( $row, array( 'kind' => 'install' ) ), 'what it is linked as says it first' );
		$this->assertSame( 'visit', ZSCH_Booking::kind_of_title( ZSCH_Booking::PREFIX_VISIT . 'x' ) );
		$this->assertSame( 'install', ZSCH_Booking::kind_of_title( 'Install' ) );
		$this->assertSame( 'other', ZSCH_Booking::kind_of_title( 'Installation meeting' ) );
		$this->assertTrue( ZSCH_Booking::is_booking_title( 'Install · x' ) );
	}

	/* ── what the sheet proposed, and what was chosen ──────────────────────── */

	public function test_the_first_proposal_is_kept_beside_the_choice_without_names_or_places(): void {
		$at = self::workday();
		$this->book( self::JORDAN, array( 'crew' => array( self::SAM ), 'shown' => array( 'date' => $at, 'start' => '14:00', 'end' => '16:00', 'crew' => array( self::SAM ), 'x' => 'y' ) ) );
		$this->projects[ self::QUOTE ]['kind'] = 'visit';
		$this->book( self::JORDAN, array( 'crew' => array( self::JORDAN ), 'shown' => array( 'date' => $at, 'start' => '08:00', 'end' => '10:00' ) ), self::QUOTE );
		$this->assertSame( array( 'booked' => 2, 'kept' => 1 ), ZSCH_Booking::suggestion_stats() );
		$text = (string) json_encode( ZSCH_Booking::choices() );
		$this->assertStringNotContainsString( 'Sample', $text );
		$this->assertStringNotContainsString( 'Example', $text );
		$this->assertStringContainsString( self::PROJECT, $text );
	}

	/* ── REST ──────────────────────────────────────────────────────────────── */

	public function test_the_writes_share_one_hourly_limit(): void {
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		for ( $i = 0; $i < ZSCH_Booking::WRITES_AN_HOUR; $i++ ) {
			$this->assertSame( 0, ZSCH_Booking::wait_for( self::ALEX ) );
		}
		$res = ZSCH_Booking::rest_cancel( new WP_REST_Request( array( 'id' => 1 ) ) );
		$this->assertTrue( is_wp_error( $res ) );
		$this->assertSame( 'zsch_rate_limited', $res->get_error_code() );
		$this->assertSame( 429, $res->get_error_data()['status'] );
		$this->assertSame( 0, ZSCH_Booking::wait_for( self::JORDAN ), 'each person has their own' );
	}

	public function test_customer_facing_mode_hides_every_route(): void {
		$GLOBALS['zdz_test_filters']['zdz_customer_facing_active'] = static function () { return true; };
		foreach ( array( 'rest_options', 'rest_days', 'rest_book', 'rest_move', 'rest_cancel', 'rest_board', 'rest_dismiss', 'rest_search' ) as $route ) {
			$res = ZSCH_Booking::$route( new WP_REST_Request( array( 'id' => 1, 'q' => 'ab' ) ) );
			$this->assertTrue( is_wp_error( $res ), $route );
			$this->assertSame( 404, $res->get_error_data()['status'], $route );
		}
	}

	/* ── which job? ────────────────────────────────────────────────────────── */

	public function test_a_reference_is_kept_as_it_came_or_not_at_all(): void {
		$this->assertSame( self::PROJECT, ZSCH_Booking::clean_ref( self::PROJECT ) );
		$this->assertSame( '1001', ZSCH_Booking::clean_ref( 1001 ) );
		foreach ( array( '', '0', 'a b', "x'y", str_repeat( 'a', 65 ), array( 'x' ), null, '../x' ) as $bad ) {
			$this->assertSame( '', ZSCH_Booking::clean_ref( $bad ) );
		}
		$this->assertSame( array( 3, 4 ), ZSCH_Booking::clean_ids( '3,4,3,-1,x' ) );
		$this->assertCount( ZSCH_Booking::MAX_CREW, ZSCH_Booking::clean_ids( range( 1, 30 ) ) );
	}
}
