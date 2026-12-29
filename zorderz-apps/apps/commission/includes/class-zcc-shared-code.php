<?php
/**
 * ZCC_Shared_Code: whose a salesperson's code was, and when.
 *
 * An invoice says "(AB)". That is whoever had the code AB when it was made, and codes move: two people have the same
 * initials for a while, one of them gets another code, somebody leaves and a new colleague has the same letters. Read by the
 * codes of today alone, the open sales from before would go along to somebody else. So it is kept here who had which code,
 * from which day until which, and a sale whose code was not only this person's on the day of the invoice waits until an
 * administrator says whose it is (ZCC_Held, `code_of_two`).
 *
 * It is noted whenever a commission is worked out, and right before a code, a name, or a pay plan is changed, so that it is
 * known also where nobody opened Commission in between. A change is dated from the last day on which it was noted to be
 * otherwise until the day it is noticed: a sale from the days between is asked about, never guessed. From before the first
 * note nothing is known, and the codes of that day count.
 *
 * One option (`zcc_shared_codes`, not autoloaded): { day: when it was noted last, codes: { code => [ { people: user ids, since:
 * a day or '', until: a day or '' while it is so }, ... ] } }.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Shared_Code {

	const OPTION = 'zcc_shared_codes';

	/** Tests: the day it is ("YYYY-MM-DD"). */
	public static $today = null;

	public static function init(): void {
		foreach ( [ 'add', 'update', 'delete' ] as $what ) {
			add_filter( $what . '_user_metadata', [ __CLASS__, 'before_meta' ], 10, 3 );
			add_action( ( 'add' === $what ? 'added' : $what . 'd' ) . '_user_meta', [ __CLASS__, 'after_meta' ], 10, 3 );
		}
		add_filter( 'wp_pre_insert_user_data', static function ( $data ) {   // without a code of their own, somebody's is made of their name
			ZCC_Shared_Code::note();
			return $data;
		} );
		add_action( 'delete_user', [ __CLASS__, 'note' ], 1, 0 );
		foreach ( [ 'profile_update', 'user_register', 'deleted_user' ] as $after ) {
			add_action( $after, [ __CLASS__, 'note_after' ], 99, 0 );
		}
	}

	/** Is this one of the fields that say whose a code is? */
	private static function is_ours( $key ): bool {
		return class_exists( 'ZDZ_Compensation' ) && in_array( $key, class_exists( 'ZDZ_Salesperson_Code' ) ? [ ZDZ_Compensation::META_STRUCTURE, ZDZ_Salesperson_Code::PROFILE_KEY, ZDZ_Salesperson_Code::PARTY_KEY, ZDZ_Salesperson_Code::SHORT_KEY, ZDZ_Salesperson_Code::BILLING_KEY ] : [ ZDZ_Compensation::META_STRUCTURE, 'zdz_party_code' ], true );
	}

	/** Before a code or a plan is written. Changes nothing of what is written. */
	public static function before_meta( $check, $user_id = 0, $key = '' ) {
		if ( self::is_ours( $key ) ) {
			self::note();
		}
		return $check;
	}

	/** And right after it: a code that two people had for one day is not theirs until somebody opens Commission again. */
	public static function after_meta( $meta_id = 0, $user_id = 0, $key = '' ): void {
		if ( self::is_ours( $key ) ) {
			self::note_after();
		}
	}

	/** Whose each code is now, with the people read afresh. */
	public static function note_after(): void {
		if ( ! class_exists( 'ZDZ_Compensation' ) ) {
			return;
		}
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'forget' ) ) {
			ZDZ_Party::forget();
		}
		ZDZ_Compensation::flush_code_cache();
		self::note();
	}

	/** @return array{day:string,codes:array<string,array<int,array{people:int[],since:string,until:string}>>} */
	public static function all(): array {
		$v     = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
		$codes = [];
		foreach ( is_array( $v ) && is_array( $v['codes'] ?? null ) ? $v['codes'] : [] as $code => $spans ) {
			$codes[ $code ] = array_values( array_filter( is_array( $spans ) ? $spans : [], static function ( $s ) {   // an entry that is not whole says nothing
				return is_array( $s ) && is_array( $s['people'] ?? null ) && is_string( $s['since'] ?? null ) && is_string( $s['until'] ?? null );
			} ) );
		}
		return [ 'day' => is_array( $v ) && is_string( $v['day'] ?? null ) ? $v['day'] : '', 'codes' => $codes ];
	}

	/** Keep whose each code is now, and close what is not so any more. */
	public static function note(): void {
		if ( ! class_exists( 'ZDZ_Compensation' ) || ! method_exists( 'ZDZ_Compensation', 'code_people' ) ) {
			return;
		}
		$was   = self::all();
		$new   = $was;
		$today = is_string( self::$today ) ? self::$today : (string) current_time( 'Y-m-d' );
		$now   = ZDZ_Compensation::code_people();
		foreach ( $was['codes'] + $now as $code => $x ) {
			$people = array_values( array_unique( array_map( 'intval', (array) ( $now[ $code ] ?? [] ) ) ) );
			sort( $people );
			$spans = array_values( (array) ( $was['codes'][ $code ] ?? [] ) );
			$last  = count( $spans ) - 1;
			$open  = $last >= 0 && '' === (string) $spans[ $last ]['until'] ? (array) $spans[ $last ]['people'] : [];
			if ( $open === $people ) {
				continue;
			}
			if ( $open ) {
				$spans[ $last ]['until'] = $today;
			}
			if ( $people ) {
				$spans[] = [ 'people' => $people, 'since' => min( $was['day'], $today ), 'until' => '' ];
			}
			$new['codes'][ $code ] = $spans;
		}
		$new['day'] = $today;
		if ( $new !== $was ) {
			update_option( self::OPTION, $new, false );
		}
	}

	/**
	 * Who else may be meant by a code on a sale: whoever had it on the day of the invoice, or on the day before (the office
	 * can date an invoice for tomorrow, and the site's clock can be behind). When nobody had it on that day, it is the last
	 * one before: the sale of somebody who has left is not the sale of whoever gets the code next.
	 *
	 * @param string $day The day of the invoice; '' when it has none.
	 * @return int[] user ids; none when the code was this person's alone, or when nothing is known of that day
	 */
	public static function others( string $code, int $party_id, string $day ): array {
		$out  = [];
		$last = [ '', [] ];
		$ts   = '' === $day ? false : strtotime( $day . ' 00:00:00 UTC' );
		$eve  = false === $ts ? $day : gmdate( 'Y-m-d', $ts - 86400 );
		foreach ( self::all()['codes'][ $code ] ?? [] as $s ) {
			if ( '' === $day || ( $day >= $s['since'] && ( '' === $s['until'] || $eve <= $s['until'] ) ) ) {
				$out = array_merge( $out, array_map( 'intval', $s['people'] ) );
			} elseif ( '' !== $s['until'] && $s['until'] < $day && $s['until'] >= $last[0] ) {
				$last = [ $s['until'], array_map( 'intval', $s['people'] ) ];
			}
		}
		$out = $out ?: $last[1];
		$out = array_values( array_unique( array_diff( $out, [ $party_id ] ) ) );
		sort( $out );
		return $out;
	}
}
