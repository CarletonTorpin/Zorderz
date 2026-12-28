<?php
/**
 * What a business says about its own paper: the numbers it has to print, the shape of an invoice's number, when an invoice
 * is due, the usual terms, and the words. Each starts so that nothing changes; PaperStaysTheSameTest holds that.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-doc-renderer.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-db.php';

final class PaperNumbersWordsTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		self::profile( array( 'identity' => array( 'trading_name' => 'Example Co' ), 'contact' => array( 'phone' => '555-0142' ) ) );
	}

	protected function tearDown(): void {
		zdz_test_deskpg_forget();
		foreach ( array( 'options', 'transients', 'filters', 'locale' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
	}

	private static function profile( array $p ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ] = $p;
		ZDZ_Business_Profile::flush();
	}

	private static function invoice( array $more = array() ): string {
		return ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_invoice_row( $more + array(
			'id' => 3, 'invoice_number' => '1002', 'doc_date' => '2026-11-03', 'due_date' => '2026-12-03', 'customer_name' => 'Alex Rivera', 'customer_city' => 'Northtown',
			'items_json' => '[{"description":"Widget","quantity":2,"unit_price":10}]', 'terms' => '', 'notes' => '', 'discount_type' => 'percent', 'discount_value' => 10,
		) ) );
	}

	/* ── the numbers a business has to print ─────────────────────────── */

	public function test_the_businesss_own_numbers_stand_under_its_address(): void {
		self::profile( array(
			'identity' => array( 'trading_name' => 'Example Co', 'registrations' => array(
				array( 'label' => 'VAT no.', 'number' => 'GB000000000', 'on_paper' => true ),
				array( 'label' => 'Licence #111', 'number' => '111', 'on_paper' => '1' ),
				array( 'label' => 'Insurance policy', 'number' => 'P-9', 'on_paper' => false ),
				array( 'label' => '', 'number' => 'R 42', 'on_paper' => true ),
			) ),
			'contact'  => array( 'phone' => '555-0142', 'address' => array( 'street' => '100 Example Way', 'locality' => 'Springfield' ) ),
		) );
		$this->assertSame( array( 'VAT no.: GB000000000', 'Licence #111', 'R 42' ), ZDZ_Business_Profile_Paper::registration_lines() );
		$this->assertStringContainsString( '<br>555-0142<br>100 Example Way<br>Springfield<br>VAT no.: GB000000000<br>Licence #111<br>R 42</div>', self::invoice() );
		$this->assertSame( array( '100 Example Way', 'Springfield', '555-0142', 'VAT no.: GB000000000', 'Licence #111', 'R 42' ), ZEST_Desk::business()['lines'], 'and on the Document desk\'s paper, its email, and its PDF' );
	}

	public function test_a_row_that_cannot_be_kept_says_why(): void {
		$ok = ZDZ_Business_Profile_Paper::check_registrations( array( array( 'label' => " VAT \n no. ", 'number' => '  1 ' ), array(), 'junk', array( 'label' => '', 'number' => '' ) ) );
		$this->assertSame( array( array( array( 'label' => 'VAT no.', 'number' => '1', 'on_paper' => false ) ), '' ), array( $ok['rows'], $ok['why'] ) );
		$this->assertNotSame( '', ZDZ_Business_Profile_Paper::check_registrations( array( array( 'label' => 'VAT no.', 'number' => '' ) ) )['why'], 'a name without its number' );
		$this->assertNotSame( '', ZDZ_Business_Profile_Paper::check_registrations( array_fill( 0, 9, array( 'label' => 'a', 'number' => '1' ) ) )['why'] );
		$this->assertSame( '', ZDZ_Business_Profile::refusal( 'identity.registrations', array( array( 'number' => '1' ) ) ) );
	}

	public function test_a_customers_own_number_stands_under_their_address(): void {
		$this->assertStringContainsString( 'Northtown<br>Tax number: DE 111<br></div>', self::invoice( array( 'customer_tax_no' => ' DE  111 ' ) ) );
		$this->assertStringNotContainsString( 'Tax number', self::invoice( array( 'customer_tax_no' => ' ' ) ) );
		$this->assertStringContainsString( 'Tax number: 7&lt;8', ZEST_Doc_Renderer::preview_html( array( 'customer' => array( 'name' => 'Alex Rivera', 'tax_no' => '7<8' ) ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Paper_Words::OPTION ] = array( 'customer_tax_no' => 'NIF:' );
		$this->assertSame( 'NIF: X1', ZEST_Doc_Renderer::tax_no_line( 'X1' ) );
		$this->assertSame( 60, strlen( ZEST_Doc_Renderer::clean_tax_no( str_repeat( '1', 80 ) ) ) );
	}

	/* ── an invoice's number ──────────────────────────────────────────── */

	public function test_a_template_has_one_place_that_counts(): void {
		$this->assertSame( array( 'template' => '{YYYY}-{NNNN}', 'start' => 0 ), ZEST_Invoice_Numbers::clean( '{YYYY}-{NNNN}' ) );
		$this->assertSame( array( 'template' => 'INV/{YY}{MM}/{NNN}', 'start' => 7 ), ZEST_Invoice_Numbers::clean( array( 'template' => ' INV/{YY}{MM}/{NNN} ', 'start' => '7' ) ) );
		$this->assertSame( array( 'template' => '', 'start' => 5000 ), ZEST_Invoice_Numbers::clean( array( 'template' => '', 'start' => 5000 ) ), 'plain numbers from another start' );
		foreach ( array( '{YYYY}', 'INV', '{N}{N}', '{NNNNNNNNN}', '{DD}-{N}', '{N}<b>', str_repeat( 'A', 40 ) . '{N}', "{N}\n" . '-', '€{N}' ) as $bad ) {
			$this->assertNull( ZEST_Invoice_Numbers::clean( $bad ), $bad );
		}
		$this->assertNull( ZEST_Invoice_Numbers::clean( array( 'template' => '{N}', 'start' => '-1' ) ) );
		$this->assertNull( ZEST_Invoice_Numbers::clean( array( 'template' => '{N}', 'start' => 'one' ) ) );
	}

	public function test_a_number_is_written_and_known_again(): void {
		$this->assertSame( '2026-0007', ZEST_Invoice_Numbers::write( '2026-{NNNN}', 7 ) );
		$this->assertSame( '2026-12345', ZEST_Invoice_Numbers::write( '2026-{NNNN}', 12345 ), 'a number longer than its place is written whole' );
		$this->assertSame( 12345, ZEST_Invoice_Numbers::read( '2026-{NNNN}', '2026-12345' ) );
		$this->assertSame( 7, ZEST_Invoice_Numbers::read( 'A/{N}/B', 'A/7/B' ) );
		foreach ( array( '2025-0007', '2026-', '2026-0007-1', '1001', '' ) as $other ) {
			$this->assertNull( ZEST_Invoice_Numbers::read( '2026-{NNNN}', $other ), $other );
		}
	}

	/* ── when it is due, and the usual terms ──────────────────────────── */

	public function test_an_invoice_is_due_when_the_business_says(): void {
		$this->assertSame( 30, ZEST_Doc_Renderer::due_days() );
		foreach ( array( '0' => 0, '14' => 14, '999' => 365, '' => 30, 'soon' => 30, '-3' => 30 ) as $typed => $days ) {
			$GLOBALS['zdz_test_options'][ ZEST_Doc_Renderer::DUE_DAYS_OPT ] = (string) $typed;
			$this->assertSame( $days, ZEST_Doc_Renderer::due_days(), (string) $typed );
		}
		$GLOBALS['zdz_test_options'][ ZEST_Doc_Renderer::DUE_DAYS_OPT ] = 14;
		$GLOBALS['zdz_test_filters']['zest_invoice_due_days']           = static function ( $n ) { return $n + 1; };
		$this->assertSame( 15, ZEST_Doc_Renderer::due_days(), 'a site\'s own code has the last word, as before' );
	}

	public function test_the_usual_terms_are_kept_in_one_place(): void {
		$this->assertStringNotContainsString( '>Terms<', self::invoice() );
		$GLOBALS['zdz_test_options']['zest_default_terms'] = 'Net 14';
		$this->assertStringContainsString( '<div class="lab">Terms</div><p>Net 14</p>', self::invoice() );
		$this->assertStringContainsString( '<p>Own words</p>', self::invoice( array( 'terms' => 'Own words' ) ) );
		ZEST_DB::keep_desk_terms( '1.31.0' );
		$this->assertStringNotContainsString( 'Net 14', self::invoice(), 'a site that had typed them for the desk keeps its paper as it was' );
		$GLOBALS['zdz_test_options'][ ZEST_Doc_Renderer::TERMS_FOR_OPT ] = 'all';
		ZEST_DB::keep_desk_terms( '1.31.0' );
		$this->assertStringContainsString( 'Net 14', self::invoice(), 'what an administrator chose stays' );
	}

	public function test_a_new_site_and_one_without_terms_are_asked_nothing(): void {
		ZEST_DB::keep_desk_terms( '1.31.0' );
		$GLOBALS['zdz_test_options']['zest_default_terms'] = 'Net 14';
		ZEST_DB::keep_desk_terms( '' );
		ZEST_DB::keep_desk_terms( '1.32.0' );
		$this->assertArrayNotHasKey( ZEST_Doc_Renderer::TERMS_FOR_OPT, $GLOBALS['zdz_test_options'] );
	}

	/* ── the words ────────────────────────────────────────────────────── */

	public function test_the_businesss_words_stand_in_place_of_the_apps(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Paper_Words::OPTION ] = array( 'lang' => 'es', 'invoice' => 'Factura', 'billed_to' => 'Facturado a', 'discount' => 'Descuento', 'amount_due' => 'Importe <pendiente>', 'nonsense' => 'x', 'total' => str_repeat( 'x', 61 ) );
		$h = self::invoice();
		$this->assertStringContainsString( '<html lang="es">', $h );
		$this->assertStringContainsString( '<title>Factura 1002</title>', $h );
		$this->assertStringContainsString( '<div class="lab">Facturado a</div>', $h );
		$this->assertStringContainsString( '10% Descuento', $h );
		$this->assertSame( 2, substr_count( $h, 'Importe &lt;pendiente&gt; (USD)' ) );
		$this->assertStringContainsString( '<span class="l">Total</span>', $h, 'one that is too long is not used' );
		$this->assertStringContainsString( '>Subtotal<', $h, 'a word left out is the app\'s' );
	}

	public function test_the_page_says_the_language_it_is_in(): void {
		$this->assertSame( 'en', ZEST_Paper_Words::lang() );
		self::profile( array( 'locale' => array( 'locale' => 'de_DE' ) ) );
		$this->assertSame( 'en', ZEST_Paper_Words::lang(), 'English words are English, wherever the business is' );
		$GLOBALS['zdz_test_options'][ ZEST_Paper_Words::OPTION ] = array( 'invoice' => 'Rechnung' );
		$this->assertSame( 'de-DE', ZEST_Paper_Words::lang() );
		$GLOBALS['zdz_test_options'][ ZEST_Paper_Words::OPTION ] = array( 'invoice' => 'Rechnung', 'lang' => 'de_AT' );
		$this->assertSame( 'de-AT', ZEST_Paper_Words::lang() );
		$this->assertNotSame( '', ZEST_Paper_Words::check( array( 'lang' => 'German!' ) )['why'] );
		$this->assertNotSame( '', ZEST_Paper_Words::check( array( 'nonsense' => 'x' ) )['why'] );
		$this->assertSame( array( 'words' => array(), 'why' => '' ), ZEST_Paper_Words::check( array( 'invoice' => 'Invoice', 'total' => ' ' ) ), 'the app\'s own word typed again is no word of the business\'s' );
	}
}
