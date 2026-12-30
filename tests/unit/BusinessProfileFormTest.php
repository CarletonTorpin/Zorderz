<?php
/**
 * Zorderz → Business Profile, the form: what is kept, and what the person is told.
 *
 *   - a value that cannot be read (an address without an @, a time zone that is none) does not wipe the stored one, and
 *     the page names the box and says what it takes; one bad box does not keep the others from being saved;
 *   - a time zone typed here becomes WordPress's too, so "today" is one day in every app; two different clocks are left
 *     alone on a site that did not touch the field, and the health check says so;
 *   - a country that is not known by its name is said, with the country the locale follows instead.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $e ) { return filter_var( trim( (string) $e ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $e ) : ''; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $u ) { return (string) $u; }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return esc_html( $s ); }
}
if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile-admin.php';

final class BusinessProfileFormTest extends TestCase {

	private $saved;

	protected function setUp(): void {
		$this->saved                 = $GLOBALS['zdz_test_options'] ?? array();
		$GLOBALS['zdz_test_options'] = array();
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = $this->saved;
		$_POST                       = array();
		ZDZ_Business_Profile::flush();
	}

	/** Press Save with these boxes. @return array{0:array,1:string} the stored profile, and everything the page says */
	private function save( array $boxes, array $more = array() ): array {
		$_POST = array( 'zdz_bp' => $boxes ) + $more;
		$n     = new ReflectionProperty( 'ZDZ_Business_Profile_Admin', 'notices' );
		$n->setAccessible( true );
		$n->setValue( null, array() );
		$m = new ReflectionMethod( 'ZDZ_Business_Profile_Admin', 'save_profile' );
		$m->setAccessible( true );
		$m->invoke( null );
		$said = implode( "\n", array_map( static function ( $x ) { return $x[1] . ': ' . html_entity_decode( $x[0], ENT_QUOTES ); }, $n->getValue() ) );
		$n->setValue( null, array() );
		return array( (array) ( $GLOBALS['zdz_test_options']['zdz_business_profile'] ?? array() ), $said );
	}

	public function test_a_slip_of_the_keyboard_keeps_the_stored_value_and_is_said(): void {
		list( $p, $said ) = $this->save( array( 'contact__email' => 'office@example.com', 'web__review_page' => 'https://www.example.com/reviews', 'locale__currency' => 'NZD', 'locale__date_format' => 'j/n/Y', 'locale__locale' => 'en_NZ' ) );
		$this->assertSame( 'success: 5 fields saved.', $said );
		list( $p, $said ) = $this->save( array(
			'identity__trading_name' => 'Example Lamps', 'contact__email' => 'office.example.com', 'web__review_page' => 'our reviews', 'locale__currency' => 'dollars',
			'locale__date_format' => 'dd-mm', 'locale__locale' => 'English!', 'locale__timezone' => 'Atlantis',
		) );
		$this->assertSame( 'Example Lamps', $p['identity']['trading_name'] );
		$this->assertSame( 'office@example.com', $p['contact']['email'] );
		$this->assertSame( 'https://www.example.com/reviews', $p['web']['review_page'] );
		$this->assertSame( array( 'NZD', 'j/n/Y', 'en_NZ' ), array( $p['locale']['currency'], $p['locale']['date_format'], $p['locale']['locale'] ) );
		$this->assertArrayNotHasKey( 'timezone', $p['locale'] );
		$this->assertStringContainsString( 'success: 1 field saved.', $said );
		foreach ( array( 'Contact email: "office.example.com" is not', 'Own review page: "our reviews" is not', 'Currency code: "dollars" is not', 'Date format: "dd-mm" is not', 'Language: "English!" is not', 'Timezone: "Atlantis" is not' ) as $part ) {
			$this->assertStringContainsString( $part, $said );
		}
		$this->assertArrayNotHasKey( 'timezone_string', $GLOBALS['zdz_test_options'] );
	}

	/** The page sends all of its boxes every time. */
	public function test_only_what_is_different_is_counted(): void {
		$boxes = array( 'identity__trading_name' => 'Example Lamps', 'contact__email' => '', 'contact__phone' => '555-0100', 'locale__currency' => 'NZD', 'web__review_page' => '' );
		$this->assertSame( 'success: 3 fields saved.', $this->save( $boxes )[1] );
		$this->assertSame( 'info: Nothing was changed.', $this->save( $boxes )[1] );
		list( $p, $said ) = $this->save( array( 'contact__phone' => '555-0111' ) + $boxes );
		$this->assertSame( array( '555-0111', 'Example Lamps', 'success: 1 field saved.' ), array( $p['contact']['phone'], $p['identity']['trading_name'], $said ) );
	}

	public function test_a_number_and_its_digits_are_the_same_value(): void {
		$m = new ReflectionMethod( 'ZDZ_Business_Profile_Admin', 'differs' );
		$m->setAccessible( true );
		foreach ( array( array( '8.5', 8.5, false ), array( '', '', false ), array( '', array(), false ), array( array(), '', false ), array( array( 'a' ), array( 'a' ), false ), array( array( 'a' ), array( 'b' ), true ),
			array( array( array( 'rate' => 8.5 ) ), array( array( 'rate' => '8.5' ) ), false ), array( 'x', '', true ), array( '', 'x', true ), array( array(), array( 'a' ), true ) ) as list( $sent, $stored, $is ) ) {
			$this->assertSame( $is, $m->invoke( null, $sent, $stored ), json_encode( array( $sent, $stored ) ) );
		}
	}

	public function test_an_emptied_box_goes_back_to_inheriting(): void {
		$this->save( array( 'contact__email' => 'office@example.com', 'brand__logo__wide__dark' => '/wp-content/uploads/logo.png' ) );
		list( $p, $said ) = $this->save( array( 'contact__email' => '', 'brand__logo__wide__dark' => '' ) );
		$this->assertSame( array( '', '', 'success: 2 fields saved.' ), array( $p['contact']['email'], $p['brand']['logo']['wide']['dark'], $said ) );
	}

	public function test_a_new_time_zone_is_wordpress_s_too(): void {
		list( $p, $said ) = $this->save( array( 'locale__timezone' => 'pacific/auckland' ) );
		$this->assertSame( 'Pacific/Auckland', $p['locale']['timezone'] );
		$this->assertSame( 'Pacific/Auckland', $GLOBALS['zdz_test_options']['timezone_string'] );
		$this->assertStringContainsString( 'info: WordPress goes by Pacific/Auckland now too', $said );
		$this->save( array( 'locale__timezone' => '-03:30' ) );
		$this->assertSame( array( '', -3.5 ), array( $GLOBALS['zdz_test_options']['timezone_string'], $GLOBALS['zdz_test_options']['gmt_offset'] ) );
	}

	public function test_a_site_with_two_clocks_keeps_them_until_a_person_says_so(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'timezone' => 'Pacific/Auckland' ) );
		ZDZ_Business_Profile::flush();
		$this->assertFalse( ZDZ_Business_Profile::same_clock() );
		$this->save( array( 'contact__phone' => '555-0100', 'locale__timezone' => 'Pacific/Auckland' ) );
		$this->assertArrayNotHasKey( 'timezone_string', $GLOBALS['zdz_test_options'], 'saving the page for another reason moves no day' );
		$this->save( array( 'locale__timezone' => 'Pacific/Auckland' ), array( 'zdz_bp_site_timezone' => '1' ) );
		$this->assertSame( 'Pacific/Auckland', $GLOBALS['zdz_test_options']['timezone_string'] );
	}

	public function test_one_clock_when_the_profile_names_none_or_the_same(): void {
		$this->assertTrue( ZDZ_Business_Profile::same_clock() );
		foreach ( array( 'UTC', '+00:00' ) as $z ) {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'timezone' => $z ) );
			ZDZ_Business_Profile::flush();
			$this->assertTrue( ZDZ_Business_Profile::same_clock(), $z );
		}
		$this->assertSame( array( '', '', '+05:30', 'America/Argentina/Buenos_Aires' ), array_map( array( 'ZDZ_Business_Profile', 'known_timezone' ), array( '', 'Berlin', '+05:30', 'america/argentina/buenos aires' ) ) );
	}

	public function test_a_country_that_is_not_known_is_said(): void {
		list( $p, $said ) = $this->save( array( 'contact__address__country' => 'Atlantis' ) );
		$this->assertSame( 'Atlantis', $p['contact']['address']['country'] );
		$this->assertStringContainsString( 'does not know the country "Atlantis" by that name, so money, dates, and units follow US', $said );
		foreach ( array( 'Germany', 'Deutschland', "M\u{00E9}xico", 'Mexico', 'de', 'UK', '' ) as $c ) {
			$this->assertStringNotContainsString( 'does not know', $this->save( array( 'contact__address__country' => $c ) )[1] );
		}
	}
}
