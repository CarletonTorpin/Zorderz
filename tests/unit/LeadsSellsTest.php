<?php
/**
 * Leads: what the business sells, which pipeline that leads to, its season, and who works where (ZL_Sells).
 *
 *   - the kinds and their words come from the catalog, and the ones a business types come first;
 *   - a site that never chose keeps what it had: no kinds, its own area;
 *   - a pipeline is the one typed for a word, else the one the catalog item was given;
 *   - an area is this app's own list or the Territories app's, where one postal code may be two people's;
 *   - an Identity Pack writes all of it, and says why it refuses a value.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $k, $v = '', $d = '', $a = null ) {
		if ( isset( $GLOBALS['zdz_test_options'][ $k ] ) ) {
			return false;
		}
		$GLOBALS['zdz_test_options'][ $k ] = $v;
		return true;
	}
}
if ( ! class_exists( 'ZDZ_Item_Engine' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-item-engine.php';
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-postcode.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/territories/includes/class-zter-area.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/territories/includes/class-zter-db.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-sells.php';

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['zdz_test_settings_errors'][] = $message; }
}

final class LeadsSellsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		ZTER_DB::memory( true );
	}

	protected function tearDown(): void {
		ZTER_DB::memory( false );
		ZDZ_Postcode::as_in( '' );
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private function set( array $v ): void {
		$GLOBALS['zdz_test_options']['zl_sells'] = $v;
	}

	/* ── what is sold ── */

	public function test_a_site_that_never_chose_sells_nothing_by_name(): void {
		$this->assertSame( array(), ZL_Sells::kinds() );
		$this->assertSame( array(), ZL_Sells::pipeline_rules() );
		$this->assertSame( array( 'satisfaction', 'survey' ), ZL_Sells::get()['not_for_leads'] );
		$this->assertSame( 'own', ZL_Sells::area_from() );
	}

	public function test_a_new_site_starts_with_the_catalog_and_territories(): void {
		ZL_Sells::start();
		$this->assertTrue( ZL_Sells::get()['from_catalog'] );
		$this->assertSame( 'territories', ZL_Sells::area_from() );
		$this->set( array( 'from_catalog' => 0 ) );
		ZL_Sells::start();
		$this->assertFalse( ZL_Sells::get()['from_catalog'], 'a choice that was made is not started over' );
	}

	public function test_typed_kinds_give_words_for_a_search(): void {
		$this->set( ZL_Sells::clean( array( 'kinds' => "Lamps: Lamp, lantern, garden lamp\nno colon\nBenches: bench", 'general' => "service\nlamp" ) ) );
		$this->assertSame( array( 'Lamps' => array( 'lamp', 'lantern', 'garden lamp' ), 'Benches' => array( 'bench' ) ), ZL_Sells::kinds() );
		$this->assertSame( array( 'lantern', 'garden lamp' ), ZL_Sells::aliases()['lamp'] );
		$this->assertArrayNotHasKey( 'bench', ZL_Sells::aliases(), 'one word has no other word' );
		$this->assertSame( array( 'lantern', 'bench' ), ZL_Sells::single_words(), 'without the words that are too general' );
	}

	public function test_the_season_is_read_by_number_or_name_and_kept_small(): void {
		$this->assertSame( array( 3 => 2, 4 => 5 ), ZL_Sells::clean( array( 'season' => array( 'March' => '2', 4 => 99, 5 => 0, 13 => 3, 'Mai' => 2 ) ) )['season'] );
	}

	public function test_pipelines_by_the_words_that_were_typed(): void {
		$this->set( ZL_Sells::clean( array( 'pipelines' => "Lamp Post, floodlight = Installations\n= nothing", 'other' => ' Sales ', 'not_for_leads' => '' ) ) );
		$this->assertSame( array( array( 'pipeline' => 'Installations', 'keywords' => array( 'lamp post', 'floodlight' ) ) ), ZL_Sells::pipeline_rules() );
		$this->assertSame( 'Sales', ZL_Sells::get()['other'] );
		$this->assertSame( array(), ZL_Sells::get()['not_for_leads'], 'emptied on purpose' );
	}

	public function test_the_catalog_gives_its_kinds_their_words_and_their_pipelines(): void {
		$code = 'define( "ABSPATH", "/" ); $GLOBALS["o"] = array( "zl_sells" => array( "from_catalog" => 1, "kinds" => array( "Lamps" => array( "chandelier" ) ), "pipelines" => array( "bench" => "Garden" ) ) );
			function get_option( $k, $d = false ) { return $GLOBALS["o"][ $k ] ?? $d; } function add_filter() {} function wp_json_encode( $v ) { return json_encode( $v ); } function wp_strip_all_tags( $s ) { return strip_tags( $s ); }
			function apply_filters( $h, $v ) { return "zdz_crm_mappings" === $h ? array( "pipelines" => array( "garden_lamp" => array( "external_id" => "Installations" ), "lamp" => array( "external_id" => "" ) ) ) : $v; }
			class ZDZ_Item_Engine {
				public static function version() { return 1; }
				public static function aliases() { return array( "Garden Lamp" => "garden_lamp", "lantern" => "garden_lamp", "lamp" => "lamp", "bench" => "bench", "xy" => "bench" ); }
				public static function count_categories() { return array( "lamp" => array( "display_name" => "Lamp", "unit_noun_plural" => "Lamps" ), "bench" => array( "display_name" => "Bench", "unit_noun_plural" => "" ), "garden_lamp" => array( "display_name" => "Garden lamp", "unit_noun_plural" => "Garden lamps" ) ); }
			}
			require ' . var_export( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-sells.php', true ) . '; echo json_encode( array( ZL_Sells::kinds(), ZL_Sells::pipeline_rules() ) );';
		$r = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $code ) ), true );
		$this->assertSame( array( 'Lamps' => array( 'chandelier' ), 'Garden lamps' => array( 'garden lamp', 'lantern' ), 'Bench' => array( 'bench' ) ), $r[0], 'the typed kind stands for the catalog\'s of the same name; the longest words are asked first' );
		$this->assertSame( array( array( 'pipeline' => 'Garden', 'keywords' => array( 'bench' ) ), array( 'pipeline' => 'Installations', 'keywords' => array( 'garden lamp', 'lantern' ) ) ), $r[1], 'an item without a pipeline has no rule' );
	}

	/* ── the area ── */

	public function test_the_own_area_is_stored_as_it_always_was(): void {
		$json = ZL_Sells::save_area( "00011 = ab\n00012-0001=CD\nNorthtown = AB\n\n00013" );
		$this->assertSame( '{"00011":"AB","00012":"CD"}', $json );
		$GLOBALS['zdz_test_options']['zl_territories'] = $json;
		$this->assertSame( array( '00011' => 'AB', '00012' => 'CD' ), array_map( 'strval', ZL_Sells::area() ) );
		$this->assertSame( $json, ZL_Sells::save_area( $json ), 'the stored text saved again is the same' );
		$this->assertSame( '', ZL_Sells::save_area( '' ) );
	}

	public function test_an_area_of_places_where_there_are_no_codes(): void {
		ZDZ_Postcode::as_in( 'HK' );
		$this->assertSame( '{"northtown":"AB"}', ZL_Sells::save_area( "Northtown = AB\n123 = CD" ) );
	}

	public function test_the_area_of_the_territories_app(): void {
		$GLOBALS['zdz_test_options']['zl_territories'] = '{"00011":"ZZ"}';
		$sp = array( 'code' => 'ab', 'territories' => 'North, east' );
		$this->assertSame( array( 'NORTH', 'EAST' ), ZL_Sells::codes_of( $sp ), 'with its own list, the territories that are listed' );
		$GLOBALS['zdz_test_options']['zl_area_from'] = 'territories';
		$this->assertSame( array( 'NORTH', 'EAST', 'AB' ), ZL_Sells::codes_of( $sp ), 'there a territory is a person' );
		$this->assertTrue( ZL_Sells::covers( 'AB/CD', array( 'CD' ) ), 'a shared one is each one\'s' );
		$this->assertFalse( ZL_Sells::covers( 'AB/CD', array( 'A' ) ) );
		$this->assertSame( array(), ZL_Sells::area(), 'nobody has a territory there, and the own list is not used' );
	}

	public function test_places_or_codes_as_the_app_that_is_asked_has_them(): void {
		$this->assertFalse( ZL_Sells::by_place() );
		$GLOBALS['zdz_test_options']['zter_settings'] = array( 'areas_by' => 'place' );
		$this->assertFalse( ZL_Sells::by_place(), 'its own list goes by the country' );
		$GLOBALS['zdz_test_options']['zl_area_from'] = 'territories';
		$this->assertTrue( ZL_Sells::by_place() );
	}

	/* ── an Identity Pack ── */

	public function test_a_pack_writes_it_and_is_told_what_it_got_wrong(): void {
		$plan = ZL_Sells::plan( array(
			'leads.from_catalog' => true, 'leads.kinds' => array( 'Lamps' => array( 'lamp' ) ), 'leads.season' => array( 'march' => 2 ), 'leads.area_from' => 'territories',
			'leads.areas' => array( '00011' => 'AB' ), 'crm.lead_pipeline_words' => array( 'lamp' => 'Installations' ), 'crm.pipelines_not_for_leads' => array( 'survey' ),
		) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertCount( 7, $plan['writes'] );
		$bad = ZL_Sells::plan( array( 'leads.from_catalog' => 'yes', 'leads.kinds' => array( 'Lamps' => array() ), 'leads.season' => array( 'mai' => 2 ), 'leads.area_from' => 'both', 'leads.areas' => array( 'Northtown' => 'AB' ) ) );
		$this->assertSame( array(), $bad['writes'] );
		$this->assertCount( 5, $bad['refused'] );
	}

	public function test_a_typed_line_that_cannot_be_read_is_named(): void {
		$GLOBALS['zdz_test_settings_errors'] = array();
		$kept = ZL_Sells::save( array( 'kinds' => "Lamps: lamp, lantern\nShelves\n\nRails:", 'pipelines' => "lamp = Installations\nshelf" ) );
		$this->assertSame( array( array( 'Lamps' ), array( 'lamp' ) ), array( array_keys( $kept['kinds'] ), array_keys( $kept['pipelines'] ) ) );
		$said = array_map( 'html_entity_decode', $GLOBALS['zdz_test_settings_errors'] );
		$this->assertCount( 2, $said, 'one sentence a box' );
		$this->assertStringContainsString( '"Shelves", "Rails:"', $said[0] );
		$this->assertStringContainsString( '"shelf"', $said[1] );
		$GLOBALS['zdz_test_settings_errors'] = array();
		$this->assertSame( $kept, ZL_Sells::save( $kept ), 'what is stored is read as it is' );
		$this->assertSame( array(), $GLOBALS['zdz_test_settings_errors'] );
		unset( $GLOBALS['zdz_test_settings_errors'] );
	}
}
