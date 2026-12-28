<?php
/**
 * Whole chat turns that read the site's own copy of the billing system first (ZANA_Chat with ZANA_Copy_First):
 *
 *   - a question the ledger takes whole is answered by rule: no model, no cost, the turn kept as a "ledger" route;
 *   - any other question about a date range reaches the model with that range's figures, fenced, and an answer that
 *     quotes them passes the outbound gate; the turn says its figures came from the copy;
 *   - a follow-up reads the range of the question before it;
 *   - a message sent while an earlier answer is still being written is read by its own words, by every reader.
 *
 * Invented data only; the real Ai router with a scripted provider.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatCopyFirstTurnTest extends TestCase {

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array( 'zdz_analytics_data_context' => array( 'ZANA_Copy_First', 'data_context' ) );
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		ZANA_Records::reset();
		ZANA_Records::$state_for     = function () { return 'off'; };
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = array();
		ZANA_Vault_Links::$base      = 'https://app.example.com';
		ZANA_Vault_Links::$hosts     = array( 'app.example.com' );
		ZDZ_Capabilities::flush();
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage = function () {
			$k = array( 'rows' => 3, 'complete' => true, 'loaded_from' => 2024, 'caught_up_at' => '2026-06-15 14:40:00', 'last_error' => false, 'relabelling' => false );
			return array( 'invoices' => $k, 'estimates' => $k );
		};
		$rows = array();
		foreach ( array( array( '2026-05-04', 1200, 'Riverton' ), array( '2026-05-20', 300.5, 'Midvale' ), array( '2026-04-10', 80, 'Riverton' ) ) as $i => $d ) {
			$rows[] = array( 'id' => $i + 1, 'd' => $d[0], 'amount' => $d[1], 'paid' => $d[1], 'outstanding' => 0, 'paid_date' => $d[0], 'due_date' => $d[0], 'customer_id' => $i + 1, 'customer_name' => 'Example Co ' . $i, 'city' => $d[2], 'zip' => '', 'vis_state' => 0, 'status' => 4, 'lead_source' => '', 'rep_code' => '', 'mix' => '', 'brands' => '' );
		}
		ZANA_Ledger_Figures::$rows = function ( $kind ) use ( $rows ) { return 'invoices' === $kind ? $rows : array(); };
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger::$fb             = null;
		ZANA_Ledger::$ns             = null;
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = null;
		ZANA_Records::reset();
		ZANA_Records::$state_for     = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = null;
		ZANA_LLM_Client::$decoder    = null;
		ZANA_Allowance::$today       = null;
		ZANA_Vault_Links::$hosts     = null;
		ZANA_Vault_Links::$base      = null;
		ZANA_Page_Nav::reset( null );
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_Capabilities::flush();
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'],
			$GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	private function router( array $answers ) {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_model_slot_llm_primary' => 'example-large-1',
			'zdz_llm_model_prices'       => array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ) ),
			'zdz_llm_budgets'            => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'          => ZDZ_LLM_Ledger::DB_VERSION,
		);
		ZANA_Allowance::$today = function () { return '2026-06-15'; };
		$r             = new Zdz_Test_Router();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( $answers, array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		return $r;
	}

	private static function sent( $router, int $i = 0 ): string {
		return json_encode( $router->fake->requests[ $i ] ?? array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	public function test_a_question_the_ledger_takes_whole_needs_no_model(): void {
		$router = $this->router( array() );
		$out    = ZANA_Chat::send( 1, 0, 'How much did we sell last month?' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertSame( array( 'ledger', 'confirmed', 'ok' ), array( $out['route'], $out['tier'], $out['verdict'] ) );
		$this->assertStringContainsString( '**$1,500.50** from 2 jobs', $out['answer'] );
		$this->assertSame( array(), $router->fake->requests );
		$rows = $GLOBALS['wpdb']->rows( 'zana_turn_timings' );
		$this->assertSame( array( 'ledger', 'route', 'ok' ), array( $rows[0]['kind'], $rows[0]['how'], $rows[0]['status'] ) );
	}

	public function test_any_other_question_about_a_range_reaches_the_model_with_its_figures(): void {
		$router = $this->router( array( ZDZ_LLM_Fake::answer( 'May came to $1,500.50 over 2 jobs, most of it in Riverton ($1,200.00).' ) ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertCount( 1, $router->fake->requests );
		$sent = self::sent( $router );
		$this->assertStringContainsString( '=== INVOICES: May 2026', $sent );
		$this->assertStringContainsString( 'complete up to 2:40 pm UTC', $sent );
		$this->assertStringContainsString( 'By town: Riverton 1 = $1,200.00; Midvale 1 = $300.50.', $sent );
		$this->assertLessThan( strpos( $sent, '=== INVOICES: May 2026' ), strpos( $sent, ZDZ_Ask_Context::FENCE_START ), 'inside the data fence' );
		$this->assertSame( array( 'ok', 'derived' ), array( $out['verdict'], $out['tier'] ), 'the server computed what the answer quotes' );
		$this->assertSame( 'May came to $1,500.50 over 2 jobs, most of it in Riverton ($1,200.00).', $out['answer'], 'nothing added under it' );
		$rows = $GLOBALS['wpdb']->rows( 'zana_turn_timings' );
		$this->assertSame( ZANA_Turn_Timings::clean_kind( 'model+copy' ), $rows[0]['how'] );
	}

	public function test_a_follow_up_reads_the_range_of_the_question_before_it(): void {
		$router = $this->router( array( ZDZ_LLM_Fake::answer( 'Riverton.' ), ZDZ_LLM_Fake::answer( 'Hello.' ) ) );
		$out    = ZANA_Chat::send( 1, 0, 'and which towns sold best, would you say?', array( 'history' => array(
			array( 'role' => 'user', 'content' => 'why was revenue lower in April' ),
			array( 'role' => 'assistant', 'content' => 'It was $80.00 in April.' ),
		) ) );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertStringContainsString( '=== INVOICES: April 2026', self::sent( $router ) );
		ZANA_Chat::send( 1, 0, 'Good morning' );
		$this->assertStringNotContainsString( '=== INVOICES', self::sent( $router, 1 ) );
		$rows = $GLOBALS['wpdb']->rows( 'zana_turn_timings' );
		$this->assertSame( 'model', $rows[1]['how'] );
	}

	/** The chat may hold a question whose answer is still being written: the next message is not wrapped in it. */
	public function test_a_message_sent_before_the_last_answer_came_is_read_by_its_own_words(): void {
		$waiting = array( 'history' => array(
			array( 'role' => 'user', 'content' => 'How much did we sell in April?' ),
			array( 'role' => 'assistant', 'content' => 'It was $80.00 in April.' ),
			array( 'role' => 'user', 'content' => 'Search my inbox for the email I sent to Riley' ),   // no answer yet
		) );
		$router = $this->router( array( ZDZ_LLM_Fake::answer( 'May came to $1,500.50.' ) ) );
		$out    = ZANA_Chat::send( 1, 0, 'How much did we sell last month?', $waiting );
		$this->assertSame( 'ledger', $out['route'] ?? '', 'a question about sales is no question about mail: ' . json_encode( $out ) );
		$seen = array();
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d, $message, $uid, $ctx ) use ( &$seen ) {
			$seen[] = $message;
			return ZANA_Copy_First::data_context( $d, $message, $uid, $ctx );
		};
		$ask = 'Explain our revenue in May by town, please';
		$out = ZANA_Chat::send( 1, 0, $ask, $waiting );
		$this->assertArrayNotHasKey( 'route', $out );
		$this->assertSame( array( $ask ), $seen, 'what the data is chosen by' );
		$sent = $router->fake->requests[0]['messages'];
		$last = end( $sent )['content'];
		$last = is_array( $last ) ? end( $last )['text'] : $last;
		$this->assertSame( "Search my inbox for the email I sent to Riley\n\n" . $ask, $last, 'the model reads both messages as they were typed, with no word of ours around them' );
		$rows = $GLOBALS['wpdb']->rows( 'zana_messages' );
		$this->assertContains( $ask, array_column( $rows, 'body' ), 'what is kept' );
		foreach ( array( 'my mail' => 'email_task', 'declined' => 'declined' ) as $what => $key ) {
			$this->assertEmpty( ZANA_Mail_Route::plan( 1, $ask, $waiting['history'], array() )[ $key ] ?? null, $what );
		}
	}
}
