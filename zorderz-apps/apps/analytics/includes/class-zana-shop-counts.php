<?php
/**
 * ZANA_Shop_Counts: what the shared device may be told of the business's work: how many, and never how much or who.
 *
 * How many jobs, customers, estimates, and leads there were, and how they divide by month, day of the week, town, postal
 * code, product line, and lead source. Nothing else is worked out here: no amount of money, no percentage, no person of
 * the team, no customer, no document. So a question that wants one of those finds nothing in the data it is answered from.
 * Nor a place where only one customer is: "1 job in Smallville" is about somebody whom everybody there knows. Such towns and
 * postal codes are counted together, without their names (one_only()).
 *
 *   route()  a question that asks for exactly such a count, answered by rule: the same reader and the same sums as the
 *            sales answers (ZANA_Ledger_Answers), written by ZANA_My_Figures::counts() without its percentages
 *   block()  the counts of the ranges a question names, as data for the model; without a range this month, last month,
 *            this year, last year, and all time
 *
 * Both only while the copy of the billing system is complete and synced in the last hours, and never in Demo Mode: a count
 * that could not be made is said as that, never as 0. Who may ask is ZANA_Shared_Device's to say.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Shop_Counts extends ZANA_Ledger_Answers {

	/** What a rule answer may divide work by. Never by salesperson or customer; nor by lead source, whose own words may name a person (block() has the business's groups of them). */
	const GROUPS = array( 'month', 'year', 'city', 'category', 'brand' );

	/** What a question may be about. Never what is owed or was paid. */
	const FAMILIES = array( 'sales', 'estimates', 'customers' );

	/** What a question may ask of it. Anything else is money, a share, or a list. */
	const ASKS = array( 'count', 'new', 'repeat', 'accepted', 'open' );

	/** Towns, codes, and product lines listed for a range; months are all listed. */
	const TOP = 12;

	/** Ranges of one question. */
	const RANGES = 4;

	/** In Demo Mode a guest holds the device: none of the business's own counts. */
	public static function demo(): bool {
		return class_exists( 'ZDZ_Kiosk_Demo' ) && method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) && ZDZ_Kiosk_Demo::is_active();
	}

	/* ─────────────────────────── a question answered by rule ─────────────────────────── */

	/** The answer to a question that asks for one of these counts and nothing else, or null. */
	public static function route( string $message ): ?string {
		$f = self::asked( $message );
		if ( null === $f || self::demo() || ! self::ready() ) {
			return null;
		}
		if ( self::relabelling() && ( '' !== $f['brand'] || '' !== $f['category'] || '' !== $f['source'] || in_array( $f['group'], array( 'brand', 'category' ), true ) ) ) {
			return null;   // the stored labels are being worked out again
		}
		try {
			if ( 'city' === $f['group'] && self::has_single( $f ) ) {
				return null;   // the model gets the same towns, those with one customer together (one_range())
			}
			if ( '' !== $f['city'] || '' !== $f['zip'] ) {
				foreach ( self::periods( $f ) as $p ) {
					if ( self::one_only( $f, $p ) ) {
						return self::not_there();
					}
				}
			}
			return ZANA_My_Figures::counts( $f, false );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the shared device\'s counts failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return null;
		}
	}

	/** The filters of such a question, or null: every part of it has to be on this class's lists. */
	public static function asked( string $message ): ?array {
		$f = self::detect( $message );
		if ( null === $f || ! empty( $f['list'] ) || $f['mine'] || $f['reps'] || $f['due_ask'] || ! in_array( $f['family'], self::FAMILIES, true )
			|| ( '' !== $f['group'] && ! in_array( $f['group'], self::GROUPS, true ) ) || array_diff( (array) $f['ask'], self::ASKS ) ) {
			return null;
		}
		if ( 'sales' === $f['family'] && empty( $f['jobs_ask'] ) && ! in_array( 'count', (array) $f['ask'], true ) ) {
			return null;   // "sales by month" asks for money
		}
		return array( 'counts' => true, 'no_percent' => true, 'names' => false ) + $f;
	}

	/* ─────────────────────────── places with one customer ─────────────────────────── */

	/** The customers behind the jobs (or estimates) of these filters in a range: how many, up to two. */
	private static function people_of( array $rows, array $f = array() ): int {
		$f   = ZANA_Ledger_Figures::filters( $f );
		$who = array();
		foreach ( $rows as $r ) {
			if ( ZANA_Ledger_Figures::passes( $f, $r ) && ZANA_Ledger_Figures::value( $f, $r ) > 0.004 ) {
				$who[ (int) ( $r['customer_id'] ?? 0 ) > 0 ? '#' . (int) $r['customer_id'] : mb_strtolower( trim( (string) ( $r['customer_name'] ?? '' ) ) ) ] = true;
				if ( count( $who ) > 1 ) {
					return 2;
				}
			}
		}
		return count( $who );
	}

	/** Is it a single customer that these filters lead to? */
	private static function one_only( array $f, $p ): bool {
		return 1 === self::people_of( ZANA_Ledger_Figures::rows( 'estimates' === ( $f['family'] ?? '' ) ? 'estimates' : 'invoices', $p ), $f );
	}

	/** Has any town in the ranges of this question a single customer? */
	private static function has_single( array $f ): bool {
		foreach ( self::periods( $f ) as $p ) {
			$by = array();
			foreach ( ZANA_Ledger_Figures::rows( 'estimates' === $f['family'] ? 'estimates' : 'invoices', $p ) as $r ) {
				$by[ ZANA_Ledger_Figures::city_label( $r['city'] ?? '' ) ][] = $r;
			}
			foreach ( $by as $rows ) {
				if ( 1 === self::people_of( $rows, array( 'group' => '' ) + $f ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function not_there(): string {
		return __( 'There was only one customer there, so I can\'t say more on the shared device. Ask about a longer time or the whole area.', 'zorderz' );
	}

	/* ─────────────────────────── the same counts, for the model ─────────────────────────── */

	/** The counts for a question; a line that says there are none when they cannot be had now. */
	public static function block( string $question, array $history = array() ): string {
		$none = "=== COUNTS OF THE BUSINESS'S WORK ===\nThey cannot be read just now. Say so for a question that needs a number; never estimate one.\n=== END OF COUNTS ===";
		if ( self::demo() || ! self::ready() ) {
			return $none;
		}
		try {
			return self::counted( $question, $history );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the shared device\'s counts failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return $none;
		}
	}

	private static function counted( string $question, array $history ): string {
		$today  = ZANA_Ledger_Periods::today();
		$out    = array(
			"=== COUNTS OF THE BUSINESS'S WORK (from its own records) ===",
			'A job is an invoice, by its date; drafts and deleted ones are left out. A 0 here is a real zero. These are counts only: no amount of money, no person of the team, and no customer is in this data.',
		);
		$ranges = array();
		foreach ( array_column( ZANA_Copy_First::ranges( $question, $history ), 'p' ) as $p ) {
			$ranges[ $p[0] . '|' . $p[1] ] = $p;
		}
		if ( ! $ranges && ( null === self::periods_named( $question ) || self::says_when( $question ) ) ) {
			$out[] = ZANA_Copy_First::DATES_UNREAD;
		}
		$labels = ! self::relabelling();
		if ( ! $ranges ) {
			$first = substr( $today, 0, 8 ) . '01';
			$last  = ZANA_Ledger_Periods::shift_months( $first, -1 );
			$year  = (int) substr( $today, 0, 4 );
			$ranges = array(
				array( $first, $today, 'this month so far' ),
				array( $last, ZANA_Ledger_Periods::month_end( $last ), 'last month' ),
				array( $year . '-01-01', $today, 'this year so far' ),
				array( ( $year - 1 ) . '-01-01', ( $year - 1 ) . '-12-31', 'last year' ),
			);
		}
		foreach ( array_slice( array_values( $ranges ), 0, self::RANGES ) as $p ) {
			$out = array_merge( $out, self::one_range( $p, $labels ), $labels ? self::narrowed_to( $question, $p ) : array() );
		}
		$all   = ZANA_Ledger_Figures::customers( array(), null );
		$out[] = '';
		$out[] = 'All time: ' . (int) $all['customers'] . ' customers had at least one job; ' . (int) $all['repeat'] . ' of them had two or more.';
		if ( ZANA_Lead_Sources::ready() ) {
			$l     = ZANA_Ledger_Figures::leads( ZANA_Ledger_Periods::utc_edge( $today ), ZANA_Ledger_Periods::utc_edge( $today, true ) );
			$out[] = 'Leads open now: ' . (int) $l['leads_open'] . '.';
		}
		$out[] = '=== END OF COUNTS ===';
		return implode( "\n", $out );
	}

	/** One range: the totals, and what they divide into. */
	private static function one_range( array $p, bool $labels ): array {
		$out  = array( '', $p[0] . ' to ' . $p[1] . ( '' !== (string) ( $p[2] ?? '' ) ? ' (' . $p[2] . ')' : '' ) . ':' );
		$jobs = self::divide( ZANA_Ledger_Figures::rows( 'invoices', $p ), $labels );
		$c    = ZANA_Ledger_Figures::customers( array(), $p );
		$e    = ZANA_Ledger_Figures::estimates( array(), $p );
		$out[] = '- Jobs: ' . $jobs['n'] . ', for ' . (int) $c['customers'] . ' customers (' . (int) $c['new'] . ' new, ' . (int) $c['returning'] . ' returning; ' . (int) $c['repeat'] . ' with two or more jobs in this time).';
		foreach ( array( 'month' => 'by month', 'weekday' => 'by day of the week the invoice is dated', 'city' => 'by town', 'zip' => 'by postal code', 'category' => 'by product line (a job with several counts once in each)' ) as $k => $said ) {
			$line = self::line( $said, $jobs[ $k ], 'month' === $k || 'weekday' === $k, $jobs['single'][ $k ] ?? array() );
			if ( null !== $line ) {
				$out[] = $line;
			}
		}
		$out[] = '- Estimates: ' . (int) $e['n'] . ' (' . (int) $e['accepted'] . ' accepted, ' . (int) $e['invoiced'] . ' turned into invoices, ' . (int) $e['declined'] . ' declined, ' . (int) $e['open'] . ' still open).';
		if ( ZANA_Lead_Sources::ready() ) {
			$by = array();
			$n  = 0;
			foreach ( ZANA_Lead_Sources::counts( $p ) as $source => $x ) {
				$g        = ZANA_Lead_Sources::group( ZANA_Lead_Sources::group_of( (string) $source ) );
				$k        = $g ? (string) $g['label'] : __( 'Other sources', 'zorderz' );   // a source nobody named may hold a person's name
				$by[ $k ] = ( $by[ $k ] ?? 0 ) + (int) $x['n'];
				$n       += (int) $x['n'];
			}
			$out[] = '- Leads that came in: ' . $n . '.';
			$line  = self::line( 'leads by source', $by, false );
			if ( null !== $line ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/** How many jobs, and how many of them in each month, weekday, town, postal code, and product line. single: the towns and codes with one customer. */
	private static function divide( array $rows, bool $labels ): array {
		$out  = array( 'n' => 0, 'month' => array(), 'weekday' => array(), 'city' => array(), 'zip' => array(), 'category' => array() );
		$days = array( 1 => 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday' );
		$at   = array( 'city' => array(), 'zip' => array() );
		$add  = static function ( string $k, string $v, ?array $of = null ) use ( &$out, &$at ) {
			if ( '' !== $v ) {
				$out[ $k ][ $v ] = ( $out[ $k ][ $v ] ?? 0 ) + 1;
				if ( null !== $of ) {
					$at[ $k ][ $v ][] = $of;
				}
			}
		};
		foreach ( $rows as $r ) {
			if ( (float) $r['amount'] <= 0 ) {
				continue;   // as ZANA_Ledger_Figures::sales() counts them
			}
			$out['n']++;
			$d = substr( (string) $r['d'], 0, 10 );
			$add( 'month', substr( $d, 0, 7 ) );
			$add( 'weekday', $days[ (int) gmdate( 'N', (int) strtotime( $d . ' 12:00:00 UTC' ) ) ] );
			$add( 'city', ZANA_Ledger_Figures::city_label( $r['city'] ?? '' ), $r );
			$add( 'zip', preg_match( '/^[A-Za-z0-9][A-Za-z0-9 -]{2,9}$/', trim( (string) ( $r['zip'] ?? '' ) ) ) ? trim( (string) $r['zip'] ) : '', $r );
			foreach ( $labels ? array_keys( ZANA_Ledger_Figures::keys( array( 'group' => 'category' ), $r, 0.0 ) ) : array() as $k ) {
				$add( 'category', (string) $k );
			}
		}
		foreach ( $at as $k => $places ) {
			$out['single'][ $k ] = array_keys( array_filter( $places, static function ( $of ) { return 1 === self::people_of( $of ); } ) );
		}
		ksort( $out['month'] );
		$out['weekday'] = array_filter( array_map( static function ( $d ) use ( $out ) { return $out['weekday'][ $d ] ?? 0; }, array_combine( $days, $days ) ) );
		return $out;
	}

	/**
	 * "- by town: Springfield 4, Northtown 2", the most first (months and weekdays in their own order); null when there is nothing
	 * to say. $single: those with one customer, never by name.
	 */
	private static function line( string $said, array $groups, bool $as_is, array $single = array() ): ?string {
		if ( ! $groups ) {
			return null;
		}
		$alone  = array_intersect_key( $groups, array_flip( $single ) );
		$groups = array_diff_key( $groups, $alone );
		if ( ! $as_is ) {
			arsort( $groups );
		}
		$rest = $as_is ? array() : array_slice( $groups, self::TOP, null, true );
		$bits = array();
		foreach ( $as_is ? $groups : array_slice( $groups, 0, self::TOP, true ) as $k => $n ) {
			$bits[] = self::cell( $k ) . ' ' . (int) $n;
		}
		$more = array_filter( array( $rest ? count( $rest ) . ' more with ' . array_sum( $rest ) . ' together' : '', $alone ? count( $alone ) . ' with one customer each, whose names are not given here, with ' . array_sum( $alone ) . ' together' : '' ), 'strlen' );
		return '- ' . $said . ': ' . implode( '; ', array_filter( array_merge( array( implode( ', ', $bits ) ), $more ), 'strlen' ) );
	}

	/** The jobs of a town, postal code, brand, product line, or lead source the question names. Never a salesperson's. */
	private static function narrowed_to( string $question, array $p ): array {
		$out = array();
		foreach ( ZANA_Copy_First::named( $question ) as $x ) {
			$f = (array) ( $x['f'] ?? array() );
			if ( ! $f || array_diff( array_keys( $f ), array( 'city', 'zip', 'brand', 'category', 'source' ) ) ) {
				continue;
			}
			if ( ( isset( $f['city'] ) || isset( $f['zip'] ) ) && self::one_only( $f, $p ) ) {
				$out[] = '- Only ' . self::cell( $x['label'] ?? '' ) . ': one customer, so nothing is given here. Say that it cannot be told on the shared device.';
				continue;
			}
			$s     = ZANA_Ledger_Figures::sales( $f, $p );
			$out[] = '- Only ' . self::cell( $x['label'] ?? '' ) . ': ' . (int) $s['jobs'] . ' jobs, for ' . (int) $s['customers'] . ' customers.';
		}
		return $out;
	}
}
