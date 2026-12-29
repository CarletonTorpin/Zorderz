<?php
/**
 * Route Planner: a person's own photo becomes their log, with what is booked ahead, with the reader itself, and with the
 * real order of hooks.
 *
 *   - A booked trailer photographed at its spot is dropped off, as Drop it off does it; parked before and photographed at
 *     its next spot, it is picked up and dropped off by the one photo. Each half is taken back by itself.
 *   - A booked pin is placed by a photo at it, and waits for its sign again when that was not one.
 *   - A question with bookings: the trailer named is dropped off, a refusal that passes leaves the question, Undo undoes.
 *   - One thing at a time for one person: a busy run gives the reading back, two answers at once are one.
 *   - The camera's photo, Media's queue and run, the log, what the person says of it, and what Media keeps of all that.
 *   - "Look through my photos from this week" reads the photos of whoever presses it, and nobody else's.
 *
 * Standalone (its own PHP process), because the unit suite's stand-ins keep one callback a hook.
 * Run: php tests/unit/test-route-planner-photo-logs.php
 */

require __DIR__ . '/support/route-planner-hooks.php';

function register_rest_route( $ns, $path, $args ) { $GLOBALS['zdz_test_rps_routes'][ $ns . $path ] = $args; }
function zml_is_kiosk( int $uid ): bool { return ZDZ_Test_Rpl::DEVICE === $uid; }
function wp_next_scheduled( $h ) { return $GLOBALS['zdz_test_rps_cron'][ $h ] ?? false; }
function wp_schedule_event( $t, $r, $h ) { $GLOBALS['zdz_test_rps_cron'][ $h ] = $t; return true; }
function wp_clear_scheduled_hook( $h ) { unset( $GLOBALS['zdz_test_rps_cron'][ $h ] ); return 1; }
function get_temp_dir() { return sys_get_temp_dir() . '/'; }
/** The image editor the reader's copy is made with: it hands the picture back as it is. */
class ZDZ_Test_Rps_Editor {
	private $path;
	public function __construct( $path ) { $this->path = $path; }
	public function get_size() { return array( 'width' => 640, 'height' => 480 ); }
	public function set_quality( $q ) { return true; }
	public function save( $file, $mime ) { copy( $this->path, $file ); return array( 'path' => $file ); }
}
function wp_get_image_editor( $path ) { return new ZDZ_Test_Rps_Editor( $path ); }

require __DIR__ . '/../bootstrap-unit.php';
require __DIR__ . '/support/route-planner-photos.php';
require __DIR__ . '/support/route-planner-bookings.php';
zdz_test_rps_database();
ZML_See::init();

$ann   = ZDZ_Test_Rpl::ANN;
$bo    = ZDZ_Test_Rpl::BO;
$owner = ZDZ_Test_Rpl::OWNER;
$ok    = 'zdz_test_rps_ok';

/* What the reader is told of a log taken back, and of a question answered. */
$back = array();
$told = array();
add_action( 'zdz_see_taken_back', function ( $m, $half = '' ) use ( &$back ) { $back[] = array( $m, $half ); }, 10, 2 );
add_action( 'zdz_see_answered', function ( $m, $did, $why ) use ( &$told ) { $told[] = array( $m, $did, $why ); }, 10, 3 );
/** Those since this was last asked. */
$since = function ( &$list ) { $x = $list; $list = array(); return $x; };

$site = function ( $at = '2026-01-05 18:00:00', array $uses = array( 'sign' => 'on', 'trailer' => 'on' ) ) use ( &$back, &$told ) {
	ZDZ_Test_Rpp::open( $at, $uses );
	$GLOBALS['wpdb'] = new ZDZ_Test_Rps_DB( dirname( __DIR__, 2 ) );
	zdz_test_rps_take_hooks();
	if ( property_exists( 'ZRP_Book', 'busy' ) ) {
		ZRP_Book::$busy = false;
	}
	$back = array();
	$told = array();
	ZML_See::$now = null;
	return $GLOBALS['wpdb'];
};
$same = function ( $was, $now ) { return array_diff_key( $was, array( 'updated_at' => 1 ) ) === array_diff_key( $now, array( 'updated_at' => 1 ) ); };

/* ── a trailer at the spot it is booked for ──────────────────────────────────── */

$db  = $site();
$b   = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0 );
$was = ZRP_Mkt::get( $b );
$ok( 'someone else at that spot logs nothing', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $bo, 40.0, -90.0 ), $bo, 'big_look' ), 'nothing/no_booking' );
$ok( 'nor a photo a street away', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $ann, 40.003, -90.0 ), $ann, 'big_look' ), 'nothing/no_booking' );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0008, -90.0, -5 );
$ok( 'a photo at the booked spot drops it off', ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' ), 'dropped_off' );
$p = ZRP_Mkt::get( $b );
$ok( 'the photo is its start, and it waits to be confirmed', array( $p['state'], (int) $p['start_media'], $p['start_ok'], $p['see_start'], $p['placed_at'], $p['lat'] ), array( 'out', $mid, '1', '1', '2026-01-05 17:55:00', '40.0008' ) );
$it = ZDZ_Test_Rpl::item( $b );
$ok( 'its card says so', array( $it['see'], $it['can']['seen'] ), array( array( 'what' => 'start', 'n' => 1, 'sign' => 0, 'line' => 'Dropped off from your photo, not confirmed yet.' ), true ) );
$ok( 'its history says how', ZDZ_Test_Rpl::history( $b ), array( "dropped_off photo 8 0 $mid" ) );
$ok( 'It wasn\'t puts it back to booked', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::seen( $ann, $b, 'not', array( 'what' => 'start' ) ) ), 'Put back to booked.' );
$ok( '... exactly as it was', $same( $was, ZRP_Mkt::get( $b ) ) );
$ok( '... with both kept', ZDZ_Test_Rpl::history( $b ), array( "dropped_off photo 8 0 $mid", 'it_wasnt hand 8 0 0' ) );
$ok( '... and the reader told which half', $since( $back ), array( array( $mid, 'start' ) ) );
$ok( 'that photo never drops it off again', ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' ), 'nothing/once' );

/* Undo by hand, minutes later, is the same undo. */
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' );
ZDZ_Test_Rpl::be( $ann );
ZDZ_Test_Rpl::later( 300 );
ZDZ_Test_Rpl::post( 'rest_undo', array( 'id' => $b ) );
$ok( 'Undo puts it back too, and tells the reader', array( $same( $was, ZRP_Mkt::get( $b ) ), $since( $back ) ), array( true, array( array( $mid, 'start' ) ) ) );

/* Not while someone else has it for that time. */
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' );
$db->insert( 'wp_zrp_placements', array( 'kind' => 'trailer', 'trailer' => 'big', 'user_id' => $bo, 'state' => 'planned', 'plan_at' => '2026-01-06 18:00:00', 'plan_due' => '2026-01-08 18:00:00', 'booked_at' => '2026-01-05 18:10:00', 'booked_by' => $bo, 'created_at' => '2026-01-05 18:10:00', 'updated_at' => '2026-01-05 18:10:00' ) );
$r = ZDZ_Test_Rpp::seen( $ann, $b, 'not', array( 'what' => 'start' ) );
$ok( 'booked by someone else since: it stays dropped off, and why', array( ZDZ_Test_Rpp::code( $r ), substr( ZDZ_Test_Rpp::said( $r ), -24 ), ZRP_Mkt::get( $b )['state'], $since( $back ) ), array( 'booked 409', 'So it stays dropped off.', 'out', array() ) );
ZDZ_Test_Rpl::post( 'rest_pickup', array( 'id' => $b ) );
$ok( 'Pick up pressed: nothing is left to confirm', ZDZ_Test_Rpl::item( $b )['see'], null );

/* A booking is only open near its day, and only while the trailer is free. */
$db = $site();
$b  = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0, array( 'plan_at' => '2026-01-08 18:00:00', 'plan_due' => '2026-01-10 18:00:00' ) );
$ok( 'three days early: nothing', ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 ), $ann, 'big_look' ), 'nothing/no_booking' );
ZDZ_Test_Rpp::parked( $bo, 'big', 40.05, -90.0 );
ZDZ_Test_Rpl::at( '2026-01-08 18:10:00' );
$ok( 'the trailer still out where someone else parked it: nothing, and the booking stands', array( ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 ), $ann, 'big_look' ), ZRP_Mkt::get( $b )['state'] ), array( 'nothing/still_out', 'planned' ) );
$ok( 'a photo that logged nothing may be asked about again', count( ZDZ_Test_Rpl::history( $b ) ), 0 );

/* ── parked before, photographed at its next spot ────────────────────────────── */

$db  = $site( '2026-01-04 18:00:00' );
$a   = ZDZ_Test_Rpp::parked( $ann, 'big', 40.05, -90.0 );
ZDZ_Test_Rpl::at( '2026-01-05 18:00:00' );
$b   = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0 );
$w   = array( $a => ZRP_Mkt::get( $a ), $b => ZRP_Mkt::get( $b ) );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$ok( 'one photo picks it up and drops it off', ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' ), 'moved' );
$ok( 'the first parking ended by it, the booking started by it, each to be confirmed', array( ZRP_Mkt::get( $a )['state'], (int) ZRP_Mkt::get( $a )['end_media'], ZRP_Mkt::get( $a )['see_end'], ZRP_Mkt::get( $b )['state'], (int) ZRP_Mkt::get( $b )['start_media'], ZRP_Mkt::get( $b )['see_start'] ), array( 'back', $mid, '1', 'out', $mid, '1' ) );
$ok( 'the pick-up cannot be put back while the trailer is out at the new spot', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::seen( $ann, $a, 'not', array( 'what' => 'end' ) ) ), 'moved 409' );
ZDZ_Test_Rpp::seen( $ann, $b, 'not', array( 'what' => 'start' ) );
$ok( 'the drop-off taken back, then the pick-up', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::seen( $ann, $a, 'not', array( 'what' => 'end' ) ) ), 'Put back: the trailer is still out.' );
$ok( 'both as they were', array( $same( $w[ $a ], ZRP_Mkt::get( $a ) ), $same( $w[ $b ], ZRP_Mkt::get( $b ) ) ), array( true, true ) );
$ok( 'the reader told of each half', $since( $back ), array( array( $mid, 'start' ), array( $mid, 'end' ) ) );

/* ── a drop-off that fails half-way ──────────────────────────────────────────── */

$db  = $site();
$b   = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0 );
$was = ZRP_Mkt::get( $b );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$db->race = function ( $sql ) use ( $db ) {
	if ( preg_match( '/^UPDATE wp_zrp_placements SET .*\bdue_at = \'/', $sql ) ) {
		$db->race = null;
		throw new RuntimeException( 'the connection went' );
	}
};
$ok( 'it is booked again, as if never read', array( ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' ), $same( $was, ZRP_Mkt::get( $b ) ), ZDZ_Test_Rpl::history() ), array( 'nothing/error', true, array() ) );
$ok( 'and may be read again', ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' ), 'dropped_off' );

$db  = $site();
$b   = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0 );
$was = ZRP_Mkt::get( $b );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$db->fail = '/^UPDATE wp_zrp_placements SET start_media = [1-9]/';
$r        = ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'big_look' );
$db->fail = '';
$ok( 'one whose photo does not link is booked again too', array( $r, $same( $was, ZRP_Mkt::get( $b ) ), ZDZ_Test_Rpl::history() ), array( 'nothing/used', true, array() ) );

/* ── "Which trailer is in your photo?", with a booking ───────────────────────── */

$db  = $site();
$b   = ZDZ_Test_Rpb::trailer( $ann, 'demo', 40.0, -90.0 );
$was = ZRP_Mkt::get( $b );
ZDZ_Test_Rpl::roads();
zdz_test_rps_take_hooks();
$mid  = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$twin = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0, 1 );
$ok( 'a look two trailers share, at a spot booked for one of them: asked', array( ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'plain_look' ), ZDZ_Test_Rpp::read( 'trailer', $twin, $ann, 'plain_look' ) ), array( 'asked/which_trailer', 'asked/which_trailer' ) );
$ok( 'one question at a time about the same choice', ZDZ_Test_Rpp::asked( $ann ), array( $twin ) );
if ( property_exists( 'ZRP_Book', 'locks' ) ) {
	ZRP_Book::$locks = array();
	$GLOBALS['zdz_test_transients'] = array();
	$held = array();
	remove_all_filters( 'zdz_register_capabilities' );
	add_filter( 'zdz_register_capabilities', function () use ( &$held ) {
		return array( 'doorhangers.area_roads' => array( 'verb' => 'doorhangers.area_roads', 'tier' => 'staff', 'side_effect' => false, 'needs_app' => false, 'callback' => function () use ( &$held ) {
			$held[] = count( array_keys( ZRP_Book::$locks, '+trailers', true ) ) - count( array_keys( ZRP_Book::$locks, '-trailers', true ) );
			return array( 'success' => true, 'segments' => array() );
		} ) );
	} );
	ZDZ_Capabilities::flush();
}
$r = ZDZ_Test_Rpp::answer( $ann, $twin, 'trailer', 'demo' );
$ok( 'the one named is dropped off, and nothing waits to be confirmed', array( $r['line'], $r['undo'], ZRP_Mkt::get( $b )['state'], ZRP_Mkt::get( $b )['see_start'], (int) ZRP_Mkt::get( $b )['start_media'] ), array( 'Dropped off: Demo trailer.', true, 'out', '2', $twin ) );
if ( isset( $held ) ) {
	$ok( 'the roads were read before the trailers\' lock was taken, never under it', $held, array( 0 ) );
}
$ok( 'the other question goes: what it asked about is logged', array( $r['asks'], ZDZ_Test_Rpp::state( $mid ) ), array( array(), 'gone moot' ) );
$ok( 'the reader is told what each led to', $since( $told ), array( array( $twin, 'dropped_off', '' ), array( $mid, 'nothing', 'moot' ) ) );
$ok( 'its history says it was their answer', ZDZ_Test_Rpl::history( $b ), array( "dropped_off answer 8 0 $twin" ) );
$r = ZDZ_Test_Rpp::answer( $ann, $twin, 'undo' );
$ok( 'Undo: booked again, as it was, and the reader told', array( ZDZ_Test_Rpp::said( $r ), $same( $was, ZRP_Mkt::get( $b ) ), $since( $back ) ), array( 'Put back to booked.', true, array( array( $twin, 'start' ) ) ) );

/* moved, by an answer, and both halves undone at once */
$db  = $site( '2026-01-04 18:00:00' );
$a   = ZDZ_Test_Rpp::parked( $ann, 'demo', 40.05, -90.0 );
ZDZ_Test_Rpl::at( '2026-01-05 18:00:00' );
$b   = ZDZ_Test_Rpb::trailer( $ann, 'demo', 40.0, -90.0 );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'plain_look' );
$ok( 'moved', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( $ann, $mid, 'trailer', 'demo' ) ), 'Picked up and dropped off: Demo trailer.' );
$ok( 'both undone by the one press', array( ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( $ann, $mid, 'undo' ) ), ZRP_Mkt::get( $a )['state'], ZRP_Mkt::get( $b )['state'], $since( $back ) ), array( 'Put back to booked. Put back: the trailer is still out.', 'out', 'planned', array( array( $mid, 'start' ), array( $mid, 'end' ) ) ) );

/* a refusal that passes leaves the question, and says why */
$db  = $site();
$c   = ZDZ_Test_Rpp::parked( $bo, 'demo', 40.05, -90.0 );
$b   = ZDZ_Test_Rpb::trailer( $ann, 'demo', 40.0, -90.0 );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
ZDZ_Test_Rpp::read( 'trailer', $mid, $ann, 'plain_look' );
$r = ZDZ_Test_Rpp::answer( $ann, $mid, 'trailer', 'demo' );
$ok( 'still out where someone else parked it: refused, and the question stays', array( ZDZ_Test_Rpp::code( $r ), substr( ZDZ_Test_Rpp::said( $r ), -31 ), ZDZ_Test_Rpp::state( $mid ), $since( $told ) ), array( 'still_out 409', 'Your question stays until then.', 'open', array() ) );
ZDZ_Test_Rpl::be( $bo );
ZDZ_Test_Rpl::later( 60 );
ZDZ_Test_Rpl::shoot( $bo, $c, 'trailer_end', 40.06, -90.0 );
$ok( 'picked up since: the same answer works', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::answer( $ann, $mid, 'trailer', 'demo' ) ), 'Dropped off: Demo trailer.' );

/* ── a booked pin ────────────────────────────────────────────────────────────── */

$db = $site();
ZDZ_Test_Rpl::roads();
zdz_test_rps_take_hooks();
list( $d, $pins ) = ZDZ_Test_Rpb::signs( $ann, array( array( 40.0, -90.0 ), array( 40.01, -90.0 ), array( 40.02, -90.0, 'home' ) ) );
$was = array_map( array( 'ZRP_Mkt', 'sign' ), $pins );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0001, -90.0 );
$ok( 'a photo at a pin of a drop they are placing places it', ZDZ_Test_Rpp::read( 'sign', $mid, $ann ), 'placed' );
$s = ZRP_Mkt::sign( $pins[0] );
$ok( 'that pin holds the sign, to be confirmed', array( $s['state'], (int) $s['media_id'], $s['see'], $s['proof_ok'], $s['due_at'] ), array( 'out', $mid, '1', '1', '2026-01-19 18:00:00' ) );
$ok( 'and the card offers it', array( ZDZ_Test_Rpl::item( $d )['see']['sign'], ZDZ_Test_Rpl::item( $d )['placing'] ), array( $pins[0], true ) );
$twin = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0, 1 );
$ok( 'Not a sign: the pin waits for its sign again', ZDZ_Test_Rpp::said( ZDZ_Test_Rpp::seen( $ann, $d, 'not', array( 'sign' => $pins[0] ) ) ), 'Taken off: that pin still waits for its sign.' );
$now = ZRP_Mkt::sign( $pins[0] );
$ok( '... as it was booked', array( $same( array_diff_key( $was[0], array( 'see_media' => 1 ) ), array_diff_key( $now, array( 'see_media' => 1 ) ) ), (int) $now['see_media'], ZRP_Mkt::get( $d )['state'] ), array( true, $mid, 'out' ) );
$ok( '... its history kept, the photo free, the reader told once', array( ZDZ_Test_Rpl::history( $d ), ZRP_Mkt::media_used( $mid ), $since( $back ) ), array( array( "sign_placed photo 8 {$pins[0]} $mid", "not_a_sign hand 8 {$pins[0]} $mid" ), false, array( array( $mid, '' ) ) ) );
$ok( 'the next frame of the same thing does not place it again', ZDZ_Test_Rpp::read( 'sign', $twin, $ann ), 'nothing/not_ours' );
ZDZ_Test_Rpl::later( 4 * 3600 );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$ok( 'the sign itself, hours later, does', array( ZDZ_Test_Rpp::read( 'sign', $mid, $ann ), ZRP_Mkt::sign( $pins[0] )['see_media'] ), array( 'placed', null ) );
$home = ZDZ_Test_Rpp::photo( $ann, 40.0202, -90.0 );
ZDZ_Test_Rpp::read( 'sign', $home, $ann );
ZDZ_Test_Rpp::seen( $ann, $d, 'not', array( 'sign' => $pins[2] ) );
$ok( 'a customer\'s home stays one when its pin waits again, and its photo its taker\'s own', array( $same( array_diff_key( $was[2], array( 'see_media' => 1 ) ), array_diff_key( ZRP_Mkt::sign( $pins[2] ), array( 'see_media' => 1 ) ) ), ZDZ_Test_Rpl::media( $home )['privacy'] ), array( true, 'private' ) );
$ok( 'a pin of someone else\'s drop is theirs to place', ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $bo, 40.01, -90.0 ), $bo ), 'nothing/booked_pin' );
$ok( 'away from every pin it is a sign of its own', ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $ann, 40.03, -90.0 ), $ann ), 'logged' );
list( $e ) = ZDZ_Test_Rpb::signs( $ann, array( array( 40.05, -90.0 ) ), false );
$ok( 'a drop that was not started is not placed by a photo', array( ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $ann, 40.05, -90.0 ), $ann ), ZRP_Mkt::get( $e )['state'] ), array( 'nothing/booked_pin', 'planned' ) );

/* ── one thing at a time ─────────────────────────────────────────────────────── */

$db   = $site();
$lock = ( new ReflectionMethod( 'ZRP_See', 'lock_name' ) );
$lock->setAccessible( true );
$name = $lock->invoke( null, $ann );
$ok( 'the lock is one person\'s, and a name MySQL takes', array( $name !== $lock->invoke( null, $bo ), strlen( $name ) <= 64 ), array( true, true ) );
$db->is_mysql = true;
$db->theirs   = array( $name => true );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 );
$ok( 'another run is at this person\'s photos: the reading is given back', ZDZ_Test_Rpp::read( 'sign', $mid, $ann ), 'nothing/busy' );
$ok( 'someone else\'s photos are not held up', ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $bo, 40.1, -90.0 ), $bo ), 'logged' );
$db->theirs = array();
$ok( 'then it is logged', ZDZ_Test_Rpp::read( 'sign', $mid, $ann ), 'logged' );
list( , $sid ) = ZDZ_Test_Rpp::bare_sign( $ann, 40.05, -90.0 );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.05, -90.0, 1 );
ZDZ_Test_Rpp::read( 'sign', $mid, $ann );
$first    = null;
$db->race = function ( $sql ) use ( $db, $ann, $mid, &$first ) {
	if ( false !== strpos( $sql, "SET state = 'busy'" ) ) {
		$db->race = null;
		$first    = ZDZ_Test_Rpp::answer( $ann, $mid, 'no' );   // another tap, first by a moment
	}
};
$second = ZDZ_Test_Rpp::answer( $ann, $mid, 'use' );
$ok( 'No and Use this photo at once: the first stands, the second does nothing', array( ZDZ_Test_Rpp::said( $first ), ZDZ_Test_Rpp::code( $second ), ZRP_Mkt::sign( $sid )['media_id'], ZDZ_Test_Rpp::state( $mid ), $since( $told ) ), array( 'Left as it is.', 'answered 409', null, 'no no', array( array( $mid, 'nothing', 'said_no' ) ) ) );
$mid = ZDZ_Test_Rpp::photo( $ann, 40.05, -90.0, 2 );
ZDZ_Test_Rpp::read( 'sign', $mid, $ann );
$db->elsewhere( "UPDATE wp_zrp_asks SET state = 'busy', answered_at = '2026-01-05 18:00:00' WHERE media_id = $mid" );
$ok( 'a question an answer that died left held is theirs again at once', ZDZ_Test_Rpp::asked( $ann ), array( $mid ) );
$db->elsewhere( "UPDATE wp_zrp_asks SET state = 'busy', answered_at = '" . ZRP_Mkt::utc() . "' WHERE media_id = $mid" );
$db->theirs = array( $name => true );
$ok( 'but not while an answer of theirs is running', array( ZDZ_Test_Rpp::asked( $ann ), ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( $ann, $mid, 'use' ) ) ), array( array(), 'busy 409' ) );
$db->theirs = array();
$ok( 'and the answer takes it over when it can', ZDZ_Test_Rpp::code( ZDZ_Test_Rpp::answer( $ann, $mid, 'use' ) ), 'ok' );
$ok( 'every lock taken was given back', array_sum( $db->mine ), 0 );
$db->is_mysql = false;
$db->theirs   = array( $name => true );
$ok( 'a database without such locks carries on without', ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $ann, 40.2, -90.0 ), $ann ), 'joined' );
if ( class_exists( 'mysqli' ) ) {
	$db->dbh = mysqli_init();
	$ok( 'one that does not say it is MySQL, and speaks to one, is asked', ZDZ_Test_Rpp::read( 'sign', ZDZ_Test_Rpp::photo( $ann, 40.3, -90.0 ), $ann ), 'nothing/busy' );
	unset( $db->dbh );
}
$db->theirs = array();
if ( property_exists( 'ZRP_Book', 'busy' ) ) {
	ZRP_Book::$busy = true;
	$b = ZDZ_Test_Rpb::trailer( $ann, 'big', 40.0, -90.0 );
	$ok( 'someone is booking a trailer this moment: given back too', array( ZDZ_Test_Rpp::read( 'trailer', ZDZ_Test_Rpp::photo( $ann, 40.0, -90.0 ), $ann, 'big_look' ), ZRP_Mkt::get( $b )['state'] ), array( 'nothing/busy', 'planned' ) );
}

/* ── the reader itself ───────────────────────────────────────────────────────── */

/** A tiny whole JPEG on disk. */
$jpeg = tempnam( sys_get_temp_dir(), 'zdz-rps' );
$seg  = function ( $code, $bytes ) { return "\xFF" . chr( $code ) . pack( 'n', strlen( $bytes ) + 2 ) . $bytes; };
file_put_contents( $jpeg, "\xFF\xD8" . $seg( 0xE0, "JFIF\0\x01\x01\0\0\x01\0\x01\0\0" ) . $seg( 0xDB, "\0" . str_repeat( "\x10", 64 ) ) . $seg( 0xDA, "\x01\x01\0\0\x3F\0" ) . "\x12\x34\xFF\xD9" );
register_shutdown_function( function () use ( $jpeg ) { @unlink( $jpeg ); } );

/** Media's own table, and the camera, the reader and its run. */
$media = function ( $db ) use ( $jpeg ) {
	$db->elsewhere( preg_replace( array( '/ unsigned/', '/bigint\(20\) NOT NULL AUTO_INCREMENT/', '/,\s*PRIMARY KEY\s+\(id\)/', '/UNIQUE KEY media_id \(media_id\)/', '/,\s*KEY state \(state\)/', '/\) ;$/' ), array( '', 'INTEGER PRIMARY KEY AUTOINCREMENT', '', 'UNIQUE (media_id)', '', ')' ), ZML_See::schema_sql() ) );
	$GLOBALS['zdz_test_options']['zml_see_db'] = ZML_See::DB_VER;
	$GLOBALS['zdz_test_rps_cron']              = array();
	ZDZ_Test_Rpl::$file                        = $jpeg;
};
$att  = 900;
$snap = function ( $uid, $lat, $lng, array $form, array $words, $shown = 'on' ) use ( &$att ) {
	global $wpdb;
	$att++;
	ZML_See::$now = ZRP_Mkt::now();
	$when = ZRP_Mkt::local( ZRP_Mkt::now(), 'Y-m-d H:i:s' );
	apply_filters( 'zdz_photo_provenance', array( 'verdict' => 'camera' ), $att, array( 'source' => 'camera', 'app' => 'zdz-camera', 'mime' => 'image/jpeg', 'user_id' => $uid, 'captured_at' => $when, 'see_shown' => $shown ) );
	$mid = ZDZ_Test_Rpp::photo( $uid, $lat, $lng );   // the camera saves its row a moment after the photo is queued
	$wpdb->elsewhere( "UPDATE wp_zdz_user_media SET wp_attachment_id = $att WHERE id = $mid" );
	$GLOBALS['zdz_test_rps_answers'][] = array( 'form' => $form + array( 'standing' => 'not_a_sign', 'paper_is' => 'not_paperwork', 'has_sizes' => 'no', 'which_trailer' => 'neither' ), 'words_found' => $words, 'reader_ver' => 'test-1', 'model' => 'test', 'ms' => 5 );
	return $mid;
};
/** The reader's run, five minutes on, each photo getting the answer made for it. */
$run = function () {
	ZDZ_Test_Rpl::later( 300 );
	ZML_See::$now = ZRP_Mkt::now();
	ZDZ_Test_Rpl::be( 0 );
	remove_all_filters( 'zdz_see_read' );
	add_filter( 'zdz_see_read', function () { return array_shift( $GLOBALS['zdz_test_rps_answers'] ); } );
	do_action( ZML_See::HOOK );
};
/** What Media keeps of a photo: "logged" or "nothing/why". */
$kept = function ( $mid ) {
	global $wpdb;
	$r = $wpdb->get_row( 'SELECT s.acted, s.acted_why FROM wp_zml_see s JOIN wp_zdz_user_media m ON m.wp_attachment_id = s.media_id WHERE m.id = ' . (int) $mid, ARRAY_A );
	return $r ? $r['acted'] . ( '' !== $r['acted_why'] ? '/' . $r['acted_why'] : '' ) : 'not read';
};
const SIGN    = array( 'what' => 'yard_sign', 'standing' => 'in_the_ground' );
const TRAILER = array( 'what' => 'trailer' );

$db = $site();
$media( $db );
$ok( 'with this app here and its uses On, On is On', ZML_See::uses(), array( 'sign' => 'on', 'trailer' => 'on', 'paper' => 'off', 'product' => 'off' ) );
$mid = $snap( $ann, 40.0, -90.0, SIGN, array( 'example co' ) );
$run();
$ok( 'a camera photo of our sign is read and logged, once', array( $kept( $mid ), (int) ZRP_Mkt::sign( 1 )['media_id'], ZRP_Mkt::get( 1 )['user_id'] ), array( 'logged', $mid, '8' ) );
$run();
$ok( 'the next run does nothing with it', $db->get_var( 'SELECT COUNT(*) FROM wp_zrp_signs' ), '1' );
ZDZ_Test_Rpp::seen( $ann, 1, 'not' );
$ok( 'Not a sign: Media keeps that it was taken back', $kept( $mid ), 'taken_back' );
$mid = $snap( $ann, 40.1, -90.0, SIGN, array() );
$run();
$ok( 'a sign with none of our names on it is not ours: nobody is asked to log it', array( $kept( $mid ), $db->get_var( "SELECT COUNT(*) FROM wp_zrp_signs WHERE state = 'out'" ) ), array( '', '0' ) );
$mid = $snap( $ann, 40.2, -90.0, SIGN, array( 'Example Co' ), 'watch' );
$run();
$ok( 'taken while the camera promised nothing: nothing', $kept( $mid ), '' );
$mid = $snap( $ann, 40.3, -90.0, SIGN, array( 'Example Co' ) );
$db->is_mysql = true;
$db->theirs   = array( $name => true );
$run();
$ok( 'their photos are busy: the reading waits', $kept( $mid ), '' );
$db->theirs = array();
$run();
$ok( 'the next run logs it from the reading it kept', $kept( $mid ), 'logged' );
$db->is_mysql = false;

$db = $site();
$media( $db );
$t   = ZDZ_Test_Rpp::parked( $ann, 'big', 40.0, -90.0 );
ZDZ_Test_Rpl::later( 86400 );
$mid = $snap( $ann, 40.05, -90.0, TRAILER + array( 'which_trailer' => 'big_look' ), array( 'EXAMPLE CO' ) );
$run();
$ok( 'a trailer read with its own name is picked up', array( $kept( $mid ), ZRP_Mkt::get( $t )['state'] ), array( 'picked_up', 'back' ) );
ZDZ_Test_Rpp::seen( $ann, $t, 'not', array( 'what' => 'end' ) );
$ok( 'It wasn\'t: taken back, there and here', array( $kept( $mid ), ZRP_Mkt::get( $t )['state'] ), array( 'taken_back', 'out' ) );
$mid = $snap( $ann, 40.05, -90.0, TRAILER + array( 'which_trailer' => 'big_look' ), array( 'Sample Works' ) );
$run();
$ok( 'a trailer with another one\'s name on it is no trailer in particular', $kept( $mid ), 'nothing/which_trailer' );

$db = $site();
$media( $db );
list( , $sid ) = ZDZ_Test_Rpp::bare_sign( $ann, 40.0, -90.0 );
$mid = $snap( $ann, 40.0, -90.0, SIGN, array( 'Example Co' ) );
$run();
$ok( 'a photo of a sign of theirs with no photo is asked about', array( $kept( $mid ), ZDZ_Test_Rpp::asked( $ann ) ), array( 'asked/own_sign', array( $mid ) ) );
ZDZ_Test_Rpp::answer( $ann, $mid, 'use' );
$ok( 'their answer, there and here', array( $kept( $mid ), (int) ZRP_Mkt::sign( $sid )['media_id'] ), array( 'proved', $mid ) );
ZDZ_Test_Rpp::answer( $ann, $mid, 'undo' );
$ok( 'and its undo', array( $kept( $mid ), ZRP_Mkt::sign( $sid )['media_id'] ), array( 'taken_back', null ) );
$mid = $snap( $ann, 40.0, -90.0, SIGN, array( 'Example Co' ) );
$run();
ZDZ_Test_Rpl::later( 8 * 86400 );
do_action( ZML_See::FORGET_HOOK );
$ok( 'nobody answered in a week: Media\'s daily run ends it', array( $kept( $mid ), ZDZ_Test_Rpp::state( $mid ) ), array( 'nothing/no_answer', 'gone no_answer' ) );

/* ── "Look through my photos from this week" ─────────────────────────────────── */

$db = $site();
$media( $db );
$mine = function ( $uid ) { ZDZ_Test_Rpl::be( $uid ); $r = ZRP_See::rest_see_mine( new WP_REST_Request( array( 'user_id' => ZDZ_Test_Rpl::BO, 'uid' => ZDZ_Test_Rpl::BO ) ) ); return is_wp_error( $r ) ? $r : $r->get_data(); };
$GLOBALS['zdz_test_options']['zml_see_uses'] = array();
$ok( 'no use On: not offered, and refused', array( ZRP_See::mine_ok( $ann ), ZDZ_Test_Rpp::code( $mine( $ann ) ) ), array( false, 'off 409' ) );
$GLOBALS['zdz_test_options']['zml_see_uses'] = array( 'sign' => 'on' );
$ok( 'offered to whoever logs, never to the shared device or an account in Privacy View', array( ZRP_Mkt::boot_for( $ann )['see_mine'], ZRP_See::mine_ok( ZDZ_Test_Rpl::DEVICE ), ZRP_See::mine_ok( ZDZ_Test_Rpl::PV ), ZRP_See::mine_ok( 0 ) ), array( 1, false, false, false ) );
$GLOBALS['zdz_test_user_roles'][20] = array( 'subscriber' );
$ok( 'nor to someone who does not hold the app', array( ZRP_See::mine_ok( 20 ), ZDZ_Test_Rpp::code( $mine( 20 ) ) ), array( false, 'off 409' ) );
$ok( 'none to look at', $mine( $ann )['line'], 'No photos of yours from this week to look at.' );
$ok( 'one press a minute', ZDZ_Test_Rpp::code( $mine( $ann ) ), 'wait 429' );
$GLOBALS['zdz_test_transients'] = array();
$GLOBALS['zdz_test_now']        = '2026-01-05 18:00:00';
foreach ( array( $ann, $ann, $bo ) as $i => $u ) {
	$m = ZDZ_Test_Rpp::photo( $u, 40.0 + $i, -90.0 );
	$db->elsewhere( "UPDATE wp_zdz_user_media SET wp_attachment_id = " . ( 800 + $i ) . ", created_at = '" . current_time( 'mysql' ) . "', captured_at = '" . current_time( 'mysql' ) . "' WHERE id = $m" );
}
$r = $mine( $ann );
$ok( 'whatever the request says, only the presser\'s own photos', array( $r['queued'], $db->get_col( 'SELECT DISTINCT user_id FROM wp_zml_see' ) ), array( 2, array( '8' ) ) );
$ok( 'and when, in words', $r['line'], '2 of your photos from this week will be looked at within about 10 minutes. A yard sign or trailer of ours then shows here to confirm.' );

/* ── wired in ────────────────────────────────────────────────────────────────── */

$GLOBALS['zdz_test_rps_routes'] = array();
do_action( 'zrp_rest_routes', null );
foreach ( array( '/mkt/(?P<id>\d+)/seen', '/mkt/ask/(?P<id>\d+)', '/mkt/see-mine' ) as $path ) {
	$r = $GLOBALS['zdz_test_rps_routes'][ ZRP_REST::ns() . ZRP_REST::BASE . $path ] ?? array();
	$ok( "$path is a POST that asks who may log", array( $r['methods'] ?? '', $r['permission_callback'] ?? '' ), array( 'POST', array( 'ZRP_Mkt', 'may_rest' ) ) );
}

zdz_test_rps_done();
