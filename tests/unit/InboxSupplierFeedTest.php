<?php
/**
 * The inbox's supplier-order reader and its compose helpers — every decision that is pure:
 *
 *   - which senders may stand for a supplier (never the business's own domain, a whole free-mail domain or a
 *     public suffix);
 *   - what counts as an order number (a strict shape: never a phone, a year, a date or a quantity) and the digits
 *     an order is matched on;
 *   - what a line keeps: only allow-listed product and colour words, so a customer or job name never rides along;
 *     with no catalog words supplied, a line keeps no product label at all;
 *   - the Vault documents an email may carry, the sent-mail topic words, and the person/topic split.
 *
 * Made-up data: example.com / example.test addresses, made-up numbers.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'has_filter' ) ) {
	function has_filter( $hook ) { return isset( $GLOBALS['zdz_test_filters'][ $hook ] ); }
}

require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-enrich.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-supplier-feed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-compose.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-gatekeeper.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-zana-bridge.php';

if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
}

final class InboxSupplierFeedTest extends TestCase {

	/** The database as it was before the test. */
	private $db = null;

	protected function setUp(): void {
		self::profile( array() );
		$this->db        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() { // an empty one: no catalog
			public $prefix = 'wp_';
			public function __call( $name, $args ) { return in_array( $name, array( 'get_results', 'get_col' ), true ) ? array() : null; }
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_options']['zdz_business_profile'] );
		$GLOBALS['wpdb'] = $this->db;
		ZDZ_Business_Profile::flush();
	}

	/** The Business Profile as this site stored it. */
	private static function profile( array $stored ): void {
		$GLOBALS['zdz_test_options']['zdz_business_profile'] = $stored;
		ZDZ_Business_Profile::flush();
	}

	/* ── the supplier list ────────────────────────────────────────────── */

	public function test_senders_are_cleaned_and_own_or_wide_domains_refused(): void {
		$s = ZIB_Supplier_Feed::normalize_senders( array( 'Orders@Example-Supplier.test', 'example-hardware.test', 'not an address', 'x@', '' ) );
		$this->assertSame( array( 'orders@example-supplier.test', '@example-hardware.test' ), $s );

		// one person at a mail service everybody uses is a sender like any other, so a real service stands here with a made-up name
		$r = ZIB_Supplier_Feed::normalize_senders(
			array( '@example.com', 'sales@example.com', 'x@mail.example.com', 'gmail.com', '@outlook.com', 'co.uk', 'c.s@gmail.com', '@example.co.uk' ),
			array( 'example.com' )
		);
		$this->assertSame( array( 'c.s@gmail.com', '@example.co.uk' ), $r, 'own domain, whole free-mail domains and public suffixes are refused' );
	}

	public function test_sender_matching_is_exact_or_by_domain(): void {
		$s = array( 'orders@example-supplier.test', '@example-hardware.test' );
		$this->assertTrue( ZIB_Supplier_Feed::sender_matches( 'orders@example-supplier.test', $s ) );
		$this->assertFalse( ZIB_Supplier_Feed::sender_matches( 'sales@example-supplier.test', $s ) );
		$this->assertTrue( ZIB_Supplier_Feed::sender_matches( 'noreply@mail.example-hardware.test', $s ) );
		$this->assertFalse( ZIB_Supplier_Feed::sender_matches( 'x@notexample-hardware.test', $s ) );
		$this->assertFalse( ZIB_Supplier_Feed::sender_matches( 'x@example-hardware.test.evil.test', $s ) );
		$this->assertFalse( ZIB_Supplier_Feed::sender_matches( '', $s ) );
	}

	public function test_too_wide_domains(): void {
		foreach ( array( 'gmail.com', 'any.gmail.com', 'orange.fr', 'yahoo.co.uk', 'co.uk', 'k12.zz.us' ) as $d ) {
			$this->assertTrue( ZIB_Supplier_Feed::too_wide( $d ), $d );
		}
		foreach ( array( 'example.de', 'mail.supplier.example', 'example.co.uk' ) as $d ) {
			$this->assertFalse( ZIB_Supplier_Feed::too_wide( $d ), $d );
		}
	}

	/* ── order numbers ────────────────────────────────────────────────── */

	public function test_order_numbers_have_a_strict_shape(): void {
		$this->assertTrue( ZIB_Supplier_Feed::ref_shape_ok( 'SO-10422' ) );
		$this->assertTrue( ZIB_Supplier_Feed::ref_shape_ok( '10422' ) );
		$this->assertTrue( ZIB_Supplier_Feed::ref_shape_ok( 'INV00012345' ) );
		$this->assertFalse( ZIB_Supplier_Feed::ref_shape_ok( 'SAMPLE-4410' ), 'a word is not a number' );
		$this->assertFalse( ZIB_Supplier_Feed::ref_shape_ok( '555-555-0100' ), 'a phone number' );
		$this->assertFalse( ZIB_Supplier_Feed::ref_shape_ok( '2026' ), 'a year' );
		$this->assertFalse( ZIB_Supplier_Feed::ref_shape_ok( '2026-10-16' ), 'a date' );
		$this->assertFalse( ZIB_Supplier_Feed::ref_shape_ok( '120' ), 'too few digits: a quantity' );
	}

	public function test_refs_read_numbers_and_rank_orders_first(): void {
		$r = ZIB_Supplier_Feed::refs( "Invoice INV-7781 for your order\nOrder #10422 has shipped\nCall 555-555-0100" );
		$this->assertSame( array( 'order', 'invoice' ), array_column( $r, 'kind' ) );
		$this->assertSame( array( '10422', '7781' ), array_column( $r, 'core' ) );
		$this->assertSame( array(), ZIB_Supplier_Feed::refs( 'Order 1000 boxes today' ), 'a number followed by a unit is a quantity' );
		$this->assertSame( array(), ZIB_Supplier_Feed::refs( 'So 1000 are left' ), 'short keywords count only in capitals' );
	}

	public function test_core_of_matches_the_same_order_however_written(): void {
		$this->assertSame( '10422', ZIB_Supplier_Feed::core_of( 'SO-10422' ) );
		$this->assertSame( '10422', ZIB_Supplier_Feed::core_of( '10422-01' ), 'a split shipment' );
		$this->assertSame( '12345', ZIB_Supplier_Feed::core_of( 'INV00012345' ) );
		$this->assertSame( '100155', ZIB_Supplier_Feed::core_of( '1001-55' ) );
		$this->assertSame( '202610422', ZIB_Supplier_Feed::core_of( 'SO-2026-10422' ), 'the year stays in' );
	}

	/* ── lines: product words come from the catalog ───────────────────── */

	public function test_a_line_keeps_only_allow_listed_words(): void {
		$allow = array( 'lamp', 'desk', 'box', 'gray' );
		$this->assertSame( 'desk lamp gray', ZIB_Supplier_Feed::product_words_only( 'Desk-Lamp for Jordan-Residence, gray', $allow, array( 'box' ) ) );
		$this->assertSame( '', ZIB_Supplier_Feed::product_words_only( 'box', $allow, array( 'box' ) ), 'a unit noun alone is not a label' );
	}

	public function test_lines_in_three_shapes(): void {
		$allow = array( 'lamp', 'desk', 'shelf', 'white' );
		$l     = ZIB_Supplier_Feed::lines( "Desk Lamp Box x 3\n2 x White Shelf\n4 cases of desk lamp 12\" x 2'\nTotal due 100.00", $allow, array() );
		$this->assertCount( 3, $l );
		$this->assertSame( array( 'desk lamp', 3.0, 'box' ), array( $l[0]['description'], $l[0]['qty'], $l[0]['unit'] ) );
		$this->assertSame( array( 'white shelf', 2.0 ), array( $l[1]['description'], $l[1]['qty'] ) );
		$this->assertSame( "desk lamp 12\"x2'", $l[2]['description'] );
	}

	public function test_a_size_keeps_the_units_it_was_written_with(): void {
		$this->assertSame( "12\"x2'", ZIB_Supplier_Feed::size_of( "Shelf 12\" x 2'" ) );
		$this->assertSame( "12\"x2'", ZIB_Supplier_Feed::size_of( 'Shelf 12in x 2 ft, white' ) );
		$this->assertSame( '12"x24"', ZIB_Supplier_Feed::size_of( 'Sign 12" x 24" white' ) );
		$this->assertSame( '120x80 cm', ZIB_Supplier_Feed::size_of( 'Poster 120 x 80 cm' ) );
		$this->assertSame( '120x80 cm', ZIB_Supplier_Feed::size_of( 'Poster 120 cm x 80 cm' ) );
		$this->assertSame( '2.5x10 m', ZIB_Supplier_Feed::size_of( 'Banner 2.5 x 10 m' ) );
		$this->assertSame( '10x20', ZIB_Supplier_Feed::size_of( 'Table 10x20 delivered' ), 'no units written: none added' );
		$this->assertSame( '', ZIB_Supplier_Feed::size_of( 'Lamp box x 3' ) );
	}

	public function test_without_catalog_words_a_line_keeps_no_product_label(): void {
		$l = ZIB_Supplier_Feed::lines( "Sample Product for Riley Example x 3\n2 x Black Gizmo", null, null );
		$this->assertSame( array( 'black' ), array( $l[0]['description'] ?? '' ), 'only the colour survives; names never ride along' );
	}

	public function test_catalog_words_arrive_by_filter(): void {
		$GLOBALS['zdz_test_filters']['zib_supplier_product_words'] = function ( $w ) { return array_merge( (array) $w, array( 'Gizmo', 'not a word!' ) ); };
		$words = ZIB_Supplier_Feed::product_words();
		$this->assertContains( 'gizmo', $words );
		$this->assertContains( 'black', $words, 'the everyday colours stay' );
		$this->assertNotContains( 'not a word!', $words );
	}

	public function test_a_business_adds_its_own_colours(): void {
		$this->assertNotContains( 'teal', ZIB_Enrich::colour_words() );
		$GLOBALS['zdz_test_filters']['zib_colour_words'] = function ( $w ) { return array_merge( (array) $w, array( 'Teal', 'two words' ) ); };
		$this->assertContains( 'teal', ZIB_Enrich::colour_words() );
		$this->assertNotContains( 'two words', ZIB_Enrich::colour_words() );
		$f = self::products( 'Sample Lamp Box in Teal × 2' );
		$this->assertSame( array( 'sample lamp box', 2.0, 'boxes', 'Teal' ), array( $f[0]['label'], $f[0]['qty'], $f[0]['unit'], $f[0]['raw_span'] ) );
	}

	/** The product facts of a text. */
	private static function products( string $text ): array {
		return array_values( array_filter( ZIB_Enrich::extract_facts( $text, '' ), function ( $f ) { return 'product' === $f['kind']; } ) );
	}

	public function test_a_line_item_says_its_colour_and_its_size_as_written(): void {
		$f = self::products( "Order #10422\nSample Shelf Case in White × 3 12\" x 2'" );
		$this->assertSame( array( 3.0, 'cases', '10422', "White 12\"\u{00D7}2'" ), array( $f[0]['qty'], $f[0]['unit'], $f[0]['ref'], $f[0]['raw_span'] ) );
		$f = self::products( 'Poster Box × 4 120 x 80 cm' );
		$this->assertSame( "120\u{00D7}80 cm", $f[0]['raw_span'] );
	}

	public function test_money_is_read_in_the_business_s_own_currency(): void {
		$money = function ( $text ) {
			$out = array();
			foreach ( ZIB_Enrich::extract_facts( $text, '' ) as $f ) {
				if ( 'money' === $f['kind'] ) {
					$out[] = array( $f['amount'], $f['currency'] );
				}
			}
			return $out;
		};
		$this->assertSame( array( array( 1234.56, 'USD' ), array( 75.0, 'USD' ) ), $money( 'Total $1,234.56, of which $75 is shipping. £20 is not ours.' ) );
		self::profile( array( 'locale' => array( 'currency' => 'GBP' ) ) );
		$this->assertSame( array( array( 20.0, 'GBP' ) ), $money( 'Total £20, not $75.' ) );
	}

	public function test_message_key_is_one_way_and_stable(): void {
		$a = ZIB_Supplier_Feed::message_key( 3, md5( 'x' ), '<abc@example.test>' );
		$b = ZIB_Supplier_Feed::message_key( 4, md5( 'y' ), '<ABC@example.test>' );
		$this->assertSame( $a, $b, 'the RFC Message-ID makes two copies one message' );
		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $a );
	}

	/* ── compose + sent-mail topics ───────────────────────────────────── */

	public function test_vault_documents_on_an_email_are_normalized(): void {
		$d = ZIB_Compose::normalize_docs( '[{"id":4,"how":"link","days":30},{"id":4},{"id":0},{"id":9,"how":"zip","days":7}]' );
		$this->assertSame( array(
			array( 'id' => 4, 'how' => 'link', 'days' => 30 ),
			array( 'id' => 9, 'how' => 'attach', 'days' => 14 ),
		), $d );
		$many = array();
		for ( $i = 1; $i <= 9; $i++ ) {
			$many[] = array( 'id' => $i );
		}
		$this->assertCount( ZIB_Compose::MAX_DOCS, ZIB_Compose::normalize_docs( $many ) );
	}

	public function test_a_private_document_is_named_only_by_its_kind(): void {
		$this->assertSame( 'PDF, 1.5 MB', ZIB_Compose::kind_and_size( 'application/pdf', 1572864 ) );
		$this->assertSame( 'PDF, 922 KB', ZIB_Compose::kind_and_size( 'application/pdf', 943718 ) );
		$this->assertSame( 'image', ZIB_Compose::kind( 'image/x-unknown' ) );
	}

	public function test_topic_terms_and_boolean(): void {
		$this->assertSame( array( 'sam', 'invoice' ), ZIB_Gatekeeper::topic_terms( "Sam's invoices" ) );
		$this->assertSame( array( 'morgan' ), ZIB_Gatekeeper::topic_terms( "Morgan's" ) );
		$this->assertSame( '+sam* +invoice*', ZIB_Gatekeeper::topic_boolean( array( 'sam', 'invoice', 'x' ) ) );
		$this->assertSame( '', ZIB_Gatekeeper::topic_boolean( array() ) );
	}

	public function test_person_and_topic_are_split_only_on_a_known_person(): void {
		$known = function ( $name ) { return 'jordan blake' === $name || 'jordan' === $name; };
		$this->assertSame( array( 'jordan blake', 'lamp photos' ), ZIB_Zana_Bridge::split_person_topic( 'jordan blake lamp photos', $known ) );
		$this->assertSame( array(), ZIB_Zana_Bridge::split_person_topic( 'casey lamp', $known ), 'nobody known: no split' );
		$this->assertSame( array(), ZIB_Zana_Bridge::split_person_topic( 'jordan', $known ), 'a single word is never split' );
	}
}
