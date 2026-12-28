<?php
/**
 * Stock: who sees what things cost, who keeps the supplier list, what stops a supplier list from being saved, what
 * "Look in my email" says it found, and the Identity Pack keys for the first three.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'ZSTOCK_APP_ID' ) ) {
	define( 'ZSTOCK_APP_ID', 'stock' );
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-orders.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-access.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-suppliers.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-admin.php';

final class StockAccessTest extends TestCase {

	/** One person of each kind: who they are => their number. */
	const SITE = 11, OWNER = 12, ADMIN = 13, TECH = 14, SALES_AND_ADMIN = 15, DEVICE = 16, MANAGER_CAP = 17, NOBODY = 99;

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_user_roles'] = array(
			self::SITE => array( 'administrator' ), self::OWNER => array( 'zdz_owner' ), self::ADMIN => array( 'zdz_admin' ), self::TECH => array( 'zdz_tech' ),
			self::SALES_AND_ADMIN => array( 'zdz_sales', 'zdz_admin' ), self::DEVICE => array( 'zdz_general' ), self::MANAGER_CAP => array( 'editor' ),
		);
		$GLOBALS['zdz_test_user_caps']  = array( self::MANAGER_CAP => array( 'manage_options' ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_filters']['zib_internal_domains'] );
	}

	private static function who( callable $may ): array {
		return array_values( array_filter( array( self::SITE, self::OWNER, self::ADMIN, self::TECH, self::SALES_AND_ADMIN, self::DEVICE, self::MANAGER_CAP, self::NOBODY, 0, -1 ), $may ) );
	}

	public function test_costs_are_for_the_owner_and_administrators(): void {
		$sees = array( 'ZSTOCK_Access', 'sees_money' );
		$this->assertSame( array( self::SITE, self::OWNER, self::ADMIN, self::MANAGER_CAP ), self::who( $sees ), 'the first role decides, or the right to manage the site' );
		$GLOBALS['zdz_test_options'][ ZSTOCK_Access::COSTS_OPT ] = 'anything else';
		$this->assertSame( 'admins', ZSTOCK_Access::costs_for(), 'a value nobody knows is the narrow one' );
		$GLOBALS['zdz_test_options'][ ZSTOCK_Access::COSTS_OPT ] = 'everyone';
		$this->assertSame( array( self::SITE, self::OWNER, self::ADMIN, self::TECH, self::SALES_AND_ADMIN, self::MANAGER_CAP ), self::who( $sees ), 'opened: everybody but the shared device, nobody, and an account that is gone' );
	}

	public function test_the_supplier_list_is_for_the_same_people_also_when_costs_are_open(): void {
		$GLOBALS['zdz_test_options'][ ZSTOCK_Access::COSTS_OPT ] = 'everyone';
		$this->assertSame( array( self::SITE, self::OWNER, self::ADMIN, self::MANAGER_CAP ), self::who( array( 'ZSTOCK_Access', 'keeps_suppliers' ) ) );
	}

	public function test_money_is_taken_out_at_every_depth_and_nothing_else(): void {
		$answer = array(
			'total_items' => 3, 'total_value' => 120.5, 'low_stock_items' => array( array( 'id' => 'a', 'unit_cost' => 4.0, 'current_stock' => 2.0 ) ),
			'recent_orders' => array( array( 'id' => 1, 'total' => '99.00', 'status' => 'received' ) ), 'item' => array( 'name' => 'Pads', 'unit_cost' => 4.0, 'estimated_cost' => 8 ),
			'lines' => array( array( array( 'unit_price' => 1, 'qty' => 2 ) ) ),
		);
		$this->assertSame( array(
			'total_items' => 3, 'low_stock_items' => array( array( 'id' => 'a', 'current_stock' => 2.0 ) ),
			'recent_orders' => array( array( 'id' => 1, 'status' => 'received' ) ), 'item' => array( 'name' => 'Pads' ),
			'lines' => array( array( array( 'qty' => 2 ) ) ),
		), ZSTOCK_Access::for_person( $answer, self::TECH ) );
		$this->assertSame( $answer, ZSTOCK_Access::for_person( $answer, self::OWNER ) );
		$this->assertSame( array( 'a', 'b' ), ZSTOCK_Access::strip_money( array( 'a', 'b' ) ), 'a plain list stays a list' );
	}

	/** Every answer of the app goes through the one place that takes the money out. */
	public function test_no_door_answers_past_it(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-dashboard.php' );
		$this->assertSame( 1, substr_count( $src, 'wp_send_json_success(' ), 'only answer() sends' );
	}

	public function test_a_row_that_cannot_be_saved_stops_the_list_and_is_named(): void {
		$own = array( 'example.com' );
		$ok  = array( 'name' => 'Example Supply', 'match' => 'orders@supplier.example' );
		$this->assertSame( '', ZSTOCK_Suppliers::trouble( array( $ok, array( 'name' => 'Northtown Hardware', 'match' => '@hardware.example' ) ), $own ) );
		$this->assertSame( '', ZSTOCK_Suppliers::trouble( array(), $own ), 'an empty list may be saved' );
		$said = ZSTOCK_Suppliers::trouble( array( $ok, array( 'name' => 'Us', 'match' => '@example.com' ), array( 'name' => 'Free mail', 'match' => 'gmail.com' ) ), $own );
		$this->assertStringContainsString( '@example.com, gmail.com', $said );
		$this->assertStringNotContainsString( 'supplier.example', $said );
		foreach ( array( array( 'name' => '', 'match' => '@x.example' ), array( 'name' => 'Nameless' ), 'text', array( 'name' => array(), 'match' => array() ) ) as $half ) {
			$this->assertStringContainsString( 'needs a name', ZSTOCK_Suppliers::trouble( array( $ok, $half ), $own ) );
		}
		$this->assertStringContainsString( '100', ZSTOCK_Suppliers::trouble( array_fill( 0, 101, $ok ), $own ) );
	}

	public function test_the_settings_page_names_the_lines_it_could_not_read(): void {
		$rows = ZSTOCK_Admin::parse_supplier_lines( "Example Supply | orders@supplier.example\nno bar here\n\n | @x.example", $unread );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'no bar here', '| @x.example' ), $unread );
	}

	public function test_what_a_look_in_the_mail_found(): void {
		$this->assertSame( 'No mail from listed suppliers in your last 30 days.', ZSTOCK_Suppliers::scan_words( array( 'ok' => true, 'scanned' => 0 ) ) );
		$this->assertSame( '1 new order from 1 supplier email.', ZSTOCK_Suppliers::scan_words( array( 'scanned' => 1, 'created' => 1 ) ) );
		$said = ZSTOCK_Suppliers::scan_words( array( 'scanned' => 12, 'created' => 2, 'already' => 3, 'skipped' => 7, 'why' => array( 'no-order-number' => 1, 'statement' => 2, 'daily-cap' => 1, 'busy' => 2 ) ) );
		foreach ( array( '2 new orders from 12 supplier emails', '3 are already in Stock', '1 was not an order', '2 were statements', '1 is over the limit of 20 a day', '3 could not be added' ) as $part ) {
			$this->assertStringContainsString( $part, $said );
		}
		$this->assertStringNotContainsString( 'could not', ZSTOCK_Suppliers::scan_words( array( 'scanned' => 1, 'created' => 0, 'skipped' => 1, 'why' => array( 'statement' => 1 ) ) ) );
	}

	public function test_the_identity_pack_keys(): void {
		$c = ZSTOCK_Access::register_pack( array() );
		$this->assertSame( array( 'stock', 'stock-suppliers' ), array_keys( $c ) );
		$rows = call_user_func( $c['stock']['preview'], array( 'rules' => array( 'stock' => array( 'costs_for' => 'everyone' ) ) ) );
		$this->assertSame( array( 'stock.costs_for' ), array_column( $rows, 'path' ) );
		$this->assertSame( array( ZSTOCK_Access::COSTS_OPT => 'everyone' ), array_column( ZSTOCK_Access::plan_rules( array( 'stock.costs_for' => 'everyone' ) )['writes'], 'value', 'option' ) );
		$this->assertCount( 1, ZSTOCK_Access::plan_rules( array( 'stock.costs_for' => 'somebody' ) )['refused'] );

		$GLOBALS['zdz_test_filters']['zib_internal_domains'] = static function () { return array( 'example.com' ); };
		$plan = ZSTOCK_Access::plan_suppliers( array( 'suppliers' => array( array( 'name' => 'Example Supply', 'match' => 'Orders@Supplier.example' ), array( 'name' => 'Us', 'match' => 'example.com' ), 'text' ) ) );
		$this->assertSame( array( array( 'name' => 'Example Supply', 'match' => 'orders@supplier.example' ) ), $plan['writes'][0]['value'] );
		$this->assertCount( 2, $plan['refused'], 'each row that is left out is named' );
		$this->assertSame( array(), ZSTOCK_Access::plan_suppliers( array( 'suppliers' => 'text' ) )['writes'], 'nothing readable never empties the list' );
	}
}
