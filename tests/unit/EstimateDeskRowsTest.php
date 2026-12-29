<?php
/**
 * What the Document desk leaves on Estimates' own rows: the customer's approval on an estimate that already became an
 * invoice, an invoice that is in the billing system only, and the two wordings a business can set for it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
foreach ( array( 'db', 'accept-watch', 'billing', 'pack' ) as $zdz_deskrows_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_deskrows_f . '.php';
}
unset( $zdz_deskrows_f );

/** $wpdb over a real SQL engine: the statements run as they are written. */
final class DeskRowsDb {
	public $prefix = 'wp_';
	private $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->sqliteCreateFunction( 'IF', static function ( $c, $a, $b ) {
			return $c ? $a : $b;
		}, 3 );
		$this->pdo->query( 'CREATE TABLE wp_zest_estimates (id INTEGER PRIMARY KEY, status TEXT, accepted_at TEXT, accepted_by INTEGER, accepted_source TEXT, billing_doc_id TEXT, converted_invoice_id INTEGER DEFAULT 0, invoice_checked_at TEXT, billing_invoice_id TEXT DEFAULT \'\')' );
	}
	public function prepare( $sql, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		return preg_replace_callback( '/%[sd]/', function ( $m ) use ( &$a ) {
			$v = array_shift( $a );
			return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
		}, $sql );
	}
	public function query( $sql ) { return $this->pdo->query( $sql )->rowCount(); }
	public function get_var( $sql ) {
		if ( 1 === preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ) {
			$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = '" . $m[1] . "'";
		}
		$v = $this->pdo->query( $sql )->fetchColumn();
		return false === $v ? null : $v;
	}
	public function get_results( $sql, $as = null ) { return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_ASSOC ); }
	public function get_row( $sql, $as = null ) { return $this->get_results( $sql )[0] ?? null; }
	public function add( array $r ): int {
		$this->pdo->prepare( 'INSERT INTO wp_zest_estimates (' . implode( ',', array_keys( $r ) ) . ') VALUES (' . implode( ',', array_fill( 0, count( $r ), '?' ) ) . ')' )->execute( array_values( $r ) );
		return (int) $this->pdo->lastInsertId();
	}
	public function row( int $id ): array { return $this->get_row( 'SELECT * FROM wp_zest_estimates WHERE id = ' . $id ); }
}

final class EstimateDeskRowsTest extends TestCase {

	private $was;
	private $db;

	protected function setUp(): void {
		$this->was                      = $GLOBALS['wpdb'] ?? null;
		$this->db                       = new DeskRowsDb();
		$GLOBALS['wpdb']                = $this->db;
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_filters']    = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'] );
		if ( null === $this->was ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->was;
		}
	}

	private function stamp( int $id ): bool { return ZEST_Accept_Watch::stamp( $this->db->row( $id ), 'desk', 0 ); }

	public function test_an_approval_is_stamped_once(): void {
		$id = $this->db->add( array( 'status' => 'sent', 'billing_doc_id' => '501' ) );
		$this->assertTrue( $this->stamp( $id ) );
		$r = $this->db->row( $id );
		$this->assertSame( array( 'accepted', 'desk', 0 ), array( $r['status'], $r['accepted_source'], (int) $r['accepted_by'] ) );
		$this->assertNotSame( '', (string) $r['accepted_at'] );
		$this->assertFalse( $this->stamp( $id ), 'and announced once' );
	}

	public function test_an_estimate_that_became_an_invoice_stays_one_when_its_customer_approves_it(): void {
		$id = $this->db->add( array( 'status' => 'converted', 'billing_doc_id' => '501', 'billing_invoice_id' => '601' ) );
		$this->assertTrue( $this->stamp( $id ) );
		$r = $this->db->row( $id );
		$this->assertSame( 'converted', $r['status'] );
		$this->assertNotSame( '', (string) $r['accepted_at'] );
		$this->assertFalse( $this->stamp( $id ), 'once, here too' );
	}

	public function test_the_desks_approval_is_the_customers_own(): void {
		$who = static function ( string $via, int $by ): string {
			return ZEST_Accept_Watch::detail( array(), $via, $by, false, false )['who'];
		};
		$this->assertSame( array( 'customer', 'unknown', 'staff', 'staff' ), array( $who( 'desk', 0 ), $who( 'watch', 0 ), $who( 'desk', 5 ), $who( 'manual', 5 ) ) );
	}

	public function test_the_billing_system_is_told_of_it_later(): void {
		$this->assertSame( 'waiting', ZEST_Accept_Watch::detail( array(), 'desk', 0, false, false )['billing_state'] );
		$this->assertSame( 'accepted', ZEST_Accept_Watch::detail( array(), 'watch', 0, false, false )['billing_state'] );
	}

	public function test_an_invoice_that_is_only_in_the_billing_system_counts_as_invoiced(): void {
		$a = $this->db->add( array( 'status' => 'converted', 'billing_doc_id' => '501', 'billing_invoice_id' => '601', 'invoice_checked_at' => '2026-03-04 10:00:00' ) );
		$b = $this->db->add( array( 'status' => 'sent', 'billing_doc_id' => '502', 'invoice_checked_at' => '2026-03-04 10:00:00' ) );
		$c = $this->db->add( array( 'status' => 'sent', 'billing_doc_id' => '503' ) );
		$s = array_map( static function ( $x ) {
			return $x['state'];
		}, ZEST_Billing::resolve_many( array( $a, $b, $c ) ) );
		$this->assertSame( array( $a => ZEST_Billing::STATE_INVOICED, $b => ZEST_Billing::STATE_NOT_INVOICED, $c => ZEST_Billing::STATE_UNCHECKED ), $s );
	}

	/** @dataProvider wordings */
	public function test_the_desks_two_wordings_in_a_pack( string $key, $value, bool $taken ): void {
		$p = ZEST_Pack::plan( array( 'document-conventions' => array( 'estimate' => array( $key => $value ) ) ) );
		$this->assertSame( $taken ? array( $key => $value ) : array(), $p['doc'] );
		$this->assertSame( $taken ? array() : array( 'estimate.' . $key ), array_column( $p['refused'], 'path' ) );
		$this->assertSame( array(), $p['unconsumed'] );
	}

	public function test_applied_they_are_what_the_line_reads(): void {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
		}
		ZEST_Pack::apply( array( 'document-conventions' => array( 'estimate' => array( 'earlier_number_line' => '', 'client_phone_second_line' => true ) ) ) );
		$this->assertSame( array( '', true ), array( ZDZ_Doc_Conventions::get( 'estimate.earlier_number_line', 'x' ), ZDZ_Doc_Conventions::get( 'estimate.client_phone_second_line', false ) ) );
		ZDZ_Doc_Conventions::flush();
	}

	public static function wordings(): array {
		return array(
			array( 'earlier_number_line', 'Was no. {number}', true ), array( 'earlier_number_line', '', true ), array( 'earlier_number_line', "two\nlines", false ), array( 'earlier_number_line', true, false ), array( 'earlier_number_line', str_repeat( 'x', 301 ), false ),
			array( 'client_phone_second_line', true, true ), array( 'client_phone_second_line', false, true ), array( 'client_phone_second_line', 'yes', false ), array( 'client_phone_second_line', 1, false ),
		);
	}
}
