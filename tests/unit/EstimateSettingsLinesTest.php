<?php
/**
 * Zorderz -> Settings, the rows of Estimates: whatever is typed and cannot be kept is named after saving. A list keeps what it could
 * read; a setting whose value is no use stays as it was.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';
foreach ( array( 'doc-renderer', 'sizes', 'making', 'settings', 'added-measurements', 'fb-sizes', 'change-settings', 'desk', 'desk-settings' ) as $zdz_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-' . $zdz_f . '.php';
}
if ( ! function_exists( 'add_settings_error' ) ) {
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		$GLOBALS['zdz_test_settings_errors'][] = $message;
	}
}

final class EstimateSettingsLinesTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_settings_errors'] = array();
		$GLOBALS['zdz_test_options']         = array();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_settings_errors'], $GLOBALS['zdz_test_options'] );
	}

	private function said(): string {
		$out                                 = implode( "\n", array_map( static function ( $e ) { return html_entity_decode( $e, ENT_QUOTES ); }, $GLOBALS['zdz_test_settings_errors'] ) );
		$GLOBALS['zdz_test_settings_errors'] = array();
		return $out;
	}

	public function test_names_with_a_size_in_them(): void {
		$this->assertSame( array( '60x40 cotton' ), ZEST_Making::save_size_names( "60X40 cotton, plain cotton\n 60x40  cotton," ), 'one name, however often' );
		$say = $this->said();
		$this->assertStringContainsString( '"plain cotton" was left out', $say );
		$this->assertStringNotContainsString( '18', explode( '. ', $say )[0], 'only what was left out is named' );
		ZEST_Making::save_size_names( array( '60x40 cotton', 'plain' ) );
		$this->assertSame( '', $this->said(), 'a list comes from a pack, which says it itself' );
		ZEST_Making::save_size_names( implode( ',', array( 'a', 'b', 'c', 'd', 'e', 'f', 'g' ) ) );
		$this->assertStringContainsString( '"e" and 2 more', $this->said() );
	}

	public function test_the_ways_to_pay_on_paper(): void {
		$eleven = range( 'a', 'k' );
		$this->assertCount( 10, ZEST_Settings::save_pay_names( implode( ', ', $eleven ) ) );
		$this->assertStringContainsString( '"k" was not kept', $this->said() );
		$this->assertSame( array( 'Card', 'Bank transfer' ), ZEST_Settings::save_pay_names( 'Card, Bank  transfer, Card' ) );
		$this->assertSame( '', $this->said() );
	}

	public function test_the_days_and_the_customers_with_many_addresses(): void {
		$GLOBALS['zdz_test_options']['zest_same_customer'] = array( 'days' => 30, 'places' => array( 'Housing' ) );
		$this->assertSame( array( 'days' => 30, 'places' => array( 'Housing' ) ), ZEST_Making::save_same( array( 'days' => '9999', 'places' => 'Housing' ) ), 'they stay as they were' );
		$this->assertStringContainsString( 'the number of days was not changed', $this->said() );
		$long = str_repeat( 'long ', 20 );
		$this->assertSame( array( 'days' => 0, 'places' => array( 'Housing' ) ), ZEST_Making::save_same( array( 'days' => '0', 'places' => 'Housing, ' . $long ) ) );
		$this->assertStringContainsString( '"long long', $this->said() );
		$this->assertSame( 180, ZEST_Making::save_same( array() )['days'] );
		$this->assertSame( '', $this->said() );
	}

	public function test_the_line_that_says_where_the_job_is(): void {
		$was = array( 'name' => 'Location', 'also' => array( 'Place' ), 'complete' => true, 'format' => '{locality} - ({initials})', 'note_sep' => '' );
		$GLOBALS['zdz_test_options']['zest_location_line'] = $was;
		$this->assertSame( $was, ZEST_Making::save_location( array( 'name' => 'Location <b>', 'complete' => '0' ) ) );
		$this->assertStringContainsString( 'was not changed', $this->said() );
		$got = ZEST_Making::save_location( array( 'name' => 'Job site', 'complete' => '0' ) );
		$this->assertSame( array( 'Job site', false, array( 'Place' ), '' ), array( $got['name'], $got['complete'], $got['also'], $this->said() ) );
	}

	public function test_the_size_of_an_extra_piece(): void {
		$GLOBALS['zdz_test_options'][ ZEST_FB_Sizes::LIMITS_OPT ] = array( 'min_inches' => 2.0, 'max_inches' => 100.0 );
		$this->assertSame( array( 'min_inches' => 2.0, 'max_inches' => 100.0 ), ZEST_Change_Settings::save_limits( array( 'min_inches' => '50', 'max_inches' => '10' ) ) );
		$this->assertStringContainsString( 'the smaller one first', $this->said() );
		$this->assertSame( array( 'min_inches' => 1.0, 'max_inches' => 50.0 ), ZEST_Change_Settings::save_limits( array( 'min_inches' => '1', 'max_inches' => '50' ) ) );
		$this->assertSame( array(), ZEST_Change_Settings::save_limits( array( 'min_inches' => '', 'max_inches' => '' ) ), 'emptied: the app\'s own' );
		$this->assertSame( '', $this->said() );
	}

	public function test_a_way_to_pay_without_its_name(): void {
		$this->assertSame( array( 'Card' ), array_column( ZEST_Desk_Settings::clean_ways( array( array( 'key' => 'card', 'label' => 'Card' ), array( 'key' => '', 'label' => '', 'said' => 'By transfer', 'billing' => '' ), array( 'key' => 'cash', 'label' => '' ), array( 'key' => '', 'label' => '' ) ) ), 'label' ) );
		$this->assertStringContainsString( '"By transfer" was left out', $this->said() );
	}
}
