<?php
/**
 * An outside Ai service, one that keeps what it is asked or passes it on, is told only words that are known to be harmless,
 * whichever app asks and on whichever road:
 *
 *   - the router: a kind of call pointed at the gateway, or at a provider without a zero-retention contract, gets stand-ins for
 *     every other word, and the answer has the words back; the provider under zero retention is asked as before;
 *   - the gateway: a last look at every call, in the one place that sends; what a caller forgot is taken out;
 *   - an app on the road to either one the same;
 *   - where the names cannot be looked for, nothing is sent, on any of them.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
require_once __DIR__ . '/support/people-on-the-books.php';

final class LlmOutsideTest extends Zdz_Road_Case {

	/** Nobody here has heard of these; one is a customer's. */
	const ASKED   = 'Jordan Sample and the neighbor Osric Fenwillow want 2 lamps, 24 x 36, for Pellworth, at 47 Larkspur Lane. Call 555-555-0142. They paid $950.';
	const PRIVATE_WORDS = array( 'Jordan', 'Sample', 'Osric', 'Fenwillow', 'Pellworth', 'Larkspur', '0142' );

	protected function setUp(): void {
		parent::setUp();
		zdz_test_people( array( 'Alex Example', 'Jordan Sample' ) );
	}

	protected function tearDown(): void {
		parent::tearDown();
		zdz_test_people_forget();
	}

	/** Point a kind of call somewhere. */
	private function pointed( string $role, array $at ): void {
		$this->with_router();
		$GLOBALS['zdz_test_options'][ ZDZ_Core_LLM::ROLES_OPTION ]  = array( $role => $at );
		$GLOBALS['zdz_test_filters']['zdz_model_base_default'] = static function () { return self::GATEWAY; };
	}

	/** The router's provider, answering for any model. */
	private function played( callable $answer ): ZDZ_LLM_Fake {
		return $this->router->fake = new ZDZ_LLM_Fake( array( $answer ), array(), null, array( self::GATEWAY => array( 1, 1, 1, 1, 1 ), self::PRIMARY => array( 1, 1, 1, 1, 1 ) ) );
	}

	private function ask( string $role, array $request, ?callable $answer = null ) {
		$answer = $answer ?? static function ( $n ) { return ZDZ_LLM_Fake::answer( (string) $n['messages'][0]['content'][0]['text'] ); };
		$fake   = $this->played( $answer );
		$r      = $this->router->handle( $role, $request + array( 'messages' => array( array( 'role' => 'user', 'content' => self::ASKED ) ) ), array( 'caller' => 'leads', 'user_id' => 0 ) );
		return array( $r, $fake->requests ? self::words_of( $fake->requests[0] ) : '' );
	}

	private function assertNobody( string $sent ): void {
		$this->assertStringContainsString( '2 lamps, 24 x 36', $sent, 'what is asked about goes' );
		foreach ( self::PRIVATE_WORDS as $w ) {
			$this->assertStringNotContainsString( $w, $sent );
		}
	}

	/* ── who is outside ─────────────────────────────────────────── */

	public function test_who_keeps_or_passes_on_what_it_is_asked(): void {
		$this->with_router();
		$this->assertFalse( ZDZ_Core_LLM::passes_on( 'write' ), 'the provider under zero retention' );
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		$this->assertTrue( ZDZ_Core_LLM::passes_on( 'write' ) );
		$this->assertFalse( ZDZ_Core_LLM::passes_on( 'chat' ), 'one kind of call is not the other' );
		$terms = array( 'terms' => 'example terms', 'terms_checked_by' => 1, 'terms_checked_at' => 1700000000 );
		foreach ( array(
			array( true, array( 'base' => 'https://api.example.com/v1' ) ),
			array( true, array( 'base' => 'https://api.example.com/v1' ) + $terms ),
			array( true, array( 'base' => 'https://api.example.com/v1', 'zero_retention' => true ) ),
			array( false, array( 'base' => 'https://api.example.com/v1', 'zero_retention' => true ) + $terms ),
			array( true, array( 'base' => 'https://api.poe.com/v1', 'zero_retention' => true ) + $terms ),
			array( true, array( 'base' => 'https://8.8.8.8/v1' ) ),
			array( true, array( 'base' => '' ) ),
			array( false, array( 'base' => 'http://localhost:11434/v1' ) ),
			array( false, array( 'base' => 'http://192.168.1.20:8080/v1' ) ),
			array( false, array( 'base' => 'http://[::1]/v1' ) ),
			array( false, array( 'base' => 'https://models.office.lan/v1' ) ),
			array( true, array( 'base' => 'https://localhost.example.com/v1' ) ),
		) as list( $outside, $entry ) ) {
			$this->assertSame( $outside, ZDZ_Core_LLM::passes_on( array( 'provider' => 'openai', 'entry_id' => 'one', 'entry' => $entry ) ), (string) json_encode( $entry ) );
		}
	}

	/* ── the router ─────────────────────────────────────────────── */

	public function test_an_outside_provider_is_told_only_harmless_words_and_the_answer_names_them_again(): void {
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		list( $r, $sent ) = $this->ask( 'write', array( 'system' => 'Repeat the note.' ) );
		$this->assertNobody( $sent );
		$this->assertStringContainsString( ZDZ_LLM_Stand_Ins::NOTE, $sent, 'and what a stand-in is' );
		$said = is_array( $r ) ? $this->coder->decode( $r['text'], true ) : '';
		foreach ( array( 'Jordan Sample', 'Osric Fenwillow', 'Pellworth', '555-555-0142' ) as $w ) {
			$this->assertStringContainsString( $w, $said );
		}
		$this->assertGreaterThan( 3, (int) $this->rows()[0]['coded_count'], 'the ledger says how many were held' );
	}

	public function test_the_provider_under_zero_retention_is_asked_as_before(): void {
		$this->with_router();
		list( , $sent ) = $this->ask( 'write', array( 'system' => 'Repeat the note.' ) );
		$this->assertStringContainsString( 'Pellworth', $sent, 'no list knows them, and it keeps nothing' );
		$this->assertStringNotContainsString( 'Jordan', $sent, 'a customer is a code, there too' );
		$this->assertStringNotContainsString( '[NAME-', $sent );
	}

	public function test_a_note_about_stand_ins_only_where_there_are_some(): void {
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		list( , $sent ) = $this->ask( 'write', array( 'system' => 'Count the lamps.', 'messages' => array( array( 'role' => 'user', 'content' => '2 lamps and 3 lamps' ) ) ) );
		$this->assertSame( "Count the lamps.\n2 lamps and 3 lamps", $sent );
	}

	public function test_instructions_are_read_too(): void {
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		$ask = array( 'system' => 'Write to Osric about the zorbex lamp.', 'messages' => array( array( 'role' => 'user', 'content' => 'Go on.' ) ) );
		list( , $sent ) = $this->ask( 'write', $ask );
		$this->assertDoesNotMatchRegularExpression( '/Osric|zorbex/', $sent, 'nobody said whose words these are' );
		list( , $sent ) = $this->ask( 'write', array( 'system' => 'You write for a zorbex shop. Jordan Sample is a customer.', 'system_company' => true ) + $ask );
		$this->assertStringContainsString( 'zorbex shop', $sent, 'the business\'s own words' );
		$this->assertStringNotContainsString( 'Jordan', $sent, 'lose what is known as somebody\'s' );
		$this->assertStringNotContainsString( 'Osric', $this->ask( 'write', array( 'system_prefix' => 'You write for a lamp shop.', 'system_prefix_company' => true, 'system' => 'Osric asked.' ) + $ask )[1], 'one text of both is read strictly' );
	}

	public function test_an_answer_in_json_has_the_words_back(): void {
		$this->pointed( 'extract', array( 'provider' => 'poe' ) );
		list( $r ) = $this->ask( 'extract', array(
			'messages'    => array( array( 'role' => 'user', 'content' => 'Osric wants 2 lamps' ) ),
			'json_schema' => array( 'type' => 'object', 'additionalProperties' => false, 'required' => array( 'who', 'lamps' ), 'properties' => array( 'who' => array( 'type' => 'string' ), 'lamps' => array( 'type' => 'integer' ) ) ),
		), static function ( $n ) {
			preg_match( '/\[NAME-\d+\]/', $n['messages'][0]['content'][0]['text'], $m );
			return ZDZ_LLM_Fake::answer( '{"who":"' . $m[0] . '","lamps":2}' );
		} );
		$this->assertSame( array( 'who' => 'Osric', 'lamps' => 2 ), $r['json'] );
	}

	public function test_what_an_app_may_say_of_its_question(): void {
		$this->pointed( 'classify', array( 'provider' => 'poe' ) );
		$of = function ( string $words, array $more ) { return $this->ask( 'classify', $more + array( 'messages' => array( array( 'role' => 'user', 'content' => $words ) ) ) ); };
		$this->assertStringContainsString( 'zorbex lamp', $of( 'a zorbex lamp', array( 'plain' => array( 'zorbex' ) ) )[1], 'a product of this question' );
		$this->assertStringContainsString( '$950', $of( 'Osric paid $950', array() )[1] );
		$this->assertStringNotContainsString( '950', $of( 'Osric paid $950', array( 'sums' => true ) )[1] );
		$this->assertStringContainsString( 'zorbex for [private]', $of( 'zorbex for [private]', array( 'checked' => true ) )[1], 'cleaned here already: only the last look' );
		$this->assertStringNotContainsString( 'Jordan', $of( 'zorbex for Jordan Sample', array( 'checked' => true ) )[1] );
		list( $r ) = $of( 'Two lamps for Osric', array( 'drop' => true ) );
		$this->assertSame( 'Two lamps for [private]', $r['text'], 'an answer that must name nobody' );
	}

	public function test_nothing_is_sent_where_the_names_cannot_be_looked_for(): void {
		zdz_test_people( null );
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		list( $r, $sent ) = $this->ask( 'write', array() );
		$this->assertSame( array( 'refused_coder', '' ), array( $r->get_error_data()['kind'] ?? '', $sent ) );
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'x' ) );
		$r                = $this->gw->request( array( array( 'role' => 'user', 'content' => '2 lamps' ) ) );
		$this->assertSame( array( 'zdz_coder', array() ), array( $r->get_error_code(), $this->gw->sent ) );
		$r = ZDZ_LLM_Road::ask( 'write', array( 'system' => 'Repeat.', 'content' => '2 lamps' ), array( 'caller' => 'leads', 'model' => self::GATEWAY, 'road' => 'gateway' ) );
		$this->assertSame( array( 'coder', array() ), array( $r->get_error_data()['kind'], $this->gw->sent ) );
	}

	/* ── the gateway ────────────────────────────────────────────── */

	public function test_the_gateway_takes_out_what_a_caller_forgot(): void {
		$log = (string) tempnam( sys_get_temp_dir(), 'zdz' );
		$was = ini_set( 'error_log', $log );
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'fine' ), Zdz_Road_Gateway::ok( 'fine' ) );
		$this->gw->request( array(
			array( 'role' => 'system', 'content' => 'You count lamps.' ),
			array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => 'Jordan Sample, 555-555-0142, 1450 Oak Street: 2 lamps' ), array( 'type' => 'image_url', 'image_url' => array( 'url' => 'data:image/png;base64,AAAA' ) ) ) ),
		) );
		$sent = self::words_at_gateway( $this->gw->sent[0] );
		$this->assertStringContainsString( 'You count lamps.', $sent );
		$this->assertStringContainsString( '2 lamps', $sent );
		$this->assertDoesNotMatchRegularExpression( '/Jordan|Sample|0142|1450/', $sent );
		$this->assertSame( 'data:image/png;base64,AAAA', $this->gw->sent[0]['messages'][1]['content'][1]['image_url']['url'], 'a picture is not looked at' );
		$said = (string) file_get_contents( $log );
		$this->assertMatchesRegularExpression( '/\d/', $said, 'the log says how many' );
		$this->assertDoesNotMatchRegularExpression( '/Jordan|Sample|0142/', $said, 'and not what' );
		$clean = array( array( 'role' => 'user', 'content' => 'Which of these are lamps: 1. table 2. lamp?' ) );
		$this->gw->request( $clean );
		$this->assertSame( $clean[0]['content'], ltrim( self::words_at_gateway( $this->gw->sent[1] ) ), 'what is clean goes to the letter' );
		ini_set( 'error_log', (string) $was );
		unlink( $log );
	}

	/* ── an app on the road ─────────────────────────────────────── */

	public function test_an_app_is_held_to_the_same_on_both_roads(): void {
		$ctx = array( 'caller' => 'leads', 'model' => self::GATEWAY );
		$this->assertTrue( ZDZ_LLM_Road::outside( 'write', $ctx ), 'only the gateway is there' );
		$echo             = static function ( $body ) { return Zdz_Road_Gateway::ok( (string) end( $body['messages'] )['content'] ); };
		$this->gw->script = array( $echo );
		$r                = ZDZ_LLM_Road::ask( 'write', array( 'system' => 'Repeat the note.', 'content' => self::ASKED ), $ctx );
		$this->assertNobody( self::words_at_gateway( $this->gw->sent[0] ) );
		$this->assertStringContainsString( 'the neighbor Osric Fenwillow', $r['text'] );
		$this->assertStringContainsString( 'for Pellworth', $r['text'] );

		$this->with_router();
		$this->assertFalse( ZDZ_LLM_Road::outside( 'write', $ctx ) );
		$this->pointed( 'write', array( 'provider' => 'poe' ) );
		$this->assertTrue( ZDZ_LLM_Road::outside( 'write', $ctx ), 'the router, pointed at the gateway' );
		$fake = $this->played( static function ( $n ) { return ZDZ_LLM_Fake::answer( $n['messages'][0]['content'][0]['text'] ); } );
		$r    = ZDZ_LLM_Road::ask( 'write', array( 'system' => 'Repeat the note.', 'content' => self::ASKED ), $ctx );
		$this->assertNobody( self::words_of( $fake->requests[0] ) );
		$this->assertStringContainsString( 'the neighbor Osric Fenwillow', $r['text'] );
	}

	public function test_an_answer_of_the_gateway_in_json_can_be_read(): void {
		$this->gw->script = array( static function ( $body ) {
			preg_match( '/\[NAME-\d+\]/', (string) end( $body['messages'] )['content'], $m );
			return Zdz_Road_Gateway::ok( "```json\n{\"who\": {$m[0]}, \"lamps\": 2}\n```" );
		} );
		$r = ZDZ_LLM_Road::ask( 'extract', array( 'system' => 'Answer in JSON.', 'content' => 'Osric wants 2 lamps', 'json' => true ), array( 'caller' => 'leads', 'model' => self::GATEWAY ) );
		$this->assertSame( array( 'who' => 'Osric', 'lamps' => 2 ), ZDZ_Core_LLM::parse_json( $r['text'] ), 'though its quotes were missing' );
	}
}
