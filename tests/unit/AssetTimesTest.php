<?php
/**
 * A changed script or style has a new address (zorderz-apps/asset-times.php): a host that has browsers keep a file for a
 * year would otherwise leave people with the old script beside the new server.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../zorderz-apps/asset-times.php';

class AssetTimesTest extends TestCase {
	private const HOMES = array( 'https://shop.example/wp-content/plugins/zorderz-apps/' => __DIR__ . '/../../zorderz-apps/' );
	private const LEADS = 'https://shop.example/wp-content/plugins/zorderz-apps/apps/leads/assets/js/widget.js';

	private function time(): string {
		return (string) filemtime( __DIR__ . '/../../zorderz-apps/apps/leads/assets/js/widget.js' );
	}

	public function test_an_address_with_only_a_version_gets_the_time_too(): void {
		$t = $this->time();
		$this->assertSame( self::LEADS . '?ver=2.14.0.' . $t, zdz_asset_src( self::LEADS . '?ver=2.14.0', self::HOMES ) );
		$this->assertSame( self::LEADS . '?ver=' . $t, zdz_asset_src( self::LEADS, self::HOMES ) );
		$this->assertSame( self::LEADS . '?ver=' . $t . '&a=1', zdz_asset_src( self::LEADS . '?a=1', self::HOMES ) );
		$this->assertSame( self::LEADS . '?a=1&ver=2.' . $t . '#x', zdz_asset_src( self::LEADS . '?a=1&ver=2#x', self::HOMES ) );
		$http = str_replace( 'https:', 'http:', self::LEADS );
		$this->assertSame( $http . '?ver=1.' . $t, zdz_asset_src( $http . '?ver=1', self::HOMES ), 'also where one side says http' );
	}

	public function test_what_is_not_ours_or_has_a_time_stays(): void {
		foreach ( array(
			self::LEADS . '?ver=2.14.0.' . $this->time(),
			'https://shop.example/wp-includes/js/jquery/jquery.js?ver=3.7',
			'https://shop.example/wp-content/plugins/zorderz-apps/apps/media/assets/js/vendor/exifr.umd.js?ver=7.1.3',
			'https://shop.example/wp-content/plugins/zorderz-apps/apps/leads/assets/js/gone.js?ver=1',
			'https://shop.example/wp-content/plugins/zorderz-apps/../wp-config.php?ver=1',
			'', false, null,
		) as $src ) {
			$this->assertSame( $src, zdz_asset_src( $src, self::HOMES ) );
		}
	}

	public function test_every_script_and_style_goes_through_it(): void {
		$main = (string) file_get_contents( __DIR__ . '/../../zorderz-apps/zorderz-apps.php' );
		$this->assertStringContainsString( "ZDZ_APPS_DIR . 'asset-times.php'", $main );
		$own = (string) file_get_contents( __DIR__ . '/../../zorderz-apps/asset-times.php' );
		$this->assertStringContainsString( "add_filter( 'script_loader_src', 'zdz_asset_src'", $own );
		$this->assertStringContainsString( "add_filter( 'style_loader_src', 'zdz_asset_src'", $own );
	}
}
