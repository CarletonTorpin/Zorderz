<?php
/**
 * "Send this one": an administrator sends one waiting document now, whether or not the line is on. The same steps and the
 * same guards as a run, and an answer in words.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupSendOneTest extends DeskCatchupCase {

	protected function setUp(): void {
		parent::setUp();
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::OPTION ] = 'off';
	}

	private function assertAnswer( bool $ok, string $code, array $r ): void {
		$this->assertSame( array( $ok, $code ), array( $r['ok'], $r['code'] ), (string) json_encode( $r ) );
		$this->assertNotSame( '', $r['note'] );
		$this->assertNull( DeskLine::option( ZEST_Desk_Catchup::LOCK ), 'its lock is given back' );
	}

	public function test_only_that_one_goes_though_the_line_is_off(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGA' );
		$b = DeskLine::doc( 'DESK-E-0304-SNGB' );
		$r = ZEST_Desk_Catchup::send_one( $b );
		$this->assertAnswer( true, 'done', $r );
		$this->assertSame( array( 'DESK-E-0304-SNGB', '9000' ), array( $r['number'], $r['fb_number'] ) );
		$this->assertStringContainsString( '#9000', $r['note'] );
		$this->assertDone( $b );
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $a ), DeskLine::row( $a )['fb_tries'] ) );
		$this->assertFalse( ZEST_Desk_Catchup::on(), 'and the line stays off' );
	}

	public function test_an_invoice_goes_with_its_payments_and_its_mark(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-SNGC' );
		$p = DeskLine::pay( $i, 25000 );
		$r = ZEST_Desk_Catchup::send_one( $i );
		$this->assertAnswer( true, 'done', $r );
		$this->assertDone( $p );
		$this->assertStringContainsString( '1 payment recorded. Marked sent (no email).', $r['note'] );
		$this->assertCount( 1, DeskLineBooks::changed( 'invoices', 'action_mark_as_sent' ) );
	}

	/** @dataProvider not_waiting */
	public function test_what_is_not_waiting_is_not_sent( array $row ): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGD', array( 'row' => $row ) );
		$this->assertAnswer( false, 'not_waiting', ZEST_Desk_Catchup::send_one( $a ) );
		$this->assertNothingWritten();
		$this->assertSame( array(), DeskLineStore::calls( 'fb.claim' ) );
	}

	public static function not_waiting(): array {
		return array(
			'in "Check by hand": Send again first' => array( array( 'fb_state' => 'check', 'fb_checked' => 1 ) ),
			'on its way in another request'        => array( array( 'fb_state' => 'sending' ) ),
			'done'                                 => array( array( 'fb_state' => 'done', 'fb_id' => '7001' ) ),
			'voided'                               => array( array( 'status' => 'void' ) ),
		);
	}

	public function test_a_second_try_looks_its_number_up_first(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGE' );
		$this->create_fails( 'estimates', 'after', DeskLineBooks::curl( 28 ) );
		$this->assertAnswer( false, 'unknown', ZEST_Desk_Catchup::send_one( $a ) );
		$this->all_well();
		DeskLine::again( $a );
		$r = ZEST_Desk_Catchup::send_one( $a );
		$this->assertAnswer( true, 'found', $r );
		$this->assertStringContainsString( 'not made twice', $r['note'] );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}

	public function test_a_billing_system_that_does_not_answer_nothing_is_claimed(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGF' );
		$this->fault( static function () {
			return true;
		}, 'before', DeskLineBooks::curl( 7 ) );
		$this->assertAnswer( false, 'billing_down', ZEST_Desk_Catchup::send_one( $a ) );
		$this->assertSame( 0, DeskLine::row( $a )['fb_tries'] );
	}

	public function test_a_store_that_does_not_answer(): void {
		$a                   = DeskLine::doc( 'DESK-E-0304-SNGG' );
		DeskLineStore::$down = true;
		$this->assertAnswer( false, 'store_unreachable', ZEST_Desk_Catchup::send_one( $a ) );
		$this->assertNothingWritten();
	}

	public function test_nobody_to_credit_is_said_before_it_is_claimed(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGH', array( 'body' => array( 'for' => array( 'uid' => 99 ) ) ) );
		$this->assertAnswer( false, 'no_salesperson', ZEST_Desk_Catchup::send_one( $a ) );
		DeskLinePeople::$list = false;
		ZEST_Desk_Catchup::flush();
		$b = DeskLine::doc( 'DESK-E-0304-SNGJ' );
		$this->assertAnswer( false, 'no_people', ZEST_Desk_Catchup::send_one( $b ) );
		$this->assertSame( array( 0, 0 ), array( DeskLine::row( $a )['fb_tries'], DeskLine::row( $b )['fb_tries'] ) );
		$this->assertNothingWritten();
	}

	/** @dataProvider unknown_ids */
	public function test_an_id_that_is_none( string $id ): void {
		$r = ZEST_Desk_Catchup::send_one( $id );
		$this->assertSame( array( false, 'not_found' ), array( $r['ok'], $r['code'] ) );
		$this->assertNothingWritten();
	}

	public static function unknown_ids(): array { return array( array( '' ), array( 'x' ), array( 'd_' . str_repeat( 'z', 20 ) ), array( "d_aaaaaaaaaaaaaaaaaaaa\n" ) ); }

	public function test_too_little_time_left_in_the_request(): void {
		$a                                 = DeskLine::doc( 'DESK-E-0304-SNGK' );
		ZEST_Desk_Catchup::$request_start = 975.0;
		$this->assertAnswer( false, 'budget', ZEST_Desk_Catchup::send_one( $a ) );
		$this->assertSame( array(), DeskLineBooks::$asked );
	}

	public function test_two_refused_alike_by_hand_are_two_answers_and_never_turn_the_line_off(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk_Catchup::OPTION ] = 'on';
		$this->create_fails( 'estimates', 'before', DeskLineBooks::refusal() );
		foreach ( array( 'M', 'N', 'P', 'Q' ) as $x ) {
			$this->assertAnswer( false, 'refused', ZEST_Desk_Catchup::send_one( DeskLine::doc( 'DESK-E-0304-SNG' . $x ) ) );
		}
		$this->assertTrue( ZEST_Desk_Catchup::on() );
		$this->assertSame( 0, (int) DeskLine::option( ZEST_Desk_Catchup::STREAK ) );
	}

	public function test_what_earlier_runs_left_comes_after_it(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGR' );
		$this->fault( static function ( $m, $p, $q, $d ) {
			return 'PUT' === $m;
		}, 'before', DeskLineBooks::curl( 7 ) );
		ZEST_Desk_Catchup::send_one( $a );
		$this->all_well();
		DeskLine::$now += 300;
		$b                    = DeskLine::doc( 'DESK-E-0304-SNGS' );
		DeskLineBooks::$asked = array();
		$this->assertAnswer( true, 'done', ZEST_Desk_Catchup::send_one( $b ) );
		$w = DeskLineBooks::sent( 'estimates' );
		$this->assertSame( array( 'POST', 'PUT', 'PUT' ), array_column( $w, 'method' ) );
		$this->assertStringEndsWith( '/5001', $w[2]['path'], 'the waiting reference of the first one, last' );
	}

	public function test_what_goes_wrong_inside_is_said_without_its_words(): void {
		$a = DeskLine::doc( 'DESK-E-0304-SNGT' );
		$this->dies_before_done();
		$r = ZEST_Desk_Catchup::send_one( $a );
		$this->assertAnswer( false, 'error', $r );
		$this->assertStringNotContainsString( 'the host ended', $r['note'] . $this->logged() );
		DeskLineStore::$before = null;
		$this->assertAnswer( false, 'not_waiting', ZEST_Desk_Catchup::send_one( $a ) );
		$this->assertCount( 1, DeskLineBooks::$estimates );
	}
}
