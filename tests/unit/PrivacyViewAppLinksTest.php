<?php
/**
 * The addresses the bundled apps give to people outside the business (an agreement to sign, a payment page, a shared
 * document): each opens its page for anyone who has it, so each app names it on zdz_privacy_view_secret_links and an
 * account in Privacy View is never sent one.
 *
 *   - A real address, made the way the app makes it, is taken out of a reply, by its path and by its query variable.
 *   - The row says what the app's own address rule says: the same path, the same variable.
 *   - The app's other addresses (a document an employee opens, the list shared with them) stay.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/agreements-stubs.php';
require_once __DIR__ . '/support/privacy-view-gate-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/agreements/includes/class-zagr-public.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/invoice/includes/class-zic-rest.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/knowledge/includes/class-zkv-ext-links.php';

final class PrivacyViewAppLinksTest extends TestCase {

	protected function setUp(): void {
		ZDZ_Test_Kpv_Request::reset();
		ZDZ_Test_Kpv_Request::people();
		ZDZ_Test_Kpv_Request::set( 'coder', new ZDZ_Test_Kpv_Coder() );
		ZDZ_Privacy_View::new_view( 'Bcdf' );
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_secret_links'] = function ( $rows ) {
			return ZKV_Ext_Links::secret_links( ZIC_REST::secret_links( ZAGR_Public::secret_links( $rows ) ) );
		};
	}

	protected function tearDown(): void {
		ZDZ_Test_Kpv_Request::reset();
	}

	private static function reply( $text ): string {
		return (string) ZDZ_Privacy_View::mask_response( (string) json_encode( array( 'success' => true, 'data' => array( 'note' => $text ) ) ), 'application/json; charset=UTF-8' );
	}

	/** A key as each app makes one: six words of its list; 32 letters and digits; 32 bytes written in base64url. */
	private static function key( $app ): string {
		if ( 'agreements' === $app ) {
			return ZAGR_Words::generate();
		}
		if ( 'knowledge' === $app ) {
			return rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' );
		}
		$set = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
		$t   = '';
		for ( $i = 0; $i < 32; $i++ ) {
			$t .= $set[ random_int( 0, 61 ) ];
		}
		return $t;
	}

	public function apps(): array {
		return array(
			'an agreement to sign' => array( 'agreements', 'agreement', 'zagr_words', 'agreements/includes/class-zagr-public.php' ),
			'a payment page'       => array( 'invoice', 'pay', 'zic_pay_token', 'invoice/includes/class-zic-rest.php' ),
			'a shared document'    => array( 'knowledge', 'vault/l', 'zkv_ext', 'knowledge/includes/class-zkv-ext-links.php' ),
		);
	}

	/** @dataProvider apps */
	public function test_an_address_the_app_makes_is_taken_out( string $app, string $path, string $var ): void {
		for ( $i = 0; $i < 40; $i++ ) {
			$key = self::key( $app );
			foreach ( array( "https://app.example.com/{$path}/{$key}/", "https://app.example.com/{$path}/{$key}", "https://app.example.com/?{$var}={$key}" ) as $url ) {
				$out = self::reply( "The link is {$url} and it works." );
				$this->assertStringNotContainsString( $key, $out, $url );
				$this->assertStringContainsString( ZDZ_Privacy_View_Links::GONE, $out );
				$this->assertStringContainsString( 'and it works.', $out );
			}
		}
	}

	/** @dataProvider apps */
	public function test_the_row_says_what_the_apps_own_address_rule_says( string $app, string $path, string $var, string $file ): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/' . $file );
		$this->assertSame( 1, preg_match( "#add_rewrite_rule\( '\^([a-z/]+)/\(#", $src, $m ), $file );
		$this->assertSame( $path, $m[1] );
		$this->assertTrue( false !== strpos( $src, "index.php?{$var}=" ) || ( false !== strpos( $src, "'index.php?' . self::QV" ) && ZAGR_Public::QV === $var ), 'the variable that opens the page' );
		$family = array_values( array_filter( ZDZ_Privacy_View_Links::families(), function ( $f ) use ( $path ) { return $path === $f['path']; } ) );
		$this->assertCount( 1, $family );
		$this->assertSame( $var, $family[0]['query'] );
		$this->assertSame( 'agreements' === $app ? ZAGR_Words::COUNT : strlen( self::key( $app ) ), $family[0]['whole'] );
	}

	public function test_the_list_the_agreements_draw_from_is_one_the_gate_trusts(): void {
		$words = ZAGR_Words::generate();
		$this->assertSame( ZAGR_Words::COUNT, count( explode( '-', $words ) ) );
		$out = self::reply( 'It is at https://app.example.com/agreement/' . str_replace( '-', ' ', $words ) . ' for them.' );
		$this->assertStringContainsString( 'link-hidden-in-privacy-view', $out );
		$note = (string) ( json_decode( $out, true )['data']['note'] ?? '' );   // the words are drawn anew each time, and one may be "data"
		foreach ( explode( '-', $words ) as $w ) {
			$this->assertDoesNotMatchRegularExpression( '/\b' . $w . '\b/', str_replace( array( 'It is at', 'for them.', 'link-hidden-in-privacy-view', 'https://app.example.com/agreement/' ), '', $note ), $out );
		}
	}

	public function test_the_apps_other_addresses_stay(): void {
		foreach ( array( '/vault/site-safety-plan/', '/vault/shared', '/vault/excerpt/12', '/agreement/', '/pay/', 'agreement/<words>', 'https://app.example.com/pay/now' ) as $a ) {
			$text = "See {$a} for more.";
			$this->assertSame( $text, json_decode( self::reply( $text ), true )['data']['note'] ?? null );
		}
	}

	/** Each app hands its row over where the rest of it is set up. */
	public function test_each_app_registers_its_row(): void {
		$apps = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/';
		$this->assertStringContainsString( "add_filter( 'zdz_privacy_view_secret_links', array( __CLASS__, 'secret_links' ) )", (string) file_get_contents( $apps . 'agreements/includes/class-zagr-public.php' ) );
		$this->assertStringContainsString( "add_filter( 'zdz_privacy_view_secret_links', array( 'ZIC_REST', 'secret_links' ) )", (string) file_get_contents( $apps . 'invoice/app.php' ) );
		$this->assertStringContainsString( "add_filter( 'zdz_privacy_view_secret_links', array( 'ZKV_Ext_Links', 'secret_links' ) )", (string) file_get_contents( $apps . 'knowledge/app.php' ) );
	}
}
