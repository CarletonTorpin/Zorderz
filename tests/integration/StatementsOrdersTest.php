<?php
/**
 * Material orders on a real database: an order started from the estimate, confirmed by two people, approved, ordered, taken
 * back and discarded, who is told of each, the ticks of its checks, and what the desk counts.
 *
 * @package Zorderz\Tests
 */

final class StatementsOrdersTest extends ZDZ_Database_Case {

	/** @var int who sold it, who orders materials, an administrator, and somebody with no tie to the job */
	private $seller, $buyer, $admin, $other;

	/** @var string the Project; @var int its estimate */
	private $pid, $estimate;

	public function set_up() {
		parent::set_up();
		$this->seller = $this->person( 'Alex Reed' );
		$this->buyer  = $this->person( 'Jordan Hill' );
		$this->other  = $this->person( 'Sam Park' );
		$this->admin  = $this->person( 'Riley Stone', 'administrator' );
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		update_option( ZJOB_Project_Orders::OPT_OPERATORS, array( 'ids' => array( $this->buyer ), 'self_ok' => array() ) );
		update_option( ZJOB_Project_Orders::OPT_PO, array( 'approvers' => array( $this->admin ) ) );
		update_option( ZJOB_Project_Orders::OPT_FORMS, array( 'alpha' => array(
			'label' => 'Alpha lamps', 'supplier' => 'alpha', 'max_units' => 4, 'takes' => array( 'words' => array( 'lamp' ) ),
			'unit_fields' => array( array( 'k' => 'item', 'label' => 'Item', 'required' => true ), array( 'k' => 'size', 'label' => 'Size', 'required' => true ), array( 'k' => 'qty', 'label' => 'Quantity', 'type' => 'number' ) ),
		) ) );
		update_user_meta( $this->buyer, 'zdz_data_permissions', array( Zjob_Project_Visibility::KEY_TEAM_PROJECTS => 'allow' ) );
		self::forget();
		$this->estimate = $this->put( 'zest_estimates', array(
			'items_json'    => wp_json_encode( array(
				array( 'description' => 'Reading lamp', 'sub_description' => 'White', 'quantity' => 2, 'unit_price' => 80, 'dimensions' => '12 x 24' ),
				array( 'description' => 'Desk lamp', 'quantity' => 1, 'unit_price' => 60 ),
				array( 'description' => 'Shelf', 'quantity' => 1, 'unit_price' => 20 ),
			) ),
			'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ), 'customer_name' => 'Casey Example', 'created_by' => $this->seller,
		) );
		$this->pid = Zjob_Project::ensure_for_estimate( $this->estimate );
		$this->assertMatchesRegularExpression( '/\A[0-9A-Z]{26}\z/', $this->pid );
		add_filter( 'zjob_order_job_invoice', array( $this, 'invoice' ), 10, 2 );
	}

	/** @var string[] the invoice number of each Project */
	private $invoices = array();

	public function invoice( $n, $project ) {
		return $this->invoices[ (string) ( $project['id'] ?? '' ) ] ?? $n;
	}

	public function tear_down() {
		parent::tear_down();
		self::forget();
	}

	private static function forget(): void {
		ZJOB_Project_Orders::flush_memo();
		ZDZ_Data_Permissions::flush_cache();
	}

	/** One press of a person's; the panel it answers with. */
	private function press( int $uid, string $op, array $in = array(), string $pid = '' ): array {
		$r = $this->ask( $uid, $op, $in, $pid );
		$this->assertIsArray( $r, $op . ': ' . ( is_wp_error( $r ) ? $r->get_error_message() : '' ) );
		return $r;
	}

	private function ask( int $uid, string $op, array $in = array(), string $pid = '' ) {
		wp_set_current_user( $uid );
		self::forget();
		if ( isset( $in['body'] ) ) {
			$in['body'] = wp_slash( wp_json_encode( $in['body'] ) );
		}
		return ZJOB_Project_Orders::act( $uid, $op, '' !== $pid ? $pid : $this->pid, $in );
	}

	private function refused( $r, string $says = '' ): string {
		$this->assertInstanceOf( WP_Error::class, $r );
		if ( '' !== $says ) {
			$this->assertStringContainsString( $says, $r->get_error_message() );
		}
		return $r->get_error_code();
	}

	/** Who was told what, of material orders: person => titles, the newest last. */
	private function told(): array {
		$out = array();
		foreach ( $GLOBALS['wpdb']->get_results( 'SELECT * FROM ' . self::t( 'zdz_notifications' ) . ' ORDER BY id' ) as $r ) {
			if ( ZJOB_Order_Notices::TYPE === $r->alert_type ) {
				$out[ (int) $r->user_id ][] = $r->title . ' | ' . $r->message;
			}
		}
		return $out;
	}

	private function started( array $in = array() ): array {
		$r = $this->press( $this->seller, 'start', $in + array( 'form' => 'alpha' ) );
		return array( $r, (int) $r['started']['id'] );
	}

	private function row( int $id ): array {
		return (array) $GLOBALS['wpdb']->get_row( $GLOBALS['wpdb']->prepare( 'SELECT * FROM ' . ZJOB_Project_Orders::table() . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/* ── From the estimate to ordered ────────────────────────────────────────────────────────────────────────── */

	public function test_an_order_from_the_estimate_to_ordered(): void {
		list( $r, $id ) = $this->started();
		$this->assertSame( 2, $r['started']['used'] );
		$this->assertSame( array( array( 'name' => 'Shelf', 'why' => 'Not one of this form\'s products.' ) ), $r['started']['left_out'] );
		$o = $r['orders'][0];
		$this->assertSame( array( 'Reading lamp', '12 x 24', '2', '' ), array( $o['body']['units'][0]['item'], $o['body']['units'][0]['size'], $o['body']['units'][0]['qty'], $o['body']['units'][1]['size'] ) );
		$this->assertStringContainsString( 'no invoice yet', $o['po_refusal'] );
		$this->assertFalse( $o['can_confirm']['seller'], 'a draft without a PO is confirmed by nobody' );
		$this->refused( $this->ask( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) ), 'no invoice yet' );
		$this->assertSame( array(), $this->told() );

		$this->invoices[ $this->pid ] = '1001';
		$r = $this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) );
		$this->assertSame( array( 'PO-1001', 1 ), array( $r['orders'][0]['po'], $r['told'] ) );
		$told = $this->told();
		$this->assertSame( array( $this->buyer ), array_keys( $told ) );
		$this->assertStringContainsString( 'A material order to check', $told[ $this->buyer ][0] );
		$this->assertStringContainsString( 'Alex confirmed the order "Alpha lamps" as sold: 2 lines. It waits to be checked.', $told[ $this->buyer ][0] );
		$this->assertStringNotContainsString( 'Casey', explode( ' | ', $told[ $this->buyer ][0] )[0], 'the title stands on a lock screen' );
		$this->assertSame( 0, $this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) )['told'], 'pressed again: it stands already' );

		// Whoever orders materials has no tie to the job, and works on its orders all the same.
		$body = $r['orders'][0]['body'];
		$body['units'][1]['size'] = '10 x 10';
		$r    = $this->press( $this->buyer, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => $body ) );
		$this->assertSame( array( 2, 'Alex', 'old' ), array( $r['orders'][0]['rev'], $r['orders'][0]['against']['who'], $r['orders'][0]['track'][0]['state'] ) );
		$r    = $this->press( $this->buyer, 'confirm', array( 'order_id' => $id, 'rev' => 2, 'side' => 'operator' ) );
		$this->assertSame( 1, $r['told'] );
		$this->assertStringContainsString( 'It differs from what Alex confirmed (theirs first, now this): Item 2 size: "blank" -> "10 x 10".', $this->told()[ $this->seller ][0] );
		$this->assertTrue( $r['orders'][0]['can_order'] );

		$this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 2, 'via' => '' ) ), 'Pick how it was placed' );
		$this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 2, 'via' => 'phone', 'on' => gmdate( 'Y-m-d', time() + 5 * 86400 ) ) ), 'Pick the day' );
		$this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 2, 'via' => 'phone', 'placed_by' => 999999 ) ), 'Pick who' );
		$this->assertSame( 'zjob_order_raced', $this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 1, 'via' => 'phone' ) ) ) );
		$this->refused( $this->ask( $this->seller, 'ordered', array( 'order_id' => $id, 'rev' => 2, 'via' => 'phone' ) ), 'Only the people who check and order' );
		$r = $this->press( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 2, 'via' => 'counter', 'placed_by' => $this->other, 'on' => '2026-01-05' ) );
		$this->assertSame( array( 'ordered', '2026-01-05', 1 ), array( $r['orders'][0]['status'], $r['orders'][0]['ordered_on'], $r['told'] ) );
		$this->assertStringContainsString( 'at the counter, by Sam', $r['orders'][0]['track'][2]['said'] );
		$row = $this->row( $id );
		$this->assertSame( array( (string) $this->other, 'counter', (string) $this->buyer, '2026-01-05' ), array( $row['placed_by'], $row['placed_via'], $row['ordered_by'], $row['ordered_on'] ) );
		$this->assertMatchesRegularExpression( '/placed on PO-1001: at the counter by Sam, .*Jan 5/', $this->told()[ $this->seller ][1] );
		$this->refused( $this->ask( $this->buyer, 'save', array( 'order_id' => $id, 'rev' => 2, 'body' => $body ) ), 'not open' );

		$r   = $this->press( $this->buyer, 'undo', array( 'order_id' => $id ) );
		$row = $this->row( $id );
		$this->assertSame( array( 'open', '0', '', '0', null, null ), array( $row['status'], $row['placed_by'], $row['placed_via'], $row['ordered_by'], $row['ordered_at'], $row['ordered_on'] ) );
		$this->assertSame( 1, $r['told'] );
		$this->assertTrue( $r['orders'][0]['can_order'], 'the confirmations stand' );
	}

	public function test_a_changed_po_makes_both_check_again(): void {
		$this->invoices[ $this->pid ] = '1001';
		list( , $id ) = $this->started();
		$this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) );
		$this->press( $this->buyer, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'operator' ) );
		$this->invoices[ $this->pid ] = '1002';
		$o = $this->press( $this->buyer, 'view' )['orders'][0];
		$this->assertSame( array( 'PO-1002', 'old', 'old', false ), array( $o['po'], $o['track'][0]['state'], $o['track'][1]['state'], $o['can_order'] ) );
		$this->assertStringContainsString( 'the PO changed (it was PO-1001), check again', $o['track'][1]['said'] );
		$this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 1, 'via' => 'phone' ) ), 'Confirm the order as it is now' );
	}

	public function test_nobody_checks_their_own_order_unless_an_administrator_says_so(): void {
		$this->invoices[ $this->pid ] = '1001';
		update_option( ZJOB_Project_Orders::OPT_OPERATORS, array( 'ids' => array( $this->seller, $this->buyer ), 'self_ok' => array() ) );
		list( $r, $id ) = $this->started();
		$this->assertSame( array( 'seller' => true, 'operator' => false ), $r['orders'][0]['can_confirm'] );
		$this->refused( $this->ask( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'operator' ) ), 'cannot confirm' );
		update_option( ZJOB_Project_Orders::OPT_OPERATORS, array( 'ids' => array( $this->seller, $this->buyer ), 'self_ok' => array( $this->seller ) ) );
		$this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) );
		$this->assertTrue( $this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'operator' ) )['orders'][0]['can_order'] );
		update_option( ZJOB_Project_Orders::OPT_OPERATORS, array( 'ids' => array( $this->seller, $this->buyer ), 'self_ok' => array() ) );
		$this->refused( $this->ask( $this->buyer, 'ordered', array( 'order_id' => $id, 'rev' => 1, 'via' => 'phone' ) ), 'needs a check by another person' );
	}

	public function test_two_people_saving_at_once_never_overwrite_each_other(): void {
		list( $r, $id ) = $this->started();
		$mine = $theirs = $r['orders'][0]['body'];
		$mine['notes']  = 'Mine';
		$theirs['notes'] = 'Theirs';
		$this->press( $this->buyer, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => $theirs ) );
		$this->assertSame( 'zjob_order_raced', $this->refused( $this->ask( $this->seller, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => $mine ) ) ) );
		$this->assertSame( 'Theirs', $this->press( $this->seller, 'view' )['orders'][0]['body']['notes'] );
		$many          = $mine;
		$many['units'] = array_fill( 0, 5, array( 'item' => 'Lamp' ) );
		$this->refused( $this->ask( $this->seller, 'save', array( 'order_id' => $id, 'rev' => 2, 'body' => $many ) ), 'has room for 4' );
	}

	public function test_who_may_touch_an_order(): void {
		list( $r, $id ) = $this->started();
		$this->assertTrue( $r['orders'][0]['can_discard'] );
		update_user_meta( $this->other, 'zdz_data_permissions', array( Zjob_Project_Visibility::KEY_TEAM_PROJECTS => 'deny' ) );
		$this->refused( $this->ask( $this->other, 'view' ), 'not available' );
		update_user_meta( $this->other, 'zdz_data_permissions', array( Zjob_Project_Visibility::KEY_TEAM_PROJECTS => 'allow' ) );
		foreach ( array( 'view', 'start', 'save', 'confirm', 'ordered', 'undo', 'check', 'orig', 'discard' ) as $op ) {
			$this->refused( $this->ask( $this->other, $op, array( 'order_id' => $id, 'rev' => 1, 'form' => 'alpha', 'side' => 'seller' ) ), 'not change it' ); // seeing it makes nobody a side
		}
		update_user_meta( $this->buyer, 'zdz_data_permissions', array( Zjob_Project_Visibility::KEY_TEAM_PROJECTS => 'deny' ) );
		$this->refused( $this->ask( $this->buyer, 'view' ), 'not available' ); // named to order, but it cannot be opened
		update_user_meta( $this->buyer, 'zdz_data_permissions', array( Zjob_Project_Visibility::KEY_TEAM_PROJECTS => 'allow' ) );
		$this->refused( $this->ask( $this->seller, 'approve', array( 'order_id' => $id, 'yes' => 1 ) ), 'Only an approver' );
		$this->refused( $this->ask( $this->seller, 'ordered', array( 'order_id' => $id + 100 ) ), 'could not be found' );
		$p2 = $this->a_job( 'Morgan Example', $this->buyer );
		$this->refused( $this->ask( $this->buyer, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => array() ), $p2 ), 'could not be found' );
		$again = $this->press( $this->seller, 'start', array( 'form' => 'alpha' ) );
		$this->assertSame( array( $id ), array_column( $again['orders'], 'id' ), 'the same press arriving twice is one order' );
	}

	/** Another estimate's Project. */
	private function a_job( string $customer, int $by ): string {
		return Zjob_Project::ensure_for_estimate( $this->put( 'zest_estimates', array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'customer_name' => $customer, 'created_by' => $by ) ) );
	}

	public function test_only_whoever_started_it_or_orders_it_throws_it_away(): void {
		$r  = $this->press( $this->buyer, 'start', array( 'form' => 'alpha' ) );
		$id = (int) $r['started']['id'];
		$this->refused( $this->ask( $this->seller, 'discard', array( 'order_id' => $id ) ), 'Only whoever started this order' );
		$this->assertSame( array(), $this->press( $this->buyer, 'discard', array( 'order_id' => $id ) )['orders'] );
		$this->assertSame( 'discarded', $this->row( $id )['status'] );
	}

	/* ── A warranty order's original job ─────────────────────────────────────────────────────────────────────── */

	public function test_a_warranty_order_names_its_original_job_also_later(): void {
		$this->invoices[ $this->pid ] = '1001';
		$first = $this->a_job( 'Casey Example', $this->seller );
		$alien = $this->a_job( 'Robin Example', $this->admin );
		$this->invoices[ $first ] = '0900';
		list( $r, $id ) = $this->started();
		$this->refused( $this->ask( $this->seller, 'orig', array( 'order_id' => $id, 'orig' => $first ) ), 'Only a warranty or service order' );
		$body         = $r['orders'][0]['body'];
		$body['kind'] = 'warranty';
		$this->press( $this->seller, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => $body ) );
		$this->refused( $this->ask( $this->seller, 'orig', array( 'order_id' => $id, 'orig' => $alien ) ), 'could not be found' );
		$this->refused( $this->ask( $this->seller, 'orig', array( 'order_id' => $id, 'orig' => '01J8ZQ4T7M0000000000000001' ) ), 'could not be found' );
		$o = $this->press( $this->seller, 'orig', array( 'order_id' => $id, 'orig' => $first ) )['orders'][0];
		$this->assertSame( array( 'PO-0900', (string) Zjob_Project::get( $first )['human_code'] ), array( $o['po'], $o['orig']['code'] ) );
		$this->assertSame( 'PO-1001', $this->press( $this->seller, 'orig', array( 'order_id' => $id, 'orig' => '' ) )['orders'][0]['po'], 'taken back: this job' );
		$found = ZJOB_Project_Orders::find_jobs( $this->seller, $this->pid, (string) Zjob_Project::get( $first )['human_code'] );
		$this->assertSame( array( $first ), array_column( $found['found'], 'id' ) );
		$this->assertSame( array(), ZJOB_Project_Orders::find_jobs( $this->seller, $this->pid, (string) Zjob_Project::get( $alien )['human_code'] )['found'], 'never a job they do not work on' );
	}

	/* ── Shop stock ──────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_shop_stock_is_asked_for_answered_and_asked_again_when_it_changes(): void {
		$body = array( 'units' => array( array( 'item' => 'Desk lamp', 'size' => '10 x 10', 'qty' => 5 ) ) );
		$this->refused( $this->ask( $this->buyer, 'start', array( 'form' => 'alpha', 'body' => $body ), 'stock' ), 'Say why the shop needs' );
		$this->refused( $this->ask( $this->seller, 'start', array( 'form' => 'alpha', 'body' => $body, 'why' => 'We ran out' ), 'stock' ), 'not available' );
		$r  = $this->press( $this->buyer, 'start', array( 'form' => 'alpha', 'body' => $body, 'why' => 'We ran out' ), 'stock' );
		$id = (int) $r['started']['id'];
		$this->assertSame( array( 1, 'We ran out', '' ), array( $r['told'], $r['orders'][0]['approval']['why'], $r['orders'][0]['body']['notes'] ) );
		$this->assertStringContainsString( 'Jordan asks for shop stock (Alpha lamps): "We ran out".', $this->told()[ $this->admin ][0] );
		$this->assertSame( array( 'to_approve' => 1, 'to_match' => 0 ), ZJOB_Materials_Desk::counts( $this->admin ) );
		$this->assertSame( array( 'to_approve' => 0, 'to_match' => 0 ), ZJOB_Materials_Desk::counts( $this->buyer ), 'nothing for them to answer' );
		$this->assertSame( array( 'to_approve' => 0, 'to_match' => 0 ), ZJOB_Materials_Desk::counts( $this->seller ) );

		$this->refused( $this->ask( $this->admin, 'approve', array( 'order_id' => $id, 'rev' => 1, 'yes' => '' ), 'stock' ), 'Say why it is declined' );
		$r = $this->press( $this->admin, 'approve', array( 'order_id' => $id, 'rev' => 1, 'yes' => 1, 'answer' => 'Go on' ), 'stock' );
		$this->assertSame( array( 'approved', 'PO-STOCK-' . $id, 1 ), array( $r['orders'][0]['approval']['state'], $r['orders'][0]['po'], $r['told'] ) );
		$this->assertStringContainsString( 'Riley approved it. Its PO is PO-STOCK-' . $id . '. "Go on".', $this->told()[ $this->buyer ][0] );

		$body                    = $r['orders'][0]['body'];
		$body['units'][0]['qty'] = 50;
		$r                       = $this->press( $this->buyer, 'save', array( 'order_id' => $id, 'rev' => 1, 'body' => $body ), 'stock' );
		$this->assertSame( array( 'asked', true, '', 1 ), array( $r['orders'][0]['approval']['state'], $r['orders'][0]['approval']['changed'], $r['orders'][0]['po'], $r['told'] ) );
		$this->assertSame( 1, ZJOB_Materials_Desk::counts( $this->admin )['to_approve'], 'the count sees it again' );
		$this->press( $this->admin, 'approve', array( 'order_id' => $id, 'rev' => 2, 'yes' => '', 'answer' => 'Too many' ), 'stock' );
		$this->assertSame( array( 'approved', 'declined' ), array( json_decode( $this->row( $id )['approval'], true )['history'][0]['state'], json_decode( $this->row( $id )['approval'], true )['state'] ) );
		$this->assertStringContainsString( 'Riley declined it: "Too many".', end( $this->told()[ $this->buyer ] ) );
		$this->refused( $this->ask( $this->buyer, 'confirm', array( 'order_id' => $id, 'rev' => 2, 'side' => 'operator' ), 'stock' ), 'cannot confirm' );
		$this->refused( $this->ask( $this->admin, 'confirm', array( 'order_id' => $id, 'rev' => 2, 'side' => 'operator' ), 'stock' ), 'was not approved' );
	}

	public function test_nobody_answers_their_own_request_unless_they_are_alone(): void {
		$in = array( 'form' => 'alpha', 'body' => array( 'units' => array( array( 'item' => 'Lamp', 'size' => '1 x 1' ) ) ), 'why' => 'We ran out' );
		update_option( ZJOB_Project_Orders::OPT_PO, array( 'approvers' => array( $this->admin, $this->buyer ) ) );
		$id = (int) $this->press( $this->admin, 'start', $in, 'stock' )['started']['id'];
		$this->refused( $this->ask( $this->admin, 'approve', array( 'order_id' => $id, 'yes' => 1 ), 'stock' ), 'You asked for this yourself' );
		update_option( ZJOB_Project_Orders::OPT_PO, array( 'approvers' => array( $this->admin ) ) );
		$this->assertSame( 'approved', $this->press( $this->admin, 'approve', array( 'order_id' => $id, 'yes' => 1 ), 'stock' )['orders'][0]['approval']['state'] );
	}

	public function test_what_was_ordered_long_ago_leaves_room_on_the_desk(): void {
		$row = array( 'project_id' => 'stock', 'form' => 'alpha', 'body' => '{}', 'created_by' => $this->buyer, 'created_at' => '2026-01-01 08:00:00', 'updated_at' => '2026-01-01 08:00:00', 'approval' => '{"state":"asked"}' );
		for ( $i = 0; $i < 15; $i++ ) {
			$this->put( 'zjob_project_orders', $row + array( 'status' => 'ordered', 'ordered_at' => gmdate( 'Y-m-d H:i:s', time() - 200 * 86400 ) ) );
		}
		$late = $this->put( 'zjob_project_orders', $row + array( 'status' => 'ordered', 'ordered_at' => gmdate( 'Y-m-d H:i:s', time() - 86400 ) ) );
		$open = $this->put( 'zjob_project_orders', $row + array( 'status' => 'open' ) );
		self::forget();
		$this->assertSame( array( $open, $late ), array_column( ZJOB_Project_Orders::stock_orders(), 'id' ) );
		$this->assertTrue( $this->press( $this->buyer, 'view', array(), 'stock' )['can_start'] );
		for ( $i = 1; $i < ZJOB_Project_Orders::MAX_OPEN_STOCK; $i++ ) {
			$this->put( 'zjob_project_orders', $row + array( 'status' => 'open' ) );
		}
		$this->refused( $this->ask( $this->buyer, 'start', array( 'form' => 'alpha', 'why' => 'We ran out' ), 'stock' ), '20 shop-stock orders are open' );
	}

	/* ── The checks ──────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_a_check_is_ticked_answered_and_taken_back(): void {
		update_option( ZJOB_Order_Checks::OPTION, array( array( 'id' => 'desk', 'on' => 'sold', 'words' => array( 'desk' ), 'say' => 'Is the clamp included?' ) ) );
		list( $r, $id ) = $this->started();
		$c = $r['orders'][0]['checks'];
		$this->assertSame( array( '1 line has no size yet. Ask the seller for the measured size.', 'Is the clamp included?' ), array_column( $c, 'why' ) );
		$this->refused( $this->ask( $this->buyer, 'check', array( 'order_id' => $id, 'key' => 'nothing', 'do' => 'done' ) ), 'has changed' );
		$this->refused( $this->ask( $this->buyer, 'check', array( 'order_id' => $id, 'key' => $c[1]['key'], 'do' => 'answer', 'note' => ' ' ) ), 'Write the answer first' );
		$c = $this->press( $this->buyer, 'check', array( 'order_id' => $id, 'key' => $c[1]['key'], 'do' => 'answer', 'note' => 'Yes, "included"' ) )['orders'][0]['checks'];
		$this->assertSame( array( 'answered', 'Yes, "included"', 'Jordan' ), array( $c[1]['done']['state'], $c[1]['done']['note'], $c[1]['done']['by'] ) );
		$c = $this->press( $this->seller, 'check', array( 'order_id' => $id, 'key' => $c[0]['key'], 'do' => 'done' ) )['orders'][0]['checks'];
		$this->assertSame( array( 'done', 'answered' ), array( $c[0]['done']['state'], $c[1]['done']['state'] ), 'the second written onto the first' );
		$c = $this->press( $this->buyer, 'check', array( 'order_id' => $id, 'key' => $c[1]['key'], 'do' => 'undo' ) )['orders'][0]['checks'];
		$this->assertArrayNotHasKey( 'done', $c[1] );
		$kept = json_decode( $this->row( $id )['checks_done'], true );
		$this->assertSame( array( 'answered', 'undone' ), array_column( $kept[ $c[1]['key'] ]['history'], 'state' ) );
		$this->assertSame( '1', (string) $this->row( $id )['rev'], 'a tick is no change of the order' );
	}

	/* ── The email to the supplier ───────────────────────────────────────────────────────────────────────────── */

	public function test_the_email_is_a_draft_with_the_form_on_it(): void {
		$this->invoices[ $this->pid ] = '1001';
		$id     = (int) $this->press( $this->seller, 'start', array( 'form' => 'materials' ) )['started']['id'];
		$gate   = self::call( 'ZJOB_Order_Paper', 'gate_order', $this->buyer, $id );
		$this->assertIsArray( $gate, is_wp_error( $gate ) ? $gate->get_error_message() : '' );
		list( $order, , $form ) = $gate;
		$layout = ZJOB_Order_Paper::layout( $order, $form, array( 'ship' => array( 'Example Co' ), 'bill' => array() ), '2026-01-05', true );
		$got    = null;
		$answer = array( 'ok' => true, 'link' => 'https://outlook.office.com/mail/drafts/D1' );
		$box    = static function ( $prev, $uid, $req ) use ( &$got, &$answer ) {
			$got = array( $uid, $req );
			return $answer;
		};
		add_filter( 'zib_app_draft', $box, 1, 3 );
		$r = self::call( 'ZJOB_Order_Paper', 'draft_email', $this->buyer, $order, $form, $layout );
		$this->assertSame( array( true, 'https://outlook.office.com/mail/drafts/D1', true ), array( $r['ok'], $r['link'], $r['draft'] ) );
		$this->assertSame( array( $this->buyer, 'jobs', $r['name'] ), array( $got[0], $got[1]['app'], $got[1]['file']['name'] ) );
		$this->assertStringStartsWith( "PK\x03\x04", $got[1]['file']['bytes'] );
		$this->assertStringContainsString( 'DRAFT', $r['name'] );
		$answer = array( 'ok' => false, 'reason' => 'not-connected' );
		$r      = self::call( 'ZJOB_Order_Paper', 'draft_email', $this->buyer, $order, $form, $layout );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'Connect your email', $r['why'] );
		$this->assertStringStartsWith( 'PO-1001 - ', $r['mail']['subject'], 'the words for their own mail program' );
		remove_filter( 'zib_app_draft', $box, 1 );
		$this->assertInstanceOf( WP_Error::class, self::call( 'ZJOB_Order_Paper', 'gate_order', $this->other, $id ), 'on no side of it' );
	}

	/* ── Privacy View ────────────────────────────────────────────────────────────────────────────────────────── */

	public function test_an_account_in_privacy_view_reads_an_order_without_its_customer_its_number_or_what_it_costs(): void {
		update_option( ZJOB_Project_Orders::OPT_OPERATORS, array( 'ids' => array( $this->buyer, $this->other ), 'self_ok' => array() ) );
		update_option( ZJOB_Project_Orders::OPT_RULES, array( 'operators_see_costs' => true ) );
		$this->invoices[ $this->pid ] = '1001';
		list( , $id ) = $this->started();
		$this->press( $this->seller, 'confirm', array( 'order_id' => $id, 'rev' => 1, 'side' => 'seller' ) );
		$this->invoices[ $this->pid ] = '1002';
		$this->press( $this->seller, 'view' );
		$this->assertTrue( ZJOB_Project_Orders::sees_costs( $this->other ) );
		update_user_meta( $this->other, ZDZ_Privacy_View::META, '1' );
		wp_set_current_user( $this->other );
		self::forget();
		ZDZ_Privacy_View::flush();
		$this->assertTrue( ZJOB_Privacy_View::on() );
		$this->assertFalse( ZJOB_Project_Orders::sees_costs( $this->other ) );
		$v = ZJOB_Project_Orders::view( Zjob_Project::get( $this->pid ), array(), $this->other );
		$this->assertSame( array( '', '', array(), 0 ), array( $v['us'], $v['customer'], $v['placers'], $v['me'] ) );
		$o = $v['orders'][0];
		$this->assertSame( array( array(), '', null ), array( $o['checks'], $o['next'], $o['against'] ) );
		$this->assertStringContainsString( 'the PO changed, check again', $o['track'][0]['said'] );
		$this->assertStringNotContainsString( 'Alex', $o['track'][0]['said'], 'a person by a name of its own' );
		unset( $v['po'], $v['orders'][0]['po'] ); // coded by their keys
		$this->assertStringNotContainsString( '100', (string) wp_json_encode( array( $v['orders'][0]['track'], $v['gate'] ) ) );
		delete_user_meta( $this->other, ZDZ_Privacy_View::META );
		ZDZ_Privacy_View::flush();
	}

	/* ── An older table ──────────────────────────────────────────────────────────────────────────────────────── */

	public function test_the_table_has_what_this_version_keeps(): void {
		$this->assertTrue( ZJOB_Project_Orders::up_to_date() );
		foreach ( array( 'ordered_on', 'checks_done' ) as $col ) {
			$this->assertNotNull( $GLOBALS['wpdb']->get_row( 'SHOW COLUMNS FROM ' . ZJOB_Project_Orders::table() . " LIKE '{$col}'" ), $col );
		}
		update_option( ZJOB_Project_Orders::OPT_READY, 1 );
		self::forget();
		$this->assertFalse( ZJOB_Project_Orders::up_to_date(), 'an earlier version\'s table is brought up to it' );
		$this->assertTrue( ZJOB_Project_Orders::ready(), 'and can be used meanwhile' );
	}
}
