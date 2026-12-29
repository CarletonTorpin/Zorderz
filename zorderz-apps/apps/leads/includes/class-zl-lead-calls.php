<?php
/**
 * Zorderz Leads: a call, logged from a lead's card.
 *
 * One press says how the call went (Talked with them, Left a message, No answer, Wrong number), with an optional note and an optional
 * day to call back. The first two make the lead contacted; No answer leaves its status as it is; Wrong number
 * skips a lead nobody has reached yet. The call is one line in the lead's trail, through the one status routine
 * (ZL_Dashboard::apply_contact_status()), so the group's counts and the CRM follow from it.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Calls {

	/** How a call went: what is stored => what is said. */
	const OUTCOMES = array( 'talked' => 'Talked with them', 'left_message' => 'Left a message', 'no_answer' => 'No answer', 'wrong_number' => 'Wrong number' );

	/** The longest note a call may carry. */
	const NOTE_MAX = 300;

	/** A call-back day is at most this many days away. */
	const CALLBACK_DAYS = 365;

	/** @var int|null the clock, a Unix time (tests) */
	public static $now = null;

	public static function init(): void {
		add_action( 'wp_ajax_zl_log_call', array( __CLASS__, 'ajax_log_call' ) );
	}

	/** An outcome in words. */
	public static function label( string $outcome ): string {
		$words = array(
			'talked'       => __( 'Talked with them', 'zorderz' ),
			'left_message' => __( 'Left a message', 'zorderz' ),
			'no_answer'    => __( 'No answer', 'zorderz' ),
			'wrong_number' => __( 'Wrong number', 'zorderz' ),
		);
		return $words[ $outcome ] ?? __( 'Called', 'zorderz' );
	}

	/** Today in the business's time zone, as Y-m-d: a call-back day is a day there. */
	public static function today(): string {
		$now = null !== self::$now ? (int) self::$now : ( null !== ZL_Lead_Groups::$now ? (int) ZL_Lead_Groups::$now : time() );
		return ( new DateTimeImmutable( '@' . $now ) )->setTimezone( ZL_Lead_Groups::tz() )->format( 'Y-m-d' );
	}

	/** Pure. A Y-m-d as "Dec 9", in the business's order; '' when it is not a day. */
	public static function mon_d( string $ymd ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return ZL_Lead_Groups::say_time( new DateTimeImmutable( $ymd . ' 12:00:00', new DateTimeZone( 'UTC' ) ), 'M j' );
	}

	/** A call-back day: '' (none), or a Y-m-d from today to a year from today; null when it is neither. */
	public static function callback_date( string $v ): ?string {
		$v = trim( $v );
		if ( '' === $v ) {
			return '';
		}
		if ( '' === self::mon_d( $v ) ) {
			return null;
		}
		$today = self::today();
		$max   = gmdate( 'Y-m-d', strtotime( $today . ' 12:00:00 UTC' ) + self::CALLBACK_DAYS * DAY_IN_SECONDS );
		return ( $v >= $today && $v <= $max ) ? $v : null;
	}

	/** The call's line in the trail: "Called by Alex · Left a message · will try Friday · call back Dec 9". */
	public static function call_line( string $name, string $outcome, string $note, string $callback ): string {
		/* translators: %s: a person */
		$parts = array( sprintf( __( 'Called by %s', 'zorderz' ), $name ), self::label( $outcome ) );
		if ( '' !== $note ) {
			$parts[] = $note;
		}
		if ( '' !== $callback ) {
			/* translators: %s: a day, like "Dec 9" */
			$parts[] = sprintf( __( 'call back %s', 'zorderz' ), self::mon_d( $callback ) );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * What a call does to a lead's status: 'contacted', 'skipped', or '' to leave it as it is. A wrong number skips only a lead
	 * nobody has reached yet; one that was contacted stays contacted.
	 */
	public static function status_after( string $outcome, string $current ): string {
		if ( 'wrong_number' === $outcome ) {
			return 'pending' === $current ? 'skipped' : '';
		}
		return in_array( $outcome, ZL_Lead_Groups::REACHED, true ) ? 'contacted' : '';
	}

	/**
	 * zl_log_call: lead_id, outcome, note (NOTE_MAX characters), callback_on (Y-m-d; '' clears it).
	 */
	public static function ajax_log_call(): void {
		global $wpdb;
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( __( 'Not available to this account.', 'zorderz' ), 403 );
		}
		$uid  = (int) get_current_user_id();
		$lead = ZL_Dashboard::lead_to_work( $uid );   // answers the refusal itself: whose lead it is, and whether it is one to work

		$outcome = isset( $_POST['outcome'] ) && is_string( $_POST['outcome'] ) ? sanitize_key( wp_unslash( $_POST['outcome'] ) ) : '';
		if ( ! isset( self::OUTCOMES[ $outcome ] ) ) {
			wp_send_json_error( __( 'Pick how the call went: Talked with them, Left a message, No answer or Wrong number.', 'zorderz' ) );
		}
		$note = isset( $_POST['note'] ) && is_string( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		$note = trim( (string) preg_replace( '/\s+/u', ' ', $note ) );
		if ( mb_strlen( $note ) > self::NOTE_MAX ) {
			/* translators: %d: the longest note, in characters */
			wp_send_json_error( sprintf( __( 'Keep the note to %d characters.', 'zorderz' ), self::NOTE_MAX ) );
		}
		$day = self::callback_date( isset( $_POST['callback_on'] ) && is_string( $_POST['callback_on'] ) ? sanitize_text_field( wp_unslash( $_POST['callback_on'] ) ) : '' );
		if ( null === $day ) {
			wp_send_json_error( __( 'Pick a call-back day from today to a year from now.', 'zorderz' ) );
		}

		$id = (int) $lead['id'];
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET callback_on = NULLIF( %s, '' ) WHERE id = %d", $day, $id ) );
		$notes = '' !== $note ? $note : (string) ( $lead['contact_notes'] ?? '' );
		$res   = ZL_Dashboard::apply_contact_status( $id, self::status_after( $outcome, (string) $lead['contact_status'] ), $notes, 'phone', $uid,
			'called', self::call_line( ZL_Lead_Groups::name_of( $uid ), $outcome, $note, $day ), $lead, $outcome );
		if ( empty( $res['updated'] ) ) {
			wp_send_json_error( __( 'The call could not be logged. Try again.', 'zorderz' ) );
		}
		$now = $wpdb->get_row( $wpdb->prepare( "SELECT contact_status, callback_on FROM {$wpdb->prefix}zl_leads WHERE id = %d", $id ), ARRAY_A );
		wp_send_json_success( array(
			'logged'  => true,
			'outcome' => $outcome,
			'lead'    => array(
				'id'             => $id,
				'contact_status' => (string) ( $now['contact_status'] ?? '' ),
				'callback_on'    => (string) ( $now['callback_on'] ?? '' ),
			),
			'group'   => (string) $res['group'],
		) );
	}
}

ZL_Lead_Calls::init();
