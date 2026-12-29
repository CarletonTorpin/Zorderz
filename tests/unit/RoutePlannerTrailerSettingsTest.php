<?php
/**
 * Route Planner: the trailer's settings, typed in the business's own units and brought by an Identity Pack.
 *
 *   - A figure left as the form showed it stays exactly what was stored, in km/h, miles or metres, however often it is saved.
 *   - A corner's distance is never kept shorter than it was typed.
 *   - A pack sets the numbers, the map of schools, the region's words and the place that holds where the map names none; what
 *     it may not set is refused with the reason. It never lets the Ai read: that costs money.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-trailer.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class RoutePlannerTrailerSettingsTest extends TestCase {

	protected function setUp(): void {
		ZDZ_Test_Rpt::open();
		ZDZ_Test_Rpl::filter( 'zrp_pack_entries', array( 'ZRP_Trailer_Admin', 'pack_entries' ) );
	}
	protected function tearDown(): void { ZDZ_Test_Rpt::close(); }

	/* ── units ─────────────────────────────────────────────────────────────────── */

	public function test_a_figure_left_as_it_was_shown_never_drifts(): void {
		$kmh = ZRP_Trailer_Admin::KMH;
		$mi  = 1 / ZRP_Trailer_Admin::MI;
		foreach ( array( array( 20, $kmh, 0, 32.0 ), array( 18.6, $kmh, 0, 30.0 ), array( 800, $mi, 1, 0.5 ), array( 50, ZRP_Trailer_Admin::FT, 1, 15.2 ), array( 100, ZRP_Trailer_Admin::FT, 1, 30.5 ) ) as $x ) {
			list( $stored, $per, $places, $shown ) = $x;
			$this->assertEquals( $shown, ZRP_Trailer_Admin::shown( $stored, $per, $places ) );
			$this->assertSame( $stored, ZRP_Trailer_Admin::typed( (string) $shown, $stored, $per, $places ), 'saved unchanged' );
			$this->assertSame( $stored, ZRP_Trailer_Admin::typed( '', $stored, $per, $places ), 'nothing typed' );
		}
		$this->assertEqualsWithDelta( 25 / $kmh, ZRP_Trailer_Admin::typed( '25', 20, $kmh ), 1e-9 );
	}

	public function test_a_correction_is_never_closer_to_a_corner_than_it_was_typed(): void {
		$e    = array( 'person' => null, 'ai' => array( 'corner_ft' => array( 'value' => 50 ) ) );
		$form = function ( array $f ) { return function ( $k ) use ( $f ) { return (string) ( $f[ $k ] ?? '' ); }; };
		foreach ( array( array( 'ft', '50', 50 ), array( 'ft', '60', 60 ), array( 'm', '15.2', 50 ), array( 'm', '15', 50 ), array( 'm', '20', 66 ), array( 'm', '0', 0 ), array( 'ft', '', 50 ) ) as $x ) {
			$this->assertSame( $x[2], ZRP_Trailer_Admin::correction( $form( array( 'corner_unit' => $x[0], 'corner' => $x[1] ) ), $e )['corner_ft'], "{$x[1]} {$x[0]}" );
		}
		$c = ZRP_Trailer_Admin::correction( $form( array( 'street' => 'Not_Allowed', 'max_hours' => '48', 'overnight' => 'allowed', 'from' => '22:00', 'section' => 'Section 1.2', 'note' => 'Asked.' ) ), $e );
		$this->assertSame( array( 'not_allowed', 48, 'allowed', '22:00', '', 'Section 1.2', 'Asked.' ), array( $c['street'], $c['max_hours'], $c['overnight'], $c['from'], $c['to'], $c['section'], $c['note'] ) );
	}

	/* ── an Identity Pack ──────────────────────────────────────────────────────── */

	private function apply( $file, $path, $value ): array {
		$c = null;
		foreach ( ZRP_Pack::register( array() ) as $x ) {
			if ( isset( $x['paths'][ $file ] ) && array( $path ) === $x['paths'][ $file ] ) {
				$c = $x;
			}
		}
		$this->assertNotNull( $c, "$file.yml $path is read" );
		$data = $value;
		foreach ( array_reverse( explode( '.', $path ) ) as $k ) {
			$data = array( $k => $data );
		}
		$files = array( $file => $data );
		$rows  = call_user_func( $c['preview'], $files );
		$kept  = call_user_func( $c['snapshot'], $files );
		call_user_func( $c['apply'], $files );
		return array( 'refused' => array_column( array_filter( $rows, function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'path' ), 'notes' => array_filter( array_column( $rows, 'note' ) ), 'undo' => function () use ( $c, $kept ) { call_user_func( $c['restore'], $kept ); } );
	}

	public function test_a_pack_sets_the_numbers(): void {
		$before = $GLOBALS['zdz_test_options'];
		$r = $this->apply( 'rules', 'marketing.trailer', array( 'gust_kmh' => 30, 'back_by' => '19:00', 'apart_m' => 1000, 'weight_kg' => 450 ) );
		$this->assertSame( array(), $r['refused'] );
		$this->assertSame( 992, zrp_get_settings()['trailer_weight_lb'] );
		$this->assertSame( array( 'gust' => 18.6, 'evening' => 19, 'spread' => 1000 ), ZRP_Trailer::settings() );
		$r['undo']();
		$this->assertSame( $before['zrp_settings'], $GLOBALS['zdz_test_options']['zrp_settings'], 'taken back exactly' );
		$r = $this->apply( 'rules', 'marketing.trailer', array( 'gust_mph' => 400, 'back_by' => '7:30', 'apart_m' => 5, 'weight_lb' => 'heavy', 'read_rules' => true ) );
		$this->assertEqualsCanonicalizing( array( 'marketing.trailer.gust_mph', 'marketing.trailer.back_by', 'marketing.trailer.apart_m', 'marketing.trailer.weight_lb', 'marketing.trailer.read_rules' ), $r['refused'] );
		$this->assertSame( $before['zrp_settings'], $GLOBALS['zdz_test_options']['zrp_settings'], 'what is refused changes nothing, and a pack never lets the Ai read' );
		$this->assertSame( array( 'marketing.trailer' ), $this->apply( 'rules', 'marketing.trailer', 'windy' )['refused'] );
	}

	public function test_a_pack_names_the_map_of_schools(): void {
		$layer = array( 'label' => 'Example County schools', 'url' => 'https://gis.example.com/rest/services/Schools/MapServer/0/query', 'fields' => array( 'name' => 'NM', 'kind' => 'TP' ), 'kinds' => array( 'E' => 'elementary', '12' => 'high' ) );
		$this->assertSame( array(), $this->apply( 'territories', 'canvassing.school_layer', $layer )['refused'] );
		$l = ZRP_Schools::layer();
		$this->assertSame( array( $layer['url'], 'NM', 'short_name', array( 'E' => 'elementary', 12 => 'high' ), 'Example County schools' ), array( $l['url'], $l['fields']['name'], $l['fields']['short_name'], $l['kinds'], ZRP_Schools::source_label() ) );
		$r = $this->apply( 'territories', 'canvassing.school_layer', array( 'url' => 'https://gis.example.com/x/query', 'fields' => array( 'phone' => 'P' ), 'kinds' => array( 'E' => 'nursery' ), 'token' => 'x' ) );
		$this->assertEqualsCanonicalizing( array( 'canvassing.school_layer.fields.phone', 'canvassing.school_layer.kinds.E', 'canvassing.school_layer.token' ), $r['refused'] );
		$this->assertSame( array( 'canvassing.school_layer.url' ), $this->apply( 'territories', 'canvassing.school_layer', array( 'url' => 'http://gis.example.com/x' ) )['refused'] );
	}

	public function test_a_pack_says_the_regions_words_and_whose_rules_hold(): void {
		$this->assertSame( array(), $this->apply( 'territories', 'canvassing.rules_region_words', array( 'mobile advertising display', 'Example Traffic Act, Section 9' ) )['refused'] );
		$this->assertSame( 'mobile advertising display; Example Traffic Act, Section 9', zrp_get_settings()['rules_region_words'] );
		$this->assertSame( array( 'canvassing.rules_region_words' ), $this->apply( 'territories', 'canvassing.rules_region_words', str_repeat( 'x', 401 ) )['refused'] );
		$this->assertSame( array(), $this->apply( 'territories', 'canvassing.rules_default_place', 'ex' )['refused'] );
		$this->assertSame( 'EX', zrp_get_settings()['rules_default_place'] );
		$r = $this->apply( 'territories', 'canvassing.rules_default_place', 'QQ' );
		$this->assertSame( array( array(), 1 ), array( $r['refused'], count( $r['notes'] ) ), 'a place not named yet: kept, and said' );
		$this->assertSame( array( 'canvassing.rules_default_place' ), $this->apply( 'territories', 'canvassing.rules_default_place', 'not a code!' )['refused'] );
	}

	/* ── the places' fuller rows ───────────────────────────────────────────────── */

	public function test_a_place_with_its_neighbourhoods_and_its_rules_sites(): void {
		$line = 'EX | Exampleton | Town of Exampleton | Old Town, Mill Hill | the Example County Code | Rules.Example.org, not a host, http://x';
		$rows = ZRP_Mkt_Admin::places_from( $line . "\n12 | Twelve\nNT | Northtown | | , ," );
		$this->assertSame( array( 'name' => 'Exampleton', 'search' => 'Town of Exampleton', 'code_name' => 'the Example County Code', 'places' => array( 'Old Town', 'Mill Hill' ), 'hosts' => array( 'rules.example.org' ) ), $rows['EX'] );
		$this->assertSame( array( 'name' => 'Northtown', 'search' => 'Northtown' ), $rows['NT'], 'what was not given is not there' );
		$this->assertSame( 'Twelve', $rows[12]['name'], 'a region may number its places' );
		$text = ZRP_Mkt_Admin::places_text( $rows );
		$this->assertSame( "EX | Exampleton | Town of Exampleton | Old Town, Mill Hill | the Example County Code | rules.example.org\n12 | Twelve\nNT | Northtown", $text );
		$this->assertSame( $rows, ZRP_Mkt_Admin::places_from( $text ), 'saved unchanged' );
		$this->assertSame( $rows, zrp_clean_jurisdictions( $rows ), 'and read back as they were kept' );
		$GLOBALS['zdz_test_options']['zrp_jurisdictions'] = $rows;
		$this->assertSame( array( 'Old Town' => 'EX', 'Mill Hill' => 'EX' ), zrp_trailer_places() );
		$this->assertSame( array( 'EX', '12' ), array( ZRP_Rules::jur_of_place( 'near Mill Hill' ), ZRP_Rules::jur_of_place( 'twelve' ) ) );
	}

	public function test_a_pack_brings_a_places_neighbourhoods_and_its_rules_sites(): void {
		$r = $this->apply( 'territories', 'canvassing.jurisdictions', array(
			'NT' => array( 'name' => 'Northtown', 'places' => array( 'Mill Hill' ), 'code_name' => 'the Example County Code', 'hosts' => array( 'Rules.Example.org' ) ),
			12   => array( 'name' => 'Twelve', 'hosts' => 'https://rules.example.org/title4, rules.example.org' ),
		) );
		$this->assertSame( array(
			'NT' => array( 'name' => 'Northtown', 'search' => 'Northtown', 'code_name' => 'the Example County Code', 'places' => array( 'Mill Hill' ), 'hosts' => array( 'rules.example.org' ) ),
			12   => array( 'name' => 'Twelve', 'search' => 'Twelve', 'hosts' => array( 'rules.example.org' ) ),
		), zrp_trailer_jurisdictions(), 'a region may number its places' );
		$this->assertSame( array( 'canvassing.jurisdictions.12.hosts' ), $r['refused'], 'an address is not a site\'s name, and is said to be none' );
		$this->assertTrue( ZRP_Rules::official( 'https://rules.example.org/title4', 'NT' ) );
		$this->assertSame( array( 'canvassing.jurisdictions.0' ), $this->apply( 'territories', 'canvassing.jurisdictions', array( array( 'name' => 'Exampleton' ), array( 'code' => 'ST', 'name' => 'Sampletown' ) ) )['refused'], 'a place in a list of them needs its code' );
		$this->assertSame( array( 'ST' ), array_keys( zrp_trailer_jurisdictions() ) );
	}
}
