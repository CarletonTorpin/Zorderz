<?php
/**
 * Who may open Estimates' printable pages (/?zest_doc=, /?zest_inv=, /?zdz_docs=1), and who may set the short code that
 * says whose an estimate is:
 *
 *   - an estimate opens for the people who may open it in the app; an invoice for those of the estimate it came from;
 *   - the list of every document, and an invoice made from no estimate, for the admin tier only;
 *   - nothing for the shared device, nothing signed out; each page asks before it draws;
 *   - nobody types a short code into their own profile.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/estimate-stubs.php';

final class EstimatePrintPagesTest extends TestCase {

	const ALEX   = 61; // sales, AA: made estimate 7
	const JORDAN = 62; // sales, JJ
	const RILEY  = 64; // the shared device
	const CASEY  = 65; // owner (admin tier)

	protected function setUp(): void {
		$GLOBALS['zdz_test_user_roles']   = array( self::ALEX => array( 'zdz_sales' ), self::JORDAN => array( 'zdz_sales' ), self::RILEY => array( 'zdz_general' ), self::CASEY => array( 'zdz_owner' ) );
		$GLOBALS['zdz_test_user_meta']    = array( self::ALEX => array( 'zdz_user_initials' => 'AA' ), self::JORDAN => array( 'zdz_user_initials' => 'JJ' ) );
		$GLOBALS['zdz_test_users']        = array();
		$GLOBALS['zdz_test_options']      = array();
		$GLOBALS['zdz_test_filters']      = array();
		$GLOBALS['zdz_test_user_caps']    = array();
		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		foreach ( $GLOBALS['zdz_test_user_roles'] as $id => $r ) {
			$GLOBALS['zdz_test_users'][] = (object) array( 'ID' => $id, 'roles' => $r, 'display_name' => 'Person ' . $id );
		}
		$GLOBALS['wpdb'] = new class() {
			public $prefix     = 'wp_';
			public $last_error = '';
			public function prepare( $sql, ...$args ) { return ( new ZDZ_Test_Est_DB() )->prepare( $sql, ...$args ); }
			public function get_results( $sql, $output = null ) { return array(); }
			public function get_row( $sql, $output = null, $y = 0 ) {
				$row = array( 'id' => 7, 'created_by' => 61, 'salesperson' => 'AA', 'notes' => '', 'items_json' => '[]', 'billing_doc_num' => '1001', 'billing_doc_id' => '' );
				return preg_match( '/zest_estimates WHERE id = 7\b/', (string) $sql ) ? $row : null;
			}
			public function get_var( $sql = null, $x = 0, $y = 0 ) {
				return preg_match( '/source_estimate_id FROM \S*zest_invoices WHERE id = 3\b/', (string) $sql ) ? '7' : '0';   // 3 came from estimate 7, 4 from none
			}
		};
		ZEST_Salesperson::flush();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_user_meta'], $GLOBALS['zdz_test_users'], $GLOBALS['zdz_test_options'],
			$GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_caps'], $GLOBALS['zdz_test_current_user'], $GLOBALS['wpdb'] );
		$_POST = array();
		ZEST_Salesperson::flush();
	}

	public static function pages(): array {
		return array(   // page, id, who made it, a colleague, the shared device, the owner, nobody
			'an estimate'              => array( 'estimate', 7, true, false, false, true ),
			'an estimate that is not'  => array( 'estimate', 8, false, false, false, true ),
			'an invoice made from it'  => array( 'invoice', 3, true, false, false, true ),
			'an invoice of no estimate' => array( 'invoice', 4, false, false, false, true ),
			'the list of all'          => array( 'all', 0, false, false, false, true ),
			'anything else'            => array( 'stock', 7, false, false, false, true ),
		);
	}

	/** @dataProvider pages */
	public function test_who_may_open_it( string $what, int $id, bool $maker, bool $colleague, bool $device, bool $owner ): void {
		$this->assertSame(
			array( $maker, $colleague, $device, $owner, false ),
			array_map( static function ( $uid ) use ( $what, $id ) { return ZEST_Access::may_print( $what, $id, $uid ); }, array( self::ALEX, self::JORDAN, self::RILEY, self::CASEY, 0 ) )
		);
	}

	public function test_each_page_asks_before_it_draws(): void {
		$app = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/app.php' );
		foreach ( array( "'estimate', \$id" => 'render_estimate(', "'invoice', \$id" => 'render_invoice(', "'all', 0" => 'render_console(' ) as $ask => $draw ) {
			$at = strpos( $app, 'ZEST_Access::may_print( ' . $ask );
			$this->assertNotFalse( $at, $ask );
			$this->assertSame( 1, substr_count( $app, 'ZEST_Doc_Renderer::' . $draw ), $draw );
			$this->assertGreaterThan( $at, strpos( $app, 'ZEST_Doc_Renderer::' . $draw ), $draw );
		}
	}

	public function test_nobody_types_a_short_code_into_their_own_profile(): void {
		if ( ! class_exists( 'ZEST_Admin' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-admin.php';
		}
		$_POST = array( 'zdz_user_initials' => 'jj', 'zdz_user_parenthetical' => 'Alex E.' );
		$GLOBALS['zdz_test_user_caps'] = array( self::ALEX => array( 'edit_user' ), self::CASEY => array( 'edit_user', 'edit_users' ) );
		ZEST_Admin::save_profile_fields( self::ALEX );
		$this->assertSame( 'AA', get_user_meta( self::ALEX, 'zdz_user_initials', true ), 'the code stays' );
		$this->assertSame( 'Alex E.', get_user_meta( self::ALEX, 'zdz_user_parenthetical', true ), 'how it prints is their own' );
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		ZEST_Admin::save_profile_fields( self::ALEX );
		$this->assertSame( 'JJ', get_user_meta( self::ALEX, 'zdz_user_initials', true ), 'an administrator sets it' );
	}

	/** What is printed after one's own code may be anything but another person's: an estimate is read as theirs as well. */
	public function test_nobody_puts_a_colleague_beside_their_own_code(): void {
		if ( ! class_exists( 'ZEST_Admin' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-admin.php';
		}
		$GLOBALS['zdz_test_user_caps'] = array( self::ALEX => array( 'edit_user' ), self::CASEY => array( 'edit_user', 'edit_users' ) );
		foreach ( array( 'Alex E.' => true, '(with Jordan)' => true, '' => true, '& ZQ' => true, '& JJ' => false, '/ jj' => false, '+JJ (Alex)' => false, '(JJ)' => true ) as $prints => $kept ) {
			update_user_meta( self::ALEX, 'zdz_user_parenthetical', 'as before' );
			$_POST = array( 'zdz_user_parenthetical' => $prints );
			ZEST_Admin::save_profile_fields( self::ALEX );
			$this->assertSame( $kept ? $prints : 'as before', get_user_meta( self::ALEX, 'zdz_user_parenthetical', true ), $prints );
		}
		$_POST = array( 'zdz_user_parenthetical' => '& JJ' );
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		ZEST_Admin::save_profile_fields( self::ALEX );
		$this->assertSame( '& JJ', get_user_meta( self::ALEX, 'zdz_user_parenthetical', true ), 'an administrator can' );
	}
}
