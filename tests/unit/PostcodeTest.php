<?php
/**
 * ZDZ_Postcode: a postal code read the way a country writes one.
 *
 *   - in the United States a code is its first five digits, with or without four more, and nothing else is one;
 *   - other countries' codes are one key however they are typed, and are shown the way people write them;
 *   - outside a ZIP country an area may be named by how its codes begin, and the most exact area answers;
 *   - a text that begins or ends with a code gives it, and what is left;
 *   - a country without postal codes says so, and a place's name is one key however it is typed.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-postcode.php';

final class PostcodeTest extends TestCase {

	public function test_the_united_states_reads_five_digits(): void {
		$this->assertSame( '00011', ZDZ_Postcode::read( ' 00011 ', 'US' ) );
		$this->assertSame( '00011', ZDZ_Postcode::read( '00011-0022', 'US' ) );
		foreach ( array( '0001', '000112', '00011-22', 'K1A 0B1', 'Northtown', '', '00011 Northtown' ) as $no ) {
			$this->assertSame( '', ZDZ_Postcode::read( $no, 'US' ), $no );
		}
		$this->assertSame( '00011', ZDZ_Postcode::key( '00011-0022', 'US' ) );
		$this->assertSame( '0001', ZDZ_Postcode::key( '0001', 'US' ) );
		$this->assertSame( '', ZDZ_Postcode::code( '0001', 'US' ) );
		$this->assertSame( '00011', ZDZ_Postcode::show( '00011', 'US' ) );
		$this->assertSame( '', ZDZ_Postcode::area( '000', 'US' ), 'no beginnings in a ZIP country' );
		$this->assertSame( array( '00011', '-Example' ), ZDZ_Postcode::at_start( '00011-Example', 'US' ) );
		$this->assertSame( array( '', '000112-Example' ), ZDZ_Postcode::at_start( '000112-Example', 'US' ) );
		$this->assertSame( array( '00011', '12 Example St, Northtown' ), ZDZ_Postcode::at_end( '12 Example St, Northtown 00011-0022', 'US' ) );
		$this->assertTrue( ZDZ_Postcode::used( 'US' ) );
	}

	/** @dataProvider written */
	public function test_other_countries_codes( string $cc, string $typed, string $key, string $shown ): void {
		$this->assertSame( $key, ZDZ_Postcode::read( $typed, $cc ) );
		$this->assertSame( $key, ZDZ_Postcode::code( strtolower( $typed ), $cc ) );
		$this->assertTrue( ZDZ_Postcode::is_key( $key, $cc ) );
		$this->assertSame( $shown, ZDZ_Postcode::show( $key, $cc ) );
		$this->assertSame( array( $key, 'Example' ), ZDZ_Postcode::at_start( $typed . ' Example', $cc ) );
		$this->assertSame( array( $key, 'Example Road 5, Sampletown' ), ZDZ_Postcode::at_end( 'Example Road 5, Sampletown ' . $typed, $cc ) );
	}

	public static function written(): array {
		return array(
			array( 'CA', 'K1A 0B1', 'K1A0B1', 'K1A 0B1' ),
			array( 'CA', 'K1A0B1', 'K1A0B1', 'K1A 0B1' ),
			array( 'GB', 'SW1A 1AA', 'SW1A1AA', 'SW1A 1AA' ),
			array( 'GB', 'M1 1AE', 'M11AE', 'M1 1AE' ),
			array( 'BR', '01310-100', '01310100', '01310-100' ),
			array( 'NL', '1234 AB', '1234AB', '1234 AB' ),
			array( 'DE', '10115', '10115', '10115' ),
			array( 'AU', '2000', '2000', '2000' ),
			array( 'PT', '1000-001', '1000001', '1000-001' ),
			array( 'IE', 'D02 X285', 'D02X285', 'D02 X285' ),
			array( 'SE', '111 22', '11122', '111 22' ),
		);
	}

	public function test_what_is_no_code_there(): void {
		foreach ( array( array( 'CA', '12345' ), array( 'DE', '1011' ), array( 'DE', 'K1A 0B1' ), array( 'BR', '01310' ), array( 'GB', 'LONDON' ), array( 'AU', '20000' ) ) as $no ) {
			$this->assertSame( '', ZDZ_Postcode::read( $no[1], $no[0] ), implode( ' ', $no ) );
			$this->assertFalse( ZDZ_Postcode::is_key( ZDZ_Postcode::key( $no[1], $no[0] ), $no[0] ) );
		}
		$this->assertSame( '', ZDZ_Postcode::read( 'Sampletown', 'IR' ), 'a country that is not listed still needs digits' );
		$this->assertSame( '1234567890', ZDZ_Postcode::read( '12345-67890', 'IR' ) );
	}

	public function test_an_area_by_how_its_codes_begin(): void {
		$this->assertSame( 'SW1', ZDZ_Postcode::area( 'sw1', 'GB' ) );
		$this->assertSame( 'K1A', ZDZ_Postcode::area( 'K1A', 'CA' ) );
		$this->assertSame( '10', ZDZ_Postcode::area( '10', 'DE' ) );
		$this->assertSame( '01310', ZDZ_Postcode::area( '01310', 'BR' ) );
		foreach ( array( array( 'DE', '1' ), array( 'DE', 'Mitte' ), array( 'GB', 'LONDON' ), array( 'CA', '10' ), array( 'DE', '101155' ) ) as $no ) {
			$this->assertSame( '', ZDZ_Postcode::area( $no[1], $no[0] ), implode( ' ', $no ) );
		}
		$this->assertTrue( ZDZ_Postcode::covers( 'SW1', 'SW1A1AA', 'GB' ) );
		$this->assertFalse( ZDZ_Postcode::covers( 'SW1', 'SE11AA', 'GB' ) );
		$this->assertFalse( ZDZ_Postcode::covers( '000', '00011', 'US' ) );
		$this->assertSame( array( 'K1A0B1', 'K1A0B', 'K1A0', 'K1A', 'K1' ), ZDZ_Postcode::under( 'K1A0B1', 'CA' ) );
		$this->assertSame( array( '00011' ), ZDZ_Postcode::under( '00011', 'US' ) );
		$map = array( 'SW' => 'a', 'SW1' => 'b' );
		$this->assertSame( 'b', ZDZ_Postcode::in_map( 'SW1A1AA', $map, 'GB' ), 'the most exact area answers' );
		$this->assertSame( 'a', ZDZ_Postcode::in_map( 'SW71AA', $map, 'GB' ) );
		$this->assertSame( '', ZDZ_Postcode::in_map( 'SW71AA', $map, 'US' ) );
	}

	public function test_a_country_without_codes_and_a_places_name(): void {
		$this->assertFalse( ZDZ_Postcode::used( 'KE' ) );
		$this->assertTrue( ZDZ_Postcode::used( 'DE' ) );
		$this->assertSame( 'north town', ZDZ_Postcode::place_key( '  North   Town, ' ) );
		$this->assertSame( ZDZ_Postcode::place_key( 'Sample-Town' ), ZDZ_Postcode::place_key( 'sample town' ) );
		$this->assertSame( '', ZDZ_Postcode::place_key( '123' ) );
	}

	public function test_a_page_gets_the_same_rules(): void {
		$us = ZDZ_Postcode::for_js( 'US' );
		$this->assertSame( array( true, '^\d{5}$', 5, 5 ), array( $us['digits'], $us['re'], $us['max'], $us['take'] ) );
		$this->assertTrue( ZDZ_Postcode::for_js( 'DE' )['digits'] );
		$ca = ZDZ_Postcode::for_js( 'CA' );
		$this->assertFalse( $ca['digits'] );
		$this->assertSame( 1, preg_match( '/' . $ca['re'] . '/i', 'K1A0B1' ) );
		$this->assertSame( 0, preg_match( '/' . $ca['re'] . '/i', '12345' ) );
	}

	public function test_one_form_to_keep_and_a_sentence_in_the_countrys_word(): void {
		$this->assertSame( array( '00011', '0001', '' ), array( ZDZ_Postcode::kept( '00011-0022' ), ZDZ_Postcode::kept( '0001' ), ZDZ_Postcode::kept( null ) ) );
		$this->assertSame( 'Which town or ZIP?', ZDZ_Postcode::say( 'Which town or ZIP?' ) );
		ZDZ_Postcode::as_in( 'ca' );
		try {
			$this->assertSame( array( 'CA', 'K1A 0B1', '' ), array( ZDZ_Postcode::country(), ZDZ_Postcode::kept( 'k1a0b1' ), ZDZ_Postcode::kept( 'K1A' ) ) );
			$this->assertSame( 'Which town or postal code? 2 postal codes', ZDZ_Postcode::say( 'Which town or ZIP? 2 ZIP codes' ) );
		} finally {
			ZDZ_Postcode::as_in( '' );
		}
		$this->assertSame( 'US', ZDZ_Postcode::country(), 'only while it is asked for' );
	}
}
