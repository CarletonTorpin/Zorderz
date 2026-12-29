<?php
/**
 * ZDZ_Money_Text: a price is told from a measurement, whatever currency the business bills in and whichever side of the
 * figure its sign stands on.
 */
use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';

final class MoneyTextTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		ZDZ_Business_Profile::flush();
	}

	private static function bills_in( string $currency, string $format = '1,234.56', string $sign = '' ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = array( 'locale' => array( 'currency' => $currency, 'number_format' => $format, 'currency_sign' => $sign ) );
		ZDZ_Business_Profile::flush();
	}

	/** @return array<string,array{0:string,1:string,2:string,3:string}> currency, format, the line, the line without prices */
	public function lines(): array {
		$in  = array(
			// a business that bills in dollars
			array( 'USD', '1,234.56', 'Lamp 12 x 24 $450', 'Lamp 12 x 24' ),
			array( 'USD', '1,234.56', 'Lamp 12 x 24 @ $1,250.00 = $2,500.00, white', 'Lamp 12 x 24, white' ),
			array( 'USD', '1,234.56', 'Shelf 24.50 $450 oak', 'Shelf 24.50 oak' ),
			array( 'USD', '1,234.56', 'Shelf $4.50/sq ft oak', 'Shelf oak' ),
			array( 'USD', '1,234.56', 'Shelf ($450) oak', 'Shelf oak' ),
			array( 'USD', '1,234.56', 'Shelf, 24 $ sign plates', 'Shelf, 24 $ sign plates' ),
			array( 'USD', '1,234.56', 'R 4, kr 12, 30 pcs', 'R 4, kr 12, 30 pcs' ),
			array( 'USD', '1,234.56', 'Table 450 USD fitted', 'Table fitted' ),
			array( 'USD', '1,234.56', "Lamp\n\$450 each\nTable", "Lamp\n each\nTable" ),
			// pounds
			array( 'GBP', '1,234.56', 'Table £1,250.00 fitted', 'Table fitted' ),
			array( 'GBP', '1,234.56', 'Table 300 x 500 £ 450', 'Table 300 x 500' ),
			array( 'GBP', '1,234.56', 'Table GBP 1,250 or $5', 'Table or' ),
			// rand: one letter
			array( 'ZAR', '1 234,56', 'LAMP 12 x 24 WHITE', 'LAMP 12 x 24 WHITE' ),
			array( 'ZAR', '1 234,56', 'SHELVER 3 [48" x 60"]', 'SHELVER 3 [48" x 60"]' ),
			array( 'ZAR', '1 234,56', 'Shelf 12 x 24, R 1 250,00', 'Shelf 12 x 24,' ),
			array( 'ZAR', '1 234,56', 'Shelf 12 x 24 @ R450 white', 'Shelf 12 x 24 white' ),
			array( 'ZAR', '1 234,56', 'Shelf R 12 x 24 white', 'Shelf R 12 x 24 white' ),
			array( 'ZAR', '1 234,56', 'Shelf R 450 900 x 1200', 'Shelf 900 x 1200' ),
			array( 'ZAR', '1 234,56', 'Shelf R 1 250 x 900', 'Shelf R 1 250 x 900' ),
			array( 'ZAR', '1 234,56', 'Shelf R 1 250,00 x 2', 'Shelf x 2' ),
			array( 'ZAR', '1 234,56', 'Shelf 24 R white', 'Shelf 24 R white' ),
			array( 'ZAR', '1 234,56', 'r 4 and FR30 stay', 'r 4 and FR30 stay' ),
			array( 'ZAR', '1,234.56', 'Shelf 12 x 24, R 1 250,00 oak', 'Shelf 12 x 24, oak' ),
			// kronor: usually after the figure
			array( 'SEK', '1 234,56', 'Shelf kr 1 250,00 fitted', 'Shelf fitted' ),
			array( 'SEK', '1 234,56', 'Shelf 1 250,00 kr fitted', 'Shelf fitted' ),
			array( 'SEK', '1 234,56', 'Shelf 1 250 kr 2 pcs', 'Shelf 2 pcs' ),
			array( 'SEK', '1 234,56', "Shelf 1\u{00A0}250,00\u{00A0}kr fitted", 'Shelf fitted' ),
			array( 'SEK', '1 234,56', 'Shelf 12 x 24 450 kr oak', 'Shelf 12 x 24 oak' ),
			array( 'SEK', '1 234,56', 'Shelf 12 x 24 kr 450 oak', 'Shelf 12 x 24 oak' ),
			array( 'SEK', '1 234,56', 'Shelf 900 x 1200 450 kr', 'Shelf 900 x 1200' ),
			array( 'SEK', '1 234,56', 'Krona 4, kranar 12', 'Krona 4, kranar 12' ),
			array( 'SEK', '1 234,56', 'Shelf 450:- kr, 450 kr/st', 'Shelf,' ),
			array( 'SEK', '1 234,56', 'Shelf 450:- oak', 'Shelf oak' ),
			array( 'SEK', '1 234,56', 'Shelf:- 12 x 24', 'Shelf:- 12 x 24' ),
			// euros, in both customs
			array( 'EUR', '1.234,56', 'Tisch 1.250,00 € montiert', 'Tisch montiert' ),
			array( 'EUR', '1.234,56', 'Tisch €1.250,00 montiert', 'Tisch montiert' ),
			array( 'EUR', '1.234,56', 'Tisch 1 250,00 € montiert', 'Tisch montiert' ),
			array( 'EUR', '1.234,56', 'Tisch 450,- € montiert', 'Tisch montiert' ),
			array( 'EUR', '1.234,56', 'Tisch € 450,- montiert', 'Tisch montiert' ),
			array( 'EUR', '1 234,56', 'Lampe € 1 250,00 blanche', 'Lampe blanche' ),
			array( 'EUR', '1 234,56', 'Lampe 1 250,00 € blanche', 'Lampe blanche' ),
			array( 'EUR', '1 234,56', 'Lampe 12 x 24 €450', 'Lampe 12 x 24' ),
			array( 'EUR', '1,234.56', 'Table €450 x 2', 'Table x 2' ),
			array( 'EUR', '1.234,56', 'Tisch 1.250 EUR, 12,5 cm', 'Tisch, 12,5 cm' ),
			// others
			array( 'BRL', '1.234,56', 'Mesa R$ 1.250,00 branca', 'Mesa branca' ),
			array( 'BRL', '1.234,56', 'Mesa R$450', 'Mesa' ),
			array( 'PLN', '1 234,56', 'Lampa 1 250,00 zł biała', 'Lampa biała' ),
			array( 'CHF', "1'234.56", "Tisch CHF 1'250.50 weiss", 'Tisch weiss' ),
			array( 'CHF', "1'234.56", "Tisch CHF 1\u{2019}250.50 weiss", 'Tisch weiss' ),
			array( 'JPY', '1,234.56', 'Shelf ¥125,000 fitted', 'Shelf fitted' ),
			array( 'JPY', '1,234.56', 'Shelf 300 x 500 white', 'Shelf 300 x 500 white' ),
		);
		$out = array();
		foreach ( $in as $c ) {
			$out[ $c[0] . ' ' . $c[1] . ': ' . $c[2] ] = $c;
		}
		return $out;
	}

	/** @dataProvider lines */
	public function test_prices_go_and_measurements_stay( string $currency, string $format, string $line, string $want ): void {
		self::bills_in( $currency, $format );
		$this->assertSame( $want, preg_replace( '/[ ]+$/m', '', ZDZ_Money_Text::without( $line ) ) );
		$this->assertSame( ZDZ_Money_Text::without( $line ), ZDZ_Money_Text::without( ZDZ_Money_Text::without( $line ) ), 'nothing more is found the second time' );
	}

	/** No size of any shape loses a figure in any currency, whatever stands around it. */
	public function test_no_size_is_ever_cut(): void {
		foreach ( array_merge( array_keys( ZDZ_Business_Profile::CURRENCY_SIGNS ), array( 'CHF', 'KWD', 'CZK', 'HUF' ) ) as $currency ) {
			foreach ( array_keys( ZDZ_Business_Profile::NUMBER_FORMATS ) as $format ) {
				self::bills_in( $currency, $format );
				foreach ( array( '12 x 24', '12x24', '12.5 x 24.25', '300 x 1200', '12" x 24"', '12,5 x 24,5 cm', "3' x 4'" ) as $size ) {
					foreach ( array( 'LAMP %s WHITE', 'Shelf R %s oak', 'RUNNER 3 [%s]', 'Lamp kr. %s', '2 %s Table', 'Lamp %s R', 'R%s' ) as $words ) {
						$line = sprintf( $words, $size );
						$this->assertSame( $line, ZDZ_Money_Text::without( $line ), "$currency $format" );
					}
				}
			}
		}
	}

	/** What the app itself writes is taken out again, in every currency and format, with a size before it and after it. */
	public function test_the_apps_own_amounts_are_always_found(): void {
		foreach ( array_merge( array_keys( ZDZ_Business_Profile::CURRENCY_SIGNS ), array( 'CHF', 'KWD' ) ) as $currency ) {
			foreach ( array_keys( ZDZ_Business_Profile::NUMBER_FORMATS ) as $format ) {
				self::bills_in( $currency, $format );
				foreach ( array( 0.5, 12, 450, 1250, 98765.4, 1234567 ) as $v ) {
					$money = ZDZ_Business_Profile::money( $v );
					$this->assertSame( 'Lamp 12 x 24 white', ZDZ_Money_Text::without( "Lamp 12 x 24 $money white" ), "$currency $money" );
					$this->assertSame( 'Lamp, 12 x 24', ZDZ_Money_Text::without( "Lamp $money, 12 x 24" ), "$currency $money" );
					$found = ZDZ_Money_Text::find( "Deposit $money." );
					$this->assertSame( array( (int) round( round( $v, 0 === ZDZ_Business_Profile::minor_digits() ? 0 : 2 ) * 100 ) ), array_column( $found, 'cents' ), "$currency $money" );
					$this->assertSame( 1, preg_match( '/^' . ZDZ_Money_Text::written() . '\z/', $money ), "$currency $money" );
				}
			}
		}
	}

	public function test_other_currencies_too_when_asked(): void {
		self::bills_in( 'USD' );
		$this->assertSame( 'Shelf €450 white', ZDZ_Money_Text::without( 'Shelf €450 white' ) );
		$this->assertSame( 'Shelf white', ZDZ_Money_Text::without( 'Shelf €450 white', true ) );
		$this->assertSame( 'Shelf white', ZDZ_Money_Text::without( 'Shelf 1,234.50 EUR white', true ) );
		$this->assertSame( 'CAD 12 x 24', ZDZ_Money_Text::without( 'CAD 12 x 24', true ) );
	}

	public function test_a_reader_of_dollars_reads_every_business(): void {
		self::bills_in( 'USD' );
		$this->assertSame( 'Deposit: 2.500 or €3', ZDZ_Money_Text::as_dollars( 'Deposit: 2.500 or €3' ), 'dollars: every byte as it was' );
		self::bills_in( 'GBP' );
		$this->assertSame( 'Deposit: $2,000 now, 50% later', ZDZ_Money_Text::as_dollars( 'Deposit: £2,000 now, 50% later' ) );
		$this->assertSame( 'Deposit $2.50k', ZDZ_Money_Text::as_dollars( 'Deposit £2.5k' ) );
		self::bills_in( 'EUR', '1.234,56' );
		$this->assertSame( 'Deposit: $2,000.50 due, 12.5% of 2,500', ZDZ_Money_Text::as_dollars( 'Deposit: 2.000,50 € due, 12,5% of 2.500' ) );
		$this->assertSame( 'due 1.12.2026 or 1/12', ZDZ_Money_Text::as_dollars( 'due 1.12.2026 or 1/12' ) );
		self::bills_in( 'SEK', '1 234,56' );
		$this->assertSame( 'Deposit: $2,000 due', ZDZ_Money_Text::as_dollars( 'Deposit: 2 000 kr due' ) );
	}

	/** @return array<int,array{0:string,1:int}> */
	public function figures(): array {
		return array( array( '1,234.50', 123450 ), array( '1.234,50', 123450 ), array( "1\u{00A0}234,50", 123450 ), array( '1 234.5', 123450 ), array( "1\u{2019}234", 123400 ), array( '2.000', 200000 ), array( '2,000', 200000 ), array( '7', 700 ), array( '0.05', 5 ), array( 'none', 0 ) );
	}

	/** @dataProvider figures */
	public function test_a_figure_is_read_however_it_is_grouped( string $figure, int $cents ): void {
		$this->assertSame( $cents, ZDZ_Money_Text::cents( $figure ) );
	}
}
