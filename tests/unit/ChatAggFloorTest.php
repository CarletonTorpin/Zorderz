<?php
/**
 * An account whose chat is totals only gets nothing from any other source of the chat: every way into one refuses it.
 *
 * Each way in is asked three ways for the account: signed in; named, in a background run with nobody signed in; and
 * signed in while somebody else's account is named. Each refuses, and nothing is read, asked or sent. For an
 * administrator, a salesperson, an account in Privacy View without the level, and one whose chat switch is off, it
 * answers exactly what it answers where there are no levels.
 *
 *   the turn, its background copy, the model client, the day's allowance · deep research: none started, continued or
 *   shown, a live one closed with the refusal alone · Charts, records, other apps, web pages · the ledger's readers:
 *   figures, documents, leads, quick answers, home figures, the shortlist, the data blocks · the routes before the
 *   model · what is learned from drafts · the instructions' own line
 *
 * (Its replies in a Messages thread: AssistantMessageRepliesTest. The lane's own answers and the nets: ChatAggLaneTest.)
 * Invented data only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once __DIR__ . '/research-test-doubles.php';
require_once __DIR__ . '/support/agg-lane-doubles.php';
foreach ( array( 'measurements', 'copy-first', 'lead-shortlist', 'background', 'style-memory', 'writing-voice' ) as $zdz_agg_floor_part ) {
	require_once ZANA_DIR . 'includes/class-zana-' . $zdz_agg_floor_part . '.php';
}
unset( $zdz_agg_floor_part );

final class ChatAggFloorTest extends TestCase {

	const NO = 'Not available at this access level';
	const ME = Zdz_Test_Agg::TOTALS;

	/** @var array what was read, asked or sent */
	private $read = array();

	protected function setUp(): void {
		zdz_test_ldg_reset();
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['wpdb']               = new Zdz_Test_Agg_DB();
		$GLOBALS['zdz_test_filters']   = array();
		$GLOBALS['zdz_test_user_meta'] = array();
		ZDZ_Capabilities::flush();
		Zdz_Test_Agg::up();
		$this->read = array();
		$seen       = function ( string $what, $says = array() ) {
			return function ( ...$a ) use ( $what, $says ) {
				$this->read[] = $what;
				return $says;
			};
		};
		$row = array( 'id' => 1, 'd' => '2026-05-04', 'amount' => 1200, 'paid' => 1200, 'outstanding' => 0, 'paid_date' => '2026-05-04', 'due_date' => '2026-05-04', 'customer_id' => 1, 'customer_name' => 'Example Co', 'city' => 'Riverton', 'zip' => '', 'vis_state' => 0, 'status' => 4, 'lead_source' => '', 'rep_code' => '', 'mix' => '', 'brands' => '' );
		ZANA_Ledger_Figures::$rows      = $seen( 'invoices', array( $row ) );
		ZANA_Ledger_Figures::$lead_rows = $seen( 'leads' );
		ZANA_Billing_Gaps::$estimates   = $seen( 'estimates' );
		ZANA_Billing_Gaps::$customer_docs = $seen( 'customer documents', array( 'invoices' => array(), 'linked' => array() ) );
		ZANA_Measurements::$rows        = array();
		ZANA_Invoice_Doc::$fetcher      = $seen( 'a document' );
		ZANA_Home_Figures::$coverage    = array();
		ZANA_Home_Figures::$notes       = $seen( 'notes' );
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage      = function () {
			$k = array( 'rows' => 3, 'complete' => true, 'loaded_from' => 2024, 'caught_up_at' => '2026-06-15 14:40:00', 'last_error' => false, 'relabelling' => false );
			return array( 'invoices' => $k, 'estimates' => $k );
		};
		ZANA_Lead_Shortlist::$rows      = $seen( 'the shortlist', array() );
		ZANA_Lead_Shortlist::$recent    = $seen( 'recent invoices', array() );
		ZANA_Lead_Shortlist::$now       = gmmktime( 15, 0, 0, 6, 15, 2026 );
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for    = array( 'measures' => array( 'jobs' => 'Jobs' ) );
		ZANA_Charts_Tool::$invoke       = $seen( 'Charts', array( 'success' => true, 'rows' => array() ) );
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'on'; };
		ZANA_Records::$invoke           = $seen( 'records', array( 'success' => true ) );
		ZANA_App_Reads::reset();
		ZANA_App_Reads::$why_not        = function () { return ''; };
		ZANA_App_Reads::$invoke         = $seen( 'another app', array( 'success' => true, 'message' => 'Alex Example can.' ) );
	}

	protected function tearDown(): void {
		Zdz_Test_Agg::down();
		zdz_test_ldg_reset();
		ZANA_Ledger_Access::$context   = null;
		ZANA_Ledger::$fb               = null;
		ZANA_Ledger::$ns               = null;
		ZANA_Measurements::$rows       = null;
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage     = null;
		ZANA_Lead_Shortlist::$rows     = null;
		ZANA_Lead_Shortlist::$recent   = null;
		ZANA_Lead_Shortlist::$now      = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for   = null;
		ZANA_Charts_Tool::$invoke      = null;
		ZANA_Records::reset();
		ZANA_Records::$state_for       = null;
		ZANA_Records::$invoke          = null;
		ZANA_App_Reads::reset();
		ZANA_App_Reads::$why_not       = null;
		ZANA_App_Reads::$invoke        = null;
		ZANA_Page_Nav::reset( null );
		Zdz_Research_Fixture::down();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'],
			$GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	/**
	 * $ask( uid ) is refused ($refusal) for the account in each of the three ways, with nothing read; and answers
	 * everyone else as it does where there are no levels.
	 */
	private function floor( string $what, callable $ask, $refusal ): void {
		foreach ( array( 'signed in' => array( self::ME, self::ME ), 'named, nobody signed in' => array( 0, self::ME ), 'signed in, another named' => array( self::ME, Zdz_Test_Agg::OWNER ) ) as $how => $who ) {
			$GLOBALS['zdz_test_current_user'] = $who[0];
			$this->read                       = array();
			$this->assertSame( $refusal, $ask( $who[1] ), $what . ': ' . $how );
			$this->assertSame( array(), $this->read, $what . ': nothing is read, ' . $how );
		}
		foreach ( array( Zdz_Test_Agg::OWNER, Zdz_Test_Agg::SALES, Zdz_Test_Agg::PLAIN, Zdz_Test_Agg::SWITCH ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_No_Such_Kernel' ) );
			$before = $ask( $uid );
			Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel' ) );
			$this->assertEquals( $before, $ask( $uid ), $what . ': account ' . $uid . ' is answered as before' );
			$this->assertNotSame( $refusal, $before, $what . ': the refusal is this level\'s alone' );
		}
	}

	private function router( array $answers ) {
		$GLOBALS['wpdb']             = new Zdz_Test_Wpdb();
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

	/* ── the turn and the model ─────────────────────────────────────────────── */

	public function test_no_turn_is_ever_run_for_it(): void {
		$router = $this->router( array( ZDZ_LLM_Fake::answer( 'Good morning to you.' ) ) );
		foreach ( array( array( self::ME, self::ME ), array( 0, self::ME ), array( self::ME, 1 ) ) as $who ) {
			$GLOBALS['zdz_test_current_user'] = $who[0];
			$r = ZANA_Chat::send( $who[1], 0, 'How much did we sell last month?' );
			$this->assertSame( array( false, 0, self::NO, self::NO, 'refuse' ), array( $r['ok'], $r['session_id'], $r['error'], $r['answer'], $r['verdict'] ) );
		}
		$this->assertSame( array(), $GLOBALS['wpdb']->tables, 'nothing is stored' );
		$this->assertSame( array(), $router->fake->requests, 'nothing leaves the site' );
		$this->assertSame( array(), $this->read, 'and nothing is read' );
		$this->assertSame( array(), Zdz_Test_Agg_Door::$asked, 'nor is Charts asked for a turn that is not its own request' );

		$GLOBALS['zdz_test_current_user'] = 1;
		ZANA_Records::$state_for          = function () { return 'off'; };
		ZANA_Charts_Tool::$vocab_for      = array();
		$this->assertStringContainsString( 'Good morning to you.', ZANA_Chat::send( 1, 0, 'Good morning' )['answer'], 'an administrator\'s turn is as it was' );
	}

	public function test_no_model_is_asked_for_it(): void {
		$router = $this->router( array( ZDZ_LLM_Fake::answer( 'Hello.' ), ZDZ_LLM_Fake::answer( 'Hello.' ) ) );
		$msgs   = array( array( 'role' => 'user', 'content' => 'Say hello' ) );
		foreach ( array( array( self::ME, self::ME ), array( 0, self::ME ), array( self::ME, 1 ), array( self::ME, 0 ) ) as $who ) {
			$GLOBALS['zdz_test_current_user'] = $who[0];
			foreach ( array( array(), array( 'web' => true ), array( 'reason' => true ) ) as $opts ) {
				$r = ( new ZANA_LLM_Client( $who[1] ) )->chat( $msgs, $opts );
				$this->assertSame( array( false, '', self::NO, 'refused' ), array( $r['ok'], $r['text'], $r['error'], $r['kind'] ) );
			}
			$r = ZANA_Research_Tools::ask( array( 'id' => 1, 'user_id' => $who[1] ), 'web', $msgs );
			$this->assertSame( array( false, self::NO ), array( $r['ok'], $r['error'] ), 'nor for a research run' );
			$this->assertSame( self::NO, ZANA_Allowance::refusal( $who[1] ), 'whatever its level: an owner\'s account has no other daily stop' );
		}
		$this->assertSame( array(), $router->fake->requests );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertTrue( ( new ZANA_LLM_Client( 1 ) )->chat( $msgs )['ok'] );
		$this->assertNull( ZANA_Allowance::refusal( 1 ) );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertNull( ZANA_Allowance::refusal( 0 ), 'the site\'s own background work' );
	}

	public function test_nothing_is_queued_for_it(): void {
		foreach ( array( array( self::ME, self::ME ), array( 0, self::ME ), array( self::ME, 1 ) ) as $who ) {
			$GLOBALS['zdz_test_current_user'] = $who[0];
			$this->assertSame( array( 'ok' => false, 'error' => self::NO ), ZANA_Background::enqueue( $who[1], 0, 'How many jobs?' ) );
		}
		$this->assertSame( array(), $GLOBALS['wpdb']->other, 'no job is kept' );
		$src = (string) file_get_contents( ZANA_DIR . 'includes/class-zana-background.php' );
		$run = substr( $src, (int) strpos( $src, 'public static function run_job(' ), 2600 );
		$this->assertStringContainsString( 'ZANA_Chat::send(', $run, 'one that was queued before runs the same turn, which refuses' );
	}

	/* ── deep research ──────────────────────────────────────────────────────── */

	/** The owner's account of the research fixture at the level (or no longer). */
	private static function totals_only( bool $on ): void {
		Zdz_Test_Agg_Kernel::$on    = $on ? array( Zdz_Research_Fixture::OWNER => true ) : array();
		Zdz_Test_Agg_Kernel::$level = $on ? array( Zdz_Research_Fixture::OWNER => 'aggregate' ) : array();
	}

	/** A run that has gathered something and has work left, with its message in the chat. */
	private function run_in_progress(): int {
		$F = 'Zdz_Research_Fixture';
		$F::up();
		Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel' ) );
		self::totals_only( false );
		ZANA_Research_Tools::$own = function () {
			$this->read[] = 'the business\'s data';
			return array( 'ok' => true, 'text' => 'Sales last year were $120,000 across 300 invoices. Alex Example had the most.', 'how' => 'rule' );
		};
		$F::$router->fake->script = array( $F::plan( array( array( 'q' => 'What were our sales last year?', 'tool' => 'data' ), array( 'q' => 'And the year before?', 'tool' => 'data' ) ) ) );
		$t  = ZANA_Research::turn( $F::OWNER, $F::SESSION, 'Please do deep research on our sales', array() );
		$id = (int) $t['run'];
		$F::message( $id );
		$F::pump();
		$this->assertSame( '', ZANA_Research::approve( $id, $F::OWNER, false ) );
		$F::step();
		$notes = (string) ZANA_Research_Store::get( $id )['notes'];
		ZANA_Research_Store::set( $id, array( 'notes' => $notes . "\n- Sales last year were \$120,000. Alex Example had the most." ) );
		$this->assertTrue( ZANA_Research::has_findings( (array) ZANA_Research_Store::get( $id ) ), 'it has gathered something' );
		$this->read = array();
		return $id;
	}

	public function test_a_run_in_progress_is_closed_with_the_refusal_alone(): void {
		$F     = 'Zdz_Research_Fixture';
		$id    = $this->run_in_progress();
		$calls = count( $F::$router->fake->requests );
		self::totals_only( true );
		$GLOBALS['zdz_test_current_user'] = 0;   // the runner: nobody is signed in
		$F::pump();
		$run = ZANA_Research_Store::get( $id );
		$this->assertFalse( ZANA_Research_Store::is_live( $run ) );
		$this->assertSame( 'stopped', $run['phase'] );
		$said = array_values( array_filter( array_column( $GLOBALS['wpdb']->rows( 'zana_messages' ), 'body' ), function ( $b ) { return false !== strpos( $b, self::NO ); } ) );
		$this->assertCount( 1, $said, 'its chat gets the refusal' );
		$this->assertSame( self::NO, $said[0], 'and nothing the run had gathered' );
		$this->assertSame( array( $calls, array() ), array( count( $F::$router->fake->requests ), $this->read ), 'nothing more is asked, read or spent' );
	}

	public function test_however_a_run_ends_its_findings_stay_out_of_such_a_chat(): void {
		$F = 'Zdz_Research_Fixture';
		foreach ( array(
			'stopped'   => function ( int $id ) { ZANA_Research::on_stopped( array( 'state' => array( 'run' => $id ) ), 'person' ); },
			'failed'    => function ( int $id ) { ZANA_Research::on_failed( array( 'state' => array( 'run' => $id ) ), 'x' ); },
			'abandoned' => function ( int $id ) { ZANA_Research::on_abandoned( array( 'state' => array( 'run' => $id ) ), 'steps' ); },
		) as $how => $end ) {
			$id = $this->run_in_progress();
			self::totals_only( true );
			$end( $id );
			$all = implode( "\n", array_column( $GLOBALS['wpdb']->rows( 'zana_messages' ), 'body' ) );
			$this->assertStringContainsString( self::NO, $all, $how );
			$this->assertStringNotContainsString( '120,000', $all, $how );
			$this->assertStringNotContainsString( 'Alex Example', $all, $how );
			$this->assertSame( '', (string) ZANA_Research_Store::get( $id )['final'], $how );
			$F::down();
		}
		$id = $this->run_in_progress();
		ZANA_Research::on_stopped( array( 'state' => array( 'run' => $id ) ), 'person' );
		$this->assertStringContainsString( '120,000', implode( "\n", array_column( $GLOBALS['wpdb']->rows( 'zana_messages' ), 'body' ) ), 'anyone else still gets what a stopped run had gathered' );
	}

	public function test_no_run_is_started_continued_or_shown(): void {
		$F  = 'Zdz_Research_Fixture';
		$id = $this->run_in_progress();
		$this->assertIsArray( ZANA_Research::status( $id, $F::OWNER ) );
		$this->assertSame( '', ZANA_Research_Gate::person_refusal( $F::OWNER ) );
		self::totals_only( true );
		$this->assertNull( ZANA_Research::status( $id, $F::OWNER ), 'the run it already has is not shown' );
		$this->assertSame( self::NO, ZANA_Research_Gate::person_refusal( $F::OWNER ) );
		$this->assertSame( self::NO, ZANA_Research_Gate::refusal( $F::OWNER ) );
		$before = count( $GLOBALS['wpdb']->rows( 'zana_research' ) );
		$this->assertSame( 0, ZANA_Research::start( $F::OWNER, $F::SESSION, 'our sales' ) );
		$this->assertSame( 0, ZANA_Research::continue_from( $id, $F::OWNER, $F::SESSION ) );
		$this->assertCount( $before, $GLOBALS['wpdb']->rows( 'zana_research' ), 'and no row is made for one' );
		$this->assertStringContainsString( self::NO, ZANA_Research::approve( $id, $F::OWNER, true ) . ' ' . self::NO );
	}

	public function test_a_plan_waiting_for_start_cannot_be_started(): void {
		$F = 'Zdz_Research_Fixture';
		$F::up();
		Zdz_Test_Agg::set( array( 'kernel' => 'Zdz_Test_Agg_Kernel' ) );
		self::totals_only( false );
		$F::$router->fake->script = array( $F::plan( array( array( 'q' => 'What were our sales last year?', 'tool' => 'data' ) ) ) );
		$id                       = (int) ZANA_Research::turn( $F::OWNER, $F::SESSION, 'Please do deep research on our sales', array() )['run'];
		$F::message( $id );
		$F::pump();
		self::totals_only( true );
		$this->assertSame( self::NO . '.', ZANA_Research::approve( $id, $F::OWNER, true ) );
		$this->assertSame( 0, (int) ZANA_Research_Store::get( $id )['approved'] );
	}

	public function test_no_web_page_and_no_business_question_for_a_run_of_its(): void {
		ZANA_Research_Tools::$page_reader = function () {
			$this->read[] = 'a page';
			return array( 'ok' => true, 'text' => 'A page.' );
		};
		$this->floor( 'a web page', function ( int $uid ) { return ZANA_Research_Tools::page_text( array( 'id' => 1, 'user_id' => $uid ), 'https://example.com/a', time() + 60 ); }, null );
		ZANA_Research_Tools::$own = function () {
			$this->read[] = 'the business\'s data';
			return array( 'ok' => true, 'text' => 'Sales were $1.', 'how' => 'rule' );
		};
		$this->floor( 'a question about the business', function ( int $uid ) {
			$r = ZANA_Research_Tools::own_answer( array( 'id' => 1, 'user_id' => $uid ), 'What were our sales?', 60 );
			return array( $r['ok'], $r['text'], $r['error'], $r['kind'], $r['verified'] );
		}, array( false, '', self::NO, 'refused', array() ) );
	}

	/* ── Charts, records, other apps ────────────────────────────────────────── */

	public function test_charts_is_not_asked_through_the_chats_own_tool(): void {
		$this->floor( 'may use Charts', function ( int $uid ) { return ZANA_Charts_Tool::available( $uid ); }, false );
		$this->floor( 'its lists', function ( int $uid ) { return ZANA_Charts_Tool::vocab( $uid ); }, array() );
		$this->floor( 'a chart', function ( int $uid ) {
			ZANA_Charts_Tool::reset();
			return ZANA_Charts_Tool::run_specs( array( 'measure' => 'jobs' ), $uid, array( 'measures' => array( 'jobs' => 'Jobs' ) ) );
		}, array() );
	}

	public function test_no_record_is_looked_up(): void {
		$this->floor( 'may read records', function ( int $uid ) { return ZANA_Records::state( $uid ); }, 'off' );
		$this->floor( 'a lookup', function ( int $uid ) {
			ZANA_Records::reset();
			return ZANA_Records::run( array( array( 'op' => 'search' ) ), array(), $uid );
		}, array() );
	}

	public function test_no_other_app_is_asked(): void {
		$verb = 'roles.who_can';
		$this->floor( 'another app', function ( int $uid ) use ( $verb ) {
			ZANA_App_Reads::reset();
			return ZANA_App_Reads::ask( $verb, array( 'q' => 'x' ), $uid );
		}, array( 'success' => false, 'answered' => false, 'denied' => true, 'reason' => 'access_level', 'message' => self::NO, 'verb' => $verb ) );
	}

	/* ── the stored copy of billing and the CRM ─────────────────────────────── */

	public function test_the_ledger_opens_nothing_for_it(): void {
		foreach ( array( 'company', 'mine', 'leads', 'list', 'doc_all', 'doc_own', 'list_own' ) as $what ) {
			$GLOBALS['zdz_test_current_user'] = self::ME;
			$this->assertSame( 'access_level', ZANA_Ledger_Access::why_not( ZANA_Ledger_Access::context( self::ME ), $what ), $what );
			$this->assertSame( 'access_level', ZANA_Ledger_Access::why_not( ZANA_Ledger_Access::context( 1 ), $what ), $what . ': another account named' );
		}
		$this->assertSame( self::NO, ZANA_Ledger_Access::refusal_text( 'access_level' ) );
		$c = ZANA_Ledger_Access::normalize( array( 'user_id' => 9, 'tier' => 'admin', 'aggregate' => 1, 'revenue' => true, 'others' => true, 'own' => true, 'codes' => array( 'AB' ) ) );
		$this->assertSame( array( true, false, false, false, array() ), array( $c['aggregate'], $c['revenue'], $c['others'], $c['own'], $c['codes'] ), 'no right lifts it' );
		foreach ( array( 1, 7, 8, 12 ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$this->assertSame( '', ZANA_Ledger_Access::why_not( ZANA_Ledger_Access::context( $uid ), 'company' ), 'account ' . $uid );
		}
	}

	public function test_the_ledgers_check_is_asked_each_time(): void {
		ZANA_Ledger_Access::$context      = null;   // the account's own rights, remembered for the request
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertFalse( ZANA_Ledger_Access::context( 1 )['aggregate'] );
		$GLOBALS['zdz_test_current_user'] = self::ME;
		$this->assertTrue( ZANA_Ledger_Access::context( 1 )['aggregate'], 'the account signed in now is totals only' );
		$GLOBALS['zdz_test_current_user'] = 0;
		$this->assertFalse( ZANA_Ledger_Access::context( 1 )['aggregate'], 'and nothing of that is remembered for the next' );
		$this->assertTrue( ZANA_Ledger_Access::context( self::ME )['aggregate'] );
	}

	public function test_no_reader_of_the_ledger_answers_it(): void {
		$denied = function ( string $verb ) {
			return array( 'success' => false, 'denied' => true, 'reason' => 'access_level', 'message' => self::NO, 'verb' => $verb );
		};
		$this->floor( 'home figures', function ( int $uid ) { return ZANA_Home_Figures::from_capability( array( 'user_id' => $uid, 'month' => '2026-05' ) ); }, $denied( ZANA_Home_Figures::VERB ) );
		$this->floor( 'the shortlist', function ( int $uid ) { return ZANA_Lead_Shortlist::from_capability( array( 'user_id' => $uid, 'places' => array( 'Riverton' ) ) ); }, $denied( ZANA_Lead_Shortlist::VERB ) );
		foreach ( array( 'How much did we sell last month?', 'Which accepted estimates were never invoiced?', 'How many leads came from each source in May?', 'x' ) as $q ) {
			$this->floor( 'a quick answer: ' . $q, function ( int $uid ) use ( $q ) {
				$r = ZANA_Quick_Answers::answer( $q, $uid );
				unset( $r['ms'] );
				return $r;
			}, array( 'success' => true, 'answered' => false, 'reason' => 'access_level' ) );
		}
		$this->floor( 'measured sizes', function ( int $uid ) { return ZANA_Measurements::answer( $uid, array( 'kinds' => array(), 'years' => array() ) ); }, self::NO );
		$this->floor( 'a document', function ( int $uid ) {
			$GLOBALS['zdz_test_transients'] = array();
			return ZANA_Invoice_Doc::open( $uid, 'invoice', '1001' )['code'];
		}, 'refused' );
		$this->floor( 'a customer\'s link', function ( int $uid ) {
			$GLOBALS['zdz_test_transients'] = array();
			return ZANA_Invoice_Doc::link( $uid, '1001' )['code'];
		}, 'refused' );
	}

	public function test_no_figure_of_the_ledger_reaches_its_chat(): void {
		$q     = 'How much did we sell in May 2026?';
		$empty = array( 'text' => '', 'verified_figures' => array() );
		$this->floor( 'the figures of a range', function ( int $uid ) use ( $q, $empty ) {
			ZANA_Copy_First::reset();
			return ZANA_Copy_First::data_context( $empty, $q, $uid );
		}, $empty );
		$this->floor( 'a rule\'s answer', function ( int $uid ) use ( $q ) {
			ZANA_Copy_First::reset();
			return ZANA_Copy_First::route( $uid, $q );
		}, null );
		$state             = ZANA_Ledger::state();
		$state['invoices'] = array_merge( $state['invoices'], array( 'done' => true, 'rows' => 1, 'loaded_from' => 2025, 'last_ok' => '2026-06-15 14:00:00' ) );
		update_option( ZANA_Ledger::STATE_OPTION, $state );
		$this->floor( 'the ledger\'s report', function ( int $uid ) use ( $empty ) { return ZANA_Ledger_Reports::data_context( $empty, 'who are our top customers', $uid ); }, $empty );
		$GLOBALS['zdz_test_current_user'] = self::ME;
		$this->read                       = array();
		$p                                = array( '2026-05-01', '2026-05-31', 'May 2026' );
		$r                                = ZANA_Copy_First::read( 'invoices', $p, ZANA_Ledger_Access::context( self::ME ) );
		$this->assertSame( array( 'none', 'viewer', array() ), array( $r['how'], $r['why'], $r['rows'] ), 'nor is the billing system read in its place' );
		$this->assertSame( array(), $this->read );
	}

	/* ── what stands before and around the model ────────────────────────────── */

	public function test_the_routes_before_the_model_say_the_refusal(): void {
		foreach ( array( 'show me my e-mails', 'who can help tomorrow?', 'How much did we sell last month?', 'reply to #1' ) as $q ) {
			$r = ZANA_Routes::before_model( self::ME, $q, array() );
			$this->assertSame( array( 'answer' => self::NO, 'kind' => 'access_level', 'plan' => array() ), $r, $q );
		}
		$this->assertSame( array(), $this->read );
		$GLOBALS['zdz_test_current_user'] = 8;
		$this->assertNotSame( self::NO, ZANA_Routes::before_model( 8, 'Good morning', array() )['answer'] );
	}

	public function test_nothing_is_learned_from_it_or_read_for_it(): void {
		$GLOBALS['zdz_test_user_caps'] = array( 9 => array( 'manage_options' ), 1 => array( 'manage_options' ), 12 => array( 'manage_options' ), 8 => array( 'manage_options' ), 7 => array( 'manage_options' ) );
		$this->floor( 'how it writes', function ( int $uid ) { return ZANA_Style_Memory::enabled_for( $uid ); }, false );
		unset( $GLOBALS['zdz_test_user_caps'] );
	}

	/** The registry refuses the verb for it; a direct call is refused too, whoever it is made for. */
	public function test_no_voice_no_name_and_no_mail_for_another_apps_draft(): void {
		$mail = 0;
		$was  = ZANA_Writing_Voice::$examples;
		ZANA_Writing_Voice::$examples = function () use ( &$mail ) { $mail++; return array( 'ok' => true, 'examples' => array() ); };
		try {
			$r = ZANA_Writing_Voice::from_capability( array( 'user_id' => self::ME, 'topic' => 'a visit' ) );
			$this->assertSame( array( false, true, 'access_level' ), array( $r['success'], $r['denied'], $r['reason'] ) );
			foreach ( array( 'voice', 'rules', 'examples', 'first_name' ) as $k ) {
				$this->assertArrayNotHasKey( $k, $r );
			}
			$this->assertSame( 0, $mail, 'its mail was not read' );
			$GLOBALS['zdz_test_current_user'] = self::ME;
			$r = ZANA_Writing_Voice::from_capability( array( 'user_id' => 1, 'topic' => 'a visit' ) );
			$this->assertSame( 'access_level', $r['reason'], 'nor for somebody else, asked by it' );
		} finally {
			ZANA_Writing_Voice::$examples = $was;
		}
	}

	public function test_the_instructions_say_the_level(): void {
		$b = ZANA_Prompt_Builder::permissions_block( self::ME );
		$this->assertStringStartsWith( 'ACCESS LEVEL: totals only.', $b );
		$this->assertStringContainsString( self::NO, $b );
		$GLOBALS['zdz_test_current_user'] = 1;
		$this->assertStringNotContainsString( 'ACCESS LEVEL', ZANA_Prompt_Builder::permissions_block( 1 ) );
	}
}
