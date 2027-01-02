<?php
/**
 * What a first week brings somebody who works alone, against a real database: work over several days, a clock that was forgotten, a
 * number that was wrong, a payment noted by mistake, an estimate that was only a try, a customer without a phone number, a
 * deposit, and a discount that the customer's text has to say.
 *
 * @package Zorderz\Tests
 */

final class OnePersonsWeekTest extends ZDZ_Database_Case {

	private $me;
	private $mails = array();

	public function set_up() {
		parent::set_up();
		update_option( 'timezone_string', 'America/Chicago' );
		ZDZ_Business_Profile::flush();
		$this->me = $this->person( 'Jo Reed', 'administrator' );
		wp_set_current_user( $this->me );
		ZDZ_Home_Start::choose( 'alone' );
		ZDZ_Business_Profile::set( array( 'identity' => array( 'trading_name' => 'Oak Street Handyman' ) ), 'setup' );
		ZEST_Deposit_Limit::reset();
		$this->mails = array();
		add_filter( 'pre_wp_mail', array( $this, 'post' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'pre_wp_mail', array( $this, 'post' ), 10 );
		ZEST_Deposit_Limit::reset();
		parent::tear_down();
	}

	/** Filter pre_wp_mail: nothing leaves this test. */
	public function post( $is, $mail ) {
		$this->mails[] = $mail;
		return true;
	}

	/** A day from now on, on the business's clock. */
	private static function on( int $days, string $time = '' ): string {
		return wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS ) . ( '' !== $time ? ' ' . $time : '' );
	}

	private function of_jobs( string $action, array $post ): array {
		return $this->page_asks( $this->me, $action, ZJOB_NONCE, $post );
	}

	private function of_estimates( string $action, array $post ): array {
		return $this->page_asks( $this->me, $action, ZEST_NONCE, $post );
	}

	private function book( array $more = array() ): int {
		list( $ok, $is ) = $this->of_jobs( 'zjob_book', $more + array( 'name' => 'Riley Reed', 'phone' => '701-555-0133', 'email' => '', 'address' => '14 Elm St, Fargo, ND 58102', 'what' => 'Fix the back gate', 'start_local' => self::on( 2, '10:00' ), 'duration_min' => 60, 'sure' => '1' ) );
		$this->assertTrue( $ok, (string) wp_json_encode( $is ) );
		return (int) $is['id'];
	}

	private function start( int $job ): void {
		$this->assertTrue( $this->of_jobs( 'zjob_set_status', array( 'id' => $job, 'status' => 'in_progress', 'expected' => 'open' ) )[0] );
	}

	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Riley Reed', 'customer_phone' => '701-555-0133', 'customer_email' => '', 'items_json' => '[{"description":"Shelf","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'doc_type' => 'estimate', 'status' => 'created', 'created_by' => $this->me, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/** They said yes, and it is a job with its day: its id. */
	private function job_of( int $estimate, string $name = 'Riley Reed' ): int {
		list( $ok, $is ) = $this->of_jobs( 'zjob_create_from_estimate', array( 'whole' => 1, 'assigned_user_id' => $this->me, 'estimate_id' => $estimate, 'estimate_num' => 'E-1', 'customer_name' => $name, 'customer_phone' => '701-555-0133', 'lines_json' => '[{"description":"Shelf","quantity":2,"unit_price":100},{"description":"Discount","quantity":1,"unit_price":-10}]', 'start_local' => self::on( 4, '09:00' ), 'duration_min' => 120 ) );
		$this->assertTrue( $ok, (string) wp_json_encode( $is ) );
		return (int) $is['id'];
	}

	private function bill( int $estimate ): array {
		$this->assertTrue( $this->of_estimates( 'zest_make_invoice', array( 'id' => $estimate ) )[0] );
		return $this->invoice_of( $estimate );
	}

	private function invoice_of( int $estimate ): array {
		return (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . ZEST_DB::invoices_table() . ' WHERE source_estimate_id = %d', $estimate ), ARRAY_A );
	}

	private function state( int $estimate ): array {
		$row = (array) ZEST_Access::row( $estimate );
		return ZEST_Sheet::state( $row, ...array_merge( ZEST_Deposit_Check::doc_for( $row ), array( $this->me ) ) );
	}

	private function day(): array {
		wp_set_current_user( $this->me );
		return ZDZ_Home_Start::day( $this->me, time() );
	}

	/** What home says, by its key. */
	private function notes(): array {
		return array_column( $this->day()['notes'], null, 'key' );
	}

	private function hours( string $path, ?array $body = null ): WP_REST_Response {
		$r = new WP_REST_Request( null === $body ? 'GET' : 'POST', '/' . ZHR_REST::ns() . ZHR_REST::BASE . '/by-job' . $path );
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $r );
	}

	/** The running clock, as if it had begun then. */
	private function began( string $local ): void {
		$run = ZHR_DB::running( $this->me );
		$this->assertIsArray( $run );
		$GLOBALS['wpdb']->update( ZHR_DB::t_entries(), array( 'start_at' => $local . ':00', 'work_date' => substr( $local, 0, 10 ) ), array( 'id' => $run['id'] ) );
	}

	public function test_home_says_their_name_from_the_moment_it_was_typed(): void {
		$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/setup/business' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( array( 'name' => 'Oak Street Handyman', 'me' => 'Joanna', 'phone' => '' ) ) );
		$d = rest_do_request( $r )->get_data();
		$this->assertSame( array( 'Joanna', 'Oak Street Handyman' ), array( $d['me'], $d['called'] ) );
	}

	/* ---------------------------------------------------------------- the work and its hours */

	public function test_work_that_goes_on_another_day(): void {
		update_option( ZHR_By_Job::OPTION, '1' );
		$id = $this->book();
		$this->assertFalse( $this->of_jobs( 'zjob_pause', array( 'id' => $id ) )[0], 'nothing was begun' );
		$this->start( $id );
		$GLOBALS['wpdb']->update( ZHR_DB::t_entries(), array( 'start_at' => ZHR_Time::local( time() - 90 * 60 ) ), array( 'id' => ZHR_DB::running( $this->me )['id'] ) );
		$this->assertTrue( $this->of_jobs( 'zjob_pause', array( 'id' => $id ) )[0] );
		$this->assertSame( array( 'open', null ), array( ZJOB_Jobs::get( $id )['status'], ZHR_DB::running( $this->me ) ) );
		$this->assertSame( '1 h 30 min', $this->of_jobs( 'zjob_visit', array( 'id' => $id ) )[1]['took'] );
		$go = $this->of_jobs( 'zjob_move', array( 'id' => $id, 'how' => 'on', 'start_local' => self::on( 3, '09:00' ), 'duration_min' => 60 ) );
		$this->assertSame( array( true, true ), array( $go[0], $go[1]['moved'] ) );
		$this->assertMatchesRegularExpression( '/^Hi Riley, this is Jo from Oak Street Handyman\. I will be back on \w+, \w+ \d+ at 9:00 am\./', $this->of_jobs( 'zjob_visit', array( 'id' => $id, 'how' => 'on' ) )[1]['text'] );
		$this->assertStringContainsString( 'I will be back on', $go[1]['text'] );
	}

	public function test_a_clock_that_was_forgotten_is_asked_about_once_and_nothing_of_the_day_is_lost(): void {
		update_option( ZHR_By_Job::OPTION, '1' );
		$a = $this->book( array( 'start_local' => self::on( -1, '14:00' ) ) );
		$this->start( $a );
		$this->began( self::on( -1, '00:05' ) );   // a day ago or more, whatever time it is now: soon after midnight a clock of the afternoon is not late yet
		$this->assertSame( array( 'Your clock still runs from yesterday. When did you finish?', false ), array( $this->notes()['clock_open']['text'], isset( $this->notes()['late'] ) ), 'one question about one visit' );
		$open = $this->hours( '/open' )->get_data()['open'];
		$this->assertSame( array( $a, true ), array( $open['job'], false !== strpos( $open['says'], '(Riley Reed)' ) ) );

		$b = $this->book( array( 'name' => 'Pat Example', 'start_local' => wp_date( 'Y-m-d H:i', time() + 600 ) ) );
		$this->start( $b );
		$this->assertSame( 'job:' . $a, ZHR_DB::running( $this->me )['source_ref'], 'no second clock runs beside it' );
		foreach ( array( '' => 'Type the time you finished.', '00:04' => 'That is before you started, or more than 16 hours after it.' ) as $time => $no ) {
			$r = $this->hours( '/finish', array( 'id' => $open['id'], 'time' => $time ) );
			$this->assertSame( array( 400, $no ), array( $r->get_status(), $r->get_data()['message'] ) );
		}
		$this->assertSame( 'Saved: 2 h 15 min.', $this->hours( '/finish', array( 'id' => $open['id'], 'time' => '02:20' ) )->get_data()['says'] );
		$this->assertSame( 'job:' . $b, ZHR_DB::running( $this->me )['source_ref'], 'and the job of today has its clock' );
		$this->assertSame( 409, $this->hours( '/finish', array( 'id' => $open['id'], 'time' => '02:20' ) )->get_status(), 'once' );

		$this->assertTrue( $this->of_jobs( 'zjob_pause', array( 'id' => $a ) )[0], '"Not done yet"' );
		$this->assertSame( array( 'open', 'job:' . $b ), array( ZJOB_Jobs::get( $a )['status'], ZHR_DB::running( $this->me )['source_ref'] ), 'the clock of the other job goes on' );
		$this->assertSame( array( null, false, true ), array( $this->hours( '/open' )->get_data()['open'], isset( $this->notes()['clock_open'] ), isset( $this->notes()['late'] ) ) );
		$this->assertSame( '2 h 15 min', $this->of_jobs( 'zjob_visit', array( 'id' => $a ) )[1]['took'] );
	}

	/* ---------------------------------------------------------------- what was wrong, and is put right once */

	public function test_a_visit_is_put_right_in_one_place_and_its_papers_follow(): void {
		$es  = $this->estimate( array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s' ), 'customer_street' => '14 Elm St', 'customer_city' => 'Fargo', 'customer_state' => 'ND', 'customer_zip' => '58102' ) );
		$job = $this->job_of( $es );
		$this->bill( $es );
		$at  = self::on( 4, '09:00' );
		$is  = $this->of_jobs( 'zjob_move', array( 'id' => $job, 'start_local' => $at, 'duration_min' => 120, 'name' => 'Riley B. Reed', 'phone' => '701-555-0188' ) );
		$this->assertSame( array( true, false, 'Riley B. Reed' ), array( $is[0], $is[1]['moved'], $is[1]['name'] ), 'the same time, so nobody has to be told' );
		$row = (array) ZEST_Access::row( $es );
		$this->assertSame( array( 'Riley B. Reed', '701-555-0188', '14 Elm St' ), array( $row['customer_name'], $row['customer_phone'], $row['customer_street'] ), 'what was not touched stays' );
		$this->assertSame( array( 'Riley B. Reed', '701-555-0188' ), array( $this->invoice_of( $es )['customer_name'], $this->invoice_of( $es )['customer_phone'] ) );
		$this->assertStringContainsString( 'Riley B. Reed', (string) $this->value( 'SELECT title FROM ' . $GLOBALS['wpdb']->prefix . 'zsch_appointments ORDER BY id DESC LIMIT 1' ), 'and the calendar' );

		$this->assertTrue( $this->of_estimates( 'zest_sheet_customer', array( 'id' => $es, 'seen' => ZEST_Sheet_Customer::print_of( $row ), 'name' => 'Riley Reed', 'street' => '16 Elm St', 'sure' => '1' ) )[0] );
		$now = ZJOB_Jobs::get( $job );
		$this->assertSame( array( 'Riley Reed', '701-555-0188' ), array( $now['customer_name'], $now['customer_phone'] ), 'the other way round too' );
		$this->assertStringContainsString( '16 Elm St', (string) $now['customer_address'] );
		$no = $this->of_jobs( 'zjob_move', array( 'id' => $job, 'start_local' => $at, 'duration_min' => 120, 'name' => '', 'phone' => '' ) );
		$this->assertSame( array( false, 'name' ), array( $no[0], $no[1]['field'] ) );
	}

	public function test_a_payment_that_was_noted_by_mistake(): void {
		$es  = $this->estimate( array( 'status' => 'accepted' ) );
		$this->bill( $es );
		$pay = function ( string $much ) use ( $es ): array { return $this->of_estimates( 'zest_invoice_paid', array( 'id' => $es, 'amount' => $much, 'method' => 'cash' ) ); };
		$pay( '50' );
		$pay( '150' );
		$last = $this->state( $es )['invoice']['facts']['last'];
		$this->assertSame( array( 150.0, 'cash' ), array( $last['amount'], $last['method'] ) );
		$back = function ( int $id ) use ( $es ): array { return $this->of_estimates( 'zest_invoice_unpaid', array( 'id' => $es, 'payment' => $id ) ); };
		$got  = $back( $last['id'] );
		$this->assertSame( array( true, '$150.00 is taken back. $150.00 is still to come.' ), array( $got[0], $got[1]['message'] ) );
		$this->assertFalse( $back( $last['id'] )[0], 'once' );
		$f = $this->state( $es )['invoice']['facts'];
		$this->assertSame( array( 150.0, 50.0, 50.0 ), array( $f['owed'], $f['paid'], $f['last']['amount'] ), 'the one before it is the last one now' );
		$this->assertSame( 150.0, (float) array_column( $this->day()['tiles'], 'value', 'key' )['owed'] );
		$this->assertTrue( $back( $f['last']['id'] )[0] );
		$this->assertNull( $this->state( $es )['invoice']['facts']['last'] );
		$this->assertSame( array( 'sent', 0.0 ), array( $this->invoice_of( $es )['status'], (float) $this->invoice_of( $es )['amount_paid'] ) );
	}

	public function test_an_estimate_that_was_only_a_try_goes_with_all_that_hangs_on_it_and_comes_back(): void {
		$es  = $this->estimate( array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s' ), 'billing_doc_num' => 'EST-0001' ) );
		$job = $this->job_of( $es );
		$this->bill( $es );
		$this->of_estimates( 'zest_invoice_paid', array( 'id' => $es, 'amount' => '200', 'method' => 'cash' ) );
		$word = function () use ( $es ): array { $this->day(); $r = array_column( ZEST_Book_Ajax::estimates( $this->me )['rows'], null, 'id' )[ $es ]; return array( $r['word'], $r['status'] ); };
		$sum  = function (): array { return array_column( $this->day()['built'], 'says', 'key' ); };
		$this->assertSame( array( array( 'Paid', 'converted' ), '$200.00' ), array( $word(), $sum()['in'] ?? current( $sum() ) ) );
		$off = function ( string $back = '' ) use ( $es ): array { return $this->of_estimates( 'zest_sheet_off', array( 'id' => $es, 'back' => $back ) ); };
		$this->assertTrue( $off()[0] );
		$this->assertSame( array( 'void', 'void', 'cancelled' ), array( ZEST_Access::row( $es )['status'], $this->invoice_of( $es )['status'], ZJOB_Jobs::get( $job )['status'] ) );
		$this->assertSame( array( array( 'Off the lists', 'void' ), 'Off the lists', array(), 0 ), array( $word(), $this->state( $es )['word'], $this->day()['built'], count( ZSCH_Appointments::busy_rows_for( array( $this->me ), gmdate( 'Y-m-d H:i:s' ), gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ) ) ) ) );
		$this->assertSame( 'off', ( (array) $this->of_jobs( 'zjob_of_estimates', array( 'ids' => (string) $es ) )[1]['at'] )[ $es ]['yes'], 'no job is made of it' );
		$this->assertTrue( $off( '1' )[0] );
		$this->assertSame( array( 'converted', 'paid', 'open' ), array( ZEST_Access::row( $es )['status'], $this->invoice_of( $es )['status'], ZJOB_Jobs::get( $job )['status'] ) );
		$this->assertSame( array( 'Paid', 'converted' ), $word() );
	}

	/* ---------------------------------------------------------------- nobody to text */

	public function test_a_customer_without_a_number_is_told_by_email(): void {
		$id  = $this->book( array( 'phone' => '', 'email' => 'riley@example.com' ) );
		$say = $this->of_jobs( 'zjob_visit', array( 'id' => $id ) )[1]['text'];
		$to  = function ( array $more ) use ( $id ): array { return $this->of_jobs( 'zjob_tell', $more + array( 'id' => $id, 'to' => 'riley@example.com', 'text' => 'Hi Riley' ) ); };
		$this->assertFalse( $to( array( 'to' => 'else@example.com' ) )[0], 'to nobody but the address it has' );
		$this->assertFalse( $to( array( 'text' => '' ) )[0] );
		$this->assertSame( array(), $this->mails );
		$this->assertTrue( $to( array( 'text' => $say ) )[0] );
		$this->assertTrue( $to( array( 'text' => $say ) )[0], 'pressed twice' );
		$this->assertCount( 1, $this->mails, 'is one email' );
		$this->assertSame( 'riley@example.com', implode( '', (array) $this->mails[0]['to'] ) );
		$this->assertMatchesRegularExpression( '/^Your visit on \w+, \w+ \d+ at 10:00 am$/', $this->mails[0]['subject'] );
		$this->assertStringContainsString( 'Your visit is booked for', $this->mails[0]['message'] );
	}

	/* ---------------------------------------------------------------- money before the work, and money that comes off */

	public function test_a_deposit_is_noted_on_the_invoice_and_nobody_is_urged_before_the_work(): void {
		$es  = $this->estimate( array( 'status' => 'sent', 'sent_at' => gmdate( 'Y-m-d H:i:s' ), 'notes' => 'Park in the back. Deposit: $60, due when you approve this estimate. Balance due upon completion.' ) );
		$job = $this->job_of( $es );
		$this->assertSame( "2 \u{00D7} Shelf", ZJOB_Jobs::get( $job )['notes'], 'a discount is no work' );
		$this->assertSame( 60.0, $this->state( $es )['deposit'] );
		$in = $this->bill( $es );
		$this->assertSame( 'Park in the back.', ZEST_Doc_Renderer::from_invoice_row( $in )['notes'], 'it asks for nothing twice' );
		$this->assertArrayHasKey( 'bill_unsent', $this->notes() );
		$this->of_estimates( 'zest_invoice_paid', array( 'id' => $es, 'amount' => '60', 'method' => 'check' ) );
		$this->assertArrayNotHasKey( 'bill_unsent', $this->notes(), 'it goes out once the work is done' );
		$bill = function () use ( $job ): array { return array_values( (array) $this->of_jobs( 'zjob_visit', array( 'id' => $job ) )[1]['bill'] ); };
		$this->assertEquals( array( 140, '$140.00', false ), $bill() );
		$this->start( $job );
		$this->assertTrue( $this->of_jobs( 'zjob_worker_complete', array( 'id' => $job ) )[0] );
		$this->assertArrayHasKey( 'bill_unsent', $this->notes() );
		$text = ZEST_Own_Text::invoice( $this->invoice_of( $es ), (array) ZEST_Access::row( $es ) );
		$this->assertStringContainsString( "2 x Shelf: \$200.00\nTotal: \$200.00\nPaid: \$60.00\n\$140.00 is due", $text );
		$this->of_estimates( 'zest_invoice_paid', array( 'id' => $es, 'amount' => '140', 'method' => 'check' ) );
		$this->assertEquals( array( 0, '$0.00', false ), $bill(), 'nothing is asked at the end' );
		$this->assertStringContainsString( "Total: \$200.00\nIt is paid in full. Thank you.", ZEST_Own_Text::invoice( $this->invoice_of( $es ), (array) ZEST_Access::row( $es ) ) );
	}

	public function test_what_comes_off_stands_in_the_text_so_that_it_adds_up(): void {
		$es   = $this->estimate( array( 'items_json' => '[{"description":"Shelf","unit_price":100,"quantity":2},{"description":"Discount 10%","unit_price":-20,"quantity":1,"is_discount":true}]', 'tax_amount' => 14.4 ) );
		$text = ZEST_Own_Text::estimate( (array) ZEST_Access::row( $es ) );
		$this->assertStringContainsString( "2 x Shelf: \$200.00\nDiscount 10%: -\$20.00\nTax: \$14.40\nTotal: \$194.40", $text );
	}

	public function test_so_many_of_a_measure_reads_as_it_was_said_on_the_job_and_in_the_text(): void {
		$es = $this->estimate( array( 'items_json' => wp_json_encode( array( array( 'description' => 'Paint fence (per sq ft)', 'quantity' => 300, 'unit_price' => 2.5 ), array( 'description' => 'Labor (per hour)', 'quantity' => 3, 'unit_price' => 65 ), array( 'description' => 'Doors', 'quantity' => 2, 'unit_price' => 45 ) ) ) ) );
		$this->assertStringContainsString( "Paint fence (300 sq ft): \$750.00\nLabor (3 hours): \$195.00\n2 x Doors: \$90.00", ZEST_Own_Text::estimate( (array) ZEST_Access::row( $es ) ) );
		$said = ZJOB_Ajax::one_line( array( array( 'description' => 'Paint fence (per sq ft)', 'quantity' => 300, 'unit_price' => 2.5 ), array( 'description' => 'Doors', 'quantity' => 2, 'unit_price' => 45 ) ) );
		$this->assertSame( array( 'Paint fence (300 sq ft)', "Paint fence (300 sq ft)\n2 × Doors" ), array( $said['description'], $said['said'] ) );
	}

	public function test_a_deposit_that_got_too_big_is_one_press_and_where_nobody_knows_the_place_it_holds_nothing_up(): void {
		$es    = $this->estimate( array( 'items_json' => '[{"description":"Deck","unit_price":1000,"quantity":1}]', 'notes' => 'Deposit: $400, due when you approve this estimate. Balance due upon completion.' ) );
		$check = function () use ( $es ): array { ZEST_Deposit_Limit::reset(); return (array) $this->of_estimates( 'zest_dep_check', array( 'id' => $es ) )[1]; };
		$ready = function () use ( $es ): ?array { ZEST_Deposit_Limit::reset(); $row = (array) ZEST_Access::row( $es ); return ZEST_Deposit_Check::refusal( $row, ZEST_Deposit_Check::doc_for( $row )[0], 'sent', $this->me ); };
		$this->assertNull( $ready() );
		$is = $check();
		$this->assertSame( array( 0, array() ), array( $is['sure'], $is['findings'] ) );
		update_option( ZEST_Deposit_Limit::HOUSE_OPT, array( 'percent' => 10 ) );
		$is = $check();
		$this->assertSame( array( 'says' => 'By your own rule, a deposit is at most 10% of the price.', 'button' => 'Make it $100' ), $is['one'] );
		$this->assertSame( 'By your own rule, a deposit is at most 10% of the price. Press "Make it $100" first.', $ready()['message'] );
		ZEST_Deposit_Limit::reset();
		$got = $this->of_estimates( 'zest_dep_fix', array( 'id' => $es, 'step' => 'one' ) );
		$this->assertSame( array( true, 'The deposit is $100 now.' ), array( $got[0], $got[1]['message'] ) );
		$this->assertSame( 'Deposit: $100, due when you approve this estimate. Balance due upon completion.', ZEST_Access::row( $es )['notes'] );
		$this->assertSame( array( null, array() ), array( $ready(), $check()['findings'] ) );
		update_option( 'zjob_solo_operator', 0 );
		$this->assertArrayNotHasKey( 'one', $check(), 'an office has its own way' );
	}
}
