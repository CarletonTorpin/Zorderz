<?php
/**
 * Access codes in other languages than English, and the business's own words for one (ZDZ_Access_Words, read by
 * ZDZ_Sealed): the code is cut and can be kept, and the ordinary numbers of a business stay.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-access-words.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';

final class AccessWordsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Vault_DB();
		ZDZ_Sealed::reset_state();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['wpdb'] );
		ZDZ_Sealed::reset_state();
	}

	public static function codes(): array {
		$out = array();
		foreach ( array(
			'Türcode 4821', 'Tor-Code: 4821', 'Der Code für das Tor ist 4821.', 'Schlüsselbox 4821 links', 'Garagentorcode 4821', 'Passwort: 4821',
			'code du portail : 4821', 'Digicode B4821', 'boîte à clés 4821', "code d'accès 4821",
			'clave de la puerta es 4821', 'contraseña 4821', 'código do portão 4821', 'senha: 4821', 'codice del cancello 4821#',
			'poortcode 4821', 'code van de voordeur is 4821', 'portkod 4821', 'dørkode 4821', 'kod do bramy 4821',
		) as $s ) {
			$out[ $s ] = array( $s );
		}
		return $out;
	}

	/** @dataProvider codes */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'codes' )]
	public function test_a_code_in_another_language_is_cut( string $s ): void {
		$cut = ZDZ_Sealed::cut( $s );
		$this->assertStringNotContainsString( '4821', $cut );
		$this->assertStringContainsString( 'code sealed]', $cut );
	}

	public static function others(): array {
		$out = array();
		foreach ( array(
			'Farbcode 7016', 'código postal 28001', 'code postal 75001', 'Motorcode 4821', 'Tor 3500 mm', 'Portal 12, 4821 €', 'clave 1.250,00 €',
			'codice fiscale 12345678', 'kod pocztowy 00950', 'El código del producto 4821', 'Alarm um 14:30', 'puerta 4821 mm', 'Eingang 2024',
		) as $s ) {
			$out[ $s ] = array( $s );
		}
		return $out;
	}

	/** @dataProvider others */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'others' )]
	public function test_a_postcode_a_colour_a_size_and_money_stay( string $s ): void {
		$this->assertSame( $s, ZDZ_Sealed::cut( $s ) );
	}

	public function test_the_business_adds_its_own_words(): void {
		$this->assertSame( 'Schließfach 4821', ZDZ_Sealed::cut( 'Schließfach 4821' ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Access_Words::OPT ] = array( 'Schließfach', '4821', '', 'x' );
		$this->assertSame( array( 'schließfach' ), ZDZ_Access_Words::own(), 'a word starts with a letter and has two or more characters' );
		$this->assertSame( '[gate code sealed]', ZDZ_Sealed::cut( 'Schließfach 4821' ) );
	}

	public function test_a_code_with_a_letter_in_it_can_be_kept(): void {
		$this->assertSame( '12A45', ZDZ_Sealed::normalize( '12A45' ) );
		$this->assertSame( '1234A', ZDZ_Sealed::normalize( '1234a' ) );
		$this->assertNull( ZDZ_Sealed::normalize( 'AB' ) );
		$this->assertNull( ZDZ_Sealed::normalize( '1A2' ) );
	}
}
