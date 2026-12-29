<?php
/**
 * Commission: the edges of "nothing in question is paid by itself" (ZCC_Held), each of them once a way to be paid all the
 * same, to be paid twice, or to be forgotten.
 *
 * Alex earns 10 percent of what is left after costs. Jordan earns 5 percent up to 2,000 a month and 7 percent above it. A
 * Widget A costs 100, a Widget B and a Gadget nothing. Sam is paid 15 for a Widget A. Every amount was worked out by hand.
 * Made-up people, items, and amounts.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-rest.php';
require_once __DIR__ . '/PriceBookTest.php';

/**
 * In processes of their own: they need the permission service, and other tests check what Commission does without it.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CommissionHeldEdgesTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, JORDAN = ZCC_Test_World::JORDAN, SAM = ZCC_Test_World::SAM, ADMIN = ZCC_Test_World::ADMIN;
	const JAN = array( '2026-01-01', '2026-01-31' );
	const FEB = array( '2026-02-01', '2026-02-28' );

	/** @var ZCC_Test_Billing */
	private $b;

	protected function setUp(): void {
		require_once __DIR__ . '/support/commission-give-sale-words.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-admin.php';
		$this->b = ZCC_Test_World::set_up();
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	/** An invoice paid on one day; a line: [ name, text, quantity, amount ]. */
	private function sale( int $id, array $lines, string $day = '2026-02-10', array $more = array() ): void {
		$this->b->put( ZCC_Test_Billing::invoice( $id, $day, $more + array( 'date_paid' => $day, 'lines' => $lines ) ) );
		self::again();
	}

	private function riddle( int $id = 1, string $day = '2026-02-10', float $price = 300 ): void {
		$this->sale( $id, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, $price ) ), $day );
	}

	/** As the next request would find it. */
	private static function again(): void {
		ZCC_FreshBooks::flush_memo();
		ZCC_Classifier::flush();
		ZCC_Attribution::flush();
		ZCC_Goods::flush();
		ZCC_Held::flush();
		ZDZ_Compensation::flush_code_cache();
		ZDZ_Capabilities::flush();
	}

	private function plan( int $who, array $meta ): void {
		$GLOBALS['zdz_test_user_meta'][ $who ] = $meta + $GLOBALS['zdz_test_user_meta'][ $who ];
		self::again();
	}

	private static function calc( int $who = self::ALEX, array $days = self::FEB ): array {
		self::again();
		return ZCC_Statement::work_out( $who, $days[0], $days[1] );
	}

	/** [ the figure, what holds the others: number => words ] */
	private static function short( int $who = self::ALEX, array $days = self::FEB ): array {
		$c = self::calc( $who, $days );
		return array( $c['summary']['total_commission'], array_map( array( 'ZCC_Held', 'kinds' ), array_column( $c['held'], 'questions', 'invoice_number' ) ) );
	}

	/** What the chat and the page are answered; it also puts what waits on the Review list. */
	private function ask( int $uid, array $payload = array() ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		self::again();
		return ZCC_ZANA_Bridge::commission_calc_for_zana( $payload + array( 'period' => '2026-02', 'statement' => true ) );
	}

	/** An administrator opens the statement of a person and presses a button on it. */
	private function press( string $code, string $say, string $period = '2026-02' ): array {
		$h = $this->ask( self::ADMIN, array( 'subject' => $code, 'period' => $period ) )['statement']['held'][0];
		return $this->settle( array( 'user_id' => 'AL' === $code ? self::ALEX : self::JORDAN, 'say' => $say ) + $h['settle'] );
	}

	private function settle( array $p ): array {
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		self::again();
		$r = ZCC_REST::settle( new WP_REST_Request( $p ) );
		self::again();
		return is_wp_error( $r ) ? array( 'ok' => false, 'message' => $r->get_error_message() ) : $r->get_data();
	}

	private static function lock( int $who, string $month ): array {
		self::again();
		return ZCC_Month_Lock::answer( self::ADMIN, $who, $month );
	}

	private static function decided(): string {
		$m = new ReflectionMethod( 'ZCC_Admin', 'render_decided' );
		$m->setAccessible( true );
		ob_start();
		$m->invoke( null );
		return (string) ob_get_clean();
	}

	/** The table of sales that were given away by hand, as rows: invoice id => { code, user_id, over }. */
	private function given( array $rows ): void {
		ZCC_Attribution::$override_lookup = static function ( $id ) use ( $rows ) { return $rows[ $id ] ?? ''; };
	}

	/* ── what is asked ────────────────────────────────────────────────────── */

	public function test_an_item_without_a_known_cost_waits_however_lines_are_read(): void {
		unset( $GLOBALS['zdz_test_options']['zcc_cost_book']['gadget'] );
		$this->sale( 1, array( array( 'Gadget (AL)', '', 1, 3000 ) ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'no_cost' ) ) ), self::short() );
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'costs_from' => '2026-01' );
		$this->assertSame( array( 0.0, array( '1001' => array( 'no_cost' ) ) ), self::short(), 'read with care' );
		$GLOBALS['zcc_test_catalog']['gadget']['type'] = 'service';
		$this->assertSame( array( 300.0, array() ), self::short(), 'a service needs none' );
	}

	public function test_words_and_a_quantity_that_say_two_numbers_wait(): void {
		$this->sale( 1, array( array( '14 x Widget A (AL)', '', 12, 5000 ) ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'goods' ) ) ), self::short(), '14, or 12?' );
		$this->sale( 1, array( array( '12 x Widget A (AL)', '', 12, 5000 ) ) );
		$this->assertSame( array( 380.0, array() ), self::short() );
	}

	public function test_a_sale_that_comes_to_nothing_by_the_very_mistake_waits(): void {
		$this->sale( 1, array( array( 'Tip (AL)', 'for Widget B', 1, 3000 ) ) );
		$this->sale( 2, array( array( 'Widget A (AL)', '(40)', 1, 3600 ) ) );                        // 40 of them cost 4,000
		$this->sale( 3, array( array( 'Widget B (AL)', '', 1, 0 ), array( 'Mystery part', '', 1, 0 ) ) );   // nothing billed: nothing to ask
		$this->assertSame( array( 0.0, array( '1001' => array( 'read_as_money' ), '1002' => array( 'cost_above_price' ) ) ), array( self::short()[0], self::sorted( self::short()[1] ) ) );
		self::lock( self::ALEX, '2026-02' );
		$this->assertSame( array( 3 ), ZCC_Ledger::get_finalized_invoice_ids( self::ALEX, '2026-02' ), 'not locked at nothing' );
		$this->sale( 1, array( array( 'Widget B (AL)', '', 1, 3000 ) ) );
		$this->assertSame( 300.0, self::short()[0], 'put right, and paid' );
	}

	private static function sorted( array $a ): array {
		ksort( $a );
		return $a;
	}

	public function test_a_refund_that_names_an_item_asks_whether_the_sale_stands(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Refund', 'Widget A came back', 1, -500 ) ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'refunded' ) ) ), self::short() );
		$this->plan( self::ALEX, array( 'zdz_comp_base' => 'billed' ) );
		$this->assertSame( array( '1001' => array( 'refunded' ) ), self::short()[1], 'whatever they earn on' );
		$this->plan( self::ALEX, array( 'zdz_comp_base' => 'net' ) );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Refund', 'paid twice', 1, -500 ) ) );
		$this->assertSame( array( 40.0, array() ), self::short(), 'an overpayment is no question' );
	}

	public function test_what_the_price_book_guessed_waits_and_what_it_knows_does_not(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Pv_Wpdb();
		$GLOBALS['zdz_test_options']['zdz_item_engine_schema'] = 1;
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Price_Book::pack_apply( PriceBookTest::pack_files(), 'example-business' );
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZCC_Material_Cost::save( array( 'start_date' => '2026-01-01', 'confirm_past' => 1, 'families' => array( 'example_shelves' => 'other' ) ), self::ADMIN, '2026-01-10' );
		$this->sale( 1, array( array( 'Example shelf (AL)', 'plain or carved, 20 x 40', 1, 1000 ) ) );
		$c = self::calc();
		$this->assertSame( array( 0.0, array( 'price_book' ), 95.0 ), array( $c['summary']['total_commission'], ZCC_Held::kinds( $c['held'][0]['questions'] ), $c['held'][0]['commission'] ), 'plain costs 50, carved 80: the first one was taken' );
		$this->sale( 1, array( array( 'Example carved shelf (AL)', '20 x 40', 10, 740 ) ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'price_book' ) ) ), self::short(), 'ten pieces that cost 800 are hardly a fee' );
		$this->sale( 1, array( array( 'Example carved shelf (AL)', '20 x 40', 1, 1000 ) ) );
		$this->assertSame( array( 92.0, array() ), self::short(), 'the price book knows it: that the catalog has no such item is no question' );
		$this->sale( 1, array( array( 'Example carved shelf (AL)', 'adjusted', 1, 60 ) ) );
		$this->assertSame( array( 6.0, array() ), self::short(), 'one, far under its price, without a size: a fee' );
	}

	public function test_a_shared_sale_with_one_pool_asks_everybody_on_it(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 5, 'zdz_comp_base' => 'billed' ) );
		$this->sale( 1, array( array( 'Widget A (AL/JO)', '', 1, 100 ), array( 'Mystery part', '', 1, 5000 ) ) );
		foreach ( array( self::ALEX, self::JORDAN ) as $who ) {
			$this->assertSame( array( 0.0, array( '1001' => array( 'no_match' ) ) ), self::short( $who ), 'the pool hangs on a cost that nobody knows' );
		}
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['splits']['pool_rate_policy'] = 'own';
		$this->assertSame( array( 127.5, array() ), self::short( self::JORDAN ), 'each by their own plan: 5 percent of 2,550 billed' );
		$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[1] );
	}

	/* ── whose sale it is ─────────────────────────────────────────────────── */

	public function test_a_whole_sale_that_is_locked_is_not_paid_again_in_halves(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ), '2026-01-10' );
		$this->assertSame( 100.0, self::lock( self::ALEX, '2026-01' )['commission'] );
		$this->sale( 1, array( array( 'Widget A (AL/JO)', '', 1, 1100 ) ), '2026-01-10' );
		$this->assertSame( array( 0.0, array( '1001' => array( 'locked_for_other' ) ) ), self::short( self::JORDAN, self::JAN ) );
		$c = self::calc( self::ALEX, self::JAN );
		$this->assertSame( array( 100.0, 'Locked with other shares' ), array( $c['summary']['total_commission'], $c['flags'][0]['description'] ), 'what was locked stands, with a remark' );
	}

	public function test_a_shared_sale_is_locked_by_one_after_the_other_without_a_question(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
		$this->sale( 1, array( array( 'Widget A (AL/JO)', '', 1, 1100 ) ), '2026-01-10' );
		$this->assertSame( 50.0, self::lock( self::ALEX, '2026-01' )['commission'] );
		$this->assertSame( array( 50.0, array() ), self::short( self::JORDAN, self::JAN ) );
		$this->assertSame( 50.0, self::lock( self::JORDAN, '2026-01' )['commission'] );
		$this->assertSame( array(), self::calc( self::ALEX, self::JAN )['flags'] );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ), '2026-01-10' );
		$this->assertSame( 'Locked with other shares', self::calc( self::ALEX, self::JAN )['flags'][0]['description'], 'the other half is paid to nobody: a person is told' );
	}

	public function test_a_row_from_before_shares_were_kept_says_by_its_amounts_whether_it_was_a_whole_sale(): void {
		$row = array( 'user_id' => 7, 'net_commissionable' => 1000, 'split_json' => null );
		$this->assertSame( array( 7 ), ZCC_Split::people_of_row( $row + array( 'net_attributed' => 1000 ) ) );
		$this->assertSame( array(), ZCC_Split::people_of_row( $row + array( 'net_attributed' => 500 ) ), 'shared, with whom is not known' );
		$this->assertSame( array( 7 ), ZCC_Split::people_of_row( array( 'split_json' => '{}' ) + $row ) );
		$this->assertSame( array( 5, 7 ), ZCC_Split::people_of_row( array( 'split_json' => '{"shares":[{"party":7},{"party":5}]}' ) + $row ) );
	}

	public function test_a_sale_given_by_hand_wins_over_the_codes_that_were_read_and_over_no_others(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$this->given( array( 1 => array( 'code' => 'JO', 'user_id' => self::JORDAN, 'over' => 'AL' ) ) );
		$this->assertSame( array( array( 0.0, array() ), array( 20.0, array() ) ), array( self::short(), self::short( self::JORDAN ) ), 'it is Jordan\'s, and nobody has to change the invoice' );
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JX' ) );
		$this->assertSame( array( array( 0.0, array() ), array( 20.0, array() ) ), array( self::short(), self::short( self::JORDAN ) ), 'a person, not a code' );
		$this->sale( 1, array( array( 'Widget A (AL/ZZ)', '', 1, 500 ) ) );
		$this->assertSame( array( '1001' => array( 'given_to_other', 'unknown_beside' ) ), self::short()[1], 'other codes than were read' );
	}

	public function test_a_sale_given_by_hand_from_before_goes_by_its_code_and_waits_when_that_says_nothing(): void {
		$this->sale( 1, array( array( 'Widget A (AL/JO)', '', 1, 500 ) ) );
		$this->given( array( 1 => 'JO' ) );
		$this->assertSame( array( '1001' => array( 'given_to_other' ) ), self::short()[1], 'given to one, and the invoice names two' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$this->given( array( 1 => 'QQ' ) );
		$this->assertSame( array( '1001' => array( 'given_to_other' ) ), self::short()[1], 'to a code that nobody has any more' );
		$this->sale( 1, array( array( 'Widget A', '', 1, 500 ) ) );
		$this->given( array( 1 => 'AL' ) );
		$this->assertSame( array( 40.0, array() ), self::short() );
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL' ) );
		$this->assertSame( array( 40.0, array() ), self::short(), 'when the invoice was made, only Alex had it' );
		$this->sale( 1, array( array( 'Widget A', '', 1, 500 ) ), '2026-03-20' );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short( self::ALEX, array( '2026-03-01', '2026-03-31' ) )[1], 'the code is that of two people now' );
	}

	public function test_a_sale_of_a_shared_code_does_not_fall_to_whoever_keeps_the_code(): void {
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL' ) );
		$this->sale( 1, array( array( 'Widget A (AL)', 'sold by Jordan', 1, 9100 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => (string) self::ALEX ) );
		$this->assertSame( array( 'AL' ), ZCC_Review::open()['held:1:101']['codes'] );
		ZCC_Shared_Code::$today = '2026-02-15';
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JX' ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'code_of_two' ) ) ), self::short(), 'it waited for that, and nobody has said whose it is' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short()[1], 'and goes on waiting' );
		$this->assertTrue( $this->press( 'AL', 'pay' )['ok'] );
		$this->assertSame( array( 900.0, array() ), self::short() );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 600 ) ), '2026-02-20' );
		$this->assertSame( array( 950.0, array() ), self::short(), 'the next one is Alex\'s' );
	}

	/** Ways in which such a sale once fell to one of the two, without a word. */
	public function test_a_shared_code_is_remembered_whoever_changes_what(): void {
		$shared = function (): void {
			unset( $GLOBALS['zdz_test_options'][ ZCC_Shared_Code::OPTION ] );
			ZCC_Shared_Code::$today = '2026-02-12';
			$this->plan( self::ALEX, array( 'zdz_party_code' => 'AL' ) );
			$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL', 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
			$GLOBALS['zdz_test_options'][ ZCC_Review::OPTION ] = array();
			$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ) );
		};
		$asks = array( '1001' => array( 'code_of_two' ) );

		$shared();
		$this->assertSame( $asks, self::short()[1] );
		$this->plan( self::ALEX, array( 'zdz_party_code' => 'AX' ) );
		$this->assertSame( array( array( 0.0, array() ), array( 0.0, $asks ) ), array( self::short(), self::short( self::JORDAN ) ), 'the first of them gets the new code' );

		$shared();
		$this->ask( self::ADMIN, array( 'subject' => (string) self::ALEX ) );
		ZCC_Review::dismiss( 'held:1:101' );
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JX' ) );
		$this->assertSame( $asks, self::short()[1], 'somebody took it off the list' );

		$shared();
		$this->assertNull( ZCC_Shared_Code::before_meta( null, self::JORDAN, 'zdz_party_code' ), 'and it says nothing against the change' );
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JX' ) );
		$this->assertSame( $asks, self::short()[1], 'nobody had opened Commission before the code was changed' );

		$this->sale( 1, array( array( 'Widget A (AL/JX)', '', 1, 1100 ) ) );
		$this->assertSame( $asks, self::short()[1], 'a second code is written on it' );
		$this->assertSame( array( 50.0, array() ), self::short( self::JORDAN ), 'whose own code is clear' );
	}

	public function test_a_colleague_who_comes_later_does_not_make_the_sales_from_before_wait(): void {
		ZCC_Shared_Code::$today = '2026-02-08';
		self::short();
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-05' );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-20' );
		ZCC_Shared_Code::$today = '2026-02-20';
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL' ) );
		$this->assertSame( array( 40.0, array( '1002' => array( 'code_of_two' ) ) ), self::short(), 'the first one was made when only Alex had the code' );
		ZCC_Shared_Code::$today = '2026-02-22';
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JO' ) );
		self::short();
		$this->sale( 3, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-25' );
		$this->assertSame( array( 80.0, array( '1002' => array( 'code_of_two' ) ) ), self::short(), 'and the third one again' );
	}

	public function test_a_code_that_goes_to_somebody_new_does_not_take_the_old_sales_along(): void {
		ZCC_Shared_Code::$today = '2026-02-08';
		self::short();
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-02-05' );
		ZCC_Shared_Code::$today = '2026-02-15';
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JX' ) );
		self::short();
		$this->plan( self::SAM, array( 'zdz_party_code' => 'JO', 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
		$c = self::calc( self::SAM );
		$this->assertSame( array( 0.0, 'code_of_two' ), array( $c['summary']['total_commission'], $c['held'][0]['questions'][0]['ask'] ) );
		$this->assertStringContainsString( 'The code JO is that of User 102, or was when the invoice was made', $c['held'][0]['questions'][0]['reason'] );
		$this->sale( 2, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-02-20' );
		$this->assertSame( 40.0, self::short( self::SAM )[0], 'their own' );
		$this->sale( 1, array( array( 'Widget A (JX)', '', 1, 500 ) ), '2026-02-05' );
		$this->assertSame( array( 20.0, array() ), self::short( self::JORDAN ), 'put right on the invoice, with a code that is newer than it' );
	}

	public function test_what_is_known_of_codes_is_written_once_a_day_and_when_something_changes(): void {
		ZCC_Shared_Code::$today = '2026-02-08';
		self::short();
		$was = ZCC_Shared_Code::all();
		$this->assertSame( array( '2026-02-08', array( array( 'people' => array( self::ALEX ), 'since' => '', 'until' => '' ) ) ), array( $was['day'], $was['codes']['AL'] ) );
		ZCC_Shared_Code::$today = '2026-02-09';
		self::short();
		$this->assertSame( array( 'day' => '2026-02-09' ) + $was, ZCC_Shared_Code::all() );
		$GLOBALS['zdz_test_options'][ ZCC_Shared_Code::OPTION ] = 'broken';
		$this->assertSame( array(), ZCC_Shared_Code::others( 'AL', self::ALEX, '2026-02-08' ) );
	}

	/* ── given by hand, from the button on ────────────────────────────────── */

	private function gifts(): void {
		require_once __DIR__ . '/support/commission-gifts-db.php';
		defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
		$GLOBALS['wpdb']                  = new ZCC_Test_Gifts();
		ZCC_Attribution::$override_lookup = null;
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
	}

	public function test_a_gift_that_is_taken_back_takes_its_decision_along(): void {
		$this->gifts();
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ), '2026-01-10' );
		self::lock( self::ALEX, '2026-01' );
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 1100 ) ), '2026-01-10' );
		$this->ask( self::ADMIN, array( 'subject' => 'JO', 'period' => '2026-01' ) );
		$this->assertStringContainsString( 'User 101 ($100.00)', self::calc( self::JORDAN, self::JAN )['held'][0]['questions'][0]['reason'], 'and how much is locked for whom' );
		$this->assertStringStartsWith( 'Invoice 1001 counts as a sale of User 102 from now on. It counts in January 2026.', ZCC_Admin::gave( 'held:1:102', 'JO', self::ADMIN ) );
		$this->assertSame( array( 100.0, array() ), self::short( self::JORDAN, self::JAN ) );
		$this->assertSame( 'Taken back. Whose sale it is goes by the invoice and its records again.', ZCC_Held::take_gift_back( 1, self::ADMIN )['message'] );
		$this->assertSame( array( 0.0, array( '1001' => array( 'locked_for_other' ) ) ), self::short( self::JORDAN, self::JAN ) );
		$this->ask( self::ADMIN, array( 'subject' => 'JO', 'period' => '2026-01' ) );
		ZCC_Admin::gave( 'held:1:102', 'JO', self::ADMIN );
		self::lock( self::JORDAN, '2026-01' );
		$this->assertSame( array( false, 'That sale is locked for whom it was given to, so it stays as it was paid.' ), array_slice( array_values( ZCC_Held::take_gift_back( 1, self::ADMIN ) ), 0, 2 ) );
		$this->assertSame( self::JORDAN, ZCC_Attribution::given( 1 )['user_id'] );
	}

	public function test_a_sale_given_into_a_locked_month_is_named_and_stays_on_the_list(): void {
		$this->gifts();
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-01-10' );
		$this->sale( 2, array( array( 'Widget A', '', 1, 1100 ) ), '2026-01-12' );
		$this->ask( self::ADMIN, array( 'subject' => 'JO', 'period' => '2026-01' ) );
		$this->assertSame( 40.0, self::lock( self::JORDAN, '2026-01' )['commission'] );
		$this->assertSame( 'Invoice 1002 counts as a sale of User 102 from now on. January 2026 was locked without it: open that month in Commission and lock it again.', ZCC_Admin::gave( 'sale:2', 'JO', self::ADMIN ) );
		$this->assertSame( array( 'to_lock', array( self::JORDAN ), '2026-01' ), array_values( array_intersect_key( ZCC_Review::open()['held:2:102'], array( 'reason' => 1, 'people' => 1, 'month' => 1 ) ) ) );
		$this->assertSame( 140.0, self::lock( self::JORDAN, '2026-01' )['commission'] );
		$this->ask( self::ADMIN, array( 'subject' => 'JO', 'period' => '2026-01' ) );
		$this->assertSame( array(), ZCC_Review::open() );
	}

	public function test_a_gift_with_another_question_left_is_on_the_list_of_its_new_owner(): void {
		$this->gifts();
		$this->sale( 1, array( array( 'Widget A (AL/ZZ)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertStringContainsString( 'Something else on it is in question, so it waits', ZCC_Admin::gave( 'held:1:101', 'JO', self::ADMIN ) );
		$row = ZCC_Review::open()['held:1:102'];
		$this->assertSame( array( array( 'no_match' ), '' ), array( $row['asks'], $row['asked'] ) );
		$this->ask( self::ADMIN, array( 'subject' => 'JO' ) );
		$this->assertSame( array( 'held:1:102' ), array_keys( ZCC_Review::open() ) );
		$this->assertNotSame( '', ZCC_Review::open()['held:1:102']['asked'], 'now it can be settled' );
	}

	public function test_a_shared_sale_is_not_given_away_whole(): void {
		$this->gifts();
		$this->sale( 1, array( array( 'Widget A (AL/JO/ZZ)', '', 1, 1100 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertTrue( ZCC_Review::open()['held:1:101']['shared'] );
		$this->assertStringContainsString( 'would take their shares away', ZCC_Admin::gave( 'held:1:101', 'AL', self::ADMIN ) );
		$this->assertSame( array(), $GLOBALS['wpdb']->rows );
	}

	public function test_a_gift_to_somebody_who_has_no_plan_any_more_waits_for_a_person(): void {
		$this->gifts();
		$this->sale( 1, array( array( 'Widget A', '', 1, 500 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		ZCC_Admin::gave( 'sale:1', 'JO', self::ADMIN );
		$this->assertSame( 40.0, self::short( self::JORDAN )[0] );
		$GLOBALS['zdz_test_user_meta'][ self::JORDAN ] = array( 'zdz_party_code' => 'JO' );
		$c = self::calc();
		$this->assertSame( array( 'given_without_plan' ), array_column( $c['review'], 'reason' ) );
	}

	/** The update names the person behind a code of before, so that a new colleague with the same letters does not get the sale. */
	public function test_an_update_names_the_people_behind_codes_that_are_clear(): void {
		$this->gifts();
		foreach ( array( 1 => 'JO', 2 => 'QQ' ) as $id => $code ) {
			$GLOBALS['wpdb']->insert( 'wp_zcc_rep_overrides', array( 'invoice_id' => $id, 'rep_code' => $code ) );
		}
		ZCC_Rep_Overrides::name_people();
		$this->assertSame( array( self::JORDAN, 0 ), array( ZCC_Rep_Overrides::given( 1 )['user_id'], ZCC_Rep_Overrides::given( 2 )['user_id'] ) );
	}

	public function test_a_record_that_names_somebody_the_invoice_does_not(): void {
		$recorded = static function ( array $ids ): void {
			$GLOBALS['zdz_test_filters']['zcc_attribution_people'] = static function ( $p, $inv, $role ) use ( $ids ) {
				return 'sale' === $role ? array_map( static function ( $id ) { return array( 'user_id' => $id, 'source' => 'territories' ); }, $ids ) : $p;
			};
		};
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$recorded( array( self::ALEX, self::JORDAN ) );
		$this->assertSame( array( 0.0, array( '1001' => array( 'records_differ' ) ) ), self::short() );
		$this->sale( 1, array( array( 'Widget A (AL/JO)', '', 1, 500 ) ) );
		$this->assertSame( array( 20.0, array() ), self::short(), 'the invoice names both' );
		$recorded( array( self::JORDAN ) );
		$this->assertSame( array( 20.0, array() ), self::short(), 'an estimate has one salesperson; the invoice says who shared the sale' );
	}

	public function test_a_code_on_another_line_is_asked_about_when_it_is_one_of_the_team(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Widget B (ZZ)', '', 1, 5000 ) ) );
		$c = self::calc();
		$this->assertSame( array( 540.0, array( 'A code nobody has' ), 'info' ), array( $c['summary']['total_commission'], array_column( $c['flags'], 'description' ), $c['flags'][0]['severity'] ), 'nobody knows it: a remark' );
		$this->sale( 2, array( array( 'Widget A (AL)', 'in (PVC)', 1, 500 ) ) );
		$this->assertCount( 1, self::calc()['flags'], 'a word that is as long as nobody\'s code is none' );
		$GLOBALS['zdz_test_filters']['zdz_party_selectable_people'] = static function ( $all ) { return array_merge( (array) $all, array( array( 'user_id' => 150, 'initials' => 'ZZ', 'name' => 'Zoe Example' ) ) ); };
		$ready = new ReflectionProperty( 'ZCC_FreshBooks', 'memo' );
		$ready->setAccessible( true );
		self::again();
		$ready->setValue( null, array( 'roster_initials' => array( 'AL', 'JO', 'ZZ' ) ) );
		$c = ZCC_Statement::work_out( self::ALEX, ...self::FEB );
		$this->assertSame( array( '1001' => array( 'unknown_beside' ) ), array_map( array( 'ZCC_Held', 'kinds' ), array_column( $c['held'], 'questions', 'invoice_number' ) ), 'somebody of the team without a pay plan' );
	}

	public function test_a_credit_waits_when_it_is_not_clear_whose_it_is(): void {
		$this->sale( 1, array( array( 'Widget B (AL/ZZ)', '', 1, -500 ) ) );
		$this->sale( 2, array( array( 'Widget B (AL)', '', 1, -500 ) ), '2026-02-12' );
		$this->assertSame( array( -50.0, array( '1001' => array( 'unknown_beside' ) ) ), self::short() );
	}

	/* ── what was decided ─────────────────────────────────────────────────── */

	public function test_nothing_is_paid_stands_when_its_question_goes_away(): void {
		$this->riddle();
		$this->assertTrue( $this->press( 'AL', 'not' )['ok'] );
		$this->assertSame( array( 0.0, array() ), self::short() );
		$GLOBALS['zcc_test_catalog']['mystery'] = array( 'id' => 'mystery', 'display_name' => 'Mystery', 'subtype' => 'gadget', 'type' => 'service', 'aliases' => array( 'mystery part' ), 'attributes' => array() );
		$this->assertSame( array( 0.0, array( '1001' => array( 'refused_before' ) ) ), self::short(), 'somebody adds the item to the catalog' );
		$this->assertStringContainsString( 'It was decided that this person is paid nothing on it: User 201', $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement']['held'][0]['asks'][0]['text'] );
		$this->assertTrue( $this->press( 'AL', 'not' )['ok'] );
		$this->assertSame( array( 0.0, array() ), self::short(), 'decided once more' );
		ZCC_Held::take_back( 'sale:101:1', self::ADMIN );
		$this->assertSame( array( 70.0, array() ), self::short() );
	}

	public function test_a_refusal_can_be_turned_into_a_payment_whatever_is_in_question_by_then(): void {
		$this->riddle();
		$this->press( 'AL', 'not' );
		$this->riddle( 1, '2026-02-10', 800 );
		$this->assertSame( array( '1001' => array( 'no_match', 'refused_before' ) ), self::short()[1] );
		$this->press( 'AL', 'pay' );
		$this->assertSame( array( 120.0, array() ), self::short() );
	}

	public function test_a_sale_settled_after_its_month_was_locked_stays_on_the_list_until_it_is_locked_too(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-01-10' );
		$this->riddle( 2, '2026-01-12' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		self::lock( self::ALEX, '2026-01' );
		$row = ZCC_Review::open()['held:2:101'];
		$this->assertSame( 'Invoice 1002 is paid as it was worked out. January 2026 was locked without it: open that month in Commission and lock it again.', ZCC_Admin::settled( array( 'key' => 'held:2:101', 'say' => 'pay', 'asked' => $row['asked'] ), self::ADMIN ) );
		$this->assertStringContainsString( 'Open that month in Commission and lock it', ZCC_Review::why( ZCC_Review::open()['held:2:101'] ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertArrayHasKey( 'held:2:101', ZCC_Review::open(), 'looking at it does not lock it' );
		$this->assertSame( 110.0, self::lock( self::ALEX, '2026-01' )['commission'] );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertSame( array(), ZCC_Review::open() );
	}

	public function test_a_question_that_goes_away_after_the_lock_leaves_the_sale_to_be_locked(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-01-10' );
		$this->riddle( 2, '2026-01-12' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		self::lock( self::ALEX, '2026-01' );
		$GLOBALS['zcc_test_catalog']['mystery'] = array( 'id' => 'mystery', 'display_name' => 'Mystery', 'subtype' => 'gadget', 'type' => 'service', 'aliases' => array( 'mystery part' ), 'attributes' => array() );
		$this->ask( self::ALEX, array( 'period' => '2026-01' ) );   // the salesperson looks first
		$this->assertSame( 'to_lock', ZCC_Review::open()['held:2:101']['reason'] );
		self::lock( self::ALEX, '2026-01' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertSame( array(), ZCC_Review::open() );
	}

	public function test_the_same_when_the_month_could_not_be_locked_because_of_it(): void {
		$this->sale( 5, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2025-12-10' );
		self::lock( self::ALEX, '2025-12' );
		$this->riddle( 1, '2026-01-10' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->riddle_solved();
		$this->ask( self::ALEX, array( 'period' => '2026-01' ) );
		$this->assertSame( 'to_lock', ZCC_Review::open()['held:1:101']['reason'] );
	}

	private function riddle_solved(): void {
		$GLOBALS['zcc_test_catalog']['mystery'] = array( 'id' => 'mystery', 'display_name' => 'Mystery', 'subtype' => 'gadget', 'type' => 'service', 'aliases' => array( 'mystery part' ), 'attributes' => array() );
	}

	/** With nothing but a question in a month there is no lock, and the page of the months does not know it. */
	public function test_a_month_with_nothing_but_a_question_is_not_forgotten_once_it_is_settled(): void {
		$this->riddle( 1, '2026-01-10' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertFalse( self::lock( self::ALEX, '2026-01' )['ok'] );
		$row = ZCC_Review::open()['held:1:101'];
		$say = array( 'key' => 'held:1:101', 'say' => 'pay', 'asked' => $row['asked'] );
		$this->assertSame( 'Invoice 1001 is paid as it was worked out. It counts in January 2026.', ZCC_Admin::settled( $say, self::ADMIN ), 'nobody locks months here' );
		$this->assertSame( array(), ZCC_Review::open() );
		ZCC_Held::take_back( 'sale:101:1', self::ADMIN );
		$this->sale( 5, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2025-12-10' );
		self::lock( self::ALEX, '2025-12' );
		$this->assertSame( 'Invoice 1001 is paid as it was worked out. January 2026 is over: open that month in Commission and lock it.', ZCC_Admin::settled( $say, self::ADMIN ) );
		$this->assertSame( 'to_lock', ZCC_Review::open()['held:1:101']['reason'] );
	}

	public function test_a_sale_that_is_somebody_elses_now_leaves_the_list(): void {
		$this->riddle();
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->sale( 1, array( array( 'Widget B (JO)', '', 1, 500 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL', 'period' => '2026-01' ) );
		$this->assertArrayHasKey( 'held:1:101', ZCC_Review::open(), 'another month says nothing of it' );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertSame( array(), ZCC_Review::open() );
	}

	public function test_a_month_is_locked_only_at_the_sum_that_was_shown(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$this->assertSame( 40.0, $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['lock']['shown'] );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 800 ) ) );
		self::again();
		$no = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02', 40.0 );
		$this->assertSame( array( false, 'February 2026 comes to $110.00 by now, and the page said $40.00. Nothing was locked. Calculate again, and look at what has changed.' ), array( $no['ok'], $no['message'] ) );
		$this->assertSame( array(), ZCC_Ledger::get_finalized_invoice_ids( self::ALEX, '2026-02' ) );
		$this->assertTrue( ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02', 110.0 )['ok'] );
		$this->assertTrue( ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02', 40.0 )['ok'], 'nothing new to lock' );
	}

	/** "Undo" on the page, and another answer after it, without the month being worked out in between. */
	public function test_what_is_taken_back_is_on_the_list_again_at_once(): void {
		$this->riddle();
		$ask = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement']['held'][0]['settle'] + array( 'user_id' => self::ALEX );
		$row = ZCC_Review::open()['held:1:101'];
		$this->assertTrue( $this->settle( $ask + array( 'say' => 'not' ) )['ok'] );
		$this->assertSame( array(), ZCC_Review::open() );
		$this->assertTrue( $this->settle( $ask + array( 'say' => 'back' ) )['ok'] );
		$this->assertSame( array_diff_key( $row, array( 'first_seen' => 1, 'last_seen' => 1 ) ), array_diff_key( ZCC_Review::open()['held:1:101'], array( 'first_seen' => 1, 'last_seen' => 1 ) ) );
		$this->assertTrue( $this->settle( $ask + array( 'say' => 'pay' ) )['ok'] );
		$this->assertSame( 70.0, self::short()[0] );
	}

	public function test_the_page_settles_only_what_it_showed(): void {
		$gone = 'That item has changed since this page was opened, or is gone. Look at it once more.';
		$this->assertSame( $gone, $this->settle( array( 'user_id' => 999, 'invoice_id' => 888, 'say' => 'pay', 'asked' => str_repeat( 'a', 32 ) ) )['message'], 'nobody, and no invoice' );
		$this->riddle();
		$old = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement']['held'][0]['settle']['asked'];
		$this->riddle( 1, '2026-02-10', 9000 );
		$new = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement']['held'][0]['settle']['asked'];
		$p   = array( 'user_id' => self::ALEX, 'invoice_id' => 1 );
		$this->assertSame( $gone, $this->settle( $p + array( 'say' => 'pay', 'asked' => $old ) )['message'], 'a page from before the invoice changed' );
		$this->assertArrayHasKey( 'held:1:101', ZCC_Review::open(), 'and the new question is still there' );
		$this->assertTrue( $this->settle( $p + array( 'say' => 'pay', 'asked' => $new ) )['ok'] );
		$this->assertSame( $gone, $this->settle( $p + array( 'say' => 'not', 'asked' => $new ) )['message'], 'another administrator with the same page' );
		$this->assertSame( 940.0, self::short()[0] );
		self::lock( self::ALEX, '2026-02' );
		$this->assertSame( 'That sale is locked, so it stays as it was paid.', $this->settle( $p + array( 'say' => 'back' ) )['message'] );
		$this->assertSame( 940.0, self::short()[0] );
	}

	public function test_a_refused_sale_is_not_lost_to_whoever_earns_it(): void {
		$this->riddle();
		$this->press( 'AL', 'not' );
		$own = $this->ask( self::ALEX );
		$this->assertSame( array( array( 'number' => '1001', 'customer' => 'Example Customer', 'date' => '2026-02-10', 'billed' => 800.0, 'why' => 'An administrator looked at this sale. Nothing is paid on it here.' ) ), $own['statement']['refused'] );
		$this->assertStringContainsString( '1 sale was looked at by an administrator, and nothing is paid on it.', $own['message'] );
		$this->assertArrayNotHasKey( 'empty', $own['statement'], 'not "no invoices"' );
		$GLOBALS['zdz_test_user_meta'][202] = array( 'zdz_data_permissions' => array( 'run_commission_calculation' => 'allow', 'view_others_commissions' => 'allow' ) );
		$this->assertSame( array( '1001' ), array_column( $this->ask( 202, array( 'subject' => 'AL' ) )['statement']['refused'], 'number' ), 'a payer who sees no costs' );
		$admin = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement'];
		$this->assertSame( array( array(), 'Not paid here' ), array( $admin['refused'], $admin['flags'][0]['line'] ), 'an administrator reads who decided it' );
	}

	public function test_the_decision_on_pieces_holds_their_number(): void {
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'pieces_from' => '2026-01' );
		$pay = static function (): array { self::again(); return ZCC_Installer_Pay::run_paycheck_for_party( self::SAM, ...self::FEB ); };
		$say = static function ( string $say ): void { ZCC_Admin::settled( array( 'key' => 'install:2:widget-a', 'say' => $say, 'asked' => ZCC_Review::open()['install:2:widget-a']['asked'] ), self::ADMIN ); };
		$this->sale( 2, array( array( '3 x Widget A', '', 12, 36000 ) ) );
		$this->assertSame( array( 'widget-a' => 12 ), $pay()['withheld'] );
		$say( 'pay' );
		$this->assertSame( 180.0, $pay()['paycheck']['total_pay'] );
		$this->sale( 2, array( array( '3 x Widget A', '', 120, 36000 ) ) );
		$this->assertSame( array( 0.0, array( 'widget-a' => 120 ) ), array( $pay()['paycheck']['total_pay'], $pay()['withheld'] ) );
		$say( 'not' );
		$this->assertSame( array( 0.0, array() ), array( $pay()['paycheck']['total_pay'], $pay()['withheld'] ) );
		$this->sale( 2, array( array( 'Widget A', '', 12, 36000 ) ) );
		$this->assertSame( array( 'refused_before' ), $pay()['review'][0]['asks'], 'put right on the invoice: refused is refused' );
	}

	public function test_the_rest_of_an_invoice_paid_in_parts_can_be_given_back(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ), '2026-01-10', array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 550 ) );
		self::lock( self::ALEX, '2026-01' );
		$this->b->put( ZCC_Test_Billing::invoice( 1, '2026-01-10', array( 'date_paid' => '2026-02-12', 'lines' => array( array( 'Widget A (AL)', '', 1, 1000 ), array( 'Mystery part', '', 1, 100 ) ) ) ) );
		$this->assertStringContainsString( 'its rest moves to the next month that is open', self::lock( self::ALEX, '2026-02' )['message'] );
		$this->press( 'AL', 'not' );
		$this->assertStringContainsString( 'Take back', self::decided() );
		$this->assertTrue( ZCC_Held::take_back( 'sale:101:1', self::ADMIN )['ok'] );
		$this->press( 'AL', 'pay' );
		self::lock( self::ALEX, '2026-02' );
		$this->assertStringContainsString( '<td>Locked</td>', self::decided(), 'now all of it is' );
	}

	public function test_an_old_decision_is_found_by_its_invoice(): void {
		for ( $i = 1; $i <= 101; $i++ ) {
			ZCC_Held::decide( 'sale:101:' . $i, 'not', str_repeat( 'a', 32 ), self::ADMIN, sprintf( '%07d', 5000 + $i ) );
		}
		$this->assertStringNotContainsString( 'value="sale:101:1"', self::decided() );
		$_GET['invoice'] = '5001';
		$this->assertStringContainsString( 'value="sale:101:1"', self::decided() );
		$_GET['invoice'] = '4711';
		$this->assertStringContainsString( 'Nothing was decided on that invoice.', self::decided() );
		unset( $_GET['invoice'] );
	}

	public function test_a_full_list_of_decisions_lets_go_of_payments_and_keeps_refusals(): void {
		$all = array( 'sale:1:1' => array( 'say' => 'not', 'asked' => 'x' ) );
		for ( $i = 1; $i < ZCC_Held::MAX; $i++ ) {
			$all[ 'sale:2:' . $i ] = array( 'say' => 'pay', 'asked' => 'x' );
		}
		$GLOBALS['zdz_test_options'][ ZCC_Held::OPTION ] = $all;
		ZCC_Held::flush();
		ZCC_Held::decide( 'sale:3:1', 'pay', str_repeat( 'a', 32 ), self::ADMIN );
		$now = ZCC_Held::all();
		$this->assertSame( array( ZCC_Held::MAX, true, false, true ), array( count( $now ), isset( $now['sale:1:1'] ), isset( $now['sale:2:1'] ), isset( $now['sale:3:1'] ) ) );
	}

	public function test_a_full_review_list_never_drops_what_is_in_question(): void {
		$this->riddle();
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$GLOBALS['zdz_test_options'][ ZCC_Review::OPTION ]['held:1:101']['last_seen'] = time() - 5184000;
		$rows = array();
		for ( $i = 1; $i <= ZCC_Review::MAX; $i++ ) {
			$rows[] = array( 'invoice_id' => 9000 + $i, 'invoice_number' => (string) $i, 'role' => 'sale', 'reason' => 'no_attribution' );
		}
		ZCC_Review::note( $rows );
		$this->assertSame( array( ZCC_Review::MAX, true ), array( count( ZCC_Review::open() ), isset( ZCC_Review::open()['held:1:101'] ) ) );
	}

	/** The same question in another language of the site is the same question. */
	public function test_what_is_asked_has_no_language(): void {
		$q = array( 'ask' => 'shares', 'amount' => 1000 );
		$this->assertSame( ZCC_Held::asked( array( $q + array( 'description' => 'Shared sale' ) ) ), ZCC_Held::asked( array( $q + array( 'description' => 'Venta compartida' ) ) ) );
		$this->assertSame( ZCC_Held::asked( array( array( 'ask' => ZCC_Held::REFUSED, 'description' => 'a', 'amount' => 0 ) ) ), ZCC_Held::asked( array( array( 'ask' => ZCC_Held::REFUSED, 'description' => 'b', 'amount' => 0 ) ) ) );
	}

	/* ── parts, tiers, and what is no question ────────────────────────────── */

	public function test_other_shares_after_a_part_was_locked_are_a_question(): void {
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['part_paid'] = 'share';
		$this->plan( self::JORDAN, array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 1100 ) ), '2026-01-10', array( 'v3_status' => 'partial', 'status' => 8, 'owed' => 550 ) );
		$this->assertSame( 50.0, self::lock( self::ALEX, '2026-01' )['commission'] );
		$this->b->put( ZCC_Test_Billing::invoice( 1, '2026-01-10', array( 'date_paid' => '2026-02-12', 'lines' => array( array( 'Widget A (AL/JO)', '', 1, 1100 ) ) ) ) );
		$this->assertSame( array( array( 0.0, array( '1001' => array( 'locked_otherwise' ) ) ), array( 0.0, array( '1001' => array( 'locked_for_other' ) ) ) ), array( self::short(), self::short( self::JORDAN ) ) );
		$this->assertStringContainsString( 'locked for this person at $50.00', self::calc()['held'][0]['questions'][0]['reason'] );
	}

	public function test_a_shared_sale_of_people_paid_by_tiers_alone_waits_instead_of_paying_nobody(): void {
		$this->plan( self::ALEX, array( 'zdz_comp_tiers' => array( array( 'ceiling' => null, 'rate' => 5 ) ), 'zdz_comp_structure' => 'tiered', 'zdz_comp_rate_percent' => '' ) );
		$this->sale( 1, array( array( 'Widget B (AL/JO)', '', 1, 1000 ) ) );
		$this->assertSame( array( '1001' => array( 'shares' ) ), self::short()[1] );
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['splits']['pool_rate_policy'] = 'own';
		$this->assertSame( array( 25.0, array() ), self::short() );
	}

	public function test_a_fee_or_a_tip_that_names_what_was_sold_is_a_remark(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Credit card processing fee', 'Widget A', 1, 7.4 ), array( 'Tip', 'Widget A looks great', 1, 30 ) ) );
		$c = self::calc();
		$this->assertSame( array( 40.0, 0, array( 'info', 'info' ) ), array( $c['summary']['total_commission'], count( $c['held'] ), array_column( $c['flags'], 'severity' ) ) );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Widget A', 'credit card on file', 1, 3000 ) ) );
		$this->assertSame( array( '1001' => array( 'read_as_money' ) ), self::short()[1], 'more than what was sold of it: that is hardly a fee' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 3000 ), array( 'Widget A', 'paid by credit card', 1, 2900 ) ) );
		$this->assertSame( array( '1001' => array( 'read_as_money' ) ), self::short()[1], 'nor is one that is nearly as large' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 3000 ), array( 'Widget A', 'credit card fee', 1, 90 ) ) );
		$this->assertSame( array(), self::short()[1], 'a fee of three percent is a fee' );
	}

	public function test_a_name_that_costs_nothing_is_said_once(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Permit (AL)', 'for the city', 1, 85 ) ) );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'permit', '', 1, 15 ), array( 'Permit holder', '', 1, 100 ) ) );
		$h = array_column( $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement']['held'], 'asks', 'number' );
		$this->assertSame( array( array( 'Permit' ), array( 'permit', 'Permit holder' ) ), array( array_column( $h['1001'], 'name' ), array_column( $h['1002'], 'name' ) ) );
		$this->assertStringNotContainsString( 'Permit', (string) json_encode( $this->ask( self::ALEX ) ), 'a salesperson reads nothing of it' );
		$r = ZCC_REST::no_cost( new WP_REST_Request( array( 'name' => 'Permit' ) ) )->get_data();
		$this->assertStringStartsWith( 'Lines called "Permit" are work or a fee from now on', $r['message'] );
		$this->assertSame( array( 48.5, array( '1002' => array( 'no_match' ) ) ), self::short(), 'the holder is something else' );
		$this->assertSame( array( 'Permit' ), ZCC_Reading::words( 'no_cost_lines' ) );
		$this->assertTrue( is_wp_error( ZCC_REST::no_cost( new WP_REST_Request( array( 'name' => ' (AL) ' ) ) ) ) );
		$this->assertSame( 'Taken back.', ZCC_REST::no_cost( new WP_REST_Request( array( 'name' => 'permit', 'take_back' => true ) ) )->get_data()['message'] );
		$this->assertSame( array( array(), '' ), array( ZCC_Reading::words( 'no_cost_lines' ), ZCC_Reading::line_name( array( 'description' => 'Fix the gate for Casey' ) ) ), 'the text of a line without a name is not kept' );
	}

	public function test_a_name_with_odd_signs_can_cost_nothing_too(): void {
		foreach ( array( 'Labor <2 hours', 'Rush 50%af', 'Trip (AL (north)) to the site', 'Fahrt für Müller & Söhne', "Driver's \"extra\"", '日本語' ) as $i => $name ) {
			$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( $name, '', 1, 85 ) ) );
			$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[1], $name );
			$this->assertFalse( is_wp_error( ZCC_REST::no_cost( new WP_REST_Request( array( 'name' => $name ) ) ) ), $name );
			$this->assertSame( array(), self::short()[1], $name . ': said once, and not asked again' );
			$kept = ZCC_Reading::words( 'no_cost_lines' );
			$this->assertSame( $kept, ZCC_Reading::clean( 'no_cost_lines', array_map( static function ( $w ) { return htmlspecialchars( $w, ENT_NOQUOTES ); }, $kept ) ), $name . ': the settings page keeps it as it is' );
			ZCC_REST::no_cost( new WP_REST_Request( array( 'name' => $name, 'take_back' => true ) ) );
			$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[1], $name . ': taken back' );
		}
	}

	/* ── what is said beside it ───────────────────────────────────────────── */

	public function test_some_days_of_a_month_say_that_a_sale_waits_on_the_others(): void {
		$this->sale( 1, array( array( 'Mystery part (JO)', '', 1, 2000 ) ), '2026-02-03' );
		$this->sale( 3, array( array( 'Widget B (JO)', '', 1, 1000 ) ), '2026-02-20' );
		$a = $this->ask( self::ADMIN, array( 'subject' => 'JO', 'date_start' => '2026-02-15', 'date_end' => '2026-02-28', 'period' => '' ) );
		$this->assertSame( array( 50.0, array(), '1 sale on other days of the month is in question too. Once it is settled, the tiers can change this figure.' ), array( $a['amount'], $a['statement']['held'], $a['statement']['outside'] ) );
		$this->assertStringEndsWith( $a['statement']['outside'], $a['message'] );
	}

	public function test_a_new_cost_says_what_it_does_to_what_waits(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-cost-effect.php';
		$words = static function (): string {
			$open = ZCC_Cost_Effect::open_lines( 'gadget' );
			$was  = ZCC_Cost_Effect::sums( 'gadget', $open );
			return ZCC_Cost_Effect::words( $open, $was, $was );
		};
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array( 'gadget' => array( 'cost_type' => 'per_unit', 'cost' => 9 ) );
		$this->assertStringStartsWith( 'It is the first cost that is kept here: from now on a sale waits', $words() );
		$GLOBALS['zdz_test_options']['zcc_cost_book']['widget-a'] = array( 'cost_type' => 'per_unit', 'cost' => 100 );
		$this->assertSame( 'No month that is not locked changes by it, as far as commissions were worked out. A sale that waits because of a cost is worked out again when its month is opened.', $words() );
		ZCC_Test_World::pay_as_worked_out();
		$this->assertSame( 'No month that is not locked changes by it, as far as commissions were worked out.', $words() );
	}

	public function test_the_two_counts_of_a_pay_sheet_leave_out_the_same_pieces(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-pieces-check.php';
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'pieces_from' => '2026-02' );
		$this->sale( 1, array( array( 'Widget A', '', 2, 600 ) ), '2026-01-20' );
		$this->sale( 2, array( array( '3 x Widget A', '', 12, 3600 ) ), '2026-02-10' );
		$p = ZCC_Installer_Pay::run_paycheck_for_party( self::SAM, '2026-01-15', '2026-02-28' );
		$c = ZCC_Pieces_Check::beside( self::SAM, ZCC_FreshBooks::get_invoices( '2026-01-15', '2026-02-28', null ) );
		$this->assertSame( array( 30.0, 30.0 ), array( $p['paycheck']['total_pay'], $c['pay_now'] ) );
	}
}
