<?php
/**
 * ZIB_Settings — option-backed config for per-user M365 mail connect (Zorderz Inbox).
 *
 * The delegated app's client secret is the one sensitive value. It has an option of its own, not autoloaded, is read
 * only on the server by ZIB_Graph, and is never given to a script or returned by REST; the settings screen says only
 * whether one is stored (as ZSCH_Settings does for `zsch_ms_delegated_secret`).
 *
 * One Microsoft tenant: only mailboxes of the tenant in the settings can finish the sign-in.
 *
 * `zib_enabled` is 'no' until an administrator turns it on: until then no route, card, REST call, or cron job does
 * anything, and nothing reads a mailbox until a person connects one.
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Settings {

	const OPT_CONFIG  = 'zib_config';           // tenant_id, client_id
	const OPT_SECRET  = 'zib_ms_secret';        // delegated-app client secret (isolated, non-autoload)
	const OPT_FLAG    = 'zib_enabled';          // 'yes' | 'no' (default no) — connect feature
	const OPT_INGEST  = 'zib_ingest_enabled';   // 'yes' | 'no' (default no) — whether connected mailboxes are indexed
	const OPT_ENRICH  = 'zib_enrich_enabled';   // 'yes' | 'no' (default no) — whether messages are enriched
	const OPT_DOMAINS = 'zib_internal_domains'; // comma/space list; empty: the Business Profile's domain
	const OPT_WRITE   = 'zib_write_enabled';    // 'yes' | 'no' (default no) — allow human-confirmed send + triage
	const OPT_MONTHS  = 'zib_history_months';   // months of mail read when a mailbox is connected; unset: 12

	const MOST_MONTHS = 120;
	const PACK_MONTHS = 'email.history_months';

	/**
	 * Config array (secret excluded).
	 *
	 * @return array{tenant_id:string,client_id:string}
	 */
	public static function config(): array {
		$cfg = get_option( self::OPT_CONFIG, array() );
		if ( ! is_array( $cfg ) ) {
			$cfg = array();
		}
		return wp_parse_args( $cfg, array(
			'tenant_id' => '',
			'client_id' => '',
		) );
	}

	/**
	 * Save config (merges known keys only; never touches the secret here).
	 *
	 * @param array $patch
	 */
	public static function update_config( array $patch ): void {
		$cfg = self::config();
		foreach ( array( 'tenant_id', 'client_id' ) as $k ) {
			if ( array_key_exists( $k, $patch ) ) {
				$cfg[ $k ] = sanitize_text_field( (string) $patch[ $k ] );
			}
		}
		update_option( self::OPT_CONFIG, $cfg );
	}

	/** Store the client secret. Non-autoloaded; '' deletes it. */
	public static function set_secret( string $secret ): void {
		if ( '' === $secret ) {
			delete_option( self::OPT_SECRET );
			return;
		}
		update_option( self::OPT_SECRET, $secret, false );
	}

	/** Read the client secret. Server-side callers only (ZIB_Graph). */
	public static function secret(): string {
		return (string) get_option( self::OPT_SECRET, '' );
	}

	/** Is a client secret on file? (For the admin "configured?" indicator.) */
	public static function has_secret(): bool {
		return '' !== self::secret();
	}

	/** The Azure tenant id (single-tenant authority). */
	public static function tenant_id(): string {
		return (string) self::config()['tenant_id'];
	}

	/** The delegated-app client id. */
	public static function client_id(): string {
		return (string) self::config()['client_id'];
	}

	/**
	 * The business's own mail domains (its "internal" side): those in the settings, else the Business Profile's
	 * `email.primary_domain`, else its `domains.app`. Empty when none of them is set.
	 *
	 * @return string[] lowercase bare domains
	 */
	public static function internal_domains(): array {
		$raw = (string) get_option( self::OPT_DOMAINS, '' );
		$out = array();
		foreach ( preg_split( '/[\s,]+/', strtolower( $raw ) ) as $d ) {
			$d = trim( $d );
			if ( '' !== $d ) {
				$out[] = $d;
			}
		}
		if ( ! empty( $out ) ) {
			return $out;
		}
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$domain = (string) ZDZ_Business_Profile::get( 'email.primary_domain' );
			if ( '' === $domain ) {
				$domain = (string) ZDZ_Business_Profile::get( 'domains.app' );
			}
			$domain = strtolower( trim( $domain ) );
			if ( '' !== $domain ) {
				return array( $domain );
			}
		}
		return array();
	}

	public static function set_internal_domains( string $csv ): void {
		update_option( self::OPT_DOMAINS, sanitize_text_field( $csv ) );
	}

	/**
	 * Feature master switch: flag ON *and* fully configured. Default OFF.
	 * Mirrors ZSCH_OAuth::feature_enabled()'s "flag AND provider configured".
	 */
	public static function feature_enabled(): bool {
		if ( 'yes' !== get_option( self::OPT_FLAG, 'no' ) ) {
			return false;
		}
		$cfg = self::config();
		return '' !== $cfg['tenant_id'] && '' !== $cfg['client_id'] && self::has_secret();
	}

	/**
	 * May users send (compose / reply / forward) and triage (mark read, move) from the
	 * in-app client? Off by default. When on, connecting a mailbox also asks Microsoft for
	 * Mail.Send and Mail.ReadWrite; every send is still a human confirming the composer
	 * (INV-SEND), never an automatic one.
	 */
	public static function write_enabled(): bool {
		return self::feature_enabled() && 'yes' === get_option( self::OPT_WRITE, 'no' );
	}

	/** Whether connected mailboxes are read and indexed. Off by default, so a site can be set up before any mail is touched. */
	public static function ingest_enabled(): bool {
		return self::feature_enabled() && 'yes' === get_option( self::OPT_INGEST, 'no' );
	}

	/**
	 * Whether messages are enriched (ZIB_Enrich). Off by default: nothing is derived or stored until an administrator
	 * turns it on. Separate from ingest_enabled(), so mail already indexed can be enriched while indexing is paused.
	 */
	public static function enrich_enabled(): bool {
		return self::feature_enabled() && 'yes' === get_option( self::OPT_ENRICH, 'no' );
	}

	/** How many months back a newly connected mailbox is indexed, 1 to 120: the settings page, 12 to begin with; then the filter `zib_history_months`. */
	public static function history_months(): int {
		return max( 1, min( self::MOST_MONTHS, (int) apply_filters( 'zib_history_months', self::months_or_none( get_option( self::OPT_MONTHS, 0 ) ) ?: 12 ) ) );
	}

	/** A number of months somebody gave, or 0 when it is none. */
	public static function months_or_none( $v ): int {
		$n = is_int( $v ) || ( is_string( $v ) && ctype_digit( trim( $v ) ) ) ? (int) $v : 0;
		return $n >= 1 && $n <= self::MOST_MONTHS ? $n : 0;
	}

	/** On `zdz_identity_pack_consumers`: rules.yml `email.history_months`. */
	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['inbox-email'] = ZDZ_Identity_Pack::option_consumer( __( 'Email', 'zorderz' ), 'rules', array( self::PACK_MONTHS ), array( __CLASS__, 'pack_plan' ) );
		}
		return $consumers;
	}

	public static function pack_plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$n    = self::months_or_none( $data[ self::PACK_MONTHS ] ?? null );
		if ( $n ) {
			ZDZ_Identity_Pack::plan_option( $plan, self::PACK_MONTHS, self::OPT_MONTHS, $n );
		} else {
			$plan['refused'][] = array( 'path' => self::PACK_MONTHS, 'why' => __( 'A whole number of months, 1 to 120.', 'zorderz' ) );
		}
		return $plan;
	}
}

add_filter( 'zdz_identity_pack_consumers', array( 'ZIB_Settings', 'register_pack' ) );
