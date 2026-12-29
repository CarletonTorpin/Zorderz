<?php
/**
 * ZCC_Invoice_Copy_Bridge: the invoice copy, read by another app.
 *
 *   - Whole copies by their ids; one that is there but unreadable is said to be so, never "no copy".
 *   - The invoices that may come from an estimate or carry a salesperson's code: never fewer than there are, in the
 *     window asked for.
 *   - null is a read that failed, array() is nothing to give, and a copy that is switched off gives nothing.
 *   - It is PHP only: no verb, hook, route or output, and it takes no user.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';

final class CommissionCopyBridgeTest extends TestCase {

	/** @var ZCC_Test_Copy_DB */
	private $db;

	protected function setUp(): void {
		$this->db = ZCC_Test_Copy::set_up( 'on' )[1];
		$this->db->make_ledger_table();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ], $GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::KEPT ] );
		ZDZ_Doc_Conventions::flush();
		ZCC_Test_Copy::tear_down();
	}

	/** Store an invoice, and list it in the Assistant's ledger. */
	private function put( int $id, array $o = array(), string $issued = '2026-01-05', float $owed = 0.0, bool $ledger = true ): void {
		ZCC_Invoice_Copy::store( array( ZCC_Test_Billing::invoice( $id, $issued, $o ) ), 'hook' );
		if ( $ledger ) {
			$this->db->sql( "INSERT INTO wp_zana_ledger_invoices VALUES ({$id}, '{$issued}', {$owed}, " . (int) ( $o['vis_state'] ?? 0 ) . ')' );
		}
	}

	private static function sorted( ?array $ids ): ?array {
		if ( null !== $ids ) {
			sort( $ids, SORT_NUMERIC );
		}
		return $ids;
	}

	public function test_how_another_app_finds_it(): void {
		$this->assertTrue( in_array( 1, (array) ZCC_Invoice_Copy_Bridge::VERSIONS, true ) );
		$this->assertSame( 1, ZCC_Invoice_Copy_Bridge::VERSION );
		$public = array();
		foreach ( ( new ReflectionClass( 'ZCC_Invoice_Copy_Bridge' ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $m ) {
			$public[ $m->getName() ] = $m->getNumberOfParameters();
		}
		ksort( $public );
		$this->assertSame( array( 'code_candidates' => 2, 'copies' => 1, 'copy_state' => 0, 'count_live' => 0, 'estimate_candidates' => 2, 'kept_until' => 0, 'marks' => 1, 'marks_after' => 2, 'reset' => 0 ), $public );
		$php = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-invoice-copy-bridge.php' );
		$php = (string) preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', $php );
		$this->assertDoesNotMatchRegularExpression( '/add_action|add_filter|do_action|register_rest_route|\becho\b|\bprint|error_log|get_current_user/', $php, 'no hook, route, output or log' );
	}

	public function test_what_tells_one_version_from_another(): void {
		$this->put( 1, array( 'updated' => '2026-01-05 12:00:00', 'notes' => 'one' ) );
		$this->put( 2, array( 'vis_state' => 1 ) );
		$this->put( 5 );
		$m = ZCC_Invoice_Copy_Bridge::marks_after( 0, 2 );
		$this->assertSame( array( '1', '2' ), array_column( $m, 'id' ), 'in the order of their ids, so many at a time' );
		$this->assertSame( array( '5' ), array_column( ZCC_Invoice_Copy_Bridge::marks_after( 2, 9 ), 'id' ) );
		$this->assertSame( array( 0, 1, ZCC_Test_Copy::T0, '2026-01-05 12:00:00' ), array( $m[0]['vis'], $m[1]['vis'], $m[0]['stored'], $m[0]['stamp'] ) );
		$this->assertGreaterThan( 100, $m[0]['size'] );
		$was = ZCC_Invoice_Copy_Bridge::marks( array( 1, 2, 77 ) );
		$this->assertSame( array( 1, 2 ), array_keys( $was ) );
		$this->assertSame( $m[0], $was[1] );
		$this->put( 1, array( 'updated' => '2026-01-05 12:00:00', 'notes' => 'two' ), '2026-01-05', 0.0, false );
		$this->assertNotSame( $was[1]['hash'], ZCC_Invoice_Copy_Bridge::marks( array( 1 ) )[1]['hash'], 'a change made through this site leaves the billing system\'s time as it was: the copy has the new text all the same' );
		$this->assertStringContainsString( 'two', json_encode( ZCC_Invoice_Copy_Bridge::copies( array( 1 ) ) ) );
		$this->assertSame( 2, ZCC_Invoice_Copy_Bridge::count_live(), 'without the deleted one' );
	}

	public function test_where_the_copy_stands(): void {
		$walk = static function ( int $done ): void { $GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::WALK_OPTION ] = array( 'done_at' => $done ); };
		$walk( 0 );
		$this->assertSame( 'loading', ZCC_Invoice_Copy_Bridge::copy_state() );
		$walk( 5 );
		$this->assertSame( 'yes', ZCC_Invoice_Copy_Bridge::copy_state() );
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::SWITCH_OPTION ] = 'shadow';
		$this->assertSame( 'yes', ZCC_Invoice_Copy_Bridge::copy_state(), 'kept for comparing only is kept' );
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::SWITCH_OPTION ] = 'off';
		$this->assertSame( array( 'absent', array(), null ), array( ZCC_Invoice_Copy_Bridge::copy_state(), ZCC_Invoice_Copy_Bridge::marks_after( 0, 5 ), ZCC_Invoice_Copy_Bridge::count_live() ) );
	}

	public function test_whole_copies(): void {
		$this->put( 1, array( 'notes' => 'Gate code is 4821', 'lines' => array( array( 'Widget A', '', 1, 500 ) ) ) );
		$this->put( 2, array( 'vis_state' => 1 ) );
		$this->db->sql( "INSERT INTO wp_zcc_invoice_copy (invoice_id, vis_state, doc_json, stored_at) VALUES (3, 0, '{\"id\":3,', 5)" );
		$c = ZCC_Invoice_Copy_Bridge::copies( array( 1, '2', 3, 4, '1', 'x', "1\n", 0, '01', -5, null, array( 1 ) ) );
		$this->assertSame( array( 1, 2, 3 ), array_keys( $c ), 'one the copy does not hold is left out' );
		$this->assertSame( array( 0, ZCC_Test_Copy::T0, 1, '500.00' ), array( $c[1]['_vis'], $c[1]['_stored'], $c[1]['invoiceid'], $c[1]['lines'][0]['amount']['amount'] ) );
		$this->assertStringNotContainsString( '4821', json_encode( $c ) );
		$this->assertSame( 1, $c[2]['_vis'], 'a deleted one says so' );
		$this->assertSame( array( '_bad' => true ), $c[3] );
		$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::copies( array( 'x' ) ) );
		for ( $i = 100; $i < 220; $i++ ) {
			$this->put( $i, array(), '2026-01-05', 0.0, false );
		}
		$this->db->log = array();
		$this->assertCount( 120, ZCC_Invoice_Copy_Bridge::copies( range( 100, 219 ) ) );
		$this->assertCount( 3, preg_grep( '/^SELECT invoice_id, vis_state, doc_json/', $this->db->log ), 'read in parts' );
	}

	public function test_the_invoices_of_an_estimate(): void {
		$this->put( 1, array( 'estimateid' => 501 ) );
		$this->put( 2, array( 'estimateid' => '502' ) );
		$this->put( 3, array( 'estimateid' => 5010 ) );                                                       // another estimate
		$this->put( 4, array( 'estimateid' => 501, 'vis_state' => 1 ) );                                      // deleted
		$this->put( 5, array( 'estimateid' => 501 ), '2025-01-05' );                                          // before the window
		$this->put( 6, array( 'estimateid' => 501 ), '2025-01-05', 40.0 );                                    // but still owed
		$this->put( 7, array( 'notes' => 'see "estimateid":501 on paper' ) );                                 // only in a text
		$this->put( 8, array( 'aaa' => array( array( 'estimateid' => 9 ) ), 'estimateid' => 501 ) );          // a nested one first
		$this->put( 9, array( 'aaa' => array( 'estimateid' => 1 ), 'estimateid' => 501, 'zzz' => array( 'estimateid' => 2 ) ) );   // its own between two
		$this->put( 10, array( 'aaa' => array( 'estimateid' => 501 ), 'estimateid' => 7, 'zzz' => array( 'estimateid' => 501 ) ) ); // never its own
		$this->put( 11, array( 'estimateid' => 501 ), '2026-01-05', 0.0, false );                             // the ledger does not know it
		$this->put( 12, array( 'estimateid' => null ) );
		$this->assertSame( array( '1', '2', '6', '8', '9' ), self::sorted( ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 501, '502', 'x', 0 ), '2026-01-01' ) ) );
		$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 'x' ), 'not a day' ), 'nothing asked' );
		foreach ( array( '', '2026-02-30', "2026-01-01\n", 'yesterday' ) as $bad ) {
			$this->assertNull( ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 501 ), $bad ) );
		}
	}

	public function test_the_invoices_that_name_a_code(): void {
		$line = static function ( string $name, string $desc = '' ): array { return array( 'lines' => array( array( $name, $desc, 1, 100 ) ) ); };
		$yes  = array(
			1  => $line( 'Location', 'Springfield - (AL)' ),
			2  => $line( 'Location', 'Springfield - (JO/AL)' ),
			3  => $line( 'Location', 'Springfield - (JO & AL & SA)' ),
			4  => $line( 'Location', 'Springfield - ( AL )' ),
			5  => $line( 'Location', "Springfield - (AL\u{00A0}& JO)" ),
			6  => $line( 'Location', 'Springfield - (al)' ),
			7  => $line( 'Location', 'Springfield - (jo/al)' ),
			8  => array( 'notes' => "Thank you.\r\nSubmitted by: AL" ),
			9  => array( 'notes' => "submitted by:\u{00A0}\tal (office)" ),
			10 => array( 'notes' => "Submitted by: JO\nSome words between them, more than a line of them.\nSubmitted by: AL" ),
			11 => $line( 'Location', 'Springfield (AL)' ),
			12 => array( 'notes' => 'Prepared by: al' ),
			13 => array( 'notes' => "Submitted by: JO\nPrepared by: AL" ),
		);
		$no   = array(
			21 => $line( 'Location', 'Springfield - (JO)' ),
			22 => $line( 'Aluminium trim', 'also small' ),
			23 => array( 'notes' => 'Submitted by: JO' ),
			24 => array( 'notes' => 'Submitted by: JO, who will come back to check on all of it with Alex' ),
			25 => $line( 'Location', 'Springfield - (AL)' ) + array( 'vis_state' => 1 ),
			26 => array( 'notes' => 'Prepared by: JO' ),
		);
		foreach ( $yes + $no as $id => $o ) {
			$this->put( $id, $o );
		}
		$this->put( 30, $line( 'Location', 'Springfield - (AL)' ), '2025-01-05' );
		$this->put( 31, $line( 'Location', 'Springfield - (AL)' ), '2025-01-05', 9.5 );
		$this->assertSame( array_map( 'strval', array_merge( array_keys( $yes ), array( 30, 31 ) ) ), self::sorted( ZCC_Invoice_Copy_Bridge::code_candidates( 'AL' ) ), 'every date' );
		$this->assertSame( array_map( 'strval', array_merge( array_keys( $yes ), array( 31 ) ) ), self::sorted( ZCC_Invoice_Copy_Bridge::code_candidates( 'AL', '2026-01-01' ) ), 'the window, and what is still owed' );
		foreach ( array( 'al', 'A', 'ALEXA', "AL\n", 'A1', '%', '' ) as $bad ) {
			$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::code_candidates( $bad ), json_encode( $bad ) );
		}
		$this->assertNull( ZCC_Invoice_Copy_Bridge::code_candidates( 'AL', 'soon' ) );
	}

	public function test_a_business_that_writes_codes_its_own_way(): void {
		update_option( ZDZ_Doc_Conventions::OPTION, array(
			'initials' => array( 'open' => '[', 'close' => ']', 'parse' => array( 'accept_separators' => array( '+' ) ) ),
			'estimate' => array( 'provenance_line' => array( 'template' => 'Vendu par : {initials}' ) ),
		) );
		ZDZ_Doc_Conventions::flush();
		$this->put( 1, array( 'lines' => array( array( 'Location', 'Springfield [jo+al]', 1, 0 ) ) ) );
		$this->put( 2, array( 'notes' => 'Vendu par : al' ) );
		$this->put( 3, array( 'notes' => 'Submitted by: al' ) );
		$this->assertSame( array( '1', '2', '3' ), self::sorted( ZCC_Invoice_Copy_Bridge::code_candidates( 'AL' ) ), 'its own words, and the ones older papers have' );
		update_option( ZDZ_Doc_Conventions::KEPT, ZDZ_Doc_Conventions::PATTERNS_BEFORE );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( array( '1', '2' ), self::sorted( ZCC_Invoice_Copy_Bridge::code_candidates( 'AL' ) ), 'an updated site reads its own words only, as it did' );
	}

	public function test_failed_reads_and_nothing_to_give(): void {
		$this->put( 1, array( 'estimateid' => 501, 'notes' => 'Submitted by: AL' ) );
		$all = static function (): array {
			return array( ZCC_Invoice_Copy_Bridge::copies( array( 1 ) ), ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 501 ), '2026-01-01' ), ZCC_Invoice_Copy_Bridge::code_candidates( 'AL', '2026-01-01' ) );
		};
		$this->assertSame( array( 1, 1, 1 ), array_map( 'count', $all() ) );
		$this->db->fail = '/^SELECT/';
		$this->assertSame( array( null, null, null ), $all() );
		ZCC_Invoice_Copy_Bridge::reset();
		$this->db->fail = '/SHOW TABLES/';
		$this->assertSame( array( null, null, null ), $all(), 'the database did not say whether the table is here' );
		$this->db->fail = '';
		$this->assertSame( array( 1, 1, 1 ), array_map( 'count', $all() ), 'which is asked again next time' );

		foreach ( array( 'off', '' ) as $switch ) {
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = $switch;
			$this->assertSame( array( array(), array(), array() ), $all(), 'switched off: nothing is handed out' );
		}
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$this->assertSame( array( 1, 1, 1 ), array_map( 'count', $all() ), 'compared only: what it holds is still true as of its date' );
		$GLOBALS['zdz_test_options'][ ZCC_Invoice_Copy::WALK_OPTION ] = array( 'account' => 'first' );
		ZCC_Invoice_Copy::$account = 'second';
		$this->assertSame( array( array(), array(), array() ), $all(), 'another billing account is connected: these are not its invoices' );
		ZCC_Invoice_Copy::$account = 'first';

		$this->db->sql( 'DROP TABLE wp_zana_ledger_invoices' );
		ZCC_Invoice_Copy_Bridge::reset();
		$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 501 ), '2026-01-01' ), 'without the ledger there is no window' );
		$this->assertSame( array( '1' ), ZCC_Invoice_Copy_Bridge::code_candidates( 'AL', '2026-01-01' ), 'a code is then looked for on every date' );
		$this->db->sql( 'DROP TABLE wp_zcc_invoice_copy' );
		ZCC_Invoice_Copy_Bridge::reset();
		$this->assertSame( array( array(), array(), array() ), $all() );
	}
}
