<?php
/**
 * The Ai router's rule 18: a chat or reason answer read as it is written.
 *
 *   - the pieces only grow, never hold thinking, a half-written word, a half-written code or a short handle, and carry
 *     customer details as codes, exactly as the finished answer does;
 *   - the workspace is checked before the first piece is passed on;
 *   - the finished answer, its usage, its price and its ledger row are those of the same answer read whole;
 *   - a failure part-way is billed, asked again once with its try number passed on, and said as one; a caller that says
 *     stop ends the read at once, billed and never asked again; one that throws loses nothing;
 *   - anything but a plain chat or reason question is answered whole, and so is every question where the site cannot
 *     read this way (no cURL, or something on the site that answers or refuses outside requests itself).
 *
 * The network is scripted: server-sent events played back in small pieces, cut at awkward places.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/llm-test-doubles.php';

if ( ! class_exists( 'Zdz_Test_Stream_Adapter' ) ) {
	/** The native adapter with a scripted network. */
	class Zdz_Test_Stream_Adapter extends ZDZ_LLM_Anthropic {
		public $emit_every = 0.0;   // every piece, so a test sees each step
		public $sse        = array();
		public $calls      = array();
		public $whole      = array();
		public $advance    = null;
		public $site_can   = true;   // true: this site can read an answer as it is written; null: ask the real rule

		protected function can_stream( array $args ) {
			return null === $this->site_can ? parent::can_stream( $args ) : $this->site_can;
		}

		public function send( array $neutral, $deadline ) {
			$this->whole[] = $neutral;
			return array( 'text' => 'read whole', 'json' => null, 'citations' => array(), 'usage' => ZDZ_LLM_Wire::zero_usage(), 'model' => $neutral['model'], 'http' => 200, 'stop' => 'end_turn', 'usd' => null );
		}

		protected function stream_post( $url, array $args, callable $on_header, callable $on_data ) {
			$body          = json_decode( (string) $args['body'], true );
			$this->calls[] = array( 'url' => $url, 'headers' => $args['headers'], 'body' => $body, 'timeout' => $args['timeout'] );
			$a             = $this->sse ? array_shift( $this->sse ) : LlmStreamTest::http( 500, 'api_error' );
			$a             = is_callable( $a ) ? $a( $body ) : $a;
			if ( $this->advance ) {
				call_user_func( $this->advance, (float) ( $a['secs'] ?? 2 ) );
			}
			if ( isset( $a['errno'] ) ) {
				return array( 'errno' => $a['errno'] );
			}
			$on_header( "HTTP/1.1 100 Continue\r\n" );
			$on_header( 'HTTP/2 ' . $a['status'] . "\r\n" );
			if ( '' !== (string) ( $a['ws'] ?? '' ) ) {
				$on_header( 'Anthropic-Workspace-Id: ' . $a['ws'] . "\r\n" );
			}
			$on_header( "content-type: text/event-stream\r\n" );
			$on_header( "\r\n" );
			$bytes = isset( $a['raw'] ) ? $a['raw'] : LlmStreamTest::bytes( $a );
			for ( $i = 0, $n = max( 1, (int) ( $a['piece'] ?? 7 ) ); $i < strlen( $bytes ); $i += $n ) {
				if ( false === $on_data( substr( $bytes, $i, $n ) ) ) {
					return array( 'errno' => 23 );   // cURL's "write error": the reader stopped the transfer
				}
			}
			return array( 'errno' => 0 );
		}
	}
}

final class LlmStreamTest extends TestCase {

	const MODEL = 'example-large-1';
	const WS    = 'wrkspc_example';

	/** @var Zdz_Test_Router */
	private $r;
	/** @var Zdz_Test_Stream_Adapter */
	private $net;
	private $seen = array();

	protected function setUp(): void {
		$GLOBALS['wpdb']             = new Zdz_Test_Wpdb();
		$GLOBALS['zdz_test_options'] = array(
			'zdz_model_slot_llm_primary' => self::MODEL,
			'zdz_llm_model_prices'       => array( self::MODEL => array( 3, 3.75, 6, 0.3, 15 ) ),
			'zdz_llm_budgets'            => array( 'app' => 10, 'all' => 12 ),
			'zdz_llm_ledger_db'          => ZDZ_LLM_Ledger::DB_VERSION,
		);
		$r                   = new Zdz_Test_Router();
		$r->test_coder       = new Zdz_Test_Coder();
		$this->r             = $r;
		$this->net           = new Zdz_Test_Stream_Adapter( function () { return 'example-key'; }, array( $r, 'now' ), function () { return self::WS; } );
		$this->net->advance  = function ( $s ) use ( $r ) { $r->clock += $s; };
		$r->fake             = $this->net;
		ZDZ_LLM_Ledger::$now = function () use ( $r ) { return (int) $r->clock; };
		ZDZ_LLM_Ledger::forget();
		$this->seen = array();
	}

	protected function tearDown(): void {
		ZDZ_LLM_Ledger::$now = null;
		ZDZ_LLM_Ledger::forget();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	/* ── the scripted answers ───────────────────────────────────────────── */

	/** A whole streamed answer: thinking first (never text), then the text in the pieces given, then the end. */
	private static function ok_answer( array $pieces, array $o = array() ): array {
		$ev   = array( array( 'type' => 'message_start', 'message' => array( 'type' => 'message', 'model' => self::MODEL, 'usage' => array( 'input_tokens' => 1000, 'output_tokens' => 1 ) ) ) );
		$ev[] = array( 'type' => 'content_block_start', 'index' => 0, 'content_block' => array( 'type' => 'thinking', 'thinking' => '' ) );
		$ev[] = array( 'type' => 'content_block_delta', 'index' => 0, 'delta' => array( 'type' => 'thinking_delta', 'thinking' => 'PRIVATE-THINKING' ) );
		$ev[] = array( 'type' => 'content_block_delta', 'index' => 0, 'delta' => array( 'type' => 'signature_delta', 'signature' => 'sig' ) );
		$ev[] = array( 'type' => 'content_block_stop', 'index' => 0 );
		$ev[] = array( 'type' => 'ping' );
		$ev[] = array( 'type' => 'content_block_start', 'index' => 1, 'content_block' => array( 'type' => 'text', 'text' => '' ) );
		foreach ( $pieces as $p ) {
			$ev[] = array( 'type' => 'content_block_delta', 'index' => 1, 'delta' => array( 'type' => 'text_delta', 'text' => $p ) );
		}
		$ev[] = array( 'type' => 'content_block_stop', 'index' => 1 );
		$ev[] = array( 'type' => 'message_delta', 'delta' => array( 'stop_reason' => $o['stop'] ?? 'end_turn' ), 'usage' => array( 'output_tokens' => 200, 'input_tokens' => null ) );
		$ev[] = array( 'type' => 'message_stop' );
		return array( 'status' => 200, 'ws' => array_key_exists( 'ws', $o ) ? $o['ws'] : self::WS, 'events' => $ev, 'piece' => $o['piece'] ?? 7, 'cut' => $o['cut'] ?? null, 'crlf' => ! empty( $o['crlf'] ) );
	}

	/** An error event part-way through: the call ran. */
	private static function broken_answer( array $pieces ): array {
		$a             = self::ok_answer( $pieces );
		$a['events']   = array_slice( $a['events'], 0, 7 + count( $pieces ) );
		$a['events'][] = array( 'type' => 'error', 'error' => array( 'type' => 'overloaded_error', 'message' => 'x' ) );
		return $a;
	}

	public static function http( $status, $type = 'overloaded_error' ): array {
		return array( 'status' => $status, 'raw' => json_encode( array( 'type' => 'error', 'error' => array( 'type' => $type, 'message' => 'x' ) ) ), 'secs' => 1 );
	}

	public static function bytes( array $a ): string {
		$nl  = empty( $a['crlf'] ) ? "\n" : "\r\n";
		$out = '';
		foreach ( (array) ( $a['events'] ?? array() ) as $i => $e ) {
			if ( null !== ( $a['cut'] ?? null ) && $i >= $a['cut'] ) {
				break;
			}
			$out .= 'event: ' . $e['type'] . $nl . 'data: ' . json_encode( $e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . $nl . $nl;
		}
		return $out;
	}

	/** What the caller does with each piece: keep it, and say stop after $stop_after of them. */
	private function catcher( int $stop_after = 0 ): callable {
		$this->seen = array();
		return function ( $text, $try ) use ( $stop_after ) {
			$this->seen[] = array( $text, $try );
			return ( $stop_after > 0 && count( $this->seen ) >= $stop_after ) ? false : null;
		};
	}

	private function texts(): array {
		return array_column( $this->seen, 0 );
	}

	private function ask( $role, $q, $on_text = null, array $req = array() ) {
		$ctx = array( 'caller' => 'sales-analytics', 'user_id' => 2, 'deadline' => $this->r->clock + 80 );
		if ( null !== $on_text ) {
			$ctx['on_text'] = $on_text;
		}
		return $this->r->handle( $role, $req + array( 'system' => 'Answer briefly.', 'messages' => array( array( 'role' => 'user', 'content' => $q ) ) ), $ctx );
	}

	private function last_row(): array {
		$rows = $GLOBALS['wpdb']->rows( 'zdz_llm_ledger' );
		return $rows ? (array) end( $rows ) : array();
	}

	/* ── the answer, piece by piece ─────────────────────────────────────── */

	public function test_an_answer_grows_and_ends_as_the_same_answer(): void {
		$this->net->sse = array( self::ok_answer( array( 'The ', 'Example ', 'jobs grew ', '12% this ', 'fall – mostly ', 'repairs. ', 'Done.' ) ) );
		$a = $this->ask( 'chat', 'How did fall go?', $this->catcher() );
		$this->assertIsArray( $a );
		$this->assertSame( 'The Example jobs grew 12% this fall – mostly repairs. Done.', $a['text'] );
		$this->assertGreaterThanOrEqual( 4, count( $this->seen ), 'the caller saw it grow' );
		$prev = '';
		foreach ( $this->texts() as $t ) {
			$this->assertTrue( '' === $prev || 0 === strpos( $t, $prev ), 'a piece only ever adds' );
			$this->assertMatchesRegularExpression( '/\s$/u', $t, 'a word still being written is held back' );
			$this->assertStringNotContainsString( 'PRIVATE-THINKING', $t );
			$prev = $t;
		}
		$this->assertStringStartsWith( $prev, $a['text'], 'the last piece is the start of the answer' );
		$this->assertStringNotContainsString( 'PRIVATE-THINKING', $a['text'] );

		$this->assertCount( 1, $this->net->calls );
		$call = $this->net->calls[0];
		$this->assertTrue( $call['body']['stream'] );
		$this->assertSame( 'adaptive', $call['body']['thinking']['type'] );
		$this->assertSame( 'example-key', $call['headers']['x-api-key'] );
		$this->assertArrayNotHasKey( 'anthropic-beta', array_change_key_case( $call['headers'] ) );
		$this->assertSame( 1000, $a['usage']['in'], 'a count the end leaves empty keeps the one from the start' );
		$this->assertSame( 200, $a['usage']['out'] );
		$this->assertSame( 'end_turn', $a['stop'] );
	}

	public function test_it_costs_and_books_the_same_as_the_answer_read_whole(): void {
		$this->net->sse = array( self::ok_answer( array( 'Same ', 'answer.' ) ) );
		$a    = $this->ask( 'chat', 'How did fall go?', $this->catcher() );
		$arow = $this->last_row();
		$this->r->fake = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( 'Same answer.', array( 'in' => 1000, 'out' => 200 ) ) ) );
		$w    = $this->ask( 'chat', 'How did fall go?' );
		$wrow = $this->last_row();
		$this->assertSame( $w['text'], $a['text'] );
		$this->assertSame( $w['usage'], $a['usage'] );
		$this->assertSame( $w['usd'], $a['usd'] );
		$this->assertGreaterThan( 0, $a['usd'] );
		$this->assertSame( 'ok', $arow['outcome'] );
		$this->assertSame( (int) $wrow['usd_milli'], (int) $arow['usd_milli'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows( 'zdz_llm_holds' ), 'no hold left booked' );
	}

	public function test_nothing_is_passed_on_from_another_workspace(): void {
		foreach ( array( 'wrkspc_someone_else', '' ) as $ws ) {
			$this->net->sse = array( self::ok_answer( array( 'Not ', 'ours.' ), array( 'ws' => $ws ) ) );
			$x = $this->ask( 'chat', 'How did fall go?', $this->catcher() );
			$this->assertInstanceOf( 'WP_Error', $x );
			$this->assertSame( 'zdz_llm_wrong_workspace', $x->get_error_code() );
			$this->assertSame( array(), $this->seen, 'not one piece reached the caller' );
			$this->assertGreaterThan( 0, (int) $this->last_row()['usd_milli'], 'it ran, so it is counted' );
		}
		$empty          = self::ok_answer( array() );
		$empty['raw']   = '';
		$empty['ws']    = 'wrkspc_someone_else';
		$this->net->sse = array( $empty );
		$this->assertSame( 'zdz_llm_wrong_workspace', $this->ask( 'chat', 'q', $this->catcher() )->get_error_code(), 'an empty answer is checked too' );
	}

	/* ── privacy ────────────────────────────────────────────────────────── */

	public function test_a_detail_written_plainly_is_coded_in_every_piece(): void {
		$this->net->sse = array( self::ok_answer( array( 'Call ', 'Riley ', 'Exam', 'ple ', 'at ', '555-', '0142 ', 'today.' ), array( 'piece' => 3 ) ) );
		$x   = $this->ask( 'chat', 'Who do I call? Riley Example 555-0142', $this->catcher() );
		$all = implode( "\n", $this->texts() ) . "\n" . $x['text'];
		$this->assertStringNotContainsString( 'Riley Example', $all );
		$this->assertStringNotContainsString( '555-0142', $all );
		$this->assertStringContainsString( '⟦e:', $x['text'] );
	}

	public function test_a_code_is_never_shown_half_written_nor_as_its_short_handle(): void {
		$sent           = '';
		$this->net->sse = array( function ( $body ) use ( &$sent ) {
			preg_match_all( '/⟦e:[0-9a-z]{4}[0-9a-z_]⟧/u', json_encode( $body['messages'], JSON_UNESCAPED_UNICODE ), $m );
			$sent = $m[0][0] ?? '';
			$half = (int) floor( strlen( $sent ) / 2 );
			return self::ok_answer( array( 'Call ', substr( $sent, 0, $half ), substr( $sent, $half ), ' today, ', 'then ⟦c:', '9999⟧ ', 'again.' ), array( 'piece' => 2 ) );
		} );
		$x = $this->ask( 'chat', 'Row: call 555-0142 for Riley Example', $this->catcher() );
		$this->assertNotSame( '', $sent, 'the question went out with a short handle in it' );
		$this->assertGreaterThan( 2, count( $this->seen ) );
		foreach ( $this->texts() as $t ) {
			$this->assertSame( substr_count( $t, '⟦' ), substr_count( $t, '⟧' ), $t );
			$this->assertDoesNotMatchRegularExpression( '/⟦e:[0-9a-z]{4}[0-9a-z_]⟧/u', $t, 'turned back into its full code first' );
			$this->assertStringNotContainsString( '9999', $t, 'a code the call was never given is dropped' );
		}
		$this->assertStringContainsString( '555-0142', $this->r->test_coder->decode( $x['text'], true ), 'the finished answer still opens for the person who asked' );
	}

	public function test_what_may_be_shown_of_text_still_being_written(): void {
		foreach ( array(
			array( 'Call ⟦c:81', 'Call ' ),
			array( 'Call ⟦c:812⟧ now', 'Call ⟦c:812⟧ ' ),
			array( 'Call ⟦c:812⟧ now ', 'Call ⟦c:812⟧ now ' ),
			array( "Two lines\nand a ha", "Two lines\nand a " ),
			array( 'single', '' ),
			array( '', '' ),
			array( 'a ⟦e:k7x', 'a ' ),
			array( "end with tab\t", "end with tab\t" ),
			array( '⟦c:1⟧ ⟦c:2', '⟦c:1⟧ ' ),
		) as $c ) {
			$this->assertSame( $c[1], ZDZ_Core_LLM::stream_safe( $c[0] ), json_encode( $c[0], JSON_UNESCAPED_UNICODE ) );
		}
	}

	/* ── failures ───────────────────────────────────────────────────────── */

	public function test_a_failure_part_way_is_billed_and_asked_again_once(): void {
		$this->net->sse = array( self::broken_answer( array( 'The ', 'first ', 'try ' ) ), self::ok_answer( array( 'The ', 'second ', 'try ', 'won.' ) ) );
		$x = $this->ask( 'chat', 'How did fall go?', $this->catcher() );
		$this->assertSame( 'The second try won.', $x['text'] );
		$this->assertSame( 2, $x['tries'] );
		$this->assertSame( array( 1, 2 ), array_values( array_unique( array_column( $this->seen, 1 ) ) ), 'the caller is told which try it is seeing' );
		$this->assertSame( 2000, $x['usage']['in'], 'the failed try is paid for too' );
		$this->assertCount( 1, $GLOBALS['wpdb']->rows( 'zdz_llm_ledger' ) );
	}

	public function test_failures_read_as_they_do_for_a_whole_read(): void {
		$this->net->sse = array( self::http( 529 ), self::ok_answer( array( 'ok ', 'now.' ) ) );
		$this->assertSame( 'ok now.', $this->ask( 'chat', 'q', $this->catcher() )['text'], 'busy before any text: asked again' );

		$this->net->sse = array( self::ok_answer( array( 'half ', 'an ', 'answer ' ), array( 'cut' => 9 ) ), self::ok_answer( array( 'whole.' ) ) );
		$this->assertSame( 'whole.', $this->ask( 'chat', 'q', $this->catcher() )['text'], 'cut off before the end: asked again' );

		$this->net->calls = array();
		$this->net->sse   = array( self::http( 401, 'authentication_error' ) );
		$x = $this->ask( 'chat', 'q', $this->catcher() );
		$this->assertSame( 'zdz_llm_auth', $x->get_error_code() );
		$this->assertCount( 1, $this->net->calls, 'a refused key is never asked again' );
		$this->assertSame( array(), $this->seen );
		$this->assertSame( 0, (int) $this->last_row()['usd_milli'] );

		$this->net->sse = array( array( 'errno' => 28, 'secs' => 80 ) );
		$x = $this->ask( 'chat', 'q', $this->catcher() );
		$this->assertSame( 'zdz_llm_unreachable', $x->get_error_code(), 'a time-out is said as one' );
		$this->assertGreaterThan( 0, (int) $this->last_row()['usd_milli'], 'it probably ran' );

		$this->net->sse = array( self::ok_answer( array( 'No ', 'thanks.' ), array( 'stop' => 'refusal' ) ) );
		$this->assertSame( 'zdz_llm_refused', $this->ask( 'chat', 'q', $this->catcher() )->get_error_code() );

		$this->net->sse = array( self::ok_answer( array( 'Line one ', "and two.\r\n", 'End.' ), array( 'crlf' => true, 'piece' => 5 ) ) );
		$this->assertSame( "Line one and two.\r\nEnd.", $this->ask( 'chat', 'q', $this->catcher() )['text'], 'events separated by CRLF read the same' );
	}

	public function test_the_caller_can_stop_the_read(): void {
		$this->net->sse = array( self::ok_answer( array( 'one ', 'two ', 'three ', 'four ', 'five.' ) ), self::ok_answer( array( 'never.' ) ) );
		$x = $this->ask( 'chat', 'q', $this->catcher( 2 ) );
		$this->assertSame( 'zdz_llm_cancelled', $x->get_error_code() );
		$this->assertCount( 2, $this->seen, 'at once' );
		$this->assertCount( 1, $this->net->calls, 'and never asked again' );
		$this->assertSame( 'error_cancelled', $this->last_row()['outcome'] );
		$this->assertGreaterThan( 0, (int) $this->last_row()['usd_milli'] );
		$this->assertSame( 'Stopped before it finished', ZDZ_LLM_Admin::outcome_words( 'error_cancelled' ) );
	}

	public function test_an_unfinished_read_counts_what_was_written(): void {
		$long           = str_repeat( 'word ', 600 );   // 3,000 bytes, about 1,000 tokens the cautious way
		$this->net->sse = array( self::ok_answer( array( $long, 'more ', 'end.' ), array( 'piece' => 4000 ) ) );
		$x = $this->ask( 'chat', 'q', $this->catcher( 1 ) );
		$this->assertSame( 'zdz_llm_cancelled', $x->get_error_code() );
		$this->assertGreaterThanOrEqual( 1000, (int) $this->last_row()['out_tokens'], 'not the one token the start reports' );
		$this->assertLessThan( 1100, (int) $this->last_row()['out_tokens'] );
	}

	public function test_a_caller_that_throws_does_not_lose_the_answer(): void {
		$this->net->sse = array( self::ok_answer( array( 'one ', 'two ', 'three.' ) ) );
		$x = $this->ask( 'chat', 'q', function () { throw new RuntimeException( 'a caller\'s own mistake' ); } );
		$this->assertSame( 'one two three.', $x['text'] );
	}

	public function test_one_read_is_bounded(): void {
		$this->net->sse = array( array( 'status' => 200, 'ws' => self::WS, 'raw' => str_repeat( 'x', ZDZ_LLM_Anthropic::MAX_STREAM_BYTES + 10 ), 'piece' => 4194304, 'secs' => 75 ) );
		$x = $this->ask( 'chat', 'q', $this->catcher() );
		$this->assertInstanceOf( 'WP_Error', $x );
		$this->assertSame( 'network', $x->get_error_data()['kind'], 'far more than any answer: stopped, and said as cut off' );
	}

	/* ── what is answered whole ─────────────────────────────────────────── */

	public function test_only_chat_and_reason_are_read_this_way(): void {
		$this->assertSame( array( 'chat', 'reason' ), ZDZ_Core_LLM::STREAM_ROLES );
		foreach ( array( 'classify', 'extract', 'write' ) as $role ) {
			$this->assertSame( 'read whole', $this->ask( $role, 'Sort: a delivery', $this->catcher() )['text'], $role );
		}
		$this->ask( 'chat', 'Sort: a delivery', $this->catcher(), array( 'json_schema' => array( 'type' => 'object' ) ) );
		$this->ask( 'web', 'What are the rules for signs here?', $this->catcher(), array( 'system' => '' ) );
		$this->ask( 'chat', 'q', 'not a callable' );
		$this->ask( 'chat', 'q' );
		$this->assertSame( array(), $this->net->calls, 'none of those was streamed' );
		$this->assertSame( array(), $this->seen );

		$this->net->sse = array( self::ok_answer( array( 'deep ', 'answer.' ) ) );
		$this->assertSame( 'deep answer.', $this->ask( 'reason', 'q', $this->catcher() )['text'] );
		$this->assertNotSame( array(), $this->seen );

		$this->r->fake = new ZDZ_LLM_Fake( array( ZDZ_LLM_Fake::answer( 'another provider' ) ) );
		$this->assertSame( 'another provider', $this->ask( 'chat', 'q', $this->catcher() )['text'] );
		$this->assertSame( array(), $this->seen, 'a provider that cannot is asked the plain way' );
	}

	public function test_where_the_site_cannot_read_this_way_the_answer_is_read_whole(): void {
		$this->net->site_can = null;   // the real rule
		$GLOBALS['zdz_test_filters']['pre_http_request'] = function ( $pre, $args, $url ) {
			$this->assertSame( 'POST', $args['method'] );
			$this->assertSame( ZDZ_LLM_Anthropic::URL, $url );
			return new WP_Error( 'blocked', 'A copy of the site sends nothing.' );
		};
		$x = $this->ask( 'chat', 'q', $this->catcher() );
		$this->assertSame( 'read whole', $x['text'], 'WordPress\'s own call is made, so whatever blocks outside requests still does' );
		$this->assertSame( array(), $this->net->calls );
		$this->assertSame( array(), $this->seen );

		unset( $GLOBALS['zdz_test_filters']['pre_http_request'] );
		if ( function_exists( 'curl_init' ) ) {
			$this->net->sse = array( self::ok_answer( array( 'as ', 'written.' ) ) );
			$this->assertSame( 'as written.', $this->ask( 'chat', 'q', $this->catcher() )['text'] );
		}
	}

	public function test_nothing_leaves_without_a_key_a_workspace_or_time(): void {
		$n    = array( 'model' => self::MODEL, 'messages' => array( array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => 'q' ) ) ) ) );
		$none = function () { return ''; };
		$k    = function () { return 'k'; };
		$seen = $this->catcher();
		$a    = new Zdz_Test_Stream_Adapter( $none, null, $k );
		$this->assertSame( 'zdz_llm_no_key', $a->send_stream( $n, microtime( true ) + 60, $seen )->get_error_code() );
		$b = new Zdz_Test_Stream_Adapter( $k, null, $none );
		$this->assertSame( 'zdz_llm_no_workspace', $b->send_stream( $n, microtime( true ) + 60, $seen )->get_error_code() );
		$c = new Zdz_Test_Stream_Adapter( $k, null, $k );
		$this->assertSame( 'zdz_llm_network', $c->send_stream( $n, microtime( true ) - 1, $seen )->get_error_code(), 'no time left' );
		$d = $c->send_stream( array( 'model' => 'not-a-slot' ) + $n, microtime( true ) + 60, $seen );
		$this->assertSame( 'zdz_llm_guard', $d->get_error_code(), 'the same guard as the whole read' );
		$this->assertSame( array(), array_merge( $a->calls, $b->calls, $c->calls, $a->whole, $b->whole, $c->whole ) );
	}

	/* ── who may call ───────────────────────────────────────────────────── */

	public function test_the_callers_are_a_fixed_list_and_none_may_answer_the_shared_device(): void {
		$this->assertSame( array( 'documents' => false, 'kiosk_safe' => false ), ZDZ_Core_LLM::CALLERS['route-planner'] );
		foreach ( ZDZ_Core_LLM::CALLERS as $id => $c ) {
			$this->assertFalse( $c['kiosk_safe'], $id );
		}
		$x = $this->r->handle( 'chat', array( 'messages' => array( array( 'role' => 'user', 'content' => 'q' ) ) ), array( 'caller' => 'someone-else', 'on_text' => $this->catcher() ) );
		$this->assertSame( 'zdz_llm_caller', $x->get_error_code() );
	}
}
