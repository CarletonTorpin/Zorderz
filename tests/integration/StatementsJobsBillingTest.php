<?php
/**
 * Billing on a Project, against a real database: which invoices are a Project's and what may be claimed of them, the number a
 * material order's PO is made from, supplier invoices on the job they match, an estimate of the billing system made into a
 * Project, and which finished jobs have no invoice.
 *
 * @package Zorderz\Tests
 */

final class StatementsJobsBillingTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		self::read_at( 600 );
		ZJOB_Part_Billing::flush();
		ZJOB_Project_Orders::flush_memo();
		ZJOB_Billing_Offers::$read = null;
	}

	public function tear_down() {
		ZJOB_Part_Billing::flush();
		ZJOB_Billing_Offers::$read    = null;
		ZJOB_Billing_History::$reader = null;
		ZSCH_Past_Visits::$read       = null;
		wp_set_current_user( 0 );
		if ( class_exists( 'ZJOB_Part_Teams' ) ) {
			ZJOB_Part_Teams::flush_memo();
		}
		parent::tear_down();
	}

	/** The copies of the billing system were read this many seconds ago; $whole: all of its history is in. */
	private static function read_at( int $ago, bool $whole = true ): void {
		$at = array( 'last_ok' => gmdate( 'Y-m-d H:i:s', time() - $ago ), 'done' => $whole );
		update_option( 'zana_ledger_state', array( 'invoices' => $at, 'estimates' => $at ), false );
	}

	private function estimate( array $more = array() ): array {
		$e = $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 * 20 ), 'customer_name' => 'Alex Reed', 'customer_street' => '12 Example Street', 'customer_city' => 'Springfield', 'status' => 'accepted' ) );
		return array( $e, Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => (string) $e, 'created_by' => (int) ( $more['created_by'] ?? 0 ) ) ) );
	}

	private function bill_estimate( int $id, array $more = array() ): void {
		$this->put( 'zana_ledger_estimates', $more + array( 'estimate_id' => $id, 'estimate_number' => 'E' . $id, 'customer_id' => 77, 'customer_name' => 'Alex Reed', 'city' => 'Springfield', 'est_date' => '2026-03-01', 'accepted' => 1, 'synced_at' => '2026-03-05 00:00:00' ) );
	}

	private function bill_invoice( int $id, int $from, array $more = array() ): void {
		$more += array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'customer_id' => 77, 'inv_date' => '2026-03-04', 'amount' => '500.00', 'paid' => '0.00', 'outstanding' => '500.00', 'status' => 2, 'synced_at' => '2026-03-05 00:00:00' );
		$this->put( 'zana_ledger_invoices', $more );
		$this->put( 'zch_feed', array( 'invoice_id' => $id, 'invoice_number' => $more['invoice_number'], 'estimate_id' => (string) $from, 'row_json' => '{}', 'row_hash' => str_repeat( 'a', 40 ) ) );
	}

	private function own_invoice( int $estimate, array $more = array() ): int {
		$i = $this->put( 'zest_invoices', $more + array( 'invoice_number' => '1001', 'source_estimate_id' => $estimate, 'items_json' => '[]', 'total_amount' => '300.00', 'amount_paid' => '0.00', 'status' => 'sent', 'doc_date' => '2026-03-02' ) );
		$GLOBALS['wpdb']->update( self::t( 'zest_estimates' ), array( 'converted_invoice_id' => $i, 'status' => 'converted' ), array( 'id' => $estimate ) );
		return $i;
	}

	private function admin(): int {
		$u = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $u );
		return $u;
	}

	private function facts( string $pid ): ?array {
		ZJOB_Part_Billing::flush();
		return ZJOB_Part_Billing::facts( array( $pid ) )[ $pid ] ?? null;
	}

	/* ── What is claimed ────────────────────────────────────────────────────────────────────────────────── */

	public function test_what_is_known_of_a_projects_money(): void {
		list( $e, $pid ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		$this->assertNull( $this->facts( $pid ), 'the copy does not hold the estimate: nothing is said' );
		$this->bill_estimate( 7001 );
		$f = $this->facts( $pid );
		$this->assertSame( array( false, 0, false, null ), array( $f['invoiced'], $f['invoices'], $f['paid'], $f['due'] ), 'known: there is none' );
		$this->assertNotSame( '', $f['as_of'] );
		self::read_at( 86400 );
		$this->assertNull( $this->facts( $pid ), 'an old copy never says "not invoiced"' );
		self::read_at( 600, false );
		$this->assertNull( $this->facts( $pid ), 'nor one that is not whole' );

		$this->bill_invoice( 9001, 7001, array( 'paid' => '100.00', 'outstanding' => '400.00', 'inv_date' => '2026-03-04' ) );
		$this->bill_invoice( 9002, 7001, array( 'amount' => '50.00', 'outstanding' => '50.00', 'inv_date' => '2026-03-20' ) );
		$this->bill_invoice( 9003, 7001, array( 'vis_state' => 1 ) );
		$this->bill_invoice( 9004, 7001, array( 'status' => 0 ) );
		$f = $this->facts( $pid );
		$this->assertSame( array( true, 2, false, 450.0, '2026-03-04', '' ), array( $f['invoiced'], $f['invoices'], $f['paid'], $f['due'], $f['invoiced_on'], $f['paid_on'] ), 'the deposit and the balance; neither the deleted one nor the draft' );

		global $wpdb;
		$wpdb->query( 'UPDATE ' . self::t( 'zana_ledger_invoices' ) . " SET paid = amount, outstanding = 0, paid_date = '2026-04-01' WHERE invoice_id IN (9001, 9002)" );
		$f = $this->facts( $pid );
		$this->assertSame( array( true, 0.0, '2026-04-01' ), array( $f['paid'], $f['due'], $f['paid_on'] ) );
		$this->assertSame( array( 'invoiced' => true, 'due' => 0.0 ), ZJOB_My_Next::money_for( $pid ) );
		$this->assertSame( '77', apply_filters( 'zjob_project_client', '', $pid ), 'whose it is, from the copy' );
		unset( $e );
	}

	public function test_an_estimate_the_billing_system_calls_invoiced(): void {
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		$this->bill_estimate( 7001, array( 'invoiced' => 1 ) );
		$f = $this->facts( $pid );
		$this->assertSame( array( true, 0, null ), array( $f['invoiced'], $f['invoices'], $f['due'] ) );
		$h = ZJOB_Project_Homes::histories( $pid );
		$this->assertSame( array( 'invoiced' => true, 'due' => null ), ZJOB_Project_Homes::money_state( $h ) );
	}

	public function test_invoices_made_in_estimates(): void {
		list( $e, $pid ) = $this->estimate();
		$this->assertNull( $this->facts( $pid ), 'a business that never made an invoice here is not told that one is missing' );
		list( $other, ) = $this->estimate();
		$this->own_invoice( $other );
		$f = $this->facts( $pid );
		$this->assertSame( array( false, '' ), array( $f['invoiced'], $f['as_of'] ), 'one that does make them is' );
		$i = $this->own_invoice( $e, array( 'invoice_number' => '1002', 'amount_paid' => '120.00' ) );
		$this->put( 'zest_payments', array( 'invoice_id' => $i, 'amount' => '120.00', 'received_at' => '2026-03-09' ) );
		$f = $this->facts( $pid );
		$this->assertSame( array( true, 1, 180.0, '2026-03-02' ), array( $f['invoiced'], $f['invoices'], $f['due'], $f['invoiced_on'] ) );
		$this->admin();
		$rows = ZJOB_Part_Billing::invoices( $pid, get_current_user_id() );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'Invoice 1002', $rows[0]['title'] );
		$this->assertCount( 1, $rows[0]['events'] );

		$this->bill_estimate( 7001 );
		$this->bill_invoice( 9001, 7001, array( 'outstanding' => '0.00', 'paid' => '500.00' ) );
		$GLOBALS['wpdb']->update( self::t( 'zest_estimates' ), array( 'billing_doc_id' => '7001' ), array( 'id' => $e ) );
		$f = $this->facts( $pid );
		$this->assertSame( array( 1, true, 0.0 ), array( $f['invoices'], $f['paid'], $f['due'] ), 'the same work is not billed twice: the billing system\'s own invoice counts' );
	}

	public function test_only_those_who_may_see_money_get_the_list(): void {
		$sales = self::factory()->user->create( array( 'role' => 'zdz_sales' ) );
		$tech  = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		list( $e, $pid ) = $this->estimate( array( 'created_by' => $sales, 'billing_doc_id' => '7001' ) );
		$this->bill_estimate( 7001 );
		$this->bill_invoice( 9001, 7001 );
		$this->put( 'zdz_jobs', array( 'estimate_id' => $e, 'assigned_user_id' => $tech, 'created_by' => $sales, 'status' => 'open', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		ZJOB_Part_Billing::flush();
		$this->assertCount( 1, ZJOB_Part_Billing::invoices( $pid, $sales ), 'the sale is theirs' );
		$this->assertSame( array(), ZJOB_Part_Billing::invoices( $pid, $tech ) );
		$this->assertSame( array(), ZJOB_Part_Billing::invoices( $pid, 0 ) );
		wp_set_current_user( $tech );
		$project = Zjob_Project::get( $pid );
		$this->assertNull( ZJOB_Part_Billing::detail( $project, array(), $tech, array() ), 'and nothing at all where there is only money' );
		$d = ZJOB_Part_Billing::detail( $project, array(), $this->admin(), array() );
		$this->assertCount( 1, $d['invoices'] );
		$this->assertNotSame( '', $d['as_of'] );
	}

	/* ── The PO ─────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_an_order_gets_its_po_from_the_jobs_invoice(): void {
		$admin = $this->admin();
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		$project = Zjob_Project::get( $pid );
		$order   = array( 'id' => 1, 'project_id' => $pid, 'form' => 'materials', 'po' => '', 'status' => 'open', 'body' => array() );
		$this->assertSame( '', ZJOB_Project_Orders::po_for( $project ) );
		$this->assertStringContainsString( 'no invoice yet', ZJOB_Project_Orders::po_refusal( $order ) );

		$this->bill_estimate( 7001 );
		$this->bill_invoice( 9001, 7001, array( 'invoice_number' => '0001005' ) );
		ZJOB_Part_Billing::flush();
		$this->assertSame( 'PO-0001005', ZJOB_Project_Orders::po_for( $project ) );
		$ref = ZJOB_Project_Refs::for_project( $pid )['invoice'][0];
		$this->assertSame( array( '9001', '0001005', 'confirmed' ), array( $ref['ref_id'], $ref['external_version'], $ref['sync_state'] ), 'and it is written on the Project' );
		$this->assertSame( $pid, ZJOB_Project_Refs::project_for( 'invoice', '1005' ), 'found by the number printed on it' );
		$this->assertSame( $pid, ZJOB_Project_Refs::project_for( 'invoice', '9001' ), 'or by its id' );

		// The balance is invoiced later: the number the job had stays its number.
		$this->bill_invoice( 9002, 7001, array( 'invoice_number' => '1009', 'inv_date' => '2026-05-01' ) );
		ZJOB_Part_Billing::flush();
		$this->assertSame( 'PO-0001005', ZJOB_Project_Orders::po_for( $project ) );
		$this->assertSame( array( '0001005', '1009' ), ZJOB_Part_Billing::detail( $project, array(), $admin, array() )['po']['numbers'] );
		$this->assertSame( '', ZJOB_Part_Billing::choose( $pid, '1009', $admin ), 'somebody may say it is the other' );
		$this->assertSame( 'PO-1009', ZJOB_Project_Orders::po_for( $project ) );

		// The chosen one is deleted: the one that is left is the job's.
		$GLOBALS['wpdb']->update( self::t( 'zana_ledger_invoices' ), array( 'vis_state' => 1 ), array( 'invoice_id' => 9002 ) );
		ZJOB_Part_Billing::flush();
		$this->assertSame( 'PO-0001005', ZJOB_Project_Orders::po_for( $project ) );
		$this->assertSame( array(), ZJOB_Project_Refs::projects_with_invoice( '1009' ), 'and its number is free for another job' );
	}

	public function test_two_invoices_are_never_chosen_between(): void {
		$admin = $this->admin();
		list( $e, $pid ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		$this->bill_estimate( 7001 );
		$this->own_invoice( $e, array( 'invoice_number' => '1001' ) );
		$this->bill_invoice( 9001, 7001, array( 'invoice_number' => '1005' ) );
		ZJOB_Part_Billing::flush();
		$project = Zjob_Project::get( $pid );
		$got     = ZJOB_Project_Orders::job_invoice( $project );
		$this->assertSame( array( '', array( '1001', '1005' ) ), array( $got['number'], $got['several'] ) );
		$this->assertSame( '', ZJOB_Project_Orders::po_for( $project ) );
		$order = array( 'id' => 1, 'project_id' => $pid, 'form' => 'materials', 'po' => '', 'status' => 'open', 'body' => array() );
		$this->assertStringContainsString( '1001, 1005', ZJOB_Project_Orders::po_refusal( $order ), 'the order says why it waits' );
		$tech = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		$this->assertNotSame( '', ZJOB_Part_Billing::choose( $pid, '1005', $tech ) );
		$this->assertNotSame( '', ZJOB_Part_Billing::choose( $pid, '1234', $admin ), 'only one that is on the job' );
		$this->assertSame( '', ZJOB_Part_Billing::choose( $pid, '1005', $admin ) );
		$this->assertSame( '1005', ZJOB_Project_Orders::job_invoice_number( $project ) );
	}

	public function test_the_pass_writes_the_invoices_nobody_opened(): void {
		list( , $a ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		list( , $b ) = $this->estimate( array( 'billing_doc_id' => '7002', 'billing_invoice_id' => '9002', 'billing_invoice_num' => '1002' ) );
		list( $e, $c ) = $this->estimate();
		$this->own_invoice( $e, array( 'invoice_number' => '1003' ) );
		$this->bill_invoice( 9001, 7001, array( 'invoice_number' => '1001' ) );
		$want = array( $a, $b, $c );
		$got  = ZJOB_Part_Billing::unrecorded( 50 );
		sort( $want );
		sort( $got );
		$this->assertSame( $want, $got );
		foreach ( $got as $pid ) {
			ZJOB_Part_Billing::po_invoice( $pid );
		}
		$this->assertSame( array(), ZJOB_Part_Billing::unrecorded( 50 ) );
		$this->assertSame( array( $a, $b, $c ), array( ZJOB_Project_Refs::project_for( 'invoice', '1001' ), ZJOB_Project_Refs::project_for( 'invoice', '1002' ), ZJOB_Project_Refs::project_for( 'invoice', '1003' ) ) );
		$GLOBALS['wpdb']->update( self::t( 'zana_ledger_invoices' ), array( 'vis_state' => 1 ), array( 'invoice_id' => 9001 ) );
		$this->assertSame( array( $a ), ZJOB_Part_Billing::unrecorded( 50 ), 'a deleted one is looked at again, so that its number comes off' );
	}

	/* ── Supplier invoices ──────────────────────────────────────────────────────────────────────────────── */

	public function test_a_suppliers_invoice_finds_its_job_and_stands_on_it(): void {
		$admin = $this->admin();
		$early = ZJOB_Supplier_Invoices::add( 'Supplier A', 'S-1', '2026-03-10', 'po 1005', 12050, $admin );
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7001' ) );
		$this->bill_estimate( 7001 );
		$this->bill_invoice( 9001, 7001, array( 'invoice_number' => '1005' ) );
		ZJOB_Part_Billing::flush();
		ZJOB_Part_Billing::po_invoice( $pid );
		$project = Zjob_Project::get( $pid );
		$this->assertSame( array(), ZJOB_Supplier_Invoices::for_project( $project, $admin ), 'flagged when it was recorded' );
		$desk = array_column( ZJOB_Supplier_Invoices::desk_view( $admin ), 'state', 'id' );
		$this->assertSame( 'matched', $desk[ $early ], 'and looked at again when the desk is opened' );
		$rows = ZJOB_Supplier_Invoices::for_project( $project, $admin );
		$this->assertSame( array( 'S-1', 'po 1005', false ), array( $rows[0]['number'], $rows[0]['po'], $rows[0]['may_undo'] ) );
		$this->assertStringContainsString( '120.50', $rows[0]['amount'] );

		$tech = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		$this->assertSame( array(), ZJOB_Supplier_Invoices::for_project( $project, $tech ), 'the desk\'s people only' );
		update_option( ZJOB_Project_Orders::OPT_PO, array( 'bills' => 'everyone' ) );
		$rows = ZJOB_Supplier_Invoices::for_project( $project, $tech );
		$this->assertSame( array( 1, '' ), array( count( $rows ), $rows[0]['amount'] ), 'everybody, where the business says so; never what it comes to' );

		$this->assertNotSame( '', ZJOB_Supplier_Invoices::add_refusal( 'supplier a', 'S1', '2026-03-10', '' ), 'recorded already' );
		$this->assertNotSame( '', ZJOB_Supplier_Invoices::add_refusal( 'supplier a', 'S-2', gmdate( 'Y-m-d', time() + 86400 * 3 ), '' ) );
		$this->assertNotSame( '', ZJOB_Supplier_Invoices::add_refusal( 'supplier a', 'S-2', '2026-03-10', '1,2' ) );
		$this->assertSame( '', ZJOB_Supplier_Invoices::add_refusal( 'supplier a', 'S-2', '2026-03-10', '12.5' ) );

		$this->assertNotSame( '', ZJOB_Supplier_Invoices::unmatch( $early, $admin ), 'matched by its PO: that holds' );
		$hand = ZJOB_Supplier_Invoices::add( 'Supplier A', 'S-3', '2026-03-11', '', 0, $admin );
		$this->assertTrue( ZJOB_Supplier_Invoices::match_by_hand( $hand, $pid, 'read it on the crate', $admin ) );
		$this->assertCount( 2, ZJOB_Supplier_Invoices::for_project( $project, $admin ) );
		$this->assertNotSame( '', ZJOB_Supplier_Invoices::unmatch( $hand, $tech ) );
		$this->assertSame( '', ZJOB_Supplier_Invoices::unmatch( $hand, $admin ) );
		$this->assertCount( 1, ZJOB_Supplier_Invoices::for_project( $project, $admin ) );
	}

	/* ── In the billing system, not a project yet ───────────────────────────────────────────────────────── */

	private static function doc( array $more = array() ): array {
		return $more + array(
			'id' => '7100', 'estimateid' => '7100', 'estimate_number' => '1100', 'customerid' => '88', 'fname' => 'Jordan', 'lname' => 'Example', 'organization' => 'Example Co', 'email' => 'jordan@example.com',
			'street' => '1 Office Road', 'city' => 'Northtown', 'province' => 'AB', 'code' => '11111', 'create_date' => '2026-02-01', 'amount' => array( 'amount' => '220.00' ), 'vis_state' => 0, 'status' => 2, 'ui_status' => 'sent',
			'lines' => array( array( 'name' => 'Location', 'description' => 'Springfield - (QX)', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ) ), array( 'name' => 'Lamp', 'description' => 'brass', 'qty' => '2', 'unit_cost' => array( 'amount' => '100.00' ) ) ),
			'notes' => 'Ring first.', 'terms' => '', 'po_number' => '',
		);
	}

	public function test_an_estimate_only_the_billing_system_has_becomes_a_project(): void {
		$sales = self::factory()->user->create( array( 'role' => 'zdz_sales' ) );
		update_user_meta( $sales, 'zdz_user_initials', 'QX' );
		ZEST_Salesperson::flush();
		$this->bill_estimate( 7100, array( 'estimate_number' => '1100', 'customer_name' => 'Jordan Example', 'rep_code' => 'QX', 'accepted' => 0, 'status_label' => 'sent' ) );
		$this->bill_estimate( 7101, array( 'estimate_number' => '1101', 'customer_name' => 'Jordan Example', 'rep_code' => 'ZZ', 'accepted' => 0 ) );
		$this->bill_estimate( 7102, array( 'estimate_number' => '1102', 'customer_name' => 'Jordan Example', 'vis_state' => 1 ) );
		$this->estimate( array( 'billing_doc_id' => '7103', 'customer_name' => 'Jordan Example' ) );
		$this->bill_estimate( 7103, array( 'customer_name' => 'Jordan Example' ) );
		$asked                     = 0;
		$answer                    = array( 'doc' => null, 'why' => 'down' );
		ZJOB_Billing_Offers::$read = static function () use ( &$asked, &$answer ) {
			$asked++;
			return $answer;
		};

		wp_set_current_user( $sales );
		add_filter( 'zjob_sp_code_meta_keys', static function () { return array( 'zdz_user_initials' ); } );
		$none = ZJOB_Billing_Offers::search( 'jo', $sales );
		$this->assertSame( array(), $none, 'too little to look for' );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertSame( array( '7101', '7100' ), array_column( ZJOB_Billing_Offers::search( 'jordan ex', $admin ), 'id' ), 'neither the deleted one nor the one Estimates has' );
		$this->assertTrue( ZJOB_Billing_Offers::search( 'jordan ex', $admin )[0]['same_name'] );
		$this->bill_estimate( 7109, array( 'estimate_number' => '1109', 'customer_name' => "Sam O'Sample" ) );
		$this->assertSame( array( '7109' ), array_column( ZJOB_Billing_Offers::search( "o\u{2019}sam", $admin ), 'id' ), 'typed on a phone' );
		$this->assertSame( array( '7100' ), array_column( ZJOB_Billing_Offers::search( '1100', $admin ), 'id' ), 'by its number' );
		$this->assertSame( array(), ZJOB_Billing_Offers::search( 'jordan ex', self::factory()->user->create( array( 'role' => 'zdz_tech' ) ) ) );
		$this->assertTrue( ZJOB_Billing_Offers::code_fits( array( 'QX' ), 'AB/QX' ) );
		$this->assertFalse( ZJOB_Billing_Offers::code_fits( array( 'QX' ), 'QXY' ) );

		$answer = array( 'doc' => self::doc(), 'why' => '' );
		$got    = ZJOB_Billing_Offers::bring( '7100', $admin );
		$this->assertTrue( $got['made'], wp_json_encode( $got ) );
		$row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '7100'", ARRAY_A );
		$this->assertSame( array( '1100', '88', 'Jordan Example', 'Example Co', '', 'Springfield', 'QX', (string) $sales, 'created' ), array( $row['billing_doc_num'], $row['billing_cust_id'], $row['customer_name'], $row['customer_org'], $row['customer_street'], $row['customer_city'], $row['salesperson'], (string) $row['created_by'], $row['status'] ), 'the office\'s street is not the job\'s; it is the one\'s whose code it carries' );
		$this->assertSame( 20.0, (float) $row['tax_amount'], 'and it comes to what it comes to there' );
		$again = ZJOB_Billing_Offers::bring( '7100', $admin );
		$this->assertSame( array( $got['project_id'], false, 1 ), array( $again['project_id'], $again['made'], $asked ), 'pressed again it is the same Project, and nobody is asked again' );
		$this->assertSame( array( '7101' ), array_column( ZJOB_Billing_Offers::search( 'jordan ex', $admin ), 'id' ) );
		$this->assertTrue( Zjob_Project_Visibility::may_view_project( $sales, Zjob_Project::get( $got['project_id'] ) ) );
		$this->assertSame( 404, ZJOB_Billing_Offers::bring( '7102', $admin )['status'] );
		$this->assertSame( 403, ZJOB_Billing_Offers::bring( '7101', self::factory()->user->create( array( 'role' => 'zdz_tech' ) ) )['status'] );
	}

	public function test_while_the_billing_system_is_silent_the_project_is_made_from_the_copy_and_completed_later(): void {
		global $wpdb;
		$admin = $this->admin();
		$rows  = static function ( string $what ) use ( $wpdb ) { return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $what ); };
		$this->bill_estimate( 7100, array( 'estimate_number' => '1100', 'customer_name' => 'Jordan Example', 'rep_code' => '', 'accepted' => 0 ) );
		$this->bill_estimate( 7104, array( 'estimate_number' => '1104', 'customer_name' => 'Casey Example', 'rep_code' => '' ) );
		$asked                     = array();
		$answer                    = array( 'doc' => null, 'why' => 'down' );
		ZJOB_Billing_Offers::$read = static function ( string $id ) use ( &$asked, &$answer ) {
			$asked[] = $id;
			return $answer;
		};
		$got = ZJOB_Billing_Offers::bring( '7100', $admin );
		$this->assertTrue( $got['made'], wp_json_encode( $got ) );
		$pid     = $got['project_id'];
		$project = Zjob_Project::get( $pid );
		$this->assertSame( array( 'Jordan Example', 'Springfield' ), array( $project['customer_name'], $project['customer_address'] ) );
		$this->assertSame( 0, $rows( self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '7100'" ), 'no empty estimate that somebody could send or price' );
		ZJOB_Part_Billing::flush();
		$this->assertStringContainsString( 'did not answer', ZJOB_Part_Billing::detail( $project, array(), $admin, array() )['waits'] );
		$this->assertSame( array(), ZJOB_Billing_Offers::search( 'jordan ex', $admin ), 'it is found as a Project now' );
		$again = ZJOB_Billing_Offers::bring( '7100', $admin );
		$this->assertSame( array( $pid, false, 1 ), array( $again['project_id'], $again['made'], count( $asked ) ), 'pressed again it is the same one' );
		$other = ZJOB_Billing_Offers::bring( '7104', $admin )['project_id'];

		$asked = array();
		ZJOB_Billing_Offers::fill_pass();
		$this->assertCount( 1, $asked, 'one question is enough while it is silent' );
		$answer = array( 'doc' => self::doc(), 'why' => '' );
		$ask    = ZJOB_Billing_Offers::$read;
		ZJOB_Billing_Offers::$read = static function ( string $id ) use ( $ask ) {
			return '7104' === $id ? array( 'doc' => null, 'why' => '' ) : $ask( $id );
		};
		$projects = $rows( Zdz_Flow_DB::work_items() );
		ZJOB_Billing_Offers::fill_pass();
		$this->assertSame( $projects, $rows( Zdz_Flow_DB::work_items() ), 'its estimate goes onto the Project that waited, not onto a second one' );
		$eid = (int) ZJOB_Project_Refs::get( $pid, 'estimate' );
		$this->assertSame( '7100', $wpdb->get_var( 'SELECT billing_doc_id FROM ' . self::t( 'zest_estimates' ) . " WHERE id = {$eid}" ) );
		$this->assertSame( '', ZJOB_Billing_Offers::waits( $pid ) );
		$this->assertSame( $pid, Zjob_Project::ensure_for_estimate( $eid ) );
		$asked = array();
		ZJOB_Billing_Offers::fill_pass();
		$this->assertSame( array(), $asked, 'nothing waits; one that is not there any more is not asked for again' );
		$this->assertNotSame( '', ZJOB_Billing_Offers::waits( $other ) );
	}

	public function test_two_who_press_while_only_one_gets_an_answer_make_one_project(): void {
		$admin = $this->admin();
		$this->bill_estimate( 7100, array( 'estimate_number' => '1100', 'customer_name' => 'Jordan Example' ) );
		$other = null;
		ZJOB_Billing_Offers::$read = function ( string $id ) use ( $admin, &$other ) {
			if ( null === $other ) { // while this one waits in vain, a colleague presses and is answered
				$other = array();
				$other = ZJOB_Billing_Offers::bring( $id, $admin );
				return array( 'doc' => null, 'why' => 'down' );
			}
			return array( 'doc' => self::doc(), 'why' => '' );
		};
		$got = ZJOB_Billing_Offers::bring( '7100', $admin );
		$this->assertTrue( $other['made'], wp_json_encode( $other ) );
		$this->assertSame( array( $other['project_id'], false ), array( $got['project_id'], $got['made'] ), 'the same Project, not one from the copy beside it' );
	}

	public function test_one_estimate_without_an_answer_holds_up_no_other_project(): void {
		$admin = $this->admin();
		$down  = static function () { return array( 'doc' => null, 'why' => 'down' ); };
		ZJOB_Billing_Offers::$read = $down;
		$pid = array();
		foreach ( array( 7100, 7105 ) as $id ) {
			$this->bill_estimate( $id, array( 'estimate_number' => (string) ( $id - 6000 ), 'customer_name' => 'Jordan Example' ) );
			$pid[ $id ] = ZJOB_Billing_Offers::bring( (string) $id, $admin )['project_id'];
		}
		ZJOB_Billing_Offers::$read = static function ( string $id ) use ( $down ) { // the newer one never answers
			return '7105' === $id ? $down() : array( 'doc' => self::doc(), 'why' => '' );
		};
		$GLOBALS['wpdb']->query( 'DELETE FROM ' . self::t( 'zana_ledger_estimates' ) . ' WHERE estimate_id = 7100' ); // and the copy is loading anew
		ZJOB_Billing_Offers::fill_pass();
		ZJOB_Billing_Offers::fill_pass();
		$this->assertNotSame( '', ZJOB_Project_Refs::get( $pid[7100], 'estimate' ), 'the older one is completed' );
		$this->assertSame( '', ZJOB_Project_Refs::get( $pid[7105], 'estimate' ) );
		$eid = (int) ZJOB_Project_Refs::get( $pid[7100], 'estimate' );
		$this->assertSame( $pid[7100], Zjob_Project::ensure_for_estimate( $eid ) );
		delete_transient( ZJOB_Billing_Offers::TRIED );
	}

	public function test_a_team_is_offered_its_estimates_where_a_team_sees_its_projects(): void {
		$person = function ( string $code ): int {
			$u = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
			update_user_meta( $u, 'zdz_user_initials', $code );
			return $u;
		};
		add_filter( 'zjob_sp_code_meta_keys', static function () { return array( 'zdz_user_initials' ); } );
		list( $one, $two, $three ) = array( $person( 'QA' ), $person( 'QB' ), $person( 'QD' ) );
		ZEST_Salesperson::flush();
		foreach ( array( 7201 => 'QA', 7202 => 'QB', 7203 => 'QC', 7204 => 'QD' ) as $id => $code ) {
			$this->bill_estimate( $id, array( 'customer_name' => 'Riley Example', 'rep_code' => $code, 'accepted' => 0 ) );
		}
		update_option( ZJOB_Part_Teams::OPTION, array( array( 'key' => 'floor', 'label' => 'Floor', 'people' => array( $one, $two ), 'codes' => array( 'QC' ), 'can' => '' ) ) );
		$ids = static function ( int $uid ): array {
			ZJOB_Part_Teams::flush_memo();
			$got = array_column( ZJOB_Billing_Offers::search( 'riley', $uid ), 'id' );
			sort( $got );
			return $got;
		};
		ZJOB_Billing_Offers::$read = static function () { return array( 'doc' => null, 'why' => 'down' ); }; // there is a billing system
		$this->assertSame( array( '7201' ), $ids( $one ), 'only their own, until the business lets a team see its Projects' );
		update_option( ZJOB_Part_Teams::SEE_OPTION, 1 );
		$this->assertSame( array( '7201', '7202', '7203' ), $ids( $one ), 'a colleague\'s, and one with the team\'s code' );
		$this->assertSame( array( '7204' ), $ids( $three ), 'nobody else\'s' );

		ZJOB_Billing_Offers::$read = static function ( string $id ) {
			return array( 'doc' => self::doc( array( 'id' => $id, 'estimateid' => $id, 'lines' => array( array( 'name' => 'Location', 'description' => 'Springfield - (QB)', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ) ) ) ) ), 'why' => '' );
		};
		wp_set_current_user( $one );
		$got = ZJOB_Billing_Offers::bring( '7202', $one );
		$this->assertTrue( $got['made'] ?? false, wp_json_encode( $got ) );
		$this->assertSame( (string) $two, (string) $GLOBALS['wpdb']->get_var( 'SELECT created_by FROM ' . self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '7202'" ), 'it is its seller\'s, not the one\'s who looked for it' );
		$this->assertSame( 403, ZJOB_Billing_Offers::bring( '7204', $one )['status'] );
		ZJOB_Billing_Offers::$read = static function () { return array( 'doc' => null, 'why' => 'down' ); };
		$got = ZJOB_Billing_Offers::bring( '7203', $one );
		$this->assertTrue( $got['made'] ?? false, 'nobody here holds that code: whoever asked for it can open it' );
		update_option( ZJOB_Part_Teams::OPTION, array( array( 'key' => 'floor', 'label' => 'Floor', 'people' => array( $two ), 'codes' => array( 'QC' ), 'can' => '' ) ) );
		ZJOB_Part_Teams::flush_memo();
		ZJOB_Billing_Offers::$read = static function ( string $id ) {
			return array( 'doc' => self::doc( array( 'id' => $id, 'estimateid' => $id, 'lines' => array( array( 'name' => 'Location', 'description' => 'Springfield - (QC)', 'qty' => '1', 'unit_cost' => array( 'amount' => '0' ) ) ) ) ), 'why' => '' );
		};
		ZJOB_Billing_Offers::fill_pass();
		$this->assertSame( '0', (string) $GLOBALS['wpdb']->get_var( 'SELECT created_by FROM ' . self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '7203'" ), 'completed after they left the team: the estimate is not theirs' );
	}

	public function test_one_that_was_accepted_there_is_accepted_here_and_wakes_nobody(): void {
		$admin = $this->admin();
		$this->bill_estimate( 7100, array( 'estimate_number' => '1100' ) );
		ZJOB_Billing_Offers::$read = static function () {
			return array( 'doc' => self::doc( array( 'ui_status' => 'accepted', 'accepted' => true, 'status' => 5, 'city' => 'Springfield' ) ), 'why' => '' );
		};
		$told = 0;
		add_action( 'zest_estimate_accepted', static function () use ( &$told ) { $told++; } );
		$got = ZJOB_Billing_Offers::bring( '7100', $admin );
		$row = $GLOBALS['wpdb']->get_row( 'SELECT * FROM ' . self::t( 'zest_estimates' ) . " WHERE billing_doc_id = '7100'", ARRAY_A );
		$this->assertSame( array( 'accepted', '1 Office Road', 0 ), array( $row['status'], $row['customer_street'], $told ) );
		$this->assertSame( 'accepted', Zjob_Project::quote_state( $got['project_id'] ) );
	}

	/* ── Which finished jobs have no invoice ────────────────────────────────────────────────────────────── */

	public function test_which_finished_jobs_have_no_invoice(): void {
		$admin = $this->admin();
		$tech  = self::factory()->user->create( array( 'role' => 'zdz_tech' ) );
		$job   = function ( int $estimate, string $name, string $status = 'done' ) use ( $tech ): int {
			return $this->put( 'zdz_jobs', array( 'estimate_id' => $estimate, 'customer_name' => $name, 'component' => 'other', 'assigned_user_id' => $tech, 'status' => $status, 'closed_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		};
		foreach ( array( 7001 => 'None', 7002 => 'Billed', 7003 => 'Gone', 7004 => 'Marked', 7005 => 'Unknown' ) as $bid => $name ) {
			list( $e, ) = $this->estimate( array( 'billing_doc_id' => (string) $bid, 'billing_doc_num' => (string) ( $bid - 6000 ) ) );
			$job( $e, $name );
			if ( 7001 === $bid ) {
				$job( $e, $name );
				$job( $e, $name, 'open' );
			}
			if ( 7005 !== $bid ) {
				$this->bill_estimate( $bid, 7004 === $bid ? array( 'invoiced' => 1 ) : array() );
			}
		}
		$job( 0, 'Alone' );
		$this->bill_invoice( 9002, 7002 );
		$this->bill_invoice( 9003, 7003, array( 'vis_state' => 1, 'invoice_number' => '1903' ) );
		ZJOB_Part_Billing::flush();
		$r  = ZJOB_Billing_Gaps::from_capability( array( 'user_id' => $admin ) );
		$by = array_column( $r['groups'], 'state', 'customer' );
		ksort( $by );
		$this->assertSame( array( 'Alone' => 'no_estimate', 'Billed' => 'invoiced', 'Gone' => 'gone', 'Marked' => 'marked', 'None' => 'none', 'Unknown' => 'unknown' ), $by );
		$this->assertSame( array( 7, 0 ), array( $r['scanned'], $r['hidden'] ) );
		$g = array_column( $r['groups'], null, 'customer' );
		$this->assertSame( array( '1001', 1, '1903' ), array( $g['None']['estimate'], $g['None']['open_parts'], $g['Gone']['invoice'] ), 'one line for one estimate' );
		self::read_at( 86400 );
		ZJOB_Part_Billing::flush();
		$by = array_column( ZJOB_Billing_Gaps::from_capability( array( 'user_id' => $admin ) )['groups'], 'state', 'customer' );
		$this->assertSame( array( 'unknown', 'invoiced', 'gone' ), array( $by['None'], $by['Billed'], $by['Gone'] ), 'an old copy never says that there is none' );
		$r = ZJOB_Billing_Gaps::from_capability( array( 'user_id' => $tech ) );
		$this->assertSame( array( 7, 6, array() ), array( $r['scanned'], $r['hidden'], $r['groups'] ), 'whoever sees no money is told only how many' );
		$this->assertFalse( ZJOB_Billing_Gaps::from_capability( array( 'user_id' => $admin, 'is_kiosk' => true ) )['success'] );

		self::read_at( 600 );
		ZJOB_Part_Billing::flush();
		$said = ZANA_Billing_Gaps::jobs_answer( $admin, 'which finished jobs have no invoice?' );
		foreach ( array( 'Finished, no invoice yet: 1', '**None**', 'estimate #1001 was not made into an invoice', 'the invoice was deleted: 1', 'invoice #1903 was deleted', 'with no estimate: 1' ) as $w ) {
			$this->assertStringContainsString( $w, $said );
		}
		$this->assertStringNotContainsString( '**Billed**', $said );
		$this->bill_estimate( 7200, array( 'customer_name' => 'Elsewhere', 'estimate_number' => '1200' ) );
		$this->bill_invoice( 9200, 7200, array( 'vis_state' => 1, 'invoice_number' => '1920' ) );
		$this->assertStringContainsString( 'Elsewhere', ZANA_Billing_Gaps::jobs_answer( $admin, 'which jobs had their invoice deleted?', 'deleted' ) );
	}

	public function test_accepted_work_that_was_visited_and_never_invoiced(): void {
		$admin = $this->admin();
		$day   = static function ( int $ago ): string { return gmdate( 'Y-m-d', time() - 86400 * $ago ); };
		$book  = function ( string $title, string $day, array $more = array() ) use ( $admin ): void {
			$this->assertTrue( ZSCH_Appointments::create( $admin, $more + array( 'title' => $title, 'start_local' => $day . ' 09:00:00', 'end_local' => $day . ' 11:00:00', 'calendar_scope' => 'shared' ) )['success'] ?? false );
		};
		$this->estimate( array( 'billing_doc_id' => '7301', 'customer_name' => 'Robin Lee', 'customer_street' => '40 Sample Lane', 'accepted_at' => $day( 25 ) . ' 10:00:00' ) );
		$this->bill_estimate( 7301, array( 'customer_id' => 301, 'customer_name' => 'Robin Lee', 'est_date' => $day( 40 ), 'amount' => '400.00' ) );
		$this->bill_estimate( 7302, array( 'customer_id' => 302, 'customer_name' => 'Casey Example', 'est_date' => $day( 40 ) ) );
		$this->bill_estimate( 7303, array( 'customer_id' => 303, 'customer_name' => 'Morgan Hill', 'est_date' => $day( 40 ) ) );
		$this->bill_invoice( 9303, 0, array( 'customer_id' => 303, 'inv_date' => $day( 5 ) ) );
		$book( 'Second trip', $day( 30 ), array( 'location' => '40 Sample Lane' ) ); // before it was accepted
		$book( 'Deliver', $day( 20 ), array( 'location' => '40 Sample Lane, Springfield' ) );
		$book( 'Morgan Hill', $day( 10 ) );
		if ( ZDZ_DB_Watch::is_sqlite() ) { // it does not know the calendar's own statement, which reaches for series
			ZSCH_Past_Visits::$read = static function ( $uid, $a, $b ) {
				global $wpdb;
				return array_map( array( 'ZSCH_Appointments', 'shape_row' ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::t( 'zsch_appointments' ) . ' WHERE start_utc < %s AND end_utc > %s', $b, $a ), ARRAY_A ) );
			};
		}
		$said = ZANA_Billing_Gaps::jobs_answer( $admin, 'which finished jobs have no invoice?' );
		$this->assertStringContainsString( 'visited since, but not invoiced: 1', $said );
		$this->assertMatchesRegularExpression( '/\*\*Robin Lee\*\* .* visited [^,]+, \d{4} \(Deliver\), found by the address$/mu', $said );
		$this->assertStringContainsString( 'no visit found: 1', $said );
		$this->assertStringContainsString( '**Casey Example**', $said );
		$this->assertStringNotContainsString( 'Morgan Hill', $said, 'invoiced since' );
	}

	/* ── What happened to each invoice ───────────────────────────────────────────────────────────────────── */

	public function test_what_happened_to_an_invoice_is_read_once_an_hour_and_shown_to_whoever_sees_money(): void {
		global $wpdb;
		$t   = ZJOB_Billing_History::table();
		$row = static function ( string $id ) use ( $wpdb, $t ) { return $wpdb->get_row( "SELECT * FROM {$t} WHERE invoice_id = '{$id}'", ARRAY_A ); };
		$one = function ( string $pid, int $uid ) {
			ZJOB_Part_Billing::flush();
			return ZJOB_Part_Billing::invoices( $pid, $uid )[0] ?? array();
		};
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7101' ) );
		$this->bill_estimate( 7101 );
		$this->bill_invoice( 9101, 7101, array( 'fb_updated' => '2026-03-04 10:00:00' ) );
		$admin = $this->admin();

		ZJOB_Billing_History::$reader = 'nobody_here';
		$this->assertSame( array( array(), '' ), array( $one( $pid, $admin )['events'], $one( $pid, $admin )['none'] ), 'a billing system without a history: as it always was' );
		$this->assertNull( $row( '9101' ), 'and nothing is asked for' );

		$asked = array();
		$logs  = array( array( 'event' => 'invoice_sent', 'created_at' => '2026-03-04 11:00:00', 'name' => 'Alex Reed' ), array( 'event' => 'invoice_viewed', 'created_at' => '2026-03-05 08:00:00' ), array( 'event' => 'payment_settings_updated', 'created_at' => '2026-03-05 09:00:00' ) );
		$doc   = array( 'id' => 9101, 'updated' => '2026-03-04 10:00:00', 'audit_logs' => $logs );
		ZJOB_Billing_History::$reader = static function ( string $id, int $seconds ) use ( &$asked, &$doc ) {
			$asked[] = $id;
			return $doc;
		};
		$this->assertStringContainsString( 'within the hour', $one( $pid, $admin )['none'] );
		$this->assertNotNull( $row( '9101' )['wanted_at'], 'the next pass takes it first' );
		$this->assertSame( array(), $asked, 'nobody waited for the billing system' );
		$this->assertSame( array(), $one( $pid, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ), 'who may not see the money sees nothing of it' );

		$this->assertSame( array( 'read' => 1, 'failed' => 0, 'left' => 0 ), ZJOB_Billing_History::pass() );
		$is = $one( $pid, $admin );
		$this->assertSame( array( 'Sent', 'Opened by the customer' ), array_column( $is['events'], 'what' ) );
		$this->assertSame( '', $is['none'] );
		$this->assertStringNotContainsString( 'Alex', (string) $row( '9101' )['events_json'], 'no name is kept' );
		$this->assertStringStartsWith( 'opened ', ZJOB_Part_Billing::newest_said( $pid ) );

		$this->assertSame( 0, ZJOB_Billing_History::pass()['read'], 'an open one is not asked for again within six hours' );
		$wpdb->update( self::t( 'zana_ledger_invoices' ), array( 'fb_updated' => '2026-03-06 10:00:00' ), array( 'invoice_id' => 9101 ) );
		unset( $doc['audit_logs'] );
		$doc['updated'] = '2026-03-06 10:00:00';
		$this->assertSame( 1, ZJOB_Billing_History::pass()['read'], 'one that changed is' );
		$this->assertSame( array( 'Sent', 'Opened by the customer' ), array_column( $one( $pid, $admin )['events'], 'what' ), 'an answer without the history takes nothing away' );
		$doc = array( 'audit_logs' => array_merge( $logs, array( array( 'event' => 'payment_reminder_sent', 'created_at' => '2026-03-06 10:00:00' ) ) ), 'updated' => '2026-03-06 10:00:00' );
		$this->assertSame( 1, ZJOB_Billing_History::pass()['read'], 'and it is asked again' );
		$this->assertSame( 'Reminder sent', array_slice( $one( $pid, $admin )['events'], -1 )[0]['what'] );
		$this->assertSame( 0, ZJOB_Billing_History::pass()['read'] );

		$wpdb->update( self::t( 'zana_ledger_invoices' ), array( 'fb_updated' => '2026-03-07 10:00:00' ), array( 'invoice_id' => 9101 ) );
		$doc = null;
		$this->assertSame( 1, ZJOB_Billing_History::pass()['failed'] );
		$this->assertSame( array( 'read' => 0, 'failed' => 0, 'left' => 0 ), ZJOB_Billing_History::pass(), 'not again before tomorrow' );
		$this->assertCount( 3, $one( $pid, $admin )['events'], 'what was kept stays' );
	}

	public function test_a_billing_system_that_does_not_say_when_is_not_asked_for_the_same_ones_for_ever(): void {
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7102' ) );
		$this->bill_estimate( 7102 );
		$paid = range( 9201, 9200 + ZJOB_Billing_History::MAX_CALLS );
		foreach ( array_merge( array( 9100 ), $paid ) as $id ) {
			$this->bill_invoice( $id, 7102, array( 'fb_updated' => '2026-03-04 10:00:00', 'outstanding' => 9100 === $id ? '50.00' : '0.00' ) );
		}
		ZJOB_Part_Billing::flush();
		ZJOB_Part_Billing::po_invoice( $pid );
		$asked = array();
		$now   = time();
		ZJOB_Billing_History::$reader = static function ( string $id ) use ( &$asked ) {
			$asked[] = $id;
			return array( 'id' => (int) $id, 'audit_logs' => array( array( 'event' => 'invoice_sent', 'created_at' => '2026-03-04 11:00:00' ) ) );
		};
		foreach ( array( 0, 1 ) as $hour ) {
			ZJOB_Billing_History::$now = $now + 3600 * $hour;
			ZJOB_Billing_History::pass();
		}
		$asked = array();
		ZJOB_Billing_History::$now = $now + 86400;
		ZJOB_Billing_History::pass();
		ZJOB_Billing_History::$now = null;
		$this->assertSame( array( '9100' ), $asked, 'each was read once; only the open one is looked at again' );
	}

	public function test_no_more_invoices_than_one_pass_may_ask_for(): void {
		list( , $pid ) = $this->estimate( array( 'billing_doc_id' => '7102' ) );
		$this->bill_estimate( 7102 );
		for ( $i = 1; $i <= ZJOB_Billing_History::MAX_CALLS + 3; $i++ ) {
			$this->bill_invoice( 9200 + $i, 7102 );
		}
		ZJOB_Part_Billing::flush();
		ZJOB_Part_Billing::po_invoice( $pid );
		$asked = array();
		ZJOB_Billing_History::$reader = static function ( string $id ) use ( &$asked ) {
			$asked[] = $id;
			return array( 'audit_logs' => array() );
		};
		$got = ZJOB_Billing_History::pass();
		$this->assertSame( array( ZJOB_Billing_History::MAX_CALLS, 3 ), array( $got['read'], $got['left'] ) );
		$this->assertSame( (string) ( 9200 + ZJOB_Billing_History::MAX_CALLS + 3 ), $asked[0], 'the newest first' );
	}
}
