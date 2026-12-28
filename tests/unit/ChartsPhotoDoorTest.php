<?php
/**
 * Prep's door to the hub's photo reader (ZCH_Photos, the filter zdz_charts_photo_read): what is sent, that numbers and set
 * choices are all that comes back, and the reasons a photo was not read.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/charts-doors-doubles.php';

final class ChartsPhotoDoorTest extends TestCase {

	const ROWS = array(
		'kind'             => 'order',
		'names_a_customer' => true,
		'rows'             => array(
			array( 'area' => 'north wall', 'qty' => 10, 'width' => 10, 'height' => 20, 'cut_mark' => true, 'uncertain' => false, 'read_as' => 'x', 'area_text' => '' ),
			array( 'area' => 'storeroom', 'qty' => 2, 'width' => 30, 'height' => null, 'cut_mark' => 'yes', 'uncertain' => false, 'read_as' => 'for Mr Casey', 'area_text' => 'the Casey house' ),
		),
		'notes'            => array( array( 'text' => '1 shelf for Casey at 111 Sample Street, call 555-0100', 'asks_for_a_piece' => true, 'qty' => 1 ), array( 'text' => 'Casey 555-0100', 'asks_for_a_piece' => false ) ),
		'label_seen'       => 'CASEY',
		'transcription'    => 'CASEY 555-0100',
	);

	/** @var ZDZ_Test_Doors_Hub */
	private $hub;
	private $jpeg;

	protected function setUp(): void {
		$this->jpeg = 'data:image/jpeg;base64,' . base64_encode( "\xff\xd8\xff\xe0" . str_repeat( "\0", 200 ) );
		$this->hub( self::ROWS );
	}
	protected function tearDown(): void { zdz_test_doors_stop(); }

	private function hub( $data ): void {
		$this->hub = new ZDZ_Test_Doors_Hub( is_string( $data ) && '' !== $data ? zdz_test_doors_error( $data ) : array( 'ok' => true, 'data' => $data ), array( 'photos' => array( 'mode' => 'on', 'model' => 'local-model' ) ) );
		zdz_test_doors_start( $this->hub );
	}
	private function order( array $more = array() ): array {
		return $more + array( 'kind' => 'order', 'images' => array( $this->jpeg ), 'areas' => array( 'North  Wall', 'office', 'north wall' ), 'seconds' => 30, 'customer' => 'Casey', 'job' => 41 );
	}
	private function run_sheet( array $more = array() ): array {
		return $more + array( 'kind' => 'run', 'images' => array( $this->jpeg ), 'seconds' => 40.7, 'context' => array( 'run_height_in' => 20, 'run_length_in' => 200.5, 'hint' => 'the third part is marked', 'address' => '111 Sample Street' ) );
	}
	private function read( $req, int $uid = 1 ) { return ZCH_Photos::read( null, $uid, $req ); }
	private function why( string $why ): array { return array( 'sent' => false, 'why' => $why ); }

	public function test_an_order_is_sent_with_the_business_s_own_headings_and_nobody_s_name(): void {
		$this->read( $this->order() );
		$call = $this->hub->calls[0];
		$this->assertSame( array( 'photo_read', 'wp_1', 30 ), array( $call['op'], $call['user'], $call['timeout'] ) );
		$this->assertSame( array( 'kind', 'images', 'areas', 'seconds', 'access' ), array_keys( $call['body'] ) );
		$this->assertSame( array( 'north wall', 'office' ), $call['body']['areas'], 'lower case, spaces made one, each once' );
		$this->assertSame( array( $this->jpeg ), $call['body']['images'] );
		$this->assertEquals( 27, $call['body']['seconds'], 'the hub is told less, so its answer has time to come back' );
		$this->assertSame( ZCH_Photos::block(), $call['body']['access'] );
		$this->assertSame( 1, count( $this->hub->asked ), 'a small health call first' );
		$this->assertSame( 6, $this->hub->asked[0]['timeout'] );
		$this->assertStringNotContainsString( 'base64', zdz_test_doors_audit() );
		$this->assertStringNotContainsString( 'north wall', zdz_test_doors_audit() );
	}

	public function test_a_run_is_sent_with_its_three_facts_only(): void {
		$this->hub( array( 'transcription' => 'the Casey order', 'panels' => array(
			array( 'h' => 20, 'w' => 60, 'qty' => 1, 'label' => 'beside the Casey desk' ), array( 'h' => 20, 'w' => 40, 'qty' => 3.0, 'label' => '', 'uncertain' => true ), array( 'h' => 0, 'w' => 50 ),
			array( 'h' => null, 'w' => null, 'uncertain' => true ), array( 'h' => null, 'w' => null ), 'beside the Casey desk',
		) ) );
		$got  = $this->read( $this->run_sheet() );
		$body = $this->hub->calls[0]['body'];
		$this->assertSame( 'run', $body['kind'] );
		$this->assertSame( array( 'run_height_in' => 20.0, 'run_length_in' => 200.5, 'hint' => 'the third part is marked' ), $body['context'] );
		$this->assertArrayNotHasKey( 'areas', $body );
		$this->assertEquals( 37, $body['seconds'] );
		$this->assertSame(
			array(
				'kind'          => 'run',
				'transcription' => 'Read by the hub computer (height x length, inches): 20 x 60; 20 x 40 x3; ? x 50; ? x ?',
				'panels'        => array(
					array( 'h' => 20.0, 'w' => 60.0, 'qty' => 1, 'label' => '', 'uncertain' => false ),
					array( 'h' => 20.0, 'w' => 40.0, 'qty' => 3, 'label' => '', 'uncertain' => true ),
					array( 'h' => null, 'w' => 50.0, 'qty' => 1, 'label' => '', 'uncertain' => true ),
					array( 'h' => null, 'w' => null, 'qty' => 1, 'label' => '', 'uncertain' => true ),
				),
			),
			$got,
			'sizes and counts, a size nobody could read in its own place; the line that says them is this site\'s own'
		);
	}

	public function test_only_numbers_and_set_choices_come_back(): void {
		$r = $this->read( $this->order() );
		$this->assertSame( array( 'kind', 'names_a_customer', 'rows', 'notes' ), array_keys( $r ) );
		$this->assertTrue( $r['names_a_customer'] );
		$this->assertStringNotContainsStringIgnoringCase( 'casey', json_encode( $r ) );
		$this->assertStringNotContainsString( '0100', json_encode( $r ) );
		$this->assertStringNotContainsString( 'Sample Street', json_encode( $r ) );
		$this->assertSame( array( 'north wall', '(10) 10 x 20 with a tick', true, false ), array( $r['rows'][0]['area'], $r['rows'][0]['read_as'], $r['rows'][0]['cut_mark'], $r['rows'][0]['uncertain'] ) );
		$this->assertSame( array( 'other', '(2) 30 x ?', false, true ), array( $r['rows'][1]['area'], $r['rows'][1]['read_as'], $r['rows'][1]['cut_mark'], $r['rows'][1]['uncertain'] ), 'a heading that was not sent, a tick that is not true, a number that is missing' );
		$this->assertSame( array( array( 'text' => 'the piece a note on the page asks for', 'asks_for_a_piece' => true, 'qty' => 1.0, 'width' => null, 'height' => null ) ), $r['notes'] );
	}

	public function test_without_headings_every_row_is_other(): void {
		$r = $this->read( $this->order( array( 'areas' => array() ) ) );
		$this->assertSame( array( 'other', 'other' ), array_column( $r['rows'], 'area' ) );
		$this->assertSame( array(), $this->hub->calls[0]['body']['areas'] );
	}

	public function test_an_answer_with_nothing_in_it_is_no_answer(): void {
		foreach ( array( array( 'rows' => array(), 'notes' => array() ), '', array( 'rows' => array( array( 'qty' => 0, 'width' => -1 ) ) ), array( 'rows' => array( array( 'width' => 5000 ) ) ) ) as $d ) {
			$this->hub( $d );
			$this->assertNull( $this->read( $this->order() ) );
		}
	}

	public function test_what_is_not_a_photo_is_never_sent(): void {
		foreach ( array(
			$this->order( array( 'kind' => 'letter' ) ),
			$this->order( array( 'images' => array() ) ),
			$this->order( array( 'images' => array_fill( 0, 4, $this->jpeg ) ) ),
			$this->order( array( 'images' => array( 'https://example.com/a.jpg' ) ) ),
			$this->order( array( 'images' => array( $this->jpeg, 'data:text/html;base64,PGI+' ) ) ),
			'a photo',
		) as $bad ) {
			$this->assertNull( $this->read( $bad ) );
		}
		$this->assertNull( $this->read( $this->order(), 0 ) );
		$this->assertSame( $this->why( 'too_big' ), $this->read( $this->order( array( 'images' => array( 'data:image/jpeg;base64,' . str_repeat( 'A', ZCH_Photos::MAX_URL ) ) ) ) ) );
		$this->assertSame( $this->why( 'time' ), $this->read( $this->order( array( 'seconds' => 7 ) ) ), 'less than 8 seconds left' );
		$this->assertSame( 0, $this->hub->spoken() );
		zdz_test_doors_start( false );
		$this->assertSame( $this->why( 'setup' ), $this->read( $this->order() ) );
	}

	public function test_why_the_hub_did_not_read_it(): void {
		$this->hub( 'hub_unavailable' );
		$this->assertSame( $this->why( 'asleep' ), $this->read( $this->order() ) );
		$n = $this->hub->spoken();
		$this->assertSame( $this->why( 'asleep' ), $this->read( $this->order() ) );
		$this->assertSame( $n, $this->hub->spoken(), 'not asked again for two minutes' );
		$GLOBALS['zdz_test_options']['zch_photos_fail'] = time() - 121;
		$this->read( $this->order() );
		$this->assertGreaterThan( $n, $this->hub->spoken() );

		$this->hub( 'hub_unavailable' );
		$this->hub->last_ms = 29000;
		$this->assertSame( $this->why( 'time' ), $this->read( $this->order() ), 'silent for the whole wait: slow, not asleep' );
		$this->assertArrayNotHasKey( 'zch_photos_fail', $GLOBALS['zdz_test_options'], '... and nobody else rests for it' );

		foreach ( array( 'bad_request' => 'old', 'forbidden' => 'old', 'photos_off' => 'old', 'photos_busy' => 'busy', 'rate_limited' => 'busy', 'photo_too_big' => 'too_big', 'photos_time' => 'time' ) as $code => $why ) {
			$this->hub( $code );
			$this->assertSame( $this->why( $why ), $this->read( $this->order() ), $code );
			$this->assertSame( 'old' === $why, isset( $GLOBALS['zdz_test_options']['zch_photos_off'] ), $code );
			$this->assertArrayNotHasKey( 'zch_photos_fail', $GLOBALS['zdz_test_options'] );
		}
		foreach ( array( 'photo_bad', 'photo_model', 'internal' ) as $code ) {
			$this->hub( $code );
			$this->assertNull( $this->read( $this->order() ), $code . ': the hub had it and could not answer' );
		}
	}

	public function test_a_hub_that_reads_no_photos_is_never_sent_one(): void {
		foreach ( array( array( 'ok' => true, 'data' => array( 'hub_version' => '9.9.9' ) ), array( 'ok' => true, 'data' => array( 'photos' => array( 'mode' => 'off' ) ) ), zdz_test_doors_error( 'forbidden' ) ) as $health ) {
			$this->hub( self::ROWS );
			$this->hub->health = $health;
			$this->assertSame( $this->why( 'old' ), $this->read( $this->order() ) );
			$this->assertCount( 0, $this->hub->calls );
		}
	}

	public function test_an_account_in_privacy_view_is_never_served(): void {
		$this->assertNull( $this->read( $this->order(), 3 ) );
		$GLOBALS['zdz_test_current_user'] = 3;
		$this->assertNull( $this->read( $this->order(), 1 ) );
		$this->assertSame( 0, $this->hub->spoken() );
		$this->assertSame( 'theirs', ZCH_Photos::read( 'theirs', 1, $this->order() ), 'an earlier answer stands' );
	}
}
