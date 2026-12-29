<?php
/**
 * ZDZ_Core_FreshBooks::exchange(): one request, and what became of it. A caller that must never send a thing twice reads
 * from it whether a write can have arrived.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : 0; }
}
if ( ! class_exists( 'ZDZ_Core_FreshBooks', false ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-core-freshbooks.php';
}

final class CoreFreshbooksExchangeTest extends TestCase {

	/** Every request sent: [ url, args ]. */
	private $sent = array();

	protected function tearDown(): void { ZDZ_Core_FreshBooks::$transport = null; }

	/** The connection as signed in, whatever its settings; $renews: can its sign-in be renewed? $answers: what comes back, in order. */
	private function connection( array $answers, bool $renews = false, string $token = 'example-token', string $account = 'ACCT1' ) {
		$c = new class( $renews ) extends ZDZ_Core_FreshBooks {
			public $renewed = 0;
			private $may;
			public function __construct( bool $may ) { $this->may = $may; }
			public function refresh_token(): bool { $this->renewed++; return $this->may; }
		};
		foreach ( array( 'access_token' => $token, 'account_id' => $account ) as $k => $v ) {
			$p = new ReflectionProperty( 'ZDZ_Core_FreshBooks', $k );
			$p->setAccessible( true );
			$p->setValue( $c, $v );
		}
		$this->sent                     = array();
		ZDZ_Core_FreshBooks::$transport = function ( $url, $args ) use ( &$answers ) {
			$this->sent[] = array( $url, $args );
			return array_shift( $answers );
		};
		return $c;
	}

	private static function http( int $code, string $body = '{}' ): array { return array( 'response' => array( 'code' => $code ), 'body' => $body ); }

	public function test_an_answer_is_handed_back_whatever_its_code(): void {
		foreach ( array( 200, 201, 302, 404, 408, 422, 429, 500, 503 ) as $code ) {
			$r = $this->connection( array( self::http( $code, '<b>as it came</b>' ) ) )->exchange( 'POST', '/x', array(), array( 'a' => 1 ) );
			$this->assertSame( array( 'answered', $code, '<b>as it came</b>' ), array( $r['stage'], $r['code'], $r['body'] ) );
			$this->assertCount( 1, $this->sent, 'and asked once' );
		}
	}

	public function test_a_request_as_it_is_sent(): void {
		$this->connection( array( self::http( 200 ) ) )->exchange( 'get', '/accounting/account/ACCT1/users/clients', array( 'search[email]' => 'a b@example.com', 'include[]' => 'lines', 'odd key' => 1, 'page' => 2 ), null, 7 );
		list( $url, $args ) = $this->sent[0];
		$this->assertStringEndsWith( '/accounting/account/ACCT1/users/clients?search[email]=a%20b%40example.com&include[]=lines&page=2', $url );
		$this->assertSame( array( 'GET', 7, false ), array( $args['method'], $args['timeout'], isset( $args['body'] ) ) );
		$this->assertStringContainsString( 'example-token', $args['headers']['Authorization'] );
		$this->assertArrayHasKey( 'Api-Version', $args['headers'] );
	}

	public function test_a_write_never_follows_a_redirect(): void {
		foreach ( array( 'POST' => 0, 'PUT' => 0, 'GET' => 3 ) as $method => $follows ) {
			$this->connection( array( self::http( 200 ) ) )->exchange( $method, '/x' );
			$this->assertSame( $follows, $this->sent[0][1]['redirection'], $method );
		}
	}

	public function test_without_the_version_header_when_asked(): void {
		$this->connection( array( self::http( 200 ) ) )->exchange( 'PUT', '/x', array(), array( 'a' => 1 ), 5, false );
		$this->assertArrayNotHasKey( 'Api-Version', $this->sent[0][1]['headers'] );
	}

	public function test_no_wait_is_shorter_than_a_second_or_longer_than_thirty(): void {
		foreach ( array( -5 => 1, 0 => 1, 12 => 12, 900 => 30 ) as $asked => $gets ) {
			$this->connection( array( self::http( 200 ) ) )->exchange( 'GET', '/x', array(), null, $asked );
			$this->assertSame( $gets, $this->sent[0][1]['timeout'] );
		}
	}

	public function test_no_token_or_no_account_nothing_is_sent(): void {
		foreach ( array( array( '', 'ACCT1' ), array( 'example-token', '' ) ) as $of ) {
			$r = $this->connection( array( self::http( 200 ) ), false, $of[0], $of[1] )->exchange( 'POST', '/x' );
			$this->assertSame( array( 'no_sign_in', array() ), array( $r['stage'], $this->sent ) );
		}
	}

	public function test_a_failed_request_keeps_its_reason(): void {
		$r = $this->connection( array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ) )->exchange( 'POST', '/x' );
		$this->assertSame( array( 'no_answer', 0, 'cURL error 28: Operation timed out' ), array( $r['stage'], $r['code'], $r['reason'] ) );
		$this->assertCount( 1, $this->sent, 'never tried again here' );
	}

	public function test_a_copy_of_the_site_was_kept_from_sending(): void {
		$r = $this->connection( array( new WP_Error( 'zdz_staging_guard', 'blocked' ) ) )->exchange( 'POST', '/x' );
		$this->assertStringStartsWith( 'not sent: ', $r['reason'] );
	}

	public function test_a_sign_in_that_ran_out_is_renewed_and_the_request_sent_once_more(): void {
		$c = $this->connection( array( self::http( 401 ), self::http( 200, '{"ok":1}' ) ), true );
		$r = $c->exchange( 'POST', '/x', array(), array( 'a' => 1 ) );
		$this->assertSame( array( 'answered', 200, '{"ok":1}', 1, 2 ), array( $r['stage'], $r['code'], $r['body'], $c->renewed, count( $this->sent ) ) );
		$this->assertSame( $this->sent[0][1]['body'], $this->sent[1][1]['body'] );
	}

	public function test_one_that_cannot_be_renewed_sends_nothing_more(): void {
		$c = $this->connection( array( self::http( 401 ), self::http( 200 ) ) );
		$r = $c->exchange( 'POST', '/x' );
		$this->assertSame( array( 'sign_in_refused', 401, 1 ), array( $r['stage'], $r['code'], count( $this->sent ) ) );
	}

	public function test_refused_again_after_renewing_it_is_not_renewed_for_ever(): void {
		$c = $this->connection( array( self::http( 401 ), self::http( 401 ) ), true );
		$r = $c->exchange( 'POST', '/x' );
		$this->assertSame( array( 'answered', 401, 1, 2 ), array( $r['stage'], $r['code'], $c->renewed, count( $this->sent ) ) );
	}

	public function test_text_that_cannot_be_written_is_not_sent(): void {
		$r = $this->connection( array( self::http( 200 ) ) )->exchange( 'POST', '/x', array(), array( 'a' => "\xB1\x31" ) );
		$this->assertStringStartsWith( 'not sent: ', $r['reason'] );
		$this->assertSame( array(), $this->sent );
	}

	/* ─────────────────────────── a connection that only reads ─────────────────────────── */

	public function test_a_reader_sends_no_write_and_renews_nothing(): void {
		$r = $this->connection( array( self::http( 401 ) ), true )->reader();
		$this->assertSame( 'no_answer', $r->exchange( 'PUT', '/x', array(), array( 'a' => 1 ) )['stage'] );
		$this->assertSame( 'no_answer', $r->exchange( 'POST', '/x' )['stage'] );
		$this->assertSame( array(), $this->sent, 'a write never leaves the site' );
		$real = new class() extends ZDZ_Core_FreshBooks { public function __construct() {} };
		$this->assertFalse( $real->reader()->refresh_token(), 'its sign-in is the token service\'s to renew' );
	}

	public function test_a_document_by_its_id(): void {
		$answer = static function ( $id ): string { return (string) json_encode( array( 'response' => array( 'result' => array( 'invoice' => array( 'invoiceid' => $id, 'notes' => 'x' ) ) ) ) ); };
		$r      = $this->connection( array( self::http( 200, $answer( 9001 ) ) ) )->document( 'invoice', '9001' );
		$this->assertSame( array( 'found', 'x', 200 ), array( $r['state'], $r['doc']['notes'], $r['code'] ) );
		$this->assertStringEndsWith( '/invoices/invoices/9001?include[]=lines', $this->sent[0][0] );
		$state = function ( int $code, string $body ): string { return $this->connection( array( self::http( $code, $body ) ) )->document( 'invoice', '9001' )['state']; };
		$this->assertSame( 'none', $state( 404, '{"response":{"errors":[{"message":"not found"}]}}' ) );
		$this->assertSame( array( 'failed', 'failed', 'failed' ), array( $state( 404, '<html>' ), $state( 200, $answer( 7 ) ), $state( 503, '' ) ), 'a page of somebody else\'s, another document, no answer' );
		$this->assertSame( 'failed', $this->connection( array() )->document( 'payment', '9001' )['state'] );
		$this->assertSame( 'failed', $this->connection( array() )->document( 'invoice', '9001/x' )['state'] );
		$this->assertSame( array(), $this->sent );
	}

	public function test_which_document_a_request_has_changed(): void {
		$at   = 'https://api.freshbooks.com/accounting/account/ACCT1/';
		$ok   = self::http( 200, '{"response":{"result":{"estimate":{"estimateid":501,"notes":"now"}}}}' );
		$put  = array( 'method' => 'PUT', 'body' => '{"estimate":{"lines":[{"name":"Widget"}]}}' );
		$c    = ZDZ_Core_FreshBooks::change_of( $at . 'estimates/estimates/501', $put, $ok );
		$this->assertSame( array( 'estimate', '501', 'now', 'Widget' ), array( $c['kind'], $c['id'], $c['doc']['notes'], $c['sent'][0]['name'] ) );
		$c = ZDZ_Core_FreshBooks::change_of( $at . 'estimates/estimates', array( 'method' => 'POST' ), $ok );
		$this->assertSame( array( '501', null ), array( $c['id'], $c['sent'] ), 'a new one: its id is in the answer' );
		$c = ZDZ_Core_FreshBooks::change_of( $at . 'estimates/estimates/7', $put, $ok );
		$this->assertSame( array( '7', null ), array( $c['id'], $c['doc'] ), 'the answer of another document says nothing of this one' );
		$paid = self::http( 200, '{"response":{"result":{"payment":{"id":5,"invoiceid":9001,"amount":{"amount":"40.00"}}}}}' );
		$this->assertSame( array( 'kind' => 'invoice', 'id' => '9001', 'doc' => null, 'sent' => null ), ZDZ_Core_FreshBooks::change_of( $at . 'payments/payments', array( 'method' => 'POST', 'body' => '{"payment":{}}' ), $paid ), 'a payment is a change of its invoice' );
		$long = ZDZ_Core_FreshBooks::change_of( $at . 'estimates/estimates', array( 'method' => 'POST' ), $ok, 20 );
		$this->assertSame( array( '501', null ), array( $long['id'], $long['doc'] ), 'too long to take apart: its id alone' );
		foreach ( array(
			array( $at . 'estimates/estimates/501', array( 'method' => 'GET' ), $ok ),
			array( $at . 'estimates/estimates/501', $put, self::http( 422 ) ),
			array( $at . 'estimates/estimates/501', $put, new WP_Error( 'x', 'timed out' ) ),
			array( $at . 'users/clients/5', $put, $ok ),
			array( 'https://api.freshbooks.com.example.com/accounting/account/ACCT1/estimates/estimates/501', $put, $ok ),
		) as $x ) {
			$this->assertNull( ZDZ_Core_FreshBooks::change_of( ...$x ) );
		}
	}
}
