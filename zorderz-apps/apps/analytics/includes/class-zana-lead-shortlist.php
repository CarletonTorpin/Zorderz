<?php
/**
 * ZANA_Lead_Shortlist — the read verb `ledger.lead_customers`: which customers have a paid invoice since a date in the
 * places asked for, and spent at least a minimum, from the site's hourly copy of the billing system. The Leads app asks it
 * first and then looks up only those customers, instead of every customer of every paid invoice.
 *
 * WHAT IT READS. The invoices the Leads app's own billing read keeps: paid, nothing left owing, dated on or after the
 * first day asked for; deleted ones left out, archived ones in. A customer's spend is the sum of those invoices. One
 * prepared query, grouped by customer, town and postal code; no names and no money come back, only billing customer ids.
 *
 * NEVER FEWER THAN THE LIVE SEARCH. The caller checks every shortlisted customer again against the invoices the billing
 * system returns, so the list may be wider than that search and must never be narrower:
 *   - only the minimum spend is applied; a maximum here could drop someone the live read keeps;
 *   - a place that cannot be read is said (`places not read`) and the copy is not used: dropping it in silence would
 *     change the search;
 *   - a customer who matches in everything but the place, with an invoice that names no town (or no postal code), comes
 *     back apart (unplaced_*), for the caller to check by billing address;
 *   - the invoices changed in the two days before the copy caught up come back by id and time (recent), so the caller can
 *     tell one the copy does not hold in its present state.
 *
 * PLACES. A town is the job's, as the ledger keeps it, compared by its whole name with accents, capitals and punctuation
 * set aside; only when no town has that name, the towns that start with it as a word; only when none does, the towns that
 * contain it. The answer says which reading was used. A postal code is not one country's shape: a term with a digit in it
 * is a code when the copy's own codes are written that way (12345, 12345-6789, AB1 2CD, 1234 AB), whole or the part in
 * front of the space.
 *
 * WHO AND WHEN. Company rights (ZANA_Ledger_Access), never the shared device or Demo Mode; and ZANA_Copy_First's rule: the
 * copy loaded and caught up. Otherwise `used` is false with the reason, and the caller runs its own search.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Lead_Shortlist {

	const VERB = 'ledger.lead_customers';

	/** The billing system's own numbers for a paid invoice (paid; collected from a saved card), and what may be left owing on one (rounding): as the Leads app reads them. */
	const PAID_STATUSES = array( 4, 5 );
	const OWING_MAX     = 0.01;

	/** Places read in one ask, and characters of each. */
	const MAX_PLACES  = 100;
	const PLACE_CHARS = 60;

	/** Town names listed in read_as and left_out, for each place. */
	const NAMES_MAX = 8;

	/** Changed invoices listed at most, and how far before the copy's own time they reach back. */
	const RECENT_MAX    = 3000;
	const RECENT_BACK_S = 172800;

	/** More customers than this is no shortlist. */
	const MAX_IDS = 5000;

	/** A way of writing a code counts as the copy's own when at least one code in this many is written so. */
	const SHAPE_SHARE = 50;

	/** Injected in tests: unix now; callable( uid ) => access context; coverage; callable( date_min ) and callable( cut ) => rows, or false. */
	public static $now      = null;
	public static $perm     = null;
	public static $coverage = null;
	public static $rows     = null;
	public static $recent   = null;

	public static function init(): void {
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'register' ), 20 );
		add_filter( 'zdz_capability_annotations', array( __CLASS__, 'annotate' ) );
	}

	public static function register( $caps ) {
		$caps = is_array( $caps ) ? $caps : array();
		$caps[ self::VERB ] = array(
			'callable'   => array( __CLASS__, 'from_capability' ),
			'descriptor' => array(
				'verb'          => self::VERB,
				'source'        => 'sales-analytics',
				'app'           => ZANA_APP_ID,
				'min_tier'      => 'staff',
				'kiosk'         => false,
				'kiosk_bounded' => false,
				'side_effect'   => false,
				'outside'       => false,
				'needs_app'     => false, // the Leads app asks it for people who may never open the chat
				'summary'       => 'From the site\'s hourly copy of the billing system: the ids of customers with paid invoices since a date, in given towns or postal codes and/or spending at least a minimum. No names, no money; never the shared device.',
			),
		);
		return $caps;
	}

	public static function annotate( $a ) {
		$a = is_array( $a ) ? $a : array();
		$a[ self::VERB ] = array( 'app' => ZANA_APP_ID, 'outside' => false, 'needs_app' => false, 'side_effect' => false );
		return $a;
	}

	/* ─────────────────────────── the verb ─────────────────────────── */

	/**
	 * $args: places (array, or one string split on commas), spend_min, spend_max (accepted, never applied), date_min
	 * (Y-m-d). Who asks is stamped by the registry and is the only identity trusted.
	 */
	public static function from_capability( array $args ): array {
		$uid = (int) ( $args['user_id'] ?? 0 );
		$ctx = is_callable( self::$perm ) ? ZANA_Ledger_Access::normalize( (array) call_user_func( self::$perm, $uid ) + array( 'user_id' => $uid ) ) : ZANA_Ledger_Access::context( $uid );
		if ( ! empty( $args['is_kiosk'] ) || 'kiosk' === (string) ( $args['tier'] ?? '' ) ) {
			$ctx['is_kiosk'] = true;
		}
		$why = ZANA_Ledger_Access::why_not( $ctx, 'leads' );
		if ( '' !== $why ) {
			return array( 'success' => false, 'denied' => true, 'reason' => $why, 'message' => ZANA_Ledger_Access::refusal_text( $why ), 'verb' => self::VERB );
		}
		$terms = self::terms( $args['places'] ?? array() );
		$min   = self::money_arg( $args['spend_min'] ?? 0 );
		$max   = self::money_arg( $args['spend_max'] ?? 0 );
		$from  = self::date_arg( $args['date_min'] ?? '' );
		if ( null === $from ) {
			return array( 'success' => false, 'error' => 'date_min must be a date (Y-m-d).', 'verb' => self::VERB );
		}
		if ( ! $terms && $min <= 0 && $max <= 0 ) {
			return array( 'success' => false, 'error' => __( 'Nothing to match: give places or a spend range.', 'zorderz' ), 'verb' => self::VERB );
		}
		$out = array( 'success' => true, 'verb' => self::VERB, 'used' => false, 'reason' => '', 'source' => 'sales-analytics' );
		if ( ! ZANA_Ledger_Access::may( $ctx, 'company' ) ) {
			return array( 'reason' => 'viewer' ) + $out;
		}
		if ( ! $terms && $min <= 0 ) {
			return array( 'reason' => 'nothing to narrow' ) + $out; // a maximum alone rules nobody out here
		}
		$now = null !== self::$now ? (int) self::$now : time();
		$cov = is_array( self::$coverage ) ? self::$coverage : ZANA_Copy_First::coverage();
		$why = ZANA_Copy_First::why_not( 'invoices', array( $from, '', '' ), $ctx, $cov, $now );
		if ( '' !== $why ) {
			return array( 'reason' => $why ) + $out;
		}
		$rows = self::rows( $from );
		if ( ! is_array( $rows ) ) {
			return array( 'reason' => 'read failed' ) + $out;
		}
		$places = self::places( $terms, self::shapes( $rows ) );
		if ( $places['unread'] ) {
			return array( 'reason' => 'places not read', 'places_unread' => $places['unread'] ) + $out;
		}
		$m     = self::match( $rows, $places['places'], $min );
		$as_of = ZANA_Copy_First::as_of( 'invoices', $cov );
		$cut   = '' !== $as_of ? gmdate( 'Y-m-d H:i:s', strtotime( $as_of . ' UTC' ) - self::RECENT_BACK_S ) : '';
		$rec   = '' !== $cut ? self::recent( $cut ) : array();
		if ( ! is_array( $rec ) ) {
			return array( 'reason' => 'read failed' ) + $out;
		}
		if ( count( $m['ids'] ) + count( $m['unplaced_ids'] ) > self::MAX_IDS ) {
			return array( 'reason' => 'too many matches', 'matched' => count( $m['ids'] ) ) + $out;
		}
		$capped = count( $rec ) > self::RECENT_MAX;
		return array_merge( $out, array(
			'used'              => true,
			'customer_ids'      => $m['ids'],
			'matched'           => count( $m['ids'] ),
			'all_years'         => $m['all_years'],
			'unplaced_ids'      => $m['unplaced_ids'],
			'unplaced_town_ids' => $m['unplaced_town_ids'],
			'unplaced_zip_ids'  => $m['unplaced_zip_ids'],
			'recent'            => $capped ? array() : $rec,
			'recent_cut'        => $cut,
			'recent_capped'     => $capped,
			'places'            => array_column( $places['places'], 'label' ),
			'places_unread'     => array(),
			'places_unknown'    => $m['places_unknown'],
			'read_as'           => $m['read_as'],
			'left_out'          => $m['left_out'],
			'steps'             => $m['steps'],
			'date_min'          => $from,
			'spend_min'         => $min,
			'spend_max_applied' => false,
			'as_of'             => $as_of,
			'source_line'       => ZANA_Copy_First::source_line( $as_of, $now ),
		) );
	}

	/* ─────────────────────────── what was asked (pure) ─────────────────────────── */

	/** The places asked for, as written: an array, or one string split on commas; empty ones and repeats dropped. */
	public static function terms( $raw ): array {
		$out = array();
		foreach ( is_string( $raw ) ? explode( ',', $raw ) : ( is_array( $raw ) ? $raw : array() ) as $t ) {
			$t = is_scalar( $t ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $t ) ) : '';
			$t = function_exists( 'mb_substr' ) ? mb_substr( $t, 0, self::PLACE_CHARS ) : substr( $t, 0, self::PLACE_CHARS );
			if ( '' !== $t ) {
				$out[ $t ] = $t;
			}
		}
		return array_values( $out );
	}

	/**
	 * The terms as they are matched: { places: each { kind: zip | town, key, label }, unread: labels }. A term with a
	 * digit in it is a postal code when it is written as the copy's own codes are ($shapes), else unread; so is a term that
	 * comes to nothing as a town, and every one past MAX_PLACES.
	 */
	public static function places( array $terms, array $shapes ): array {
		$out  = array( 'places' => array(), 'unread' => array() );
		$seen = array();
		foreach ( $terms as $t ) {
			$t = (string) $t;
			if ( preg_match( '/\d/', $t ) ) {
				$c   = self::code_of( $t );
				$key = '' !== $c[0] && isset( $shapes[ self::shape( $c[0] ) ] ) ? $c[0] : '';
				$p   = array( 'kind' => 'zip', 'key' => $key, 'label' => $t );
			} else {
				$p = array( 'kind' => 'town', 'key' => self::town_key( $t ), 'label' => $t );
			}
			if ( '' === $p['key'] ) {
				$out['unread'][] = $t;
				continue;
			}
			if ( isset( $seen[ $p['kind'] . ':' . $p['key'] ] ) ) {
				continue;
			}
			$seen[ $p['kind'] . ':' . $p['key'] ] = true;
			if ( count( $out['places'] ) >= self::MAX_PLACES ) {
				$out['unread'][] = $t;
				continue;
			}
			$out['places'][] = $p;
		}
		return $out;
	}

	/**
	 * A postal code as it is matched: array( the code without its space, the part in front of the space or '' ). A code
	 * of five digits and four more is its five digits. Anything that is not written like a code: array( '', '' ).
	 */
	public static function code_of( $raw ): array {
		$z = strtoupper( trim( (string) preg_replace( '/\s+/', ' ', (string) $raw ) ) );
		if ( preg_match( '/^(\d{5})-\d{4}$/', $z, $m ) ) {
			return array( $m[1], '' );
		}
		if ( ! preg_match( '/^(?=.*\d)([A-Z0-9]{2,8})(?:[ -]([A-Z0-9]{2,5}))?$/', $z, $m ) || ( isset( $m[2] ) && ! preg_match( '/\d/', $m[1] ) ) ) {
			return array( '', '' );
		}
		return array( $m[1] . ( $m[2] ?? '' ), isset( $m[2] ) ? $m[1] : '' );
	}

	/** How a code is written: "12345" 99999, "AB12CD" AA99AA. */
	public static function shape( string $code ): string {
		return (string) preg_replace( array( '/[A-Z]/', '/[0-9]/' ), array( 'A', '9' ), $code );
	}

	/** The ways the copy's own codes are written, whole and in front of the space; a stray one (a typing slip) is none. */
	public static function shapes( array $rows ): array {
		$n   = 0;
		$out = array();
		foreach ( $rows as $r ) {
			$c = self::code_of( $r['zip'] ?? '' );
			if ( '' === $c[0] ) {
				continue;
			}
			$n++;
			foreach ( array_unique( array_filter( array( self::shape( $c[0] ), self::shape( $c[1] ) ) ) ) as $s ) {
				$out[ $s ] = ( $out[ $s ] ?? 0 ) + 1;
			}
		}
		return array_filter( $out, function ( $k ) use ( $n ) { return $k * self::SHAPE_SHARE >= $n; } );
	}

	/** A town as it is matched: the ledger's own label for it, without accents, capitals or punctuation. */
	public static function town_key( $raw ): string {
		static $memo = array();
		$raw = (string) $raw;
		if ( ! isset( $memo[ $raw ] ) ) {
			if ( count( $memo ) > 5000 ) {
				$memo = array();
			}
			$k            = self::fold( ZANA_Ledger_Figures::city_label( $raw ) );
			$k            = (string) preg_replace( array( "/[.'\x{2019}`]+/u", '/[\s\x{2010}-\x{2015}-]+/u' ), array( '', ' ' ), $k );
			$memo[ $raw ] = trim( $k );
		}
		return $memo[ $raw ];
	}

	/** Lower case, accents taken off. */
	public static function fold( string $s ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$s = (string) remove_accents( $s );
		} elseif ( class_exists( 'Normalizer' ) ) {
			$s = (string) preg_replace( '/\p{Mn}+/u', '', (string) Normalizer::normalize( $s, Normalizer::FORM_D ) );
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** A sum from the request: a positive number, else 0 for no bound. */
	public static function money_arg( $v ): float {
		$v = is_string( $v ) ? str_replace( array( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$', '$', ',', ' ' ), '', $v ) : $v;
		return is_numeric( $v ) && (float) $v > 0 && is_finite( (float) $v ) ? round( (float) $v, 2 ) : 0.0;
	}

	public static function date_arg( $v ): ?string {
		$s = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $s, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $s : null;
	}

	/* ─────────────────────────── the match (pure) ─────────────────────────── */

	/**
	 * Which of the copy's towns each town term stands for: the whole name (step 1); else the towns that start with it as
	 * a word (2); else the towns that contain it (3); none: step 0. term key => { keys: town key => true, step }.
	 */
	public static function town_matches( array $places, array $towns ): array {
		$out = array();
		foreach ( $places as $p ) {
			$t = (string) $p['key'];
			if ( 'town' !== $p['kind'] || isset( $out[ $t ] ) ) {
				continue;
			}
			$keys = isset( $towns[ $t ] ) ? array( $t => true ) : array();
			$step = $keys ? 1 : 0;
			foreach ( array( 2, 3 ) as $s ) {
				if ( $keys ) {
					break;
				}
				foreach ( array_keys( $towns ) as $k ) {
					$at = strpos( (string) $k, 2 === $s ? $t . ' ' : $t );
					if ( 2 === $s ? 0 === $at : false !== $at ) {
						$keys[ $k ] = true;
						$step       = $s;
					}
				}
			}
			$out[ $t ] = array( 'keys' => $keys, 'step' => $step );
		}
		return $out;
	}

	/**
	 * $rows: one for each customer, town and postal code { customer_id, city, zip, amt_all, amt_win, n_win }: paid
	 * invoices, their sum over every year and since the first day, and how many since then. A customer matches when an
	 * invoice of theirs since that day is in a place asked for and their spend since that day, everywhere, reaches $min.
	 */
	public static function match( array $rows, array $places, float $min ): array {
		$towns = array();
		foreach ( $rows as $r ) {
			$k = self::town_key( $r['city'] ?? '' );
			if ( '' !== $k && ! isset( $towns[ $k ] ) ) {
				$towns[ $k ] = ZANA_Ledger_Figures::city_label( $r['city'] );
			}
		}
		$tm     = self::town_matches( $places, $towns );
		$shapes = self::shapes( $rows );
		$cust   = array();
		$hit    = array();
		foreach ( $rows as $r ) {
			$cid = (int) ( $r['customer_id'] ?? 0 );
			if ( $cid <= 0 ) {
				continue;
			}
			$c     = $cust[ $cid ] ?? array( 'win' => 0.0, 'all' => 0.0, 'any' => false, 'in' => false, 'ever' => false, 'no_town' => false, 'no_zip' => false );
			$n     = (int) ( $r['n_win'] ?? 0 );
			$town  = self::town_key( $r['city'] ?? '' );
			$code  = self::code_of( $r['zip'] ?? '' );
			$code  = '' !== $code[0] && isset( $shapes[ self::shape( $code[0] ) ] ) ? $code : array( '', '' ); // a slip can never be asked for, so it judges nobody
			$c['win'] += (float) ( $r['amt_win'] ?? 0 );
			$c['all'] += (float) ( $r['amt_all'] ?? 0 );
			if ( $n > 0 ) {
				$c['any']     = true;
				$c['no_town'] = $c['no_town'] || '' === $town;
				$c['no_zip']  = $c['no_zip'] || '' === $code[0];
			}
			foreach ( $places as $p ) {
				$in = 'zip' === $p['kind'] ? ( '' !== $code[0] && ( $p['key'] === $code[0] || $p['key'] === $code[1] ) ) : ( '' !== $town && isset( $tm[ $p['key'] ]['keys'][ $town ] ) );
				if ( $in ) {
					$hit[ $p['kind'] . ':' . $p['key'] ] = true;
					$c['ever'] = true;
					$c['in']   = $c['in'] || $n > 0;
				}
			}
			$cust[ $cid ] = $c;
		}
		$kinds  = array_column( $places, 'kind' );
		$ids    = array();
		$u_town = array();
		$u_zip  = array();
		$all    = 0;
		foreach ( $cust as $cid => $c ) {
			$enough = $c['any'] && ( $min <= 0 || round( $c['win'], 2 ) >= round( $min, 2 ) );
			if ( $enough && ( ! $places || $c['in'] ) ) {
				$ids[] = (int) $cid;
			} elseif ( $enough ) {
				// the copy cannot rule someone out by a kind of place one of their invoices does not name
				if ( $c['no_town'] && in_array( 'town', $kinds, true ) ) {
					$u_town[] = (int) $cid;
				}
				if ( $c['no_zip'] && in_array( 'zip', $kinds, true ) ) {
					$u_zip[] = (int) $cid;
				}
			}
			if ( ( ! $places || $c['ever'] ) && ( $min <= 0 || round( $c['all'], 2 ) >= round( $min, 2 ) ) ) {
				$all++;
			}
		}
		$unplaced = array_values( array_unique( array_merge( $u_town, $u_zip ) ) );
		sort( $ids );
		sort( $u_town );
		sort( $u_zip );
		sort( $unplaced );
		$out = array( 'ids' => $ids, 'unplaced_ids' => $unplaced, 'unplaced_town_ids' => $u_town, 'unplaced_zip_ids' => $u_zip, 'all_years' => $all,
			'places_unknown' => array(), 'read_as' => array(), 'left_out' => array(), 'steps' => array() );
		$names = function ( array $keys ) use ( $towns ) {
			$l = array_map( function ( $k ) use ( $towns ) { return $towns[ $k ]; }, $keys );
			sort( $l );
			return array_slice( $l, 0, self::NAMES_MAX );
		};
		foreach ( $places as $p ) {
			if ( empty( $hit[ $p['kind'] . ':' . $p['key'] ] ) ) {
				$out['places_unknown'][] = $p['label'];
			}
			if ( 'town' !== $p['kind'] ) {
				continue;
			}
			$t                           = $tm[ $p['key'] ];
			$out['steps'][ $p['label'] ] = $t['step'];
			if ( $t['step'] > 1 ) {
				$out['read_as'][ $p['label'] ] = $names( array_keys( $t['keys'] ) );
			} elseif ( 1 === $t['step'] ) {
				$longer = array_filter( array_keys( $towns ), function ( $k ) use ( $p ) { return (string) $k !== $p['key'] && false !== strpos( (string) $k, $p['key'] ); } );
				if ( $longer ) {
					$out['left_out'][ $p['label'] ] = $names( $longer );
				}
			}
		}
		return $out;
	}

	/* ─────────────────────────── reading the copy ─────────────────────────── */

	/** The copy's paid invoices with nothing owing, grouped; false when they could not be read. */
	public static function rows( string $date_min ) {
		if ( is_callable( self::$rows ) ) {
			return call_user_func( self::$rows, $date_min );
		}
		global $wpdb;
		$t = ZANA_Ledger_Store::table( 'invoices' );
		return self::got( $wpdb->get_results( $wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's own table name
			"SELECT customer_id, city, zip, SUM(amount) AS amt_all, SUM(CASE WHEN inv_date >= %s THEN amount ELSE 0 END) AS amt_win, SUM(CASE WHEN inv_date >= %s THEN 1 ELSE 0 END) AS n_win FROM {$t} WHERE status IN ( %d, %d ) AND outstanding <= %f AND customer_id > 0 AND inv_date IS NOT NULL AND vis_state <> 1 GROUP BY customer_id, city, zip",
			$date_min, $date_min, self::PAID_STATUSES[0], self::PAID_STATUSES[1], self::OWING_MAX
		), ARRAY_A ), 'paid invoices' );
	}

	/** The copy's invoices changed on or after $cut (UTC): invoice id => when; one past RECENT_MAX at most; false on a failure. */
	public static function recent( string $cut ) {
		if ( is_callable( self::$recent ) ) {
			return call_user_func( self::$recent, $cut );
		}
		global $wpdb;
		$t   = ZANA_Ledger_Store::table( 'invoices' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's own table name
		$got = self::got( $wpdb->get_results( $wpdb->prepare( "SELECT invoice_id, fb_updated FROM {$t} WHERE fb_updated >= %s LIMIT %d", $cut, self::RECENT_MAX + 1 ), ARRAY_A ), 'changed invoices' );
		return is_array( $got ) ? array_column( $got, 'fb_updated', 'invoice_id' ) : false;
	}

	/** Rows as the database gave them, or false when it failed (never an empty list that hides a failure). */
	private static function got( $rows, string $what ) {
		global $wpdb;
		if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			error_log( 'Zorderz Analytics: the lead shortlist could not read the copy (' . $what . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fixed words, for whoever looks into it
			return false;
		}
		return $rows;
	}
}
