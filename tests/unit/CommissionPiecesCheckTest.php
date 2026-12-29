<?php
/**
 * The pieces of a pay sheet counted once more with care, for whoever pays (ZCC_Pieces_Check, ZCC_REST::pay()); the settings
 * of the careful reading, typed and out of an Identity Pack (ZCC_Goods_Admin); and what a changed cost does to the months
 * that are not locked (ZCC_Cost_Effect).
 *
 * Widget A costs 100 and pays Sam 15 a piece, Widget B pays 5. Alex earns 10% of what is left after costs.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
foreach ( array( 'period', 'statement', 'rest', 'pieces-check', 'goods-admin', 'cost-effect' ) as $zcc_check_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_check_part . '.php';
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class WP_REST_Request {
		private $p;
		public function __construct( array $p = array() ) { $this->p = $p; }
		public function get_param( $k ) { return $this->p[ $k ] ?? null; }
	}
}

final class CommissionPiecesCheckTest extends TestCase {

	const SAM = ZCC_Test_World::SAM;

	private $billing;

	protected function setUp(): void {
		$this->billing                    = ZCC_Test_World::set_up();
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
	}

	protected function tearDown(): void {
		$this->engine( null );
		ZCC_Test_World::tear_down();
	}

	/** The Item Engine answers with these items too. */
	private function engine( ?array $items ): void {
		foreach ( (array) $items as $id => $it ) {
			$items[ $id ] = $it + array( 'type' => 'product', 'active' => true, 'negative_aliases' => array(), 'match_priority' => 0, 'countable' => true, 'sellable' => 'standalone', 'parent_item_id' => '', 'subtype_scope' => 'global', 'consumes' => array(), 'pricing_scheme_id' => '', 'rules' => array(), 'external_refs' => array(), 'unit_noun_singular' => '', 'unit_noun_plural' => '', 'sort_order' => 0 );
		}
		$cache = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$cache->setAccessible( true );
		$cache->setValue( null, $items );
	}

	/** One paid invoice with these lines, [ name, text, quantity, amount ] each. */
	private function sale( int $id, array $lines, string $paid = '2026-01-10' ): void {
		$this->billing->put( ZCC_Test_Billing::invoice( $id, substr( $paid, 0, 8 ) . '01', array( 'date_paid' => $paid, 'lines' => $lines ) ) );
		ZCC_FreshBooks::flush_memo();
	}

	private static function sheet( int $as = ZCC_Test_World::ADMIN ): array {
		$GLOBALS['zdz_test_current_user'] = $as;
		$r = ZCC_REST::pay( new WP_REST_Request( array( 'subject' => $as === self::SAM ? null : self::SAM, 'date_start' => '2026-01-01', 'date_end' => '2026-01-31' ) ) );
		return is_object( $r ) && method_exists( $r, 'get_data' ) ? $r->get_data() : (array) $r;
	}

	public function test_an_estimate_is_the_same_sum_with_a_sentence(): void {
		$this->sale( 1, array( array( 'Widget A', '', 2, 600 ) ) );
		$was = self::sheet( self::SAM );
		$this->assertSame( '', $was['estimate'] );
		ZDZ_Compensation::save_settings( array( 'piece_rate_eligibility' => array( 'estimate' => true ) ) );
		$is = self::sheet( self::SAM );
		$this->assertSame( $was['paycheck'], $is['paycheck'] );
		$this->assertStringContainsString( 'You are not paid from it', $is['estimate'] );
		$this->assertStringContainsString( 'Nobody is paid from it', self::sheet()['estimate'] );
	}

	public function test_both_counts_side_by_side_and_pay_keeps_its_own(): void {
		$this->sale( 1, array( array( 'Widget A', '', 2, 600 ) ) );
		$this->sale( 2, array( array( 'Widget A', 'repair', 1, 90 ), array( 'Widget B', '', 3, 300 ) ) );
		$this->sale( 3, array( array( '4 Widget B', '', 9, 900 ) ) );
		$d = self::sheet();
		$this->assertSame( 105.0, $d['paycheck']['total_pay'], '3 of A at 15 and 12 of B at 5, as before' );
		$c = $d['check'];
		$this->assertSame( array( array( 'item_id' => 'widget-a', 'label' => 'Widget A', 'now' => 3, 'careful' => 2 ), array( 'item_id' => 'widget-b', 'label' => 'Widget B', 'now' => 12, 'careful' => 12 ) ), self::sorted( $c['kinds'] ) );
		$this->assertSame( array( 105.0, 90.0, 'plain', false ), array( $c['pay_now'], $c['pay_careful'], $c['used'], $c['many'] ) );
		$this->assertSame( array( '1002', -15.0, array( 'widget-a' => 1, 'widget-b' => 3 ), array( 'widget-b' => 3 ) ), array( $c['jobs'][0]['invoice_number'], $c['jobs'][0]['pay'], (array) $c['jobs'][0]['now'], (array) $c['jobs'][0]['careful'] ) );
		$this->assertCount( 1, $c['jobs'] );
	}

	private static function sorted( array $kinds ): array {
		usort( $kinds, static function ( $a, $b ) { return strcmp( $a['item_id'], $b['item_id'] ); } );
		return $kinds;
	}

	public function test_the_lines_a_person_should_read(): void {
		$this->sale( 1, array( array( '14 widget b', str_repeat( 'long ', 60 ), 12, 1200 ), array( 'Gadget', '', 1, 40 ) ) );
		$this->sale( 2, array( array( 'Widget A', '7 x widget a, 50% deposit', 1, 700 ) ) );
		$GLOBALS['zcc_test_catalog']['widget-b']['display_name'] = 'Widget B';
		$GLOBALS['zcc_test_catalog']['widget-b']['unit_noun_plural'] = 'widget b';
		ZCC_Classifier::flush();
		$c = self::sheet()['check'];
		$this->assertSame( 2, $c['lines_count'] );
		$by = array_column( $c['lines'], null, 'invoice_number' );
		$this->assertStringContainsString( 'say different numbers', $by['1001']['why'] );
		$this->assertSame( ZCC_Pieces_Check::LINE_LENGTH + 1, mb_strlen( $by['1001']['text'] ) );
		$this->assertStringContainsString( 'read two ways', $by['1002']['why'] );
	}

	public function test_nothing_is_said_when_both_agree(): void {
		$this->sale( 1, array( array( 'Widget A', '', 2, 600 ) ) );
		$this->assertArrayNotHasKey( 'check', self::sheet() );
	}

	/** The person who is paid is told nothing of another count. */
	public function test_only_whoever_pays_is_given_it(): void {
		$this->sale( 1, array( array( 'Widget A', 'repair', 1, 90 ) ) );
		$this->assertArrayHasKey( 'check', self::sheet() );
		$mine = self::sheet( self::SAM );
		$this->assertSame( 15.0, $mine['paycheck']['total_pay'] );
		$this->assertArrayNotHasKey( 'check', $mine );
		$this->assertArrayNotHasKey( 'review', $mine );
	}

	public function test_from_its_month_on_pay_goes_by_it_and_the_check_has_no_more_to_say(): void {
		$this->sale( 1, array( array( 'Widget A', 'repair', 1, 90 ), array( 'Widget B', '', 2, 200 ) ) );
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'pieces_from' => '2026-01' );
		ZCC_Goods::flush();
		$d = self::sheet();
		$this->assertSame( 10.0, $d['paycheck']['total_pay'] );
		$this->assertArrayNotHasKey( 'check', $d );
	}

	/** A rate that is missing leaves the sums open, never at 0. */
	public function test_a_missing_rate_leaves_the_sum_open(): void {
		$GLOBALS['zcc_test_catalog']['gadget']['attributes']['on_line'] = array( array( 'says' => array( 'handle' ), 'adds' => 'widget-c' ) );
		$GLOBALS['zcc_test_catalog']['widget-c'] = array( 'id' => 'widget-c', 'display_name' => 'Widget C', 'subtype' => '', 'aliases' => array( 'widget c' ), 'attributes' => array() );
		unset( $GLOBALS['zdz_test_options']['zdz_compensation_piece_rates']['widget-b'] );
		$this->sale( 1, array( array( 'Widget A', 'repair', 1, 90 ) ) );
		$check = ZCC_Pieces_Check::beside( self::SAM, ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' ) );
		$this->assertSame( array( 15.0, 0.0 ), array( $check['pay_now'], $check['pay_careful'] ) );
	}

	/** Why a job waits is said on the pay sheet too. */
	public function test_the_review_rows_say_why(): void {
		$this->sale( 1, array( array( 'Widget A', '7 x widget a, 50% deposit', 1, 700 ) ) );
		$this->assertStringContainsString( 'two ways', self::sheet()['review'][0]['why'] );
	}

	/* ── the settings ────────────────────────────────────────────────────── */

	public function test_what_can_be_typed_and_what_is_refused(): void {
		$kept = static function (): array { return ZCC_Goods::settings(); };
		$this->assertSame( '', ZCC_Goods_Admin::take( array( 'costs_from' => '2026-04', 'pieces_from' => '', 'free_pieces' => 'skip', 'work_words' => 'Loose  Socket, loose socket, ' ), '2026-03' ) );
		$this->assertSame( array( '2026-04', '', 'skip', array( 'loose socket' ) ), array( $kept()['costs_from'], $kept()['pieces_from'], $kept()['free_pieces'], $kept()['work_words'] ) );
		$this->assertStringContainsString( 'like 2027-01', ZCC_Goods_Admin::take( array( 'costs_from' => 'April' ), '2026-03' ) );
		$this->assertStringContainsString( 'before this one', ZCC_Goods_Admin::take( array( 'pieces_from' => '2026-02' ), '2026-03' ) );
		$this->assertSame( '2026-04', $kept()['costs_from'], 'nothing changed by either' );
		$this->assertSame( '', ZCC_Goods_Admin::take( array( 'costs_from' => '2026-04', 'pieces_from' => '2026-02', 'past' => '1' ), '2026-03' ) );
		$this->assertSame( '', ZCC_Goods_Admin::take( array( 'pieces_from' => '2026-02' ), '2026-03' ), 'the same month again needs no second yes' );
		$this->assertSame( '', $kept()['costs_from'], 'an empty field is never' );
	}

	public function test_the_facts_of_an_item(): void {
		$this->engine( $GLOBALS['zcc_test_catalog'] );
		$no = array(
			array( 'nobody', array(), 'no catalog item' ),
			array( 'widget-a', array( 'from' => '-3' ), 'above 0' ),
			array( 'widget-a', array( 'from' => '100', 'with_work_from' => '50' ), 'cannot be lower' ),
			array( 'widget-a', array( 'from' => '100', 'pair_from' => '50' ), 'cannot sell for less' ),
			array( 'widget-a', array( 'rows' => array( array( 'says' => 'brass', 'then' => 'is', 'item' => '' ) ) ), 'needs words' ),
			array( 'widget-a', array( 'rows' => array( array( 'says' => 'brass', 'then' => 'is', 'item' => 'widget-a' ) ) ), 'needs words' ),
		);
		foreach ( $no as list( $id, $in, $says ) ) {
			$this->assertStringContainsString( $says, ZCC_Goods_Admin::take_item( $id, $in ) );
		}
		$this->assertSame( array(), $GLOBALS['wpdb']->written, 'nothing was saved' );
		$facts = ZCC_Goods::facts( array( 'id' => 'x', 'attributes' => array( 'sold_new' => array( 'from' => '100', 'pair_from' => 0, 'ask_from' => 'much' ), 'only_with' => 'Lamp, floor', 'on_line' => array( array( 'says' => 'brass', 'is' => 'Widget B' ), array( 'says' => 'x', 'adds' => 'gadget', 'each' => true ), array( 'says' => '' ), 'nonsense' ) ) ) );
		$this->assertSame( array( 100.0, null, null, null, true, array( 'lamp', 'floor' ) ), array( $facts['from'], $facts['with_work'], $facts['ask'], $facts['pair'], $facts['priced'], $facts['only_with'] ) );
		$this->assertSame( array( array( 'says' => array( 'brass' ), 'is' => 'widget-b' ), array( 'says' => array( 'x' ), 'adds' => 'gadget', 'each' => true ) ), $facts['on_line'] );
	}

	public function test_an_identity_pack_brings_the_settings(): void {
		$c = ZCC_Goods_Admin::register_pack( array() );
		$this->assertSame( array( 'rules' => array( 'commission.goods' ) ), $c['commission-goods']['paths'] );
		$plan = ZCC_Goods_Admin::plan( array( 'commission.goods' => array( 'costs_from' => '2027-01', 'pieces_from' => 'soon', 'free_pieces' => 'skip', 'work_words' => array( 'loose socket' ), 'colour' => 'red' ) ) );
		$this->assertSame( array( 'costs_from' => '2027-01', 'free_pieces' => 'skip', 'work_words' => array( 'loose socket' ) ), array_column( $plan['writes'], 'value', 'key' ) );
		$this->assertSame( array( 'commission.goods.colour', 'commission.goods.pieces_from' ), array_column( $plan['refused'], 'path' ) );
	}

	/* ── a cost with a month ─────────────────────────────────────────────── */

	private static function cost( string $cost, string $from = '' ): string {
		$r = ZCC_Cost_Book::save( 'widget-a', array( 'kind' => 'each', 'cost' => $cost, 'from' => $from ), 9 );
		return $r['ok'] ? 'saved' : $r['error'];
	}

	private static function each( string $day ): float {
		return ZCC_Cost_Book::resolve_cost_detailed( 'widget-a', 1, 900, array(), $day )['cost'];
	}

	public function test_a_cost_that_begins_with_a_month_leaves_the_months_before_alone(): void {
		$this->assertSame( 'saved', self::cost( '120', '2026-02' ) );
		$this->assertSame( 'saved', self::cost( '130', '2026-04' ) );
		$this->assertSame( array( 100.0, 120.0, 120.0, 130.0, 130.0 ), array( self::each( '2026-01-31' ), self::each( '2026-02-01' ), self::each( '2026-03-31' ), self::each( '2026-04-01' ), self::each( '' ) ) );
		$this->assertSame( '$130.00 each, from April 2026 on; before: $120.00 each', ZCC_Cost_Book::words( ZCC_Cost_Book::entries()['widget-a'] ) );
		self::cost( '125', '2026-03' );   // it takes the place of what began later
		$this->assertSame( array( 100.0, 120.0, 125.0, 125.0 ), array( self::each( '2026-01-31' ), self::each( '2026-02-28' ), self::each( '2026-03-01' ), self::each( '2026-04-01' ) ) );
		self::cost( '90' );
		$this->assertSame( array( 90.0, 90.0 ), array( self::each( '2026-01-31' ), self::each( '2026-04-01' ) ), 'without a month: for every month that is not locked' );
		$this->assertStringContainsString( 'like 2027-01', self::cost( '90', 'April' ) );
	}

	/** An item that had no cost has none before the month either. */
	public function test_a_new_cost_does_not_reach_back(): void {
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array();
		self::cost( '120', '2026-02' );
		$this->assertSame( array( 0.0, 120.0 ), array( self::each( '2026-01-31' ), self::each( '2026-02-01' ) ) );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 300 ) ) );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 300 ) ), '2026-02-10' );
		$sum = static function ( string $m ): float { return ZCC_Test_World::commission( ZCC_Test_World::ALEX, $m . '-01', $m . '-28' )['summary']['total_commission']; };
		$this->assertSame( array( 0.0, 18.0 ), array( $sum( '2026-01' ), $sum( '2026-02' ) ), 'what it cost in January nobody said, so that sale waits' );
		ZCC_Test_World::pay_as_worked_out();
		$this->assertSame( array( 30.0, 18.0 ), array( $sum( '2026-01' ), $sum( '2026-02' ) ) );
	}

	/** A locked month is compared with the cost of its own month, so a new cost lists none of them. */
	public function test_a_locked_month_is_not_listed_for_a_cost_that_begins_later(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 300 ) ) );
		$month = static function (): array { return ZCC_Test_World::commission( ZCC_Test_World::ALEX, '2026-01-01', '2026-01-31' ); };
		$month();
		ZCC_Ledger::finalize_invoices( ZCC_Test_World::ALEX, array( 1 ), ZCC_Test_World::ADMIN );
		self::cost( '120', '2026-02' );
		$this->assertSame( array(), $month()['flags'] );
		self::cost( '120' );
		$this->assertStringContainsString( 'Locked with a cost of $100.00', $month()['flags'][0]['reason'] );
	}

	public function test_what_a_change_does_is_said_month_by_month(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 2, 900 ), array( 'Gadget', '', 1, 50 ) ) );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 300 ) ), '2026-02-10' );
		$this->sale( 3, array( array( 'Gadget (AL)', '', 1, 300 ) ), '2026-02-11' );
		foreach ( array( '2026-01', '2026-02' ) as $m ) {
			ZCC_Test_World::commission( ZCC_Test_World::ALEX, $m . '-01', $m . '-28' );
		}
		$say = static function ( callable $change ): string {
			$open = ZCC_Cost_Effect::open_lines( 'widget-a' );
			$was  = ZCC_Cost_Effect::sums( 'widget-a', $open );
			$change();
			return ZCC_Cost_Effect::words( $open, $was, ZCC_Cost_Effect::sums( 'widget-a', $open ) );
		};
		$this->assertSame( 'Months that are not locked change by it, the next time they are opened. February 2026: costs $20.00 higher (invoices: 1).', $say( static function () { self::cost( '120', '2026-02' ); } ) );
		$this->assertSame( 'Months that are not locked change by it, the next time they are opened. February 2026: costs $30.00 lower (invoices: 1); January 2026: costs $20.00 lower (invoices: 1).', $say( static function () { self::cost( '90' ); } ) );
		$this->assertStringContainsString( 'No month that is not locked changes', $say( static function () { self::cost( '70', '2026-05' ); } ) );
		ZCC_Ledger::finalize_invoices( ZCC_Test_World::ALEX, array( 1, 2 ), ZCC_Test_World::ADMIN );
		$this->assertSame( array(), ZCC_Cost_Effect::open_lines( 'widget-a' )['months'], 'a locked month is none' );
		$this->assertTrue( ZCC_Ledger::has_months_before( '2026-02' ) );
		$this->assertFalse( ZCC_Ledger::has_months_before( '2026-01' ) );
	}

	/** "What would change" asks the engine twice, and writes nothing. */
	public function test_the_report_compares_the_two_readings(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', 'repair', 1, 250 ) ) );
		$list = ZCC_FreshBooks::get_invoices( '2026-01-01', '2026-01-31' );
		$r    = ZCC_Material_Cost::report_row( ZCC_Test_World::ALEX, '2026-01', $list, 'goods' );
		$this->assertSame( array( 15.0, 100.0, 25.0, 0.0 ), array( $r['before']['commission'], $r['before']['cogs'], $r['after']['commission'], $r['after']['cogs'] ) );
		$this->assertSame( array( array(), array() ), array( ZCC_Goods::$force, ZCC_Ledger::get_period( ZCC_Test_World::ALEX, '2026-01' ) ) );
	}
}
