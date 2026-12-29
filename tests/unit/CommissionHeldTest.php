<?php
/**
 * Commission: nothing in question is paid by itself (ZCC_Held).
 *
 *   - what holds a sale, and what does not;
 *   - a held sale is in no figure, in no tier, in no row of the ledger, and in no locked month;
 *   - it is paid once the question is gone, or an administrator said so; a decision belongs to the questions it was made on;
 *   - each reader is told what is theirs to know;
 *   - pieces in question wait on the paycheck too.
 *
 * Alex earns 10 percent of what is left after costs. Jordan earns 5 percent up to 2,000 a month and 7 percent above it. A
 * Widget A costs 100. Every amount was worked out by hand. Made-up people, items, and amounts.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-rest.php';

/**
 * In processes of their own: they need the permission service, and other tests check what Commission does without it.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CommissionHeldTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, JORDAN = ZCC_Test_World::JORDAN, SAM = ZCC_Test_World::SAM, ADMIN = ZCC_Test_World::ADMIN;

	/** @var ZCC_Test_Billing */
	private $b;

	protected function setUp(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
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

	/** As the next request would find it. */
	private static function again(): void {
		ZCC_FreshBooks::flush_memo();
		ZCC_Classifier::flush();
		ZCC_Attribution::flush();
		ZCC_Held::flush();
		ZDZ_Compensation::flush_code_cache();
		ZDZ_Capabilities::flush();
	}

	private function plan( int $who, array $meta ): void {
		$GLOBALS['zdz_test_user_meta'][ $who ] = $meta + $GLOBALS['zdz_test_user_meta'][ $who ];
		self::again();
	}

	private static function february( int $who = self::ALEX ): array {
		return ZCC_Statement::work_out( $who, '2026-02-01', '2026-02-28' );
	}

	/** [ the month's commission, how many invoices, what holds the others: number => words ] */
	private static function short( int $who = self::ALEX ): array {
		$c = self::february( $who );
		return array( $c['summary']['total_commission'], $c['summary']['invoice_count'], array_map( array( 'ZCC_Held', 'kinds' ), array_column( $c['held'], 'questions', 'invoice_number' ) ) );
	}

	private static function decide( int $who, int $invoice, string $say ): void {
		$asked = '';
		foreach ( self::february( $who )['held'] as $h ) {
			$asked = $h['invoice_id'] === $invoice ? $h['asked'] : $asked;
		}
		self::assertNotSame( '', $asked, 'it is in question' );
		self::assertTrue( ZCC_Held::decide( ZCC_Held::key( $who, $invoice ), $say, $asked, self::ADMIN, (string) ( 1000 + $invoice ) ) );
	}

	private static function decide_not( int $who, int $invoice ): void {
		ZCC_Held::decide( ZCC_Held::key( $who, $invoice ), 'not', str_repeat( 'a', 32 ), self::ADMIN );
	}

	private function ask( int $uid, array $payload ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		ZDZ_Capabilities::flush();
		return ZCC_ZANA_Bridge::commission_calc_for_zana( $payload + array( 'period' => '2026-02', 'statement' => true ) );
	}

	/* ── what holds a sale ────────────────────────────────────────────────── */

	/** @return array[] lines beside a plain sale of 500, the word of the question, and what the sale would earn */
	public function doubts(): array {
		return array(
			'a line nobody knows'                => array( array( array( 'Mystery part', '', 1, 300 ) ), 'no_match', 70.0 ),
			'a place with a price'               => array( array( array( 'Location', '12 Example Lane', 1, 300 ) ), 'priced_place', 70.0 ),
			'a piece at no price that costs'     => array( array( array( 'Widget A', '(1) replaced', 1, 0 ) ), 'free_item', 40.0 ),
			'money taken off for an item'        => array( array( array( 'Widget A', 'returned', 1, -100 ) ), 'taken_back', 30.0 ),
			'an item that costs more than it was sold for' => array( array( array( 'Widget A', '', 1, 40 ) ), 'cost_above_price', 40.0 ),
			'an item read as a tip'              => array( array( array( 'Tip', 'for Widget B', 1, 300 ) ), 'read_as_money', 40.0 ),
		);
	}

	/** @dataProvider doubts */
	public function test_a_sale_in_question_waits( array $lines, string $ask, float $earns ): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );                          // 400 left, 40
		$this->sale( 2, array_merge( array( array( 'Widget A (AL)', '', 1, 500 ) ), $lines ) );
		$this->assertSame( array( 40.0, 1, array( '1002' => array( $ask ) ) ), self::short() );
		$c = self::february();
		$this->assertSame( array( $earns, 'Example Customer', '2026-02-10' ), array( $c['held'][0]['commission'], $c['held'][0]['customer_name'], $c['held'][0]['date'] ), 'what it earns if it is paid as it was worked out' );
		$this->assertSame( array( 1 ), array_column( ZCC_Ledger::get_period( self::ALEX, '2026-02' ), 'invoice_id' ), 'not in the ledger' );

		ZCC_Test_World::pay_as_worked_out();   // the other choice: as it was before
		$this->assertSame( array( 40.0 + $earns, 2, array() ), self::short() );
	}

	public function test_what_is_only_worth_knowing_holds_nothing(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Widget B', '', 1, 100 ), array( 'Discount', '', 1, -50 ), array( 'Please call first', '', 1, 0 ), array( 'Goodwill', '', 1, -20 ) ) );
		$this->assertSame( array( 43.0, 1, array() ), self::short(), 'a line at no price that nobody knows costs nobody anything, and money off is taken off' );
	}

	public function test_a_question_about_a_cost_is_none_where_costs_do_not_count(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[2] );
		$this->plan( self::ALEX, array( 'zdz_comp_base' => 'billed' ) );
		$this->assertSame( array( 80.0, 1, array() ), self::short(), 'they earn on what was billed' );
		$this->plan( self::ALEX, array( 'zdz_comp_base' => 'net' ) );
		$GLOBALS['zdz_test_options']['zcc_cost_book'] = array();
		$this->assertSame( array( 80.0, 1, array() ), self::short(), 'a site that keeps no costs' );
		$GLOBALS['zcc_test_catalog']['widget-a']['attributes'] = array( 'cost_type' => 'per_unit', 'cost' => 100 );
		$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[2], 'a cost that the catalog itself carries' );
	}

	public function test_what_pays_nothing_or_takes_money_off_has_nothing_to_wait_for(): void {
		$this->sale( 1, array( array( 'Mystery part (AL)', '', 1, -300 ), array( 'Widget A', '', -1, -100 ) ) );
		$c = self::february();
		$this->assertSame( array( array(), 1 ), array( $c['held'], $c['summary']['invoice_count'] ) );
		$this->assertLessThan( 0, $c['summary']['total_commission'], 'it comes off, as it always did' );
	}

	/* ── whose sale it is ─────────────────────────────────────────────────── */

	public function test_a_sale_locked_for_somebody_else_waits_whatever_the_setting(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-01-10' );
		$this->assertTrue( ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-01' )['ok'] );
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-01-10' );
		foreach ( array( 'wait', 'pay' ) as $choice ) {
			$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['in_question'] = $choice;
			$c = ZCC_Statement::work_out( self::JORDAN, '2026-01-01', '2026-01-31' );
			$this->assertSame( array( 0.0, array( 'locked_for_other' ) ), array( $c['summary']['total_commission'], ZCC_Held::kinds( $c['held'][0]['questions'] ) ), $choice );
		}
		$this->assertSame( 40.0, ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-01-31' )['summary']['total_commission'], 'what was locked stands' );
	}

	public function test_a_sale_given_on_by_somebody_who_read_that_it_is_locked_does_not_ask_again(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ) );
		$this->assertSame( array( '1001' => array( 'locked_for_other' ) ), self::short( self::JORDAN )[2] );
		require_once __DIR__ . '/support/commission-gifts-db.php';
		defined( 'ARRAY_A' ) || define( 'ARRAY_A', 'ARRAY_A' );
		$GLOBALS['wpdb']                  = new ZCC_Test_Gifts();
		ZCC_Attribution::$override_lookup = null;
		$row                              = array( 'invoice_id' => 1, 'invoice_number' => '1001', 'codes' => array( 'JO' ) );
		$this->assertTrue( ZCC_Held::give( $row, 'JO', self::ADMIN )['ok'] );
		$this->assertSame( array( '1001' => array( 'locked_for_other' ) ), self::short( self::JORDAN )[2], 'given by somebody who was not told that it is locked' );
		ZCC_Held::give( $row + array( 'asks' => array( 'locked_for_other' ) ), 'JO', self::ADMIN );
		$this->assertSame( array( 20.0, 1, array() ), self::short( self::JORDAN ) );
		ZCC_Held::give( array( 'invoice_id' => 2, 'asks' => array( 'locked_for_other' ) ) + $row, 'JO', self::ADMIN );
		$this->assertCount( 1, ZCC_Held::all(), 'nothing is locked: nothing is decided' );
		self::decide_not( self::JORDAN, 1 );
		ZCC_Held::give( $row + array( 'asks' => array( 'locked_for_other' ) ), 'JO', self::ADMIN );
		$this->assertSame( 20.0, self::short( self::JORDAN )[0], 'given to somebody who was to have nothing of it before' );
	}

	public function test_a_code_that_two_people_have_waits(): void {
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL' ) );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$this->assertSame( array( 0.0, 0, array( '1001' => array( 'code_of_two' ) ) ), self::short() );
		ZCC_Shared_Code::$today = '2026-02-10';
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JO' ) );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short()[2], 'a code of their own does not say whose this one was' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-11' );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short()[2], 'an invoice can be dated for tomorrow' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-12' );
		$this->assertSame( array( 40.0, 1, array() ), self::short(), 'one that was invoiced later is paid' );
	}

	/** Jordan leaves, the last job is invoiced ten days later, and somebody new gets the letters after that. */
	public function test_the_sale_of_somebody_who_left_is_not_the_sale_of_who_gets_the_code_next(): void {
		foreach ( array( '2026-02-02' => 'JO', '2026-02-03' => 'JX' ) as $day => $code ) {
			ZCC_Shared_Code::$today = $day;
			$this->plan( self::JORDAN, array( 'zdz_party_code' => $code ) );
			self::short();
		}
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-02-13' );
		self::short();
		ZCC_Shared_Code::$today = '2026-02-20';
		ZCC_Shared_Code::before_meta( null, self::SAM, 'zdz_party_code' );
		$this->plan( self::SAM, array( 'zdz_party_code' => 'JO', 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 10 ) );
		$this->assertSame( array( 0.0, 0, array( '1001' => array( 'code_of_two' ) ) ), self::short( self::SAM ) );
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ), '2026-02-21' );
		$this->assertSame( array( 40.0, 1, array() ), self::short( self::SAM ), 'what was invoiced since is theirs' );
	}

	public function test_a_code_typed_on_two_profiles_is_shared_also_when_it_counts_for_nobody(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-salesperson-code.php';
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['attribution']['codes'] = 'any';
		$GLOBALS['zdz_test_users'] = array_map( static function ( $id ) { return (object) array( 'ID' => $id ); }, array( self::ALEX, self::JORDAN ) );
		foreach ( array( self::ALEX, self::JORDAN ) as $who ) {
			$this->plan( $who, array( ZDZ_Salesperson_Code::PROFILE_KEY => 'XQ' ) );
		}
		$this->assertSame( array( self::ALEX, self::JORDAN ), ZDZ_Compensation::code_people()['XQ'] ?? array() );
		$this->assertStringContainsString( 'XQ', implode( ' ', ZDZ_Compensation::shared_code_notices() ) );
		ZCC_Shared_Code::$today = '2026-02-10';
		self::short();
		$this->plan( self::JORDAN, array( ZDZ_Salesperson_Code::PROFILE_KEY => 'XR' ) );
		$this->sale( 1, array( array( 'Widget A (XQ)', '', 1, 500 ) ), '2026-02-05' );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short()[2] );
	}

	public function test_a_code_shared_for_a_day_is_not_shared_until_somebody_looks_again(): void {
		ZCC_Shared_Code::$today = '2026-02-03';
		ZCC_Shared_Code::note();
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'AL' ) );
		ZCC_Shared_Code::after_meta( 1, self::JORDAN, 'zdz_party_code' );
		ZCC_Shared_Code::before_meta( null, self::JORDAN, 'zdz_party_code' );
		$this->plan( self::JORDAN, array( 'zdz_party_code' => 'JO' ) );
		ZCC_Shared_Code::after_meta( 1, self::JORDAN, 'zdz_party_code' );
		ZCC_Shared_Code::after_meta( 1, self::JORDAN, 'some_other_field' );
		ZCC_Shared_Code::$today = '2026-03-02';
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-14' );
		$this->assertSame( array( 40.0, 1, array() ), self::short(), 'nobody opened Commission in between' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ), '2026-02-03' );
		$this->assertSame( array( '1001' => array( 'code_of_two' ) ), self::short()[2] );
	}

	public function test_a_damaged_record_of_the_codes_stops_nothing(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		foreach ( array( 'broken', array( 'codes' => 7 ), array( 'day' => array(), 'codes' => array( 'AL' => 5 ) ), array( 'day' => '2026-02-01', 'codes' => array( 'AL' => array( 'x', array( 'people' => array( self::JORDAN ) ), array( 'people' => 7, 'since' => '', 'until' => '' ) ) ) ) ) as $kept ) {
			$GLOBALS['zdz_test_options']['zcc_shared_codes'] = $kept;
			$this->assertSame( array( 40.0, 1, array() ), self::short(), json_encode( $kept ) );
			ZCC_Shared_Code::before_meta( null, self::ALEX, 'zdz_party_code' );
		}
	}

	/** Paid in full on the 26th, dated for the day of the work in the next month: it is of the month it was paid in. */
	public function test_an_invoice_paid_before_its_day_is_in_the_month_it_was_paid(): void {
		$this->b->put( ZCC_Test_Billing::invoice( 1, '2026-03-03', array( 'date_paid' => '2026-02-26', 'lines' => array( array( 'Widget A (AL)', '', 1, 500 ) ) ) ) );
		$this->assertSame( array( 40.0, 1, array() ), self::short() );
		$c = ZCC_Statement::work_out( self::ALEX, '2026-03-01', '2026-03-31' );
		$this->assertSame( array( 0.0, array() ), array( $c['summary']['total_commission'], $c['invoices'] ), 'and in no other' );
	}

	public function test_a_code_nobody_has_beside_theirs_waits(): void {
		$this->sale( 1, array( array( 'Widget A (AL/ZZ)', '', 1, 500 ) ) );
		$this->assertSame( array( '1001' => array( 'unknown_beside' ) ), self::short()[2], 'who has which share?' );
		$this->sale( 1, array( array( 'Widget A (AL)', 'in (PVC)', 1, 500 ) ) );
		$this->assertSame( array( 40.0, 1, array() ), self::short(), 'a word in brackets of its own is no second salesperson' );
		$this->sale( 1, array( array( 'Widget A (AL/ZZ)', '', 1, 500 ) ) );
		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['attribution']['reserved_tokens'] = array( 'ZZ' );
		$this->assertSame( array( 40.0, 1, array() ), self::short(), 'the business says that it is nobody\'s code' );
	}

	public function test_a_sale_given_to_somebody_else_by_hand_waits(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		ZCC_Attribution::$override_lookup = static function ( $id ) { return 1 === $id ? 'JO' : ''; };
		$this->assertSame( array( '1001' => array( 'given_to_other' ) ), self::short()[2] );
		ZCC_Attribution::$override_lookup = static function ( $id ) { return 1 === $id ? 'AL' : ''; };
		$this->assertSame( array( 40.0, 1, array() ), self::short() );
	}

	/* ── tiers, drafts, and the lock ──────────────────────────────────────── */

	public function test_a_held_sale_is_in_no_tier_and_the_sum_is_the_same_once_it_is_released(): void {
		$this->sale( 1, array( array( 'Widget B (JO)', '', 1, 1500 ) ), '2026-02-03' );
		$this->sale( 2, array( array( 'Mystery part (JO)', '', 1, 1000 ) ), '2026-02-05' );
		$this->sale( 3, array( array( 'Widget B (JO)', '', 1, 400 ) ), '2026-02-20' );
		$this->assertSame( array( 95.0, 2 ), array_slice( self::short( self::JORDAN ), 0, 2 ), '1,900 at 5 percent' );
		$this->assertSame( 68.0, self::february( self::JORDAN )['held'][0]['commission'], 'what the figure grows by: 100 more at 5 percent and 900 at 7' );
		self::decide( self::JORDAN, 2, 'pay' );
		$this->assertSame( array( 163.0, 3, array() ), self::short( self::JORDAN ), '2,000 at 5 percent and 900 at 7' );
	}

	public function test_a_sale_in_a_first_step_that_pays_nothing_waits_too(): void {
		$this->plan( self::JORDAN, array( 'zdz_comp_tiers' => array( array( 'ceiling' => 2000, 'rate' => 0 ), array( 'ceiling' => null, 'rate' => 10 ) ) ) );
		$this->sale( 1, array( array( 'Mystery part (JO)', '', 1, 2000 ) ), '2026-02-03' );
		$this->sale( 2, array( array( 'Widget B (JO)', '', 1, 1000 ) ), '2026-02-05' );
		$this->assertSame( array( 0.0, 1, array( '1001' => array( 'no_match' ) ) ), self::short( self::JORDAN ), 'it would lift the other one into the next step' );
	}

	public function test_a_draft_from_before_it_was_in_question_goes_and_a_locked_row_stays(): void {
		ZCC_Test_World::pay_as_worked_out();
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ), '2026-01-10' );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-02-28' );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-01' );
		$this->assertSame( array( 70.0, 1, array() ), self::short() );

		$GLOBALS['zdz_test_options']['zdz_compensation_settings']['payability']['in_question'] = 'wait';
		$c = ZCC_Statement::work_out( self::ALEX, '2026-01-01', '2026-02-28' );
		$this->assertSame( array( 70.0, array( '1002' ) ), array( $c['summary']['total_commission'], array_column( $c['held'], 'invoice_number' ) ), 'January was paid, and stands' );
		$this->assertSame( array(), ZCC_Ledger::get_period( self::ALEX, '2026-02' ) );
		$this->assertNull( ZCC_Statement::strip( self::ALEX, '1002', array( 'costs' => true ) ), 'and nothing of it stands under the invoice' );
	}

	public function test_a_month_is_locked_without_it_and_locked_again_once_it_is_settled(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		$this->sale( 2, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		$lock = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['lock'];
		$this->assertStringContainsString( '1 sale is in question and not in it: settle it, then lock again.', $lock['ask'] );
		$l = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->assertSame( array( true, 40.0, 1 ), array( $l['ok'], $l['commission'], $l['invoices'] ) );
		$this->assertStringContainsString( '1 sale is in question', $l['message'] );
		$this->assertSame( array( 1 ), ZCC_Ledger::get_finalized_invoice_ids( self::ALEX, '2026-02' ), 'the clear one alone' );

		self::decide( self::ALEX, 2, 'pay' );
		$b = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertSame( array( 110.0, true, 1 ), array( $b['amount'], $b['lock']['can_lock'], $b['lock']['open'] ) );
		$l = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->assertSame( array( 110.0, 1 ), array( $l['commission'], $l['locked_now'] ) );
		$this->assertStringNotContainsString( 'in question', $l['message'] );
	}

	public function test_a_month_with_nothing_but_questions_says_so(): void {
		$this->sale( 1, array( array( 'Mystery part (AL)', '', 1, 300 ) ) );
		$l = ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->assertSame( array( false, 'There’s no commission in February 2026 to lock. 1 sale is in question and not in it: settle it, then lock again.' ), array( $l['ok'], $l['message'] ) );
		$this->assertArrayNotHasKey( 'empty', $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement'], 'not "no paid invoices"' );
	}

	public function test_a_what_if_run_holds_nothing(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		ZCC_Calc_Engine::$no_ledger = true;
		$this->assertSame( array( 70.0, 1, array() ), self::short() );
	}

	/* ── a decision ───────────────────────────────────────────────────────── */

	public function test_an_administrator_decides_and_can_take_it_back(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		$GLOBALS['zdz_test_users'][ self::ADMIN ] = (object) array( 'ID' => self::ADMIN, 'display_name' => 'Robin Example' );
		self::decide( self::ALEX, 1, 'pay' );
		$this->assertSame( array( 70.0, 1, array() ), self::short() );
		$f = self::february()['flags'];
		$this->assertSame( array( 1, 'info' ), array( count( $f ), $f[0]['severity'] ), 'it stays on the statement as a remark' );
		$this->assertStringContainsString( 'Looked at, and paid as it was worked out:', $f[0]['reason'] );

		$this->assertTrue( ZCC_Held::decide( ZCC_Held::key( self::ALEX, 1 ), 'back', '', self::ADMIN ) );
		$this->assertSame( 0.0, self::short()[0] );
		self::decide( self::ALEX, 1, 'not' );
		$c = self::february();
		$this->assertSame( array( 0.0, 0, 0 ), array( $c['summary']['total_commission'], $c['summary']['invoice_count'], count( $c['held'] ) ) );
		$this->assertStringContainsString( 'this person is paid nothing on it', $c['flags'][0]['reason'] );
	}

	public function test_a_decision_belongs_to_the_questions_it_was_made_on(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		self::decide( self::ALEX, 1, 'pay' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 700 ), array( 'Mystery part', '', 1, 300 ) ) );
		$this->assertSame( array( 90.0, 1, array() ), self::short(), 'another line has changed: nothing new is in question' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 700 ), array( 'Mystery part', '', 1, 900 ) ) );
		$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[2], 'the line in question has another price' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 700 ), array( 'Mystery part', '', 1, 300 ), array( 'Another riddle', '', 1, 50 ) ) );
		$this->assertSame( array( '1001' => array( 'no_match' ) ), self::short()[2], 'one more question' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 700 ), array( 'Widget B', '', 1, 300 ) ) );
		$this->assertSame( array( 90.0, 1, array() ), self::short(), 'put right on the invoice' );
	}

	public function test_what_is_no_decision_is_refused(): void {
		$ok = str_repeat( 'a', 32 );
		foreach ( array( array( 'sale:0:1', 'pay', $ok, 1 ), array( 'sale:101:1', 'pay', '', 1 ), array( 'sale:101:1', 'pay', 'x', 1 ), array( 'sale:101:1', 'maybe', $ok, 1 ), array( 'sale:101:1', 'pay', $ok, 0 ), array( "sale:101:1\n", 'pay', $ok, 1 ), array( 'sale:101:9', 'back', '', 1 ) ) as $d ) {
			$this->assertFalse( ZCC_Held::decide( ...$d ), json_encode( $d ) );
		}
		$this->assertSame( array(), ZCC_Held::all() );
	}

	public function test_only_an_administrator_settles_it_on_the_page(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part', '', 1, 300 ) ) );
		$s = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) )['statement'];
		$this->assertSame( array( 'held:1:101' ), array_keys( ZCC_Review::open() ), 'it is on the Review tab as well' );
		$req = new WP_REST_Request( array( 'user_id' => self::ALEX, 'invoice_id' => 1, 'say' => 'pay', 'asked' => $s['held'][0]['settle']['asked'], 'number' => '1001' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ZDZ_Capabilities::flush();
		$this->assertTrue( is_wp_error( ZCC_REST::can_admin( $req ) ), 'nobody decides on their own sale' );
		$GLOBALS['zdz_test_current_user'] = self::ADMIN;
		ZDZ_Capabilities::flush();
		$this->assertTrue( ZCC_REST::can_admin( $req ) );
		$this->assertTrue( ZCC_REST::settle( $req )->get_data()['ok'] );
		$this->assertSame( array( array(), 70.0 ), array( ZCC_Review::open(), self::short()[0] ) );
		$this->assertTrue( is_wp_error( ZCC_REST::settle( new WP_REST_Request( array( 'user_id' => self::ALEX, 'invoice_id' => 1, 'say' => 'pay', 'asked' => 'no' ) ) ) ) );
	}

	/* ── who reads what ───────────────────────────────────────────────────── */

	public function test_an_administrator_reads_everything_and_a_salesperson_what_is_theirs(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 40 ), array( 'Widget B', '', 1, 960 ) ) );   // 40 of cost at most, 960 left: 96
		$a = $this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$h = $a['statement']['held'][0];
		$this->assertSame( array( '1001', 'Example Customer', '2026-02-10', 1000.0, 96.0 ), array( $h['number'], $h['customer'], $h['date'], $h['billed'], $h['commission'] ) );
		$this->assertSame( array( 'Widget A (AL)', 40.0 ), array( $h['asks'][0]['line'], $h['asks'][0]['amount'] ) );
		$this->assertStringContainsString( 'exceeded the line price', $h['asks'][0]['text'] );
		$this->assertSame( 1, $h['settle']['invoice_id'] );
		$this->assertSame( array( 0.0, '1 sale is in question and not in this figure. It waits until an administrator has looked at it.' ), array( $a['amount'], $a['held_note'] ) );

		$own = $this->ask( self::ALEX, array() );
		$this->assertSame( array( array( 'number' => '1001', 'customer' => 'Example Customer', 'date' => '2026-02-10', 'billed' => 1000.0, 'why' => 'An administrator looks at how its commission was worked out before it is paid.' ) ), $own['statement']['held'] );
		$this->assertSame( $own['statement']['held'], $own['held'] );
		$json = (string) json_encode( $own );
		foreach ( array( 'exceeded', 'COGS', '96', 'asked', 'settle', 'cost_above_price' ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $json, $secret );
		}
		$this->assertStringEndsWith( $own['held_note'], $own['message'], 'the chat says it beside the figure' );
	}

	public function test_a_payer_who_sees_no_costs_reads_the_kind_of_question(): void {
		$held = array( array( 'invoice_id' => 1, 'invoice_number' => '1001', 'customer_name' => 'Example Customer', 'date' => '2026-02-10', 'billed' => 40, 'commission' => 4, 'asked' => 'x', 'questions' => array(
			array( 'ask' => 'cost_above_price', 'description' => 'Widget A', 'amount' => 40, 'reason' => 'COGS ($100.00) exceeded' ),
			array( 'ask' => 'cost_above_price', 'description' => 'Widget B', 'amount' => 40, 'reason' => 'COGS ($90.00) exceeded' ),
		) ) );
		$r = ZCC_Held::rows( $held, array( 'costs' => false, 'pay_admin' => true ) )[0];
		$this->assertSame( array( array( 'line' => '', 'amount' => null, 'text' => 'A line costs more than it was billed for.' ) ), $r['asks'] );
		$this->assertArrayNotHasKey( 'settle', $r );
	}

	public function test_nobody_reads_whose_month_it_is_locked_in_but_the_payer(): void {
		$GLOBALS['zdz_test_users'][ self::ALEX ] = (object) array( 'ID' => self::ALEX, 'display_name' => 'Alex Example' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ) ) );
		ZCC_Month_Lock::answer( self::ADMIN, self::ALEX, '2026-02' );
		$this->sale( 1, array( array( 'Widget A (JO)', '', 1, 500 ) ) );
		$this->assertStringContainsString( 'locked', $this->ask( self::ADMIN, array( 'subject' => 'JO' ) )['statement']['held'][0]['asks'][0]['text'] );
		$own = $this->ask( self::JORDAN, array() );
		$this->assertSame( 'An administrator looks at whose sale this is before it is paid.', $own['statement']['held'][0]['why'] );
		$this->assertStringNotContainsString( 'Alex', (string) json_encode( $own ) );
	}

	public function test_only_the_days_asked_for(): void {
		$this->sale( 1, array( array( 'Mystery part (AL)', '', 1, 300 ) ), '2026-02-03' );
		$this->sale( 2, array( array( 'Mystery part (AL)', '', 1, 300 ) ), '2026-02-20' );
		$this->assertSame( array( '1002' ), array_column( ZCC_Statement::work_out( self::ALEX, '2026-02-15', '2026-02-28' )['held'], 'invoice_number' ) );
	}

	public function test_the_review_list_keeps_kinds_only_and_lets_go_of_what_is_clear(): void {
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Mystery part for Casey', '', 1, 300 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$row = ZCC_Review::open()['held:1:101'];
		$this->assertSame( array( 'in_question', array( 'no_match' ), array( self::ALEX ), '2026-02' ), array( $row['reason'], $row['asks'], $row['people'], $row['month'] ) );
		$this->assertSame( 'A line matches nothing in the catalog, so it has no cost.', ZCC_Review::why( $row ) );
		$this->assertStringNotContainsString( 'Casey', (string) json_encode( $row ), 'no line of an invoice is kept' );
		$this->sale( 1, array( array( 'Widget A (AL)', '', 1, 500 ), array( 'Widget B', '', 1, 300 ) ) );
		$this->ask( self::ADMIN, array( 'subject' => 'AL' ) );
		$this->assertSame( array(), ZCC_Review::open() );
	}

	/* ── pay by the piece ─────────────────────────────────────────────────── */

	/** The pieces of the days, the pay, what waits, and its reasons. */
	private static function paid(): array {
		$p = ZCC_Installer_Pay::run_paycheck_for_party( self::SAM, '2026-02-01', '2026-02-28' );
		return array( $p['counts'], $p['paycheck']['total_pay'], $p['withheld'], array_column( $p['review'], 'reason' ) );
	}

	public function test_pieces_that_are_in_question_wait_on_the_paycheck_too(): void {
		$GLOBALS['zdz_test_options'][ ZCC_Goods::OPTION ] = array( 'pieces_from' => '2026-01' );
		ZCC_Goods::flush();
		$this->sale( 1, array( array( 'Widget A', '', 2, 600 ) ) );                                 // 2 at 15
		$this->sale( 2, array( array( '3 x Widget A', '', 12, 3600 ) ) );                           // 3, or 12?
		$this->assertSame( array( array( 'widget-a' => 2 ), 30.0, array( 'widget-a' => 12 ), array( 'check_count' ) ), self::paid() );

		$row = ZCC_Review::open()['install:2:widget-a'];
		$this->assertTrue( ZCC_Held::decide( ZCC_Held::key( self::SAM, 2, 'widget-a' ), 'pay', $row['asked'], self::ADMIN ) );
		$this->assertSame( array( array( 'widget-a' => 14 ), 210.0, array(), array() ), self::paid() );
		ZCC_Held::decide( ZCC_Held::key( self::SAM, 2, 'widget-a' ), 'not', $row['asked'], self::ADMIN );
		$this->assertSame( array( array( 'widget-a' => 2 ), 30.0, array(), array() ), self::paid() );
		$this->assertStringContainsString( 'and not counted: 12.', implode( ' ', ZCC_Installer_Pay::run_paycheck_for_party( self::SAM, '2026-02-01', '2026-02-28' )['count_notes'] ) );

		ZCC_Held::decide( ZCC_Held::key( self::SAM, 2, 'widget-a' ), 'back', '', self::ADMIN );
		ZCC_Test_World::pay_as_worked_out();
		$this->assertSame( array( array( 'widget-a' => 14 ), 210.0, array(), array() ), self::paid(), 'the other choice: as it was before' );
	}
}
