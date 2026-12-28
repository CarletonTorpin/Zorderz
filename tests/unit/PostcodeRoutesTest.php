<?php
/**
 * Doorhangers and the Route Planner with the postal codes of any country (ZDZ_Postcode).
 *
 *   - in the United States every reader answers as it always has;
 *   - elsewhere a code is kept in one form however the map, a person or a sentence writes it, so a house, its street's gate
 *     reports, and its codes agree;
 *   - a place typed or said is a code where it is one, and a price, a year or a count never is.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/CanvassingRulesTest.php'; // its WordPress stubs and both apps
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/territories/includes/class-zter-area.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/charts/includes/class-zch-territories.php';

final class PostcodeRoutesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
	}

	protected function tearDown(): void {
		ZDZ_Postcode::as_in( '' );
		unset( $GLOBALS['zdz_test_options'] );
	}

	private static function features( string $zip ): array {
		return array( array( 'attributes' => array( 'number' => 41, 'name' => 'OAK HOLLOW', 'suffix' => 'DR', 'zip' => $zip, 'community' => 'EXAMPLETON' ), 'geometry' => array( 'x' => -1.5, 'y' => 2.25 ) ) );
	}

	/* ── Doorhangers ───────────────────────────────────────────────────────────── */

	public function test_in_the_united_states_nothing_changes(): void {
		$this->assertSame( "zip = '00011'", ZDH_Geo::w_zip( '00011' ) );
		$this->assertSame( '00011', ZDH_Geo::addresses_from_features( self::features( '00011' ) )[0]['zip'] );
		$this->assertSame( '41||oak hollow dr|00011', ZDH_Plan::house_key( '41', '', 'oak hollow dr', '00011-0022' ) );
		$this->assertSame( '00011', ZDH_Plan::key_zip( '41||oak hollow dr|00011' ) );
		$this->assertSame( '', ZDH_Plan::key_zip( '41||oak hollow dr|' ) );
		$this->assertSame( array( 'oak hollow dr', '00011' ), ZDH_Gates::clean_street( array( 'street_key' => 'Oak Hollow Dr', 'zip' => '00011' ) ) );
		$this->assertNull( ZDH_Gates::clean_street( array( 'street_key' => 'Oak Hollow Dr', 'zip' => '0001' ) ) );
		$this->assertSame( array( 'kind' => 'zip', 'text' => '00011', 'zip' => '00011' ), ZRP_Plan::read_area( '00011 Exampleton' ) );
		$this->assertSame( array( 'street', 'oak hollow dr|00011' ), ZRP_Codes::vault_scope( 'oak hollow dr', '00011' ) );
		$this->assertSame( ZRP_Hang_Ask::ZIP, ZRP_Hang_Ask::zip_re() );
	}

	public function test_a_house_has_one_code_however_the_map_writes_it(): void {
		ZDZ_Postcode::as_in( 'CA' );
		$houses = array_map( static function ( $z ) { return ZDH_Geo::addresses_from_features( self::features( $z ) )[0]['zip']; }, array( 'K1A 0B1', 'k1a0b1', 'K1A-0B1' ) );
		$this->assertSame( array( 'K1A 0B1' ), array_values( array_unique( $houses ) ) );
		$this->assertSame( "(zip = 'K1A 0B1' OR zip = 'K1A0B1')", ZDH_Geo::w_zip( 'K1A 0B1' ), 'the map may hold either' );
		$this->assertSame( array( 'num' => 41, 'zip' => 'K1A 0B1' ), ZDH_Local::points_query( array( 'where' => 'number = 41 AND ' . ZDH_Geo::w_zip( 'K1A 0B1' ) ) ), 'the site\'s own copy is asked for it as it is kept' );
		$key = ZDH_Plan::house_key( '41', '', 'oak hollow dr', 'K1A 0B1' );
		$this->assertSame( $key, ZDH_Plan::house_key( '41', '', 'oak hollow dr', 'k1a0b1' ) );
		$this->assertSame( 'K1A 0B1', ZDH_Plan::key_zip( $key ) );
	}

	public function test_a_country_whose_codes_are_digits(): void {
		ZDZ_Postcode::as_in( 'DE' );
		$this->assertSame( "zip = '01011'", ZDH_Geo::w_zip( '01011' ) );
		$this->assertSame( '01011', ZDH_Geo::addresses_from_features( self::features( '01011' ) )[0]['zip'] );
	}

	/** @dataProvider typed */
	public function test_an_address_typed_the_countrys_way( string $cc, string $line, array $read ): void {
		ZDZ_Postcode::as_in( $cc );
		$this->assertSame( $read, ZDH_DB::parse_address_line( $line, array( 'Exampleton' ), array( 'ON' ) ) );
	}

	public static function typed(): array {
		return array(
			array( 'CA', '41 Oak Hollow Dr, Exampleton, ON K1A 0B1', array( '41', 'Oak Hollow Dr', '', 'K1A 0B1' ) ),
			array( 'CA', '41 Oak Hollow Dr Exampleton ON k1a0b1 Canada', array( '41', 'Oak Hollow Dr', '', 'K1A 0B1' ) ),
			array( 'GB', '41 Oak Hollow Road, Exampleton SW1A 1AA', array( '41', 'Oak Hollow Road', '', 'SW1A 1AA' ) ),
			array( 'AU', '41 Oak Hollow Road, Exampleton 2000 Australia', array( '41', 'Oak Hollow Road', '', '2000' ) ),
			array( 'US', '41 Oak Hollow Dr, Exampleton 00011-0022', array( '41', 'Oak Hollow Dr', '', '00011' ) ),
		);
	}

	/* ── gate reports and codes ────────────────────────────────────────────────── */

	public function test_a_streets_reports_and_codes_agree_on_its_code(): void {
		ZDZ_Postcode::as_in( 'GB' );
		foreach ( array( 'SW1A 1AA', 'sw1a1aa' ) as $z ) {
			$this->assertSame( array( 'oak hollow road', 'SW1A 1AA' ), ZDH_Gates::clean_street( array( 'street_key' => 'oak hollow road', 'zip' => $z ) ) );
			$this->assertSame( array( 'oak hollow road', 'SW1A 1AA' ), ZRP_Gates::clean_street( array( 'street_key' => 'oak hollow road', 'zip' => $z ) ) );
			$this->assertSame( array( 'street', 'oak hollow road|SW1A1AA' ), ZRP_Codes::vault_scope( 'oak hollow road', $z ) );
		}
		$this->assertNull( ZDH_Gates::clean_street( array( 'street_key' => 'oak hollow road', 'zip' => 'SW1A' ) ), 'a part of a code is not a street\'s' );
		$this->assertSame( array( 'street', 'nowhere' ), ZRP_Codes::vault_scope( 'oak hollow road', 'SW1A' ) );
	}

	/* ── what a person types or says ───────────────────────────────────────────── */

	/** @dataProvider places */
	public function test_the_area_of_a_plan( string $cc, string $said, string $kind, string $zip ): void {
		ZDZ_Postcode::as_in( $cc );
		$a = ZRP_Plan::read_area( $said );
		$this->assertSame( array( $kind, $zip ), array( $a['kind'], $a['zip'] ?? '' ) );
	}

	public static function places(): array {
		return array(
			array( 'CA', 'k1a 0b1', 'zip', 'K1A 0B1' ),
			array( 'GB', 'Exampleton SW1A 1AA', 'zip', 'SW1A 1AA' ),
			array( 'DE', '01011 Örtlingen', 'zip', '01011' ),
			array( 'GB', '41 Oak Hollow Road, Exampleton SW1A 1AA', 'address', 'SW1A 1AA' ),
			array( 'GB', '41 Oak Hollow Road', 'address', '' ),
			array( 'GB', 'Exampleton', 'place', '' ),
			array( 'HK', 'Exampleton', 'place', '' ),
		);
	}

	/** @dataProvider sentences */
	public function test_a_code_in_a_sentence( string $cc, string $said, array $where ): void {
		ZDZ_Postcode::as_in( $cc );
		$this->assertSame( $where, ZRP_Hang_Ask::read( $said, '2026-06-01' )['where'], $said );
	}

	public static function sentences(): array {
		$none = array( 'kind' => '', 'text' => '' );
		return array(
			array( 'US', 'three door hanger routes in 12345 tomorrow', array( 'kind' => 'zip', 'text' => '12345' ) ),
			array( 'CA', 'Three door hanger routes in K1A 0B1 tomorrow', array( 'kind' => 'zip', 'text' => 'K1A 0B1' ) ),
			array( 'CA', 'two door hanger routes near k1a0b1', array( 'kind' => 'zip', 'text' => 'K1A 0B1' ) ),
			array( 'AU', 'two door hanger routes in 2026', array( 'kind' => 'zip', 'text' => '2026' ) ),
			array( 'AU', 'two door hanger routes postcode 3000', array( 'kind' => 'zip', 'text' => '3000' ) ),
			array( 'AU', 'two door hanger routes for 1000 door hangers', $none ),
			array( 'DE', 'two door hanger routes for 10000 door hangers', $none ),
		);
	}

	public function test_a_sentence_that_opens_with_a_code_is_for_the_planner(): void {
		foreach ( array( 'US' => '12345, three routes', 'CA' => 'k1a 0b1, three routes', 'AU' => '3000 three routes' ) as $cc => $said ) {
			ZDZ_Postcode::as_in( $cc );
			$this->assertSame( 1, preg_match( '/' . zrp_hang_ask_row_re() . '/i', $said ), $said );
		}
	}

	/* ── Charts ────────────────────────────────────────────────────────────────── */

	public function test_the_territory_map_takes_the_countrys_areas(): void {
		$who = array( 'ZCH_Territories', 'clean_who' );
		$this->assertSame( array( 'zip:00011', '', 'zone:a1', 'me' ), array_map( $who, array( 'zip:00011-0022', 'zip:K1A 0B1', 'zone:a1', 'ME' ) ) );
		$row = array( 'initials' => 'AB', 'first_name' => 'Avery', 'zips' => array( '00012', '00011-0022', 'K1A 0B1', 'Northtown', array() ) );
		$this->assertSame( array( '00011', '00012' ), ZCH_Territories::person( $row, 0 )['zips'] );
		ZDZ_Postcode::as_in( 'CA' );
		$this->assertSame( array( 'zip:K1A 0B1', 'zip:K1A', '' ), array_map( $who, array( 'zip:k1a0b1', 'zip:K1A', 'zip:<b>' ) ) );
		$this->assertSame( array( 'K1A 0B1', 'K1B' ), ZCH_Territories::person( array( 'zips' => array( 'K1A0B1', 'K1B' ) ), 0 )['zips'] );
		ZDZ_Postcode::as_in( 'HK' );
		$this->assertSame( array( 'zip:Northtown' ), array_map( $who, array( 'zip:northtown' ) ) );
		$this->assertSame( array( 'Northtown' ), ZCH_Territories::zone_row( array( 'id' => 'a', 'zips' => array( 'northtown' ) ) )['zips'] );
	}
}
