<?php
/**
 * The document desk's statements: locks that are one row (one of two takes it, an old one is taken over once, nobody lets go
 * of another's), the counters that hold a person's e-mails to a limit, what was sent to the billing system, Estimates' own
 * rows that follow it, and the customers found in the site's copy of the client list.
 *
 * @package Zorderz\Tests
 */

final class StatementsDeskTest extends ZDZ_Database_Case {

	const DOC = 'd_abcdefghijklmnopqrst';

	public function set_up() {
		parent::set_up();
		ZEST_Desk::flush();
		ZEST_Desk_Catchup::flush();
		ZEST_Desk_Old::flush();
		ZEST_Salesperson::flush();
	}

	private function option( string $name ) {
		global $wpdb;
		return $this->value( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name );
	}

	/** An estimate's row. */
	private function estimate( array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => '2026-03-04 10:00:00' ) );
	}

	/** A customer in the site's copy of the billing system's list. */
	private function client( int $id, array $more ): void {
		$row        = $more + array( 'client_id' => $id, 'fname' => '', 'lname' => '', 'organization' => '', 'synced_at' => '2026-03-04 00:00:00' );
		$row['fkey'] = ZEST_Client_Index::key( $row['fname'] );
		$row['lkey'] = ZEST_Client_Index::key( $row['lname'] );
		$row['okey'] = ZEST_Client_Index::key( $row['organization'] );
		$this->put( 'zest_client_index', $row );
	}

	/* ── One row as a lock ──────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_desks_own_lock(): void {
		global $wpdb;
		$mine = self::call( 'ZEST_Desk', 'take_once', 'send|1001', 60 );
		$name = '_zest_once_' . md5( 'send|1001' );
		$this->assertNotSame( '', $mine );
		$this->assertSame( '', self::call( 'ZEST_Desk', 'take_once', 'send|1001', 60 ), 'the same press a second time' );
		$this->assertNotSame( '', self::call( 'ZEST_Desk', 'take_once', 'send|1002', 60 ), 'another document' );
		self::call( 'ZEST_Desk', 'release_once', 'send|1001', 'somebody else\'s' );
		$this->assertSame( $mine, $this->option( $name ) );
		$old = ( time() - 61 ) . ':aabbcc';
		$wpdb->update( $wpdb->options, array( 'option_value' => $old ), array( 'option_name' => $name ) );
		$next = self::call( 'ZEST_Desk', 'take_once', 'send|1001', 60 );
		$this->assertNotSame( '', $next, 'one whose request is gone is taken over' );
		$this->assertSame( 0, $wpdb->update( $wpdb->options, array( 'option_value' => 'late' ), array( 'option_name' => $name, 'option_value' => $old ) ), 'and only once' );
		self::call( 'ZEST_Desk', 'release_once', 'send|1001', $next );
		$this->assertNull( $this->option( $name ) );
	}

	public function test_the_lock_of_the_line_to_the_billing_system(): void {
		$take = function ( string $name, int $ttl ) { return self::call( 'ZEST_Desk_Catchup', 'take_named', $name, $ttl ); };
		$one  = $take( 'zest_test_lock', 30 );
		$this->assertNotSame( '', $one );
		$this->assertSame( '', $take( 'zest_test_lock', 30 ) );
		$two = $take( 'zest_test_lock', -1 );
		$this->assertNotSame( '', $two, 'its time is over' );
		self::call( 'ZEST_Desk_Catchup', 'drop_named', 'zest_test_lock', $one );
		$this->assertSame( $two, $this->option( 'zest_test_lock' ), 'the first holder no longer has it to give back' );
		self::call( 'ZEST_Desk_Catchup', 'drop_named', 'zest_test_lock', $two );
		$this->assertNull( $this->option( 'zest_test_lock' ) );
		$this->assertSame( 'done', ZEST_Desk_Catchup::locked( 'zest_test_lock', function () { return 'done'; } ) );
		$this->assertNull( $this->option( 'zest_test_lock' ) );
		$this->assertTrue( self::call( 'ZEST_Desk_Catchup', 'once', 'zest_test_once' ) );
		$this->assertFalse( self::call( 'ZEST_Desk_Catchup', 'once', 'zest_test_once' ) );
	}

	/** A lead's marker is changed only from exactly the value that was read. */
	public function test_a_leads_marker(): void {
		$lead = 'ZEST_Desk_Lead';
		$name = ZEST_Desk_Lead::MARK . self::DOC;
		$mark = array( 's' => 'new', 'num' => '1001', 'rv' => 1, 'next' => 0, 'why' => "customer's \"own\" words \u{1F4D0} 100%_" );
		$this->assertSame( 1, self::call( $lead, 'insert', $name, $mark ) );
		$this->assertSame( 0, self::call( $lead, 'insert', $name, $mark ), 'it is there' );
		$raw = self::call( $lead, 'read', $name );
		$this->assertSame( 1, self::call( $lead, 'cas', $name, $raw, array( 'rv' => 2 ) + $mark ) );
		$this->assertSame( 0, self::call( $lead, 'cas', $name, $raw, array( 'rv' => 3 ) + $mark ), 'somebody was first' );
		$now = self::call( $lead, 'patch', $name, function ( array $m ) { return array( 's' => 'made', 'lead' => '77' ) + $m; } );
		$this->assertSame( array( 'made', '77', 3, $mark['why'] ), array( $now['s'], $now['lead'], $now['rv'], $now['why'] ) );
		$this->assertSame( array( $name ), array_keys( self::call( $lead, 'scan', 'd_' ) ) );
		$this->assertTrue( self::call( $lead, 'lock' ) );
		$this->assertFalse( self::call( $lead, 'lock' ) );
		self::call( $lead, 'unlock' );
		$this->assertNull( $this->option( ZEST_Desk_Lead::LOCK ) );
	}

	/** One estimate's step is one request's: the database's named lock, held by this connection. */
	public function test_an_estimates_step_belongs_to_one_request(): void {
		$other = $this->another_request();
		$name  = self::call( 'ZEST_Desk_Lead', 'lock_name', self::DOC );
		$this->assertLessThanOrEqual( 64, strlen( $name ) );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		$this->assertFalse( self::call( 'ZEST_Desk_Lead', 'hold', self::DOC ) );
		$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
		$this->assertTrue( self::call( 'ZEST_Desk_Lead', 'hold', self::DOC ) );
		$this->assertSame( '0', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
		self::call( 'ZEST_Desk_Lead', 'release', self::DOC );
		$this->assertSame( '1', $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $name ) ) );
	}

	/** What a page of an older document showed is kept once; one kept by other rules is replaced once. */
	public function test_a_print_is_kept_once(): void {
		global $wpdb;
		$keep = function ( string $ln ) { return self::call( 'ZEST_Desk_Old', 'keep_once', 'zest_test_print', array( 'ln' => str_repeat( $ln, 64 ) ) ); };
		$this->assertTrue( $keep( 'a' ) );
		$this->assertFalse( $keep( 'b' ), 'the first one stays' );
		$wpdb->update( $wpdb->options, array( 'option_value' => '{"n":0,"ln":"older"}' ), array( 'option_name' => 'zest_test_print' ) );
		$this->assertTrue( $keep( 'c' ) );
		$this->assertFalse( $keep( 'd' ) );
		$this->assertSame( str_repeat( 'c', 64 ), self::call( 'ZEST_Desk_Old', 'kept_rows', array( 'zest_test_print', 'zest_test_none' ) )['zest_test_print'] ? json_decode( $this->option( 'zest_test_print' ), true )['ln'] : '' );
	}

	/* ── How many e-mails ───────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_persons_emails_are_counted_and_the_limit_holds(): void {
		$uid  = $this->person( 'Alex Example' );
		$keys = array( "_zest_mails_h_{$uid}_2026030410" => 2, "_zest_mails_d_{$uid}_20260304" => 60 );
		$say  = function ( int $by ) use ( $uid, $keys ) { return self::call( 'ZEST_Desk', 'count_email', $uid, $by, $keys ); };
		$this->put( 'options', array( 'option_name' => "_zest_mails_h_{$uid}_2026030409", 'option_value' => '15', 'autoload' => 'no' ) );
		$this->put( 'options', array( 'option_name' => "_zest_mails_h_{$uid}1_2026030409", 'option_value' => '15', 'autoload' => 'no' ) );
		$this->assertSame( '', $say( 1 ) );
		$this->assertSame( '', $say( 1 ) );
		$this->assertNotSame( '', $say( 1 ), 'the third in an hour' );
		$this->assertSame( array( '2', '2' ), array_map( array( $this, 'option' ), array_keys( $keys ) ), 'the refused one is given back' );
		$say( -1 );
		$say( -1 );
		$say( -1 );
		$this->assertSame( array( '0', '0' ), array_map( array( $this, 'option' ), array_keys( $keys ) ), 'never less than none' );
		$this->assertNull( $this->option( "_zest_mails_h_{$uid}_2026030409" ), 'the hour before is swept' );
		$this->assertSame( '15', $this->option( "_zest_mails_h_{$uid}1_2026030409" ), 'and nobody else\'s' );
	}

	/* ── What was sent ──────────────────────────────────────────────────────────────────────────────────────── */

	public function test_what_was_sent_to_the_billing_system_is_noted_once(): void {
		$c = 'ZEST_Desk_Catchup';
		$this->assertNull( self::call( $c, 'record_of', self::DOC ) );
		$this->assertTrue( self::call( $c, 'record_ready' ) );
		$this->assertTrue( self::call( $c, 'record_sending', self::DOC, 'estimate', '1001' ) );
		$this->assertTrue( self::call( $c, 'record_sending', self::DOC, 'estimate', '1001' ), 'again, in the same second' );
		$this->assertSame( 'sending', self::call( $c, 'record_of', self::DOC )['state'] );
		self::call( $c, 'record_made', self::DOC, 'estimate', '1001', array( 'id' => str_repeat( '9', 64 ), 'number' => str_repeat( 'N', 41 ) ), '77' );
		$this->assertSame( array( 'state' => 'made', 'bill_id' => str_repeat( '9', 64 ), 'bill_number' => '', 'client_id' => '77' ), self::call( $c, 'record_of', self::DOC ), 'the longest id fits; a number that does not is left out' );
		$this->assertSame( '1', $this->value( 'SELECT COUNT(*) FROM ' . self::t( 'zest_desk_made' ) ) );
		self::call( $c, 'record_drop', self::DOC );
		$this->assertNull( self::call( $c, 'record_of', self::DOC ) );
	}

	/** The invoice made from an estimate is written on the estimate's rows, once; an id is a text, not a number. */
	public function test_an_invoice_is_written_on_its_estimates_rows(): void {
		$a = $this->estimate( array( 'billing_doc_id' => '1001' ) );
		$b = $this->estimate( array( 'billing_doc_id' => '1001' ) );
		$c = $this->estimate( array( 'billing_doc_id' => '01001' ) );
		$link = function ( string $inv ) { return self::call( 'ZEST_Desk_Catchup', 'link_invoice_row', '1001', $inv, 'INV-7', '1001' ); };
		$row  = function ( int $id ) { global $wpdb; return $wpdb->get_row( 'SELECT status, billing_invoice_id, billing_invoice_num FROM ' . self::t( 'zest_estimates' ) . " WHERE id = {$id}", ARRAY_N ); };
		$this->assertTrue( $link( '5001' ) );
		$this->assertTrue( $link( '5002' ), 'told already: nothing left to do' );
		$this->assertSame( array( 'converted', '5001', 'INV-7' ), $row( $a ) );
		$this->assertSame( array( 'converted', '5001', 'INV-7' ), $row( $b ) );
		$this->assertSame( array( 'created', '', '' ), $row( $c ) );
		$this->assertFalse( self::call( 'ZEST_Desk_Catchup', 'link_invoice_row', '1009', '5001', '', '1009' ), 'no row yet' );
		$states = ZEST_Billing::resolve_many( array( $a, $c, 999999 ) );
		$this->assertSame( ZEST_Billing::STATE_INVOICED, $states[ $a ]['state'] );
		$this->assertNotSame( ZEST_Billing::STATE_INVOICED, $states[ $c ]['state'] );
		$this->assertArrayHasKey( 999999, $states );
	}

	/** The customer's approval is recorded by one of two; an estimate that is invoiced already stays invoiced. */
	public function test_an_approval_is_stamped_once(): void {
		global $wpdb;
		$t     = self::t( 'zest_estimates' );
		$plain = $this->estimate( array( 'billing_doc_id' => '1001' ) );
		$sold  = $this->estimate( array( 'billing_doc_id' => '1002', 'status' => 'converted' ) );
		$late  = $this->estimate( array( 'billing_doc_id' => '1002', 'accepted_at' => '2026-03-05 10:00:00' ) );
		$get   = function ( int $id ) use ( $t, $wpdb ) { return $wpdb->get_row( "SELECT * FROM {$t} WHERE id = {$id}", ARRAY_A ); };
		$this->assertSame( (string) $late, self::call( 'ZEST_Desk_Catchup', 'accept_row', '1002' )['id'], 'an accepted one comes first' );
		$this->assertTrue( ZEST_Accept_Watch::stamp( $get( $plain ), 'desk' ) );
		$this->assertFalse( ZEST_Accept_Watch::stamp( $get( $plain ), 'watch' ) );
		$this->assertTrue( ZEST_Accept_Watch::stamp( $get( $sold ), 'desk' ) );
		$this->assertFalse( ZEST_Accept_Watch::stamp( $get( $sold ), 'desk' ) );
		$this->assertSame( array( 'accepted', 'desk' ), array( $get( $plain )['status'], $get( $plain )['accepted_source'] ) );
		$this->assertSame( 'converted', $get( $sold )['status'] );
		$this->assertNotEmpty( $get( $sold )['accepted_at'] );
	}

	public function test_a_row_learns_its_lead_once(): void {
		$id = $this->estimate();
		$this->assertSame( 'set', ZEST_Crm_Lead::row( $id, '77', '88' ) );
		$this->assertSame( 'had_same', ZEST_Crm_Lead::row( $id, '77', '88' ) );
		$this->assertSame( 'had_other', ZEST_Crm_Lead::row( $id, '78', '' ) );
		$this->assertSame( 'error', ZEST_Crm_Lead::row( 999999, '78', '' ) );
	}

	/** An estimate made on the desk gets the row Estimates would have, also when every word in it is as long as it may be. */
	public function test_an_estimate_of_the_desk_gets_its_row(): void {
		global $wpdb;
		$long = str_repeat( "\u{1F4D0}", 300 );
		$cust = array( 'name' => $long, 'company' => $long, 'email' => str_repeat( 'a', 188 ) . '@example.com', 'phone' => '555-0100', 'phone_home' => '', 'phone_work' => '', 'street' => $long, 'city' => $long, 'state' => $long, 'zip' => $long );
		$ctx  = array(
			'sp'       => array( 'uid' => $this->person( 'Alex Example' ), 'name' => 'Alex Example', 'initials' => $long, 'paren' => '' ),
			'customer' => $cust,
			'body'     => array( 'terms' => 'Half now', 'reference' => $long ),
			'out'      => array( 'lines' => array( array( 'name' => '12x24', 'description' => "Two\nof them", 'quantity' => '2', 'unit_price' => '50.00' ) ), 'notes' => 'Ring twice' ),
		);
		$add  = function () use ( $ctx ) { return self::call( 'ZEST_Desk_Catchup', 'estimates_row', '1001', '5001', str_repeat( '7', 60 ), array( 'status' => 2 ), '77', array( 'created_at' => '2026-03-04T10:00:00Z', 'emailed_at' => '2026-03-04T10:05:00Z' ), $ctx ); };
		$this->assertTrue( $add() );
		$this->assertTrue( $add(), 'it has one: nothing is added' );
		$rows = $wpdb->get_results( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '5001'", ARRAY_A );
		$this->assertCount( 1, $rows );
		$this->assertSame( array( str_repeat( "\u{1F4D0}", 200 ), str_repeat( "\u{1F4D0}", 20 ), str_repeat( '7', 50 ), '1' ), array( $rows[0]['customer_name'], $rows[0]['customer_zip'], $rows[0]['billing_doc_num'], $rows[0]['item_count'] ) );
		$this->assertSame( "Two\nof them", json_decode( $rows[0]['items_json'], true )[0]['sub_description'] );
	}

	/* ── Customers ──────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_customers_are_found_in_the_sites_own_copy(): void {
		$this->client( 5001, array( 'fname' => 'Alex', 'lname' => 'Example', 'email' => 'a_b@example.com', 'organization' => 'Example Co', 'mob_phone' => '555-0100', 'p_street2' => 'Unit 4' ) );
		$this->client( 5002, array( 'fname' => 'Sam', 'lname' => 'Example', 'email' => 'a_b@example.com.invalid', 'organization' => 'Example Company' ) );
		$this->client( 5003, array( 'fname' => 'Riley', 'lname' => 'Sample', 'email' => 'axb@example.com', 'organization' => 'Sample 100% Wood' ) );
		$this->client( 5004, array( 'fname' => 'Jordan', 'lname' => 'Sample', 'email' => 'a_b@example.com', 'vis_state' => 1 ) );
		update_option( ZEST_Client_Index::STATE_OPTION, array( 'complete' => true, 'last_pass' => 1000, 'last_full' => 900 ) );
		$got = ZEST_Client_Contacts::answer( array( 5003, '5001', 5009 ) );
		$this->assertSame( array( true, 2, array( 5009 ) ), array( $got['success'], $got['count'], $got['missing'] ) );
		$this->assertSame( array( 'Alex', 'a_b@example.com', '555-0100' ), array( $got['clients'][5001]['fname'], $got['clients'][5001]['email'], $got['clients'][5001]['mob_phone'] ) );
		$this->assertSame( array( 5001, 5002 ), array_map( 'intval', array_keys( self::call( 'ZEST_Desk', 'index_rows', array( '5001', '5002', '5009', '5001x' ) ) ) ) );
		$holding = function ( string $column, string $part, bool $admin, array $own = array() ) {
			return array_map( 'intval', array_column( self::call( 'ZEST_Desk', 'rows_holding', $column, $part, $admin, $own ), 'client_id' ) );
		};
		$this->assertSame( array( 5001, 5002 ), $holding( 'email', 'a_b@example.com', true ), 'the very address first; "_" is a sign, not any letter' );
		$this->assertSame( array( 5001, 5002 ), $holding( 'company', 'exampleco', true ), 'the very company first' );
		$this->assertSame( array( 5002, 5001 ), $holding( 'company', 'example', true ), 'else the newest first' );
		$this->assertSame( array( 5002 ), $holding( 'email', 'a_b@example.com', false, array( '5002' => true ) ), 'only among one\'s own' );
		$this->assertSame( 'a_b@example.com', self::call( 'ZEST_Desk_Old', 'index_email', '5001' ) );
		$this->assertSame( '', self::call( 'ZEST_Desk_Old', 'index_email', '5001abc' ), 'a number with more behind it is nobody' );
		$this->assertTrue( self::call( 'ZEST_Desk_Catchup', 'picked_email_differs', '5001', 'other@example.com' ) );
		$this->assertFalse( self::call( 'ZEST_Desk_Catchup', 'picked_email_differs', '5001', ' A_B@example.com' ) );
	}

	/** The customers of a person's own estimates: made by them, or signed with their code among others. */
	public function test_the_customers_of_ones_own_estimates(): void {
		$alex = $this->person( 'Alex Example', 'zdz_sales', 'AE' );
		$sam  = $this->person( 'Sam Sample', 'zdz_sales', 'SS' );
		$this->estimate( array( 'created_by' => $alex, 'billing_cust_id' => '5001' ) );
		$this->estimate( array( 'created_by' => $alex, 'billing_cust_id' => '5001' ) );
		$this->estimate( array( 'created_by' => $alex, 'billing_cust_id' => '' ) );
		$this->estimate( array( 'created_by' => $sam, 'billing_cust_id' => '5002', 'salesperson' => 'ss/ae, zz' ) );
		$this->estimate( array( 'created_by' => $sam, 'billing_cust_id' => '5003', 'salesperson' => 'AEB' ) );
		ZEST_Salesperson::flush();
		$own = function ( int $uid ) {
			$ids = array_map( 'intval', array_keys( self::call( 'ZEST_Desk', 'owned_set', $uid ) ) );
			sort( $ids );
			return $ids;
		};
		$this->assertSame( array( 5001, 5002 ), $own( $alex ) );
		$this->assertSame( array( 5002, 5003 ), $own( $sam ) );
	}
}
