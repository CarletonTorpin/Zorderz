<?php
/**
 * The laid-out email of the Document desk, cleaned (ZIB_Mail_Html): what may leave a person's mailbox is a short list of
 * tags, inline styles that load, run and cover nothing, table layout attributes, and one link: the button to that
 * document's own page on this site. Everything else keeps its words or goes.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-mail-html.php';

final class InboxMailHtmlTest extends TestCase {

	const TOKEN = 'Ab09_-CdefgAb09_-CdefgAb09_-CdefgAb09_-Cdef'; // 43 characters
	const PATHS = array( 'estimate', 'invoice' );

	private $home;

	protected function setUp(): void {
		$this->home               = $GLOBALS['zdz_test_home'] ?? null;
		$GLOBALS['zdz_test_home'] = 'https://app.example.com';
	}

	protected function tearDown(): void {
		if ( null === $this->home ) {
			unset( $GLOBALS['zdz_test_home'] );
		} else {
			$GLOBALS['zdz_test_home'] = $this->home;
		}
	}

	private static function clean( string $html ): string {
		return ZIB_Mail_Html::clean( $html, self::PATHS );
	}

	public function test_a_clean_layout_comes_through_as_it_is(): void {
		$html = '<div style="max-width:780px;margin:0 auto;font:14px/18px Arial,sans-serif;"><p style="white-space:pre-line;">Hi Casey,' . "\n\n" . 'Here it is &amp; more, 12&quot; × 24&quot;, café.</p>'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><thead><tr><th align="left" valign="bottom" height="20">Item</th></tr></thead>'
			. '<tbody><tr><td colspan="2" rowspan="1" style="padding:8px 6px;"><strong>Widget</strong><br>Notes &lt;not a tag&gt;</td></tr></tbody></table><hr>'
			. '<p><a href="https://app.example.com/estimate/' . self::TOKEN . '/" style="display:inline-block;padding:12px 20px;">View and approve</a></p></div>';
		$this->assertSame( $html, self::clean( $html ) );
		$this->assertSame( $html, self::clean( self::clean( $html ) ), 'cleaning it again changes nothing' );
	}

	public function test_the_bodys_own_style_frames_the_email(): void {
		$this->assertSame( '<div style="margin:0;background:rgb(1,2,3);"><p>Hi</p></div>', self::clean( '<!DOCTYPE html><html><body style="margin:0;background:rgb(1,2,3);"><p>Hi</p></body></html>' ) );
		$this->assertSame( '<p>Hi</p>', self::clean( '<html><body style="background:url(https://example.com/x.png)"><p>Hi</p></body></html>' ) );
	}

	/** @dataProvider hostile */
	public function test_everything_else_goes_or_keeps_its_words( string $html, string $want ): void {
		$this->assertSame( $want, self::clean( $html ) );
	}

	public static function hostile(): array {
		$u = 'https://app.example.com/estimate/' . self::TOKEN . '/';
		return array(
			'a script with its content'       => array( '<p>Hi</p><script>alert("x")</script><p>Bye</p>', '<p>Hi</p><p>Bye</p>' ),
			'a style sheet with its content'  => array( '<style>p{color:red}</style><p>Hi</p>', '<p>Hi</p>' ),
			'a head'                          => array( '<html><head><title>T</title><meta http-equiv="refresh" content="0;url=https://example.net/"><base href="https://example.net/"></head><body><p>Hi</p></body></html>', '<p>Hi</p>' ),
			'a tracking picture'              => array( '<p>See <img src="https://example.net/t.gif" width="1">this</p>', '<p>See this</p>' ),
			'handlers'                        => array( '<p onclick="x()" ONLOAD=y style="color:rgb(1,2,3);">Hi</p>', '<p style="color:rgb(1,2,3);">Hi</p>' ),
			'class, id, data-*'               => array( '<div class="a" id="b" data-c="1" dir="rtl">A</div>', '<div>A</div>' ),
			'a form'                          => array( '<form action="https://example.net/"><input name="a" value="b">Your card<button>Pay</button></form>', 'Your cardPay' ),
			'an iframe'                       => array( '<p>Hi</p><iframe src="https://example.net/"></iframe><p>Bye</p>', '<p>Hi</p><p>Bye</p>' ),
			'a comment with a mail program\'s markup' => array( '<!--[if mso]><p>Old</p><![endif]--><p>Hi</p>', '<p>Hi</p>' ),
			'a javascript: link'              => array( '<a href="javascript:alert(1)">Pay now</a>', 'Pay now' ),
			'a data: link'                    => array( '<a href="data:text/html;base64,AAAA">Open</a>', 'Open' ),
			'a mailto: and a tel: link'       => array( '<a href="mailto:casey@example.com">M</a> <a href="tel:5555550142">P</a>', 'M P' ),
			'a link to another host'          => array( '<p><a href="https://example.net/estimate/' . self::TOKEN . '/">View</a></p>', '<p>View</p>' ),
			'our host as a user name'         => array( '<a href="https://app.example.com@example.net/estimate/' . self::TOKEN . '/">U</a>', 'U' ),
			'our host as part of another'     => array( '<a href="https://app.example.com.example.net/estimate/' . self::TOKEN . '/">S</a>', 'S' ),
			'our host over plain http'        => array( '<a href="http://app.example.com/estimate/' . self::TOKEN . '/">H</a>', 'H' ),
			'our host with a port'            => array( '<a href="https://app.example.com:8443/estimate/' . self::TOKEN . '/">P</a>', 'P' ),
			'another page of our own'         => array( '<a href="https://app.example.com/login/">L</a>', 'L' ),
			'a token of the wrong length'     => array( '<a href="https://app.example.com/estimate/' . self::TOKEN . 'x/">T</a>', 'T' ),
			'a query after the token'         => array( '<a href="' . $u . '?a=1">Q</a>', 'Q' ),
			'the page spelled another way'    => array( '<a href="https://app.example.com/ESTIMATE/' . self::TOKEN . '/">C</a>', 'C' ),
			'a style that loads'              => array( '<div style="background:url(https://example.net/x.png);color:red;">A</div>', '<div>A</div>' ),
			'a style that loads, spaced'      => array( '<div style="background-image: URL ( \'https://example.net/x\' )">A</div>', '<div>A</div>' ),
			'a style spelled with an escape'  => array( '<div style="background:u\\72l(https://example.net/x)">A</div>', '<div>A</div>' ),
			'a style spelled with an entity'  => array( '<div style="background:&#117;rl(https://example.net/x)">A</div>', '<div>A</div>' ),
			'a style split by a comment'      => array( '<div style="width:expr/**/ession(alert(1))">B</div>', '<div>B</div>' ),
			'a style that imports'            => array( '<div style="@import \'https://example.net/x.css\';">F</div>', '<div>F</div>' ),
			'a style that covers the email'   => array( '<div style="position : absolute;top:0">G</div>', '<div>G</div>' ),
			'the word important is no import' => array( '<div style="color:red !important;">H</div>', '<div style="color:red !important;">H</div>' ),
			'a layout attribute with code'    => array( '<table width="100%;x:y"><tr><td align="left">I</td></tr></table>', '<table><tr><td align="left">I</td></tr></table>' ),
			'a layout attribute off a table'  => array( '<p width="10" align="left">J</p>', '<p>J</p>' ),
			'a charset it names'              => array( '<meta charset="utf-7"><p>+ADw-a+AD4- plain</p>', '<p>+ADw-a+AD4- plain</p>' ),
		);
	}

	public function test_one_link_the_first_that_is_the_documents_own_page(): void {
		$u = 'https://app.example.com/invoice/' . self::TOKEN;
		$this->assertSame( 'No <a href="' . $u . '">Pay</a> Again', self::clean( '<a href="https://example.net/">No</a> <a href="' . $u . '">Pay</a> <a href="' . $u . '">Again</a>' ), 'without its last slash too' );
		$this->assertSame( '<a href="' . $u . '/">Pay</a>', self::clean( '<a target="_blank" href=" HTTPS://APP.example.com/invoice/' . self::TOKEN . '/ ">Pay</a>' ), 'the scheme and the host in any case' );
	}

	public function test_a_site_without_a_plain_host_gets_no_link(): void {
		$GLOBALS['zdz_test_home'] = 'not an address';
		$this->assertSame( 'Pay', self::clean( '<a href="https://app.example.com/invoice/' . self::TOKEN . '/">Pay</a>' ) );
	}

	public function test_is_there_anything_to_read(): void {
		$this->assertTrue( ZIB_Mail_Html::readable( '<p>Hi</p>' ) );
		foreach ( array( '', '<hr>', '<div>&nbsp; <br></div>', "<p>\u{200B}</p>" ) as $h ) {
			$this->assertFalse( ZIB_Mail_Html::readable( $h ) );
		}
		$this->assertSame( '', self::clean( '   ' ) );
		$this->assertStringContainsString( 'deep', self::clean( str_repeat( '<div>', 200 ) . 'deep' ) );
	}
}
