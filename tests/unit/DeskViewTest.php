<?php
/**
 * The customer's own page of an estimate or invoice the Document desk sent. It is public (no sign-in), so most of this is
 * about what a stranger can and cannot do with it:
 *
 *   - the route: the two addresses and nothing else, before the theme's sign-in gate; a link cut or added to on the way;
 *   - a link checks itself; every link that does not open gets one and the same 404, byte for byte;
 *   - never cached, never indexed, strict headers on every answer;
 *   - the page: escaped, codes cut, no link on it, one script; the invoice with its money and how to pay it;
 *   - approve: once, for the version the page showed, its sender told by number only;
 *   - Download PDF; viewed and engaged; the limits; the team's preview; accounts that get nothing;
 *   - a link past its days says so and nothing more; an estimate that asks too large a deposit is not offered;
 *   - the store and the logs never hear the link, a name or an address.
 *
 * The store is a stand-in that answers as the documents gateway does.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-pages-stubs.php';

final class DeskViewTest extends TestCase {

	const PHONE = '555-0142';
	const HOME  = 'https://app.example.com';

	/** @var ZDZ_Test_DeskPg_Store */
	private $store;
	/** @var array[] */
	private $told = array();
	/** @var array */
	private $server;

	protected function setUp(): void {
		if ( ! class_exists( 'ZEST_Desk' ) || ! function_exists( 'sodium_crypto_secretbox' ) ) {
			$this->markTestSkipped( 'the Document desk, or libsodium, is not here' );
		}
		zdz_test_deskpg_reset();
		unset( $GLOBALS['zdz_test_home'] );
		$GLOBALS['zdz_test_options'] = array(
			'zest_docs_gate_url' => 'https://gate.example.com',
			'zest_desk_since'    => '2026-12-01T00:00:00Z',
			'blogname'           => 'Example Co',
			ZDZ_Business_Profile::OPTION => array(
				'identity' => array( 'name' => 'Example Co' ),
				'contact'  => array( 'phone' => self::PHONE, 'address' => array( 'country' => 'US' ) ),
				'brand'    => array( 'logo' => array( 'wide' => array( 'dark' => self::HOME . '/wp-content/uploads/logo.png' ) ) ),
			),
		);
		ZDZ_Business_Profile::flush();
		$GLOBALS['zdz_test_current_user']   = 0;
		$GLOBALS['zdz_test_user_roles']     = array( 11 => array( 'zdz_sales' ), 12 => array( 'zdz_general' ), 13 => array( 'customer' ), 14 => array( 'subscriber' ), 15 => array( 'zdz_tech' ), 16 => array() );
		$GLOBALS['zdz_test_user_caps']      = array( 11 => array( 'zdz_access_app' ), 12 => array( 'zdz_access_app' ), 15 => array( 'zdz_access_app' ) );
		$GLOBALS['zdz_test_user_meta']      = array();
		$GLOBALS['zdz_test_deskpg_rules']   = array();
		$GLOBALS['zdz_test_deskpg_flushes'] = array();
		$GLOBALS['zdz_test_deskpg_jobs']    = array();
		$GLOBALS['wpdb']                    = new ZDZ_Test_DeskPg_DB();
		$this->store                        = new ZDZ_Test_DeskPg_Store();
		ZEST_Docs_Gate::$transport          = $this->store;
		ZEST_Docs_Gate::$secret             = 'unit-test-signing-secret-0123456789abcdef';
		ZEST_Docs_Gate::$key                = base64_encode( str_repeat( "\x07", 32 ) );
		ZEST_Docs_Gate::flush_creds();
		ZEST_Desk::flush();
		ZDZ_Privacy_View::flush();
		$this->told              = array();
		$told                    = &$this->told;
		ZEST_Desk_View::$teller  = static function ( $to, $words, $number ) use ( &$told ) {
			$told[] = array( $to, $words, $number, ZDZ_Client_IP::get(), $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '' );
		};
		$this->server          = $_SERVER;
		ZEST_Desk_View::$now   = 1798000000;   // the limits' own clock stands still
	}

	protected function tearDown(): void {
		$_SERVER = null !== $this->server ? $this->server : $_SERVER;
		if ( class_exists( 'ZEST_Desk' ) ) {
			ZEST_Docs_Gate::$transport = null;
			ZEST_Docs_Gate::$secret    = null;
			ZEST_Docs_Gate::$key       = null;
			ZEST_Desk_View::$teller    = null;
			ZEST_Desk_View::$now       = null;
			ZEST_Desk::flush();
		}
		zdz_test_deskpg_forget();
		foreach ( array( 'options', 'transients', 'filters', 'current_user', 'user_roles', 'user_caps', 'user_meta', 'deskpg_rules', 'deskpg_flushes', 'deskpg_jobs', 'home' ) as $k ) {
			unset( $GLOBALS[ 'zdz_test_' . $k ] );
		}
		unset( $GLOBALS['wpdb'] );
	}

	private function ask( string $token, string $method = 'GET', array $post = array(), string $kind = 'estimate', string $ip = '192.0.2.10' ): array {
		return ZEST_Desk_View::handle( $token, $method, array(), $post, array( 'REMOTE_ADDR' => $ip ), $kind );
	}

	/**
	 * A page without what chance writes on it: the document's own link (43 characters drawn at random) and the form's token (64
	 * hex digits). Either can spell "href" or the digits of a gate code, and then a check for those finds what nobody wrote.
	 */
	private static function but_chance( string $page, string $token ): string {
		return zdz_test_but_hashes( str_replace( $token, 'the-link', $page ) );
	}

	private function form( string $token, string $act, int $v = 1, array $more = array() ): array {
		return $more + array( 'act' => $act, 'v' => (string) $v, 'pt' => ZEST_Desk_View::page_token( hash( 'sha256', $token ), $v ) );
	}

	private static function limits_gone(): void {
		$GLOBALS['zdz_test_transients'] = array();
	}

	/* ── the route ───────────────────────────────────────────────────── */

	public function test_the_two_addresses_and_nothing_else(): void {
		ZEST_Desk_View::add_rewrite();
		$this->assertSame( array(
			array( '^estimate/([A-Za-z0-9_-]{43})/?$', 'index.php?zest_desk_view=$matches[1]', 'top' ),
			array( '^invoice/([A-Za-z0-9_-]{43})/?$', 'index.php?zest_desk_view=$matches[1]', 'top' ),
		), $GLOBALS['zdz_test_deskpg_rules'] );
		$this->assertContains( 'zest_desk_view', ZEST_Desk_View::query_vars( array( 'p' ) ) );
		$t = str_repeat( 'k', 43 );
		$this->assertSame( self::HOME . '/estimate/' . $t . '/', ZEST_Desk_View::url( $t ) );
		$this->assertSame( self::HOME . '/invoice/' . $t . '/', ZEST_Desk_View::url( $t, 'invoice' ) );
		foreach ( array(
			"/estimate/$t/" => 'estimate', "/estimate/$t" => 'estimate', "/invoice/$t/?utm=1" => 'invoice',
			"/estimate/$t/more" => '', "/estimate/$t//" => '', '/?zest_desk_view=' . $t => '', "/about/?zest_desk_view=$t" => '', "/Estimate/$t/" => '',
			"/shop/estimate/$t/" => '',
		) as $uri => $kind ) {
			$this->assertSame( $kind, ZEST_Desk_View::route_kind( $t, $uri ), $uri );
		}
		$GLOBALS['zdz_test_home'] = 'https://example.com/shop';
		$this->assertSame( 'estimate', ZEST_Desk_View::route_kind( $t, "/shop/estimate/$t/" ) );
		$this->assertSame( '', ZEST_Desk_View::route_kind( $t, "/estimate/$t/" ) );
	}

	public function test_a_link_cut_or_added_to_on_the_way_is_known_for_one(): void {
		$t = str_repeat( 'k', 43 );
		foreach ( array( "/estimate/$t.", "/estimate/$t)/", '/estimate/' . substr( $t, 1 ) . '/', "/estimate/$t/)", "/estimate/$t/%29", "/invoice/$t/,", "/invoice/$t/%E2%80%9D", '/estimate/x', "/estimate/$t/?a=b" ) as $uri ) {
			$this->assertTrue( ZEST_Desk_View::cut_link( $uri ), $uri );
		}
		foreach ( array( '/estimate/', '/estimate', '/invoice/', "/estimate/$t/feed/", '/estimate/x/page/2/', "/estimate/$t/more", '/estimates/x/', '/blog/estimate/x/', '/', '/wp-login.php' ) as $uri ) {
			$this->assertFalse( ZEST_Desk_View::cut_link( $uri ), $uri );
		}
		$GLOBALS['zdz_test_home'] = 'https://example.com/shop';
		$this->assertTrue( ZEST_Desk_View::cut_link( '/shop/estimate/x/' ) );
		$this->assertFalse( ZEST_Desk_View::cut_link( '/estimate/x/' ) );
		$this->assertFalse( ZEST_Desk_View::cut_link( '/shopping/estimate/x/' ) );
	}

	public function test_the_rules_are_written_once_a_version(): void {
		ZEST_Desk_View::maybe_flush();
		ZEST_Desk_View::maybe_flush();
		$this->assertSame( defined( 'ZEST_VERSION' ) ? array( false ) : array(), $GLOBALS['zdz_test_deskpg_flushes'] );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_View::FLUSHED ] = 'an older one';
		$GLOBALS['zdz_test_deskpg_flushes']                     = array();
		ZEST_Desk_View::maybe_flush();
		ZEST_Desk_View::maybe_flush();
		$this->assertSame( array( false ), $GLOBALS['zdz_test_deskpg_flushes'] );
	}

	public function test_privacy_view_is_told_the_links_are_keys(): void {
		$rows = ZEST_Desk_View::secret_links( array( 'receipt' ) );
		$this->assertSame( 'receipt', $rows[0] );
		$this->assertSame( array( 'path' => 'estimate', 'query' => 'zest_desk_view', 'key' => 'token' ), $rows[1] );
		$this->assertSame( array( 'path' => 'invoice', 'query' => 'zest_desk_view', 'key' => 'token' ), $rows[2] );
	}

	/* ── the link itself ─────────────────────────────────────────────── */

	public function test_a_link_checks_itself(): void {
		$t = ZEST_Desk_View::new_token();
		$this->assertSame( 1, preg_match( '/^[A-Za-z0-9_-]{43}\z/', $t ) );
		$this->assertTrue( ZEST_Desk_View::token_ok( $t ) );
		$this->assertNotSame( $t, ZEST_Desk_View::new_token() );
		for ( $i = 0; $i < 43; $i++ ) {
			$x       = $t;
			$x[ $i ] = 'A' === $x[ $i ] ? 'B' : 'A';
			$this->assertFalse( ZEST_Desk_View::token_ok( $x ), 'character ' . $i );
		}
		// the last character's spare bits: one spelling only
		$all = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
		$ok  = 0;
		foreach ( str_split( $all ) as $c ) {
			$ok += ZEST_Desk_View::token_ok( substr( $t, 0, 42 ) . $c ) ? 1 : 0;
		}
		$this->assertSame( 1, $ok );
		foreach ( array( '', substr( $t, 1 ), $t . 'x', $t . "\n", str_repeat( 'A', 43 ), rtrim( strtr( base64_encode( str_repeat( "\1", 32 ) ), '+/', '-_' ), '=' ) ) as $bad ) {
			$this->assertFalse( ZEST_Desk_View::token_ok( $bad ) );
		}
		ZEST_Docs_Gate::$key = base64_encode( str_repeat( "\x08", 32 ) );
		$this->assertFalse( ZEST_Desk_View::token_ok( $t ), 'another site\'s key' );
		ZEST_Docs_Gate::$key = '';
		$this->assertSame( '', ZEST_Desk_View::new_token(), 'no key: no link' );
		$this->assertFalse( ZEST_Desk_View::token_ok( $t ) );
	}

	public function test_every_link_that_does_not_open_gets_the_same_answer(): void {
		list( , $live )    = $this->store->seed();
		list( , $void )    = $this->store->seed( array( 'status' => 'void' ) );
		list( , $invoice ) = $this->store->seed( array( 'kind' => 'invoice' ) );
		list( $off, $offed ) = $this->store->seed();
		$this->store->docs[ $off ]['view_hash'] = '';
		$changed     = $live;
		$changed[10] = 'A' === $changed[10] ? 'B' : 'A';
		$answers = array(
			'cut'                   => $this->ask( substr( $live, 0, 42 ) ),
			'longer'                => $this->ask( $live . 'x' ),
			'a character changed'   => $this->ask( $changed ),
			'empty'                 => $this->ask( '' ),
			'made up'               => $this->ask( str_repeat( 'A', 43 ) ),
			'never sent'            => $this->ask( ZEST_Desk_View::new_token() ),
			'void'                  => $this->ask( $void ),
			'turned off'            => $this->ask( $offed ),
			'an invoice\'s'         => $this->ask( $invoice ),
			'an estimate\'s'        => $this->ask( $live, 'GET', array(), 'invoice' ),
			'made up, posted'       => $this->ask( str_repeat( 'A', 43 ), 'POST', array( 'act' => 'approve' ) ),
			'void, approve'         => $this->ask( $void, 'POST', $this->form( $void, 'approve' ) ),
			'void, a PDF'           => $this->ask( $void, 'POST', $this->form( $void, 'pdf' ) ),
			'turned off, seen'      => $this->ask( $offed, 'POST', $this->form( $offed, 'seen', 1, array( 'level' => 'viewed' ) ) ),
		);
		$first = reset( $answers );
		$this->assertSame( 404, $first['status'] );
		foreach ( $answers as $why => $r ) {
			$this->assertSame( $first, $r, $why );
		}
		$this->assertStringContainsString( 'This link is no longer available. Please contact us.', $first['body'] );
		$this->assertStringContainsString( 'Example Co: ' . self::PHONE, $first['body'] );
		$this->assertSame( 0, preg_match( '/<a[\s>]|href|tel:|<script|<form|DESK-|Alex/i', $first['body'] ) );
		$heard = json_encode( $this->store->calls );
		foreach ( array( $live, $void, $offed, $invoice, $changed ) as $t ) {
			$this->assertStringNotContainsString( $t, $heard, 'the store hears a hash, never the link' );
		}
		$this->store->calls = array();
		$this->ask( $changed );
		$this->ask( str_repeat( 'A', 43 ), 'POST', array( 'act' => 'approve' ) );
		$this->assertSame( array(), $this->store->calls, 'a made-up link never costs a call' );
		$head = $this->ask( $changed, 'HEAD' );
		$this->assertSame( array( 404, '' ), array( $head['status'], $head['body'] ) );
	}

	/* ── headers ─────────────────────────────────────────────────────── */

	public function test_every_answer_is_never_cached_never_indexed_and_strict(): void {
		list( , $t )      = $this->store->seed();
		list( , $old )    = $this->store->seed( array( 'emailed_at' => '2020-01-01T00:00:00Z', 'view_at' => '2020-01-01T00:00:00Z' ) );
		$answers          = array(
			'the page'     => $this->ask( $t ),
			'404'          => $this->ask( 'x' ),
			'HEAD'         => $this->ask( $t, 'HEAD' ),
			'400'          => $this->ask( $t, 'POST', array( 'act' => 'nope' ) ),
			'405'          => $this->ask( $t, 'PUT' ),
			'expired'      => $this->ask( $old ),
			'seen'         => $this->ask( $t, 'POST', $this->form( $t, 'seen', 1, array( 'level' => 'viewed' ) ) ),
			'a PDF'        => $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) ),
			'approved'     => $this->ask( $t, 'POST', $this->form( $t, 'approve' ) ),
		);
		$this->store->down = true;
		$answers['503']    = $this->ask( $t );
		$this->assertSame( array( 200, 404, 200, 400, 405, 404, 204, 200, 303, 503 ), array_values( array_column( $answers, 'status' ) ) );
		$js  = defined( 'ZEST_URL' ) ? ZEST_URL . 'assets/js/desk-view.js' : null;
		$csp = "default-src 'none'; script-src " . ( null !== $js ? $js : "'none'" ) . "; style-src 'unsafe-inline'; img-src " . self::HOME . "/wp-content/uploads/logo.png; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; connect-src 'self'";
		foreach ( $answers as $why => $r ) {
			foreach ( array( 'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY' ) as $k => $v ) {
				$this->assertSame( $v, $r['headers'][ $k ] ?? null, "$why: $k" );
			}
			if ( 'a PDF' !== $why ) {
				$this->assertSame( $csp, $r['headers']['Content-Security-Policy'], $why );
				$this->assertSame( 'text/html; charset=utf-8', $r['headers']['Content-Type'], $why );
			}
			foreach ( $r['headers'] as $k => $v ) {
				$this->assertSame( 1, preg_match( '/^[\x20-\x7E]*\z/', $v ), "$why: $k holds nothing that could start another header" );
			}
		}
		$this->assertTrue( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE );
		$this->assertSame( 'GET, POST, HEAD', $answers['405']['headers']['Allow'] );
	}

	public function test_a_logo_address_can_never_change_the_header(): void {
		$with = static function ( string $url ): string {
			$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ]['brand']['logo']['wide']['dark'] = $url;
			ZDZ_Business_Profile::flush();
			preg_match( "/img-src ([^;]*);/", ZEST_Desk_View::headers()['Content-Security-Policy'], $m );
			return $m[1];
		};
		$this->assertSame( self::HOME . '/logo.png', $with( self::HOME . '/logo.png?v=3#top' ), 'a header names no query' );
		$this->assertSame( self::HOME . '/%C3%A9toile%20bleue.png', $with( self::HOME . '/étoile bleue.png' ) );
		foreach ( array( self::HOME . "/a.png; script-src *", self::HOME . "/a.png,b", self::HOME . "/a'.png", 'http://example.com/a.png', '//example.com/a.png', 'data:image/png;base64,AA', '' ) as $bad ) {
			$this->assertSame( "'none'", $with( $bad ), $bad );
		}
		list( , $t ) = $this->store->seed();
		$this->assertStringNotContainsString( '<img', $this->ask( $t )['body'], 'no logo in the header: none on the page' );
	}

	/* ── the page ────────────────────────────────────────────────────── */

	public function test_the_estimate_as_its_customer_sees_it(): void {
		list( $id, $t ) = $this->store->seed( array(), array(
			'customer' => array( 'name' => 'Alex <b>Bold</b> & "Sons" O\'Example', 'first' => 'Alex', 'last' => 'O\'Example', 'email' => 'alex@example.com', 'street' => '100 Example Way, gate code 4321', 'city' => 'Springfield', 'state' => 'CA', 'zip' => '00000' ),
			'lines'    => array( zdz_test_deskpg_line( 'Widget <i>x</i>', 12500, '2', "Line one\nLine 2 < 3 & 4 > 1" ), zdz_test_deskpg_line( 'Gadget', 125050 ) ),
			'notes'    => 'A <script>alert(1)</script> note',
		) );
		$r = $this->ask( $t );
		$h = $r['body'];
		$this->assertSame( 200, $r['status'] );
		foreach ( array( 'Example Co', 'Prepared For', '12/17/2026', $this->store->docs[ $id ]['number'], 'REF-1001', '$1,500.50', 'Due upon completion', 'Approve estimate', 'Questions? Reply to the email this came in, or call ' . self::PHONE . '.',
			'Alex &lt;b&gt;Bold&lt;/b&gt; &amp; &quot;Sons&quot; O&#039;Example', 'Line 2 &lt; 3 &amp; 4 &gt; 1', 'A &lt;script&gt;alert(1)&lt;/script&gt; note' ) as $w ) {
			$this->assertStringContainsString( $w, $h );
		}
		$bare = self::but_chance( $h, $t );
		$this->assertStringContainsString( '<form method="post" action="', $bare );
		$this->assertStringNotContainsString( '4321', $bare, 'a gate code is cut' );
		$this->assertStringNotContainsString( 'alex@example.com', $h, 'the email address is never shown' );
		preg_match_all( '/<a[\s>]|href|tel:|mailto:|<svg|<iframe|\son[a-z]+=|javascript:|<b>|<i>/i', $bare, $found );
		$this->assertSame( array(), $found[0], 'nothing on the page is a link, and nothing typed is markup' );
		$this->assertSame( 1, preg_match_all( '/<img\s/i', $h ) );
		$this->assertStringContainsString( '<img src="' . self::HOME . '/wp-content/uploads/logo.png"', $h );
		$this->assertLessThanOrEqual( 1, substr_count( strtolower( $h ), '<script' ) );
		$url = ZEST_Desk_View::url( $t );
		$pt  = ZEST_Desk_View::page_token( hash( 'sha256', $t ), 1 );
		$this->assertStringContainsString( '<form method="post" action="' . $url . '" style="margin:0;"><input type="hidden" name="act" value="approve"><input type="hidden" name="v" value="1"><input type="hidden" name="pt" value="' . $pt . '">', $h );
		if ( defined( 'ZEST_URL' ) ) {
			$this->assertStringContainsString( ' data-pt="' . $pt . '" data-v="1" data-url="' . $url . '"', $h );
			$this->assertStringContainsString( '<script src="' . ZEST_URL . 'assets/js/desk-view.js', $h );
		}
		$this->assertStringContainsString( '<html lang="en-US">', $h );
		$this->assertSame( 0, preg_match( '/[\x{2013}\x{2014}]/u', $h ) );
		$this->assertSame( array( 1, 0, 0, null ), array( $this->store->docs[ $id ]['opened_count'], $this->store->docs[ $id ]['viewed_count'], $this->store->docs[ $id ]['engaged_count'], $this->store->docs[ $id ]['approved_at'] ), 'following the link is "opened", and nothing else' );
	}

	public function test_the_page_never_waits_on_being_counted(): void {
		list( $id, $t )    = $this->store->seed();
		$this->store->fail = 'doc.seen';
		$this->assertStringContainsString( 'Approve estimate', $this->ask( $t )['body'] );
		$this->store->fail = '';
		$this->assertSame( array( 200, '' ), array( $this->ask( $t, 'HEAD' )['status'], $this->ask( $t, 'HEAD' )['body'] ) );
		$this->assertSame( 0, $this->store->docs[ $id ]['opened_count'], 'HEAD is counted as nothing' );
	}

	public function test_what_cannot_be_shown_says_so_and_never_that_it_is_gone(): void {
		list( $id, $t )    = $this->store->seed();
		$this->store->down = true;
		$r                 = $this->ask( $t );
		$this->assertSame( 503, $r['status'] );
		$this->assertStringContainsString( 'This estimate cannot be shown right now. Please try again in a few minutes, or call us at ' . self::PHONE . '.', $r['body'] );
		$this->store->down = false;
		$this->assertStringContainsString( 'This invoice cannot be shown right now.', $this->unset_gateway( function () use ( $t ) {
			return $this->ask( $t, 'GET', array(), 'invoice' );
		} )['body'] );
		// another document's body, or one locked with another key, is never drawn
		list( $other ) = $this->store->seed();
		$own           = $this->store->docs[ $id ]['body'];
		foreach ( array( $this->store->docs[ $other ]['body'], ZEST_Docs_Gate::seal( array( 'kind' => 'invoice', 'number' => $this->store->docs[ $id ]['number'] ) ), 's1:AAAA', '', null ) as $body ) {
			$this->store->docs[ $id ]['body'] = $body;
			$this->assertSame( 503, $this->ask( $t )['status'] );
		}
		$this->store->docs[ $id ]['body'] = $own;
		$this->assertSame( 200, $this->ask( $t )['status'] );
		// whatever goes wrong inside, a plain answer
		$this->store->before = static function () {
			throw new RuntimeException( 'broken' );
		};
		$r = $this->ask( $t );
		$this->assertSame( 503, $r['status'] );
		$this->assertStringNotContainsString( 'broken', $r['body'] );
	}

	private function unset_gateway( callable $f ): array {
		$url = $GLOBALS['zdz_test_options']['zest_docs_gate_url'];
		unset( $GLOBALS['zdz_test_options']['zest_docs_gate_url'] );
		$r = $f();
		$this->assertSame( 503, $r['status'] );
		$GLOBALS['zdz_test_options']['zest_docs_gate_url'] = $url;
		return $r;
	}

	public function test_a_business_without_a_phone_asks_for_a_reply(): void {
		unset( $GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ]['contact']['phone'] );
		ZDZ_Business_Profile::flush();
		list( , $t )    = $this->store->seed();
		list( , $held ) = $this->store->seed( array(), array( 'notes' => '50% deposit due at signing.' ) );
		list( , $old )  = $this->store->seed( array( 'emailed_at' => '2020-01-01T00:00:00Z', 'view_at' => '2020-01-01T00:00:00Z' ) );
		$this->assertStringContainsString( 'Questions? Reply to the email this came in.</p>', $this->ask( $t )['body'] );
		$this->assertStringContainsString( 'approved just now. Reply to the email it came in.', $this->ask( $held )['body'] );
		$this->assertStringContainsString( 'Reply to that email, and we&#039;ll send you a new one.', $this->ask( $old )['body'] );
		$this->assertStringContainsString( '<p>This link is no longer available. Please contact us.</p></div>', $this->ask( 'x' )['body'] );
		$this->store->down = true;
		$this->assertStringContainsString( 'cannot be shown right now. Please try again in a few minutes.</p>', $this->ask( $t )['body'] );
	}

	public function test_dates_and_the_paper_are_the_businesss_own(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Business_Profile::OPTION ]['contact']['address']['country'] = 'GB';
		ZDZ_Business_Profile::flush();
		list( , $t ) = $this->store->seed( array( 'approved_at' => '2026-12-21T15:05:00Z' ) );
		$h           = $this->ask( $t )['body'];
		$this->assertStringContainsString( '<html lang="en-GB">', $h );
		$this->assertStringContainsString( 'Approved on 21 December 2026 at 15:05. Thank you!', $h );
		$this->assertStringContainsString( "\u{00A3}1,500.50", $h );
		$this->assertStringContainsString( '/MediaBox [0 0 595 842]', $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) )['body'] );
	}

	/* ── the invoice ─────────────────────────────────────────────────── */

	private function pays(): array {
		return array(
			array( 'id' => 'p_' . str_repeat( 'a', 20 ), 'amount_cents' => 40000, 'paid_on' => '2026-12-18', 'method' => 'check', 'void' => 0, 'fb_state' => 'waiting', 'created_at' => '2026-12-18T10:00:00Z' ),
			array( 'id' => 'p_' . str_repeat( 'b', 20 ), 'amount_cents' => 10050, 'paid_on' => '2026-12-19', 'method' => 'card', 'void' => 0, 'fb_state' => 'waiting', 'created_at' => '2026-12-19T10:00:00Z' ),
			array( 'id' => 'p_' . str_repeat( 'c', 20 ), 'amount_cents' => 99900, 'paid_on' => '2026-12-19', 'method' => 'cash', 'void' => 1, 'fb_state' => 'void', 'created_at' => '2026-12-19T11:00:00Z' ),
		);
	}

	public function test_the_invoice_what_was_paid_what_is_owed_and_how_to_pay_it(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Check', 'text' => "payable to Example Co\n100 Example Way" ), array( 'label' => 'Card', 'text' => 'call us at {phone}' ) );
		list( $id, $t ) = $this->store->seed( array( 'kind' => 'invoice' ), array( 'due' => '2027-01-05' ), $this->pays() );
		$h              = $this->ask( $t, 'GET', array(), 'invoice' )['body'];
		foreach ( array( 'Billed To', 'Due January 5, 2027', 'Payments received', 'December 18, 2026', 'Check', '$400.00', 'Card', '$100.50', 'Balance due: $1,000.00', 'How to pay', 'payable to Example Co, 100 Example Way', 'call us at ' . self::PHONE,
			'Please put ' . $this->store->docs[ $id ]['number'] . ' on your payment.', 'Download PDF', 'Questions? Reply to the email this came in' ) as $w ) {
			$this->assertStringContainsString( $w, $h );
		}
		$this->assertStringNotContainsString( '$999.00', $h, 'a voided payment is no payment' );
		$this->assertStringNotContainsString( 'Approve', $h );
		$this->assertSame( 0, preg_match( '/<a[\s>]|href/i', self::but_chance( $h, $t ) ) );
		$no = $this->ask( $t, 'POST', $this->form( $t, 'approve' ), 'invoice' );
		$this->assertSame( 400, $no['status'], 'an invoice is never approved' );
		$this->assertNotContains( 'doc.approve', $this->store->ops() );
	}

	public function test_an_invoice_paid_in_full_says_thank_you_and_no_way_to_pay(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Check', 'text' => 'payable to Example Co' ) );
		list( , $t ) = $this->store->seed( array( 'kind' => 'invoice' ), array(), array( array( 'id' => 'p_' . str_repeat( 'a', 20 ), 'amount_cents' => 150050, 'paid_on' => '2026-12-18', 'method' => 'check', 'void' => 0, 'fb_state' => 'waiting', 'created_at' => '2026-12-18T10:00:00Z' ) ) );
		$h           = $this->ask( $t, 'GET', array(), 'invoice' )['body'];
		$this->assertStringContainsString( 'Paid in full. Thank you!', $h );
		$this->assertStringNotContainsString( 'How to pay', $h );
	}

	public function test_an_invoice_that_asks_too_large_a_deposit_is_held_back(): void {
		$GLOBALS['zdz_test_options']['zest_desk_how_to_pay'] = array( array( 'label' => 'Check', 'text' => 'payable to Example Co' ) );
		list( , $t ) = $this->store->seed( array( 'kind' => 'invoice' ), array( 'notes' => '50% deposit due before we start.' ) );
		$h           = $this->ask( $t, 'GET', array(), 'invoice' )['body'];
		$this->assertStringContainsString( 'This invoice is being updated. Call us at ' . self::PHONE . '.', $h );
		$this->assertStringNotContainsString( 'How to pay', $h );
		$this->assertStringNotContainsString( 'Download PDF', $h );
		$r = $this->ask( $t, 'POST', $this->form( $t, 'pdf' ), 'invoice' );
		$this->assertSame( 'text/html; charset=utf-8', $r['headers']['Content-Type'], 'and no PDF by asking for it' );
	}

	/* ── approve ─────────────────────────────────────────────────────── */

	public function test_one_press_approves_once_and_the_sender_is_told_by_number(): void {
		$_SERVER['REMOTE_ADDR']          = '192.0.2.10';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
		list( $id, $t ) = $this->store->seed();
		$n              = $this->store->docs[ $id ]['number'];
		$r              = $this->ask( $t, 'POST', $this->form( $t, 'approve' ) );
		$this->assertSame( array( 303, ZEST_Desk_View::url( $t ), '' ), array( $r['status'], preg_replace( '/\?zdz_at=\d+$/', '', $r['headers']['Location'] ), $r['body'] ) );   // under an address of its own: ZDZ_Fresh_Page
		$this->assertSame( 1, $this->store->docs[ $id ]['approved_version'] );
		$this->assertSame( array( 'doc.approve', array( 'view_hash' => hash( 'sha256', $t ), 'version' => 1 ) ), end( $this->store->calls ) );
		$this->assertSame( array( array( array( 11 ), 'The customer approved ' . $n . ' ($1,500.50).', $n, '', '' ) ), $this->told, 'its sender, by number and total; the visitor\'s address out of reach' );
		$this->assertSame( '192.0.2.10', $_SERVER['REMOTE_ADDR'], 'and put back' );
		$this->assertSame( '198.51.100.7', $_SERVER['HTTP_X_FORWARDED_FOR'] );
		$h = $this->ask( $t )['body'];
		$this->assertSame( 1, preg_match( '/Approved on [A-Z][a-z]+ \d{1,2}, \d{4} at \d{1,2}:\d{2} [AP]M\. Thank you!/', $h ) );
		$this->assertStringNotContainsString( 'Approve estimate', $h );
		$this->assertStringContainsString( 'Download PDF', $h );
		$again = $this->ask( $t, 'POST', $this->form( $t, 'approve' ) );
		$this->assertSame( 303, $again['status'], 'a second press only goes back to the page' );
		$this->assertCount( 1, $this->told );
		$this->assertSame( 1, count( array_keys( $this->store->ops(), 'doc.approve', true ) ) );
	}

	public function test_only_the_pages_own_token_approves(): void {
		list( $id, $t ) = $this->store->seed();
		list( , $u )    = $this->store->seed();
		$good           = $this->form( $t, 'approve' );
		foreach ( array(
			'none'              => array( 'act' => 'approve', 'v' => '1' ),
			'made up'           => array( 'act' => 'approve', 'v' => '1', 'pt' => str_repeat( 'f', 64 ) ),
			'a list'            => array( 'act' => 'approve', 'v' => '1', 'pt' => array( $good['pt'] ) ),
			'another version'   => array( 'act' => 'approve', 'v' => '2', 'pt' => $good['pt'] ),
			'another document'  => $this->form( $u, 'approve' ),
			'a version to come' => $this->form( $t, 'approve', 9 ),
			'an odd version'    => array( 'act' => 'approve', 'v' => '1e0', 'pt' => $good['pt'] ),
			'no act'            => array( 'v' => '1', 'pt' => $good['pt'] ),
			'opened, posted'    => $this->form( $t, 'seen', 1, array( 'level' => 'opened' ) ),
		) as $why => $post ) {
			self::limits_gone();
			$this->assertSame( 400, $this->ask( $t, 'POST', $post )['status'], $why );
		}
		$this->assertNull( $this->store->docs[ $id ]['approved_at'] );
		$this->assertNotContains( 'doc.approve', $this->store->ops() );
		$this->assertSame( array(), $this->told );
	}

	public function test_an_edit_can_never_be_approved_unread(): void {
		list( $id, $t )                      = $this->store->seed();
		$post                                = $this->form( $t, 'approve' );
		$this->store->docs[ $id ]['version'] = 2;
		$r                                   = $this->ask( $t, 'POST', $post );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'This estimate was changed since you opened it. Here is the latest version.', $r['body'] );
		$this->assertStringContainsString( 'name="v" value="2"', $r['body'] );
		$this->assertNull( $this->store->docs[ $id ]['approved_at'] );
		$this->assertNotContains( 'doc.approve', $this->store->ops(), 'the store is not even asked' );
		// an edit landing between the page's read and the approval
		$store               = $this->store;
		$this->store->before = static function ( $op ) use ( $store, $id ) {
			if ( 'doc.approve' === $op ) {
				$store->docs[ $id ]['version'] = 3;
				$store->before                 = null;
			}
		};
		$r = $this->ask( $t, 'POST', $this->form( $t, 'approve', 2 ) );
		$this->assertStringContainsString( 'name="v" value="3"', $r['body'] );
		$this->assertStringContainsString( 'was changed since you opened it', $r['body'] );
		$this->assertNull( $this->store->docs[ $id ]['approved_at'] );
		$this->assertSame( array(), $this->told );
	}

	public function test_a_lost_answer_is_asked_once_more_and_told_once(): void {
		list( $id, $t )    = $this->store->seed();
		$this->store->lose = 'doc.approve';
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );
		$this->assertNotNull( $this->store->docs[ $id ]['approved_at'] );
		$this->assertCount( 1, $this->told );
		// not recorded at all: said so, nobody told
		list( $id2, $t2 )    = $this->store->seed();
		$store               = $this->store;
		$this->store->before = static function ( $op ) use ( $store ) {
			$store->down = 'doc.approve' === $op;
		};
		$r = $this->ask( $t2, 'POST', $this->form( $t2, 'approve' ) );
		$this->assertSame( 503, $r['status'] );
		$this->assertStringContainsString( 'Your approval could not be recorded just now.', $r['body'] );
		$this->assertNull( $this->store->docs[ $id2 ]['approved_at'] );
		$this->assertCount( 1, $this->told );
	}

	public function test_two_tabs_and_a_lost_answer_still_tell_once(): void {
		list( , $t )         = $this->store->seed();
		$store               = $this->store;
		$this->store->before = function ( $op ) use ( $store, $t ) {
			if ( 'doc.approve' === $op ) {
				$store->before = null;
				$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );   // the other tab, whole
				$store->lose = 'doc.approve';
			}
		};
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );
		$this->assertCount( 1, $this->told );
		// approved some time ago, whatever this request thought: not taken for its own
		list( $id, $u )      = $this->store->seed();
		$this->store->before = static function ( $op ) use ( $store, $id ) {
			if ( 'doc.approve' === $op ) {
				$store->before                     = null;
				$store->docs[ $id ]['approved_at'] = gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 );
				$store->lose                       = 'doc.approve';
			}
		};
		$this->assertSame( 303, $this->ask( $u, 'POST', $this->form( $u, 'approve' ) )['status'] );
		$this->assertCount( 1, $this->told );
	}

	public function test_voided_between_the_page_and_the_press_is_the_one_404(): void {
		list( $id, $t )      = $this->store->seed();
		$store               = $this->store;
		$this->store->before = static function ( $op ) use ( $store, $id ) {
			if ( 'doc.approve' === $op ) {
				$store->docs[ $id ]['status'] = 'void';
			}
		};
		$this->assertSame( ZEST_Desk_View::not_found(), $this->ask( $t, 'POST', $this->form( $t, 'approve' ) ) );
	}

	public function test_a_failing_notice_never_undoes_an_approval(): void {
		ZEST_Desk_View::$teller = static function () {
			throw new RuntimeException( 'no router' );
		};
		list( $id, $t ) = $this->store->seed();
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );
		$this->assertNotNull( $this->store->docs[ $id ]['approved_at'] );
	}

	/* ── a deposit over the limit ────────────────────────────────────── */

	public function test_an_estimate_that_asks_too_large_a_deposit_is_not_offered(): void {
		list( $id, $t ) = $this->store->seed( array(), array( 'notes' => '50% deposit due at signing.' ) );
		$h              = $this->ask( $t )['body'];
		$this->assertStringContainsString( 'This estimate is being updated, so it can&#039;t be approved just now. Call us at ' . self::PHONE . '.', $h );
		$this->assertStringNotContainsString( 'Approve estimate', $h );
		$this->assertStringNotContainsString( 'Download PDF', $h );
		$this->assertStringNotContainsString( 'limit', $h, 'nothing about why' );
		$r = $this->ask( $t, 'POST', $this->form( $t, 'approve' ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertStringContainsString( 'being updated', $r['body'] );
		$this->assertNull( $this->store->docs[ $id ]['approved_at'], 'a press cannot get round it' );
		$this->assertNotContains( 'doc.approve', $this->store->ops() );
		// the same words where the law sets no limit
		list( , $tx ) = $this->store->seed( array(), array( 'notes' => '50% deposit due at signing.', 'customer' => array( 'name' => 'Alex Rivera', 'state' => 'TX' ) ) );
		$this->assertStringContainsString( 'Approve estimate', $this->ask( $tx )['body'] );
	}

	/* ── what comes next ─────────────────────────────────────────────── */

	public function test_after_approve_the_agreement_is_announced_only_when_one_comes(): void {
		ZEST_Payment_Plan::set_config( array( 'groups' => array( array( 'id' => 'widgets', 'names' => array( 'widget' ) ) ), 'deposit' => array( 'at_limit' => true ) ) );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ] = 'on';
		$GLOBALS['zdz_test_options']['zest_payment_notes_mode']  = 'on';
		$GLOBALS['zdz_test_options'][ ZAGR_Settings::OPT_MODE ]  = 'on';
		$lines = array( zdz_test_deskpg_line( 'Widget', 600000 ) );
		$body  = array( 'lines' => $lines, 'customer' => array( 'name' => 'Alex Rivera', 'first' => 'Alex', 'last' => 'Rivera', 'state' => 'CA' ) );
		list( $notes, $terms ) = ZEST_Desk_Paper::schedule_notes( 'Call first', '', ZEST_Desk_Paper::fb_doc( 'estimate', '', $body + array( 'notes' => 'Call first', 'terms' => '' ) ) );
		$at          = array( 'approved_at' => gmdate( 'Y-m-d\TH:i:s\Z' ) );
		list( , $t ) = $this->store->seed( $at, $body + array( 'notes' => $notes, 'terms' => $terms ) );
		$h           = $this->ask( $t )['body'];
		$this->assertStringContainsString( 'Thank you! Next, we&#039;ll send you your agreement to sign. ' . ZEST_Terms_Note::words()['window_line'], $h );
		list( , $u ) = $this->store->seed( $at, $body + array( 'notes' => 'Call first' ) );
		$this->assertStringNotContainsString( 'agreement to sign', $this->ask( $u )['body'], 'no schedule in its notes: nothing announced' );
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Paper::SCHEDULE ] = 'off';
		$this->assertStringNotContainsString( 'agreement to sign', $this->ask( $t )['body'] );
	}

	/* ── the PDF ─────────────────────────────────────────────────────── */

	public function test_download_pdf_is_the_document_the_page_shows(): void {
		list( $id, $t ) = $this->store->seed();
		$r              = $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( 'application/pdf', $r['headers']['Content-Type'] );
		$this->assertSame( 1, preg_match( '/^attachment; filename="[A-Za-z0-9.-]+\.pdf"\z/', $r['headers']['Content-Disposition'] ) );
		$this->assertStringContainsString( str_replace( ' ', '-', $this->store->docs[ $id ]['number'] ), $r['headers']['Content-Disposition'] );
		$this->assertStringStartsWith( '%PDF-1.4', $r['body'] );
		foreach ( array( '(Alex Rivera) Tj', '($1,500.50) Tj', '(Widget) Tj' ) as $w ) {
			$this->assertStringContainsString( $w, $r['body'] );
		}
		$this->assertStringNotContainsString( 'alex@example.com', $r['body'] );
		$this->assertSame( 1, $this->store->docs[ $id ]['engaged_count'], 'a download is reading it' );
		$this->assertSame( $r['body'], $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) )['body'], 'the same file every time' );
		$this->assertSame( 400, $this->ask( $t, 'POST', array( 'act' => 'pdf', 'v' => '1' ) )['status'], 'only from the page' );
		$old                                 = $this->form( $t, 'pdf' );
		$this->store->docs[ $id ]['version'] = 2;
		$this->assertStringContainsString( 'Here is the latest version.', $this->ask( $t, 'POST', $old )['body'], 'never an old file' );
	}

	public function test_a_document_the_pdf_cannot_print_says_so_instead_of_a_button(): void {
		list( , $t ) = $this->store->seed( array(), array( 'notes' => "For \u{738B}" ) );
		$h           = $this->ask( $t )['body'];
		$this->assertStringContainsString( 'A PDF can&#039;t be made of this one. Use your browser&#039;s Print to keep a copy.', $h );
		$this->assertStringNotContainsString( 'Download PDF', $h );
		$this->assertStringContainsString( 'Approve estimate', $h );
		$this->assertStringContainsString( '@media print{form,button{display:none', $h, 'on paper the buttons are left out' );
		$this->assertSame( 'text/html; charset=utf-8', $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) )['headers']['Content-Type'] );
	}

	/* ── viewed and engaged ──────────────────────────────────────────── */

	public function test_viewed_and_engaged_are_counted_from_the_page_only(): void {
		list( $id, $t ) = $this->store->seed();
		foreach ( array( 'viewed', 'engaged' ) as $level ) {
			$r = $this->ask( $t, 'POST', $this->form( $t, 'seen', 1, array( 'level' => $level ) ) );
			$this->assertSame( array( 204, '' ), array( $r['status'], $r['body'] ) );
			$this->assertSame( 1, $this->store->docs[ $id ][ $level . '_count' ] );
		}
		$this->assertSame( 0, $this->store->docs[ $id ]['opened_count'] );
		$this->assertSame( 400, $this->ask( $t, 'POST', array( 'act' => 'seen', 'level' => 'viewed', 'v' => '1', 'pt' => 'x' ) )['status'] );
	}

	/* ── the limits ──────────────────────────────────────────────────── */

	public function test_an_address_has_so_many_requests_a_minute(): void {
		list( , $t ) = $this->store->seed();
		for ( $i = 0; $i < ZEST_Desk_View::GET_MAX; $i++ ) {
			$this->assertSame( 200, $this->ask( $t )['status'] );
		}
		$calls = count( $this->store->calls );
		$r     = $this->ask( $t );
		$this->assertSame( array( 429, '60' ), array( $r['status'], $r['headers']['Retry-After'] ) );
		$this->assertCount( $calls, $this->store->calls, 'refused before the store is asked' );
		$this->assertSame( 200, $this->ask( $t, 'GET', array(), 'estimate', '192.0.2.11' )['status'], 'another address' );
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'], 'posts are counted apart' );
		ZEST_Desk_View::$now += 60;
		$this->assertSame( 200, $this->ask( $t )['status'], 'and the next minute is another' );
	}

	public function test_who_is_asking_is_counted_by_the_connections_own_address(): void {
		list( , $t ) = $this->store->seed();
		$names       = function ( string $ip ) use ( $t ): string {
			self::limits_gone();
			$this->ask( $t, 'GET', array(), 'estimate', $ip );
			$k = array_values( preg_grep( '/^zest_dv_g_/', array_keys( $GLOBALS['zdz_test_transients'] ) ) );
			sort( $k );
			return implode( ',', $k );
		};
		$this->assertSame( $names( '2001:db8:1:2:aaaa::1' ), $names( '2001:db8:1:2:bbbb::9' ), 'one home\'s /64 is one visitor' );
		$this->assertNotSame( $names( '2001:db8:1:2::1' ), $names( '2001:db8:1:3::1' ) );
		$this->assertSame( $names( '192.0.2.10' ), $names( '::ffff:192.0.2.10' ), 'an IPv4 address written as IPv6 is itself' );
		$this->assertNotSame( $names( '::ffff:192.0.2.10' ), $names( '::ffff:192.0.2.11' ) );
		$this->assertSame( $names( '' ), $names( 'not an address' ), 'no address: one shared count, never unlimited' );
		$this->assertStringNotContainsString( '192.0.2.10', json_encode( $GLOBALS['zdz_test_transients'] ) );
	}

	public function test_a_link_has_its_own_budgets_whatever_addresses_ask(): void {
		list( $id, $t ) = $this->store->seed();
		$ip             = 0;
		$from           = function ( string $method = 'GET', array $post = array() ) use ( $t, &$ip ) {
			$ip++;
			return $this->ask( $t, $method, $post, 'estimate', '198.51.' . intdiv( $ip, 250 ) . '.' . ( 1 + $ip % 250 ) );
		};
		for ( $i = 0; $i < ZEST_Desk_View::LINK_MAX; $i++ ) {
			$this->assertSame( 200, $from()['status'] );
		}
		$this->assertSame( ZEST_Desk_View::SEEN_MAX, $this->store->docs[ $id ]['opened_count'], 'drawn past it, not counted' );
		$calls = count( $this->store->calls );
		$r     = $from();
		$this->assertSame( array( 429, '600' ), array( $r['status'], $r['headers']['Retry-After'] ) );
		$this->assertStringContainsString( 'opened many times in the last hour', $r['body'] );
		$this->assertSame( 429, $from( 'POST', array( 'act' => 'approve', 'v' => '1', 'pt' => str_repeat( 'f', 64 ) ) )['status'], 'a post without the page\'s token spends the loads\' budget' );
		$this->assertCount( $calls, $this->store->calls );
		for ( $i = 0; $i < ZEST_Desk_View::PDF_MAX; $i++ ) {
			$this->assertSame( 'application/pdf', $from( 'POST', $this->form( $t, 'pdf' ) )['headers']['Content-Type'] );
		}
		$this->assertSame( 429, $from( 'POST', $this->form( $t, 'pdf' ) )['status'] );
		$this->assertSame( 303, $from( 'POST', $this->form( $t, 'approve' ) )['status'], 'and none of it stops the customer approving' );
		for ( $i = 1; $i < ZEST_Desk_View::APPROVE_MAX; $i++ ) {
			$this->assertSame( 303, $from( 'POST', $this->form( $t, 'approve' ) )['status'] );
		}
		$this->assertSame( 429, $from( 'POST', $this->form( $t, 'approve' ) )['status'] );
		ZEST_Desk_View::$now += 3600;
		$this->assertSame( 200, $from()['status'], 'the next hour is another' );
		$kept = json_encode( $GLOBALS['zdz_test_transients'] );
		$this->assertStringNotContainsString( $t, $kept );
		$this->assertStringNotContainsString( hash( 'sha256', $t ), $kept, 'no counter is named by the link, nor by what the store knows it by' );
	}

	/* ── who is signed in ────────────────────────────────────────────── */

	public function test_the_teams_preview_counts_nothing_and_cannot_approve(): void {
		list( $id, $t ) = $this->store->seed();
		foreach ( array( 11, 15, 16 ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$r = $this->ask( $t );
			$this->assertSame( 200, $r['status'] );
			$this->assertStringContainsString( 'Staff preview: this is what the customer sees. Approve is off while you are signed in, and your visit is not counted.', $r['body'] );
			$this->assertStringContainsString( '<button type="button" disabled aria-disabled="true"', $r['body'] );
			$this->assertStringNotContainsString( 'value="approve"', $r['body'] );
			$this->assertStringNotContainsString( '<script', $r['body'] );
			$this->assertStringNotContainsString( 'data-pt', $r['body'] );
			$post = $this->ask( $t, 'POST', $this->form( $t, 'approve' ) );
			$this->assertSame( 200, $post['status'] );
			$this->assertStringContainsString( 'Staff preview', $post['body'] );
			$this->ask( $t, 'POST', $this->form( $t, 'seen', 1, array( 'level' => 'viewed' ) ) );
			$this->assertSame( 'application/pdf', $this->ask( $t, 'POST', $this->form( $t, 'pdf' ) )['headers']['Content-Type'] );
		}
		$d = $this->store->docs[ $id ];
		$this->assertSame( array( 0, 0, 0, null ), array( $d['opened_count'], $d['viewed_count'], $d['engaged_count'], $d['approved_at'] ) );
		$this->assertSame( array(), $this->told );
	}

	public function test_a_customer_with_an_account_on_this_site_is_a_customer(): void {
		list( $id, $t ) = $this->store->seed();
		foreach ( array( 13, 14 ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			$this->assertStringNotContainsString( 'Staff preview', $this->ask( $t )['body'] );
		}
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );
		$this->assertNotNull( $this->store->docs[ $id ]['approved_at'] );
		$GLOBALS['zdz_test_user_caps'][14] = array( 'zdz_access_app' );
		$GLOBALS['zdz_test_current_user']  = 14;
		$this->assertStringContainsString( 'Staff preview', $this->ask( $t )['body'], 'let into the app: one of the team' );
	}

	public function test_the_shared_device_and_a_privacy_view_account_get_nothing(): void {
		list( , $t ) = $this->store->seed();
		$GLOBALS['zdz_test_user_meta'][11] = array( ZDZ_Privacy_View::META => '1' );
		$answers = array();
		foreach ( array( 12, 11 ) as $uid ) {
			$GLOBALS['zdz_test_current_user'] = $uid;
			foreach ( array( $t, str_repeat( 'A', 43 ) ) as $link ) {
				$answers[] = $this->ask( $link );
				$answers[] = $this->ask( $link, 'POST', $this->form( $link, 'pdf' ) );
			}
			$this->assertSame( '', $this->ask( $t, 'HEAD' )['body'] );
		}
		$this->assertSame( 403, $answers[0]['status'] );
		foreach ( $answers as $r ) {
			$this->assertSame( $answers[0], $r, 'a real link and a made-up one alike' );
		}
		$this->assertStringNotContainsString( 'Alex', $answers[0]['body'] );
		$this->assertSame( array(), $this->store->calls );
	}

	/* ── a link's days ───────────────────────────────────────────────── */

	public function test_a_link_past_its_days_says_so_and_nothing_of_the_document(): void {
		$ago = static function ( int $days ): string {
			return gmdate( 'Y-m-d\TH:i:s\Z', time() - $days * 86400 - 60 );
		};
		list( $id, $t ) = $this->store->seed( array( 'emailed_at' => $ago( 90 ), 'view_at' => $ago( 120 ) ) );
		$r              = $this->ask( $t );
		$this->assertSame( 404, $r['status'] );
		$this->assertStringContainsString( 'This link has expired. Links work for 90 days after the email they came in. Reply to that email or call us at ' . self::PHONE, $r['body'] );
		$this->assertSame( 0, preg_match( '/DESK-|Alex|\$/', $r['body'] ) );
		$this->assertSame( 0, $this->store->docs[ $id ]['opened_count'], 'and nothing is counted' );
		$this->assertSame( $r, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) ) );
		$this->assertNull( $this->store->docs[ $id ]['approved_at'] );
		// sent again: it works again; the store lost the record of the email that carried a new link: it is not dead
		$this->store->docs[ $id ]['emailed_at'] = $ago( 1 );
		$this->assertSame( 200, $this->ask( $t )['status'] );
		$this->store->docs[ $id ]['emailed_at'] = $ago( 200 );
		$this->store->docs[ $id ]['view_at']    = $ago( 3 );
		$this->assertSame( 200, $this->ask( $t )['status'] );
		// the business's own number of days
		$GLOBALS['zdz_test_options'][ ZEST_Desk_View::LINK_DAYS_OPT ] = 14;
		$this->store->docs[ $id ]['emailed_at'] = $ago( 15 );
		$this->store->docs[ $id ]['view_at']    = $ago( 15 );
		$this->assertStringContainsString( 'Links work for 14 days', $this->ask( $t )['body'] );
		foreach ( array( '30' => 30, '6' => 90, '366' => 90, 'x' => 90, '' => 90 ) as $v => $want ) {
			$GLOBALS['zdz_test_options'][ ZEST_Desk_View::LINK_DAYS_OPT ] = $v;
			$this->assertSame( $want, ZEST_Desk_View::link_days(), (string) $v );
		}
		unset( $GLOBALS['zdz_test_options'][ ZEST_Desk_View::LINK_DAYS_OPT ] );
		$this->assertSame( 0, ZEST_Desk_View::link_until( array() ) );
		$this->assertFalse( ZEST_Desk_View::link_expired( array( 'emailed_at' => $ago( 400 ) ) ), 'no link: nothing to expire' );
	}

	/* ── an estimate that began in the billing system ────────────────── */

	/**
	 * In a process of its own: the classes that read the billing system's documents are stood in for there.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_an_estimate_sent_again_is_approved_in_the_background_and_its_salesperson_told(): void {
		if ( class_exists( 'ZEST_Desk_Old', false ) || class_exists( 'ZEST_Follow_Clock', false ) ) {
			$this->markTestSkipped( 'this run cannot give the test a process of its own' );
		}
		require __DIR__ . '/support/desk-pages-old-doubles.php';
		$GLOBALS['zdz_test_options'][ ZEST_Desk::MODE ] = 'on';
		ZEST_Desk::$screens                            = true;
		$GLOBALS['zdz_test_user_meta'][11]             = array( 'zdz_user_initials' => 'CC' );
		$GLOBALS['zdz_test_users']                     = array( (object) array( 'ID' => 11, 'roles' => array( 'zdz_sales' ), 'display_name' => 'Casey Example' ) );
		$old            = array( 'kind' => 'estimate', 'id' => '5999', 'number' => '1042', 'amount_cents' => 150050 );
		list( $id, $t ) = $this->store->seed( array( 'number' => 'DESK-E-1342-ABCD', 'created_by' => 15 ), array( 'number' => 'DESK-E-1342-ABCD', 'old_fb' => $old ) );
		$h              = $this->ask( $t )['body'];
		$this->assertStringContainsString( 'Estimate 1042 from Example Co', $h, 'by the number the customer knows it by' );
		$this->assertStringNotContainsString( 'DESK-', $h );
		$this->assertSame( array( array( '5999', 'opened', true ) ), ZEST_Follow_Clock::$marks );
		$this->assertSame( 303, $this->ask( $t, 'POST', $this->form( $t, 'approve' ) )['status'] );
		$this->assertSame( array( array( 'keep_seen', $id, 1, 'DESK-E-1342-ABCD' ) ), ZEST_Desk_Old::$asked, 'what they saw is kept' );
		$this->assertCount( 1, $GLOBALS['zdz_test_deskpg_jobs'] );
		$this->assertSame( array( 'zest_desk_old_accept', array( '5999', 0 ) ), array_slice( $GLOBALS['zdz_test_deskpg_jobs'][0], 1 ) );
		$this->assertLessThanOrEqual( 31, $GLOBALS['zdz_test_deskpg_jobs'][0][0] - time() );
		$this->assertCount( 1, $this->told );
		$this->assertSame( 'The customer approved estimate 1042 ($1,500.50).', $this->told[0][1] );
		$this->assertSame( array( 11, 15 ), $this->told[0][0], 'its salesperson (by the code on it) and who sent it again; never its maker, who may no longer open it' );
	}

	/* ── the logs ────────────────────────────────────────────────────── */

	public function test_the_log_never_holds_a_link_a_name_or_an_address(): void {
		$f   = tempnam( sys_get_temp_dir(), 'zdz-deskpg-' );
		$was = ini_set( 'error_log', $f );
		try {
			list( $id, $t ) = $this->store->seed();
			$this->ask( $t );
			$this->ask( $t, 'POST', $this->form( $t, 'approve' ) );
			$this->store->docs[ $id ]['body'] = 's1:AAAA';
			$this->ask( $t );
			$this->store->down = true;
			$this->ask( $t );
			$this->ask( str_repeat( 'A', 43 ) );
		} finally {
			ini_set( 'error_log', false === $was ? '' : $was );
		}
		$log = (string) file_get_contents( $f );
		unlink( $f );
		$this->assertStringContainsString( 'approved by the customer', $log );
		foreach ( array( $t, hash( 'sha256', $t ), 'Alex', 'Rivera', 'alex@example.com', 'Example Way', '555-0100', '192.0.2.10' ) as $w ) {
			$this->assertStringNotContainsString( $w, $log, $w );
		}
	}
}
