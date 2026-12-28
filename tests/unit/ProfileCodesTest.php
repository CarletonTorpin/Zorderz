<?php
/**
 * A person's profile: the two rows for the codes their work carries (ZDZ_Admin_UI::code_fields()).
 *
 *   - "Salesperson Code" first, the second code right under it, each once and saved under the name it always had;
 *   - the second one says when it is needed at all, and that it is the one that counts where the first is empty;
 *   - what the page says is so: capital and small letters count alike, and the second code counts beside the first.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/signin-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-salesperson-code.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-ui.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-scope.php';

final class ProfileCodesTest extends TestCase {

	private const UID = 4102;

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_user_meta'][ self::UID ] );
	}

	private static function rows( string $first, string $second ): string {
		$GLOBALS['zdz_test_user_meta'][ self::UID ] = array( 'zl_salesperson_code' => $first, 'zdz_salesperson_initials' => $second );
		ob_start();
		ZDZ_Admin_UI::code_fields( self::UID );
		return (string) ob_get_clean();
	}

	public function test_the_two_codes_stand_together_and_say_what_they_are_for(): void {
		$h = self::rows( 'AB', 'QX' );
		$this->assertSame( 1, preg_match_all( '/name="zdz_profile_salesperson_code"\s+value="AB"/', $h ) );
		$this->assertSame( 1, preg_match_all( '/name="zdz_salesperson_initials"\s+value="QX"/', $h ) );
		$this->assertLessThan( strpos( $h, 'zdz_salesperson_initials' ), strpos( $h, 'zdz_profile_salesperson_code' ) );
		$this->assertStringContainsString( 'Leave it empty otherwise.', $h );
		$this->assertStringNotContainsString( 'the one that counts for this person', $h );
		$this->assertStringContainsString( 'the one that counts for this person', self::rows( '', 'QX' ) );
		$this->assertStringNotContainsString( 'the one that counts for this person', self::rows( '', '' ) );
	}

	public function test_it_is_as_the_page_says(): void {
		self::rows( 'ab', 'Qx' );
		$this->assertSame( array( 'AB', 'QX' ), ZJOB_Scope::sp_codes_for( self::UID ), 'both count, whatever the letters' );
		$ui = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-ui.php' );
		$this->assertSame( 1, substr_count( $ui, 'name="zdz_salesperson_initials"' ), 'one field, in one place' );
		$this->assertStringContainsString( "\$_POST['zdz_salesperson_initials']", $ui, 'saved as before' );
	}
}
