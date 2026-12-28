<?php
/**
 * The code of a private detail that comes back in other brackets, or in none (ZDZ_Private_Codes), on both roads to an Ai:
 *
 *   - a code this very call sent is read for what it is, however the model wrote it, for every app that asks;
 *   - one that was not sent never becomes a name, and one that plainly is a code is taken out;
 *   - ordinary words that look a little like one pass as they are;
 *   - the model is told how a code looks, by its caller or by the router, and only when there are codes;
 *   - Estimates empties a customer's field nobody could read, or fills it from the person's own words, and saves nothing with
 *     a code in it.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
foreach ( array( 'interface-zest-ai-provider.php', 'class-zest-poe-client.php', 'class-zest-router-client.php', 'class-zest-code-gate.php' ) as $zdz_codes_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/' . $zdz_codes_f;
}
unset( $zdz_codes_f );

final class PrivateCodesTest extends Zdz_Road_Case {

	/** The ways a model has of writing a code: %s is what stands between the brackets ("c:902", "e:k7x2q"). */
	const DRESSES = array(
		'its own'            => '⟦%s⟧',
		'doubled'            => '[[%s]]',
		'single'             => '[%s]',
		'braces'             => '{{%s}}',
		'look-alikes'        => '〚%s〛',
		'one of each'        => '⟦%s]]',
		'written out'        => '\u27e6%s\u27e7',
		'written out twice'  => '\\\\u27e6%s\\\\u27e7',
		'as an entity'       => '&#x27E6;%s&#x27E7;',
		'not closed'         => '[[%s',
		'its own, not closed' => '⟦%s',
		'round'              => '(%s)',
		'pointed'            => '<%s>',
		'spaced'             => '[[ %s ]]',
		'broken over a line' => "⟦%s\n⟧",
		'bare'               => '%s',
		'only closed'        => '%s⟧',
	);

	private static function dress( string $how, string $code ): string {
		return str_replace( '%s', trim( $code, '⟦⟧' ), self::DRESSES[ $how ] );
	}

	/** Ask on one road; the model answers with $say( the codes it was sent, in order ). */
	private function answer( string $road, callable $say, array $request = array(), array $ctx = array() ): string {
		$fn = static function ( string $words ) use ( $say ): string {
			preg_match_all( '/⟦[ce]:[a-z0-9_]+⟧/u', $words, $m );
			return $say( $m[0] );
		};
		if ( 'router' === $road ) {
			$this->with_router();
			$this->provider( array( static function ( $n ) use ( $fn ) { return ZDZ_LLM_Fake::answer( $fn( self::words_of( $n ) ), array( 'in' => 100, 'out' => 20 ) ); } ) );
		} else {
			$this->gw->script = array( static function ( $b ) use ( $fn ) { return Zdz_Road_Gateway::ok( $fn( self::words_at_gateway( $b ) ) ); } );
		}
		$r = ZDZ_LLM_Road::ask( 'write', $request + array( 'system' => 'Say what they want.', 'content' => 'Alex Example wants 3 lamps, call 555-555-0142.' ), $ctx + array( 'caller' => 'leads', 'model' => self::GATEWAY, 'road' => $road ) );
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		return $r['text'];
	}

	public function roads(): array {
		$out = array();
		foreach ( array( 'router', 'gateway' ) as $road ) {
			foreach ( array_keys( self::DRESSES ) as $how ) {
				$out[ "$road, $how" ] = array( $road, $how );
			}
		}
		return $out;
	}

	/** @dataProvider roads */
	public function test_a_code_that_was_sent_is_that_code_whatever_it_wears( string $road, string $how ): void {
		$got = $this->answer( $road, static function ( $c ) use ( $how ) { return self::dress( $how, $c[0] ) . ' wants 3 lamps, call ' . self::dress( $how, $c[1] ) . '.'; } );
		$this->assertSame( 'Alex Example wants 3 lamps, call 555-555-0142.', $got );
	}

	/** @dataProvider roads */
	public function test_one_that_was_not_sent_is_nobody( string $road, string $how ): void {
		$got = $this->answer( $road, static function ( $c ) use ( $how ) { return 'For ' . self::dress( $how, 'c:907' ) . ' today'; } );   // a customer there is, and this call never named
		$this->assertStringNotContainsString( 'Jordan', $got );
		if ( ! in_array( $how, array( 'round', 'pointed', 'bare', 'only closed' ), true ) ) {
			$this->assertSame( 'For a customer today', $got, 'plainly a code: taken out' );
		}
		$h   = 'zzzz' . ZDZ_Core_LLM::handle_check( 'zzzz' );
		$got = $this->answer( $road, static function ( $c ) use ( $how, $h ) { return 'For ' . self::dress( $how, 'e:' . $h ) . ' today'; } );
		if ( ! in_array( $how, array( 'round', 'pointed', 'bare', 'only closed' ), true ) ) {
			$this->assertSame( 'For [private] today', $got );
		}
	}

	/** Inside a JSON answer: a name with a quotation mark leaves it whole, and a line end written "\n" is no letter. */
	public function test_in_a_json_answer(): void {
		$this->db->customers[902] = 'Alex "Al" Example';
		foreach ( array( 'router', 'gateway' ) as $road ) {
			foreach ( array( 'doubled', 'written out', 'bare' ) as $how ) {
				$got = $this->answer( $road, static function ( $c ) use ( $how ) { return '{"name":"' . self::dress( $how, $c[0] ) . '","notes":"For:\n' . self::dress( $how, $c[0] ) . ' \nCall ' . self::dress( $how, $c[1] ) . '"}'; }, array( 'json' => true ) );
				$this->assertSame( array( 'name' => 'Alex "Al" Example', 'notes' => "For:\nAlex \"Al\" Example \nCall 555-555-0142" ), json_decode( $got, true ), "$road, $how" );
			}
		}
	}

	/** An answer whose shape was asked for: its values and its keys. */
	public function test_in_an_answer_of_an_asked_shape(): void {
		$this->with_router();
		$this->provider( array( static function ( $n ) {
			preg_match( '/⟦(c:\d+)⟧/u', self::words_of( $n ), $m );
			return array( 'text' => '{}', 'json' => array( 'who' => '\u27e6' . $m[1] . '\u27e7', '[[' . $m[1] . ']]' => 1, 'other' => '[c:907]' ) );
		} ) );
		$r = $this->router->handle( 'extract', array( 'messages' => array( array( 'role' => 'user', 'content' => 'Alex Example called.' ) ), 'json_schema' => array( 'type' => 'object' ) ), array( 'caller' => 'leads' ) );
		$this->assertSame( array( 'who' => '⟦c:902⟧', '⟦c:902⟧' => 1, 'other' => 'a customer' ), $r['json'] );
	}

	/** An answer read while it is written: the same names, never half a code. */
	public function test_in_an_answer_as_it_is_written(): void {
		$safe = static function ( string $s ): string { return ZDZ_Core_LLM::stream_safe( $s ); };
		$this->assertSame( 'For ', $safe( 'For [[c:90' ), 'a word that is not finished waits' );
		$c = $this->coder;
		$this->assertSame( 'For ⟦c:902⟧ ', $c->from_reader( $safe( 'For [[c:902]] an' ), array( 902 ), null, array() ) );
	}

	/** Words people write, with the numbers of two customers among what was sent. */
	public function ordinary(): array {
		return array_map( static function ( $s ) { return array( $s ); }, array(
			'a/c: 12345', 'A/C:902', 'Supply a/c:902 due', 'c:5555550142', 'c: 5555550142', '(c:5555550142)', 'Lamp [c: brass] base', 'Lamp [[c: brass]]', 'Doc:902', 'abc:902',
			'c:902-555-0142', 'c: 902 555 0142', 'c:902 x 24', 'c:902.5', 'c:902,500', 'https://example.com/c:902', 'fax@c:902', 'Color [e: white]', 'Notes {e: see below}', 'see [12] and {a}', 'ratio 3:1', 'at 9:02',
		) );
	}

	/** @dataProvider ordinary */
	public function test_ordinary_words_pass_untouched( string $words ): void {
		$this->assertSame( $words, ZDZ_Private_Codes::read_back( $words, array( 902, 907 ), array( 'k7x2q' ), true ) );
		$this->assertFalse( ZDZ_Private_Codes::in_words( $words ) );
		$this->assertSame( array( 'line_items' => array( array( 'description' => $words ) ) ), ZDZ_Private_Codes::without( array( 'line_items' => array( array( 'description' => $words ) ) ) ) );
	}

	/** A sealed code of any length in its own brackets is never looked into, nor a detail's cover. */
	public function test_a_whole_code_stays_as_it_is(): void {
		$long = '⟦e:' . str_repeat( 'Ab3-', 160 ) . '⟧';
		$this->assertSame( "x $long c:902", ZDZ_Private_Codes::read_back( "x $long c:902", array(), array(), true ) );
		$this->assertSame( '[private 3] and [gate code sealed]', ZDZ_Private_Codes::read_back( '[private 3] and [gate code sealed]', array( 902 ), array(), true ) );
		$sealed = str_repeat( 'Qw7_', 20 );
		$this->assertSame( "⟦e:{$sealed}⟧ and [private]", ZDZ_Private_Codes::read_back( "[[e:{$sealed}]] and [[e:" . strtolower( $sealed ) . ']]', array(), array( $sealed ), true ), 'capitals are part of a sealed code' );
	}

	/* ── what the model is told ─────────────────────────────────────────── */

	public function test_the_model_is_told_how_a_code_looks(): void {
		$this->with_router();
		$ask = function ( string $words, string $system = 'Answer.', array $more = array() ): string {
			$fake = $this->provider( array( ZDZ_LLM_Fake::answer( 'Done.' ) ) );
			$this->router->handle( 'write', $more + array( 'system' => $system, 'messages' => array( array( 'role' => 'user', 'content' => $words ) ) ), array( 'caller' => 'leads' ) );
			return self::words_of( $fake->requests[0] );
		};
		$told = $ask( 'Alex Example called.' );
		foreach ( array( 'U+27E6 before it and U+27E7 after it', 'ordinary square brackets', 'never leave them out' ) as $w ) {
			$this->assertStringContainsString( $w, $told );
		}
		$this->assertStringNotContainsString( 'U+27E6', $ask( 'Three lamps.' ), 'nothing is coded, so nothing is said' );
		$this->assertSame( 1, substr_count( $ask( 'Alex Example called.', 'Answer. ' . ZDZ_Private_Codes::NOTE ), 'U+27E6' ), 'its caller says it already' );
		foreach ( array( ZDZ_Private_Codes::NOTE, ZDZ_LLM_Road::NOTE ) as $note ) {
			$this->assertStringContainsString( ZDZ_Private_Codes::NOTE_MARK, $note );
			$this->assertStringNotContainsString( 'double', $note );
			$this->assertSame( $note, $this->coder->encode( $note, null, false, null, array( 'company' => true ) ), 'it leaves as it is written' );
		}
	}

	/** Every app that tells a model about codes itself names the two brackets, and none calls them double ones. */
	public function test_no_app_describes_the_brackets_as_ordinary_ones(): void {
		foreach ( array( 'prep/includes/class-zprep-ai.php', 'hours/includes/class-zhr-parse.php', 'analytics/includes/class-zana-llm-client.php' ) as $f ) {
			$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $f );
			$this->assertStringContainsString( ZDZ_Private_Codes::NOTE_MARK, $src, $f );
			$this->assertStringNotContainsString( 'double square brackets', $src, $f );
		}
	}

	/* ── what Estimates does with it ────────────────────────────────────── */

	/** A dictation read by Estimates: the model answers with $answer( the codes ). */
	private function read( callable $answer, string $said = 'Lamps for Alex Example, 555-555-0142, alex@example.com, 12 Oak St.' ): array {
		$GLOBALS['zdz_test_filters']['zdz_model_base_default'] = static function () { return self::GATEWAY; };
		$this->gw->script = array( static function ( $b ) use ( $answer ) {
			$w = self::words_at_gateway( $b );
			preg_match_all( '/⟦[ce]:[a-z0-9_]+⟧/u', substr( $w, (int) strpos( $w, 'Lamps for' ) ), $m );
			return Zdz_Road_Gateway::ok( (string) json_encode( $answer( $m[0] ), JSON_UNESCAPED_UNICODE ) );
		} );
		$ai = new ZEST_Router_Client( new ZEST_Poe_Client( $this->gw ) );
		$r  = $ai->complete( array( array( 'role' => 'system', 'content' => 'Read it.' ), array( 'role' => 'user', 'content' => $said ) ) );
		$this->assertTrue( $r['ok'], $r['error'] );
		return (array) $ai->parse_json( $r['text'] );
	}

	public function test_a_customer_is_named_or_the_box_is_empty(): void {
		ZDZ_Private::for( 'llm' )->forget();
		$who = $this->read( static function ( $c ) {
			return array( 'customer' => array( 'name' => self::dress( 'doubled', $c[0] ), 'first_name' => self::dress( 'doubled', $c[0] ), 'last_name' => '', 'phone' => self::dress( 'single', $c[1] ), 'email' => self::dress( 'written out', $c[2] ), 'city' => 'Springfield' ) );
		} )['customer'];
		$this->assertSame( array( 'name' => 'Alex Example', 'first_name' => '', 'last_name' => '', 'phone' => '555-555-0142', 'email' => 'alex@example.com', 'city' => 'Springfield' ), $who );

		$all = $this->read( static function () {
			return array(
				'customer'      => array( 'name' => '[[c:123456]]', 'phone' => '[[e:nope]]', 'email' => 'c:99887', 'street' => '⟦e:zzzz9⟧', 'city' => 'Springfield' ),
				'customer_name' => 'c:123456',
				'line_items'    => array( array( 'description' => 'Lamp for [[c:123456]] in oak', 'quantity' => 3 ), array( 'description' => 'Lamp [c: brass]' ) ),
				'notes'         => 'Call [c:123456] first',
			);
		} );
		$this->assertSame( array( '', '555-555-0142', 'alex@example.com', '12 Oak St.', 'Springfield' ), array_values( $all['customer'] ), 'the name is a person\'s to type; what the words hold exactly once is put back' );
		$this->assertSame( array( '', 'Lamp [c: brass]' ), array( $all['customer_name'], $all['line_items'][1]['description'] ) );
		foreach ( array( $all['line_items'][0]['description'], $all['notes'] ) as $words ) {
			$this->assertStringNotContainsString( '123456', $words );
		}
	}

	/** A phone number with an extension, or one behind a link to a map, is not put where the street goes. */
	public function test_a_lost_street_is_not_filled_with_a_phone_or_a_link(): void {
		$lost = static function () { return array( 'customer' => array( 'name' => 'A', 'phone' => '[[c:123456]]', 'street' => '[[c:123456]]' ) ); };
		$c    = $this->read( $lost, 'Lamps for Sam, 555-555-0142 ext. 5, https://maps.google.com/?q=1450+Oak+St' )['customer'];
		$this->assertSame( array( '555-555-0142 ext. 5', '' ), array( $c['phone'], $c['street'] ) );
		$c = $this->read( $lost, 'Lamps for Sam, 555-555-0142 x12, 1450 oak hollow st' )['customer'];
		$this->assertSame( array( '555-555-0142 x12', '1450 oak hollow st' ), array( $c['phone'], $c['street'] ) );
	}

	/** Two phone numbers in the words: which of them it was, nobody knows. A box the model left empty stays empty. */
	public function test_words_with_two_of_a_kind_fill_nothing(): void {
		$c = $this->read( static function () { return array( 'customer' => array( 'name' => 'A', 'phone' => '[[c:123456]]', 'email' => '' ) ); }, 'Lamps for 555-555-0142 or 555-555-0143, alex@example.com' )['customer'];
		$this->assertSame( array( '', '' ), array( $c['phone'], $c['email'] ) );
	}

	public function coded(): array {
		$out = array();
		foreach ( array( '[[c:123456]]', '[c:123456]', '⟦c:12⟧', '⟦e:' . str_repeat( 'aB3', 20 ) . '⟧', '\u27e6c:123456\u27e7', '{{c:12}}', '[private]', '[private 2]' ) as $code ) {
			$out[ $code ] = array( $code );
		}
		return $out;
	}

	/** @dataProvider coded */
	public function test_nothing_is_saved_with_a_code_in_it( string $code ): void {
		$ok = array( 'customer' => array( 'name' => 'Alex Example', 'phone' => 'c:5555550142' ), 'line_items' => array( array( 'description' => 'Lamp [c: brass]', 'quantity' => 1 ) ), 'notes' => "Supply a/c: 12345\nCell c:5555550142", 'reference' => '10001' );
		$this->assertSame( '', ZEST_Code_Gate::of_estimate( $ok ) );
		foreach ( array(
			'name'  => array( 'customer' => array( 'name' => $code ) ),
			'chat'  => array( 'customer_name' => $code ),
			'part'  => array( 'customer' => array( 'name' => 'Alex Example', 'street' => '12 ' . $code ) ),
		) as $k => $bad ) {
			$this->assertStringContainsString( 'Type the words in that box', ZEST_Code_Gate::of_estimate( $bad + $ok ), $k );
		}
		foreach ( array(
			array( 'line_items' => array( array( 'description' => 'Lamp', 'sub_description' => 'for ' . $code ) ) ),
			array( 'line_items' => array( array( 'description' => 'Lamp', 'side' => array( 'text' => 'left of ' . $code, 'notes' => '' ) ) ) ),
			array( 'notes' => "Thank you\nCall " . $code ),
			array( 'reference' => $code ),
		) as $bad ) {
			$this->assertStringContainsString( 'One of the lines', ZEST_Code_Gate::of_estimate( $bad + $ok ) );
		}
		$this->assertNotSame( '', ZEST_Code_Gate::of_customer( array( 'name' => 'Alex ' . $code ) ) );
	}

	/** Without brackets a code counts in a customer's own box, and nowhere else. */
	public function test_a_bare_code_in_a_customers_box(): void {
		foreach ( array( 'c:812', 'c: 123456', '(c:812)', 'Alex c:123456' ) as $bare ) {
			$this->assertNotSame( '', ZEST_Code_Gate::of_customer( array( 'name' => $bare ) ), $bare );
			$this->assertSame( '', ZEST_Code_Gate::of_lines( array( array( 'description' => $bare ) ) ), $bare );
		}
		foreach ( array( 'phone' => 'c:5555550142', 'email' => 'c:5555550142@example.com', 'org' => 'Vitamin C: 12 a day', 'street' => '12 Oak St', 'zip' => '10001' ) as $k => $fine ) {
			$this->assertSame( '', ZEST_Code_Gate::of_customer( array( $k => $fine ) ), $k );
		}
	}

	/** What stood on the estimate before does not hold back a change of something else; what is new does. */
	public function test_a_change_is_judged_by_what_is_new_on_it(): void {
		$row = array( 'items_json' => (string) json_encode( array( array( 'description' => 'Lamp for [[c:123456]]', 'quantity' => 1 ) ) ), 'notes' => 'From [[c:123456]]', 'reference' => '' );
		$doc = array( 'line_items' => array( array( 'description' => 'Lamp for [[c:123456]]', 'quantity' => 2 ) ), 'notes' => "Edited\nFrom [[c:123456]]" );
		$this->assertSame( '', ZEST_Code_Gate::of_change( $doc, $row ) );
		$doc['line_items'][] = array( 'description' => 'Shelf for [[c:123456]]' );
		$this->assertStringContainsString( 'Nothing was saved', ZEST_Code_Gate::of_change( $doc, $row ) );
	}

	public function test_a_draft_with_a_code_in_it_is_not_sent(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-lead-email.php';
		foreach ( array( 'Hi [[c:123456]],' => true, 'Hi ⟦c:12⟧,' => true, "Hi Alex,\nyour lamp [c: brass]" => false ) as $words => $left ) {
			$this->assertSame( $left, ZL_Lead_Email::left_code( $words ), $words );
		}
	}
}
