<?php
/**
 * Estimates: the read verb `clients.contacts` - a billing customer's contact details for another app, from this site's
 * own copy of the client list.
 *
 *   - on the platform's registry: staff rung, the Surveys app, a read, never the shared device;
 *   - the office role and the administrator tier (each with "view others' data") get it; a salesperson, the shop, a
 *     viewer, the shared device, an account in Privacy View and nobody signed in do not, and the asker cannot say it is
 *     somebody else;
 *   - before the first whole sweep the answer is "not ready", never an empty list; a failed read is an error;
 *   - ids are whole numbers, each once; more than the limit is refused, never cut short; what the copy lacks is listed;
 *   - an access code in an address or a phone box never leaves; an email that only looks like one is given whole;
 *   - nothing is written, nothing is asked of the billing system, and no detail reaches the log.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-old-stubs.php';

final class EstimateClientContactsTest extends TestCase {

	const OFFICE  = 71;  // operator, may view others' data
	const OWNER   = 72;  // administrator tier
	const SALES   = 73;
	const SHOP    = 74;
	const SHARED  = 75;
	const VIEWER  = 76;
	const PRIVACY = 77;  // an administrator whose account is in Privacy View

	/** @var ZDZ_Test_DeskOld_DB */
	private $db;

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles'] = array(
			self::OFFICE  => array( 'zdz_operator' ),
			self::OWNER   => array( 'zdz_owner' ),
			self::SALES   => array( 'zdz_sales' ),
			self::SHOP    => array( 'zdz_mfg' ),
			self::SHARED  => array( 'zdz_general' ),
			self::VIEWER  => array( 'zdz_tech' ),
			self::PRIVACY => array( 'zdz_owner' ),
		);
		$GLOBALS['zdz_test_user_meta'] = array();
		foreach ( array_keys( $GLOBALS['zdz_test_user_roles'] ) as $uid ) {
			$GLOBALS['zdz_test_user_meta'][ $uid ] = array( 'zdz_allowed_apps' => array( 'surveys', 'estimate-creator' ) );
			$GLOBALS['zdz_test_user_caps'][ $uid ] = array( 'zdz_access_app' );
		}
		$GLOBALS['zdz_test_user_meta'][ self::PRIVACY ][ ZDZ_Privacy_View::META ] = '1';
		$GLOBALS['zdz_test_users']        = array();
		$GLOBALS['zdz_test_filters']      = array( 'zdz_register_capabilities' => array( 'ZEST_Client_Contacts', 'register' ) );
		$GLOBALS['zdz_test_current_user'] = self::OFFICE;
		$GLOBALS['zdz_test_transients']   = array();
		$GLOBALS['zdz_test_options']      = array(
			ZEST_Client_Index::DB_OPTION    => ZEST_Client_Index::DB_VERSION,
			ZEST_Client_Index::STATE_OPTION => array( 'complete' => true, 'last_full' => 1797400000, 'last_pass' => 1797500000 ),
		);
		$this->db        = new ZDZ_Test_DeskOld_DB();
		$GLOBALS['wpdb'] = $this->db;
		$this->db->table( ZEST_Client_Index::schema( 'wp_', '' ) );
		$this->fresh();
		ZEST_Client_Index::upsert_many( array(
			array( 'id' => 5001, 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'Morgan@Example.com', 'mob_phone' => '555-555-0101', 'p_street' => '1 First Street', 'p_city' => 'Springfield', 'p_province' => 'ST', 'p_code' => '00001' ),
			array( 'id' => 5002, 'fname' => 'Devin', 'lname' => 'Example', 'organization' => 'Example Co', 'p_street' => '2 First Street', 'p_street2' => '555-555-0199', 'p_city' => 'Northtown', 'vis_state' => 2 ),
			array( 'id' => 5003, 'fname' => 'Robin', 'lname' => 'Example', 'email' => 'pin1234@example.com', 'bus_phone' => '555-555-0103 gate code 4821#', 'p_street' => '3 First Street', 'p_street2' => 'Gate code: 4821' ),
		) );
		$this->db->log = array();
	}

	protected function tearDown(): void {
		$this->fresh();
		foreach ( array( 'user_roles', 'user_meta', 'user_caps', 'users', 'filters', 'current_user', 'transients', 'options' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		unset( $GLOBALS['wpdb'] );
	}

	/** Nothing of another test's request is remembered. */
	private function fresh(): void {
		ZDZ_Capabilities::flush();
		ZDZ_Privacy_View::flush();
		ZEST_Salesperson::flush();
		$p = new ReflectionProperty( 'ZEST_Client_Index', 'installed' );
		$p->setAccessible( true );
		$p->setValue( null, null );
	}

	private function ask( $ids, int $uid = self::OFFICE, array $more = array() ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		return ZDZ_Capabilities::invoke( 'clients.contacts', $more + array( 'ids' => $ids ) );
	}

	/* ── the registry ────────────────────────────────────────────────── */

	public function test_it_is_a_read_for_staff_who_have_surveys_and_never_for_the_shared_device(): void {
		$c = ZDZ_Capabilities::get( 'clients.contacts' );
		$this->assertIsArray( $c );
		$this->assertSame( 'surveys', $c['app'] );
		$this->assertTrue( $c['needs_app'] );
		$this->assertSame( 'staff', $c['tier'] );
		$this->assertFalse( $c['kiosk'] );
		$this->assertFalse( $c['side_effect'], 'a read runs without a confirmation' );
	}

	/* ── the answer ──────────────────────────────────────────────────── */

	public function test_the_asked_customers_with_every_field_and_what_is_missing(): void {
		$r = $this->ask( array( 5001, '5002', 999 ) );
		$this->assertTrue( $r['success'] );
		$this->assertSame( 'client copy', $r['from'] );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( array( 999 ), $r['missing'] );
		$this->assertSame( 1797500000, $r['as_of'] );
		$this->assertSame( 1797400000, $r['last_full'] );
		$m = $r['clients'][5001];
		$this->assertSame( 'Morgan', $m['fname'] );
		$this->assertSame( 'morgan@example.com', $m['email'] );
		$this->assertSame( '555-555-0101', $m['mob_phone'] );
		$this->assertSame( '00001', $m['p_code'] );
		$this->assertSame( 0, $m['vis_state'] );
		$this->assertSame( '', $m['street2_phone'] );
		$this->assertSame( array_merge( ZEST_Client_Contacts::FIELDS, array( 'street2_phone' ) ), array_keys( $m ), 'these fields and no other' );
		$this->assertSame( 2, $r['clients'][5002]['vis_state'], 'archived is told' );
		$this->assertSame( '555-555-0199', $r['clients'][5002]['street2_phone'], 'a phone on the second address line, on its own' );
	}

	public function test_nothing_is_written_and_only_the_copy_is_read(): void {
		$this->ask( array( 5001 ) );
		$this->assertNotEmpty( $this->db->log );
		foreach ( $this->db->log as $sql ) {
			$this->assertMatchesRegularExpression( '/^(?:SELECT|SHOW) /', ltrim( $sql ) );
		}
	}

	public function test_an_empty_ask_is_a_probe(): void {
		foreach ( array( array(), null, 'x', array( 'x', 0, -4, '5 or 1=1', array( 5 ), 5.5 ) ) as $ids ) {
			$r = $this->ask( $ids );
			$this->assertTrue( $r['success'] );
			$this->assertSame( array(), $r['clients'] );
			$this->assertSame( array(), $r['missing'] );
		}
	}

	public function test_ids_are_whole_numbers_each_once_and_too_many_is_refused_whole(): void {
		$this->assertSame( array( 7, 8 ), ZEST_Client_Contacts::ids( array( '7', 7, ' 8 ', '08', 0, '-1', 'a' ) ) );
		$r = $this->ask( range( 1, ZEST_Client_Contacts::MAX_IDS + 1 ) );
		$this->assertFalse( $r['success'] );
		$this->assertSame( 'too many', $r['reason'] );
		$this->assertArrayNotHasKey( 'clients', $r );
		$this->assertTrue( $this->ask( range( 1, ZEST_Client_Contacts::MAX_IDS ) )['success'] );
	}

	/* ── not now ─────────────────────────────────────────────────────── */

	public function test_before_the_first_whole_sweep_it_is_not_ready_never_empty(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Client_Index::STATE_OPTION ] = array( 'complete' => false, 'last_pass' => 1797500000 );
		$r = $this->ask( array( 5001 ) );
		$this->assertFalse( $r['success'] );
		$this->assertSame( 'not ready', $r['reason'] );
		$this->assertArrayNotHasKey( 'denied', $r );
	}

	public function test_a_failed_read_is_an_error_never_no_such_customer(): void {
		$this->db->fail = array( '/FROM wp_zest_client_index WHERE/' );
		$r              = $this->ask( array( 5001 ) );
		$this->assertFalse( $r['success'] );
		$this->assertSame( 'error', $r['reason'] );
		$this->assertArrayNotHasKey( 'missing', $r );
	}

	/* ── who ─────────────────────────────────────────────────────────── */

	public function test_the_office_and_the_administrator_tier_get_it(): void {
		foreach ( array( self::OFFICE, self::OWNER ) as $uid ) {
			$this->assertSame( 1, $this->ask( array( 5001 ), $uid )['count'], 'person ' . $uid );
		}
	}

	public function test_nobody_else_does(): void {
		$why = array(
			self::SALES   => 'tier',
			self::SHOP    => 'tier',
			self::VIEWER  => 'tier',
			self::SHARED  => 'kiosk',
			self::PRIVACY => array( 'app', 'privacy' ),   // the platform closes the app to the account first
			0             => 'signed_out',
		);
		foreach ( $why as $uid => $reason ) {
			$r = $this->ask( array( 5001 ), $uid );
			$this->assertTrue( $r['denied'], 'person ' . $uid );
			$this->assertContains( $r['reason'], (array) $reason, 'person ' . $uid );
			$this->assertStringNotContainsStringIgnoringCase( 'morgan', json_encode( $r ) );
		}
	}

	public function test_the_asker_cannot_say_it_is_somebody_else(): void {
		$r = $this->ask( array( 5001 ), self::SALES, array( 'user_id' => self::OWNER, 'tier' => 'admin', 'is_kiosk' => false ) );
		$this->assertTrue( $r['denied'] );
	}

	public function test_the_verb_itself_refuses_too_whoever_calls_it(): void {
		$base = array( 'ids' => array( 5001 ) );
		$this->assertSame( 'signed_out', ZEST_Client_Contacts::from_capability( $base )['reason'] );
		$this->assertSame( 'kiosk', ZEST_Client_Contacts::from_capability( $base + array( 'user_id' => self::OFFICE, 'tier' => 'operator', 'is_kiosk' => true ) )['reason'] );
		$this->assertSame( 'kiosk', ZEST_Client_Contacts::from_capability( $base + array( 'user_id' => self::SHARED, 'tier' => 'operator' ) )['reason'] );
		$this->assertSame( 'tier', ZEST_Client_Contacts::from_capability( $base + array( 'user_id' => self::OFFICE, 'tier' => 'staff' ) )['reason'] );
		$this->assertSame( 'tier', ZEST_Client_Contacts::from_capability( $base + array( 'user_id' => self::SHOP, 'tier' => 'operator' ) )['reason'], 'the shop shares the office\'s tier word' );
		$this->assertSame( 'privacy', ZEST_Client_Contacts::from_capability( $base + array( 'user_id' => self::PRIVACY, 'tier' => 'admin' ) )['reason'] );
	}

	/* ── codes ───────────────────────────────────────────────────────── */

	public function test_an_access_code_never_leaves_and_a_plain_email_is_whole(): void {
		$c = $this->ask( array( 5003 ) )['clients'][5003];
		$this->assertStringNotContainsString( '4821', json_encode( $c ) );
		$this->assertSame( 'pin1234@example.com', $c['email'], 'an address that only looks like a code' );
		$this->assertSame( '555-555-0103', $c['bus_phone'], 'the whole number left in the box' );
		$this->assertNotSame( '', $c['p_street2'] );
		$this->assertSame( '', $c['street2_phone'] );
	}

	public function test_what_counts_as_one_plain_email(): void {
		foreach ( array( 'a@example.com', 'first.last+tag@mail.example.co.uk', 'pin1234@example.com' ) as $ok ) {
			$this->assertTrue( ZEST_Client_Contacts::plain_email( $ok ), $ok );
		}
		foreach ( array( '', 'a@example.com, b@example.com', 'a@example', 'Gate 4821 <a@example.com>', 'a@example.com (gate 4821)', '"x y"@example.com', "a@example.com\n" ) as $no ) {
			$this->assertFalse( ZEST_Client_Contacts::plain_email( $no ), $no );
		}
	}

	public function test_a_phone_is_a_whole_number_or_nothing(): void {
		$this->assertSame( '(555) 555-0100', ZEST_Client_Contacts::phone_in( 'Unit 4, (555) 555-0100 after 5' ) );
		$this->assertSame( '+44 20 7946 0958', ZEST_Client_Contacts::phone_in( '+44 20 7946 0958' ) );
		$this->assertSame( '', ZEST_Client_Contacts::phone_in( 'Suite 200' ) );
		$this->assertSame( '', ZEST_Client_Contacts::phone_in( '99955555501009' ), 'never digits from inside a longer number' );
	}

	/* ── the app starts it ───────────────────────────────────────────── */

	public function test_the_app_loads_and_starts_it(): void {
		$app = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/app.php' );
		$this->assertStringContainsString( "includes/class-zest-client-contacts.php'", $app );
		$this->assertStringContainsString( 'ZEST_Client_Contacts::init();', $app );
	}
}
