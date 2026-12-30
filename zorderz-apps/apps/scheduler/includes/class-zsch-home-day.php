<?php
/**
 * ZSCH_Home_Day: what the Schedule says on the day at the top of the home screen (the theme's ZDZ_Home_Start): the person's
 * own appointments ahead. One a job is done on is said by Jobs, which knows the customer and can start it; the two have the
 * same key, and the day keeps the one that was said first. A day off, an all-day event and one that was cancelled are not a
 * visit.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Home_Day {

	const NEAR = 14;   // days it looks ahead first

	public static function init(): void {
		add_filter( 'zdz_home_day', array( __CLASS__, 'say' ), 30, 3 );
		add_filter( 'zdz_home_has_work', array( __CLASS__, 'has_work' ) );
	}

	/** Is there a visit on the calendar at all? */
	public static function has_work( $has = false ): bool {
		global $wpdb;
		return $has || (bool) $wpdb->get_var( 'SELECT id FROM ' . $wpdb->prefix . 'zsch_appointments' . ' LIMIT 1' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- a fixed table name of this app
	}

	/** Filter zdz_home_day. */
	public static function say( $day, $uid = 0, $now = 0 ) {
		$uid = (int) $uid;
		$now = (int) $now > 0 ? (int) $now : time();
		if ( ! is_array( $day ) || $uid <= 0 || ! class_exists( 'ZSCH_Appointments' ) || ! ZDZ_Plugin_API::get_instance()->user_can_access_app( $uid, ZSCH_APP_ID ) ) {
			return $day;
		}
		$until = static function ( int $t ) use ( $uid, $now ): array {
			return self::visits( ZSCH_Appointments::query( $uid, gmdate( 'Y-m-d H:i:s', $now ), gmdate( 'Y-m-d H:i:s', $t ), array( 'owner_id' => $uid ) ), $uid );
		};
		$near = $now + self::NEAR * 86400;
		$mine = $until( $near );
		if ( ! $mine ) {   // nothing soon: as far ahead as the business books, or to the first visit another app knows of
			$known = array_filter( array_map( 'intval', array_column( (array) ( $day['visits'] ?? array() ), 'at' ) ) );
			$far   = min( array_merge( array( $now + ZSCH_Visits::ahead_days() * 86400 ), $known ) );
			$mine  = $far > $near ? $until( $far ) : array();
		}
		$day['visits'] = array_merge( (array) ( $day['visits'] ?? array() ), $mine );
		return $day;
	}

	/** The rows of query() that are this person's visits. PURE. */
	public static function visits( array $rows, int $uid ): array {
		$out = array();
		foreach ( $rows as $r ) {
			$mine = (int) ( $r['owner_user_id'] ?? 0 ) === $uid || in_array( $uid, (array) ( $r['participant_ids'] ?? array() ), true );
			$at   = (int) strtotime( (string) ( $r['start_utc'] ?? '' ) );
			if ( ! $mine || $at <= 0 || ! empty( $r['is_all_day'] ) || ! empty( $r['busy_only'] ) || in_array( (string) ( $r['status'] ?? '' ), array( 'cancelled', 'canceled' ), true ) || 'free' === (string) ( $r['busy_status'] ?? '' ) ) {
				continue;
			}
			$out[] = array(
				'key'     => 'appt:' . (int) ( $r['id'] ?? 0 ) . ( ! empty( $r['is_instance'] ) ? ':' . (string) $r['recurrence_id'] : '' ),
				'at'      => $at,
				'end'     => max( $at, (int) strtotime( (string) ( $r['end_utc'] ?? '' ) ) ),
				'name'    => trim( (string) ( $r['title'] ?? '' ) ),
				'what'    => '',
				'address' => trim( (string) ( $r['location'] ?? '' ) ),
				'phone'   => '',
				'app'     => 'scheduler',
				'open'    => null,
			);
		}
		return $out;
	}
}
