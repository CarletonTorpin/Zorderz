<?php
/**
 * What a reminder said in the ask bar means (ZNOTE_Remind::read): who it is for, when, the job it names, and the words
 * that are left. The same words always read the same: a table of sayings, all on Monday 23 November 2026.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-phrases.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-actions.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/notes/includes/class-znote-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/notes/includes/class-znote-remind.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}

final class NotesReminderWordsTest extends TestCase {

	const DAY = '2026-11-23';   // a Monday

	private const OPTIONS = array( 'zdz_business_profile', 'znote_words', 'zdz_ask_trade_words', 'zdz_street_end_words' );
	private const FILTERS = array( 'znote_words', 'zdz_ask_trade_words', 'zdz_street_end_words' );

	protected function setUp(): void {
		$this->fresh();
	}

	protected function tearDown(): void {
		$this->fresh();
	}

	private function fresh(): void {
		foreach ( self::OPTIONS as $o ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		foreach ( self::FILTERS as $f ) {
			unset( $GLOBALS['zdz_test_filters'][ $f ] );
		}
		ZDZ_Business_Profile::flush();
	}

	private function option( string $name, $value ): void {
		$GLOBALS['zdz_test_options'][ $name ] = $value;
		ZDZ_Business_Profile::flush();
	}

	private function read( string $words, int $hour = 15, string $order = 'n' ): ?array {
		return ZNOTE_Remind::read( $words, self::DAY, $hour, $order );
	}

	/** Words => who, when, date, the job named, the words left. */
	public function sayings(): array {
		$rows = array(
			array( 'remind me to bring the 1/2" screws tomorrow', 'me', 'date', '2026-11-24', '', 'Bring the 1/2" screws' ),
			array( 'Remind me tomorrow to call the supplier', 'me', 'date', '2026-11-24', '', 'Call the supplier' ),
			array( 'Hey assistant, can you remind me to order paint on Friday?', 'me', 'date', '2026-11-27', '', 'Order paint' ),
			array( 'I\'d like you to remind me tomorrow to call Sam', 'me', 'date', '2026-11-24', '', 'Call Sam' ),
			// days
			array( 'remind me the day after tomorrow to call Sam', 'me', 'date', '2026-11-25', '', 'Call Sam' ),
			array( 'remind me to send the invoice next Friday', 'me', 'date', '2026-12-04', '', 'Send the invoice' ),
			array( 'remind me on Monday to call Alex', 'me', 'date', '2026-11-30', '', 'Call Alex' ),
			array( 'remind me in 3 days to follow up', 'me', 'date', '2026-11-26', '', 'Follow up' ),
			array( 'remind me in a week to follow up', 'me', 'date', '2026-11-30', '', 'Follow up' ),
			array( 'remind me in a couple of weeks to check the paint', 'me', 'date', '2026-12-07', '', 'Check the paint' ),
			array( 'remind me next week to reorder lamps', 'me', 'date', '2026-11-30', '', 'Reorder lamps' ),
			array( 'remind me by the end of the week to reorder lamps', 'me', 'date', '2026-11-27', '', 'Reorder lamps' ),
			array( 'remind me this weekend to clean the truck', 'me', 'date', '2026-11-28', '', 'Clean the truck' ),
			array( 'remind me tonight to charge the drill', 'me', 'date', '2026-11-23', '', 'Charge the drill' ),
			array( 'remind me later this week to call Alex', 'me', 'date', '2026-11-27', '', 'Call Alex' ),
			array( 'remind me next month to renew the permit', 'me', 'date', '2026-12-01', '', 'Renew the permit' ),
			array( 'remind me at the end of the month to pay the yard', 'me', 'date', '2026-11-30', '', 'Pay the yard' ),
			array( 'remind me on Fri to call Alex', 'me', 'date', '2026-11-27', '', 'Call Alex' ),
			array( 'remind me next Wed to order screws', 'me', 'date', '2026-12-02', '', 'Order screws' ),
			array( 'remind me Monday morning to call the yard', 'me', 'date', '2026-11-30', '', 'Call the yard' ),
			array( 'remind me on Friday the 27th to call the yard', 'me', 'date', '2026-11-27', '', 'Call the yard' ),
			// dates
			array( 'remind me on Dec 3 to renew the permit', 'me', 'date', '2026-12-03', '', 'Renew the permit' ),
			array( 'remind me on the 3rd of December to renew the permit', 'me', 'date', '2026-12-03', '', 'Renew the permit' ),
			array( 'remind me on 12/3 to renew the permit', 'me', 'date', '2026-12-03', '', 'Renew the permit' ),
			array( 'remind me on 12/3/2026 to renew the permit', 'me', 'date', '2026-12-03', '', 'Renew the permit' ),
			array( 'remind me on 2026-12-03 to renew the permit', 'me', 'date', '2026-12-03', '', 'Renew the permit' ),
			array( 'remind me on the 2nd to pay the yard', 'me', 'date', '2026-12-02', '', 'Pay the yard' ),
			array( 'remind me on Nov 1 to file the forms', 'me', 'date', '2027-11-01', '', 'File the forms' ),
			array( 'remind me in May to check the paint', 'me', 'date', '2027-05-01', '', 'Check the paint' ),
			array( 'remind me on Feb 29 to check the paint', 'me', 'date', '2028-02-29', '', 'Check the paint' ),
			// hours
			array( 'reminder: pick up the 2nd table at 3pm', 'me', 'date', '2026-11-24', '', 'Pick up the 2nd table' ),   // 3 pm has passed at 3 pm
			array( 'remind me at 5 to call the yard', 'me', 'date', '2026-11-23', '', 'Call the yard' ),               // 5 pm is still ahead
			array( 'remind me at 7 to call the yard', 'me', 'date', '2026-11-23', '', 'Call the yard' ),               // 7 this evening
			array( 'remind me at 16:30 to call the yard', 'me', 'date', '2026-11-23', '', 'Call the yard' ),
			array( 'remind me at 14:00 to call the yard', 'me', 'date', '2026-11-24', '', 'Call the yard' ),
			array( 'remind me in the morning to call Alex', 'me', 'date', '2026-11-24', '', 'Call Alex' ),
			array( 'remind me in an hour to call Alex', 'me', 'date', '2026-11-23', '', 'Call Alex' ),
			array( 'remind me in 30 minutes to move the truck', 'me', 'date', '2026-11-23', '', 'Move the truck' ),
			array( 'remind me after lunch to call the yard', 'me', 'date', '2026-11-23', '', 'Call the yard' ),
			// numbers that are not days
			array( 'remind me to put the board on 3/4 plywood', 'me', '', '', '', 'Put the board on 3/4 plywood' ),
			array( 'remind me to hang the 5/8 drywall on 5/8 studs', 'me', '', '', '', 'Hang the 5/8 drywall on 5/8 studs' ),
			array( 'remind me to check 4 bolts on the rack', 'me', '', '', '', 'Check 4 bolts on the rack' ),
			array( 'remind me to bring lunch', 'me', '', '', '', 'Bring lunch' ),
			// the install day and the visit
			array( 'set a reminder to check the lamps on the install day', 'me', 'install_day', '', '', 'Check the lamps' ),
			array( 'remind the crew to wear boots when we install', 'job', 'install_day', '', '', 'Wear boots' ),
			array( 'remind me next time I\'m at the Rivera house to use 1/2" screws instead of 3/4"', 'me', 'next_visit', '', 'Rivera', 'Use 1/2" screws instead of 3/4"' ),
			array( 'remind me when I\'m back there to check the threshold', 'me', 'next_visit', '', '', 'Check the threshold' ),
			array( 'remind me when I\'m at the Rivera office to measure the lobby', 'me', 'next_visit', '', 'Rivera', 'Measure the lobby' ),
			array( 'remind me next time I\'m at the store to buy tape', 'me', '', '', '', 'Next time I\'m at the store to buy tape' ),   // a place, not a job
			// the crew
			array( 'remind everyone on the Rivera job to bring gloves', 'job', '', '', 'Rivera', 'Bring gloves' ),
			array( 'set a reminder for the crew to bring the long ladder', 'job', '', '', '', 'Bring the long ladder' ),
			array( 'reminder for the crew to bring the ladder', 'job', '', '', '', 'Bring the ladder' ),
			array( 'please remind us to lock the gate', 'job', '', '', '', 'Lock the gate' ),
			// a job named
			array( 'remind me at 1001 Example Lane to check the side gate', 'me', '', '', '1001 Example Lane', 'Check the side gate' ),
			array( 'don\'t let me forget to talk about 2 tables with Alex Rivera', 'me', '', '', '', 'Talk about 2 tables with Alex Rivera' ),
			array( 'remind me to call about the warranty job this weekend', 'me', 'date', '2026-11-28', '', 'Call about the warranty job' ),
			array( 'remind me to fix O\'Riley\'s house lamp', 'me', '', '', '', 'Fix O\'Riley\'s house lamp' ),       // "to" after the opening is no place
			array( 'remind me to go to O\'Riley\'s house tomorrow', 'me', 'date', '2026-11-24', 'O\'Riley', 'Go' ),
			array( 'remind me to bring the screws to the Rivera Example Lane job', 'me', '', '', 'Rivera Example Lane', 'Bring the screws' ),
			array( 'remind me to call Sam at the Rivera job', 'me', '', '', 'Rivera', 'Call Sam' ),                          // never "call Sam"
			array( 'remind me to measure the Ng job', 'me', '', '', 'Ng', 'Measure the Ng job' ),
			array( 'remind me to bring the lamps to the José Rivera job', 'me', '', '', 'José Rivera', 'Bring the lamps' ),
			array( 'remind me on Friday to check the Müller house', 'me', 'date', '2026-11-27', 'Müller', 'Check the Müller house' ),
			array( 'remind the staff to bring gloves', 'job', '', '', '', 'Bring gloves' ),
			array( 'remind the install team to bring gloves', 'job', '', '', '', 'Bring gloves' ),
			array( 'remind me to tidy the balcony job', 'me', '', '', '', 'Tidy the balcony job' ),
			array( 'remind me to sweep the kitchen job', 'me', '', '', '', 'Sweep the kitchen job' ),                           // a part of a building is nobody's name
			array( 'remind me tomorrow to start the next job', 'me', 'date', '2026-11-24', '', 'Start the next job' ),
		);
		$out = array();
		foreach ( $rows as $r ) {
			$out[ $r[0] ] = $r;
		}
		return $out;
	}

	/** @dataProvider sayings */
	public function test_a_saying_means_one_thing( string $words, string $who, string $when, string $date, string $name, string $body ): void {
		$r = $this->read( $words );
		$this->assertIsArray( $r, 'it opens as a reminder' );
		$this->assertSame( array( $who, $when, $date, $name, $body ), array( $r['who'], $r['when'], $r['date'], $r['name'], $r['body'] ) );
		$this->assertTrue( ZNOTE_Remind::is_reminder( $words ) );
	}

	public function not_reminders(): array {
		return array_map( static function ( $q ) { return array( $q ); }, array(
			// a question that starts like one is the chat's
			'remind me what the gate code is at the Rivera job', 'remind me where the ladder is', 'remind me when the install is', 'remind me how to reset the opener',
			'remind us who has the keys',
			// not said as one
			'how do I set a reminder', 'did you remind me to call', 'what reminders do I have', 'remind Jordan to call the yard', 'I need to remember to call',
			'reminders are useful', 'the reminder was set', 'open notes', '',
		) );
	}

	/** @dataProvider not_reminders */
	public function test_other_asks_are_left_to_the_bar( string $words ): void {
		$this->assertNull( $this->read( $words ) );
		$this->assertFalse( ZNOTE_Remind::is_reminder( $words ) );
	}

	public function test_a_note_to_self_has_no_reminder_unless_a_time_is_said(): void {
		$r = $this->read( 'note to self the ladder is in the truck' );
		$this->assertTrue( $r['note_only'] );
		$this->assertSame( array( '', 'The ladder is in the truck' ), array( $r['when'], $r['body'] ) );
		$r = $this->read( 'note to self tomorrow order lamps' );
		$this->assertSame( array( 'date', '2026-11-24', 'Order lamps' ), array( $r['when'], $r['date'], $r['body'] ) );
	}

	public function test_an_hour_is_noticed_and_the_day_it_means_depends_on_now(): void {
		$r = $this->read( 'remind me in the morning to call Alex', 7 );
		$this->assertSame( self::DAY, $r['date'], 'said at 7 am: this morning' );
		$this->assertTrue( $r['at_time'] );
		$this->assertTrue( $this->read( 'remind me in an hour to call Alex' )['at_time'] );
		$this->assertFalse( $this->read( 'remind me tomorrow to call Alex' )['at_time'] );
		$this->assertSame( self::DAY, $this->read( 'remind me at 9 to call Alex', 8 )['date'], '9 is still to come' );
	}

	public function test_a_day_that_is_not_one_and_a_word_not_understood_are_never_guessed(): void {
		$r = $this->read( 'remind me on Feb 30 to call' );
		$this->assertTrue( $r['bad_day'] );
		$this->assertSame( '', $r['when'] );
		$r = $this->read( 'remind me fri to call the yard' );
		$this->assertTrue( $r['unclear'] );
		$this->assertSame( '', $r['when'] );
		$this->assertTrue( $this->read( 'remind me on 13/12 to call' )['bad_day'], 'no month 13 for a business that writes the month first' );
	}

	public function test_a_date_in_figures_is_read_the_way_the_business_writes_it(): void {
		$this->assertSame( '2026-12-03', $this->read( 'remind me on 12/3 to call', 15, 'n' )['date'] );
		$this->assertSame( '2027-03-12', $this->read( 'remind me on 12/3 to call', 15, 'j' )['date'] );
		$this->assertSame( '2026-12-25', $this->read( 'remind me on 25/12/2026 to call', 15, 'j' )['date'] );
		// with no order given, the Business Profile's
		$this->option( 'zdz_business_profile', array( 'locale' => array( 'date_format' => 'd/m/Y' ) ) );
		$this->assertSame( '2027-03-12', ZNOTE_Remind::read( 'remind me on 12/3 to call', self::DAY )['date'] );
		$this->option( 'zdz_business_profile', array( 'locale' => array( 'date_format' => 'm/d/Y' ) ) );
		$this->assertSame( '2026-12-03', ZNOTE_Remind::read( 'remind me on 12/3 to call', self::DAY )['date'] );
	}

	public function test_the_jobs_words_are_kept_for_when_no_job_by_that_name_is_found(): void {
		$this->assertSame( 'Bring gloves (the Rivera job)', $this->read( 'remind everyone on the Rivera job to bring gloves' )['body_named'] );
		$this->assertSame( 'Check the side gate (1001 Example Lane)', $this->read( 'remind me at 1001 Example Lane to check the side gate' )['body_named'] );
	}

	public function test_nothing_to_be_reminded_of_leaves_no_words(): void {
		$this->assertSame( '', $this->read( 'remind me' )['body'] );
		$this->assertSame( '', $this->read( 'remind me tomorrow please' )['body'] );
	}

	/* ------------------------------------------------------------------ the business's own words */

	public function test_the_business_is_called_by_its_own_names(): void {
		$ask = 'Hey Example Co, remind me tomorrow to call Sam';
		$this->assertNull( $this->read( $ask ), 'a name the profile does not hold is not taken off' );
		$this->option( 'zdz_business_profile', array( 'identity' => array( 'trading_name' => 'Example Co', 'short_code' => 'EXC' ) ) );
		$this->assertSame( 'Call Sam', $this->read( $ask )['body'] );
		$this->assertSame( 'Call Sam', $this->read( 'EXC remind me tomorrow to call Sam' )['body'] );
	}

	public function test_a_pack_says_who_the_crew_is_and_which_places_are_never_a_job(): void {
		$this->assertNull( $this->read( 'remind the stagehands to bring gloves' ), 'not a word every trade shares' );
		$visit = 'remind me next time I\'m at Example Mart to buy tape';
		$this->assertSame( 'next_visit', $this->read( $visit )['when'] );
		$this->option( 'znote_words', array( 'crew_words' => array( 'stagehands', 'night team' ), 'places' => array( 'Example Mart' ) ) );
		$this->assertSame( array( 'job', 'Bring gloves' ), array( $this->read( 'remind the stagehands to bring gloves' )['who'], $this->read( 'remind the stagehands to bring gloves' )['body'] ) );
		$this->assertSame( 'job', $this->read( 'remind the night team to bring gloves' )['who'] );
		$this->assertSame( '', $this->read( $visit )['when'], 'a shop is not a visit to a job' );
	}

	public function test_the_trades_words_for_things_are_never_a_jobs_name(): void {
		$ask = 'remind me to finish the boiler job';
		$this->assertSame( 'boiler', $this->read( $ask )['name'] );
		$this->option( 'zdz_ask_trade_words', array( 'boiler' ) );
		$this->assertSame( array( '', 'Finish the boiler job' ), array( $this->read( $ask )['name'], $this->read( $ask )['body'] ) );
	}

	public function test_the_regions_street_words_are_streets_too(): void {
		if ( ! class_exists( 'ZDZ_Sealed' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
		}
		$ask = 'remind me to check the gate at 12 Example Straat';
		$this->assertSame( '', $this->read( $ask )['name'] );
		$this->option( 'zdz_street_end_words', array( 'Straat' ) );
		$this->assertSame( '12 Example Straat', $this->read( $ask )['name'] );
	}

	/* ------------------------------------------------------------------ the page's copy of the openings */

	public function test_the_page_is_sent_the_same_openings_in_words_both_can_read(): void {
		$js = ZNOTE_Remind::for_js();
		$this->assertSame( array( 'lead', 'asks', 'openers' ), array_keys( $js ) );
		$this->assertCount( count( ZNOTE_Remind::openers() ), $js['openers'] );
		foreach ( array_merge( array( $js['lead'], $js['asks'] ), array_column( $js['openers'], 0 ) ) as $src ) {
			$this->assertStringStartsWith( '^', $src, 'anchored at the start' );
			$this->assertDoesNotMatchRegularExpression( '/\(\?<|\(\?P|\(\*|\\\\[AzZpPx]|\+\+|\*\+/', $src, 'only what JavaScript reads too: ' . $src );
			$this->assertNotFalse( @preg_match( '~' . $src . '~iu', 'x' ) );
		}
		$this->assertSame( array( 'job', 'me' ), array_values( array_unique( array_column( $js['openers'], 1 ) ) ) );
	}

	/* ------------------------------------------------------------------ the pack */

	public function test_only_plain_words_are_taken_from_a_pack(): void {
		$this->assertSame( 'nursery', ZNOTE_Pack::clean( ' The  Nursery ' ) );
		foreach ( array( 'a|b', '.*', '(x)', 'x', '', str_repeat( 'a', 40 ), array( 'x' ), 7, "it's [ok]" ) as $bad ) {
			$this->assertSame( '', ZNOTE_Pack::clean( $bad ) );
		}
		$this->option( 'znote_words', array( 'crew_words' => array( 'stagehands', 'Stagehands', '.*', 'the stagehands' ), 'places' => 'nonsense' ) );
		$this->assertSame( array( 'stagehands' ), ZNOTE_Pack::words( 'crew_words' ) );
		$this->assertSame( array(), ZNOTE_Pack::words( 'places' ) );
	}
}
