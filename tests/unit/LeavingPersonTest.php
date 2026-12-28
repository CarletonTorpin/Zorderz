<?php
/**
 * Somebody leaves and their account is deleted.
 *
 *   - WordPress's "Delete Users" page says what is still open on them, in the apps' words, and what stays without a name.
 *   - Their hours of the period stay in what the office reads and sends to the accountant; so do those of somebody who
 *     holds Hours no more. The shared device is never in it.
 *   - Jobs, Schedule, and Messages call them "Someone who left", never by a number.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s, $breaks = false ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ( $single ? '' : array() ); }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-leaving-person.php';

final class LeavingPersonTest extends TestCase {

	private $before = array();

	protected function setUp(): void {
		foreach ( array( 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_names', 'zdz_test_users' ) as $k ) {
			$this->before[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_user_roles'] = array( 4 => array( 'zdz_sales' ), 5 => array( 'zdz_tech' ) );
		$GLOBALS['zdz_test_user_names'] = array( 4 => 'Robin <b>Sample</b>', 5 => 'Kim Example' );
	}

	protected function tearDown(): void {
		foreach ( $this->before as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
	}

	private function form( array $ids ): string {
		ob_start();
		ZDZ_Leaving_Person::form( (object) array( 'ID' => 1 ), $ids );
		return (string) ob_get_clean();
	}

	public function test_the_page_says_what_is_open_and_what_stays(): void {
		$GLOBALS['zdz_test_filters']['zdz_person_open_work'] = function ( $lines, $uid = 0 ) {
			return 4 === $uid ? array( '2 open jobs', '', array( 'no' ), '1 visit <i>to come</i>' ) : $lines;
		};
		$this->assertSame( array( '2 open jobs', '1 visit to come' ), ZDZ_Leaving_Person::open_work( 4 ) );
		$html = $this->form( array( '4', 5, 99 ) );
		$this->assertStringContainsString( 'has 2 open jobs, 1 visit to come. See to this first.', $html );
		$this->assertStringNotContainsString( '<b>Sample', $html, 'a name is text' );
		$this->assertStringNotContainsString( 'Kim Example', $html, 'nothing open: nothing said of them' );
		$this->assertStringContainsString( 'Someone who left', $html );
		$this->assertStringContainsString( 'do not delete the account', $html );
	}

	public function test_jobs_and_schedule_say_what_is_open(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( array( 'jobs', 'scheduler' ) as $app ) {
			$this->assertStringContainsString( "add_filter( 'zdz_person_open_work'", (string) file_get_contents( "$root/zorderz-apps/apps/$app/app.php" ) );
		}
		$this->assertStringContainsString( '/inc/class-zdz-leaving-person.php', (string) file_get_contents( "$root/zorderz/functions.php" ) );
	}

	public function test_no_screen_calls_them_by_a_number(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		foreach ( array( 'jobs/includes/class-zjob-ajax.php', 'jobs/includes/class-zjob-jobs.php', 'scheduler/includes/class-zsch-booking.php', 'messaging/includes/class-zim-messages.php', 'messaging/includes/class-zim-search.php' ) as $f ) {
			$code = (string) file_get_contents( $apps . $f );
			$this->assertStringContainsString( "__( 'Someone who left', 'zorderz' )", $code, $f );
			$this->assertStringNotContainsString( "display_name : ( '#'", $code, $f );
			$this->assertStringNotContainsString( "'Unknown'", $code, $f );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_the_office_still_sees_the_hours_of_somebody_who_left(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php'; // who the shared device is
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/hours/app.php';
		$GLOBALS['zdz_test_user_roles'] = array( 1 => array( 'administrator' ), 5 => array( 'zdz_tech' ), 8 => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_user_names'] = array( 1 => 'Alex Example', 5 => 'Kim Example', 8 => 'Shared' );
		$GLOBALS['zdz_test_users']      = array( get_userdata( 1 ), get_userdata( 5 ), get_userdata( 8 ) );
		$row             = function ( $uid, $day, $end = '12:00:00' ) {
			return array( 'id' => $uid * 10, 'user_id' => $uid, 'work_date' => $day, 'start_at' => "$day 08:00:00", 'end_at' => $end ? "$day $end" : null, 'minutes' => 240, 'source' => 'manual' );
		};
		$GLOBALS['wpdb'] = new class( array( $row( 4, '2026-03-10' ), $row( 5, '2026-03-11' ), $row( 5, '2026-03-12' ), $row( 8, '2026-03-11' ), $row( 9, '2026-02-01', '' ) ) ) {
			public $prefix = 'wp_';
			private $rows;
			public function __construct( $rows ) { $this->rows = $rows; }
			public function prepare( $q, ...$a ) { return $q; }
			public function get_results( $q, $o = null ) { return $this->rows; }
		};
		$this->assertSame( array( 1 ), array_column( zhr_people(), 'id' ), 'only one person holds Hours now' );
		$people = zhr_people_in( '2026-03-09', '2026-03-15' );
		$this->assertSame( array( 1, 4, 5 ), array_column( $people, 'id' ), 'and two more worked; the shared device and a clock left open before the period are not in it' );
		$by = array_column( $people, null, 'id' );
		$this->assertSame( 'Someone who left (account 4)', $by[4]['name'] );
		$this->assertTrue( $by[4]['gone'] );
		$this->assertSame( 'Kim Example', $by[5]['name'] );
		$this->assertFalse( $by[5]['gone'] );
		$code = (string) file_get_contents( ZHR_DIR . 'includes/class-zhr-rest.php' ) . file_get_contents( ZHR_DIR . 'app.php' );
		$this->assertSame( 2, preg_match_all( '/= zhr_people_in\( \$from, \$to \)|foreach \( zhr_people_in\( \$from, \$to \) as/', $code ), 'the list of everyone and the files read it' );
	}
}
