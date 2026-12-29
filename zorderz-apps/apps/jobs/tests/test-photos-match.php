<?php
/**
 * A job's photos: how they get there, who sees them, what the matcher finds and what it leaves for a person to say.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';

$A_AT = array( 40.0, -100.0 );
$B_AT = away( $A_AT, 0, 24 );  // the house next door
$C_AT = away( $A_AT, 0, 400 ); // down the road
$ADDR = array( 'A' => '40 Sample Ln, Springfield, NY 10001', 'B' => '42 Sample Ln, Springfield, NY 10001', 'C' => '90 Sample Ln, Springfield, NY 10001' );
place( $ADDR['A'], $A_AT );
place( $ADDR['B'], $B_AT );
place( $ADDR['C'], $C_AT );
$GLOBALS['tz'] = 'America/New_York'; // photos keep the clock on the wall, bookings are in UTC

/** The booking of a visit there, from local times of one day. */
function booked( string $day, string $from, string $to = '' ): array {
	$u = static function ( string $t ) use ( $day ): string {
		return ( new DateTimeImmutable( $day . ' ' . $t, new DateTimeZone( 'America/New_York' ) ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	};
	return array( 'scheduled_start_utc' => $u( $from ), 'scheduled_end_utc' => '' !== $to ? $u( $to ) : null, 'scheduled_tz' => 'America/New_York' );
}
function row_of( int $job, int $mid ): ?array {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_Media::table() . ' WHERE job_id = %d AND media_id = %d', $job, $mid ), ARRAY_A );
}
function state( int $job, int $mid ): string {
	$r = row_of( $job, $mid );
	return ! $r ? 'none' : ( null !== $r['detached_at'] ? 'off' : $r['match_method'] . ' ' . $r['confidence'] );
}
function look( int $job ): array {
	flush_all();
	return ZJOB_Media::find_candidates( ZJOB_Handoff::get( $job ) );
}
function said( int $job ): array {
	global $wpdb;
	return $wpdb->get_col( $wpdb->prepare( 'SELECT event_type FROM ' . ZJOB_Events::table() . ' WHERE job_id = %d ORDER BY id ASC', $job ) );
}
/** A photo with a sharp fix. */
function sharp( int $by, array $at, string $when, float $acc = 8.0, array $more = array() ): int {
	$meta = array( 'gps_accuracy' => $acc ) + ( $more['meta'] ?? array() );
	unset( $more['meta'] );
	return photo( $by, $at, $when, $more + array( 'meta' => $meta ) );
}
const DAY = '2026-10-14';

list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '40 Sample Ln', array( 'doc_number' => '1001' ) );
list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '42 Sample Ln', array( 'doc_number' => '1002' ) );
$jA = job( $eA, ALEX, SAM, 'Casey Exampleton', $ADDR['A'], booked( DAY, '10:00', '12:00' ) );
foreach ( array( $A, $B ) as $p ) {
	ZJOB_Project_Locate::refresh( $p );
}

section( 'A photo on a job' );
$m1 = photo( SAM, null );
$r  = ZJOB_Media::attach( $jA, $m1, array( 'method' => 'geo', 'confidence' => 'suggested', 'distance_m' => 12.4 ) );
ok( $r['ok'] && ! $r['upgraded'] && 'geo suggested' === state( $jA, $m1 ) && 12 === (int) row_of( $jA, $m1 )['distance_m'], 'added as a suggestion' );
ok( ! in_array( 'photo_added', said( $jA ), true ), 'a suggestion is not in the job\'s history' );
$r = ZJOB_Media::attach( $jA, $m1, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => ALEX ) );
ok( $r['upgraded'] && 'manual confirmed' === state( $jA, $m1 ) && ALEX === (int) row_of( $jA, $m1 )['added_by'] && in_array( 'photo_added', said( $jA ), true ), 'a person\'s Yes makes it the job\'s, in their name, and the history says so' );
$r = ZJOB_Media::attach( $jA, $m1, array( 'method' => 'geo', 'confidence' => 'suggested' ) );
ok( $r['ok'] && 'manual confirmed' === state( $jA, $m1 ), 'a weaker word never undoes a stronger one' );
ok( ZJOB_Media::detach( $jA, $m1, ALEX )['ok'] && 'off' === state( $jA, $m1 ), 'taken off: the row stays' );
$r = ZJOB_Media::attach( $jA, $m1, array( 'method' => 'schedule', 'confidence' => 'confirmed' ) );
ok( ! $r['ok'] && 'previously_detached' === $r['error'] && 'off' === state( $jA, $m1 ), 'the matcher never brings back what a person took off' );
ok( ZJOB_Media::attach( $jA, $m1, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => ALEX ) )['ok'] && 'manual confirmed' === state( $jA, $m1 ), 'a person may' );
ok( ! ZJOB_Media::attach( 0, $m1 )['ok'] && ! ZJOB_Media::attach( $jA, 0 )['ok'] && ! ZJOB_Media::detach( $jA, 999999, ALEX )['ok'], 'nothing for no job, no photo, or a photo that is not on it' );

section( 'From the camera, and when a job is marked complete' );
$m2 = photo( SAM, null );
ZJOB_Media::on_camera_save( $m2, $jA, SAM );
same( 'asserted confirmed', state( $jA, $m2 ), 'taken from the job by its worker: the job\'s at once' );
$m3 = photo( QUINN, null );
$GLOBALS['meta'][ BLAKE ] = array( 'zdz_data_permissions' => array( 'view_others_data' => 'deny' ) );
ZJOB_Media::on_camera_save( $m3, $jA, BLAKE );
same( 'none', state( $jA, $m3 ), 'by someone who may not work on it: not added' );
$m4 = photo( SAM, null );
$m5 = photo( SAM, null );
$wpdb->update( 'wp_zdz_jobs', array( 'finish_media_ids' => json_encode( array( $m4, $m5, 'x', 0 ) ) ), array( 'id' => $jA ) );
$n = count( array_keys( said( $jA ), 'photo_added', true ) );
ZJOB_Media::on_job_audited( array( 'job_id' => $jA, 'media_ids' => array( $m4, $m5 ) ) );
ok( 'finish confirmed' === state( $jA, $m4 ) && 'finish confirmed' === state( $jA, $m5 ) && 'finish' === row_of( $jA, $m4 )['role'], 'finish photos are the job\'s photos too' );
same( $n, count( array_keys( said( $jA ), 'photo_added', true ) ), 'the history already said it was completed: no line per photo' );
ZJOB_Media::on_job_audited( array( 'job_id' => $jA ) );
ZJOB_Media::on_job_audited( null );
ok( true, 'a change without photos, or without a context: nothing' );

section( 'Looking for a job\'s photos' );
$own   = photo( SAM, null, DAY . ' 08:00:00', array( 'source_app' => 'jobs', 'meta' => array( 'job_id' => $jA ) ) );
$other = photo( SAM, null, DAY . ' 23:30:00', array( 'source_app' => 'jobs', 'meta' => array( 'job_id' => (int) ( $jA . '7' ) ) ) ); // another job's number that begins with this one's
$visit = photo( SAM, null, DAY . ' 11:00:00' );                                                                  // no place
$both  = sharp( SAM, away( $A_AT, 3 ), DAY . ' 11:05:00' );                                                       // the visit and the place agree
$early = photo( SAM, null, DAY . ' 08:31:00' );                                                                   // 89 minutes early
$late  = photo( SAM, null, DAY . ' 13:31:00' );                                                                   // 91 minutes late
$there = photo( JORDAN, away( $A_AT, 5 ), '2026-09-01 09:00:00' );                                                // at the address, another day, somebody else's
$tight = sharp( ALEX, away( $A_AT, 5 ), '2026-09-01 09:00:00' );                                                  // a sharp fix by who sold it
$far   = photo( SAM, $C_AT, '2026-09-01 09:00:00' );
$named = sharp( SAM, away( $A_AT, 3 ), DAY . ' 11:06:00', 8.0, array( 'meta' => array( 'tags' => array( 'panels', 'riley sampleford' ) ) ) ); // the visit and the place agree, and its tag names somebody else
$noted = sharp( SAM, away( $A_AT, 3 ), DAY . ' 11:07:00', 8.0, array( 'description' => 'Panels for Riley Sampleford, to be cut' ) );
$hers  = sharp( SAM, away( $A_AT, 3 ), DAY . ' 11:08:00', 8.0, array( 'description' => 'Casey Exampleton chose these, like Riley Sampleford' ) );
$sketch = photo( SAM, away( $A_AT, 2 ), '2026-09-01 09:00:00', array( 'media_type' => 'document', 'filename' => 'plan.pdf' ) );
$pick  = photo( SAM, away( $A_AT, 2 ), DAY . ' 11:10:00', array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end' ) ) ) );
$sign  = photo( SAM, away( $A_AT, 2 ), DAY . ' 11:12:00', array( 'source_app' => 'zdz-route-planner', 'meta' => array( 'mkt' => array( 'role' => 'sign' ) ) ) );
$r     = look( $jA );
same( 'asserted confirmed', state( $jA, $own ), 'uploaded for this job: its own' );
same( 'none', state( $jA, $other ), 'job 12 is not job 123' );
same( 'schedule probable', state( $jA, $visit ), 'its worker\'s, during the visit' );
same( 'schedule confirmed', state( $jA, $both ), 'during the visit and at the address: the job\'s' );
same( array( 'schedule suggested', 'schedule suggested', 'schedule confirmed' ), array( state( $jA, $named ), state( $jA, $noted ), state( $jA, $hers ) ), 'a tag or a note that names another customer is not outvoted by the visit and the place: a person says' );
ok( 'schedule probable' === state( $jA, $early ) && 'none' === state( $jA, $late ), 'ninety minutes either side of the visit, on the clock there' );
same( 'geo suggested', state( $jA, $there ), 'at the address on another day: a suggestion' );
same( 'geo probable', state( $jA, $tight ), 'a sharp fix by the job\'s own people: more likely' );
ok( 'none' === state( $jA, $far ) && 'none' === state( $jA, $sketch ), 'not down the road, not a document' );
ok( 'none' === state( $jA, $pick ) && 'none' === state( $jA, $sign ), 'never a pick-up photo or a photo of the Route Planner\'s' );
ok( 1 === $r['attached'] && 2 === $r['confirmed'] && 6 === $r['suggested'], 'counted as they are', array_diff_key( $r, array( 'candidates' => 1 ) ) );
$r = look( $jA );
ok( ! $r['attached'] && ! $r['candidates'], 'looking again finds nothing new' );
ZJOB_Media::detach( $jA, $there, ALEX );
look( $jA );
same( 'off', state( $jA, $there ), 'a No is remembered' );
$wpdb->fail = 'wp_zdz_work_item_refs';
$r          = look( $jA );
$wpdb->fail = '';
ok( ! $r['candidates'], 'its Project cannot be read: nothing is guessed' );

section( 'Next door' );
/** Two neighbours' visits and one photo by the worker of the first: what the matcher makes of it. */
function next_door( array $mine, array $theirs, array $at, string $when, float $acc = 5.0, array $photo = array() ): string {
	global $wpdb, $eA, $eB, $ADDR;
	$wpdb->query( 'DELETE FROM wp_zdz_jobs' );
	$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
	$a = job( $eA, ALEX, SAM, 'Casey Exampleton', $ADDR['A'], $mine );
	job( $eB, JORDAN, SAM, 'Riley Sampleford', $ADDR['B'], $theirs );
	$m = sharp( SAM, $at, $when, $acc, $photo );
	look( $a );
	$s = state( $a, $m );
	$wpdb->delete( 'wp_zdz_user_media', array( 'id' => $m ) );
	return $s;
}
$am = booked( DAY, '09:00', '11:00' );
$pm = booked( DAY, '13:00', '15:00' );
same( 'schedule confirmed', next_door( $am, booked( '2026-10-20', '09:00', '11:00' ), away( $A_AT, 2 ), DAY . ' 10:00:00' ), 'the neighbour is due another week: confirmed' );
same( 'schedule confirmed', next_door( $am, $am, away( $A_AT, 2, -4 ), DAY . ' 10:00:00' ), 'both the same morning, the photo clearly at this house' );
same( 'schedule suggested', next_door( $am, $am, away( $A_AT, 2, 12 ), DAY . ' 10:00:00' ), 'half way between the two: a person says' );
same( 'schedule suggested', next_door( $am, $am, away( $A_AT, 2, 22 ), DAY . ' 10:00:00' ), 'at the neighbour\'s: a person says' );
same( 'schedule suggested', next_door( $am, $am, away( $A_AT, 2, -4 ), DAY . ' 10:00:00', 25.0 ), 'a vague fix cannot tell two houses 24 m apart' );
same( 'schedule confirmed', next_door( $am, $pm, away( $A_AT, 2, 12 ), DAY . ' 09:30:00' ), 'half way between, hours before the other visit: this one\'s' );
$to12 = booked( DAY, '09:00', '12:00' );
same( 'schedule confirmed', next_door( $to12, $pm, away( $A_AT, 2, 12 ), DAY . ' 11:40:00' ), 'half way between, during this visit and more than an hour before the other: this one\'s' );
same( 'schedule suggested', next_door( $am, $pm, away( $A_AT, 2, 12 ), DAY . ' 12:15:00' ), 'half way between, near the start of the other visit: a person says' );
same( 'schedule suggested', next_door( booked( DAY, '09:00' ), $pm, away( $A_AT, 2, 12 ), DAY . ' 11:40:00' ), 'the same with no end booked: the hour settles nothing' );
$x = sharp( SAM, away( $A_AT, 2, -4 ), DAY . ' 10:00:00', 5.0, array( 'meta' => array( 'job_id' => 999 ) ) );
$wpdb->query( 'DELETE FROM wp_zdz_jobs' );
$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
$a1 = job( $eA, ALEX, SAM, 'Casey Exampleton', $ADDR['A'], $am );
look( $a1 );
same( 'schedule suggested', state( $a1, $x ), 'taken from another job: never confirmed here' );
$y = sharp( SAM, away( $A_AT, 2, -4 ), DAY . ' 10:01:00', 5.0 );
$wpdb->insert( ZJOB_Project_Media::table(), array( 'project_id' => $B, 'media_id' => $y, 'how' => 'own', 'added_by' => SAM, 'added_at' => '2026-10-15 09:00:00' ) );
look( $a1 );
same( 'schedule suggested', state( $a1, $y ), 'a person put it on the neighbour\'s Project: never confirmed here' );

section( 'What it confirmed before is checked again' );
$z = sharp( SAM, away( $A_AT, 2, 12 ), DAY . ' 10:02:00', 5.0 );
look( $a1 );
same( 'schedule confirmed', state( $a1, $z ), 'alone on the street that day: confirmed' );
$b1 = job( $eB, JORDAN, ROBIN, 'Riley Sampleford', $ADDR['B'], $am );
$r  = look( $a1 );
ok( 'schedule suggested' === state( $a1, $z ) && 1 === $r['suggested'], 'the neighbour\'s visit was booked for that morning too: back to a suggestion', $r );
$wpdb->update( 'wp_zdz_jobs', array( 'status' => 'cancelled' ), array( 'id' => $b1 ) );
$r = look( $a1 );
ok( 'schedule confirmed' === state( $a1, $z ) && 1 === $r['confirmed'], 'and cancelled again: confirmed again', $r );
ZJOB_Media::attach( $a1, $z, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => ALEX ) );

section( 'Who sees a job\'s photos' );
$see = static function ( int $job, int $uid, bool $maybe = true ): array {
	flush_all();
	$x = array_map( 'intval', array_column( ZJOB_Media::for_job( $job, $maybe, $uid ), 'media_id' ) );
	sort( $x );
	return $x;
};
planner_says( array() );
$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
$wpdb->query( 'DELETE FROM wp_zdz_project_media' );
$j   = $a1;
$sure = photo( JORDAN, null, DAY . ' 09:00:00' );                                                 // another person's private photo, confirmed here
$lib  = photo( JORDAN, away( $A_AT, 1 ), DAY . ' 09:01:00', array( 'source_app' => 'zdz-media' ) );  // a private upload in the library, only suggested
$cam  = photo( JORDAN, away( $A_AT, 1 ), DAY . ' 09:02:00' );                                      // a private work photo, only suggested
$hers = photo( JORDAN, away( $A_AT, 1 ), DAY . ' 09:03:00' );                                      // suggested, but of the neighbour's Project
$end  = photo( SAM, null, DAY . ' 09:04:00', array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end' ) ) ) ); // a pick-up photo somebody confirmed here
$wpdb->insert( ZJOB_Project_Media::table(), array( 'project_id' => $B, 'media_id' => $hers, 'how' => 'own', 'added_by' => JORDAN, 'added_at' => '2026-10-15 09:00:00' ) );
ZJOB_Media::attach( $j, $sure, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => ALEX ) );
ZJOB_Media::attach( $j, $end, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => ALEX ) );
foreach ( array( $lib, $cam, $hers ) as $m ) {
	ZJOB_Media::attach( $j, $m, array( 'method' => 'geo', 'confidence' => 'suggested', 'distance_m' => 1 ) );
}
same( array( $sure, $cam ), $see( $j, ALEX ), 'who sold it: its photos and the work photos suggested, not a private upload nor the neighbour\'s' );
same( array( $sure ), $see( $j, ALEX, false ), 'the job\'s own only, when the suggestions are not asked for' );
same( array( $sure, $lib, $cam ), $see( $j, SAM ), 'who works it and may see others\' photos: the upload too; not the pick-up photo they took' );
same( array( $sure, $lib, $cam, $hers, $end ), $see( $j, MORGAN ), 'the owner: every one' );
flush_all();
$items = array_column( ZJOB_Media::for_job( $j, true, MORGAN ), null, 'media_id' );
ok( ! isset( $items[ $sure ]['can_attach'] ) && true === $items[ $cam ]['can_attach'] && ! isset( $items[ $cam ]['gps_lat'] ) && 'At the address' === $items[ $cam ]['why'], 'a suggestion says why and whether Yes is possible; no photo says where it was taken', $items[ $cam ] );
$items = json_encode( ZJOB_Media::for_job( $j, true, ALEX ) );
ok( false !== strpos( $items, 'zprj_g=' ) && false === strpos( $items, 'raw-' ), 'another person\'s private photo comes with a grant, never with the file\'s address' );
$wpdb->fail = 'wp_zdz_project_media';
flush_all();
$g = ZJOB_Media::for_job_judged( $j, true, ALEX );
ok( ! $g['media'] && false !== strpos( $g['reason'], 'could not be checked' ), 'the links unread: only one\'s own, and it is said', $g['reason'] );
$wpdb->fail = 'FROM wp_zdz_job_media l JOIN';
flush_all();
same( ZJOB_Photo_Relevance::read_failed( 'job' ), ZJOB_Media::for_job_judged( $j, true, ALEX )['reason'], 'the list unread: said, never "none"' );
$wpdb->fail = '';

section( 'Yes and No, through the requests' );
$req = static function ( string $what, int $uid, array $post, string $nonce = 'good' ): Answer {
	return ask( array( 'ZJOB_Media', 'ajax_' . $what ), $uid, $post, $nonce );
};
$a = $req( 'attach_media', ALEX, array( 'id' => $j, 'media_id' => $lib ) );
ok( ! $a->ok && 403 === $a->code_ && 'geo suggested' === state( $j, $lib ), 'a photo this person is not shown cannot be taken by its number', $a->data );
$loose = photo( JORDAN, null, DAY . ' 09:10:00' );
ok( 403 === $req( 'attach_media', ALEX, array( 'id' => $j, 'media_id' => $loose ) )->code_ && 'none' === state( $j, $loose ), 'nor one that is nowhere on the job' );
ok( 403 === $req( 'attach_media', MORGAN, array( 'id' => $j, 'media_id' => photo( JORDAN, null, DAY . ' 09:11:00', array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end' ) ) ) ) ) )->code_, 'a pick-up photo goes on no job, whoever asks' );
$a = $req( 'attach_media', ALEX, array( 'id' => $j, 'media_id' => $cam ) );
ok( $a->ok && 'manual confirmed' === state( $j, $cam ) && ALEX === (int) row_of( $j, $cam )['added_by'] && array( 'id', 'media', 'media_reason', 'access' ) === array_keys( $a->data ), 'Yes: the job\'s, and the new list comes back', $a->data );
$a = $req( 'detach_media', ALEX, array( 'id' => $j, 'media_id' => $cam ) );
ok( $a->ok && 'off' === state( $j, $cam ), 'No: off, and remembered' );
same( 404, $req( 'detach_media', ALEX, array( 'id' => $j, 'media_id' => 999999 ) )->code_, 'a photo that is not on it' );
$wpdb->fail = 'wp_zdz_project_media';
same( 409, $req( 'attach_media', SAM, array( 'id' => $j, 'media_id' => photo( SAM, null ) ) )->code_, 'what cannot be checked now is not added; try again' );
$wpdb->fail = '';
foreach ( array( 'job_photos', 'find_media', 'attach_media', 'detach_media' ) as $what ) {
	$post = array( 'id' => $j, 'media_id' => $sure );
	same( array( 403, 403, 403, 403, 404, 400 ), array( $req( $what, ALEX, $post, 'bad' )->code_, $req( $what, DEVICE, $post )->code_, $req( $what, VIEWER, $post )->code_, $req( $what, BLAKE, $post )->code_, $req( $what, ALEX, array( 'id' => 999999 ) )->code_, $req( $what, ALEX, array() )->code_ ),
		$what . ': refused without a nonce, on the shared device, in Privacy View, to someone with no part in the job, for no such job, for none' );
}
$fresh = sharp( SAM, away( $A_AT, 2, -4 ), DAY . ' 10:05:00' );
$a     = $req( 'find_media', ALEX, array( 'id' => $j ) );
ok( $a->ok && 'schedule confirmed' === state( $j, $fresh ) && $a->data['attached'] > 0 && 1 === preg_match( '/^' . $a->data['attached'] . ' photos? added\./', $a->data['message'] ), 'looking says what was found', $a->data['message'] ?? $a->data );
$a = $req( 'find_media', ALEX, array( 'id' => $j ) );
ok( $a->ok && 0 === $a->data['attached'] && 0 === $a->data['suggested'] && 0 === strpos( $a->data['message'], 'No more photos' ), 'and when there is nothing new', $a->data['message'] );
same( 2, ZJOB_Media::shown_new( array( array( 'media_id' => 1 ), array( 'media_id' => 2 ), array( 'media_id' => 3 ) ), array( array( 'media_id' => 2 ), array( 'media_id' => 3 ), array( 'media_id' => 9 ) ) ), 'only what this person is shown is counted' );

section( 'On the cards' );
$GLOBALS['no_app'][ ROBIN . ':zdz-camera' ] = true;
$done  = job( $eA, ALEX, SAM, 'Casey Exampleton', $ADDR['A'], array( 'status' => 'done' ) );
$rowsj = array( ZJOB_Handoff::get( $j ), ZJOB_Handoff::get( $done ) );
$cards = array( array( 'id' => $j, 'customer_address' => $ADDR['A'] ), array( 'id' => $done, 'customer_address' => '1 Nowhere Known Rd' ) );
$c     = ZJOB_Media::on_cards( $cards, $rowsj, SAM );
$has   = ZJOB_Media::counts_for( array( $j ) )[ $j ];
ok( $c[0]['photos'] > 0 && $has === array( 'confirmed' => $c[0]['photos'], 'suggested' => $c[0]['photos_ask'] ) && 0 === $c[1]['photos'], 'how many photos are the job\'s, and how many a person may be asked about', $c );
$gone  = photo( SAM, null );
ZJOB_Media::attach( $j, $gone, array( 'method' => 'manual', 'confidence' => 'confirmed', 'actor_id' => SAM ) );
$wpdb->delete( 'wp_zdz_user_media', array( 'id' => $gone ) );
same( $has, ZJOB_Media::counts_for( array( $j ) )[ $j ], 'a photo deleted from Media is not counted' );
ok( $c[0]['can_photo'] && ! $c[1]['can_photo'], 'the camera on an open job the person may work on, not on a finished one' );
ok( null === $c[1]['map'], 'no map point for an address nobody has located', $c[1] );
ok( array() === ZJOB_Media::camera_jobs( $rowsj, DEVICE ) && array() === ZJOB_Media::camera_jobs( $rowsj, VIEWER ) && array() === ZJOB_Media::camera_jobs( $rowsj, BLAKE ), 'no camera for the shared device, in Privacy View, or on somebody else\'s job' );
$GLOBALS['no_app'][ SAM . ':zdz-camera' ] = true;
same( array(), ZJOB_Media::camera_jobs( $rowsj, SAM ), 'nor for who does not hold the camera' );
$GLOBALS['no_app'] = array();
$r = ZJOB_Media::record( array( $j ), MORGAN, Zjob_Project::get( $A ) );
$k = ZJOB_Media::judged_counts( array( $j ), MORGAN, Zjob_Project::get( $A ) );
ok( $r['confirmed'] === count( $r['items'] ) && $r['confirmed'] === $k['confirmed'] && $r['suggested'] === $k['suggested'] && ! isset( $k['items'] ), 'a Project\'s record counts what its jobs\' lists show', $k );

section( 'Older photos, a few at a time' );
$wpdb->query( 'DELETE FROM wp_zdz_job_media' );
$old1 = photo( SAM, null, '2026-03-01 09:00:00', array( 'meta' => array( 'job_id' => $j ) ) );
$old2 = photo( BLAKE, null, '2026-03-01 09:00:00', array( 'meta' => array( 'job_id' => $j ) ) ); // may not work on it
$wpdb->update( 'wp_zdz_jobs', array( 'finish_media_ids' => json_encode( array( $m4 ) ) ), array( 'id' => $done ) );
$n = count( said( $j ) );
for ( $i = 0; $i < 30 && ZJOB_Media::backfill( 2 ) > 0; $i++ ) { // each turn goes on where the last one stopped
	continue;
}
ok( $i > 1 && $i < 30 && 'asserted confirmed' === state( $j, $old1 ) && 'finish confirmed' === state( $done, $m4 ) && 'none' === state( $j, $old2 ), 'finish photos and photos taken for a job, by who may work on it', array( $i, state( $j, $old1 ), state( $done, $m4 ) ) );
same( $n, count( said( $j ) ), 'without a line in the history: nothing happened today' );
same( 0, ZJOB_Media::backfill( 200 ), 'and once done, it is done' );

section( 'The clock and the address' );
$w = ZJOB_Photo_Match::window( booked( DAY, '10:00', '12:00' ) );
same( array( 'from' => DAY . ' 08:30:00', 'to' => DAY . ' 13:30:00' ), $w, 'a booking in UTC becomes the clock on the wall there' );
same( array( 'from' => DAY . ' 10:00:00', 'to' => DAY . ' 12:00:00' ), ZJOB_Photo_Match::window( booked( DAY, '10:00' ), 0 ), 'no end: two hours' );
ok( null === ZJOB_Photo_Match::window( array() ) && null === ZJOB_Photo_Match::window( array( 'scheduled_start_utc' => '0000-00-00 00:00:00' ) ), 'not booked: no window' );
$hk = array( 'ZJOB_Photo_Match', 'house_key' );
foreach ( array(
	array( '40 Sample Lane, Springfield', '40 sample ln', true, 'a street word written out' ),
	array( '40 SAMPLE LN.', '40 Sample Ln, Springfield, NY 10001', true, 'case, full stop and town' ),
	array( '40 Sample Ln Unit B', '40 Sample Ln, #B, Springfield', true, 'a unit after the street or after a comma' ),
	array( '40 Sample Ln Apt 2', '40 Sample Ln Apt 3', false, 'two units are two homes' ),
	array( '40 Sample Ln Unit B', '40 Sample Ln', false, 'a unit is not the whole house' ),
	array( '40 Sample Ln N', '40 Sample Ln S', false, 'north and south' ),
	array( '12 Highway 9', '12 Highway 90', false, 'a numbered road' ),
	array( '40 Sample Ln Bldg 1 Unit 2', '40 Sample Ln Bldg 2 Unit 2', false, 'the same unit of another building' ),
	array( '40 Sample Ln', '42 Sample Ln', false, 'next door' ),
) as $t ) {
	ok( $t[2] === ( $hk( $t[0] ) === $hk( $t[1] ) ), $t[3], array( $hk( $t[0] ), $hk( $t[1] ) ) );
}
same( '', $hk( 'Springfield, NY' ), 'no house number: no key' );
add_filter( 'zjob_photo_match', static function ( $l ) {
	$l['slack_min'] = 10;
	$l['tight_m']   = 'junk';
	return $l;
} );
ok( 10.0 === ZJOB_Photo_Match::lim( 'slack_min' ) && 30.0 === ZJOB_Photo_Match::lim( 'tight_m' ) && 20.0 === ZJOB_Photo_Match::lim( 'trail_min' ), 'a business may tune the numbers; nonsense is ignored' );
same( DAY . ' 09:50:00', ZJOB_Photo_Match::window( booked( DAY, '10:00', '12:00' ) )['from'], 'and they are used' );

section( 'An estimate\'s photos get the place of its address once that is known' );
require_once $zjob . 'class-zjob-geo-backfill.php';
quote( ALEX, 'Blake Sampleton', '7 Sample Way', array( 'billing_doc_num' => 'A-1003' ) );
quote( ALEX, 'Devin Exampleford', '8 Sample Way', array( 'billing_doc_num' => '1004' ) );
$filed = static function ( string $ref, string $type = 'photo' ): int {
	return photo( ALEX, null, '2026-10-10 10:00:00', array( 'source_app' => 'estimate-creator', 'source_ref' => $ref, 'media_type' => $type ) );
};
$h1    = $filed( 'est-A-1003-p0123456789' );
$h2    = $filed( 'est-A-1003-transcript', 'estimate_transcript' );
$p1    = $filed( 'est-1004-pabcdef0123' );
$bare  = $filed( 'est-h0123456789-p0123456789' );
$cam   = photo( ALEX, null );
$at_of = static function ( int $mid ) use ( $wpdb ): array {
	$r = $wpdb->get_row( "SELECT gps_lat, gps_lng FROM wp_zdz_user_media WHERE id = {$mid}", ARRAY_A );
	return null === $r['gps_lat'] ? array() : array( round( (float) $r['gps_lat'], 4 ), round( (float) $r['gps_lng'], 4 ) );
};
place( '7 Sample Way, Springfield, NY 10001', array( 40.1, -100.1 ) );
place( '8 Sample Way, Springfield, NY 10001', array( 40.2, -100.2 ) );
$list = array_column( Zjob_Geo_Backfill::pending_report(), 'address', 'num' );
same( array( '7 Sample Way, Springfield, NY 10001', '8 Sample Way, Springfield, NY 10001', '' ), array( $list['A-1003'] ?? null, $list['1004'] ?? null, $list['h0123456789'] ?? null ), 'a number with a hyphen of its own is read whole' );
$r = Zjob_Geo_Backfill::run();
same( array( 3, 2, 1, 3, 1 ), array( $r['estimates'], $r['resolved'], $r['skipped'], $r['stamped'], $r['remaining'] ), 'both estimates are done; the photos with no number wait' );
same( array( array( 40.1, -100.1 ), array( 40.1, -100.1 ), array( 40.2, -100.2 ), array(), array() ), array_map( $at_of, array( $h1, $h2, $p1, $bare, $cam ) ), 'each gets its own estimate\'s place, and a camera photo with none keeps none' );

section( 'Whose name is on a photo' );
$home   = '60 Sample Ln, Springfield, NY 10001';
$people = array( 'Sam & Casey Exampleton' => '60 Sample Ln', 'Casey Exampleton' => '60 Sample Lane', 'Riley Sampleford' => '900 Quarry Rd', 'Li Na' => '902 Quarry Rd', '王 伟' => '904 Quarry Rd', 'Quillfort' => '906 Quarry Rd', 'Hunter Green' => '908 Quarry Rd', 'Kitchen & Bath' => '910 Quarry Rd', 'King' => '912 Quarry Rd', 'Noor & Rowan Quarryman' => '916 Quarry Rd', "Rae O'Sampleby" => '914 Quarry Rd' );
$mine   = '';
$doc    = 2000;
foreach ( $people as $name => $street ) {
	list( , $pid ) = quote( ALEX, $name, $street, array( 'doc_number' => (string) $doc++ ) );
	ZJOB_Project_Locate::refresh( $pid );
	$mine = '' === $mine ? $pid : $mine;
}
$tagged = static function ( string ...$tags ): int { return photo( SAM, null, DAY . ' 11:00:00', array( 'meta' => array( 'tags' => $tags ) ) ); };
$notes  = static function ( string $text, string $col = 'description' ): int { return photo( SAM, null, DAY . ' 11:00:00', array( $col => $text ) ); };
$named  = static function ( array $ids, string $customer = 'Sam & Casey Exampleton', ?string $pid = null ) use ( $mine, $home ): ?array {
	return ZJOB_Project_Photos::named_after_others( $ids, array( 'id' => $pid ?? $mine, 'customer_name' => $customer, 'customer_address' => $home ) );
};
foreach ( array(
	'of the couple, recorded alone too'                 => array( false, $tagged( 'Casey Exampleton' ) ),
	'and in a note'                                     => array( false, $notes( 'Measured for Casey Exampleton' ) ),
	'another customer, in small letters in a note'      => array( true, $notes( 'panels for riley sampleford' ) ),
	'and in a title'                                    => array( true, $notes( 'riley sampleford front', 'title' ) ),
	'two short words'                                   => array( true, $tagged( 'Li Na' ) ),
	'and small'                                         => array( true, $notes( 'for li na' ) ),
	'two signs'                                         => array( true, $tagged( '王 伟' ) ),
	'an apostrophe written the other way'               => array( true, $notes( "Rae O\u{2019}Sampleby, left" ) ),
	'a customer who goes by one word'                   => array( true, $tagged( 'panels', 'Quillfort' ) ),
	'that word among others'                            => array( false, $tagged( 'Quillfort street' ) ),
	'a one-word customer whose name is a word too'      => array( false, $tagged( 'king' ) ),
	'a color'                                           => array( false, $tagged( 'hunter green paint' ) ),
	'and somebody called so'                            => array( true, $tagged( 'Hunter Green' ) ),
	'two everyday words'                                => array( false, $tagged( 'kitchen and bath before' ) ),
	'and a business called so'                          => array( true, $tagged( 'Kitchen & Bath' ) ),
	'both names, hers among them'                       => array( false, $notes( 'Casey Exampleton wants it like Riley Sampleford' ) ),
	'a couple, as their Project has the name'           => array( true, $notes( 'Before, Noor & Rowan Quarryman, back' ) ),
	'and in a title, the "and" written out'             => array( true, $notes( 'noor and rowan quarryman', 'title' ) ),
	'one of the two and the surname far behind'         => array( false, $notes( 'Noor asked, Rowan said yes, Quarryman street' ) ),
	'her gate is hers'                                  => array( true, $notes( "Riley Sampleford's gate" ) ),
	'and written the other way, in small letters'       => array( true, $notes( "by riley sampleford\u{2019}s side door" ) ),
	'of the couple, the same'                           => array( false, $notes( "Casey Exampleton's gate, like Riley Sampleford's" ) ),
	'a first name\'s door in a color'                   => array( false, $notes( "Hunter's Green door" ) ),
	'nor in a tag, with a word between'                 => array( false, $tagged( "Riley's big sampleford door" ) ),
	'her gate in a tag is hers'                         => array( true, $tagged( "Riley Sampleford's gate" ) ),
	'two words of two notes'                            => array( false, $notes( 'Riley is late, Sampleford panels' ) ),
) as $what => $t ) {
	same( $t[0] ? array( $t[1] ) : array(), $named( array( $t[1] ) ), $what );
}
$signs = $tagged( 'Casey Exampleton' );
same( array(), $named( array( $signs ), 'Exampleton Signs', '' ), 'a business and a person at one address: by the address alone' );
same( array( $signs ), ZJOB_Project_Photos::named_after_others( array( $signs ), array( 'id' => '', 'customer_name' => 'Exampleton Signs', 'customer_address' => '77 Sample Ln, Springfield, NY 10001' ) ), 'at another address she is somebody else' );
$many = array();
for ( $i = 0; $i < 60; $i++ ) {
	$x      = chr( 97 + $i % 26 ) . chr( 97 + intdiv( $i, 26 ) );
	$many[] = $notes( ucfirst( $x ) . "lamox {$x}bentix " . ucfirst( $x ) . "cornox {$x}duskix" );
}
$many[] = $tagged( 'Riley Sampleford' );
same( array( end( $many ) ), $named( $many ), 'of a long lot with many words, none is left out' );
$wpdb->fail = 'customer_name LIKE';
ok( null === $named( $many ), 'unread is not "nobody"' );
$wpdb->fail = '';

finish();
