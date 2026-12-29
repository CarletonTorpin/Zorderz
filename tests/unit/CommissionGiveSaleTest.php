<?php
/**
 * The Review tab of the Commission settings: an invoice that belongs to nobody can be given to somebody there. The people
 * offered are those with a pay plan and a code of their own; a sale given by hand is listed and can be taken back.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_attr_e' ) ) {
	function esc_attr_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}

/**
 * In a process of its own: it brings a database that answers.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CommissionGiveSaleTest extends TestCase {

	private $db;

	protected function setUp(): void {
		if ( ! function_exists( 'admin_url' ) ) {
			function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
		}
		if ( ! function_exists( 'wp_nonce_field' ) ) {
			function wp_nonce_field() {}
		}
		require_once __DIR__ . '/support/commission-give-sale-words.php';
		defined( 'ZCC_REST_NS' ) || define( 'ZCC_REST_NS', 'zorderz/v1' );
		defined( 'ZCC_URL' ) || define( 'ZCC_URL', 'https://example.test/' );
		if ( ! defined( 'ARRAY_A' ) ) {
			define( 'ARRAY_A', 'ARRAY_A' );
		}
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-admin.php';
		$GLOBALS['wpdb'] = $this->db = new class {
			public $prefix = 'wp_';
			public $rows   = array();
			public function prepare( $sql, ...$a ) { return vsprintf( str_replace( '%s', "'%s'", $sql ), is_array( $a[0] ?? null ) ? $a[0] : $a ); }
			public function get_var( $sql ) { return false !== strpos( $sql, 'SHOW TABLES' ) ? 'wp_zcc_rep_overrides' : ( $this->rows ? 1 : null ); }
			public function get_results( $sql, $o = null ) { return false !== strpos( $sql, 'rep_overrides' ) ? $this->rows : array(); }
			public function update( $t, $d, $w, $f = null, $g = null ) { $this->rows[0] = $d + $this->rows[0]; return 1; }
			public function insert( $t, $d, $f = null ) { $this->rows[] = $d + array( 'id' => 1 ); return 1; }
			public function delete( $t, $w, $f = null ) { $this->rows = array(); return 1; }
		};
		$plan = static function ( int $id, string $name, string $code ): array { return array( 'configured' => true, 'party_id' => $id, 'display_name' => $name, 'code' => $code, 'structure' => 'flat_rate', 'rate_percent' => 5.0 ); };
		$GLOBALS['zdz_test_options'] = array( 'zcc_review_items' => array( 'sale:44' => array( 'invoice_id' => 44, 'invoice_number' => '0000044', 'role' => 'sale', 'reason' => 'no_attribution' ), 'install:45' => array( 'invoice_id' => 45, 'invoice_number' => '0000045', 'role' => 'install', 'reason' => 'no_installer' ) ) );
		$GLOBALS['zdz_test_filters']['zdz_compensation_all_plans'] = static function () use ( $plan ) { return array( $plan( 7, 'Alex Example', 'AL' ), $plan( 8, 'No Code Example', '' ) ); };
		ZDZ_Compensation::flush_code_cache();
	}

	private static function page(): string {
		$m = new ReflectionMethod( 'ZCC_Admin', 'render_review_tab' );
		$m->setAccessible( true );
		ob_start();
		$m->invoke( null );
		return (string) ob_get_clean();
	}

	public function test_a_sale_of_nobody_can_be_given_to_somebody_and_taken_back(): void {
		$html = self::page();
		$this->assertSame( 1, substr_count( $html, '<select name="code"' ), 'the sale, not the installation' );
		$this->assertStringContainsString( '<option value="AL">Alex Example (AL)</option>', $html );
		$this->assertStringNotContainsString( 'No Code Example', $html, 'a sale cannot be credited to somebody without a code' );
		$this->assertStringNotContainsString( 'Sales given by hand', $html );
		$this->assertSame( array( 'AL' => 'Alex Example' ), (array) $GLOBALS['zcc_test_called']['wp_localize_script'][2]['people'], 'the search for other days offers the same people' );

		$this->assertTrue( ZCC_Rep_Overrides::assign( 44, 'al', 1, '0000044' )['ok'] );
		$this->assertSame( 'AL', ZCC_Rep_Overrides::get_code( 44 ) );
		$html = self::page();
		$this->assertStringContainsString( 'Sales given by hand', $html );
		$this->assertStringContainsString( 'data-label="Invoice">0000044</td>', $html );
		$this->assertStringContainsString( 'name="take_back" value="44"', $html );

		ZCC_Rep_Overrides::remove( 44 );
		$this->assertStringNotContainsString( 'Sales given by hand', self::page() );
	}

	public function test_whoever_made_the_estimate_is_said_and_chosen_in_advance_and_nobody_is_paid_by_that(): void {
		require_once __DIR__ . '/support/estimate-salesperson-double.php';
		ZEST_Salesperson::$who = array( 44 => array( 'user_id' => 7, 'name' => 'Alex Example', 'code' => '', 'estimate' => '1001' ) );
		$html = self::page();
		$this->assertSame( array( 44 ), array_keys( ZEST_Salesperson::$asked ), 'only sales are asked about' );
		$this->assertStringContainsString( 'Alex Example made estimate 1001 for it.', $html );
		$this->assertStringContainsString( '<option value="AL" selected>', $html );
		$this->assertSame( array(), $this->db->rows, 'a suggestion pays nobody' );

		ZEST_Salesperson::$who[44]['user_id'] = 8;   // whoever has no code cannot be given it
		$html = self::page();
		$this->assertStringContainsString( 'They have no pay plan with a code yet', $html );
		$this->assertStringNotContainsString( ' selected>', $html );
	}

	/** Whose sale it is can be in question on a sale that has a code (ZCC_Held): it is given to a person, over the codes that were read. */
	public function test_a_sale_with_a_code_can_be_given_to_somebody_too(): void {
		$row = array( 'invoice_id' => 46, 'invoice_number' => '0000046', 'role' => 'held', 'reason' => 'in_question', 'people' => array( 7 ), 'codes' => array( 'ZZ', 'AL' ), 'asks' => array( 'unknown_beside', 'no_match' ), 'asked' => str_repeat( 'ab', 16 ), 'month' => '2026-02' );
		$GLOBALS['zdz_test_options']['zcc_review_items'] = array( 'sale:44' => array( 'invoice_id' => 44, 'invoice_number' => '0000044', 'role' => 'sale', 'reason' => 'no_attribution' ) );
		ZCC_Review::note( array( $row, array( 'people' => array( 8 ) ) + $row ) );
		$this->assertSame( 3, substr_count( self::page(), '<select name="code"' ) );
		$this->assertSame( 'Invoice 0000046 counts as a sale of 7 from now on. Something else on it is in question, so it waits: open their month in Commission.', ZCC_Admin::gave( 'held:46:8', 'AL', 1 ) );
		$this->assertSame( array( 'sale:44', 'held:46:7' ), array_keys( ZCC_Review::open() ), 'it is answered for everybody it waited for, and another question is left' );
		$this->assertSame( 1, substr_count( self::page(), '<select name="code"' ), 'whose it is, is not asked any more' );
		$this->assertSame( array( 'code' => 'AL', 'user_id' => 7, 'over' => 'AL/ZZ' ), ZCC_Rep_Overrides::given( 46 ) );
		$this->assertStringContainsString( 'no longer on the list', ZCC_Admin::gave( 'held:46:8', 'AL', 1 ) );
		$this->assertSame( 'Nobody with a pay plan has the code QQ.', ZCC_Admin::gave( 'sale:44', 'QQ', 1 ) );
	}

	public function test_two_people_with_one_code_are_told_apart(): void {
		$plan = static function ( int $id, string $name ): array { return array( 'configured' => true, 'party_id' => $id, 'display_name' => $name, 'code' => 'AL', 'structure' => 'flat_rate', 'rate_percent' => 5.0 ); };
		$GLOBALS['zdz_test_filters']['zdz_compensation_all_plans'] = static function () use ( $plan ) { return array( $plan( 7, 'Alex Example' ), $plan( 8, 'Alma Example' ) ); };
		foreach ( array( 7, 8 ) as $id ) {   // the test's own people have no names: 8 is 8
			$GLOBALS['zdz_test_user_meta'][ $id ] = array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 5, 'zdz_party_code' => 'AL' );
		}
		ZDZ_Compensation::flush_code_cache();
		$html = self::page();
		$this->assertStringContainsString( '<option value="#7">Alex Example (AL)</option><option value="#8">Alma Example (AL)</option>', $html );
		$this->assertStringContainsString( 'Two people have the code AL', ZCC_Rep_Overrides::assign( 44, 'AL', 1 )['error'] );
		$this->assertSame( array( 'ok' => true, 'user_id' => 8 ), ZCC_Rep_Overrides::assign( 44, '#8', 1, '0000044' ) );
		$this->assertStringContainsString( 'data-label="Whose sale">8 (AL)</td>', self::page() );
		$this->assertSame( 8, ZCC_Attribution::given( 44 )['user_id'] );
		$this->assertFalse( ZCC_Rep_Overrides::assign( 44, '#99', 1 )['ok'], 'nobody with a pay plan' );
	}

	public function test_a_table_from_before_persons_were_kept_still_answers(): void {
		$this->db->rows = array( array( 'id' => 1, 'invoice_id' => 44, 'rep_code' => 'al', 'note' => '0000044' ) );
		$this->assertSame( array( array( 44 => 'AL' ), array( 'code' => 'AL', 'user_id' => 7, 'over' => '', 'by_code' => true ) ), array( ZCC_Rep_Overrides::all(), ZCC_Attribution::given( 44 ) ) );
		$this->assertStringContainsString( 'data-label="Whose sale">Alex Example (AL)</td>', self::page() );
	}

	/** A sale in question (ZCC_Held): what kind of question, for whom, two answers, and the list of what was decided. */
	public function test_a_sale_in_question_is_settled_here_too_and_taken_back(): void {
		$GLOBALS['zdz_test_options']['zcc_review_items'] = array();
		$asked = str_repeat( 'ab', 16 );
		ZCC_Review::note( array( array( 'invoice_id' => 45, 'invoice_number' => '0000045', 'role' => 'held', 'reason' => 'in_question', 'people' => array( 7 ), 'asks' => array( 'no_match', 'no_cost' ), 'asked' => $asked, 'month' => '2026-02' ) ) );
		$html = self::page();
		$this->assertStringContainsString( 'A line matches nothing in the catalog, so it has no cost. No cost is known for something that was sold.', $html );
		$this->assertMatchesRegularExpression( '~Commission<br>.*February 2026~', $html );
		$this->assertStringContainsString( 'name="key" value="held:45:7"', $html );
		$this->assertStringContainsString( 'name="asked" value="' . $asked . '"', $html );
		$this->assertSame( array( 1, 1, 0, 0, 1 ), array( substr_count( $html, 'value="pay"' ), substr_count( $html, 'value="not"' ), substr_count( $html, '<select name="code"' ), substr_count( $html, '>Decided</h2>' ), substr_count( $html, 'value="zcc_review_dismiss"' ) ), 'whose sale it is, is not in question' );

		$say = static function ( array $more ): string { return ZCC_Admin::settled( $more + array( 'key' => 'held:45:7' ), 1 ); };
		foreach ( array( array( 'say' => 'pay', 'asked' => str_repeat( 'cd', 16 ) ), array( 'say' => 'pay' ), array( 'say' => 'pay', 'asked' => $asked, 'key' => 'held:46:7' ) ) as $stale ) {
			$this->assertStringContainsString( 'has changed since this page was opened', $say( $stale ) );
		}
		$this->assertSame( 'That did not work. Try again.', $say( array( 'say' => 'back', 'asked' => $asked ) ) );
		$this->assertSame( array(), ZCC_Held::all() );
		$this->assertSame( 'Invoice 0000045 is paid as it was worked out. It counts in February 2026.', $say( array( 'say' => 'pay', 'asked' => $asked ) ) );
		$this->assertSame( array( array(), 'pay' ), array( ZCC_Review::open(), ZCC_Held::all()['sale:7:45']['say'] ) );
		$html = self::page();
		$this->assertStringContainsString( '>Decided</h2>', $html );
		$this->assertStringContainsString( 'name="back" value="sale:7:45"', $html );
		$this->assertStringContainsString( 'Taken back.', ZCC_Admin::settled( array( 'back' => 'sale:7:45' ), 1 ) );
		$this->assertStringContainsString( 'no longer on the list', ZCC_Admin::settled( array( 'back' => 'sale:7:45' ), 1 ) );
		$this->assertSame( array(), ZCC_Held::all() );
	}
}
