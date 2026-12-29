<?php
/**
 * The share-link primitive is an authentication primitive: a forged signature is unauthorized
 * access to a private artifact. These tests pin its guarantees so a disguised change cannot
 * quietly weaken them: signatures are deterministic, domain-separated per namespace, bound to
 * the id, verified constant-time, and rejected on any tampering. Opaque-token compare and the
 * word-token entropy floor are pinned too.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-client-ip.php';

final class ShareLinkTest extends TestCase {

	public function test_mint_opaque_shape(): void {
		$t = ZDZ_Share_Link::mint_opaque();
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $t, '128-bit opaque token = 32 hex chars.' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', ZDZ_Share_Link::mint_opaque( 32 ) );
		$this->assertNotSame( ZDZ_Share_Link::mint_opaque(), ZDZ_Share_Link::mint_opaque(), 'Independent draws.' );
	}

	public function test_is_valid_opaque_is_strict_and_nonempty(): void {
		$this->assertTrue( ZDZ_Share_Link::is_valid_opaque( 'abc123', 'abc123' ) );
		$this->assertFalse( ZDZ_Share_Link::is_valid_opaque( 'abc123', 'abc124' ) );
		$this->assertFalse( ZDZ_Share_Link::is_valid_opaque( '', '' ), 'Empty stored must never validate.' );
		$this->assertFalse( ZDZ_Share_Link::is_valid_opaque( 'abc', '' ) );
	}

	public function test_normalize_canonicalizes(): void {
		$this->assertSame( 'maple-otter-river', ZDZ_Share_Link::normalize( '  Maple_Otter  River ' ) );
		$this->assertSame( 'a-b', ZDZ_Share_Link::normalize( 'a--__  b!!' ) );
		$this->assertSame( '', ZDZ_Share_Link::normalize( '   ' ) );
	}

	public function test_sign_is_deterministic_domain_separated_and_id_bound(): void {
		$a = ZDZ_Share_Link::sign( 'receipt', 5 );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $a, 'Signature is 128-bit hex.' );
		$this->assertSame( $a, ZDZ_Share_Link::sign( 'receipt', 5 ), 'Deterministic for same namespace+id.' );
		$this->assertNotSame( $a, ZDZ_Share_Link::sign( 'user-media', 5 ), 'Domain separation: different namespace, different sig.' );
		$this->assertNotSame( $a, ZDZ_Share_Link::sign( 'receipt', 6 ), 'Id-bound: different id, different sig.' );
	}

	public function test_verify_signed_accepts_valid_and_rejects_tampering(): void {
		$sig = ZDZ_Share_Link::sign( 'receipt', 42 );

		$this->assertTrue( ZDZ_Share_Link::verify_signed( 'receipt', 42, $sig ), 'A valid signature verifies.' );

		// Tampered signature.
		$bad = substr( $sig, 0, -1 ) . ( $sig[-1] === 'a' ? 'b' : 'a' );
		$this->assertFalse( ZDZ_Share_Link::verify_signed( 'receipt', 42, $bad ), 'A tampered signature is rejected.' );

		// Cross-namespace: a receipt signature must not validate as user-media (the CT rule).
		$this->assertFalse( ZDZ_Share_Link::verify_signed( 'user-media', 42, $sig ), 'Cross-namespace forgery is rejected.' );

		// Wrong id.
		$this->assertFalse( ZDZ_Share_Link::verify_signed( 'receipt', 43, $sig ), 'A signature for another id is rejected.' );

		// Empty.
		$this->assertFalse( ZDZ_Share_Link::verify_signed( 'receipt', 42, '' ), 'An empty signature is rejected.' );
	}

	public function test_mint_words_enforces_entropy_floor(): void {
		// Build a clean, unique [a-z]{4} word list well above and below the 1000-word floor.
		$words = array();
		for ( $i = 0; $i < 1300; $i++ ) {
			$w = ''; $n = $i;
			for ( $j = 0; $j < 4; $j++ ) { $w .= chr( 97 + ( $n % 26 ) ); $n = intdiv( $n, 26 ); }
			$words[] = $w;
		}
		$tok = ZDZ_Share_Link::mint_words( $words, 4 );
		$this->assertMatchesRegularExpression( '/^[a-z]{3,8}(-[a-z]{3,8}){3}$/', $tok, 'Four hyphen-joined words.' );

		$this->assertSame( '', ZDZ_Share_Link::mint_words( array_slice( $words, 0, 500 ), 4 ),
			'Below the entropy floor, mint_words must refuse (return empty), never a weak token.' );
	}

	/** Behind a proxy the site trusts, each visitor has a count of their own; a header they type changes nothing. */
	public function test_the_limit_counts_the_address_the_platform_records(): void {
		$key  = new ReflectionMethod( 'ZDZ_Share_Link', 'rate_key' );
		$key->setAccessible( true );
		$was  = $_SERVER['REMOTE_ADDR'] ?? null;
		$from = static function ( $ip ) { $GLOBALS['zdz_test_filters']['zdz_client_ip'] = static function () use ( $ip ) { return $ip; }; };
		$_SERVER['REMOTE_ADDR'] = '198.51.100.1';   // the proxy
		$proxy = $key->invoke( null, 'receipt' );
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.10';
		$this->assertSame( $proxy, $key->invoke( null, 'receipt' ), 'a header is not an address' );
		$from( '203.0.113.10' );
		$a = $key->invoke( null, 'receipt' );
		$from( '203.0.113.99' );
		$b = $key->invoke( null, 'receipt' );
		$this->assertCount( 3, array_unique( array( $proxy, $a, $b ) ), 'two visitors, two counts' );
		$this->assertNotSame( $b, $key->invoke( null, 'zkv-ext' ), 'and one for each kind of link' );
		$from( 'not an address' );
		$this->assertSame( 'zdz_share_rl_' . md5( 'receipt|na' ), $key->invoke( null, 'receipt' ), 'without an address there is still a limit' );
		unset( $GLOBALS['zdz_test_filters']['zdz_client_ip'], $_SERVER['HTTP_X_FORWARDED_FOR'] );
		if ( null === $was ) { unset( $_SERVER['REMOTE_ADDR'] ); } else { $_SERVER['REMOTE_ADDR'] = $was; }
	}

	/** A customer whose link opens nothing reads words, not an empty page. */
	public function test_not_found_has_words_where_the_theme_has_no_page_for_it(): void {
		$html = ZDZ_Share_Link::not_found_page();
		$this->assertStringContainsString( '<h1>There is nothing to show at this address</h1>', $html );
		$this->assertStringContainsString( 'the page may not be ready yet', $html );
		$this->assertStringContainsString( 'name="robots" content="noindex"', $html );
	}
}
