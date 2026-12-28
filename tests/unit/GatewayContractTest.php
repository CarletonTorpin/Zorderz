<?php
/**
 * The website and its gateways sign requests the same way.
 *
 * The gateways are JavaScript and the website is PHP, so nothing but a test notices when one side changes how a request
 * is signed: both would still pass their own tests, and every request would be refused. gateway/contract-vectors.json holds
 * signatures worked out with a made-up secret. The gateways' and the mirror's tests check themselves against that file, and
 * this one does the same for the website: its arithmetic, and the classes that talk to the gateways (when they are here).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
}

final class GatewayContractTest extends TestCase {

	/** The shape zdz-docs-gate.js takes for sealed text: 's1:' and at least 56 characters of base64. */
	private const SEALED = '~^s1:(?=.{56,}\z)[A-Za-z0-9+/]+={0,2}\z~';

	private static function vectors(): array {
		$v = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/gateway/contract-vectors.json' ), true );
		self::assertIsArray( $v, 'gateway/contract-vectors.json reads as JSON' );
		return $v;
	}

	/** Gives a client a value it would otherwise read from the settings, whether or not it lets others see it. */
	private static function give( string $class, string $name, $value ): bool {
		if ( ! class_exists( $class, false ) || ! property_exists( $class, $name ) ) {
			return false;
		}
		$property = new ReflectionProperty( $class, $name );
		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}
		$property->setValue( null, $value );
		return true;
	}

	/** An address in the settings, and nothing left in the client from an earlier one. */
	private static function set_address( string $class, string $option, string $url ): void {
		$GLOBALS['zdz_test_options'][ $option ] = $url;
		if ( method_exists( $class, 'flush' ) ) {
			$class::flush();
		}
	}

	protected function tearDown(): void {
		foreach ( array( 'ZEST_Docs_Gate' => 'zest_docs_gate_url', 'ZML_3D' => 'zml_3d_gate_url' ) as $class => $option ) {
			unset( $GLOBALS['zdz_test_options'][ $option ] );
			foreach ( array( 'transport', 'secret', 'key', 'url' ) as $name ) {
				self::give( $class, $name, null );
			}
		}
	}

	/** One of the website's client classes, loaded; the test is skipped while it is not part of the build, or while another test's stand-in has its name. */
	private function client( string $class, string $file ): string {
		$path = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $file;
		if ( ! class_exists( $class, false ) && is_file( $path ) ) {
			require_once $path;
		}
		if ( ! class_exists( $class, false ) || realpath( $path ) !== realpath( (string) ( new ReflectionClass( $class ) )->getFileName() ) ) {
			$this->markTestSkipped( $class . ' is not part of this build.' );
		}
		return $class;
	}

	/** The secret the client signs with here: the vectors' own, or the constant's when the class reads nothing else. */
	private function secret_for( string $class, string $constant ): string {
		if ( self::give( $class, 'secret', self::vectors()['secret'] ) ) {
			return self::vectors()['secret'];
		}
		if ( ! defined( $constant ) ) {
			$this->markTestSkipped( $class . ' has no signing secret in this run.' );
		}
		return (string) constant( $constant );
	}

	/** What the client sent, given back by its stand-in transport. */
	private static function listen( string $class, array $answer ): stdClass {
		$sent             = new stdClass();
		$class::$transport = static function ( $url, $args ) use ( $sent, $answer ) {
			$sent->url     = (string) $url;
			$sent->body    = (string) ( $args['body'] ?? '' );
			$sent->headers = array_change_key_case( (array) ( $args['headers'] ?? array() ), CASE_LOWER );
			return array( 'response' => array( 'code' => 200 ), 'body' => (string) json_encode( $answer ) );
		};
		return $sent;
	}

	private function assert_signed( stdClass $sent, string $secret ): void {
		$names = array_map( 'strtolower', self::vectors()['headers'] );
		$time  = (string) ( $sent->headers[ $names['time'] ] ?? '' );
		$nonce = (string) ( $sent->headers[ $names['nonce'] ] ?? '' );
		$this->assertMatchesRegularExpression( '/^\d{9,11}\z/', $time, 'the time header' );
		$this->assertLessThan( 10, abs( time() - (int) $time ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{22,64}\z/', $nonce, 'the nonce header' );
		$this->assertSame( hash_hmac( 'sha256', $time . "\n" . $nonce . "\n" . $sent->body, $secret ), $sent->headers[ $names['sig'] ] ?? '', 'the signature header' );
	}

	public function test_the_website_s_arithmetic_gives_the_signatures_in_the_file(): void {
		$v = self::vectors();
		foreach ( $v['signed'] as $row ) {
			$this->assertSame( $row['sig'], hash_hmac( 'sha256', $v['time'] . "\n" . $v['nonce'] . "\n" . $row['over'], $v['secret'] ), $row['what'] );
		}
		foreach ( $v['tokens'] as $row ) {
			$body = rtrim( strtr( base64_encode( $row['json'] ), '+/', '-_' ), '=' );
			$this->assertSame( $row['token'], $body . '.' . hash_hmac( 'sha256', $row['purpose'] . '|' . $body, $v['secret'] ), $row['purpose'] );
		}
		$d = $v['derived_key'];
		$this->assertSame( $d['hex'], bin2hex( hash_hmac( 'sha256', 'zdz-docs|' . $d['purpose'], (string) base64_decode( $d['sealing_key'], true ), true ) ) );
	}

	public function test_the_documents_client_speaks_the_documents_gateway_s_language(): void {
		$v     = self::vectors();
		$class = $this->client( 'ZEST_Docs_Gate', 'estimate/includes/class-zest-docs-gate.php' );
		if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
		self::set_address( $class, 'zest_docs_gate_url', '' );
		$this->assertSame( '', $class::url(), 'no address unless one is set' );
		self::set_address( $class, 'zest_docs_gate_url', 'https://docs-gate.example.workers.dev/' );
		$secret = $this->secret_for( $class, 'ZDZ_DOCS_GATE_SECRET' );
		self::give( $class, 'key', $v['derived_key']['sealing_key'] );
		$sent        = self::listen( $class, array( 'ok' => true, 'result' => array( 'n' => 1 ) ) );
		$answer      = $class::call( 'doc.get', array( 'id' => 'd_1' ) );
		$this->assertSame( array( true, array( 'n' => 1 ) ), array( $answer['ok'], $answer['result'] ) );
		$this->assertSame( 'https://docs-gate.example.workers.dev/rpc', $sent->url );
		$this->assertSame( array( 'op' => 'doc.get', 'args' => array( 'id' => 'd_1' ) ), json_decode( $sent->body, true ) );
		$this->assert_signed( $sent, $secret );
		$class::call( 'stats' );
		$this->assertStringContainsString( '"args":{}', $sent->body, 'no arguments are an empty object, which the gateway asks for, not a list' );
		// What it seals is what the gateway takes for sealed, down to an empty document.
		foreach ( array( array(), array( 'name' => 'Alex Example' ) ) as $data ) {
			$this->assertMatchesRegularExpression( self::SEALED, $class::seal( $data ) );
			$this->assertSame( $data, $class::unseal( $class::seal( $data ) ) );
		}
		$this->assertSame( $v['derived_key']['hex'], bin2hex( $class::derived_key( $v['derived_key']['purpose'] ) ) );
		// A refusal keeps the gateway's code, and has words of its own that are not the ones for a code nobody knows.
		$class::$transport = static function () {
			return array( 'response' => array( 'code' => 409 ), 'body' => '{"ok":false,"error":"sent_to_billing","message":"for a developer"}' );
		};
		$refused = $class::call( 'doc.void', array( 'id' => 'd_1' ) );
		$this->assertSame( array( false, 'sent_to_billing', 409 ), array( $refused['ok'], $refused['error'], $refused['http'] ) );
		$this->assertNotSame( 'for a developer', $refused['message'] );
		$this->assertNotSame( $class::message_for( 'a_code_nobody_knows' ), $class::message_for( 'sent_to_billing' ) );
	}

	public function test_the_media_client_speaks_the_media_gateway_s_language(): void {
		$v     = self::vectors();
		$class = $this->client( 'ZML_3D', 'media/inc/class-zml-3d.php' );
		self::set_address( $class, 'zml_3d_gate_url', '' );
		$this->assertSame( '', $class::gate_url(), 'no address unless one is set' );
		self::set_address( $class, 'zml_3d_gate_url', 'https://media-gate.example.workers.dev/' );
		$secret = $this->secret_for( $class, 'ZDZ_MEDIA_GATE_SECRET' );
		$sent   = self::listen( $class, array( 'ok' => true, 'exists' => false ) );
		$class::gate_call( array( 'op' => 'stats' ) );
		$this->assertSame( 'https://media-gate.example.workers.dev/site', $sent->url );
		$this->assert_signed( $sent, $secret );
		// A grant is a token the gateway opens: the purpose is signed with it, and it ends.
		$key   = json_decode( $v['tokens'][1]['json'], true )['k'];
		$parts = explode( '.', rawurldecode( (string) substr( (string) strstr( $class::grant( $key ), '?g=' ), 3 ) ) );
		$this->assertCount( 2, $parts );
		$this->assertSame( hash_hmac( 'sha256', 'get|' . $parts[0], $secret ), $parts[1] );
		$says = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ) ), true );
		$this->assertSame( array( 'get', $key ), array( $says['p'], $says['k'] ) );
		$this->assertGreaterThan( time(), $says['x'] );
		$this->assertLessThanOrEqual( time() + 86400, $says['x'] );
	}
}
