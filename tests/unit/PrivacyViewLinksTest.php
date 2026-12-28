<?php
/**
 * ZDZ_Privacy_View_Links: addresses that open a customer's page for anyone who has them, and photo addresses, in what an
 * account in Privacy View is sent.
 *
 *   - Each family an app names has its key taken out, however the address is written: in a reply, a page, prose, inside
 *     another address, with invisible characters or line breaks in it, its words joined by spaces.
 *   - What is no key stays: a path in help text, a short word after it, a sentence.
 *   - An address of the account's own (a page an app opens to it) stays whole.
 *   - What a browser could still read a key in refuses the reply; so does a text that cannot be read.
 *   - A photo's address is written as nobody else's is, and its number is never read as an invoice's.
 *
 * Every word, token and key is made up.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-view-gate-doubles.php';

final class PrivacyViewLinksTest extends TestCase {

	const GONE  = ZDZ_Privacy_View_Links::GONE;
	const WORDS = 'maple-river-stone-cloud-meadow-pebble';                 // six words of the list below
	const TOKEN = 'ExAmPlEt0kenAbCdEfGhIjKlMnOpQrSt';                       // 32 letters and digits
	const KEY   = 'ExAmPlEk3y_AbCdEfGhIjKlMnOpQrStUvWxYz-01234';             // 43 characters, "-" and "_" among them

	/** The list a family of words is drawn from: the six above and fifty more. */
	public static function word_list(): array {
		$w = array_merge( explode( '-', self::WORDS ), array( 'willow', 'lantern', 'copper', 'harbor', 'summit', 'meadow' ) );
		foreach ( range( 'a', 'z' ) as $c ) {
			$w[] = 'wo' . $c;
			$w[] = 'li' . $c . 'n';
		}
		return $w;
	}

	/** How often the app was asked whether a page is the account's own. */
	private $asked = array();

	protected function setUp(): void {
		ZDZ_Test_Kpv_Request::reset();
		ZDZ_Test_Kpv_Request::people();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		ZDZ_Privacy_View::new_view( 'Bcdf' );
		$this->asked = array();
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function ( $rows ) {
			$rows[] = array( 'path' => 'agreement', 'query' => 'zagr_words', 'key' => 'words', 'whole' => 6, 'words' => array( __CLASS__, 'word_list' ) );
			$rows[] = array( 'path' => 'receipt', 'key' => 'words', 'whole' => 4 );
			$rows[] = array( 'path' => 'pay', 'query' => 'zic_pay_token', 'key' => 'token', 'whole' => 32 );
			$rows[] = array( 'path' => 'vault/l', 'key' => 'token', 'whole' => 43, 'dashes' => true );
			$rows[] = 'example-share';
			return $rows;
		};
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_front_pages'] = function ( $rows ) {
			$rows[] = array( 'path' => '#^/receipt/([a-z-]{5,200})/?$#', 'keys' => array( 'photo' => '/\A[a-f0-9]{16}\z/', 'download' => '/\Apdf\z/' ), 'one' => true,
				'ok' => function ( $m ) { $this->asked[] = $m[1]; return 'willow-copper-harbor-summit' === $m[1]; } );
			return $rows;
		};
	}

	protected function tearDown(): void {
		ZDZ_Test_Kpv_Request::reset();
	}

	/** No piece of any key is in the text, however it is joined or escaped. */
	private static function clean( $s ): bool {
		$s = (string) $s;
		return '' !== $s && false === stripos( $s, 'river' ) && false === stripos( $s, 'meadow' ) && false === strpos( $s, 'AbCdEfGh' ) && false === strpos( $s, 'ExAmPlE' );
	}

	/** One text in a JSON reply, as the account is sent it. */
	private static function reply( $text ): string {
		return (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'success' => true, 'data' => array( 'note' => $text ) ) ), 'application/json; charset=UTF-8' );
	}

	/** Masks a text; the refusal's words when it is refused. */
	private static function why( $text ): string {
		try {
			ZDZ_Privacy_View::mask_prose( $text );
		} catch ( RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	/* ── taken out ──────────────────────────────────────────────────────────── */

	public function links(): array {
		$w = self::WORDS;
		$t = self::TOKEN;
		$k = self::KEY;
		return array(
			'an agreement'                 => array( "https://app.example.com/agreement/{$w}/" ),
			'a payment page'               => array( "https://app.example.com/pay/{$t}/" ),
			'a shared document'            => array( "https://app.example.com/vault/l/{$k}" ),
			'... and its file'             => array( "https://app.example.com/vault/l/{$k}/file" ),
			'a receipt'                    => array( 'https://app.example.com/receipt/maple-river-stone-cloud/' ),
			'a receipt with a photo'       => array( 'https://app.example.com/receipt/maple-river-stone-cloud/?photo=0123456789abcdef' ),
			'a family with any key'        => array( 'https://app.example.com/example-share/ExAmPlE' ),
			'below the home address'       => array( "/pay/{$t}" ),
			'in capitals'                  => array( 'https://app.example.com/Agreement/' . strtoupper( $w ) . '/' ),
			'its words joined by +'        => array( 'https://app.example.com/agreement/' . str_replace( '-', '+', $w ) . '/' ),
			'its joiners %-encoded'        => array( 'https://app.example.com/agreement/' . str_replace( '-', '%2D', $w ) . '/' ),
			'on another site'              => array( "https://other.example.com/pay/{$t}" ),
			'inside another address'       => array( 'https://mail.example.com/c?u=https%3A%2F%2Fapp.example.com%2Fpay%2F' . $t . '%2F&x=1' ),
			'... twice over'               => array( 'https://mail.example.com/c?u=https%253A%252F%252Fapp.example.com%252Fvault%252Fl%252F' . $k ),
			'by its query variable'        => array( "https://app.example.com/?zic_pay_token={$t}" ),
			'... as PHP folds the name'    => array( "https://app.example.com/?zagr.words={$w}" ),
			'doubled slashes'              => array( "https://app.example.com//pay//{$t}" ),
			'HTML entities for slashes'    => array( "https:&#47;&#47;app.example.com&#47;pay&#47;{$t}" ),
			'an invisible character'       => array( "https://app.example.com/pay/\u{200B}{$t}" ),
			'a line break in the token'    => array( 'https://app.example.com/pay/' . substr( $t, 0, 12 ) . "\n" . substr( $t, 12 ) ),
			'a tab in the path'            => array( "https://app.example.com/pa\ty/{$t}" ),
			'a soft break of an e-mail'    => array( 'https://app.example.com/pay/' . substr( $t, 0, 20 ) . "=\r\n" . substr( $t, 20 ) ),
			'two words of an agreement'    => array( 'https://app.example.com/agreement/river-meadow' ),
		);
	}

	/** @dataProvider links */
	public function test_the_key_is_taken_out_of_every_reply( string $link ): void {
		foreach ( array( $link, "Open {$link} to see it.", "<p>See <a href=\"{$link}\">this</a></p>" ) as $text ) {
			$out = self::reply( $text );
			$this->assertTrue( self::clean( $out ), $out );
			$this->assertStringContainsString( self::GONE, $out );
		}
	}

	public function test_a_page_and_json_inside_json_too(): void {
		$page = '<!DOCTYPE html><html><body><a href="https://app.example.com/pay/' . self::TOKEN . '/">Pay</a> <span data-x=\'{"u":"https:\/\/app.example.com\/vault\/l\/' . self::KEY . '"}\'></span><script>var a={"link":"https:\/\/app.example.com\/agreement\/' . self::WORDS . '\/"};</script></body></html>';
		$out  = (string) ZDZ_Privacy_View::mask_response( $page, 'text/html; charset=UTF-8' );
		$this->assertTrue( self::clean( $out ), $out );
		$this->assertSame( 3, substr_count( $out, self::GONE ) );
		$out = self::reply( (string) json_encode( array( 'u' => 'https://app.example.com/pay/' . self::TOKEN . '/' ) ) );
		$this->assertTrue( self::clean( $out ), $out );
		$out = (string) ZDZ_Privacy_View::mask_response( '{"note":"https:\u002F\u002Fapp.example.com\u002Fpay\u002F' . self::TOKEN . '"}', 'application/json' );
		$this->assertTrue( self::clean( $out ), $out );
	}

	public function test_the_words_joined_by_spaces_go_too_and_the_sentence_after_stays(): void {
		$out = ZDZ_Privacy_View::mask_prose( 'see /agreement/' . str_replace( '-', ' ', self::WORDS ) . ' and that is all' );
		$this->assertSame( 'see /agreement/' . self::GONE . ' and that is all', $out );
		$out = ZDZ_Privacy_View::mask_prose( 'see /agreement/' . str_replace( '-', '&#32;', self::WORDS ) );
		$this->assertTrue( self::clean( $out ), $out );
	}

	public function test_a_mark_after_the_first_word_does_not_hide_the_others(): void {
		$words = explode( '-', self::WORDS );
		$out   = ZDZ_Privacy_View::mask_prose( 'see /agreement/' . $words[0] . '2 ' . implode( ' ', array_slice( $words, 1 ) ) . ' for them' );
		$this->assertSame( 'see /agreement/' . self::GONE . ' for them', $out );
	}

	/** Some older links are a street's, not words: they open their page too, and they name the street. */
	public function test_an_older_link_made_of_a_street_is_a_key_too(): void {
		foreach ( array( '1450-willow', '1450-willow-way', '1450-willow-way-2', '1450willow' ) as $slug ) {
			foreach ( array( "It is at https://app.example.com/receipt/{$slug}/ now.", "It is at /receipt/{$slug} now." ) as $text ) {
				$out = (string) json_decode( self::reply( $text ), true )['data']['note'];
				$this->assertSame( str_replace( $slug, self::GONE, $text ), $out );
			}
		}
	}

	/** An app that names no length for its keys: one split by line breaks goes whole, wherever the break is. */
	public function test_a_split_key_of_a_family_that_gives_no_length_goes_whole(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function () { return array( array( 'path' => 'estimate', 'query' => 'example_var', 'key' => 'token' ) ); };
		foreach ( array( 3, 7, 15, 16, 30 ) as $at ) {
			foreach ( array( "\n", "=\r\n", "\t" ) as $break ) {
				$out = ZDZ_Privacy_View::mask_prose( 'open /estimate/' . substr( self::KEY, 0, $at ) . $break . substr( self::KEY, $at ) . ' today' );
				$this->assertStringStartsWith( 'open /estimate/' . self::GONE, $out, (string) $at );
				$this->assertStringEndsWith( ' today', $out );
				$this->assertTrue( self::clean( $out ), $out );
			}
		}
		$this->assertStringNotContainsString( substr( self::KEY, 8, 12 ), ZDZ_Privacy_View::mask_prose( 'https://app.example.com/estimate/' . self::KEY ) );
		foreach ( array( "see /estimate/12\nand call", '/estimate/12/view', "the /estimate/\npage" ) as $t ) {
			$this->assertSame( $t, ZDZ_Privacy_View::mask_prose( $t ) );
		}
	}

	public function test_the_rest_of_the_address_and_the_sentence_stay(): void {
		$this->assertSame( 'open /vault/l/' . self::GONE . '/file, then call.', ZDZ_Privacy_View::mask_prose( 'open /vault/l/' . self::KEY . '/file, then call.' ) );
		$this->assertSame( 'it is at /pay/' . self::GONE . '.', ZDZ_Privacy_View::mask_prose( 'it is at /pay/' . self::TOKEN . '.' ) );
		$out = ZDZ_Privacy_View::mask_prose( 'it is at /pay/' . substr( self::TOKEN, 0, 24 ) . "\n" . substr( self::TOKEN, 24 ) . "\nthen the next line" );
		$this->assertStringEndsWith( "\nthen the next line", $out );
		$this->assertTrue( self::clean( $out ), $out );
		$twice = ZDZ_Privacy_View::mask_prose( ZDZ_Privacy_View::mask_prose( '/agreement/' . self::WORDS . '/' ) );
		$this->assertSame( '/agreement/' . self::GONE . '/', $twice, 'a second pass leaves what is taken out' );
	}

	/* ── left alone ─────────────────────────────────────────────────────────── */

	public function test_what_is_no_key_is_left_alone(): void {
		foreach ( array(
			'the page is /receipt/ and then its words', 'see /agreement/terms and other rules', 'hours/pay/overtime', '/pay/{token}/ in the settings',
			'/vault/l/ opens a shared file', 'a pay/receipt/agreement folder', "/pay/holiday\nbonus totals here", '/agreement/the customer signs it on the day', '/pay/end-of-month-summary-report',
			'their agreement: river, stone and cloud', 'pay = 32 hours', 'receipt=yes',
		) as $t ) {
			$this->assertSame( $t, ZDZ_Privacy_View::mask_prose( $t ) );
		}
		unset( $GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] );
		$t = 'https://app.example.com/pay/' . strtolower( self::TOKEN );
		$this->assertSame( $t, ZDZ_Privacy_View::mask_prose( $t ), 'with no app that names a family, nothing is a key' );
	}

	public function test_the_accounts_own_page_stays_whole(): void {
		$own = 'https://app.example.com/receipt/willow-copper-harbor-summit/';
		foreach ( array( $own, $own . '?photo=0123456789abcdef', $own . '?download=pdf' ) as $link ) {
			$this->assertStringContainsString( str_replace( '/', '\/', $link ), (string) json_encode( json_decode( self::reply( "It is at {$link}" ), true )['data']['note'] ), $link );
		}
		$out = json_decode( self::reply( "Mine: {$own}. Another: https://app.example.com/receipt/maple-river-stone-cloud/" ), true )['data']['note'];
		$this->assertSame( "Mine: {$own}. Another: https://app.example.com/receipt/" . self::GONE . '/', $out );
		$this->assertSame( array( 'willow-copper-harbor-summit', 'maple-river-stone-cloud' ), array_values( array_unique( $this->asked ) ) );
		$this->assertCount( 2, $this->asked, 'the app is asked once for each address in a request' );
	}

	public function test_only_an_exact_yes_makes_a_page_the_accounts_own_and_the_asking_has_an_end(): void {
		foreach ( array( 1, 'yes', null, array( true ) ) as $says ) {
			ZDZ_Privacy_View::flush();
			ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
			$GLOBALS['zdz_test_filters']['zdz_privacy_view_front_pages'] = function ( $rows ) use ( $says ) { return array( array( 'path' => '#^/receipt/([a-z-]{5,200})/?$#', 'ok' => function () use ( $says ) { return $says; } ) ); };
			$this->assertStringContainsString( self::GONE, ZDZ_Privacy_View::mask_prose( '/receipt/willow-copper-harbor-summit/' ) );
		}
		ZDZ_Privacy_View::flush();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		$n = 0;
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_front_pages'] = function ( $rows ) use ( &$n ) { return array( array( 'path' => '#^/receipt/([a-z-]{5,200})/?$#', 'ok' => function () use ( &$n ) { $n++; return true; } ) ); };
		$many = '';
		for ( $i = 0; $i < ZDZ_Privacy_View::PAGE_ASKS + 6; $i++ ) {
			$many .= ' /receipt/willow-copper-harbor-' . chr( 97 + intdiv( $i, 26 ) ) . chr( 97 + $i % 26 ) . '/';
		}
		$out = ZDZ_Privacy_View::mask_prose( $many );
		$this->assertSame( ZDZ_Privacy_View::PAGE_ASKS, $n );
		$this->assertSame( 6, substr_count( $out, self::GONE ), 'an address after the last ask is taken for somebody else\'s' );
	}

	/* ── refused ────────────────────────────────────────────────────────────── */

	public function test_a_key_a_browser_could_still_read_refuses_the_text(): void {
		$t = self::TOKEN;
		foreach ( array(
			'its path written in escapes'  => '/%70ay/' . $t,
			'... in entities'              => '/&#112;ay/' . $t,
			'a tag inside the token'       => '<p>/pay/' . substr( $t, 0, 10 ) . '<b>' . substr( $t, 10 ) . '</b></p>',
			'a tag inside the path'        => '<p>/p<i>ay</i>/' . $t . '</p>',
			'a break and an escape in it'  => "/%70a\ny/" . $t,
		) as $what => $text ) {
			$this->assertSame( 'a secret link could not be taken out', self::why( $text ), $what );
			$out = ZDZ_Privacy_View::filter_output( (string) json_encode( array( 'x' => 1, 'h' => $text ) ), PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL );
			$this->assertTrue( self::clean( $out ), $what );
			$this->assertStringContainsString( 'so it was not sent', $out, $what );
		}
	}

	public function test_a_reply_that_holds_one_is_answered_with_the_refusal(): void {
		$out = ZDZ_Privacy_View::filter_output( '<!DOCTYPE html><html><body>/%70ay/' . self::TOKEN . '</body></html>', PHP_OUTPUT_HANDLER_START | PHP_OUTPUT_HANDLER_FINAL );
		$this->assertTrue( self::clean( $out ), $out );
		$this->assertStringContainsString( 'so it was not sent', $out );
	}

	public function test_long_texts_are_read_in_time_that_grows_with_their_length(): void {
		$t0  = microtime( true );
		$out = self::reply( str_repeat( '/', 6000 ) . 'pay/' . self::TOKEN );
		$this->assertTrue( self::clean( $out ) );
		$out = self::reply( str_repeat( '/pay ' . str_repeat( '/', 40 ) . "\n/vault/l/ &amp;. ", 3000 ) );
		$this->assertGreaterThan( 100000, strlen( $out ) );
		$this->assertLessThan( 12.0, microtime( true ) - $t0 );
	}

	/* ── the rows an app gives ──────────────────────────────────────────────── */

	public function test_a_row_that_is_no_family_is_dropped(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function () {
			return array( '', '/', 'a b', array(), array( 'path' => array( 'x' ) ), array( 'path' => 'x"onload' ), 41, null, array( 'path' => '/Notes/', 'query' => 'bad name', 'key' => 'other', 'whole' => 'many' ),
				array( 'path' => 'notes', 'key' => 'token' ), array( 'path' => 'cards', 'key' => 'words', 'whole' => 900, 'words' => 'no_such_function_here' ) );
		};
		$f = ZDZ_Privacy_View_Links::families();
		$this->assertSame( array( 'notes', 'cards' ), array_column( $f, 'path' ) );
		$this->assertSame( array( '', 'any', 32, false, null ), array( $f[0]['query'], $f[0]['kind'], $f[0]['whole'], $f[0]['dashes'], $f[0]['words'] ), 'the first of two rows for a path counts' );
		$this->assertSame( array( 'words', 4, null ), array( $f[1]['kind'], $f[1]['whole'], $f[1]['words'] ) );
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function () { return 'nonsense'; };
		$this->assertSame( array(), ZDZ_Privacy_View_Links::families() );
	}

	public function test_a_word_list_that_does_not_look_like_one_is_not_trusted_to_let_words_by(): void {
		$six = 'see /agreement/' . str_replace( '-', ' ', self::WORDS );
		foreach ( array(
			'a list keyed by word'  => array( array_fill_keys( self::word_list(), 1 ), true, false ),
			'one string of words'   => array( implode( ' ', self::word_list() ), true, false ),
			'too few words'         => array( array( 'willow', 'copper' ), true, true ),
			'something else in it'  => array( array_merge( self::word_list(), array( 7 ) ), true, true ),
			'an error'              => array( null, true, true ),
		) as $what => $c ) {
			ZDZ_Privacy_View_Links::forget();
			$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function () use ( $c ) {
				return array( array( 'path' => 'agreement', 'key' => 'words', 'whole' => 6, 'words' => function () use ( $c ) { if ( null === $c[0] ) { throw new RuntimeException( 'no list' ); } return $c[0]; } ) );
			};
			$this->assertSame( $c[1], false === strpos( ZDZ_Privacy_View::mask_prose( $six ), 'river' ), $what . ': six words of the list' );
			$plain = 'see /agreement/when they have read every line';
			$this->assertSame( $c[2], $plain !== ZDZ_Privacy_View::mask_prose( $plain ), $what . ': six ordinary words (by their shape alone when the list is not trusted)' );
		}
	}

	/* ── photo addresses ────────────────────────────────────────────────────── */

	public function test_a_photos_address_is_written_as_the_accounts_own(): void {
		$own = array( 'ZDZ_Privacy_View_Links', 'own_photo_addresses' );
		$this->assertSame( 'https://app.example.com/?zdz_media=041&t=abcdefgh12', $own( 'https://app.example.com/?zdz_media=41&t=abcdefgh12' ) );
		$this->assertSame( '?zdz_media=041&amp;t=x', $own( '?zdz_media=41&amp;t=x' ) );
		$this->assertSame( '?a=1&zdz_media=041', $own( '?a=1&zdz_media=41' ) );
		$this->assertSame( '?zdz_media=041', $own( '?zdz_media=041' ), 'a second pass changes nothing' );
		foreach ( array( '\u0026zdz_media=41', '\x26zdz_media=41', '%26zdz_media=41', '%3Fzdz_media%3D41', '?zdz_media&#61;41', '?zdz_media\u003d41' ) as $s ) {
			$this->assertMatchesRegularExpression( '/(?:=|%3D|&#61;|u003d)041$/', $own( $s ), $s );
		}
		$this->assertSame( 'my_zdz_media=41 zdz_media_note=41', $own( 'my_zdz_media=41 zdz_media_note=41' ), 'another name is another name' );
		$page = (string) ZDZ_Privacy_View::mask_response( '<!DOCTYPE html><html><body><img src="/?zdz_media=41&amp;t=abcdefgh1234&amp;s=thumb"></body></html>', 'text/html' );
		$this->assertStringContainsString( '/?zdz_media=041&amp;t=abcdefgh1234&amp;s=thumb', $page );
	}

	public function test_a_photos_number_is_never_read_as_an_invoices(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_known_docs'] = function () { return array( 1001 => 'invoice' ); };
		$out = json_decode( self::reply( 'x' ), true );
		$this->assertIsArray( $out );
		$url = 'https://app.example.com/?zdz_media=1001&t=abcdefgh1234&v=1';
		$this->assertStringContainsString( 'zdz_media=01001&t=abcdefgh1234', (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'url' => $url ), JSON_UNESCAPED_SLASHES ), 'application/json' ) );
		$bare = (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'url' => 'https://app.example.com/?zdz_media=1001' ), JSON_UNESCAPED_SLASHES ), 'application/json' );
		$this->assertStringNotContainsString( '1001', $bare, 'without the photo\'s own key after it, it is a number like any other' );
	}
}
