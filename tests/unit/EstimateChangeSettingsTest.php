<?php
/**
 * Estimates: the switches for what it does about changes (ZEST_Change_Settings), on the settings screen and in an Identity
 * Pack. Everything is off, or neutral, until a business sets it; a value that cannot be read changes nothing.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-book-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-pack.php';

final class EstimateChangeSettingsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_estbook_start( array( 1 => array( 'zdz_owner', 'CC' ) ) );
	}

	protected function tearDown(): void {
		zdz_test_estbook_end();
		unset( $GLOBALS['zdz_test_settings'] );
	}

	private static function plan( array $estimates ): array {
		return ZEST_Pack::plan( array( 'rules' => array( 'estimates' => $estimates ) ) );
	}

	/** Nothing set: nothing is posted, nothing is asked of the billing system, no size is asked. */
	public function test_everything_is_off_until_it_is_set(): void {
		ZEST_Nutshell::$test_client = new ZDZ_Test_EstBook_Crm();
		$this->assertFalse( ZEST_Change_Note::wanted( array( 'fname' => 'Test' ) ) );
		$this->assertFalse( ZEST_Outside_Watch::is_on() );
		$this->assertFalse( ZEST_Outside_Watch::notes_on() );
		$this->assertSame( array( 1.0, 240.0 ), ZEST_FB_Sizes::limits() );
		$GLOBALS['zdz_test_options'] = array( 'zest_outside_watch_notes' => 'on' ) + $GLOBALS['zdz_test_options'];
		$this->assertFalse( ZEST_Outside_Watch::notes_on(), 'the second switch does nothing without the first' );
		$GLOBALS['zdz_test_options']['zest_outside_watch'] = 'on';
		$this->assertTrue( ZEST_Outside_Watch::notes_on() );
	}

	public function test_what_the_settings_screen_may_store(): void {
		ZEST_Change_Settings::register();
		$set = $GLOBALS['zdz_test_settings'] ?? null;
		if ( ! is_array( $set ) ) {
			$this->markTestSkipped( 'another suite\'s register_setting stand-in was defined first' );
		}
		foreach ( ZEST_Change_Settings::CHOICES as $o => $values ) {
			$this->assertSame( $values[0], $set[ $o ]['default'] );
			foreach ( $values as $v ) {
				$this->assertSame( $v, $set[ $o ]['sanitize_callback']( $v ) );
			}
			foreach ( array( null, '', 'yes', '<b>', array( 'on' ), true ) as $bad ) {
				$this->assertSame( $values[0], $set[ $o ]['sanitize_callback']( $bad ), $o );
			}
		}
		$clean = $set['zest_extra_piece_limits']['sanitize_callback'];
		$this->assertSame( array( 'min_inches' => 4.0, 'max_inches' => 60.5 ), $clean( array( 'min_inches' => '4', 'max_inches' => '60.5', 'x' => '1' ) ) );
		foreach ( array( null, 'x', array(), array( 'min_inches' => '9', 'max_inches' => '3' ), array( 'min_inches' => '0', 'max_inches' => '3' ), array( 'min_inches' => '1', 'max_inches' => '1000' ), array( 'min_inches' => array( 1 ), 'max_inches' => '3' ) ) as $bad ) {
			$this->assertSame( array(), $clean( $bad ) );
		}
	}

	public function test_a_pack_sets_them(): void {
		$p = self::plan( array(
			'change_notes'    => 'test',
			'outside_changes' => array( 'watch' => true, 'documents' => 'pieces', 'notes' => 'off', 'hours' => array( 'days' => array( 6, 1 ), 'start' => '7:30', 'end' => '18:00' ), 'every' => 5 ),
			'extra_pieces'    => array( 'min_inches' => 4, 'max_inches' => 60 ),
		) );
		$this->assertSame( array(
			'zest_change_notes_mode'   => 'test',
			'zest_outside_watch'       => 'on',
			'zest_outside_watch_for'   => 'pieces',
			'zest_outside_watch_notes' => 'off',
			'zest_outside_watch_hours' => array( 'days' => array( 1, 6 ), 'start' => '07:30', 'end' => '18:00' ),
			'zest_extra_piece_limits'  => array( 'min_inches' => 4.0, 'max_inches' => 60.0 ),
		), $p['writes'] );
		$this->assertSame( array( 'estimates.outside_changes.every' ), $p['unconsumed'] );
		$this->assertSame( array(), $p['refused'] );
		$this->assertSame( array(), array_diff( array_keys( $p['writes'] ), ZEST_Pack::OPTIONS ), 'a revert puts each one back' );
	}

	public function test_a_pack_value_that_cannot_be_read_changes_nothing(): void {
		$p = self::plan( array( 'change_notes' => 'always', 'outside_changes' => array( 'watch' => 'sometimes', 'documents' => true, 'hours' => array( 'days' => array(), 'start' => '09:00', 'end' => '17:00' ) ), 'extra_pieces' => array( 'min_inches' => 60, 'max_inches' => 4 ) ) );
		$this->assertSame( array(), $p['writes'] );
		$this->assertSame( array( 'estimates.change_notes', 'estimates.outside_changes.watch', 'estimates.outside_changes.documents', 'estimates.outside_changes.hours', 'estimates.extra_pieces' ), array_column( $p['refused'], 'path' ) );
		$this->assertSame( 'one of: off, test, on', $p['refused'][0]['why'] );
	}

	public function test_the_settings_screen_shows_what_is_set(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zest_change_notes_mode' => 'on', 'zest_outside_watch_for' => 'pieces', 'zest_extra_piece_limits' => array( 'min_inches' => 4, 'max_inches' => 60.5 ),
			'zest_outside_watch_state' => array( 'last_ok' => 1767625200 ),
		) + $GLOBALS['zdz_test_options'];
		ob_start();
		ZEST_Change_Settings::rows();
		$h = (string) ob_get_clean();
		$is = static function ( string $option ) use ( $h ): string {
			return preg_match( '/<select name="' . $option . '".*?<\/select>/s', $h, $m ) && preg_match( '/<option value="([a-z]+)"\s+selected/', $m[0], $v ) ? $v[1] : '';
		};
		$this->assertSame( array( 'on', 'off', 'pieces', 'off' ), array_map( $is, array_keys( ZEST_Change_Settings::CHOICES ) ) );
		$this->assertStringContainsString( 'name="zest_extra_piece_limits[min_inches]" value="4"', $h );
		$this->assertStringContainsString( 'name="zest_extra_piece_limits[max_inches]" value="60.5"', $h );
		$this->assertStringContainsString( 'Mon, Tue, Wed, Thu, Fri, ', $h, 'the hours it runs in are said' );
		$this->assertStringContainsString( 'Last complete look: ', $h );
	}
}
