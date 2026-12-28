<?php
/**
 * Zorderz Leads: lead groups.
 *
 * A search (a row of zl_batches) becomes a GROUP once someone picks the leads to work and files it. filed_at is set, the
 * picked leads go to the group's owner, and the rest are 'dropped': hidden from every list and count, and kept out of the
 * lead history, so the next search can offer them again. A group has a premise (its name), and is ONE item on its owner's
 * "My next" in Jobs, never one item per lead.
 *
 *   file()         the one place a search is filed: the File button, and the last step of a search run for a named salesperson
 *   can_see()      who sees a group: 'all' (a lead admin, its owner, whoever ran the search), 'own_leads' (someone with leads
 *                  in it: only theirs), '' (anyone else, and always the shared device)
 *   record()       the trail: one plain line per thing that happened to a lead (zl_lead_events)
 *   drain()        creates each filed lead in the CRM, with where it came from and its history at the top of the brief, then
 *                  posts every later event as one dated line. It is the only code that does either, and one worker at a time
 *                  does it. A lead is claimed (queued, then creating) by one UPDATE before it is created, so it is never
 *                  created twice; one that may already exist is parked, never tried again by itself.
 *
 * A Privacy View account's test searches carry its id in zl_batches.pv_test. They never reach the CRM, the lead history, a
 * colleague's list or a count. The account itself reaches nothing here until ZL_Privacy_View opens the app to it.
 *
 * Every request handler checks the nonce, the right to use the app, the shared device, and who may see what, on the server.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Groups {

	/** The longest premise (a group's name). */
	const PREMISE_MAX = 120;

	/** The kinds of event (zl_lead_events.kind). */
	const KINDS = array( 'filed', 'assigned', 'reassigned', 'contacted', 'skipped', 'reopened', 'note', 'crm', 'crm_failed', 'dropped', 'emailed', 'called', 'estimate' );

	/** The kinds that are never posted to the CRM. */
	const LOCAL_KINDS = array( 'dropped', 'crm', 'crm_failed', 'estimate' );

	/**
	 * An event's way to the CRM: '' (not for it), 'queued', 'posting' (claimed by the drain, being handed to the write-back),
	 * 'sent' (posted, or safe in the write-back's own queue), 'skip' (never).
	 */
	const EVENT_STATES = array( '', 'queued', 'posting', 'sent', 'skip' );

	/** The call outcomes that reached someone: their CRM line marks the lead Open. */
	const REACHED = array( 'talked', 'left_message' );

	/** Tries to create a lead in the CRM before it is parked as 'failed'. */
	const NS_MAX_ATTEMPTS = 6;

	/** The request the site sends itself to drain the queue right after a filing or an action. */
	const DRAIN_ACTION = 'zl_bg_ns_drain';
	const DRAIN_TOKEN  = 'zl_ns_drain_relay_token';

	/** The drain's own budget, and how much of it must be left before a creation starts. */
	const DRAIN_BUDGET       = 60;
	const CREATE_MIN_SECONDS = 30;

	/** A creation left half-done (its worker died) is parked as 'failed' after this long, never retried. */
	const STALE_CREATING = 900;

	/** Lists are bounded. */
	const LIST_LIMIT    = 50;
	const LEADS_LIMIT   = 500;
	const JOBS_LIMIT    = 20;
	const UNFILED_OWN   = 10;
	const UNFILED_ADMIN = 20;

	/** The most leads one filing may name. */
	const PICK_MAX = 2000;

	/** The counts of one group's "How it went" line. */
	const HOW_ZERO = array( 'emailed' => 0, 'calls' => 0, 'talked' => 0, 'left_message' => 0, 'no_answer' => 0, 'wrong_number' => 0, 'skipped' => 0, 'callbacks' => 0 );

	/** @var callable|null makes the object whose create_nutshell_lead() the drain calls (a stand-in in tests) */
	public static $make_generator = null;

	/** @var callable|null replaces the request the site sends itself (tests) */
	public static $kicker = null;

	/** @var int|null the clock, a Unix time (tests) */
	public static $now = null;

	/** @var array<int,string> user id => display name, this request */
	private static $names = array();

	/** @var array<int,string> user id => the salesperson code the batch list scopes them by, this request */
	private static $codes = array();

	/** @var array<string,int> salesperson code => whose it is by the exact rule, this request */
	private static $code_users = array();

	public static function init(): void {
		add_action( 'wp_ajax_zl_groups_list', array( __CLASS__, 'ajax_groups_list' ) );
		add_action( 'wp_ajax_zl_group_leads', array( __CLASS__, 'ajax_group_leads' ) );
		add_action( 'wp_ajax_zl_file_group', array( __CLASS__, 'ajax_file_group' ) );
		add_action( 'wp_ajax_zl_group_update', array( __CLASS__, 'ajax_group_update' ) );
		// The site's request to itself carries no cookie, so it is a nopriv action; its relay token is what is checked.
		add_action( 'wp_ajax_nopriv_' . self::DRAIN_ACTION, array( __CLASS__, 'ajax_bg_drain' ) );
		add_action( 'wp_ajax_' . self::DRAIN_ACTION, array( __CLASS__, 'ajax_bg_drain' ) );
		// The write-back's own five-minute cron, before its queue is drained.
		add_action( 'zl_nutshell_writeback_drain', array( __CLASS__, 'cron_drain' ), 5 );
		// One item per open group on its owner's My next, in Jobs.
		add_filter( 'zdz_jobs_my_next_group_steps', array( __CLASS__, 'jobs_steps' ) );
		add_filter( 'zdz_jobs_my_next_groups', array( __CLASS__, 'jobs_items' ), 10, 2 );
	}

	/* ─────────────────────────────── small helpers ─────────────────────────────── */

	private static function now(): int {
		return null !== self::$now ? (int) self::$now : time();
	}

	/** Now, UTC, as the database keeps it. */
	public static function now_utc(): string {
		return gmdate( 'Y-m-d H:i:s', self::now() );
	}

	/** The business's time zone. */
	public static function tz(): DateTimeZone {
		return class_exists( 'ZL_Counts' ) ? ZL_Counts::timezone() : new DateTimeZone( 'UTC' );
	}

	/** A stored UTC time as the business reads it ("Dec 5, 2026 9:12 am"), in its own time zone; '' when it is not a time. */
	public static function local_time( $utc ): string {
		$utc = is_string( $utc ) ? trim( $utc ) : '';
		if ( ! preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $utc ) || 0 === strpos( $utc, '0000' ) ) {
			return '';
		}
		try {
			$d = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
			return self::say_time( $d->setTimezone( self::tz() ), 'M j, Y g:i a' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** A moment in the business's date order and clock, with the month's name in the site's language. */
	public static function say_time( DateTimeImmutable $d, string $format ): string {
		$format = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( $format ) : $format;
		$lang   = function_exists( 'get_locale' ) ? strtolower( substr( (string) get_locale(), 0, 2 ) ) : 'en';
		if ( 'en' !== $lang && function_exists( 'wp_date' ) ) {
			return (string) wp_date( $format, $d->getTimestamp(), $d->getTimezone() );
		}
		return $d->format( $format );
	}

	/** An amount as the business writes it, whole units only. */
	private static function money( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::money( $v, 0 ) : number_format( $v );
	}

	/** Cut to $n characters, the last one an ellipsis when cut. */
	public static function cut( string $s, int $n ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		if ( $n <= 0 ) {
			return '';
		}
		return mb_strlen( $s ) > $n ? rtrim( mb_substr( $s, 0, $n - 1 ) ) . '…' : $s;
	}

	/** A premise as it is kept: one line, no tags or control characters, at most PREMISE_MAX characters. */
	public static function clean_premise( $p ): string {
		$p = is_scalar( $p ) ? (string) $p : '';
		$p = (string) preg_replace( '/<[^>]*>/', '', $p );
		$p = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $p );
		$p = trim( (string) preg_replace( '/\s+/u', ' ', $p ) );
		return mb_substr( $p, 0, self::PREMISE_MAX );
	}

	/** A person's name as the team knows it; 0 is the lead generator itself. */
	public static function name_of( int $uid ): string {
		if ( $uid <= 0 ) {
			return __( 'the lead generator', 'zorderz' );
		}
		if ( ! isset( self::$names[ $uid ] ) ) {
			$u = function_exists( 'get_userdata' ) ? get_userdata( $uid ) : null;
			/* translators: %d: a user's number, when their name is not known */
			self::$names[ $uid ] = ( $u && ! empty( $u->display_name ) ) ? (string) $u->display_name : sprintf( __( 'User #%d', 'zorderz' ), $uid );
		}
		return self::$names[ $uid ];
	}

	/** Forget the names and salesperson codes kept for this request. */
	public static function reset_names(): void {
		self::$names      = array();
		self::$codes      = array();
		self::$code_users = array();
	}

	private static function is_admin( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZL_Lead_Assignment' ) && ZL_Lead_Assignment::is_lead_admin( $uid );
	}

	private static function is_kiosk( int $uid ): bool {
		return class_exists( 'ZL_Lead_Assignment' ) && ZL_Lead_Assignment::is_kiosk( $uid );
	}

	/** A write that must not fail inside a transaction (false: the database said no). */
	private static function must( $r ) {
		if ( false === $r ) {
			throw new RuntimeException( 'a write failed' );
		}
		return $r;
	}

	/** One batch row (every column), or null. */
	public static function batch( int $batch_id ): ?array {
		global $wpdb;
		if ( $batch_id <= 0 ) {
			return null;
		}
		$b = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zl_batches WHERE id = %d", $batch_id ), ARRAY_A );
		return is_array( $b ) ? $b : null;
	}

	/* ─────────────────────────────── what a request may name ─────────────────────────────── */

	/**
	 * A whole number from the request, read strictly: 0 when absent or empty, null when it is anything but digits ("2abc",
	 * "2.0", "+2", " 2", a list), so no handler ever reads more into it than was sent.
	 */
	public static function post_id( string $k ): ?int {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- every caller has checked the nonce, and only digits are accepted below
		$v = $_POST[ $k ] ?? '';
		if ( is_int( $v ) ) {
			return $v >= 0 ? $v : null;
		}
		if ( ! is_string( $v ) ) {
			return null;
		}
		if ( '' === $v ) {
			return 0;
		}
		return preg_match( '/^\d{1,12}$/', $v ) ? (int) $v : null;
	}

	/** Positive whole numbers, each once, from a JSON text or an array; null when it is not a list of them (or over PICK_MAX). */
	public static function parse_ids( $raw ): ?array {
		if ( is_string( $raw ) ) {
			$raw = json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) || array_values( $raw ) !== $raw || count( $raw ) > self::PICK_MAX ) {
			return null;
		}
		$out = array();
		foreach ( $raw as $v ) {
			if ( is_int( $v ) ) {
				$n = $v;
			} elseif ( is_string( $v ) && preg_match( '/^[1-9]\d{0,11}$/', $v ) ) {
				$n = (int) $v;
			} else {
				return null;
			}
			if ( $n <= 0 ) {
				return null;
			}
			$out[ $n ] = $n;
		}
		return array_values( $out );
	}

	/* ─────────────────────────────── the Privacy View account ─────────────────────────────── */

	/** Is $uid a Privacy View account? */
	public static function pv_on( int $uid ): bool {
		return $uid > 0 && class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid );
	}

	/** Has this app been opened to the Privacy View account $uid? Without ZL_Privacy_View it never is. */
	private static function pv_open( int $uid ): bool {
		return self::pv_on( $uid ) && class_exists( 'ZL_Privacy_View' ) && method_exists( 'ZL_Privacy_View', 'on' ) && ZL_Privacy_View::on( $uid );
	}

	/** Does the list of groups answer this person at all? Never the shared device, nor a Privacy View account it is closed to. */
	public static function answers_to( int $uid ): bool {
		return $uid > 0 && ! self::is_kiosk( $uid ) && ( ! self::pv_on( $uid ) || self::pv_open( $uid ) );
	}

	/** The Privacy View account whose test search this row is, 0 for every ordinary one. */
	private static function account_of( array $b ): int {
		if ( ! array_key_exists( 'pv_test', $b ) ) {
			$b = self::batch( (int) ( $b['id'] ?? 0 ) ) ?? array();
		}
		return (int) ( $b['pv_test'] ?? 0 );
	}

	/** Is this batch row a Privacy View account's test search? */
	public static function is_account_row( array $b ): bool {
		return self::account_of( $b ) > 0;
	}

	/** Is this batch the Privacy View account $uid's own (and is the app open to it)? */
	private static function pv_own( array $b, int $uid ): bool {
		return self::pv_open( $uid ) && self::account_of( $b ) === $uid;
	}

	/** May the Privacy View account $uid give its own test to $who: itself, or its administrator? */
	private static function pv_pair( int $who, int $uid ): bool {
		return $who === $uid || ( method_exists( 'ZL_Privacy_View', 'pair_ok' ) && ZL_Privacy_View::pair_ok( $who, $uid ) );
	}

	/**
	 * May the Privacy View account $uid give these leads to $who (0: to nobody)? Only leads of its own test, to itself or its
	 * administrator.
	 *
	 * @param array $before lead id => {batch_id, ...}
	 */
	public static function pv_may_assign( array $before, int $who, int $uid ): bool {
		if ( $who > 0 && ! self::pv_pair( $who, $uid ) ) {
			return false;
		}
		foreach ( array_unique( array_map( 'intval', array_column( $before, 'batch_id' ) ) ) as $bid ) {
			$b = self::batch( $bid );
			if ( ! $b || ! self::pv_own( $b, $uid ) ) {
				return false;
			}
		}
		return (bool) $before && self::pv_open( $uid );
	}

	/**
	 * May $uid own a group or a lead: a person who uses this app, never the shared device, and never a Privacy View account,
	 * except that account itself when $self_pv names it (its own test, to itself).
	 */
	public static function app_user( int $uid, int $self_pv = 0 ): bool {
		if ( $uid <= 0 || ! get_userdata( $uid ) || self::is_kiosk( $uid ) ) {
			return false;
		}
		if ( self::pv_on( $uid ) ) {
			return $uid === $self_pv && self::pv_open( $uid );
		}
		if ( ! user_can( $uid, 'zdz_access_app' ) && ! user_can( $uid, 'manage_options' ) ) {
			return false;
		}
		if ( (int) get_current_user_id() === $uid ) {
			return true;   // whoever is asking is using the app
		}
		return ! class_exists( 'ZDZ_Plugin_API' ) || ! method_exists( 'ZDZ_Plugin_API', 'user_can_access_app' ) || ZDZ_Plugin_API::user_can_access_app( $uid, 'leads' );
	}

	/* ─────────────────────────────── the premise ─────────────────────────────── */

	/**
	 * Pure. A group's suggested name from its search: the product (else "Check-ins"), the place (else "All areas") and the
	 * spend when one was asked for, joined by " · ".
	 */
	public static function suggest_premise( array $filters ): string {
		$parts   = array();
		$product = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $filters['product_filter'] ?? '' ) ), ' ,;' );
		$parts[] = '' !== $product ? self::first_up( self::cut( $product, 40 ) ) : __( 'Check-ins', 'zorderz' );
		$place   = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $filters['city_zip_filter'] ?? '' ) ), ' ,;' );
		if ( '' !== $place && ( mb_strtolower( $place ) === $place || mb_strtoupper( $place ) === $place ) ) {
			$place = mb_convert_case( mb_strtolower( $place ), MB_CASE_TITLE );
		}
		$parts[] = '' !== $place ? self::cut( $place, 40 ) : __( 'All areas', 'zorderz' );
		$min     = is_numeric( $filters['spend_min'] ?? null ) ? (float) $filters['spend_min'] : 0.0;
		$max     = is_numeric( $filters['spend_max'] ?? null ) ? (float) $filters['spend_max'] : 0.0;
		if ( $min > 0 && $max > 0 && $max >= $min ) {
			/* translators: 1: the lowest amount spent, 2: the highest */
			$parts[] = sprintf( __( '%1$s to %2$s', 'zorderz' ), self::money( $min ), self::money( $max ) );
		} elseif ( $min > 0 ) {
			$parts[] = self::money( $min ) . '+';
		} elseif ( $max > 0 ) {
			/* translators: %s: the highest amount spent */
			$parts[] = sprintf( __( 'Up to %s', 'zorderz' ), self::money( $max ) );
		}
		return mb_substr( implode( ' · ', $parts ), 0, self::PREMISE_MAX );
	}

	private static function first_up( string $s ): string {
		return '' === $s ? '' : mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	/** A group's name as it is shown; a group with none is called by its number. */
	private static function premise_of( array $r ): string {
		$p = (string) ( $r['premise'] ?? '' );
		/* translators: %d: the group's number */
		return '' !== $p ? $p : sprintf( __( 'Lead group #%d', 'zorderz' ), (int) ( $r['id'] ?? 0 ) );
	}

	/* ─────────────────────────────── filing ─────────────────────────────── */

	/**
	 * File a finished search as a group: the one place it happens, in one transaction. Any write that fails undoes them all.
	 *
	 * - Refused: a search already filed or not finished, an empty or malformed pick, a lead of another search, an owner who
	 *   does not use the app.
	 * - The picked leads go to $owner, by $actor. One that a colleague already worked (contacted, skipped, called, emailed)
	 *   stays with that colleague: filing never moves the credit for work done. Someone who is not a lead admin never takes a
	 *   lead from anybody by filing.
	 * - A picked lead nobody has touched, whose customer is pending in another open group or was given out by another search
	 *   within the cooldown, is dropped ('already'). If that leaves none, nothing is filed.
	 * - The leads not picked are dropped, but never one that somebody worked, that is assigned, or that is in the CRM.
	 * - The lead history (the cooldown) is written for the filed leads only, and those not in the CRM yet are queued for it.
	 *   A Privacy View account's test does neither.
	 *
	 * @param int[]  $lead_ids the picked leads
	 * @param string $premise  '' takes the suggested name
	 * @return array {group_id, filed, dropped, already, crm: 'queued'|'none', premise, owner_name}, or {error: words}
	 */
	public static function file( int $batch_id, array $lead_ids, string $premise, int $owner, int $actor ): array {
		global $wpdb;
		$b = self::batch( $batch_id );
		if ( ! $b ) {
			return self::err( __( 'That search is not there any more.', 'zorderz' ) );
		}
		if ( ! empty( $b['filed_at'] ) ) {
			return self::err_filed();
		}
		if ( 'complete' !== (string) ( $b['status'] ?? '' ) ) {
			return self::err( __( 'This search has not finished yet.', 'zorderz' ) );
		}
		$ids = self::parse_ids( array_values( $lead_ids ) );
		if ( null === $ids ) {
			return self::err( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}
		if ( ! $ids ) {
			return self::err( __( 'Pick at least one lead to work.', 'zorderz' ) );
		}
		$account = self::is_account_row( $b );
		if ( ! self::app_user( $owner, ( $account && $owner === $actor ) ? $actor : 0 ) ) {
			return self::err( __( 'Pick someone who uses the app.', 'zorderz' ) );
		}

		$by_id = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id, contact_status, assigned_user_id, nutshell_lead_id, freshbooks_client_id, email FROM {$wpdb->prefix}zl_leads
			 WHERE batch_id = %d AND contact_status <> 'dropped' ORDER BY id ASC LIMIT %d", $batch_id, self::PICK_MAX ), ARRAY_A ) as $r ) {
			$by_id[ (int) $r['id'] ] = $r;
		}
		if ( array_diff( $ids, array_keys( $by_id ) ) ) {
			return self::err( __( 'A picked lead is not in this search.', 'zorderz' ) );
		}
		foreach ( self::touched( $batch_id ) as $tid ) {
			if ( isset( $by_id[ $tid ] ) ) {
				$by_id[ $tid ]['touched'] = 1;
			}
		}
		$premise = self::clean_premise( $premise );
		if ( '' === $premise ) {
			$premise = self::suggest_premise( $b );
		}
		$now = self::now_utc();
		$by  = self::name_of( $actor );
		$who = self::name_of( $owner );

		$wpdb->query( 'START TRANSACTION' );
		try {
			// The one UPDATE that files it: of two presses at once, the second finds it filed.
			$claimed = self::must( $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zl_batches SET filed_at = %s, filed_by = %d, owner_user_id = %d, premise = %s
				 WHERE id = %d AND filed_at IS NULL AND status = %s",
				$now, $actor, $owner, $premise, $batch_id, 'complete' ) ) );
			if ( 1 !== (int) $claimed ) {
				$wpdb->query( 'ROLLBACK' );
				return self::err_filed();
			}

			$dups    = $account ? array() : self::already_elsewhere( $batch_id, array_intersect_key( $by_id, array_flip( $ids ) ) );
			$already = array();   // dropped: an untouched lead whose customer was given out already
			$also    = array();   // filed all the same (worked, assigned or in the CRM), with a word about it
			foreach ( $dups as $id => $group ) {
				if ( self::untouched( $by_id[ $id ] ) ) {
					/* translators: %d: the other group's number */
					$already[ $id ] = $group > 0 ? sprintf( __( 'Already in group #%d', 'zorderz' ), $group ) : __( 'Contacted recently', 'zorderz' );
				} else {
					/* translators: %d: the other group's number */
					$also[ $id ] = $group > 0 ? sprintf( __( 'Also in group #%d', 'zorderz' ), $group ) : __( 'Also given out recently by another search', 'zorderz' );
				}
			}
			$pick = array_values( array_diff( $ids, array_keys( $already ) ) );
			if ( ! $pick ) {
				$wpdb->query( 'ROLLBACK' );
				return self::err( __( 'Every picked lead is already in another open group or was given out recently, so nothing was filed.', 'zorderz' ) );
			}
			$drop = array();
			foreach ( $by_id as $id => $r ) {
				if ( ! in_array( $id, $ids, true ) && self::untouched( $r ) ) {
					$drop[] = $id;
				}
			}
			// Who keeps a lead they have: whoever worked it, and anyone when the person filing is not a lead admin.
			$kept     = array();
			$by_admin = self::is_admin( $actor );
			foreach ( $pick as $id ) {
				$old = (int) $by_id[ $id ]['assigned_user_id'];
				if ( $old > 0 && $old !== $owner && ( self::worked( $by_id[ $id ] ) || ! $by_admin ) ) {
					$kept[] = $id;
				}
			}
			$given = array_values( array_diff( $pick, $kept ) );

			foreach ( array_chunk( $given, 500 ) as $chunk ) {
				self::must( $wpdb->query( $wpdb->prepare(
					"UPDATE {$wpdb->prefix}zl_leads SET assigned_user_id = %d, assigned_by = %d, assigned_at = %s
					 WHERE batch_id = %d AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					$owner, $actor, $now, $batch_id, ...$chunk ) ) );
			}
			// The CRM: a test never goes there. Otherwise a lead is queued from '' only: one that the Send button is creating
			// at this moment stays its own.
			foreach ( array_chunk( $pick, 500 ) as $chunk ) {
				if ( $account ) {
					self::must( $wpdb->query( $wpdb->prepare(
						"UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'skipped'
						 WHERE batch_id = %d AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $batch_id, ...$chunk ) ) );
				} else {
					self::must( $wpdb->query( $wpdb->prepare(
						"UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'queued'
						 WHERE batch_id = %d AND ns_state = '' AND ( nutshell_lead_id IS NULL OR nutshell_lead_id = '' )
						   AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $batch_id, ...$chunk ) ) );
				}
			}
			foreach ( array_chunk( array_merge( $drop, array_keys( $already ) ), 500 ) as $chunk ) {
				self::must( $wpdb->query( $wpdb->prepare(
					"UPDATE {$wpdb->prefix}zl_leads SET contact_status = 'dropped', ns_state = CASE WHEN %d = 1 THEN 'skipped' ELSE ns_state END
					 WHERE batch_id = %d AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', $account ? 1 : 0, $batch_id, ...$chunk ) ) );
			}
			if ( ! $account ) {
				self::write_history( $batch_id, $pick, $now );
			}

			$crm = $account ? 'skip' : 'queued';
			/* translators: 1: the group's name, 2: a person */
			$rows = array( array( 0, $batch_id, $now, $actor, 'filed', sprintf( __( 'Filed as "%1$s" by %2$s', 'zorderz' ), $premise, $by ), '' ) );
			foreach ( $pick as $id ) {
				$old = (int) $by_id[ $id ]['assigned_user_id'];
				if ( in_array( $id, $kept, true ) ) {
					$line = self::worked( $by_id[ $id ] )
						/* translators: %s: a person */
						? sprintf( __( 'Kept with %s (already worked)', 'zorderz' ), self::name_of( $old ) )
						/* translators: %s: a person */
						: sprintf( __( 'Kept with %s (a lead admin gave it to them)', 'zorderz' ), self::name_of( $old ) );
					$rows[] = array( $id, $batch_id, $now, $actor, 'note', $line, $crm );
				} elseif ( $old > 0 && $old !== $owner ) {
					$rows[] = array( $id, $batch_id, $now, $actor, 'reassigned', self::line_reassigned( self::name_of( $old ), $who, $by ), $crm );
				} else {
					$rows[] = array( $id, $batch_id, $now, $actor, 'assigned', self::line_assigned( $who, $by ), $crm );
				}
			}
			foreach ( $drop as $id ) {
				/* translators: %s: a person */
				$rows[] = array( $id, $batch_id, $now, $actor, 'dropped', sprintf( __( 'Not picked when the group was filed by %s', 'zorderz' ), $by ), 'skip' );
			}
			foreach ( $already as $id => $words ) {
				$rows[] = array( $id, $batch_id, $now, $actor, 'dropped', $words, 'skip' );
			}
			foreach ( $also as $id => $words ) {
				$rows[] = array( $id, $batch_id, $now, $actor, 'note', $words, 'skip' );
			}
			if ( self::insert_events( $rows ) !== count( $rows ) ) {
				throw new RuntimeException( 'the events were not all written' );
			}
			$queued = $account ? 0 : (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND ns_state = 'queued'", $batch_id ) );
			self::must( $wpdb->query( 'COMMIT' ) );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			error_log( 'Zorderz Leads: filing batch #' . $batch_id . ' failed and was undone.' );
			return self::err( __( 'The group could not be saved, so nothing was changed. Try again.', 'zorderz' ) );
		}

		if ( $queued > 0 ) {
			self::kick();
		}
		do_action( 'zl_leads_assigned', $owner, $given );   // the owner's counts on the home screen; never for a lead they did not get
		return array(
			'group_id'   => $batch_id,
			'filed'      => count( $pick ),
			'dropped'    => count( $drop ),
			'already'    => count( $already ),
			'crm'        => $queued > 0 ? 'queued' : 'none',
			'premise'    => $premise,
			'owner_name' => $who,
		);
	}

	private static function err( string $words ): array {
		return array( 'error' => $words );
	}

	/** Somebody filed it first: 'filed' tells the screen to show it filed, with its group. */
	private static function err_filed(): array {
		return array( 'error' => __( 'This search is filed already.', 'zorderz' ), 'filed' => true );
	}

	private static function line_assigned( string $to, string $by ): string {
		/* translators: 1: who has the lead now, 2: who gave it to them */
		return sprintf( __( 'Assigned to %1$s by %2$s', 'zorderz' ), $to, $by );
	}

	private static function line_reassigned( string $from, string $to, string $by ): string {
		/* translators: 1: who had the lead, 2: who has it now, 3: who moved it */
		return sprintf( __( 'Reassigned from %1$s to %2$s by %3$s', 'zorderz' ), $from, $to, $by );
	}

	/** Has someone worked this lead (contacted, skipped, emailed or called)? */
	private static function worked( array $r ): bool {
		return in_array( (string) ( $r['contact_status'] ?? '' ), array( 'contacted', 'skipped' ), true ) || ! empty( $r['touched'] );
	}

	/** A lead nobody has touched: pending, assigned to nobody, not in the CRM, never emailed or called. Only these are ever dropped. */
	private static function untouched( array $r ): bool {
		return 'pending' === (string) ( $r['contact_status'] ?? '' ) && (int) ( $r['assigned_user_id'] ?? 0 ) <= 0
			&& '' === trim( (string) ( $r['nutshell_lead_id'] ?? '' ) ) && empty( $r['touched'] );
	}

	/** The leads of this batch that somebody emailed or called, whatever their status says now. */
	public static function touched( int $batch_id ): array {
		global $wpdb;
		$ids = (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT lead_id FROM {$wpdb->prefix}zl_lead_events WHERE batch_id = %d AND kind IN ('emailed', 'called')", $batch_id ) );
		if ( class_exists( 'ZL_Lead_Email' ) && method_exists( 'ZL_Lead_Email', 'touched_leads' ) ) {
			$ids = array_merge( $ids, (array) ZL_Lead_Email::touched_leads( $batch_id ) );
		}
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/** The SQL, and its arguments, that matches leads of these customers: billing ids, else e-mail addresses. */
	private static function customer_match( string $alias, array $cids, array $ems ): array {
		$or   = array();
		$args = array();
		if ( $cids ) {
			$or[] = "{$alias}freshbooks_client_id IN (" . implode( ',', array_fill( 0, count( $cids ), '%s' ) ) . ')';
			$args = array_merge( $args, array_map( 'strval', $cids ) );
		}
		if ( $ems ) {
			$or[] = "LOWER({$alias}email) IN (" . implode( ',', array_fill( 0, count( $ems ), '%s' ) ) . ')';
			$args = array_merge( $args, array_map( 'strval', $ems ) );
		}
		return array( $or ? '( ' . implode( ' OR ', $or ) . ' )' : '1 = 0', $args );
	}

	/**
	 * Of these picked leads, those whose customer (billing id, else e-mail) is pending in another filed, open group, or was
	 * given out by another search within the cooldown: lead id => that group's number, 0 for the cooldown. A Privacy View
	 * account's test groups do not count.
	 *
	 * @param array<int,array> $rows lead id => its row
	 * @return array<int,int>
	 */
	private static function already_elsewhere( int $batch_id, array $rows ): array {
		global $wpdb;
		$cids = array();
		$ems  = array();
		foreach ( $rows as $id => $r ) {
			$cid = trim( (string) ( $r['freshbooks_client_id'] ?? '' ) );
			$em  = strtolower( trim( (string) ( $r['email'] ?? '' ) ) );
			if ( '' !== $cid ) {
				$cids[ $cid ][] = (int) $id;
			} elseif ( '' !== $em ) {
				$ems[ $em ][] = (int) $id;
			}
		}
		if ( ! $cids && ! $ems ) {
			return array();
		}
		$out = array();
		$put = function ( $cid, $em, int $group ) use ( &$out, $cids, $ems ) {
			foreach ( array_merge( $cids[ (string) $cid ] ?? array(), $ems[ strtolower( (string) $em ) ] ?? array() ) as $lid ) {
				$out[ $lid ] = $out[ $lid ] ?? $group;
			}
		};
		list( $match, $margs ) = self::customer_match( 'l.', array_keys( $cids ), array_keys( $ems ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $match is customer_match()'s: fixed column names and %s placeholders, its values are in $margs
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT l.batch_id, l.freshbooks_client_id AS cid, LOWER(l.email) AS em
			 FROM {$wpdb->prefix}zl_leads l INNER JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			 WHERE b.id <> %d AND b.filed_at IS NOT NULL AND b.closed_at IS NULL AND b.pv_test = 0 AND l.contact_status = 'pending' AND {$match}
			 ORDER BY b.filed_at ASC, b.id ASC LIMIT %d", ...array_merge( array( $batch_id ), $margs, array( self::PICK_MAX ) ) ), ARRAY_A ) as $r ) {
			$put( $r['cid'], $r['em'], (int) $r['batch_id'] );
		}
		list( $match, $margs ) = self::customer_match( '', array_keys( $cids ), array_keys( $ems ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT freshbooks_client_id AS cid, LOWER(email) AS em FROM {$wpdb->prefix}zl_lead_history
			 WHERE last_generated_at >= %s AND last_batch_id <> %d AND {$match} LIMIT %d",
			...array_merge( array( self::cooldown_cutoff(), $batch_id ), $margs, array( self::PICK_MAX ) ) ), ARRAY_A ) as $r ) {
			$put( $r['cid'], $r['em'], 0 );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $out;
	}

	/** The start of the cooldown (the app's setting), UTC. */
	private static function cooldown_cutoff(): string {
		return gmdate( 'Y-m-d H:i:s', self::now() - max( 0, (int) get_option( 'zl_cooldown_days', 90 ) ) * DAY_IN_SECONDS );
	}

	/**
	 * The lead history (the cooldown) for the filed leads: what ZL_Lead_Generator::update_lead_history() writes, for all of
	 * them at once. A lead with no billing id is not written: it would be one row for every such lead.
	 */
	private static function write_history( int $batch_id, array $ids, string $now ): void {
		global $wpdb;
		$seen = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT freshbooks_client_id, email FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
				$batch_id, ...$chunk ), ARRAY_A );
			foreach ( self::must( is_array( $rows ) ? $rows : false ) as $r ) {
				$cid = trim( (string) ( $r['freshbooks_client_id'] ?? '' ) );
				if ( '' !== $cid && ! isset( $seen[ $cid ] ) ) {
					$seen[ $cid ] = (string) ( $r['email'] ?? '' );
				}
			}
		}
		foreach ( array_chunk( $seen, 100, true ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $cid => $email ) {
				$vals[] = '(%s, %s, %s, %d, 1)';
				array_push( $args, (string) $cid, $email, $now, $batch_id );
			}
			$vals = implode( ', ', $vals );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vals is one fixed "(%s, %s, %s, %d, 1)" per row
			self::must( $wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->prefix}zl_lead_history (freshbooks_client_id, email, last_generated_at, last_batch_id, times_generated)
				 VALUES {$vals}
				 ON DUPLICATE KEY UPDATE last_generated_at = VALUES(last_generated_at), last_batch_id = VALUES(last_batch_id),
				        times_generated = times_generated + 1, email = VALUES(email)",
				...$args ) ) );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}
	}

	/* ─────────────────────────────── events ─────────────────────────────── */

	/**
	 * Which CRM state a new event of this batch gets: '' when the batch is not a group (or the event is the group's own),
	 * 'skip' for a Privacy View account's test and for what is never posted, else 'queued'.
	 */
	public static function event_state( array $batch, string $kind, int $lead_id = 1 ): string {
		if ( empty( $batch['filed_at'] ) || $lead_id <= 0 ) {
			return '';
		}
		if ( self::is_account_row( $batch ) ) {
			return 'skip';
		}
		return in_array( $kind, self::LOCAL_KINDS, true ) ? 'skip' : 'queued';
	}

	/**
	 * Does this event's CRM line mark the lead Open, as a contact does? A contact, an email, and a call that reached someone
	 * (its stored outcome, never its words); never an unanswered or wrong-number call, nor anything else.
	 */
	public static function nudges( string $kind, string $outcome = '' ): bool {
		if ( in_array( $kind, array( 'contacted', 'emailed' ), true ) ) {
			return true;
		}
		return 'called' === $kind && in_array( $outcome, self::REACHED, true );
	}

	/** Many events, a hundred to a statement: rows of [lead_id, batch_id, at, actor_id, kind, detail, ns_state]. How many were written. */
	public static function insert_events( array $rows ): int {
		global $wpdb;
		$n = 0;
		foreach ( array_chunk( $rows, 100 ) as $chunk ) {
			$vals = array();
			$args = array();
			foreach ( $chunk as $r ) {
				$kind  = (string) ( $r[4] ?? '' );
				$state = (string) ( $r[6] ?? '' );
				if ( ! in_array( $kind, self::KINDS, true ) || ! in_array( $state, self::EVENT_STATES, true ) ) {
					continue;
				}
				$vals[] = '(%d, %d, %s, %d, %s, %s, %s)';
				array_push( $args, (int) $r[0], (int) $r[1], (string) $r[2], (int) $r[3], $kind, self::cut( (string) $r[5], 500 ), $state );
			}
			if ( $vals ) {
				$vals = implode( ', ', $vals );
				$n   += (int) $wpdb->query( $wpdb->prepare(
					"INSERT INTO {$wpdb->prefix}zl_lead_events (lead_id, batch_id, at, actor_id, kind, detail, ns_state) VALUES {$vals}", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $vals is one fixed group of placeholders per row
					...$args ) );
			}
		}
		return $n;
	}

	/**
	 * Write one event; its CRM state comes from the batch unless given. $outcome is a call's (ZL_Lead_Calls::OUTCOMES' keys).
	 *
	 * @return int its id, 0 when it was not written
	 */
	public static function record( int $lead_id, int $batch_id, int $actor, string $kind, string $detail, ?string $ns_state = null, ?array $batch = null, string $outcome = '' ): int {
		global $wpdb;
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return 0;
		}
		if ( null === $ns_state ) {
			$batch    = $batch ?? self::batch( $batch_id );
			$ns_state = is_array( $batch ) ? self::event_state( $batch, $kind, $lead_id ) : '';
		}
		$ok = $wpdb->insert(
			$wpdb->prefix . 'zl_lead_events',
			array(
				'lead_id'  => $lead_id,
				'batch_id' => $batch_id,
				'at'       => self::now_utc(),
				'actor_id' => $actor,
				'kind'     => $kind,
				'detail'   => self::cut( $detail, 500 ),
				'ns_state' => in_array( $ns_state, self::EVENT_STATES, true ) ? $ns_state : '',
				'outcome'  => substr( (string) preg_replace( '/[^a-z_]/', '', strtolower( $outcome ) ), 0, 16 ),
			),
			array( '%d', '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * After a lead's contact status was saved (ZL_Dashboard::apply_contact_status(), the one status routine): its event
	 * (contacted, skipped, reopened, or a note when only the note changed), the group's own close or reopen, and the drain.
	 *
	 * With $kind 'emailed' or 'called' and its $detail, that event is written INSTEAD of the default one, whatever the status
	 * did, so the CRM gets one line per action, never two.
	 *
	 * @param array $before the lead's row as it was
	 * @return array {grouped: is the lead in a group (its CRM line then comes from the drain), account: is it a Privacy View
	 *               account's test (nothing goes to the CRM), group: 'closed' / 'reopened' / ''}
	 */
	public static function on_status_change( array $before, string $status, string $notes, string $channel, int $actor, string $kind = '', string $detail = '', string $outcome = '' ): array {
		$batch_id = (int) ( $before['batch_id'] ?? 0 );
		$lead_id  = (int) ( $before['id'] ?? 0 );
		$b        = self::batch( $batch_id ) ?? array( 'id' => $batch_id, 'pv_test' => 0 );
		$out      = array( 'grouped' => ! empty( $b['filed_at'] ), 'account' => self::is_account_row( $b ), 'group' => '' );
		$prev     = (string) ( $before['contact_status'] ?? 'pending' );
		$by       = self::name_of( $actor );
		$note     = self::cut( $notes, 300 );
		$given    = in_array( $kind, array( 'emailed', 'called' ), true ) && '' !== trim( $detail );
		if ( ! $given ) {
			$kind   = '';
			$detail = '';
			if ( $status !== $prev ) {
				if ( 'contacted' === $status ) {
					$kind   = 'contacted';
					$detail = 'email' === $channel
						/* translators: %s: a person */
						? sprintf( __( 'Contacted by email by %s', 'zorderz' ), $by )
						/* translators: %s: a person */
						: sprintf( __( 'Contacted by phone by %s', 'zorderz' ), $by );
				} elseif ( 'skipped' === $status ) {
					$kind = 'skipped';
					/* translators: %s: a person */
					$detail = sprintf( __( 'Skipped by %s', 'zorderz' ), $by );
				} elseif ( 'pending' === $status ) {
					$kind = 'reopened';
					/* translators: %s: a person */
					$detail = sprintf( __( 'Reopened by %s', 'zorderz' ), $by );
				}
				if ( '' !== $note && in_array( $kind, array( 'contacted', 'skipped' ), true ) ) {
					$detail .= ': ' . $note;
				}
			} elseif ( '' !== $note && trim( $notes ) !== trim( (string) ( $before['contact_notes'] ?? '' ) ) ) {
				$kind = 'note';
				/* translators: %s: a person; the note itself follows */
				$detail = sprintf( __( 'Note by %s', 'zorderz' ), $by ) . ': ' . $note;
			}
		}
		$queued = false;
		if ( '' !== $kind && $lead_id > 0 ) {
			$state  = self::event_state( $b, $kind, $lead_id );
			$queued = 'queued' === $state;
			self::record( $lead_id, $batch_id, $actor, $kind, $detail, $state, null, $given ? $outcome : '' );
		}
		if ( $out['grouped'] ) {
			// A closed group reopens only when a lead MOVES back to pending, never on a note.
			$out['group'] = self::sync_closed( $batch_id, 'pending' === $status && 'pending' !== $prev );
		}
		if ( $queued ) {
			self::kick();
		}
		return $out;
	}

	/**
	 * After leads were (re)assigned: one event each. $before: lead id => {batch_id, assigned_user_id} as they were.
	 */
	public static function on_assign( array $before, int $assignee, int $actor ): void {
		global $wpdb;
		$bids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $before, 'batch_id' ) ) ) ) );
		if ( ! $bids ) {
			return;
		}
		$batches = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id, filed_at, pv_test FROM {$wpdb->prefix}zl_batches WHERE id IN (" . implode( ',', array_fill( 0, count( $bids ), '%d' ) ) . ')', ...$bids ), ARRAY_A ) as $b ) {
			$batches[ (int) $b['id'] ] = $b;
		}
		$now  = self::now_utc();
		$by   = self::name_of( $actor );
		$to   = $assignee > 0 ? self::name_of( $assignee ) : '';
		$rows = array();
		$kick = false;
		foreach ( $before as $lid => $r ) {
			$old = (int) ( $r['assigned_user_id'] ?? 0 );
			if ( $old === $assignee ) {
				continue;
			}
			$bid  = (int) ( $r['batch_id'] ?? 0 );
			$kind = ( $assignee <= 0 || $old > 0 ) ? 'reassigned' : 'assigned';
			if ( $assignee <= 0 ) {
				/* translators: 1: who had the lead, 2: who took it away */
				$detail = sprintf( __( 'Unassigned from %1$s by %2$s', 'zorderz' ), self::name_of( $old ), $by );
			} else {
				$detail = $old > 0 ? self::line_reassigned( self::name_of( $old ), $to, $by ) : self::line_assigned( $to, $by );
			}
			$state  = isset( $batches[ $bid ] ) ? self::event_state( $batches[ $bid ], $kind, (int) $lid ) : '';
			$kick   = $kick || 'queued' === $state;
			$rows[] = array( (int) $lid, $bid, $now, $actor, $kind, $detail, $state );
		}
		self::insert_events( $rows );
		if ( $kick ) {
			self::kick();
		}
	}

	/**
	 * The SQL condition (it begins with " AND ") that keeps a count or a list to real work: no dropped lead, no Privacy View
	 * account's test, and no untouched candidate of a search that still waits to be picked and filed. A search from before lead
	 * groups does not know who ran it (created_by), and its leads count as they always did.
	 *
	 * @param string $l the alias of the leads table in the caller's statement
	 */
	public static function work_sql( string $l ): string {
		global $wpdb;
		$l = (string) preg_replace( '/[^A-Za-z0-9_]/', '', $l );
		return " AND {$l}.contact_status <> 'dropped' AND NOT EXISTS (
			SELECT 1 FROM {$wpdb->prefix}zl_batches bw WHERE bw.id = {$l}.batch_id AND ( bw.pv_test > 0
				OR ( bw.created_by > 0 AND bw.filed_at IS NULL AND {$l}.contact_status = 'pending' AND COALESCE( {$l}.assigned_user_id, 0 ) = 0 ) ) )";
	}

	/* ─────────────────────────────── counts, close and reopen ─────────────────────────────── */

	/** A group's counts from the leads that were picked. */
	public static function counts( int $batch_id ): array {
		global $wpdb;
		$r = $wpdb->get_row( $wpdb->prepare(
			"SELECT COUNT(*) AS total,
			        COALESCE(SUM(contact_status = 'pending'), 0) AS open_n,
			        COALESCE(SUM(contact_status = 'contacted'), 0) AS contacted_n,
			        COALESCE(SUM(contact_status = 'skipped'), 0) AS skipped_n
			 FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND contact_status <> 'dropped'", $batch_id ), ARRAY_A );
		return array(
			'total'     => (int) ( $r['total'] ?? 0 ),
			'open'      => (int) ( $r['open_n'] ?? 0 ),
			'contacted' => (int) ( $r['contacted_n'] ?? 0 ),
			'skipped'   => (int) ( $r['skipped_n'] ?? 0 ),
		);
	}

	/**
	 * A group closes itself when its last open lead is dealt with, and reopens when a lead goes back to pending.
	 *
	 * @param bool $moved_to_pending a lead's status changed to pending just now
	 * @return string 'closed', 'reopened' or ''
	 */
	public static function sync_closed( int $batch_id, bool $moved_to_pending ): string {
		global $wpdb;
		$b = self::batch( $batch_id );
		if ( ! $b || empty( $b['filed_at'] ) ) {
			return '';
		}
		$open = self::counts( $batch_id )['open'];
		if ( 0 === $open && empty( $b['closed_at'] ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET closed_at = %s WHERE id = %d AND closed_at IS NULL", self::now_utc(), $batch_id ) );
			return 'closed';
		}
		if ( $open > 0 && $moved_to_pending && ! empty( $b['closed_at'] ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET closed_at = NULL WHERE id = %d", $batch_id ) );
			return 'reopened';
		}
		return '';
	}

	/* ─────────────────────────────── who may see, file and delete ─────────────────────────────── */

	/** How many of this batch's leads are $uid's. */
	private static function own_leads( int $batch_id, int $uid ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND assigned_user_id = %d AND contact_status <> 'dropped'", $batch_id, $uid ) );
	}

	/**
	 * Who sees a group: 'all' (a lead admin, its owner, whoever ran the search), 'own_leads' (someone with leads in it: those
	 * only), '' (anyone else; the shared device always). A Privacy View account: its own test groups only, whatever its role.
	 *
	 * @param array $group the row; it may carry 'mine_n' (the viewer's leads in it) to save the count
	 */
	public static function can_see( array $group, int $viewer ): string {
		$gid = (int) ( $group['id'] ?? 0 );
		if ( $viewer <= 0 || $gid <= 0 || self::is_kiosk( $viewer ) ) {
			return '';
		}
		if ( self::pv_on( $viewer ) ) {
			return self::pv_own( $group, $viewer ) ? 'all' : '';
		}
		if ( self::is_admin( $viewer ) || (int) ( $group['owner_user_id'] ?? 0 ) === $viewer || (int) ( $group['created_by'] ?? 0 ) === $viewer ) {
			return 'all';
		}
		$mine = array_key_exists( 'mine_n', $group ) ? (int) $group['mine_n'] : self::own_leads( $gid, $viewer );
		return $mine > 0 ? 'own_leads' : '';
	}

	/**
	 * May $viewer open this batch's leads, or follow its progress? A filed group: as can_see(). A search not filed yet: a lead
	 * admin, whoever ran it, the salesperson it was run for and, with $assigned_ok, someone with leads of it (theirs only).
	 *
	 * @return string 'all', 'own_leads' or ''
	 */
	public static function batch_view( array $b, int $viewer, bool $assigned_ok = false ): string {
		$bid = (int) ( $b['id'] ?? 0 );
		if ( $viewer <= 0 || $bid <= 0 || self::is_kiosk( $viewer ) ) {
			return '';
		}
		if ( self::pv_on( $viewer ) ) {
			return self::pv_own( $b, $viewer ) ? 'all' : '';
		}
		if ( ! empty( $b['filed_at'] ) ) {
			return self::can_see( $b, $viewer );
		}
		if ( self::is_admin( $viewer ) || (int) ( $b['created_by'] ?? 0 ) === $viewer || self::is_own_code( $b, $viewer ) ) {
			return 'all';
		}
		return $assigned_ok && self::own_leads( $bid, $viewer ) > 0 ? 'own_leads' : '';
	}

	/**
	 * May $uid see this one lead, with its notes and whom it was forwarded to? A lead admin; whoever has it; whoever sees its
	 * whole search or group. Never the shared device; a Privacy View account: a lead of its own tests.
	 */
	public static function may_see_lead( int $lead_id, int $uid ): bool {
		global $wpdb;
		if ( $lead_id <= 0 || $uid <= 0 || self::is_kiosk( $uid ) ) {
			return false;
		}
		$l = $wpdb->get_row( $wpdb->prepare( "SELECT batch_id, assigned_user_id FROM {$wpdb->prefix}zl_leads WHERE id = %d", $lead_id ), ARRAY_A );
		if ( ! is_array( $l ) ) {
			return false;
		}
		if ( ! self::pv_on( $uid ) && ( self::is_admin( $uid ) || (int) $l['assigned_user_id'] === $uid ) ) {
			return true;
		}
		$b = self::batch( (int) $l['batch_id'] );
		return $b && 'all' === self::batch_view( $b, $uid );
	}

	/**
	 * May $uid file this finished search? A lead admin: any. Anyone else: one they ran, or one run for their own salesperson
	 * code, and only to themselves (the handler holds that). A Privacy View account: its own test.
	 */
	public static function may_file( array $b, int $uid ): bool {
		if ( $uid <= 0 || ! empty( $b['filed_at'] ) || 'complete' !== (string) ( $b['status'] ?? '' ) || self::is_kiosk( $uid ) ) {
			return false;
		}
		if ( self::pv_on( $uid ) ) {
			return self::pv_own( $b, $uid );
		}
		return self::is_admin( $uid ) || (int) ( $b['created_by'] ?? 0 ) === $uid || self::owns_code_exactly( $b, $uid );
	}

	/** May $uid delete this batch? A group: its owner or a lead admin. A search not filed: as may_file(). Never one still running. */
	public static function may_delete( array $b, int $uid ): bool {
		if ( $uid <= 0 || self::is_kiosk( $uid ) || self::is_running( $b ) ) {
			return false;
		}
		if ( self::pv_on( $uid ) ) {
			return self::pv_own( $b, $uid );
		}
		if ( self::is_admin( $uid ) ) {
			return true;
		}
		if ( ! empty( $b['filed_at'] ) ) {
			return (int) ( $b['owner_user_id'] ?? 0 ) === $uid;
		}
		return (int) ( $b['created_by'] ?? 0 ) === $uid || self::owns_code_exactly( $b, $uid );
	}

	/** Is this search still at work? */
	public static function is_running( array $b ): bool {
		return in_array( (string) ( $b['status'] ?? '' ), array( 'running', 'generating', 'in_progress' ), true );
	}

	/**
	 * The salesperson code the batch list scopes $uid by, '' when there is none. For READING only: its rule also matches login
	 * and display names, which people can change.
	 */
	public static function own_code( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		if ( ! array_key_exists( $uid, self::$codes ) ) {
			$code = class_exists( 'ZL_Lead_Interaction' ) ? (string) ZL_Lead_Interaction::resolve_salesperson_code( $uid ) : (string) get_user_meta( $uid, 'zl_salesperson_code', true );
			if ( '' === $code ) {
				$code = (string) get_user_meta( $uid, 'zdz_salesperson_initials', true );
			}
			self::$codes[ $uid ] = trim( $code );
		}
		return self::$codes[ $uid ];
	}

	/** Is this a search the batch list shows $uid as run for them? For reading only. Never one run for everybody. */
	public static function is_own_code( array $b, int $uid ): bool {
		$code = self::own_code( $uid );
		$at   = trim( (string) ( $b['assigned_to'] ?? '' ) );
		return '' !== $code && 0 !== strcasecmp( $code, '_ALL_' ) && '' !== $at && 0 === strcasecmp( $at, $code );
	}

	/**
	 * Was this search run for $uid by the exact rule: the code on their own account? This is what filing and deleting ask,
	 * because nobody can give themselves a code by changing their display name.
	 */
	public static function owns_code_exactly( array $b, int $uid ): bool {
		$at = trim( (string) ( $b['assigned_to'] ?? '' ) );
		if ( $uid <= 0 || '' === $at || 0 === strcasecmp( $at, '_ALL_' ) ) {
			return false;
		}
		if ( self::user_of_code( $at ) === $uid ) {
			return true;
		}
		$mine = self::exact_code( $uid );
		return '' !== $mine && 0 === strcasecmp( $mine, $at );
	}

	/** The salesperson code that is $uid's by the exact rule (on their account, and it resolves to them), or ''. */
	public static function exact_code( int $uid ): string {
		if ( $uid <= 0 ) {
			return '';
		}
		foreach ( array( 'zl_salesperson_code', 'zdz_salesperson_initials', 'zdz_party_code' ) as $k ) {
			$c = trim( (string) get_user_meta( $uid, $k, true ) );
			if ( '' !== $c && 0 !== strcasecmp( $c, '_ALL_' ) && self::user_of_code( $c ) === $uid ) {
				return $c;
			}
		}
		return '';
	}

	/** Whose salesperson code this is by the exact rule, 0 when it is nobody's. Kept for this request: a list asks it per row. */
	public static function user_of_code( string $code ): int {
		if ( ! array_key_exists( $code, self::$code_users ) ) {
			self::$code_users[ $code ] = class_exists( 'ZL_Lead_Assignment' ) ? ZL_Lead_Assignment::resolve_code_to_user( $code, true ) : 0;
		}
		return self::$code_users[ $code ];
	}

	/**
	 * Who a finished search for this salesperson code is filed to: the person with the code on their account; else, where the
	 * roster is the team itself (no salespeople list was set up, so a code is a person's initials), the one person who has them.
	 *
	 * @return int 0 when nobody has it, more than one does, or that person does not use the app
	 */
	public static function person_for_code( string $code ): int {
		$uid = self::user_of_code( $code );
		if ( $uid <= 0 && class_exists( 'ZDZ_Party' ) && in_array( get_option( 'zl_salespeople', '' ), array( '', '[]', array() ), true ) ) {
			$hits = array();
			foreach ( (array) ZDZ_Party::selectable_people() as $p ) {
				if ( 0 === strcasecmp( (string) ( $p['initials'] ?? '' ), $code ) ) {
					$hits[] = (int) $p['id'];
				}
			}
			$uid = 1 === count( $hits ) ? $hits[0] : 0;
		}
		return $uid > 0 && self::app_user( $uid ) ? $uid : 0;
	}

	/* ─────────────────────────────── reading groups ─────────────────────────────── */

	/**
	 * Filed groups with their counts, in one statement: open before closed, newest first.
	 *
	 * @param string $where SQL that narrows them, written by this class, with placeholders for $args
	 * @param int    $uid   whose own counts ride along (mine_*)
	 */
	public static function query_groups( string $where, array $args, int $uid, int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where is fixed SQL from this class; every value in it is a placeholder with its argument in $args
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.id, b.batch_tag, b.status, b.is_test, b.assigned_to, b.premise, b.created_by, b.owner_user_id, b.filed_at, b.filed_by,
			        b.closed_at, b.created_at, b.pv_test,
			        COUNT(l.id) AS total,
			        COALESCE(SUM(l.contact_status = 'pending'), 0) AS open_n,
			        COALESCE(SUM(l.contact_status = 'contacted'), 0) AS contacted_n,
			        COALESCE(SUM(l.contact_status = 'skipped'), 0) AS skipped_n,
			        COALESCE(SUM(l.assigned_user_id = %d), 0) AS mine_n,
			        COALESCE(SUM(l.assigned_user_id = %d AND l.contact_status = 'pending'), 0) AS mine_open,
			        COALESCE(SUM(l.assigned_user_id = %d AND l.contact_status = 'contacted'), 0) AS mine_contacted,
			        COALESCE(SUM(l.assigned_user_id = %d AND l.contact_status = 'skipped'), 0) AS mine_skipped
			 FROM {$wpdb->prefix}zl_batches b
			 LEFT JOIN {$wpdb->prefix}zl_leads l ON l.batch_id = b.id AND l.contact_status <> 'dropped'
			 WHERE b.filed_at IS NOT NULL AND ( {$where} )
			 GROUP BY b.id
			 ORDER BY ( b.closed_at IS NOT NULL ) ASC, b.filed_at DESC, b.id DESC
			 LIMIT %d",
			$uid, $uid, $uid, $uid, ...array_merge( $args, array( max( 1, $limit ) ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/** One filed group (as query_groups() reads it), or null. */
	public static function get_group( int $gid, int $uid ): ?array {
		$rows = $gid > 0 ? self::query_groups( 'b.id = %d', array( $gid ), $uid, 1 ) : array();
		return $rows ? $rows[0] : null;
	}

	/**
	 * A group as every list and answer sends it. 'own_leads': the viewer's counts only.
	 *
	 * @param array|null $how this group's counts from how_it_went(); adds 'how'
	 */
	public static function shape( array $r, string $view, ?array $how = null ): array {
		$own = 'own_leads' === $view;
		$out = array(
			'id'              => (int) $r['id'],
			'premise'         => self::premise_of( $r ),
			'is_test'         => (int) ( $r['is_test'] ?? 0 ),
			'created_by_name' => empty( $r['created_by'] ) ? '' : self::name_of( (int) $r['created_by'] ),
			'owner_user_id'   => (int) ( $r['owner_user_id'] ?? 0 ),
			'owner_name'      => empty( $r['owner_user_id'] ) ? '' : self::name_of( (int) $r['owner_user_id'] ),
			'filed_at'        => (string) ( $r['filed_at'] ?? '' ),
			'total'           => (int) ( $own ? ( $r['mine_n'] ?? 0 ) : ( $r['total'] ?? 0 ) ),
			'open'            => (int) ( $own ? ( $r['mine_open'] ?? 0 ) : ( $r['open_n'] ?? 0 ) ),
			'contacted'       => (int) ( $own ? ( $r['mine_contacted'] ?? 0 ) : ( $r['contacted_n'] ?? 0 ) ),
			'skipped'         => (int) ( $own ? ( $r['mine_skipped'] ?? 0 ) : ( $r['skipped_n'] ?? 0 ) ),
			'closed'          => ! empty( $r['closed_at'] ),
			'view'            => $view,
		);
		if ( null !== $how ) {
			$h            = $how[ $own ? 'mine' : 'all' ] ?? self::HOW_ZERO;
			$h['skipped'] = $out['skipped'];
			$h['text']    = self::how_text( $h );
			$out['how']   = $h;
		}
		return $out;
	}

	/**
	 * How each group went, per group id: {all: counts, mine: counts of the leads assigned to $uid}. Counted from the group's
	 * own leads: emailed = leads with an 'emailed' event; calls = 'called' events, and by their outcome; callbacks = leads with
	 * a call-back day today or later. Two statements, whatever the number of groups.
	 */
	public static function how_it_went( array $ids, int $uid ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$out = array();
		foreach ( $ids as $id ) {
			$out[ $id ] = array( 'all' => self::HOW_ZERO, 'mine' => self::HOW_ZERO );
		}
		if ( ! $ids ) {
			return $out;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.batch_id AS b, e.kind AS k, COALESCE( e.outcome, '' ) AS o, COUNT(*) AS n, COUNT( DISTINCT e.lead_id ) AS dl,
			        COALESCE( SUM( CASE WHEN l.assigned_user_id = %d THEN 1 ELSE 0 END ), 0 ) AS n_mine,
			        COUNT( DISTINCT CASE WHEN l.assigned_user_id = %d THEN e.lead_id END ) AS dl_mine
			 FROM {$wpdb->prefix}zl_lead_events e
			 INNER JOIN {$wpdb->prefix}zl_leads l ON l.id = e.lead_id AND l.contact_status <> 'dropped'
			 WHERE e.batch_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND e.kind IN ('emailed', 'called')
			 GROUP BY e.batch_id, e.kind, COALESCE( e.outcome, '' )", $uid, $uid, ...$ids ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$b = (int) $r['b'];
			if ( ! isset( $out[ $b ] ) ) {
				continue;
			}
			foreach ( array( 'all' => array( 'n', 'dl' ), 'mine' => array( 'n_mine', 'dl_mine' ) ) as $whose => $col ) {
				if ( 'emailed' === $r['k'] ) {
					$out[ $b ][ $whose ]['emailed'] += (int) $r[ $col[1] ];
					continue;
				}
				$out[ $b ][ $whose ]['calls'] += (int) $r[ $col[0] ];
				if ( in_array( (string) $r['o'], array( 'talked', 'left_message', 'no_answer', 'wrong_number' ), true ) ) {
					$out[ $b ][ $whose ][ (string) $r['o'] ] += (int) $r[ $col[0] ];
				}
			}
		}
		$today = class_exists( 'ZL_Lead_Calls' ) ? ZL_Lead_Calls::today() : gmdate( 'Y-m-d', self::now() );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT batch_id AS b, COUNT(*) AS n, COALESCE( SUM( CASE WHEN assigned_user_id = %d THEN 1 ELSE 0 END ), 0 ) AS n_mine
			 FROM {$wpdb->prefix}zl_leads
			 WHERE batch_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ") AND contact_status <> 'dropped' AND callback_on IS NOT NULL AND callback_on >= %s
			 GROUP BY batch_id", $uid, ...array_merge( $ids, array( $today ) ) ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$b = (int) $r['b'];
			if ( isset( $out[ $b ] ) ) {
				$out[ $b ]['all']['callbacks']  = (int) $r['n'];
				$out[ $b ]['mine']['callbacks'] = (int) $r['n_mine'];
			}
		}
		return $out;
	}

	/**
	 * Pure. The line those numbers make: "2 emailed · 3 calls (1 talked, 1 left a message, 1 no answer) · 1 skipped · 2 call-backs
	 * set"; "Nothing yet" when there is nothing.
	 */
	public static function how_text( array $h ): string {
		$n     = function ( $k ) use ( $h ) {
			return max( 0, (int) ( $h[ $k ] ?? 0 ) );
		};
		$parts = array();
		if ( $n( 'emailed' ) ) {
			/* translators: %d: how many leads were emailed */
			$parts[] = sprintf( _n( '%d emailed', '%d emailed', $n( 'emailed' ), 'zorderz' ), $n( 'emailed' ) );
		}
		if ( $n( 'calls' ) ) {
			$sub = array();
			if ( $n( 'talked' ) ) {
				/* translators: %d: calls in which they talked */
				$sub[] = sprintf( _n( '%d talked', '%d talked', $n( 'talked' ), 'zorderz' ), $n( 'talked' ) );
			}
			if ( $n( 'left_message' ) ) {
				/* translators: %d: calls that left a message */
				$sub[] = sprintf( _n( '%d left a message', '%d left messages', $n( 'left_message' ), 'zorderz' ), $n( 'left_message' ) );
			}
			if ( $n( 'no_answer' ) ) {
				/* translators: %d: calls nobody answered */
				$sub[] = sprintf( _n( '%d no answer', '%d no answer', $n( 'no_answer' ), 'zorderz' ), $n( 'no_answer' ) );
			}
			if ( $n( 'wrong_number' ) ) {
				/* translators: %d: calls to a wrong number */
				$sub[] = sprintf( _n( '%d wrong number', '%d wrong numbers', $n( 'wrong_number' ), 'zorderz' ), $n( 'wrong_number' ) );
			}
			/* translators: %d: how many calls */
			$parts[] = sprintf( _n( '%d call', '%d calls', $n( 'calls' ), 'zorderz' ), $n( 'calls' ) ) . ( $sub ? ' (' . implode( ', ', $sub ) . ')' : '' );
		}
		if ( $n( 'skipped' ) ) {
			/* translators: %d: how many leads were skipped */
			$parts[] = sprintf( _n( '%d skipped', '%d skipped', $n( 'skipped' ), 'zorderz' ), $n( 'skipped' ) );
		}
		if ( $n( 'callbacks' ) ) {
			/* translators: %d: how many leads have a day to call back */
			$parts[] = sprintf( _n( '%d call-back set', '%d call-backs set', $n( 'callbacks' ), 'zorderz' ), $n( 'callbacks' ) );
		}
		return $parts ? implode( ' · ', $parts ) : __( 'Nothing yet', 'zorderz' );
	}

	/** Read these people's names in one query, before a list says them. */
	private static function prime_users( array $ids ): void {
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		if ( $ids && function_exists( 'cache_users' ) ) {
			cache_users( $ids );
		}
	}

	/** The newest event of each of these leads: lead id => row. */
	public static function last_events( int $batch_id, array $lead_ids ): array {
		global $wpdb;
		$lead_ids = array_values( array_filter( array_map( 'intval', $lead_ids ) ) );
		if ( ! $lead_ids ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.lead_id, e.at, e.actor_id, e.kind, e.detail FROM {$wpdb->prefix}zl_lead_events e
			 INNER JOIN ( SELECT lead_id, MAX(id) AS mid FROM {$wpdb->prefix}zl_lead_events
			              WHERE batch_id = %d AND lead_id IN (" . implode( ',', array_fill( 0, count( $lead_ids ), '%d' ) ) . ') GROUP BY lead_id ) m
			   ON m.mid = e.id', $batch_id, ...$lead_ids ), ARRAY_A );
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['lead_id'] ] = $r;
		}
		return $out;
	}

	/* ─────────────────────────────── requests ─────────────────────────────── */

	/** Every handler's checks: the nonce, the right to use the app, a signed-in person who is not the shared device. Returns who. */
	private static function gate(): int {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( __( 'Not available to this account.', 'zorderz' ), 403 );
		}
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || self::is_kiosk( $uid ) ) {
			wp_send_json_error( __( 'Not available on the shared device.', 'zorderz' ), 403 );
		}
		if ( self::pv_on( $uid ) && ! self::pv_open( $uid ) ) {
			wp_send_json_error( __( 'Not available to this account.', 'zorderz' ), 403 );
		}
		return $uid;
	}

	/**
	 * zl_groups_list. scope 'mine' (the groups I own, whose search I ran, or have leads in) or 'all' (lead admins); user_id
	 * (lead admins: that person's). With the finished searches that wait to be filed.
	 */
	public static function ajax_groups_list(): void {
		global $wpdb;
		$uid   = self::gate();
		$scope = isset( $_POST['scope'] ) && is_string( $_POST['scope'] ) && 'all' === $_POST['scope'] ? 'all' : 'mine'; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- gate() checked the nonce; only compared with a fixed word
		$pv    = self::pv_on( $uid );
		$admin = ! $pv && self::is_admin( $uid );
		if ( 'all' === $scope && ! $admin ) {
			wp_send_json_error( __( 'Only a lead admin sees every group.', 'zorderz' ), 403 );
		}
		$target = $uid;
		$req    = self::post_id( 'user_id' );
		if ( null === $req ) {
			wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}
		if ( $req > 0 && $req !== $uid ) {
			if ( ! $admin ) {
				wp_send_json_error( __( 'You can see only your own groups.', 'zorderz' ), 403 );
			}
			$target = $req;
			$scope  = 'mine';
		}
		if ( $pv ) {
			$where = 'b.pv_test = %d';
			$args  = array( $uid );
		} elseif ( 'all' === $scope ) {
			$where = 'b.pv_test = 0';
			$args  = array();
		} else {
			$where = "b.pv_test = 0 AND ( b.owner_user_id = %d OR b.created_by = %d
				OR EXISTS ( SELECT 1 FROM {$wpdb->prefix}zl_leads lx WHERE lx.batch_id = b.id AND lx.assigned_user_id = %d AND lx.contact_status <> 'dropped' ) )";
			$args  = array( $target, $target, $target );
		}
		$rows = self::query_groups( $where, $args, $target, self::LIST_LIMIT );
		self::prime_users( array_merge( array_column( $rows, 'created_by' ), array_column( $rows, 'owner_user_id' ) ) );
		$how    = self::how_it_went( array_column( $rows, 'id' ), $target );
		$groups = array();
		foreach ( $rows as $r ) {
			$view = self::can_see( $r, $uid );   // the viewer's own right to each row, asked again
			if ( '' !== $view ) {
				$groups[] = self::shape( $r, $view, $how[ (int) $r['id'] ] ?? null );
			}
		}
		wp_send_json_success( array( 'groups' => $groups, 'unfiled' => self::unfiled( $uid, $pv, $admin ), 'scope' => $scope ) );
	}

	/**
	 * The finished searches that wait to be filed: a person's own (run by them, or for their code by the exact rule), a lead
	 * admin's everyone's. Only searches that know who ran them wait here; an older one is filed from the batch list.
	 */
	private static function unfiled( int $uid, bool $pv, bool $admin ): array {
		global $wpdb;
		if ( $pv ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, batch_tag, status, total_leads, created_at FROM {$wpdb->prefix}zl_batches
				 WHERE filed_at IS NULL AND status = 'complete' AND pv_test = %d ORDER BY created_at DESC, id DESC LIMIT %d", $uid, self::UNFILED_OWN ), ARRAY_A );
		} elseif ( $admin ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, batch_tag, status, total_leads, created_at FROM {$wpdb->prefix}zl_batches
				 WHERE filed_at IS NULL AND status = 'complete' AND pv_test = 0 AND created_by > 0 ORDER BY created_at DESC, id DESC LIMIT %d", self::UNFILED_ADMIN ), ARRAY_A );
		} else {
			$code = self::exact_code( $uid );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, batch_tag, status, total_leads, created_at FROM {$wpdb->prefix}zl_batches
				 WHERE filed_at IS NULL AND status = 'complete' AND pv_test = 0 AND created_by > 0 AND ( created_by = %d OR ( %s <> '' AND assigned_to = %s ) )
				 ORDER BY created_at DESC, id DESC LIMIT %d", $uid, $code, $code, self::UNFILED_OWN ), ARRAY_A );
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array(
				'id'          => (int) $r['id'],
				'batch_tag'   => (string) $r['batch_tag'],
				'status'      => (string) $r['status'],
				'total_leads' => (int) $r['total_leads'],
				'created_at'  => (string) $r['created_at'],
			);
		}
		return $out;
	}

	/**
	 * zl_group_leads: one group's leads as zl_get_batch_leads gives them, plus who has each and its last event. Pending first.
	 * Someone with only some leads in it gets only theirs.
	 */
	public static function ajax_group_leads(): void {
		global $wpdb;
		$uid  = self::gate();
		$gid  = (int) self::post_id( 'group_id' );
		$r    = self::get_group( $gid, $uid );
		$view = $r ? self::can_see( $r, $uid ) : '';
		if ( ! $r || '' === $view ) {
			wp_send_json_error( __( 'That group is not one you can open.', 'zorderz' ), 403 );
		}
		$leads = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_leads
			 WHERE batch_id = %d AND contact_status <> 'dropped' AND ( %d = 1 OR assigned_user_id = %d )
			 ORDER BY ( contact_status <> 'pending' ) ASC, score DESC, id ASC LIMIT %d", $gid, 'all' === $view ? 1 : 0, $uid, self::LEADS_LIMIT ), ARRAY_A );
		$leads = ZL_Dashboard::with_no_email( is_array( $leads ) ? $leads : array(), $uid );
		$last  = self::last_events( $gid, array_column( $leads, 'id' ) );
		self::prime_users( array_merge( array_column( $leads, 'assigned_user_id' ), array_column( $last, 'actor_id' ) ) );
		foreach ( $leads as &$l ) {
			$l                     = ZL_Dashboard::lead_for_viewer( $l, $r );
			$a                     = (int) ( $l['assigned_user_id'] ?? 0 );
			$l['assigned_user_id'] = $a;
			$l['assigned_name']    = $a > 0 ? self::name_of( $a ) : '';
			$e                     = $last[ (int) $l['id'] ] ?? null;
			$l['last_event']       = $e ? array( 'at' => (string) $e['at'], 'actor_name' => self::name_of( (int) $e['actor_id'] ), 'detail' => (string) $e['detail'] ) : null;
		}
		unset( $l );
		$how = self::how_it_went( array( $gid ), $uid );
		wp_send_json_success( array( 'group' => self::shape( $r, $view, $how[ $gid ] ?? null ), 'leads' => $leads ) );
	}

	/**
	 * zl_file_group: batch_id, lead_ids (a JSON list of whole numbers), premise, owner_user_id. A lead admin files any finished
	 * search, to anyone who uses the app; anyone else only their own, and only to themselves.
	 */
	public static function ajax_file_group(): void {
		$uid   = self::gate();
		$bid   = self::post_id( 'batch_id' );
		$owner = self::post_id( 'owner_user_id' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- gate() checked the nonce
		$ids   = isset( $_POST['lead_ids'] ) && is_string( $_POST['lead_ids'] ) ? self::parse_ids( wp_unslash( $_POST['lead_ids'] ) ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_ids() accepts a list of whole numbers and nothing else
		$prem  = isset( $_POST['premise'] ) && is_string( $_POST['premise'] ) ? sanitize_text_field( wp_unslash( $_POST['premise'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null === $bid || null === $owner ) {
			wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}
		if ( null === $ids ) {
			wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}
		$owner = $owner > 0 ? $owner : $uid;
		$b     = self::batch( $bid );
		if ( ! $b ) {
			wp_send_json_error( __( 'That search is not there any more.', 'zorderz' ) );
		}
		if ( self::pv_on( $uid ) ) {
			if ( ! self::pv_own( $b, $uid ) || ! self::pv_pair( $owner, $uid ) ) {
				wp_send_json_error( __( 'This account works only with its own test searches.', 'zorderz' ), 403 );
			}
		} elseif ( ! self::is_admin( $uid ) ) {
			if ( (int) ( $b['created_by'] ?? 0 ) !== $uid && ! ( empty( $b['filed_at'] ) && self::owns_code_exactly( $b, $uid ) ) ) {
				wp_send_json_error( __( 'You can file only your own searches.', 'zorderz' ), 403 );
			}
			if ( $owner !== $uid ) {
				wp_send_json_error( __( 'You can file a search only to yourself.', 'zorderz' ), 403 );
			}
		}
		$res = self::file( $bid, $ids, $prem, $owner, $uid );
		if ( isset( $res['error'] ) ) {
			wp_send_json_error( empty( $res['filed'] ) ? $res['error'] : array( 'message' => $res['error'], 'filed' => true ) );
		}
		function_exists( 'zl_usage' ) && zl_usage( 'leads_assigned' );
		wp_send_json_success( $res );
	}

	/**
	 * zl_group_update: group_id and any of premise (its owner or a lead admin), owner_user_id (a lead admin: every pending lead
	 * the old owner has in it moves too, each with an event), group_state 'open' / 'closed' (its owner or a lead admin). Every
	 * change is checked before any is made, and they are made together or not at all.
	 */
	public static function ajax_group_update(): void {
		global $wpdb;
		$uid  = self::gate();
		$gid  = self::post_id( 'group_id' );
		$want = self::post_id( 'owner_user_id' );
		if ( null === $gid || null === $want ) {
			wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}
		$r = self::get_group( $gid, $uid );
		if ( ! $r || 'all' !== self::can_see( $r, $uid ) ) {
			wp_send_json_error( __( 'That group is not one you can change.', 'zorderz' ), 403 );
		}
		$pv    = self::pv_on( $uid );
		$admin = ! $pv && self::is_admin( $uid );
		$owner = (int) ( $r['owner_user_id'] ?? 0 );
		$may   = $admin || $pv || $owner === $uid;   // a Privacy View account got here only with its own test group

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- gate() checked the nonce
		$rename = null;
		if ( isset( $_POST['premise'] ) ) {
			$p = is_string( $_POST['premise'] ) ? self::clean_premise( sanitize_text_field( wp_unslash( $_POST['premise'] ) ) ) : '';
			if ( '' === $p ) {
				wp_send_json_error( __( 'Give the group a name.', 'zorderz' ) );
			}
			if ( $p !== (string) $r['premise'] ) {
				if ( ! $may ) {
					wp_send_json_error( __( 'Only its owner or a lead admin can rename a group.', 'zorderz' ), 403 );
				}
				$rename = $p;
			}
		}
		$move = 0;
		if ( $want > 0 && $want !== $owner ) {
			if ( ! $admin && ! $pv ) {
				wp_send_json_error( __( 'Only a lead admin can reassign a group.', 'zorderz' ), 403 );
			}
			if ( $pv && ! self::pv_pair( $want, $uid ) ) {
				wp_send_json_error( __( 'This account works only with its own test searches.', 'zorderz' ), 403 );
			}
			if ( ! self::app_user( $want, $pv && $want === $uid ? $uid : 0 ) ) {
				wp_send_json_error( __( 'Pick someone who uses the app.', 'zorderz' ) );
			}
			$move = $want;
		}
		$state = null;
		if ( isset( $_POST['group_state'] ) && '' !== $_POST['group_state'] ) {
			$state = is_string( $_POST['group_state'] ) ? sanitize_key( wp_unslash( $_POST['group_state'] ) ) : '';
			if ( ! in_array( $state, array( 'open', 'closed' ), true ) ) {
				wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
			}
			if ( ( 'closed' === $state ) === ! empty( $r['closed_at'] ) ) {
				$state = null;   // it is so already
			} elseif ( ! $may ) {
				wp_send_json_error( __( 'Only its owner or a lead admin can close or reopen a group.', 'zorderz' ), 403 );
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( null === $rename && 0 === $move && null === $state ) {
			wp_send_json_success( self::shape( $r, 'all' ) );   // nothing to change: the group as it is
		}

		$now   = self::now_utc();
		$by    = self::name_of( $uid );
		$rows  = array();
		$kick  = false;
		$moved = array();
		$wpdb->query( 'START TRANSACTION' );
		try {
			if ( null !== $rename ) {
				self::must( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET premise = %s WHERE id = %d", $rename, $gid ) ) );
				/* translators: 1: the group's new name, 2: a person */
				$rows[] = array( 0, $gid, $now, $uid, 'note', sprintf( __( 'Renamed to "%1$s" by %2$s', 'zorderz' ), $rename, $by ), '' );
			}
			if ( $move > 0 ) {
				$moved = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
					"SELECT id FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND assigned_user_id = %d AND contact_status = 'pending' ORDER BY id ASC", $gid, $owner ) ) );
				self::must( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET owner_user_id = %d WHERE id = %d", $move, $gid ) ) );
				foreach ( array_chunk( $moved, 500 ) as $chunk ) {
					self::must( $wpdb->query( $wpdb->prepare(
						"UPDATE {$wpdb->prefix}zl_leads SET assigned_user_id = %d, assigned_by = %d, assigned_at = %s
						 WHERE batch_id = %d AND assigned_user_id = %d AND contact_status = 'pending' AND id IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
						$move, $uid, $now, $gid, $owner, ...$chunk ) ) );
				}
				$from = $owner > 0 ? self::name_of( $owner ) : __( 'nobody', 'zorderz' );
				$to   = self::name_of( $move );
				/* translators: 1: who had the group, 2: who has it now, 3: who moved it */
				$rows[] = array( 0, $gid, $now, $uid, 'reassigned', sprintf( __( 'Group reassigned from %1$s to %2$s by %3$s', 'zorderz' ), $from, $to, $by ), '' );
				$crm    = self::event_state( $r, 'reassigned' );
				$kick   = $moved && 'queued' === $crm;
				foreach ( $moved as $lid ) {
					$rows[] = array( $lid, $gid, $now, $uid, 'reassigned', self::line_reassigned( $from, $to, $by ), $crm );
				}
			}
			if ( 'closed' === $state ) {
				self::must( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET closed_at = %s WHERE id = %d AND closed_at IS NULL", $now, $gid ) ) );
				/* translators: %s: a person */
				$rows[] = array( 0, $gid, $now, $uid, 'note', sprintf( __( 'Group closed by %s', 'zorderz' ), $by ), '' );
			} elseif ( 'open' === $state ) {
				self::must( $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_batches SET closed_at = NULL WHERE id = %d", $gid ) ) );
				/* translators: %s: a person */
				$rows[] = array( 0, $gid, $now, $uid, 'reopened', sprintf( __( 'Group reopened by %s', 'zorderz' ), $by ), '' );
			}
			if ( self::insert_events( $rows ) !== count( $rows ) ) {
				throw new RuntimeException( 'the events were not all written' );
			}
			self::must( $wpdb->query( 'COMMIT' ) );
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			error_log( 'Zorderz Leads: changing group #' . $gid . ' failed and was undone.' );
			wp_send_json_error( __( 'The group could not be changed, so nothing was changed. Try again.', 'zorderz' ) );
		}
		if ( $move > 0 ) {
			do_action( 'zl_leads_assigned', $move, $moved );
			do_action( 'zl_lead_status_changed', $owner, 0, 'reassigned' );   // the old owner's counts too
		}
		if ( $kick ) {
			self::kick();
		}
		$after = self::get_group( $gid, $uid );
		wp_send_json_success( self::shape( $after ? $after : $r, 'all' ) );
	}

	/* ─────────────────────────────── My next, in Jobs ─────────────────────────────── */

	/** The step word this app draws on My next. */
	public static function jobs_steps( $steps ) {
		$steps = is_array( $steps ) ? $steps : array();
		if ( ! in_array( 'leads', $steps, true ) ) {
			$steps[] = 'leads';
		}
		return $steps;
	}

	/**
	 * One My next item per open group the person owns or has pending leads in, newest first. Nothing for the shared device, nor
	 * for a Privacy View account until the app is open to it (then its own test groups only, its words coded here).
	 */
	public static function jobs_items( $items, $uid ) {
		global $wpdb;
		$items = is_array( $items ) ? $items : array();
		$uid   = (int) $uid;
		$pv    = self::pv_on( $uid );
		if ( $uid <= 0 || self::is_kiosk( $uid ) || ( $pv && ! self::pv_open( $uid ) ) ) {
			return $items;
		}
		try {
			if ( $pv ) {
				$rows = self::query_groups( 'b.closed_at IS NULL AND b.pv_test = %d', array( $uid ), $uid, self::JOBS_LIMIT );
				if ( $rows && method_exists( 'ZL_Privacy_View', 'prime_names' ) ) {
					ZL_Privacy_View::prime_names( array_map( 'intval', array_column( $rows, 'id' ) ) );
				}
			} else {
				$rows = self::query_groups( "b.closed_at IS NULL AND b.pv_test = 0 AND ( b.owner_user_id = %d
					OR EXISTS ( SELECT 1 FROM {$wpdb->prefix}zl_leads lx WHERE lx.batch_id = b.id AND lx.assigned_user_id = %d AND lx.contact_status = 'pending' ) )",
					array( $uid, $uid ), $uid, self::JOBS_LIMIT );
			}
			foreach ( $rows as $r ) {
				$whole = $pv || (int) $r['owner_user_id'] === $uid;
				$open  = (int) ( $whole ? $r['open_n'] : $r['mine_open'] );
				if ( $open <= 0 ) {
					continue;
				}
				$id      = (int) $r['id'];
				$premise = self::premise_of( $r );
				if ( $pv ) {
					if ( ! method_exists( 'ZL_Privacy_View', 'text' ) || ! method_exists( 'ZL_Privacy_View', 'batch_names' ) ) {
						continue;   // its words could not be coded, so they are not sent
					}
					$premise = ZL_Privacy_View::text( $premise, ZL_Privacy_View::batch_names( $id ), method_exists( 'ZL_Privacy_View', 'typed' ) ? ZL_Privacy_View::typed( $id ) : array() );
				}
				$when    = (string) ( $r['filed_at'] ?? '' );
				$items[] = array(
					'key'     => 'leads:' . $id,
					'step'    => 'leads',
					'label'   => $pv ? mb_substr( $premise, 0, 200 ) : __( 'Contact the leads', 'zorderz' ),
					/* translators: 1: leads still to contact, 2: leads contacted */
					'why'     => sprintf( __( '%1$d to contact · %2$d done', 'zorderz' ), $open, (int) ( $whole ? $r['contacted_n'] : $r['mine_contacted'] ) ),
					'when'    => preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $when ) ? $when : '',
					'project' => array(
						'id'       => '',   // a group is on no Project; a Project's id is text
						/* translators: %d: the group's number */
						'code'     => sprintf( __( 'Group #%d', 'zorderz' ), $id ),
						'customer' => $pv ? '' : mb_substr( $premise, 0, 120 ),
						'city'     => '',
					),
					'start'   => array( 'app' => 'leads', 'options' => array( 'group_id' => $id ), 'label' => __( 'Open the leads', 'zorderz' ) ),
				);
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: the My next items could not be read.' );
		}
		return $items;
	}

	/* ─────────────────────────────── the CRM, with where the lead came from ─────────────────────────────── */

	/** What a lead says when the CRM may or may not have made it: never tried again by itself. */
	private static function uncertain(): string {
		return __( 'Could not confirm whether the CRM lead was made. Check the CRM before trying again.', 'zorderz' );
	}

	/** Does the Jobs app show a filed group on its owner's My next (jobs_items())? Only then do words send anybody there. */
	public static function in_jobs(): bool {
		return method_exists( 'ZJOB_My_Next', 'group_items' );
	}

	/** Pure. The search in words: product "…", location "…", spend …, last N days. */
	public static function search_words( array $b ): string {
		$parts = array();
		$pf    = trim( (string) ( $b['product_filter'] ?? '' ) );
		$cz    = trim( (string) ( $b['city_zip_filter'] ?? '' ) );
		if ( '' !== $pf ) {
			/* translators: %s: the product words that were searched for */
			$parts[] = sprintf( __( 'product "%s"', 'zorderz' ), $pf );
		}
		if ( '' !== $cz ) {
			/* translators: %s: the towns or postal codes that were searched for */
			$parts[] = sprintf( __( 'location "%s"', 'zorderz' ), $cz );
		}
		$min = is_numeric( $b['spend_min'] ?? null ) ? (float) $b['spend_min'] : 0.0;
		$max = is_numeric( $b['spend_max'] ?? null ) ? (float) $b['spend_max'] : 0.0;
		if ( $min > 0 && $max > 0 ) {
			/* translators: 1: the lowest amount spent, 2: the highest */
			$parts[] = sprintf( __( 'spend %1$s to %2$s', 'zorderz' ), self::money( $min ), self::money( $max ) );
		} elseif ( $min > 0 ) {
			/* translators: %s: the lowest amount spent */
			$parts[] = sprintf( __( 'spend %s or more', 'zorderz' ), self::money( $min ) );
		} elseif ( $max > 0 ) {
			/* translators: %s: the highest amount spent */
			$parts[] = sprintf( __( 'spend up to %s', 'zorderz' ), self::money( $max ) );
		}
		if ( ! $parts ) {
			$parts[] = __( 'all past customers', 'zorderz' );
		}
		$days = (int) ( $b['lookback_days'] ?? 0 );
		if ( class_exists( 'ZL_Choices' ) && ZL_Choices::is_all( $days ) ) {
			$parts[] = __( 'all history', 'zorderz' );
		} elseif ( $days > 0 ) {
			/* translators: %d: how many days back the search looked */
			$parts[] = sprintf( _n( 'last %d day', 'last %d days', $days, 'zorderz' ), $days );
		}
		return implode( ', ', $parts );
	}

	/** "<who>, <when>", or just who when the time is not known. */
	private static function who_when( string $who, $utc ): string {
		$when = self::local_time( $utc );
		return '' !== $when ? $who . ', ' . $when : $who;
	}

	/**
	 * The block at the top of a lead's CRM brief: which group it is in, who found it, who has it, why it is a lead, the search,
	 * where it is in the app, and its history.
	 *
	 * @param array $group the batch row, with 'total' (how many leads were picked)
	 * @param array $lead  its purchase_summary, and 'events': {at, detail} rows, oldest first (the newest 20 are written)
	 */
	public static function provenance( array $group, array $lead ): string {
		$id      = (int) ( $group['id'] ?? 0 );
		$premise = self::premise_of( $group );
		$n       = (int) ( $group['total'] ?? 0 );
		$biz     = trim( (string) apply_filters( 'zl_business_name', class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::name() : get_bloginfo( 'name' ) ) );
		$found   = empty( $group['created_by'] ) ? __( 'not recorded', 'zorderz' ) : self::name_of( (int) $group['created_by'] );
		$why     = self::cut( (string) ( $lead['purchase_summary'] ?? '' ), 160 );
		$lines   = array(
			/* translators: %s: the business's name */
			mb_strtoupper( '' !== $biz ? sprintf( __( 'From the lead generator of %s', 'zorderz' ), $biz ) : __( 'From the lead generator', 'zorderz' ) ),
			/* translators: 1: the group's name, 2: the group's number, 3: how many leads it has */
			sprintf( _n( 'Lead group: %1$s (group #%2$d, %3$d lead)', 'Lead group: %1$s (group #%2$d, %3$d leads)', $n, 'zorderz' ), $premise, $id, $n ),
			/* translators: %s: a person and a time */
			sprintf( __( 'Found by: %s', 'zorderz' ), self::who_when( $found, $group['created_at'] ?? '' ) ),
			/* translators: 1: who has the group, 2: who gave it to them, and when */
			sprintf( __( 'Assigned to: %1$s by %2$s', 'zorderz' ), self::name_of( (int) ( $group['owner_user_id'] ?? 0 ) ), self::who_when( self::name_of( (int) ( $group['filed_by'] ?? 0 ) ), $group['filed_at'] ?? '' ) ),
			/* translators: %s: what the customer bought */
			sprintf( __( 'Why this lead: %s', 'zorderz' ), '' !== $why ? $why : __( 'not recorded', 'zorderz' ) ),
			/* translators: %s: the search in words */
			sprintf( __( 'Search: %s', 'zorderz' ), self::search_words( $group ) ),
			self::in_jobs()
				/* translators: %s: the group's name */
				? sprintf( __( 'In the app: Jobs, My next, "%s"', 'zorderz' ), $premise )
				/* translators: %s: the group's name */
				: sprintf( __( 'In the app: Leads, Lead groups, "%s"', 'zorderz' ), $premise ),
			__( 'History:', 'zorderz' ),
		);
		foreach ( array_slice( array_values( (array) ( $lead['events'] ?? array() ) ), -20 ) as $e ) {
			$lines[] = '- ' . trim( self::local_time( (string) ( $e['at'] ?? '' ) ) . ' ' . self::cut( (string) ( $e['detail'] ?? '' ), 500 ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * What a lead's brief says about where it came from, and which of the lead's own events are in that history (those are
	 * never posted again as lines of their own).
	 *
	 * @return array {0: the provenance text, 1: int[] event ids}
	 */
	private static function brief_of( array $lead, array $b ): array {
		global $wpdb;
		$events = array_reverse( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT id, lead_id, at, detail FROM {$wpdb->prefix}zl_lead_events WHERE batch_id = %d AND ( lead_id = %d OR lead_id = 0 ) ORDER BY id DESC LIMIT 20",
			(int) $b['id'], (int) $lead['id'] ), ARRAY_A ) );
		$own = array();
		foreach ( $events as $e ) {
			if ( (int) $e['lead_id'] === (int) $lead['id'] ) {
				$own[] = (int) $e['id'];
			}
		}
		$b['total'] = self::counts( (int) $b['id'] )['total'];
		return array( self::provenance( $b, $lead + array( 'events' => $events ) ), $own );
	}

	/** The generator that creates a CRM lead, with its client, or null when no CRM is connected. */
	private static function generator() {
		if ( is_callable( self::$make_generator ) ) {
			return call_user_func( self::$make_generator );
		}
		if ( ! class_exists( 'ZL_Lead_Generator' ) || ! class_exists( 'ZL_Nutshell' ) || ! class_exists( 'ZL_Admin' ) ) {
			return null;
		}
		$email = ZL_Admin::get_shared_option( 'zl_ns_email' );
		$key   = ZL_Admin::decrypt_shared( 'zl_ns_api_key' );
		if ( empty( $email ) || empty( $key ) ) {
			return null;
		}
		$gen = new ZL_Lead_Generator();
		$gen->set_ns_client( new ZL_Nutshell( $email, $key ) );
		return $gen;
	}

	/** Ask the site to drain the queue now, without waiting for the answer (the cron would within five minutes). */
	public static function kick(): void {
		if ( is_callable( self::$kicker ) ) {
			call_user_func( self::$kicker );
			return;
		}
		$token = get_transient( self::DRAIN_TOKEN );
		if ( ! is_string( $token ) || strlen( $token ) < 32 ) {
			$token = wp_generate_password( 32, false );
			set_transient( self::DRAIN_TOKEN, $token, DAY_IN_SECONDS );
		}
		wp_remote_post( admin_url( 'admin-ajax.php' ), array(
			'timeout'   => 1,
			'blocking'  => false,
			'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', true ),   // the site calling itself: the switch WordPress core uses for that
			'body'      => array(
				'action'      => self::DRAIN_ACTION,
				'relay_token' => $token,
			),
		) );
	}

	/** That request's handler: the relay token, then one drain. */
	public static function ajax_bg_drain(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the site calls itself without a user, so there is no nonce; the secret token is only compared, by hash_equals()
		$token    = isset( $_POST['relay_token'] ) && is_string( $_POST['relay_token'] ) ? wp_unslash( $_POST['relay_token'] ) : '';
		$expected = get_transient( self::DRAIN_TOKEN );
		if ( '' === $token || ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $token ) ) {
			error_log( 'Zorderz Leads: a drain request with a wrong relay token was refused.' );
			wp_die( 'Invalid relay token', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::cron_drain();
		wp_die();
	}

	/** The five-minute cron. */
	public static function cron_drain(): void {
		@set_time_limit( self::DRAIN_BUDGET + 30 ); // phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged -- some hosts forbid it; the budget holds either way
		self::drain( 5 );
	}

	/**
	 * Create up to $max queued leads in the CRM, then post the queued event lines: one worker at a time, inside the drain's own
	 * budget. When it was cut short with work left it asks for one more run, once the lock is free.
	 *
	 * @return array what it did; {locked: true} when another worker is at it
	 */
	public static function drain( int $max = 5 ): array {
		$max = max( 1, min( 25, $max ) );
		$r   = ZL_Nutshell_Writeback::guarded( 'lead_groups', function () use ( $max ) {
			return self::drain_now( $max );
		}, self::DRAIN_BUDGET );
		if ( is_array( $r ) && ! empty( $r['again'] ) ) {
			self::kick();
		}
		return is_array( $r ) ? $r : array( 'locked' => true );
	}

	/**
	 * The drain itself, with the lock held:
	 *   1. a creation, or an event's hand-over, whose worker died is settled first;
	 *   2. up to $max ready leads (never tried, or their wait is over; oldest first) are claimed and created, each only with
	 *      CREATE_MIN_SECONDS of the budget left. A failure before the CRM was asked for the lead is tried again after a wait,
	 *      six times; a failure at or after that point is uncertain (the lead may exist), so it is parked with an event saying so;
	 *   3. every later event of a lead that is in the CRM is claimed, handed to the write-back, and marked sent.
	 */
	public static function drain_now( int $max ): array {
		global $wpdb;
		$out          = array( 'created' => 0, 'retry' => 0, 'failed' => 0, 'uncertain' => 0, 'skipped' => 0, 'lines' => 0, 'stale' => 0 );
		$out['stale'] = self::sweep_stale();
		self::sweep_posting();
		ZL_Nutshell_Writeback::prune_done( 7 );
		if ( ZL_Nutshell_Writeback::is_paused() ) {
			$out['breaker'] = true;
			return $out;
		}

		// 1. The leads waiting to be created. A lead in its wait (ns_retry_at) never holds up a new one.
		$ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}zl_leads WHERE ns_state = 'queued' AND ( ns_retry_at IS NULL OR ns_retry_at <= %s ) ORDER BY id ASC LIMIT %d", self::now_utc(), $max * 2 ) ) );
		$gen  = null;
		$done = 0;
		foreach ( $ids as $id ) {
			if ( $done >= $max ) {
				break;
			}
			if ( ! ZL_Nutshell_Writeback::can_afford( self::CREATE_MIN_SECONDS ) ) {
				$out['budget'] = true;
				break;
			}
			// The claim: only the request whose UPDATE changed the row goes on, and nobody else creates this lead now. Its time
			// is written first, so a sweep never finds a claimed lead without one.
			set_transient( 'zl_ns_claim_' . $id, self::now(), DAY_IN_SECONDS );
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'creating' WHERE id = %d AND ns_state = 'queued'", $id ) ) ) {
				continue;
			}
			$done++;
			$lead = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}zl_leads WHERE id = %d", $id ), ARRAY_A );
			$b    = is_array( $lead ) ? self::batch( (int) $lead['batch_id'] ) : null;
			if ( ! is_array( $lead ) || ! $b ) {
				continue;
			}
			$settled = self::not_to_create( $lead, $b );
			if ( null !== $settled ) {
				self::set_ns_state( $id, $settled );
				if ( 'skipped' === $settled ) {
					$out['skipped']++;
				}
				continue;
			}
			$gen = $gen ?? self::generator();
			if ( ! $gen ) {   // no CRM connected: back in the queue, no try spent
				self::set_ns_state( $id, 'queued' );
				break;
			}
			list( $prov, $in_history ) = self::brief_of( $lead, $b );
			$who                       = self::name_of( (int) ( $lead['assigned_user_id'] ?: $b['owner_user_id'] ) );
			$gen->last_create          = null;
			$ns_id                     = '';
			try {
				$ns_id = (string) $gen->create_nutshell_lead( $lead, $who, (string) ( $b['product_filter'] ?? '' ), $prov, array( 'strict' => true ) );
			} catch ( \Throwable $e ) {
				$ns_id = '';
			}
			$lc = is_array( $gen->last_create ) ? $gen->last_create : null;
			if ( '' === $ns_id && is_array( $lc ) && ! empty( $lc['budget'] ) && empty( $lc['new_lead_attempted'] ) ) {
				self::set_ns_state( $id, 'queued' );   // too little time left to send it safely: as it was, no try spent
				$out['budget'] = true;
				break;
			}
			if ( '' !== $ns_id ) {
				self::created( $lead, $b, $ns_id, $in_history );
				if ( is_array( $lc ) && empty( $lc['brief_posted'] ) ) {
					// The lead is made; a brief that did not post goes to the durable write-back, never lost.
					ZL_Nutshell_Writeback::record_note( $id, (int) $ns_id, '' !== (string) ( $lc['brief_text'] ?? '' ) ? (string) $lc['brief_text'] : $prov );
				}
				ZL_Nutshell_Writeback::count_success();
				$out['created']++;
				continue;
			}
			$out[ self::create_failed( $lead, $lc ) ]++;
			if ( ZL_Nutshell_Writeback::count_failure( (string) ( $lc['error'] ?? '' ) ) ) {
				return $out;
			}
		}
		// Cut short with ready leads still waiting: one more run, asked for by drain() once this one's lock is free.
		if ( ( $done >= $max || ! empty( $out['budget'] ) ) && (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE ns_state = 'queued' AND ( ns_retry_at IS NULL OR ns_retry_at <= %s )", self::now_utc() ) ) > 0 ) {
			$out['again'] = true;
		}

		// 2. The events of leads that are in the CRM: one dated line each.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id, e.lead_id, e.at, e.kind, e.detail, e.outcome, l.nutshell_lead_id, b.pv_test
			 FROM {$wpdb->prefix}zl_lead_events e
			 INNER JOIN {$wpdb->prefix}zl_leads l ON l.id = e.lead_id
			 INNER JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			 WHERE e.ns_state = 'queued' AND l.nutshell_lead_id IS NOT NULL AND l.nutshell_lead_id <> '' AND l.ns_state IN ('', 'done')
			 ORDER BY e.id ASC LIMIT %d", 25 ), ARRAY_A ) as $e ) {
			$eid = (int) $e['id'];
			if ( (int) $e['pv_test'] > 0 ) {
				self::set_event_state( $eid, 'skip', 'queued' );
				continue;
			}
			if ( ! ZL_Nutshell_Writeback::can_afford() ) {
				break;
			}
			if ( ! self::set_event_state( $eid, 'posting', 'queued' ) ) {
				continue;
			}
			$res = ZL_Nutshell_Writeback::record_note( (int) $e['lead_id'], (int) $e['nutshell_lead_id'],
				trim( self::local_time( (string) $e['at'] ) . ': ' . (string) $e['detail'], ' :' ),
				array( 'event_id' => $eid, 'nudge' => self::nudges( (string) $e['kind'], (string) $e['outcome'] ) ) );
			$ok  = ! empty( $res['posted'] ) || ! empty( $res['queued'] );
			self::set_event_state( $eid, $ok ? 'sent' : 'skip', 'posting' );
			$out['lines'] += $ok ? 1 : 0;
		}
		return $out;
	}

	/**
	 * Is there a reason not to create this claimed lead? Its next state, or null to go on: a Privacy View account's test, or a
	 * customer another group put in the CRM within the cooldown ('skipped'); one that is there already ('done'); one that is no
	 * longer in a group ('').
	 */
	private static function not_to_create( array $lead, array $b ): ?string {
		$id = (int) $lead['id'];
		if ( self::is_account_row( $b ) ) {
			self::skip_events( $id );
			return 'skipped';
		}
		if ( '' !== trim( (string) ( $lead['nutshell_lead_id'] ?? '' ) ) ) {
			return 'done';
		}
		if ( empty( $b['filed_at'] ) || 'dropped' === (string) $lead['contact_status'] ) {
			return '';
		}
		$twin = self::made_elsewhere( $lead );
		if ( $twin > 0 ) {
			self::skip_events( $id );
			/* translators: %d: the other group's number */
			self::record( $id, (int) $b['id'], 0, 'note', sprintf( __( 'Not added to the CRM: the same customer was already added from group #%d', 'zorderz' ), $twin ), 'skip' );
			return 'skipped';
		}
		return null;
	}

	/**
	 * A lead is in the CRM now: its number, its events that are in the brief's history (never posted again), and its own event.
	 * Contact lines parked before it was there are settled first, because the write-back posts them as soon as the number is
	 * known: cancelled when the history holds them, else left to post as their own line.
	 */
	private static function created( array $lead, array $b, string $ns_id, array $in_history ): void {
		global $wpdb;
		$id     = (int) $lead['id'];
		$before = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}zl_lead_events WHERE lead_id = %d AND batch_id = %d AND ns_state = '' ORDER BY id ASC LIMIT 200", $id, (int) $b['id'] ) ) );
		if ( ! array_diff( $before, $in_history ) ) {
			ZL_Nutshell_Writeback::cancel_contact_jobs( $id );
		}
		self::claim_done( $id, $ns_id );
		if ( $in_history ) {
			$wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zl_lead_events SET ns_state = 'sent' WHERE ns_state = 'queued' AND id IN (" . implode( ',', array_fill( 0, count( $in_history ), '%d' ) ) . ')', ...$in_history ) );
		}
		/* translators: %s: the lead's number in the CRM */
		self::record( $id, (int) $b['id'], 0, 'crm', sprintf( __( 'Added to the CRM (lead #%s) with its history', 'zorderz' ), $ns_id ), 'skip' );
	}

	/**
	 * A creation failed. Its next state: parked when the CRM may have made it, or when it has used up its tries; else back in
	 * the queue after a wait (5 minutes, 15, 45, ... at most 6 hours).
	 *
	 * @param array|null $lc what the generator says it did (null: it cannot tell)
	 * @return string which count of the drain it is: 'uncertain', 'failed' or 'retry'
	 */
	private static function create_failed( array $lead, ?array $lc ): string {
		global $wpdb;
		$id    = (int) $lead['id'];
		$tries = (int) ( $lead['ns_attempts'] ?? 0 ) + 1;
		delete_transient( 'zl_ns_claim_' . $id );
		error_log( 'Zorderz Leads: creating lead #' . $id . ' in the CRM failed (try ' . $tries . ').' );
		$uncertain = ! is_array( $lc ) || ! empty( $lc['new_lead_attempted'] );
		if ( $uncertain || $tries >= self::NS_MAX_ATTEMPTS ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'failed', ns_attempts = %d WHERE id = %d", $tries, $id ) );
			self::skip_events( $id );
			/* translators: %d: how many times it was tried */
			self::record( $id, (int) $lead['batch_id'], 0, 'crm_failed', $uncertain ? self::uncertain() : sprintf( __( 'Could not be added to the CRM after %d tries', 'zorderz' ), $tries ), 'skip' );
			return $uncertain ? 'uncertain' : 'failed';
		}
		$wait = (int) min( 6 * HOUR_IN_SECONDS, 300 * pow( 3, $tries - 1 ) );
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'queued', ns_attempts = %d, ns_retry_at = %s WHERE id = %d",
			$tries, gmdate( 'Y-m-d H:i:s', self::now() + $wait ), $id ) );
		return 'retry';
	}

	/** Give a claimed lead its next state. */
	private static function set_ns_state( int $lead_id, string $state ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET ns_state = %s WHERE id = %d AND ns_state = 'creating'", $state, $lead_id ) );
		delete_transient( 'zl_ns_claim_' . $lead_id );
	}

	/** Move one event from $from to $to; false when it was not in $from any more. */
	private static function set_event_state( int $event_id, string $to, string $from ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_events SET ns_state = %s WHERE id = %d AND ns_state = %s", $to, $event_id, $from ) );
	}

	/** A lead that will not reach the CRM (failed, skipped): its waiting events never will either. */
	private static function skip_events( int $lead_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_lead_events SET ns_state = 'skip' WHERE lead_id = %d AND ns_state IN ('queued', 'posting')", $lead_id ) );
	}

	/**
	 * Another lead of the same customer (billing id, else e-mail) that a group filed within the cooldown put in the CRM, or is
	 * putting there now: that group's number, or 0.
	 */
	private static function made_elsewhere( array $lead ): int {
		global $wpdb;
		$cid = trim( (string) ( $lead['freshbooks_client_id'] ?? '' ) );
		$em  = strtolower( trim( (string) ( $lead['email'] ?? '' ) ) );
		if ( '' === $cid && '' === $em ) {
			return 0;
		}
		list( $match, $margs ) = self::customer_match( 'l2.', '' !== $cid ? array( $cid ) : array(), '' === $cid ? array( $em ) : array() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $match is customer_match()'s: fixed column names and %s placeholders, its values are in $margs
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT l2.batch_id FROM {$wpdb->prefix}zl_leads l2 INNER JOIN {$wpdb->prefix}zl_batches b2 ON b2.id = l2.batch_id
			 WHERE l2.id <> %d AND l2.ns_state IN ('done', 'creating') AND b2.filed_at >= %s AND {$match}
			 ORDER BY l2.id ASC LIMIT 1",
			...array_merge( array( (int) $lead['id'], self::cooldown_cutoff() ), $margs ) ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * A creation whose worker died between the claim and the answer is parked, with an event saying to look in the CRM first. It
	 * is never put back in the queue, so a lead that may already be there is never made twice.
	 */
	private static function sweep_stale(): int {
		global $wpdb;
		$n = 0;
		foreach ( (array) $wpdb->get_results( "SELECT id, batch_id FROM {$wpdb->prefix}zl_leads WHERE ns_state = 'creating' ORDER BY id ASC LIMIT 10", ARRAY_A ) as $r ) {
			$id = (int) $r['id'];
			$at = get_transient( 'zl_ns_claim_' . $id );
			if ( false !== $at && self::now() - (int) $at < self::STALE_CREATING ) {
				continue;
			}
			if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'failed' WHERE id = %d AND ns_state = 'creating'", $id ) ) ) {
				continue;
			}
			self::skip_events( $id );
			self::record( $id, (int) $r['batch_id'], 0, 'crm_failed', __( 'Adding it to the CRM was interrupted. Check the CRM for this lead before adding it again.', 'zorderz' ), 'skip' );
			delete_transient( 'zl_ns_claim_' . $id );
			$n++;
		}
		return $n;
	}

	/**
	 * An event left 'posting' by a worker that died. The drain holds the lock, so nobody else is posting it: if the write-back
	 * has its job it is sent, else it is queued again.
	 */
	private static function sweep_posting(): void {
		global $wpdb;
		foreach ( array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}zl_lead_events WHERE ns_state = 'posting' ORDER BY id ASC LIMIT 25" ) ) as $eid ) {
			self::set_event_state( $eid, ZL_Nutshell_Writeback::event_job_exists( $eid ) ? 'sent' : 'queued', 'posting' );
		}
	}

	/* ─────────────────────────────── the claim, for the other ways a lead is created ─────────────────────────────── */

	/**
	 * Claim one lead for the Send button of a test search: the same claim the group queue uses, and only while its search is
	 * not filed.
	 *
	 * @return string 'ok', 'filed' (stop: the group's queue creates the rest) or 'taken' (someone else has it, or it is not waiting)
	 */
	public static function claim_unfiled( int $lead_id, int $batch_id ): string {
		global $wpdb;
		set_transient( 'zl_ns_claim_' . $lead_id, self::now(), DAY_IN_SECONDS );
		if ( 1 === (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'creating' WHERE id = %d AND ns_state = '' AND ( nutshell_lead_id IS NULL OR nutshell_lead_id = '' )
			   AND NOT EXISTS ( SELECT 1 FROM {$wpdb->prefix}zl_batches bf WHERE bf.id = %d AND bf.filed_at IS NOT NULL )", $lead_id, $batch_id ) ) ) {
			return 'ok';
		}
		return '' !== (string) $wpdb->get_var( $wpdb->prepare( "SELECT filed_at FROM {$wpdb->prefix}zl_batches WHERE id = %d", $batch_id ) ) ? 'filed' : 'taken';
	}

	/** That claim, done: the lead is in the CRM. */
	public static function claim_done( int $lead_id, string $ns_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zl_leads SET nutshell_lead_id = %s, status = 'Lead Created', ns_state = 'done', ns_retry_at = NULL WHERE id = %d", $ns_id, $lead_id ) );
		delete_transient( 'zl_ns_claim_' . $lead_id );
	}

	/**
	 * That claim, given back after a failure. When the CRM was never asked for the lead: '' while its search is not filed (the
	 * button may be pressed again), 'queued' for the group's queue once it is. Otherwise the lead may be there already: parked.
	 *
	 * @param object|null $gen the generator that tried
	 */
	public static function release_claim( int $lead_id, int $batch_id, $gen = null ): void {
		$lc = ( is_object( $gen ) && isset( $gen->last_create ) && is_array( $gen->last_create ) ) ? $gen->last_create : null;
		if ( is_array( $lc ) && empty( $lc['new_lead_attempted'] ) ) {
			$b     = self::batch( $batch_id );
			$filed = $b && ! empty( $b['filed_at'] );
			self::set_ns_state( $lead_id, $filed ? 'queued' : '' );
			if ( $filed ) {
				self::kick();
			}
			return;
		}
		self::set_ns_state( $lead_id, 'failed' );
		self::skip_events( $lead_id );
		self::record( $lead_id, $batch_id, 0, 'crm_failed', self::uncertain(), 'skip' );
	}

	/**
	 * Claim a lead a person asked to create now, after it failed (ZL_Lead_Recovery). Its state before, or null when it is not
	 * one to create by hand: it is queued, being created, or was kept out of the CRM on purpose.
	 */
	public static function claim_by_hand( int $lead_id ): ?string {
		global $wpdb;
		set_transient( 'zl_ns_claim_' . $lead_id, self::now(), DAY_IN_SECONDS );
		foreach ( array( 'failed', '' ) as $from ) {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare(
				"UPDATE {$wpdb->prefix}zl_leads SET ns_state = 'creating' WHERE id = %d AND ns_state = %s AND contact_status <> 'dropped' AND ( nutshell_lead_id IS NULL OR nutshell_lead_id = '' )",
				$lead_id, $from ) ) ) {
				return $from;
			}
		}
		return null;
	}

	/** The end of that claim: in the CRM as $ns_id (a group's lead gets its brief and its event too), or back to $from. */
	public static function by_hand_done( array $lead, array $b, string $ns_id, string $from ): void {
		$id = (int) $lead['id'];
		if ( '' === $ns_id ) {
			self::set_ns_state( $id, $from );
			return;
		}
		if ( empty( $b['filed_at'] ) || self::is_account_row( $b ) ) {
			self::claim_done( $id, $ns_id );
			return;
		}
		list( $prov, $in_history ) = self::brief_of( $lead, $b );
		self::created( $lead, $b, $ns_id, $in_history );
		ZL_Nutshell_Writeback::record_note( $id, (int) $ns_id, $prov );
	}
}

ZL_Lead_Groups::init();
