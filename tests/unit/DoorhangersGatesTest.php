<?php
/**
 * Doorhangers at the gate and at the sign: what is known about getting into a private street, and taking back a wrong
 * No Soliciting press.
 *
 *   - Anyone walking may report a gate; a report belongs to a route being walked, to that route's streets and postal
 *     codes, and is kept once however often the phone sends it.
 *   - "Not known" is never told as "none": no code list, no customer count, no old report.
 *   - A small number of customers is only ever "a few", and no answer ever holds a code.
 *   - A press is taken back only by the person who made it, on a walk that is not finished, within the same shift.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/doorhangers-doubles.php';

final class DoorhangersGatesTest extends ZDhW_Case {

	const GATE = array( array( 'street_key' => 'elm ct', 'zip' => '00001' ) );

	private function report( int $drop, $kind, $streets = self::GATE, string $at = '', int $uid = self::SAM ) {
		$this->act_as( $uid );
		return self::data( ZDH_REST::gates_report( new WP_REST_Request( array( 'drop_id' => $drop, 'kind' => $kind, 'streets' => $streets, 'lat' => 40.0021456789, 'lng' => -99.99851234, 'at' => $at ) ) ) );
	}
	private function reports(): array {
		return $this->db->get_results( 'SELECT * FROM ' . ZDH_Gates::table() . ' ORDER BY id', ARRAY_A );
	}
	private function status( $streets = self::GATE ) {
		$this->act_as( self::JORDAN );
		return self::data( ZDH_REST::gates_status( new WP_REST_Request( array( 'streets' => $streets ) ) ) );
	}

	/* ── Who may ───────────────────────────────────────────────────────────────── */

	public function test_the_new_routes_are_for_holders_of_the_app_only(): void {
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/includes/class-zdh-rest.php' );
		foreach ( array( '/gates/status', '/gates/report', '/nosolicit/undo' ) as $route ) {
			$this->assertMatchesRegularExpression( "~BASE \. '" . $route . "', array\( 'methods' => 'POST', .*'permission_callback' => \\\$use \)~", $src, $route );
		}
		foreach ( array( self::DEVICE => false, 0 => false, self::RILEY => false, self::SAM => true, self::ALEX => true ) as $uid => $may ) {
			$this->assertSame( $may, zdh_user_can_use( $uid ), 'person ' . $uid );
		}
	}

	/* ── A report ──────────────────────────────────────────────────────────────── */

	public function test_a_report_is_kept_by_its_street_with_its_day_and_who(): void {
		$id = $this->route( 'in_progress' );
		$r  = $this->report( $id, 'locked' );
		$this->assertSame( array( 'ok' => true, 'saved' => 1, 'kind' => 'locked' ), $r, 'not the route\'s own walker: anyone walking may report' );
		$row = $this->reports()[0];
		$this->assertSame( array( 'elm ct', '00001', 'locked', (string) self::SAM, (string) $id ), array( $row['street_key'], $row['zip'], $row['kind'], $row['created_by'], $row['drop_id'] ) );
		$this->assertSame( array( '40.00215', '-99.99851' ), array( $row['lat'], $row['lng'] ), 'where they stood, to about a metre and no finer' );
		$this->assertSame( 0, $this->report( $id, 'locked' )['saved'], 'the same report again within a minute is one report' );
		$this->assertSame( 1, $this->report( $id, 'open' )['saved'], 'another finding is another report' );
		$this->assertCount( 2, $this->reports() );
	}

	public function test_what_a_report_may_not_be(): void {
		$walking = $this->route( 'in_progress' );
		$done    = $this->route( 'done' );
		$this->assertSame( 400, self::http( $this->report( $walking, 'smashed' ) ) );
		$this->assertSame( 400, self::http( $this->report( $walking, array( 'locked' ) ) ) );
		$this->assertSame( 404, self::http( $this->report( 999999, 'locked' ) ) );
		$this->assertSame( 409, self::http( $this->report( $done, 'locked' ) ), 'a route already walked' );
		$this->assertSame( 'no_streets', self::err( $this->report( $walking, 'locked', 'x' ) ) );
		$this->assertSame( 'not_on_route', self::err( $this->report( $walking, 'locked', array( array( 'street_key' => 'main rd', 'zip' => '00001' ) ) ) ) );
		$this->assertSame( 'not_on_route', self::err( $this->report( $walking, 'locked', array( array( 'street_key' => 'elm ct', 'zip' => '00009' ) ) ) ), 'a street of that name in another town is not this gate' );
		$this->assertSame( array(), $this->reports(), 'nothing of it was kept' );
	}

	public function test_a_road_the_map_draws_and_a_houses_own_postal_code_are_on_the_route(): void {
		$drawn = $this->route( 'in_progress', array( 'geometry' => array( 'segments' => array( array( 'id' => 22, 'name' => 'Model Way', 'path' => array( array( 40.0, -100.0 ), array( 40.001, -100.0 ) ) ) ), 'region' => null, 'strokes' => array() ) ) );
		$this->assertSame( 1, $this->report( $drawn, 'code_worked', array( array( 'street' => 'Model Way', 'zip' => '00001' ) ) )['saved'], 'the private way in has no houses of its own' );
		// a planned route files every street under one postal code, while its houses keep theirs
		$across = $this->route( 'planned', array(), array( array( '300', 'Oak St', '00002', 40.0, -100.0 ) ), array( array( 'Oak St', '00001' ) ) );
		$this->assertSame( 1, $this->report( $across, 'locked', array( array( 'street_key' => 'oak st', 'zip' => '00002' ) ) )['saved'] );
	}

	public function test_a_report_that_waited_for_signal_keeps_its_own_time(): void {
		$done = $this->route( 'done', array( 'finished_at' => self::clock( -1800 ) ) );
		$made = self::clock( -2400 );   // ten minutes before the walk was finished
		$this->assertSame( 1, $this->report( $done, 'turned_away', self::GATE, $made )['saved'] );
		$this->assertSame( $made, $this->reports()[0]['created_at'] );
		$this->assertSame( 0, $this->report( $done, 'turned_away', self::GATE, $made )['saved'], 'sent again after its answer was lost: still one' );
		$this->assertSame( 409, self::http( $this->report( $done, 'open', self::GATE, self::clock( -60 ) ) ), 'made after the finish' );
		$this->assertSame( 409, self::http( $this->report( $done, 'open', self::GATE, self::clock( -3 * DAY_IN_SECONDS ) ) ), 'too old to believe' );
		$this->assertSame( 409, self::http( $this->report( $done, 'open', self::GATE, 'yesterday' ) ) );
		$walking = $this->route( 'in_progress' );
		$this->assertSame( 1, $this->report( $walking, 'open', self::GATE, self::clock( DAY_IN_SECONDS ) )['saved'] );
		$last = $this->reports();
		$this->assertLessThanOrEqual( self::clock( 5 ), end( $last )['created_at'], 'a clock a day ahead is not believed: dated now' );
	}

	/* ── What is known ─────────────────────────────────────────────────────────── */

	public function test_the_newest_report_and_the_last_walk_are_told_and_an_old_one_is_not(): void {
		$done    = $this->route( 'done', array( 'drop_date' => '2026-04-10' ) );
		$walking = $this->route( 'in_progress' );
		$this->db->insert( ZDH_Gates::table(), array( 'created_at' => self::clock( -800 * DAY_IN_SECONDS ), 'created_by' => 2, 'drop_id' => $done, 'street_key' => 'elm ct', 'zip' => '00001', 'kind' => 'open' ) );
		$this->db->insert( ZDH_Gates::table(), array( 'created_at' => self::clock( -800 * DAY_IN_SECONDS ), 'created_by' => 2, 'drop_id' => $done, 'street_key' => 'model way', 'zip' => '00001', 'kind' => 'turned_away' ) );
		$this->report( $walking, 'locked' );
		$s = $this->status( array_merge( self::GATE, array( array( 'street_key' => 'model way', 'zip' => '00001' ) ) ) );
		$this->assertSame( array( 'kind' => 'locked', 'at' => substr( self::clock( 0 ), 0, 10 ) ), $s['streets'][0]['report'] );
		$this->assertSame( '2026-04-10', $s['streets'][0]['walked'] );
		$this->assertSame( array( null, '' ), array( $s['streets'][1]['report'], $s['streets'][1]['walked'] ), 'a report over two years old says nothing about the gate today' );
		$this->assertStringNotContainsString( '"created_by"', json_encode( $s ) );
		$this->assertArrayNotHasKey( 'lat', $s['streets'][0], 'who and where are kept for the log, never read back' );
	}

	public function test_no_code_list_is_not_known_and_never_none_on_file(): void {
		$s = $this->status();
		$this->assertSame( array( false, null ), array( $s['codes'], $s['streets'][0]['code'] ), 'the Route Planner is not here' );
		$this->verb( 'routeplanner.gate_codes', array( 'success' => true, 'denied' => true, 'streets' => array( array( 'street_key' => 'elm ct', 'zip' => '00001', 'on_file' => false ) ) ) );
		$s = $this->status();
		$this->assertSame( array( false, null ), array( $s['codes'], $s['streets'][0]['code'] ), 'a refusal is not an answer' );
		$this->verb( 'routeplanner.gate_codes', array( 'success' => true, 'streets' => array( array( 'street_key' => 'elm ct', 'zip' => '00001', 'on_file' => true, 'from' => '2024-03', 'old' => 1, 'code' => '4321#' ) ) ) );
		$s = $this->status( array_merge( self::GATE, array( array( 'street_key' => 'model way', 'zip' => '00001' ) ) ) );
		$this->assertTrue( $s['codes'] );
		$this->assertSame( array( 'on_file' => true, 'from' => '2024-03', 'old' => true ), $s['streets'][0]['code'] );
		$this->assertSame( array( 'on_file' => false, 'from' => '', 'old' => false ), $s['streets'][1]['code'], 'asked and not on the list: none on file' );
		$this->assertStringNotContainsString( '4321', json_encode( $s ), 'never a code, even if one were sent' );
		$asked = $this->verbs['routeplanner.gate_codes']['asked'];
		$this->assertCount( 1, $asked );
		$this->assertSame( self::JORDAN, $asked[0]['user_id'] );
		$this->assertSame( array( array( 'street_key' => 'elm ct', 'zip' => '00001' ), array( 'street_key' => 'model way', 'zip' => '00001' ) ), $asked[0]['streets'] );
	}

	public function test_customers_inside_are_a_few_or_a_number_and_a_small_number_never_passes(): void {
		$ask = array_map( function ( $k ) { return array( 'street_key' => $k, 'zip' => '00001' ); }, array( 'elm ct', 'oak st', 'main rd', 'maple ave' ) );
		$got = function () use ( $ask ) { return array_column( $this->status( $ask )['streets'], 'customers', 'street_key' ); };
		$this->assertSame( array( 'elm ct' => null, 'oak st' => null, 'main rd' => null, 'maple ave' => null ), $got(), 'no Charts: not known, and nothing will be said' );
		$rows = array(
			array( 'street_key' => 'elm ct', 'zip' => '00001', 'customers' => 'few' ),
			array( 'street_key' => 'oak st', 'zip' => '00001', 'customers' => 12 ),
			array( 'street_key' => 'main rd', 'zip' => '00001', 'customers' => 0 ),
			array( 'street_key' => 'maple ave', 'zip' => '00001', 'customers' => 3 ),
			array( 'street_key' => 'model way', 'zip' => '00001', 'customers' => 40 ),
		);
		$this->verb( 'charts.gated_customers', array( 'success' => true, 'ready' => true, 'streets' => $rows ) );
		$this->assertSame( array( 'elm ct' => 'few', 'oak st' => 12, 'main rd' => 0, 'maple ave' => null ), $got(), 'an exact 3 is dropped; a street nobody asked about too' );
		foreach ( array( array( 'success' => true, 'ready' => false, 'streets' => $rows ), array( 'success' => true, 'denied' => true, 'ready' => true, 'streets' => $rows ), array( 'success' => false, 'error' => 'hub_unavailable' ) ) as $answer ) {
			$this->verb( 'charts.gated_customers', $answer );
			$this->assertSame( array( null, null, null, null ), array_values( $got() ), 'not counted yet, refused or asleep: not known, never 0' );
		}
	}

	public function test_a_street_without_its_postal_code_is_never_counted(): void {
		$this->verb( 'charts.gated_customers', array( 'success' => true, 'ready' => true, 'streets' => array( array( 'street_key' => 'elm ct', 'zip' => '', 'customers' => 9 ), array( 'street_key' => 'oak st', 'zip' => '00001', 'customers' => 12 ) ) ) );
		$s = $this->status( array( array( 'street_key' => 'elm ct', 'zip' => '' ), array( 'street_key' => 'oak st', 'zip' => '00001' ) ) );
		$this->assertSame( array( null, 12 ), array_column( $s['streets'], 'customers' ) );
		$this->assertSame( array( array( 'street_key' => 'oak st', 'zip' => '00001' ) ), $this->verbs['charts.gated_customers']['asked'][0]['streets'], 'several places added up, less the single ones, would give a small number away' );
		$this->verb( 'charts.gated_customers', array( 'success' => true, 'ready' => true, 'streets' => array() ) );
		$this->status( array( array( 'street_key' => 'elm ct', 'zip' => '' ) ) );
		$this->assertSame( array(), $this->verbs['charts.gated_customers']['asked'] );
	}

	public function test_the_streets_asked_are_cleaned_and_counted(): void {
		$this->assertSame( 'no_streets', self::err( $this->status( 'x' ) ) );
		$this->assertSame( 'no_streets', self::err( $this->status( array( array( 'street_key' => '', 'zip' => '00001' ), array( 'zip' => '00001' ), array( 'street_key' => 'elm ct', 'zip' => '123' ) ) ) ) );
		$this->assertSame( array( 'elm ct', '00001' ), ZDH_Gates::clean_street( array( 'street_key' => ' ELM   ct; ', 'zip' => ' 00001 ' ) ) );
		$this->assertSame( array( 'elm ct', '' ), ZDH_Gates::clean_street( array( 'street' => 'Elm Court' ) ), 'named, not keyed' );
		$this->assertNull( ZDH_Gates::clean_street( array( 'street_key' => 'elm ct', 'zip' => '1234567' ) ), 'a postal code that is not one is refused, never cut to fit' );
		$many = array();
		for ( $i = 0; $i < 40; $i++ ) {
			$many[] = array( 'street_key' => 'model way ' . $i, 'zip' => '00001' );
		}
		$this->assertCount( ZDH_Gates::MAX_STATUS, $this->status( $many )['streets'] );
	}

	/* ── Taking back a No Soliciting press ─────────────────────────────────────── */

	private function two_houses( string $status = 'in_progress' ): int {
		return $this->route( $status, array(), array( array( '100', 'Oak St', '00001', 40.0, -100.0 ), array( '102', 'Oak St', '00001', 40.0003, -100.0 ) ), array( array( 'Oak St', '00001' ) ) );
	}
	private function house( int $drop, string $number ): array {
		foreach ( ZDH_DB::get_drop( $drop )['addresses'] as $a ) {
			if ( $number === (string) $a['house_number'] ) {
				return $a;
			}
		}
		return array();
	}
	private function press( int $uid, int $drop, int $address ) {
		$this->act_as( $uid );
		return self::data( ZDH_REST::nosolicit( new WP_REST_Request( array( 'lat' => 40.0, 'lng' => -100.0, 'acc' => 6, 'drop_id' => $drop, 'address_id' => $address ) ) ) );
	}
	private function undo( int $uid, array $args ) {
		$this->act_as( $uid );
		return self::data( ZDH_REST::nosolicit_undo( new WP_REST_Request( $args ) ) );
	}

	public function test_a_person_takes_back_their_own_press_by_record_or_by_house(): void {
		$id = $this->two_houses();
		$a  = $this->house( $id, '100' );
		$p  = $this->press( self::JORDAN, $id, $a['id'] );
		$this->assertSame( 1, (int) $this->house( $id, '100' )['no_solicit'] );
		$this->assertSame( array( 'removed' => true, 'id' => $p['id'] ), $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $id ) ) );
		$this->assertSame( 0, (int) $this->house( $id, '100' )['no_solicit'] );
		$this->assertFalse( $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $id ) )['removed'], 'nothing left to take back' );
		$b = $this->house( $id, '102' );
		$this->press( self::JORDAN, $id, $b['id'] );
		$this->assertTrue( $this->undo( self::JORDAN, array( 'drop_id' => $id, 'address_id' => $b['id'] ) )['removed'], 'the phone never learned the record: by the house' );
	}

	public function test_an_undo_then_a_quick_press_again_takes_back_the_newer_press(): void {
		$id    = $this->two_houses();
		$a     = $this->house( $id, '100' );
		$first = $this->press( self::JORDAN, $id, $a['id'] );
		$this->undo( self::JORDAN, array( 'id' => $first['id'], 'drop_id' => $id, 'address_id' => $a['id'] ) );
		$this->press( self::JORDAN, $id, $a['id'] );
		$this->assertTrue( $this->undo( self::JORDAN, array( 'id' => $first['id'] + 500, 'drop_id' => $id, 'address_id' => $a['id'] ) )['removed'] );
		$this->assertSame( 0, (int) $this->house( $id, '100' )['no_solicit'] );
	}

	public function test_nobody_takes_back_another_persons_sign_or_one_already_on_record(): void {
		$id    = $this->two_houses();
		$a     = $this->house( $id, '100' );
		$first = $this->press( self::SAM, $id, $a['id'] );
		$again = $this->press( self::JORDAN, $id, $a['id'] );
		$this->assertTrue( $again['already'] );
		foreach ( array( array( 'drop_id' => $id, 'address_id' => $a['id'] ), array( 'id' => $first['id'], 'drop_id' => $id, 'address_id' => $a['id'] ) ) as $args ) {
			$this->assertSame( array( 'removed' => false, 'on_record' => true ), $this->undo( self::JORDAN, $args ), 'still on record, so the phone shows it again' );
		}
		$this->assertSame( 1, (int) $this->house( $id, '100' )['no_solicit'] );
		$b = $this->house( $id, '102' );
		$this->assertSame( array( 'removed' => false, 'on_record' => false ), $this->undo( self::JORDAN, array( 'drop_id' => $id, 'address_id' => $b['id'] ) ) );
	}

	public function test_a_press_stays_after_the_finish_after_a_shift_and_on_another_route(): void {
		$id = $this->two_houses();
		$a  = $this->house( $id, '100' );
		$p  = $this->press( self::JORDAN, $id, $a['id'] );
		$this->assertSame( 400, self::http( $this->undo( self::JORDAN, array( 'drop_id' => $id ) ) ), 'which press?' );
		$this->assertSame( 404, self::http( $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $id + 999 ) ) ) );
		$other = $this->two_houses();
		$this->assertFalse( $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $other ) )['removed'], 'the press was not made on that route' );
		$this->db->update( ZDH_NoSolicit::table(), array( 'created_at' => self::clock( -13 * HOUR_IN_SECONDS ) ), array( 'id' => $p['id'] ) );
		$this->assertFalse( $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $id ) )['removed'], 'older than a shift' );
		$this->db->update( ZDH_NoSolicit::table(), array( 'created_at' => self::clock( -60 ) ), array( 'id' => $p['id'] ) );
		ZDH_DB::finish_delivery( $id, false, null, 'Jordan Example', '' );
		$this->assertSame( 409, self::http( $this->undo( self::JORDAN, array( 'id' => $p['id'], 'drop_id' => $id ) ) ), 'a finished walk keeps its notes' );
		$this->assertSame( 1, (int) $this->house( $id, '100' )['no_solicit'] );
	}
}
