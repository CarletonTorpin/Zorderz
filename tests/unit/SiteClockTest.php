<?php
/**
 * A site whose time zone nobody has set (ZDZ_Site_Clock): an administrator is asked on Home, the answer becomes
 * WordPress's time zone, and once there is one the question and its route are closed.
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-site-clock.php';

final class SiteClockTest extends TestCase {

	private $was;

	protected function setUp(): void {
		$this->was = $GLOBALS['zdz_test_options'] ?? array();
		$GLOBALS['zdz_test_options'] = array();
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = $this->was;
		ZDZ_Business_Profile::flush();
	}

	public function test_a_new_wordpress_has_no_zone_and_utc_chosen_is_one(): void {
		$this->assertTrue( ZDZ_Site_Clock::unset_yet() );
		$GLOBALS['zdz_test_options'] = array( 'timezone_string' => '', 'gmt_offset' => '0' ); // as WordPress stores it
		$this->assertTrue( ZDZ_Site_Clock::unset_yet() );
		foreach ( array(
			array( 'timezone_string' => 'UTC' ),
			array( 'timezone_string' => 'Europe/Lisbon' ),
			array( 'timezone_string' => '', 'gmt_offset' => '-3.5' ),
			array( 'zdz_business_profile' => array( 'locale' => array( 'timezone' => 'America/Denver' ) ) ), // the check for two clocks speaks then
		) as $o ) {
			$GLOBALS['zdz_test_options'] = $o;
			$this->assertFalse( ZDZ_Site_Clock::unset_yet(), (string) json_encode( $o ) );
		}
	}

	public function test_the_answer_is_wordpress_s_zone_and_is_taken_once(): void {
		$no = ZDZ_Site_Clock::set( 'Nowhere/Land' );
		$this->assertSame( array( 'zdz_clock_zone', array( 'status' => 400 ) ), array( $no->get_error_code(), $no->get_error_data() ) );
		$this->assertTrue( ZDZ_Site_Clock::unset_yet() );
		$this->assertSame( 'America/Argentina/Buenos_Aires', ZDZ_Site_Clock::set( 'america/argentina/buenos aires' ) );
		$this->assertSame( 'America/Argentina/Buenos_Aires', $GLOBALS['zdz_test_options']['timezone_string'] );
		$again = ZDZ_Site_Clock::set( 'Europe/Paris' );
		$this->assertSame( 'zdz_clock_set', $again->get_error_code() );
		$this->assertSame( 'America/Argentina/Buenos_Aires', $GLOBALS['zdz_test_options']['timezone_string'] );
	}

	/** What a browser calls a zone is a name this server may not have: PHP on many systems knows only today's. */
	public function test_an_older_name_of_a_zone_is_taken_by_the_one_it_has_today(): void {
		$today = timezone_identifiers_list();
		foreach ( ZDZ_Business_Profile::OLD_ZONES as $old => $now ) {
			$this->assertContains( ZDZ_Business_Profile::known_timezone( $old ), array( $now, $old ), $old );
			if ( in_array( $now, $today, true ) ) {
				$this->assertSame( array( $now, $now ), array( ZDZ_Business_Profile::known_timezone( $old ), ZDZ_Business_Profile::known_timezone( str_replace( '_', ' ', strtolower( $old ) ) ) ) );
			}
			$this->assertNotContains( $old, $today, 'it is not old' );
		}
		$this->assertSame( 'Asia/Kolkata', ZDZ_Site_Clock::set( 'Asia/Calcutta' ) );
		$this->assertSame( 'Asia/Kolkata', $GLOBALS['zdz_test_options']['timezone_string'] );
		$this->assertSame( array( '', '+05:30', 'Europe/Berlin' ), array( ZDZ_Business_Profile::known_timezone( 'Nowhere/Land' ), ZDZ_Business_Profile::known_timezone( '+05:30' ), ZDZ_Business_Profile::known_timezone( 'europe/berlin' ) ) );
	}

	public function test_only_who_may_change_the_setting_is_asked_and_only_then_is_the_script_loaded(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-site-clock.php' );
		$this->assertStringContainsString( "'permission_callback' => function () { return current_user_can( 'manage_options' ); }", $src );
		$this->assertStringContainsString( "! user_can( \$uid, 'manage_options' )", $src );
		$this->assertFalse( ZDZ_Site_Clock::page_needs( 0 ) );
		$fn = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/functions.php' );
		$this->assertMatchesRegularExpression( '/ZDZ_Site_Clock::page_needs\( get_current_user_id\(\) \) \) \{[^}]*site-clock\.js/', $fn );
	}

	/** What PHP hands a page script stands on window by name; the same name as one of the theme's functions replaces it, and Home does not start. */
	public function test_no_page_data_takes_the_name_of_a_function_of_the_theme(): void {
		$root = dirname( __DIR__, 2 );
		$own  = array();
		foreach ( glob( $root . '/zorderz/assets/js/*.js' ) as $f ) {
			preg_match_all( '/^(?:async )?function ([A-Za-z_$][\w$]*)/m', (string) file_get_contents( $f ), $m );
			$own += array_fill_keys( $m[1], basename( $f ) );
		}
		$this->assertArrayHasKey( 'zdzSiteClock', $own );
		$names = 0;
		foreach ( array( '/zorderz', '/zorderz-apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() || false !== strpos( $f->getPathname(), '/vendor/' ) ) {
					continue;
				}
				preg_match_all( "/wp_localize_script\(\s*[^,]+,\s*'([A-Za-z_\$][\w\$]*)'/", (string) file_get_contents( $f->getPathname() ), $m );
				foreach ( $m[1] as $name ) {
					$names++;
					$this->assertArrayNotHasKey( $name, $own, basename( $f->getPathname() ) . ' hands over ' . $name );
				}
			}
		}
		$this->assertGreaterThan( 20, $names );
	}
}
