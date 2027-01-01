<?php
/**
 * An address in the middle of what somebody typed (ZEST_Typed_Address), and a customer's message pasted into New estimate
 * (ZEST_Customer_Words): each job on a line of its own, the address with the customer, and the rest told.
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
final class EstimateTypedAddressTest extends TestCase {

	protected function setUp(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		require_once $apps . 'estimate/includes/interface-zest-ai-provider.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-home-start.php';
		foreach ( array( 'catalog', 'engine', 'dashboard', 'doc-renderer', 'sheet', 'usual', 'known-here', 'own-text' ) as $f ) {
			require_once $apps . 'estimate/includes/class-zest-' . $f . '.php';
		}
		$GLOBALS['zdz_test_options'] = array( ZDZ_Home_Start::SOLO => '1' );
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	/** typed, "street|town|state|postal code", what is left of the words */
	public static function lines(): array {
		return array(
			array( "Could you fix our back gate? It won't close. We are at 14 Elm St, Fargo.", '14 Elm St|Fargo||', "Could you fix our back gate? It won't close." ),
			array( "can you replace 3 window screens at 22 Oak Ave?", '22 Oak Ave|||', "can you replace 3 window screens?" ),
			array( "I need a new screen door. Address is 310 N 5th St, Fargo ND 58102. Call me", '310 N 5th St|Fargo|ND|58102', "I need a new screen door.\nCall me" ),
			array( "mow my lawn. I live at 8 Birch Lane, Bismarck, ND 58501.", '8 Birch Lane|Bismarck|ND|58501', "mow my lawn." ),
			array( "needs painting. 14 Elm St.", '14 Elm St|||', "needs painting." ),
			array( "painting the garage? 1200 Main Street, Apt 4, Fargo, ND. - Lee", '1200 Main Street, Apt 4|Fargo|ND|', "painting the garage?\n- Lee" ),
			array( "fix the gate. Our address: 77 Maple Dr, Fargo. Riley", '77 Maple Dr|Fargo||', "fix the gate.\nRiley" ),
			array( "come by? I'm at 5 Cedar Ct.", '5 Cedar Ct|||', "come by?" ),
			array( "2 ceiling fans\n14 Elm St\nFargo, ND 58102\nRiley Reed", '14 Elm St|Fargo|ND|58102', "2 ceiling fans\nRiley Reed" ),
			array( "fix the door on Friday? The house is at 45 Pine Road in Fargo.", '45 Pine Road|Fargo||', "fix the door on Friday?" ),
			array( "gutters cleaned at our place, 9 Lake Blvd, West Fargo ND.", '9 Lake Blvd|West Fargo|ND|', "gutters cleaned" ),
			array( "paint my house at 14 Elm St", '14 Elm St|||', "paint my house" ),
			array( "paint the door of the house at 14 Elm St next week", '14 Elm St|||', "paint the door of the house next week" ),
			array( "fix gate $200 mike 14 elm st fargo", '|||', "fix gate $200 mike 14 elm st fargo" ),
			array( "hi can you fix my gate im at 14 elm st fargo", '14 Elm St|||', "hi can you fix my gate fargo" ),
			array( "fix my gate at 14 elm st, fargo", '14 Elm St|Fargo||', "fix my gate" ),
			array( "fix the gate at 14 Elm St, Fargo, \$200", '14 Elm St|Fargo||', "fix the gate, \$200" ),
			array( "gate 200, 14 Elm St, Fargo, ND 58102, Mike", '14 Elm St|Fargo|ND|58102', "gate 200, Mike" ),
			array( "fix the gate \$200 for Riley at 14 Elm St, Fargo ND", '14 Elm St|Fargo|ND|', "fix the gate \$200 for Riley" ),
			array( "2 screens for Riley at 14 Elm St \$95 each", '14 Elm St|||', "2 screens for Riley \$95 each" ),
			array( "2 main street signs 45", '|||', "2 main street signs 45" ),
			array( "3 windows that close 45", '|||', "3 windows that close 45" ),
			array( "12 windows on Oak Street 45 each", '|||', "12 windows on Oak Street 45 each" ),
			array( "resurface 1 basketball court 900", '|||', "resurface 1 basketball court 900" ),
			array( "2 gravel driveway repairs", '|||', "2 gravel driveway repairs" ),
			array( "fix 2 lights in my drive way", '|||', "fix 2 lights in my drive way" ),
			array( "300 ft gravel drive 1200", '|||', "300 ft gravel drive 1200" ),
			array( "2 small circle windows 90", '|||', "2 small circle windows 90" ),
			array( "14 Maple Drive, paint hall 400", '14 Maple Drive|||', "paint hall 400" ),
			array( "Riley Reed 14 Elm St fix gate 200", '14 Elm St|||', "Riley Reed fix gate 200" ),
			array( "paint hall at 12 Hill Place, Leeds LS1 4AP", '12 Hill Place|Leeds||LS1 4AP', "paint hall" ),
			array( "22 Oak Lane, Fargo, ND 58102", '22 Oak Lane|Fargo|ND|58102', "" ),
			array( "22 Oak Lane, Grand Forks, North Dakota 58201", '22 Oak Lane|Grand Forks|North Dakota|58201', "" ),
			array( "fix it at 14 Elm St. Thanks, Riley", '14 Elm St|||', "fix it. Thanks, Riley" ),
			array( "we live at 14 Elm St, please call", '14 Elm St|||', "please call" ),
			array( "the job is at 14 Elm St, Fargo on Friday", '14 Elm St|Fargo||', "on Friday" ),
			array( "fix gate (14 Elm St, Fargo)", '14 Elm St|Fargo||', "fix gate" ),
			array( "come to our house at 14 Elm St", '14 Elm St|||', "come" ),
			array( "Mow lawn 45, 1200 4th Ave N, Fargo ND", '1200 4th Ave N|Fargo|ND|', "Mow lawn 45" ),
			array( "I work at the office 9 to 5", '|||', "I work at the office 9 to 5" ),
			array( "1 queen bed, 2 night stands, 300 total", '|||', "1 queen bed, 2 night stands, 300 total" ),
			array( "fix steps 120, 14 Broadway, Fargo, ND 58102", '14 Broadway|Fargo|ND|58102', "fix steps 120" ),
			array( "3 window screens, Fargo, ND 58102", '|||', "3 window screens, Fargo, ND 58102" ),
			array( "swing by 310 n 5th st tomorrow", '310 N 5th St|||', "swing by tomorrow" ),
			array( "move a piano from 14 Elm St to 22 Oak Ave", '|||', "move a piano from 14 Elm St to 22 Oak Ave" ),
		);
	}

	public function test_an_address_is_taken_out_of_the_words(): void {
		foreach ( self::lines() as list( $typed, $is, $left ) ) {
			$r = ZEST_Typed_Address::take( $typed );
			$this->assertSame( array( $is, $left ), array( $r['street'] . '|' . $r['city'] . '|' . $r['state'] . '|' . $r['zip'], $r['text'] ), $typed );
		}
	}

	private static function parse( string $text ): array {
		$ai = new class() implements ZEST_AI_Provider {
			public function is_configured(): bool { return false; }
			public function complete( array $messages, array $opts = array() ): array { throw new LogicException( 'no Ai here' ); }
			public function parse_json( string $text ): ?array { return null; }
		};
		return ( new ZEST_Estimate_Engine( $ai ) )->parse( $text );
	}

	/** "1 x Fix the gate @ 0 | Riley / 14 Elm St | what else it says" */
	private static function says( string $text ): string {
		$r = self::parse( $text );
		return implode( ', ', array_map( static function ( $l ) { return $l['quantity'] . ' x ' . $l['description'] . ' @ ' . (float) $l['unit_price']; }, $r['estimate']['line_items'] ?? array() ) )
			. ' | ' . implode( ' / ', array_filter( $r['estimate']['customer'] ?? array(), 'strlen' ) )
			. ' | ' . implode( ' ', array_filter( $r['warnings'], static function ( $w ) { return 0 === strpos( $w, 'Also in' ); } ) );
	}

	public static function messages(): array {
		return array(
			array( "Hi, this is Riley Reed. Could you fix our back gate? It won't close anymore. We are at 14 Elm St, Fargo. My number is 701 555 0155. Thanks!", "1 x Fix the back gate @ 0 | Riley Reed / 701 555 0155 / 14 Elm St / Fargo | Also in the message: \"It won't close anymore\"" ),
			array( 'Hi, could you look at our porch light? Also the back fence needs painting. 14 Elm St. Thanks, Riley', '1 x Look at the porch light @ 0, 1 x Back fence needs painting @ 0 | Riley / 14 Elm St | ' ),
			array( "Hi there, I'd like a quote for 2 ceiling fans\n14 Elm St\nFargo, ND 58102\n701 555 0155\nRiley Reed", '2 x Ceiling fans @ 0 | Riley Reed / 701 555 0155 / 14 Elm St / Fargo / ND / 58102 | ' ),
			array( 'Hi, please fix the gate and paint the fence. Our address: 77 Maple Dr, Fargo. Riley 701-555-0155', '1 x Fix the gate and paint the fence @ 0 | Riley / 701-555-0155 / 77 Maple Dr / Fargo | ' ),
			array( "Hi Sam,\n\nCan you quote these for me:\n- paint the garage\n- fix the fence\n- 3 window screens\n\n14 Elm St, Fargo\nThanks\nPat Example\n701 555 0133\nSent from my iPhone", '1 x Paint the garage @ 0, 1 x Fix the fence @ 0, 3 x Window screens @ 0 | Pat Example / 701 555 0133 / 14 Elm St / Fargo | ' ),
			array( "My back door won't lock. Can you fix it? 701 555 0155 Riley", "1 x Back door won't lock @ 0 | Riley / 701 555 0155 | " ),
			array( 'Need someone to haul away an old couch and 2 mattresses from 310 N 5th St. How soon can you come? Lee 701 555 0111', '1 x Haul away an old couch and 2 mattresses @ 0 | Lee / 701 555 0111 / 310 N 5th St | ' ),
			array( 'hey its riley can u fix our gate thx', '1 x Fix the gate @ 0 | Riley |  ' ),
			array( 'hi how are you. can you mow my lawn every week? 8 birch ln. jo', '1 x Mow the lawn every week @ 0 | Jo / 8 Birch Ln | ' ),
			array( 'yo sam can you swing by 310 n 5th st tomorrow and look at the sink', '1 x Look at the sink @ 0 | 310 N 5th St | ' ),
			array( 'Hi, we have a leaky roof at 77 Maple Drive. It leaks near the chimney. Please call 701 555 0133. Morgan', '1 x Leaky roof @ 0 | Morgan / 701 555 0133 / 77 Maple Drive | Also in the message: "It leaks near the chimney."' ),
			array( 'Could I get a quote to paint 2 bedrooms and a hallway? About 900 sq ft. Avery, avery@example.com', '1 x Paint 2 bedrooms and a hallway @ 0 | Avery / avery@example.com | Also in the message: "About 900 sq ft."' ),
			array( 'Hi I need 20 ft of fence and a gate. 4 ft high. 300 Prairie Rd, Fargo. Sam', '1 x 20 ft of fence and a gate @ 0 | Sam / 300 Prairie Rd / Fargo | Also in the message: "4 ft high."' ),
			array( 'Thanks for fixing the gate last week! Could you also do the shed door? Riley', '1 x Shed door @ 0 | Riley | ' ),
			array( 'Hi can you fix the fence for $200? 14 Elm St, Fargo. Thanks Mike', '1 x Fix the fence @ 200 | Mike / 14 Elm St / Fargo | ' ),
			array( 'Hi, can you paint the shop? I live at 14 Elm St. The shop is at 22 Oak Ave, Fargo. Thanks, Jo', '1 x Paint the shop @ 0 | Jo / 14 Elm St | Also in the message: "The shop is at 22 Oak Ave, Fargo"' ),
			array( 'Hi, this is Jamie. Can you fix the sink? Thanks, Jamie O\'Example', '1 x Fix the sink @ 0 | Jamie O\'Example | ' ),
			// what a form on a website sends
			array( "Subject: Quote request\nName: Riley Reed\nPhone: 701 555 0155\nAddress: 14 Elm St, Fargo, ND 58102\nMessage: The back gate is broken. Please fix it.", '1 x Back gate is broken @ 0 | Riley Reed / 701 555 0155 / 14 Elm St / Fargo / ND / 58102 | ' ),
			array( "First Name: Riley\nLast Name: Reed\nEmail: riley@example.com\nAddress: 14 Elm St\nCity: Fargo\nState: ND\nZip: 58102\nDetails: 3 torn window screens", '3 x Torn window screens @ 0 | Riley Reed / riley@example.com / 14 Elm St / Fargo / ND / 58102 | ' ),
			array( "From: Pat Example <pat@example.com>\n\nHi,\nplease replace the kitchen faucet at 1200 Main Street.\nPat", '1 x Replace the kitchen faucet @ 0 | Pat Example / pat@example.com / 1200 Main Street | ' ),
			// no message, only a line with an address in it
			array( 'fix the gate at 14 Elm St, Fargo, $200', '1 x Fix the gate @ 200 | 14 Elm St / Fargo | ' ),
			array( 'Riley Reed, 14 Elm St, Fargo: fix gate 200, paint fence 300', '1 x Fix gate @ 200, 1 x Paint fence @ 300 | Riley Reed / 14 Elm St / Fargo | ' ),
			array( 'fix steps 120, 14 Broadway, Fargo, ND 58102', '1 x Fix steps @ 120 | 14 Broadway / Fargo / ND / 58102 | ' ),
			array( 'mow lawn 45 every week at 8 Birch Lane', '1 x Mow lawn every week @ 45 | 8 Birch Lane | ' ),
			array( 'need new gate 200', '1 x New gate @ 200 |  | ' ),
			array( 'need 3 screens 45 each', '3 x Screens @ 45 |  | ' ),
			array( 'install TV 150, 2 shelves 45', '1 x Install TV @ 150, 2 x Shelves @ 45 |  | ' ),
			array( '2 main street signs 45 each', '2 x Main street signs @ 45 |  | ' ),
		);
	}

	public function test_a_customers_message_is_read_whole(): void {
		foreach ( self::messages() as list( $typed, $is ) ) {
			$this->assertSame( trim( $is ), trim( self::says( $typed ) ), $typed );
		}
	}

	public function test_a_town_that_may_be_a_name_is_asked_about(): void {
		$r = self::parse( 'fix fence 200, 14 Elm St, Mike' );
		$this->assertSame( array( '14 Elm St', '', '' ), array( $r['estimate']['customer']['street'], $r['estimate']['customer']['city'], $r['estimate']['customer']['name'] ) );
		$this->assertSame( array( 'Mike' ), array_column( $r['rejected'], 'text' ) );
	}

	public function test_a_number_of_an_address_gets_no_sign_of_money(): void {
		foreach ( array( 'Please fix the back gate. 14 Elm St, Fargo, ND 58102', 'fix the back gate? I live at 6730 St. Paul St Unit 12, Fargo', 'new front door, the opening is 36 x 80' ) as $t ) {
			$this->assertSame( $t, ZEST_Any_Words::gates( $t ) );
		}
		$this->assertSame( 'fix gate $200 mike', ZEST_Any_Words::gates( 'fix gate 200 mike' ) );
		$this->assertSame( 'enter gate 200 mike', ZEST_Any_Words::gates( 'enter gate 200 mike' ), 'a code stays one' );
	}

	public function test_a_team_reads_as_before(): void {
		$GLOBALS['zdz_test_options'] = array();
		$this->assertArrayNotHasKey( 'tax_typed', self::parse( 'fix the gate $200, 14 Elm St, Fargo, ND 58102' ) );
		$this->assertSame( 'fix the back gate 200', ZEST_Any_Words::gates( 'fix the back gate 200' ) );
	}
}
