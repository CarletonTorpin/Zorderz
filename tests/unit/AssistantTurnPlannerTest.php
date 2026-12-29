<?php
/**
 * Which figures a question needs, from the quick model (ZANA_Turn_Planner, ZANA_LLM_Client::quick_form()):
 *
 *   - the quick lane: only with a quick model of its own, inside the role's own time line, never when the role was given
 *     to another model or the chat is held to the primary one;
 *   - which questions are planned, and what the form holds: the rules, this person's lists, the day, the last few messages
 *     cut short, and nothing else of the turn;
 *   - a plan is used only when every request in it is allowed; anything else leaves the turn as it was;
 *   - whole turns through the real Ai router: the quick model plans, the charts run, the primary model writes the answer;
 *     "NONE", a failed call, a request off the lists, an allowance used up, the switch, and a count already in hand.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'ledger-rules', 'ledger-access', 'ledger-periods', 'count-words', 'count-route', 'turn-planner' ) as $zdz_test_plan_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_plan_f . '.php';
}

final class AssistantTurnPlannerTest extends TestCase {

	const PRIMARY = 'example-large-1';
	const QUICK   = 'example-small-1';
	const OTHER   = 'example-medium-1';
	const ASK     = 'How many jobs did we do each month this year?';
	const SPEC    = '[ZANA_CHARTS_RUN]{"measure":"jobs","periods":["this_year"],"grain":"month"}[/ZANA_CHARTS_RUN]';

	const VOCAB = array(
		'measures' => array( 'jobs', 'units' ), 'products' => array( 'Benches', 'Garden lamps' ), 'areas' => array( 'Northtown' ),
		'work_types' => array( 'Install' ), 'splits' => array( array( 'key' => 'product' ) ), 'salespeople' => array( 'JM' ), 'by_person' => true,
	);

	const USED = array( 'in' => 900, 'out' => 60 );

	/** @var array the specs the charts were asked to run */
	private $ran = array();

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_options']      = array(
			'zdz_model_slot_llm_primary' => self::PRIMARY,
			'zdz_model_slot_llm_quick'   => self::QUICK,
			'zdz_model_slot_llm_fallback' => self::OTHER,
			'zdz_llm_model_prices'       => array( self::PRIMARY => array( 3, 3.75, 6, 0.3, 15 ), self::QUICK => array( 1, 1.25, 2, 0.1, 5 ), self::OTHER => array( 2, 2.5, 4, 0.2, 10 ) ),
			'zdz_llm_budgets'            => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'          => ZDZ_LLM_Ledger::DB_VERSION,
		);
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'off'; };
		ZANA_Name_Variants::$map        = array();
		ZANA_Name_Variants::$word_class = false;
		ZANA_Company_Facts::$rows       = array();
		ZANA_Allowance::$today          = function () { return '2026-03-04'; };
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = self::VOCAB;
		$this->ran                   = array();
		ZANA_Charts_Tool::$invoke    = function ( $spec ) {
			$this->ran[] = $spec;
			return array( 'success' => true, 'title' => 'Jobs by month', 'measure' => 'jobs', 'columns' => array( 'period', 'value' ), 'rows' => array( array( '2026-01', 7 ), array( '2026-02', 9 ) ) );
		};
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		ZANA_Records::reset();
		ZANA_Records::$state_for        = null;
		ZANA_Records::$invoke           = null;
		ZANA_Name_Variants::$map        = null;
		ZANA_Name_Variants::$word_class = null;
		ZANA_Company_Facts::$rows       = null;
		ZANA_Allowance::$today          = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = null;
		ZANA_Charts_Tool::$invoke    = null;
		ZANA_LLM_Client::$decoder    = null;
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	private function router( array $answers ): Zdz_Test_Router {
		$r             = new Zdz_Test_Router();
		$r->clock      = (float) time();   // the client sets its deadlines by the clock on the wall
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( $answers, array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		$coder                    = $r->test_coder;
		ZANA_LLM_Client::$decoder = function ( $t ) use ( $coder ) { return $coder->decode( $t, true ); };
		return $r;
	}

	private static function models( Zdz_Test_Router $r ): array {
		return array_map( function ( $q ) { return (string) $q['model']; }, $r->fake->requests );
	}

	private static function said( array $request ): string {
		return (string) json_encode( $request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/* ─────────────────────────── the quick lane ─────────────────────────── */

	public function test_the_quick_lane_is_the_routers_own(): void {
		$this->assertSame( 30, ZANA_LLM_Client::form_seconds(), 'inside the role\'s line of 40 s' );
		$set = function ( array $options ) {
			$GLOBALS['zdz_test_options'] = $options + $GLOBALS['zdz_test_options'];
			return ZANA_LLM_Client::form_seconds();
		};
		$this->assertSame( 23, $set( array( 'zdz_llm_quick_lines' => array( 'classify' => 25 ) ) ) );
		$this->assertSame( 0, $set( array( 'zdz_llm_quick_lines' => array( 'classify' => 16 ) ) ), 'too short a time to answer in' );
		$this->assertSame( 30, $set( array( 'zdz_llm_quick_lines' => array(), 'zdz_llm_role_overrides' => array( 'classify' => self::USED ) ) ), 'the role is the quick model\'s already' );
		$this->assertSame( 0, $set( array( 'zdz_llm_role_overrides' => array( 'classify' => array( 'model' => self::OTHER ) ) ) ), 'the business gave the role to another model' );
		$this->assertSame( 0, $set( array( 'zdz_llm_role_overrides' => array( 'classify' => array( 'provider' => 'poe' ) ) ) ), 'or to another provider' );
		$this->assertSame( 0, $set( array( 'zdz_llm_role_overrides' => array(), 'zdz_model_slot_llm_quick' => self::PRIMARY ) ), 'one model for both: nothing quicker to ask' );
		$this->assertSame( 0, $set( array( 'zdz_model_slot_llm_quick' => '' ) ) );
		$set( array( 'zdz_model_slot_llm_quick' => self::QUICK ) );
		$GLOBALS['zdz_test_filters']['zana_llm_primary_only'] = function () { return true; };
		$this->assertSame( 0, ZANA_LLM_Client::form_seconds(), 'the chat is held to the primary model' );
	}

	/* ─────────────────────────── the question and the form ─────────────────────────── */

	public function test_which_questions_are_planned(): void {
		foreach ( array( self::ASK, 'Compare March with last March', 'What are our best selling products?', 'Top 5 towns', 'How did we do last year?', 'and in 2025?', 'Show me a chart of revenue', 'What percentage are repeat customers?', 'Which jobs had a replaced part?', 'sales by month' ) as $q ) {
			$this->assertTrue( ZANA_Turn_Planner::wants( $q ), $q );
		}
		foreach ( array( '', 'Thanks!', 'What is the best way to clean a wool rug?', 'Who should I ask about the van?', 'Rewrite this so it is friendlier', 'What do most people get wrong about paint?', str_repeat( 'Here are my notes about sales. ', 30 ), ZDZ_Ask_Context::FENCE_START . "\nsales 12\n" . ZDZ_Ask_Context::FENCE_END . "\nwhy?" ) as $q ) {
			$this->assertFalse( ZANA_Turn_Planner::wants( $q ), $q );
		}
	}

	public function test_the_form_holds_the_rules_the_lists_and_a_few_words_of_the_conversation(): void {
		$s = ZANA_Turn_Planner::system_text( self::VOCAB, false );
		list( $fixed, $rest ) = ZANA_LLM_Client::split_system( $s );
		$this->assertStringContainsString( 'You never answer the question', $fixed );
		$this->assertStringNotContainsString( 'Benches', $fixed, 'the part everyone shares holds nobody\'s lists' );
		$this->assertStringContainsString( 'Benches', $rest );
		$this->assertStringContainsString( 'TODAY: ', $rest );
		$this->assertStringNotContainsString( 'RECORDS:', $rest );
		$this->assertStringContainsString( 'RECORDS:', ZANA_Turn_Planner::system_text( self::VOCAB, true ) );

		$m = ZANA_Turn_Planner::messages( ' and last year? ', array(
			array( 'role' => 'user', 'content' => 'too long ago to matter' ),
			array( 'role' => 'user', 'content' => 'Jobs by month?' ),
			array( 'role' => 'assistant', 'content' => "Seven in January.\n\n<div class=\"zana-charts-chips\"><button data-zch=\"abc\">Chart 1</button></div>" ),
			array( 'role' => 'user', 'content' => str_repeat( 'long ', 300 ) ),
			array( 'role' => 'assistant', 'content' => '[ZDZ_EMAIL_DRAFT:Alex]Dear Alex[/ZDZ_EMAIL_DRAFT] [ZDZ_CONFIRM:0123456789abcdef0123456789abcdef]' ),
		) );
		$this->assertSame( array( 'user', 'assistant', 'user', 'user' ), array_column( $m, 'role' ), 'an empty message is left out' );
		$this->assertSame( array( 'Jobs by month?', "Seven in January.\n\nChart 1" ), array( $m[0]['content'], $m[1]['content'] ) );
		$this->assertLessThanOrEqual( ZANA_Turn_Planner::EARLIER_MAX + 2, mb_strlen( $m[2]['content'] ) );
		$this->assertSame( 'and last year?', $m[3]['content'] );
	}

	public function test_a_plan_is_used_only_when_all_of_it_is_allowed(): void {
		$c = function ( $said, $records = false ) { return ZANA_Turn_Planner::checked( $said, self::VOCAB, $records ); };
		$this->assertSame( self::SPEC, $c( "Here you go:\n" . self::SPEC . "\nThat should do." ), 'words around it are left out' );
		$this->assertSame( '[ZANA_CHARTS_RUN]{"measure":"units","filters":{"areas":["Northtown"]}}[/ZANA_CHARTS_RUN]', $c( '[ZANA_CHARTS_RUN]{"measure":"units","filters":{"areas":["Northtown"]},"why":"because"}[/ZANA_CHARTS_RUN]' ) );
		foreach ( array( '', 'NONE', 'There were 12 jobs.', '[ZANA_CHARTS_RUN]{"measure":[/ZANA_CHARTS_RUN]', '[ZANA_CHARTS_RUN]{"measure":"profit"}[/ZANA_CHARTS_RUN]',
			self::SPEC . '[ZANA_CHARTS_RUN]{"measure":"jobs","filters":{"areas":["Southport"]}}[/ZANA_CHARTS_RUN]', str_repeat( self::SPEC, 5 ),
			'[ZANA_RECORDS]{"op":"lines","words":["bracket"]}[/ZANA_RECORDS]' ) as $bad ) {
			$this->assertSame( '', $c( $bad ), $bad );
		}
		$look = '[ZANA_RECORDS]{"op":"lines","words":["bracket"]}[/ZANA_RECORDS]';
		$this->assertSame( self::SPEC . "\n" . $look, $c( $look . self::SPEC, true ) );
		$this->assertSame( '', $c( '[ZANA_RECORDS]{"op":"lines","words":["bracket"],"filters":{"areas":["Northtown","Southport"]}}[/ZANA_RECORDS]', true ), 'a place that is not on the list: the answer model decides' );
	}

	/* ─────────────────────────── whole turns ─────────────────────────── */

	public function test_the_quick_model_plans_and_the_primary_model_answers(): void {
		ZANA_Company_Facts::$rows = array( array( 'id' => 'opening_hours', 'category' => 'general', 'label' => 'Opening hours', 'value' => 'SECRET-FACT nine to five', 'tier_limit' => 'all' ) );
		$r   = $this->router( array( ZDZ_LLM_Fake::answer( self::SPEC, self::USED ), ZDZ_LLM_Fake::answer( 'Seven in January and nine in February.', array( 'in' => 4000, 'out' => 200 ) ) ) );
		$out = ZANA_Chat::send( 1, 0, self::ASK );

		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertStringContainsString( 'Seven in January and nine in February.', $out['answer'] );
		$this->assertSame( array( self::QUICK, self::PRIMARY ), self::models( $r ) );
		$this->assertSame( array( array( 'measure' => 'jobs', 'periods' => array( 'this_year' ), 'grain' => 'month' ) ), $this->ran, 'the charts ran once, as the plan asked' );

		$plan   = self::said( $r->fake->requests[0] );
		$answer = self::said( $r->fake->requests[1] );
		$this->assertStringContainsString( 'You plan one step', $plan );
		$this->assertStringContainsString( self::ASK, $plan );
		$this->assertStringNotContainsString( 'SECRET-FACT', $plan, 'the form holds nothing else of the turn' );
		$this->assertStringContainsString( 'SECRET-FACT', $answer );
		$this->assertStringContainsString( 'CHARTS RESULTS', $answer );
		$this->assertStringContainsString( '2026-02 | 9', $answer );

		$row    = $GLOBALS['wpdb']->rows( 'zana_turn_timings' )[0];
		$ledger = $GLOBALS['wpdb']->rows( 'zdz_llm_ledger' );
		$this->assertSame( array( 'ok', ZANA_Turn_Timings::clean_kind( 'plan+charts' ), self::PRIMARY ), array( $row['status'], $row['how'], $row['model'] ) );
		$this->assertSame( array( array( 'classify', self::QUICK ), array( 'chat', self::PRIMARY ) ), array_map( function ( $l ) { return array( $l['role'], $l['model'] ); }, $ledger ) );
		$this->assertEqualsWithDelta( array_sum( array_column( $ledger, 'usd_milli' ) ) / 1000, $row['usd'], 0.002, 'the turn\'s cost holds both calls' );
	}

	public function test_a_figure_in_the_servers_own_button_costs_the_answer_nothing(): void {
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) { return array( 'verified_figures' => array( '7' ) ) + (array) $d; };
		ZANA_Charts_Tool::$invoke = function () {
			return array( 'success' => true, 'title' => 'Jobs over $5,000.00', 'measure' => 'jobs', 'columns' => array( 'period', 'value' ), 'rows' => array( array( '2026', 7 ) ), 'spec_public' => array( 'measure' => 'jobs' ) );
		};
		$this->router( array( ZDZ_LLM_Fake::answer( self::SPEC, self::USED ), ZDZ_LLM_Fake::answer( 'Seven jobs.' ) ) );
		$out = ZANA_Chat::send( 1, 0, self::ASK );
		$this->assertStringContainsString( 'Jobs over $5,000.00', $out['answer'], 'the button is there' );
		$this->assertStringStartsWith( 'Seven jobs.', $out['answer'] );
		$this->assertSame( 'ok', $out['verdict'], 'and it was not read as a figure of the answer' );
		$this->assertStringNotContainsString( 'provisional', $out['answer'] );
	}

	public function test_without_a_plan_the_turn_is_as_it_was(): void {
		$asked = array( ZDZ_LLM_Fake::answer( self::SPEC ), ZDZ_LLM_Fake::answer( 'Seven, then nine.' ) );   // the answer model asks for the charts itself
		foreach ( array(
			'NONE'                 => ZDZ_LLM_Fake::answer( 'NONE', self::USED ),
			'off the lists'        => ZDZ_LLM_Fake::answer( '[ZANA_CHARTS_RUN]{"measure":"profit"}[/ZANA_CHARTS_RUN]', self::USED ),
			'an answer of its own' => ZDZ_LLM_Fake::answer( 'You did 400 jobs.', self::USED ),
		) as $why => $first ) {
			$this->ran       = array();
			$GLOBALS['wpdb'] = new Zdz_Test_Wpdb();
			$r               = $this->router( array_merge( array( $first ), $asked ) );
			$out             = ZANA_Chat::send( 1, 0, self::ASK );
			$this->assertStringContainsString( 'Seven, then nine.', $out['answer'], $why );
			$this->assertStringNotContainsString( '400', $out['answer'], $why );
			$this->assertSame( array( self::QUICK, self::PRIMARY, self::PRIMARY ), self::models( $r ), $why );
			$this->assertCount( 1, $this->ran, $why );
			$this->assertStringNotContainsString( '400 jobs', self::said( $r->fake->requests[1] ), $why . ': the answer model never sees it' );
			$row = $GLOBALS['wpdb']->rows( 'zana_turn_timings' )[0];
			$this->assertSame( ZANA_Turn_Timings::clean_kind( 'model+charts' ), $row['how'], $why );
		}
	}

	public function test_a_failed_plan_costs_the_person_nothing_but_the_wait(): void {
		$busy = new WP_Error( 'zdz_llm_overloaded', 'x', array( 'kind' => 'overloaded', 'status' => 529, 'ran' => false ) );
		$r    = $this->router( array( $busy, $busy, $busy, ZDZ_LLM_Fake::answer( 'We did fine.' ), ZDZ_LLM_Fake::answer( 'We did fine.' ) ) );
		$out  = ZANA_Chat::send( 1, 0, 'How did we do last year?' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertStringContainsString( 'We did fine.', $out['answer'] );
		$this->assertSame( self::PRIMARY, self::models( $r )[ count( $r->fake->requests ) - 1 ] );
	}

	public function test_what_is_never_planned(): void {
		$answer = ZDZ_LLM_Fake::answer( 'Fine.' );
		$first  = function ( string $ask ) use ( $answer ) {
			$GLOBALS['wpdb'] = new Zdz_Test_Wpdb();
			$r               = $this->router( array( $answer, $answer ) );
			ZANA_Chat::send( 1, 0, $ask );
			return self::models( $r )[0] ?? 'nothing sent';
		};
		$this->assertSame( self::QUICK, $first( self::ASK ) );
		$this->assertSame( self::PRIMARY, $first( 'Thanks, that helps' ), 'not about figures' );
		$this->assertSame( self::PRIMARY, $first( 'Write Alex an email about our sales by month' ), 'an e-mail to write' );
		ZANA_Charts_Tool::$vocab_for = array();
		$this->assertSame( self::PRIMARY, $first( self::ASK ), 'no charts for this person' );
		ZANA_Charts_Tool::$vocab_for                             = self::VOCAB;
		$GLOBALS['zdz_test_options'][ ZANA_Turn_Planner::OPTION ] = '0';
		$this->assertSame( self::PRIMARY, $first( self::ASK ), 'switched off' );
		$GLOBALS['zdz_test_filters'][ ZANA_Turn_Planner::OPTION ] = function () { return true; };
		$this->assertSame( self::QUICK, $first( self::ASK ), 'a filter has the last word' );
		$GLOBALS['zdz_test_options']['zdz_model_slot_llm_quick'] = '';
		$this->assertSame( self::PRIMARY, $first( self::ASK ), 'no quick model here' );
	}

	public function test_a_count_already_in_hand_is_not_planned_again(): void {
		ZANA_Ledger_Access::$context = function ( $uid ) { return array( 'user_id' => $uid, 'tier' => 'admin', 'revenue' => true, 'others' => true ); };
		ZANA_Count_Words::$items     = array( 'desk-lamp' => array( 'display_name' => 'Desk lamp', 'aliases' => array(), 'unit_noun_singular' => 'lamp', 'unit_noun_plural' => 'lamps', 'subtype' => '' ) );
		ZANA_Count_Route::$invoke    = function () { return array( 'success' => true, 'error' => '', 'date_basis' => 'issued', 'counts' => array( 'desk-lamp' => 30 ), 'units_total' => 30, 'job_count' => 10, 'unclassified_lines' => 0 ); };
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = array( 'ZANA_Count_Route', 'data_context' );
		try {
			$r   = $this->router( array( ZDZ_LLM_Fake::answer( 'You sold 30, by invoice date. A quiet spring.' ) ) );
			$out = ZANA_Chat::send( 1, 0, 'How many desk lamps did we sell in 2025 and was that a good year?' );
			$this->assertSame( array( self::PRIMARY ), self::models( $r ), 'one call: the answer, with the count in its data' );
			$this->assertStringContainsString( 'PIECE COUNT in 2025', self::said( $r->fake->requests[0] ) );
			$this->assertStringContainsString( 'You sold 30', $out['answer'] );
			$this->assertSame( array(), $this->ran );
		} finally {
			ZANA_Ledger_Access::$context = null;
			ZANA_Ledger_Access::flush();
			ZANA_Count_Words::$items  = null;
			ZANA_Count_Route::$invoke = null;
			ZANA_Count_Route::reset();
		}
		$this->assertFalse( ZANA_Count_Route::counted() );
	}

	public function test_an_allowance_used_up_sends_nothing(): void {
		$GLOBALS['zdz_test_options'][ ZANA_Allowance::OPTION ] = 1;
		$GLOBALS['zdz_test_user_meta'][2]                      = array( ZANA_Allowance::META => '2026-03-04', ZANA_Allowance::META_MILLI => 5000 );
		$GLOBALS['zdz_test_current_user']                      = 2;
		$this->assertNotNull( ZANA_Allowance::refusal( 2 ) );
		$r   = $this->router( array( ZDZ_LLM_Fake::answer( self::SPEC ), ZDZ_LLM_Fake::answer( 'x' ) ) );
		$out = ZANA_Chat::send( 2, 0, self::ASK );
		$this->assertFalse( $out['ok'] );
		$this->assertSame( ZANA_Allowance::refusal( 2 ), $out['error'] );
		$this->assertSame( array(), $r->fake->requests );
		$this->assertSame( array(), $this->ran );
	}
}
