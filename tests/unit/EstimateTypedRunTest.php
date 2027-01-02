<?php
/**
 * New estimate for one person: what somebody says to their phone in one breath (ZEST_Typed_Run), with whose it is and where in the
 * middle of it. Each thing comes out with its own price, and what is not sure is asked instead of counted.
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
final class EstimateTypedRunTest extends TestCase {

	protected function setUp(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		foreach ( array( 'home-start', 'private', 'privacy-view', 'plain-words' ) as $f ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		foreach ( array( 'poe-client', 'catalog', 'engine', 'dashboard', 'doc-renderer', 'sheet', 'usual', 'known-here', 'own-text' ) as $f ) {
			require_once $apps . 'estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array( ZDZ_Home_Start::SOLO => '1' );
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function parse( string $text ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'nothing is sent' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( $text );
	}

	/** "Gate 200, 3 x Doors 85": the lines as they come out; 0 is asked for. */
	private static function says( string $typed ): string {
		return implode( ', ', array_map( static function ( array $l ): string {
			return ( 1 == $l['quantity'] ? '' : $l['quantity'] . ' x ' ) . $l['description'] . ' ' . (float) $l['unit_price'];
		}, self::parse( $typed )['estimate']['line_items'] ) );
	}

	private function assertSays( array $all ): void {
		foreach ( $all as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_the_price_first(): void {
		$this->assertSays( array(
			'200 for the gate and 60 for the latch'         => 'Gate 200, Latch 60',
			'200 for the gate 60 for the latch'             => 'Gate 200, Latch 60',
			'$200 for the gate, $60 for the latch'          => 'Gate 200, Latch 60',
			'60 for the latch'                              => 'Latch 60',
			'200 for fixing the gate and 60 for the latch'  => 'Fixing the gate 200, Latch 60',
			'charge 200 for the gate and 60 for the latch'  => 'Gate 200, Latch 60',
			'200 for the gate paint the fence 90'           => 'Gate 200, Paint the fence 90',
			'200 for the gate 2 hinges 30 each'             => 'Gate 200, 2 x Hinges 30',
			'200 for the gate labor 3 hours at 35'          => 'Gate 200, 3 x Labor (per hour) 35',
			'200 for the gate mulch 3 yards at 45'          => 'Gate 200, 3 x Mulch (per yard) 45',
			'200 for TV mount 30 for the cable'             => 'TV mount 200, Cable 30',
			'200 for the window shade paint the hall 90'    => 'Window shade 200, Paint the hall 90',
			'255 for 3 doors and 60 for the latch'          => '3 x Doors 85, Latch 60',
			'120 for 2 hours'                               => '2 x Hours 60',
			'200 for labor 50 for parts'                    => 'Labor 200, Parts 50',
			// not a price: how many, and whose
			'12 parts 5 each new latch 45'                  => '12 x Parts 5, New latch 45',
			'hang 24 pictures 10 for each'                  => 'Hang 24 pictures 10 for each 0',
		) );
		$r = self::parse( '200 for Riley Reed' )['estimate'];
		$this->assertSame( array( 'Riley Reed', 200.0 ), array( $r['customer']['name'], (float) $r['line_items'][0]['unit_price'] ) );
	}

	public function test_something_beside_it(): void {
		$this->assertSays( array(
			'fix gate 200 and 45 for parts'                 => 'Fix gate 200, Parts 45',
			'fix gate 200 and $45 for parts'                => 'Fix gate 200, Parts 45',
			'fix gate 200 plus 45 in parts'                 => 'Fix gate 200, Parts 45',
			'fix gate 200 and 45 for parts paint fence 300' => 'Fix gate 200, Parts 45, Paint fence 300',
			'2 hours at 80 and 45 for parts'                => '2 x Hours 80, Parts 45',
			'fix gate 200 60 for the latch'                 => 'Fix gate 200, Latch 60',
			'fix gate for 200 and the latch for 60'         => 'Fix gate 200, The latch 60',
			'fix gate 200 then paint fence 300'             => 'Fix gate 200, Paint fence 300',
			'fix gate 200 and then 45 for parts'            => 'Fix gate 200, Parts 45',
			'fix the gate then paint it 200'                => 'Fix the gate then paint it 200',
			'TV mount 150 and 30 for the cable'             => 'TV mount 150, Cable 30',
			'the gate is 267 and 1959 for the shed'         => 'The gate 267, Shed 1959',   // no year
			'paint the hall 350 and 2000 for a new floor'   => 'Paint the hall 350, New floor 2000',
			'repair 1998 honda 450 and 2012 ford 300'       => 'Repair 1998 honda 450 and 2012 ford 300 0',   // a year: it is asked
		) );
	}

	public function test_so_many_of_a_measure_also_for_less_than_ten(): void {
		$this->assertSays( array(
			'paint fence 300 sq ft at 2.50 haul away old fence 120'      => '300 x Paint fence (per sq ft) 2.5, Haul away old fence 120',
			'pressure wash driveway 800 sq ft at .25 seal it 300'        => '800 x Pressure wash driveway (per sq ft) 0.25, Seal it 300',
			'paint 300 sq ft at 2.50 a square foot haul away 120'        => '300 x Paint (per sq ft) 2.5, Haul away 120',
			'clean gutters 238 square feet at 3 a square foot'           => '238 x Clean gutters (per sq ft) 3',
			'trim hedge 40 feet at 3 a foot mow lawn 45'                 => '40 x Trim hedge (per ft) 3, Mow lawn 45',
			'drive 30 miles at 0.70 fix pump 180'                        => '30 x Drive (per mile) 0.7, Fix pump 180',
			'30 miles at .70'                                            => '30 x Miles 0.7',
			'clean gutters 120 ft at 1.50 wash windows 12 at 8 each'     => '120 x Clean gutters (per ft) 1.5, 12 x Wash windows 8',
			'65 an hour for 3 hours of painting'                         => '3 x Painting (per hour) 65',
		) );
	}

	public function test_at_is_for_each_and_for_is_for_all(): void {
		$this->assertSays( array(
			'hang 3 doors at 85'                 => '3 x Hang doors 85',
			'3 doors at 85'                      => '3 x Doors 85',
			'hang 3 doors x 85'                  => '3 x Hang doors 85',
			'install 4 blinds at 20 fix door 60' => '4 x Install blinds 20, Fix door 60',
			'replace 4 outlets for 180'          => 'Replace 4 outlets 180',
			'3 doors for 255'                    => '3 x Doors 85',
			'3 lamps for 100'                    => '3 lamps 100',   // it does not come out even
			'hang 3 doors 85'                    => 'Hang 3 doors 85',
			'mow 2 lawns at 10 on Tuesday 90'    => 'Mow 2 lawns at 10 on Tuesday 90',
		) );
		$this->assertContains( 'The price is for each one, not for all of them: hang 3 doors at 85.', self::parse( 'hang 3 doors at 85' )['warnings'], 'and that is told' );
		$this->assertSame( array(), self::parse( 'hang 3 doors 85 each' )['warnings'] );
	}

	public function test_words_that_only_say_that_a_price_comes(): void {
		$this->assertSays( array(
			'gate is 200 and latch is 60'                                   => 'Gate 200, Latch 60',
			'the gate is 200 the latch is 60 and the hinge is 30'           => 'The gate 200, The latch 60, The hinge 30',
			'165 for a new hinge the gate costs 382'                        => 'New hinge 165, The gate 382',
			'fix the gate and the latch will be 260'                        => 'Fix the gate and the latch 260',
			'fix the gate, it will be 200'                                  => 'Fix the gate 200',
			'fix the gate it\'s $200'                                       => 'Fix the gate 200',
			'we\'re going to fix the gate for 200 and replace the latch for 45' => 'Fix the gate 200, Replace the latch 45',
			'I\'ll paint the hall 300'                                      => 'Paint the hall 300',
			'there are 3 doors to hang 255'                                 => 'There are 3 doors to hang 255',
			'the gate is 72 inches, fix it 200'                             => 'The gate is 72 inches 0, Fix it 200',
		) );
	}

	public function test_what_all_of_it_comes_to_is_no_thing_of_its_own(): void {
		foreach ( array( 'gate 200, latch 60, total 260', 'gate 200 latch 60 total is 260', 'gate 200, latch 60, $260 total', 'gate 200 and latch 60 for a total of 260', 'gate 200, latch 60 = 260', "gate 200\nlatch 60\ntotal: \$260" ) as $typed ) {
			$this->assertSame( 'Gate 200, Latch 60', self::says( $typed ), $typed );
			$this->assertSame( array(), self::parse( $typed )['warnings'], $typed );
		}
		$this->assertSays( array(
			'paint the hall, 2 coats, total 900' => 'Paint the hall - 2 coats 900',
			'hang 3 doors total 255'             => 'Hang 3 doors 255',
			'fix gate 200, tax 8%, total 216'    => 'Fix gate 200',
			'the total is 260'                   => ' 260',
		) );
		$this->assertSame( array( 'You typed a total of $270. The lines come to $260.' ), self::parse( 'gate 200, latch 60, total 270' )['warnings'] );
		$this->assertSame( array(), self::parse( 'fix gate 200, tax 8%, total 216' )['warnings'], 'the tax is in it' );
	}

	public function test_whose_it_is_and_where_in_the_middle_of_it(): void {
		foreach ( array(
			'Riley Reed 14 Elm Street Fargo fix the gate 200'                      => array( 'Fix the gate 200', 'Riley Reed', '14 Elm Street', 'Fargo' ),
			'riley reed 14 elm st fargo fix the gate 200'                          => array( 'Fix the gate 200', 'Riley Reed', '14 Elm St', 'Fargo' ),
			'fix the gate 200 riley reed 14 elm st'                                => array( 'Fix the gate 200', 'Riley Reed', '14 Elm St', '' ),
			'fix the gate 200 for riley'                                           => array( 'Fix the gate 200', 'Riley', '', '' ),
			'fix the gate at 14 Elm St Fargo 200'                                  => array( 'Fix the gate 200', '', '14 Elm St', 'Fargo' ),
			'fix the gate 200 half down for Riley Reed at 14 Elm St Fargo'         => array( 'Fix the gate 200', 'Riley Reed', '14 Elm St', 'Fargo' ),
			'52.50 for the back door Mrs. Reed at 14 Elm St, Fargo'                => array( 'Back door 52.5', 'Mrs. Reed', '14 Elm St', 'Fargo' ),
			'fix the gate $200, $100 down Mike Alvarez'                            => array( 'Fix the gate 200', 'Mike Alvarez', '', '' ),
			'hang 5 shelves x $63.50 and $101 in parts Jo, 14 Elm St Fargo'        => array( '5 x Hang shelves 63.5, Parts 101', 'Jo', '14 Elm St', 'Fargo' ),
			'riley reed 8 Birch Lane Minot wash windows 1572'                      => array( 'Wash windows 1572', 'Riley Reed', '8 Birch Lane', 'Minot' ),
			'Riley Reed. 14 Elm Street. Fargo. Fix the gate. $200. New latch. $45.' => array( 'Fix the gate 200, New latch 45', 'Riley Reed', '14 Elm Street', 'Fargo' ),
			'Okay so this is for Riley Reed at 14 Elm Street in Fargo and we\'re going to fix the gate for 200 and put in a new latch for 45' => array( 'Fix the gate 200, Put in a new latch 45', 'Riley Reed', '14 Elm Street', 'Fargo' ),
		) as $typed => $is ) {
			$who = self::parse( $typed )['estimate']['customer'];
			$this->assertSame( $is, array( self::says( $typed ), $who['name'], $who['street'], $who['city'] ), $typed );
		}
	}

	public function test_a_long_text_is_read_at_once(): void {
		$t = microtime( true );
		self::parse( str_repeat( 'fix the gate 200 and 60 for the latch the hinge is 30 then paint 300 sq ft at 2.50 ', 40 ) . 'total 12000' );
		self::parse( str_repeat( 'the gate and the latch or the hinge for the shed ', 120 ) . '200' );
		$this->assertLessThan( 4.0, microtime( true ) - $t );
	}
}
