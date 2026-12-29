<?php
/**
 * Scheduler — the week board and the booking sheet for an account in Privacy View.
 *
 *   - Closed until an administrator opens it: "look" opens the board, "book" the board and booking on test Projects.
 *     While it is closed the platform's lists come back as they were.
 *   - The account gets no REST route of the app, whatever was listed; everyone else is unaffected.
 *   - It books, moves and cancels on test Projects only, for itself or its one administrator only. Not known is no.
 *   - What it reads is coded where the data is: people as You, Your administrator or a code; a visit on a real Project is its
 *     code alone; anything else goes through the platform's prose pass; test Projects keep their street and town.
 *   - The platform's own pass over the reply leaves this app's words as they are.
 *   - The assistant's schedule verbs refuse it.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-terms-note.php'; // the business's test mark

final class SchedulerPrivacyViewTest extends ZSchBk_Case {

	const CUSTOMER = 'Casey Example';

	protected function setUp(): void {
		parent::setUp();
		$this->mode( 'book' );
		// Jobs: which Projects this account may open, and which an administrator marked as a test.
		$GLOBALS['zdz_test_filters']['zdz_notes_project'] = static function ( $x, $pid, $uid = 0 ) {
			$known = array( self::TEST => array( 'marked_test' => true ), self::PROJECT => array( 'marked_test' => false, 'customer' => self::CUSTOMER ) );
			return $known[ $pid ] ?? null;
		};
		$GLOBALS['zdz_test_current_user'] = self::PV;
	}

	private function mode( string $m ): void {
		$GLOBALS['zdz_test_options'][ ZSCH_Privacy_View::MODE_OPTION ] = $m;
		ZSCH_Privacy_View::flush();
	}

	/** Open the sheet and press Book, as the page does. */
	private function press( array $over = array(), string $project = self::TEST ): array {
		$o = ZSCH_Privacy_View::options( self::PV, 'project', $project, 0 );
		$this->assertTrue( $o['success'], (string) ( $o['error'] ?? '' ) );
		return ZSCH_Privacy_View::book( self::PV, $over + array(
			'sheet' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::PV ), 'note' => '',
			'client_request_id' => 'pv-' . bin2hex( random_bytes( 6 ) ), 'shown' => array(),
		) );
	}

	/** One answer as the page gets it: coded here, then read again by the platform. */
	private function sent( string $action, array $res ): array {
		ZDZ_Privacy_View::flush();
		$coded = ZSCH_Privacy_View::code_view( $action, $res, self::PV );
		$text  = ZDZ_Privacy_View::mask_json_text( (string) json_encode( array( 'success' => true, 'data' => $coded ) ) );
		$back  = json_decode( (string) $text, true );
		$this->assertIsArray( $back );
		return $back['data'];
	}

	/* ── the switch ────────────────────────────────────────────────────────── */

	public function test_it_is_closed_until_an_administrator_opens_it(): void {
		unset( $GLOBALS['zdz_test_options'][ ZSCH_Privacy_View::MODE_OPTION ] );
		foreach ( array( null, 'off', 'yes', 1, array( 'book' ) ) as $m ) {
			if ( null !== $m ) {
				$GLOBALS['zdz_test_options'][ ZSCH_Privacy_View::MODE_OPTION ] = $m;
			}
			$this->assertSame( 'off', ZSCH_Privacy_View::mode() );
			$this->assertSame( array( 'other' ), ZSCH_Privacy_View::allowed_ajax( array( 'other' ) ) );
			$this->assertSame( array( 'other' => array( 'x' ) ), ZSCH_Privacy_View::ajax_keys( array( 'other' => array( 'x' ) ) ) );
			$this->assertSame( array( 'other' ), ZSCH_Privacy_View::allowed_apps( array( 'other' ) ) );
			$this->assertSame( array( 'One phrase' ), ZSCH_Privacy_View::app_phrases( array( 'One phrase' ) ) );
			$this->assertFalse( ZSCH_Privacy_View::may( 'zsch_pv_board' ) );
		}
		$this->assertSame( 'off', ZSCH_Privacy_View::clean_mode( 'everything' ) );
		$this->assertSame( 'look', ZSCH_Privacy_View::clean_mode( 'look' ) );
	}

	public function test_looking_opens_the_board_and_booking_opens_the_rest(): void {
		$this->mode( 'look' );
		$this->assertSame( array( 'other', 'zsch_pv_board' ), ZSCH_Privacy_View::allowed_ajax( array( 'other' ) ) );
		$this->assertSame( array( 'zsch_pv_board' => array( 'start', 'days' ) ), ZSCH_Privacy_View::ajax_keys( array() ) );
		$this->assertSame( array( 'scheduler' ), ZSCH_Privacy_View::allowed_apps( array() ) );
		$this->assertFalse( ZSCH_Privacy_View::may( 'zsch_pv_book' ) );

		$this->mode( 'book' );
		$this->assertSame( array( 'zsch_pv_board', 'zsch_pv_options', 'zsch_pv_days', 'zsch_pv_book', 'zsch_pv_move', 'zsch_pv_cancel' ), ZSCH_Privacy_View::allowed_ajax( array() ) );
		$this->assertSame( ZSCH_Privacy_View::FIELDS, ZSCH_Privacy_View::ajax_keys( array() ) );
		$this->assertNotContains( 'token', ZSCH_Privacy_View::FIELDS['zsch_pv_book'], 'a sign-in handler may read that name' );
		$this->assertFalse( ZSCH_Privacy_View::may( 'zsch_pv_boards' ) );
		$this->assertContains( 'Your administrator', ZSCH_Privacy_View::app_phrases( array() ) );
	}

	/* ── REST ──────────────────────────────────────────────────────────────── */

	public function test_the_account_gets_no_rest_route_of_the_app(): void {
		$ours = '/' . ZDZ_REST_NS . ZSCH_REST::ROUTE_BASE;
		$this->assertSame( array( '/zorderz/v1/other', $ours . '-other/x' ), ZSCH_Privacy_View::allowed_rest( array( '/zorderz/v1/other', $ours, $ours . '/board', ltrim( $ours, '/' ) . '/team', $ours . '-other/x' ) ) );

		$to  = static function ( string $route ) {
			return new class( $route ) {
				private $r;
				public function __construct( $r ) { $this->r = $r; }
				public function get_route() { return $this->r; }
			};
		};
		$res = ZSCH_Privacy_View::guard( null, null, $to( $ours . '/events' ) );
		$this->assertTrue( is_wp_error( $res ) );
		$this->assertNull( ZSCH_Privacy_View::guard( null, null, $to( '/zorderz/v1/other' ) ) );
		$this->assertSame( 'done', ZSCH_Privacy_View::guard( 'done', null, $to( $ours . '/events' ) ), 'an answer another guard gave stands' );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->assertNull( ZSCH_Privacy_View::guard( null, null, $to( $ours . '/events' ) ), 'nobody else is stopped' );
	}

	/* ── which Projects ────────────────────────────────────────────────────── */

	public function test_only_a_test_project_opens_the_sheet(): void {
		$this->assertTrue( ZSCH_Privacy_View::options( self::PV, 'project', self::TEST, 0 )['success'] );
		foreach ( array( array( 'project', self::PROJECT ), array( 'project', self::QUOTE ), array( 'project', '' ), array( 'project', "x' or 1" ), array( 'estimate', self::TEST ) ) as $w ) {
			$r = ZSCH_Privacy_View::options( self::PV, $w[0], $w[1], 0 );
			$this->assertSame( array( false, ZSCH_Privacy_View::not_test() ), array( $r['success'], $r['error'] ), implode( ' ', $w ) );
		}
		$this->assertCount( 1, $GLOBALS['zdz_test_transients'], 'and nothing is kept for the others' );
	}

	public function test_a_test_customer_or_the_accounts_own_test_makes_one_and_silence_does_not(): void {
		$GLOBALS['zdz_test_filters']['zdz_notes_project'] = static function ( $x, $pid ) {
			return array( self::PROJECT => array( 'customer' => 'Test Customer Example' ), self::QUOTE => array( 'marked_test' => 1, 'customer' => self::CUSTOMER ) )[ $pid ] ?? null;
		};
		$this->assertTrue( ZSCH_Privacy_View::project_is_test( self::PROJECT, self::PV ), 'the customer carries the test mark' );
		$this->assertFalse( ZSCH_Privacy_View::project_is_test( self::QUOTE, self::PV ), 'only a clear yes is one' );
		$this->assertFalse( ZSCH_Privacy_View::project_is_test( self::TEST, self::PV ), 'no answer is no' );
		$this->assertTrue( ZSCH_Privacy_View::options( self::PV, 'project', self::TEST, 0 )['success'], 'though its bundle says whose test it is' );
		$this->assertFalse( ZSCH_Privacy_View::project_is_test( self::PROJECT, 0 ) );
	}

	/* ── booking ───────────────────────────────────────────────────────────── */

	public function test_it_books_a_test_visit_for_itself_or_its_admin(): void {
		$r   = $this->press( array( 'crew' => array( self::BLAKE, self::PV ), 'note' => 'Bring the ladder' ) );
		$this->assertTrue( $r['success'], (string) ( $r['error'] ?? '' ) );
		$row = $this->raw( (int) $r['appointment']['id'] );
		$this->assertSame( array( (string) self::BLAKE, (string) self::PV, 'install' ), array( (string) $row['owner_user_id'], (string) $row['pv_test'], $row['visit_kind'] ) );

		$r = $this->press_again_with( array( self::PV, self::SAM ) );
		$this->assertSame( array( false, ZSCH_Privacy_View::not_crew() ), array( $r['success'], $r['error'] ) );
	}

	/** A second test Project's sheet, pressed with this crew. */
	private function press_again_with( array $crew ): array {
		$this->projects[ self::QUOTE ]['pv'] = self::PV;
		return $this->press( array( 'crew' => $crew ), self::QUOTE );
	}

	public function test_a_real_projects_sheet_is_refused_at_the_press_too(): void {
		// Its admin's session may hold a real sheet; a token only ever opens for the person it was made for.
		$real = $this->sheet( self::PV, self::PROJECT );
		$this->assertTrue( $real['success'], 'the plain class does not know Privacy View' );
		$r = ZSCH_Privacy_View::book( self::PV, array( 'sheet' => $real['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::PV ), 'client_request_id' => 'k-1' ) );
		$this->assertSame( ZSCH_Privacy_View::not_test(), $r['error'] );
		$r = ZSCH_Privacy_View::book( self::PV, array( 'sheet' => 'nothing', 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::PV ), 'client_request_id' => 'k-2' ) );
		$this->assertFalse( $r['success'] );
		$this->assertSame( '0', (string) $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
	}

	public function test_a_press_sent_again_answers_with_the_visit_it_made(): void {
		$o  = ZSCH_Privacy_View::options( self::PV, 'project', self::TEST, 0 );
		$in = array( 'sheet' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::PV ), 'client_request_id' => 'pv-twice-1', 'shown' => array() );
		$a  = ZSCH_Privacy_View::book( self::PV, $in );
		$b  = ZSCH_Privacy_View::book( self::PV, $in );
		$this->assertSame( $a['appointment']['id'], $b['appointment']['id'] );
		$this->assertTrue( $b['replayed'] );
	}

	public function test_only_test_visits_are_moved_or_cancelled(): void {
		$real = $this->row( array( 'owner_user_id' => self::PV, 'visit_kind' => 'install' ) );   // its own, on a real Project
		$this->linked[ self::PROJECT . '|install' ] = $real;
		$when = array( 'date' => self::workday( 2 ), 'start' => '13:00', 'end' => '14:00' );
		$this->assertSame( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::move( self::PV, $real, $when + array( 'crew' => array( self::PV ) ) )['error'] );
		$this->assertSame( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::cancel( self::PV, $real )['error'] );
		$this->assertSame( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::cancel( self::PV, 0 )['error'] );

		$id = $this->test_visit();
		$this->assertSame( ZSCH_Privacy_View::not_crew(), ZSCH_Privacy_View::move( self::PV, $id, $when + array( 'crew' => array( self::PV, self::SAM ) ) )['error'] );
		$this->assertTrue( ZSCH_Privacy_View::move( self::PV, $id, $when + array( 'crew' => array( self::PV ) ) )['success'] );
		$this->assertTrue( ZSCH_Privacy_View::cancel( self::PV, $id )['success'] );
	}

	public function test_another_accounts_test_visit_is_not_its_own(): void {
		$id = $this->test_visit();
		$this->db->query( 'UPDATE wp_zsch_appointments SET pv_test = 70 WHERE id = ' . $id );
		$this->assertSame( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::cancel( self::PV, $id )['error'] );
	}

	public function test_an_appointment_named_with_another_project_is_refused(): void {
		$id = $this->test_visit();
		$this->linked[ self::TEST . '|install' ] = $id;
		$this->assertSame( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::options( self::PV, 'project', self::QUOTE, $id )['error'] );
		$this->assertSame( $id, ZSCH_Privacy_View::options( self::PV, 'project', self::TEST, $id )['booked']['appt_id'] );
	}

	/* ── what it reads ─────────────────────────────────────────────────────── */

	public function test_the_sheet_offers_two_people_and_no_reason_or_full_address(): void {
		$this->projects[ self::TEST ]['installer'] = self::SAM;
		$this->projects[ self::TEST ]['prefill']   = array( 'start_local' => self::workday( 3 ) . ' 09:00' );
		$this->projects[ self::TEST ]['facts']     = array( array( 'label' => 'Basis', 'value' => 'Sam Example is nearby' ) );
		$o = $this->sent( 'zsch_pv_options', ZSCH_Privacy_View::options( self::PV, 'project', self::TEST, 0 ) );
		$this->assertEqualsCanonicalizing( array( self::PV, self::BLAKE ), array_column( $o['people'], 'user_id' ) );
		$this->assertEqualsCanonicalizing( array( 'You', 'Your administrator' ), array_column( $o['people'], 'name' ) );
		$this->assertSame( array( self::workday( 3 ), '', 0 ), array( $o['hint']['date'], $o['hint']['basis'], $o['hint']['assignee_user_id'] ) );
		$this->assertSame( '', $o['place']['address'] );
		$this->assertStringNotContainsString( 'Sam', (string) json_encode( $o ) );
		$this->assertStringNotContainsString( 'Blake', (string) json_encode( $o ) );
	}

	public function test_a_booked_line_names_nobody(): void {
		$r = $this->sent( 'zsch_pv_book', $this->press( array( 'crew' => array( self::BLAKE, self::PV ) ) ) );
		$this->assertStringEndsWith( '9 to 10 AM · Your administrator, You', $r['line'] );
		$this->assertSame( '', $r['appointment']['title'] );
		$this->assertStringNotContainsString( 'Blake', (string) json_encode( $r ) );
	}

	public function test_the_board_is_coded_and_only_test_visits_can_be_moved(): void {
		$real = $this->row( array( 'title' => self::CUSTOMER . ', panels', 'visit_kind' => 'install', 'owner_user_id' => self::SAM ) );
		$this->linked[ self::PROJECT . '|install' ] = $real;
		$loose = $this->row( array( 'title' => 'Call Casey Example 555-0111', 'owner_user_id' => self::PV ) );   // its own, linked to nothing
		$test  = $this->test_visit();
		$this->linked[ self::TEST . '|install' ] = $test;

		$b    = ZSCH_Privacy_View::board( self::PV, self::workday(), 1 );
		$sent = $this->sent( 'zsch_pv_board', $b );
		$by   = array_column( $sent['visits'], null, 'id' );
		$this->assertSame( array( 'P-1001', false ), array( $by[ $real ]['title'], $by[ $real ]['can_move'] ), 'a real job is its code' );
		$this->assertStringNotContainsString( 'Casey', $by[ $loose ]['title'] );
		$this->assertStringNotContainsString( '555-0111', $by[ $loose ]['title'] );
		$this->assertFalse( $by[ $loose ]['can_move'] );
		$this->assertTrue( $by[ $test ]['can_move'] );
		$this->assertTrue( $by[ $test ]['test'] );
		$this->assertTrue( $sent['pv'] );
		$this->assertFalse( $sent['can_search'], 'the job search reads customers\' names' );

		$text = (string) json_encode( $sent );
		foreach ( array( 'Alex', 'Jordan', 'Sam ', 'Riley', 'Blake', '12 Sample Street' ) as $word ) {
			$this->assertStringNotContainsString( $word, $text );
		}
		$people = array_column( $sent['people'], null, 'user_id' );
		$this->assertSame( array( 'You', 'ME' ), array( $people[ self::PV ]['name'], $people[ self::PV ]['initials'] ) );
		$this->assertSame( 'Your administrator', $people[ self::BLAKE ]['name'] );
		$this->assertSame( ZDZ_Privacy_View::staff( self::SAM ), $people[ self::SAM ]['name'], 'anyone else is the same code as everywhere' );
		$this->assertSame( '', $people[ self::SAM ]['color'], 'a colour is a person\'s own' );

		$this->mode( 'look' );
		$b = $this->sent( 'zsch_pv_board', ZSCH_Privacy_View::board( self::PV, self::workday(), 1 ) );
		$this->assertFalse( $b['can_book'] );
		$this->assertSame( array( false, false, false ), array_column( $b['visits'], 'can_move' ), 'looking moves nothing' );
	}

	public function test_the_work_list_is_test_projects_only(): void {
		$this->assertNull( ZSCH_Privacy_View::board( self::PV, self::workday(), 1 )['needs_day'], 'nobody answers: nothing is said' );
		$GLOBALS['zdz_test_filters']['zsch_board_needs_day'] = static function () {
			$hint = array( 'date' => ZSchBk_Case::soon(), 'time' => '09:00', 'basis' => 'x' );
			return array(
				array( 'project_id' => self::PROJECT, 'street' => '12 Sample Street', 'hint' => $hint ),
				array( 'project_id' => self::TEST, 'street' => '56 Sample Street', 'hint' => $hint ),
			);
		};
		$b = ZSCH_Privacy_View::board( self::PV, self::workday(), 1 );
		$this->assertSame( array( self::TEST ), array_column( $b['needs_day'], 'project_id' ) );
		$this->assertSame( array( self::TEST ), array_column( $b['hints'], 'project_id' ) );
	}

	public function test_the_day_list_says_only_when(): void {
		$this->row( array( 'title' => self::CUSTOMER, 'owner_user_id' => self::BLAKE, 'calendar_scope' => 'personal' ) );
		$d = $this->sent( 'zsch_pv_days', ZSCH_Booking::days( self::PV, array( self::PV, self::BLAKE ), self::workday(), 1 ) );
		$this->assertSame( array( array( 'start' => '09:00', 'end' => '10:00' ) ), $d['days'][0]['busy'] );
		$this->assertStringNotContainsString( 'Casey', (string) json_encode( $d ) );
	}

	public function test_a_refusal_is_sent_as_it_is(): void {
		foreach ( array( ZSCH_Privacy_View::not_test(), ZSCH_Privacy_View::not_crew(), ZSCH_PV_Test::w_crew() ) as $words ) {
			$this->assertSame( $words, $this->sent( 'zsch_pv_book', array( 'success' => false, 'error' => $words ) )['error'] );
		}
	}

	/* ── the assistant ─────────────────────────────────────────────────────── */

	public function test_the_assistants_schedule_verbs_refuse_it(): void {
		$this->row( array( 'title' => self::CUSTOMER ) );
		$a = ZSCH_ZANA_Bridge::availability_lookup( array( 'user_id' => self::SAM, 'start' => self::workday(), 'end' => self::workday() ) );
		$this->assertStringContainsString( 'Not available in Privacy View', (string) json_encode( $a ) );
		$this->assertStringNotContainsString( 'Casey', (string) json_encode( $a ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->assertStringNotContainsString( 'Not available in Privacy View', (string) json_encode( ZSCH_ZANA_Bridge::availability_lookup( array( 'user_id' => self::SAM, 'start' => self::workday(), 'end' => self::workday() ) ) ) );
	}
}
