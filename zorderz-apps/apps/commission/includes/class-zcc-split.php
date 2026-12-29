<?php
/**
 * ZCC_Split — deterministic commission splitting for shared jobs.
 *
 * When an invoice lists more than one salesperson code, the job is shared. The
 * mechanism is Core; the per-rep policies come from ZDZ_Compensation:
 *
 *   1. Each rep's SHARE of the job is decided by their own plan's split policy
 *      (equal / weight / own_share / full). Shares are normalised so the sum
 *      never exceeds the whole.
 *   2. The business chooses at which rate the job is paid
 *      (ZDZ_Compensation::split_settings()['pool_rate_policy']):
 *      - max (the default), min, average, first: ONE rate for the job, out of the
 *        rates of the people on it. pool = what the job earns on × that rate, and
 *        the shares divide the pool (largest-remainder cents).
 *      - own: everybody earns their own rate on their own share of the job. There
 *        is no pool. A person paid by tiers earns by their tiers, which only the
 *        month knows: their row carries `by_tiers` and what they earn on, and
 *        ZCC_Calc_Engine works the amount out.
 *   3. A plan earns on what is left after costs, or on what was billed
 *      (plan `base`). People on one job who differ in that: each one's own full
 *      commission is worked out, and the choice above picks among those amounts.
 *
 * Pure: no database, no network, no Ai.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Split {

	public static function is_shared( array $codes ): bool {
		return count( self::normalize_codes( $codes ) ) > 1;
	}

	/** Upper-case, trim, drop blanks, de-dupe preserving order. */
	public static function normalize_codes( array $codes ): array {
		$out = [];
		foreach ( $codes as $c ) {
			$c = ZDZ_Compensation::code_key( $c );
			if ( $c !== '' && ! in_array( $c, $out, true ) ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	private static function pool_rate_policy(): string {
		if ( class_exists( 'ZDZ_Compensation' ) ) {
			$s = ZDZ_Compensation::split_settings();
			return (string) ( $s['pool_rate_policy'] ?? 'max' );
		}
		return 'max';
	}

	/**
	 * Resolve the full split for a shared job.
	 *
	 * @param float      $net_commissionable What is left of the job after its costs.
	 * @param string[]   $codes              Salesperson codes present on the invoice.
	 * @param int|null   $target_party_id    If set, adds a 'target' convenience block.
	 * @param float|null $net_billed         What was billed, less discounts, for plans that earn on that; null: nobody's does.
	 * @return array policy, pool_rate (null when there is no one rate), pool_amount, shares[], unresolved[], warnings[], target.
	 *   A share: code, party_id, display_name, policy, share_fraction, share_label, rate, base_amount (their part of what they
	 *   earn on), commission_amount (null with by_tiers), by_tiers.
	 */
	public static function resolve( float $net_commissionable, array $codes, ?int $target_party_id = null, ?float $net_billed = null ): array {
		$codes  = self::normalize_codes( $codes );
		$choice = self::pool_rate_policy();
		$result = [
			'policy'      => $choice,
			'pool_rate'   => 0.0,
			'pool_amount' => 0.0,
			'shares'      => [],
			'unresolved'  => [],
			'warnings'    => [],
			'in_doubt'    => [],   // those of the warnings that make the shares themselves doubtful
			'by_net'      => false,   // does what is left after costs move what is shared out?
			'target'      => null,
		];

		if ( empty( $codes ) ) {
			$result['warnings'][] = 'No salesperson codes supplied; nothing to split.';
			return $result;
		}

		// 1. Resolve each code to a configured plan (via ZDZ_Compensation).
		$reps = [];
		foreach ( $codes as $code ) {
			$plan = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::plan_by_code( $code ) : null;
			if ( $plan === null ) {
				$result['unresolved'][] = $code;
				continue;
			}
			$reps[] = [ 'code' => $code, 'plan' => $plan ];
		}
		if ( ! empty( $result['unresolved'] ) ) {
			$result['warnings'][] = ( 1 === count( $result['unresolved'] ) ? 'No commission plan matches the code ' : 'No commission plan matches the codes ' ) . implode( ', ', $result['unresolved'] ) . '. Excluded from the split.';
		}
		if ( empty( $reps ) ) {
			$result['warnings'][] = 'None of the invoice codes matched a configured plan; pool not distributed.';
			return $result;
		}

		// 2. Raw share per rep.
		$equal_fraction = 1.0 / count( $reps );
		$raw = [];
		foreach ( $reps as $i => $r ) {
			$raw[ $i ] = self::raw_share( $r['plan'], $equal_fraction );
		}

		// 3. Normalise (own_share literal vs relative weights).
		$all_own = true;
		foreach ( $reps as $r ) {
			if ( ( $r['plan']['split_policy'] ?? 'full' ) !== 'own_share' ) {
				$all_own = false;
				break;
			}
		}
		$fractions = [];
		if ( $all_own ) {
			$sum_pct = array_sum( $raw );
			if ( $sum_pct > 100.0 + 1e-9 ) {
				$result['warnings'][] = $result['in_doubt'][] = sprintf( 'Own-share percentages total %.2f%% (over 100%%); scaled down to fit the pool.', $sum_pct );
				foreach ( $raw as $i => $pct ) {
					$fractions[ $i ] = $sum_pct > 0 ? ( $pct / $sum_pct ) : 0.0;
				}
			} else {
				if ( $sum_pct < 100.0 - 1e-9 ) {
					$result['warnings'][] = sprintf( 'Own-share percentages total %.2f%%; remaining %.2f%% is unallocated (house).', $sum_pct, 100.0 - $sum_pct );
				}
				foreach ( $raw as $i => $pct ) {
					$fractions[ $i ] = $pct / 100.0;
				}
			}
		} else {
			$sum_raw = array_sum( $raw );
			if ( $sum_raw <= 0 ) {
				$result['warnings'][] = $result['in_doubt'][] = 'Split weights summed to zero; fell back to an equal split.';
				foreach ( $reps as $i => $r ) {
					$fractions[ $i ] = $equal_fraction;
				}
			} else {
				foreach ( $raw as $i => $w ) {
					$fractions[ $i ] = $w / $sum_raw;
				}
			}
		}

		// 4. What each earns on, and at which rate.
		$bases = [];
		$rates = [];
		foreach ( $reps as $i => $r ) {
			$bases[ $i ] = 'billed' === ( $r['plan']['base'] ?? 'net' ) && null !== $net_billed ? $net_billed : $net_commissionable;
			$rates[ $i ] = (float) ( $r['plan']['rate_percent'] ?? 0 );
			$result['by_net'] = $result['by_net'] || ( 'own' !== $choice && $rates[ $i ] > 0 && 'billed' !== ( $r['plan']['base'] ?? 'net' ) );
		}
		$tiers = array_fill_keys( array_keys( $reps ), false );

		// 5. Dollars.
		$stepped = array_filter( $reps, static function ( $r ) { return 'tiered' === ( $r['plan']['structure'] ?? '' ); } );
		if ( 'own' === $choice ) {
			$amounts = [];
			foreach ( $reps as $i => $r ) {
				$tiers[ $i ]   = 'tiered' === ( $r['plan']['structure'] ?? '' );
				$amounts[ $i ] = $tiers[ $i ] ? null : self::own_amount( $r['plan'], $bases[ $i ] * $fractions[ $i ], $fractions[ $i ] );
			}
			$result['pool_rate']   = null;
			$result['pool_amount'] = round( array_sum( array_filter( $amounts, 'is_float' ) ), 2 );
		} else {
			$one_base = 1 === count( array_unique( array_map( static function ( $b ) { return sprintf( '%.2f', $b ); }, $bases ) ) );
			if ( $one_base ) {
				$pool_rate = self::choose( $rates );
				$pool      = round( reset( $bases ) * ( $pool_rate / 100 ), 2 );
			} else {
				$pool_rate = null;   // different things to earn on: the amounts are compared, not the rates
				$pool      = round( self::choose( array_map( static function ( $base, $rate ) { return $base * $rate / 100; }, $bases, $rates ) ), 2 );
			}
			$result['pool_rate']   = $pool_rate;
			$result['pool_amount'] = $pool;
			$amounts               = self::allocate_cents( $pool, $fractions );
			if ( $stepped ) {
				/* translators: %s: the codes of salespeople */
				$said                 = sprintf( __( 'Paid by tiers: %s. Tiers are no single rate, so this shared sale goes by the rates of the others alone (by none, when there are no others). "Each at their own rate", under Settings, Commission, Pay rules, pays everybody by their own plan.', 'zorderz' ), implode( ', ', array_column( $stepped, 'code' ) ) );
				$result['warnings'][] = $said;
				if ( ! array_filter( $rates ) ) {   // nobody on it has a rate, so nobody is paid anything
					$result['in_doubt'][] = $said;
				}
			}
		}
		foreach ( $reps as $i => $r ) {
			$policy = $r['plan']['split_policy'] ?? 'full';
			$row = [
				'code'              => $r['code'],
				'party_id'          => (int) ( $r['plan']['party_id'] ?? 0 ),
				'display_name'      => (string) ( $r['plan']['display_name'] ?? $r['code'] ),
				'policy'            => $policy,
				'share_fraction'    => round( $fractions[ $i ], 6 ),
				'share_label'       => self::share_label( $policy, $r['plan'], $fractions[ $i ] ),
				'rate'              => $rates[ $i ],
				'base_amount'       => round( $bases[ $i ] * $fractions[ $i ], 2 ),
				'by_tiers'          => $tiers[ $i ],
				'commission_amount' => $amounts[ $i ],
			];
			$result['shares'][] = $row;
			if ( $target_party_id !== null && $row['party_id'] === (int) $target_party_id ) {
				$result['target'] = $row;
			}
		}
		if ( $target_party_id !== null && $result['target'] === null ) {
			$result['warnings'][] = 'Requested rep is not listed on this shared invoice; their share is $0.00.';
		}
		return $result;
	}

	/**
	 * What the ledger keeps of who shared a sale: the codes, the rate and the pool, and each share. People are kept by their
	 * id; their names are looked up when it is read. '{}' for a sale of one person, null when a result does not say.
	 */
	public static function keep( array $result ): ?string {
		if ( ! isset( $result['is_shared'] ) ) {
			return null;
		}
		$split = $result['split'] ?? null;
		if ( ! $result['is_shared'] || ! is_array( $split ) ) {
			return '{}';
		}
		$json = wp_json_encode( [
			'codes'  => array_values( (array) ( $result['salesperson_codes'] ?? [] ) ),
			'policy' => $split['policy'] ?? '',
			'rate'   => $split['pool_rate'] ?? null,
			'pool'   => $split['pool_amount'] ?? null,
			'shares' => array_map( static function ( $s ) {
				return [ 'code' => $s['code'], 'party' => $s['party_id'], 'label' => $s['share_label'], 'amount' => $s['commission_amount'] ];
			}, array_values( (array) ( $split['shares'] ?? [] ) ) ),
		] );
		return is_string( $json ) ? $json : null;
	}

	/**
	 * The shares of a row of the ledger, as a calculation gives them: { is_shared, salesperson_codes, split, shares_lost }.
	 * `shares_lost`: the row is from before shares were kept, and the sale was shared, by its figures or by the codes that are
	 * on the invoice today.
	 *
	 * @param string[] $codes_now The codes on the invoice today; none when it is not at hand.
	 */
	public static function of_row( array $row, array $codes_now = [] ): array {
		$kept = json_decode( (string) ( $row['split_json'] ?? '' ), true );
		if ( ! is_array( $kept ) ) {
			$whole = (float) ( $row['share_from'] ?? 0 ) <= 0 && (float) ( $row['share_to'] ?? 1 ) >= 1;
			return [ 'is_shared' => false, 'salesperson_codes' => [], 'split' => null,
				'shares_lost' => self::is_shared( $codes_now ) || ( $whole && (float) ( $row['net_attributed'] ?? 0 ) > 0 && (float) $row['net_attributed'] < (float) ( $row['net_commissionable'] ?? 0 ) - 0.01 ) ];
		}
		$shares = array_map( static function ( $s ) {
			$u    = function_exists( 'get_userdata' ) ? get_userdata( (int) ( $s['party'] ?? 0 ) ) : null;
			$name = trim( (string) ( $u ? $u->display_name : '' ) );
			return [ 'code' => (string) ( $s['code'] ?? '' ), 'party_id' => (int) ( $s['party'] ?? 0 ), 'display_name' => '' !== $name ? $name : (string) ( $s['code'] ?? '' ), 'share_label' => (string) ( $s['label'] ?? '' ), 'commission_amount' => $s['amount'] ?? null ];
		}, array_values( array_filter( (array) ( $kept['shares'] ?? [] ), 'is_array' ) ) );
		return [ 'is_shared' => (bool) $shares, 'salesperson_codes' => array_map( 'strval', (array) ( $kept['codes'] ?? [] ) ),
			'split' => $shares ? [ 'policy' => (string) ( $kept['policy'] ?? '' ), 'pool_rate' => $kept['rate'] ?? null, 'pool_amount' => $kept['pool'] ?? null, 'shares' => $shares ] : null, 'shares_lost' => false ];
	}

	/** Who shared the sale of a row of the ledger, as user ids from the lowest up: one for a whole sale, none when it does not say. */
	public static function people_of_row( array $row ): array {
		$kept = json_decode( (string) ( $row['split_json'] ?? '' ), true );
		if ( is_array( $kept ) ) {
			$ids = array_filter( array_map( static function ( $s ) { return (int) ( is_array( $s ) ? $s['party'] ?? 0 : 0 ); }, (array) ( $kept['shares'] ?? [] ) ) );
			$ids = array_values( array_unique( $ids ? $ids : [ (int) ( $row['user_id'] ?? 0 ) ] ) );
			sort( $ids );
			return $ids;
		}
		$all = (float) ( $row['net_commissionable'] ?? 0 );
		return $all > 0.01 && (float) ( $row['net_attributed'] ?? 0 ) >= $all - 0.01 ? [ (int) ( $row['user_id'] ?? 0 ) ] : [];
	}

	private static function raw_share( array $plan, float $equal_fraction ): float {
		switch ( $plan['split_policy'] ?? 'full' ) {
			case 'weight':
				return max( 0.0, (float) ( $plan['split_weight'] ?? 1 ) );
			case 'own_share':
				return max( 0.0, min( 100.0, (float) ( $plan['split_own_share'] ?? 0 ) ) );
			case 'full':    // a full-rate rep on a shared job is pooled equally (documented resolution)
			case 'equal':
			default:
				return $equal_fraction;
		}
	}

	/** What a person earns alone on their own part of a shared job, by their own plan (own rates; not for tiers). */
	private static function own_amount( array $plan, float $base_part, float $fraction ): float {
		switch ( (string) ( $plan['structure'] ?? '' ) ) {
			case 'flat_rate':
			case 'formula':
				return round( $base_part * (float) ( $plan['rate_percent'] ?? 0 ) / 100, 2 );
			case 'per_job_bonus':
				return round( (float) ( $plan['bonus_per_job'] ?? 0 ) * $fraction, 2 );
		}
		return 0.0;
	}

	/** How a share came about, for a person who reads the statement. */
	private static function share_label( string $policy, array $plan, float $fraction ): string {
		$pct = self::percent( $fraction * 100 );
		switch ( $policy ) {
			case 'weight':
				/* translators: 1: a weight, 2: a percentage */
				return sprintf( __( 'weight %1$s: %2$s', 'zorderz' ), rtrim( self::percent( (float) ( $plan['split_weight'] ?? 1 ) ), '%' ), $pct );
			case 'own_share':
				/* translators: %s: a percentage */
				return sprintf( __( 'own share: %s', 'zorderz' ), $pct );
		}
		/* translators: %s: a percentage */
		return sprintf( __( 'equal share: %s', 'zorderz' ), $pct );
	}

	private static function percent( float $n ): string {
		$s = rtrim( rtrim( number_format( $n, 2, '.', '' ), '0' ), '.' );
		return ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $s ) : $s ) . '%';
	}

	/** One figure for the job, out of one for each person on it: the business's choice (never asked for 'own'). */
	private static function choose( array $rates ): float {
		$rates = array_values( array_map( 'floatval', $rates ) );
		if ( empty( $rates ) ) {
			return 0.0;
		}
		switch ( self::pool_rate_policy() ) {
			case 'min':     return (float) min( $rates );
			case 'average': return (float) ( array_sum( $rates ) / count( $rates ) );
			case 'first':   return (float) reset( $rates );
			case 'max':
			default:        return (float) max( $rates );
		}
	}

	/** Largest-remainder allocation so per-rep cents sum back to the pool. */
	private static function allocate_cents( float $pool, array $fractions ): array {
		$pool_cents   = (int) round( $pool * 100 );
		$allocated    = array_sum( $fractions );
		$target_cents = (int) round( $pool_cents * $allocated );
		$floors       = [];
		$remainders   = [];
		$running      = 0;
		foreach ( $fractions as $i => $f ) {
			$exact          = $pool_cents * $f;
			$floor          = (int) floor( $exact );
			$floors[ $i ]     = $floor;
			$remainders[ $i ] = $exact - $floor;
			$running         += $floor;
		}
		$leftover = $target_cents - $running;
		if ( $leftover > 0 ) {
			arsort( $remainders );
			foreach ( array_keys( $remainders ) as $i ) {
				if ( $leftover <= 0 ) {
					break;
				}
				$floors[ $i ] += 1;
				$leftover     -= 1;
			}
		}
		$out = [];
		foreach ( $floors as $i => $cents ) {
			$out[ $i ] = round( $cents / 100, 2 );
		}
		return $out;
	}
}
