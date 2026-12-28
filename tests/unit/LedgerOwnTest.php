<?php
/**
 * ZANA_Ledger_Own: a document this site changed in the billing system is read again by its id, because the billing system does not
 * move its "updated" time for it. The ledger, and whoever hears its pages, then has the document as it is now.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
require_once __DIR__ . '/ledger-test-doubles.php';
require_once ZANA_DIR . 'includes/class-zana-ledger-own.php';

if ( ! function_exists( 'wp_rand' ) ) {
	function wp_rand( $a = 0, $b = 0 ) { return random_int( (int) $a, (int) $b ); }
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}

/** The options table alone. */
final class ZDZ_Test_LdgOwn_DB {
	public $prefix     = 'wp_';
	public $options    = 'wp_options';
	public $last_error = '';
	public $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		$this->pdo->query( 'CREATE TABLE wp_options ( option_name TEXT UNIQUE, option_value TEXT, autoload TEXT )' );
	}
	public function esc_like( $s ) { return addcslashes( (string) $s, '_%\\' ); }
	public function prepare( $sql, ...$args ) {
		$i = 0;
		return preg_replace_callback( '/%[ds]/', function ( $m ) use ( &$i, $args ) {
			$v = $args[ $i++ ];
			return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
		}, $sql );
	}
	private static function dialect( string $sql ): string {
		$sql = str_replace( 'ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)', 'ON CONFLICT(option_name) DO UPDATE SET option_value = excluded.option_value', $sql );
		return (string) preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
	}
	public function query( $sql ) { return $this->pdo->query( self::dialect( $sql ) )->rowCount(); }
	public function get_results( $sql, $out = null ) { return $this->pdo->query( self::dialect( $sql ) )->fetchAll( PDO::FETCH_ASSOC ); }
}

final class LedgerOwnTest extends TestCase {

	private $db_was;
	private $fb;

	protected function setUp(): void {
		zdz_test_ldg_reset();
		$this->db_was    = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new ZDZ_Test_LdgOwn_DB();
		// the billing system, asked for one document
		$this->fb = new class() {
			public $docs  = array();
			public $asked = array();
			public $down  = false;
			public function document( string $kind, string $id, int $timeout = 15 ): array {
				$this->asked[] = $kind . ':' . $id;
				$d             = $this->docs[ $kind . ':' . $id ] ?? null;
				return array( 'state' => $this->down ? 'failed' : ( null === $d ? 'none' : 'found' ), 'doc' => (array) $d, 'code' => 200 );
			}
		};
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->db_was;
		zdz_test_ldg_reset();
	}

	private static function doc( int $id, string $total ): array {
		return array( 'invoiceid' => $id, 'invoice_number' => '1', 'customerid' => 7, 'organization' => 'Example Co', 'create_date' => '2026-05-01', 'amount' => array( 'amount' => $total ), 'outstanding' => array( 'amount' => '0.00' ), 'v3_status' => 'paid', 'status' => 4, 'vis_state' => 0, 'updated' => '2026-05-01 10:00:00', 'lines' => array() );
	}
	private static function changed( string $kind, int $id, int $code = 200 ): void {
		ZANA_Ledger_Own::heard( array( 'response' => array( 'code' => $code ), 'body' => json_encode( array( 'response' => array( 'result' => array( $kind => array( $kind . 'id' => $id ) ) ) ) ) ), 'response', 'Requests', array( 'method' => 'PUT', 'body' => '{}' ), 'https://api.freshbooks.com/accounting/account/ex/' . $kind . 's/' . $kind . 's/' . $id );
	}
	private function read( int $most = 99 ): int {
		return ZANA_Ledger_Own::read( $this->fb, static function () use ( &$most ) { return $most-- > 0; }, array(), 10 );
	}

	public function test_a_change_made_here_reaches_the_ledger_though_its_time_did_not_move(): void {
		ZANA_Ledger::$store->rows['invoices'][9001] = array( 'invoice_id' => 9001, 'amount' => 100.0 );
		$this->fb->docs['invoice:9001']             = self::doc( 9001, '250.00' );
		self::changed( 'invoice', 9001 );
		self::changed( 'invoice', 9001 );
		self::changed( 'invoice', 9002, 422 );   // refused: nothing was changed
		$this->assertSame( array( '9001' ), array_column( ZANA_Ledger_Own::noted(), 'id' ), 'noted once, and nothing was asked while the save waited' );
		$this->assertSame( array(), $this->fb->asked );
		$this->assertSame( 1, $this->read() );
		$this->assertSame( 250.0, (float) ZANA_Ledger::$store->rows['invoices'][9001]['amount'] );
		$this->assertSame( array(), ZANA_Ledger_Own::noted() );
		$this->assertSame( 0, $this->read(), 'and no more' );
	}

	public function test_a_read_that_fails_keeps_the_note_and_ends_the_pass(): void {
		self::changed( 'invoice', 9001 );
		self::changed( 'estimate', 501 );
		$this->fb->down = true;
		$this->assertSame( array( 0, 1, 2 ), array( $this->read(), count( $this->fb->asked ), count( ZANA_Ledger_Own::noted() ) ) );
		$this->assertSame( 0, $this->read( 0 ), 'no time left: nothing is asked' );
		$this->assertCount( 1, $this->fb->asked );
		$GLOBALS['wpdb']->query( "UPDATE wp_options SET option_value = '1000.5' WHERE option_name = '_zana_own_invoice_9001'" );
		$this->read();
		$this->assertSame( array( '501' ), array_column( ZANA_Ledger_Own::noted(), 'id' ), 'one that could not be read for days is let go' );
		$this->fb->down = false;
		$this->assertSame( 0, $this->read(), 'gone there: the pass over the deleted ones says so' );
		$this->assertSame( array(), ZANA_Ledger_Own::noted() );
	}

	/** One that never answers holds up none of the others, and is let go in the end, counted from its change. */
	public function test_one_that_never_answers_holds_up_no_other(): void {
		$bad = new class( $this->fb ) {
			private $fb;
			public function __construct( $fb ) { $this->fb = $fb; }
			public function document( string $kind, string $id, int $timeout = 15 ): array {
				return '9001' === $id ? array( 'state' => 'failed', 'doc' => array(), 'code' => 0 ) : $this->fb->document( $kind, $id, $timeout );
			}
		};
		self::changed( 'invoice', 9001 );
		$first = time() - 3600;
		foreach ( array( 9002, 9003 ) as $id ) {
			$this->fb->docs[ 'invoice:' . $id ] = self::doc( $id, '250.00' );
			self::changed( 'invoice', $id );
		}
		$GLOBALS['wpdb']->query( "UPDATE wp_options SET option_value = CASE WHEN option_name = '_zana_own_invoice_9001' THEN '{$first}.5' ELSE '" . ( time() - 60 ) . ".5' END" );   // it is the oldest note
		$all = static function () { return true; };
		$this->assertSame( 0, ZANA_Ledger_Own::read( $bad, $all, array(), 10 ), 'that one is tried first' );
		$this->assertSame( 2, ZANA_Ledger_Own::read( $bad, $all, array(), 10 ), 'then the others' );
		$left = ZANA_Ledger_Own::noted();
		$this->assertSame( array( array( '9001', $first ) ), array_map( static function ( $n ) { return array( $n['id'], $n['at'] ); }, $left ), 'it stays, and still says when it was changed' );
		$GLOBALS['wpdb']->query( "UPDATE wp_options SET option_value = '" . time() . '.123456.' . ( time() - ZANA_Ledger_Own::KEEP_S - 5 ) . "'" );
		ZANA_Ledger_Own::read( $bad, $all, array(), 10 );
		$this->assertSame( array(), ZANA_Ledger_Own::noted(), 'three days after its change it is let go' );
	}

	public function test_changed_again_while_it_is_read_it_is_read_again(): void {
		$this->fb->docs['invoice:9001'] = self::doc( 9001, '250.00' );
		self::changed( 'invoice', 9001 );
		$note = ZANA_Ledger_Own::noted()[0];
		$more = true;
		ZANA_Ledger_Own::read( $this->fb, static function () use ( &$more ) {   // asked just before the read
			if ( $more ) {
				self::changed( 'invoice', 9001 );
			}
			$was  = $more;
			$more = false;
			return $was;
		}, array(), 10 );
		$this->assertCount( 1, ZANA_Ledger_Own::noted(), 'the newer note stays' );
		$this->assertNotSame( $note['value'], ZANA_Ledger_Own::noted()[0]['value'] );
	}

	/** A copy of the site changes nothing for the live one, and a broken table stops no save. */
	public function test_it_never_stops_a_save(): void {
		$GLOBALS['wpdb']->pdo->query( 'DROP TABLE wp_options' );
		self::changed( 'invoice', 9001 );
		$this->addToAssertionCount( 1 );
	}
}
