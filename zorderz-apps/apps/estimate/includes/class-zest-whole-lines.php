<?php
/**
 * ZEST_Whole_Lines - no line of an estimate is lost on its way, and none is made that says nothing.
 *
 * Somebody who works in the billing system can type a line with words and no name, or with a price alone. Both are lines of
 * the customer's paper, so a line is whatever has a name, words, or a price. Such a line keeps its place, its price, and its
 * words where they stood (in_place()), whatever else of the estimate is changed.
 *
 * A NEW line with a price and not one word is refused (wordless()): the customer would read a price for nothing. And a change
 * in which no line with a price has a name any more, for an estimate that has names, is not written (names_gone()): whatever
 * worked it out never had them.
 *
 * Lines come in the billing system's shape { name, description, unit_cost } or in the app's { description, sub_description,
 * unit_price }.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Whole_Lines {

	/** A line as [ name, words, price ], in either shape. */
	private static function read( array $l ): array {
		$s    = static function ( $v ): string { return is_scalar( $v ) ? trim( (string) $v ) : ''; };
		$its  = array_key_exists( 'name', $l );
		$cost = $l['unit_cost'] ?? ( $l['unit_price'] ?? ( $l['rate'] ?? 0 ) );
		$cost = is_array( $cost ) ? ( $cost['amount'] ?? 0 ) : $cost;
		return array( $s( $its ? $l['name'] : ( $l['description'] ?? '' ) ), $s( $its ? ( $l['description'] ?? '' ) : ( $l['sub_description'] ?? '' ) ), is_numeric( $cost ) ? (float) $cost : 0.0 );
	}

	/** Has it neither a name, nor words, nor a price? */
	public static function is_blank( array $l ): bool {
		list( $name, $words, $price ) = self::read( $l );
		return '' === $name . $words && 0.0 === $price;
	}

	/**
	 * What to say of the first of these lines that has a price and not one word, unless it stood like that already ($had); ''
	 * when there is none. $prices: does the person see prices?
	 */
	public static function wordless( array $lines, array $had = array(), bool $prices = true ): string {
		$bare = static function ( $l ): ?string {
			if ( ! is_array( $l ) ) {
				return null;
			}
			list( $name, $words, $price ) = self::read( $l );
			$note = is_scalar( $l['notes'] ?? null ) ? trim( (string) $l['notes'] ) : '';
			return 0.0 !== $price && '' === $name . $words . $note ? number_format( $price, 2, '.', '' ) : null;
		};
		$stood = array_filter( array_map( $bare, $had ), 'is_string' );
		foreach ( $lines as $l ) {
			$price = $bare( $l );
			if ( null === $price ) {
				continue;
			}
			$at = array_search( $price, $stood, true );
			if ( false !== $at ) {
				unset( $stood[ $at ] );
				continue;
			}
			/* translators: %s: an amount of money */
			return $prices ? sprintf( __( 'One of the lines has a price (%s) and no words. Write what it is, then try again.', 'zorderz' ), ZEST_Line_Edits::money( (float) $price ) )
				: __( 'One of the lines has no words. Write what it is, then try again.', 'zorderz' );
		}
		return '';
	}

	/** Has no line with a price a name any more, where the estimate's own ($had) have? */
	public static function names_gone( array $lines, array $had ): bool {
		$named = static function ( array $all ): ?bool {
			$priced = array_filter( array_map( static function ( $l ) { return is_array( $l ) ? self::read( $l ) : array( '', '', 0.0 ); }, $all ), static function ( $r ) { return 0.0 !== $r[2]; } );
			return $priced ? (bool) array_filter( array_column( $priced, 0 ), 'strlen' ) : null;
		};
		return false === $named( $lines ) && true === $named( $had );
	}

	public static function names_gone_words(): string {
		return __( 'None of the lines with a price has a name any more, so nothing was changed. Ask for the change again, or change the lines on the estimate itself.', 'zorderz' );
	}

	/**
	 * Lines in the billing system's shape, about to be written over $there. The app has one place for what a line is called, so
	 * the words of a line without a name come back as its name: they go where they stood.
	 */
	public static function in_place( array $lines, array $there ): array {
		$bare = array();
		foreach ( $there as $l ) {
			if ( is_array( $l ) ) {
				list( $name, $words ) = self::read( $l );
				if ( '' === $name && '' !== $words ) {
					$bare[] = $words;
				}
			}
		}
		foreach ( $bare ? $lines : array() as $k => $l ) {
			list( $name, $words ) = self::read( $l );
			$at                   = '' === $words ? array_search( $name, $bare, true ) : false;
			if ( false !== $at ) {
				$lines[ $k ]['description'] = $l['name'];
				$lines[ $k ]['name']        = '';
				unset( $bare[ $at ] );
			}
		}
		return $lines;
	}
}
