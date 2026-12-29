<?php
/**
 * The statements of the Route Planner (trailers and yard signs, their bookings, undo and history, zones, gate codes) and
 * of Doorhangers (gate reports, No Soliciting signs, the routes a marketing list shows), and whose an area is in Territories.
 *
 * @package Zorderz\Tests
 */

final class StatementsRoutesTest extends ZDZ_Database_Case {

	const NOW = 1772618400; // 2026-03-04 10:00:00 UTC
	const LAT = 40.0;
	const LNG = -100.0;

	public function set_up() {
		parent::set_up();
		ZRP_Mkt::$now = self::NOW;
		ZRP_Events::flush();
		update_option( ZRP_Signs::OPTION, array( 'one' => array( 'name' => 'One', 'owned' => 10 ), 'two' => array( 'name' => 'Two', 'owned' => 5 ) ) );
		update_option( 'zrp_settings', array( 'mkt_trailers' => array( 'big' => array( 'name' => 'Big trailer', 'length_ft' => 12, 'active' => 1 ) ) ) );
		self::fresh_counts();
	}

	public function tear_down() {
		ZRP_Events::flush();
		ZRP_Mkt::$now = null;
		ZDH_Mkt::$now = null;
		self::fresh_counts();
		parent::tear_down();
	}

	/** Forget the counts kept for this request. */
	private static function fresh_counts(): void {
		foreach ( array( array( 'ZRP_Signs', 'memo' ), array( 'ZRP_Events', 'cache' ), array( 'ZRP_Zones', 'counts' ), array( 'ZRP_Zones', 'memo' ), array( 'ZDH_NoSolicit', 'cache' ) ) as $p ) {
			$r = new ReflectionProperty( $p[0], $p[1] );
			$r->setAccessible( true );
			$d = ( new ReflectionClass( $p[0] ) )->getDefaultProperties()[ $p[1] ] ?? null;
			$r->setValue( null, $d );
		}
	}

	private static function utc( int $ago = 0 ): string {
		return gmdate( 'Y-m-d H:i:s', self::NOW - $ago );
	}

	private function place( array $more = array() ): int {
		return $this->put( 'zrp_placements', $more + array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => 5, 'state' => 'out', 'start_ok' => 1, 'placed_at' => self::utc( 3600 ), 'lat' => self::LAT, 'lng' => self::LNG, 'created_at' => self::utc( 3600 ), 'updated_at' => self::utc( 3600 ) ) );
	}

	private function sign( int $drop, array $more = array() ): int {
		return $this->put( 'zrp_signs', $more + array( 'placement_id' => $drop, 'n' => 1, 'user_id' => 5, 'state' => 'out', 'proof_ok' => 1, 'placed_at' => self::utc( 3600 ), 'lat' => self::LAT, 'lng' => self::LNG, 'design' => 'one', 'created_at' => self::utc( 3600 ), 'updated_at' => self::utc( 3600 ) ) );
	}

	private function row( string $table, int $id ): array {
		global $wpdb;
		return (array) $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::t( $table ) . ' WHERE id = %d', $id ), ARRAY_A );
	}

	/* ── Who works where ────────────────────────────────────────────────────────────────────────────────────── */

	public function test_whose_an_area_is_the_one_that_says_most_of_the_code_first(): void {
		ZTER_DB::set_zips( 5, array( '10001', '10002' ), 1 );
		ZTER_DB::set_zips( 6, array( '10002' ), 1 );
		$this->assertSame( array( array( 5 ), array( 5, 6 ), array() ), array_map( array( 'ZTER_DB', 'people_for_zip' ), array( '10001-0002', '10002', '10003' ) ) );
		ZDZ_Postcode::as_in( 'CA' );
		ZTER_DB::set_zips( 5, array( 'K1A' ), 1 );
		ZTER_DB::set_zips( 6, array( 'K1A0B1' ), 1 );
		$who = array_map( array( 'ZTER_DB', 'people_for_zip' ), array( 'K1A 0B1', 'K1A 0B2', 'K1B 0B1' ) );
		ZDZ_Postcode::as_in( 'HK' );
		ZTER_DB::set_zips( 6, array( 'upper northtown by the harbour' ), 1 );
		$place = ZTER_DB::people_for_zip( 'Upper Northtown by the Harbour' );
		ZDZ_Postcode::as_in( '' );
		$this->assertSame( array( array( 6 ), array( 5 ), array() ), $who );
		$this->assertSame( array( 6 ), $place, 'the whole name fits' );
	}

	/* ── What stands where ──────────────────────────────────────────────────────────────────────────────────── */

	public function test_what_is_out_right_here(): void {
		$t    = $this->place();
		$this->place( array( 'state' => 'back' ) );
		$this->place( array( 'lat' => self::LAT + 0.1 ) );
		$drop = $this->place( array( 'kind' => 'signs', 'trailer' => '' ) );
		$this->sign( $drop );
		$this->sign( $drop, array( 'n' => 2, 'proof_ok' => 0 ) );
		$gone = $this->place( array( 'kind' => 'signs', 'state' => 'undone' ) );
		$this->sign( $gone );
		$keys = array_column( ZRP_Mkt::filter_here( array(), array( 'lat' => self::LAT, 'lng' => self::LNG ) ), 'key' );
		$this->assertSame( array( 'trailer:' . $t, 'signs:' . $drop ), $keys );
		$this->assertSame( 'already_out', ZRP_See::there_then( self::LAT, self::LNG, self::NOW ) );
		$this->assertSame( '', ZRP_See::there_then( self::LAT + 0.5, self::LNG, self::NOW ) );
	}

	public function test_how_many_signs_are_left(): void {
		$drop = $this->place( array( 'kind' => 'signs' ) );
		$this->sign( $drop );
		$this->sign( $drop, array( 'state' => 'planned', 'design' => 'two' ) );
		$this->sign( $drop, array( 'state' => 'missing', 'design' => 'two' ) );
		$this->sign( $drop, array( 'state' => 'missing', 'design' => 'two', 'replaced_at' => self::utc() ) );
		$this->sign( $drop, array( 'state' => 'out', 'design' => 'taken off the list' ) );
		$one = ZRP_Signs::stock( 'one' );
		$two = ZRP_Signs::stock( 'two' );
		$this->assertSame( array( 1, 1, 3 ), array( $two['planned'], $two['missing'], $two['free'] ), 'a sign made anew is no longer missing' );
		$this->assertSame( array( 2, 1, 8 ), array( $one['out'], $one['no_design'], $one['free'] ), 'a design that is gone counts against the first' );
	}

	/* ── A booked trailer ───────────────────────────────────────────────────────────────────────────────────── */

	public function test_two_bookings_of_one_trailer(): void {
		$day  = 86400;
		$plan = function ( int $from, int $to ) { return array( 'state' => 'planned', 'start_ok' => 0, 'placed_at' => null, 'lat' => null, 'lng' => null, 'plan_at' => self::utc( -$from ), 'plan_due' => self::utc( -$to ), 'booked_by' => 5, 'booked_at' => self::utc() ); };
		$a    = $this->place( $plan( $day, 2 * $day ) );
		$b    = $this->place( $plan( $day, 2 * $day ) );
		$hit  = function ( int $from, int $to, int $not = 0, int $before = 0 ) { return (int) ( ZRP_Book::clash( 'big', self::NOW + $from, self::NOW + $to, $not, $before )['id'] ?? 0 ); };
		$this->assertSame( $a, $hit( $day + 60, $day + 120 ), 'the lower id stands' );
		$this->assertSame( $b, $hit( $day + 60, $day + 120, $a ) );
		$this->assertSame( 0, $hit( $day + 60, $day + 120, $a, $a ), 'none was made before the first' );
		$this->assertSame( 0, $hit( 2 * $day, 3 * $day ), 'one that begins as the other ends' );
		$c = $this->place( array( 'due_at' => self::utc( -3600 ) ) );
		$this->assertSame( $c, $hit( 0, 60 ), 'one that is out' );
		$this->assertTrue( ZRP_Book::lock( 'trailers' ) );
		ZRP_Book::unlock( 'trailers' );
		$this->assertFalse( ZRP_Book::held( 'trailers' ) );
	}

	/** A drop-off undone goes back to its booking in one statement, only as it was read. */
	public function test_a_trailer_goes_back_to_booked(): void {
		$uid = $this->person( 'Riley Park', 'administrator' );
		$id  = $this->place( array( 'user_id' => $uid, 'booked_at' => self::utc( 7200 ), 'booked_by' => $uid, 'plan_at' => self::utc( -600 ), 'plan_due' => self::utc( -86400 ), 'start_media' => 9, 'due_at' => self::utc( -86400 ), 'where_text' => 'Example Street', 'jur' => 'X' ) );
		$old = ZRP_Mkt::get( $id );
		$r   = self::call( 'ZRP_Mkt', 'undo_dropped_trailer', array( 'start_media' => 8 ) + $old, $uid );
		$this->assertInstanceOf( WP_Error::class, $r, 'its photo changed meanwhile' );
		$r = self::call( 'ZRP_Mkt', 'undo_dropped_trailer', $old, $uid );
		$this->assertNotInstanceOf( WP_Error::class, $r );
		$p = $this->row( 'zrp_placements', $id );
		$this->assertSame( array( 'planned', null, '0', null, null, '', self::utc( 7200 ) ), array( $p['state'], $p['start_media'], $p['start_ok'], $p['lat'], $p['due_at'], $p['where_text'], $p['created_at'] ) );
	}

	public function test_booked_signs_go_back_or_go(): void {
		$uid  = $this->person( 'Riley Park', 'administrator' );
		$book = array( 'kind' => 'signs', 'trailer' => '', 'user_id' => $uid, 'booked_by' => $uid, 'booked_at' => self::utc( 7200 ), 'plan_at' => self::utc( 600 ), 'plan_due' => self::utc( -86400 ) );
		$one  = $this->place( $book );
		$this->sign( $one, array( 'state' => 'planned', 'user_id' => $uid, 'proof_ok' => 0, 'lat' => null, 'lng' => null, 'plan_lat' => self::LAT, 'plan_lng' => self::LNG ) );
		$none = $this->place( $book );
		self::call( 'ZRP_Mkt', 'undo_started_signs', ZRP_Mkt::get( $one ), $uid );
		$this->assertSame( array( 'planned', self::utc( 7200 ) ), array( $this->row( 'zrp_placements', $one )['state'], $this->row( 'zrp_placements', $one )['created_at'] ) );
		self::call( 'ZRP_Mkt', 'undo_started_signs', ZRP_Mkt::get( $none ), $uid );
		$this->assertSame( array( 'undone', (string) $uid ), array( $this->row( 'zrp_placements', $none )['state'], $this->row( 'zrp_placements', $none )['cancelled_by'] ), 'without a pin it is called off' );
	}

	public function test_what_a_change_changes(): void {
		$drop = $this->place( array( 'kind' => 'signs', 'trailer' => '' ) );
		$out  = $this->sign( $drop );
		$gone = $this->sign( $drop, array( 'state' => 'undone' ) );
		$plan = $this->sign( $drop, array( 'state' => 'planned' ) );
		self::call( 'ZRP_Mkt', 'write_change', ZRP_Mkt::get( $drop ), 5, array( 'design' => 'two', 'promoting' => 'Widgets' ), true );
		$say = function ( int $id ) { $s = $this->row( 'zrp_signs', $id ); return array( $s['design'], $s['promoting'] ); };
		$this->assertSame( array( array( 'two', 'Widgets' ), array( 'one', '' ), array( 'two', '' ) ), array( $say( $out ), $say( $gone ), $say( $plan ) ) );
	}

	/* ── A homeowner's answer ───────────────────────────────────────────────────────────────────────────────── */

	public function test_a_homeowners_no(): void {
		$h    = 'ZRP_Sign_Homes';
		$home = array( 'plan_kind' => 'home', 'plan_project' => '01J8ZQ4T7M0000000000000001' );
		$drop = $this->place( array( 'kind' => 'signs', 'state' => 'planned', 'booked_at' => self::utc( 60 ), 'booked_by' => 5 ) );
		$pin  = $this->sign( $drop, array( 'state' => 'planned', 'lat' => null, 'lng' => null, 'plan_lat' => self::LAT, 'plan_lng' => self::LNG ) + $home );
		$up   = $this->sign( $drop, array( 'due_at' => self::utc( -86400 ) ) + $home );
		$late = $this->sign( $drop, array( 'due_at' => self::utc( 86400 ) ) + $home );
		$this->assertSame( 3, $h::asking( $drop ) );
		$this->assertSame( 'yes', self::call( $h, 'claim', $this->row( 'zrp_signs', $pin ), 'yes', 5, self::utc() ) );
		$this->assertSame( '', self::call( $h, 'claim', array( 'plan_ok' => '' ) + $this->row( 'zrp_signs', $pin ), 'yes', 5, self::utc() ), 'the second press' );
		$this->assertSame( 'planned', self::call( $h, 'claim', $this->row( 'zrp_signs', $pin ), 'no', 5, self::utc() ) );
		$this->assertSame( array( 'undone', 'no' ), array( $this->row( 'zrp_signs', $pin )['state'], $this->row( 'zrp_signs', $pin )['plan_ok'] ) );
		foreach ( array( $up, $late ) as $id ) {
			$this->assertSame( 'out', self::call( $h, 'claim', $this->row( 'zrp_signs', $id ), 'no', 5, self::utc() ) );
		}
		$this->assertSame( array( self::utc(), self::utc( 86400 ) ), array( $this->row( 'zrp_signs', $up )['due_at'], $this->row( 'zrp_signs', $late )['due_at'] ), 'due now, or as long as it was' );
		$this->assertTrue( $h::no_took( $drop ) );

		$uid = $this->person( 'Alex Reed', 'administrator' );
		$off = $this->place( array( 'kind' => 'signs', 'state' => 'undone', 'cancelled_at' => self::utc( 60 ), 'cancelled_by' => $uid, 'booked_by' => $uid, 'user_id' => $uid ) );
		$this->sign( $off, array( 'state' => 'undone', 'plan_ok' => 'no', 'plan_ok_at' => self::utc( 60 ), 'plan_where' => 'Example Street' ) + $home );
		$other = $this->place( array( 'kind' => 'signs', 'state' => 'undone', 'cancelled_at' => self::utc( 60 ), 'user_id' => $uid ) );
		$this->sign( $other, array( 'state' => 'undone', 'plan_ok' => 'no', 'plan_ok_at' => self::utc( 7200 ) ) + $home );
		$this->assertSame( array( $off ), array_map( 'intval', array_column( ZRP_Mkt::called_off_for( $uid ), 'id' ) ), 'the no that called it off, not an older one' );
		$this->assertStringContainsString( 'Example Street', ZRP_Mkt::off_by_no( ZRP_Mkt::get( $off ) ) );
		$this->assertSame( '', ZRP_Mkt::off_by_no( ZRP_Mkt::get( $other ) ) );
	}

	/* ── History ────────────────────────────────────────────────────────────────────────────────────────────── */

	/** What was done is told from the statements themselves: the row before and after, and the id a new row was given. */
	public function test_the_history_of_a_log(): void {
		global $wpdb;
		$uid = $this->person( 'Alex Reed', 'administrator' );
		$id  = ZRP_Events::run( function () use ( $wpdb, $uid ) {
			$wpdb->insert( ZRP_Mkt::t_place(), array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => $uid, 'state' => 'out', 'start_ok' => 1, 'placed_at' => self::utc(), 'promoting' => "it's \"new\" \u{1F69A}", 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
			return (int) $wpdb->insert_id;
		}, $uid );
		$this->assertGreaterThan( 0, $id, 'the watcher leaves the new id to its caller' );
		ZRP_Events::run( function () use ( $wpdb, $id ) { $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET state = 'back', end_logged_at = %s, end_by = %d WHERE id = %d AND state = 'out'", self::utc(), 6, $id ) ); }, 6, 'photo', 77 );
		ZRP_Events::run( function () use ( $wpdb, $id ) { $wpdb->query( $wpdb->prepare( 'UPDATE ' . ZRP_Mkt::t_place() . " SET state = 'back' WHERE id = %d AND state = 'out'", $id ) ); }, 6 );
		$events = $wpdb->get_results( $wpdb->prepare( 'SELECT user_id, act, via FROM ' . ZRP_Events::t() . ' WHERE placement_id = %d ORDER BY id', $id ), ARRAY_A );
		$this->assertNotEmpty( $events );
		$this->assertSame( array( (string) $uid, 'hand' ), array( $events[0]['user_id'], $events[0]['via'] ) );
		$last = end( $events );
		$this->assertSame( array( '6', 'photo' ), array( $last['user_id'], $last['via'] ), 'a statement that changed nothing is no event' );
		$this->assertCount( count( $events ), ZRP_Events::lines( $id, $uid ) );
	}

	/** When its caller lost the new id, the server is asked for it. */
	public function test_the_history_asks_for_a_lost_id(): void {
		$this->needs_server( 'LAST_INSERT_ID() of the same connection' );
		global $wpdb;
		$uid = $this->person( 'Alex Reed', 'administrator' );
		ZRP_Events::run( function () use ( $wpdb, $uid ) {
			$wpdb->insert( ZRP_Mkt::t_place(), array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => $uid, 'state' => 'out', 'start_ok' => 1, 'placed_at' => self::utc(), 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
			$wpdb->insert_id = 0;
		}, $uid );
		$this->assertSame( '1', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT placement_id) FROM ' . ZRP_Events::t() . ' WHERE user_id = %d', $uid ) ) );
	}

	/* ── A question about a photo ───────────────────────────────────────────────────────────────────────────── */

	public function test_one_question_a_photo(): void {
		global $wpdb;
		$c   = 'ZRP_See';
		$ask = function ( int $mid, array $keys ) use ( $c ) { return self::call( $c, 'ask', 'trailer', 5, $mid, array( 'at' => self::NOW ), null, $keys ); };
		$this->assertSame( 'asked', $ask( 41, array( 'big', 'small' ) )['did'] );
		$this->assertSame( 'asked', $ask( 41, array( 'big' ) )['did'] );
		$this->assertSame( '1', $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZRP_See::t_ask() . ' WHERE media_id = 41' ) );
		$a = self::call( $c, 'rows', 'SELECT * FROM {ask} WHERE media_id = %d', 41 )[0];
		$this->assertSame( array( 'big', 'small' ), self::call( $c, 'offered', $a ) );
		$busy = "UPDATE {ask} SET state = 'busy', answered_at = %s WHERE id = %d AND state = 'open'";
		$this->assertSame( 1, self::call( $c, 'write', $busy, self::utc(), (int) $a['id'] ) );
		$this->assertSame( 0, self::call( $c, 'write', $busy, self::utc(), (int) $a['id'] ), 'the second press' );
		self::call( $c, 'let_go', 5 );
		$this->assertSame( 'busy', $this->row( 'zrp_asks', (int) $a['id'] )['state'], 'somebody is at it' );
		ZRP_Mkt::$now = self::NOW + ZRP_See::BUSY_S + 60;
		self::call( $c, 'let_go', 5 );
		$this->assertSame( array( 'open', null ), array( $this->row( 'zrp_asks', (int) $a['id'] )['state'], $this->row( 'zrp_asks', (int) $a['id'] )['answered_at'] ) );
		ZRP_Mkt::$now = self::NOW + ZRP_See::ASK_S + 86400;
		ZRP_See::sweep();
		$this->assertSame( array( 'gone', 'no_answer' ), array( $this->row( 'zrp_asks', (int) $a['id'] )['state'], $this->row( 'zrp_asks', (int) $a['id'] )['answer'] ) );
		$this->assertSame( 'nothing', $ask( 41, array( 'big' ) )['did'], 'asked once' );
	}

	/* ── Zones, gate codes, a place's rules ─────────────────────────────────────────────────────────────────── */

	public function test_what_stands_in_a_zone(): void {
		$z    = $this->put( 'zrp_zones', array( 'name' => 'A zone', 'scope' => 'team', 'user_id' => 5, 'poly' => '[[39.99,-100.01],[39.99,-99.99],[40.01,-99.99],[40.01,-100.01]]', 'xmin' => -100.01, 'ymin' => 39.99, 'xmax' => -99.99, 'ymax' => 40.01, 'created_at' => self::utc(), 'updated_at' => self::utc() ) );
		$drop = $this->place( array( 'kind' => 'signs' ) );
		$this->sign( $drop );
		$this->sign( $drop, array( 'proof_ok' => 0 ) );
		$this->sign( $drop, array( 'lat' => self::LAT + 1 ) );
		$this->sign( $drop, array( 'state' => 'planned', 'lat' => null, 'lng' => null, 'plan_lat' => self::LAT, 'plan_lng' => self::LNG ) );
		$zone = ZRP_Zones::get( $z );
		$this->assertSame( array( 1, 1 ), array( ZRP_Zones::signs_out( $zone ), ZRP_Zones::planned_in( $zone ) ) );
		$this->assertSame( array( -100.01, 39.99 ), array( $zone['box']['xmin'], $zone['box']['ymin'] ) );
		$uid = $this->person( 'Alex Reed', 'administrator' );
		$this->assertSame( array( $z ), array_column( ZRP_Zones::visible( $uid ), 'id' ) );
	}

	public function test_gate_codes_on_file(): void {
		$code = function ( string $street, string $source, string $kind, string $at ) { return $this->put( 'zrp_codes', array( 'label' => 'x', 'kind' => $kind, 'street_key' => $street, 'zip' => '10001', 'sealed' => 'x', 'source' => $source, 'created_at' => $at ) ); };
		$gate = (string) ( new ReflectionClassConstant( 'ZRP_Gates', 'GATE_KINDS' ) )->getValue()[0];
		$code( 'example st', 'typed', $gate, '2026-02-01 00:00:00' );
		$code( 'example st', 'typed', $gate, '2026-01-01 00:00:00' );
		$code( 'other st', 'invoice', 'keypad', '2026-02-01 00:00:00' );
		$on = ZRP_Gates::known( array( array( 'street_key' => 'example st', 'zip' => '10001' ), array( 'street_key' => 'example st', 'zip' => '' ), array( 'street_key' => 'other st', 'zip' => '10001' ) ) );
		$this->assertSame( array( true, '2026-02' ), array( $on['example st|10001']['on_file'], $on['example st|10001']['from'] ) );
		$this->assertTrue( $on['example st|']['on_file'] );
		$this->assertFalse( $on['other st|10001']['on_file'], 'a house\'s own keypad is no gate' );
	}

	/** The lock of a run that brings codes in: one row of the options table, taken over when its request died. */
	public function test_one_run_at_a_time(): void {
		global $wpdb;
		$c    = 'ZRP_Invoice_Codes';
		$lock = 'SELECT COUNT(*) FROM ' . $wpdb->options . ' WHERE option_name = %s';
		$this->assertTrue( self::call( $c, 'lock' ) );
		$mine = new ReflectionProperty( $c, 'mine' );
		$mine->setAccessible( true );
		$first = $mine->getValue();
		$this->assertFalse( self::call( $c, 'lock' ), 'another tab' );
		self::call( $c, 'unlock' );
		$this->assertSame( '1', $this->value( $lock, $c::LOCK ), 'one that got no lock lets go of none' );
		$mine->setValue( null, $first );
		self::call( $c, 'unlock' );
		$this->assertSame( '0', $this->value( $lock, $c::LOCK ) );
		$wpdb->insert( $wpdb->options, array( 'option_name' => $c::LOCK, 'option_value' => ( time() - $c::LOCK_S - 5 ) . '.123456', 'autoload' => 'no' ) );
		$this->assertTrue( self::call( $c, 'lock' ), 'an old one is taken over' );
		self::call( $c, 'unlock' );
	}

	public function test_a_places_rules_are_queued_once(): void {
		$c = 'ZRP_Rules';
		$this->assertSame( 1, self::call( $c, 'add', 'EXAMPLE', 'queued' ) );
		$this->assertSame( 0, self::call( $c, 'add', 'EXAMPLE', 'queued' ) );
		$start = "status = 'reading', started_at = %s";
		$this->assertSame( 1, self::call( $c, 'put', 'EXAMPLE', $start, array( self::utc() ), "status = 'queued'" ) );
		$this->assertSame( 0, self::call( $c, 'put', 'EXAMPLE', $start, array( self::utc() ), "status = 'queued'" ), 'one reader' );
		$this->assertSame( 1, self::call( $c, 'put', 'EXAMPLE', "status = 'failed', error = %s", array( "It stopped, \u{1F6D1}" ), "status = 'reading' AND started_at = %s", array( self::utc() ) ) );
		$this->assertSame( "It stopped, \u{1F6D1}", ZRP_Rules::row( 'EXAMPLE' )['error'] );
	}

	/* ── Doorhangers ────────────────────────────────────────────────────────────────────────────────────────── */

	private function route( array $more = array() ): int {
		return $this->put( 'zdh_drops', $more + array( 'status' => 'in_progress', 'zip' => '10001', 'name' => 'A route', 'assigned_uid' => 5, 'created_at' => self::utc( 86400 * 5 ), 'started_at' => self::utc( 3600 ) ) );
	}

	private function house( int $drop, string $number, array $more = array() ): int {
		return $this->put( 'zdh_addresses', $more + array( 'drop_id' => $drop, 'house_number' => $number, 'street' => 'Example St', 'street_key' => 'example st', 'match_key' => $number . ' example st', 'full_address' => $number . ' Example St', 'zip' => '10001', 'lat' => self::LAT, 'lng' => self::LNG ) );
	}

	public function test_a_gate_is_reported_once(): void {
		$drop = $this->route();
		$this->put( 'zdh_streets', array( 'drop_id' => $drop, 'street' => 'Example St', 'street_key' => 'example st', 'zip' => '10001' ) );
		$old  = $this->route( array( 'status' => 'done', 'drop_date' => null, 'finished_at' => '2026-02-03 11:00:00' ) );
		$this->put( 'zdh_streets', array( 'drop_id' => $old, 'street' => 'Example St', 'street_key' => 'example st', 'zip' => '10001' ) );
		$older = $this->route( array( 'status' => 'done', 'drop_date' => '2026-01-01', 'finished_at' => '2026-02-09 11:00:00' ) );
		$this->put( 'zdh_streets', array( 'drop_id' => $older, 'street' => 'Example St', 'street_key' => 'example st', 'zip' => '10001' ) );
		$say  = array( 'uid' => 5, 'drop_id' => $drop, 'kind' => 'locked', 'streets' => array( array( 'street_key' => 'example st', 'zip' => '10001' ) ), 'lat' => 40.0, 'lng' => -100.0 );
		$this->assertSame( 1, ZDH_Gates::report( $say )['saved'] );
		$this->assertSame( 0, ZDH_Gates::report( $say )['saved'], 'the same report a moment later' );
		$this->assertSame( 1, ZDH_Gates::report( array( 'kind' => 'open' ) + $say )['saved'] );
		$s = ZDH_Gates::status( $say['streets'], 5 )['streets'][0];
		$this->assertSame( array( 'open', '2026-02-03' ), array( $s['report']['kind'], $s['walked'] ), 'the newest report; a route\'s own day before the day it was finished' );
	}

	public function test_a_no_soliciting_sign(): void {
		$drop = $this->route();
		$one  = $this->house( $drop, '12' );
		$two  = $this->house( $drop, '24', array( 'lat' => self::LAT + 0.01, 'delivered_at' => self::utc() ) );
		$r    = ZDH_NoSolicit::add( array( 'drop_id' => $drop, 'address_id' => $two, 'uid' => 5, 'lat' => self::LAT, 'lng' => self::LNG, 'acc' => 5 ) );
		$this->assertSame( array( 'house', false, $two ), array( $r['resolved'], $r['already'], $r['address_id'] ) );
		$this->assertSame( array( '0', null ), array( $this->row( 'zdh_addresses', $two )['delivered'], $this->row( 'zdh_addresses', $two )['delivered_at'] ) );
		$this->assertTrue( ZDH_NoSolicit::add( array( 'drop_id' => $drop, 'address_id' => $two, 'uid' => 6 ) )['already'] );
		$this->assertSame( $one, ZDH_NoSolicit::add( array( 'drop_id' => $drop, 'uid' => 5, 'lat' => self::LAT, 'lng' => self::LNG ) )['address_id'], 'the nearest house' );
		$this->assertFalse( ZDH_NoSolicit::undo( array( 'drop_id' => $drop, 'address_id' => $two, 'uid' => 6 ) )['removed'], 'somebody else\'s press' );
		$this->assertTrue( ZDH_NoSolicit::undo( array( 'drop_id' => $drop, 'address_id' => $two, 'uid' => 5 ) )['removed'] );
		$this->assertCount( 1, ZDH_NoSolicit::keys() );
	}

	public function test_the_routes_a_list_shows(): void {
		ZDH_Mkt::$now = self::NOW;
		$walk = $this->route();
		$this->house( $walk, '12', array( 'delivered' => 1, 'delivered_at' => self::utc( 1800 ), 'walk' => 1 ) );
		$this->house( $walk, '14', array( 'delivered' => 0, 'walk' => 2, 'lat' => self::LAT + 0.001 ) );
		$plan = $this->route( array( 'status' => 'planned', 'assigned_uid' => 6 ) );
		$done = $this->route( array( 'status' => 'done', 'quantity' => 30, 'finished_at' => self::utc( 86400 ) ) );
		$day  = $this->route( array( 'status' => 'done', 'quantity' => null, 'finished_at' => null, 'drop_date' => '2026-03-01' ) );
		$this->route( array( 'status' => 'done', 'finished_at' => self::utc( 86400 * 60 ) ) );
		$ids  = function ( bool $own ) { return array_map( 'intval', array_column( ZDH_Mkt::rows_for( 5, 30, $own ), 'id' ) ); };
		$this->assertSame( array( $day, $done, $plan, $walk ), $ids( false ) );
		$this->assertSame( array( $day, $done, $walk ), $ids( true ) );
		$hung = array_column( ZDH_Mkt::rows_for( 5, 30, false ), 'hung', 'id' );
		$this->assertSame( 1, $hung[ $walk ] );
		$areas = self::call( 'ZDH_Mkt', 'walk_areas', $walk );
		$this->assertSame( array( 1, 2 ), array_keys( $areas ) );
		$this->assertSame( array( self::NOW - 1800, 0 ), array( $areas[1]['t0'], $areas[2]['t0'] ), 'a house not hung has no time' );
	}
}
