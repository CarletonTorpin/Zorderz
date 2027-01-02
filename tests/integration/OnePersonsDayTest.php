<?php
/**
 * A whole day of somebody who works alone, against a real database: a customer calls and is booked, a day off and a time of their
 * own are asked about, the work starts with its clock, a photo finds the job, the work is done and billed or an estimate is
 * written, they said yes, whoever does not answer or pay is named, and all of it is there for the next copy in one file.
 *
 * @package Zorderz\Tests
 */

final class OnePersonsDayTest extends ZDZ_Database_Case {

	private $me;

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'America/Chicago' );
		ZDZ_Business_Profile::flush();
		$this->me = $this->person( 'Jo Reed', 'administrator' );
		wp_set_current_user( $this->me );
		ZDZ_Home_Start::choose( 'alone' );
	}

	/** A day from now on, on the business's clock. */
	private static function on( int $days, string $time = '' ): string {
		return wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS ) . ( '' !== $time ? ' ' . $time : '' );
	}

	private function book( array $more = array() ): array {
		return $this->page_asks( $this->me, 'zjob_book', ZJOB_NONCE, $more + array( 'name' => 'Riley Reed', 'phone' => '701-555-0133', 'email' => 'riley@example.com', 'address' => '14 Elm St, Fargo, ND 58102', 'what' => 'Look at the back door', 'start_local' => self::on( 2, '10:00' ), 'duration_min' => 60 ) );
	}

	/** How many visits stand on the calendar in the next ten days. */
	private function on_the_calendar(): int {
		return count( ZSCH_Appointments::busy_rows_for( array( $this->me ), gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) ) );
	}

	private function of_jobs( string $action, array $post ): array {
		return $this->page_asks( $this->me, $action, ZJOB_NONCE, $post );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Pat Example', 'customer_phone' => '701-555-0101', 'customer_email' => '', 'items_json' => '[{"description":"Shelf","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'doc_type' => 'estimate', 'status' => 'created', 'created_by' => $this->me, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function day(): array {
		wp_set_current_user( $this->me );
		return ZDZ_Home_Start::day( $this->me, time() );
	}

	/* ---------------------------------------------------------------- a customer calls */

	public function test_a_caller_is_a_job_with_its_time_and_stands_on_home(): void {
		list( $ok, $is ) = $this->book();
		$this->assertTrue( $ok, (string) wp_json_encode( $is ) );
		$this->assertSame( array( 'Riley Reed', 'Riley', '701-555-0133' ), array( $is['name'], $is['first'], $is['phone'] ) );
		$this->assertStringContainsString( '10:00', $is['when'] );
		$this->assertTrue( $this->book()[0], 'pressed twice' );
		$this->assertSame( 1, (int) $this->value( 'SELECT COUNT(*) FROM ' . ZJOB_DB::table() ), 'is one visit' );
		$day = $this->day();
		$this->assertSame( array( 'Riley Reed', '14 Elm St, Fargo, ND 58102', '701-555-0133', 'Look at the back door' ), array( $day['visit']['name'], $day['visit']['address'], $day['visit']['phone'], $day['visit']['what'] ) );
		$this->assertSame( array( 'Book a visit' ), array_column( $day['buttons'], 'label' ) );
		$v = $this->of_jobs( 'zjob_visit', array( 'id' => $is['id'] ) )[1];
		$this->assertSame( array( 'Riley Reed', 'riley@example.com', '14 Elm St', 'Fargo', 'ND', '58102' ), array( $v['person']['name'], $v['person']['email'], $v['person']['street'], $v['person']['city'], $v['person']['state'], $v['person']['zip'] ) );
		$this->assertSame( array( 'Look at the back door', '', 0 ), array( $v['what'], $v['work'], $v['estimate'] ), 'a reason to come by is no work to bill' );
		$this->assertMatchesRegularExpression( '/^Hi Riley, your visit is booked for \w+, \w+ \d+ at 10:00 am\.\n14 Elm St, Fargo, ND 58102\nIf that does not work, just answer here\.$/', $v['text'] );
		$this->assertSame( $v['text'], $is['text'], 'the words came with the booking' );
		ZDZ_Business_Profile::set( array( 'identity' => array( 'trading_name' => 'Oak Street Handyman' ) ), 'setup' );
		$this->assertStringContainsString( 'this is Jo from Oak Street Handyman. Your visit is booked', $this->of_jobs( 'zjob_visit', array( 'id' => $is['id'] ) )[1]['text'] );
		foreach ( array( 'The Millers' => array( 'The Millers', 'Hi, this is Jo' ), 'Mrs. Adeyemi' => array( 'Mrs. Adeyemi', 'Hi Mrs. Adeyemi, this is Jo' ), 'Bob & Sue Miller' => array( 'Bob & Sue', 'Hi Bob & Sue, this is Jo' ) ) as $name => $as ) {
			$is = $this->book( array( 'name' => $name, 'phone' => "\u{202D}(701)\u{00A0}555-01" . strlen( $name ) . "\u{202C}", 'start_local' => self::on( 3, strlen( $name ) . ':00' ), 'sure' => '1' ) )[1];
			$this->assertSame( array( $name, $as[0], '(701) 555-01' . strlen( $name ) ), array( $is['name'], $is['first'], $is['phone'] ), 'the number as a phone copies it' );
			$this->assertStringStartsWith( $as[1], $is['text'] );
		}
	}

	public function test_what_lacks_is_asked_for_and_nobody_else_books(): void {
		foreach ( array( array( array( 'name' => '', 'phone' => '' ), 'name' ), array( array( 'start_local' => self::on( 2 ) ), 'day' ) ) as list( $more, $field ) ) {
			list( $ok, $no ) = $this->book( $more );
			$this->assertSame( array( false, $field ), array( $ok, $no['field'] ?? '' ) );
		}
		$this->assertTrue( $this->book( array( 'name' => '', 'address' => '', 'what' => '', 'email' => 'no address' ) )[0], 'a number is enough' );
		$them = $this->person( 'Robin Hale', 'zdz_tech' );
		$this->assertFalse( $this->page_asks( $them, 'zjob_book', ZJOB_NONCE, array( 'name' => 'X', 'start_local' => self::on( 3, '10:00' ) ) )[0] );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertFalse( $this->book()[0], 'a team books on its board' );
		$this->assertSame( array(), ZDZ_Home_Start::day( $this->me, time() )['buttons'] );
	}

	public function test_a_time_that_is_taken_is_asked_about_once(): void {
		$first = (int) $this->book()[1]['id'];
		list( $ok, $no ) = $this->book( array( 'name' => 'Pat Example', 'phone' => '', 'start_local' => self::on( 2, '10:30' ) ) );
		$this->assertSame( array( false, true, 'You have Riley Reed at 10:00 am then. Book it anyway?' ), array( $ok, $no['taken'], $no['message'] ) );
		$this->assertTrue( $this->book( array( 'name' => 'Pat Example', 'phone' => '', 'start_local' => self::on( 2, '11:00' ) ) )[0], 'right behind it is free' );
		$this->assertTrue( $this->book( array( 'name' => 'Sam Example', 'phone' => '', 'start_local' => self::on( 2, '10:30' ), 'sure' => '1' ) )[0], 'and a yes is a yes' );

		foreach ( array( 'in_progress' => 'open', 'done' => 'in_progress' ) as $to => $from ) {
			$this->assertTrue( $this->of_jobs( 'done' === $to ? 'zjob_worker_complete' : 'zjob_set_status', array( 'id' => $first, 'status' => $to, 'expected' => $from ) )[0], $to );
		}
		$this->assertTrue( $this->book( array( 'name' => 'Lee Example', 'phone' => '', 'start_local' => self::on( 2, '10:00' ), 'duration_min' => 30 ) )[0], 'a visit that is over stands in nobody\'s way' );
	}

	public function test_a_day_off_and_time_of_their_own_are_asked_about(): void {
		$own = ZSCH_Appointments::create( $this->me, array( 'title' => 'Dentist', 'start_local' => self::on( 3, '13:00' ), 'end_local' => self::on( 3, '14:00' ), 'time_zone' => 'America/Chicago', 'owner_id' => $this->me ) );
		$this->assertNotEmpty( $own['success'] ?? null, (string) wp_json_encode( $own ) );
		$no = $this->book( array( 'start_local' => self::on( 3, '13:30' ) ) )[1];
		$this->assertSame( 'You are busy then (1 to 2 PM). Book it anyway?', $no['message'], 'what it is stays theirs' );
		$this->assertTrue( $this->book( array( 'start_local' => self::on( 3, '14:00' ) ) )[0] );

		$off = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/scheduler/availability' );
		$off->set_header( 'Content-Type', 'application/json' );
		$off->set_body( (string) wp_json_encode( array( 'kind' => 'busy', 'start_local' => self::on( 5 ), 'end_local' => self::on( 6 ), 'is_all_day' => true, 'tz' => 'America/Chicago' ) ) );
		$this->assertSame( 200, rest_do_request( $off )->get_status() );
		foreach ( array( 5, 6 ) as $d ) {
			$no = $this->book( array( 'start_local' => self::on( $d, '09:00' ) ) )[1];
			$this->assertSame( 'You have ' . wp_date( 'l, F j', time() + $d * DAY_IN_SECONDS ) . ' off. Book it anyway?', $no['message'] ?? '' );
		}
		$this->assertTrue( $this->book( array( 'start_local' => self::on( 7, '09:00' ) ) )[0], 'the day after is a day like any other' );
	}

	public function test_another_day_is_checked_like_the_first_one_and_never_against_itself(): void {
		$this->book();
		$id   = (int) $this->book( array( 'name' => 'Pat Example', 'start_local' => self::on( 2, '13:00' ), 'duration_min' => 45 ) )[1]['id'];
		$v    = $this->of_jobs( 'zjob_visit', array( 'id' => $id ) )[1];
		$this->assertSame( array( self::on( 2 ), '13:00', 45 ), array( $v['day'], $v['time'], $v['min'] ), 'the sheet begins with what it has' );
		$move = function ( array $more ) use ( $id ) { return $this->of_jobs( 'zjob_move', $more + array( 'id' => $id, 'duration_min' => 60 ) ); };
		$no   = $move( array( 'start_local' => self::on( 2, '10:30' ) ) );
		$this->assertSame( array( false, true, 'You have Riley Reed at 10:00 am then. Book it anyway?' ), array( $no[0], $no[1]['taken'], $no[1]['message'] ) );
		$this->assertSame( array( 'asks' => 'You have Riley Reed at 10:00 am then. Book it anyway?' ), $this->of_jobs( 'zjob_free', array( 'start_local' => self::on( 2, '10:30' ), 'duration_min' => 30 ) )[1] );
		$this->assertSame( array( 'asks' => '' ), $this->of_jobs( 'zjob_free', array( 'start_local' => self::on( 2, '15:00' ), 'duration_min' => 30 ) )[1] );
		$this->assertTrue( $move( array( 'start_local' => self::on( 2, '13:30' ) ) )[0], 'half an hour later: it does not stand in its own way' );
		$this->assertTrue( $move( array( 'start_local' => self::on( 2, '10:30' ), 'sure' => '1' ) )[0] );
		$this->assertFalse( $move( array( 'start_local' => 'soon' ) )[0] );
		$this->assertStringContainsString( 'Your visit is now on', str_replace( 'your visit', 'Your visit', $this->of_jobs( 'zjob_visit', array( 'id' => $id, 'how' => 'moved' ) )[1]['text'] ) );
		$this->assertStringContainsString( 'our visit is now on', $move( array( 'start_local' => self::on( 2, '10:30' ), 'sure' => '1', 'how' => 'moved' ) )[1]['text'] );
		$this->assertSame( 2, $this->on_the_calendar(), 'moved, and no second one made beside it' );
		$them = $this->person( 'Robin Hale', 'administrator' );
		$this->assertFalse( $this->page_asks( $them, 'zjob_move', ZJOB_NONCE, array( 'id' => $id, 'start_local' => self::on( 4, '10:00' ), 'duration_min' => 60 ) )[0], 'somebody else\'s' );
	}

	public function test_a_visit_that_is_off_leaves_the_calendar_and_its_words(): void {
		$id  = (int) $this->book()[1]['id'];
		$off = $this->of_jobs( 'zjob_off', array( 'id' => $id ) );
		$this->assertTrue( $off[0], (string) wp_json_encode( $off ) );
		$this->assertMatchesRegularExpression( '/^Hi Riley, your visit on \w+, \w+ \d+ at 10:00 am is cancelled\.\nIf you would like another day, just answer here\.$/', $off[1]['tell'] );
		$this->assertSame( array( 'cancelled', 0, 0 ), array( ZJOB_Jobs::get( $id )['status'], (int) ZJOB_Jobs::get( $id )['scheduled_appt_id'], $this->on_the_calendar() ) );
		$this->assertFalse( $this->of_jobs( 'zjob_off', array( 'id' => $id ) )[0], 'once' );
		$this->assertTrue( $this->book( array( 'name' => 'Pat Example' ) )[0], 'and its time is free again' );
		$this->assertSame( 'Pat Example', $this->day()['visit']['name'] );
	}

	public function test_home_names_the_visit_that_is_past_its_time_and_the_job_without_a_day(): void {
		$say = function (): array { return array_column( $this->day()['notes'], null, 'key' ); };
		$id  = (int) $this->book( array( 'start_local' => self::on( -1, '10:00' ), 'sure' => '1' ) )[1]['id'];
		$this->assertSame( array( 'The visit for Riley Reed is past its time. Finish it, or pick another day', array( 'job' => $id ) ), array( $say()['late']['text'], $say()['late']['open'] ) );
		$this->of_jobs( 'zjob_clear_schedule', array( 'id' => $id ) );
		$this->assertSame( array( 'The job for Riley Reed has no day yet', $id ), array( $say()['no_time']['text'], $say()['no_time']['open']['set_time'] ) );
		$this->book( array( 'name' => 'Pat Example', 'start_local' => self::on( -1, '12:00' ), 'sure' => '1' ) );
		$this->book( array( 'name' => 'Sam Example', 'start_local' => self::on( -1, '14:00' ), 'sure' => '1' ) );
		$this->assertStringStartsWith( '2 jobs are past their time', $say()['late']['text'] );
	}

	/** A finished visit of Riley's: its id. */
	private function visited( array $more = array() ): int {
		$id = (int) $this->book( $more )[1]['id'];
		foreach ( array( 'zjob_set_status' => array( 'status' => 'in_progress', 'expected' => 'open' ), 'zjob_worker_complete' => array() ) as $action => $post ) {
			$this->assertTrue( $this->of_jobs( $action, $post + array( 'id' => $id ) )[0], $action );
		}
		return $id;
	}

	/** What home says with these keys at their beginning. */
	private function said( string $key ): array {
		return array_values( array_column( array_filter( $this->day()['notes'], static function ( $n ) use ( $key ) { return 0 === strpos( $n['key'], $key ); } ), 'text' ) );
	}

	public function test_a_visit_that_is_done_waits_on_home_for_what_comes_next(): void {
		$riley = 'The visit for Riley Reed is done. What comes next?';
		$id    = $this->visited();
		$this->assertSame( array( $riley ), $this->said( 'next_' ) );
		$this->assertSame( array( 'job' => $id ), current( array_filter( $this->day()['notes'], static function ( $n ) { return 'zjob_next' === ( $n['event'] ?? '' ); } ) )['open'], 'and is asked right there' );
		$this->assertTrue( $this->of_jobs( 'zjob_settled', array( 'id' => $id ) )[0] );
		$this->assertSame( array(), $this->said( 'next_' ), 'nothing more' );

		$pat = $this->visited( array( 'name' => 'Pat Example', 'phone' => '701-555-0101', 'start_local' => self::on( 3, '10:00' ) ) );
		$this->assertCount( 1, $this->said( 'next_' ) );
		$this->estimate( array( 'customer_name' => 'pat example ', 'customer_phone' => '', 'created_at' => current_time( 'mysql' ) ) );
		$this->assertSame( array(), $this->said( 'next_' ), 'an estimate was written for them' );

		$lee = $this->visited( array( 'name' => 'Lee Example', 'phone' => '701-555-0155', 'start_local' => self::on( 3, '13:00' ) ) );
		$this->assertTrue( $this->book( array( 'name' => 'Lee Example', 'phone' => '701-555-0155', 'start_local' => self::on( 5, '13:00' ), 'after' => $lee ) )[0] );
		$this->assertSame( array(), $this->said( 'next_' ), 'they come back' );
		ZDZ_Home_Start::choose( 'team' );
		ZJOB_Book::finished( $id, $this->me );
		$this->assertSame( array(), $this->said( 'next_' ), 'a team has its own ways' );
		$this->assertGreaterThan( 0, $pat );
	}

	public function test_whoever_booked_a_visit_first_has_begun(): void {
		$done = function (): array { return array_column( $this->day()['steps'], 'done', 'key' ); };
		$this->assertFalse( $done()['estimate'] );
		$this->book();
		$this->assertTrue( $done()['estimate'], 'no card that says how to start' );
	}

	public function test_a_visit_is_called_after_the_work_whatever_is_on_the_price_list(): void {
		$titles = static function (): array { return array_column( (array) $GLOBALS['wpdb']->get_results( 'SELECT title FROM ' . $GLOBALS['wpdb']->prefix . 'zsch_appointments ORDER BY id', ARRAY_A ), 'title' ); };
		ZDZ_Setup::save_price( 'Fix the lamp', 60.0 );
		ZDZ_Item_Engine::flush();
		$this->book();
		$this->book( array( 'name' => 'Pat Example', 'phone' => '', 'what' => '', 'start_local' => self::on( 3, '10:00' ) ) );
		$this->assertSame( array( 'Look at the back door - Riley Reed', 'Visit - Pat Example' ), $titles() );
		$this->assertSame( array( 'service' ), array_unique( array_column( (array) $GLOBALS['wpdb']->get_results( 'SELECT component FROM ' . ZJOB_DB::table(), ARRAY_A ), 'component' ) ) );
	}

	/** The list fills by itself ("Remember these prices"), and the next estimate needs no prices, and no words that are the same. */
	public function test_the_next_estimate_knows_what_the_last_one_cost(): void {
		$reads = function ( string $typed ): array {
			ZDZ_Item_Engine::flush();
			$is = $this->page_asks( $this->me, 'zest_parse', ZEST_NONCE, array( 'text' => $typed, 'key' => md5( $typed ) ) );
			$this->assertTrue( $is[0], (string) wp_json_encode( $is[1] ) );
			return (array) $is[1]['estimate'];
		};
		$says  = static function ( array $est ): array { return array_map( static function ( array $l ): array { return array( $l['description'], (float) $l['quantity'], (float) $l['unit_price'], $l['how_many'] ?? '' ); }, $est['line_items'] ); };
		$first = $reads( 'labor 65 an hour, hang 2 doors 85 each, mow lawn 45, Riley Reed 701 555 0133' );
		$this->assertSame( array( array( 'Labor (per hour)', 1.0, 65.0, 'hours' ), array( 'Hang doors', 2.0, 85.0, '' ), array( 'Mow lawn', 1.0, 45.0, '' ) ), $says( $first ) );
		$this->assertSame( 3, ZDZ_Setup::keep( array_map( static function ( array $l ): array { return array( 'name' => $l['description'], 'price' => $l['unit_price'] ); }, $first['line_items'] ) ) );
		$next = $reads( '3 hours labor, hang a door, mow the lawn and edge, Pat Example 701 555 0144' );
		$this->assertSame( array( array( 'Labor (per hour)', 3.0, 65.0, '' ), array( 'Hang a door', 1.0, 85.0, '' ), array( 'Mow the lawn and edge', 1.0, 0.0, '' ) ), $says( $next ), 'what is more than they wrote before is asked for' );
		$this->assertSame( array( 'Pat Example', '701 555 0144' ), array( $next['customer']['name'], $next['customer']['phone'] ) );
		$this->assertSame( array( array( 'Labor (per hour)', 1.0, 65.0, 'hours' ) ), $says( $reads( 'labor' ) ), 'nobody said how many' );
	}

	public function test_an_estimate_that_is_begun_keeps_whom_it_is_for(): void {
		$read = $this->page_asks( $this->me, 'zest_parse', ZEST_NONCE, array( 'text' => 'hang a shelf 45', 'key' => str_repeat( 'ab', 16 ) ) );
		$this->assertTrue( $read[0], (string) wp_json_encode( $read[1] ) );
		$job = (int) $read[1]['job'];
		$est = (array) $read[1]['estimate'];
		$this->assertSame( array( 'You began an estimate' ), $this->said( 'begun' ) );
		$est['customer'] = array( 'name' => 'Riley Reed', 'phone' => '701-555-0133' );
		$keep = function ( array $est ) use ( $job ): void { $this->assertTrue( $this->page_asks( $this->me, 'zest_reading_keep', ZEST_NONCE, array( 'job' => $job, 'estimate' => (string) wp_json_encode( $est ) ) )[0] ); };
		$keep( $est );
		$this->assertSame( array( 'You began an estimate for Riley Reed' ), $this->said( 'begun' ) );
		$keep( $est + array( 'billed' => 7 ) );
		$this->assertSame( array( 'You began an invoice for Riley Reed' ), $this->said( 'begun' ) );
		$this->assertSame( 7, json_decode( (string) ZEST_Readings::one( $job, $this->me )['result_json'], true )['estimate']['billed'] );
		$this->visited();
		$this->assertSame( array(), $this->said( 'next_' ), 'what comes next is begun already' );
		$this->page_asks( $this->me, 'zest_reading_away', ZEST_NONCE, array( 'job' => $job ) );
		$this->assertSame( array( array(), 1 ), array( $this->said( 'begun' ), count( $this->said( 'next_' ) ) ) );
	}

	public function test_the_calendar_knows_which_job_an_appointment_is(): void {
		$id   = (int) $this->book()[1]['id'];
		$appt = (int) ZJOB_Jobs::get( $id )['scheduled_appt_id'];
		$this->assertGreaterThan( 0, $appt );
		$this->assertSame( array( $appt => $id ), apply_filters( 'zsch_appointment_jobs', array(), array( $appt, 999999, 'x' ), $this->me ) );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( array(), apply_filters( 'zsch_appointment_jobs', array(), array( $appt ), $this->me ) );
	}

	/* ---------------------------------------------------------------- the work, its hours and its photos */

	public function test_start_and_finish_keep_the_hours_once_they_said_yes(): void {
		$id = (int) $this->book( array( 'start_local' => wp_date( 'Y-m-d H:i', time() + 600 ), 'what' => 'Fix the back gate' ) )[1]['id'];
		$this->assertTrue( $this->of_jobs( 'zjob_set_status', array( 'id' => $id, 'status' => 'in_progress', 'expected' => 'open' ) )[0] );
		$this->assertNull( ZHR_DB::running( $this->me ), 'nobody was asked yet' );
		$r = new WP_REST_Request( 'POST', '/' . ZHR_REST::ns() . ZHR_REST::BASE . '/by-job' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( array( 'on' => true, 'job' => $id ) ) );
		$this->assertSame( 200, rest_do_request( $r )->get_status() );
		$run = ZHR_DB::running( $this->me );
		$this->assertSame( 'job:' . $id, (string) ( $run['source_ref'] ?? '' ), 'and it runs from there' );
		$GLOBALS['wpdb']->update( ZHR_DB::t_entries(), array( 'start_at' => ZHR_Time::local( time() - 80 * 60 ) ), array( 'id' => $run['id'] ) );
		$this->assertTrue( $this->of_jobs( 'zjob_worker_complete', array( 'id' => $id ) )[0] );
		$this->assertNull( ZHR_DB::running( $this->me ) );
		$v = $this->of_jobs( 'zjob_visit', array( 'id' => $id ) )[1];
		$this->assertSame( array( true, 'Fix the back gate', '1 h 20 min' ), array( $v['done'], $v['work'], $v['took'] ) );
	}

	/** A site with a key of its own, as every site that was set up properly has. The one these tests run on has the sample's. */
	private static function with_a_key(): void {
		$p = new ReflectionProperty( 'ZDZ_Sealed', 'state' );
		$p->setAccessible( true );
		$p->setValue( null, array( 'key' => random_bytes( 32 ), 'why' => '' ) );
	}

	public function test_a_code_that_cannot_be_kept_is_said_to_be(): void {
		ZDZ_Sealed::reset_state();
		if ( ZDZ_Sealed::can_keep() ) {
			$this->markTestSkipped( 'this site has a key of its own' );
		}
		list( $ok, $is ) = $this->book( array( 'what' => 'Sink drips, gate code 4821' ) );
		$this->assertTrue( $ok, 'the visit is booked all the same' );
		$this->assertStringContainsString( 'The code was not kept', $is['note'] );
		$this->assertStringNotContainsString( '4821', (string) wp_json_encode( ZJOB_Jobs::get( (int) $is['id'] ) ) );
	}

	/** What opens the gate is no part of the work: it is kept with the visit, and its button shows it. */
	public function test_a_gate_code_is_kept_with_the_visit(): void {
		self::with_a_key();
		$kept = function ( int $id ): array {
			global $wpdb;
			return $wpdb->get_col( $wpdb->prepare( 'SELECT kind FROM ' . ZDZ_Sealed::t_sealed() . " WHERE scope_type = 'job' AND scope_id = %s ORDER BY id", (string) $id ) );
		};
		list( $ok, $is ) = $this->book( array( 'what' => 'Sink drips, gate code 4821' ) );
		$this->assertTrue( $ok );
		$this->assertSame( array( 'Sink drips', '' ), array( $is['what'] ?? $this->of_jobs( 'zjob_visit', array( 'id' => $is['id'] ) )[1]['what'], $is['note'] ) );
		$this->assertSame( array( 'gate' ), $kept( (int) $is['id'] ) );
		$this->assertStringNotContainsString( '4821', (string) wp_json_encode( ZJOB_Jobs::get( (int) $is['id'] ) ) );
		$this->assertStringNotContainsString( '4821', (string) wp_json_encode( $is ), 'nor in the words for the customer' );
		// and one that is told later
		list( $ok, $is ) = $this->of_jobs( 'zjob_move', array( 'id' => $is['id'], 'what' => 'Sink drips, the lockbox code is 2580', 'start_local' => self::on( 2, '10:00' ), 'duration_min' => 60 ) );
		$this->assertTrue( $ok );
		$this->assertSame( array( 'gate', 'lockbox' ), $kept( (int) $is['id'] ) );
		$this->assertSame( 'Sink drips', $this->of_jobs( 'zjob_visit', array( 'id' => $is['id'] ) )[1]['what'] );
		$card = array_column( $this->of_jobs( 'zjob_list', array() )[1]['jobs'], 'sealed', 'id' )[ (int) $is['id'] ];
		$this->assertSame( array( 'lockbox', 'gate' ), array_column( $card, 'kind' ) );
		$this->assertSame( array( true, true ), array_column( $card, 'may_open' ) );
	}

	/** Typed with the estimate, it is on the job that comes from it: nobody looks for it in another app in front of a gate. */
	public function test_a_code_of_the_estimate_is_on_its_job(): void {
		self::with_a_key();
		ZDZ_Sealed::cut( 'gate code 4821', array( 'estimate', 'habcdef0123456789' ) );
		$es   = $this->estimate( array( 'seal_hold' => 'habcdef0123456789' ) );
		$card = ZJOB_Sealed::on_cards( array( array( 'id' => 77, 'status' => 'open' ), array( 'id' => 78, 'status' => 'open' ), array( 'id' => 79, 'status' => 'done' ) ), $this->me, array( 77 => $es, 78 => 0, 79 => $es ) );
		$this->assertSame( array( array( 'gate' ), array(), array() ), array_map( static function ( array $c ): array { return array_column( $c['sealed'], 'kind' ); }, $card ) );
		update_option( ZDZ_Home_Start::SOLO, '0' );
		$this->assertSame( array(), ZJOB_Sealed::on_cards( array( array( 'id' => 77, 'status' => 'open' ) ), $this->me, array( 77 => $es ) )[0]['sealed'], 'a team looks it up in the Project' );
	}

	public function test_a_photo_goes_to_the_one_job_that_is_going_on(): void {
		$a = (int) $this->book( array( 'start_local' => self::on( 2, '08:00' ) ) )[1]['id'];
		$b = (int) $this->book( array( 'name' => 'Pat Example', 'start_local' => self::on( 2, '12:00' ) ) )[1]['id'];
		$this->assertSame( 0, zcam_photo_job( 0, '' ), 'nothing was started' );
		$this->of_jobs( 'zjob_set_status', array( 'id' => $a, 'status' => 'in_progress', 'expected' => 'open' ) );
		$this->assertSame( array( $a, 77 ), array( zcam_photo_job( 0, '' ), zcam_photo_job( 77, '' ) ), 'what was said on purpose counts' );
		$this->assertSame( 'Saved to the job for Riley Reed.', zcam_photo_job_words( $a ) );
		$this->assertSame( 0, zcam_photo_job( 0, gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS ) ), 'an old photo is of something else' );
		$this->of_jobs( 'zjob_set_status', array( 'id' => $b, 'status' => 'in_progress', 'expected' => 'open' ) );
		$this->assertSame( 0, zcam_photo_job( 0, '' ), 'of two nobody knows which' );
	}

	/* ---------------------------------------------------------------- what comes next */

	public function test_work_that_was_done_gets_its_invoice_from_the_visit(): void {
		$id = (int) $this->book( array( 'what' => 'Fix the back gate' ) )[1]['id'];
		$es = $this->estimate( array( 'customer_name' => 'Riley Reed' ) );
		$this->of_jobs( 'zjob_set_status', array( 'id' => $id, 'status' => 'in_progress', 'expected' => 'open' ) );
		$this->of_jobs( 'zjob_worker_complete', array( 'id' => $id ) );
		$this->assertFalse( $this->of_jobs( 'zjob_billed', array( 'id' => $id, 'estimate_id' => 999999 ) )[0], 'no such estimate' );
		$this->assertTrue( $this->of_jobs( 'zjob_billed', array( 'id' => $id, 'estimate_id' => $es ) )[0] );
		$this->assertFalse( $this->of_jobs( 'zjob_billed', array( 'id' => $id, 'estimate_id' => $es ) )[0], 'once' );
		$this->assertSame( array( 'The job for Riley Reed is finished, and has no invoice yet' ), array_column( array_filter( $this->day()['notes'], static function ( $n ) { return 'to_bill' === ( $n['key'] ?? '' ); } ), 'text' ) );
		$this->assertTrue( $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[0] );
		$this->assertNotContains( 'to_bill', array_column( $this->day()['notes'], 'key' ) );
	}

	public function test_they_said_yes_and_it_is_a_job(): void {
		$es = $this->estimate( array( 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ), 'status' => 'sent' ) );
		$no = $this->estimate( array( 'customer_name' => 'Sam Example' ) );
		$at = function () use ( $es, $no ): array { $a = (array) $this->of_jobs( 'zjob_of_estimates', array( 'ids' => "$es,$no,x,0" ) )[1]['at']; ksort( $a ); return $a; };
		$this->assertSame( array( $es => array( 'job' => 0, 'yes' => '' ), $no => array( 'job' => 0, 'yes' => 'unsent' ) ), $at() );
		list( $ok, $is ) = $this->of_jobs( 'zjob_create_from_estimate', array( 'whole' => 1, 'assigned_user_id' => $this->me, 'estimate_id' => $es, 'estimate_num' => 'E-1', 'customer_name' => 'Pat Example', 'customer_phone' => '701-555-0101', 'lines_json' => '[{"description":"Shelf","quantity":2,"unit_price":100}]', 'start_local' => self::on( 4, '09:00' ), 'duration_min' => 120 ) );
		$this->assertTrue( $ok, (string) wp_json_encode( $is ) );
		$this->assertSame( array( true, 'Pat Example' ), array( $is['scheduled'], $is['visit']['name'] ), 'the customer can be told at once' );
		$this->assertStringStartsWith( 'Hi Pat, ', $is['visit']['text'] );
		$this->assertSame( array( $es => array( 'job' => $is['id'], 'yes' => 'yes' ), $no => array( 'job' => 0, 'yes' => 'unsent' ) ), $at() );
		$row = (array) ZEST_Access::row( $es );
		$this->assertSame( array( true, '' ), array( ! empty( $row['accepted_at'] ), trim( (string) $row['notes'] ) ), 'recorded, without a line that the customer would read' );
		$day = $this->day();
		$this->assertSame( 0, array_column( $day['tiles'], 'value', 'key' )['waiting'] );
		$this->assertNotContains( 'no_answer', array_column( $day['notes'], 'key' ), 'and nobody asks them again' );
		$this->assertTrue( $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[0] );
		$this->assertSame( 'billed', $at()[ $es ]['yes'] );
	}

	public function test_they_said_no_and_nobody_is_asked_again(): void {
		$es  = $this->estimate( array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 5 * DAY_IN_SECONDS ) ) );
		$at  = function () use ( $es ): array { $this->day(); $row = (array) ZEST_Access::row( $es ); $s = ZEST_Sheet::state( $row, ...array_merge( ZEST_Deposit_Check::doc_for( $row ), array( $this->me ) ) ); return array( $s['word'], $s['said_no'], $s['may']['send'], $s['may']['invoice'], $s['may']['no'], null === $s['invoice'] ); };
		$say = function ( string $back = '' ) use ( $es ): bool { return $this->page_asks( $this->me, 'zest_said_no', ZEST_NONCE, array( 'id' => $es, 'back' => $back ) )[0]; };
		$this->assertSame( array( 'no_answer' ), array_keys( $this->chased() ) );
		$this->assertTrue( $say() );
		$this->assertSame( array( array( 'Said no', true, false, false, true, true ), array(), 0 ), array( $at(), $this->chased(), array_column( $this->day()['tiles'], 'value', 'key' )['waiting'] ) );
		$this->assertSame( 'no', ( (array) $this->of_jobs( 'zjob_of_estimates', array( 'ids' => (string) $es ) )[1]['at'] )[ $es ]['yes'] );
		$this->assertSame( 'Said no', $this->page_asks( $this->me, 'zest_customer', ZEST_NONCE, array( 'key' => 'e' . $es ) )[1]['papers'][0]['says'] );
		$this->assertTrue( $say( '1' ) );
		$this->assertSame( array( 'Sent', array( 'no_answer' ) ), array( $at()[0], array_keys( $this->chased() ) ), 'open again, as it was' );
		$say();
		do_action( 'zjob_estimate_made_job', $es, $this->me );
		$this->assertSame( array( 'Accepted', false ), array_slice( $at(), 0, 2 ), 'they said yes after all' );
		$this->assertFalse( $say(), 'and what was agreed is no longer a no' );
		update_option( 'zjob_solo_operator', 0 );
		$other = $this->estimate();
		$this->assertFalse( $this->page_asks( $this->me, 'zest_said_no', ZEST_NONCE, array( 'id' => $other ) )[0], 'a team records it with its follow-up' );
	}

	public function test_an_invoice_says_what_its_estimate_says_until_it_is_paid(): void {
		$es  = $this->estimate( array( 'status' => 'accepted', 'customer_email' => 'pat@example.com' ) );
		$in  = (int) $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[1]['id'];
		$row = function () use ( $in ): array { return (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $in ), ARRAY_A ); };
		$add = function ( string $name, string $price ) use ( $es ): array {
			$d = $this->page_asks( $this->me, 'zest_line_edits_load', ZEST_NONCE, array( 'id' => $es ) )[1];
			return $this->page_asks( $this->me, 'zest_line_edits_save', ZEST_NONCE, array( 'id' => $es, 'token' => $d['token'], 'base' => $d['base'], 'changes' => wp_json_encode( array( array( 'type' => 'add', 'name' => $name, 'description' => '', 'qty' => '1', 'rate' => $price ) ) ) ) );
		};
		$this->assertSame( array( 'The invoice for Pat Example is not sent yet' ), array_column( array_filter( $this->day()['notes'], static function ( $n ) { return 'bill_unsent' === ( $n['key'] ?? '' ); } ), 'text' ) );
		$GLOBALS['wpdb']->update( ZEST_DB::invoices_table(), array( 'sent_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $in ) );
		$this->assertNotContains( 'bill_unsent', array_column( $this->day()['notes'], 'key' ) );

		$got = $add( 'Oil the hinges', '15' );
		$this->assertTrue( $got[0], (string) wp_json_encode( $got ) );
		$this->assertSame( sprintf( 'Invoice #%s comes to $215.00 now. Send it again, so the customer has it too.', $row()['invoice_number'] ), $got[1]['invoice'] );
		$this->assertSame( array( 215.0, null, 'sent', 2 ), array( (float) $row()['total_amount'], $row()['sent_at'], $row()['status'], count( json_decode( $row()['items_json'], true ) ) ) );
		$this->assertStringNotContainsString( 'Edited by', (string) $row()['notes'], 'nobody else could have' );

		ZEST_Doc_Renderer::record_payment( $in, 100, 'cash' );
		$add( 'Fix the shelf', '40' );
		$this->assertSame( array( 255.0, 100.0, 'partial' ), array( (float) $row()['total_amount'], (float) $row()['amount_paid'], $row()['status'] ), 'what was paid stays paid' );
		ZEST_Doc_Renderer::record_payment( $in, 155, 'cash' );
		$this->assertArrayNotHasKey( 'invoice', $add( 'One more', '30' )[1] );
		$this->assertSame( array( 255.0, 'paid' ), array( (float) $row()['total_amount'], $row()['status'] ), 'one that is paid keeps what was paid' );
	}

	public function test_what_comes_in_adds_up_before_their_eyes(): void {
		$pay = function ( string $name, int $amount ): string {
			$es = $this->estimate( array( 'customer_name' => $name ) );
			$this->assertTrue( $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[0] );
			return (string) $this->page_asks( $this->me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => $amount, 'method' => 'cash' ) )[1]['message'];
		};
		$this->assertSame( '$50.00 is recorded. $150.00 is still to come. Your first one!', $pay( 'Pat Example', 50 ) );
		$this->assertSame( '$200.00 is recorded. The invoice is paid. That makes $250.00 so far.', $pay( 'Lee Example', 200 ) );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( '$200.00 is recorded. The invoice is paid.', $pay( 'Sam Example', 200 ), 'a team counts elsewhere' );
	}

	public function test_on_a_team_an_invoice_keeps_what_it_was_made_with(): void {
		$es = $this->estimate( array( 'status' => 'accepted' ) );
		$in = (int) $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[1]['id'];
		update_option( 'zjob_solo_operator', 0 );
		$GLOBALS['wpdb']->update( ZEST_DB::estimates_table(), array( 'items_json' => '[{"description":"Shelf","unit_price":300,"quantity":2}]' ), array( 'id' => $es ) );
		$this->assertSame( '', ZEST_Own_Invoice::follow( $es ) );
		$this->assertSame( 200.0, (float) $this->value( 'SELECT total_amount FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $in ) );
	}

	public function test_a_team_records_the_yes_by_hand_as_before(): void {
		update_option( 'zjob_solo_operator', 0 );
		$es = $this->estimate();
		do_action( 'zjob_estimate_made_job', $es, $this->me );
		$this->assertTrue( empty( ZEST_Access::row( $es )['accepted_at'] ) );
	}

	/* ---------------------------------------------------------------- who says nothing, and who does not pay */

	private function chased(): array {
		return array_intersect_key( array_column( $this->day()['notes'], null, 'key' ), array( 'late_pay' => 1, 'no_answer' => 1 ) );
	}

	public function test_whoever_has_an_estimate_for_three_days_is_named_and_the_words_are_a_question(): void {
		$es = $this->estimate( array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ) );
		$this->assertSame( array(), $this->chased(), 'two days are no reason' );
		$GLOBALS['wpdb']->update( ZEST_DB::estimates_table(), array( 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 4 * DAY_IN_SECONDS ) ), array( 'id' => $es ) );
		$this->assertSame( array( 'no_answer' ), array_keys( $this->chased() ) );
		$this->assertSame( array( 'Pat Example has not answered yet. Ask again?', array( 'estimate_id' => $es, 'do' => 'ask' ) ), array( $this->chased()['no_answer']['text'], $this->chased()['no_answer']['open'] ) );
		$this->assertStringStartsWith( 'Hi Pat, did you have a chance to look at your estimate?', ZEST_Own_Text::estimate( (array) ZEST_Access::row( $es ) ) );
		$this->estimate( array( 'customer_name' => 'Sam Example', 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS ) ) );
		$this->assertSame( array( '2 customers have not answered yet', array( 'tab' => 'open' ) ), array( $this->chased()['no_answer']['text'], $this->chased()['no_answer']['open'] ) );
		update_option( 'zjob_solo_operator', 0 );
		$this->assertSame( array(), $this->chased(), 'a team has its own follow-ups' );
	}

	public function test_whoever_has_not_paid_in_time_is_named_with_what_is_owed(): void {
		$es = $this->estimate( array( 'status' => 'accepted' ) );
		$in = (int) $this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[1]['id'];
		$at = static function ( array $set ) use ( $in ) { $GLOBALS['wpdb']->update( ZEST_DB::invoices_table(), $set, array( 'id' => $in ) ); };
		$at( array( 'due_date' => self::on( -3 ), 'sent_at' => null ) );
		$this->assertSame( array(), $this->chased(), 'it never went out' );
		$at( array( 'sent_at' => gmdate( 'Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS ) ) );
		$this->assertSame( array( 'Pat Example has not paid yet: $200.00', array( 'estimate_id' => $es, 'do' => 'bill' ) ), array( $this->chased()['late_pay']['text'], $this->chased()['late_pay']['open'] ) );
		$say = ZEST_Own_Text::invoice( (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $in ), ARRAY_A ), (array) ZEST_Access::row( $es ) );
		$this->assertStringContainsString( 'a friendly reminder of invoice #', $say );
		$this->assertStringContainsString( '$200.00 was due on', $say );
		$at( array( 'due_date' => self::on( 0 ) ) );
		$this->assertSame( array(), $this->chased(), 'on the very day it is not late' );
		$at( array( 'due_date' => self::on( -3 ) ) );
		ZEST_Doc_Renderer::record_payment( $in, 200, 'cash' );
		$this->assertSame( array(), $this->chased() );
	}

	/* ---------------------------------------------------------------- the customers, and what there is so far */

	public function test_everybody_they_worked_for_is_a_customer_that_nobody_typed_in(): void {
		$job = (int) $this->book()[1]['id'];
		$es  = $this->estimate( array( 'customer_name' => 'Riley Reed', 'customer_phone' => '(701) 555-0133', 'billing_doc_num' => 'EST-0001' ) );
		$this->estimate();
		$this->page_asks( $this->me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
		$all = $this->page_asks( $this->me, 'zest_customers', ZEST_NONCE, array() )[1]['people'];
		$this->assertEqualsCanonicalizing( array( 'Riley Reed', 'Pat Example' ), array_column( $all, 'name' ) );
		$hit = $this->page_asks( $this->me, 'zest_customer_find', ZEST_NONCE, array( 'q' => 'ril' ) )[1]['people'];
		$this->assertSame( array( array( 'Riley Reed', '14 Elm St, Fargo' ) ), array_map( static function ( $p ) { return array( $p['name'], $p['more'] ); }, $hit ) );
		foreach ( array( 'j' . $job, 'e' . $es ) as $key ) {
			$one = $this->page_asks( $this->me, 'zest_customer', ZEST_NONCE, array( 'key' => $key ) )[1];
			$this->assertSame( array( '14 Elm St', '$200.00', '', array( $job ), array( $es ), true ), array( $one['person']['street'], $one['owed'], $one['paid'], array_column( $one['visits'], 'job' ), array_column( $one['papers'], 'id' ), $one['papers'][0]['owes'] ) );
		}
		$this->assertFalse( $this->page_asks( $this->me, 'zest_customer', ZEST_NONCE, array( 'key' => 'e999999' ) )[0] );
		$them = $this->person( 'Robin Hale', 'zdz_sales', 'RH' );
		$this->assertSame( array(), $this->page_asks( $them, 'zest_customers', ZEST_NONCE, array() )[1]['people'] ?? array(), 'who does not see every estimate sees no list of everybody' );
		$this->assertSame( array( '2 customers' ), array_values( array_filter( array_map( static function ( $r ) { return $r['says'] . ' ' . $r['label']; }, $this->day()['built'] ), static function ( $s ) { return false !== strpos( $s, 'customer' ); } ) ) );
	}

	/* ---------------------------------------------------------------- the file */

	private function set( string $path, ?array $body = null ): WP_REST_Response {
		$r = new WP_REST_Request( null === $body ? 'GET' : 'POST', '/' . ZDZ_REST_NS . '/setup' . $path );
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $r );
	}

	private function begin_again(): void {
		foreach ( array( ZDZ_Business_Profile::OPTION, ZDZ_Setup_File::DUE, ZDZ_Setup_File::HOURS, ZDZ_Home_Start::CHOICE, ZDZ_Home_Start::APPS, ZDZ_Home_Start::DAY, ZDZ_Home_Start::SOLO ) as $o ) {
			delete_option( $o );
		}
		foreach ( ZDZ_Item_Engine::all() as $i ) {
			ZDZ_Item_Engine::delete_item( $i['id'] );
		}
		ZDZ_Item_Engine::flush();
		ZDZ_Business_Profile::flush();
		wp_update_user( array( 'ID' => $this->me, 'first_name' => '' ) );
	}

	public function test_the_setup_goes_along_and_customers_do_not(): void {
		$this->begin_again();
		ZDZ_Home_Start::choose( 'alone' );
		$this->set( '/business', array( 'name' => 'Oak Street Handyman', 'me' => 'Jo', 'phone' => '701-555-0100' ) );
		$this->set( '/address', array( 'street' => '9 Oak St', 'locality' => 'Fargo', 'region' => 'ND', 'postal' => '58102' ) );
		$this->set( '/pay', array( 'ways' => array( 'Cash', 'Check' ), 'due' => 14 ) );
		$this->set( '/price', array( 'name' => 'Hang a door', 'price' => '95' ) );
		$this->book();
		$this->estimate();
		$is   = $this->set( '/file' )->get_data();
		$text = (string) wp_json_encode( $is['file'] );
		$this->assertSame( 'Oak Street Handyman - Zorderz setup.json', $is['name'] );
		foreach ( array( 'Riley', 'Pat Example', '701-555-0133', 'password', 'user_email', 'nonce', get_userdata( $this->me )->user_email ) as $never ) {
			$this->assertStringNotContainsString( $never, $text );
		}
		$this->begin_again();
		$file = json_decode( $text, true );
		$dry  = $this->set( '/file', array( 'file' => $file, 'dry' => true ) )->get_data();
		$this->assertSame( array( array( 'Oak Street Handyman', '1 price', 'your address', 'Cash, Check' ), false ), array( $dry['says'], ZDZ_Setup::named() ), 'looked at, and nothing changed' );
		$this->assertSame( array(), $this->set( '/file', array( 'file' => $file ) )->get_data()['left'] );
		ZDZ_Business_Profile::flush();
		$now = $this->set( '' )->get_data();
		$this->assertSame( array( 'Oak Street Handyman', 'Jo', '9 Oak St', array( 'Cash', 'Check' ), true ), array( $now['business']['name'], $now['business']['me'], $now['address']['street'], $now['pay'], ZDZ_Home_Start::alone() ) );
		$this->assertSame( array( 'Hang a door' => 95.0 ), array_map( 'floatval', array_column( ZDZ_Setup::prices(), 'price', 'name' ) ) );
		$this->assertSame( '14', (string) get_option( ZDZ_Setup_File::DUE ) );
		$this->assertSame( 400, $this->set( '/file', array( 'file' => array( 'x' => 1 ) ) )->get_status() );
		wp_set_current_user( $this->person( 'Robin Hale', 'zdz_sales' ) );
		$this->assertSame( array( 403, 403 ), array( $this->set( '/file' )->get_status(), $this->set( '/file', array( 'file' => $file ) )->get_status() ), 'the setup is the owner\'s' );
	}

	public function test_what_does_not_pass_is_left_out_by_name_and_the_rest_comes_in(): void {
		$this->begin_again();
		$file = array( 'zorderz_data_bundle' => array( 'format_version' => 1 ), 'options' => array( 'zdz_business_profile' => array( 'identity' => array( 'trading_name' => 'Oak Street Handyman' ), 'contact' => array( 'email' => 'not an address', 'phone' => '701-555-0100' ) ) ), 'mine' => array( 'logo' => 'data:image/png;base64,' . base64_encode( '<?php echo 1;' ) ) );
		$this->assertSame( array( 'not an address', 'the logo' ), $this->set( '/file', array( 'file' => $file ) )->get_data()['left'] );
		$this->assertSame( array( 'Oak Street Handyman', '701-555-0100' ), array( ZDZ_Business_Profile::name(), ZDZ_Business_Profile::get( 'contact.phone' ) ) );
	}

	/* ---------------------------------------------------------------- a note with a day */

	public function test_a_note_comes_back_on_its_day_and_goes_with_done(): void {
		list( $ok, $got ) = $this->page_asks( $this->me, 'znote_add', ZNOTE_NONCE, array( 'body' => 'Call Pat tomorrow' ) );
		$this->assertTrue( $ok, (string) wp_json_encode( $got ) );
		$id  = (int) $got['note']['id'];
		$row = (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . self::t( 'zdz_notes' ) . ' WHERE id = %d', $id ), ARRAY_A );
		$this->assertSame( self::on( 1 ), substr( (string) ( $row['remind_on'] ?? $row['when_date'] ?? '' ), 0, 10 ), (string) wp_json_encode( $row ) );
		$this->assertNotContains( 'Call Pat today', array_column( $this->day()['notes'], 'text' ) );
		ZNOTE_Notes::set_when( $this->me, $id, 'date', self::on( 0 ), 'said' );
		$mine = array_values( array_filter( $this->day()['notes'], static function ( $n ) { return 'zdz-notes' === $n['app']; } ) );
		$this->assertSame( array( array( 'Call Pat today', array( 'note' => $id ) ) ), array_map( static function ( $n ) { return array( $n['text'], $n['open'] ); }, $mine ) );
		$this->assertTrue( $this->page_asks( $this->me, 'znote_done', ZNOTE_NONCE, array( 'id' => $id, 'done' => 1 ) )[0] );
		$this->assertSame( array(), array_filter( $this->day()['notes'], static function ( $n ) { return 'zdz-notes' === $n['app']; } ) );
	}
}
