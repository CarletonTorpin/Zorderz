<?php
/**
 * Commission's own form on the page: whom somebody may choose, which months, and what is chosen when it opens.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
final class CommissionChooserTest extends TestCase {

	const ALEX = ZCC_Test_World::ALEX, SAM = ZCC_Test_World::SAM, ADMIN = ZCC_Test_World::ADMIN;

	protected function setUp(): void {
		require_once __DIR__ . '/support/commission-page-words.php';
		defined( 'ZCC_APP_ID' ) || define( 'ZCC_APP_ID', 'commission-calculator' );
		require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-data-permissions.php';
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-app.php';
		ZCC_Test_World::set_up();
	}

	/** The form as this person gets it, and the values and words of its list of people. */
	private function form( int $uid ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		ZDZ_Capabilities::flush();
		$html = (string) ( new ZCC_App() )->render_dashboard_widget( $uid );
		$who  = array();
		if ( preg_match( '/<select class="zcc-who">(.*?)<\/select>/s', $html, $m ) ) {
			preg_match_all( '/<option value="([^"]*)"(?: data-plan="([^"]*)")?>([^<]*)</', $m[1], $all, PREG_SET_ORDER );
			foreach ( $all as $o ) {
				$who[ $o[1] ] = trim( $o[3] ) . ( '' !== ( $o[2] ?? '' ) ? ' | ' . $o[2] : '' );
			}
		} elseif ( preg_match( '/<input type="hidden" class="zcc-who" value="([^"]*)" data-plan="([^"]*)">/', $html, $m ) ) {
			$who = array( 'only ' . $m[1] => $m[2] );
		}
		return array( $html, $who );
	}

	public function test_a_salesperson_has_themselves_and_nobody_else(): void {
		list( $html, $who ) = $this->form( self::ALEX );
		$this->assertSame( array( 'only c:101' => '10%, on what is left after costs' ), $who );
		$this->assertStringContainsString( 'data-payer="0"', $html );
		$this->assertStringNotContainsString( 'User 102', $html );
		$this->assertStringNotContainsString( '<details class="zcc-more" open>', $html );
		preg_match_all( '/<option value="(\d{4}-\d{2})">/', $html, $m );
		$this->assertSame( array( gmdate( 'Y-m' ), gmdate( 'Y' ) . '-01', (int) gmdate( 'n' ) ), array( $m[1][0], end( $m[1] ), count( $m[1] ) ), 'the months of this year, none to come' );
	}

	public function test_the_payer_chooses_among_everybody_with_a_plan(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ]['zdz_comp_is_piece_worker'] = '1';   // paid both ways
		list( $html, $who ) = $this->form( self::ADMIN );
		$this->assertSame( array( '', 'c:101', 'p:101', 'c:102', 'p:103' ), array_map( 'strval', array_keys( $who ) ) );
		$this->assertSame( array( 'User 101 (AL) | 10%, on what is left after costs', 'User 101 (AL): pay per piece | Piece rate', 'User 102 (JO) | Tiered: 5% / 7%, on what is left after costs', 'User 103 (SA): pay per piece | Piece rate' ), array_slice( array_values( $who ), 1 ) );
		$this->assertStringContainsString( '<details class="zcc-more" open>', $html, 'nobody is chosen yet, so the list is in sight' );
		$this->assertStringContainsString( 'data-payer="1"', $html );
	}

	public function test_a_payer_who_sells_has_their_own_figure_first(): void {
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ] = array( 'zdz_comp_structure' => 'flat_rate', 'zdz_comp_rate_percent' => 5, 'zdz_party_code' => 'AD', 'zdz_comp_base' => 'billed' );
		$who = $this->form( self::ADMIN )[1];
		$this->assertSame( array( 'c:201', 'My commission | 5%, on what was billed' ), array( array_key_first( $who ), reset( $who ) ) );
	}

	public function test_a_piece_worker_and_somebody_without_a_plan(): void {
		$this->assertSame( array( 'only p:103' => 'Piece rate' ), $this->form( self::SAM )[1] );
		$this->assertSame( array( 'only c:202' => 'No pay plan' ), $this->form( ZCC_Test_World::STAFF )[1], 'asked for, the answer says what is missing' );
		$GLOBALS['zdz_test_user_meta'] = array();
		$this->assertStringContainsString( 'Nobody has a pay plan yet', $this->form( self::ADMIN )[0] );
	}

	public function test_where_nobody_is_paid_by_the_piece_it_is_called_an_estimate(): void {
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_comp_structure'] = 'flat_rate';   // both: so that the names are there to read
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_comp_rate_percent'] = 5;
		$this->assertSame( 'My pay per piece | Piece rate', $this->form( self::SAM )[1]['p:103'] );
		ZDZ_Compensation::save_settings( array( 'piece_rate_eligibility' => array( 'estimate' => true ) ) );
		$this->assertSame( 'My work by the piece, an estimate | Piece rate', $this->form( self::SAM )[1]['p:103'] );
		$this->assertSame( 'User 103 (SA): by the piece, an estimate | Piece rate', $this->form( self::ADMIN )[1]['p:103'] );
		ZDZ_Compensation::save_settings( array( 'piece_rate_eligibility' => array( 'estimate' => null ) ) );
		$this->assertFalse( ZDZ_Compensation::piece_is_estimate(), 'people are paid from it, unless the business says otherwise' );
	}

	public function test_without_a_billing_system_there_is_nothing_to_choose(): void {
		ZCC_FreshBooks::$client = null;
		$html = $this->form( self::ADMIN )[0];
		$this->assertStringContainsString( 'not connected yet', $html );
		$this->assertStringNotContainsString( 'zcc-run', $html );
	}
}
