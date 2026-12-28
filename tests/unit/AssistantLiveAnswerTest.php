<?php
/**
 * An answer shown while it is being written (ZANA_Live_Answer, ZANA_LLM_Client::$on_text, ZANA_Background::status()):
 *
 *   - what shows: finished lines, up to the first thing the server has to read, check or draw itself; math as plain text,
 *     access codes cut, links as words, library citations left out, and nothing the outbound gate would refuse;
 *   - the model client: only an answer call, only with a router that can, only when someone reads along; a made-up name is
 *     taken out of the lines before they are handed over, customer codes are words again, a line still being written waits;
 *   - a whole background turn: the row holds the lines so far, the page's status call hands them to the asker alone, the
 *     finished answer is the same as without it and the row lets go of them; a turn that asks for charts first shows the
 *     answer, not the request;
 *   - never for an account in Privacy View, never when it is switched off, never without a row; a row that cannot take the
 *     lines loses nothing, and a turn that was removed stops being written (and paid for);
 *   - a turn its person stops: nothing its answer asked for is run or held, the chat keeps the lines they had seen and
 *     that it was stopped, nobody else can stop it, and an answer that is there already stays.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
foreach ( array( 'live-answer', 'background' ) as $zdz_test_live_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_live_f . '.php';
}

if ( ! class_exists( 'Zdz_Live_Router' ) ) {
	/** A router that writes each answer piece by piece to whoever reads along, then gives it whole. */
	final class Zdz_Live_Router extends ZDZ_Core_LLM {
		public $script  = array();   // each: { pieces, stop?, error? }
		public $asked   = array();   // { role, request, along }
		public $between = null;      // fn( string $so_far ) after each piece
		public function handle( $role, array $request, array $ctx ) {
			$a             = (array) array_shift( $this->script );
			$this->asked[] = array( 'role' => $role, 'request' => $request, 'along' => isset( $ctx['on_text'] ) );
			$all           = '';
			foreach ( (array) ( $a['pieces'] ?? array() ) as $p ) {
				$all .= $p;
				if ( isset( $ctx['on_text'] ) && false === call_user_func( $ctx['on_text'], $all, 1 ) ) {
					return new WP_Error( 'zdz_llm_cancelled', 'Stopped.', array( 'usd_milli' => 7 ) );
				}
				if ( $this->between ) {
					call_user_func( $this->between, $all );
				}
			}
			return $a['error'] ?? array( 'text' => $all, 'usd' => 0.01, 'model' => 'example-large-1', 'tries' => 1, 'stop' => $a['stop'] ?? 'end_turn' );
		}
	}

	/** The database double, with the turn's own row read and written the way MySQL does: a changed row counts, an unchanged one does not. */
	final class Zdz_Live_Wpdb extends Zdz_Test_Wpdb {
		public $no_column = false;
		public function get_results( $q, $out = null ) {
			if ( preg_match( '/FROM wp_zana_turn_jobs WHERE user_id = (\d+) ORDER BY id DESC/', $q, $m ) ) {
				return array_reverse( array_values( array_filter( $this->tables['wp_zana_turn_jobs'] ?? array(), static fn( $r ) => (int) $r['user_id'] === (int) $m[1] ) ) );
			}
			return parent::get_results( $q, $out );
		}
		public function update( $table, array $data, array $where, $f1 = null, $f2 = null ) {
			if ( 'wp_zana_turn_jobs' !== $table ) {
				return parent::update( $table, $data, $where, $f1, $f2 );
			}
			if ( $this->no_column && array_key_exists( 'partial_text', $data ) ) {
				return false;
			}
			$row = $this->tables[ $table ][ (int) $where['id'] ] ?? null;
			foreach ( $where as $k => $v ) {
				if ( null === $row || (string) ( $row[ $k ] ?? '' ) !== (string) $v ) {
					return 0;
				}
			}
			$new = array_merge( $row, $data );
			if ( $new === $row ) {
				return 0;
			}
			$this->tables[ $table ][ (int) $where['id'] ] = $new;
			return 1;
		}
		public function get_row( $q, $out = null, $y = 0 ) {
			if ( ! preg_match( '/FROM (\S+) WHERE id = (\d+)(?: AND user_id = (\d+))?$/', trim( $q ), $m ) ) {
				return null;
			}
			$row = $this->tables[ $m[1] ][ (int) $m[2] ] ?? null;
			return $row && ( ! isset( $m[3] ) || (int) $row['user_id'] === (int) $m[3] ) ? $row : null;
		}
		public function get_var( $q ) {
			if ( preg_match( '/^SELECT status FROM (\S+) WHERE id = (\d+)$/', trim( $q ), $m ) ) {
				return $this->tables[ $m[1] ][ (int) $m[2] ]['status'] ?? null;
			}
			return parent::get_var( $q );
		}
	}
}

final class AssistantLiveAnswerTest extends TestCase {

	const ASK = 'What should we say about the new parking rules?';

	/** @var Zdz_Live_Router */
	private $router;

	protected function setUp(): void {
		unset( $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_users'] );
		$GLOBALS['wpdb']                  = new Zdz_Live_Wpdb();
		$GLOBALS['zdz_test_options']      = array( 'zdz_llm_ledger_db' => ZDZ_LLM_Ledger::DB_VERSION );
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_user_meta']    = array();
		$GLOBALS['zdz_test_user_roles']   = array( 1 => array( 'administrator' ), 2 => array( 'zdz_sales' ) );
		$GLOBALS['zdz_test_current_user'] = 1;
		ZANA_Records::reset();
		ZANA_Records::$state_for        = function () { return 'off'; };
		ZANA_Name_Variants::$map        = array();
		ZANA_Name_Variants::$word_class = false;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for     = array();
		ZANA_Charts_Tool::$invoke        = null;
		ZANA_Company_Facts::$rows        = array();
		ZANA_Allowance::$today           = function () { return '2026-03-04'; };
		ZANA_LLM_Client::$decoder        = function ( $t ) { return str_replace( '⟦e:abc123⟧', 'Riley Example', $t ); };
		ZANA_LLM_Client::$stream_roles   = array( 'chat', 'reason' );
		ZANA_LLM_Client::$look_every_s   = 0;
		$this->router                    = new Zdz_Live_Router();
		ZDZ_Core_LLM::set_instance( $this->router );
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		ZANA_Live_Answer::begin( 0, 0 );
		ZANA_Records::reset();
		ZANA_Records::$state_for        = null;
		ZANA_Name_Variants::$map        = null;
		ZANA_Name_Variants::$word_class = null;
		ZANA_Charts_Tool::reset();
		ZANA_Charts_Tool::$vocab_for     = null;
		ZANA_Charts_Tool::$invoke        = null;
		ZANA_Company_Facts::$rows        = null;
		ZANA_Allowance::$today           = null;
		ZANA_LLM_Client::$decoder        = null;
		ZANA_LLM_Client::$stream_roles   = null;
		ZANA_LLM_Client::$look_every_s   = 1.2;
		ZDZ_Core_LLM::set_instance( null );
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
	}

	/** A queued turn of person $uid; its row's id. */
	private function queued( int $uid = 1, string $ask = self::ASK ): int {
		$GLOBALS['wpdb']->insert( 'wp_zana_turn_jobs', array( 'user_id' => $uid, 'session_id' => 0, 'status' => 'queued', 'message' => $ask, 'result_json' => null, 'partial_text' => null, 'error_msg' => null ) );
		return (int) $GLOBALS['wpdb']->insert_id;
	}

	private function row( int $id ): array {
		return (array) ( $GLOBALS['wpdb']->tables['wp_zana_turn_jobs'][ $id ] ?? array() );
	}

	/** Run a turn while the page asks about it after every piece: { seen: what the page was handed, status: the last answer }. */
	private function watch( int $id, array $script, int $asker = 1 ): array {
		$seen                  = array();
		$this->router->script  = $script;
		$this->router->between = function () use ( &$seen, $id, $asker ) {
			$s = ZANA_Background::status( $asker, $id );
			if ( isset( $s['partial'] ) && end( $seen ) !== $s['partial'] ) {
				$seen[] = $s['partial'];
			}
		};
		ZANA_Background::run_job( $id );
		return array( 'seen' => $seen, 'status' => ZANA_Background::status( $asker, $id ) );
	}

	/* ─────────────────────────── a chat opened again ─────────────────────────── */

	public function test_a_question_without_an_answer_leads_back_to_its_turn(): void {
		$now  = current_time( 'mysql' );
		$jobs = 'wp_zana_turn_jobs';
		$id   = $this->queued( 1, ' <b>How did May go?</b> ' );
		$set  = static function ( array $to ) use ( $id, $jobs ) {
			$GLOBALS['wpdb']->tables[ $jobs ][ $id ] = $to + $GLOBALS['wpdb']->tables[ $jobs ][ $id ];
		};
		$set( array( 'status' => 'running', 'updated_at' => $now ) );
		$this->assertSame( $id, ZANA_Background::open_turn( 1, 7, 'How did May go?' ), 'a first question is queued before its chat has a number' );
		$this->assertSame( 0, ZANA_Background::open_turn( 1, 7, 'How did June go?' ) );
		$this->assertSame( 0, ZANA_Background::open_turn( 2, 7, 'How did May go?' ), 'only to the person who asked' );

		$set( array( 'updated_at' => gmdate( 'Y-m-d H:i:s', strtotime( $now . ' UTC' ) - 3 * ZANA_Chat::BUDGET_S ) ) );
		$this->assertSame( 0, ZANA_Background::open_turn( 1, 7, 'How did May go?' ), 'a turn that died is not waited for' );

		$set( array( 'status' => 'error', 'result_json' => '{"ok":false,"session_id":7,"answer":"The Ai is busy."}' ) );
		$this->assertSame( $id, ZANA_Background::open_turn( 1, 7, 'How did May go?' ), 'one that failed says so' );
		$this->assertSame( 0, ZANA_Background::open_turn( 1, 8, 'How did May go?' ), 'the same words in another chat are another question' );

		$set( array( 'status' => 'done', 'result_json' => '{"ok":true,"session_id":7,"answer":"Well."}' ) );
		$this->assertSame( 0, ZANA_Background::open_turn( 1, 7, 'How did May go?' ), 'an answer that is there needs no turn' );
	}

	/* ─────────────────────────── what shows ─────────────────────────── */

	public function test_only_what_is_ready_shows(): void {
		$p = array( 'ZANA_Live_Answer', 'preview' );
		$this->assertSame( "First line.\n- one", $p( "First line.\r\n- one\r\n" ) );
		foreach ( array(
			'[ZANA_CHARTS_RUN]{"measure":"jobs"}', '[ZANA_RECORDS]{"op":"lines"}', '[ZDZ_ACTION]{"verb":"x.y"}', '[ZDZ_EMAIL_DRAFT:Alex]', '[/ZDZ_EMAIL_DRAFT]', '[ZANA_DM_DRAFT:@alex]',
			'[ZDZ_CONFIRM:0123]', '[ZANA_RESEARCH:12]', '<!--ZANA_OPEN_PAGE:{"url":"https://example.com"}-->', '<div class="zana-charts-chips">', '<button data-zch="x">',
			'⟦c:12⟧', '⟦ZDZ-DATA-START⟧', 'ZDZ DATA START', 'zdz_data_end',
		) as $mark ) {
			$this->assertSame( "Here it is.\nThen", $p( "Here it is.\nThen {$mark} and all the rest\nof it\n" ), $mark );
			$this->assertSame( '', $p( $mark . "\nand the rest\n" ), $mark );
		}
		$this->assertSame( "Use 24\" × 2 and \$1,200.00 in all.\n1 < 2", $p( "Use \$24\" \\times 2\$ and \$1,200.00 in all.\n1 < 2\n" ) );
		$this->assertSame( 'The size:', $p( "The size:\n\\[ 24 \\times\n" ), 'math still being written waits' );
		$this->assertSame( 'The size:', $p( "The size:\n\$\$ 24 \\times\n" ) );
		$this->assertSame( 'See the guide, the page and the picture (a guide).', $p( "See [the guide](https://example.com/a), [the page](/b) and ![the picture](x.png) (a guide)[VAULT-12].\n" ), 'a link is words until it has been checked' );
		$this->assertSame( 'It is at  now.', $p( "It is at https://app.example.com/vault/porch-guide-12 now.\n" ) );
		$this->assertSame( '', $p( "bad \xC3\x28 bytes\n" ), 'text that cannot be read shows nothing' );
		$this->assertSame( ZANA_Live_Answer::SHOW_MAX, mb_strlen( $p( str_repeat( "word \n", ZANA_Live_Answer::SHOW_MAX ) ) ) );
		if ( class_exists( 'ZDZ_Sealed' ) ) {
			$this->assertStringNotContainsString( '4821', $p( "The gate code is 4821.\n" ), 'an access code is cut here too' );
		}
	}

	/* ─────────────────────────── the client ─────────────────────────── */

	private function client( array &$heard ): ZANA_LLM_Client {
		$c          = new ZANA_LLM_Client( 1 );
		$c->on_text = function ( $t ) use ( &$heard ) {
			$heard[] = $t;
			return null;
		};
		return $c;
	}

	public function test_finished_lines_are_handed_over_with_names_checked_and_codes_as_words(): void {
		$heard                = array();
		$this->router->script = array( array( 'pieces' => array( 'Top ', "jobs.\n", '- ⟦e:abc123⟧, ', "\$500.00\n", '- Blake Madeupname, ', "\$900.00\n", 'That is ', 'all.' ) ) );
		$r                    = $this->client( $heard )->chat( array( array( 'role' => 'system', 'content' => 'DATA: ⟦e:abc123⟧ $500.00, $900.00' ), array( 'role' => 'user', 'content' => 'Who were the top jobs?' ) ) );

		$this->assertTrue( $r['ok'], json_encode( $r ) );
		$this->assertSame( array( "Top jobs.\n", "Top jobs.\n", "Top jobs.\n- Riley Example, \$500.00\n" ), array_slice( $heard, 0, 3 ), 'a line shows once it is finished' );
		$this->assertStringNotContainsString( 'Madeupname', implode( '', $heard ), 'a made-up name beside money never shows, not even half-way' );
		$this->assertStringNotContainsString( '⟦', implode( '', $heard ) );
		$this->assertStringContainsString( ZANA_LLM_Client::NAME_GONE . ", \$900.00\n", end( $heard ) );
		$this->assertStringContainsString( 'That is all.', $r['text'] );
		$this->assertStringNotContainsString( 'Madeupname', $r['text'] );
		$this->assertCount( 1, $this->router->asked, 'one call, read twice' );
	}

	public function test_only_an_answer_call_is_read_along(): void {
		$ask   = array( array( 'role' => 'user', 'content' => 'Anything new?' ) );
		$heard = array();
		$one   = array( array( 'pieces' => array( "One.\n", 'Two.' ) ) );

		$this->router->script = $one;
		$this->client( $heard )->chat( $ask, array( 'web' => true ) );
		$this->assertSame( array( 'web', false ), array( $this->router->asked[0]['role'], $this->router->asked[0]['along'] ), 'a web search arrives whole' );

		$this->router->script = $one;
		$this->client( $heard )->chat( $ask, array( 'reason' => true ) );
		$this->assertSame( array( 'reason', true ), array( $this->router->asked[1]['role'], $this->router->asked[1]['along'] ) );
		$this->assertSame( array( "One.\n", "One.\n" ), $heard );

		$this->router->script = $one;
		( new ZANA_LLM_Client( 1 ) )->chat( $ask );
		$this->assertFalse( $this->router->asked[2]['along'], 'nobody reads along: the call is as it always was' );

		ZANA_LLM_Client::$stream_roles = null;
		$this->router->script          = $one;
		$r                             = $this->client( $heard )->chat( $ask );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( defined( 'ZDZ_Core_LLM::STREAM_ROLES' ), $this->router->asked[3]['along'], 'only with a router that can' );
	}

	public function test_it_looks_every_second_or_so_and_a_stop_is_said(): void {
		ZANA_LLM_Client::$look_every_s = 60;
		$heard                         = array();
		$this->router->script          = array( array( 'pieces' => array( "One.\n", "Two.\n", "Three.\n" ) ) );
		$this->client( $heard )->chat( array( array( 'role' => 'user', 'content' => 'Anything new?' ) ) );
		$this->assertSame( array( "One.\n" ), $heard );

		ZANA_LLM_Client::$look_every_s = 0;
		$c                             = new ZANA_LLM_Client( 1 );
		$c->on_text                    = function () { return false; };
		$this->router->script          = array( array( 'pieces' => array( "One.\n", 'Two.' ) ) );
		$r                             = $c->chat( array( array( 'role' => 'user', 'content' => 'Anything new?' ) ) );
		$this->assertSame( array( false, 'cancelled', 'This answer was stopped before it was finished.' ), array( $r['ok'], $r['kind'], $r['error'] ) );
	}

	/* ─────────────────────────── a whole turn ─────────────────────────── */

	public function test_the_page_is_handed_the_lines_so_far_and_then_the_checked_answer(): void {
		$id     = $this->queued();
		$pieces = array( "Say it plainly.\n", 'Then give ', "the date.\n", '[ZANA_RECORDS]{"op":"jobs"}[/ZANA_RECORDS]', "\nLast line.", '' );
		$w      = $this->watch( $id, array( array( 'pieces' => $pieces ) ) );

		$this->assertSame( array( 'Say it plainly.', "Say it plainly.\nThen give the date." ), $w['seen'] );
		$this->assertSame( 'done', $w['status']['status'] );
		$this->assertArrayNotHasKey( 'partial', $w['status'], 'the finished answer stands alone' );
		$this->assertStringContainsString( 'Last line.', $w['status']['result']['answer'] );
		$this->assertStringNotContainsString( 'ZANA_RECORDS', $w['status']['result']['answer'] );
		$this->assertNull( $this->row( $id )['partial_text'], 'and the row lets go of them' );

		// the same turn with nobody reading along gives the same answer
		$GLOBALS['zdz_test_options'][ ZANA_Live_Answer::OPTION ] = '0';
		$id2 = $this->queued();
		$w2  = $this->watch( $id2, array( array( 'pieces' => $pieces ) ) );
		$this->assertSame( array(), $w2['seen'], 'switched off: it arrives whole' );
		$this->assertFalse( $this->router->asked[1]['along'] );
		$this->assertSame( $w['status']['result']['answer'], $w2['status']['result']['answer'] );
	}

	public function test_only_the_asker_is_handed_it(): void {
		$id = $this->queued();
		$w  = $this->watch( $id, array( array( 'pieces' => array( "One.\n", "Two.\n" ) ) ), 2 );
		$this->assertSame( array(), $w['seen'] );
		$this->assertSame( 'not_found', $w['status']['status'] );
		$this->assertSame( '', ZANA_Live_Answer::partial( array( 'status' => 'done', 'partial_text' => 'x' ), 1 ), 'only while the turn runs' );
		$this->assertSame( '', ZANA_Live_Answer::partial( array( 'status' => 'running' ), 1 ) );
	}

	public function test_a_request_for_charts_never_shows_and_the_answer_from_them_does(): void {
		ZANA_Charts_Tool::$vocab_for = array( 'measures' => array( 'jobs' ), 'products' => array(), 'splits' => array() );
		ZANA_Charts_Tool::$invoke    = function ( $spec ) {
			return array( 'success' => true, 'title' => 'Jobs', 'measure' => 'jobs', 'columns' => array( 'period', 'value' ), 'rows' => array( array( '2026', 12 ) ) );
		};
		$id = $this->queued( 1, 'How did the paint work go this year?' );
		$w  = $this->watch( $id, array(
			array( 'pieces' => array( '[ZANA_CHARTS_RUN]{"measure":"jobs","periods":["2026"]}', "[/ZANA_CHARTS_RUN]\n" ) ),
			array( 'pieces' => array( "Twelve jobs so far.\n", 'More to come.' ) ),
		) );
		$this->assertSame( array( 'Twelve jobs so far.' ), $w['seen'] );
		$this->assertStringContainsString( 'More to come.', $w['status']['result']['answer'] );
	}

	public function test_what_the_gate_would_refuse_never_shows(): void {
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) {
			return array( 'verified_figures' => array( '500' ) ) + (array) $d;
		};
		$id = $this->queued();
		$w  = $this->watch( $id, array( array( 'pieces' => array( "The total is \$500.00.\n", "I've sent the invoice.\n", "Anything else?\n", 'Bye.' ) ) ) );
		$this->assertSame( array( 'The total is $500.00.' ), $w['seen'], 'it keeps what it had' );
		$this->assertStringNotContainsString( 'sent the invoice', $w['status']['result']['answer'] );
	}

	public function test_an_account_in_privacy_view_gets_its_answer_whole(): void {
		$this->assertTrue( ZANA_Live_Answer::on( 1 ) );
		$id = $this->queued();
		ZANA_Live_Answer::begin( $id, 1 );
		$this->assertNotNull( ZANA_Live_Answer::reader( 1 ) );
		$this->assertNull( ZANA_Live_Answer::reader( 1, array( 'privacy_view' => true ) ) );
		$this->assertNull( ZANA_Live_Answer::reader( 2 ), 'only the turn\'s own person' );
		ZANA_Live_Answer::begin( 0, 0 );
		$this->assertNull( ZANA_Live_Answer::reader( 1 ), 'a turn with no row has nowhere to show it' );
		$GLOBALS['zdz_test_filters'][ ZANA_Live_Answer::OPTION ] = function ( $on, $uid ) { return 1 !== $uid; };
		$this->assertFalse( ZANA_Live_Answer::on( 1 ) );
		$this->assertTrue( ZANA_Live_Answer::on( 2 ) );
		$this->assertFalse( ZANA_Live_Answer::on( 0 ) );
		unset( $GLOBALS['zdz_test_filters'][ ZANA_Live_Answer::OPTION ] );

		// a whole turn of theirs: nothing is kept or handed over while it is written, and nothing kept before is
		$GLOBALS['zdz_test_user_meta'][2]['zdz_privacy_view'] = '1';
		$GLOBALS['zdz_test_current_user']                     = 2;
		$this->assertFalse( ZANA_Live_Answer::on( 2 ) );
		$id = $this->queued( 2 );
		$w  = $this->watch( $id, array( array( 'pieces' => array( "One.\n", "Two.\n", 'Three.' ) ) ), 2 );
		$this->assertSame( array(), $w['seen'] );
		$this->assertFalse( $this->router->asked[0]['along'] );
		$this->assertSame( 'done', $w['status']['status'] );
		$this->assertSame( '', ZANA_Live_Answer::partial( array( 'status' => 'running', 'partial_text' => 'x' ), 2 ) );
	}

	/* ─────────────────────────── stopped by its person ─────────────────────────── */

	/** What the chat holds: [ role, words ], in order. */
	private function said(): array {
		return array_map( static fn( $r ) => array( $r['role'], $r['body'] ), array_values( $GLOBALS['wpdb']->tables['wp_zana_messages'] ?? array() ) );
	}

	public function test_a_stopped_turn_runs_nothing_and_keeps_what_was_seen(): void {
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = function ( $caps ) {
			$caps['widget.paint'] = array( 'tier' => 'viewer', 'app' => '', 'needs_app' => false, 'side_effect' => true, 'outside' => false, 'summary' => 'Paint a widget.', 'callback' => 'strlen' );
			return $caps;
		};
		ZDZ_Capabilities::flush();
		$script = array( array( 'pieces' => array( "One.\n", "Two.\n", "Three.\n", '[ZDZ_ACTION]{"verb":"widget.paint","args":{}}[/ZDZ_ACTION]' ) ) );

		// not stopped: the action is held for a press
		$w = $this->watch( $this->queued(), $script );
		$this->assertStringContainsString( 'ZDZ_CONFIRM', $w['status']['result']['answer'] );
		$GLOBALS['zdz_test_transients'] = array();
		$GLOBALS['wpdb']->tables['wp_zana_messages'] = array();

		$id                    = $this->queued();
		$this->router->script  = $script;
		$stop                  = null;
		$written               = '';
		$this->router->between = function ( $all ) use ( $id, &$stop, &$written ) {
			$written = $all;
			if ( "One.\nTwo.\n" === $all ) {
				$this->assertNull( ZANA_Background::stop( 2, $id ), 'another person cannot stop it, nor learn of it' );
				$stop = ZANA_Background::stop( 1, $id );
			}
		};
		ZANA_Background::run_job( $id );
		$left = "One.\nTwo.\n\n_Stopped here. What is above was not finished or checked._";
		$this->assertSame( array( true, $left ), array( $stop['stopped'], $stop['answer'] ) );
		$this->assertGreaterThan( 0, $stop['session_id'], 'the first question of a chat knows its chat' );
		$this->assertSame( "One.\nTwo.\n", $written, 'no more of it is asked for or paid for' );
		$this->assertSame( array( array( 'user', self::ASK ), array( 'assistant', $left ) ), $this->said() );
		$this->assertSame( array(), array_filter( array_keys( $GLOBALS['zdz_test_transients'] ), static fn( $k ) => false !== strpos( $k, 'act' ) ), 'nothing is held' );
		$this->assertSame( 'stopped', $this->row( $id )['status'] );
		$rows = $GLOBALS['wpdb']->rows( 'zana_turn_timings' );
		$this->assertSame( 'stopped', end( $rows )['kind'] );
	}

	public function test_a_turn_stopped_after_its_last_line_still_runs_nothing(): void {
		$GLOBALS['zdz_test_options'][ ZANA_Live_Answer::OPTION ] = '0';   // nobody reads along: only the turn's own look finds it
		$id                    = $this->queued();
		$this->router->script  = array( array( 'pieces' => array( 'All of it.' ) ) );
		$this->router->between = null;
		$GLOBALS['zdz_test_filters']['zdz_analytics_data_context'] = function ( $d ) use ( $id ) {
			ZANA_Background::stop( 1, $id );
			return $d;
		};
		ZANA_Background::run_job( $id );
		$this->assertSame( array( array( 'user', self::ASK ), array( 'assistant', '_Stopped._' ) ), $this->said() );
		$this->assertSame( '_Stopped._', ZANA_Background::status( 1, $id )['result']['answer'] );
	}

	public function test_a_turn_stopped_before_it_began_keeps_its_question_and_is_never_run(): void {
		$id = $this->queued();
		$r  = ZANA_Background::stop( 1, $id );
		$this->assertSame( array( true, '_Stopped._' ), array( $r['stopped'], $r['answer'] ) );
		$this->router->script = array( array( 'pieces' => array( 'Too late.' ) ) );
		ZANA_Background::run_job( $id );
		$this->assertCount( 0, $this->router->asked );
		$this->assertSame( array( array( 'user', self::ASK ), array( 'assistant', '_Stopped._' ) ), $this->said() );
		$again = ZANA_Background::stop( 1, $id );
		$this->assertFalse( $again['stopped'], 'a second press does nothing' );
		$this->assertCount( 2, $this->said() );
	}

	public function test_an_answer_that_is_there_already_stays(): void {
		$id = $this->queued();
		$this->watch( $id, array( array( 'pieces' => array( 'All of it.' ) ) ) );
		$this->assertFalse( ZANA_Background::stop( 1, $id )['stopped'] );
		$this->assertSame( 'All of it.', ZANA_Background::status( 1, $id )['result']['answer'] );
	}

	public function test_a_row_that_cannot_take_it_loses_nothing_and_a_removed_turn_stops(): void {
		$GLOBALS['wpdb']->no_column = true;
		$id                         = $this->queued();
		$w                          = $this->watch( $id, array( array( 'pieces' => array( "One.\n", "Two.\n", 'Three.' ) ) ) );
		$this->assertSame( array(), $w['seen'] );
		$this->assertSame( array( 'done', "One.\nTwo.\nThree." ), array( $w['status']['status'], $w['status']['result']['answer'] ) );

		$GLOBALS['wpdb']->no_column = false;
		$id                         = $this->queued();
		$this->router->script       = array( array( 'pieces' => array( "One.\n", "Two.\n", "Three.\n", "Four.\n" ) ) );
		$written                    = '';
		$this->router->between      = function ( $all ) use ( $id, &$written ) {
			$written = $all;
			if ( "One.\nTwo.\n" === $all ) {
				unset( $GLOBALS['wpdb']->tables['wp_zana_turn_jobs'][ $id ] );
			}
		};
		ZANA_Background::run_job( $id );
		$this->assertSame( "One.\nTwo.\n", $written, 'the reading stops with the next line' );
		$rows = $GLOBALS['wpdb']->rows( 'zana_turn_timings' );
		$this->assertSame( 'stopped', end( $rows )['kind'] );
	}
}
