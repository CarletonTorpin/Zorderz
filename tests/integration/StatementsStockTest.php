<?php
/**
 * Stock's statements: what paid invoices used is taken off the shelf once, a change is put right by one more row of the
 * ledger, and the forecast counts what was used, not what came back.
 *
 * @package Zorderz\Tests
 */

final class StatementsStockTest extends ZDZ_Database_Case {

	/** @var array[] the billed jobs of a business that has a source of its own */
	private $billed = array();

	public function set_up() {
		parent::set_up();
		$screw = array( 'item_id' => 'test-screw', 'qty_per_unit' => 4 );
		$tape  = array( 'item_id' => 'test-tape', 'qty_per_unit' => 0.3333, 'uom' => 'roll' );
		foreach ( array( 'test-screw' => array(), 'test-tape' => array(), 'test-widget' => array( $screw, $tape ) ) as $id => $consumes ) {
			$this->assertTrue( ZDZ_Item_Engine::save_item( array( 'id' => $id, 'display_name' => ucwords( str_replace( '-', ' ', $id ) ), 'aliases' => array( str_replace( '-', ' ', $id ) ), 'consumes' => $consumes ) ) );
		}
		add_filter( 'zstock_consumption_invoices', function () { return $this->billed; } );
	}

	public function tear_down() {
		ZDZ_Item_Engine::flush();
		parent::tear_down();
	}

	private static function bill( string $id, float $qty, string $status = 'paid' ): array {
		return array( 'id' => $id, 'invoice_number' => '1001', 'create_date' => '2026-03-04', 'v3_status' => $status, 'lines' => array( array( 'name' => 'Test Widget', 'qty' => $qty ) ) );
	}

	/** One read: [ new, put right, seen before or left, rows of the ledger ]. */
	private function read(): array {
		$r = ZSTOCK_Engine::run_consumption_sweep();
		$this->assertSame( '', $r['error'] );
		return array( $r['invoices_processed'], $r['invoices_corrected'], $r['invoices_skipped'], $r['items_consumed'] );
	}

	private function shelf( string $item ): float {
		return (float) $this->value( 'SELECT current_stock FROM ' . ZSTOCK_DB::stock_table() . ' WHERE item_id = %s', $item );
	}

	public function test_a_paid_invoice_is_taken_off_once_and_a_change_put_right(): void {
		$this->billed = array( self::bill( 'one', 2.5 ), self::bill( 'two', 1, 'sent' ), array( 'invoice_number' => '1002' ) );
		$this->assertSame( array( 1, 0, 2, 2 ), $this->read() );
		$this->assertSame( array( -10.0, -0.8333 ), array( $this->shelf( 'test-screw' ), $this->shelf( 'test-tape' ) ), 'four figures after the point' );
		$this->assertSame( array( 0, 0, 3, 0 ), $this->read(), 'the same again: nothing' );
		$log = 'SELECT lines_key FROM ' . ZSTOCK_DB::sync_log_table() . ' WHERE source_invoice_id = %s';
		$this->assertMatchesRegularExpression( '/\A[0-9a-f]{40}\z/', (string) $this->value( $log, 'one' ) );
		$this->assertNull( $this->value( $log, 'two' ), 'an unpaid one leaves nothing' );

		$this->billed = array( self::bill( 'one', 1 ), self::bill( 'two', 1 ) );
		$this->assertSame( array( 1, 1, 0, 4 ), $this->read(), 'one was changed, the other paid' );
		$this->assertSame( array( -8.0, -0.6666 ), array( $this->shelf( 'test-screw' ), $this->shelf( 'test-tape' ) ) );
		$this->billed = array( self::bill( 'one', 1, 'draft' ) );
		$this->assertSame( array( 0, 1, 0, 2 ), $this->read(), 'and is no longer paid' );
		$this->assertSame( -4.0, $this->shelf( 'test-screw' ) );
		$this->assertSame( 'none', $this->value( $log, 'one' ) );
	}

	/** A row from before the log kept a key: what was taken off stands. A read that ended in between: only what is missing. */
	public function test_an_older_row_and_one_left_open(): void {
		$this->put( 'zstock_sync_log', array( 'source_invoice_id' => 'old', 'invoice_date' => '2026-03-01', 'items_count' => 1 ) );
		$this->put( 'zstock_sync_log', array( 'source_invoice_id' => 'half', 'invoice_date' => '2026-03-01', 'items_count' => 0, 'lines_key' => 'open' ) );
		ZSTOCK_Engine::add_ledger_entry( 'test-screw', -4.0, 'JOB_CONSUMPTION', 'invoice', 'half' );
		$this->billed = array( self::bill( 'old', 5 ), self::bill( 'half', 1 ) );
		$this->assertSame( array( 1, 0, 1, 1 ), $this->read() );
		$this->assertSame( array( -4.0, -0.3333 ), array( $this->shelf( 'test-screw' ), $this->shelf( 'test-tape' ) ) );
	}

	/** An invoice this site changed is noted once, looked at once, and noted again when it was changed meanwhile. */
	public function test_an_invoice_changed_here_is_noted_and_looked_at(): void {
		$tell = static function ( int $id ) {
			do_action( 'http_api_debug', array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'response' => array( 'result' => array( 'invoice' => array( 'invoiceid' => $id ) ) ) ) ) ), 'response', 'Requests', array( 'method' => 'PUT', 'body' => '{}' ), 'https://api.freshbooks.com/accounting/account/ex/invoices/invoices/' . $id );
		};
		$tell( 41 );
		$this->assertSame( array(), ZSTOCK_Own::noted(), 'the switch is off and nobody reads billed jobs' );
		update_option( 'zstock_auto_sync', '1' );
		$tell( 41 );
		$tell( 41 );
		$tell( 42 );
		$this->assertEqualsCanonicalizing( array( '41', '42' ), array_column( ZSTOCK_Own::noted(), 'id' ) );
		ZSTOCK_Own::$reader = static function ( string $id ) use ( $tell ) {
			if ( '42' === $id ) {
				$tell( 42 );
			}
			return array( 'state' => 'found', 'doc' => self::bill( $id, 1 ) );
		};
		$seen = array();
		$this->assertTrue( ZSTOCK_Own::look( static function ( array $inv ) use ( &$seen ) { $seen[] = $inv['id']; } ) );
		ZSTOCK_Own::$reader = null;
		$this->assertEqualsCanonicalizing( array( '41', '42' ), $seen );
		$this->assertSame( array( '42' ), array_column( ZSTOCK_Own::noted(), 'id' ), 'changed while it was read' );
		$this->read();
		$this->assertSame( array(), ZSTOCK_Own::noted(), 'another source of billed jobs: no note stays' );
	}

	public function test_the_forecast_counts_what_was_used(): void {
		$add = function ( float $qty, string $type ) { $this->assertNotFalse( ZSTOCK_Engine::add_ledger_entry( 'test-screw', $qty, $type ) ); };
		$add( 100.0, 'RECEIPT' );
		$add( -30.0, 'JOB_CONSUMPTION' );
		$add( 10.0, 'JOB_CONSUMPTION' ); // an invoice that was changed gave some back
		$add( -10.0, 'CYCLE_COUNT' );
		$at = array_column( ZSTOCK_Engine::forecast_usage( 30, 15 )['items'], null, 'item_id' );
		$this->assertSame( array( 70.0, 1.0, 15.0 ), array( $at['test-screw']['current_stock'], $at['test-screw']['avg_daily_usage'], $at['test-screw']['forecasted_usage'] ) );
	}

	/** Two reads at once: the second says so and takes nothing. */
	public function test_two_reads_at_once(): void {
		$other = $this->another_request();
		$name  = self::call( 'ZSTOCK_Orders', 'lock_name', 'sweep' );
		$this->assertSame( '1', (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		$this->billed = array( self::bill( 'one', 1 ) );
		$r            = ZSTOCK_Engine::run_consumption_sweep();
		$this->assertNotSame( '', $r['error'] );
		$this->assertSame( 0, $r['items_consumed'] );
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$this->assertSame( array( 1, 0, 0, 2 ), $this->read() );
	}

	public function test_an_item_somebody_counted_can_be_low(): void {
		$low = static function (): array {
			$s = ZSTOCK_Engine::get_stock_summary();
			return array( $s['low_stock_count'], array_column( $s['low_stock_items'], 'id' ) );
		};
		ZSTOCK_Engine::set_stock_policy( 'test-screw', 50, 20 );
		$before = $low();
		$this->assertNotContains( 'test-screw', $before[1], 'nobody has counted it: Stock does not know' );
		$r = ZSTOCK_Orders::count_item( 'test-screw', 12, 1 );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( $before[0] + 1, true ), array( $low()[0], in_array( 'test-screw', $low()[1], true ) ), '12 on the shelf, 20 is where to order' );
		$this->assertSame( 'low', ZSTOCK_Engine::status_of( ZSTOCK_Catalog::view( 'test-screw', array( 'current_stock' => 30, 'par_level' => 50, 'reorder_point' => 20, 'counted_at' => '2026-11-23 09:00:00' ) ) ) );
		ZSTOCK_Orders::count_item( 'test-screw', 60, 1 );
		$this->assertSame( $before[0], $low()[0], 'counted again, and enough' );
	}

	/* ── the app's doors, asked as a browser asks them ─────────────────────── */

	/** Ask a door as this person: [ success, data ]. */
	private function ask( int $uid, string $action, array $post = array() ): array {
		wp_set_current_user( $uid );
		$_POST = wp_slash( array_map( 'strval', $post ) ) + array( 'nonce' => wp_create_nonce( ZSTOCK_NONCE ) );
		$_REQUEST = $_POST;
		$end      = static function () { return static function () { throw new WPDieException( 'sent' ); }; };
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $end, 99 );
		ob_start();
		try {
			do_action( 'wp_ajax_' . $action );
			$this->fail( "$action did not answer" );
		} catch ( WPDieException $e ) {
			$said = json_decode( (string) ob_get_clean(), true );
		} finally {
			remove_filter( 'wp_die_ajax_handler', $end, 99 );
			remove_filter( 'wp_doing_ajax', '__return_true' );
			$_POST    = array();
			$_REQUEST = array();
		}
		return array( (bool) $said['success'], $said['data'] ?? null );
	}

	/** Somebody who has Stock. */
	private function with_stock( string $name, string $role ): int {
		$uid = $this->person( $name, $role );
		update_user_meta( $uid, 'zdz_allowed_apps', array( 'stock' ) );
		return $uid;
	}

	/** Every key of an answer, at any depth. */
	private static function keys( $data ): array {
		$out = array();
		array_walk_recursive( $data, static function ( $v, $k ) use ( &$out ) { $out[ $k ] = true; } );
		return array_keys( $out );
	}

	public function test_costs_reach_the_owner_and_nobody_else(): void {
		$this->assertTrue( ZDZ_Item_Engine::save_item( array( 'id' => 'test-screw', 'display_name' => 'Test Screw', 'attributes' => array( 'unit_cost' => 2.5, 'sku' => 'S1', 'stock' => array( 'par' => 50, 'reorder_point' => 20 ) ) ) ) );
		ZSTOCK_Orders::count_item( 'test-screw', 10, 1 );
		$this->put( 'zstock_supplier_orders', array( 'supplier_name' => 'Example Supply', 'status' => 'received', 'total_amount' => 40, 'source' => 'upload' ) );
		$owner = $this->with_stock( 'Alex Example', 'zdz_owner' );
		$tech  = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$money = array_flip( ZSTOCK_Access::MONEY_KEYS );
		$doors = array( 'zstock_get_stock_summary' => array(), 'zstock_get_low_stock' => array(), 'zstock_get_forecast' => array(), 'zstock_get_orders' => array(), 'zstock_get_item_detail' => array( 'item_id' => 'test-screw' ) );
		foreach ( $doors as $door => $post ) {
			list( $ok, $all ) = $this->ask( $owner, $door, $post );
			$this->assertTrue( $ok, $door );
			$this->assertNotSame( array(), array_intersect_key( array_flip( self::keys( $all ) ), $money ), "$door: the owner has the money" );
			list( $ok, $less ) = $this->ask( $tech, $door, $post );
			$this->assertTrue( $ok, $door );
			$this->assertSame( array(), array_intersect_key( array_flip( self::keys( $less ) ), $money ), "$door: a technician has none of it" );
		}
		$this->assertEquals( 25, $this->ask( $owner, 'zstock_get_stock_summary' )[1]['total_value'] );
		wp_set_current_user( $tech );
		$this->assertSame( array( 'sku', 'stock' ), array_keys( ZDZ_Item_Engine::for_viewer( ZDZ_Item_Engine::get( 'test-screw' ) )['attributes'] ), 'nor does the catalog hand it out' );
		update_option( ZSTOCK_Access::COSTS_OPT, 'everyone' );
		$this->assertEquals( 25, $this->ask( $tech, 'zstock_get_stock_summary' )[1]['total_value'], 'the business opened it' );
	}

	public function test_levels_one_at_a_time_and_back_to_the_catalog(): void {
		ZDZ_Item_Engine::save_item( array( 'id' => 'test-screw', 'display_name' => 'Test Screw', 'attributes' => array( 'stock' => array( 'par' => 50, 'reorder_point' => 20 ) ) ) );
		$tech = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$set  = function ( array $post ) use ( $tech ): array { return $this->ask( $tech, 'zstock_set_policy', array( 'item_id' => 'test-screw' ) + $post ); };
		$d    = $set( array( 'par_level' => '12.5' ) )[1];
		$this->assertSame( array( 12.5, 20.0 ), array( (float) $d['item']['par_level'], (float) $d['item']['reorder_point'] ), 'the other stays the catalog\'s' );
		$this->assertNull( $d['levels']['reorder']['own'] );
		$d = $set( array( 'reorder_point' => '0' ) )[1];
		$this->assertSame( array( 12.5, 0.0 ), array( (float) $d['item']['par_level'], (float) $d['item']['reorder_point'] ), '0 is a level, and the first is kept' );
		$d = $set( array( 'par_level' => '', 'reorder_point' => '' ) )[1];
		$this->assertSame( array( 50.0, 20.0 ), array( (float) $d['item']['par_level'], (float) $d['item']['reorder_point'] ), 'emptied: the catalog counts again' );
		foreach ( array( array( 'par_level' => 'many' ), array( 'par_level' => '-1' ), array( 'reorder_point' => '1000000' ), array() ) as $bad ) {
			$this->assertFalse( $set( $bad )[0], wp_json_encode( $bad ) );
		}
		$this->assertFalse( $this->ask( $tech, 'zstock_set_policy', array( 'item_id' => 'nobody-knows', 'par_level' => '5' ) )[0], 'an unknown item gets no row' );
		$this->assertNull( $this->value( 'SELECT item_id FROM ' . ZSTOCK_DB::stock_table() . ' WHERE item_id = %s', 'nobody-knows' ) );
		$device = $this->with_stock( 'Front Desk', 'zdz_general' );
		$this->assertFalse( $this->ask( $device, 'zstock_set_policy', array( 'item_id' => 'test-screw', 'par_level' => '5' ) )[0], 'never from the shared device' );
	}

	public function test_a_change_by_hand_and_the_log(): void {
		$tech = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$do   = function ( array $post ) use ( $tech ): array { return $this->ask( $tech, 'zstock_manual_adjust', $post + array( 'item_id' => 'test-screw' ) ); };
		$this->assertTrue( $this->ask( $tech, 'zstock_count_item', array( 'item_id' => 'test-screw', 'count' => '20' ) )[0] );
		$this->assertFalse( $this->ask( $tech, 'zstock_count_item', array( 'item_id' => 'test-screw', 'count' => 'abc' ) )[0], 'words are not a count of 0' );
		$this->assertFalse( $do( array( 'new_quantity' => '' ) )[0] );
		$key = str_repeat( 'a1', 12 );
		$this->assertEquals( 17, $do( array( 'type' => 'WASTE', 'quantity' => '3', 'notes' => 'wet', 'form_key' => $key ) )[1]['new_stock'], 'waste takes away' );
		$this->assertEquals( 17, $do( array( 'type' => 'WASTE', 'quantity' => '3', 'notes' => 'wet', 'form_key' => $key ) )[1]['new_stock'], 'the same form again is the same change' );
		$this->assertEquals( 15, $do( array( 'type' => 'DAMAGE', 'quantity' => '-2', 'form_key' => str_repeat( 'b2', 12 ) ) )[1]['new_stock'] );
		$this->assertEquals( 16.5, $do( array( 'type' => 'RETURN', 'quantity' => '1.5' ) )[1]['new_stock'] );
		$this->assertEquals( 12.5, $do( array( 'type' => 'TRANSFER', 'quantity' => '-4' ) )[1]['new_stock'] );
		foreach ( array( array( 'type' => 'WASTE', 'quantity' => '0' ), array( 'type' => 'WASTE', 'quantity' => 'x' ), array( 'type' => 'SUPPLIER_ORDER', 'quantity' => '5' ), array( 'type' => 'WASTE', 'quantity' => '999999' ) ) as $bad ) {
			$this->assertFalse( $do( $bad )[0], wp_json_encode( $bad ) );
		}
		$log = $this->ask( $tech, 'zstock_get_item_detail', array( 'item_id' => 'test-screw' ) )[1]['log'];
		$this->assertSame( array( 'Moved', 'Returned', 'Damaged', 'Waste', 'Counted' ), array_column( $log, 'what' ), 'newest first' );
		$this->assertSame( array( 'wet', 'Riley Example' ), array( $log[3]['notes'], $log[3]['who'] ) );
		$device = $this->with_stock( 'Front Desk', 'zdz_general' );
		$here   = $this->ask( $device, 'zstock_get_item_detail', array( 'item_id' => 'test-screw' ) );
		$this->assertTrue( $here[0] );
		$this->assertSame( array( 'id', 'when', 'what', 'qty' ), array_keys( $here[1]['log'][0] ), 'on the shared device without names, orders, and notes' );
		$this->assertFalse( $this->ask( $tech, 'zstock_get_item_detail', array( 'item_id' => 'nobody-knows' ) )[0] );
	}

	public function test_the_orders_are_sent_without_their_file_and_email_orders_never_to_the_device(): void {
		$this->put( 'zstock_supplier_orders', array( 'supplier_name' => 'Example Supply', 'status' => 'incoming', 'source' => 'email', 'file_url' => 'https://example.test/x.pdf', 'ai_raw_json' => '{}' ) );
		$this->put( 'zstock_supplier_orders', array( 'supplier_name' => 'Northtown Hardware', 'status' => 'received', 'source' => 'manual' ) );
		$tech   = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$device = $this->with_stock( 'Front Desk', 'zdz_general' );
		$rows   = $this->ask( $tech, 'zstock_get_orders' )[1];
		$this->assertCount( 2, $rows );
		$this->assertSame( array(), array_intersect( array( 'file_url', 'ai_raw_json' ), self::keys( $rows ) ) );
		$this->assertSame( array( 'Example Supply' ), array_column( $this->ask( $tech, 'zstock_get_orders', array( 'status' => 'incoming' ) )[1], 'supplier_name' ) );
		$this->assertSame( array( 'Northtown Hardware' ), array_column( $this->ask( $device, 'zstock_get_orders' )[1], 'supplier_name' ) );
	}

	public function test_the_supplier_list_in_the_app(): void {
		$owner = $this->with_stock( 'Alex Example', 'zdz_owner' );
		$tech = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$this->assertFalse( $this->ask( $tech, 'zstock_get_suppliers' )[0] );
		$this->assertFalse( $this->ask( $tech, 'zstock_save_suppliers', array( 'rows' => '[]' ) )[0] );
		$list = $this->ask( $owner, 'zstock_get_suppliers' )[1];
		$this->assertSame( array(), $list['suppliers'] );
		$one  = array( 'name' => 'Example Supply', 'match' => 'orders@supplier.example' );
		$save = function ( $rows, string $seen ) use ( $owner ): array { return $this->ask( $owner, 'zstock_save_suppliers', array( 'rows' => is_string( $rows ) ? $rows : wp_json_encode( $rows ), 'seen' => $seen ) ); };
		$bad  = $save( array( $one, array( 'name' => 'Free mail', 'match' => 'gmail.com' ) ), $list['stamp'] );
		$this->assertFalse( $bad[0] );
		$this->assertStringContainsString( 'gmail.com', $bad[1]['message'] );
		$this->assertSame( array(), ZSTOCK_Suppliers::all(), 'nothing of it is saved' );
		$good = $save( array( $one ), $list['stamp'] );
		$this->assertSame( array( $one ), $good[1]['suppliers'] );
		$this->assertFalse( $save( array(), $list['stamp'] )[0], 'a list opened before that change does not write over it' );
		$this->assertFalse( $save( 'not a list', $good[1]['stamp'] )[0] );
		$this->assertSame( array( $one ), ZSTOCK_Suppliers::all() );
		$this->assertTrue( $save( array(), $good[1]['stamp'] )[0], 'emptied on purpose' );
	}

	public function test_a_look_in_the_mail_once_a_minute(): void {
		$tech = $this->with_stock( 'Riley Example', 'zdz_tech' );
		$says = array( 'ok' => false, 'reason' => 'no-mailbox' );
		add_filter( 'zib_supplier_scan', function () use ( &$says ) { return $says; }, 99 );
		$this->assertStringContainsString( 'Connect your mailbox', $this->ask( $tech, 'zstock_look_in_email' )[1]['message'] );
		$says = array( 'ok' => true, 'scanned' => 3, 'created' => 1, 'already' => 0, 'skipped' => 2, 'why' => array( 'statement' => 2 ) );
		$look = $this->ask( $tech, 'zstock_look_in_email' );
		$this->assertTrue( $look[0], 'a look that could not be made did not count' );
		$this->assertStringContainsString( '2 were statements', $look[1]['message'] );
		$this->assertFalse( $this->ask( $tech, 'zstock_look_in_email' )[0] );
		$this->assertTrue( $this->ask( $this->with_stock( 'Sam Example', 'zdz_tech' ), 'zstock_look_in_email' )[0], 'somebody else may' );
	}
}
