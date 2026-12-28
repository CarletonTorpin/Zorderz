<?php
/**
 * Quick-ID: the email and the phone on a person's card.
 *
 *   - the business's address pattern in small letters or with a capital, as its marks say; an address that is not whole is
 *     never shown, and the person's own choice comes first;
 *   - a phone dials with +1 only in the United States and Canada; elsewhere as it is written.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/quickid/app.php';

final class QuickIdCardTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']   = array();
		$GLOBALS['zdz_test_user_meta'] = array( 7 => array( 'first_name' => 'Alex', 'last_name' => "O'Morgan" ) );
		$this->country( 'US' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_meta'] );
		ZDZ_Business_Profile::flush();
	}

	private function country( string $c ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => $c ) ) );
		ZDZ_Business_Profile::flush();
	}

	/** Call a private method of the card, which is only drawn in a page's footer. */
	private static function card( string $method, ...$args ) {
		$card = ( new ReflectionClass( 'ZQID_Card' ) )->newInstanceWithoutConstructor();
		$m    = new ReflectionMethod( 'ZQID_Card', $method );
		$m->setAccessible( true );
		return $m->invoke( $card, ...$args );
	}

	private static function person(): object {
		return (object) array( 'ID' => 7, 'display_name' => 'Alex M', 'user_email' => 'account@example.com' );
	}

	public function test_the_address_pattern(): void {
		$this->assertSame( 'alex.omorgan@example.com', self::card( 'card_email', self::person(), '{first}.{last}@example.com' ) );
		$this->assertSame( 'aomorgan@example.com', self::card( 'card_email', self::person(), '{f}{last}@example.com' ) );
		$this->assertSame( 'Alex.OMorgan@example.com', self::card( 'card_email', self::person(), '{First}.{Last}@example.com' ) );
		$this->assertSame( 'AO@example.com', self::card( 'card_email', self::person(), '{F}{L}@example.com' ) );
		foreach ( array( '', 'team@example.com', '{first}.{middle}@example.com', '{first} at example' ) as $none ) {
			$this->assertSame( 'account@example.com', self::card( 'card_email', self::person(), $none ), 'no address in it: ' . $none );
		}
		$GLOBALS['zdz_test_user_meta'][7]['zqid_email'] = 'mine@example.com';
		$this->assertSame( 'mine@example.com', self::card( 'card_email', self::person(), '{first}@example.com' ), 'their own choice comes first' );
	}

	public function test_the_phone_link(): void {
		$this->assertStringContainsString( 'tel:+15555550190', self::card( 'phone_html', '(555) 555-0190' ) );
		$this->assertStringContainsString( 'tel:+442079460000', self::card( 'phone_html', '+44 20 7946 0000' ) );
		$this->assertSame( 'ext. 12', self::card( 'phone_html', 'ext. 12' ) );
		$this->country( 'GB' );
		$this->assertStringContainsString( 'tel:02079460000', self::card( 'phone_html', '020 7946 0000' ) );
	}
}
