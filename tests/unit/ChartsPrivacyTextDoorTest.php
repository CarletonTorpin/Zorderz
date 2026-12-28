<?php
/**
 * Privacy View's door to the hub's second reader (ZCH_PV, the filter zdz_charts_pv_scrub): only places come back, an answer
 * with one bad place is no answer, and every reason the texts were not looked through.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsPrivacyTextDoorTest extends TestCase {

	const TEXT   = '1 tall shelf for jcasey at 1001 sample, call 555-0100';
	const CLEAN  = '6 square trays 12 x 24, white';
	const PLACES = array( array( array( 17, 23, 'name' ), array( 27, 38, 'street' ), array( 45, 53, 'phone' ) ), array() );

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;

	protected function setUp(): void { $this->hub( array( 'places' => self::PLACES ) ); }
	protected function tearDown(): void { zdz_test_doors_stop(); }

	private function hub( $data ): void {
		$this->hub = new ZDZ_Test_Doors_Hub( is_string( $data ) && '' !== $data ? zdz_test_doors_error( $data ) : array( 'ok' => true, 'data' => $data ), array( 'pv_scrub' => array( 'mode' => 'on', 'model' => 'local-model' ) ) );
		zdz_test_doors_start( $this->hub );
	}
	private function look( $texts, $seconds = 15, int $uid = 3 ) { return ZCH_PV::scrub( null, $uid, $texts, $seconds ); }
	private function why( string $why ): array { return array( 'sent' => false, 'why' => $why ); }

	public function test_the_texts_are_sent_and_places_come_back(): void {
		$this->assertSame( self::PLACES, $this->look( array( self::TEXT, self::CLEAN ) ) );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 'pv_scrub', 'wp_3', 15 ), array( $call['op'], $call['user'], $call['timeout'] ) );
		$this->assertSame( array( 'texts', 'seconds', 'access' ), array_keys( $call['body'] ) );
		$this->assertSame( array( self::TEXT, self::CLEAN ), $call['body']['texts'] );
		$this->assertEquals( 13, $call['body']['seconds'] );
		$this->assertSame( ZCH_PV::block(), $call['body']['access'] );
		$this->assertStringNotContainsString( 'jcasey', zdz_test_doors_audit() );
		$this->look( array( self::TEXT, self::CLEAN ) );
		$this->assertCount( 1, $this->hub->asked, 'one health call for the two' );
	}

	public function test_places_that_overlap_or_touch_are_one(): void {
		foreach ( array(
			'overlapping'               => array( array( array( 4, 9, 'street' ), array( 1, 5, 'name' ) ), array( array( 1, 9, 'name' ) ) ),
			'one inside the other'      => array( array( array( 5, 16, 'name' ), array( 7, 10, 'phone' ) ), array( array( 5, 16, 'name' ) ) ),
			'touching'                  => array( array( array( 5, 8, 'name' ), array( 8, 12, 'code' ) ), array( array( 5, 12, 'name' ) ) ),
			'apart, in order'           => array( array( array( 20, 24, 'phone' ), array( 2, 6, 'name' ) ), array( array( 2, 6, 'name' ), array( 20, 24, 'phone' ) ) ),
			'the whole text among them' => array( array( array( 0, 5, 'name' ), array( 3, 9, 'all' ) ), array( array( 0, 9, 'all' ) ) ),
		) as $what => $case ) {
			$this->hub( array( 'places' => array( $case[0] ) ) );
			$this->assertSame( array( $case[1] ), $this->look( array( self::TEXT ) ), $what );
		}
		// Counted in characters, not bytes: the end of a text with accents is inside it, one further is not.
		$this->hub( array( 'places' => array( array( array( 6, 12, 'name' ) ) ) ) );
		$this->assertSame( array( array( array( 6, 12, 'name' ) ) ), $this->look( array( 'ñandú jcaséy' ) ) );
		$this->hub( array( 'places' => array( array( array( 6, 13, 'name' ) ) ) ) );
		$this->assertNull( $this->look( array( 'ñandú jcaséy' ) ) );
	}

	public function test_one_place_that_is_not_one_spoils_the_whole_answer(): void {
		$good = array( 17, 23, 'name' );
		foreach ( array(
			array( array( -1, 3, 'name' ), $good ), array( array( 5, 5, 'name' ), $good ), array( array( 0, 999, 'name' ), $good ), array( array( 0, 3, 'town' ), $good ),
			array( array( '0', 3, 'name' ), $good ), array( array( 0, 3 ), $good ), array( 'x', $good ), array( array( 17, 23, 'name', 0.9 ) ), array( array( 17.0, 23.0, 'name' ) ), null, 'x',
		) as $places ) {
			$this->hub( array( 'places' => array( $places, array() ) ) );
			$this->assertNull( $this->look( array( self::TEXT, self::CLEAN ) ), 'dropping it would read as "nothing found there"' );
		}
		foreach ( array( array( 'places' => array( array() ) ), array( 'x' => 1 ), '' ) as $d ) {
			$this->hub( $d );
			$this->assertNull( $this->look( array( self::TEXT, self::CLEAN ) ) );
		}
	}

	public function test_what_is_never_sent_and_why(): void {
		foreach ( array( array(), array( 1, 2 ), 'x' ) as $bad ) {
			$this->assertNull( $this->look( $bad ) );
		}
		$this->assertNull( $this->look( array( self::TEXT ), 15, 0 ) );
		$this->assertSame( $this->why( 'too_big' ), $this->look( array( str_repeat( 'x', 2001 ) ) ) );
		$this->assertSame( $this->why( 'too_big' ), $this->look( array_fill( 0, 6, str_repeat( 'x', 1800 ) ) ), 'too much in all' );
		$this->assertSame( $this->why( 'too_big' ), $this->look( array_fill( 0, 41, 'x' ) ), 'too many' );
		$this->assertSame( $this->why( 'too_big' ), $this->look( array_fill( 0, 4, str_repeat( "\x01", 1900 ) ) ), 'too much once escaped' );
		$this->assertSame( $this->why( 'bad' ), $this->look( array( "not \xff\xfe text" ) ) );
		$this->assertSame( $this->why( 'time' ), $this->look( array( self::TEXT ), 3 ) );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->assertSame( array(), $GLOBALS['zdz_test_options'], 'nobody rests for a text that could not be sent' );
		zdz_test_doors_start( false );
		$this->assertSame( $this->why( 'setup' ), $this->look( array( self::TEXT ) ) );
		$this->assertSame( 'theirs', ZCH_PV::scrub( 'theirs', 3, array( self::TEXT ), 15 ) );
	}

	public function test_why_the_hub_did_not_look(): void {
		foreach ( array( array( 'ok' => true, 'data' => array( 'hub_version' => '9.9.9' ) ), array( 'ok' => true, 'data' => array( 'pv_scrub' => array( 'mode' => 'off' ) ) ), zdz_test_doors_error( 'forbidden' ) ) as $health ) {
			$this->hub( array( 'places' => self::PLACES ) );
			$this->hub->health = $health;
			$this->assertSame( $this->why( 'old' ), $this->look( array( self::TEXT ) ) );
			$this->assertSame( $this->why( 'old' ), $this->look( array( self::TEXT ) ) );
			$this->assertSame( array( 1, 0 ), array( count( $this->hub->asked ), count( $this->hub->calls ) ), 'no text sent, an hour\'s rest' );
		}
		$this->hub( 'hub_unavailable' );
		$this->assertSame( $this->why( 'asleep' ), $this->look( array( self::TEXT ) ) );
		$n = $this->hub->spoken();
		$this->assertSame( $this->why( 'asleep' ), $this->look( array( self::TEXT ) ) );
		$this->assertSame( $n, $this->hub->spoken() );
		$this->hub( 'hub_unavailable' );
		$this->hub->last_ms = 14500;
		$this->assertSame( $this->why( 'time' ), $this->look( array( self::TEXT ) ), 'slow, not asleep' );
		$this->assertArrayNotHasKey( 'zch_pv_fail', $GLOBALS['zdz_test_options'] );
		foreach ( array( 'pv_busy' => 'busy', 'rate_limited' => 'busy', 'pv_too_big' => 'too_big', 'pv_time' => 'time', 'pv_off' => 'old' ) as $code => $why ) {
			$this->hub( $code );
			$this->assertSame( $this->why( $why ), $this->look( array( self::TEXT ) ), $code );
		}
		foreach ( array( 'pv_bad', 'pv_model', 'internal' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->look( array( self::TEXT ) ), $code );
		}
	}
}
