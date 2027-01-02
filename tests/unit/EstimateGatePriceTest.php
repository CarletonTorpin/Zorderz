<?php
/**
 * New estimate for one person: a price beside a gate, and what opens one.
 *
 *   - "back gate 200 labor 65 an hour" is work with its prices, and nothing a customer's text shows as "[gate code sealed]";
 *   - a code is kept with the estimate, and is no line of it;
 *   - what a caller says about a gate goes back into the box of "Book a visit", so that it is kept with the visit.
 *
 * Each sentence goes the whole way in, as on a site: ZEST_Any_Words::gates(), then ZDZ_Sealed, then the reader.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class EstimateGatePriceTest extends TestCase {

	protected function setUp(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'home-start', 'private', 'privacy-view', 'plain-words', 'sealed' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		foreach ( array( 'poe-client', 'catalog', 'engine', 'dashboard', 'doc-renderer', 'sheet', 'usual', 'known-here', 'own-text' ) as $f ) {
			require_once $apps . 'estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array( ZDZ_Home_Start::SOLO => '1' );
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['wpdb'] );
	}

	/** The words as the reader gets them on a site. */
	private static function in( string $typed ): string {
		return ZDZ_Sealed::cut( ZEST_Any_Words::gates( $typed ) );
	}

	/** "Gate 200, 3 x Lamps 45 | Riley Reed" */
	private static function says( string $typed ): string {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		$r = ( new ZEST_Estimate_Engine( $ai ) )->parse( self::in( $typed ) )['estimate'];
		return implode( ', ', array_map( static function ( array $l ): string {
			return trim( ( 1.0 === (float) $l['quantity'] ? '' : $l['quantity'] . ' x ' ) . $l['description'] . ' ' . (float) $l['unit_price'] );
		}, $r['line_items'] ) ) . ' | ' . $r['customer']['name'];
	}

	public function test_a_number_beside_a_gate_is_a_price_where_it_looks_like_one(): void {
		foreach ( array(
			'Riley Reed back gate 200 labor 65 an hour' => 'Back gate 200, Labor (per hour) 65 | Riley Reed',
			'gate 200, latch 60'                        => 'Gate 200, Latch 60 | ',
			'gate 200 latch 60'                         => 'Gate 200, Latch 60 | ',
			'back gate 200'                             => 'Back gate 200 | ',
			'pool gate 150'                             => 'Pool gate 150 | ',
			'gate 1250'                                 => 'Gate 1250 | ',
			'gate 2400, latch 60'                       => 'Gate 2400, Latch 60 | ',
			'new gate 4,417 and 3 lamps 45 each'        => 'New gate 4417, 3 x Lamps 45 | ',
			'the gate would be 1,074'                   => 'The gate 1074 | ',
			"side gate 90\n3 lamps 45 each"             => 'Side gate 90, 3 x Lamps 45 | ',
			'new gate 90 8 lamps 45 each'               => 'New gate 90, 8 x Lamps 45 | ',
			'fix sink 90, back gate 45, 10% off'        => 'Fix sink 90, Back gate 45, Discount 10% -13.5 | ',
			'back gate 45, 50% down'                    => 'Back gate 45 | ',
			'replace the faucet $141 fix the garage door 1955' => 'Replace the faucet 141, Fix the garage door 1955 | ',
			'install a wood gate 1285 haul away 60'     => 'Install a wood gate 1285, Haul away 60 | ',
			'Riley Reed, gate 200'                      => 'Gate 200 | Riley Reed',
			'the gate is 200, the latch will be 60'     => 'The gate 200, The latch 60 | ',
			'200 for the gate and 60 for the latch'     => 'Gate 200, Latch 60 | ',
			'alarm 250'                                 => 'Alarm 250 | ',
			'fix the gate 200 and the lock 85'          => 'Fix the gate 200, The lock 85 | ',
			'front door 450, back door 380'             => 'Front door 450, Back door 380 | ',
			'garage door opener 350'                    => 'Garage door opener 350 | ',
			'fix gate 200 mike'                         => 'Fix gate 200 | Mike',
		) as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_a_code_stays_one_and_is_no_line_of_the_estimate(): void {
		foreach ( array(
			'fix sink 90, gate 4821'                            => 'Fix sink 90 | ',
			"fix sink 90\ngate code 4821"                       => 'Fix sink 90 | ',
			'Riley Reed 14 Elm St Fargo gate 4821 fix sink 90'  => 'Fix sink 90 | Riley Reed',
			'Riley Reed 14 Elm St Fargo fix sink 90 gate 4821'  => 'Fix sink 90 | Riley Reed',
			'fix sink 90 lockbox 2580'                          => 'Fix sink 90 | ',
			'lockbox 2580 fix sink 90'                          => 'Fix sink 90 | ',
			'fix sink 90, side gate 0420'                       => 'Fix sink 90 | ',
			'fix sink 90, call box 117'                         => 'Fix sink 90 | ',
			'fix sink 90, gate 48 21'                           => 'Fix sink 90 | ',
			'gate code 7731 fix sink 90, back gate 200'         => 'Fix sink 90, Back gate 200 | ',   // both in one breath
			'paint the garage 300, the gate code is 200'        => 'Paint the garage 300 | ',          // somebody speaks of a code
			'fix sink 90, enter 2500 at the gate'               => 'Fix sink 90 | ',
			'fix the gate 2581, fix sink 90'                    => 'Fix the gate 0, Fix sink 90 | ',   // what it costs is asked for
			'hang a new gate 4821'                              => 'Hang a new gate 0 | ',
		) as $typed => $is ) {
			$in = self::in( $typed );
			$this->assertStringContainsString( ' code sealed]', $in, $typed );
			$this->assertDoesNotMatchRegularExpression( '/4821|258\d|0420|117|7731|2500|(?<!\$)200/', $in, $typed );
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_it_is_said_whether_the_code_is_kept(): void {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		$say = static function ( string $typed ) use ( $ai ): string { return implode( ' ', ( new ZEST_Estimate_Engine( $ai ) )->parse( self::in( $typed ) )['warnings'] ); };
		$this->assertStringContainsString( 'The code you typed is kept with this estimate', $say( 'fix sink 90, gate 4821' ) );
		$this->assertStringNotContainsString( 'code', $say( 'fix sink 90, gate 200' ) );

		// a site that cannot lock a code away: it is cut out there too, so he has to hear that it is gone
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::CHECK_OPT ] = 'made with another key';
		ZDZ_Sealed::reset_state();
		$this->assertFalse( ZDZ_Sealed::can_keep() );
		$not = $say( 'fix sink 90, gate 4821' );
		$this->assertStringContainsString( 'was not kept', $not );
		$this->assertStringContainsString( 'Write it down.', $not );
		$this->assertStringNotContainsString( 'is kept with this estimate', $not );
	}

	/** No price stands in a customer's message, and "gate 220" in it opens one. */
	public function test_a_customers_message_has_codes_and_no_prices(): void {
		$this->assertStringContainsString( '[gate code sealed]', self::in( 'Hi, this is Riley at 14 Elm St, gate 220. My sink drips, can you come by? Thanks!' ) );
	}

	public function test_a_team_types_codes_for_its_crews(): void {
		$GLOBALS['zdz_test_options'] = array();
		$this->assertSame( 'gate 200, latch 60', ZEST_Any_Words::gates( 'gate 200, latch 60' ) );
	}

	/** Where money has another sign, it is no code either. */
	public function test_money_with_another_sign_is_no_code(): void {
		foreach ( array( "gate \u{20AC}200", "\u{20AC}200 for the gate", "\u{00A3}1450 for the front gate", "gate \u{00A3}1450", 'gate $1450' ) as $t ) {
			$this->assertSame( array(), ZDZ_Sealed::find( $t ), $t );
		}
		$this->assertCount( 1, ZDZ_Sealed::find( '1450 is the gate code' ) );
	}

	public function test_a_zip_code_is_no_code_of_a_gate(): void {
		foreach ( array( "14 Elm St Fargo ND 58102 gate won't close", "14 elm st fargo nd 58102 gate won't close", 'Duluth, MN 55802 gate sticks' ) as $t ) {
			$this->assertSame( array(), ZDZ_Sealed::find( $t ), $t );
		}
		foreach ( array( 'Fargo ND 58102 gate code 4821', 'Fargo, ND 58102, gate code 4821', "Fargo, ND 58102\nGate code is #4821", 'Fargo ND 58102 side gate 4821' ) as $t ) {
			$this->assertSame( array( '4821' ), array_map( static function ( array $h ) use ( $t ): string { return (string) preg_replace( '/\D/', '', substr( $t, $h[0], $h[1] ) ); }, ZDZ_Sealed::find( $t ) ), $t );
		}
		$this->assertCount( 1, ZDZ_Sealed::find( 'use 58102 for the gate' ) );
	}

	/** ZDZ_Sealed::apart(): the words, and what opens the gate. */
	public function test_the_words_and_the_code_come_apart(): void {
		foreach ( array(
			'Sink drips, gate code 4821'                  => array( 'Sink drips', array( 'gate code 4821' ) ),
			'Sink drips. The gate code is 4821'           => array( 'Sink drips.', array( 'gate code is 4821' ) ),
			'enter 4821 at the gate, back door sticks'    => array( 'back door sticks', array( 'enter 4821 at the gate' ) ),
			'4821 for the front gate, two shelves'        => array( 'two shelves', array( '4821 for the front gate' ) ),
			'gate code 4821 or 4822, sink'                => array( 'sink', array( 'gate code 4821 or 4822' ) ),
			'side gate code 4821, sink, lockbox 2580'     => array( 'sink', array( 'side gate code 4821', 'lockbox 2580' ) ),
			'sink drips and the gate code is 4821 and the dog is friendly' => array( 'sink drips, the dog is friendly', array( 'gate code is 4821' ) ),
			'The back gate does not close'                => array( 'The back gate does not close', array() ),
			'  two shelves, 45 each, '                    => array( '  two shelves, 45 each, ', array() ),
		) as $typed => $is ) {
			$this->assertSame( $is, ZDZ_Sealed::apart( $typed ), $typed );
		}
	}

	/** What a caller says about the gate goes back into the box, and nowhere else. */
	public function test_a_callers_code_goes_along_with_the_visit(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $sql ) { return $sql; }
			public function get_results() { return array(); }
			public function get_var() { return null; }
			public function get_col() { return array(); }
		};
		$GLOBALS['zdz_test_filters']['zest_parse_input'] = array( static function ( $t ) { return self::in( $t ); } );
		foreach ( array(
			'Pat Example 701 555 0123 22 Oak Ave Fargo sink drips gate code 4821' => 'Pat Example|Sink drips, Gate code 4821',
			'Riley Reed 701 555 0133, gate 220, sink drips'                       => 'Riley Reed|Sink drips, Gate 220',
			'701 555 0133 Riley, enter 4821 at the gate, back door sticks'        => 'Riley|Back door sticks, Enter 4821 at the gate',
			'Riley Reed 701 555 0133 back gate does not close'                    => 'Riley Reed|Back gate does not close',
		) as $typed => $is ) {
			$r = ZEST_Usual::read_person( $typed, 1 );
			$this->assertSame( $is, $r['person']['name'] . '|' . $r['what'], $typed );
		}
		$this->assertFalse( ZEST_Any_Words::$visit, 'the next estimate is one again' );
	}
}
