<?php
/**
 * Zorderz Surveys — the people left out of surveys, by a person, with the reason.
 *
 * Kept by address, so somebody who never had a follow-up can be left out too. Two kinds:
 *
 *   for good      no batch takes them and no review e-mail goes to them, however long ago it was said;
 *   for this job  the same, until the time between two surveys of one customer is over
 *                 (ZSV_Settings::resurvey_cooldown_days()). Then a later job may bring them back.
 *
 * A follow-up that was marked "excluded" before this list was kept has no entry here: it holds for good.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Exclusions {

	/**
	 * How an address stands: 'held' (left out), 'lapsed' (left out for a job, and that is over), 'none' (nobody said
	 * so), or null when the list could not be read, which is never taken for a no.
	 */
	public static function state( string $email ): ?string {
		$key = ZSV_Send_Once::address_key( $email );
		if ( '' === $key ) {
			return 'none';
		}
		global $wpdb;
		$t    = ZSV_DB::exclusions_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT permanent, created_at FROM {$t} WHERE email = %s", $key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		$since = wp_date( 'Y-m-d H:i:s', time() - ZSV_Settings::resurvey_cooldown_days() * DAY_IN_SECONDS );   // created_at is the site's time
		foreach ( $rows as $r ) {
			if ( ! empty( $r['permanent'] ) || (string) $r['created_at'] >= $since ) {
				return 'held';
			}
		}
		return $rows ? 'lapsed' : 'none';
	}

	/** The newest reason given for an address, or ''. */
	public static function reason( string $email ): string {
		global $wpdb;
		$t = ZSV_DB::exclusions_table();
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT reason FROM {$t} WHERE email = %s ORDER BY id DESC LIMIT 1", ZSV_Send_Once::address_key( $email ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
	}

	/** Keep one. True when it is on the list. */
	public static function add( string $email, string $name, string $reason, bool $permanent, int $lead_id, int $uid ): bool {
		$key = ZSV_Send_Once::address_key( $email );
		if ( '' === $key || '' === $reason ) {
			return false;
		}
		global $wpdb;
		return false !== $wpdb->insert(
			ZSV_DB::exclusions_table(),
			array(
				'email'         => $key,
				'customer_name' => function_exists( 'mb_substr' ) ? mb_substr( $name, 0, 255, 'UTF-8' ) : substr( $name, 0, 255 ),
				'reason'        => $reason,
				'permanent'     => $permanent ? 1 : 0,
				'lead_id'       => max( 0, $lead_id ),
				'user_id'       => max( 0, $uid ),
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%d', '%d', '%d', '%s' )
		);
	}

	/**
	 * Was this address marked "excluded" on a follow-up before the list was kept? Then it is out for good, and a later
	 * "for this job only" does not shorten that.
	 */
	public static function held_before( string $email ): bool {
		global $wpdb;
		$t = ZSV_DB::leads_table();
		return 'none' === self::state( $email )
			&& (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE email = %s AND operator_status = %s", ZSV_Send_Once::address_key( $email ), 'excluded' ) ) > 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
	}

	/**
	 * The one address the follow-ups know a customer of this name by; '' when there is none, or more than one: two people
	 * can share a name, and leaving out the wrong one helps nobody.
	 */
	public static function address_of( string $name ): string {
		$name = trim( (string) preg_replace( '/\s+/', ' ', $name ) );
		if ( '' === $name ) {
			return '';
		}
		global $wpdb;
		$t    = ZSV_DB::leads_table();
		$name = ZSV_Picks::plain_apostrophes( function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name ) );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT DISTINCT LOWER(email) AS email FROM {$t} WHERE REPLACE(LOWER(CONCAT(first_name, ' ', last_name)), %s, %s) = %s AND email <> '' LIMIT 2", "\u{2019}", "'", $name ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		return 1 === count( (array) $rows ) ? (string) $rows[0]['email'] : '';
	}
}
