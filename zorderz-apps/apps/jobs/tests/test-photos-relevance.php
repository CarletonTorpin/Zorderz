<?php
/**
 * Whose photos a person is shown on a Project, on a job and around a sign, and which may be added where.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';

/* ── The world: Casey Exampleton's home, Riley Sampleford's next door, Blake Placeholder's far away ── */
$A_AT = array( 40.0, -100.0 );
$B_AT = away( $A_AT, 40 );
$C_AT = array( 40.4, -100.4 );
$ADDR = array( 'A' => '1 Sample Ln, Springfield, NY 10001', 'B' => '3 Sample Ln, Springfield, NY 10001', 'C' => '9 Far Rd, Springfield, NY 10001' );
place( $ADDR['A'], $A_AT );
place( $ADDR['B'], $B_AT );
place( $ADDR['C'], $C_AT );

$CLIENT = array(); // project => the billing system's client: one client at one street is one home
add_filter( 'zjob_project_client', static function ( $c, $pid ) {
	return (string) ( $GLOBALS['CLIENT'][ $pid ] ?? $c );
}, 10, 2 );

list( $eA, $A )   = quote( ALEX, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1001' ) );
list( $eA2, $A2 ) = quote( MORGAN, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1002' ) ); // the same home, a newer estimate
list( $eB, $B )   = quote( JORDAN, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1003' ) );
list( $eC, $C )   = quote( ALEX, 'Blake Placeholder', '9 Far Rd', array( 'doc_number' => '1004' ) );
list( $eR, $R )   = quote( MORGAN, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1005' ) ); // a logged repair at that home
$CLIENT = array( $A => 'c7', $A2 => 'c7', $R => 'c7' );
ok( 26 === strlen( $A ) && $A !== $A2 && Zdz_Ulid::is_valid( $A ), 'a Project id is a 26-character text id', $A );

$jA  = job( $eA, MORGAN, ROBIN, 'Casey Exampleton', $ADDR['A'] );
$jA2 = job( $eA2, MORGAN, BLAKE, 'Casey Exampleton', $ADDR['A'] );
$jB  = job( $eB, MORGAN, SAM, 'Riley Sampleford', $ADDR['B'] );
$jC  = job( $eC, MORGAN, 0, 'Blake Placeholder', $ADDR['C'] );
$jR  = job( $eR, MORGAN, BLAKE, 'Casey Exampleton', $ADDR['A'] );
$jX  = job( 0, MORGAN, SAM, 'Walk-in', '' ); // a job of no Project
foreach ( array( $jA => $A, $jA2 => $A2, $jB => $B, $jC => $C, $jR => $R ) as $j => $p ) {
	Zjob_Project::attach_job( $p, $j );
}
on_step( $A, 'preparer', RILEY );
$wpdb->insert( ZJOB_Repair_Log::table(), array( 'project_id' => $R, 'user_id' => BLAKE, 'created_at' => '2026-10-05 09:00:00' ) );
foreach ( array( $A, $A2, $B, $C, $R ) as $p ) {
	ZJOB_Project_Locate::refresh( $p );
}
flush_all();

/** Put a photo on a Project or a job, as the app stores it. */
function put_on( int $mid, string $pid, bool $off = false, int $by = MORGAN ): void {
	$GLOBALS['wpdb']->insert( ZJOB_Project_Media::table(), array( 'project_id' => $pid, 'media_id' => $mid, 'how' => 'picked', 'added_by' => $by, 'added_at' => '2026-10-11 10:00:00', 'removed_at' => $off ? '2026-10-11 11:00:00' : null ) );
}
function put_job( int $mid, int $job, string $conf = 'confirmed', bool $off = false, string $how = 'manual' ): void {
	$GLOBALS['wpdb']->insert( ZJOB_Media::table(), array( 'job_id' => $job, 'media_id' => $mid, 'confidence' => $conf, 'match_method' => $how, 'added_by' => MORGAN, 'added_at' => '2026-10-11 10:00:00', 'detached_at' => $off ? '2026-10-11 11:00:00' : null ) );
}
const RP     = 'zdz-route-planner';
$cam_sign    = array( 'for' => array( 'app' => 'route-planner', 'kind' => 'sign', 'ref' => 'p60' ) );
$cam_end     = array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end', 'ref' => 'p60' ) );
$up_sign     = array( 'mkt' => array( 'p' => 60, 'role' => 'sign' ) );
$up_end      = array( 'mkt' => array( 'p' => 60, 'role' => 'end' ) );
$N           = array(); // name => photo id
$N['sign up']     = photo( ALEX, away( $A_AT, 5 ), '2026-10-10 10:00:00', array( 'source_app' => RP, 'meta' => $up_sign ) );   // Alex's own upload of a yard sign at Casey's home
$N['sign cam']    = photo( JORDAN, away( $A_AT, 3 ), '2026-10-10 10:00:00', array( 'meta' => $cam_sign ) );                    // Jordan's camera photo of one there
$N['sign whose']  = photo( JORDAN, away( $A_AT, 8 ), '2026-10-10 10:00:00', array( 'source_app' => RP, 'meta' => $up_sign ) ); // at a home nobody can name
$N['B job']       = photo( SAM, $B_AT );
$N['B team']      = photo( JORDAN, away( $B_AT, 2 ), '2026-10-10 10:00:00', array( 'privacy' => 'team' ) );
$N['off']         = photo( JORDAN, away( $A_AT, 10 ), '2026-10-10 10:00:00', array( 'privacy' => 'team' ) );                   // taken off Riley's
$N['suggested']   = photo( SAM, away( $A_AT, 12 ), '2026-10-10 10:00:00', array( 'privacy' => 'team' ) );
$N['detached']    = photo( SAM, away( $A_AT, 14 ), '2026-10-10 10:00:00', array( 'privacy' => 'team' ) );
$N['free']        = photo( SAM, away( $A_AT, 6 ) );                                                                            // a private work photo of no Project
$N['pickup cam']  = photo( JORDAN, away( $A_AT, 20 ), '2026-10-10 10:00:00', array( 'meta' => $cam_end ) );
$N['pickup up']   = photo( JORDAN, away( $A_AT, 22 ), '2026-10-10 10:00:00', array( 'source_app' => RP, 'privacy' => 'team', 'meta' => $up_end ) );
$N['corner cam']  = photo( JORDAN, away( $A_AT, 30 ), '2026-10-10 10:00:00', array( 'meta' => $cam_sign ) );                   // a sign at a corner, not at a home
$N['corner team'] = photo( JORDAN, away( $A_AT, 32 ), '2026-10-10 10:00:00', array( 'privacy' => 'team', 'meta' => $cam_sign ) );
$N['corner up']   = photo( JORDAN, away( $A_AT, 34 ), '2026-10-10 10:00:00', array( 'source_app' => RP, 'meta' => $up_sign ) );
$N['library']     = photo( JORDAN, away( $A_AT, 36 ), '2026-10-10 10:00:00', array( 'source_app' => 'zdz-media' ) );           // a private upload of their own
$N['A job']       = photo( SAM, away( $A_AT, 16 ) );
$N['A and B']     = photo( SAM, away( $A_AT, 18 ) );
$N['B and C']     = photo( SAM, away( $B_AT, 3 ) );
$N['job of none'] = photo( SAM, away( $A_AT, 24 ) );
$N['A2 job']      = photo( SAM, away( $A_AT, 26 ) );
put_job( $N['B job'], $jB );
put_on( $N['B team'], $B );
put_on( $N['off'], $B, true );
put_job( $N['suggested'], $jB, 'suggested', false, 'geo' );
put_job( $N['detached'], $jB, 'confirmed', true );
put_job( $N['A job'], $jA );
put_on( $N['A and B'], $A );
put_job( $N['A and B'], $jB );
put_on( $N['B and C'], $B );
put_on( $N['B and C'], $C );
put_job( $N['job of none'], $jX );
put_job( $N['A2 job'], $jA2 );
$doc = array( 'privacy' => 'team', 'media_type' => 'document' );
$N['doc B']    = photo( SAM, away( $A_AT, 4 ), '2026-10-10 10:00:00', $doc + array( 'filename' => 'measurements.pdf' ) );
$N['doc free'] = photo( SAM, away( $A_AT, 6 ), '2026-10-10 10:00:00', $doc + array( 'filename' => 'notes.pdf' ) );
put_on( $N['doc B'], $B );
$N['named B']    = photo( SAM, null, '2026-10-10 10:00:00', array( 'privacy' => 'team', 'description' => 'Casey Exampleton side gate' ) );
$N['named free'] = photo( SAM, null, '2026-10-10 10:00:00', array( 'privacy' => 'team', 'description' => 'Casey Exampleton front door' ) );
put_on( $N['named B'], $B );

$SAID = array( $N['sign up'] => array( 'project' => $A, 'kind' => 'home_sign' ), $N['sign cam'] => array( 'project' => $A, 'kind' => 'home_sign' ), $N['sign whose'] => array( 'project' => '', 'kind' => 'home_sign' ) );
planner_says( $SAID );

function who( $panel ): array {
	$back = array_flip( $GLOBALS['N'] );
	$out  = array_map( static function ( $i ) use ( $back ) {
		return $back[ $i ] ?? $i;
	}, ids( $panel ) );
	sort( $out );
	return $out;
}
function near( string $pid, int $uid, int $limit = 60 ): array {
	flush_all();
	return ZJOB_Project_Photos::near_project( Zjob_Project::get( $pid ), $uid, $limit );
}
function named( string $pid, int $uid ): array {
	flush_all();
	return ZJOB_Project_Photos::named_project( Zjob_Project::get( $pid ), $uid, 60 );
}
function docs( string $pid, int $uid ): array {
	flush_all();
	return ZJOB_Project_Photos::documents_near_project( Zjob_Project::get( $pid ), $uid, 60 );
}
/** The panel shows exactly these. */
function shows( array $want, $panel, string $what ): void {
	sort( $want );
	same( $want, who( $panel ), $what );
}
$before = stored();

section( 'Whose Project it is' );
$T = static function ( int $u, string $p ): bool {
	flush_all();
	return ZJOB_Photo_Relevance::tied( $u, $p );
};
ok( $T( MORGAN, $A ) && $T( MORGAN, $B ), 'the owner: every Project' );
ok( $T( ALEX, $A ) && $T( ALEX, $C ) && ! $T( ALEX, $B ), 'who sold it is tied; seeing it through the reading grant is not a tie' );
ok( $T( JORDAN, $B ) && ! $T( JORDAN, $A ), 'the other salesperson: only the one they sold' );
ok( ! $T( CASEY, $A ) && ! $T( CASEY, $B ), 'the office is tied to neither' );
ok( $T( RILEY, $A ) && ! $T( RILEY, $B ) && ! $T( QUINN, $A ), 'confirmed on a step: tied; the rest of the shop: not' );
ok( $T( SAM, $B ) && $T( ROBIN, $A ) && ! $T( ROBIN, $B ), 'who installs it is tied' );
ok( $T( DEVIN, $A ) && ! $T( DEVIN, $B ), 'the crew lead of who installs it is tied' );
ok( ! $T( DEVICE, $A ) && ! $T( VIEWER, $A ) && ! $T( 0, $A ) && ! $T( ALEX, '' ) && ! $T( ALEX, '01J8ZQ4T7M0000000000000001' ), 'never the shared device, a Privacy View account, nobody, or no Project' );
$wpdb->fail = 'wp_zdz_work_items';
ok( ! $T( ALEX, $A ), 'a Project that cannot be read: not tied' );
$wpdb->fail = '';
ok( ZJOB_Photo_Relevance::office( CASEY ) && ! ZJOB_Photo_Relevance::office( ALEX ) && ! ZJOB_Photo_Relevance::office( DEVICE ), 'the office is the office role' );
ok( ZJOB_Photo_Relevance::worked_on( ROBIN, $A ) && ! ZJOB_Photo_Relevance::worked_on( DEVIN, $A ) && ! ZJOB_Photo_Relevance::worked_on( CASEY, $A ), 'worked on it: whoever installs it, not their lead' );
ok( ! ZJOB_Photo_Relevance::is_admin( VIEWER ) && ZJOB_Photo_Relevance::is_admin( MORGAN ), 'a Privacy View account is not the admin tier here' );

section( 'What ties a photo to a Project' );
flush_all();
$L  = ZJOB_Photo_Relevance::links( array_merge( array_values( $N ), array( $N['A job'], 0, -2 ) ) );
$of = static function ( string $n ) use ( $L, $N ): array {
	$x = $L[ $N[ $n ] ]['projects'];
	sort( $x );
	return $x;
};
$two = static function ( string $a, string $b ): array {
	$x = array( $a, $b );
	sort( $x );
	return $x;
};
same( count( $N ), count( $L ), 'one answer per photo, each once' );
same( array( $B ), $of( 'B job' ), 'a photo on a job: the job\'s Project' );
same( array( $B ), $of( 'B team' ), 'a photo put on a Project' );
ok( array() === $of( 'off' ) && array() === $of( 'suggested' ) && array() === $of( 'detached' ) && array() === $of( 'free' ) && array() === $of( 'job of none' ), 'taken off, only suggested, detached, unfiled, on a job of no Project: of none' );
ok( $two( $A, $B ) === $of( 'A and B' ) && $two( $B, $C ) === $of( 'B and C' ), 'on two: both' );
ok( $A === $L[ $N['sign up'] ]['home'] && '' === $L[ $N['sign whose'] ]['home'] && null === $L[ $N['A job'] ]['home'], 'a yard sign at a home: whose home, or that nobody knows' );
$n = count( $wpdb->log );
ZJOB_Photo_Relevance::links( array_values( $N ) );
same( $n, count( $wpdb->log ), 'asked again in the same request: nothing is read twice' );
foreach ( array( 'wp_zdz_project_media', 'wp_zdz_job_media' ) as $t ) {
	flush_all();
	$wpdb->fail = $t;
	same( null, ZJOB_Photo_Relevance::links( array( $N['B job'] ) ), 'unread ' . $t . ': not known, never "of no Project"' );
	$wpdb->fail = '';
}
ok( is_array( ZJOB_Photo_Relevance::links( array( $N['B job'] ) ) ), 'a failed read is not kept' );

section( 'Photos at the home, person by person' );
$all    = array( 'sign up', 'sign cam', 'sign whose', 'B job', 'B team', 'off', 'suggested', 'detached', 'free', 'pickup cam', 'pickup up', 'corner cam', 'corner team', 'corner up', 'library', 'A job', 'A and B', 'B and C', 'job of none', 'A2 job' );
$common = array( 'off', 'suggested', 'detached', 'free', 'corner team', 'A job', 'A and B', 'job of none', 'A2 job' ); // of this home, or of no Project
shows( $all, near( $A, MORGAN ), 'the owner: every photo there' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'B and C' ) ), near( $A, ALEX ), 'who sold it: the home\'s, the yard signs there, and one also of their other Project; not the neighbour\'s, not a pick-up, not a corner sign\'s private photo' );
shows( array_merge( $common, array( 'sign cam', 'B job', 'B team', 'B and C', 'corner cam', 'corner up', 'library' ) ), array_filter( near( $A, JORDAN ) ), 'who sold next door: their own, the neighbour\'s and the shared ones; their own sign photo here, not Alex\'s private upload, not their own pick-up photos' );
shows( array_merge( $common, array( 'sign up', 'sign cam' ) ), near( $A, RILEY ), 'confirmed on a step: the yard signs at the home too' );
shows( $common, near( $A, QUINN ), 'the shop with no tie: no yard sign at the home' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'library' ) ), near( $A, ROBIN ), 'who installs it' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'library' ) ), near( $A, DEVIN ), 'and their crew lead' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'library' ) ), near( $A, CASEY ), 'the office: the yard signs at the home; not the neighbour\'s photos' );
shows( array_merge( $common, array( 'B job', 'B team', 'B and C', 'library' ) ), near( $A, SAM ), 'who installs next door: no yard sign at this home' );
shows( array_merge( $common, array( 'library' ) ), near( $A, VIEWER ), 'a Privacy View account is tied to nothing' );
ok( ! array_intersect( array( 'sign up', 'sign cam', 'B job', 'pickup cam', 'corner cam' ), who( near( $A, DEVICE ) ) ), 'the shared device: none of them' );
$r = near( $A, ALEX, 4 );
ok( 4 === count( $r['items'] ) && 8 === $r['more'] && ! isset( $r['unchecked'] ), '"more" counts only what this person may see', array( count( $r['items'] ), $r['more'] ) );
$r = near( $A, ALEX );
same( 12, $r['scanned'], 'and so does the count of photos looked at' );
$d = array_column( $r['items'], 'distance_m' );
$s = $d;
sort( $s );
same( $s, $d, 'nearest first' );

section( 'A photo\'s address' );
$by = array_column( $r['items'], null, 'media_id' );
$u  = $by[ $N['sign cam'] ]['url'];
ok( false !== strpos( $u, 'zdz_media=' ) && false !== strpos( $u, 'zprj_g=' ) && false === strpos( $by[ $N['sign up'] ]['url'], 'zprj_g=' ), 'another person\'s private photo goes through the photo server with a grant; one\'s own needs none', $u );
ok( false === strpos( json_encode( $r ), 'raw-' ) && false === strpos( json_encode( $r ), 'uploads' ), 'no file\'s own address is ever handed out' );
ok( false === strpos( json_encode( $r ), '40.0000' ) && ! isset( $r['items'][0]['gps_lat'] ), 'nor a photo\'s place' );
parse_str( (string) parse_url( $u, PHP_URL_QUERY ), $_GET );
$row = array( 'id' => $N['sign cam'], 'user_id' => JORDAN );
ok( true === ZJOB_Project_Photos::allow_granted( false, ALEX, $row ), 'the grant opens that photo for that person' );
ok( false === ZJOB_Project_Photos::allow_granted( false, QUINN, $row ) && false === ZJOB_Project_Photos::allow_granted( false, ALEX, array( 'id' => $N['corner cam'] ) ), 'not for anyone else, not for another photo' );
$_GET['zprj_e'] = time() - 5;
ok( false === ZJOB_Project_Photos::allow_granted( false, ALEX, $row ), 'nor once it has run out' );
$_GET['zprj_e'] = time() + 10 * 86400;
ok( false === ZJOB_Project_Photos::allow_granted( false, ALEX, $row ), 'nor with a later end written into it' );
$_GET = array();
$hour = 1790000000 - 1790000000 % 3600;
$g    = array( 'ZJOB_Project_Photos', 'grant_args' );
same( $g( 5, ALEX, $hour ), $g( 5, ALEX, $hour + 3599 ), 'read again within the hour, a photo keeps its address' );
ok( $g( 5, ALEX, $hour ) !== $g( 5, ALEX, $hour + 3600 ) && $g( 5, ALEX, $hour ) !== $g( 5, SAM, $hour ), 'not in the next one, and not for another person' );
foreach ( array( 0, 1, 1800, 3599 ) as $s ) {
	$left = $g( 5, ALEX, $hour + $s )['zprj_e'] - $hour - $s;
	ok( $left <= ZJOB_Project_Photos::GRANT_TTL && $left > ZJOB_Project_Photos::GRANT_TTL - 3600, 'it never works for longer than a grant may', $left );
}

section( 'Next door' );
$b_common = array( 'off', 'suggested', 'detached', 'free', 'corner team', 'A and B', 'job of none', 'B job', 'B team', 'B and C' );
shows( $all, near( $B, MORGAN ), 'the owner: every photo there' );
shows( array_merge( $b_common, array( 'A job', 'A2 job', 'library' ) ), near( $B, SAM ), 'who installs it: their own too, never the yard signs at the other home' );
shows( array_merge( $b_common, array( 'corner cam', 'corner up', 'library' ) ), near( $B, JORDAN ), 'who sold it: not the other home\'s photos, nor their own yard-sign photo at it' );
shows( array_merge( $b_common, array( 'library' ) ), near( $B, CASEY ), 'the office: not the yard signs of the other home' );
shows( array_merge( $b_common, array( 'A job' ) ), near( $B, ALEX ), 'who sold the other home: the photos of their own sale, but not the yard signs at it, their own included' );

section( 'One home, several estimates' );
$o = ZJOB_Photo_Relevance::own_ids( Zjob_Project::get( $A ) );
sort( $o );
$w = array( $A, $A2, $R );
sort( $w );
same( $w, $o, 'a home\'s estimates belong together' );
same( array( $B ), ZJOB_Photo_Relevance::own_ids( Zjob_Project::get( $B ) ), 'a Project in no home: itself' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'library' ) ), near( $A, BLAKE ), 'who installs the other estimate sees the home\'s yard signs here too' );
shows( array_merge( $common, array( 'sign up', 'sign cam', 'B and C' ) ), near( $A2, ALEX ), 'and who sold this one, on the other' );
$GLOBALS['options']['zjob_group_homes'] = '0';
foreach ( array( $A, $A2 ) as $p ) {
	ZJOB_Project_Locate::refresh( $p );
}
ok( ! array_intersect( array( 'sign up', 'sign cam' ), who( near( $A2, ALEX ) ) ) && ! in_array( 'A2 job', who( near( $A, QUINN ) ), true ), 'grouping switched off: each estimate is on its own again' );
$GLOBALS['options']['zjob_group_homes'] = '1';
foreach ( array( $A, $A2 ) as $p ) {
	ZJOB_Project_Locate::refresh( $p );
}

section( 'A logged repair shares nobody else\'s private work photos' );
ok( ZJOB_Photo_Relevance::is_repair( $R ) && ! ZJOB_Photo_Relevance::is_repair( $A ), 'which Project is a logged repair' );
$x = who( near( $R, RILEY ) );
ok( ! array_intersect( array( 'free', 'A job', 'sign up', 'sign cam' ), $x ) && in_array( 'suggested', $x, true ), 'no private work photo of another person; shared ones still', $x );
add_filter( 'zjob_project_photos_share_private', '__return_no', 10, 3 );
function __return_no() { return false; }
ok( ! array_intersect( array( 'free', 'A job' ), who( near( $A, QUINN ) ) ), 'the same everywhere when a business switches the sharing off' );
remove_all_filters( 'zjob_project_photos_share_private' );

section( 'Named photos and documents follow the same rule' );
shows( array( 'named free' ), named( $A, ALEX ), 'a photo naming the customer that is another Project\'s: not for who is not tied to that one' );
shows( array( 'named B', 'named free' ), named( $A, JORDAN ), 'for who is' );
shows( array( 'doc free' ), docs( $A, ALEX ), 'documents: the same' );
shows( array( 'doc B', 'doc free' ), docs( $A, JORDAN ), 'documents: the same, for who is tied' );

section( 'When something cannot be read' );
$wpdb->fail = 'wp_zdz_project_media';
$r          = near( $A, ALEX );
ok( array() === who( $r ) && ! empty( $r['unchecked'] ) && false !== strpos( $r['reason'], 'could not be checked' ), 'the links unread: nothing, and the panel says so', $r['reason'] );
ok( in_array( 'free', who( near( $A, SAM ) ), true ) && ! in_array( 'off', who( near( $A, SAM ) ), true ), 'one\'s own photos stay' );
ok( 20 === count( who( near( $A, MORGAN ) ) ), 'the owner, for whom nothing is judged: every photo' );
$r = docs( $A, JORDAN );
ok( array() === who( $r ) && false !== strpos( $r['reason'], 'document' ), 'documents say it in a document\'s words', $r['reason'] );
$wpdb->fail = '';
$plain      = array( 'off', 'suggested', 'detached', 'free', 'A job', 'A and B', 'job of none', 'A2 job', 'library' );
foreach ( array( 'throws' => static function () { throw new RuntimeException( 'x' ); }, 'answers nonsense' => static function () { return 'x'; }, 'does not sign' => static function ( $o ) { return $o; } ) as $what => $cb ) {
	remove_all_filters( 'zjob_photo_projects' );
	add_filter( 'zjob_photo_projects', $cb, 10, 2 );
	$r = near( $A, ROBIN );
	shows( $plain, $r, 'the app that owns the sign photos ' . $what . ': its photos are held back, the rest stay' );
	ok( ! empty( $r['unchecked'] ) && 0 === strpos( $r['reason'], 'Some photos here' ), 'and the panel says so', $r['reason'] );
	ok( ! array_intersect( array( 'sign up', 'sign cam' ), who( near( $A, ALEX ) ) ), 'one\'s own sign photo too: whose home it is at cannot be told' );
}
planner_says( $SAID + array( $N['free'] => array( 'project' => $B, 'kind' => 'project' ), 999999 => array( 'project' => $B, 'kind' => 'project' ), $N['off'] => 'nonsense', $N['detached'] => array( 'project' => $B, 'kind' => 'corner' ) ) );
$x = who( near( $A, ALEX ) );
ok( ! in_array( 'free', $x, true ) && in_array( 'off', $x, true ) && in_array( 'detached', $x, true ), 'an app may say a photo is of a Project; anything else it says is ignored', $x );
planner_says( $SAID );

section( 'Limits' );
$rows = array();
for ( $i = 1; $i <= 3001; $i++ ) {
	$rows[] = array( 'id' => 800000 + $i, 'photographer_id' => SAM, 'privacy' => 'team', 'source_app' => 'zdz-camera', 'meta_json' => null );
}
flush_all();
list( $k, $un, $some, $cap ) = ZJOB_Photo_Relevance::for_project( array_slice( $rows, 0, 301 ), Zjob_Project::get( $A ), ALEX );
ok( 301 === count( $k ) && ! $un && ! $some && ! $cap, 'a long list is judged in parts, none dropped', count( $k ) );
list( $k, $un, $some, $cap ) = ZJOB_Photo_Relevance::for_project( $rows, Zjob_Project::get( $A ), ALEX, array( 803001 => true ) );
$k = array_map( 'intval', array_column( $k, 'id' ) );
ok( 3000 === count( $k ) && in_array( 803001, $k, true ) && ! in_array( 803000, $k, true ) && $cap, 'past the limit: the job\'s own first, the rest held back, and it is said', count( $k ) );
ok( '' !== ZJOB_Photo_Relevance::unchecked_reason( false, false, 'job', false, true ), 'in words' );
flush_all();
for ( $i = 0; $i < 100; $i++ ) {
	ZJOB_Photo_Relevance::tied( ALEX, sprintf( '01J8ZQ4T7M%016d', $i ) );
}
ok( ! ZJOB_Photo_Relevance::tied( ALEX, $A ) && ZJOB_Photo_Relevance::tied( JORDAN, $B ) && ZJOB_Photo_Relevance::tied( MORGAN, $A ), 'a person is checked against at most 100 Projects in one request; past that, no' );
$cut = array( 'source_app' => 'zdz-camera', 'meta_json' => '{"for":{"app":"route-planner","kind":"trailer_end"' );
ok( ZJOB_Photo_Relevance::pickup( $cut ) && ZJOB_Photo_Relevance::from_planner( $cut ) && ZJOB_Photo_Relevance::pickup( array( 'source_app' => RP, 'meta_json' => '{"mkt":{"role":"end"' ) ), 'a pick-up photo is known even when its data is cut short' );
ok( ! ZJOB_Photo_Relevance::pickup( array( 'source_app' => 'zdz-camera', 'meta_json' => '{"mkt":{"role":"end"}}' ) ) && ! ZJOB_Photo_Relevance::from_planner( array( 'source_app' => 'zdz-camera', 'meta_json' => '{"for":{"app":"receipts","kind":"sign"}}' ) ), 'another app\'s photo is not taken for one' );

same( $before, stored(), 'nothing above wrote anything' );

section( 'An estimate\'s own photos' );
$D_AT = array( 40.8, -100.8 );
$E_AT = away( $D_AT, 30 );
place( '7 Example Ct, Springfield, NY 10001', $D_AT );
place( '8 Example Ct, Springfield, NY 10001', $E_AT );
list( , $D ) = quote( ALEX, 'Morgan Exampleton', '7 Example Ct', array( 'doc_number' => '1007' ) );
list( , $E ) = quote( JORDAN, 'Devin Sampleford', '8 Example Ct', array( 'doc_number' => '1008' ) );
$wpdb->insert( 'wp_zest_estimates', array( 'customer_name' => 'Jordan Placeholder', 'customer_street' => '10 Example Ct', 'doc_number' => '1999', 'created_by' => JORDAN, 'created_at' => '2026-10-01 09:00:00' ) ); // made no Project
$est = array( 'source_app' => 'estimate-creator' );
$N['est E']     = photo( SAM, $E_AT, '2026-10-10 10:00:00', $est + array( 'source_ref' => 'est-1008-p0123456789' ) );
$N['est loose'] = photo( SAM, $E_AT, '2026-10-10 10:00:00', $est + array( 'source_ref' => 'est-1999-p0123456789' ) );
$N['est none']  = photo( SAM, $E_AT, '2026-10-10 10:00:00', $est + array( 'source_ref' => 'est-h0123456789-p0123456789' ) );
shows( array( 'est none' ), near( $D, ALEX ), 'on the home next door: not the other estimate\'s photo, nor one of an estimate that made no Project' );
shows( array( 'est E', 'est loose', 'est none' ), near( $D, JORDAN ), 'for who sold and wrote those: both' );
shows( array( 'est E', 'est none' ), near( $E, ALEX ), 'on its own Project: that estimate\'s photo' );
same( array( '1008', '', '', '' ), array_map( array( 'ZJOB_Photo_Relevance', 'est_num' ), array( 'est-1008-p0123456789', 'est-h0123456789-p0123456789', 'photo:x-1008', 'est-' ) ), 'the document number in an upload\'s reference' );
same( '1007-A', ZJOB_Photo_Relevance::est_num( 'est-1007-A-p0123456789' ), 'whole, hyphen and letters too' );
$wpdb->fail = 'wp_zest_estimates';
flush_all();
same( null, ZJOB_Photo_Relevance::links( array( $N['est E'] ) ), 'the estimates unread: not known' );
$wpdb->fail = '';

section( 'Adding a photo' );
$may = static function ( string $n, string $p, int $u ) use ( $N ): string {
	flush_all();
	return ZJOB_Project_Media::visible_on( $N[ $n ], Zjob_Project::get( $p ), $u );
};
ok( '' === $may( 'pickup cam', $B, JORDAN ) && '' === $may( 'sign cam', $B, JORDAN ), 'one\'s own pick-up photo, or yard-sign photo of another home: on no Project' );
ok( 'near' === $may( 'sign cam', $A, ALEX ) && 'near' === $may( 'B team', $B, JORDAN ), 'a yard-sign photo on its own home, a photo on its own Project: yes' );
ok( '' === $may( 'pickup cam', $A, MORGAN ) && '' === $may( 'sign up', $B, MORGAN ) && 'near' === $may( 'library', $A, MORGAN ), 'the owner is no exception to where a photo belongs' );
ok( '' === $may( 'B job', $A, ALEX ) && '' === $may( 'corner cam', $A, ALEX ), 'a photo this person is not shown cannot be added by its number' );
ok( 'own' === $may( 'named B', $C, SAM ), 'one\'s own photo from anywhere' );
$wpdb->fail = 'wp_zdz_project_media';
ok( '' === $may( 'B team', $B, JORDAN ), 'the links unread: nothing is added' );
$wpdb->fail = '';
section( 'The photos on a Project, through its requests' );
$link = static function ( int $u, string $p, int $m, bool $off = false, string $nonce = 'good' ): Answer {
	return ask( array( 'ZJOB_Project_Media', 'ajax_link' ), $u, array( 'project_id' => $p, 'media_id' => $m ) + ( $off ? array( 'remove' => 1 ) : array() ), $nonce );
};
$rows_on = static function ( string $p ) use ( $wpdb ): int {
	return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZJOB_Project_Media::table() . ' WHERE project_id = %s AND removed_at IS NULL', $p ) );
};
$n = $rows_on( $A );
$a = $link( ALEX, $A, $N['free'] );
ok( $a->ok && $n + 1 === $rows_on( $A ) && $A === $a->data['project_id'], 'who may act on it adds a photo at the address', $a->data );
$link( ALEX, $A, $N['free'] );
same( $n + 1, $rows_on( $A ), 'twice is once' );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_Project_Media::table() . ' WHERE media_id = %d AND removed_at IS NULL', $N['free'] ), ARRAY_A );
ok( $A === $row['project_id'] && 'near' === $row['how'] && ALEX === (int) $row['added_by'], 'kept with who, how and the whole text id', $row );
same( array( 403, 403, 404, 403, 403 ), array(
	$link( ALEX, $B, $N['free'] )->code_,               // sees it through the reading grant only
	$link( ALEX, $A, $N['corner cam'] )->code_,         // a photo they are not shown
	$link( QUINN, $B, $N['free'] )->code_ ?: 404,       // may not open that Project
	$link( DEVICE, $A, $N['free'] )->code_,             // the shared device
	$link( VIEWER, $A, $N['free'] )->code_,             // a Privacy View account
), 'refused: a reader, an unseen photo, no such Project for them, the shared device, a Privacy View account' );
same( 403, $link( ALEX, $A, $N['free'], false, 'bad' )->code_, 'and without a good nonce' );
same( 403, $link( RILEY, $A, $N['free'], true )->code_, 'somebody else cannot take it off' );
ok( $link( ALEX, $A, $N['free'], true )->ok && $n === $rows_on( $A ), 'whoever added it can' );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZJOB_Project_Media::table() . ' WHERE media_id = %d', $N['free'] ), ARRAY_A );
ok( ALEX === (int) $row['removed_by'] && null !== $row['removed_at'], 'and the row stays, with who took it off' );
$wpdb->fail = 'wp_zdz_job_media';
same( 409, $link( ALEX, $A, $N['free'] )->code_, 'what cannot be checked just now: nothing added, try again' );
$wpdb->fail = '';
$a = ask( array( 'ZJOB_Project_Media', 'ajax_photos' ), ALEX, array( 'project_id' => $A ) );
ok( $a->ok && array( 'linked', 'record', 'near', 'named', 'docs', 'camera_jobs' ) === array_keys( $a->data['media'] ), 'the opened Project\'s photos in one answer', $a->data );
$seen = array();
foreach ( array( 'linked', 'record', 'near', 'named' ) as $k ) {
	$seen = array_merge( $seen, array_column( $a->data['media'][ $k ]['items'] ?? array(), 'media_id' ) );
}
same( count( $seen ), count( array_unique( $seen ) ), 'each photo once' );
same( 404, ask( array( 'ZJOB_Project_Media', 'ajax_photos' ), RILEY, array( 'project_id' => $C ) )->code_, 'a Project they may not open: not available' );
same( 404, ask( array( 'ZJOB_Project_Media', 'ajax_photos' ), MORGAN, array( 'project_id' => '7' ) )->code_, 'a number is not a Project' );

finish();
