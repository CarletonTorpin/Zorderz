<?php
/**
 * Commission settings: the Pay rules tab. What was typed is kept, what cannot be read is refused by
 * name, and what the screen has no field for stays.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-pay-rules.php';

final class CommissionPayRulesScreenTest extends TestCase {

	protected function setUp(): void {
		ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	private static function now(): array {
		return array( ZDZ_Compensation::payability()['part_paid'], ZDZ_Compensation::payability()['in_question'], ZDZ_Compensation::split_settings()['pool_rate_policy'], ZDZ_Compensation::statement_costs() );
	}

	public function test_the_first_of_each_list_is_how_it_is_until_somebody_chooses(): void {
		$first = array_map( static function ( $c ) { return array_keys( $c )[0]; }, array_values( ZCC_Pay_Rules::choices() ) );
		$whose = ZDZ_Compensation::attribution();
		$this->assertSame( array_merge( self::now(), array( $whose['source'], $whose['codes'] ) ), $first );
		$this->assertSame( array( ZDZ_Compensation::PART_PAID, ZDZ_Compensation::IN_QUESTION, ZDZ_Compensation::POOL_RATE_POLICIES, ZDZ_Compensation::STATEMENT_COSTS, ZDZ_Compensation::SALE_SOURCES, ZDZ_Compensation::CODE_KINDS ), array_map( 'array_keys', array_values( ZCC_Pay_Rules::choices() ) ), 'every choice the rules know, and no other' );
	}

	public function test_choices_are_kept_and_other_settings_stay(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['money_tolerance'] = 0.02;
		$this->assertSame( 'Saved.', ZCC_Pay_Rules::take( array( 'part_paid' => 'share', 'question' => 'pay', 'pool' => 'own', 'costs' => 'everyone' ), array() ) );
		$this->assertSame( array( 'share', 'pay', 'own', 'everyone' ), self::now() );
		$this->assertSame( array( 0.02, 'company_wide' ), array( ZDZ_Compensation::payability()['money_tolerance'], ZDZ_Compensation::piece_rate_eligibility()['mode'] ) );
		ZCC_Pay_Rules::take( array( 'part_paid' => 'twice', 'question' => 'maybe', 'pool' => '' ), array() );
		$this->assertSame( array( 'share', 'pay', 'own', 'everyone' ), self::now(), 'what is not on a list changes nothing' );
	}

	public function test_least_amounts_as_they_are_typed(): void {
		ZDZ_Compensation::save_product_minimums( array( array( 'id' => 'first', 'item_subtype' => 'widget', 'min_job_gross' => 500, 'min_commission' => 100, 'applies_to_parties' => array( 101 ) ) ) );
		$say = ZCC_Pay_Rules::take( array(), array(
			array( 'id' => 'first', 'kind' => 'widget', 'from' => '600', 'least' => '120.50' ),
			array( 'id' => '', 'kind' => 'Gadget', 'from' => '', 'least' => '40' ),
			array( 'id' => '', 'kind' => 'widget', 'from' => '2000', 'least' => '300' ),
			array( 'id' => '', 'kind' => 'panel', 'from' => '10', 'least' => '' ),
			array( 'id' => '', 'kind' => '', 'from' => '10', 'least' => '10' ),
			'nonsense',
		) );
		$this->assertStringContainsString( 'not the least amount for: panel', $say );
		$rows = array_map( static function ( $r ) { return array( $r['id'], $r['item_subtype'], $r['min_job_gross'], $r['min_commission'], $r['applies_to_parties'] ); }, ZDZ_Compensation::product_minimums() );
		$this->assertSame( array( array( 'first', 'widget', 600.0, 120.5, array( 101 ) ), array( 'gadget', 'gadget', 0.0, 40.0, array() ), array( 'widget', 'widget', 2000.0, 300.0, array() ) ), $rows );
		ZCC_Pay_Rules::take( array(), array( array( 'id' => 'first', 'kind' => 'widget', 'from' => 'a lot', 'least' => '1' ), array( 'id' => 'gadget', 'kind' => '', 'from' => '', 'least' => '40' ) ) );
		$this->assertSame( array( array( 'first', 600.0 ) ), array_map( static function ( $r ) { return array( $r['id'], $r['min_job_gross'] ); }, ZDZ_Compensation::product_minimums() ), 'unreadable: it stays as it was; an emptied one is gone' );
	}

	public function test_an_identity_pack_brings_the_same_choices(): void {
		$file = array(
			'plans'            => array( array( 'party' => array( 'initials' => 'AL' ), 'structure' => 'tiered', 'base' => 'billed', 'tiers' => array( array( 'ceiling' => null, 'rate' => 8 ), array( 'ceiling' => 1000, 'rate' => 4 ) ) ) ),
			'product_minimums' => array( array( 'item_subtype' => 'widget', 'min_job_gross' => 500, 'min_commission' => 90 ), array( 'item_subtype' => 'gadget', 'min_job_gross' => 0, 'min_commission' => 50, 'applies_to_parties' => array( array( 'initials' => 'QQ' ) ) ) ),
			'settings'         => array( 'payability' => array( 'part_paid' => 'share', 'in_question' => 'pay' ), 'splits' => array( 'pool_rate_policy' => 'own' ), 'statement' => array( 'costs' => 'everyone' ) ),
		);
		$r = ZDZ_Compensation::pack_read( $file, array( array( 'id' => 101, 'initials' => 'AL' ) ) );
		$this->assertSame( array( 'widget' ), array_column( $r['product_minimums'], 'item_subtype' ), 'one for people who are not here would count for everybody: left out' );
		$this->assertStringContainsString( 'people this site does not have', implode( ' ', $r['skipped'] ) );
		ZDZ_Compensation::save_plan( 101, $r['plans'][101] );
		$p = ZDZ_Compensation::get_plan( 101 );
		$this->assertSame( array( 'tiered', 'billed', array( 1000.0, null ), array( 4.0, 8.0 ) ), array( $p['structure'], $p['base'], array_column( $p['tiers'], 'ceiling' ), array_column( $p['tiers'], 'rate' ) ) );
		update_option( 'zdz_compensation_settings', $r['settings'] );
		$this->assertSame( array( 'share', 'pay', 'own', 'everyone' ), self::now() );
	}
}
