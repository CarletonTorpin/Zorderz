<?php
/**
 * Receipts: an uploaded invoice is read through the platform's one Ai router (ZRCPT_Invoice_Reader).
 *
 *   - one call as the caller 'receipts', on read_document, never on the shared device; by default only the site's
 *     primary model may see the picture;
 *   - the answer has a fixed shape that names no model and carries no customer detail, is checked against it, and comes
 *     back with the customer's details put back;
 *   - a refusal is one plain sentence, says what is true, and offers the lookup;
 *   - the fields become a job's facts: kinds only when they make up the whole count, the picked job's own address first.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/llm-test-doubles.php'; // the platform's router, as the router tests load it
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
}

$zrcpt_ir_dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/receipts/includes/';
require_once $zrcpt_ir_dir . 'class-zrcpt-writer.php';
require_once $zrcpt_ir_dir . 'class-zrcpt-receipt-builder.php';
require_once $zrcpt_ir_dir . 'class-zrcpt-invoice-reader.php';
require_once $zrcpt_ir_dir . 'class-zrcpt-houses.php';
unset( $zrcpt_ir_dir );

/** A router that answers from a script and remembers what it was asked. */
class ZRCPT_Test_Reader_Router extends ZDZ_Core_LLM {
	public $calls  = array();
	public $answer = null;
	public $throw  = false;
	public function handle( $role, array $request, array $ctx ) {
		$this->calls[] = array( 'role' => $role, 'request' => $request, 'ctx' => $ctx );
		if ( $this->throw ) {
			throw new RuntimeException( 'Alex Example' );
		}
		return $this->answer;
	}
}

final class ReceiptsInvoiceReaderTest extends TestCase {

	/** @var ZRCPT_Test_Reader_Router */
	private $router;

	protected function setUp(): void {
		$this->router = new ZRCPT_Test_Reader_Router();
		ZDZ_Core_LLM::set_instance( $this->router );
	}

	protected function tearDown(): void {
		ZDZ_Core_LLM::set_instance( null );
	}

	private static function fields( array $over = array() ): array {
		return $over + array(
			'address_full'    => '12 Example Lane, Springfield, ZZ 00000',
			'address_short'   => '12 Example Lane',
			'units_ordered'   => 13,
			'adjustments'     => 'one was not needed',
			'units_net'       => 12,
			'by_kind'         => true,
			'parts'           => array( array( 'count' => 8, 'type' => 'large lamps' ), array( 'count' => 4, 'type' => 'small lamps' ) ),
			'where'           => array( 'the study' ),
			'work'            => array( 'Table lamps fitted' ),
			'document_number' => '1001',
		);
	}

	private function read( string $b64 = 'QUJD', string $ext = 'jpeg', array $opts = array() ) {
		return ZRCPT_Invoice_Reader::read( $b64, $ext, 7, $opts );
	}

	/* ── the ask ──────────────────────────────────────────────────────────── */

	public function test_receipts_is_a_registered_document_caller_never_on_the_shared_device(): void {
		$this->assertSame( 'receipts', ZRCPT_Invoice_Reader::CALLER );
		$this->assertTrue( ZDZ_Core_LLM::CALLERS['receipts']['documents'] );
		$this->assertFalse( ZDZ_Core_LLM::CALLERS['receipts']['kiosk_safe'] );
	}

	public function test_one_call_for_one_invoice(): void {
		$this->router->answer = array( 'json' => self::fields() );
		$r = $this->read( "QU\nJD" );
		$this->assertSame( 12, $r['units_net'] );
		$this->assertCount( 1, $this->router->calls );
		$c = $this->router->calls[0];
		$this->assertSame( 'read_document', $c['role'] );
		$this->assertSame( 'receipts', $c['ctx']['caller'] );
		$this->assertSame( 7, $c['ctx']['user_id'] );
		$this->assertTrue( $c['ctx']['primary_only'], 'a picture shows the customer\'s street: only the site\'s primary model by default' );
		$this->assertGreaterThan( time() + 30, $c['ctx']['deadline'] );
		$this->assertTrue( $c['request']['system_company'] );
		$this->assertArrayNotHasKey( 'model', $c['request'], 'no model named by the app' );
		$parts = $c['request']['messages'][0]['content'];
		$this->assertCount( 2, $parts );
		$this->assertSame( array( 'type' => 'image', 'media_type' => 'image/jpeg', 'data' => 'QUJD' ), $parts[1] );

		$this->read( 'QUJD', 'webp', array( 'primary_only' => false, 'seconds' => 500 ) );
		$this->assertFalse( $this->router->calls[1]['ctx']['primary_only'], 'only when an administrator says so' );
		$this->assertLessThanOrEqual( time() + 170, $this->router->calls[1]['ctx']['deadline'] );
	}

	public function test_the_instructions_carry_the_businesss_words_and_no_customer(): void {
		$plain = ZRCPT_Invoice_Reader::instructions( 'items' );
		$this->assertStringContainsString( 'UNITS are the things the invoice counts', $plain );
		$own = ZRCPT_Invoice_Reader::instructions( 'lamps', array( 'Large lamp', '', 'Small lamp' ) );
		$this->assertStringContainsString( 'UNITS are the lamps the invoice counts. The kinds this business counts: Large lamp, Small lamp.', $own );
		$this->assertStringContainsString( 'Never guess a number or an address', $own );
		$this->assertStringNotContainsString( 'http', $own );
		$json = json_encode( ZRCPT_Invoice_Reader::schema() );
		$this->assertStringNotContainsString( 'description', $json, 'the shape carries field names only (a provider may keep a schema)' );
		foreach ( array( 'model', 'claude', 'gpt', 'gemini' ) as $w ) {
			$this->assertStringNotContainsString( '"' . $w, strtolower( $json . $own ), 'no model is named' );
		}
	}

	public function test_what_is_sent_by_kind_of_file(): void {
		$this->router->answer = array( 'json' => self::fields() );
		$small = base64_encode( '%PDF-1.4 /Type /Page' );
		$this->read( $small, 'PDF' );
		$this->assertSame( array( 'type' => 'pdf', 'data' => $small ), $this->router->calls[0]['request']['messages'][0]['content'][1] );
		$this->assertSame( 'zrcpt_read_type', $this->read( 'QUJD', 'heic' )->get_error_code(), 'an unconverted HEIC is said, never sent' );
		$this->assertSame( 'zrcpt_read_type', $this->read( '', 'png' )->get_error_code() );
		$this->assertSame( 'zrcpt_read_too_big', $this->read( str_repeat( 'A', ZRCPT_Invoice_Reader::MAX_IMAGE + 1 ), 'png' )->get_error_code() );
		$this->assertSame( 'zrcpt_read_too_big', $this->read( str_repeat( 'A', (int) ( ZRCPT_Invoice_Reader::MAX_PDF * 4 / 3 ) + 8 ), 'pdf' )->get_error_code() );
		$this->assertCount( 1, $this->router->calls, 'none of those was sent' );
	}

	public function test_a_page_is_drawn_only_from_a_pdf(): void {
		$this->assertNull( ZRCPT_Invoice_Reader::pdf_first_page( base64_encode( 'not a PDF' ) ) );
		$this->assertNull( ZRCPT_Invoice_Reader::pdf_first_page( '%%%' ) );
		$this->assertSame( array(), glob( sys_get_temp_dir() . '/zrcpt-inv/inv-*' ) ?: array(), 'no copy is left behind' );
	}

	/* ── the answer ───────────────────────────────────────────────────────── */

	public function test_an_answer_off_the_shape_is_not_read(): void {
		$bad = self::fields();
		unset( $bad['units_net'] );
		foreach ( array( array( 'json' => null ), array( 'json' => $bad ), array( 'json' => self::fields( array( 'units_net' => 'twelve' ) ) ), 'text' ) as $answer ) {
			$this->router->answer = $answer;
			$this->assertSame( 'zrcpt_read_unreadable', $this->read()->get_error_code() );
		}
	}

	public function test_the_customers_details_are_put_back(): void {
		$code = ZDZ_Private::for( 'llm' )->seal( '12 Example Lane' );
		$this->assertTrue( ZDZ_Private::has_codes( $code ) );
		$out = ZRCPT_Invoice_Reader::decode_all( array( 'a' => $code . ', Springfield', 'b' => array( 'c' => $code, 'n' => 3 ) ) );
		$this->assertSame( '12 Example Lane, Springfield', $out['a'] );
		$this->assertSame( '12 Example Lane', $out['b']['c'] );
		$this->assertSame( 3, $out['b']['n'] );
	}

	/* ── the refusals ─────────────────────────────────────────────────────── */

	/** @return array<string,array{0:string,1:string,2:string}> */
	public function router_refusals(): array {
		return array(
			'no budget set'     => array( 'zdz_llm_budget', 'setup', 'is not set up on this site yet' ),
			'no model'          => array( 'zdz_llm_model', 'setup', 'is not set up on this site yet' ),
			'another provider'  => array( 'zdz_llm_primary_only', 'primary', 'An administrator can change that in the Receipts settings' ),
			'the month is used' => array( 'zdz_llm_month', 'budget', 'budget is used up' ),
			'too much for one'  => array( 'zdz_llm_money', 'money', 'Upload a photo or a screenshot' ),
			'no time'           => array( 'zdz_llm_time', 'time', 'not enough time left' ),
			'the guard'         => array( 'zdz_llm_guard', 'refused', 'could not be sent' ),
			'the shared device' => array( 'zdz_llm_kiosk', 'kiosk', 'from the shared device' ),
			'cut off'           => array( 'zdz_llm_bad_json', 'unreadable', 'could not make out' ),
			'busy'              => array( 'zdz_llm_overloaded', 'unreachable', 'just now' ),
			'something new'     => array( 'zdz_llm_whatever', 'unreachable', 'just now' ),
		);
	}

	/** @dataProvider router_refusals */
	public function test_a_refusal_is_one_plain_sentence( string $code, string $kind, string $says ): void {
		$this->router->answer = new WP_Error( $code, 'The router\'s own words about Alex Example.' );
		$e = $this->read();
		$this->assertSame( 'zrcpt_read_' . $kind, $e->get_error_code() );
		$this->assertStringContainsString( $says, $e->get_error_message() );
		$this->assertStringContainsStringIgnoringCase( 'by lookup', $e->get_error_message(), 'the other way is always offered' );
		$this->assertStringNotContainsString( 'Alex', $e->get_error_message() );
		$this->assertSame( $code, $e->get_error_data()['why'], 'the router\'s code is kept for the log line' );
	}

	public function test_only_what_can_change_asks_to_try_again(): void {
		foreach ( array( 'setup', 'primary', 'budget', 'refused', 'kiosk', 'no_router' ) as $k ) {
			$this->assertStringNotContainsString( 'try again', ZRCPT_Invoice_Reader::say( $k ), $k );
		}
		foreach ( array( 'time', 'unreachable', 'unreadable', 'type', 'too_big' ) as $k ) {
			$this->assertStringContainsString( 'try again', ZRCPT_Invoice_Reader::say( $k ), $k );
		}
	}

	public function test_every_refusal_the_router_has_is_known_or_not_just_now(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-llm.php' );
		preg_match_all( "/->refuse\( '([a-z_]+)'/", $src, $m );
		$known = array_merge( ...array_values( ZRCPT_Invoice_Reader::KINDS ) );
		$this->assertNotEmpty( $m[1] );
		foreach ( array_unique( $m[1] ) as $c ) {
			$this->assertContains( 'zdz_llm_' . $c, $known, "$c: the router refuses with it before anything is sent, so \"not just now\" would be untrue" );
		}
	}

	public function test_a_fault_in_the_router_never_reaches_the_person(): void {
		$this->router->throw = true;
		$e = $this->read();
		$this->assertSame( 'zrcpt_read_unreachable', $e->get_error_code() );
		$this->assertStringNotContainsString( 'Alex', $e->get_error_message() . $e->get_error_data()['why'] );
	}

	/* ── the facts ────────────────────────────────────────────────────────── */

	public function test_the_fields_become_a_jobs_facts(): void {
		$f = ZRCPT_Invoice_Reader::facts( self::fields() );
		$this->assertSame( '12 Example Lane, Springfield, ZZ 00000', $f['address'] );
		$this->assertSame( 12, $f['count'] );
		$this->assertSame( array( '8 large lamps', '4 small lamps' ), $f['parts'] );
		$this->assertSame( array( 'Table lamps fitted' ), $f['lines'] );
		$this->assertTrue( $f['picture'] );
	}

	public function test_half_a_unit_is_no_whole_one_less(): void {
		$half                 = self::fields( array( 'units_net' => 2.5, 'parts' => array( array( 'count' => 1.5, 'type' => 'yards of cloth' ), array( 'count' => 1, 'type' => 'lamps' ) ) ) );
		$this->router->answer = array( 'json' => $half );
		$this->assertSame( 2.5, $this->read()['units_net'], 'the answer may say so' );
		$f = ZRCPT_Invoice_Reader::facts( $half );
		$this->assertSame( array( 2.5, array( '1.5 yards of cloth', '1 lamps' ) ), array( $f['count'], $f['parts'] ) );
		$this->assertSame( array(), ZRCPT_Invoice_Reader::checks( self::fields( array( 'units_net' => 0.5 ) ) ), 'half a unit is a count' );
		$this->assertSame( 12, ZRCPT_Invoice_Reader::facts( self::fields( array( 'units_net' => 12.0 ) ) )['count'], 'a whole one is said as one' );
	}

	public function test_kinds_that_do_not_make_the_whole_are_left_out(): void {
		$parts = static function ( array $over ): array {
			return ZRCPT_Invoice_Reader::facts( self::fields( $over ) )['parts'];
		};
		$this->assertSame( array(), $parts( array( 'units_net' => 13 ) ), 'the kinds say 12, the invoice 13' );
		$this->assertSame( array(), $parts( array( 'by_kind' => false ) ) );
		$this->assertSame( array(), $parts( array( 'units_net' => 8, 'parts' => array( array( 'count' => 8, 'type' => 'lamps' ) ) ) ), 'one kind is the total itself' );
	}

	public function test_which_address_a_receipt_from_a_picture_gets(): void {
		$a = static function ( array $over, string $job = '' ): string {
			return ZRCPT_Invoice_Reader::facts( self::fields( $over ), $job )['address'];
		};
		$this->assertSame( '34 Sample Road, Northtown', $a( array(), '34 Sample Road, Northtown' ), 'the picked job\'s address first' );
		$this->assertSame( '12 Example Lane, Springfield, ZZ 00000', $a( array(), 'Northtown' ), 'unless it has no house number' );
		$this->assertSame( '12 Example Lane, Springfield', $a( array( 'address_full' => 'Springfield' ) ) );
		$this->assertSame( '12 Example Lane', $a( array( 'address_full' => '' ) ) );
		$this->assertSame( 'Ranch Road, Springfield', $a( array( 'address_full' => 'Ranch Road, Springfield', 'address_short' => 'Ranch Road' ) ), 'left for the builder to refuse' );
	}

	public function test_what_the_reviewer_should_check(): void {
		$this->assertSame( array(), ZRCPT_Invoice_Reader::checks( self::fields() ) );
		$this->assertStringContainsString( 'No count was read', ZRCPT_Invoice_Reader::checks( self::fields( array( 'units_net' => 0 ) ) )[0] );
		$this->assertStringContainsString( 'another address', ZRCPT_Invoice_Reader::checks( self::fields(), '34 Sample Road, Northtown' )[0] );
		$this->assertSame( array(), ZRCPT_Invoice_Reader::checks( self::fields(), '12 Example Ln, Springfield' ), 'the same house, written another way' );
	}
}
