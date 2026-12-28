<?php
/**
 * Commission's figures, and the count verb `commission.units`.
 *
 *   - With nothing switched on, a month's commission, piece-rate pay, tally, coverage and lock are exactly the figures the
 *     app has always given for it (a month with every kind of invoice but an automatically paid one, which has a test of
 *     its own: CommissionAutopaidTest).
 *   - A read of the billing system that failed is an error, never a zero that looks like a count, a paycheck or a clean
 *     coverage report.
 *   - "Sold" counts what was invoiced in a period, whatever was paid on it, without drafts; the answer says which basis it
 *     really used, and can carry the paid count beside it.
 *   - A question can name items or subtypes of the catalog; a name the catalog does not have is an error, not 0.
 *   - Dates that are not dates are refused, never quietly answered for another period; the shared device gets no figure.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
foreach ( array( 'coverage', 'rest' ) as $zcc_part ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-' . $zcc_part . '.php';
}

final class CommissionCountsTest extends TestCase {

	const FROM = '2026-01-01', TO = '2026-01-31';

	/** @var ZCC_Test_Billing */
	private $billing;

	protected function setUp(): void {
		$this->billing = ZCC_Test_World::set_up();
		ZCC_Test_World::january( $this->billing );
	}

	protected function tearDown(): void {
		ZCC_Test_World::tear_down();
	}

	private static function tally( array $payload = array() ): array {
		return ZCC_ZANA_Bridge::unit_counts_for_zana( $payload + array( 'date_start' => self::FROM, 'date_end' => self::TO ) );
	}

	/** The catalog the counters match lines to, in the Item Engine too, so a question can name an item or a subtype. */
	private static function catalog( ?array $not_countable = array() ): void {
		$items = null;
		if ( null !== $not_countable ) {
			foreach ( $GLOBALS['zcc_test_catalog'] as $id => $it ) {
				$items[ $id ] = $it + array( 'type' => 'product', 'active' => true, 'countable' => ! in_array( $id, $not_countable, true ), 'sellable' => 'standalone', 'parent_item_id' => '', 'unit_noun_singular' => 'piece', 'unit_noun_plural' => 'pieces' );
			}
		}
		$p = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$p->setAccessible( true );
		$p->setValue( null, $items );
	}

	/* ── today's figures ─────────────────────────────────────────────────── */

	public function test_with_nothing_switched_on_every_figure_is_todays(): void {
		foreach ( array( 'never set', 'off' ) as $switch ) {
			if ( 'off' === $switch ) {
				$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
				ZCC_FreshBooks::flush_memo();
				ZCC_Ledger::memory( true );
			}
			$this->assertSame( array( 13, 10, 9, 8, 2, 1, 3 ), array_column( ZCC_FreshBooks::get_invoices( self::FROM, self::TO ), 'invoice_id' ) );
			$this->assertSame( array( 13, 10, 9, 8, 7, 2, 1 ), array_column( ZCC_FreshBooks::get_invoices( self::FROM, self::TO, null, 'issued' ), 'invoice_id' ) );

			$al = ZCC_Test_World::commission( ZCC_Test_World::ALEX, self::FROM, self::TO )['summary'];
			$jo = ZCC_Test_World::commission( ZCC_Test_World::JORDAN, self::FROM, self::TO )['summary'];
			$this->assertSame( array( 3, 1750.0, 200.0, 107.5 ), array( $al['invoice_count'], $al['gross_billed'], $al['total_cogs'], $al['total_commission'] ) );
			$this->assertSame( array( array( '1013', 14.0 ) ), array_map( static function ( $h ) { return array( $h['invoice_number'], $h['commission'] ); }, ZCC_Test_World::commission( ZCC_Test_World::ALEX, self::FROM, self::TO )['held'] ), 'a line that nobody knows: it waits' );
			$this->assertSame( array( 3, 4050.0, 300.0, 203.5 ), array( $jo['invoice_count'], $jo['gross_billed'], $jo['total_cogs'], $jo['total_commission'] ) );

			$sam = ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO );
			$this->assertSame( array( array( 'widget-b' => 7, 'widget-a' => 6 ), 6, 125.0, array( '1002' ) ), array( $sam['counts'], $sam['invoice_count'], $sam['paycheck']['total_pay'], array_column( $sam['waiting']['invoices'], 'invoice_number' ) ), 'pay waits for the job that is paid in part' );
			$this->assertSame( 155.0, ZCC_Installer_Pay::compute_pay( ZCC_Installer_Pay::count_units( 'ALL', self::FROM, self::TO )['counts'] )['total_pay'] );
			$this->assertSame( array( 'widget-b' => 3, 'widget-a' => 2 ), ZCC_Installer_Pay::count_units( 'AL', self::FROM, self::TO )['counts'] );

			$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'period' => '2026-01' ) );
			$this->assertSame( array( true, array( 'widget-b' => 7, 'widget-a' => 8 ), 15, 7, 1, 80.0, 'January 2026' ),
				array( $t['success'], $t['counts'], $t['units_total'], $t['job_count'], $t['unclassified_lines'], $t['unclassified_amount'], $t['period'] ) );
			$this->assertSame( '15 units across 7 jobs in January 2026. 1 line needs a look and is not counted.', $t['message'] );
			$this->assertSame( array( 'live', 'off', 'paid' ), array( $t['source'], $t['source_why'], $t['date_basis'] ) );

			$c = ZCC_Coverage::snapshot( ZCC_FreshBooks::get_invoices( self::FROM, self::TO ), '2026-02-01' );
			$this->assertSame( array( 7, 6, 1, 800.0, 15 ), array( $c['fetched'], $c['attributed'], $c['unattributed'], $c['unattributed_rev'], $c['max_gap_days'] ) );

			$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
			$this->assertSame( 107.5, ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'period' => '2026-01' ) )['amount'] );
			$l = ZCC_Month_Lock::answer( ZCC_Test_World::ADMIN, ZCC_Test_World::ALEX, '2026-01' );
			$this->assertSame( array( true, 107.5, 3 ), array( $l['ok'], $l['commission'], $l['invoices'] ) );
		}
	}

	/* ── reads that fail ─────────────────────────────────────────────────── */

	public function failures(): array {
		return array( 'no answer' => array( 'down' ), 'an error answer' => array( 'errors' ), 'an error with no envelope' => array( 'message' ), 'an answer with no list' => array( 'no_list' ) );
	}

	/** @dataProvider failures */
	public function test_a_failed_read_is_never_a_zero( string $fail ): void {
		$this->billing->fail = $fail;
		$this->assertSame( array(), ZCC_FreshBooks::get_invoices( self::FROM, self::TO ) );
		$this->assertSame( 'fetch_failed', ZCC_FreshBooks::last_error() );

		foreach ( array( array(), array( 'date_basis' => 'issued', 'also_paid' => true ) ) as $basis ) {
			$t = self::tally( $basis );
			$this->assertFalse( $t['success'] );
			$this->assertTrue( $t['fetch_failed'] );
			$this->assertStringContainsString( 'could not be', $t['error'] );
			$this->assertSame( '', $t['message'], 'no sentence with a 0 in it' );
			$this->assertArrayNotHasKey( 'paid_basis', $t );
		}
		foreach ( array( ZCC_Installer_Pay::count_units( 'ALL', self::FROM, self::TO ), ZCC_Installer_Pay::run_paycheck_for_party( ZCC_Test_World::SAM, self::FROM, self::TO ) ) as $pay ) {
			$this->assertTrue( $pay['fetch_failed'] );
			$this->assertNotSame( array(), $pay['errors'] );
		}
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::SAM;
		$card = ZCC_REST::pay( new WP_REST_Request( array( 'period' => '2026-01' ) ) );
		$card = $card instanceof WP_REST_Response ? $card->get_data() : $card;
		$this->assertArrayNotHasKey( 'paycheck', $card, 'the pay card never shows an empty paycheck' );
		$this->assertStringContainsString( 'could not be loaded', $card['message'] );
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		$this->assertSame( 'zcc_unreadable', ZCC_REST::coverage( new WP_REST_Request( array( 'period' => '2026-01' ) ) )->get_error_code() );
		$this->assertFalse( ZCC_Material_Cost::report_row( ZCC_Test_World::ALEX, '2026-01' )['ok'] );

		$this->billing->fail = '';
		$this->assertSame( 15, self::tally()['units_total'], 'a failure is not remembered' );
	}

	public function test_a_successful_count_never_says_it_failed(): void {
		$this->assertArrayNotHasKey( 'fetch_failed', self::tally() );
		$this->billing->docs = array();
		ZCC_FreshBooks::flush_memo();
		$t = self::tally();
		$this->assertSame( array( true, 0, '' ), array( $t['success'], $t['units_total'], $t['error'] ), 'a real 0 stays a count' );
		$this->assertArrayNotHasKey( 'fetch_failed', $t );
	}

	public function test_an_invoice_that_moves_between_pages_counts_once(): void {
		ZCC_FreshBooks::$client = new class( $this->billing ) {
			private $b;
			public function __construct( $b ) { $this->b = $b; }
			public function get_invoices( array $p ) {
				// a new invoice arrives between the two pages, so the last one of page 1 comes again on page 2
				$page = 1 === (int) $p['page'] ? array( $this->b->docs[2], $this->b->docs[1] ) : array( $this->b->docs[1], $this->b->docs[3] );
				return array( 'response' => array( 'result' => array( 'invoices' => $page, 'pages' => 2 ) ) );
			}
		};
		$this->assertSame( array( 2, 1, 3 ), array_column( ZCC_FreshBooks::get_invoices( self::FROM, self::TO ), 'invoice_id' ) );
	}

	public function test_a_period_is_read_whole_or_not_at_all(): void {
		$many = function ( int $pages ): void {
			ZCC_FreshBooks::flush_memo();
			ZCC_FreshBooks::$client = new class( $pages ) {
				private $pages;
				public function __construct( int $pages ) { $this->pages = $pages; }
				public function get_invoices( array $p ) {
					$one = ZCC_Test_Billing::invoice( (int) $p['page'], '2026-01-05', array( 'date_paid' => '2026-01-05', 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) );
					return array( 'response' => array( 'result' => array( 'invoices' => array( $one ), 'pages' => $this->pages ) ) );
				}
			};
		};
		$many( 60 );
		$this->assertSame( 60, self::tally()['units_total'] );
		$many( ZCC_FreshBooks::MAX_PAGES + 1 );
		$t = self::tally();
		$this->assertSame( array( false, true ), array( $t['success'], $t['fetch_failed'] ) );
	}

	/* ── sold, and paid ──────────────────────────────────────────────────── */

	public function test_what_was_sold_is_what_was_invoiced(): void {
		$this->assertSame( array( 13, 11, 10, 9, 8, 7, 4, 2, 1 ), array_column( ZCC_FreshBooks::get_sold_invoices( self::FROM, self::TO ), 'invoice_id' ), 'dated in January, paid or not; no draft, nothing deleted, nothing from December' );
		$t = self::tally( array( 'date_basis' => 'issued' ) );
		$this->assertSame( array( 'widget-b' => 4, 'widget-a' => 11 ), $t['counts'] );
		$this->assertSame( array( 'issued', 8, 15 ), array( $t['date_basis'], $t['job_count'], $t['units_total'] ) );
		$this->assertStringContainsString( 'invoiced in', $t['message'] );
		$this->assertArrayNotHasKey( 'paid_basis', $t, 'only when asked' );
	}

	public function test_the_paid_count_beside_it(): void {
		$t = self::tally( array( 'date_basis' => 'issued', 'also_paid' => 'true' ) );
		$p = $t['paid_basis'];
		$this->assertSame( array( true, 'paid', array( 'widget-b' => 7, 'widget-a' => 8 ), 15, 7, 1, true ), array( $p['success'], $p['date_basis'], $p['counts'], $p['units_total'], $p['job_count'], $p['unclassified_lines'], $p['differs'] ) );
		$this->assertArrayNotHasKey( 'paid_basis', self::tally( array( 'also_paid' => true ) ), 'the paid count has nothing beside it' );

		$feb = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'period' => '2026-03', 'date_basis' => 'issued', 'also_paid' => 1 ) );
		$this->assertFalse( $feb['paid_basis']['differs'], 'nothing sold and nothing paid' );
	}

	public function test_a_draft_however_it_is_written(): void {
		foreach ( array( array( 'v3_status' => 'draft' ), array( 'v3_status' => 'Draft', 'status' => 2 ), array( 'v3_status' => '', 'status' => 1 ), array( 'v3_status' => 'created', 'status' => '1' ), array( 'v3_status' => '', 'display_status' => 'draft', 'status' => 0 ) ) as $o ) {
			$this->assertTrue( ZCC_FreshBooks::is_draft_invoice( $o ), json_encode( $o ) );
		}
		foreach ( array( array( 'v3_status' => 'sent', 'status' => 2 ), array( 'v3_status' => 'paid', 'status' => 4 ), array( 'v3_status' => 'overdue' ), array() ) as $o ) {
			$this->assertFalse( ZCC_FreshBooks::is_draft_invoice( $o ), json_encode( $o ) );
		}
	}

	/* ── the items a question names ──────────────────────────────────────── */

	public function test_a_question_can_name_items_and_subtypes(): void {
		self::catalog();
		try {
			$sold = static function ( string $kinds ): array { return self::tally( array( 'date_basis' => 'issued', 'kinds' => $kinds ) ); };
			$this->assertSame( array( 'gadget' => 3 ), $sold( 'gadget' )['counts'], 'an item with no piece rate, by its id' );
			$this->assertSame( array( 'widget-b' => 4, 'widget-a' => 11 ), $sold( 'widget' )['counts'], 'every item of a subtype' );
			$this->assertEquals( array( 'widget-a' => 11, 'gadget' => 3 ), $sold( ' Widget-A , gadget, gadget' )['counts'] );
			$this->assertSame( 18, $sold( 'all' )['units_total'] );
			$this->assertSame( array( 'widget-b' => 7, 'widget-a' => 8 ), self::tally()['counts'], 'none named: the items that earn a piece rate, as always' );

			$none = self::tally( array( 'kinds' => 'gadget' ) );
			$this->assertSame( array( true, array(), 0 ), array( $none['success'], $none['counts'], $none['units_total'] ), 'none paid in January' );
			$this->assertSame( array( 'gadget' ), $none['counts_v2']['requested_item_ids'], 'and the answer says what was asked for' );

			$asked = count( $this->billing->asked );
			foreach ( array( 'sprocket', 'widget-a, sprocket' ) as $k ) {
				$t = $sold( $k );
				$this->assertFalse( $t['success'] );
				$this->assertStringContainsString( '"sprocket"', $t['error'] );
				$this->assertArrayNotHasKey( 'fetch_failed', $t );
			}
			$this->assertCount( $asked, $this->billing->asked, 'nothing is read for a question that cannot be counted' );

			self::catalog( array( 'widget-b' ) );
			$this->assertSame( array( 'widget-a' => 11 ), $sold( 'widget' )['counts'], 'a subtype leaves out what the catalog does not count' );
		} finally {
			self::catalog( null );
		}
	}

	/* ── dates, and who may ask ──────────────────────────────────────────── */

	public function test_two_dates_are_said_as_a_period(): void {
		$t = self::tally();
		$this->assertSame( array( '2026-01-01 to 2026-01-31', '15 units across 7 jobs in 2026-01-01 to 2026-01-31. 1 line needs a look and is not counted.' ), array( $t['period'], $t['message'] ) );
	}

	public function test_dates_that_are_not_dates_are_refused(): void {
		foreach ( array( array( '2026-01-31', '2026-01-01' ), array( '2026-02-30', '2026-03-01' ), array( 'yesterday', '2026-01-31' ), array( '2026-01-01', '' ), array( '', '2026-01-31' ), array( array( '2026-01-01' ), '2026-01-31' ) ) as $d ) {
			$t = ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => $d[0], 'date_end' => $d[1] ) );
			$this->assertSame( array( false, 0 ), array( $t['success'], $t['units_total'] ) );
			$this->assertStringContainsString( 'YYYY-MM-DD', $t['error'], json_encode( $d ) );
			$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
			$this->assertStringContainsString( 'YYYY-MM-DD', ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => 'AL', 'date_start' => $d[0], 'date_end' => $d[1] ) )['error'] );
		}
		$this->assertNotSame( '', ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'period' => '2026-13' ) )['error'] );
		$this->assertSame( array(), $this->billing->asked );
		$this->assertTrue( ZCC_ZANA_Bridge::unit_counts_for_zana( array( 'date_start' => ' 2026-01-01', 'date_end' => '2026-01-31 ' ) )['success'], 'a stray space is not a wrong date' );
	}

	public function test_the_rest_route_refuses_them_too(): void {
		$GLOBALS['zdz_test_current_user'] = ZCC_Test_World::ADMIN;
		foreach ( array( array( '2026-02-30', '2026-03-01' ), array( '2026-01-31', '2026-01-01' ), array( '2026-01-01', '' ), array( "2026-01-01\nx", '2026-01-31' ) ) as $d ) {
			$r = ZCC_REST::calculate( new WP_REST_Request( array( 'subject' => 'AL', 'date_start' => $d[0], 'date_end' => $d[1] ) ) );
			$this->assertSame( array( 'zcc_bad_dates', 400 ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		}
		$ok = ZCC_REST::calculate( new WP_REST_Request( array( 'subject' => 'AL', 'date_start' => self::FROM, 'date_end' => self::TO ) ) );
		$ok = $ok instanceof WP_REST_Response ? $ok->get_data() : $ok;
		$this->assertSame( 107.5, $ok['amount'] );
		$this->assertSame( array( '2026-01' ), array_values( array_unique( array_column( ZCC_Ledger::get_period( ZCC_Test_World::ALEX, '2026-01' ), 'period_key' ) ) ), 'filed under the month the window starts in' );
	}

	public function test_the_shared_device_gets_no_figure(): void {
		foreach ( array( array( 'is_kiosk' => true ), array( 'requesting_user_id' => ZCC_Test_World::SHARED ) ) as $who ) {
			$t = self::tally( $who + array( 'date_basis' => 'issued', 'also_paid' => true ) );
			$this->assertSame( array( true, true, 0, array() ), array( $t['success'], $t['denied'], $t['units_total'], $t['counts'] ) );
		}
		$this->assertSame( array(), $this->billing->asked );
	}
}
