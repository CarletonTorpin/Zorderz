<?php
/**
 * Zorderz Surveys — what the CRM says, in the app's own words: how a lead stands, who a customer's contacts are, which
 * pipeline a follow-up belongs in, and whether somebody was surveyed or left out before the app knew them.
 *
 * Reading only, and everything here is about the shape of an answer: the requests are the survey manager's, under its
 * time budgets. A CRM that does not answer is never taken for one that says no.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Crm {

	/** How a lead stands, as the follow-up's row keeps it. */
	const OPEN      = 'Open';
	const WON       = 'Won';
	const LOST      = 'Lost';
	const CANCELLED = 'Cancelled';
	const DELETED   = 'Deleted';

	/** The numbers a CRM writes a lead's state in. Accounts differ: the short row and the long one both occur. */
	const NUMBERS = array( 0 => self::OPEN, 1 => self::WON, 2 => self::LOST, 3 => self::CANCELLED, 10 => self::WON, 11 => self::LOST, 12 => self::CANCELLED );

	/** States in which nobody is written to: a person ended the follow-up without a yes. Lower case, as rows are compared. */
	const NO_EMAIL = array( 'lost', 'cancelled', 'canceled', 'deleted' );

	/**
	 * How a lead stands: one of the five words above, or '' when the answer does not say. A lead that was deleted says so
	 * by its deletion time, whatever else is on it. Pure.
	 */
	public static function state_of( array $lead ): string {
		if ( ! empty( $lead['deletedTime'] ) ) {
			return self::DELETED;
		}
		$s = $lead['status'] ?? null;
		if ( is_array( $s ) ) {
			$s = isset( $s['id'] ) && is_numeric( $s['id'] ) ? $s['id'] : ( $s['name'] ?? null );
		}
		if ( is_numeric( $s ) ) {
			return self::NUMBERS[ (int) $s ] ?? '';
		}
		$words = array( 'open' => self::OPEN, 'won' => self::WON, 'lost' => self::LOST, 'cancelled' => self::CANCELLED, 'canceled' => self::CANCELLED, 'deleted' => self::DELETED );
		return is_string( $s ) ? ( $words[ strtolower( trim( $s ) ) ] ?? '' ) : '';
	}

	/** May a customer whose lead stands like this not be written to? Pure. */
	public static function holds_email( string $state ): bool {
		return in_array( strtolower( trim( $state ) ), self::NO_EMAIL, true );
	}

	/**
	 * Do the CRM's own words for a refusal say that there is no such lead any more? A refusal for any other reason, a
	 * server error, or no answer says nothing about the lead. Pure.
	 */
	public static function says_gone( int $code, string $words ): bool {
		return $code >= 200 && $code < 500 && ! in_array( $code, array( 401, 403, 408, 429 ), true )
			&& 1 === preg_match( '/\b(?:not found|does not exist|no such|no longer exists|has been deleted|was deleted)\b/i', $words );
	}

	/** The lead's own page in the CRM; '' for none. */
	public static function lead_url( int $id ): string {
		return $id > 0 ? (string) apply_filters( 'zdz_survey_crm_lead_url', 'https://app.nutshell.com/lead/' . $id, $id ) : '';
	}
}
