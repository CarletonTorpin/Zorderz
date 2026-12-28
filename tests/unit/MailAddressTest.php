<?php
/**
 * The addresses this site puts into the head of an email (ZDZ_Mail_Address): 64 characters before the @ and 254 in all,
 * which WordPress's own check does not count, and a name that stays one name. That an email goes without its reply address
 * when a mail service refuses that address is tested on a real WordPress (StatementsMessagesMailTest).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class MailAddressTest extends TestCase {

	public function test_an_address_has_a_length(): void {
		$local = str_repeat( 'a', 64 );
		$this->assertTrue( ZDZ_Mail_Address::ok( $local . '@example.com' ) );
		$this->assertFalse( ZDZ_Mail_Address::ok( 'a' . $local . '@example.com' ), 'one character more than a mail service takes' );
		$this->assertNotFalse( is_email( 'a' . $local . '@example.com' ), 'WordPress does not count them' );
		$domain = str_repeat( str_repeat( 'b', 60 ) . '.', 3 ) . 'example.com';
		$this->assertTrue( ZDZ_Mail_Address::ok( str_repeat( 'a', 254 - 1 - strlen( $domain ) ) . '@' . $domain ) );
		$this->assertFalse( ZDZ_Mail_Address::ok( str_repeat( 'a', 255 - 1 - strlen( $domain ) ) . '@' . $domain ), '255 in all' );
		foreach ( array( '', 'sam', '@example.com', 'sam@', "sam@example.com\nBcc: robin@example.com", 'sam <sam@example.com>', null, array( 'sam@example.com' ) ) as $not ) {
			$this->assertFalse( ZDZ_Mail_Address::ok( $not ), var_export( $not, true ) );
		}
	}

	public function test_the_business_profile_keeps_no_address_that_is_too_long(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		$this->assertSame( '', ZDZ_Business_Profile::refusal( 'senders.messaging.email', 'team@example.com' ) );
		$this->assertNotSame( '', ZDZ_Business_Profile::refusal( 'senders.messaging.email', str_repeat( 'a', 65 ) . '@example.com' ) );
	}

	public function test_a_name_stays_one_name(): void {
		$this->assertSame( 'Example Sam Example & Co', ZDZ_Mail_Address::name( " Example, Sam;\t\"Example\" & <Co>\r\n" ) );
		$this->assertSame( "Sam O'Example (office)", ZDZ_Mail_Address::name( "Sam O'Example (office)" ) );
		$this->assertSame( str_repeat( 'é', 70 ), ZDZ_Mail_Address::name( str_repeat( 'é', 90 ) ), 'characters, not bytes' );
		$this->assertSame( '', ZDZ_Mail_Address::name( '<>' ) );
		$this->assertNotSame( '', ZDZ_Mail_Address::name( "Sam \xC3 Example" ), 'half a character does not lose the name' );
	}

	/** Every email with a reply address goes out by the one road that can do without it. */
	public function test_every_reply_address_goes_by_that_road(): void {
		$root = dirname( __DIR__, 2 );
		$seen = 0;
		foreach ( array( '/zorderz/inc', '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . $dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				if ( 'php' !== $f->getExtension() || preg_match( '#/(?:tests|vendor)/#', $f->getPathname() ) ) {
					continue;
				}
				$code = (string) file_get_contents( $f->getPathname() );
				if ( preg_match( '/[\'"]Reply-To: /', $code ) ) {
					$seen++;
					$this->assertStringContainsString( 'ZDZ_Mail_Address::send(', $code, $f->getPathname() );
				}
			}
		}
		$this->assertGreaterThanOrEqual( 4, $seen );
	}
}
