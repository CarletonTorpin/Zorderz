<?php
/**
 * Which apps stand on the home screen, the question a new site asks, and the day at the top (ZDZ_Home_Start), with what
 * Estimates, Jobs and the Schedule say on it. A site that never chose keeps every app and no day.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$root = dirname( __DIR__, 2 );
require_once $root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $root . '/zorderz/inc/class-zdz-home-start.php';
require_once $root . '/zorderz-apps/apps/estimate/includes/class-zest-home-day.php';
require_once $root . '/zorderz-apps/apps/jobs/includes/class-zjob-home-day.php';
require_once $root . '/zorderz-apps/apps/scheduler/includes/class-zsch-home-day.php';
require_once $root . '/zorderz-apps/apps/jobs/includes/class-zjob-jobs.php';
require_once $root . '/zorderz-apps/apps/jobs/includes/class-zjob-ajax.php';

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'wp_timezone' ) ) {
	function wp_timezone() { return new DateTimeZone( $GLOBALS['zdz_test_options']['timezone_string'] ?? 'UTC' ); }
}
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $t = null, $tz = null ) { return ( new DateTimeImmutable( '@' . (int) ( $t ?? time() ) ) )->setTimezone( $tz ?? wp_timezone() )->format( $f ); }
}

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $p = '' ) { return 'https://example.com/wp-admin/' . ltrim( (string) $p, '/' ); }
}

final class HomeStartTest extends TestCase {

	private const NOW = 1798394400;   // 2026-12-27 18:00 UTC, 13:00 in New York

	protected function tearDown(): void {
		foreach ( array( ZDZ_Home_Start::APPS, ZDZ_Home_Start::CHOICE, ZDZ_Home_Start::DAY, ZDZ_Home_Start::SOLO, 'timezone_string' ) as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		unset( $GLOBALS['zdz_test_filters'][ ZDZ_Home_Start::DAY ], $GLOBALS['zdz_test_filters']['zdz_home_start_apps'] );
	}

	/* ---------------------------------------------------------------- which apps */

	public function test_a_site_that_never_chose_has_every_app_and_nothing_new(): void {
		$this->assertNull( ZDZ_Home_Start::apps() );
		$this->assertTrue( ZDZ_Home_Start::has( 'anything' ) );
		$this->assertFalse( ZDZ_Home_Start::day_on() );
		$this->assertFalse( ZDZ_Home_Start::alone() );
		$this->assertSame( array( 'page' ), ZDZ_Home_Start::body_class( array( 'page' ) ) );
	}

	public function test_home_is_never_empty_and_never_holds_what_is_no_app(): void {
		update_option( ZDZ_Home_Start::APPS, array() );
		$this->assertNull( ZDZ_Home_Start::apps() );
		update_option( ZDZ_Home_Start::APPS, 'broken' );
		$this->assertNull( ZDZ_Home_Start::apps() );
		$this->assertSame( array( 'jobs', 'zdz-notes' ), ZDZ_Home_Start::clean( array( 'jobs', '<b>', 7, null, 'jobs', array( 'x' ), 'zdz-notes', 'A B' ) ) );
		$this->assertCount( ZDZ_Home_Start::MAX, ZDZ_Home_Start::clean( array_map( static function ( $i ) { return 'a' . $i; }, range( 1, 300 ) ) ) );
	}

	public function test_just_me_sets_ordinary_settings_and_a_team_gets_the_day_with_every_app(): void {
		$this->assertFalse( ZDZ_Home_Start::choose( 'nobody' ) );
		$this->assertSame( '', (string) get_option( ZDZ_Home_Start::CHOICE, '' ) );
		$this->assertTrue( ZDZ_Home_Start::choose( 'team' ) );
		$this->assertSame( array( 'team', null, true, false ), array( get_option( ZDZ_Home_Start::CHOICE ), ZDZ_Home_Start::apps(), ZDZ_Home_Start::day_on(), ZDZ_Home_Start::alone() ) );
		$this->assertTrue( ZDZ_Home_Start::choose( 'alone' ) );
		$this->assertSame( array( ZDZ_Home_Start::START, true, true ), array( ZDZ_Home_Start::apps(), ZDZ_Home_Start::day_on(), ZDZ_Home_Start::alone() ) );
	}

	public function test_a_day_that_somebody_took_off_stays_off_when_they_hire(): void {
		ZDZ_Home_Start::choose( 'alone' );
		update_option( ZDZ_Home_Start::DAY, '0' );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( array( false, false ), array( ZDZ_Home_Start::day_on(), ZDZ_Home_Start::alone() ) );
	}

	public function test_the_tabs_at_the_bottom_follow_the_same_list(): void {
		ZDZ_Home_Start::choose( 'alone' );
		$c = ZDZ_Home_Start::body_class( array() );
		$this->assertContains( 'zdz-no-ni-chat', $c );
		$this->assertContains( 'zdz-no-ni-team', $c );
		$this->assertContains( 'zdz-alone', $c );
		$this->assertNotContains( 'zdz-no-ni-jobs', $c );
		update_option( ZDZ_Home_Start::APPS, array( 'scheduler', 'sales-analytics' ) );
		$c = ZDZ_Home_Start::body_class( array() );
		$this->assertNotContains( 'zdz-no-ni-chat', $c );
		$this->assertContains( 'zdz-no-ni-jobs', $c );
		$css = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/assets/css/home.css' );
		foreach ( ZDZ_Home_Start::TABS as $tab ) {
			$this->assertStringContainsString( 'body.zdz-no-' . $tab . ' ', $css );
		}
	}

	public function test_every_starting_app_is_there_and_starts_without_a_connection(): void {
		$ids = '';
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/*/{app.php,includes/*.php,inc/*.php}', GLOB_BRACE ) as $f ) {
			$ids .= (string) file_get_contents( $f );
		}
		foreach ( ZDZ_Home_Start::START as $id ) {
			$this->assertStringContainsString( "'" . $id . "'", $ids );
			$this->assertArrayNotHasKey( $id, ZDZ_Home_Start::needs(), $id . ' works as it is' );
		}
		foreach ( array_keys( ZDZ_Home_Start::needs() ) as $id ) {
			$this->assertStringContainsString( "'" . $id . "'", $ids, 'an app that is not there needs nothing' );
		}
	}

	/* ---------------------------------------------------------------- the day */

	private function day( array $parts, int $now = self::NOW ): array {
		update_option( 'timezone_string', 'America/New_York' );
		$GLOBALS['zdz_test_filters'][ ZDZ_Home_Start::DAY ] = static function ( $day ) use ( $parts ) { return $parts + $day; };
		return ZDZ_Home_Start::day( 5, $now );
	}

	private static function visit( int $in, array $more = array() ): array {
		return $more + array( 'key' => 'v' . $in, 'at' => self::NOW + $in * 60, 'end' => self::NOW + $in * 60 + 3600, 'name' => 'Visit ' . $in );
	}

	public function test_what_comes_next_is_the_first_that_is_not_over(): void {
		$d = $this->day( array( 'visits' => array( self::visit( 300 ), self::visit( -120 ), self::visit( 60 ) ) ) );
		$this->assertSame( 'Visit 60', $d['visit']['name'] );
		$this->assertSame( 1, $d['later'], 'the other one of today' );
		$d = $this->day( array( 'visits' => array( self::visit( 60 ), self::visit( -240, array( 'started' => true ) ) ) ) );
		$this->assertSame( 'Visit -240', $d['visit']['name'], 'what was begun is what is going on, also past its time' );
		$this->assertNull( $this->day( array( 'visits' => array( self::visit( -240 ), 'nonsense', array( 'name' => 'no time' ) ) ) )['visit'] );
	}

	/**
	 * Around a clock change a day has 23 or 25 hours.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_tomorrow_is_the_next_day_also_when_the_clocks_change(): void {
		$near = static function ( string $now, string $at ): array {
			$tz = new DateTimeZone( 'America/Chicago' );
			$t  = static function ( string $s ) use ( $tz ): int { return ( new DateTimeImmutable( $s, $tz ) )->getTimestamp(); };
			update_option( 'timezone_string', 'America/Chicago' );
			$GLOBALS['zdz_test_filters'][ ZDZ_Home_Start::DAY ] = static function ( $day ) use ( $t, $at ) { return array( 'visits' => array( array( 'key' => 'a', 'at' => $t( $at ), 'end' => $t( $at ) + 3600 ) ) ) + $day; };
			$v = ZDZ_Home_Start::day( 5, $t( $now ) )['visit'];
			return array( $v['near'], $v['day'] );
		};
		$this->assertSame( array( 'tomorrow', '' ), $near( '2027-03-13 23:20', '2027-03-14 08:00' ) );
		$this->assertSame( array( '', 'Monday, March 15' ), $near( '2027-03-13 23:20', '2027-03-15 08:00' ) );
		$this->assertSame( array( 'tomorrow', '' ), $near( '2027-11-07 00:30', '2027-11-08 08:00' ) );
		$this->assertSame( array( 'today', '' ), $near( '2027-11-07 00:30', '2027-11-07 23:30' ) );
	}

	public function test_one_visit_said_twice_is_one_and_a_finished_one_is_not_next(): void {
		$a = self::visit( 60, array( 'key' => 'appt:7', 'name' => 'Riley Example', 'app' => 'jobs' ) );
		$b = self::visit( 60, array( 'key' => 'appt:7', 'name' => 'Lamps - Riley Example', 'app' => 'scheduler' ) );
		$d = $this->day( array( 'visits' => array( $a, $b ) ) );
		$this->assertSame( array( 'Riley Example', 0 ), array( $d['visit']['name'], $d['later'] ) );
		$this->assertNull( $this->day( array( 'visits' => array( $b ), 'over' => array( 'appt:7' ) ) )['visit'] );
	}

	public function test_the_steps_go_when_all_are_done_and_the_parts_stand_in_order(): void {
		$s = static function ( $k, $done, $o ) { return array( 'key' => $k, 'label' => $k, 'done' => $done, 'order' => $o ); };
		$d = $this->day( array( 'steps' => array( $s( 'b', false, 20 ), $s( 'a', true, 10 ) ), 'notes' => array( $s( 'z', 0, 9 ), $s( 'y', 0, 1 ), $s( 'x', 0, 5 ), $s( 'w', 0, 7 ) ) ) );
		$this->assertSame( array( 'a', 'b' ), array_column( $d['steps'], 'key' ) );
		$this->assertSame( array( 'y', 'x', 'w' ), array_column( $d['notes'], 'key' ), 'three at the most' );
		$this->assertSame( array(), $this->day( array( 'steps' => array( $s( 'a', true, 1 ) ) ) )['steps'] );
	}

	public function test_an_app_that_breaks_does_not_take_home_with_it(): void {
		$GLOBALS['zdz_test_filters'][ ZDZ_Home_Start::DAY ] = static function () { throw new RuntimeException( 'no table' ); };
		$this->assertSame( array( 'visit' => null, 'after' => array(), 'later' => 0, 'buttons' => array(), 'built' => array(), 'tiles' => array(), 'notes' => array(), 'steps' => array() ), ZDZ_Home_Start::day( 5, self::NOW ) );
	}

	/** A day with six visits, twelve lines, and the button of an app, as the apps hand it over. */
	private static function full_day(): void {
		$GLOBALS['zdz_test_options']['timezone_string'] = 'America/New_York';
		$GLOBALS['zdz_test_filters'][ ZDZ_Home_Start::DAY ] = static function ( array $day ) {
			foreach ( array( 1, 3, 5, 24, 48, 72 ) as $i => $h ) {
				$day['visits'][] = array( 'key' => 'v' . $i, 'at' => self::NOW + $h * 3600, 'end' => self::NOW + $h * 3600 + 1800, 'name' => 3 === $i ? '' : 'Visit ' . $i, 'what' => 'Lamp', 'app' => 'jobs', 'open' => array( 'job' => $i ) );
			}
			foreach ( range( 1, 12 ) as $i ) {
				$day['notes'][] = array( 'key' => 'n' . $i, 'text' => 'Line ' . $i, 'app' => 'jobs', 'open' => array(), 'order' => $i );
			}
			$day['buttons'] = array( array( 'label' => 'Book a visit', 'event' => 'zjob_book' ), array( 'label' => 'No event' ), 'broken', array( 'label' => 'B', 'event' => 'b' ), array( 'label' => 'C', 'event' => 'c' ) );
			return $day;
		};
	}

	public function test_one_person_sees_the_visits_after_the_next_one_in_a_line_each(): void {
		self::full_day();
		$db              = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {   // a database with nothing in it: what was built so far is asked there
			public $prefix = 'wp_';
			public function prepare( $sql ) { return $sql; }
			public function get_var() { return null; }
			public function get_results() { return array(); }
		};
		ZDZ_Home_Start::choose( 'alone' );
		$d               = ZDZ_Home_Start::day( 5, self::NOW );
		$GLOBALS['wpdb'] = $db;
		$this->assertSame( 'Visit 0', $d['visit']['name'] );
		$this->assertSame( array( 'Visit 1', 'Visit 2', 'Lamp' ), array_column( $d['after'], 'name' ), 'what is done stands for a name that nobody gave' );
		$this->assertSame( array( 'today', 'today', '' ), array_column( $d['after'], 'near' ) );
		$this->assertSame( array( '', '', 'Mon, Dec 28' ), array_column( $d['after'], 'day' ) );
		$this->assertSame( array( 'job' => 1 ), $d['after'][0]['open'] );
		$this->assertSame( 0, $d['later'], 'those of today stand there: nobody counts them too' );
		$this->assertCount( 8, $d['notes'] );
		$this->assertSame( array( 'Book a visit', 'B' ), array_column( $d['buttons'], 'label' ), 'two at most, and each one does something' );
	}

	public function test_on_a_team_the_day_is_as_short_as_it_was(): void {
		self::full_day();
		ZDZ_Home_Start::choose( 'team' );
		$d = ZDZ_Home_Start::day( 5, self::NOW );
		$this->assertSame( array( array(), 2, 3, array() ), array( $d['after'], $d['later'], count( $d['notes'] ), $d['built'] ) );
	}

	public function test_what_an_app_does_is_said_in_plain_words_to_one_person_only(): void {
		$plain = ( new ReflectionMethod( ZDZ_Home_Start::class, 'plain' ) )->invoke( null );
		$this->assertSame( ZDZ_Home_Start::START, array_slice( array_keys( $plain ), 0, count( ZDZ_Home_Start::START ) ), 'the starting apps first, in their order' );
		foreach ( $plain as $id => $says ) {
			$this->assertMatchesRegularExpression( '/^[A-Z][^.]{8,90}\.(?: [A-Z][^.]{8,70}\.)?$/', $says, $id . ': one short sentence, or two' );
			$this->assertDoesNotMatchRegularExpression( '/\b(?:supplier|inventory|CRM|team|crew|assign|token|module|dashboard)\b/i', $says, $id );
		}
		$apps = array();
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/*', GLOB_ONLYDIR ) as $dir ) {
			foreach ( array_merge( glob( $dir . '/*.php' ), glob( $dir . '/includes/*.php' ) ) as $f ) {
				preg_match_all( "/['\"]([a-z0-9-]{3,40})['\"]/", (string) file_get_contents( $f ), $m );
				$apps += array_fill_keys( $m[1], true );
			}
		}
		$this->assertSame( array(), array_values( array_diff( array_keys( $plain ), array_keys( $apps ) ) ), 'every app that is named is there' );
	}

	/* ---------------------------------------------------------------- what the apps say */

	private static function job( int $id, array $more = array() ): array {
		return $more + array( 'id' => $id, 'status' => 'open', 'assigned_user_id' => 5, 'customer_name' => 'Riley Example', 'customer_address' => '12 Sample St', 'customer_phone' => '555-0188', 'estimate_id' => 3, 'notes' => "Service visit\nSize: 10 x 20\nNote: back gate", 'scheduled_appt_id' => 0, 'scheduled_start_utc' => null, 'scheduled_end_utc' => null );
	}

	public function test_jobs_says_its_visits_and_what_needs_doing(): void {
		$at = array( 'scheduled_appt_id' => 7, 'scheduled_start_utc' => gmdate( 'Y-m-d H:i:s', self::NOW + 3600 ), 'scheduled_end_utc' => gmdate( 'Y-m-d H:i:s', self::NOW + 7200 ) );
		$d  = ZJOB_Home_Day::parts( array( self::job( 1, $at ), self::job( 2, $at + array( 'notes' => 'Lamp' ) ), self::job( 3 ), self::job( 4, array( 'status' => 'done', 'scheduled_appt_id' => 8 ) ), self::job( 5, array( 'scheduled_start_utc' => '2026-12-01 10:00:00' ) ), self::job( 6, array( 'status' => 'pending_close' ) ) ), self::NOW );
		$this->assertCount( 1, $d['visits'], 'two jobs on one visit' );
		$this->assertSame( 'Service visit · Lamp', $d['visits'][0]['what'] );
		$this->assertSame( array( 'appt:7', '12 Sample St', false ), array( $d['visits'][0]['key'], $d['visits'][0]['address'], $d['visits'][0]['started'] ) );
		$this->assertSame( array( 1, 1, array( 'appt:8' ) ), array( $d['no_time'], $d['late'], $d['over'] ) );
		$d = ZJOB_Home_Day::parts( array( self::job( 1, array( 'status' => 'done' ) + $at ), self::job( 2, $at ) ), self::NOW );
		$this->assertSame( array( 1, array() ), array( count( $d['visits'] ), $d['over'] ), 'the other job on that visit is still to be done' );
	}

	public function test_a_job_started_without_a_time_is_what_is_being_done_now(): void {
		$began = static function ( int $ago, string $in ) { return array( 'status' => 'in_progress', $in => gmdate( 'Y-m-d H:i:s', self::NOW - $ago ) ); };
		foreach ( array( 'started_at', 'updated_at' ) as $in ) {
			$d = ZJOB_Home_Day::parts( array( self::job( 1, $began( 1800, $in ) ) ), self::NOW );
			$this->assertSame( array( 1, true, 0, 0 ), array( count( $d['visits'] ), $d['visits'][0]['started'] ?? null, $d['no_time'], $d['late'] ), $in );
		}
		$this->assertSame( 1, ZJOB_Home_Day::parts( array( self::job( 1, $began( 86400, 'started_at' ) ) ), self::NOW )['late'], 'and yesterday\'s was forgotten' );
	}

	public function test_a_whole_estimate_reads_as_its_lines(): void {
		$l = ZJOB_AJAX::one_line( array(
			array( 'description' => 'Service visit', 'quantity' => 1, 'component' => 'other' ),
			array( 'description' => 'Labor, per hour', 'quantity' => 2.5, 'component' => 'visits' ),
			array( 'description' => ' ' ),
			array( 'description' => 'Lamp', 'sub_description' => 'brass', 'dimensions' => '10 x 20', 'quantity' => 3 ),
		) );
		$this->assertSame( "Service visit\n2.5 × Labor, per hour\n3 × Lamp (brass), 10 x 20", $l['said'] );
		$this->assertSame( array( 'Service visit', 'visits', 1 ), array( $l['description'], $l['component'], $l['quantity'] ) );
		$this->assertNotSame( ZJOB_Jobs::WHOLE, ZJOB_Jobs::line_sig( '*', '', '', 0 ), 'no line has this signature' );
	}

	public function test_estimates_says_what_is_owed_and_what_waits(): void {
		$this->assertSame( array( 'waiting' => 2, 'to_send' => 1 ), ZEST_Home_Day::divide( array( array( 'out' => true, 'total' => 5 ), array( 'out' => true, 'total' => 0 ), array( 'out' => false, 'total' => 9 ), array( 'out' => false, 'total' => 0 ) ) ) );
		$this->assertSame( array( 'sum' => 352.5, 'n' => 2 ), ZEST_Home_Day::owed( array( array( 'owed' => 300, 'state' => 'draft', 'own' => true ), array( 'owed' => 52.5, 'state' => 'unpaid' ), array( 'owed' => 900, 'state' => 'draft' ), array( 'owed' => 0, 'state' => 'paid', 'own' => true ) ) ), 'a draft in the billing system is not owed yet' );
	}

	public function test_the_schedule_says_the_persons_own_visits_only(): void {
		$r = static function ( int $id, array $more = array() ) { return $more + array( 'id' => $id, 'owner_user_id' => 5, 'participant_ids' => array(), 'start_utc' => '2026-12-28T18:00:00Z', 'end_utc' => '2026-12-28T19:00:00Z', 'title' => 'Look', 'location' => '12 Sample St', 'is_all_day' => false, 'status' => 'confirmed', 'busy_status' => 'busy', 'busy_only' => false ); };
		$v = ZSCH_Home_Day::visits( array( $r( 1 ), $r( 2, array( 'owner_user_id' => 6 ) ), $r( 3, array( 'owner_user_id' => 6, 'participant_ids' => array( 5 ) ) ), $r( 4, array( 'is_all_day' => true ) ), $r( 5, array( 'busy_only' => true ) ), $r( 6, array( 'status' => 'cancelled' ) ), $r( 7, array( 'busy_status' => 'free' ) ) ), 5 );
		$this->assertSame( array( 'appt:1', 'appt:3' ), array_column( $v, 'key' ) );
		$this->assertSame( strtotime( '2026-12-28 18:00:00 UTC' ), $v[0]['at'] );
	}
}
