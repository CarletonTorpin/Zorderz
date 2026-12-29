<?php
/**
 * Route Planner: Place yard signs, from the tap or the sentence to a booked drop.
 *
 *   - Corners where a street comes out on a busier road or meets another, spaced from each other and from our own signs.
 *   - Each place's rules decide: the side that allows it, none where neither does, and never a booking where nobody knows.
 *   - A Keep out holds, a focus zone comes first, and no more are offered than the design has free.
 *   - Homes near the corners come from Jobs, are never one said no to, and are never within reach of a corner's photo.
 *   - Do it takes ids alone, checks everything again, and leaves one drop however often or at the same time it is pressed.
 *
 * It runs on the made-up town of support/route-planner-signs.php, with the app's own search.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-signs.php';

final class RoutePlannerSignFinderTest extends TestCase {

	const ANN    = ZDZ_Test_RpSigns::ANN;
	const BO     = ZDZ_Test_RpSigns::BO;
	const OWNER  = ZDZ_Test_RpSigns::OWNER;
	const OFFICE = ZDZ_Test_RpSigns::OFFICE;
	const DEVICE = ZDZ_Test_RpSigns::DEVICE;
	const PV     = ZDZ_Test_RpSigns::PV;
	const A      = ZDZ_Test_RpSigns::HOME_A;
	const B      = ZDZ_Test_RpSigns::HOME_B;
	const C      = ZDZ_Test_RpSigns::HOME_C;

	/* The town's four corners a search finds, best first. */
	const FOUR = array( 'Example Rd, just inside the entrance from Model Pkwy', 'Sample Way, just inside the entrance from Model Pkwy', 'Quarry Ln, just inside the entrance from Model Pkwy', 'Example Rd, at Second Ct' );

	protected function setUp(): void {
		ZDZ_Test_RpSigns::needs( $this, 'ZRP_Trailer', 'ZRP_Sign_Rules' );
		ZDZ_Test_RpSigns::open();
		ZDZ_Test_RpSigns::town();
		foreach ( array( 'EX', 'NT', 'ST' ) as $j ) {
			ZDZ_Test_RpSigns::rule( $j );
		}
	}
	protected function tearDown(): void {
		if ( isset( $GLOBALS['wpdb'] ) && $GLOBALS['wpdb'] instanceof ZDZ_Test_Rpl_DB ) {
			$this->assertSame( array(), ZDZ_Test_RpSigns::held(), 'no lock is kept after an answer' );
			ZDZ_Test_RpSigns::close();
		}
	}

	private function refused( $code, $status, $r ): WP_Error {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ), $r->get_error_message() );
		$this->assertNotSame( '', $r->get_error_message() );
		return $r;
	}

	private function find( array $params = array(), $uid = self::ANN ): array {
		$r = ZDZ_Test_RpSigns::find( $uid, $params );
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		return $r;
	}

	private function titles( array $r, $k = 'pins' ): array { return array_column( $r[ $k ], 'title' ); }
	private function reasons( array $card ): array { return array_column( $card['reasons'], 'text', 'k' ); }
	private function rows( $table ): array { return $GLOBALS['wpdb']->get_results( "SELECT * FROM wp_zrp_{$table} ORDER BY id", ARRAY_A ); }

	/* ── the corners ───────────────────────────────────────────────────────────── */

	public function test_corners_in_order_each_the_spacing_apart(): void {
		$r = $this->find();
		$this->assertSame( self::FOUR, $this->titles( $r ) );
		$this->assertSame( array( 1, 2, 3, 4 ), array_column( $r['pins'], 'n' ) );
		$this->assertSame( array( 'ready' ), array_values( array_unique( array_column( $r['pins'], 'state' ) ) ) );
		foreach ( $r['pins'] as $i => $p ) {
			foreach ( array_slice( $r['pins'], $i + 1 ) as $q ) {
				$this->assertGreaterThanOrEqual( 300, ZRP_Mkt::dist( $p['lat'], $p['lng'], $q['lat'], $q['lng'] ) );
			}
		}
		$c = $r['pins'][0];
		$this->assertSame( array( 'Example Rd & Model Pkwy', 'the west side', 'about 34 ft in from Model Pkwy', 220, 28, '4 weeks' ), array( $c['where'], $c['side'], $c['in'], $c['pass'], $c['days'], $c['stay'] ) );
		$at = ZDZ_Test_RpSigns::at( -7.5, 25.3 );
		$this->assertLessThan( 1, ZRP_Mkt::dist( $c['lat'], $c['lng'], $at[0], $at[1] ), 'past the busy road\'s own width, behind the kerb of its street' );
		$this->assertSame( array( 'homes', 'stop', 'fit', 'fresh' ), array_column( $c['reasons'], 'k' ) );
		$this->assertSame( 'About 220 homes drive past this corner.', $this->reasons( $c )['homes'] );
		$this->assertSame( 'Where Example Rd meets Second Ct: drivers slow to turn.', $this->reasons( $r['pins'][3] )['stop'] );
		$this->assertSame( array( 'Do it · Tue, Jan 6, 9 am · 4 signs', '2026-01-06', 9, 4 ), array( $r['drop']['button'], $r['drop']['day'], $r['drop']['at'], $r['drop']['ready'] ) );
		$this->assertStringContainsString( '40.0002', $c['street_view'] );
		$this->assertSame( array(), $r['notes'] );
		$this->assertSame( array(), $r['homes'] );
	}

	public function test_fewer_asked_the_next_ones_wait_as_spares(): void {
		$r = $this->find( array( 'count' => 1 ) );
		$this->assertSame( array( array( self::FOUR[0] ), array_slice( self::FOUR, 1, 3 ) ), array( $this->titles( $r ), $this->titles( $r, 'spares' ) ) );
		ZDZ_Test_Rpl::set( 'sign_spread_m', 1500 );
		$this->assertSame( array( self::FOUR[0], self::FOUR[2] ), $this->titles( ZDZ_Test_RpSigns::pick( $r['ask'] ) + array( 'spares' => array() ) + $r ) + $this->titles( ZDZ_Test_RpSigns::pick( $r['ask'] ), 'spares' ) + array( 1 => self::FOUR[2] ), 'fifteen hundred metres apart leaves two' );
	}

	public function test_a_break_in_the_line_is_no_corner(): void {
		$this->assertTrue( ZRP_Sign_Find::corner( array( 'at_entry' => true, 'cross' => '' ) ) );
		$this->assertTrue( ZRP_Sign_Find::corner( array( 'at_entry' => false, 'cross' => 'Sample Ave' ) ) );
		$this->assertFalse( ZRP_Sign_Find::corner( array( 'at_entry' => false, 'cross' => '' ) ) );
	}

	public function test_the_score_is_its_parts_by_their_weights(): void {
		$all = array( 'homes' => 1, 'stop' => 1, 'fit' => 1, 'fresh' => 1, 'schools' => 1 );
		$set = function ( $near ) { return array( 'near' => $near ); };
		$this->assertSame( 100, ZRP_Sign_Find::total( $all, $set( array() ) ) );
		$this->assertSame( 100, ZRP_Sign_Find::total( $all, $set( array( 'schools' ) ) ) );
		$this->assertSame( 89, ZRP_Sign_Find::total( array( 'schools' => 0 ) + $all, $set( array( 'schools' ) ) ), 'ten of ninety-five' );
		$this->assertSame( 94, ZRP_Sign_Find::total( $all + array( 'near' => 0 ), $set( array() ) ), 'near our work counts only when Jobs said' );
		ZDZ_Test_Rpl::filter( 'zrp_sign_weights', function () { return array_fill_keys( array( 'homes', 'stop', 'fit', 'fresh', 'schools', 'near' ), 0 ); } );
		$this->assertSame( 0, ZRP_Sign_Find::total( $all, $set( array() ) ) );
	}

	/* ── what each place's rules let ───────────────────────────────────────────── */

	public function test_the_side_whose_place_lets_it_is_taken(): void {
		$this->assertSame( array( 'the west side', 'ST' ), array( $this->find()['pins'][1]['side'], $this->find()['pins'][1]['rule']['jur'] ) );
		ZDZ_Test_RpSigns::rule( 'ST', array( 'corner' => 'not_allowed' ) );
		$r = $this->find();
		$this->assertSame( array( 'the east side', 'NT' ), array( $r['pins'][1]['side'], $r['pins'][1]['rule']['jur'] ) );
		$this->assertSame( array(), $r['notes'], 'nothing was left out' );
		ZDZ_Test_RpSigns::rule( 'NT', array( 'corner' => 'not_allowed' ) );
		$r = $this->find();
		$this->assertNotContains( self::FOUR[1], $this->titles( $r ) );
		$this->assertCount( 2, $r['notes'] );
		$this->assertStringStartsWith( 'Sampletown: its rules let no such sign stand on a public corner', $r['notes'][0] );
		$this->assertStringEndsWith( '. Its corners are left out.', $r['notes'][1] );
	}

	public function test_a_sign_bigger_than_a_places_limit_is_never_offered_there(): void {
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner_sq_ft' => 1.9 ) );
		ZDZ_Test_RpSigns::rule( 'ST', array( 'corner_sq_ft' => 2 ) );
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertSame( array( self::FOUR[1] ), $this->titles( $r ) );
		$this->assertSame( 'Sampletown allows up to 2 sq ft: this sign fits', $r['pins'][0]['fits'] );
		$this->assertContains( 'Exampleton allows up to 1.9 sq ft: this sign is too big there. Its corners are left out.', $r['notes'] );
		$r = $this->find( array( 'design' => 'yard' ) );
		$this->assertCount( 4, $r['pins'], 'one whose size nobody entered cannot be held against it' );
		$this->assertContains( 'The size of Small sign is not entered, so it could not be checked against a place\'s limit.', $r['notes'] );
	}

	public function test_not_clear_not_read_or_a_permit_is_shown_last_and_never_booked(): void {
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner' => 'allowed', 'permit' => 1 ) );
		ZDZ_Test_RpSigns::rule( 'ST', array( 'corner' => 'unclear' ) );
		$GLOBALS['wpdb']->elsewhere( "DELETE FROM wp_zrp_sign_rules WHERE jur = 'NT'" );
		$r = $this->find();
		$this->assertSame( array( 'unclear' ), array_values( array_unique( array_column( $r['pins'], 'state' ) ) ) );
		$this->assertSame( array( 0, 'Do it · Tue, Jan 6, 9 am · 0 signs' ), array( $r['drop']['ready'], $r['drop']['button'] ) );
		$this->assertStringContainsString( 'needs a permit', $r['pins'][0]['rule']['line'] );
		$e = $this->refused( 'not_bookable', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->assertStringStartsWith( 'The corner at Example Rd & Model Pkwy: Exampleton: a sign on a public corner needs a permit', $e->get_error_message() );
		$this->assertStringEndsWith( 'Tap Not this one on it, then Do it.', $e->get_error_message() );
		$this->assertSame( array(), $this->rows( 'placements' ) );

		ZDZ_Test_RpSigns::rule( 'ST' );
		$this->assertSame( array( self::FOUR[1], 'ready' ), array( $this->find()['pins'][0]['title'], $this->find()['pins'][0]['state'] ), 'one that can be booked comes first, whatever its score' );
	}

	public function test_a_place_being_read_waits_and_is_not_booked_meanwhile(): void {
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_sign_rules SET status = 'queued', person = NULL, ai = NULL WHERE jur = 'EX'" );
		$r = $this->find();
		$this->assertSame( 'unclear', $r['pins'][1]['state'], 'nothing reads it while reading is off' );
		$this->assertSame( array(), $r['waiting'] );
		$e = $this->refused( 'not_bookable', 409, ZDZ_Test_RpSigns::book( $r, array( 'pins' => array( $r['pins'][1]['id'] ) ) ) );
		$this->assertStringContainsString( 'not read yet', $e->get_error_message() );
	}

	public function test_a_places_days_cut_the_stay(): void {
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner_days' => 14 ) );
		$r = $this->find();
		$this->assertSame( array( 14, '2 weeks (the limit of Exampleton)', 28, '4 weeks' ), array( $r['pins'][0]['days'], $r['pins'][0]['stay'], $r['pins'][1]['days'], $r['pins'][1]['stay'] ) );
		$this->assertSame( '10 days', $this->find( array( 'days' => 10 ) )['pins'][0]['stay'], 'asked for less: nobody\'s limit' );
		$b = ZDZ_Test_RpSigns::book( $this->find( array( 'days' => 28 ) ) );
		$this->assertSame( array( '14', '28', '14', '14' ), array_column( $this->rows( 'signs' ), 'plan_days' ) );
		$this->assertSame( '2026-02-03 09:00:00', ZRP_Mkt::get( $b['item']['id'] )['plan_due'], 'the drop is over when its last sign is' );
	}

	public function test_a_street_whose_place_the_map_does_not_name_is_taken_as_settings_says_and_says_so(): void {
		$all  = $GLOBALS['zdz_test_filters']['zdz_register_capabilities'];
		$mute = function ( $x ) use ( $all ) {
			$v    = $all( $x );
			$read = $v['doorhangers.area_roads']['callback'];
			$v['doorhangers.area_roads']['callback'] = function ( $a ) use ( $read ) {
				$r = $read( $a );
				foreach ( $r['segments'] as $i => $s ) {
					$r['segments'][ $i ]['left_jurisdiction'] = '';
					$r['segments'][ $i ]['right_jurisdiction'] = '';
				}
				return $r;
			};
			return $v;
		};
		ZDZ_Test_Rpl::filter( 'zdz_register_capabilities', $mute );
		ZDZ_Capabilities::flush();
		$r = $this->find();
		$this->assertSame( array( 'unclear', false ), array( $r['pins'][0]['state'], $r['pins'][0]['rule']['assumed'] ), 'nobody\'s rules: never booked' );
		ZDZ_Test_Rpl::set( 'rules_default_place', 'EX' );
		$r = $this->find();
		$this->assertSame( array( 'ready', true ), array( $r['pins'][0]['state'], $r['pins'][0]['rule']['assumed'] ) );
		$this->assertStringContainsString( 'It is taken to be in Exampleton, as Settings says: make sure.', $this->reasons( $r['pins'][0] )['place'] );
	}

	/* ── zones ─────────────────────────────────────────────────────────────────── */

	public function test_a_keep_out_holds_and_a_focus_zone_comes_first(): void {
		ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'keepout', 'name' => 'Old mill', 'poly' => ZDZ_Test_RpSigns::ring( 100, 0, 30 ) ) );
		ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'focus', 'name' => 'Quarry', 'poly' => ZDZ_Test_RpSigns::ring( 200, 2600, 30 ) ) );
		$r = $this->find();
		$this->assertNotContains( self::FOUR[0], $this->titles( $r ) );
		$this->assertSame( self::FOUR[2], $r['pins'][0]['title'] );
		$this->assertSame( 'In Quarry, one of your focus zones.', $this->reasons( $r['pins'][0] )['zone'] );
		$this->assertSame( array( 'name' => 'Quarry', 'team' => false ), array_diff_key( $r['pins'][0]['zone'], array( 'id' => 1 ) ) );
		$this->assertContains( 'Corners inside a Keep out zone were left out: Old mill.', $r['notes'] );
		$this->assertStringContainsString( '· focus zones ·', $r['says'] );
		$this->assertCount( 2, $r['zones'], 'both are drawn on the map' );
		$this->assertContains( self::FOUR[0], $this->titles( $this->find( array(), self::BO ) ), 'someone else\'s own Keep out is theirs' );
	}

	public function test_a_search_of_one_zone_stays_inside_it(): void {
		$z = ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'focus', 'name' => 'Sample end', 'poly' => ZDZ_Test_RpSigns::ring( 250, 1000, 100 ) ) );
		$r = $this->find( array( 'where' => 'zone:' . $z['id'] ) );
		$this->assertSame( array( self::FOUR[1] ), $this->titles( $r ) );
		$this->assertStringContainsString( 'Sample end zone', $r['says'] );
		$this->assertSame( 'zone', ZRP_Sign_Find::last( self::ANN )['where']['kind'], 'and the big button goes there next time' );

		$small = ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'focus', 'name' => 'Nowhere', 'poly' => ZDZ_Test_RpSigns::ring( 100, 500, 300 ) ) );
		$n     = $this->find( array( 'where' => 'zone:' . $small['id'] ) );
		$this->assertSame( array( array(), 'No corner inside Nowhere has 40 or more homes passing on a side its place lets a sign stand on.' ), array( $n['pins'], end( $n['notes'] ) ) );

		ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_update', array( 'id' => $z['id'], 'kind' => 'keepout' ) );
		$this->refused( 'zone', 409, ZDZ_Test_RpSigns::pick( $r['ask'] ) );
		ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_delete', array( 'id' => $z['id'] ) );
		$this->refused( 'zone', 404, ZDZ_Test_RpSigns::pick( $r['ask'] ) );
		$this->refused( 'zone', 404, ZDZ_Test_RpSigns::find( self::ANN, array( 'where' => 'zone:' . $z['id'] ) ) );
		$this->assertSame( 'Nowhere', ZRP_Sign_Find::last( self::ANN )['where']['text'] );
		ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_delete', array( 'id' => $small['id'] ) );
		$this->assertSame( '', ZRP_Sign_Find::last( self::ANN )['where']['kind'], 'a zone that went is not searched again' );
	}

	/* ── our own signs, and what went on lately ────────────────────────────────── */

	public function test_corners_by_our_own_signs_are_left_out_and_one_there_lately_counts_less(): void {
		$free = $this->find()['pins'][1]['score'];
		ZDZ_Test_RpSigns::drop( self::BO, array( array( 0, 100 ), array( 0, 500 ) ) );
		ZDZ_Test_RpSigns::pins( self::BO, array( array( 2600, 200 ) ) );
		$back = ZDZ_Test_RpSigns::drop( self::BO, array( array( 1000, 350 ) ) );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET state = 'back' WHERE placement_id = {$back}" );
		$r = $this->find();
		$this->assertSame( array( self::FOUR[1] ), $this->titles( $r ), 'two stand on Example Rd, one is booked by Quarry Ln' );
		$this->assertContains( 'Corners within 0.2 mi of a sign of ours, standing or booked, were left out.', $r['notes'] );
		$this->assertSame( 'A sign of ours stood within 0.2 mi of here in the last 30 days.', $this->reasons( $r['pins'][0] )['fresh'] );
		$this->assertSame( array( 0.0, true ), array( $r['pins'][0]['parts']['fresh'], $r['pins'][0]['score'] < $free ) );
	}

	public function test_door_hangers_on_the_street_lately_count_half(): void {
		$row = function ( $day ) { return array( array( 'street' => 'Example Rd', 'date' => $day, 'status' => 'done' ) ); };
		ZDZ_Test_RpSigns::town( array(), $row( '2025-12-30' ) );
		$r = $this->find();
		$c = array_column( $r['pins'], null, 'title' )[ self::FOUR[0] ];
		$this->assertSame( array( 0.5, 'Door hangers went on Example Rd on Tue, Dec 30.' ), array( $c['parts']['fresh'], $this->reasons( $c )['fresh'] ) );
		$this->assertSame( self::FOUR[1], $r['pins'][0]['title'], 'enough to put Sample Way before it' );
		ZDZ_Test_RpSigns::town( array(), $row( '2025-12-21' ) );
		$this->assertSame( 1.0, $this->find()['pins'][0]['parts']['fresh'], 'fifteen days ago is long enough' );
	}

	public function test_no_more_are_offered_than_the_design_has_free(): void {
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertSame( array( 3, 1 ), array( count( $r['pins'] ), count( $r['spares'] ) ) );
		$this->assertContains( '6 signs asked for; Corner sign: 3 free.', $r['notes'] );
		$this->assertSame( array( 'asked' => 6, 'owned' => 3, 'out' => 0, 'missing' => 0, 'planned' => 0, 'free' => 3 ), $r['stock'] );
		ZDZ_Test_RpSigns::drop( self::ANN, array( array( 3500, 3000 ), array( 3500, 3500 ) ), array( 'design' => 'corner' ) );
		ZDZ_Test_RpSigns::pins( self::ANN, array( array( 3500, 4000 ) ) );
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertSame( array( array(), 3 ), array( $r['pins'], count( $r['spares'] ) ) );
		$this->assertSame( array( '6 signs asked for; Corner sign: 0 free (2 out, 1 booked).' ), $r['notes'] );
		$this->assertNull( $this->find( array( 'design' => 'yard' ) )['stock'], 'a design with no count has no limit' );
	}

	/* ── near our work ─────────────────────────────────────────────────────────── */

	public function test_homes_finished_near_a_corner_count_when_jobs_says(): void {
		$this->assertArrayNotHasKey( 'near', $this->find()['pins'][0]['parts'], 'Jobs does not say' );
		ZDZ_Test_RpSigns::jobs();
		ZDZ_Test_RpSigns::$counts = function ( $lat, $lng ) { return $lng > -89.98 ? 3 : ( $lng > -89.99 ? 1 : 0 ); };
		ZDZ_Test_RpSigns::$asked  = array();
		$r = $this->find();
		$this->assertSame( array( 1.0, 0.333, 0.0 ), array( $r['pins'][1]['parts']['near'], $r['pins'][2]['parts']['near'], $r['pins'][0]['parts']['near'] ) );
		$this->assertSame( self::FOUR[2], $r['pins'][1]['title'], 'three homes lift it over Sample Way' );
		$this->assertSame( 'We finished 3 homes within about 0.2 mi of here in the last 90 days.', $this->reasons( $r['pins'][1] )['near'] );
		$this->assertStringStartsWith( 'We finished 1 home within', $this->reasons( $r['pins'][2] )['near'] );
		$this->assertArrayNotHasKey( 'near', $this->reasons( $r['pins'][0] ) );
		ZDZ_Test_RpSigns::pick( $r['ask'] );
		$this->assertCount( 1, ZDZ_Test_RpSigns::$asked['counts'], 'asked once for a search, picked again or not' );
		foreach ( ZDZ_Test_RpSigns::$asked['counts'][0]['points'] as $p ) {
			$this->assertTrue( abs( $p['lat'] - 40.0 ) < 0.01, 'the corners it found and no other point' );
		}
	}

	/* ── customers' homes ──────────────────────────────────────────────────────── */

	public function test_homes_near_the_corners_are_offered_to_ask(): void {
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ), ZDZ_Test_RpSigns::home( self::B, 1200, 30, '2025-12-20', array( 'street' => '' ) ), ZDZ_Test_RpSigns::home( self::C, 1600, 30 ) );
		$r = $this->find();
		$this->assertSame( array( 'h' . self::A, 'h' . self::B ), array_column( $r['homes'], 'id' ), 'the third is six hundred metres from a corner' );
		$h = $r['homes'][0];
		$this->assertSame( array( self::A, 'Near Sample Ave', 'finished in November', 'Ask the homeowner first', 'ask', 14, '2 weeks (at a home)' ), array( $h['project'], $h['title'], $h['finished'], $h['ask'], $h['state'], $h['days'], $h['stay'] ) );
		$this->assertSame( 'About 517 ft from the corner at Example Rd & Model Pkwy.', $h['near'] );
		$this->assertSame( 'A customer\'s home', $r['homes'][1]['title'] );
		$this->assertStringStartsWith( 'Exampleton, on private ground with the owner\'s OK', $h['rule']['line'] );
		$this->assertSame( 'Do it · Tue, Jan 6, 9 am · 4 signs + 2 homes to ask', $r['drop']['button'] );
		$sent = end( ZDZ_Test_RpSigns::$asked[ ZRP_Sign_Homes::VERB ] );
		$this->assertSame( array( 'homes', 4, 250, self::ANN ), array( $sent['mode'], count( $sent['points'] ), $sent['m'], $sent['user_id'] ), 'asked at the corners, for this person' );
		$this->assertStringNotContainsString( self::A, wp_json_encode( $r['pins'] ) );
	}

	public function test_homes_are_looked_for_as_far_as_the_business_says_and_jobs_looks(): void {
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 380, 30 ), ZDZ_Test_RpSigns::home( self::B, 1450, 30 ) );
		$this->assertSame( array(), $this->find()['homes'] );
		ZDZ_Test_Rpl::filter( 'zrp_sign_metres', function ( $m ) { return array( 'home_near' => 900 ) + $m; } );
		$r = $this->find();
		$this->assertSame( array( array( 'h' . self::A ), array() ), array( array_column( $r['homes'], 'id' ), $r['notes'] ), 'four hundred metres, and never no answer at all' );
		$this->assertSame( 400, end( ZDZ_Test_RpSigns::$asked[ ZRP_Sign_Homes::VERB ] )['m'] );
	}

	public function test_homes_that_are_not_offered(): void {
		$one  = function ( $east, $north, $id = self::A ) {
			ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( $id, $east, $north ) );
			return count( $this->find()['homes'] );
		};
		$this->assertSame( array( 1, 0, 1, 0 ), array( $one( 150, 30 ), $one( 60, 30 ), $one( 80, 30 ), $one( 260, 30 ) ), '75 metres from every corner, 250 from the nearest' );
		$this->assertSame( 0, $one( 0, 480 ), 'and from the corner at Second Ct as well' );

		ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'keepout', 'name' => 'Not here', 'poly' => ZDZ_Test_RpSigns::ring( 100, 200, 30 ) ) );
		$this->assertSame( 0, $one( 150, 30 ), 'inside a Keep out' );
		$GLOBALS['wpdb']->elsewhere( 'DELETE FROM wp_zrp_zones' );
		ZRP_Zones::flush();

		$id = ZDZ_Test_RpSigns::pins( self::BO, array( array( 150, 0, 'home' => self::B ) ), array( 'design' => 'yard' ) );
		ZDZ_Test_Rpl::set( 'sign_spread_m', 100 );
		$this->assertSame( 0, $one( 150, 30 ), 'a sign of ours is booked beside it' );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_signs SET state = 'undone', plan_ok = 'no' WHERE placement_id = {$id}" );
		$this->assertSame( 0, $one( 150, 20 ), 'twenty metres from a home that said no' );
		$this->assertSame( 1, $one( 150, 30 ), 'thirty is another house' );
		$this->assertSame( 0, $one( 1200, 30, self::B ), 'the same Project somewhere else' );

		ZDZ_Test_RpSigns::rule( 'EX', array( 'home' => 'not_allowed' ) );
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$r = $this->find();
		$this->assertSame( array(), $r['homes'] );
		$this->assertStringContainsString( 'Exampleton, on private ground with the owner\'s OK: its rules let none stand there', implode( ' ', $r['notes'] ) );
		ZDZ_Test_RpSigns::rule( 'EX', array( 'home' => 'allowed', 'home_sq_ft' => 1 ) );
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertContains( 'Exampleton allows up to 1 sq ft: this sign is too big there. Its customers\' homes are left out.', $r['notes'] );
	}

	public function test_at_most_three_homes_that_keep_their_own_spacing_within_the_signs_left(): void {
		$ids = array( self::A, self::B, self::C, '01J8ZQ4T7M0000000000000004', '01J8ZQ4T7M0000000000000005' );
		ZDZ_Test_RpSigns::$homes = array(
			ZDZ_Test_RpSigns::home( $ids[0], 100, 30, '2025-10-01' ),
			ZDZ_Test_RpSigns::home( $ids[1], 130, 30, '2025-12-01' ),     // newer, thirty metres on: this one
			ZDZ_Test_RpSigns::home( $ids[2], 1100, 30 ),
			ZDZ_Test_RpSigns::home( $ids[3], 2700, 30 ),
			ZDZ_Test_RpSigns::home( $ids[4], -200, 420 ),
		);
		ZDZ_Test_RpSigns::$cut = true;
		$r = $this->find();
		$this->assertSame( array( 'h' . $ids[1], 'h' . $ids[2], 'h' . $ids[3] ), array_column( $r['homes'], 'id' ), 'by the corner they are near, the newest finished first' );
		$this->assertContains( 'Many customers\' homes are near these corners: only the 5 finished most recently were looked at.', $r['notes'] );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['owned'] = 5;
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertSame( array( 4, 1 ), array( count( $r['pins'] ), count( $r['homes'] ) ) );
		$this->assertContains( '2 customers\' homes were left out: there are no more signs free for them.', $r['notes'] );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['owned'] = 4;
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->assertSame( array(), $r['homes'] );
		$this->assertContains( 'No Corner sign is free for the customers\' homes near these corners.', $r['notes'] );
	}

	public function test_without_jobs_or_when_the_answers_cannot_be_read_no_home_is_offered(): void {
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$GLOBALS['wpdb']->fail   = "/plan_ok = 'no'/";
		$r = $this->find();
		$this->assertSame( array( array(), array( 'Customers\' homes could not be read just now.' ) ), array( $r['homes'], $r['notes'] ) );
		$GLOBALS['wpdb']->fail = '';
		ZDZ_Test_RpSigns::town( array( ZRP_Sign_Homes::VERB ) );
		$r = $this->find();
		$this->assertSame( array( array(), array() ), array( $r['homes'], $r['notes'] ), 'a site without Jobs is not told of it' );
	}

	/* ── what was asked ────────────────────────────────────────────────────────── */

	public function test_a_sentence_says_how_many_where_how_long_and_which(): void {
		$ask = function ( $text ) {
			$r = ZDZ_Test_RpSigns::call( 'ZRP_Sign_Find', 'rest_ask', array( 'text' => $text ) );
			$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
			return $r;
		};
		$r = $ask( 'Place four corner signs in Exampleton for two weeks' );
		$this->assertSame( array( 'signs', 4, 'corner', 14, array( 'kind' => 'place', 'text' => 'Exampleton' ), '4 signs · Exampleton · 2 weeks · Corner sign' ), array( $r['route'], $r['set']['count'], $r['set']['design'], $r['set']['days'], $r['set']['where'], $r['says'] ) );
		$this->assertArrayHasKey( 'EX', $r['rules'] );
		$r = $ask( 'yard signs tomorrow' );
		$this->assertSame( array( 4, 'corner' ), array( $r['set']['count'], $r['set']['design'] ), 'what is not said stays as it was last time' );
		$this->assertNotSame( '', $r['from'] );
		$r = $ask( 'forty yard signs near parks' );
		$this->assertStringContainsString( 'Heard parks.', implode( ' ', $r['notes'] ) );

		ZDZ_Test_Rpl::be( self::ANN );
		$t = ZDZ_Test_RpSigns::call( 'ZRP_Trailer', 'rest_ask', array( 'text' => 'Place two yard signs for a week' ) );
		$this->assertSame( array( 'signs', 2, 7 ), array( $t['route'], $t['set']['count'], $t['set']['days'] ), 'the front\'s one sentence box leads here too' );
	}

	public function test_a_design_is_named_by_its_words_or_a_brand_it_has_alone(): void {
		$said = array( 'ZRP_Sign_Find', 'design_said' );
		$this->assertSame( array( 'corner', 'yard', '', '' ), array_map( $said, array( 'Six corner signs', 'a small sign or two', 'six yard signs', 'signs at the corner' ) ) );
		$this->assertSame( 'corner', $said( 'example co signs' ) );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['yard']['brand'] = 'Example Co';
		$this->assertSame( '', $said( 'example co signs' ), 'two of them are that brand\'s' );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['yard']['name'] = 'Yard sign';
		$this->assertSame( '', $said( 'six yard signs' ) );
	}

	public function test_a_brands_own_word_names_its_design_when_it_is_said_of_signs(): void {
		$said = array( 'ZRP_Sign_Find', 'design_said' );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['brand'] = 'Model Lamps';
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['yard']['brand']   = 'Sample Lamps Co';
		$this->assertSame( array( 'corner', 'yard', 'yard', 'yard' ), array_map( $said, array( 'six Model signs', 'the Sample yard signs', 'Put out the Sample ones near schools', 'four sample lamps signs' ) ) );
		$this->assertSame( array( '', '', '', '' ), array_map( $said, array( 'six lamp signs', 'signs near Sample Ave', 'six signs on Model Pkwy for two weeks', 'Model signs and Sample signs' ) ), 'both have it; a street; a road; both are named' );
		$GLOBALS['zdz_test_options']['zrp_sign_designs']['corner']['brand'] = '';
		$this->assertSame( array( '', 'yard' ), array_map( $said, array( 'six Model signs', 'the Sample signs' ) ) );
	}

	public function test_a_chip_says_exactly_what_it_says(): void {
		$ask = function ( array $p ) { return ZDZ_Test_RpSigns::call( 'ZRP_Sign_Find', 'rest_ask', $p ); };
		$this->assertSame( array( 15, 1 ), array( $ask( array( 'count' => 99 ) )['set']['count'], $ask( array( 'count' => -3 ) )['set']['count'] ) );
		$this->assertSame( array( 28, 1 ), array( $ask( array( 'days' => 99 ) )['set']['days'], $ask( array( 'days' => 0 ) )['set']['days'] ) );
		$this->refused( 'design', 400, $ask( array( 'design' => 'none' ) ) );
		$this->assertSame( array( 'kind' => 'zip', 'text' => '00001' ), $ask( array( 'where' => '00001 Testville' ) )['set']['where'] );
		$this->assertSame( array( 'kind' => 'zip', 'text' => '00001' ), $ask( array( 'where' => '4100 Example Dr 00001' ) )['set']['where'], 'an address is not kept: its ZIP' );
		$this->refused( 'where', 400, $ask( array( 'where' => '4100 Example Dr' ) ) );
		$this->assertSame( array( 'kind' => '', 'text' => '' ), $ask( array( 'where' => '' ) )['set']['where'] );
		$this->assertSame( array( array( 'schools' ), array() ), array( $ask( array( 'near' => array( 'schools', 'parks' ) ) )['set']['near'], $ask( array( 'near' => array( 'parks' ) ) )['set']['near'] ) );
		$this->assertStringNotContainsString( 'Example Dr', wp_json_encode( $GLOBALS['zdz_test_user_meta'][ self::ANN ] ) . wp_json_encode( $GLOBALS['zdz_test_transients'] ) );
	}

	public function test_near_schools_counts_only_when_it_was_asked(): void {
		ZDZ_Test_RpSigns::$schools = array( array( 'Example Elementary', 2600, 200 ) );
		$r = $this->find();
		$this->assertNotContains( 'schools', array_column( $r['pins'][2]['reasons'], 'k' ) );
		$r = $this->find( array( 'near' => array( 'schools' ) ) );
		$c = array_column( $r['pins'], null, 'title' )[ self::FOUR[2] ];
		$this->assertGreaterThan( 0, $c['parts']['schools'] );
		$this->assertSame( 'Example Elementary is 0.1 mi from here.', $this->reasons( $c )['schools'] );
		$this->assertStringContainsString( ' · near schools · ', $r['says'] );
		$said = ZDZ_Test_RpSigns::call( 'ZRP_Sign_Find', 'rest_ask', array( 'text' => 'yard signs, not near schools' ) );
		$this->assertSame( array(), $said['set']['near'] );

		$GLOBALS['zdz_test_transients'] = array();   // a school map asked afresh, which does not answer
		ZDZ_Outbound::$transport        = function () { return new WP_Error( 'http', 'no answer' ); };
		$down                           = 'The school map did not answer: schools were not checked here.';
		$this->assertSame( array( false, true ), array( in_array( $down, $this->find( array( 'near' => array() ) )['notes'], true ), in_array( $down, $this->find( array( 'near' => array( 'schools' ) ) )['notes'], true ) ), 'said only to a search that asked for schools' );

		unset( $GLOBALS['zdz_test_options']['zrp_school_layer'] );
		if ( '' === ZRP_Schools::source() ) {   // a site with Doorhangers may ask the open map
			$r = ZDZ_Test_RpSigns::call( 'ZRP_Sign_Find', 'rest_ask', array( 'near' => array( 'schools' ) ) );
			$this->assertSame( array( array(), array( 'No school map is set for this site, so schools are not part of this search.' ) ), array( $r['set']['near'], $r['notes'] ) );
		}
	}

	public function test_the_day_is_the_one_asked_or_tomorrow(): void {
		$this->assertSame( 'Do it · Fri, Jan 9, 9 am · 4 signs', $this->find( array( 'from' => '2026-01-09' ) )['drop']['button'] );
		$this->assertSame( 'Do it · today 5 pm · 4 signs', $this->find( array( 'from' => '2026-01-05' ) )['drop']['button'] );
		$this->assertSame( '2026-01-06', $this->find( array( 'from' => '2026-02-05' ) )['drop']['day'], 'a month on is no day to book' );
	}

	public function test_the_days_to_pick_from_come_in_the_sites_own_words(): void {
		$days = $this->find()['drop']['days'];   // at 4 in the afternoon
		$this->assertSame( array( 'day' => '2026-01-05', 'label' => 'Today', 'when' => 'today 5 pm' ), $days[0] );
		$this->assertSame( array( 'day' => '2026-01-06', 'label' => 'Tomorrow', 'when' => 'Tue, Jan 6, 9 am' ), $days[1] );
		$this->assertSame( array( 'day' => '2026-01-12', 'label' => 'Mon, Jan 12', 'when' => 'Mon, Jan 12, 9 am' ), $days[7] );
		$this->assertCount( 8, $days );
		ZRP_Mkt::$now = gmmktime( 17, 0, 0, 1, 5, 2026 );
		$late = $this->find()['drop']['days'];
		$this->assertSame( array( 7, 'Tomorrow' ), array( count( $late ), $late[0]['label'] ), 'too late to place any today' );
	}

	public function test_a_zone_the_big_button_names_is_renamed_or_removed_there_too(): void {
		$z = ZDZ_Test_RpSigns::zone( self::ANN, array( 'name' => 'Quarry', 'poly' => ZDZ_Test_RpSigns::ring( 200, 2600, 30 ) ) );
		$this->find( array( 'where' => 'zone:' . $z['id'] ) );
		$r = ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_update', array( 'id' => $z['id'], 'name' => 'Mill Hill' ) );
		$this->assertSame( '6 signs · Mill Hill zone · 4 weeks · Small sign', $r['yard'] );
		$this->assertIsString( $r['says'], 'the trailer\'s own words come beside them' );
		$r = ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_delete', array( 'id' => $z['id'] ) );
		$this->assertSame( '6 signs · 4 weeks · Small sign', $r['yard'] );
		$this->assertSame( '6 signs · Mill Hill zone · 4 weeks · Small sign', ZDZ_Test_RpSigns::call( 'ZRP_Zones', 'rest_undo', array( 'id' => $z['id'] ) )['yard'] );
	}

	public function test_the_front_is_told_what_the_big_button_runs(): void {
		$b = ZRP_Sign_Find::boot( self::ANN );
		$this->assertSame( array( 1, 1, '6 signs · 4 weeks · Small sign' ), array( $b['on'], $b['ready'], $b['says'] ) );
		$this->assertSame( array( $b['says'], '' ), array( ZRP_Sign_Find::front_says( self::ANN ), ZRP_Sign_Find::front_says( self::PV ) ), 'the same words after a zone was changed' );
		$this->assertSame( array( array( 'key' => 'corner', 'name' => 'Corner sign', 'free' => 3 ), array( 'key' => 'yard', 'name' => 'Small sign', 'free' => null ) ), $b['designs'] );
		$this->assertContains( self::OFFICE, array_column( $b['people'], 'id' ), 'sales book for others' );
		$this->find( array( 'count' => 2, 'days' => 7, 'design' => 'corner', 'where' => 'Exampleton' ) );
		$this->assertSame( '2 signs · Exampleton · 1 week · Corner sign', ZRP_Sign_Find::boot( self::ANN )['says'] );
		$this->assertSame( '6 signs · 4 weeks · Small sign', ZRP_Sign_Find::boot( self::OWNER )['says'], 'each person\'s own' );
		foreach ( array( self::DEVICE, self::PV, 0 ) as $u ) {
			$this->assertSame( array( 'on' => 0 ), ZRP_Sign_Find::boot( $u ) );
			$this->assertFalse( ZRP_Sign_Find::front_offers( false, $u ) );
		}
		$this->assertTrue( ZRP_Sign_Find::front_offers( false, self::ANN ) );
		$this->assertTrue( ZRP_Sign_Find::front_offers( true, self::DEVICE ), 'what another part offers stays' );
	}

	public function test_a_business_with_no_yard_sign_on_its_list_has_no_finder(): void {
		$r = $this->find();
		$GLOBALS['zdz_test_options']['zrp_sign_designs'] = array( 'old' => array( 'name' => 'Old sign', 'active' => 0 ) );
		$this->assertSame( array( 'on' => 0 ), ZRP_Sign_Find::boot( self::ANN ) );
		$this->assertFalse( ZRP_Sign_Find::front_offers( false, self::ANN ) );
		$this->refused( 'no_designs', 409, ZDZ_Test_RpSigns::find( self::ANN ) );
		$this->refused( 'design', 409, ZDZ_Test_RpSigns::pick( $r['ask'] ) );
		$this->refused( 'design', 409, ZDZ_Test_RpSigns::book( $r ) );
	}

	public function test_a_search_is_its_makers_alone(): void {
		$r = $this->find();
		ZDZ_Test_Rpl::be( self::BO );
		$this->refused( 'gone', 410, ZDZ_Test_RpSigns::pick( $r['ask'] ) );
		$this->refused( 'gone', 410, ZDZ_Test_RpSigns::book( $r ) );
		$this->refused( 'gone', 410, ZDZ_Test_RpSigns::pick( '' ) );
		$this->refused( 'gone', 410, ZDZ_Test_RpSigns::pick( array( 'x' ) ) );
		$this->refused( 'gone', 410, ZDZ_Test_RpSigns::call( 'ZRP_Trailer', 'rest_pick', array( 'ask' => $r['ask'] ) ) );
	}

	public function test_a_road_map_that_does_not_answer(): void {
		ZDZ_Test_Rpl::be( self::ANN );
		$a = ZDZ_Test_RpSigns::call( 'ZRP_Sign_Find', 'rest_ask' );
		$this->refused( 'map_down', 502, ZDZ_Test_RpSigns::pick( $a['ask'] ) );
		ZDZ_Test_RpSigns::call( 'ZRP_Trailer', 'rest_area', array( 'ask' => $a['ask'], 'key' => $a['areas'][0]['key'] ) );
		$r = ZDZ_Test_RpSigns::pick( $a['ask'] );
		$this->assertCount( 3, $r['pins'] );
		$this->assertContains( 'The road map did not answer for Quarry End.', $r['notes'] );
		ZDZ_Test_RpSigns::town( array( ZRP_Plan::rank_verb() ) );
		$e = $this->refused( 'no_ranker', 503, ZDZ_Test_RpSigns::find( self::ANN ) );
		$this->assertStringNotContainsStringIgnoringCase( 'trailer', $e->get_error_message() );
	}

	/* ── Do it ─────────────────────────────────────────────────────────────────── */

	public function test_do_it_books_one_drop_with_a_pin_for_each(): void {
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$r = $this->find( array( 'count' => 2 ) );
		$b = ZDZ_Test_RpSigns::book( $r, array( 'client' => 'press000001' ) );
		$this->assertIsArray( $b, is_wp_error( $b ) ? $b->get_error_message() : '' );
		$this->assertSame( 'Booked: 3 signs, 1 of them at a customer\'s home (ask first), Tue, Jan 6, 9 am.', $b['line'] );
		$p = $this->rows( 'placements' )[0];
		$this->assertSame( array( 'signs', 'planned', '8', '8', '2026-01-06 09:00:00', '2026-02-03 09:00:00', 'Example Rd & Model Pkwy +2 more', 'EX', 'Exampleton', 'yard', 'Rug cleaning', null ), array( $p['kind'], $p['state'], $p['user_id'], $p['booked_by'], $p['plan_at'], $p['plan_due'], $p['plan_where'], $p['plan_jur'], $p['plan_city'], $p['design'], $p['promoting'], $p['lat'] ) );
		$s = $this->rows( 'signs' );
		$this->assertSame( array( '1', '2', '3' ), array_column( $s, 'n' ) );
		$this->assertSame( array( '', '', 'home' ), array_column( $s, 'plan_kind' ) );
		$this->assertSame( array( self::A, self::A, ZRP_Sign_Homes::key( 'p:' . self::A ), '1', 'pin', '14', '' ), array( $s[2]['plan_project'], $s[2]['home_project'], $s[2]['plan_home'], $s[2]['at_home'], $s[2]['home_by'], $s[2]['plan_days'], $s[2]['plan_ok'] ) );
		$this->assertSame( array( null, null ), array( $s[0]['lat'], $s[0]['placed_at'] ), 'nothing stands anywhere yet' );
		$this->assertSame( 'coming', $b['item']['section'] );
		$this->assertStringContainsString( '3 signs · ask 1 homeowner first', $b['item']['line'] );
		$this->assertSame( 'yard', get_user_meta( self::ANN, ZRP_Signs::META_LAST, true ) );
		$this->assertContains( 'booked hand 8 0 0', ZDZ_Test_Rpl::history( $b['item']['id'] ) );

		$again = ZDZ_Test_RpSigns::book( $r, array( 'client' => 'press000001' ) );
		$this->assertSame( array( $b['item']['id'], '' ), array( $again['item']['id'], $again['line'] ), 'the same press sent twice is one drop' );
		$this->assertCount( 1, $this->rows( 'placements' ) );
		$this->refused( 'covered', 409, ZDZ_Test_RpSigns::book( $r, array( 'client' => 'press000002' ) ) );
	}

	public function test_do_it_takes_ids_of_this_search_and_nothing_else(): void {
		$r = $this->find();
		foreach ( array( array( 'a0-99' ), array( array( 'lat' => 1 ) ), array( 5 ), array(), 'a0-11', null ) as $pins ) {
			$this->refused( 'no_pin', 400, ZDZ_Test_RpSigns::book( $r, array( 'pins' => $pins ) ) );
		}
		$b = ZDZ_Test_RpSigns::book( $r, array( 'pins' => array( $r['pins'][1]['id'], $r['pins'][1]['id'] ), 'lat' => 1, 'days' => 99 ) );
		$this->assertCount( 1, $this->rows( 'signs' ), 'one id twice is one pin' );
		$this->assertSame( array( '28', 'Sample Way & Model Pkwy' ), array( $this->rows( 'signs' )[0]['plan_days'], $this->rows( 'signs' )[0]['plan_where'] ) );
		$this->assertSame( 'Booked: 1 sign, Tue, Jan 6, 9 am.', $b['line'] );
	}

	public function test_another_day_and_someone_else(): void {
		$r = $this->find( array(), self::OFFICE );
		$this->refused( 'day', 400, ZDZ_Test_RpSigns::book( $r, array( 'day' => '2026-01-20' ) ) );
		$this->refused( 'no_log', 403, ZDZ_Test_RpSigns::book( $r, array( 'for' => self::DEVICE ) ) );
		$this->refused( 'no_log', 403, ZDZ_Test_RpSigns::book( $r, array( 'for' => self::PV ) ) );
		$b = ZDZ_Test_RpSigns::book( $r, array( 'day' => '2026-01-08', 'for' => self::ANN ) );
		$this->assertSame( 'Booked for AE: 4 signs, Thu, Jan 8, 9 am.', $b['line'] );
		$p = $this->rows( 'placements' )[0];
		$this->assertSame( array( (string) self::ANN, (string) self::OFFICE, '2026-01-08 09:00:00' ), array( $p['user_id'], $p['booked_by'], $p['plan_at'] ) );
		$this->assertSame( array( (string) self::ANN ), array_values( array_unique( array_column( $this->rows( 'signs' ), 'user_id' ) ) ) );
		$this->assertSame( '', get_user_meta( self::ANN, ZRP_Signs::META_LAST, true ), 'what someone else booked for her is not her last' );

		ZDZ_Test_RpSigns::open();
		ZDZ_Test_RpSigns::town();
		ZDZ_Test_RpSigns::rule( 'EX' );
		$r = $this->find( array(), ZDZ_Test_RpSigns::TECH );
		$this->refused( 'not_for_others', 403, ZDZ_Test_RpSigns::book( $r, array( 'for' => self::ANN, 'pins' => array( $r['pins'][0]['id'] ) ) ) );
		$this->assertSame( array(), $r['people'] );
	}

	public function test_a_time_that_has_passed_is_not_booked(): void {
		$r = $this->find( array( 'from' => '2026-01-05' ) );
		ZDZ_Test_Rpl::later( 3600 );
		$this->refused( 'past', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->refused( 'day', 400, ZDZ_Test_RpSigns::book( $r, array( 'day' => '2026-01-05' ) ) );
		$this->assertIsArray( ZDZ_Test_RpSigns::book( $r, array( 'day' => '2026-01-06' ) ) );
	}

	public function test_everything_is_checked_again_at_do_it(): void {
		$r   = $this->find();
		$one = array( 'pins' => array( $r['pins'][0]['id'] ) );
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner' => 'not_allowed' ) );
		$this->refused( 'not_bookable', 409, ZDZ_Test_RpSigns::book( $r, $one ) );
		ZDZ_Test_RpSigns::rule( 'EX' );

		$c = $this->find( array( 'design' => 'corner' ) );
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner_sq_ft' => 1 ) );
		$this->refused( 'too_big', 409, ZDZ_Test_RpSigns::book( $c, array( 'pins' => array( $c['pins'][0]['id'] ) ) ) );
		ZDZ_Test_RpSigns::rule( 'EX', array( 'corner_sq_ft' => 9, 'corner_days' => 5 ) );

		ZDZ_Test_RpSigns::zone( self::ANN, array( 'kind' => 'keepout', 'name' => 'New one', 'poly' => ZDZ_Test_RpSigns::ring( 100, 0, 30 ) ) );
		$e = $this->refused( 'keepout', 409, ZDZ_Test_RpSigns::book( $r, $one ) );
		$this->assertStringContainsString( 'it is inside the Keep out zone New one now', $e->get_error_message() );
		$GLOBALS['wpdb']->elsewhere( 'DELETE FROM wp_zrp_zones' );
		ZRP_Zones::flush();

		$other = ZDZ_Test_RpSigns::pins( self::BO, array( array( 0, 200 ) ) );
		$this->refused( 'covered', 409, ZDZ_Test_RpSigns::book( $r, $one ) );
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = {$other}" );
		$this->assertCount( 1, $this->rows( 'placements' ), 'nothing was booked by any of them' );

		ZDZ_Test_RpSigns::book( $r, $one );
		$this->assertSame( '5', $this->rows( 'signs' )[1]['plan_days'], 'days that became fewer since are the fewer' );
	}

	public function test_the_stock_is_looked_at_when_it_is_booked(): void {
		$r = $this->find( array( 'design' => 'corner' ) );
		ZDZ_Test_RpSigns::pins( self::BO, array( array( 3500, 3000 ), array( 3500, 3500 ) ) );
		$e = $this->refused( 'stock', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->assertSame( 'Corner sign: only 1 free now (2 booked). Take 2 pins off, then Do it.', $e->get_error_message() );
		$this->assertIsArray( ZDZ_Test_RpSigns::book( $r, array( 'pins' => array( $r['pins'][0]['id'] ) ) ) );
		$this->assertSame( 0, ZRP_Signs::stock( 'corner' )['free'] );
	}

	public function test_homes_are_asked_of_jobs_again_at_do_it(): void {
		ZDZ_Test_RpSigns::jobs();
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$r    = $this->find();
		$home = array( 'pins' => array( 'h' . self::A ) );
		ZDZ_Test_RpSigns::$homes = array();
		$e = $this->refused( 'home_gone', 409, ZDZ_Test_RpSigns::book( $r, $home ) );
		$this->assertSame( 'The customer\'s home (Near Sample Ave) is not offered to you any more. Tap Not this one on it, then Do it.', $e->get_error_message() );
		ZDZ_Test_RpSigns::$cut = true;
		$this->refused( 'homes_unread', 503, ZDZ_Test_RpSigns::book( $r, $home ) );
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::B, 150, 30, '2025-12-01', array( 'home' => 'p:' . self::A ) ) );
		ZDZ_Test_RpSigns::$says  = function ( $a ) { return array( 'ok' => self::BO !== $a['user_id'], 'code' => 'not_yours', 'message' => '' ); };
		$e = $this->refused( 'not_theirs', 409, ZDZ_Test_RpSigns::book( $r, $home + array( 'for' => self::BO ) ) );
		$this->assertStringContainsString( 'BS may not open that customer\'s Project', $e->get_error_message() );
		$this->assertSame( 'check', end( ZDZ_Test_RpSigns::$told )['answer'], 'and nothing is written by asking' );
		$b = ZDZ_Test_RpSigns::book( $r, $home );
		$this->assertSame( 'Booked: 1 sign at a customer\'s home (ask first), Tue, Jan 6, 9 am.', $b['line'], 'the same home under a newer Project is still offered' );
	}

	public function test_a_home_said_no_to_since_is_not_booked(): void {
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$r  = $this->find();
		$no = function ( $east, $project ) {
			$at = ZDZ_Test_RpSigns::at( $east, 30 );
			$GLOBALS['wpdb']->elsewhere( 'DELETE FROM wp_zrp_signs' );
			$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_zrp_signs (placement_id, n, user_id, state, plan_kind, plan_ok, plan_project, plan_lat, plan_lng, created_at, updated_at) VALUES (999, 1, 9, 'undone', 'home', 'no', '{$project}', {$at[0]}, {$at[1]}, '2026-01-05 16:00:00', '2026-01-05 16:00:00')" );
		};
		$home = array( 'pins' => array( 'h' . self::A ) );
		$no( 150, self::A );
		$this->assertSame( 'The customer\'s home (Near Sample Ave): the homeowner said no. Tap Not this one on it, then Do it.', $this->refused( 'said_no', 409, ZDZ_Test_RpSigns::book( $r, $home ) )->get_error_message() );
		$no( 160, self::B );
		$this->assertSame( 'The customer\'s home (Near Sample Ave) can\'t be booked now. Tap Not this one on it, then Do it.', $this->refused( 'said_no', 409, ZDZ_Test_RpSigns::book( $r, $home ) )->get_error_message(), 'the one next door said it: nothing is told of the neighbour' );
		$no( 180, self::B );
		$this->assertIsArray( ZDZ_Test_RpSigns::book( $r, $home ) );
	}

	/* ── two presses at once ───────────────────────────────────────────────────── */

	public function test_someone_else_booking_this_moment_is_waited_for(): void {
		$r = $this->find();
		$m = new ReflectionMethod( 'ZRP_Book', 'lock_name' );
		$m->setAccessible( true );
		ZDZ_Test_RpSigns::$taken = array( $m->invoke( null, 'signs' ) => true );
		$this->refused( 'busy', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->assertSame( array(), $this->rows( 'placements' ) );
	}

	/** Another request books at these [ east, north ] in the instant before this one's drop is written. */
	private function first( array $en, $design ): void {
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( $en, $design ) {
			if ( 0 !== strpos( $sql, 'INSERT INTO `wp_zrp_placements`' ) ) {
				return;
			}
			$db->race = null;
			$db->elsewhere( "INSERT INTO wp_zrp_placements (kind, trailer, user_id, state, design, booked_by, plan_at, plan_due, created_at, updated_at) VALUES ('signs', '', 9, 'planned', '{$design}', 9, '2026-01-06 09:00:00', '2026-02-03 09:00:00', '2026-01-05 16:00:00', '2026-01-05 16:00:00')" );
			foreach ( $en as $i => $p ) {
				$at = ZDZ_Test_RpSigns::at( $p[0], $p[1] );
				$db->elsewhere( "INSERT INTO wp_zrp_signs (placement_id, n, user_id, state, design, plan_lat, plan_lng, created_at, updated_at) VALUES (1, {$i}, 9, 'planned', '{$design}', {$at[0]}, {$at[1]}, '2026-01-05 16:00:00', '2026-01-05 16:00:00')" );
			}
		};
	}

	public function test_when_two_still_meet_the_drop_booked_first_stands(): void {
		$r = $this->find();
		$this->first( array( array( 0, 100 ) ), 'yard' );
		$e = $this->refused( 'booked', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->assertStringStartsWith( 'The corner at Example Rd & Model Pkwy: another press just booked a sign too close to it.', $e->get_error_message() );
		$this->assertSame( array( 'planned', 'undone' ), array_column( $this->rows( 'placements' ), 'state' ) );
		$this->assertSame( array( 'planned', 'undone', 'undone', 'undone', 'undone' ), array_column( $this->rows( 'signs' ), 'state' ) );
	}

	public function test_when_two_still_meet_over_the_last_signs_the_first_has_them(): void {
		$r = $this->find( array( 'design' => 'corner' ) );
		$this->first( array( array( 3500, 3000 ), array( 3500, 3500 ) ), 'corner' );
		$e = $this->refused( 'stock', 409, ZDZ_Test_RpSigns::book( $r ) );
		$this->assertStringStartsWith( 'Corner sign: only 1 free now, another press booked first.', $e->get_error_message() );
		$this->assertSame( array( 'planned', 'undone' ), array_column( $this->rows( 'placements' ), 'state' ) );
	}

	public function test_a_drop_that_could_not_be_saved_whole_holds_nothing(): void {
		$r = $this->find();
		$n = 0;
		$GLOBALS['wpdb']->race = function ( $sql, $db ) use ( &$n ) {
			if ( 0 === strpos( $sql, 'INSERT INTO `wp_zrp_signs`' ) && 3 === ++$n ) {
				$db->fail = '/^INSERT INTO `wp_zrp_signs`/';
			}
		};
		$this->refused( 'db', 500, ZDZ_Test_RpSigns::book( $r ) );
		$GLOBALS['wpdb']->fail = '';
		$this->assertSame( array( array( 'undone' ), array( 'undone', 'undone' ) ), array( array_column( $this->rows( 'placements' ), 'state' ), array_column( $this->rows( 'signs' ), 'state' ) ) );
		ZRP_Sign_Find::$ours = null;
		$this->assertSame( array(), ZRP_Sign_Find::ours() );
	}

	public function test_a_day_has_room_for_so_many_bookings(): void {
		$r = $this->find();
		for ( $i = 0; $i < ZRP_Book::MAX_DAY; $i++ ) {
			ZRP_Book::count_one( self::ANN );
		}
		$this->refused( 'enough', 429, ZDZ_Test_RpSigns::book( $r ) );
	}

	/* ── to the end ────────────────────────────────────────────────────────────── */

	public function test_from_the_tap_to_the_signs_that_stand(): void {
		ZDZ_Test_RpSigns::jobs();
		ZDZ_Test_RpSigns::$homes = array( ZDZ_Test_RpSigns::home( self::A, 150, 30 ) );
		$r  = $this->find( array( 'count' => 2, 'design' => 'corner' ) );
		$id = ZDZ_Test_RpSigns::book( $r )['item']['id'];
		$this->assertSame( 0, ZRP_Signs::stock( 'corner' )['free'], 'three pins hold the three signs owned' );
		ZDZ_Test_RpSigns::said( $id, 3, 'yes' );
		ZDZ_Test_Rpl::at( '2026-01-06 09:30:00' );
		ZDZ_Test_RpSigns::started( self::ANN, $id );
		foreach ( array_merge( $r['pins'], $r['homes'] ) as $p ) {
			ZDZ_Test_Rpl::shoot( self::ANN, $id, 'sign', $p['lat'], $p['lng'] );
		}
		$it = ZDZ_Test_Rpl::item( $id );
		$this->assertSame( array( 3, 3, 0 ), array( $it['count']['total'], $it['count']['live'], $it['count']['planned'] ) );
		$this->assertSame( array( '28', '28', '14' ), array_map( function ( $s ) { return (string) ( ( ZRP_Mkt::ts( $s['due_at'] ) - ZRP_Mkt::ts( $s['placed_at'] ) ) / 86400 ); }, array_values( ZDZ_Test_RpSigns::signs( $id ) ) ) );
		$this->assertSame( array( 'project' => self::A, 'ok' => 'yes' ), $it['signs'][2]['home'] );
	}
}
