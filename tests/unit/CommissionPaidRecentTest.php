<?php
/**
 * The verb `invoices.paid_recent` (ZCC_Paid_Recent): the recently paid invoices, for the Surveys app.
 *
 *   - Staff and administrators who have Surveys may ask; the shared device, a Privacy View account, a viewer and anyone
 *     signed out may not, both by the registry and by the verb itself.
 *   - It answers the paid invoices of the last days, as a live read would list them, without a customer's name, email,
 *     phone or address.
 *   - It does not answer while the copy is off, paused or not trusted; a copy that is only old answers an asker that says
 *     it can use one, marked with its age.
 *   - Too much is refused, never cut short, and a failed read is an error, never an empty list.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-copy-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-plugin-api.php';

final class CommissionPaidRecentTest extends TestCase {

	/** @var ZCC_Test_Billing */
	private $billing;
	/** @var ZCC_Test_Copy_DB */
	private $db;

	protected function setUp(): void {
		list( $this->billing, $this->db ) = ZCC_Test_Copy::set_up( 'on' );
		ZCC_Test_Copy::trusted( $this->billing );
		$GLOBALS['zdz_test_filters']['zdz_register_capabilities'] = array( 'ZCC_Paid_Recent', 'register' );
		$GLOBALS['zdz_test_filters']['zdz_extra_allowed_apps']    = static function ( $apps, $uid ) { return ZCC_Test_World::STAFF === $uid ? array( 'surveys' ) : $apps; };
		ZDZ_Capabilities::flush();
	}

	protected function tearDown(): void {
		ZCC_Test_Copy::tear_down();
	}

	private static function ask( int $uid, array $args = array() ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZDZ_Capabilities::invoke( 'invoices.paid_recent', $args );
	}

	public function test_the_paid_invoices_of_the_last_days(): void {
		$a = self::ask( ZCC_Test_World::STAFF, array( 'days' => 60 ) );
		$this->assertSame( array( true, 'invoices.paid_recent', 'copy', 60, '2025-12-12', 8, ZCC_Test_Copy::T0, false ),
			array( $a['success'], $a['verb'], $a['from'], $a['days'], $a['date_min'], $a['count'], $a['caught_up_at'], $a['stale'] ) );
		$this->assertSame( array( 12, 13, 10, 9, 8, 7, 1, 3 ), array_column( $a['invoices'], 'id' ), 'newest first; part-paid, sent, viewed, drafts and deleted ones are not paid' );
		$this->assertArrayNotHasKey( 'stale_why', $a );
		$this->assertSame( array( 12 ), array_column( self::ask( ZCC_Test_World::STAFF, array( 'days' => 9 ) )['invoices'], 'id' ) );
		$this->assertSame( 90, self::ask( ZCC_Test_World::STAFF )['days'], 'when none is given' );
		$this->assertSame( array(), $this->billing->asked, 'the billing system is never asked' );
	}

	public function test_what_is_paid(): void {
		foreach ( array( array( 'v3_status' => 'paid' ), array( 'v3_status' => 'autopaid', 'status' => 5 ), array( 'v3_status' => 'Auto-Paid' ), array( 'v3_status' => '', 'status' => 4 ), array( 'status' => '5' ) ) as $i ) {
			$this->assertTrue( ZCC_Paid_Recent::is_paid( $i ), json_encode( $i ) );
		}
		foreach ( array( array( 'v3_status' => 'partial', 'status' => 4 ), array( 'v3_status' => 'sent', 'status' => 2 ), array( 'status' => 2 ), array( 'v3_status' => array( 'paid' ), 'status' => 0 ), array() ) as $i ) {
			$this->assertFalse( ZCC_Paid_Recent::is_paid( $i ), json_encode( $i ) );
		}
	}

	public function test_no_customer_detail_leaves_and_codes_stay_sealed(): void {
		$inv = ZCC_Test_Billing::invoice( 40, '2026-02-01', array( 'date_paid' => '2026-02-01', 'email' => 'robin@example.com', 'street' => '1 Example St', 'notes' => 'Gate code is 4821', 'lines' => array( array( 'Widget A', 'install', 1, 500 ) ) ) );
		ZCC_Invoice_Copy::store( array( $inv ), 'hook' );
		$a   = self::ask( ZCC_Test_World::ADMIN, array( 'days' => 30 ) );
		$got = $a['invoices'][ array_search( 40, array_column( $a['invoices'], 'id' ), true ) ];
		$this->assertSame( array( 'id', 'invoiceid', 'invoice_number', 'customerid', 'create_date', 'status', 'v3_status', 'amount', 'outstanding', 'notes', 'terms', 'lines' ), array_keys( $got ) );
		$this->assertSame( array( 'name', 'description', 'qty', 'amount' ), array_keys( $got['lines'][0] ) );
		$json = json_encode( $a );
		foreach ( array( 'robin@example.com', '1 Example St', 'Customer', '4821' ) as $x ) {
			$this->assertStringNotContainsString( $x, $json );
		}
	}

	public function test_who_may_ask(): void {
		foreach ( array( ZCC_Test_World::SHARED => 'kiosk', 0 => 'signed_out', 999 => 'tier', ZCC_Test_World::ALEX => 'app' ) as $uid => $why ) {
			$a = self::ask( $uid );
			$this->assertSame( array( true, $why ), array( $a['denied'], $a['reason'] ) );
			$this->assertArrayNotHasKey( 'invoices', $a );
		}
		// and by itself, whoever calls it past the registry
		$self = static function ( array $stamp ): array { $a = ZCC_Paid_Recent::from_capability( $stamp ); return array( $a['success'], $a['denied'] ?? false, $a['reason'] ?? '' ); };
		$this->assertSame( array( false, true, 'signed_out' ), $self( array( 'tier' => 'admin' ) ) );
		$this->assertSame( array( false, true, 'kiosk' ), $self( array( 'user_id' => ZCC_Test_World::STAFF, 'tier' => 'staff', 'is_kiosk' => true ) ) );
		$this->assertSame( array( false, true, 'kiosk' ), $self( array( 'user_id' => ZCC_Test_World::SHARED, 'tier' => 'staff' ) ) );
		$this->assertSame( array( false, true, 'tier' ), $self( array( 'user_id' => ZCC_Test_World::STAFF, 'tier' => 'viewer' ) ) );
		$this->assertSame( array( true, false, '' ), $self( array( 'user_id' => ZCC_Test_World::STAFF, 'tier' => 'operator' ) ) );
		$GLOBALS['zdz_test_user_meta'][ ZCC_Test_World::ADMIN ]['zdz_privacy_view'] = '1';
		$this->assertSame( array( false, true, 'privacy' ), $self( array( 'user_id' => ZCC_Test_World::ADMIN, 'tier' => 'admin' ) ) );
	}

	public function test_the_registry_row(): void {
		$c = ZDZ_Capabilities::get( 'invoices.paid_recent' );
		$this->assertSame( array( 'surveys', true, 'staff', false, false, false, false ), array( $c['app'], $c['needs_app'], $c['tier'], $c['kiosk'], $c['kiosk_bounded'], $c['side_effect'], $c['outside'] ) );
	}

	public function test_when_the_copy_cannot_be_used(): void {
		$why = static function ( array $args = array() ): array {
			$a = self::ask( ZCC_Test_World::STAFF, $args );
			return array( $a['success'], $a['reason'] ?? '', isset( $a['invoices'] ), empty( $a['denied'] ) );
		};
		foreach ( array( array(), array( 'stale_ok' => true ) ) as $args ) {
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'off';
			$this->assertSame( array( false, 'off', false, true ), $why( $args ) );
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
			$this->assertSame( array( false, 'paused', false, true ), $why( $args ) );
			$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'on';
			ZCC_Test_Copy::ledger( null );
			$this->assertSame( array( false, 'not caught up', false, true ), $why( $args ) );
			ZCC_Test_Copy::ledger( ZCC_Test_Copy::T0 );
			$keep = $GLOBALS['zdz_test_options']['zcc_invoice_copy_dirty'] ?? array();
			ZCC_Invoice_Copy::mark_dirty( 'write' );
			$this->assertSame( array( false, 'dirty', false, true ), $why( $args ) );
			$GLOBALS['zdz_test_options']['zcc_invoice_copy_dirty'] = $keep;
			$this->db->fail = '/^SELECT doc_json/';
			$this->assertSame( array( false, 'error', false, true ), $why( $args ), 'a failed read is not an empty list' );
			$this->db->fail = '';
			$this->assertSame( array( false, 'too long', false, true ), $why( $args + array( 'days' => 367 ) ) );
			$this->assertTrue( $why( $args )[0] );
		}
	}

	public function test_a_copy_that_is_only_old_answers_who_can_use_one(): void {
		$at = ZCC_Test_Copy::T0 - 5 * 3600;
		ZCC_Test_Copy::ledger( $at );
		$this->assertSame( array( false, 'stale' ), array_values( array_intersect_key( self::ask( ZCC_Test_World::STAFF ), array( 'success' => 1, 'reason' => 1 ) ) ) );
		$a = self::ask( ZCC_Test_World::STAFF, array( 'stale_ok' => true ) );
		$this->assertSame( array( true, true, $at ), array( $a['success'], $a['stale'], $a['caught_up_at'] ) );
		$this->assertNotSame( '', $a['stale_why'] );
		$this->assertCount( $a['count'], $a['invoices'] );
		$GLOBALS['zdz_test_options']['zcc_invoice_copy'] = 'shadow';
		$this->assertSame( 'paused', self::ask( ZCC_Test_World::STAFF, array( 'stale_ok' => true ) )['reason'], 'paused stays paused' );
	}
}
