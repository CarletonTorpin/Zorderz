<?php
/**
 * Route Planner: a person's own photo of a yard sign or a trailer becomes their log.
 *
 *   - Only as the person who took it, once, while the use is On, and only when the photo proves it; each refusal by name.
 *   - A yard sign: never one that stands here already, stood here then, or was said not to be ours.
 *   - A trailer: picked up only when the photo can be of one trailer alone, read well, away from where it stands.
 *   - Not sure: one question, to that person alone; nothing changes until they answer, and it goes by itself.
 *   - Everything logged is taken back with one press, its history kept.
 *
 * Bookings, the reader's own run and the locks are in test-route-planner-photo-logs.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-photos.php';

final class RoutePlannerPhotoLogsTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const BO    = ZDZ_Test_Rpl::BO;
	const OWNER = ZDZ_Test_Rpl::OWNER;

	protected function setUp(): void { ZDZ_Test_Rpp::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	private function db(): ZDZ_Test_Rpl_DB { return $GLOBALS['wpdb']; }
	private function drops( $uid = self::ANN ): int { return (int) $this->db()->get_var( "SELECT COUNT(*) FROM wp_zrp_placements WHERE kind = 'signs' AND state <> 'undone' AND user_id = " . $uid ); }

	/** A photo of a sign by Ann, read at once: what the reader was told, and the photo. */
	private function sign_photo( $lat, $lng, $minutes = 0, array $more = array(), $uid = self::ANN ): array {
		$mid = ZDZ_Test_Rpp::photo( $uid, $lat, $lng, $minutes, $more );
		return array( ZDZ_Test_Rpp::read( 'sign', $mid, $uid ), $mid );
	}

	/* ── a yard sign ───────────────────────────────────────────────────────────── */

	public function test_a_photo_of_a_sign_is_logged_as_its_taker_and_waits_for_them(): void {
		ZDZ_Test_Rpl::roads();
		ZDZ_Test_Rpl::be( 0 );
		list( $did, $mid ) = $this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 'logged', $did );
		$this->assertSame( 0, get_current_user_id(), 'whoever was signed in before is put back' );
		$p = ZRP_Mkt::get( 1 );
		$s = ZRP_Mkt::sign( 1 );
		$this->assertSame( array( '8', 'signs', 'out', '1' ), array( $p['user_id'], $p['kind'], $p['state'], $p['see_start'] ) );
		$this->assertSame( array( (string) $mid, '1', '1', '40', '-90', 'Example Pkwy & Model Rd', '2026-01-05 18:00:00', '2026-02-02 18:00:00' ), array( $s['media_id'], $s['proof_ok'], $s['see'], $s['lat'], $s['lng'], $s['where_text'], $s['placed_at'], $s['due_at'] ) );
		$this->assertSame( array( "logged photo 8 0 $mid", "sign_logged photo 8 1 $mid" ), ZDZ_Test_Rpl::history(), 'its history says it came from a photo, and whose' );
		$it = ZDZ_Test_Rpl::item( 1 );
		$this->assertSame( array( 'what' => 'signs', 'n' => 1, 'sign' => 1, 'line' => 'Logged from your photo, not confirmed yet.' ), $it['see'] );
		$this->assertTrue( $it['can']['seen'] );
		$this->assertSame( 1, $it['signs'][0]['see'] );
		$this->assertStringContainsString( 'zdz_media=' . $mid . '&', $it['thumb'] );
		$this->assertStringContainsString( 's=thumb', $it['thumb'] );
		$this->assertSame( 'Logged from a photo, not confirmed yet.', ZDZ_Test_Rpl::item( 1, self::OWNER )['see']['line'], 'it is "your photo" to its taker alone' );
		$hand = ZRP_Mkt::get( ZDZ_Test_Rpl::log( self::ANN, 'signs' )['id'] );
		$this->assertSame( array( $hand['design'], $hand['promoting'] ), array( $p['design'], $p['promoting'] ), 'the design and the words Log yard signs gives' );
	}

	public function test_signs_join_by_when_their_photos_were_taken_not_when_they_were_read(): void {
		$first = ZDZ_Test_Rpp::photo( self::ANN, 40.0, -90.0 );
		$next  = ZDZ_Test_Rpp::photo( self::ANN, 40.01, -90.0, -170 );
		$late  = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0, -340 );
		ZDZ_Test_Rpl::later( 2 * 86400 );   // all three read two days on
		$this->assertSame( array( 'logged', 'joined', 'joined' ), array( ZDZ_Test_Rpp::read( 'sign', $first, self::ANN ), ZDZ_Test_Rpp::read( 'sign', $next, self::ANN ), ZDZ_Test_Rpp::read( 'sign', $late, self::ANN ) ), 'within 3 hours of any sign of the drop' );
		$other = ZDZ_Test_Rpp::photo( self::ANN, 40.03, -90.0, -2 * 1440 + 200 );
		$this->assertSame( 'logged', ZDZ_Test_Rpp::read( 'sign', $other, self::ANN ), 'more than 3 hours from every one: a new drop' );
		$this->assertSame( 2, $this->drops() );
		$this->assertSame( array( '3', '1' ), $this->db()->get_col( 'SELECT COUNT(*) FROM wp_zrp_signs GROUP BY placement_id ORDER BY placement_id' ) );
	}

	public function test_a_drop_someone_logged_by_hand_is_never_joined(): void {
		$pid = ZDZ_Test_Rpl::log( self::ANN, 'signs' )['id'];
		ZDZ_Test_Rpl::shoot( self::ANN, $pid, 'sign', 40.0, -90.0 );
		$this->assertSame( 'logged', $this->sign_photo( 40.01, -90.0 )[0] );
		$this->assertSame( 2, $this->drops() );
		$this->assertSame( 'logged', $this->sign_photo( 40.02, -90.0, 0, array(), self::BO )[0], 'nor anyone else\'s' );
		$this->assertSame( 1, $this->drops( self::BO ) );
	}

	public function refusals(): array {
		return array(
			'someone else\'s photo'                 => array( 'nothing/not_theirs', array(), array( 'user_id' => self::BO ) ),
			'a photo moved to them by an administrator' => array( 'nothing/not_theirs', array( 'moved' => self::BO ) ),
			'no place in it'                        => array( 'nothing/no_place', array( 'lat' => null ) ),
			'the photo check does not count it'     => array( 'nothing/no_proof', array( 'more' => array( 'verdict' => 'edited' ) ) ),
			'it does not say when it was taken'     => array( 'nothing/no_time', array( 'more' => array( 'captured_at' => null ) ) ),
			'more than 7 days old'                  => array( 'nothing/old', array( 'minutes' => - 7 * 1440 - 1 ) ),
			'the shared device'                     => array( 'nothing/not_allowed', array( 'uid' => ZDZ_Test_Rpl::DEVICE ) ),
			'an account in Privacy View'            => array( 'nothing/not_allowed', array( 'uid' => ZDZ_Test_Rpl::PV ) ),
			'someone without the app'               => array( 'nothing/not_allowed', array( 'uid' => 77 ) ),
			'no such photo'                         => array( 'nothing/no_photo', array(), array( 'media' => 999 ) ),
			'a use that is not one'                 => array( 'nothing/ask', array(), array( 'use' => 'paper' ) ),
			'nobody\'s photo'                       => array( 'nothing/ask', array(), array( 'user_id' => 0 ) ),
		);
	}

	/** @dataProvider refusals */
	public function test_each_refusal_writes_nothing( $want, array $photo, array $ask = array() ): void {
		$GLOBALS['zdz_test_user_roles'][77] = array( 'zdz_mfg' );
		$uid = $photo['uid'] ?? self::ANN;
		$mid = ZDZ_Test_Rpp::photo( $uid, array_key_exists( 'lat', $photo ) ? $photo['lat'] : 40.0, -90.0, $photo['minutes'] ?? 0, $photo['more'] ?? array() );
		if ( isset( $photo['moved'] ) ) {
			$meta = json_decode( ZDZ_Test_Rpl::media( $mid )['meta_json'], true ) + array( 'uploaded_by' => $photo['moved'] );
			$this->db()->update( 'wp_zdz_user_media', array( 'meta_json' => json_encode( $meta ) ), array( 'id' => $mid ) );
		}
		$ask += array( 'use' => 'sign', 'media' => $mid, 'user_id' => $uid );
		$this->assertSame( $want, ZDZ_Test_Rpp::read( $ask['use'], $ask['media'], $ask['user_id'] ) );
		$this->assertSame( array( '0', '0', '0' ), array( $this->db()->get_var( 'SELECT COUNT(*) FROM wp_zrp_placements' ), $this->db()->get_var( 'SELECT COUNT(*) FROM wp_zrp_signs' ), $this->db()->get_var( 'SELECT COUNT(*) FROM wp_zrp_asks' ) ) );
	}

	public function test_nothing_is_done_unless_the_use_is_on(): void {
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.0, -90.0 );
		foreach ( array( array(), array( 'sign' => 'off' ), array( 'sign' => 'watch' ), array( 'sign' => 'watch', 'trailer' => 'on' ) ) as $uses ) {
			$GLOBALS['zdz_test_options']['zml_see_uses'] = $uses;
			$this->assertSame( 'nothing/off', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
		}
		$this->assertSame( 0, $this->drops() );
		$GLOBALS['zdz_test_options']['zml_see_uses'] = array( 'sign' => 'on' );
		$this->assertSame( 'logged', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
	}

	public function test_another_apps_answer_is_left_alone_and_the_test_logs_tables_are_never_written(): void {
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.0, -90.0 );
		$ask = array( 'use' => 'sign', 'media' => $mid, 'user_id' => self::ANN );
		$this->assertSame( array( 'did' => 'logged', 'why' => 'x' ), ZRP_See::on_read( array( 'did' => 'logged', 'why' => 'x' ), $ask ) );
		ZRP_Mkt::$pv = true;
		$this->assertSame( 'nothing/pv', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
		ZRP_Mkt::$pv = false;
		$this->assertSame( array( 'did' => 'nothing', 'why' => 'ask' ), ZRP_See::on_read( null, 'not a question' ) );
		$this->assertSame( 0, $this->drops() );
	}

	public function test_a_photo_logs_once(): void {
		list( , $mid ) = $this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 'nothing/once', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ), 'asked again' );
		ZDZ_Test_Rpp::seen( self::ANN, 1, 'not', array( 'sign' => 1 ) );
		ZDZ_Test_Rpl::later( 86400 );
		$this->assertSame( 'nothing/once', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ), 'and after its log was taken back' );
		$this->assertSame( 0, $this->drops() );
	}

	public function test_a_photo_already_on_a_log_is_not_used_again(): void {
		$pid = ZDZ_Test_Rpl::log( self::ANN, 'signs' )['id'];
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, $pid, 'sign', 40.0, -90.0, array( 'acc' => 6 ) );
		$this->assertSame( 'nothing/used', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
	}

	public function test_a_sign_that_stands_here_already_is_nothing_new_whoever_logged_it(): void {
		$this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0001, -90.0, 1 )[0], '11 m from it' );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0001, -90.0, 1, array(), self::BO )[0] );
		$this->assertSame( 'joined', $this->sign_photo( 40.0004, -90.0, 1 )[0], '44 m from it: another sign' );
		ZDZ_Test_Rpp::bare_sign( self::BO, 40.1, -90.0 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.1, -90.0, 1 )[0], 'one that still waits for its photo stands too' );
	}

	public function test_a_photo_read_late_never_logs_a_sign_that_is_gone(): void {
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.00005, -90.0, 30 );
		$pid = ZDZ_Test_Rpl::log( self::BO, 'signs' )['id'];
		ZDZ_Test_Rpl::shoot( self::BO, $pid, 'sign', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'got' ) );
		$this->assertSame( 'nothing/already_logged', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ), 'it stood here when the photo was taken' );
		$this->assertSame( 'logged', $this->sign_photo( 40.00005, -90.0, 1 )[0], 'a photo from after it was picked up is a new one' );
	}

	public function test_a_drop_someone_removed_leaves_its_corner_free(): void {
		list( $pid ) = ZDZ_Test_Rpp::bare_sign( self::BO, 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $pid ) );
		$this->assertSame( 'logged', $this->sign_photo( 40.0, -90.0 )[0] );
	}

	public function test_what_was_said_not_to_be_ours_is_not_logged_again_for_a_few_hours(): void {
		$this->sign_photo( 40.0, -90.0 );
		$twin = ZDZ_Test_Rpp::photo( self::ANN, 40.0001, -90.0, 1 );   // the next frame
		$this->assertSame( 'ok', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'not', array( 'sign' => 1 ) ) ) );
		$this->assertSame( 'nothing/not_ours', ZDZ_Test_Rpp::read( 'sign', $twin, self::ANN ) );
		ZDZ_Test_Rpl::later( 5 * 3600 );
		$this->assertSame( 'logged', $this->sign_photo( 40.0, -90.0 )[0], 'the corner itself is not lost' );
	}

	public function test_a_drop_a_photo_made_and_its_person_undid_is_not_made_again_by_the_next_frame(): void {
		$this->sign_photo( 40.0, -90.0 );
		$twin = ZDZ_Test_Rpp::photo( self::ANN, 40.0, -90.0, 1 );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => 1 ) );
		$this->assertSame( 'nothing/not_ours', ZDZ_Test_Rpp::read( 'sign', $twin, self::ANN ) );
	}

	public function test_the_days_limit_and_a_full_drop(): void {
		$day = 'zrp_mkt_n_' . self::ANN . '_20260105';
		$GLOBALS['zdz_test_transients'][ $day ] = ZRP_Mkt::MAX_LOGS;
		$this->assertSame( 'nothing/enough', $this->sign_photo( 40.0, -90.0 )[0], 'as Log yard signs would refuse' );
		$GLOBALS['zdz_test_transients'][ $day ] = 0;
		$this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 1, $GLOBALS['zdz_test_transients'][ $day ], 'and it counts' );
		for ( $i = 1; $i < ZRP_Mkt::MAX_SIGNS; $i++ ) {
			$this->db()->insert( 'wp_zrp_signs', array( 'placement_id' => 1, 'n' => $i + 1, 'state' => 'out', 'placed_at' => '2026-01-05 18:00:00', 'created_at' => '2026-01-05 18:00:00', 'updated_at' => '2026-01-05 18:00:00' ) );
		}
		$this->assertSame( 'logged', $this->sign_photo( 40.01, -90.0 )[0], 'a full drop is not joined' );
	}

	public function test_a_site_with_no_designs_and_nothing_to_promote_still_logs(): void {
		$GLOBALS['zdz_test_options']['zrp_sign_designs'] = array();
		ZDZ_Test_Rpl::set( 'trailer_signs', '' );
		$this->assertSame( 'logged', $this->sign_photo( 40.0, -90.0 )[0] );
		$this->assertSame( array( '', '' ), array( ZRP_Mkt::get( 1 )['design'], ZRP_Mkt::get( 1 )['promoting'] ) );
	}

	public function test_work_that_fails_half_way_leaves_nothing_half_made(): void {
		$this->db()->fail = '/^INSERT INTO `wp_zrp_signs`/';
		list( $did, $mid ) = $this->sign_photo( 40.0, -90.0 );
		$this->db()->fail = '';
		$this->assertSame( 'nothing/used', $did );
		$this->assertSame( 0, $this->drops(), 'the drop made for it is taken back' );
		$this->assertSame( array(), ZDZ_Test_Rpl::history(), 'and was never a log' );
		$this->db()->race = function ( $sql ) {
			if ( false !== strpos( $sql, 'UPDATE wp_zrp_placements SET `due_at`' ) || false !== strpos( $sql, 'UPDATE wp_zrp_placements SET due_at' ) ) {
				$this->db()->race = null;
				throw new RuntimeException( 'the connection went' );
			}
		};
		$this->assertSame( 'nothing/error', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
		$s = ZRP_Mkt::sign( 1 );
		$this->assertSame( array( 'out', '1' ), array( $s['state'], $s['see'] ), 'a sign that was made is marked, so Not a sign is offered' );
		$this->assertSame( 'ok', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, (int) $s['placement_id'], 'not' ) ) );
	}

	public function test_a_crash_before_the_sign_is_made_leaves_no_empty_drop(): void {
		$this->db()->race = function ( $sql ) {
			if ( 0 === strpos( $sql, 'INSERT INTO `wp_zrp_signs`' ) ) {
				$this->db()->race = null;
				throw new RuntimeException( 'the connection went' );
			}
		};
		$this->assertSame( 'nothing/error', $this->sign_photo( 40.0, -90.0 )[0] );
		$this->assertSame( array( 0, array(), self::ANN ), array( $this->drops(), ZDZ_Test_Rpl::history(), get_current_user_id() ), 'and whoever was signed in still is' );
	}

	/* ── Confirm and Not a sign ────────────────────────────────────────────────── */

	public function test_confirm_one_or_all(): void {
		$this->sign_photo( 40.0, -90.0 );
		$this->sign_photo( 40.01, -90.0, 1 );
		$this->sign_photo( 40.02, -90.0, 2 );
		$this->assertSame( '3 signs logged from your photos, not confirmed yet.', ZDZ_Test_Rpl::item( 1 )['see']['line'] );
		$r = ZDZ_Test_Rpp::seen( self::ANN, 1, 'confirm', array( 'sign' => 2 ) );
		$this->assertSame( array( 'Confirmed.', 2, 0 ), array( $r['line'], $r['item']['see']['n'], $r['item']['see']['sign'] ) );
		$r = ZDZ_Test_Rpp::seen( self::ANN, 1, 'confirm' );
		$this->assertNull( $r['item']['see'] );
		$this->assertFalse( $r['item']['can']['seen'] );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'confirm' ) ) );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'not', array( 'sign' => 1 ) ) ), 'a confirmed one is their own log now' );
		$this->assertSame( array( 'sign_confirmed hand 8 2 0', 'sign_confirmed hand 8 1 0', 'sign_confirmed hand 8 3 0' ), array_slice( ZDZ_Test_Rpl::history(), 4 ) );
	}

	public function test_not_a_sign_takes_it_off_frees_the_photo_and_keeps_the_history(): void {
		list( , $mid ) = $this->sign_photo( 40.0, -90.0 );
		$r = ZDZ_Test_Rpp::seen( self::ANN, 1, 'not' );   // the one sign: it need not be named
		$this->assertSame( array( 'Taken off: not a sign of ours.', null ), array( $r['line'], $r['item'] ), 'the drop held nothing else, so it went too' );
		$s = ZRP_Mkt::sign( 1 );
		$this->assertSame( array( 'undone', '0', (string) $mid, null, '' ), array( $s['state'], $s['see'], $s['see_media'], $s['media_id'], $s['home_project'] ) );
		$this->assertNull( ZRP_Mkt::get( 1 )['cancelled_at'], 'it is not one called off' );
		$this->assertFalse( ZRP_Mkt::media_used( $mid ), 'they may log the photo by hand' );
		$this->assertSame( array( "logged photo 8 0 $mid", "sign_logged photo 8 1 $mid", 'not_a_sign hand 8 0 0', "not_a_sign hand 8 1 $mid" ), $this->sorted( ZDZ_Test_Rpl::history() ) );
		$this->assertSame( array( 1 ), array_column( ZRP_Events::undone_list( self::OWNER )['items'], 'id' ), 'the admin tier can still find it' );
	}

	private function sorted( array $h ): array {
		$tail = array_splice( $h, 2 );
		sort( $tail );
		return array_merge( $h, $tail );
	}

	public function test_not_a_sign_on_a_drop_of_several_takes_off_that_one(): void {
		$this->sign_photo( 40.0, -90.0 );
		$this->sign_photo( 40.01, -90.0, 1 );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'not' ) ), 'which one must be said' );
		$r = ZDZ_Test_Rpp::seen( self::ANN, 1, 'not', array( 'sign' => 2 ) );
		$this->assertSame( array( 1 ), array_column( $r['item']['signs'], 'id' ) );
		$this->assertSame( 1, $r['item']['see']['sign'] );
	}

	public function test_a_sign_is_taken_off_its_own_drop_only(): void {
		$this->sign_photo( 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 4 * 3600 );
		$this->sign_photo( 40.01, -90.0 );
		$this->assertSame( '2', ZRP_Mkt::sign( 2 )['placement_id'], 'hours later: a drop of its own' );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'not', array( 'sign' => 2 ) ) ) );
		$this->assertSame( array( 'out', 'out' ), array( ZRP_Mkt::sign( 1 )['state'], ZRP_Mkt::sign( 2 )['state'] ) );
	}

	public function test_a_photo_at_a_customers_home_stays_its_takers_own_when_it_was_not_a_sign(): void {
		ZDZ_Test_Rpl::filter( 'zdz_notes_project_candidates', function () { return array( array( 'id' => ZDZ_Test_Rpl::PROJECT, 'why' => 'here', 'sure' => true ) ); } );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0 );
		$this->assertSame( array( '1', ZDZ_Test_Rpl::PROJECT, 'private' ), array( ZRP_Mkt::sign( 1 )['at_home'], ZRP_Mkt::sign( 1 )['home_project'], ZDZ_Test_Rpl::media( $mid )['privacy'] ) );
		ZDZ_Test_Rpp::seen( self::ANN, 1, 'not' );
		$this->assertSame( array( '0', '', 'private' ), array( ZRP_Mkt::sign( 1 )['at_home'], ZRP_Mkt::sign( 1 )['home_project'], ZDZ_Test_Rpl::media( $mid )['privacy'] ) );
		$this->assertStringContainsString( 'zdz_media=', ZRP_See::thumb( $mid, self::ANN ) );
		$this->assertSame( '', ZRP_See::thumb( $mid, self::BO ), 'a private photo is shown to nobody else' );
		$this->assertStringContainsString( 'zdz_media=', ZRP_See::thumb( $mid, self::OWNER ), 'but the admin tier' );
	}

	public function test_only_its_person_and_the_admin_tier_confirm_or_take_off(): void {
		$this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::BO, 1, 'not' ) ), 'an id says nothing about someone else\'s log' );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( ZDZ_Test_Rpl::DEVICE, 1, 'confirm' ) ) );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( ZDZ_Test_Rpl::PV, 1, 'confirm' ) ) );
		$this->assertSame( 'do 400', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'maybe' ) ) );
		$GLOBALS['zdz_test_user_roles'][ self::ANN ] = array( 'subscriber' );
		$GLOBALS['zdz_test_user_meta'][ self::ANN ]  = array();
		$this->assertSame( 'not_yours 403', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, 1, 'not' ) ), 'who placed it, and holds the app no more' );
		$this->assertSame( 'ok', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::OWNER, 1, 'not' ) ) );
		$this->assertStringStartsWith( 'not_a_sign hand 3 ', ZDZ_Test_Rpl::history()[2] );
	}

	/* ── "Is this photo of your sign?" ─────────────────────────────────────────── */

	public function test_a_photo_of_ones_own_sign_with_no_photo_is_asked_about_and_nothing_changes(): void {
		ZDZ_Test_Rpl::roads();
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		$was = ZRP_Mkt::sign( $sid );
		list( $did, $mid ) = $this->sign_photo( 40.0001, -90.0, 5 );
		$this->assertSame( 'asked/own_sign', $did );
		$this->assertSame( $was, ZRP_Mkt::sign( $sid ) );
		$this->assertSame( 1, $this->drops() );
		$this->assertSame( array( 'logged hand 8 0 0', 'sign_logged hand 8 1 0' ), ZDZ_Test_Rpl::history(), 'a question is no event' );
		$q = ZDZ_Test_Rpp::question( $mid );
		$this->assertSame( array( 'sign', '8', (string) $pid, (string) $sid, 'open', '2026-01-05 18:05:00' ), array( $q['kind'], $q['user_id'], $q['placement_id'], $q['sign_id'], $q['state'], $q['taken_at'] ) );
		$this->assertSame( 'asked/own_sign', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ), 'asked again it is the same question' );
		$this->assertSame( '1', $this->db()->get_var( 'SELECT COUNT(*) FROM wp_zrp_asks' ) );

		ZDZ_Test_Rpl::later( 600 );
		$a = ZRP_Mkt::listing( self::ANN )['asks'];
		$this->assertCount( 1, $a );
		$this->assertSame( array( 'Is this photo of your sign at Example Pkwy & Model Rd?', 'Your photo · today 6:05 pm' ), array( $a[0]['line'], $a[0]['why'] ) );
		$this->assertSame( array( array( 'do' => 'use', 'label' => 'Use this photo' ), array( 'do' => 'no', 'label' => 'No' ) ), $a[0]['buttons'] );
		$this->assertStringContainsString( 'zdz_media=' . $mid . '&', $a[0]['thumb'] );
		foreach ( array( self::BO, self::OWNER, ZDZ_Test_Rpl::DEVICE, ZDZ_Test_Rpl::PV, 0 ) as $u ) {
			$this->assertSame( array(), ZRP_See::asks_for( $u ), 'nobody else is shown it' );
		}
	}

	public function test_the_question_is_a_step_of_their_next_steps(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 5 );
		$row = ZRP_Mkt::filter_my_next( array(), self::ANN )[0];
		$this->assertStringContainsString( 'zdz_media=' . $mid . '&', $row['thumb'] );
		unset( $row['thumb'] );
		$this->assertSame( array(
			'key' => 'ask:1', 'step' => 'see_ask', 'kind' => 'marketing', 'label' => 'Is this photo of your sign?', 'why' => 'Your photo · today 6:05 pm', 'when' => '2026-01-05 18:05:00', 'due_by' => '2026-01-05', 'overdue' => false,
			'project' => array( 'id' => '', 'code' => 'Your photo', 'customer' => 'Yard sign', 'city' => '' ), 'cut_by' => '',
			'start' => array( 'app' => 'route-planner', 'options' => array( 'log' => 'ask', 'see' => 1 ), 'label' => 'Answer' ), 'top' => true,
		), $row );
		$this->assertContains( 'see_ask', ZRP_Mkt::filter_group_steps( array() ) );
		$this->assertSame( array(), array_filter( ZRP_Mkt::filter_my_next( array(), self::BO ), function ( $r ) { return 'see_ask' === $r['step']; } ) );
	}

	public function test_use_this_photo_adds_it_and_undo_takes_it_off_again(): void {
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		$was = ZRP_Mkt::sign( $sid );
		list( , $mid ) = $this->sign_photo( 40.0001, -90.0, 5 );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::BO, $mid, 'use' ) ) );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::OWNER, $mid, 'use' ) ), 'not even the admin tier: it is the taker\'s to say' );
		$this->assertSame( 'do 400', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'big' ) ) );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' );
		$this->assertSame( array( 'Added: the sign has its photo.', true, array() ), array( $r['line'], $r['undo'], $r['asks'] ) );
		$s = ZRP_Mkt::sign( $sid );
		$this->assertSame( array( (string) $mid, '1', '0', '40.0001' ), array( $s['media_id'], $s['proof_ok'], $s['see'], $s['lat'] ), 'their own press: nothing waits to be confirmed' );
		$this->assertSame( 'used proved', ZDZ_Test_Rpp::state( $mid ) );
		$this->assertSame( "sign_photo answer 8 $sid $mid", ZDZ_Test_Rpl::history( $pid )[2] );
		$this->assertSame( 'answered 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'no' ) ), 'one answer' );

		ZDZ_Test_Rpl::later( 300 );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' );
		$this->assertSame( array( 'Undone: the photo is off the sign.', false ), array( $r['line'], $r['undo'] ) );
		$now = ZRP_Mkt::sign( $sid );
		$this->assertSame( array_diff_key( $was, array( 'updated_at' => 1 ) ), array_diff_key( $now, array( 'updated_at' => 1 ) ), 'the sign is as it was' );
		$this->assertSame( "sign_photo_off answer 8 $sid $mid", ZDZ_Test_Rpl::history( $pid )[3] );
		$this->assertSame( 'too_late 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' ) ), 'once' );
		$this->assertSame( 'gone 410', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' ) ), 'they were asked once' );
		$this->assertSame( 'nothing/once', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ) );
	}

	public function test_an_answer_can_be_undone_for_as_long_as_any_log_of_theirs(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 5 );
		ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' );
		ZDZ_Test_Rpl::later( ZRP_Mkt::UNDO_S + 1 );
		$this->assertSame( 'too_late 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' ) ) );
		$this->assertSame( (string) $mid, ZRP_Mkt::sign( 1 )['media_id'] );
	}

	public function test_undo_leaves_what_was_done_to_the_sign_since(): void {
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 5 );
		ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => $sid, 'act' => 'home' ) );
		$due = ZRP_Mkt::sign( $sid )['due_at'];
		$this->assertSame( 'ok', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' ) ) );
		$s = ZRP_Mkt::sign( $sid );
		$this->assertSame( array( null, '1', 'person', $due ), array( $s['media_id'], $s['at_home'], $s['home_by'], $s['due_at'] ), 'they said it stands at a home: it does' );

		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.1, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.1, -90.0, 5 );
		ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => $sid, 'act' => 'got', 'sure' => 1 ) );
		$this->assertSame( 'changed 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' ) ) );
		$this->assertSame( array( 'back', (string) $mid ), array( ZRP_Mkt::sign( $sid )['state'], ZRP_Mkt::sign( $sid )['media_id'] ), 'picked up since: it keeps its photo' );
	}

	public function test_no_leaves_the_sign_as_it_is(): void {
		list( , $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 5 );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'no' );
		$this->assertSame( array( 'Left as it is.', false, 'no no' ), array( $r['line'], $r['undo'], ZDZ_Test_Rpp::state( $mid ) ) );
		$this->assertNull( ZRP_Mkt::sign( $sid )['media_id'] );
		$this->assertSame( 'nothing/answered', ZDZ_Test_Rpp::read( 'sign', $mid, self::ANN ), 'a photo asks once' );
	}

	public function test_which_photos_are_asked_about(): void {
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0, -90.0, -20 )[0], 'from before the press: another sign\'s' );
		$this->assertSame( 'asked/own_sign', $this->sign_photo( 40.0, -90.0, -5 )[0], 'a phone\'s clock may be a little off' );
		ZDZ_Test_Rpl::later( 4 * 3600 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0, -90.0 )[0], 'more than 3 hours after' );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0, -90.0, -200, array(), self::BO )[0], 'someone else\'s photo of it' );
		// a photo of someone else's on it is never replaced
		$other = ZDZ_Test_Rpp::photo( self::OWNER, 40.0, -90.0 );
		$this->db()->update( 'wp_zrp_signs', array( 'media_id' => $other ), array( 'id' => $sid ) );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0, -90.0, -210 )[0] );
	}

	public function test_no_question_when_another_sign_of_ours_could_be_the_one(): void {
		ZDZ_Test_Rpp::bare_sign( self::BO, 40.0, -90.0 );
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.00017, -90.0 );   // 19 m on
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0, -90.0, 5 )[0], 'nearer the other' );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.00018, -90.0, 5 )[0], 'nearer theirs, and the other stood there too' );
		$this->db()->elsewhere( "UPDATE wp_zrp_signs SET state = 'back', back_at = '2026-01-05 19:00:00' WHERE id = 1" );
		ZDZ_Test_Rpl::later( 7200 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.00018, -90.0, -110 )[0], 'picked up since, but it stood there then' );
	}

	public function test_a_question_goes_by_itself(): void {
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $week ) = $this->sign_photo( 40.0, -90.0, 1 );
		ZDZ_Test_Rpl::later( 7 * 86400 - 3600 );
		$this->assertSame( array( $week ), ZDZ_Test_Rpp::asked( self::ANN ) );
		ZDZ_Test_Rpl::later( 3700 );
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'gone no_answer', ZDZ_Test_Rpp::state( $week ) );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $week, 'use' );
		$this->assertSame( array( 'gone 410', 'gone: That question has gone: a week passed.' ), array( ZDZ_Test_Rpp::code( $r ), ZDZ_Test_Rpp::said( $r ) ) );
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.05, -90.0 );
		list( , $late ) = $this->sign_photo( 40.05, -90.0, 1 );
		ZDZ_Test_Rpl::later( 7 * 86400 );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $late, 'use' );   // from a page that was open all week
		$this->assertSame( array( 'gone 410', 'gone no_answer', null ), array( ZDZ_Test_Rpp::code( $r ), ZDZ_Test_Rpp::state( $late ), ZRP_Mkt::sign( 2 )['media_id'] ) );

		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.1, -90.0 );
		$old = ZDZ_Test_Rpp::photo( self::ANN, 40.1, -90.0, 1 );
		ZDZ_Test_Rpl::later( 4 * 86400 );
		$this->assertSame( 'asked/own_sign', ZDZ_Test_Rpp::read( 'sign', $old, self::ANN ), 'read four days later' );
		ZDZ_Test_Rpl::later( 4 * 86400 );
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'gone old', ZDZ_Test_Rpp::state( $old ), 'its photo is over a week old by now' );
	}

	public function test_a_question_goes_when_its_photo_or_its_sign_changed(): void {
		list( $pid, $sid ) = ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $a ) = $this->sign_photo( 40.0, -90.0, 1 );
		$this->db()->elsewhere( 'DELETE FROM wp_zdz_user_media WHERE id = ' . $a );
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'gone no_photo', ZDZ_Test_Rpp::state( $a ) );
		list( , $b ) = $this->sign_photo( 40.0, -90.0, 2 );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::shoot( self::ANN, $sid, 'sign_photo', 40.0, -90.0 );   // Take the photo, meanwhile
		$r = ZDZ_Test_Rpp::answer( self::ANN, $b, 'use' );
		$this->assertSame( 'moot: That sign has its photo already, or is not out any more.', ZDZ_Test_Rpp::said( $r ) );
		$this->assertSame( 'gone moot', ZDZ_Test_Rpp::state( $b ) );
	}

	public function test_a_photo_that_could_not_be_read_this_time_does_not_end_the_question(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 1 );
		$this->db()->fail = '/FROM wp_zdz_user_media/';
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'photo 503', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' ) ) );
		$this->db()->fail = '';
		$this->assertSame( array( $mid ), ZDZ_Test_Rpp::asked( self::ANN ) );
	}

	public function test_the_daily_run_ends_what_nobody_answered_whoever_it_was_for(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 1 );
		$GLOBALS['zdz_test_user_roles'][ self::ANN ] = array( 'subscriber' );   // she left
		$GLOBALS['zdz_test_user_meta'][ self::ANN ]  = array();
		ZDZ_Test_Rpl::later( 6 * 86400 );
		ZRP_See::sweep();
		$this->assertSame( 'open', ZDZ_Test_Rpp::state( $mid ) );
		ZDZ_Test_Rpl::later( 86400 );
		ZRP_See::sweep();
		$this->assertSame( 'gone no_answer', ZDZ_Test_Rpp::state( $mid ) );
	}

	public function test_a_held_question_is_never_answered_twice_and_never_lost(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $mid ) = $this->sign_photo( 40.0, -90.0, 1 );
		$this->db()->elsewhere( "UPDATE wp_zrp_asks SET state = 'busy', answered_at = '2026-01-05 18:00:00'" );   // an answer is being worked on, or died
		ZDZ_Test_Rpl::later( 300 );
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'held 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' ) ) );
		$this->assertNull( ZRP_Mkt::sign( 1 )['media_id'] );
		ZDZ_Test_Rpl::later( 400 );
		$this->assertSame( array( $mid ), ZDZ_Test_Rpp::asked( self::ANN ), 'after ten minutes it is theirs to answer again' );
		$this->assertSame( 'ok', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'use' ) ) );
	}

	public function test_at_most_ten_questions_are_shown_the_newest_first(): void {
		$all = array();
		for ( $i = 0; $i < 12; $i++ ) {
			ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0 + $i / 100, -90.0 );
			$all[] = $this->sign_photo( 40.0 + $i / 100, -90.0, 1 )[1];
		}
		$this->assertSame( array_slice( array_reverse( $all ), 0, ZRP_See::ASK_MAX ), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertCount( ZRP_See::ASK_MAX, ZDZ_Test_Rpp::answer( self::ANN, $all[11], 'no' )['asks'], 'the next moves up' );
	}

	public function test_one_question_at_a_time_about_the_same_sign(): void {
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( , $a ) = $this->sign_photo( 40.0, -90.0, 1 );
		list( , $b ) = $this->sign_photo( 40.0, -90.0, 2 );
		list( , $c ) = $this->sign_photo( 40.0, -90.0, 3 );
		$this->assertSame( array( $c ), ZDZ_Test_Rpp::asked( self::ANN ), 'the newest' );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $c, 'no' );
		$this->assertCount( 1, $r['asks'] );
		$this->assertSame( array( $b ), ZDZ_Test_Rpp::asked( self::ANN ), 'not that one: then the one before' );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $b, 'use' );
		$this->assertSame( array(), $r['asks'], 'the sign has its photo: nothing more to ask' );
		$this->assertSame( 'gone moot', ZDZ_Test_Rpp::state( $a ) );
	}

	public function test_no_question_is_kept_before_its_table_is_there(): void {
		$GLOBALS['zdz_test_options']['zrp_db_version'] = '1.4.0';
		ZDZ_Test_Rpp::bare_sign( self::ANN, 40.0, -90.0 );
		list( $did, $mid ) = $this->sign_photo( 40.0, -90.0, 5 );
		$this->assertSame( 'nothing/already_out', $did );
		$this->assertNull( ZDZ_Test_Rpp::question( $mid ) );
		$this->assertSame( array(), ZRP_See::asks_for( self::ANN ) );
		$this->assertSame( 'not_found 404', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'no' ) ) );
	}

	/* ── a trailer ─────────────────────────────────────────────────────────────── */

	public function test_a_trailer_photographed_away_from_where_it_was_parked_is_picked_up_there(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
		$this->assertSame( 'picked_up', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' ) );
		$p = ZRP_Mkt::get( $pid );
		$this->assertSame( array( 'back', (string) $mid, '1', '1', '8', '2211' ), array( $p['state'], $p['end_media'], $p['end_ok'], $p['see_end'], $p['end_by'], $p['moved_m'] ) );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $mid )['privacy'], 'where it was left is its taker\'s own' );
		$it = ZDZ_Test_Rpl::item( $pid );
		$this->assertSame( array( 'end', 'Picked up from your photo, not confirmed yet.', true ), array( $it['see']['what'], $it['see']['line'], $it['can']['seen'] ) );
		$this->assertSame( "picked_up photo 8 0 $mid", ZDZ_Test_Rpl::history( $pid )[2] );
	}

	public function test_it_wasnt_puts_the_trailer_back_out(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		$was = ZRP_Mkt::get( $pid );
		ZDZ_Test_Rpl::later( 86400 );
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' );
		$r = ZDZ_Test_Rpp::seen( self::ANN, $pid, 'not', array( 'what' => 'end' ) );
		$this->assertSame( 'Put back: the trailer is still out.', ZDZ_Test_Rpp::said( $r ) );
		$this->assertSame( array_diff_key( $was, array( 'updated_at' => 1 ) ), array_diff_key( ZRP_Mkt::get( $pid ), array( 'updated_at' => 1 ) ), 'exactly as it was' );
		$this->assertSame( 'it_wasnt hand 8 0 0', ZDZ_Test_Rpl::history( $pid )[3] );
		$this->assertSame( 'nothing/once', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' ) );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, $pid, 'not', array( 'what' => 'end' ) ) ) );
	}

	public function test_a_pick_up_is_not_put_back_while_the_trailer_is_out_somewhere_else(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look' );
		ZDZ_Test_Rpp::parked( self::BO, 'big', 40.05, -90.0 );
		$this->assertSame( 'moved 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, $pid, 'not', array( 'what' => 'end' ) ) ) );
		$this->assertSame( 'back', ZRP_Mkt::get( $pid )['state'] );
		$this->assertSame( 'Confirmed.', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::seen( self::ANN, $pid, 'confirm' ) ) );
		$this->assertNull( ZDZ_Test_Rpl::item( $pid )['see'] );
		$this->assertSame( 'not_pending 409', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( self::ANN, $pid, 'not', array( 'what' => 'end' ) ) ), 'it is their own log now' );
	}

	public function test_a_photo_where_it_stands_or_too_rough_to_tell_moves_nothing(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		$read = function ( $lat, array $more = array(), $uid = self::ANN ) { return ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $uid, $lat, -90.0, 0, $more ), $uid, 'big_look' ); };
		$this->assertSame( 'nothing/still_there', $read( 40.001 ), '111 m' );
		$this->assertSame( 'nothing/still_there', $read( 40.002, array( 'acc' => 90 ) ), '222 m, less what the reading may be off' );
		$this->assertSame( 'nothing/accuracy', $read( 40.02, array( 'acc' => 90 ) ) );
		$this->assertSame( 'nothing/accuracy', $read( 40.02, array( 'acc' => null ) ), 'a reading that does not say how good it is' );
		$this->assertSame( 'nothing/no_booking', $read( 40.02, array(), self::BO ), 'nobody but who parked it picks it up by a photo' );
		$this->assertSame( 'out', ZRP_Mkt::get( $pid )['state'] );
		$this->assertCount( 2, ZDZ_Test_Rpl::history( $pid ) );
	}

	public function test_a_parking_read_too_roughly_or_after_the_photo_is_not_ended(): void {
		$old = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0, -60 );
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0, 80 );
		$this->assertSame( 'nothing/no_booking', ZDZ_Test_Rpp::read( 'trailer', $old, self::ANN, 'big_look' ), 'taken before it was parked' );
		ZDZ_Test_Rpl::later( 86400 );
		$this->assertSame( 'nothing/accuracy', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look' ) );
		$this->assertSame( 'out', ZRP_Mkt::get( $pid )['state'] );
	}

	public function test_a_press_of_their_own_meanwhile_stands(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => $pid ) );
		$was = ZRP_Mkt::get( $pid );
		ZDZ_Test_Rpl::later( 300 );
		$this->assertSame( 'nothing/changed', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look' ), 'Pick up waits for its own photo' );
		$this->assertSame( $was, ZRP_Mkt::get( $pid ) );
	}

	public function test_a_pick_up_whose_photo_does_not_link_is_as_if_never_read(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		$was = ZRP_Mkt::get( $pid );
		ZDZ_Test_Rpl::later( 86400 );
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
		$this->db()->fail = '/^UPDATE wp_zrp_placements SET end_media = [1-9]/';
		$this->assertSame( 'nothing/used', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' ) );
		$this->db()->fail = '';
		$this->assertSame( array_diff_key( $was, array( 'updated_at' => 1 ) ), array_diff_key( ZRP_Mkt::get( $pid ), array( 'updated_at' => 1 ) ) );
		$this->assertCount( 2, ZDZ_Test_Rpl::history( $pid ), 'its history has the parking and its photo, and no pick-up' );
		$this->assertSame( 'picked_up', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' ), 'read again it is' );
	}

	public function test_a_pick_up_that_fails_half_way_is_as_if_never_read(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		$was = ZRP_Mkt::get( $pid );
		ZDZ_Test_Rpl::later( 86400 );
		$mid = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
		$this->db()->race = function ( $sql ) {
			if ( preg_match( '/^UPDATE wp_zrp_placements SET .*\bend_at\b/', $sql ) && false === strpos( $sql, 'end_at = NULL' ) ) {
				$this->db()->race = null;
				throw new RuntimeException( 'the connection went' );
			}
		};
		$this->assertSame( 'nothing/error', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'big_look' ) );
		$this->assertSame( array_diff_key( $was, array( 'updated_at' => 1 ) ), array_diff_key( ZRP_Mkt::get( $pid ), array( 'updated_at' => 1 ) ) );
	}

	/* ── which trailer ─────────────────────────────────────────────────────────── */

	/** The trailers this look and these words can be, as the reader's question is put. */
	private function keys( $look, $words = null ): array {
		$mine = ZML_See::trailers()[ $look ];
		return ZRP_See::trailer_keys( array( 'vehicles' => $mine['vehicles'], 'words' => $words ?? $mine['words'], 'trailer_words' => ZML_See::trailer_words( $mine ) ) );
	}

	public function test_which_trailers_a_look_can_be(): void {
		$this->assertSame( array( 'big' ), $this->keys( 'big_look' ) );
		$this->assertSame( array( 'demo', 'old' ), $this->keys( 'plain_look' ) );
		$all = $GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers'];
		ZDZ_Test_Rpl::set( 'mkt_trailers', $all + array( 'new' => array( 'name' => 'New trailer', 'active' => 0 ) ) );
		$this->assertSame( array( 'big', 'new' ), $this->keys( 'big_look' ), 'one no look names, with no brand, could be in any photo; off or not' );
		ZDZ_Test_Rpl::set( 'mkt_trailers', $all + array( 'new' => array( 'name' => 'New trailer', 'brand' => 'EXAMPLE-CO', 'active' => 1 ) ) );
		$this->assertSame( array( 'big', 'new' ), $this->keys( 'big_look' ), 'or with a name that is on this one' );
		$this->assertSame( array( 'demo', 'old' ), $this->keys( 'plain_look' ), 'but not where another name was read' );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array( 'new' => array( 'name' => 'New trailer', 'active' => 1 ) ) );
		$this->assertSame( array(), $this->keys( 'big_look' ), 'a look whose trailer is not on the list says nothing about the rest' );
	}

	public function test_a_name_that_says_it_is_this_trailer_must_be_read(): void {
		ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		foreach ( array( array(), array( 'Sample Works' ) ) as $words ) {
			$this->assertSame( 'nothing/which_trailer', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look', $words ) );
		}
		$this->assertSame( 'nothing/which_trailer', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'not_sure' ) );
		$bare = array( 'use' => 'trailer', 'media' => ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), 'user_id' => self::ANN, 'which_trailer' => 'big_look', 'vehicles' => array( 'big' ) );
		$this->assertSame( array( 'did' => 'nothing', 'why' => 'which_trailer' ), ZRP_See::on_read( null, $bare ), 'no names given is no name read' );
	}

	public function test_no_photo_is_of_one_trailer_while_the_fleet_is_not_known(): void {
		$pid = ZDZ_Test_Rpp::parked( self::ANN, 'big', 40.0, -90.0 );
		ZDZ_Test_Rpp::parked( self::BO, 'demo', 40.05, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		$all = $GLOBALS['zdz_test_options']['zrp_settings']['mkt_trailers'];
		ZDZ_Test_Rpl::set( 'mkt_trailers', array_diff_key( $all, array( 'demo' => 1 ) ) );
		$this->assertSame( 'nothing/which_trailer', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look' ), 'one is out that is not on the list now' );
		ZDZ_Test_Rpl::set( 'mkt_trailers', $all );
		ZDZ_Test_Rpl::filter( 'zdz_company_vehicles', function () { throw new RuntimeException( 'not now' ); } );
		$this->assertSame( 'nothing/which_trailer', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 ), self::ANN, 'big_look' ), 'the app that keeps the vehicles did not answer' );
		$this->assertSame( 'out', ZRP_Mkt::get( $pid )['state'] );
	}

	/* ── "Which trailer is in your photo?" ─────────────────────────────────────── */

	/** Ann's Demo trailer, parked yesterday, and a photo that could be of it or of the Old one, taken far away: the photo. */
	private function two_trailers(): int {
		ZDZ_Test_Rpp::parked( self::ANN, 'demo', 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 86400 );
		return ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
	}

	public function test_a_photo_of_one_of_two_trailers_is_asked_about(): void {
		$mid = $this->two_trailers();
		$this->assertSame( 'asked/which_trailer', ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' ) );
		$this->assertSame( 'out', ZRP_Mkt::get( 1 )['state'] );
		$a = ZRP_See::asks_for( self::ANN )[0];
		$this->assertSame( 'Which trailer is in your photo?', $a['line'] );
		$this->assertSame( array( array( 'do' => 'trailer', 'trailer' => 'demo', 'label' => 'Demo trailer' ), array( 'do' => 'trailer', 'trailer' => 'old', 'label' => 'Old trailer' ), array( 'do' => 'no', 'label' => 'Not ours' ) ), $a['buttons'] );
		$this->assertSame( 'nothing/which_trailer', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::BO, 40.02, -90.0 ), self::BO, 'plain_look' ), 'nobody is asked when no answer could log anything' );
		$this->assertSame( 'nothing/still_there', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( self::ANN, 40.0, -90.0 ), self::ANN, 'plain_look' ) );
	}

	public function test_the_named_trailer_is_picked_up_as_their_own_log_and_undo_takes_it_back(): void {
		$mid = $this->two_trailers();
		$was = ZRP_Mkt::get( 1 );
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		$this->assertSame( 'trailer 400', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'big' ) ), 'one that was not offered' );
		$this->assertSame( 'open', ZDZ_Test_Rpp::state( $mid ) );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'demo' );
		$this->assertSame( array( 'Picked up: Demo trailer.', true ), array( $r['line'], $r['undo'] ) );
		$this->assertSame( array( 'back', '2' ), array( ZRP_Mkt::get( 1 )['state'], ZRP_Mkt::get( 1 )['see_end'] ) );
		$this->assertNull( ZDZ_Test_Rpl::item( 1 )['see'], 'nothing waits to be confirmed: they said so' );
		$this->assertSame( "picked_up answer 8 0 $mid", ZDZ_Test_Rpl::history( 1 )[2] );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'undo' );
		$this->assertSame( 'Put back: the trailer is still out.', ZDZ_Test_Rpp::said( $r ) );
		$this->assertSame( array_diff_key( $was, array( 'updated_at' => 1 ) ), array_diff_key( ZRP_Mkt::get( 1 ), array( 'updated_at' => 1 ) ) );
		$this->assertSame( "pickup_undone answer 8 0 $mid", ZDZ_Test_Rpl::history( 1 )[3] );
		$this->assertSame( 'gone undone', ZDZ_Test_Rpp::state( $mid ) );
	}

	public function test_the_other_trailer_named_logs_nothing_and_not_ours_ends_it(): void {
		$mid = $this->two_trailers();
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		$r = ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'old' );
		$this->assertSame( array( 'Nothing to log for Old trailer from this photo: no booking of yours here, and no parking of yours from before it to pick up.', false ), array( $r['line'], $r['undo'] ) );
		$this->assertSame( 'used nothing', ZDZ_Test_Rpp::state( $mid ) );
		$next = ZDZ_Test_Rpp::photo( self::ANN, 40.02, -90.0 );
		ZDZ_Test_Rpp::read( 'trailer', $next, self::ANN, 'plain_look' );
		$this->assertSame( 'Noted: not one of ours. Nothing logged.', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( self::ANN, $next, 'no' ) ) );
		$this->assertSame( 'out', ZRP_Mkt::get( 1 )['state'] );
	}

	public function test_only_a_trailer_they_may_take_is_offered(): void {
		$rows = array( ZDZ_Test_Rpl::vehicle( 'demo', 'Demo trailer', true, array( 'brand' => 'Sample Works' ) ), ZDZ_Test_Rpl::vehicle( 'old', 'Old trailer', true, array( 'brand' => 'Sample Works' ) ), ZDZ_Test_Rpl::vehicle( 'big', 'Big trailer', true, array( 'brand' => 'Example Co' ) ) );
		ZDZ_Test_Rpl::team( $rows, array( 'demo' => array( self::ANN ) ) );
		$mid = $this->two_trailers();
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		$this->assertSame( 'demo', ZDZ_Test_Rpp::question( $mid )['trailers'] );
		ZDZ_Test_Rpl::team( $rows );   // taken away before they answered
		$this->assertSame( array(), ZDZ_Test_Rpp::asked( self::ANN ) );
		$this->assertSame( 'gone moot', ZDZ_Test_Rpp::state( $mid ) );
	}

	public function test_a_tap_from_a_page_drawn_before_says_what_became_of_it(): void {
		$mid = $this->two_trailers();
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => 1 ) );
		$this->assertSame( 'Demo trailer is being picked up already: finish it on its card.', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'demo' ) ) );

		ZDZ_Test_Rpp::open();
		$mid = $this->two_trailers();
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_end', 40.02, -90.0 );   // picked up on its card
		$this->assertStringStartsWith( 'That was logged already', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'demo' ) ) );
		$this->assertSame( 'gone moot', ZDZ_Test_Rpp::state( $mid ) );

		ZDZ_Test_Rpp::open();
		$mid = $this->two_trailers();
		ZDZ_Test_Rpp::read( 'trailer', $mid, self::ANN, 'plain_look' );
		$this->db()->elsewhere( "UPDATE wp_zrp_placements SET state = 'undone' WHERE id = 1" );
		$this->assertStringStartsWith( 'Nothing to log from this photo now', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( self::ANN, $mid, 'trailer', 'demo' ) ), 'and never "logged already" when nothing was' );
	}

	/* ── the business's own ────────────────────────────────────────────────────── */

	public function test_a_business_sets_its_own_distances_within_limits(): void {
		$this->assertSame( array( 25, 150, 50 ), array( ZRP_See::metres( 'sign' ), ZRP_See::metres( 'trailer' ), ZRP_See::metres( 'fix' ) ) );
		ZDZ_Test_Rpl::filter( 'zrp_see_metres', function ( $d ) { return array( 'sign' => 60, 'trailer' => 0, 'fix' => 'x' ) + $d; } );
		$this->assertSame( array( 60, 5, 50 ), array( ZRP_See::metres( 'sign' ), ZRP_See::metres( 'trailer' ), ZRP_See::metres( 'fix' ) ) );
		$this->sign_photo( 40.0, -90.0 );
		$this->assertSame( 'nothing/already_out', $this->sign_photo( 40.0005, -90.0, 1 )[0], '55 m' );
	}
}
