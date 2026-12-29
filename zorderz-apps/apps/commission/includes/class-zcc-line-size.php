<?php
/**
 * ZCC_Line_Size: the size an invoice line says, for an item whose cost goes by its size.
 *
 * Read out of the line's own words with the price book's reader ("24 x 14", "24\" x 14 1/2\"", "2' x 3'6\"", "600 mm x 350
 * mm", "60 x 35 cm", "14 H x 24 W"), always in inches, as the cost formulas want it. A line can speak of several sizes and says nowhere
 * which piece is which: then the largest one counts, so that a cost is never understated, and the answer says that there
 * were more. "3 x 12x24" is three pieces of 12 x 24.
 *
 * Another app may know the size better (a measurement it holds for the job): the filter `zcc_line_size`, asked first with
 * the line and its invoice, answers { w, h, source } in inches, or null for "not known".
 *
 * Nothing is guessed. In a business that measures in the metric system a size without a unit could be centimetres or
 * millimetres, so it is no size.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Line_Size {

	/** A formula that asks for a size names one of these. */
	const SIZE_WORDS = '/\b(?:width_in|height_in)\b/';

	/** Does this cost formula need a size? */
	public static function needed( string $formula ): bool {
		return 1 === preg_match( self::SIZE_WORDS, $formula );
	}

	/**
	 * The size a line says, or null.
	 *
	 * @param array $line A normalised line (ZCC_FreshBooks::normalize_invoice()), or a line kept in the ledger.
	 * @param array $inv  Its invoice, for whoever answers the filter.
	 * @return array{w:float,h:float,source:string,more:bool}|null  inches; source: where it was read; more: other sizes stood there too
	 */
	public static function of( array $line, array $inv = [] ): ?array {
		$known = apply_filters( 'zcc_line_size', null, $line, $inv );
		if ( is_array( $known ) && (float) ( $known['w'] ?? 0 ) > 0 && (float) ( $known['h'] ?? 0 ) > 0 ) {
			return [ 'w' => (float) $known['w'], 'h' => (float) $known['h'], 'source' => '' !== (string) ( $known['source'] ?? '' ) ? (string) $known['source'] : __( 'measured', 'zorderz' ), 'more' => false ];
		}
		$head = trim( (string) ( $line['desc_head'] ?? $line['item_name'] ?? '' ) );
		$sub  = trim( (string) ( $line['desc_sub'] ?? '' ) );
		$all  = self::in_text( '' !== $sub ? $head . "\n" . $sub : (string) ( $line['description'] ?? $head ) );
		if ( ! $all ) {
			return null;
		}
		usort( $all, static function ( $a, $b ) { return $b[0] * $b[1] <=> $a[0] * $a[1]; } );
		$areas = array_unique( array_map( static function ( $s ) { return (string) round( $s[0] * $s[1], 3 ); }, $all ) );
		return [ 'w' => $all[0][0], 'h' => $all[0][1], 'source' => __( 'the invoice line', 'zorderz' ), 'more' => count( $areas ) > 1 ];
	}

	/** Every size in a text, { width, height } in inches each, in the order they stand. */
	public static function in_text( string $text ): array {
		if ( ! class_exists( 'ZDZ_Price_Book' ) || ! preg_match( '/\d/', $text ) ) {
			return [];
		}
		$metric = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'metric' ) && ZDZ_Business_Profile::metric();
		$text   = str_replace( [ "\u{00D7}", "\u{2715}" ], 'x', $text );
		if ( class_exists( 'ZDZ_Business_Profile' ) && '1,5' === ZDZ_Business_Profile::typed_number( '1.5' ) ) {
			$text = (string) preg_replace( '/(?<![\d.,])(\d{1,4}),(\d{1,2})(?![\d.,])/', '$1.$2', $text );   // "60,5 x 35 cm"
		}
		// "60 x 35 cm": the unit after the second number is the first one's too.
		$text   = (string) preg_replace( '/(?<![\d.\/])(\d[\d.\/]*)\s*x\s*(\d[\d.\/]*)\s*(mm|cm)\b/iu', '$1$3x$2$3', $text );
		// "3 x 12x24": the first number counts pieces; the size is written without spaces, or with a unit.
		$text   = (string) preg_replace( '/(?<![\d.\/])\d{1,3}\s*x\s+(?=\d[\d.\/]*\s*(?:"|\'|mm|cm|in)?x\s*\d)/i', '', $text );
		$out    = [];
		foreach ( (array) preg_split( '/[\n;()&|]|,(?!\d{3}(?!\d))|\s(?:and|or|plus)\s/i', $text ) as $part ) {
			list( $w, $h ) = ZDZ_Price_Book::parse_wh( (string) $part );
			if ( ! $w || ! $h || ( $metric && ! preg_match( '/\d\s*(?:mm|cm|"|\'|\x{201D}|\x{2033}|in\b|inch|ft\b|feet|foot)/iu', (string) $part ) ) ) {
				continue;
			}
			$out[] = [ (float) $w, (float) $h ];
		}
		return $out;
	}

	/** "24 x 14 in", for a person. */
	public static function text( float $w, float $h ): string {
		$n = static function ( float $v ): string {
			$s = ZDZ_Price_Book::fmt_in( $v );
			return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $s ) : $s;
		};
		/* translators: 1: a width, 2: a height, in inches */
		return sprintf( __( '%1$s x %2$s in', 'zorderz' ), $n( $w ), $n( $h ) );
	}
}
