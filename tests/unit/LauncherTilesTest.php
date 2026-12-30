<?php
/**
 * A tile on the Home Screen opens something. An app that draws its own card and has nothing to display for this person
 * (render_dashboard_widget() answers null, as Jobs and Estimates do on the shared device) has no tile; a card that is
 * empty for the moment ('') keeps it, and so does an app that opens as a page.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/interface-zdz-app.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-user-roles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-plugin-api.php';

if ( ! function_exists( 'get_user_meta' ) ) {
	function get_user_meta( $uid, $key = '', $single = false ) { return $GLOBALS['zdz_test_user_meta'][ (int) $uid ][ $key ] ?? ( $single ? '' : array() ); }
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s, $breaks = false ) { return trim( strip_tags( (string) $s ) ); }
}

/** A made-up app that draws a card, or answers that it has none. */
class ZDZ_Test_Tile_App implements \Zorderz\Widget_App_Interface {
	private $c;
	private $card;
	public function __construct( string $id, string $how, ?string $card ) { $this->c = array( 'id' => $id, 'name' => $id, 'icon' => 'box', 'color' => '#123456', 'bridge_type' => $how ); $this->card = $card; }
	public function get_config(): array { return $this->c; }
	public function render_mobile_view( int $user_id ): void {}
	public function render_dashboard_widget( int $user_id ): ?string { return $this->card; }
}

final class LauncherTilesTest extends TestCase {

	private $saved = array();

	protected function setUp(): void {
		foreach ( array( 'zdz_test_filters', 'zdz_test_user_roles', 'zdz_test_user_meta', 'zdz_test_options' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_user_roles'] = array( 31 => array( 'zdz_owner' ) );
		$GLOBALS['zdz_test_user_meta']  = array();
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
	}

	/** Where an administrator chooses who gets which app: two entries of one name cannot be told apart. */
	public function test_two_parts_of_one_app_have_two_names_under_permissions(): void {
		$GLOBALS['zdz_test_filters']['zdz_register_apps'] = static function () {
			$app = static function ( array $c ) {
				return new class( $c ) implements \Zorderz\App_Interface {
					private $c;
					public function __construct( $c ) { $this->c = $c; }
					public function get_config(): array { return $this->c; }
					public function render_mobile_view( int $user_id ): void {}
				};
			};
			return array(
				$app( array( 'id' => 'zdz-media', 'nm' => 'Media', 'name' => 'Media' ) ),
				$app( array( 'id' => 'zdz-media-all', 'nm' => 'Media', 'name' => 'Media Library' ) ),
				$app( array( 'id' => 'zdz-est', 'nm' => 'Estimates', 'name' => 'Estimates and invoices' ) ),
				$app( array( 'id' => 'bare' ) ),
			);
		};
		$api = ( new ReflectionClass( 'ZDZ_Plugin_API' ) )->newInstanceWithoutConstructor();
		$this->assertSame( array( 'zdz-media' => 'Media', 'zdz-media-all' => 'Media Library', 'zdz-est' => 'Estimates', 'bare' => 'bare' ), $api->app_names() );
	}

	public function test_an_app_with_nothing_to_display_has_no_tile(): void {
		$GLOBALS['zdz_test_filters']['zdz_register_apps'] = static function () {
			return array(
				new ZDZ_Test_Tile_App( 'example-card', 'inline_widget', '<p>card</p>' ),
				new ZDZ_Test_Tile_App( 'example-none', 'inline_widget', null ),
				new ZDZ_Test_Tile_App( 'example-empty', 'inline_widget', '' ),
				new ZDZ_Test_Tile_App( 'example-page', 'ajax_html', null ),
			);
		};
		$api   = ZDZ_Plugin_API::get_instance();
		$cache = new ReflectionProperty( $api, 'apps' );
		$cache->setAccessible( true );
		$was = $cache->getValue( $api );
		$cache->setValue( $api, null );
		try {
			$ids = array_column( $api->get_user_app_configs( 31 ), 'id' );
		} finally {
			$cache->setValue( $api, $was );
		}
		sort( $ids );
		$this->assertSame( array( 'example-card', 'example-empty', 'example-page' ), $ids );
	}
}
