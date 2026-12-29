<?php
/**
 * The Document desk's screens work out amounts, line totals and the reference themselves while a person types. These are
 * the cases both sides are held to (tests/js/support/desk-vectors.json): here the server's rules, in
 * tests/js/desk-rules.test.mjs the script's.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

final class EstimateDeskRulesAgreeTest extends TestCase {

	private const APP = '/zorderz-apps/apps/estimate/includes/';

	/** @var array */
	private static $cases = array();

	public static function setUpBeforeClass(): void {
		self::$cases = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/js/support/desk-vectors.json' ), true );
	}

	protected function setUp(): void {
		foreach ( array( 'class-zest-docs-gate.php', 'class-zest-desk.php' ) as $file ) {
			if ( ! is_file( dirname( __DIR__, 2 ) . self::APP . $file ) ) {
				$this->markTestSkipped( 'The desk\'s server side is not in this build.' );
			}
			require_once dirname( __DIR__, 2 ) . self::APP . $file;
		}
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-doc-conventions.php';
		}
		ZDZ_Doc_Conventions::flush();
	}

	protected function tearDown(): void {
		if ( class_exists( 'ZDZ_Doc_Conventions' ) ) {
			unset( $GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] );
			ZDZ_Doc_Conventions::flush();
		}
	}

	public function test_an_amount_as_typed(): void {
		$this->assertNotEmpty( self::$cases['cents'] );
		foreach ( self::$cases['cents'] as list( $typed, $cents ) ) {
			$this->assertSame( $cents, ZEST_Docs_Gate::cents( $typed ), json_encode( $typed ) );
		}
	}

	public function test_a_line_in_minor_units(): void {
		foreach ( self::$cases['line_cents'] as list( $qty, $rate, $cents ) ) {
			$this->assertSame( $cents, ZEST_Docs_Gate::line_cents( $qty, $rate ), $qty . ' x ' . $rate );
		}
	}

	/** A currency without cents: what has some is refused, and a line comes to a whole unit. */
	public function test_a_currency_without_cents(): void {
		if ( ! function_exists( 'wp_parse_url' ) ) {
			function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
		}
		if ( ! function_exists( 'wp_timezone_string' ) ) {
			function wp_timezone_string() { return 'UTC'; }
		}
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => 'JPY', 'number_format' => '1,234.56', 'currency_sign' => '' ) );
		ZDZ_Business_Profile::flush();
		foreach ( self::$cases['whole']['typed'] as list( $typed, $cents ) ) {
			$this->assertSame( $cents, ZEST_Docs_Gate::typed_cents( $typed ), json_encode( $typed ) );
		}
		foreach ( self::$cases['whole']['line_cents'] as list( $qty, $rate, $cents ) ) {
			$this->assertSame( $cents, ZEST_Docs_Gate::line_cents( $qty, $rate ), $qty . ' x ' . $rate );
		}
		$this->assertSame( ' Type it like 1,234.', ZDZ_Business_Profile::type_it_like() );
		$this->assertSame( '', ZDZ_Business_Profile::type_it_like( false ), 'a quantity may have decimals' );
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	/** The highest price and total: 100,000 and 1,000,000 dollars, and what that comes to, to a power of ten, in smaller money. */
	public function test_the_highest_amounts_follow_the_currency(): void {
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			$this->markTestSkipped( 'The test above loads it.' );
		}
		$max = static function ( string $currency ): array {
			$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => $currency ) );
			ZDZ_Business_Profile::flush();
			return array( ZEST_Desk::money_max( 'line' ) / 100, ZEST_Desk::money_max( 'total' ) / 100 );
		};
		foreach ( array( 'USD', 'EUR', 'GBP', 'CHF', 'KWD', 'QQQ' ) as $c ) {
			$this->assertSame( array( 100000, 1000000 ), $max( $c ), $c );
		}
		$this->assertSame( array( 1000000, 10000000 ), $max( 'SEK' ) );
		$this->assertSame( array( 10000000, 100000000 ), $max( 'JPY' ) );
		$this->assertSame( array( 10000000, 100000000 ), $max( 'INR' ) );
		$this->assertSame( array( 100000000, 1000000000 ), $max( 'KRW' ) );
		$this->assertSame( array( 1000000000, 10000000000 ), $max( 'VND' ), 'the most the store keeps' );
		$GLOBALS['zdz_test_filters']['zest_desk_money_ceiling'] = static function ( $cents, $which ) { return 'line' === $which ? 500 : PHP_INT_MAX; };
		$this->assertSame( array( 5, 10000000000 ), $max( 'USD' ), 'a site may set its own, never above the store\'s' );
		unset( $GLOBALS['zdz_test_filters']['zest_desk_money_ceiling'], $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	public function test_the_reference(): void {
		$db              = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {   // a site with an empty catalogue: the words come from the document conventions alone
			public $prefix = 'wp_';
			public function prepare( $sql, ...$args ) {
				return $sql;
			}
			public function get_var( $sql ) {
				return null;
			}
		};
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			ZDZ_Item_Engine::flush();
		}
		$got    = array();
		$wanted = array();
		$told   = array();
		foreach ( array( 'reference', 'reference_coded' ) as $which ) {
			$rules = self::$cases[ $which ]['rules'];
			$GLOBALS['zdz_test_options'][ ZDZ_Doc_Conventions::OPTION ] = array(
				'reference_code' => ( empty( $rules['coded'] ) ? array( 'write_template' => $rules['write'] ) : array() ) + array( 'separator' => $rules['sep'], 'categories' => array_column( $rules['words'], 1, 0 ) ),
			);
			ZDZ_Doc_Conventions::flush();
			foreach ( self::$cases[ $which ]['cases'] as list( $customer, $lines, $want ) ) {
				$got[]    = ZEST_Desk::suggest_reference( $customer, $lines );
				$wanted[] = $want;
			}
			$of = new ReflectionMethod( 'ZEST_Desk', 'reference_rules' );
			$of->setAccessible( true );
			$told[] = array( $of->invoke( null ), $rules + array( 'coded' => false ) );
		}
		$GLOBALS['wpdb'] = $db;
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			ZDZ_Item_Engine::flush();
		}
		$this->assertSame( $wanted, $got );
		foreach ( $told as list( $says, $rules ) ) {
			$this->assertSame( $rules, $says, 'the page is told what the server goes by' );
		}
	}
}
