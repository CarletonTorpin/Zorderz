<?php
/**
 * The invoice a site keeps itself, emailed and marked paid from its estimate (ZEST_Own_Invoice): what is owed, and the rules
 * its three requests keep, read in the source beside the ones the estimate's own email keeps.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-own-invoice.php';

final class EstimateOwnInvoiceTest extends TestCase {

	public function test_what_is_owed_is_never_below_nothing(): void {
		$this->assertSame( 352.5, ZEST_Own_Invoice::owed( array( 'total_amount' => '352.50', 'amount_paid' => '0.00' ) ) );
		$this->assertSame( 0.1, ZEST_Own_Invoice::owed( array( 'total_amount' => '100.30', 'amount_paid' => '100.20' ) ) );
		$this->assertSame( 0.0, ZEST_Own_Invoice::owed( array( 'total_amount' => '100', 'amount_paid' => '120' ) ) );
		$this->assertSame( 0.0, ZEST_Own_Invoice::owed( array() ) );
	}

	public function test_every_request_asks_who_it_is_first_and_a_letter_goes_only_where_it_was_read(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-own-invoice.php' );
		foreach ( array( 'ajax_preview', 'ajax_send', 'ajax_paid' ) as $f ) {
			$body = substr( $src, (int) strpos( $src, "function {$f}(): void {" ), 160 );
			$this->assertMatchesRegularExpression( '/\{\s*list\( [^)]*\) = self::asked\(\);/', $body, $f );
		}
		$asked = substr( $src, (int) strpos( $src, 'function asked(' ), 700 );
		$this->assertStringContainsString( "ZEST_Access::load_owned( 'id', true )", $asked );
		$this->assertStringContainsString( 'ZEST_Sheet::own_invoice( $est )', $asked );
		$this->assertStringContainsString( 'self::here()', $asked, 'never beside a billing system or the Document desk' );
		$send = substr( $src, (int) strpos( $src, 'function ajax_send(' ), 1800 );
		$this->assertLessThan( strpos( $send, 'ZEST_Own_Mail::deliver' ), strpos( $send, 'strcasecmp( $to, $l[\'to\'] )' ) );
		$this->assertLessThan( strpos( $send, 'ZEST_Own_Mail::deliver' ), strpos( $send, "'just_sent'" ) );
	}
}
