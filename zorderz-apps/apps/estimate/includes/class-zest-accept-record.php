<?php
/**
 * ZEST_Accept_Record - a customer's yes, recorded by a person: said at the table, on the phone or by text ("Mark accepted"),
 * or given by signing the agreement.
 *
 *   zest_mark_accepted {id}   an estimate this person works on (ZEST_Access::load_owned()), once, after the screen asked:
 *                             the acceptance is recorded and its event fired (ZEST_Accept_Watch::stamp()), one line goes on
 *                             the notes ("Accepted for the customer, recorded by AB - 1/5/2026"), and the billing system is
 *                             told. This app's record stands whatever the billing system makes of it.
 *   zest_find_mine {number | customer}
 *                             this person's own estimates by a number or a customer's name, for a screen that was asked for
 *                             by either (the home bar's "Record that the customer accepted")
 *   signed( estimate )        the agreement of this estimate was signed, on paper or on the customer's page (action
 *                             zagr_signed): the estimate is accepted. The billing system is not told: a signature taken back
 *                             by an administrator (zagr_signature_undone) opens the estimate again, and that could not be
 *                             undone there
 *
 * The line's words are the document conventions' estimate.accepted_by_line. An approval stands when only that line was
 * added since (without_line(), read by ZEST_Approve::approval_fp()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Accept_Record {

	const LINE   = 'Accepted for the customer, recorded by {initials} - {date}';
	const TELL_S = 6;    // seconds one request to the billing system may take while the person waits
	const FOUND  = 8;    // estimates a look-up gives at most

	public static function init(): void {
		add_action( 'wp_ajax_zest_mark_accepted', array( __CLASS__, 'ajax_mark' ) );
		add_action( 'wp_ajax_zest_find_mine', array( __CLASS__, 'ajax_find' ) );
		add_action( 'zagr_signed', array( __CLASS__, 'signed' ), 10, 2 );
		add_action( 'zagr_signature_undone', array( __CLASS__, 'unsigned' ) );
		add_action( 'wp_ajax_zest_said_no', array( __CLASS__, 'ajax_said_no' ) );
		add_action( 'zjob_estimate_made_job', array( __CLASS__, 'made_job' ), 10, 2 );
		add_filter( 'zest_said_yes', array( __CLASS__, 'said_yes' ), 10, 2 );
	}

	/* ------------------------------------------------------------ the line in the notes */

	/** The two wordings a line can have: the business's own, and the built-in one (lines written before it chose its own). */
	private static function templates(): array {
		$own = class_exists( 'ZDZ_Doc_Conventions' ) ? trim( (string) ZDZ_Doc_Conventions::get( 'estimate.accepted_by_line', '' ) ) : '';
		return array_values( array_unique( array_filter( array( self::usable( $own ) ? $own : '', self::LINE ) ) ) );
	}

	/** A template must say who and when, or its line could not be told from what somebody typed. */
	public static function usable( string $t ): bool {
		return false !== strpos( $t, '{initials}' ) && false !== strpos( $t, '{date}' ) && false === strpos( $t, "\n" );
	}

	public static function line( string $initials, string $date ): string {
		return strtr( self::templates()[0], array( '{initials}' => '' !== $initials ? $initials : __( 'staff', 'zorderz' ), '{date}' => $date ) );
	}

	/** Is this one line exactly such a line, and nothing after it? */
	public static function is_line( string $line ): bool {
		foreach ( self::templates() as $t ) {
			$rx = strtr( preg_quote( $t, '/' ), array( '\{initials\}' => '[\p{L}\p{N}][\p{L}\p{M}\p{N}.\- ]{0,39}', '\{date\}' => '[\p{L}\p{N}.,\/\- ]{6,20}' ) );
			if ( 1 === preg_match( '/\A' . $rx . '\z/u', trim( $line ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Notes without such lines; notes that have none come back exactly as they are. */
	public static function without_line( string $notes ): string {
		$rows = preg_split( '/(\r\n|\r|\n)/', $notes, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out  = '';
		$had  = false;
		for ( $i = 0, $n = is_array( $rows ) ? count( $rows ) : 0; $i < $n; $i += 2 ) {
			if ( '' !== $rows[ $i ] && self::is_line( $rows[ $i ] ) ) {
				$had = true;
				continue;
			}
			$out .= $rows[ $i ] . ( $rows[ $i + 1 ] ?? '' );
		}
		return $had ? rtrim( $out ) : $notes;
	}

	/** Notes for the customer's own paper: without the built-in line. A business that wrote its own words for it wants them read. */
	public static function kept_inside( string $notes ): string {
		$own = class_exists( 'ZDZ_Doc_Conventions' ) ? trim( (string) ZDZ_Doc_Conventions::get( 'estimate.accepted_by_line', '' ) ) : '';
		return self::usable( $own ) && self::LINE !== $own ? $notes : self::without_line( $notes );
	}

	/** Who recorded it, as the line names them: their code, else their name in the letters is_line() knows. */
	private static function who( int $uid ): string {
		$code = ZEST_Salesperson::initials_of( $uid );
		$u    = '' === $code ? get_userdata( $uid ) : null;
		return $u ? trim( mb_substr( trim( (string) preg_replace( '/[^\p{L}\p{M}\p{N}.\- ]+/u', ' ', (string) $u->display_name ), ' .-' ), 0, 40, 'UTF-8' ) ) : $code;
	}

	/** Today as the business writes a date on its papers. */
	private static function date(): string {
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y';
		return function_exists( 'wp_date' ) ? (string) wp_date( $f ) : gmdate( $f );
	}

	/* ------------------------------------------------------------ "Mark accepted" */

	/** Why this estimate cannot be marked accepted, or null: { code, message }. */
	public static function refusal( array $row ): ?array {
		if ( ZEST_Access::is_pv_test( $row ) ) {
			return array( 'code' => 'pv_test', 'message' => ZEST_PV_Test::words( 'fixed' ) );
		}
		if ( 'estimate' !== (string) ( $row['doc_type'] ?? 'estimate' ) ) {
			return array( 'code' => 'kind', 'message' => __( 'Only an estimate can be marked accepted.', 'zorderz' ) );
		}
		if ( 'void' === (string) ( $row['status'] ?? '' ) ) {
			return array( 'code' => 'void', 'message' => __( 'This estimate was taken off the lists. Put it back first.', 'zorderz' ) );
		}
		if ( ! empty( $row['accepted_at'] ) || in_array( (string) ( $row['status'] ?? '' ), array( 'accepted', 'converted' ), true ) ) {
			$on = ! empty( $row['accepted_at'] ) ? self::day( (string) $row['accepted_at'] ) : '';
			/* translators: %s: a date */
			return array( 'code' => 'already', 'message' => '' !== $on ? sprintf( __( 'It is already recorded as accepted, on %s.', 'zorderz' ), $on ) : __( 'It is already recorded as accepted.', 'zorderz' ) );
		}
		return null;
	}

	/** A stored moment (UTC) as the business writes a day. */
	public static function day( string $utc ): string {
		$t = (int) strtotime( $utc . ' UTC' );
		$f = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y';
		return $t > 0 ? ( function_exists( 'wp_date' ) ? (string) wp_date( $f, $t ) : gmdate( $f, $t ) ) : '';
	}

	/**
	 * Record it. { ok, code, message, billing: told | later | not_told | '' }. The acceptance is this app's own record first; two
	 * presses, or a press while the watch notices it, record it once.
	 */
	public static function mark( array $row, int $uid ): array {
		$no = self::refusal( $row );
		if ( $no ) {
			return array( 'ok' => false ) + $no;
		}
		$id = (int) $row['id'];
		if ( ! ZEST_Accept_Watch::stamp( $row, 'manual', $uid ) ) {
			$now = ZEST_Access::row( $id );
			$no  = is_array( $now ) ? self::refusal( $now ) : null;
			return array( 'ok' => false ) + ( $no ? $no : array( 'code' => 'not_saved', 'message' => __( 'It could not be recorded just now. Try again in a minute.', 'zorderz' ) ) );
		}
		if ( ! ZEST_Sheet::alone() ) {   // who recorded it matters where there is more than one
			self::write_line( $id, self::line( self::who( $uid ), self::date() ) );
		}
		$told = class_exists( 'ZEST_Later' ) && ZEST_Later::must_wait( $row, $uid ) ? 'silent' : self::tell( (string) ( $row['billing_doc_id'] ?? '' ) );
		if ( 'silent' === $told ) {
			$told = class_exists( 'ZEST_Later' ) && ZEST_Later::accepted( $row, $uid ) ? 'later' : 'not_told';
		}
		$told = 'gone' === $told ? 'not_told' : $told;
		$msg = __( 'Recorded as accepted.', 'zorderz' );
		if ( 'later' === $told ) {
			$msg .= ' ' . __( 'The billing system hears of it by itself.', 'zorderz' );
		} elseif ( 'told' === $told ) {
			$msg .= ' ' . __( 'The billing system shows it as accepted too.', 'zorderz' );
		} elseif ( 'not_told' === $told ) {
			$msg .= ' ' . __( 'The billing system did not take it over, so it may still read as sent there. The record here stands.', 'zorderz' );
		}
		return array( 'ok' => true, 'code' => 'ok', 'message' => $msg, 'billing' => $told );
	}

	/** One line at the end of the notes, in one statement: what somebody saves at the same moment is never written over. */
	private static function write_line( int $id, string $line ): void {
		global $wpdb;
		$t = ZEST_DB::estimates_table();
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET notes = IF( notes = '', %s, CONCAT( notes, %s ) ) WHERE id = %d", $line, "\n" . $line, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
	}

	/** @var callable|null tests: gives the ZEST_Desk_Billing that is told */
	public static $books = null;

	private static function books(): ?ZEST_Desk_Billing {
		if ( null !== self::$books ) {
			return call_user_func( self::$books );
		}
		$b = apply_filters( 'zest_desk_billing', null );
		if ( false === $b ) {
			return null;
		}
		return $b instanceof ZEST_Desk_Billing ? $b : ( class_exists( 'ZEST_Desk_Billing_FreshBooks' ) && ZEST_Desk_Billing_FreshBooks::connected() ? new ZEST_Desk_Billing_FreshBooks() : null );
	}

	/**
	 * The billing system's own estimate marked accepted, read back, and its date kept (a write can move it to today): told
	 * | not_told (it refused) | gone (archived or deleted there) | silent (no plain answer) | left ($may said no) | '' (it was never
	 * there, or none is connected).
	 *
	 * @param callable|null $may asked before it is written, with the estimate as it is there: may it be?
	 */
	public static function tell( string $billing_id, ?callable $may = null ): string {
		if ( ! preg_match( '/^[1-9][0-9]{0,18}$/', $billing_id ) || ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::writes_nothing_outside() ) ) {
			return '';
		}
		try {
			$b = self::books();
			if ( null === $b ) {
				return '';
			}
			$was = $b->estimate( $billing_id, self::TELL_S, true );
			if ( null === $was ) {
				return in_array( $b->last_outcome(), array( ZEST_Desk_Billing::OUTCOME_NOT_SENT, ZEST_Desk_Billing::OUTCOME_UNKNOWN ), true ) ? 'silent' : 'gone';
			}
			if ( $b->reads_accepted( $was ) ) {
				return 'told';
			}
			if ( 0 !== (int) ( $was['raw']['vis_state'] ?? 0 ) ) {
				return 'gone';
			}
			if ( null !== $may && ! $may( $was ) ) {
				return 'left';
			}
			return $b->with_timeout( self::TELL_S, static function ( $b ) use ( $billing_id, $was ) {
				$r = $b->mark_accepted( $billing_id );
				if ( '' !== (string) $was['date'] && '' !== (string) $r['date'] && $r['date'] !== $was['date'] ) {
					$b->keep_date( 'estimate', $billing_id, (string) $was['date'], (string) $r['date'] );
				}
				return $r['verified'] ? 'told' : ( ! empty( $r['gone'] ) ? 'gone' : ( ! empty( $r['refused'] ) ? 'not_told' : 'silent' ) );
			} );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: the billing system was not told of an acceptance (' . get_class( $e ) . ').' );
			return 'silent';
		}
	}

	public static function ajax_mark(): void {
		list( $uid, $row ) = ZEST_Access::load_owned( 'id', true );
		$r = self::mark( $row, $uid );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'code' => $r['code'], 'message' => $r['message'] ) );
		}
		wp_send_json_success( array( 'message' => $r['message'], 'billing' => $r['billing'] ) );
	}

	/* ------------------------------------------------------------ by making it a job (one person) */

	/** Somebody who works alone made a job of it ("They said yes"): that is the customer's yes. A team's yes is recorded by whoever heard it. */
	public static function made_job( $estimate_id, $uid = 0 ): void {
		try {
			$row = ZEST_Sheet::alone() && (int) $uid > 0 ? ZEST_Access::row( (int) $estimate_id ) : null;
			if ( is_array( $row ) && null === self::refusal( $row ) && ZEST_Access::may_open( $row, (int) $uid ) ) {
				self::mark( $row, (int) $uid );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a yes was not recorded on estimate id ' . (int) $estimate_id . ' (' . get_class( $e ) . ').' );
		}
	}

	/**
	 * zest_said_no { id, back }: the customer of somebody who works alone said no, so nobody waits for them or asks them again.
	 * back: it is open again. A team records a no as the outcome of a follow-up.
	 */
	public static function ajax_said_no(): void {
		list( , $row ) = ZEST_Access::load_owned( 'id', true );
		$back = isset( $_POST['back'] ) && '1' === $_POST['back']; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::load_owned() above
		if ( ! self::says_no( $row ) ) {
			wp_send_json_error( array( 'message' => __( 'That cannot be recorded on this estimate.', 'zorderz' ) ), 403 );
		}
		global $wpdb;
		$t = ZEST_DB::estimates_table();
		if ( $back ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = CASE WHEN sent_at IS NOT NULL THEN 'sent' ELSE 'created' END WHERE id = %d AND status = 'declined'", (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- this app's own table name
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'declined' WHERE id = %d AND accepted_at IS NULL AND status NOT IN ( 'accepted', 'converted', 'void', 'imported' )", (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- this app's own table name
		}
		$now = ZEST_Access::row( (int) $row['id'] );
		if ( ! is_array( $now ) || $back === self::said_no( $now ) ) {
			wp_send_json_error( array( 'message' => __( 'It could not be recorded just now. Try again in a minute.', 'zorderz' ) ), 409 );
		}
		wp_send_json_success( array( 'message' => $back ? __( 'It is open again.', 'zorderz' ) : __( 'Noted. You find it under History.', 'zorderz' ) ) );
	}

	/** Did the customer say no, with nothing that came after it? */
	public static function said_no( array $row ): bool {
		return 'declined' === (string) ( $row['status'] ?? '' ) && empty( $row['accepted_at'] );
	}

	/** May a no be recorded on it: one person, and an estimate that is kept here only. */
	public static function says_no( array $row ): bool {
		return ZEST_Sheet::alone() && '' === (string) ( $row['billing_doc_id'] ?? '' ) && null === self::refusal( $row );
	}

	/** Filter zest_said_yes: of these estimates, whose customer said yes, or no, or has not got it, and which are off the lists: [ id => 'yes' | 'billed' | 'no' | 'unsent' | 'off' ]. */
	public static function said_yes( $out, $ids ): array {
		$out = is_array( $out ) ? $out : array();
		$ids = array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
		if ( ! $ids ) {
			return $out;
		}
		global $wpdb;
		$t  = ZEST_DB::estimates_table();
		$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, status, accepted_at, sent_at FROM {$t} WHERE id IN ( {$in} )", $ids ), ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- this app's own table name, and one placeholder for each id
			if ( 'void' === (string) $r['status'] ) {
				$out[ (int) $r['id'] ] = 'off';
			} elseif ( 'converted' === (string) $r['status'] ) {
				$out[ (int) $r['id'] ] = 'billed';
			} elseif ( 'accepted' === (string) $r['status'] || ! empty( $r['accepted_at'] ) ) {
				$out[ (int) $r['id'] ] = 'yes';
			} elseif ( 'declined' === (string) $r['status'] ) {
				$out[ (int) $r['id'] ] = 'no';
			} elseif ( ! ZEST_Lists::was_sent( $r ) ) {
				$out[ (int) $r['id'] ] = 'unsent';
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------ by signing the agreement */

	/** The agreement of this estimate was signed. $what: { via: paper | online, by: who recorded it (0: the customer) }. */
	public static function signed( $estimate_id, $what = array() ): void {
		try {
			$row = ZEST_Access::row( (int) $estimate_id );
			if ( ! is_array( $row ) || null !== self::refusal( $row ) ) {
				return;
			}
			$paper = 'paper' === ( is_array( $what ) ? ( $what['via'] ?? '' ) : '' );
			ZEST_Accept_Watch::stamp( $row, $paper ? 'paper' : 'agreement', $paper ? max( 0, (int) ( $what['by'] ?? 0 ) ) : 0 );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Estimates: a signed agreement was not recorded on estimate id ' . (int) $estimate_id . ' (' . get_class( $e ) . ').' );
		}
	}

	/** An administrator took the paper signing back: an estimate that was accepted by it alone is open again. */
	public static function unsigned( $estimate_id ): void {
		global $wpdb;
		$t = ZEST_DB::estimates_table();
		$n = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = IF( sent_at IS NULL, 'created', 'sent' ), accepted_at = NULL, accepted_by = 0, accepted_source = '' WHERE id = %d AND accepted_source = 'paper' AND status = 'accepted'", (int) $estimate_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		if ( 1 === (int) $n && class_exists( 'ZEST_Follow_Clock' ) ) {
			ZEST_Follow_Clock::forget_due();
		}
	}

	/* ------------------------------------------------------------ finding one by what was said */

	/**
	 * This person's estimates that carry a number, or whose customer's name holds these words, the undecided ones first and
	 * the newest first: [ { id, number, customer, when, word } ].
	 */
	public static function find( int $uid, string $number, string $customer ): array {
		global $wpdb;
		$t      = ZEST_DB::estimates_table();
		$number = ZDZ_Doc_Number::plain( ZDZ_Doc_Number::bare( $number ) );
		$words  = array_slice( array_filter( (array) preg_split( '/\s+/u', trim( $customer ) ), 'strlen' ), 0, 4 );
		if ( '' === $number && ! $words ) {
			return array();
		}
		$where = array();
		$args  = array();
		if ( '' !== $number ) {
			$args = array_map( static function ( $n ) use ( $number ) { return str_repeat( '0', $n ) . $number; }, range( 0, 10 ) ); // "1001" finds 0001001
			$where[] = 'billing_doc_num IN (' . implode( ',', array_fill( 0, count( $args ), '%s' ) ) . ')';
		} else {
			foreach ( $words as $w ) {
				$where[] = "( customer_name LIKE %s OR customer_org LIKE %s )";
				$like    = ZEST_DB::like_typed( $w );
				$args[]  = $like;
				$args[]  = $like;
			}
		}
		$sql = implode( ' AND ', $where );
		if ( ! ZEST_Access::is_admin_tier( $uid ) ) {
			list( $mine, $more ) = ZEST_Salesperson::mine_sql( $uid );
			$sql  .= " AND ({$mine})";
			$args  = array_merge( $args, $more );
		}
		$args[] = self::FOUND;
		$rows   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE {$sql} AND doc_type = 'estimate' AND status <> 'void'" . ZEST_Access::real_sql() . ' ORDER BY ( accepted_at IS NOT NULL ) ASC, created_at DESC, id DESC LIMIT %d', $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed name; $sql holds fixed conditions, placeholders and mine_sql()'s fragment; real_sql() one of two fixed texts
		$out    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			if ( ZEST_Access::may_open( $r, $uid ) ) {
				$out[] = array( 'id' => (int) $r['id'], 'number' => (string) $r['billing_doc_num'], 'customer' => (string) $r['customer_name'], 'when' => ZEST_Lists::when( $r ), 'word' => ZEST_Lists::word( $r ) );
			}
		}
		return $out;
	}

	public static function ajax_find(): void {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		$number   = isset( $_POST['number'] ) ? sanitize_text_field( wp_unslash( $_POST['number'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		$customer = isset( $_POST['customer'] ) ? sanitize_text_field( wp_unslash( $_POST['customer'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in ZEST_Access::guard() above
		wp_send_json_success( array( 'rows' => self::find( $uid, $number, $customer ) ) );
	}
}
