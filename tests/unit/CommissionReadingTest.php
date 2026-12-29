<?php
/**
 * Commission's words for reading an invoice (ZCC_Reading), and the coverage of a month (ZCC_Coverage).
 *
 *   - A line at no price that only says something is quiet; one that names something is not. A business adds its own words.
 *   - Work done again that the business sells is a list of verbs that begin with "re"; anything else in it is left out.
 *   - The look-back is 75 days until an administrator or an Identity Pack says otherwise; a filter has the last word.
 *   - Initials without brackets are a hint for a person: one person's only, never a reserved word, and never paid.
 *
 * @package Zorderz\Commission
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
}

final class CommissionReadingTest extends TestCase {

	private const OPTIONS = array( 'zcc_quiet_words', 'zcc_work_again', 'zcc_location_items', 'zcc_places', 'zcc_product_context_words', 'zcc_ai_rules', 'zcc_payment_lookback' );

	private $kept = array();

	protected function setUp(): void {
		foreach ( self::OPTIONS as $o ) {
			$this->kept[ $o ] = $GLOBALS['zdz_test_options'][ $o ] ?? null;
			unset( $GLOBALS['zdz_test_options'][ $o ] );
		}
		unset( $GLOBALS['zdz_test_filters']['zcc_payment_lookback_days'], $GLOBALS['zdz_test_filters']['zcc_quiet_words'] );
		ZCC_Places::flush();
	}

	protected function tearDown(): void {
		foreach ( $this->kept as $o => $v ) {
			unset( $GLOBALS['zdz_test_options'][ $o ] );
			if ( null !== $v ) {
				$GLOBALS['zdz_test_options'][ $o ] = $v;
			}
		}
		unset( $GLOBALS['zdz_test_filters']['zcc_payment_lookback_days'] );
		ZCC_Places::flush();
	}

	public function test_a_remark_at_no_price_is_quiet_and_an_item_is_not(): void {
		foreach ( array( 'Tax and installation included', 'tax & install incl.', 'Tax & install', 'See notes', 'No charge', 'N/C', 'Location: Springfield', 'Receipt: https://example.com/r/1', 'Links' ) as $said ) {
			$this->assertTrue( ZCC_Reading::is_quiet( $said ), $said );
		}
		foreach ( array( 'Table lamp', 'Taxi', 'Incline bench', 'Blinking light', '' ) as $thing ) {
			$this->assertFalse( ZCC_Reading::is_quiet( $thing ), $thing );
		}
		$GLOBALS['zdz_test_options']['zcc_quiet_words'] = array( 'thank you' );
		$this->assertTrue( ZCC_Reading::is_quiet( 'Thank you, Alex' ) );
	}

	public function test_the_location_item_has_the_business_s_own_names_too(): void {
		$this->assertTrue( ZCC_FreshBooks::is_location_item( 'Location:' ) );
		$this->assertFalse( ZCC_FreshBooks::is_location_item( 'Site address' ) );
		$GLOBALS['zdz_test_options']['zcc_location_items'] = array( 'Site address' );
		$this->assertTrue( ZCC_FreshBooks::is_location_item( 'site address' ) );
		$this->assertTrue( ZCC_FreshBooks::is_location_item( 'loc.' ), 'the common ones stay' );
	}

	public function test_the_look_back_is_a_setting(): void {
		$this->assertSame( 75, ZCC_Coverage::lookback_days() );
		ZCC_Reading::save( array( 'lookback_days' => '120', 'places' => "Springfield\nspringfield\n\n Northtown ", 'ai_rules' => 'A sample is not a sale.' ) );
		$this->assertSame( 120, ZCC_Coverage::lookback_days() );
		$this->assertSame( array( 'springfield', 'Northtown' ), ZCC_Reading::words( 'places' ) );
		$this->assertContains( 'northtown', ZCC_Places::places() );
		$this->assertSame( array( 'A sample is not a sale.' ), ZCC_Reading::words( 'ai_rules' ) );
		ZCC_Reading::save( array( 'lookback_days' => '-4' ) );
		$this->assertSame( 120, ZCC_Coverage::lookback_days(), 'what is no number of days changes nothing' );
		$GLOBALS['zdz_test_filters']['zcc_payment_lookback_days'] = static function () { return 400; };
		$this->assertSame( 400, ZCC_Coverage::lookback_days() );
	}

	public function test_the_work_done_again_that_is_sold_is_a_list_of_verbs(): void {
		$this->assertSame( array(), ZCC_Reading::words( 'work_again' ), 'nothing until the business says so' );
		ZCC_Reading::save( array( 'work_again' => "rekey\nRekey\nre-glaze\nrepair 7 locks\ninstall\n.*\n" ) );
		$this->assertSame( array( 'Rekey', 're-glaze' ), ZCC_Reading::words( 'work_again' ) );
		$plan = ZCC_Reading::plan( array( 'commission.work_again' => array( 'rekey', 'retile' ) ) );
		$this->assertSame( array( array( 'zcc_work_again' ), array() ), array( array_column( $plan['writes'], 'option' ), $plan['refused'] ) );
		foreach ( array( array( 'rekey', 'install' ), array(), 'locks' ) as $wrong ) {
			$plan = ZCC_Reading::plan( array( 'commission.work_again' => $wrong ) );
			$this->assertSame( array( array(), array( 'commission.work_again' ) ), array( $plan['writes'], array_column( $plan['refused'], 'path' ) ), wp_json_encode( $wrong ) );
		}
	}

	public function test_an_identity_pack_brings_the_words(): void {
		$c = ZCC_Reading::register_pack( array() );
		$this->assertSame( array( 'rules' ), $c['commission-reading']['files'] );
		$plan = ZCC_Reading::plan( array( 'commission.quiet_words' => array( 'thank you' ), 'commission.lookback_days' => 90, 'commission.places' => array() ) );
		$this->assertSame( array( 'zcc_quiet_words', 'zcc_payment_lookback' ), array_column( $plan['writes'], 'option' ) );
		$this->assertSame( array( 'commission.places' ), array_column( $plan['refused'], 'path' ) );
		$plan = ZCC_Reading::plan( array( 'commission.lookback_days' => 'soon' ) );
		$this->assertSame( array(), $plan['writes'] );
	}

	public function test_initials_without_brackets_are_a_hint_of_one_person(): void {
		$team = array( 'AL', 'JO', 'AS' );
		$this->assertSame( 'AL', ZCC_FreshBooks::initials_in( 'Springfield, al - scheduled', $team ) );
		$this->assertSame( '', ZCC_FreshBooks::initials_in( 'AL and JO', $team ), 'two people: no hint' );
		$this->assertSame( '', ZCC_FreshBooks::initials_in( '(AL) scheduled', $team ), 'a code in brackets is a code' );
		$this->assertSame( '', ZCC_FreshBooks::initials_in( 'QX scheduled', $team ), 'nobody on the roster' );
		$this->assertSame( '', ZCC_FreshBooks::initials_in( 'AL scheduled', array() ) );
	}

	public function test_the_coverage_of_some_invoices(): void {
		$inv = static function ( array $f ): array {
			return $f + array( 'salesperson_codes' => array(), 'total_amount' => 0.0, 'date_completed' => '2026-01-01', 'date_paid' => '', 'initials_only' => '' );
		};
		$c = ZCC_Coverage::snapshot( array(
			$inv( array( 'salesperson_codes' => array( 'AL' ), 'total_amount' => 111.0, 'date_paid' => '2026-01-10' ) ),
			$inv( array( 'total_amount' => 222.0, 'date_paid' => '2026-03-05', 'initials_only' => 'JO' ) ),
			$inv( array( 'total_amount' => 333.0 ) ),
		), '2026-04-01' );
		$this->assertSame( array( 3, 1, 2, 555.0, 1 ), array( $c['fetched'], $c['attributed'], $c['unattributed'], $c['unattributed_rev'], $c['initials_only'] ) );
		$this->assertSame( array( 75, 1, 1, 90 ), array( $c['lookback_days'], $c['gap_near_floor'], $c['gap_over_floor'], $c['max_gap_days'] ), 'paid after 63 days is near; open for 90 is over' );
	}
}
