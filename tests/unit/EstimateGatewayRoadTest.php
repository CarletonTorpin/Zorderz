<?php
/**
 * Estimates asks the model gateway while the site's Ai has no primary model, or where an administrator chose the gateway:
 *
 *   - a customer in a dictation goes as a code and is named again in the answer, however the model writes the code;
 *   - the call is a row in the Ai ledger and counts in the monthly budget; a used-up budget stops it, in plain words;
 *   - a picture goes by its address with the last thing the person said;
 *   - what was wrong is one sentence of ours, never the service's own.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
$zest_road_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/';
foreach ( array( 'interface-zest-ai-provider.php', 'class-zest-poe-client.php', 'class-zest-router-client.php' ) as $zest_road_file ) {
	require_once $zest_road_dir . $zest_road_file;
}
unset( $zest_road_dir, $zest_road_file );

final class EstimateGatewayRoadTest extends Zdz_Road_Case {

	const SAID = array(
		array( 'role' => 'system', 'content' => 'Read the dictation as JSON.' ),
		array( 'role' => 'user', 'content' => 'Three lamps, 12 x 24, for Alex Example, phone 555-0142.' ),
	);

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['zdz_test_filters']['zdz_model_base_default'] = static function () { return self::GATEWAY; };
	}

	private function ai(): ZEST_Router_Client {
		return new ZEST_Router_Client( new ZEST_Poe_Client( $this->gw ) );
	}

	/** A model that answers with the first code it was given, in one habit. */
	private static function reads( string $how = '' ): callable {
		return static function ( $body ) use ( $how ) {
			$code = preg_match( '/for (⟦[ce]:[a-z0-9_]+⟧)/u', self::words_at_gateway( $body ), $m ) ? $m[1] : 'nobody';
			return Zdz_Road_Gateway::ok( '{"client":"' . self::habit( $how, $code ) . '","lines":[{"qty":3}]}', array( 'prompt_tokens' => 1000, 'completion_tokens' => 100 ) );
		};
	}

	public function test_a_customer_goes_as_a_code_and_comes_back_as_a_name(): void {
		$GLOBALS['zdz_test_options']['zdz_llm_model_prices'] = array( self::GATEWAY => array( 2, 0, 0, 0, 10 ) );
		$ai = $this->ai();
		$this->assertFalse( $ai->use_router(), 'the site\'s Ai has no primary model' );
		foreach ( array( '', 'splits', 'other brackets' ) as $how ) {
			$this->gw->script = array( self::reads( $how ) );
			$r                = $ai->complete( self::SAID, array( 'role' => 'parse' ) );
			$this->assertTrue( $r['ok'], $how . ': ' . $r['error'] );
			$this->assertSame( array( 'client' => 'Alex Example', 'lines' => array( array( 'qty' => 3 ) ) ), $ai->parse_json( $r['text'] ), $how );
		}
		$sent = self::words_at_gateway( $this->gw->sent[0] );
		$this->assertStringNotContainsString( 'Alex', $sent );
		$this->assertStringNotContainsString( '555-0142', $sent );
		$this->assertStringContainsString( 'Three lamps, 12 x 24', $sent );
		$row = $this->rows()[0];
		$this->assertSame( array( 'estimate-creator', 'extract', 'poe', 3 ), array( $row['caller'], $row['role'], $row['provider'], (int) $row['usd_milli'] ) );
		$this->assertSame( 2, (int) $row['coded_count'] );
	}

	/** Chosen by an administrator, with the site's Ai set up: the same privacy and the same budget. */
	public function test_the_gateway_by_choice_counts_in_the_budget(): void {
		$this->with_router( 5 );
		$GLOBALS['zdz_test_options']['zest_ai_route'] = 'gateway';
		$this->gw->script                             = array( self::reads() );
		$this->assertStringContainsString( 'Alex Example', $this->ai()->complete( self::SAID )['text'] );
		$this->assertCount( 1, $this->gw->sent );
		$this->assertGreaterThan( 0, (int) $this->rows()[0]['usd_milli'] );

		$GLOBALS['zdz_test_options']['zdz_llm_budgets'] = array( 'app' => 0, 'all' => 0 );
		$r = $this->ai()->complete( self::SAID );
		$this->assertSame( array( false, '' ), array( $r['ok'], $r['text'] ) );
		$this->assertStringContainsString( 'budget for this month is used up', $r['error'] );
		$this->assertCount( 1, $this->gw->sent, 'nothing left the site' );
	}

	public function test_a_picture_goes_by_its_address(): void {
		$url              = 'https://app.example.com/wp-content/uploads/lamp.jpg';
		$this->gw->script = array( Zdz_Road_Gateway::ok( '{"lines":[]}' ) );
		$this->assertTrue( $this->ai()->complete( self::SAID, array( 'images' => array( $url ) ) )['ok'] );
		$parts = $this->gw->sent[0]['messages'][1]['content'];
		$this->assertSame( array( 'type' => 'image_url', 'image_url' => array( 'url' => $url ) ), $parts[1] );
		$this->assertStringNotContainsString( 'Alex', $parts[0]['text'] );
		$this->assertSame( array( 'read_document', 1 ), array( $this->rows()[0]['role'], (int) $this->rows()[0]['picture_sent'] ) );
	}

	public function test_a_failure_is_our_own_sentence(): void {
		$this->gw->script = array( array( 401, '{"error":{"message":"Bad key for Alex Example"}}' ) );
		$r                = $this->ai()->complete( self::SAID );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'refused the site’s key', $r['error'] );
		$this->assertStringNotContainsString( 'Alex', $r['error'] );
	}
}
