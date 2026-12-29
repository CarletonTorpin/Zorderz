<?php
/**
 * Leads: what a business decides about its searches (ZL_Choices), and places and phones the way its country writes them
 * (ZL_Place).
 *
 *   - a customer's spending scores beside the middle customer of the search, whatever the currency; a business's own four
 *     amounts replace that;
 *   - "All history" has no first day, and a longer look-back than any offered is all history too;
 *   - invoice lines that are no purchase are known by whole words, the business's own when it wrote a list;
 *   - an Identity Pack writes all of it, and says why it refuses a value.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-postcode.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-choices.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-place.php';

final class LeadsChoicesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
	}

	/* ── how large a customer is ── */

	public function test_spending_counts_beside_the_middle_customer(): void {
		$middle = ZL_Choices::middle( array( 300, 0, 100, '200', null ) );
		$this->assertSame( 200.0, $middle, 'whoever spent nothing is left out' );
		$this->assertSame( 150.0, ZL_Choices::middle( array( 100, 200 ) ), 'of two, half way' );
		$points = static function ( $spent ) use ( $middle ) { return ZL_Choices::value_points( $spent, $middle ); };
		$this->assertSame( array( 25, 20, 15, 10, 5 ), array_map( $points, array( 800, 400, 200, 100, 99 ) ) );
		$this->assertSame( array( 25, 20, 15, 10, 5 ), array_map( static function ( $s ) use ( $middle ) { return ZL_Choices::value_points( $s * 150, $middle * 150 ); }, array( 800, 400, 200, 100, 99 ) ), 'the same in a currency with larger numbers' );
		$this->assertSame( 5, ZL_Choices::value_points( 800, ZL_Choices::middle( array() ) ), 'nobody spent anything' );
	}

	public function test_a_businesss_own_amounts_come_first(): void {
		$GLOBALS['zdz_test_options']['zl_score_value_steps'] = '100, 400, 200, 300';
		$this->assertSame( array( 400.0, 300.0, 200.0, 100.0 ), array_map( 'floatval', ZL_Choices::steps() ), 'in any order' );
		$this->assertSame( array( 25, 20, 5 ), array( ZL_Choices::value_points( 400, 9999.0 ), ZL_Choices::value_points( 399, 9999.0 ), ZL_Choices::value_points( 99, 9999.0 ) ) );
		foreach ( array( '100, 200, 300', '100, 100, 200, 300', '0, 1, 2, 3', 'a, b, c, d', '' ) as $bad ) {
			$GLOBALS['zdz_test_options']['zl_score_value_steps'] = $bad;
			$this->assertSame( array(), ZL_Choices::steps(), $bad );
		}
	}

	/* ── how far back ── */

	public function test_a_look_back_and_all_history(): void {
		$now = 1781535600; // 2026-06-15 15:00:00 UTC
		$this->assertSame( '2024-06-15', ZL_Choices::since( 730, $now ) );
		$this->assertSame( '1970-01-01', ZL_Choices::since( ZL_Choices::ALL_HISTORY, $now ) );
		$this->assertSame( ZL_Choices::LOOKBACK, ZL_Choices::lookback(), 'until somebody chooses' );
		$GLOBALS['zdz_test_options']['zl_lookback_days'] = 9999;
		$this->assertSame( ZL_Choices::ALL_HISTORY, ZL_Choices::lookback(), 'longer than any offered: all history' );
		$this->assertArrayHasKey( ZL_Choices::lookback(), ZL_Choices::lookbacks(), 'so the settings page shows it chosen' );
	}

	/* ── lines that are no purchase ── */

	public function test_ignored_lines_are_whole_words(): void {
		foreach ( array( 'Discount, spring', 'Deposit', 'NOTE: call first', '$20.00', '12', 'Sales tax', 'Payments received', 'Tax and installation',
			'Location - Northtown (AB)', 'Lockbox on the left', 'Tenant: Alex Example', 'Service call', 'Balance', 'misc.' ) as $line ) {
			$this->assertTrue( ZL_Choices::is_ignored_line( $line ), $line );
		}
		foreach ( array( 'Shelf, oak', 'Discounted lamp', 'Tax return', 'Totality poster', 'Relocated shelf', "\u{68DA}" ) as $line ) {
			$this->assertFalse( ZL_Choices::is_ignored_line( $line ), $line );
		}
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
		$this->assertTrue( ZL_Choices::is_ignored_line( 'Side gate 4821#' ), 'an access code is nothing anybody bought, and is not shown with what they did' );
		$GLOBALS['zdz_test_options']['zl_ignored_line_words'] = "Delivery\n\n Set-up ";
		$this->assertSame( array( 'delivery', 'set-up' ), ZL_Choices::ignored_lines(), 'the business\'s own list replaces it' );
		$this->assertTrue( ZL_Choices::is_ignored_line( 'Lamp delivery' ) );
		$this->assertFalse( ZL_Choices::is_ignored_line( 'Deposit' ) );
	}

	/* ── the pack ── */

	public function test_a_pack_writes_the_choices(): void {
		$plan = ZL_Choices::plan( array(
			'leads.per_search'            => 25,
			'leads.lookback_days'         => 'all',
			'leads.cooldown_days'         => 30,
			'leads.excluded_companies'    => array( 'Example Co', '' ),
			'leads.ignored_invoice_lines' => array( 'delivery' ),
			'leads.spend_steps'           => array( 400, 300, 200, 100 ),
			'leads.crm_territory_field'   => 'Area',
		) );
		$this->assertSame( array(), $plan['refused'] );
		$this->assertSame(
			array( 'zl_leads_per_batch' => 25, 'zl_lookback_days' => ZL_Choices::ALL_HISTORY, 'zl_cooldown_days' => 30, 'zl_excluded_companies' => 'Example Co', 'zl_ignored_line_words' => 'delivery', 'zl_score_value_steps' => '400, 300, 200, 100', 'zl_crm_territory_field' => 'Area' ),
			array_column( $plan['writes'], 'value', 'option' )
		);
		$plan = ZL_Choices::plan( array( 'leads.per_search' => 900, 'leads.lookback_days' => 12, 'leads.spend_steps' => array( 1, 2 ), 'leads.excluded_companies' => array(), 'leads.crm_territory_field' => '' ) );
		$this->assertSame( array( 'leads.per_search', 'leads.lookback_days', 'leads.spend_steps', 'leads.excluded_companies', 'leads.crm_territory_field' ), array_column( $plan['refused'], 'path' ) );
		$this->assertSame( array(), $plan['writes'] );
	}

	/* ── places and phones ── */

	public function test_a_place_in_parts(): void {
		$this->assertSame( 'Springfield, IL 62704', ZL_Place::line( 'Springfield', 'il', '62704' ) );
		$this->assertSame( array( 'postalCode' => '62704', 'state' => 'IL', 'city' => 'Springfield' ), ZL_Place::parts( 'Springfield, IL 62704-1234', 'US' ) );
		$this->assertSame( array( 'postalCode' => 'SW1A 1AA', 'city' => 'Sampletown' ), ZL_Place::parts( 'Sampletown SW1A 1AA', 'GB' ) );
		$this->assertSame( array(), ZL_Place::parts( '', 'US' ) );
	}

	public function test_a_postal_code_on_the_map(): void {
		$this->assertSame( '62704', ZL_Place::postal_key( '62704-1234', 'US' ) );
		$this->assertSame( 'N', ZL_Place::in_map( '62704', array( '62704' => 'N' ), 'US' ) );
		$this->assertSame( '', ZL_Place::in_map( '62704', array( '627' => 'N' ), 'US' ), 'a ZIP is whole' );
		$this->assertSame( 'CITY', ZL_Place::in_map( ZL_Place::postal_key( 'sw1a 1aa', 'GB' ), array( 'SW1' => 'CITY', 'SW' => 'WIDE' ), 'GB' ), 'the longest beginning answers' );
	}

	public function test_a_phone_as_its_country_writes_it(): void {
		$this->assertSame( '(555) 555-0190', ZL_Place::phone( '+1 555.555.0190', 'US' ) );
		$this->assertSame( '020 7946 0000', ZL_Place::phone( '020 7946 0000', 'GB' ) );
	}
}
