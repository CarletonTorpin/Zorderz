<?php
/**
 * What the other tests of this suite lean on: the database under them follows the rules a MySQL or MariaDB server has,
 * also where it is SQLite on a developer's machine.
 *
 * @package Zorderz\Tests
 */

final class ServerRulesTest extends ZDZ_Database_Case {

	/** An UPDATE counts the rows it changed, not the rows it found: a second press of the same button counts none. */
	public function test_an_update_counts_the_rows_it_changed(): void {
		global $wpdb;
		update_option( 'zdz_test_a', 'one' );
		update_option( 'zdz_test_b', 'two' );
		$set = function ( string $value, string $like ) use ( $wpdb ) {
			return $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s, autoload = 'no' WHERE option_name LIKE %s", $value, $like ) );
		};
		$this->assertSame( 2, $set( 'one', 'zdz\_test\__' ), 'one of the two gets another value, the other another autoload' );
		$this->assertSame( 0, $set( 'one', 'zdz\_test\__' ), 'nothing is left to change' );
		$this->assertSame( 2, $set( 'ONE', 'zdz\_test\__' ), 'capitals are a change' );
		$this->assertSame( 1, $set( "it's, WHERE (one)", 'zdz\_test\_a' ) );
		$this->assertSame( "it's, WHERE (one)", $this->value( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'zdz_test_a'" ) );
		$this->assertSame( 0, $wpdb->update( $wpdb->options, array( 'option_value' => "it's, WHERE (one)" ), array( 'option_name' => 'zdz_test_a' ) ) );
	}

	/** A value that does not fit its column is refused, not cut: the suite finds what a site would lose without a word. */
	public function test_a_value_that_does_not_fit_is_refused(): void {
		global $wpdb;
		$this->means_fault( '/zdz_test_strict/' );
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('zdz_test_strict', NULL, 'no')" );
		$this->assertNotSame( '', $wpdb->last_error );
		$this->assertNull( $this->value( "SELECT option_id FROM {$wpdb->options} WHERE option_name = 'zdz_test_strict'" ) );
	}
}
