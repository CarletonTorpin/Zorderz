<?php
/**
 * New estimate for one person: what work costs, said the way somebody in a hurry says it (ZEST_Typed_Sums): hours at a rate, so
 * many of a measure, what comes off, a deposit, and a tax without a number. A team's reading stays as it was.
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
final class EstimateTypedSumsTest extends TestCase {

	protected function setUp(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-home-start.php';
		foreach ( array( 'private', 'privacy-view', 'plain-words' ) as $f ) {   // the lists of names, as on a site
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-' . $f . '.php';
		}
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer', 'sheet', 'usual', 'known-here', 'own-text' ) as $f ) {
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
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( $text );
	}

	/** "3 x Labor (per hour) @ 65 = 195" */
	private static function says( string $text ): string {
		$r   = self::parse( $text );
		$sum = 0.0;
		$out = array();
		foreach ( $r['estimate']['line_items'] as $l ) {
			$out[] = $l['quantity'] . ' x ' . $l['description'] . ' @ ' . (float) $l['unit_price'];
			$sum  += $l['quantity'] * $l['unit_price'];
		}
		return implode( ', ', $out ) . ' = ' . round( $sum, 2 );
	}

	public function test_a_rate_and_how_many(): void {
		foreach ( array(
			'labor 3h x 65'                           => '3 x Labor (per hour) @ 65 = 195',
			'labor 3h x $65'                          => '3 x Labor (per hour) @ 65 = 195',
			'3 hours labor at $65/hr'                 => '3 x Labor (per hour) @ 65 = 195',
			'cleanup 2 hrs 50 an hour'                => '2 x Cleanup (per hour) @ 50 = 100',
			'labor 2.5 hrs @ 60 plus parts 18'        => '2.5 x Labor (per hour) @ 60, 1 x Parts @ 18 = 168',
			'3 hours at 65, parts 42.50'              => '3 x Hours @ 65, 1 x Parts @ 42.5 = 237.5',
			'2 days at 400'                           => '2 x Days @ 400 = 800',
			'paint fence 300 sq ft at 2.50'           => '300 x Paint fence (per sq ft) @ 2.5 = 750',
			'carpet install 200 sq ft @ $3.50/sq ft'  => '200 x Carpet install (per sq ft) @ 3.5 = 700',
			'trim 60 linear feet x 4.5'               => '60 x Trim (per linear ft) @ 4.5 = 270',
			'mulch 3 yards at 45'                     => '3 x Mulch (per yard) @ 45 = 135',
			'paint fence 300 sq ft at 450'            => '1 x Paint fence 300 sq ft @ 450 = 450',   // so much for a foot is the price of all of it
			'hang 3 doors, 85 a piece'                => '3 x Hang doors @ 85 = 255',
			'paint 3 rooms 250 a room'                => '3 x Paint rooms @ 250 = 750',
			'paint 3 rooms 250 per room, trim 60'     => '3 x Paint rooms @ 250, 1 x Trim @ 60 = 810',
			'monthly lawn 120/mo'                     => '1 x Monthly lawn @ 120 = 120',
			'weekly mowing 45/wk'                     => '1 x Weekly mowing @ 45 = 45',
			// what is no rate stays as it was
			'install door 36 inch'                    => '1 x Install door 36 inch @ 0 = 0',
			'seal 1200 sq ft 900'                     => '1 x Seal 1200 sq ft @ 900 = 900',
			'half day 250'                            => '1 x Half day @ 250 = 250',
		) as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	/** "45 a yard" says what one of them is: so many of them are paid, wherever the number of them stands. */
	public function test_a_price_that_says_what_one_of_them_is(): void {
		foreach ( array(
			'2 yards of gravel $45 a yard'             => '2 x Gravel (per yard) @ 45 = 90',
			'spread 3 yards mulch 55 a yard'           => '3 x Spread mulch (per yard) @ 55 = 165',
			'15 gallons paint 40 a gallon'             => '15 x Paint (per gallon) @ 40 = 600',
			'install 40 ft gutter $9 a foot'           => '40 x Install gutter (per ft) @ 9 = 360',
			'install 40 ft of gutter at 9 a foot'      => '40 x Install gutter (per ft) @ 9 = 360',
			'40 ft of 6 ft fence 12 a foot'            => '40 x 6 ft fence (per ft) @ 12 = 480',
			'40 ft gutter 9 a foot installed'          => '40 x Gutter installed (per ft) @ 9 = 360',
			'sand 300 sq ft floor $3 per sq ft'        => '300 x Sand floor (per sq ft) @ 3 = 900',
			'stain 200 sqft deck 2.50 per sqft'        => '200 x Stain deck (per sq ft) @ 2.5 = 500',
			'2 cu yd concrete 180 per cu yd'           => '2 x Concrete (per cubic yard) @ 180 = 360',
			'2 cubic yards of concrete 180 a cubic yard' => '2 x Concrete (per cubic yard) @ 180 = 360',
			'rent a lift for 2 days at 150 a day'      => '2 x Rent a lift (per day) @ 150 = 300',
			'2 loads of dirt 80 a load'                => '2 x Dirt (per load) @ 80 = 160',
			'2 sheets 4x8 drywall 15 a sheet'          => '2 x Sheets 4x8 drywall @ 15 = 30',
			'fix gate 200 and 2 yards of gravel 45 a yard' => '1 x Fix gate @ 200, 2 x Gravel (per yard) @ 45 = 290',
			'3 bags cement 9 a bag plus 2 yards gravel 45 a yard' => '3 x Cement (per bag) @ 9, 2 x Gravel (per yard) @ 45 = 117',
			'install 40 ft gutter $9 a foot haul brush 80' => '40 x Install gutter (per ft) @ 9, 1 x Haul brush @ 80 = 440',
			// the number of them behind the price, or a comma between
			'labor 65 an hour 3 hours'                 => '3 x Labor (per hour) @ 65 = 195',
			'labor $65/hr, 3 hrs, parts 40'            => '3 x Labor (per hour) @ 65, 1 x Parts @ 40 = 235',
			'labor 65 an hour, about 3 hours'          => '3 x Labor (per hour) @ 65 = 195',
			'65 an hour, 3 hours'                      => '3 x Hours @ 65 = 195',
			'3 hours, 65 an hour'                      => '3 x Hours @ 65 = 195',
			'3 hours at 65 an hour, parts 40'          => '3 x Hours @ 65, 1 x Parts @ 40 = 235',
			'fence $12 a foot, 40 feet'                => '40 x Fence (per ft) @ 12 = 480',
			'fix gate 200, fence, 40 ft, 12 a foot'    => '1 x Fix gate @ 200, 40 x Fence (per ft) @ 12 = 680',
			'crown molding, 133 linear ft, 7.50 a linear ft' => '133 x Crown molding (per linear ft) @ 7.5 = 997.5',
			'sand 7 bags at $18.50/bag plus topsoil, 11 yds, 43 per yard' => '7 x Sand (per bag) @ 18.5, 11 x Topsoil (per yard) @ 43 = 602.5',
			'dirt 3 loads at 139'                      => '3 x Dirt (per load) @ 139 = 417',
			'hang a door 70, trim 109 lf 14.50 per linear ft' => '1 x Hang a door @ 70, 109 x Trim (per linear ft) @ 14.5 = 1650.5',
			'concrete 2 cubic yards at 180'            => '2 x Concrete (per cubic yard) @ 180 = 360',
			'drive 30 miles at 120'                    => '1 x Drive 30 miles @ 120 = 120',
			// so little for so much can only be for one of them
			'pressure wash driveway 800 sq ft 0.25'    => '800 x Pressure wash driveway (per sq ft) @ 0.25 = 200',
			'seal driveway 800 sq ft 95'               => '1 x Seal driveway 800 sq ft @ 95 = 95',
			'hose 100 ft 25'                           => '1 x Hose 100 ft @ 25 = 25',
			'hang 8 ft shelf at 45'                    => '1 x Hang 8 ft shelf @ 45 = 45',
			'5 gallon bucket 38'                       => '1 x 5 gallon bucket @ 38 = 38',
		) as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
		$this->assertStringContainsString( 'The price is for each one, not for all of them', implode( ' ', self::parse( 'pressure wash driveway 800 sq ft 0.25' )['warnings'] ) );
	}

	/** And whose it is, where a name stands between the work and the measure. */
	public function test_a_name_before_the_measure_is_the_customer(): void {
		foreach ( array(
			'fix gate for Riley Reed 60 an hour'             => array( 'Riley Reed', '1 x Fix gate (per hour) @ 60 = 60' ),
			'install gutter for riley reed 40 ft 9 a foot'   => array( 'Riley Reed', '40 x Install gutter (per ft) @ 9 = 360' ),
			'paint fence for Bob and Sue 40 ft at 4 a foot'  => array( 'Bob and Sue', '40 x Paint fence (per ft) @ 4 = 160' ),
			'paint fence for Mrs. Adeyemi 300 sq ft at 2.50' => array( 'Mrs. Adeyemi', '300 x Paint fence (per sq ft) @ 2.5 = 750' ),
			'paint fence for Bob and Sue 200'                => array( 'Bob and Sue', '1 x Paint fence @ 200 = 200' ),
			'cabinets for Kitchen and Bath 200'              => array( '', '1 x Cabinets for Kitchen and Bath @ 200 = 200' ),
			'shelf for garage 8 ft 120'                      => array( '', '1 x Shelf for garage 8 ft @ 120 = 120' ),
		) as $typed => list( $who, $is ) ) {
			$this->assertSame( array( $who, $is ), array( self::parse( $typed )['estimate']['customer']['name'], self::says( $typed ) ), $typed );
		}
	}

	/** "labor 60/hr": nobody said how many hours. The line says so, and the page asks. */
	public function test_a_rate_without_a_number_of_them_is_asked_about(): void {
		foreach ( array(
			'labor 60/hr'                     => array( 'Labor (per hour)', 60.0, 'hours' ),
			'65 an hour'                      => array( 'Labor (per hour)', 65.0, 'hours' ),
			'65 an hour for painting'         => array( 'Painting (per hour)', 65.0, 'hours' ),
			'sand the floor $3 per sq ft'     => array( 'Sand the floor (per sq ft)', 3.0, 'square feet' ),
			'paint fence 4 a foot'            => array( 'Paint fence (per ft)', 4.0, 'feet' ),
			'trailer 50 a day'                => array( 'Trailer (per day)', 50.0, 'days' ),
			'40 a yard for mulch'             => array( 'Mulch (per yard)', 40.0, 'yards' ),
			'clean windows 8 a window'        => array( 'Clean windows', 8.0, 'windows' ),
			'paint rooms $200 a room'         => array( 'Paint rooms', 200.0, 'rooms' ),
			'labor 1 hour at 60'              => array( 'Labor (per hour)', 60.0, '' ),
			'mow lawn $40 a week'             => array( 'Mow lawn', 40.0, '' ),
			'fix gate 200'                    => array( 'Fix gate', 200.0, '' ),
		) as $typed => $is ) {
			$l = self::parse( $typed )['estimate']['line_items'];
			$this->assertCount( 1, $l, $typed );
			$this->assertSame( $is, array( $l[0]['description'], (float) $l[0]['unit_price'], $l[0]['how_many'] ?? '' ), $typed );
			$this->assertSame( 1.0, (float) $l[0]['quantity'], $typed );
		}
		$this->assertSame( array( 'hours', '' ), array_map( static function ( array $l ): string { return $l['how_many'] ?? ''; }, self::parse( 'labor 60/hr and parts 40' )['estimate']['line_items'] ) );
		$this->assertSame( array( '', 'linear feet', '' ), array_map( static function ( array $l ): string { return $l['how_many'] ?? ''; }, self::parse( 'fix gate 200, and trim $14 a linear ft, and haul brush 60' )['estimate']['line_items'] ) );
	}

	public function test_so_many_hours_are_written_as_they_are_said(): void {
		foreach ( array(
			array( 'Labor (per hour)', 3.0, 'Labor (3 hours)' ),
			array( 'Labor (per hour)', 1.0, 'Labor (1 hour)' ),
			array( 'Labor (per hour)', 2.5, 'Labor (2.5 hours)' ),
			array( 'Paint fence (per sq ft)', 300.0, 'Paint fence (300 sq ft)' ),
			array( 'Trim hedge (per linear ft)', 40.0, 'Trim hedge (40 linear ft)' ),
			array( 'Concrete (per cubic yard)', 2.0, 'Concrete (2 cubic yards)' ),
			array( 'Doors', 3.0, '' ),
			array( 'Cleaning (per visit)', 3.0, '' ),
			array( 'Labor (per hour)', 0.0, '' ),
		) as list( $what, $many, $is ) ) {
			$this->assertSame( $is, ZEST_Typed_Sums::measured( $what, $many ), "$what, $many" );
		}
	}

	public function test_what_comes_off_comes_off(): void {
		foreach ( array(
			'Fix the gate 200, discount 20'       => '1 x Fix the gate @ 200, 1 x Discount @ -20 = 180',
			'Fix fence 200 minus $20'             => '1 x Fix fence @ 200, 1 x Discount @ -20 = 180',
			'Fix fence $200 less 10%'             => '1 x Fix fence @ 200, 1 x Discount 10% @ -20 = 180',
			'install 2 fans 95 a piece, less 15'  => '2 x Install fans @ 95, 1 x Discount @ -15 = 175',
			'fix door 80, 5 off'                  => '1 x Fix door @ 80, 1 x Discount @ -5 = 75',
			'fix sink 90, senior discount $10'    => '1 x Fix sink @ 90, 1 x Senior discount @ -10 = 80',
			"3h x 65\nparts 20\nless 10%"         => '3 x Hours @ 65, 1 x Parts @ 20, 1 x Discount 10% @ -21.5 = 193.5',
			'credit 20, fix sink 90'              => '1 x Discount @ -20, 1 x Fix sink @ 90 = 70',
			// words that have "off" in them and are work
			'shut-off valve 45'                   => '1 x Shut-off valve @ 45 = 45',
			'turn off water and fix pipe 120'     => '1 x Turn off water and fix pipe @ 120 = 120',
		) as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
		$r = self::parse( 'fix fence, paint gate 100, 10% off' );
		$this->assertSame( array( 0.0, 100.0 ), array_map( 'floatval', array_column( $r['estimate']['line_items'], 'unit_price' ) ), 'nothing comes off a sum that is not known yet' );
		$this->assertSame( array( '10% off' ), array_column( $r['rejected'], 'text' ) );
		$this->assertSame( '1 x Fix gate @ 200, 1 x Discount @ -20 = 180', self::says( ZEST_Any_Words::gates( 'Fix gate 200 minus $20' ) ), 'and the gate keeps its price beside it' );
	}

	public function test_what_is_said_to_a_phone_without_a_comma(): void {
		foreach ( array(
			'fix fence $200 paint gate $90'                        => '1 x Fix fence @ 200, 1 x Paint gate @ 90 = 290',
			'fix fence 200 paint gate 90'                          => '1 x Fix fence @ 200, 1 x Paint gate @ 90 = 290',
			'fix sink 90 replace 2 faucets 180 each'               => '1 x Fix sink @ 90, 2 x Replace faucets @ 180 = 450',
			'2 lamps 95 each 1 door 350'                           => '2 x Lamps @ 95, 1 x Door @ 350 = 540',
			'replace toilet 250 faucet 90 trap 30'                 => '1 x Replace toilet @ 250, 1 x Faucet @ 90, 1 x Trap @ 30 = 370',
			'labor 3 hours at 65 parts 42.50'                      => '3 x Labor (per hour) @ 65, 1 x Parts @ 42.5 = 237.5',
			'replace 2 faucets 180 each labor 2h at 65 disposal 40' => '2 x Replace faucets @ 180, 2 x Labor (per hour) @ 65, 1 x Disposal @ 40 = 530',
			'paint house 2000 gutters 90'                          => '1 x Paint house @ 2000, 1 x Gutters @ 90 = 2090',
			'groom dog 60 nails 15'                                => '1 x Groom dog @ 60, 1 x Nails @ 15 = 75',
			'fix fence 200 paint gate 90 less 20'                  => '1 x Fix fence @ 200, 1 x Paint gate @ 90, 1 x Discount @ -20 = 270',
			'fix fence 200 paint gate 90 10% off'                  => '1 x Fix fence @ 200, 1 x Paint gate @ 90, 1 x Discount 10% @ -29 = 261',
			'fix fence 200 paint gate 90 plus tax'                 => '1 x Fix fence @ 200, 1 x Paint gate @ 90 = 290',
			'fix fence 200 paint gate 90 half down'                => '1 x Fix fence @ 200, 1 x Paint gate @ 90 = 290',
			'200 labor 50 parts'                                   => '1 x Labor @ 200, 1 x Parts @ 50 = 250',
			'200 labor, 50 parts'                                  => '1 x Labor @ 200, 1 x Parts @ 50 = 250',
			'12 parts 5 each'                                      => '12 x Parts @ 5 = 60',
			// a year, a size, and how many are no price
			'repair 2008 ford van 300'                             => '1 x Repair 2008 ford van @ 300 = 300',
			'detail 2015 honda 150 wash truck 40'                  => '1 x Detail 2015 honda @ 150, 1 x Wash truck @ 40 = 190',
			'hang 24 pictures 10 each'                             => '24 x Hang pictures @ 10 = 240',
			'replace fence 40 pickets 200'                         => '1 x Replace fence 40 pickets @ 200 = 200',
			'install water heater 50 gallon 1400'                  => '1 x Install water heater 50 gallon @ 1400 = 1400',
			'paint fence 6 x 80 300'                               => '1 x Paint fence 6 x 80 @ 300 = 300',
			'paint 100 year old door 250'                          => '1 x Paint 100 year old door @ 250 = 250',
			'paint kitchen 2 coats 450'                            => '1 x Paint kitchen 2 coats @ 450 = 450',
			'clean 3000 sq ft warehouse 600'                       => '1 x Clean 3000 sq ft warehouse @ 600 = 600',
		) as $typed => $is ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
		$r = self::parse( 'Riley Reed 701 555 0133 2 lamps 95 each 1 door 350 half down' );
		$this->assertSame( array( 'Riley Reed', '701 555 0133', 'Deposit: $270, due when you approve this estimate. Balance due upon completion.' ), array( $r['estimate']['customer']['name'], $r['estimate']['customer']['phone'], $r['estimate']['notes'] ) );
	}

	public function test_a_deposit_is_a_sentence_and_no_line(): void {
		foreach ( array(
			'deck repair 400, 100 down'                         => array( '1 x Deck repair @ 400 = 400', '$100' ),
			'deck repair 400, deposit $100'                     => array( '1 x Deck repair @ 400 = 400', '$100' ),
			'deposit 100 for deck repair 400'                   => array( '1 x Deck repair @ 400 = 400', '$100' ),
			'build deck 2400, 50% deposit, rest on completion'  => array( '1 x Build deck @ 2400 = 2400', '$1,200' ),
			'fix fence 200, half up front'                      => array( '1 x Fix fence @ 200 = 200', '$100' ),
			'fix fence 200, $50 down plus tax'                  => array( '1 x Fix fence @ 200 = 200', '$50' ),
			'fix fence, half down'                              => array( '1 x Fix fence @ 0 = 0', '50%' ),   // of a price nobody knows yet
		) as $typed => list( $lines, $of ) ) {
			$this->assertSame( $lines, self::says( $typed ), $typed );
			$this->assertSame( "Deposit: $of, due when you approve this estimate. Balance due upon completion.", self::parse( $typed )['estimate']['notes'], $typed );
		}
		foreach ( array( 'take down the old shed 300', 'lay down carpet 400', 'Website 1500 down 500', 'fix half door 80' ) as $typed ) {
			$this->assertSame( '', self::parse( $typed )['estimate']['notes'], $typed );
		}
	}

	public function test_a_deposit_stays_within_the_limit_of_the_place(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Deposit_Limit::HOUSE_OPT ] = array( 'percent' => 10, 'fixed_cents' => 100000 );
		$at = static function ( array $d, int $cents, string $region ): array { return array_values( ZEST_Deposit_Limit::typed( $d, $cents, $region ) ); };
		$say = static function ( string $much ): string { return "Deposit: $much, due when you approve this estimate. Balance due upon completion."; };
		$this->assertSame( array( $say( '$40' ), '$100' ), $at( array( 'amount' => 100.0 ), 40000, 'XX' ), 'and what was typed is told' );
		$this->assertSame( array( $say( '$30' ), '' ), $at( array( 'amount' => 30.0 ), 40000, 'XX' ) );
		$this->assertSame( array( $say( '$1,000' ), '$15,000' ), $at( array( 'percent' => 50.0 ), 3000000, 'XX' ) );
		$this->assertSame( array( $say( '$100' ), '' ), $at( array( 'amount' => 100.0 ), 40000, '' ), 'nobody knows where: it is theirs to say' );
	}

	public function test_a_tax_without_a_number_is_asked_for(): void {
		$r = self::parse( 'paint the hall $300 plus tax' );
		$this->assertSame( array( '1 x Paint the hall @ 300 = 300', array( 'name' => 'Sales tax', 'percent' => 0.0 ) ), array( self::says( 'paint the hall $300 plus tax' ), $r['tax_typed'] ) );
		$this->assertSame( 8.0, self::parse( 'paint the hall $300, tax 8%' )['tax_typed']['percent'] );
		$this->assertArrayNotHasKey( 'tax_typed', self::parse( 'paint the hall 300' ) );
	}

	public function test_a_number_between_a_name_and_the_work(): void {
		foreach ( array( 'Lee Example 701 555 0188 fix the sink 90', 'lee example 701 555 0188 fix the sink 90', 'Lee Example 701 555 0188 fix the sink $90', 'fix the sink 90 lee example 701 555 0188' ) as $typed ) {
			$r = self::parse( $typed );
			$this->assertSame( array( '1 x Fix the sink @ 90 = 90', 'Lee Example', '701 555 0188' ), array( self::says( $typed ), $r['estimate']['customer']['name'], $r['estimate']['customer']['phone'] ), $typed );
		}
	}

	public function test_a_team_reads_as_before(): void {
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Home_Start::SOLO ] );
		$r = self::parse( 'paint fence $300, 10% off' );
		$this->assertSame( array( 'Paint fence' ), array_column( $r['estimate']['line_items'], 'description' ) );
		$this->assertSame( array( '10% off' ), array_column( $r['rejected'], 'text' ), 'money that comes off is asked about first' );
	}
}
