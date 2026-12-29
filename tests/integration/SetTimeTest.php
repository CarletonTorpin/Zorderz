<?php
/**
 * Who sets the time of a job and of a visit, and who asks for another one: the Schedule and Jobs together, in the database.
 *
 *   - Whoever does a job sets its time while nobody else has. A time somebody else set stays until somebody in charge says yes.
 *   - The rule holds on every road: the card, the booking sheet, the calendar's editor, the week, a mailbox, the links.
 *   - The business may have it otherwise: everybody moves their own, or only whoever is in charge sets a time.
 *
 * @package Zorderz\Tests
 */

final class SetTimeTest extends ZDZ_Database_Case {

	const MUST = 'zsch_must_ask';

	/** @var int an administrator, somebody of the office, two who do the work, and the crew lead of the first. */
	private $boss, $office, $sam, $robin, $lead;

	public function set_up() {
		parent::set_up();
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		$this->boss   = $this->person( 'Alex Example', 'administrator' );
		$this->office = $this->person( 'Jordan Example', 'zdz_sales' );
		$this->sam    = $this->person( 'Sam Example', 'zdz_tech' );
		$this->robin  = $this->person( 'Robin Example', 'zdz_tech' );
		$this->lead   = $this->person( 'Riley Example', 'zdz_tech' );
		foreach ( array( $this->office, $this->sam, $this->robin, $this->lead ) as $uid ) {
			get_userdata( $uid )->add_cap( 'zdz_access_app' );
			update_user_meta( $uid, 'zdz_allowed_apps', array( 'jobs', 'scheduler', 'projects' ) );
		}
		update_user_meta( $this->lead, 'zdz_data_permissions', array( 'lead_crew' => 'allow' ) );
		update_user_meta( $this->lead, 'zdz_crew_members', array( $this->sam ) );
		update_user_meta( $this->sam, 'zdz_reports_to', $this->lead );
		self::forget();
		wp_set_current_user( $this->boss );
	}

	public function tear_down() {
		parent::tear_down();
		self::forget();
		ZSCH_Time_Ask::$now = null;
		$_POST              = array();
		$_REQUEST           = array();
	}

	private static function forget(): void {
		ZDZ_Data_Permissions::flush_cache();
		ZJOB_Scope::flush_memo();
		ZDZ_Party::forget();
		foreach ( array( 'ZJOB_Project_PV_Test', 'ZJOB_Visits' ) as $class ) {
			$class::flush_memo();
		}
	}

	/* ── shorthand ───────────────────────────────────────────────────────────── */

	/** A working day some days ahead, on the business's clock. */
	private static function day( int $ahead = 7 ): string {
		return ( new DateTime( 'today', new DateTimeZone( ZSCH_Settings::default_tz() ) ) )->modify( sprintf( '%+d days', $ahead ) )->format( 'Y-m-d' );
	}

	private static function utc( string $local ): string {
		return ( new DateTime( $local, new DateTimeZone( ZSCH_Settings::default_tz() ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	private function job( array $more = array() ): int {
		$now = gmdate( 'Y-m-d H:i:s' );
		return $this->put( 'zdz_jobs', $more + array( 'customer_name' => 'Casey Example', 'customer_address' => '5 Example Street, Springfield', 'status' => 'open', 'component' => 'service',
			'created_by' => $this->office, 'assigned_user_id' => $this->sam, 'created_at' => $now, 'updated_at' => $now ) );
	}

	/** A Project of an estimate this person made: [ project id, estimate id ]. */
	private function project( int $by ): array {
		$est = $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_by' => $by, 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'status' => 'accepted', 'customer_name' => 'Casey Example', 'customer_street' => '5 Example Street', 'customer_city' => 'Springfield' ) );
		return array( Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $est, 'created_by' => $by ) ), $est );
	}

	/** A job whose time the office set: [ job, visit ]. */
	private function timed( array $more = array(), string $at = '09:00', ?int $by = null ): array {
		$job = $this->job( $more );
		$res = ZJOB_Jobs::set_schedule( $job, self::day() . 'T' . $at, 0, $by ?? $this->office );
		$this->assertTrue( $res['ok'], $res['error'] );
		return array( $job, (int) $res['appt_id'] );
	}

	private function raw( int $appt ): array {
		return (array) ZSCH_Appointments::get_raw( $appt );
	}

	private function start( int $appt ): string {
		return (string) $this->raw( $appt )['start_utc'];
	}

	/** Who was told what: [ [ person, title, message ], … ], and forgotten. */
	private function told( string $type ): array {
		global $wpdb;
		$t    = self::t( 'zdz_notifications' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT user_id, title, message FROM {$t} WHERE alert_type = %s ORDER BY user_id", $type ), ARRAY_A );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE alert_type = %s", $type ) );
		return array_map( static function ( $r ) { return array( (int) $r['user_id'], $r['title'], $r['message'] ); }, $rows );
	}

	/** One of the app's doors in the browser: [ success, data ]. */
	private function ajax( int $uid, string $action, array $post = array() ): array {
		wp_set_current_user( $uid );
		$_POST    = wp_slash( array_map( 'strval', $post ) ) + array( 'nonce' => wp_create_nonce( ZJOB_NONCE ) );
		$_REQUEST = $_POST;
		$end      = static function () { return static function () { throw new WPDieException( 'sent' ); }; };
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $end, 99 );
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
			$this->fail( "$action did not answer" );
		} catch ( WPDieException $e ) {
			$said = json_decode( (string) ob_get_clean(), true );
		} finally {
			remove_filter( 'wp_die_ajax_handler', $end, 99 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
		return array( (bool) $said['success'], $said['data'] ?? null );
	}

	/** This person's card of a job. */
	private function card( int $uid, int $job ): array {
		list( $ok, $data ) = $this->ajax( $uid, 'zjob_list' );
		$this->assertTrue( $ok );
		$cards = array_column( $data['jobs'], null, 'id' );
		$this->assertArrayHasKey( $job, $cards );
		return $cards[ $job ];
	}

	/** One of the Schedule's routes: [ status, answer ]. */
	private function rest( int $uid, string $method, string $path, array $body = array() ): array {
		wp_set_current_user( $uid );
		$r = new WP_REST_Request( $method, '/' . ZDZ_REST_NS . ZSCH_REST::ROUTE_BASE . $path );
		foreach ( $body as $k => $v ) {
			$r->set_param( $k, $v );
		}
		$a = rest_do_request( $r );
		return array( $a->get_status(), json_decode( (string) wp_json_encode( $a->get_data() ), true ) );
	}

	private function ask( int $uid, int $appt, string $from = '13:00', string $to = '15:00', string $why = 'The parts come at noon' ): array {
		list( , $said ) = $this->rest( $uid, 'POST', "/events/{$appt}/ask", array( 'kind' => 'move', 'date' => self::day( 8 ), 'start' => $from, 'end' => $to, 'note' => $why ) );
		return $said;
	}

	/* ── the rule ────────────────────────────────────────────────────────────── */

	public function test_whoever_does_a_job_sets_its_time_while_nobody_else_has(): void {
		$job  = $this->job();
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( true, false, null, 'present' ), array( $card['can_schedule'], $card['asks'], $card['ask'], $card['bucket'] ), 'their move' );
		list( $ok ) = $this->ajax( $this->sam, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T10:00' ) );
		$this->assertTrue( $ok );
		$card = $this->card( $this->sam, $job );
		$this->assertTrue( $card['can_schedule'], 'and it stays theirs: they set it' );
		$this->assertTrue( $this->ajax( $this->sam, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T11:00' ) )[0] );
		$this->assertSame( self::utc( self::day() . ' 11:00:00' ), $this->start( $card['scheduled_appt_id'] ) );

		ZJOB_Jobs::set_schedule( $job, self::day() . 'T08:00', 0, $this->office );   // the office moves it: it is the office's now
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( false, true, 'Jordan Example set this time.' ), array( $card['can_schedule'], $card['asks'], $card['time_set'] ) );
	}

	public function test_a_time_somebody_else_set_is_asked_about_on_every_road(): void {
		list( $job, $appt ) = $this->timed();
		$was                = $this->start( $appt );
		foreach ( array( 'zjob_set_schedule', 'zjob_clear_schedule' ) as $door ) {
			$this->assertSame( array( false, array( 'message' => 'must_ask' ) ), $this->ajax( $this->sam, $door, array( 'id' => $job, 'start_local' => self::day() . 'T15:00' ) ), $door );
		}
		$new = array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' );
		$no  = ZSCH_Booking::move( $this->sam, $appt, $new );
		$this->assertSame( array( false, self::MUST ), array( $no['success'], $no['code'] ) );
		$this->assertStringContainsString( 'Jordan Example set this time. You can ask for another one.', $no['error'] );
		$this->assertSame( self::MUST, ZSCH_Booking::cancel( $this->sam, $appt )['code'] );
		$this->assertSame( self::MUST, $this->rest( $this->sam, 'PATCH', "/events/{$appt}", array( 'start_local' => self::day() . 'T15:00', 'end_local' => self::day() . 'T17:00' ) )[1]['code'] );
		$this->assertSame( self::MUST, $this->rest( $this->sam, 'PATCH', "/events/{$appt}", array( 'is_all_day' => true ) )[1]['code'], 'a whole day is another time' );
		$this->assertSame( self::MUST, $this->rest( $this->sam, 'PATCH', "/events/{$appt}", array( 'rrule' => 'FREQ=WEEKLY' ) )[1]['code'], 'so is every week' );
		$this->assertSame( self::MUST, $this->rest( $this->sam, 'DELETE', "/events/{$appt}" )[1]['code'] );
		$this->assertTrue( $this->rest( $this->sam, 'PATCH', "/events/{$appt}", array( 'body' => 'The gate sticks' ) )[1]['success'], 'the notes are theirs to write' );
		$this->assertSame( array( $was, 'The gate sticks', null ), array( $this->start( $appt ), $this->raw( $appt )['body'], $this->raw( $appt )['deleted_at'] ) );

		foreach ( array( $this->office, $this->boss, $this->lead ) as $i => $uid ) {   // whoever is in charge moves it
			$this->assertTrue( ZSCH_Booking::move( $uid, $appt, array( 'start' => ( 10 + $i ) . ':00' ) + $new )['success'], "person {$i}" );
			$this->assertTrue( $this->ajax( $uid, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T09:00' ) )[0], "person {$i}, on the card" );
		}
		$this->assertSame( 'You can\'t move this visit.', ZSCH_Booking::move( $this->robin, $appt, $new )['error'], 'somebody it is not for neither moves it nor asks' );
		$this->assertStringContainsString( 'Only somebody the visit is for', $this->ask( $this->robin, $appt )['error'] );
	}

	public function test_yes_moves_the_visit_and_the_job_with_it(): void {
		list( $job, $appt ) = $this->timed();
		$this->told( 'schedule_time_asked' );
		$said = $this->ask( $this->sam, $appt );
		$this->assertTrue( $said['success'], (string) ( $said['error'] ?? '' ) );
		$this->assertSame( array( 'open', true, false, 'Sam Example', 'The parts come at noon' ), array( $said['ask']['status'], $said['ask']['mine'], $said['ask']['can_answer'], $said['ask']['who'], $said['ask']['note'] ) );
		$this->assertSame( self::utc( self::day() . ' 09:00:00' ), $this->start( $appt ), 'nothing moves until somebody says yes' );

		$told = $this->told( 'schedule_time_asked' );
		$this->assertEqualsCanonicalizing( array( $this->boss, $this->office, $this->lead ), array_diff( array_column( $told, 0 ), array( 1 ) ), 'whoever set it, the crew lead, and the administrators' );
		$this->assertSame( 'Sam Example asks for another time', $told[0][1] );
		$this->assertStringContainsString( '"The parts come at noon"', $told[0][2] );

		$this->assertSame( array( 0, 1 ), self::waits( $this->rest( $this->sam, 'GET', '/asks' ) ) );
		foreach ( array( $this->boss, $this->office, $this->lead ) as $uid ) {
			$this->assertSame( array( 1, 0 ), self::waits( $this->rest( $uid, 'GET', '/asks' ) ) );
		}
		$this->assertSame( array( 0, 0 ), self::waits( $this->rest( $this->robin, 'GET', '/asks' ) ) );
		$card = $this->card( $this->office, $job );
		$this->assertSame( array( true, true ), array( $card['can_schedule'], $card['ask']['can_answer'] ), 'on the card, too' );
		$this->assertTrue( $this->card( $this->sam, $job )['ask']['mine'] );

		$id = $said['ask']['id'];
		foreach ( array( $this->sam, $this->robin ) as $uid ) {
			$this->assertSame( 'That is not open any more.', $this->rest( $uid, 'POST', "/asks/{$id}/answer", array( 'yes' => true ) )[1]['error'], 'nobody answers themselves, nor for others' );
		}
		$this->assertSame( 'Say yes or no.', $this->rest( $this->office, 'POST', "/asks/{$id}/answer" )[1]['error'], 'nothing is no answer' );
		$yes = $this->rest( $this->office, 'POST', "/asks/{$id}/answer", array( 'yes' => true ) )[1];
		$this->assertTrue( $yes['success'], (string) ( $yes['error'] ?? '' ) );
		$this->assertSame( array( self::utc( self::day( 8 ) . ' 13:00:00' ), self::utc( self::day( 8 ) . ' 15:00:00' ) ), array( $this->start( $appt ), $this->raw( $appt )['end_utc'] ) );
		$this->assertSame( $this->start( $appt ), ZJOB_Jobs::get( $job )['scheduled_start_utc'], 'the job goes with its visit' );
		$told = $this->told( 'schedule_time_answered' );
		$this->assertSame( array( $this->sam, 'Yes to your other time' ), array( $told[0][0], $told[0][1] ) );
		$this->assertStringContainsString( 'Jordan Example said yes to', $told[0][2] );
		$this->assertSame( 'Jordan Example has said yes already.', $this->rest( $this->boss, 'POST', "/asks/{$id}/answer", array( 'yes' => false ) )[1]['error'] );
		$mine = $this->rest( $this->sam, 'GET', '/asks' )[1]['mine'];
		$this->assertSame( array( 'yes', 'Jordan Example' ), array( $mine[0]['status'], $mine[0]['answered_by'] ), 'for two days they see what became of it' );
		$this->assertSame( self::MUST, ZSCH_Booking::move( $this->sam, $appt, array( 'date' => self::day(), 'start' => '15:00', 'end' => '16:00' ) )['code'], 'a time somebody agreed to is no more theirs than before' );
	}

	private static function waits( array $said ): array {
		return array( count( $said[1]['to_answer'] ), count( $said[1]['mine'] ) );
	}

	public function test_no_leaves_it_and_an_ask_can_be_taken_back(): void {
		list( $job, $appt ) = $this->timed();
		$id = $this->ask( $this->sam, $appt )['ask']['id'];
		$no = $this->rest( $this->lead, 'POST', "/asks/{$id}/answer", array( 'yes' => false, 'note' => 'The customer is away then' ) )[1];
		$this->assertTrue( $no['success'] );
		$this->assertSame( self::utc( self::day() . ' 09:00:00' ), $this->start( $appt ) );
		$told = $this->told( 'schedule_time_answered' );
		$this->assertStringContainsString( 'Riley Example said no. It stays at', $told[0][2] );
		$this->assertStringContainsString( '"The customer is away then"', $told[0][2] );

		$id = $this->ask( $this->sam, $appt, '08:00', '10:00' )['ask']['id'];
		$this->assertFalse( $this->rest( $this->office, 'POST', "/asks/{$id}/back" )[1]['success'], 'only by whoever asked' );
		$this->assertTrue( $this->rest( $this->sam, 'POST', "/asks/{$id}/back" )[1]['success'] );
		$this->assertSame( array( 0, 0 ), self::waits( $this->rest( $this->office, 'GET', '/asks' ) ) );
		$this->assertFalse( $this->rest( $this->office, 'POST', "/asks/{$id}/answer", array( 'yes' => true ) )[1]['success'] );
	}

	public function test_asking_to_have_it_taken_off(): void {
		list( $job, $appt ) = $this->timed();
		$off = $this->rest( $this->sam, 'POST', "/events/{$appt}/ask", array( 'kind' => 'cancel' ) )[1];
		$this->assertSame( 'Say in a few words why it should be taken off.', $off['error'] );
		$off = $this->rest( $this->sam, 'POST', "/events/{$appt}/ask", array( 'kind' => 'cancel', 'note' => 'The customer called it off' ) )[1];
		$this->assertTrue( $off['success'] );
		$this->assertTrue( $this->rest( $this->boss, 'POST', '/asks/' . $off['ask']['id'] . '/answer', array( 'yes' => true ) )[1]['success'] );
		$this->assertNotNull( $this->raw( $appt )['deleted_at'] );
		$this->assertSame( 0, (int) ZJOB_Jobs::get( $job )['scheduled_appt_id'] );
		$this->assertSame( 'The visit is taken off', $this->told( 'schedule_time_answered' )[0][1] );
		$this->assertTrue( $this->card( $this->sam, $job )['can_schedule'], 'without a time it is theirs to set again' );
	}

	public function test_from_the_card(): void {
		list( $job, $appt ) = $this->timed( array(), '09:00' );
		$this->assertTrue( ZSCH_Appointments::update( $this->office, $appt, array( 'end_local' => self::day() . ' 12:30:00' ) )['success'] );
		$this->assertSame( array( false, array( 'message' => 'Pick a valid date and time.' ) ), $this->ajax( $this->sam, 'zjob_time_ask', array( 'id' => $job, 'op' => 'ask', 'start_local' => 'soon' ) ) );
		$this->assertTrue( $this->ajax( $this->sam, 'zjob_time_ask', array( 'id' => $job, 'op' => 'ask', 'start_local' => self::day( 9 ) . 'T13:00', 'note' => 'Another job' ) )[0] );
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( self::day( 9 ), '13:00', '16:30' ), array( $card['ask']['wants']['date'], $card['ask']['wants']['start'], $card['ask']['wants']['end'] ), 'as long as it was planned for' );
		$this->assertSame( array( true, 'present' ), array( $this->card( $this->office, $job )['ask']['can_answer'], $this->card( $this->office, $job )['bucket'] ), 'somebody waits for them: their move' );
		$this->assertFalse( $this->ajax( $this->robin, 'zjob_time_ask', array( 'id' => $job, 'op' => 'yes', 'ask_id' => $card['ask']['id'] ) )[0] );
		$this->assertFalse( $this->ajax( $this->lead, 'zjob_time_ask', array( 'id' => $job, 'op' => 'yes', 'ask_id' => $card['ask']['id'] + 1 ) )[0], 'the ask on the screen, not another one' );
		$this->assertTrue( $this->ajax( $this->lead, 'zjob_time_ask', array( 'id' => $job, 'op' => 'yes', 'ask_id' => $card['ask']['id'] ) )[0] );
		$this->assertSame( self::utc( self::day( 9 ) . ' 13:00:00' ), $this->start( $appt ) );
		$this->assertSame( array( null, 'future' ), array( $this->card( $this->office, $job )['ask'], $this->card( $this->office, $job )['bucket'] ), 'answered: the worker\'s again' );
		$this->assertSame( array( false, array( 'message' => 'bad_request' ) ), $this->ajax( $this->sam, 'zjob_time_ask', array( 'id' => $job, 'op' => 'perhaps' ) ) );
	}

	/* ── what a business may choose ──────────────────────────────────────────── */

	public function test_where_everybody_moves_their_own_nobody_is_asked(): void {
		list( $job, $appt ) = $this->timed();
		update_option( 'zjob_time_rule', 'own' );
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( true, false, '' ), array( $card['can_schedule'], $card['asks'], $card['time_set'] ) );
		$this->assertTrue( ZSCH_Booking::move( $this->sam, $appt, array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' ) )['success'] );
		$this->assertTrue( $this->ajax( $this->sam, 'zjob_clear_schedule', array( 'id' => $job ) )[0] );
		$this->assertSame( 'You can change this visit yourself.', $this->ask( $this->sam, $this->timed()[1] )['error'] );

		delete_option( 'zjob_time_rule' );
		update_option( 'zjob_workers_may_self_schedule', 1 );   // the checkbox of earlier versions says the same
		$this->assertSame( 'own', ZJOB_Set_Time::rule() );
		update_option( 'zjob_workers_may_self_schedule', 0 );
		$this->assertSame( 'ask', ZJOB_Set_Time::rule() );
		update_option( 'zjob_time_rule', 'office' );
		update_option( 'zjob_solo_operator', 1 );
		$this->assertSame( 'own', ZJOB_Set_Time::rule(), 'who runs everything alone has nobody to ask' );
		update_option( 'zjob_solo_operator', 0 );
		add_filter( 'zdz_job_workers_may_self_schedule', '__return_true' );
		$this->assertSame( 'own', ZJOB_Set_Time::rule(), 'and a site may say it in code' );
	}

	public function test_where_only_whoever_is_in_charge_sets_a_time(): void {
		update_option( 'zjob_time_rule', 'office' );
		$job  = $this->job();
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( false, false, 'future' ), array( $card['can_schedule'], $card['asks'], $card['bucket'] ) );
		$this->assertSame( array( false, array( 'message' => 'not_permitted' ) ), $this->ajax( $this->sam, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T10:00' ) ) );
		list( $job, $appt ) = $this->timed();
		$this->assertTrue( $this->card( $this->sam, $job )['asks'], 'a time that is set they may ask about' );
		$this->assertTrue( $this->ask( $this->sam, $appt )['success'] );
		$own = $this->job( array( 'created_by' => $this->sam ) );
		$this->assertTrue( $this->card( $this->sam, $own )['can_schedule'], 'a job they made themselves is theirs in any case' );
	}

	public function test_the_setting_is_kept_and_shown(): void {
		require_once ZJOB_DIR . 'includes/class-zjob-admin.php';
		$page = new ReflectionClass( 'ZJOB_Admin' );
		$page = $page->newInstanceWithoutConstructor();
		$save = static function ( array $post ) use ( $page ) {
			$_POST = $post + array( 'zjob_settings_save' => '1', '_wpnonce' => wp_create_nonce( 'zjob_settings' ) );
			$_REQUEST = $_POST;
			$page->maybe_save();
			$_POST = array();
			$_REQUEST = array();
		};
		$save( array( 'zjob_time_rule' => 'office' ) );
		$this->assertSame( 'office', get_option( 'zjob_time_rule' ) );
		$save( array( 'zjob_time_rule' => 'whatever' ) );
		$this->assertSame( 'office', get_option( 'zjob_time_rule' ), 'nothing but one of the three' );
		$save( array( 'zjob_solo_operator' => '1' ) );   // the three are greyed out then, so none is sent
		$this->assertSame( 'office', get_option( 'zjob_time_rule' ), 'kept for the day a second person comes' );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();
		$this->assertSame( 3, preg_match_all( '/name="zjob_time_rule" type="radio"[^>]*disabled/', $html ) );
		$this->assertStringContainsString( 'In single-operator mode nobody is asked.', $html );
		update_option( 'zjob_solo_operator', 0 );
		ob_start();
		$page->render();
		$this->assertMatchesRegularExpression( '/value="office"\s+checked/', (string) ob_get_clean() );
	}

	/* ── whose work it is ────────────────────────────────────────────────────── */

	public function test_whoever_made_the_job_or_its_project_moves_its_time(): void {
		list( , $appt ) = $this->timed( array( 'created_by' => $this->sam ), '09:00', $this->boss );
		$this->assertTrue( ZSCH_Booking::move( $this->sam, $appt, array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' ) )['success'], 'the job' );
		list( $pid, $est ) = $this->project( $this->sam );
		list( $job, $two ) = $this->timed( array( 'estimate_id' => $est ) );
		$this->assertSame( $pid, Zjob_Project::of_job( $job ) );
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( true, false ), array( $card['can_schedule'], $card['asks'] ), 'the Project' );
		$this->assertTrue( ZSCH_Booking::move( $this->sam, $two, array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' ) )['success'] );
	}

	public function test_two_jobs_on_one_visit_are_moved_by_whoever_is_in_charge_of_both(): void {
		list( $one, $appt ) = $this->timed();
		$two = $this->job( array( 'created_by' => $this->sam, 'scheduled_appt_id' => $appt, 'scheduled_start_utc' => $this->start( $appt ), 'scheduled_end_utc' => $this->raw( $appt )['end_utc'] ) );
		$this->assertSame( array( false, true ), array( $this->card( $this->sam, $two )['can_schedule'], $this->card( $this->sam, $two )['asks'] ), 'their own job stands on it, and somebody else\'s, too' );
		$this->assertSame( self::MUST, ZSCH_Booking::move( $this->sam, $appt, array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' ) )['code'] );
		global $wpdb;
		$wpdb->update( self::t( 'zdz_jobs' ), array( 'status' => 'cancelled' ), array( 'id' => $one ) );
		$this->assertTrue( $this->card( $this->sam, $two )['can_schedule'], 'once the other one is called off' );
	}

	public function test_the_install_booked_for_a_project_is_the_time_of_its_job(): void {
		list( $pid, $est ) = $this->project( $this->office );
		$appt              = ZSCH_Appointments::create( $this->office, array( 'title' => 'Casey', 'start_local' => self::day() . ' 09:00:00', 'end_local' => self::day() . ' 11:00:00', 'calendar_scope' => 'shared', 'owner_id' => $this->sam ), array(), array( 'visit_kind' => 'install' ) )['id'];
		$job               = $this->job( array( 'estimate_id' => $est ) );
		$this->assertTrue( Zjob_Appointment_Link::attach( $pid, $appt, $this->office )['ok'] );
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( $appt, false, true, 'present' ), array( $card['scheduled_appt_id'], $card['can_schedule'], $card['asks'], $card['bucket'] ), 'not "Not scheduled", and no second time beside it' );
		$this->assertSame( ZJOB_Visits::when_words( $this->start( $appt ), $this->raw( $appt )['end_utc'] ), ZJOB_Job_Sheet::reply( ZJOB_Jobs::get( $job ), $this->sam )['when'], 'on the opened job, too' );
		$card = $this->card( $this->office, $job );
		$this->assertSame( array( $appt, true, false, true ), array( $card['scheduled_appt_id'], $card['can_schedule'], $card['asks'], $card['time_of_project'] ), 'whoever is in charge reads the same time' );
		$this->assertSame( array( false, array( 'message' => 'must_ask' ) ), $this->ajax( $this->sam, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T15:00' ) ) );
		$this->assertTrue( $this->ajax( $this->sam, 'zjob_time_ask', array( 'id' => $job, 'op' => 'ask', 'start_local' => self::day( 8 ) . 'T13:00' ) )[0] );
		$this->assertNotNull( $this->card( $this->sam, $job )['ask'] );
		$this->assertTrue( $this->card( $this->office, $job )['ask']['can_answer'] );
		$no = ZJOB_Jobs::clear_schedule( $job, $this->office );
		$this->assertStringContainsString( 'the whole project', $no['error'], 'a card does not take the whole Project off the calendar' );
		$set = ZJOB_Jobs::set_schedule( $job, self::day( 8 ) . 'T14:00', 0, $this->office );
		$this->assertSame( array( true, $appt ), array( $set['ok'], $set['appt_id'] ), 'a new time moves that visit, and makes no second one' );
		$this->assertNull( ZSCH_Time_Ask::open_for( $appt ), 'and what was asked is closed' );

		// The other way round: the time was set on the card, and Book for its Project opens that visit.
		list( $pid2, $est2 ) = $this->project( $this->office );
		list( , $two )       = $this->timed( array( 'estimate_id' => $est2 ) );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . Zdz_Flow_DB::refs() . " WHERE work_item_id = %s AND `system` = 'appointment'", $pid2 ) );
		$this->assertSame( $two, ZJOB_Board::booked_for( $pid2, $this->sam ) );
	}

	public function test_a_job_given_to_somebody_else_takes_the_ask_with_it(): void {
		list( $job, $appt ) = $this->timed();
		$id = $this->ask( $this->sam, $appt )['ask']['id'];
		$this->assertTrue( ZJOB_Jobs::reassign( $job, $this->robin, $this->office ) );
		$this->assertSame( 'back', ZSCH_Time_Ask::get( $id )['status'] );
		$this->assertSame( array( 0, 0 ), self::waits( $this->rest( $this->office, 'GET', '/asks' ) ) );
		$this->assertTrue( $this->card( $this->robin, $job )['asks'], 'the next one asks for themselves, on whoever\'s calendar it stands' );
		$this->assertTrue( $this->ask( $this->robin, $appt )['success'] );
	}

	/* ── what happens meanwhile ──────────────────────────────────────────────── */

	public function test_a_visit_moved_meanwhile_closes_the_ask(): void {
		list( , $appt ) = $this->timed();
		$id = $this->ask( $this->sam, $appt )['ask']['id'];
		ZSCH_Appointments::update( $this->office, $appt, array( 'title' => 'Casey, the back door' ) );
		$this->assertSame( 'open', ZSCH_Time_Ask::get( $id )['status'], 'another title moves nothing' );
		ZSCH_Booking::move( $this->office, $appt, array( 'date' => self::day( 10 ), 'start' => '10:00', 'end' => '12:00' ) );
		$this->assertSame( 'gone', ZSCH_Time_Ask::get( $id )['status'] );
		$this->assertStringContainsString( 'Ask again if you need to', $this->told( 'schedule_time_answered' )[0][2] );

		$id = $this->ask( $this->sam, $appt )['ask']['id'];
		ZSCH_Booking::move( $this->boss, $appt, array( 'date' => self::day( 8 ), 'start' => '13:00', 'end' => '15:00' ) );
		$this->assertSame( 'yes', ZSCH_Time_Ask::get( $id )['status'], 'moved to the time that was asked for: that is a yes' );

		$id = $this->ask( $this->sam, $appt, '08:00', '09:00' )['ask']['id'];
		ZSCH_Booking::cancel( $this->office, $appt );
		$this->assertSame( 'gone', ZSCH_Time_Ask::get( $id )['status'] );
	}

	public function test_one_open_ask_a_visit(): void {
		list( , $appt ) = $this->timed();
		ZSCH_Participants::add( $this->office, $appt, array( $this->robin ) );
		$one = $this->ask( $this->sam, $appt )['ask']['id'];
		$no  = $this->ask( $this->robin, $appt, '10:00', '12:00' );
		$this->assertStringContainsString( 'Sam Example has asked already.', $no['error'] );
		$two = $this->ask( $this->sam, $appt, '08:00', '09:00' )['ask']['id'];
		$this->assertSame( array( 'back', 'open' ), array( ZSCH_Time_Ask::get( $one )['status'], ZSCH_Time_Ask::get( $two )['status'] ), 'asking again replaces one\'s own' );
		global $wpdb;
		$this->means_fault( '/zsch_time_asks/' );
		$this->assertFalse( $wpdb->insert( self::t( 'zsch_time_asks' ), array( 'appointment_id' => $appt, 'open_appt' => $appt, 'asked_by' => $this->robin, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) ), 'the table itself holds one' );
	}

	public function test_what_cannot_be_asked_for(): void {
		list( , $appt ) = $this->timed();
		$say = function ( array $in ) use ( $appt ) { return (string) ( $this->rest( $this->sam, 'POST', "/events/{$appt}/ask", $in + array( 'kind' => 'move', 'date' => self::day(), 'start' => '13:00', 'end' => '15:00' ) )[1]['error'] ?? '' ); };
		$this->assertSame( 'That is the time it has already.', $say( array( 'start' => '09:00', 'end' => '11:00' ) ) );
		$this->assertSame( 'The end has to be after the start.', $say( array( 'end' => '12:00' ) ) );
		$this->assertSame( 'That day has passed. Pick today or a later day.', $say( array( 'date' => self::day( -1 ) ) ) );
		$this->assertStringContainsString( 'Somebody moved this visit just now', $say( array( 'was' => self::day() . ' 07:00 08:00' ) ), 'what the sheet showed is not what is there' );
		$this->assertSame( '', $say( array( 'was' => self::day() . ' 09:00 11:00' ) ) );
		$meeting = ZSCH_Appointments::create( $this->sam, array( 'title' => 'Dentist', 'start_local' => self::day() . ' 09:00:00', 'end_local' => self::day() . ' 10:00:00', 'calendar_scope' => 'personal' ) )['id'];
		$this->assertSame( 'You can change this visit yourself.', $this->ask( $this->sam, $meeting )['error'] );
		$this->assertSame( 'That visit is not there any more.', $this->ask( $this->robin, $meeting )['error'], 'nor is anybody told of a private one' );
		$weekly = ZSCH_Appointments::create( $this->office, array( 'title' => 'Shop meeting', 'start_local' => self::day() . ' 07:00:00', 'end_local' => self::day() . ' 08:00:00', 'calendar_scope' => 'shared', 'owner_id' => $this->sam, 'rrule' => 'FREQ=WEEKLY' ) )['id'];
		$this->assertSame( 'A repeating appointment is changed by whoever made it: ask Jordan Example.', $this->ask( $this->sam, $weekly )['error'] );
	}

	public function test_a_time_that_is_over_and_work_that_is_not_done(): void {
		list( $job, $appt ) = $this->timed();
		$past = array( 'start_utc' => gmdate( 'Y-m-d H:i:s', time() - 90000 ), 'end_utc' => gmdate( 'Y-m-d H:i:s', time() - 82800 ) );
		global $wpdb;
		$wpdb->update( self::t( 'zsch_appointments' ), $past, array( 'id' => $appt ) );
		$wpdb->update( self::t( 'zdz_jobs' ), array( 'scheduled_start_utc' => $past['start_utc'], 'scheduled_end_utc' => $past['end_utc'] ), array( 'id' => $job ) );
		$this->assertTrue( $this->card( $this->sam, $job )['can_schedule'], 'the next one is theirs' );
		$this->assertTrue( $this->ajax( $this->sam, 'zjob_set_schedule', array( 'id' => $job, 'start_local' => self::day() . 'T14:00' ) )[0] );
		$new = (int) ZJOB_Jobs::get( $job )['scheduled_appt_id'];
		$this->assertNotSame( $appt, $new, 'a new visit' );
		$this->assertSame( array( $past['start_utc'], null ), array( $this->start( $appt ), $this->raw( $appt )['deleted_at'] ), 'and the old one stays where it was' );
		$this->assertSame( 7200, strtotime( $this->raw( $new )['end_utc'] ) - strtotime( $this->raw( $new )['start_utc'] ), 'as long as it was planned for' );
	}

	public function test_a_visit_taken_off_the_calendar_gets_a_new_one(): void {
		list( $job, $appt ) = $this->timed();
		global $wpdb;
		$wpdb->update( self::t( 'zsch_appointments' ), array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $appt ) );   // and nobody told Jobs
		$res = ZJOB_Jobs::set_schedule( $job, self::day() . 'T14:00', 0, $this->office );
		$this->assertTrue( $res['ok'] );
		$this->assertNotSame( $appt, $res['appt_id'] );
	}

	/* ── a mailbox, and the links ────────────────────────────────────────────── */

	public function test_a_copy_moved_in_ones_own_mailbox_asks(): void {
		list( , $appt ) = $this->timed();
		$this->put( 'zsch_graph_map', array( 'appointment_id' => $appt, 'graph_user' => 'sam.example@example.com', 'graph_event_id' => 'ev-1' ) );
		$at   = static function ( string $local ) { return array( 'dateTime' => str_replace( ' ', 'T', self::utc( $local ) ), 'timeZone' => 'UTC' ); };
		$pull = function ( array $ev ) { self::call( 'ZSCH_Appointments', 'reconcile_locked', $this->sam, 'sam.example@example.com', array( $ev + array( 'id' => 'ev-1', 'subject' => 'x', 'bodyPreview' => '', 'location' => array( 'displayName' => '' ), 'lastModifiedDateTime' => '2099-01-01T00:00:00Z' ) ) ); };
		$move = array( 'start' => $at( self::day( 8 ) . ' 13:00:00' ), 'end' => $at( self::day( 8 ) . ' 15:00:00' ) );
		$pull( $move );
		$this->assertSame( self::utc( self::day() . ' 09:00:00' ), $this->start( $appt ), 'the visit keeps its time' );
		$ask = ZSCH_Time_Ask::open_for( $appt );
		$this->assertSame( array( 'mailbox', self::utc( self::day( 8 ) . ' 13:00:00' ) ), array( $ask['via'], $ask['start_utc'] ) );
		$pull( $move );
		$this->assertSame( $ask['id'], ZSCH_Time_Ask::open_for( $appt )['id'], 'asked once, however often it is read' );
		ZSCH_Time_Ask::answer( $this->office, (int) $ask['id'], false );
		$pull( $move );
		$this->assertNull( ZSCH_Time_Ask::open_for( $appt ), 'and what was answered is not asked again' );
		$pull( array( 'isCancelled' => true ) + $move );
		$this->assertNull( $this->raw( $appt )['deleted_at'], 'called off there: it stays, too' );
		$this->assertSame( 'cancel', ZSCH_Time_Ask::open_for( $appt )['kind'] );
		$here = array( 'start' => $at( self::day() . ' 09:00:00' ), 'end' => $at( self::day() . ' 11:00:00' ), 'location' => array( 'displayName' => 'The back door' ) );
		$pull( $here );
		$this->assertSame( 'The back door', $this->raw( $appt )['location'], 'what is no time is taken over as before' );

		update_option( 'zjob_time_rule', 'own' );
		$pull( $move );
		$this->assertSame( self::utc( self::day( 8 ) . ' 13:00:00' ), $this->start( $appt ), 'where everybody moves their own, it moves' );
	}

	public function test_no_link_makes_a_time_theirs(): void {
		list( $pid, $est ) = $this->project( $this->office );
		list( $own )       = $this->project( $this->sam );
		list( , $appt )    = $this->timed( array( 'estimate_id' => $est ) );
		$this->assertTrue( Zjob_Appointment_Link::attach( $pid, $appt, $this->office )['ok'] );
		$this->assertSame( 'forbidden_appointment', Zjob_Appointment_Link::attach( $own, $appt, $this->sam )['error'], 'not to a Project of their own' );
		$this->assertSame( 'forbidden_appointment', Zjob_Appointment_Link::detach( $pid, $this->sam )['error'], 'nor off the one it is for' );
		$mine = ZSCH_Appointments::create( $this->sam, array( 'title' => 'Casey', 'start_local' => self::day( 3 ) . ' 09:00:00', 'end_local' => self::day( 3 ) . ' 10:00:00', 'calendar_scope' => 'shared' ) )['id'];
		$this->assertSame( 'forbidden_appointment', Zjob_Appointment_Link::attach( $pid, $mine, $this->sam )['error'], 'nor is it replaced by a visit of their own' );
		$this->assertSame( $appt, Zjob_Appointment_Link::appointment_for( $pid ) );
	}

	/* ── the screens ─────────────────────────────────────────────────────────── */

	public function test_the_week_and_the_sheet_and_the_month_say_whose_the_time_is(): void {
		list( , $appt ) = $this->timed();
		$week = function ( int $uid ) use ( $appt ) { return array_column( ZSCH_Booking::board( $uid, self::day(), 1 )['visits'], null, 'id' )[ $appt ]; };
		$this->assertSame( array( true, 'Jordan Example set this time.', null ), array( $week( $this->sam )['asks'], $week( $this->sam )['set_words'], $week( $this->sam )['ask'] ) );
		$this->ask( $this->sam, $appt );
		$this->assertTrue( $week( $this->sam )['ask']['mine'] );
		$this->assertSame( array( false, true ), array( $week( $this->office )['asks'], $week( $this->office )['ask']['can_answer'] ) );
		$this->assertSame( array( false, null ), array( $week( $this->robin )['asks'], $week( $this->robin )['ask'] ), 'nobody else is told' );
		$sheet = ZSCH_Booking::options( $this->sam, '', '', $appt )['booked'];
		$this->assertSame( array( true, true ), array( $sheet['asks'], $sheet['ask']['mine'] ) );
		$month = function ( int $uid ) use ( $appt ) { return array_column( $this->rest( $uid, 'GET', '/events', array( 'start' => self::day(), 'end' => self::day(), 'scope' => 'all' ) )[1]['events'], null, 'id' )[ $appt ]; };
		$this->assertSame( array( true, 'Jordan Example set this time.' ), array( $month( $this->sam )['asks'], $month( $this->sam )['set_words'] ) );
		$this->assertArrayNotHasKey( 'asks', $month( $this->office ) );
	}

	public function test_a_long_list_takes_no_more_reads_than_a_short_one(): void {
		$count = function ( callable $do ): int {
			global $wpdb;
			$n = $wpdb->num_queries;
			$do();
			return $wpdb->num_queries - $n;
		};
		$put = function ( int $n, bool $ask ) {
			for ( $i = 0; $i < $n; $i++ ) {
				list( , $appt ) = $this->timed( array(), sprintf( '%02d:00', 7 + $i % 10 ) );
				if ( $ask ) {
					$this->ask( $this->sam, $appt );
				}
			}
		};
		foreach ( array(
			'card'  => array( false, 0, function () { ZJOB_Set_Time::for_cards( $this->sam, ZJOB_Jobs::list_for( $this->sam ) ); } ),
			'month' => array( false, 0, function () { $this->rest( $this->sam, 'GET', '/events', array( 'start' => self::day(), 'end' => self::day() ) ); } ),
			'week'  => array( false, 0, function () { ZSCH_Booking::board( $this->sam, self::day(), 1 ); } ),
			'asks'  => array( true, 3, function () { ZSCH_Time_Ask::lists( $this->office ); } ),   // where each of them is, is read one by one
		) as $what => list( $ask, $each, $do ) ) {
			$put( 3, $ask );
			$do();
			$few = $count( $do );
			$put( 12, $ask );
			$do();
			$this->assertLessThanOrEqual( $few + 12 * $each, $count( $do ), $what . ': ' . $few . ' for a short one' );
		}
	}

	/* ── people who neither ask nor answer ───────────────────────────────────── */

	public function test_the_shared_device_and_privacy_view_neither_ask_nor_answer(): void {
		list( $job, $appt ) = $this->timed();
		$device = $this->person( 'Shop Tablet', 'zdz_general' );
		get_userdata( $device )->add_cap( 'zdz_access_app' );
		$this->assertContains( $this->rest( $device, 'GET', '/asks' )[0], array( 401, 403 ) );
		$this->assertContains( $this->rest( $device, 'POST', "/events/{$appt}/ask", array( 'kind' => 'cancel', 'note' => 'x' ) )[0], array( 401, 403 ) );
		$this->assertSame( array( 'success' => true, 'to_answer' => array(), 'mine' => array() ), ZSCH_Time_Ask::lists( $device ) );
		$this->ask( $this->sam, $appt );
		$pv = $this->person( 'Morgan Example', 'administrator' );
		update_user_meta( $pv, 'zdz_privacy_view', '1' );
		ZDZ_Privacy_View::flush();
		ZSCH_Privacy_View::flush();
		$this->assertSame( array(), ZSCH_Time_Ask::lists( $pv )['to_answer'] );
		$this->assertNotContains( $pv, ZSCH_Time_Ask::who_answers( ZSCH_Time_Ask::open_for( $appt ), $this->raw( $appt ) ) );
		ZDZ_Privacy_View::flush();
		ZSCH_Privacy_View::flush();
	}

	/* ── only whoever is in charge ───────────────────────────────────────────── */

	public function test_where_only_whoever_is_in_charge_sets_times_nobody_else_books_the_work(): void {
		update_option( 'zjob_time_rule', 'office' );
		list( $pid, $est ) = $this->project( $this->office );
		$job               = $this->job( array( 'estimate_id' => $est ) );
		$sheet             = fn( int $uid ) => $this->rest( $uid, 'GET', '/book/options', array( 'ns' => 'project', 'ref' => $pid ) )[1];
		$no                = $sheet( $this->sam );
		$this->assertSame( array( false, 'Whoever is in charge books these visits here. Ask them for a time.' ), array( $no['success'], $no['error'] ) );
		$this->assertNotSame( 200, $this->rest( $this->sam, 'POST', '/intake', array( 'ns' => 'project', 'ref_id' => $pid ) )[1]['ok'] ?? 200 );
		foreach ( array( $this->office, $this->boss, $this->lead ) as $i => $uid ) {
			$this->assertTrue( $sheet( $uid )['success'], "in charge: {$i}" );
		}
		// By way of the calendar: an appointment of their own does not become the visit of the work.
		$mine = ZSCH_Appointments::create( $this->sam, array( 'title' => 'Casey', 'start_local' => self::day( 3 ) . ' 09:00:00', 'end_local' => self::day( 3 ) . ' 10:00:00', 'calendar_scope' => 'shared' ) )['id'];
		$this->assertSame( 'forbidden_appointment', Zjob_Appointment_Link::attach( $pid, $mine, $this->sam )['error'] );
		$this->assertTrue( ZSCH_Booking::move( $this->sam, $mine, array( 'date' => self::day( 3 ), 'start' => '15:00', 'end' => '16:00' ) )['success'], 'what is not for work stays their own' );
		$this->assertSame( array( false, false ), array( $this->card( $this->sam, $job )['can_schedule'], $this->card( $this->sam, $job )['asks'] ) );
	}

	public function test_a_time_set_before_the_business_chose_so_is_asked_about(): void {
		$job = $this->job();
		$res = ZJOB_Jobs::set_schedule( $job, self::day() . 'T09:00', 0, $this->sam );
		update_option( 'zjob_time_rule', 'office' );
		$card = $this->card( $this->sam, $job );
		$this->assertSame( array( false, true, 'Whoever is in charge sets the times here.' ), array( $card['can_schedule'], $card['asks'], $card['time_set'] ) );
		$this->assertSame( 'must_ask', ZJOB_Jobs::clear_schedule( $job, $this->sam )['error'] );
		$no = ZSCH_Booking::move( $this->sam, $res['appt_id'], array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' ) );
		$this->assertSame( 'Whoever is in charge sets the times here. You can ask for another one. Until somebody says yes, it stays.', $no['error'] );
		$this->assertTrue( $this->ask( $this->sam, $res['appt_id'] )['success'] );
	}

	public function test_whoever_hands_out_jobs_sets_the_time_of_one_they_do(): void {
		foreach ( array( 'ask', 'office' ) as $rule ) {
			update_option( 'zjob_time_rule', $rule );
			$job = $this->job( array( 'created_by' => $this->boss, 'assigned_user_id' => $this->office ) );
			$this->assertTrue( $this->card( $this->office, $job )['can_schedule'], "{$rule}: a job without a time" );
			$this->assertTrue( ZJOB_Jobs::set_schedule( $job, self::day() . 'T09:00', 0, $this->boss )['ok'] );
			$this->assertTrue( ZJOB_Jobs::set_schedule( $job, self::day() . 'T15:00', 0, $this->office )['ok'], "{$rule}: one that somebody else set" );
		}
	}

	/* ── no second visit, and nobody's place taken ───────────────────────────── */

	public function test_the_editor_makes_no_second_visit_beside_a_time_on_the_card(): void {
		list( $pid, $est ) = $this->project( $this->office );
		list( , $appt )    = $this->timed( array( 'estimate_id' => $est ) );
		$in                = $this->rest( $this->sam, 'POST', '/intake', array( 'ns' => 'project', 'ref_id' => $pid ) )[1];
		$this->assertEmpty( $in['token'] ?? '' );
		// A hand-over that was opened before the time was set is refused when it is saved.
		$late = ZSCH_Appointments::create( $this->sam, array( 'title' => 'Casey', 'start_local' => self::day( 9 ) . ' 13:00:00', 'end_local' => self::day( 9 ) . ' 15:00:00', 'calendar_scope' => 'shared' ), array( 'ns' => 'project', 'ref_id' => $pid ) );
		$this->assertTrue( $late['success'] );
		$this->assertSame( 0, Zjob_Appointment_Link::appointment_for( $pid ), 'the Project has the time of the card, not this' );
		$this->assertSame( $appt, ZJOB_Board::booked_for( $pid, $this->sam ) );
	}

	public function test_nobody_puts_their_own_in_the_place_of_a_colleagues_visit(): void {
		list( $pid, $est ) = $this->project( $this->office );
		$this->job( array( 'estimate_id' => $est ) );
		$robins = ZSCH_Appointments::create( $this->office, array( 'title' => 'Casey', 'start_local' => self::day() . ' 09:00:00', 'end_local' => self::day() . ' 11:00:00', 'calendar_scope' => 'shared', 'owner_id' => $this->robin ), array(), array( 'visit_kind' => 'install' ) )['id'];
		$this->assertTrue( Zjob_Appointment_Link::attach( $pid, $robins, $this->office )['ok'] );
		$mine = ZSCH_Appointments::create( $this->sam, array( 'title' => 'Casey', 'start_local' => self::day( 3 ) . ' 09:00:00', 'end_local' => self::day( 3 ) . ' 10:00:00', 'calendar_scope' => 'shared' ) )['id'];
		$this->assertSame( 'forbidden_appointment', Zjob_Appointment_Link::attach( $pid, $mine, $this->sam )['error'] );
		$this->assertSame( $robins, Zjob_Appointment_Link::appointment_for( $pid ) );
		$this->assertTrue( Zjob_Appointment_Link::attach( $pid, $mine, $this->boss )['ok'], 'whoever may change both does' );
	}

	public function test_a_crew_lead_moves_a_visit_with_a_helper_from_outside_the_crew(): void {
		list( , $appt ) = $this->timed();
		ZSCH_Participants::add( $this->office, $appt, array( $this->robin ) );
		$move = array( 'date' => self::day(), 'start' => '15:00', 'end' => '17:00' );
		$this->assertTrue( ZSCH_Booking::move( $this->lead, $appt, $move + array( 'crew' => array( $this->sam, $this->robin ) ) )['success'] );
		$this->assertSame( array( $this->robin ), ZSCH_Participants::user_ids_for( $appt ) );
		$this->assertFalse( ZSCH_Booking::move( $this->lead, $appt, $move + array( 'crew' => array( $this->sam, $this->robin, $this->office ) ) )['success'], 'somebody new from outside is not theirs to add' );
	}

	/* ── what cannot be asked about here ─────────────────────────────────────── */

	public function test_a_repeating_appointment_stays_as_somebody_else_made_it(): void {
		$w = ZSCH_Appointments::create( $this->office, array( 'title' => 'Shop meeting', 'start_local' => self::day() . ' 07:00:00', 'end_local' => self::day() . ' 08:00:00', 'calendar_scope' => 'shared', 'owner_id' => $this->sam, 'rrule' => 'FREQ=WEEKLY;COUNT=6', 'rdate' => self::day( 9 ) . ' 07:00:00' ) )['id'];
		ZSCH_Series_Write::cancel_instance( $this->office, $w, self::day( 14 ) . ' 07:00:00' );
		$was = $this->raw( $w );
		$this->assertNotSame( '', $was['exdate'] );
		$tz = 'Asia/Tokyo' === $was['time_zone'] ? 'UTC' : 'Asia/Tokyo';
		foreach ( array( array( 'time_zone' => $tz ), array( 'exdate' => array() ), array( 'rdate' => array() ), array( 'exdate' => '' ), array( 'start_local' => self::day() . 'T09:00', 'end_local' => self::day() . 'T10:00' ) ) as $i => $change ) {
			$no = $this->rest( $this->sam, 'PATCH', "/events/{$w}", $change )[1];
			$this->assertSame( array( false, 'A repeating appointment is changed by whoever made it: ask Jordan Example.' ), array( $no['success'], $no['error'] ), "change {$i}" );
		}
		$this->assertStringContainsString( 'ask Jordan Example.', $this->rest( $this->sam, 'DELETE', "/events/{$w}" )[1]['error'], 'nor does it offer to ask for what cannot be asked for' );
		$keep = array_flip( array( 'start_utc', 'end_utc', 'time_zone', 'rrule', 'rdate', 'exdate', 'deleted_at' ) );
		$this->assertSame( array_intersect_key( $was, $keep ), array_intersect_key( $this->raw( $w ), $keep ) );
		$this->assertTrue( $this->rest( $this->sam, 'PATCH', "/events/{$w}", array( 'body' => 'Bring the keys', 'time_zone' => $was['time_zone'] ) )[1]['success'], 'its notes are theirs to write' );
	}

	public function test_a_visit_over_several_days_says_so_and_is_moved_by_whoever_is_in_charge(): void {
		$days  = ZSCH_Appointments::create( $this->office, array( 'title' => 'Casey', 'start_local' => self::day( 7 ), 'end_local' => self::day( 9 ), 'is_all_day' => true, 'calendar_scope' => 'shared', 'owner_id' => $this->sam ) )['id'];
		$hours = ZSCH_Appointments::create( $this->office, array( 'title' => 'Casey', 'start_local' => self::day( 11 ) . ' 14:00:00', 'end_local' => self::day( 12 ) . ' 16:00:00', 'calendar_scope' => 'shared', 'owner_id' => $this->sam ) )['id'];
		foreach ( array( $days, $hours ) as $v ) {
			$was = $this->raw( $v );
			$b   = ZSCH_Booking::options( $this->sam, '', '', $v )['booked'];
			$this->assertSame( array( false, false, 'A visit over several days is changed by whoever is in charge: ask Jordan Example.' ), array( $b['asks'], $b['can_move'], $b['stays'] ) );
			$this->assertSame( $b['stays'], $this->ask( $this->sam, $v )['error'] );
			$this->assertSame( $b['stays'], $this->rest( $this->sam, 'DELETE', "/events/{$v}" )[1]['error'] );
			$this->assertSame( array( $was['start_utc'], $was['end_utc'] ), array( $this->start( $v ), $this->raw( $v )['end_utc'] ) );
		}
		$day = array( 'ZSCH_Visits', 'day_label' );
		$this->assertSame( $day( self::day( 7 ) ) . ' to ' . $day( self::day( 9 ) ), ZSCH_Time_Ask::when( $this->start( $days ), $this->raw( $days )['end_utc'] )['label'] );
		$this->assertSame( $day( self::day( 11 ) ) . ', 2 PM to ' . $day( self::day( 12 ) ) . ', 4 PM', ZSCH_Time_Ask::when( $this->start( $hours ), $this->raw( $hours )['end_utc'] )['label'] );

		// Moved in their own mailbox it keeps its days, and stays an all-day one.
		$this->assertTrue( ZSCH_Time_Ask::from_mailbox( $this->sam, $this->raw( $days ), self::utc( self::day( 14 ) . ' 00:00:00' ), self::utc( self::day( 16 ) . ' 23:59:59' ), false ) );
		$ask = ZSCH_Time_Ask::open_for( $days );
		$this->assertTrue( ZSCH_Time_Ask::answer( $this->office, (int) $ask['id'], true )['success'] );
		$row = $this->raw( $days );
		$this->assertSame( array( self::utc( self::day( 14 ) . ' 00:00:00' ), self::utc( self::day( 16 ) . ' 23:59:59' ), 1 ), array( $row['start_utc'], $row['end_utc'], (int) $row['is_all_day'] ) );
	}

	public function test_a_visit_that_is_over_offers_no_ask(): void {
		list( , $appt ) = $this->timed();
		global $wpdb;
		$d = self::day( -1 );
		$wpdb->update( self::t( 'zsch_appointments' ), array( 'start_utc' => self::utc( $d . ' 09:00:00' ), 'end_utc' => self::utc( $d . ' 11:00:00' ) ), array( 'id' => $appt ) );
		$week  = array_column( ZSCH_Booking::board( $this->sam, $d, 1 )['visits'], null, 'id' )[ $appt ];
		$month = array_column( $this->rest( $this->sam, 'GET', '/events', array( 'start' => $d, 'end' => $d, 'scope' => 'all' ) )[1]['events'], null, 'id' )[ $appt ];
		$sheet = ZSCH_Booking::options( $this->sam, '', '', $appt )['booked'];
		foreach ( array( 'week' => $week, 'month' => $month, 'sheet' => $sheet ) as $where => $v ) {
			$this->assertSame( array( false, 'That visit is over, so its time stays.' ), array( $v['asks'], $v['stays'] ), $where );
		}
		$this->assertFalse( $week['can_move'] );
		$this->assertSame( 'That visit is over, so its time stays.', ZSCH_Booking::move( $this->sam, $appt, array( 'date' => self::day(), 'start' => '15:00', 'end' => '16:00' ) )['error'] );
	}

	public function test_an_ask_nobody_answered_says_so(): void {
		list( , $appt ) = $this->timed();
		$this->ask( $this->sam, $appt );
		ZSCH_Time_Ask::$now = strtotime( $this->raw( $appt )['end_utc'] . ' UTC' ) + 13 * HOUR_IN_SECONDS;
		$this->assertSame( array(), ZSCH_Time_Ask::lists( $this->office )['to_answer'] );
		$this->assertSame( array( 'late' ), array_column( ZSCH_Time_Ask::lists( $this->sam )['mine'], 'status' ) );
	}

	/* ── the copy in the mailbox, and a long list ────────────────────────────── */

	public function test_the_copy_in_the_mailbox_is_put_back_where_the_visit_is(): void {
		list( , $appt ) = $this->timed();
		update_option( 'zsch_graph_config', array( 'tenant_id' => 't-1', 'client_id' => 'c-1', 'sync_enabled' => true ) );
		update_option( 'zsch_graph_secret', 'not-a-secret' );
		ZSCH_Settings::set_cached_token( 'tok', 3600 );
		update_user_meta( $this->sam, ZSCH_Mailboxes::META_OK, 'sam.example@example.com' );
		$this->put( 'zsch_graph_map', array( 'appointment_id' => $appt, 'graph_user' => 'sam.example@example.com', 'graph_event_id' => 'ev-1', 'etag' => 'W/"one"' ) );
		// The mailbox: a change that is based on an older state of the copy is refused, as Outlook does it.
		$box  = (object) array( 'etag' => 'W/"two"', 'start' => self::utc( self::day( 8 ) . ' 13:00:00' ), 'said' => array() );   // Sam has dragged it there
		$http = static function ( $pre, $args, $url ) use ( $box ) {
			if ( 'PATCH' !== $args['method'] ) {
				return $pre;
			}
			$ok          = ( $args['headers']['If-Match'] ?? $box->etag ) === $box->etag;
			$to          = json_decode( $args['body'], true )['start'];
			$box->said[] = $ok ? 200 : 412;
			if ( $ok ) {
				$box->etag  = 'W/"three"';
				$box->start = ( new DateTime( $to['dateTime'], new DateTimeZone( $to['timeZone'] ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
			}
			return array( 'headers' => array(), 'cookies' => array(), 'filename' => null, 'response' => array( 'code' => $ok ? 200 : 412, 'message' => '' ), 'body' => wp_json_encode( $ok ? array( 'id' => 'ev-1', '@odata.etag' => $box->etag ) : array( 'error' => array( 'message' => 'precondition failed' ) ) ) );
		};
		add_filter( 'pre_http_request', $http, 10, 3 );
		for ( $i = 0; $i < 3; $i++ ) {
			$at = static function ( string $utc ) { return array( 'dateTime' => str_replace( ' ', 'T', $utc ), 'timeZone' => 'UTC' ); };
			self::call( 'ZSCH_Appointments', 'reconcile_locked', $this->sam, 'sam.example@example.com', array( array( 'start' => $at( $box->start ), 'end' => $at( gmdate( 'Y-m-d H:i:s', strtotime( $box->start . ' UTC' ) + 7200 ) ), 'id' => 'ev-1', 'subject' => 'x', 'bodyPreview' => '', 'location' => array( 'displayName' => '' ), 'lastModifiedDateTime' => '2099-01-01T00:00:00Z', '@odata.etag' => $box->etag ) ) );
		}
		remove_filter( 'pre_http_request', $http, 10 );
		$this->assertSame( array( array( 200 ), $this->start( $appt ) ), array( $box->said, $box->start ), 'once, and it shows the time that counts' );
		$this->assertNotNull( ZSCH_Time_Ask::open_for( $appt ), 'and what Sam would like is asked' );
	}

	public function test_a_list_of_jobs_without_a_time_is_read_together(): void {
		global $wpdb;
		$reads = function () use ( $wpdb ): int {
			$this->ajax( $this->sam, 'zjob_list' );
			$n = $wpdb->num_queries;
			$this->ajax( $this->sam, 'zjob_list' );
			return $wpdb->num_queries - $n;
		};
		$more = function ( int $n ): void {
			while ( $n-- > 0 ) {
				$this->job( array( 'estimate_id' => $this->project( $this->office )[1] ) );
			}
		};
		foreach ( array( 'ask', 'office' ) as $rule ) {
			update_option( 'zjob_time_rule', $rule );
			$more( 4 );
			$few = $reads();
			$more( 16 );
			$this->assertLessThanOrEqual( $few + 2, $reads(), $rule );
		}
	}
}
