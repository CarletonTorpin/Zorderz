<?php
/**
 * May one line leave? Each rule of ZPREP_Reader_Line by itself, with the reason it gives: a line that one rule refuses must
 * be refused by that rule, so a rule that stops working is noticed though another would have caught the same line.
 *
 * Neutral words only; the made-up shop is the reader suites' own.
 *
 * @package Zorderz\Tests
 */

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once __DIR__ . '/support/prep-reader-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';

final class PrepReaderLineTest extends ZPrepAi_Case {

	protected function tearDown(): void {
		parent::tearDown();
		ZDZ_Business_Profile::flush();
	}

	/** [ code, word ] when the line is refused, or 'may leave'. */
	private static function verdict( string $line, bool $marks = false, bool $way_in = false, array $names = array(), array $own = array() ) {
		$rule = new ZPREP_Reader_Line( array_fill_keys( array_merge( $names, $own ), true ), array_fill_keys( $own, true ) );
		return $rule->may_leave( str_replace( '[x]', "\x02", $line ), $marks, $way_in ) ? 'may leave' : $rule->why();
	}

	private function assertVerdicts( array $rows ): void {
		$bad = array();
		foreach ( $rows as $line => $want ) {
			$args = is_array( $want ) && isset( $want['args'] ) ? $want['args'] : array();
			$want = is_array( $want ) && isset( $want['is'] ) ? $want['is'] : $want;
			$got  = self::verdict( (string) $line, ...$args );
			if ( $got !== $want ) {
				$bad[ $line ] = $got;
			}
		}
		$this->assertSame( array(), $bad );
	}

	public function test_shapes_that_never_leave(): void {
		$this->assertVerdicts( array(
			str_repeat( 'panel ', 400 )          => array( 'long', '' ),
			"2 panel 12 x 24\x07"                => array( 'character', '' ),
			'2 panel [x] 12 x 24'                => array( 'character', '' ),   // the cover's own mark, written in a note
			'2 panel 12 x 24 ✓'                  => array( 'character', '' ),
			'４５ panel'                           => array( 'character', '' ),
			'see [private 3] for 2 panel'        => array( 'code', '' ),
			'⟦e:abc⟧ 2 panel'                    => array( 'sign', '' ),
			'2 panel {12 x 24}'                  => array( 'sign', '' ),
			'2 panel at £4 each'                 => array( 'money', '' ),
			'panel.example.com 2'                => array( 'web', '' ),
			'2 panel 555-555-0177'               => array( 'phone', '' ),
			'2 panel, five five five one two'    => array( 'spelled', '' ),
			'garage 48 then 21'                  => array( 'halves', '' ),
			'nobody home before 3'               => array( 'where', '' ),
		) );
	}

	public function test_a_street_by_its_shape(): void {
		$this->assertVerdicts( array(
			'77 Post Row'                        => array( 'street', '' ),
			'482 high point dr, 2 panel'         => array( 'street', '' ),
			'452 high bay 2 panel'               => array( 'street', '' ),
			'45 South Bay'                       => array( 'street', '' ),
			'2 panel, Long Point'                => array( 'street', '' ),
			'at 45 panel'                        => array( 'street', '' ),
			'#45 panel'                          => array( 'street', '' ),
			'2 Small Square panel 12 x 24'        => 'may leave',
			'3 white square 12 x 12'             => 'may leave',
			'item #4: 2 panel 12 x 24'           => 'may leave',
			'2 Point panels'                     => 'may leave',
			'2 panel at 48 inches'               => 'may leave',
		) );
	}

	public function test_numbers_and_letters(): void {
		$this->assertVerdicts( array(
			'2 panel 12x24, 2nd row'             => 'may leave',
			'2 panel 45b'                        => array( 'glued', '45b' ),
			'panel 1450'                         => array( 'number', '' ),
			'2 panel, 2,4821'                    => array( 'number', '' ),
			'panel 12 x 24.555017792065'         => array( 'number', '' ),
			'see 48 21'                          => array( 'digits', '' ),
			'see 1 and 2 and 3 and 4'            => array( 'singles', '' ),
			'door is 48'                         => array( 'number', '' ),
			'2 panel 12 x 24, 48 by the side'    => array( 'is' => array( 'number', '' ), 'args' => array( false, true ) ),   // an entry code was covered on this line
			'row 3 is 90, row 4 is 75'         => 'may leave',
		) );
	}

	public function test_beside_a_covered_detail(): void {
		$with = static function ( $is ) { return array( 'is' => $is, 'args' => array( true ) ); };
		$this->assertVerdicts( array(
			'Spoke to [x], wants 2 more'         => $with( 'may leave' ),
			'[x] - 2 panel 12 x 24'              => $with( 'may leave' ),
			'2 panel 12 x 24 for [x]'            => $with( 'may leave' ),
			'[x] Brown, 2 panel'                 => $with( array( 'beside', '' ) ),
			'[x] and Brown 12 x 24'              => $with( array( 'beside', '' ) ),
			'wall [x] 12 x 24'                   => $with( array( 'beside', '' ) ),
			'1450 [x]'                           => $with( array( 'beside', '' ) ),
			'[x], 82'                            => $with( array( 'beside', '' ) ),
			'[x] 2nd floor'                      => $with( array( 'beside', '' ) ),
		) );
	}

	public function test_words(): void {
		$this->assertVerdicts( array(
			'2 gizmo 12 x 24'                    => array( 'unknown', 'gizmo' ),
			'2 panel, call first'                => array( 'private', 'call' ),
			'the panel price is about 45'        => array( 'private_number', 'price' ),
			'price 45 each'                      => array( 'amount', 'price' ),
			'2 panel for repair'                 => 'may leave',
			'AN WHITE 12 X 24'                   => array( 'article', 'AN' ),
			'2 panel and repair'                 => array( 'is' => 'may leave', 'args' => array( false, false, array( 'repair' ) ) ),        // an everyday word that is part of a name on the books
			'2 panel, Repair'                    => array( 'is' => array( 'books', 'Repair' ), 'args' => array( false, false, array( 'repair' ) ) ),
			'2 panel, repair '                   => array( 'is' => array( 'customer', 'repair' ), 'args' => array( false, false, array(), array( 'repair' ) ) ),
		) );
	}

	public function test_a_capital_must_be_explained(): void {
		$this->assertVerdicts( array(
			'Panel - White 12 x 24'              => 'may leave',
			'Change to Brown'                    => 'may leave',
			'Add 2 more, Total 14'               => 'may leave',
			'Will need 2 more'                   => array( 'capital', 'Will' ),
			'the panel Install later'            => array( 'capital', 'Install' ),
			'the Post job is Friday'             => array( 'capital', 'Post' ),
			'Brown garage, 2 panel 12 x 24'      => array( 'capital', 'Brown' ),
			'Main house, 2 panel 12 x 24'        => 'may leave',
			"Brown's panel is 12 x 24"           => array( 'capital', "Brown's" ),
			'Clay Brown 12 x 24'                 => array( 'capital', 'Clay' ),
			'see Brown about 2 panels'           => array( 'capital', 'Brown' ),
			'per She, all white'                 => array( 'capital', 'She' ),
			'white panel by the Reason'          => array( 'capital', 'Reason' ),
		) );
	}

	public function test_a_region_after_a_name(): void {
		$this->assertVerdicts( array( '2 White, OR' => array( 'region', 'OR' ), '2 white or black' => 'may leave' ) );
		$GLOBALS['zdz_test_options']['zdz_business_profile']               = array( 'contact' => array( 'address' => array( 'region' => 'NY' ) ) );
		$GLOBALS['zdz_test_options']['zprep_reader_words']['short_forms'] = array( 'ny' );
		ZDZ_Business_Profile::flush();
		ZPREP_Reader_Words::flush();
		$this->assertSame( 'NY', ZPREP_Reader_Words::region_code() );
		$this->assertVerdicts( array( '2 White NY' => array( 'region', 'NY' ), '2 NY bookcases 12 x 24' => 'may leave' ) );
	}
}
