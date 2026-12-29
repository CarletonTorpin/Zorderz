<?php
/**
 * Receipts: every receipt's page and record are made by one class (ZRCPT_Writer), on this site.
 *
 *   - whoever wrote them, the words are escaped, and every link and photo address is checked to be a web address;
 *   - the photos stand in the generator's order, in the shape photo removal and reordering rewrite, and the page
 *     survives the receipt sanitizer;
 *   - how to reach the business is printed only as far as the business has set it;
 *   - the generator builds here, after every photo passed the house check, and asks the Ai only for an uploaded invoice.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}

$zrcpt_wr_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/';
require_once $zrcpt_wr_dir . 'class-zrcpt-sanitize.php';
require_once $zrcpt_wr_dir . 'class-zrcpt-writer.php';
unset( $zrcpt_wr_dir );

final class ReceiptsWriterTest extends TestCase {

	private static function words(): array {
		return array(
			'address_short' => '12 Example Lane',
			'headline'      => 'We completed 12 units at your home.',
			'unit_summary'  => '12 units',
			'sections'      => array( array( 'heading' => 'What was done', 'items' => array( 'Fitted every unit', 'Checked each fixing' ) ) ),
		);
	}

	private static function src( string $rel ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/' . $rel );
	}

	/* ── the page ─────────────────────────────────────────────────────────── */

	public function test_the_page_escapes_the_words_and_places_the_checked_photos(): void {
		$w             = self::words();
		$w['headline'] = '<script>alert(1)</script> Done';
		$html          = ZRCPT_Writer::page( $w, array(
			'heading'       => 'Completed Work',
			'install_date'  => 'March 3rd, 2026',
			'photo_urls'    => array( 'https://example.com/a.jpg', 'javascript:alert(2)', 'https://example.com/b.jpg' ),
			'invoice_links' => array( '1001' => 'https://example.com/i/1#/link/x' ),
			'closing_line'  => 'Thank you',
		) );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertSame( 2, substr_count( $html, 'class="gallery-item"' ), 'only web addresses become photos' );
		$this->assertLessThan( strpos( $html, 'b.jpg' ), strpos( $html, 'a.jpg' ), 'in the generator\'s order' );
		$this->assertStringNotContainsString( 'View invoice #1001', $html, 'a single invoice link is the invoice panel\'s' );
		$this->assertStringContainsString( 'Thank you', $html );
		$this->assertStringContainsString( 'Work completed: March 3rd, 2026', $html );
		// photo remove/reorder rewrites the gallery with this pattern
		$this->assertMatchesRegularExpression( '/<div class="gallery">.*?<\/div>(\s*<div class="gallery-note">)/s', $html );

		$two = ZRCPT_Writer::page( $w, array( 'invoice_links' => array( '1001' => 'https://example.com/1', '1002' => 'https://example.com/2' ) ) );
		$this->assertStringContainsString( 'View invoice #1002', $two, 'a receipt covering several invoices lists each' );
		$one = ZRCPT_Writer::page( $w, array( 'invoice_links' => array( '1001' => 'https://example.com/1', '1002' => 'javascript:x' ) ) );
		$this->assertStringNotContainsString( 'javascript:x', $one );
	}

	public function test_a_page_without_photos_has_no_gallery_and_no_link_to_one(): void {
		$html = ZRCPT_Writer::page( self::words() + array( 'photos_link' => array( 'See the photos (', '0', ')' ) ), array() );
		$this->assertStringNotContainsString( 'class="gallery"', $html );
		$this->assertStringNotContainsString( 'href="#gallery"', $html );
	}

	public function test_the_page_survives_the_receipt_sanitizer(): void {
		$w     = self::words() + array( 'photos_link' => array( 'See the photos (', '1', ')' ), 'questions' => 'Questions?' );
		$html  = ZRCPT_Writer::page( $w, array( 'photo_urls' => array( 'https://example.com/a.jpg' ), 'contact' => array( 'phone' => '555-0123', 'email' => 'office@example.com', 'web' => 'https://www.example.com/' ) ) );
		$clean = ZRCPT_Sanitize::clean( $html );
		foreach ( array( 'class="gallery-item"', 'https://example.com/a.jpg', 'Fitted every unit', 'data-zrcpt-print', 'href="#gallery"', 'tel:5550123', 'mailto:office@example.com', '<span class="photo-count">1</span>' ) as $keep ) {
			$this->assertStringContainsString( $keep, $clean );
		}
		$this->assertSame( $clean, ZRCPT_Sanitize::clean( $clean ), 'the stored page is what an approval is bound to' );
	}

	public function test_how_to_reach_the_business(): void {
		$page = static function ( array $contact, string $q = 'Questions?' ): string {
			$h = ZRCPT_Writer::page( self::words() + array( 'questions' => $q ), array( 'contact' => $contact ) );
			return preg_match( '#<section class="zrcpt-contact">(.*?)</section>#s', $h, $m ) ? $m[1] : '';
		};
		$this->assertSame( '<p>Questions?</p>', $page( array() ), 'nothing set, nothing invented' );
		$this->assertSame( '', $page( array(), '' ) );
		$this->assertStringContainsString( '>example.com</a>', $page( array( 'web' => 'https://www.example.com/' ) ) );
		$this->assertStringNotContainsString( 'javascript', $page( array( 'web' => 'javascript:alert(1)', 'email' => 'not an address', 'phone' => 'x' ) ) );
		$this->assertStringContainsString( 'href="tel:+15555550123"', $page( array( 'phone' => '+1 (555) 555-0123' ) ) );
	}

	/* ── the record ───────────────────────────────────────────────────────── */

	public function test_the_receipt_record(): void {
		$r = ZRCPT_Writer::receipt( self::words(), array( 'install_date' => 'March 3rd, 2026' ) );
		$this->assertSame( '12-example-lane', $r['vanity_slug'] );
		$this->assertSame( '12 units', $r['unit_summary'] );
		$this->assertSame( 'March 3rd, 2026', $r['install_date'] );
		$this->assertStringContainsString( '12 Example Lane', base64_decode( $r['html_base64'] ) );
		$this->assertSame( '', ZRCPT_Writer::receipt( array( 'address_short' => '--' ), array() )['vanity_slug'], 'no name is made up: every such page would share it' );
	}

	/* ── the generator ────────────────────────────────────────────────────── */

	public function test_the_generator_builds_here_after_the_house_check(): void {
		$gen = self::src( 'includes/class-zrcpt-receipt.php' );
		$gen = substr( $gen, (int) strpos( $gen, 'public function ajax_generate()' ) );
		$gen = substr( $gen, 0, (int) strpos( $gen, 'THE RECEIPT IS BUILT HERE' ) );
		$gate  = strpos( $gen, 'ZRCPT_Houses::check(' );
		$read  = strpos( $gen, 'ZRCPT_Invoice_Reader::read(' );
		$build = strpos( $gen, '$this->build_receipt_or_fail(' );
		$this->assertTrue( false !== $gate && false !== $read && false !== $build );
		$this->assertLessThan( $read, $gate, 'every photo is checked against the house before anything is read' );
		$this->assertLessThan( $build, $read );
		$this->assertStringContainsString( '$from_picture = ( null !== $upload && $unit_count <= 0 );', $gen, 'the Ai is asked only when the lookup gave no count' );
		$this->assertStringContainsString( "'warnings'", $gen );
	}

	public function test_one_writer_with_no_network_and_no_ai(): void {
		foreach ( array( 'includes/class-zrcpt-writer.php', 'includes/class-zrcpt-receipt-builder.php' ) as $f ) {
			$code = preg_replace( '#/\*.*?\*/|//[^\n]*#s', '', self::src( $f ) );
			foreach ( array( 'wp_remote_', 'ZDZ_Core_LLM', 'curl_', 'file_get_contents', 'base64_decode' ) as $no ) {
				$this->assertStringNotContainsString( $no, $code, "$f: $no" );
			}
		}
		$gen = self::src( 'includes/class-zrcpt-receipt.php' );
		$this->assertStringNotContainsString( 'ZDZ_Core_LLM', $gen, 'the one Ai call is the invoice reader\'s' );
		foreach ( array( 'writer', 'receipt-builder', 'invoice-reader' ) as $c ) {
			$this->assertStringContainsString( "zdz_app_file( ZRCPT_DIR . 'includes/class-zrcpt-$c.php' );", self::src( 'app.php' ) );
		}
	}

	public function test_a_page_is_never_matched_by_an_empty_name(): void {
		$gen = self::src( 'includes/class-zrcpt-receipt.php' );
		$this->assertStringContainsString( "if ( ! \$existing_id && (string) \$slug !== '' ) {", $gen );
		$this->assertStringContainsString( "if ( ! \$existing_id && \$canonical_slug !== '' ) {", $gen );
	}
}
