<?php
/**
 * The Company Data file, whole: made on one site, read in on another, and what a crafted one tries.
 *
 * tests/unit/test-company-data-file.php runs the real classes over two small databases and two folders in a process of its
 * own; this runs that script. What a locked value looks like, and the words people read, are pinned here.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-crypto.php';

final class CompanyDataFileTest extends TestCase {

	private static function call( string $method, ...$args ) {
		$m = new ReflectionMethod( 'ZDZ_Data_Portability', $method );
		$m->setAccessible( true );
		return $m->invokeArgs( null, $args );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_export_app_data'] );
		ZDZ_Company_Data::reset();
	}

	public function test_a_file_from_one_site_to_another(): void {
		if ( ! function_exists( 'exec' ) ) {
			$this->markTestSkipped( 'this machine cannot start a second PHP process' );
		}
		$out  = array();
		$code = 1;
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __DIR__ . '/test-company-data-file.php' ) . ' 2>&1', $out, $code );
		if ( isset( $out[0] ) && 0 === strpos( $out[0], 'SKIPPED' ) ) {
			$this->markTestSkipped( $out[0] );
		}
		$failed = array_values( array_filter( $out, static function ( $l ) { return 0 !== strpos( $l, '  ok' ); } ) );
		$this->assertSame( 0, $code, implode( "\n", $failed ) );
		$this->assertMatchesRegularExpression( '/^All \d+ file assertions passed\.$/', (string) end( $out ) );
	}

	/** Every form in which Zorderz locks a value with a site's own key, and what must not be taken for one. */
	public function test_a_locked_value_is_known_by_what_it_is(): void {
		$raw = str_repeat( "\x01\xfe\x7f", 20 );
		foreach ( array( 'v1s:', 'v1o:', 'c1s:', 'c1o:', 'v1:' ) as $mark ) {
			$this->assertTrue( ZDZ_Company_Data::sealed( $mark . base64_encode( $raw ) ), $mark );
		}
		$this->assertTrue( ZDZ_Company_Data::sealed( 'zdzk1:0a1b2c3d:' . base64_encode( $raw ) ) );
		foreach ( array( ZDZ_Core_Crypto::FIXED, ZDZ_Core_Crypto::PAIR ) as $form ) {
			$this->assertTrue( ZDZ_Company_Data::sealed( ZDZ_Core_Crypto::encode( 'made-up-key-0123456789', $form ) ), $form );
			$this->assertTrue( ZDZ_Company_Data::sealed( ZDZ_Core_Crypto::encode( 'x', $form ) ), "$form, one letter" );
		}
		$fine = array(
			'', 'v1:', 'v1: the first version', 'Springfield, 12x24, two lamps', '2026-11-01 10:00:00', '01HZX3V8J9QW2N4R6T8Y0B1C2D', md5( 'x' ), hash( 'sha256', 'x' ),
			'https://example.com/wp-content/uploads/2026/11/list.pdf', 'a1:' . base64_encode( $raw ), 's1:' . base64_encode( $raw ), base64_encode( $raw ), str_repeat( 'A', 100 ),
		);
		foreach ( $fine as $v ) {
			$this->assertFalse( ZDZ_Company_Data::sealed( $v ), $v );
		}
		$this->assertTrue( ZDZ_Company_Data::sealed( base64_encode( $raw . $raw ), true ), 'asked strictly, a long run that nobody can open is a key another site locked' );
		$this->assertFalse( ZDZ_Company_Data::sealed( 'a1:' . base64_encode( $raw . $raw ), true ), 'what the business holds the key to is not' );
	}

	public function test_a_column_that_finds_a_row_is_no_key(): void {
		foreach ( array( 'job_key', 'street_key', 'kpi_key', 'natural_key', 'idempotency_key', 'client_id', 'freshbooks_client_id', 'token_hash', 'in_tokens', 'tokens_used', 'token_exp', 'author', 'pinned', 'auth_required', 'secretary' ) as $c ) {
			$this->assertFalse( self::call( 'is_secret_column', $c ), $c );
		}
		foreach ( array( 'token', 'access_token', 'refresh_token_enc', 'body_enc', 'api_key', 'client_secret', 'share_token', 'password', 'auth', 'webhook_secret', 'private_pem' ) as $c ) {
			$this->assertTrue( self::call( 'is_secret_column', $c ), $c );
		}
	}

	/** What a list says, what a name says, and who wins. */
	public function test_who_decides_about_a_setting(): void {
		$GLOBALS['zdz_test_filters']['zdz_export_app_data'] = static function () {
			return array(
				'boxes' => array(
					'names'    => array( 'zbx_', 'zdz_box' ),
					'settings' => array( 'zbx_day_*' => array( 'state', 'x' ), 'zbx_day_book' => array( 'copy', 'x' ), 'zdz_box_lid' => array( 'link', 'x' ) ),
					'goes'     => array( 'zbx_day_plan' => 'x', 'zbx_private_key' => 'x', 'zbx_*_key' => 'x', 'zdz_core_poe_api_key' => 'x' ),
				),
				'bad'   => array( 'names' => array( 'wp_', '', 'z', 'zbad', 'zba_' ), 'settings' => 'no list' ),
				'wrong' => 'no list',
			);
		};
		ZDZ_Company_Data::reset();
		$rule = static function ( string $n ) { $r = ZDZ_Data_Portability::option_rule( $n ); return $r['go'] ? 'goes' : 'stays: ' . $r['kind']; };
		$this->assertSame( 'goes', $rule( 'zbx_color' ) );
		$this->assertSame( 'stays: state', $rule( 'zbx_day_1' ) );
		$this->assertSame( 'goes', $rule( 'zbx_day_plan' ), 'the closer word wins' );
		$this->assertSame( 'stays: copy', $rule( 'zbx_day_book' ) );
		$this->assertSame( 'stays: link', $rule( 'zdz_box_lid' ), 'the longest beginning says whose it is' );
		$this->assertSame( 'boxes', ZDZ_Company_Data::area_of( 'zdz_box_lid' ) );
		$this->assertSame( 'zorderz', ZDZ_Company_Data::area_of( 'zdz_bo' ) );
		$this->assertSame( 'goes', $rule( 'zbx_private_key' ), 'an app may name one setting that only sounds like a key' );
		$this->assertSame( 'stays: key', $rule( 'zbx_other_key' ), 'never a pattern of them' );
		$this->assertSame( 'stays: key', $rule( 'zdz_core_poe_api_key' ), 'and nobody can let a credential go' );
		$this->assertSame( 'stays: state', $rule( 'zbx_db_version' ), 'a version mark stays without being named' );
		$this->assertSame( 'stays: ', $rule( 'siteurl' ) );
		$this->assertSame( 'stays: ', $rule( 'wp_user_roles' ) );
		$this->assertSame( array( 'zba_' ), ZDZ_Company_Data::areas()['bad']['names'], 'no list can lay claim to WordPress\' own names' );
		$this->assertArrayNotHasKey( 'wrong', ZDZ_Company_Data::areas() );
		$this->assertTrue( ZDZ_Data_Portability::is_importable_table( 'zdz_jobs' ), 'the jobs themselves go' );
	}

	public function test_which_files_may_lie_in_an_apps_folder(): void {
		$types = array( 'pdf', 'zkvp' );
		foreach ( array( 'a.pdf', 'deep/er/b.zkvp', 'version 1.2.pdf', 'A.PDF' ) as $f ) {
			$this->assertTrue( ZDZ_Data_Portability::is_folder_file( $f, $types ), $f );
		}
		foreach ( array( '', 'a', 'a.txt', 'a.php', 'a.php.pdf', 'a.pdf.php', '../a.pdf', 'x/../../a.pdf', '/etc/a.pdf', 'C:/a.pdf', '.a.pdf', 'x/.git/a.pdf', "a\n.pdf", 'a.phtml.pdf' ) as $f ) {
			$this->assertFalse( ZDZ_Data_Portability::is_folder_file( $f, $types ), json_encode( $f ) );
		}
	}

	/** Every sentence of the page, and every reason of the kernel's list: plain words, no long dash. */
	public function test_the_words_of_the_page(): void {
		foreach ( array( 'class-zdz-data-portability.php', 'class-zdz-company-data.php' ) as $file ) {
			$n = 0;
			foreach ( token_get_all( (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/' . $file ) ) as $t ) {
				if ( ! is_array( $t ) || T_CONSTANT_ENCAPSED_STRING !== $t[0] ) {
					continue;
				}
				++$n;
				$this->assertSame( 0, preg_match( '/[\x{2013}\x{2014}]|\bAI\b/u', $t[1] ), $file . ':' . $t[2] . ' ' . $t[1] );
			}
			$this->assertGreaterThan( 100, $n );
		}
		$kinds = ZDZ_Company_Data::kinds();
		$this->assertSame( array( 'key', 'sealed', 'link', 'mail', 'own', 'trail', 'copy', 'queue', 'state', 'test' ), array_keys( $kinds ) );
		foreach ( $kinds as $kind => $words ) {
			$this->assertMatchesRegularExpression( '/^[A-Z].{5,60}$/', $words[0], $kind );
			$this->assertMatchesRegularExpression( '/^[A-Z].{30,260}\.$/s', $words[1], $kind );
		}
	}
}
