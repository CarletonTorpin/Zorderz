<?php
/**
 * The survey figures for any days: which days are taken, who is told whose review it is, and when the chat hands them to
 * the model. (The statements run in tests/integration/StatementsChatTest.php.)
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ledger-test-doubles.php';
require_once __DIR__ . '/surveys-test-doubles.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/surveys/includes/class-zsv-counts.php';
require_once ZANA_DIR . 'includes/class-zana-survey-block.php';

final class SurveysCountsAnyDaysTest extends TestCase {

	protected function setUp(): void {
		ZSV_Counts::$now                  = gmmktime( 12, 0, 0, 6, 15, 2026 );
		ZANA_Ledger_Periods::$now         = gmmktime( 12, 0, 0, 6, 15, 2026 );
		ZANA_Ledger_Periods::$tz          = new DateTimeZone( 'UTC' );
		$GLOBALS['zdz_test_current_user'] = 7;
	}

	protected function tearDown(): void {
		ZSV_Counts::$now            = null;
		ZANA_Survey_Block::$invoke  = null;
		unset( $GLOBALS['zdz_test_current_user'] );
	}

	public function test_the_days_taken(): void {
		$w = ZSV_Counts::days_window( '2026-05-01', '2026-05-31' );
		$this->assertSame( array( '2026-05-01 00:00:00', '2026-06-01 00:00:00', '' ), array( $w['from_local'], $w['to_local'], $w['month'] ) );
		$this->assertSame( '2026-06-15', ZSV_Counts::days_window( '2026-06-01', '' )['to'], 'to today' );
		$this->assertSame( '2026-06-15', ZSV_Counts::days_window( '2026-06-01', '2026-12-31' )['to'], 'never a day still to come' );
		$this->assertSame( array( '2026-05-02', '2026-05-02' ), array( ZSV_Counts::days_window( '', '2026-05-02' )['from'], ZSV_Counts::days_window( '', '2026-05-02' )['to'] ) );
		foreach ( array( array( '2026-05-31', '2026-05-01' ), array( '2026-02-30', '2026-03-01' ), array( 'yesterday', '' ), array( '2026-07-01', '2026-07-02' ), array( "2026-05-01\n", '' ) ) as $bad ) {
			$this->assertArrayHasKey( 'error', ZSV_Counts::days_window( $bad[0], $bad[1] ), json_encode( $bad ) );
		}
	}

	/** @dataProvider questions */
	public function test_which_questions_get_them( string $q, ?bool $reviews ): void {
		$a = ZANA_Survey_Block::asked( $q );
		$this->assertSame( $reviews, null === $a ? null : $a['reviews'], $q );
	}

	public static function questions(): array {
		$out = array();
		foreach ( array(
			array( 'How did the satisfaction surveys go in May?', false ),
			array( 'What do our latest Google reviews say?', true ),
			array( 'How many reviews did we get this month?', false ),
			array( 'Show me the last customer reviews', true ),
			array( 'Please review my email to Alex', null ),
			array( 'Leave Alex Example out of the surveys', null ),
			array( 'send a survey to Alex', null ),
			array( 'How many jobs did we sell in May?', null ),
		) as $r ) {
			$out[ $r[0] ] = $r;
		}
		return $out;
	}

	public function test_the_model_gets_them_for_the_dates_named(): void {
		$seen = array();
		ZANA_Survey_Block::$invoke = function ( $args ) use ( &$seen ) {
			$seen[] = $args;
			return array( 'success' => true, 'message' => 'Counts for ' . ( $args['from'] ?? 'this month' ) );
		};
		$d = ZANA_Survey_Block::data_context( array( 'text' => 'Before.' ), 'What do our Google reviews from May say?', 7 );
		$this->assertSame( array( array( 'from' => '2026-05-01', 'to' => '2026-05-31', 'reviews' => 5 ) ), $seen );
		$this->assertStringContainsString( 'Counts for 2026-05-01', $d['text'] );
		$this->assertStringContainsString( 'never give an average rating', $d['text'] );
		$seen = array();
		ZANA_Survey_Block::data_context( array(), 'How are the surveys going?', 7 );
		$this->assertSame( array( array() ), $seen, 'none named: this month' );
		ZANA_Survey_Block::$invoke = function () { return array( 'success' => false, 'denied' => true, 'message' => 'No.' ); };
		$this->assertArrayNotHasKey( 'text', ZANA_Survey_Block::data_context( array(), 'How are the surveys going?', 7 ) );
		$this->assertArrayNotHasKey( 'text', ZANA_Survey_Block::data_context( array(), 'How are the surveys going?', 8 ), 'nobody but the person signed in' );
	}
}
