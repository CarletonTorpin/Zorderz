<?php
/**
 * Which Project something is about: a note or a reminder (by where it was written, by a few words, by the writer's own
 * photos), a receipt's photo, a map link; and the address index all of these read.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';
require_once $zdz_root . '/zorderz/inc/class-zdz-request-guard.php';
require_once $zdz_root . '/zorderz/inc/class-zdz-service-breaker.php';
require_once $zdz_root . '/zorderz/inc/class-zdz-sweep.php';

$GLOBALS['tz'] = 'UTC';
$now  = static function ( string $shift = '' ): string {
	return gmdate( 'Y-m-d H:i:s', strtotime( 'now UTC' . ( '' !== $shift ? ' ' . $shift : '' ) ) );
};
$A_AT = array( 40.0, -100.0 );
$ADDR = array(
	'A' => '1 Sample Ln, Springfield, NY 10001',
	'B' => '3 Sample Ln, Springfield, NY 10001',  // 30 m on
	'C' => '9 Far Rd, Northtown, NY 10002',
	'D' => '11 Far Rd, Northtown, NY 10002',      // 5 m from C: no telling them apart
	'E' => '200 Example Way, Sampletown, NY 10003',
);
place( $ADDR['A'], $A_AT, '1 SAMPLE LN, SPRINGFIELD, NY, 10001' );
place( $ADDR['B'], away( $A_AT, 0, 30 ) );
$C_AT = array( 40.4, -100.4 );
place( $ADDR['C'], $C_AT );
place( $ADDR['D'], away( $C_AT, 0, 5 ) );

list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1001' ) );
list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1002', 'customer_org' => 'Example Co' ) );
list( $eC, $C ) = quote( ALEX, 'Blake Placeholder', '9 Far Rd', array( 'doc_number' => '1003', 'customer_city' => 'Northtown', 'customer_zip' => '10002' ) );
list( $eD, $D ) = quote( ALEX, 'Devin Sampleford', '11 Far Rd', array( 'doc_number' => '1004', 'customer_city' => 'Northtown', 'customer_zip' => '10002' ) );
list( $eE, $E ) = quote( ALEX, 'Morgan Exampleton', '200 Example Way', array( 'doc_number' => '1005', 'customer_city' => 'Sampletown', 'customer_zip' => '10003' ) );
$jA = job( $eA, ALEX, SAM, 'Casey Exampleton', $ADDR['A'] );
$jB = job( $eB, JORDAN, ROBIN, 'Riley Sampleford', $ADDR['B'], array( 'customer_business' => 'Example Co' ) );

section( 'The address index' );
same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM wp_zjob_project_places' ), 'empty at first' );
ZJOB_Project_Locate::sweep();
$rows = ZJOB_Project_Locate::rows( array( $A, $B, $C, $D, $E ) );
same( 5, count( $rows ), 'the hourly pass gives every Project its row' );
ok( 1 === $rows[ $A ]['house_num'] && abs( 40.0 - $rows[ $A ]['lat'] ) < 1e-6 && 'Casey Exampleton' === $rows[ $A ]['name'] && '2026-10-01' === substr( $rows[ $A ]['begun_at'], 0, 10 ), 'address, number, point, customer and when it began', $rows[ $A ] );
ok( null === $rows[ $E ]['lat'], 'an address nobody has placed yet has no point' );
$found = array_map( 'strval', array_column( ZJOB_Project_Locate::near( $A_AT[0], $A_AT[1], 100 ), 'project_id' ) );
same( array( $A, $B ), $found, 'near a point: the nearest first, whole text ids' );
same( array( $A ), array_column( ZJOB_Project_Locate::by_number( 1 ), 'project_id' ), 'by house number: 1 is not 11' );
place( $ADDR['E'], array( 40.8, -100.8 ) );
same( 1, ZJOB_Project_Locate::fill_from_cache(), 'a point somebody else looked up is picked up for free' );
$wpdb->fail = 'wp_zjob_project_places';
ok( null === ZJOB_Project_Locate::near( $A_AT[0], $A_AT[1], 100 ) && null === ZJOB_Project_Locate::rows( array( $A ) ) && null === ZJOB_Project_Locate::by_number( 1 ), 'unread is not "none"' );
$wpdb->fail = '';
$wpdb->update( 'wp_zdz_jobs', array( 'customer_address' => '5 Sample Ln, Springfield, NY 10001' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::on_job_changed( array( 'job_id' => $jA, 'media_id' => 5 ) );
same( 1, ZJOB_Project_Locate::rows( array( $A ) )[ $A ]['house_num'], 'a photo coming or going changes no address' );
ZJOB_Project_Locate::on_job_changed( array( 'job_id' => $jA ) );
same( 5, ZJOB_Project_Locate::rows( array( $A ) )[ $A ]['house_num'], 'a job that moved does' );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_address' => $ADDR['A'] ), array( 'id' => $jA ) );
ZJOB_Project_Locate::on_job_changed( $jA );

section( 'Looking an address up' );
$CALLS = array();
$WHERE = null;
add_filter( 'zdz_media_forward_geocode', static function ( $pre, $key ) {
	$GLOBALS['CALLS'][] = $key;
	return $GLOBALS['WHERE'];
}, 10, 2 );
list( , $F ) = quote( ALEX, 'Casey Exampleton', '300 Example Way', array( 'doc_number' => '1006' ) );
list( , $G ) = quote( ALEX, 'Casey Exampleton', '301 Example Way', array( 'doc_number' => '1007' ) );
list( , $H ) = quote( ALEX, 'Casey Exampleton', '302 Example Way', array( 'doc_number' => '1008' ) );
list( , $I ) = quote( ALEX, 'Casey Exampleton', '303 Example Way', array( 'doc_number' => '1009' ) );
ZJOB_Project_Locate::sweep();
same( ZJOB_Project_Locate::STOP_AFTER, count( $CALLS ), 'three misses in a row end a pass: the service may be down' );
$CALLS = array();
ZJOB_Project_Locate::sweep();
same( 1, count( $CALLS ), 'the next pass goes on with the ones not asked yet, never the same again today' );
$locate = static function ( int $u, string $p, string $nonce = 'good' ): Answer {
	return ask( array( 'ZJOB_Project_Locate', 'ajax_locate' ), $u, array( 'project_id' => $p ), $nonce );
};
$WHERE = array( 'lat' => 40.9, 'lng' => -100.9, 'matched' => '300 EXAMPLE WAY, SPRINGFIELD, NY' );
$a     = $locate( ALEX, $F );
ok( $a->ok && true === $a->data['located'] && null !== ZJOB_Project_Locate::rows( array( $F ) )[ $F ]['lat'], 'a person asks for one: found, and kept', $a->data );
ok( false === strpos( json_encode( $a->data ), '40.9' ), 'the answer does not say where' );
$a = $locate( ALEX, $G );
ok( $a->ok && false === $a->data['located'] && false !== strpos( $a->data['message'], 'wait' ), 'not twice in a few seconds' );
same( array( 403, 403, 403, 404, 404 ), array( $locate( ALEX, $F, 'bad' )->code_, $locate( DEVICE, $F )->code_, $locate( VIEWER, $F )->code_, $locate( SAM, $F )->code_, $locate( ALEX, '12' )->code_ ), 'refused without a nonce, on the shared device, in Privacy View, for a Project that is not theirs, for none' );
$t = 1000000;
$n = 0;
for ( $i = 0; $i < 60; $i++ ) {
	$n += ZJOB_Project_Locate::rate_ok( 9001, $t + $i * 11 ) ? 1 : 0;
}
same( ZJOB_Project_Locate::RATE_HOUR, $n, 'at most thirty an hour for one person' );
$n = 0;
for ( $i = 0; $i < 60; $i++ ) {
	$n += ZJOB_Project_Locate::site_ok( 2000000 ) ? 1 : 0;
}
same( ZJOB_Project_Locate::SITE_MIN, $n, 'and twenty a minute for everybody' );

section( 'A note, by where it was written' );
$here = static function ( int $uid, ?array $pt ): array {
	flush_all();
	return apply_filters( 'zdz_notes_project_candidates', null, $uid, $pt );
};
ZJOB_Notes_Anchor::init();
$pt = static function ( array $p, float $acc = 8.0 ): array {
	return array( 'lat' => $p[0], 'lng' => $p[1], 'acc' => $acc );
};
$r = $here( SAM, $pt( away( $A_AT, 3 ) ) );
ok( 1 === count( $r ) && $A === $r[0]['id'] && '1 Sample Ln' === $r[0]['label'] && 'Springfield' === $r[0]['city'] && 'here' === $r[0]['why'] && $r[0]['sure'], 'at the house of a job of theirs: that one, sure', $r );
ok( array( 'id', 'label', 'city', 'why', 'sure' ) === array_keys( $r[0] ) && false === strpos( json_encode( $r ), 'Exampleton' ), 'a street and a town, never a name' );
same( array(), $here( QUINN, $pt( away( $A_AT, 3 ) ) ), 'nobody is offered a Project they may not open' );
$r = $here( ALEX, $pt( $C_AT ) );
ok( 2 === count( $r ) && ! $r[0]['sure'] && ! $r[1]['sure'], 'two houses a few steps apart: both offered, none sure', $r );
same( array(), $here( SAM, $pt( $A_AT, 900.0 ) ), 'a vague fix says nothing' );
same( array(), $here( SAM, $pt( array( 10.0, 10.0 ) ) ), 'nor does somewhere else' );
same( array(), $here( DEVICE, $pt( $A_AT ) ), 'nor the shared device' );
$wpdb->update( 'wp_zdz_work_items', array( 'state' => 'cancelled' ), array( 'id' => $A ) );
ok( ! in_array( $A, array_column( $here( ALEX, $pt( away( $A_AT, 3 ) ) ), 'id' ), true ), 'one that was called off is not offered' );
$wpdb->update( 'wp_zdz_work_items', array( 'state' => 'open' ), array( 'id' => $A ) );
$GLOBALS['no_app'][ SAM . ':projects' ] = true;
same( array(), $here( SAM, $pt( away( $A_AT, 3 ) ) ), 'nor to someone who does not hold Projects' );
$GLOBALS['no_app'] = array();
for ( $i = 0, $n = 0; $i < ZJOB_Notes_Anchor::MAX_ASKS + 5; $i++ ) {
	$n += $here( BLAKE, $pt( $A_AT ) ) === array() ? 0 : 1;
}
same( array(), $here( BLAKE, $pt( $A_AT ) ), 'the question is counted by the day' );

section( 'A note, by the writer\'s own photos' );
// In a zone where it is about noon now: "a photo of five minutes ago" is today's at any hour these tests run, midnight too. A
// photo keeps the wall clock's time.
$noon          = 12 - (int) gmdate( 'G' );
$GLOBALS['tz'] = 'Etc/GMT' . ( $noon < 0 ? '+' : '-' ) . abs( $noon );
$wall          = static function ( string $shift ): string {
	return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( $shift )->format( 'Y-m-d H:i:s' );
};
$m = photo( SAM, away( $A_AT, 2 ), $wall( '-5 minutes' ), array( 'meta' => array( 'gps_accuracy' => 6 ) ) );
$r = $here( SAM, null );
ok( 1 === count( $r ) && $A === $r[0]['id'] && 'photos' === $r[0]['why'] && $r[0]['sure'], 'a photo of five minutes ago says where they are', $r );
flush_all();
ok( true === apply_filters( 'zdz_notes_at_project', null, SAM, $A ), 'and that they are at it today' );
ok( false === apply_filters( 'zdz_notes_at_project', null, SAM, $B ) && false === apply_filters( 'zdz_notes_at_project', null, ALEX, $A ), 'not at another, and nobody else is' );
$wpdb->update( 'wp_zdz_user_media', array( 'captured_at' => $wall( '-70 minutes' ) ), array( 'id' => $m ) );
$r = $here( SAM, null );
ok( 1 === count( $r ) && ! $r[0]['sure'], 'an hour later it is only a guess', $r );
$wpdb->update( 'wp_zdz_user_media', array( 'captured_at' => $wall( '-5 hours' ) ), array( 'id' => $m ) );
same( array(), $here( SAM, null ), 'and later still, nothing' );
$wpdb->update( 'wp_zdz_user_media', array( 'captured_at' => $wall( '-5 minutes' ), 'meta_json' => '{}' ), array( 'id' => $m ) );
same( array(), $here( SAM, null ), 'a photo that does not say how sharp its place is, says nothing' );
$GLOBALS['tz'] = 'UTC';
$wpdb->delete( 'wp_zdz_user_media', array( 'id' => $m ) );

section( 'A note, by a few words' );
$find = static function ( int $uid, string $words ): ?array {
	flush_all();
	return apply_filters( 'zdz_notes_find_projects', null, $uid, $words );
};
$r = $find( ALEX, 'placeholder' );
ok( 1 === count( $r ) && $C === $r[0]['id'] && 'named' === $r[0]['why'] && $r[0]['sure'], 'a whole name of one Project: sure', $r );
$r = $find( ALEX, 'placeh' );
ok( 1 === count( $r ) && ! $r[0]['sure'], 'a part of it: offered, not sure' );
$r = $find( ALEX, 'far rd' );
ok( 2 === count( $r ) && ! $r[0]['sure'], 'a street of two' );
same( 3, count( $find( ALEX, 'example way' ) ), 'at most three are offered' );
same( array(), $find( ALEX, 'pl' ), 'a part of two letters is not enough' );
same( null, $find( ALEX, 'p' ), 'and one letter is not looked for at all' );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_name' => 'Casey Wu' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::refresh( $A );
$r = $find( SAM, 'Wu' );
ok( 1 === count( $r ) && $A === $r[0]['id'] && $r[0]['sure'], 'a name of two letters is one, where it stands as a word', $r );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_name' => '王 Casey' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::refresh( $A );
$r = $find( SAM, '王' );
ok( 1 === count( $r ) && $A === $r[0]['id'] && $r[0]['sure'], 'and of one, where one letter is a word', $r );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_name' => 'Casey Exampleton' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::refresh( $A );
$wpdb->fail = 'wp_zjob_project_places';
same( null, $find( ALEX, 'placeholder' ), 'a list that could not be read is no answer, never "none"' );
$wpdb->fail = '';
same( array(), $find( SAM, 'placeholder' ), 'one they may not open is not found' );
same( array(), $find( VIEWER, 'exampleton' ), 'and a Privacy View account may not search: it would spell the names out' );
ok( false === strpos( json_encode( $find( ALEX, 'placeholder' ) ), 'Blake' ), 'no name in the answer' );
for ( $i = 0; $i < 60; $i++ ) {
	quote( JORDAN, 'Devin Placeholder', ( 500 + $i ) . ' Example Way', array( 'doc_number' => (string) ( 2000 + $i ), 'created_at' => '2026-11-01 09:00:00' ) );
}
foreach ( ZJOB_Project_Locate::due( 100 ) as $p ) {
	ZJOB_Project_Locate::refresh( $p );
}
$wpdb->update( 'wp_zdz_jobs', array( 'customer_name' => 'Casey Placeholder' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::refresh( $A );
$n = count( $wpdb->log );
$r = $find( SAM, 'placeholder' );
ok( 1 === count( $r ) && $A === $r[0]['id'] && count( $wpdb->log ) - $n < 60, 'sixty newer ones that are not theirs do not hide the one that is', array( $r, count( $wpdb->log ) - $n ) );
$wpdb->update( 'wp_zdz_jobs', array( 'customer_name' => 'Casey Exampleton' ), array( 'id' => $jA ) );
ZJOB_Project_Locate::refresh( $A );
$r = $find( SAM, '' );
ok( 1 === count( $r ) && $A === $r[0]['id'] && 'mine' === $r[0]['why'] && ! $r[0]['sure'], 'nothing typed: their own', $r );
same( array(), $find( ALEX, "far%rd" ), 'a wildcard is a letter like any other' );

section( 'A whole sentence' );
$said = static function ( int $uid, string $words ): ?array {
	flush_all();
	$r = apply_filters( 'zdz_notes_find_projects', null, $uid, $words, 'said' );
	return null === $r ? null : array_map( static function ( $c ) { return array( $c['id'], $c['said'], $c['sure'] ); }, $r );
};
same( array( array( $A, 'exampleton', false ) ), $said( SAM, 'exampleton wants the paint in white' ), 'a name in small letters, never sure' );
same( array( array( $A, "exampleton's", false ) ), $said( SAM, "leave the ladder by exampleton's shed" ), 'and somebody\'s' );
same( array( array( $A, '1 sample', false ) ), $said( SAM, 'be careful, 1 sample has a dog' ), 'a house number and its street' );
same( array( array( $A, 'Sample Ln', false ) ), $said( SAM, 'the trucks can\'t turn on Sample Ln today' ), 'a street' );
same( array(), $said( SAM, 'bring a sample of the paint, and 1 more' ), 'a word of a street says nothing' );
same( array(), $said( SAM, 'blake wants the paint in white' ), 'one they may not open is not found' );
same( array( array( $C, 'blake', false ) ), $said( ALEX, 'blake wants the paint in white' ), 'whoever may, finds it' );
same( array(), $said( VIEWER, 'exampleton wants the paint in white' ), 'nor any in Privacy View' );
same( 3, count( $said( ALEX, 'devin wants the paint in white' ) ), 'at most three' );
$wpdb->fail = 'wp_zjob_project_places';
same( null, $said( SAM, 'exampleton wants the paint in white' ), 'unread is no answer' );
$wpdb->fail = '';
foreach ( array(
	array( "O'Sampleby wants it white", "Rae O\u{2019}Sampleby", '4 Far Rd', "O'Sampleby", 'an apostrophe either way' ),
	array( 'email the proof to sample and sons', 'Sample & Sons Signs', '4 Far Rd', 'sample sons', '"and" for "&"' ),
	array( 'casey de placeholder called', 'Casey de Placeholder', '4 Far Rd', 'casey de', 'three words' ),
	array( 'the art goes back on the wall', 'Art Placeholder', '4 Far Rd', '', '"the art" is nobody' ),
	array( 'we start at dawn', 'Dawn Placeholder', '4 Far Rd', '', 'nor is "at dawn"' ),
	array( 'the slab at Kingfisher is wet', 'Casey Exampleton', '4 Kingfisher Ln', 'Kingfisher', 'the first word of a street, with a capital' ),
	array( 'the kingfisher is back', 'Casey Exampleton', '4 Kingfisher Ln', '', 'without one it is a bird' ),
	array( 'we finish on Friday', 'Joe Friday', '4 Far Rd', '', 'a day is a day' ),
	array( '王 called', '王 伟', '4 Far Rd', '', 'one sign alone: the names of a sentence say that' ),
) as $t ) {
	same( $t[3], ZJOB_Notes_Anchor::says( ZJOB_Notes_Anchor::words( $t[0] ), $t[1], $t[2] ), $t[4] );
}

section( 'What a note knows of its Project' );
flush_all();
$p = apply_filters( 'zdz_notes_project', null, $A, SAM );
ok( array( 'id', 'label', 'city', 'install_day', 'on_job', 'test', 'marked_test', 'code' ) === array_keys( $p ) && Zjob_Project::get_raw( $A )['human_code'] === $p['code'] && $A === $p['id'] && true === $p['on_job'] && false === $p['test'], 'its street, its town, its day, whether they work on it', $p );
same( false, apply_filters( 'zdz_notes_project', null, $A, ALEX )['on_job'], 'who only sold it is not on the job' );
ok( null === apply_filters( 'zdz_notes_project', null, $A, ROBIN ) && null === apply_filters( 'zdz_notes_project', null, '7', SAM ) && null === apply_filters( 'zdz_notes_project', null, '', SAM ), 'null for one they may not open, and for no such one' );
same( array( 'x' => 1 ), apply_filters( 'zdz_notes_project', array( 'x' => 1 ), $A, SAM ), 'somebody else\'s answer is left alone' );
$ids = apply_filters( 'zdz_notes_on_job_ids', null, SAM );
same( array( $A ), $ids, 'the Projects they are on, as text' );
$w = apply_filters( 'zdz_notes_project_words_to_code', null, $B, ROBIN );
ok( in_array( 'Riley Sampleford', $w['names'], true ) && in_array( 'Sampleford', $w['names'], true ) && in_array( 'Example Co', $w['names'], true ) && in_array( '3 Sample Ln', $w['streets'], true ) && in_array( 'Sample Ln', $w['streets'], true ), 'the words to replace for who may not read them', $w );
$c = apply_filters( 'zdz_notes_clean_for_project', null, 'They will pay $4,500 on Friday', $A );
ok( true === $c['amounts'] && false === strpos( $c['text'], '4,500' ) && false === $c['sealed'], 'an amount does not go into a note on a Project', $c );
same( null, apply_filters( 'zdz_notes_clean_for_project', null, 'x', 'not an id!' ), 'no Project, no answer: nothing is saved on one' );

section( 'Which installations are near a photo' );
$GLOBALS['tz'] = 'America/New_York';
$wpdb->update( 'wp_zdz_jobs', array( 'scheduled_start_utc' => '2026-10-15 02:30:00', 'scheduled_tz' => 'America/New_York' ), array( 'id' => $jA ) ); // half past ten at night on the 14th, there
$wpdb->update( 'wp_zdz_jobs', array( 'worker_done_at' => '2026-10-14 18:00:00' ), array( 'id' => $jB ) );
$ask = static function ( array $args ): array {
	return ZJOB_Installs::from_capability( $args + array( 'date' => '2026-10-14', 'points' => array( $GLOBALS['A_AT'] ), 'user_id' => SAM, 'tier' => 'tech' ) );
};
$r  = $ask( array() );
$by = array_column( $r['houses'], null, 'key' );
ok( $r['success'] && 2 === $r['count'] && isset( $by[ 'job:' . $jA ], $by[ 'job:' . $jB ] ), 'booked or finished on that day, by the clock there', $r );
ok( '1 Sample Ln' === $by[ 'job:' . $jA ]['label'] && 'Another job' === $by[ 'job:' . $jB ]['label'] && '' === $by[ 'job:' . $jB ]['address'], 'the street only of a job they may see' );
ok( false === strpos( json_encode( $r ), 'Exampleton' ) && false === strpos( json_encode( $r ), 'Sampleford' ), 'never a name' );
same( 0, $ask( array( 'date' => '2026-10-15' ) )['count'], 'nothing the day after' );
same( 1, $ask( array( 'radius_m' => 10 ) )['count'], 'nor out of reach' );
ok( ! $ask( array( 'date' => '2026-02-30' ) )['success'] && ! $ask( array( 'date' => 'x' ) )['success'], 'a day that is no day' );
ok( 'Another job' === $ask( array( 'is_kiosk' => true ) )['houses'][0]['label'], 'the shared device gets no street' );
$x = $ask( array( 'address' => '1 Sample Lane, Springfield' ) );
ok( true === array_column( $x['houses'], null, 'key' )[ 'job:' . $jA ]['is_address'] && false === array_column( $x['houses'], null, 'key' )[ 'job:' . $jB ]['is_address'], 'which of them is the address asked about' );
$wpdb->fail = 'wp_zdz_jobs';
ok( ! $ask( array() )['success'], 'unread is a failure, never "nobody there"' );
$GLOBALS['me'] = SAM;
$threw = false;
try {
	ZJOB_Installs::same_day_houses( array(), array( 'lat' => $A_AT[0], 'lng' => $A_AT[1], 'date' => '2026-10-14' ) );
} catch ( RuntimeException $e ) {
	$threw = true;
}
$wpdb->fail = '';
ok( $threw, 'and a receipt is told so too' );
same( 2, count( ZJOB_Installs::same_day_houses( array(), array( 'lat' => $A_AT[0], 'lng' => $A_AT[1], 'date' => '2026-10-14' ) ) ), 'the same houses for a receipt' );
same( array( 'x' ), ZJOB_Installs::same_day_houses( array( 'x' ), array( 'date' => '2026-10-14' ) ), 'no place given: nothing added' );
flush_all();
$h = ZJOB_Installs::houses_worked_at( array( array( 'lat' => $A_AT[0], 'lng' => $A_AT[1] ) ) );
same( 2, count( $h ), 'the houses worked at near a point, each once' );
$one = array_values( array_filter( $h, static function ( $x ) {
	return isset( $x['projects'][ $GLOBALS['A'] ] );
} ) )[0];
ok( isset( $one['jobs'][ $jA ] ) && $A === (string) array_key_first( $one['projects'] ), 'with its Project and its jobs' );
same( array( 'id', 'lat', 'lng', 'acc' ), array_keys( ZJOB_Installs::own_photo_points( SAM, array( photo( SAM, $A_AT, $now(), array( 'meta' => array( 'gps_accuracy' => 6 ) ) ) ) )[0] ), 'where one\'s own photo was taken' );
same( array(), ZJOB_Installs::own_photo_points( SAM, array( photo( ALEX, $A_AT, $now() ) ) ), 'and nobody else\'s' );

section( 'A map link that lands on the house' );
class ZDZ_Orchestrator {
	public static function point_agrees( string $address, string $matched ): bool { return '' !== $matched && 0 === strcasecmp( strtok( $address, ',' ), strtok( $matched, ',' ) ); }
}
$GLOBALS['me'] = SAM;
flush_all();
$p = ZJOB_Map_Point::for_address( $ADDR['A'] );
ok( is_array( $p ) && abs( 40.0 - $p['lat'] ) < 1e-6, 'the kept point of the house, when what it was matched to agrees', $p );
place( $ADDR['B'], away( $A_AT, 0, 30 ), '3 Sample Ct, Elsewhere, NY' );
same( null, ZJOB_Map_Point::for_address( $ADDR['B'] ), 'not when it does not' );
same( null, ZJOB_Map_Point::for_address( '77 Nowhere Known Rd' ), 'nor when nobody has placed it' );
$GLOBALS['me'] = VIEWER;
same( null, ZJOB_Map_Point::for_address( $ADDR['A'] ), 'never in Privacy View' );
$GLOBALS['me'] = DEVICE;
same( null, ZJOB_Map_Point::for_address( $ADDR['A'] ), 'nor on the shared device' );

section( 'Whose a Project is, beyond a permission\'s reach' );
$GLOBALS['me'] = 0;
flush_all();
$wpdb->query( 'DELETE FROM wp_zdz_user_media' );
$kind = static function ( int $u, string $p ): string {
	flush_all();
	return ZJOB_Project_Mine::kind( $u, $p );
};
same( '', $kind( BLAKE, $A ), 'nothing yet' );
$wpdb->insert( 'wp_zsch_appointments', array( 'owner_user_id' => BLAKE, 'status' => 'confirmed', 'start_utc' => $now( '+3 days' ) ) );
$ap = $wpdb->insert_id;
ZJOB_Project_Refs::put( $A, 'appointment', (string) $ap );
same( 'visit', $kind( BLAKE, $A ), 'on its visit' );
$wpdb->update( 'wp_zsch_appointments', array( 'status' => 'cancelled' ), array( 'id' => $ap ) );
same( '', $kind( BLAKE, $A ), 'which was cancelled' );
$mm = photo( BLAKE, null );
$wpdb->insert( 'wp_zdz_project_media', array( 'project_id' => $A, 'media_id' => $mm, 'how' => 'own', 'added_by' => BLAKE, 'added_at' => $now() ) );
same( 'photo', $kind( BLAKE, $A ), 'they added a photo to it' );
on_step( $A, 'preparer', BLAKE );
same( 'step', $kind( BLAKE, $A ), 'confirmed on a step counts for more' );
on_step( $A, 'seller', BLAKE );
ok( 'seller' === $kind( BLAKE, $A ) && 'seller' === ZJOB_Project_Mine::tie( BLAKE, $A ) && isset( ZJOB_Project_Mine::tied_ids( BLAKE )[ $A ] ), 'its confirmed salesperson most of all' );
same( array(), ZJOB_Project_Mine::tied_ids( DEVICE ), 'never the shared device' );

finish();
