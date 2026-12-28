<?php
/**
 * An appointment and its Project, end to end: the Schedule's editor asks, Jobs answers, and the reference is written and
 * taken back in the database. And one Project's jobs, read as a person's own list narrowed.
 *
 * @package Zorderz\Tests
 */

final class AppointmentProjectTest extends ZDZ_Database_Case {

	private $admin;
	private $sales;
	private $tech;

	public function set_up() {
		parent::set_up();
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Alex Example' ) );
		$this->sales = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Jordan Example' ) );
		$this->tech  = self::factory()->user->create( array( 'role' => 'zdz_tech', 'display_name' => 'Sam Example' ) );
		foreach ( array( $this->sales, $this->tech ) as $uid ) {
			get_userdata( $uid )->add_cap( 'zdz_access_app' );
		}
		$this->new_request();
	}

	public function tear_down() {
		$this->new_request(); // the next test has other people
		parent::tear_down();
	}

	/** Who works here, and whose initials are whose, is read once a request, and each test is one. */
	private function new_request(): void {
		ZJOB_Scope::flush_memo();
		foreach ( array( array( 'ZDZ_Party', 'memo', array() ), array( 'ZEST_Salesperson', 'code_map', null ) ) as list( $class, $name, $empty ) ) {
			$kept = new ReflectionProperty( $class, $name );
			$kept->setAccessible( true );
			$kept->setValue( null, $empty );
		}
	}

	/** A Project of an estimate this person made, for a customer at an address. */
	private function project( int $by, string $name, string $street ): string {
		$now = gmdate( 'Y-m-d H:i:s' );
		$est = $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_by' => $by, 'created_at' => $now, 'customer_name' => $name, 'customer_street' => $street, 'customer_city' => 'Springfield' ) );
		$pid = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $est, 'created_by' => $by ) );
		$this->job( $by, array( 'estimate_id' => $est, 'customer_name' => $name, 'customer_address' => $street . ', Springfield' ) );
		return $pid;
	}

	private function job( int $by, array $more ): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		return $this->put( 'zdz_jobs', $more + array( 'status' => 'open', 'created_by' => $by, 'assigned_user_id' => $this->tech, 'created_at' => $now, 'updated_at' => $now ) );
	}

	private function appointment( int $by, array $more = array() ): int {
		$res = ZSCH_Appointments::create( $by, $more + array( 'title' => 'Casey Exampleton', 'start_local' => '2027-03-10 09:00:00', 'end_local' => '2027-03-10 11:00:00', 'calendar_scope' => 'shared' ) );
		$this->assertTrue( $res['success'], (string) ( $res['error'] ?? '' ) );
		return (int) $res['id'];
	}

	public function test_an_appointment_is_offered_attached_and_taken_off(): void {
		$pid  = $this->project( $this->admin, 'Casey Exampleton', '12 Example Street' );
		$appt = $this->appointment( $this->admin );
		$is   = ZSCH_Editor::project_of( $appt, $this->admin );
		$this->assertNull( $is['linked'] );
		$this->assertTrue( $is['can'] );
		$this->assertSame( array( $pid ), array_column( $is['suggestions'], 'id' ), 'by the customer in its title, with its whole text id' );
		$this->assertSame( 0, $is['suggestions'][0]['appointment_id'] );

		$got = ZSCH_Editor::attach( $appt, $pid, $this->admin );
		$this->assertTrue( $got['success'], (string) ( $got['error'] ?? '' ) );
		$this->assertSame( array( $pid, 'Casey Exampleton', 'install' ), array( $got['linked']['id'], $got['linked']['name'], $got['linked']['kind'] ) );
		$this->assertSame( '12 Example Street, Springfield', ZSCH_Appointments::get_raw( $appt )['location'], 'a place nobody had typed' );
		$this->assertSame( array( 'location' => '12 Example Street, Springfield' ), (array) $got['filled'] );
		$this->assertSame( $appt, Zjob_Appointment_Link::appointment_for( $pid ) );
		$this->assertTrue( ZSCH_Editor::attach( $appt, $pid, $this->admin )['success'], 'the same press again' );

		$other = $this->appointment( $this->admin, array( 'title' => 'Casey', 'location' => 'The yard' ) );
		$this->assertSame( $appt, ZSCH_Editor::project_of( $other, $this->admin )['suggestions'][0]['appointment_id'], 'one that has its visit says so' );

		$off = ZSCH_Editor::detach( $appt, $this->admin );
		$this->assertTrue( $off['success'] );
		$this->assertNull( $off['linked'] );
		$this->assertSame( 0, Zjob_Appointment_Link::appointment_for( $pid ) );
		$this->assertNotNull( ZSCH_Appointments::get_raw( $appt ), 'the appointment stays' );
		$this->assertTrue( ZSCH_Editor::detach( $appt, $this->admin )['success'], 'nothing to take off is no fault' );
	}

	public function test_nobody_reads_or_changes_what_is_not_theirs(): void {
		$pid  = $this->project( $this->admin, 'Casey Exampleton', '12 Example Street' );
		$appt = $this->appointment( $this->admin );
		$this->assertFalse( ZSCH_Editor::attach( $appt, $pid, $this->sales )['success'], 'neither the project nor the appointment is theirs' );
		$mine = $this->appointment( $this->sales );
		$no   = ZSCH_Editor::attach( $mine, $pid, $this->sales );
		$this->assertSame( array( false, 'That project is not available on your account.' ), array( $no['success'], $no['error'] ) );
		$this->assertSame( $no, ZSCH_Editor::attach( $mine, '01J8ZQ4T7M0000000000000009', $this->sales ), 'one that is not there reads the same' );
		$this->assertSame( array(), ZSCH_Editor::project_of( $mine, $this->sales )['suggestions'] );

		ZSCH_Editor::attach( $appt, $pid, $this->admin );
		$stranger = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		get_userdata( $stranger )->add_cap( 'zdz_access_app' );
		$seen = ZSCH_Editor::project_of( $appt, $stranger );
		$this->assertSame( array( null, true, false ), array( $seen['linked'], $seen['held'], $seen['can'] ), 'on a project they cannot open: said, never named' );
		$this->assertStringNotContainsString( 'Exampleton', (string) wp_json_encode( $seen ) );
		$this->assertFalse( ZSCH_Editor::detach( $appt, $this->sales )['success'] );
		$this->assertSame( $appt, Zjob_Appointment_Link::appointment_for( $pid ) );

		$private = $this->appointment( $this->admin, array( 'calendar_scope' => 'personal' ) );
		$this->assertSame( ZSCH_Editor::project_of( 999999, $this->sales ), ZSCH_Editor::project_of( $private, $this->sales ), 'one they may not see answers like one that is not there' );
	}

	public function test_an_appointment_is_never_moved_from_one_project_to_another_by_a_late_press(): void {
		$one  = $this->project( $this->admin, 'Casey Exampleton', '12 Example Street' );
		$two  = $this->project( $this->admin, 'Riley Sample', '14 Example Street' );
		$appt = $this->appointment( $this->admin );
		ZSCH_Editor::attach( $appt, $one, $this->admin );
		$no = ZSCH_Editor::attach( $appt, $two, $this->admin );
		$this->assertFalse( $no['success'] );
		$this->assertStringContainsString( 'another project already', $no['error'] );
		$this->assertSame( array( $appt, 0 ), array( Zjob_Appointment_Link::appointment_for( $one ), Zjob_Appointment_Link::appointment_for( $two ) ) );
	}

	public function test_one_projects_jobs_are_the_persons_own_list_narrowed(): void {
		$pid = $this->project( $this->sales, 'Casey Exampleton', '12 Example Street' );
		$this->job( $this->sales, array( 'customer_name' => 'Riley Sample' ) );
		$ask = static function ( int $uid ) use ( $pid ) {
			$m = new ReflectionMethod( 'ZJOB_AJAX', 'project_jobs' );
			$m->setAccessible( true );
			return $m->invoke( null, $uid, $pid );
		};
		list( $rows, $label ) = $ask( $this->tech );
		$this->assertSame( array( 'Casey Exampleton' ), array_column( $rows, 'customer_name' ) );
		$this->assertSame( array( $pid, 'Casey Exampleton' ), array( $label['id'], $label['name'] ) );
		$this->assertNotSame( '', $label['code'] );
		$stranger = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		$this->assertSame( array( array(), null ), $ask( $stranger ) );
	}

	public function test_who_is_free_at_a_time(): void {
		$appt = $this->appointment( $this->admin );
		$this->assertSame( array( $this->tech ), ZSCH_Participants::add( $this->admin, $appt, array( $this->tech ) )['added'] );
		$free = ZSCH_Booking::free_at( array( $this->tech, $this->sales ), '2027-03-10 10:00', '2027-03-10 12:00' );
		$this->assertSame( array( 'busy', 'free' ), array( $free[ $this->tech ]['state'], $free[ $this->sales ]['state'] ) );
	}

	public function test_which_jobs_have_a_code_kept(): void {
		$job = $this->job( $this->admin, array( 'customer_name' => 'Casey Exampleton' ) );
		$this->put( 'zdz_sealed', array( 'kind' => 'gate', 'sealed' => 'v1:x', 'scope_type' => 'job', 'scope_id' => (string) $job, 'created_by' => $this->admin, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$cards = ZJOB_Sealed::on_cards( array( array( 'id' => $job ), array( 'id' => $job + 1 ) ), $this->admin );
		$this->assertSame( array( 1, 0 ), array( count( $cards[0]['sealed'] ), count( $cards[1]['sealed'] ) ) );
	}
}
