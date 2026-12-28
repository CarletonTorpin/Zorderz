<?php
/**
 * One question to the site's model gateway, as Prep asks it: capped at the time that is left, one model and no other, and
 * a failure named by one code word, never by the service's own sentence.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-reader-doubles.php';

if ( ! class_exists( 'ZPrepAi_Real_Gateway' ) ) {
	/** The real gateway client, with a test's answers in place of the network. */
	class ZPrepAi_Real_Gateway extends ZPREP_Gateway {
		public $answers = array();
		public $sent    = array();
		protected function send( array $body, int $timeout ): array {
			$this->sent[] = array( $body, $timeout );
			return array_shift( $this->answers ) ?? array( 500, '', null );
		}
	}
}

final class PrepGatewayTest extends ZPrepAi_Case {

	const M = array( array( 'role' => 'system', 'content' => 'one' ), array( 'role' => 'user', 'content' => 'two' ) );

	private function client( array $answers ): ZPrepAi_Real_Gateway {
		$c          = new ZPrepAi_Real_Gateway( 'example-key', 'example-gateway-1' );
		$c->answers = $answers;
		return $c;
	}

	private static function ok( string $text ): array {
		return array( 200, (string) json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $text ) ) ) ) ), null );
	}

	public function test_one_question_inside_its_time(): void {
		$c = $this->client( array( self::ok( 'hello' ) ) );
		$r = $c->ask( self::M, array( 'thinking_level' => 'low' ), 'example-fast-1', 7 );
		$this->assertSame( array( 'hello', 'ok', 'example-fast-1', 200 ), array( $r['text'], $r['kind'], $r['model'], $r['status'] ) );
		$this->assertCount( 1, $c->sent );
		$this->assertSame( array( 'example-fast-1', false, 7 ), array( $c->sent[0][0]['model'], $c->sent[0][0]['stream'], $c->sent[0][1] ), 'the wait is seven seconds, not the client\'s fifteen' );
		$this->assertArrayNotHasKey( 'thinking_level', $c->sent[0][0], 'a family nobody described is sent no knob' );
		$GLOBALS['zdz_test_filters']['zdz_reasoning_families'] = static function () { return array( array( 'match' => 'fast', 'knob' => 'thinking_level' ), array( 'match' => 'gateway', 'knob' => 'output_effort' ) ); };
		$c = $this->client( array( self::ok( 'a' ), self::ok( 'b' ) ) );
		$c->ask( self::M, array( 'output_effort' => 'max', 'thinking_budget' => 8192 ), 'example-gateway-1', 34 );
		$c->ask( self::M, array( 'thinking_level' => 'low' ), 'example-fast-1', 16 );
		$this->assertSame( array( 'max', false ), array( $c->sent[0][0]['output_effort'], isset( $c->sent[0][0]['thinking_budget'] ) ), 'each family is sent only its own' );
		$this->assertSame( 'low', $c->sent[1][0]['thinking_level'] );
	}

	/** It asks the model it was told and no other: which reads next is not its to decide. */
	public function test_a_failure_is_one_code_word_and_no_second_try(): void {
		$GLOBALS['zdz_test_filters']['zdz_model_fallback'] = static function () { return array( 'example-gateway-1' => 'example-other' ); };
		$bad = array();
		foreach ( array(
			array( array( 401, '{"error":{"message":"Incorrect API key for Alex Example"}}', null ), 'key' ),
			array( array( 403, '{"error":{"message":"quota exceeded"}}', null ), 'key' ),
			array( array( 429, '{"error":{"message":"Rate limit reached: requests per minute quota"}}', null ), 'busy' ),
			array( array( 500, 'insufficient', null ), 'busy' ),
			array( array( 503, '', null ), 'busy' ),
			array( array( 402, '', null ), 'points' ),
			array( array( 400, '{"error":{"message":"Insufficient points to send this message"}}', null ), 'points' ),
			array( array( 404, '{"error":{"message":"Unknown bot. See your account credit page"}}', null ), 'http' ),
			array( array( 400, '{"error":{"message":"Invalid credentials supplied"}}', null ), 'http' ),
			array( array( 413, 'too large', null ), 'http' ),
			array( array( 200, '{"choices":[]}', null ), 'bad' ),
			array( self::ok( '   ' ), 'bad' ),
			array( array( 0, '', new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds' ) ), 'slow' ),
			array( array( 0, '', new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ) ), 'net' ),
		) as $case ) {
			$c = $this->client( array( $case[0], self::ok( 'never' ) ) );
			$r = $c->ask( self::M, array(), 'example-gateway-1', 30 );
			if ( null !== $r['text'] || $case[1] !== $r['kind'] || 1 !== count( $c->sent ) || false !== strpos( (string) json_encode( $r ), 'Alex' ) ) {
				$bad[] = array( $case, $r, count( $c->sent ) );
			}
		}
		$this->assertSame( array(), $bad );
		$none = new ZPrepAi_Real_Gateway( ' ', 'example-gateway-1' );
		$this->assertSame( 'none', $none->ask( self::M, array(), 'example-gateway-1', 30 )['kind'], 'no key' );
		$this->assertSame( array(), $none->sent );
	}

	/** The second reader's question is a row in the Ai ledger, and a used-up budget stops it before it leaves. */
	public function test_the_question_counts_in_the_ai_budget(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_llm_ledger_db'    => ZDZ_LLM_Ledger::DB_VERSION,
			'zdz_llm_model_prices' => array( 'example-gateway-1' => array( 2, 0, 0, 0, 10 ) ),
			'zdz_llm_budgets'      => array( 'app' => 5, 'all' => 5 ),
		) + $GLOBALS['zdz_test_options'];
		ZDZ_LLM_Ledger::forget();
		$used = array( 200, (string) json_encode( array( 'choices' => array( array( 'message' => array( 'content' => 'read' ) ) ), 'usage' => array( 'prompt_tokens' => 1000, 'completion_tokens' => 100 ) ) ), null );
		$c    = $this->client( array( $used, $used ) );
		$this->assertSame( 'ok', $c->ask( self::M, array( '_role' => 'extract', '_coded' => 2 ), 'example-gateway-1', 30 )['kind'] );
		$rows = $GLOBALS['wpdb']->rows( 'zdz_llm_ledger' );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'prep', 'extract', 'poe', 2, 3 ), array( $rows[0]['caller'], $rows[0]['role'], $rows[0]['provider'], (int) $rows[0]['coded_count'], (int) $rows[0]['usd_milli'] ) );
		$this->assertArrayNotHasKey( '_coded', $c->sent[0][0], 'how it is counted is not sent' );

		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 0, 'all' => 0 );
		$this->assertSame( 'budget', $c->ask( self::M, array(), 'example-gateway-1', 30 )['kind'] );
		$this->assertCount( 1, $c->sent );
	}
}
