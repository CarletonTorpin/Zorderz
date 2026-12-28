<?php
/**
 * The words of the Document desk's screens as the server sends them (ZEST_Desk_Screen_Words): nothing to a site that has
 * no words of its own, every word to one that has. That they are the script's own words is checked in
 * tests/js/desk-words.test.mjs.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'is_textdomain_loaded' ) ) {
	function is_textdomain_loaded( $domain ) {
		return ! empty( $GLOBALS['zdz_test_deskui_domains'][ $domain ] );
	}
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-desk-screen-words.php';

final class EstimateDeskScreenWordsTest extends TestCase {

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_deskui_domains'] );
	}

	public function test_a_site_in_english_is_sent_nothing(): void {
		$this->assertSame( array(), ZEST_Desk_Screen_Words::all() );
	}

	public function test_a_site_with_a_translation_is_sent_every_word(): void {
		$GLOBALS['zdz_test_deskui_domains'] = array( 'zorderz' => true );
		$all = ZEST_Desk_Screen_Words::all();
		$this->assertSame( ZEST_Desk_Screen_Words::table(), $all );
		$this->assertGreaterThan( 600, count( $all ) );
		$this->assertSame( $all, array_filter( $all, 'is_string' ) );
		$this->assertNotContains( '', $all );
		$this->assertSame( 'Send now', $all['mail_yes'] );
	}

	public function test_the_blanks_the_screens_fill_in_stay_in_the_words(): void {
		$all = ZEST_Desk_Screen_Words::table();
		$this->assertStringContainsString( '{billing}', $all['void_ask_billing'] );
		$this->assertStringContainsString( '%1$s', $all['row_paid'] );
		$this->assertSame( '{postcode}', $all['postcode'] );
		$this->assertStringContainsString( '{phone}', $all['howpay_hint'] );
	}
}
