<?php
/**
 * What an email to a lead says (ZL_Email_Words), and what is learned from an edit of it (ZL_Email_Learning): the parts that
 * read and write nothing. The requests, the limits and the sending are tests/unit/test-leads-email.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
defined( 'DAY_IN_SECONDS' ) || define( 'DAY_IN_SECONDS', 86400 );
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
foreach ( array( 'choices', 'lead-groups', 'email-words', 'email-learning', 'lead-email' ) as $zl_file ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-' . $zl_file . '.php';
}
unset( $zl_file );

final class LeadsEmailWordsTest extends TestCase {

	const NOW = 1781542800; // 2026-06-15 17:00:00 UTC

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array( 'zdz_business_profile' => array( 'identity' => array( 'trading_name' => 'Example Co', 'industry' => 'garden benches' ), 'contact' => array( 'address' => array( 'locality' => 'Springfield' ) ) ) );
		$GLOBALS['zdz_test_filters'] = array();
		$this->fresh_profile();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		$this->fresh_profile();
	}

	/** The profile is read once a request; each case is its own. */
	private function fresh_profile(): void {
		if ( method_exists( 'ZDZ_Business_Profile', 'flush' ) ) {
			ZDZ_Business_Profile::flush();
		}
	}

	/* ── the business's own words ── */

	public function test_the_house_comes_from_the_profile(): void {
		$h = ZL_Email_Words::house();
		$this->assertSame( array( 'Example Co', 'garden benches, Springfield', 'glad to help with anything else, now or later', '', array() ), array( $h['name'], $h['about'], $h['offer'], $h['sign_off'], $h['rules'] ) );
	}

	public function test_a_business_may_say_it_itself(): void {
		$GLOBALS['zdz_test_options'][ ZL_Email_Words::OPTION ] = array( 'about' => 'a family workshop', 'offer' => 'glad to come and take a look', 'sign_off' => 'Example Co', 'rules' => array( 'Never use the word great.' ) );
		$h = ZL_Email_Words::house();
		$this->assertSame( array( 'a family workshop', 'glad to come and take a look', 'Example Co', array( 'Never use the word great.' ) ), array( $h['about'], $h['offer'], $h['sign_off'], $h['rules'] ) );
		$s = ZL_Email_Words::system_text( array( 'rules' => array(), 'examples' => array() ), array( 'sender_first' => 'Jordan' ), $h );
		$this->assertStringContainsString( 'from Jordan at Example Co (a family workshop) to a past customer', $s );
		$this->assertStringContainsString( '(glad to come and take a look)', $s );
		$this->assertStringContainsString( 'first name on one line, "Example Co" on the next, and their phone', $s );
		$this->assertStringContainsString( '11. Never use the word great.', $s );
	}

	/** @return array<string,array> what a pack hands over, as it is kept (null: refused) */
	public static function voices(): array {
		return array(
			'nothing'               => array( array(), null ),
			'not a map'             => array( 'about', null ),
			'a key nobody reads'    => array( array( 'about' => 'x', 'tone' => 'y' ), null ),
			'one line'              => array( array( 'about' => ' a workshop ' ), array( 'about' => 'a workshop' ) ),
			'two lines'             => array( array( 'about' => "a\nb" ), null ),
			'markup'                => array( array( 'offer' => '<b>x</b>' ), null ),
			'too long'              => array( array( 'sign_off' => str_repeat( 'x', 81 ) ), null ),
			'rules'                 => array( array( 'rules' => array( 'One.', 'Two.' ) ), array( 'rules' => array( 'One.', 'Two.' ) ) ),
			'rules that are a map'  => array( array( 'rules' => array( 'a' => 'One.' ) ), null ),
			'too many rules'        => array( array( 'rules' => array_fill( 0, 13, 'x' ) ), null ),
			'one bad rule'          => array( array( 'about' => 'x', 'rules' => array( 'One.', '' ) ), null ),
			'the plain email'       => array( array( 'template' => array( 'subjects' => array( 'Hello, {name}' ), 'fallback_product' => 'the bench' ) ), array( 'template' => array( 'subjects' => array( 'Hello, {name}' ), 'fallback_product' => 'the bench' ) ) ),
			'a list it has not got' => array( array( 'template' => array( 'endings' => array( 'x' ) ) ), null ),
			'a bad line in it'      => array( array( 'template' => array( 'openers' => array( 5 ) ) ), null ),
		);
	}

	/** @dataProvider voices */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'voices' )]
	public function test_a_packs_voice_is_all_or_nothing( $given, $kept ): void {
		$this->assertSame( $kept, ZL_Email_Words::clean( $given ) );
	}

	public function test_the_pack_previews_and_applies_it(): void {
		$consumer = ZL_Email_Words::pack_consumer( array( 'other' => 1 ) );
		$this->assertSame( array( 'other', 'leads-checkin' ), array_keys( $consumer ) );
		$this->assertSame( array( 'voice' => array( 'leads.checkin' ) ), $consumer['leads-checkin']['paths'] );
		$plan = ZL_Email_Words::pack_plan( array( 'leads.checkin' => array( 'about' => 'a workshop' ) ) );
		$this->assertSame( array( ZL_Email_Words::OPTION ), array_column( $plan['writes'], 'option' ) );
		$bad = ZL_Email_Words::pack_plan( array( 'leads.checkin' => array( 'tone' => 'x' ) ) );
		$this->assertSame( array( array(), 'leads.checkin' ), array( $bad['writes'], $bad['refused'][0]['path'] ) );
	}

	public function test_its_plain_email_replaces_the_apps_own(): void {
		$own = array( 'subjects' => array( 'Checking in, {name}' ), 'openers' => array( 'It has been {time}.' ), 'offers' => array( 'Glad to help.' ), 'fallback_product' => 'the items we provided' );
		$this->assertSame( $own, ZL_Email_Words::template( $own ) );
		$GLOBALS['zdz_test_options'][ ZL_Email_Words::OPTION ] = array( 'template' => array( 'openers' => array( 'Your {product} is {time} old.' ) ) );
		$this->assertSame( array( 'openers' => array( 'Your {product} is {time} old.' ) ) + $own, array( 'openers' => ZL_Email_Words::template( $own )['openers'] ) + ZL_Email_Words::template( $own ) );
	}

	/* ── the voice ── */

	public function test_the_floor_stands_in_for_a_voice_that_is_not_there(): void {
		foreach ( array( null, 'x', array(), array( 'success' => false ), array( 'success' => true, 'denied' => true, 'voice' => 'V' ), array( 'success' => true, 'voice' => ' ' ), function () { throw new RuntimeException( 'x' ); } ) as $answer ) {
			ZL_Email_Words::$invoker = is_callable( $answer ) ? $answer : function () use ( $answer ) { return $answer; };
			$v                       = ZL_Email_Words::voice( 'benches' );
			$this->assertSame( array( ZL_Email_Words::FLOOR, 'fallback', array(), array(), false ), array( $v['voice'], $v['voice_state'], $v['rules'], $v['examples'], $v['learning'] ) );
		}
		ZL_Email_Words::$invoker = null;
	}

	public function test_what_the_voice_brings_is_bounded_and_without_amounts(): void {
		ZL_Email_Words::$invoker = function () {
			return array( 'success' => true, 'voice' => 'V', 'voice_state' => 'odd', 'rules' => array_merge( array( 5, '', "  Two \n lines " ), array_fill( 0, 40, 'r' ) ), 'learning' => 'yes', 'first_name' => 5,
				'examples' => array( 'x', array( 'body' => '' ), array( 'subject' => 'Your $1,250 bench', 'body' => "The bench was 1,250.00 USD.\n\nIt stands." ), array( 'body' => 'b' ), array( 'body' => 'c' ), array( 'body' => 'd' ) ) );
		};
		$v = ZL_Email_Words::voice( 'x' );
		ZL_Email_Words::$invoker = null;
		$this->assertSame( array( 'partial', 24, 'Two lines', 3, false, '' ), array( $v['voice_state'], count( $v['rules'] ), $v['rules'][0], count( $v['examples'] ), $v['learning'], $v['first_name'] ) );
		$this->assertSame( array( 'subject' => 'Your bench', 'body' => "The bench was.\n\nIt stands." ), $v['examples'][0] );
	}

	/* ── the facts ── */

	private static function facts( array $lead, array $batch = array() ): array {
		return ZL_Email_Words::facts( $lead + array( 'first_name' => 'Casey', 'city' => 'Springfield, XX 12345', 'purchase_summary' => '', 'purchase_history' => '[]' ), $batch, 'Jordan', '555-0100', self::NOW );
	}

	public function test_only_this_customers_facts(): void {
		$f = self::facts( array( 'last_name' => 'Example', 'email' => 'casey@example.com', 'phone' => '555-0177', 'purchase_summary' => 'Bench and base, $1,000',
			'purchase_history' => json_encode( array( array( 'name' => 'Base', 'date' => '2024-03-02 10:00:00' ), 'odd', array( 'name' => "Bench\n 12x24 - 1,000.00", 'date' => '2025-06-20' ), array( 'name' => 'Discount, spring', 'date' => '2025-07-01' ), array( 'name' => 'Sales tax' ), array( 'name' => '1450 Oak Street delivery' ), array( 'name' => 'Undated' ) ) ) ),
			array( 'premise' => 'Benches · Springfield · $2,000+', 'product_filter' => 'benches' ) );
		$this->assertSame( array( 'Casey', 'Springfield', 'Bench and base', '2025-07-01', 'about 11 months ago', 'Benches · Springfield', 'benches' ), array( $f['first_name'], $f['town'], $f['summary'], $f['last'], $f['ago'], $f['premise'], $f['product'] ) );
		$this->assertSame( array( array( 'date' => '2025-06-20', 'name' => 'Bench 12x24' ), array( 'date' => '2024-03-02', 'name' => 'Base' ), array( 'date' => '', 'name' => 'Undated' ) ), $f['items'] );
		$told = ZL_Email_Words::user_text( $f );
		foreach ( array( 'Example', 'casey@', '0177', '1,000', 'Oak', 'XX' ) as $never ) {
			$this->assertStringNotContainsString( $never, $told );
		}
		$this->assertStringContainsString( 'Sign as: Jordan / 555-0100', $told );
		$this->assertCount( ZL_Email_Words::MAX_ITEMS, self::facts( array( 'purchase_history' => json_encode( array_fill( 0, 9, array( 'name' => 'Bench', 'date' => '2025-06-20' ) ) ) ) )['items'] );
	}

	public function test_what_is_not_known_is_said_so(): void {
		$f = self::facts( array( 'first_name' => '', 'city' => '', 'purchase_history' => 'not json', 'purchase_summary' => 'Work at 1450 Oak Street' ) );
		$this->assertSame( array( '', '', array(), '' ), array( $f['town'], $f['summary'], $f['items'], $f['ago'] ) );
		$told = ZL_Email_Words::user_text( array( 'sender_first' => '', 'sender_phone' => '' ) + $f, array( 'Subject: "x"' ), 'Your last answer left a gap.' );
		$this->assertSame( "Write the e-mail for this customer.\n\nCustomer first name: (not known: greet with \"Hi there,\")\nSign as: (first name not known)\n\nOther e-mails already use these subjects and openings. Write a clearly different subject and a different first line:\n- Subject: \"x\"\n\nYour last answer left a gap.", $told );
	}

	/** @return array<string,array> a day, in words from 15 June 2026 */
	public static function days(): array {
		return array(
			'this month'         => array( '2026-06-01', 'about a month ago' ),
			'some months'        => array( '2026-01-20', 'about 5 months ago' ),
			'a year'             => array( '2025-06-20', 'about a year ago' ),
			'a year and a bit'   => array( '2025-03-01', 'about a year and 3 months ago' ),
			'a year and a half'  => array( '2024-12-10', 'about a year and a half ago' ),
			'nearly two years'   => array( '2024-07-30', 'about 2 years ago' ),
			'three years'        => array( '2023-05-02', 'about 3 years ago' ),
			'four and a half'    => array( '2021-12-02', 'about 4 years and a half ago' ),
			'not a day'          => array( 'soon', '' ),
		);
	}

	/** @dataProvider days */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'days' )]
	public function test_how_long_ago( string $day, string $words ): void {
		$this->assertSame( $words, ZL_Email_Words::ago( $day, self::NOW ) );
	}

	/** @return array<string,array> a line, and the line without its amounts */
	public static function amounts(): array {
		return array(
			'a sign'            => array( 'Bench $1,000.00 installed', 'Bench installed' ),
			'a sign behind'     => array( 'Bench 450 € installed', 'Bench installed' ),
			'a code'            => array( 'Bench, USD 450', 'Bench' ),
			'a word'            => array( 'Bench for 3000 dollars', 'Bench for' ),
			'thousands'         => array( 'Bench (1,200)', 'Bench' ),
			'cents'             => array( 'Bench at 450.00', 'Bench at' ),
			'a comma for cents' => array( 'Bench at 450,00', 'Bench at' ),
			'short'             => array( 'Bench 2k+ job', 'Bench job' ),
			'at least'          => array( 'Benches 5000+', 'Benches' ),
			'between two'       => array( 'Bench $20 – $30 range', 'Bench range' ),
			'a count'           => array( '4 benches, 12x24', '4 benches, 12x24' ),
			'a year'            => array( 'Bench of 2024', 'Bench of 2024' ),
			'nothing'           => array( ' Bench - base ', 'Bench - base' ),
		);
	}

	/** @dataProvider amounts */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'amounts' )]
	public function test_amounts_are_taken_out( string $line, string $left ): void {
		$this->assertSame( $left, ZL_Email_Words::no_money( $line ) );
	}

	public function test_a_line_that_names_a_street(): void {
		foreach ( array( '1450 Oak St', 'Deliver to 12 North Oak Avenue', '77 5th Ave', '9 Via Example', '3 Hwy 9' ) as $yes ) {
			$this->assertTrue( ZL_Email_Words::names_a_street( $yes ), $yes );
		}
		foreach ( array( '4 benches in all', 'Bench 12x24', '2 new tables', 'Oak bench', '' ) as $no ) {
			$this->assertFalse( ZL_Email_Words::names_a_street( $no ), $no );
		}
	}

	/* ── what the Ai is told ── */

	public function test_the_language_of_the_business(): void {
		$voice = array( 'rules' => array(), 'examples' => array() );
		$f     = array( 'sender_first' => '' );
		$h     = array( 'language' => 'en_GB' ) + ZL_Email_Words::house();
		$this->assertStringNotContainsString( 'locale', ZL_Email_Words::system_text( $voice, $f, $h ) );
		$this->assertStringContainsString( 'in the language of this locale: de_DE.', ZL_Email_Words::system_text( $voice, $f, array( 'language' => 'de_DE' ) + $h ) );
	}

	public function test_a_draft_is_whole_or_not(): void {
		$this->assertSame( '', ZL_Email_Words::incomplete( 'Your bench', "Hi Casey,\n\nThe bench." ) );
		$this->assertSame( 'left the subject or the message empty', ZL_Email_Words::incomplete( ' ', 'x' ) );
		$this->assertSame( 'left a code in the text', ZL_Email_Words::incomplete( 'x', 'Hi ⟦n:1⟧' ) );
		$this->assertSame( 'left a code in the text', ZL_Email_Words::incomplete( 'x', "Dear a customer,\n\nx" ) );
		$this->assertSame( 'left a [bracketed] gap', ZL_Email_Words::incomplete( 'x', 'It was [month].' ) );
		$this->assertSame( '', ZL_Email_Words::incomplete( 'x', "A bracket [\nover two lines] is none." ) );
	}

	/* ── never alike ── */

	private static function mail( string $subject, string $body, string $first = 'Casey' ): array {
		return array( 'subject' => $subject, 'body' => $body, 'first_name' => $first, 'last_name' => 'Example', 'organization' => '' );
	}

	public function test_only_what_is_said_is_compared(): void {
		$body = "Good morning Casey,\r\n\r\nWe built your bench last summer. It should still stand.\r\n\r\nGlad to help again.\r\n\r\nWarmly,\r\nJordan\r\n(555) 555-0142";
		$this->assertSame( array( 'we built your bench last summer', 'it should still stand', 'glad to help again' ), ZL_Email_Words::sentences( $body, 'Casey', 'Jordan' ) );
		$this->assertSame( array( '{name}, the bench is yours' ), ZL_Email_Words::sentences( "Casey, the bench is yours.\n\nExample Co", 'Casey', '', 'Example Co' ) );
	}

	public function test_too_close(): void {
		$a = self::mail( 'Your bench, Casey', "Hi Casey,\n\nWe built your bench last summer.\n\nGlad to help again." );
		$this->assertTrue( ZL_Email_Words::too_close( $a, self::mail( 'your bench, Riley!', "Hi Riley,\n\nSomething else.", 'Riley' ) ), 'the same subject with another name' );
		$this->assertTrue( ZL_Email_Words::too_close( $a, self::mail( 'Other', "Hello Riley,\n\nWe built your bench last summer!\n\nAnd more.", 'Riley' ) ), 'the same first sentence' );
		$this->assertFalse( ZL_Email_Words::too_close( $a, self::mail( 'Other', "Hi Riley,\n\nThe base came first.\n\nGlad to help again.", 'Riley' ) ), 'one line in common' );
		$this->assertTrue( ZL_Email_Words::too_close( self::mail( 'A', "One.\n\nTwo.\n\nThree.\n\nFour." ), self::mail( 'B', "Zero.\n\nTwo.\n\nThree.\n\nFour." ) ), 'three of four' );
		$this->assertFalse( ZL_Email_Words::too_close( self::mail( 'A', '' ), self::mail( 'B', '' ) ), 'nothing to compare' );
		$this->assertCount( 1, ZL_Email_Words::closest( $a, array( self::mail( 'Your bench, Riley', 'x', 'Riley' ), 'odd', self::mail( 'C', 'Else.' ) ) ) );
	}

	public function test_what_to_stay_away_from_names_nobody(): void {
		$mails = array(
			self::mail( 'Your bench, Casey', "Hi Casey,\n\nThe Example bench at 1,200.00 was the third of 14.\n\nMore." ),
			self::mail( 'Your bench, Casey', "Hi Casey,\n\nThe Example bench at 1,200.00 was the third of 14.\n\nMore." ),
			self::mail( '', "Hi Casey,\n\nWe came to 1450 Oak Street." ),
			self::mail( 'Two', 'B' ), self::mail( 'Three', 'C' ), self::mail( 'Four', 'D' ), self::mail( 'Five', 'E' ), self::mail( 'Six', 'F' ),
		);
		$l = ZL_Email_Words::avoid_list( $mails );
		$this->assertSame( array( 'Subject: "Your bench, (name)" / Opening: "The (name) bench at was the third of #"', 'Subject: "Two" / Opening: "B"' ), array_slice( $l, 0, 2 ) );
		$this->assertCount( ZL_Email_Words::AVOID_MAX, $l );
	}

	/* ── what is learned ── */

	const LEAD = array( 'first_name' => 'Renée', 'last_name' => "O'Sample-Example", 'organization' => 'Example Garden Co', 'phone' => '(555) 555-0177', 'email' => 'renee@example.com' );

	/** @return array<string,array> a text, and the text with the customer taken out */
	public static function texts(): array {
		return array(
			'an address'                    => array( 'Write to renee@example.com or JO@EXAMPLE.ORG.', 'Write to [email] or [email].' ),
			'a phone in any spelling'       => array( 'Call (555) 555-0123, 555.555.0123 or +1 555 555 01 23.', 'Call [phone], [phone] or [phone].' ),
			'a local one'                   => array( 'Call 555-0100 today.', 'Call [phone] today.' ),
			'one from abroad'               => array( 'Call +44 1632 960 123 today.', 'Call [phone] today.' ),
			'theirs in any spelling'        => array( 'Call 555/555/01-77 or 5550177.', 'Call [phone] or [phone].' ),
			'the sender\'s'                 => array( 'I am on 5555550142.', 'I am on [phone].' ),
			'a street'                      => array( 'We came to 1450 Oak St. and 9 N. Oak Avenue.', 'We came to [street] and [street]' ),
			'a house number and a name'     => array( 'We came to 1450 Oakdale last year.', 'We came to [street] last year.' ),
			'a count is no street'          => array( 'We made 4 small tables the same way.', 'We made 4 small tables the same way.' ),
			'a number, then a new line'     => array( "Note 51\n\nHi there,", "Note 51\n\nHi there," ),
			'an amount'                     => array( 'It was $1,000.00 then, 2k now.', 'It was [amount] then, [amount] now.' ),
			'a postal code, a long number'  => array( 'Near 12345, order 1001001, or AB1 2CD.', 'Near [number], order [number], or [number].' ),
			'whoever the greeting names'    => array( "Hi Bobby and Sue,\n\nThe bench.", "Hi [customer name],\n\nThe bench." ),
			'nobody in the greeting'        => array( "Hi there,\n\nHello again,", "Hi there,\n\nHello again," ),
			'a title'                       => array( 'Ask Mrs. Sample or Dr Example.', 'Ask Mrs. [customer last name] or Dr. [customer last name].' ),
			'the whole name'                => array( "As Renée O'Sample-Example said", 'As [customer name] said' ),
			'without accents, in capitals'  => array( "As RENEE O’SAMPLE EXAMPLE said", 'As [customer name] said' ),
			'the first name, a possessive'  => array( "Renée's bench, renee’s base", '[customer first name] bench, [customer first name] base' ),
			'each part of the last name'    => array( "The OSample bench and the Examples", 'The [customer last name] bench and the [customer last name]' ),
			'the company before its parts'  => array( 'For Example Garden Co we built', 'For [customer company] we built' ),
			'part of another word'          => array( 'An exampled word', 'An exampled word' ),
			'the town stays'                => array( 'In Springfield last June', 'In Springfield last June' ),
		);
	}

	/** @dataProvider texts */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'texts' )]
	public function test_the_customer_is_taken_out( string $text, string $left ): void {
		$this->assertSame( $left, ZL_Email_Learning::scrub( $text, self::LEAD, '555-555-0142' ) );
	}

	public function test_a_name_that_is_an_everyday_word(): void {
		$lead = array( 'first_name' => 'Will', 'last_name' => 'Page', 'organization' => 'X', 'phone' => '12', 'email' => '' );
		$this->assertSame( 'We will see the next page, [customer first name], and [customer last name] too. A x.', ZL_Email_Learning::scrub( 'We will see the next page, Will, and Page too. A x.', $lead ) );
		$this->assertSame( 'a b', ZL_Email_Learning::scrub( 'a b', array( 'first_name' => 'A', 'last_name' => 'B' ) ), 'a name of one letter is left alone' );
		$this->assertSame( '[customer first name] & [customer first name] came', ZL_Email_Learning::scrub( 'Casey & Riley came', array( 'first_name' => 'Casey & Riley' ) ), 'two people in one name' );
	}

	public function test_a_name_the_person_typed(): void {
		$before = "Subject: Your bench\n\nHi [customer name],\n\nThe Bench stands.";
		$this->assertSame( "Subject: Our visit\n\nHi [customer name],\n\nThe Bench stands. You and [name] were kind; I'll call on Monday. Best, [name]",
			ZL_Email_Learning::new_names( $before, "Subject: Our visit\n\nHi [customer name],\n\nThe Bench stands. You and Riley were kind; I'll call on Monday. Best, Jordan" ) );
	}

	/** @return array<string,array> what is never handed over */
	public static function not_learned(): array {
		$row = array( 'subject' => 'S', 'body' => 'B', 'model' => 'm' );
		return array(
			'nobody'          => array( 0, $row, 'S2' ),
			'as it was'       => array( 2, $row, 'S' ),
			'the plain email' => array( 2, array( 'model' => ZL_Lead_Email::TEMPLATE ) + $row, 'S2' ),
			'not written yet' => array( 2, array( 'model' => ZL_Lead_Email::RESERVED ) + $row, 'S2' ),
			'its words gone'  => array( 2, array( 'subject' => '', 'body' => '' ) + $row, 'S2' ),
		);
	}

	/** @dataProvider not_learned */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'not_learned' )]
	public function test_what_is_never_learned_from( int $uid, array $row, string $subject ): void {
		$this->assertSame( 'none', ZL_Email_Learning::learn( $uid, self::LEAD, $row, $subject, 'B' ) );
	}
}
