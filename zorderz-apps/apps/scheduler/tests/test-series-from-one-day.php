<?php
/**
 * Schedule: a repeating appointment changed from ONE of its days, on the Schedule's own tables.
 *
 *   - "Every one": a new title leaves the days alone; a new time moves the whole series by as much, and the days before the
 *     one the form was opened on stay on the calendar;
 *   - a day that was moved once can be moved again and cancelled, and says which series it is a day of;
 *   - "This and all following": the new length and the new weekday go along, and a series that ends keeps its end.
 *
 * Run: php zorderz-apps/apps/scheduler/tests/test-series-from-one-day.php
 *
 * @package Zorderz\Scheduler
 */

require dirname( __DIR__, 2 ) . '/jobs/tests/projects-kit.php';
$GLOBALS['tz'] = 'America/Chicago';

/** A weekly talk, Wednesdays 7:00 to 7:30, from 28 October 2026 on: over the end of summer time (1 November). */
$make = static function ( string $rule = 'FREQ=WEEKLY;BYDAY=WE' ): int {
	$r = ZSCH_Appointments::create( ALEX, array( 'title' => 'Weekly talk', 'start_local' => '2026-10-28 07:00:00', 'end_local' => '2026-10-28 07:30:00', 'time_zone' => 'America/Chicago', 'calendar_scope' => 'shared', 'rrule' => $rule ) );
	return (int) ( $r['id'] ?? 0 );
};
/** What stands on Alex's calendar: "2026-10-28 07:00-07:30 Weekly talk", each day once. */
$days = static function ( string $to = '2026-12-01' ): array {
	$out = array();
	foreach ( ZSCH_Appointments::query( ALEX, '2026-10-01 00:00:00', $to . ' 00:00:00', array( 'scope' => 'all' ) ) as $r ) {
		$at    = static function ( $iso ) { return ( new DateTimeImmutable( $iso ) )->setTimezone( new DateTimeZone( 'America/Chicago' ) ); };
		$out[] = $at( $r['start_utc'] )->format( 'm-d H:i' ) . '-' . $at( $r['end_utc'] )->format( 'H:i' ) . ( 'Weekly talk' === $r['title'] ? '' : ' ' . $r['title'] );
	}
	sort( $out );
	return $out;
};
$of = static function ( string $day ): array {
	foreach ( ZSCH_Appointments::query( ALEX, '2026-10-01 00:00:00', '2027-02-01 00:00:00', array( 'scope' => 'all' ) ) as $r ) {
		if ( 0 === strpos( $r['recurrence_id'], $day ) ) {
			return $r;
		}
	}
	return array();
};
$clear = static function () use ( $wpdb ): void {
	$wpdb->query( 'DELETE FROM wp_zsch_appointments' );
};

section( 'Every one, from a day in the middle' );
$id = $make();
ok( $id > 0, 'the series is there' );
$all = array( '10-28 07:00-07:30', '11-04 07:00-07:30', '11-11 07:00-07:30', '11-18 07:00-07:30', '11-25 07:00-07:30' );
same( $all, $days(), 'a Wednesday each week' );
$rid = $of( '2026-11-18' )['recurrence_id'];
ZSCH_Appointments::update( ALEX, $id, array( 'title' => 'Kitchen talk', 'recurrence_id' => $rid ) );
same( preg_replace( '/$/', ' Kitchen talk', $all ), $days(), 'a new title: every day of it, none lost' );
$r = ZSCH_Appointments::update( ALEX, $id, array( 'title' => 'Weekly talk', 'recurrence_id' => $rid, 'start_local' => '2026-11-18 08:15:00', 'end_local' => '2026-11-18 09:00:00', 'time_zone' => 'America/Chicago' ) );
ok( ! empty( $r['success'] ), 'a new time is taken', $r );
same( array( '10-28 08:15-09:00', '11-04 08:15-09:00', '11-11 08:15-09:00', '11-18 08:15-09:00', '11-25 08:15-09:00' ), $days(), 'the whole series goes to the new time, from its own first day' );
ZSCH_Appointments::update( ALEX, $id, array( 'recurrence_id' => '2026-11-18 08:15:00', 'start_local' => '2026-11-19 08:15:00', 'end_local' => '2026-11-19 09:00:00', 'time_zone' => 'America/Chicago', 'rrule' => 'FREQ=WEEKLY;BYDAY=TH' ) );
same( array( '10-29 08:15-09:00', '11-05 08:15-09:00', '11-12 08:15-09:00', '11-19 08:15-09:00', '11-26 08:15-09:00' ), $days(), 'and to another weekday' );
$r = ZSCH_Appointments::update( ALEX, $id, array( 'start_local' => '2026-11-05 07:00:00', 'end_local' => '2026-11-05 07:30:00', 'time_zone' => 'America/Chicago' ) );
same( array( '11-05 07:00-07:30', '11-12 07:00-07:30', '11-19 07:00-07:30', '11-26 07:00-07:30' ), $days(), 'without the day, the times are the series\' own' );

section( 'A day that was moved, moved again and cancelled' );
$clear();
$id  = $make();
$one = $of( '2026-11-11' );
same( $id, $one['series_id'], 'a day says which series it is of' );
ZSCH_Series_Write::move_instance( ALEX, $id, $one['recurrence_id'], array( 'start_local' => '2026-11-11 08:00:00', 'end_local' => '2026-11-11 08:30:00' ) );
$moved = $of( '2026-11-11' );
ok( $moved['id'] !== $id && $moved['is_override'], 'moved, it has a row of its own' );
same( $id, $moved['series_id'], 'and still says which series' );
$r = ZSCH_Series_Write::move_instance( ALEX, $moved['series_id'], $moved['recurrence_id'], array( 'start_local' => '2026-11-12 09:00:00', 'end_local' => '2026-11-12 10:00:00' ) );
ok( ! is_wp_error( $r ), 'moved again', $r );
same( array( '10-28 07:00-07:30', '11-04 07:00-07:30', '11-12 09:00-10:00', '11-18 07:00-07:30', '11-25 07:00-07:30' ), $days(), 'once on the calendar, where it is now' );
$r = ZSCH_Series_Write::cancel_instance( ALEX, $moved['series_id'], $moved['recurrence_id'] );
ok( ! is_wp_error( $r ), 'cancelled', $r );
same( array( '10-28 07:00-07:30', '11-04 07:00-07:30', '11-18 07:00-07:30', '11-25 07:00-07:30' ), $days(), 'and gone, the others where they were' );
$solo = (int) ZSCH_Appointments::create( ALEX, array( 'title' => 'Dentist', 'start_local' => '2026-11-20 09:00:00', 'end_local' => '2026-11-20 10:00:00', 'time_zone' => 'America/Chicago' ) )['id'];
same( 0, ZSCH_Appointments::shape_row( ZSCH_Appointments::get_raw( $solo ) )['series_id'], 'an ordinary appointment is of no series' );

section( 'This and all following' );
$clear();
$id = $make();
$r  = ZSCH_Series_Write::split_following( ALEX, $id, $of( '2026-11-11' )['recurrence_id'], array( 'start_local' => '2026-11-12 10:00:00', 'end_local' => '2026-11-12 11:30:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TH' ) );
ok( ! is_wp_error( $r ), 'split', $r );
same( array( '10-28 07:00-07:30', '11-04 07:00-07:30', '11-12 10:00-11:30', '11-19 10:00-11:30', '11-26 10:00-11:30' ), $days(), 'the new time, the new length and the new weekday, from there on' );
$clear();
$id = $make( 'FREQ=WEEKLY;BYDAY=WE;COUNT=4' );
ZSCH_Series_Write::split_following( ALEX, $id, $of( '2026-11-11' )['recurrence_id'], array( 'start_local' => '2026-11-12 07:00:00', 'end_local' => '2026-11-12 07:30:00', 'rrule' => 'FREQ=WEEKLY;BYDAY=TH;COUNT=4' ) );
same( array( '10-28 07:00-07:30', '11-04 07:00-07:30', '11-12 07:00-07:30', '11-19 07:00-07:30' ), $days( '2027-01-15' ), 'four times stay four times' );
$clear();
$id = $make();
$r  = ZSCH_Series_Write::split_following( ALEX, $id, $of( '2026-11-11' )['recurrence_id'], array( 'start_local' => '2026-11-11 10:00:00', 'end_local' => '2026-11-11 09:00:00' ) );
ok( is_wp_error( $r ) && 5 === count( $days() ), 'an end before the start is refused, and nothing is written' );

finish();
