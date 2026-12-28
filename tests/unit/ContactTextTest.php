<?php
/**
 * Phones and street addresses as countries outside North America write them (ZDZ_Contact_Text), and that the words sent
 * to a model carry none of them (ZDZ_Private, ZDZ_Ask_Context::redact()).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-maps.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-access-words.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-context.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';

final class ContactTextTest extends TestCase {

	private static function country( string $c ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'contact' => array( 'address' => array( 'country' => $c ) ) );
		ZDZ_Business_Profile::flush();
	}

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Vault_DB();
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['wpdb'] );
		ZDZ_Business_Profile::flush();
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	private static function hide( string $s ): string {
		$p = static function () { return '[p]'; };
		$a = static function () { return '[a]'; };
		return ZDZ_Contact_Text::addresses( ZDZ_Contact_Text::phones( $s, $p ), $a );
	}

	public static function phones(): array {
		return array(
			array( 'DE', 'Ruf an: 030 1234567 oder +49 (0)30 1234567.', 'Ruf an: [p] oder [p].' ),
			array( 'DE', 'Mobil 0151/23456789', 'Mobil [p]' ),
			array( 'GB', 'Ring 020 7946 0000 or (0117) 496 0000 today', 'Ring [p] or [p] today' ),
			array( 'ES', 'Llama al 612 345 678 o al 912345678', 'Llama al [p] o al [p]' ),
			array( 'KE', 'Piga 0712 345 678', 'Piga [p]' ),
			array( 'BR', 'Ligue (11) 91234-5678 ou 11 91234 5678', 'Ligue [p] ou [p]' ),
			array( 'PL', 'tel. 512 345 678', 'tel. [p]' ),
			array( 'NO', 'Ring 22 12 34 56 i dag', 'Ring [p] i dag' ),
			array( 'FR', 'Appelez le 01 23 45 67 89', 'Appelez le [p]' ),
			array( 'US', 'Call +44 20 7946 0000', 'Call [p]' ),
		);
	}

	/** @dataProvider phones */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'phones' )]
	public function test_a_phone_is_found_the_way_its_country_writes_it( string $c, string $in, string $out ): void {
		self::country( $c );
		$this->assertSame( $out, self::hide( $in ) );
	}

	public static function addresses(): array {
		return array(
			array( 'DE', 'Einbau in der Beispielstraße 12a am Montag', 'Einbau in der [a] am Montag' ),
			array( 'DE', 'Lange Straße 5', '[a]' ),
			array( 'NL', 'Voorbeeldstraat 12, 1012 AB', '[a], [a]' ),
			array( 'ES', 'Vive en Calle Ejemplo, 5', 'Vive en [a]' ),
			array( 'ES', 'c/ del Ejemplo 14 portal 2', '[a] portal 2' ),
			array( 'BR', 'Rua do Exemplo Novo, 123', '[a]' ),
			array( 'IT', 'in via Esempio 10', 'in [a]' ),
			array( 'PL', 'ul. Przykładowa 5/7', '[a]' ),
			array( 'FR', "12 bis rue de l'Exemple", '[a]' ),
			array( 'FR', '8 route de Exemple', '[a]' ),
			array( 'GB', 'at 12 Example Close, SW1A 1AA', 'at [a], [a]' ),
			array( 'AU', '3/14 Sample Parade', '[a]' ),
		);
	}

	/** @dataProvider addresses */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'addresses' )]
	public function test_an_address_is_found_the_way_its_country_writes_it( string $c, string $in, string $out ): void {
		self::country( $c );
		$this->assertSame( $out, self::hide( $in ) );
	}

	public static function others(): array {
		return array(
			array( 'DE', 'Termin am 24.12.2026 um 14:30, 1.234,56 € für 12 Stück' ),
			array( 'DE', 'Rechnung 100234, 3 Fenster 120 x 140 cm' ),
			array( 'DE', 'Farbe RAL 7016, Los 4' ),
			array( 'NO', 'Totalt 12 345 678 kr den 24.12.2026' ),
			array( 'NO', 'Uke 2026-12-24 og 20261224' ),
			array( 'PL', 'Razem 512 345 678 zł' ),
			array( 'ES', 'Total 612.345.678 €, 5 puertas' ),
			array( 'GB', 'We close at 5, park 2 vans, 3 Green doors' ),
			array( 'US', 'Lange Straße 5, 030 1234567, 12 Example Close, 612 345 678' ),
			array( '', 'Order 0123456789 of 12 pieces' ),
		);
	}

	/** @dataProvider others */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'others' )]
	public function test_a_date_a_size_and_money_stay_and_north_america_reads_as_before( string $c, string $in ): void {
		self::country( $c );
		$this->assertSame( $in, self::hide( $in ) );
	}

	public function test_nothing_of_it_reaches_the_model(): void {
		self::country( 'DE' );
		$coder = ZDZ_Private::for( 'unit-abroad', array( 'table_exists' => '__return_false', 'team' => static function () { return array(); } ) );
		$coder->forget();
		$coder->new_request();
		$in    = 'Kundin wohnt Beispielstraße 12, Tel. 030 1234567.';
		$coded = $coder->encode( $in, array( 'ledger' => array(), 'other' => array(), 'surname' => array(), 'team' => array(), 'first' => array(), 'sig' => '' ) );
		$this->assertStringNotContainsString( 'Beispielstraße', $coded );
		$this->assertStringNotContainsString( '1234567', $coded );
		$this->assertStringContainsString( 'Kundin wohnt', $coded );

		$hidden = array();
		$map    = array();
		$red    = ZDZ_Ask_Context::redact( $in, array(), array(), $hidden, $map );
		$this->assertStringNotContainsString( '1234567', $red );
		$this->assertStringContainsString( '[address]', $red );
	}
}
