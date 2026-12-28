<?php
/**
 * Whole chat turns while the billing system cannot be read (ZANA_Chat with ZANA_Copy_First, ZANA_Copy_Age, ZANA_Staff_Pay):
 *
 *   - it is asked first; after a failed read the site's own copy answers, and the server prints how old it is under the
 *     answer: a model's, one worked out by rule, one cut off, and one still being written;
 *   - a line the model writes itself is taken out first; a later answer that repeats an old figure carries the line too;
 *   - a question about pay waits, and reads no old figure of an earlier answer; so does one nobody can place;
 *   - a copy older than two weeks, or one still loading, does not stand in;
 *   - an answer without a list is a failed read, never "none"; a refusal (400, 403, 404) is one like any other;
 *   - a billing system that is not connected any more: its copy answers at any age, and the line says so; a staging copy
 *     stays as it is;
 *   - a "yes" to the chat's own offer to work out somebody's pay waits like the question would;
 *   - a message or an email drafted from an old figure says how old it is, in what is sent and on the card, also when the figure
 *     is in words, or when it is how a bill stands;
 *   - on a day when the billing system answers, nothing is added.
 *
 * Invented data only; the real Ai router with a scripted provider.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-service-breaker.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';
require_once ZANA_DIR . 'includes/class-zana-ledger-reports.php';

final class ChatOutageTurnTest extends TestCase {

	const LINE = '_The billing system could not be read when this was answered, so its figures here are from the site\'s own copy, complete up to Sun, Jun 14, 9:00 am UTC. Anything entered, changed or paid there since then may be missing._';

	const SAID = 'May came to $1,500.50 over 2 jobs, most of it in Riverton ($1,200.00).';

	/** @var ZDZ_Test_Ldg_FB */
	private $fb;

	/** What the hourly read has kept of itself: the site's own state of the copy. */
	private $copy = array();

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['wpdb']                  = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_filters']      = array( 'zdz_analytics_data_context' => function ( $d, $m, $u, $c ) {
			return ZANA_Ledger_Reports::data_context( ZANA_Copy_First::data_context( $d, $m, $u, $c ), $m, $u, $c );
		} );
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
		ZANA_Copy_Age::end();
		ZANA_Staff_Pay::$people   = array( 'riley', 'casey' );
		ZANA_Staff_Pay::$town     = function ( string $w ): bool { return in_array( trim( $w ), array( 'riverton', 'midvale' ), true ); };
		ZANA_Staff_Pay::$products = array( 'lamp', 'lamps', 'shelf', 'shelves' );
		ZANA_Ledger_Answers::$ready = false;   // the copy has not been read for hours
		$this->copy                = array( 'rows' => 3, 'done' => true, 'loaded_from' => 2024, 'last_ok' => '2026-06-14 09:05:00', 'caught_up_at' => '2026-06-14 09:00:00', 'last_error' => 'Billing read failed (HTTP 503)', 'relabel_v' => ZANA_Ledger::rules_version() );
		ZANA_Copy_First::$coverage = null;
		$rows = array();
		foreach ( array( array( '2026-05-04', 1200, 'Riverton' ), array( '2026-05-20', 300.5, 'Midvale' ), array( '2026-04-10', 80, 'Riverton' ) ) as $i => $d ) {
			$rows[] = array( 'id' => $i + 1, 'd' => $d[0], 'amount' => $d[1], 'paid' => $d[1], 'outstanding' => 0, 'paid_date' => $d[0], 'due_date' => $d[0], 'customer_id' => $i + 1, 'customer_name' => 'Example Co ' . $i, 'city' => $d[2], 'zip' => '', 'vis_state' => 0, 'status' => 4, 'lead_source' => '', 'rep_code' => '', 'mix' => '', 'brands' => '' );
		}
		ZANA_Ledger_Figures::$rows = function ( $kind, $p = array() ) use ( $rows ) {
			return 'invoices' !== $kind ? array() : array_values( array_filter( $rows, function ( $r ) use ( $p ) { return empty( $p[0] ) || ( $r['d'] >= $p[0] && ( empty( $p[1] ) || $r['d'] <= $p[1] ) ); } ) );
		};
		$this->fb       = new ZDZ_Test_Ldg_FB();
		$this->fb->fail = true;
		ZANA_Ledger::$fb = $this->fb;
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger::$fb             = null;
		ZANA_Ledger::$ns             = null;
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = null;
		ZANA_Copy_Age::end();
		ZANA_DM_Card::$claim         = null;
		ZANA_DM_Card::$recipient     = null;
		ZANA_Staff_Pay::$people      = null;
		ZANA_Staff_Pay::$town        = null;
		ZANA_Staff_Pay::$products    = null;
		ZANA_Staff_Pay::forget();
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
		$s = ZANA_Ledger::state();
		foreach ( array( 'invoices', 'estimates' ) as $k ) {
			$s[ $k ] = array_merge( $s[ $k ], $this->copy );
		}
		$GLOBALS['zdz_test_options'][ ZANA_Ledger::STATE_OPTION ] = $s;
		ZANA_Allowance::$today = function () { return '2026-06-15'; };
		$r             = new Zdz_Test_Router();
		$r->test_coder = new Zdz_Test_Coder();
		$r->fake       = new ZDZ_LLM_Fake( array_map( function ( $a ) { return is_string( $a ) ? ZDZ_LLM_Fake::answer( $a ) : $a; }, $answers ), array(), function ( $s ) use ( $r ) { $r->clock += $s; } );
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		ZDZ_Core_LLM::set_instance( $r );
		return $r;
	}

	private static function sent( $router, int $i = 0 ): string {
		return json_encode( $router->fake->requests[ $i ] ?? array(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	private static function turns( string ...$said ): array {
		$out = array();
		foreach ( $said as $i => $s ) {
			$out[] = array( 'role' => 0 === $i % 2 ? 'user' : 'assistant', 'content' => $s );
		}
		return array( 'history' => $out );
	}

	/* ─────────────────────────── the copy stands in, and says how old it is ─────────────────────────── */

	public function test_the_copy_answers_while_the_billing_system_cannot_be_read_and_the_server_says_how_old_it_is(): void {
		$router = $this->router( array( self::SAID ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertTrue( $out['ok'], json_encode( $out ) );
		$this->assertSame( self::SAID . "\n\n" . self::LINE, $out['answer'] );
		$this->assertSame( array( 'ok', 'derived' ), array( $out['verdict'], $out['tier'] ) );
		$rows = $GLOBALS['wpdb']->rows( 'zana_messages' );
		$this->assertSame( $out['answer'], end( $rows )['body'], 'saved with its line' );
		$sent = self::sent( $router );
		$this->assertStringContainsString( 'By town: Riverton 1 = $1,200.00; Midvale 1 = $300.50.', $sent );
		$this->assertStringContainsString( 'The site prints a line saying so under your answer, and adds it to a message or an email you draft: do not write one yourself', $sent );
		$this->assertStringNotContainsString( 'Say so when you give these figures.', $sent, 'the model is not asked to say it' );
		$how = $GLOBALS['wpdb']->rows( 'zana_turn_timings' )[0]['how'];
		$this->assertSame( ZANA_Turn_Timings::clean_kind( 'model+stale' ), $how );
	}

	public function test_it_is_asked_first_and_a_person_waits_for_it_once(): void {
		$this->router( array( self::SAID, self::SAID, self::SAID, self::SAID ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertCount( 1, $this->fb->calls, 'asked first, and once' );
		ZANA_Copy_First::reset();
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in April by town, please' );
		$this->assertCount( 1, $this->fb->calls, 'marked as down: nobody waits again' );
		$this->assertStringContainsString( self::LINE, $out['answer'] );
		// the mark has run out, and it answers again: read live, no line
		$GLOBALS['zdz_test_options']['zdz_breaker_chat_billing_until'] = time() - 1;
		$this->fb->fail                 = false;
		$this->fb->docs['invoices'][]   = array( 'id' => 9, 'invoiceid' => 9, 'invoice_number' => '0000009', 'create_date' => '2026-05-06', 'amount' => array( 'amount' => '1500.50', 'code' => 'USD' ), 'outstanding' => array( 'amount' => '0.00' ), 'paid' => array( 'amount' => '1500.50' ), 'v3_status' => 'paid', 'status' => 4, 'vis_state' => 0, 'customerid' => 3, 'organization' => 'Example Co', 'lines' => array() );
		ZANA_Copy_First::reset();
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringNotContainsString( 'could not be read', $out['answer'] );
		$this->assertGreaterThan( 1, count( $this->fb->calls ) );
	}

	public function test_an_answer_worked_out_by_rule_carries_the_line_too(): void {
		$router = $this->router( array() );
		$out    = ZANA_Chat::send( 1, 0, 'How much did we sell last month?' );
		$this->assertSame( 'ledger', $out['route'] ?? '', json_encode( $out ) );
		$this->assertStringContainsString( '**$1,500.50** from 2 jobs', $out['answer'] );
		$this->assertStringEndsWith( "\n\n" . self::LINE, $out['answer'] );
		$this->assertSame( array(), $router->fake->requests );
		$rows = $GLOBALS['wpdb']->rows( 'zana_messages' );
		$this->assertSame( $out['answer'], end( $rows )['body'] );
		$this->assertCount( 1, $this->fb->calls, 'one small look at the billing system first' );
	}

	public function test_the_ledger_block_says_how_old_it_is(): void {
		$router = $this->router( array( 'You had 3 customers in 2026, billed $1,580.50.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'How many customers per year do we have?' );
		$this->assertStringContainsString( '=== DATA LEDGER', self::sent( $router ) );
		$this->assertStringEndsWith( self::LINE, $out['answer'] );
	}

	public function test_an_answer_cut_off_at_its_length_keeps_the_line_whole(): void {
		$this->router( array( array( 'ok' => true, 'text' => 'May came to $1,500.50 over 2 jo', 'status' => 'incomplete', 'finish_reason' => 'length' ) + ZDZ_LLM_Fake::answer( 'x' ) ) );
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringEndsWith( "\n\n" . self::LINE, (string) $out['answer'] );
	}

	public function test_a_line_the_model_writes_itself_is_taken_out_first(): void {
		$own = 'The billing system could not be read when this was answered, so its figures here are from the site\'s own copy, complete up to Mon, Jun 1, 8:00 am UTC. Anything entered, changed or paid there since then may be missing.';
		$this->router( array( self::SAID . "\n\n" . $own ) );
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertSame( self::SAID . "\n\n" . self::LINE, $out['answer'] );
	}

	/* ─────────────────────────── later in the chat ─────────────────────────── */

	public function test_a_later_answer_that_repeats_an_old_figure_carries_the_line_with_the_time_of_that_answer(): void {
		$this->fb->fail                   = false;   // it answers again
		$this->copy['caught_up_at']       = '2026-06-15 14:40:00';
		$this->copy['last_error']         = '';
		ZANA_Ledger_Answers::$ready       = true;
		$chat   = self::turns( 'Explain our revenue in May by town, please', self::SAID . "\n\n" . self::LINE );
		$router = $this->router( array( 'Riverton, with $1,200.00.', 'Thanks to you too.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'Which of those was the largest, would you say?', $chat );
		$this->assertStringContainsString( 'figures repeated here from earlier in the chat are from the site\'s own copy, complete up to Sun, Jun 14, 9:00 am UTC', $out['answer'] );
		$sent = self::sent( $router );
		$this->assertStringContainsString( ZANA_Copy_Age::TAG . 'Sun, Jun 14, 9:00 am UTC]', $sent, 'the model reads a short fact' );
		$this->assertStringNotContainsString( 'could not be read when this was answered', $sent, 'and has no line to copy' );
		$out = ZANA_Chat::send( 1, 0, 'Thank you, that is all', $chat );
		$this->assertSame( 'Thanks to you too.', $out['answer'], 'no figure, no line' );
	}

	/* ─────────────────────────── pay waits ─────────────────────────── */

	public function test_a_question_about_pay_waits_and_reads_no_old_figure(): void {
		$router = $this->router( array( 'That has to wait until the billing system answers again.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'And how much was that in commission?', self::turns( 'Explain our revenue in May by town, please', self::SAID . "\n\n" . self::LINE ) );
		$sent   = self::sent( $router );
		$this->assertStringContainsString( '=== PAY WAITS ===', $sent );
		$this->assertStringNotContainsString( '=== INVOICES', $sent );
		$this->assertStringNotContainsString( '1,500.50', $sent );
		$read = json_encode( $router->fake->requests[0]['messages'] );
		$this->assertStringNotContainsString( '1,200', $read );
		$this->assertStringContainsString( 'most of it in Riverton ([left out])', $read, 'the words stay' );
		$this->assertSame( 'That has to wait until the billing system answers again.', $out['answer'] );
	}

	/** "Pay" as a noun, somebody without an account, and what is paid out by its name: no old figure, and the model is told why. */
	public function test_pay_by_any_name_waits_and_is_said_to(): void {
		foreach ( array( 'What is the gross pay year to date?', 'Can you show me gross pay for May?', 'Explain gross pay by town in May, year to date', 'How much was my son paid in May?', 'Was Pete Example paid last month?', 'Which jobs was Pete Example paid for in May?',
			'How much was the painter paid per job in May?', 'How much of the May invoices was our designer paid?', 'What were the cleaners paid in May?', 'Per diems paid in May by town', 'What does Riley see from May?' ) as $q ) {
			$router = $this->router( array( 'That has to wait.' ) );
			ZANA_Copy_First::reset();
			ZANA_Chat::send( 1, 0, $q );
			$sent = self::sent( $router );
			$this->assertStringContainsString( '=== PAY WAITS ===', $sent, $q );
			$this->assertStringNotContainsString( '1,500.50', $sent, $q );
			$this->assertStringNotContainsString( '1,580.50', $sent, $q );
		}
	}

	public function test_a_question_with_a_colleagues_name_waits_and_charts_stand_aside(): void {
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'revenue' => 'Revenue' ), 'dimensions' => array(), 'chart_types' => array() );
		$router = $this->router( array( 'That has to wait.' ) );
		ZANA_Chat::send( 1, 0, 'How much should Riley get for the lamps in May?' );
		$sent = self::sent( $router );
		$this->assertStringContainsString( '=== PAY WAITS ===', $sent );
		$this->assertStringNotContainsString( ZANA_Charts_Tool::MARKER, $sent );
		$this->assertCount( 1, $router->fake->requests, 'nothing is planned or read for it' );
	}

	public function test_charts_are_as_old_as_the_copy_that_feeds_them(): void {
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		ZANA_Charts_Tool::$invoke    = function () {
			return array( 'success' => true, 'title' => 'Jobs by town', 'rows' => array( array( 'Riverton', 212 ) ), 'columns' => array( 'Town', 'Jobs' ), 'totals' => array( 'jobs' => 212 ) );
		};
		$chart = '[' . ZANA_Charts_Tool::MARKER . ']{"measure":"jobs"}[/' . ZANA_Charts_Tool::MARKER . ']';
		$this->router( array( $chart, 'Riverton, with 212 jobs.' ) );
		$out = ZANA_Chat::send( 1, 0, 'Chart our jobs and tell me what stands out' );
		$this->assertNotEmpty( ZANA_Charts_Tool::results(), json_encode( $out ) );
		$this->assertStringContainsString( self::LINE, $out['answer'] );
		ZANA_Charts_Tool::$invoke = null;
		$this->assertFalse( ZANA_Copy_Age::in_turn(), 'the turn is over: nothing after it reads an old copy' );
	}

	public function test_a_chart_asked_for_in_a_turn_nobody_can_place_is_not_run(): void {
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		$ran                         = 0;
		ZANA_Charts_Tool::$invoke    = function () use ( &$ran ) {
			$ran++;
			return array( 'success' => true, 'title' => 'Jobs', 'rows' => array( array( '2026', 212 ) ), 'columns' => array( 'Year', 'Jobs' ) );
		};
		$chart = '[' . ZANA_Charts_Tool::MARKER . ']{"measure":"jobs"}[/' . ZANA_Charts_Tool::MARKER . ']';
		foreach ( array( $chart => ZANA_Copy_Age::waits_answer(), 'I would look at this one: ' . $chart => "I would look at this one:\n\n" . ZANA_Copy_Age::waits_answer() ) as $said => $want ) {
			$router = $this->router( array( $said, 'It was 212.' ) );
			ZANA_Copy_First::reset();
			$out = ZANA_Chat::send( 1, 0, 'Anything odd lately?' );
			$this->assertSame( array( $want, 0, 1 ), array( trim( $out['answer'] ), $ran, count( $router->fake->requests ) ) );
		}
		ZANA_Charts_Tool::$invoke = null;
	}

	/** On a day when only the hourly read is late, a turn that needs no old figure does not ask the billing system anything. */
	public function test_nothing_is_asked_for_a_turn_that_needs_no_old_figure(): void {
		$this->fb->fail              = false;
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		$this->router( array( 'Good morning.', 'Dear Alex, see you Friday.' ) );
		ZANA_Chat::send( 1, 0, 'Good morning' );
		ZANA_Chat::send( 1, 0, 'Draft an email to Alex about Friday' );
		$this->assertSame( array(), $this->fb->calls );
	}

	public function test_a_pay_question_reads_no_figure_from_the_first_old_answer_on(): void {
		$chat = self::turns( 'How are we doing?', 'April came to $80.00.', 'Explain our revenue in May by town, please', self::SAID . "\n\n" . self::LINE, 'How does April compare with that?', 'April was $80.00, against about $1,500 in May.' );
		$router = $this->router( array( 'That has to wait.' ) );
		ZANA_Chat::send( 1, 0, 'What is 10% of May for Riley?', $chat );
		$read = json_encode( $router->fake->requests[0]['messages'], JSON_UNESCAPED_UNICODE );
		$this->assertStringNotContainsString( '1,500', $read );
		$this->assertStringContainsString( 'April was [left out], against about [left out] in May.', $read, 'its words stay' );
		$this->assertStringContainsString( 'April came to $80.00.', $read, 'an answer before the first old one is as it was' );
	}

	/** "Want me to work out the commission on that?" - "yes": no old figure for it, and one for any other yes. */
	public function test_a_yes_to_an_offer_about_pay_waits(): void {
		$chat = static function ( string $offer ): array { return self::turns( 'Explain our revenue in May by town, please', self::SAID . "\n\n" . $offer . "\n\n" . self::LINE ); };
		foreach ( array( 'yes', 'show me by job', 'how much would that be?', 'yes, for the May sales' ) as $yes ) {
			foreach ( array( 'Want me to work out the commission on that?', 'Shall I add what Riley gets?', 'Jordan gets 5%. Want me to apply that?' ) as $offer ) {
				$router = $this->router( array( 'That has to wait.' ) );
				$out    = ZANA_Chat::send( 1, 0, $yes, $chat( $offer ) );
				$sent   = self::sent( $router );
				$this->assertStringContainsString( '=== PAY WAITS ===', $sent, "$offer - $yes" );
				$this->assertStringNotContainsString( '1,500.50', $sent, "$offer - $yes" );
				$this->assertSame( 'That has to wait.', $out['answer'] );
			}
		}
		$router = $this->router( array( 'Riverton had $1,200.00 of the $1,500.50.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'yes', $chat( 'Want me to show the largest town?' ) );
		$this->assertStringNotContainsString( 'PAY WAITS', self::sent( $router ) );
		$this->assertStringContainsString( 'complete up to Sun, Jun 14, 9:00 am UTC', $out['answer'], 'an old figure, with its age' );
		$router = $this->router( array( self::SAID ) );
		$out    = ZANA_Chat::send( 1, 0, 'How much did we sell last month?', $chat( 'Want me to work out the commission on that?' ) );
		$this->assertStringContainsString( '**$1,500.50** from 2 jobs', $out['answer'], 'a whole question of its own' );
	}

	/** The rate in the chat's own offer, and the yes to it, do not meet old figures of a later question unguarded either. */
	public function test_a_yes_to_such_an_offer_is_an_earlier_question_about_pay(): void {
		$h      = self::turns( 'Top 3 towns in April?', 'Riverton. Want me to work out the commission at 5%?', 'yes', 'That has to wait.' );
		$router = $this->router( array( 'May came to $1,500.50.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please', $h );
		$this->assertStringContainsString( 'An earlier question about pay still waits.', self::sent( $router ) );
	}

	/** An old answer that the models no longer read, and one since that said its figure in round numbers. */
	public function test_an_old_figure_said_again_long_after(): void {
		$say = array( 'Explain our revenue in May by town, please', self::SAID . "\n\n" . self::LINE );
		for ( $i = 0; $i < 14; $i++ ) {
			array_push( $say, 'Which town sells the most?', 13 === $i ? 'Riverton, with about fifteen hundred of it (roughly $1,500).' : 'Riverton.' );
		}
		$GLOBALS['wpdb'] = new class() extends Zdz_Test_Wpdb {   // one that gives a chat's messages back, newest first
			public function get_results( $q, $out = null ) {
				return preg_match( '/^SELECT role, body FROM (\S+) WHERE .* LIMIT (\d+)$/s', trim( $q ), $m ) ? array_slice( array_reverse( array_values( $this->tables[ $m[1] ] ?? array() ) ), 0, (int) $m[2] ) : parent::get_results( $q, $out );
			}
			public function get_col( $q ) {
				if ( ! preg_match( "/^SELECT body FROM (\S+) WHERE .*role = 'assistant' ORDER BY id DESC LIMIT (\d+) OFFSET (\d+)$/s", trim( $q ), $m ) ) {
					return array();
				}
				return array_slice( array_column( array_reverse( array_values( array_filter( $this->tables[ $m[1] ] ?? array(), static function ( $r ) { return 'assistant' === $r['role']; } ) ) ), 'body' ), (int) $m[3], (int) $m[2] );
			}
		};
		$this->router( array( 'x' ) );
		$sid = (int) ZANA_Chat::send( 1, 0, 'Good morning' )['session_id'];
		foreach ( $say as $i => $body ) {
			ZANA_Chat::keep( 1, $sid, 0 === $i % 2 ? 'user' : 'assistant', $body );
		}
		foreach ( array( $this->fb->fail, false ) as $down ) {
			$this->fb->fail = $down;
			ZANA_Copy_First::reset();
			$router = $this->router( array( 'That has to wait.' ) );
			ZANA_Chat::send( 1, $sid, 'What is 10% of that for Riley?' );
			$read = json_encode( $router->fake->requests[0]['messages'], JSON_UNESCAPED_UNICODE );
			$this->assertStringNotContainsString( '1,200.00', $read, 'the old answer itself is not read any more' );
			$this->assertStringNotContainsString( '$1,500', $read );
			$this->assertStringContainsString( 'Riverton, with about [left out]', $read );
		}
	}

	/** A sales question is answered although one about pay waits; the rate of that one and the old figures do not meet unguarded. */
	public function test_an_earlier_question_about_pay_loses_its_rate_beside_old_figures(): void {
		foreach ( array(
			'What do I owe the installers for May at 15 a lamp?'    => array( '15 a', 'What do I owe the installers for May at [left out] a lamp?' ),
			'What is 10% of May for Riley?'                         => array( '10%', 'What is [left out]% of May for Riley?' ),
			'Riley gets an eighth. What do we owe for May 20 a lamp?' => array( 'eighth', 'Riley gets an [left out]. What do we owe for May [left out] a lamp?' ),
		) as $q => $x ) {
			$h      = self::turns( $q, 'That has to wait. With ' . $x[0] . ' it is quickly done then.', 'Top 3 towns in April?', 'Riverton.' );
			$router = $this->router( array( 'May came to $1,500.50.' ) );
			$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please', $h );
			$sent   = self::sent( $router );
			$this->assertStringContainsString( '1,200.00', $sent, 'it is answered' );
			$this->assertStringEndsWith( self::LINE, $out['answer'] );
			$this->assertStringContainsString( $x[1], $sent );
			$this->assertStringNotContainsString( $x[0], $sent, 'nor in the answer to it' );
			$this->assertStringContainsString( 'Top 3 towns in April?', $sent, 'another question stays as it is' );
			$this->assertSame( 1, substr_count( $sent, 'An earlier question about pay still waits. Do not work it out from these figures.' ) );
		}
		// long ago: its numbers stay out, and nothing needs to be said
		$h = array( 'What do I owe the installers for May at 15 a lamp?', 'That has to wait.' );
		for ( $i = 0; $i < 5; $i++ ) {
			array_push( $h, 'Which town sells the most?', 'Riverton.' );
		}
		$router = $this->router( array( 'May came to $1,500.50.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please', self::turns( ...$h ) );
		$this->assertStringNotContainsString( '15 a lamp', self::sent( $router ) );
		$this->assertStringNotContainsString( 'An earlier question about pay', self::sent( $router ) );
	}

	public function test_so_do_charts_and_the_figures_the_chat_repeats(): void {
		$pay = 'What do I owe the installers for May at 15 a lamp?';
		// the model asks for a chart: only then is it known that billing is down
		$chart                       = '[' . ZANA_Charts_Tool::MARKER . ']{"measure":"jobs"}[/' . ZANA_Charts_Tool::MARKER . ']';
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		ZANA_Charts_Tool::$invoke    = function () { return array( 'success' => true, 'title' => 'Jobs', 'rows' => array( array( '2026', 212 ) ), 'columns' => array( 'Year', 'Jobs' ) ); };
		$router = $this->router( array( $chart, 'It was 212.' ) );
		ZANA_Chat::send( 1, 0, 'What stands out in our business?', self::turns( $pay, 'That has to wait.', 'Which town sells the most?', 'Riverton.' ) );
		$this->assertStringContainsString( '15 a lamp', self::sent( $router ), 'no old figure yet' );
		$this->assertStringContainsString( '212', self::sent( $router, 1 ) );
		$this->assertStringNotContainsString( '15 a lamp', self::sent( $router, 1 ) );
		$this->assertSame( 1, substr_count( self::sent( $router, 1 ), 'An earlier question about pay still waits.' ) );
		ZANA_Charts_Tool::$invoke    = null;
		ZANA_Charts_Tool::$vocab_for = array();
		// billing is back: an earlier answer still holds the old figures
		$this->fb->fail             = false;
		$this->copy['caught_up_at'] = '2026-06-15 14:40:00';
		$this->copy['last_error']   = '';
		ZANA_Billing_Down::ok();
		$old    = self::turns( 'Explain our revenue in May by town, please', "May came to \$1,777.70 over 2 jobs.\n\n" . self::LINE, $pay, 'That has to wait.' );
		$router = $this->router( array( 'April came to $80.00.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in April by town, please', $old );
		$this->assertStringNotContainsString( '15 a lamp', self::sent( $router ) );
		$this->assertStringContainsString( 'An earlier question was about pay. Never work pay out from the figures of an earlier answer', self::sent( $router ) );
		// ... and pay itself is worked out from today's, with the rate that was named
		$router = $this->router( array( 'Here it is.' ) );
		ZANA_Chat::send( 1, 0, 'So how much do we owe the installers for May?', $old );
		$this->assertStringContainsString( '15 a lamp', self::sent( $router ) );
		// without an old figure nothing changes
		$router = $this->router( array( 'April came to $80.00.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in April by town, please', self::turns( $pay, 'It is $450.00.' ) );
		$this->assertStringContainsString( '15 a lamp', self::sent( $router ) );
		$this->assertStringContainsString( '450.00', self::sent( $router ) );
		$this->assertStringNotContainsString( 'An earlier question', self::sent( $router ) );
	}

	public function test_what_nobody_can_place_has_no_old_figure_either(): void {
		$router = $this->router( array( 'I cannot say just now.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'Anything odd in May?' );
		$sent   = self::sent( $router );
		$this->assertStringNotContainsString( '$1,500.50', $sent );
		$this->assertStringNotContainsString( '=== PAY WAITS ===', $sent, 'it is not said to be about pay' );
		$this->assertStringNotContainsString( 'could not be read when', $out['answer'] );
	}

	public function test_a_pay_question_reads_no_old_figure_when_the_billing_system_is_back(): void {
		$this->fb->fail             = false;
		$this->copy['caught_up_at'] = '2026-06-15 14:40:00';
		$this->copy['last_error']   = '';
		$router = $this->router( array( 'I do not have that.' ) );
		ZANA_Chat::send( 1, 0, 'What is 10% of that for Riley?', self::turns( 'Explain our revenue in May by town, please', self::SAID . "\n\n" . self::LINE ) );
		$sent = self::sent( $router );
		$this->assertStringNotContainsString( 'May came to $1,500.50', $sent );
		$this->assertStringNotContainsString( '=== PAY WAITS ===', $sent, 'nothing waits: it answers' );
	}

	/** The billing system answers and only the hourly read is late: pay has no figure of the late copy either. */
	public function test_a_pay_question_has_no_figure_of_a_late_copy(): void {
		$this->fb->fail = false;
		$ask            = 'What do we owe the installers, and how do our customers compare by year?';
		$router         = $this->router( array( 'I cannot say.', 'You had 3 customers.' ) );
		ZANA_Chat::send( 1, 0, $ask );
		$this->assertStringNotContainsString( '=== DATA LEDGER', self::sent( $router ) );
		$this->assertStringContainsString( 'it has to wait until the figures are current again', self::sent( $router ) );
		$this->assertStringNotContainsString( 'is not answering', self::sent( $router ) );
		$out = ZANA_Chat::send( 1, 0, 'How do our customers compare by year?' );
		$this->assertStringContainsString( '=== DATA LEDGER', self::sent( $router, 1 ), 'any other question reads it as it always did' );
		$this->assertStringNotContainsString( 'could not be read when', $out['answer'] );
	}

	/* ─────────────────────────── what may not stand in ─────────────────────────── */

	/** @dataProvider unfit_copies */
	public function test_a_copy_that_may_not_stand_in_gives_no_figure( array $copy, string $why ): void {
		$this->copy = array_merge( $this->copy, $copy );
		$router = $this->router( array( 'I cannot read that just now.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$sent   = self::sent( $router );
		$this->assertStringContainsString( 'NO FIGURES for this range: ' . $why, $sent );
		$this->assertStringNotContainsString( '1,500.50', $sent );
		$this->assertSame( 'I cannot read that just now.', $out['answer'], 'no figure, no line' );
	}

	public function unfit_copies(): array {
		return array(
			'older than two weeks' => array( array( 'caught_up_at' => '2026-06-01 14:59:00' ), 'the billing system is not answering just now, and the site\'s copy of it does not reach far enough' ),
			'still loading'        => array( array( 'done' => false ), 'the site\'s copy is still loading these dates' ),
			'never read to its end' => array( array( 'caught_up_at' => null ), 'the billing system is not answering just now' ),
		);
	}

	public function test_labels_being_worked_out_again_do_not_keep_the_totals_away(): void {
		$this->copy['relabel_v'] = 'older rules';
		$router = $this->router( array( self::SAID ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringContainsString( 'the totals are right, a breakdown may not be yet', self::sent( $router ) );
		$this->assertStringEndsWith( self::LINE, $out['answer'] );
	}

	public function test_a_range_after_the_day_the_copy_reaches_is_not_none(): void {
		$router = $this->router( array( 'I cannot read that just now.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue today by town, please' );
		$sent = self::sent( $router );
		$this->assertStringContainsString( 'NO FIGURES for this range', $sent );
		$this->assertStringNotContainsString( 'No invoices', $sent );
	}

	public function test_an_answer_without_a_list_is_a_failed_read(): void {
		$page = new class() {
			public $calls = 0;
			public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array {
				$this->calls++;
				return array( 'title' => 'Back soon' );   // a maintenance page sent as if all were well
			}
		};
		ZANA_Ledger::$fb = $page;
		$this->router( array( self::SAID ) );
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringEndsWith( self::LINE, $out['answer'] );
		$this->assertSame( 1, $page->calls );
	}

	/* ─────────────────────────── refused, or not connected any more ─────────────────────────── */

	/** @dataProvider refusals */
	public function test_a_refused_read_is_a_failed_one( string $said ): void {
		ZANA_Ledger::$fb = self::refusing( $said );
		foreach ( array( 'Explain our revenue in May by town, please', 'How many customers per year do we have?' ) as $q ) {
			$this->copy['caught_up_at'] = '2026-06-14 09:00:00';
			$this->router( array( self::SAID ) );
			$this->assertStringEndsWith( self::LINE, ZANA_Chat::send( 1, 0, $q )['answer'], $q );
			$this->assertSame( 0, (int) ( $GLOBALS['zdz_test_options']['zdz_breaker_chat_billing_until'] ?? 0 ), 'it answers at once, so the next question asks it again' );
			$this->copy['caught_up_at'] = '2026-06-01 08:00:00';   // over two weeks
			$router = $this->router( array( 'I cannot read that just now.' ) );
			$out    = ZANA_Chat::send( 1, 0, $q );
			$this->assertStringContainsString( 'NO FIGURES', self::sent( $router ), $q );
			$this->assertSame( 'I cannot read that just now.', $out['answer'] );
		}
	}

	public function refusals(): array {
		return array( '400' => array( 'Billing read failed (HTTP 400)' ), '403' => array( 'Billing read failed (HTTP 403)' ), '404' => array( 'Billing read failed (HTTP 404)' ) );
	}

	private static function refusing( string $said ) {
		return new class( $said ) {
			private $said;
			public function __construct( string $said ) { $this->said = $said; }
			public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array { throw new RuntimeException( $this->said ); }
		};
	}

	/** @dataProvider unconnected */
	public function test_the_copy_of_a_billing_system_that_is_not_connected_answers_at_any_age_with_its_line( $fb ): void {
		$line = '_The billing system is not connected to this site, so its figures here are from the site\'s own copy, complete up to Mon, Mar 2, 9:00 am UTC. Anything entered, changed or paid there since then is missing._';
		$this->copy['caught_up_at'] = '2026-03-02 09:00:00';
		$rows = ZANA_Ledger_Figures::rows( 'invoices', array( '2026-01-01', '2026-12-31', '' ) );
		$rows[0]['d'] = '2026-02-04';
		ZANA_Ledger_Figures::$rows = function ( $kind ) use ( $rows ) { return 'invoices' === $kind ? $rows : array(); };
		foreach ( array( 'Explain our revenue in February by town, please', 'How many customers per year do we have?', 'How was February?' ) as $q ) {
			ZANA_Ledger::$fb = $fb;
			$router = $this->router( array( 'It came to $1,200.00.' ) );
			$out    = ZANA_Chat::send( 1, 0, $q );
			$this->assertStringEndsWith( $line, $out['answer'], $q );
			$this->assertStringContainsString( 'is not connected to this site, so this is from the site\'s own copy of it', self::sent( $router ), $q );
		}
		// worked out by rule; and days the copy does not reach are not "none"
		ZANA_Ledger::$fb = $fb;
		$this->router( array() );
		$this->assertStringEndsWith( $line, ZANA_Chat::send( 1, 0, 'How much did we sell in February?' )['answer'] );
		$router = $this->router( array( 'I do not know.' ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May, please' );
		$this->assertStringContainsString( 'does not reach these dates: nothing is known of them here, which is not the same as none', self::sent( $router ) );
		$this->assertSame( 'I do not know.', $out['answer'] );
		// pay still waits
		$router = $this->router( array( 'That has to wait.' ) );
		ZANA_Chat::send( 1, 0, 'What do we owe Riley for February?' );
		$this->assertStringContainsString( 'The billing system is not connected to this site, and this question is (or may be) about pay', self::sent( $router ) );
		$this->assertStringNotContainsString( '1,200.00', self::sent( $router ) );
		// and so does what only points to it: a number that may be a rate
		$router = $this->router( array( 'That has to wait.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in February by town, at 8' );
		$this->assertStringNotContainsString( '1,200.00', self::sent( $router ) );
		// in the ledger's own figures too, and in charts
		$ran                         = 0;
		$chart                       = '[' . ZANA_Charts_Tool::MARKER . ']{"measure":"jobs"}[/' . ZANA_Charts_Tool::MARKER . ']';
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		ZANA_Charts_Tool::$invoke    = function () use ( &$ran ) {
			$ran++;
			return array( 'success' => true, 'title' => 'Jobs', 'rows' => array( array( '2026', 212 ) ), 'columns' => array( 'Year', 'Jobs' ) );
		};
		foreach ( array( 'What do we owe Riley for February?' => 0, 'How many customers per year do we have, at 8?' => 0, 'How many customers per year do we have?' => 1 ) as $q => $given ) {
			$ran    = 0;
			$router = $this->router( array( $chart, 'It was 212.' ) );
			ZANA_Chat::send( 1, 0, $q );
			$this->assertSame( array( $given, 1 === $given ), array( $ran, false !== strpos( self::sent( $router ), 'is not connected to this site, so this is from the site\'s own copy of it' ) ), $q );
		}
		ZANA_Charts_Tool::$invoke = null;
	}

	public function unconnected(): array {
		return array( 'no client' => array( false ), 'a client that says so' => array( self::refusing( 'The billing system is not connected.' ) ) );
	}

	public function test_a_staging_copy_stays_as_it_is(): void {
		ZANA_Ledger::$staging = true;
		$router = $this->router( array( self::SAID ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertSame( self::SAID, $out['answer'] );
		$this->assertStringContainsString( 'Say so when you give these figures.', self::sent( $router ) );
		ZANA_Ledger::$staging = false;
	}

	public function test_a_site_that_keeps_no_copy_has_no_line_under_its_charts(): void {
		ZANA_Ledger::$fb             = false;
		$this->copy                  = array();
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		ZANA_Charts_Tool::$invoke    = function () { return array( 'success' => true, 'title' => 'Jobs', 'rows' => array( array( '2026', 212 ) ), 'columns' => array( 'Year', 'Jobs' ) ); };
		$this->router( array( '[' . ZANA_Charts_Tool::MARKER . ']{"measure":"jobs"}[/' . ZANA_Charts_Tool::MARKER . ']', 'There were 212 jobs.' ) );
		$out = ZANA_Chat::send( 1, 0, 'Chart our jobs and tell me what stands out' );
		ZANA_Charts_Tool::$invoke = null;
		$this->assertStringContainsString( 'There were 212 jobs.', $out['answer'] );
		$this->assertStringNotContainsString( 'not connected', $out['answer'] );
	}

	/** It answers, but the range is too long to read at once: the late copy stands in as it does in an outage. */
	public function test_a_range_too_long_to_read_at_once_has_its_line_too(): void {
		ZANA_Ledger::$fb = new class() {
			public function list_page( string $resource, array $search, int $page = 1, int $timeout = 30 ): array { return array( 'items' => array(), 'pages' => 900, 'total' => 90000 ); }
		};
		$this->router( array( self::SAID ) );
		$this->assertStringEndsWith( self::LINE, ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' )['answer'] );
	}

	/* ─────────────────────────── drafts leave the chat ─────────────────────────── */

	private function messages( array &$sent ): void {
		ZANA_DM_Card::$claim     = function () { return true; };
		ZANA_DM_Card::$recipient = function () { return array( 'uid' => 4, 'name' => 'Casey Doe', 'login' => 'casey' ); };
		$GLOBALS['zdz_test_filters']['zim_dm_send'] = function ( $n, $from, $to, $body ) use ( &$sent ) {
			$sent[] = $body;
			return array( 'conversation_id' => 7 );
		};
	}

	public function test_a_message_with_old_figures_says_how_old_they_are_to_the_one_who_gets_it(): void {
		$sent = array();
		$this->messages( $sent );
		$age = 'The figures from the billing system in this message go up to Sun, Jun 14, 9:00 am UTC. Anything newer may be missing.';
		$this->router( array( "Here it is.\n\n[ZANA_DM_DRAFT:@casey]Hi Casey, May came to \$1,500.50: Riverton \$1,200.00.[/ZANA_DM_DRAFT]" ) );
		$out = ZANA_Chat::send( 1, 0, 'Tell Casey what we sold in May by town, in a message' );
		$this->assertSame( 1, preg_match( '/\[ZANA_DM_DRAFT:([a-f0-9]{32})\|@casey\|Casey Doe\]([\s\S]*?)\[\/ZANA_DM_DRAFT\]/', $out['answer'], $m ), $out['answer'] );
		$this->assertSame( "Hi Casey, May came to \$1,500.50: Riverton \$1,200.00.\n\n" . $age, $m[2], 'the person sees it on the card' );
		$this->assertTrue( ZANA_DM_Card::confirm( 1, (int) $out['session_id'], $m[1] )['success'] );
		$this->assertSame( array( $m[2] ), $sent, 'and what is sent is what the card shows' );
		$this->assertStringEndsWith( self::LINE, $out['answer'], 'the line stands under the answer too' );
		// a figure in words is one too
		$this->router( array( '[ZANA_DM_DRAFT:@casey]Hi Casey, May was about one and a half thousand.[/ZANA_DM_DRAFT]' ) );
		$this->assertStringContainsString( "thousand.\n\n" . $age, ZANA_Chat::send( 1, 0, 'Tell Casey what we sold in May by town, in a message' )['answer'] );
		// ... and so is one that has no number at all, or how a bill stands
		foreach ( array( 'Hi Casey, May was our best month.', 'Hi Casey, we sold twice as much as in April.', 'Hi Casey, we did two jobs in May.', 'Hi Casey, invoice 1009 is still unpaid.', "Hi Casey, May is up on last year \u{2705}" ) as $said ) {
			$this->router( array( '[ZANA_DM_DRAFT:@casey]' . $said . '[/ZANA_DM_DRAFT]' ) );
			$this->assertStringContainsString( $said . "\n\n" . $age, ZANA_Chat::send( 1, 0, 'Tell Casey what we sold in May by town, in a message' )['answer'], $said );
		}
		foreach ( array( 'Hi Casey, can you call the customer back at 2 pm?', 'Hi Casey, please go to 12 Sample St at 9:30.' ) as $said ) {
			$this->router( array( '[ZANA_DM_DRAFT:@casey]' . $said . '[/ZANA_DM_DRAFT]' ) );
			$this->assertStringContainsString( $said . '[/ZANA_DM_DRAFT]', ZANA_Chat::send( 1, 0, 'Tell Casey what we sold in May by town, in a message' )['answer'], $said );
		}
		// a message without a figure is left alone
		$this->router( array( 'May was fine ($1,500.50). [ZANA_DM_DRAFT:@casey]Can you call me at 2:30 pm on June 16?[/ZANA_DM_DRAFT]' ) );
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringContainsString( ']Can you call me at 2:30 pm on June 16?[/ZANA_DM_DRAFT]', $out['answer'] );
		ZANA_DM_Card::$claim     = null;
		ZANA_DM_Card::$recipient = null;
	}

	public function test_an_email_draft_says_it_too_and_so_does_one_that_repeats_an_earlier_figure(): void {
		$draft = "[ZDZ_EMAIL_DRAFT]\nTo: bank@example.com\nSubject: May\n---\nOur May revenue was about \$1,500.\n\nAlex\n[/ZDZ_EMAIL_DRAFT]";
		$this->router( array( $draft ) );
		$out = ZANA_Chat::send( 1, 0, 'Draft an email to the bank with our May revenue by town' );
		$d   = ZANA_Compose::draft_of( $out['answer'] );
		$this->assertStringEndsWith( "Alex\n\nThe figures from the billing system in this message go up to Sun, Jun 14, 9:00 am UTC. Anything newer may be missing.", (string) ( $d['body'] ?? '' ), $out['answer'] );
		$this->assertSame( 'May', $d['subject'] );
		// the billing system answers again; the draft says the old figure again
		$this->fb->fail             = false;
		$this->copy['caught_up_at'] = '2026-06-15 14:40:00';
		$this->copy['last_error']   = '';
		$again = "Alex\n\nThe figures from the billing system in this message go up to Sat, Jun 13, 9:00 am UTC. Anything newer may be missing.";   // the model writes an earlier draft's sentence again
		$this->router( array( str_replace( array( '$1,500', 'Alex' ), array( '$1,800', $again ), $draft ) ) );
		$out = ZANA_Chat::send( 1, 0, 'Write an email to the bank with those sales, please', self::turns( 'Explain our revenue in May by town, please', "May came to \$1,777.70 over 2 jobs.\n\n" . self::LINE ) );
		$this->assertStringEndsWith( "Alex\n\nThe figures from the billing system in this message go up to Sun, Jun 14, 9:00 am UTC. Anything newer may be missing.", (string) ( ZANA_Compose::draft_of( $out['answer'] )['body'] ?? '' ), $out['answer'] );
		$this->assertStringNotContainsString( 'Jun 13', $out['answer'], 'one sentence, not two' );
	}

	/* ─────────────────────────── several turns, one process ─────────────────────────── */

	public function test_the_second_turn_of_a_process_has_its_line_too(): void {
		$this->router( array( self::SAID, 'In May it was $1,500.50.' ) );
		ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertStringEndsWith( self::LINE, ZANA_Chat::send( 1, 0, 'Explain our revenue in May by month, please' )['answer'] );
	}

	/* ─────────────────────────── a day like any other ─────────────────────────── */

	public function test_nothing_is_added_when_the_copy_is_current(): void {
		$this->fb->fail             = false;
		$this->copy['caught_up_at'] = '2026-06-15 14:40:00';
		$this->copy['last_error']   = '';
		$router = $this->router( array( self::SAID ) );
		$out    = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertSame( self::SAID, $out['answer'] );
		$this->assertSame( array(), $this->fb->calls );
		$this->assertStringContainsString( 'From the site\'s hourly copy of the billing system, complete up to 2:40 pm UTC', self::sent( $router ) );
	}

	public function test_nothing_outside_a_turn_reads_an_old_copy(): void {
		$this->router( array() );
		$d = ZANA_Copy_First::data_context( array(), 'Explain our revenue in May by town, please', 1, array( 'research' => true ) );
		$this->assertStringContainsString( 'NO FIGURES for this range', $d['text'] );
		$this->assertStringNotContainsString( '1,500.50', $d['text'], 'nobody would say how old it is' );
		$d = ZANA_Ledger_Reports::data_context( array(), 'How many customers per year do we have?', 1 );
		$this->assertStringContainsString( 'NO FIGURES for these', $d['text'] );
	}

	/** A turn on the shared device is refused before anything is read or kept. */
	public function test_the_shared_device_is_given_nothing(): void {
		$router = $this->router( array( self::SAID ) );
		$GLOBALS['zdz_test_user_roles'][1] = array( 'zdz_general' );
		$out = ZANA_Chat::send( 1, 0, 'Explain our revenue in May by town, please' );
		$this->assertFalse( $out['ok'] );
		$this->assertStringNotContainsString( '1,500.50', json_encode( $out ) );
		$this->assertSame( array( array(), array() ), array( $this->fb->calls, $router->fake->requests ) );
		$this->assertFalse( ZANA_Copy_Age::in_turn() );
	}
}
