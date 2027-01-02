<?php
/**
 * Codes that still stand in older words (ZDZ_Sealed_Scan): counted without a change, sealed once each with the record they
 * belong to, a row changed meanwhile left alone, and no code anywhere in what comes back.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $k, $v, $autoload = null ) { $GLOBALS['zdz_test_options'][ $k ] = $v; return true; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed-scan.php';

/** Two tables in memory, answering exactly the statements the scan writes. */
final class SealedScanDb {
	public $prefix = 'wp_';
	public $last_error = '';
	public $insert_id = 0;
	public $t = array();
	public $vault = array();
	public $meanwhile = 0; // this row is changed by somebody between the reading and the writing
	public function prepare( $sql, ...$a ) {
		$a = 1 === count( $a ) && is_array( $a[0] ) ? $a[0] : $a;
		return array( $sql, array_values( $a ) );
	}
	public function get_charset_collate() { return ''; }
	public function insert( $t, $row ) { $this->vault[] = array( $row['scope_type'], $row['scope_id'], $row['kind'] ); return $this->insert_id = count( $this->vault ); }
	public function get_var( $q ) { return isset( $this->t[ $q[1][0] ] ) ? $q[1][0] : null; }
	public function get_results( $q ) {
		preg_match( '/FROM `(\w+)`/', $q[0], $m );
		return array_slice( array_values( array_filter( $this->t[ $m[1] ], static function ( $r ) use ( $q ) { return $r['id'] > $q[1][0]; } ) ), 0, $q[1][1] );
	}
	public function query( $q ) {
		preg_match( '/UPDATE `(\w+)` SET (.*) WHERE `id` = %d/', $q[0], $m );
		preg_match_all( '/`(\w+)` = %s/', $m[2], $c );
		$n   = count( $c[1] );
		$new = array_slice( $q[1], 0, $n );
		$id  = $q[1][ $n ];
		$was = array_slice( $q[1], $n + 1 );
		foreach ( $this->t[ $m[1] ] as &$r ) {
			if ( $id !== (int) $r['id'] ) {
				continue;
			}
			if ( $id === $this->meanwhile ) {
				$r[ $c[1][0] ] .= ' changed';
			}
			foreach ( $c[1] as $i => $col ) {
				if ( $was[ $i ] !== $r[ $col ] ) {
					return 0;
				}
			}
			foreach ( $c[1] as $i => $col ) {
				$r[ $col ] = $new[ $i ];
			}
			return 1;
		}
		return 0;
	}
}

final class SealedScanTest extends TestCase {

	private $db;
	private $was;

	protected function setUp(): void {
		global $wpdb;
		$this->was = $wpdb;
		$this->db  = $wpdb = new SealedScanDb();
		$this->db->t['wp_jobs'] = array(
			array( 'id' => 1, 'access' => 'Gate code 4821, side door', 'notes' => 'gate code 4821 again' ),
			array( 'id' => 2, 'access' => 'Door 36 wide', 'notes' => 'no code here' ),
			array( 'id' => 5, 'access' => 'lockbox code 7719', 'notes' => '' ),
		);
		$GLOBALS['zdz_test_options'] = array( ZDZ_Sealed::SCHEMA_OPT => ZDZ_Sealed::SCHEMA );
		$GLOBALS['zdz_test_filters']['zdz_sealed_scan_sources'] = static function () {
			return array(
				'jobs' => array( 'app' => 'Jobs', 'table' => 'wp_jobs', 'cols' => array( 'access' => 'text', 'notes' => 'text' ), 'scope' => static function ( $r ) { return array( 'job', (string) $r['id'] ); } ),
				'gone' => array( 'app' => 'Other', 'table' => 'wp_not_here', 'cols' => array( 'body' => 'text' ) ),
			);
		};
	}

	protected function tearDown(): void {
		global $wpdb;
		$wpdb = $this->was;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters']['zdz_sealed_scan_sources'] );
	}

	public function test_a_phone_number_beside_a_gate_is_no_code(): void {
		foreach ( array( 'Fix the gate 701 555 0133', 'fix the gate 701-555-0133', 'gate, (701) 555-0133', 'gate 7015550133', 'back gate +1 701 555 0133' ) as $s ) {
			$this->assertSame( $s, ZDZ_Sealed::cut( $s ), $s );
		}
		foreach ( array( 'gate 4821', 'gate code 4821, call 701 555 0133', 'gate 4821 701 555 0133', 'Gate code 701 555 0133', 'enter 701 555 0133 at the gate', 'Gate: 7015550133', 'gate 701 555' ) as $s ) {
			$this->assertStringContainsString( '[gate code sealed]', ZDZ_Sealed::cut( $s ), $s );
		}
		$this->assertStringEndsWith( '701 555 0133', ZDZ_Sealed::cut( 'gate 4821 701 555 0133' ) );
	}

	public function test_counting_changes_nothing(): void {
		$before = $this->db->t;
		$s      = ZDZ_Sealed_Scan::press( false );
		$this->assertSame( $before, $this->db->t );
		$this->assertTrue( $s['finished'] );
		$this->assertSame( array( 'jobs' ), array_keys( $s['src'] ), 'only what has its table here' );
		$this->assertSame( array( 2, 2 ), array( $s['src']['jobs']['rows'], $s['src']['jobs']['codes'] ), 'the same code twice in one record is one; a door\'s size is none' );
		$this->assertStringNotContainsString( '4821', (string) json_encode( $GLOBALS['zdz_test_options'] ) );
	}

	public function test_sealing_leaves_no_code_in_the_words_and_finds_nothing_the_next_time(): void {
		$s = ZDZ_Sealed_Scan::press( true );
		$this->assertSame( array( '[gate code sealed], side door', 2 ), array( $this->db->t['wp_jobs'][0]['access'], $s['src']['jobs']['rows'] ) );
		$this->assertStringNotContainsString( '4821', (string) json_encode( $this->db->t ) );
		$this->assertStringNotContainsString( '7719', (string) json_encode( $this->db->t ) );
		$this->assertSame( 'Door 36 wide', $this->db->t['wp_jobs'][1]['access'] );
		$this->assertSame( array( array( 'job', '1', 'gate' ), array( 'job', '5', 'lockbox' ) ), $this->db->vault, 'each code once, with its own record' );
		$this->assertSame( array( 2, 0 ), array( $s['src']['jobs']['kept'], $s['src']['jobs']['lost'] ) );
		$again = ZDZ_Sealed_Scan::press( true );
		$this->assertSame( 0, $again['src']['jobs']['rows'] );
	}

	public function test_a_row_changed_meanwhile_is_left_alone(): void {
		$this->db->meanwhile = 5;
		$s = ZDZ_Sealed_Scan::press( true );
		$this->assertSame( array( 1, 1 ), array( $s['src']['jobs']['rows'], $s['src']['jobs']['skipped'] ) );
		$this->assertSame( 'lockbox code 7719 changed', $this->db->t['wp_jobs'][2]['access'] );
	}

	public function test_a_press_that_runs_out_goes_on_from_there(): void {
		$s = ZDZ_Sealed_Scan::press( false, -1 );
		$this->assertFalse( $s['finished'] );
		$s = ZDZ_Sealed_Scan::press( false );
		$this->assertSame( array( true, 2 ), array( $s['finished'], $s['src']['jobs']['rows'] ) );
	}

	public function test_a_json_value_keeps_everything_but_the_code(): void {
		$v = '{"items":[{"name":"Lampe grün","qty":1.0,"more":{}},{"name":"gate code 4821","qty":2}],"none":[]}';
		list( $new, $codes ) = ZDZ_Sealed_Scan::cut_value( $v, 'json' );
		$this->assertCount( 1, $codes );
		$this->assertSame( str_replace( 'gate code 4821', '[gate code sealed]', $v ), $new );
		$this->assertSame( array( $v = '{"a":"12x24"}', array() ), ZDZ_Sealed_Scan::cut_value( $v, 'json' ) );
		$this->assertSame( '[gate code sealed]', ZDZ_Sealed_Scan::cut_value( 'gate code 4821', 'json' )[0], 'what is no JSON is read as words' );
	}
}
