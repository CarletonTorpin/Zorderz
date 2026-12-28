<?php
/**
 * An estimate with a tax, on the real tables and with the real catalog: made, listed, printed, changed, turned into an
 * invoice, and paid. Nothing is connected: this is a business whose paper is this site's own. The figures are worked out by
 * hand beside them.
 *
 * @package Zorderz\Tests
 */

final class StatementsTaxTest extends ZDZ_Database_Case {

	public function set_up() {
		parent::set_up();
		self::charge( array( array( 'VAT', 19, true ), array( 'VAT', 7 ) ) );
		foreach ( array( 'Handbook' => 'VAT 7', 'Stamp' => 'none', 'Widget' => null ) as $name => $tax ) {
			$this->assertTrue( ZDZ_Item_Engine::save_item( array( 'display_name' => $name, 'aliases' => array( $name ), 'attributes' => null === $tax ? array() : array( 'tax' => $tax ) ) ) );
		}
		ZEST_Tax::flush();
	}

	public function tear_down() {
		parent::tear_down();
		ZDZ_Business_Profile::flush();
		ZDZ_Item_Engine::flush();
		ZEST_Tax::flush();
	}

	private static function charge( array $rates ): void {
		$rows = array();
		foreach ( $rates as $r ) {
			$rows[] = array( 'name' => $r[0], 'percent' => $r[1], 'usual' => $r[2] ?? false );
		}
		ZDZ_Business_Profile::set( array( 'tax' => array( 'rates' => $rows ) ) );
		ZEST_Tax::flush();
	}

	const LINES = array(
		array( 'description' => 'Widget', 'sub_description' => 'blue', 'quantity' => 2, 'unit_price' => 100.5 ),
		array( 'description' => 'Handbook', 'sub_description' => '', 'quantity' => 3, 'unit_price' => 33.33 ),
		array( 'description' => 'Stamp', 'sub_description' => '', 'quantity' => 1, 'unit_price' => 1 ),
	);

	private function made(): array {
		wp_set_current_user( $this->person( 'Alex Rivera', 'administrator', 'AR' ) );
		$r = ZEST_Dashboard::create_core( array( 'customer' => array( 'name' => 'Casey Example', 'email' => 'casey@example.com' ), 'customer_name' => 'Casey Example', 'customer_email' => 'casey@example.com', 'line_items' => self::LINES, 'notes' => '' ), get_current_user_id() );
		$this->assertTrue( $r['ok'], (string) ( $r['error'] ?? '' ) );
		return $this->row( (int) $r['row_id'] );
	}

	private function row( int $id, string $table = 'zest_estimates' ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( $table ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/** Where a unit of money is small, a tax has twelve digits: each column has to hold it. */
	public function test_a_large_sum_is_kept_to_the_unit(): void {
		ZDZ_Business_Profile::set( array( 'locale' => array( 'currency' => 'VND' ) ) );
		ZEST_Tax::flush();
		wp_set_current_user( $this->person( 'Alex Rivera', 'administrator', 'AR' ) );
		$r = ZEST_Dashboard::create_core( array( 'customer' => array( 'name' => 'Casey Example', 'email' => 'casey@example.com' ), 'customer_name' => 'Casey Example', 'customer_email' => 'casey@example.com', 'line_items' => array( array( 'description' => 'Widget', 'quantity' => 1, 'unit_price' => 950000000007 ) ) ), get_current_user_id() );
		$this->assertTrue( $r['ok'], (string) ( $r['error'] ?? '' ) );
		// 950,000,000,007 x 19% = 180,500,000,001.33
		$e = $this->row( (int) $r['row_id'] );
		$this->assertSame( array( 180500000001.0, 1130500000008.0 ), array( (float) $e['tax_amount'], ZEST_Doc_Renderer::row_total( $e ) ) );
		$i = $this->row( ZEST_Doc_Renderer::convert_estimate_to_invoice( (int) $e['id'] ), 'zest_invoices' );
		$this->assertSame( array( 180500000001.0, 1130500000008.0 ), array( (float) $i['tax_amount'], (float) $i['total_amount'] ) );
		$this->assertSame( 'paid', ZEST_Doc_Renderer::record_payment( (int) $i['id'], 1130500000008 )['status'] );
	}

	public function test_from_the_estimate_to_the_last_payment(): void {
		$e = $this->made();
		// 201.00 x 19% = 38.19; 99.99 x 7% = 7.00; the stamp has none. 301.99 + 45.19 = 347.18
		$this->assertSame( '45.19', number_format( (float) $e['tax_amount'], 2, '.', '' ) );
		$this->assertSame( 347.18, ZEST_Doc_Renderer::row_total( $e ) );
		$html = ZEST_Doc_Renderer::render_estimate( (int) $e['id'] );
		foreach ( array( 'VAT 19% on 201.00</span><span class="r">38.19', 'VAT 7% on 99.99</span><span class="r">7.00', '$347.18' ) as $w ) {
			$this->assertStringContainsString( $w, $html );
		}
		list( $docs ) = ZEST_Zana_Bridge::documents_for( 'Casey Example', get_current_user_id(), true, true );
		$this->assertSame( 347.18, $docs[0]['total'], 'the chat says what the paper says' );

		self::charge( array( array( 'VAT', 25, true ) ) );   // the percent changes before it is invoiced
		$i = $this->row( ZEST_Doc_Renderer::convert_estimate_to_invoice( (int) $e['id'] ), 'zest_invoices' );
		$this->assertSame( array( '347.18', '45.19' ), array( number_format( (float) $i['total_amount'], 2, '.', '' ), number_format( (float) $i['tax_amount'], 2, '.', '' ) ), 'the invoice is what the customer agreed to' );
		$this->assertStringContainsString( 'VAT 19% on 201.00', ZEST_Doc_Renderer::render_invoice( (int) $i['id'] ) );
		$p = ZEST_Doc_Renderer::record_payment( (int) $i['id'], 300 );
		$this->assertSame( array( 'partial', 47.18 ), array( $p['status'], $p['amount_due'] ) );
		$this->assertSame( 'paid', ZEST_Doc_Renderer::record_payment( (int) $i['id'], 47.18 )['status'] );
	}

	public function test_a_change_works_it_out_again(): void {
		$e     = $this->made();
		$lines = self::LINES;
		$lines[0]['quantity'] = 1;   // 100.50 x 19% = 19.095, so 19.10; and 7.00
		ZEST_Dashboard::store_update( (int) $e['id'], array( 'line_items' => $lines ), get_current_user_id(), $e );
		$now = $this->row( (int) $e['id'] );
		$this->assertSame( '26.10', number_format( (float) $now['tax_amount'], 2, '.', '' ) );
		$this->assertSame( 227.59, ZEST_Doc_Renderer::row_total( $now ), '100.50 + 99.99 + 1.00 + 26.10' );
		ZEST_Dashboard::store_update( (int) $e['id'], array( 'notes' => 'Ring twice.' ), get_current_user_id(), $now );
		$this->assertSame( '26.10', number_format( (float) $this->row( (int) $e['id'] )['tax_amount'], 2, '.', '' ), 'words change no figure' );
	}

	public function test_an_imported_estimate_keeps_its_own_figure(): void {
		wp_set_current_user( $this->person( 'Alex Rivera', 'administrator', 'AR' ) );
		$id = ZEST_Doc_Renderer::import_estimate( array( 'customer' => array( 'name' => 'Casey Example' ), 'items' => self::LINES, 'tax' => 12.34, 'number' => 'A-7' ) );
		$e  = $this->row( $id );
		$this->assertSame( 314.33, ZEST_Doc_Renderer::row_total( $e ) );
		ZEST_Dashboard::store_update( $id, array( 'line_items' => array( self::LINES[0] ) ), get_current_user_id(), $e );
		$this->assertSame( '12.34', number_format( (float) $this->row( $id )['tax_amount'], 2, '.', '' ) );
		$this->assertStringNotContainsString( 'VAT', ZEST_Doc_Renderer::render_estimate( $id ) );
	}

	public function test_a_business_without_taxes_writes_the_row_it_always_wrote(): void {
		self::charge( array() );
		$e = $this->made();
		$this->assertSame( array( '0.00', wp_json_encode( self::LINES ) ), array( number_format( (float) $e['tax_amount'], 2, '.', '' ), $e['items_json'] ) );
	}
}
