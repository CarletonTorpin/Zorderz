<?php
/**
 * A site whose clock is neither the web server's nor the database server's. A business opens in the morning and closes in
 * the evening on its own clock, so "today", "this month", an estimate's day, and a photo's time are the site's, wherever
 * the servers are. The zone is chosen so that its day is not the UTC day at the hour the test runs, and the database
 * server's clock is a third one.
 *
 * @package Zorderz\Tests
 */

final class SiteClockTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		// eleven hours behind UTC, or fourteen ahead: one of the two is always on another day
		update_option( 'timezone_string', (int) gmdate( 'G' ) < 11 ? 'Pacific/Pago_Pago' : 'Pacific/Kiritimati' );
		$this->assertNotSame( gmdate( 'Y-m-d' ), current_time( 'Y-m-d' ) );
		if ( ! class_exists( 'WP_SQLite_DB' ) ) {
			$GLOBALS['wpdb']->query( "SET time_zone = '-03:00'" );
		}
	}

	public function tear_down() {
		if ( ! class_exists( 'WP_SQLite_DB' ) ) {
			$GLOBALS['wpdb']->query( 'SET time_zone = DEFAULT' );
		}
		parent::tear_down();
	}

	/** Is this stored time the moment it is now, on that clock? */
	private function assertNow( string $clock, $stored, string $what ): void {
		$now = strtotime( current_time( 'mysql', 'UTC' === $clock ) . ' UTC' );
		$this->assertLessThan( 120, abs( $now - (int) strtotime( $stored . ' UTC' ) ), "$what ($stored) is not now, $clock" );
	}

	public function test_an_estimate_is_of_the_sites_day(): void {
		$uid = $this->person( 'pat' );
		$id  = self::call( 'ZEST_Dashboard', 'store_row', array( 'customer_name' => 'Alex Example', 'line_items' => array() ), array( 'id' => '900', 'number' => '900' ), $uid );
		$row = $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $id ), ARRAY_A );
		$this->assertNow( 'the site\'s', $row['created_at'], 'an estimate' );
		$this->assertContains( current_time( 'Y-m-d' ), ZEST_DB::active_dates( array(), $uid ), 'a working day for the streak' );
		$in = ZEST_Follow_Clock::inputs( array( 'billing_status' => 2, 'sent_at' => null, 'billing_status_at' => null ) + $row, array() );
		$this->assertSame( current_time( 'Y-m-d' ), $in['sent'], 'follow-ups count from the site\'s day too' );
		ZDZ_Personal_Records::on_estimate_created( $uid );
		$this->assertSame( current_time( 'Y-m' ), json_decode( ZDZ_Personal_Records::get_records_for_user( $uid )['most_estimates_in_month']['context_json'], true )['month'] );
	}

	public function test_a_lead_keeps_utc(): void {
		$lead = ( new ZL_Lead_Generator() )->save_lead_to_db( 1, array_fill_keys( array( 'freshbooks_client_id', 'nutshell_contact_id', 'first_name', 'last_name', 'email', 'phone', 'city', 'organization', 'territory', 'purchase_summary', 'purchase_history', 'nutshell_interests' ), '' ), 1.0 );
		$this->assertNow( 'UTC', $this->value( 'SELECT created_at FROM ' . self::t( 'zl_leads' ) . ' WHERE id = %d', $lead ), 'a lead' );
	}

	public function test_a_customer_surveyed_today_was_surveyed_recently(): void {
		$days = ZSV_Settings::resurvey_cooldown_days();
		$put  = function ( string $email, int $ago ) {
			$this->put( 'zdz_survey_leads', array( 'batch_id' => 1, 'email' => $email, 'created_at' => wp_date( 'Y-m-d H:i:s', time() - $ago ) ) );
		};
		$put( 'inside@example.com', $days * DAY_IN_SECONDS - 600 );
		$put( 'outside@example.com', $days * DAY_IN_SECONDS + 600 );
		$surveys = ( new ReflectionClass( 'ZSV_Survey_Manager' ) )->newInstanceWithoutConstructor();
		$this->assertTrue( $surveys->recently_surveyed( array( 'email' => 'inside@example.com' ) ) );
		$this->assertFalse( $surveys->recently_surveyed( array( 'email' => 'outside@example.com' ) ) );
	}

	public function test_periods_and_numbers_go_by_the_sites_day(): void {
		$today = current_time( 'Y-m-d' );
		$this->assertSame( substr( $today, 0, 7 ) . '-01', ZDZ_User_Goals::period_start_for( 'month' ) );
		$this->assertSame( substr( $today, 0, 4 ), substr( ZDZ_User_Goals::period_start_for( 'quarter' ), 0, 4 ) );
		$week = ZDZ_User_Goals::period_start_for( 'week' );
		$this->assertTrue( $week <= $today && $today < gmdate( 'Y-m-d', strtotime( $week . ' UTC' ) + 7 * DAY_IN_SECONDS ) );
		$this->assertSame( 1, ZDZ_User_Goals::calc_goal_progress( 1, 2, 'week', $today )['days_elapsed'], 'the first day, from its first hour to its last' );
		$this->assertSame( $today, Zdz_Flow::human_code( '{YYYY}-{MM}-{DD}', array() ) );
		self::call( 'Zjob_Project', 'next_seq' );
		$this->assertNotFalse( get_option( 'zdz_project_code_seq_' . substr( $today, 0, 4 ) ) );
	}

	public function test_a_photo_taken_during_a_visit_is_found_by_its_hour(): void {
		$uid  = $this->person( 'sam', 'zdz_tech' );
		$shot = time() - HOUR_IN_SECONDS;
		$this->put( 'zdz_user_media', array( 'user_id' => $uid, 'media_type' => 'photo', 'captured_at' => wp_date( 'Y-m-d H:i:s', $shot ), 'created_at' => current_time( 'mysql' ), 'updated_at' => current_time( 'mysql' ) ) );
		$window = function ( int $from, int $to ) use ( $uid ) {
			return count( self::call( 'ZJOB_Photos', 'media_rows_in_window', array( $uid ), gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ), 0 ) );
		};
		$this->assertSame( 1, $window( $shot - 600, $shot + 600 ) );
		$this->assertSame( 0, $window( $shot + 600, $shot + 1200 ) );
		$this->assertSame( wp_date( 'Y-m-d H:i:s', $shot ), self::call( 'ZJOB_Photos', 'wall_time', gmdate( 'Y-m-d\TH:i:s.000\Z', $shot ) ), 'a phone that says it in UTC' );
		$this->assertSame( '2026-07-16 09:00:00', self::call( 'ZJOB_Photos', 'wall_time', '2026-07-16 09:00:00' ), 'a phone that says its own time' );
	}

	public function test_the_activity_log_says_the_moment_and_finds_the_day(): void {
		$uid = $this->person( 'admin-of-the-day', 'administrator' );
		wp_set_current_user( $uid );
		ZDZ_Admin_Dashboard::log_action( $uid, 'clock_test', 'a line of today' );
		$ask = function ( array $more ) {
			$q = new WP_REST_Request( 'GET', '/zorderz/v1/admin/audit-log' );
			foreach ( $more + array( 'action_type' => 'clock_test' ) as $k => $v ) {
				$q->set_param( $k, $v );
			}
			return ZDZ_Admin_Dashboard::get_instance()->rest_audit_log( $q )->get_data()['data'];
		};
		$today = current_time( 'Y-m-d' );
		$got   = $ask( array( 'date_from' => $today, 'date_to' => $today ) );
		$this->assertSame( 1, $got['total'], 'from today to today is today' );
		$this->assertLessThan( 120, abs( time() - strtotime( $got['items'][0]['timestamp'] ) ) );
		$this->assertSame( array( 'clock_test', 'a line of today', get_userdata( $uid )->display_name ), array( $got['items'][0]['action'], $got['items'][0]['detail'], $got['items'][0]['user_name'] ), 'by the names the page reads' );
		$this->assertSame( 0, $ask( array( 'date_from' => wp_date( 'Y-m-d', time() + 2 * DAY_IN_SECONDS ) ) )['total'] );
	}

	public function test_the_ais_month_is_the_businesss(): void {
		$at = static function ( string $utc ): int { return (int) strtotime( $utc . ' UTC' ); };
		update_option( 'timezone_string', 'America/Chicago' );
		$this->assertSame( array( '2026-07', '2026-07-01 05:00:00' ), array( ZDZ_LLM_Ledger::month( $at( '2026-08-01 03:00:00' ) ), ZDZ_LLM_Ledger::month_start( $at( '2026-08-01 03:00:00' ) ) ), 'the evening of 31 July is July' );
		$this->assertSame( array( '2026-08', '2026-08-01 05:00:00' ), array( ZDZ_LLM_Ledger::month( $at( '2026-08-01 05:00:00' ) ), ZDZ_LLM_Ledger::month_start( $at( '2026-08-31 22:00:00' ) ) ) );
		$this->assertSame( '2026-11-01 05:00:00', ZDZ_LLM_Ledger::month_start( $at( '2026-11-20 12:00:00' ) ), 'the clocks go back during that month, not before it' );
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$this->assertSame( '2026-07-31 12:00:00', ZDZ_LLM_Ledger::month_start( $at( '2026-08-05 00:00:00' ) ) );
	}
}
