<?php
/**
 * Leads looks many people up side by side, past WordPress's own HTTP call. On a copy of the site the staging guard refuses
 * such a host: then nothing may go round it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class LeadsManyRequestsTest extends TestCase {

	private function on( string $answer, string $extra = '' ): string {
		$file = tempnam( sys_get_temp_dir(), 'zdzpar' );
		file_put_contents( $file, '<?php define( "ABSPATH", "/" ); ' . $extra . ' error_reporting( E_ALL ); $seen = array();
			function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
			function apply_filters( $t, $v, ...$a ) { $GLOBALS["asked"][] = $t . " " . $a[0]["method"] . " " . $a[1]; return ' . $answer . '; }
			class WP_Error { function get_error_message() { return "refused"; } } function is_wp_error( $x ) { return $x instanceof WP_Error; }
			function wp_remote_request( $u, $a ) { $GLOBALS["seen"][] = $u; return new WP_Error(); }
			require ' . var_export( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/leads/includes/class-zl-parallel-dispatch.php', true ) . ';
			$q = array(); foreach ( array( "a", "b", "c" ) as $i ) { $q[] = array( "id" => $i, "url" => "http://127.0.0.1:9/" . $i, "method" => "POST", "body" => "{}", "timeout" => 2 ); }
			$r = ZL_Parallel_Dispatch::run( $q, 2 );
			echo count( $asked ?? array() ), " asked, ", count( $seen ), " through WordPress, ", implode( " ", array_keys( $r ) ), " ", $r["a"]["error"];' );
		$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ); // sentinel:allow a test's own temporary script
		unlink( $file );
		return trim( (string) $out );
	}

	public function test_a_guarded_site_keeps_its_say(): void {
		$this->assertSame( '1 asked, 3 through WordPress, a b c refused', $this->on( 'new WP_Error()' ) );
		$this->assertSame( '0 asked, 3 through WordPress, a b c refused', $this->on( '$v', 'define( "WP_HTTP_BLOCK_EXTERNAL", true );' ) );
	}

	public function test_elsewhere_they_go_side_by_side(): void {
		$this->assertStringStartsWith( '1 asked, 0 through WordPress, a b c', str_replace( 'b a', 'a b', $this->on( '$v' ) ) );
	}
}
