<?php
/**
 * Large sums, as they are ordinary where a unit of money is small: a tax, a payment, a deposit limit, and a line of the Document
 * desk are exact to the smallest unit, and never below zero because a whole number was too small for them.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
foreach ( array( 'exact', 'tax', 'payment-plan', 'deposit-limit', 'docs-gate', 'desk', 'sale-form' ) as $zdz_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_f . '.php';
}

final class EstimateLargeSumsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		self::items( array() );
		self::money( 'USD' );
	}

	protected function tearDown(): void {
		self::items( null );
		zdz_test_deskpg_forget();
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_transients'], $GLOBALS['zdz_test_filters'] );
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
		ZEST_Deposit_Limit::reset();
	}

	/** The catalog as it was read, so that no database is asked. */
	private static function items( ?array $all ): void {
		$p = new ReflectionProperty( 'ZDZ_Item_Engine', 'items_cache' );
		$p->setAccessible( true );
		$p->setValue( null, $all );
	}

	private static function money( string $currency, array $rates = array(), bool $inside = false ): void {
		$rows = array_map( static function ( $r ) { return array( 'name' => $r[0], 'percent' => $r[1], 'usual' => true ); }, $rates );
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = array( 'locale' => array( 'currency' => $currency ), 'tax' => array( 'rates' => $rows, 'prices_include' => $inside ? 'yes' : '' ) );
		ZDZ_Business_Profile::flush();
		ZEST_Tax::flush();
		ZEST_Deposit_Limit::reset();
	}

	/** Product and quotient in long numbers, one digit at a time, to hold the answers against: [ whole, rest ] of $a x $b / $d, as texts of digits. */
	private static function by_hand( string $a, string $b, int $d ): array {
		$n = array_fill( 0, strlen( $a ) + strlen( $b ), 0 );
		foreach ( str_split( strrev( $a ) ) as $i => $x ) {
			foreach ( str_split( strrev( $b ) ) as $k => $y ) {
				$n[ $i + $k ] += (int) $x * (int) $y;
			}
		}
		for ( $i = 0, $c = 0, $m = count( $n ); $i < $m; $i++ ) {
			$c      += $n[ $i ];
			$n[ $i ] = $c % 10;
			$c       = intdiv( $c, 10 );
		}
		$out  = '';
		$rest = 0;
		foreach ( array_reverse( $n ) as $x ) {
			$rest = $rest * 10 + $x;
			$out .= intdiv( $rest, $d );
			$rest = $rest % $d;
		}
		return array( ltrim( $out, '0' ) ?: '0', $rest );
	}

	public function test_a_part_of_a_sum_is_exact(): void {
		$this->assertSame( array( '28', 11 ), self::by_hand( '25', '15', 13 ), 'the long numbers here: 375 / 13' );
		mt_srand( 11 );
		for ( $n = 0; $n < 4000; $n++ ) {
			$a = mt_rand( 0, 1 ) ? mt_rand( 0, 1000000 ) : mt_rand( 0, 90000000 ) * 1000000000 + mt_rand( 0, 999999999 );
			$b = mt_rand( 0, 1000000000 );
			$d = array( 7, 10000, 100000, 1000000000, 100000000000, mt_rand( 1, 90000000 ) * 1000000000 + 7 )[ mt_rand( 0, 5 ) ];
			if ( $a / $d * $b > 8e18 ) {
				continue;
			}
			list( $whole, $rest ) = self::by_hand( (string) $a, (string) $b, $d );
			$up                   = $rest >= $d - $rest ? 1 : 0;
			$this->assertSame( array( $whole, (string) ( (int) $whole + $up ), '-' . $whole ), array( (string) ZEST_Exact::floor( $a, $b, $d ), (string) ZEST_Exact::round( $a, $b, $d ), 0 === (int) $whole ? '-0' : (string) ZEST_Exact::floor( -$a, $b, $d ) ), "$a x $b / $d" );
		}
		$this->assertSame( array( 1, 0, -1, 0 ), array( ZEST_Exact::round( 5, 1, 10 ), ZEST_Exact::round( 4, 1, 10 ), ZEST_Exact::round( -5, 1, 10 ), ZEST_Exact::round( 5, 1, 0 ) ), 'half up, away from nothing; and nothing of nothing' );
		$this->assertSame( 15900, ZEST_Exact::round( 205800, 7750, 100000, 100 ), 'in whole hundreds, rounded once' );
	}

	/** What the taxes on one line of this many units come to. */
	private static function tax( float $price, string $type = 'none', float $value = 0.0 ): array {
		$got = ZEST_Tax::rows( ZEST_Tax::stamp( array( array( 'description' => 'Machine', 'quantity' => 1, 'unit_price' => $price ) ) ), $type, $value );
		return array( array_column( $got['rows'], 'tax' ), $got['added'], array_column( $got['rows'], 'net' ) );
	}

	public function test_a_tax_at_any_sum(): void {
		self::money( 'VND', array( array( 'VAT', 10 ) ) );
		foreach ( array( 950000000.0, 9300000000.0, 123456789012.0, 9000000000005.0, 45000000000000.0 ) as $sum ) {
			$net = (int) ( $sum * 100 );
			$tax = intdiv( intdiv( $net, 100 ) + 5, 10 ) * 100;
			$this->assertSame( array( array( $tax ), $tax, array( $net ) ), self::tax( $sum ), number_format( $sum ) );
		}
		self::money( 'IDR', array( array( 'PPN', 11 ) ) );
		$this->assertSame( 9900000000000 + 3, self::tax( 900000000000.27 )[1], 'to the smallest unit: 99,000,000,000.0297' );
		self::money( 'COP', array( array( 'IVA', 19 ), array( 'Local', 0.966 ) ) );
		$this->assertSame( array( 19000000000000, 966000000000 ), self::tax( 1000000000000.0 )[0], 'two of them, one with three decimals' );
		$this->assertSame( array( 17100000000000, 869400000000 ), self::tax( 1000000000000.0, 'percent', 10.0 )[0], 'less ten percent' );
		$this->assertSame( array( 18999999999981, 965999999999 ), self::tax( 1000000000000.0, 'amount', 1.0 )[0], 'less one unit' );
		self::money( 'VND', array( array( 'VAT', 10 ) ), true );
		$this->assertSame( array( array( 100000000000000 ), 0, array( 1000000000000000 ) ), self::tax( 11000000000000.0 ), 'with the tax inside the price' );
		$this->assertSame( -9500000000, ZEST_Payment_Plan::tax_rows( array( array( -95000000000, array( array( 'VAT', 10000 ) ) ) ) )[0][3], 'money off takes as much off' );
	}

	public function test_small_sums_come_to_what_they_came_to(): void {
		$plain = static function ( int $sub, int $discount, int $dv, int $rate ): int {   // every line is taxed alike here, so it is one part of one sum
			$exact = $dv > 0 ? $sub * $rate * ( 10000 - $dv ) : ( $sub - $discount ) * $rate * 10000;
			return ( $exact < 0 ? -1 : 1 ) * intdiv( abs( $exact ) + 500000000, 1000000000 );
		};
		mt_srand( 5 );
		for ( $n = 0; $n < 6000; $n++ ) {
			$rate  = array( 19000, 7750, 8875, 5000, 20000, 9975 )[ mt_rand( 0, 5 ) ];
			$taxed = array();
			$sub   = 0;
			for ( $i = mt_rand( 1, 6 ); $i > 0; $i-- ) {
				$c       = mt_rand( 0, 7 ) ? mt_rand( 1, 5000000 ) : -mt_rand( 1, 20000 );
				$sub    += $c;
				$taxed[] = array( $c, array( array( 'VAT', $rate ) ) );
			}
			$dv  = mt_rand( 0, 2 ) ? 0 : mt_rand( 1, 5000 );
			$off = $dv > 0 || $sub <= 0 || mt_rand( 0, 1 ) ? 0 : mt_rand( 1, $sub );
			$this->assertSame( $plain( $sub, $off, $dv, $rate ), ZEST_Payment_Plan::tax_rows( $taxed, $sub, $off, $dv )[0][3], json_encode( array( $taxed, $sub, $off, $dv ) ) );
		}
	}

	public function test_payments_limits_and_the_sale_form(): void {
		$parts = array( array( 'percent' => 33.33, 'when' => 'sign' ), array( 'percent' => 33.33, 'when' => 'start' ), array( 'rest' => true, 'when' => 'done' ) );
		$total = 1000000000000000;   // ten thousand billion units
		ZEST_Deposit_Limit::set( ZEST_Deposit_Limit::none() );
		$this->assertSame( array( 333300000000000, 333300000000000, 333400000000000 ), array_column( ZEST_Payment_Plan::split( $parts, $total, $total ), 'cents' ) );
		ZEST_Deposit_Limit::set( array( 'rate_bp' => 1000, 'cap_cents' => null, 'whole' => false, 'source' => 'house' ) );
		$this->assertSame( 100000000000000, ZEST_Deposit_Limit::limit_cents( $total ) );
		$this->assertSame( 12, ZEST_Deposit_Limit::limit_cents( 129 ), 'never over it: 12.9 is 12' );
		$tax = new ReflectionMethod( 'ZEST_Sale_Form', 'tax_cents' );
		$tax->setAccessible( true );
		$this->assertSame( 19000000000000, $tax->invoke( null, array(), array( array( 100000000000000, array( array( 'VAT', 19000 ) ) ) ), 100000000000000 ) );
		$this->assertSame( 17100000000000, $tax->invoke( null, array( 'discount_value' => 10 ), array( array( 100000000000000, array( array( 'VAT', 19000 ) ) ) ), 100000000000000 ) );
	}

	public function test_a_line_of_the_desk(): void {
		$this->assertSame( 1000000000000 * 9999 + 999900000000, ZEST_Docs_Gate::line_cents( '9999.9999', 1000000000000 ) );
		$this->assertSame( 150000000000000002, ZEST_Docs_Gate::line_cents( '1.5', 100000000000000001 ), 'half of an odd one goes up' );
		$this->assertNull( ZEST_Docs_Gate::line_cents( '999999', 100000000000000 ), 'more than a whole number holds is no amount' );
		$this->assertSame( 1050, ZEST_Docs_Gate::line_cents( '1.05', 1000 ) );
		$this->assertSame( array( '1250000000.00' ), array_column( ZEST_Desk::row_lines( array( array( 'description' => 'Machine', 'quantity' => 1, 'unit_price' => 1250000000 ) ) ), 'rate' ), 'a price of ten digits is that price, not nothing' );
	}

	/** A column that is too narrow keeps its highest number in place of the sum, and says nothing. */
	public function test_every_column_for_money_holds_such_a_sum(): void {
		$n = 0;
		foreach ( array( 'estimate/includes/class-zest-db.php', 'analytics/includes/class-zana-ledger-store.php', 'surveys/includes/class-zsv-db.php', 'stock/includes/class-zstock-db.php', 'commission/db/migrate-1.0.0.php', 'leads/app.php' ) as $file ) {
			preg_match_all( '/^\s*(?!score)(\w+) decimal\((\d+),\s*2\)/im', (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $file ), $m, PREG_SET_ORDER );
			$this->assertNotEmpty( $m, $file );
			foreach ( $m as list( , $column, $digits ) ) {
				$this->assertGreaterThanOrEqual( 15, (int) $digits, $file . ': ' . $column );
				$n++;
			}
		}
		$this->assertGreaterThan( 30, $n );
	}
}
