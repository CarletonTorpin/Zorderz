<?php
/**
 * ZEST_Follow_Clock - where each open estimate stands in the business's own follow-up rhythm.
 *
 * A business follows its open estimates up in a rhythm: a nudge when an estimate was sent and not opened, a follow-up
 * when it was opened and nobody answered, a rest once enough days went by, one last check later, and then it is older.
 * This class works out the step each estimate is at, and one line that says so.
 *
 *   stage       due  on the list  line (examples)
 *   waiting     no   yes          Sent 3 days ago · opened  |  Texted yesterday
 *   unopened    yes  yes          Sent 2 days ago, not opened · ask them to check spam
 *   due         yes  yes          Opened, no answer in 7 days · follow up
 *   replied     yes  yes          Replied on the estimate · answer them
 *   resting     no   no           No answer in 16 days · resting until Dec 30
 *   last_check  yes  yes          No answer in 30 days · last check: ready to go?
 *   last_done   no   yes          Last check yesterday, no answer · older from Jan 14
 *   older       no   no           No answer since Nov 1
 *   declined, closed, draft: no line, never due (declined estimates have their own group; closed is not open)
 *
 * THE RHYTHM is the business's (option zest_follow_rhythm: Zorderz -> Settings, or rules.yml
 * estimates.followup.rhythm): whether the lines are on at all (off until an administrator turns them on) and five
 * numbers of days (DEFAULTS where nothing valid is stored).
 *
 * TWO CLOCKS. "Age" counts from the send, or the newest ANSWER (a reached or already-handled answer, or a reopen): the
 * estimate rests when nothing came from the customer for that long, so a try never moves it. "Since" counts from the
 * newest TOUCH (an answer, or any try: left a message, tried to call, texted, emailed): a try restarts the wait for the
 * next follow-up. Both are whole calendar days by the site's own date: sent at 23:50 and read at 00:10 is one day.
 *
 * WHAT IT READS is this site's own, with no call to the billing system or the CRM: this app's estimate row (sent_at;
 * billing_status, the billing system's own number, read as a word through ZEST_FreshBooks::follow_signal(); and
 * billing_status_at, the moment this site noticed it, kept by keep_status()) and the estimate's follow-up rows. All
 * times are UTC. A status that is not known never reads as "not opened": the line then says only what is known.
 *
 * stage() is pure: dates in, words out. for_rows() gathers the inputs of many rows in three queries.
 *
 * THE DESK. An estimate the Document desk emailed again has its newest send, and whether the customer opened our page of
 * it, in one small option (DESK_MAP: times only, no name, email or address). desk_mark() writes it, and
 * desk_apply() reads it over the row's own send.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Follow_Clock {

	const OPTION = 'zest_follow_rhythm';

	/** Days: a nudge when not opened, a follow-up when quiet, off the list, the one last check, older. */
	const DEFAULTS = array( 'not_opened' => 2, 'due' => 7, 'rest' => 14, 'last_check' => 30, 'older' => 90 );
	const MAX_DAYS = 365;

	/** This app's row states in which an estimate is still undecided (ZEST_Followup_Ajax::OPEN_STATES). */
	const OPEN_STATUSES = array( 'created', 'stub', 'open', 'updated', 'sent' );

	/** The stages that need someone now. */
	const DUE = array( 'unopened', 'due', 'replied', 'last_check' );
	/** The stages on the follow-up list (the others are resting, older, or not open). */
	const ON_LIST = array( 'waiting', 'unopened', 'due', 'replied', 'last_check', 'last_done' );

	/** What the billing system's status says, and how far along it is: a kept status is only ever raised. */
	const RANK = array( 'draft' => 0, 'sent' => 1, 'viewed' => 2, 'replied' => 3, 'customer_accepted' => 4, 'invoiced' => 5 );

	/** The tries one press may record (the channel each is kept with). */
	const LOG_KINDS = array( 'voicemail', 'call', 'text', 'email' );

	/** The due list is kept this long (other apps ask for it on every page). */
	const DUE_CACHE = 'zest_fu_due_ids';
	const DUE_TTL   = 120;
	const DUE_ROWS  = 3000;

	/** Billing estimate id => { s: the desk's newest send, o: when the customer opened our page of it }, UTC. */
	const DESK_MAP  = 'zest_desk_old_clock';
	const DESK_MAX  = 2000;
	const DESK_LOCK = 'zest_desk_old_clock';
	/** A row's own send within this many seconds after the desk's is that same send (the desk stamps the row too). */
	const DESK_GRACE_S = 120;

	private static $rhythm    = null;
	private static $desk_memo = null;

	/** Forget what this request read (the rhythm, the desk's map): after a setting is saved, and in tests. */
	public static function reset(): void {
		self::$rhythm    = null;
		self::$desk_memo = null;
	}

	/* ================================================================ the rhythm */

	/** Five whole numbers of days in order (a missing one is Core's); null when they are not a rhythm. Pure. */
	public static function valid_days( $v ): ?array {
		$out = array();
		foreach ( self::DEFAULTS as $k => $core ) {
			$n = is_array( $v ) && array_key_exists( $k, $v ) && '' !== $v[ $k ] && null !== $v[ $k ] ? $v[ $k ] : $core;
			if ( ! is_scalar( $n ) || is_bool( $n ) || ! preg_match( '/\A[1-9]\d{0,2}\z/', trim( (string) $n ) ) || (int) $n > self::MAX_DAYS ) {
				return null;
			}
			$out[ $k ] = (int) $n;
		}
		$order = max( $out['not_opened'], $out['due'] ) < $out['rest'] && $out['rest'] < $out['last_check'] && $out['last_check'] < $out['older'];
		return $order ? $out : null;
	}

	/** What the setting's form or a pack hands over, as it is stored: { enabled, the five days }; null = not a rhythm. */
	public static function clean( $v ): ?array {
		$days = is_array( $v ) ? self::valid_days( $v ) : null;
		return null === $days ? null : array( 'enabled' => ! empty( $v['enabled'] ) ) + $days;
	}

	/** The rhythm in force: { enabled, not_opened, due, rest, last_check, older }. */
	public static function rhythm(): array {
		if ( null === self::$rhythm ) {
			$v = function_exists( 'get_option' ) ? get_option( self::OPTION, array() ) : array();
			$v = is_array( $v ) ? $v : array();
			$r = array( 'enabled' => ! empty( $v['enabled'] ) ) + ( self::valid_days( $v ) ?? self::DEFAULTS );
			/**
			 * The follow-up rhythm of open estimates. An answer that is not five whole numbers of days in order leaves the
			 * stored one in force.
			 *
			 * @param array $r { enabled: bool, not_opened, due, rest, last_check, older: days }
			 */
			$f = function_exists( 'apply_filters' ) ? self::clean( apply_filters( 'zest_follow_rhythm', $r ) ) : null;
			self::$rhythm = null === $f ? $r : $f;
		}
		return self::$rhythm;
	}

	/** Has the business turned the lines and the three buttons on? */
	public static function on(): bool {
		return ! empty( self::rhythm()['enabled'] );
	}

	/* ================================================================ the rule (pure) */

	/**
	 * One estimate's stage.
	 *
	 * @param array      $in {
	 *     sent         Y-m-d   the site's date it was sent ('' = never: a draft)
	 *     signal       string  what the billing system's status says (RANK's words); '' = not known
	 *     replied_on   Y-m-d   the site's date a reply was noticed ('' = not noticed, or not known when)
	 *     replied_open bool    optional: the reply came after the newest touch and the newest send, to the second
	 *     answer_on    Y-m-d   the newest answer or reopen ('' = none)
	 *     touch_on     Y-m-d   the newest touch: an answer or a try ('' = none)
	 *     touch_kind   string  'try' | 'reached' | 'handled' | 'reopened' | ''
	 *     touch_how    string  the touch's channel
	 *     declined     bool    the customer said no
	 *     closed       bool    accepted, invoiced, or not open in this app
	 * }
	 * @param string     $today  Y-m-d, the site's date now
	 * @param array|null $rhythm the five numbers of days; the one in force when not given
	 * @return array{stage:string,due:bool,on_list:bool,line:string,age:int,since:int,back_on:string}
	 */
	public static function stage( array $in, string $today, ?array $rhythm = null ): array {
		$d      = null !== $rhythm ? $rhythm + self::DEFAULTS : self::rhythm();
		$out    = static function ( string $stage, string $line, int $age = 0, int $since = 0, string $back = '' ) {
			return array(
				'stage'   => $stage,
				'due'     => in_array( $stage, self::DUE, true ),
				'on_list' => in_array( $stage, self::ON_LIST, true ),
				'line'    => $line,
				'age'     => $age,
				'since'   => $since,
				'back_on' => $back,
			);
		};
		$signal = (string) ( $in['signal'] ?? '' );
		if ( ! empty( $in['closed'] ) || in_array( $signal, array( 'customer_accepted', 'invoiced' ), true ) ) {
			return $out( 'closed', '' );
		}
		if ( ! empty( $in['declined'] ) || 'declined' === $signal ) {
			return $out( 'declined', '' );
		}
		$sent = self::ymd( (string) ( $in['sent'] ?? '' ) );
		if ( '' === $sent || 'draft' === $signal ) {
			return $out( 'draft', '' );
		}
		$today  = self::ymd( $today );
		$answer = self::ymd( (string) ( $in['answer_on'] ?? '' ) );
		$touch  = self::ymd( (string) ( $in['touch_on'] ?? '' ) );
		// The clocks never start before the estimate went out, whatever was recorded on it earlier.
		$base   = max( $sent, $answer );
		$age    = self::days( $base, $today );
		$since  = self::days( max( $base, $touch ), $today );
		$known  = in_array( $signal, array( 'sent', 'viewed', 'replied' ), true );
		$opened = 'viewed' === $signal || 'replied' === $signal;

		// Replied on the estimate, and nothing recorded or sent since. Bounded, so an old reply nobody recorded does not
		// stay on the list for ever: until it is "older", or, when the day it came is not known, until it would rest.
		$rep = self::ymd( (string) ( $in['replied_on'] ?? '' ) );
		if ( 'replied' === $signal && ( '' === $rep || $rep >= $sent ) && ( '' !== $rep ? self::days( $rep, $today ) < $d['older'] : $age < $d['rest'] ) ) {
			// To the second when the inputs know it: a text at 09:00 and a reply at 15:00 the same day is still to answer.
			$open = array_key_exists( 'replied_open', $in ) ? (bool) $in['replied_open'] : max( $touch, $answer ) < max( $sent, $rep );
			if ( $open ) {
				return $out( 'replied', __( 'Replied on the estimate · answer them', 'zorderz' ), $age, $since );
			}
		}
		if ( $age >= $d['older'] ) {
			/* translators: %s: a date */
			return $out( 'older', sprintf( __( 'No answer since %s', 'zorderz' ), self::day_words( $base, $today, true ) ), $age, $since );
		}
		if ( $age >= $d['last_check'] ) {
			if ( '' !== $touch && $touch >= self::add_days( $base, $d['last_check'] ) ) {
				/* translators: 1: when ("yesterday", "3 days ago", a date), 2: a date */
				return $out( 'last_done', sprintf( __( 'Last check %1$s, no answer · older from %2$s', 'zorderz' ), self::day_words( $touch, $today ), self::day_words( self::add_days( $base, $d['older'] ), $today, true ) ), $age, $since );
			}
			/* translators: %d: a number of days */
			return $out( 'last_check', sprintf( __( 'No answer in %d days · last check: ready to go?', 'zorderz' ), $age ), $age, $since );
		}
		if ( $age >= $d['rest'] ) {
			$back = self::add_days( $base, $d['last_check'] );
			/* translators: 1: a number of days, 2: a date */
			return $out( 'resting', sprintf( __( 'No answer in %1$d days · resting until %2$s', 'zorderz' ), $age, self::day_words( $back, $today, true ) ), $age, $since, $back );
		}
		$did  = '' !== $touch ? self::touch_words( $in ) : '';
		$when = self::day_words( '' !== $did ? $touch : $sent, $today );
		if ( $known && ! $opened ) {
			if ( $since >= $d['not_opened'] ) {
				return $out( 'unopened', '' !== $did
					/* translators: 1: what was done last ("Texted"), 2: when */
					? sprintf( __( 'Not opened · %1$s %2$s · ask them to check spam', 'zorderz' ), $did, $when )
					/* translators: %s: when */
					: sprintf( __( 'Sent %s, not opened · ask them to check spam', 'zorderz' ), $when ), $age, $since );
			}
			return $out( 'waiting', '' !== $did
				/* translators: 1: what was done last ("Texted"), 2: when */
				? sprintf( __( '%1$s %2$s · not opened yet', 'zorderz' ), $did, $when )
				/* translators: %s: when */
				: sprintf( __( 'Sent %s · not opened yet', 'zorderz' ), $when ), $age, $since );
		}
		if ( $since >= $d['due'] ) {
			if ( '' !== $did ) {
				/* translators: 1: what was done last ("Texted"), 2: when */
				$line = sprintf( __( '%1$s %2$s, no answer · follow up', 'zorderz' ), $did, $when );
			} elseif ( $known ) {
				/* translators: %d: a number of days */
				$line = sprintf( _n( 'Opened, no answer in %d day · follow up', 'Opened, no answer in %d days · follow up', $since, 'zorderz' ), $since );
			} else {
				/* translators: %s: when */
				$line = sprintf( __( 'Sent %s, no answer · follow up', 'zorderz' ), $when );
			}
			return $out( 'due', $line, $age, $since );
		}
		if ( '' !== $did ) {
			return $out( 'waiting', $did . ' ' . $when, $age, $since );
		}
		return $out( 'waiting', $known
			/* translators: %s: when */
			? sprintf( __( 'Sent %s · opened', 'zorderz' ), $when )
			/* translators: %s: when */
			: sprintf( __( 'Sent %s', 'zorderz' ), $when ), $age, $since );
	}

	/** What the newest touch was, in words ("Texted", "Talked with them", "Reopened"); '' when there is none. */
	public static function touch_words( array $in ): string {
		$kind = (string) ( $in['touch_kind'] ?? '' );
		$how  = (string) ( $in['touch_how'] ?? '' );
		if ( 'try' === $kind ) {
			return self::try_words( $how );
		}
		if ( 'reopened' === $kind ) {
			return __( 'Reopened', 'zorderz' );
		}
		if ( 'handled' === $kind ) {
			return __( 'Followed up', 'zorderz' );
		}
		if ( 'reached' === $kind ) {
			$w = array(
				'text'      => __( 'Heard back by text', 'zorderz' ),
				'email'     => __( 'Heard back by email', 'zorderz' ),
				'in_person' => __( 'Met them', 'zorderz' ),
			);
			return $w[ $how ] ?? __( 'Talked with them', 'zorderz' );
		}
		return '';
	}

	/** A try in words, by its channel. */
	public static function try_words( string $how ): string {
		$w = array(
			'voicemail' => __( 'Left a message', 'zorderz' ),
			'call'      => __( 'Tried to call', 'zorderz' ),
			'text'      => __( 'Texted', 'zorderz' ),
			'email'     => __( 'Emailed', 'zorderz' ),
		);
		return $w[ $how ] ?? __( 'Tried', 'zorderz' );
	}

	/** Whole calendar days from $a to $b (both Y-m-d); never negative. */
	public static function days( string $a, string $b ): int {
		$x = self::noon( $a );
		$y = self::noon( $b );
		return $x && $y ? max( 0, (int) round( ( $y - $x ) / 86400 ) ) : 0;
	}

	/** Noon UTC on a date, so a daylight-saving change never makes a day longer or shorter; 0 when it is not one. */
	private static function noon( string $ymd ): int {
		$d = self::ymd( $ymd );
		return '' !== $d ? (int) strtotime( $d . ' 12:00:00 UTC' ) : 0;
	}

	public static function add_days( string $ymd, int $n ): string {
		$t = self::noon( $ymd );
		return $t ? gmdate( 'Y-m-d', $t + $n * 86400 ) : '';
	}

	/**
	 * "today", "yesterday", "3 days ago" (up to 13), else the date as the business writes it ("Dec 3" or "3 Dec"; with
	 * the year when it is another one). $plain: always the date.
	 */
	public static function day_words( string $ymd, string $today, bool $plain = false ): string {
		$ymd   = self::ymd( $ymd );
		$today = self::ymd( $today );
		if ( '' === $ymd ) {
			return '';
		}
		if ( ! $plain && $ymd <= $today ) {
			$n = self::days( $ymd, $today );
			if ( 0 === $n ) {
				return __( 'today', 'zorderz' );
			}
			if ( 1 === $n ) {
				return __( 'yesterday', 'zorderz' );
			}
			if ( $n < 14 ) {
				/* translators: %d: a number of days */
				return sprintf( _n( '%d day ago', '%d days ago', $n, 'zorderz' ), $n );
			}
		}
		return self::date_words( $ymd, substr( $ymd, 0, 4 ) !== substr( $today, 0, 4 ) );
	}

	/** A date as the business writes it in a sentence: "Dec 3" or "3 Dec", with the year when $year. */
	public static function date_words( string $ymd, bool $year = false ): string {
		$t = self::noon( $ymd );
		if ( ! $t ) {
			return '';
		}
		$f = $year ? 'M j, Y' : 'M j';
		$f = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_text' ) ? (string) ZDZ_Business_Profile::date_text( $f ) : $f;
		return function_exists( 'wp_date' ) ? (string) wp_date( $f, $t, new DateTimeZone( 'UTC' ) ) : gmdate( $f, $t );
	}

	/** 'Y-m-d' from anything that starts with one; '' otherwise. */
	public static function ymd( string $s ): string {
		return preg_match( '/\A(\d{4}-\d{2}-\d{2})/', trim( $s ), $m ) && '0000-00-00' !== $m[1] ? $m[1] : '';
	}

	/* ================================================================ the inputs (reads only) */

	/** The site's date for a UTC time ('Y-m-d H:i:s'); '' for none. */
	public static function utc_day( string $utc ): string {
		if ( '' === self::ymd( $utc ) ) {
			return '';
		}
		return function_exists( 'get_date_from_gmt' ) ? self::ymd( (string) get_date_from_gmt( $utc, 'Y-m-d' ) ) : self::ymd( $utc );
	}

	/** When the estimate was made, as a UTC time like the row's others: created_at alone is kept in the site's own time. */
	private static function made_utc( array $r ): string {
		$at = (string) ( $r['created_at'] ?? '' );
		return '' !== self::ymd( $at ) && function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( $at ) : $at;
	}

	/** The site's date today. */
	public static function today(): string {
		return function_exists( 'current_time' ) ? self::ymd( (string) current_time( 'Y-m-d' ) ) : gmdate( 'Y-m-d' );
	}

	/** Is billing_status_at there yet (this app's upgrade adds it)? Until then nothing reads or writes it. */
	public static function has_status_at(): bool {
		return function_exists( 'get_option' ) && version_compare( (string) get_option( 'zest_db_version', '0' ), '1.29.0', '>=' );
	}

	/** What the billing system's number means here: one of RANK's words, 'declined', or ''. */
	public static function signal( $status ): string {
		return class_exists( 'ZEST_FreshBooks' ) && method_exists( 'ZEST_FreshBooks', 'follow_signal' ) ? ZEST_FreshBooks::follow_signal( (int) $status ) : '';
	}

	/** Is this row one the clock speaks for at all? An estimate of this app's; never a test one. */
	public static function open_row( array $r ): bool {
		return (int) ( $r['id'] ?? 0 ) > 0 && 'estimate' === (string) ( $r['doc_type'] ?? 'estimate' ) && empty( $r['pv_test'] ) && empty( $r['pv_removed_at'] );
	}

	/**
	 * Each row's stage: [ row id => stage() + { sent, signal, number } ]. Rows the clock does not speak for are left out.
	 *
	 * @param array[] $rows this app's estimate rows (cols())
	 */
	public static function for_rows( array $rows, string $today = '' ): array {
		$today = '' !== $today ? $today : self::today();
		$keep  = array();
		$bids  = array();
		foreach ( $rows as $r ) {
			if ( is_array( $r ) && self::open_row( $r ) ) {
				$keep[ (int) $r['id'] ] = $r;
				if ( '' !== (string) ( $r['billing_doc_id'] ?? '' ) ) {
					$bids[] = (string) $r['billing_doc_id'];
				}
			}
		}
		$fu   = self::followups( array_keys( $keep ) );
		$same = self::siblings( $bids );
		$desk = self::desk_map( $bids );
		$out  = array();
		foreach ( $keep as $id => $r ) {
			$b = (string) ( $r['billing_doc_id'] ?? '' );
			$r = self::desk_apply( self::merge( $r, $same[ $b ] ?? null ), $desk[ $b ] ?? null );
			$in         = self::inputs( $r, $fu[ $id ] ?? array() );
			$out[ $id ] = self::stage( $in, $today ) + array( 'sent' => $in['sent'], 'signal' => $in['signal'], 'number' => ltrim( (string) ( $r['billing_doc_num'] ?? '' ), '#' ) );
		}
		return $out;
	}

	/**
	 * Where estimates stand that the billing system itself sent, though this app's rows say they never went out: from the day on
	 * the document there, how far along it is there, and what was recorded here. [ row id => { day: Y-m-d, st: 2 sent, 3 viewed, 4
	 * replied } ] in, [ row id => stage() ] out.
	 */
	public static function as_sent( array $sent, string $today = '' ): array {
		$today = '' !== $today ? $today : self::today();
		$fu    = self::followups( array_keys( $sent ) );
		$out   = array();
		foreach ( $sent as $id => $s ) {
			$noon                = (string) $s['day'] . ' 12:00:00';   // on the site's clock: the day must stay that day
			$out[ (int) $id ] = self::stage( self::inputs( array(
				'status'       => 'sent',
				'clock_signal' => array( 2 => 'sent', 3 => 'viewed', 4 => 'replied' )[ (int) $s['st'] ] ?? '',
				'sent_at'      => function_exists( 'get_gmt_from_date' ) ? (string) get_gmt_from_date( $noon ) : $noon,
			), $fu[ (int) $id ] ?? array() ), $today );
		}
		return $out;
	}

	/** Do this app's rows carry a Privacy View account's test marks (pv_test, pv_removed_at)? */
	private static function test_marks(): bool {
		return class_exists( 'ZEST_Privacy_View' ) && method_exists( 'ZEST_Privacy_View', 'has_col' ) && ZEST_Privacy_View::has_col();
	}

	/**
	 * Every row this app holds of these billing estimates, read as one: [ billing id => { sent: the newest send, closed: any
	 * of them was accepted or invoiced } ]. Where there are two rows or more, also { status, noticed }: the billing
	 * system's status on the newest row that went out, with the EARLIEST moment a row of the estimate was seen at it (a
	 * row made later is only noticed later: that is when this site looked again, not when the customer replied).
	 */
	public static function siblings( array $billing_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $billing_ids ), 'strlen' ) ) );
		$out = array();
		if ( ! $ids || ! class_exists( 'ZEST_DB' ) ) {
			return $out;
		}
		$t    = ZEST_DB::estimates_table();
		$at   = self::has_status_at() ? 'billing_status_at' : "''";
		$live = self::test_marks() ? ' AND pv_removed_at IS NULL' : '';   // a removed test speaks for nothing
		$many = array();
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$ph   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT billing_doc_id AS b, COUNT(*) AS n, MAX(sent_at) AS sent, MAX(CASE WHEN accepted_at IS NOT NULL OR status IN ('accepted','converted') THEN 1 ELSE 0 END) AS closed FROM {$t} WHERE billing_doc_id IN ({$ph}) AND doc_type = 'estimate'{$live} GROUP BY billing_doc_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()), $live one of two fixed texts, and $ph a list of %s, one for each id
				$chunk
			), ARRAY_A );
			foreach ( (array) $rows as $a ) {
				$out[ (string) $a['b'] ] = array( 'sent' => (string) ( $a['sent'] ?? '' ), 'closed' => ! empty( $a['closed'] ) );
				if ( (int) $a['n'] > 1 ) {
					$many[] = (string) $a['b'];
				}
			}
		}
		foreach ( array_chunk( $many, 500 ) as $chunk ) {
			$ph   = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT billing_doc_id AS b, billing_status AS st, {$at} AS noticed FROM {$t} WHERE billing_doc_id IN ({$ph}) AND doc_type = 'estimate'{$live} ORDER BY id DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table()), $at and $live fixed texts, and $ph a list of %s, one for each id
				$chunk
			), ARRAY_A );
			foreach ( (array) $rows as $n ) {
				$one  = &$out[ (string) $n['b'] ];
				$rank = self::RANK[ self::signal( $n['st'] ) ] ?? 0;
				if ( $rank < self::RANK['sent'] ) {
					continue;
				}
				$one['closed'] = $one['closed'] || $rank >= self::RANK['customer_accepted'];
				$one          += array( 'status' => (int) $n['st'], 'noticed' => '' );
				$when          = (string) ( $n['noticed'] ?? '' );
				if ( (int) $n['st'] === $one['status'] && '' !== $when && ( '' === $one['noticed'] || $when < $one['noticed'] ) ) {
					$one['noticed'] = $when;
				}
			}
			unset( $one );
		}
		return $out;
	}

	/** One row read as its whole estimate (siblings()); the row itself when there is nothing to add. */
	public static function merge( array $r, ?array $a ): array {
		if ( $a ) {
			$r['sent_at'] = max( (string) ( $r['sent_at'] ?? '' ), (string) ( $a['sent'] ?? '' ) );
			if ( isset( $a['status'] ) ) {
				$r['billing_status']    = (int) $a['status'];
				$r['billing_status_at'] = (string) ( $a['noticed'] ?? '' );
			}
			if ( ! empty( $a['closed'] ) ) {
				$r['clock_closed'] = true;
			}
		}
		return $r;
	}

	/** One row's inputs for stage(), from the row and its follow-up rows (oldest first). */
	public static function inputs( array $r, array $fu ): array {
		$signal  = array_key_exists( 'clock_signal', $r ) ? (string) $r['clock_signal'] : self::signal( $r['billing_status'] ?? 0 );
		$sent    = self::ymd( (string) ( $r['sent_at'] ?? '' ) ) ? (string) $r['sent_at'] : '';
		$noticed = (string) ( $r['billing_status_at'] ?? '' );
		if ( '' !== $sent && 'draft' === $signal ) {
			// This app sent it, and the billing system's status was not read since: it went out; whether it was opened is
			// not known.
			$signal = '';
		}
		if ( '' === $sent && isset( self::RANK[ $signal ] ) && self::RANK[ $signal ] >= self::RANK['sent'] ) {
			// Sent from the billing system itself: the moment this site noticed, else when the estimate was made.
			$sent = '' !== $noticed ? $noticed : self::made_utc( $r );
		}
		$in = array(
			'sent' => self::utc_day( $sent ), 'signal' => $signal, 'replied_on' => '',
			'answer_on' => '', 'touch_on' => '', 'touch_kind' => '', 'touch_how' => '', 'declined' => false,
			'closed' => ! in_array( (string) ( $r['status'] ?? '' ), self::OPEN_STATUSES, true ) || ! empty( $r['accepted_at'] ) || ! empty( $r['clock_closed'] ),
		);
		$answer = array( '', '', '' );   // when (UTC), kind, how
		$touch  = array( '', '', '' );
		$latest = null;
		foreach ( $fu as $f ) {
			$state = (string) ( $f['state'] ?? '' );
			if ( 'withdrawn' === $state ) {
				continue;   // taken back: it never happened
			}
			if ( 'superseded' !== $state ) {
				$latest = $f;
			}
			if ( 'done' === $state && in_array( (string) ( $f['answer'] ?? '' ), array( 'reached', 'handled' ), true ) && empty( $f['declined'] )
				&& '' !== (string) ( $f['answered_at'] ?? '' ) && (string) $f['answered_at'] >= $answer[0] ) {
				$answer = array( (string) $f['answered_at'], (string) $f['answer'], (string) ( $f['channel'] ?? '' ) );
			}
			if ( '' !== (string) ( $f['reopened_at'] ?? '' ) && (string) $f['reopened_at'] >= $answer[0] ) {
				$answer = array( (string) $f['reopened_at'], 'reopened', '' );
			}
			foreach ( ZEST_Followup::tries_of( $f ) as $t ) {
				$at = (string) ( $t['at'] ?? '' );
				if ( '' !== $at && $at >= $touch[0] ) {   // two presses in one second: the later one, as recorded
					$touch = array( $at, 'try', (string) ( $t['channel'] ?? '' ) );
				}
			}
		}
		if ( '' !== $answer[0] && $answer[0] >= $touch[0] ) {
			$touch = $answer;
		}
		$in['answer_on']  = self::utc_day( $answer[0] );
		$in['touch_on']   = self::utc_day( $touch[0] );
		$in['touch_kind'] = $touch[1];
		$in['touch_how']  = $touch[2];
		if ( 'replied' === $signal && '' !== $noticed ) {
			$in['replied_on']   = self::utc_day( $noticed );
			$in['replied_open'] = $noticed > max( $touch[0], (string) ( $r['sent_at'] ?? '' ) );
		}
		$in['declined'] = $latest && 'done' === (string) $latest['state'] && ! empty( $latest['declined'] );
		return $in;
	}

	/** The follow-up rows of these estimates, oldest first: [ estimate id => rows ]. A missing table reads as none. */
	public static function followups( array $estimate_ids ): array {
		if ( ! $estimate_ids || ! class_exists( 'ZEST_Followup' ) ) {
			return array();
		}
		return (array) ZEST_Followup::quiet( static function () use ( $estimate_ids ) {
			global $wpdb;
			$out = array();
			$t   = ZEST_Followup::table();
			foreach ( array_chunk( array_map( 'intval', $estimate_ids ), 500 ) as $chunk ) {
				$in   = implode( ',', $chunk );
				$rows = $wpdb->get_results( "SELECT id, estimate_id, state, answer, channel, declined, answered_at, reopened_at, try_notes FROM {$t} WHERE estimate_id IN ({$in}) ORDER BY id ASC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name; $in is int-cast ids
				foreach ( (array) $rows as $f ) {
					$out[ (int) $f['estimate_id'] ][] = $f;
				}
			}
			return $out;
		}, array() );
	}

	/** The columns for_rows() and the ownership rule need, for a SELECT. */
	public static function cols(): string {
		$cols = array( 'id', 'billing_doc_id', 'billing_doc_num', 'status', 'billing_status', 'sent_at', 'created_at', 'accepted_at', 'doc_type', 'created_by', 'salesperson', 'customer_name', 'notes' );
		if ( self::has_status_at() ) {
			$cols[] = 'billing_status_at';
		}
		// A Privacy View account's test estimates carry two marks of their own where that part of the app keeps them.
		if ( self::test_marks() ) {
			$cols[] = 'pv_test';
			$cols[] = 'pv_removed_at';
		}
		return implode( ', ', $cols );
	}

	/* ================================================================ what is due */

	/**
	 * The row ids of every open estimate that is due now, whoever asks (ids only: whoever shows them narrows them to what
	 * its viewer may see). Kept for two minutes, and dropped the moment anything changes where an estimate stands
	 * (forget_due()). Never written on a view by an account in Privacy View.
	 *
	 * @return int[]
	 */
	public static function due_ids( string $today = '' ): array {
		global $wpdb;
		if ( ! self::on() || ! class_exists( 'ZEST_DB' ) ) {
			return array();
		}
		$day  = self::today();   // taken once, before the work, so a list made at midnight is never kept as the next day's
		$kept = '' === $today && function_exists( 'get_transient' ) ? get_transient( self::DUE_CACHE ) : false;
		if ( is_array( $kept ) && ( $kept['day'] ?? '' ) === $day ) {
			return array_map( 'intval', (array) ( $kept['ids'] ?? array() ) );
		}
		$in   = implode( ',', array_fill( 0, count( self::OPEN_STATUSES ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare(
			'SELECT ' . self::cols() . ' FROM ' . ZEST_DB::estimates_table() . " WHERE doc_type = 'estimate' AND accepted_at IS NULL AND status IN ({$in}) AND ( sent_at IS NOT NULL OR billing_doc_id <> '' ) ORDER BY id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- fixed column names (cols()), the table name ($wpdb->prefix plus a fixed name) and $in, a list of %s, one for each status
			array_merge( self::OPEN_STATUSES, array( self::DUE_ROWS ) )
		), ARRAY_A );
		$ids  = array();
		foreach ( self::for_rows( (array) $rows, $today ) as $id => $s ) {
			if ( $s['due'] ) {
				$ids[] = (int) $id;
			}
		}
		$ids = self::newest_only( $ids, (array) $rows );
		if ( $ids && class_exists( 'ZEST_Last_Word' ) ) {   // accepted, deleted or archived in the billing system: nobody is told to follow it up
			$due = array_flip( $ids );
			$ids = array_map( static function ( $r ) { return (int) $r['id']; }, ZEST_Last_Word::open_only( array_filter( (array) $rows, static function ( $r ) use ( $due ) { return isset( $due[ (int) $r['id'] ] ); } ) ) );
		}
		if ( '' === $today && function_exists( 'set_transient' ) && ! ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() ) ) {
			set_transient( self::DUE_CACHE, array( 'day' => $day, 'ids' => $ids ), self::DUE_TTL );
		}
		return $ids;
	}

	/** Of these row ids, only the newest row of each billing estimate (a second row of one estimate is not a second one). */
	public static function newest_only( array $ids, array $rows ): array {
		$bill = array();
		$top  = array();
		foreach ( $rows as $r ) {
			$b = (string) ( $r['billing_doc_id'] ?? '' );
			if ( '' !== $b ) {
				$bill[ (int) $r['id'] ] = $b;
				$top[ $b ]              = max( (int) $r['id'], $top[ $b ] ?? 0 );
			}
		}
		return array_values( array_filter( $ids, static function ( $id ) use ( $bill, $top ) {
			return ! isset( $bill[ $id ] ) || $top[ $bill[ $id ] ] === $id;
		} ) );
	}

	/** Something changed where an estimate stands: the due list is worked out again on the next ask. */
	public static function forget_due(): void {
		if ( function_exists( 'delete_transient' ) ) {
			delete_transient( self::DUE_CACHE );
		}
	}

	/* ================================================================ the billing system's status, kept */

	/**
	 * The fields for keeping a status the billing system just reported: its number, and when this site noticed it. ''
	 * for $at keeps "not known when".
	 */
	public static function status_fields( int $new, int $old, string $at = 'now' ): array {
		$f = array( 'billing_status' => $new );
		if ( $new !== $old ) {
			if ( self::has_status_at() ) {
				$at = 'now' === $at ? gmdate( 'Y-m-d H:i:s' ) : $at;
				$f['billing_status_at'] = '' !== $at ? $at : null;
			}
			self::forget_due();
		}
		return $f;
	}

	/**
	 * Keep what the billing system says of an estimate that is not accepted (not sent yet, sent, opened, replied), with
	 * the moment this site noticed, on every row of it. Read already by whoever calls this: it asks the billing system
	 * nothing.
	 *
	 * Only ever raised (a read that lags never takes "opened" back to "sent"), never on a row already accepted (the
	 * acceptance is its own record), and only from the value that was read (a conditional update, so two passes at once
	 * never overwrite each other). The moment is kept only when it is one: the first look at an estimate that is more than
	 * a day old cannot know when it was sent, opened or answered, so it keeps none.
	 *
	 * @param array[] $rows this app's rows of one billing estimate
	 * @param array   $est  the estimate as the billing system gave it
	 * @return int how many rows changed
	 */
	public static function keep_status( array $rows, array $est ): int {
		global $wpdb;
		if ( ! self::on() || ! self::has_status_at() || ! class_exists( 'ZEST_FreshBooks' ) || ! class_exists( 'ZEST_DB' ) ) {
			return 0;
		}
		$new  = ZEST_FreshBooks::status_int( $est );
		$rank = self::RANK[ self::signal( $new ) ] ?? null;
		if ( null === $rank || $rank > self::RANK['replied'] ) {
			return 0;
		}
		$n = 0;
		$t = ZEST_DB::estimates_table();
		foreach ( $rows as $r ) {
			$old  = (int) ( $r['billing_status'] ?? 0 );
			$was  = self::RANK[ self::signal( $old ) ] ?? 0;
			$seen = '' !== (string) ( $r['billing_status_at'] ?? '' ) || $was >= self::RANK['sent'];
			if ( ! empty( $r['accepted_at'] ) || $rank < $was || ( $rank === $was && ( $seen || $old !== $new ) ) ) {
				continue;
			}
			$from = strtotime( max( (string) ( $r['sent_at'] ?? '' ), self::made_utc( $r ) ) . ' UTC' );
			if ( $seen || 0 === $rank || ( $from && time() - $from < 86400 ) ) {
				$n += (int) $wpdb->query( $wpdb->prepare(
					"UPDATE {$t} SET billing_status = %d, billing_status_at = %s WHERE id = %d AND billing_status = %d AND accepted_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
					$new, gmdate( 'Y-m-d H:i:s' ), (int) $r['id'], $old
				) );
			} else {
				$n += (int) $wpdb->query( $wpdb->prepare(
					"UPDATE {$t} SET billing_status = %d, billing_status_at = NULL WHERE id = %d AND billing_status = %d AND accepted_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
					$new, (int) $r['id'], $old
				) );
			}
		}
		if ( $n > 0 ) {
			self::forget_due();
		}
		return $n;
	}

	/* ================================================================ the desk's sends */

	/**
	 * Record that the desk emailed a billing estimate again ('sent'), or that the customer opened our page of it
	 * ('opened'), at $utc (UTC 'Y-m-d H:i:s'; now when ''). "Opened" only for an estimate the map has a send for, only
	 * after that send, and once a send. The map is read fresh and written under one named lock; a customer's page never
	 * waits for that lock (its next opening writes it).
	 */
	public static function desk_mark( string $billing_id, string $what, string $utc = '' ): void {
		global $wpdb;
		if ( '0' === $billing_id || ! preg_match( '/\A[A-Za-z0-9_.:-]{1,50}\z/', $billing_id ) || ! in_array( $what, array( 'sent', 'opened' ), true ) || ! function_exists( 'get_option' ) ) {
			return;
		}
		$utc = '' !== $utc ? $utc : gmdate( 'Y-m-d H:i:s' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/', $utc ) ) {
			return;
		}
		$next = static function () use ( $billing_id, $what, $utc ): ?array {
			$m = self::desk_fresh();
			$e = is_array( $m[ $billing_id ] ?? null ) ? $m[ $billing_id ] : array();
			$s = (string) ( $e['s'] ?? '' );
			$o = (string) ( $e['o'] ?? '' );
			if ( 'opened' === $what ) {
				if ( '' === $s || ( '' !== $o && $o >= $s ) || $utc < $s ) {
					return null;   // no send of it, opened since that send already, or an opening before it
				}
				$m[ $billing_id ]['o'] = $utc;
				return $m;
			}
			if ( $s >= $utc ) {
				return null;
			}
			$e['s'] = $utc;
			unset( $m[ $billing_id ] );
			$m[ $billing_id ] = $e;   // the newest send last: the oldest go first
			return count( $m ) > self::DESK_MAX ? array_slice( $m, -self::DESK_MAX, null, true ) : $m;
		};
		if ( null === $next() ) {
			return;   // nothing to write: nobody waits for a lock
		}
		$got = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::DESK_LOCK, 'opened' === $what ? 0 : 3 ) );
		if ( ! $got && 'opened' === $what ) {
			return;
		}
		try {
			$m = $next();
			if ( null !== $m ) {
				update_option( self::DESK_MAP, $m, false );
				self::$desk_memo = null;
				self::forget_due();
			}
		} finally {
			if ( $got ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::DESK_LOCK ) );
			}
		}
	}

	/** The desk's map as the database holds it now, never this request's own copy. */
	private static function desk_fresh(): array {
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( self::DESK_MAP, 'options' );
			$no = function_exists( 'wp_cache_get' ) ? wp_cache_get( 'notoptions', 'options' ) : false;
			if ( is_array( $no ) && isset( $no[ self::DESK_MAP ] ) && function_exists( 'wp_cache_set' ) ) {
				unset( $no[ self::DESK_MAP ] );
				wp_cache_set( 'notoptions', $no, 'options' );
			}
		}
		$m = get_option( self::DESK_MAP, array() );
		return is_array( $m ) ? $m : array();
	}

	/** The map's entries for these billing ids (read once a request). */
	public static function desk_map( array $billing_ids ): array {
		if ( ! $billing_ids ) {
			return array();
		}
		if ( null === self::$desk_memo ) {
			$m = function_exists( 'get_option' ) ? get_option( self::DESK_MAP, array() ) : array();
			self::$desk_memo = is_array( $m ) ? $m : array();
		}
		return array_filter( array_intersect_key( self::$desk_memo, array_flip( array_map( 'strval', $billing_ids ) ) ), 'is_array' );
	}

	/**
	 * One row with the desk's send. When that is the estimate's newest send (its row has none more than DESK_GRACE_S after
	 * it), the estimate was sent then, and whether it was opened is the desk's answer: our page was opened since, or not.
	 * The billing system's older "opened" is about an earlier email and does not speak for it; a reply, an acceptance and
	 * an invoice still do. A later send from Estimates itself: the row as it is.
	 */
	public static function desk_apply( array $r, ?array $d ): array {
		$s  = is_array( $d ) ? (string) ( $d['s'] ?? '' ) : '';
		$at = '' !== $s ? strtotime( $s . ' UTC' ) : false;
		if ( ! $at ) {
			return $r;
		}
		$own = '' !== (string) ( $r['sent_at'] ?? '' ) ? strtotime( (string) $r['sent_at'] . ' UTC' ) : false;
		if ( $own && $own > $at + self::DESK_GRACE_S ) {
			return $r;
		}
		if ( ! $own || $own < $at ) {
			$r['sent_at'] = $s;
		}
		if ( in_array( self::signal( $r['billing_status'] ?? 0 ), array( 'replied', 'customer_accepted', 'invoiced' ), true ) || ! empty( $r['accepted_at'] ) ) {
			return $r;
		}
		$o = (string) ( $d['o'] ?? '' );
		$r['clock_signal'] = '' !== $o && $o >= $s ? 'viewed' : 'sent';
		return $r;
	}
}
