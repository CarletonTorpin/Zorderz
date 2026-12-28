<?php
/**
 * ZJOB_Order_Fill — a material order filled in from the estimate, by what the order form says about itself.
 *
 *   the estimate's lines --place()--> on this form, or left out with the reason --row()--> the form's own fields
 *
 * NOTHING HERE KNOWS A PRODUCT, A MAKER OR A COLOR. A form is the business's data (ZJOB_Project_Orders::forms()), and
 * these of its settings say how it is filled:
 *
 *   prefill    false: never from the estimate, a person writes its lines
 *   max_units  how many lines one copy of the form holds (max_parts: the same for parts); past it, a second order
 *   max_notes  how long its notes may be, 600 where it does not say; 0: the form has no place for any
 *   takes      which lines are this form's, beside its price-book family (`family`) and `all_lines`:
 *                words    a line has to say one of these to be a product of the form
 *                named    the maker's own words: a line that says one is this form's
 *                which    the words that tell this product from the maker's others: a line without one is checked
 *                others   other makers' words: a line that says one is not this form's
 *                not      [ { words, why, unnamed } ]: other work, kept off the form with that reason; with `unnamed`,
 *                         only where the line does not name the maker ("desk" says where, once the maker is named)
 *                unnamed  what to do with a product line that names no maker: 'check' (take it, to be checked) or 'leave'
 *   pair       { words, except, field, values: [ first, second ] }: a line that says one of the words is two units, each half
 *              as wide (a banner printed in two halves), unless it only says one of `except` ("double check"). It becomes
 *              two rows, each half the width, with `field` set to the first and the second value
 *   sizes      { unit: in | cm | mm, as: decimal | fraction, nearest: 16, turn_below: 0, stock: [ { k, w, h } ] }: how the
 *              supplier writes a size; up to turn_below high, a size wider than high is turned; the sizes held in stock
 *
 * and each unit field says where its value comes from:
 *
 *   from       name | detail | quantity | size | width | height | stock_size | words | side | customer_last_name |
 *              project_code | none. Without one, the keys item, qty and size are the name, the quantity and the size
 *   words      { value: [ words ] } for `words` and `side`: the value whose words the line says. Exactly one, or it stays blank
 *   not_beside words whose neighbours are not read ("shade": the black of "black shade" is the shade's)
 *   side_of    for `side`, of what Estimates keeps for the team (ZEST_Side_Notes): 'part', the side of the thing itself (a tap),
 *              or 'opposite', the side of what is across from it (its drain)
 *
 * IT NEVER GUESSES. A value is written only when the estimate says it; everything else is blank for a person. Every value
 * is marked with where it is from: 'estimate' (copied), 'derived' (worked out: half a pair's width, a stock size) or 'text'
 * (read from the line's words), until somebody changes it.
 *
 * Everything but lines_for() is pure: no database, no network, no amount.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Order_Fill {

	const FROM = array( 'name', 'detail', 'quantity', 'size', 'width', 'height', 'stock_size', 'words', 'side', 'customer_last_name', 'project_code', 'none' );

	/** Where the three usual fields come from when the form does not say. */
	const USUAL = array( 'item' => 'name', 'qty' => 'quantity', 'size' => 'size' );

	const SRC = array( 'estimate', 'derived', 'text' );

	const MAX_WORDS = 60;

	const MAX_NOTES = 600;

	/* =====================================================================================================================
	 * THE SETTINGS OF A FORM, CHECKED
	 * ===================================================================================================================== */

	/** Words or short phrases, lower case, the longest first; anything that is not one is left out. Never a pattern. PURE. */
	public static function words( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : ( is_scalar( $v ) ? explode( ',', (string) $v ) : array() ) as $w ) {
			$w = is_scalar( $w ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) ) : '';
			$w = function_exists( 'mb_strtolower' ) ? mb_strtolower( $w, 'UTF-8' ) : strtolower( $w );
			if ( '' !== $w && 1 === preg_match( '/[\p{L}\p{N}]/u', $w ) && strlen( $w ) <= 60 ) {
				$out[ $w ] = strlen( $w );
			}
		}
		arsort( $out );
		return array_map( 'strval', array_slice( array_keys( $out ), 0, self::MAX_WORDS ) );
	}

	/** One line of plain text, at most $max characters. */
	private static function line( $v, int $max ): string {
		return class_exists( 'ZJOB_Project_Orders' ) ? ZJOB_Project_Orders::clean_text( is_scalar( $v ) ? $v : '', $max ) : substr( trim( (string) ( is_scalar( $v ) ? $v : '' ) ), 0, $max );
	}

	/** The part of a form's settings this class reads, checked; a part that is not there, or says nothing, is left out. PURE. */
	public static function clean_form_part( array $f ): array {
		$out = array( 'prefill' => ! array_key_exists( 'prefill', $f ) || ! empty( $f['prefill'] ) );
		foreach ( array( 'max_units', 'max_parts' ) as $k ) {
			$out[ $k ] = max( 0, min( ZJOB_Project_Orders::MOST_ROWS, (int) ( is_scalar( $f[ $k ] ?? 0 ) ? ( $f[ $k ] ?? 0 ) : 0 ) ) );
		}
		$out['max_notes'] = is_numeric( $f['max_notes'] ?? null ) ? max( 0, min( self::MAX_NOTES, (int) $f['max_notes'] ) ) : self::MAX_NOTES;
		$t           = is_array( $f['takes'] ?? null ) ? $f['takes'] : array();
		$out['takes'] = array();
		foreach ( array( 'words', 'named', 'which', 'others' ) as $k ) {
			$w = self::words( $t[ $k ] ?? array() );
			if ( $w ) {
				$out['takes'][ $k ] = $w;
			}
		}
		foreach ( is_array( $t['not'] ?? null ) ? array_slice( $t['not'], 0, 20 ) : array() as $n ) {
			$w = is_array( $n ) ? self::words( $n['words'] ?? array() ) : array();
			if ( $w ) {
				$out['takes']['not'][] = array( 'words' => $w, 'why' => self::line( $n['why'] ?? '', 140 ) ) + ( ! empty( $n['unnamed'] ) ? array( 'unnamed' => true ) : array() );
			}
		}
		if ( $out['takes'] ) {
			$out['takes']['unnamed'] = 'leave' === ( $t['unnamed'] ?? '' ) ? 'leave' : 'check';
		}
		$p    = is_array( $f['pair'] ?? null ) ? $f['pair'] : array();
		$pw   = self::words( $p['words'] ?? array() );
		$vals = array_values( array_map( 'strval', array_filter( (array) ( $p['values'] ?? array() ), 'is_scalar' ) ) );
		if ( $pw ) {
			$out['pair'] = array(
				'words'  => $pw,
				'except' => self::words( $p['except'] ?? array() ),
				'field'  => 2 === count( $vals ) ? strtolower( (string) preg_replace( '/[^A-Za-z0-9_]/', '', is_scalar( $p['field'] ?? '' ) ? (string) ( $p['field'] ?? '' ) : '' ) ) : '',
				'values' => 2 === count( $vals ) ? $vals : array(),
			);
		}
		$s = is_array( $f['sizes'] ?? null ) ? $f['sizes'] : array();
		if ( $s ) {
			$near = (int) ( is_scalar( $s['nearest'] ?? 16 ) ? ( $s['nearest'] ?? 16 ) : 16 );
			$row  = array(
				'unit'       => in_array( $s['unit'] ?? '', array( 'in', 'cm', 'mm' ), true ) ? $s['unit'] : '',
				'as'         => 'fraction' === ( $s['as'] ?? '' ) ? 'fraction' : 'decimal',
				'nearest'    => in_array( $near, array( 2, 4, 8, 16, 32 ), true ) ? $near : 16,
				'turn_below' => max( 0.0, min( 100000.0, (float) ( is_numeric( $s['turn_below'] ?? null ) ? $s['turn_below'] : 0 ) ) ),
				'stock'      => array(),
			);
			foreach ( is_array( $s['stock'] ?? null ) ? array_slice( $s['stock'], 0, 200 ) : array() as $x ) {
				$w = is_array( $x ) && is_numeric( $x['w'] ?? null ) ? (float) $x['w'] : 0.0;
				$h = is_array( $x ) && is_numeric( $x['h'] ?? null ) ? (float) $x['h'] : 0.0;
				$k = is_array( $x ) ? self::line( $x['k'] ?? '', 60 ) : '';
				if ( '' !== $k && $w > 0 && $h > 0 ) {
					$row['stock'][] = array( 'k' => $k, 'w' => $w, 'h' => $h );
				}
			}
			$out['sizes'] = $row;
		}
		return $out;
	}

	/** What a unit field says of where its value is from, checked. PURE. */
	public static function clean_field_part( array $fd ): array {
		$out  = array();
		$from = is_scalar( $fd['from'] ?? null ) ? (string) $fd['from'] : '';
		if ( in_array( $from, self::FROM, true ) ) {
			$out['from'] = $from;
		}
		foreach ( is_array( $fd['words'] ?? null ) ? array_slice( $fd['words'], 0, 80, true ) : array() as $value => $list ) {
			$w = self::words( $list );
			if ( $w && '' !== (string) $value ) {
				$out['words'][ (string) $value ] = $w;
			}
		}
		$near = self::words( $fd['not_beside'] ?? array() );
		if ( $near ) {
			$out['not_beside'] = $near;
		}
		if ( 'opposite' === ( $fd['side_of'] ?? '' ) ) {
			$out['side_of'] = 'opposite';
		}
		return $out;
	}

	/** Where a field's value is from: its own setting, else the usual one for its key; '' for nowhere. PURE. */
	public static function from( array $fd ): string {
		$from = (string) ( $fd['from'] ?? ( self::USUAL[ (string) ( $fd['k'] ?? '' ) ] ?? '' ) );
		return 'none' === $from ? '' : $from;
	}

	/* =====================================================================================================================
	 * READING WORDS AND SIZES
	 * ===================================================================================================================== */

	/** Does the text say one of these words, as whole words, in any case? "snap lock" is also found as "snap-lock". PURE. */
	public static function says( string $text, array $words ): bool {
		return '' !== self::pattern( $words ) && 1 === preg_match( '/' . self::pattern( $words ) . '/iu', $text );
	}

	/** Which of these words the text says, each once, in the order they are said. PURE. */
	public static function said( string $text, array $words ): array {
		if ( '' === self::pattern( $words ) || ! preg_match_all( '/' . self::pattern( $words ) . '/iu', $text, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( $m[0] as $w ) {
			$out[ mb_strtolower( (string) preg_replace( '/[\s-]+/u', ' ', $w ), 'UTF-8' ) ] = $w;
		}
		return array_values( $out );
	}

	private static function pattern( array $words ): string {
		$alt = array();
		foreach ( $words as $w ) {
			$w = trim( (string) $w );
			if ( '' !== $w ) {
				$alt[] = implode( '[\s\-]+', array_map( static function ( $x ) {
					return preg_quote( $x, '/' );
				}, (array) preg_split( '/[\s\-]+/u', $w, -1, PREG_SPLIT_NO_EMPTY ) ) );
			}
		}
		return $alt ? '(?<![\p{L}\p{N}])(?:' . implode( '|', $alt ) . ')(?![\p{L}\p{N}])' : '';
	}

	/** The one value whose words the text says; '' when it says none, or more than one. PURE. */
	public static function one_value( string $text, array $words ): string {
		$hit = array();
		foreach ( $words as $value => $list ) {
			if ( self::says( $text, (array) $list ) ) {
				$hit[] = (string) $value;
			}
		}
		return 1 === count( $hit ) ? $hit[0] : '';
	}

	/** The text without the up to two words that stand before any of these ("the black glass globe": "glass" takes "the black"). PURE. */
	public static function without_beside( string $text, array $words ): string {
		$p = self::pattern( $words );
		return '' === $p ? $text : (string) preg_replace( '/(?:[\p{L}\p{N}\/\-]+\s+){0,2}' . $p . '/iu', ' ', $text );
	}

	/** The text without these words. PURE. */
	public static function without( string $text, array $words ): string {
		$p = self::pattern( $words );
		return '' === $p ? $text : trim( (string) preg_replace( array( '/' . $p . '/iu', '/\s{2,}/u' ), ' ', $text ) );
	}

	/** Does the business measure in centimetres? */
	private static function metric(): bool {
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'metric' ) && ZDZ_Business_Profile::metric();
	}

	/** The unit a form's sizes are written in: its own, else the business's. */
	public static function unit( array $form ): string {
		$u = (string) ( $form['sizes']['unit'] ?? '' );
		return '' !== $u ? $u : ( self::metric() ? 'mm' : 'in' );
	}

	/**
	 * A size in words as [ width, height ] in this unit, or [ null, null ]. A size that names its unit is turned into the one
	 * asked for; one that names none is read as it was written, in the unit the business writes.
	 */
	public static function measure( string $s, string $unit ): array {
		if ( '' === trim( $s ) || ! class_exists( 'ZDZ_Price_Book' ) ) {
			return array( null, null );
		}
		list( $w, $h ) = ZDZ_Price_Book::parse_wh( $s );
		if ( null === $w || null === $h ) {
			return array( null, null );
		}
		$named = 1 === preg_match( '/\d\s*(?:mm|cm|in\b|inch|ft\b|feet|foot|["\'\x{2019}\x{201D}\x{2032}\x{2033}])/iu', $s );
		if ( ! $named && self::metric() ) {
			return array( (float) $w, (float) $h );
		}
		$per    = 'mm' === $unit ? 25.4 : ( 'cm' === $unit ? 2.54 : 1.0 );
		$places = 'mm' === $unit ? 0 : ( 'cm' === $unit ? 1 : 3 );
		return array( round( $w * $per, $places ), round( $h * $per, $places ) );
	}

	/** A length as the supplier writes it: "80.5", or "80 1/2" to the nearest part of an inch. PURE. */
	public static function written( ?float $v, array $sizes, string $unit ): string {
		if ( null === $v || $v <= 0 ) {
			return '';
		}
		if ( 'in' === $unit && 'fraction' === ( $sizes['as'] ?? '' ) ) {
			$den   = max( 2, (int) ( $sizes['nearest'] ?? 16 ) );
			$parts = (int) round( $v * $den );
			$whole = intdiv( $parts, $den );
			$rest  = $parts % $den;
			if ( 0 === $rest ) {
				return (string) $whole;
			}
			while ( 0 === $rest % 2 ) {
				$rest = intdiv( $rest, 2 );
				$den  = intdiv( $den, 2 );
			}
			return ( $whole > 0 ? $whole . ' ' : '' ) . $rest . '/' . $den;
		}
		return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
	}

	/** The smallest size held in stock that covers this one (height first, then width); '' when none does. PURE. */
	public static function stock_size( array $sizes, ?float $w, ?float $h ): string {
		$best = null;
		foreach ( null === $w || null === $h ? array() : (array) ( $sizes['stock'] ?? array() ) as $s ) {
			if ( (float) $s['h'] + 1e-6 < $h || (float) $s['w'] + 1e-6 < $w ) {
				continue;
			}
			$at = array( (float) $s['h'], (float) $s['w'] );
			if ( null === $best || $at < $best[0] ) {
				$best = array( $at, (string) $s['k'] );
			}
		}
		return $best ? $best[1] : '';
	}

	/* =====================================================================================================================
	 * THE ESTIMATE'S LINES
	 * ===================================================================================================================== */

	/**
	 * An estimate's saved items as the lines an order reads: { desc, sub, qty, size, side, opposite, sig, skip }. `skip` says
	 * that a line is nothing to order (a note, a deduction). Never an amount. PURE.
	 */
	public static function lines_from( $items ): array {
		$items = is_string( $items ) ? json_decode( $items, true ) : $items;
		$out   = array();
		foreach ( is_array( $items ) ? $items : array() as $li ) {
			if ( ! is_array( $li ) ) {
				continue;
			}
			$own   = array_key_exists( 'sub_description', $li ) || ! isset( $li['name'] ); // the billing system's lines have a name of their own
			$desc  = $own ? ( $li['description'] ?? '' ) : $li['name'];
			$sub   = $own ? ( $li['sub_description'] ?? ( $li['sub'] ?? '' ) ) : ( $li['description'] ?? '' );
			$desc  = is_scalar( $desc ) ? trim( (string) $desc ) : '';
			$sub   = is_scalar( $sub ) ? trim( (string) $sub ) : '';
			$price = $li['unit_price'] ?? ( $li['rate'] ?? 0 );
			$price = is_numeric( $price ) ? (float) $price : 0.0;
			$side  = array( '', '' );
			foreach ( is_array( $li['side']['notes'] ?? null ) ? $li['side']['notes'] : array() as $n ) {
				if ( is_array( $n ) && empty( $n['conflict'] ) ) { // two sides that do not agree say nothing
					$side = array( (string) ( $n['side'] ?? '' ), (string) ( $n['opposite'] ?? '' ) );
					break;
				}
			}
			$row = array(
				'desc'     => $desc,
				'sub'      => $sub,
				'qty'      => $li['quantity'] ?? ( $li['qty'] ?? '' ),
				'size'     => self::line( $li['dimensions'] ?? ( $li['dims'] ?? ( $li['size'] ?? '' ) ), 60 ),
				'side'     => in_array( $side[0], array( 'left', 'right' ), true ) ? $side[0] : '',
				'opposite' => in_array( $side[1], array( 'left', 'right' ), true ) ? $side[1] : '',
				'skip'     => '' === $desc || $price < 0 || ! empty( $li['is_metadata'] ) || ! empty( $li['is_discount'] )
					|| ( class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'is_metadata_line' ) && ZDZ_Doc_Conventions::is_metadata_line( $desc, $price ) ),
			);
			$row['sig'] = self::sig( $row );
			$out[]      = $row;
		}
		return $out;
	}

	/** What tells one line from another: its words and its size. PURE. */
	public static function sig( array $line ): string {
		return substr( md5( mb_strtolower( trim( (string) ( $line['desc'] ?? '' ) ) . '|' . trim( (string) ( $line['sub'] ?? '' ) ) . '|' . trim( (string) ( $line['size'] ?? '' ) ), 'UTF-8' ) ), 0, 10 );
	}

	/** Which of the lines a row was made from; -1 when that line is not in the estimate any more. PURE. */
	public static function line_of( array $row, array $lines ): int {
		$sig = (string) ( $row['sig'] ?? '' );
		$at  = isset( $row['line'] ) && is_numeric( $row['line'] ) ? (int) $row['line'] : -1;
		if ( '' === $sig ) {
			return -1;
		}
		if ( isset( $lines[ $at ] ) && $lines[ $at ]['sig'] === $sig ) {
			return $at;
		}
		$same = array_keys( array_column( $lines, 'sig' ), $sig, true );
		return 1 === count( $same ) ? (int) $same[0] : -1;
	}

	/**
	 * The lines of a Project's estimate; where it has none of our own, those the billing system's copy has (names, sizes and
	 * quantities).
	 */
	public static function lines_for( array $project ): array {
		$pid = (string) ( $project['id'] ?? '' );
		$out = class_exists( 'ZJOB_Project_Orders' ) ? ZJOB_Project_Orders::estimate_lines( $pid ) : array();
		if ( ! $out && class_exists( 'ZJOB_Part_Sold' ) && method_exists( 'ZJOB_Part_Sold', 'lines' ) ) {
			foreach ( (array) ZJOB_Part_Sold::lines( $project, 0 ) as $l ) {
				$l     = (array) $l;
				$out[] = array( 'description' => (string) ( $l['name'] ?? '' ), 'sub_description' => (string) ( $l['detail'] ?? '' ), 'quantity' => $l['qty'] ?? '', 'dimensions' => (string) ( $l['size'] ?? '' ) );
			}
			$out = self::lines_from( $out );
		}
		return $out;
	}

	/* =====================================================================================================================
	 * WHOSE LINE IS IT?
	 * ===================================================================================================================== */

	/** Is the line surely this form's: its price-book family, or a product of the form that names its maker? PURE. */
	private static function claims( array $form, array $line ): bool {
		$t   = (array) ( $form['takes'] ?? array() );
		$own = $line['desc'] . ' ' . $line['sub'];
		if ( null !== self::other_work( $t, $own ) ) {
			return false;
		}
		if ( self::says( $own, (array) ( $t['others'] ?? array() ) ) ) {
			return false;
		}
		if ( self::in_family( $form, $line ) ) {
			return true;
		}
		return ! empty( $t['named'] ) && self::says( $own, $t['named'] ) && ( empty( $t['words'] ) || self::says( $own, $t['words'] ) );
	}

	/** Why a line is other work than the form is for ('' when the form gives no reason); null when it is not. */
	private static function other_work( array $takes, string $own ): ?string {
		$named = self::says( $own, (array) ( $takes['named'] ?? array() ) );
		foreach ( (array) ( $takes['not'] ?? array() ) as $n ) {
			if ( ! ( $named && ! empty( $n['unnamed'] ) ) && self::says( $own, $n['words'] ) ) {
				return $n['why'];
			}
		}
		return null;
	}

	private static function in_family( array $form, array $line ): bool {
		return '' !== (string) ( $form['family'] ?? '' ) && class_exists( 'ZDZ_Price_Book' ) && ZDZ_Price_Book::is_family_line( $form['family'], $line['desc'], $line['sub'] );
	}

	/**
	 * Does this line belong on the form? What the work is and who makes it is read from the line's own name and detail.
	 *
	 * @param array[] $forms every form, by key: a line that is surely another one's is left to it, by name
	 * @return array{on:bool,why:string,check:string,code:string} why it was left out, or what to check about it; `code` names
	 *         the check in no language
	 */
	public static function place( string $key, array $line, array $forms ): array {
		$no   = static function ( string $why ): array {
			return array( 'on' => false, 'why' => $why, 'check' => '', 'code' => '' );
		};
		$yes  = static function ( string $check = '', string $code = '' ): array {
			return array( 'on' => true, 'why' => '', 'check' => $check, 'code' => $code );
		};
		$form = $forms[ $key ] ?? null;
		if ( ! $form ) {
			return $no( '' );
		}
		if ( ! empty( $line['skip'] ) ) {
			return $no( __( 'Nothing to order.', 'zorderz' ) );
		}
		if ( ! $form['prefill'] ) {
			return $no( __( 'This form is not filled from the estimate. Add its lines yourself.', 'zorderz' ) );
		}
		$t   = (array) ( $form['takes'] ?? array() );
		$own = $line['desc'] . ' ' . $line['sub'];
		if ( ! $t && '' === (string) $form['family'] ) {
			return ! empty( $form['all_lines'] ) ? $yes() : $no( __( 'This form does not say which lines it takes.', 'zorderz' ) );
		}
		$family  = self::in_family( $form, $line );
		$named   = self::says( $own, (array) ( $t['named'] ?? array() ) );
		$product = $family || ( ! empty( $t['words'] ) ? self::says( $own, $t['words'] ) : $named );
		$other   = '';
		foreach ( $forms as $k => $f ) {
			if ( $k !== $key && empty( $f['all_lines'] ) && self::claims( $f, $line ) ) {
				/* translators: %s: an order form's name */
				$other = sprintf( __( 'On the form "%s".', 'zorderz' ), self::short( $f ) );
				break;
			}
		}
		if ( ! $product ) {
			return $no( '' !== $other ? $other : __( 'Not one of this form\'s products.', 'zorderz' ) );
		}
		$not = self::other_work( $t, $own );
		if ( null !== $not ) {
			return $no( '' !== $not ? $not : __( 'Other work than this form is for.', 'zorderz' ) );
		}
		$others = self::said( $own, (array) ( $t['others'] ?? array() ) );
		if ( $named || ( $family && ! $others ) ) {
			if ( $others ) {
				/* translators: %s: makers' names, "Alpha, Beta" */
				return $yes( sprintf( __( 'Names more than one maker (%s). Check which was sold.', 'zorderz' ), implode( ', ', array_merge( self::said( $own, $t['named'] ), $others ) ) ), 'makers' );
			}
			if ( ! empty( $t['which'] ) && ! self::says( $own, $t['which'] ) ) {
				foreach ( $forms as $k => $f ) { // the maker's other product, by its own words
					if ( $k !== $key && ! empty( $f['takes']['which'] ) && self::says( $own, $f['takes']['which'] ) && self::claims( $f, $line ) ) {
						/* translators: %s: an order form's name */
						return $no( sprintf( __( 'On the form "%s".', 'zorderz' ), self::short( $f ) ) );
					}
				}
				/* translators: %s: an order form's name */
				return $yes( sprintf( __( 'Does not say which one it is. Check that it belongs on the form "%s".', 'zorderz' ), self::short( $form ) ), 'which' );
			}
			return $yes();
		}
		if ( $others ) {
			/* translators: %s: a maker's name */
			return $no( '' !== $other ? $other : sprintf( __( 'Names another maker (%s).', 'zorderz' ), implode( ', ', $others ) ) );
		}
		if ( empty( $t['named'] ) ) {
			return $yes();
		}
		if ( '' !== $other ) {
			return $no( $other );
		}
		if ( 'leave' === $t['unnamed'] ) {
			return $no( __( 'Names no maker.', 'zorderz' ) );
		}
		/* translators: %s: an order form's name */
		return $yes( sprintf( __( 'Names no maker. It is on this form because the form "%s" was chosen. Check that it is right.', 'zorderz' ), self::short( $form ) ), 'unnamed' );
	}

	/** A form's short name. PURE. */
	public static function short( array $form ): string {
		return '' !== (string) ( $form['short'] ?? '' ) ? (string) $form['short'] : (string) ( $form['label'] ?? '' );
	}

	/* =====================================================================================================================
	 * FILLING IT IN
	 * ===================================================================================================================== */

	/** The size of one unit of a line in the form's unit: { w, h, src, pair }; w is one side of a pair. */
	public static function size_of( array $form, array $line ): array {
		$unit          = self::unit( $form );
		$own           = $line['desc'] . ' ' . $line['sub'];
		list( $w, $h ) = self::measure( $line['size'], $unit );
		$src           = 'estimate';
		if ( null === $w ) {
			list( $w, $h ) = self::measure( $own, $unit );
			$src           = 'text';
		}
		$turn   = (float) ( $form['sizes']['turn_below'] ?? 0 );
		$turned = null !== $w && $turn > 0 && $w > $h && $h <= $turn;
		if ( $turned ) {
			list( $w, $h ) = array( $h, $w );
		}
		$pair = ! empty( $form['pair'] ) && self::says( self::without( $own, (array) ( $form['pair']['except'] ?? array() ) ), $form['pair']['words'] );
		return array( 'w' => null !== $w && $pair ? $w / 2 : $w, 'h' => $h, 'src' => $src, 'pair' => $pair, 'turned' => $turned );
	}

	/** The rows one line makes on a form: one, or two for a pair. */
	public static function rows( array $form, array $line, array $project ): array {
		$size  = self::size_of( $form, $line );
		$sizes = (array) ( $form['sizes'] ?? array() );
		$unit  = self::unit( $form );
		$own   = $line['desc'] . ' ' . $line['sub'];
		$out   = array();
		foreach ( $size['pair'] ? array( 0, 1 ) : array( 0 ) as $nth ) {
			$row = array();
			$src = array();
			foreach ( (array) $form['unit_fields'] as $fd ) {
				$v    = '';
				$from = self::from( $fd );
				$mark = 'estimate';
				switch ( $from ) {
					case 'name':
						$v = $line['desc'];
						break;
					case 'detail':
						$v = $line['sub'];
						break;
					case 'quantity':
						$v = is_numeric( $line['qty'] ) ? (string) ( 0 + $line['qty'] ) : '';
						break;
					case 'size':
						$v    = $size['pair'] || $size['turned'] || '' === $line['size'] ? '' : $line['size'];
						$mark = $size['pair'] ? 'derived' : ( '' === $line['size'] ? 'text' : 'estimate' );
						if ( '' === $v && null !== $size['w'] && null !== $size['h'] ) {
							$v = self::written( $size['w'], $sizes, $unit ) . ' x ' . self::written( $size['h'], $sizes, $unit );
						}
						break;
					case 'width':
						$v    = self::written( $size['w'], $sizes, $unit );
						$mark = $size['pair'] ? 'derived' : $size['src'];
						break;
					case 'height':
						$v    = self::written( $size['h'], $sizes, $unit );
						$mark = $size['src'];
						break;
					case 'stock_size':
						$v    = self::stock_size( $sizes, $size['w'], $size['h'] );
						$mark = 'derived';
						break;
					case 'words':
						$v    = self::one_value( self::without_beside( $own, (array) ( $fd['not_beside'] ?? array() ) ), self::field_words( $fd ) );
						$mark = 'text';
						break;
					case 'side':
						$kept = 'opposite' === ( $fd['side_of'] ?? '' ) ? $line['opposite'] : $line['side']; // what Estimates keeps for the team goes ahead of loose words
						$v    = self::one_value( '' !== $kept ? $kept : $own, self::field_words( $fd ) );
						$mark = '' !== $kept ? 'estimate' : 'text';
						break;
					case 'customer_last_name':
						$v = self::tag_for( $project, (int) ( $fd['max'] ?? 30 ) );
						break;
					case 'project_code':
						$v = (string) ( $project['human_code'] ?? '' );
						break;
				}
				if ( $size['pair'] && '' !== $form['pair']['field'] && $form['pair']['field'] === $fd['k'] ) {
					$v    = $form['pair']['values'][ $nth ];
					$mark = 'derived';
				}
				if ( '' !== $v ) {
					$row[ $fd['k'] ] = $v;
					$src[ $fd['k'] ] = $mark;
				}
			}
			if ( $row ) {
				$out[] = $row + array( 'src' => $src );
			}
		}
		return $out;
	}

	/** A field's words: its own, else each of its choices by its own name. PURE. */
	private static function field_words( array $fd ): array {
		if ( ! empty( $fd['words'] ) ) {
			return $fd['words'];
		}
		$out = array();
		foreach ( (array) ( $fd['options'] ?? array() ) as $o ) {
			$out[ (string) $o[0] ] = self::words( array( $o[1] ) );
		}
		return $out;
	}

	/**
	 * An order filled in from the estimate's lines.
	 *
	 * @param array[] $lines lines_for()
	 * @param array[] $forms every form, by key
	 * @param array[] $on    the Project's other orders (ZJOB_Project_Orders::for_project())
	 * @return array{units:array,used:array<int,string>,left_out:array<int,array{name:string,why:string}>,over:int,also_on:array<int,array{form:string,ordered:bool,lines:int}>}
	 */
	public static function fill( string $key, array $lines, array $forms, array $project, array $on = array() ): array {
		$out  = array( 'units' => array(), 'used' => array(), 'left_out' => array(), 'over' => 0, 'also_on' => array() );
		$form = $forms[ $key ] ?? null;
		foreach ( $form ? $lines : array() as $i => $line ) {
			if ( '' === $line['desc'] ) {
				continue;
			}
			$name = self::line( $line['desc'], 80 );
			$p    = self::place( $key, $line, $forms );
			$rows = $p['on'] ? self::rows( $form, $line, $project ) : array();
			if ( ! $rows ) {
				$out['left_out'][] = array( 'name' => $name, 'why' => $p['on'] ? __( 'The form has no field for anything it says.', 'zorderz' ) : $p['why'] );
				continue;
			}
			$out['used'][ $i ] = $name;
			foreach ( $rows as $r ) {
				$out['units'][] = $r + array( 'k' => 'u' . ( count( $out['units'] ) + 1 ), 'line' => $i, 'sig' => $line['sig'] );
			}
		}
		$room = $form ? self::room( $form, 'units' ) : 0;
		if ( count( $out['units'] ) > $room ) {
			$out['over']  = count( $out['units'] ) - $room;
			$out['units'] = array_slice( $out['units'], 0, $room );
		}
		foreach ( $on as $o ) {
			$n = count( array_intersect( array_keys( $out['used'] ), self::lines_on( $o, $lines ) ) );
			if ( $n ) {
				$out['also_on'][] = array(
					'form'    => isset( $forms[ (string) $o['form'] ] ) ? self::short( $forms[ (string) $o['form'] ] ) : (string) $o['form'],
					'ordered' => 'ordered' === (string) ( $o['status'] ?? '' ),
					'lines'   => $n,
				);
			}
		}
		return $out;
	}

	/** How many units or parts one copy of a form holds. PURE. */
	public static function room( array $form, string $list ): int {
		$n = (int) ( $form[ 'units' === $list ? 'max_units' : 'max_parts' ] ?? 0 );
		return $n > 0 ? $n : ZJOB_Project_Orders::MAX_ROWS;
	}

	/** Which of the estimate's lines an order holds. PURE. @return int[] */
	public static function lines_on( array $order, array $lines ): array {
		$out = array();
		foreach ( (array) ( $order['body']['units'] ?? array() ) as $u ) {
			$i = is_array( $u ) ? self::line_of( $u, $lines ) : -1;
			if ( $i >= 0 ) {
				$out[ $i ] = $i;
			}
		}
		return array_values( $out );
	}

	/* =====================================================================================================================
	 * THE TAG
	 * ===================================================================================================================== */

	/** Words that make a customer a business, tagged by its name and not by a "last name". None that is also a common last name. */
	const BUSINESS_WORDS = array( 'llc', 'inc', 'corp', 'co', 'company', 'trust', 'construction', 'properties', 'property', 'hoa', 'association',
		'apartments', 'homes', 'group', 'school', 'management', 'realty', 'builders', 'ltd', 'lp', 'llp', 'plc', 'gmbh', 'dental', 'dentistry',
		'medical', 'clinic', 'hospital', 'inn', 'hotel', 'motel', 'resort', 'restaurant', 'cafe', 'brewery', 'winery', 'salon', 'services',
		'solutions', 'enterprises', 'partners', 'industries', 'holdings', 'investments', 'development', 'developers', 'contractors',
		'contracting', 'interiors', 'landscaping', 'plumbing', 'roofing', 'supply', 'estates', 'condos', 'academy', 'college', 'university',
		'foundation', 'ministries' );

	/** Words in a name that are never a last name: titles, endings, and the words of an address or a contact that creep in. */
	const NOT_A_NAME = array( 'mr', 'mrs', 'ms', 'miss', 'dr', 'jr', 'sr', 'ii', 'iii', 'iv', 'and', 'the', 'test', 'apt', 'unit', 'lot', 'suite',
		'ste', 'com', 'net', 'org', 'customer', 'client', 'attn', 'tel', 'ph', 'cell' );

	/** What a business field holds when there is no business. */
	const NO_BUSINESS = array( '', 'n/a', 'na', 'none', 'self', 'homeowner', 'home owner', 'residential', 'residence', 'private', 'individual', '-', '--', 'x' );

	/**
	 * The tag on the supplier's form: the customer's last name, or a business by its name; the Project's code when neither is
	 * known. Only ever a name: an email address and a phone number go wherever they stand, and it ends at an address, a unit
	 * or "c/o". A couple gives the last one written ("Pat & Sam Example" is Example). PURE.
	 */
	public static function tag_for( array $project, int $max = 30 ): string {
		$max  = $max > 0 ? max( 4, $max ) : 30;
		$code = (string) ( $project['human_code'] ?? '' );
		if ( ! empty( $project['is_stock'] ) ) {
			return substr( $code, 0, $max );
		}
		$contact = static function ( string $v ): string {
			$v = (string) preg_replace( '/\S*@\S*/u', ' ', $v );
			return (string) preg_replace( '/(?:\+?\d{1,3}[\s.-]?)?\(?\d{3}\)?[\s.-]?\d{3}[\s.-]?\d{4}\b/u', ' ', $v );
		};
		$cut = static function ( string $v, bool $business ): string {
			$parts = preg_split( $business ? '/[#(]|\bc\/o\b|\s[-\x{2013}\x{2014}]\s/iu' : '/[0-9#(]|\bc\/o\b|\s[-\x{2013}\x{2014}]\s/iu', $v );
			return trim( (string) ( $parts[0] ?? '' ), " \t,;:-/" );
		};
		$letters = static function ( string $v ): array {
			return preg_match_all( "/\p{L}[\p{L}'\x{2019}-]*/u", $v, $m ) ? $m[0] : array();
		};
		$low = static function ( string $w ): string {
			return trim( (string) preg_replace( "/['\x{2019}.]/u", '', mb_strtolower( $w, 'UTF-8' ) ) );
		};
		$fit = static function ( string $t ) use ( $max, $code ): string {
			$t = self::line( trim( (string) preg_replace( '/\s+/u', ' ', $t ), ' ,;:-' ), $max );
			return '' !== $t ? $t : substr( $code, 0, $max );
		};
		$biz = trim( (string) ( $project['customer_business'] ?? '' ) );
		if ( ! in_array( mb_strtolower( $biz, 'UTF-8' ), self::NO_BUSINESS, true ) ) {
			$b = $cut( (string) explode( ',', $contact( $biz ), 2 )[0], true );
			if ( $letters( $b ) ) {
				return $fit( $b );
			}
		}
		$name = trim( $contact( (string) ( $project['customer_name'] ?? '' ) ) );
		foreach ( explode( ',', $name ) as $seg ) { // a business written in the name: the piece that says so
			foreach ( $letters( $seg ) as $w ) {
				if ( in_array( $low( $w ), self::BUSINESS_WORDS, true ) ) {
					return $fit( $cut( $seg, true ) );
				}
			}
		}
		$words = array_values( array_filter( $letters( $cut( trim( (string) explode( ',', $name, 2 )[0] ), false ) ), static function ( $w ) use ( $low ) {
			return ! in_array( $low( $w ), self::NOT_A_NAME, true ) && mb_strlen( $w, 'UTF-8' ) >= 2;
		} ) );
		return $words ? $fit( (string) end( $words ) ) : substr( $code, 0, $max );
	}
}
