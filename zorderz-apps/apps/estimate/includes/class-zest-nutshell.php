<?php
/**
 * ZEST_Nutshell — CRM helpers over the theme's shared ZDZ_Core_Nutshell client.
 *
 * The module holds no CRM credentials and pins no endpoint: the theme's Connections layer owns the account, key and host
 * discovery. This class says which lead is an estimate's and writes a note on one. Making a lead, once, and naming the
 * estimate on it is ZEST_Crm_Lead's; the CRM's own names (a pipeline, a stage, a field) come from the CRM mappings.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Nutshell {

	/** @var object|null tests: the CRM client to use (null asks the platform's) */
	public static $test_client = null;

	/** The shared CRM client, or null when not configured. */
	public static function client() {
		if ( is_object( self::$test_client ) ) {
			return self::$test_client;
		}
		if ( ! class_exists( 'ZDZ_Core_Nutshell' ) ) {
			return null;
		}
		$c = new ZDZ_Core_Nutshell();
		return $c->is_configured() ? $c : null;
	}

	public static function is_configured(): bool {
		return null !== self::client();
	}

	/** Is this a request of an account in Privacy View? Then nothing is written to the CRM, whoever asks for it. */
	private static function held(): bool {
		return class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside();
	}

	/**
	 * The CRM lead that is positively this estimate's, by the rule "Add measurements" uses
	 * (ZEST_Added_Measurements::lead_matches()): its id. 0 when there is no CRM, no lead or number on the estimate, or
	 * the lead does not name this estimate (nothing is ever written to a lead that is not shown to be this
	 * estimate's). -1 when nothing is known either way just now: the lead could not be read, or it is still on its way
	 * (ZEST_Desk_Lead::on_its_way()). Whoever has something to say on it then tries again later.
	 */
	public static function estimate_lead_id( array $row ): int {
		$lead_id = (int) preg_replace( '/\D/', '', (string) ( $row['crm_lead_id'] ?? '' ) );
		$number  = ltrim( (string) ( $row['billing_doc_num'] ?? '' ), '#' );
		$client  = '' !== $number && class_exists( 'ZEST_Added_Measurements' ) ? self::client() : null;
		if ( ! $client || ! method_exists( $client, 'read_lead' ) ) {
			return 0;
		}
		if ( $lead_id <= 0 ) {
			return class_exists( 'ZEST_Desk_Lead' ) && ZEST_Desk_Lead::on_its_way( (int) ( $row['id'] ?? 0 ) ) ? -1 : 0;
		}
		try {
			$lead = $client->read_lead( $lead_id );
		} catch ( \Throwable $e ) {
			return -1;
		}
		if ( ! is_array( $lead ) || ! $lead ) {
			return -1;
		}
		$match = ZEST_Added_Measurements::lead_matches( $lead, $number, (string) ( $row['crm_contact_id'] ?? '' ), ZEST_Added_Measurements::estimate_fields() );
		return empty( $match['ok'] ) ? 0 : $lead_id;
	}

	/**
	 * One note on a lead. Gate codes are cut from the words and the platform's outbound cleaner runs over them
	 * first. False when the CRM did not take it (the caller keeps the words and tries again).
	 */
	public static function add_lead_note( int $lead_id, string $text ): bool {
		$client = self::client();
		if ( ! $client || $lead_id <= 0 || '' === trim( $text ) || ! method_exists( $client, 'add_note' ) || self::held() ) {
			return false;
		}
		$text = class_exists( 'ZEST_Sealed' ) ? ZEST_Sealed::cut( $text ) : $text;
		$text = ( class_exists( 'ZDZ_Answer_Authority' ) && method_exists( 'ZDZ_Answer_Authority', 'sanitize_outbound' ) ) ? (string) ZDZ_Answer_Authority::sanitize_outbound( $text ) : $text;
		try {
			$res = $client->add_note( array( 'entity' => array( 'entityType' => 'Leads', 'id' => $lead_id ), 'note' => $text ) );
		} catch ( \Throwable $e ) {
			return false;
		}
		return null !== $res && false !== $res;
	}
}
