<?php
/**
 * The drafts written from an estimate's row, through the platform's Ai router as it ships and a scripted provider: the
 * router takes the request as it is made (caller, role, shape, deadline), the customer's details are coded before
 * anything leaves, and what the router refuses reaches the person in its own words.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/llm-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-reach-words.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-reach.php';

final class EstimateReachRouterTest extends TestCase {

	const FACTS = array(
		'first_name' => 'Riley', 'number' => '1001', 'sent_on' => 'Jan 5', 'days' => 6, 'opened' => true, 'lines' => array( 'Widget 12x24' ),
		'stage' => 'due', 'sender_first' => 'Alex', 'sender_phone' => '555-0142',
	);
	const MAIL  = array( 'subject' => 'Estimate 1001, sent January 5', 'body' => "Hi Riley,\n\nEstimate 1001 is for the widget. Is there anything you would like changed?\n\nAlex" );

	/** @var Zdz_Test_Router */
	private $r;
	/** @var float|null when this process began, put back after each test */
	private $was = null;

	protected function setUp(): void {
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_current_user'] = 11;
		$GLOBALS['zdz_test_options']      = array(
			'zdz_model_slot_llm_primary' => 'example-large-1',
			'zdz_llm_model_prices'       => array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ) ),
			'zdz_llm_budgets'            => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'          => ZDZ_LLM_Ledger::DB_VERSION,
		);
		$this->r             = new Zdz_Test_Router();
		$this->r->test_coder = new Zdz_Test_Coder();
		$r                   = $this->r;
		ZDZ_LLM_Ledger::$now = static function () use ( $r ) {
			return (int) $r->clock;
		};
		ZDZ_LLM_Ledger::forget();
		$this->was                     = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
		$_SERVER['REQUEST_TIME_FLOAT'] = $r->clock;
		ZEST_Reach_Words::$clock       = static function () use ( $r ) {
			return (float) $r->clock;
		};
		ZEST_Reach_Words::$llm         = static function ( $role, $request, $ctx ) use ( $r ) {
			return $r->handle( $role, $request, $ctx );
		};
		ZEST_Reach_Words::start_deadline();
	}

	protected function tearDown(): void {
		$_SERVER['REQUEST_TIME_FLOAT'] = $this->was;
		ZEST_Reach_Words::$clock       = null;
		ZEST_Reach_Words::$llm         = null;
		ZDZ_LLM_Ledger::$now           = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_current_user'] );
	}

	private function script( ...$answers ): ZDZ_LLM_Fake {
		$r = $this->r;
		return $this->r->fake = new ZDZ_LLM_Fake( $answers, array(), static function ( $s ) use ( $r ) {
			$r->clock += $s;
		} );
	}

	private static function said( array $json, int $secs = 2 ): array {
		return array( 'text' => (string) json_encode( $json ), 'json' => $json, 'secs' => $secs );
	}

	private function write( string $kind = 'email' ): array {
		return ZEST_Reach_Words::write( $kind, ZEST_Reach_Words::voice(), self::FACTS, array( 'Opening: "Checking on Riley Example"' ) );
	}

	public function test_the_router_takes_the_request_and_the_customer_never_leaves_in_the_clear(): void {
		$fake = $this->script( self::said( self::MAIL ) );
		$res  = $this->write();
		$this->assertSame( self::MAIL + array( 'model' => 'example-large-1' ), $res );

		$sent = $fake->requests[0];
		$this->assertSame( array( 'example-large-1', ZEST_Reach_Words::MAX_OUTPUT, false ), array( $sent['model'], $sent['max_output'], $sent['web'] ) );
		$this->assertSame( ZEST_Reach_Words::schema_for( 'email' ), $sent['json_schema'] );
		$this->assertStringContainsString( ZEST_Reach_Words::FLOOR, $sent['system_prefix'] . $sent['system'] );
		$all = (string) json_encode( $sent, JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( 'Estimate number: 1001', $all );
		foreach ( array( '555-0142', 'Riley Example' ) as $private ) {
			$this->assertStringNotContainsString( $private, $all );
		}
		$rows = $GLOBALS['wpdb']->rows( 'zdz_llm_ledger' );
		$this->assertSame( array( 1, 'estimate-creator', 'write', 'ok' ), array( count( $rows ), $rows[0]['caller'], $rows[0]['role'], $rows[0]['outcome'] ) );
	}

	public function test_a_gap_is_asked_about_once_more_and_a_text_has_no_subject(): void {
		$fake = $this->script( self::said( array( 'subject' => 'Estimate 1001', 'body' => 'Hi [name], hello.' ) ), self::said( self::MAIL ) );
		$this->assertSame( self::MAIL['body'], $this->write()['body'] );
		$this->assertStringContainsString( 'left a [bracketed] gap', (string) json_encode( $fake->requests[1]['messages'] ) );

		$fake = $this->script( self::said( array( 'body' => "Hi Riley, this is Alex.\nAny questions?" ) ) );
		$this->assertSame( array( '', 'Hi Riley, this is Alex. Any questions?' ), array_values( array_slice( $this->write( 'text' ), 0, 2 ) ) );
		$this->assertSame( array( 'body' ), $fake->requests[0]['json_schema']['required'] );
	}

	public function test_what_the_router_refuses_is_said_in_its_words(): void {
		$fake = $this->script( self::said( self::MAIL ) );
		$GLOBALS['zdz_test_options']['zdz_model_slot_llm_primary'] = '';
		$this->assertStringContainsString( 'No Ai model is set', $this->write()['error'] );
		$GLOBALS['zdz_test_options']['zdz_model_slot_llm_primary'] = 'example-large-1';
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices']       = array();
		$this->assertStringContainsString( 'no prices for this Ai model', $this->write()['error'] );
		$this->assertSame( array(), $fake->requests, 'nothing was sent' );
	}

	public function test_an_ai_that_takes_too_long_is_not_waited_for(): void {
		$this->r->clock += ZEST_Reach_Words::DEADLINE_S;   // the request's time is up before it is asked
		$fake = $this->script( self::said( self::MAIL ) );
		$this->assertSame( 'The Ai is busy or did not answer in time. Try again in a minute.', $this->write()['error'] );
		$this->assertSame( array(), $fake->requests );
	}
}
