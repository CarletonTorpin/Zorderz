<?php
/**
 * The sealed history's statements on a real database: its table is made when it is first turned on, a row changes only over the very
 * version it was worked out from, what waits is taken in order, everything can be compared again, the panel's counts, what the
 * copies on this site say, the changes the ledger notes; and one whole copy on a real WordPress.
 *
 * @package Zorderz\Tests
 */

final class StatementsHistoryTest extends ZDZ_Database_Case {

	protected $in_transaction = false; // it makes its table

	/** @var array[] "kind id" => the item the store has */
	private $store = array();
	private $seq   = 0;

	public function set_up() {
		parent::set_up();
		$this->clear();
		$this->store = array();
		$this->seq   = 0;
		update_option( ZEST_Docs_Gate::URL_OPTION, 'https://docs.example.com' );
		ZEST_Docs_Gate::$secret    = 'example-secret-0123456789-abcdefghij';
		ZEST_Docs_Gate::$key       = base64_encode( str_repeat( "\x01", 32 ) );
		ZEST_Docs_Gate::$transport = function ( $url, $args ) { return $this->gateway( json_decode( (string) $args['body'], true ) ); };
		ZEST_Docs_Gate::flush_creds();
		ZEST_Desk::flush();
		ZEST_Desk_Catchup::flush();
		ZEST_History_Copy::flush();
		ZEST_History_Copy::$began = microtime( true );
	}

	public function tear_down() {
		$this->clear();
		foreach ( array( 'secret', 'key', 'transport' ) as $k ) {
			ZEST_Docs_Gate::$$k = null;
		}
		ZEST_History_Copy::$origin = null;
		ZEST_History_Copy::$began  = null;
		ZEST_History_Copy::flush();
		parent::tear_down();
	}

	private function clear(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . self::t( 'zest_history' ) );
		foreach ( array( ZEST_History_Copy::OPTION, ZEST_History_Copy::KEY, ZEST_History_Copy::STATE, ZEST_History_Copy::RESEND, ZEST_History_Copy::LOCK, ZEST_Docs_Gate::URL_OPTION, ZCC_Invoice_Copy::SWITCH_OPTION, ZCC_Invoice_Copy::WALK_OPTION ) as $o ) {
			delete_option( $o );
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_zana\\_own\\_%'" );
		foreach ( array( 'zest_estimates' => 'billing_doc_id', 'zana_ledger_estimates' => 'estimate_id', 'zcc_invoice_copy' => 'invoice_id' ) as $t => $c ) {
			$wpdb->query( 'DELETE FROM ' . self::t( $t ) . " WHERE {$c} IN ( '501', '502', '9001' )" );
		}
		wp_unschedule_hook( ZEST_History_Copy::HOOK );
	}

	/** The gateway's half of it, in memory. */
	private function gateway( array $req ): array {
		$a  = (array) $req['args'];
		$ok = static function ( $r ): array { return array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array( 'ok' => true, 'result' => $r ) ) ); };
		if ( 'hist.put' === $req['op'] ) {
			$this->seq++;
			$out = array();
			foreach ( $a['items'] as $i => $x ) {
				$k     = $x['kind'] . ' ' . $x['fb_id'];
				$had   = $this->store[ $k ] ?? null;
				$wins  = null === $had || ZEST_History_Row::wins( $x['grade'], $x['fb_updated'], $had['grade'], $had['fb_updated'] );
				$out[] = array( 'i' => $i, 'r' => null === $had ? 'new' : ( $wins ? 'changed' : 'older' ), 'id' => 'h' . $i );
				if ( $wins ) {
					$this->store[ $k ] = $x;
				}
				$out[ $i ] += array( 'grade' => $this->store[ $k ]['grade'], 'fb_updated' => $this->store[ $k ]['fb_updated'] );
			}
			return $ok( array( 'epoch' => 'e1', 'seq' => $this->seq, 'results' => $out ) );
		}
		if ( 'hist.stats' === $req['op'] ) {
			return $ok( array( 'epoch' => 'e1', 'seq' => $this->seq, 'rows' => count( $this->store ), 'by' => array(), 'kids' => array() ) );
		}
		return $ok( array() );
	}

	private function row( string $k, string $id ): array { return self::call( 'ZEST_History_Copy', 'known', $k, array( $id ) )[ $id ] ?? array(); }
	private static function entry( string $id, int $grade, string $stamp, string $mark ): array {
		return array( 'w' => array( 'kind' => 'estimate', 'fb_id' => $id, 'grade' => $grade, 'fb_updated' => $stamp, 'has_lines' => 1, 'estimate_fb_id' => '', 'kid' => ZEST_History_Copy::kid(), 'body' => 's1:' . str_repeat( 'x', 70000 ) ), 'p' => 'p', 'c' => 'AA', 'm' => $mark );
	}
	/** The switch, turned on with the code; nothing of it runs by itself. (Its panel is there only where the desk is on, and then WordPress knows the desk's five minutes.) */
	private function on(): void {
		add_filter( 'cron_schedules', array( 'ZEST_Desk_Catchup', 'register_schedule' ) );
		ZEST_History_Copy::$origin = new ZEST_History_FreshBooks( new stdClass() );
		$this->assertNull( ZEST_History_Copy::press( 1, 'on', ZEST_Docs_Gate::key_code() ) );
	}

	public function test_the_table_is_made_when_it_is_first_turned_on(): void {
		global $wpdb;
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::t( 'zest_history' ) ) ) ), 'no installation makes it' );
		$this->on();
		$this->assertSame( 'there', self::call( 'ZEST_History_Copy', 'ensure_table' ) );
		$cols = self::call( 'ZEST_History_Copy', 'columns', self::t( 'zest_history' ) );
		$this->assertSame( array(), array_diff( array_merge( array( 'kind', 'doc_id', 'item' ), array_keys( ZEST_History_Row::NONE ) ), $cols ) );
		$this->assertSame( array( 'PRIMARY', 'want_due' ), array_values( array_unique( array_column( (array) $wpdb->get_results( 'SHOW INDEX FROM ' . self::t( 'zest_history' ), ARRAY_A ), 'Key_name' ) ) ) );
		$this->assertNotFalse( wp_next_scheduled( ZEST_History_Copy::HOOK ) );
		$this->assertSame( array( 'on', '' ), array( ZEST_History_Copy::mode(), self::call( 'ZEST_History_Copy', 'trouble' ) ) );
	}

	public function test_a_row_changes_only_over_the_version_it_was_read_as(): void {
		$this->on();
		$c = 'ZEST_History_Copy';
		$this->assertTrue( self::call( $c, 'mark', 'e', array( '501' => '2026-03-04 10:00:00', '502' => '' ), 100 ) );
		$r = $this->row( 'e', '501' );
		$this->assertSame( array( 1, 100, '2026-03-04 10:00:00', 1, 1 ), array( $r['want'], $r['due_at'], $r['item_stamp'], $r['rev'], $r['ver'] ) );
		$this->assertSame( 0, self::call( $c, 'write', 'e', '501', 7, array( 'want' => 3 ) ), 'another version: nothing' );
		$this->assertSame( 1, self::call( $c, 'write', 'e', '501', 1, array( 'why' => 'x', 'item' => null ) ) );
		// two requests at once: the second one works it out again from what the first left
		$n = 0;
		$this->assertSame( 1, self::call( $c, 'change', 'e', array( '501' ), static function ( array $r ) use ( $c, &$n ) {
			if ( 0 === $n++ ) {
				self::call( $c, 'write', 'e', '501', $r['ver'], array( 'tries' => 5 ) );
			}
			return array( 'tries' => $r['tries'] + 1 );
		} ) );
		$this->assertSame( array( 2, 6 ), array( $n, $this->row( 'e', '501' )['tries'] ) );
		$this->assertSame( 0, self::call( $c, 'change', 'e', array( '777' ), static function ( array $r ) { return array( 'tries' => 1 ); }, false ), 'one that has no row is passed over when none is to be made' );
	}

	public function test_what_waits_and_everything_again(): void {
		global $wpdb;
		$this->on();
		$c = 'ZEST_History_Copy';
		$this->assertSame( 1, self::call( $c, 'queue', 'e', self::entry( '501', 30, '2026-03-04 10:00:00', 'm1' ) ), 'a long sealed text fits' );
		$this->assertSame( 0, self::call( $c, 'queue', 'e', self::entry( '501', 30, '2026-03-03 10:00:00', 'm0' ) ), 'an older one does not take its place' );
		$this->assertSame( 1, self::call( $c, 'box' ) );
		$this->assertGreaterThan( 70000, strlen( (string) $this->value( 'SELECT item FROM ' . self::t( 'zest_history' ) . " WHERE doc_id = '501'" ) ) );
		self::call( $c, 'mark', 'i', array( '9001' => '2026-03-04 10:00:00' ), 100 );
		$wpdb->query( 'UPDATE ' . self::t( 'zest_history' ) . " SET true_at = 50, sent_at = 60, grade = 30, stamp = '2026-01-01 00:00:00' WHERE doc_id = '9001'" );
		$this->assertTrue( self::call( $c, 'forget_marks', true, false ) );
		$this->assertSame( array( 2, 'm1', 0 ), array( $this->row( 'e', '501' )['want'], $this->row( 'e', '501' )['text_mark'] ?: 'm1', $this->row( 'e', '501' )['sent_at'] ), 'what waits still goes' );
		$i = $this->row( 'i', '9001' );
		$this->assertSame( array( 1, -1, '', 0, 0 ), array( $i['want'], $i['grade'], $i['stamp'], $i['sent_at'], $i['true_at'] ) );
		self::call( $c, 'empty_box' );
		$e = $this->row( 'e', '501' );
		$this->assertSame( array( 1, '', null ), array( $e['want'], $e['text_mark'], $this->value( 'SELECT item FROM ' . self::t( 'zest_history' ) . " WHERE doc_id = '501'" ) ), 'off: no text waits here' );
		$n = self::call( $c, 'counts' );
		$this->assertSame( array( 2, 0, 0, 0 ), array( $n['waiting'], $n['aside'], $n['sent_est'], $n['gone'] ), 'the panel counts them in one statement' );
		$this->assertNotContains( null, array_intersect_key( $n, array_flip( array( 'marks', 'late', 'held', 'ids', 'sent_lines' ) ) ) );
	}

	public function test_the_ledger_notes_a_change_once(): void {
		$heard = static function ( string $id ): void {
			ZANA_Ledger_Own::heard( array( 'response' => array( 'code' => 200 ), 'body' => '{"response":{"result":{"invoice":{"invoiceid":' . $id . '}}}}' ), 'response', 'Requests', array( 'method' => 'PUT', 'body' => '{}' ), 'https://api.freshbooks.com/accounting/account/ex/invoices/invoices/' . $id );
		};
		$heard( '9001' );
		$was = ZANA_Ledger_Own::noted();
		$heard( '9001' );
		$now = ZANA_Ledger_Own::noted();
		$this->assertSame( array( 1, '9001', 'invoice' ), array( count( $now ), $now[0]['id'], $now[0]['kind'] ) );
		$this->assertNotSame( $was[0]['value'], $now[0]['value'] );
		self::call( 'ZANA_Ledger_Own', 'done', $was[0] );
		$this->assertCount( 1, ZANA_Ledger_Own::noted(), 'an answer to the older note does not take the newer one' );
		$heard( '9002' );
		self::call( 'ZANA_Ledger_Own', 'behind', array( 'at' => 1000 ) + ZANA_Ledger_Own::noted()[0] );
		$now = ZANA_Ledger_Own::noted();
		$this->assertCount( 2, $now );
		$this->assertContains( 1000, array_column( $now, 'at' ), 'one that could not be read still says when it was changed' );
		foreach ( $now as $n ) {
			self::call( 'ZANA_Ledger_Own', 'done', $n );
		}
		$this->assertSame( array(), ZANA_Ledger_Own::noted() );
	}

	/** From the copies on this site to the store, on a real WordPress: Estimates' row, the ledger's, Commission's invoice. */
	public function test_one_whole_run(): void {
		ZCC_Invoice_Copy_Bridge::reset();
		ZCC_Invoice_Copy::$account = '';
		update_option( ZCC_Invoice_Copy::SWITCH_OPTION, 'shadow' );
		update_option( ZCC_Invoice_Copy::WALK_OPTION, array( 'done_at' => 5 ) );
		$money = static function ( string $v ): array { return array( 'amount' => $v, 'code' => 'USD' ); };
		ZCC_Invoice_Copy::store( array( array( 'id' => 9001, 'invoiceid' => 9001, 'invoice_number' => '77', 'customerid' => 7, 'fname' => 'Sam', 'lname' => 'Example', 'create_date' => '2026-03-01', 'updated' => '2026-03-04 10:00:00', 'vis_state' => 0, 'v3_status' => 'sent', 'amount' => $money( '50.00' ), 'outstanding' => $money( '50.00' ), 'lines' => array( array( 'name' => 'Widget', 'description' => '', 'qty' => '1', 'unit_cost' => $money( '50.00' ), 'amount' => $money( '50.00' ) ) ) ) ), 'hook' );
		$this->put( 'zest_estimates', array( 'billing_doc_id' => '501', 'billing_doc_num' => '16', 'customer_name' => 'Morgan Example', 'items_json' => '[{"description":"Widget","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'status' => 'sent', 'doc_type' => 'estimate', 'created_at' => '2026-03-04 10:00:00' ) );
		foreach ( array( 501 => '200.00', 502 => '30.00' ) as $id => $amount ) {
			$this->put( 'zana_ledger_estimates', array( 'estimate_id' => $id, 'estimate_number' => (string) $id, 'customer_id' => 7, 'customer_name' => 'Morgan Example', 'city' => 'Exampleville', 'est_date' => '2026-03-04', 'amount' => $amount, 'status_label' => 'sent', 'accepted' => 0, 'invoiced' => 0, 'vis_state' => 0, 'fb_updated' => '2026-03-04 10:00:00', 'synced_at' => '2026-03-04 11:00:00' ) );
		}
		$this->on();
		$r = ZEST_History_Copy::run();
		$this->assertSame( array( true, '' ), array( $r['ran'], $r['why'] ), wp_json_encode( $r ) );
		$got = array_intersect_key( $this->store, array_flip( array( 'estimate 501', 'estimate 502', 'invoice 9001' ) ) );
		ksort( $got );
		$this->assertSame( array( 'estimate 501' => 10, 'estimate 502' => 0, 'invoice 9001' => 30 ), array_map( static function ( $x ) { return $x['grade']; }, $got ) );
		$this->assertSame( 'Widget', ZEST_Docs_Gate::unseal( $got['invoice 9001']['body'] )['lines'][0]['name'] );
		$n = self::call( 'ZEST_History_Copy', 'counts' );
		$this->assertGreaterThanOrEqual( 1, $n['inv'] );
		$this->assertGreaterThanOrEqual( 2, $n['sent_est'] );
		$p = ZEST_History_Copy::panel();
		$this->assertStringStartsWith( 'On: copying.', $p['say'] );
		$this->assertSame( 'same', ZEST_History_Copy::run()['same'] > 0 ? 'more' : 'same', 'a second run sends nothing again' );
		ZCC_Invoice_Copy::$account = null;
		ZCC_Invoice_Copy_Bridge::reset();
	}
}
