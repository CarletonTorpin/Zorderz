<?php
/**
 * Which customers a lead search looks up, asked from the site's own copy first (ZL_Copy_Shortlist): what is asked, when the
 * answer is trusted, who is looked up besides it, how a billing address is checked, and what a person is told.
 *
 * The whole search with a copy is tests/unit/test-leads-copy-first.php; the read itself is LeadShortlistTest.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-choices.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-lead-groups.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-copy-shortlist.php';

final class LeadsCopyShortlistTest extends TestCase {

	const NOW = 1781535600; // 2026-06-15 15:00:00 UTC

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		ZL_Copy_Shortlist::$now      = self::NOW;
		ZL_Copy_Shortlist::$invoker  = null;
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		ZL_Copy_Shortlist::$now     = null;
		ZL_Copy_Shortlist::$invoker = null;
	}

	/** The read's answer when the copy was used. */
	private static function used( array $ids, array $more = array() ): array {
		return $more + array( 'success' => true, 'used' => true, 'reason' => '', 'customer_ids' => $ids, 'matched' => count( $ids ), 'all_years' => 0, 'unplaced_ids' => array(),
			'unplaced_town_ids' => array(), 'unplaced_zip_ids' => array(), 'recent' => array(), 'recent_cut' => '2026-06-13 14:30:00', 'recent_capped' => false,
			'places' => array( 'Northtown' ), 'places_unread' => array(), 'places_unknown' => array(), 'read_as' => array(), 'left_out' => array(), 'steps' => array( 'Northtown' => 1 ),
			'as_of' => '2026-06-15 14:30:00', 'source_line' => 'Complete up to 2:30 pm.' );
	}

	public function test_what_can_be_narrowed_and_the_switch(): void {
		$this->assertTrue( ZL_Copy_Shortlist::wanted( array( 'city_zip_filter' => ' Northtown ' ) ) );
		$this->assertTrue( ZL_Copy_Shortlist::wanted( array( 'spend_min' => 1 ) ) );
		$this->assertTrue( ZL_Copy_Shortlist::wanted( array( 'spend_max' => '5000' ) ) );
		$this->assertFalse( ZL_Copy_Shortlist::wanted( array( 'city_zip_filter' => ' , ', 'spend_min' => 0 ) ) );
		$this->assertFalse( ZL_Copy_Shortlist::wanted( array( 'product_filter' => 'widgets', 'spend_min' => 'lots' ) ) );
		$this->assertTrue( ZL_Copy_Shortlist::enabled(), 'on unless switched off' );
		foreach ( array( 'off', 'OFF ', '0', 'no', 'false' ) as $v ) {
			$GLOBALS['zdz_test_options']['zl_copy_first'] = $v;
			$this->assertFalse( ZL_Copy_Shortlist::enabled(), $v );
		}
		$GLOBALS['zdz_test_options']['zl_copy_first'] = 'on';
		$this->assertTrue( ZL_Copy_Shortlist::enabled() );
	}

	public function test_it_asks_with_the_searchs_own_filters(): void {
		$asked = null;
		ZL_Copy_Shortlist::$invoker = function ( $verb, $args ) use ( &$asked ) {
			$asked = array( $verb, $args );
			return self::used( array( 80101 ) );
		};
		$r = ZL_Copy_Shortlist::ask( array( 'city_zip_filter' => 'Northtown, 12345 , ,West Springfield', 'spend_min' => '2000', 'spend_max' => 5000.0 ), 730 );
		$this->assertTrue( $r['used'] );
		$this->assertSame( array( 'ledger.lead_customers', array( 'places' => array( 'Northtown', '12345', 'West Springfield' ), 'spend_min' => 2000.0, 'spend_max' => 5000.0, 'date_min' => '2024-06-15' ) ), $asked );
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-freshbooks.php' );
		$this->assertGreaterThanOrEqual( 1, substr_count( $src, 'ZL_Choices::since( $days )' ), 'the billing read works its first day out the same way' );
		$this->assertSame( '1970-01-01', ZL_Copy_Shortlist::date_min( ZL_Choices::ALL_HISTORY, self::NOW ), 'all history has no first day' );
	}

	public function test_it_is_not_asked_when_off_or_with_nothing_to_narrow_by(): void {
		ZL_Copy_Shortlist::$invoker = function () { throw new LogicException( 'must not be asked' ); };
		$r = ZL_Copy_Shortlist::ask( array( 'product_filter' => 'widgets' ), 730 );
		$this->assertSame( array( false, 'no town, postal code or spend range to narrow by' ), array( $r['used'], $r['reason'] ) );
		$GLOBALS['zdz_test_options']['zl_copy_first'] = 'off';
		$r = ZL_Copy_Shortlist::ask( array( 'city_zip_filter' => 'Northtown' ), 730 );
		$this->assertSame( array( false, 'searching the site\'s copy first is switched off' ), array( $r['used'], $r['reason'] ) );
	}

	public function test_a_failure_is_not_an_empty_answer(): void {
		ZL_Copy_Shortlist::$invoker = function () { throw new RuntimeException( 'made-up failure' ); };
		$this->assertSame( array( 'used' => false, 'reason' => 'the site\'s copy could not answer' ), ZL_Copy_Shortlist::ask( array( 'spend_min' => 100 ), 30 ) );
		ZL_Copy_Shortlist::$invoker = null;   // no registry here
		if ( ! class_exists( 'ZDZ_Capabilities', false ) ) {
			$this->assertSame( 'this site keeps no copy that can be asked', ZL_Copy_Shortlist::ask( array( 'spend_min' => 100 ), 30 )['reason'] );
		}
		foreach ( array(
			array( 'x', 'the site\'s copy did not answer' ),
			array( null, 'the site\'s copy did not answer' ),
			array( array( 'success' => false, 'missing' => true ), 'this site keeps no copy that can be asked' ),
			array( array( 'success' => false ), 'the site\'s copy could not answer' ),
			array( array( 'success' => false, 'denied' => true, 'reason' => 'kiosk' ), 'the site\'s copy is not available on this account' ),
			array( array( 'success' => true, 'denied' => true, 'reason' => 'tier' ), 'the site\'s copy is not available on this account' ),
			array( array( 'success' => true, 'customer_ids' => array( 1 ) ), 'the site\'s copy was not used' ),
			array( array( 'success' => true, 'used' => false, 'reason' => 'viewer' ), 'only owners and administrators search from the site\'s copy for now' ),
			array( array( 'success' => true, 'used' => false, 'reason' => 'not fresh' ), 'the site\'s copy has not caught up in the last 3 hours' ),
			array( array( 'success' => true, 'used' => false, 'reason' => '<b>odd</b>' ), 'the site\'s copy was not used' ),
			array( array( 'success' => true, 'used' => false, 'reason' => 'places not read', 'places_unread' => array( '8010', '12345 Northtown' ) ), 'the site\'s copy could not read the location "8010, 12345 Northtown"' ),
		) as $case ) {
			$this->assertSame( array( 'used' => false, 'reason' => $case[1] ), ZL_Copy_Shortlist::read_answer( $case[0], array( 'Northtown' ) ) );
		}
	}

	public function test_every_reason_of_the_read_has_words(): void {
		foreach ( array( 'off', 'viewer', 'not complete', 'not fresh', 'recent window', 'before the copy', 'no window', 'read failed', 'too many matches', 'places not read', 'nothing to narrow' ) as $why ) {
			$this->assertNotSame( 'the site\'s copy was not used', ZL_Copy_Shortlist::reason_words( $why ), $why );
		}
	}

	public function test_an_answer_that_did_not_read_the_place_is_not_trusted(): void {
		$this->assertFalse( ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'places' => array() ) ), array( 'Northtown' ) )['used'] );
		$this->assertFalse( ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'places_unread' => array( 'x' ) ) ), array( 'Northtown' ) )['used'] );
		$this->assertTrue( ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'places' => array() ) ), array() )['used'], 'a spend-only search names no place' );
	}

	public function test_the_answer_read(): void {
		$r = ZL_Copy_Shortlist::read_answer( self::used( array( 80101, '80102', 0, -3, 'x', 1.5, null ), array( 'all_years' => 4, 'places_unknown' => array( 'Nortown' ),
			'unplaced_ids' => array( 80104, 80106, 80101 ), 'unplaced_town_ids' => array( 80104, 80101 ), 'unplaced_zip_ids' => array( 80106 ), 'recent' => array( '1001' => '2026-06-15 08:00:00' ) ) ), array( 'Northtown' ) );
		$this->assertSame( array( 80101, 80102 ), array_keys( $r['ids'] ), 'customer numbers only' );
		$this->assertSame( array( 2, 4, array( 'Nortown' ) ), array( $r['matched'], $r['all_years'], $r['places_unknown'] ) );
		$this->assertSame( array( array( 80104, 80106 ), array( 80104 ), array( 80106 ) ), array( array_keys( $r['unplaced'] ), array_keys( $r['unplaced_town'] ), array_keys( $r['unplaced_code'] ) ), 'by kind; one that matched is not among them' );
		$bad = ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'recent_cut' => '[hidden]' ) ), array( 'Northtown' ) );
		$this->assertSame( array( true, '0000-00-00 00:00:00' ), array( $bad['recent_capped'], $bad['recent_cut'] ), 'a cut that is not a time: every changed invoice is checked, never none' );
		$none = ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'recent_cut' => '' ) ), array( 'Northtown' ) );
		$this->assertSame( array( false, '' ), array( $none['recent_capped'], $none['recent_cut'] ), 'no cut stays no cut' );
	}

	private static function invoices( array $updated ): array {
		$out = array();
		foreach ( $updated as $customer => $when ) {
			$out[ $customer ] = array( array( 'invoiceid' => $customer - 79100, 'updated' => $when ) );
		}
		return $out;
	}

	public function test_who_is_looked_up_besides_the_copys_customers(): void {
		$grouped = self::invoices( array(
			80101 => '2026-06-15 08:00:00',   // matched
			80102 => '2026-06-15 08:00:00',   // the copy holds it as it is
			80103 => '2026-06-15 14:00:00',   // the copy does not
			80104 => '2025-06-01 08:00:00',   // no town on an invoice of theirs
			80105 => '',                      // its time is not known: taken as held
			80106 => '2025-06-01 08:00:00',   // no postal code on an invoice of theirs
		) );
		$terms = array( 'Northtown', '12345' );
		$res   = ZL_Copy_Shortlist::read_answer( self::used( array( 80101 ), array( 'unplaced_town_ids' => array( 80104, 99999 ), 'unplaced_zip_ids' => array( 80106 ), 'recent' => array( '1002' => '2026-06-15 08:00:00', '1003' => '2026-06-14 08:00:00' ) ) ), $terms );
		$this->assertSame( array( 80104 => array( 'Northtown' ), 80106 => array( '12345' ), 80103 => $terms ), ZL_Copy_Shortlist::extras( $grouped, $res, $terms ), 'each against the kind of place it could not be judged by; a newer invoice against all' );
		$this->assertSame( array( 80104 ), array_keys( ZL_Copy_Shortlist::extras( $grouped, array( 'recent_cut' => '' ) + $res, array( 'Northtown' ) ) ), 'no cut, no guess about newer invoices; no postal code asked, none checked' );
		$this->assertSame( array( 80104, 80102, 80103 ), array_keys( ZL_Copy_Shortlist::extras( $grouped, array( 'recent_capped' => true ) + $res, array( 'Northtown' ) ) ), 'too many changes to list: every one since the cut is checked' );
		$this->assertSame( array( 80103 => array() ), ZL_Copy_Shortlist::extras( $grouped, $res, array() ), 'a spend search: a newer invoice, no place' );
		$this->assertSame( array( 80101, 80103 ), array_keys( ZL_Copy_Shortlist::keep( $grouped, array( '80101' => true, 80103 => true, 5 => true ) ) ), 'keep(): numbers as numbers or as text' );
	}

	public function test_times_are_compared_in_the_copys_form(): void {
		$this->assertSame( '2026-06-15 08:00:00', ZL_Copy_Shortlist::utc( '2026-06-15 08:00:00' ) );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), ZL_Copy_Shortlist::utc( self::NOW ) );
		foreach ( array( '', null, 'soon', array() ) as $v ) {
			$this->assertSame( '', ZL_Copy_Shortlist::utc( $v ) );
		}
	}

	/** @return array<string,array> address, places, steps, in one of them? */
	public static function addresses(): array {
		$whole = array( 'Northtown' => 1, 'St. Sample' => 1 );
		return array(
			'the town'                                 => array( 'Northtown, XX 12345', array( 'Northtown' ), $whole, true ),
			'a longer name that ends with it'          => array( 'West Northtown, XX 12345', array( 'Northtown' ), $whole, false ),
			'the same, typed in capitals'              => array( 'West Northtown, XX 12345', array( 'Northtown', 'NORTHTOWN' ), $whole, false ),
			'capitals'                                 => array( 'NORTHTOWN, XX', array( 'northtown' ), $whole, true ),
			'a note after it'                          => array( 'Northtown (West side)', array( 'Northtown' ), $whole, true ),
			'a code after it'                          => array( 'Northtown - 4', array( 'Northtown' ), $whole, true ),
			'a full stop, a no-break space'            => array( "Northtown.\u{00A0}, XX", array( 'Northtown' ), $whole, true ),
			'no comma, a postal code'                  => array( 'Northtown 12345', array( 'Northtown' ), $whole, true ),
			'punctuation in the name'                  => array( 'St Sample, XX', array( 'St. Sample' ), $whole, true ),
			'a town the copy does not know whole'      => array( 'West Northtown, XX', array( 'Northtown' ), array(), true ),
			'read loosely by the copy'                 => array( 'West Northtown, XX', array( 'Northtown' ), array( 'Northtown' => 3 ), true ),
			'a postal code'                            => array( 'Sampletown, XX 12345', array( '12345' ), array(), true ),
			'a postal code and four more'              => array( 'Sampletown, XX 12345-6789', array( '12345' ), array(), true ),
			'asked with four more'                     => array( 'Sampletown, XX 12345', array( '12345-6789' ), array(), true ),
			'another postal code'                      => array( 'Sampletown, XX 12346', array( '12345' ), array(), false ),
			'one that is part of a longer number'      => array( 'Sampletown, XX 123456', array( '12345' ), array(), false ),
			'letters and digits, a space or none'      => array( 'Sampletown AB12CD', array( 'ab1 2cd' ), array(), true ),
			'the first part of a two-part code'        => array( 'Sampletown AB1 2CD', array( 'AB1' ), array(), true ),
			'not a longer first part'                  => array( 'Sampletown AB12 3CD', array( 'AB1' ), array(), false ),
			'one place of several'                     => array( 'Sampletown, XX', array( '12345', '', 'Sampletown' ), $whole, true ),
			'no address'                               => array( '', array( 'Northtown' ), $whole, false ),
			'no place asked for'                       => array( 'Anywhere', array(), array(), true ),
		);
	}

	/** @dataProvider addresses */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'addresses' )]
	public function test_a_billing_address_is_checked( string $address, array $places, array $steps, bool $in ): void {
		$this->assertSame( $in, ZL_Copy_Shortlist::billing_ok( $address, $places, $steps ) );
	}

	public function test_what_a_person_is_told(): void {
		$this->assertSame( 'location "Northtown", spend $2,000 or more, last 730 days', ZL_Copy_Shortlist::applied( array( 'city_zip_filter' => 'Northtown', 'spend_min' => 2000, 'spend_max' => 5000 ), 730 ), 'the copy applies no highest spend, so none is named' );
		$res = ZL_Copy_Shortlist::read_answer( self::used( array(), array( 'all_years' => 3, 'places_unknown' => array( 'Nortown' ) ) ), array( 'Northtown' ) );
		$this->assertSame( 'The site\'s copy of the billing system has no customer with paid invoices for: location "Northtown". Over all years there are 3: try a longer lookback. No paid jobs in the copy for: Nortown. Complete up to 2:30 pm. An invoice entered or paid after that is not in it yet. Nothing was looked up in the billing system or the CRM.',
			ZL_Copy_Shortlist::none_message( $res, 'location "Northtown"' ) );
		$this->assertStringNotContainsString( 'longer lookback', ZL_Copy_Shortlist::none_message( $res, 'x', 1000.0 ), 'with a highest spend, a longer lookback can only push a customer over it' );
		$this->assertStringContainsString( 'there is 1:', ZL_Copy_Shortlist::none_message( array( 'all_years' => 1 ), 'x' ) );
		$res = ZL_Copy_Shortlist::read_answer( self::used( array( 1, 2, 3 ), array( 'read_as' => array( 'Spring' => array( 'Springfield' ) ), 'left_out' => array( 'Northtown' => array( 'West Northtown' ) ) ) ), array( 'Northtown' ) );
		$notes = ' "Spring" was read as Springfield. "Northtown" is the town itself, not West Northtown. Complete up to 2:30 pm.';
		$this->assertSame( 'The site\'s copy found 3 matching customers: looking up 2, plus 1 to check by billing address.' . $notes, ZL_Copy_Shortlist::used_message( $res, 2, 1 ) );
		$this->assertSame( 'The site\'s copy found 3 matching customers; the billing system returned paid invoices in this lookback for 2, plus 4 with an invoice newer than the copy. All of them were checked.' . $notes, ZL_Copy_Shortlist::end_words( $res, 2, 4, false ) );
		$this->assertStringNotContainsString( 'plus', ZL_Copy_Shortlist::used_message( $res, 3, 0 ) );
		$this->assertSame( 'Every customer was checked (why).', ZL_Copy_Shortlist::unused_words( 'why' ) );
		$GLOBALS['zdz_test_filters']['zdz_system_of_record_label'] = function () { return 'Example Books'; };
		$this->assertStringContainsString( 'copy of Example Books has', ZL_Copy_Shortlist::none_message( $res, 'x' ), 'a site may name its billing system' );
	}
}
