<?php
/**
 * ZANA_Count_Route — "how many desk lamps did we sell last month?" is counted by the business's own counting verb
 * (`commission.units`, the app that reads each invoice's lines), with the period kept, and never by a model.
 *
 *   route()          a question that asks only for the count (ZANA_Count_Words: every word understood) is answered here:
 *                    the count, what it counts by, and the other count beside it
 *   data_context()   a question that asks for a count and something more gets the count as data (block()), with how to
 *                    quote it; the model writes the answer
 *   follow_up()      "and in October?", "what about floor lamps?", "and by month?" right after such an answer: the same
 *                    question with a new period, a new item or each month beside the total
 *
 * WHAT IT COUNTS BY. Sold = invoices dated in the period, except drafts. Paid = paid and part-paid invoices, by the day they
 * were paid. Both are asked for in one call and both are said: sold first, unless the question is worded about pay; "the
 * same" when they are; one line on why when they differ. The words follow the basis the verb says it REALLY used, so an
 * app that can only count by the paid date is never quoted as "sold". A count that could not be made is said as that, never
 * as 0. Lines no catalog item explains are said, never guessed. Nothing here adds one count to another: a total is the
 * verb's own, and so is each month's number beside it (ZANA_Count_Parts), shown only when the months add up to the total.
 * Two periods set side by side are two counts.
 *
 * WHILE THE BILLING SYSTEM CANNOT BE READ the verb may count what was SOLD from its own old copy, for an asker that shows
 * how old it is (`stale_ok`). This one does (ZANA_Copy_Age prints the line), for a question plainly about sales that asks
 * nothing narrower than the count. The count by the date paid waits: pay is worked out on it.
 *
 * WHO: the count is the whole company's. It needs the registry's yes for the verb and the right to see others' figures
 * (ZANA_Ledger_Access); anyone else's question goes on as before. Never the shared device, never Demo Mode.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-count-parts.php';

class ZANA_Count_Route {

	const VERB  = 'commission.units';
	const LINES = 12;   // items listed one a line; more are said as a number

	/** Tests hand in the verb: callable( array $payload, int $uid ) => array. */
	public static $invoke = null;

	/** @var array counts asked for this request, by what was asked */
	private static $memo = array();

	/** @var bool this turn's data holds a count */
	private static $counted = false;

	public static function boot(): void {
		add_filter( 'zdz_analytics_data_context', array( __CLASS__, 'data_context' ), 15, 4 );
	}

	public static function reset(): void {
		self::$memo    = array();
		self::$counted = false;
		ZANA_Count_Words::flush();
	}

	/** May this person be given the whole company's piece counts? */
	public static function may( int $uid ): bool {
		$ctx = ZANA_Ledger_Access::context( $uid );
		if ( '' !== ZANA_Ledger_Access::why_not( $ctx, 'leads' ) || empty( $ctx['others'] ) ) {
			return false;
		}
		return is_callable( self::$invoke ) || ( class_exists( 'ZDZ_Capabilities' ) && ZDZ_Capabilities::can( self::VERB, $uid ) );
	}

	/* ─────────────────────────── a question that asks only this ─────────────────────────── */

	/** The answer, or null when the question is not this one's (or this person's). */
	public static function route( int $uid, string $message, array $history = array() ): ?string {
		$q = ZANA_Count_Words::read( $message );
		if ( null === $q && $history ) {
			$q = self::follow_up( $message, $history );
		}
		if ( null === $q || ! $q['whole'] || ! self::may( $uid ) ) {
			return null;
		}
		$c = self::count( $q, $uid );
		return null === $c ? null : self::answer( $q, $c );
	}

	/**
	 * The earlier count question with what this message changes: its period ("and in October?"), or its item ("what about
	 * floor lamps?"), or that each month is wanted ("and by month?"). Only right after a count answer, and only when the
	 * message says nothing else.
	 */
	public static function follow_up( string $message, array $history ): ?array {
		$history = array_values( $history );
		$i       = count( $history ) - 1;
		while ( $i >= 0 && 'assistant' !== ( $history[ $i ]['role'] ?? '' ) ) {
			$i--;
		}
		if ( $i < 1 || ! self::is_answer( (string) ( $history[ $i ]['content'] ?? '' ) ) || mb_strlen( $message ) > 120 ) {
			return null;
		}
		$t      = trim( (string) preg_replace( '/^(?:(?:and|ok|okay|so|now|then),? )*(?:what about |how about )?/', '', ZANA_Count_Words::period_text( $message ) ) );
		list( $t, $by ) = ZANA_Count_Words::by( $t );
		$period = ZANA_Ledger_Periods::period_in( $t );
		$named  = ZANA_Count_Words::named( array_values( array_filter( explode( ' ', ZANA_Count_Words::plain( ZANA_Ledger_Periods::without( $t ) ) ), 'strlen' ) ) );
		$small  = $by ? array_merge( ZANA_Count_Words::FILLER, array( 'it', 'just', 'split', 'break', 'broken', 'down', 'up' ) ) : array( 'and', 'just', 'only' );
		$rest   = array_filter( $named['left'], function ( $w ) use ( $small ) {
			return ! in_array( $w, ZANA_Count_Words::BESIDE, true ) && ! in_array( $w, $small, true );
		} );
		if ( $rest || false === $period || 1 !== (int) (bool) $by + (int) (bool) $named['ids'] + (int) ( null !== $period ) ) {
			return null;   // more than one thing changed, or nothing did
		}
		for ( --$i; $i >= 0; $i-- ) {
			if ( 'user' === ( $history[ $i ]['role'] ?? '' ) ) {
				$said = (string) ( $history[ $i ]['content'] ?? '' );
				$q    = ZANA_Count_Words::read( $said ) ?? self::follow_up( $said, array_slice( $history, 0, $i ) );
				if ( null === $q || ! $q['whole'] ) {
					return null;
				}
				if ( $by ) {
					return array( 'by' => $by, 'parts' => true ) + $q;
				}
				return null !== $period ? array( 'period' => $period, 'periods' => array( $period ) ) + $q : array( 'ids' => $named['ids'] ) + $q;
			}
		}
		return null;
	}

	/* ─────────────────────────── the count ─────────────────────────── */

	/**
	 * Ask the verb. Null when it may not, or cannot, answer this question (then the turn goes on without it); else
	 * { failed: true } or { basis, counts [id => pieces], total (null: not known for these items), invoices, unread, paid }, paid being
	 * the same shape, 'same', or null when there is no paid count beside it. With parts asked for: parts, each { unit, label,
	 * counts, ... }, false when they may not be shown, undated (paid, and in no month), and longer (a month's paid count can be
	 * higher than on its paycheck). From an old copy: stale, how far
	 * it reaches, and paid_waits.
	 */
	public static function count( array $q, int $uid ): ?array {
		$payload = array(
			'date_start' => $q['period'][0],
			'date_end'   => $q['period'][1],
			'kinds'      => $q['ids'] ? implode( ',', $q['ids'] ) : 'all',
			'date_basis' => 'issued',
			'also_paid'  => true,
		);
		$asked = ! empty( $q['parts'] ) ? ZANA_Count_Parts::for_period( $q['period'], (array) ( $q['by'] ?? array() ) ) : array();
		if ( $asked ) {
			$payload['parts'] = ZANA_Count_Parts::payload( $asked );
		}
		if ( 'sold' === $q['lead'] && ! empty( $q['plain'] ) && class_exists( 'ZANA_Copy_Age' ) && ZANA_Copy_First::enabled() && ZANA_Copy_Age::may() ) {
			$payload['stale_ok'] = true;   // the server prints how old it is under the answer
			if ( ZANA_Billing_Down::skip() ) {
				$payload['billing_down'] = true;
			}
		}
		$key = md5( (string) wp_json_encode( array( $uid, $payload ) ) );
		if ( array_key_exists( $key, self::$memo ) ) {
			return self::$memo[ $key ];
		}
		try {
			$r = is_callable( self::$invoke ) ? call_user_func( self::$invoke, $payload, $uid )
				: ( (int) get_current_user_id() === $uid && class_exists( 'ZDZ_Capabilities' ) ? ZDZ_Capabilities::invoke( self::VERB, $payload ) : array( 'denied' => true ) );
		} catch ( \Throwable $e ) {
			$r = array( 'success' => false, 'error' => 'stopped' );
		}
		$c = self::understood( is_array( $r ) ? $r : array( 'success' => false ), $q['ids'], $asked );
		if ( ! empty( $c['stale'] ) ) {
			if ( empty( $payload['stale_ok'] ) || $c['stale'] < ZANA_Ledger_Periods::now() - ZANA_Copy_First::STALE_MAX_S ) {
				$c = array( 'failed' => true );   // nobody would say how old it is, or it is too old to stand in
			} else {
				ZANA_Copy_Age::used( $c['stale'] );
				if ( ! ZANA_Billing_Down::skip() ) {
					ZANA_Billing_Down::met();   // it has just failed the counting app: nobody waits for it again
				}
			}
		}
		return self::$memo[ $key ] = $c;
	}

	/** The verb's reply for the items asked about, with the parts asked for (ZANA_Count_Parts::for_period()). Pure. */
	public static function understood( array $r, array $ids, array $asked = array() ): ?array {
		if ( ! empty( $r['denied'] ) || ! empty( $r['needs_confirm'] ) ) {
			return null;
		}
		if ( empty( $r['success'] ) || '' !== trim( (string) ( $r['error'] ?? '' ) ) || ! is_array( $r['counts'] ?? null ) ) {
			return array( 'failed' => true );
		}
		// A reply that names no basis comes from an app that counts by the paid date and only the items that earn a piece rate:
		// an item missing from it was not asked about, which is not the same as none.
		$knows = isset( $r['date_basis'] );
		$one   = function ( array $x ) use ( $ids, $knows ): ?array {
			$counts = array();
			foreach ( $x['counts'] as $id => $n ) {
				if ( is_scalar( $n ) && ( ! $ids || in_array( (string) $id, $ids, true ) ) ) {
					$counts[ (string) $id ] = self::whole_or_not( $n );
				}
			}
			foreach ( $ids as $id ) {
				if ( ! isset( $counts[ $id ] ) ) {
					if ( ! $knows ) {
						return null;
					}
					$counts[ $id ] = 0;
				}
			}
			return array(
				'counts'   => $counts,
				'total'    => 1 === count( $counts ) ? reset( $counts ) : ( ( $knows || ! $ids ) && isset( $x['units_total'] ) ? self::whole_or_not( $x['units_total'] ) : null ),
				'invoices' => max( 0, (int) ( $x['job_count'] ?? 0 ) ),
				'unread'   => max( 0, (int) ( $x['unclassified_lines'] ?? 0 ) ),
			);
		};
		// each month's own count: only when all of them are there and add up to this side's total
		$parts = function ( array $x, array $side ) use ( $one, $asked ): array {
			if ( ! $asked ) {
				return $side;
			}
			$own           = ZANA_Count_Parts::checked( $x, $asked );
			$side['parts'] = false;
			if ( null !== $own ) {
				$side['parts'] = array();
				foreach ( $own as $i => $p ) {
					$side['parts'][] = array( 'unit' => $asked[ $i ]['unit'], 'label' => $asked[ $i ]['label'] ) + $one( $p );
				}
				if ( is_array( $x['undated']['counts'] ?? null ) ) {
					$side['undated'] = $one( $x['undated'] );
				}
				if ( 'paid_longer_look_back' === ( $x['parts_note'] ?? '' ) ) {
					$side['longer'] = true;
				}
			}
			return $side;
		};
		$main = $one( $r );
		if ( null === $main ) {
			return null;
		}
		$main = $parts( $r, $main );
		if ( ! empty( $r['stale'] ) ) {
			$at = is_numeric( $r['complete_up_to'] ?? null ) ? (int) $r['complete_up_to'] : 0;
			if ( $at <= 0 || 'issued' !== strtolower( trim( (string) ( $r['date_basis'] ?? '' ) ) ) ) {
				return array( 'failed' => true );   // old, and it does not say how old, or it is the count pay is worked out on
			}
			return array( 'basis' => 'sold', 'paid' => null, 'stale' => $at, 'paid_waits' => true ) + $main;
		}
		$main['basis'] = 'issued' === strtolower( trim( (string) ( $r['date_basis'] ?? '' ) ) ) ? 'sold' : 'paid';
		$main['paid']  = null;
		$p             = $r['paid_basis'] ?? null;
		if ( 'sold' === $main['basis'] && is_array( $p ) && ! empty( $p['success'] ) && is_array( $p['counts'] ?? null ) && '' === trim( (string) ( $p['error'] ?? '' ) ) ) {
			$paid         = $parts( $p, $one( $p ) );
			$a            = array_filter( $main['counts'] );
			$b            = array_filter( $paid['counts'] );
			ksort( $a );
			ksort( $b );
			$main['paid'] = $a === $b && $main['total'] === $paid['total'] && ( $main['parts'] ?? null ) === ( $paid['parts'] ?? null ) ? 'same' : $paid;
		}
		return $main;
	}

	/* ─────────────────────────── in words ─────────────────────────── */

	/** The period as a count says it: "in November 2026", "on June 5, 2026" (ZANA_Ledger_Periods::in_words()). */
	public static function when( array $period ): string {
		return ZANA_Ledger_Periods::in_words( $period );
	}

	private static function name( string $id ): string {
		$m = null === ZANA_Count_Words::$items && class_exists( 'ZDZ_Item_Engine' ) ? ZDZ_Item_Engine::count_meta( $id ) : (array) ( ZANA_Count_Words::$items[ $id ] ?? array() );
		$n = trim( (string) ( $m['display_name'] ?? '' ) );
		return (string) preg_replace( '/([\\\\`*_\[\]<>#|~])/', '\\\\$1', '' !== $n ? $n : $id );
	}

	/** One basis: a line for one item, a heading and a list for several. $verb: 'sold' or 'paid'. */
	private static function lines( array $c, string $verb, string $when ): string {
		arsort( $c['counts'] );
		$word = 'sold' === $verb ? __( 'sold', 'zorderz' ) : __( 'paid', 'zorderz' );
		if ( 1 === count( $c['counts'] ) ) {
			$id = (string) array_key_first( $c['counts'] );
			/* translators: 1: an item, 2: "sold" or "paid", 3: when, 4: how many */
			return sprintf( __( '%1$s, %2$s %3$s: %4$s', 'zorderz' ), self::name( $id ), $word, $when, self::n( $c['counts'][ $id ] ) );
		}
		$some = array_filter( $c['counts'] );
		$out  = null !== $c['total']
			/* translators: 1: "Sold" or "Paid", 2: when, 3: how many pieces */
			? sprintf( __( '%1$s %2$s: %3$s pieces in all', 'zorderz' ), self::first_up( $word ), $when, self::n( $c['total'] ) )
			/* translators: 1: "Sold" or "Paid", 2: when */
			: sprintf( __( '%1$s %2$s', 'zorderz' ), self::first_up( $word ), $when );
		foreach ( array_slice( $some, 0, self::LINES, true ) as $id => $n ) {
			$out .= "\n- " . self::name( (string) $id ) . ': ' . self::n( $n );
		}
		if ( count( $some ) > self::LINES ) {
			/* translators: %d: how many more items */
			$out .= "\n- " . sprintf( __( '%d more items are in the total', 'zorderz' ), count( $some ) - self::LINES );
		}
		return $out;
	}

	private static function first_up( string $s ): string {
		return mb_strtoupper( mb_substr( $s, 0, 1 ) ) . mb_substr( $s, 1 );
	}

	/** A count as it came: an integer, or the fraction of a business that sells by the yard or the hour (2.5). */
	private static function whole_or_not( $n ) {
		$n = round( (float) $n, 2 );
		return floor( $n ) === $n ? (int) $n : $n;
	}

	/** @param int|float $v */
	private static function n( $v ): string {
		$places = is_int( $v ) ? 0 : strlen( rtrim( substr( sprintf( '%.2F', $v ), -2 ), '0' ) );
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $v, $places ) : number_format( $v, $places );
	}

	private static function by( string $verb ): string {
		return 'sold' === $verb
			? __( 'Counted by invoice date: every invoice dated in the period except drafts.', 'zorderz' )
			: __( 'Counted by the date paid: paid and part-paid invoices.', 'zorderz' );
	}

	/** Is this text one of this route's answers? */
	public static function is_answer( string $text ): bool {
		return 0 === strpos( ltrim( $text ), '**' ) && ( false !== strpos( $text, self::by( 'sold' ) ) || false !== strpos( $text, self::by( 'paid' ) ) );
	}

	/** The whole answer: the count, what it counts by, the other count, and what is not in it. */
	public static function answer( array $q, array $c ): string {
		if ( ! empty( $c['failed'] ) ) {
			return __( 'I could not make that count just now, so I have no number to give. Please ask again in a minute.', 'zorderz' );
		}
		$when  = self::when( $q['period'] );
		$paid  = $c['paid'];
		$split = is_array( $paid ) && $paid['counts'] == $c['counts'] && $paid['total'] === $c['total'];   // the totals agree, the months do not
		$lead  = 'paid' === $q['lead'] && is_array( $paid ) ? 'paid' : $c['basis'];
		$main  = 'paid' === $lead && is_array( $paid ) ? $paid : $c;
		$parts = explode( "\n", self::lines( $main, $lead, $when ), 2 );
		$out   = array( '**' . $parts[0] . '**' . ( isset( $parts[1] ) ? "\n" . $parts[1] : '' ), self::by( $lead ) );
		if ( ! empty( $q['by'] ) ) {
			array_splice( $out, 1, 0, self::by_part( $q, $c ) );
		}
		if ( ! empty( $c['paid_waits'] ) ) {
			$out[] = __( 'The count by the date paid waits until the billing system can be read.', 'zorderz' );
		} elseif ( $split ) {
			$out[] = __( 'The count by the date paid is the same for the whole period, but not in each part of it: an invoice counts as sold on its own date and as paid on the day it was paid.', 'zorderz' );
		} elseif ( is_array( $paid ) ) {
			$other = 'paid' === $lead ? 'sold' : 'paid';
			$out[] = self::lines( 'paid' === $other ? $paid : $c, $other, $when ) . "\n" . self::by( $other );
			$out[] = __( 'Why the two differ: an invoice dated in the period and unpaid, or paid later, is only in the sold count; one dated earlier and paid in the period is only in the paid count.', 'zorderz' );
		} elseif ( 'same' === $paid ) {
			$out[] = __( 'The count by the date paid is the same.', 'zorderz' );
		} elseif ( 'paid' === $q['lead'] && 'sold' === $c['basis'] ) {
			$out[] = __( 'The count by the date paid is not available just now.', 'zorderz' );
		} elseif ( 'sold' === $q['lead'] && 'paid' === $c['basis'] ) {
			$out[] = __( 'The count by invoice date is not available here, so this is not what was sold in the period.', 'zorderz' );
		}
		if ( $main['unread'] > 0 ) {
			/* translators: %s: how many invoice lines */
			$out[] = sprintf( _n( '%s line on those invoices matches nothing in the catalog and is not counted. It needs a look.', '%s lines on those invoices match nothing in the catalog and are not counted. They need a look.', $main['unread'], 'zorderz' ), self::n( $main['unread'] ) );
		}
		return implode( "\n\n", $out );
	}

	/** The table a question "by month" is answered with, for each kind of part it asks for; a line when there is none to show. */
	private static function by_part( array $q, array $c ): array {
		$heads = array( 'month' => __( 'Month', 'zorderz' ), 'quarter' => __( 'Quarter', 'zorderz' ), 'year' => __( 'Year', 'zorderz' ) );
		$sides = array( $c['basis'] => $c ) + ( is_array( $c['paid'] ) ? array( 'paid' => $c['paid'] ) : array() );
		$out   = array();
		foreach ( $q['by'] as $unit ) {
			$cols = array();
			foreach ( $sides as $verb => $side ) {
				foreach ( is_array( $side['parts'] ?? null ) ? $side['parts'] : array() as $p ) {
					if ( $unit === $p['unit'] && null !== $p['total'] ) {
						$cols[ $verb ][ $p['label'] ] = self::n( $p['total'] );
					}
				}
			}
			if ( ! $cols ) {
				$fit   = array_column( ZANA_Count_Parts::for_period( $q['period'], $q['by'] ), 'unit' );
				$out[] = in_array( $unit, $fit, true ) || ! $fit
					? ( $fit ? __( 'It could not be split up just now, so this is the count of the whole period and of no single part of it.', 'zorderz' ) : '' )
					/* translators: %d: how many months */
					: ( 'month' === $unit ? sprintf( __( 'That is too long a period to count by month: ask for %d months or less.', 'zorderz' ), ZANA_Count_Parts::MONTHS_ASKED ) : '' );
				continue;
			}
			$rows = array( '| ' . $heads[ $unit ] . ' | ' . implode( ' | ', array_map( function ( $v ) { return self::first_up( 'sold' === $v ? __( 'sold', 'zorderz' ) : __( 'paid', 'zorderz' ) ); }, array_keys( $cols ) ) ) . ' |', '|' . str_repeat( ' --- |', count( $cols ) + 1 ) );
			foreach ( array_keys( reset( $cols ) ) as $label ) {
				$rows[] = '| ' . $label . ' | ' . implode( ' | ', array_map( function ( $col ) use ( $label ) { return $col[ $label ] ?? ''; }, $cols ) ) . ' |';
			}
			$out[] = implode( "\n", $rows );
		}
		if ( is_array( $c['paid'] ) && ! empty( $c['paid']['undated']['total'] ) ) {
			/* translators: %s: how many pieces */
			$out[] = sprintf( __( 'Paid with no date on file: %s. They are in the paid total and in no part of it.', 'zorderz' ), self::n( $c['paid']['undated']['total'] ) );
		}
		if ( is_array( $c['paid'] ) && ! empty( $c['paid']['longer'] ) && is_array( $c['paid']['parts'] ?? null ) ) {
			$out[] = __( 'A month can show more paid here than its paycheck counted: over a longer period, invoices dated long before they were paid are found too.', 'zorderz' );
		}
		return array_values( array_filter( array_unique( $out ), 'strlen' ) );
	}

	/* ─────────────────────────── a question that asks more ─────────────────────────── */

	/** The chat's data seam: the count beside whatever else the question is given. */
	public static function data_context( $data, $message = '', $user_id = 0, $context = array() ) {
		$data = is_array( $data ) ? $data : array();
		try {
			$q = ZANA_Count_Words::read( (string) $message );
			if ( null === $q || ! self::may( (int) $user_id ) ) {
				return $data;
			}
			$said = array();
			foreach ( $q['periods'] as $p ) {   // two periods set side by side are two counts, each with its own dates
				$one = array( 'period' => $p ) + $q;
				$c   = self::count( $one, (int) $user_id );
				if ( null === $c ) {
					return $data;
				}
				$said[] = self::block( $one, $c );
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Analytics: the piece count failed (' . get_class( $e ) . ').' );
			return $data;
		}
		$data['text']    = trim( (string) ( $data['text'] ?? '' ) . "\n\n" . implode( "\n\n", $said ) );
		$data['records'] = true;
		self::$counted = true;
		return $data;
	}

	/** Does this turn's data hold a count already? (Then nothing else is asked how many: ZANA_Turn_Planner.) */
	public static function counted(): bool {
		return self::$counted;
	}

	/** Each month's own numbers for the model, or that there are none and the total is no month's. */
	private static function part_lines( array $c ): array {
		if ( ! array_key_exists( 'parts', $c ) ) {
			return array();
		}
		$sides = array( $c['basis'] => $c ) + ( is_array( $c['paid'] ) ? array( 'paid' => $c['paid'] ) : array() );
		$sides = array_filter( $sides, function ( $s ) { return is_array( $s['parts'] ?? null ); } );
		$note  = 'THE TOTAL ABOVE IS FOR THE WHOLE PERIOD, and is no single month\'s number. ';
		if ( ! $sides ) {
			return array( $note . 'The count for each month could not be made: when a month is asked about, say that its own count is not available just now. Never split the total and never give it as a month\'s.' );
		}
		$first = reset( $sides )['parts'];
		$items = max( 3, min( self::LINES, intdiv( 72, count( $first ) ) ) );
		$one   = function ( array $x ) use ( $items ): string {
			arsort( $x['counts'] );
			$some = array_filter( $x['counts'] );
			if ( 1 === count( $x['counts'] ) ) {
				return self::n( reset( $x['counts'] ) );
			}
			$bits = array();
			foreach ( array_slice( $some, 0, $items, true ) as $id => $n ) {
				$bits[] = self::name( (string) $id ) . ' ' . self::n( $n );
			}
			$more = count( $some ) > $items ? ', and others that are in its total' : '';
			return ( null !== $x['total'] ? self::n( $x['total'] ) . ' in all' : '' ) . ( $bits ? ( null !== $x['total'] ? ' (' : '' ) . implode( ', ', $bits ) . $more . ( null !== $x['total'] ? ')' : '' ) : '' );
		};
		$heads = array( 'month' => 'MONTH BY MONTH', 'quarter' => 'QUARTER BY QUARTER', 'year' => 'YEAR BY YEAR' );
		$out   = array();
		foreach ( $heads as $unit => $head ) {
			$rows = array();
			foreach ( $first as $i => $p ) {
				if ( $unit === $p['unit'] ) {
					$rows[] = '- ' . $p['label'] . ': ' . implode( ' | ', array_map( function ( $verb, $s ) use ( $i, $one ) { return $verb . ' ' . $one( $s['parts'][ $i ] ); }, array_keys( $sides ), $sides ) );
				}
			}
			if ( $rows ) {
				$out[] = $head . ' (the counting app\'s own number for each; quote it for that ' . $unit . ', and never give the total as one ' . $unit . '\'s):' . "\n" . implode( "\n", $rows );
			}
		}
		if ( 'same' === $c['paid'] ) {
			$out[] = 'By the date paid each of them is the same.';
		} elseif ( is_array( $c['paid'] ) && ! isset( $sides['paid'] ) ) {
			$out[] = 'The paid total is for the whole period: its count for each month could not be made, so say so when it is asked for.';
		}
		if ( is_array( $c['paid'] ) && ! empty( $c['paid']['undated'] ) ) {
			$out[] = 'Paid with no date on file, in the paid total and in no month: ' . $one( $c['paid']['undated'] ) . '.';
		}
		if ( is_array( $c['paid'] ) && ! empty( $c['paid']['longer'] ) ) {
			$out[] = 'A month\'s PAID number here can be higher than the count on the same month\'s paycheck: over a longer period, invoices dated long before they were paid are found too. Never give it as what a paycheck is worked out on.';
		}
		return $out;
	}

	/** The count as data for the model, with how to quote it. */
	public static function block( array $q, array $c ): string {
		$when = self::when( $q['period'] );
		$out  = array( '=== PIECE COUNT ' . $when . ' (exact; counted from the invoice lines by the business\'s counting app; the whole company: every customer, place and person) ===' );
		if ( ! empty( $c['failed'] ) ) {
			$out[] = 'The count could not be made just now. Say so plainly. Never give 0, an estimate or a number from other data in its place.';
			return implode( "\n", $out );
		}
		if ( ! empty( $c['stale'] ) ) {
			$out[] = ZANA_Copy_Age::model_line( $c['stale'] );
		}
		$out[] = self::lines( $c, $c['basis'], $when ) . "\n(" . self::by( $c['basis'] ) . ')';
		if ( $c['unread'] > 0 ) {
			$out[] = $c['unread'] . ' lines on those invoices match nothing in the catalog and are not counted: say they need review; never guess a number for them.';
		}
		if ( is_array( $c['paid'] ) ) {
			$out[] = self::lines( $c['paid'], 'paid', $when ) . "\n(" . self::by( 'paid' ) . ')';
			$out[] = 'Why the two differ: "sold" goes by the date on the invoice, "paid" by the date it was paid. Both are right.';
		} elseif ( 'same' === $c['paid'] ) {
			$out[] = 'The count by the date paid is the same.';
		} elseif ( 'paid' === $c['basis'] ) {
			$out[] = 'The count by invoice date was not available: call this one "paid", never "sold" or "invoiced".';
		} elseif ( ! empty( $c['paid_waits'] ) ) {
			$out[] = 'The count by the date paid waits until the billing system can be read again: say so if it matters here, and never call this count paid.';
		}
		$out = array_merge( $out, self::part_lines( $c ) );
		$first = 'paid' === $q['lead'] && is_array( $c['paid'] ) ? 'Give the paid count first (the question is about pay), then the sold one.'
			: ( 'paid' === $q['lead'] && null === $c['paid'] && 'sold' === $c['basis'] ? 'The question is about pay, and the count by the date paid was not available: say so, and never call the sold count paid.'
				: ( is_array( $c['paid'] ) ? 'Give the sold count first, then the paid one, with the reason.' : '' ) );
		$out[] = trim( 'HOW TO USE IT: quote these numbers exactly and say what each counts by. Quote the totals; never add counts up yourself, and never recount from other data. ' . $first
			. ' If the question is narrower (a place, a person, a customer), say this count is the whole company\'s. If a chart or a list shows another number, explain it by what each counts; never call this one wrong. '
			. 'Add no money figure unless that exact figure is in the data, and never add up amounts from lines. Do not ask for a chart of units for this count.' );
		return implode( "\n", $out );
	}
}
