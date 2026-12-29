<?php
/**
 * Zorderz -> Chat, "Website pages": typed as rows (name, address, other words, what it is), kept in the shape the chat reads, and
 * read back from a list that was stored as JSON before; the same from an Identity Pack (rules.yml chat.website_pages).
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

foreach ( array( 'page-nav', 'settings', 'identity' ) as $zdz_test_pages_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-' . $zdz_test_pages_f . '.php';
}
if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
}
if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) { $GLOBALS['zdz_test_settings_errors'][] = $message; }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $u ) { return (string) $u; }
}
if ( ! function_exists( 'selected' ) ) {
	function selected( $a, $b = true, $echo = true ) {
		$out = (string) $a === (string) $b ? " selected='selected'" : '';
		if ( $echo ) {
			echo $out;
		}
		return $out;
	}
}

final class ChatWebsitePagesTest extends TestCase {

	const OLD = '{"primary_pages":[{"id":"services","name":"Our services","url":"https:\/\/www.example.com\/services\/","aliases":["what we do"],"category":"","description":"All of them"}],"tools":[{"id":"calc","name":"Price calculator","url":"https:\/\/www.example.com\/calc\/","aliases":[],"category":"tool","description":""}],"company_utility":[{"id":"cafe","name":"Caf\u00e9","url":"https:\/\/www.example.com\/cafe\/","aliases":["bistro"],"category":"","description":""}]}';

	protected function setUp(): void {
		$GLOBALS['zdz_test_options']         = array( ZANA_Page_Nav::OPT => self::OLD );
		$GLOBALS['zdz_test_settings_errors'] = array();
		ZANA_Page_Nav::reset( null );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_settings_errors'] );
		ZANA_Page_Nav::reset( null );
	}

	private function said(): string {
		$s                                   = html_entity_decode( implode( "\n", $GLOBALS['zdz_test_settings_errors'] ), ENT_QUOTES );
		$GLOBALS['zdz_test_settings_errors'] = array();
		return $s;
	}

	/** The form sends back what it shows, and nothing is lost by that. */
	public function test_a_stored_list_is_shown_as_rows_and_saved_as_it_was(): void {
		$rows = ZANA_Page_Nav::rows();
		$this->assertSame( array( 'Our services', 'Price calculator', 'Café' ), array_column( $rows, 'name' ) );
		$this->assertSame( array( 'what we do', '', 'bistro' ), array_column( $rows, 'words' ) );
		$again = ZANA_Settings::page_map( array( 'rows' => array_merge( $rows, array( array( 'name' => '', 'url' => '', 'group' => 'primary_pages' ) ) ) ) );
		$this->assertSame( json_decode( self::OLD, true ), json_decode( $again, true ) );
		$this->assertSame( json_decode( self::OLD, true ), json_decode( ZANA_Settings::page_map( self::OLD ), true ), 'the text itself, accents and all' );
		$this->assertSame( $again, ZANA_Settings::page_map( $again ), 'WordPress cleans a new option twice' );
		$this->assertSame( '', $this->said() );
	}

	public function test_a_row_that_is_no_page_is_named_and_a_new_one_gets_an_id(): void {
		$got = json_decode( ZANA_Settings::page_map( array( 'rows' => array(
			array( 'name' => 'Services', 'url' => 'www.example.com/services', 'words' => 'our work; what we do, our work', 'group' => 'primary_pages' ),
			array( 'name' => 'Services', 'url' => 'https://www.example.com/more', 'group' => 'nowhere' ),
			array( 'name' => 'Quote maker', 'url' => 'https://www.example.com/quote', 'group' => 'tools' ),
			array( 'name' => 'About us', 'url' => '', 'group' => 'company_utility' ),
			array( 'name' => 'Odd', 'url' => 'javascript:alert(1)', 'group' => 'primary_pages' ),
			array( 'id' => 'calc', 'name' => 'Calculator', 'url' => 'https://www.example.com/calc', 'category' => 'tool', 'group' => 'primary_pages' ),
		) ) ), true );
		$this->assertSame( array( 'services', 'services-2', 'calc' ), array_column( $got['primary_pages'], 'id' ) );
		$this->assertSame( array( 'https://www.example.com/services', array( 'our work', 'what we do' ) ), array( $got['primary_pages'][0]['url'], $got['primary_pages'][0]['aliases'] ) );
		$this->assertSame( array( 'tool', '' ), array( $got['tools'][0]['category'], $got['primary_pages'][2]['category'] ), 'what it is decides whether a price word may stand beside it' );
		$this->assertArrayNotHasKey( 'company_utility', $got );
		$say = $this->said();
		$this->assertStringContainsString( '"About us", "Odd" was left out', $say );
		$this->assertSame( '', ZANA_Settings::page_map( array( 'rows' => array( array( 'name' => '', 'url' => '' ) ) ) ), 'every row emptied: no pages' );
	}

	public function test_what_cannot_be_read_changes_nothing(): void {
		$this->assertSame( self::OLD, ZANA_Settings::page_map( '{"primary_pages":[' ) );
		$this->assertStringContainsString( 'stays as it was', $this->said() );
	}

	public function test_the_chat_opens_them(): void {
		$GLOBALS['zdz_test_options'][ ZANA_Page_Nav::OPT ] = ZANA_Settings::page_map( array( 'rows' => array( array( 'name' => 'Services', 'url' => 'https://www.example.com/services', 'words' => 'our work' ) ) ) );
		$this->assertSame( 'services', ZANA_Page_Nav::resolve( 'show me our work' )['id'] ?? ( ZANA_Page_Nav::resolve( 'open the services page' )['id'] ?? '' ) );
	}

	public function test_an_identity_pack_brings_them(): void {
		$p = ZANA_Identity::plan_website_pages( array( 'chat.website_pages' => array( array( 'name' => 'Services', 'url' => 'https://www.example.com/services', 'words' => array( 'our work' ) ), array( 'name' => 'Calculator', 'url' => 'https://www.example.com/calc', 'kind' => 'tool' ) ) ) );
		$this->assertSame( array(), $p['refused'] );
		$this->assertStringContainsString( ZANA_Page_Nav::OPT, (string) json_encode( $p ) );
		$this->assertStringContainsString( 'Calculator', (string) json_encode( $p ) );
		foreach ( array( 'text', array( array( 'name' => 'x' ) ), array( array( 'name' => 'x', 'url' => 'https://www.example.com', 'kind' => 'odd' ) ), array( array( 'name' => 'x', 'url' => 'https://www.example.com', 'id' => 'y' ) ) ) as $bad ) {
			$this->assertCount( 1, ZANA_Identity::plan_website_pages( array( 'chat.website_pages' => $bad ) )['refused'] );
		}
	}
}
