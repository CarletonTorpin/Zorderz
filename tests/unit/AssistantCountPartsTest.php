<?php
/**
 * Each month's own count, and counts while the billing system cannot be read (ZANA_Count_Parts, ZANA_Count_Route):
 *
 *   - which parts belong to a period, and to a question ("by month", "which month of 2025", "in November than in October");
 *   - a day, a part of a month or a range is never widened to the month;
 *   - parts are shown only when all of them are there and add up to the total, item by item; otherwise the total alone, and
 *     it is said to be no single month's; an app that knows no parts gives what it always gave;
 *   - two periods side by side are two counts, each in the person's own words;
 *   - an old copy counts only for an asker that shows its age, only what was sold, only a question that asks nothing
 *     narrower, and the count by the date paid waits.
 *
 * A stand-in for the counting verb; invented data only.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/records-chat-env.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-service-breaker.php';
foreach ( array( 'count-words', 'count-route', 'copy-first' ) as $zdz_acp_f ) {
	require_once ZANA_DIR . 'includes/class-zana-' . $zdz_acp_f . '.php';
}

final class AssistantCountPartsTest extends TestCase {

	const ALEX = 71;
	const NOW  = 1797174000; // 2026-12-13 15:00:00 UTC

	const ITEMS = array(
		'oak-table'  => array( 'display_name' => 'Oak table', 'aliases' => array( 'mesa de roble' ), 'unit_noun_singular' => 'table', 'unit_noun_plural' => 'tables', 'subtype' => 'table' ),
		'pine-table' => array( 'display_name' => 'Pine table', 'aliases' => array(), 'unit_noun_singular' => 'table', 'unit_noun_plural' => 'tables', 'subtype' => 'table' ),
		'desk-lamp'  => array( 'display_name' => 'Desk lamp', 'aliases' => array(), 'unit_noun_singular' => 'lamp', 'unit_noun_plural' => 'lamps', 'subtype' => 'lamp' ),
	);

	/** Made-up sales: [ day sold, day paid ('' = no date on file, null = not paid), item, pieces ]. */
	const SOLD = array(
		array( '2026-10-05', '2026-11-02', 'oak-table', 40 ), array( '2026-10-20', '2026-10-25', 'oak-table', 3 ), array( '2026-10-21', '2026-10-30', 'desk-lamp', 5 ),
		array( '2026-11-03', '2026-11-09', 'oak-table', 50 ), array( '2026-11-28', '2026-12-04', 'oak-table', 7 ), array( '2026-11-29', null, 'pine-table', 2 ),
	);

	private $asked  = array();
	private $change = null;   // callable( array $reply, array $payload ): array

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$GLOBALS['wpdb']                  = new ZDZ_Test_Empty_DB();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'administrator' ) );
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ZANA_Ledger_Periods::$now         = self::NOW;
		ZANA_Ledger_Periods::$tz          = new DateTimeZone( 'UTC' );
		ZANA_Ledger_Access::$context      = function ( $uid ) { return array( 'user_id' => $uid, 'tier' => 'admin', 'revenue' => true, 'others' => true ); };
		ZANA_Copy_First::reset();
		ZANA_Copy_Age::end();
		ZANA_Staff_Pay::$people   = array( 'riley' );
		ZANA_Staff_Pay::$town     = function (): bool { return false; };
		ZANA_Staff_Pay::$products = null;   // the catalog's own names
		$this->asked  = array();
		$this->change = null;
		ZANA_Count_Route::reset();
		ZANA_Count_Words::$items  = self::ITEMS;
		ZANA_Count_Route::$invoke = function ( array $p ): array {
			$this->asked[] = $p;
			$r             = self::counted( $p, 'issued' );
			$r['paid_basis'] = self::counted( $p, 'paid' );
			return $this->change ? call_user_func( $this->change, $r, $p ) : $r;
		};
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		unset( $GLOBALS['wpdb'], $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger_Access::flush();
		ZANA_Ledger::$fb          = null;
		ZANA_Ledger::$ns          = null;
		ZANA_Copy_First::reset();
		ZANA_Copy_Age::end();
		ZANA_Staff_Pay::$people   = null;
		ZANA_Staff_Pay::$town     = null;
		ZANA_Staff_Pay::$products = null;
		ZANA_Staff_Pay::forget();
		ZANA_Count_Words::$items  = null;
		ZANA_Count_Route::$invoke = null;
		ZANA_Count_Route::reset();
		ZDZ_Capabilities::flush();
	}

	/** What the counting verb answers for these made-up sales: the total, and each part asked for, by the same rules. */
	private static function counted( array $p, string $basis ): array {
		$ids  = 'all' === $p['kinds'] ? array_keys( self::ITEMS ) : explode( ',', $p['kinds'] );
		$in   = function ( string $from, string $to, bool $undated = false ) use ( $ids, $basis ): array {
			$c = array_fill_keys( $ids, 0 );
			$n = 0;
			foreach ( self::SOLD as $s ) {
				$d = 'issued' === $basis ? $s[0] : $s[1];
				if ( null === $d || ! isset( $c[ $s[2] ] ) || ( '' === $d ? ! $undated : ( $undated || $d < $from || $d > $to ) ) ) {
					continue;
				}
				$c[ $s[2] ] += $s[3];
				$n++;
			}
			return array( 'counts' => $c, 'units_total' => array_sum( $c ), 'job_count' => $n, 'unclassified_lines' => 0 );
		};
		$r = array( 'success' => true, 'error' => '', 'date_basis' => $basis ) + $in( $p['date_start'], $p['date_end'] );
		foreach ( $p['parts'] ?? array() as $x ) {
			$r['parts'][] = $x + $in( $x['from'], $x['to'] );
		}
		return $r;
	}

	private function say( string $q, array $history = array() ): ?string {
		return ZANA_Count_Route::route( self::ALEX, $q, $history );
	}

	private function data( string $q ): string {
		return (string) ( ZANA_Count_Route::data_context( array(), $q, self::ALEX )['text'] ?? '' );
	}

	/* ─────────────────────────── which parts ─────────────────────────── */

	public function test_the_parts_of_a_period(): void {
		$of = function ( string $from, string $to, array $by = array() ): array {
			return array_count_values( array_column( ZANA_Count_Parts::for_period( array( $from, $to, '' ), $by ), 'unit' ) );
		};
		$this->assertSame( array(), $of( '2026-11-01', '2026-11-30' ), 'one month' );
		$this->assertSame( array(), $of( '2026-11-03', '2026-11-09', array( 'month' ) ), 'a part of one' );
		$this->assertSame( array( 'month' => 2 ), $of( '2026-10-01', '2026-11-30' ) );
		$this->assertSame( array( 'month' => 12 ), $of( '2026-01-01', '2026-12-13' ) );
		$this->assertSame( array( 'month' => 24, 'year' => 2 ), $of( '2025-01-01', '2026-12-31' ) );
		$this->assertSame( array( 'year' => 3 ), $of( '2024-12-01', '2026-12-31' ), '25 months' );
		$this->assertSame( array( 'month' => 25, 'year' => 3 ), $of( '2024-12-01', '2026-12-31', array( 'month' ) ), 'months are asked about' );
		$this->assertSame( array( 'month' => 72, 'year' => 6 ), $of( '2021-01-01', '2026-12-31', array( 'month' ) ) );
		$this->assertSame( array( 'year' => 7 ), $of( '2020-12-01', '2026-12-31', array( 'month' ) ), '73' );
		$this->assertSame( array( 'month' => 12, 'quarter' => 4 ), $of( '2025-01-01', '2025-12-31', array( 'quarter' ) ) );
		$this->assertSame( array(), $of( 'soon', '2026-12-31' ) );
	}

	public function test_a_part_that_is_not_whole_says_its_days(): void {
		$this->assertSame( array( 'November 2026 (Nov 14 to Nov 30, 2026)', 'December 2026 so far' ), array_column( ZANA_Count_Parts::for_period( array( '2026-11-14', '2026-12-13', '' ) ), 'label' ) );
		$q = array_values( array_filter( ZANA_Count_Parts::for_period( array( '2026-01-01', '2026-12-13', '' ), array( 'quarter' ) ), function ( $p ) { return 'quarter' === $p['unit']; } ) );
		$this->assertSame( array( 'Q1 2026', '2026-01-01', '2026-03-31' ), array( $q[0]['label'], $q[0]['from'], $q[0]['to'] ) );
		$this->assertSame( array( 'Q4 2026 so far', '2026-10-01', '2026-12-13' ), array( $q[3]['label'], $q[3]['from'], $q[3]['to'] ) );
	}

	public function test_which_questions_ask_for_each_month(): void {
		foreach ( array(
			'How many oak tables did we sell by month this year?'         => array( 'month' ),
			'How many tables did we sell each month in 2025?'             => array( 'month' ),
			'Which month of 2025 did we sell the most oak tables?'        => array( 'month' ),
			'monthly lamp sales in 2025'                                  => array( 'month' ),
			'How many lamps did we sell by quarter in 2025?'              => array( 'quarter' ),
			'Lamps sold per year since 2022'                              => array( 'year' ),
			"\u{00BF}Cu\u{00E1}ntas mesas de roble vendimos por mes este a\u{00F1}o?" => array( 'month' ),
		) as $q => $by ) {
			$r = ZANA_Count_Words::read( $q );
			$this->assertNotNull( $r, $q );
			$this->assertSame( array( $by, true, 1 ), array( $r['by'], $r['parts'], count( $r['periods'] ) ), $q );
		}
		foreach ( array(
			'How many oak tables did we sell in early June by month?', 'How many oak tables did we sell in May each year?', 'How many oak tables did we sell by month?',
			'What was our revenue on oak tables by month this year?', 'Did we sell more oak tables in Northtown in November than in October?', 'Did Casey sell more tables in November than in October?',
		) as $q ) {
			$this->assertNull( ZANA_Count_Words::read( $q ), $q );
		}
		$this->assertFalse( ZANA_Count_Words::read( 'How many tables did we sell this year and what was the revenue?' )['parts'], 'a question about money is not made longer' );
	}

	public function test_a_day_or_a_range_is_never_widened_to_its_month(): void {
		$r = ZANA_Count_Words::read( 'How many oak tables did we sell on November 3, 2026 compared to November 28, 2026?' );
		$this->assertSame( array( array( '2026-11-03', '2026-11-03' ), array( '2026-11-28', '2026-11-28' ) ), array_map( function ( $p ) { return array_slice( $p, 0, 2 ); }, $r['periods'] ) );
		$t = $this->data( 'How many oak tables did we sell from October 10 to November 5, 2026, and is that good?' );
		$this->assertStringContainsString( 'October 2026 (Oct 10 to Oct 31, 2026): sold 3', $t );
		$this->assertStringContainsString( 'November 2026 (Nov 1 to Nov 5, 2026): sold 50', $t );
	}

	/* ─────────────────────────── in the answer ─────────────────────────── */

	public function test_a_question_by_month_is_answered_with_each_months_own_count(): void {
		$a = (string) $this->say( 'How many oak tables did we sell by month in October 2026 to November 2026?' );
		$this->assertSame( 0, strpos( $a, '**Oak table, sold ' ), $a );
		$this->assertStringContainsString( ": 100**\n\n| Month | Sold | Paid |\n| --- | --- | --- |\n| October 2026 | 43 | 3 |\n| November 2026 | 57 | 90 |\n\nCounted by invoice date", $a );
		$this->assertTrue( ZANA_Count_Route::is_answer( $a ) );
		$this->assertSame( array( array( 'from' => '2026-10-01', 'to' => '2026-10-31' ), array( 'from' => '2026-11-01', 'to' => '2026-11-30' ) ), $this->asked[0]['parts'] );
	}

	public function test_and_by_month_right_after_a_count(): void {
		$q = 'How many oak tables did we sell in 2026?';
		$h = array( array( 'role' => 'user', 'content' => $q ), array( 'role' => 'assistant', 'content' => (string) $this->say( $q ) ) );
		$this->assertArrayNotHasKey( 'parts', $this->asked[0], 'a plain question asks what it always asked' );
		$this->assertStringNotContainsString( '|', $h[1]['content'] );
		foreach ( array( 'and by month?', 'can you split it by month please' ) as $next ) {
			$this->assertStringContainsString( '| November 2026 | 57 | 90 |', (string) $this->say( $next, $h ), $next );
		}
		$this->assertNull( $this->say( 'and by month for riley?', $h ) );
	}

	public function test_the_model_reads_each_month_and_that_the_total_is_no_month(): void {
		$t = $this->data( 'Which month of 2026 did we sell the most tables?' );
		$this->assertStringContainsString( "MONTH BY MONTH (the counting app's own number for each; quote it for that month, and never give the total as one month's):\n- January 2026: sold 0 in all", $t );
		$this->assertStringContainsString( '- October 2026: sold 43 in all (Oak table 43) | paid 3 in all (Oak table 3)', $t );
		$this->assertStringContainsString( '- November 2026: sold 59 in all (Oak table 57, Pine table 2) | paid 90 in all (Oak table 90)', $t );
		$this->assertStringNotContainsString( 'YEAR BY YEAR', $t );
	}

	public function test_two_periods_side_by_side_are_two_counts(): void {
		$t = $this->data( 'Did we sell more oak tables in November than in October?' );
		$this->assertSame( array( array( '2026-11-01', '2026-11-30' ), array( '2026-10-01', '2026-10-31' ) ), array_map( function ( $p ) { return array( $p['date_start'], $p['date_end'] ); }, $this->asked ) );
		$this->assertStringContainsString( 'Oak table, sold in November 2026: 57', $t );
		$this->assertStringContainsString( 'Oak table, sold in October 2026: 43', $t );
		$this->assertLessThan( strpos( $t, 'October 2026: 43' ), strpos( $t, 'November 2026: 57' ), 'in the order they were named' );
		$this->assertStringNotContainsString( '100', $t, 'never added up' );
		$this->assertNull( $this->say( 'Did we sell more oak tables in November than in October?' ), 'the model compares them' );
	}

	/** @dataProvider bad_parts */
	public function test_parts_that_do_not_add_up_are_not_shown( callable $change ): void {
		$this->change = $change;
		$t            = $this->data( 'Which month of 2026 did we sell the most tables?' );
		$this->assertStringContainsString( '102 pieces in all', $t );
		$this->assertStringNotContainsString( 'MONTH BY MONTH', $t );
		$this->assertStringContainsString( 'THE TOTAL ABOVE IS FOR THE WHOLE PERIOD, and is no single month\'s number.', $t );
		ZANA_Count_Route::reset();
		$a = (string) $this->say( 'How many tables did we sell by month in 2026?' );
		$this->assertStringContainsString( '**Sold in 2026 so far: 102 pieces in all**', $a );
		$this->assertStringNotContainsString( '|', $a );
		$this->assertStringContainsString( 'It could not be split up just now, so this is the count of the whole period and of no single part of it.', $a );
	}

	public function bad_parts(): array {
		$both = function ( callable $f ): array {
			return array( function ( array $r ) use ( $f ): array {
				$r['paid_basis'] = $f( $r['paid_basis'] );
				return $f( $r );
			} );
		};
		return array(
			'an app that knows no parts' => $both( function ( $s ) { unset( $s['parts'] ); return $s; } ),
			'one is missing'             => $both( function ( $s ) { array_pop( $s['parts'] ); return $s; } ),
			'other days'                 => $both( function ( $s ) { $s['parts'][3]['to'] = '2026-04-29'; return $s; } ),
			'one item is off by one'     => $both( function ( $s ) { $s['parts'][10]['counts']['oak-table']++; return $s; } ),
			'two items change places'    => $both( function ( $s ) { $s['parts'][10]['counts']['oak-table']++; $s['parts'][10]['counts']['pine-table']--; return $s; } ),
			'a total of its own is off'  => $both( function ( $s ) { $s['parts'][10]['units_total']++; return $s; } ),
			'no counts in one'           => $both( function ( $s ) { $s['parts'][2] = array( 'from' => '2026-03-01', 'to' => '2026-03-31' ); return $s; } ),
		);
	}

	public function test_paid_without_a_date_is_in_the_total_and_in_no_month(): void {
		$this->change = function ( array $r ): array {
			$r['paid_basis']['counts']['oak-table'] += 4;
			$r['paid_basis']['units_total']         += 4;
			$r['paid_basis']['undated']              = array( 'counts' => array( 'oak-table' => 4 ), 'units_total' => 4, 'job_count' => 1, 'unclassified_lines' => 0 );
			return $r;
		};
		$t = $this->data( 'Which month of 2026 did we sell the most oak tables?' );
		$this->assertStringContainsString( 'Paid with no date on file, in the paid total and in no month: 4.', $t );
		$this->assertStringContainsString( '- November 2026: sold 57 | paid 90', $t );
		$a = (string) $this->say( 'How many oak tables did we sell by month in 2026?' );
		$this->assertStringContainsString( 'Paid with no date on file: 4. They are in the paid total and in no part of it.', $a );
		$this->change = function ( array $r ): array { $r['paid_basis']['units_total'] += 4; return $r; };
		ZANA_Count_Route::reset();
		$this->assertStringContainsString( 'The paid total is for the whole period: its count for each month could not be made', $this->data( 'Which month of 2026 did we sell the most oak tables?' ), 'and without them the months do not add up' );
	}

	/** Over a longer period the paid count finds invoices the month's own paycheck did not. */
	public function test_a_months_paid_count_that_can_be_higher_than_its_paycheck_says_so(): void {
		$plain = $this->data( 'Which month of 2026 did we sell the most oak tables?' );
		$this->assertStringNotContainsString( 'paycheck', $plain );
		$this->change = function ( array $r ): array { $r['paid_basis']['parts_note'] = 'paid_longer_look_back'; return $r; };
		ZANA_Count_Route::reset();
		$t = $this->data( 'Which month of 2026 did we sell the most oak tables?' );
		$this->assertStringContainsString( "A month's PAID number here can be higher than the count on the same month's paycheck", $t );
		$this->assertStringContainsString( 'A month can show more paid here than its paycheck counted', (string) $this->say( 'How many oak tables did we sell by month in 2026?' ) );
		$this->change = function ( array $r ): array { $r['parts_note'] = 'something newer'; $r['paid_basis']['parts_note'] = array( 'x' ); return $r; };
		ZANA_Count_Route::reset();
		$this->assertSame( $plain, $this->data( 'Which month of 2026 did we sell the most oak tables?' ), 'a note this side does not know says nothing' );
	}

	/* ─────────────────────────── while the billing system cannot be read ─────────────────────────── */

	/** The counting app answers what was sold from its old copy, as it does for an asker that shows the age. */
	private function outage(): void {
		$this->change = function ( array $r, array $p ): array {
			if ( empty( $p['stale_ok'] ) || 'issued' !== $p['date_basis'] ) {
				return array( 'success' => false, 'error' => 'the invoices could not be read', 'counts' => array(), 'fetch_failed' => true );
			}
			unset( $r['paid_basis'] );
			return array( 'stale' => true, 'complete_up_to' => self::NOW - 6 * 3600, 'paid_waits' => true ) + $r;
		};
	}

	public function test_an_old_count_is_given_in_a_turn_and_the_paid_count_waits(): void {
		$this->outage();
		$q = 'How many oak tables did we sell last month?';
		ZANA_Copy_Age::begin( $q );
		$a = (string) $this->say( $q );
		$this->assertStringContainsString( '**Oak table, sold in November 2026: 57**', $a );
		$this->assertStringContainsString( 'The count by the date paid waits until the billing system can be read.', $a );
		$this->assertTrue( $this->asked[0]['stale_ok'] );
		$this->assertArrayNotHasKey( 'billing_down', $this->asked[0] );
		$this->assertStringEndsWith( 'complete up to Sun, Dec 13, 9:00 am UTC. Anything entered, changed or paid there since then may be missing._', ZANA_Copy_Age::finish( $a ) );
		// asked again by the same process: a turn of its own, with its line
		ZANA_Copy_Age::begin( $q );
		$this->assertStringContainsString( 'complete up to Sun, Dec 13, 9:00 am UTC', ZANA_Copy_Age::finish( (string) $this->say( $q ) ) );
		ZANA_Copy_Age::begin( $q );   // now it is known that billing is down, and the counting app is asked in the same words
		$this->assertStringContainsString( 'complete up to Sun, Dec 13, 9:00 am UTC', ZANA_Copy_Age::finish( (string) $this->say( $q ) ) );
		$this->asked = array_slice( $this->asked, 0, 1 );
		// it has just failed the counting app: the next question says so, and nobody waits for it again
		ZANA_Count_Route::reset();
		$q = 'Which month of 2026 did we sell the most oak tables?';
		ZANA_Copy_Age::begin( $q );
		$t = $this->data( $q );
		$this->assertTrue( $this->asked[1]['billing_down'] );
		$this->assertStringContainsString( 'complete up to Sun, Dec 13, 9:00 am UTC', $t );
		$this->assertStringContainsString( '- November 2026: sold 57', $t );
		$this->assertStringContainsString( 'The count by the date paid waits until the billing system can be read again', $t );
	}

	/** @dataProvider not_from_an_old_copy */
	public function test_what_never_gets_an_old_count( string $q, bool $turn ): void {
		$this->outage();
		if ( $turn ) {
			ZANA_Copy_Age::begin( $q );
		}
		$said = $this->say( $q ) ?? $this->data( $q );
		$this->assertNotSame( '', $said );
		$this->assertStringNotContainsString( '57', $said );
		$this->assertArrayNotHasKey( 'stale_ok', $this->asked[0] );
		$this->assertStringNotContainsString( 'could not be read when', ZANA_Copy_Age::finish( $said ) );
	}

	public function not_from_an_old_copy(): array {
		return array(
			'narrower than the count' => array( 'How many blue oak tables did we sell last month?', true ),
			'more than the count'     => array( 'How many oak tables did we sell last month and was that a good month?', true ),
			'what pay is worked out on' => array( 'How many oak tables did our installers get paid for last month?', true ),
			'the count by the date paid' => array( 'How many oak tables did we get paid for last month?', true ),
			'outside a turn'          => array( 'How many oak tables did we sell last month?', false ),
		);
	}

	public function test_an_old_count_that_does_not_say_how_old_it_is_is_no_count(): void {
		foreach ( array( array( 'complete_up_to' => null ), array( 'complete_up_to' => self::NOW - 15 * 86400 ), array( 'date_basis' => 'paid' ) ) as $bad ) {
			$this->outage();
			$old          = $this->change;
			$this->change = function ( $r, $p ) use ( $old, $bad ) { return $bad + $old( $r, $p ); };
			ZANA_Count_Route::reset();
			ZANA_Copy_Age::begin( 'How many oak tables did we sell last month?' );
			$this->assertStringContainsString( 'I could not make that count just now', (string) $this->say( 'How many oak tables did we sell last month?' ), json_encode( $bad ) );
		}
	}

	public function test_the_switch_that_keeps_the_chat_from_the_copy_keeps_the_count_from_it_too(): void {
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'off';
		ZANA_Copy_Age::begin( 'How many oak tables did we sell last month?' );
		$this->say( 'How many oak tables did we sell last month?' );
		$this->assertArrayNotHasKey( 'stale_ok', $this->asked[0] );
	}
}
