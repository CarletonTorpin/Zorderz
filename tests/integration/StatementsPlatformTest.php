<?php
/**
 * The platform's statements (an account's lock, the asks of a Privacy View account, which accounts are at a level) and
 * those of the Schedule and of Team Roles.
 *
 * @package Zorderz\Tests
 */

final class StatementsPlatformTest extends ZDZ_Database_Case {

	const NOW = 1772618400; // 2026-03-04 10:00:00 UTC

	public function set_up() {
		parent::set_up();
		ZDZ_Privacy_Asks::$now = self::NOW;
	}

	public function tear_down() {
		ZDZ_Privacy_Asks::$now = null;
		parent::tear_down();
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $ago );
	}

	/* ── An account's lock ──────────────────────────────────────────────────────────────────────────────────── */

	/** The named lock of a server, or one row of the options table where there is none. */
	public function test_an_accounts_lock(): void {
		$p    = 'ZDZ_Passkey';
		$uid  = $this->person( 'Alex Reed' );
		$done = function () { return 'done'; };
		$in   = self::call( $p, 'locked', $uid, function () use ( $p, $uid, $done ) { return self::call( $p, 'locked', $uid + 1, $done, 'no', 0 ); }, 'no', 0 );
		$this->assertSame( 'done', $in, 'two accounts are not in each other\'s way' );
		$row  = self::call( $p, 'lock_row', $uid );
		$left = 'SELECT COUNT(*) FROM ' . $GLOBALS['wpdb']->options . ' WHERE option_name = %s';
		$this->assertSame( '0', $this->value( $left, $row ), 'nothing is left behind' );
		$this->assertTrue( self::call( $p, 'row_lock', $uid, 0 ) );
		$this->assertFalse( self::call( $p, 'row_lock', $uid, 0 ), 'somebody holds it' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->options, array( 'option_value' => '1000' ), array( 'option_name' => $row ) );
		$this->assertTrue( self::call( $p, 'row_lock', $uid, 1 ), 'one a dead request left is taken over' );
	}

	public function test_another_request_holds_the_lock(): void {
		$other = $this->another_request();
		$p     = 'ZDZ_Passkey';
		$uid   = $this->person( 'Alex Reed' );
		$done  = function () { return 'done'; };
		$name  = self::call( $p, 'lock_name', $uid );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		$this->assertSame( 'no', self::call( $p, 'locked', $uid, $done, 'no', 0 ) );
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$this->assertSame( 'done', self::call( $p, 'locked', $uid, $done, 'no', 0 ) );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT IS_FREE_LOCK(%s)', $name ) ), 'let go afterwards' );
		$other->close();
	}

	/* ── The asks of a Privacy View account ─────────────────────────────────────────────────────────────────── */

	public function test_an_ask_from_its_question_to_its_end(): void {
		$a       = 'ZDZ_Privacy_Asks';
		$boss    = $this->person( 'Alex Reed', 'administrator' );
		$second  = $this->person( 'Jordan Lee', 'administrator' );
		$account = $this->person( 'Riley Park', 'administrator' );
		update_user_meta( $account, ZDZ_Privacy_View::META, '1' );
		update_option( ZDZ_Privacy_View::DM_OPTION, $boss );
		add_filter( 'zdz_privacy_view_askable', '__return_true' );
		$photo = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$photo[] = $this->put( 'zdz_user_media', array( 'user_id' => $boss, 'media_type' => 'photo', 'privacy' => 'team', 'filename' => 'a.jpg', 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		}
		$r = $a::ask( $account, $photo[0], "To see the \"porch\" \u{1F6AA}" );
		$this->assertTrue( $r['ok'], (string) wp_json_encode( $r ) );
		$this->assertSame( 'already_asked', $a::ask( $account, $photo[0], 'Again' )['why'] );
		$this->assertFalse( $a::live_ask( $r['id'], $account, $photo[0] ) );
		$this->assertSame( 'not_decider', $a::decide( $r['id'], $second, 'allow' )['why'] );
		$this->assertSame( 'allowed', $a::decide( $r['id'], $boss, 'allow' )['status'] );
		$this->assertSame( 'decided', $a::decide( $r['id'], $boss, 'deny' )['why'], 'the second press' );
		$this->assertTrue( $a::live_ask( $r['id'], $account, $photo[0] ) );
		$this->assertFalse( $a::live_ask( $r['id'], $account, $photo[1] ) );
		$this->assertSame( 'already_allowed', $a::blocked( $account, $photo[0] ) );
		$this->assertTrue( $a::take_back( $r['id'], $second )['ok'] );
		$this->assertFalse( $a::take_back( $r['id'], $second )['ok'] );
		$this->assertFalse( $a::live_ask( $r['id'], $account, $photo[0] ) );
		$this->assertSame( 'not_again_yet', $a::blocked( $account, $photo[0] ) );

		$two = $a::ask( $account, $photo[1], 'The gate' );
		update_option( ZDZ_Privacy_View::DM_OPTION, $second );
		$this->assertSame( (string) $second, $a::get( $two['id'] )['notify_to'], 'what waits goes to the one chosen now' );
		$this->assertSame( (string) $boss, $a::get( $r['id'] )['notify_to'], 'what is over does not' );
		$a::$now = self::NOW + $a::LAPSE + 1;
		$this->assertSame( 'lapsed', $a::state_of( $a::get( $two['id'] ) ) );
		$this->assertSame( 'decided', $a::decide( $two['id'], $second, 'allow' )['why'], 'nobody answers a lapsed one' );
		$this->assertSame( '', $a::blocked( $account, $photo[1] ), 'and it can be asked again' );
		$this->assertCount( 2, $a::recent( 5 ) );
	}

	/** Keys and values are held byte for byte: a collation counts "Agg" and "agg" as one word, and an accent as none. */
	public function test_who_is_at_a_level(): void {
		global $wpdb;
		$l    = 'ZDZ_Privacy_View_Level';
		$make = function ( string $name, string $key, string $level ) {
			$uid = $this->person( $name, 'administrator' );
			update_user_meta( $uid, ZDZ_Privacy_View::META, '1' );
			$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->usermeta, array( 'user_id' => $uid, 'meta_key' => $key, 'meta_value' => $level ) );
			wp_cache_delete( $uid, 'user_meta' );
			return $uid;
		};
		$login = function ( int $uid ) { return get_userdata( $uid )->user_login; };
		$right = $make( 'Alex Reed', ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG );
		$value = $make( 'Jordan Lee', ZDZ_Privacy_View::LEVEL_META, strtoupper( ZDZ_Privacy_View::LEVEL_AGG ) );
		$key   = $make( 'Sam Hill', strtoupper( ZDZ_Privacy_View::LEVEL_META ), ZDZ_Privacy_View::LEVEL_AGG );
		$this->assertSame( array( array( ZDZ_Privacy_View::LEVEL_AGG ), array( strtoupper( ZDZ_Privacy_View::LEVEL_AGG ) ), array() ), array_map( function ( $u ) use ( $l ) { return self::call( $l, 'rows', $u, ZDZ_Privacy_View::LEVEL_META ); }, array( $right, $value, $key ) ) );
		$q = "SELECT u.ID FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} m ON m.user_id = u.ID WHERE m.meta_key = CAST(%s AS BINARY) AND m.meta_value = CAST(%s AS BINARY)";
		$this->assertSame( array( (string) $right ), $wpdb->get_col( $wpdb->prepare( $q, ZDZ_Privacy_View::LEVEL_META, ZDZ_Privacy_View::LEVEL_AGG ) ) );
		$this->assertFalse( $l::every_named( array( $login( $right ), $login( $value ) ) ), 'one that only looks like it' );
		$this->assertFalse( $l::every_named( array( $login( $key ) ) ) );
		$this->assertIsBool( $l::every_named( array( $login( $right ) ) ) );
	}

	/* ── The Schedule ───────────────────────────────────────────────────────────────────────────────────────── */

	private function appointment( array $more ): int {
		static $n = 0;
		return $this->put( 'zsch_appointments', $more + array( 'uid' => 'uid-' . ( ++$n ), 'title' => 'A visit', 'owner_user_id' => 5, 'created_by' => 5, 'start_utc' => '2026-03-04 10:00:00', 'end_utc' => '2026-03-04 11:00:00', 'status' => 'confirmed', 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
	}

	public function test_who_is_busy(): void {
		$s    = 'ZSCH_Appointments';
		$own  = $this->appointment( array() );
		$help = $this->appointment( array( 'owner_user_id' => 6 ) );
		$this->put( 'zsch_participants', array( 'appointment_id' => $help, 'user_id' => 5, 'added_at' => self::utc() ) );
		$left = $this->appointment( array( 'owner_user_id' => 6 ) );
		$this->put( 'zsch_participants', array( 'appointment_id' => $left, 'user_id' => 5, 'added_at' => self::utc(), 'removed_at' => self::utc() ) );
		$this->appointment( array( 'deleted_at' => self::utc() ) );
		$this->appointment( array( 'start_utc' => '2026-03-04 11:00:00', 'end_utc' => '2026-03-04 12:00:00' ) );
		$week = $this->appointment( array( 'start_utc' => '2026-02-04 10:30:00', 'end_utc' => '2026-02-04 11:30:00', 'rrule' => 'FREQ=WEEKLY', 'series_until_utc' => null ) );
		$this->appointment( array( 'start_utc' => '2026-01-07 10:30:00', 'end_utc' => '2026-01-07 11:30:00', 'rrule' => 'FREQ=WEEKLY', 'series_until_utc' => '2026-02-01 00:00:00' ) );
		$ids = function ( int $not = 0 ) use ( $s ) { $ids = array_values( array_unique( array_map( 'intval', array_column( $s::busy_rows_for( array( 5 ), '2026-03-04 10:00:00', '2026-03-04 11:00:00', $not ), 'id' ) ) ) ); sort( $ids ); return $ids; };
		$this->assertSame( array( $own, $help, $week ), $ids(), 'their own, one they help on, and a weekly one that still runs' );
		$this->assertSame( array( $help, $week ), $ids( $own ) );
	}

	public function test_a_visit_is_booked_once(): void {
		$b   = 'ZSCH_Booking';
		$uid = $this->person( 'Riley Park', 'administrator' );
		$id  = $this->appointment( array( 'created_by' => $uid, 'owner_user_id' => $uid, 'client_request_id' => 'request-1001', 'visit_kind' => 'measure' ) );
		$this->appointment( array( 'created_by' => $uid, 'owner_user_id' => $uid, 'client_request_id' => 'request-1002', 'visit_kind' => '' ) );
		$this->assertSame( $id, (int) ( self::call( $b, 'find_booked', $uid, 'request-1001' )['id'] ?? 0 ) );
		$this->assertNull( self::call( $b, 'find_booked', $uid, 'request-1002' ) );
		$this->assertNull( self::call( $b, 'find_booked', $uid + 1, 'request-1001' ), 'somebody else\'s request' );
	}

	/** Two presses of one visit wait for each other. */
	public function test_a_visits_lock(): void {
		$other = $this->another_request();
		$b     = 'ZSCH_Booking';
		$name = self::call( $b, 'book_lock', 'project', '01J8ZQ4T7M0000000000000001', 'measure' );
		$this->assertLessThanOrEqual( 64, strlen( $name ) );
		$this->assertSame( 1, self::call( $b, 'lock_get', $name ) );
		$this->assertSame( '0', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		$other->close();
	}

	/* ── Team Roles ─────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_marks_and_their_history(): void {
		$d = 'ZRO_DB';
		$this->assertFalse( $d::has_marks() );
		$d::set( 5, 'vehicle:big', 'can', '', '', 1 );
		$this->assertFalse( $d::has_marks(), 'a vehicle is not a mark' );
		$this->assertTrue( $d::set( 5, 'weld', 'learning', "with \"Sam\" \u{1F527}", '2026-01-02', 1 )['changed'] );
		$this->assertFalse( $d::set( 5, 'weld', 'learning', "with \"Sam\" \u{1F527}", '2026-01-02', 1 )['changed'] );
		$this->assertTrue( $d::set( 5, 'weld', 'can', '', '', 1 )['changed'] );
		$this->assertTrue( $d::has_marks() );
		$this->assertSame( array( 'can', '' ), array( $d::answer( 5, 'weld' )['level'], $d::answer( 5, 'weld' )['since'] ), 'no day is no day' );
		$d::set( 6, 'vehicle:big', 'can', '', '', 1 );
		$this->assertCount( 4, $d::history( null ) );
		$this->assertCount( 3, $d::history( null, '', 100, 0, 5 ), 'a colleague\'s vehicles are left out' );
		$rows = $d::history( array( 5 ), 'weld' );
		$this->assertSame( array( 'learning', 'can', '2026-01-02' ), array( $rows[0]['from_level'], $rows[0]['to_level'], $rows[0]['from_since'] ) );
		$this->assertCount( 1, $d::history( array( 5 ), 'weld', 100, (int) $rows[0]['id'] ) );
		$this->assertTrue( $d::clear( 5, 'weld', 1 ) );
		$this->assertFalse( $d::has_marks() );
	}

	public function test_a_claim_is_taken_once(): void {
		global $wpdb;
		$d = 'ZRO_DB';
		$this->assertTrue( $d::claim_option( 'zro_test_claim' ) );
		$this->assertFalse( $d::claim_option( 'zro_test_claim' ) );
		$this->assertFalse( $d::claim_option( 'zro_test_claim', 60 ), 'it is a moment old' );
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 3600 ) ), array( 'option_name' => 'zro_test_claim' ) );
		$this->assertTrue( $d::claim_option( 'zro_test_claim', 60 ), 'its request died' );
		$this->assertFalse( $d::claim_option( 'zro_test_claim', 60 ) );
		$d::release_option( 'zro_test_claim' );
		$this->assertTrue( $d::claim_option( 'zro_test_claim' ) );
	}

	/* ── Who read whose mailbox ─────────────────────────────────────────────────────────────────────────────── */

	public function test_the_mailbox_access_log(): void {
		$admin = $this->person( 'Alex Reed', 'administrator' );
		$sam   = $this->person( 'Sam Park' );
		$row   = array( 'actor_user_id' => $admin, 'subject_owner_user_id' => $sam, 'path' => 'admin_search', 'decision' => 'allow', 'reason' => 'open:7', 'result_count' => 1, 'ts' => self::utc( 60 ) );
		$this->put( 'zib_access_log', $row );
		$this->put( 'zib_access_log', array( 'actor_user_id' => $sam, 'path' => 'owner_search', 'reason' => '' ) + $row );
		$others = ZIB_Gatekeeper::access_log_recent( $admin, true );
		$this->assertSame( array( true, array( 'Alex Reed' ), array( 'Sam Park' ) ), array( $others['ok'], array_column( $others['rows'], 'actor' ), array_column( $others['rows'], 'subject' ) ) );
		$this->assertCount( 2, ZIB_Gatekeeper::access_log_recent( $admin )['rows'] );
	}

	public function test_how_many_were_ordered_counts_an_order_once(): void {
		$sam = $this->person( 'Sam Park' );
		update_option( ZIB_Settings::OPT_FLAG, 'yes' );
		update_option( ZIB_Settings::OPT_CONFIG, array( 'tenant_id' => 'example', 'client_id' => 'example' ) );
		ZIB_Settings::set_secret( 'example' );
		foreach ( array( array( 'e1', 'Order 1001 confirmed', 3, '1001' ), array( 'e2', 'Order 1001 shipped', 3, '1001' ), array( 'e3', 'Order 1002 confirmed', 2, '1002' ) ) as $i => $m ) {
			$id = $this->put( 'zib_messages', array( 'account_id' => 1, 'owner_user_id' => $sam, 'ms_message_id' => $m[0], 'ms_message_hash' => md5( $m[0] ), 'subject' => $m[1], 'from_addr' => 'orders@example.com', 'from_name' => 'Example Co', 'received_at' => self::utc( 3600 * ( $i + 1 ) ) ) );
			$this->put( 'zib_extracts', array( 'message_id' => $id, 'owner_user_id' => $sam, 'account_id' => 1, 'kind' => 'product', 'label' => 'desk lamp', 'qty' => $m[2], 'unit' => 'boxes', 'ref' => $m[3], 'received_at' => self::utc( 3600 * ( $i + 1 ) ) ) );
		}
		$got = ZIB_ZANA_Bridge::handle_analyze( array( 'metric' => 'sum_qty', 'kind' => 'product', 'label' => 'desk lamp', 'unit' => 'boxes', 'from' => 'example co' ), $sam );
		$this->assertSame( array( true, 3 ), array( $got['ok'], $got['count'] ), $got['render'] );
		$this->assertStringContainsString( '5 boxes', $got['render'], 'the two emails of order 1001 are one order' );
	}
}
