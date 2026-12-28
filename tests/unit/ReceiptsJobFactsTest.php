<?php
/**
 * Receipts: a looked-up invoice's lines become a receipt's facts (ZRCPT_Receipt::job_facts()).
 *
 *   - the unit count is the one the invoice states: quantities, a count written in a line's own words, a stated total;
 *     never labour, a discount, a fee, a size or a link;
 *   - the count by kind is given only when the catalog's kinds make up the whole of it, each with a unit word of its own;
 *   - removing a photo rewrites the gallery and the number in the link down to it.
 *
 * Loads the real ZRCPT_Receipt without booting it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $u ) { return (string) $u; }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}
// The app's own small helpers (app.php), answered from $GLOBALS['zdz_test_rcpt'].
if ( ! function_exists( 'zrcpt_receipt_item_tag' ) ) {
	function zrcpt_receipt_item_tag(): string { return (string) ( $GLOBALS['zdz_test_rcpt']['tag'] ?? '' ); }
}
if ( ! function_exists( 'zrcpt_catalog_has_kinds' ) ) {
	function zrcpt_catalog_has_kinds(): bool { return ! empty( $GLOBALS['zdz_test_rcpt']['kinds'] ); }
}
if ( ! function_exists( 'zrcpt_count_classify' ) ) {
	function zrcpt_count_classify( string $text ): string {
		foreach ( (array) ( $GLOBALS['zdz_test_rcpt']['kinds'] ?? array() ) as $id => $word ) {
			if ( false !== stripos( $text, rtrim( (string) $word, 's' ) ) ) {
				return (string) $id;
			}
		}
		return '';
	}
}
if ( ! function_exists( 'zrcpt_unit_noun' ) ) {
	function zrcpt_unit_noun( bool $plural = false ): string { return $plural ? 'units' : 'unit'; }
}
if ( ! function_exists( 'zrcpt_count_phrase' ) ) {
	function zrcpt_count_phrase( string $id, $n ): string {
		$word = (string) ( $GLOBALS['zdz_test_rcpt']['nouns'][ $id ] ?? ( $GLOBALS['zdz_test_rcpt']['kinds'][ $id ] ?? 'units' ) );
		return $n . ' ' . ( 1 === $n ? rtrim( $word, 's' ) : $word );
	}
}

final class ReceiptsJobFactsTest extends TestCase {

	/** @var ZRCPT_Receipt */
	private $receipts;
	private $db;

	public static function setUpBeforeClass(): void {
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/';
		foreach ( array( 'sanitize', 'finalize', 'writer', 'receipt-builder', 'invoice-reader' ) as $c ) {
			require_once $dir . 'class-zrcpt-' . $c . '.php';
		}
		if ( ! class_exists( 'ZRCPT_Receipt' ) ) {
			require_once $dir . 'class-zrcpt-receipt.php';
		}
	}

	protected function setUp(): void {
		$this->db                 = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']          = new ZDZ_Test_Empty_DB(); // a site with no catalog table yet
		$GLOBALS['zdz_test_rcpt'] = array();
		$this->receipts           = ( new ReflectionClass( 'ZRCPT_Receipt' ) )->newInstanceWithoutConstructor();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_rcpt'] );
		$GLOBALS['wpdb'] = $this->db;
		if ( class_exists( 'ZDZ_Item_Engine', false ) ) {
			ZDZ_Item_Engine::flush();
		}
	}

	private function facts( array $lines ): array {
		return $this->receipts->job_facts( $lines, '12 Example Lane, Springfield' );
	}

	/** @return array<string,array{0:array,1:int}> */
	public function counts(): array {
		return array(
			'quantities add up'         => array( array( array( 'name' => 'Lamps', 'qty' => '12' ), array( 'name' => 'Shelves', 'qty' => '4' ) ), 16 ),
			'a count in the words'      => array( array( array( 'name' => '', 'description' => '(4) units. White.', 'qty' => '1' ) ), 4 ),
			'two packs of four'         => array( array( array( 'name' => '(4) units', 'qty' => '2' ) ), 8 ),
			'a stated total wins'       => array( array( array( 'name' => 'Units', 'description' => 'Total of 24 units, all sides', 'qty' => '1' ), array( 'name' => 'Units, north side', 'qty' => '9' ) ), 24 ),
			'a total of something else' => array( array( array( 'name' => 'Rail', 'description' => 'total of 180 linear metres', 'qty' => '1' ) ), 1 ),
			'labour is not a unit'      => array( array( array( 'name' => 'Installation of the lamps', 'qty' => '1' ), array( 'name' => 'Lamps', 'qty' => '5' ) ), 5 ),
			'a discount is not a unit'  => array( array( array( 'name' => 'Discount', 'description' => 'total of 99 units', 'qty' => '1' ), array( 'name' => 'Lamps', 'qty' => '5' ) ), 5 ),
			'a size is not a count'     => array( array( array( 'name' => '12x24 lamp', 'qty' => '3' ) ), 3 ),
			'a link line'               => array( array( array( 'name' => 'Receipt - Link', 'description' => 'https://example.com/receipt/a-b-c-d/', 'qty' => '1' ) ), 0 ),
			'no lines'                  => array( array(), 0 ),
		);
	}

	private static function sold( string $name, $qty, float $each = 100.0, string $text = '' ): array {
		return array( 'name' => $name, 'description' => $text, 'qty' => (string) $qty, 'unit_cost' => array( 'amount' => sprintf( '%.2f', $each ) ), 'amount' => array( 'amount' => sprintf( '%.2f', $each * (float) $qty ) ) );
	}

	/** Lines, the units, what is listed as done. */
	public function options_and_returns(): array {
		return array(
			'an option nobody took'                 => array( array( self::sold( 'Lamp', 10 ), self::sold( '(4) Lamps, large', 0 ) ), 10, array( 'Lamp' ) ),
			'two taken back'                        => array( array( self::sold( 'Lamp', 10 ), self::sold( 'Lamp', -2 ) ), 8, array( 'Lamp' ) ),
			'a pack of four taken back'             => array( array( self::sold( 'Lamp', 10 ), self::sold( '(4) Lamps, large', -1 ) ), 6, array( 'Lamp' ) ),
			'one credited at its own price'         => array( array( self::sold( 'Lamp', 3 ), self::sold( 'Lamp', 1, -100.0 ) ), 2, array( 'Lamp' ) ),
			'a price lowered is no unit'            => array( array( self::sold( 'Lamp', 3 ), self::sold( 'Goodwill', 1, -20.0 ) ), 3, array( 'Lamp' ) ),
			'never below none'                      => array( array( self::sold( 'Lamp', 1 ), self::sold( 'Lamp', -4 ) ), 0, array( 'Lamp' ) ),
			'two and a half'                        => array( array( self::sold( 'Shelf by the yard', 2.5 ) ), 2.5, array( 'Shelf by the yard' ) ),
			'"fee" is not in "coffee"'              => array( array( self::sold( 'Coffee table', 3 ) ), 3, array( 'Coffee table' ) ),
			'"tip" is not in "multiple"'            => array( array( self::sold( 'Multiple-shelf unit', 5 ) ), 5, array( 'Multiple-shelf unit' ) ),
			'"tax" is not in "taxi"'                => array( array( self::sold( 'Taxi stand cover', 2 ) ), 2, array( 'Taxi stand cover' ) ),
			'a fee and a tip are no units'          => array( array( self::sold( 'Lamp', 2 ), self::sold( 'Service fee', 1 ), self::sold( 'Tip', 1 ) ), 2, array( 'Lamp' ) ),
		);
	}

	/** @dataProvider options_and_returns */
	public function test_a_receipt_states_what_was_done( array $lines, $count, array $done ): void {
		$f = $this->facts( $lines );
		$this->assertSame( $count, $f['count'] );
		$this->assertSame( $done, ZRCPT_Receipt_Builder::work_items( $lines ) );
	}

	public function test_what_is_taken_back_comes_off_its_own_kind(): void {
		$GLOBALS['zdz_test_rcpt'] = array( 'kinds' => array( 'lamp' => 'lamps', 'shelf' => 'shelves' ) );
		$f = $this->facts( array( self::sold( 'Lamps', 8 ), self::sold( 'Shelves', 4 ), self::sold( 'Shelves', -1 ), self::sold( 'Oak lamps', -20 ), self::sold( 'Lamps', 0, 100.0, '(12)' ) ) );
		$this->assertSame( 3, $f['count'], 'more lamps came back than were sold: none, and the shelves keep theirs' );
		$f = $this->facts( array( self::sold( 'Lamps', 8 ), self::sold( 'Shelves', 4 ), self::sold( 'Shelves', -1 ) ) );
		$this->assertSame( array( 11, array( '8 lamps', '3 shelves' ) ), array( $f['count'], $f['parts'] ) );
	}

	public function test_a_named_item_stays_a_unit_whatever_its_text_mentions(): void {
		$GLOBALS['zdz_test_rcpt'] = array( 'kinds' => array( 'lamp' => 'lamps' ) );
		$this->assertSame( 2, $this->facts( array( self::sold( 'Lamp', 2, 100.0, 'tax and labor included' ) ) )['count'] );
		$this->assertSame( 0, $this->facts( array( self::sold( 'Work', 1, 100.0, 'Installation of the lamps' ), self::sold( 'Lamp discount', 1, 100.0 ) ) )['count'], 'flat labour and a discount are none' );
	}

	/** @dataProvider counts */
	public function test_the_count_is_the_invoices_own( array $lines, int $count ): void {
		$f = $this->facts( $lines );
		$this->assertSame( $count, $f['count'] );
		$this->assertSame( $count > 0 ? $count . ( 1 === $count ? ' unit' : ' units' ) : '', $f['count_words'] );
		$this->assertFalse( $f['picture'] );
	}

	public function test_the_count_by_kind_only_when_it_is_the_whole(): void {
		$GLOBALS['zdz_test_rcpt'] = array( 'kinds' => array( 'lamp' => 'lamps', 'shelf' => 'shelves' ) );
		$lines = array( array( 'name' => 'Lamps', 'qty' => '8' ), array( 'name' => 'Shelves', 'qty' => '4' ) );
		$this->assertSame( array( '8 lamps', '4 shelves' ), $this->facts( $lines )['parts'] );
		$this->assertSame( 12, $this->facts( $lines )['count'] );

		$one = array( array( 'name' => 'Lamps', 'qty' => '8' ), array( 'name' => 'Lamps, tall', 'qty' => '4' ) );
		$this->assertSame( array(), $this->facts( $one )['parts'], 'one kind is the total itself' );

		$stated   = $lines;
		$stated[] = array( 'name' => 'Lamps', 'description' => 'total of 14 units', 'qty' => '1' );
		$this->assertSame( 14, $this->facts( $stated )['count'] );
		$this->assertSame( array(), $this->facts( $stated )['parts'], 'kinds that do not make the stated total are left out' );

		$GLOBALS['zdz_test_rcpt']['nouns'] = array( 'lamp' => 'units', 'shelf' => 'units' );
		$this->assertSame( array(), $this->facts( $lines )['parts'], '"8 units and 4 units" would say nothing' );
	}

	public function test_an_empty_catalog_gives_the_total_only(): void {
		$f = $this->facts( array( array( 'name' => 'Lamps', 'qty' => '8' ), array( 'name' => 'Shelves', 'qty' => '4' ) ) );
		$this->assertSame( array(), $f['parts'] );
		$this->assertSame( '12 units', $f['count_words'] );
		$this->assertSame( 'units', $f['units'] );
	}

	public function test_a_built_page_keeps_its_photos_in_step(): void {
		$r = ZRCPT_Receipt_Builder::build( $this->facts( array( array( 'name' => 'Lamps', 'qty' => '8' ) ) ) + array(
			'install_date' => 'March 3rd, 2026',
			'photo_urls'   => array( 'https://example.com/a.jpg', 'https://example.com/b.jpg', 'https://example.com/c.jpg' ),
		) );
		$html    = ZRCPT_Finalize::sanitize( (string) base64_decode( $r['html_base64'] ) );
		$extract = new ReflectionMethod( 'ZRCPT_Receipt', 'extract_receipt_photos' );
		$rewrite = new ReflectionMethod( 'ZRCPT_Receipt', 'rewrite_receipt_photos' );
		$extract->setAccessible( true );
		$rewrite->setAccessible( true );
		$this->assertSame( array( 'https://example.com/a.jpg', 'https://example.com/b.jpg', 'https://example.com/c.jpg' ), $extract->invoke( $this->receipts, $html ) );
		$this->assertStringContainsString( '<span class="photo-count">3</span>', $html );
		$two = (string) $rewrite->invoke( $this->receipts, $html, array( 'https://example.com/c.jpg', 'https://example.com/a.jpg' ) );
		$this->assertSame( array( 'https://example.com/c.jpg', 'https://example.com/a.jpg' ), $extract->invoke( $this->receipts, $two ) );
		$this->assertStringContainsString( '<span class="photo-count">2</span>', $two );
		$this->assertStringContainsString( 'Completed for this job: 8 units.', $two, 'nothing else changes' );
	}
}
