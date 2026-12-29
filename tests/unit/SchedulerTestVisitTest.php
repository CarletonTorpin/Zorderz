<?php
/**
 * Scheduler — a Privacy View account's test visit is for that account and its admin, and busy time to everyone else.
 *
 *   - The mark is on the row, written only by ZSCH_PV_Test::create(), in the insert that makes the visit; every rule
 *     for making one refuses with a sentence.
 *   - Everybody but the two sees "Busy" on every surface (the calendar, the board, the assistant, the Project), and
 *     nobody but the two may move, cancel or join it; the general editor changes it for nobody.
 *   - When an administrator chooses another admin for the account, the old one's mailbox gets nothing more and what
 *     happens there changes nothing here.
 *   - Without the column seen, or with nobody to ask, no test visit can be made.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/scheduler-booking-env.php';

final class SchedulerTestVisitTest extends ZSchBk_Case {

	private function data( array $over = array() ): array {
		return $over + array(
			'title' => 'Install · 56 Sample Street, Sampletown', 'start_local' => self::workday() . ' 10:00:00', 'end_local' => self::workday() . ' 12:00:00',
			'time_zone' => self::ZONE, 'calendar_scope' => 'shared', 'owner_id' => self::PV,
		);
	}

	/* ── the column ────────────────────────────────────────────────────────── */

	public function test_an_update_adds_the_columns_last_and_every_old_row_takes_the_defaults(): void {
		$db = new ZSchBk_DB();
		$db->make( ZSCH_PLUGIN_DIR . 'db/migrate-1.10.0.php' );
		$db->insert( 'wp_zsch_appointments', array( 'owner_user_id' => 3, 'title' => 'Before', 'start_utc' => '2026-01-01 00:00:00', 'end_utc' => '2026-01-01 01:00:00' ) );
		$db->make( ZSCH_PLUGIN_DIR . 'db/migrate-1.11.0.php' );
		$this->assertSame( array( 'visit_kind', 'pv_test' ), array_slice( $db->columns( 'wp_zsch_appointments' ), -2 ) );
		$row = $db->get_row( 'SELECT * FROM wp_zsch_appointments', ARRAY_A );
		$this->assertSame( array( '', '0' ), array( $row['visit_kind'], $row['pv_test'] ) );
		$fresh = new ZSchBk_DB();
		$fresh->make( ZSCH_PLUGIN_DIR . 'db/migrate-1.11.0.php' );
		$this->assertSame( $db->columns( 'wp_zsch_appointments' ), $fresh->columns( 'wp_zsch_appointments' ), 'a new install and an updated one agree' );
	}

	public function test_the_column_is_believed_only_once_a_database_that_answered_showed_it(): void {
		require_once ZSCH_PLUGIN_DIR . 'db/migrate-1.11.0.php';
		$this->assertSame( ZSCH_Migrate_1_11_0::OPTION, ZSCH_PV_Test::COL_OPTION );
		unset( $GLOBALS['zdz_test_options']['zsch_pv_test_col'] );
		$this->assertFalse( ZSCH_PV_Test::ready() );
		$this->db->describe_fails = true;
		$this->assertNull( ZSCH_Migrate_1_11_0::record_column() );
		$this->assertArrayNotHasKey( 'zsch_pv_test_col', $GLOBALS['zdz_test_options'], 'no answer writes nothing' );
		$this->db->describe_fails = false;
		$this->assertTrue( ZSCH_Migrate_1_11_0::record_column() );
		$this->assertTrue( ZSCH_PV_Test::ready() );
		$this->db->describe_fails = true;
		ZSCH_Migrate_1_11_0::record_column();
		$this->assertTrue( ZSCH_PV_Test::ready(), 'and a hiccup later closes nothing' );
		$GLOBALS['wpdb']         = new ZSchBk_DB();
		$GLOBALS['wpdb']->make( ZSCH_PLUGIN_DIR . 'db/migrate-1.10.0.php' );
		$this->assertFalse( ZSCH_Migrate_1_11_0::record_column() );
		$this->assertFalse( ZSCH_PV_Test::ready(), 'an answer without the column closes it' );
	}

	public function test_the_upgrade_notices_a_missing_column_and_asks_again_for_an_unseen_one(): void {
		$this->assertTrue( zsch_tables_exist() );
		$app = (string) file_get_contents( ZSCH_PLUGIN_DIR . 'app.php' );
		$this->assertMatchesRegularExpression( '/if \( ! \$needs_by_ver && ! \$needs_tables \) \{.{0,700}record_column\(\);.{0,60}return;/s', $app );
		$old = new ZSchBk_DB();
		foreach ( array( '1.0.0', '1.6.0', '1.9.0', '1.10.0' ) as $v ) {
			$old->make( ZSCH_PLUGIN_DIR . 'db/migrate-' . $v . '.php' );
		}
		$GLOBALS['wpdb'] = $old;
		$this->assertFalse( zsch_tables_exist() );
	}

	/* ── making one ────────────────────────────────────────────────────────── */

	public function test_the_account_or_its_admin_makes_one_and_the_mark_is_in_the_insert(): void {
		$id  = $this->test_visit();
		$row = $this->raw( $id );
		$this->assertSame( array( (string) self::PV, 'install', (string) self::PV, '[]' ), array( $row['pv_test'], $row['visit_kind'], $row['owner_user_id'], $row['attendees'] ) );
		$inserts = array_values( array_filter( $this->db->log, static function ( $q ) { return 0 === strpos( $q, 'INSERT INTO `wp_zsch_appointments`' ); } ) );
		$this->assertCount( 1, $inserts );
		$this->assertStringContainsString( '`pv_test`', $inserts[0] );
		foreach ( $this->db->log as $q ) {
			$this->assertDoesNotMatchRegularExpression( '/^UPDATE.*pv_test/', $q );
		}
		$by_admin = ZSCH_PV_Test::create( self::BLAKE, $this->data( array( 'owner_id' => self::BLAKE, 'participant_user_ids' => array( self::PV ), 'attendees' => array( 'someone@example.com' ) ) ), self::PV );
		$this->assertTrue( $by_admin['success'] );
		$this->assertSame( self::PV, $by_admin['pv_test'] );
		$this->assertSame( array( self::PV ), ZSCH_Participants::participant_ids( $by_admin['id'] ) );
		$this->assertSame( '[]', $this->raw( $by_admin['id'] )['attendees'], 'nobody is invited by e-mail' );
	}

	/** @dataProvider refusals */
	public function test_every_rule_for_making_one_refuses( int $actor, array $over, int $pv, string $code ): void {
		$res = ZSCH_PV_Test::create( $actor, $this->data( $over ), $pv );
		$this->assertFalse( $res['success'] );
		$this->assertSame( $code, $res['code'] );
		$this->assertContains( $res['error'], array( ZSCH_PV_Test::w_crew(), ZSCH_PV_Test::w_book_only() ) );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
		$this->assertSame( 0, ZSCH_PV_Test::take_mark( $actor ), 'and no mark is left lying about' );
	}

	public function refusals(): array {
		return array(
			'not a Privacy View account' => array( self::SAM, array( 'owner_id' => self::SAM ), self::SAM, 'zsch_pv_not_account' ),
			'no account'                 => array( self::PV, array(), 0, 'zsch_pv_not_account' ),
			'another administrator'      => array( self::ALEX, array(), self::PV, 'zsch_pv_booker' ),
			'nobody signed in'           => array( 0, array(), self::PV, 'zsch_pv_booker' ),
			'for somebody else'          => array( self::PV, array( 'owner_id' => self::SAM ), self::PV, 'zsch_pv_crew' ),
			'with a helper'              => array( self::PV, array( 'participant_user_ids' => array( self::BLAKE, self::SAM ) ), self::PV, 'zsch_pv_crew' ),
			'with helpers as text'       => array( self::PV, array( 'participant_user_ids' => '8,3' ), self::PV, 'zsch_pv_crew' ),
			'a personal one'             => array( self::PV, array( 'calendar_scope' => 'personal' ), self::PV, 'zsch_pv_scope' ),
			'one that repeats'           => array( self::PV, array( 'rrule' => 'FREQ=DAILY' ), self::PV, 'zsch_pv_repeats' ),
			'one with extra dates'       => array( self::PV, array( 'rdate' => array( '2027-01-01 09:00:00' ) ), self::PV, 'zsch_pv_repeats' ),
		);
	}

	public function test_without_the_column_or_an_admin_it_stays_closed_or_narrower(): void {
		$GLOBALS['zdz_test_options']['zsch_pv_test_col'] = 0;
		$this->assertSame( 'zsch_pv_not_ready', ZSCH_PV_Test::create( self::PV, $this->data(), self::PV )['code'] );
		$GLOBALS['zdz_test_options']['zsch_pv_test_col']       = 1;
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = 0;
		$this->assertSame( array( self::PV ), ZSCH_PV_Test::two( self::PV ) );
		$this->assertSame( 'zsch_pv_booker', ZSCH_PV_Test::create( self::BLAKE, $this->data(), self::PV )['code'] );
		$this->assertSame( array(), ZSCH_PV_Test::two( 0 ) );
	}

	public function test_the_mark_is_for_one_call_and_one_actor(): void {
		$pending = new ReflectionProperty( 'ZSCH_PV_Test', 'pending' );
		$pending->setAccessible( true );
		$pending->setValue( null, array( 'pv' => self::PV, 'actor' => self::PV ) );
		$this->assertSame( 0, ZSCH_PV_Test::take_mark( self::SAM ), 'another actor gets none' );
		$this->assertSame( 0, ZSCH_PV_Test::take_mark( self::PV ), 'and it is gone' );
		$pending->setValue( null, array( 'pv' => self::PV, 'actor' => self::PV ) );
		$this->assertSame( self::PV, ZSCH_PV_Test::take_mark( self::PV ) );
		$this->assertSame( 0, ZSCH_PV_Test::take_mark( self::PV ) );
	}

	public function test_the_test_mark_ends_a_booked_test_visits_title(): void {
		$res = $this->book( self::PV, array( 'crew' => array( self::BLAKE, self::PV ) ), self::TEST );
		$this->assertTrue( $res['success'], (string) ( $res['error'] ?? '' ) );
		$row = $this->raw( $res['appointment']['id'] );
		$this->assertSame( 'Install · 56 Sample Street, Sampletown · ' . ZSCH_PV_Test::test_mark(), $row['title'] );
		$this->assertSame( array( (string) self::PV, (string) self::BLAKE ), array( $row['pv_test'], $row['owner_user_id'] ) );
		$this->assertSame( array( self::PV ), ZSCH_Participants::participant_ids( (int) $row['id'] ) );
	}

	/* ── the sheet for a test Project ──────────────────────────────────────── */

	public function test_a_test_projects_sheet_is_for_the_two_and_offers_only_them(): void {
		$this->projects[ self::TEST ]['owner']     = self::SAM;
		$this->projects[ self::TEST ]['installer'] = self::SAM;
		$this->projects[ self::TEST ]['prefill']   = array( 'start_local' => self::workday( 2 ) . ' 09:00:00' );
		$this->projects[ self::TEST ]['facts']     = array( array( 'label' => 'basis', 'value' => 'Sam said so' ) );
		$o = $this->sheet( self::PV, self::TEST );
		$this->assertTrue( $o['success'] );
		$this->assertEqualsCanonicalizing( array( self::PV, self::BLAKE ), array_column( $o['people'], 'user_id' ) );
		$this->assertSame( array( self::PV ), $o['crew_default'] );
		$this->assertSame( array( self::workday( 2 ), 0, '' ), array( $o['hint']['date'], $o['hint']['assignee_user_id'], $o['hint']['basis'] ) );
		$n = count( $GLOBALS['zdz_test_transients'] );
		foreach ( array( self::ALEX, self::JORDAN, self::SAM ) as $uid ) {
			$this->assertSame( ZSCH_PV_Test::w_crew(), $this->sheet( $uid, self::TEST )['error'] );
		}
		$this->assertCount( $n, $GLOBALS['zdz_test_transients'], 'and nothing is kept for them' );
		$this->assertSame( ZSCH_PV_Test::w_crew(), $this->book( self::PV, array( 'crew' => array( self::PV, self::SAM ) ), self::TEST )['error'] );
		$this->assertSame( ZSCH_PV_Test::w_crew(), $this->book( self::BLAKE, array( 'crew' => array( self::SAM ) ), self::TEST )['error'] );
	}

	public function test_a_project_that_stopped_being_a_test_one_is_not_booked_from_the_old_sheet(): void {
		$o = $this->sheet( self::PV, self::TEST );
		unset( $this->projects[ self::TEST ]['pv'] );
		$in = array( 'token' => $o['token'], 'date' => self::workday(), 'start' => '09:00', 'end' => '10:00', 'crew' => array( self::PV ) );
		$this->assertStringContainsString( 'expired', ZSCH_Booking::book( self::PV, $in )['error'] );
		$real = $this->sheet( self::ALEX );
		$this->projects[ self::PROJECT ]['pv'] = self::PV;
		$this->assertStringContainsString( 'expired', ZSCH_Booking::book( self::ALEX, array( 'token' => $real['token'], 'crew' => array( self::ALEX ) ) + $in )['error'], 'nor the other way round' );
		$this->assertSame( '0', $this->db->get_var( 'SELECT COUNT(*) FROM wp_zsch_appointments' ) );
	}

	/* ── what everyone else sees ───────────────────────────────────────────── */

	private function seen_by( int $uid, int $id, array $args = array() ): ?array {
		list( $from, $to ) = self::day( self::workday() );
		foreach ( ZSCH_Appointments::query( $uid, $from, $to, $args + array( 'scope' => 'all' ) ) as $r ) {
			if ( $r['id'] === $id ) {
				return $r;
			}
		}
		return null;
	}

	public function test_everyone_but_the_two_sees_busy_time_and_nothing_else(): void {
		$id = $this->test_visit();
		$this->put_on( $id, self::BLAKE );
		foreach ( array( self::PV, self::BLAKE ) as $uid ) {
			$r = $this->seen_by( $uid, $id );
			$this->assertSame( array( 'Install · 56 Sample Street, Sampletown', false, 'install' ), array( $r['title'], $r['busy_only'], $r['kind'] ) );
		}
		foreach ( array( self::ALEX, self::JORDAN, self::SAM, self::DEVICE, 0 ) as $uid ) {
			$r = $this->seen_by( $uid, $id );
			$this->assertSame( array( 'Busy', '', '', '', array(), true, false ), array( $r['title'], $r['location'], $r['body'], $r['kind'], $r['attendees'], $r['busy_only'], $r['can_edit'] ), "user $uid" );
			$this->assertSame( array( self::PV, array( self::BLAKE ) ), array( $r['owner_user_id'], $r['participant_ids'] ), 'who it keeps busy stays true' );
			$this->assertStringNotContainsString( 'Sample', (string) json_encode( $r ) );
			$this->assertStringNotContainsString( 'ladder', (string) json_encode( $r ) );
		}
		$this->assertSame( 'Busy', $this->seen_by( self::PV, $id, array( 'shown_to' => self::ALEX ) )['title'], 'read as one person, shown to another' );
	}

	public function test_an_ordinary_visit_is_answered_as_before(): void {
		$id = $this->row( array( 'title' => 'Team meeting' ) );
		foreach ( array( self::ALEX, self::SAM, self::DEVICE, self::PV ) as $uid ) {
			$r = $this->seen_by( $uid, $id );
			$this->assertSame( array( 'Team meeting', false ), array( $r['title'], $r['busy_only'] ) );
		}
	}

	public function test_only_the_two_may_see_or_change_it_whatever_their_role(): void {
		$row = $this->raw( $this->test_visit() );
		foreach ( array( self::PV => true, self::BLAKE => true, self::ALEX => false, self::JORDAN => false, self::SAM => false, self::DEVICE => false ) as $uid => $may ) {
			$this->assertSame( $may, ZSCH_Appointments::can_view( $uid, $row ), "see: $uid" );
			$this->assertSame( $may, ZSCH_Appointments::can_modify( $uid, $row ), "change: $uid" );
		}
		$in = array( 'date' => self::workday( 2 ), 'start' => '09:00', 'end' => '10:00' );
		$this->assertSame( ZSCH_PV_Test::w_crew(), ZSCH_Booking::move( self::ALEX, (int) $row['id'], $in )['error'] );
		$this->assertSame( ZSCH_PV_Test::w_crew(), ZSCH_Booking::cancel( self::ALEX, (int) $row['id'] )['error'] );
		$this->assertStringContainsString( 'not there any more', ZSCH_Booking::options( self::ALEX, 'project', self::TEST, (int) $row['id'] )['error'] );
		$this->assertSame( ZSCH_PV_Test::w_crew(), ZSCH_Booking::move( self::PV, (int) $row['id'], $in + array( 'crew' => array( self::PV, self::SAM ) ) )['error'], 'nor can anybody be brought along' );
		$this->assertTrue( ZSCH_Booking::move( self::BLAKE, (int) $row['id'], $in )['success'] );
		$this->assertSame( (string) self::PV, $this->raw( (int) $row['id'] )['pv_test'], 'the mark stays through a move' );
		$this->assertTrue( ZSCH_Booking::cancel( self::PV, (int) $row['id'] )['success'] );
	}

	public function test_the_general_editor_refuses_it_to_everyone(): void {
		$id = $this->test_visit();
		foreach ( array( self::ALEX, self::BLAKE, self::PV ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			foreach ( array( 'update_event', 'delete_event' ) as $route ) {
				$res = ZSCH_REST::$route( new WP_REST_Request( array( 'id' => $id, 'title' => 'X' ) ) )->get_data();
				$this->assertSame( array( false, 'zsch_pv_change', ZSCH_PV_Test::w_change() ), array( $res['success'], $res['code'], $res['error'] ) );
			}
		}
		$this->assertSame( 'Install · 56 Sample Street, Sampletown', $this->raw( $id )['title'] );
	}

	public function test_who_is_on_it_is_told_and_changed_by_the_two_only(): void {
		$id = $this->test_visit();
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$this->assertTrue( is_wp_error( ZSCH_REST::list_participants( new WP_REST_Request( array( 'id' => $id ) ) ) ), 'as if it were not there' );
		$this->assertSame( 'forbidden', ZSCH_Participants::add( self::ALEX, $id, array( self::ALEX ) )['error'] );
		$this->assertSame( 'test_visit', ZSCH_Participants::add( self::PV, $id, array( self::BLAKE, self::SAM ) )['error'], 'one outside: nobody is added' );
		$this->assertSame( array(), ZSCH_Participants::participant_ids( $id ) );
		$this->assertSame( array( self::BLAKE ), ZSCH_Participants::add( self::PV, $id, array( self::BLAKE ) )['added'] );
	}

	public function test_the_board_shows_it_to_the_two_and_a_busy_span_to_the_rest(): void {
		$id = $this->test_visit();
		$this->put_on( $id, self::BLAKE );
		$this->linked[ self::TEST . '|install' ] = $id;
		$d    = self::workday();
		$asked = array();
		$GLOBALS['zdz_test_filters']['zsch_board_appointment_projects'] = function ( $m, $ids, $viewer ) use ( &$asked ) {
			$asked = array_merge( $asked, $ids );
			return $this->links( $m, $ids, $viewer );
		};
		foreach ( array( self::ALEX, self::DEVICE ) as $uid ) {
			$b = ZSCH_Booking::board( $uid, $d, 1 );
			$this->assertSame( array(), $b['visits'] );
			$this->assertEqualsCanonicalizing( array( self::PV, self::BLAKE ), array_column( $b['busy'], 'user_id' ) );
			$this->assertStringNotContainsString( 'Sample', (string) json_encode( $b ) );
			$this->assertStringNotContainsString( self::TEST, (string) json_encode( $b ) );
		}
		$this->assertSame( array(), $asked, 'nobody is asked what it is linked to' );
		$b = ZSCH_Booking::board( self::BLAKE, $d, 1 );
		$this->assertSame( array( $id, true, true ), array( $b['visits'][0]['id'], $b['visits'][0]['test'], $b['visits'][0]['can_move'] ) );
	}

	public function test_the_assistant_says_busy_to_anyone_else_who_asks(): void {
		$this->test_visit();
		$ask = static function ( int $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			return ZSCH_ZANA_Bridge::availability_lookup( array( 'user_id' => self::BLAKE, 'start' => self::workday(), 'end' => self::workday() ) );
		};
		$this->put_on( 1, self::BLAKE );
		$alex = $ask( self::ALEX );
		$this->assertContains( 'Busy', array_column( $alex['busy_events'], 'title' ) );
		$this->assertStringNotContainsString( 'Sample', (string) json_encode( $alex ) );
		$this->assertStringContainsString( '56 Sample Street', (string) json_encode( $ask( self::BLAKE ) ) );
	}

	public function test_the_assistant_answers_about_the_one_who_was_asked_for(): void {
		$this->put_on( 1, self::BLAKE );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		$ask = static function ( array $p ) {   // the registry writes the asker into every payload
			return ZSCH_ZANA_Bridge::availability_lookup( $p + array( 'user_id' => self::ALEX, 'requesting_user_id' => self::ALEX, 'start' => self::workday(), 'end' => self::workday() ) );
		};
		$before                      = $GLOBALS['zdz_test_users'] ?? null;
		$GLOBALS['zdz_test_users']   = array( get_userdata( self::BLAKE ) );
		$login                       = $GLOBALS['zdz_test_users'][0]->user_login;
		require_once __DIR__ . '/support/get-user-by.php';
		$this->assertSame( self::BLAKE, $ask( array( 'query' => $login ) )['target']['user_id'], 'not the asker' );
		$GLOBALS['zdz_test_users'] = $before;
		$this->assertSame( self::ALEX, $ask( array( 'query' => 'me' ) )['target']['user_id'] );
		$this->assertNull( $ask( array() )['target'], 'nobody named: the team' );
		$this->assertSame( self::ALEX, ZSCH_ZANA_Bridge::schedule_lookup( array( 'user_id' => self::ALEX, 'requesting_user_id' => self::ALEX ) )['target']['user_id'], 'and says whose appointments it lists' );
	}

	/* ── copies in mailboxes ───────────────────────────────────────────────── */

	public function test_a_copy_goes_only_to_the_two_as_they_are_now(): void {
		$id = $this->test_visit( self::BLAKE, array( 'owner_id' => self::BLAKE, 'participant_user_ids' => array( self::PV ) ) );
		$this->assertEqualsCanonicalizing( array( self::BLAKE, self::PV ), ZSCH_Writeback::targets_for( $id ) );
		$refused = new ReflectionMethod( 'ZSCH_Appointments', 'test_push_refused' );
		$refused->setAccessible( true );
		$this->assertFalse( $refused->invoke( null, self::BLAKE, $this->raw( $id ) ) );
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = self::ALEX;   // another admin was chosen
		$this->assertSame( array( self::PV ), ZSCH_Writeback::targets_for( $id ) );
		$this->assertTrue( $refused->invoke( null, self::BLAKE, $this->raw( $id ) ) );
		$this->assertFalse( $refused->invoke( null, self::SAM, $this->raw( $this->row( array() ) ) ), 'an ordinary appointment as before' );
		$this->assertTrue( ZSCH_Appointments::can_view( self::ALEX, $this->raw( $id ) ), 'the new admin sees it' );
		$this->assertFalse( ZSCH_Appointments::can_view( self::BLAKE, $this->raw( $id ) ), 'the old one does not' );
	}

	private function pulled( int $id, int $owner, array $ev ): void {
		$this->db->insert( 'wp_zsch_graph_map', array( 'appointment_id' => $id, 'graph_user' => 'user@example.com', 'graph_event_id' => 'ev-' . $id ) );
		ZSCH_Appointments::reconcile_from_graph( $owner, 'user@example.com', array( $ev + array(
			'id' => 'ev-' . $id, 'subject' => 'Moved in the mailbox', 'lastModifiedDateTime' => '2099-01-01T00:00:00Z',
			'start' => array( 'dateTime' => '2027-03-01T15:00:00', 'timeZone' => 'UTC' ), 'end' => array( 'dateTime' => '2027-03-01T16:00:00', 'timeZone' => 'UTC' ),
		) ) );
	}

	public function test_what_happens_in_a_former_admins_mailbox_changes_nothing_here(): void {
		$id     = $this->test_visit( self::BLAKE, array( 'owner_id' => self::BLAKE ) );
		$before = $this->raw( $id );
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = self::ALEX;
		$this->pulled( $id, self::BLAKE, array() );
		$this->pulled( $id, self::BLAKE, array( 'isCancelled' => true ) );
		$this->assertSame( $before, $this->raw( $id ) );
	}

	public function test_a_team_visit_pulled_back_from_its_owners_mailbox_stays_a_team_visit(): void {
		$id = $this->row( array( 'owner_user_id' => self::SAM, 'title' => 'Install · 12 Sample Street, Springfield', 'visit_kind' => 'install' ) );
		$this->pulled( $id, self::SAM, array() );
		$row = $this->raw( $id );
		$this->assertSame( array( 'shared', '2027-03-01 15:00:00', 'install' ), array( $row['calendar_scope'], $row['start_utc'], $row['visit_kind'] ), 'the new time, on everyone\'s calendar still' );
		$this->assertTrue( ZSCH_Appointments::can_modify( self::JORDAN, $row ) );
	}
}
