<?php
/**
 * "Where does the job on Oak Street stand?": the read verb jobs.project_lookup on the app's real tables. Who may open a
 * Project decides what is found; several that fit are named and none is guessed; what was billed is told only to those the
 * Project shows it to.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-chat-lookup.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
require_once dirname( __DIR__ ) . '/includes/class-zjob-chat-bridge.php';

list( $e1, $p1 ) = quote( ALEX, 'Casey Exampleton', '12 Oak Street' );
$j1              = job( $e1, ALEX, SAM, 'Casey Exampleton', '12 Oak Street, Springfield', array( 'status' => 'done' ) );
$j2              = job( $e1, ALEX, ROBIN, 'Casey Exampleton', '12 Oak Street, Springfield' );
list( $e2, $p2 ) = quote( JORDAN, 'Riley Sampleford', '14 Oak Street' );
$j3              = job( $e2, JORDAN, SAM, 'Riley Sampleford', '14 Oak Street, Springfield' );
list( $e3, $p3 ) = quote( JORDAN, '', '3 Sample Lane', array( 'customer_org' => 'Example Co' ) );
foreach ( array( $p1, $p2, $p3 ) as $i => $pid ) { // the kit's database gives every Project the same number
	$wpdb->update( 'wp_zdz_work_items', array( 'human_code' => sprintf( 'PRJ-2026-%04d', $i + 1 ) ), array( 'id' => $pid ) );
}
Zjob_Project::refresh_status( $p1 );
Zjob_Project::refresh_status( $p2 );
$code = static function ( string $pid ): string { return (string) Zjob_Project::get( $pid )['human_code']; };
$ask  = static function ( int $uid, string $q, array $more = array() ): array {
	$GLOBALS['me'] = $uid;
	flush_all();
	return ZJOB_Chat_Bridge::project_lookup( $more + array( 'query' => $q, 'user_id' => $uid ) );
};

section( 'One Project' );
$r = $ask( ALEX, $code( $p1 ) );
ok( ! empty( $r['success'] ) && 1 === $r['found'] && $p1 === $r['project']['id'], 'found by its code', $r );
ok( false !== strpos( $r['message'], '**Casey Exampleton** (' . $code( $p1 ) . '), 12 Oak Street' ), 'whose, its code, and where', $r['message'] );
ok( false !== strpos( $r['message'], '1 of 2 parts finished (Service)' ), 'how much of it is done', $r['message'] );
ok( false !== strpos( $r['message'], 'Nothing is on the calendar' ), 'and that no day is set', $r['message'] );
same( $p1, $ask( ALEX, strtolower( $code( $p1 ) ) )['project']['id'] ?? '', 'a code in small letters is the same code' );
same( $p1, $ask( ALEX, 'casey example' )['project']['id'] ?? '', 'found by part of the name' );
same( $p1, $ask( ALEX, '12 Oak' )['project']['id'] ?? '', 'found by part of the address' );
same( $p3, $ask( JORDAN, 'example co' )['project']['id'] ?? '', 'found by the business, on a quote with no job yet' );
ok( false !== strpos( $ask( JORDAN, 'example co' )['message'], 'Stage: Quote.' ), 'which is said to be one' );
$wpdb->insert( 'wp_zsch_appointments', array( 'owner_user_id' => ROBIN, 'status' => 'confirmed', 'start_utc' => '2030-06-05 15:00:00' ) );
$wpdb->update( 'wp_zdz_jobs', array( 'scheduled_appt_id' => $wpdb->insert_id, 'scheduled_start_utc' => '2030-06-05 15:00:00', 'scheduled_tz' => 'UTC' ), array( 'id' => $j2 ) );
ok( false !== strpos( $ask( ALEX, $code( $p1 ) )['message'], 'On the calendar: ' ), 'and the day once there is one', $ask( ALEX, $code( $p1 ) )['message'] );

section( 'Several, and none' );
$r = $ask( MORGAN, 'oak street' );
ok( ! empty( $r['needs_clarify'] ) && 2 === $r['found'] && empty( $r['project'] ), 'two that fit: asked, not guessed', $r );
ok( false !== strpos( $r['message'], $code( $p1 ) ) && false !== strpos( $r['message'], $code( $p2 ) ), 'each with its code to ask again with', $r['message'] );
$r = $ask( MORGAN, 'Nobody Known' );
same( 0, $r['found'], 'nobody of that name' );
same( 0, $ask( MORGAN, 'o' )['found'], 'one letter means nothing' );
ok( ! empty( $ask( MORGAN, '' )['needs_clarify'] ), 'no words at all: which project?' );
same( 0, $ask( MORGAN, "x' OR 1=1 --" )['found'], 'and words are only words' );

section( 'Whose it is decides' );
$none = $ask( BLAKE, $code( $p1 ) );
same( 0, $none['found'], 'a colleague\'s Project is not found by its code' );
same( str_replace( $code( $p1 ), 'X', $none['message'] ), str_replace( 'PRJ-1999-0001', 'X', $ask( BLAKE, 'PRJ-1999-0001' )['message'] ), 'in the words of one that is not there' );
same( 0, $ask( BLAKE, 'casey exampleton' )['found'], 'nor by its name' );
same( 0, $ask( BLAKE, '', array( 'project_id' => $p1 ) )['found'], 'nor by its id' );
$r = $ask( SAM, 'oak street' );
same( 2, $r['found'], 'somebody working on both finds both' );
$r = $ask( SAM, 'casey exampleton' );
ok( 1 === $r['found'] && ! preg_match( '/\p{Sc}|nvoice/u', $r['message'] ), 'and is told nothing of what was billed', $r['message'] );
$GLOBALS['me'] = DEVICE;
ok( ! empty( $ask( DEVICE, $code( $p1 ) )['denied'] ), 'the shared device is refused' );
ok( ! empty( $ask( 0, $code( $p1 ) )['denied'] ), 'and nobody signed in' );
$GLOBALS['me'] = ALEX;
ok( ! empty( ZJOB_Chat_Bridge::project_lookup( array( 'query' => 'casey', 'user_id' => ALEX, 'is_kiosk' => true ) )['denied'] ), 'a call that says it is the shared device too' );

section( 'Privacy View' );
$r = $ask( VIEWER, $code( $p1 ) );
$s = json_encode( $r );
ok( 1 === ( $r['found'] ?? 0 ) && false !== strpos( $s, 'Customer-A' ) && false !== strpos( $s, 'Street-A' ), 'by its code, with pseudonyms', $r );
ok( false === strpos( $s, 'Casey' ) && false === strpos( $s, 'Oak' ), 'and no name and no street', $s );
same( 0, $ask( VIEWER, 'Casey Exampleton' )['found'], 'a name typed is never confirmed' );

finish();
