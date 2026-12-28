<?php
/**
 * The lead shortlist from the site's own copy of the billing system (verb ledger.lead_customers, ZANA_Lead_Shortlist):
 *
 *   - what it reads, with its real query on a real database: paid, nothing owing, deleted out, archived in, both ends of
 *     the lookback; a failed read is a reason, never an empty list;
 *   - places: a town by its whole name first, then loosely and saying so; a postal code in the shape the copy's own codes
 *     have, of any country; what cannot be read is named, never dropped;
 *   - never fewer than the live search: only the minimum is applied, a customer the copy cannot place comes back apart,
 *     invoices changed lately come back by id;
 *   - who and when: refusals, the reasons it steps aside, and the registry's descriptor.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-capabilities.php';
require_once ZANA_DIR . 'includes/class-zana-copy-first.php';
require_once ZANA_DIR . 'includes/class-zana-lead-shortlist.php';

/** The ledger's invoice table in a real (in-memory) database. */
final class ZDZ_Test_Shortlist_DB {
	public $prefix     = 'wp_';
	public $last_error = '';
	public $queries    = array();
	public $fail       = '';
	private $pdo;
	private $next = 0;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->query( 'CREATE TABLE wp_zana_ledger_invoices (invoice_id INTEGER, customer_id INTEGER, city TEXT, zip TEXT, inv_date TEXT, amount REAL, status INTEGER, vis_state INTEGER, outstanding REAL, fb_updated TEXT)' );
	}

	public function prepare( $sql, ...$args ) {
		$i = 0;
		return (string) preg_replace_callback( '/%[sdf]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : ( '%f' === $m[0] ? sprintf( '%F', $v ) : $this->pdo->quote( (string) $v ) );
		}, $sql );
	}

	public function get_results( $sql, $out = null ) {
		$this->queries[]  = $sql;
		$this->last_error = '' !== $this->fail && false !== strpos( $sql, $this->fail ) ? 'made-up database error' : '';
		return '' === $this->last_error ? $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ) : null;
	}

	/** One invoice; more: status, vis (vis_state), owing, updated. */
	public function add( int $customer, string $city, string $zip, string $date, float $amount, array $more = array() ): int {
		$this->pdo->prepare( 'INSERT INTO wp_zana_ledger_invoices VALUES (?,?,?,?,?,?,?,?,?,?)' )->execute( array( ++$this->next, $customer, $city, $zip, $date, $amount,
			$more['status'] ?? 4, $more['vis'] ?? 0, $more['owing'] ?? 0.0, $more['updated'] ?? '2025-01-01 00:00:00' ) );
		return $this->next;
	}
}

final class LeadShortlistTest extends TestCase {

	const NOW  = 1781535600; // 2026-06-15 15:00:00 UTC
	const FROM = '2024-06-15';

	private $db;
	private $wpdb;

	protected function setUp(): void {
		if ( ! extension_loaded( 'pdo_sqlite' ) ) {
			$this->markTestSkipped( 'No in-memory database here.' );
		}
		zdz_test_ldg_reset();
		$this->wpdb      = $GLOBALS['wpdb'] ?? null;
		$this->db        = new ZDZ_Test_Shortlist_DB();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['zdz_test_filters'] = array();
		ZANA_Lead_Shortlist::$now      = self::NOW;
		ZANA_Lead_Shortlist::$perm     = function () { return zdz_test_ldg_ctx( 'owner' ); };
		ZANA_Lead_Shortlist::$coverage = self::cov();
	}

	protected function tearDown(): void {
		foreach ( array( 'now', 'perm', 'coverage', 'rows', 'recent' ) as $k ) {
			ZANA_Lead_Shortlist::$$k = null;
		}
		zdz_test_ldg_reset();
		ZANA_Ledger_Access::$context = null;
		ZANA_Ledger::$fb             = null;
		ZANA_Ledger::$ns             = null;
		$GLOBALS['zdz_test_filters'] = array();
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['wpdb']             = $this->wpdb;
	}

	private static function cov( array $more = array() ): array {
		return array( 'invoices' => $more + array( 'rows' => 900, 'complete' => true, 'loaded_from' => 2020, 'caught_up_at' => '2026-06-15 14:40:00', 'last_error' => false, 'relabelling' => false ) );
	}

	private function ask( array $args, string $who = '' ): array {
		if ( '' !== $who ) {
			ZANA_Lead_Shortlist::$perm = function () use ( $who ) { return zdz_test_ldg_ctx( $who ); };
		}
		return ZANA_Lead_Shortlist::from_capability( $args + array( 'user_id' => 7, 'tier' => 'admin', 'is_kiosk' => false, 'date_min' => self::FROM ) );
	}

	/** Customers of every kind the rule has to tell apart. */
	private function customers(): void {
		$a = array( $this->db, 'add' );
		$a( 101, 'Riverton', '10001', '2025-03-01', 3000 );
		$a( 102, 'Upper Riverton', '10009', '2025-03-01', 3000 );          // a longer name that ends the same
		$a( 103, '', '10001', '2025-04-01', 2500 );                        // no town on it
		$a( 104, 'Riverton', '10002', '2021-06-01', 4000 );                // before the lookback only
		$a( 105, 'Riverton', '10002', '2025-05-01', 5000, array( 'status' => 2 ) );                     // sent, not paid
		$a( 106, 'Riverton', '10003', '2025-01-10', 1000 );                // spend over two towns
		$a( 106, 'Midvale', '10020', '2025-02-10', 1500 );
		$a( 107, 'Riverton', '10001', '2025-06-01', 9000 );                // over a maximum
		$a( 108, 'Riverton', '10001', '2025-06-01', 3000, array( 'vis' => 1 ) );                        // deleted
		$a( 109, 'Riverton', '10001', '2025-06-01', 3000, array( 'vis' => 2 ) );                        // archived
		$a( 110, 'Riverton, XY 10002', '10002-1234', '2025-07-01', 2200 ); // written another way
		$a( 111, 'riverton', '', '2025-07-01', 2100 );                     // no code on it
		$a( 112, 'Riverton', '10001', '2025-08-01', 0 );                   // paid, for nothing
		$a( 113, 'Riverton', '10001', self::FROM, 2000 );                  // on the first day
		$a( 114, 'Riverton', '10001', '2024-06-14', 2000 );                // the day before
		$a( 0, 'Riverton', '10001', '2025-01-01', 3000 );                  // no customer
		$a( 116, 'Riverton', '10001', '2025-09-01', 1200 );                // under the minimum here, over it in all years
		$a( 116, 'Riverton', '10001', '2021-09-01', 1300 );
		$a( 117, '', '', '2025-10-01', 3000 );                             // no place at all
		$a( 121, 'Riverton', '10001', '2025-10-01', 3000, array( 'owing' => 50.0 ) );                   // "paid" and still owing
		$a( 123, 'Northtown', '10030', '2025-11-01', 2400 );               // one invoice placed, one not
		$a( 123, '', '', '2025-11-02', 300 );
		$a( 130, 'Lake Sample', '10040', '2025-10-01', 2600 );
		$a( 131, 'Lake Peñón', '10041', '2025-10-01', 2700 );
	}

	/* ─────────────────────────── the read ─────────────────────────── */

	public function test_it_reads_what_the_live_search_reads(): void {
		$this->customers();
		$r = $this->ask( array( 'places' => 'Riverton' ) );
		$this->assertTrue( $r['used'], json_encode( $r ) );
		$this->assertSame( array( 101, 106, 107, 109, 110, 111, 112, 113, 116 ), $r['customer_ids'],
			'paid with nothing owing, on or after the first day; the archived one in; never the deleted, unpaid, half-paid or earlier ones, nor the longer name' );
		$this->assertSame( 9, $r['matched'] );
		$this->assertSame( 11, $r['all_years'], 'two more bought before the lookback' );
		$this->assertCount( 2, $this->db->queries );
		$this->assertStringContainsString( "status IN ( 4, 5 ) AND outstanding <= 0.010000 AND customer_id > 0", $this->db->queries[0] );
		$this->assertDoesNotMatchRegularExpression( '/name|amount|\$/', implode( ' ', array_keys( $r ) ), 'no name and no money in the answer' );
	}

	public function test_an_invoice_collected_from_a_saved_card_is_paid(): void {
		$this->db->add( 140, 'Riverton', '10001', '2025-10-01', 800 );
		$this->db->add( 141, 'Riverton', '10001', '2025-10-01', 800, array( 'status' => 5 ) );
		$this->db->add( 142, 'Riverton', '10001', '2025-10-01', 800, array( 'status' => 8, 'owing' => 1.0 ) );   // paid in part
		$this->assertSame( array( 140, 141 ), $this->ask( array( 'places' => 'Riverton', 'spend_min' => 500 ) )['customer_ids'] );
	}

	public function test_only_the_minimum_is_applied(): void {
		$this->customers();
		$r = $this->ask( array( 'places' => array( 'Riverton' ), 'spend_min' => '2,000', 'spend_max' => 5000 ) );
		$this->assertSame( array( 101, 106, 107, 109, 110, 111, 113 ), $r['customer_ids'], 'spend counts every town, the minimum itself is in, and the $9,000 one stays: the caller applies the maximum' );
		$this->assertSame( 10, $r['all_years'] );
		$this->assertSame( array( 2000.0, false ), array( $r['spend_min'], $r['spend_max_applied'] ) );
		$r = $this->ask( array( 'spend_min' => 2600 ) );
		$this->assertSame( array( 101, 102, 107, 109, 117, 123, 130, 131 ), $r['customer_ids'], 'no place asked for: any town, or none' );
		$this->assertSame( array(), $r['unplaced_ids'] );
	}

	public function test_a_customer_the_copy_cannot_place_comes_back_apart(): void {
		$this->customers();
		$r = $this->ask( array( 'places' => 'Riverton' ) );
		$this->assertSame( array( array( 103, 117, 123 ), array(), array( 103, 117, 123 ) ), array( $r['unplaced_town_ids'], $r['unplaced_zip_ids'], $r['unplaced_ids'] ) );
		$this->assertSame( array(), array_intersect( $r['unplaced_ids'], $r['customer_ids'] ) );
		$r = $this->ask( array( 'places' => 'Riverton', 'spend_min' => 2600 ) );
		$this->assertSame( array( 117, 123 ), $r['unplaced_town_ids'], 'under the minimum: not a question of place' );
		$r = $this->ask( array( 'places' => '10001' ) );
		$this->assertSame( array( 101, 103, 107, 109, 112, 113, 116 ), $r['customer_ids'], 'a code finds the job with no town' );
		$this->assertSame( array( array(), array( 111, 117, 123 ) ), array( $r['unplaced_town_ids'], $r['unplaced_zip_ids'] ), 'a town alone does not judge a code' );
	}

	public function test_a_failed_read_is_a_reason_never_an_empty_list(): void {
		$this->customers();
		$this->db->fail = 'GROUP BY';
		$r = $this->ask( array( 'places' => 'Riverton' ) );
		$this->assertSame( array( true, false, 'read failed' ), array( $r['success'], $r['used'], $r['reason'] ) );
		$this->assertArrayNotHasKey( 'customer_ids', $r );
		$this->db->fail = 'fb_updated';
		$this->assertSame( 'read failed', $this->ask( array( 'places' => 'Riverton' ) )['reason'], 'what changed lately is part of the answer' );
	}

	/* ─────────────────────────── towns ─────────────────────────── */

	public function test_a_town_is_its_whole_name_first_and_a_looser_reading_says_so(): void {
		$this->customers();
		$r = $this->ask( array( 'places' => 'riverton XY' ) );
		$this->assertSame( array( 'riverton XY' => 1 ), $r['steps'] );
		$this->assertSame( array( array(), array( 'riverton XY' => array( 'Upper Riverton' ) ) ), array( $r['read_as'], $r['left_out'] ), 'it names the longer one it left out' );
		$r = $this->ask( array( 'places' => 'Lake' ) );
		$this->assertSame( array( 130, 131 ), $r['customer_ids'] );
		$this->assertSame( array( array( 'Lake' => 2 ), array( 'Lake' => array( 'Lake Peñón', 'Lake Sample' ) ) ), array( $r['steps'], $r['read_as'] ), 'no town of that name: the ones that start with it as a word' );
		$r = $this->ask( array( 'places' => 'dval' ) );
		$this->assertSame( array( array( 106 ), array( 'dval' => 3 ), array( 'dval' => array( 'Midvale' ) ) ), array( $r['customer_ids'], $r['steps'], $r['read_as'] ), 'else the ones that contain it' );
		$r = $this->ask( array( 'places' => 'LAKE PENON' ) );
		$this->assertSame( array( array( 131 ), 1 ), array( $r['customer_ids'], $r['steps']['LAKE PENON'] ), 'accents and capitals set aside' );
		$r = $this->ask( array( 'places' => array( 'Nowhere', 'Midvale' ) ) );
		$this->assertSame( array( array( 'Nowhere' ), 0, array( 106 ) ), array( $r['places_unknown'], $r['steps']['Nowhere'], $r['customer_ids'] ) );
	}

	public function test_punctuation_never_keeps_two_spellings_of_a_town_apart(): void {
		$k = function ( $s ) { return ZANA_Lead_Shortlist::town_key( $s ); };
		$this->assertSame( $k( 'St. Sample-on-Lake' ), $k( 'st sample on lake' ) );
		$this->assertSame( $k( "Port d'Example" ), $k( "Port d\u{2019}Example" ) );
		$this->assertSame( '', $k( '  ' ) );
	}

	/* ─────────────────────────── postal codes ─────────────────────────── */

	public function test_the_places_asked_for_are_read_as_written(): void {
		$us = array( '99999' => 40 );
		$p  = ZANA_Lead_Shortlist::places( ZANA_Lead_Shortlist::terms( ' Riverton , 10001,, 10001-2222,Riverton , Lake Sample' ), $us );
		$this->assertSame( array( 'town:riverton', 'zip:10001', 'town:lake sample' ), array_map( function ( $x ) { return $x['kind'] . ':' . $x['key']; }, $p['places'] ) );
		$this->assertSame( array(), $p['unread'] );
		$p = ZANA_Lead_Shortlist::places( ZANA_Lead_Shortlist::terms( array( 10001, '1000', '10001 Riverton', '10001x', 'Midvale', array( 'x' ), null ) ), $us );
		$this->assertSame( array( '10001', 'Midvale' ), array_column( $p['places'], 'label' ), 'a code given as a number is a code' );
		$this->assertSame( array( '1000', '10001 Riverton', '10001x' ), $p['unread'], 'named, never dropped' );
		$many = ZANA_Lead_Shortlist::places( ZANA_Lead_Shortlist::terms( range( 10000, 10119 ) ), $us );
		$this->assertSame( array( 100, 20 ), array( count( $many['places'] ), count( $many['unread'] ) ) );
		$this->assertSame( array(), ZANA_Lead_Shortlist::terms( new stdClass() ) );
	}

	public function test_a_code_is_one_in_the_shape_the_copys_own_codes_have(): void {
		$rows = array();
		foreach ( array( 'AB1 2CD', 'AB1 2CE', 'AB12 3CD', 'EF4 5GH' ) as $i => $z ) {
			$rows[] = array( 'customer_id' => 201 + $i, 'city' => 'Northtown', 'zip' => $z, 'amt_all' => 10, 'amt_win' => 10, 'n_win' => 1 );
		}
		ZANA_Lead_Shortlist::$rows   = function () use ( $rows ) { return $rows; };
		ZANA_Lead_Shortlist::$recent = function () { return array(); };
		$this->assertSame( array( 201 ), $this->ask( array( 'places' => 'ab1 2cd' ) )['customer_ids'] );
		$this->assertSame( array( 201 ), $this->ask( array( 'places' => 'AB12CD' ) )['customer_ids'], 'with or without its space' );
		$this->assertSame( array( 201, 202 ), $this->ask( array( 'places' => 'AB1' ) )['customer_ids'], 'the part in front of the space is every code that has it' );
		$this->assertSame( array( 203 ), $this->ask( array( 'places' => 'AB12' ) )['customer_ids'], 'and never a longer one' );
		$r = $this->ask( array( 'places' => array( '12345', 'Northtown' ) ) );
		$this->assertSame( array( false, 'places not read', array( '12345' ) ), array( $r['used'], $r['reason'], $r['places_unread'] ), 'no code here is written so' );
		$this->assertSame( array( '1234AB', '1234' ), ZANA_Lead_Shortlist::code_of( '1234 ab' ) );
		$this->assertSame( array( '12345', '' ), ZANA_Lead_Shortlist::code_of( '12345-6789' ) );
		$this->assertSame( array( '00950', '00' ), ZANA_Lead_Shortlist::code_of( '00-950' ) );
		foreach ( array( '', 'Northtown', '12345 Northtown', 'A', '1' ) as $x ) {
			$this->assertSame( array( '', '' ), ZANA_Lead_Shortlist::code_of( $x ), $x );
		}
	}

	public function test_a_mistyped_code_in_the_copy_is_no_shape_and_places_nobody(): void {
		$rows = array( array( 'customer_id' => 300, 'city' => 'Midvale', 'zip' => '1000', 'amt_all' => 10, 'amt_win' => 10, 'n_win' => 1 ) );
		for ( $i = 1; $i <= 60; $i++ ) {
			$rows[] = array( 'customer_id' => 300 + $i, 'city' => 'Northtown', 'zip' => '10001', 'amt_all' => 10, 'amt_win' => 10, 'n_win' => 1 );
		}
		ZANA_Lead_Shortlist::$rows   = function () use ( $rows ) { return $rows; };
		ZANA_Lead_Shortlist::$recent = function () { return array(); };
		$this->assertSame( array( '1000' ), $this->ask( array( 'places' => '1000' ) )['places_unread'] );
		$r = $this->ask( array( 'places' => '10001' ) );
		$this->assertCount( 60, $r['customer_ids'] );
		$this->assertSame( array( 300 ), $r['unplaced_zip_ids'], 'the caller checks that one by billing address' );
	}

	/* ─────────────────────────── what changed lately ─────────────────────────── */

	public function test_invoices_changed_lately_come_back_by_id_and_time(): void {
		$this->db->add( 101, 'Riverton', '10001', '2025-03-01', 3000 );
		$id = $this->db->add( 102, 'Riverton', '10001', '2026-06-14', 900, array( 'updated' => '2026-06-14 08:00:00' ) );
		$at = $this->db->add( 103, 'Riverton', '10001', '2026-06-13', 900, array( 'updated' => '2026-06-13 14:40:00' ) );
		$r  = $this->ask( array( 'places' => 'Riverton' ) );
		$this->assertSame( '2026-06-13 14:40:00', $r['recent_cut'], 'two days before the copy caught up' );
		$this->assertSame( array( $id => '2026-06-14 08:00:00', $at => '2026-06-13 14:40:00' ), $r['recent'] );
		$this->assertFalse( $r['recent_capped'] );
		$this->assertSame( array( '2026-06-15 14:40:00', "From the site's hourly copy of the billing system, complete up to 2:40 pm UTC." ), array( $r['as_of'], $r['source_line'] ) );
		ZANA_Lead_Shortlist::$recent = function () { return array_fill( 1, 3001, '2026-06-14 08:00:00' ); };
		$r = $this->ask( array( 'places' => 'Riverton' ) );
		$this->assertSame( array( true, array() ), array( $r['recent_capped'], $r['recent'] ), 'too many to list: every one counts as changed' );
	}

	/* ─────────────────────────── who, and when it steps aside ─────────────────────────── */

	public function test_refusals(): void {
		foreach ( array( 'nobody' => 'signed_out', 'kiosk' => 'kiosk', 'tech' => 'tier', 'demo' => 'demo' ) as $who => $why ) {
			$r = $this->ask( array( 'places' => 'Riverton', 'user_id' => 'nobody' === $who ? 0 : 7 ), $who );
			$this->assertSame( array( false, true, $why ), array( $r['success'], $r['denied'], $r['reason'] ), $who );
			$this->assertNotSame( '', $r['message'] );
		}
		$r = $this->ask( array( 'places' => 'Riverton', 'is_kiosk' => true ), 'owner' );
		$this->assertSame( 'kiosk', $r['reason'], 'the registry says it is the shared device' );
		$this->assertSame( array(), $this->db->queries, 'nothing is read for any of them' );
	}

	public function test_a_salesperson_is_told_to_search_live_and_costs_no_read(): void {
		$r = $this->ask( array( 'places' => 'Riverton' ), 'sales' );
		$this->assertSame( array( true, false, 'viewer' ), array( $r['success'], $r['used'], $r['reason'] ) );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_every_reason_it_steps_aside(): void {
		$this->customers();
		$reason = function ( array $args, array $cov = array() ) {
			ZANA_Lead_Shortlist::$coverage = self::cov( $cov );
			$r = $this->ask( $args );
			$this->assertFalse( $r['used'] );
			$this->assertArrayNotHasKey( 'customer_ids', $r );
			return $r['reason'];
		};
		$p = array( 'places' => 'Riverton' );
		$this->assertSame( 'nothing to narrow', $reason( array( 'spend_max' => 5000 ) ) );
		$this->assertSame( 'places not read', $reason( array( 'places' => '1000, Riverton' ) ) );
		$this->assertSame( 'not complete', $reason( $p, array( 'complete' => false ) ) );
		$this->assertSame( 'not fresh', $reason( $p, array( 'caught_up_at' => '2026-06-15 11:00:00' ) ) );
		$this->assertSame( 'not fresh', $reason( $p, array( 'relabelling' => true ) ), 'towns under two rule sets' );
		$this->assertSame( 'recent window', $reason( array( 'date_min' => '2026-06-12' ) + $p ) );
		ZANA_Ledger_Rules::$override = array( 'history_from_year' => 2020 );
		ZANA_Ledger_Rules::flush();
		$this->assertSame( 'before the copy', $reason( array( 'date_min' => '2019-01-01' ) + $p ) );
		$GLOBALS['zdz_test_options']['zana_copy_first'] = 'off';
		$this->assertSame( 'off', $reason( $p ) );
		unset( $GLOBALS['zdz_test_options']['zana_copy_first'] );
		ZANA_Lead_Shortlist::$rows = function () {
			return array_map( function ( $i ) { return array( 'customer_id' => $i, 'city' => 'Riverton', 'zip' => '10001', 'amt_all' => 1, 'amt_win' => 1, 'n_win' => 1 ); }, range( 1, 5001 ) );
		};
		$this->assertSame( 'too many matches', $reason( $p ) );
	}

	public function test_what_it_cannot_make_sense_of_is_an_error_before_any_read(): void {
		foreach ( array( '', 'soon', '2025-02-30', "2025-01-01' OR 1=1", array( '2025-01-01' ) ) as $d ) {
			$r = $this->ask( array( 'places' => 'Riverton', 'date_min' => $d ) );
			$this->assertFalse( $r['success'] );
			$this->assertArrayHasKey( 'error', $r );
		}
		$this->assertArrayHasKey( 'error', $this->ask( array( 'places' => ' , ', 'spend_min' => '-5', 'spend_max' => 'lots' ) ), 'nothing to match' );
		$this->assertSame( array(), $this->db->queries );
	}

	public function test_the_registry_offers_it_to_staff_and_never_the_shared_device(): void {
		$c = ZANA_Lead_Shortlist::register( null )[ ZANA_Lead_Shortlist::VERB ];
		$this->assertTrue( is_callable( $c['callable'] ) );
		$this->assertSame( array( 'staff', false, false, false, false ), array( $c['descriptor']['min_tier'], $c['descriptor']['kiosk'], $c['descriptor']['kiosk_bounded'], $c['descriptor']['side_effect'], $c['descriptor']['needs_app'] ) );
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities']   = array( 'ZANA_Lead_Shortlist', 'register' );
		$GLOBALS['zdz_test_filters']['zdz_capability_annotations'] = array( 'ZANA_Lead_Shortlist', 'annotate' );
		ZDZ_Capabilities::flush();
		$row = ZDZ_Capabilities::get( 'ledger.lead_customers' );
		$this->assertSame( array( 'staff', false, false, false ), array( $row['tier'], (bool) $row['kiosk'], (bool) $row['side_effect'], (bool) $row['needs_app'] ) );
		unset( $GLOBALS['zdz_test_filters']['zdz_register_capabilities'], $GLOBALS['zdz_test_filters']['zdz_capability_annotations'] );
		ZDZ_Capabilities::flush();
	}
}
