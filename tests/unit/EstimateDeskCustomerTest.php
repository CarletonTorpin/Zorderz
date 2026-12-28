<?php
/**
 * The customer on a desk document: every field cleaned to its limit, and the look-up of a customer the business already
 * has, which tells nobody anything about a customer they may not see.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskCustomerTest extends TestCase {

	const ADMIN = 1;
	const SALES = 2;
	const OTHER = 3;

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;
	/** @var ZDZ_Test_DeskCore_DB */
	private $db;

	protected function setUp(): void {
		list( $this->store, $this->db ) = zdz_test_deskcore_start( array(
			self::ADMIN => array( 'administrator', 'AA' ),
			self::SALES => array( 'zdz_sales', 'BB' ),
			self::OTHER => array( 'zdz_sales', 'CC' ),
		) );
		$GLOBALS['zdz_test_user_meta'][ self::SALES ]['zdz_allowed_apps'] = array( 'estimate-creator' );
		$GLOBALS['zdz_test_user_meta'][ self::OTHER ]['zdz_allowed_apps'] = array();
		$this->db->client( 77, array( 'fname' => 'Morgan', 'lname' => 'Example', 'organization' => 'Morgan Example', 'email' => 'morgan@example.com', 'mob_phone' => '555-0101', 'p_street' => '1 Main Street', 'p_city' => 'Springfield', 'p_province' => 'ST', 'p_code' => '00001' ) );
		$this->db->client( 78, array( 'fname' => 'Casey', 'lname' => 'Example', 'organization' => 'Sampletown Hall', 'email' => 'casey@example.com', 'home_phone' => '555-0102 1234', 'bus_phone' => '555-010-0103', 'p_street2' => 'Unit 4', 'p_city' => 'Northtown' ) );
		$this->db->client( 79, array( 'fname' => 'Riley', 'lname' => 'Sample', 'organization' => '', 'email' => 'riley@example.com', 'p_street2' => '555-010-0104', 'p_city' => 'Sampletown' ) );
		$this->db->client( 80, array( 'fname' => 'Morgan', 'lname' => 'Example', 'email' => 'gone@example.com', 'vis_state' => 1 ) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	private function find( int $uid, array $post ): array {
		return zdz_test_deskcore_press( $uid, 'clients', $post )->data;
	}

	private function saved( array $customer, array $over = array(), int $uid = self::ADMIN ): array {
		$r = zdz_test_deskcore_press( $uid, 'save', $over + array( 'kind' => 'estimate', 'customer' => $customer, 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ) ) );
		return $r->ok ? $this->store->opened( $r->data['id'] ) + array( '_answer' => $r->data ) : array( '_refused' => $r->getMessage() );
	}

	/* ---- the fields ---- */

	public function test_every_field_is_kept_cleaned_and_cut(): void {
		$b = $this->saved( array(
			'first' => "  Morgan\t", 'last' => str_repeat( 'x', 250 ), 'company' => "Example\u{200B} Co\n", 'email' => ' morgan@example.com ', 'phone' => "555\u{200D}-0101", 'zip' => '00001', 'note' => "one\r\ntwo\u{2028}three\u{202E}", 'extra' => 'no', 'city' => array( 'x' ),
		) );
		$c = $b['customer'];
		$this->assertSame( array_keys( ZEST_Desk::CUSTOMER_FIELDS ), array_keys( $c ) );
		$this->assertSame( array( 'Morgan', 200, 'Example Co', 'morgan@example.com', '555-0101', '00001', "one\ntwo\nthree", '' ), array( $c['first'], mb_strlen( $c['last'] ), $c['company'], $c['email'], $c['phone'], $c['zip'], $c['note'], $c['city'] ) );
		$this->assertSame( 'Morgan ' . str_repeat( 'x', 200 ), $c['name'] );
	}

	public function test_a_name_a_company_or_nothing(): void {
		$c = $this->saved( array( 'name' => 'Morgan van Example' ) )['customer'];
		$this->assertSame( array( 'Morgan', 'van Example', 'Morgan van Example' ), array( $c['first'], $c['last'], $c['name'] ), 'one name is split as Estimates splits it' );
		$this->assertSame( 'Example Co', $this->saved( array( 'company' => 'Example Co' ) )['customer']['name'] );
		$this->assertStringContainsString( 'first or last name', $this->saved( array( 'email' => 'morgan@example.com' ) )['_refused'] );
		$this->assertStringContainsString( 'email does not look right', $this->saved( array( 'last' => 'Example', 'email' => 'morgan at example' ) )['_refused'] );
	}

	/* ---- the look-up ---- */

	public function test_it_needs_estimates(): void {
		$r = $this->find( self::OTHER, array( 'last' => 'Example' ) );
		$this->assertSame( array( false, false, array() ), array( $r['ready'], $r['allowed'], $r['clients'] ) );
	}

	public function test_it_waits_for_the_copy_of_the_client_list(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Client_Index::STATE_OPTION ] = array( 'complete' => false );
		$this->assertSame( array( 'ready' => false, 'clients' => array() ), $this->find( self::ADMIN, array( 'last' => 'Example' ) ) );
	}

	public function test_an_administrator_gets_every_field(): void {
		$c = $this->find( self::ADMIN, array( 'first' => 'Morgan', 'last' => 'Example' ) )['clients'];
		$this->assertSame( '77', $c[0]['id'] );
		$this->assertSame( array( 'Morgan Example', '', 'morgan@example.com', '555-0101', '1 Main Street', 'Springfield', false ), array( $c[0]['name'], $c[0]['company'], $c[0]['email'], $c[0]['phone'], $c[0]['street'], $c[0]['city'], $c[0]['withheld'] ), 'an organization that is only the name is no company' );
		$this->assertNotContains( '80', array_column( $c, 'id' ), 'one taken off the books' );
	}

	public function test_a_phone_kept_on_the_second_address_line_is_the_phone(): void {
		$c = $this->find( self::ADMIN, array( 'last' => 'Sample' ) )['clients'][0];
		$this->assertSame( array( '555-010-0104', '' ), array( $c['phone'], $c['street2'] ) );
	}

	/** Someone below the administrator tier: a name and a town, for a customer that is not theirs. */
	public function test_a_customer_who_is_not_theirs_is_a_name_and_a_town(): void {
		$c = $this->find( self::SALES, array( 'first' => 'Casey', 'last' => 'Example' ) )['clients'];
		$this->assertSame( '78', $c[0]['id'] );
		$this->assertTrue( $c[0]['withheld'] );
		$shown = array_filter( $c[0], static function ( $v ) {
			return '' !== $v;
		} );
		$this->assertSame( array( 'id', 'name', 'first', 'last', 'city', 'withheld' ), array_keys( $shown ) );
	}

	public function test_their_own_customer_and_one_they_know_the_whole_address_of_are_shown_whole(): void {
		$this->db->estimate( array( 'created_by' => self::SALES, 'billing_cust_id' => '78' ) );
		$this->assertFalse( $this->find( self::SALES, array( 'last' => 'Example', 'first' => 'Casey' ) )['clients'][0]['withheld'] );
		$this->assertSame( 'morgan@example.com', $this->find( self::SALES, array( 'email' => 'Morgan@example.com' ) )['clients'][0]['email'] );
		$this->assertSame( '77', $this->find( self::SALES, array( 'phone' => '(555) 0101' ) )['clients'][0]['id'] );
	}

	/** Part of an email or a company finds only among customers they may see: else each letter typed would tell something. */
	public function test_a_part_never_finds_someone_else_s_customer(): void {
		$this->assertSame( array(), $this->find( self::SALES, array( 'email' => 'casey@ex' ) )['clients'] );
		$this->assertSame( array(), $this->find( self::SALES, array( 'company' => 'Sampletown' ) )['clients'] );
		$this->db->estimate( array( 'created_by' => self::SALES, 'billing_cust_id' => '78' ) );
		$this->assertSame( array( '78' ), array_column( $this->find( self::SALES, array( 'email' => 'casey@ex' ) )['clients'], 'id' ) );
		$this->assertSame( array( '78' ), array_column( $this->find( self::SALES, array( 'company' => 'Sampletown' ) )['clients'], 'id' ) );
		$this->assertSame( array( '78' ), array_column( $this->find( self::ADMIN, array( 'company' => 'Sampletown' ) )['clients'], 'id' ) );
	}

	/** An email that is right beside a name of theirs changes nothing in what is said of a customer they may not see. */
	public function test_nothing_about_a_contact_decides_where_a_withheld_customer_stands(): void {
		$this->db->client( 81, array( 'fname' => 'Casey', 'lname' => 'Example', 'email' => 'other@example.com', 'p_city' => 'Springfield' ) );
		$this->db->client( 82, array( 'fname' => 'Casey', 'lname' => 'Example', 'mob_phone' => '555-010-7777' ) );
		$plain = $this->find( self::SALES, array( 'first' => 'Casey', 'last' => 'Example' ) )['clients'];
		foreach ( array( '010-7777', '102-1234', '555-0' ) as $part ) {   // seven digits of one of theirs, of another, and too few
			$guess = $this->find( self::SALES, array( 'first' => 'Casey', 'last' => 'Example', 'phone' => $part ) )['clients'];
			$this->assertSame( array_column( $plain, 'id' ), array_column( $guess, 'id' ), $part );
			$this->assertNotContains( false, array_column( $guess, 'withheld' ), $part );
		}
	}

	public function test_a_part_of_a_phone_tells_them_nothing(): void {
		$this->assertSame( array(), $this->find( self::SALES, array( 'phone' => '102-1234' ) )['clients'] );
		$this->assertSame( array( '78' ), array_column( $this->find( self::ADMIN, array( 'phone' => '102-1234' ) )['clients'], 'id' ) );
	}

	public function test_a_name_that_does_not_match_is_not_offered_to_them(): void {
		$this->assertSame( array(), $this->find( self::SALES, array( 'last' => 'Zebra' ) )['clients'] );
		$this->assertSame( array(), $this->find( self::SALES, array( 'q' => 'x' ) )['clients'], 'two characters at least' );
	}

	public function test_a_minute_has_a_limit(): void {
		$GLOBALS['zdz_test_transients'][ 'zest_desk_clients_' . self::SALES . '_' . gmdate( 'YmdHi' ) ] = ZEST_Desk::CLIENTS_PER_MIN;
		$GLOBALS['zdz_test_transients'][ 'zest_desk_clients_' . self::SALES . '_' . gmdate( 'YmdHi', time() + 60 ) ] = ZEST_Desk::CLIENTS_PER_MIN;
		$r = $this->find( self::SALES, array( 'last' => 'Example' ) );
		$this->assertSame( array( true, array() ), array( $r['limited'], $r['clients'] ) );
	}

	/* ---- the one picked ---- */

	public function test_a_pick_is_kept_only_while_it_was_offered_and_still_fits(): void {
		$who = array( 'first' => 'Casey', 'last' => 'Example', 'email' => 'casey@example.com' );
		$this->assertArrayNotHasKey( 'fb_client', $this->saved( $who, array( 'fb_client' => '78' ), self::SALES ), 'never offered to them' );
		$this->find( self::SALES, array( 'last' => 'Example', 'first' => 'Casey' ) );
		$this->assertSame( '78', $this->saved( $who, array( 'fb_client' => '78' ), self::SALES )['fb_client'] );
		$this->assertArrayNotHasKey( 'fb_client', $this->saved( array( 'first' => 'Robin', 'last' => 'Sample', 'email' => 'robin@example.com' ), array( 'fb_client' => '78' ), self::SALES ), 'another customer typed over it' );
		foreach ( array( '80', '999', '0', 'x', '78; DROP' ) as $bad ) {
			$this->assertArrayNotHasKey( 'fb_client', $this->saved( $who, array( 'fb_client' => $bad ) ), $bad );
		}
	}

	public function test_a_company_guessed_right_is_no_proof_to_someone_who_may_not_see_it(): void {
		$this->find( self::SALES, array( 'last' => 'Example', 'first' => 'Casey' ) );
		$guess = array( 'first' => 'Robin', 'last' => 'Sample', 'company' => 'Sampletown Hall' );
		$this->assertArrayNotHasKey( 'fb_client', $this->saved( $guess, array( 'fb_client' => '78' ), self::SALES ) );
		$this->assertSame( '78', $this->saved( $guess, array( 'fb_client' => '78' ), self::ADMIN )['fb_client'] );
	}

	public function test_what_was_offered_is_forgotten_after_half_a_day(): void {
		$GLOBALS['zdz_test_transients'][ ZEST_Desk::OFFERED . self::SALES ] = array( 78 => time() - ZEST_Desk::OFFERED_S - 5 );
		$this->assertArrayNotHasKey( 'fb_client', $this->saved( array( 'first' => 'Casey', 'last' => 'Example' ), array( 'fb_client' => '78' ), self::SALES ) );
	}
}
