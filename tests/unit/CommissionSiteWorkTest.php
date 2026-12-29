<?php
/**
 * Work at the customer's place that is not paid by the piece (ZCC_Goods::for_pay(), ZCC_Installer_Pay::units_of()): the rows
 * `at_site` of the shared table, the month it begins, what the pay sheet says, and the settings.
 *
 * Widget A costs 100 and pays Sam 15 a piece, Widget B pays 5.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
foreach ( array( 'pieces-check', 'goods-admin' ) as $zcc_site_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_site_part . '.php';
}

final class CommissionSiteWorkTest extends TestCase {

	protected function setUp(): void {
		ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	private static function settings( array $s ): void {
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = $s;
		ZCC_Classifier::flush();
	}

	private static function lines( array $lines ): array {
		return array_map( static function ( $l ) {
			list( $name, $text, $qty, $amount ) = array_values( $l );
			return array( 'description' => trim( "$name $text" ), 'desc_head' => $name, 'desc_sub' => $text, 'item_name' => $name, 'qty' => $qty, 'amount' => (float) $amount );
		}, $lines );
	}

	/** The Charts hub's tests read these rows too (hub/tests/test_goods.py): it counts what was sold, and nothing of the pay. */
	public function test_every_row_of_the_shared_table(): void {
		$t = json_decode( (string) file_get_contents( __DIR__ . '/support/sold-rule.json' ), true );
		$this->assertGreaterThan( 15, count( $t['at_site'] ) );
		usort( $t['goods_catalog'], static function ( $a, $b ) { return strlen( $b['name'] ) - strlen( $a['name'] ); } );
		$GLOBALS['zcc_test_catalog'] = array();
		foreach ( $t['goods_catalog'] as $c ) {
			$GLOBALS['zcc_test_catalog'][ $c['id'] ] = array( 'id' => $c['id'], 'display_name' => $c['name'], 'type' => empty( $c['service'] ) ? 'product' : 'service', 'subtype' => '', 'aliases' => $c['words'], 'attributes' => array_intersect_key( $c, array( 'sold_new' => 1, 'only_with' => 1, 'on_line' => 1 ) ) );
		}
		foreach ( $t['at_site'] as $c ) {
			self::settings( array( 'site_from' => '2026-01', 'site_words' => $c['words'] ?? array( 'on site' ), 'site_items' => $c['items'] ?? array( 'table-lamp' ) ) );
			$inv = array( 'date_paid' => '2026-01-10', 'lines' => self::lines( $c['lines'] ) );
			foreach ( array( 'plain', 'careful' ) as $as ) {
				$sold = ZCC_Classifier::invoice_units( 'careful' === $as ? ZCC_Goods::with_care( $inv['lines'] ) : $inv['lines'] )['units'];
				$paid = ZCC_Installer_Pay::units_of( $inv, $as );
				$this->assertEquals( array( $c['sold'], $c['paid'] ), array( $sold, $paid['units'] ), "$c[name] ($as)" );
				$this->assertEquals( array_sum( $c['sold'] ) - array_sum( $c['paid'] ), array_sum( $paid['at_site'] ), "$c[name] ($as)" );
			}
		}
	}

	private static function sheet( string $paid = '2026-02-10', string $as = '' ): array {
		return ZCC_Installer_Pay::tally_for_party( ZCC_Test_World::SAM, array( ZCC_FreshBooks::normalize_invoice( ZCC_Test_Billing::invoice( 1, substr( $paid, 0, 8 ) . '01', array( 'date_paid' => $paid,
			'lines' => array( array( 'Widget A', 'on site', 2, 600 ), array( 'Widget A', '', 1, 300 ), array( 'Widget B', 'on site', 3, 300 ) ) ) ) ) ), array(), $as );
	}

	public function test_the_sheet_leaves_them_out_and_says_so(): void {
		$this->assertSame( array( 'widget-a' => 3, 'widget-b' => 3 ), self::sheet()['counts'], 'until the business says so, everything is paid' );
		self::settings( array( 'site_from' => '2026-02', 'site_words' => array( 'on site' ), 'site_items' => array( 'widget-a' ) ) );
		$s = self::sheet();
		$this->assertSame( array( 'widget-a' => 1, 'widget-b' => 3 ), $s['counts'] );
		$this->assertStringContainsString( 'so not counted here: 2.', implode( ' ', $s['count_notes'] ) );
		$this->assertSame( array( 'widget-a' => 1, 'widget-b' => 3 ), self::sheet( '2026-02-10', 'careful' )['counts'], 'the second count leaves them out as well' );
		$this->assertSame( array( 'widget-a' => 3, 'widget-b' => 3 ), self::sheet( '2026-01-31' )['counts'], 'a month before it stays' );
	}

	public function test_what_can_be_typed(): void {
		$kept = static function (): array { ZCC_Goods::flush(); return ZCC_Goods::settings(); };
		$all  = array( 'site_from' => '2026-04', 'site_words' => 'On  Site, in place', 'site_items' => array( 'widget-a', 'widget-a', '' ) );
		$this->assertSame( '', ZCC_Goods_Admin::take( $all, '2026-03' ) );
		$this->assertSame( array( '2026-04', array( 'on site', 'in place' ), array( 'widget-a' ) ), array( $kept()['site_from'], $kept()['site_words'], $kept()['site_items'] ) );
		foreach ( array( array( 'site_from' => '' ), array( 'site_words' => '' ), array( 'site_items' => array() ) ) as $less ) {
			$this->assertStringContainsString( 'needs all three', ZCC_Goods_Admin::take( $less + $all, '2026-03' ) );
		}
		$this->assertStringContainsString( 'before this one', ZCC_Goods_Admin::take( array( 'site_from' => '2026-02' ) + $all, '2026-03' ) );
		$this->assertSame( '2026-04', $kept()['site_from'], 'nothing was saved' );
		$this->assertSame( '', ZCC_Goods_Admin::take( array(), '2026-03' ), 'and it can be taken out' );
		$this->assertSame( array(), $kept()['site_items'] );
	}

	public function test_an_identity_pack_brings_it(): void {
		$plan = ZCC_Goods_Admin::plan( array( 'commission.goods' => array( 'site_from' => '2027-01', 'site_words' => array( 'on site' ), 'site_items' => array( 'Widget A' ) ) ) );
		$this->assertSame( array( 'site_from' => '2027-01', 'site_words' => array( 'on site' ), 'site_items' => array( 'widget-a' ) ), array_column( $plan['writes'], 'value', 'key' ) );
		$plan = ZCC_Goods_Admin::plan( array( 'commission.goods' => array( 'site_from' => 'soon', 'site_items' => 'lamp' ) ) );
		$this->assertSame( array( 'commission.goods.site_from', 'commission.goods.site_items' ), array_column( $plan['refused'], 'path' ) );
	}
}
