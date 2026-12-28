<?php
/**
 * After an update one request does the work and the others are told to come back (zorderz-apps/update-once.php), on a
 * database with named locks and on one without. Each request here is a PHP of its own over the same small database.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class UpdateOnceTest extends TestCase {

	private string $db = '';

	protected function setUp(): void {
		$this->db = (string) tempnam( sys_get_temp_dir(), 'zdz' );
		$p        = new PDO( 'sqlite:' . $this->db );
		$p->query( 'CREATE TABLE wp_options ( option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT )' );
		// The class asks PHP_SAPI whether it is a command line; this copy of it is told that it is not.
		$real = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/update-once.php' );
		$copy = str_replace( "'cli' === PHP_SAPI", 'false', $real );
		$this->assertNotSame( $real, $copy );
		file_put_contents( $this->db . '.php', $copy );
	}

	protected function tearDown(): void {
		unlink( $this->db );
		unlink( $this->db . '.php' );
	}

	/** One request: $lock is what GET_LOCK answers. Returns what it printed. */
	private function request( string $code, string $lock = 'none', string $accept = 'text/html' ): string {
		$head = 'ob_start(); define( "ABSPATH", "/" ); define( "DB_NAME", "d" ); $_SERVER["HTTP_ACCEPT"] = ' . var_export( $accept, true ) . ';
			function status_header( $c ) { echo "[$c]"; } function nocache_headers() {} function esc_html( $s ) { return $s; } function wp_json_encode( $v ) { return json_encode( $v ); }
			$wpdb = new class() { public $prefix = "wp_"; public $options = "wp_options"; public $p; public $said = array();
				public function __construct() { $this->p = new PDO( "sqlite:' . $this->db . '" ); }
				public function prepare( $q, ...$a ) { foreach ( $a as $x ) { $q = preg_replace( "/%[sd]/", is_int( $x ) ? (string) $x : $this->p->quote( $x ), $q, 1 ); } return $q; }
				public function get_var( $q ) { $this->said[] = $q; if ( false !== strpos( $q, "GET_LOCK" ) ) { return ' . var_export( $lock, true ) . '; } $r = $this->p->query( $q )->fetchColumn(); return false === $r ? null : $r; }
				public function query( $q ) { $this->said[] = $q; return false !== strpos( $q, "LOCK(" ) ? 1 : $this->p->query( str_replace( "INSERT IGNORE", "INSERT OR IGNORE", $q ) )->rowCount(); } };
			require ' . var_export( $this->db . '.php', true ) . ';
			';
		return (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $head . $code ) );
	}

	public function test_only_an_update_is_guarded(): void {
		$this->assertSame( 'on', $this->request( 'ZDZ_Update_Once::begin( "2.2.0", "2.2.0" ); echo "on";', '0' ), 'nothing to do' );
		$this->assertSame( 'on', $this->request( 'ZDZ_Update_Once::begin( false, "2.2.0" ); echo "on";', '0' ), 'a first install' );
		$this->assertStringContainsString( '[503]', $this->request( 'ZDZ_Update_Once::begin( "2.1.2", "2.2.0" ); echo "on";', '0' ) );
	}

	public function test_with_named_locks_the_lock_is_taken_and_given_back(): void {
		$out = $this->request( 'ZDZ_Update_Once::begin( "2.1.2", "2.2.0" ); ZDZ_Update_Once::end(); ZDZ_Update_Once::end(); echo implode( "|", $wpdb->said );', '1' );
		$this->assertMatchesRegularExpression( "/^SELECT GET_LOCK\('zdz_update_[0-9a-f]{32}', 0\)\|SELECT RELEASE_LOCK\('zdz_update_[0-9a-f]{32}'\)$/", $out );
	}

	public function test_without_named_locks_the_second_request_comes_back_until_the_first_is_done(): void {
		$go = 'ZDZ_Update_Once::begin( "2.1.2", "2.2.0" ); echo "on";';
		$this->assertSame( 'on', $this->request( $go ), 'the first, which is then stopped' );
		$page = $this->request( $go );
		$this->assertStringStartsWith( '[503]<!doctype html>', $page );
		$this->assertStringContainsString( 'http-equiv="refresh"', $page );
		$json = $this->request( $go, 'none', '*/*' );
		$this->assertSame( 'zdz_updating', json_decode( substr( $json, 5 ), true )['code'] ?? '' );
		( new PDO( 'sqlite:' . $this->db ) )->query( "UPDATE wp_options SET option_value = '" . ( time() - 121 ) . "'" );
		$this->assertSame( 'on', $this->request( $go . ' ZDZ_Update_Once::end();' ), 'two minutes later the next one goes on' );
		$this->assertSame( 'on', $this->request( $go ), 'and its lock is gone' );
	}

	public function test_it_stands_before_the_first_app_and_ends_with_the_work(): void {
		$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/zorderz-apps.php' );
		$this->assertLessThan( strpos( $main, 'foreach ( zdz_apps_manifest() as $slug => $app ) {' ), strpos( $main, 'ZDZ_Update_Once::begin(' ) );
		$this->assertSame( 2, substr_count( $main, 'ZDZ_Update_Once::end();' ) );
	}
}
