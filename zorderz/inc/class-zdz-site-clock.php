<?php
/**
 * ZDZ_Site_Clock - a site whose time zone nobody has set.
 *
 * WordPress comes with no time zone: until somebody chooses one under Settings → General, every app goes by UTC. Hours,
 * visits, "today", and the quiet hours of notices are then hours away from the business's own day, and nothing says so.
 * So Home shows an administrator one card: what the site's clock says, what this device says, and a button that gives
 * the site the device's zone (assets/js/site-clock.js). It is gone as soon as a zone is set, here or anywhere else.
 * On a home that a business chose, nothing but the day stands above the apps: there the clock is one part of "Fill it all
 * in" (ZDZ_Setup), and the answer to "Who is this for?" may have set it already.
 *
 * The device's zone is only offered: nothing is changed before the press, and only while no zone is set. The answer "Just
 * me" is such a press too (ZDZ_Home_Start::rest_choice()). Any zone can be chosen later under Settings → Your business.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Site_Clock {

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/** Has nobody chosen a time zone? WordPress's own "UTC", once chosen, is a choice. */
	public static function unset_yet(): bool {
		if ( '' !== (string) get_option( 'timezone_string', '' ) || 0.0 !== (float) get_option( 'gmt_offset', 0 ) ) {
			return false;
		}
		$own = get_option( 'zdz_business_profile', array() );
		return '' === trim( (string) ( is_array( $own ) && is_array( $own['locale'] ?? null ) ? ( $own['locale']['timezone'] ?? '' ) : '' ) );
	}

	/** Whether this person's Home shows the card: somebody who may change WordPress's settings, on a page of their own. */
	public static function page_needs( int $uid ): bool {
		if ( $uid <= 0 || ! self::unset_yet() || ! user_can( $uid, 'manage_options' ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Kiosk_Demo' ) && ZDZ_Kiosk_Demo::is_active() ) {
			return false; // Demo Mode shows the app to visitors
		}
		if ( class_exists( 'ZDZ_Home_Start' ) && ( ZDZ_Home_Start::day_on() || ZDZ_Home_Start::asks( $uid ) ) ) {
			return false;
		}
		return ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) );
	}

	public static function for_js(): array {
		return array(
			'url'      => rest_url( ZDZ_REST_NS . '/site-clock' ),
			'settings' => admin_url( 'options-general.php#timezone_string' ),
			't'        => array(
				'title'    => __( 'Set your clock', 'zorderz' ),
				/* translators: 1: a time, "9:12 PM"; 2: a time; 3: a time zone, "America/New York". */
				'apart'    => __( 'This site goes by world time (UTC), where it is %1$s. This device says %2$s (%3$s). Hours, visits, and "today" follow the site\'s clock.', 'zorderz' ),
				/* translators: %s: a time zone, "Europe/London". */
				'together' => __( 'This site goes by world time (UTC), which has no summer time. This device says %s. Hours, visits, and "today" follow the site\'s clock.', 'zorderz' ),
				/* translators: %s: a time zone. */
				'use'      => __( 'Use %s', 'zorderz' ),
				'other'    => __( 'Choose another', 'zorderz' ),
				'keep'     => __( 'Keep UTC', 'zorderz' ),
				/* translators: %s: a time zone. */
				'done'     => __( 'Done. Every app goes by %s.', 'zorderz' ),
				'failed'   => __( 'That did not save. Set it in WordPress under Settings → General.', 'zorderz' ),
			),
		);
	}

	public static function routes(): void {
		register_rest_route( ZDZ_REST_NS, '/site-clock', array(
			'methods'             => 'POST',
			'permission_callback' => function () { return current_user_can( 'manage_options' ); },
			'callback'            => function ( $req ) {
				$r = self::set( (string) $req->get_param( 'zone' ) );
				return is_wp_error( $r ) ? $r : rest_ensure_response( array( 'success' => true, 'zone' => $r ) );
			},
			'args'                => array( 'zone' => array( 'type' => 'string', 'required' => true ) ),
		) );
	}

	/**
	 * Give the site its time zone, while it has none.
	 *
	 * @return string|WP_Error The zone every app goes by now.
	 */
	public static function set( string $zone ) {
		$zone = ZDZ_Business_Profile::known_timezone( $zone );
		if ( '' === $zone ) {
			return new WP_Error( 'zdz_clock_zone', __( 'That is not a time zone.', 'zorderz' ), array( 'status' => 400 ) );
		}
		if ( ! self::unset_yet() ) {
			return new WP_Error( 'zdz_clock_set', __( 'The time zone is set already. Change it in WordPress under Settings → General.', 'zorderz' ), array( 'status' => 409 ) );
		}
		ZDZ_Business_Profile::share_timezone( $zone );
		return $zone;
	}
}
