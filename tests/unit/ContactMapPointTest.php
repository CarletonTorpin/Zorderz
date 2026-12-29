<?php
/**
 * A contact card's street address carries the house's map point, so its map links land on the house wherever the device
 * thinks it is:
 *
 *   - ZDZ_Orchestrator::with_map_point(): from the geocoder's cache, or one lookup while the person waits where the
 *     business has set a geocoder up; at most 20 a minute across the site; a slow failure pauses them; never in Privacy
 *     View, on the shared device, beside a town alone, or kept in the card's ten-minute cache;
 *   - point_agrees(): sent only when what the geocoder matched describes the same house: number, and postal code or town
 *     and region, in the ways different countries write them;
 *   - ZDZ_Maps: the pinned links follow the business's own map service; the country said after an address is the
 *     business's, and none when it has not said one;
 *   - ZDZ_Geocoder: could anything place an address here at all, and what a provider matched.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/notify-media-stubs.php';
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}
$zdz_test_root = dirname( __DIR__, 2 );
require_once $zdz_test_root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-privacy-view.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-geocoder.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-maps.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-ask-phrases.php';
require_once $zdz_test_root . '/zorderz/inc/class-zdz-orchestrator.php';

final class ContactMapPointTest extends TestCase {

	const ADDR  = '100 Example St, Springfield, ST 12345';
	const POINT = array( 'lat' => 12.3456781, 'lng' => -98.7654321, 'provider' => 'unit', 'precision' => 'rooftop', 'matched' => '100 EXAMPLE ST, SPRINGFIELD, ST, 12345' );

	/** @var string[] The addresses the resolver was asked for. */
	private $asked = array();

	/** @var float The time, in seconds: it moves only when a test moves it. */
	private $time = 0.0;

	protected function setUp(): void {
		$this->reset();
	}

	protected function tearDown(): void {
		$this->reset();
		zdz_notify_test_reset();
		ZDZ_Orchestrator::$clock = null;
	}

	private function reset(): void {
		zdz_notify_test_reset();
		unset( $GLOBALS['zdz_test_transients'] );
		ZDZ_Geocoder::flush();
		ZDZ_Business_Profile::flush();
		$this->asked                      = array();
		$this->time                       = 1767225600.0;
		ZDZ_Orchestrator::$clock          = function () { return $this->time; };
		$GLOBALS['zdz_test_user_roles']   = array( 3 => array( 'zdz_sales' ), 7 => array( 'zdz_sales' ), 9 => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_current_user'] = 7;
	}

	private static function profile( array $address ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'contact' => array( 'address' => $address ) );
		ZDZ_Business_Profile::flush();
	}

	/** The business's own resolver: [ address (any case) => what it answers ], and how many seconds it takes. */
	private function resolver( array $points, float $takes = 0.1 ): void {
		$known = array();
		foreach ( $points as $a => $p ) {
			$known[ ZDZ_Geocoder::normalize_string( $a ) ] = $p;
		}
		$GLOBALS['zdz_test_filters']['zdz_media_forward_geocode'] = function ( $pre, $address ) use ( $known, $takes ) {
			$this->asked[] = $address;
			$this->time   += $takes;
			return $known[ $address ] ?? null;
		};
	}

	/** The map point on a card for this address, or null. */
	private static function map( string $address = self::ADDR, int $uid = 7 ): ?array {
		$res = ZDZ_Orchestrator::with_map_point( array( 'success' => true, 'contact' => array( 'name' => 'Alex Example', 'phone' => '555-0142', 'address' => $address, 'city' => 'Springfield' ) ), $uid );
		return $res['contact']['map'] ?? null;
	}

	/* ── the card ──────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_point_goes_with_the_address_and_is_looked_up_once(): void {
		$this->resolver( array( self::ADDR => self::POINT ) );
		$this->assertSame( array( 'lat' => 12.345678, 'lng' => -98.765432 ), self::map(), 'six places; no provider, date or match text' );
		$this->assertSame( array( 'lat' => 12.345678, 'lng' => -98.765432 ), self::map( ' 100 Example St,  Springfield, ST 12345' ), 'the same address, written another way' );
		$this->assertCount( 1, $this->asked, 'then from the cache' );
		$this->assertNull( self::map( '102 Example St, Springfield, ST 12345' ), 'not found: no point' );
	}

	public function test_nothing_is_looked_up_until_the_business_sets_a_geocoder_up(): void {
		$this->assertFalse( ZDZ_Geocoder::can_resolve() );
		$this->assertNull( self::map() );
		$this->assertSame( array(), array_filter( array_keys( (array) ( $GLOBALS['zdz_test_transients'] ?? array() ) ) ), 'and nothing is counted' );

		$GLOBALS['zdz_test_filters']['zdz_media_networked_geocode_enabled'] = function () { return true; };
		$this->assertFalse( ZDZ_Geocoder::can_resolve(), 'switched on, but with no provider to call' );
		$GLOBALS['zdz_test_filters']['zdz_media_geocode_endpoint'] = function () { return 'https://geo.example.com/?q={query}'; };
		$this->assertTrue( ZDZ_Geocoder::can_resolve() );
		unset( $GLOBALS['zdz_test_filters']['zdz_media_networked_geocode_enabled'] );
		$this->assertFalse( ZDZ_Geocoder::can_resolve(), 'a provider named, but not switched on' );
		$GLOBALS['zdz_test_filters']['zdz_media_forward_geocode'] = function () { return null; };
		$this->assertTrue( ZDZ_Geocoder::can_resolve(), 'a resolver of its own' );
	}

	public function test_never_in_privacy_view_nor_on_the_shared_device(): void {
		$this->resolver( array( self::ADDR => self::POINT ) );
		$this->assertNotNull( self::map(), 'the point is there to give' );
		$this->asked = array();
		$who = array(
			'the person asking is in Privacy View'      => array( 7, 3, array( 7 ) ),
			'the person signed in is in Privacy View'   => array( 7, 3, array( 3 ) ),
			'the shared device'                         => array( 9, 9, array() ),
			'the shared device, whoever the call names' => array( 7, 9, array() ),
		);
		foreach ( $who as $why => list( $uid, $signed_in, $pv ) ) {
			$GLOBALS['zdz_test_current_user'] = $signed_in;
			$GLOBALS['zdz_test_user_meta']    = array();
			foreach ( $pv as $u ) {
				$GLOBALS['zdz_test_user_meta'][ $u ][ ZDZ_Privacy_View::META ] = '1';
			}
			$this->assertNull( self::map( self::ADDR, $uid ), $why );
			$this->assertNull( self::map( '104 Example St, Springfield, ST 12345', $uid ), $why );
		}
		$this->assertSame( array(), $this->asked, 'and no address of theirs is looked up' );
	}

	public function test_a_card_without_a_street_gets_none_and_no_other_point_passes(): void {
		$this->resolver( array( 'Springfield' => self::POINT, self::ADDR => self::POINT ) );
		$town = ZDZ_Orchestrator::with_map_point( array( 'success' => true, 'contact' => array( 'name' => 'Alex Example', 'city' => 'Springfield' ) ), 7 );
		$this->assertSame( array( 'name' => 'Alex Example', 'city' => 'Springfield' ), $town['contact'], 'a name and a town' );
		$foreign = array( 'lat' => 1.5, 'lng' => 2.5 );
		$r = ZDZ_Orchestrator::with_map_point( array( 'success' => true, 'contact' => array( 'name' => 'Alex Example', 'city' => 'Springfield', 'map' => $foreign ) ), 7 );
		$this->assertArrayNotHasKey( 'map', $r['contact'], 'a point the record carried is dropped' );
		$r = ZDZ_Orchestrator::with_map_point( array( 'success' => true, 'contact' => array( 'address' => self::ADDR, 'map' => $foreign ) ), 7 );
		$this->assertSame( 12.345678, $r['contact']['map']['lat'], 'or replaced by the checked one' );
		$this->assertSame( array( 'success' => false, 'error' => 'x' ), ZDZ_Orchestrator::with_map_point( array( 'success' => false, 'error' => 'x' ), 7 ), 'no card, nothing to do' );
		$this->assertSame( 1, count( $this->asked ), 'only the street address was looked up' );
	}

	public function test_a_bad_point_in_the_cache_is_not_sent(): void {
		$mem = new ReflectionProperty( 'ZDZ_Geocoder', 'mem' );
		$mem->setAccessible( true );
		foreach ( array( 'zero' => array( 0.0, 0.0 ), 'latitude' => array( 95.0, 1.0 ), 'longitude' => array( 1.0, 200.0 ), 'not a number' => array( NAN, 1.0 ), 'endless' => array( 1.0, INF ), 'half a point' => array( 1.0, null ) ) as $why => $p ) {
			$mem->setValue( null, array( ZDZ_Geocoder::normalize_string( self::ADDR ) => array( 'lat' => $p[0], 'lng' => $p[1], 'matched' => self::POINT['matched'] ) ) );
			$this->assertNull( self::map(), $why );
		}
		$mem->setValue( null, array( ZDZ_Geocoder::normalize_string( self::ADDR ) => array( 'lat' => 1.0, 'lng' => 2.0, 'matched' => '1000 EXAMPLE ST, SPRINGFIELD, ST, 12345' ) ) );
		$this->assertNull( self::map(), 'another house' );
	}

	/* ── when a new address is looked up ───────────────────────────────────────────────────────────── */

	public function test_only_an_address_with_a_house_number_is_looked_up(): void {
		$this->resolver( array() );
		foreach ( array( 'Springfield, ST 12345', 'Example St, Springfield, ST 12345', 'Musterstr. 12, 12345 Musterstadt' ) as $a ) {
			self::map( $a );
			$this->assertSame( array(), $this->asked, $a );
		}
		foreach ( array( self::ADDR, '100A Example St, Springfield', '12-14 Example Ct, Northtown, ST 12346' ) as $i => $a ) {
			self::map( $a );
			$this->assertCount( $i + 1, $this->asked, $a );
		}
		self::profile( array( 'country' => 'Germany' ) );
		self::map( 'Musterstr. 12, 12345 Musterstadt' );
		$this->assertCount( 4, $this->asked, 'where the house number is written last' );
	}

	public function test_at_most_twenty_new_addresses_a_minute_across_the_site(): void {
		$points = array();
		for ( $i = 0; $i < 25; $i++ ) {
			$a = ( 200 + $i ) . ' Example St, Springfield, ST 12345';
			$points[ $a ] = array( 'matched' => strtoupper( $a ) ) + self::POINT;
		}
		$this->resolver( $points );
		$sent = 0;
		foreach ( array_keys( $points ) as $i => $a ) {
			$uid = 100 + $i;   // twenty-five people
			$GLOBALS['zdz_test_user_roles'][ $uid ] = array( 'zdz_sales' );
			$GLOBALS['zdz_test_current_user']       = $uid;
			$sent += null === self::map( $a, $uid ) ? 0 : 1;
		}
		$this->assertSame( 20, ZDZ_Orchestrator::MAP_GEO_PER_MIN );
		$this->assertCount( 20, $this->asked );
		$this->assertSame( 20, $sent );
		$this->assertNotNull( self::map( array_keys( $points )[0], 100 ), 'one already known is still sent' );
		$this->time += 60;
		$this->assertNotNull( self::map( array_keys( $points )[24], 124 ), 'and the next minute starts again' );
	}

	public function test_a_slow_failure_gives_the_geocoder_a_rest(): void {
		$this->resolver( array() );
		$this->assertNull( self::map() );
		$this->assertFalse( get_transient( ZDZ_Orchestrator::MAP_GEO_PAUSE ), 'a quick "not found" is no reason' );
		$this->resolver( array(), 2.1 );
		$this->assertNull( self::map( '106 Example St, Springfield, ST 12345' ) );
		$this->assertNotFalse( get_transient( ZDZ_Orchestrator::MAP_GEO_PAUSE ) );
		$next = '108 Example St, Springfield, ST 12345';
		$this->resolver( array( $next => array( 'matched' => $next ) + self::POINT ) );
		$n = count( $this->asked );
		$this->assertNull( self::map( $next ), 'during the rest the words are used' );
		$this->assertCount( $n, $this->asked );
		ZDZ_Geocoder::resolve( $next );   // someone else's lookup keeps it
		$this->assertNotNull( self::map( $next ), 'a point that is known is still sent' );
	}

	/* ── is it the same house? ─────────────────────────────────────────────────────────────────────── */

	public function test_the_match_must_describe_the_address_on_the_card(): void {
		$cases = array(
			array( self::ADDR, '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'the same house and postal code' ),
			array( self::ADDR, '100, Example Street, Springfield, Sample County, State, 12345, United States', true, 'written another way' ),
			array( '100 Example St, Springfield, ST 12345-6789', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'four more digits on the card' ),
			array( '100 Example St, Springfield, ST 12345, United States', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'the country after the code' ),
			array( '100A Example St, Springfield, ST 12345', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'a letter after the number' ),
			array( '100 Example St Unit 5, Springfield, ST 12345', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'a unit on the street line' ),
			array( '100 Example St Springfield ST 12345', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'written with no commas' ),
			array( '100 Example St, Springfield, ST', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'no code: the town and the region' ),
			array( '100 Example St, Springfield, ST', '100, Example Street, Springfield, Sample County, ST, 12345, United States', true, 'no code, the match written another way' ),
			array( '100 Example St, Springfield, ST', '100 Example Street, Springfield, ST 12345, United States', true, 'no code, the match with one beside the region' ),
			array( '10 Sample Road, Exampleton, AB1 2CD', '10 Sample Rd, Exampleton AB1 2CD, United Kingdom', true, 'a code in two parts' ),
			array( '100 Example St, Suite 100, Springfield, ST 12345', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'a suite of its own' ),
			array( '100 Example St, Suite 100, Springfield, ST', '100 EXAMPLE ST, SPRINGFIELD, OT, 54321', false, 'a suite is not a code' ),
			array( self::ADDR, '100 EXAMPLE ST SPRINGFIELD ST 12345', true, 'a match written with no commas' ),
			array( self::ADDR, 'Town Hall, 100, Example Street, Springfield, State, 12345', true, "a building's name first" ),
			array( '100 West Example Street, Springfield, ST 12345', '100 W EXAMPLE ST, SPRINGFIELD, ST, 12345', true, 'a direction cut short' ),
			array( '100 E St, Springfield, ST 12345', '100 E ST, SPRINGFIELD, ST, 12345', true, 'a street named by a letter' ),
			array( '12-14 5th Ave, Springfield, ST 12345', '12 5TH AVE, SPRINGFIELD, ST, 12345', true, 'two numbers, and a numbered street' ),
			array( '100 Example, Springfield, ST 12345', '100 EXAMPLE, SPRINGFIELD, ST, 12345', true, 'a street of one word' ),
			array( '100 Oak Ave, Springfield, ST 12345', '100 ELM AVE, SPRINGFIELD, ST, 12345', false, 'another street with the same number and code' ),
			array( '100 5th Ave, Springfield, ST 12345', '100 6TH AVE, SPRINGFIELD, ST, 12345', false, 'another numbered street' ),
			array( self::ADDR, '1000 EXAMPLE ST, SPRINGFIELD, ST, 12345', false, 'another number' ),
			array( self::ADDR, '100 EXAMPLE ST, NORTHTOWN, ST, 12346', false, 'another code' ),
			array( self::ADDR, '100 EXAMPLE ST, SPRINGFIELD, ST, 123456', false, 'a code that only starts the same' ),
			array( self::ADDR, '12345 EXAMPLE ST, SPRINGFIELD, ST, 12399', false, 'the code found as a house number' ),
			array( '10 Sample Road, Exampleton, AB1 2CD', '10 Sample Rd, Exampleton AB1 9ZZ', false, 'half of a code' ),
			array( '100 Example St, Springfield, ST', '100 EXAMPLE ST, SPRINGFIELD, OT, 54321', false, 'no code: a town of that name elsewhere ("St" in the street is not the region)' ),
			array( '100 Springfield Ave, Springfield, ST', '100 SPRINGFIELD AVE, NORTHTOWN, ST, 12346', false, 'no code: a street named after the town' ),
			array( '100 Springfield Ave, Springfield, ST', '100, Springfield Avenue, Northtown, ST, 12346', false, 'the same, written another way' ),
			array( '100 Example St, West Sampletown, ST', '100 EXAMPLE ST, SAMPLETOWN, ST, 12345', false, 'no code: a town only partly there' ),
			array( '100 Example St, Sampletown, ST', '100 EXAMPLE ST, WEST SAMPLETOWN, ST, 12345', false, 'no code: part of another town' ),
			array( '100 Example St, Springfield, ST', '100 EXAMPLE ST SPRINGFIELD ST', false, 'no code: a match in which street and town cannot be told apart' ),
			array( '100 Example St, Springfield, ST', '100', false, 'no code: a bare number' ),
			array( '100 Example St, Springfield', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', false, 'no code and no region known' ),
			array( '100 Example St', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', false, 'nothing beyond the street' ),
			array( '100 Example St Unit 5', '100 EXAMPLE ST UNIT 5, SPRINGFIELD, ST, 12345', false, 'a unit is not a code' ),
			array( self::ADDR, '', false, 'a provider that does not say what it matched' ),
			array( self::ADDR, 'SPRINGFIELD, ST, 12345', false, 'only the town was found' ),
			array( 'Example St, Springfield, ST 12345', 'EXAMPLE ST, SPRINGFIELD, ST, 12345', false, 'no house number' ),
			array( '', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345', false, 'no address' ),
		);
		foreach ( $cases as list( $card, $matched, $want, $why ) ) {
			$this->assertSame( $want, ZDZ_Orchestrator::point_agrees( $card, $matched ), "$why: $card" );
		}
	}

	public function test_a_town_alone_is_read_in_the_business_own_region_and_numbers_in_its_order(): void {
		$card = '100 Example St, Springfield';
		self::profile( array( 'region' => 'ST' ) );
		$this->assertTrue( ZDZ_Orchestrator::point_agrees( $card, '100 EXAMPLE ST, SPRINGFIELD, ST, 12345' ) );
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( $card, '100 EXAMPLE ST, SPRINGFIELD, OT, 54321' ) );
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( '100 Example St, Springfield, OT', '100 EXAMPLE ST, SPRINGFIELD, ST, 12345' ), "the card's own region wins" );

		$last = 'Musterstraße 12a, 12345 Musterstadt';
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( $last, 'Musterstraße 12a, 12345 Musterstadt, Deutschland' ), 'where numbers come first, this names no house' );
		self::profile( array( 'country' => 'Germany' ) );
		$this->assertTrue( ZDZ_Orchestrator::point_agrees( $last, '12, MUSTERSTRASSE, Musterstadt, 12345, Deutschland' ) );
		$this->assertTrue( ZDZ_Orchestrator::point_agrees( $last, 'Musterstraße 12, 12345 Musterstadt' ) );
		$this->assertTrue( ZDZ_Orchestrator::point_agrees( 'Musterstr. 12, 12345 Musterstadt', '12, Musterstraße, Musterstadt, 12345, Deutschland' ), 'a name cut short' );
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( $last, 'Musterstraße 120, 12345 Musterstadt' ) );
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( $last, 'Beispielweg 12, 12345 Musterstadt' ) );
		$this->assertFalse( ZDZ_Orchestrator::point_agrees( $last, 'Musterstraße 12, 12399 Musterstadt' ) );
	}

	/* ── the links ─────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_pinned_links_follow_the_business_own_map_service(): void {
		$p = ZDZ_Maps::providers();
		$this->assertSame( 'https://maps.apple.com/?ll={point}&q={label}', $p['applePin'] );
		$this->assertSame( 'https://maps.apple.com/?daddr={point}', $p['applePinDirections'] );
		$this->assertSame( ZDZ_Maps::CORE_DEFAULTS, array_intersect_key( $p, ZDZ_Maps::CORE_DEFAULTS ) );

		$set = array( 'appleSearch' => 'https://maps.example.com/find?a=' );
		$GLOBALS['zdz_test_filters']['zdz_maps_providers'] = function ( $d ) use ( &$set ) { return array_merge( $d, $set ); };
		$p = ZDZ_Maps::providers();
		$this->assertSame( '', $p['applePin'], 'addresses go to its service: no pin goes anywhere else' );
		$this->assertSame( ZDZ_Maps::PINS['applePinDirections'], $p['applePinDirections'], 'the other intent is untouched' );
		$set['applePin'] = 'https://maps.example.com/pin?at={point}';
		$this->assertSame( $set['applePin'], ZDZ_Maps::providers()['applePin'] );
		foreach ( array( 'javascript:alert({point})', 'http://maps.example.com/{point}', 'https://maps.example.com/pin', array( 'x' ), null ) as $bad ) {
			$set['applePin'] = $bad;
			$this->assertSame( '', ZDZ_Maps::providers()['applePin'], 'a form that is not one' );
		}
	}

	public function test_the_country_said_after_an_address_is_the_business_own(): void {
		$this->assertSame( array(), ZDZ_Maps::country(), 'none said, none guessed' );
		foreach ( array( 'United States' => 'United States', 'US' => 'United States', 'u.s.a.' => 'United States', 'UK' => 'United Kingdom', 'GB' => 'United Kingdom', 'ca' => 'Canada', ' New  Zealand ' => 'New Zealand', 'Exampleland' => 'Exampleland' ) as $said => $name ) {
			self::profile( array( 'country' => $said ) );
			$c = ZDZ_Maps::country();
			$this->assertSame( $name, $c['name'] ?? null, $said );
			foreach ( array( strtolower( $name ), 'united states', 'usa', 'canada', 'mexico' ) as $known ) {
				$this->assertContains( $known, $c['known'], $said );
			}
			$this->assertNotContains( 'ca', $c['known'], 'a region code is not a country' );
		}
		self::profile( array( 'country' => 'QQ' ) );
		$this->assertSame( array(), ZDZ_Maps::country(), 'a code it cannot name is not said' );
		self::profile( array( 'country' => 'Germany' ) );
		$this->assertTrue( ZDZ_Maps::number_last() );
		self::profile( array( 'country' => 'United States' ) );
		$this->assertFalse( ZDZ_Maps::number_last() );
	}

	public function test_a_geojson_answer_says_what_it_matched(): void {
		$f = function ( array $feature ) { return ZDZ_Geocoder::parse_common( json_encode( array( 'features' => array( $feature + array( 'geometry' => array( 'coordinates' => array( 2.5, 1.5 ) ) ) ) ) ) ); };
		$this->assertSame( array( 'lat' => 1.5, 'lng' => 2.5 ), $f( array() ) );
		$this->assertSame( 'Somewhere', $f( array( 'properties' => array( 'label' => 'Somewhere', 'display_name' => 'Else' ) ) )['matched'] );
		$this->assertSame( 'Somewhere', $f( array( 'properties' => array( 'label' => ' ', 'display_name' => 'Somewhere' ) ) )['matched'] );
		$this->assertSame( 'Somewhere', $f( array( 'place_name' => 'Somewhere' ) )['matched'] );
		$this->assertArrayNotHasKey( 'matched', $f( array( 'properties' => array( 'label' => array( 'x' ) ) ) ) );
	}

	/* ── through the classifier ────────────────────────────────────────────────────────────────────── */

	public function test_the_card_has_the_point_and_its_ten_minute_cache_does_not(): void {
		$run = function ( string $how ): array {
			$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/support/contact-card-served.php' ) . ' ' . escapeshellarg( $how ) . ' 2>&1' ); // sentinel:allow every argument is escapeshellarg()'d
			$r   = json_decode( (string) $out, true );
			$this->assertIsArray( $r, substr( (string) $out, 0, 400 ) );
			return $r;
		};
		$r = $run( 'with' );
		foreach ( array( 'first', 'second' ) as $n ) {
			$this->assertSame( array( 'contact', 'card' ), array( $r[ $n ]['verb'], $r[ $n ]['render'] ) );
			$this->assertSame( array( 'lat' => 12.345678, 'lng' => -98.765432 ), $r[ $n ]['result']['contact']['map'], $n );
		}
		$this->assertSame( array( 'record' => 1, 'lookup' => 2, 'resolve' => 1 ), $r['asked'], 'one record, one lookup of the address' );
		$this->assertSame( 'Alex Example', $r['kept']['contact']['name'] );
		$this->assertArrayNotHasKey( 'map', $r['kept']['contact'] );

		$r = $run( 'without' );
		$this->assertSame( self::ADDR, $r['first']['result']['contact']['address'], 'a site without the geocoder: the card as it was' );
		$this->assertArrayNotHasKey( 'map', $r['first']['result']['contact'] );
	}
}
