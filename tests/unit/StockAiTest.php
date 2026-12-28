<?php
/**
 * Stock asks the Ai on the platform's own road:
 *
 *   - a supplier's invoice is read by the site's Ai from the upload itself (a picture or a PDF), or by the model gateway
 *     from its address where that is all a site has; the call is a row in the ledger on both;
 *   - a file the Ai cannot take, a used-up budget and an answer in the wrong shape are each said in plain words.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/llm-road-doubles.php';
foreach ( array( 'ZSTOCK_APP_ID' => 'stock', 'ZSTOCK_DIR' => dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/' ) as $k => $v ) {
	defined( $k ) || define( $k, $v );
}
if ( ! function_exists( 'zstock_default_model' ) ) {
	function zstock_default_model() { return (string) ZDZ_Model_Registry::model_for( 'chat' ); }
}
if ( ! function_exists( 'zstock_business_descriptor' ) ) {
	function zstock_business_descriptor() { return 'the business'; }
}
if ( ! function_exists( 'zstock_log' ) ) {
	function zstock_log( $m ) {}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => $GLOBALS['zdz_test_uploads'] ?? sys_get_temp_dir(), 'baseurl' => 'https://app.example.com/wp-content/uploads' ); }
}
if ( ! function_exists( 'wp_get_image_editor' ) ) {
	function wp_get_image_editor( $path ) { return new WP_Error( 'image_no_editor', 'none' ); }
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-db.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-engine.php';
if ( ! class_exists( 'ZSTOCK_Catalog' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/stock/includes/class-zstock-catalog.php';
}

final class StockAiTest extends Zdz_Road_Case {

	const ANSWER = "```json\n{\"supplier_name\":\"Example Supply\",\"invoice_number\":\"1001\",\"line_items\":[{\"sku\":\"L-1\",\"description\":\"Lamp\",\"quantity\":3,\"unit_price\":2.5,\"total\":7.5}],\"total\":7.5}\n```";

	private $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/zstock-ai-' . getmypid();
		@mkdir( $this->dir );
		file_put_contents( $this->dir . '/invoice.png', base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) );
		file_put_contents( $this->dir . '/invoice.pdf', "%PDF-1.4\n1 0 obj << /Type /Page >> endobj" );
		file_put_contents( $this->dir . '/invoice.heic', 'not a picture this server reads' );
	}

	protected function tearDown(): void {
		array_map( 'unlink', glob( $this->dir . '/*' ) );
		rmdir( $this->dir );
		parent::tearDown();
	}

	private function read( string $file ): array {
		return ZSTOCK_Engine::parse_supplier_invoice( 'https://app.example.com/wp-content/uploads/' . $file, $this->dir . '/' . $file );
	}

	public function test_an_invoice_is_read_from_the_upload_itself_by_the_sites_ai(): void {
		$this->with_router();
		$this->assertTrue( ZSTOCK_Engine::ai_ready() );
		$this->provider( array( ZDZ_LLM_Fake::answer( self::ANSWER ), ZDZ_LLM_Fake::answer( self::ANSWER ) ) );
		foreach ( array( 'invoice.png' => array( 'image', 'image/png' ), 'invoice.pdf' => array( 'pdf', null ) ) as $file => $as ) {
			$r = $this->read( $file );
			$this->assertSame( array( 'Example Supply', '1001', 'Lamp', 3.0, 7.5 ), array( $r['supplier_name'], $r['invoice_number'], $r['line_items'][0]['description'], $r['line_items'][0]['quantity'], $r['total'] ) );
			$part = $this->router->fake->requests[ 'invoice.png' === $file ? 0 : 1 ]['messages'][0]['content'][1];
			$this->assertSame( array( $as[0], $as[1], base64_encode( (string) file_get_contents( $this->dir . '/' . $file ) ), false ), array( $part['type'], $part['media_type'] ?? null, $part['data'], isset( $part['url'] ) ) );
		}
		$this->assertSame( array( 'stock', 'read_document', 1 ), array( $this->rows()[0]['caller'], $this->rows()[0]['role'], $this->rows()[0]['picture_sent'] ) );
		$this->assertStringContainsString( 'Save the invoice as a JPEG picture or a PDF', $this->read( 'invoice.heic' )['error'] );
		$this->assertStringContainsString( 'Save the invoice as', $this->read( 'missing.png' )['error'] );
		$this->assertCount( 2, $this->router->fake->requests );
	}

	/** Where the gateway is all there is, it fetches the upload as it always did. */
	public function test_the_gateway_reads_it_by_its_address(): void {
		$GLOBALS['zdz_test_options']['zdz_model_slot_chat'] = self::GATEWAY;
		$this->gw->script = array( Zdz_Road_Gateway::ok( self::ANSWER ), Zdz_Road_Gateway::ok( 'no idea' ) );
		$this->assertSame( 'Lamp', $this->read( 'invoice.heic' )['line_items'][0]['description'] );
		$this->assertSame( array( 'type' => 'image_url', 'image_url' => array( 'url' => 'https://app.example.com/wp-content/uploads/invoice.heic' ) ), $this->gw->sent[0]['messages'][1]['content'][1] );
		$this->assertSame( array( 'poe', 1 ), array( $this->rows()[0]['provider'], $this->rows()[0]['picture_sent'] ) );
		$this->assertSame( 'Could not extract structured data from the invoice.', $this->read( 'invoice.png' )['error'] );
	}

	public function test_what_went_wrong_is_said(): void {
		$this->assertFalse( ZSTOCK_Engine::ai_ready() );
		$this->assertStringContainsString( 'not set up yet', $this->read( 'invoice.png' )['error'] );
		$this->with_router( 0 );
		$this->assertStringContainsString( 'budget for this month is used up', $this->read( 'invoice.png' )['error'] );
	}
}
