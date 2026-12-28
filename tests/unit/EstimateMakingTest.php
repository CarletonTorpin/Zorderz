<?php
/**
 * Estimates: what a business says about how an estimate is made (ZEST_Making): the days said in words, the line that says
 * where the job is, what is needed before one is made, and the same from an Identity Pack.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-catalog.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-returning-client.php';

final class EstimateMakingTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array( 'zdz_document_conventions' => array( 'ZEST_Making', 'conventions' ) );
		ZDZ_Doc_Conventions::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Doc_Conventions::flush();
	}

	private static function set( string $option, $value ): void {
		$GLOBALS['zdz_test_options'][ $option ] = $value;
		ZDZ_Doc_Conventions::flush();
	}

	/* ------------------------------------------------------------------ days */

	public function test_days_said_in_words_become_that_days_date(): void {
		$on = static function ( string $words, string $today = '2027-03-03', int $first = 1 ): string {   // a Wednesday
			return ZEST_Making::dates( $words, $today, 'n/j/Y', $first );
		};
		$this->assertSame( 'We come 3/4/2027', $on( 'We come tomorrow' ) );
		$this->assertSame( '3/3/2027 or 3/2/2027', $on( 'Today or yesterday' ) );
		$this->assertSame( 'ready 3/9/2027', $on( 'ready next Tuesday' ) );
		$this->assertSame( 'ready 3/10/2027', $on( 'ready next Wednesday' ), 'a week on, never today' );
		$this->assertSame( 'ready 3/3/2027', $on( 'ready this Wednesday' ) );
		$this->assertSame( '3/5/2027', $on( 'this FRIDAY' ) );
		$this->assertSame( 'on 3/6/2027', $on( 'on this weekend' ) );
		$this->assertSame( 'start 3/8/2027', $on( 'start next week' ), 'a week that begins on Monday' );
		$this->assertSame( 'start 3/7/2027', $on( 'start next week', '2027-03-03', 0 ), 'one that begins on Sunday' );
		$this->assertSame( '1/1/2028', $on( 'tomorrow', '2027-12-31' ), 'over the end of a year' );
		$this->assertSame( '04.03.2027', ZEST_Making::dates( 'tomorrow', '2027-03-03', 'd.m.Y' ), 'as the business writes a date' );
		foreach ( array( "today's price", 'next door', 'this side', 'the next one', 'nexttuesday', 'last Tuesday', 'next weekend', 'this week', '' ) as $same ) {
			$this->assertSame( $same, $on( $same ) );
		}
		$this->assertSame( 'tomorrow', ZEST_Making::dates( 'tomorrow', 'soon', 'n/j/Y' ), 'without a day to count from, nothing is guessed' );
	}

	public function test_only_a_business_that_wants_dates_gets_them(): void {
		$GLOBALS['zdz_test_now'] = '2027-03-03 09:00:00';
		$e = array( 'line_items' => array( array( 'description' => 'Visit', 'sub_description' => 'tomorrow', 'notes' => 'tomorrow', 'quantity' => 1 ) ), 'notes' => 'tomorrow', 'reference' => 'tomorrow' );
		$this->assertSame( $e, ZEST_Making::dates_in( $e ) );
		self::set( 'zest_spoken_dates', 'date' );
		$got = ZEST_Making::dates_in( $e );
		$day = ZEST_Making::dates( 'tomorrow', current_time( 'Y-m-d' ), class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y' );
		$this->assertSame( array( $day, $day, $day, 'tomorrow' ), array( $got['line_items'][0]['sub_description'], $got['line_items'][0]['notes'], $got['notes'], $got['reference'] ) );
		unset( $GLOBALS['zdz_test_now'] );
	}

	/* ------------------------------------------------------------------ where the job is */

	public function test_what_is_missing_in_the_location_line_is_filled_in(): void {
		$of = static function ( string $text, string $town = 'Springfield', array $codes = array( 'AB' ), bool $instead = false ): string {
			return ZDZ_Doc_Conventions::complete_location_line( $text, $town, $codes, $instead );
		};
		$this->assertSame( 'Springfield (AB)', $of( '' ) );
		$this->assertSame( 'Northtown (AB)', $of( 'Northtown' ) );
		$this->assertSame( 'Springfield (CD)', $of( '(CD)' ), 'whoever it names is left' );
		$this->assertSame( 'Springfield (AB) Wants it done before the first snow falls', $of( 'Wants it done before the first snow falls' ), 'words that are no town stay behind it' );
		$this->assertSame( 'Springfield (AB) 12 Hill Road', $of( '12 Hill Road - (AB)' ), 'a street is no town' );
		foreach ( array( 'Northtown  -  (CD) back gate', '12 Hill Road, Springfield - (AB & CD)', 'northtown (cd)' ) as $whole ) {
			$this->assertSame( $whole, $of( $whole ), 'one with both comes back letter for letter' );
		}
		$this->assertSame( '(AB)', $of( '', '' ), 'no town to give' );
		$this->assertSame( '(AB)', $of( '', 'Unknown' ) );
		$this->assertSame( 'Springfield', $of( '', 'Springfield', array() ), 'nobody to name' );
		$this->assertSame( 'Northtown (EF) back gate', $of( 'Northtown - (CD) back gate', 'Springfield', array( 'EF' ), true ), 'given to somebody else' );
	}

	public function test_the_line_is_the_businesss_and_nothing_happens_without_it(): void {
		$items = array( array( 'description' => 'Widget', 'sub_description' => '', 'quantity' => 1, 'unit_price' => 5 ) );
		$this->assertSame( $items, ZEST_Making::complete_location( $items, 'Springfield', 'AB' ) );
		self::set( 'zest_location_line', array( 'name' => '', 'complete' => true ) );
		$this->assertSame( $items, ZEST_Making::complete_location( $items, 'Springfield', 'AB' ), 'its estimates begin with no such line' );
		self::set( 'zest_location_line', array( 'name' => 'Job site', 'also' => array( 'Site' ), 'complete' => false ) );
		$this->assertSame( $items, ZEST_Making::complete_location( $items, 'Springfield', 'AB' ), 'the line is there on the paper, and not filled in' );
		$this->assertSame( array( 'Job site', 'Widget' ), array_column( ZDZ_Doc_Conventions::apply_leading_lines( $items ), 'description' ) );
		self::set( 'zest_location_line', array( 'name' => 'Job site', 'also' => array( 'Site' ), 'complete' => true ) );
		$this->assertSame( 'Springfield (AB)', ZEST_Making::complete_location( $items, 'Springfield', 'AB' )[0]['sub_description'] );
		$own = array( array( 'description' => 'SITE', 'sub_description' => 'Northtown', 'quantity' => 1, 'unit_price' => 0 ), $items[0] );
		$got = ZEST_Making::complete_location( $own, 'Springfield', 'AB & CD' );
		$this->assertSame( array( 2, 'Northtown (AB & CD)' ), array( count( $got ), $got[0]['sub_description'] ), 'the line as it was read, by its other name' );
		self::set( 'zdz_document_conventions', array( 'estimate' => array( 'leading' => array( array( 'id' => 'location', 'description' => 'Location' ) ) ) ) );
		$this->assertSame( array( 'Location' ), array_column( ZDZ_Doc_Conventions::get( 'estimate.leading' ), 'description' ), 'conventions that have one already keep it' );
	}

	/* ------------------------------------------------------------------ what is needed */

	public function test_what_a_priced_estimate_needs(): void {
		$was = 'This estimate needs a valid email address to create and deliver the customer document.';
		$this->assertSame( array( '', $was ), array( ZEST_Making::missing( 'a@example.com', '' ), ZEST_Making::missing( '', '' ) ), 'as before' );
		self::set( 'zest_required', 'email_phone' );
		$this->assertSame( '', ZEST_Making::missing( 'a@example.com', '555-0100' ) );
		$this->assertStringContainsString( 'phone', ZEST_Making::missing( 'a@example.com', 'none' ) );
		$this->assertStringContainsString( 'email address and a phone', ZEST_Making::missing( '', '' ) );
		$this->assertSame( $was, ZEST_Making::missing( '', '555-0100' ) );
		self::set( 'zest_required', 'nonsense' );
		$this->assertSame( '', ZEST_Making::missing( 'a@example.com', '' ), 'a value nobody knows is the usual one' );
		$this->assertFalse( ZEST_Making::sellers_may_zero() );
	}

	/* ------------------------------------------------------------------ the pack */

	public function test_the_pack_sets_every_one_of_them_and_refuses_what_it_cannot_read(): void {
		$p = ZEST_Pack::plan( array(
			'document-conventions' => array( 'estimate' => array( 'sizes_on_paper' => 'team_only', 'size_names' => array( '60x40 cotton' ), 'line_notes_on_paper' => true, 'spoken_dates_as_dates' => true, 'location_line' => array( 'name' => 'Location', 'also' => array( 'Property location' ), 'complete' => true, 'format' => '{locality} / {initials}' ) ) ),
			'rules'                => array( 'estimates' => array( 'zero_by' => 'sellers', 'required' => array( 'phone', 'email' ) ) ),
		) );
		$this->assertSame( array( array(), array() ), array( $p['refused'], $p['unconsumed'] ) );
		$this->assertSame( array(
			'zest_zero_by' => 'sellers', 'zest_required' => 'email_phone', 'zest_sizes_on_paper' => 'team_only', 'zest_size_names' => array( '60x40 cotton' ), 'zest_line_notes' => 'paper', 'zest_spoken_dates' => 'date',
			'zest_location_line' => array( 'name' => 'Location', 'also' => array( 'Property location' ), 'complete' => true, 'format' => '{locality} / {initials}', 'note_sep' => '' ),
		), $p['writes'] );
		foreach ( array_keys( $p['writes'] ) as $o ) {
			$this->assertArrayHasKey( $o, ZEST_Pack::snapshot(), 'a revert puts it back' );
		}
		self::set( 'zest_location_line', $p['writes']['zest_location_line'] );
		$this->assertSame( 'Springfield / AB', ZDZ_Doc_Conventions::build_location_line( 'Springfield', array( 'AB' ) ) );

		$p = ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'stub_line' => array( 'name' => 'Visit', 'text' => 'Prices follow.' ) ) ) ) );
		$this->assertSame( array( 'zest_stub_line' => array( 'name' => 'Visit', 'text' => 'Prices follow.' ) ), $p['writes'] );
		$this->assertSame( 'To be priced', ZEST_Making::stub_line()['name'] );
		self::set( 'zest_stub_line', $p['writes']['zest_stub_line'] );
		$this->assertSame( 'Visit', ZEST_Making::stub_line()['name'] );
		$this->assertCount( 1, ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'stub_line' => array( 'text' => 'no name' ) ) ) ) )['refused'] );

		$bad = ZEST_Pack::plan( array(
			'document-conventions' => array( 'estimate' => array( 'sizes_on_paper' => 'never', 'size_names' => array( 'cotton' ), 'line_notes_on_paper' => 'yes', 'spoken_dates_as_dates' => 1, 'location_line' => array( 'name' => 'Location', 'format' => '{town}' ) ) ),
			'rules'                => array( 'estimates' => array( 'zero_by' => 'everybody', 'required' => array( 'phone' ) ) ),
		) );
		$this->assertSame( array( array(), 7 ), array( $bad['writes'], count( $bad['refused'] ) ) );
	}

	public function test_how_far_back_an_estimate_without_prices_is_asked_about(): void {
		$this->assertSame( array( 'days' => 180, 'places' => array() ), ZEST_Making::same(), 'as it comes' );
		$p = ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'same_customer' => array( 'days' => 30, 'many_places' => array( 'Property management', ' property  management ', 'Housing' ) ) ) ) ) );
		$this->assertSame( array( array(), array() ), array( $p['refused'], $p['unconsumed'] ) );
		$this->assertSame( array( 'zest_same_customer' ), array_keys( $p['writes'] ) );
		$this->assertArrayHasKey( 'zest_same_customer', ZEST_Pack::snapshot(), 'a revert puts it back' );
		self::set( 'zest_same_customer', $p['writes']['zest_same_customer'] );
		$this->assertSame( 30, ZEST_Making::same()['days'] );
		self::set( 'zest_same_customer', array( 'days' => '0', 'places' => 'Property management, Housing association' ) );
		$this->assertSame( array( 'days' => 0, 'places' => array( 'Property management', 'Housing association' ) ), ZEST_Making::same(), 'the settings page sends one line of words' );
		foreach ( array( array( 'days' => -1 ), array( 'days' => 'soon' ), array( 'days' => 4000 ), 'never' ) as $bad ) {
			$this->assertCount( 1, ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'same_customer' => $bad ) ) ) )['refused'] );
		}
	}

	public function test_a_returning_customers_record_stays_unless_the_business_says_so(): void {
		$this->assertFalse( ZEST_Returning_Client::on() );
		$p = ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'returning_customer' => 'update' ) ) ) );
		$this->assertSame( array( array( 'zest_returning_client' => 'update' ), array(), array() ), array( $p['writes'], $p['refused'], $p['unconsumed'] ) );
		$this->assertArrayHasKey( 'zest_returning_client', ZEST_Pack::snapshot() );
		$this->assertCount( 1, ZEST_Pack::plan( array( 'rules' => array( 'estimates' => array( 'returning_customer' => true ) ) ) )['refused'] );
	}
}
