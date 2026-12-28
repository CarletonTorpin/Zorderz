<?php
/**
 * ZPREP_Install_Date: the install day a job shows in Prep (on its card, in the lead picker, on the cut sheet and in the
 * note to the CRM).
 *
 * WHERE IT COMES FROM. The Jobs app owns the install day, and Prep asks it through two methods and no table:
 *
 *   ZJOB_Install_Date::for_leads( array $lead_ids, int $viewer ) : array              // [ lead id => envelope ]
 *   ZJOB_Install_Date::for_estimate_numbers( array $nums, int $viewer ) : array       // [ number => envelope ]
 *
 * Both are asked, because a job may be known by its estimate before its lead is; a known day from either wins
 * (merge()). Without the Jobs app no line is shown at all.
 *
 * WHAT IS SHOWN is Jobs' own line of words (paper_line(): the day, or that it is not scheduled, or not known), never a
 * date Prep wrote out itself and never a raw one, so an empty date can never be read as a day.
 *
 * WHAT IT CHANGES: nothing. annotate_jobs() adds one key to each card, for the whole list at once; it never drops, sorts
 * or opens one. `status` and `state` are for the look of the chip.
 *
 * A DAY FROM THE PAPERWORK. A card may also carry a day read from its billing documents (`billing_install`,
 * ZPREP_Billing_Chain). It is shown only where Jobs knows no day, marked as a guess (state `estimated`), with the document
 * it came from. precedence() is the one order, and install-merge.js uses the same one in the browser:
 *
 *     Jobs: a known day   >   a day from the paperwork   >   Jobs: not scheduled   >   Jobs: not known
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Install_Date {

	/** The class of the Jobs app that answers: the only one asked here. */
	const RESOLVER = 'ZJOB_Install_Date';

	/**
	 * Is the Jobs app there to answer? When it is not, every method here adds nothing.
	 */
	public static function available(): bool {
		return class_exists( self::RESOLVER );
	}

	/* ================================================================
	 * THE WHOLE LIST
	 * ================================================================ */

	/**
	 * Put `install_fallback` (what a card shows) on every card in $jobs. Each of the two questions
	 * is asked once for the whole list, and each card takes the better of its two answers.
	 *
	 * @param array $jobs   card rows; each may carry 'lead_id' (int) and 'estimate_number' (string).
	 * @param int   $viewer the person asking (Jobs says per row what they may know).
	 * @return array the cards, order and membership unchanged, each with 'install_fallback' when available.
	 */
	public static function annotate_jobs( array $jobs, int $viewer, bool $with_ts = false ): array {
		if ( ! self::available() || empty( $jobs ) ) {
			// No install line at all (not even a guess), and the raw guess never leaves the server.
			foreach ( $jobs as &$job ) {
				if ( is_array( $job ) ) {
					unset( $job['billing_install'] );
				}
			}
			unset( $job );
			return $jobs;
		}

		$lead_ids = array();
		$est_nums = array();
		foreach ( $jobs as $job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$lid = (int) ( $job['lead_id'] ?? 0 );
			if ( $lid > 0 ) {
				$lead_ids[ (string) $lid ] = $lid;
			}
			$num = self::estimate_of( $job );
			if ( '' !== $num ) {
				$est_nums[ $num ] = $num;
			}
		}

		$lead_map = self::resolve_leads( array_values( $lead_ids ), $viewer );
		$est_map  = self::resolve_estimates( array_values( $est_nums ), $viewer );

		foreach ( $jobs as &$job ) {
			if ( ! is_array( $job ) ) {
				continue;
			}
			$raw   = ( isset( $job['billing_install'] ) && is_array( $job['billing_install'] ) ) ? $job['billing_install'] : null;
			$guess = $raw ? self::billing_payload( $raw ) : null;
			$env   = self::resolve_env( $job, $lead_map, $est_map );
			$jobs_payload            = self::fallback_for_envelope( $env );
			$job['install_fallback'] = self::precedence( $jobs_payload, $guess );
			if ( $with_ts ) {
				// Server-side only (the order of the list, the queue counts): the time of the date the card shows, and its day here.
				$job['install_ts']  = self::shown_ts( $job['install_fallback'], $env, $raw );
				$job['install_day'] = self::shown_day( $job['install_fallback'], $env, (int) $job['install_ts'] );
			}
			unset( $job['billing_install'] ); // the raw guess (a UTC datetime) never leaves the server
		}
		unset( $job );

		return $jobs;
	}

	/* ================================================================
	 * PRECEDENCE — one order here and in the browser.
	 * ================================================================ */

	/** The day that date is on, as the site counts days (Y-m-d); '' when the card shows no date. */
	private static function shown_day( ?array $shown, array $env, int $ts ): string {
		if ( $ts <= 0 || ! is_array( $shown ) ) {
			return '';
		}
		return 'billing' === (string) ( $shown['source'] ?? '' ) ? (string) wp_date( 'Y-m-d', $ts ) : substr( (string) ( $env['date'] ?? '' ), 0, 10 );
	}

	/** The unix time of the date a card shows (0 when it shows no date). */
	private static function shown_ts( ?array $shown, array $env, ?array $raw ): int {
		if ( ! is_array( $shown ) ) {
			return 0;
		}
		if ( 'billing' === (string) ( $shown['source'] ?? '' ) ) {
			$t = strtotime( (string) ( $raw['start_utc'] ?? '' ) . ' UTC' );
			return $t ? (int) $t : 0;
		}
		if ( 'known' === (string) ( $shown['state'] ?? '' ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', (string) ( $env['date'] ?? '' ) ) ) {
			$t = strtotime( substr( (string) $env['date'], 0, 10 ) . ' 12:00:00 UTC' );
			return $t ? (int) $t : 0;
		}
		return 0;
	}

	/**
	 * Rank a display payload: 3 a date the jobs app knows, 2 a billing-paperwork guess,
	 * 1 jobs "unscheduled", 0 jobs unknown / not applicable, -1 nothing.
	 */
	public static function display_rank( ?array $p ): int {
		if ( ! is_array( $p ) || '' === (string) ( $p['line'] ?? '' ) ) {
			return -1;
		}
		if ( 'billing' === (string) ( $p['source'] ?? '' ) ) {
			return 2;
		}
		if ( 'known' === (string) ( $p['state'] ?? '' ) ) {
			return 3;
		}
		return 'unscheduled' === (string) ( $p['status'] ?? '' ) ? 1 : 0;
	}

	/**
	 * The payload a card shows: the jobs answer when it is a known date, else the billing guess
	 * when there is one, else the jobs answer (unscheduled / unknown), else null.
	 */
	public static function precedence( ?array $jobs, ?array $guess ): ?array {
		return self::display_rank( $guess ) > self::display_rank( $jobs ) ? $guess : $jobs;
	}

	/**
	 * A billing-paperwork guess as a display payload. The line names the day (and time, when one
	 * was written), the document it was read from, and that more dates exist when they do.
	 * Wording filter: zprep_install_guess_line( $line, $env ).
	 */
	public static function billing_payload( array $env ): ?array {
		$day = (string) ( $env['date'] ?? '' );
		$utc = (string) ( $env['start_utc'] ?? '' );
		if ( '' === $utc || '0000-00-00 00:00:00' === $utc ) {
			return null;
		}
		$ts = strtotime( $utc . ' UTC' );
		if ( ! $ts ) {
			return null;
		}
		$fmt  = ! empty( $env['has_time'] ) ? 'D M j, g:i a' : 'D M j';
		$when = function_exists( 'wp_date' ) ? (string) wp_date( $fmt, $ts ) : gmdate( $fmt, $ts );
		if ( '' === $when && '' !== $day ) {
			$when = $day;
		}
		$doc  = (string) ( $env['doc'] ?? '' );
		$line = '' !== $doc
			/* translators: 1: day (and time), 2: billing document, e.g. "invoice #1001". */
			? sprintf( __( '%1$s · per %2$s', 'zorderz' ), $when, $doc )
			: $when;
		if ( ! empty( $env['spread'] ) ) {
			$line .= ' ' . __( '(+more dates)', 'zorderz' );
		}
		$line = trim( (string) apply_filters( 'zprep_install_guess_line', $line, $env ) );
		if ( '' === $line ) {
			return null;
		}
		return array(
			'line'   => $line,
			'status' => 'scheduled',
			'state'  => 'estimated',
			'source' => 'billing',
		);
	}

	/**
	 * What one job shows, by its lead and its estimate number; null without the Jobs app.
	 *
	 * @param int|null $lead_id
	 * @param string   $estimate_number
	 * @param int      $viewer
	 * @return array|null a display payload {line,status,state}, or null when unavailable.
	 */
	public static function for_reference( ?int $lead_id, string $estimate_number, int $viewer ): ?array {
		if ( ! self::available() ) {
			return null;
		}
		$lead_id = (int) $lead_id;
		$num     = trim( $estimate_number );
		$lead_map = self::resolve_leads( $lead_id > 0 ? array( $lead_id ) : array(), $viewer );
		$est_map  = self::resolve_estimates( '' !== $num ? array( $num ) : array(), $viewer );
		return self::resolve_card(
			array( 'lead_id' => $lead_id, 'estimate_number' => $num ),
			$lead_map,
			$est_map
		);
	}

	/* ================================================================
	 * ASKING JOBS
	 * ================================================================ */

	/** The days of these leads; none when Jobs cannot answer. */
	private static function resolve_leads( array $lead_ids, int $viewer ): array {
		if ( empty( $lead_ids ) || ! self::available() || ! is_callable( array( self::RESOLVER, 'for_leads' ) ) ) {
			return array();
		}
		try {
			$out = ZJOB_Install_Date::for_leads( $lead_ids, $viewer );
			return is_array( $out ) ? $out : array();
		} catch ( \Throwable $e ) {
			return array(); // the list of jobs must not fail for want of a date
		}
	}

	/** The days of these estimates; none when Jobs cannot answer. */
	private static function resolve_estimates( array $est_nums, int $viewer ): array {
		if ( empty( $est_nums ) || ! self::available() || ! is_callable( array( self::RESOLVER, 'for_estimate_numbers' ) ) ) {
			return array();
		}
		try {
			$out = ZJOB_Install_Date::for_estimate_numbers( $est_nums, $viewer );
			return is_array( $out ) ? $out : array();
		} catch ( \Throwable $e ) {
			return array();
		}
	}

	/**
	 * What one card shows, from its two answers (merge()). A card with neither a lead nor a number
	 * says that its day is not known.
	 */
	private static function resolve_card( array $job, array $lead_map, array $est_map ): array {
		return self::fallback_for_envelope( self::resolve_env( $job, $lead_map, $est_map ) );
	}

	/** The merged resolver envelope of one card (see resolve_card()). */
	private static function resolve_env( array $job, array $lead_map, array $est_map ): array {
		$lid = (int) ( $job['lead_id'] ?? 0 );
		$num = self::estimate_of( $job );

		$lead_env = ( $lid > 0 && isset( $lead_map[ (string) $lid ] ) && is_array( $lead_map[ (string) $lid ] ) )
			? $lead_map[ (string) $lid ]
			: null;
		$est_env = ( '' !== $num && isset( $est_map[ $num ] ) && is_array( $est_map[ $num ] ) )
			? $est_map[ $num ]
			: null;

		if ( null === $lead_env && null === $est_env ) {
			return self::unknown_envelope();
		}
		if ( null === $lead_env ) {
			return $est_env;
		}
		if ( null === $est_env ) {
			return $lead_env;
		}
		return self::merge( $lead_env, $est_env );
	}

	/**
	 * The better of two answers about one job. A known day wins; two known days are one booking (the
	 * lead's answer is kept); with neither known, the answer that says more.
	 */
	private static function merge( array $a, array $b ): array {
		if ( self::is_known( $a ) ) {
			return $a;
		}
		if ( self::is_known( $b ) ) {
			return $b;
		}
		return ( self::rank( $a ) >= self::rank( $b ) ) ? $a : $b;
	}

	/** Is this a day Jobs knows? Its own word for it. */
	private static function is_known( array $env ): bool {
		if ( self::available() && is_callable( array( self::RESOLVER, 'is_scheduled' ) ) ) {
			return (bool) ZJOB_Install_Date::is_scheduled( $env );
		}
		return false;
	}

	/**
	 * How much an answer without a day says: scheduled > unscheduled > not_applicable > unknown.
	 */
	private static function rank( array $env ): int {
		switch ( (string) ( $env['status'] ?? '' ) ) {
			case 'scheduled':
				return 3;
			case 'unscheduled':
				return 2;
			case 'not_applicable':
				return 1;
			default:
				return 0;
		}
	}

	/* ================================================================
	 * WHAT IS SHOWN — {line,status,state}; the page draws `line` only.
	 * ================================================================ */

	/**
	 * An answer from Jobs as what a card shows:
	 *
	 *   line   : ZJOB_Install_Date::paper_line(), which is never empty and says each case in its own words
	 *   status : scheduled|unscheduled|unknown|not_applicable
	 *   state  : known|unknown|not_applicable (is there a day?)
	 */
	public static function fallback_for_envelope( array $env ): array {
		$status = (string) ( $env['status'] ?? 'unknown' );
		$state  = (string) ( $env['state'] ?? 'unknown' );

		$line = '';
		if ( self::available() && is_callable( array( self::RESOLVER, 'paper_line' ) ) ) {
			$line = (string) ZJOB_Install_Date::paper_line( $env );
		}
		$line = trim( $line );
		if ( '' === $line ) {
			$line = '–'; // never blank on paper — a blank reads as "nobody filled this in".
		}

		return array(
			'line'   => $line,
			'status' => $status,
			'state'  => $state,
			'source' => 'jobs',
		);
	}

	/** The answer for a card with neither a lead nor a number. */
	private static function unknown_envelope(): array {
		return array( 'state' => 'unknown', 'status' => 'unknown', 'date' => null );
	}

	/**
	 * The estimate number on a card: 'estimate_number' on the list, 'estimate_num' in the lead picker.
	 */
	private static function estimate_of( array $job ): string {
		if ( 'invoice' === (string) ( $job['billing_source'] ?? '' ) ) {
			return trim( (string) ( $job['estimate_behind'] ?? '' ) ); // its own number is an invoice's: an estimate of that number is another job
		}
		$num = trim( (string) ( $job['estimate_number'] ?? '' ) );
		if ( '' === $num ) {
			$num = trim( (string) ( $job['estimate_num'] ?? '' ) );
		}
		return $num;
	}
}
