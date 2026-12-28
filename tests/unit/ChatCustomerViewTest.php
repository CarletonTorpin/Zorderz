<?php
/**
 * The chat while its screen is shown to a customer (ZANA_Customer_View): the switch and its word, the doors that are
 * closed, what the model is given and what of its answer is shown, and whole turns through the real Ai router.
 * Which chats are listed and opened then: tests/integration/StatementsChatTest.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'customer-view', 'surface', 'quick-answers' ) as $zdz_test_cust_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_cust_f . '.php';
}

final class ChatCustomerViewTest extends TestCase {

	const PRIMARY = 'example-large-1';
	const NOW     = 1790000000;

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_options']      = array(
			'zdz_model_slot_llm_primary'  => self::PRIMARY,
			'zdz_model_slot_llm_quick'    => 'example-small-1',
			'zdz_model_slot_llm_fallback' => 'example-medium-1',
			'zdz_llm_model_prices'        => array( self::PRIMARY => array( 3, 3.75, 6, 0.3, 15 ), 'example-small-1' => array( 1, 1.25, 2, 0.1, 5 ), 'example-medium-1' => array( 2, 2.5, 4, 0.2, 10 ) ),
			'zdz_llm_budgets'             => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'           => ZDZ_LLM_Ledger::DB_VERSION,
			'zdz_business_profile'        => array( 'identity' => array( 'trading_name' => 'Example Co', 'industry' => 'a furniture shop' ) ),
			ZANA_Customer_View::WORD_OPT  => 'garden',
		);
		ZDZ_Business_Profile::flush();
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'on'; };
		ZANA_Name_Variants::$map        = array();
		ZANA_Name_Variants::$word_class = false;
		ZANA_Company_Facts::$rows       = array(
			array( 'id' => 'care', 'category' => 'products', 'label' => 'Care', 'value' => 'Oil the wood twice a year.', 'tier_limit' => 'all' ),
			array( 'id' => 'who', 'category' => 'people', 'label' => 'Workshop', 'value' => 'INSIDE-PEOPLE Casey runs it.', 'tier_limit' => 'all' ),
			array( 'id' => 'how', 'category' => 'conventions', 'label' => 'Routine', 'value' => 'INSIDE-ROUTINE two calls.', 'tier_limit' => 'all' ),
			array( 'id' => 'cost', 'category' => 'products', 'label' => 'Cost', 'value' => 'INSIDE-COST half.', 'tier_limit' => 'admin' ),
		);
		ZANA_Allowance::$today          = function () { return '2026-03-04'; };
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'areas' => array(), 'work_types' => array(), 'splits' => array(), 'salespeople' => array(), 'by_person' => true );
		ZANA_Charts_Tool::$invoke    = function () { throw new RuntimeException( 'a chart was asked for' ); };
		ZANA_Customer_View::$now     = function () { return self::NOW; };
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		ZANA_Records::reset();
		ZANA_Records::$state_for        = null;
		ZANA_Name_Variants::$map        = null;
		ZANA_Name_Variants::$word_class = null;
		ZANA_Company_Facts::$rows       = null;
		ZANA_Allowance::$today          = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = null;
		ZANA_Charts_Tool::$invoke    = null;
		ZANA_LLM_Client::$decoder    = null;
		ZANA_Customer_View::$now     = null;
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'], $_REQUEST['action'] );
		ZDZ_Business_Profile::flush();
	}

	private function ask( string $question, string $said = 'Oil it twice a year.' ): array {
		$r             = new Zdz_Test_Router();
		$r->clock      = (float) time();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( $said, array( 'in' => 900, 'out' => 60 ) ) ), array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		$coder                    = $r->test_coder;
		ZANA_LLM_Client::$decoder = function ( $t ) use ( $coder ) { return $coder->decode( $t, true ); };
		$out = ZANA_Chat::send( 1, 0, $question );
		return array( $out, array_map( function ( $q ) { return (string) json_encode( $q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }, $r->fake->requests ) );
	}

	/* ─────────────────────────── the switch ─────────────────────────── */

	public function test_it_is_one_persons_and_ends_by_itself(): void {
		$this->assertFalse( ZANA_Customer_View::on( 1 ) );
		$this->assertSame( '', ZANA_Customer_View::until( 1 ) );
		$this->assertTrue( ZANA_Customer_View::set( 1, true ) );
		$this->assertTrue( ZANA_Customer_View::on() );
		$this->assertFalse( ZANA_Customer_View::on( 2 ) );
		$this->assertTrue( ZANA_Customer_View::active( false, 1 ), 'another app asks' );
		$this->assertFalse( ZANA_Customer_View::active( false, 2 ) );
		$this->assertTrue( ZANA_Customer_View::active( true, 2 ), 'another answer stands' );
		$this->assertStringContainsString( 'Customer view is on until', ZANA_Customer_View::said( 1 ) );
		ZANA_Customer_View::$now = function () { return self::NOW + 4 * 3600; };
		$this->assertFalse( ZANA_Customer_View::on( 1 ) );
		$this->assertTrue( ZANA_Customer_View::set( 1, true ) );
		$this->assertTrue( ZANA_Customer_View::set( 1, false ) );
		$this->assertFalse( ZANA_Customer_View::on( 1 ) );
	}

	public function test_the_shared_device_has_none(): void {
		$GLOBALS['zdz_test_user_roles'][3] = array( 'zdz_general' );
		$this->assertFalse( ZANA_Customer_View::set( 3, true ) );
		$GLOBALS['zdz_test_user_meta'][2]['zdz_privacy_view'] = '1';
		$this->assertFalse( ZANA_Customer_View::set( 2, true ), 'nor has a Privacy View account' );
	}

	public function test_the_word(): void {
		foreach ( array( 'garden', ' Garden ', 'GARDEN.', 'garden!' ) as $m ) {
			$this->assertTrue( ZANA_Customer_View::is_word( $m ), $m );
		}
		foreach ( array( 'garden chairs', '', 'gardens' ) as $m ) {
			$this->assertFalse( ZANA_Customer_View::is_word( $m ), $m );
		}
		$GLOBALS['zdz_test_options'][ ZANA_Customer_View::WORD_OPT ] = '';
		$this->assertFalse( ZANA_Customer_View::is_word( 'garden' ), 'as shipped there is none' );
		$this->assertFalse( ZANA_Customer_View::is_word( '' ) );
		$this->assertSame( 'at the door', ZANA_Customer_View::sanitize_word( "  At  the\nDoor " ) );
		$this->assertSame( '', ZANA_Customer_View::sanitize_word( 'ab' ) );
		$this->assertSame( '', ZANA_Customer_View::sanitize_word( str_repeat( 'long ', 20 ) ) );
	}

	public function test_the_word_sent_as_a_message_turns_it_on_and_off_and_is_kept_nowhere(): void {
		list( $out, $sent ) = $this->ask( 'Garden' );
		$this->assertTrue( ZANA_Customer_View::on( 1 ) );
		$this->assertSame( array(), $sent, 'no model is asked' );
		$this->assertStringContainsString( 'Customer view is on', $out['answer'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->tables[ ZANA_DB::messages_table() ] ?? array() );
		list( $out ) = $this->ask( 'garden' );
		$this->assertFalse( ZANA_Customer_View::on( 1 ) );
		$this->assertSame( 'Customer view is off.', $out['answer'] );
	}

	/* ─────────────────────────── the doors ─────────────────────────── */

	public function test_every_door_but_a_few_is_closed(): void {
		$ask  = function ( string $route ) {
			$req = new class( $route ) {
				private $r;
				public function __construct( $r ) { $this->r = $r; }
				public function get_route() { return $this->r; }
			};
			return ZANA_Customer_View::gate_rest( null, array(), $req );
		};
		$base = '/' . ZDZ_REST_NS . '/analytics/';
		$this->assertNull( $ask( $base . 'memory' ), 'off: nothing is closed' );
		ZANA_Customer_View::set( 1, true );
		foreach ( array( 'chat', 'chat/enqueue', 'turn/7', 'turn/7/stop', 'sessions', 'session/4', 'customer-view' ) as $open ) {
			$this->assertNull( $ask( $base . $open ), $open );
		}
		foreach ( array( 'memory', 'memory/3', 'favorites', 'files', 'files/2', 'invoice-doc', 'invoice-link', 'compose', 'email/check', 'email/sent', 'action/abc/confirm', 'action/abc/open', 'action/hold', 'sessions/delete',
			'session/4/title', 'session/4/pin', 'facts', 'facts/csv', 'starters', 'style', 'research/1', 'research/1/start', 'referrals', 'ledger/sync', 'ask', 'something-new', 'chat/other', '' ) as $shut ) {
			$r = $ask( $base . $shut );
			$this->assertInstanceOf( WP_Error::class, $r, $shut );
			$this->assertInstanceOf( WP_Error::class, $ask( strtoupper( $base . $shut ) ), 'WordPress finds a route in any case: ' . $shut );
		}
		$this->assertNull( $ask( '/' . ZDZ_REST_NS . '/estimates/list' ), 'the rest of the site is as it was' );
		$GLOBALS['zdz_test_current_user'] = 2;
		$this->assertNull( $ask( $base . 'memory' ), 'and so is everybody else' );
	}

	public function test_the_ajax_road_is_closed_the_same_way(): void {
		$this->assertFalse( ZANA_Customer_View::closes_ajax( 'zana_confirm_zim_dm' ) );
		ZANA_Customer_View::set( 1, true );
		$this->assertTrue( ZANA_Customer_View::closes_ajax( 'zana_confirm_zim_dm' ) );
		$this->assertTrue( ZANA_Customer_View::closes_ajax( 'zana_list_memories' ) );
		$this->assertFalse( ZANA_Customer_View::closes_ajax( 'zana_send_message' ) );
		$this->assertFalse( ZANA_Customer_View::closes_ajax( 'zest_save_estimate' ) );
	}

	public function test_an_earlier_chat_is_closed_and_a_new_one_is_open(): void {
		$GLOBALS['zdz_test_user_meta'][1][ ZANA_Customer_View::META ] = array( 'until' => self::NOW + 60, 'after' => 12 );
		$this->assertFalse( ZANA_Customer_View::may_open( 1, 12 ) );
		$this->assertTrue( ZANA_Customer_View::may_open( 1, 13 ) );
		$this->assertTrue( ZANA_Customer_View::may_open( 2, 12 ) );
		$this->assertFalse( ZANA_Chat::owns_session( 1, 12 ) );
		$this->assertSame( array(), ZANA_Chat::session_messages( 12, 1 ) );
		$this->assertSame( ' AND id > 12', ZANA_Customer_View::only_since( 1 ) );
		$this->assertSame( '', ZANA_Customer_View::only_since( 2 ) );
	}

	public function test_the_page_has_no_feature_then(): void {
		$c = ZANA_Surface::config( 1, false, false, true );
		$this->assertSame( array(), array_filter( $c['features'] ) );
		$this->assertSame( array(), $c['starters'] );
	}

	public function test_the_ask_bar_gives_no_figure_then(): void {
		ZANA_Customer_View::set( 1, true );
		$r = ZANA_Quick_Answers::answer( 'What did we bill last month?', 1 );
		$this->assertFalse( $r['answered'] );
		$this->assertSame( 'customer_view', $r['reason'] );
	}

	/* ─────────────────────────── an answer ─────────────────────────── */

	public function test_the_model_gets_the_products_and_nothing_of_the_inside(): void {
		ZANA_Customer_View::set( 1, true );
		$asked = 0;
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) use ( &$asked ) { $asked++; return $d; };
		list( $out, $sent ) = $this->ask( 'How many jobs did we do this year, and how do I care for the bench?' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertSame( 'Oil it twice a year.', $out['answer'] );
		$this->assertSame( 'customer_view', $out['route'] );
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'CUSTOMER VIEW IS ON', $sent[0] );
		$this->assertStringContainsString( 'Example Co, a furniture shop', $sent[0] );
		$this->assertStringContainsString( 'Oil the wood twice a year.', $sent[0] );
		foreach ( array( 'INSIDE-PEOPLE', 'INSIDE-ROUTINE', 'INSIDE-COST', 'TEAM ROSTER', 'CHARTS', 'RECORDS:', 'ZDZ_ACTION' ) as $inside ) {
			$this->assertStringNotContainsString( $inside, $sent[0] );
		}
		$this->assertSame( 0, $asked, 'no app was asked for its figures' );
	}

	public function test_what_a_customer_reads_holds_no_amount_no_card_and_no_draft(): void {
		$id   = str_repeat( 'ab', 16 );
		$said = "It is a good bench.\n[ZDZ_EMAIL_DRAFT:Alex]\nto: alex@example.com\n---\nHi\n[/ZDZ_EMAIL_DRAFT]\n[ZDZ_CONFIRM:{$id}]\n[ZANA_CHARTS_RUN]{\"measure\":\"jobs\"}[/ZANA_CHARTS_RUN]\nIt costs \$1,250.00, or 900 dollars used; we billed \$2.4M. <button data-x=\"1\">Open</button>";
		$t    = ZANA_Customer_View::shown( $said );
		foreach ( array( '1,250', '900', '2.4', 'alex@example.com', '[', '<button', 'measure' ) as $gone ) {
			$this->assertStringNotContainsString( $gone, $t );
		}
		$this->assertStringContainsString( 'It is a good bench.', $t );
		$this->assertStringContainsString( "It costs \$\u{2026}, or \$\u{2026} used", $t );
		$this->assertStringContainsString( 'amounts are left out', $t );
		$this->assertSame( 'Oil it 2 times a year; 90% do not.', ZANA_Customer_View::shown( 'Oil it 2 times a year; 90% do not.' ) );
	}

	public function test_an_amount_the_customer_named_may_be_said_again(): void {
		list( $t, $n ) = ZANA_Customer_View::without_amounts( 'With $5,000 you have a choice; most spend $7,000.', 'My budget is $5000' );
		$this->assertSame( "With \$5,000 you have a choice; most spend \$\u{2026}.", $t );
		$this->assertSame( 1, $n );
	}

	public function test_a_notice_names_no_chat_from_before(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-push.php';
		$say = static function ( int $chat ): string { return ZANA_Push::answer_words( 1, $chat, 'Jordan Example, margin', 'research' ); };
		$this->assertStringContainsString( 'Jordan Example', $say( 12 ) );
		$GLOBALS['zdz_test_user_meta'][1][ ZANA_Customer_View::META ] = array( 'until' => self::NOW + 60, 'after' => 12 );
		$this->assertSame( 'Your deep research is ready.', $say( 12 ), 'it comes up on the screen a customer looks at' );
		$this->assertStringContainsString( 'Jordan Example', $say( 13 ), 'a chat they are in' );
	}

	/** However an answer writes a price: both ends of a range, another currency, in words, or as a bare figure after a word of a price. */
	public function test_no_price_is_left_whatever_way_it_is_written(): void {
		foreach ( array(
			'They start at $300-500.', 'From $300 to 500 each.', 'Between 300 and 500 dollars.', "It is $\u{200B}450.", 'It is $**450**.', 'It is ＄450.', '99 cents a foot.', '45¢ a foot.', 'Roughly four hundred dollars.', 'A few thousand bucks.',
			'It costs around 1,200 per window.', 'Expect to pay 300 or 450 for the oak one.', 'We charge 95 an hour.', 'Prices: small 450, large 900.', 'The large one costs 2000.', 'It is 300 €, or £250.', '500 SEK.', 'It is US$ 1,200.', '5,000 yen.', '450 U.S. dollars.', '1200,- each.',
		) as $said ) {
			list( $t, $n ) = ZANA_Customer_View::without_amounts( $said );
			$this->assertGreaterThan( 0, $n, $said );
			$this->assertDoesNotMatchRegularExpression( '/\d{2}|hundred|thousand/', $t, $said );
		}
		$this->assertSame( "They start at $\u{2026}.", ZANA_Customer_View::without_amounts( 'They start at $300-500.' )[0] );
	}

	public function test_what_is_no_price_stays(): void {
		foreach ( array(
			'It is 24 x 36 inches and holds 50 pounds.', 'The cost depends on size: 24 x 36 inches.', 'Charge the battery for 12 hours, to 80%.', 'For a quote, call 555-0100.', 'Call us for a price: 555-555-0142.', 'For a quote, call (555) 555-0142.', 'You will get a quote by May 12.',
			'We can quote at 10:30.', 'It pays for itself in 10 years.', 'Pay in 2 or 3 parts.', 'It has 3 coats of paint and lasts 15 to 20 years.', 'We have made 1,200 benches since 1998.', 'A deposit of 50% is usual.',
		) as $said ) {
			$this->assertSame( array( $said, 0 ), ZANA_Customer_View::without_amounts( $said ) );
		}
	}

	public function test_a_price_without_its_sign_beside_a_word_of_money_or_for_each(): void {
		$own = array( 120000 );
		foreach ( array( 'Total: 4,300.', 'The balance is 4300.', 'They owe 4,300.', 'We billed 4,300.', 'A deposit of 2150.', '4,300 each.', '4300 per lamp', 'It was sold for 4300.', '$1,200/4,300', '$1,200 plus 4,300' ) as $said ) {
			$this->assertDoesNotMatchRegularExpression( '/4,?300|2150/', ZANA_Customer_View::without_amounts( $said, '', $own )[0], $said );
		}
		$this->assertSame( "$\u{2026} each.", ZANA_Customer_View::without_amounts( '$4,300 each.' )[0], 'its sign goes with it' );
		foreach ( array( 'Your total is 1,200.', '1,200 each.', 'A total of 24 lamps.', '100 per cent wool', 'Turns 1200 per minute', 'It holds 150 per square foot.' ) as $said ) {
			$this->assertSame( array( $said, 0 ), ZANA_Customer_View::without_amounts( $said, '', $own ), $said );
		}
		$this->assertSame( array( 'Springfield 40, Northtown 22. Total: 62. About 120 each.', 0 ), ZANA_Customer_View::without_amounts( 'Springfield 40, Northtown 22. Total: 62. About 120 each.', '', array(), true ), 'on the shared device these are counts' );
	}

	public function test_a_range_the_customer_named_may_be_said_again(): void {
		$this->assertSame( array( 'For $300 to 500 there are two.', 0 ), ZANA_Customer_View::without_amounts( 'For $300 to 500 there are two.', 'something from 300 to 500' ) );
		$this->assertSame( array( "For $\u{2026} there are two.", 1 ), ZANA_Customer_View::without_amounts( 'For $300 to 900 there are two.', 'something from 300 to 500' ) );
	}

	public function test_amounts_are_read_as_the_business_writes_them(): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency_sign' => '€', 'number_format' => '1.234,56' ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( "Das kostet €\u{2026}.", ZANA_Customer_View::without_amounts( 'Das kostet 1.250,00 €.' )[0] );
		$this->assertSame( "Es sind €\u{2026}.", ZANA_Customer_View::without_amounts( 'Es sind 300 Euro.' )[0] );
	}
}
