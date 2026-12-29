<?php
/**
 * Zorderz Surveys — one review e-mail per person, unless somebody asks for another.
 *
 * A page can be old (a phone left open, a tab from before another device sent), and two requests
 * can arrive in the same second, so "do not e-mail this customer twice" cannot be a rule the page
 * keeps. It is the site's rule, and four things make it hold:
 *
 *   1. TWO LOCKS PER SEND, taken together and without waiting (MySQL named locks, released by the
 *      database if the worker dies): one for the follow-up, one for the ADDRESS, so two follow-ups
 *      that carry one address cannot be sent at the same moment either. Both or neither. A second
 *      request is told a send is running and sends nothing. When the database does not answer a
 *      lock at all, nothing is sent either: without the locks "only once" cannot be promised, and a
 *      second review request is worse than a late first one. The address is in its lock's name only
 *      as a keyed fingerprint, never readable in the database's list of locks.
 *   2. THE ROW IS READ AGAIN UNDER THE LOCKS. The copy read at the top of a request can be seconds
 *      old; the decision and the send log use the fresh copy.
 *   3. EVERY OTHER FOLLOW-UP WITH THE SAME ADDRESS IS LOOKED AT TOO. One person can be on two
 *      follow-ups (a later batch, one address under two customers of the billing system). When the
 *      address was e-mailed on another one inside the window (ZSV_Settings::once_per_address_days(),
 *      a year unless the business sets longer or shorter, never under 180 days), nothing is sent.
 *      A read that fails sends nothing: it is never taken for "nobody was e-mailed".
 *   4. AN E-MAIL THAT WENT IS NEVER FORGOTTEN. When the row will not take the time after the
 *      e-mail has left, the write is tried once more; if it still fails the customer is remembered
 *      in one small option (UNRECORDED_OPTION) that the same check reads, before the locks are let
 *      go. Without it the next press would e-mail them again.
 *
 * On its OWN follow-up "e-mailed" does not wear off: the time on the row, or the newest time in its
 * send log, or the remembered list. A second e-mail goes only when the request names that customer
 * in `send_again` in the SAME request, which the site accepts from an administrator only and the
 * admin screen sends only after a person has answered a question. It counts for that one request, and
 * only for what the question showed: when the address was e-mailed after the time the person was
 * shown (another device, another follow-up), nothing goes and they are asked to look again.
 *
 * The locks are let go as soon as the row (or the remembered list) carries the time, before any CRM
 * work, which takes locks of its own.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Send_Once {

	/** Customers whose e-mail went but whose row would not take the time: row id => 'Y-m-d H:i:s'. */
	const UNRECORDED_OPTION = 'zsv_emailed_unrecorded';

	/** How many of those are kept (the newest). */
	const UNRECORDED_KEEP = 200;

	/** A date column MySQL filled with its empty value: not a send. */
	const EMPTY_DATE = '0000-00-00 00:00:00';

	/** @var array<int,string> The address lock taken with a follow-up's own in this request: row id => lock name. */
	private static $address_locks = array();

	/* ── the locks ──────────────────────────────────────────────── */

	/** One customer's lock name: per install, per row, inside MySQL's 64 characters. */
	public static function lock_name( int $wp_lead_id ): string {
		global $wpdb;
		return 'zsv_send_' . substr( md5( ( $wpdb ? $wpdb->prefix : '' ) . ( defined( 'DB_NAME' ) ? DB_NAME : '' ) ), 0, 12 ) . '_' . $wp_lead_id;
	}

	/** An address as the once-per-address rule compares it: no white space around it, lower case, accented capitals too. Pure. */
	public static function address_key( string $email ): string {
		$e = trim( $email );
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $e, 'UTF-8' ) : strtolower( $e );
	}

	/**
	 * One address's lock name: per install, inside MySQL's 64 characters. The address is in it only as a
	 * fingerprint keyed with the site's own secret, so nobody who can list the locks can read an address
	 * there, nor test a guess against it.
	 */
	public static function address_lock_name( string $email ): string {
		global $wpdb;
		$install = ( $wpdb ? $wpdb->prefix : '' ) . ( defined( 'DB_NAME' ) ? DB_NAME : '' );
		$key     = 'zsv-lock|' . ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'zsv' );
		return 'zsv_sendto_' . substr( md5( $install ), 0, 12 ) . '_' . substr( hash_hmac( 'sha256', $install . '|' . self::address_key( $email ), $key ), 0, 32 );
	}

	/** One named lock, without waiting: 1 taken, 0 held elsewhere, -1 no answer (GET_LOCK answers NULL on an error). */
	public static function take( string $name ): int {
		global $wpdb;
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 0 ) );
		if ( null === $raw ) {
			return -1;
		}
		return 1 === (int) $raw ? 1 : 0;
	}

	public static function let_go( string $name ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
	}

	/**
	 * Take one follow-up's send lock and, when it has an address, that address's lock, WITHOUT waiting.
	 * Both are held or neither is.
	 *
	 * @return int 1 = taken; 0 = another request holds one of them (a send to this customer is running);
	 *             -1 = the database did not answer. Anything but 1 means nothing is sent.
	 */
	public static function lock( int $wp_lead_id, string $email = '' ): int {
		global $wpdb;
		if ( ! $wpdb || $wp_lead_id < 1 ) {
			return -1;
		}
		$own = self::take( self::lock_name( $wp_lead_id ) );
		if ( 1 !== $own || '' === self::address_key( $email ) ) {
			return $own;
		}
		$name = self::address_lock_name( $email );
		$addr = self::take( $name );
		if ( 1 !== $addr ) {
			self::let_go( self::lock_name( $wp_lead_id ) );
			return $addr;
		}
		self::$address_locks[ $wp_lead_id ] = $name;
		return 1;
	}

	public static function unlock( int $wp_lead_id ): void {
		global $wpdb;
		if ( ! $wpdb || $wp_lead_id < 1 ) {
			return;
		}
		if ( isset( self::$address_locks[ $wp_lead_id ] ) ) {
			self::let_go( self::$address_locks[ $wp_lead_id ] );
			unset( self::$address_locks[ $wp_lead_id ] );
		}
		self::let_go( self::lock_name( $wp_lead_id ) );
	}

	/* ── was this customer e-mailed? ────────────────────────────── */

	/** The times a row's send log holds, oldest first ([] when it has none or cannot be read). */
	public static function send_log( array $row ): array {
		$log = ! empty( $row['email_send_log'] ) ? json_decode( (string) $row['email_send_log'], true ) : null;
		if ( ! is_array( $log ) ) {
			return array();
		}
		$out = array();
		foreach ( $log as $t ) {
			$t = is_scalar( $t ) ? trim( (string) $t ) : '';
			if ( '' !== $t ) {
				$out[] = $t;
			}
		}
		return $out;
	}

	/**
	 * When this customer was last e-mailed, or '' if never: the time on the row, or failing that
	 * the newest time in its send log (a row whose time was lost but whose log was written still
	 * counts as e-mailed). The database's empty date is not a send. Pure.
	 *
	 * @param array $row A survey row (email_sent_at, email_send_log).
	 * @return string 'Y-m-d H:i:s' or ''.
	 */
	public static function emailed_at( array $row ): string {
		$at = isset( $row['email_sent_at'] ) ? trim( (string) $row['email_sent_at'] ) : '';
		if ( '' !== $at && self::EMPTY_DATE !== $at ) {
			return $at;
		}
		$log = self::send_log( $row );
		return $log ? (string) end( $log ) : '';
	}

	/**
	 * When this follow-up was last e-mailed, its remembered time (UNRECORDED_OPTION) counted: the newer of
	 * the two, or '' if never. Pure.
	 */
	public static function last_emailed( array $row, array $unrecorded ): string {
		$at   = self::emailed_at( $row );
		$kept = $unrecorded[ (int) ( $row['id'] ?? 0 ) ] ?? '';
		$kept = is_scalar( $kept ) ? trim( (string) $kept ) : '';
		return $kept > $at ? $kept : $at;
	}

	/* ── was this ADDRESS e-mailed on another follow-up? ────────── */

	/** The oldest send ('Y-m-d H:i:s', the site's clock, as the rows are written) that still counts for the address rule. */
	public static function window_start(): string {
		$ts = time() - ZSV_Settings::once_per_address_days() * 86400;
		return function_exists( 'wp_date' ) ? (string) wp_date( 'Y-m-d H:i:s', $ts ) : gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * The newest e-mail inside the window among some follow-ups, leaving one out. Pure.
	 *
	 * Something in a send log that is not a date still counts as an e-mail (there would be no entry if
	 * none had gone), and a dated one is preferred to it.
	 *
	 * @param array  $rows       Rows with id, batch_id, email_sent_at, email_send_log.
	 * @param int    $except_id  The follow-up being sent: never counted against itself.
	 * @param string $since      window_start().
	 * @param array  $unrecorded The remembered list: row id => time.
	 * @return array{at:string,id:int,batch:int}|null
	 */
	public static function newest_among( array $rows, int $except_id, string $since, array $unrecorded = array() ): ?array {
		$best  = null;
		$dated = false;
		foreach ( $rows as $r ) {
			$r  = (array) $r;
			$id = (int) ( $r['id'] ?? 0 );
			if ( $id === $except_id ) {
				continue;
			}
			$at = self::last_emailed( $r, $unrecorded );
			if ( '' === $at ) {
				continue;
			}
			$is_date = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}/', $at );
			if ( $is_date && $at < $since ) {
				continue;   // before the window: this person may be asked again, as a new batch may pick them again
			}
			if ( null === $best || ( $is_date && ( ! $dated || $at > $best['at'] ) ) ) {
				$best  = array( 'at' => $at, 'id' => $id, 'batch' => (int) ( $r['batch_id'] ?? 0 ) );
				$dated = $is_date;
			}
		}
		return $best;
	}

	/**
	 * Every follow-up that was e-mailed inside the window (or whose time is only in its send log, or
	 * only in the remembered list), read once. Addresses are compared in PHP with address_key(), never
	 * in SQL: a collation can call two different addresses one, and the lists on the pages must agree
	 * with what the send decides.
	 *
	 * @return array[]|null Rows, or null when the database did not answer.
	 */
	private static function emailed_rows( string $since, array $unrecorded ): ?array {
		global $wpdb;
		$t    = ZSV_DB::leads_table();
		$ids  = array_values( array_filter( array_map( 'intval', array_keys( $unrecorded ) ) ) );
		$more = $ids ? ' OR id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')' : '';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed table name; $more is one %d for each id handed to prepare().
				"SELECT id, batch_id, email, email_sent_at, email_send_log FROM {$t}
				 WHERE email_sent_at >= %s
				    OR ( ( email_sent_at IS NULL OR email_sent_at < '1970-01-02 00:00:00' ) AND email_send_log IS NOT NULL AND email_send_log <> '' ){$more}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
				array_merge( array( $since ), $ids )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			return null;
		}
		return $rows;
	}

	/**
	 * Was this address e-mailed inside the window on any follow-up but this one?
	 *
	 * @return array{at:string,id:int,batch:int}|null|false The newest such e-mail; null when there is none (or no
	 *         address); false when the follow-ups could not be read, and then nothing may be sent.
	 */
	public static function emailed_elsewhere( string $email, int $except_id ) {
		$key = self::address_key( $email );
		if ( '' === $key ) {
			return null;
		}
		$since      = self::window_start();
		$unrecorded = self::unrecorded();
		$rows       = self::emailed_rows( $since, $unrecorded );
		if ( null === $rows ) {
			return false;
		}
		$same = array();
		foreach ( $rows as $r ) {
			if ( self::address_key( (string) ( $r['email'] ?? '' ) ) === $key ) {
				$same[] = $r;
			}
		}
		return self::newest_among( $same, $except_id, $since, $unrecorded );
	}

	/**
	 * For the pages: which of these follow-ups are for an address that was e-mailed on ANOTHER one inside
	 * the window, when the follow-up was not e-mailed itself or that other e-mail is newer than its own.
	 * Display only (the send decides on its own, every time); when the read fails nothing is marked, and
	 * the send still refuses.
	 *
	 * @param array[] $rows Rows with id, email, email_sent_at, email_send_log.
	 * @return array<int,array{at:string,id:int,batch:int}> row id => the other e-mail.
	 */
	public static function marks( array $rows ): array {
		if ( ! $rows ) {
			return array();
		}
		$since      = self::window_start();
		$unrecorded = self::unrecorded();
		$emailed    = self::emailed_rows( $since, $unrecorded );
		if ( ! $emailed ) {
			return array();
		}
		$by = array();
		foreach ( $emailed as $r ) {
			$k = self::address_key( (string) ( $r['email'] ?? '' ) );
			if ( '' !== $k ) {
				$by[ $k ][] = $r;
			}
		}
		$out = array();
		foreach ( $rows as $r ) {
			$r  = (array) $r;
			$id = (int) ( $r['id'] ?? 0 );
			$k  = self::address_key( (string) ( $r['email'] ?? '' ) );
			if ( '' === $k || empty( $by[ $k ] ) ) {
				continue;
			}
			$own   = self::last_emailed( $r, $unrecorded );
			$other = self::newest_among( $by[ $k ], $id, $since, $unrecorded );
			if ( $other && ( '' === $own || $other['at'] > $own ) ) {
				$out[ $id ] = $other;
			}
		}
		return $out;
	}

	/* ── is this ADDRESS on a follow-up already? ────────────────── */

	/** Is this a day the rows can hold? The database's empty date is none. */
	private static function is_day( string $at ): bool {
		return 1 === preg_match( '/\A[1-9]\d{3}-\d{2}-\d{2}/', $at );
	}

	/**
	 * What the site's own follow-ups say of some addresses, whatever the CRM does or does not say. One statement for all of
	 * them. This is what a batch goes by before it asks the CRM (ZSV_Survey_Manager::recently_surveyed()), and what somebody
	 * who adds a customer by hand is told (ZSV_Picks::before()).
	 *
	 * @param string[] $emails
	 * @return array<string,array{made:string,made_batch:int,sent:string,sent_batch:int,undated:bool,excluded:bool}>|null
	 *         By address_key(). made: when the newest follow-up was opened; sent: when the newest e-mail went, the remembered
	 *         list (unrecorded()) counted; undated: one went whose time cannot be read; excluded: a person said no to them on
	 *         one. An address on no follow-up is left out. Null: they could not be read, which never means "none".
	 */
	public static function on_record( array $emails ): ?array {
		global $wpdb;
		$keys = array_values( array_unique( array_filter( array_map( array( __CLASS__, 'address_key' ), array_map( 'strval', $emails ) ), 'strlen' ) ) );
		$t    = ZSV_DB::leads_table();
		$out  = array();
		$kept = $keys ? self::unrecorded() : array();
		foreach ( array_chunk( $keys, 200 ) as $some ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, batch_id, email, email_sent_at, email_send_log, operator_status, created_at FROM {$t} WHERE email IN (" . implode( ',', array_fill( 0, count( $some ), '%s' ) ) . ')', $some ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed table name; one %s for each address handed to prepare().
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$k = self::address_key( (string) $r['email'] );
				if ( ! in_array( $k, $some, true ) ) {
					continue;   // a collation can call two addresses one
				}
				$had  = $out[ $k ] ?? array( 'made' => '', 'made_batch' => 0, 'sent' => '', 'sent_batch' => 0, 'undated' => false, 'excluded' => false );
				$made = (string) $r['created_at'];
				$sent = self::last_emailed( $r, $kept );
				if ( self::is_day( $made ) && $made > $had['made'] ) {
					$had['made']       = $made;
					$had['made_batch'] = (int) $r['batch_id'];
				}
				if ( self::is_day( $sent ) && $sent > $had['sent'] ) {
					$had['sent']       = $sent;
					$had['sent_batch'] = (int) $r['batch_id'];
				}
				$had['undated']  = $had['undated'] || ( '' !== $sent && ! self::is_day( $sent ) );
				$had['excluded'] = $had['excluded'] || 'excluded' === (string) $r['operator_status'];
				$out[ $k ]       = $had;
			}
		}
		return $out;
	}

	/* ── the remembered list ────────────────────────────────────── */

	/**
	 * Customers whose e-mail WENT but whose row would not take the time: row id => time. Read
	 * straight from the options table (a request's option cache can be seconds old). Two different
	 * customers failing in the same instant can lose one entry (a read-modify-write with no lock of
	 * its own): each still leaves its log line.
	 */
	public static function unrecorded(): array {
		global $wpdb;
		if ( $wpdb && isset( $wpdb->options ) && function_exists( 'maybe_unserialize' ) ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::UNRECORDED_OPTION ) );
			$l   = null === $raw ? array() : maybe_unserialize( $raw );
		} else {
			$l = get_option( self::UNRECORDED_OPTION, array() );
		}
		return is_array( $l ) ? $l : array();
	}

	public static function unrecorded_add( int $wp_lead_id, string $when ): void {
		if ( $wp_lead_id < 1 ) {
			return;
		}
		$l = self::unrecorded();
		unset( $l[ $wp_lead_id ] );
		$l[ $wp_lead_id ] = $when;
		if ( count( $l ) > self::UNRECORDED_KEEP ) {
			$l = array_slice( $l, -self::UNRECORDED_KEEP, null, true );
		}
		update_option( self::UNRECORDED_OPTION, $l, false );
	}

	public static function unrecorded_forget( int $wp_lead_id ): void {
		$l = self::unrecorded();
		if ( isset( $l[ $wp_lead_id ] ) ) {
			unset( $l[ $wp_lead_id ] );
			update_option( self::UNRECORDED_OPTION, $l, false );
		}
	}

	/* ── "send again" ───────────────────────────────────────────── */

	/**
	 * The customers of THIS request a person asked to e-mail again. $raw is the request's
	 * `send_again` (a list, or numbers separated by commas); only whole numbers that are also among
	 * the request's own customers count, so a number that is not being sent now means nothing and a
	 * request that names no customer never sends again. Pure.
	 *
	 * @param mixed $raw      The request's send_again value.
	 * @param int[] $lead_ids The customers this request is for.
	 * @return int[]
	 */
	public static function named_again( $raw, array $lead_ids ): array {
		if ( is_array( $raw ) ) {
			$parts = $raw;
		} elseif ( is_scalar( $raw ) ) {
			$parts = explode( ',', (string) $raw );
		} else {
			return array();
		}
		$ids = array();
		foreach ( $parts as $p ) {
			$n = is_scalar( $p ) ? abs( (int) trim( (string) $p ) ) : 0;
			if ( $n > 0 ) {
				$ids[ $n ] = true;
			}
		}
		$mine = array_map( 'intval', $lead_ids );
		return array_values( array_intersect( array_keys( $ids ), $mine ) );
	}

	/**
	 * The last time the person was SHOWN when they said "send again" (the request's `send_again_seen`), or
	 * '' when the request has none or it is not a time. With none, the follow-up's own time is taken as
	 * what they were shown. Pure.
	 */
	public static function seen_time( $raw ): string {
		$v = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		return 1 === preg_match( '/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $v ) ? $v : '';
	}
}
