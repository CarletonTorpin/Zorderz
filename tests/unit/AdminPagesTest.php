<?php
/**
 * What Zorderz' pages in wp-admin share: which pages are ours, and the credentials of one group under one heading.
 */
use PHPUnit\Framework\TestCase;

final class AdminPagesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-admin-pages.php';
	}

	public function test_our_pages_are_known_by_name_and_nobody_elses(): void {
		foreach ( array( 'zdz-core-settings', 'zdz-identity-pack', 'zsm', 'zro-settings', 'zic_dashboard', 'zorderz-charts', 'zles-pages', 'zl-dashboard' ) as $page ) {
			$this->assertTrue( ZDZ_Admin_Pages::is_ours( $page ), $page );
		}
		foreach ( array( '', 'zapier-settings', 'zoom', 'general', 'zlib', 'my-zdz-core' ) as $page ) {
			$this->assertFalse( ZDZ_Admin_Pages::is_ours( $page ), $page );
		}
	}

	/** Every page the theme and the apps register is found: a new app has to be added to the list. */
	public function test_every_registered_page_is_ours(): void {
		$root  = dirname( __DIR__, 2 );
		$found = 0;
		foreach ( array( $root . '/zorderz/inc', $root . '/zorderz-apps/apps' ) as $dir ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' !== $file->getExtension() ) {
					continue;
				}
				$code = (string) file_get_contents( $file->getPathname() );
				// the name of the page follows the right to open it
				preg_match_all( "/add_(?:sub)?(?:menu|options|management|users)_page\\((?:(?!\\);).)*?'(?:manage_options|edit_posts|read|list_users|edit_users)',\\s*'([a-z0-9_\\-]+)'/s", $code, $m );
				foreach ( $m[1] as $page ) {
					++$found;
					$this->assertTrue( ZDZ_Admin_Pages::is_ours( $page ), $page . ' in ' . $file->getFilename() );
				}
			}
		}
		$this->assertGreaterThan( 10, $found );
	}

	public function test_a_service_that_an_app_adds_stands_with_the_others_of_its_group(): void {
		$app = static fn( $g ) => array( 'kind' => 'app', 'group' => $g );
		$out = ZDZ_Core_Credentials::by_group( array( 'poe' => array( 'label' => 'x' ), 'calendar' => $app( 'Google' ), 'payments' => $app( 'Stripe' ), 'advertising' => $app( 'Google' ) ) );
		$this->assertSame( array( 'Google', 'Stripe' ), array_keys( $out ) );
		$this->assertSame( array( 'calendar', 'advertising' ), array_keys( $out['Google'] ) );
	}
}
