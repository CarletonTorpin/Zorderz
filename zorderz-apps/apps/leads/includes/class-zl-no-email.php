<?php
/**
 * Zorderz Leads: who asked not to be e-mailed. No lead is e-mailed from here once its customer said so.
 *
 * Two places can say it, and either is enough:
 *   - this site's own list (table zl_no_email, one row an address): one press on a lead's card, for that address on every
 *     lead of today and of any later search. Whoever pressed it may take it back, and so may a lead admin; nobody else.
 *   - the CRM: a tag on any contact with that address (the setting `zl_no_email_tag`; blank: the CRM is not asked). The
 *     answer is remembered for a quarter of an hour.
 *
 * It is asked before a draft is written, and again when Send is pressed. When neither can be read, that is never taken for
 * a yes: the draft is shown with a warning, and Send is refused until it can be checked.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_No_Email {

	const TAG_OPTION  = 'zl_no_email_tag';
	const TAG_DEFAULT = 'Do Not Email';

	/** How long an answer of the CRM is remembered, the seconds it has for one check, and the contacts read for one address. */
	const KEEP_S   = 900;
	const CRM_S    = 8;
	const CONTACTS = 10;

	/** @var callable|null ( address ) => ?bool, in place of the CRM (tests) */
	public static $crm = null;

	/** @var float while the CRM is asked: a Unix time its requests must end by */
	private static $until = 0.0;

	public static function init(): void {
		add_action( 'wp_ajax_zl_no_email', array( __CLASS__, 'ajax_no_email' ) );
	}

	/* ─────────────────────────────── the question ─────────────────────────────── */

	/** Why this address is not to be e-mailed: 'listed', 'crm', 'unknown' (it could not be checked), or '' when it may be. */
	public static function why_not( string $addr, bool $ask_crm = true ): string {
		$row = self::row( $addr );
		if ( null === $row ) {
			return 'unknown';
		}
		if ( $row ) {
			return 'listed';
		}
		$tagged = $ask_crm ? self::crm_says( $addr ) : false;
		return true === $tagged ? 'crm' : ( null === $tagged ? 'unknown' : '' );
	}

	public static function words( string $why ): string {
		switch ( $why ) {
			case 'listed':
				return __( 'This customer asked not to be emailed.', 'zorderz' );
			case 'crm':
				/* translators: %s: the tag's name in the CRM */
				return sprintf( __( 'This customer is marked "%s" in the CRM.', 'zorderz' ), self::tag() );
			case 'unknown':
				return __( 'It could not be checked whether this customer asked not to be emailed. Try again in a minute.', 'zorderz' );
		}
		return '';
	}

	/** This address's row on the site's list; [] when it is not on it, null when the list could not be read. */
	private static function row( string $addr ): ?array {
		global $wpdb;
		if ( '' === $addr ) {
			return array();
		}
		$r = $wpdb->get_row( $wpdb->prepare( "SELECT addr, added_by, added_at FROM {$wpdb->prefix}zl_no_email WHERE addr = %s", $addr ), ARRAY_A );
		if ( ! is_array( $r ) ) {
			return '' === (string) $wpdb->last_error ? array() : null;
		}
		return $r;
	}

	/** The CRM's tag that says so; '' when the business has none. */
	public static function tag(): string {
		$t = get_option( self::TAG_OPTION, self::TAG_DEFAULT );
		return is_scalar( $t ) ? trim( (string) $t ) : '';
	}

	private static function tag_key( $tag ): string {
		return is_scalar( $tag ) ? mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $tag ) ) ) : '';
	}

	/** Does the CRM have the tag on a contact with this address? null when it could not say: never taken for a no. */
	public static function crm_says( string $addr ): ?bool {
		$tag = self::tag_key( self::tag() );
		if ( '' === $tag || '' === $addr ) {
			return false;
		}
		$key  = 'zl_no_email_' . md5( $tag . '|' . $addr );
		$kept = get_transient( $key );
		if ( in_array( $kept, array( 'yes', 'no' ), true ) ) {
			return 'yes' === $kept;
		}
		$is = is_callable( self::$crm ) ? call_user_func( self::$crm, $addr ) : self::ask_crm( $addr, $tag );
		if ( null !== $is ) {
			set_transient( $key, $is ? 'yes' : 'no', self::KEEP_S );
		}
		return $is;
	}

	private static function ask_crm( string $addr, string $tag ): ?bool {
		if ( ! class_exists( 'ZL_Nutshell' ) || ! class_exists( 'ZL_Admin' ) ) {
			return false;
		}
		$login = ZL_Admin::get_shared_option( 'zl_ns_email' );
		$key   = ZL_Admin::decrypt_shared( 'zl_ns_api_key' );
		if ( empty( $login ) || empty( $key ) ) {
			return false;   // no CRM is connected: there is nobody to ask
		}
		self::$until = microtime( true ) + self::CRM_S;
		add_filter( 'http_request_args', array( __CLASS__, 'in_time' ), 99 );
		try {
			$crm   = new ZL_Nutshell( $login, $key );
			$found = $crm->search_by_email( $addr );
			if ( ! is_array( $found ) ) {
				return null;
			}
			foreach ( self::contact_ids( $found ) as $id ) {
				if ( microtime( true ) >= self::$until ) {
					return null;
				}
				$contact = $crm->get_contact( $id );
				if ( ! is_array( $contact ) ) {
					return null;
				}
				if ( self::has_tag( $contact, $tag ) ) {
					return true;
				}
			}
			return false;
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the CRM could not say whether an address may be emailed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fixed words and the kind of failure, never the address
			return null;
		} finally {
			remove_filter( 'http_request_args', array( __CLASS__, 'in_time' ), 99 );
		}
	}

	/** While the CRM is asked: no request may take longer than what is left of the check. */
	public static function in_time( $args ) {
		if ( is_array( $args ) ) {
			$args['timeout'] = max( 1.0, min( (float) ( $args['timeout'] ?? 5 ), self::$until - microtime( true ) ) );
		}
		return $args;
	}

	/** Pure. The contacts in the CRM's answer to an address: { contacts: [ { id } ] }, or one list of contacts and accounts. */
	public static function contact_ids( array $found ): array {
		$out = array();
		foreach ( (array) ( $found['contacts'] ?? ( isset( $found['accounts'] ) ? array() : $found ) ) as $c ) {
			$type = is_array( $c ) ? (string) ( $c['entityType'] ?? '' ) : '';
			$id   = is_array( $c ) ? (int) ( $c['id'] ?? 0 ) : 0;
			if ( $id > 0 && ( '' === $type || false !== stripos( $type, 'contact' ) ) ) {
				$out[ $id ] = $id;
			}
		}
		return array_slice( array_values( $out ), 0, self::CONTACTS );
	}

	/** Pure. Is this tag on a contact? A tag is a name, or { name }. */
	public static function has_tag( array $contact, string $tag ): bool {
		foreach ( (array) ( $contact['tags'] ?? array() ) as $t ) {
			if ( '' !== $tag && self::tag_key( is_array( $t ) ? ( $t['name'] ?? '' ) : $t ) === self::tag_key( $tag ) ) {
				return true;
			}
		}
		return false;
	}

	/* ─────────────────────────────── the site's list ─────────────────────────────── */

	/**
	 * These lead rows with `no_email` on each: 1 when its address is on the list. `no_email_undo` is 1 when $uid may take it
	 * back. One query for the lot; the CRM is not asked for a list.
	 */
	public static function flag( array $leads, int $uid ): array {
		global $wpdb;
		$by = array();
		$pv = ZL_Lead_Groups::pv_on( $uid );   // its emails never go to a customer
		foreach ( $leads as $l ) {
			$a = is_array( $l ) && ! $pv ? ZL_Lead_Email::addr( $l ) : '';
			if ( '' !== $a ) {
				$by[ $a ] = false;
			}
		}
		foreach ( array_chunk( array_map( 'strval', array_keys( $by ) ), 200 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in is one %s for each address
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT addr, added_by FROM {$wpdb->prefix}zl_no_email WHERE addr IN ({$in})", ...$chunk ), ARRAY_A ) as $r ) {
				$by[ (string) $r['addr'] ] = $r;
			}
		}
		foreach ( $leads as $i => $l ) {
			$r = is_array( $l ) ? ( $by[ ZL_Lead_Email::addr( $l ) ] ?? false ) : false;
			if ( is_array( $l ) ) {
				$leads[ $i ]['no_email']      = $r ? 1 : 0;
				$leads[ $i ]['no_email_undo'] = $r && self::may_lift( $r, $uid ) ? 1 : 0;
			}
		}
		return $leads;
	}

	/** For a count of leads that can be emailed: " AND <their address> is not on the list", or '' when the list is empty. */
	public static function sql_not_listed( string $alias ): string {
		global $wpdb;
		$addr = (array) $wpdb->get_col( "SELECT addr FROM {$wpdb->prefix}zl_no_email ORDER BY id DESC LIMIT 1000" );
		$col  = preg_replace( '/[^a-z0-9_]/i', '', $alias ) . '.email';
		// (as values, not as a join: the two tables may have been made with different collations)
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $col is a table's alias of letters and digits; one %s for each address
		return $addr ? $wpdb->prepare( " AND LOWER( TRIM( {$col} ) ) NOT IN (" . implode( ',', array_fill( 0, count( $addr ), '%s' ) ) . ')', ...$addr ) : '';
	}

	/** Whoever put an address on the list may take it back, and a lead admin; nobody else. */
	private static function may_lift( array $row, int $uid ): bool {
		return $uid > 0 && ( (int) ( $row['added_by'] ?? 0 ) === $uid || ZL_Lead_Assignment::is_lead_admin( $uid ) );
	}

	/** zl_no_email: lead_id, and on: 1 they asked not to be e-mailed, 0 take it back. */
	public static function ajax_no_email(): void {
		global $wpdb;
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( __( 'Not available to this account.', 'zorderz' ), 403 );
		}
		$uid  = (int) get_current_user_id();
		$lead = ZL_Dashboard::lead_to_work( $uid );   // answers the refusal itself
		if ( ZL_Lead_Groups::pv_on( $uid ) || ZL_Lead_Groups::is_account_row( ZL_Lead_Groups::batch( (int) $lead['batch_id'] ) ?? array() ) ) {
			wp_send_json_error( __( 'Not available for a test search.', 'zorderz' ) );
		}
		$on = isset( $_POST['on'] ) && is_scalar( $_POST['on'] ) ? sanitize_key( wp_unslash( (string) $_POST['on'] ) ) : '';
		if ( ! in_array( $on, array( '0', '1' ), true ) ) {
			wp_send_json_error( __( 'Say whether they may be emailed.', 'zorderz' ) );
		}
		$addr = strtolower( trim( (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM {$wpdb->prefix}zl_leads WHERE id = %d", (int) $lead['id'] ) ) ) );
		if ( '' === $addr || strlen( $addr ) > ZL_Lead_Email::ADDR_MAX ) {
			wp_send_json_error( __( 'This lead has no email address.', 'zorderz' ) );
		}
		$row = self::row( $addr );
		if ( null === $row ) {
			wp_send_json_error( __( 'That could not be saved. Try again.', 'zorderz' ) );
		}
		$name = ZL_Lead_Groups::name_of( $uid );
		if ( '1' === $on && ! $row ) {
			$ok = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->prefix}zl_no_email (addr, added_at, added_by) VALUES (%s, %s, %d)", $addr, ZL_Lead_Groups::now_utc(), $uid ) );
			if ( false === $ok ) {
				wp_send_json_error( __( 'That could not be saved. Try again.', 'zorderz' ) );
			}
			/* translators: %s: a person */
			ZL_Lead_Groups::record( (int) $lead['id'], (int) $lead['batch_id'], $uid, 'note', sprintf( __( 'Asked not to be emailed (noted by %s)', 'zorderz' ), $name ) );
		} elseif ( '0' === $on && $row ) {
			if ( ! self::may_lift( $row, $uid ) ) {
				/* translators: %s: a person */
				wp_send_json_error( sprintf( __( 'Only %s or a lead admin can change that.', 'zorderz' ), ZL_Lead_Groups::name_of( (int) $row['added_by'] ) ) );
			}
			if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zl_no_email WHERE addr = %s", $addr ) ) ) {
				wp_send_json_error( __( 'That could not be saved. Try again.', 'zorderz' ) );
			}
			/* translators: %s: a person */
			ZL_Lead_Groups::record( (int) $lead['id'], (int) $lead['batch_id'], $uid, 'note', sprintf( __( 'May be emailed again (changed by %s)', 'zorderz' ), $name ) );
		}
		$now = self::row( $addr );
		wp_send_json_success( array( 'lead_id' => (int) $lead['id'], 'no_email' => $now ? 1 : 0, 'no_email_undo' => $now && self::may_lift( $now, $uid ) ? 1 : 0 ) );
	}
}

ZL_No_Email::init();
