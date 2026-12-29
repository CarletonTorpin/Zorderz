<?php
/**
 * Route Planner: trailers and yard signs, logged with a photo as proof.
 *
 *   - One tap makes the log; it counts only once a photo of it passes the photo check and says where it was taken.
 *   - Each person sees and changes their own; owners and administrators everyone's; the shared device and an account in
 *     Privacy View nothing at all.
 *   - A trailer is one the person may take, by Team Roles where it keeps the vehicles.
 *   - Where a trailer was left is measured from and never kept, and that photo is its taker's own.
 *   - Every sign photo is one sign, pinned; at a customer's home it is due sooner, its photo is private, and the home's
 *     Project, whose id is text, reaches only that Project.
 *   - Other apps are told what stands where, never who the customer is.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/route-planner-logs.php';

final class RoutePlannerLogsTest extends TestCase {

	const ANN   = ZDZ_Test_Rpl::ANN;
	const BO    = ZDZ_Test_Rpl::BO;
	const OWNER = ZDZ_Test_Rpl::OWNER;

	protected function setUp(): void { ZDZ_Test_Rpl::open(); }
	protected function tearDown(): void { ZDZ_Test_Rpl::close(); }

	private function refused( $code, $status, $r ): void {
		$this->assertInstanceOf( WP_Error::class, $r );
		$this->assertSame( array( $code, $status ), array( $r->get_error_code(), $r->get_error_data()['status'] ) );
		$this->assertNotSame( '', $r->get_error_message() );
	}

	/** A trailer logged by $uid and proven where it stands: its item. */
	private function parked( $uid = self::ANN, $lat = 40.0005, $lng = -90.0001, array $log = array(), array $photo = array() ): array {
		$it = ZDZ_Test_Rpl::log( $uid, 'trailer', $log );
		ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'trailer_start', $lat, $lng, $photo );
		return ZDZ_Test_Rpl::item( $it['id'], $uid );
	}

	/** A drop of yard signs with one proven sign at each point: its item. */
	private function drop( array $points, $uid = self::ANN, array $log = array() ): array {
		$it = ZDZ_Test_Rpl::log( $uid, 'signs', $log );
		foreach ( $points as $at ) {
			ZDZ_Test_Rpl::shoot( $uid, $it['id'], 'sign', $at[0], $at[1] );
		}
		return ZDZ_Test_Rpl::item( $it['id'], $uid );
	}

	/** Every point is a customer's home, of one Project. */
	private function at_a_home( $id = ZDZ_Test_Rpl::PROJECT, $sure = true ): void {
		ZDZ_Test_Rpl::filter( 'zdz_notes_project_candidates', function ( $x, $uid, $at ) use ( $id, $sure ) {
			return array( array( 'id' => $id, 'why' => 'here', 'sure' => $sure ) );
		} );
	}

	/* ── the log and its photo ─────────────────────────────────────────────────── */

	public function test_one_tap_makes_a_log_that_does_not_count_yet(): void {
		ZDZ_Test_Rpl::be( self::ANN );
		$r = ZDZ_Test_Rpl::post( 'rest_log', array( 'kind' => 'trailer' ) );
		$this->assertSame( array( 'app' => 'route-planner', 'kind' => 'trailer_start', 'ref' => 'p1' ), $r['camera'], 'the page opens the camera on this log' );
		$this->assertStringContainsString( 'Big trailer', $r['line'] );
		$it = $r['item'];
		$this->assertSame( array( 'trailer:1', 'trailer', 'Big trailer', 'big', 'AE', true ), array( $it['key'], $it['kind'], $it['title'], $it['trailer'], $it['who'], $it['mine'] ) );
		$this->assertSame( array( 'incomplete', true, '', null, 0 ), array( $it['status'], $it['incomplete'], $it['placed'], $it['pin'], $it['photos'] ) );
		$this->assertSame( array( 'do' => 'photo', 'label' => 'Take the photo', 'role' => 'start' ), $it['next'] );
		$this->assertSame( 'Lamp repair', $it['promoting'], 'the banner the trailer carries' );
		$list = ZRP_Mkt::listing( self::ANN );
		$this->assertSame( array( 'trailers_out' => 0, 'signs_out' => 0, 'to_finish' => 1, 'overdue' => 0 ), $list['week'], 'to finish, not out' );
		$this->assertSame( array(), ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0005, 'lng' => -90.0001 ) ), 'nowhere until a photo says where' );
	}

	public function test_a_log_counts_once_its_photo_passes_the_check(): void {
		ZDZ_Test_Rpl::roads();
		$it = $this->parked();
		$this->assertSame( array( 'out', false, 1, array( 40.0005, -90.0001 ) ), array( $it['status'], $it['incomplete'], $it['photos'], $it['pin'] ) );
		$this->assertSame( array( 'Example Pkwy & Model Rd', 'Exampleton' ), array( $it['where'], $it['city'] ), 'the nearest crossing, and the town on the pin\'s side of the road' );
		$this->assertSame( array( '2026-01-05T16:00', '2026-01-07T16:00' ), array( $it['placed_at'], $it['due_at'] ), 'two days when nothing says otherwise' );
		$this->assertSame( array( 'do' => 'pickup', 'label' => 'Pick up or move it', 'role' => 'end' ), $it['next'] );
		$this->assertSame( array( 'EX', 'default' ), array( ZRP_Mkt::get( 1 )['jur'], ZRP_Mkt::get( 1 )['due_why'] ) );
		$this->assertSame( 1, ZRP_Mkt::listing( self::ANN )['week']['trailers_out'] );
	}

	public function test_a_photo_that_is_not_proof_never_counts_and_a_good_one_still_can(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$bad = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_start', 40.0, -90.0, array( 'verdict' => 'screenshot', 'why' => 'This looks like a screenshot.' ) );
		$it  = ZDZ_Test_Rpl::item( 1 );
		$this->assertSame( array( 'incomplete', 'This looks like a screenshot.' ), array( $it['status'], $it['missing_what'] ), 'the reason is said' );
		$row = ZRP_Mkt::get( 1 );
		$this->assertSame( array( (string) $bad, '0', null ), array( $row['start_media'], $row['start_ok'], $row['due_at'] ), 'kept with the log, without counting' );
		$good = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_start', 40.001, -90.0 );
		$this->assertSame( array( (string) $good, '1' ), array( ZRP_Mkt::get( 1 )['start_media'], ZRP_Mkt::get( 1 )['start_ok'] ) );
		ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_start', 41.0, -91.0 );
		$this->assertSame( (string) $good, ZRP_Mkt::get( 1 )['start_media'], 'a photo that counts is never replaced' );
		$this->assertSame( array( 40.001, -90.0 ), ZDZ_Test_Rpl::item( 1 )['pin'] );
	}

	public function test_with_no_photo_check_on_the_site_no_photo_counts(): void {
		unset( $GLOBALS['zdz_test_filters']['zdz_photo_as_proof'] );
		$it = $this->parked();
		$this->assertSame( 'incomplete', $it['status'] );
		$this->assertStringContainsString( 'photo check is not on this site', $it['missing_what'] );
	}

	public function test_a_photo_with_no_place_or_of_someone_else_never_counts(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$none = ZDZ_Test_Rpl::photo( self::ANN, null, null );
		$r    = ZRP_Mkt::link( 1, 'start', 0, $none, array( 'verdict' => 'camera' ), self::ANN );
		$this->assertFalse( $r['ok'] );
		$this->assertStringContainsString( 'where it was taken', $r['why'] );
		$this->assertFalse( ZRP_Mkt::judge( array( 'user_id' => self::ANN, 'gps_lat' => '0', 'gps_lng' => '0.0000000' ), array( 'verdict' => 'camera' ), self::ANN )['ok'], 'a zero place is no place' );
		$theirs = ZDZ_Test_Rpl::photo( self::BO, 40.0, -90.0 );
		$r      = ZRP_Mkt::link( 1, 'start', 0, $theirs, array( 'verdict' => 'camera' ), self::ANN );
		$this->assertFalse( $r['ok'], 'someone else\'s photo is no proof' );
		$this->assertNull( ZRP_Mkt::get( 1 )['lat'], 'and its place is not taken' );
	}

	public function test_a_photo_proves_one_thing_only(): void {
		$it  = $this->parked();
		$mid = (int) ZRP_Mkt::get( $it['id'] )['start_media'];
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$r = ZRP_Mkt::link( 2, 'sign', 0, $mid, array( 'verdict' => 'camera' ), self::ANN );
		$this->assertSame( array( false, true ), array( $r['linked'], $r['already'] ) );
		$this->assertSame( array(), ZRP_Mkt::signs_of( 2 ) );
		$new = ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 );
		$this->assertTrue( ZRP_Mkt::link( 2, 'sign', 0, $new, null, self::ANN )['ok'] );
		$this->assertTrue( ZRP_Mkt::link( 2, 'sign', 0, $new, null, self::ANN )['already'], 'the same photo arriving twice is one sign' );
		$this->assertCount( 1, ZRP_Mkt::signs_of( 2 ) );
	}

	public function test_the_time_is_the_photos_own_unless_it_is_from_the_future(): void {
		$it = $this->parked( self::ANN, 40.0, -90.0, array(), array( 'captured_at' => '2026-01-04 09:30:00' ) );
		$this->assertSame( array( '2026-01-04T09:30', '2026-01-06T09:30' ), array( $it['placed_at'], $it['due_at'] ) );
		$it = $this->parked( self::ANN, 40.0, -90.0, array(), array( 'captured_at' => '2026-01-09 09:30:00' ) );
		$this->assertSame( '2026-01-05T16:00', $it['placed_at'] );
	}

	/* ── who ───────────────────────────────────────────────────────────────────── */

	public function test_the_shared_device_and_a_privacy_view_account_log_and_see_nothing(): void {
		$this->parked();
		foreach ( array( ZDZ_Test_Rpl::DEVICE, ZDZ_Test_Rpl::PV, 0 ) as $u ) {
			ZDZ_Test_Rpl::be( $u );
			$this->assertFalse( ZRP_Mkt::may_rest(), "user $u" );
			$this->assertFalse( ZRP_Mkt::sees( ZRP_Mkt::get( 1 ), $u ), "user $u" );
			$this->assertNull( ZRP_Mkt::boot_for( $u ) );
			$this->assertSame( array(), ZRP_Mkt::rows_for( $u ) );
			$this->assertSame( array( 'mine' ), ZRP_Mkt::filter_items( array( 'mine' ), $u ), 'another app\'s items stay, none are added' );
			$this->assertSame( array(), ZRP_Mkt::filter_actions( array(), $u ) );
			$this->assertNull( ZRP_Mkt::filter_where( null, $u, 'trailer:1' ) );
			$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), $u ) );
		}
		$this->assertFalse( zrp_user_can_use( ZDZ_Test_Rpl::PV ), 'an administrator in Privacy View does not hold the app' );
		$this->assertFalse( zrp_user_is_admin( ZDZ_Test_Rpl::PV ) );
		$no = ZRP_Verb::from_capability( array( 'user_id' => ZDZ_Test_Rpl::PV, 'streets' => array( array( 'street' => 'Example Pkwy', 'zip' => '' ) ) ) );
		$this->assertTrue( ! empty( $no['denied'] ), 'nor the survey, not even its counts' );
	}

	public function test_each_person_sees_their_own_and_the_admin_tier_everyones(): void {
		$this->parked( self::ANN );
		$this->parked( self::BO );
		$ids = function ( $u ) { return array_column( ZRP_Mkt::listing( $u )['items'], 'id' ); };
		$this->assertSame( array( 1 ), $ids( self::ANN ) );
		$this->assertSame( array( 2 ), $ids( self::BO ) );
		$this->assertEqualsCanonicalizing( array( 1, 2 ), $ids( self::OWNER ) );
		$this->assertFalse( ZRP_Mkt::listing( self::ANN )['everyone'] );
		$this->assertTrue( ZRP_Mkt::listing( self::OWNER )['everyone'] );
		ZDZ_Test_Rpl::be( self::BO );
		foreach ( array( 'rest_one', 'rest_undo', 'rest_pickup', 'rest_change', 'rest_captures', 'rest_photo' ) as $cb ) {
			$this->refused( 'not_found', 404, ZDZ_Test_Rpl::post( $cb, array( 'id' => 1 ) ) );
		}
		$this->assertInstanceOf( WP_Error::class, ZRP_Mkt::link( 1, 'end', 0, ZDZ_Test_Rpl::photo( self::BO, 40.0, -90.0 ), null, self::BO ) );
		ZDZ_Test_Rpl::be( self::OWNER );
		$this->assertSame( 1, ZDZ_Test_Rpl::post( 'rest_one', array( 'id' => 1 ) )['item']['id'] );
	}

	/* ── which trailer ─────────────────────────────────────────────────────────── */

	public function test_team_roles_keeps_the_trailers_and_says_who_takes_which(): void {
		ZDZ_Test_Rpl::team(
			array(
				ZDZ_Test_Rpl::vehicle( 'trailer_big', 'Big trailer', true, array( 'brand' => 'Example Co', 'length_ft' => 20.0 ) ),
				ZDZ_Test_Rpl::vehicle( 'trailer_new', 'New trailer' ),
				ZDZ_Test_Rpl::vehicle( 'trailer_off', 'Parked trailer', false ),
				array( 'key' => 'truck_1', 'kind' => 'truck', 'name' => 'Box truck', 'on' => true ),
			),
			array( 'trailer_big' => array( self::ANN ), 'trailer_off' => array( self::ANN ) )
		);
		$this->assertSame( array( 'trailer_big', 'trailer_new', 'trailer_off' ), array_keys( ZRP_Mkt::trailers() ), 'only trailers, by their own keys' );
		$this->assertSame( array( 'trailer_big' ), array_keys( ZRP_Mkt::trailers_for( self::ANN ) ) );
		$this->assertSame( array( 'trailer_big', 'trailer_new' ), array_keys( ZRP_Mkt::trailers_for( self::OWNER ) ), 'the admin tier takes any that is on' );
		$this->assertSame( array(), ZRP_Mkt::trailers_for( self::BO ), 'no answer, or a no, is no' );
		$this->refused( 'no_tow', 403, ZDZ_Test_Rpl::log( self::BO, 'trailer' ) );
		$this->refused( 'not_this_trailer', 403, ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'trailer_new' ) ) );
		$this->refused( 'trailer_off', 409, ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'trailer_off' ) ) );
		$it = ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$this->assertSame( 'trailer_big', $it['trailer'], 'the vehicle\'s own key is kept with the log' );
		$this->assertEqualsWithDelta( 6.096, ZRP_Mkt::longest_m(), 0.001 );
		$this->assertSame( array( 1, 0 ), array( ZRP_Mkt::boot_for( self::ANN )['may']['tow'], ZRP_Mkt::boot_for( self::BO )['may']['tow'] ) );
	}

	public function test_a_business_with_no_trailer_is_told_so_and_its_own_list_is_not_used_instead(): void {
		ZDZ_Test_Rpl::team( array() );
		$this->assertSame( array(), ZRP_Mkt::trailers(), 'Team Roles says none' );
		$this->refused( 'no_trailer', 409, ZDZ_Test_Rpl::log( self::OWNER, 'trailer' ) );
		$this->assertSame( array( 'signs' ), array_column( ZRP_Mkt::filter_actions( array(), self::OWNER ), 'key' ), 'only the yard signs are offered' );
		$this->assertSame( 0.0, ZRP_Mkt::longest_m() );
	}

	public function test_holding_the_app_through_a_trailer_needs_a_yes_from_team_roles(): void {
		$this->assertSame( array( 'hours' ), ZRP_Mkt::filter_grant( array( 'hours' ), self::BO ), 'no list of vehicles: nobody gets the app this way' );
		ZDZ_Test_Rpl::team( array( ZDZ_Test_Rpl::vehicle( 'trailer_big', 'Big trailer' ) ), array( 'trailer_big' => array( self::BO, ZDZ_Test_Rpl::DEVICE, ZDZ_Test_Rpl::PV ) ) );
		$this->assertSame( array( 'hours', 'route-planner' ), ZRP_Mkt::filter_grant( array( 'hours' ), self::BO ) );
		$this->assertSame( array(), ZRP_Mkt::filter_grant( array(), self::ANN ) );
		$this->assertSame( array(), ZRP_Mkt::filter_grant( array(), ZDZ_Test_Rpl::DEVICE ) );
		$this->assertSame( array(), ZRP_Mkt::filter_grant( array(), ZDZ_Test_Rpl::PV ) );
		ZDZ_Test_Rpl::team( array( ZDZ_Test_Rpl::vehicle( 'trailer_big', 'Big trailer', false ) ), array( 'trailer_big' => array( self::BO ) ) );
		$this->assertSame( array(), ZRP_Mkt::filter_grant( array(), self::BO ), 'a trailer that is off grants nothing' );
	}

	public function test_where_vehicles_are_asked_for_and_none_are_kept_the_general_answer_for_driving_decides(): void {
		$who = array();
		ZDZ_Test_Rpl::filter( 'zdz_company_vehicles', function ( $x ) { return $x; } );
		ZDZ_Test_Rpl::filter( 'zdz_person_can', function ( $x, $uid, $what ) use ( &$who ) {
			$who[] = $what;
			return array( 'can' => self::BO === $uid, 'level' => 'can', 'why' => '' );
		} );
		$this->assertNull( ZRP_Mkt::team_trailers() );
		$this->assertSame( array( array( 'route-planner' ), array() ), array( ZRP_Mkt::filter_grant( array(), self::BO ), ZRP_Mkt::filter_grant( array(), self::ANN ) ) );
		$this->assertSame( array( array( 'big', 'demo' ), array() ), array( array_keys( ZRP_Mkt::trailers_for( self::BO ) ), ZRP_Mkt::trailers_for( self::ANN ) ), 'and it decides for this app\'s own list' );
		$this->assertSame( array( 'drive_company_vehicle' ), array_values( array_unique( $who ) ) );
	}

	public function test_a_trailer_switched_off_is_offered_to_nobody_and_says_so_itself(): void {
		$old = ZRP_Mkt::trailers()['old'];
		$this->assertSame( array( true, false ), array( ZRP_Mkt::may_take( self::ANN, $old ), isset( ZRP_Mkt::trailers_for( self::ANN )['old'] ) ), 'theirs to take, and off the list' );
		$this->refused( 'trailer_off', 409, ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'old' ) ) );
		ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'demo' ) );
		$this->refused( 'trailer_off', 409, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'trailer' => 'old' ) ) );
	}

	public function test_a_trailer_no_longer_on_any_list_is_still_named_plainly(): void {
		$it = ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'demo' ) );
		$this->assertSame( 'Demo trailer', $it['title'] );
		ZDZ_Test_Rpl::set( 'mkt_trailers', array() );
		$this->assertSame( array( 'Trailer', '' ), array( ZDZ_Test_Rpl::item( 1 )['title'], ZDZ_Test_Rpl::item( 1 )['color'] ) );
	}

	public function test_the_next_log_starts_from_this_persons_last_trailer(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer', array( 'trailer' => 'demo' ) );
		$this->assertSame( 'demo', ZDZ_Test_Rpl::log( self::ANN, 'trailer' )['trailer'] );
		$this->assertSame( 'demo', ZRP_Mkt::boot_for( self::ANN )['trailer'] );
		$this->assertSame( 'big', ZDZ_Test_Rpl::log( self::BO, 'trailer' )['trailer'], 'someone else starts from the first' );
	}

	/* ── pick-up ───────────────────────────────────────────────────────────────── */

	public function test_where_a_trailer_was_left_is_measured_and_never_kept(): void {
		$this->parked( self::ANN, 40.0, -90.0 );
		ZDZ_Test_Rpl::later( 5 * 3600 );
		$r = ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => 1 ) );
		$this->assertSame( array( 'app' => 'route-planner', 'kind' => 'trailer_end', 'ref' => 'p1' ), $r['camera'] );
		$this->assertSame( array( 'incomplete', 'end' ), array( $r['item']['status'], $r['item']['next']['role'] ), 'picked up counts with its photo too' );
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_end', 40.01, -90.02 );
		$it  = ZDZ_Test_Rpl::item( 1 );
		$this->assertSame( array( 'back', 'done', '5 h' ), array( $it['status'], $it['section'], $it['out_for'] ) );
		$this->assertEqualsWithDelta( 2034, $it['moved_m'], 5 );
		$this->assertSame( array( 40.0, -90.0 ), $it['pin'], 'the pin stays where it stood' );
		$this->assertStringNotContainsString( '40.01', json_encode( array( ZRP_Mkt::get( 1 ), $it ) ), 'where it was left is in no column and no answer' );
		$this->assertStringNotContainsString( '90.02', json_encode( array( ZRP_Mkt::get( 1 ), $it ) ) );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $mid )['privacy'], 'and its photo is its taker\'s own' );
		$this->assertSame( array( $mid ), ZRP_Mkt::filter_where( null, self::ANN, 'trailer:1' )['never'], 'never listed on the parking either' );
	}

	public function test_a_pick_up_photo_is_private_even_when_it_links_to_nothing(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_end', 40.01, -90.02 );
		$this->assertNull( ZRP_Mkt::get( 1 )['end_media'], 'a parking that never counted is not ended' );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $mid )['privacy'] );
		$this->refused( 'no_start', 409, ZRP_Mkt::link( 1, 'end', 0, ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 ), null, self::ANN ) );
	}

	public function test_a_photo_that_could_not_be_made_private_is_tried_again(): void {
		$this->parked();
		$GLOBALS['wpdb']->fail = '/^UPDATE wp_zdz_user_media SET privacy/';
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_end', 40.01, -90.02 );
		$this->assertSame( 'team', ZDZ_Test_Rpl::media( $mid )['privacy'] );
		ZRP_Mkt::retry_private();
		$this->assertSame( array( $mid ), get_option( 'zrp_photos_to_private' ), 'still on the list while it fails' );
		$GLOBALS['wpdb']->fail = '';
		ZRP_Mkt::retry_private();
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $mid )['privacy'] );
		$this->assertSame( array(), get_option( 'zrp_photos_to_private' ) );
	}

	public function test_log_it_here_starts_a_new_parking_from_the_same_photo_once(): void {
		$this->parked( self::ANN, 40.0, -90.0 );
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, 1, 'trailer_end', 40.0, -90.002 );
		$this->assertFalse( ZDZ_Test_Rpl::item( 1 )['can']['again'], 'moved a little: nothing is asked' );
		$this->parked( self::ANN, 40.0, -90.0 );
		$mid = ZDZ_Test_Rpl::shoot( self::ANN, 2, 'trailer_end', 40.01, -90.0 );
		$this->assertTrue( ZDZ_Test_Rpl::item( 2 )['can']['again'] );
		$this->assertFalse( ZDZ_Test_Rpl::item( 2, self::OWNER )['can']['again'], 'only whoever picked it up knows' );
		ZDZ_Test_Rpl::be( self::ANN );
		$r = ZDZ_Test_Rpl::post( 'rest_again', array( 'id' => 2 ) );
		$this->assertSame( array( 'out', array( 40.01, -90.0 ), 'big' ), array( $r['item']['status'], $r['item']['pin'], $r['item']['trailer'] ) );
		$this->assertSame( (string) $mid, ZRP_Mkt::get( 3 )['start_media'] );
		$this->assertFalse( ZDZ_Test_Rpl::item( 2 )['can']['again'], 'once' );
		$this->assertInstanceOf( WP_Error::class, ZDZ_Test_Rpl::post( 'rest_again', array( 'id' => 2 ) ) );
		$this->assertSame( array(), array_values( array_intersect( array( $mid ), ZRP_Mkt::filter_where( null, self::ANN, 'trailer:3' )['never'] ) ), 'its own proof is never held back from it' );
	}

	/* ── when it is due ────────────────────────────────────────────────────────── */

	public function test_the_next_stay_is_as_long_as_the_last_one_of_the_same_trailer(): void {
		$this->parked();
		$GLOBALS['wpdb']->elsewhere( "UPDATE wp_zrp_placements SET due_at = '2026-01-05 22:00:00' WHERE id = 1" );
		$this->assertSame( '2026-01-05T22:00', $this->parked()['due_at'], 'six hours, as last time' );
		$this->assertSame( '2026-01-07T16:00', $this->parked( self::ANN, 40.0, -90.0, array( 'trailer' => 'demo' ) )['due_at'], 'another trailer: two days' );
		$this->assertSame( '2026-01-07T16:00', $this->parked( self::BO )['due_at'], 'another person: two days' );
	}

	public function test_overdue_and_due_today_are_said_and_come_first(): void {
		$this->parked( self::ANN, 40.0, -90.0 );
		ZDZ_Test_Rpl::at( '2026-01-07 10:00:00' );
		$this->parked( self::ANN, 40.0, -90.0, array( 'trailer' => 'demo' ) );
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$this->assertSame( array( 'incomplete', 'due', 'out' ), array_column( ZRP_Mkt::listing( self::ANN )['items'], 'status' ) );
		ZDZ_Test_Rpl::at( '2026-01-07 19:00:00' );
		$items = ZRP_Mkt::listing( self::ANN )['items'];
		$this->assertSame( array( 'incomplete', 'overdue', 'out' ), array_column( $items, 'status' ) );
		$this->assertSame( array( true, 'overdue 3 h' ), array( $items[1]['overdue'], $items[1]['left'] ) );
	}

	/* ── yard signs ────────────────────────────────────────────────────────────── */

	public function test_every_sign_photo_is_a_sign_where_it_stands(): void {
		ZDZ_Test_Rpl::roads();
		$it = $this->drop( array( array( 40.0001, -90.0001 ), array( 40.0019, -90.0001 ) ), self::ANN, array( 'design' => 'corner' ) );
		$this->assertSame( array( 2, 2, 0, 0 ), array( $it['count']['total'], $it['count']['out'], $it['count']['back'], $it['count']['incomplete'] ) );
		$this->assertSame( 'Example Pkwy & Model Rd +1 more', $it['where'] );
		$this->assertSame( array( 'Example Pkwy & Model Rd', 'Example Pkwy & Sample Ln' ), array_column( $it['signs'], 'where' ) );
		$this->assertSame( array( 1, 2 ), array_column( $it['signs'], 'n' ) );
		$this->assertSame( '2026-02-02T16:00', $it['due_at'], 'four weeks out in the world' );
		$this->assertSame( array( 'corner', 'Corner sign', 'Lamp repair' ), array( $it['design'], $it['design_name'], $it['promoting'] ) );
		$read = $GLOBALS['zdz_test_rpl_roads_read'];
		ZDZ_Test_Rpl::shoot( self::ANN, 1, 'sign', 40.0003, -90.0002 );
		$this->assertSame( array( 3, $read ), array( ZDZ_Test_Rpl::item( 1 )['count']['total'], $GLOBALS['zdz_test_rpl_roads_read'] ), 'a sign close to one already logged reads the roads no second time' );
	}

	public function test_a_sign_at_a_customers_home_is_due_sooner_and_only_its_project_learns_whose(): void {
		$this->at_a_home();
		$it  = $this->drop( array( array( 40.0, -90.0 ) ) );
		$row = ZRP_Mkt::sign( 1 );
		$this->assertSame( array( '1', 'auto', ZDZ_Test_Rpl::PROJECT ), array( $row['at_home'], $row['home_by'], $row['home_project'] ), 'the Project\'s id is kept as text, whole' );
		$this->assertSame( '2026-01-19T16:00', $it['due_at'], 'two weeks at a home' );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( (int) $row['media_id'] )['privacy'], 'its place is the house\'s: the photo is its taker\'s own' );
		$everywhere = json_encode( array( $it, ZRP_Mkt::listing( self::ANN ), ZRP_Mkt::listing( self::OWNER ), ZRP_Mkt::filter_items( array(), self::ANN ), ZRP_Mkt::filter_my_next( array(), self::ANN ), ZRP_Mkt::filter_where( null, self::ANN, 'signs:1' ) ) );
		$this->assertStringNotContainsString( ZDZ_Test_Rpl::PROJECT, $everywhere, 'no list, item or step carries the Project' );
		$out = ZRP_Mkt::filter_photo_projects( array(), array( (int) $row['media_id'], 999 ) );
		$this->assertSame( array( 'project' => ZDZ_Test_Rpl::PROJECT, 'kind' => 'home_sign' ), $out[ (int) $row['media_id'] ] );
		$this->assertSame( array( 'zdz-route-planner' ), $out['answered'] );
		$this->assertArrayNotHasKey( 999, $out );
	}

	public function test_a_number_is_never_taken_for_a_projects_id(): void {
		foreach ( array( 5, 0, '', null, 1.5, true, array( 'x' ), "01J8\nx", '01J8 x', str_repeat( 'x', 65 ) ) as $bad ) {
			$this->assertSame( '', ZRP_Mkt::project_id( $bad ) );
		}
		$this->assertSame( ZDZ_Test_Rpl::PROJECT, ZRP_Mkt::project_id( ZDZ_Test_Rpl::PROJECT ) );
		$this->at_a_home( 17 );
		$this->assertSame( array( 0, '' ), ZRP_Mkt::home_of( 40.0, -90.0, 10, self::ANN ) );
		$this->at_a_home( ZDZ_Test_Rpl::PROJECT, false );
		$this->assertSame( array( 0, '' ), ZRP_Mkt::home_of( 40.0, -90.0, 10, self::ANN ), 'not sure is not at a home' );
	}

	public function test_a_person_corrects_whether_a_sign_is_at_a_home(): void {
		$this->drop( array( array( 40.0, -90.0 ) ) );
		$mid = (int) ZRP_Mkt::sign( 1 )['media_id'];
		$this->assertSame( 'team', ZDZ_Test_Rpl::media( $mid )['privacy'] );
		$r = ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'home' ) );
		$this->assertSame( array( true, '2026-01-19T16:00' ), array( $r['item']['signs'][0]['at_home'], $r['item']['due_at'] ) );
		$this->assertSame( array( 'person', 'private' ), array( ZRP_Mkt::sign( 1 )['home_by'], ZDZ_Test_Rpl::media( $mid )['privacy'] ) );
		$r = ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'world' ) );
		$this->assertSame( array( false, '2026-02-02T16:00' ), array( $r['item']['signs'][0]['at_home'], $r['item']['due_at'] ) );
		$this->assertSame( 'private', ZDZ_Test_Rpl::media( $mid )['privacy'], 'a photo made private stays so' );
	}

	public function test_signs_are_ticked_off_and_the_drop_is_done_when_none_is_out(): void {
		$this->drop( array( array( 40.0, -90.0 ), array( 40.001, -90.0 ), array( 40.002, -90.0 ) ) );
		ZDZ_Test_Rpl::later( 3600 );
		$tick = function ( $sid, $act, array $more = array() ) { return ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => $sid, 'act' => $act ) + $more ); };
		$r = $tick( 1, 'got', array( 'lat' => 40.0, 'lng' => -90.0001 ) );
		$this->assertSame( array( 1, 2, 'out' ), array( $r['item']['count']['back'], $r['item']['count']['out'], $r['item']['status'] ) );
		$r = $tick( 2, 'got', array( 'lat' => 40.02, 'lng' => -90.0 ) );
		$this->assertNotEmpty( $r['ask'], 'far from the sign: asked first' );
		$this->assertSame( 'out', ZRP_Mkt::sign( 2 )['state'] );
		$r = $tick( 2, 'got', array( 'lat' => 40.02, 'lng' => -90.0, 'sure' => 1 ) );
		$this->assertSame( 'back', ZRP_Mkt::sign( 2 )['state'] );
		$r = $tick( 3, 'missing' );
		$this->assertSame( array( 'back', 'done', '2 of 3 back, 1 missing' ), array( $r['item']['status'], $r['item']['section'], $r['item']['line'] ) );
		$r = $tick( 3, 'out' );
		$this->assertSame( array( 'out', 1 ), array( $r['item']['status'], $r['item']['count']['out'] ), 'undone: it is out again' );
	}

	public function test_a_sign_logged_without_a_photo_waits_for_one(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$this->refused( 'no_fix', 400, ZDZ_Test_Rpl::post( 'rest_sign_nophoto', array( 'id' => 1 ) ) );
		$r = ZDZ_Test_Rpl::post( 'rest_sign_nophoto', array( 'id' => 1, 'lat' => 40.0, 'lng' => -90.0, 'acc' => 12 ) );
		$this->assertSame( array( 'kind' => 'sign_photo', 'ref' => 's1' ), array_diff_key( $r['camera'], array( 'app' => 1 ) ) );
		$this->assertSame( array( 'incomplete', 1, 0 ), array( $r['item']['status'], $r['item']['count']['incomplete'], $r['item']['count']['live'] ) );
		$this->assertSame( array(), ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0, 'lng' => -90.0 ) ) );
		ZDZ_Test_Rpl::shoot( self::ANN, 1, 'sign_photo', 40.0001, -90.0 );
		$it = ZDZ_Test_Rpl::item( 1 );
		$this->assertSame( array( 'out', 1, 1, array( 40.0001, -90.0 ) ), array( $it['status'], $it['count']['total'], $it['count']['live'], $it['signs'][0]['pin'] ), 'the photo\'s own place stands' );
	}

	public function test_what_a_drop_holds_and_a_day_allows_is_limited(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		for ( $i = 1; $i <= ZRP_Mkt::MAX_SIGNS; $i++ ) {
			$GLOBALS['wpdb']->elsewhere( "INSERT INTO wp_zrp_signs ( placement_id, n, user_id, state, created_at, updated_at ) VALUES ( 1, $i, 8, 'out', '2026-01-05 16:00:00', '2026-01-05 16:00:00' )" );
		}
		$this->refused( 'too_many', 409, ZRP_Mkt::link( 1, 'sign', 0, ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 ), null, self::ANN ) );
		$this->refused( 'too_many', 409, ZDZ_Test_Rpl::post( 'rest_sign_nophoto', array( 'id' => 1, 'lat' => 40.0, 'lng' => -90.0 ) ) );
		$GLOBALS['zdz_test_transients']['zrp_mkt_n_8_20260105'] = ZRP_Mkt::MAX_LOGS;
		$this->refused( 'enough', 429, ZDZ_Test_Rpl::log( self::ANN, 'signs' ) );
	}

	/* ── photos that arrive later ──────────────────────────────────────────────── */

	public function test_the_same_tap_sent_twice_is_one_log_and_the_camera_finds_it_by_its_key(): void {
		$a = ZDZ_Test_Rpl::log( self::ANN, 'signs', array( 'client' => 'tapkey0001' ) );
		$b = ZDZ_Test_Rpl::log( self::ANN, 'signs', array( 'client' => 'tapkey0001' ) );
		$this->assertSame( $a['id'], $b['id'] );
		$mid = ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 );
		ZRP_Mkt::camera_saved( $mid, ZRP_Mkt::cam( 'sign', 'ctapkey0001' ), self::ANN );
		$this->assertCount( 1, ZRP_Mkt::signs_of( 1 ) );
		ZRP_Mkt::camera_saved( ZDZ_Test_Rpl::photo( self::BO, 40.0, -90.0 ), ZRP_Mkt::cam( 'sign', 'ctapkey0001' ), self::BO );
		ZRP_Mkt::camera_saved( ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 ), array( 'app' => 'zdz-notes', 'kind' => 'sign', 'ref' => 'p1' ), self::ANN );
		ZRP_Mkt::camera_saved( ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0 ), ZRP_Mkt::cam( 'sign', 'p1 OR 1=1' ), self::ANN );
		$this->assertCount( 1, ZRP_Mkt::signs_of( 1 ), 'another person\'s key, another app\'s photo and a bad reference link nothing' );
	}

	public function test_photos_still_on_their_way_are_found_when_they_land(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$r = ZDZ_Test_Rpl::post( 'rest_captures', array( 'id' => 1, 'role' => 'sign', 'uids' => array( 'capture-0001', 'capture-0002', 'capture-0003', 'bad id!', 'capture-0001' ) ) );
		$this->assertSame( 3, $r['waiting'] );
		ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0, array( 'uid' => 'capture-0001' ) );
		ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0, array( 'uid' => 'capture-0002', 'captured_at' => '2026-01-05 15:40:00' ) );
		ZDZ_Test_Rpl::photo( self::ANN, 40.0, -90.0, array( 'uid' => 'capture-0003', 'for' => ZRP_Mkt::cam( 'sign', 'p77' ) ) );
		$this->assertSame( 1, ZRP_Mkt::listing( self::ANN )['items'][0]['count']['total'], 'one taken long before the log, and one said to be for another, are not its signs' );
		$this->assertNull( ZRP_Mkt::get( 1 )['expect'], 'nothing waits any more' );
	}

	public function test_a_photo_not_seen_in_a_week_is_no_longer_waited_for(): void {
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		ZDZ_Test_Rpl::post( 'rest_captures', array( 'id' => 1, 'role' => 'sign', 'uids' => array( 'capture-0001' ) ) );
		ZDZ_Test_Rpl::later( 8 * 86400 );
		ZRP_Mkt::listing( self::ANN );
		$this->assertNull( ZRP_Mkt::get( 1 )['expect'] );
	}

	/* ── change and undo ───────────────────────────────────────────────────────── */

	public function test_undo_within_the_time_or_while_nothing_counts(): void {
		$this->parked();
		ZDZ_Test_Rpl::later( ZRP_Mkt::UNDO_S + 1 );
		$this->refused( 'too_late', 409, ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => 1 ) ) );
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		ZDZ_Test_Rpl::later( 5 * 86400 );
		$this->assertTrue( ZDZ_Test_Rpl::item( 2 )['can']['undo'], 'no photo of it ever counted: any time' );
		ZDZ_Test_Rpl::be( self::OWNER );
		$this->refused( 'too_late', 409, ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => 2 ) ) );
		ZDZ_Test_Rpl::be( self::ANN );
		$this->assertNotInstanceOf( WP_Error::class, ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => 2 ) ) );
		$this->assertSame( 'undone', ZRP_Mkt::get( 2 )['state'] );
		$this->assertFalse( ZRP_Mkt::sees( ZRP_Mkt::get( 2 ), self::OWNER ), 'off every list' );
	}

	public function test_only_what_is_on_the_lists_can_be_chosen(): void {
		$this->drop( array( array( 40.0, -90.0 ) ) );
		$this->refused( 'promote', 400, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'promoting' => 'Something else' ) ) );
		$this->refused( 'design', 400, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'design' => 'nope' ) ) );
		$this->refused( 'nothing', 400, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1 ) ) );
		$r = ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'design' => 'yard' ) );
		$this->assertSame( array( 'yard', 'Rug cleaning' ), array( $r['item']['design'], $r['item']['promoting'] ), 'what the design promotes comes with it' );
		$this->assertSame( array( 'yard', 'Rug cleaning' ), array( ZRP_Mkt::sign( 1 )['design'], ZRP_Mkt::sign( 1 )['promoting'] ), 'and its signs follow' );
		$r = ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 1, 'promoting' => 'Lamp repair' ) );
		$this->assertSame( array( 'yard', 'Lamp repair' ), array( $r['item']['design'], $r['item']['promoting'] ) );
		$this->assertSame( array( 'yard', 'Lamp repair' ), array( ZRP_Mkt::boot_for( self::ANN )['design'], ZRP_Mkt::boot_for( self::ANN )['promoting'] ), 'the next drop starts from them' );
		$this->parked();
		$r = ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 2, 'trailer' => 'demo' ) );
		$this->assertSame( array( 'demo', 'Rug cleaning' ), array( $r['item']['trailer'], $r['item']['promoting'] ), 'its banner comes with it' );
		$this->refused( 'trailer_off', 409, ZDZ_Test_Rpl::post( 'rest_change', array( 'id' => 2, 'trailer' => 'old' ) ) );
	}

	public function test_another_app_may_keep_what_we_promote_and_silence_changes_nothing(): void {
		$own = array( 'Rug cleaning', 'Lamp repair' );
		$this->assertSame( $own, ZRP_Mkt::promote() );
		foreach ( array( null, array(), 'Deck repair', array( '', array( 'x' ) ) ) as $none ) {
			$asked = 'nothing';
			ZDZ_Test_Rpl::filter( 'zdz_marketing_promote_list', function ( $x ) use ( $none, &$asked ) { $asked = $x; return $none; } );
			$this->assertSame( array( $own, null ), array( ZRP_Mkt::promote(), $asked ), 'no list from there: the one in Settings' );
		}
		ZDZ_Test_Rpl::filter( 'zdz_marketing_promote_list', function ( $x ) { return array( ' Deck repair ', '', 'Deck repair', 'Fence painting' ); } );
		$this->assertSame( array( 'Deck repair', 'Fence painting' ), ZRP_Mkt::promote() );
	}

	public function test_a_business_with_no_designs_and_no_list_still_logs_signs(): void {
		$GLOBALS['zdz_test_options']['zrp_sign_designs'] = array();
		ZDZ_Test_Rpl::set( 'trailer_signs', '' );
		$it = $this->drop( array( array( 40.0, -90.0 ) ) );
		$this->assertSame( array( 'out', '', '', '' ), array( $it['status'], $it['design'], $it['design_name'], $it['promoting'] ) );
		$boot = ZRP_Mkt::boot_for( self::ANN );
		$this->assertSame( array( array(), '', array(), '' ), array( $boot['promote'], $boot['promoting'], $boot['designs'], $boot['design'] ) );
	}

	/* ── places in words ───────────────────────────────────────────────────────── */

	public function test_the_nearest_crossing_is_named_never_a_house(): void {
		$road = function ( $name, array $path, array $more = array() ) { return $more + array( 'name' => $name, 'path' => $path ); };
		$net  = array(
			$road( 'Main Example St', array( array( 40.0, -90.0 ), array( 40.0, -89.99 ) ), array( 'left_jurisdiction' => 'aa', 'right_jurisdiction' => 'BB' ) ),
			$road( 'Zed Ct', array( array( 40.0, -90.0 ), array( 40.001, -90.0 ) ) ),
			$road( 'Alpha Way', array( array( 40.0, -90.0 ), array( 39.999, -90.0 ) ) ),
		);
		$this->assertSame( array( 'Main Example St & Alpha Way', 'AA' ), ZRP_Mkt::crossing( $net, 40.0002, -89.999, 120 ), 'roads meet by their points where the region numbers no road ends; the code is of the point\'s side' );
		$this->assertSame( array( 'Main Example St & Alpha Way', 'BB' ), ZRP_Mkt::crossing( $net, 39.9998, -89.999, 120 ) );
		$net[1]['major'] = true;
		$this->assertSame( 'Main Example St & Zed Ct', ZRP_Mkt::crossing( $net, 40.0002, -89.999, 120 )[0], 'a major road is named first' );
		$this->assertSame( array( '', '' ), ZRP_Mkt::crossing( $net, 40.01, -89.999, 120 ), 'no road near: nothing is made up' );
		$this->assertSame( array( 'Lone Example Rd', '' ), ZRP_Mkt::crossing( array( $road( 'Lone Example Rd', array( array( 40.0, -90.0 ), array( 40.0, -89.99 ) ), array( 'left_jurisdiction' => 'not a code' ) ) ), 40.0, -89.999, 120 ) );
		$this->assertSame( array( '', '' ), ZRP_Mkt::crossing( array( $road( '', array( array( 40.0, -90.0 ), array( 40.0, -89.99 ) ) ), $road( 'Broken', array( array( 40.0, -90.0 ) ) ), 'x' ), 40.0, -90.0, 120 ) );
	}

	public function test_without_the_roads_a_log_still_has_its_pin_and_is_named_later(): void {
		$it = $this->parked();
		$this->assertSame( array( 'out', '', array( 40.0005, -90.0001 ) ), array( $it['status'], $it['where'], $it['pin'] ) );
		ZDZ_Test_Rpl::roads();
		$this->assertSame( 'Example Pkwy & Model Rd', ZRP_Mkt::listing( self::ANN )['items'][0]['where'], 'named once someone who may read the roads opens the list' );
	}

	public function test_distances_and_times_read_the_way_the_business_writes_them(): void {
		$this->assertSame( array( '492 ft', '0.7 mi', '0 ft' ), array( ZRP_Mkt::far( 150 ), ZRP_Mkt::far( 1100 ), ZRP_Mkt::far( -4 ) ) );
		$this->assertSame( array( '1 d 4 h', '3 h', '25 min', '1 min' ), array( ZRP_Mkt::span( 100800 ), ZRP_Mkt::span( 10900 ), ZRP_Mkt::span( 1500 ), ZRP_Mkt::span( 5 ) ) );
		$this->assertSame( array( 150, 25 ), array( ZRP_Mkt::metres( 'got' ), ZRP_Mkt::metres( 'where_sign' ) ) );
		ZDZ_Test_Rpl::filter( 'zrp_mkt_metres', function ( $d ) { return array( 'got' => 60, 'where_sign' => 'x', 'new_spot' => 99999 ) + $d; } );
		$this->assertSame( array( 60, 25, 5000 ), array( ZRP_Mkt::metres( 'got' ), ZRP_Mkt::metres( 'where_sign' ), ZRP_Mkt::metres( 'new_spot' ) ), 'a business sets its own, within limits' );
	}

	/* ── what other apps ask ───────────────────────────────────────────────────── */

	public function test_the_items_projects_shows(): void {
		$this->parked();
		$this->drop( array( array( 40.0, -90.0 ) ), self::BO );
		$items = ZRP_Mkt::filter_items( array( array( 'key' => 'walk:4' ) ), self::OWNER );
		$this->assertSame( array( 'walk:4', 'signs:2', 'trailer:1' ), array_column( $items, 'key' ), 'added to what other apps answered' );
		$one = $items[2];
		$this->assertSame( array( 'route-planner', array( 'app' => 'route-planner', 'options' => array( 'mkt' => 1 ) ) ), array( $one['app'], $one['open'] ) );
		foreach ( array( 'color', 'signs', 'can', 'history' ) as $k ) {
			$this->assertArrayNotHasKey( $k, $one );
		}
		$this->assertSame( array( 'signs:2' ), array_column( ZRP_Mkt::filter_items( array(), self::BO, array( 'mine' => true ) ), 'key' ) );
		$this->assertSame( array(), ZRP_Mkt::filter_items( array(), self::OWNER, array( 'mine' => true ) ) );
		$this->assertSame( array( 'trailer', 'signs' ), array_column( ZRP_Mkt::filter_actions( array(), self::ANN ), 'key' ) );
	}

	public function test_what_stands_at_a_point_now_and_never_whose(): void {
		$this->parked( self::ANN, 40.0, -90.0 );
		$this->drop( array( array( 40.0001, -90.0 ), array( 40.0002, -90.0 ) ), self::BO );
		$here = ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0001, 'lng' => -90.0 ), '2026-01-05 16:30:00' );
		$this->assertSame( array( 'trailer:1', 'signs:2' ), array_column( $here, 'key' ), 'a drop once, however many signs' );
		$this->assertSame( array( 'key', 'kind', 'm', 'area' ), array_keys( $here[0] ), 'keys and metres only' );
		$this->assertSame( array( 'trailer:1' ), array_column( ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0006, 'lng' => -90.0 ), '2026-01-05 16:30:00' ), 'key' ), 'a sign is found closer by than a trailer' );
		$this->assertSame( array(), ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0, 'lng' => -90.0 ), '2026-01-05 15:00:00' ), 'before it was placed' );
		ZDZ_Test_Rpl::later( 60 );
		ZDZ_Test_Rpl::be( self::ANN );
		ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => 1 ) );
		$this->assertSame( array(), ZRP_Mkt::filter_here( array(), array( 'lat' => 40.0006, 'lng' => -90.0 ), '2026-01-05 16:30:00' ), 'Pick up pressed: it no longer stands there' );
	}

	public function test_where_a_parking_or_a_drop_stood_and_when(): void {
		$this->parked( self::ANN, 40.0, -90.0 );
		$w = ZRP_Mkt::filter_where( null, self::ANN, 'trailer:1' );
		$this->assertSame( array( 'trailer:1', 'trailer', 'route-planner', 'Big trailer', true ), array( $w['key'], $w['kind'], $w['app'], $w['label'], $w['mine'] ) );
		$this->assertSame( array( 'name' => 'the trailer', 'at' => array( 40.0, -90.0, 75 ), 'from' => '2026-01-05 16:00:00', 'to' => '2026-01-05 16:00:00' ), $w['spans'][0] );
		$this->assertSame( array( 1 ), $w['proof'] );
		$this->assertNull( ZRP_Mkt::filter_where( null, self::BO, 'trailer:1' ), 'not theirs to see' );
		$this->assertNull( ZRP_Mkt::filter_where( null, self::ANN, 'signs:1' ), 'the kind must be right' );
		foreach ( array( 'trailer:0', 'trailer:1 ', "trailer:1\n", 'walk:1', 'trailer:1x', array(), null ) as $bad ) {
			$this->assertNull( ZRP_Mkt::filter_where( null, self::ANN, $bad ) );
		}
		$this->assertSame( 'kept', ZRP_Mkt::filter_where( 'kept', self::ANN, 'trailer:1' ), 'another app\'s answer stands' );
		$this->drop( array( array( 40.01, -90.0 ), array( 40.02, -90.0 ) ) );
		ZDZ_Test_Rpl::later( 7200 );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 1, 'act' => 'got' ) );
		ZDZ_Test_Rpl::later( 7200 );
		$w = ZRP_Mkt::filter_where( null, self::OWNER, 'signs:2' );
		$this->assertSame( array( array( 'sign 1', '2026-01-05 18:00:00' ), array( 'sign 2', '2026-01-05 20:00:00' ) ), array_map( function ( $s ) { return array( $s['name'], $s['to'] ); }, $w['spans'] ) );
	}

	public function test_photos_of_signs_at_homes_are_never_listed_on_another_thing(): void {
		$this->at_a_home();
		$this->drop( array( array( 40.0, -90.0 ) ) );
		$mid  = (int) ZRP_Mkt::sign( 1 )['media_id'];
		$walk = array( 'key' => 'walk:9', 'spans' => array( array( 'name' => 'x', 'at' => array( 40.0, -90.0, 50 ), 'from' => '2026-01-05 15:00:00', 'to' => '2026-01-05 17:00:00' ) ), 'proof' => array(), 'never' => array( 77 ) );
		$this->assertSame( array( 77, $mid ), ZRP_Mkt::filter_where_homes( $walk, self::ANN, 'walk:9' )['never'], 'on any app\'s item' );
		$own = ZRP_Mkt::filter_where_homes( ZRP_Mkt::filter_where( null, self::ANN, 'signs:1' ), self::ANN, 'signs:1' );
		$this->assertSame( array( array( $mid ), array() ), array( $own['proof'], $own['never'] ), 'its own proof stays its own' );
		$GLOBALS['wpdb']->fail = '/^SELECT placement_id, media_id/';
		$shut = ZRP_Mkt::filter_where_homes( $walk, self::ANN, 'walk:9' );
		$this->assertSame( array( array(), true, 'walk:9' ), array( $shut['spans'], $shut['never_unread'], $shut['key'] ), 'unread: nothing is matched to it, and it says so' );
		$GLOBALS['wpdb']->fail = '/home_project/';
		$out = ZRP_Mkt::filter_photo_projects( array(), array( $mid ) );
		$this->assertSame( array( 'unread' => true ), $out, 'nor is a photo\'s home guessed' );
	}

	public function test_the_next_steps_a_person_is_given(): void {
		ZDZ_Test_Rpl::roads();
		$this->parked( self::ANN, 40.0005, -90.0001 );
		ZDZ_Test_Rpl::log( self::ANN, 'signs' );
		$rows = ZRP_Mkt::filter_my_next( array( array( 'key' => 'job:1' ) ), self::ANN );
		$now  = array_values( array_filter( $rows, function ( $r ) { return empty( $r['upcoming'] ); } ) );
		$this->assertSame( array( 'job:1', 'mkt:2' ), array_column( $now, 'key' ) );
		$this->assertSame( array( 'mkt_finish', 'marketing', 'Finish logging the yard signs', 'No sign photos yet.' ), array( $now[1]['step'], $now[1]['kind'], $now[1]['label'], $now[1]['why'] ) );
		$this->assertSame( '', $now[1]['project']['id'], 'no Project: the empty text, never 0' );
		$this->assertSame( array( 'app' => 'route-planner', 'options' => array( 'mkt' => 2, 'do' => 'photo' ), 'label' => 'Take or upload the photo' ), $now[1]['start'] );
		$soon = array_values( array_filter( $rows, function ( $r ) { return ! empty( $r['upcoming'] ); } ) );
		$this->assertSame( ZRP_Mkt::later_ok() ? array( 'Pick up Big trailer' ) : array(), array_column( $soon, 'label' ), 'a step that is only coming goes only to a Jobs that can draw one' );
		ZDZ_Test_Rpl::at( '2026-01-07 18:00:00' );
		$move = array_values( array_filter( ZRP_Mkt::filter_my_next( array(), self::ANN ), function ( $r ) { return 'trailer_move' === $r['step']; } ) );
		$this->assertSame( array( 'Move Big trailer', true, true, 'Example Pkwy & Model Rd, Exampleton · out 2 d 2 h · due today 4 pm' ), array( $move[0]['label'], $move[0]['overdue'], $move[0]['top'], $move[0]['why'] ) );
		$this->assertSame( array(), ZRP_Mkt::filter_my_next( array(), self::BO ), 'only a person\'s own' );
		$this->assertContains( 'mkt_finish', ZRP_Mkt::filter_group_steps( array( 'walk' ) ) );
		$this->assertSame( 'broken', ZRP_Mkt::filter_group_steps( 'broken' ) );
	}

	public function test_a_drop_of_mixed_stays_asks_only_for_the_signs_due(): void {
		$this->drop( array( array( 40.0, -90.0 ), array( 40.001, -90.0 ), array( 40.002, -90.0 ) ) );
		ZDZ_Test_Rpl::post( 'rest_sign_act', array( 'sid' => 2, 'act' => 'home' ) );
		$f = ZRP_Mkt::due_first( ZRP_Mkt::signs_of( 1 ) );
		$this->assertSame( array( 1, 2, '2026-01-19', '2026-02-02' ), array( $f['n'], $f['others'], gmdate( 'Y-m-d', $f['due'] ), gmdate( 'Y-m-d', $f['rest_until'] ) ) );
		ZDZ_Test_Rpl::at( '2026-01-19 09:00:00' );
		$it = ZDZ_Test_Rpl::item( 1 );
		$this->assertSame( array( 'due', 'Pick up 1 sign' ), array( $it['status'], $it['next']['label'] ) );
		$row = ZRP_Mkt::filter_my_next( array(), self::ANN )[0];
		$this->assertSame( array( 'signs_pickup', 'Pick up 1 sign' ), array( $row['step'], $row['label'] ) );
		$this->assertStringContainsString( 'the other 2 stay until Mon, Feb 2', $row['why'] );
	}

	/* ── an uploaded photo ─────────────────────────────────────────────────────── */

	/** A small JPEG with a place and a time in its EXIF, or without. */
	private function jpeg( $gps ): string {
		$f = tempnam( sys_get_temp_dir(), 'zdz-rpl' );
		if ( ! $gps ) {
			file_put_contents( $f, "\xFF\xD8\xFF\xD9" );
			return $f;
		}
		$rat  = function ( array $v ) { return implode( '', array_map( function ( $x ) { return pack( 'NN', $x[0], $x[1] ); }, $v ) ); };
		$tag  = function ( $id, $type, $n, $val ) { return pack( 'nnN', $id, $type, $n ) . $val; };
		$when = "2026:01:05 09:15:00\0";
		// IFD0 at 8: ExifIFD and GPS pointers; then the Exif IFD, the GPS IFD and their values
		$exif = 8 + 2 + 24 + 4;
		$gpsd = $exif + 2 + 12 + 4;
		$data = $gpsd + 2 + 48 + 4;
		$t    = "MM\0\x2A" . pack( 'N', 8 )
			. pack( 'n', 2 ) . $tag( 0x8769, 4, 1, pack( 'N', $exif ) ) . $tag( 0x8825, 4, 1, pack( 'N', $gpsd ) ) . pack( 'N', 0 )
			. pack( 'n', 1 ) . $tag( 0x9003, 2, 20, pack( 'N', $data + 48 ) ) . pack( 'N', 0 )
			. pack( 'n', 4 ) . $tag( 1, 2, 2, "N\0\0\0" ) . $tag( 2, 5, 3, pack( 'N', $data ) ) . $tag( 3, 2, 2, "W\0\0\0" ) . $tag( 4, 5, 3, pack( 'N', $data + 24 ) ) . pack( 'N', 0 )
			. $rat( array( array( 40, 1 ), array( 30, 1 ), array( 0, 1 ) ) ) . $rat( array( array( 90, 1 ), array( 15, 1 ), array( 0, 1 ) ) ) . $when;
		file_put_contents( $f, "\xFF\xD8\xFF\xE1" . pack( 'n', strlen( $t ) + 8 ) . "Exif\0\0" . $t . "\xFF\xDA\0\x04\0\0\xFF\xD9" );
		return $f;
	}

	private function upload( $file, array $params, $name = 'photo.jpg' ) {
		ZDZ_Test_Rpl::$file       = $file;
		ZDZ_Test_Rpl::$attachment = 501;
		$r = ZDZ_Test_Rpl::post( 'rest_photo', $params + array( 'id' => 1, 'role' => 'start' ), array( 'photo' => array( 'name' => $name, 'error' => 0, 'size' => 1000 ) ) );
		if ( is_file( $file ) ) {
			unlink( $file );
		}
		return $r;
	}

	public function test_an_uploaded_photo_is_read_from_its_own_file_and_kept_only_when_it_says_where(): void {
		if ( ! ZDZ_Test_Rpl::uploads() ) {
			$this->markTestSkipped( 'another suite stands in for the media library' );
		}
		ZDZ_Test_Rpl::filter( 'zdz_photo_provenance', function ( $x, $att, $a ) { return array( 'verdict' => 'camera', 'app' => $a['app'], 'at' => $a['captured_at'] ); } );
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$r = $this->upload( $this->jpeg( false ), array( 'gps_lat' => 40.0, 'gps_lng' => -90.0 ) );
		$this->refused( 'no_location', 422, $r );
		$this->assertSame( array( 501 ), ZDZ_Test_Rpl::$deleted, 'a place typed into the request never stands in for a photo without one, and the photo is gone again' );
		$this->refused( 'not_image', 415, $this->upload( '', array(), 'plan.pdf' ) );
		$this->refused( 'role', 400, $this->upload( '', array( 'role' => 'sign' ) ) );
		$this->refused( 'no_start', 409, $this->upload( '', array( 'role' => 'end' ) ) );
		if ( ! function_exists( 'exif_read_data' ) ) {
			return;
		}
		$r = $this->upload( $this->jpeg( true ), array( 'gps_lat' => 1.0, 'gps_lng' => 1.0 ) );
		$this->assertTrue( $r['ok'] );
		$this->assertSame( array( array( 40.5, -90.25 ), '2026-01-05T09:15' ), array( $r['item']['pin'], $r['item']['placed_at'] ), 'the file\'s own place and time, not the request\'s' );
		$m = ZDZ_Test_Rpl::media( (int) ZRP_Mkt::get( 1 )['start_media'] );
		$this->assertSame( array( 'zdz-route-planner', 'team' ), array( $m['source_app'], $m['privacy'] ) );
		$this->refused( 'already', 409, $this->upload( $this->jpeg( true ), array() ) );
		$this->assertSame( '1', $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_zdz_user_media' ), 'a photo refused after it was stored is not left behind' );
	}

	public function test_a_heic_photo_takes_the_place_the_page_read_from_it(): void {
		if ( ! ZDZ_Test_Rpl::uploads() ) {
			$this->markTestSkipped( 'another suite stands in for the media library' );
		}
		$f = tempnam( sys_get_temp_dir(), 'zdz-rpl' );
		file_put_contents( $f, "\0\0\0\x18ftypheic\0\0\0\0mif1heic" );
		$this->assertTrue( ZRP_Mkt::is_heif( $f ) );
		$seen = null;
		ZDZ_Test_Rpl::filter( 'zdz_photo_provenance', function ( $x, $att, $a ) use ( &$seen ) { $seen = $a; return array( 'verdict' => 'camera' ); } );
		ZDZ_Test_Rpl::log( self::ANN, 'trailer' );
		$r = $this->upload( $f, array( 'gps_lat' => 40.0, 'gps_lng' => -90.0, 'captured_at' => '2026-01-05T10:00:00', 'time_source' => 'exif' ), 'photo.heic' );
		$this->assertSame( array( array( 40.0, -90.0 ), '2026-01-05T10:00' ), array( $r['item']['pin'], $r['item']['placed_at'] ) );
		$this->assertSame( array( 'page_exif', 'exif', 'zdz-route-planner' ), array( $seen['geo_source'], $seen['time_source'], $seen['app'] ), 'and is marked as the page\'s reading' );
	}
}
