<?php
/**
 * While Estimates counts on the Document desk (ZEST_Away is on), a document or a payment whose answer was lost is looked for
 * again by the line itself, and only then sent: once each, and nobody has to press anything. With it off, a person does.
 *
 * Each test is a process of its own: ZEST_Away is not there in the other tests of the line.
 *
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/desk-catchup-case.php';

final class DeskCatchupLooksAgainTest extends DeskCatchupCase {

	protected function setUp(): void {
		parent::setUp();
		$dir = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/';
		foreach ( array( 'class-zest-away', 'class-zest-later', 'class-zest-away-client' ) as $f ) {
			require_once $dir . $f . '.php';
		}
		require_once __DIR__ . '/support/prep-internal-doubles.php';   // transients that can be taken away
		update_option( 'zest_away_mode', 'on' );
	}

	/** @dataProvider lost */
	public function test_a_payment_is_looked_for_again_and_recorded_once( string $when, int $found ): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYA' );
		DeskLine::run();
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'payments', $when, DeskLineBooks::curl( 28 ) );
		DeskLine::later();
		$this->assertSame( array( 'waiting', 'unsure' ), array( DeskLine::state( $p ), DeskLine::code( $p ) ), DeskLine::note( $p ) );
		$this->assertTrue( ZEST_Desk_Catchup::is_unsure( $p ), 'until it is known, nobody takes it back' );
		$this->all_well();
		DeskLine::later( 60 );
		$this->assertSame( 'waiting', DeskLine::state( $p ), 'not at once: an answer may be slow to show there' );
		$r = DeskLine::later( 600 );
		$this->assertDone( $p );
		$this->assertSame( $found, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::$payments, 'recorded once' );
		$this->assertFalse( ZEST_Desk_Catchup::is_unsure( $p ) );
	}

	public static function lost(): array {
		return array( 'it was recorded' => array( 'after', 1 ), 'it was not' => array( 'before', 0 ) );
	}

	/** @dataProvider lost */
	public function test_a_document_typed_on_the_desk_too( string $when, int $found ): void {
		$d = DeskLine::invoice( 'DESK-I-0304-PAYB' );
		$this->create_fails( 'invoices', $when, DeskLineBooks::curl( 28 ) );
		DeskLine::run();
		$this->assertSame( array( 'waiting', 'unsure' ), array( DeskLine::state( $d ), DeskLine::code( $d ) ), DeskLine::note( $d ) );
		$this->all_well();
		$r = DeskLine::later( 700 );
		$this->assertDone( $d );
		$this->assertSame( $found, $r['found'] );
		$this->assertCount( 1, DeskLineBooks::$invoices, 'made once' );
	}

	public function test_after_six_unclear_answers_a_person_looks(): void {
		$i = DeskLine::invoice( 'DESK-I-0304-PAYC' );
		DeskLine::run();
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'payments', 'before', DeskLineBooks::curl( 28 ) );
		for ( $n = 0; $n < 6; $n++ ) {
			DeskLine::later( 700 );
			$this->assertSame( 'waiting', DeskLine::state( $p ), 'try ' . ( $n + 1 ) );
		}
		DeskLine::later( 700 );
		$this->assertChecked( $p, 'unknown' );
	}

	public function test_with_it_off_a_person_looks_at_once(): void {
		update_option( 'zest_away_mode', 'off' );
		$i = DeskLine::invoice( 'DESK-I-0304-PAYD' );
		DeskLine::run();
		$p = DeskLine::pay( $i, 5000 );
		$this->create_fails( 'payments', 'after', DeskLineBooks::curl( 28 ) );
		DeskLine::later();
		$this->assertChecked( $p, 'unknown' );
	}

	public function test_after_an_outage_it_must_answer_about_documents_too(): void {
		update_option( 'zest_away_since', 1767600000 );
		$d = DeskLine::invoice( 'DESK-I-0304-PAYE' );
		$this->fault( static function ( $m, $path ) { return 'GET' === $m && false !== strpos( $path, '/estimates' ); }, 'before', DeskLineBooks::answered( 503, '' ) );
		$this->assertSame( 'billing_down', DeskLine::run()['why'], 'half back is not back: nothing is taken off the line' );
		$this->assertSame( array( 'waiting', 0 ), array( DeskLine::state( $d ), DeskLine::row( $d )['fb_tries'] ) );
		$this->all_well();
		DeskLine::later();
		$this->assertDone( $d );
		$this->assertFalse( get_option( 'zest_away_since' ), 'and that it is back is noted' );
	}
}
