<?php
/**
 * The invoice cards of Charts and Chat: a discount on the whole invoice, which the billing system says as an
 * amount below zero, is money off, and the tax beside it is the tax.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

/**
 * In processes of their own: the classes loaded here are ones other tests look for.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class InvoiceDiscountCardsTest extends TestCase {

	private static function invoice(): array {
		$m = static function ( string $v ): array { return array( 'amount' => $v, 'code' => 'USD' ); };
		return array(
			'invoice_number' => '9024', 'organization' => 'Example Customer', 'create_date' => '2026-01-05', 'v3_status' => 'sent',
			'amount' => $m( '967.50' ), 'outstanding' => $m( '967.50' ), 'paid' => $m( '0.00' ), 'discount_value' => '10', 'discount_total' => $m( '-100.00' ),
			'lines' => array( array( 'name' => 'Lamp', 'description' => '', 'qty' => '2', 'unit_cost' => $m( '500.00' ), 'amount' => $m( '1000.00' ) ) ),
		);
	}

	/** @dataProvider cards */
	public function test_the_discount_is_money_off_and_the_tax_is_the_tax( string $file, string $class, array $args ): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $file;
		$shape = new ReflectionMethod( $class, 'shape' );
		$shape->setAccessible( true );
		$t = $shape->invoke( null, self::invoice(), ...$args )['totals'];
		$this->assertSame( array( 1000.0, 100.0, 67.5, 967.5 ), array( $t['subtotal'], $t['discount'], $t['tax'], $t['total'] ) );
	}

	public static function cards(): array {
		return array(
			'Charts' => array( 'charts/includes/class-zch-invoice-doc.php', 'ZCH_Invoice_Doc', array( true ) ),
			'Chat'   => array( 'analytics/includes/class-zana-invoice-doc.php', 'ZANA_Invoice_Doc', array( 'invoice', true ) ),
		);
	}
}
