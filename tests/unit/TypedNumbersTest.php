<?php
/**
 * Money and quantities as a person types them, in the business's own number format ("1,234.56", "1.234,56", "1 234,56",
 * "1'234.56"): ZDZ_Business_Profile::read_number() and, on top of it, the Document desk's typed_cents() and typed_qty().
 *
 * The cases are in tests/js/support/typed-numbers.json; tests/js/typed-numbers.test.mjs holds the pages' script to the
 * same ones. What must never happen: a text read as another amount than the person meant.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-docs-gate.php';

final class TypedNumbersTest extends TestCase {

	/** @var array */
	private static $table = array();

	public static function setUpBeforeClass(): void {
		self::$table = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/js/support/typed-numbers.json' ), true );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	/** A business that writes numbers in one of the four formats. */
	private static function business( string $format, string $sign = '' ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array(
			'locale' => array( 'number_format' => $format, 'currency_sign' => '' !== $sign ? $sign : self::$table['formats'][ $format ]['sign'] ),
		);
		ZDZ_Business_Profile::flush();
	}

	/** Every case of one part of the table, once for each format it holds for. */
	private static function each_case( string $part ): iterable {
		foreach ( self::$table[ $part ] as list( $formats, $cases ) ) {
			foreach ( $formats as $format ) {
				self::business( $format );
				foreach ( $cases as $case ) {
					yield $format . ' ' . json_encode( $case[0], JSON_UNESCAPED_UNICODE ) => $case;
				}
			}
		}
	}

	public function test_the_table_covers_every_number_format(): void {
		$this->assertSame( array_keys( ZDZ_Business_Profile::NUMBER_FORMATS ), array_keys( self::$table['formats'] ) );
		foreach ( self::$table['formats'] as $format => $x ) {
			$this->assertSame( array( $x['decimal'], $x['thousands'] ), ZDZ_Business_Profile::NUMBER_FORMATS[ $format ], 'the marks of ' . $format );
			foreach ( array( 'amounts', 'quantities' ) as $part ) {
				$this->assertContains( $format, array_merge( ...array_column( self::$table[ $part ], 0 ) ), $part );
			}
		}
	}

	public function test_an_amount_as_typed(): void {
		$n = 0;
		foreach ( self::each_case( 'amounts' ) as $what => list( $typed, $plain, $cents ) ) {
			$this->assertSame( $plain, ZDZ_Business_Profile::read_number( $typed ), $what );
			$this->assertSame( $cents, ZEST_Docs_Gate::typed_cents( $typed ), $what );
			$n++;
		}
		$this->assertGreaterThan( 180, $n );
	}

	public function test_a_quantity_as_typed(): void {
		$n = 0;
		foreach ( self::each_case( 'quantities' ) as $what => list( $typed, $plain ) ) {
			$this->assertSame( $plain, ZEST_Docs_Gate::typed_qty( $typed ), $what );
			$n++;
		}
		$this->assertGreaterThan( 80, $n );
	}

	public function test_what_is_filled_in_reads_back_as_the_same_cents(): void {
		foreach ( array_keys( self::$table['formats'] ) as $format ) {
			self::business( $format );
			$comma = ',' === self::$table['formats'][ $format ]['decimal'];
			foreach ( self::$table['filled'] as list( $cents, $point, $with_comma ) ) {
				$this->assertSame( $point, ZEST_Docs_Gate::money( $cents ), 'stored with a point in every format' );
				$this->assertSame( $comma ? $with_comma : $point, ZDZ_Business_Profile::typed_number( $point ), $format );
			}
			for ( $i = 0; $i < 6000; $i++ ) {
				$cents = $i < 3000 ? $i : ( $i * 7919 * 1000003 ) % 100000000000;
				$box   = ZDZ_Business_Profile::typed_number( ZEST_Docs_Gate::money( $cents ) );
				if ( $cents !== ZEST_Docs_Gate::typed_cents( $box ) ) {
					$this->fail( "$format: $cents came back otherwise from \"$box\"" );
				}
				$qty = ( $i * 37 % 1000 ) . '.' . str_pad( (string) ( $i % 10000 ), 4, '0', STR_PAD_LEFT );
				if ( $qty !== ZEST_Docs_Gate::typed_qty( ZDZ_Business_Profile::typed_number( $qty ) ) ) {
					$this->fail( "$format: a quantity of $qty came back otherwise" );
				}
			}
			foreach ( array( '', '-', '2', '1.2.3', 'free', '12:30' ) as $text ) {
				$this->assertSame( $text, ZDZ_Business_Profile::typed_number( $text ), 'only a figure with a point is written anew' );
			}
		}
	}

	public function test_an_amount_that_is_stored_reads_the_same_in_every_format(): void {
		foreach ( array_keys( self::$table['formats'] ) as $format ) {
			self::business( $format, '$' );
			foreach ( array( '1234.50' => 123450, '0.05' => 5, '1,234' => 123400, '1.234,50' => null, '12,50' => null, '1.234' => null ) as $stored => $cents ) {
				$this->assertSame( $cents, ZEST_Docs_Gate::cents( (string) $stored ), $format . ' ' . $stored );
			}
			$this->assertSame( 1500, ZEST_Docs_Gate::line_cents( '1.5', 1000 ), $format );
			$this->assertNull( ZEST_Docs_Gate::line_cents( '1,5', 1000 ), $format );
		}
	}

	/** Every short text the table's pieces make: as many amounts, of the same cents, as the rules say, in each format. */
	public function test_every_short_text_is_read_by_the_same_rules_and_never_as_two_amounts(): void {
		$sweep = self::$table['sweep'];
		$texts = array();
		$last  = array( '' );
		for ( $n = 0; $n < $sweep['length']; $n++ ) {
			$next = array();
			foreach ( $last as $t ) {
				foreach ( $sweep['pieces'] as $piece ) {
					$next[] = $t . $piece;
				}
			}
			$last  = $next;
			$texts = array_merge( $texts, $next );
		}
		$first = array( array(), array() );   // what each text was read as in the formats before
		foreach ( $sweep['results'] as $format => $want ) {
			self::business( $format, '€' );
			$got = array( array( 0, 0 ), array( 0, 0 ) );
			foreach ( $texts as $i => $t ) {
				$qty  = ZEST_Docs_Gate::typed_qty( $t );
				$read = array( ZEST_Docs_Gate::typed_cents( $t ), null === $qty ? null : ZEST_Docs_Gate::line_cents( $qty, 10000 ) );
				if ( '1,234.56' === $format && $read[0] !== ZEST_Docs_Gate::cents( $t ) ) {
					$this->fail( 'a business with a decimal point reads as it always did: ' . json_encode( $t ) );
				}
				foreach ( $read as $k => $v ) {
					$got[ $k ][0] += null === $v ? 0 : 1;
					$got[ $k ][1]  = ( 31 * $got[ $k ][1] + ( null === $v ? 7 : 100000000011 + $v ) ) % 2147483629;
					if ( null === $v ) {
						continue;
					}
					if ( $v !== ( $first[ $k ][ $i ] ?? $v ) ) {
						$this->fail( json_encode( $t ) . ' is ' . $v . ' in ' . $format . ' and ' . $first[ $k ][ $i ] . ' in another format' );
					}
					$first[ $k ][ $i ] = $v;
				}
			}
			$this->assertSame( $want, array( 'amounts' => $got[0], 'quantities' => $got[1] ), $format );
		}
	}

	public function test_a_refusal_shows_how_this_business_writes_a_number(): void {
		foreach ( self::$table['formats'] as $format => $x ) {
			self::business( $format );
			$ours = '1,234.56' === $format;   // the sentences themselves are written for it
			$this->assertSame( $ours ? '' : ' Type it like ' . $x['example'] . '.', ZDZ_Business_Profile::type_it_like() );
			$this->assertSame( $ours ? '' : ' Type it like ' . $x['quantity'] . '.', ZDZ_Business_Profile::type_it_like( false ) );
			$this->assertNotNull( ZEST_Docs_Gate::typed_cents( $x['example'] ), 'the example can be typed' );
			$this->assertSame( '1.5', ZEST_Docs_Gate::typed_qty( $x['quantity'] ) );
		}
	}

	public function test_what_is_no_text_is_no_amount(): void {
		foreach ( array_keys( self::$table['formats'] ) as $format ) {
			self::business( $format );
			$this->assertSame( '', ZDZ_Business_Profile::read_number( null ) );
			$this->assertSame( '', ZDZ_Business_Profile::read_number( array( '5' ) ) );
			$this->assertSame( '12.5', ZDZ_Business_Profile::read_number( 12.5 ), 'a number is no typed text: its point is a point' );
			$this->assertSame( '1.234', ZDZ_Business_Profile::read_number( 1.234 ) );
			$this->assertNull( ZEST_Docs_Gate::typed_cents( "12\xff" ), 'not UTF-8' );
			$this->assertNull( ZEST_Docs_Gate::typed_cents( "1'234\xff" ) );
		}
		self::business( '1.234,56' );
		$this->assertSame( '12.3456', ZDZ_Business_Profile::read_number( '12,3456', 4 ), 'a rate with four places' );
		$this->assertNull( ZDZ_Business_Profile::read_number( '12,345', 4 ), 'three digits after the comma are neither thousands nor a rate' );
		$this->assertSame( '12.345', ZDZ_Business_Profile::read_number( '12,345', 4, false ), 'a measure has no thousands' );
		$this->assertNull( ZDZ_Business_Profile::read_number( '12,5', 0 ), 'a whole number has no decimals' );
	}
}
