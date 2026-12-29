<?php
/**
 * WordPress in a subfolder of its address (example.com/team): the app's own addresses are asked for, recognised, and
 * remembered below that folder.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class SubfolderInstallTest extends TestCase {

	/** Runs $code in a PHP of its own, on a site at $home, and returns what it prints. */
	private function on( string $home, string $code ): string {
		$root = dirname( __DIR__, 2 );
		$file = tempnam( sys_get_temp_dir(), 'zdzsub' );
		file_put_contents( $file, '<?php define( "ABSPATH", "/" ); define( "ZDZ_REST_NS", "zorderz/v1" ); $root = ' . var_export( $root, true ) . ';
			function home_url( $p = "" ) { return ' . var_export( rtrim( $home, '/' ), true ) . ' . ( "" === $p ? "" : "/" . ltrim( $p, "/" ) ); }
			function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
			function apply_filters( $t, $v ) { return $v; }
			function add_action() {} function add_filter() {} function __( $t ) { return $t; }
			function wp_unslash( $v ) { return $v; } function is_user_logged_in() { return true; } function wp_doing_ajax() { return false; }
			require $root . "/zorderz/inc/request-path.php"; require $root . "/zorderz/inc/class-zdz-login-next.php";
			' . $code );
		$out = shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ); // sentinel:allow a test's own temporary script
		unlink( $file );
		return trim( (string) $out );
	}

	public function test_an_address_is_read_below_the_sites_home(): void {
		$code = 'foreach ( array( "/team/vault/l/abc?x=1", "/team", "/team/", "/teams/x", "/vault/x", "/", "", "/team/login/" ) as $u ) { echo zdz_request_path( $u ), " "; }';
		$this->assertSame( '/vault/l/abc / / /teams/x /vault/x / / /login/', $this->on( 'https://example.com/team', $code ) );
		$this->assertSame( '/team/vault/l/abc /team /team/ /teams/x /vault/x / / /team/login/', $this->on( 'https://example.com', $code ) );
	}

	public function test_signing_in_comes_back_to_the_document(): void {
		$code = 'foreach ( array( "/team/vault/warranty", "/vault/warranty", "https://example.com/team/vault/warranty", "/team/login/", "/team/wp-admin/x", "https://other.example/team/vault/x" ) as $u ) { echo "[", ZDZ_Login_Next::clean( $u ), "]"; }';
		$this->assertSame( '[/vault/warranty][/vault/warranty][/vault/warranty][][][]', $this->on( 'https://example.com/team', $code ) );
		$this->assertSame( '[][/vault/warranty][][][][]', $this->on( 'https://example.com', $code ) );
	}

	public function test_the_chat_knows_its_library_links(): void {
		$code = 'class ZDZ_Business_Profile { static function get( $k, $d = "" ) { return $d; } }
			require $root . "/zorderz-apps/apps/analytics/includes/class-zana-vault-links.php";
			foreach ( array( "https://example.com/team/vault/price-list", "/team/vault/price-list", "/vault/price-list", "example.com/team/vault/price-list/", "https://example.com/team/vault/shared", "https://other.example/team/vault/price-list" ) as $u ) { echo "[", ZANA_Vault_Links::slug_in( $u ), "]"; }
			echo ZANA_Vault_Links::url_for( array( "slug" => "price-list" ) );';
		$this->assertSame( '[price-list][price-list][price-list][price-list][][]https://example.com/team/vault/price-list', $this->on( 'https://example.com/team', $code ) );
	}

	public function test_an_estimates_email_carries_its_link(): void {
		$code = 'trait ZDZ_Sub_Stub {} require $root . "/zorderz-apps/apps/estimate/includes/trait-zest-desk-sending.php"; require $root . "/zorderz-apps/apps/inbox/includes/class-zib-mail-html.php";
			class Sub_Desk { use ZEST_Desk_Sending; }
			$t = str_repeat( "A", 43 );
			foreach ( array( "https://example.com/team/estimate/$t/", "https://example.com/estimate/$t/", "https://example.com/other/estimate/$t/", "https://example.com/TEAM/estimate/$t/", "https://other.example/team/estimate/$t/" ) as $u ) { echo Sub_Desk::link_shape_ok( $u, "estimate" ) ? 1 : 0, "" !== ZIB_Mail_Html::href( $u, ZIB_Mail_Html::host(), array( "estimate" ) ) ? 1 : 0, " "; }';
		$this->assertSame( '11 00 00 00 00', $this->on( 'https://example.com/team', $code ) );
		$this->assertSame( '00 11 00 00 00', $this->on( 'https://example.com', $code ) );
	}

	public function test_plain_permalinks_are_said_to_an_administrator(): void {
		$code = 'function get_option( $k, $d = "" ) { return $GLOBALS["pl"]; } function current_user_can( $c ) { return $GLOBALS["adm"]; } function esc_html__( $t ) { return $t; } function esc_url( $u ) { return $u; } function admin_url( $p ) { return "https://example.com/wp-admin/" . $p; }
			foreach ( array( array( "", true ), array( "/%postname%/", true ), array( "", false ) ) as $c ) { list( $pl, $adm ) = $c; ob_start(); zdz_plain_links_notice(); $o = ob_get_clean(); echo "[", false !== strpos( $o, "options-permalink.php" ) && false !== strpos( $o, "Post name" ) ? "said" : $o, "]"; }';
		$this->assertSame( '[said][][]', $this->on( 'https://example.com', $code ) );
	}

	/** An address that begins at the domain's root misses the site when it is in a subfolder: it may only be the last resort after "||". */
	public function test_no_script_asks_the_domains_root(): void {
		$root = dirname( __DIR__, 2 );
		$bad  = array();
		foreach ( array( 'zorderz', 'zorderz-apps' ) as $top ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $top, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
				$path = substr( $f->getPathname(), strlen( $root ) + 1 );
				if ( ! preg_match( '/\.(js|php)$/', $path ) || preg_match( '#/(vendor|tests|bundled)/|\.min\.js$#', $path ) ) {
					continue;
				}
				foreach ( file( $f->getPathname() ) as $n => $line ) {
					if ( preg_match( '#(fetch\(|register\(|location\.(?:href|replace|assign)\W{1,4}|data-src=")\s*[\'"]?/(?![/*])[a-z?_\'"]|origin \+ [\'"]/[a-z?_]#', $line ) && ! preg_match( '#^\s*(//|\*)#', $line ) ) {
						$bad[] = $path . ':' . ( $n + 1 ) . ' ' . trim( substr( $line, 0, 120 ) );
					}
				}
			}
		}
		$this->assertSame( array(), $bad );
	}
}
