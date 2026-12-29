<?php
/**
 * The words the access-code reader (ZDZ_Sealed) and "Ask chat about this" (ZDZ_Ask_Context) know about a business's
 * trade and region:
 *
 *   - Core knows general building words only (door, panel, size); the trade's own words for things come from
 *     the catalog pack's vocabulary.things (the ask bar's option) and the zdz_sealed_trade_words filter, and a number
 *     beside one of them is a count, a size or a price rather than a code;
 *   - which numbers are a width and a height run together is the business's own list (vocabulary.size_numbers);
 *   - Core knows street words that many countries write before the name (Via, Rue, Calle, Strada ...); a region adds
 *     its own by the knowledge pack, an option or a filter, and the redactor and the map linkifier read the same list;
 *   - a code beside a trade word is still cut when a code word names it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', sys_get_temp_dir() . '/zdz-pb-no-content' );
}
if ( ! function_exists( 'get_template_directory' ) ) {
	function get_template_directory() { return sys_get_temp_dir() . '/zdz-pb-no-theme'; }
}
require_once __DIR__ . '/support/privacy-stubs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-context.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-maps.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';

final class SealedTradeAndStreetWordsTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_options'] = array();
		unset( $GLOBALS['zdz_test_filters']['zdz_sealed_trade_words'], $GLOBALS['zdz_test_filters']['zdz_street_first_words'], $GLOBALS['zdz_test_filters']['zdz_street_grammar'] );
		ZDZ_Sealed::flush_lists();
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = array();
		unset( $GLOBALS['zdz_test_filters']['zdz_sealed_trade_words'], $GLOBALS['zdz_test_filters']['zdz_street_first_words'], $GLOBALS['zdz_test_filters']['zdz_street_grammar'] );
		ZDZ_Sealed::flush_lists();
	}

	private static function redact( string $t ): string {
		$hidden = array();
		$map    = array();
		return ZDZ_Ask_Context::redact( $t, array(), array(), $hidden, $map );
	}

	/* ── trade words ──────────────────────────────────────────────────────── */

	public function test_core_reads_general_building_words_without_any_trade_words(): void {
		$this->assertSame( 'The keypad size is 1218', ZDZ_Sealed::cut( 'The keypad size is 1218' ), 'a number after "size is" is not a code' );
		$this->assertStringContainsString( '[gate code sealed]', ZDZ_Sealed::cut( 'Gate code 1450 lamps' ), 'Core does not know the word, so the number stays cut' );
		$this->assertStringContainsString( '[lockbox code sealed]', ZDZ_Sealed::cut( 'lockbox 2290 mailbox post' ) );
	}

	public function test_the_business_adds_its_trade_words_by_the_catalog_option_and_a_filter(): void {
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::TRADE_WORDS_OPT ] = array( 'lamp', 'bad|word' );
		$GLOBALS['zdz_test_filters']['zdz_sealed_trade_words']      = function ( $w ) { $w[] = 'mailbox'; return $w; };
		ZDZ_Sealed::flush_lists();
		$this->assertSame( 'Gate code 1450 lamps', ZDZ_Sealed::cut( 'Gate code 1450 lamps' ), 'a count of the trade\'s things' );
		$this->assertSame( 'lockbox 2290 mailbox post', ZDZ_Sealed::cut( 'lockbox 2290 mailbox post' ), 'the filter adds a word' );
		$cut = ZDZ_Sealed::cut( 'Two lamps out back. Gate code is 4821.' );
		$this->assertStringNotContainsString( '4821', $cut, 'a named code is still cut' );
		$this->assertSame( ZDZ_Sealed::TRADE_WORDS_OPT, 'zdz_ask_trade_words', 'the same words the ask bar reads (catalog vocabulary.things)' );
	}

	/** A width and a height run together: only the numbers the business's own list names, and only where it says so. */
	public function test_numbers_that_are_sizes_are_the_businesss_own_list(): void {
		$say = array( 'Keypad: 1218 door', 'Keypad: 1218 doors and 1224', 'shelf 1630 for the gate' );
		foreach ( $say as $t ) {
			$this->assertStringContainsString( 'sealed]', ZDZ_Sealed::cut( $t ), 'no list: the number is cut. ' . $t );
		}
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::SIZE_NUMBERS_OPT ] = array( array( 'digits' => '12(?:18|24)', 'pair' => '12(?:18|24)' ), array( 'digits' => '16(?:20|30)', 'after' => 'Shelf' ), array( 'digits' => '(' ), array( 'after' => 'lamp' ), 'x' );
		ZDZ_Sealed::flush_lists();
		foreach ( $say as $t ) {
			$this->assertSame( $t, ZDZ_Sealed::cut( $t ), 'on the list, beside a building word, or right after the word the row names' );
		}
		$this->assertStringNotContainsString( '1318', ZDZ_Sealed::cut( 'Keypad: 1318 door' ), 'not on the list' );
		$this->assertStringNotContainsString( '1218', ZDZ_Sealed::cut( 'The gate is 1218' ), 'on the list, and no such word beside it' );
		$this->assertStringNotContainsString( '1218', ZDZ_Sealed::cut( 'keypad code at the side door is 1218' ) );
		$this->assertStringNotContainsString( '1630', ZDZ_Sealed::cut( 'shelf 1630 for the gate, a pin' ), 'a code word in the same sentence' );
		$this->assertStringNotContainsString( '1630', ZDZ_Sealed::cut( 'keypad by the shelf, pin 1630' ) );
		$this->assertSame( array(), ZDZ_Sealed::clean_size_numbers( array( array( 'digits' => 'a/b' ), array( 'digits' => '1218', 'pair' => '(' ), array( 'digits' => '1218', 'after' => 'a|b' ), array( 'digits' => '\d*' ) ) ), 'a row that cannot be read lets nothing off, nor one that matches nothing at all' );
	}

	/** An updated site has the usual sizes in its settings; a new one starts with none. */
	public function test_an_update_writes_the_usual_sizes_into_the_settings(): void {
		$had             = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = new class() {
			public $prefix     = 'wp_';
			public $last_error = '';
			public function get_charset_collate() { return ''; }
			public function query( $sql ) { return true; }
		};
		$opt = &$GLOBALS['zdz_test_options'];
		ZDZ_Sealed::maybe_install();
		$this->assertArrayNotHasKey( ZDZ_Sealed::SIZE_NUMBERS_OPT, $opt, 'a new site' );
		$opt = array( ZDZ_Sealed::SCHEMA_OPT => 1 );
		ZDZ_Sealed::maybe_install();
		$this->assertSame( ZDZ_Sealed::SIZE_NUMBERS_BEFORE, $opt[ ZDZ_Sealed::SIZE_NUMBERS_OPT ] );
		$this->assertSame( ZDZ_Sealed::SIZE_NUMBERS_BEFORE, ZDZ_Sealed::clean_size_numbers( $opt[ ZDZ_Sealed::SIZE_NUMBERS_OPT ] ), 'every row of it is read' );
		$opt = array( ZDZ_Sealed::SCHEMA_OPT => 1, ZDZ_Sealed::SIZE_NUMBERS_OPT => array() );
		ZDZ_Sealed::maybe_install();
		$this->assertSame( array(), $opt[ ZDZ_Sealed::SIZE_NUMBERS_OPT ], 'a list of its own, even an empty one, stays' );
		$GLOBALS['wpdb'] = $had;
	}

	public function test_a_kind_word_with_two_letters_swapped_is_read_as_the_word(): void {
		$this->assertSame( '[gate code sealed]', ZDZ_Sealed::cut( 'gtae 4821' ) );
		$this->assertSame( '[keypad code sealed] on the left', ZDZ_Sealed::cut( 'keyapd: 5521 on the left' ) );
		$this->assertSame( 'the gtae is stuck', ZDZ_Sealed::cut( 'the gtae is stuck' ), 'only the code is taken out: the words stay as written' );
	}

	public function test_the_words_after_a_code_do_not_show_it(): void {
		foreach ( array( 'red', 'green box', 'blue gate', 'yellow', 'orange door' ) as $after ) {
			$this->assertStringNotContainsString( '4821', ZDZ_Sealed::cut( "Entry code 4821 $after" ), $after );
		}
		$this->assertSame( 'Paint code 1440 white', ZDZ_Sealed::cut( 'Paint code 1440 white' ) );
		foreach ( array( 'Grass in back', 'Turf in back', 'Garden on the right', 'Fence is new' ) as $after ) {   // no full stop: not a street's name
			$this->assertStringNotContainsString( '4821', ZDZ_Sealed::cut( "Lockbox: 4821 $after" ), $after );
		}
	}

	/* ── street words written before the name ────────────────────────────── */

	public function test_core_street_first_words_are_the_common_ones(): void {
		foreach ( array( 'Avenida', 'Calle', 'Camino', 'Carrer', 'Paseo', 'Piazza', 'Plaza', 'Rua', 'Rue', 'Strada', 'Via', 'Vía', 'Viale' ) as $w ) {
			$this->assertContains( mb_strtolower( $w, 'UTF-8' ), ZDZ_Sealed::street_first_words() );
			$this->assertSame( 'Meet at [address] tomorrow', self::redact( "Meet at 1450 $w Example tomorrow" ), $w );
		}
		$this->assertSame( 'Meet at [address] tomorrow', self::redact( 'Meet at 1450 Camino del Example tomorrow' ), 'the small word between is read whole' );
		$this->assertSame( 'Meet at [address] tomorrow', self::redact( 'Meet at 1450 Rue du Example tomorrow' ) );
		$this->assertSame( array(), ZDZ_Maps::street_grammar(), 'the linkifier keeps its own defaults' );
	}

	public function test_a_region_adds_street_first_words_by_option_and_filter(): void {
		$this->assertSame( 'Then 1450 Ulica Example tomorrow', self::redact( 'Then 1450 Ulica Example tomorrow' ), 'Core does not know the word' );
		$this->assertSame( 'Meet at [address] tomorrow', self::redact( 'Meet at 1450 Ulica Example tomorrow' ), 'a word of place in front says enough' );
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::STREET_FIRST_OPT ] = array( 'Ulica', '12x', 'a|b' );
		$GLOBALS['zdz_test_filters']['zdz_street_first_words']       = function ( $w ) { $w[] = 'calea'; return $w; };
		$words = ZDZ_Sealed::street_first_words();
		$this->assertContains( 'ulica', $words );
		$this->assertContains( 'calea', $words );
		$this->assertNotContains( '12x', $words, 'a word is letters only' );
		$this->assertNotContains( 'a|b', $words );
		$this->assertSame( 'Then [address] tomorrow', self::redact( 'Then 1450 Ulica Example tomorrow' ) );
		$this->assertSame( 'Then [address] tomorrow', self::redact( 'Then 1450 Calea Example tomorrow' ) );
		$g = ZDZ_Maps::street_grammar();
		$this->assertContains( 'Ulica', $g['first'], 'the linkifier reads the same list, capitalised' );
		$this->assertContains( 'Via', $g['first'] );
	}

	public function test_the_knowledge_pack_writes_the_street_words(): void {
		$p = ZDZ_Identity_Pack::plan_street_words( array( 'addresses.street_first_words' => array( 'Rue', 'Strada  Vecchia', '12x', 'rue' ) ) );
		$this->assertSame( array( 'addresses.street_first_words' ), array_column( $p['refused'], 'path' ), 'a word that is not letters is refused' );
		$this->assertSame( ZDZ_Sealed::STREET_FIRST_OPT, $p['writes'][0]['option'] );
		$this->assertSame( array( 'rue', 'strada vecchia' ), $p['writes'][0]['value'] );
		$this->assertArrayHasKey( 'street-words', ZDZ_Identity_Pack::settings_consumers() );
	}

	public function test_a_region_adds_street_endings_by_option_and_filter(): void {
		$this->assertSame( array(), ZDZ_Sealed::street_end_words(), 'Core adds none: each reader knows the common ones' );
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::STREET_END_OPT ] = array( 'Close', 'close', 'Crescent', 'two words', '12', 'a' );
		$GLOBALS['zdz_test_filters']['zdz_street_end_words']       = function ( $w ) { $w[] = 'Mews'; return $w; };
		$this->assertSame( array( 'Close', 'Crescent', 'Mews' ), ZDZ_Sealed::street_end_words(), 'one word of letters each, once whatever its case' );
		unset( $GLOBALS['zdz_test_filters']['zdz_street_end_words'] );
	}

	public function test_the_knowledge_pack_writes_the_street_endings(): void {
		$p = ZDZ_Identity_Pack::plan_street_end_words( array( 'addresses.street_end_words' => array( 'Mews', 'Close', 'close', 'Rue de', '12' ) ) );
		$this->assertSame( array( 'addresses.street_end_words', 'addresses.street_end_words' ), array_column( $p['refused'], 'path' ), 'two words, or digits, are refused' );
		$this->assertSame( ZDZ_Sealed::STREET_END_OPT, $p['writes'][0]['option'] );
		$this->assertSame( array( 'Close', 'Mews' ), $p['writes'][0]['value'] );
		$this->assertArrayHasKey( 'street-end-words', ZDZ_Identity_Pack::settings_consumers() );
	}

	/** A price list with the money sign behind the number: what is sold may be a door or a gate. */
	public function test_a_price_with_its_sign_behind_is_no_code(): void {
		foreach ( array( 'Shed door: 140 €', 'Gate 140,00 €', 'Gate: 1450 €', 'Shed door: 140 kr', 'Shed door: 140 £', 'Garden gate: 1450 zł', 'Side door: 1450 CHF' ) as $price ) {
			$this->assertSame( $price, ZDZ_Sealed::cut( $price ) );
		}
		foreach ( array( 'Gate: 1450', 'Gate 1450, krill in the pond', 'Gate code 1450, 12 steps', 'Gate 1450, Kris has the key' ) as $code ) {
			$this->assertStringNotContainsString( '1450', ZDZ_Sealed::cut( $code ), $code );
		}
	}
}
