<?php
/**
 * A look at the job before the sale, and the install: two visits, booked in the real Schedule and kept apart; and what
 * the week board is told of Projects.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-visits.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
if ( ! function_exists( 'remove_accents' ) ) {
	function remove_accents( $s ) { return strtr( (string) $s, array( 'ë' => 'e', 'á' => 'a', 'É' => 'E' ) ); }
}
foreach ( array( 'inference', 'capabilities' ) as $c ) {
	require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-' . $c . '.php';
}
require_once dirname( __DIR__ ) . '/includes/class-zjob-order-gate.php';

$monday = ( new DateTimeImmutable( 'next monday', wp_timezone() ) )->modify( '+7 days' );
$day    = static function ( int $n ) use ( $monday ): string {
	return $monday->modify( '+' . $n . ' days' )->format( 'Y-m-d' );
};
/** Book through the sheet, as a person does: the sheet's answer when it cannot, else the booking's. */
$book = static function ( int $who, string $pid, string $date, array $crew = array(), array $more = array() ): array {
	static $n = 0;
	$GLOBALS['me'] = $who;
	flush_all();
	$sheet = ZSCH_Booking::options( $who, 'project', $pid );
	if ( empty( $sheet['token'] ) ) {
		return $sheet;
	}
	return ZSCH_Booking::book( $who, $more + array( 'token' => $sheet['token'], 'date' => $date, 'start' => '10:00', 'end' => '12:00', 'crew' => $crew ? $crew : array( $who ), 'client_request_id' => 'request-' . ( ++$n ) ) );
};
$accept = static function ( int $eid, string $at = '' ) use ( $wpdb ): void {
	$wpdb->update( 'wp_zest_estimates', array( 'status' => 'accepted', 'accepted_at' => '' !== $at ? $at : gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $eid ) );
};
$link = array( 'Zjob_Appointment_Link', 'booked_for' );

section( 'Before the sale: a look at the job' );
list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '12 Sample St', array( 'doc_number' => '1001', 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
ok( Zdz_Ulid::is_valid( $A ), 'a Project\'s id is text, and stays text all the way' );
$r = $book( ALEX, $A, $day( 0 ) );
$V = (int) ( $r['appointment']['id'] ?? 0 );
ok( $V > 0 && 'visit' === $r['appointment']['kind'] && $A === $r['appointment']['project_id'], 'the sheet books a visit, and the calendar knows whose', $r );
same( array( $V, 0 ), array( $link( $A, 'visit' ), $link( $A, 'install' ) ), 'it is the Project\'s visit and not its install' );
$e = Zjob_Install_Date::for_project( $A, ALEX );
ok( null === $e['date'] && 'known' !== $e['state'], 'nothing that prints an install date has one', $e );
ok( ! isset( ZJOB_My_Next::read( time() )['links'][ $A ] ), 'and My next takes nothing from it' );
same( array( 'project_id' => $A, 'kind' => 'visit' ), Zjob_Appointment_Link::linked_project( $V ), 'asked the other way round, it says the same' );
$r = $book( ALEX, $A, $day( 1 ) );
ok( '' === ( $r['token'] ?? 'x' ) && $V === ( $r['booked']['appt_id'] ?? 0 ) && 'visit' === $r['kind'], 'pressed again, the sheet opens on that visit to move it', $r );
$c = Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $A, 'actor' => ALEX ) );
ok( 'already_booked' === $c['refused'] && $V === $c['appt_id'] && $day( 0 ) === $c['when'] && false !== strpos( $c['error'], '10 AM to 12 PM' ), 'the full calendar is told when it is, in one sentence', $c );

section( 'After the sale: the work itself' );
$accept( $eA );
$c = Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $A, 'actor' => ALEX ) );
ok( 'install' === ( $c['prefill']['kind'] ?? '' ) && ! isset( $c['refused'] ), 'the visit stands in nobody\'s way', $c );
on_step( $A, 'installer', SAM );
on_step( $A, 'installer2', ROBIN );
$GLOBALS['me'] = ALEX;
$s = ZSCH_Booking::options( ALEX, 'project', $A );
same( array( 'install', array( SAM, ROBIN ) ), array( $s['kind'], $s['crew_default'] ), 'the sheet starts with the installers confirmed on the Project' );
$r = $book( ALEX, $A, $day( 3 ), array( SAM, ROBIN ) );
$I = (int) ( $r['appointment']['id'] ?? 0 );
same( array( $V, $I ), array( $link( $A, 'visit' ), $link( $A, 'install' ) ), 'the install is the install, the visit stays the visit' );
$e = Zjob_Install_Date::for_project( $A, ALEX );
same( array( 'known', $day( 3 ), $I ), array( $e['state'], $e['date'], $e['appt_id'] ), 'and the install date is the install\'s' );
$c = ZJOB_Projects_Ajax::install_chip( $A, ALEX );
same( array( ZJOB_Visits::day_words( $day( 3 ) ) . ', 10 AM', 'scheduled', '' ), array( $c['line'], $c['status'], $c['time'] ), 'on its card the day is said in words, with the time' );
add_filter( 'zjob_install_date_paper_line', static function ( $l, $r ) { return 'on ' . $r['date']; }, 10, 2 );
same( array( 'on ' . $day( 3 ), '10:00' ), array( ZJOB_Projects_Ajax::install_chip( $A, ALEX )['line'], ZJOB_Projects_Ajax::install_chip( $A, ALEX )['time'] ), 'a business that words its dates itself keeps its words' );
remove_all_filters( 'zjob_install_date_paper_line' );
same( array( 'Fri Nov 27', 'Fri Nov 27, 9:30 AM', '', 'Fri Nov 27' ), array( ZJOB_Visits::day_time_words( '2026-11-27' ), ZJOB_Visits::day_time_words( '2026-11-27', '09:30' ), ZJOB_Visits::day_time_words( '2026-02-30', '09:30' ), ZJOB_Visits::day_time_words( '2026-11-27', '25:00' ) ), 'a day, a day with its time, and nothing made up' );
$m = ZJOB_Board::projects_of( array( $V, $I, 999, 0 ), ALEX );
same( array( 'visit', 'install' ), array( $m[ $V ]['kind'], $m[ $I ]['kind'] ), 'the board tells the two apart' );
same( array( 'project_id' => $A, 'code' => Zjob_Project::get( $A )['human_code'], 'street' => '12 Sample St', 'city' => 'Springfield', 'kind' => 'install' ), $m[ $I ], 'by its code, its street and its town, and nothing else' );
$line = ZJOB_Visits::line( ZJOB_Visits::of( $A, 'install' ) );
ok( false !== strpos( $line, '10 AM to 12 PM' ) && false !== strpos( $line, "\xC2\xB7 SE, RE" ), 'who goes is said in initials, the lead first', $line );

section( 'Moved, cancelled, deleted' );
ZSCH_Booking::move( ALEX, $I, array( 'date' => $day( 4 ), 'start' => '09:00', 'end' => '11:00', 'crew' => array( SAM, ROBIN ) ) );
same( $day( 4 ), Zjob_Install_Date::for_project( $A, ALEX )['date'], 'a visit moved in the calendar is moved here' );
ZSCH_Booking::cancel( ALEX, $V );
same( array( 0, $I ), array( $link( $A, 'visit' ), $link( $A, 'install' ) ), 'cancelling the visit takes only the visit away' );
$wpdb->update( 'wp_zsch_appointments', array( 'deleted_at' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $I ) ); // gone, and nobody told this app
flush_all();
$c = Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $A, 'actor' => ALEX ) );
ok( isset( $c['prefill'] ) && ! isset( $c['refused'] ), 'an install that is gone from the calendar stops nobody from booking a new one' );
$r  = $book( ALEX, $A, $day( 5 ), array( SAM ) );
$I2 = (int) ( $r['appointment']['id'] ?? 0 );
ok( $I2 > 0 && $I2 === $link( $A, 'install' ), 'and the new one takes its place' );
$was = $wpdb->fail;
$wpdb->fail = 'SELECT id, start_utc, end_utc, owner_user_id';
same( $I2, ZJOB_Visits::live_id( $A, 'install' ), 'a calendar that cannot be read counts as booked, so nothing is booked twice' );
$wpdb->fail = $was;

section( 'An appointment nobody marked, and one link each' );
list( $eB, $B ) = quote( ALEX, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1002' ) );
$GLOBALS['me'] = ALEX;
$plain = static function ( string $title ) use ( $day ): int {
	$r = ZSCH_Appointments::create( ALEX, array( 'title' => $title, 'start_local' => $day( 2 ) . ' 09:00:00', 'end_local' => $day( 2 ) . ' 10:00:00', 'time_zone' => wp_timezone_string(), 'calendar_scope' => 'shared' ) );
	return (int) $r['id'];
};
$P1 = $plain( 'Riley, have a look' );
$r  = Zjob_Appointment_Link::attach( $B, $P1, ALEX );
same( array( true, 'visit', $P1, 0 ), array( $r['ok'], $r['kind'], $link( $B, 'visit' ), $link( $B, 'install' ) ), 'linked to a quote, it is a look at the job' );
$accept( $eB );
$r = Zjob_Appointment_Link::attach( $B, $P1, ALEX );
same( array( true, 'install', 0, $P1 ), array( $r['ok'], $r['kind'], $link( $B, 'visit' ), $link( $B, 'install' ) ), 'linked again once sold, it is the install, and only that' );
$P2 = $plain( 'Riley again' );
$r  = Zjob_Appointment_Link::attach( $B, $P2, ALEX );
same( array( true, $P1, $P2, '' ), array( $r['ok'], $r['moved_from'] ?? 0, $link( $B, 'install' ), Zjob_Appointment_Link::project_for_appointment( $P1 ) ), 'another one takes its place, and the first is linked to nothing' );
same( 'owned_by_other', Zjob_Appointment_Link::attach( $A, $P2, ALEX )['error'], 'one that belongs to another Project is refused' );
list( $eC, $C ) = quote( ALEX, 'Quinn Exampleby', '5 Sample Ln' );
$P3 = $plain( 'Quinn, a look' );
Zjob_Appointment_Link::attach( $C, $P3, ALEX );
same( 'owned_by_other', Zjob_Appointment_Link::attach( $A, $P3, ALEX )['error'], 'also when that Project holds it as the other kind' );
same( 'forbidden_project', Zjob_Appointment_Link::attach( $C, $P3, JORDAN )['error'], 'and nobody links what is not theirs' );
Zjob_Appointment_Link::detach( $C, ALEX, 'visit' );
same( 0, $link( $C, 'visit' ), 'a visit is unlinked by its kind' );

section( 'What needs a day' );
$ago = static function ( int $days ): string {
	return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
};
list( $e1, $S1 ) = quote( ALEX, 'Sam Exampleson', '21 Sample St', array( 'created_at' => $ago( 30 ), 'items_json' => '[{"description":"Glass lamp","sub_description":"","quantity":1}]' ) );
list( $e2, $S2 ) = quote( JORDAN, 'Devin Exampleton', '22 Sample St', array( 'created_at' => $ago( 40 ) ) );
list( $e3, $S3 ) = quote( ALEX, 'Blake Exampleton', '23 Sample St', array( 'created_at' => $ago( 20 ) ) );   // only quoted
list( $e4, $S4 ) = quote( ALEX, 'Robin Exampleton', '24 Sample St', array( 'created_at' => $ago( 400 ) ) );  // long ago
list( $e5, $S5 ) = quote( ALEX, 'Jordan Exampleton', '25 Sample St', array( 'created_at' => $ago( 20 ) ) );  // has a job
list( $e6, $S6 ) = quote( ALEX, 'Alex Exampleton', '26 Sample St', array( 'created_at' => $ago( 20 ) ) );    // has its receipt
list( $e7, $S7 ) = quote( ALEX, 'Morgan Exampleton', '27 Sample St', array( 'created_at' => $ago( 20 ) ) );  // a job, called off
foreach ( array( $e1 => 10, $e2 => 15, $e4 => 390, $e5 => 5, $e6 => 5, $e7 => 3 ) as $e => $d ) {
	$accept( $e, $ago( $d ) );
}
job( $e5, ALEX, SAM, 'Jordan Exampleton', '25 Sample St, Springfield, NY 10001' );
job( $e7, ALEX, SAM, 'Morgan Exampleton', '27 Sample St, Springfield, NY 10001', array( 'status' => 'cancelled' ) );
Zdz_Flow_Refs::put( $S6, 'receipt', 'document', '111' );
$need = static function ( int $who ) {
	flush_all();
	$GLOBALS['me'] = $who;
	return ZJOB_Board::needs_day( $who );
};
same( array( $S2, $S1, $S7 ), array_column( $need( MORGAN ), 'project_id' ), 'sold with no visit, oldest sold first: not a quote, not what has a day, a job or a receipt, not what was sold long ago' );
$GLOBALS['meta'][ ALEX ]['zdz_data_permissions'] = array( 'view_team_projects' => 'deny' ); // sees their own only
same( array( $S1, $S7 ), array_column( $need( ALEX ), 'project_id' ), 'each person: the ones they may open' );
same( array( $S7 ), array_column( $need( SAM ), 'project_id' ), 'somebody who was on a job of one: that one' );
same( array(), $need( BLAKE ), 'somebody none of them is for: none' );
same( array(), $need( DEVICE ), 'and the shared device is told of none' );
$agreed = array( $e1 => 'signed', $e7 => 'cancelled' );
add_filter( 'zdz_register_capabilities', static function ( $c ) use ( &$agreed ) {
	$c['agreements.status_for'] = array( 'verb' => 'agreements.status_for', 'provider' => 'agreements', 'app' => 'agreements', 'tier' => 'viewer', 'needs_app' => false, 'side_effect' => false, 'callback' => static function ( $a ) use ( &$agreed ) {
		return array( 'success' => true, 'ok' => true, 'state' => $agreed[ $a['estimate_id'] ] ?? 'none', 'ok_to_order' => false );
	} );
	return $c;
} );
ZDZ_Capabilities::flush();
ZJOB_Order_Gate::forget();
same( array( $S1 ), array_column( $need( ALEX ), 'project_id' ), 'work whose agreement the customer cancelled needs no day; a signed one does' );
$agreed = array();
ZJOB_Order_Gate::forget();
same( array( $S1 ), array_column( $need( ALEX ), 'project_id' ), 'and is not asked about again with each look at the board' );
ZJOB_Order_Gate::for_project( Zjob_Project::get( $S7 ), Zjob_Project::jobs_for( $S7 ) );
same( array( $S1, $S7 ), array_column( $need( ALEX ), 'project_id' ), 'somebody who opens it finds that the agreement is no longer cancelled' );
$row = $need( ALEX )[0];
same( array( 'project_id', 'code', 'street', 'city', 'kind_label', 'sold_on', 'stage', 'hint' ), array_keys( $row ), 'each says what a person writes on a calendar' );
same( array( '21 Sample St', 'Springfield', ( new DateTimeImmutable( $ago( 10 ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' ), 'install', null ), array( $row['street'], $row['city'], $row['sold_on'], $row['stage'], $row['hint'] ), 'where, since when' );
ok( false === strpos( json_encode( $need( MORGAN ) ), 'Example' ), 'and never a customer\'s name' );
add_filter( 'zjob_board_sold_days', static function () { return 500; } );
ok( in_array( $S4, array_column( $need( ALEX ), 'project_id' ), true ), 'how far back it looks is the business\'s own' );
remove_all_filters( 'zjob_board_sold_days' );
$r = $book( ALEX, $S1, $day( 8 ), array( SAM ) );
same( array( $S7 ), array_column( $need( ALEX ), 'project_id' ), 'booked, it leaves the list' );
ZSCH_Booking::cancel( ALEX, (int) $r['appointment']['id'] );
same( array( $S1, $S7 ), array_column( $need( ALEX ), 'project_id' ), 'cancelled, it is back' );
$wpdb->fail = 'AS sold_at';
same( array(), $need( ALEX ), 'what cannot be read is not guessed at' );
$wpdb->fail = 'actor_id FROM';
same( array(), $need( ALEX ), 'and with nobody to say who may open which, there is no list' );
$wpdb->fail = '';
$GLOBALS['options']['zjob_project_types'] = array( 'lamps' => 'Lamps', 'repairs' => 'Repairs' );
ZJOB_Project_Types::flush_memo();
add_filter( 'zjob_board_kind_words', static function ( $w, $pid ) use ( $S1 ) { return $pid === $S1 ? array( 'Lamps' ) : $w; }, 10, 2 );
same( 'Lamps', $need( ALEX )[0]['kind_label'], 'what was sold is said in the business\'s own words' );

section( 'The board itself, with this app\'s answers' );
$GLOBALS['me'] = MORGAN;
flush_all();
$b = ZSCH_Booking::board( MORGAN, $day( 0 ), 7 );
same( array( $S2, $S1, $S7 ), array_column( $b['needs_day'], 'project_id' ), 'the list is on it' );
$mine = array_values( array_filter( $b['visits'], static function ( $v ) use ( $A ) { return $A === $v['project_id']; } ) );
ok( 1 === count( $mine ) && 'install' === $mine[0]['kind'] && '12 Sample St, Springfield' === $mine[0]['title'], 'the week\'s visits are named by their street and town', $mine );
ok( false === strpos( json_encode( array( $b['needs_day'], $mine ) ), 'Exampleton' ), 'no customer anywhere on it' );
$GLOBALS['me'] = DEVICE;
flush_all();
$b = ZSCH_Booking::board( DEVICE, $day( 0 ), 7 );
ok( array() === $b['needs_day'] && ! array_filter( array_column( $b['visits'], 'project_id' ) ), 'the shared device sees no work list and no Project' );

section( 'Is it booked already?' );
$booked = static function ( $ns, $ref, int $who, string $kind = '' ) {
	flush_all();
	return apply_filters( 'zsch_booked_for_origin', 7, $ns, $ref, $who, $kind );
};
same( array( $I2, 7, 7, 7, 7, 7 ), array( $booked( 'project', $A, ALEX, 'install' ), $booked( 'project', $A, ALEX, 'visit' ), $booked( 'project', $A, BLAKE ), $booked( 'repair', $A, ALEX ), $booked( 'project', "$A' OR 1", ALEX ), $booked( 'project', $A, DEVICE ) ),
	'the visit of that kind; else what was handed in: not booked, not theirs, not a Project, no id, the shared device' );

section( 'Which job?' );
$find = static function ( int $who, string $q ): array {
	flush_all();
	$GLOBALS['me'] = $who;
	return array_column( ZSCH_Booking::find_projects( $who, $q )['results'], 'appointment_id', 'id' );
};
same( array( $A => $I2 ), $find( ALEX, 'exampleton' ) === array() ? array() : array_intersect_key( $find( ALEX, 'casey' ), array( $A => 1 ) ), 'by the customer, with the install it has' );
same( array( $S2 ), array_keys( $find( JORDAN, '22 sample' ) ), 'by the street' );
$wpdb->update( 'wp_zdz_work_items', array( 'human_code' => 'PRJ-1001' ), array( 'id' => $C ) );
same( array( $C ), array_keys( $find( ALEX, 'prj-1001' ) ), 'by its code' );
same( array(), $find( JORDAN, 'casey' ), 'only what they may book for' );
list( , $accents ) = quote( ALEX, 'Zoë Exámple', '30 Élan St' );
same( array( $accents ), array_keys( $find( ALEX, 'zoe example' ) ), 'a name with accents by its plain letters, before the address index has it' );
same( array( $accents ), array_keys( $find( ALEX, '30 ÉLAN' ) ), 'and in capitals' );
ZJOB_Project_Locate::refresh( $C );
same( array( $C ), array_keys( $find( ALEX, 'quinn' ) ), 'listed in the address index or not' );

section( 'The day the paperwork names' );
$named = static function ( string $num, array $says ): void {
	$ref = 'estimate_no:' . $num;
	$GLOBALS['options'][ 'zdz_infer_' . md5( $ref ) ]      = $says + array( 'time' => '', 'assignee_user_id' => 0, 'basis' => '', 'source' => 'estimate', 'authority' => 'inferred' );
	$GLOBALS['options'][ Zdz_Inference::INDEX_OPTION ][ $ref ] = 'zdz_infer_' . md5( $ref );
};
$wpdb->update( 'wp_zest_estimates', array( 'billing_doc_num' => '0001003' ), array( 'id' => $e1 ) );
$named( '1003', array( 'date' => $day( 9 ), 'time' => '9:30', 'assignee_user_id' => SAM, 'basis' => 'Est #1003 Casey Exampleton, gate 0000' ) );
$row = $need( ALEX )[0];
same( array( 'date' => $day( 9 ), 'time' => '09:30', 'assignee_user_id' => SAM, 'basis' => 'estimate 1003' ), $row['hint'], 'the board suggests it, and says from which paper and nothing more' );
$GLOBALS['me'] = ALEX;
$s = ZSCH_Booking::options( ALEX, 'project', $S1 );
same( array( $day( 9 ), '09:30', '11:30', SAM, 'estimate 1003' ), array( $s['hint']['date'], $s['hint']['start'], $s['hint']['end'], $s['hint']['assignee_user_id'], $s['hint']['basis'] ), 'and the sheet starts there' );
$named( '1003', array( 'date' => $day( 9 ), 'basis' => 'whatever somebody typed' ) );
$s = ZSCH_Booking::options( ALEX, 'project', $S1 );
same( array( ZSCH_Visits::hhmm( ZSCH_Visits::times()['usual'] ), 'the paperwork' ), array( $s['hint']['start'], $s['hint']['basis'] ), 'with no time named: when the business usually opens' );
$named( '1003', array( 'date' => '2026-01-05', 'basis' => 'Est #1003' ) );
$c = Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $S1, 'actor' => ALEX ) );
ok( ! isset( $c['prefill']['start_local'] ) && false !== strpos( json_encode( $c['facts'] ), 'passed' ) && null === $need( ALEX )[0]['hint'], 'a day that has passed is said, never filled in and never suggested', $c['facts'] );
$named( '1003', array( 'date' => '2026-02-31' ) );
same( null, ZJOB_Visits::suggested( $S1 ), 'and a day that does not exist is no day' );
$wpdb->update( 'wp_zest_estimates', array( 'converted_invoice_id' => 77 ), array( 'id' => $e1 ) );
$named( '1003', array( 'date' => $day( 9 ), 'basis' => 'Est #1003' ) );
$ref = 'own_invoice:77';
$GLOBALS['options'][ 'zdz_infer_' . md5( $ref ) ]          = array( 'date' => $day( 12 ), 'time' => '', 'assignee_user_id' => 0, 'basis' => 'Inv #111', 'source' => 'own_invoice' );
$GLOBALS['options'][ Zdz_Inference::INDEX_OPTION ][ $ref ] = 'zdz_infer_' . md5( $ref );
$two = ZJOB_Visits::suggested_many( array( $S1, $S2, $A ) );
same( array( $S1 => array( $day( 12 ), 'invoice 111' ) ), array_map( static function ( $s ) { return array( $s['date'], $s['basis'] ); }, $two ), 'the invoice, being newer, wins; a Project whose paper names nothing is not in the answer' );
$wpdb->update( 'wp_zest_estimates', array( 'converted_invoice_id' => 0 ), array( 'id' => $e1 ) );
$wpdb->update( 'wp_zest_estimates', array( 'billing_doc_num' => '1004' ), array( 'id' => $e3 ) );
$named( '1004', array( 'date' => $day( 9 ) ) );
$s = ZSCH_Booking::options( ALEX, 'project', $S3 );
same( array( 'visit', null ), array( $s['kind'], $s['hint'] ), 'the day of the work is not suggested for a look at the job' );

section( 'Booked first, handed out after' );
list( $eJ, $J ) = quote( ALEX, 'Pat Sample', '40 Sample St', array( 'doc_number' => '1009' ) );
$accept( $eJ );
$r    = $book( ALEX, $J, $day( 3 ), array( SAM, ROBIN ) );
$appt = (int) $r['appointment']['id'];
$job  = static function ( int $who ) use ( $eJ ): array {
	return (array) ZJOB_Jobs::get( ZJOB_Jobs::create( array( 'component' => 'service', 'customer_name' => 'Pat Sample', 'assigned_user_id' => $who, 'estimate_id' => $eJ ), ALEX ) );
};
$raw = ZSCH_Appointments::get_raw( $appt );
$a   = $job( SAM );
$b   = $job( ROBIN );
same( array( $appt, $raw['start_utc'], $raw['end_utc'], $raw['time_zone'] ), array( (int) $a['scheduled_appt_id'], $a['scheduled_start_utc'], $a['scheduled_end_utc'], $a['scheduled_tz'] ), 'the job of somebody on that visit is on it, not "Not scheduled"' );
same( $appt, (int) $b['scheduled_appt_id'], 'the helper\'s too' );
same( 0, (int) $job( JORDAN )['scheduled_appt_id'], 'somebody who does not go has no time yet' );
ZSCH_Booking::move( ALEX, $appt, array( 'date' => $day( 4 ), 'start' => '13:00', 'end' => '15:00', 'crew' => array( SAM, ROBIN ) ) );
Zjob_Install_Date::on_appointment_changed( $appt );
same( ZSCH_Appointments::get_raw( $appt )['start_utc'], ZJOB_Jobs::get( (int) $a['id'] )['scheduled_start_utc'], 'it moves with the visit' );
$wpdb->update( 'wp_zsch_appointments', array( 'body' => 'Bring the long ladder' ), array( 'id' => $appt ) );
$r = ZJOB_Jobs::set_schedule( (int) $a['id'], $day( 5 ) . ' 09:00', 90, ALEX );
$raw = ZSCH_Appointments::get_raw( $appt );
ok( $r['ok'] && 'Bring the long ladder' === $raw['body'] && false !== strpos( $raw['title'], '40 Sample St' ), 'a new time given in Jobs leaves the visit\'s title and its note to the crew', array( $r, $raw['title'], $raw['body'] ) );
ok( ZJOB_Jobs::clear_schedule( (int) $a['id'], ALEX )['ok'] && ZSCH_Appointments::get_raw( $appt ) && empty( ZSCH_Appointments::get_raw( $appt )['deleted_at'] ), 'one job taken off it: the visit stays for the other' );
same( array( 0, $appt ), array( (int) ZJOB_Jobs::get( (int) $a['id'] )['scheduled_appt_id'], (int) ZJOB_Jobs::get( (int) $b['id'] )['scheduled_appt_id'] ), 'which is still on it' );
$wpdb->update( 'wp_zsch_appointments', array( 'start_utc' => '2026-01-05 15:00:00', 'end_utc' => '2026-01-05 17:00:00' ), array( 'id' => $appt ) );
same( 0, (int) $job( SAM )['scheduled_appt_id'], 'a visit that is over gives no time to new work' );

section( 'What a calendar entry carries' );
$GLOBALS['me'] = ALEX;
$row = array( 'id' => 5, 'component' => 'service', 'customer_name' => 'Casey Exampleton', 'customer_phone' => '555-0100', 'customer_address' => '25 Sample St', 'assigned_user_id' => SAM, 'access_notes' => 'side door' );
$r   = ZJOB_Scheduler::schedule_job( $row, $day( 6 ) . ' 09:00', 60, ALEX );
$raw = ZSCH_Appointments::get_raw( $r['appt_id'] );
ok( $r['ok'] && false === strpos( $raw['body'], '555-0100' ) && false === strpos( $raw['body'], 'Phone' ) && false !== strpos( $raw['body'], 'side door' ), 'a job put on the calendar leaves the customer\'s phone number on the job', $raw['body'] ?? '' );

section( 'A page of cards says the same day as each Project by itself' );
foreach ( array( ALEX, SAM, MORGAN, BLAKE ) as $who ) {
	$GLOBALS['me'] = $who;
	flush_all();
	$some  = array_column( Zjob_Project::list_for( MORGAN, array( 'limit' => 50 ) ), 'id' );
	$many  = Zjob_Install_Date::for_projects( Zjob_Project::brief( $some, Zjob_Install_Date::ROW_COLS ), $who );
	$alone = array();
	foreach ( $some as $pid ) {
		$alone[ $pid ] = Zjob_Install_Date::for_project( $pid, $who );
	}
	$plain = static function ( array $all ): array {   // when each was worked out may be a second apart
		return array_map( static function ( $a ) { return array_diff_key( (array) $a, array( 'cached_at' => 1 ) ); }, $all );
	};
	same( $plain( $alone ), $plain( $many ), 'for person ' . $who );
}
finish();
