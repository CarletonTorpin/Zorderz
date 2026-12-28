<?php
/**
 * A second look at an answer (ZANA_Second_Look): off as shipped; which answers it is for; what the second model is given
 * and what of its reply is believed; whole turns through the real Ai router, where an answer is found right, written
 * again once, or marked; and the daily allowance.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'ledger-rules', 'ledger-access', 'ledger-periods', 'count-words', 'count-route', 'turn-planner', 'second-look' ) as $zdz_test_look_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_look_f . '.php';
}

final class ChatSecondLookTest extends TestCase {

	const PRIMARY = 'example-large-1';
	const QUICK   = 'example-small-1';
	const ASK     = 'Compare the jobs of January and February this year';
	const SPEC    = '[ZANA_CHARTS_RUN]{"measure":"jobs","periods":["this_year"],"grain":"month"}[/ZANA_CHARTS_RUN]';
	const RIGHT   = 'January had 700 jobs and February had 900 jobs, so February was ahead.';
	const WRONG   = 'January had 900 jobs and February had 700 jobs, so January was ahead.';
	const FOUND   = '{"findings":[{"kind":"figure","quote":"January had 900 jobs","reason":"The data shows 700 jobs for January."}]}';
	const USED    = array( 'in' => 900, 'out' => 60 );

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array( 'zana_quick_planner' => function () { return false; } );
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		$GLOBALS['zdz_test_options']      = array(
			'zdz_model_slot_llm_primary'  => self::PRIMARY,
			'zdz_model_slot_llm_quick'    => self::QUICK,
			'zdz_model_slot_llm_fallback' => 'example-medium-1',
			'zdz_llm_model_prices'        => array( self::PRIMARY => array( 3, 3.75, 6, 0.3, 15 ), self::QUICK => array( 1, 1.25, 2, 0.1, 5 ), 'example-medium-1' => array( 2, 2.5, 4, 0.2, 10 ) ),
			'zdz_llm_budgets'             => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'           => ZDZ_LLM_Ledger::DB_VERSION,
			ZANA_Second_Look::OPTION      => 'all',
		);
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'off'; };
		ZANA_Name_Variants::$map        = array();
		ZANA_Name_Variants::$word_class = false;
		ZANA_Company_Facts::$rows       = array();
		ZANA_Allowance::$today          = function () { return '2026-03-04'; };
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'areas' => array(), 'work_types' => array(), 'splits' => array(), 'salespeople' => array(), 'by_person' => true );
		ZANA_Charts_Tool::$invoke    = function () {
			return array( 'success' => true, 'title' => 'Jobs by month', 'measure' => 'jobs', 'columns' => array( 'period', 'value' ), 'rows' => array( array( '2026-01', 700 ), array( '2026-02', 900 ) ) );
		};
		ZDZ_Capabilities::flush();
		ZANA_Second_Look::reset();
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
		ZANA_Second_Look::reset();
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	private function turn( array $said, string $ask = self::ASK ): array {
		$r             = new Zdz_Test_Router();
		$r->clock      = (float) time();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( array_map( function ( $t ) { return is_array( $t ) ? $t : ZDZ_LLM_Fake::answer( $t, self::USED ); }, $said ), array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		$coder                    = $r->test_coder;
		ZANA_LLM_Client::$decoder = function ( $t ) use ( $coder ) { return $coder->decode( $t, true ); };
		$out = ZANA_Chat::send( 1, 0, $ask );
		return array( $out, array_map( function ( $q ) { return (string) $q['model']; }, $r->fake->requests ), array_map( function ( $q ) { return (string) json_encode( $q, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ); }, $r->fake->requests ) );
	}

	/* ─────────────────────────── whole turns ─────────────────────────── */

	public function test_off_as_shipped(): void {
		unset( $GLOBALS['zdz_test_options'][ ZANA_Second_Look::OPTION ] );
		$this->assertSame( 'off', ZANA_Second_Look::mode() );
		list( $out, $models ) = $this->turn( array( self::SPEC, self::WRONG ) );
		$this->assertTrue( $out['ok'] );
		$this->assertSame( array( self::PRIMARY, self::PRIMARY ), $models );
		$this->assertStringNotContainsString( 'Second look', $out['answer'] );
	}

	public function test_an_answer_that_is_right_says_that_it_was_looked_at(): void {
		list( $out, $models, $sent ) = $this->turn( array( self::SPEC, self::RIGHT, '{"findings":[]}' ) );
		$this->assertSame( array( self::PRIMARY, self::PRIMARY, self::QUICK ), $models, json_encode( $out ) );
		$this->assertStringStartsWith( self::RIGHT, $out['answer'] );
		$this->assertStringContainsString( 'found nothing to correct', $out['answer'] );
		$this->assertStringContainsString( 'You check one answer', $sent[2] );
		$this->assertStringContainsString( '2026-02 | 900', $sent[2], 'the data the answer was written from' );
		$this->assertStringContainsString( self::RIGHT, $sent[2] );
		$this->assertStringContainsString( self::ASK, $sent[2] );
	}

	public function test_a_wrong_figure_has_the_answer_written_again_once(): void {
		list( $out, $models, $sent ) = $this->turn( array( self::SPEC, self::WRONG, self::FOUND, self::RIGHT ) );
		$this->assertSame( array( self::PRIMARY, self::PRIMARY, self::QUICK, self::PRIMARY ), $models );
		$this->assertStringStartsWith( self::RIGHT, $out['answer'] );
		$this->assertStringContainsString( 'it was written again', $out['answer'] );
		$this->assertStringContainsString( "\u{201C}January had 900 jobs\u{201D}: The data shows 700 jobs for January.", $out['answer'] );
		$this->assertStringContainsString( 'The data shows 700 jobs for January.', $sent[3] );
		$this->assertSame( 'ok', $out['verdict'] );
		$this->assertFalse( $out['cut_off'] );
	}

	public function test_an_answer_that_cannot_be_written_again_is_marked(): void {
		list( $out ) = $this->turn( array( self::SPEC, self::WRONG, self::FOUND, self::SPEC ) );
		$this->assertStringStartsWith( self::WRONG, $out['answer'], 'a request for more data is no answer' );
		$this->assertStringContainsString( 'doubts this', $out['answer'] );
		$this->assertStringContainsString( 'The data shows 700 jobs for January.', $out['answer'] );
	}

	public function test_what_cannot_be_read_claims_nothing(): void {
		list( $out, $models ) = $this->turn( array( self::SPEC, self::WRONG, 'It looks fine to me.' ) );
		$this->assertCount( 3, $models );
		$this->assertStringNotContainsString( 'Second look', $out['answer'] );
	}

	public function test_a_turn_without_the_businesss_figures_is_not_looked_at(): void {
		list( , $models ) = $this->turn( array( 'Paint it twice; 100% of people forget that.' ), 'What do most people get wrong about paint?' );
		$this->assertSame( array( self::PRIMARY ), $models );
	}

	public function test_with_no_allowance_left_the_answer_stands(): void {
		$GLOBALS['zdz_test_options']['zana_ai_allowance'] = 0.001;
		$GLOBALS['zdz_test_user_roles'][1]                = array( 'zdz_sales' );
		list( $out, $models ) = $this->turn( array( self::WRONG, self::FOUND ), 'How many jobs?' );
		$this->assertSame( array( self::PRIMARY ), $models, json_encode( $out ) );
	}

	/* ─────────────────────────── the parts ─────────────────────────── */

	public function test_which_answers_are_complex(): void {
		$s = function ( string $q, string $a = 'About 5.', array $h = array() ) { return ZANA_Second_Look::score( $q, $a, $h ); };
		$this->assertSame( 0, $s( 'How many jobs in march?' ) );
		$this->assertSame( 2, $s( 'Compare march with april' ) );
		$this->assertGreaterThanOrEqual( 3, $s( 'compare 2024 and 2025' ), 'two years' );
		$many = str_repeat( 'We did 700 jobs. ', 9 );
		$this->assertSame( 1, $s( 'How many jobs in march?', $many ) );
		$this->assertSame( -1, $s( 'try again' ) );
		$this->assertSame( 1, $s( 'Compare march with april', 'About 5.', array( array( 'role' => 'user', 'content' => 'compare march with april' ), array( 'role' => 'assistant', 'content' => 'x' ) ) ) );
	}

	public function test_when_it_is_due(): void {
		$check = array( 'records' => true );
		$due   = function ( array $c, int $left = 100, string $a = '700 jobs' ) { return ZANA_Second_Look::due( 'How many jobs?', $a, array(), $c, $left ); };
		$this->assertTrue( $due( $check ) );
		$this->assertFalse( $due( $check, 20 ), 'too little time left' );
		$this->assertFalse( $due( array( 'records' => false ) ) );
		$this->assertFalse( $due( $check + array( 'figures' => 'skip' ) ), 'an estimate being made' );
		$this->assertFalse( $due( $check, 100, 'Quite a few.' ) );
		$GLOBALS['zdz_test_options'][ ZANA_Second_Look::OPTION ] = 'complex';
		$this->assertFalse( $due( $check ) );
		$this->assertTrue( ZANA_Second_Look::due( 'compare 2024 and 2025', '700 jobs', array(), $check, 100 ) );
	}

	public function test_only_what_quotes_the_answer_is_believed(): void {
		$one = function ( array $f, string $answer = self::WRONG ) { return ZANA_Second_Look::findings( (string) json_encode( array( 'findings' => array( $f ) ) ), $answer ); };
		$ok  = array( 'kind' => 'figure', 'quote' => 'January had 900 jobs', 'reason' => 'It had 700.' );
		$this->assertSame( array( $ok ), $one( $ok ) );
		$this->assertSame( array( $ok ), $one( $ok, '**January** had 900 jobs.' ), 'marks around the words do not matter' );
		$this->assertSame( array(), $one( array( 'quote' => 'March had 900 jobs' ) + $ok ) );
		$this->assertSame( array(), $one( array( 'kind' => 'style' ) + $ok ) );
		$this->assertSame( array(), $one( array( 'reason' => '' ) + $ok ) );
		$this->assertNull( ZANA_Second_Look::findings( 'fine', self::WRONG ) );
		$this->assertNull( ZANA_Second_Look::findings( '{"verdict":"clean"}', self::WRONG ) );
		$got = $one( array( 'reason' => '<b>See</b> [here](https://example.com/x) [ZDZ_CONFIRM:0123456789abcdef0123456789abcdef]' ) + $ok );
		$this->assertDoesNotMatchRegularExpression( '/[<\[\]]|https/', $got[0]['reason'] );
	}

	public function test_data_that_is_too_long_keeps_the_parts_the_answer_is_about(): void {
		$parts = "=== TOWNS ===\n" . str_repeat( "Springfield: 1 job\n", 200 ) . "=== MONTHS ===\n2026-01: 700 jobs\n2026-02: 900 jobs\n=== PEOPLE ===\n" . str_repeat( "Sam: 2 jobs\n", 200 );
		$got   = ZANA_Second_Look::data( array( $parts ), self::RIGHT, 2000 );
		$this->assertLessThanOrEqual( 2100, mb_strlen( $got ) );
		$this->assertStringContainsString( '2026-02: 900 jobs', $got );
		$this->assertStringContainsString( '[LEFT OUT: TOWNS]', $got );
		$this->assertStringContainsString( '[LEFT OUT: PEOPLE]', $got );
		$this->assertStringNotContainsString( 'LEFT OUT', ZANA_Second_Look::data( array( $parts ), self::RIGHT ) );
	}

	public function test_an_earlier_answer_goes_to_the_model_without_the_line(): void {
		list( $out ) = $this->turn( array( self::SPEC, self::WRONG, self::FOUND, self::RIGHT ) );
		$this->assertSame( self::RIGHT, ZANA_Second_Look::without( $out['answer'] ) );
		list( $out ) = $this->turn( array( self::SPEC, self::RIGHT, '{"findings":[]}' ) );
		$this->assertSame( self::RIGHT, ZANA_Second_Look::without( $out['answer'] ) );
		$this->assertSame( self::RIGHT . "\n\nA line below.", ZANA_Second_Look::without( $out['answer'] . "\n\nA line below." ) );
		$this->assertSame( self::RIGHT, ZANA_Second_Look::without( self::RIGHT ) );
	}
}
