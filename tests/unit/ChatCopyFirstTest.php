<?php
/**
 * The chat's figures from the site's own copy of the billing system (ZANA_Copy_First):
 *
 *   - the rule that says whether the copy may answer, reason by reason and in order: the switch, a real range, company
 *     rights, loaded, caught up, a range of the last days, how far back the copy goes;
 *   - reading the copy: counted before it is read, a failed read is never a zero;
 *   - reading live when the copy cannot answer, within its limits, into the copy's own rows: the same documents give the
 *     same block from either source;
 *   - the sums are the ledger's own (to the cent), every breakdown included;
 *   - the block: how far the copy reaches, no names in Privacy View, no figure at all when nothing could be read;
 *   - which ranges and which narrowing a question means, follow-ups included;
 *   - the ledger's rule answers in the chat, and the outbound gate reading the block's figures as computed.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-context.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-answer-authority.php';
require_once ZANA_DIR . 'includes/class-zana-markers.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';

/** A $wpdb that answers the count and the rows it is given, and keeps every statement. */
final class ZDZ_Test_Copy_DB {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $count      = 3;
	public $rows       = array();
	public $fail_on    = '';
	public $log        = array();
	public $prepared   = array();

	public function prepare( $sql, ...$args ) {
		$i   = 0;
		$out = (string) preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ] ?? '';
			return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
		}, (string) $sql );
		$this->prepared[] = $out;
		return $out;
	}

	private function ran( $sql ) {
		$this->log[]      = (string) $sql;
		$this->last_error = '' !== $this->fail_on && false !== strpos( (string) $sql, $this->fail_on ) ? 'made-up database error' : '';
	}

	public function get_var( $sql ) {
		$this->ran( $sql );
		return '' === $this->last_error ? $this->count : null;
	}

	public function get_results( $sql, $out = null ) {
		$this->ran( $sql );
		return '' === $this->last_error ? $this->rows : null;
	}
}

final class ChatCopyFirstTest extends TestCase {

	const NOW = 1781535600; // 2026-06-15 15:00:00 UTC

	private $wpdb;

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$this->wpdb = $GLOBALS['wpdb'] ?? null;
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage = null;
		ZANA_Copy_First::$count    = null;
		ZANA_Copy_First::$room     = null;
		$GLOBALS['zdz_test_filters'] = array();
		zdz_test_ldg_as( 'owner' );
	}

	protected function tearDown(): void {
		zdz_test_ldg_reset();
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = null;
		ZANA_Copy_First::$count      = null;
		ZANA_Copy_First::$room       = null;
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger::$fb             = null;
		ZANA_Ledger::$ns             = null;
		$GLOBALS['zdz_test_filters'] = array();
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['wpdb']             = $this->wpdb;
	}

	private function cov( int $ago = 1200, array $more = array() ): array {
		$k = $more + array( 'rows' => 900, 'complete' => true, 'loaded_from' => 2020, 'last_ok' => '2026-06-15 14:59:00', 'caught_up_at' => gmdate( 'Y-m-d H:i:s', self::NOW - $ago ), 'last_error' => false, 'relabelling' => false );
		return array( 'invoices' => $k, 'estimates' => $k );
	}

	private function why( $window = array( '2026-01-01', '2026-06-15', '2026 so far' ), ?array $cov = null, string $who = 'owner', string $kind = 'invoices' ): string {
		return ZANA_Copy_First::why_not( $kind, $window, zdz_test_ldg_ctx( $who ), $cov ?? $this->cov(), self::NOW );
	}

	/* ─────────────────────────── the rule ─────────────────────────── */

	public function test_the_copy_answers_a_long_range_for_someone_with_company_rights(): void {
		$this->assertSame( '', $this->why() );
		$this->assertSame( '', $this->why( array( '2026-01-01', '2026-06-15', '' ), null, 'owner', 'estimates' ) );
		$this->assertSame( '', $this->why( array( '2026-01-01', '', '' ) ), 'no end: to the newest document' );
		$this->assertSame( '', $this->why( array( '2026-01-01', '2026-06-15', '' ), null, 'pv_owner' ), 'totals name nobody' );
	}

	public function test_the_switch_comes_before_every_other_reason(): void {
		$GLOBALS['zdz_test_options']['zana_copy_first'] = ' OFF ';
		$this->assertFalse( ZANA_Copy_First::enabled() );
		$this->assertSame( 'off', $this->why( array(), array(), 'kiosk' ) );
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'anything else';
		$this->assertTrue( ZANA_Copy_First::enabled() );
		unset( $GLOBALS['zdz_test_options']['zana_copy_first'] );
		$this->assertTrue( ZANA_Copy_First::enabled(), 'on unless switched off' );
		$this->assertSame( 'other', $this->why( array( '2026-01-01', '', '' ), null, 'owner', 'payments' ) );
	}

	public function test_a_range_needs_real_dates_and_the_reader_company_rights(): void {
		foreach ( array( null, array(), array( '', '2026-06-15' ), array( 'last month', '2026-06-15' ), array( '2026-01-01', 'soon' ) ) as $w ) {
			$this->assertSame( 'no window', $this->why( $w ) );
		}
		$this->assertSame( 'no window', $this->why( array(), null, 'kiosk' ), 'named before who asks' );
		foreach ( array( 'sales', 'sales_nocode', 'tech', 'kiosk', 'demo', 'nobody' ) as $who ) {
			$this->assertSame( 'viewer', $this->why( array( '2026-01-01', '2026-06-15' ), null, $who ), $who );
		}
	}

	public function test_a_copy_still_loading_is_not_used(): void {
		$cov                          = $this->cov();
		$cov['invoices']['complete']  = false;
		$this->assertSame( 'not complete', $this->why( array( '2026-01-01', '' ), $cov ) );
		$this->assertSame( '', $this->why( array( '2026-01-01', '' ), $cov, 'owner', 'estimates' ), 'each kind on its own' );
		$cov['invoices']['complete']  = true;
		$cov['invoices']['rows']      = 0;
		$this->assertSame( 'not complete', $this->why( array( '2026-01-01', '' ), $cov ) );
		$this->assertSame( 'not complete', $this->why( array( '2026-01-01', '' ), array() ) );
		$cov                              = $this->cov();
		$cov['invoices']['complete']      = false;
		$cov['invoices']['caught_up_at']  = null;
		$this->assertSame( 'not complete', $this->why( array( '2026-01-01', '' ), $cov ), 'named before "not fresh"' );
	}

	public function test_fresh_means_caught_up_not_that_a_pass_ran(): void {
		$w = array( '2026-01-01', '2026-06-15' );
		$this->assertSame( '', $this->why( $w, $this->cov( 10800 ) ), 'three hours to the second' );
		$this->assertSame( 'not fresh', $this->why( $w, $this->cov( 10801 ) ), 'a second over, though a pass ran a minute ago' );
		foreach ( array( null, '', 'soon' ) as $t ) {
			$this->assertSame( 'not fresh', $this->why( $w, $this->cov( 60, array( 'caught_up_at' => $t ) ) ) );
		}
		$this->assertSame( 'not fresh', $this->why( $w, $this->cov( 60, array( 'last_error' => true ) ) ) );
		$cov = $this->cov();
		$cov['estimates']['relabelling'] = true;
		$this->assertSame( 'not fresh', $this->why( $w, $cov, 'owner', 'estimates' ), 'labels under two rule sets' );
		$this->assertSame( '', $this->why( $w, $cov ), 'each kind on its own' );
	}

	public function test_a_range_of_the_last_days_is_read_live_unless_the_copy_just_caught_up(): void {
		foreach ( array(
			array( '2026-06-15', '2026-06-15', 'recent window' ), // today
			array( '2026-06-08', '2026-06-15', 'recent window' ), // seven days back to today
			array( '2026-06-10', '2026-06-30', 'recent window' ), // runs past today
			array( '2026-06-12', '', 'recent window' ),           // no end
			array( '2026-06-07', '2026-06-15', '' ),              // eight days back
			array( '2026-06-14', '2026-06-14', '' ),              // yesterday ends before today
			array( '2026-05-01', '2026-05-31', '' ),
			array( '2026-01-01', '', '' ),
		) as $t ) {
			$this->assertSame( $t[2], $this->why( array( $t[0], $t[1] ) ), $t[0] . ' to ' . $t[1] );
		}
		$today = array( '2026-06-15', '2026-06-15' );
		$this->assertSame( '', $this->why( $today, $this->cov( 900 ) ), 'caught up a quarter of an hour ago' );
		$this->assertSame( 'recent window', $this->why( $today, $this->cov( 901 ) ) );
		$this->assertSame( 'not fresh', $this->why( $today, $this->cov( 4 * 3600 ) ), 'named before the recent window' );
		// the site's own day, not UTC's: 01:00 UTC on the 16th is still the 15th here
		ZANA_Ledger_Periods::$tz = new DateTimeZone( 'America/New_York' );
		$late = gmmktime( 1, 0, 0, 6, 16, 2026 );
		$cov  = $this->cov();
		$cov['invoices']['caught_up_at'] = '2026-06-16 00:00:00';
		$this->assertSame( 'recent window', ZANA_Copy_First::why_not( 'invoices', $today, zdz_test_ldg_ctx( 'owner' ), $cov, $late ) );
	}

	public function test_a_range_older_than_the_copy_is_said_so_only_when_the_copy_was_told_where_to_begin(): void {
		$this->assertSame( '', $this->why( array( '2010-01-01', '2026-06-15' ) ), 'the walk back ended where the business\'s documents begin' );
		ZANA_Ledger_Rules::$override = array( 'history_from_year' => 2020 );
		ZANA_Ledger_Rules::flush();
		$this->assertSame( 'before the copy', $this->why( array( '2019-12-31', '2026-06-15' ) ) );
		$this->assertSame( '', $this->why( array( '2020-01-01', '2026-06-15' ) ) );
		$this->assertSame( '', $this->why( array( '2019-06-01', '2026-06-15' ), $this->cov( 1200, array( 'loaded_from' => null ) ) ) );
	}

	/* ─────────────────────────── how far it reaches ─────────────────────────── */

	public function test_the_source_line_says_complete_up_to(): void {
		$cov = $this->cov( 1200 );
		$this->assertSame( '2026-06-15 14:40:00', ZANA_Copy_First::as_of( 'invoices', $cov ), 'when it caught up, not when a pass last ran' );
		$this->assertSame( '', ZANA_Copy_First::as_of( 'invoices', array() ) );
		$this->assertSame( '', ZANA_Copy_First::as_of( 'invoices', $this->cov( 0, array( 'caught_up_at' => 'soon' ) ) ) );
		$this->assertSame( "From the site's hourly copy of the billing system, complete up to 2:40 pm UTC.", ZANA_Copy_First::source_line( '2026-06-15 14:40:00', self::NOW ) );
		ZANA_Ledger_Periods::$tz = new DateTimeZone( 'America/New_York' );
		$this->assertStringContainsString( 'complete up to 10:40 am EDT.', ZANA_Copy_First::source_line( '2026-06-15 14:40:00', self::NOW ) );
		$this->assertStringContainsString( 'complete up to 8:55 pm EST on Jan 9.', ZANA_Copy_First::source_line( '2026-01-10 01:55:00', self::NOW ), 'another day says its date' );
		$this->assertSame( "From the site's hourly copy of the billing system.", ZANA_Copy_First::source_line( '', self::NOW ) );
		$GLOBALS['zdz_test_filters']['zdz_system_of_record_label'] = function () { return 'Example Books'; };
		$this->assertStringContainsString( 'hourly copy of Example Books,', ZANA_Copy_First::source_line( '2026-06-15 14:40:00' ) );
	}

	/* ─────────────────────────── reading the copy ─────────────────────────── */

	public function test_the_copy_is_counted_before_it_is_read(): void {
		$db              = new ZDZ_Test_Copy_DB();
		$GLOBALS['wpdb'] = $db;
		$db->rows        = array(
			array( 'id' => 1, 'd' => '2026-05-01', 'amount' => 100, 'vis_state' => 0, 'status' => 4 ),
			array( 'id' => 2, 'd' => '2026-05-31', 'amount' => 100, 'vis_state' => 2, 'status' => 4 ),
			array( 'id' => 3, 'd' => '2026-05-10', 'amount' => 100, 'vis_state' => 1, 'status' => 4 ),
			array( 'id' => 4, 'd' => '2026-05-10', 'amount' => 100, 'vis_state' => 0, 'status' => 0 ),
			array( 'id' => 5, 'd' => '2026-06-01', 'amount' => 100, 'vis_state' => 0, 'status' => 4 ),
		);
		$rows = ZANA_Copy_First::rows( 'invoices', array( '2026-05-01', '2026-05-31', 'May 2026' ) );
		$this->assertSame( array( 1, 2 ), array_column( $rows, 'id' ), 'both ends kept, archived kept, deleted and drafts out' );
		$this->assertSame( '', ZANA_Copy_First::last_error() );
		$this->assertCount( 2, $db->log );
		$this->assertStringStartsWith( "SELECT COUNT(*) FROM wp_zana_ledger_invoices WHERE vis_state <> 1 AND inv_date >= '2026-05-01' AND inv_date <= '2026-05-31'", $db->log[0] );
		$this->assertCount( 2, $db->prepared, 'both statements are prepared' );

		ZANA_Copy_First::$room = 2;
		$db->log               = array();
		$this->assertSame( array(), ZANA_Copy_First::rows( 'invoices', array( '2020-01-01', '2026-05-31', '' ) ) );
		$this->assertSame( 'too many rows', ZANA_Copy_First::last_error() );
		$this->assertCount( 1, $db->log, 'the rows are never asked for' );
	}

	public function test_a_failed_read_is_never_an_empty_range(): void {
		$db              = new ZDZ_Test_Copy_DB();
		$GLOBALS['wpdb'] = $db;
		$p               = array( '2026-05-01', '2026-05-31', 'May 2026' );
		$db->fail_on     = 'COUNT(*)';
		$this->assertSame( array(), ZANA_Copy_First::rows( 'invoices', $p ) );
		$this->assertSame( 'read failed', ZANA_Copy_First::last_error() );
		$this->assertCount( 1, $db->log );
		$db->fail_on = 'invoice_number';
		$this->assertSame( array(), ZANA_Copy_First::rows( 'invoices', $p ) );
		$this->assertSame( 'read failed', ZANA_Copy_First::last_error() );
		$db->fail_on = '';
		$this->assertSame( array(), ZANA_Copy_First::rows( 'invoices', array( '', '', '' ) ) );
		$this->assertSame( 'no window', ZANA_Copy_First::last_error() );
	}

	public function test_half_of_the_memory_left_is_the_most_a_range_may_take(): void {
		$mb = 1048576;
		$this->assertSame( PHP_INT_MAX, ZANA_Copy_First::row_cap( 0, 50 * $mb ), 'no known limit' );
		$this->assertSame( PHP_INT_MAX, ZANA_Copy_First::row_cap( -1, 50 * $mb ) );
		$this->assertSame( 17476, ZANA_Copy_First::row_cap( 256 * $mb, 56 * $mb ) );
		$this->assertSame( 0, ZANA_Copy_First::row_cap( 64 * $mb, 70 * $mb ) );
	}

	/* ─────────────────────────── the sums ─────────────────────────── */

	private function doc( int $id, string $date, float $amount, array $more = array() ): array {
		return $more + array(
			'invoiceid'      => $id,
			'invoice_number' => (string) ( 1000 + $id ),
			'customerid'     => 50 + $id % 4,
			'organization'   => 'Example Co ' . ( $id % 4 ),
			'create_date'    => $date,
			'due_date'       => $date,
			'amount'         => array( 'amount' => (string) $amount ),
			'outstanding'    => array( 'amount' => '0.00' ),
			'date_paid'      => $date,
			'v3_status'      => 'paid',
			'status'         => 4,
			'vis_state'      => 0,
			'city'           => $id % 2 ? 'Riverton' : 'Midvale',
			'code'           => $id % 3 ? '10001' : '10002-1234',
			'lines'          => array( array( 'name' => $id % 2 ? 'lamp' : 'rug', 'amount' => array( 'amount' => (string) $amount ) ) ),
			'updated'        => $date . ' 10:00:00',
		);
	}

	private function docs(): array {
		return array(
			$this->doc( 1, '2026-06-09', 1200.5 ),
			$this->doc( 2, '2026-06-10', 300 ),
			$this->doc( 3, '2026-06-11', 900.25, array( 'outstanding' => array( 'amount' => '400.25' ), 'date_paid' => '', 'v3_status' => 'overdue', 'status' => 2 ) ),
			$this->doc( 4, '2026-06-12', 750, array( 'outstanding' => array( 'amount' => '750' ), 'due_date' => '2026-07-12', 'date_paid' => '', 'v3_status' => 'sent', 'status' => 2 ) ),
			$this->doc( 5, '2026-06-12', 5000, array( 'v3_status' => 'draft', 'status' => 1 ) ),
			$this->doc( 6, '2026-06-13', 0 ),
			$this->doc( 7, '2026-06-13', 640, array( 'vis_state' => 1 ) ),
			$this->doc( 8, '2026-06-14', 100, array( 'vis_state' => 2, 'outstanding' => array( 'amount' => '40' ), 'date_paid' => '', 'v3_status' => 'sent', 'status' => 2 ) ),
			$this->doc( 9, '2026-06-14', 82.75, array( 'vis_state' => 2, 'date_paid' => '2026-06-15' ) ),
		);
	}

	private function copy_rows( array $docs ): array {
		return array_map( function ( $d ) {
			$r = ZANA_Ledger::invoice_row( $d );
			return array( 'd' => $r['inv_date'] ) + $r;
		}, $docs );
	}

	public function test_the_sums_are_the_ledgers_own_to_the_cent(): void {
		ZANA_Ledger_Enrich::$category_fn = function ( $text ) { return array( 'lamp' => 'Lamps', 'rug' => 'Rugs' )[ trim( (string) $text ) ] ?? ''; };
		$rows = $this->copy_rows( $this->docs() );
		ZANA_Ledger_Figures::$rows = function () use ( $rows ) { return $rows; };
		$p    = array( '2026-06-01', '2026-06-15', 'June 2026 so far' );
		$got  = ZANA_Copy_First::invoices( ZANA_Copy_First::rows( 'invoices', $p ), array(), '2026-06-15' );
		$want = ZANA_Ledger_Figures::sales( array(), $p );
		$this->assertSame( array( $want['jobs'], $want['value'], $want['paid'], $want['owed'], $want['customers'] ),
			array( $got['n'], round( $got['billed'], 2 ), round( $got['collected'], 2 ), round( $got['owed'], 2 ), $got['customers'] ) );
		$this->assertSame( 6, $got['n'], 'the draft, the $0 and the deleted one are out, the archived ones in' );
		foreach ( array( 'month', 'year', 'rep', 'city', 'source', 'category', 'customer' ) as $g ) {
			$w = ZANA_Ledger_Figures::sales( array( 'group' => $g ), $p )['groups'];
			$h = $got['groups'][ $g ] ?? array();
			ksort( $w );
			ksort( $h );
			$this->assertSame( array_map( function ( $x ) { return array( $x['jobs'], round( $x['value'], 2 ) ); }, $w ), array_map( function ( $x ) { return array( $x['n'], round( $x['value'], 2 ) ); }, $h ), $g );
		}
		$owed = ZANA_Ledger_Figures::owed( array(), $p );
		$this->assertSame( array( $owed['n'], $owed['owed'], $owed['over_n'], $owed['over_owed'], $owed['arch_n'], $owed['arch_owed'] ),
			array( $got['late_n'] + $got['due_n'], $got['late_owed'] + $got['due_owed'], $got['late_n'], $got['late_owed'], $got['arch_n'], $got['arch_owed'] ), 'money owed: the same rule as "how much is owed"' );
		$this->assertSame( array( 'late' => 1, 'due' => 1, 'paid' => 3, 'part' => 1 ), array( 'late' => $got['late_n'], 'due' => $got['due_n'], 'paid' => $got['paid_n'], 'part' => $got['part_n'] ) );
		$this->assertSame( array( 0, 0, 1 ), $got['days'] );
		$this->assertSame( array( '10001', '10002' ), array_map( 'strval', array_keys( $got['groups']['zip'] ) ), 'a longer postal code counts under its first part' );
		// a town and a product line narrow it by the ledger's own filters
		foreach ( array( array( 'city' => 'Riverton' ), array( 'category' => 'Rugs' ), array( 'city' => 'Midvale', 'category' => 'Rugs' ) ) as $f ) {
			$w = ZANA_Ledger_Figures::sales( $f, $p );
			$h = ZANA_Copy_First::invoices( ZANA_Copy_First::rows( 'invoices', $p ), $f, '2026-06-15' );
			$this->assertSame( array( $w['jobs'], $w['value'] ), array( $h['n'], round( $h['billed'], 2 ) ) );
		}
	}

	/** Days from the invoice to its payment: an archived invoice was paid like any other, a deleted one never was. */
	public function test_days_to_pay_count_archived_invoices_and_leave_deleted_ones_out_from_either_source(): void {
		$docs = array(
			$this->doc( 1, '2026-05-01', 100, array( 'date_paid' => '2026-05-03' ) ),
			$this->doc( 2, '2026-05-02', 100, array( 'date_paid' => '2026-05-12', 'vis_state' => 2 ) ),
			$this->doc( 3, '2026-05-03', 100, array( 'date_paid' => '2026-06-12', 'vis_state' => 1 ) ),
		);
		$may  = array( '2026-05-01', '2026-05-31', 'May 2026' );
		$ctx  = zdz_test_ldg_ctx( 'owner' );
		$want = 'Days from issue to paid in full: average 6, median 6 (2 invoices).';
		$rows = $this->copy_rows( $docs );
		ZANA_Ledger_Figures::$rows = function ( $kind, $p = array(), $col = '' ) use ( $rows ) { return $rows; };

		ZANA_Copy_First::$coverage = function () { return $this->cov( 60 ); };
		$copy = ZANA_Copy_First::read( 'invoices', $may, $ctx );
		$this->assertSame( 'copy', $copy['how'] );
		$this->assertStringContainsString( $want, ZANA_Copy_First::block( 'invoices', $may, $copy ) );

		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage = function () { return $this->cov( 5 * 3600 ); };
		$fb           = $this->fb( $docs );
		$fb->per_page = 100;
		$live         = ZANA_Copy_First::read( 'invoices', $may, $ctx );
		$this->assertSame( 'live', $live['how'] );
		$this->assertStringContainsString( $want, ZANA_Copy_First::block( 'invoices', $may, $live ), 'the documents themselves' );

		$paid = ZANA_Ledger_Figures::paid( array(), array( '2026-05-01', '2026-06-30', '' ) );
		$this->assertSame( array( 2, array( 2, 10 ), 6.0 ), array( $paid['n'], $paid['days'], (float) $paid['avg'] ), 'and an answer worked out by rule' );
	}

	public function test_estimates_are_added_up_by_the_same_rule(): void {
		$rows = array(
			array( 'd' => '2026-06-01', 'amount' => 100, 'accepted' => 1, 'invoiced' => 1, 'status_label' => 'invoiced', 'vis_state' => 0, 'city' => 'Riverton', 'rep_code' => 'AB/CD', 'mix' => '{"Lamps":100}' ),
			array( 'd' => '2026-06-02', 'amount' => 250, 'accepted' => 1, 'invoiced' => 0, 'status_label' => 'accepted', 'vis_state' => 2, 'city' => 'Midvale', 'rep_code' => 'AB', 'mix' => '{"Lamps":200,"Rugs":50}' ),
			array( 'd' => '2026-06-03', 'amount' => 75, 'accepted' => 0, 'invoiced' => 0, 'status_label' => 'declined', 'vis_state' => 0 ),
			array( 'd' => '2026-06-03', 'amount' => 60, 'accepted' => 0, 'invoiced' => 0, 'status_label' => 'sent', 'vis_state' => 0 ),
			array( 'd' => '2026-06-03', 'amount' => 900, 'accepted' => 0, 'invoiced' => 0, 'status_label' => 'draft', 'vis_state' => 0 ),
			array( 'd' => '2026-06-04', 'amount' => 900, 'accepted' => 1, 'invoiced' => 0, 'status_label' => 'accepted', 'vis_state' => 1 ),
		);
		ZANA_Ledger_Figures::$rows = function () use ( $rows ) { return $rows; };
		$p = array( '2026-06-01', '2026-06-15', '' );
		foreach ( array( array(), array( 'category' => 'Lamps' ), array( 'reps' => array( 'CD' ) ) ) as $f ) {
			$got  = ZANA_Copy_First::estimates( ZANA_Copy_First::rows( 'estimates', $p ), $f );
			$want = ZANA_Ledger_Figures::estimates( $f, $p );
			foreach ( array( 'n', 'value', 'accepted', 'accepted_value', 'invoiced', 'invoiced_value', 'declined', 'open', 'open_value' ) as $k ) {
				$this->assertEquals( $want[ $k ], $got[ $k ], $k . ' ' . json_encode( $f ) );
			}
		}
		$all = ZANA_Copy_First::estimates( ZANA_Copy_First::rows( 'estimates', $p ), array() );
		$this->assertSame( array( 4, 2, 1, 1, 1 ), array( $all['n'], $all['accepted'], $all['invoiced'], $all['declined'], $all['open'] ) );
		$this->assertEquals( array( 'n' => 2, 'value' => 300.0, 'won' => 1 ), $all['groups']['rep']['Alex Example'], 'a shared estimate is split between its people' );
	}

	/* ─────────────────────────── copy, live, or as far as it goes ─────────────────────────── */

	private function fb( array $docs ): ZDZ_Test_Ldg_FB {
		$fb                   = new ZDZ_Test_Ldg_FB();
		$fb->docs['invoices'] = $docs;
		$fb->per_page         = 3;
		ZANA_Ledger::$fb      = $fb;
		return $fb;
	}

	public function test_a_live_read_and_the_copy_give_the_same_block_for_the_same_documents(): void {
		$docs = $this->docs();
		$fb   = $this->fb( $docs );
		$p    = array( '2026-06-09', '2026-06-15', 'the last 7 days' );
		$rows = $this->copy_rows( $docs );
		ZANA_Ledger_Figures::$rows = function () use ( $rows ) { return $rows; };
		ZANA_Copy_First::$coverage = function () { return $this->cov( 1200 ); };
		$live = ZANA_Copy_First::read( 'invoices', $p, zdz_test_ldg_ctx( 'owner' ) );
		$this->assertSame( array( 'live', 'recent window' ), array( $live['how'], $live['why'] ) );
		$this->assertSame( 'Read from the billing system at 3:00 pm UTC.', $live['line'] );
		$this->assertSame( array( array( 0, 1 ), array( 0, 2 ), array( 2, 1 ) ), array_map( function ( $c ) { return array( (int) ( $c[2]['vis_state'] ?? 0 ), $c[3] ); }, $fb->calls ), 'the default list to its end, then the archived one' );
		$fb->calls = array();
		ZANA_Copy_First::$coverage = function () { return $this->cov( 60 ); };
		ZANA_Copy_First::reset();
		$copy = ZANA_Copy_First::read( 'invoices', $p, zdz_test_ldg_ctx( 'owner' ) );
		$this->assertSame( array( 'copy', '', array() ), array( $copy['how'], $copy['why'], $fb->calls ), 'the billing system is not asked' );
		$text = function ( $read ) use ( $p ) { return str_replace( $read['line'], '', ZANA_Copy_First::block( 'invoices', $p, $read, array(), true ) ); };
		$this->assertSame( $text( $copy ), $text( $live ) );
		$this->assertSame( array(), array_diff( array_column( $live['rows'], 'invoice_id' ), array( 1, 2, 3, 4, 6, 8, 9 ) ), 'no draft, no deleted one' );
		// asked again in the same turn, nothing is read twice
		ZANA_Copy_First::read( 'invoices', $p, zdz_test_ldg_ctx( 'owner' ) );
		$this->assertSame( array(), $fb->calls );
	}

	public function test_a_live_read_keeps_to_its_limits(): void {
		$p = array( '2026-06-09', '2026-06-15', '' );
		$this->assertNull( ZANA_Copy_First::live_rows( 'invoices', $p ), 'not connected' );
		$fb               = $this->fb( $this->docs() );
		$fb->per_page     = 1;
		$this->assertNull( ZANA_Copy_First::live_rows( 'invoices', $p ), 'more pages than a chat turn reads' );
		$this->assertCount( 1, $fb->calls, 'known from the first page' );
		$fb->per_page     = 100;
		$this->assertCount( 7, ZANA_Copy_First::live_rows( 'invoices', $p ) );
		$fb->fail = true;
		$this->assertNull( ZANA_Copy_First::live_rows( 'invoices', $p ), 'an error is not an empty range' );
		$fb->fail             = false;
		ZANA_Ledger::$staging = true;
		$fb->calls            = array();
		$this->assertNull( ZANA_Copy_First::live_rows( 'invoices', $p ) );
		$this->assertSame( array(), $fb->calls, 'a staging copy asks no provider' );
		ZANA_Ledger::$staging = false;
		$this->assertNull( ZANA_Copy_First::live_rows( 'payments', $p ) );
	}

	public function test_without_a_live_read_the_copy_is_used_as_far_as_it_goes_and_says_so(): void {
		$rows = $this->copy_rows( $this->docs() );
		ZANA_Ledger_Figures::$rows = function () use ( $rows ) { return $rows; };
		$ctx  = zdz_test_ldg_ctx( 'owner' );
		$year = array( '2026-01-01', '2026-06-15', '2026 so far' );

		ZANA_Copy_First::$coverage = function () { return $this->cov( 5 * 3600 ); };
		$r = ZANA_Copy_First::read( 'invoices', $year, $ctx );
		$this->assertSame( array( 'behind', 'not fresh' ), array( $r['how'], $r['why'] ) );
		$this->assertSame( "From the site's hourly copy of the billing system, complete up to 10:00 am UTC. Anything newer could not be read from the billing system just now.", $r['line'] );
		$this->assertStringContainsString( 'Say so when you give these figures.', ZANA_Copy_First::block( 'invoices', $year, $r ) );

		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage = function () { return $this->cov( 60, array( 'relabelling' => true ) ); };
		$this->assertStringContainsString( 'the totals are right, a breakdown may not be yet', ZANA_Copy_First::read( 'invoices', $year, $ctx )['line'] );

		// still loading: a range inside the years already loaded is there, an older one is not
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage = function () { return $this->cov( 60, array( 'complete' => false, 'loaded_from' => 2025 ) ); };
		$this->assertSame( 'behind', ZANA_Copy_First::read( 'invoices', $year, $ctx )['how'] );
		$old = ZANA_Copy_First::read( 'invoices', array( '2023-01-01', '2023-12-31', '2023' ), $ctx );
		$this->assertSame( array( 'none', array() ), array( $old['how'], $old['rows'] ) );
		$b = ZANA_Copy_First::block( 'invoices', array( '2023-01-01', '2023-12-31', '2023' ), $old );
		$this->assertStringContainsString( 'NO FIGURES for this range: the site\'s copy is still loading these dates', $b );
		$this->assertStringContainsString( 'never estimate them', $b );
		$this->assertDoesNotMatchRegularExpression( '/\$|Jobs/', $b, 'no zero where nothing was read' );

		// the copy was told where to begin
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$coverage   = function () { return $this->cov( 60 ); };
		ZANA_Ledger_Rules::$override = array( 'history_from_year' => 2020 );
		ZANA_Ledger_Rules::flush();
		$r = ZANA_Copy_First::read( 'invoices', array( '2015-01-01', '2026-06-15', 'since 2015' ), $ctx );
		$this->assertSame( array( 'behind', 'before the copy' ), array( $r['how'], $r['why'] ) );
		$this->assertStringContainsString( 'The copy begins in 2020: nothing older is in these figures.', $r['line'] );
		$this->assertSame( 'none', ZANA_Copy_First::read( 'invoices', array( '2015-01-01', '2015-12-31', '2015' ), $ctx )['how'] );
	}

	public function test_a_range_too_big_or_a_failed_read_has_no_figures(): void {
		ZANA_Copy_First::$coverage = function () { return $this->cov( 60 ); };
		ZANA_Copy_First::$count    = function () { return 50000; };
		ZANA_Copy_First::$room     = 100;
		$fb  = $this->fb( $this->docs() );
		$p   = array( '2020-01-01', '2026-06-15', 'since 2020' );
		$ctx = zdz_test_ldg_ctx( 'owner' );
		$r   = ZANA_Copy_First::read( 'invoices', $p, $ctx );
		$this->assertSame( array( 'none', 'too many rows', array() ), array( $r['how'], $r['why'], $fb->calls ), 'a range too big for the copy is not paged live either' );
		$this->assertStringContainsString( 'ask for a shorter range', ZANA_Copy_First::block( 'invoices', $p, $r ) );
		// the copy could not be read: the billing system is asked
		ZANA_Copy_First::reset();
		ZANA_Copy_First::$count = function () { throw new RuntimeException( 'db' ); };
		$fb->per_page           = 100;
		$r = ZANA_Copy_First::read( 'invoices', array( '2026-06-01', '2026-06-14', '' ), $ctx );
		$this->assertSame( array( 'live', 'read failed' ), array( $r['how'], $r['why'] ) );
		ZANA_Copy_First::reset();
		$this->assertSame( 'none', ZANA_Copy_First::read( 'invoices', $p, zdz_test_ldg_ctx( 'sales' ) )['how'], 'never for someone without company rights' );
	}

	/* ─────────────────────────── the question ─────────────────────────── */

	public function test_the_ranges_a_question_names(): void {
		$r = function ( string $q, array $before = array() ) {
			return array_map( function ( $x ) { return $x['kind'] . ' ' . $x['p'][0] . ' ' . $x['p'][1]; }, ZANA_Copy_First::ranges( $q, array_map( function ( $m ) { return array( 'role' => 'user', 'content' => $m ); }, $before ) ) );
		};
		$this->assertSame( array( 'invoices 2026-05-01 2026-05-31' ), $r( 'Why was revenue lower last month, and what should we do about it?' ) );
		$this->assertSame( array( 'invoices 2026-03-01 2026-03-31', 'invoices 2026-04-01 2026-04-30' ), $r( 'Compare sales in March vs April and explain the difference' ) );
		$this->assertSame( array( 'invoices 2026-01-01 2026-06-15', 'invoices 2025-01-01 2025-06-15' ), $r( 'talk me through our revenue this year vs last year' ) );
		$this->assertSame( array( 'estimates 2026-05-01 2026-05-31' ), $r( 'what happened with the quotes we wrote in May?' ) );
		$this->assertSame( array( 'invoices 2026-05-01 2026-05-31', 'estimates 2026-05-01 2026-05-31' ), $r( 'How did we do last month?' ) );
		$this->assertSame( array( 'invoices 2026-05-01 2026-05-31', 'estimates 2026-05-01 2026-05-31' ), $r( 'How did Riverton do last month?' ), 'a town the ledger holds' );
		$this->assertSame( array(), $r( 'How did the visit go yesterday?' ), 'not about figures' );
		$this->assertSame( array(), $r( 'What was the weather last week?' ) );
		$this->assertSame( array(), $r( 'how much revenue do we make' ), 'no range: the standing block has the years' );
	}

	public function test_a_short_follow_up_keeps_the_range_or_the_subject_of_the_question_before(): void {
		$r = function ( string $q, array $history ) { return array_map( function ( $x ) { return $x['kind'] . ' ' . $x['p'][2]; }, ZANA_Copy_First::ranges( $q, $history ) ); };
		$h = array( array( 'role' => 'user', 'content' => 'why did sales drop last month' ), array( 'role' => 'assistant', 'content' => 'In March 2020 …' ) );
		$this->assertSame( array( 'invoices May 2026' ), $r( 'and which towns sold best?', $h ), 'the person\'s own words only, never the answer\'s' );
		$this->assertSame( array( 'invoices April 2026' ), $r( 'and in April?', $h ) );
		$this->assertSame( array(), $r( 'which towns sold best of all time?', $h ), 'asked about every year' );
		$this->assertSame( array(), $r( 'thanks!', $h ) );
		$this->assertSame( array(), $r( 'and which towns sold best?', array() ) );
	}

	public function test_a_shared_block_or_a_pasted_text_is_not_the_question(): void {
		$block = ZANA_Markers::data_start() . "\nSales in March 2024: 12\n" . ZANA_Markers::data_end();
		$this->assertSame( array(), ZANA_Copy_First::ranges( $block . "\nexplain our revenue" ) );
		$this->assertCount( 1, ZANA_Copy_First::ranges( $block . "\nexplain our revenue in May" ) );
		$this->assertSame( array(), ZANA_Copy_First::ranges( str_repeat( 'Sales in March 2024 were fine. ', 60 ) ) );
	}

	public function test_what_a_question_narrows_the_figures_to(): void {
		$n = function ( string $q ) { return array_map( function ( $h ) { return $h['label'] . ' ' . json_encode( $h['f'] ); }, ZANA_Copy_First::named( $q ) ); };
		$this->assertSame( array( 'Riverton {"city":"Riverton"}' ), $n( 'Why is Riverton down since March?' ) );
		$this->assertSame( array( 'Riverton, Lamps {"city":"Riverton","category":"Lamps"}', 'Riverton {"city":"Riverton"}', 'Lamps {"category":"Lamps"}' ), $n( 'lamps in Riverton last month' ), 'together first, then each' );
		$this->assertSame( array( 'Riverton {"city":"Riverton"}', 'Midvale {"city":"Midvale"}' ), $n( 'Riverton or Midvale?' ), 'two towns are never added into one' );
		$this->assertSame( array( '10001 {"zip":"10001"}' ), $n( 'sales in 10001 this year' ) );
		$this->assertSame( array(), $n( 'sales this year' ) );
		$a = ZANA_Copy_First::named( 'how is Alex doing against last year' );
		$this->assertSame( array( 'reps' => array( 'AB' ) ), $a[0]['f'] );
	}

	/* ─────────────────────────── the data the model gets ─────────────────────────── */

	private function with_copy( int $ago = 1200 ): void {
		ZANA_Ledger_Enrich::$category_fn = function ( $text ) { return array( 'lamp' => 'Lamps', 'rug' => 'Rugs' )[ trim( (string) $text ) ] ?? ''; };
		$rows = $this->copy_rows( array_map( function ( $d ) {
			foreach ( array( 'create_date', 'due_date', 'date_paid' ) as $k ) {
				$d[ $k ] = str_replace( array( '2026-06', '2026-07' ), array( '2026-05', '2026-07' ), $d[ $k ] );
			}
			return $d;
		}, $this->docs() ) );
		ZANA_Ledger_Figures::$rows = function ( $kind ) use ( $rows ) { return 'invoices' === $kind ? $rows : array(); };
		ZANA_Copy_First::$coverage = function () use ( $ago ) { return $this->cov( $ago ); };
	}

	public function test_the_model_gets_the_range_with_where_it_comes_from(): void {
		$this->with_copy();
		$d = ZANA_Copy_First::data_context( array( 'text' => 'Before.', 'verified_figures' => array( '$1' ) ), 'Explain our revenue in May by town', 7 );
		$t = $d['text'];
		$this->assertStringStartsWith( "Before.\n\n=== INVOICES: May 2026 (May 1 – May 31, 2026) ===\nFrom the site's hourly copy of the billing system, complete up to 2:40 pm UTC.", $t );
		$this->assertStringContainsString( 'Jobs (a job = an invoice): 6; billed $3,333.50; average $555.58; customers 4.', $t );
		$this->assertStringContainsString( 'By town: Riverton 3 = $2,183.50; Midvale 3 = $1,150.00.', $t );
		$this->assertStringContainsString( 'Largest customers: Example Co', $t );
		$this->assertStringContainsString( 'NOT IN THIS BLOCK: how many pieces were sold', $t );
		$this->assertStringNotContainsString( 'By month', $t, 'one month has no months to compare' );
		$this->assertStringNotContainsString( '1001', str_replace( '10001', '', $t ), 'no document number' );
		$this->assertContains( '$3,333.50', $d['verified_figures'] );
		$this->assertContains( '$3,334', $d['verified_figures'], 'rounded to a whole unit' );
		$this->assertContains( '$1', $d['verified_figures'] );
		$this->assertSame( '+copy', ZANA_Copy_First::how_tag() );
	}

	public function test_privacy_view_gets_no_list_that_names_a_customer(): void {
		$this->with_copy();
		zdz_test_ldg_as( 'pv_owner' );
		$t = ZANA_Copy_First::data_context( array(), 'Explain our revenue in May by town', 7 )['text'];
		$this->assertStringContainsString( 'billed $3,333.50', $t );
		$this->assertStringNotContainsString( 'Example Co', $t );
	}

	public function test_nothing_is_added_for_anyone_else_or_on_a_web_turn_or_when_switched_off(): void {
		$this->with_copy();
		$q = 'Explain our revenue in May by town';
		foreach ( array( 'sales', 'tech', 'kiosk', 'demo', 'nobody' ) as $who ) {
			zdz_test_ldg_as( $who );
			$this->assertSame( array( 'text' => 'x' ), ZANA_Copy_First::data_context( array( 'text' => 'x' ), $q, 7 ), $who );
		}
		zdz_test_ldg_as( 'owner' );
		$this->assertSame( array( 'text' => 'x' ), ZANA_Copy_First::data_context( array( 'text' => 'x' ), $q, 7, array( 'signals' => array( 'web' => true ) ) ) );
		$this->assertSame( array( 'text' => 'x' ), ZANA_Copy_First::data_context( array( 'text' => 'x' ), 'good morning', 7 ) );
		$this->assertSame( '', ZANA_Copy_First::how_tag() );
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'off';
		$this->assertSame( array( 'text' => 'x' ), ZANA_Copy_First::data_context( array( 'text' => 'x' ), $q, 7 ) );
	}

	public function test_a_narrowed_question_gets_its_own_line_and_a_quiet_range_says_none(): void {
		$this->with_copy();
		$t = ZANA_Copy_First::data_context( array(), 'Why did Riverton do well in May with lamps?', 7 )['text'];
		$this->assertMatchesRegularExpression( '/ONLY Riverton, Lamps: Jobs \(a job = an invoice\): 3; billed \$2,183\.50/', $t );
		$t = ZANA_Copy_First::data_context( array(), 'What about sales in March 2024, and why?', 7 )['text'];
		$this->assertStringContainsString( 'None are dated in this range (drafts, $0 and deleted ones left out).', $t, 'a whole copy that holds none may say so' );
	}

	public function test_months_counted_back_from_today_say_that_a_chart_takes_whole_ones(): void {
		$this->with_copy();
		$say = 'A chart of the same words takes whole weeks, months or years';
		$this->assertStringContainsString( $say, ZANA_Copy_First::data_context( array(), 'Explain our revenue over the last 3 months', 7 )['text'] );
		$this->assertStringNotContainsString( $say, ZANA_Copy_First::data_context( array(), 'Explain our revenue in May', 7 )['text'] );
	}

	public function test_new_and_returning_customers_when_asked(): void {
		$this->with_copy();
		$t = ZANA_Copy_First::data_context( array(), 'What do our new customers in May tell us?', 7 )['text'];
		$this->assertStringContainsString( 'Customers new in this range (their first invoice ever): 4; returning: 0; with two jobs or more in it: 2.', $t );
	}

	public function test_the_outbound_gate_reads_the_blocks_figures_as_computed(): void {
		$this->with_copy();
		$d    = ZANA_Copy_First::data_context( array(), 'Explain our revenue in May by town', 7 );
		$gate = function ( string $text ) use ( $d ) { return ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => array( 'verified_figures' => $d['verified_figures'] ) ) )['verdict']; };
		$this->assertSame( 'ok', $gate( 'May came to $3,333.50 over 6 jobs; Riverton alone $2,184.' ) );
		$this->assertNotSame( 'ok', $gate( 'May came to $9,999.00.' ), 'a figure nobody computed is still caught' );
		$this->assertSame( array( '$1,234.50', '$1,235', '$20', '$0.99', '$1' ), ZANA_Copy_First::figures_in( 'a $1,234.50, $20. and $0.99!' ) );
	}

	/* ─────────────────────────── the rule answers in the chat ─────────────────────────── */

	public function test_a_question_the_ledger_takes_whole_is_answered_without_a_model(): void {
		$this->with_copy();
		$r = ZANA_Copy_First::route( 7, 'How much did we sell last month?' );
		$this->assertSame( 'ledger', $r['kind'] );
		$this->assertStringContainsString( '**$3,333.50** from 6 jobs', $r['answer'] );
		$this->assertStringContainsString( ZANA_Ledger_Answers::MARK, $r['answer'] );
		$this->assertNull( ZANA_Copy_First::route( 7, 'How much did we sell last month, and why?' ), 'a word the reader does not know: the model, with the figures' );
		$this->assertNull( ZANA_Copy_First::route( 7, '' ) );
		zdz_test_ldg_as( 'sales' );
		$this->assertNull( ZANA_Copy_First::route( 7, 'How much did we sell last month?' ) );
		zdz_test_ldg_as( 'kiosk' );
		$this->assertNull( ZANA_Copy_First::route( 7, 'How much did we sell last month?' ) );
		zdz_test_ldg_as( 'owner' );
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'off';
		$this->assertNull( ZANA_Copy_First::route( 7, 'How much did we sell last month?' ) );
	}

	public function test_accepted_and_never_invoiced_is_answered_from_the_copy_too(): void {
		ZANA_Billing_Gaps::$estimates     = function () { return array(); };
		ZANA_Billing_Gaps::$customer_docs = function () { return array(); };
		$q = 'which accepted estimates were never invoiced';
		$this->assertSame( 'accepted', ZANA_Billing_Gaps::detect( $q ) );
		$r = ZANA_Copy_First::route( 7, $q );
		$this->assertSame( 'billing_gaps', $r['kind'] );
		$this->assertNotSame( '', trim( $r['answer'] ) );
	}

	/* ─────────────────────────── the period reader ─────────────────────────── */

	public function test_the_tolerant_reader_finds_every_period_a_text_names(): void {
		$n = function ( string $t ) { return array_map( function ( $p ) { return $p[0] . ' ' . $p[1]; }, ZANA_Ledger_Periods::named( $t ) ); };
		$this->assertSame( array( '2026-05-01 2026-05-31' ), $n( 'why did sales drop last month' ) );
		$this->assertSame( array(), $n( 'why did the end of last month drop' ), 'a part of a month is not the month' );
		$this->assertSame( array( '2024-03-01 2024-03-31', '2024-04-01 2024-04-30' ), $n( 'march and april 2024' ), 'the year is both months\'' );
		$this->assertSame( array( '2025-12-01 2025-12-31', '2026-01-01 2026-01-31' ), $n( 'december and january 2026' ) );
		$this->assertSame( array( '2026-03-01 2026-05-31' ), $n( 'from march to may' ) );
		$this->assertSame( array( '2025-03-01 2025-05-31' ), $n( 'between march and may 2025' ) );
		$this->assertSame( array( '2026-01-01 2026-03-31', '2026-04-01 2026-06-15' ), $n( 'q1 vs q2' ), 'the one still running ends today' );
		$this->assertSame( array( '2025-07-01 2025-12-31' ), $n( 'the second half of last year' ) );
		$this->assertSame( array( '2026-06-01 2026-06-15' ), $n( 'june 1 to june 15' ) );
		$this->assertSame( array( '2026-06-10 2026-06-15' ), $n( 'since june 10th' ) );
		$this->assertSame( array( '2026-06-01 2026-06-10' ), $n( '2026-06-01 to 2026-06-10' ) );
		$this->assertSame( array( '2026-04-01 2026-06-15' ), $n( 'after march 2026' ) );
		$this->assertSame( array( '2023-01-01 2025-12-31' ), $n( '2023, 2024 and 2025' ), 'more than two: one that covers them' );
		$this->assertSame( array( '2026-04-01 2026-06-15' ), $n( 'this quarter' ) );
		$this->assertSame( array( '2026-01-01 2026-03-31' ), $n( 'last quarter' ) );
		foreach ( array( '', 'before june', 'until may', 'what may we sell', 'november 2026', 'june 31', 'invoice 2024-118', 'next month', 'who are our customers' ) as $t ) {
			$this->assertSame( array(), $n( $t ), $t );
		}
	}
}
