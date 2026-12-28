<?php
/**
 * The streets of the business's own customers, read from the tables they are kept in (ZDZ_Contact_Reader::customers()): on every
 * database the queries run, a new customer is noticed, and a table that is not there rests.
 *
 * @package Zorderz\Tests
 */

final class CustomerStreetsTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		delete_transient( ZDZ_Contact_Reader::KEPT );
		ZDZ_Contact_Reader::flush( true );
	}

	public function tear_down() {
		delete_transient( ZDZ_Contact_Reader::KEPT );
		ZDZ_Contact_Reader::flush( true );
		parent::tear_down();
	}

	private function sent( string $text ): string {
		return (string) preg_replace( '/\x{27E6}[^\x{27E7}]*\x{27E7}/u', '#', ZDZ_Private::for( 'llm' )->encode( $text ) );
	}

	public function test_a_customers_street_is_known_by_its_name(): void {
		global $wpdb;
		$this->assertTrue( class_exists( 'ZEST_Client_Index' ), 'Estimates keeps the list' );
		$this->assertTrue( ZEST_Client_Index::maybe_install() );
		$t = ZEST_Client_Index::table();
		$this->assertSame( 'we did 1470 larkspur', $this->sent( 'we did 1470 larkspur' ) );
		$row = array( 'client_id' => 1001, 'p_street' => '1470 N Larkspur Ln, Apt 3', 'p_city' => 'Quarryville', 'p_code' => '49999', 'mob_phone' => '555-555-0142', 'fb_updated' => '2026-01-05 10:00:00', 'synced_at' => '2026-01-05 10:00:00' );
		$this->assertSame( 1, $wpdb->insert( $t, $row ), $wpdb->last_error );
		ZDZ_Contact_Reader::flush( true );   // the next request
		$this->assertSame( 'we did #', $this->sent( 'we did 1470 larkspur' ) );
		$this->assertSame( '#, Quarryville', $this->sent( '1450 Oak Hollow Ridge, Quarryville' ) );
		$this->assertSame( '', (string) $wpdb->last_error );

		$wpdb->update( $t, array( 'p_street' => '1472 Birchwood Ct', 'fb_updated' => '2026-01-06 10:00:00' ), array( 'client_id' => 1001 ) );
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '# and 1470 larkspur', $this->sent( '1472 birchwood and 1470 larkspur' ), 'a changed customer is noticed' );

		$this->assertSame( '14 rue exemple', $this->sent( '14 rue exemple' ) );
		$wpdb->insert( $t, array( 'client_id' => 1002, 'p_street' => '88 rue Exemple', 'p_code' => 'H2X 1Y4', 'fb_updated' => '2026-01-07 10:00:00', 'synced_at' => '2026-01-07 10:00:00' ) );
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '#', $this->sent( '14 rue exemple' ), "a customer's postal code brings the ways of its country" );
	}

	public function test_an_address_the_map_placed_is_known_too(): void {
		global $wpdb;
		$t = $wpdb->prefix . ZDZ_Geocoder::TABLE;
		$this->assertSame( $t, $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) );
		$this->assertSame( '1480 copper kettle', $this->sent( '1480 copper kettle' ) );
		$wpdb->insert( $t, array( 'addr_hash' => sha1( 'a' ), 'address_raw' => '1480 Copper Kettle Rd, Springfield, IL 62704', 'address_norm' => 'a', 'created_at' => '2026-01-05 10:00:00', 'updated_at' => '2026-01-05 10:00:00' ) );
		$this->assertSame( '', (string) $wpdb->last_error );
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( 'at #', $this->sent( 'at 1480 copper kettle' ) );
	}
}
