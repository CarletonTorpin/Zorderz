<?php
/**
 * What a business tells Zorderz about itself on the front (ZDZ_Setup), without a database: the words a price is known by,
 * money as somebody types it, which part counts as done, and that nobody else is told of it. The rest, with real tables,
 * is tests/integration/FrontSetupTest.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$root = dirname( __DIR__, 2 );
require_once $root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $root . '/zorderz/inc/class-zdz-site-clock.php';
require_once $root . '/zorderz/inc/class-zdz-home-start.php';
require_once $root . '/zorderz/inc/class-zdz-setup.php';

if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return (string) ( $GLOBALS['zdz_test_options']['timezone_string'] ?? 'UTC' ); }
}
if ( ! function_exists( 'get_locale' ) ) {
	function get_locale() { return (string) ( $GLOBALS['zdz_test_options']['locale_is'] ?? 'en_US' ); }
}

final class SetupTest extends TestCase {

	private $options;
	private $caps;

	protected function setUp(): void {
		$this->options                  = $GLOBALS['zdz_test_options'] ?? array();
		$this->caps                     = $GLOBALS['zdz_test_user_caps'] ?? array();
		$GLOBALS['zdz_test_options']    = array();
		$GLOBALS['zdz_test_user_caps'][1] = array( 'manage_options' );
		$GLOBALS['zdz_test_user_caps'][2] = array( 'read' );
		ZDZ_Business_Profile::flush();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options']   = $this->options;
		$GLOBALS['zdz_test_user_caps'] = $this->caps;
		ZDZ_Business_Profile::flush();
	}

	private static function words( string $name ): array {
		return array_column( ZDZ_Setup::forms( $name ), 'value' );
	}

	public function test_one_of_it_and_several_of_it_are_one_thing(): void {
		foreach ( array(
			'Shelves'     => array( 'shelves', 'shelf' ),
			'TV mount'    => array( 'tv mount', 'tv mounts' ),
			'Light switches' => array( 'light switches', 'light switch' ),
			'Battery'     => array( 'battery', 'batteries' ),
			'Box'         => array( 'box', 'boxes' ),
			'Half'        => array( 'half', 'halves' ),
			'Handyman hours' => array( 'handyman hours', 'handyman hour' ),
			'Glass'       => array( 'glass', 'glasses' ),
			'Gas'         => array( 'gas', 'gases' ),
			'Bus'         => array( 'bus', 'buses' ),
			'Valves'      => array( 'valves', 'valve' ),
			'Eaves'       => array( 'eaves', 'eave' ),
			'Bookshelf'   => array( 'bookshelf', 'bookshelves' ),
		) as $name => $want ) {
			$got = self::words( $name );
			sort( $got );
			sort( $want );
			$this->assertSame( $want, $got, $name );
		}
		$this->assertSame( array( 'word_boundary' ), array_values( array_unique( array_column( ZDZ_Setup::forms( 'Door' ), 'match_mode' ) ) ), 'whole words only: "Door" is not in "doorbell"' );
		$this->assertSame( array( 'line 40' ), self::words( 'Line 40' ), 'a number has no plural' );
	}

	public function test_money_is_read_as_people_type_it(): void {
		foreach ( array( '150' => 150.0, '$150' => 150.0, ' 85.5 ' => 85.5, '1,250' => 1250.0, '$1,250.00' => 1250.0, '.5' => 0.5, '0' => 0.0 ) as $t => $want ) {
			$this->assertSame( $want, ZDZ_Setup::amount( (string) $t ), (string) $t );
		}
		foreach ( array( '', 'abc', '15x', '-5', '1.2.3', '12,34', '150.555', '12345678901', null, array( '5' ) ) as $t ) {
			$this->assertNull( ZDZ_Setup::amount( $t ), (string) json_encode( $t ) );
		}
	}

	public function test_an_item_is_recognized_by_its_own_words_and_no_more(): void {
		$item = array( 'display_name' => 'TV mount', 'aliases' => ZDZ_Setup::forms( 'TV mount' ) );
		$this->assertTrue( ZDZ_Setup::says_only( ' TV  Mounts ', $item ) );
		$this->assertFalse( ZDZ_Setup::says_only( 'fix the TV mount bracket', $item ) );
		$this->assertFalse( ZDZ_Setup::says_only( '', $item ) );
	}

	/** The name is asked for once, before the first email, and only of a business that never said one. */
	public function test_who_has_said_a_name_is_not_asked_for_it(): void {
		$this->assertFalse( ZDZ_Setup::named() );
		foreach ( array( array( 'identity' => array( 'trading_name' => 'Oak Street Handyman' ) ), array( 'identity' => array( 'legal_name' => 'Oak Street LLC' ) ), array( 'contact' => array( 'phone' => '555-0142' ) ) ) as $p ) {
			$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = $p;
			$this->assertTrue( ZDZ_Setup::named(), (string) json_encode( $p ) );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'identity' => array( 'trading_name' => '  ' ) );
		$this->assertFalse( ZDZ_Setup::named(), 'spaces are no name' );
	}

	public function test_a_part_is_done_when_something_is_in_it(): void {
		$done = static function (): array {
			ZDZ_Business_Profile::flush();
			return array_keys( array_filter( array_column( ZDZ_Setup::parts(), 'done', 'key' ) ) );
		};
		$this->assertSame( array( 'business', 'address', 'logo', 'prices', 'pay', 'clock' ), array_column( ZDZ_Setup::parts(), 'key' ) );
		$this->assertSame( array(), $done() );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array(
			'identity'  => array( 'trading_name' => 'Oak Street Handyman' ),
			'contact'   => array( 'address' => array( 'locality' => 'Springfield' ) ),
			'brand'     => array( 'logo' => array( 'square' => array( 'dark' => 'https://example.com/l.png' ) ) ),
			'documents' => array( 'payment_methods' => array( 'Check', '', 7, array( 'x' ) ) ),
		);
		$GLOBALS['zdz_test_options']['timezone_string'] = 'America/Chicago';
		$this->assertSame( array( 'business', 'address', 'logo', 'pay', 'clock' ), $done() );
		$says = array_column( ZDZ_Setup::parts(), 'says', 'key' );
		$this->assertSame( array( 'Oak Street Handyman', 'Springfield', 'Check, 7' ), array( $says['business'], $says['address'], $says['pay'] ) );
	}

	public function test_only_who_may_set_the_business_up_hears_of_it(): void {
		$day = array( 'steps' => array( array( 'key' => 'estimate' ) ) );
		$this->assertSame( array( 'estimate' ), array_column( ZDZ_Setup::say( $day, 2 )['steps'], 'key' ) );
		$this->assertNull( ZDZ_Setup::for_js( 2 ) );
		$all = ZDZ_Setup::say( $day, 1 )['steps'];
		$this->assertCount( 7, $all );
		foreach ( array_slice( $all, 1 ) as $s ) {
			$this->assertSame( array( $s['key'], false ), array( $s['screen'], isset( $s['url'] ) ), 'every part is a screen of the app: no step leads into the backend' );
		}
		$this->assertSame( 'nonsense', ZDZ_Setup::say( 'nonsense', 1 ) );
	}

	/** Each part has its screen, and each word the screens use is there. */
	public function test_the_screens_and_the_words_are_all_there(): void {
		$js = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/assets/js/zdz-setup.js' );
		foreach ( array_column( ZDZ_Setup::parts(), 'key' ) as $key ) {
			$this->assertMatchesRegularExpression( '/^    ' . $key . ': function \(/m', $js );
		}
		$m = new ReflectionMethod( ZDZ_Setup::class, 'words' );
		$m->setAccessible( true );
		$words = $m->invoke( null );
		$used  = $js . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/assets/js/zdz-home.js' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/assets/js/app.js' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/assets/js/new.js' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/assets/js/sheet.js' );
		preg_match_all( '/\bT\.([a-zA-Z]+)/', $js, $asks );
		foreach ( array_unique( $asks[1] ) as $w ) {
			$this->assertArrayHasKey( $w, $words );
		}
		foreach ( array_keys( $words ) as $w ) {
			$this->assertSame( 1, preg_match( '/(?:\bT|\bt|\.text)\.' . $w . '\b/', $used ), "nobody says \"$w\"" );
		}
	}
}
