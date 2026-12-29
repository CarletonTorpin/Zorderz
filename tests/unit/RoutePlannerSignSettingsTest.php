<?php
/**
 * Route Planner: the yard signs a business owns, and the settings of its trailers, signs and places.
 *
 *   - Core ships nothing: no design, no trailer, nothing promoted, no place named.
 *   - A design's stock counts what is out, booked and missing against what is owned; a log is never refused for it.
 *   - Settings keep what they did not show; a key made from a name never changes; a name is never emptied.
 *   - Lengths and sizes are typed in the business's own units and do not drift from one save to the next.
 *   - An Identity Pack sets the same settings, checked the same way, with every refusal named.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-rpl-no-theme'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class RoutePlannerSignSettingsTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const OWNER = ZDZ_Test_Rpl::OWNER;

	protected function setUp(): void { ZDZ_Test_Rpl::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	/** Signs of a design, straight into the table: state => how many, in a drop of the given state. */
	private function signs( $design, array $n, $drop = 'out' ): int {
		$db = $GLOBALS['wpdb'];
		$db->insert( 'wp_zrp_placements', array( 'kind' => 'signs', 'user_id' => 8, 'state' => $drop, 'design' => $design, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00' ) );
		$pid = $db->insert_id;
		foreach ( $n as $state => $many ) {
			for ( $i = 0; $i < $many; $i++ ) {
				$db->insert( 'wp_zrp_signs', array( 'placement_id' => $pid, 'user_id' => 8, 'state' => $state, 'design' => $design, 'back_at' => 'missing' === $state ? '2026-01-0' . ( $i + 1 ) . ' 10:00:00' : null, 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00' ) );
			}
		}
		return $pid;
	}

	/* ── nothing of anyone's ships ─────────────────────────────────────────────── */

	public function test_core_ships_no_trailer_no_design_nothing_promoted_and_no_place(): void {
		foreach ( array( 'zrp_settings', 'zrp_sign_designs', 'zrp_jurisdictions' ) as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		$this->assertSame( array( array(), array(), array(), array(), '', 0.0 ), array( ZRP_Mkt::trailers(), ZRP_Signs::designs(), ZRP_Mkt::promote(), zrp_trailer_jurisdictions(), ZRP_Signs::default_key(), ZRP_Mkt::longest_m() ) );
		$this->assertSame( array( 14, 28 ), array( ZRP_Mkt::sign_days( true ), ZRP_Mkt::sign_days( false ) ), 'starting values' );
		$boot = ZRP_Mkt::boot_for( self::ANN );
		$this->assertSame( array( 0, 0, '' ), array( $boot['front'], $boot['may']['tow'], $boot['setup'] ), 'the app opens where it always did, and only the admin tier is told what to set up' );
		$this->assertStringContainsString( 'its trailers, its yard signs, what it promotes', ZRP_Mkt::boot_for( self::OWNER )['setup'] );
	}

	public function test_a_business_that_set_something_up_opens_on_start(): void {
		$this->assertSame( 1, ZRP_Mkt::boot_for( self::ANN )['front'] );
		$this->assertSame( '', ZRP_Mkt::boot_for( self::OWNER )['setup'] );
	}

	/* ── the designs and the stock ─────────────────────────────────────────────── */

	public function test_a_design_is_checked_field_by_field(): void {
		$d = ZRP_Signs::clean( 'Corner!', array( 'name' => ' Corner sign ', 'owned' => '5', 'w_in' => '24', 'h_in' => 500, 'promotes' => array( 'x' ) ) );
		$this->assertSame( array( 'corner', 'Corner sign', '', 5, 24.0, 120.0, false, true ), array( $d['key'], $d['name'], $d['promotes'], $d['owned'], $d['w_in'], $d['h_in'], $d['measured'], $d['active'] ) );
		$this->assertNull( ZRP_Signs::clean( 'x', array( 'name' => '' ) ), 'no name, no design' );
		$this->assertNull( ZRP_Signs::clean( '', array( 'name' => 'A' ) ) );
		$this->assertNull( ZRP_Signs::clean( 'x', 'text' ) );
		$none = ZRP_Signs::clean( 'x', array( 'name' => 'A' ) );
		$this->assertSame( array( null, 0.0, 0.0, '' ), array( $none['owned'], $none['w_in'], ZRP_Signs::area_exact( $none ), ZRP_Signs::size_words( $none ) ), 'a size not entered is not known: nothing is said about it' );
	}

	public function test_a_new_designs_key_comes_from_its_name_and_is_its_own(): void {
		$this->assertSame( 'corner_sign', ZRP_Signs::key_for( 'Corner  sign', array() ) );
		$this->assertSame( 'corner_sign_2', ZRP_Signs::key_for( 'Corner sign', array( 'corner_sign' => 1 ) ) );
		$this->assertSame( 'design', ZRP_Signs::key_for( '¡!', array() ) );
		$long = ZRP_Signs::key_for( 'A very long name for one yard sign', array() );
		$this->assertLessThanOrEqual( ZRP_Signs::KEY_LEN, strlen( $long ) );
		$this->assertLessThanOrEqual( ZRP_Signs::KEY_LEN, strlen( ZRP_Signs::key_for( 'A very long name for one yard sign', array( $long => 1 ) ) ) );
	}

	public function test_what_is_free_is_what_is_owned_less_out_booked_and_missing(): void {
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['owned'] = 10;
		$this->signs( 'corner', array( 'out' => 2, 'back' => 1, 'missing' => 1, 'undone' => 1, 'planned' => 2 ) );
		$this->signs( 'corner', array( 'planned' => 3 ), 'planned' );
		$this->signs( 'corner', array( 'out' => 4 ), 'undone' );
		$this->signs( 'corner', array( 'planned' => 1 ), 'back' );
		$s = ZRP_Signs::stock( 'corner' );
		$this->assertSame( array( 10, 2, 1, 5, 2, false ), array( $s['owned'], $s['out'], $s['missing'], $s['planned'], $s['free'], $s['over'] ), 'a drop taken back holds nothing, nor a pin of a drop that is done' );
		$this->assertSame( 'Corner sign · 2 of 10 free', ZRP_Signs::drop_words( 'corner' ) );
		$this->assertSame( array( null, null, 'Small sign' ), array( ZRP_Signs::stock( 'yard' )['owned'], ZRP_Signs::stock( 'yard' )['free'], ZRP_Signs::drop_words( 'yard' ) ), 'no limit: nothing is counted' );
		$this->assertSame( array( '', null ), array( ZRP_Signs::drop_words( 'gone' ), ZRP_Signs::stock( 'gone' ) ) );
	}

	public function test_more_out_than_owned_is_said_and_never_refused(): void {
		$this->signs( 'corner', array( 'out' => 4 ) );
		$this->assertSame( array( 0, true ), array( ZRP_Signs::stock( 'corner' )['free'], ZRP_Signs::stock( 'corner' )['over'] ) );
		$this->assertStringContainsString( 'more out than the 3 we own', ZRP_Signs::drop_words( 'corner' ) );
		$it = ZDZ_Test_Rpl::log( self::ANN, 'signs', array( 'design' => 'corner' ) );
		$this->assertSame( 'corner', $it['design'] );
	}

	public function test_a_sign_without_a_design_counts_against_the_first_one_on(): void {
		$this->signs( '', array( 'out' => 2, 'missing' => 1 ) );
		$this->signs( 'taken_off', array( 'out' => 1 ) );
		$s = ZRP_Signs::stock( 'corner' );
		$this->assertSame( array( 3, 1, 4 ), array( $s['out'], $s['missing'], $s['no_design'] ) );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['active'] = 0;
		$this->assertSame( 'yard', ZRP_Signs::default_key() );
		$this->assertSame( 3, ZRP_Signs::stock( 'yard' )['out'] );
	}

	public function test_the_design_of_a_new_drop(): void {
		$this->assertSame( 'yard', ZRP_Signs::pick( self::ANN ), 'the one with the most free: no limit is most' );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['yard']['owned'] = 2;
		$this->assertSame( 'corner', ZRP_Signs::pick( self::ANN ) );
		update_user_meta( self::ANN, ZRP_Signs::META_LAST, 'yard' );
		$this->assertSame( 'yard', ZRP_Signs::pick( self::ANN ), 'then this person\'s last one' );
		$this->assertSame( 'corner', ZRP_Signs::pick( self::ANN, 'corner' ), 'the one asked for first' );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['yard']['active'] = 0;
		$this->assertSame( 'corner', ZRP_Signs::pick( self::ANN, 'yard' ), 'never one that is off' );
	}

	public function test_replaced_takes_the_oldest_missing_sign_off_the_count(): void {
		$this->signs( 'corner', array( 'missing' => 2 ) );
		$this->signs( '', array( 'missing' => 1 ) );
		$this->assertInstanceOf( WP_Error::class, ZRP_Signs::replaced( 'corner', self::ANN ), 'the admin tier alone' );
		$this->assertInstanceOf( WP_Error::class, ZRP_Signs::replaced( 'gone', self::OWNER ) );
		$this->assertSame( 2, ZRP_Signs::replaced( 'corner', self::OWNER ) );
		$row = $GLOBALS['wpdb']->get_results( 'SELECT * FROM wp_zrp_signs WHERE replaced_at IS NOT NULL', ARRAY_A );
		$this->assertSame( array( 1, '3', 'missing', '2026-01-01 10:00:00' ), array( count( $row ), $row[0]['replaced_by'], $row[0]['state'], $row[0]['back_at'] ), 'the row is kept, with who' );
		$this->assertSame( array( 1, 0 ), array( ZRP_Signs::replaced( 'corner', self::OWNER ), ZRP_Signs::replaced( 'corner', self::OWNER ) ) );
		$this->assertInstanceOf( WP_Error::class, ZRP_Signs::replaced( 'corner', self::OWNER ) );
	}

	public function test_sizes_are_said_in_the_business_own_units(): void {
		$d = ZRP_Signs::designs()['corner'];
		$this->assertSame( '24 × 12 in, 2 sq ft', ZRP_Signs::size_words( $d ) );
		$this->assertSame( '24 × 12 in, 2 sq ft (not measured yet)', ZRP_Signs::size_words( array( 'measured' => false ) + $d ) );
		$this->metric();
		$this->assertSame( '61 × 30 cm, 0.19 m²', ZRP_Signs::size_words( $d ) );
		$this->assertSame( array( '150 m', '1.1 km' ), array( ZRP_Mkt::far( 150 ), ZRP_Mkt::far( 1100 ) ) );
	}

	private function metric(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'units' => 'metric' ) );
		ZDZ_Business_Profile::flush();
	}

	/* ── what Save keeps ───────────────────────────────────────────────────────── */

	public function test_settings_are_held_to_their_limits(): void {
		$s = ZRP_Mkt::clean_settings( array( 'sign_home_days' => 0, 'sign_world_days' => 999, 'trailer_signs' => array( 'x' ), 'mkt_trailers' => array( 'ok' => array( 'name' => 'A' ), 'Not a key' => array(), '9x' => array(), 'flat' => 'x' ), 'other' => 'kept' ) );
		$this->assertSame( array( 1, 180, '', array( 'ok' ), 'kept' ), array( $s['sign_home_days'], $s['sign_world_days'], $s['trailer_signs'], array_keys( $s['mkt_trailers'] ), $s['other'] ) );
		$this->assertSame( array( 'Rug cleaning', 'Lamp repair' ), ZRP_Mkt::promote() );
		ZDZ_Test_Rpl::set( 'trailer_signs', " Rug cleaning \r\n\r\nRug cleaning\nLamp repair" );
		$this->assertSame( array( 'Rug cleaning', 'Lamp repair' ), ZRP_Mkt::promote(), 'one line each, no line twice' );
	}

	public function test_the_apps_own_list_of_trailers(): void {
		$was = array( 'big' => array( 'name' => 'Big trailer', 'length_ft' => 20.0, 'color' => '#0072B2', 'active' => 1 ), 'old' => array( 'name' => 'Old trailer', 'active' => 0 ) );
		$out = ZRP_Mkt_Admin::trailers_from(
			array( 'big' => array( 'name' => '', 'brand' => 'Example Co', 'length' => '18.5', 'color' => 'red', 'banner' => 'Lamp repair' ), 'made_up' => array( 'name' => 'X' ) ),
			array( 'name' => '2nd trailer', 'length' => '', 'color' => '' ), $was, null
		);
		$this->assertSame( array( 'big', 'old', 'trailer_2nd_trailer' ), array_keys( $out ), 'a new one gets a key of its own; one the page never had is ignored' );
		$this->assertSame( array( 'Big trailer', 'Example Co', 18.5, '#0072B2', 0 ), array( $out['big']['name'], $out['big']['brand'], $out['big']['length_ft'], $out['big']['color'], $out['big']['active'] ), 'a name is never emptied, a colour that is not one is not taken, an empty box is off' );
		$this->assertSame( $was['old'], $out['old'], 'a row the page did not show stays' );
		$this->assertSame( array( '2nd trailer', 1 ), array( $out['trailer_2nd_trailer']['name'], $out['trailer_2nd_trailer']['active'] ) );
		$this->assertSame( 'big_2', ZRP_Mkt_Admin::trailer_key( 'Big', array( 'big' => 1 ) ) );
		$this->assertMatchesRegularExpression( '/\A[a-z][a-z0-9_]{0,39}\z/', ZRP_Mkt_Admin::trailer_key( str_repeat( 'Long name ', 9 ), array() ) );
	}

	public function test_with_team_roles_only_colour_and_banner_are_kept_here(): void {
		$was = array( 'own' => array( 'name' => 'Own', 'active' => 1 ), 'trailer_big' => array( 'color' => '#111111' ) );
		$out = ZRP_Mkt_Admin::trailers_from( array( 'trailer_big' => array( 'name' => 'Renamed', 'color' => '#0072B2', 'banner' => 'Lamp repair' ) ), array( 'name' => 'Another' ), $was, array( 'trailer_big' => array( 'name' => 'Big trailer' ) ) );
		$this->assertSame( array( 'own' => $was['own'], 'trailer_big' => array( 'color' => '#0072B2', 'banner' => 'Lamp repair' ) ), $out );
	}

	public function test_the_designs_as_typed(): void {
		$was = ZRP_Signs::designs();
		$out = ZRP_Mkt_Admin::designs_from( array( 'corner' => array( 'name' => ' ', 'owned' => '', 'w' => '18', 'h' => '', 'promotes' => 'Rug cleaning', 'measured' => '1', 'active' => '1' ) ), array( 'name' => 'Corner', 'owned' => '7' ), $was );
		$this->assertSame( array( 'corner', 'yard', 'corner_2' ), array_keys( $out ) );
		$this->assertSame( array( 'Corner sign', '', 18.0, 0.0, 1, 1 ), array( $out['corner']['name'], $out['corner']['owned'], $out['corner']['w_in'], $out['corner']['h_in'], $out['corner']['measured'], $out['corner']['active'] ) );
		$this->assertSame( array( 7, 1 ), array( $out['corner_2']['owned'], $out['corner_2']['active'] ) );
		$this->assertSame( ZRP_Signs::to_keep( array( 'yard' => $was['yard'] ) )['yard'], $out['yard'], 'one the page did not show stays as it was' );
	}

	public function test_centimetres_and_metres_do_not_drift_from_save_to_save(): void {
		$cm = array( 'x' => array( 'name' => 'X', 'w' => '60', 'h' => '45.5', 'active' => 1 ) );
		$d  = ZRP_Mkt_Admin::designs_from( $cm, array(), array( 'x' => ZRP_Signs::clean( 'x', array( 'name' => 'X' ) ) ), true );
		for ( $i = 0; $i < 5; $i++ ) {
			$shown = array( 'x' => array( 'name' => 'X', 'w' => (string) round( $d['x']['w_in'] * 2.54, 1 ), 'h' => (string) round( $d['x']['h_in'] * 2.54, 1 ), 'active' => 1 ) );
			$this->assertSame( array( '60', '45.5' ), array( $shown['x']['w'], $shown['x']['h'] ) );
			$d = ZRP_Mkt_Admin::designs_from( $shown, array(), array( 'x' => ZRP_Signs::clean( 'x', $d['x'] ) ), true );
		}
		$t = ZRP_Mkt_Admin::trailers_from( array( 'a' => array( 'name' => 'A', 'length' => '6' ) ), array(), array( 'a' => array( 'name' => 'A' ) ), null, true );
		$this->assertSame( 6.0, round( $t['a']['length_ft'] * 0.3048, 1 ) );
	}

	public function test_the_names_of_places(): void {
		$this->assertSame(
			array( 'EX' => array( 'name' => 'Exampleton', 'search' => 'Town of Exampleton' ), 'S-1' => array( 'name' => 'Sampletown', 'search' => 'Sampletown' ) ),
			ZRP_Mkt_Admin::places_from( "ex | Exampleton | Town of Exampleton\r\n\r\nS-1|Sampletown\nno name\nbad code! | X" )
		);
		$this->assertSame( array(), zrp_clean_jurisdictions( 'x' ) );
		$this->assertSame( array( 'A' ), array_keys( zrp_clean_jurisdictions( array( 'a' => array( 'name' => 'One' ), 0 => array( 'name' => 'no code' ), 'b' => 'flat' ) ) ) );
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
		return array( 'refused' => array_column( array_filter( $rows, function ( $r ) { return 'refused' === ( $r['kind'] ?? '' ); } ), 'path' ), 'notes' => array_column( $rows, 'note' ), 'undo' => function () use ( $c, $kept ) { call_user_func( $c['restore'], $kept ); } );
	}

	public function test_a_pack_sets_what_settings_would(): void {
		$before = $GLOBALS['zdz_test_options'];
		$r = $this->apply( 'catalog', 'marketing.promote', array( 'Deck repair', 'Fence painting', 'Deck repair' ) );
		$this->assertSame( array( 'Deck repair', 'Fence painting' ), ZRP_Mkt::promote() );
		$this->assertSame( 'Big trailer', ZRP_Mkt::trailers()['big']['name'], 'the other settings stay' );
		$r['undo']();
		$this->assertSame( $before, $GLOBALS['zdz_test_options'], 'revert puts back exactly what was there' );

		$r = $this->apply( 'rules', 'marketing.sign_days', array( 'home' => 10, 'elsewhere' => 500, 'garden' => 3 ) );
		$this->assertSame( array( 10, 28 ), array( ZRP_Mkt::sign_days( true ), ZRP_Mkt::sign_days( false ) ) );
		$this->assertSame( array( 'marketing.sign_days.garden', 'marketing.sign_days.elsewhere' ), $r['refused'] );

		$r = $this->apply( 'territories', 'canvassing.jurisdictions', array( 'NT' => array( 'name' => 'Northtown', 'county' => 'X' ), 'ST' => 'Sampletown', 'bad code' => array( 'name' => 'X' ) ) );
		$this->assertSame( array( 'NT' => array( 'name' => 'Northtown', 'search' => 'Northtown' ), 'ST' => array( 'name' => 'Sampletown', 'search' => 'Sampletown' ) ), zrp_trailer_jurisdictions() );
		$this->assertSame( array( 'canvassing.jurisdictions.NT.county', 'canvassing.jurisdictions.bad code' ), $r['refused'], 'a field that is not one is named, never dropped without a word' );
	}

	public function test_a_packs_designs_join_those_there(): void {
		$r = $this->apply( 'catalog', 'marketing.sign_designs', array(
			'corner' => array( 'owned' => 9, 'width_cm' => 60, 'in_use' => false ),
			array( 'name' => 'Deck sign', 'width_in' => 12, 'height_in' => 24, 'measured' => true ),
			'wide'   => array( 'name' => 'Wide sign', 'width_in' => 'wide', 'owned' => 5000, 'price' => 1 ),
			'noname' => array( 'owned' => 1 ),
		) );
		$d = ZRP_Signs::designs();
		$this->assertSame( array( 'corner', 'yard', 'deck_sign', 'wide' ), array_keys( $d ) );
		$this->assertSame( array( 'Corner sign', 9, 23.62, 12.0, false ), array( $d['corner']['name'], $d['corner']['owned'], $d['corner']['w_in'], $d['corner']['h_in'], $d['corner']['active'] ), 'what it does not name stays' );
		$this->assertSame( array( 12.0, 24.0, true, true ), array( $d['deck_sign']['w_in'], $d['deck_sign']['h_in'], $d['deck_sign']['measured'], $d['deck_sign']['active'] ) );
		$this->assertSame( array( null, 0.0 ), array( $d['wide']['owned'], $d['wide']['w_in'] ) );
		$this->assertEqualsCanonicalizing( array( 'marketing.sign_designs.wide.price', 'marketing.sign_designs.wide.width', 'marketing.sign_designs.wide.owned', 'marketing.sign_designs.noname' ), $r['refused'] );
	}

	public function test_a_packs_trailers(): void {
		$r = $this->apply( 'catalog', 'marketing.trailers', array( 'big' => array( 'color' => '#D55E00' ), 'box' => array( 'name' => 'Box trailer', 'length_m' => 5 ), 'demo' => array( 'in_use' => false ), 'Bad Key' => array( 'name' => 'X' ), 'blank' => array( 'brand' => 'Y' ) ) );
		$t = ZRP_Mkt::trailers();
		$this->assertSame( array( 'Big trailer', '#D55E00', 20.0 ), array( $t['big']['name'], $t['big']['color'], $t['big']['length_ft'] ) );
		$this->assertSame( array( 'Box trailer', 16.4, 1 ), array( $t['box']['name'], $t['box']['length_ft'], $t['box']['active'] ) );
		$this->assertSame( array( 'Demo trailer', 0 ), array( $t['demo']['name'], $t['demo']['active'] ), 'taken off the list, its name kept' );
		$this->assertSame( array( 'marketing.trailers.Bad Key', 'marketing.trailers.blank' ), $r['refused'] );
		ZDZ_Test_Rpl::team( array( ZDZ_Test_Rpl::vehicle( 'trailer_big', 'Big trailer' ) ) );
		$r = $this->apply( 'catalog', 'marketing.trailers', array( 'trailer_big' => array( 'color' => '#0072B2', 'name' => 'Renamed' ), 'trailer_far' => array( 'banner' => 'Deck repair' ) ) );
		$this->assertSame( array( 'Big trailer', '#0072B2' ), array( ZRP_Mkt::trailers()['trailer_big']['name'], ZRP_Mkt::trailers()['trailer_big']['color'] ), 'Team Roles names its own' );
		$this->assertCount( 1, $r['notes'], 'one it does not have yet is said' );
	}

	public function test_another_part_of_the_app_adds_its_own_pack_keys(): void {
		ZDZ_Test_Rpl::filter( 'zrp_pack_entries', function ( $rows ) {
			$rows[] = array( 'file' => 'rules', 'path' => 'marketing.example', 'label' => 'Example', 'plan' => function ( $v ) { $p = ZDZ_Identity_Pack::plan(); ZDZ_Identity_Pack::plan_option( $p, 'marketing.example', 'zdz_test_rpl_example', $v ); return $p; } );
			$rows[] = array( 'file' => 'rules', 'path' => 'broken' );
			return $rows;
		} );
		$this->apply( 'rules', 'marketing.example', 7 );
		$this->assertSame( 7, get_option( 'zdz_test_rpl_example' ) );
		$this->assertArrayNotHasKey( 'route-planner-broken', ZRP_Pack::register( array() ) );
	}
}
