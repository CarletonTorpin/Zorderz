<?php
/**
 * "Errors and omissions" on the Commission settings, with months opened and locked through the app's own doors (the bridge and
 * ZCC_Month_Lock) and invoices in the app's own copy: pay periods that are no calendar months, a code that somebody else had
 * before, parts, money given back, a month looked at for some of its invoices only, whose months nobody opened, and who may
 * ask. Every person, number, and sum here is made up.
 *
 * @package Zorderz\Tests
 */

final class CommissionErrorsCasesTest extends ZDZ_Database_Case {

	private $fb;
	private $admin;
	private $alex;
	private $sam;
	private $n        = 0;
	private $unopened = '';

	public function set_up() {
		parent::set_up();
		ZCC_Invoice_Copy_Bridge::reset();
		ZCC_Invoice_Copy::$account = '';
		update_option( ZCC_Invoice_Copy::SWITCH_OPTION, 'on' );
		$this->assertTrue( ZCC_Invoice_Copy::ready() );
		$this->fb = new class() {
			public $docs = array();
			public function get_invoices( array $p ) {
				$hit = array_values( array_filter( $this->docs, static function ( $d ) use ( $p ) { return $d['create_date'] >= $p['search[date_min]'] && $d['create_date'] <= $p['search[date_max]'] && 1 !== $d['vis_state']; } ) );
				return array( 'response' => array( 'result' => array( 'invoices' => $hit, 'pages' => 1, 'total' => count( $hit ) ) ) );
			}
			public function account(): string { return 'acct1'; }
			public function api_request( $method, $path ) {
				$id = (int) basename( strtok( $path, '?' ) );
				return isset( $this->docs[ $id ] ) ? array( 'response' => array( 'result' => array( 'invoice' => $this->docs[ $id ] ) ) ) : array( 'response' => array( 'errors' => array( array( 'errno' => 1012, 'message' => 'not found' ) ) ) );
			}
		};
		ZCC_FreshBooks::$client = $this->fb;
		ZCC_FreshBooks::flush_memo();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Robin' ) );
		$this->alex  = $this->rep( 'Alex Reed', 'AR' );
		$this->sam   = $this->rep( 'Sam Moss', 'SM' );
		ZCC_Reading::add_no_cost( 'Work' );
		delete_option( ZCC_Shared_Code::OPTION );
		ZCC_Shared_Code::$today = '2026-02-01';
		ZCC_Shared_Code::note();
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		ZCC_FreshBooks::$client    = null;
		ZCC_Invoice_Copy::$account = null;
		ZCC_Shared_Code::$today    = null;
		ZCC_Statement::$today      = null;
		ZCC_FreshBooks::flush_memo();
		ZCC_Attribution::flush();
		parent::tear_down();
		ZDZ_Party::forget();   // whoever this test made is gone: the next one starts with nobody's code
		ZDZ_Compensation::flush_code_cache();
	}

	private function rep( string $name, string $code, array $meta = array() ): int {
		$uid = self::factory()->user->create( array( 'role' => 'zdz_sales', 'display_name' => $name ) );
		foreach ( $meta + array( 'zdz_user_initials' => $code, ZDZ_Compensation::META_STRUCTURE => 'flat_rate', ZDZ_Compensation::META_RATE => '10' ) as $k => $v ) {
			update_user_meta( $uid, $k, $v );
		}
		ZDZ_Party::forget();
		ZDZ_Compensation::flush_code_cache();
		return $uid;
	}

	/** Their pay plan is taken off, as when somebody leaves. */
	private function leaves( int $uid ): void {
		delete_user_meta( $uid, ZDZ_Compensation::META_STRUCTURE );
		ZDZ_Compensation::flush_code_cache();
	}

	/** An invoice of 1,000, in the billing system and in the copy: $got of it is paid, in full on $paid ('' for no day). */
	private function inv( int $id, string $issued, string $paid, string $code = 'AR', float $got = 1000.0, array $more = array() ): void {
		$sum = 1000.0;
		$m   = static function ( float $n ): array { return array( 'amount' => sprintf( '%.2f', $n ), 'code' => 'USD' ); };
		$this->fb->docs[ $id ] = $more + array(
			'id'             => $id,
			'invoiceid'      => $id,
			'invoice_number' => (string) $id,
			'create_date'    => $issued,
			'date_paid'      => '' === $paid ? null : $paid,
			'v3_status'      => $got >= $sum ? 'paid' : ( $got > 0 ? 'partial' : 'sent' ),
			'status'         => 2,
			'vis_state'      => 0,
			'updated'        => gmdate( 'Y-m-d H:i:s', 1770000000 + ( ++$this->n ) ),
			'organization'   => 'Example Co',
			'notes'          => "({$code})",
			'estimateid'     => null,
			'amount'         => $m( $sum ),
			'outstanding'    => $m( $sum - $got ),
			'paid'           => $m( $got ),
			'lines'          => array( array( 'name' => 'Work', 'description' => 'on site', 'qty' => 1, 'amount' => $m( $sum ) ) ),
		);
		ZCC_Invoice_Copy::store( array( $this->fb->docs[ $id ] ), 'test' );
		ZCC_FreshBooks::flush_memo();
	}

	/** Commission opened by the administrator, on a day; what it came to. */
	private function open( int $who, string $from, string $to, string $made, string $status = '' ): float {
		global $wpdb;
		ZCC_FreshBooks::flush_memo();
		ZCC_Attribution::flush();
		ZCC_Statement::$today = $made;
		$r = ZCC_ZANA_Bridge::commission_calc_for_zana( array( 'subject' => (string) $who, 'date_start' => $from, 'date_end' => $to, 'status' => $status, 'requesting_user_id' => $this->admin, 'statement' => true ) );
		$this->assertTrue( $r['success'], (string) json_encode( $r ) );
		$this->assertArrayHasKey( 'audit_id', $r );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZCC_Audit::table_name() . ' SET computed_at = %s WHERE id = %d', $made . ' 18:00:00', $r['audit_id'] ) ); // phpcs:ignore WordPress.DB
		return (float) $r['amount'];
	}

	private function month( int $who, string $month, string $made, string $status = '' ): float {
		return $this->open( $who, $month . '-01', ZCC_Period::month_end( $month ), $made, $status );
	}

	private function lock( int $who, string $month, string $at ): void {
		global $wpdb;
		ZCC_FreshBooks::flush_memo();
		ZCC_Attribution::flush();
		$r = ZCC_Month_Lock::answer( $this->admin, $who, $month );
		$this->assertTrue( $r['ok'], (string) json_encode( $r ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZCC_Ledger::table_name() . " SET finalized_at = %s WHERE status = 'finalized' AND user_id = %d AND period_key = %s", $at . ' 18:30:00', $who, $month ) ); // phpcs:ignore WordPress.DB
	}

	/** The problems with a copy that is whole: key => the problem. */
	private function look( string $now = '2026-09' ): array {
		ZCC_Errors::flush();
		ZCC_Attribution::flush();
		$pages = ZCC_Errors::pages();
		list( $items, $this->unopened ) = ZCC_Errors::problems( $pages, min( array_column( $pages, 'month' ) ?: array( '2026-09' ) ) . '-01', true, true, $now );
		return array_column( $items, null, 'key' );
	}

	/* ── days that are no calendar month ── */

	public function test_a_business_that_pays_from_the_26th_to_the_25th(): void {
		$this->inv( 101, '2026-03-20', '2026-04-10' );
		$this->inv( 102, '2026-04-20', '2026-04-28' );
		$this->inv( 103, '2026-05-02', '2026-05-12' );
		$this->assertSame( array( 100.0, 200.0, 0.0 ), array( $this->open( $this->alex, '2026-03-26', '2026-04-25', '2026-04-26' ), $this->open( $this->alex, '2026-04-26', '2026-05-25', '2026-05-26' ), $this->open( $this->alex, '2026-05-26', '2026-06-25', '2026-06-26' ) ) );
		$this->assertSame( array(), $this->look() );
		$this->inv( 104, '2026-05-02', '2026-05-13' );
		$this->assertSame( array( "missed|{$this->alex}|104" ), array_keys( $this->look() ), 'and one that no calculation has is said' );
	}

	public function test_a_month_that_was_paid_in_two_halves(): void {
		$this->inv( 111, '2026-03-02', '2026-03-10' );
		$this->inv( 112, '2026-04-02', '2026-04-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->open( $this->alex, '2026-04-01', '2026-04-15', '2026-04-16' );
		$this->open( $this->alex, '2026-04-16', '2026-04-30', '2026-05-01' );
		$this->month( $this->alex, '2026-05', '2026-06-01' );
		$this->assertSame( array(), $this->look() );
		$this->inv( 113, '2026-04-02', '2026-04-11' );
		$this->open( $this->alex, '2026-04-01', '2026-04-15', '2026-04-14' );
		$this->assertSame( array( "missed|{$this->alex}|113" ), array_keys( $this->look() ), 'one made before its days were over says nothing of them' );
		$this->open( $this->alex, '2026-04-01', '2026-04-15', '2026-04-17', 'paid' );
		$this->assertSame( array( "missed|{$this->alex}|113" ), array_keys( $this->look() ), 'nor does a look at some of the invoices only' );
	}

	/* ── who sold it, and people who left ── */

	public function test_a_code_that_somebody_else_had_before(): void {
		foreach ( array( 121 => '2026-03-10', 122 => '2026-03-11', 123 => '2026-04-10' ) as $id => $day ) {
			$this->inv( $id, '2026-03-02', $day );
		}
		foreach ( array( '2026-03' => '2026-04', '2026-04' => '2026-05' ) as $month => $next ) {
			$this->month( $this->alex, $month, $next . '-01' );
			$this->lock( $this->alex, $month, $next . '-02' );
		}
		ZCC_Shared_Code::$today = '2026-06-01';
		ZCC_Shared_Code::note();
		$this->leaves( $this->alex );
		$new = $this->rep( 'Avery Ross', 'AR' );
		ZCC_Shared_Code::note_after();
		$this->assertSame( array( $this->alex ), ZCC_Shared_Code::others( 'AR', $new, '2026-03-02' ) );
		$this->month( $new, '2026-06', '2026-07-01' );
		$this->assertSame( array(), $this->look(), 'neither locked for the wrong person, nor missed by whoever has the code now' );
		$this->inv( 124, '2026-03-02', '2026-06-10' );
		$got = $this->look();
		$this->assertSame( array( 'missed|0|124' ), array_keys( $got ) );
		$this->assertStringStartsWith( 'The code AR is that of Alex Reed, or was when the invoice was made, so whose sale it is cannot be told.', current( $got )['why'] );
	}

	public function test_somebody_who_left_and_whose_months_are_locked(): void {
		$this->inv( 201, '2026-03-02', '2026-03-10' );
		$this->inv( 211, '2026-03-02', '2026-03-10', 'AR/SM' );
		foreach ( array( $this->alex => 150.0, $this->sam => 50.0 ) as $uid => $sum ) {
			$this->assertSame( $sum, $this->month( $uid, '2026-03', '2026-04-01' ) );
			$this->lock( $uid, '2026-03', '2026-04-02' );
		}
		$this->assertSame( array(), $this->look() );
		$this->leaves( $this->alex );
		$this->assertSame( array(), $this->look(), 'it is locked for them, so it is not on nobody\'s page, and not Sam\'s alone' );
	}

	public function test_counted_for_one_and_then_given_to_another(): void {
		$this->inv( 161, '2026-03-02', '2026-03-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->inv( 161, '2026-03-02', '2026-03-10', 'SM' );
		$this->month( $this->sam, '2026-03', '2026-04-10' );
		$got = $this->look();
		$this->assertSame( array( "wrong_person|{$this->alex}|161|2026-03" ), array_keys( $got ) );
		$this->assertSame( 'It is on Alex Reed\'s page of March 2026 (opened Apr 1, 2026). The invoice is the sale of Sam Moss.', current( $got )['why'] );
		$this->month( $this->alex, '2026-03', '2026-04-11' );
		$this->assertSame( array(), $this->look(), 'opened again, and gone from it' );
	}

	public function test_two_months_that_are_locked_for_the_wrong_person(): void {
		ZDZ_Compensation::save_settings( array( 'payability' => array( 'part_paid' => 'share' ) ) );
		$this->inv( 307, '2026-03-02', '', 'AR', 400 );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->lock( $this->alex, '2026-03', '2026-04-02' );
		$this->inv( 307, '2026-03-02', '2026-05-20' );
		$this->month( $this->alex, '2026-05', '2026-06-01' );
		$this->lock( $this->alex, '2026-05', '2026-06-02' );
		$this->inv( 307, '2026-03-02', '2026-05-20', 'SM' );
		$got = $this->look();
		$this->assertEquals( array( "wrong_person|{$this->alex}|307|2026-05" => 60, "wrong_person|{$this->alex}|307|2026-03" => 40 ), array_column( $got, 'said', 'key' ), 'each with its own sum' );
	}

	public function test_one_that_names_nobody_is_on_the_review_tab_only(): void {
		$this->inv( 308, '2026-03-02', '2026-03-10', 'nobody' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->assertCount( 1, ZCC_Review::open() );
		$this->assertSame( array(), $this->look() );
	}

	/* ── what was paid, and when ── */

	public function test_the_rest_of_a_part_and_money_given_back(): void {
		ZDZ_Compensation::save_settings( array( 'payability' => array( 'part_paid' => 'share' ) ) );
		$this->inv( 131, '2026-03-02', '', 'AR', 400 );
		$this->inv( 221, '2026-03-02', '2026-03-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->lock( $this->alex, '2026-03', '2026-04-02' );
		$this->inv( 131, '2026-03-02', '2026-05-20' );
		$this->month( $this->alex, '2026-06', '2026-07-01' );   // May was never opened
		$got = $this->look();
		$this->assertSame( array( "missed|{$this->alex}|131" ), array_keys( $got ) );
		$this->assertSame( array( 60.0, 'Only 40% of it was counted (March 2026), and the rest is paid since.' ), array( current( $got )['diff'], substr( current( $got )['why'], 0, 68 ) ) );
		$this->inv( 131, '2026-03-02', '', 'AR', 400 );
		$this->inv( 221, '2026-03-02', '', 'AR', 100 );
		$this->assertSame( array( "part|{$this->alex}|221" ), array_keys( $this->look() ), 'locked as paid in full, and $100.00 of it is paid now' );
	}

	public function test_paid_without_a_day_and_a_payment_that_did_not_hold(): void {
		$this->inv( 191, '2026-03-02', '2026-03-10' );
		$this->month( $this->alex, '2026-03', '2026-03-31' );
		$this->inv( 191, '2026-03-02', '', 'AR', 0 );
		$this->inv( 182, '2026-03-05', '' );
		$this->assertSame( 0.0, $this->month( $this->alex, '2026-03', '2026-04-05', 'sent' ), 'only what was sent' );
		$got = $this->look();
		$this->assertSame( array( "unpaid|{$this->alex}|191", "missed|{$this->alex}|182" ), array_keys( $got ) );
		$this->month( $this->alex, '2026-03', '2026-04-06' );
		$got = $this->look();
		$this->assertStringEndsWith( 'It was gone from March 2026 when that was opened again on Apr 6, 2026.', $got[ "unpaid|{$this->alex}|191" ]['why'] );
	}

	public function test_a_sale_that_only_an_older_page_has(): void {
		$this->inv( 501, '2026-03-02', '', 'AR', 400 );
		$this->assertSame( 100.0, $this->month( $this->alex, '2026-03', '2026-04-01' ), 'this business pays all of it at the first payment' );
		$this->inv( 501, '2026-03-02', '2026-04-15' );
		$this->assertSame( 0.0, $this->month( $this->alex, '2026-03', '2026-04-20' ) );
		$this->month( $this->alex, '2026-05', '2026-06-01' );
		$got = $this->look();
		$this->assertSame( array( "missed|{$this->alex}|501" ), array_keys( $got ), 'gone from March, and April was never opened' );
		$this->assertStringStartsWith( 'It was gone from March 2026 when that was opened again on Apr 20, 2026.', current( $got )['why'] );
	}

	/* ── what somebody looked at ── */

	public function test_a_month_looked_at_for_some_of_the_invoices_is_no_page_of_it(): void {
		$this->inv( 151, '2026-03-02', '2026-03-10' );
		$row = array( 'invoice_id' => 151, 'invoice_number' => '151', 'customer_name' => 'Example Co', 'date_paid' => '2026-03-10', 'commission_amount' => 100, 'gross_billed' => 1000, 'net_billed' => 1000, 'net_commissionable' => 1000, 'month' => '2026-03' );
		$this->kept( $this->alex, '2026-03', '2026-04-01', $row, array( array( 'invoice' => '151', 'description' => 'Work', 'reason' => 'Look at this.', 'severity' => 'warning' ) ) );
		$this->assertCount( 1, $this->look() );
		$this->assertSame( 0.0, $this->month( $this->alex, '2026-03', '2026-04-02', 'sent' ) );
		$got = $this->look();
		$this->assertSame( array( 'Work: Look at this.' ), array_column( $got, 'why' ), 'the sale is still counted, and the remark still there' );
		$this->assertSame( array( '', 'sent' ), array_map( 'strval', $GLOBALS['wpdb']->get_col( 'SELECT show_only FROM ' . ZCC_Audit::table_name() . ' ORDER BY id' ) ) ); // phpcs:ignore WordPress.DB
	}

	public function test_whose_months_nobody_has_opened_is_said(): void {
		$this->inv( 304, '2026-03-02', '2026-03-10' );
		$this->inv( 305, '2026-03-02', '2026-03-10', 'SM' );
		$this->inv( 306, '2026-06-02', '2026-06-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->assertSame( array(), $this->look() );
		$this->assertSame( 'Not looked at, because nobody has opened their months yet: Sam Moss (March 2026), Alex Reed (June 2026). Open those months under Commission first, or lock them.', $this->unopened );
		$this->open( $this->sam, '2026-03-05', '2026-03-12', '2026-03-13' );
		$this->look();
		$this->assertStringNotContainsString( 'Sam', $this->unopened, 'a week of theirs that has it will do' );
	}

	/** A calculation as an earlier version kept it. */
	private function kept( int $who, string $month, string $made, array $row, array $flags = array() ): void {
		global $wpdb;
		$row += array( 'customer_name' => 'Example Co', 'date_paid' => $month . '-10', 'date_completed' => $month . '-02', 'commission_amount' => 100, 'gross_billed' => 1000, 'total_cogs' => 0, 'discount_amount' => 0, 'net_billed' => 1000, 'net_commissionable' => 1000, 'lines' => array() );
		$id   = ZCC_Audit::log_calculation( array( 'summary' => array( 'invoice_count' => 1, 'total_commission' => $row['commission_amount'] ), 'invoices' => array( $row ), 'flags' => $flags ), $this->admin, $who, $month . '-01', ZCC_Period::month_end( $month ) );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . ZCC_Audit::table_name() . ' SET computed_at = %s WHERE id = %d', $made . ' 18:00:00', $id ) ); // phpcs:ignore WordPress.DB
	}

	public function test_a_discount_that_was_added_stays_said_after_the_month_is_opened_again(): void {
		$bonus = $this->rep( 'Bo Hall', 'BH', array( ZDZ_Compensation::META_STRUCTURE => 'per_job_bonus', ZDZ_Compensation::META_RATE => '', ZDZ_Compensation::META_BONUS => '50' ) );
		$off   = static function ( int $id ): array { return array( 'invoice_id' => $id, 'invoice_number' => (string) $id, 'discount_amount' => -200, 'net_billed' => 1200, 'net_commissionable' => 1200 ); };
		$less  = array( 'amount' => array( 'amount' => '800.00', 'code' => 'USD' ), 'paid' => array( 'amount' => '800.00', 'code' => 'USD' ), 'discount_total' => array( 'amount' => '-200.00', 'code' => 'USD' ) );
		$this->inv( 309, '2026-03-02', '2026-03-10', 'AR', 1000, $less );
		$this->inv( 310, '2026-03-02', '2026-03-10', 'BH', 1000, $less );
		$this->kept( $this->alex, '2026-03', '2026-04-01', $off( 309 ) + array( 'commission_amount' => 120 ) );
		$this->kept( $bonus, '2026-03', '2026-04-01', $off( 310 ) + array( 'commission_amount' => 50 ) );
		$key = "discount|{$this->alex}|309";
		$got = $this->look();
		$this->assertSame( array( $key ), array_keys( $got ), 'a bonus for each job is the same with a discount and without' );
		$this->assertSame( array( 120.0, 80.0, 40.0 ), array( $got[ $key ]['said'], $got[ $key ]['right'], $got[ $key ]['diff'] ) );
		$this->assertSame( 80.0, $this->month( $this->alex, '2026-03', '2026-12-20' ) );
		$got = $this->look( '2026-12' );
		$this->assertSame( array( $key, 40.0 ), array( key( $got ), current( $got )['diff'] ?? null ) );
		$this->lock( $this->alex, '2026-03', '2026-12-21' );
		$this->assertSame( array(), $this->look( '2026-12' ), 'locked as it is right' );
	}

	public function test_a_mark_is_for_the_remark_that_was_read(): void {
		$this->inv( 303, '2026-03-02', '2026-03-10' );
		$why = static function ( string $why ): array { return array( array( 'invoice' => '303', 'description' => 'Lamp', 'reason' => $why, 'severity' => 'warning' ) ); };
		$row = array( 'invoice_id' => 303, 'invoice_number' => '303' );
		$key = "unsure|{$this->alex}|303|2026-03|303";
		$is  = static function () use ( $key ): bool {
			ZCC_Errors::flush();
			return array_column( ZCC_Errors::with_marks( ZCC_Errors::scan( true )['items'] ), null, 'key' )[ $key ]['open'];
		};
		$this->kept( $this->alex, '2026-03', '2026-04-01', $row, $why( 'The usual size was used.' ) );
		$this->assertTrue( $is() );
		$this->assertTrue( ZCC_Errors::mark( array( $key ), 'looked', '', $this->admin ) );
		$this->assertFalse( $is() );
		$this->kept( $this->alex, '2026-03', '2026-04-08', array( 'commission_amount' => 95 ) + $row, $why( 'The usual size was used.' ) );
		$this->assertFalse( $is(), 'the same words' );
		$this->kept( $this->alex, '2026-03', '2026-04-09', array( 'commission_amount' => 90 ) + $row, $why( 'No cost was taken off.' ) );
		$this->assertTrue( $is(), 'other words are another question' );
	}

	/* ── the page ── */

	public function test_without_the_copy_a_kind_is_not_nothing_found(): void {
		$this->inv( 141, '2026-03-02', '2026-03-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$this->lock( $this->alex, '2026-03', '2026-04-02' );
		$this->inv( 141, '2026-03-02', '2026-03-10', 'SM' );
		$this->assertArrayHasKey( "wrong_person|{$this->alex}|141|2026-03", $this->look() );
		update_option( ZCC_Invoice_Copy::SWITCH_OPTION, 'off' );
		ZCC_Errors::flush();
		$page = ZCC_Errors::for_page( ZCC_Errors::scan( true ) );
		$this->assertSame( array( 'unpaid', 'missed', 'wrong_person', 'wrong_month', 'part' ), array_values( array_column( array_filter( $page['kinds'], static function ( $k ) { return ! $k['said']; } ), 'k' ) ) );
		$this->assertFalse( $page['copy']['read'] );
	}

	public function test_all_of_a_long_list_at_once(): void {
		$items = array();
		for ( $i = 1; $i <= 3100; $i++ ) {
			$items[] = array( 'key' => "missed|0|{$i}", 'k' => 'missed', 'uid' => 0, 'dir' => 'under', 'diff' => 0.0 );
		}
		$mine = new ReflectionProperty( 'ZCC_Errors', 'mine' );
		$mine->setAccessible( true );
		$mine->setValue( null, array( 'items' => $items ) );
		$ok   = ZCC_Errors::mark( ZCC_Errors::open_keys( 'missed', '0' ), 'looked', '', $this->admin );
		$left = ZCC_Errors::open_keys( 'missed', '0' );
		$mine->setValue( null, null );
		$this->assertSame( array( true, array() ), array( $ok, $left ) );
	}

	public function test_who_may_ask(): void {
		$this->inv( 171, '2026-03-02', '2026-03-10' );
		$this->month( $this->alex, '2026-03', '2026-04-01' );
		$ask = static function ( string $method ): int {
			$r = new WP_REST_Request( $method, '/' . ZCC_REST_NS . '/commission/errors' );
			$r->set_query_params( 'GET' === $method ? array( 'number' => '171' ) : array( 'key' => 'none', 'state' => 'looked' ) );
			return rest_get_server()->dispatch( $r )->get_status();
		};
		$tabs = static function (): string {
			ob_start();
			ZCC_Admin::render();
			return (string) ob_get_clean();
		};
		$this->assertSame( array( 200, 404 ), array( $ask( 'GET' ), $ask( 'POST' ) ) );
		$this->assertStringContainsString( 'tab=errors', $tabs() );
		$two = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Pat' ) );
		update_user_meta( $two, 'zdz_data_permissions', array( 'view_others_commissions' => 'deny' ) );
		wp_set_current_user( $two );
		$this->assertSame( array( 403, 403 ), array( $ask( 'GET' ), $ask( 'POST' ) ), 'an administrator who was denied other people\'s commission' );
		$page = $tabs();
		foreach ( array( 'tab=review', 'tab=errors', 'tab=history' ) as $tab ) {
			$this->assertStringNotContainsString( $tab, $page );
		}
		$this->assertStringContainsString( 'tab=costs', $page );
		foreach ( array( 'zdz_sales', 'subscriber' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertSame( array( 403, 403 ), array( $ask( 'GET' ), $ask( 'POST' ) ), $role );
		}
	}
}
