<?php
/**
 * The statements of "Estimates while the billing system does not answer", against a real database: the record of an estimate
 * the desk stands in for, found by its document and by the number its customer read, the ones that need looking after, what a
 * customer was invoiced as this site's copies have it, and what is told later.
 *
 * @package Zorderz\Tests
 */

final class StatementsEstimateAwayTest extends ZDZ_Database_Case {

	/** Call a function of ZEST_Away that is its own. */
	private function away( string $name, ...$args ) {
		$m = new ReflectionMethod( 'ZEST_Away', $name );
		$m->setAccessible( true );
		return $m->invoke( null, ...$args );
	}

	/** A row of Estimates. */
	private function row( array $set = array() ): int {
		return $this->put( 'zest_estimates', $set + array( 'customer_name' => 'Morgan Example', 'salesperson' => 'AR', 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'billing_doc_num' => 'DESK-E-0105-ABCD', 'created_at' => current_time( 'mysql' ) ) );
	}

	private function record( int $row, array $set ): void {
		$this->assertTrue( $this->away( 'keep', $row, $set ) );
	}

	public function test_a_record_is_made_once_and_found_by_its_document_and_its_first_number(): void {
		$id = $this->row();
		$this->assertNull( ZEST_Away::of( $id ) );
		$this->record( $id, array( 'kind' => 'new', 'state' => 'saving', 'number' => 'DESK-E-0105-ABCD', 'made_by' => 7, 'waiting' => array( 'mark' => "it's \"so\"" ) ) );
		$this->record( $id, array( 'state' => 'waits', 'doc_id' => 'd_aaaaaaaaaaaaaaaaaaaa' ) );
		$this->record( $id, array( 'state' => 'waits' ) );   // the same again changes nothing and is no failure
		$r = ZEST_Away::of( $id );
		$this->assertSame( array( 'new', 'waits', "it's \"so\"", '7' ), array( $r['kind'], $r['state'], $r['waiting']['mark'], (string) $r['made_by'] ) );
		$this->assertSame( $id, ZEST_Away::row_of( 'd_aaaaaaaaaaaaaaaaaaaa' ) );
		$this->assertSame( 0, ZEST_Away::row_of( 'd_bbbbbbbbbbbbbbbbbbbb' ) );
		$this->assertNotNull( ZEST_Away::stands_for( array( 'id' => $id ) ) );

		global $wpdb;
		$wpdb->update( $wpdb->prefix . 'zest_estimates', array( 'billing_doc_num' => '1001', 'billing_doc_id' => '901' ), array( 'id' => $id ) );
		$this->record( $id, array( 'kind' => 'into', 'state' => 'saving', 'number' => 'DESK-E-0106-EFGH' ) );
		$this->assertSame( (string) $id, (string) ( ZEST_Access::row_by_number( 'desk-e-0105-abcd' )['id'] ?? '' ), 'its customer asks by the number they read' );
		$this->assertNull( ZEST_Access::row_by_number( 'DESK-E-0106-EFGH' ), 'the number of a change is nobody\'s' );
		$this->assertTrue( ZEST_Away::had_number( $id, 'DESK-E-0105-ABCD' ) );
	}

	public function test_what_needs_looking_after(): void {
		global $wpdb;
		$a = $this->row();
		$b = $this->row();
		$c = $this->row( array( 'status' => 'void' ) );
		$d = $this->row();
		$this->record( $a, array( 'kind' => 'new', 'state' => 'saving', 'number' => 'DESK-E-0105-AAAA' ) );
		$this->record( $b, array( 'kind' => 'new', 'state' => 'waits', 'number' => 'DESK-E-0105-BBBB', 'doc_id' => 'd_b' ) );
		$this->record( $c, array( 'kind' => 'new', 'state' => 'void', 'number' => 'DESK-E-0105-CCCC' ) );
		$this->record( $d, array( 'kind' => 'new', 'state' => 'done', 'number' => 'DESK-E-0105-DDDD', 'note' => 'rebind' ) );
		$ids = function ( string $where ): array { return array_map( static function ( $r ) { return (int) $r['row_id']; }, $this->away( 'in_state', $where, 20 ) ); };
		$old = "state = 'saving' AND ( note <> '' OR changed_at < '" . gmdate( 'Y-m-d H:i:s', time() - 120 ) . "' )";
		$this->assertSame( array(), $ids( $old ), 'a save that has just begun is left alone' );
		$wpdb->update( $wpdb->prefix . 'zest_away', array( 'changed_at' => gmdate( 'Y-m-d H:i:s', time() - 600 ) ), array( 'row_id' => $a ) );
		$this->assertSame( array( $a ), $ids( $old ), 'one that ended half way is found' );
		$this->assertSame( array( $b ), $ids( "state = 'waits'" ) );
		$back = "state = 'void' AND row_id IN ( SELECT id FROM {$wpdb->prefix}zest_estimates WHERE status <> 'void' )";
		$this->assertSame( array(), $ids( $back ) );
		$wpdb->update( $wpdb->prefix . 'zest_estimates', array( 'status' => 'created' ), array( 'id' => $c ) );
		$this->assertSame( array( $c ), $ids( $back ), 'put back on the lists' );
		$this->assertSame( array( $d ), $ids( "note = 'rebind'" ) );
		$this->assertSame( array(), ZEST_Away::on_the_way(), 'nothing is asked while nothing is known to be unfinished' );
		update_option( ZEST_Away::OPEN, '1' );
		$this->assertSame( array( $a => 'new', $b => 'new' ), ZEST_Away::on_the_way() );
		$this->assertSame( 1, $this->away( 'unfinished' ) );
	}

	/** What a round looks at, in its order; the copy that a save of this app outdates; what follows a save whose request ended. */
	public function test_the_newest_copy_and_the_rounds(): void {
		global $wpdb;
		$t    = $wpdb->prefix . 'zest_away';
		$rows = array();
		foreach ( array( 'AAAA' => 900, 'BBBB' => 600, 'CCCC' => 300 ) as $n => $ago ) {
			$rows[ $n ] = $this->row( array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 5000 ) ) );
			$this->record( $rows[ $n ], array( 'kind' => 'new', 'state' => 'waits', 'number' => 'DESK-E-0105-' . $n, 'doc_id' => 'd_' . $n ) );
			$wpdb->update( $t, array( 'changed_at' => gmdate( 'Y-m-d H:i:s', time() - $ago ) ), array( 'row_id' => $rows[ $n ] ) );
		}
		$order = function () use ( $rows ): string { return implode( ' ', array_map( static function ( $r ) use ( $rows ) { return (string) array_search( (int) $r['row_id'], $rows, true ); }, $this->away( 'standing' ) ) ); };
		$this->assertSame( 'AAAA BBBB CCCC', $order(), 'the longest unlooked at first' );
		$wpdb->update( $wpdb->prefix . 'zest_estimates', array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $rows['CCCC'] ) );
		$this->assertSame( 'CCCC AAAA BBBB', $order(), 'one that was changed since goes before them' );
		$this->away( 'looked_at', array_fill( 0, 50, $rows['AAAA'] ) );
		$this->assertSame( 'CCCC BBBB AAAA', $order(), 'one that was looked at goes behind' );

		$this->record( $rows['AAAA'], array( 'billing_id' => '901', 'there' => array( 'id' => '901' ), 'there_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		ZEST_Away::written( 'estimate', '902', null );
		$this->assertSame( array( 'id' => '901' ), ZEST_Away::of( $rows['AAAA'] )['there'], 'another one\'s save is not its own' );
		ZEST_Away::written( 'estimate', '901', null );
		$this->assertNull( ZEST_Away::of( $rows['AAAA'] )['there'], 'the copy from before a save is none' );
		$this->assertSame( '', $wpdb->last_error );

		$this->record( $rows['BBBB'], array( 'state' => 'done', 'rest' => 1 ) );
		$undone = array_map( static function ( $r ) { return (int) $r['row_id']; }, $this->away( 'in_state', ZEST_Away::UNDONE, 20 ) );
		sort( $undone );
		$this->assertSame( array_values( $rows ), $undone, 'done, and something still follows its save' );

		$j = ZEST_Readings::put( 7, 'three widgets', array( 'https://example.com/a.jpg' ), array(), '', 'making' );
		ZEST_Readings::has_row( (int) $j['id'], 7, $rows['BBBB'] );
		$this->assertSame( array( array( 'https://example.com/a.jpg' ), array() ), array( ZEST_Readings::photos_of( $rows['BBBB'], 7 ), ZEST_Readings::photos_of( $rows['BBBB'], 8 ) ), 'the photos of its own reading, for the person who had them read' );
	}

	public function test_what_a_customer_was_invoiced_from_this_sites_copies(): void {
		global $wpdb;
		$t = $wpdb->prefix . 'zana_ledger_invoices';
		if ( $t !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
			$this->markTestSkipped( 'the ledger is not here' );
		}
		$this->assertSame( array(), $this->away( 'earlier_invoices', '71', 365 ), 'no invoice of theirs: known' );
		$this->assertSame( '', $wpdb->last_error );
	}

	public function test_what_is_told_later_is_noted_and_done_with(): void {
		$this->assertFalse( ZEST_Later::any() );
		$put = new ReflectionMethod( 'ZEST_Later', 'put' );
		$put->setAccessible( true );
		$put->invoke( null, 7, array( 'at' => time(), 'n' => 0, 'tot' => 960.0 ) );
		$this->assertTrue( ZEST_Later::any() );
		$put->invoke( null, 7, null, array( 'at' => 1, 'n' => 0, 'tot' => 1.0 ) );
		$this->assertTrue( ZEST_Later::any(), 'said again since: that one stays' );
		$put->invoke( null, 7, null );
		$this->assertFalse( ZEST_Later::any() );
		$this->assertFalse( get_option( 'zest_later' ), 'nothing is left behind' );
	}

	public function test_a_new_site_starts_with_it_off(): void {
		$this->assertFalse( ZEST_Away::on() );
		$this->assertSame( array(), ZEST_Away::health( null ) );
	}
}
