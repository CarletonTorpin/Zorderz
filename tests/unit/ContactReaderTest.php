<?php
/**
 * ZDZ_Contact_Reader and what the customer-detail coder does with it: a phone number and a street are hidden from a model however
 * they are written, and what is sold, counted, measured, and priced stays.
 *
 *   - tests/fixtures/contact-lines.txt: several hundred lines as people write them, the detail marked in each;
 *   - the business's own words, towns, and customers decide, looked up word by word: a catalog of thousands of items turns no rule off;
 *   - the business's own text (a catalog, a prompt) is read by the sure rules only and keeps its bytes;
 *   - a text comes back letter for letter to whoever may read it, and a second look changes nothing;
 *   - a pattern that gives up loses no word and lets no detail through.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
}
if ( ! function_exists( 'wp_timezone_string' ) ) {
	function wp_timezone_string() { return 'UTC'; }
}
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-business-profile.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-maps.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-access-words.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-sealed.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-ask-context.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-private.php';
require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-plain-words.php';

/** A database that holds one list of customers. */
final class ZDZ_Test_Streets_DB extends ZDZ_Test_Vault_DB {
	public $rows   = array();
	public $table  = 'wp_zest_client_index';
	public $change = 'a';
	public $broken = false;
	public $reads  = 0;

	public function get_var( $sql ) {
		return preg_match( "/^SHOW TABLES LIKE '([^']+)'/", $sql, $m ) ? ( $this->table === $m[1] ? $m[1] : null ) : parent::get_var( $sql );
	}
	public function get_results( $sql, $out = null ) {
		if ( false === strpos( $sql, $this->table ) ) {
			return array();
		}
		if ( false !== strpos( $sql, 'COUNT(*)' ) ) {
			return array( array( 'n' => (string) count( $this->rows ), 'id' => '9', 'changed' => $this->change ) );
		}
		$this->reads++;
		$this->last_error = $this->broken ? 'gone' : '';
		return $this->broken ? null : $this->rows;
	}
	public function live( string $street, array $more = array() ): void {
		$this->rows[] = $more + array( 'p_street' => $street, 'p_street2' => '', 'p_city' => '', 'p_code' => '', 'mob_phone' => '', 'home_phone' => '', 'bus_phone' => '' );
	}
}

final class ContactReaderTest extends TestCase {

	const NOBODY = array( 'ledger' => array(), 'other' => array(), 'surname' => array(), 'team' => array(), 'first' => array(), 'sig' => '' );

	protected function setUp(): void {
		$GLOBALS['wpdb'] = new ZDZ_Test_Vault_DB();
		$this->business();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_transients'], $GLOBALS['wpdb'] );
		ZDZ_Business_Profile::flush();
		ZDZ_Outside_Ai::forget();
		ZDZ_Contact_Reader::flush( true );
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	/** A shop that sells lamps, shelves, tables, and planters in three towns. */
	private function business( string $country = 'US', array $options = array() ): void {
		$GLOBALS['zdz_test_options'] = $options + array(
			'zdz_business_profile'          => array( 'contact' => array( 'phone' => '(555) 555-0100', 'address' => array( 'country' => $country, 'region' => 'IL', 'locality' => 'Springfield', 'postal' => '62704' ) ) ),
			ZDZ_Ask_Context::PLACES_OPT     => array( 'Springfield', 'Northtown', 'Lake Example' ),
			ZDZ_Private::PLACES_OPT         => array( 'Lake Example' ),
			ZDZ_Private::PLAIN_WORDS_OPT    => array( 'oak', 'floor', 'wall', 'garden', 'front', 'spring', 'french', 'white' ),
			ZDZ_Sealed::TRADE_WORDS_OPT     => array( 'floor lamp', 'wall shelf', 'oak table', 'garden planter' ),
			ZDZ_Sealed::SIZE_NUMBERS_OPT    => array( array( 'digits' => '(?:12|18|24|30|36)(?:12|18|24|36|48)', 'after' => '', 'pair' => '' ) ),
		);
		$GLOBALS['zdz_test_transients'] = array();
		ZDZ_Business_Profile::flush();
		ZDZ_Outside_Ai::forget();
		ZDZ_Contact_Reader::flush( true );
		ZDZ_Private::flush_lists();
		ZDZ_Sealed::reset_state();
	}

	private function coder( string $purpose = 'unit-reader' ): ZDZ_Private {
		$c = ZDZ_Private::for( $purpose, array( 'table_exists' => '__return_false', 'team' => static function () { return array(); } ) );
		$c->new_request();
		return $c;
	}

	/** The text as a model gets it, each code as "▮". */
	private function sent( string $text, bool $company = false, ?array $idx = null ): string {
		return $this->bare( $this->coder()->encode( $text, $idx ?? self::NOBODY, false, null, $company ? array( 'company' => true ) : array() ) );
	}

	private function bare( string $coded ): string {
		return (string) preg_replace( '/\x{27E6}[^\x{27E7}]*\x{27E7}/u', '▮', $coded );
	}

	/** The customers of the list the "~list~" lines are read with. */
	private static function customers(): ZDZ_Test_Streets_DB {
		$db = new ZDZ_Test_Streets_DB();
		foreach ( array( '1470 N Larkspur Ln, Apt 3', '1472-1474 Oak Hollow St Northtown', "1476 O'Example Dr", '12 Birchwood St', '1478 Oak Hollow', '930 Springfield Ave', '1480 White Dr', '1482 5th Ave', '1984 Summer Ln', '750 Elm St' ) as $s ) {
			$db->live( $s );
		}
		return $db;
	}

	/** @return array<int,array{0:string,1:string,2:string,3:string,4:string}> kind, text, what a model gets, the line, the business's country */
	private static function lines(): array {
		$out = array();
		foreach ( (array) file( dirname( __DIR__ ) . '/fixtures/contact-lines.txt', FILE_IGNORE_NEW_LINES ) as $l ) {
			if ( '' === $l || '#' === $l[0] ) {
				continue;
			}
			preg_match( '/^~(?:(list~|seal~)|([A-Z]{2})~)? /', $l, $m );
			$kind = $m && '' === ( $m[2] ?? '' ) ? ( $m[1] ?? 'left' ) : '';
			$t    = (string) substr( $l, strlen( $m[0] ?? '' ) );
			$t    = in_array( $t[0], array( '{', '[' ), true ) ? $t : str_replace( '\n', "\n", $t );
			$want = (string) preg_replace( '/«[^»]*»/u', '▮', $t );
			$out[] = array( $kind, str_replace( array( '«', '»' ), '', $t ), 'seal~' === $kind ? str_replace( 'Gate code 1234', '[gate code sealed]', $want ) : $want, $l, $m[2] ?? 'US' );
		}
		return $out;
	}

	/* ── the lines ────────────────────────────────────────────────────── */

	public function test_each_marked_detail_goes_and_everything_else_stays(): void {
		$bad   = array();
		$lines = self::lines();
		$this->assertGreaterThan( 700, count( $lines ) );
		foreach ( $lines as list( $kind, $text, $want, $line, $country ) ) {
			$GLOBALS['wpdb'] = 'list~' === $kind ? self::customers() : new ZDZ_Test_Vault_DB();
			$this->business( $country );
			$got = $this->sent( $text );
			if ( 'left' === $kind ? $got === $want : $got !== $want ) {
				$bad[] = $line . ( 'left' === $kind ? '   IS FOUND NOW: take its "~ " away' : '   GOT: ' . $got );
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** To whoever may read it a text comes back as it was written, and the router's second look finds nothing new. */
	public function test_each_line_comes_back_and_a_second_look_changes_nothing(): void {
		$bad = array();
		foreach ( self::lines() as list( $kind, $text, , $line, $country ) ) {
			$this->business( $country );
			foreach ( array( array(), array( 'company' => true ) ) as $o ) {
				$c     = $this->coder();
				$coded = $c->encode( $text, self::NOBODY, false, null, $o );
				if ( 'seal~' !== $kind && $c->decode( $coded, true ) !== $text ) {
					$bad[] = 'not back: ' . $line;
				}
				if ( $c->encode( $coded, self::NOBODY, true, null, $o ) !== $coded ) {
					$bad[] = 'another second look: ' . $line;
				}
			}
		}
		$this->assertSame( array(), $bad );
	}

	/** The business's own text: nothing over the end of a line, nothing that needs a guess, and every other byte as it is. */
	public function test_in_the_businesss_own_text_only_what_is_sure_goes(): void {
		$bad = array();
		foreach ( self::lines() as list( $kind, $text, $want, $line, $country ) ) {
			$this->business( $country );
			$got = $this->sent( $text, true );
			if ( '' === $kind && $want === $text && $got !== $text ) {
				$bad[] = $line . '   GOT: ' . $got;
			}
		}
		$this->business();
		$this->assertSame( array(), $bad, 'a price, a size, or a count of a catalog' );
		foreach ( array( 'Send it to 1450 Oak Hollow St.' => 'Send it to ▮', 'call 555-555-0142' => 'call ▮', '1450 Via Example' => '▮', "Quote 640\nHalf Circle St 325" => null, "Lamp 345\nOak Hollow St" => null, '1450 oak hollow st' => null, 'job at 1450 Larkspur tomorrow' => null, "555\n555-0142" => "555\n▮", 'see "O\u2019Example" \u00bd in. {"a":"x\n"}' => null ) as $text => $want ) {
			$this->assertSame( $want ?? $text, $this->sent( (string) $text, true ), (string) $text );
		}
	}

	/* ── other countries ──────────────────────────────────────────────── */

	public function test_a_business_abroad_keeps_its_own_ways_and_gets_these(): void {
		foreach ( array(
			'GB' => array( 'Ring 020 7946 0000 today' => 'Ring ▮ today', 'at 12 Example Close, SW1A 1AA' => 'at ▮, ▮', '142 oak hollow, Northtown, SW1A 1AA' => '▮, Northtown, ▮', 'delivered to 142 oak hollow rd' => 'delivered to ▮', 'local 012-3456' => 'local ▮' ),
			'DE' => array( 'Tel. 030 1234567, Beispielstraße 12a' => 'Tel. ▮, ▮', 'Termin 24.12.2026 um 14:30, 1.234,56 €' => null, 'Regal 120 x 60, 3 Stück' => null ),
			'FR' => array( "12 bis rue de l'Exemple, 01 23 45 67 89" => '▮, ▮', '3 lampes, 45,50 €' => null ),
			'MX' => array( 'Calle Ejemplo #123, tel 55 1234 5678' => '▮, tel ▮', 'vivo en 145 Larkspur' => 'vivo en ▮' ),
			'CA' => array( '1450 Larkspur, Northtown, ON K1A 0B1' => '▮, Northtown, ON K1A 0B1', '555-555-0142' => '▮' ),
			'AU' => array( '3/14 Sample Parade' => '▮', '1300 555 014' => '▮' ),
		) as $country => $lines ) {
			$this->business( $country );
			foreach ( $lines as $text => $want ) {
				$this->assertSame( $want ?? $text, $this->sent( (string) $text ), "$country: $text" );
			}
		}
	}

	/* ── what the business sets up ────────────────────────────────────── */

	/** A bakery's words for things are not a lamp shop's: each says its own. */
	public function test_what_is_sold_comes_from_the_business(): void {
		$this->business( 'US', array( ZDZ_Private::PLAIN_WORDS_OPT => array( 'bread' ), ZDZ_Sealed::TRADE_WORDS_OPT => array( 'loaf' ), ZDZ_Sealed::SIZE_NUMBERS_OPT => array() ) );
		$this->assertSame( '▮', $this->sent( '1224 oak sq' ) );
		$this->assertSame( '2 half circle loafs', $this->sent( '2 half circle loafs' ) );
		$this->assertSame( 'add 2 Half Circle Loafs', $this->sent( 'add 2 Half Circle Loafs' ), 'its own word for a thing behind a shape' );
	}

	/**
	 * A short form that is a street's word as well ("dr", "ct", "pl") is a thing only where the business lists it among its
	 * words for things (catalog.yml vocabulary.things); a phrase it lists is that thing whatever number stands in front, and
	 * its size numbers (vocabulary.size_numbers) say the rest. Nobody else loses a street by it.
	 */
	public function test_a_short_form_is_a_thing_where_the_business_lists_it(): void {
		$stays = array( '36 Single Dr 640', '36 Side Dr 24 x 80', '46 Panel Dr', '640 bronze dr', '1450 single dr', '640 white oak dr', "2 2880 White Dr\n2 3280 White Dr", '2880 example dr', '2880 example white dr', '525 chain drive', '6 Inch Chain Drive', '640 white oak dr 36 x 80' );
		$goes  = array( '1450 larkspur white dr' => '▮', '46 W. Panel Dr' => '▮', 'at 12 French Dr' => 'at ▮', '1450 larkspur dr' => '▮', '1450 Larkspur Dr, 2 single dr' => '▮, 2 single dr' );
		$this->business( 'US', array(
			ZDZ_Private::PLAIN_WORDS_OPT => array( 'oak', 'white', 'bronze', 'single', 'side', 'panel' ),
			ZDZ_Sealed::TRADE_WORDS_OPT  => array( 'door', 'dr', 'single dr', 'bronze dr', 'white oak dr', 'chain drive' ),
			ZDZ_Sealed::SIZE_NUMBERS_OPT => array( array( 'digits' => '(?:28|32)(?:70|80)', 'after' => '', 'pair' => '' ) ),
		) );
		foreach ( $stays as $t ) {
			$this->assertSame( $t, $this->sent( $t ), 'listed: ' . $t );
		}
		foreach ( $goes as $t => $want ) {
			$this->assertSame( $want, $this->sent( $t ), 'a street there as well: ' . $t );
		}
		$this->business();
		foreach ( array( '640 bronze dr', '2880 example dr', '640 white oak dr', '1450 single dr', '525 chain drive' ) as $t ) {
			$this->assertSame( '▮', $this->sent( $t ), 'not listed: ' . $t );
		}
		$this->business( 'US', array( ZDZ_Sealed::TRADE_WORDS_OPT => array( 'roll ct', 'ct' ), ZDZ_Private::PLAIN_WORDS_OPT => array( 'roll', 'plain' ) ) );   // "ct" as a count
		$this->assertSame( '1200 roll ct', $this->sent( '1200 roll ct' ) );
		$this->assertSame( '▮', $this->sent( '1200 larkspur ct' ) );
	}

	/** What the business lists as one phrase stays, in front of a street's word and behind it. */
	public function test_a_phrase_of_its_own_stays_a_count(): void {
		$own = array( ZDZ_Sealed::TRADE_WORDS_OPT => array( 'street sign', 'racing green', 'forest green' ), ZDZ_Private::PLAIN_WORDS_OPT => array( 'sign', 'racing', 'forest', 'green' ) );
		$this->business( 'US', $own );
		foreach ( array( '1210 reflective street signs', '1200 Reflective Street Signs', '60 oak hollow street signs' ) as $t ) {
			$this->assertSame( $t, $this->sent( $t ) );
		}
		$this->business( 'GB', $own );
		foreach ( array( '3 Racing Green', '12 Forest Green at 45', '12 forest green' ) as $t ) {
			$this->assertSame( $t, $this->sent( $t ) );
		}
		$this->assertSame( 'at ▮', $this->sent( 'at 3 Forest Green' ) );
		$this->assertSame( '▮', $this->sent( '3 Larkspur Green' ), 'one of its words does not make a street a thing' );
		$this->assertSame( '▮, ▮', $this->sent( '3 Forest Green, LS6 2AB' ) );
		$this->business( 'DE', array( ZDZ_Sealed::TRADE_WORDS_OPT => array( 'gartenweg' ) ) );
		$this->assertSame( 'Gartenweg 12 Platten, ▮', $this->sent( 'Gartenweg 12 Platten, Beispielweg 12' ) );
	}

	/**
	 * Most streets are called Main, Oak, or White, and what is written about a house comes right behind them. The rule that keeps
	 * counts ("500 custom street signs") may never let such an address through.
	 */
	public function test_an_address_on_a_street_of_a_common_name_goes_whatever_follows(): void {
		$shown = array();
		foreach ( array( 'US', 'GB' ) as $country ) {
			$this->business( $country );
			foreach ( array( 'Main', 'Oak', 'Pine', 'Cedar', 'Cherry', 'Church', 'Center', 'White', 'Brown', 'Spring', 'Mill', 'Glass', 'White Oak' ) as $name ) {
				foreach ( array( 'St', 'Ave', 'Road', 'Dr', 'Lane', 'Ct', 'Street' ) as $kind ) {
					foreach ( array( 'windows', 'doors', 'stairs', 'photos', 'keys', 'tenants', 'shelves', 'signs', 'boards', 'tiles', 'needs 2 lamps', 'repairs' ) as $i => $what ) {
						foreach ( array( 1453 + $i, 213 + $i ) as $no ) {
							$t = "$no $name $kind $what";
							if ( "▮ $what" !== $this->sent( $t ) ) {
								$shown[] = "$country: $t";
							}
						}
						$small = strtolower( ( 1453 + $i ) . " $name $kind" ) . " $what";
						if ( ! in_array( $kind, array( 'Street', 'Road', 'Lane' ), true ) && "▮ $what" !== $this->sent( $small ) ) {
							$shown[] = "$country: $small";
						}
					}
				}
			}
		}
		$this->assertSame( array(), $shown );
	}

	/** Where its customers live says how streets are written, too: their postal codes name the country. */
	public function test_customers_abroad_bring_their_countrys_ways(): void {
		$lines = array( '14 rue exemple', '1420 avenue Exemple', '14 larkspur road' );
		foreach ( $lines as $t ) {
			$this->assertSame( $t, $this->sent( $t ) );
		}
		foreach ( array( 'H2X 1Y4' => array( '▮', '▮', '14 larkspur road' ), 'ls6 2ab' => array( '14 rue exemple', '1420 avenue Exemple', '▮' ) ) as $code => $want ) {
			$db = new ZDZ_Test_Streets_DB();
			$db->live( '', array( 'p_city' => 'Quarryville', 'p_code' => $code ) );
			$GLOBALS['wpdb'] = $db;
			$GLOBALS['zdz_test_transients'] = array();
			ZDZ_Contact_Reader::flush( true );
			$this->assertSame( $want, array_map( array( $this, 'sent' ), $lines ), $code );
			$this->assertSame( $lines, array_map( function ( $t ) { return $this->sent( $t, true ); }, $lines ), 'its own text does not change with its customers' );
		}
	}

	/** Without a town, a word at the end that is also an everyday one says nothing. */
	public function test_towns_come_from_the_business_and_its_customers(): void {
		$this->assertSame( '1450 Oak Hollow Ridge, Quarryville', $this->sent( '1450 Oak Hollow Ridge, Quarryville' ) );
		$db = new ZDZ_Test_Streets_DB();
		$db->live( '', array( 'p_city' => 'Quarryville', 'p_code' => '49999', 'mob_phone' => '555-201-0142' ) );
		$db->live( '', array( 'p_city' => '12 Oak St', 'mob_phone' => '555-201-0143' ) );   // typed where the town goes
		$GLOBALS['wpdb'] = $db;
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '▮, Quarryville', $this->sent( '1450 Oak Hollow Ridge, Quarryville' ) );
		$this->assertSame( array( 'quarryville' => true ), ZDZ_Contact_Reader::customers()['towns'] );
		$this->assertSame( array( '555' ), ZDZ_Contact_Reader::customers()['areas'] );
		$this->assertSame( '49999 south Quarryville', $this->sent( '49999 south Quarryville' ), 'a postal code of its customers' );
	}

	public function test_the_regions_own_street_words_count_in_any_letters(): void {
		$this->assertSame( '1450 Example Close', $this->sent( '1450 Example Close' ) );
		$this->assertSame( '1450 Ffordd Example', $this->sent( '1450 Ffordd Example' ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::STREET_END_OPT ]   = array( 'Close' );
		$GLOBALS['zdz_test_options'][ ZDZ_Sealed::STREET_FIRST_OPT ] = array( 'ulica', 'ffordd' );
		ZDZ_Sealed::reset_state();
		ZDZ_Contact_Reader::flush();
		$this->assertSame( '▮', $this->sent( '1450 Ffordd Example' ) );
		$this->assertSame( 'at ▮', $this->sent( 'at 1450 ffordd example' ) );
		$this->assertSame( '▮', $this->sent( '1450 Example Close' ) );
		$this->assertSame( '▮, springfield', $this->sent( '1450 example close, springfield' ) );
		$this->assertSame( '1450 we close at 5', $this->sent( '1450 we close at 5' ) );
		$this->assertSame( '▮', $this->sent( '1450 Ulica Example' ) );
	}

	/** Thousands of items: the words are looked up one by one, and every rule still works, as fast as with ten. */
	public function test_a_long_catalog_turns_no_rule_off(): void {
		$words = array();
		for ( $i = 0; $i < 5000; $i++ ) {
			$words[] = 'gizmo' . strtr( (string) $i, '0123456789', 'abcdefghij' ) . ' lamp';
		}
		$db = new ZDZ_Test_Streets_DB();
		for ( $i = 0; $i < 3000; $i++ ) {
			$db->live( ( 2000 + $i ) . ' Larkspur St', array( 'p_city' => 'Town' . strtr( (string) $i, '0123456789', 'abcdefghij' ), 'mob_phone' => ( 201 + $i % 700 ) . '5550142' ) );
		}
		$this->business( 'US', array( ZDZ_Private::PLAIN_WORDS_OPT => $words, ZDZ_Sealed::TRADE_WORDS_OPT => array_map( static function ( $w ) { return strstr( $w, ' ', true ); }, $words ) ) );
		$GLOBALS['wpdb'] = $db;
		ZDZ_Contact_Reader::flush( true );
		$warned = array();
		set_error_handler( static function ( $n, $m ) use ( &$warned ) { $warned[] = $m; return true; } );
		try {
			$got = $this->sent( "add 2 gizmoefab Circle lamps\n1450 oak hollow st\n1450 Oak Ridge, Townbjjj\n555 555 01 42\n2 Half Circle gizmocjj\n3017 larkspur\n$300-1500" );
		} finally {
			restore_error_handler();
		}
		$this->assertSame( "add 2 gizmoefab Circle lamps\n▮\n▮, Townbjjj\n▮\n2 Half Circle gizmocjj\n▮\n$300-1500", $got );
		$this->assertSame( array(), $warned, 'no pattern too large' );
		foreach ( array( false, true ) as $company ) {
			$m = new ReflectionMethod( 'ZDZ_Contact_Reader', 'phone_pattern' );
			$m->setAccessible( true );
			$this->assertLessThan( 8000, strlen( $m->invoke( null, array_map( 'strval', range( 200, 240 ) ), $company ) ) );
		}
	}

	/* ── the customers' own streets ───────────────────────────────────── */

	public function test_the_list_of_streets_is_read_once_and_anew_when_a_customer_changes(): void {
		$db = self::customers();
		$GLOBALS['wpdb'] = $db;
		$this->assertSame( 'we did ▮ yesterday', $this->sent( 'we did 1470 larkspur yesterday' ) );
		$this->sent( '1472 oak hollow' );
		$this->assertSame( 1, $db->reads );
		ZDZ_Contact_Reader::flush( true );   // the next request
		$this->assertSame( '▮', $this->sent( '1470 larkspur' ) );
		$this->assertSame( 1, $db->reads, 'kept' );
		$kept = json_encode( $GLOBALS['zdz_test_transients'][ ZDZ_Contact_Reader::KEPT ] );
		$this->assertStringNotContainsString( 'client_id', (string) $kept );
		$this->assertStringContainsString( '"1470":"larkspur"', (string) $kept );
		$db->live( '1490 Copper Kettle Ln' );
		$db->change = 'b';
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '▮ and ▮', $this->sent( '1490 copper kettle and 1470 larkspur' ) );
		$this->assertSame( 2, $db->reads );
	}

	public function test_a_list_that_is_missing_or_cannot_be_read_only_rests(): void {
		$db         = self::customers();
		$db->broken = true;
		$GLOBALS['wpdb'] = $db;
		$this->assertSame( '1470 larkspur, ▮', $this->sent( '1470 larkspur, 1470 Larkspur Ln' ) );
		$db->table = 'wp_other';
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '1470 larkspur, ▮', $this->sent( '1470 larkspur, 1470 Larkspur Ln' ) );
		$GLOBALS['wpdb'] = null;
		ZDZ_Contact_Reader::flush( true );
		$this->assertSame( '▮', $this->sent( '1470 Larkspur Ln' ) );
	}

	/** Another program's list of customers can be added; a name that is none never reaches a query. */
	public function test_an_app_adds_its_own_list(): void {
		$db        = self::customers();
		$db->table = 'wp_shop_people';
		$db->rows  = array( array( 'addr' => '1494 Juniper Bend' ) );
		$GLOBALS['wpdb'] = $db;
		$GLOBALS['zdz_test_filters']['zdz_private_street_tables'] = static function ( $t ) {
			return $t + array( 'shop_people' => array( 'street' => array( 'addr', 'x; DROP' ), 'id' => 'id' ), 'bad name' => array( 'street' => array( 'a' ), 'id' => 'id' ) );
		};
		$this->assertSame( 'at ▮', $this->sent( 'at 1494 juniper-bend' ) );
	}

	/** The business's own text is a prompt: a customer's list changes, and a cached prompt must not. */
	public function test_the_list_is_not_asked_for_the_businesss_own_text(): void {
		$GLOBALS['wpdb'] = self::customers();
		$this->assertSame( '1470 larkspur', $this->sent( '1470 larkspur', true ) );
		$text   = "12 Front Ct, Quarryville\n1450 5e Avenue\nSKU 5555550142, ref 2015550142, 14 larkspur road";
		$before = $this->sent( $text, true );
		$GLOBALS['wpdb']->live( '1490 Larkspur Ln', array( 'p_city' => 'Quarryville', 'p_code' => 'K1A 0B1', 'mob_phone' => '201-555-0142' ) );
		$GLOBALS['wpdb']->live( '1491 Larkspur Ln', array( 'p_city' => 'Quarryville', 'p_code' => 'LS6 2AB', 'mob_phone' => '201-555-0143' ) );
		$GLOBALS['wpdb']->change = 'b';
		ZDZ_Contact_Reader::flush( true );
		$this->assertNotSame( $before, $this->sent( $text ), 'in a note they count' );
		$this->assertSame( $before, $this->sent( $text, true ), 'their towns, area codes, and countries say nothing there either' );
	}

	/* ── in every order ───────────────────────────────────────────────── */

	/** A paper's number, a customer, a town, and a postal code look like a street: the name goes first. */
	public function test_names_are_read_before_the_loosest_rule(): void {
		$idx = array( 'ledger' => array( 'alex example' => 42 ), 'surname' => array( 'example' => true ) ) + self::NOBODY;
		$this->assertSame( '10010 ▮, Northtown, IL 62704', $this->sent( '10010 Alex Example, Northtown, IL 62704', false, $idx ) );
		$out = $this->coder()->encode( '10010 Alex Example, Northtown, IL 62704', $idx );
		$this->assertStringContainsString( '⟦c:42⟧', $out );
	}

	public function test_a_name_right_behind_a_line_end_of_json_is_seen(): void {
		$idx = array( 'ledger' => array( 'alex example' => 42 ), 'surname' => array( 'example' => true ), 'first' => array( 'alex' => true ) ) + self::NOBODY;
		$in  = '{"notes":"x\n1450 Oak Hollow St\nGate code 1234\nAlex Example called","b":"it\\\\n","c":"O\u2019Example \u00bd"}';
		$out = $this->sent( $in, false, $idx );
		$this->assertSame( '{"notes":"x\n▮\n[gate code sealed]\n▮ called","b":"it\\\\n","c":"▮ ½"}', $out );
		$this->assertIsArray( json_decode( str_replace( '▮', 'a', $out ), true ), 'still JSON' );
		$twice = (string) json_encode( array( 'inner' => (string) json_encode( array( 'n' => "x\n1450 Oak Hollow St\nok \u{BD}" ) ) ) );
		$out   = $this->sent( $twice );
		$this->assertStringNotContainsString( '1450', $out );
		$inner = json_decode( (string) json_decode( $out, true )['inner'], true );
		$this->assertSame( "x\n▮\nok \u{BD}", $inner['n'] ?? null, 'JSON inside of JSON' );
	}

	public function test_a_name_with_an_apostrophe_as_html_writes_it(): void {
		$idx = array( 'other' => array( 'sam o example' => true, 'sam oexample' => true ), 'surname' => array( 'oexample' => true, 'o example' => true, 'example' => true ) ) + self::NOBODY;
		$this->assertStringNotContainsString( 'Example', $this->sent( 'Sam O&#39;Example called', false, $idx ) );
		$this->assertSame( 'Don&#39;t call', $this->sent( 'Don&#39;t call', false, $idx ) );
	}

	/** Codes of an earlier reading hold letters and digits: they are not read again. */
	public function test_a_code_is_never_read(): void {
		$c = $this->coder();
		for ( $i = 0; $i < 150; $i++ ) {
			$c->new_request();
			$in  = '555-555-0142, 04 03 90 14 75, 1450 Oak Hollow St, 1450 larkspur ct, +44 20 7946 0000';
			$out = $c->encode( $in, self::NOBODY );
			$this->assertSame( $in, $c->decode( $out, true ) );
			$this->assertDoesNotMatchRegularExpression( '/⟦[^⟧]*⟦/u', $out );
		}
	}

	public function test_a_code_made_before_still_opens(): void {
		$c = $this->coder( 'assistant' );
		foreach ( array( '555-555-0142', '1450 Oak St', "two\nlines", 'O\u2019Example' ) as $plain ) {
			$code = ZDZ_Private::sealed_codes( $c->seal( $plain ) )[0];
			$c->new_request();
			$this->assertSame( $plain, $c->open( $code ) );
			$this->assertSame( "a $plain b", $c->decode( 'a ⟦e:' . $code . '⟧ b', true ) );
		}
	}

	/** The Hours app's stored notes were coded by rules of their own: what they gave they give. */
	public function test_the_hours_apps_own_notes_are_coded_as_ever(): void {
		$h = ZDZ_Private::for( 'hours', array( 'table_exists' => '__return_false', 'team' => static function () { return array(); } ) );
		foreach ( array(
			'1450 oak st'                  => null,
			'add 2 Quarter Circle shelves' => 'add ▮ shelves',
			'1450 Oak St, Apt 12'          => '▮, Apt 12',
			'+15555550142'                 => null,
			'555 5550142'                  => null,
			'gate code 1234 at 1450 Oak'   => '▮ at 1450 Oak',
			'1450 Via Example'             => '▮',
		) as $in => $want ) {
			$out = $h->encode( (string) $in, self::NOBODY );
			$this->assertSame( $want ?? $in, $this->bare( $out ), (string) $in );
			$this->assertSame( $in, $h->decode( $out, true ) );
		}
	}

	/* ── digits of other scripts ──────────────────────────────────────── */

	/** Whatever digits a number is written in, it is that number; and it comes back in the digits it was written in. */
	public function test_every_scripts_digits_are_read(): void {
		$zeros = array( 0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6, 0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0DE6, 0x0E50, 0x0ED0, 0x0F20, 0x1040, 0x1090, 0x17E0, 0x1810, 0x1946, 0x19D0, 0x1A80, 0x1A90, 0x1B50, 0x1BB0, 0x1C40, 0x1C50, 0xA620, 0xA8D0, 0xA900, 0xA9D0, 0xA9F0, 0xAA50, 0xABF0, 0xFF10, 0x104A0, 0x11066, 0x11136, 0x1D7CE, 0x1D7F6, 0x1E950 );
		foreach ( $zeros as $zero ) {
			$own = array();
			for ( $i = 0; $i < 10; $i++ ) {
				$own[ (string) $i ] = mb_chr( $zero + $i, 'UTF-8' );
			}
			$in   = strtr( "a 5555550142 b, 1450 oak hollow st, 555-555-0142\n12 lamps 14 x 22, 86 Half Circle, 3079", $own );
			$want = strtr( "a ▮ b, ▮, ▮\n12 lamps 14 x 22, 86 Half Circle, 3079", $own );
			$c    = $this->coder();
			$out  = $c->encode( $in, self::NOBODY );
			$this->assertSame( $want, $this->bare( $out ), dechex( $zero ) );
			$this->assertSame( $in, $c->decode( $out, true ), dechex( $zero ) );
			$this->assertSame( $out, $c->encode( $out, self::NOBODY, true ) );
		}
		$this->assertSame( 'x [gate code sealed] y', $this->sent( 'x gate code ١٢٣٤ y' ) );
	}

	/* ── when something goes wrong ────────────────────────────────────── */

	/** A byte that is no letter made every pattern fail, and the request with it. */
	public function test_one_broken_byte_costs_only_itself(): void {
		$this->assertSame( 'Sam ? at ▮', $this->sent( "Sam \xE9 at 1450 Oak Hollow St" ) );
		$this->assertSame( 'a ? b', $this->coder()->names_only( "a \xE9 b" ) );
	}

	/** One link of many thousand letters made the whole text vanish. */
	public function test_a_very_long_link_takes_no_word_with_it(): void {
		$long = 'https://example.com/' . str_repeat( 'a-b_c/', 6000 );
		$this->assertSame( "See $long and call ▮ now", $this->sent( "See $long and call 555-555-0142 now" ) );
	}

	/** The patterns get next to nothing to work with: no word may be lost, and no detail may go out as it is written. */
	public function test_a_pattern_that_gives_up_loses_nothing_and_shows_nothing(): void {
		$text = str_repeat( "2 lamps and a shelf, please, for the hall.\n", 120 ) . "call 555-555-0142 or go to 1450 Oak Hollow St\n" . str_repeat( 'and one more lamp ', 200 );
		$hold = static function ( $s ) { return '‹' . bin2hex( $s ) . '›'; };
		$open = static function ( $s ) { return preg_replace_callback( '/‹([0-9a-f]*)›/', static function ( $m ) { return hex2bin( $m[1] ); }, $s ); };
		$read = static function ( $give_up ) use ( $text, $hold ) {
			return ZDZ_Contact_Text::in_pieces( $text, static function ( $p ) use ( $give_up ) {
				return $give_up( $p ) ? null : preg_replace( '/\d{3}-\d{3}-\d{4}/', '[p]', $p );
			}, $hold );
		};
		$whole = $read( static function ( $p ) { return strlen( $p ) > 3000; } );   // too long: read in pieces
		$this->assertSame( str_replace( '555-555-0142', '[p]', $text ), $whole );
		$never = $read( static function () { return true; } );                       // not at all: all of it is hidden, and comes back
		$this->assertStringNotContainsString( '0142', (string) preg_replace( '/‹[^›]*›/', '', $never ) );
		$this->assertSame( $text, $open( $never ) );

		for ( $n = 14; $n < 40; $n++ ) {   // no blank anywhere: no piece may end inside of a number
			$chinese = str_repeat( str_repeat( "\u{8BF7}\u{62E8}\u{6253}", $n ) . '555-555-0142', 30 );
			$this->assertSame( str_replace( '555-555-0142', '[p]', $chinese ), ZDZ_Contact_Text::in_pieces( $chinese, static function ( $p ) {
				return strlen( $p ) > 2000 ? null : preg_replace( '/\d{3}-\d{3}-\d{4}/', '[p]', $p );
			}, $hold ), "after $n words" );
		}

		$was = array( ini_get( 'pcre.jit' ), ini_get( 'pcre.backtrack_limit' ) );
		$c   = $this->coder();
		try {
			ini_set( 'pcre.jit', '0' );
			ini_set( 'pcre.backtrack_limit', '2500' );
			$got = ZDZ_Contact_Reader::contacts( $text, $hold, $hold );
		} finally {
			ini_set( 'pcre.jit', (string) $was[0] );
			ini_set( 'pcre.backtrack_limit', (string) $was[1] );
		}
		$this->assertStringNotContainsString( '0142', (string) preg_replace( '/‹[^›]*›/', '', $got ) );
		$this->assertSame( $text, $open( $got ) );
	}

	/** Half a megabyte in processor time, which a busy machine does not stretch. */
	public function test_half_a_megabyte_is_read_in_a_moment(): void {
		$cpu  = static function () { $r = getrusage(); return $r['ru_utime.tv_sec'] + $r['ru_utime.tv_usec'] / 1e6; };
		$slow = array();
		foreach ( array( '1450 oak hollow ', '1450 Oak Hollow ', '1450 via oak ', "640 720 304\n", 'address: 1450 larkspur ', '+4 5 ', 'https://example.com/', '5', '1450&nbsp;Oak ', "Oak table | 1450 | Springfield | 62704\n", 'Calle Example ', '555 ' ) as $s ) {
			$text = substr( str_repeat( $s, (int) ceil( 500000 / strlen( $s ) ) ), 0, 500000 );
			$t    = $cpu();
			ZDZ_Contact_Reader::contacts( $text, static function () { return '[p]'; }, static function () { return '[a]'; } );
			$t = $cpu() - $t;
			if ( $t > 3 ) {
				$slow[ $s ] = round( $t, 2 );
			}
		}
		$this->assertSame( array(), $slow );
	}

	/** One number of many thousand digits is nobody's phone number, and reading it takes no longer than reading words. */
	public function test_a_very_long_row_of_digits_is_read_in_a_moment(): void {
		$cpu = static function () { $r = getrusage(); return $r['ru_utime.tv_sec'] + $r['ru_utime.tv_usec'] / 1e6; };
		foreach ( array( str_repeat( '1234567890', 20000 ), str_repeat( '٠١٢٣٤٥٦٧٨٩', 10000 ), str_repeat( '1 2 3 ', 30000 ), str_repeat( '12-34-', 30000 ) ) as $long ) {
			$t   = $cpu();
			$got = $this->sent( "gate code 1234, $long and call 555-555-0142" );
			$this->assertLessThan( 3, $cpu() - $t, substr( $long, 0, 12 ) );
			$this->assertStringStartsWith( '[gate code sealed], ', $got );
			$this->assertStringEndsWith( ' and call ▮', $got );
		}
	}

	/* ── who else asks ────────────────────────────────────────────────── */

	public function test_the_ask_masker_hides_the_same_and_keeps_what_it_kept(): void {
		$mask = static function ( $s ) {
			$hidden = array();
			$map    = array();
			return array( ZDZ_Ask_Context::redact( $s, array(), array(), $hidden, $map ), $hidden );
		};
		list( $t, $hidden ) = $mask( "Reach her at (555) 555 - 0142 x12\njob at 1450 Larkspur tomorrow\nInvoice 100-2345, 800-1200 sqft, \$450-1200\nadd 2 Quarter Circle shelves" );
		$this->assertSame( "Reach her at [phone]\njob at [address] tomorrow\nInvoice 100-2345, 800-1200 sqft, \$450-1200\nadd [address] shelves", $t );   // its own rules hide a little more
		$this->assertSame( 1, $hidden['phone numbers'] ?? 0 );
	}
}
