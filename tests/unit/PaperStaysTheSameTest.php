<?php
/**
 * What a customer gets on paper from a business that has set nothing up: every estimate, invoice, email, PDF, and
 * agreement byte for byte as it is kept in support/paper-kept/. A new setting for paper starts so that nothing here moves.
 *
 * When a change to everybody's paper is wanted, the kept files are written again with ZDZ_KEEP_PAPER=1 and read before
 * they are committed.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-doc-renderer.php';
foreach ( array( 'pdf', 'pdf-render', 'pdf-paper', 'page' ) as $zdz_paper_f ) {
	require_once ZAGR_DIR . 'includes/class-zagr-' . $zdz_paper_f . '.php';
}
unset( $zdz_paper_f );

final class PaperStaysTheSameTest extends TestCase {

	protected function setUp(): void {
		zdz_test_deskpg_reset();
		$GLOBALS['zdz_test_current_user'] = 0;
		$GLOBALS['wpdb']                  = new ZDZ_Test_DeskPg_DB();
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			ZEST_Docs_Gate::$secret = 'unit-test-signing-secret-0123456789abcdef';
			ZEST_Docs_Gate::$key    = base64_encode( str_repeat( "\x07", 32 ) );
		}
		ZEST_Desk::flush();
	}

	protected function tearDown(): void {
		ZEST_Docs_Gate::$secret = null;
		ZEST_Docs_Gate::$key    = null;
		ZEST_Desk::flush();
		zdz_test_deskpg_forget();
		foreach ( array( 'options', 'transients', 'filters', 'current_user' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		unset( $GLOBALS['wpdb'] );
	}

	/** A business of this country that set up its name, its address, and nothing else. */
	private static function business( string $country ): void {
		$GLOBALS['zdz_test_options'] = array(
			'blogname'                   => 'Example Co',
			ZDZ_Business_Profile::OPTION => array(
				'identity' => array( 'trading_name' => 'Example Co', 'tagline' => 'Made in Springfield', 'license' => 'Licence 111' ),
				'contact'  => array( 'phone' => '555-0142', 'address' => array( 'street' => '100 Example Way', 'locality' => 'Springfield', 'region' => 'ST', 'postal' => '00000', 'country' => $country ) ),
			),
		);
		ZDZ_Business_Profile::flush();
		ZDZ_Doc_Conventions::flush();
	}

	private static function estimate_row(): array {
		return array(
			'id' => 7, 'doc_number' => '', 'billing_doc_num' => '1001', 'created_at' => '2026-11-02 09:30:00', 'reference' => 'REF-1001',
			'customer_name' => 'Alex Rivera', 'customer_org' => 'Sample Works', 'customer_street' => '1 Sample Street', 'customer_phone' => '555-0100', 'customer_city' => 'Northtown', 'customer_state' => 'ST', 'customer_zip' => '00001',
			'items_json' => json_encode( array(
				array( 'id' => 'location', 'description' => 'Location: 1 Sample Street', 'quantity' => 1, 'unit_price' => 0 ),
				array( 'description' => 'Widget', 'sub_description' => "Plain, 12x24\nFront & back", 'quantity' => 2, 'unit_price' => 125 ),
				array( 'description' => 'Gadget <large>', 'quantity' => 1.5, 'unit_price' => 19.99 ),
				array( 'description' => 'Discount for the pair', 'quantity' => 1, 'unit_price' => -10 ),
				array( 'description' => 'Tax included', 'quantity' => 1, 'unit_price' => 0 ),
			) ),
			'discount_type' => 'percent', 'discount_value' => 5, 'tax_amount' => 0, 'shipping_amount' => 12.5, 'notes' => 'Call first.', 'terms' => '',
		);
	}

	private static function invoice_row(): array {
		return array(
			'id' => 3, 'invoice_number' => '1002', 'doc_date' => '2026-11-03', 'due_date' => '2026-12-03', 'reference' => '', 'customer_name' => 'Alex Rivera', 'customer_city' => 'Northtown',
			'items_json' => json_encode( array( array( 'description' => 'Widget', 'quantity' => 3, 'unit_price' => 33.33 ), array( 'description' => 'A lot, as imported', 'quantity' => 1, 'unit_price' => 10, 'line_total' => 9.5 ) ) ),
			'discount_type' => 'amount', 'discount_value' => 4.5, 'tax_amount' => 8.61, 'shipping_amount' => 0, 'amount_paid' => 50, 'notes' => '', 'terms' => 'Net 30',
		);
	}

	private static function desk_body( string $kind ): array {
		return array(
			'v' => 1, 'kind' => $kind, 'number' => 'invoice' === $kind ? 'DESK-I-1217-ABCD' : 'DESK-E-1217-ABCD', 'issued' => '2026-12-17',
			'customer' => array( 'name' => 'Alex Rivera', 'first' => 'Alex', 'last' => 'Rivera', 'email' => 'alex@example.com', 'phone' => '555-0100', 'street' => '1 Sample Street', 'city' => 'Northtown', 'state' => 'ST', 'zip' => '00001' ),
			'lines' => array( zdz_test_deskpg_line( 'Widget', 12500, '2', 'Plain, 12x24' ), zdz_test_deskpg_line( 'Gadget', 1999, '1.5' ) ),
			'notes' => 'Call first', 'terms' => 'Due upon completion', 'reference' => 'REF-1001', 'made_by' => array( 'id' => 11, 'name' => 'Casey Example' ),
		) + ( 'invoice' === $kind ? array( 'due' => '2027-01-05' ) : array() );
	}

	/** Everything the desk draws of a document: the editor's paper, the customer's email, and the PDF. */
	private static function desk( string $kind ): array {
		$row  = array( 'id' => 'd_paperaaaaaaaaaaaaaaaa', 'kind' => $kind, 'number' => self::desk_body( $kind )['number'], 'version' => 1, 'status' => 'open', 'total_cents' => 27999, 'created_by' => 11, 'fb_state' => 'waiting' );
		$pays = 'invoice' === $kind ? array( array( 'id' => 'p1', 'amount_cents' => 10000, 'paid_on' => '2026-12-18', 'method' => 'check', 'fb_state' => 'waiting' ) ) : array();
		$doc  = ZEST_Desk::customer_doc( $row, self::desk_body( $kind ), $pays );
		$make = new ReflectionMethod( 'ZEST_Desk', 'paper' );
		$make->setAccessible( true );
		$pdf = ZEST_Desk::customer_pdf( $doc );
		return array(
			'paper.json' => json_encode( $make->invoke( null, $doc ), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			'email.html' => ZEST_Desk::email_html( $doc, 'Here it is.', 'Casey Example', ZEST_Desk::business() ),
			'pdf'        => (string) ( $pdf['pdf'] ?? 'none: ' . ( $pdf['why'] ?? '' ) ),
		);
	}

	private static function agreement(): array {
		$doc   = array( 'number' => '1001', 'date' => '2026-11-02', 'lines' => array( array( 'name' => 'Example work', 'description' => 'As described', 'qty' => 1, 'amount_cents' => 500000 ) ), 'contract_cents' => 500000, 'tax_cents' => 0, 'discount_cents' => 0 );
		$sched = array( 'deposit_cents' => 50000, 'balance_cents' => 450000, 'total_cents' => 500000, 'plan_version' => 'p1' );
		$sp    = array( 'name' => 'Jordan Example', 'registration' => '' );
		$req   = ZAGR_Document::check( array(
			'estimate_id' => 9, 'client_id' => 3, 'is_test' => true, 'language_ok' => true,
			'buyer'       => array( 'name' => 'Casey Example', 'email' => 'casey@example.com', 'address_lines' => array( '1 Example Street', 'Springfield, IL 62701' ) ),
			'document'    => $doc, 'schedule' => $sched, 'salesperson' => $sp, 'doc_hash' => ZAGR_Document::doc_hash( $doc, $sched, $sp ),
		) )['req'];
		$frozen = array(
			'document' => $req['document'], 'schedule' => $req['schedule'], 'salesperson' => $req['salesperson'], 'families' => array(),
			'buyer' => array( 'name' => $req['buyer']['name'], 'address_lines' => $req['buyer']['address_lines'] ), 'region' => $req['region'], 'packs' => $req['packs'], 'answers' => $req['answers'],
			'facts' => array( 'company_name' => 'Example Co', 'address_lines' => array( '2 Example Road', 'Example City' ), 'license' => 'A-1', 'cancel_email' => 'cancel@example.com',
				'help_phone' => '555-0100', 'substantial_commencement' => '', 'cgl_insurer' => '', 'cgl_phone' => '', 'lead' => array(), 'subcontractors' => 'no', 'template_version' => 'starter-1', 'test' => true ),
		);
		return ZAGR_Document::agreement( $frozen, array( 'sign_date' => '2026-11-02', 'age' => 'na', 'contractor_uid' => 0, 'contractor_signed_at' => '', 'url' => 'https://app.example.com/agreement/x/' ) );
	}

	/** file => what stands in it now. A PDF is kept by its hash. */
	private static function drawn(): array {
		$out = array();
		foreach ( array( 'US', 'DE' ) as $country ) {
			self::business( $country );
			$cc = strtolower( $country );
			$out[ $cc . '-estimate.html' ] = ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_estimate_row( self::estimate_row() ) );
			$out[ $cc . '-invoice.html' ]  = ZEST_Doc_Renderer::render_html( ZEST_Doc_Renderer::from_invoice_row( self::invoice_row() ) );
			$out[ $cc . '-totals.json' ]   = json_encode( array(
				'estimate' => ZEST_Doc_Renderer::row_total( self::estimate_row() ),
				'engine'   => ZEST_Doc_Renderer::compute_totals( json_decode( self::estimate_row()['items_json'], true ), 'percent', 5, 3.21, 12.5 ),
			), JSON_PRETTY_PRINT );
			foreach ( array( 'estimate', 'invoice' ) as $kind ) {
				foreach ( self::desk( $kind ) as $what => $text ) {
					$out[ "$cc-desk-$kind-" . ( 'pdf' === $what ? 'pdf.sha256' : $what ) ] = 'pdf' === $what ? strlen( $text ) . ' ' . hash( 'sha256', $text ) : $text;
				}
			}
		}
		self::business( 'US' );
		$agr = self::agreement();
		$pdf = array(
			'paper'   => ZAGR_PDF_Render::agreement( $agr, array( 'title' => 'Agreement 1001', 'footer' => 'Example Co', 'test' => true, 'preview' => true, 'number' => '1001' ) ),
			'classic' => ZAGR_PDF_Render::agreement( array( 'layout' => '' ) + $agr, array( 'title' => 'Agreement 1001', 'footer' => 'Example Co', 'test' => true, 'preview' => true, 'number' => '1001' ) ),
		);
		$out['us-agreement.html']       = $agr['html'];
		// The page around it: its style's address carries the time the file changed (asset-times.php), which is no part of the paper.
		$out['us-agreement-page.html']  = (string) preg_replace( '~(\?ver=[\d.]+?)\.\d{10}(?=")~', '$1', ZAGR_Page::frame( '<p>Words</p>', true, 'Agreement' ) );
		$out['us-agreement-pdf.sha256'] = implode( "\n", array_map( static function ( $k, $v ) { return $k . ' ' . strlen( $v ) . ' ' . hash( 'sha256', $v ); }, array_keys( $pdf ), $pdf ) );
		return $out;
	}

	public function test_every_paper_is_byte_for_byte_what_it_was(): void {
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			$this->markTestSkipped( 'the Document desk needs libsodium' );
		}
		$dir = __DIR__ . '/support/paper-kept/';
		$now = self::drawn();
		if ( '1' === getenv( 'ZDZ_KEEP_PAPER' ) ) {
			foreach ( $now as $file => $text ) {
				file_put_contents( $dir . $file, $text );
			}
		}
		$this->assertSame( array_keys( $now ), array_values( array_filter( array_keys( $now ), static function ( $f ) use ( $dir ) { return is_file( $dir . $f ); } ) ) );
		foreach ( $now as $file => $text ) {
			$this->assertSame( (string) file_get_contents( $dir . $file ), $text, $file );
		}
	}
}
