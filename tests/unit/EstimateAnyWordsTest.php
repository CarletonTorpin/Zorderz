<?php
/**
 * New estimate for one person: whatever somebody in a hurry types comes to something to look at (ZEST_Any_Words and what the
 * engine makes of it), a team's reading stays as it was, and what earlier estimates and jobs say fills in the next ones
 * (ZEST_Usual, ZJOB_Usual).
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
final class EstimateAnyWordsTest extends TestCase {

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
		require_once $apps . 'jobs/includes/class-zjob-usual.php';
		$GLOBALS['zdz_test_options'] = array( ZDZ_Home_Start::SOLO => '1' );
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	private static function parse( string $text, array $context = array() ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( $text, $context );
	}

	/** "1 x Fix fence @ 200 | Mike / 701-555-0133" */
	private static function says( string $text ): string {
		$r = self::parse( $text );
		return implode( ', ', array_map( static function ( $l ) { return $l['quantity'] . ' x ' . $l['description'] . ' @ ' . (float) $l['unit_price']; }, $r['estimate']['line_items'] ?? array( array( 'quantity' => 'WALL', 'description' => $r['error'], 'unit_price' => 0 ) ) ) )
			. ' | ' . implode( ' / ', array_filter( $r['estimate']['customer'] ?? array(), 'strlen' ) );
	}

	public static function typed(): array {
		return array(
			// the price
			array( 'fix fence 200', '1 x Fix fence @ 200 | ' ),
			array( 'Fix Fence 200', '1 x Fix Fence @ 200 | ' ),
			array( 'Fix Fence, $200', '1 x Fix Fence @ 200 | ' ),
			array( 'fix fence 200 dollars', '1 x Fix fence @ 200 | ' ),
			array( "fix fence\n200", '1 x Fix fence @ 200 | ' ),
			array( 'fix the stairs 1,200', '1 x Fix the stairs @ 1200 | ' ),
			array( '$200 fix the fence for Mike', '1 x Fix the fence @ 200 | Mike' ),
			array( 'TV mount 150, 2 shelves 45', '1 x TV mount @ 150, 2 x Shelves @ 45 | ' ),
			array( 'fix fence and paint gate $300', '1 x Fix fence and paint gate @ 300 | ' ),
			array( '3 shelves $100 total', '1 x 3 shelves @ 100 | ' ),
			array( '$95', '1 x  @ 95 | ' ),
			array( 'replace toilet 250 and faucet 90', '1 x Replace toilet @ 250, 1 x Faucet @ 90 | ' ),
			array( 'toilet 250 + faucet 90 + trap 30', '1 x Toilet @ 250, 1 x Faucet @ 90, 1 x Trap @ 30 | ' ),
			array( 'clean room 12 and room 14', '1 x Clean room 12 and room 14 @ 0 | ' ),
			array( '10 windows 15 each, 4 shutters 8 each', '10 x Windows @ 15, 4 x Shutters @ 8 | ' ),
			array( '200', '1 x  @ 200 | ' ),
			array( 'Fix fence 200 and paint it', '1 x Fix fence and paint it @ 200 | ' ),
			array( 'Website 1500 down 500', '1 x Website 1500 down 500 @ 0 | ' ),
			array( 'seal 1200 sq ft 900', '1 x Seal 1200 sq ft @ 900 | ' ),
			array( '6 hooks 75 each + tune piano 35.50', '6 x Hooks @ 75, 1 x Tune piano @ 35.5 | ' ),
			array( 'mow lawn 45 and haircut, 35 for Mike', '1 x Mow lawn @ 45, 1 x Haircut @ 35 | Mike' ),
			array( 'mow and edge 150 and haul 50', '1 x Mow and edge @ 150, 1 x Haul @ 50 | ' ),
			array( 'tune piano 75 dollars. hem pants 1200', '1 x Tune piano @ 75, 1 x Hem pants @ 1200 | ' ),
			array( '200 fix fence', '1 x Fix fence @ 200 | ' ),
			array( 'Snow removal 60/visit', '1 x Snow removal @ 60 | ' ),
			// a number that is no price
			array( 'room 204', '1 x Room 204 @ 0 | ' ),
			array( 'hooks 4', '1 x Hooks 4 @ 0 | ' ),
			array( 'fix fence by June 15', '1 x Fix fence by June 15 @ 0 | ' ),
			array( 'come at 10', '1 x Come at 10 @ 0 | ' ),
			array( 'install door 36 inch', '1 x Install door 36 inch @ 0 | ' ),
			array( 'materials $40-60', '1 x Materials $40-60 @ 0 | ' ),
			array( 'clean unit 204', '1 x Clean unit 204 @ 0 | ' ),
			array( 'paint room 12 300', '1 x Paint room 12 @ 300 | ' ),
			array( 'fix the sink in room 204', '1 x Fix the sink in room 204 @ 0 | ' ),
			array( 'replace faucet model 900', '1 x Replace faucet model 900 @ 0 | ' ),
			// what can have a number, and has a price here
			array( 'clean house 120, mop floor 40', '1 x Clean house @ 120, 1 x Mop floor @ 40 | ' ),
			array( 'paint the living room 300', '1 x Paint the living room @ 300 | ' ),
			array( 'mow lot 80', '1 x Mow lot @ 80 | ' ),
			array( 'clean unit 200', '1 x Clean unit @ 200 | ' ),
			array( 'new roof for the house 9500', '1 x New roof for the house @ 9500 | ' ),
			array( 'clean house 120 each week', '1 x Clean house every week @ 120 | ' ),
			array( 'mow lawn 45 every 2 weeks', '1 x Mow lawn every 2 weeks @ 45 | ' ),
			array( 'fix fence 200 on Monday', '1 x Fix fence on Monday @ 200 | ' ),
			// whose it is, right before the work
			array( 'Riley Reed fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed' ),
			array( 'riley reed fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed' ),
			array( 'Riley fix the fence 200', '1 x Fix the fence @ 200 | Riley' ),
			array( 'Mrs. Reed fix the fence 200', '1 x Fix the fence @ 200 | Mrs. Reed' ),
			array( 'Mary Ann Alvarez clean gutters 90', '1 x Clean gutters @ 90 | Mary Ann Alvarez' ),
			array( 'Riley Reed fence repair 200', '1 x Fence repair @ 200 | Riley Reed' ),
			array( 'Riley Reed 2 lamps 95 each', '2 x Lamps @ 95 | Riley Reed' ),
			array( 'Riley Reed wants a new fence 200', '1 x New fence @ 200 | Riley Reed' ),
			array( 'estimate for Riley Reed fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed' ),
			array( 'customer is Riley Reed, fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed' ),
			array( 'new estimate for Riley Reed 701 555 0133 fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed / 701 555 0133' ),
			// and things that some people are called too
			array( 'art hang 50', '1 x Art hang @ 50 | ' ),
			array( 'Ivy trim 80', '1 x Ivy trim @ 80 | ' ),
			array( 'April clean up 90', '1 x April clean up @ 90 | ' ),
			array( 'Deep clean 200', '1 x Deep clean @ 200 | ' ),
			array( 'Garage Door fix 250', '1 x Garage Door fix @ 250 | ' ),
			array( 'Rose bush trim 50', '1 x Rose bush trim @ 50 | ' ),
			array( 'Will paint the hall 300', '1 x Will paint the hall @ 300 | ' ),
			// an email address beside the work
			array( 'Riley Reed riley@example.com fix the fence 200', '1 x Fix the fence @ 200 | Riley Reed / riley@example.com' ),
			array( 'fix the fence 200 Riley Reed riley@example.com', '1 x Fix the fence @ 200 | Riley Reed / riley@example.com' ),
			array( 'email riley@example.com fix the fence 200', '1 x Fix the fence @ 200 | riley@example.com' ),
			array( 'fix the fence 200, call him at 701 555 0133', '1 x Fix the fence @ 200 | 701 555 0133' ),
			// whose it is
			array( 'Mike 7015550133 fix fence $200', '1 x Fix fence @ 200 | Mike / 701-555-0133' ),
			array( '2 lamps for Riley at 14 Elm St $95 each', '2 x Lamps @ 95 | Riley / 14 Elm St' ),
			array( 'Replace 2 lamps for Riley at 14 Elm St, $95 each. 701 555 0133', '2 x Replace lamps @ 95 | Riley / 701 555 0133 / 14 Elm St' ),
			array( '12 x 14 deck stain 850 Bob 701-555-0133', '1 x 12 x 14 deck stain @ 850 | Bob / 701-555-0133' ),
			array( 'Mow lawn 45 for Mrs. Lee', '1 x Mow lawn @ 45 | Mrs. Lee' ),
			array( 'shelf 45, riley reed 701 555 0133', '1 x Shelf @ 45 | Riley Reed / 701 555 0133' ),
			array( 'tv mount 150, tv@example.com', '1 x TV mount @ 150 | tv@example.com' ),
			array( "fix gate\nshelf 45", '1 x Fix gate @ 0, 1 x Shelf @ 45 | ' ),
			array( "back porch light out\nshelf 45", '1 x Back porch light out @ 0, 1 x Shelf @ 45 | ' ),
			array( "riley reed\nshelf 45", '1 x Shelf @ 45 | Riley Reed' ),
			array( 'deep clean 3 bed 2 bath 320 - Kim 7015550133', '1 x Deep clean 3 bed 2 bath @ 320 | Kim / 701-555-0133' ),
			array( 'Paint the hall, 2 coats, $1,450 total. Jamie Poe 701.555.0188 jamie@example.com', '1 x Paint the hall - 2 coats @ 1450 | Jamie Poe / jamie@example.com / 701.555.0188' ),
			array( '(701) 555-0144 - Jo - replace lock 95', '1 x Replace lock @ 95 | Jo / (701) 555-0144' ),
			array( 'cake 3 tier 250 pickup saturday, 701 555 0144', '1 x Cake 3 tier 250 pickup saturday @ 0 | 701 555 0144' ),
			array( 'Fence. 200.', '1 x Fence @ 200 | ' ),
			array( "mow lawn 45\nsam\n7015550133", '1 x Mow lawn @ 45 | Sam / 701-555-0133' ),
			array( 'mike 555-0133 fix sink 90', '1 x Fix sink @ 90 | Mike / 555-0133' ),
			array( 'Quote for Pat Example: repaint bedroom 450, trim 120', '1 x Repaint bedroom @ 450, 1 x Trim @ 120 | Pat Example' ),
			array( 'Pat Example wants a new fence 1800', '1 x New fence @ 1800 | Pat Example' ),
			array( 'Morgan Example, fix fence', '1 x Fix fence @ 0 | Morgan Example' ),
			array( 'lights for Christmas 300', '1 x Lights for Christmas @ 300 | ' ),
			array( 'fence repair 200 dollars mike@example.com', '1 x Fence repair @ 200 | mike@example.com' ),
			// what a customer wrote
			array( 'hi can you come fix my fence thanks mike 7015550133', '1 x Fix the fence @ 0 | Mike / 701-555-0133' ),
			array( 'Hi Sam, my back door lock is broken, can you fix it this week? Thanks, Riley 701-555-0133', '1 x Back door lock is broken @ 0 | Riley / 701-555-0133' ),
			array( 'Hello, this is Avery Example. I need 3 light switches replaced. avery@example.com', '3 x Light switches replaced @ 0 | Avery Example / avery@example.com' ),
			array( "Hey Sam it's Pat from Oak St. We need the gutters cleaned. Call me 701-555-0122", '1 x Gutters cleaned @ 0 | Pat / 701-555-0122' ),
			array( 'Could you give me a price on 12 window shades? - Lee', '12 x Window shades @ 0 | Lee' ),
			array( 'how much for a new gate?', '1 x New gate @ 0 | ' ),
			// next to nothing
			array( 'shelves', '1 x Shelves @ 0 | ' ),
			array( 'mike@example.com', '1 x  @ 0 | mike@example.com' ),
			array( '?', '1 x  @ 0 | ' ),
		);
	}

	public function test_whatever_is_typed_comes_to_something_to_look_at(): void {
		foreach ( self::typed() as list( $typed, $is ) ) {
			$this->assertSame( $is, self::says( $typed ), $typed );
		}
	}

	public function test_what_was_read_well_before_reads_the_same(): void {
		$this->assertSame( '1 x TV mount @ 150, 2 x Shelves @ 45 | Pat Example / pat@example.com', self::says( 'TV mount $150, 2 shelves $45, Pat Example, pat@example.com' ) );
		$this->assertSame( '1 x Bathroom remodel @ 4500, 1 x Demo @ 800 | Jen Park / jen@example.com / 22 Oak Lane / Fargo / ND / 58102', self::says( 'Bathroom remodel 4500, demo 800, Jen Park, jen@example.com, 22 Oak Lane, Fargo, ND 58102' ) );
	}

	public function test_what_was_taken_for_a_price_is_said_and_money_off_is_never_a_charge(): void {
		$this->assertSame( array( array(), array(), array( 'The number at the end is read as the price: clean unit 200.' ) ), array( self::parse( 'fix fence 200' )['warnings'], self::parse( 'replace 2 faucets 180 each' )['warnings'], self::parse( 'clean unit 200' )['warnings'] ), 'only where there is something to wonder about' );
		$this->assertSame( array(), self::parse( 'fix fence $200' )['warnings'], 'nothing to say about what is plain' );
		foreach ( array( '$20 off' => array( 'Discount' ), 'fix fence $200, $20 off' => array( 'Fix fence', 'Discount' ) ) as $typed => $lines ) {
			$r = self::parse( $typed );
			$this->assertSame( $lines, array_column( $r['estimate']['line_items'], 'description' ), $typed );
			$this->assertSame( -20.0, end( $r['estimate']['line_items'] )['unit_price'], $typed . ': it comes off, and is never charged' );
			$this->assertSame( array(), $r['rejected'], $typed );
		}
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Home_Start::SOLO ] );
		$this->assertSame( array( -20.0 ), array_column( self::parse( 'fix fence $200, $20 off' )['rejected'], 'unit_price' ), 'a team is asked first, as before' );
	}

	public function test_a_word_that_may_be_a_name_is_asked_about_and_work_is_work(): void {
		$r = self::parse( 'fix fence $200, zarnok' );
		$this->assertSame( array( array( 'zarnok', true ) ), array_map( static function ( $x ) { return array( $x['text'], $x['maybe_name'] ?? false ); }, $r['rejected'] ), 'no list has it, and no capital letter says it' );
		$this->assertSame( array( 'Mike', array() ), array( self::parse( 'fix fence $200, mike' )['estimate']['customer']['name'], self::parse( 'fix fence $200, mike' )['rejected'] ), 'nothing else is called so' );
		$this->assertSame( array( 'Fix fence', 'Clean gutters' ), array_column( self::parse( 'fix fence $200, clean gutters' )['estimate']['line_items'], 'description' ), 'it is on the estimate, and its price is asked for there' );
		$this->assertTrue( self::parse( 'mike' )['estimate']['line_items'][0]['maybe_name'] );
		$this->assertArrayNotHasKey( 'maybe_name', self::parse( 'fence repair' )['estimate']['line_items'][0] );
	}

	public function test_a_tax_is_no_line(): void {
		foreach ( array( 'fix fence $200, tax 8%' => array( 'Sales tax', 8.0 ), 'fix fence $200 plus 8.25% sales tax' => array( 'Sales tax', 8.25 ), 'fix fence $200 + VAT 19%' => array( 'VAT', 19.0 ) ) as $typed => $tax ) {
			$r = self::parse( $typed );
			$this->assertSame( array( array( 'Fix fence', 200.0 ) ), array_map( static function ( $l ) { return array( $l['description'], (float) $l['unit_price'] ); }, $r['estimate']['line_items'] ), $typed );
			$this->assertSame( $tax, array_values( $r['tax_typed'] ), $typed );
		}
		$this->assertArrayNotHasKey( 'tax_typed', self::parse( 'rebate 50% off the tax form' ) );
	}

	public function test_a_customers_own_words_are_not_kept_as_what_the_business_sells(): void {
		$this->assertTrue( self::parse( 'hi can you come fix my fence thanks mike 7015550133' )['estimate']['line_items'][0]['said'] );
		$this->assertArrayNotHasKey( 'said', self::parse( 'fix fence 200' )['estimate']['line_items'][0] );
	}

	public function test_what_is_included_is_no_forgotten_price_for_one_person(): void {
		$lines = array( array( 'description' => 'Fix fence', 'unit_price' => 200 ), array( 'description' => 'Haul away', 'unit_price' => 0, 'included' => true ) );
		$this->assertTrue( ZEST_Dashboard::assess_zero_total( $lines, 7 )['allow'] );
		unset( $lines[1]['included'] );
		$this->assertFalse( ZEST_Dashboard::assess_zero_total( $lines, 7 )['allow'] );
		$lines[1]['included'] = true;
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Home_Start::SOLO ] );
		$this->assertFalse( ZEST_Dashboard::assess_zero_total( $lines, 7 )['allow'], 'a team has its own rule for it' );
	}

	public function test_a_price_behind_work_on_a_gate_is_no_gate_code(): void {
		foreach ( array(
			'fix the back gate 200'                    => 'fix the back gate $200',
			'fix the gate, 250, mow lawn 45'           => 'fix the gate, $250, mow lawn $45',
			'replace door lock 95 and hem pants 1200'  => 'replace door lock $95 and hem pants $1200',
			"install keypad 150\nsam 701-555-0133"     => "install keypad \$150\nsam 701-555-0133",
			'gate 4520'                                => 'gate 4520',
			'mow lawn 45, side gate 4520'              => 'mow lawn $45, side gate 4520',
			'fix the gate 4521'                        => 'fix the gate 4521',
			'fix the gate 0450'                        => 'fix the gate 0450',
			'fix the lamp, gate code is 2250'          => 'fix the lamp, gate code is 2250',
			'replace lock at unit 250'                 => 'replace lock at unit 250',
			'fix fence 200'                            => 'fix fence 200',
		) as $typed => $is ) {
			$this->assertSame( $is, ZEST_Any_Words::gates( $typed ), $typed );
		}
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Home_Start::SOLO ] );
		$this->assertSame( 'fix the back gate 200', ZEST_Any_Words::gates( 'fix the back gate 200' ), 'a team types codes for its crews' );
	}

	public function test_a_team_and_measurements_are_read_as_before(): void {
		$this->assertSame( array( false, true ), array( self::parse( 'fix fence 200', array( 'measure' => true ) )['ok'], self::parse( 'fix fence 200' )['ok'] ) );
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Home_Start::SOLO ] );
		$this->assertSame( '"fix fence 200": If 200 is the price, type it as $200.', self::parse( 'fix fence 200' )['error'] );
		$this->assertSame( 'Read without Ai. Check the quantities and the prices.', self::parse( 'fix fence $200' )['warnings'][0] );
	}

	/* ------------------------------------------------------------ what earlier estimates say */

	public function test_what_is_done_most_comes_first_with_its_last_price(): void {
		$l    = static function ( string $n, float $p, array $more = array() ): array { return array( 'description' => $n, 'unit_price' => $p ) + $more; };
		$docs = array(
			array( $l( 'Gutter cleaning', 90 ), $l( 'Discount', -10, array( 'is_discount' => true ) ) ),
			array( $l( 'TV mount', 160 ), $l( 'tv  mount', 150 ) ),
			null,
			array( $l( 'TV mount', 150 ), $l( 'Haul away', 0 ), $l( str_repeat( 'a long story ', 5 ), 40 ) ),
		);
		$this->assertSame( array( array( 'TV mount', 160.0, 2 ), array( 'Gutter cleaning', 90.0, 1 ) ), array_map( 'array_values', ZEST_Usual::count( $docs ) ) );
	}

	private static function row( int $no, string $name, string $email = '', string $phone = '', string $street = '', string $city = '', string $state = '', string $zip = '' ): array {
		return array( 'billing_doc_num' => 'EST-' . $no, 'customer_name' => $name, 'customer_email' => $email, 'customer_phone' => $phone, 'customer_street' => $street, 'customer_city' => $city, 'customer_state' => $state, 'customer_zip' => $zip );
	}

	public function test_a_customer_is_one_entry_and_two_people_are_two(): void {
		$all = ZEST_Usual::people( array(
			self::row( 9, 'Riley Reed', '', '(701) 555-0133' ),
			self::row( 8, 'Mike', '', '701-555-0101' ),
			self::row( 7, 'riley reed', 'riley@example.com', '+1 701 555 0133', '14 Elm St', 'Fargo', 'ND', '58102' ),
			self::row( 6, 'Mike', 'other.mike@example.com', '701-555-0102' ),
			self::row( 5, 'Riley Reed', 'another@example.com', '701-555-0199' ),
			self::row( 4, '', '', '' ),
		) );
		$this->assertSame( array( 'EST-9', 'EST-8', 'EST-6', 'EST-5' ), array_column( $all, 'number' ) );
		$this->assertSame( array( 'riley@example.com', '14 Elm St', '58102' ), array( $all[0]['email'], $all[0]['street'], $all[0]['zip'] ), 'what the newest does not say comes from an older one' );
		$this->assertSame( '', $all[1]['email'], 'another Mike, with another number' );
		$moved = ZEST_Usual::people( array( self::row( 2, 'Riley Reed', 'riley@example.com', '', '9 Hill Rd' ), self::row( 1, 'Riley Reed', 'riley@example.com', '', '14 Elm St', 'Fargo', 'ND', '58102' ) ) );
		$this->assertSame( array( '9 Hill Rd', '', '' ), array( $moved[0]['street'], $moved[0]['city'], $moved[0]['zip'] ), 'never the town of another street' );
	}

	public function test_a_few_letters_or_digits_find_them(): void {
		$all = ZEST_Usual::people( array( self::row( 3, 'Riley Reed', 'riley@example.com', '701-555-0133' ), self::row( 2, 'Reed Rivers', '', '701-555-0177' ), self::row( 1, 'Oak Street School', 'office@example.org' ) ) );
		$who = static function ( string $q ) use ( $all ): array { return array_map( static function ( $p ) { return $p['name'] . ( $p['sure'] ? '!' : '' ); }, ZEST_Usual::like( $all, $q ) ); };
		$this->assertSame( array( 'Riley Reed', 'Reed Rivers' ), $who( 'ri' ) );
		$this->assertSame( array( 'Reed Rivers', 'Riley Reed' ), $who( 'REED' ), 'a name that begins so goes first' );
		$this->assertSame( array( 'Riley Reed', 'Reed Rivers' ), $who( '(701) 555' ) );
		$this->assertSame( array( 'Riley Reed!' ), $who( '7015550133' ) );
		$this->assertSame( array( 'Riley Reed!' ), $who( 'Riley@Example.com' ) );
		$this->assertSame( array(), array_merge( $who( 'd' ), $who( '70' ), $who( '' ), $who( 'x1' ) ) );
	}

	public function test_a_town_says_its_state_only_where_it_is_always_the_same(): void {
		$all = ZEST_Usual::people( array( self::row( 3, 'A Reed', '', '', '1 Elm St', 'Fargo', 'ND' ), self::row( 2, 'B Reed', '', '', '2 Elm St', 'Springfield', 'IL' ), self::row( 1, 'C Reed', '', '', '3 Elm St', 'Springfield', 'MO' ) ) );
		$this->assertSame( array( 'ND', '', '', '' ), array( ZEST_Usual::state_of( $all, ' fargo ' ), ZEST_Usual::state_of( $all, 'Springfield' ), ZEST_Usual::state_of( $all, 'Minot' ), ZEST_Usual::state_of( $all, '' ) ) );
	}

	public function test_an_address_on_one_line_in_its_parts(): void {
		foreach ( array(
			'14 Elm St, Unit 2, Fargo, ND 58102'      => array( '14 Elm St, Unit 2', 'Fargo', 'ND', '58102' ),
			'14 Elm St, Fargo ND 58102'               => array( '14 Elm St', 'Fargo', 'ND', '58102' ),
			'14 Elm St, Fargo, North Dakota 58102'    => array( '14 Elm St', 'Fargo', 'North Dakota', '58102' ),
			'14 Elm St, Fargo'                        => array( '14 Elm St', 'Fargo', '', '' ),
			'14 Elm St'                               => array( '14 Elm St', '', '', '' ),
			''                                        => array( '', '', '', '' ),
		) as $a => $is ) {
			$this->assertSame( $is, array_values( ZEST_Usual::address_parts( $a ) ), $a );
		}
	}

	/* ------------------------------------------------------------ what the jobs say */

	public function test_the_hour_and_the_length_they_usually_have(): void {
		$set = array( 'usual' => '09:00', 'step' => 15, 'usual_min' => 60 );
		$j   = static function ( string $from, string $to, string $tz = 'America/Chicago' ): array { return array( 'scheduled_start_utc' => $from, 'scheduled_end_utc' => $to, 'scheduled_tz' => $tz ); };
		$this->assertSame( $set, ZJOB_Usual::of( array(), $set ) );
		$this->assertSame( $set, ZJOB_Usual::of( array( $j( '2027-01-04 19:00:00', '2027-01-04 21:00:00' ) ), $set ), 'once is no habit' );
		$this->assertSame( array( 'usual' => '13:00', 'step' => 15, 'usual_min' => 120 ), ZJOB_Usual::of( array( $j( '2027-01-04 19:00:00', '2027-01-04 21:00:00' ), $j( '2027-01-05 15:00:00', '2027-01-05 16:00:00' ), $j( '2026-07-06 18:00:00', '2026-07-06 20:00:00' ) ), $set ), 'one o\'clock there, in summer and in winter' );
		$this->assertSame( $set, ZJOB_Usual::of( array( $j( 'nonsense', '' ), $j( '2027-01-04 19:00:00', '', 'No/Where' ) ), $set ) );
	}

	/* ------------------------------------------------------------ the text message */

	public function test_the_text_says_what_it_comes_to_and_how_to_say_yes(): void {
		$row = array( 'customer_name' => 'Mike Alvarez', 'billing_doc_num' => 'EST-1', 'items_json' => wp_json_encode( array( array( 'description' => 'Fix fence', 'quantity' => 1, 'unit_price' => 200 ), array( 'description' => 'Shelves', 'quantity' => 2, 'unit_price' => 45 ), array( 'description' => 'Haul away', 'sub_description' => 'Included', 'quantity' => 1, 'unit_price' => 0 ) ) ), 'terms' => 'x' );
		$this->assertSame( "Hi Mike, here is your estimate.\nFix fence: \$200.00\n2 x Shelves: \$90.00\nHaul away (included)\nTotal: \$290.00\nReply YES to go ahead, or ask me anything.", ZEST_Own_Text::estimate( $row ) );
		$row['tax_amount'] = 23.2;
		$this->assertStringContainsString( "Haul away (included)\nTax: \$23.20\nTotal: \$313.20\n", ZEST_Own_Text::estimate( $row ) );
		$row['items_json'] = wp_json_encode( array_fill( 0, 11, array( 'description' => 'Door', 'quantity' => 1, 'unit_price' => 10 ) ) );
		$this->assertSame( array( 7, 1 ), array( substr_count( ZEST_Own_Text::estimate( $row ), 'Door: ' ), substr_count( ZEST_Own_Text::estimate( $row ), 'and 4 more' ) ) );
		foreach ( array( '' => 'Hi, here is your estimate.', 'The Millers' => 'Hi, here is your estimate.', 'Mrs. Adeyemi' => 'Hi Mrs. Adeyemi, here is your estimate.' ) as $name => $is ) {
			$this->assertStringStartsWith( $is, ZEST_Own_Text::estimate( array( 'customer_name' => $name ) + $row ), $name );
		}
	}

	public function test_what_somebody_is_called_and_a_number_that_can_be_texted(): void {
		foreach ( array(
			'Mike Alvarez' => 'Mike', 'mike alvarez' => 'Mike', 'MIKE ALVAREZ' => 'Mike', 'Mike' => 'Mike', 'AJ Example' => 'AJ', "D'Arcy Example" => "D'Arcy", 'Xiomara Quispe' => 'Xiomara', 'Mary Ann Brown' => 'Mary Ann', 'Mike A. Alvarez Jr.' => 'Mike',
			'Reed, Riley' => 'Riley', 'Miller, Bob & Sue' => 'Bob & Sue', 'Riley Reed, Fargo' => 'Riley', 'Riley Reed (back door)' => 'Riley', 'Riley Reed - fence' => 'Riley', 'neighbor Bob' => 'Bob', 'Sunny Miller' => 'Sunny',
			'Mrs. Lee' => 'Mrs. Lee', 'Mrs Jane Adeyemi' => 'Mrs Adeyemi', 'Mr. & Mrs. Miller' => 'Mr. & Mrs. Miller', 'Dr. Riley Reed' => 'Dr. Reed', 'Uncle Bob' => 'Uncle Bob', 'Mom' => 'Mom',
			'Bob & Sue Miller' => 'Bob & Sue', 'Bob Miller and Sue Jones' => 'Bob and Sue', 'Miller & Jones' => 'Miller & Jones',
			'Oak Street School' => 'Oak Street School', 'oak street cafe' => 'Oak Street Cafe', 'The Corner Bakery' => 'Corner Bakery', 'Miller Plumbing, LLC' => 'Miller Plumbing', 'Miller & Sons' => 'Miller & Sons', "Sam's Auto" => "Sam's Auto",
			// nobody is greeted so: "Hi,"
			'The Millers' => '', 'Nguyen family' => '', 'Miller residence' => '', 'Miller' => '', 'De La Cruz' => '', "O'Brien" => '', 'Blue house' => '', 'Fence guy' => '', 'Lady with the dog' => '', 'Landlord' => '', 'Unit 4' => '', '701 555 0133' => '', 'riley@example.com' => '', '' => '',
		) as $name => $is ) {
			$this->assertSame( $is, ZEST_Greeting::name( (string) $name ), (string) $name );
		}
		$this->assertSame( array( 'Riley', 'The Millers', 'Blue house', '' ), array_map( array( 'ZEST_Greeting', 'for_you' ), array( 'Riley Reed', 'The Millers', ' Blue house ', '' ) ), 'the owner sees what was typed' );
		foreach ( array( '701-555-0133' => '701-555-0133', '555-0133' => '555-0133', '12345' => '', '' => '' ) as $tel => $is ) {
			$this->assertSame( $is, ZEST_Own_Text::number( array( 'customer_phone' => (string) $tel ) ) );
		}
	}
}
