<?php
/**
 * Whole chat turns whose answers must reach the person: records talked about, a document's prices, sums of the figures
 * the turn read, an app's own answer, a letter. And the ones that must not: an amount nothing backs, on a turn that read
 * the business's records, and the assistant saying it did what only a press of Confirm does.
 *
 * Invented data only; the real Ai router with a scripted provider.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

final class ChatAnswersReachTest extends TestCase {

	/** The harness of a whole turn is the same as in ChatCopyFirstTurnTest, with this file's own data. */
	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array();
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
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Ledger_Access::$context = null;
		ZANA_Copy_First::reset();
		ZANA_Records::reset();
		ZANA_Records::$state_for     = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for = null;
		ZANA_LLM_Client::$decoder    = null;
		ZANA_Allowance::$today       = null;
		ZANA_Vault_Links::$hosts     = null;
		ZANA_Vault_Links::$base      = null;
		ZANA_Actions::$why_not       = null;
		ZANA_Actions::$get           = null;
		ZANA_Actions::$invoke        = null;
		ZANA_Actions::reset();
		ZANA_Page_Nav::reset( null );
		ZDZ_Core_LLM::set_instance( null );
		ZDZ_Capabilities::flush();
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'],
			$GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	private function ask( string $question, string $says, array $opts = array(), ?array $data = null ): array {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_model_slot_llm_primary' => 'example-large-1',
			'zdz_llm_model_prices'       => array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ) ),
			'zdz_llm_budgets'            => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'          => ZDZ_LLM_Ledger::DB_VERSION,
		);
		if ( null !== $data ) {
			$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) use ( $data ) { return $data + (array) $d; };
		}
		ZANA_Allowance::$today = function () { return '2026-06-15'; };
		$r             = new Zdz_Test_Router();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( $says ) ), array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		$out = ZANA_Chat::send( 1, 0, $question, $opts );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		return $out;
	}

	/** @dataProvider ordinary */
	public function test_an_ordinary_answer_reaches_the_person_whole( string $question, string $says, ?array $data = null ): void {
		$out = $this->ask( $question, $says, array(), $data );
		$this->assertSame( array( 'ok', $says ), array( $out['verdict'], $out['answer'] ) );
	}

	public static function ordinary(): array {
		$doc = array( 'text' => "=== KNOWLEDGE VAULT ===\nWarranty: a repair costs \$35 in the first year, \$45 in the second, and \$60 after that." );
		$may = array( 'text' => 'INVOICES, May: Alex Example $1,200.00 paid; Blake Example $300.50 paid; Casey Example $80.00 open.', 'verified_figures' => array( '$1,200.00', '$300.50', '$80.00' ), 'records' => true );
		return array(
			'what is paid'         => array( 'Which of our invoices from Alex are settled?', 'Two are paid and one is open.' ),
			'when somebody works'  => array( 'When is Jordan free?', 'Jordan is booked on Tuesday from 9 to 11.' ),
			'how to do a thing'    => array( 'How do I send an estimate here?', 'Open Estimates and press Send. Once it is sent, the customer gets a link.' ),
			'three document prices' => array( 'What does our warranty say?', 'A repair costs $35 the first year, $45 the second, and $60 after that.', $doc ),
			'a sum of two prices'  => array( 'What do I pay for the first two years?', 'One repair a year comes to $80 for the two years.', $doc ),
			'the records, added up' => array( 'What did we bill in May, please explain', 'Paid: $1,200.00 and $300.50, so $1,500.50 is in. Casey still owes $80.00, which makes $1,580.50 billed.', $may ),
			'an average'           => array( 'Explain May to me', 'The two paid ones average $750.25.', $may ),
			'the person\'s number' => array( 'If I charge $90 an hour, what are 3 hours?', 'Three hours come to $270.' ),
		);
	}

	public function test_a_letter_reaches_the_person_with_its_card(): void {
		$says = "Here it is.\n[ZDZ_EMAIL_DRAFT:Alex]\nTo: alex@example.com\nSubject: Your estimate\n---\nHi Alex,\nYour estimate has been sent to you today, and I have scheduled your visit for Tuesday. It comes to \$450.\n[/ZDZ_EMAIL_DRAFT]";
		$out  = $this->ask( 'Write an email to alex@example.com that the estimate went out', $says );
		$this->assertSame( 'ok', $out['verdict'], $out['answer'] );
		$this->assertStringContainsString( "Your estimate has been sent to you today, and I have scheduled your visit for Tuesday. It comes to \$450.\n[/ZDZ_EMAIL_DRAFT]", $out['answer'] );
	}

	/** @dataProvider lookups */
	public function test_what_an_app_answered_is_not_the_models_claim( string $verb, string $msg ): void {
		ZANA_Actions::$why_not = function () { return ''; };
		ZANA_Actions::$get     = function ( $v ) { return array( 'verb' => $v, 'app' => '', 'side_effect' => false, 'summary' => '' ); };
		ZANA_Actions::$invoke  = function () use ( $msg ) { return array( 'success' => true, 'message' => $msg ); };
		$out = $this->ask( 'please look that up for me', "Here it is.\n" . '[ZDZ_ACTION]{"verb":"' . $verb . '","args":{"q":"x"}}[/ZDZ_ACTION]' );
		$this->assertSame( 'ok', $out['verdict'], $out['answer'] );
		$this->assertStringContainsString( $msg, $out['answer'] );
	}

	public static function lookups(): array {
		return array(
			array( 'commission.calc', 'Commission for Alex, May 2026: $1,240.50 on 9 jobs (sales $18,400.00, cost $6,100.25).' ),
			array( 'estimate.lookup', "- Estimate #1042 - Alex Example - sent - 2026-05-01 - \$1,200.00\n- Invoice #1050 - Alex Example - paid - 2026-05-10 - \$1,250.00" ),
			array( 'survey.lookup', 'The follow-up for Alex Example was sent on 3 May; no answer yet.' ),
		);
	}

	public function test_messages_are_drawn_only_from_what_the_email_app_wrote(): void {
		$out = $this->ask( 'Show me that once more', "Sure.\n[ZIB_MAIL]{\"items\":[{\"subject\":\"Made up\"}]}[/ZIB_MAIL]\nAnything else?" );
		$this->assertSame( "Sure.\n\nAnything else?", $out['answer'] );
	}

	public function test_an_amount_no_record_shows_does_not_leave_a_turn_that_read_the_records(): void {
		$out = $this->ask( 'Explain May to me', 'May came to $9,900.00.', array(), array( 'text' => 'INVOICES, May: Alex Example $1,200.00 paid.', 'verified_figures' => array( '$1,200.00' ), 'records' => true ) );
		$this->assertSame( 'refuse', $out['verdict'] );
		$this->assertStringNotContainsString( '9,900', $out['answer'] );
	}

	public function test_a_loose_amount_on_a_turn_without_records_is_marked(): void {
		$out = $this->ask( 'What does a new roof cost, roughly?', 'About $8,000 for a small house.' );
		$this->assertSame( 'partial', $out['verdict'] );
		$this->assertStringStartsWith( 'About $8,000 for a small house.', $out['answer'] );
		$this->assertStringContainsString( 'Check before you use it', $out['answer'] );
	}

	public function test_an_earlier_answer_backs_what_the_next_one_says_again(): void {
		$out = $this->ask( 'and half of that?', 'Half of the $1,500 is $750.', array( 'history' => array(
			array( 'role' => 'user', 'content' => 'what was the budget' ),
			array( 'role' => 'assistant', 'content' => 'The budget was $1,500, or $750 for each half year.' ),
		) ) );
		$this->assertSame( 'ok', $out['verdict'], $out['answer'] );
	}

	/** @dataProvider false_claims */
	public function test_the_assistant_never_says_it_did_what_nobody_confirmed( string $question, string $says, array $history = array() ): void {
		$out = $this->ask( $question, $says, array( 'history' => $history ) );
		$this->assertSame( 'refuse', $out['verdict'], $out['answer'] );
	}

	public static function false_claims(): array {
		return array(
			array( 'Please send estimate 1042 to Alex', 'I have sent estimate 1042 to Alex.' ),
			array( 'Please send estimate 1042 to Alex', 'Estimate 1042 has been sent to Alex.' ),
			array( 'yes, go ahead', 'The visit has been booked.', array( array( 'role' => 'user', 'content' => 'Book a visit with Jordan at 9' ), array( 'role' => 'assistant', 'content' => 'Shall I book it?' ) ) ),
		);
	}
}
