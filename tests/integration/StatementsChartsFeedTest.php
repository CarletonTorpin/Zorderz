<?php
/**
 * The queue of invoices that Charts hands to its hub: every number an invoice can have goes in, also one with letters that
 * are not ASCII, and one that is refused is not said to be handed over.
 *
 * @package Zorderz\Tests
 */

final class StatementsChartsFeedTest extends ZDZ_Database_Case {

	private static function invoice( int $id, string $number ): array {
		return array( 'id' => $id, 'invoice_number' => $number, 'organization' => 'Café Müller', 'amount' => array( 'amount' => '100.00', 'code' => 'USD' ), 'lines' => array( array( 'name' => 'Regal für Küche', 'qty' => '1', 'unit_cost' => array( 'amount' => '100.00' ), 'amount' => array( 'amount' => '100.00' ) ) ), 'vis_state' => 0, 'updated' => '2026-12-01 10:00:00', 'create_date' => '2026-12-01', 'v3_status' => 'sent' );
	}

	public function test_an_invoice_number_with_any_letter_is_queued_once(): void {
		$numbers = array( 8801 => 'INV-1', 8802 => 'Nº 12', 8803 => '№ 7/ž', 8804 => '請求-3' );
		foreach ( array( 4, 4 ) as $n ) {
			$this->assertSame( $n, ZCH_Feed::on_items( 'invoices', array_map( array( __CLASS__, 'invoice' ), array_keys( $numbers ), $numbers ) ) );
		}
		$kept = $GLOBALS['wpdb']->get_results( 'SELECT invoice_id, invoice_number FROM ' . ZCH_Feed::table() . ' WHERE invoice_id BETWEEN 8801 AND 8804 ORDER BY invoice_id', OBJECT_K );
		$this->assertSame( $numbers, array_map( static function ( $r ) { return $r->invoice_number; }, $kept ) );
	}

	/** A hub before 2.2.0 refuses everything beside a number it does not know: those wait, and the others go. */
	public function test_an_older_hub_still_gets_the_others(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . ZCH_Feed::table() ); // phpcs:ignore WordPress.DB.PreparedSQL -- a fixed table name
		ZCH_Feed::on_items( 'invoices', array( self::invoice( 8811, '1042' ), self::invoice( 8812, '2026/0014' ) ) );
		$hub = new class() {
			public $version = '2.1.2';
			public $got     = array();
			public function call( $op, $body = array(), ...$x ) {
				if ( 'health' === $op ) {
					return array( 'ok' => true, 'data' => array( 'hub_version' => $this->version ) );
				}
				$this->got = array_merge( $this->got, array_column( $body['invoices'] ?? array(), 'n' ) );
				return array( 'ok' => true, 'data' => array( 'feed' => count( $this->got ), 'mode' => 'live' ) );
			}
		};
		$s = ZCH_Feed::run( $hub, time() + 5 );
		$this->assertSame( array( '1042' ), $hub->got );
		$this->assertSame( 1, $s['queued'], 'the other is kept' );
		$this->assertStringContainsString( '2.2.0', $s['result'] );
		ZCH_Feed::run( $hub, time() + 3700 );
		$this->assertSame( array( '1042' ), $hub->got, 'it does not come up every hour' );
		$hub->version = '2.2.0';
		$s            = ZCH_Feed::run( $hub, time() + 2 * DAY_IN_SECONDS );
		$this->assertSame( array( '1042', '2026/0014' ), $hub->got );
		$this->assertSame( 0, $s['queued'] );
	}

	/** One column in ASCII makes WordPress take the whole table for ASCII. A site that had it so is put right by the update. */
	public function test_no_table_has_a_column_of_another_charset(): void {
		$this->needs_server( 'charset of its own for a column' );
		global $wpdb;
		$bad = $wpdb->get_col( $wpdb->prepare( "SELECT CONCAT( TABLE_NAME, '.', COLUMN_NAME, ' ', CHARACTER_SET_NAME ) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND CHARACTER_SET_NAME IS NOT NULL AND CHARACTER_SET_NAME <> 'utf8mb4'", DB_NAME ) );
		$this->assertSame( array(), $bad );
	}
}
