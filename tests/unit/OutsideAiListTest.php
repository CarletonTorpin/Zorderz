<?php
/**
 * The business's own words that an outside Ai may be told (ZDZ_Outside_Ai): what is typed on the page or stands in a pack, and
 * what is known already from the catalog, the price book, the apps, and the places.
 *
 *   - an entry is a word or a name of a thing; anything else is refused by name, in a pack and on the page;
 *   - nothing is told of a business that typed nothing but its everyday words;
 *   - an item that is called as a customer is makes no word harmless;
 *   - the page says what is told, takes the lists, and shows what a line becomes without sending or keeping it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/llm-road-doubles.php';
require_once __DIR__ . '/support/people-on-the-books.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

if ( ! function_exists( '_n' ) ) {
	function _n( $one, $many, $n, $d = null ) { return 1 === (int) $n ? $one : $many; }
}
if ( ! function_exists( 'number_format_i18n' ) ) {
	function number_format_i18n( $n, $d = 0 ) { return number_format( (float) $n, $d ); }
}
if ( ! function_exists( 'esc_textarea' ) ) {
	function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
}

final class OutsideAiListTest extends TestCase {

	private $was = array();

	protected function setUp(): void {
		foreach ( array( 'zdz_test_options', 'zdz_test_filters', 'zdz_test_transients', 'wpdb' ) as $g ) {
			$this->was[ $g ] = $GLOBALS[ $g ] ?? null;
		}
		$GLOBALS['zdz_test_options'] = array();
		$GLOBALS['zdz_test_filters'] = array();
		zdz_test_people( array( 'Casey Thornberry', 'Rose Hill' ), array( 'Alex Example' ) );
	}

	protected function tearDown(): void {
		foreach ( $this->was as $g => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $g ] );
			} else {
				$GLOBALS[ $g ] = $v;
			}
		}
		zdz_test_people_forget();
	}

	private function lists( array $lists ): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Outside_Ai::OPTION ] = $lists;
		ZDZ_Plain_Words::forget();
	}

	public function test_a_site_that_set_nothing_knows_the_everyday_words_only(): void {
		$this->assertSame( array( 'words' => array(), 'towns' => array(), 'makes' => array() ), ZDZ_Outside_Ai::get() );
		$this->assertSame( '2 garden lamps, [private] shade, in [private]', ZDZ_Plain_Words::clean( '2 garden lamps, Zephyrline shade, in Springfield' ) );
	}

	public function test_what_is_typed_may_be_told(): void {
		$this->lists( array( 'words' => array( 'Zephyrline', 'Leuchte' ), 'towns' => array( 'Springfield' ), 'makes' => array( 'Alma' ) ) );
		$this->assertSame( '2 garden lamps, Zephyrline shade, in Springfield', ZDZ_Plain_Words::clean( '2 garden lamps, Zephyrline shade, in Springfield' ) );
		$this->assertSame( 'Leuchte, 24 x 36', ZDZ_Plain_Words::clean( 'Leuchte, 24 x 36' ), 'the words of another language' );
		$this->assertSame( array( 'Alma lamps', '' ), array( ZDZ_Plain_Words::asked( 'Alma lamps' ), ZDZ_Plain_Words::asked( 'Alma' ) ) );
	}

	public function test_entries_are_checked_never_guessed(): void {
		$c = ZDZ_Outside_Ai::clean( array(
			'words' => array( ' Zephyrline ', 'zephyrline', '', '<b>shade</b>', '4821', str_repeat( 'x', 80 ), array( 'x' ), 'wing back 2' ),
			'towns' => 'Springfield',
			'other' => array( 'x' ),
		) );
		$this->assertSame( array( 'words', 'towns', 'makes' ), array_keys( $c ) );
		$this->assertContains( 'Zephyrline', $c['words'] );
		$this->assertContains( 'wing back 2', $c['words'] );
		foreach ( array( '', '4821', str_repeat( 'x', 80 ) ) as $none ) {
			$this->assertNotContains( $none, $c['words'] );
		}
		$this->assertCount( count( array_unique( array_map( 'strtolower', $c['words'] ) ) ), $c['words'], 'once' );
	}

	public function test_a_pack_sets_the_lists_and_says_what_it_could_not_use(): void {
		$c = ZDZ_Outside_Ai::pack_consumer( array() );
		$this->assertSame( array( 'outside-ai' ), array_keys( $c ) );
		$plan = ZDZ_Outside_Ai::plan( array( 'outside_ai.words' => array( 'Zephyrline', '4821' ), 'outside_ai.towns' => array( 'Springfield' ) ) );
		$this->assertSame( array( array( 'words', array( 'Zephyrline' ) ), array( 'towns', array( 'Springfield' ) ) ), array_map( static function ( $w ) { return array( $w['key'], $w['value'] ); }, $plan['writes'] ) );
		$this->assertSame( array( 'outside_ai.words' ), array_column( $plan['refused'], 'path' ) );
		$this->assertStringContainsString( '4821', $plan['refused'][0]['why'] );
	}

	public function test_an_apps_products_and_towns_count_but_no_customers_name(): void {
		$GLOBALS['zdz_test_filters']['zdz_outside_ai_products'] = static function () { return array( 'Zorbex panel', 'Casey Thornberry', 'Thornberry shelf' ); };
		$GLOBALS['zdz_test_filters']['zdz_outside_ai_towns']    = static function ( $t ) { return array_merge( $t, array( 'Northtown' ) ); };
		ZDZ_Plain_Words::forget();
		$this->assertSame( 'Zorbex panel for [private], in Northtown', ZDZ_Plain_Words::clean( 'Zorbex panel for Casey Thornberry, in Northtown' ) );
		$this->assertSame( '[private] shelf', ZDZ_Plain_Words::clean( 'Thornberry shelf' ), 'an item called after a customer' );
		$this->assertSame( 'Northtown', ZDZ_Plain_Words::town( 'northtown' ) );
	}

	public function test_the_page_says_what_is_told(): void {
		$this->lists( array( 'words' => array( 'Zephyrline' ), 'towns' => array( 'Springfield' ) ) );
		$h = ZDZ_Outside_Ai::section( '<form id="save">', '<form id="try">', array( 'line' => 'Lamp for "Osric"', 'told' => 'Lamp for [private]' ), 2 );
		foreach ( array( 'What an outside Ai may be told', '>Zephyrline</textarea>', '>Springfield</textarea>', '2 entries were left out', 'Lamp for [private]', 'Lamp for &quot;Osric&quot;', 'Nothing is sent, and nothing is kept.' ) as $w ) {
			$this->assertStringContainsString( $w, $h );
		}
		$this->assertSame( substr_count( $h, '<form' ), substr_count( $h, '</form>' ) );
		$this->assertDoesNotMatchRegularExpression( '/[—–]|\bAI\b/u', $h );
		$this->assertStringNotContainsString( '<form', ZDZ_Outside_Ai::section( '', '' ) );
		zdz_test_people( null );
		$this->assertStringContainsString( 'nothing is sent to such a service', ZDZ_Outside_Ai::section( '', '' ) );
		zdz_test_people( array() );
		$this->assertStringContainsString( 'does not know any customer by name yet', ZDZ_Outside_Ai::section( '', '' ) );
	}

	public function test_the_ai_usage_page_carries_it_and_names_who_is_outside(): void {
		$GLOBALS['zdz_test_options'] = array(
			'zdz_llm_openai_entries' => array(
				'near' => array( 'base' => 'http://localhost:11434/v1', 'model' => 'example-near' ),
				'far'  => array( 'base' => 'https://api.example.com/v1', 'model' => 'example-far' ),
			),
			ZDZ_Core_LLM::ROLES_OPTION => array( 'write' => array( 'provider' => 'openai:far' ), 'chat' => array( 'provider' => 'openai:near' ) ),
		);
		$h = ZDZ_LLM_Admin::roles_html();
		$this->assertSame( 1, preg_match_all( '#<td>[^<]*far <span class="pill bad">not under zero retention</span>#', $h ), $h );
		$this->assertSame( 1, substr_count( $h, '<span class="pill bad">not under zero retention</span>' ), 'not the server of one\'s own' );
		$this->assertSame( 1, substr_count( $h, 'told only harmless words' ) );
		$this->assertStringContainsString( 'the words part', ZDZ_LLM_Admin::usage_html( ZDZ_LLM_Ledger::summary( array() ), null, 'October 2026', '', null, '<p>the words part</p>' ) );
	}
}
