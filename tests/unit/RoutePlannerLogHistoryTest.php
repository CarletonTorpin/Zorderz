<?php
/**
 * Route Planner: every log, change and undo keeps its history.
 *
 *   - One row per change, with who, how and which photo; never changed, never removed, an undo recorded beside what it undid.
 *   - What another request changes meanwhile is not taken for this one's, and a write that changed nothing, failed or was
 *     emptied by another filter is no event.
 *   - A photo is its taker's act, whoever's request found it.
 *   - Watching a write leaves it, and what the database said about it, exactly as it was.
 *   - Only the admin tier reads it.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';

final class RoutePlannerLogHistoryTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const BO    = ZDZ_Test_Rpl::BO;
	const OWNER = ZDZ_Test_Rpl::OWNER;

	protected function setUp(): void { ZDZ_Test_Rpl::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	private function db(): ZDZ_Test_Rpl_DB { return $GLOBALS['wpdb']; }

	/** The words the admin tier reads on a log's card, newest first. */
	private function words( $pid ): array { return array_map( function ( $l ) { return trim( $l['what'] . ' ' . $l['who'] ); }, ZRP_Events::lines( $pid, self::OWNER ) ); }

	/* ── what is recorded ──────────────────────────────────────────────────────── */

	public function test_a_trailers_whole_story(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$in = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_start', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'trailer' => 'demo' ) );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::be( self::OWNER );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => 1 ) );
		$out = ZDZ_Test_Rpl::shoot( self::OWNER, 1, 'trailer_end', 40.01, -90.0 );
		$this->assertSame( array( 'logged hand 8 0 0', "photo hand 8 0 $in", 'trailer:demo hand 8 0 0', 'pickup_pressed hand 3 0 0', "picked_up hand 3 0 $out" ), ZDZ_Test_Rpl::history() );
		$this->assertSame( array( 'Picked up OO', 'Pick up pressed OO', 'Trailer changed to Demo trailer AE', 'Photo added AE', 'Logged AE' ), $this->words( 1 ) );
		$this->assertSame( 'today 4:02 pm', ZRP_Events::lines( 1, self::OWNER )[0]['when'] );
	}

	public function test_a_drops_whole_story(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$a = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'sign', 40.0, -90.0 );
		$b = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'sign', 40.001, -90.0 );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'got' ) );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'out' ) );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 2, 'act' => 'missing' ) );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'home' ) );
		$this->assertSame(
			array( 'logged hand 8 0 0', "sign_logged hand 8 1 $a", "sign_logged hand 8 2 $b", 'sign_picked_up hand 8 1 0', 'sign_put_back hand 8 1 0', 'sign_missing hand 8 2 0' ),
			ZDZ_Test_Rpl::history(), 'an answer about a home is not a change to the log'
		);
		$this->assertSame( array( 'Sign 2 reported missing AE', 'Sign 1 back out (undone) AE', 'Sign 1 picked up AE', 'Sign 2 logged AE', 'Sign 1 logged AE', 'Logged AE' ), $this->words( 1 ) );
	}

	public function test_an_undo_is_recorded_and_the_log_stays_findable_for_a_week(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_start', 40.0, -90.0 );
		ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => 1 ) );
		$this->assertSame( 'undone hand 8 0 0', ZDZ_Test_Rpl::history()[2] );
		$u = ZRP_Events::undone_list( self::OWNER );
		$this->assertCount( 1, $u['items'] );
		$x = $u['items'][0];
		$this->assertSame( array( 1, 'Big trailer', 'AE', 'AE', true, false ), array( $x['id'], $x['title'], $x['who'], $x['by'], $x['by_self'], $u['more'] ) );
		$this->assertSame( array( 'Undone', 'Photo added', 'Logged' ), array_column( $x['history'], 'what' ) );
		$this->assertSame( array( 1 ), array_column( ZRP_Mkt::listing( self::OWNER )['undone'], 'id' ) );
		ZDZ_Test_Rpl::later( ( ZRP_Events::UNDONE_DAYS + 1 ) * 86400 );
		$this->assertSame( array(), ZRP_Events::undone_list( self::OWNER )['items'] );
		$this->assertCount( 3, ZDZ_Test_Rpl::history(), 'the history itself stays' );
	}

	public function test_only_the_admin_tier_reads_it(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		foreach ( array( self::ANN, self::BO, ZDZ_Test_Rpl::DEVICE, ZDZ_Test_Rpl::PV, 0 ) as $u ) {
			$this->assertSame( array(), ZRP_Events::lines( 1, $u ) );
			$this->assertSame( array(), ZRP_Events::undone_list( $u )['items'] );
		}
		$this->assertArrayNotHasKey( 'history', ZDZ_Test_Rpl::item( 1, self::ANN ) );
		$this->assertSame( 'Logged', ZDZ_Test_Rpl::item( 1, self::OWNER )['history'][0]['what'] );
	}

	public function test_a_wrapped_route_answers_the_admin_tier_with_the_history_it_just_wrote(): void {
		ZDZ_Test_Rpl::be( self::OWNER );
		$cb = ZRP_Events::wrap( function ( $req ) {
			$GLOBALS['wpdb']->insert( ZRP_Mkt::t_place(), array( 'kind' => 'signs', 'user_id' => 3, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) );
			return array( 'item' => array( 'id' => 1 ), 'list' => array( 'items' => array( array( 'id' => 1 ) ) ) );
		} );
		$r = $cb( new ZDZ_Test_Rpl_Request() );
		$this->assertSame( 'Logged', $r['item']['history'][0]['what'] );
		$this->assertSame( 'Logged', $r['list']['items'][0]['history'][0]['what'] );
		$this->assertSame( array(), $r['undone'] );
		ZDZ_Test_Rpl::be( self::ANN );
		$r = $cb( new ZDZ_Test_Rpl_Request() );
		$this->assertSame( array( 'item' => array( 'id' => 1 ), 'list' => array( 'items' => array( array( 'id' => 1 ) ) ) ), $r, 'anyone else: as the route gave it' );
	}

	/* ── who and how ───────────────────────────────────────────────────────────── */

	public function test_a_photo_found_by_someone_elses_request_is_its_takers(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$p = ZRP_Mkt::get( 1 );
		ZDZ_Test_Rpl::post( 'rest_captures', array( 'id' => 1, 'role' => 'sign', 'uids' => array( 'capture-0001' ) ) );
		$mid = ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0, array( 'uid' => 'capture-0001' ) );
		ZRP_Events::run( function () { ZRP_Mkt::reconcile( ZRP_Mkt::get( 1 ) ); }, self::OWNER );
		$this->assertSame( "sign_logged hand 8 1 $mid", ZDZ_Test_Rpl::history()[1] );
	}

	public function test_how_a_change_came_is_kept(): void {
		$make = function () { $GLOBALS['wpdb']->insert( ZRP_Mkt::t_place(), array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => 8, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) ); };
		ZRP_Events::run( $make, self::ANN, 'photo', 41 );
		ZRP_Events::run( $make, self::ANN, 'answer', 42 );
		ZRP_Events::run( $make, self::ANN, 'made up' );
		ZDZ_Test_Rpl::be( 0 );
		$make();
		ZRP_Events::flush();
		$this->assertSame( array( 'logged photo 8 0 41', 'logged answer 8 0 42', 'logged hand 8 0 0', 'logged system 0 0 0' ), ZDZ_Test_Rpl::history() );
		$this->assertSame( array( 'Logged (by the system)' ), $this->words( 4 ) );
		$this->assertSame( array( 'Logged (from a photo) AE' ), $this->words( 1 ) );
	}

	public function test_a_run_inside_a_run_is_the_outer_ones(): void {
		$p = ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		ZRP_Events::run( function () {
			ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ); }, self::BO, 'photo', 9 );
		}, self::OWNER );
		$this->assertSame( 'undone hand 3 0 0', ZDZ_Test_Rpl::history()[1] );
	}

	public function test_a_words_change_when_a_photo_was_read_wrong(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$cb  = ZRP_Events::wrap( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ); return array(); }, 'hand', 'seen' );
		$cb( new ZDZ_Test_Rpl_Request( array( 'do' => 'not' ) ) );
		$this->assertSame( 'not_a_sign hand 8 0 0', ZDZ_Test_Rpl::history()[1] );
	}

	/* ── what is not ───────────────────────────────────────────────────────────── */

	public function test_a_write_that_changed_nothing_or_failed_is_no_event(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'out' ), array( 'id' => 1 ) ); }, self::ANN );
		ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 99 ) ); }, self::ANN );
		$this->db()->fail = '/^UPDATE wp_zrp_placements/';
		ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ); }, self::ANN );
		$this->db()->fail = '';
		$this->assertSame( array( 'logged hand 8 0 0' ), ZDZ_Test_Rpl::history() );
	}

	public function test_a_log_made_and_taken_back_in_one_go_was_never_one(): void {
		ZRP_Events::run( function () {
			$GLOBALS['wpdb']->insert( ZRP_Mkt::t_place(), array( 'kind' => 'signs', 'user_id' => 8, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) );
			$GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) );
		}, self::ANN );
		$this->assertSame( array(), ZDZ_Test_Rpl::history() );
	}

	public function test_what_another_request_changes_meanwhile_is_not_this_ones(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		ZRP_Events::run( function () {
			$GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'promoting' => 'Rug cleaning' ), array( 'id' => 1 ) );
			$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone', end_logged_at = '2026-01-05 16:00:00' WHERE id = 1" );
		}, self::ANN );
		$this->assertSame( array( 'logged hand 8 0 0' ), ZDZ_Test_Rpl::history(), 'only the columns this request set count' );
		// the row is undone by someone else between this request's reading and its own UPDATE, which then matches nothing
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$this->db()->race = function ( $sql, $db ) { if ( 0 === strpos( $sql, 'UPDATE wp_zrp_placements SET state' ) ) { $db->race = null; $db->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = 2" ); } };
		ZRP_Events::run( function () { $GLOBALS['wpdb']->query( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = 2 AND state = 'out'" ); }, self::BO );
		$this->assertSame( array( 'logged hand 8 0 0', 'logged hand 8 0 0' ), ZDZ_Test_Rpl::history() );
	}

	public function test_the_value_kept_is_the_one_this_request_set(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		ZRP_Events::run( function () {
			$GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) );
			$GLOBALS['wpdb']->get_var( 'SELECT 1' );
			$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET state = 'out' WHERE id = 1" );
		}, self::ANN );
		$this->assertSame( 'undone hand 8 0 0', ZDZ_Test_Rpl::history()[1], 'someone else putting it back is their change, not the end of this one' );
	}

	public function test_a_write_another_filter_empties_was_never_sent(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$shut = true;
		ZDZ_Test_Rpl::filter( 'query', function ( $sql ) use ( &$shut ) {
			$sql = ZRP_Events::observe( $sql );
			return ZRP_Events::sealed( $shut && 0 === strpos( $sql, 'UPDATE wp_zrp_placements' ) ? '' : $sql );
		} );
		ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ); }, self::ANN );
		$this->assertSame( array( 'logged hand 8 0 0' ), ZDZ_Test_Rpl::history() );
		$shut = false;
		ZRP_Events::run( function () { $GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ); }, self::ANN );
		$this->assertSame( 'undone hand 8 0 0', ZDZ_Test_Rpl::history()[1] );
	}

	public function test_nothing_is_watched_before_the_table_is_there_or_on_the_accounts_own_test_logs(): void {
		$GLOBALS['zdz_test_options']['zrp_db_version'] = '1.0.0';
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$GLOBALS['zdz_test_options']['zrp_db_version'] = '1.1.0';
		ZRP_Mkt::$pv = true;
		ZRP_Events::run( function () { $GLOBALS['wpdb']->insert( ZRP_Mkt::t_place(), array( 'kind' => 'signs', 'user_id' => 12, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) ); }, ZDZ_Test_Rpl::PV );
		ZRP_Mkt::$pv = false;
		$this->assertSame( '1', $this->db()->get_var( 'SELECT COUNT(*) FROM wp_zrp_pv_placements' ) );
		$this->assertSame( array(), ZDZ_Test_Rpl::history() );
	}

	/* ── the caller is left as it was ──────────────────────────────────────────── */

	public function test_what_the_database_said_about_a_write_is_the_callers(): void {
		ZRP_Events::run( function () {
			$db = $GLOBALS['wpdb'];
			$ok = $db->insert( ZRP_Mkt::t_place(), array( 'kind' => 'signs', 'user_id' => 8, 'state' => 'out', 'created_at' => ZRP_Mkt::utc(), 'updated_at' => ZRP_Mkt::utc() ) );
			$this->assertSame( array( 1, 1, 1, '' ), array( $ok, $db->insert_id, $db->rows_affected, $db->last_error ) );
			$n = $db->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) );
			$this->assertSame( array( 1, 1, '' ), array( $n, $db->rows_affected, $db->last_error ) );
			$this->assertStringStartsWith( 'UPDATE wp_zrp_placements', $db->last_query );
			$this->assertSame( 0, $db->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) ) );
		}, self::ANN );
		$this->assertSame( array(), $this->db()->last_result );
	}

	public function test_a_history_that_cannot_be_kept_never_stops_the_log(): void {
		$this->db()->fail = '/wp_zrp_events/';
		$it = ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$this->assertSame( 'incomplete', $it['status'] );
		$this->db()->fail = '';
		$this->assertSame( array(), ZDZ_Test_Rpl::history() );
	}

	public function test_an_exception_inside_a_run_still_reaches_its_caller_with_its_writes_kept(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		try {
			ZRP_Events::run( function () {
				$GLOBALS['wpdb']->update( ZRP_Mkt::t_place(), array( 'state' => 'undone' ), array( 'id' => 1 ) );
				throw new RuntimeException( 'stop' );
			}, self::ANN );
			$this->fail( 'the exception was swallowed' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'stop', $e->getMessage() );
		}
		$this->assertSame( 'undone hand 8 0 0', ZDZ_Test_Rpl::history()[1] );
	}

	/* ── reading a statement ───────────────────────────────────────────────────── */

	public function test_a_statements_parts_are_found_outside_quotes_and_brackets(): void {
		$p = ZRP_Events::parts( "UPDATE t SET `a` = 'x WHERE y', b = IF( c = 1, 2, 3 ), d = 'it\\'s, e = 1' WHERE id = 4 AND f = ')' ORDER BY id LIMIT 2" );
		$this->assertSame( array( "id = 4 AND f = ')' ORDER BY id LIMIT 2", true, array( 'a', 'b', 'd' ) ), array( $p['where'], $p['limit'], $p['cols'] ) );
		$p = ZRP_Events::parts( "UPDATE t SET a = 'don''t', b = ( SELECT x FROM y WHERE z = 1 ) WHERE id IN ( SELECT q FROM r WHERE s = 2 LIMIT 1 )" );
		$this->assertSame( array( 'id IN ( SELECT q FROM r WHERE s = 2 LIMIT 1 )', false, array( 'a', 'b' ) ), array( $p['where'], $p['limit'], $p['cols'] ) );
		$this->assertSame( array(), ZRP_Events::parts( 'DELETE FROM t WHERE id = 1' )['cols'] );
		foreach ( array( 'UPDATE t SET a = 1', "UPDATE t SET a = 'x WHERE id = 1", 'UPDATE t SET a = ( 1 WHERE id = 1', '' ) as $no ) {
			$this->assertNull( ZRP_Events::parts( $no ), $no );
		}
	}

	public function test_what_changed_is_named_once_and_only_when_it_did(): void {
		$p = array( 'state' => 'out', 'kind' => 'trailer', 'trailer' => 'big', 'start_media' => 0, 'end_media' => 0, 'end_logged_at' => null, 'cancelled_at' => null, 'see_start' => 0, 'see_end' => 0 );
		$act = function ( array $was, array $is ) use ( $p ) { return array_column( ZRP_Events::place_acts( $was + $p, $is + $p ), 0 ); };
		$this->assertSame( array(), $act( array(), array() ) );
		$this->assertSame( array( 'dropped_off' ), $act( array( 'state' => 'planned' ), array( 'start_media' => 5 ) ) );
		$this->assertSame( array( 'started' ), $act( array( 'state' => 'planned', 'kind' => 'signs' ), array( 'kind' => 'signs' ) ) );
		$this->assertSame( array( 'back_to_booked' ), $act( array(), array( 'state' => 'planned' ) ) );
		$this->assertSame( array( 'called_off' ), $act( array( 'state' => 'planned' ), array( 'state' => 'undone', 'cancelled_at' => 'x' ) ) );
		$this->assertSame( array( 'pickup_undone' ), $act( array( 'state' => 'back' ), array() ) );
		$this->assertSame( array( 'confirmed' ), $act( array( 'see_start' => 1 ), array( 'see_start' => 2 ) ) );
		$this->assertSame( array( 'trailer:trailer_of_forty_letters_and_not_one_more' ), $act( array(), array( 'trailer' => 'trailer_of_forty_letters_and_not_one_more' ) ), 'a whole vehicle key fits' );
		$s = array( 'state' => 'out', 'media_id' => 0, 'see' => 0, 'see_media' => 0 );
		$act = function ( $was, array $is ) use ( $s ) { return array_column( ZRP_Events::sign_acts( null === $was ? null : $was + $s, $is + $s ), 0 ); };
		$this->assertSame( array(), $act( null, array( 'state' => 'planned' ) ), 'a booked pin is not recorded, only its placing' );
		$this->assertSame( array( 'sign_placed' ), $act( array( 'state' => 'planned' ), array( 'media_id' => 7 ) ) );
		$this->assertSame( array( 'sign_photo' ), $act( array(), array( 'media_id' => 7 ) ) );
		$this->assertSame( array( 'not_a_sign' ), $act( array( 'media_id' => 7 ), array( 'state' => 'undone', 'see_media' => 7, 'media_id' => 0 ) ) );
		$this->assertSame( array(), $act( array( 'state' => 'planned' ), array( 'state' => 'undone' ) ), 'a pin left off is no sign undone' );
	}
}
