<?php
/**
 * The questions a person is offered while an answer is written (ZANA_Waiting): figures of the business only to somebody who may
 * read them, and what a business adds by its filter, cleaned.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/analytics/includes/class-zana-waiting.php';

final class ChatWaitingTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['zdz_test_filters']  = array();
		ZANA_Ledger_Access::$context = function ( int $uid ) { return 1 === $uid ? array( 'tier' => 'admin', 'revenue' => true, 'others' => true ) : ( 3 === $uid ? array( 'tier' => 'staff', 'own' => true, 'codes' => array( 'AB' ) ) : array( 'tier' => 'staff' ) ); };
	}

	protected function tearDown(): void {
		ZANA_Ledger_Access::$context = null;
		unset( $GLOBALS['zdz_test_filters'] );
	}

	private static function all( int $uid ): string {
		return implode( "\n", array_merge( array(), ...array_column( ZANA_Waiting::for_user( $uid ), 'ask' ) ) );
	}

	public function test_company_figures_are_offered_to_those_who_may_read_them(): void {
		$this->assertStringContainsString( 'biggest customers', self::all( 1 ) );
		foreach ( array( ' our ', 'each salesperson', 'unpaid', 'commission', 'my estimates' ) as $never ) {
			$this->assertStringNotContainsString( $never, self::all( 2 ), $never );
		}
		$this->assertStringContainsString( 'my schedule', self::all( 2 ) );
		$this->assertStringContainsString( 'my commission', self::all( 3 ), 'somebody who sells' );
		$this->assertStringNotContainsString( ' our ', self::all( 3 ) );
		$this->assertSame( array(), ZANA_Waiting::for_user( 0 ) );
		foreach ( ZANA_Waiting::for_user( 1 ) as $s ) {
			$this->assertSame( $s['words'], array_map( 'trim', $s['words'] ) );
			$this->assertNotContains( '', $s['words'] );
		}
	}

	public function test_a_business_adds_a_subject(): void {
		$GLOBALS['zdz_test_filters']['zana_waiting_questions'] = function ( $rows ) {
			return array( array( 'words' => array( ' Lamps ', 'lamps', array() ), 'ask' => array( "How many  lamps\ndid we sell?" ) ), array( 'words' => array( 'x' ) ), 'nonsense' );
		};
		$this->assertSame( array( array( 'words' => array( 'lamps' ), 'ask' => array( 'How many lamps did we sell?' ) ) ), ZANA_Waiting::for_user( 1 ) );
	}
}
