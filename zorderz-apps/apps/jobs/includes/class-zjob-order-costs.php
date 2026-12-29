<?php
/**
 * ZJOB_Order_Costs — what the supplier charges for an order, per line and in total, from the price book's own costs.
 *
 * Worked out from each row as it stands, so an edited size moves the cost with it. Nothing is stored. A business that gave
 * its price book no costs gets no line at all, and a row the book has no cost for says so instead of a guess.
 *
 *   a unit   is looked up like an estimate line: ZDZ_Price_Book::match_line() on the form's family. How the row reads as a
 *            line is the form's (cost { family, description, sub_description, dimensions }, each a sentence with {field} in
 *            it, a choice by its name); without it, the field that holds the name, the rest of the words, and the size
 *   a part   by its code (cost.part_field, else the field "code"): the item of that code, or the supplier's own code the
 *            price book's costs were given with. One code with several costs is said, never picked from
 *
 * WHO sees any of it: ZJOB_Project_Orders::sees_costs(). A cost is the supplier's, never a customer's price, and it leaves
 * the server for nobody else.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-order-fill.php';

class ZJOB_Order_Costs {

	/** The part of a form's settings that says how its rows are looked up, checked; null when it says nothing. PURE. */
	public static function clean( $c ): ?array {
		if ( ! is_array( $c ) ) {
			return null;
		}
		$out = array(
			'family'     => strtolower( (string) preg_replace( '/[^A-Za-z0-9_\-]/', '', is_scalar( $c['family'] ?? '' ) ? (string) ( $c['family'] ?? '' ) : '' ) ),
			'part_field' => strtolower( (string) preg_replace( '/[^A-Za-z0-9_]/', '', is_scalar( $c['part_field'] ?? '' ) ? (string) ( $c['part_field'] ?? '' ) : '' ) ),
		);
		foreach ( array( 'description', 'sub_description', 'dimensions' ) as $k ) {
			$out[ $k ] = ZJOB_Project_Orders::clean_text( is_scalar( $c[ $k ] ?? '' ) ? ( $c[ $k ] ?? '' ) : '', 160 );
		}
		return array_filter( $out, 'strlen' ) ? $out : null;
	}

	/** Has the price book any cost at all? */
	private static function has_costs(): bool {
		if ( ! class_exists( 'ZDZ_Price_Book' ) || ! defined( 'ZDZ_Price_Book::COSTS_OPT' ) || ! function_exists( 'get_option' ) ) {
			return false;
		}
		$c = get_option( ZDZ_Price_Book::COSTS_OPT, array() );
		return is_array( $c ) && ! empty( $c['items'] );
	}

	/**
	 * What an order costs, or null when there is nothing to say (no costs in the book, or none for any row of it).
	 *
	 * @return array{units:array,parts:array,total:float,missing:int,source:string}|null each row by its key:
	 *         { each: float|null, total: float|null, several: bool }
	 */
	public static function of( array $form, array $body ): ?array {
		if ( ! self::has_costs() ) {
			return null;
		}
		$out   = array( 'units' => array(), 'parts' => array(), 'total' => 0.0, 'missing' => 0, 'source' => (string) ZDZ_Price_Book::version() );
		$known = 0;
		foreach ( array( 'units', 'parts' ) as $list ) {
			foreach ( array_filter( (array) ( $body[ $list ] ?? array() ), 'is_array' ) as $r ) {
				$found = 'units' === $list ? self::unit_costs( $form, $r ) : self::part_costs( self::code( $form, $r ) );
				$each  = 1 === count( $found ) ? (float) $found[0] : null;
				$qty   = self::quantity( $form, $r );
				$out[ $list ][ (string) ( $r['k'] ?? '' ) ] = array( 'each' => $each, 'total' => null === $each ? null : round( $each * $qty, 2 ), 'several' => count( $found ) > 1 );
				if ( null === $each ) {
					$out['missing']++;
				} else {
					$known++;
					$out['total'] += $each * $qty;
				}
			}
		}
		$out['total'] = round( $out['total'], 2 );
		return $known ? $out : null;
	}

	/** How many of a row: the field its quantity is from; one when it does not say. PURE. */
	private static function quantity( array $form, array $r ): float {
		foreach ( array_merge( (array) $form['unit_fields'], (array) $form['part_fields'] ) as $fd ) {
			if ( ( 'quantity' === ZJOB_Order_Fill::from( $fd ) || 'qty' === $fd['k'] ) && is_numeric( $r[ $fd['k'] ] ?? null ) && $r[ $fd['k'] ] > 0 ) {
				return (float) $r[ $fd['k'] ];
			}
		}
		return 1.0;
	}

	private static function code( array $form, array $r ): string {
		return trim( (string) ( $r[ (string) ( $form['cost']['part_field'] ?? 'code' ) ] ?? '' ) );
	}

	/** A row as an estimate line, for the price book to read. */
	public static function as_line( array $form, array $r ): array {
		$say  = array();
		$pos  = array( 'name' => '', 'width' => '', 'height' => '', 'size' => '' );
		$rest = array();
		foreach ( (array) $form['unit_fields'] as $fd ) {
			$v                          = ZJOB_Project_Orders::shown( $fd, (string) ( $r[ $fd['k'] ] ?? '' ) );
			$say[ '{' . $fd['k'] . '}' ] = $v;
			$from                       = ZJOB_Order_Fill::from( $fd );
			if ( isset( $pos[ $from ] ) && '' === $pos[ $from ] ) {
				$pos[ $from ] = $v;
			} elseif ( in_array( $from, array( 'detail', 'words' ), true ) || 'choice' === $fd['type'] ) {
				$rest[] = $v;
			}
		}
		$c    = (array) ( $form['cost'] ?? array() );
		$read = static function ( string $k, string $else ) use ( $c, $say ): string {
			return '' !== (string) ( $c[ $k ] ?? '' ) ? trim( strtr( $c[ $k ], $say ) ) : $else;
		};
		$unit = ZJOB_Order_Fill::unit( $form );
		$mark = 'in' === $unit ? '"' : $unit;
		$size = '' !== $pos['width'] && '' !== $pos['height'] ? $pos['width'] . $mark . ' x ' . $pos['height'] . $mark : $pos['size'];
		return array(
			'description'     => ZJOB_Order_Fill::without( $read( 'description', $pos['name'] ), (array) ( $form['pair']['words'] ?? array() ) ), // a pair is two rows here already
			'sub_description' => $read( 'sub_description', trim( implode( ' ', array_filter( $rest, 'strlen' ) ) ) ),
			'dimensions'      => $read( 'dimensions', $size ),
			'quantity'        => 1,
		);
	}

	/** The cost of one unit of a row: one figure, or none. @return float[] */
	private static function unit_costs( array $form, array $r ): array {
		$line     = self::as_line( $form, $r );
		$family   = (string) ( $form['cost']['family'] ?? '' );
		$family   = '' !== $family ? $family : (string) ( $form['family'] ?? '' );
		$families = '' !== $family ? array( $family ) : array_keys( (array) ( ZDZ_Price_Book::published()['families'] ?? array() ) );
		foreach ( '' === $line['description'] ? array() : $families as $f ) {
			$m = ZDZ_Price_Book::match_line( (string) $f, $line );
			if ( ! empty( $m['matched'] ) && ! empty( $m['sku'] ) ) {
				$c = ZDZ_Price_Book::cost( (string) $m['sku'] );
				if ( null === $c ) {
					return array();
				}
				return array( ! empty( $m['double'] ) ? 2 * $c : $c ); // a line that is two units side by side costs two
			}
		}
		return array();
	}

	/** The different costs the price book has for a supplier's code. @return float[] */
	private static function part_costs( string $code ): array {
		if ( '' === $code ) {
			return array();
		}
		$own = ZDZ_Price_Book::cost( $code );
		if ( null !== $own ) {
			return array( $own );
		}
		$out = array();
		foreach ( (array) ( get_option( ZDZ_Price_Book::COSTS_OPT, array() )['items'] ?? array() ) as $sku => $c ) {
			$theirs = is_array( $c ) && is_array( $c['source'] ?? null ) ? trim( (string) ( $c['source']['item_code'] ?? '' ) ) : '';
			if ( $theirs === $code && null !== ZDZ_Price_Book::cost( (string) $sku ) ) {
				$v                 = round( (float) ZDZ_Price_Book::cost( (string) $sku ), 2 );
				$out[ (string) $v ] = $v;
			}
		}
		return array_values( $out );
	}
}
