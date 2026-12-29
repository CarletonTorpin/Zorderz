<?php
/**
 * An app that gives itself to everybody on the team at sign-in does so as well when an account is made or gets another
 * role: a person who is signed in at that moment keeps those apps, and User Management shows the whole list at once.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class AppsEverybodyHasTest extends TestCase {

	public function test_whoever_gives_itself_at_sign_in_gives_itself_with_a_new_role(): void {
		$seen = 0;
		foreach ( glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/*/app.php' ) as $file ) {
			$code = (string) file_get_contents( $file );
			if ( ! preg_match( '/\'wp_login\',\s*function ?\([^)]*\) \{\s*if \( \$user instanceof WP_User \) \{\s*(\w+_grant_tile_to_user)\(/', $code, $m ) ) {
				continue;
			}
			++$seen;
			$this->assertStringContainsString( "add_action( 'zdz_person_apps_set', '{$m[1]}' );", $code, $file );
		}
		$this->assertSame( 6, $seen );
	}
}
