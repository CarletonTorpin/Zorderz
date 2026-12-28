<?php
/**
 * What a test estimate of an account in Privacy View may hold, and who may see one: the rules on their own, case by case
 * (ZEST_PV_Test, ZEST_PV_Marks). The whole way of one, over the app's requests, is test-estimate-test-estimates.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-followup-stubs.php';

final class EstimateTestEstimateRulesTest extends TestCase {

	const ALEX  = 61;
	const ROBIN = 66; // the administrator who may message the account
	const PV    = 70;

	/** @var ZDZ_Test_EstFu_DB */
	private $db;

	protected function setUp(): void {
		$this->db = zdz_test_estfu_people( array( self::ALEX => array( 'zdz_sales', 'AA' ), self::ROBIN => array( 'administrator', 'RR' ), self::PV => array( 'administrator', 'PV' ) ) );
		$GLOBALS['zdz_test_user_meta'][ self::PV ]['zdz_privacy_view'] = '1';
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to']         = self::ROBIN;
		ZEST_Privacy_View::cols_changed();
	}

	protected function tearDown(): void {
		zdz_test_estfu_teardown();
		ZEST_Privacy_View::cols_changed();
	}

	/* ── who it is for ───────────────────────────────────────────────────── */

	public static function names(): array {
		return array(
			'the words that were dictated'       => array( 'Alex Example', 'estimate for alex example', 'Test Customer Alex Example' ),
			'one nobody dictated is left out'    => array( 'Alex Harborview', 'estimate for Alex', 'Test Customer Alex' ),
			'none of them dictated'              => array( 'Morgan Example', 'estimate for the office', 'Test Customer estimate' ),
			'nobody named'                       => array( '', 'two widgets', 'Test Customer estimate' ),
			'the mark is not said twice'         => array( 'Test Customer: Alex', 'test customer alex', 'Test Customer Alex' ),
			'the mark in another case'           => array( 'TEST  customer - Alex', 'alex', 'Test Customer Alex' ),
			'a word that only begins like it'    => array( 'Test Customers Alex', 'test customers alex', 'Test Customer Test Customers Alex' ),
			'an apostrophe and a hyphen'         => array( "D'Example Alex-Jordan", "d'example, alex-jordan", "Test Customer D'Example Alex-Jordan" ),
			'half of a word is not the word'     => array( 'Alexander', 'alex', 'Test Customer estimate' ),
			'no number, address or email'       => array( 'Alex 5550199 www.example.com alex@example.com', 'alex 5550199 www.example.com alex@example.com', 'Test Customer Alex' ),
			'at most six'                        => array( 'One Two Three Four Five Six Seven', 'one two three four five six seven', 'Test Customer One Two Three Four Five Six' ),
		);
	}

	/** @dataProvider names */
	public function test_the_customer_is_the_mark_and_the_words_the_account_said( string $read, string $said, string $want ): void {
		$this->assertSame( $want, ZEST_PV_Test::name( $read, $said ) );
	}

	public function test_the_business_s_own_mark_leads(): void {
		$GLOBALS['zdz_test_options']['zest_test_fixture'] = 'Practice Person';
		$this->assertSame( 'Practice Person Alex', ZEST_PV_Test::name( 'Practice Person Alex', 'alex' ) );
		$this->assertTrue( ZEST_Terms_Note::is_test( ZEST_PV_Test::name( 'Alex', 'alex' ) ), 'and the app knows such a customer for one' );
	}

	public static function streets(): array {
		return array(
			array( '12 Example St', 'at 12 example street', true ), array( '12 N Example Ave', '12 north example avenue', true ), array( '', 'nothing said', true ),
			array( '12 Example St Apt 4', '12 example street apartment 4', true ), array( '12 Example St Apt 4', '12 example street', false ), array( '21 Example St', '12 example street', false ),
			array( '12 Sample St', '12 example street', false ), array( '12-14 Example St', '12 example street', false ), array( '12 [street]', '12 street', false ), array( 'Street·AB12C', 'street ab12c', false ),
		);
	}

	/** @dataProvider streets */
	public function test_a_street_is_the_one_that_was_dictated_or_none( string $street, string $said, bool $ok ): void {
		$this->assertSame( $ok, ZEST_PV_Test::street_ok( $street, $said ) );
	}

	/* ── its words ───────────────────────────────────────────────────────── */

	public static function texts(): array {
		return array(
			array( 'Call 555-0199 or (555) 555-0142', 'Call or' ), array( 'Call +1 555 555 0142 now', 'Call now' ), array( 'write alex@example.com today', 'write today' ),
			array( 'see https://example.com/a?b=1 and www.example.com/x', 'see and' ), array( 'see example.com/a first', 'see first' ), array( 'id 1234567 here', 'id here' ),
			array( "12 x 24, 10.5 by 20\nsecond   line", "12 x 24, 10.5 by 20\nsecond line" ), array( 'No. 2 box of 12, $1,250.00', 'No. 2 box of 12, $1,250.00' ),
		);
	}

	/** @dataProvider texts */
	public function test_nothing_in_its_words_can_be_called_written_to_or_followed( string $in, string $out ): void {
		$this->assertSame( $out, ZEST_PV_Test::plain( $in, 500 ) );
	}

	public function test_a_text_is_cut_whole_characters_at_a_time(): void {
		$this->assertSame( 'éé', ZEST_PV_Test::plain( 'éééé', 2 ) );
		$this->assertSame( '', ZEST_PV_Test::plain( array( 'x' ), 10 ), 'a text is text' );
	}

	public function test_a_code_is_found_wherever_it_stands(): void {
		foreach ( array( 'Bcdf·AB12C', "a\nb·c", '⟦x', 'y⟧', 'for [Name]', '[private]', array( 'a' => array( 'b' => array( '[street]' ) ) ), "\xff·" ) as $v ) {
			$this->assertTrue( ZEST_PV_Test::has_code( $v ), json_encode( $v, JSON_INVALID_UTF8_SUBSTITUTE ) );
		}
		foreach ( array( '', 'name', '[other item]', 'a - b', array(), array( 'a', 1, null ), null, 12 ) as $v ) {
			$this->assertFalse( ZEST_PV_Test::has_code( $v ), json_encode( $v ) );
		}
	}

	public static function sizes(): array {
		return array(
			array( '12 x 24', '12 x 24' ), array( '12" x 24"', '12 x 24' ), array( '10 1/2 by 20 1/4 in', '10 1/2 x 20 1/4' ), array( '1/2 x 3/8', '1/2 x 3/8' ), array( 'about 10.5×20 white', '10.5 x 20' ), array( '3/4 x 10', '3/4 x 10' ),
			array( '12 3/7 x 24', '' ), array( '12 5/4 x 24', '' ), array( '12345 x 24', '' ), array( '0 x 24', '' ), array( '12', '' ), array( 'twelve by twenty four', '' ), array( array( 12, 24 ), '' ),
		);
	}

	/** @dataProvider sizes */
	public function test_a_size_is_numbers_or_nothing( $in, string $out ): void {
		$this->assertSame( $out, ZEST_PV_Test::size( $in ) );
	}

	public function test_a_line_is_these_fields_and_no_other(): void {
		$got = ZEST_PV_Test::items( array(
			array( 'description' => 'Location: 12 Example Street (AB & CD)', 'unit_price' => 0, 'customer_email' => 'alex@example.com', 'html' => '<b>x</b>' ),
			array( 'name' => 'Widget', 'qty' => '2', 'rate' => '19.999', 'measurements' => array( '12 x 24', array( 'x' ), '555-0199' ), 'pb' => array( 'sku' => 'A-1', 'cost' => 5 ), 'item_id' => "x' OR 1=1" ),
			array( 'description' => 'Discount', 'unit_price' => -99999999999999, 'quantity' => 'many', 'is_discount' => 1 ),
			array( 'description' => '   ' ), 'not a line',
		) );
		$this->assertSame( array(
			array( 'description' => 'Location: 12 Example Street', 'sub_description' => '', 'quantity' => 1, 'unit_price' => 0.0 ),
			array( 'description' => 'Widget', 'sub_description' => '', 'quantity' => 2, 'unit_price' => 20.0, 'measurements' => '12 x 24', 'pb' => array( 'sku' => 'A-1' ) ),
			array( 'description' => 'Discount', 'sub_description' => '', 'quantity' => 0, 'unit_price' => -10000000000000.0, 'is_discount' => true ),
		), $got );
		$this->assertCount( 2000, ZEST_PV_Test::items( array_fill( 0, 2300, array( 'description' => 'x' ) ) ) );
	}

	public function test_every_sentence_is_plain_and_the_platform_is_told_the_short_ones(): void {
		$m = new ReflectionMethod( 'ZEST_PV_Test', 'sentences' );
		$m->setAccessible( true );
		$all = $m->invoke( null );
		$this->assertGreaterThan( 25, count( $all ) );
		foreach ( $all as $k => $s ) {
			$this->assertDoesNotMatchRegularExpression( '/%[sd]|—|–|\bAI\b/', $s, $k );
			$this->assertSame( $s, ZEST_PV_Test::words( $k ) );
		}
		$this->assertSame( ZEST_PV_Test::words( 'refused' ), ZEST_PV_Test::words( 'no such key' ) );
		foreach ( ZEST_PV_Test::phrases() as $p ) {
			$this->assertLessThanOrEqual( 60, strlen( $p ) );
		}
		$this->assertNotEmpty( array_intersect( $all, ZEST_PV_Test::phrases() ) );
	}

	/* ── who may see one ─────────────────────────────────────────────────── */

	public function test_only_the_two_see_one_and_nobody_a_removed_one(): void {
		$sees = static function ( $row ): array {
			return array_values( array_filter( array( 0, self::ALEX, self::ROBIN, self::PV ), static function ( $u ) use ( $row ) { return ZEST_Privacy_View::sees_row( $row, $u ); } ) );
		};
		$row = array( 'id' => 5, 'pv_test' => (string) self::PV, 'pv_removed_at' => null );
		$this->assertSame( array( self::ROBIN, self::PV ), $sees( $row ) );
		$this->assertSame( array( self::ROBIN, self::PV ), $sees( (object) $row ), 'an object too' );
		$this->assertSame( array(), $sees( array( 'pv_removed_at' => '2026-01-05 10:00:00' ) + $row ) );
		$this->assertCount( 4, $sees( array( 'pv_test' => '0' ) + $row ), 'any other estimate: the other rules decide' );
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = 0;
		$this->assertSame( array( self::PV ), $sees( $row ), 'with no administrator chosen, the account alone' );
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = self::ALEX;
		$this->assertSame( array( self::PV ), $sees( $row ), 'and one who may not be chosen is none' );
	}

	public function test_a_row_read_without_its_marks_is_asked_for_them_once(): void {
		$id  = $this->db->estimate( array( 'pv_test' => self::PV ) );
		$bit = array( 'id' => (string) $id, 'customer_name' => 'x' );
		$this->db->log = array();
		$this->assertFalse( ZEST_Privacy_View::sees_row( $bit, self::ALEX ) );
		$this->assertTrue( ZEST_Privacy_View::sees_row( $bit, self::PV ) );
		$this->assertTrue( ZEST_Privacy_View::may_be_test( $bit ) );
		$this->assertCount( 1, preg_grep( '/SELECT pv_test/', $this->db->log ) );
		$this->assertTrue( ZEST_Privacy_View::sees_row( array( 'customer_name' => 'x' ), self::ALEX ), 'a row that never came from the table is no test' );
	}

	public function test_the_filter_names_the_table_as_the_statement_does(): void {
		$this->assertSame( ' AND pv_test = 0', ZEST_Privacy_View::real_sql() );
		$this->assertSame( ' AND e.pv_test = 0', ZEST_Privacy_View::real_sql( 'e.' ) );
		$this->assertSame( ' AND ex.pv_test = 0', ZEST_Privacy_View::real_sql( "e' x." ), 'never more than a name' );
		$this->assertSame( ' AND pv_test = 0', ZEST_Access::real_sql() );
	}

	public function test_a_database_that_cannot_be_asked_counts_as_marked(): void {
		$this->db->missing = array( 'wp_zest_estimates' );
		$GLOBALS['wpdb']   = new class() {
			public $prefix     = 'wp_';
			public $last_error = 'gone away';
			public function get_col( $q ) { return array(); }
		};
		$this->assertNull( ZEST_Privacy_View::marks_state() );
		$this->assertTrue( ZEST_Privacy_View::has_col() );
		$GLOBALS['wpdb']->last_error = '';
		$this->assertFalse( ZEST_Privacy_View::has_col(), 'asked again, and answered: they are not there' );
		$this->assertSame( '', ZEST_Privacy_View::real_sql() );
		$GLOBALS['wpdb'] = null;
		ZEST_Privacy_View::cols_changed();
		$this->assertFalse( ZEST_Privacy_View::marks_state(), 'no database: no test estimate' );
	}

	public function test_the_other_systems_hold_none(): void {
		$this->assertSame( array( array(), array() ), array( ZEST_Privacy_View::test_client_ids(), ZEST_Privacy_View::test_contact_ids() ) );
	}
}
