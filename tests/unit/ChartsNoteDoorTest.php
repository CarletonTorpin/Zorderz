<?php
/**
 * Notes' door to the hub's note reader (ZCH_Notes, the filter zdz_charts_note_read): what is sent, what comes back, and
 * the two kinds of "no answer".
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsNoteDoorTest extends TestCase {

	const NOTE     = array( 'text' => 'Bring the blue folder', 'origin' => 'project', 'on_job' => true, 'install_day' => '2026-12-02', 'when_now' => 'none', 'written' => '2026-11-24 09:15' );
	const NOT_SENT = array( 'sent' => false );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;

	protected function setUp(): void { $this->hub( array( 'when' => 'install_day', 'date' => '', 'for_crew' => true ) ); }
	protected function tearDown(): void { zdz_test_doors_stop(); }

	/** A hub that reads notes and answers every one of them with $data (or refuses with a code). */
	private function hub( $data ): void {
		$this->hub = new ZDZ_Test_Doors_Hub( is_string( $data ) && '' !== $data ? zdz_test_doors_error( $data ) : array( 'ok' => true, 'data' => $data ), array( 'notes' => array( 'mode' => 'on' ) ) );
		zdz_test_doors_start( $this->hub );
	}
	private function read( $note = self::NOTE, int $uid = 1 ) { return ZCH_Notes::read( null, $uid, $note ); }

	public function test_the_note_and_nothing_about_its_writer_or_its_job_is_sent(): void {
		$this->assertSame( array( 'when' => 'install_day', 'date' => '', 'for_crew' => true ), $this->read( self::NOTE + array( 'author' => 'Jordan', 'project_id' => '01J8ZQ4T7M0000000000000001', 'share' => 'me' ) ) );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 'note_read', 'wp_1', wp_date( 'Y-m-d' ) ), array( $call['op'], $call['user'], $call['today'] ) );
		$this->assertSame( array( 'note', 'access' ), array_keys( $call['body'] ) );
		$this->assertSame( self::NOTE, $call['body']['note'] );
		$this->assertSame( ZCH_Notes::block(), $call['body']['access'] );
		$this->assertStringNotContainsString( 'folder', zdz_test_doors_audit(), 'the audit line holds no note' );
		$this->assertStringContainsString( 'note_read', zdz_test_doors_audit() );
	}

	public function test_what_is_not_a_note_is_never_sent(): void {
		foreach ( array( array( 'text' => '   ' ) + self::NOTE, array( 'text' => "\u{00A0}\u{3000}\u{2028} \u{85}" ) + self::NOTE, array( 'text' => str_repeat( 'é', 1001 ) ) + self::NOTE, 'a note', array( 'origin' => 'home' ) ) as $bad ) {
			$this->assertNull( $this->read( $bad ) );
		}
		$this->assertNull( $this->read( self::NOTE, 0 ), 'nobody\'s note' );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->read( array( 'text' => str_repeat( 'é', 1000 ) ) + self::NOTE );
		$this->assertCount( 1, $this->hub->calls, '1000 characters, not bytes' );
	}

	public function test_unknown_values_are_made_plain(): void {
		$this->read( array( 'text' => "\u{00A0}Order hooks\u{3000}", 'origin' => 'elsewhere', 'when_now' => 'always', 'written' => 'yesterday', 'install_day' => '2026-02-30' ) + self::NOTE );
		$this->assertSame( array( 'text' => 'Order hooks', 'origin' => 'home', 'on_job' => true, 'install_day' => '', 'when_now' => 'none', 'written' => '' ), $this->hub->calls[0]['body']['note'] );
		$this->read( array( 'on_job' => 1 ) + self::NOTE );
		$this->assertFalse( $this->hub->calls[1]['body']['note']['on_job'], 'only exactly true is on a job' );
		$this->assertSame( '', $this->hub->calls[1]['body']['note']['install_day'], '... and off a job there is no job day' );
	}

	public function test_the_answer_is_held_to_its_shape(): void {
		$none = array( 'when' => 'none', 'date' => '', 'for_crew' => false );
		foreach ( array(
			array( array( 'when' => 'date', 'date' => '2026-11-30', 'for_crew' => false ), array( 'when' => 'date', 'date' => '2026-11-30', 'for_crew' => false ) ),
			array( array( 'when' => 'date', 'date' => '2026-02-30' ), $none ),
			array( array( 'when' => 'date', 'date' => 'soon' ), $none ),
			array( array( 'when' => 'install_day', 'date' => '2026-11-30' ), array( 'when' => 'install_day', 'date' => '', 'for_crew' => false ) ),
			array( array( 'when' => 'tomorrow', 'for_crew' => 'yes' ), $none ),
		) as list( $said, $want ) ) {
			$this->hub( $said );
			$this->assertSame( $want, $this->read() );
		}
		$this->hub( array( 'when' => 'next_visit', 'date' => '', 'for_crew' => true ) );
		$this->assertSame( $none, $this->read( array( 'on_job' => false ) + self::NOTE ), 'off a job: no job time and no crew' );
		$this->hub( '' );
		$this->assertNull( $this->read(), 'not an answer at all: a try' );
	}

	public function test_a_hub_that_cannot_answer_costs_the_note_nothing(): void {
		$this->hub( 'hub_unavailable' );
		$this->assertSame( self::NOT_SENT, $this->read() );
		$n = $this->hub->spoken();
		$this->assertSame( self::NOT_SENT, $this->read(), 'within five minutes it is not asked again' );
		$this->assertSame( $n, $this->hub->spoken() );
		$GLOBALS['zdz_test_options']['zch_notes_fail'] = time() - 301;
		$this->read();
		$this->assertGreaterThan( $n, $this->hub->spoken() );

		foreach ( array( 'bad_request', 'forbidden', 'notes_off' ) as $code ) {
			$this->hub( $code );
			$this->assertSame( self::NOT_SENT, $this->read() );
			$GLOBALS['zdz_test_options']['zch_notes_off'] = time() - 3500;
			$n = $this->hub->spoken();
			$this->assertSame( self::NOT_SENT, $this->read(), $code . ': an hour\'s rest' );
			$this->assertSame( $n, $this->hub->spoken() );
		}
		foreach ( array( 'notes_busy', 'rate_limited' ) as $code ) {
			$this->hub( $code );
			$this->assertSame( self::NOT_SENT, $this->read() );
			$this->assertSame( array( 'zch_notes_ready' ), array_keys( $GLOBALS['zdz_test_options'] ), $code . ': nobody rests' );
		}
		foreach ( array( 'notes_model', 'note_too_long', 'note_bad' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->read(), $code . ': the hub had the note and could not answer: a try' );
			$this->assertSame( array( 'zch_notes_ready' ), array_keys( $GLOBALS['zdz_test_options'] ) );
		}
		zdz_test_doors_start( false );
		$this->assertSame( self::NOT_SENT, $this->read(), 'no hub connected here' );
	}

	public function test_a_hub_without_a_note_reader_is_never_sent_a_note(): void {
		$this->hub->health = array( 'ok' => true, 'data' => array( 'notes' => array( 'mode' => 'off' ) ) );
		$this->assertSame( self::NOT_SENT, $this->read() );
		$this->assertCount( 0, $this->hub->calls );
	}

	public function test_an_account_in_privacy_view(): void {
		$this->assertNull( $this->read( self::NOTE, 3 ), 'its own note is never read' );
		$GLOBALS['zdz_test_current_user'] = 3;
		$this->assertSame( self::NOT_SENT, $this->read( self::NOTE, 1 ), 'somebody else\'s, while it is signed in, waits' );
		$this->assertNull( $this->read( self::NOTE, 3 ) );
		$this->assertSame( 0, $this->hub->spoken() );
	}

	public function test_an_earlier_answer_stands(): void {
		$this->assertSame( array( 'when' => 'none' ), ZCH_Notes::read( array( 'when' => 'none' ), 1, self::NOTE ) );
		$this->assertSame( 0, $this->hub->spoken() );
	}
}
