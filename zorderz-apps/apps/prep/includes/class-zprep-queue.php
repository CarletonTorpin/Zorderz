<?php
/**
 * ZPREP_Queue — which customers' jobs stay in the list of jobs to cut, and in which order.
 *
 * ZPREP_Dashboard::build_queue() gathers the cards (the CRM's cut stage, approved estimates, recent invoices) and asks for
 * their dates; this decides about them. A card leaves the list
 *
 *   when it is cut          its bench work is complete in Prep's own records, whichever road the card came by: its CRM lead,
 *                           its estimate number, the estimate its invoice was made from, or the lead it was sent under from
 *                           this very card. What is not known is not cut: the card stays
 *   when it is paid and     its invoices are all paid in full and its cut sheets were printed half a day ago or more, on or
 *   printed                 after the day it goes in; or, for work from before prints were recorded, it was planned and that
 *                           day is over. The page names the jobs that left this way, and one press puts one back
 *   when it has no date     only where the business has asked for that (Prep settings)
 *
 * The order is the day a job goes in, soonest first; jobs without a day follow, in the order they came.
 *
 * Every decision here is a pure function of what it is handed; the two that read records say so.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Queue {

	/** A paid job stays this long after its sheets were printed: one printed this morning is being cut today. */
	const PRINTED_DONE_AFTER = 12 * 3600;

	/** Keys of a card that are for the server alone. */
	const INNER = array( 'install_ts', 'install_day', 'cut_lead_id', 'cut_job', 'billing_paid', 'billing_bucket' );

	/* ================================================================
	 * SETTINGS (Prep settings, or rules.yml prep.queue)
	 * ================================================================ */

	/** Does the list hold only jobs whose install day is known? */
	public static function scheduled_only(): bool {
		return ! empty( ZPREP_Settings::get( 'queue_scheduled_only', false ) );
	}

	/** How many customers' jobs the list shows before it says that there are more; 0: all of them. */
	public static function most(): int {
		return max( 0, (int) apply_filters( 'zprep_queue_max_jobs', (int) ZPREP_Settings::get( 'queue_max_jobs', 25 ) ) );
	}

	/* ================================================================
	 * WHAT A CARD GOES BY
	 * ================================================================ */

	/** The keys the list keeps a card under: its document's number, the estimate behind an invoice, else its lead. PURE. */
	public static function card_keys( array $job ): array {
		$number  = (string) ( $job['estimate_number'] ?? '' );
		$invoice = 'invoice' === (string) ( $job['billing_source'] ?? '' );
		$keys    = $invoice ? ZPREP_Marks::keys( 0, (string) ( $job['estimate_behind'] ?? '' ), $number ) : ZPREP_Marks::keys( 0, $number );
		// A lead can hold two jobs, so it stands for a card only when the card has no number of its own.
		return $keys ? $keys : ZPREP_Marks::keys( (int) ( $job['lead_id'] ?? 0 ), '' );
	}

	/** Give each card that came from an invoice the number of the estimate it was made from, where the list of estimates has it. PURE. */
	public static function with_estimate_behind( array $jobs, array $approved ): array {
		$by_id = array();
		foreach ( $approved as $e ) {
			$id = is_array( $e ) ? (string) ( $e['estimate_id'] ?? '' ) : '';
			$n  = is_array( $e ) ? (string) ( $e['estimate_number'] ?? '' ) : '';
			if ( '' !== $id && '' !== $n ) {
				$by_id[ $id ] = $n;
			}
		}
		foreach ( $jobs as $i => $j ) {
			$id = is_array( $j ) && 'invoice' === (string) ( $j['billing_source'] ?? '' ) ? (string) ( $j['billing_estimateid'] ?? '' ) : '';
			if ( '' !== $id && isset( $by_id[ $id ] ) ) {
				$jobs[ $i ]['estimate_behind'] = $by_id[ $id ];
			}
		}
		return $jobs;
	}

	/* ================================================================
	 * CUT
	 * ================================================================ */

	/**
	 * Is this card's bench work done? PURE.
	 *
	 * An invoice's own number is never looked up as an estimate's: the two are numbered apart, and the same number may be
	 * another customer's estimate.
	 *
	 * @param array $lead lead id => is its bench work complete.
	 * @param array $est  estimate number => is its bench work complete.
	 */
	public static function is_cut( array $job, array $lead, array $est ): bool {
		foreach ( array( (int) ( $job['lead_id'] ?? 0 ), (int) ( $job['cut_lead_id'] ?? 0 ) ) as $l ) {
			if ( $l > 0 && ! empty( $lead[ $l ] ) ) {
				return true;
			}
		}
		foreach ( self::cut_numbers( $job ) as $n ) {
			if ( ! empty( $est[ $n ] ) ) {
				return true;
			}
		}
		return false;
	}

	/** The numbers this card's cut may be recorded under. PURE. */
	private static function cut_numbers( array $job ): array {
		$own = 'invoice' === (string) ( $job['billing_source'] ?? '' ) ? '' : (string) ( $job['estimate_number'] ?? '' );
		return array_values( array_unique( array_filter( array( $own, (string) ( $job['estimate_behind'] ?? '' ), (string) ( $job['cut_job'] ?? '' ) ), 'strlen' ) ) );
	}

	/**
	 * The cards still to cut, and what the records say of them: { jobs, planned_lead, planned_est }. Reads the marks and the cut
	 * records, each once for the whole list. When the records cannot be read every card stays.
	 */
	public static function without_cut( array $jobs, int $me ): array {
		$out = array( 'jobs' => array_values( $jobs ), 'planned_lead' => array(), 'planned_est' => array() );
		if ( ! $jobs || ! class_exists( 'ZPREP_Cut_State' ) ) {
			return $out;
		}
		$keys = array();
		foreach ( $jobs as $j ) {
			$keys = array_merge( $keys, is_array( $j ) ? self::card_keys( $j ) : array() );
		}
		$sent  = ZPREP_Marks::of( ZPREP_Marks::SENT, $keys );
		$ended = ZPREP_Marks::of( ZPREP_Marks::FINISHED, $keys );
		$leads = array();
		$nums  = array();
		foreach ( $out['jobs'] as $i => $j ) {
			if ( ! is_array( $j ) ) {
				continue;
			}
			foreach ( self::card_keys( $j ) as $k ) {
				if ( isset( $sent[ $k ] ) ) {
					$j['cut_lead_id'] = $sent[ $k ]['lead_id'];
					$j['cut_job']     = $sent[ $k ]['source_job'];
					$out['jobs'][ $i ] = $j;
					break;
				}
			}
			$leads[] = (int) ( $j['lead_id'] ?? 0 );
			$leads[] = (int) ( $j['cut_lead_id'] ?? 0 );
			$nums    = array_merge( $nums, self::cut_numbers( $j ) );
		}
		$done_lead = array();
		$done_est  = array();
		$has_rows  = array( 'lead' => array(), 'est' => array() );
		foreach ( ZPREP_Cut_State::for_leads( array_values( array_unique( array_filter( $leads ) ) ), $me ) as $l => $st ) {
			$has_rows['lead'][ (int) $l ]    = ZPREP_Cut_State::STATE_UNKNOWN !== (string) ( $st['state'] ?? ZPREP_Cut_State::STATE_UNKNOWN );
			$done_lead[ (int) $l ]           = ZPREP_Cut_State::STATE_COMPLETE === (string) ( $st['bench']['state'] ?? '' );
			$out['planned_lead'][ (int) $l ] = (int) ( $st['bench']['total'] ?? 0 ) > 0;
		}
		foreach ( ZPREP_Cut_State::for_estimate_numbers( array_values( array_unique( $nums ) ), $me ) as $n => $st ) {
			$has_rows['est'][ (string) $n ]    = ZPREP_Cut_State::STATE_UNKNOWN !== (string) ( $st['state'] ?? ZPREP_Cut_State::STATE_UNKNOWN );
			$done_est[ (string) $n ]           = ZPREP_Cut_State::STATE_COMPLETE === (string) ( $st['bench']['state'] ?? '' );
			$out['planned_est'][ (string) $n ] = (int) ( $st['bench']['total'] ?? 0 ) > 0;
		}
		$out['jobs'] = array_values( array_filter( $out['jobs'], static function ( $j ) use ( $done_lead, $done_est, $has_rows, $ended ) {
			if ( ! is_array( $j ) ) {
				return true;
			}
			// Said to be finished, and no pieces of its own on record (it was cut on one sheet with another job, or everything on it
			// comes ready made): the word stands. Where there are pieces, they decide: a plan that grew has work left.
			$own = ! empty( $has_rows['lead'][ (int) ( $j['lead_id'] ?? 0 ) ] ) || array_filter( array_intersect_key( $has_rows['est'], array_flip( self::cut_numbers( $j ) ) ) );
			return ! self::is_cut( $j, $done_lead, $done_est ) && ( $own || ! array_intersect_key( $ended, array_flip( self::card_keys( $j ) ) ) );
		} ) );
		return $out;
	}

	/* ================================================================
	 * PAID, AND PRINTED OR INSTALLED
	 * ================================================================ */

	/** Do these invoice statuses say that the job is paid in full? At least one, and every one of them. PURE. */
	public static function paid_in_full( array $statuses ): bool {
		$seen = 0;
		foreach ( $statuses as $s ) {
			$s = strtolower( trim( (string) $s ) );
			if ( '' === $s ) {
				continue;
			}
			if ( ! ZPREP_Billing_Chain::is_paid_word( $s ) ) {
				return false;
			}
			++$seen;
		}
		return $seen > 0;
	}

	/**
	 * Is a paid job done although nobody pressed Finished? 'printed', 'installed', or '' to keep it. PURE.
	 *
	 * @param array  $job     the card: billing_paid, install_day.
	 * @param int    $printed when its sheets were last printed (unix; 0: never).
	 * @param bool   $planned did Prep make a cut plan for it?
	 * @param int    $now     unix.
	 * @param string $today   the site's day, Y-m-d.
	 * @param string $since   the site's day prints began to be recorded, Y-m-d.
	 */
	public static function paid_and_done( array $job, int $printed, bool $planned, int $now, string $today, string $since ): string {
		$day = (string) ( $job['install_day'] ?? '' );
		if ( empty( $job['billing_paid'] ) || '' === $day ) {
			return ''; // paid says nothing about the bench, and a job without a day is never let go by this rule
		}
		if ( $printed > 0 && $now - $printed >= self::PRINTED_DONE_AFTER && $today >= $day ) {
			return 'printed';
		}
		return $planned && '' !== $since && $day < $since && $today > $day ? 'installed' : '';
	}

	/**
	 * The list without the paid jobs that are done, and those that left: { jobs, cleared: [ { key, number, customer, why } ] }.
	 * Reads the marks, once for the whole list.
	 */
	public static function without_paid( array $jobs, array $planned_lead, array $planned_est ): array {
		$keys = array();
		foreach ( $jobs as $j ) {
			if ( is_array( $j ) && ! empty( $j['billing_paid'] ) ) {
				$keys = array_merge( $keys, self::card_keys( $j ), ZPREP_Marks::keys( (int) ( $j['lead_id'] ?? 0 ), '' ) );
			}
		}
		if ( ! $keys ) {
			return array( 'jobs' => $jobs, 'cleared' => array() );
		}
		$printed = ZPREP_Marks::of( ZPREP_Marks::PRINTED, $keys );
		$kept    = ZPREP_Marks::of( ZPREP_Marks::KEPT, $keys );
		$now     = time();
		$since   = (int) get_option( ZPREP_Marks::SINCE_OPT, 0 );
		$stay    = array();
		$cleared = array();
		foreach ( $jobs as $j ) {
			$mine = is_array( $j ) ? self::card_keys( $j ) : array();
			$why  = '';
			if ( $mine && ! array_intersect_key( $kept, array_flip( $mine ) ) ) {
				$last    = max( array_merge( array( 0 ), array_column( array_intersect_key( $printed, array_flip( $mine ) ), 'at' ) ) );
				$planned = ! empty( $planned_lead[ (int) ( $j['lead_id'] ?? 0 ) ] ) || ! empty( $planned_lead[ (int) ( $j['cut_lead_id'] ?? 0 ) ] );
				foreach ( self::cut_numbers( $j ) as $n ) {
					$planned = $planned || ! empty( $planned_est[ $n ] );
				}
				$why = self::paid_and_done( $j, $last, $planned, $now, (string) wp_date( 'Y-m-d', $now ), $since > 0 ? (string) wp_date( 'Y-m-d', $since ) : '' );
			}
			if ( '' === $why ) {
				$stay[] = $j;
			} else {
				$cleared[] = array( 'key' => $mine[0], 'number' => (string) ( $j['estimate_number'] ?? '' ), 'invoice' => 'invoice' === (string) ( $j['billing_source'] ?? '' ), 'customer' => (string) ( $j['customer'] ?? '' ), 'why' => $why );
			}
		}
		return array( 'jobs' => $stay, 'cleared' => $cleared );
	}

	/* ================================================================
	 * WHICH, AND IN WHICH ORDER
	 * ================================================================ */

	/** Only the jobs whose day is known. PURE. */
	public static function with_a_day( array $jobs ): array {
		return array_values( array_filter( $jobs, static function ( $j ) { return is_array( $j ) && (int) ( $j['install_ts'] ?? 0 ) > 0; } ) );
	}

	/** Soonest first; those without a day after them; jobs of one day, and those without one, as they came. PURE. */
	public static function soonest_first( array $jobs ): array {
		$at = array();
		foreach ( array_values( $jobs ) as $i => $j ) {
			$ts       = is_array( $j ) ? (int) ( $j['install_ts'] ?? 0 ) : 0;
			$at[ $i ] = array( $ts > 0 ? 0 : 1, $ts > 0 ? $ts : 0, $i );
		}
		asort( $at );
		$jobs = array_values( $jobs );
		return array_map( static function ( $i ) use ( $jobs ) { return $jobs[ $i ]; }, array_keys( $at ) );
	}

	/** The first $most of them: { jobs, total }. 0: all. PURE. */
	public static function first( array $jobs, int $most ): array {
		return array( 'jobs' => $most > 0 ? array_slice( $jobs, 0, $most ) : $jobs, 'total' => count( $jobs ) );
	}

	/** The cards without what is for the server alone. PURE. */
	public static function to_send( array $jobs ): array {
		return array_map( static function ( $j ) { return is_array( $j ) ? array_diff_key( $j, array_flip( self::INNER ) ) : $j; }, $jobs );
	}

	/* ================================================================
	 * APPROVED IN BILLING, ITS LEAD NOT THERE YET
	 * ================================================================ */

	/**
	 * Is this approved estimate in the list already, or somewhere the list is not for? PURE.
	 *
	 *   'listed'     a CRM card names its number; or is of the same customer and names no number
	 *   'placed'     its lead was moved to the cut stage, or stands past it: the CRM has it, and no longer in this list
	 *   'billed'     invoices made from it are in the list by themselves
	 *   'new'        nobody has it yet: it gets a card
	 *
	 * Two jobs of one customer are two cards: a customer's name folds an estimate only into a card that names no number.
	 *
	 * @param array  $e         ZPREP_Billing::list_approved_queue_estimates() row.
	 * @param array  $cards     the CRM's cards.
	 * @param string $promotion what the billing sync noted about it ('moved', 'already', 'no_lead', ...; '' none).
	 */
	public static function place_of_estimate( array $e, array $cards, string $promotion ): string {
		$number = (string) ( $e['estimate_number'] ?? '' );
		foreach ( $cards as $c ) {
			$n = (string) ( $c['estimate_number'] ?? '' );
			if ( $n === $number || ( '' === $n && ZPREP_Dashboard::same_customer( (string) ( $e['customer_name'] ?? '' ), (string) ( $e['customer_id'] ?? '' ), (string) ( $c['customer'] ?? '' ), (string) ( $c['customer_id'] ?? '' ) ) ) ) {
				return 'listed';
			}
		}
		if ( in_array( $promotion, array( 'moved', 'already', 'test' ), true ) ) {
			return 'placed';
		}
		return 'ready' === (string) ( $e['bucket'] ?? '' ) ? 'new' : 'billed';
	}

	/** A card for each approved estimate that nobody has yet. $promotions: ZPREP_Billing's own record, number => { state }. PURE. */
	public static function approved_cards( array $approved, array $cards, array $promotions ): array {
		$out = array();
		foreach ( $approved as $e ) {
			$number = is_array( $e ) ? (string) ( $e['estimate_number'] ?? '' ) : '';
			if ( '' === $number || isset( $out[ $number ] ) || 'new' !== self::place_of_estimate( $e, $cards, (string) ( $promotions[ $number ]['state'] ?? '' ) ) ) {
				continue;
			}
			$drafted        = (bool) array_intersect( array( 'draft', 'created' ), (array) ( $e['invoice_statuses'] ?? array() ) );
			$out[ $number ] = array(
				'lead_id'            => 0,
				'customer'           => (string) ( $e['customer_name'] ?? '' ),
				'customer_id'        => (string) ( $e['customer_id'] ?? '' ),
				'description'        => 'Estimate #' . $number . ' · ' . (string) ( $e['customer_name'] ?? '' ),
				'estimate_number'    => $number,
				'city'               => '',
				'date'               => '',
				'billing_only'       => true,
				'billing_possible'   => false,
				'install_fallback'   => null,
				'billing_source'     => 'estimate',
				'billing_estimateid' => (string) ( $e['estimate_id'] ?? '' ),
				'billing_note'       => $drafted ? __( 'Approved · invoice drafted', 'zorderz' ) : __( 'Approved in billing · lead not there yet', 'zorderz' ),
			);
		}
		return array_values( $out );
	}

	/* ================================================================
	 * HOW MUCH MATERIAL, BEFORE THERE IS A PLAN
	 * ================================================================ */

	/**
	 * The material the lines of a billing document come to, in square feet: { pieces, area, unsized }. Each piece at the size on
	 * its line, else at its kind's standard size, and as it is cut (a blank where its kind is cut from one). Pieces with
	 * neither are counted as unsized, never guessed. It is an estimate: how the pieces lie on the roll is the plan's to say.
	 */
	public static function sold_area( array $lines ): array {
		$out   = array( 'pieces' => 0, 'area' => 0.0, 'unsized' => 0 );
		$lines = array_values( $lines );
		foreach ( class_exists( 'ZPREP_Match' ) ? ZPREP_Match::cut_pieces_of_lines( $lines ) : array() as $p ) {
			$l    = (array) $lines[ $p['index'] ];
			$text = (string) ( $l['name'] ?? '' ) . ' ' . (string) ( $l['description'] ?? '' );
			$size = preg_match( '/\[\s*(\d+(?:\.\d+)?)\s*"?\s*[xX×]\s*(\d+(?:\.\d+)?)/u', $text, $m ) || preg_match( '/(?<![\d.])(\d+(?:\.\d+)?)\s*"\s*[xX×]\s*(\d+(?:\.\d+)?)\s*"/u', $text, $m )
				? array( 'w' => (float) $m[1], 'h' => (float) $m[2] )
				: null;
			$std  = null === $size ? ZPREP_Settings::default_dimensions_for( $p['kind'] ) : null;
			$cut  = ZPREP_Kinds::cut_size( $p['kind'], $size ? $size['w'] : null, $size ? $size['h'] : null, null === $size ) ?? $size ?? $std;
			$out['pieces'] += $p['qty'];
			if ( ! $cut || $cut['w'] <= 0 || $cut['h'] <= 0 ) {
				$out['unsized'] += $p['qty'];
				continue;
			}
			$out['area'] += $p['qty'] * $cut['w'] * $cut['h'] / 144;
		}
		$out['area'] = round( $out['area'], 1 );
		return $out;
	}
}
