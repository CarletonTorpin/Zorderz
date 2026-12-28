<?php
/**
 * ZEST_Desk_Catchup_State - the line's switch, its sign-in check, what it tells an administrator, and "Dates to check".
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_Desk_Catchup_State {

	/* ─────────────────────────── the switch ─────────────────────────── */

	public static function on(): bool {
		return 'on' === get_option( self::OPTION, 'off' );
	}

	/** Asked again before each document and payment, past the cache: "Off" stops a run that is already going. */
	private static function still_on(): bool {
		if ( self::$by_hand ) {
			return true;
		}
		self::fresh_option( self::OPTION );
		return self::on();
	}

	public static function set( bool $on ): void {
		update_option( self::OPTION, $on ? 'on' : 'off', false );
		if ( $on ) {
			update_option( self::STREAK, 0, false );
		}
		self::sync_schedule();
	}

	/** The five-minute job is on the schedule exactly while the line is on. */
	public static function sync_schedule(): void {
		$next = wp_next_scheduled( self::HOOK );
		if ( self::on() ) {
			if ( ! $next ) {
				wp_schedule_event( time() + 60, self::SCHEDULE, self::HOOK );
			}
		} elseif ( $next ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
	}

	/** Is an invoice that still owes marked sent too (once its late reminders are off)? */
	public static function owing_sent(): bool {
		return 'on' === get_option( self::OWING, 'off' );
	}

	/* ─────────────────────────── the sign-in ─────────────────────────── */

	/** { state ok | due | reconnect | missing, expires_at, last, service }: read from this site's own store, no request made. */
	public static function sign_in(): array {
		$b = self::billing();
		return null !== $b ? $b->sign_in() : array( 'state' => 'missing', 'expires_at' => 0, 'last' => 0, 'service' => '' );
	}

	/** '' when the sign-in is good for a run; else why nothing is sent. Checked before anything is asked or claimed. */
	private static function sign_in_gate(): string {
		$s     = null !== self::$sign_in_probe ? call_user_func( self::$sign_in_probe ) : self::sign_in();
		$state = is_array( $s ) ? (string) ( $s['state'] ?? '' ) : '';
		if ( 'ok' === $state ) {
			return '';
		}
		return 'sign_in_' . ( in_array( $state, array( 'due', 'reconnect' ), true ) ? $state : 'missing' );
	}

	private static function sign_in_words( string $code ): string {
		switch ( $code ) {
			case 'sign_in_due':
				return __( 'The billing system\'s sign-in needs renewing first, so nothing was sent. It renews by itself within a few minutes, or an administrator connects it again under Zorderz → Credentials.', 'zorderz' );
			case 'sign_in_reconnect':
				return __( 'The billing system needs to be connected again first, so nothing was sent. An administrator does that under Zorderz → Credentials.', 'zorderz' );
		}
		return __( 'This site keeps no sign-in for the billing system, so nothing was sent. An administrator connects it under Zorderz → Credentials.', 'zorderz' );
	}

	/* ─────────────────────────── refused again and again ─────────────────────────── */

	/** A create went through: whatever was refused before it was that one document's. */
	private static function wrote_clean(): void {
		self::$refusal_sig = '';
		if ( 0 !== (int) get_option( self::STREAK, 0 ) ) {
			update_option( self::STREAK, 0, false );
		}
	}

	/**
	 * The billing system refused a create. true when it refused the one before it in the very same way: then it is not the
	 * document, and the run stops. Never for "Send this one".
	 */
	private static function refused_again( ZEST_Desk_Billing $billing ): bool {
		$sig = $billing->last_refusal_sig();
		if ( '' === $sig ) {
			return false;
		}
		$again             = ! self::$by_hand && $sig === self::$refusal_sig;
		self::$refusal_sig = $sig;
		if ( $again ) {
			self::$write_stop = true;
			self::log( 'the billing system refused two creates in a row alike (' . $sig . '); the run stops.' );
		}
		return $again;
	}

	/** Counts the runs in a row that ended so; the last of STREAK_MAX turns the line off and says so. */
	private static function after_run( array &$out ): void {
		if ( self::$by_hand ) {
			return;
		}
		$n = (int) get_option( self::STREAK, 0 );
		if ( ! self::$write_stop ) {
			if ( self::$reached && 0 !== $n ) {
				update_option( self::STREAK, 0, false );
			}
			return;
		}
		if ( ++$n < self::STREAK_MAX ) {
			update_option( self::STREAK, $n, false );
			return;
		}
		self::set( false );
		update_option( self::STREAK, 0, false );
		$out['paused'] = true;
		self::admin_note( 'catchup_paused', self::line_label(), '', sprintf(
			/* translators: %d: how many runs */
			__( 'Sending to the billing system turned itself off: %d runs in a row stopped because the billing system refused what was sent. Look at Check by hand and at the last run, then turn it on again.', 'zorderz' ), self::STREAK_MAX
		) );
		self::log( self::STREAK_MAX . ' runs in a row stopped on refused writes; the line turned itself off.' );
	}

	/* ─────────────────────────── what an administrator reads ─────────────────────────── */

	/** The last run's counts, with the notes and "Dates to check" beside them. */
	public static function last(): array {
		$l                        = get_option( self::LAST, array() );
		$l                        = is_array( $l ) ? $l : array();
		$l['notes']               = self::admin_notes();
		$l['dates_check']         = self::dates_list();
		$l['dates_check_dropped'] = max( 0, (int) get_option( self::DATES_DROPPED, 0 ) );
		return $l;
	}

	/** Notes: [ { code, number, fb_id, message, at, count? } ], the newest last; message is ready to show. */
	public static function admin_notes(): array {
		$n = get_option( self::NOTES, array() );
		return is_array( $n ) ? array_values( array_filter( $n, 'is_array' ) ) : array();
	}

	/** The name a note about the sending itself, not about one document, carries. */
	private static function line_label(): string {
		return __( 'Sending', 'zorderz' );
	}

	/** One note per code and number, the newest words; the same note again changes nothing. Also in the activity log. */
	private static function admin_note( string $code, string $number, string $fb_id, string $message, string $doc_id = '' ): void {
		$fb_id = self::bill_id( $fb_id );
		if ( '' === $number ) {
			$number = '' !== $fb_id ? $fb_id : (string) preg_replace( '/[^a-z0-9_]/', '', $doc_id );
		}
		$all = self::admin_notes();
		foreach ( $all as $x ) {
			if ( $code === ( $x['code'] ?? '' ) && $number === ( $x['number'] ?? '' ) && $message === ( $x['message'] ?? '' ) ) {
				return;
			}
		}
		self::save_note( $all, $code, $number, array( 'code' => $code, 'number' => $number, 'fb_id' => $fb_id, 'message' => $message, 'at' => self::iso() ) );
		self::log( $number . ( '' !== $fb_id && $fb_id !== $number ? ' (billing id ' . $fb_id . ')' : '' ) . ': ' . $code . '.' );
		self::audit( $code, $number . ': ' . $message, $number, $fb_id );
	}

	/** @param string|null $number null: every note with this code is replaced, whatever its number. */
	private static function save_note( array $all, string $code, ?string $number, array $note ): void {
		$kept   = array_values( array_filter( $all, static function ( $x ) use ( $code, $number ) {
			return ! ( $code === ( $x['code'] ?? '' ) && ( null === $number || $number === ( $x['number'] ?? '' ) ) );
		} ) );
		$kept[] = $note;
		update_option( self::NOTES, array_slice( $kept, -50 ), false );
	}

	private static function clear_note( string $code, string $number ): void {
		$all  = self::admin_notes();
		$kept = array_values( array_filter( $all, static function ( $x ) use ( $code, $number ) {
			return ! ( $code === ( $x['code'] ?? '' ) && $number === ( $x['number'] ?? '' ) );
		} ) );
		if ( count( $kept ) !== count( $all ) ) {
			update_option( self::NOTES, $kept, false );
		}
	}

	/** The site's activity log. It never stops the work it tells about. */
	private static function audit( string $code, string $words, string $number, string $fb_id ): void {
		if ( ! class_exists( 'ZDZ_Admin_Dashboard' ) ) {
			return;
		}
		try {
			ZDZ_Admin_Dashboard::log_action( 0, 'desk_' . $code, __( 'Document desk', 'zorderz' ) . ': ' . $words, 'estimate-creator', array( 'number' => $number, 'fb_id' => $fb_id, 'code' => $code ) );
		} catch ( \Throwable $e ) {
			self::log( 'the activity log refused a note (' . get_class( $e ) . ').' );
		}
	}

	/** The CRM lead worker's way to the notes: its own codes only, about a desk document. */
	public static function add_note( string $code, string $number, string $message ): void {
		if ( in_array( $code, self::LEAD_CODES, true ) && 1 === preg_match( self::TEMP, $number ) ) {
			self::admin_note( $code, $number, '', $message );
		}
	}

	/** The sealed history's two notes, history_paused and history_late (ZEST_History_Copy); no words: the note goes. */
	public static function history_note( string $code, string $message ): void {
		$label = __( 'History', 'zorderz' );
		if ( '' === $message ) {
			self::clear_note( $code, $label );
			return;
		}
		self::admin_note( $code, $label, '', $message );
	}

	/** The billing system moved a date and the app put it back: one note that counts them, the latest named. */
	private static function put_back_note( string $kind, string $num, string $fid, string $want, string $moved ): void {
		$all = self::admin_notes();
		$n   = 1;
		foreach ( $all as $x ) {
			if ( 'date_put_back' === ( $x['code'] ?? '' ) ) {
				$n = max( $n, max( 1, (int) ( $x['count'] ?? 1 ) ) + 1 );
			}
		}
		$latest = 'invoice' === $kind
			/* translators: 1, 2: dates */
			? sprintf( __( 'The latest: this invoice, from %1$s to %2$s, and back.', 'zorderz' ), $want, $moved )
			/* translators: 1, 2: dates */
			: sprintf( __( 'The latest: this estimate, from %1$s to %2$s, and back.', 'zorderz' ), $want, $moved );
		/* translators: %d: how many documents */
		$message = sprintf( _n( 'The billing system moved %d document\'s date when the app wrote to it; the app put it back.', 'The billing system moved %d documents\' dates when the app wrote to them; the app put each back.', $n, 'zorderz' ), $n ) . ' ' . $latest;
		self::save_note( $all, 'date_put_back', null, array( 'code' => 'date_put_back', 'number' => $num, 'fb_id' => $fid, 'message' => $message, 'at' => self::iso(), 'count' => $n ) );
		self::log( ( '' !== $num ? $num . ' (billing id ' . $fid . ')' : 'billing id ' . $fid ) . ': date_put_back (' . $want . ').' );
		self::audit( 'date_put_back', $num . ': ' . $latest, $num, $fid );
	}

	/* ─────────────────────────── dates to check ─────────────────────────── */

	/**
	 * "Dates to check": documents whose date the app left as the billing system shows it, because it could not tell whether
	 * the billing system or a person changed it. [ { key, kind, number, fb_id, knew, now, why, at } ], no personal data.
	 */
	private static function dates_list(): array {
		$out = array();
		$all = get_option( self::DATES_CHECK, array() );
		foreach ( is_array( $all ) ? $all : array() as $k => $e ) {
			if ( is_array( $e ) ) {
				$out[] = array( 'key' => (string) $k ) + $e;
			}
		}
		return $out;
	}

	/**
	 * An administrator has looked at the entries drawn on their screen ($seen: key => its time): exactly those go. One that
	 * came, or came again, since stays. How many went, or 'busy' while a run holds the lists.
	 *
	 * @return int|string
	 */
	public static function dates_check_clear( array $seen = array(), int $dropped_seen = 0 ) {
		if ( ! self::lock() ) {
			return 'busy';
		}
		try {
			$all  = get_option( self::DATES_CHECK, array() );
			$all  = is_array( $all ) ? $all : array();
			$gone = 0;
			foreach ( $seen as $k => $at ) {
				$k = (string) $k;
				if ( is_array( $all[ $k ] ?? null ) && is_string( $at ) && '' !== $at && (string) ( $all[ $k ]['at'] ?? '' ) <= $at ) {
					unset( $all[ $k ] );
					$gone++;
				}
			}
			if ( $gone ) {
				update_option( self::DATES_CHECK, $all, false );
			}
			if ( $dropped_seen > 0 ) {
				update_option( self::DATES_DROPPED, max( 0, (int) get_option( self::DATES_DROPPED, 0 ) - $dropped_seen ), false );
			}
			return $gone;
		} finally {
			self::unlock();
		}
	}

	/** One document to "Dates to check" (one entry each, the newest); past the cap the oldest go and are counted. */
	private static function date_check( string $kind, string $num, string $fid, string $knew, string $now, string $why ): void {
		$fid  = self::bill_id( $fid );
		$kind = 'invoice' === $kind ? 'invoice' : 'estimate';
		$knew = self::ymd( $knew );
		$now  = self::ymd( $now );
		$all  = get_option( self::DATES_CHECK, array() );
		$all  = is_array( $all ) ? $all : array();
		$key  = $kind . ':' . ( '' !== $fid ? $fid : $num );
		unset( $all[ $key ] );
		$all[ $key ] = array( 'kind' => $kind, 'number' => $num, 'fb_id' => $fid, 'knew' => $knew, 'now' => $now, 'why' => (string) preg_replace( '/[^a-z_]/', '', $why ), 'at' => self::iso() );
		$dropped     = max( 0, count( $all ) - self::DATES_CAP );
		if ( $dropped ) {
			$all = array_slice( $all, $dropped, null, true );
			update_option( self::DATES_DROPPED, max( 0, (int) get_option( self::DATES_DROPPED, 0 ) ) + $dropped, false );
		}
		update_option( self::DATES_CHECK, $all, false );
		self::log( ( '' !== $num ? $num . ' (billing id ' . $fid . ')' : 'billing id ' . $fid ) . ': date to check (' . $why . '; knew ' . ( '' !== $knew ? $knew : 'none' ) . ', now ' . ( '' !== $now ? $now : 'unread' ) . '); left as the billing system shows it.' );
		self::audit( 'date_to_check', ( '' !== $num ? $num : $fid ) . ': ' . __( 'the app could not tell whether the billing system or a person changed this document\'s date, so it left it as it is (Dates to check).', 'zorderz' ), $num, $fid );
	}

	/* ─────────────────────────── words said in more than one place ─────────────────────────── */

	private static function words( string $key ): string {
		switch ( $key ) {
			case 'NO_TIME':
				return __( 'Not enough time left in this request; nothing was sent. Try again.', 'zorderz' );
			case 'NOT_WAITING':
				return __( 'It is not waiting to be sent; nothing was sent.', 'zorderz' );
			case 'NO_EMAIL':
				return __( 'No email and no customer picked: add the customer\'s email on the desk, or pick the customer; nothing was sent.', 'zorderz' );
			case 'OUT_OF_TIME':
				return __( 'the run ran out of time; nothing was sent.', 'zorderz' );
			case 'NO_RECORD':
				return __( 'this site could not note, or read, what it has sent; nothing was sent.', 'zorderz' );
			case 'NOT_REACHED':
				return __( 'the billing system could not be reached; nothing was sent.', 'zorderz' );
			case 'GONE':
				return __( 'the billing system no longer has the invoice this payment is for (it may have been deleted there); nothing was sent. If the payment still stands, record it there by hand, then press Entered by hand.', 'zorderz' );
			case 'HAND':
				return __( 'Enter it in the billing system by hand, then press Entered by hand.', 'zorderz' );
			case 'NOT_EMAILED':
				return __( 'This invoice still owes money and was never emailed from the desk, so it stays a draft in the billing system; nobody is emailed. It is marked sent once the billing system shows it paid in full.', 'zorderz' );
			case 'REMINDERS':
				return __( 'The billing system has late reminders on for this invoice, so it stays a draft and nobody is emailed.', 'zorderz' );
			case 'REMINDERS_NONE':
				return __( 'The billing system showed no late-reminder settings for this invoice, so it stays a draft and nobody is emailed.', 'zorderz' );
			case 'REMINDERS_UNSURE':
				return __( 'The billing system did not show this invoice\'s late reminders as off, so it stays a draft and nobody is emailed.', 'zorderz' );
			case 'MARK_WAITED':
				return __( 'This invoice, or a payment on it, was still not in the billing system after 7 days of waiting, so it was not marked sent; it stays a draft.', 'zorderz' );
		}
		return '';
	}
}
