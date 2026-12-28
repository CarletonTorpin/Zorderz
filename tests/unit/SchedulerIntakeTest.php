<?php
/**
 * Scheduler — a launch from another app: what its answer may carry, and what a token is good for.
 *
 *   - Whatever a contributor answers is cleaned here: unknown fields and money never pass, times are times, people are
 *     ids. Nobody answering, a no in words and "already booked" are three different answers.
 *   - A token belongs to one person. Reading it spends nothing; only a save that succeeded spends it, so a refused
 *     time can be corrected without losing what the visit is for.
 *   - What a visit is for comes from the token and never from the request.
 *   - A test Project's visit is the booking sheet's alone: the general editor refuses its launch and its token.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerIntakeTest extends ZSchBk_Case {

	/** Answer a launch with this. */
	private function answers( $bundle ): void {
		$GLOBALS['zdz_test_filters']['zdz_compose_context'] = static function () use ( $bundle ) { return $bundle; };
	}

	private function save( int $uid, array $over = array() ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZSCH_REST::create_event( new WP_REST_Request( $over + array(
			'title' => 'Site check', 'start_local' => self::workday() . ' 10:00:00', 'end_local' => self::workday() . ' 11:00:00', 'calendar_scope' => 'shared',
		) ) )->get_data();
	}

	/* ── what an answer may carry ──────────────────────────────────────────── */

	public function test_an_answer_is_cleaned_field_by_field(): void {
		$this->answers( array(
			'origin'  => array( 'ns' => 'project', 'ref_id' => self::PROJECT ),
			'prefill' => array(
				'title' => ' Casey Example ', 'location' => '12 Sample Street', 'price' => 111, 'owner_id' => -5, 'duration_min' => '90', 'kind' => 'party',
				'participant_user_ids' => array( '3', 3, 0, 'x', array( 4 ), 4 ), 'attendees' => array( 'casey@example.com', 'not an address' ),
				'start_local' => '2026-11-27T09:30', 'end_local' => 'later',
			),
			'suggest' => array( 'user_id' => '3', 'why' => 'x' ),
			'facts'   => array( array( 'label' => 'Code', 'value' => 'P-1001' ), 'x', array( 'label' => 'a' ), array( 'label' => 'b' ), array( 'label' => 'c' ), array( 'label' => 'd' ) ),
			'pv_test' => '7 or 1=1',
		) );
		$b = Zsch_Intake::compose( 'project', self::PROJECT, self::ALEX );
		$this->assertTrue( $b['ok'] );
		$this->assertSame( array( 'ns' => 'project', 'ref_id' => self::PROJECT ), $b['origin'] );
		$this->assertSame( array(
			'title' => 'Casey Example', 'location' => '12 Sample Street', 'body' => '', 'owner_id' => 0, 'duration_min' => 90, 'attendees' => array( 'casey@example.com' ),
			'kind' => 'install', 'participant_user_ids' => array( 3, 4 ), 'start_local' => '2026-11-27 09:30:00', 'end_local' => '',
		), $b['prefill'], 'no price, no made-up kind, no half a time' );
		$this->assertSame( array( 'user_id' => 3 ), $b['suggest'] );
		$this->assertCount( 4, $b['facts'] );
		$this->assertArrayNotHasKey( 'pv_test', $b, 'an id is digits or it is nothing' );
	}

	public function test_no_answer_a_no_and_already_booked_are_told_apart(): void {
		$this->answers( array() );
		$b = Zsch_Intake::compose( 'project', self::PROJECT, self::ALEX );
		$this->assertSame( array( false, false, '' ), array( $b['ok'], $b['told_no'], $b['refused'] ) );
		$this->assertSame( self::PROJECT, $b['origin']['ref_id'], 'what was launched is still known' );

		$this->answers( array( 'ok' => false, 'error' => 'That job is closed.' ) );
		$b = Zsch_Intake::compose( 'project', self::PROJECT, self::ALEX );
		$this->assertSame( array( false, true, 'That job is closed.' ), array( $b['ok'], $b['told_no'], $b['error'] ) );

		$this->answers( array( 'refused' => 'already_booked', 'appt_id' => '111', 'when' => 'Fri Nov 27', 'error' => array( 'x' ), 'prefill' => array( 'title' => 'x' ) ) );
		$b = Zsch_Intake::compose( 'project', self::PROJECT, self::ALEX );
		$this->assertSame( array( false, 'already_booked', 111, 'Fri Nov 27' ), array( $b['ok'], $b['refused'], $b['appt_id'], $b['when'] ) );
		$this->assertNotSame( '', $b['error'], 'a refusal always has a sentence' );

		$this->answers( 'nonsense' );
		$this->assertFalse( Zsch_Intake::compose( 'project', self::PROJECT, self::ALEX )['ok'] );
	}

	/* ── the general editor's launch ───────────────────────────────────────── */

	public function test_the_launch_gives_a_token_and_never_the_origin(): void {
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$r = Zsch_Intake::open( 'project', self::PROJECT, self::ALEX );
		$this->assertTrue( $r['ok'] );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $r['token'] );
		$this->assertStringNotContainsString( self::PROJECT, (string) json_encode( $r ) );
		$this->assertNotEmpty( $r['suggest'] );
		$this->assertSame( self::PROJECT, Zsch_Intake::peek( $r['token'], self::ALEX )['origin']['ref_id'] );
		$this->assertArrayNotHasKey( 'sheet', Zsch_Intake::peek( $r['token'], self::ALEX ), 'only the booking sheet keeps the whole answer' );
	}

	public function test_the_editor_is_told_whose_calendar_only_when_it_will_be_so(): void {
		$this->assertSame( self::SAM, Zsch_Intake::open( 'project', self::PROJECT, self::JORDAN )['prefill']['owner_id'], 'somebody who books for others' );
		$this->assertSame( 0, Zsch_Intake::open( 'project', self::PROJECT, self::RILEY )['prefill']['owner_id'], 'anyone else makes it their own' );
		$this->assertSame( self::SAM, Zsch_Intake::open( 'project', self::PROJECT, self::SAM )['prefill']['owner_id'] );
	}

	public function test_a_launch_that_is_refused_keeps_nothing(): void {
		$this->linked[ self::PROJECT . '|install' ] = 111;
		$r = Zsch_Intake::open( 'project', self::PROJECT, self::ALEX );
		$this->assertSame( array( true, 'already_booked', 111 ), array( $r['ok'], $r['refused'], $r['appt_id'] ) );
		$this->answers( array( 'ok' => false, 'error' => 'Not yours.' ) );
		$this->assertSame( array( 'ok' => false, 'error' => 'Not yours.' ), Zsch_Intake::open( 'project', self::PROJECT, self::SAM ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'] );
	}

	public function test_a_launch_nobody_answers_still_opens_an_empty_editor(): void {
		$this->answers( array() );
		$r = Zsch_Intake::open( 'project', self::PROJECT, self::SAM );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( '', $r['prefill']['title'] );
		$this->assertSame( self::PROJECT, Zsch_Intake::peek( $r['token'], self::SAM )['origin']['ref_id'], 'and the save can still be linked' );
	}

	public function test_a_test_projects_launch_belongs_to_the_booking_sheet(): void {
		$r = Zsch_Intake::open( 'project', self::TEST, self::BLAKE );
		$this->assertSame( array( false, 'zsch_pv_book_only' ), array( $r['ok'], $r['code'] ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_transients'] );

		$sheet = $this->sheet( self::BLAKE, self::TEST )['token'];
		$res   = $this->save( self::BLAKE, array( 'intake_token' => $sheet ) );
		$this->assertSame( array( false, 'zsch_pv_book_only' ), array( $res['success'], $res['code'] ), 'nor is its sheet a way into the editor' );
		$this->assertNotSame( array(), Zsch_Intake::peek( $sheet, self::BLAKE ), 'and the sheet is still good' );
	}

	/* ── one person's token ────────────────────────────────────────────────── */

	public function test_a_token_is_one_persons_and_reading_it_spends_nothing(): void {
		$t = Zsch_Intake::open( 'project', self::PROJECT, self::SAM )['token'];
		$this->assertSame( array(), Zsch_Intake::peek( $t, self::ALEX ), 'somebody else\'s' );
		Zsch_Intake::release( $t, self::ALEX );
		$this->assertNotSame( array(), Zsch_Intake::peek( $t, self::SAM ), 'and nobody else can spend it' );
		$this->assertNotSame( array(), Zsch_Intake::peek( strtoupper( $t ), self::SAM ) );
		foreach ( array( '', 'x', str_repeat( '0', 32 ) ) as $bad ) {
			$this->assertSame( array(), Zsch_Intake::peek( $bad, self::SAM ) );
		}
		$this->assertSame( self::PROJECT, Zsch_Intake::claim( $t, self::SAM )['ref_id'] );
		$this->assertSame( array(), Zsch_Intake::claim( $t, self::SAM ), 'once' );
		$this->assertSame( '', Zsch_Intake::stash_sheet( array( 'ok' => false ), self::SAM ), 'nothing is kept for an answer that was no' );
	}

	public function test_a_refused_save_keeps_the_token_and_a_good_one_spends_it(): void {
		$GLOBALS['zdz_test_current_user'] = self::SAM;
		$t    = Zsch_Intake::open( 'project', self::PROJECT, self::SAM )['token'];
		$res  = $this->save( self::SAM, array( 'intake_token' => $t, 'end_local' => self::workday() . ' 09:00:00' ) );
		$this->assertFalse( $res['success'], 'it ends before it starts' );
		$this->assertNotSame( array(), Zsch_Intake::peek( $t, self::SAM ) );

		$res = $this->save( self::SAM, array( 'intake_token' => $t, 'origin' => array( 'ns' => 'project', 'ref_id' => self::QUOTE ), 'visit_kind' => 'install', 'pv_test' => self::PV ) );
		$this->assertTrue( $res['success'] );
		$this->assertSame( array(), Zsch_Intake::peek( $t, self::SAM ), 'spent' );
		$row = $this->raw( (int) $res['id'] );
		$this->assertSame( array( '', '0' ), array( $row['visit_kind'], (string) $row['pv_test'] ), 'a request cannot make a booked visit, nor a test one' );
	}
}
