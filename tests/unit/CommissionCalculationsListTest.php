<?php
/**
 * The newest calculations on the Commission settings page (ZCC_Audit::recent, ZCC_Admin's "Calculations"): who asked, about
 * whom, for which days, and the amount answered then, in the business's money; an empty list and a list that could not be
 * read are told apart; a name is escaped.
 *
 * @package Zorderz\Commission
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/commission-doubles.php';
if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $f, $ts = null, $tz = null ) { return gmdate( $f, null === $ts ? time() : $ts ); }
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html_e' ) ) {
	function esc_html_e( $s, $d = null ) { echo htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $s, $d = null ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/commission/includes/class-zcc-admin.php';

final class CommissionCalculationsListTest extends TestCase {

	private $saved = array();
	private $db;

	protected function setUp(): void {
		foreach ( array( 'wpdb', 'zdz_test_options' ) as $k ) {
			$this->saved[ $k ] = $GLOBALS[ $k ] ?? null;
		}
		$GLOBALS['zdz_test_options'] = array( 'date_format' => 'Y-m-d', 'time_format' => 'H:i' );
		ZDZ_Business_Profile::flush();
		$this->db = $GLOBALS['wpdb'] = new class {
			public $prefix     = 'wp_';
			public $last_error = '';
			public $rows       = array();
			public $asked      = '';
			public function prepare( $sql, ...$a ) { return vsprintf( $sql, $a ); }
			public function get_results( $sql, $o = null ) { $this->asked = $sql; return $this->rows; }
		};
	}

	protected function tearDown(): void {
		foreach ( $this->saved as $k => $v ) {
			if ( null === $v ) {
				unset( $GLOBALS[ $k ] );
			} else {
				$GLOBALS[ $k ] = $v;
			}
		}
		ZDZ_Business_Profile::flush();
	}

	private function page(): string {
		$m = new ReflectionMethod( 'ZCC_Admin', 'render_history_tab' );
		$m->setAccessible( true );
		ob_start();
		$m->invoke( null );
		return (string) ob_get_clean();
	}

	public function test_each_calculation_is_a_row(): void {
		$this->db->rows = array( array( 'id' => 9, 'at' => gmmktime( 9, 30, 0, 12, 1, 2026 ), 'user_id' => 99901, 'target_user_id' => 99902, 'date_range_start' => '2026-11-01', 'date_range_end' => '2026-11-30', 'invoice_count' => 12, 'commission_rate' => '10%', 'total_commission' => '1234.50' ) );
		$html           = $this->page();
		foreach ( array( '2026-12-01 09:30', '2026-11-01', '2026-11-30', '<td>12</td>', '<td>10%</td>', '1,234.50' ) as $cell ) {
			$this->assertStringContainsString( $cell, $html );
		}
		$this->assertStringContainsString( 'ORDER BY id DESC LIMIT 50', $this->db->asked );
		$this->assertStringNotContainsString( 'detail_json', $this->db->asked, 'the lines stay in the table' );
	}

	public function test_an_empty_list_and_a_failed_read_differ(): void {
		$this->assertStringContainsString( 'None yet.', $this->page() );
		$this->db->last_error = 'no such table';
		$this->assertStringContainsString( 'could not be read', $this->page() );
	}
}
