<?php
/**
 * What every request reads is read once (zorderz-apps/boot-reads.php): the options the apps ask for while they load come
 * in one statement, and tables that were seen an hour ago are not looked for again.
 *
 * The file runs in a PHP of its own, because it asks WordPress where it is (a wp-admin page or not).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

class BootReadsTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Run code after the real file, with WordPress stood in for; returns what it printed, decoded. */
	private function run_with( string $code ) {
		$head = 'define( "ABSPATH", "/" ); $o = array(); $primed = array(); $writes = 0; $looks = 0; $admin = false; $ajax = false; $cache = false;
			function get_option( $k, $d = false ) { global $o; return $o[ $k ] ?? $d; }
			function update_option( $k, $v, $a = null ) { global $o, $writes; $o[ $k ] = $v; $writes++; return true; }
			function is_admin() { return $GLOBALS["admin"]; } function wp_doing_ajax() { return $GLOBALS["ajax"]; }
			function wp_using_ext_object_cache() { return $GLOBALS["cache"]; } function wp_prime_option_caches( $n ) { $GLOBALS["primed"][] = $n; }
			require ' . var_export( self::root() . '/zorderz-apps/boot-reads.php', true ) . ';
			$yes = function () { $GLOBALS["looks"]++; return true; }; $no = function () { $GLOBALS["looks"]++; return false; };';
		$out  = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=1 -r ' . escapeshellarg( $head . $code ) );
		$this->assertNotNull( json_decode( $out, true ), $out );
		return json_decode( $out, true );
	}

	public function test_tables_that_were_seen_are_not_looked_for_again(): void {
		$r = $this->run_with( '$a = array(); for ( $i = 0; $i < 5; $i++ ) { $a[] = zdz_tables_seen( "jobs", "1.2", $yes ); } echo json_encode( array( $a, $looks, $writes ) );' );
		$this->assertSame( array( array( true, true, true, true, true ), 1, 1 ), $r );
	}

	public function test_a_missing_table_is_looked_for_every_time(): void {
		$r = $this->run_with( '$a = array( zdz_tables_seen( "jobs", "1.2", $no ), zdz_tables_seen( "jobs", "1.2", $no ), zdz_tables_seen( "jobs", "1.2", $yes ) ); echo json_encode( array( $a, $looks, $writes ) );' );
		$this->assertSame( array( array( false, false, true ), 3, 1 ), $r );
	}

	public function test_a_new_version_another_app_and_the_next_hour_look_for_themselves(): void {
		$r = $this->run_with( 'zdz_tables_seen( "jobs", "1.2", $yes ); zdz_tables_seen( "jobs", "1.3", $yes ); zdz_tables_seen( "stock", "1.3", $yes ); $n = $looks;
			$o[ ZDZ_Boot_Reads::SEEN ]["jobs"]["at"] -= 3601; zdz_tables_seen( "jobs", "1.3", $yes ); $m = $looks; zdz_tables_seen( "jobs", "1.3", $yes );
			$o[ ZDZ_Boot_Reads::SEEN ]["jobs"]["at"] += 9000; zdz_tables_seen( "jobs", "1.3", $yes ); echo json_encode( array( $n, $m, $looks ) );' );
		$this->assertSame( array( 3, 4, 5 ), $r, 'three looks, one an hour later, one when the clock was set back' );
	}

	public function test_a_wp_admin_page_always_looks_and_forgets_what_is_gone(): void {
		$r = $this->run_with( 'zdz_tables_seen( "jobs", "1.2", $yes ); $admin = true; $ajax = true; $a = array( zdz_tables_seen( "jobs", "1.2", $no ) );
			$ajax = false; $a[] = zdz_tables_seen( "jobs", "1.2", $no ); $admin = false; $a[] = zdz_tables_seen( "jobs", "1.2", $no ); echo json_encode( array( $a, $looks ) );' );
		$this->assertSame( array( array( true, false, false ), 3 ), $r );
	}

	public function test_the_options_come_in_one_statement_before_the_first_app(): void {
		$r = $this->run_with( 'ZDZ_Boot_Reads::together(); $cache = true; ZDZ_Boot_Reads::together(); echo json_encode( array( count( $primed ), in_array( "zjob_geo_restamp_done", $primed[0], true ), in_array( "_transient_timeout_zkv_schema_ok", $primed[0], true ), in_array( "_transient_timeout_zkv_schema_ok", $primed[1], true ) ) );' );
		$this->assertSame( array( 2, true, true, false ), $r, 'with an object cache a transient is not an option' );
		$main = (string) file_get_contents( self::root() . '/zorderz-apps/zorderz-apps.php' );
		$this->assertLessThan( strpos( $main, 'foreach ( zdz_apps_manifest() as $slug => $app ) {' ), strpos( $main, 'ZDZ_Boot_Reads::together();' ) );
		$this->assertLessThan( strpos( $main, "get_option( 'zdz_debug_capture' )" ), strpos( $main, 'ZDZ_Boot_Reads::together();' ) );
	}

	/** A name on the list that nothing asks for any more is a wasted read on every request. */
	public function test_every_name_on_the_list_is_still_asked_for(): void {
		$text = '';
		foreach ( array( '/zorderz/inc', '/zorderz/functions.php', '/zorderz-apps/apps', '/zorderz-apps/zorderz-apps.php' ) as $p ) {
			$files = is_file( self::root() . $p ) ? array( self::root() . $p ) : new RecursiveIteratorIterator( new RecursiveDirectoryIterator( self::root() . $p, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $files as $f ) {
				$f = (string) $f;
				if ( '.php' === substr( $f, -4 ) && ! preg_match( '#/(tests|vendor|bundled)/#', $f ) && 'company-data.php' !== basename( $f ) ) {
					$text .= file_get_contents( $f );
				}
			}
		}
		$r = $this->run_with( 'echo json_encode( array( ZDZ_Boot_Reads::OPTIONS, ZDZ_Boot_Reads::TRANSIENTS ) );' );
		foreach ( array_merge( ...$r ) as $name ) {
			$short = substr( $name, 1 + (int) strpos( $name, '_' ) );   // an app may put its own prefix in front
			$this->assertTrue( 'WPLANG' === $name || 1 === preg_match( '/[\'"](' . $name . '|' . $short . ')[\'"]/', $text ), $name );
		}
	}
}
