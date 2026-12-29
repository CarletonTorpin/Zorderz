<?php
/**
 * Stored names that changed are carried over once, by one request at a time; a request that was stopped in the middle does
 * not keep the next one from finishing the work (ZDZ_Rename_Migration::maybe_run()). In a PHP of its own.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class RenameMigrationLockTest extends TestCase {

	/** The options after one load of the theme, begun with these. */
	private function after( array $options ): array {
		$code = 'define( "ABSPATH", "/" ); $o = ' . var_export( $options, true ) . ';
			function get_option( $k, $d = false ) { return $GLOBALS["o"][ $k ] ?? $d; }
			function update_option( $k, $v, $a = null ) { $GLOBALS["o"][ $k ] = $v; return true; }
			function add_option( $k, $v = "", $x = "", $a = null ) { if ( isset( $GLOBALS["o"][ $k ] ) ) { return false; } $GLOBALS["o"][ $k ] = $v; return true; }
			function delete_option( $k ) { unset( $GLOBALS["o"][ $k ] ); return true; }
			function apply_filters( $h, $v ) { $v["options"]["old_name"] = "new_name"; return $v; }
			function wp_roles() { return new class() { public function is_role( $r ) { return false; } }; }
			$wpdb = new class() { public $prefix = "wp_"; public $usermeta = "um"; public function prepare( $q ) { return $q; } public function get_results( $q ) { return array(); } };
			require ' . var_export( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-rename-migration.php', true ) . ';
			ZDZ_Rename_Migration::maybe_run(); echo json_encode( $o );';
		$out = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) ), true );
		$this->assertIsArray( $out );
		return $out;
	}

	public function test_the_names_are_carried_over_and_the_lock_is_gone(): void {
		$o = $this->after( array( 'old_name' => 'kept', 'zdz_rename_migration_version' => 2 ) );
		$this->assertSame( 'kept', $o['new_name'] );
		$this->assertSame( 'kept', $o['old_name'] );
		$this->assertGreaterThan( 2, $o['zdz_rename_migration_version'] );
		$this->assertArrayNotHasKey( 'zdz_rename_migration_lock', $o );
	}

	public function test_another_request_at_work_is_left_alone(): void {
		$o = $this->after( array( 'old_name' => 'kept', 'zdz_rename_migration_version' => 2, 'zdz_rename_migration_lock' => time() - 60 ) );
		$this->assertArrayNotHasKey( 'new_name', $o );
		$this->assertSame( 2, $o['zdz_rename_migration_version'] );
	}

	public function test_a_request_that_was_stopped_does_not_keep_the_work_undone(): void {
		foreach ( array( time() - 3600, time() + 86400 ) as $left ) {   // an hour ago, and by a clock that ran ahead
			$o = $this->after( array( 'old_name' => 'kept', 'zdz_rename_migration_version' => 2, 'zdz_rename_migration_lock' => $left ) );
			$this->assertSame( 'kept', $o['new_name'] ?? null );
			$this->assertArrayNotHasKey( 'zdz_rename_migration_lock', $o );
		}
	}
}
