<?php
/**
 * A password as the second way in (ZDZ_Password_Signin): only a strong one, the same answer to every wrong try, a rest after
 * too many, never for the shared device or an account in Privacy View, and off as it ships.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-home-start.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-password-signin.php';

final class PasswordSigninTest extends TestCase {

	private const KNOWN = array( 'Sam Oak', 'sam@example.com', 'Oak Street Handyman', 'shop.example.com' );

	/** @dataProvider weak */
	public function test_what_is_easy_to_guess_is_refused( string $pw ): void {
		$this->assertNotSame( '', ZDZ_Password_Signin::weakness( $pw, self::KNOWN ) );
	}

	public function weak(): array {
		return array_map( static function ( $p ) { return array( $p ); }, array(
			'too short'            => 'four words a b',
			'one letter'           => 'aaaaaaaaaaaaaaaaaaaa',
			'the same again'       => 'abcabcabcabcabcabc',
			'a word again'         => 'handle handle handle',
			'counting up'          => '12345678901234567890',
			'counting down'        => '9876543210 98765',
			'the alphabet'         => 'abcdefghijklmnopq',
			'the most used one'    => 'Password12345678',
			'its signs swapped'    => 'P@ssw0rd P@ssw0rd!',
			'the keyboard'         => 'qwertyuiopasdfghjkl',
			'the season and year'  => 'Summer2026Summer',
			'a name'               => 'SamOak SamOak 2026',
			'the business'         => 'oak street handyman 1',
			'the email'            => 'sam@example.com123',
			'the product'          => 'Zorderz Zorderz 1',
			'the one from a comic' => 'correct horse battery staple',
			'far too long'         => str_repeat( 'river lamp ', 20 ),
			'down the keys'        => '1qaz2wsx3edc4rfv',
			'with signs and caps'  => '!QAZ2wsx#EDC4rfv',
			'across the keys'      => '1q2w3e4r5t6y7u8i',
			'both ways'            => 'q1w2e3r4t5y6u7i8',
			'rows of keys'         => '123qweasdzxc123',
			'the typing sentence'  => 'thequickbrownfox',
			'what it is'           => 'thisismypassword',
		) );
	}

	public function test_a_few_words_or_a_random_one_are_fine_and_no_sign_or_capital_is_asked_for(): void {
		foreach ( array( 'mydogspotlikesbacon', 'river lamp spoon cedar', 'x&9!kQ#2$%z*m@p', 'Fünf große Bäume stehen' ) as $pw ) {
			$this->assertSame( '', ZDZ_Password_Signin::weakness( $pw, self::KNOWN ), $pw );
		}
	}

	public function test_it_says_what_is_wrong(): void {
		$this->assertStringContainsString( '15', ZDZ_Password_Signin::weakness( 'short' ) );
		$this->assertStringContainsString( 'your business', ZDZ_Password_Signin::weakness( 'oakstreethandyman1', self::KNOWN ) );
		$this->assertStringContainsString( 'easy to guess', ZDZ_Password_Signin::weakness( 'Password12345678' ) );
	}

	public function test_the_one_made_for_you_passes_its_own_rule_and_is_never_the_same(): void {
		$words = ZDZ_Password_Signin::words();
		$this->assertSame( $words, array_values( array_unique( $words ) ) );
		$this->assertGreaterThanOrEqual( 256, count( $words ) );
		$seen = array();
		for ( $i = 0; $i < 300; $i++ ) {
			$pw = ZDZ_Password_Signin::suggest();
			$this->assertCount( 5, array_unique( explode( ' ', $pw ) ) );
			$this->assertSame( '', ZDZ_Password_Signin::weakness( $pw, self::KNOWN ), $pw );
			$seen[ $pw ] = true;
		}
		$this->assertCount( 300, $seen );
	}

	public function test_it_is_off_as_it_ships_and_then_for_nobody(): void {
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Password_Signin::OPTION ] );
		$this->assertFalse( ZDZ_Password_Signin::on() );
		$this->assertFalse( ZDZ_Password_Signin::may( 5 ) );
		$this->assertNull( ZDZ_Password_Signin::for_js( 5 ) );
		$this->assertSame( array( 'steps' => array() ), ZDZ_Password_Signin::step( array( 'steps' => array() ), 5 ) );
	}

	/** The door itself, read in the source: what the live tests of a site showed, kept from being lost. */
	public function test_the_door_counts_before_it_looks_and_answers_alike(): void {
		$src  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-password-signin.php' );
		$door = substr( $src, (int) strpos( $src, 'function rest_sign_in' ), 4400 );
		$this->assertLessThan( strpos( $door, 'wp_check_password' ), strpos( $door, 'self::TRIES' ), 'a resting door weighs nothing' );
		$this->assertSame( 1, substr_count( $door, 'self::wrong()' ), 'one answer to a wrong password, an unknown address, and an account that gets no route' );
		$this->assertStringContainsString( 'self::take_as_long( $form )', $door );
		$this->assertStringContainsString( 'self::weakness( $pw', $door, 'an old weak one does not open it' );
		$this->assertStringNotContainsString( 'error_log', $src );
		$this->assertStringNotContainsString( 'HTTP_X_FORWARDED', $src );
		$this->assertStringContainsString( 'ZDZ_Signin_Routes::gets_routes', $src );
		$this->assertSame( 2, substr_count( $src, 'self::typed( $r )' ), 'WordPress keeps a password without a space around it, so it is set and weighed that way' );
		$page = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/page-login.php' );
		$this->assertMatchesRegularExpression( '/id="zdz-pw"[^>]*autocapitalize="none"[^>]*autocorrect="off"/', $page, 'a phone does not correct a password that is shown' );
	}
}
