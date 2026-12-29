<?php
/**
 * Commission's own copy of the invoices: what is stored, replaced and left alone, the period that is read back, the two
 * searches another app may ask (by estimate, by a salesperson's code), and the mark that only one walk runs at a time. And
 * the ledger: an invoice paid in parts, and the months of a person.
 *
 * @package Zorderz\Tests
 */

final class StatementsCommissionTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		ZCC_Invoice_Copy_Bridge::reset();
		ZCC_Invoice_Copy::$account = '';
		update_option( ZCC_Invoice_Copy::SWITCH_OPTION, 'on' );
		$this->assertTrue( ZCC_Invoice_Copy::ready(), 'the table is there' );
	}

	public function tear_down() {
		ZCC_Invoice_Copy::$account = null;
		parent::tear_down();
	}

	/** An invoice as the billing system answers it. */
	private static function invoice( int $id, array $more = array() ): array {
		return $more + array(
			'id'             => $id,
			'invoiceid'      => $id,
			'invoice_number' => (string) $id,
			'create_date'    => '2026-03-04',
			'date_paid'      => null,
			'v3_status'      => 'sent',
			'status'         => 2,
			'vis_state'      => 0,
			'updated'        => '2026-03-04 10:00:00',
			'organization'   => 'Example Co',
			'notes'          => '',
			'estimateid'     => null,
			'lines'          => array( array( 'name' => '12x24', 'description' => 'Two of them', 'amount' => array( 'amount' => '100.00', 'code' => 'USD' ) ) ),
		);
	}

	private function store( array ...$invoices ): array {
		return array_filter( ZCC_Invoice_Copy::store( $invoices, 'test' ) );
	}

	public function test_an_invoice_is_kept_replaced_and_never_by_an_older_one(): void {
		$this->assertSame( array( 'written' => 2 ), $this->store( self::invoice( 1001 ), self::invoice( 1002, array( 'notes' => "Ring twice \u{1F514}" ) ) ) );
		$this->assertSame( array( 'same' => 2 ), $this->store( self::invoice( 1001 ), self::invoice( 1002, array( 'notes' => "Ring twice \u{1F514}" ) ) ), 'the same again' );
		$paid = self::invoice( 1001, array( 'v3_status' => 'paid', 'date_paid' => '2026-03-09', 'updated' => '2026-03-09 08:00:00' ) );
		$this->assertSame( array( 'written' => 1 ), $this->store( $paid ), 'a newer one' );
		$this->assertSame( array( 'older' => 1 ), $this->store( self::invoice( 1001, array( 'notes' => 'read before it was paid' ) ) ), 'an older one' );
		$this->assertSame( array( 'written' => 1 ), $this->store( self::invoice( 1003, array( 'create_date' => '2026-02-30', 'updated' => '' ) ) ), 'a day that does not exist is kept as no day' );
		$held = ZCC_Invoice_Copy_Bridge::copies( array( 1001, 1002, 1003, 1004 ) );
		$this->assertSame( array( 1001, 1002, 1003 ), array_keys( $held ) );
		$this->assertSame( array( 'paid', '2026-03-09' ), array( $held[1001]['v3_status'], $held[1001]['date_paid'] ) );
		$this->assertSame( "Ring twice \u{1F514}", $held[1002]['notes'] );
		$this->assertNull( $this->value( 'SELECT create_date FROM ' . ZCC_Invoice_Copy::table() . ' WHERE invoice_id = 1003' ) );
	}

	/** Two reads at once: the row is there by the time this one writes. The newer of the two stays, whoever comes last. */
	public function test_a_row_another_request_stored_meanwhile(): void {
		$row = function ( array $more ) {
			return self::call( 'ZCC_Invoice_Copy', 'row_from', 1001, self::invoice( 1001, $more ), 'test' );
		};
		$this->store( self::invoice( 1001, array( 'updated' => '2026-03-05 10:00:00', 'notes' => 'theirs' ) ) );
		$this->assertSame( 0, self::call( 'ZCC_Invoice_Copy', 'update_row', $row( array( 'updated' => '2026-03-04 10:00:00', 'notes' => 'ours, older' ) ) ) );
		$this->assertSame( 1, self::call( 'ZCC_Invoice_Copy', 'update_row', $row( array( 'updated' => '2026-03-05 10:00:00', 'notes' => 'ours, the same second' ) ) ) );
		$this->assertSame( 1, self::call( 'ZCC_Invoice_Copy', 'update_row', $row( array( 'updated' => '2026-03-06 10:00:00', 'create_date' => null, 'notes' => 'ours, newer' ) ) ) );
		$this->assertTrue( self::call( 'ZCC_Invoice_Copy', 'held', 1001 ) );
		$this->assertFalse( self::call( 'ZCC_Invoice_Copy', 'held', 1002 ) );
		$this->assertSame( 'ours, newer', ZCC_Invoice_Copy_Bridge::copies( array( 1001 ) )[1001]['notes'] );
	}

	/** One invoice of two thousand lines is more than 64 KB: the column takes it whole. */
	public function test_a_very_long_invoice(): void {
		$lines = array();
		for ( $i = 0; $i < 2000; $i++ ) {
			$lines[] = array( 'name' => 'Line ' . $i, 'description' => "Größe 12\u{2033} × 24\u{2033}, " . $i, 'qty' => $i );
		}
		$this->assertSame( array( 'written' => 1 ), $this->store( self::invoice( 1001, array( 'lines' => $lines ) ) ) );
		$this->assertSame( $lines, ZCC_Invoice_Copy_Bridge::copies( array( 1001 ) )[1001]['lines'] );
		$this->assertGreaterThan( 65535, (int) $this->value( 'SELECT LENGTH( doc_json ) FROM ' . ZCC_Invoice_Copy::table() ) );
	}

	public function test_a_period_is_read_back_newest_first(): void {
		$this->store(
			self::invoice( 1001, array( 'create_date' => '2026-01-31' ) ),
			self::invoice( 1002, array( 'create_date' => '2026-02-01', 'v3_status' => 'paid' ) ),
			self::invoice( 1003, array( 'create_date' => '2026-02-28' ) ),
			self::invoice( 1004, array( 'create_date' => '2026-02-28', 'v3_status' => 'Paid' ) ),
			self::invoice( 1005, array( 'create_date' => '2026-02-10', 'vis_state' => 1 ) ),
			self::invoice( 1006, array( 'create_date' => '2026-03-01' ) ),
			self::invoice( 1007, array( 'create_date' => '' ) )
		);
		$ids = function ( array $list ) { return array_column( $list, 'id' ); };
		$this->assertSame( array( 1004, 1003, 1002 ), $ids( ZCC_Invoice_Copy::series( '2026-02-01', '2026-02-28' ) ), 'both ends are in it, a deleted one is not' );
		$this->assertSame( array( 1006, 1004, 1003, 1002, 1001 ), $ids( ZCC_Invoice_Copy::series( '', '' ) ) );
		$this->assertSame( array( 1004, 1002 ), $ids( ZCC_Invoice_Copy::series( '2026-02-01', '', 'paid' ) ), 'a status in capitals is the same status' );
		$this->assertSame( 7, ZCC_Invoice_Copy::status()['rows'] );
		$this->assertSame( 0, ZCC_Invoice_Copy::status()['autopaid'] );
	}

	/** Which invoices may come from these estimates: read out of the stored text, wherever the key stands in it. */
	public function test_the_search_by_estimate(): void {
		global $wpdb;
		$this->store(
			self::invoice( 1001, array( 'estimateid' => 111 ) ),
			self::invoice( 1002, array( 'estimateid' => '111' ) ),
			self::invoice( 1003, array( 'estimateid' => 1112 ) ),
			self::invoice( 1004, array( 'about' => array( 'estimateid' => 5 ), 'estimateid' => 111 ) ),
			self::invoice( 1005, array( 'about' => array( 'estimateid' => 5 ), 'estimateid' => 6 ) ),
			self::invoice( 1006, array( 'about' => array( array( 'estimateid' => 5 ), array( 'estimateid' => 6 ) ), 'estimateid' => 111 ) ),
			self::invoice( 1007, array( 'notes' => 'they wrote "estimateid":111 in the note' ) ),
			self::invoice( 1008, array( 'estimateid' => 111, 'vis_state' => 1 ) ),
			self::invoice( 1009, array( 'estimateid' => 111 ) )
		);
		foreach ( array( 1001, 1002, 1003, 1004, 1005, 1006, 1007, 1008 ) as $id ) {
			$this->put( 'zana_ledger_invoices', array( 'invoice_id' => $id, 'inv_date' => '2026-03-04', 'synced_at' => '2026-03-05 00:00:00' ) );
		}
		$this->put( 'zana_ledger_invoices', array( 'invoice_id' => 1009, 'inv_date' => '2024-03-04', 'outstanding' => '10.00', 'synced_at' => '2026-03-05 00:00:00' ) );
		$found = ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 111 ), '2026-01-01' );
		sort( $found );
		$this->assertSame( array( '1001', '1002', '1004', '1006', '1009' ), $found, 'an old one that is still owed is among them' );
		$wpdb->update( self::t( 'zana_ledger_invoices' ), array( 'outstanding' => 0 ), array( 'invoice_id' => 1009 ) );
		$this->assertNotContains( '1009', ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 111 ), '2026-01-01' ) );
		$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::estimate_candidates( array( 9 ), '2026-01-01' ) );
	}

	/** Which invoices may name a salesperson's code: more than asked for is allowed, one too few is not. */
	public function test_the_search_by_code(): void {
		$line = function ( string $text ) { return array( 'lines' => array( array( 'name' => 'Location', 'description' => $text ) ) ); };
		$this->store(
			self::invoice( 1001, $line( '12 Sample St, Springfield (AB)' ) ),
			self::invoice( 1002, $line( '12 Sample St, Springfield (ab)' ) ),
			self::invoice( 1003, $line( "12 Sample St\nSubmitted by: ab" ) ),
			self::invoice( 1004, $line( 'Submitted by: Alex. A cabin at the lake, 100% oak_wood' ) ),
			self::invoice( 1005, $line( 'nothing of the kind' ) ),
			self::invoice( 1006, $line( '12 Sample St (AB/CD)' ) )
		);
		$found = ZCC_Invoice_Copy_Bridge::code_candidates( 'AB' );
		$this->assertSame( array(), array_diff( array( '1001', '1002', '1003', '1006' ), $found ) );
		$this->assertNotContains( '1005', $found );
		$this->assertContains( '1006', ZCC_Invoice_Copy_Bridge::code_candidates( 'CD' ) );
		$this->assertSame( array(), ZCC_Invoice_Copy_Bridge::code_candidates( 'ZZ' ) );
	}

	/** One walk at a time; the mark of one that was stopped is taken over, and nobody lets go of another's. */
	public function test_only_one_walk_runs_at_a_time(): void {
		global $wpdb;
		$held = function () { return $this->value( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", ZCC_Invoice_Copy::LOCK_OPTION ); };
		$this->assertTrue( self::call( 'ZCC_Invoice_Copy', 'lock' ) );
		$mine = $held();
		$this->assertFalse( self::call( 'ZCC_Invoice_Copy', 'lock' ), 'a second one has to wait' );
		$this->assertSame( $mine, $held() );
		self::call( 'ZCC_Invoice_Copy', 'unlock' );
		$this->assertNull( $held() );
		$old = ( time() - 86400 ) . '.111111';
		$this->put( 'options', array( 'option_name' => ZCC_Invoice_Copy::LOCK_OPTION, 'option_value' => $old, 'autoload' => 'no' ) );
		$this->assertTrue( self::call( 'ZCC_Invoice_Copy', 'lock' ), 'left behind yesterday' );
		$wpdb->update( $wpdb->options, array( 'option_value' => $old ), array( 'option_name' => ZCC_Invoice_Copy::LOCK_OPTION ) );
		self::call( 'ZCC_Invoice_Copy', 'unlock' );
		$this->assertSame( $old, $held(), 'a mark that is not ours stays' );
	}

	public function test_the_newest_calculations(): void {
		$uid = $this->person( 'Alex Reed' );
		foreach ( array( 2, 3 ) as $n ) {
			ZCC_Audit::log_calculation( array( 'summary' => array( 'invoice_count' => $n, 'total_commission' => 10.5 * $n, 'commission_rate' => '10%' ), 'invoices' => array() ), 1, $uid, '2026-02-01', '2026-02-28' );
		}
		$rows = ZCC_Audit::recent( 1 );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( 3, 31.5, $uid ), array( (int) $rows[0]['invoice_count'], (float) $rows[0]['total_commission'], (int) $rows[0]['target_user_id'] ), 'the newest first' );
		$this->assertLessThan( 120, abs( time() - (int) $rows[0]['at'] ), 'the time it was worked out, whatever the server\'s clock' );
	}

	/* ── the ledger: an invoice paid in parts ── */

	/**
	 * "Errors and omissions", from the records themselves: a sale that two months have, one with its discount added, one that is
	 * gone, one paid since the page was opened, and one locked for somebody else; then the marks. A record that cannot be read
	 * is never "nothing found".
	 */
	public function test_errors_and_omissions(): void {
		global $wpdb;
		$alex  = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Alex Reed' ) );
		$sam   = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Sam Moss' ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Robin' ) );
		foreach ( array( $alex => 'AR', $sam => 'SM' ) as $uid => $code ) {
			update_user_meta( $uid, 'zdz_user_initials', $code );
			update_user_meta( $uid, ZDZ_Compensation::META_STRUCTURE, 'flat_rate' );
			update_user_meta( $uid, ZDZ_Compensation::META_RATE, '10' );
		}
		ZDZ_Compensation::flush_code_cache();
		$row  = static function ( int $id, array $more = array() ): array { return $more + array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'customer_name' => 'Example Co', 'date_paid' => '', 'outstanding' => 40, 'commission_amount' => 10, 'gross_billed' => 100, 'net_billed' => 100, 'net_commissionable' => 100, 'lines' => array( array( 'description' => '12x24 Two of them', 'amount' => 100, 'commissionable' => true, 'cogs' => 0 ) ) ); };
		$page = function ( string $from, string $to, string $made, array $rows, array $flags = array() ) use ( $alex, $admin, $wpdb ): int {
			$id = ZCC_Audit::log_calculation( array( 'summary' => array( 'invoice_count' => count( $rows ), 'total_commission' => array_sum( array_column( $rows, 'commission_amount' ) ) ), 'invoices' => $rows, 'flags' => $flags ), $admin, $alex, $from, $to );
			$this->assertGreaterThan( 0, $id );
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZCC_Audit::table_name() . ' SET computed_at = %s WHERE id = %d', $made, $id ) ); // phpcs:ignore WordPress.DB
			return $id;
		};
		$long = array_fill( 0, 900, array( 'invoice' => '7001', 'description' => 'Lamp', 'reason' => str_repeat( 'x', 90 ), 'severity' => 'info' ) );
		$page( '2026-02-01', '2026-02-28', '2026-03-02 18:00:00', array( $row( 7001 ), $row( 7002, array( 'date_paid' => '2026-02-10', 'outstanding' => 0, 'discount_amount' => -20, 'net_billed' => 120, 'net_commissionable' => 120, 'commission_amount' => 12 ) ), $row( 7003 ) ), $long );
		$page( '2026-02-14', '2026-02-20', '2026-03-02 18:05:00', array( $row( 7004 ) ) );
		foreach ( array( '10', '20', '30', '40' ) as $minute ) { $page( '2026-04-01', '2026-04-30', "2026-05-01 18:{$minute}:00", array( $row( 7001, array( 'date_paid' => '2026-04-09', 'outstanding' => 0 ) ) ) ); }
		$page( '2026-03-01', '2026-04-30', '2026-05-02 18:00:00', array( $row( 7001, array( 'month' => '2026-04', 'date_paid' => '2026-04-09', 'outstanding' => 0 ) ) ) );
		$paid = static function ( int $id, string $day, string $code = 'AR', array $more = array() ): array { return self::invoice( $id, $more + array( 'v3_status' => 'paid', 'date_paid' => $day, 'create_date' => '2026-02-08', 'notes' => "({$code})", 'amount' => array( 'amount' => '100.00', 'code' => 'USD' ), 'outstanding' => array( 'amount' => '0.00' ), 'paid' => array( 'amount' => '100.00' ) ) ); };
		$this->store( $paid( 7001, '2026-04-09' ), $paid( 7002, '2026-02-10', 'AR', array( 'discount_total' => array( 'amount' => '-20.00' ) ) ), $paid( 7005, '2026-04-20' ), $paid( 7006, '2026-02-09', 'SM' ), $paid( 7007, '2026-04-21', 'AR', array( 'vis_state' => 1 ) ) );
		ZCC_Ledger::upsert_entry( $alex, '2026-02', array( 'invoice_id' => 7006, 'invoice_number' => '7006', 'customer_name' => 'Example Co', 'gross_billed' => 100, 'net_commissionable' => 100, 'commission_amount' => 10, 'date_completed' => '2026-02-08', 'lines' => array() ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZCC_Ledger::table_name() . " SET status = 'finalized', finalized_by = %d, finalized_at = '2026-03-01 18:00:00' WHERE invoice_id = 7006", $admin ) ); // phpcs:ignore WordPress.DB
		ZCC_Ledger::upsert_entry( $alex, '2026-05', array( 'invoice_id' => 7002, 'invoice_number' => '7002', 'gross_billed' => 100, 'net_commissionable' => 100, 'commission_amount' => 10, 'date_completed' => '2026-02-08', 'lines' => array() ) );   // a draft is no lock
		$look = static function ( bool $whole ): array {
			ZCC_Errors::flush();
			return array_column( $whole ? ZCC_Errors::compare( ZCC_Errors::people(), ZCC_Errors::pages(), self::call( 'ZCC_Errors', 'locks' ), self::call( 'ZCC_Errors', 'docs', array( 7001, 7002, 7003, 7006 ), '2026-02-01' ), true, '2026-09' ) : ZCC_Errors::scan()['items'], null, 'key' );
		};

		// The copy has not caught up: what rests on something missing is not said.
		$got = $look( false );
		$this->assertSame( array( "twice|{$alex}|7001", "discount|{$alex}|7002", "wrong_person|{$alex}|7006|2026-02" ), array_keys( $got ) );
		$this->assertSame( array( 'Alex Reed', 10.0, 'February 2026 and April 2026' ), array( $got[ "twice|{$alex}|7001" ]['name'], $got[ "twice|{$alex}|7001" ]['diff'], $got[ "twice|{$alex}|7001" ]['when'] ) );
		$this->assertStringContainsString( 'Sam Moss', $got[ "wrong_person|{$alex}|7006|2026-02" ]['why'] );
		$this->assertSame( array( 5, false ), array( ZCC_Errors::scan()['pages'], ZCC_Errors::scan()['copy']['ok'] ), 'two months of one calculation, the first and the last of four that say the same, and not the week' );
		$this->assertSame( 2, ZCC_Errors::open_count(), 'the ones about money' );
		// And whole.
		$this->assertSame( array( "twice|{$alex}|7001", "discount|{$alex}|7002", "unpaid|{$alex}|7003", "missed|{$alex}|7005", "wrong_person|{$alex}|7006|2026-02" ), array_keys( $look( true ) ) );

		// One of them, beside the invoice; the billing system does not answer, so it is the copy, and says so.
		ZCC_Invoice_View::$read = static function () { throw new RuntimeException( 'down' ); };
		$one                    = ZCC_Errors::detail( "twice|{$alex}|7001" );
		$this->assertStringContainsString( 'own copy of the invoice', $one['message'] );
		$this->assertSame( array( 2, 1, 'Example Co' ), array( count( $one['timeline'] ), count( $one['lines'] ), $one['doc']['billed_to'][0] ) );
		ZCC_Invoice_View::$read = static function ( string $number ) use ( $paid ) { return '7006' === $number ? $paid( 7006, '2026-02-09', 'SM' ) : null; };
		$found                  = ZCC_Errors::lookup( '#07006' );
		$this->assertSame( array( true, '', array( 'Counted for the wrong person (Alex Reed)' ) ), array( $found['ok'], $found['message'], $found['found'] ) );
		$this->assertFalse( ZCC_Errors::lookup( '7999' )['ok'] );
		$this->assertFalse( ZCC_Errors::lookup( 'see the paper file' )['ok'] );
		$this->assertNull( ZCC_Errors::detail( 'twice|1|1' ) );
		ZCC_Invoice_View::$read = null;

		// The marks, and who may ask.
		wp_set_current_user( $admin );
		$ask = static function ( string $method, array $with ): WP_REST_Response {
			$r = new WP_REST_Request( $method, '/' . ZCC_REST_NS . '/commission/errors' );
			$r->set_query_params( $with );
			return rest_get_server()->dispatch( $r );
		};
		$key = "twice|{$alex}|7001";
		$is  = static function ( WP_REST_Response $r ) use ( $key ): array { return array_column( $r->get_data()['items'], null, 'key' )[ $key ]; };
		$got = $is( $ask( 'POST', array( 'key' => $key, 'state' => 'settled', 'note' => 'Taken off in <b>June</b>' ) ) );
		$this->assertSame( array( false, 'Settled by hand', 'Taken off in June', 'Robin' ), array( $got['open'], $got['mark']['label'], $got['mark']['note'], $got['mark']['who'] ) );
		$this->assertArrayNotHasKey( 'seen', $got );
		$this->assertSame( 1, ZCC_Errors::open_count() );
		$this->assertTrue( $is( $ask( 'POST', array( 'key' => $key, 'state' => '' ) ) )['open'] );
		$ask( 'POST', array( 'kind' => 'twice', 'uid' => (string) $alex, 'state' => 'looked' ) );
		$this->assertSame( array( $key ), array_keys( ZCC_Errors::marks() ), 'all of one kind and one person' );
		$this->assertSame( array( 404, 404 ), array( $ask( 'POST', array( 'key' => 'twice|1|1', 'state' => 'looked' ) )->get_status(), $ask( 'POST', array( 'key' => $key, 'state' => 'wrong' ) )->get_status() ) );
		wp_set_current_user( $alex );
		$this->assertSame( array( 403, 403 ), array( $ask( 'GET', array() )->get_status(), $ask( 'POST', array( 'key' => $key, 'state' => '' ) )->get_status() ) );

		// A table that cannot be read.
		wp_set_current_user( $admin );
		$this->means_fault( '/no_such_table/' );
		$broken = static function ( $q ) { return str_replace( ZCC_Ledger::table_name(), 'no_such_table', $q ); };
		add_filter( 'query', $broken );
		$show = $wpdb->suppress_errors( true );
		$bad  = $ask( 'GET', array( 'fresh' => '1' ) );
		$wpdb->suppress_errors( $show );
		remove_filter( 'query', $broken );
		$this->assertSame( array( 424, 'zcc_unreadable' ), array( $bad->get_status(), $bad->get_data()['code'] ) );
		$this->assertSame( 200, $ask( 'GET', array( 'fresh' => '1' ) )->get_status() );
	}

	private function part( int $no, float $from, float $to, float $sum, string $month, int $invoice = 1001 ): string {
		return ZCC_Ledger::upsert_entry( 501, $month, array( 'invoice_id' => $invoice, 'invoice_number' => (string) $invoice, 'date_completed' => '2026-03-02', 'part_no' => $no, 'share_from' => $from, 'share_to' => $to, 'gross_billed' => 100, 'net_attributed' => 90, 'commission_amount' => $sum, 'lines' => array( array( 'description' => 'Widget' ) ) ) );
	}

	public function test_an_invoice_has_a_row_for_each_part_and_a_locked_one_is_never_written(): void {
		$this->assertSame( array( 'inserted', 'updated', 'updated' ), array( $this->part( 0, 0, 0.3, 30, '2026-03' ), $this->part( 0, 0, 0.333333, 33.33, '2026-03' ), $this->part( 0, 0, 0.333333, 33.33, '2026-03' ) ), 'the same again is an update that changes nothing' );
		$this->assertSame( 1, ZCC_Ledger::finalize_invoices( 501, array( 1001 ), 1 ) );
		$this->assertSame( 'locked', $this->part( 0, 0, 1, 100, '2026-03' ) );
		$this->assertSame( array( 1001 => array( 'invoice_number' => '1001', 'date_completed' => '2026-03-02', 'last' => '2026-03', 'share_to' => 0.333333 ) ), ZCC_Ledger::open_shares( 501, '2026-04' ) );
		$this->assertSame( array(), ZCC_Ledger::open_shares( 501, '2026-03' ), 'not for the month that locked it' );
		$this->assertSame( array(), ZCC_Ledger::open_shares( 502, '2026-04' ) );
		$this->assertSame( 'inserted', $this->part( 1, 0.333333, 1, 66.67, '2026-04' ) );
		$this->assertSame( array( 1001 => array( 'status' => 'draft', 'period_key' => '2026-04' ) ), ZCC_Ledger::rows_for_invoices( 501, array( 1001 ) ), 'the newest part' );
		$this->assertSame( 1, ZCC_Ledger::finalize_invoices( 501, array( 1001 ), 1 ) );
		$this->assertSame( array(), ZCC_Ledger::open_shares( 501, '2026-12' ), 'all of it is locked' );
		$parts = ZCC_Ledger::parts_for_invoices( 501, array( 1001 ) )[1001];
		$this->assertSame( array( array( 0, 0.0, 0.333333, 33.33 ), array( 1, 0.333333, 1.0, 66.67 ) ), array_map( static function ( $p ) { return array( $p['part_no'], $p['share_from'], $p['share_to'], $p['commission_amount'] ); }, $parts ) );
	}

	public function test_the_months_of_a_person(): void {
		$this->part( 0, 0, 1, 10.10, '2026-02', 1001 );
		$this->part( 0, 0, 1, 20.20, '2026-02', 1002 );
		ZCC_Ledger::finalize_invoices( 501, array( 1001 ), 1 );
		$this->part( 0, 0, 1, 40, '2026-03', 1003 );
		ZCC_Ledger::record_month_lock( 501, '2026-02', array( 'by_name' => 'Pat', 'at' => 1770000000 ) );
		$this->assertSame(
			array(
				array( 'month' => '2026-03', 'invoices' => 1, 'locked' => 0, 'commission' => 0.0, 'by_name' => '', 'at' => 0 ),
				array( 'month' => '2026-02', 'invoices' => 2, 'locked' => 1, 'commission' => 10.1, 'by_name' => 'Pat', 'at' => 1770000000 ),
			),
			ZCC_Ledger::months( 501 )
		);
		$this->assertSame( array( '2026-03' ), array_column( ZCC_Ledger::months( 501, 1 ), 'month' ) );
	}

	/* ── what things cost, and an item that is another one on some jobs ── */

	public function test_the_history_of_a_cost(): void {
		$uid = $this->person( 'Alex Reed' );
		foreach ( array( 'test-lamp' => 'Test lamp', 'test-shelf' => 'Test shelf' ) as $id => $name ) {
			$this->assertTrue( ZDZ_Item_Engine::save_item( array( 'id' => $id, 'display_name' => $name, 'subtype' => 'test-home', 'subtype_label' => 'Home & hall' ) ) );
		}
		$this->assertSame( array( 'ok' => true ), ZCC_Cost_Book::save( 'test-lamp', array( 'kind' => 'each', 'cost' => '12.5' ), $uid ) );
		$this->assertSame( array( 'ok' => true ), ZCC_Cost_Book::save( 'test-shelf', array( 'kind' => 'percent', 'percent' => '40' ), $uid ) );
		ZCC_Cost_Book::remove( 'test-lamp', $uid );
		$all = ZCC_Cost_Log::recent();
		$this->assertSame( array( 'test-lamp', 'test-shelf', 'test-lamp' ), array_column( $all, 'item_id' ), 'the newest first' );
		$this->assertSame( array( null, array( 'cost_type' => 'per_unit', 'cost' => 12.5 ) ), array( $all[0]['now'], $all[0]['was'] ) );
		$this->assertLessThan( 120, abs( time() - $all[0]['at'] ) );
		$this->assertSame( array( $uid, 'screen' ), array( $all[1]['by'], $all[1]['how'] ) );
		$this->assertCount( 2, ZCC_Cost_Log::recent( 'test-lamp' ) );
	}

	public function test_costs_leave_the_catalog_and_everything_else_of_it_stays(): void {
		ZDZ_Item_Engine::save_item( array( 'id' => 'test-lamp', 'display_name' => 'Test lamp', 'subtype' => 'test-home', 'subtype_label' => 'Home & hall', 'attributes' => array( 'cost' => 12, 'brand' => 'Example Brand' ) ) );
		$this->assertSame( 1, ZCC_Cost_Book::move_catalog_costs( 1 ) );
		$this->assertSame( array( 'brand' => 'Example Brand' ), ZDZ_Item_Engine::get( 'test-lamp' )['attributes'] );
		$this->assertContains( 'Home & hall', array_column( ZDZ_Item_Engine::subtypes(), 'label' ), 'the name of its kind too' );
		$this->assertSame( array( 'moved', 12 ), array( ZCC_Cost_Log::recent()[0]['how'], ZCC_Cost_Log::recent()[0]['now']['cost'] ) );
		$this->assertSame( 24.0, ZCC_Cost_Book::resolve_cost_detailed( 'test-lamp', 2 )['cost'] );
	}

	public function test_the_rows_of_when_the_job_says_more(): void {
		foreach ( array( 'test-lamp' => 'Test lamp', 'test-pond-lamp' => 'Test pond lamp', 'test-shelf' => 'Test shelf' ) as $id => $name ) {
			ZDZ_Item_Engine::save_item( array( 'id' => $id, 'display_name' => $name, 'attributes' => array( 'brand' => 'Example Brand' ) ) );
		}
		$row = static function ( string $item, string $says, string $is ): array { return array( 'item' => $item, 'says' => $says, 'is' => $is ); };
		$this->assertSame( 'Saved.', ZCC_Job_Rules::take( array( $row( 'test-lamp', 'Pond, lake', 'test-pond-lamp' ), $row( '', 'x', 'y' ) ) ) );
		$this->assertSame( array( 'brand' => 'Example Brand', 'on_job' => array( array( 'says' => array( 'pond', 'lake' ), 'is' => 'test-pond-lamp' ) ) ), ZDZ_Item_Engine::get( 'test-lamp' )['attributes'] );
		$this->assertStringContainsString( 'not the rows of: Test shelf', ZCC_Job_Rules::take( array( $row( 'test-lamp', 'pond', 'test-pond-lamp' ), $row( 'test-shelf', '', 'test-lamp' ) ) ) );
		$this->assertCount( 1, ZCC_Job_Rules::rows() );
		$this->assertSame( 'Saved.', ZCC_Job_Rules::take( array() ) );
		$this->assertSame( array( array(), array( 'brand' => 'Example Brand' ) ), array( ZCC_Job_Rules::rows(), ZDZ_Item_Engine::get( 'test-lamp' )['attributes'] ) );
	}

	/** What is said of an item is kept with it, and nothing else of it is lost; a line that holds it is found in the open months. */
	public function test_the_facts_of_an_item_and_the_open_months_with_it(): void {
		foreach ( array( 'test_lamp' => 'Test lamp', 'test-dimmer' => 'Test dimmer' ) as $id => $name ) {
			ZDZ_Item_Engine::save_item( array( 'id' => $id, 'display_name' => $name, 'attributes' => array( 'brand' => 'Example Brand' ) ) );
		}
		$id = (string) array_key_first( array_filter( ZDZ_Item_Engine::all(), static function ( $i ) { return 'Test lamp' === $i['display_name']; } ) );
		$this->assertSame( '', ZCC_Goods_Admin::take_item( $id, array( 'from' => '100', 'only_with' => 'Lamp', 'rows' => array( array( 'says' => 'dimmer', 'then' => 'each', 'item' => 'test-dimmer' ), array( 'says' => '', 'item' => '' ) ) ) ) );
		$this->assertSame( array( 'brand' => 'Example Brand', 'sold_new' => array( 'from' => 100 ), 'only_with' => array( 'lamp' ), 'on_line' => array( array( 'says' => array( 'dimmer' ), 'adds' => 'test-dimmer', 'each' => true ) ) ), array_replace( array( 'brand' => '', 'sold_new' => 0, 'only_with' => 0, 'on_line' => 0 ), ZDZ_Item_Engine::get( $id )['attributes'] ) );
		$this->assertSame( '', ZCC_Goods_Admin::take_item( $id, array() ) );
		$this->assertSame( array( 'brand' => 'Example Brand' ), ZDZ_Item_Engine::get( $id )['attributes'], 'empty fields take them out again' );

		$row = static function ( int $invoice, string $month, string $item ): void {
			ZCC_Ledger::upsert_entry( 501, $month, array( 'invoice_id' => $invoice, 'invoice_number' => (string) $invoice, 'lines' => array( array( 'description' => 'x', 'amount' => 100, 'item_id' => $item, 'quantity' => 2 ) ) ) );
		};
		$row( 1001, '2026-02', $id );
		$row( 1002, '2026-03', $id );
		$row( 1003, '2026-03', $id . 'x' );
		$row( 1004, '2026-01', $id );
		ZCC_Ledger::finalize_invoices( 501, array( 1004 ), 1 );
		$this->assertSame( array( '2026-02' => 1, '2026-03' => 1 ), array_map( static function ( $m ) { return $m['invoices']; }, ZCC_Cost_Effect::open_lines( $id )['months'] ) );
		$this->assertCount( 1, ZCC_Ledger::open_rows( '"' . $id . '"', 1 ) );
		$this->assertSame( array( true, false ), array( ZCC_Ledger::has_months_before( '2026-02' ), ZCC_Ledger::has_months_before( '2026-01' ) ) );
	}

	/** The key of older versions let an invoice have one row only. It is gone on a site that was updated, and its rows stand for whole invoices. */
	public function test_a_site_from_before_can_pay_in_parts(): void {
		global $wpdb;
		foreach ( ZDZ_Test_Site::$old as $prefix ) {
			$keys = array_unique( array_column( (array) $wpdb->get_results( "SHOW INDEX FROM {$prefix}zcc_commission_ledger", ARRAY_A ), 'Key_name' ) );
			$this->assertContains( 'uk_user_invoice_part', $keys, $prefix );
			$this->assertNotContains( 'uk_user_invoice', $keys, $prefix );
			$this->assertSame( 0, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$prefix}zcc_commission_ledger WHERE part_no <> 0 OR share_from <> 0 OR share_to <> 1" ) );
			$types = array_column( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$prefix}zcc_audit_log", ARRAY_A ), 'Type', 'Field' );
			$this->assertSame( 'longtext', strtolower( (string) $types['flags_json'] ), 'what a year of a busy business asks is more than 64 KB' );
		}
	}

	/** Whose sale it is by the estimate behind an invoice, and whom a month locked it for, in one question each. */
	public function test_the_estimate_behind_an_invoice_and_the_months_that_hold_it(): void {
		global $wpdb;
		$alex = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Alex Example', 'user_email' => 'alex@example.com' ) );
		$sam  = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Sam Example', 'user_email' => 'sam@example.com' ) );
		foreach ( array( $alex, $sam ) as $uid ) {
			ZDZ_Compensation::save_plan( $uid, array( 'structure' => 'flat_rate', 'rate_percent' => 10 ) );
		}
		$estimate = static function ( int $by, array $is ) use ( $wpdb ): void {
			$wpdb->insert( ZEST_DB::estimates_table(), $is + array( 'doc_type' => 'estimate', 'doc_number' => 'D' . wp_rand(), 'created_by' => $by, 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '' ) );
		};
		$estimate( $alex, array( 'billing_invoice_id' => '1001' ) );
		$estimate( $sam, array( 'billing_doc_num' => 'E-2' ) );
		$estimate( $sam, array( 'billing_invoice_id' => '1003', 'pv_test' => 5 ) );   // a test
		$inv = static function ( int $id, string $estimate = '' ): array {
			return ZCC_FreshBooks::normalize_invoice( self::invoice( $id, array( 'estimate_number' => $estimate, 'date_paid' => '2026-03-05', 'v3_status' => 'paid' ) ) );
		};
		$all = array( $inv( 1001 ), $inv( 1002, 'E-2' ), $inv( 1003 ) );
		$who = static function () use ( $all ): array {
			ZCC_Attribution::flush();
			return array_map( static function ( $i ) { return ZCC_Attribution::resolve( $i, 'sale' )['people']; }, $all );
		};
		$this->assertSame( array( array(), array(), array() ), $who() );

		ZDZ_Compensation::save_settings( array( 'attribution' => array( 'source' => 'code_or_estimate' ) ) );
		$this->assertSame( array( array( $alex ), array( $sam ), array() ), $who() );
		$n = $wpdb->num_queries;
		ZCC_Attribution::flush();
		ZCC_Attribution::ready( $all );
		$this->assertLessThanOrEqual( 6, $wpdb->num_queries - $n );

		ZCC_Calc_Engine::calculate( ZCC_Attribution::partition( $all, $alex )['matched'], $alex, '2026-03' );
		$this->assertSame( array(), ZCC_Ledger::locked_for( array( 1001, 1002 ) ), 'a draft locks nothing' );
		ZCC_Ledger::finalize_invoices( $alex, array( 1001 ), 1 );
		$this->assertSame( array( 1001 => array( $alex ) ), ZCC_Ledger::locked_for( array( 1001, 1002, 0 ) ) );
		$this->assertSame( array( '1001', null, null ), array( ZCC_Ledger::get_entry_by_number( $alex, '0001001' )['invoice_number'] ?? null, ZCC_Ledger::get_entry_by_number( $alex, '001' ), ZCC_Ledger::get_entry_by_number( $sam, '1001' ) ), 'by its number, with or without zeros before it, and only one\'s own' );
		$wpdb->update( ZEST_DB::estimates_table(), array( 'created_by' => $sam ), array( 'billing_invoice_id' => '1001' ) );
		ZCC_Attribution::flush();
		$this->assertSame( 'locked_for_another', ZCC_Attribution::resolve( $all[0], 'sale' )['reason'] );
	}

	/** A sale in question on a real database: its draft goes, a locked row stays, and a decision brings it back. */
	public function test_a_sale_in_question_leaves_the_ledger_and_comes_back_when_it_is_settled(): void {
		$alex = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Alex Example', 'user_email' => 'alex@example.com' ) );
		$sam  = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => 'Sam Example', 'user_email' => 'sam@example.com' ) );
		foreach ( array( $alex, $sam ) as $uid ) {
			ZDZ_Compensation::save_plan( $uid, array( 'structure' => 'flat_rate', 'rate_percent' => 10 ) );
		}
		$inv  = ZCC_FreshBooks::normalize_invoice( self::invoice( 1001, array( 'date_paid' => '2026-03-05', 'v3_status' => 'paid' ) ) );
		$calc = static function ( int $uid, array $codes ) use ( $inv ): array {
			ZCC_Held::flush();
			return ZCC_Calc_Engine::calculate( array( array( 'attribution' => array( 'people' => array( $uid ), 'codes' => $codes, 'source' => 'document_code' ) ) + $inv ), $uid, '2026-03' );
		};
		$rows = static function ( int $uid ): array { return array_column( ZCC_Ledger::get_period( $uid, '2026-03' ), 'status' ); };
		$calc( $alex, array() );
		$calc( $sam, array() );
		$this->assertSame( array( array( 'draft' ), array( 'draft' ) ), array( $rows( $alex ), $rows( $sam ) ) );
		ZCC_Ledger::finalize_invoices( $alex, array( 1001 ), 1 );

		$c = $calc( $sam, array() );
		$this->assertSame( array( array( 'locked_for_other' ), 0, array(), array( 'finalized' ) ), array( ZCC_Held::kinds( $c['held'][0]['questions'] ), count( $c['invoices'] ), $rows( $sam ), $rows( $alex ) ) );
		$this->assertTrue( ZCC_Held::decide( ZCC_Held::key( $sam, 1001 ), 'pay', $c['held'][0]['asked'], 1 ) );
		$this->assertSame( array( array(), 1, array( 'draft' ) ), array( ( $c = $calc( $sam, array() ) )['held'], count( $c['invoices'] ), $rows( $sam ) ) );
		$this->assertTrue( ZCC_Held::decide( ZCC_Held::key( $sam, 1001 ), 'back', '', 1 ) );
		$this->assertCount( 1, $calc( $sam, array() )['held'] );
		$this->assertSame( array( 'finalized' ), $rows( $alex ) );
	}

	/** A sale given by hand is given to a person, on a site that was updated too, and who shared a locked sale is read back. */
	public function test_a_sale_is_given_to_a_person_and_a_locked_one_says_who_shared_it(): void {
		global $wpdb;
		foreach ( ZDZ_Test_Site::$old as $prefix ) {
			$this->assertSame( array(), array_diff( array( 'user_id', 'over_codes' ), array_column( (array) $wpdb->get_results( "SHOW COLUMNS FROM {$prefix}zcc_rep_overrides", ARRAY_A ), 'Field' ) ), $prefix );
		}
		$people = array();
		foreach ( array( 'AL' => 'Alex Leaf', 'JO' => 'Jordan Oak' ) as $code => $name ) {   // the code is the first letters of the name
			$people[ $code ] = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => $name, 'user_email' => strtolower( $code ) . '@example.com' ) );
			ZDZ_Compensation::save_plan( $people[ $code ], array( 'structure' => 'flat_rate', 'rate_percent' => 10 ) );
		}
		$again = static function (): void {   // as the next request would find it
			$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' );
			$memo->setAccessible( true );
			$memo->setValue( null, array() );
			ZDZ_Compensation::flush_code_cache();
		};
		$again();
		$this->assertSame( array( 'ok' => true, 'user_id' => $people['JO'] ), ZCC_Rep_Overrides::assign( 1001, 'jo', 1, '1001', array( 'ZZ', 'AL' ) ) );
		$this->assertSame( array( 'code' => 'JO', 'user_id' => $people['JO'], 'over' => 'AL/ZZ' ), ZCC_Rep_Overrides::given( 1001 ) );
		$inv = ZCC_FreshBooks::normalize_invoice( self::invoice( 1001, array( 'date_paid' => '2026-03-05', 'v3_status' => 'paid', 'lines' => array( array( 'name' => 'Table (AL/ZZ)', 'description' => '', 'amount' => array( 'amount' => '100.00', 'code' => 'USD' ) ) ) ) ) );
		$who = ZCC_Attribution::resolve( $inv, 'sale' );
		$this->assertSame( array( 'override', array( $people['JO'] ) ), array( $who['source'], $who['people'] ) );
		wp_update_user( array( 'ID' => $people['JO'], 'display_name' => 'Jordan Xample' ) );
		$again();
		$this->assertSame( array( $people['JO'], 'JX' ), array( ZCC_Attribution::given( 1001 )['user_id'], ZCC_Attribution::given_code( 1001 ) ), 'the person, with the code they have now' );
		ZCC_Rep_Overrides::assign( 1001, 'AL', 1, '1001' );
		$this->assertSame( array( 'code' => 'AL', 'user_id' => $people['AL'], 'over' => '' ), ZCC_Rep_Overrides::given( 1001 ), 'given to another person: the same row' );
		$this->assertCount( 1, ZCC_Rep_Overrides::rows() );
		ZCC_Rep_Overrides::remove( 1001 );
		$this->assertNull( ZCC_Rep_Overrides::given( 1001 ) );

		$row = array( 'invoice_id' => 1002, 'net_commissionable' => 100, 'net_attributed' => 50, 'commission_amount' => 5, 'is_shared' => true, 'salesperson_codes' => array( 'AL', 'JX' ), 'split' => array( 'shares' => array(
			array( 'code' => 'JX', 'party_id' => $people['JO'], 'share_label' => '', 'commission_amount' => 5 ), array( 'code' => 'AL', 'party_id' => $people['AL'], 'share_label' => '', 'commission_amount' => 5 ) ) ) );
		ZCC_Ledger::upsert_entry( $people['AL'], '2026-03', $row );
		ZCC_Ledger::upsert_entry( $people['AL'], '2026-03', array( 'invoice_id' => 1003, 'is_shared' => false ) + $row );
		ZCC_Ledger::finalize_invoices( $people['AL'], array( 1002, 1003 ), 1 );
		$both = array_values( $people );
		sort( $both );
		$this->assertSame( array( 1002 => array( $people['AL'] => array( 'with' => $both, 'sum' => 5.0 ) ), 1003 => array( $people['AL'] => array( 'with' => array( $people['AL'] ), 'sum' => 5.0 ) ) ), ZCC_Ledger::locked_shares( array( 1002, 1003 ) ) );
		$this->assertSame( array( true, false ), array( ZCC_Ledger::ever_locked( $people['AL'] ), ZCC_Ledger::ever_locked( $people['JO'] ) ) );
	}

	/** Whose a code was, on the hooks of a real profile: the letters come from the name, and are noted before the name is changed. */
	public function test_a_code_is_remembered_before_a_name_or_a_plan_is_changed(): void {
		$again = static function (): void {
			$memo = new ReflectionProperty( 'ZDZ_Party', 'memo' );
			$memo->setAccessible( true );
			$memo->setValue( null, array() );
			ZDZ_Compensation::flush_code_cache();
		};
		$again();   // a request remembers its people; this one is not the test before
		delete_option( ZCC_Shared_Code::OPTION );
		$ids = array();
		foreach ( array( 'Alex Leaf', 'Alma Lind' ) as $name ) {
			$ids[] = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => $name, 'user_email' => strtolower( str_replace( ' ', '', $name ) ) . '@example.com' ) );
			ZDZ_Compensation::save_plan( end( $ids ), array( 'structure' => 'flat_rate', 'rate_percent' => 10 ) );
		}
		$again();
		wp_update_user( array( 'ID' => $ids[1], 'display_name' => 'Alma Berg' ) );   // nobody has opened Commission yet
		$again();
		ZCC_Shared_Code::note();
		$spans = ZCC_Shared_Code::all()['codes'];
		$this->assertSame( $ids, $spans['AL'][ count( $spans['AL'] ) - 2 ]['people'], 'they shared it until now' );
		$this->assertSame( array( array( $ids[0] ), '' ), array( end( $spans['AL'] )['people'], end( $spans['AL'] )['until'] ) );
		$this->assertSame( array( $ids[1] ), end( $spans['AB'] )['people'] );
		$this->assertSame( array( $ids[1] ), ZCC_Shared_Code::others( 'AL', $ids[0], current_time( 'Y-m-d' ) ) );
		delete_user_meta( $ids[0], ZDZ_Compensation::META_STRUCTURE );
		$again();
		ZCC_Shared_Code::note();
		$this->assertNotSame( '', end( ZCC_Shared_Code::all()['codes']['AL'] )['until'], 'nobody has it any more' );
	}
}
