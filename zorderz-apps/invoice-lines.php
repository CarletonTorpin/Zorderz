<?php
/**
 * ZDZ_Invoice_Lines: adding one line to an invoice in FreshBooks without losing another.
 *
 * FreshBooks has no way to add a line. A write takes the lines it is sent as the invoice's whole list: a line that is not
 * sent back is deleted, and a field that is not sent back is emptied. So an app that adds a line (Invoices a pay link,
 * Receipts a receipt's link) reads the invoice first, sends every line back as it was with its own id (to_send()), and
 * compares what was saved with what was there (changed()). This class holds those rules once, for both. It asks nothing
 * and writes nothing.
 *
 * @package Zorderz\Apps
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Invoice_Lines {

	/** What of a line goes back as it was read. */
	const FIELDS = array( 'lineid', 'type', 'name', 'description', 'qty', 'unit_cost', 'taxName1', 'taxAmount1', 'taxName2', 'taxAmount2' );

	/** ...and these where they hold something. */
	const FILLED = array( 'taxNumber1', 'taxNumber2', 'expenseid', 'compounded_tax' );

	/** A line with one of these belongs to a project, to hours somebody wrote down, or to a retainer. A write cannot give that back. */
	const TIED = array( 'retainer_id', 'retainer_period_id', 'modern_time_entries', 'modern_project_id', 'projectid' );

	/** Is this an invoice with its lines? A total without a line is no answer: written back, it would empty the invoice. */
	public static function whole( $doc ): bool {
		if ( ! is_array( $doc ) || ! is_array( $doc['lines'] ?? null ) ) {
			return false;
		}
		foreach ( $doc['lines'] as $l ) {
			if ( ! is_array( $l ) ) {
				return false;
			}
		}
		return $doc['lines'] || abs( (float) self::total( $doc ) ) < 0.005;
	}

	/** An invoice's total; null when it says none. */
	public static function total( array $doc ): ?float {
		$v = is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['amount'] ?? null ) : ( $doc['amount'] ?? null );
		return is_numeric( $v ) ? (float) $v : null;
	}

	/** The currency an invoice is in, as three capital letters; '' when it says none. */
	public static function currency( array $doc ): string {
		$first = is_array( $doc['lines'][0] ?? null ) ? $doc['lines'][0] : array();
		foreach ( array( $doc['currency_code'] ?? '', is_array( $doc['amount'] ?? null ) ? ( $doc['amount']['code'] ?? '' ) : '', $first['unit_cost']['code'] ?? '' ) as $c ) {
			if ( is_string( $c ) && 1 === preg_match( '/\A[A-Za-z]{3}\z/', trim( $c ) ) ) {
				return strtoupper( trim( $c ) );
			}
		}
		return '';
	}

	/** An invoice's date, 'Y-m-d'; '' when it says none. A write without it can move the invoice to today, so it goes along. */
	public static function date( array $doc ): string {
		$d = is_string( $doc['create_date'] ?? null ) ? $doc['create_date'] : '';
		return 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $d ) ? $d : '';
	}

	/** Is one of these lines tied to something a write cannot give back? Then the invoice is left alone. */
	public static function tied( array $lines ): bool {
		foreach ( $lines as $l ) {
			foreach ( self::TIED as $k ) {
				if ( self::filled( $l[ $k ] ?? null ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** A line as it goes back. */
	public static function to_send( array $line ): array {
		$out = array();
		foreach ( self::FIELDS as $k ) {
			if ( isset( $line[ $k ] ) ) {
				$out[ $k ] = $line[ $k ];
			}
		}
		foreach ( self::FILLED as $k ) {
			if ( self::filled( $line[ $k ] ?? null ) ) {
				$out[ $k ] = $line[ $k ];
			}
		}
		return $out;
	}

	/**
	 * What of an invoice is not as it was. The writer's own line is left out of it.
	 *
	 * @param array    $was  The invoice before the write.
	 * @param array    $now  The invoice after it.
	 * @param callable $ours Is this line the writer's own? ( array $line ): bool
	 * @return array [] when all is well; else some of 'lines' => [ before, now ], 'total' => [ before, now ] (both, when one
	 *   of the two differs), 'line' => the name of the first line that is not as it was, 'date' => [ before, now ]
	 */
	public static function changed( array $was, array $now, callable $ours ): array {
		$before = self::theirs( $was, $ours );
		$left   = array_map( array( __CLASS__, 'print_of' ), self::theirs( $now, $ours ) );
		$n      = count( $left );
		$lost   = array();
		foreach ( $before as $l ) {
			$at = array_search( self::print_of( $l ), $left, true );
			if ( false === $at ) {
				$lost[] = $l;
			} else {
				unset( $left[ $at ] );
			}
		}
		$out = array();
		if ( count( $before ) !== $n || abs( (float) self::total( $was ) - (float) self::total( $now ) ) >= 0.005 ) {
			$out['lines'] = array( count( $before ), $n );
			$out['total'] = array( (float) self::total( $was ), (float) self::total( $now ) );
		} elseif ( $lost ) {
			$name        = trim( (string) ( $lost[0]['name'] ?? '' ) );
			$out['line'] = '' !== $name ? $name : mb_substr( trim( (string) ( $lost[0]['description'] ?? '' ) ), 0, 60 );
		}
		if ( '' !== self::date( $was ) && self::date( $was ) !== self::date( $now ) ) {
			$out['date'] = array( self::date( $was ), self::date( $now ) );
		}
		return $out;
	}

	/** An invoice's lines without the writer's own. */
	public static function theirs( array $doc, callable $ours ): array {
		return array_values( array_filter( (array) ( $doc['lines'] ?? array() ), static function ( $l ) use ( $ours ) {
			return is_array( $l ) && ! $ours( $l );
		} ) );
	}

	/** A line for comparing: "4" and "4.00" are one quantity, and FreshBooks may give a line another id. */
	private static function print_of( array $l ): string {
		$p = array();
		foreach ( array( 'name', 'description', 'taxName1', 'taxName2' ) as $k ) {
			$p[] = trim( (string) preg_replace( '/\s+/', ' ', (string) ( $l[ $k ] ?? '' ) ) );
		}
		foreach ( array( $l['qty'] ?? 0, $l['unit_cost']['amount'] ?? 0, $l['taxAmount1'] ?? 0, $l['taxAmount2'] ?? 0 ) as $v ) {
			$p[] = number_format( (float) $v, 4, '.', '' );
		}
		foreach ( self::FILLED as $k ) {
			$p[] = self::filled( $l[ $k ] ?? null ) ? (string) wp_json_encode( $l[ $k ] ) : '';
		}
		return implode( '|', $p );
	}

	private static function filled( $v ): bool {
		return ! in_array( $v, array( null, '', 0, '0', false, array() ), true );
	}
}
