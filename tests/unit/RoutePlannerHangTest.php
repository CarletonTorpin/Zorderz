<?php
/**
 * Route Planner: what the Plan tab does with a door-hanger sentence, and what its routes are ranked for.
 *
 *   - the plan starts by itself only with a place and nothing in the way; else it waits and says why, once;
 *   - chips say what was said, never what was assumed;
 *   - a business's own mix is sent whole; without one only what somebody asked for is added to Charts' own;
 *   - what Charts cannot count is said, never guessed at;
 *   - products, weights and wishes come from the settings page or an Identity Pack, cleaned the same way.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-hang.php';

if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['zdz_test_settings_errors'][] = $message; }
}

final class RoutePlannerHangTest extends TestCase {

	protected function setUp(): void { ZDZ_Test_Rph::open(); }
	protected function tearDown(): void { ZDZ_Test_Rph::close(); }

	private function chips( array $plan ): array { return array_column( $plan['chips'], 'text' ); }

	/* ── the answer ───────────────────────────────────────────────────────────────── */

	public function test_a_whole_sentence_starts_by_itself(): void {
		$p = ZDZ_Test_Rph::answer( 'three routes in Port Marlow on Saturday from 9 for storm lamps, big lots' );
		$this->assertSame( array( true, '', array(), array() ), array( $p['go'], $p['hold'], $p['asks'], $p['notes'] ) );
		$this->assertSame( array( 'Port Marlow', 3, '2026-01-10', 9, null, 'storm_lamps', array( 'lot_size' ) ), array( $p['area'], $p['count'], $p['date'], $p['start'], $p['hours'], $p['product'], $p['wishes'] ) );
		$this->assertSame( array( '3 routes', 'Port Marlow', 'Sat, Jan 10', 'from 9 am', 'Storm lamps', 'Big lots' ), $this->chips( $p ) );
		$this->assertSame( array( 'lot_size' ), array_values( array_filter( array_column( $p['chips'], 'key' ) ) ), 'a wish\'s chip names its wish, so the page can open it' );
	}

	public function test_what_was_not_said_has_no_chip(): void {
		$p = ZDZ_Test_Rph::answer( 'some door hangers in Northtown' );
		$this->assertSame( array( array( 'Northtown' ), 3, '', null, true ), array( $this->chips( $p ), $p['count'], $p['date'], $p['start'], $p['go'] ) );
	}

	public function test_no_place_waits_and_may_use_where_the_phone_is(): void {
		$p = ZDZ_Test_Rph::answer( 'two routes Saturday' );
		$this->assertSame( array( false, 'where', '', true, false ), array( $p['go'], $p['hold'], $p['area'], $p['near_ok'], $p['day_open'] ) );
		$this->assertSame( array( $p['where_note'] ), $p['asks'] );
		foreach ( array( 'two routes not tomorrow', 'two routes near 4100 Example Dr', 'two routes in Northtown and Exampleton' ) as $text ) {
			$this->assertFalse( ZDZ_Test_Rph::answer( $text )['near_ok'], $text . ': something else is asked, so the phone\'s place would not settle it' );
		}
		$this->assertFalse( ZDZ_Test_Rph::answer( 'two routes', array(), true )['near_ok'], 'a sentence that was cut off' );
	}

	public function holds(): array {
		return array(
			array( 'two routes in Northtown and Exampleton', 'where', 'Places said: Northtown and Exampleton. One place at a time' ),
			array( 'two routes in 12345 near Fort May', 'where', 'Both 12345 and Fort May were said.' ),
			array( 'two routes in Northtown, Saturday is out', 'day', 'You said “saturday”, then ruled it out or changed it.' ),
			array( 'two routes in Northtown not tomorrow', 'day', 'You said “not tomorrow”. Pick the day you do want' ),
			array( 'two routes in Northtown on Saturday, nah Sunday', 'day', 'Two days were said (“on saturday” and “sunday”).' ),
			array( 'two routes in Northtown yesterday', 'words', 'Not understood, and it may matter: “yesterday”.' ),
			array( 'done with Northtown, two routes on Friday', 'where', '“Northtown” was said with words that may rule it out' ),
			array( 'two routes in Pinecone Bend', 'where', 'Is “Pinecone Bend” the place?' ),
		);
	}

	/** @dataProvider holds */
	public function test_what_may_have_mattered_holds_the_plan( string $text, string $hold, string $words ): void {
		$p = ZDZ_Test_Rph::answer( $text );
		$this->assertSame( array( false, $hold ), array( $p['go'], $p['hold'] ) );
		$this->assertStringContainsString( $words, implode( "\n", $p['asks'] ) );
		$this->assertSame( array(), array_diff( $p['asks'], $p['notes'] ), 'what asks is among the notes, once' );
	}

	public function test_a_number_too_many_is_said_and_the_most_are_planned(): void {
		$p = ZDZ_Test_Rph::answer( 'six routes in Northtown on Friday for 7 hours' );
		$this->assertSame( array( true, 5, 4.0 ), array( $p['go'], $p['count'], $p['hours'] ) );
		$this->assertSame( array( '5 routes at a time is the most: 5 planned, not 6.', 'A walk is 4 hours at most: 4 hours used.' ), $p['notes'] );
	}

	public function test_a_sentence_cut_off_waits(): void {
		$p = ZDZ_Test_Rph::answer( 'two routes in Northtown on Friday', array(), true );
		$this->assertSame( array( false, 'words' ), array( $p['go'], $p['hold'] ) );
		$this->assertStringContainsString( 'its end was not read', $p['asks'][0] );
	}

	public function test_a_very_long_text_is_looked_at_only_so_far(): void {
		$said = function ( $times ) { return ZDZ_Test_Rph::answer( 'two routes in Northtown on Friday, ' . str_repeat( 'and thanks again, ', $times ) . ' friday is a no' ); };
		$this->assertSame( array( '', false ), array( $said( 50 )['date'], $said( 50 )['go'] ), 'a day ruled out after the words that are read is still ruled out' );
		$this->assertSame( array( '2026-01-09', false ), array( $said( 200 )['date'], $said( 200 )['go'] ), 'what stands far behind is not looked at, and the plan waits' );
		$this->assertStringContainsString( 'its end was not read', implode( ' ', $said( 200 )['asks'] ) );
		foreach ( array( array( 'two routes' ), 12, null ) as $odd ) {
			$this->assertSame( 'empty', ZDZ_Test_Rph::post( array( 'ZRP_Hang', 'rest_ask' ), array( 'text' => $odd ) )->get_error_code(), 'a text that is no text' );
		}
	}

	/**
	 * The people a route may be planned for are Doorhangers' own list, read once a request: hence a process of its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_who_walks_it(): void {
		$GLOBALS['zdz_test_users'] = array();
		foreach ( array( ZDZ_Test_Rph::OWNER => 'Olive Owner', ZDZ_Test_Rph::ANN => 'Ann Example', ZDZ_Test_Rph::BO => 'Bo Sample' ) as $id => $name ) {
			$GLOBALS['zdz_test_users'][] = (object) array( 'ID' => $id, 'display_name' => $name, 'roles' => $GLOBALS['zdz_test_user_roles'][ $id ] );
			$GLOBALS['zdz_test_user_meta'][ $id ]['zdz_allowed_apps'] = array( 'route-planner', 'doorhangers' );
		}
		ZDZ_Test_Rpl::filter( 'zdh_plan_preview', function ( $x ) { return $x; } );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::OWNER );
		$p = ZDZ_Test_Rph::answer( 'two routes in Northtown for Bo on Friday' );
		$this->assertSame( array( 'Bo Sample', true, false ), array( $p['for'], $p['go'], $p['ask_who'] ) );
		$this->assertContains( 'for Bo Sample', $this->chips( $p ) );
		$p = ZDZ_Test_Rph::answer( 'two routes in Northtown for Ann, no wait, Bo' );
		$this->assertSame( array( '', true ), array( $p['for'], $p['ask_who'] ), 'a name taken back: nobody is chosen, the card asks' );
		$p = ZDZ_Test_Rph::answer( 'two routes in Northtown for Ann and Bo' );
		$this->assertSame( array( '', true ), array( $p['for'], $p['ask_who'] ) );
		ZDZ_Test_Rpl::be( ZDZ_Test_Rph::ANN );
		$this->assertSame( '', ZDZ_Test_Rph::answer( 'two routes in Northtown for Bo' )['for'], 'only the admin tier plans for others' );
	}

	/**
	 * A focus zone's name is that zone, by the zones' own rule.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_focus_zone_by_its_name(): void {
		if ( ! class_exists( 'ZRP_Zones' ) ) {
			require __DIR__ . '/support/route-planner-hang-zones.php';
		}
		ZDZ_Test_Rpl::set( 'trailer_signs', "Storm lamps\nGarden benches" );
		$box   = array( 'xmin' => -90.01, 'ymin' => 40.0, 'xmax' => -90.0, 'ymax' => 40.01 );
		$poly  = array( array( 40.0, -90.01 ), array( 40.0, -90.0 ), array( 40.01, -90.0 ), array( 40.01, -90.01 ) );
		$zones = array( array( 'id' => 4, 'name' => 'Pine Ridge', 'kind' => 'focus', 'team' => true, 'user_id' => 3, 'poly' => $poly, 'box' => $box, 'area_m2' => 900000, 'city' => 'Northtown', 'promote' => 'Storm lamps', 'goal' => 0, 'note' => '',
			'created_at' => '2026-01-01 10:00:00', 'updated_at' => '2026-01-01 10:00:00', 'deleted_at' => null, 'deleted_by' => 0 ) );
		$p = ZDZ_Test_Rph::answer( 'two routes in the Pine Ridge zone on Friday', $zones );
		$this->assertSame( array( 'Northtown', 'storm_lamps', true, array() ), array( $p['area'], $p['product'], $p['go'], $p['unread'] ) );
		$this->assertStringContainsString( 'planned near Northtown, the town of the Pine Ridge zone.', implode( ' ', $p['notes'] ) );
		$this->assertStringContainsString( 'Planned for Storm lamps, which the Pine Ridge zone promotes.', implode( ' ', $p['notes'] ) );
		$this->assertNotContains( 'Storm lamps', $this->chips( $p ), 'nobody said it' );
		$p = ZDZ_Test_Rph::answer( 'two routes, not in the Pine Ridge zone, on Friday', $zones );
		$this->assertSame( array( '', false, false, array( 'not in the pine ridge zone' ) ), array( $p['area'], $p['go'], $p['near_ok'], $p['unread'] ), 'ruled out, said back once, and the phone\'s own place is no answer to it' );
	}

	/* ── what the routes are ranked for ───────────────────────────────────────────── */

	public function test_a_mix_of_the_businesss_own_is_sent_whole(): void {
		$r = ZRP_Hang_Rank::recipe_part( 'storm_lamps', array( 'lot_size' ) );
		$this->assertSame( array( true, 'storm' ), array( $r['replace_weights'], $r['product'] ) );
		$this->assertSame( array( 'lot_size' => 1.0, 'older_homes' => 0.9, 'owners' => 0.8, 'single_family' => 0.6, 'not_hung' => 0.4, 'product_nearby' => 0.3 ), $r['ingredients'], 'the wish first, the line\'s own row on top of the default, a figure at 0 left out' );
		$this->assertArrayNotHasKey( 'product', ZRP_Hang_Rank::recipe_part( 'garden_benches', array() ), 'Charts has no such line' );
	}

	public function test_with_no_mix_only_what_was_asked_for_is_sent(): void {
		$GLOBALS['zdz_test_options']['zrp_hang_weights'] = array();
		$this->assertSame( array(), ZRP_Hang_Rank::recipe_part( '', array() ), 'nothing said: Charts\' own mix' );
		$r = ZRP_Hang_Rank::recipe_part( 'mailboxes', array( 'near_customers' ) );
		$this->assertArrayNotHasKey( 'replace_weights', $r );
		$this->assertSame( array( 1.0, 0.0 ), array( $r['ingredients']['product_nearby'], $r['ingredients']['few_customers'] ), 'near our customers is not "few customers yet"' );
	}

	public function test_a_weight_stays_between_nothing_and_all(): void {
		$GLOBALS['zdz_test_options']['zrp_hang_weights'] = array( 'default' => array( 'owners' => 7, 'lot_size' => -2, 'close' => 'a lot', 'past_event' => 0.9, 'made_up' => 1 ), 'Not a key!' => array( 'owners' => 1 ) );
		$this->assertSame( array( 'default' => array( 'owners' => 1.0, 'lot_size' => 0.0, 'past_event' => 0.9 ) ), zrp_hang_rank_weights() );
		$this->assertSame( array( 1.0, 0.9 ), array( ZRP_Hang_Rank::weights( '', array( 'hazard_zone' ) )['hazard_zone'], ZRP_Hang_Rank::weights( '', array( 'hazard_zone' ) )['past_event'] ), 'what somebody asks for raises a figure and never lowers one' );
	}

	public function test_near_our_customers_needs_a_line_charts_knows(): void {
		$this->assertSame( array(), ZRP_Hang_Rank::usable( 'garden_benches', array( 'near_customers' ) ) );
		$this->assertSame( array( 'near_customers' ), ZRP_Hang_Rank::usable( 'mailboxes', array( 'near_customers' ) ) );
		$said = implode( ' ', ZRP_Hang_Rank::ranked_words( '', array( 'near_customers' ) ) );
		$this->assertStringContainsString( 'needs what you are selling (Storm lamps or Mailboxes), so it is not counted.', $said );
	}

	public function test_the_page_says_what_was_ranked_for(): void {
		$this->assertSame( array( 'Ranked for Storm lamps by big lots, older homes, homeowners, single-family homes, not hung lately, and our jobs nearby (most first).', 'Counted most, as asked: big lots.' ), ZRP_Hang_Rank::ranked_words( 'storm_lamps', array( 'lot_size' ) ) );
		$this->assertSame( array( 'Ranked for any product by homeowners and big lots (most first).' ), ZRP_Hang_Rank::ranked_words( '', array(), array( 'lot_size' => 0.2, 'owners' => 0.7, 'nobody_knows' => 1 ) ), 'the figures Charts says it ranked by win' );
		$GLOBALS['zdz_test_options']['zrp_hang_weights'] = array();
		$this->assertSame( array( 'Ranked for Garden benches by Charts’ usual mix.', 'Charts has no Garden benches line yet, so the usual mix is used.' ), ZRP_Hang_Rank::ranked_words( 'garden_benches', array() ) );
		$this->assertSame( 'Not ranked yet: over 55 and retired; income and home value. Charts has no figure for these.', ZRP_Hang_Rank::not_yet( array( 'Over 55 and retired', 'Income and home value' ) ) );
	}

	public function test_only_known_products_and_wishes_pass(): void {
		$this->assertSame( array( 'owners', 'lot_size' ), ZRP_Hang_Rank::clean_wishes( array( 'lot_size', 'owners', 'owners', 'drop table', array( 'x' ), 7 ) ) );
		$this->assertSame( array( 'mailboxes', '', '' ), array( ZRP_Hang_Rank::clean_product( ' Mailboxes ' ), ZRP_Hang_Rank::clean_product( 'tables' ), ZRP_Hang_Rank::clean_product( array( 'mailboxes' ) ) ) );
	}

	public function test_what_the_form_offers(): void {
		$b = ZRP_Hang_Rank::boot();
		$this->assertSame( array( 'Storm lamps', 'Mailboxes', 'Garden benches' ), array_column( $b['products'], 'label' ) );
		$this->assertSame( array( 'owners', 'single_family', 'older_homes', 'not_hung', 'few_customers', 'near_customers', 'close' ), array_column( $b['wishes'], 'key' ), 'the ones that hold anywhere' );
		$GLOBALS['zdz_test_options']['zrp_hang_wishes']   = array( 'hazard_zone', 'nonsense' );
		$GLOBALS['zdz_test_options']['zrp_hang_products'] = array();
		$this->assertSame( array( 'owners', 'single_family', 'older_homes', 'not_hung', 'few_customers', 'close', 'hazard_zone' ), array_column( ZRP_Hang_Rank::boot()['wishes'], 'key' ), 'one more the business asked for; none near customers with no line Charts knows' );
	}

	/** The request the page sends, and what reaches the ranker. */
	public function test_the_plan_asks_the_ranker_by_that_mix(): void {
		$GLOBALS['zdz_test_transients']['zrp_wx_down'] = 1;   // no forecast in this test
		ZDZ_Test_Rph::verbs( array( ZRP_Plan::rank_verb() => function ( $args ) {
			return array( 'success' => true, 'rows' => array( array( 'lat' => 40.0, 'lon' => -90.0, 'streets' => array( 'Example Ln' ), 'bounds' => array( -90.01, 40.0, -90.0, 40.01 ) ) ), 'recipe' => $args['recipe'], 'notes' => array( 'Lot sizes are not known here.' ) );
		} ), $asked );
		$today = ZRP_Plan::today();
		$r     = ZDZ_Test_Rph::post( array( 'ZRP_Plan', 'rest_plan' ), array( 'area' => 'Northtown', 'date' => $today, 'count' => 9, 'hours' => 2.6, 'start' => 6, 'product' => 'storm_lamps', 'wishes' => array( 'lot_size', 'x' ) ) );
		$this->assertIsArray( $r );
		$recipe = $asked[0][1]['recipe'];
		$this->assertSame( array( 'Northtown', 'storm', true, 1.0 ), array( $recipe['near'], $recipe['product'], $recipe['replace_weights'], $recipe['ingredients']['lot_size'] ) );
		$this->assertSame( (int) zrp_get_settings()['rehang_days'], $recipe['exclude']['hung_within_days'] );
		$this->assertSame( array( 5, 3.0, 8, 'storm_lamps', array( 'lot_size' ) ), array( $r['request']['count'], $r['request']['hours'], $r['request']['start'], $r['request']['product'], $r['request']['wishes'] ), 'held to what the form offers' );
		$this->assertTrue( $r['rows'][0]['mixed'] );
		$this->assertStringContainsString( 'Counted most, as asked: big lots.', implode( ' ', $r['ranked'] ) );
		$this->assertContains( 'Lot sizes are not known here.', $r['ranked'], 'the ranker\'s own note on the mix' );
	}

	/* ── the settings page and an Identity Pack ───────────────────────────────────── */

	public function test_the_settings_page_reads_products_line_by_line(): void {
		$rows = ZRP_Hang_Admin::products_from( "Storm lamps | storm lights, winter lamps | storm\n\n  Mailboxes\r\nPorch swings | | Bad Key", ZDZ_Test_Rph::PRODUCTS );
		$this->assertSame( array( 'storm_lamps', 'mailboxes', 'porch_swings' ), array_keys( $rows ) );
		$this->assertSame( array( array( 'storm lamps', 'storm lights', 'winter lamps' ), array( 'mailboxes' ), '' ), array( $rows['storm_lamps']['words'], $rows['mailboxes']['words'], $rows['porch_swings']['charts'] ) );
		$was = array( 'sw' => array( 'label' => 'Storm Lamps', 'words' => array( 'storm lamps' ), 'charts' => '' ) );
		$this->assertSame( array( 'sw' ), array_keys( ZRP_Hang_Admin::products_from( 'Storm lamps', $was ) ), 'a name keeps its key: tags point to it' );
	}

	public function test_the_settings_page_reads_percentages(): void {
		$this->assertSame( array( 'default' => array( 'owners' => 0.8, 'lot_size' => 0.0 ), 'storm' => array( 'older_homes' => 1.0 ) ),
			ZRP_Hang_Admin::weights_from( array( 'default' => array( 'owners' => '80', 'lot_size' => '0', 'close' => '', 'made_up' => '50', 'hazard_zone' => '-5' ), 'storm' => array( 'older_homes' => '250' ), 'gone' => array( 'owners' => '50' ) ), array( 'storm' ) ) );
	}

	/**
	 * The form's token is checked by WordPress itself, which other suites stand in for in ways of their own: hence a process of its own.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_only_an_administrators_own_form_saves(): void {
		$form = array( 'zrp_hang_form' => '1', 'hang_products' => "Storm lamps | storm lights | storm\nMailboxes", 'hang_weight' => array( 'default' => array( 'owners' => '80' ), 'storm' => array( 'older_homes' => '250' ), 'gone' => array( 'owners' => '10' ) ), 'hang_wish' => array( 'lot_size', 'nonsense' ) );
		$save = function ( array $post, int $uid, string $token = 'token-for-zrp_save' ) {
			ZDZ_Test_Rpl::be( $uid );
			$_POST    = $post;
			$_REQUEST = array( '_wpnonce' => $token );
			try {
				$back = ZRP_Hang_Admin::posted( array( 'other' => 'setting' ) );
			} catch ( RuntimeException $e ) {
				$back = $e->getMessage();
			}
			$_POST = $_REQUEST = array();
			return array( $back, array_keys( get_option( 'zrp_hang_products' ) ), get_option( 'zrp_hang_weights' ), get_option( 'zrp_hang_wishes', array() ) );
		};
		$was  = array( array_keys( ZDZ_Test_Rph::PRODUCTS ), ZDZ_Test_Rph::WEIGHTS, array() );
		$same = array( 'other' => 'setting' );
		$this->assertSame( array_merge( array( $same ), $was ), $save( $form, ZDZ_Test_Rph::ANN ), 'somebody who sells' );
		$this->assertSame( array_merge( array( 'not this form' ), $was ), $save( $form, ZDZ_Test_Rph::OWNER, 'another' ), 'a form that is not this page\'s own' );
		$this->assertSame( array_merge( array( $same ), $was ), $save( array( 'sign_days' => '30' ), ZDZ_Test_Rph::OWNER ), 'a form without this part empties nothing' );
		$this->assertSame( array( $same, array( 'storm_lamps', 'mailboxes' ), array( 'default' => array( 'owners' => 0.8 ), 'storm' => array( 'older_homes' => 1.0 ) ), array( 'lot_size' ) ), $save( $form, ZDZ_Test_Rph::OWNER ) );
	}

	public function test_the_form_says_the_same_back(): void {
		ob_start();
		ZRP_Hang_Admin::form();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Storm lamps | storm lights, winter lamps | storm', $html );
		$this->assertStringContainsString( 'name="hang_weight[storm][older_homes]" value="90"', $html );
		$this->assertStringContainsString( 'name="hang_wish[]" value="hazard_zone"', $html );
		$this->assertStringContainsString( 'name="hang_wish_words"', $html );
		$this->assertStringNotContainsString( 'name="hang_wish[]" value="owners"', $html, 'offered everywhere already' );
	}

	public function test_an_identity_pack_sets_the_same_and_names_every_refusal(): void {
		$rows = array_column( ZRP_Hang_Admin::pack_entries( array() ), null, 'path' );
		$this->assertSame( array( 'catalog', 'rules', 'rules', 'rules', 'rules' ), array_column( $rows, 'file' ) );
		$plan = call_user_func( $rows['prospecting.products']['plan'], array( 'porch_swings' => array( 'label' => 'Porch swings', 'words' => array( 'porch swings', 'garden swings' ), 'charts' => 'Bad Key' ), 'Bad!' => array( 'label' => 'X' ) ) );
		$this->assertSame( array( 'prospecting.products.porch_swings.charts', 'prospecting.products.Bad!' ), array_column( $plan['refused'], 'path' ) );
		$this->assertStringContainsString( 'garden swings', json_encode( $plan ) );
		$plan = call_user_func( $rows['prospecting.weights']['plan'], array( 'default' => array( 'owners' => 0.5, 'close' => 7, 'made_up' => 1 ), 'storm' => 'high' ) );
		$bad  = array_column( $plan['refused'], 'path' );
		sort( $bad );
		$this->assertSame( array( 'prospecting.weights.default.close', 'prospecting.weights.default.made_up', 'prospecting.weights.storm' ), $bad );
		$plan = call_user_func( $rows['prospecting.wishes']['plan'], array( 'hazard_zone', 'sunshine' ) );
		$this->assertSame( array( 'prospecting.wishes.sunshine' ), array_column( $plan['refused'], 'path' ) );
		$plan = call_user_func( $rows['prospecting.wish_words']['plan'], array( 'open_land' => array( 'The Marsh' ), 'lot_size' => array( '!' ), 'nonsense' => array( 'words' ) ) );
		$this->assertSame( array( 'prospecting.wish_words.lot_size', 'prospecting.wish_words.nonsense' ), array_column( $plan['refused'], 'path' ) );
		$this->assertStringContainsString( 'the marsh', json_encode( $plan ) );
		$plan = call_user_func( $rows['prospecting.wish_labels']['plan'], array( 'hazard_zone' => 'Flood zone', 'past_event' => '', 'nonsense' => 'Name' ) );
		$this->assertSame( array( 'prospecting.wish_labels.past_event', 'prospecting.wish_labels.nonsense' ), array_column( $plan['refused'], 'path' ) );
		$this->assertStringContainsString( 'Flood zone', json_encode( $plan ) );
	}

	/** What a region's own figures are called is the business's to say; Core has plain names. */
	public function test_the_businesss_own_name_for_a_figure(): void {
		$GLOBALS['zdz_test_options']['zrp_hang_weights'] = array();
		$ranked = function () { return implode( ' ', ZRP_Hang_Rank::ranked_words( '', array( 'hazard_zone' ), array( 'hazard_zone' => 1, 'past_event' => 0.7, 'near_coast' => 0.5 ) ) ); };
		$this->assertSame( 'Ranked for any product by hazard zone, a past event nearby, and near the coast (most first). Counted most, as asked: hazard zone.', $ranked() );
		$GLOBALS['zdz_test_options']['zrp_hang_wish_labels'] = zrp_clean_hang_wish_labels( ZRP_Hang_Admin::by_key( "hazard_zone: Flood zone\npast_event: <b>A past flood\nnonsense: x" ) );
		$GLOBALS['zdz_test_options']['zrp_hang_wish_words']  = array( 'hazard_zone' => array( 'flood zones' ) );
		$this->assertSame( array( 'hazard_zone' => 'Flood zone', 'past_event' => 'b A past flood' ), zrp_hang_wish_labels() );
		$this->assertStringContainsString( 'Counted most, as asked: flood zone.', $ranked() );
		$this->assertSame( array( 'hazard_zone' ), ZDZ_Test_Rph::answer( 'two routes in Northtown, flood zones' )['wishes'] );
	}

	/** The figures are Charts' own, in its order: a name or an order of one side only would rank by something else. */
	public function test_the_figures_are_the_hubs(): void {
		preg_match( '/^INGREDIENTS = \{(.*?)^\}/ms', (string) file_get_contents( dirname( __DIR__, 2 ) . '/hub/zorderz_hub/prospect.py' ), $m );
		preg_match_all( '/^\s+"([a-z_]+)":/m', $m[1], $keys );
		$this->assertSame( $keys[1], ZRP_Hang_Rank::FIGURES );
		$this->assertSame( array(), array_diff( ZRP_Hang_Rank::FIGURES, array_keys( ZRP_Hang_Rank::labels() ) ) );
	}

	/** What people in one region say for a wish is the business's own list; Core hears only the plain words. */
	public function test_the_businesss_own_words_for_a_wish(): void {
		$said = 'two routes in Northtown on Friday near the marsh, long gardens';
		$p    = ZDZ_Test_Rph::answer( $said );
		$this->assertSame( array(), $p['wishes'] );
		$GLOBALS['zdz_test_options']['zrp_hang_wish_words'] = ZRP_Hang_Admin::wish_words_from( "open_land: the marsh, x\nlot_size: Long  Gardens\nnonsense: words\n" );
		$this->assertSame( array( 'open_land' => array( 'the marsh' ), 'lot_size' => array( 'long gardens' ) ), zrp_hang_wish_words() );
		$p = ZDZ_Test_Rph::answer( $said );
		$this->assertSame( array( array( 'lot_size' ), 'Northtown' ), array( $p['wishes'], $p['area'] ) );
		$this->assertStringContainsString( 'Not ranked yet: next to open land or the hills.', implode( ' ', $p['notes'] ) );
		$this->assertSame( array( 'older_homes' ), ZDZ_Test_Rph::answer( 'two routes in Northtown, homes built before 1950' )['wishes'] );
	}

	public function test_a_typed_line_that_cannot_be_read_is_named(): void {
		$GLOBALS['zdz_test_settings_errors'] = array();
		ZRP_Hang_Admin::say_unread( "lot_size: big gardens\nbig gardens\n\nnothing: at all", static function ( string $line ): bool { return (bool) ZRP_Hang_Admin::wish_words_from( $line ); } );
		$said = array_map( 'html_entity_decode', $GLOBALS['zdz_test_settings_errors'] );
		$this->assertCount( 2, $said );
		$this->assertStringContainsString( '"big gardens"', $said[0] );
		$this->assertStringContainsString( '"nothing: at all"', $said[1] );
		unset( $GLOBALS['zdz_test_settings_errors'] );
	}
}
