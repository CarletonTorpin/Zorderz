<?php
/**
 * The site's side of the documents gateway (ZEST_Docs_Gate): how a request is signed, what is sealed, what counts as set
 * up, the desk's own numbers, and money in whole minor units.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskGateTest extends TestCase {

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;

	protected function setUp(): void {
		list( $this->store ) = zdz_test_deskcore_start( array( 1 => array( 'administrator', 'AA' ) ) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	/* ---- signing: the gateway's own test vectors ---- */

	public function test_a_request_is_signed_as_the_gateway_reads_it(): void {
		$this->assertSame( '3229fad4396445505b7f0a55ef16b208319f00506368f1d58ba5c7a16c145800', ZEST_Docs_Gate::sign( '1700000000', str_repeat( 'A', 32 ), '{"op":"stats","args":{}}' ) );
		$this->assertSame( '305028121e798c121017c73e97b491a88bf912c65c86597732c2d493f55ff1c6', bin2hex( ZEST_Docs_Gate::derived_key( 'view' ) ) );
	}

	public function test_what_goes_on_the_wire(): void {
		$r = ZEST_Docs_Gate::call( 'stats' );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( 'https://docs.example.com/rpc', $this->store->urls[0] );
		ZEST_Docs_Gate::health();
		$this->assertSame( array( 0, 0 ), $this->store->hops, 'a signed request is never sent on to another address' );
		$h = $this->store->heads;
		$this->assertMatchesRegularExpression( '/^\d{10}\z/', $h['X-Zdz-Time'] );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{32}\z/', $h['X-Zdz-Nonce'] );
		$this->assertSame( ZEST_Docs_Gate::sign( $h['X-Zdz-Time'], $h['X-Zdz-Nonce'], '{"op":"stats","args":{}}' ), $h['X-Zdz-Sig'] );
	}

	public function test_a_nonce_is_never_used_twice(): void {
		ZEST_Docs_Gate::call( 'stats' );
		$first = $this->store->heads['X-Zdz-Nonce'];
		ZEST_Docs_Gate::call( 'stats' );
		$this->assertNotSame( $first, $this->store->heads['X-Zdz-Nonce'] );
	}

	/* ---- set up, or not ---- */

	/** @dataProvider missing */
	public function test_nothing_is_sent_until_everything_is_set( string $what ): void {
		if ( 'address' === $what ) {
			unset( $GLOBALS['zdz_test_options']['zest_docs_gate_url'] );
		} elseif ( 'secret' === $what ) {
			ZEST_Docs_Gate::$secret = 'too short';
		} else {
			ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x01", 31 ) );
		}
		$this->assertFalse( ZEST_Docs_Gate::configured() );
		$this->assertFalse( ZEST_Docs_Gate::parts()[ $what ] );
		$r = ZEST_Docs_Gate::call( 'stats' );
		$this->assertSame( 'not_configured', $r['error'] );
		$this->assertSame( array(), $this->store->calls );
	}

	public static function missing(): array {
		return array( array( 'address' ), array( 'secret' ), array( 'key' ) );
	}

	/** @dataProvider addresses */
	public function test_only_a_plain_https_address_counts( string $url, bool $ok ): void {
		$GLOBALS['zdz_test_options']['zest_docs_gate_url'] = $url;
		$this->assertSame( $ok ? rtrim( $url, '/' ) : '', ZEST_Docs_Gate::url() );
	}

	public static function addresses(): array {
		return array(
			array( 'https://docs.example.com', true ), array( 'https://docs.example.com:8443/gate/', true ),
			array( 'http://docs.example.com', false ), array( 'https://docs.example.com/?a=1', false ), array( 'https://user@docs.example.com', false ), array( '', false ),
		);
	}

	public function test_the_credentials_page_holds_the_address_and_seals_the_two_keys(): void {
		if ( ! class_exists( 'ZDZ_Core_Crypto' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-crypto.php';
		}
		$s = ZEST_Docs_Gate::credentials_service( array( 'other' => 1 ) );
		$this->assertSame( array( 'other', 'docs_gate' ), array_keys( $s ) );
		$f = $s['docs_gate']['fields'];
		$this->assertSame( array( false, true, true ), array( $f['url'][1], $f['secret'][1], $f['sealing_key'][1] ) );
		$this->assertSame( 'zest_docs_gate_url', $s['docs_gate']['canonical']['url'] );
		$this->assertSame( array( 'zdz_core_docs_gate_secret', 'zdz_core_docs_key' ), ZEST_Docs_Gate::export_secret_names( array() ) );
		$this->assertCount( 0, ZEST_Docs_Gate::salt_watch( array(), array( 'auth' ) ) );
		$GLOBALS['zdz_test_options']['zdz_core_docs_key'] = 'sealed';
		$this->assertCount( 1, ZEST_Docs_Gate::salt_watch( array(), array( 'auth' ) ) );
		$this->assertCount( 0, ZEST_Docs_Gate::salt_watch( array(), array( 'nonce' ) ) );
	}

	/* ---- refusals ---- */

	public function test_a_refusal_is_a_code_with_this_site_s_own_words(): void {
		$this->store->wrong['stats'] = array( 'down', 'rubbish', 'approved', 'not-a-code<b>' );
		$this->assertSame( 'unreachable', ZEST_Docs_Gate::call( 'stats' )['error'] );
		$this->assertSame( 'bad_answer', ZEST_Docs_Gate::call( 'stats' )['error'] );
		$r = ZEST_Docs_Gate::call( 'stats' );
		$this->assertSame( array( 'approved', ZEST_Docs_Gate::message_for( 'approved' ) ), array( $r['error'], $r['message'] ) );
		$this->assertStringNotContainsString( 'developer', $r['message'] );
		$this->assertSame( 'notacodeb', ZEST_Docs_Gate::call( 'stats' )['error'] );
	}

	public function test_which_refusals_may_hide_a_write(): void {
		foreach ( array( 'unreachable' => true, 'bad_answer' => true, 'server_error' => true, 'number_taken' => false, 'approved' => false ) as $code => $may ) {
			$this->assertSame( $may, ZEST_Docs_Gate::maybe_saved( array( 'ok' => false, 'error' => $code ) ), $code );
		}
		$this->assertFalse( ZEST_Docs_Gate::maybe_saved( array( 'ok' => true ) ) );
	}

	public function test_health_says_whether_the_gateway_is_set_up_on_its_side(): void {
		$this->assertSame( array( 'ok' => true, 'version' => '1.0.0', 'ready' => array( 'database' => true, 'bucket' => true, 'gate_secret' => true ), 'history' => false ), ZEST_Docs_Gate::health(), 'a gateway from before the history says nothing of one' );
		$this->store->health['history'] = true;
		$this->assertTrue( ZEST_Docs_Gate::health()['history'] );
		$this->store->health = array( 'ok' => true, 'service' => 'something-else' );
		$this->assertSame( 'bad_answer', ZEST_Docs_Gate::health()['error'] );
	}

	/* ---- sealing ---- */

	public function test_what_is_sealed_opens_only_with_the_same_key(): void {
		$blob = ZEST_Docs_Gate::seal( array( 'name' => 'Morgan Example', 'n' => 3 ) );
		$this->assertStringStartsWith( 's1:', $blob );
		$this->assertStringNotContainsString( 'Morgan', base64_decode( substr( $blob, 3 ) ) );
		$this->assertSame( array( 'name' => 'Morgan Example', 'n' => 3 ), ZEST_Docs_Gate::unseal( $blob ) );
		$this->assertNotSame( $blob, ZEST_Docs_Gate::seal( array( 'name' => 'Morgan Example', 'n' => 3 ) ) );
		ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x02", 32 ) );
		$this->assertNull( ZEST_Docs_Gate::unseal( $blob ) );
	}

	/** @dataProvider junk */
	public function test_anything_else_opens_as_nothing( $v ): void {
		$this->assertNull( ZEST_Docs_Gate::unseal( $v ) );
	}

	public static function junk(): array {
		return array( array( null ), array( '' ), array( 'plain' ), array( 's1:' ), array( 's1:####' ), array( 's1:' . base64_encode( str_repeat( 'x', 80 ) ) ), array( array() ) );
	}

	public function test_what_cannot_be_written_is_never_sealed_as_nothing(): void {
		$this->assertSame( '', ZEST_Docs_Gate::seal( array( 'name' => "\xB1\x31" ) ) );
	}

	/* ---- numbers ---- */

	public function test_the_desk_s_numbers_have_a_shape_of_their_own(): void {
		for ( $i = 0; $i < 40; $i++ ) {
			$n = ZEST_Docs_Gate::new_number( $i % 2 ? 'invoice' : 'estimate' );
			$this->assertMatchesRegularExpression( '/^DESK-' . ( $i % 2 ? 'I' : 'E' ) . '-' . wp_date( 'md' ) . '-[A-HJKMNP-Z2-9]{4}\z/', $n );
			$this->assertTrue( ZEST_Docs_Gate::is_temp_number( $n ) );
			$this->assertFalse( ZEST_Docs_Gate::looks_like_code( $n ) );
		}
		foreach ( array( '1001', 'DESK-X-0105-ABCD', 'DESK-E-0105-ABC1', 'DESK-E-0105-ABCO', 'desk-e-0105-abcd', "DESK-E-0105-ABCD\n", 1001, null ) as $no ) {
			$this->assertFalse( ZEST_Docs_Gate::is_temp_number( $no ) );
		}
	}

	public function test_a_number_that_reads_like_a_gate_code_is_never_drawn(): void {
		$this->assertTrue( ZEST_Docs_Gate::looks_like_code( 'DESK-E-0105-GATE' ) );
		$this->assertTrue( ZEST_Docs_Gate::looks_like_code( 'DESK-E-0105-XKEY' ) );
	}

	/* ---- money ---- */

	/** @dataProvider amounts */
	public function test_an_amount_as_typed( string $typed, ?int $cents ): void {
		$this->assertSame( $cents, ZEST_Docs_Gate::cents( $typed ) );
	}

	public static function amounts(): array {
		return array(
			array( '80', 8000 ), array( '$1,234.5', 123450 ), array( ' 12.34 ', 1234 ), array( '.5', 50 ), array( '7.', 700 ), array( '-3.05', -305 ), array( '0', 0 ),
			array( '12,50', null ), array( '1,23,456', null ), array( '1.234', null ), array( 'ten', null ), array( '', null ), array( '1e3', null ), array( '1234567890', 123456789000 ), array( '12345678901234', null ),
		);
	}

	public function test_an_amount_with_the_business_s_own_sign(): void {
		ZDZ_Business_Profile::set( array( 'locale' => array( 'currency' => 'GBP', 'currency_sign' => '£' ) ) );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 1250, ZEST_Docs_Gate::cents( '£12.50' ) );
	}

	public function test_money_is_written_from_whole_units(): void {
		$this->assertSame( array( '1234.50', '0.05', '-3.05', '0.00' ), array_map( array( 'ZEST_Docs_Gate', 'money' ), array( 123450, 5, -305, 0 ) ) );
	}

	/** @dataProvider lines */
	public function test_a_line_is_worked_out_without_floating_point( $qty, int $rate, ?int $amount ): void {
		$this->assertSame( $amount, ZEST_Docs_Gate::line_cents( $qty, $rate ) );
	}

	public static function lines(): array {
		return array(
			array( '2', 1050, 2100 ), array( '1.5', 333, 500 ), array( '0.3333', 100, 33 ), array( '2.005', 1000, 2005 ), array( '0.0001', 5000, 1 ), array( 3, 100, 300 ), array( '1', -250, -250 ),
			array( 'two', 100, null ), array( '1.23456', 100, null ), array( '-1', 100, null ), array( '', 100, null ),
		);
	}
}
