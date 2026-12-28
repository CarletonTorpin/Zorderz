<?php
/**
 * ZPREP_Plan_Preview — each queue card's own last plan, and the colour the shop cut it in.
 *
 * After a job is computed, Prep remembers a small summary of its plan — pieces and material
 * area per colour — keyed PER JOB (the card's own reference, else the estimate it was planned
 * from, else its CRM lead). A queue card shows the summary of its own plan:
 *
 *   1. a remembered plan for the same customer whose reference / estimate / lead equals this
 *      card's is this card's plan (the most recent on a tie);
 *   2. otherwise, when this customer has more than one job on the queue, nothing is shown —
 *      one job's plan never appears on a sibling's card;
 *   3. otherwise (one job for this customer) the customer's most recent plan is shown.
 *
 * "Same customer" is ZPREP_Dashboard::same_customer() for both the match and the sibling
 * count, so the two can never disagree about who a customer is.
 *
 * The record is display and provenance only: what is cut always comes from the job's own
 * measurements. The Receipts app reads what a job was cut in (cut_for()) as a
 * recorded fact, when every piece of the plan was one colour. A colour a person picked for the
 * job on the page is kept with it (picked_for()), so that it holds the next time the job is opened.
 *
 * Stored in one non-autoloaded option, pruned by age and size.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Plan_Preview {

	const OPTION  = 'zprep_plan_preview';
	const TTL     = 180 * 86400; // seconds
	const MAX     = 400;

	/* ================================================================
	 * PURE
	 * ================================================================ */

	/** The summary of a plan: total pieces and material area (sq ft) per colour. */
	public static function summarize( array $plan ): array {
		$area = array();
		foreach ( (array) ( $plan['pages'] ?? array() ) as $pg ) {
			if ( ! is_array( $pg ) ) {
				continue;
			}
			$c = strtolower( trim( (string) ( $pg['color'] ?? '' ) ) );
			$w = (float) ( $pg['roll_width_in'] ?? 0 );
			$l = (float) ( $pg['sheet_length'] ?? 0 );
			if ( '' === $c || $w <= 0 || $l <= 0 ) {
				continue;
			}
			$area[ $c ] = ( $area[ $c ] ?? 0.0 ) + ( $w * $l / 144.0 );
		}
		foreach ( $area as $c => $v ) {
			$area[ $c ] = round( $v, 1 );
		}
		ksort( $area );
		return array(
			'pieces' => (int) ( $plan['summary']['total_pieces'] ?? 0 ),
			'area'   => $area,
		);
	}

	/** The single colour of a summary, or '' for none / several. */
	public static function single_color( ?array $summary ): string {
		$area = array_filter( (array) ( $summary['area'] ?? array() ), static function ( $v ) { return (float) $v > 0; } );
		return 1 === count( $area ) ? (string) array_key_first( $area ) : '';
	}

	/** Add one plan to the map (keyed per job), pruning old and excess rows. */
	public static function put( array $map, string $name, string $cid, array $summary, string $card_ref, string $source_job, int $lead_id, int $now, string $cut_color = '', string $picked = '', string $grade = '' ): array {
		$name = trim( $name );
		if ( '' === $name ) {
			return $map;
		}
		$disc = '';
		if ( '' !== trim( $card_ref ) ) {
			$disc = 'c:' . trim( $card_ref );
		} elseif ( '' !== trim( $source_job ) ) {
			$disc = 's:' . trim( $source_job );
		} elseif ( $lead_id > 0 ) {
			$disc = 'l:' . $lead_id;
		}
		$sig = class_exists( 'ZPREP_Dashboard' ) ? ZPREP_Dashboard::norm_name( $name ) : strtolower( $name );
		$key = ( '' !== $sig ? $sig : strtolower( $name ) ) . ( '' !== $disc ? '|' . $disc : '' );
		$map[ $key ] = array(
			'customer'    => $name,
			'customer_id' => trim( $cid ),
			'summary'     => array( 'pieces' => (int) ( $summary['pieces'] ?? 0 ), 'area' => (array) ( $summary['area'] ?? array() ) ),
			'card_ref'    => trim( $card_ref ),
			'source_job'  => trim( $source_job ),
			'lead_id'     => $lead_id,
			'cut_color'   => strtolower( trim( $cut_color ) ),
			'picked'      => strtolower( trim( $picked ) ),
			'grade'       => strtolower( trim( $grade ) ),
			'at'          => $now,
		);
		if ( $now > 0 ) {
			foreach ( $map as $k => $row ) {
				if ( (int) ( $row['at'] ?? 0 ) < $now - self::TTL ) {
					unset( $map[ $k ] );
				}
			}
		}
		if ( count( $map ) > self::MAX ) {
			uasort( $map, static function ( $a, $b ) { return (int) ( $b['at'] ?? 0 ) <=> (int) ( $a['at'] ?? 0 ); } );
			$map = array_slice( $map, 0, self::MAX, true );
		}
		return $map;
	}

	/**
	 * The remembered row for one card, by the precedence in the class docblock, or null.
	 *
	 * @param callable $same fn( name_a, cid_a, name_b, cid_b ): bool — the same-customer rule.
	 */
	public static function pick_row( array $map, string $name, string $cid, string $ref, int $lead_id, int $siblings, callable $same ): ?array {
		$ref     = trim( $ref );
		$matches = array();
		foreach ( $map as $row ) {
			if ( is_array( $row ) && $same( $name, $cid, (string) ( $row['customer'] ?? '' ), (string) ( $row['customer_id'] ?? '' ) ) ) {
				$matches[] = $row;
			}
		}
		if ( empty( $matches ) ) {
			return null;
		}
		$latest = static function ( array $rows ): ?array {
			$best = null;
			foreach ( $rows as $r ) {
				if ( null === $best || (int) ( $r['at'] ?? 0 ) >= (int) ( $best['at'] ?? 0 ) ) {
					$best = $r;
				}
			}
			return $best;
		};
		if ( '' !== $ref || $lead_id > 0 ) {
			$own = array_filter( $matches, static function ( $r ) use ( $ref, $lead_id ) {
				return ( '' !== $ref && ( (string) ( $r['card_ref'] ?? '' ) === $ref || (string) ( $r['source_job'] ?? '' ) === $ref ) )
					|| ( $lead_id > 0 && (int) ( $r['lead_id'] ?? 0 ) === $lead_id );
			} );
			if ( $own ) {
				return $latest( $own );
			}
		}
		if ( $siblings > 1 ) {
			return null;
		}
		return $latest( $matches );
	}

	/** How many actionable queue cards are this customer's (same rule as the match). */
	public static function count_customer_jobs( array $jobs, string $name, string $cid, callable $same ): int {
		$n = 0;
		foreach ( $jobs as $j ) {
			if ( is_array( $j ) && empty( $j['billing_possible'] ) && 'remake' !== (string) ( $j['kind'] ?? '' )
				&& $same( $name, $cid, (string) ( $j['customer'] ?? '' ), (string) ( $j['customer_id'] ?? '' ) ) ) {
				$n++;
			}
		}
		return $n;
	}

	/* ================================================================
	 * STORAGE + CONSUMERS
	 * ================================================================ */

	private static function same(): callable {
		return array( 'ZPREP_Dashboard', 'same_customer' );
	}

	private static function map(): array {
		$m = get_option( self::OPTION, array() );
		return is_array( $m ) ? $m : array();
	}

	/**
	 * Remember a computed plan for one job.
	 *
	 * @param string $picked the colour a person picked for the whole job on the page, or ''.
	 * @param string $grade  the grade of the material they picked for it, or ''.
	 */
	public static function remember( string $customer, string $cid, array $plan, string $card_ref, string $source_job, int $lead_id, string $picked = '', string $grade = '' ): void {
		$summary = self::summarize( $plan );
		if ( $summary['pieces'] <= 0 && empty( $summary['area'] ) ) {
			return;
		}
		$map = self::put( self::map(), $customer, $cid, $summary, $card_ref, $source_job, $lead_id, time(), self::single_color( $summary ), $picked, $grade );
		update_option( self::OPTION, $map, false );
	}

	/**
	 * The { color, grade } somebody picked for exactly this job when it was last planned, '' for none. Never another job's of the same
	 * customer: it is this job's by its own number, else by its lead, else by the card it was opened from and its customer.
	 */
	public static function picked_for( string $name, string $cid, string $ref, string $source_job, int $lead_id ): array {
		$ref = trim( $ref );
		$own = null;
		foreach ( self::map() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$job = trim( (string) ( $row['source_job'] ?? '' ) );
			if ( '' !== $source_job && '' !== $job ) {
				$is = $job === $source_job;
			} else {
				$is = ( $lead_id > 0 && $lead_id === (int) ( $row['lead_id'] ?? 0 ) )
					|| ( '' !== $ref && $ref === (string) ( $row['card_ref'] ?? '' ) && ZPREP_Dashboard::same_customer( $name, $cid, (string) ( $row['customer'] ?? '' ), (string) ( $row['customer_id'] ?? '' ) ) );
			}
			if ( $is && ( null === $own || (int) ( $row['at'] ?? 0 ) >= (int) ( $own['at'] ?? 0 ) ) ) {
				$own = $row;
			}
		}
		return array( 'color' => (string) ( $own['picked'] ?? '' ), 'grade' => (string) ( $own['grade'] ?? '' ) );
	}

	/** Add `plan_preview` ({pieces, area}) to each queue card that has its own remembered plan. */
	public static function annotate_jobs( array $jobs ): array {
		$map = self::map();
		if ( empty( $map ) ) {
			return $jobs;
		}
		foreach ( $jobs as &$j ) {
			if ( ! is_array( $j ) ) {
				continue;
			}
			$name = (string) ( $j['customer'] ?? '' );
			$cid  = (string) ( $j['customer_id'] ?? '' );
			if ( '' === trim( $name ) ) {
				continue;
			}
			$row = self::pick_row( $map, $name, $cid, (string) ( $j['estimate_number'] ?? '' ), (int) ( $j['lead_id'] ?? 0 ), self::count_customer_jobs( $jobs, $name, $cid, self::same() ), self::same() );
			if ( $row ) {
				$j['plan_preview'] = $row['summary'];
			}
		}
		unset( $j );
		return $jobs;
	}

	/**
	 * The colour a job was cut in, as recorded by Prep (every piece of its plan one colour), or ''. As cut_for() finds it.
	 */
	public static function cut_color_for( string $name, string $cid, string $ref = '', int $lead_id = 0, int $until = 0, array $also = array() ): string {
		$is = self::cut_for( $name, $cid, $ref, $lead_id, $until, $also )['color'];
		return 1 === count( $is ) ? $is[0] : '';
	}

	/** The grade of the material a job was cut in, found the same way: '' when all of it, or none, was the usual one, or it was cut in two. */
	public static function cut_grade_for( string $name, string $cid, string $ref = '', int $lead_id = 0, int $until = 0 ): string {
		$is = self::cut_for( $name, $cid, $ref, $lead_id, $until )['grade'];
		return 1 === count( $is ) ? $is[0] : '';
	}

	/**
	 * All of what a job was cut in: { color[], grade[]: the most of it first, '' is the usual grade; sure, doubt }.
	 *
	 * sure: the record carries this job's own number (its invoice's as "111" or "inv:111", or one of $also) or lead. Else it is the customer's, and can be another job's of theirs: it is
	 * given only when all of their records up to $until say the same. doubt: they have records, and nothing says which is meant;
	 * color and grade are empty then, as they are without a record.
	 *
	 * @param int      $until unix time after which a plan is not this job's (its work was done); 0: any
	 * @param string[] $also  other keys of the same job, as Prep has them: its estimate's number
	 */
	public static function cut_for( string $name, string $cid, string $ref = '', int $lead_id = 0, int $until = 0, array $also = array() ): array {
		$none = array( 'color' => array(), 'grade' => array(), 'sure' => false, 'doubt' => false );
		if ( '' === trim( $name ) ) {
			return $none;
		}
		foreach ( array_merge( array( $ref ), '' !== trim( $ref ) ? array( 'inv:' . trim( $ref ) ) : array(), $also ) as $key ) {
			$own = self::pick_row( self::map(), $name, $cid, (string) $key, $lead_id, 2, self::same() );
			if ( $own ) {
				return self::cut_in( $own ) + array( 'sure' => true ) + $none;
			}
		}
		$said = array();
		$any  = false;
		foreach ( self::map() as $row ) {
			if ( is_array( $row ) && call_user_func( self::same(), $name, $cid, (string) ( $row['customer'] ?? '' ), (string) ( $row['customer_id'] ?? '' ) ) ) {
				$any = true;
				if ( $until <= 0 || (int) ( $row['at'] ?? 0 ) <= $until ) {
					$is  = self::cut_in( $row );
					$key = $is;
					sort( $key['color'] );
					sort( $key['grade'] );
					$said[ (string) wp_json_encode( $key ) ] = $is;
				}
			}
		}
		return 1 === count( $said ) ? reset( $said ) + $none : array( 'doubt' => $any ) + $none;
	}

	/** The colours and the grades in a remembered plan: { color[], grade[] }. A roll of a grade counts as its colour in that grade. */
	private static function cut_in( ?array $row ): array {
		$area = array_filter( (array) ( $row['summary']['area'] ?? array() ), static function ( $v ) { return (float) $v > 0; } );
		arsort( $area );
		$out  = array( 'color' => array(), 'grade' => array() );
		foreach ( array_keys( $area ) as $roll ) {
			$is                             = ZPREP_Grades::split( (string) $roll );
			$out['color'][ $is['color'] ]   = $is['color'];
			$out['grade'][ $is['grade'] ]   = $is['grade'];
		}
		return array( 'color' => array_values( $out['color'] ), 'grade' => array_values( $out['grade'] ) );
	}
}
