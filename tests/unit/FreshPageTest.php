<?php
/**
 * After a customer's press the page is asked for under an address that no host has kept a copy of (ZDZ_Fresh_Page), and the
 * health page looks at every kind of page that a customer opens by a link.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-fresh-page.php';

final class FreshPageTest extends TestCase {

	private static function plain( string $url ): string {
		return (string) preg_replace( '/zdz_at=\\d{13}/', 'zdz_at=NOW', ZDZ_Fresh_Page::after( $url ) );
	}

	public function test_the_address_after_a_press(): void {
		$at = 'https://app.example.com/estimate/abc/';
		$this->assertSame( $at . '?zdz_at=NOW', self::plain( $at ) );
		$this->assertSame( $at . '?zdz_at=NOW#top', self::plain( $at . '#top' ) );
		$this->assertSame( $at . '?v=2&zdz_at=NOW', self::plain( $at . '?v=2' ) );
		$this->assertSame( $at . '?zdz_at=NOW#a', self::plain( $at . '?zdz_at=1796000000000#a' ), 'never twice' );
		$this->assertSame( $at . '?v=2&w=3&zdz_at=NOW', self::plain( $at . '?v=2&zdz_at=5&w=3' ) );
		$one = ZDZ_Fresh_Page::after( $at );
		usleep( 2000 );
		$this->assertNotSame( $one, ZDZ_Fresh_Page::after( $at ) );
	}

	public function test_every_kind_of_page_is_looked_at(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		foreach ( array(
			'estimate'  => 'estimate/includes/class-zest-desk-view.php',
			'invoice'   => 'estimate/includes/class-zest-desk-view.php',
			'pay'       => 'invoice/includes/class-zic-rest.php',
			'receipt'   => 'receipts/includes/class-zrcpt-receipt.php',
			'agreement' => 'agreements/includes/class-zagr-public.php',
			'vault/l'   => 'knowledge/includes/class-zkv-ext-links.php',
		) as $path => $file ) {
			$this->assertContains( $path, ZDZ_Fresh_Page::PATHS );
			$this->assertStringContainsString( '^' . $path . '/', (string) file_get_contents( $dir . $file ), "$path is still an address of its app" );
		}
		$this->assertCount( 6, ZDZ_Fresh_Page::PATHS );
	}

	/** The health check's own page is answered under each of these addresses, and under no other. */
	public function test_the_health_checks_page(): void {
		foreach ( ZDZ_Fresh_Page::PATHS as $path ) {
			$this->assertTrue( ZDZ_Fresh_Page::is_probe( "/{$path}/zdz-probe-mfx3k2a1b2c3/" ), $path );
			$this->assertTrue( ZDZ_Fresh_Page::is_probe( "/office/{$path}/zdz-probe-mfx3k2a1b2c3?utm=1" ), "$path of a site in a folder" );
			$this->assertFalse( ZDZ_Fresh_Page::is_probe( "/{$path}/mfx3k2a1b2c3/" ), "a customer's $path" );
		}
		foreach ( array( '', '/', '/zdz-probe-mfx3k2a1b2c3/', '/shop/zdz-probe-mfx3k2a1b2c3/', '/pay/zdz-probe-short/', '/pay/zdz-probe-mfx3k2a1b2c3/more', '/?p=/pay/zdz-probe-mfx3k2a1b2c3/', '/repay/zdz-probe-mfx3k2a1b2c3/', "/pay/zdz-probe-mfx3k2a1b2c3/\n" ) as $other ) {
			$this->assertFalse( ZDZ_Fresh_Page::is_probe( $other ), $other );
		}
	}

	public function test_a_press_leads_there(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		foreach ( array( 'estimate/includes/class-zest-desk-view.php', 'agreements/includes/class-zagr-public.php' ) as $file ) {
			$this->assertMatchesRegularExpression( '/function redirect\([^)]*\): array \{\s+\$url = class_exists\( .ZDZ_Fresh_Page. \) \? ZDZ_Fresh_Page::after\( \$url \)/', (string) file_get_contents( $dir . $file ), $file );
		}
	}
}
