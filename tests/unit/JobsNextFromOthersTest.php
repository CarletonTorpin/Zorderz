<?php
/**
 * My next and the steps other apps put on it:
 *
 *   - the Route Planner's own answers (a log that waits for its photo, signs and a trailer due, pick-ups to come) arrive
 *     whole, on no Project;
 *   - a step with anything wrong in it is dropped, and only the fields a card reads are passed on;
 *   - what is due comes first; what is only coming is listed apart and never takes the place of a step to do now;
 *   - an answer that fails costs only these steps.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';
require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/jobs/includes/class-zjob-my-next.php';

final class JobsNextFromOthersTest extends TestCase {

	const ANN = ZDZ_Test_Rpl::ANN;

	protected function setUp(): void { ZDZ_Test_Rpl::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	/** A step as another app sends it, with these fields different. */
	private function step( array $over = array() ): array {
		return $over + array(
			'key'     => 'mkt:7',
			'step'    => 'signs_pickup',
			'label'   => 'Pick up 2 signs',
			'why'     => 'Example Pkwy',
			'when'    => '2026-01-05 16:00:00',
			'project' => array( 'id' => '', 'code' => 'Yard signs', 'customer' => 'Example Pkwy', 'city' => 'Springfield' ),
			'start'   => array( 'app' => 'route-planner', 'options' => array( 'mkt' => 7, 'do' => 'pickup' ), 'label' => 'Start' ),
		);
	}

	/** What My next takes of these rows. */
	private function taken( array $rows ): array {
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_groups', function () use ( $rows ) { return $rows; } );
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_group_steps', array( 'ZRP_Mkt', 'filter_group_steps' ) );
		return ZJOB_My_Next::group_items( self::ANN );
	}

	/** What My next takes of the Route Planner's own answer, now. */
	private function planner(): array {
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_groups', array( 'ZRP_Mkt', 'filter_my_next' ) );
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_group_steps', array( 'ZRP_Mkt', 'filter_group_steps' ) );
		return ZJOB_My_Next::group_items( self::ANN );
	}

	public function test_the_route_planners_own_steps_arrive_whole(): void {
		ZDZ_Test_Rpl::roads();
		$t = ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		ZDZ_Test_Rpl::shoot( self::ANN, $t['id'], 'trailer_start', 40.0005, -90.0001 );
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );                                       // no photo yet
		$d = ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		ZDZ_Test_Rpl::shoot( self::ANN, $d['id'], 'sign', 40.001, -90.0 );
		$sent = ZRP_Mkt::filter_my_next( array(), self::ANN );
		$got  = $this->planner();
		$this->assertSame( array_column( $sent, 'key' ), array_column( $got, 'key' ), 'not one is lost' );
		$by = array_column( $got, null, 'step' );
		$this->assertSame( array( 'mkt_finish', 'trailer_move', 'signs_pickup' ), array_keys( $by ) );
		$this->assertSame( array( false, true, true ), array_map( function ( $g ) { return ! empty( $g['upcoming'] ); }, array_values( $by ) ), 'the two pick-ups are only coming' );
		foreach ( $got as $g ) {
			$this->assertSame( '', $g['project']['id'], 'on no Project' );
			$this->assertSame( 'route-planner', $g['start']['app'] );
			$this->assertSame( array(), array_diff( array_keys( $g ), array( 'key', 'step', 'label', 'why', 'when', 'project', 'cut_by', 'start', 'thumb', 'upcoming', 'top' ) ), 'only what a card reads' );
		}
		$sent = array_column( $sent, null, 'key' );
		foreach ( $got as $g ) {
			$this->assertSame( array( $sent[ $g['key'] ]['label'], $sent[ $g['key'] ]['why'], $sent[ $g['key'] ]['start'] ), array( $g['label'], $g['why'], $g['start'] ), 'in its own words' );
		}

		ZDZ_Test_Rpl::at( '2026-02-02 18:00:00' );                                     // both are due by now
		$got = $this->planner();
		$this->assertSame( array( true, true ), array_values( array_filter( array_column( $got, 'top', 'key' ) ) ), 'due: for the top' );
		$this->assertSame( array(), array_filter( $got, function ( $g ) { return ! empty( $g['upcoming'] ); } ) );
		$this->assertSame( 'mkt_finish', array_slice( ZJOB_My_Next::sort_present( $got ), -1 )[0]['step'], 'and they stand above the rest' );
	}

	public function test_a_step_with_anything_wrong_in_it_is_dropped(): void {
		$p   = $this->step()['project'];
		$s   = $this->step()['start'];
		$bad = array(
			'no list'                => 'mkt:7',
			'no key'                 => array_diff_key( $this->step(), array( 'key' => 1 ) ),
			'a key that is a number' => $this->step( array( 'key' => 7 ) ),
			'a key with a Project'   => $this->step( array( 'key' => 'order:01J8ZQ4T7M0000000000000001' ) ),
			'a line under the key'   => $this->step( array( 'key' => "mkt:7\n" ) ),
			'a step nobody named'    => $this->step( array( 'step' => 'dance' ) ),
			'a step of Jobs itself'  => $this->step( array( 'step' => 'order' ) ),
			'no label'               => $this->step( array( 'label' => '  ' ) ),
			'a label too long'       => $this->step( array( 'label' => str_repeat( 'a', 201 ) ) ),
			'text that is not UTF-8' => $this->step( array( 'why' => "\xC3\x28" ) ),
			'why too long'           => $this->step( array( 'why' => str_repeat( "\xC3\xA9", 201 ) ) ),
			'a day that is not'      => $this->step( array( 'when' => '2026-02-30 10:00:00' ) ),
			'a time in words'        => $this->step( array( 'when' => 'tomorrow' ) ),
			'on a Project'           => $this->step( array( 'project' => array( 'id' => ZDZ_Test_Rpl::PROJECT ) + $p ) ),
			'on Project 0'           => $this->step( array( 'project' => array( 'id' => 0 ) + $p ) ),
			'no word on a Project'   => $this->step( array( 'project' => array_diff_key( $p, array( 'id' => 1 ) ) ) ),
			'a town too long'        => $this->step( array( 'project' => array( 'city' => str_repeat( 'a', 121 ) ) + $p ) ),
			'no app'                 => $this->step( array( 'start' => array( 'app' => 'Route Planner' ) + $s ) ),
			'options that are none'  => $this->step( array( 'start' => array( 'options' => 'mkt=7' ) + $s ) ),
			'seven options'          => $this->step( array( 'start' => array( 'options' => array_combine( range( 'a', 'g' ), range( 1, 7 ) ) ) + $s ) ),
			'an option in a list'    => $this->step( array( 'start' => array( 'options' => array( 'mkt' => array( 7 ) ) ) + $s ) ),
			'an option with no name' => $this->step( array( 'start' => array( 'options' => array( 7 ) ) + $s ) ),
			'a button too long'      => $this->step( array( 'start' => array( 'label' => str_repeat( 'a', 61 ) ) + $s ) ),
		);
		foreach ( $bad as $what => $row ) {
			$this->assertSame( array( 'mkt:9' ), array_column( $this->taken( array( $row, $this->step( array( 'key' => 'mkt:9' ) ) ) ), 'key' ), $what );
		}
	}

	public function test_only_what_a_card_reads_is_passed_on_and_a_photo_only_from_this_sites_own_server(): void {
		$g = $this->taken( array( $this->step( array( 'overdue' => true, 'due_by' => '2026-01-05', 'money' => true, 'held' => true, 'cut_by' => 'Someone', 'thumb' => 'https://elsewhere.example.com/?zdz_media=1&t=aaaaaaaaaaaa&s=thumb' ) ) ) )[0];
		$this->assertSame( array( 'key', 'step', 'label', 'why', 'when', 'project', 'cut_by', 'start' ), array_keys( $g ) );
		$this->assertSame( '', $g['cut_by'] );

		$row = ZDZ_Test_Rpl::media( ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 ) );
		$url = ZDZ_User_Media::secure_url( $row, 'thumb' );
		$this->assertSame( $url, ZJOB_My_Next::thumb_url( $url ), 'the address the photo server itself makes' );
		$ok = 'https://app.example.com/?zdz_media=12&t=0123456789abcdef&s=thumb&v=17';
		$this->assertSame( $ok, ZJOB_My_Next::thumb_url( $ok ) );
		foreach ( array(
			'another site'        => 'https://elsewhere.example.com/?zdz_media=12&t=0123456789abcdef&s=thumb',
			'one that looks alike' => 'https://app.example.com.example.net/?zdz_media=12&t=0123456789abcdef',
			'a file of its own'   => 'https://app.example.com/wp-content/uploads/photo.jpg',
			'no token'            => 'https://app.example.com/?zdz_media=12&s=thumb',
			'the whole photo'     => 'https://app.example.com/?zdz_media=12&t=0123456789abcdef&s=full',
			'anything more'       => 'https://app.example.com/?zdz_media=12&t=0123456789abcdef&next=1',
			'a list'              => 'https://app.example.com/?zdz_media[]=12&t=0123456789abcdef',
			'a quote'             => 'https://app.example.com/?zdz_media=12&t=0123456789abcdef"onerror=1',
			'script'              => 'javascript:alert(1)',
			'nothing'             => null,
		) as $what => $v ) {
			$this->assertSame( '', ZJOB_My_Next::thumb_url( $v ), $what );
		}
	}

	public function test_which_steps_may_be_sent(): void {
		$this->assertSame( array( 'leads' ), ZJOB_My_Next::group_steps(), 'leads, until another app says more' );
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_group_steps', function ( $s ) { return array_merge( $s, array( 'signs_pickup', 'order', 'follow', 'Bad One', 7, 'leads' ) ); } );
		$this->assertSame( array( 'leads', 'signs_pickup' ), ZJOB_My_Next::group_steps(), 'never one of the steps Jobs works out itself' );
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_group_steps', function () { return 'signs_pickup'; } );
		$this->assertSame( array(), ZJOB_My_Next::group_steps(), 'an answer that is no list allows none' );
	}

	public function test_what_is_due_is_kept_before_the_cut_and_what_is_coming_has_its_own_places(): void {
		$rows = array();
		for ( $i = 1; $i <= 30; $i++ ) {
			$rows[] = $this->step( array( 'key' => 'mkt:' . $i ) );
		}
		$rows[] = $this->step( array( 'key' => 'mkt:40', 'top' => true ) );
		$rows[] = $this->step( array( 'key' => 'mkt:40', 'label' => 'said again' ) );
		for ( $i = 1; $i <= 15; $i++ ) {
			$rows[] = $this->step( array( 'key' => 'soon:' . $i, 'upcoming' => true, 'when' => sprintf( '2026-02-%02d 10:00:00', 28 - $i ) ) );
		}
		$rows[] = $this->step( array( 'key' => 'mkt:3', 'upcoming' => true ) );
		$rows[] = $this->step( array( 'key' => 'mkt:41', 'upcoming' => true, 'when' => '' ) );
		$got    = $this->taken( $rows );
		$now    = array_values( array_filter( $got, function ( $g ) { return empty( $g['upcoming'] ); } ) );
		$soon   = array_values( array_filter( $got, function ( $g ) { return ! empty( $g['upcoming'] ); } ) );
		$this->assertCount( ZJOB_My_Next::GROUP_MAX, $now );
		$this->assertSame( array( 'mkt:40', 'Pick up 2 signs' ), array( $now[0]['key'], $now[0]['label'] ), 'the one for the top is kept, once, though it came last' );
		$this->assertCount( ZJOB_My_Next::LATER_MAX, $soon );
		$this->assertSame( array( 'soon:15', 'soon:14' ), array( $soon[0]['key'], $soon[1]['key'] ), 'the soonest' );
		$this->assertNotContains( 'mkt:3', array_column( $soon, 'key' ), 'one to do now is not also coming' );

		$got = $this->taken( array( $this->step( array( 'key' => 'mkt:41', 'upcoming' => true, 'when' => '' ) ) ) );
		$this->assertArrayNotHasKey( 'upcoming', $got[0], 'coming, on no day: it is one to do now' );
	}

	public function test_an_answer_that_fails_costs_only_these_steps(): void {
		foreach ( array( function () { throw new RuntimeException( 'no' ); }, function () { return 'no list'; }, function () { return null; } ) as $broken ) {
			ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_groups', $broken );
			$this->assertSame( array(), ZJOB_My_Next::group_items( self::ANN ) );
		}
		ZDZ_Test_Rpl::filter( 'zdz_jobs_my_next_groups', array( 'ZRP_Mkt', 'filter_my_next' ) );
		$this->assertSame( array(), ZJOB_My_Next::group_items( 0 ), 'and nobody is told nothing' );
	}

	public function test_the_order_they_are_read_in(): void {
		$mk = function ( $key, $step, $when = '', array $more = array() ) {
			return $more + array( 'key' => $key, 'step' => $step, 'when' => $when, 'project' => array( 'id' => '' ) );
		};
		$out = ZJOB_My_Next::sort_present( array(
			$mk( 'mkt:1', 'mkt_finish', '2026-01-01 10:00:00' ), $mk( 'leads:2', 'leads' ), $mk( 'leads:1', 'leads' ), $mk( 'walk:1', 'walk' ), $mk( 'follow:a', 'follow' ),
			$mk( 'follow:b', 'follow' ), $mk( 'install:P', 'install', '2026-03-05 16:00:00' ), $mk( 'mkt:3', 'signs_pickup', '2026-01-06 10:00:00', array( 'top' => true ) ),
			$mk( 'mkt:2', 'trailer_move', '2026-01-05 10:00:00', array( 'top' => true ) ), $mk( 'invoice:P', 'invoice' ),
		) );
		$this->assertSame( array( 'mkt:2', 'mkt:3', 'install:P', 'follow:a', 'follow:b', 'walk:1', 'leads:2', 'leads:1', 'invoice:P', 'mkt:1' ), array_column( $out, 'key' ) );
		$later = ZJOB_My_Next::sort_later( array( $mk( 'b:1', 'x' ), $mk( 'c:1', 'x', '2026-01-09 10:00:00' ), $mk( 'a:2', 'x', '2026-01-08 10:00:00' ), $mk( 'a:1', 'x', '2026-01-08 10:00:00' ) ) );
		$this->assertSame( array( 'a:1', 'a:2', 'c:1', 'b:1' ), array_column( $later, 'key' ), 'by day; no day last' );
	}
}
