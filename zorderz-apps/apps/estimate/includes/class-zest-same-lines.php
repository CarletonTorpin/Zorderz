<?php
/**
 * ZEST_Same_Lines - which line is which, in two copies of one estimate.
 *
 * This app's copy and the billing system's rarely have the same lines at the same places: the house has lines of its own there
 * (a closing line, how long the price holds), the office typed one between two others, somebody took one off here. What goes
 * with a line (its tax, the team's size and note) may only follow the line itself, so pairs() finds it by what it says, the
 * strictest first, as ZEST_Line_Taxes does, and uses each line once.
 *
 * The lines come in any shape the app has: { description, sub_description, quantity, unit_price }, the billing system's
 * { name, description, qty, unit_cost }, or the editor's { name, description, qty, rate }.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Same_Lines {

	/** What two lines are compared by, the strictest first. */
	const STEPS = array(
		array( 'name', 'words', 'price', 'qty' ),
		array( 'name', 'words', 'price' ),
		array( 'name', 'words' ),
		array( 'name', 'price', 'qty' ),
		array( 'name', 'price' ),
		array( 'name' ),
	);

	/** Is this a line as this app's rows have it? Else its name is in `name`. */
	private static function ours( array $l ): bool {
		return array_key_exists( 'sub_description', $l ) || ! array_key_exists( 'name', $l );
	}

	/** What a line is compared by: { name, words, price, qty }. "(Set 2)", which this app writes behind lines of one name, says nothing. */
	public static function facts( array $l ): array {
		$word = static function ( $v ): string {
			$v = is_scalar( $v ) ? html_entity_decode( (string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
			$v = trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $v, 'UTF-8' ) : strtolower( $v );
		};
		$ours  = self::ours( $l );
		$text  = $l[ $ours ? 'sub_description' : 'description' ] ?? '';
		$text  = is_scalar( $text ) ? (string) $text : '';
		$price = $l['unit_cost'] ?? ( $l['rate'] ?? ( $l['unit_price'] ?? 0 ) );
		$price = is_array( $price ) ? ( $price['amount'] ?? 0 ) : $price;
		$qty   = $l['qty'] ?? ( $l['quantity'] ?? 1 );
		return array(
			'name'  => $word( $l[ $ours ? 'description' : 'name' ] ?? '' ),
			'words' => $word( class_exists( 'ZEST_Sizes' ) ? ZEST_Sizes::without_sets( $text ) : $text ),
			'price' => number_format( is_numeric( $price ) ? (float) $price : 0.0, 4, '.', '' ),
			'qty'   => (string) round( is_numeric( $qty ) ? (float) $qty : 1.0, 4 ),
		);
	}

	/**
	 * [ place in $a => place in $b ]: the same lines. With the same names at the same places nothing came, went, or moved, so
	 * each is the one in its place. Else lines that read alike go in their order when there are as many on both sides. When
	 * there are not, nobody can tell which one went, and they stay without a partner, unless what they carry is the same. A line
	 * that is left at the end got another name when it is the only one left at its price, quantity, and words on both sides, or
	 * where it stands at the same place, among as many.
	 *
	 * @param callable|null $carries What a line of $b would hand over, as a text to compare; null: it is never the same.
	 */
	public static function pairs( array $a, array $b, ?callable $carries = null ): array {
		$a     = array_values( $a );
		$b     = array_values( $b );
		$is    = array( array_map( array( __CLASS__, 'facts' ), array_filter( $a, 'is_array' ) ), array_map( array( __CLASS__, 'facts' ), array_filter( $b, 'is_array' ) ) );
		$alike = static function ( array $at ) use ( $b, $carries ): bool {
			return null !== $carries && 1 === count( array_unique( array_map( static function ( $k ) use ( $b, $carries ) { return (string) $carries( $b[ $k ] ); }, $at ) ) );
		};
		$whole = static function ( array $all ): array {
			$all = array_map( static function ( $f ) { return implode( "\n", $f ); }, $all );
			sort( $all );
			return $all;
		};
		if ( array_column( $is[0], 'name' ) === array_column( $is[1], 'name' ) && array_keys( $is[0] ) === array_keys( $is[1] ) && $whole( $is[0] ) !== $whole( $is[1] ) ) {
			return array_combine( array_keys( $is[0] ), array_keys( $is[0] ) );   // (the very same lines may have changed places among those of one name)
		}
		$pair = array();
		$used = array();
		foreach ( self::STEPS as $by ) {
			$like = array();
			foreach ( array( array_diff_key( $is[0], $pair ), array_diff_key( $is[1], $used ) ) as $side => $all ) {
				foreach ( $all as $k => $f ) {
					if ( '' !== $f['name'] . ( array( 'name' ) === $by ? '' : $f['words'] ) ) {
						$like[ implode( "\n", array_intersect_key( $f, array_flip( $by ) ) ) ][ $side ][] = $k;
					}
				}
			}
			foreach ( $like as $g ) {
				$here  = $g[0] ?? array();
				$there = $g[1] ?? array();
				if ( ! $here || ! $there || ( count( $here ) !== count( $there ) && ! $alike( $there ) ) ) {
					continue;
				}
				foreach ( $here as $n => $k ) {
					if ( isset( $there[ $n ] ) ) {
						$pair[ $k ]           = $there[ $n ];
						$used[ $there[ $n ] ] = true;
					}
				}
			}
		}
		$only = static function ( array $left ): array {   // "words, price, and quantity" => the one line that has them; a line without a price says nothing by it
			$at = array();
			foreach ( $left as $k => $f ) {
				if ( 0.0 !== (float) $f['price'] ) {
					$at[ $f['words'] . "\n" . $f['price'] . "\n" . $f['qty'] ][] = $k;
				}
			}
			return array_map( 'current', array_filter( $at, static function ( $all ) { return 1 === count( $all ); } ) );
		};
		$here  = $only( array_diff_key( $is[0], $pair ) );
		$there = $only( array_diff_key( $is[1], $used ) );
		foreach ( array_intersect_key( $here, $there ) as $say => $k ) {
			$pair[ $k ]              = $there[ $say ];
			$used[ $there[ $say ] ] = true;
		}
		if ( count( $a ) === count( $b ) ) {
			foreach ( $is[0] as $k => $f ) {
				if ( ! isset( $pair[ $k ] ) && ! isset( $used[ $k ] ) && isset( $is[1][ $k ] ) ) {
					$pair[ $k ] = $k;
				}
			}
		}
		ksort( $pair );
		return $pair;
	}
}
