<?php
/**
 * An app's question to whatever Ai the site has:
 *
 *   - the router answers as soon as it is set up, the model gateway where that is all a site has, and a failure on one
 *     is never asked again on the other;
 *   - on both, no customer's name, phone, e-mail or street leaves the site as written, and the answer names them again,
 *     however the model wrote the codes back; with no coder nothing is sent;
 *   - on both, a call is one row in the ledger and counts in the month's budget; a used-up budget stops both;
 *   - a site that has set nothing but the gateway's key works as before.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';

final class LlmRoadTest extends Zdz_Road_Case {

	/** A row an app holds: its customer is not on the site's books. */
	const LEAD = array( 'first' => 'Morgan', 'last' => 'Placeholder', 'phone' => '(555) 555-0142', 'email' => 'morgan@example.com', 'street' => '14 Example Row Upper' );
	const LINE = 'Morgan Placeholder, 14 Example Row Upper, 555-555-0142, morgan@example.com bought 3 lamps. Alex Example called (555) 555-0177 about it.';
	const PRIVATE_WORDS = array( 'Morgan', 'Placeholder', '14 Example', 'Upper', '0142', '0177', 'morgan@', 'Alex' );

	private function question( array $more = array(), array $ctx = array(), string $line = self::LINE ) {
		$cover = new ZDZ_LLM_Cover( array( 'lamps' ) );
		return ZDZ_LLM_Road::ask( 'write', $more + array( 'system' => 'Say who bought what.', 'content' => 'Purchase: ' . $cover->hide( $line, self::LEAD ), 'cover' => $cover ), $ctx + array( 'caller' => 'leads' ) );
	}

	private function assertCoded( string $sent ): void {
		foreach ( self::PRIVATE_WORDS as $w ) {
			$this->assertStringNotContainsString( $w, $sent );
		}
		$this->assertStringContainsString( 'bought 3 lamps', $sent, 'the purchase itself is sent' );
	}

	/** An answer about both people, each code written with the model's habit. */
	private static function answer( string $sent, string $how ): string {
		preg_match_all( '/\[private \d+\]|⟦[ce]:[A-Za-z0-9_\-]+⟧/u', substr( $sent, (int) strpos( $sent, 'Purchase:' ) ), $m );
		return self::habit( $how, $m[0][0] ) . ' has 3 lamps; ' . self::habit( $how, $m[0][4] ) . ' called.';
	}

	/* ── which road ─────────────────────────────────────────────────────── */

	public function test_the_router_as_soon_as_it_is_set_up_and_the_gateway_where_that_is_all_there_is(): void {
		$at = static function () { return ZDZ_LLM_Road::road( 'write', array( 'caller' => 'leads', 'model' => self::GATEWAY ) ); };
		$this->assertSame( 'gateway', $at() );
		$this->with_router();
		$this->assertSame( 'router', $at() );
		foreach ( array( 'zdz_model_slot_llm_primary' => 'model', 'zdz_core_anthropic_api_key' => 'key', 'zdz_core_anthropic_workspace_id' => 'workspace', 'zdz_llm_model_prices' => 'prices', 'zdz_llm_budgets' => 'budget' ) as $o => $lacks ) {
			$was = $GLOBALS['zdz_test_options'][ $o ];
			unset( $GLOBALS['zdz_test_options'][ $o ] );
			$this->assertSame( array( 'gateway', $lacks ), array( $at(), ZDZ_LLM_Road::router_lacks( 'write' ) ) );
			$this->assertStringContainsString( 'The model gateway answers. It is told only words that are known to be harmless. The site’s Ai is not used: ', ZDZ_LLM_Road::road_words( 'write', array( 'model' => self::GATEWAY ) ) );
			$GLOBALS['zdz_test_options'][ $o ] = $was;
		}
		$this->assertSame( 'gateway', ZDZ_LLM_Road::road( 'write', array( 'model' => self::GATEWAY, 'road' => 'gateway' ) ), 'an administrator named a model of the gateway for it' );
		$this->assertSame( 'router', ZDZ_LLM_Road::road( 'write', array( 'road' => 'gateway' ) ), 'but no gateway model: the router' );
		$GLOBALS['zdz_test_filters']['zdz_ai_road'] = static function ( $road, $caller ) { return 'leads' === $caller ? 'gateway' : $road; };
		$this->assertSame( array( 'gateway', 'router' ), array( $at(), ZDZ_LLM_Road::road( 'write', array( 'caller' => 'stock', 'model' => self::GATEWAY ) ) ) );
	}

	public function test_nothing_set_up_is_said_and_nothing_is_sent(): void {
		$r = $this->question();
		$this->assertSame( array( 'zdz_road_none', 'none' ), array( $r->get_error_code(), $r->get_error_data()['kind'] ) );
		$this->assertStringContainsString( 'is not set up yet', $r->get_error_message() );
		$this->assertStringContainsString( 'Nothing answers yet', ZDZ_LLM_Road::road_words( 'write' ) );
		$this->assertSame( array(), $this->gw->sent );
	}

	/* ── coded on both, and named again ─────────────────────────────────── */

	public static function habits(): array {
		$out = array();
		foreach ( array( 'router', 'gateway' ) as $road ) {
			foreach ( array( 'copies', 'repeats', 'splits', 'translates', 'shouts', 'other brackets' ) as $how ) {
				$out[ "$road, $how" ] = array( $road, $how );
			}
		}
		return $out;
	}

	/** @dataProvider habits */
	public function test_no_detail_leaves_and_the_answer_names_everybody_again( string $road, string $how ): void {
		$sent = '';
		if ( 'router' === $road ) {
			$this->with_router();
			$this->provider( array( static function ( $n ) use ( &$sent, $how ) {
				$sent = self::words_of( $n );
				return ZDZ_LLM_Fake::answer( self::answer( $sent, $how ), array( 'in' => 100, 'out' => 20 ) );
			} ) );
		} else {
			$this->gw->script = array( static function ( $body ) use ( &$sent, $how ) {
				$sent = self::words_at_gateway( $body );
				return Zdz_Road_Gateway::ok( self::answer( $sent, $how ) );
			} );
		}
		$r = $this->question( array(), array( 'model' => self::GATEWAY ) );
		$this->assertIsArray( $r );
		$this->assertCoded( $sent );
		$one = 'repeats' === $how ? 'Morgan Placeholder Morgan Placeholder' : 'Morgan Placeholder';
		$two = 'repeats' === $how ? 'Alex Example Alex Example' : 'Alex Example';
		$this->assertSame( "$one has 3 lamps; $two called.", $r['text'] );
		$this->assertSame( array( $road, 6 ), array( $r['via'], $r['coded'] ) );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( array( 'leads', 'write', 'ok' ), array( $this->rows()[0]['caller'], $this->rows()[0]['role'], $this->rows()[0]['outcome'] ) );
		$this->assertStringNotContainsString( 'Placeholder', (string) json_encode( $this->db->tables ) );
	}

	public function test_a_code_that_was_never_given_out_names_nobody(): void {
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'About ⟦c:907⟧, ⟦e:zzzz9⟧, [[c:907]] and [private 9].' ) );
		$r                = $this->question( array(), array( 'model' => self::GATEWAY ) );
		$this->assertSame( 'About a customer, [private], a customer and a customer.', $r['text'] );
	}

	public function test_words_that_must_name_nobody_lose_the_codes(): void {
		foreach ( array( 'copies', 'splits', 'translates' ) as $how ) {
			$this->gw->script = array( static function ( $b ) use ( $how ) {
				preg_match_all( '/\[private \d+\]|⟦[ce]:[a-z0-9_]+⟧/u', substr( self::words_at_gateway( $b ), (int) strpos( self::words_at_gateway( $b ), 'Purchase:' ) ), $m );
				return Zdz_Road_Gateway::ok( '3 lamps for ' . self::habit( $how, $m[0][0] ) . "\n2 shelves (" . self::habit( $how, $m[0][4] ) . ')' );
			} );
			$this->assertSame( "3 lamps\n2 shelves", $this->question( array( 'drop' => true ), array( 'model' => self::GATEWAY ) )['text'] );
		}
	}

	public function test_an_answer_in_json_stays_json(): void {
		$who              = array( 'name' => 'Morgan "Mo" Placeholder' );
		$cover            = new ZDZ_LLM_Cover();
		$this->gw->script = array( Zdz_Road_Gateway::ok( '{"who":"[private 1]","also":"[private\n1]"}' ) );
		$r                = ZDZ_LLM_Road::ask( 'extract', array( 'content' => $cover->hide( 'Signed: Morgan "Mo" Placeholder', $who ), 'cover' => $cover, 'json' => true ), array( 'caller' => 'leads', 'model' => self::GATEWAY ) );
		$this->assertStringNotContainsString( 'Placeholder', self::words_at_gateway( $this->gw->sent[0] ) );
		$j = json_decode( str_replace( "\n", '\n', $r['text'] ), true );
		$this->assertSame( array( 'Morgan "Mo" Placeholder', 'Morgan "Mo" Placeholder' ), array( $j['who'], $j['also'] ) );
	}

	public function test_without_the_coder_nothing_is_sent_on_any_road(): void {
		ZDZ_LLM_Road::$coder = new stdClass();
		foreach ( array( false, true ) as $router ) {
			if ( $router ) {
				$this->with_router();
			}
			$r = $this->question( array(), array( 'model' => self::GATEWAY ) );
			$this->assertSame( 'zdz_road_coder', $r->get_error_code() );
		}
		$this->assertSame( array( array(), array() ), array( $this->gw->sent, $this->router->fake->requests ) );
	}

	/** Somebody who may not see a customer's name gets "a customer". */
	public function test_details_are_shown_only_to_who_may_see_them(): void {
		$this->gw->script = array( static function ( $b ) { return Zdz_Road_Gateway::ok( self::answer( self::words_at_gateway( $b ), 'copies' ) ); } );
		$this->assertSame( 'a customer has 3 lamps; a customer called.', $this->question( array(), array( 'model' => self::GATEWAY, 'show' => false ) )['text'] );
	}

	/* ── one failure, said once ─────────────────────────────────────────── */

	public function test_a_failure_is_not_asked_again_on_the_other_road(): void {
		$this->with_router();
		$this->provider( array_fill( 0, 4, ZDZ_LLM_Wire::error( 'auth', 401 ) ) );
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'never asked' ) );
		$r                = $this->question( array(), array( 'model' => self::GATEWAY ) );
		$this->assertSame( array( 'key', 'router' ), array( $r->get_error_data()['kind'], $r->get_error_data()['via'] ) );
		$this->assertSame( array(), $this->gw->sent );
	}

	public function test_the_gateways_failures_in_plain_words(): void {
		$body = '{"error":{"message":"Bad key for Morgan Placeholder"}}';
		foreach ( array(
			array( array( 401, $body ), 'key', 'refused the site’s key' ),
			array( array( 402, $body ), 'points', 'nothing left' ),
			array( array( 503, $body ), 'busy', 'busy right now' ),
			array( array( 418, $body ), 'http', 'could not take this question' ),
			array( array( 200, '{}' ), 'bad', 'no answer that can be used' ),
			array( new WP_Error( 'http', 'cURL error 28: Operation timed out' ), 'slow', 'did not answer in time' ),
			array( new WP_Error( 'http', 'cURL error 7: refused' ), 'net', 'could not be reached' ),
		) as list( $answer, $kind, $says ) ) {
			$this->gw->script = array( $answer );
			$r                = $this->question( array(), array( 'model' => self::GATEWAY ) );
			$this->assertSame( array( 'zdz_road_' . $kind, 'gateway' ), array( $r->get_error_code(), $r->get_error_data()['via'] ) );
			$this->assertStringContainsString( $says, $r->get_error_message() );
			$this->assertStringNotContainsString( 'Placeholder', $r->get_error_message() );
		}
	}

	/* ── the money ──────────────────────────────────────────────────────── */

	/** A site with only the gateway's key: no budget is asked for, nothing is held, the calls are listed. */
	public function test_a_site_with_only_the_gateways_key_works_as_before(): void {
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'fine' ) );
		$r                = $this->question( array( 'knobs' => array( 'web_search' => true, '_no_failover' => true ), 'temperature' => 0.2 ), array( 'model' => self::GATEWAY ) );
		$this->assertSame( 'fine', $r['text'] );
		$body = $this->gw->sent[0];
		$this->assertSame( array( 'model', 'messages', 'temperature', 'stream' ), array_keys( $body ), 'nothing of ours is sent, and never a web search' );
		$this->assertSame( array( self::GATEWAY, 0.2, 0 ), array( $body['model'], $body['temperature'], $this->gw->waits[0] ), 'its model, its own patience' );
		$row = $this->rows()[0];
		$this->assertSame( array( 'leads', 'poe', self::GATEWAY, 'ok', 0 ), array( $row['caller'], $row['provider'], $row['model'], $row['outcome'], $row['usd_milli'] ) );
		$this->assertGreaterThan( 100, $row['in_tokens'], 'counted from the words when the gateway does not say' );
		$this->assertSame( array(), $this->db->rows( 'zdz_llm_holds' ) );
		$this->assertSame( array( self::GATEWAY ), ZDZ_LLM_Meter::seen() );
	}

	public function test_the_gateways_calls_cost_money_and_a_used_up_budget_stops_both_roads(): void {
		$this->with_router( 0.05 );
		$use = array( 'prompt_tokens' => 1000, 'completion_tokens' => 1000, 'prompt_tokens_details' => array( 'cached_tokens' => 400 ) );
		$ctx = array( 'model' => self::GATEWAY, 'road' => 'gateway' );
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'one', $use ), Zdz_Road_Gateway::ok( 'two', $use ), Zdz_Road_Gateway::ok( 'three', $use ), Zdz_Road_Gateway::ok( 'four', $use ), Zdz_Road_Gateway::ok( 'never', $use ) );
		// 600 new tokens at $3, 400 from the cache at $0.30, 1,000 out at $15 a million: $0.01692, booked as 17 thousandths
		$this->assertSame( 'one', $this->question( array(), $ctx )['text'] );
		$row = $this->rows()[0];
		$this->assertSame( array( 600, 400, 1000, 17 ), array( $row['in_tokens'], $row['cache_read'], $row['out_tokens'], $row['usd_milli'] ), 'the primary model\'s prices, until its own are typed' );
		$this->assertSame( 'main', ZDZ_LLM_Meter::priced_by( self::GATEWAY ) );
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices'][ self::GATEWAY ] = array( 1, 1, 1, 0, 2 );
		$this->assertSame( 'own', ZDZ_LLM_Meter::priced_by( self::GATEWAY ) );
		$this->question( array(), $ctx );
		$this->assertSame( 3, $this->rows()[1]['usd_milli'], 'its own prices' );
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices'][ self::GATEWAY ] = array( 3, 3, 3, 0, 27 );
		$this->question( array(), $ctx );
		$this->assertSame( 0.049, ZDZ_LLM_Ledger::month_to_date()['app'] );
		$this->question( array(), $ctx );   // $0.001 is left: the last call may pass the line by what it costs
		$this->assertSame( array(), $this->db->rows( 'zdz_llm_holds' ), 'every hold is released' );

		$r = $this->question( array(), $ctx );
		$this->assertSame( array( 'budget', 'gateway' ), array( $r->get_error_data()['kind'], $r->get_error_data()['via'] ) );
		$this->assertStringContainsString( 'budget for this month is used up', $r->get_error_message() );
		$this->assertCount( 4, $this->gw->sent, 'not sent' );
		$this->assertSame( 'refused_month', $this->rows()[4]['outcome'] );
		$r = $this->question();
		$this->assertSame( array( 'budget', 'router' ), array( $r->get_error_data()['kind'], $r->get_error_data()['via'] ), 'the router sees what the gateway spent' );
	}

	public function test_two_calls_at_once_cannot_spend_the_same_money(): void {
		$this->with_router( 0.01 );
		$inner            = null;
		$this->gw->script = array( function () use ( &$inner ) {
			$inner = $this->question( array(), array( 'model' => self::GATEWAY, 'road' => 'gateway' ) );   // a second call while the first is out
			return Zdz_Road_Gateway::ok( 'first' );
		} );
		$this->assertSame( 'first', $this->question( array(), array( 'model' => self::GATEWAY, 'road' => 'gateway' ) )['text'] );
		$this->assertSame( 'budget', $inner->get_error_data()['kind'], 'the first holds what is left' );
	}

	public function test_a_call_that_probably_ran_is_counted_and_an_unreadable_ledger_sends_nothing(): void {
		$this->with_router();
		$ctx              = array( 'model' => self::GATEWAY, 'road' => 'gateway' );
		$this->gw->script = array( new WP_Error( 'http', 'cURL error 28: timed out' ), new WP_Error( 'http', 'cURL error 7: refused' ) );
		$this->question( array(), $ctx );
		$this->question( array(), $ctx );
		$this->assertGreaterThan( 60, $this->rows()[0]['usd_milli'], 'nobody waited for the answer, but it was made' );
		$this->assertSame( array( 'error_network', 0 ), array( $this->rows()[1]['outcome'], $this->rows()[1]['usd_milli'] ) );
		$this->db->fail_reads = true;
		$r                    = $this->question( array(), $ctx );
		$this->assertSame( array( 'ledger', 2 ), array( $r->get_error_data()['kind'], count( $this->gw->sent ) ) );
	}

	/** Without a budget, a ledger that cannot be written never stops a call. */
	public function test_with_no_budget_a_broken_ledger_stops_nothing(): void {
		$this->db->fail_insert = true;
		$this->gw->script      = array( Zdz_Road_Gateway::ok( 'fine' ), Zdz_Road_Gateway::ok( 'fine too' ) );
		$this->assertSame( 'fine', $this->question( array(), array( 'model' => self::GATEWAY ) )['text'] );
		$GLOBALS['wpdb'] = null;
		$this->assertIsArray( ( new ReflectionMethod( 'ZDZ_Core_Poe', 'request' ) )->invoke( $this->gw, array( array( 'role' => 'user', 'content' => 'hello' ) ) ) );
	}

	/** A role an administrator pointed at the gateway: the router's one row holds what it cost. */
	public function test_the_routers_own_gateway_calls_are_one_row_with_their_cost(): void {
		$this->with_router();
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'fine', array( 'prompt_tokens' => 1000, 'completion_tokens' => 1000 ) ) );
		$this->router->fake = new ZDZ_LLM_Poe( $this->gw );
		$GLOBALS['zdz_test_options']['zdz_llm_role_overrides'] = array( 'write' => array( 'provider' => 'poe' ) );
		$GLOBALS['zdz_test_filters']['zdz_model_base_default'] = static function () { return self::GATEWAY; };
		$r = ZDZ_LLM_Road::ask( 'write', array( 'content' => 'hello' ), array( 'caller' => 'leads' ) );
		$this->assertSame( array( 'fine', 'router' ), array( $r['text'], $r['via'] ) );
		$this->assertCount( 1, $this->rows() );
		$this->assertSame( array( 'poe', 1000, 18 ), array( $this->rows()[0]['provider'], $this->rows()[0]['in_tokens'], $this->rows()[0]['usd_milli'] ) );
	}

	/** The Ai usage page says how the gateway's calls are priced, and takes its own prices. */
	public function test_an_administrator_can_type_the_gateways_prices(): void {
		$this->with_router();
		$this->assertSame( '', ZDZ_LLM_Admin::gateway_html(), 'nothing to say before it was asked' );
		$this->gw->script = array( Zdz_Road_Gateway::ok( 'fine' ) );
		$this->question( array(), array( 'model' => self::GATEWAY, 'road' => 'gateway' ) );
		$this->assertStringContainsString( 'counted at the primary model&#039;s prices', ZDZ_LLM_Admin::gateway_html() );
		$this->assertStringContainsString( self::GATEWAY . ' <span class="mute">(model gateway)</span>', ZDZ_LLM_Admin::setup_html( '<form>' ) );
		$row = static function ( $m, $p ) { return array( 'model' => $m, 'p' => $p ); };
		$c   = ZDZ_LLM_Admin::clean_setup( array( 'models' => array( 'primary' => self::PRIMARY ), 'prices' => array(
			$row( self::GATEWAY, array( '2', '', '', '', '8' ) ),
			$row( self::PRIMARY, array( '3', '', '', '', '15' ) ),   // the router's own model needs all five
			$row( 'example-unknown', array( '1', '1', '1', '1', '1' ) ),
		) ) );
		$this->assertSame( array( self::GATEWAY => array( 2.0, 2.0, 2.0, 2.0, 8.0 ) ), $c['prices'] );
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices'] = $c['prices'];
		$this->assertSame( '', ZDZ_LLM_Admin::gateway_html() );
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices'] = array();
		$this->assertStringContainsString( 'the budget does not see what they cost', ZDZ_LLM_Admin::gateway_html() );
	}

	/* ── the cover ──────────────────────────────────────────────────────── */

	public function test_a_rows_own_details_are_covered_however_they_are_written(): void {
		$c = new ZDZ_LLM_Cover( array( 'table lamps' ) );
		$w = self::LEAD + array( 'company' => 'Example Placeholder Co' );
		foreach ( array(
			'PLACEHOLDER, MORGAN: 2 shelves'                  => '[private 1]: 2 shelves',
			'Shelf at Morgan J. Placeholder\'s'               => 'Shelf at [private 1]\'s',
			'the Placeholders\' shelf, ask Morgan'            => 'the [private 2]s\' shelf, ask [private 3]',
			'+1 555.555.0142 or 555-0142'                     => '[private 4] or [private 4]',
			'to MORGAN@example.com, 14  example row  upper'   => 'to [private 5], [private 6]',
			'example placeholder co, 5 lamps'                 => '[private 7], 5 lamps',
			'a placeholder, 12 x 24, morgan'                  => 'a placeholder, 12 x 24, morgan',
			'[private 1] typed by hand'                       => '(private 1) typed by hand',
		) as $in => $out ) {
			$this->assertSame( $out, $c->hide( $in, $w ) );
		}
		$this->assertSame( 'Morgan Placeholder / 14 Example Row Upper', $c->show( '[private 1] / [private 6]' ), 'put back as the row has it' );
	}

	/** A product word in the row of a customer with that name is the product; the whole name is still the customer. */
	public function test_a_product_word_stays_a_product(): void {
		$c = new ZDZ_LLM_Cover( array( 'lamps' ) );
		$this->assertSame( 'Lamp, brass; [private 1]; Price list', $c->hide( 'Lamp, brass; Casey Lamp; Price list', array( 'first' => 'Casey', 'last' => 'Lamp' ) ) );
		$this->assertSame( 'Price list, Will ordered, [private 2]', $c->hide( 'Price list, Will ordered, Will Price', array( 'first' => 'Will', 'last' => 'Price' ) ) );
	}
}
