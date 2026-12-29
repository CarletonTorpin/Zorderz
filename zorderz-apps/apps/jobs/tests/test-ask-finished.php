<?php
/**
 * "At 12 Sample Street. Service finished?", asked once after Done in the camera: when it is asked, when it is not, what one
 * tap does, and what is told to whom afterwards.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-ask-finished.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';
define( 'ZJOB_APP_ID', 'jobs' );
require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-sealed.php';
foreach ( array( 'notes', 'notify', 'crm', 'accept-notice', 'project-orders', 'sign-homes', 'pack', 'photos', 'ask-finished' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zjob-' . $f . '.php';
}
$later = array();
$can_wait = true;
function wp_schedule_single_event( $at, $hook, $args = array() ) { $GLOBALS['later'][] = array( $at, $hook, $args ); return $GLOBALS['can_wait']; }
final class Ask_CRM implements ZJOB_CRM_Provider {
	public static $asked = array();
	public function available(): bool { return true; }
	public function create_child_lead( array $job ): array { return array( 'ok' => true, 'child_lead_id' => 0, 'steps' => array(), 'error' => '' ); }
	public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array { self::$asked[] = array( (int) $job['id'], $worker_id ); return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
	public function post_eta_note( array $job, string $eta, int $worker_id ): array { return array( 'ok' => true, 'error' => '' ); }
	public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array { return array( 'ok' => true, 'error' => '', 'steps' => array() ); }
	public function resolve_contact_info( int $contact_id ): array { return array( 'address' => '', 'phone' => '', 'business' => '' ); }
}
add_filter( 'zdz_job_crm_provider', static function () { return new Ask_CRM(); } );
$sent = array();
add_filter( 'zim_dm_send', static function ( $x, $from, $to, $body ) { $GLOBALS['sent'][] = array( $from, $to ); return array( 'message_id' => 1 ); }, 10, 5 );
add_action( 'zjob_job_audited', array( 'Zjob_Project', 'on_job_changed' ), 10, 1 );
add_action( 'zjob_job_audited', array( 'ZJOB_Media', 'on_job_audited' ), 30, 1 );
ZJOB_Ask_Finished::init();
planner_says( array() );

$Q  = 'ZJOB_Ask_Finished';
$C  = array( 40.7, -73.9 );
$zone = new DateTimeZone( $GLOBALS['tz'] );
$noon = ( new DateTimeImmutable( 'today 14:00', $zone ) )->getTimestamp();
$Q::$now = $noon;
/** A photo of today, so many minutes before now, as the camera files it. */
$shot = static function ( int $by, ?array $at, int $ago, array $meta = array(), array $more = array() ) use ( $noon, $zone ): int {
	$when = ( new DateTimeImmutable( '@' . ( $noon - 60 * $ago ) ) )->setTimezone( $zone )->format( 'Y-m-d H:i:s' );
	return photo( $by, $at, $when, $more + array( 'meta' => $meta + array( 'gps_accuracy' => 8 ) ) );
};
/** Everything of one try is forgotten, as on another day. */
$again = static function (): void { $GLOBALS['temp'] = array(); flush_all(); };
$ask = static function ( int $u, array $ids, bool $fresh = true ) use ( $again, $Q ): array {
	if ( $fresh ) { $again(); } else { flush_all(); }
	$GLOBALS['me'] = $u;
	return $Q::decide( $u, $ids );
};
$why = static function ( int $u, array $ids, bool $fresh = true ) use ( $ask ): string { return $ask( $u, $ids, $fresh )['outcome']; };

place( '12 Sample St, Springfield, NY 10001', $C, '12 SAMPLE STREET, SPRINGFIELD, NY, 10001' );
list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '12 Sample St', array( 'status' => 'accepted' ) );
$jA = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001' );
ZJOB_Project_Locate::refresh( $A );
$before = $shot( SAM, away( $C, 5 ), 95 );
$after  = $shot( SAM, away( $C, 6 ), 1 );
$ids    = array( $before, $after );

section( 'Off until an administrator turns it on' );
same( 'off', $why( SAM, $ids ), 'nothing is asked' );
same( 403, ask( array( $Q, 'ajax_ask' ), SAM, array( 'media_ids' => implode( ',', $ids ) ) )->code_, 'nor answered' );
$GLOBALS['options'][ $Q::OPTION ] = array( 'on' => true, 'minutes' => 30 );

section( 'The line' );
$r = $ask( SAM, $ids );
same( array( 'outcome' => 'shown', 'line' => array( 'job_id' => $jA, 'project_id' => $A, 'text' => 'At 12 Sample Street. Service finished?' ) ), $r, 'the street as the map writes it, the business\'s word for the work, and no name' );
same( 'seen_today', $why( SAM, $ids, false ), 'once a day' );
$Q::$now = $noon + 86400;
same( 'no_fix', $why( SAM, $ids, false ), 'yesterday\'s photos are no question today' );
$Q::$now = $noon;
same( array( 'off', 'off', 'off', 'off' ), array( $why( DEVICE, $ids ), $why( VIEWER, $ids ), $why( SAM, array() ), $why( 0, $ids ) ), 'never on the shared device, in Privacy View, or for nothing' );

same( 'shown', $why( SAM, array( $shot( SAM, away( $C, 5 ), 0 ) ) ), 'a visit is counted from the first photo there, whichever session took it' );

section( 'When it is not asked' );
same( 'none', $why( ROBIN, array( $shot( ROBIN, array( 41.2, -73.9 ), 0 ) ) ), 'at a house nobody works at' );
$r1 = $shot( ROBIN, away( $C, 4 ), 40 );
same( 'not_yours', $why( ROBIN, array( $r1 ) ), 'at somebody else\'s job' );
same( 'no_fix', $why( SAM, array( $before, $shot( SAM, null, 0 ) ) ), 'when the last photo has no place, even after a good one' );
same( 'no_fix', $why( SAM, array( $shot( SAM, away( $C, 5 ), 0, array( 'gps_accuracy' => 400 ) ) ) ), 'nor when it is a vague one' );
same( 'no_fix', $why( SAM, array( $r1 ) ), 'nor when it is somebody else\'s photo' );
$wpdb->query( "DELETE FROM wp_zdz_user_media WHERE user_id = " . SAM );
$new = $shot( SAM, away( $C, 5 ), 10 );
same( 'too_early', $why( SAM, array( $new ) ), 'ten minutes after the first photo there' );
$GLOBALS['options'][ $Q::OPTION ]['minutes'] = 10;
same( 'shown', $why( SAM, array( $new ) ), 'which a business may choose' );
$GLOBALS['options'][ $Q::OPTION ]['minutes'] = 30;
$before = $shot( SAM, away( $C, 5 ), 95 );
$after  = $shot( SAM, away( $C, 6 ), 1 );
$ids    = array( $before, $after );
same( 'shown', $why( SAM, $ids ), 'and with the old ones back it is asked' );

list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '14 Sample St', array( 'status' => 'accepted' ) );
$jB = job( $eB, JORDAN, ROBIN, 'Riley Sampleford', '14 Sample St, Springfield, NY 10001' );
ZJOB_Project_Locate::refresh( $B );
same( 'unplaced', $why( SAM, $ids ), 'next door is at work, and the map does not know where that is' );
place( '14 Sample St, Springfield, NY 10001', away( $C, 30 ) );
ZJOB_Project_Locate::refresh( $B );
same( 'several', $why( SAM, $ids ), 'both known: two customers at one spot' );
place( '14 Sample St, Springfield, NY 10001', away( $C, 900 ) );
ZJOB_Project_Locate::refresh( $B );
same( 'unplaced', $why( SAM, $ids ), 'next door placed far away: one of the two is wrong' );
$wpdb->query( "UPDATE wp_zdz_jobs SET status = 'done' WHERE id = {$jB}" );
place( '14 Sample St, Springfield, NY 10001', away( $C, 2, 2 ) );
ZJOB_Project_Locate::refresh( $B );
$near = $shot( SAM, away( $C, 2, 2 ), 0 );
same( 'nearer', $why( SAM, array( $before, $near ) ), 'a house worked at before is nearer to where they stand' );
place( '14 Sample St, Springfield, NY 10001', away( $C, 60 ) );
ZJOB_Project_Locate::refresh( $B );
same( 'shown', $why( SAM, $ids ), 'finished next door, and further off: asked' );
$jC = job( 0, ALEX, SAM, 'Avery Exampleby', '3 Example Ln, Springfield, NY 10001' );
same( 'unplaced', $why( SAM, $ids ), 'another job of theirs in town that the map does not know' );
place( '3 Example Ln, Springfield, NY 10001', away( $C, 5000 ) );
same( 'shown', $why( SAM, $ids ), '  until it does' );
$jF = job( 0, ALEX, ROBIN, 'Devin Exampleby', '88 N Sample Street, Springfield, NY 10001' );
same( 'unplaced', $why( SAM, $ids ), 'a colleague\'s on the same street, however it is written' );
$wpdb->query( "UPDATE wp_zdz_jobs SET customer_address = '88 N Sample Street, Northtown, NY 10999' WHERE id = {$jF}" );
same( 'shown', $why( SAM, $ids ), '  but not on another town\'s street of that name' );
list( $eS, $S ) = quote( JORDAN, 'Blake Exampleson', '40 Sample St', array( 'status' => 'accepted' ) );
ZJOB_Project_Locate::refresh( $S );
same( 'unplaced', $why( SAM, $ids ), 'work sold on that street that nobody has made a job of, and no place for it' );
$wpdb->query( "UPDATE wp_zest_estimates SET status = 'sent' WHERE id = {$eS}" );
same( 'shown', $why( SAM, $ids ), '  a mere quote is none' );
list( $eS2, $S2 ) = quote( JORDAN, 'Morgan Exampleson', '12 Sample St', array( 'status' => 'accepted' ) );
ZJOB_Project_Locate::refresh( $S2 );
same( 'several', $why( SAM, $ids ), 'a second one sold at the very house' );
$wpdb->query( "UPDATE wp_zdz_work_items SET state = 'cancelled' WHERE id = '{$S2}'" );
$jA2 = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001', array( 'component' => 'other' ) );
same( 'several', $why( SAM, $ids ), 'two open jobs of theirs there: which one is not guessed' );
$wpdb->query( "UPDATE wp_zdz_jobs SET assigned_user_id = " . BLAKE . " WHERE id = {$jA2}" );
same( array( 'shown', $jA ), array( $why( SAM, $ids ), $ask( SAM, $ids )['line']['job_id'] ), 'one theirs and one a colleague\'s: theirs' );
$wpdb->query( "UPDATE wp_zdz_jobs SET status = 'cancelled' WHERE id = {$jA2}" );
$forC = $shot( SAM, away( $C, 6 ), 0, array( 'job_id' => $jC ) );
same( 'other_job', $why( SAM, array( $before, $forC, $after ) ), 'a photo taken for another job' );
$wpdb->fail = 'wp_zdz_places';
same( 'error', $why( SAM, $ids ), 'and never when something cannot be read' );
$wpdb->fail = '';
$again();
for ( $i = 0; $i < 25; $i++ ) { $last = $why( SAM, $ids, false ); }
same( 'off', $last, 'nor for ever: a few yes or no answers a day' );
$GLOBALS['options'][ ZJOB_Project_PV_Test::OPT_READY ] = 2;
$wpdb->insert( 'wp_zjob_project_tests', array( 'project_id' => $A, 'account_id' => VIEWER, 'how' => 'marked', 'made_by' => MORGAN ) );
ZJOB_Project_PV_Test::flush_memo();
ZJOB_Project_Locate::refresh( $A );
same( 'none', $why( SAM, $ids ), 'nor about a test' );
$wpdb->query( 'DELETE FROM wp_zjob_project_tests' );
ZJOB_Project_PV_Test::flush_memo();
ZJOB_Project_Locate::refresh( $A );

section( 'The street' );
$part = static function ( string $a, bool $map = false ) use ( $Q ): string { return $Q::street_part( $a, $map ); };
same( array( '12 Oak Street', '12 Oak St N', '12 N Oak Hollow Rd', '', '', '' ), array( $part( '12 Oak Street Apt 4, Springfield' ), $part( '12 Oak St N, Springfield' ), $part( '12 N Oak Hollow Rd c/o Casey Exampleton' ), $part( '12 Oak, Springfield' ), $part( 'Casey Exampleton, 12 Oak St' ), $part( '12 St' ) ), 'ends where the street\'s name ends: no unit, no name, and nothing where no kind of street is named' );
$GLOBALS['options'][ ZDZ_Sealed::STREET_FIRST_OPT ] = array( 'rue' );
same( array( '', '12 Rue Example' ), array( $part( '12 Rue Example Casey, Springfield' ), $part( '12 Rue Example, Springfield', true ) ), 'where the kind comes first, only as the map writes it' );
$GLOBALS['options'][ ZDZ_Sealed::STREET_END_OPT ] = array( 'Weg' );
same( '12 Example Weg', $part( '12 Example Weg, Sampletown' ), 'by the region\'s own words' );
same( array( 'num' => 88, 'street' => 'sample', 'zip' => '10999', 'city' => 'northtown' ), $Q::parts( '88 N Sample Street, Northtown, NY 10999' ), 'to compare, the name alone' );

section( 'Finished, by who did the work' );
$press = static function ( string $what, int $u, int $job ) use ( $Q ): Answer { return ask( array( $Q, $what ), $u, array( 'job_id' => (string) $job ) ); };
$again();
same( 409, $press( 'ajax_yes', SAM, $jA )->code_, 'a job that was not asked about is not finished from here' );
$r = ask( array( $Q, 'ajax_ask' ), SAM, array( 'media_ids' => implode( ',', $ids ) ) );
same( $jA, $r->data['line']['job_id'], 'asked' );
same( array( 409, 403 ), array( $press( 'ajax_yes', ROBIN, $jA )->code_, $press( 'ajax_yes', DEVICE, $jA )->code_ ), 'nobody else can answer it' );
$later = array(); $sent = array(); Ask_CRM::$asked = array();
$y = $press( 'ajax_yes', SAM, $jA );
$j = ZJOB_Jobs::get( $jA );
same( array( true, 'Marked complete. It can now be signed off.', true ), array( $y->ok, $y->data['message'], $y->data['undo'] ), 'one tap' );
same( array( 'pending_close', '1' ), array( $j['status'], $j['finish_verified'] ), 'their own part is complete, and it waits for somebody else to sign it off' );
$has = json_decode( $j['finish_media_ids'], true );
ok( in_array( $after, $has, true ) && in_array( $before, $has, true ), 'with the photos they took there', $has );
same( array( array( SAM, 'finish' ) ), array_values( array_unique( array_map( static function ( $m ) { return array( (int) $m['added_by'], 'finish' ); }, $wpdb->get_results( "SELECT added_by FROM wp_zdz_job_media WHERE job_id = {$jA} AND confidence = 'confirmed'", ARRAY_A ) ), SORT_REGULAR ) ), '  which are the job\'s from then on' );
same( array( array(), array(), 1 ), array( $sent, Ask_CRM::$asked, count( $later ) ), 'nobody hears of it yet' );
same( 409, $press( 'ajax_yes', SAM, $jA )->code_, 'pressed twice, it is finished once' );
$u = $press( 'ajax_undo', SAM, $jA );
$j = ZJOB_Jobs::get( $jA );
same( array( true, 'open', null, null, '0', null ), array( $u->ok, $j['status'], $j['worker_done_at'], $j['finish_media_ids'], $j['finish_verified'], $j['close_deadline'] ), 'Undo: the job is as it was' );
$Q::tell( ...$later[0][2] );
same( array( array(), array() ), array( $sent, Ask_CRM::$asked ), '  and nobody is ever told' );
ok( $press( 'ajax_yes', SAM, $jA )->ok, 'it can be finished after all' );
$Q::tell( ...end( $later )[2] );
same( array( array( array( SAM, ALEX ) ), array( array( $jA, SAM ) ) ), array( $sent, Ask_CRM::$asked ), 'two minutes on, who gave it out and the CRM are told, once' );
ZJOB_Jobs::close_job( $jA, ALEX );
same( array( 409, 'done' ), array( $press( 'ajax_undo', SAM, $jA )->code_, ZJOB_Jobs::get( $jA )['status'] ), 'signed off, it cannot be taken back' );

section( 'Finished, by who may close it for somebody else' );
$wpdb->query( "UPDATE wp_zdz_jobs SET status = 'in_progress', closed_at = NULL, closed_by = 0, assurance_level = '', worker_done_at = NULL, finish_media_ids = NULL WHERE id = {$jA}" );
$m = array( $shot( MORGAN, away( $C, 3 ), 50 ), $shot( MORGAN, away( $C, 3 ), 0 ) );
$again();
same( $jA, ask( array( $Q, 'ajax_ask' ), MORGAN, array( 'media_ids' => implode( ',', $m ) ) )->data['line']['job_id'], 'the owner at the house is asked too' );
ok( $press( 'ajax_yes', MORGAN, $jA )->ok, 'and says so' );
$j = ZJOB_Jobs::get( $jA );
same( array( 'done', ZJOB_Jobs::ASSURANCE_MANAGER ), array( $j['status'], $j['assurance_level'] ), 'marked done by them, and written down as that, not as signed off by two' );
ok( $press( 'ajax_undo', MORGAN, $jA )->ok, 'and taken back' );
$j = ZJOB_Jobs::get( $jA );
same( array( 'in_progress', '', '0' ), array( $j['status'], $j['assurance_level'], $j['closed_by'] ), '  as it was' );
$again();
ask( array( $Q, 'ajax_ask' ), SAM, array( 'media_ids' => implode( ',', $ids ) ) );
ZJOB_Jobs::reassign( $jA, BLAKE, MORGAN );
same( 409, $press( 'ajax_yes', SAM, $jA )->code_, 'given to somebody else since it was asked: refused' );
ZJOB_Jobs::reassign( $jA, SAM, MORGAN );
ZJOB_Jobs::change_status( $jA, 'open', MORGAN );
same( 409, $press( 'ajax_yes', SAM, $jA )->code_, 'nor when somebody has changed it since' );
ZJOB_Jobs::change_status( $jA, 'in_progress', MORGAN );

section( 'The photos stay required' );
$loose = $shot( SAM, away( $C, 6 ), 3 );
ZJOB_Media::attach( $jA, $loose, array( 'method' => 'schedule', 'confidence' => 'confirmed', 'actor_id' => SAM ) );
same( 'photos_required', ZJOB_Jobs::worker_complete( $jA, array( $loose ), array(), SAM )['error'], 'one that was only matched to the job is no finish photo' );
$old = photo( SAM, $C, '2026-10-01 10:00:00' );
ZJOB_Media::attach( $jA, $old, array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => SAM ) );
same( 'photos_required', ZJOB_Jobs::worker_complete( $jA, array( $old ), array(), SAM )['error'], 'nor one of another day' );
$theirs = $shot( ROBIN, away( $C, 6 ), 3 );
ZJOB_Media::attach( $jA, $theirs, array( 'method' => 'asserted', 'confidence' => 'confirmed', 'actor_id' => ROBIN ) );
same( 'photos_required', ZJOB_Jobs::worker_complete( $jA, array( $theirs ), array(), SAM )['error'], 'nor somebody else\'s' );
$can_wait = false;
$sent     = array();
$again();
ask( array( $Q, 'ajax_ask' ), SAM, array( 'media_ids' => implode( ',', $ids ) ) );
$press( 'ajax_yes', SAM, $jA );
same( array( array( SAM, ALEX ) ), $sent, 'where nothing can be put off, who gave it out is told at once' );
$done = array( 'status' => 'pending_close', 'at' => (string) ZJOB_Jobs::get( $jA )['worker_done_at'] );
same( array( false, false, true ), array( ZJOB_Jobs::undo_finish( $jA, ALEX, 'open', $done ), ZJOB_Jobs::undo_finish( $jA, SAM, 'open', array( 'at' => '2026-10-01 10:00:00' ) + $done ), ZJOB_Jobs::undo_finish( $jA, SAM, 'open', $done ) ), 'only who finished it takes it back, and only that very finish' );
$sent = array();
$Q::tell( $jA, SAM, '' );
same( array(), $sent, 'nobody is told of a job that is not finished' );

section( 'A business that lets work be finished without a photo' );
ask( array( $Q, 'ajax_undo' ), SAM, array( 'job_id' => (string) $jA ) );
ZJOB_Jobs::change_status( $jA, 'in_progress', MORGAN );
same( 'photos_required', ZJOB_Jobs::worker_complete( $jA, array(), array(), SAM )['error'], 'not unless it says so' );
$GLOBALS['options'][ ZJOB_Rules::OPTION ] = array( 'finish_photos' => 0 );
same( 'photos_required', ZJOB_Jobs::worker_complete( $jA, array( $theirs ), array(), SAM )['error'], 'photos that were sent and are none of its own are missing, not "none taken"' );
same( true, ZJOB_Jobs::worker_complete( $jA, array(), array( 'lat' => $C[0], 'lng' => $C[1], 'accuracy' => 10 ), SAM )['ok'], 'then it is finished without one' );
ok( ZJOB_Jobs::without_photo( ZJOB_Jobs::get( $jA ) ), 'and says so' );
same( 'two_party_no_photo', ZJOB_Jobs::close_job( $jA, MORGAN )['assurance'], 'signed off, it has a grade of its own' );
same( 'two_party_no_photo', ZJOB_Jobs::get( $jA )['assurance_level'], '  for good' );
same( array( 'two_party', 'system_auto_no_photo', 'manager_marked' ), array( ZJOB_Jobs::assurance( 'two_party', array( 'worker_done_at' => '2026-10-01 10:00:00', 'finish_media_ids' => '[7]' ) ), ZJOB_Jobs::assurance( 'system_auto', array( 'worker_done_at' => '2026-10-01 10:00:00', 'finish_media_ids' => '[]' ) ), ZJOB_Jobs::assurance( 'manager_marked', array( 'worker_done_at' => null ) ) ), 'one with a photo, and one marked done by a manager, are called what they were' );
unset( $GLOBALS['options'][ ZJOB_Rules::OPTION ] );

section( 'What is counted' );
$counts = get_option( $Q::COUNTS );
ok( 1 === count( $counts ) && (int) current( $counts )['shown'] >= 4 && 1 <= (int) current( $counts )['undone'], 'by the day', $counts );
ok( ! preg_match( '/[A-Za-z]{2,} [A-Z]|\d{4,}/', json_encode( array_values( $counts ) ) ) && ! array_diff( array_keys( current( $counts ) ), $Q::KEYS ), 'numbers under fixed words, and nothing else', $counts );

section( 'A business\'s own setting, from its pack' );
$pack = static function ( $v ): array { return ZJOB_Pack::plan( array( 'rules' => array( 'jobs' => array( 'ask_finished' => $v ) ) ) ); };
same( array( 'on' => true, 'minutes' => 45 ), $pack( array( 'on' => true, 'minutes' => 45 ) )['write'][ $Q::OPTION ] ?? null, 'on, after 45 minutes' );
same( array( 1, 1, 1 ), array( count( $pack( array( 'on' => true, 'minutes' => 2 ) )['refused'] ), count( $pack( 'yes' )['refused'] ), count( $pack( array( 'when' => 3 ) )['refused'] ) ), 'anything else is refused' );
$GLOBALS['options'][ $Q::OPTION ] = array( 'on' => true, 'minutes' => 9999 );
same( array( 'on' => true, 'minutes' => 30 ), $Q::settings(), 'and a number that is none is thirty' );
finish();
