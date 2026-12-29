<?php
/**
 * Doorhangers on the Marketing side of Projects, and for photos and notes taken on a walk.
 *
 *   - A route is a card in the right section with the right words, and only for the people who may see it.
 *   - A walk has an area and hours, never a house or a trace; what was never walked has none; one left open is not out
 *     for days; a finish that reached the site late does not make the walk longer.
 *   - A note finds a walk only while it is being walked, and learns nothing of it but its key.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';

final class DoorhangersMarketingTest extends ZDhW_Case {

	const NOW = '2026-04-14 15:00:00';
	const H   = 3600;

	/** @var int */
	private $now;

	protected function setUp(): void {
		parent::setUp();
		$this->now      = (int) strtotime( self::NOW . ' UTC' );
		ZDH_Mkt::$now   = $this->now;
	}
	protected function tearDown(): void {
		ZDH_Mkt::$now = null;
		parent::tearDown();
	}

	/** The site's time, this many seconds from the test's now. */
	private function t( float $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', (int) ( $this->now + $seconds ) );
	}
	private function day( int $days ): string {
		return gmdate( 'Y-m-d', $this->now + $days * 86400 );
	}

	/** A route's row, as it would be stored. */
	private function drop( array $f ): int {
		$this->db->insert( ZDH_DB::t_drops(), $f + array(
			'created_at' => $this->t( -30 * 86400 ), 'created_by' => self::ALEX, 'status' => 'planned', 'method' => 'map', 'name' => '', 'streets_summary' => 'Oak St', 'city' => 'Sampletown', 'zip' => '00001',
			'address_count' => 0, 'assigned_uid' => 0, 'delivered_by_uid' => 0, 'service' => 'Example service', 'track_json' => '[[40.5,-100.5,1]]',
		) );
		return $this->db->insert_id;
	}
	/** Houses 0.0005 degrees apart from a corner, three to a column, on one walk; $ticks: when each was ticked. */
	private function houses( int $drop, float $lat, float $lng, int $n = 3, int $walk = 1, array $ticks = array(), bool $placed = true ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			$this->db->insert( ZDH_DB::t_addr(), array(
				'drop_id' => $drop, 'house_number' => (string) ( 7100 + $i ), 'street' => 'Maple Ave', 'city' => 'Sampletown', 'zip' => '00001', 'full_address' => ( 7100 + $i ) . ' Maple Ave, Sampletown', 'match_key' => "k$drop-$walk-$i",
				'lat' => $placed ? $lat + 0.0005 * ( $i % 3 ) : null, 'lng' => $placed ? $lng + 0.0005 * intdiv( $i, 3 ) : null, 'walk' => $walk, 'delivered' => isset( $ticks[ $i ] ) ? 1 : 0, 'delivered_at' => $ticks[ $i ] ?? null,
			) );
		}
	}
	private static function walks( array $list ): string {
		return (string) json_encode( array( 'size' => 60, 'style' => 'loop', 'per_hour' => 40, 'list' => $list ) );
	}
	private function cards( int $uid, $opts = array( 'days' => 60 ), array $start = array() ): array {
		return ZDH_Mkt::filter_items( $start, $uid, $opts );
	}
	private function card( int $uid, int $id, array $opts = array( 'days' => 60 ) ): ?array {
		return array_column( $this->cards( $uid, $opts ), null, 'id' )[ $id ] ?? null;
	}
	private function where( int $uid, $key, $prev = null ) {
		return ZDH_Mkt::filter_where( $prev, $uid, $key );
	}
	private function here( $lat, $lng, ?string $when = null, $found = array() ) {
		return ZDH_Mkt::filter_here( $found, array( 'lat' => $lat, 'lng' => $lng ), $when ?? self::NOW );
	}

	/* ── The cards ─────────────────────────────────────────────────────────────── */

	public function test_a_planned_route_is_coming_due_or_overdue(): void {
		$tomorrow = $this->drop( array( 'name' => 'Sampletown North', 'drop_date' => $this->day( 1 ), 'address_count' => 160, 'assigned_uid' => self::JORDAN ) );
		$today    = $this->drop( array( 'drop_date' => $this->day( 0 ), 'address_count' => 1, 'assigned_uid' => self::JORDAN ) );
		$late     = $this->drop( array( 'due_by' => $this->day( -3 ), 'address_count' => 25, 'assigned_uid' => self::JORDAN ) );
		$no_day   = $this->drop( array( 'assigned_uid' => self::JORDAN ) );
		$c        = $this->card( self::JORDAN, $tomorrow );
		$this->assertSame( array( 'coming', 'planned', false, '160 houses', '2026-04-15', 'Sampletown North', 'Sampletown' ), array( $c['section'], $c['status'], $c['overdue'], $c['line'], $c['placed_at'], $c['where'], $c['city'] ) );
		$this->assertStringContainsString( 'Apr', $c['placed'] );
		$this->assertSame( array( 'hangers:' . $tomorrow, 'hangers', 'doorhangers', array( 'app' => 'doorhangers', 'options' => array( 'drop_id' => $tomorrow ) ) ), array( $c['key'], $c['kind'], $c['app'], $c['open'] ) );
		$c = $this->card( self::JORDAN, $today );
		$this->assertSame( array( 'now', 'due', false, '1 house', 'Oak St' ), array( $c['section'], $c['status'], $c['overdue'], $c['line'], $c['where'] ), 'a route with no name goes by its streets' );
		$c = $this->card( self::JORDAN, $late );
		$this->assertSame( array( 'now', 'overdue', true, '25 houses · not walked', '2026-04-11' ), array( $c['section'], $c['status'], $c['overdue'], $c['line'], $c['due_at'] ) );
		$c = $this->card( self::JORDAN, $no_day );
		$this->assertSame( array( 'coming', '', '' ), array( $c['section'], $c['placed'], $c['placed_at'] ) );
	}

	public function test_a_walk_under_way_and_a_finished_one_say_what_was_hung(): void {
		$walking = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -self::H ), 'address_count' => 5, 'assigned_uid' => self::JORDAN, 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $walking, 40.0, -100.0, 5, 1, array( $this->t( -900 ), $this->t( -800 ), $this->t( -700 ) ) );
		$quick = $this->drop( array( 'status' => 'in_progress', 'method' => 'quick', 'started_at' => $this->t( -600 ), 'delivered_by_uid' => self::JORDAN ) );
		$done  = $this->drop( array( 'status' => 'done', 'drop_date' => $this->day( -2 ), 'finished_at' => $this->t( -2 * 86400 ), 'quantity' => 142, 'address_count' => 150, 'delivered_by_uid' => self::JORDAN ) );
		$plain = $this->drop( array( 'status' => 'done', 'drop_date' => $this->day( -10 ), 'finished_at' => $this->t( -10 * 86400 ), 'address_count' => 6, 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $plain, 40.01, -100.0, 6, 1, array( $this->t( 0 ), $this->t( 0 ), $this->t( 0 ), $this->t( 0 ) ) );
		$c = $this->card( self::JORDAN, $walking );
		$this->assertSame( array( 'now', 'walking', '3 of 5 hung', array( 'total' => 5, 'hung' => 3 ), 'Resume in Doorhangers' ), array( $c['section'], $c['status'], $c['line'], $c['count'], $c['next']['label'] ) );
		$this->assertSame( '0 hung', $this->card( self::JORDAN, $quick )['line'], 'a walk that began with no list of houses' );
		$c = $this->card( self::JORDAN, $done );
		$this->assertSame( array( 'done', 'done', '142 hung', '2026-04-12', null ), array( $c['section'], $c['status'], $c['line'], $c['back_at'], $c['next'] ) );
		$this->assertSame( '4 hung', $this->card( self::JORDAN, $plain )['line'], 'no quantity said: the houses ticked' );
	}

	public function test_an_old_route_is_answered_only_when_asked_that_far_back(): void {
		$old    = $this->drop( array( 'status' => 'done', 'drop_date' => $this->day( -61 ), 'finished_at' => $this->t( -61 * 86400 ), 'quantity' => 90, 'delivered_by_uid' => self::JORDAN ) );
		$no_fin = $this->drop( array( 'status' => 'done', 'drop_date' => $this->day( -70 ), 'quantity' => 30, 'delivered_by_uid' => self::JORDAN ) );
		$odd    = $this->drop( array( 'status' => 'archived', 'drop_date' => $this->day( -1 ), 'assigned_uid' => self::JORDAN ) );
		$this->assertSame( array(), $this->cards( self::JORDAN ) );
		$c = $this->card( self::JORDAN, $old, array( 'days' => 90 ) );
		$this->assertSame( array( 'older', '90 hung' ), array( $c['section'], $c['line'] ) );
		$this->assertSame( array( 'older', $this->day( -70 ) ), array( $this->card( self::JORDAN, $no_fin, array( 'days' => 90 ) )['section'], $this->card( self::JORDAN, $no_fin, array( 'days' => 90 ) )['back_at'] ), 'no finish time: its own day' );
		$this->assertNull( $this->card( self::JORDAN, $odd, array( 'days' => 400 ) ) );
		$this->assertCount( 2, $this->cards( self::JORDAN, array( 'days' => 9999 ) ) );
	}

	public function test_each_person_their_own_and_an_administrator_everyones(): void {
		$jordans = $this->drop( array( 'drop_date' => $this->day( 1 ), 'assigned_uid' => self::JORDAN ) );
		$walked  = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -60 ), 'assigned_uid' => self::SAM, 'delivered_by_uid' => self::JORDAN ) );
		$sams    = $this->drop( array( 'drop_date' => $this->day( 1 ), 'assigned_uid' => self::SAM ) );
		$ids     = function ( $uid, $opts = array() ) { $i = array_column( $this->cards( $uid, $opts ), 'id' ); sort( $i ); return $i; };
		$this->assertSame( array( $jordans, $walked ), $ids( self::JORDAN ) );
		$this->assertSame( array( $walked, $sams ), $ids( self::SAM ) );
		$this->assertSame( array( $jordans, $walked, $sams ), $ids( self::ALEX, 'junk' ) );
		$this->assertSame( array(), $ids( self::ALEX, array( 'mine' => true ) ), 'an administrator may ask for their own only' );
		foreach ( array( self::DEVICE, self::RILEY, self::CASEY, 0 ) as $uid ) {
			$this->assertSame( array(), $this->cards( $uid ), 'person ' . $uid );
			$this->assertNull( $this->where( $uid, 'hangers:' . $jordans ), 'person ' . $uid );
		}
		$this->assertNull( $this->card( self::ALEX, $jordans )['next'], 'somebody else\'s route: no next step for the viewer' );
		$this->assertSame( array( true, 'Open in Doorhangers' ), array( $this->card( self::JORDAN, $jordans )['mine'], $this->card( self::JORDAN, $jordans )['next']['label'] ) );
	}

	public function test_a_privacy_view_account_gets_nothing_and_a_failed_check_counts_as_one(): void {
		$id = $this->drop( array( 'drop_date' => $this->day( 1 ), 'assigned_uid' => self::ALEX ) );
		$this->assertCount( 1, $this->cards( self::ALEX ) );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ] = array( ZDZ_Privacy_View::META => '1' );
		$this->assertSame( array( array(), null ), array( $this->cards( self::ALEX ), $this->where( self::ALEX, 'hangers:' . $id ) ), 'an administrator or not' );
		$GLOBALS['zdz_test_user_meta'][ self::ALEX ] = new class() implements ArrayAccess {
			public function offsetExists( $k ): bool { throw new RuntimeException( 'the check failed' ); }
			#[\ReturnTypeWillChange]
			public function offsetGet( $k ) { throw new RuntimeException( 'the check failed' ); }
			public function offsetSet( $k, $v ): void {}
			public function offsetUnset( $k ): void {}
		};
		$this->assertTrue( ZDH_Mkt::privacy_view( self::ALEX ) );
		$this->assertSame( array(), $this->cards( self::ALEX ) );
	}

	public function test_other_apps_cards_pass_through_and_ours_name_no_house_and_no_person(): void {
		$id = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -60 ), 'assigned_uid' => self::JORDAN, 'delivered_by_uid' => self::JORDAN, 'delivered_by' => 'Jordan Example', 'notes' => 'side gate' ) );
		$this->houses( $id, 40.0, -100.0 );
		$other = array( array( 'kind' => 'trailer', 'id' => 7, 'app' => 'route-planner' ) );
		$this->assertSame( $other[0], $this->cards( self::JORDAN, array(), $other )[0] );
		$this->assertCount( 2, $this->cards( self::JORDAN, array(), $other ) );
		$this->assertSame( $other, $this->cards( self::DEVICE, array(), $other ) );
		$blob = json_encode( array( $this->cards( self::ALEX, array( 'days' => 400 ) ), $this->where( self::ALEX, 'hangers:' . $id ), $this->here( 40.0005, -100.0 ) ) );
		foreach ( array( '7100', 'Maple Ave', 'Jordan Example', '40.5', 'track', 'house_number', 'full_address', 'side gate', '"notes"' ) as $never ) {
			$this->assertStringNotContainsString( $never, $blob );
		}
	}

	/* ── Where and when ────────────────────────────────────────────────────────── */

	public function test_a_walk_under_way_has_its_area_from_its_start_to_now(): void {
		$id = $this->drop( array( 'name' => 'Sampletown North', 'status' => 'in_progress', 'started_at' => $this->t( -2 * self::H ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $id, 40.0, -100.0, 6 );
		$w = $this->where( self::JORDAN, 'hangers:' . $id );
		$this->assertSame( array( 'hangers:' . $id, 'hangers', 'doorhangers', 'Door hangers · Sampletown North', true ), array( $w['key'], $w['kind'], $w['app'], $w['label'], $w['mine'] ) );
		$this->assertSame( array( array( 'name' => '', 'box' => ZDH_Mkt::widen( array( 40.0, -100.0, 40.001, -99.9995 ), 25 ), 'from' => $this->t( -2 * self::H ), 'to' => self::NOW ) ), $w['spans'] );
		$this->assertEqualsWithDelta( 25, ZDH_Geo::distance_m( 40.001, -100.0, $w['spans'][0]['box'][2], -100.0 ), 1.5, 'its houses\' box, 25 metres wider each way' );
		$this->assertSame( array( array(), array(), array() ), array( $w['proof'], $w['never'], $w['never_wp'] ) );
	}

	public function test_a_walk_is_never_out_longer_than_half_a_day(): void {
		$open = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -20 * self::H ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $open, 40.0, -100.0 );
		$late = $this->drop( array( 'status' => 'done', 'started_at' => '2026-04-01 10:00:00', 'finished_at' => '2026-04-03 10:00:00', 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $late, 40.01, -100.0 );
		$plain = $this->drop( array( 'status' => 'done', 'started_at' => '2026-04-02 09:00:00', 'finished_at' => '2026-04-02 11:30:00', 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $plain, 40.02, -100.0 );
		$this->assertSame( $this->t( -8 * self::H ), $this->where( self::JORDAN, 'hangers:' . $open )['spans'][0]['to'], 'left open' );
		$this->assertSame( '2026-04-01 22:00:00', $this->where( self::JORDAN, 'hangers:' . $late )['spans'][0]['to'], 'finished two days late' );
		$this->assertSame( '2026-04-02 11:30:00', $this->where( self::JORDAN, 'hangers:' . $plain )['spans'][0]['to'] );
	}

	public function test_what_was_never_walked_has_no_span(): void {
		$planned = $this->drop( array( 'drop_date' => $this->day( 2 ), 'started_at' => $this->t( -self::H ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $planned, 40.0, -100.0 );
		$old_map = $this->drop( array( 'status' => 'done', 'method' => 'screenshot', 'drop_date' => '2026-02-01', 'delivered_by_uid' => self::JORDAN, 'attachment_ids' => '[501,502,"x"]' ) );
		$this->houses( $old_map, 40.01, -100.0 );
		$nowhere = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -600 ), 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $nowhere, 0, 0, 3, 1, array(), false );
		$ahead = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( self::H ), 'delivered_by_uid' => self::JORDAN ) );
		$this->houses( $ahead, 40.02, -100.0 );
		foreach ( array( $planned, $old_map, $nowhere, $ahead ) as $id ) {
			$this->assertSame( array(), $this->where( self::JORDAN, 'hangers:' . $id )['spans'] );
		}
		$this->assertSame( array( 501, 502 ), $this->where( self::JORDAN, 'hangers:' . $old_map )['never_wp'], 'its pictures are maps, never a photo from the walk' );
	}

	public function test_a_route_split_into_walks_has_one_span_a_walk(): void {
		$id = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -26 * self::H ), 'assigned_uid' => self::JORDAN, 'walks_json' => self::walks( array(
			array( 'n' => 1, 'status' => 'done', 'started_at' => $this->t( -26 * self::H ), 'finished_at' => $this->t( -24 * self::H ) ),
			array( 'n' => 2, 'status' => 'in_progress', 'started_at' => $this->t( -1800 ) ),
			array( 'n' => 3, 'status' => 'planned' ),
		) ) ) );
		$this->houses( $id, 40.00, -100.0, 3, 1 );
		$this->houses( $id, 40.01, -100.0, 3, 2 );
		$this->houses( $id, 40.02, -100.0, 3, 3 );
		$s = $this->where( self::JORDAN, 'hangers:' . $id )['spans'];
		$this->assertSame( array( 'walk 1', 'walk 2' ), array_column( $s, 'name' ), 'walk 3 was not started' );
		$this->assertSame( array( $this->t( -26 * self::H ), $this->t( -24 * self::H ), $this->t( -1800 ), self::NOW ), array( $s[0]['from'], $s[0]['to'], $s[1]['from'], $s[1]['to'] ) );
		$this->assertTrue( $s[0]['box'][2] < 40.002 && $s[1]['box'][0] > 40.009, 'each over its own houses only' );
	}

	public function test_a_walk_finished_with_the_whole_route_is_timed_by_its_own_houses(): void {
		$route = function ( float $lat, float $began, float $finished, float $stamped, array $ticks ) {
			$id = $this->drop( array( 'status' => 'done', 'started_at' => $this->t( $began * self::H ), 'finished_at' => $this->t( $finished * self::H ), 'delivered_by_uid' => self::JORDAN, 'walks_json' => self::walks( array(
				array( 'n' => 1, 'status' => 'done', 'started_at' => $this->t( $began * self::H ), 'finished_at' => $this->t( ( $began + 0.5 ) * self::H ) ),
				array( 'n' => 2, 'status' => 'done', 'finished_at' => $this->t( $stamped * self::H ) ),
				array( 'n' => 3, 'status' => 'done', 'finished_at' => $this->t( $stamped * self::H ) ),
			) ) ) );
			$this->houses( $id, $lat, -100.0, 3, 1 );
			$this->houses( $id, $lat, -100.1, 3, 2, array_map( function ( $h ) { return $this->t( $h * self::H ); }, $ticks ) );
			$this->houses( $id, $lat, -100.2, 3, 3 );
			return array_map( function ( $s ) { return array( $s['name'], ( strtotime( $s['from'] . ' UTC' ) - $this->now ) / self::H, ( strtotime( $s['to'] . ' UTC' ) - $this->now ) / self::H ); }, $this->where( self::JORDAN, 'hangers:' . $id )['spans'] );
		};
		$this->assertEquals( array( array( 'walk 1', -10, -9.5 ), array( 'walk 2', -4, -2 ) ), $route( 40.1, -10, -1, -1, array( -4, -3, -2 ) ), 'first tick to last; a walk with no house ticked was not walked' );
		$this->assertEquals( array( 'walk 2', -8, -6 ), $route( 40.2, -9, -6, 0, array( -8, -7, 0 ) )[1], 'a finish that reached the site six hours late does not make it longer' );
		$this->assertEquals( array( 'walk 2', -29, -17 ), $route( 40.3, -30, -1, -1, array( -29, -20, -14 ) )[1], 'half a day at most' );
	}

	public function test_only_a_well_formed_key_of_ours_is_answered_and_an_earlier_answer_is_kept(): void {
		$id = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -60 ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $id, 40.0, -100.0 );
		foreach ( array( 'signs:13', 'trailer:' . $id, 'hangers:x', "hangers:$id ", " hangers:$id", "xhangers:$id", 'hangers:-1', 'hangers:', 'hangers:1234567890123', "hangers:$id\n", 'hangers:999999', array( 'hangers:' . $id ) ) as $key ) {
			$this->assertNull( $this->where( self::JORDAN, $key ), json_encode( $key ) );
		}
		$this->assertNull( $this->where( self::SAM, 'hangers:' . $id ), 'somebody else\'s route: no answer, as for one that is not there' );
		$other = array( 'key' => 'hangers:' . $id, 'label' => 'from another app' );
		$this->assertSame( $other, $this->where( self::JORDAN, 'hangers:' . $id, $other ) );
	}

	/* ── Here, now ─────────────────────────────────────────────────────────────── */

	public function test_a_note_finds_the_walk_it_was_written_on(): void {
		$id = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -2 * self::H ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $id, 40.0, -100.0 );
		$found = array( array( 'key' => 'hangers:' . $id, 'kind' => 'hangers', 'm' => 0, 'area' => true ) );
		$this->assertSame( $found, $this->here( 40.0005, -100.0 ), 'its key and nothing else, whoever asks' );
		$this->assertSame( $this->now, ZDH_Mkt::$now, 'the clock is put back' );
		$this->assertSame( $found, $this->here( 40.001 + 20 / 111320, -100.0 ) );
		$this->assertSame( array(), $this->here( 40.001 + 40 / 111320, -100.0 ) );
		$this->assertSame( array(), $this->here( 40.0005, -100.0, $this->t( -3 * self::H ) ), 'before the walk began' );
		$sign = array( 'key' => 'signs:13', 'kind' => 'signs', 'm' => 12.0, 'area' => false );
		$this->assertSame( array_merge( array( $sign ), $found ), $this->here( 40.0005, -100.0, null, array( $sign ) ) );
	}

	public function test_a_note_does_not_find_a_walk_that_is_not_out(): void {
		$open = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -20 * self::H ) ) );
		$this->houses( $open, 40.0, -100.0 );
		$done = $this->drop( array( 'status' => 'done', 'started_at' => $this->t( -3 * self::H ), 'finished_at' => $this->t( -2 * self::H ) ) );
		$this->houses( $done, 40.01, -100.0 );
		$split = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -8 * 86400 ), 'walks_json' => self::walks( array(
			array( 'n' => 1, 'status' => 'done', 'started_at' => $this->t( -8 * 86400 ), 'finished_at' => $this->t( -8 * 86400 + 2 * self::H ) ),
			array( 'n' => 2, 'status' => 'in_progress', 'started_at' => $this->t( -1200 ) ),
		) ) ) );
		$this->houses( $split, 40.02, -100.0, 3, 1 );
		$this->houses( $split, 40.03, -100.0, 3, 2 );
		$this->db->log = array();
		$this->assertSame( array(), $this->here( 40.0005, -100.0 ), 'left open since yesterday' );
		$this->assertStringNotContainsString( 'drop_id = ' . $open . ' ', implode( "\n", $this->db->log ), 'not a house of it was read' );
		$this->assertSame( array(), $this->here( 40.0105, -100.0 ), 'finished' );
		$this->assertSame( array(), $this->here( 40.0205, -100.0 ), 'the walk of last week' );
		$this->assertSame( array( 'hangers:' . $split ), array_column( $this->here( 40.0305, -100.0 ), 'key' ), 'the walk of today, however long ago the route was begun' );
		foreach ( array( array( 0, 0 ), array( 'x', -100 ), array( 95, -100 ), array( 40.0305, -190 ), array( null, null ) ) as $p ) {
			$this->assertSame( array(), $this->here( $p[0], $p[1] ), 'not a place: ' . json_encode( $p ) );
		}
		$this->assertSame( array(), ZDH_Mkt::filter_here( 'junk', 'nowhere', self::NOW ) );
	}

	public function test_answering_writes_nothing(): void {
		$id = $this->drop( array( 'status' => 'in_progress', 'started_at' => $this->t( -60 ), 'assigned_uid' => self::JORDAN ) );
		$this->houses( $id, 40.0, -100.0 );
		$this->db->log = array();
		$this->cards( self::ALEX );
		$this->where( self::JORDAN, 'hangers:' . $id );
		$this->here( 40.0005, -100.0 );
		foreach ( $this->db->log as $sql ) {
			$this->assertStringStartsWith( 'SELECT', $sql );
		}
	}
}
