<?php
/**
 * New estimate for one person: who it is for, where it is, and what it is, said in one breath (ZEST_Typed_Whose, and the towns of
 * ZEST_Typed_Address). The place in the line says whose it is, more than any list of names can, and a number copied from a phone's
 * contacts is a number.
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
final class EstimateTypedWhoseTest extends TestCase {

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

	/** "Fix sink 90 | Nguyen, 14 Elm St, Fargo": the lines, and the customer they are for; 0 is asked for. */
	private static function reads( string $typed ): string {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'nothing is sent' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		$is = ( new ZEST_Estimate_Engine( $ai ) )->parse( $typed )['estimate'];
		$c  = $is['customer'];
		return implode( ', ', array_map( static function ( array $l ): string {
			return trim( ( 1 == $l['quantity'] ? '' : $l['quantity'] . ' x ' ) . $l['description'] . ' ' . (float) $l['unit_price'] );
		}, $is['line_items'] ) ) . ' | ' . implode( ', ', array_filter( array( $c['name'], $c['phone'], $c['street'], $c['city'], $c['state'], $c['zip'] ) ) );
	}

	private function assertReads( array $all ): void {
		foreach ( $all as $typed => $is ) {
			$this->assertSame( $is, self::reads( (string) $typed ), (string) $typed );
		}
	}

	public function test_whoever_stands_before_the_address_is_whose_it_is(): void {
		foreach ( array( 'Riley Reed', 'Nguyen', 'Xiomara Quispe', 'Adeyemi', 'Will', 'Rose Field', 'Pat Example', 'Mrs Adeyemi', 'Uncle Bob', 'Mom', 'Bob & Sue Miller', 'Mary Ann Brown', 'Will Cook', 'The Millers', 'Nguyen family', 'Oak Street Cafe', 'First Baptist Church', 'Miller Plumbing' ) as $who ) {
			$this->assertReads( array(
				"$who 14 Elm St Fargo fix sink 90"                => "Fix sink 90 | $who, 14 Elm St, Fargo",
				"$who 14 Elm St Fargo sink repair 90"             => "Sink repair 90 | $who, 14 Elm St, Fargo",
				"$who, 14 Elm St, Fargo, 3 outlets 40 each"       => "3 x Outlets 40 | $who, 14 Elm St, Fargo",
				"$who 14 Elm St Fargo 701 555 0133 lawn mowing 45" => "Lawn mowing 45 | $who, 701 555 0133, 14 Elm St, Fargo",
			) );
		}
		$this->assertReads( array(
			'nguyen 14 elm st fargo fix sink 90'                   => 'Fix sink 90 | Nguyen, 14 Elm St, Fargo',
			'mary ann brown 14 elm st grand forks tree trimming 90' => 'Tree trimming 90 | Mary Ann Brown, 14 Elm St, Grand Forks',
			'new job for Oak Street Cafe 22 Oak Ave Fargo fix gate 200' => 'Fix gate 200 | Oak Street Cafe, 22 Oak Ave, Fargo',
			'Estimate 14 Elm St Fargo fix sink 90'                 => 'Fix sink 90 | 14 Elm St, Fargo',
			'Nguyen 14 Elm St Fargo'                               => '0 | Nguyen, 14 Elm St, Fargo',
			"Nguyen\n14 Elm St\nFargo\nfix sink 90"                => 'Fix sink 90 | Nguyen, 14 Elm St, Fargo',
		) );
	}

	public function test_the_work_stands_in_front_where_nothing_else_is_behind_the_address(): void {
		$this->assertReads( array(
			'Tree trimming 14 Elm St Fargo 250'      => 'Tree trimming 250 | 14 Elm St, Fargo',
			'Spring cleanup 14 Elm St Fargo 250'     => 'Spring cleanup 250 | 14 Elm St, Fargo',
			'Haircut 14 Elm St Fargo 35'             => 'Haircut 35 | 14 Elm St, Fargo',
			'Junk removal 14 Elm St Fargo 200'       => 'Junk removal 200 | 14 Elm St, Fargo',
			'Rose bushes 14 Elm St Fargo trim 90'    => 'Rose bushes trim 90 | 14 Elm St, Fargo',
			'Hedge 14 Elm St Fargo trim 80'          => 'Hedge trim 80 | 14 Elm St, Fargo',
			'Fix Gate 14 Elm St Fargo 200'           => 'Fix Gate 200 | 14 Elm St, Fargo',
			'Gate at 14 Elm St Fargo fix hinge 200'  => 'Gate fix hinge 200 | 14 Elm St, Fargo',
			// the one number there is its price, and no postal code
			'Kitchen remodel 14 Elm St Fargo 4500'   => 'Kitchen remodel 4500 | 14 Elm St, Fargo',
			'Kitchen remodel 14 Elm St Fargo 12500'  => 'Kitchen remodel 12500 | 14 Elm St, Fargo',
			'Kitchen remodel 14 Elm St Fargo 58102 4500'        => 'Kitchen remodel 4500 | 14 Elm St, Fargo, 58102',
			'Riley Reed 14 Elm St Fargo kitchen remodel 4500'   => 'Kitchen remodel 4500 | Riley Reed, 14 Elm St, Fargo',
		) );
	}

	public function test_whoever_stands_at_the_end_right_before_the_address(): void {
		$this->assertReads( array(
			'clean gutters 180, Kowalczyk 451 County Road Denver'            => 'Clean gutters 180 | Kowalczyk, 451 County Road, Denver',
			'install a ceiling fan $285, Riley Reed at 1200 Main Street'     => 'Install a ceiling fan 285 | Riley Reed, 1200 Main Street',
			'haul away junk 140, Mary Ann Brown at 22 Oak Ave Grand Forks'   => 'Haul away junk 140 | Mary Ann Brown, 22 Oak Ave, Grand Forks',
			'wash windows 125 for berat demir at 1200 main street, minot'    => 'Wash windows 125 | Berat Demir, 1200 Main Street, Minot',
			'paint the hall 355 for First Baptist Church, 451 County Road Mandan' => 'Paint the hall 355 | First Baptist Church, 451 County Road, Mandan',
			'2 doors 45 each and hang a door $270 for the millers, 22 oak ave duluth' => '2 x Doors 45, Hang a door 270 | The Millers, 22 Oak Ave, Duluth',
			'14 Elm St Fargo Riley Reed fix sink 90'                         => 'Fix sink 90 | Riley Reed, 14 Elm St, Fargo',
		) );
	}

	/** From a price on there is nothing but whose it is, and then the number: that says it, whatever the name is. */
	public function test_whoever_stands_between_a_price_and_a_number(): void {
		foreach ( array( 'Riley Reed', 'Nguyen', 'Pat Example', 'Will Cook', 'Mrs Adeyemi', 'The Millers', 'Oak Street Cafe', 'Bob & Sue Miller', 'Miller Plumbing' ) as $who ) {
			foreach ( array( '701 555 0133', 'casey.x@example.com', "+1\u{00A0}(701) 555-0133" ) as $reach ) {
				$at = str_replace( "+1\u{00A0}", '', $reach );
				$this->assertReads( array(
					"install 4 outlets 55 each $who $reach"                => "4 x Install outlets 55 | $who" . ( strpos( $at, '@' ) ? '' : ", $at" ),
					"fix the gate 200 and 3 lamps 40 ea for $who $reach"   => "Fix the gate 200, 3 x Lamps 40 | $who" . ( strpos( $at, '@' ) ? '' : ", $at" ),
					"mow the lawn 45 cash, tree trimming 220 flat $who $reach" => "Mow the lawn 45, Tree trimming 220 | $who" . ( strpos( $at, '@' ) ? '' : ", $at" ),
					"$who $reach tree trimming 220 flat"                   => "Tree trimming 220 | $who" . ( strpos( $at, '@' ) ? '' : ", $at" ),
				) );
			}
		}
		$this->assertReads( array(
			'new door 450 installed Riley Reed 701 555 0133'       => 'New door installed 450 | Riley Reed, 701 555 0133',
			'kitchen remodel 1200 half now Riley Reed 701 555 0133' => 'Kitchen remodel 1200 | Riley Reed, 701 555 0133',
			'fix gate 200 latch 701 555 0133'                      => 'Fix gate - latch 200 | 701 555 0133',
		) );
	}

	public function test_a_name_by_itself_between_two_commas(): void {
		$this->assertReads( array(
			'fix sink 90, riley reed'                       => 'Fix sink 90 | Riley Reed',
			'mrs adeyemi, fix sink 90, interior painting 235' => 'Fix sink 90, Interior painting 235 | Mrs Adeyemi',
			'first baptist church, tv mounting 290'         => 'TV mounting 290 | First Baptist Church',
			'Miller Plumbing, window washing for 200'       => 'Window washing 200 | Miller Plumbing',
			'nguyen family, fence repair 170'               => 'Fence repair 170 | Nguyen Family',
			'patch drywall 50, Adeyemi'                      => 'Patch drywall 50 | Adeyemi',
			'haircut 40 tile floor 305 for adeyemi'          => 'Haircut 40, Tile floor 305 | Adeyemi',
		) );
	}

	/** No address, no number, and no comma: it stands right before the work, and the way it is written says so. */
	public function test_whoever_stands_right_before_the_work(): void {
		foreach ( array( 'Riley', 'Riley Reed', 'Nguyen', 'Berat Demir', 'Pat Example', 'Mary Ann Brown', 'Mrs. Adeyemi', 'Mr. Black', 'Uncle Bob', 'Mom', 'The Millers', 'Nguyen family', 'Bob & Sue', 'Bob & Sue Miller', 'Oak Street Cafe', 'First Baptist Church', 'Miller Plumbing' ) as $who ) {
			$this->assertReads( array(
				"$who fix the gate 90"                     => "Fix the gate 90 | $who",
				"$who 3 outlets 40 each"                   => "3 x Outlets 40 | $who",
				"$who sink repair 90 cash, lamps 2 at 35"  => "Sink repair 90, 2 x Lamps 35 | $who",
				"$who: kitchen remodel 1200"               => "Kitchen remodel 1200 | $who",
				"$who - 3 outlets 40 each"                 => "3 x Outlets 40 | $who",
				"3 outlets 40 each $who"                   => "3 x Outlets 40 | $who",
				"kitchen remodel 1200 flat $who"           => "Kitchen remodel 1200 | $who",
			) );
		}
		$this->assertReads( array(
			'mike alvarez 3 outlets 40 each'      => '3 x Outlets 40 | Mike Alvarez',
			'mrs adeyemi fix gate 90'              => 'Fix gate 90 | Mrs Adeyemi',
			'mrs park sink repair 90'             => 'Sink repair 90 | Mrs Park',
			'Mark Wood sink repair 90'            => 'Sink repair 90 | Mark Wood',
			'Riley Reed needs a new gate 200'     => 'New gate 200 | Riley Reed',
			'Riley Reed 14 Elm St Fargo wants 3 outlets 40 each' => '3 x Outlets 40 | Riley Reed, 14 Elm St, Fargo',
			'Riley Reed cell 701 555 0133 fix gate 90'           => 'Fix gate 90 | Riley Reed, 701 555 0133',
			'fix gate 200 mom'                    => 'Fix gate 200 | Mom',
			'hang tv 120 over the fireplace Uncle Bob'        => 'Hang TV over the fireplace 120 | Uncle Bob',
			'3 outlets 40 each in the hall for Riley Reed'    => '3 x Outlets in the hall 40 | Riley Reed',
			'fix sink 90 upstairs Oak Street Cafe'            => 'Fix sink upstairs 90 | Oak Street Cafe',
			'mow lawn 45 every week The Millers'              => 'Mow lawn every week 45 | The Millers',
			'hang picture 20 of Aunt Sue'                     => 'Hang picture - of Aunt Sue 20 | ',
		) );
	}

	public function test_a_thing_with_a_capital_letter_is_nobody(): void {
		$this->assertReads( array(
			'Garage door repair 200'      => 'Garage door repair 200 | ',
			'Spring cleanup 200'          => 'Spring cleanup 200 | ',
			'Rose bush trimming 90'       => 'Rose bush trimming 90 | ',
			'Aspen tree removal 200'      => 'Aspen tree removal 200 | ',
			'Kohler faucet repair 90'     => 'Kohler faucet repair 90 | ',
			'Ford detail 150'             => 'Ford detail 150 | ',
			'New Bank sign 200'           => 'New Bank sign 200 | ',
			'Kitchen: paint walls 300'    => 'Kitchen: paint walls 300 | ',
			'Art 3 hooks 10 each'         => '3 x Art hooks 10 | ',
			'Fix Gate 200 Latch'          => 'Fix Gate - Latch 200 | ',
			'Paint Hall 300 White'        => 'Paint Hall - White 300 | ',
			"Jo's gate repair 90"         => "Jo's gate repair 90 | ",
			'mark wood deck staining 105' => 'Mark wood deck staining 105 | ',
		) );
	}

	public function test_a_price_in_the_middle_is_for_all_of_it(): void {
		$this->assertReads( array(
			'fix the gate 200 new latch'      => 'Fix the gate - new latch 200 | ',
			'gate repair 45 two gates'        => 'Gate repair - two gates 45 | ',
			'replace fence 150 pickets'       => 'Replace fence 150 pickets 0 | ',
			'repair 2008 van 300'             => 'Repair 2008 van 300 | ',
			'outlets 3 at 40'                 => '3 x Outlets 40 | ',
			'outlets 3 @ 40, hinges 7 x 20'   => '3 x Outlets 40, 7 x Hinges 20 | ',
			'boards 2 x 10 90'                => 'Boards 2 x 10 90 | ',
			'fix gate 200 paint hall 370 total'    => 'Fix gate 200, Paint hall 370 | ',
			'paint hall 410 total junk removal 450' => 'Paint hall 410, Junk removal 450 | ',
			'replace 2 flat tires 60 each'    => '2 x Replace flat tires 60 | ',
			'fix sink 90 in the kitchen'      => 'Fix sink in the kitchen 90 | ',
			'hang tv 120 over the fireplace'  => 'Hang TV over the fireplace 120 | ',
			'paint bedroom 300 2 coats'       => 'Paint bedroom - 2 coats 300 | ',
			'replace window 300 2nd floor'    => 'Replace window - 2nd floor 300 | ',
			'mount tv 120 65 inch'            => 'Mount TV - 65 inch 120 | ',
			'fix gate 200 60 for the latch'   => 'Fix gate 200, Latch 60 | ',
			// where it is goes with the work, and each price is the one of its own work
			'patch drywall $350 in the kitchen and patch drywall 375 over the fireplace' => 'Patch drywall in the kitchen 350, Patch drywall over the fireplace 375 | ',
			'3 outlets 40 each in the garage and fix gate 200' => '3 x Outlets in the garage 40, Fix gate 200 | ',
			'hang 3 pictures 20 each upstairs'  => '3 x Hang pictures upstairs 20 | ',
			'replace 2 lamps 40 apiece. Trim the hedge 175' => '2 x Replace lamps 40, Trim the hedge 175 | ',
			'200 for the gate 60 for the latch in the back' => 'Gate 200, Latch in the back 60 | ',
			"Let's fix the gate 200"          => 'Fix the gate 200 | ',
		) );
	}

	public function test_without_an_address_more_has_to_say_that_somebody_is_meant(): void {
		$this->assertReads( array(
			'Pat Example fix gate 200'        => 'Fix gate 200 | Pat Example',
			'Xiomara Quispe fix sink 90'      => 'Fix sink 90 | Xiomara Quispe',
			'Nguyen fix sink 90'              => 'Fix sink 90 | Nguyen',
			'fix sink 90 for the Millers'     => 'Fix sink 90 | the Millers',
			'Ceiling Fan install blades 90'   => 'Ceiling Fan install blades 90 | ',
			'Garbage Disposal replace motor 120' => 'Garbage Disposal replace motor 120 | ',
			'Kohler replace cartridge 60'     => 'Kohler replace cartridge 60 | ',
			'Mudroom paint walls 300'         => 'Mudroom paint walls 300 | ',
			'200 for the Gate 60 for the Latch' => 'Gate 200, The Latch 60 | ',
			'paint the hall, 2 coats, 900 total' => 'Paint the hall - 2 coats 900 | ',
		) );
	}

	public function test_a_town_right_behind_the_street(): void {
		foreach ( array( 'Grand Forks', 'West Fargo', 'Thief River Falls', 'Austin', 'Duluth', 'Denver', 'Saint Paul', 'St. Paul', 'Mesa', 'Hettinger', 'Devils Lake' ) as $town ) {
			$this->assertReads( array( "Riley Reed 14 Elm St $town sink repair 90" => "Sink repair 90 | Riley Reed, 14 Elm St, $town" ) );
		}
		$this->assertReads( array(
			'riley reed 118 2nd ave ne west fargo fix sink 90'     => 'Fix sink 90 | Riley Reed, 118 2nd Ave NE, West Fargo',
			'8 birch lane sink repair 165'                         => 'Sink repair 165 | 8 Birch Lane',
			'2 main street signs 90'                               => '2 x Main street signs 90 | ',
			'Riley Reed 14 Elm St Ikea dresser assembly 80'        => 'Ikea dresser assembly 80 | Riley Reed, 14 Elm St',
			'Riley Reed 14 Elm St back door 200'                   => 'Back door 200 | Riley Reed, 14 Elm St',
			'fix gate 200 at 14 Elm St backsplash 400'             => 'Fix gate 200, Backsplash 400 | 14 Elm St',
		) );
	}

	public function test_a_customers_message_without_a_comma(): void {
		$this->assertReads( array(
			'Hi this is Pat 14 Elm St Fargo my gate is broken'             => 'Gate is broken 0 | Pat, 14 Elm St, Fargo',
			'Hi this is Pat at 14 Elm St Fargo, can you fix my gate?'      => 'Fix the gate 0 | Pat, 14 Elm St, Fargo',
			'Hi my name is Nguyen I live at 14 Elm St Fargo and my sink drips' => 'Sink drips 0 | Nguyen, 14 Elm St, Fargo',
			'We live at 14 Elm St Fargo and the back fence needs painting' => 'The back fence needs painting 0 | 14 Elm St, Fargo',
			'The sink at 14 Elm St Fargo is leaking'                       => 'The sink is leaking 0 | 14 Elm St, Fargo',
		) );
	}

	/** A phone writes its contacts with marks nobody sees, with spaces that do not break, and with the country's number. */
	public function test_a_number_copied_from_a_phone(): void {
		foreach ( array( '(701) 555-0133', "(701)\u{00A0}555-0133", "\u{202D}(701) 555-0133\u{202C}", "\u{202A}+1\u{00A0}(701)\u{00A0}555-0133\u{202C}", "+1 (701) 555\u{2011}0133" ) as $number ) {
			$this->assertReads( array(
				"fix gate 200 Riley Reed $number"  => 'Fix gate 200 | Riley Reed, (701) 555-0133',
				"Riley Reed $number fix gate 200"  => 'Fix gate 200 | Riley Reed, (701) 555-0133',
				"fix gate 200, latch 60, $number"  => 'Fix gate 200, Latch 60 | (701) 555-0133',
			) );
			$this->assertTrue( ZEST_Typed_Estimate::is_phone( ZEST_Any_Words::plain( $number ) ), json_encode( $number ) );
		}
		$this->assertReads( array(
			'clean gutters 320 fix sink 400 701 555 0133'  => 'Clean gutters 320, Fix sink 400 | 701 555 0133',
			"clean gutters 320 fix sink 400\n701 555 0133" => 'Clean gutters 320, Fix sink 400 | 701 555 0133',
			'clean gutters 320 fix sink 400 for Riley Reed 14 Elm St Fargo 701 555 0133' => 'Clean gutters 320, Fix sink 400 | Riley Reed, 701 555 0133, 14 Elm St, Fargo',
		) );
		$this->assertSame( "Riley \u{200D} 1-2\n3", ZEST_Any_Words::plain( "Riley\u{00A0}\u{200D}\u{202F}1\u{2011}2\u{2060}\n3" ), 'what joins an emoji stays, and so does a new line' );
		$this->assertSame( "a\xFFb", ZEST_Any_Words::plain( "a\xFFb" ), 'broken letters are not thrown away' );
		$this->assertSame( "\u{05D0}\u{05D1}\u{200F} 5", ZEST_Any_Words::plain( "\u{05D0}\u{05D1}\u{200F} 5" ), 'words from right to left need theirs' );
	}

	public function test_the_way_a_list_or_a_form_is_written(): void {
		$this->assertReads( array(
			'(3) lamps 45 each'                     => '3 x Lamps 45 | ',
			'Qty 3 lamps 45 each, qty: 2 hooks 5 each' => '3 x Lamps 45, 2 x Hooks 5 | ',
			'25.50 hinge, 12.00 for latch'          => 'Hinge 25.5, Latch 12 | ',
			'lamp....45, hook...5.00'               => 'Lamp 45, Hook 5 | ',
			'New customer Riley Reed 701-555-0133 wants 3 lamps 45 each' => '3 x Lamps 45 | Riley Reed, 701-555-0133',
			'Customer: Riley Reed, fix gate 200'    => 'Fix gate 200 | Riley Reed',
			'New customer entrance 200'             => 'New customer entrance 200 | ',
			'4 lamps 55 ea + hook 20 - 10% senior discount' => '4 x Lamps 55, Hook 20, Discount 10% -24 | ',
			'fix gate 200 less 10% for cash'        => 'Fix gate 200, Discount 10% -20 | ',
			'customer is Riley Reed, fix the fence 200' => 'Fix the fence 200 | Riley Reed',
			// a comma inside a number parts nothing
			'fix gate $1,200.50 Riley Reed'         => 'Fix gate 1200.5 | Riley Reed',
			'fix gate 1,200.50, latch 1,060.00'     => 'Fix gate 1200.5, Latch 1060 | ',
			'25.50 hinge, 1,212.00 for the latch'   => 'Hinge 25.5, Latch 1212 | ',
		) );
	}

	/** How many and how much, the way it is said to a phone. */
	public function test_numbers_as_people_say_them(): void {
		$this->assertReads( array(
			'a couple of shelves 60 each'           => '2 x Shelves 60 | ',
			'couple shelves 60 each'                => '2 x Shelves 60 | ',
			'twelve feet of trim 3 a foot'          => '12 x Trim (per ft) 3 | ',
			'two hours of labor at sixty five an hour' => '2 x Labor (per hour) 65 | ',
			'an hour and a half at 60'              => '1.5 x Hours 60 | ',
			'two and a half hours at 60'            => '2.5 x Hours 60 | ',
			'2 1/2 hours labor 60 an hour'          => '2.5 x Labor (per hour) 60 | ',
			"2\u{00BD} hours at 60"                 => '2.5 x Hours 60 | ',
			'half an hour labor at 60'              => '0.5 x Labor (per hour) 60 | ',
			'fix deck 2.5k and stain it 300'        => 'Fix deck 2500, Stain it 300 | ',
			'fix gate hundred bucks'                => 'Fix gate 100 | ',
			'fix gate 200ish'                       => 'Fix gate 200 | ',
			'fix gate about 200, latch around 60'   => 'Fix gate 200, Latch 60 | ',
			'Riley Reed gate 200 or so'             => 'Gate 200 | Riley Reed',
			'hinge 25 each x 2, latch 60 x 2'       => '2 x Hinge 25, 2 x Latch 60 | ',
			'fix sink 90 hinge 25 each x 2'         => 'Fix sink 90, 2 x Hinge 25 | ',
			'hinge 25 each (2)'                     => '2 x Hinge 25 | ',
			// and what only looks like it
			'mount a 4k TV 150'                     => 'Mount a 4k TV 150 | ',
			'door 36 x 80 250'                      => 'Door 36 x 80 250 | ',
			'shelf 48 x 12'                         => 'Shelf 48 x 12 0 | ',
			'paint hall about 200 sq ft at 2'       => '200 x Paint hall (per sq ft) 2 | ',
			'1 1/2 in pipe 30'                      => '1 1/2 in pipe 30 | ',
			'fix gate 200-250'                      => 'Fix gate 200-250 0 | ',   // one of them: that is asked
		) );
	}

	public function test_the_price_of_each_may_stand_first(): void {
		$this->assertReads( array(
			'200 fix fence 90 paint gate'           => 'Fix fence 200, Paint gate 90 | ',
			'90 fix sink and 300 paint fence'       => 'Fix sink 90, Paint fence 300 | ',
			'200 fix the gate for Riley Reed'       => 'Fix the gate 200 | Riley Reed',
			'150 tree trimming, 90 sink repair'     => 'Tree trimming 150, Sink repair 90 | ',
			'12 window cleaning'                    => '12 x Window cleaning 0 | ',   // that may be how many
			'24 lamps 45 each seal the driveway 240 trim the hedge 90' => '24 x Lamps 45, Seal the driveway 240, Trim the hedge 90 | ',
			'20 lessons 45 each'                    => '20 x Lessons 45 | ',
			'220 volt outlet repair'                => '220 volt outlet repair 0 | ',
			'14 Elm St sink repair'                 => 'Sink repair 0 | 14 Elm St',
		) );
	}

	/** What all of it comes to is no thing of its own, with or without a word that says so. A price with nothing to go with it is asked about. */
	public function test_a_number_by_itself_at_the_end(): void {
		$this->assertReads( array(
			'gate 200, latch 60, 260'               => 'Gate 200, Latch 60 | ',
			'gate 200, latch 60, $260'              => 'Gate 200, Latch 60 | ',
			'3 lamps 45 each, gate 200, 335'        => '3 x Lamps 45, Gate 200 | ',
			'gate 200, latch 60, 270'               => 'Gate 200, Latch 60, 270 | ',
			'fix gate 200, 90'                      => 'Fix gate 200, 90 | ',
		) );
	}

	/** Nobody is asked what it costs when they said that it costs nothing. */
	public function test_what_is_included_has_no_price_to_ask_for(): void {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'nothing is sent' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		$lines = static function ( string $typed ) use ( $ai ): array {
			return array_map( static function ( array $l ): array { return array( $l['description'], (float) $l['unit_price'], ! empty( $l['included'] ), $l['sub_description'] ?? '', ! empty( $l['own_price'] ) ); }, ( new ZEST_Estimate_Engine( $ai ) )->parse( $typed )['estimate']['line_items'] );
		};
		foreach ( array( 'haul away the old one included', 'haul away the old one - no charge', 'haul away the old one free', 'haul away the old one for free' ) as $free ) {
			$this->assertSame( array( array( 'Fix gate', 200.0, false, '', true ), array( 'Haul away the old one', 0.0, true, 'Included', false ) ), $lines( 'fix gate 200, ' . $free ), $free );
		}
		$this->assertSame( array( array( 'Haul away included', 0.0, false, '', true ) ), $lines( 'haul away included' ), 'in the price of what? That is asked' );
		$this->assertSame( array( array( 'Fix gate', 200.0, false, '', true ), array( 'Fix latch', 0.0, true, 'Included', false ) ), $lines( 'fix gate 200 and fix latch free' ) );
		$this->assertSame( array( array( 'Paint hall', 300.0, false, '', true ), array( 'Sand and prime', 0.0, true, 'Included', false ) ), $lines( 'paint hall 300, sand and prime included' ) );
		$this->assertSame( array( array( 'Fix door', 200.0, false, '', true ), array( 'TV mount', 0.0, true, 'Included', false ) ), $lines( 'fix door 200, TV mount included' ), 'nobody is called so' );
		$this->assertSame( array( array( 'Fix gate', 200.0, false, '', true ), array( 'Gate free of rust', 30.0, false, '', true ) ), $lines( 'fix gate 200, gate free of rust 30' ) );
	}

	public function test_a_price_said_in_words_and_what_is_said_around_it(): void {
		$this->assertReads( array(
			'fix gate two hundred'                             => 'Fix gate 200 | ',
			'mow the lawn forty five dollars'                  => 'Mow the lawn 45 | ',
			'fix the gate for a hundred and twenty'            => 'Fix the gate 120 | ',
			'fix gate one fifty'                               => 'Fix gate 150 | ',
			'paint house two thousand five hundred'            => 'Paint house 2500 | ',
			'twenty five hooks 2 each'                         => '25 x Hooks 2 | ',
			'two doors at ninety five each'                    => '2 x Doors 95 | ',
			'one two three'                                    => 'One two three 0 | ',
			'fix gate 200$ Riley'                              => 'Fix gate 200 | Riley',
			"I need to fix the back gate for Riley Reed it's going to be 200" => 'Fix the back gate 200 | Riley Reed',
			'fix the gate for Riley Reed it will be $200'      => 'Fix the gate 200 | Riley Reed',
		) );
	}

	/** "Book a visit" asks who it is for, and a caller's words go in there: who, where, and what is wrong, and nothing that was said gets lost. */
	public function test_what_a_caller_says(): void {
		$GLOBALS['wpdb'] = new class() {
			public $prefix = 'wp_';
			public function prepare( $sql ) { return $sql; }
			public function get_results() { return array(); }
			public function get_var() { return null; }
			public function get_col() { return array(); }
		};
		$reads = function ( string $typed ): string {
			$r = ZEST_Usual::read_person( $typed, 1 );
			return implode( ', ', array_filter( array( $r['person']['name'], $r['person']['phone'], $r['person']['email'], $r['person']['street'], $r['person']['city'] ) ) ) . ' | ' . $r['what'];
		};
		foreach ( array(
			'Riley Reed 701 555 0133 gate won\'t close'          => 'Riley Reed, 701 555 0133 | Gate won\'t close',
			'riley reed gate won\'t close'                       => 'Riley Reed | Gate won\'t close',
			'Mrs. Adeyemi 701 555 0133 sink drips'                => 'Mrs. Adeyemi, 701 555 0133 | Sink drips',
			'Nguyen sink drips'                                  => 'Nguyen | Sink drips',
			'Nguyen 14 Elm St West Fargo sink drips'             => 'Nguyen, 14 Elm St, West Fargo | Sink drips',
			'Oak Street Cafe 22 Oak Ave Fargo door sticks'       => 'Oak Street Cafe, 22 Oak Ave, Fargo | Door sticks',
			'The Millers 14 Elm St Fargo 701 555 0133'           => 'The Millers, 701 555 0133, 14 Elm St, Fargo | ',
			'look at the deck for Bob & Sue Miller'              => 'Bob & Sue Miller | Look at the deck',
			'Casey 701 555 0133 tuesday mornings are best, sink drips' => 'Casey, 701 555 0133 | Sink drips',
			'Riley Reed riley@example.com wants a new door'      => 'Riley Reed, riley@example.com | New door',
			"Riley Reed \u{202D}+1\u{00A0}(701)\u{00A0}555-0133\u{202C}" => 'Riley Reed, (701) 555-0133 | ',
			'Riley Reed (701) 555-0133 sink drips'               => 'Riley Reed, (701) 555-0133 | Sink drips',
			'Riley (701-555-0133) sink drips'                    => 'Riley, 701-555-0133 | Sink drips',
			'Reed, Riley'                                        => 'Riley Reed | ',
			'Sunny Miller'                                       => 'Sunny Miller | ',
			'Mom'                                                => 'Mom | ',
			// nobody is called so: the box for the name stays open
			'gate won\'t close'                                  => ' | Gate won\'t close',
			'Back fence leans'                                   => ' | Back fence leans',
			'Riley Reed from church, gate won\'t close'          => ' | Riley Reed from church, Gate won\'t close',
		) as $typed => $is ) {
			$this->assertSame( $is, $reads( (string) $typed ), (string) $typed );
		}
		unset( $GLOBALS['wpdb'] );
	}

	public function test_the_towns_are_written_as_they_are_looked_for(): void {
		$is = require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/data/towns.php';
		foreach ( $is as $list ) {
			$all  = explode( '|', $list );
			$sort = $all;
			sort( $sort );
			$this->assertSame( array_values( array_unique( $sort ) ), $all );
			foreach ( $all as $town ) {
				$this->assertMatchesRegularExpression( "/\\A[a-z][a-z '\\-]+\\z/", $town );
			}
		}
		$this->assertSame( array(), array_intersect( explode( '|', $is['all'] ), explode( '|', $is['words'] ) ) );
	}
}
