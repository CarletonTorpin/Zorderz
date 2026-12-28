<?php
/**
 * The statements of the price list's versions, and the one that lets another address service try again.
 *
 * @package Zorderz\Tests
 */

final class StatementsPriceListsTest extends ZDZ_Database_Case {

	/** One family with these prices, written the way a pack writes it. */
	private function book( array $prices, string $slug ): void {
		$variants = $rows = $costs = array();
		foreach ( $prices as $sku => $p ) {
			$variants[] = array( 'sku' => $sku, 'family' => 'sample_shelves', 'kind' => 'part', 'label' => 'Shelf ' . $sku . ' “A”', 'uom' => 'each' );
			$rows[]     = array( 'sku' => $sku, 'price' => $p );
			$costs[]    = array( 'sku' => $sku, 'cost' => $p / 2 );
		}
		ZDZ_Price_Book::pack_snapshot();
		$said = ZDZ_Price_Book::pack_apply( array(
			'catalog' => array( 'price_book' => array( 'families' => array( array( 'key' => 'sample_shelves', 'label' => 'Sample shelves' ) ), 'variants' => $variants ) ),
			'pricing' => array( 'price_book' => array( 'version' => $slug, 'families' => array(), 'prices' => $rows ) ),
			'costs'   => array( 'price_book' => array( 'costs' => $costs ) ),
		), $slug );
		$this->assertStringStartsWith( 'Price book applied', $said[0] );
		$this->end_of_request();
	}

	private function end_of_request(): void {
		ZDZ_Item_Engine::flush();
		ZDZ_Price_Book::flush();
		ZDZ_Price_Book_Versions::look();
		ZDZ_Price_Book_Versions::mark( '' );
	}

	public function test_versions_are_kept_read_and_brought_back(): void {
		$this->book( array( 'S-1' => 100, 'S-2' => 200 ), 'first' );
		$this->book( array( 'S-1' => 110.5, 'S-3' => 300 ), 'second' );
		$this->end_of_request();
		$rows = ZDZ_Price_Book_Versions::rows();
		$this->assertSame( array( 'second', 'first' ), array_column( $rows, 'note' ), 'one for each list, none for a request that changed nothing' );
		$this->assertSame( array( 'price' => 1, 'added' => 1, 'removed' => 1, 'cost' => 1 ), json_decode( $rows[0]['changed'], true ) );
		$this->assertSame( '2', (string) $rows[0]['item_count'] );

		$first = ZDZ_Price_Book_Versions::one( (int) $rows[1]['id'] );
		$this->assertIsArray( $first, 'whole, with every letter' );
		$this->assertSame( '', ZDZ_Price_Book_Versions::bring_back( (int) $rows[1]['id'] ) );
		$this->end_of_request();
		$this->assertSame( array( 100.0, 200.0, null ), array( ZDZ_Price_Book::price( 'S-1' ), ZDZ_Price_Book::price( 'S-2' ), ZDZ_Price_Book::price( 'S-3' ) ) );
		$this->assertSame( 50.0, (float) ZDZ_Price_Book::cost( 'S-1' ) );
		$this->assertSame( array( 'back', 'pack', 'pack' ), array_column( ZDZ_Price_Book_Versions::rows(), 'how' ) );
	}

	public function test_only_so_many_are_kept(): void {
		$this->book( array( 'S-1' => 100 ), 'first' );
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE `' . ZDZ_Price_Book_Versions::table() . '` SET id = id + %d', ZDZ_Price_Book_Versions::KEEP ) );
		$wpdb->insert( ZDZ_Price_Book_Versions::table(), array( 'id' => 1, 'made_at' => '2026-01-01 00:00:00', 'body' => '{}' ) );
		$this->book( array( 'S-1' => 101 ), 'second' );
		$this->assertNotContains( '1', array_map( 'strval', array_column( ZDZ_Price_Book_Versions::rows(), 'id' ) ) );
		$this->assertNull( ZDZ_Price_Book_Versions::one( 1 ) );
	}

	public function test_another_address_service_may_try_again(): void {
		global $wpdb;
		$row = static function ( string $a, string $status ): array {
			return array( 'addr_hash' => sha1( $a ), 'address_raw' => $a, 'address_norm' => $a, 'status' => $status, 'attempts' => 'ok' === $status ? 0 : 2, 'lat' => 1.5, 'lng' => 2.5, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00', 'last_attempt_at' => '2026-01-01 00:00:00' );
		};
		foreach ( array( 'a' => 'ok', 'b' => 'retry', 'c' => 'unresolvable' ) as $a => $status ) {
			$wpdb->insert( ZDZ_Geocoder::table(), $row( $a, $status ) );
		}
		ZDZ_Geocoder::forget_failures();
		$this->assertSame( array( 'a' ), $wpdb->get_col( 'SELECT address_raw FROM `' . ZDZ_Geocoder::table() . '`' ) );
	}
}
