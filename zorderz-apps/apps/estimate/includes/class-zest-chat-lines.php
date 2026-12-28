<?php
/**
 * ZEST_Chat_Lines: an estimate's lines as the Ai wrote them, read once, before a card is shown. A price or a quantity comes as a
 * number, or as text in many ways ("$1,250.00", "-$50.00", "2 1/2", "3 pcs"), under the field's own name or another, or not
 * at all. What is read here is what the card shows, what is held, and what runs: nothing behind the card reads a number again.
 *
 *   price( '1.250,50 €' )        1250.5, by the way the business writes numbers (Business Profile, Locale); null when it cannot be
 *                                read in one way only ("12,50" where the comma stands between thousands, "call us")
 *   quantity( '2 1/2' )          2.5; null the same way
 *   read( $lines, $was )         the lines with their numbers settled, or the question to ask: nothing is shown for a line that has
 *                                a question. What is left out is as it stands on the estimate ($was); without one, one piece, and a
 *                                price is asked for once any other line has one
 *   house_prices( $lines, $was ) new and changed prices rounded as the business rounds (Document Conventions, rounding.price). A
 *                                line that stands on the estimate keeps its price to the cent, and so says its mark `price_stands`
 *   as_made(), settled(), by_hand() the same for the app's own screens, and nothing at all while the business rounds nothing
 *   with_house( $lines )         a new estimate's lines with those the business puts on each of its papers; house_missing(): what to
 *                                say where lines go in place of priced ones, and have none of them
 *   also( $was, $now )           what a change does beside its words, quantities, and prices: notes for the team, another order
 *   customer( $c )               the customer's own fields and no other: what the card says is what is used
 *   numbers( $payload )          the numbers of the estimates that were named
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-line-edits.php';

class ZEST_Chat_Lines {

	/** What a line's fields may be called, in small letters with nothing between them, and the field each one is. 'sum': what all pieces come to, or one of them. */
	const FIELDS = array(
		'description' => 'description', 'name' => 'description', 'title' => 'description', 'item' => 'description',
		'subdescription' => 'sub_description',
		'unitprice' => 'unit_price', 'price' => 'unit_price', 'unitcost' => 'unit_price', 'rate' => 'unit_price', 'cost' => 'unit_price', 'priceeach' => 'unit_price', 'priceperunit' => 'unit_price',
		'unitamount' => 'unit_price', 'newprice' => 'unit_price', 'newunitprice' => 'unit_price', 'sellprice' => 'unit_price', 'sellingprice' => 'unit_price', 'customerprice' => 'unit_price',
		'quantity' => 'quantity', 'qty' => 'quantity', 'quant' => 'quantity', 'qnty' => 'quantity', 'count' => 'quantity', 'pieces' => 'quantity', 'pcs' => 'quantity', 'units' => 'quantity', 'newquantity' => 'quantity', 'newqty' => 'quantity',
		'amount' => 'sum', 'total' => 'sum', 'linetotal' => 'sum', 'totalprice' => 'sum', 'subtotal' => 'sum', 'extended' => 'sum',
		'dimensions' => 'dimensions', 'dimension' => 'dimensions', 'size' => 'dimensions', 'sizes' => 'dimensions',
		'notes' => 'notes', 'note' => 'notes', 'kind' => 'kind', 'isdiscount' => 'is_discount',
	);

	/** Units that may stand behind a quantity, in several languages, and say nothing about how many. A pair or a dozen is no such word. */
	const PIECES = 'pcs?|pieces?|ea|each|units?|items?|sets?|rolls?|sheets?|hours?|hrs?|h|days?|sq\.?\s*ft|sqft|sf|lf|lin\.?\s*ft|ft|feet|foot|yards?|yds?|m|m2|m\x{B2}|m3|m\x{B3}|sqm|qm|cbm|lfm|metres?|meters?|kg|lbs?|l|lit(?:er|re)s?|gal(?:lons?)?'
		. '|stk|stck|st\x{FC}cke?|std|stunden?|tage?|satz|s\x{E4}tze|rollen?|pi\x{E8}ces?|heures?|jours?|piezas?|unidad(?:es)?|uds?|horas?|d\x{ED}as?|juegos?|pezz[io]|pz|or[ae]|giorn[io]|stuks?|uur|uren';

	const COUNTED = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12 );

	/* ------------------------------------------------------------ one number */

	/** A text as it is read: one kind of minus and of space; null for what is no short text. */
	private static function plain( $v ): ?string {
		if ( ! is_string( $v ) || strlen( $v ) > 60 || 1 !== preg_match( '//u', $v ) ) {
			return null;
		}
		$v = strtr( $v, array( "\u{2212}" => '-', "\u{2013}" => '-', "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ' ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
	}

	public static function price( $v ): ?float {
		if ( is_int( $v ) || is_float( $v ) ) {
			$n = is_finite( (float) $v ) ? self::cents( (float) $v ) : null;
			return null === $n || ( abs( $n - (float) $v ) > 0.01 ) ? null : $n;
		}
		$s = self::plain( $v );
		if ( null === $s || '' === $s ) {
			return null;
		}
		$s     = 1 === preg_match( '/^\(([^()-]+)\)$/u', $s, $m ) ? '-' . trim( $m[1] ) : $s;   // money off, as a ledger writes it
		$sign  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		$code  = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
		$names = array( 'EUR' => 'euros?', 'GBP' => 'pounds?' );
		$money = array( preg_quote( $sign, '/' ), '\$', preg_quote( $code, '/' ) );
		if ( '$' === $sign || isset( $names[ $code ] ) ) {
			$money[] = $names[ $code ] ?? 'dollars?';
		}
		$money = '(?:' . implode( '|', array_unique( array_filter( $money, 'strlen' ) ) ) . ')';
		$s     = (string) preg_replace( '/ ?(?:\/ ?|\b(?:per|an?) )(?:piece|pc|ea|unit|item|hour|hr|day|foot|ft|sq\.? ?ft|square foot|yard|met(?:er|re)|m2|m)\.?$|(?<=[\d\p{Sc}]) ?(?:each|ea\.?|apiece)$/iu', '', $s );
		$s     = (string) preg_replace( '/^([+-]?) ?' . $money . ' ?([+-]?) ?(?=[\d.,])/iu', '$1$2', $s, 1, $had );
		$s     = $had ? $s : (string) preg_replace( '/(?<=[\d.,]) ?' . $money . '$/iu', '', $s, 1 );
		$s     = (string) preg_replace( array( '/^\+(?=\d)/', '/^- (?=[\d.,])/', '/^(-?)(?=[.,]\d)/' ), array( '', '-', '${1}0' ), $s );
		return 1 === preg_match( '/^-?\d[\d., \'\x{2019}]*$/u', $s ) ? ZEST_Line_Edits::parse_num( $s ) : null;
	}

	/** @param string $name the line's own name: "3 lamps" on a line "Table lamp" is three. */
	public static function quantity( $v, string $name = '' ): ?float {
		if ( is_int( $v ) || is_float( $v ) ) {
			return is_finite( (float) $v ) ? round( (float) $v, 4 ) : null;
		}
		$s = self::plain( $v );
		if ( null === $s || '' === $s ) {
			return null;
		}
		$s = strtr( mb_strtolower( $s, 'UTF-8' ), array( "\u{00BD}" => ' 1/2', "\u{00BC}" => ' 1/4', "\u{00BE}" => ' 3/4', "\u{2153}" => ' 1/3', "\u{2154}" => ' 2/3', "\u{215B}" => ' 1/8', "\u{215C}" => ' 3/8', "\u{215D}" => ' 5/8', "\u{215E}" => ' 7/8', "\u{00D7}" => 'x' ) );
		$s = trim( (string) preg_replace( array( '/^(?:qty|quantity)\.? ?[:=]? ?/', '/^x ?(?=\d)/', '/(?<=\d) ?x$/', '/(?<=\d) ?(?:' . self::PIECES . ')\.?$/u', '/ +/' ), array( '', '', '', '', ' ' ), trim( $s ) ) );
		if ( 1 === preg_match( '/^(.*\d|' . implode( '|', array_keys( self::COUNTED ) ) . ') (\p{L}{3,})$/u', $s, $m ) ) {
			$stem = (string) preg_replace( '/(?<=\p{L}{3})e?s$/u', '', $m[2] );
			$unit = class_exists( 'ZEST_Catalog' ) && '' !== $name ? array_map( static function ( $w ) { return mb_strtolower( trim( (string) $w ), 'UTF-8' ); }, ZEST_Catalog::units_of( $name ) ) : array();   // what the price list counts it in
			$s    = in_array( $m[2], $unit, true ) || 1 === preg_match( '/(?<!\p{L})' . preg_quote( $stem, '/' ) . '(?:e?s)?(?!\p{L})/iu', $name ) ? $m[1] : $s;
		}
		if ( isset( self::COUNTED[ $s ] ) ) {
			return (float) self::COUNTED[ $s ];
		}
		if ( 1 === preg_match( '~^(?:(\d{1,4})(?: and | ?& ?|[ -]))?(\d{1,2}) ?/ ?(\d{1,2})$~', $s, $m ) ) {
			return (int) $m[2] > 0 && (int) $m[2] < (int) $m[3] ? round( (int) $m[1] + (int) $m[2] / (int) $m[3], 4 ) : null;
		}
		$s = 1 === preg_match( '/^[.,]\d/', $s ) ? '0' . $s : $s;
		if ( class_exists( 'ZDZ_Business_Profile' ) ) {
			$comma = ',' === substr( ZDZ_Business_Profile::number_pattern(), -3, 1 );
			$s     = $comma && 1 === preg_match( '/,\d{3}$/', $s ) ? null : ZDZ_Business_Profile::read_number( $s, 4, false );   // "1,000" may be a thousand, or one
		}
		return null !== $s && 1 === preg_match( '/^-?(?:\d{1,9}|\d{1,3}(?:,\d{3}){1,2})(?:\.\d{1,4})?$/', $s ) ? (float) str_replace( ',', '', $s ) : null;
	}

	private static function cents( float $v ): float {
		return class_exists( 'ZDZ_Business_Profile' ) ? (float) ZDZ_Business_Profile::round_money( $v ) : round( $v, 2 );
	}

	/* ------------------------------------------------------------ one line */

	private static function blank( $v ): bool {
		return null === $v || array() === $v || ( is_string( $v ) && '' === trim( $v ) );
	}

	/** An amount as a billing system writes one ({ amount, code }) is its amount. */
	private static function amount( $v ) {
		return is_array( $v ) && is_scalar( $v['amount'] ?? null ) ? $v['amount'] : $v;
	}

	/** Words, and not the place of a line in the list ("item": 1). */
	private static function words( $v ): bool {
		return is_scalar( $v ) && ! is_bool( $v ) && ! self::blank( $v ) && 1 !== preg_match( '/^\s*[\d.,]+\s*$/', (string) $v );
	}

	private static function short( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/', ' ', (string) $v ) ) : '?';
		return mb_strlen( $v, 'UTF-8' ) > 60 ? mb_substr( $v, 0, 59, 'UTF-8' ) . "\u{2026}" : $v;
	}

	/**
	 * One line under its own field names: [ the line, what is in doubt ({ field, as it was written } or null), what all pieces come
	 * to (or null) ]. A name beside a description is the name, and the description the words under it. Two names of one field that
	 * say different things are in doubt, and so is a number that no field takes ("discount": 10).
	 *
	 * @param bool $own the lines are this app's own, handed out and handed back: a field it does not know stays on the line
	 */
	private static function line( $li, bool $own ): array {
		$li    = is_array( $li ) ? $li : array( 'description' => is_scalar( $li ) && ! is_bool( $li ) ? (string) $li : '' );
		$out   = array();
		$found = array();
		$doubt = null;
		foreach ( $li as $k => $v ) {
			$to = self::FIELDS[ strtolower( (string) preg_replace( '/[^a-z]/i', '', (string) $k ) ) ] ?? '';
			if ( '' !== $to ) {
				$found[ $to ][ (string) $k ] = in_array( $to, array( 'unit_price', 'sum' ), true ) ? self::amount( $v ) : $v;
				continue;
			}
			if ( $own ) {
				$out[ $k ] = $v;
			}
			if ( 1 === preg_match( '/discount|percent|fee|charge|markup|(?:^|[ _])off$|^tax(?:es|[ _]?amount|[ _]?rate)?$/i', (string) $k ) && ( is_int( $v ) || is_float( $v ) ? 0.0 !== (float) $v : is_string( $v ) && 1 === preg_match( '/[1-9]/', $v ) ) ) {
				$doubt = array( 'unit_price', str_replace( '_', ' ', (string) $k ) . ' ' . $v );   // the card could not say it, and nothing would take it off
			}
		}
		$names = array_change_key_case( $found['description'] ?? array() );
		$name  = '';
		foreach ( array( 'name', 'title', 'item', 'description' ) as $k ) {
			$name = '' === $name && self::words( $names[ $k ] ?? null ) ? trim( (string) $names[ $k ] ) : $name;
		}
		$desc  = self::words( $names['description'] ?? null ) ? trim( (string) $names['description'] ) : '';
		$name  = '' === $name && is_scalar( $names['description'] ?? null ) ? trim( (string) $names['description'] ) : $name;
		$under = array( strcasecmp( $desc, $name ) ? $desc : '' );
		foreach ( (array) ( $found['sub_description'] ?? array() ) as $v ) {
			$under[] = is_scalar( $v ) && ! is_bool( $v ) ? trim( (string) $v ) : '';
		}
		$out['description']     = $name;
		$out['sub_description'] = implode( ', ', array_unique( array_filter( $under, 'strlen' ) ) );
		foreach ( array( 'unit_price', 'quantity' ) as $f ) {
			$read = 'unit_price' === $f ? static function ( $v ) { return self::price( $v ); } : static function ( $v ) use ( $name ) { return self::quantity( $v, $name ); };
			$has  = array_filter( $found[ $f ] ?? array(), static function ( $v ) { return ! self::blank( $v ); } );
			$has  = isset( $has[ $f ] ) ? array( $f => $has[ $f ] ) + $has : $has;
			foreach ( $has as $k => $v ) {
				if ( ! array_key_exists( $f, $out ) && ( 'unit_price' === $f || $k === $f || null !== $read( $v ) ) ) {
					$out[ $f ] = $v;
				} elseif ( ! array_key_exists( $f, $out ) || ( 'unit_price' === $f && 'cost' === strtolower( (string) $k ) ) ) {
					continue;   // units: "each"; and what it costs the business, beside its price
				} elseif ( null === $read( $v ) ? 'unit_price' === $f : null === $read( $out[ $f ] ) || abs( $read( $v ) - $read( $out[ $f ] ) ) > 0.0001 ) {
					$doubt = array( $f, self::short( $out[ $f ] ) . ' / ' . self::short( $v ) );
				}
			}
		}
		foreach ( array( 'dimensions', 'notes', 'kind' ) as $f ) {
			$texts = array_filter( $found[ $f ] ?? array(), static function ( $v ) { return is_scalar( $v ) && ! is_bool( $v ) && '' !== trim( (string) $v ); } );
			if ( $texts ) {
				$out[ $f ] = 'kind' === $f ? strtolower( trim( (string) reset( $texts ) ) ) : implode( ', ', array_unique( array_map( 'trim', array_map( 'strval', $texts ) ) ) );
			} elseif ( $own && isset( $found[ $f ] ) ) {
				$out[ $f ] = reset( $found[ $f ] );
			}
		}
		$off = isset( $found['is_discount'] ) ? reset( $found['is_discount'] ) : false;
		if ( is_bool( $off ) ? $off : is_scalar( $off ) && ! in_array( strtolower( trim( (string) $off ) ), array( '', '0', 'false', 'no' ), true ) ) {
			$out['is_discount'] = true;
		} elseif ( $own && isset( $found['is_discount'] ) ) {
			$out['is_discount'] = false;
		}
		$sum = null;
		foreach ( (array) ( $found['sum'] ?? array() ) as $k => $v ) {
			if ( self::blank( $v ) || 0.0 === self::price( $v ) ) {
				continue;   // it says nothing
			}
			$sum = null === $sum || self::price( $sum ) === self::price( $v ) ? $v : self::short( $sum ) . ' / ' . self::short( $v );
		}
		return array( $out, $doubt, $sum );
	}

	/* ------------------------------------------------------------ the lines */

	/** A line's words as two lines are compared: small letters, one blank between. */
	private static function key( $li, bool $whole ): string {
		$t = static function ( $v ): string {
			return is_scalar( $v ) ? mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ), 'UTF-8' ) : '';
		};
		return $t( $li['description'] ?? '' ) . ( $whole ? "\n" . $t( $li['sub_description'] ?? '' ) : '' );
	}

	/** The lines of an estimate as it stands, by their words: { key => { price, quantity } }, false where two lines of the same words differ. */
	private static function standing( array $was ): array {
		$out = array();
		foreach ( ZEST_Line_Edits::own_shape( $was ) as $l ) {
			$now = array( is_numeric( $l['unit_price'] ?? 0 ) ? (float) ( $l['unit_price'] ?? 0 ) : 0.0, is_numeric( $l['quantity'] ?? 1 ) ? (float) ( $l['quantity'] ?? 1 ) : 1.0 );
			foreach ( array( self::key( $l, true ), self::key( $l, false ) ) as $k ) {
				if ( isset( $out[ $k ] ) ) {
					$now2      = $out[ $k ];
					$out[ $k ] = array( $now2[0] === $now[0] ? $now[0] : false, $now2[1] === $now[1] ? $now[1] : false );
				} else {
					$out[ $k ] = $now;
				}
			}
		}
		return $out;
	}

	private static function asks( string $f, string $name, $as_written = null ): string {
		$say = 'unit_price' === $f
			? ( null === $as_written
				/* translators: %s: a line of an estimate */
				? sprintf( __( 'There is no price on %s.', 'zorderz' ), $name )
				/* translators: 1: a line of an estimate, 2: what was written as its price */
				: sprintf( __( 'I can\'t read the price on %1$s for sure ("%2$s").', 'zorderz' ), $name, self::short( $as_written ) ) )
			: ( null === $as_written
				/* translators: %s: a line of an estimate */
				? sprintf( __( 'I can\'t tell how many %s it is.', 'zorderz' ), $name )
				/* translators: 1: a line of an estimate, 2: what was written as its quantity */
				: sprintf( __( 'I can\'t read the quantity on %1$s for sure ("%2$s").', 'zorderz' ), $name, self::short( $as_written ) ) );
		$like = null !== $as_written && class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::type_it_like( 'unit_price' === $f, true ) : '';
		return $say . ' ' . __( 'Nothing was put up. Tell me the number, and I will do it again.', 'zorderz' ) . $like;
	}

	/**
	 * The Ai's lines, read once: { items, ask }. ask: the question, when something cannot be read for sure or is not there; then
	 * nothing may be shown or held.
	 *
	 * @param array      $items the lines as they were written
	 * @param array|null $was   the lines of the estimate they change, as this app or the billing system has them; null for a new one
	 * @param bool       $asks  false where a line needs no price (what a lead is about)
	 */
	public static function read( array $items, ?array $was = null, bool $asks = true ): array {
		$own   = null !== $was;
		$std   = self::standing( (array) $was );
		$items = isset( $items['description'] ) || isset( $items['name'] ) ? array( $items ) : $items;   // one line, without its list
		$lines = array();
		$said  = false;   // does any line say a price?
		$items = array_values( $items );
		foreach ( $items as $li ) {
			$l       = self::line( $li, $own );
			$lines[] = $l;
			$said    = $said || ! self::blank( $l[0]['unit_price'] ?? null ) || null !== $l[2];
		}
		$out = array();
		$no  = static function ( string $say ): array { return array( 'items' => array(), 'ask' => $say ); };
		foreach ( $lines as $i => $l ) {
			list( $li, $doubt, $sum ) = $l;
			$name = '' !== $li['description'] ? self::short( $li['description'] ) : self::short( $li['sub_description'] );
			if ( '' === $name ) {
				if ( self::blank( $li['unit_price'] ?? null ) && null === $sum && null === $doubt ) {
					continue;   // nothing at all
				}
				if ( ! $own ) {
					/* translators: %d: which line of an estimate, counted from one */
					return $no( sprintf( __( 'Line %d has no name, so nothing was put up. Tell me what it is.', 'zorderz' ), $i + 1 ) );
				}
				/* translators: %d: which line of an estimate, counted from one */
				$name = sprintf( __( 'line %d', 'zorderz' ), $i + 1 );   // one may stand there like that: ZEST_Whole_Lines says it when it is new
			}
			if ( '' === $li['description'] && ! $own ) {   // on an estimate that stands, its words stay where they are
				$li['description']     = $li['sub_description'];
				$li['sub_description'] = '';
			}
			if ( null !== $doubt ) {
				return $no( self::asks( $doubt[0], $name, $doubt[1] ) );
			}
			$here = $std[ self::key( $li, true ) ] ?? ( $std[ self::key( $li, false ) ] ?? null );
			if ( self::blank( $li['quantity'] ?? null ) ) {
				if ( null !== $here && false === $here[1] ) {
					return $no( self::asks( 'quantity', $name ) );   // it stands there twice, with two of them
				}
				$li['quantity'] = null === $here ? 1 : $here[1];
			} else {
				$q = self::quantity( $li['quantity'], $name );
				if ( null === $q ) {
					return $no( self::asks( 'quantity', $name, $li['quantity'] ) );
				}
				if ( $q <= 0 && ( null === $here || $here[1] !== $q ) && ! self::blank( $li['unit_price'] ?? null ) && 0.0 !== self::price( $li['unit_price'] ) ) {
					/* translators: 1: a line of an estimate, 2: a number, "0" or "-2" */
					return $no( sprintf( __( 'The quantity on %1$s would be %2$s, and it has to be above 0. Nothing was put up. Tell me how many, or say that the line comes off.', 'zorderz' ), $name, self::short( $li['quantity'] ) ) );
				}
				$li['quantity'] = $q;
			}
			$li['quantity'] = (float) (int) $li['quantity'] === (float) $li['quantity'] ? (int) $li['quantity'] : (float) $li['quantity'];
			$written        = is_array( $items[ $i ] ) ? $items[ $i ] : array();
			if ( self::blank( $li['unit_price'] ?? null ) && null !== $sum ) {
				if ( null === self::price( $sum ) ) {
					return $no( self::asks( 'unit_price', $name, $sum ) );
				}
				if ( 1 !== $li['quantity'] ) {
					/* translators: 1: a line of an estimate, 2: an amount */
					return $no( sprintf( __( 'Is %2$s the price of one %1$s, or of all of them? Nothing was put up. Tell me the price of one, and I will do it again.', 'zorderz' ), $name, self::short( $sum ) ) );
				}
				$li['unit_price'] = $sum;
				$sum              = null;
			}
			if ( self::blank( $li['unit_price'] ?? null ) ) {
				if ( null !== $here && false === $here[0] ) {
					return $no( self::asks( 'unit_price', $name ) );
				}
				$free = in_array( $li['kind'] ?? '', array( 'context', 'note' ), true ) || ( class_exists( 'ZDZ_Doc_Conventions' ) && ZDZ_Doc_Conventions::is_metadata_line( $li['description'], 0 ) );
				if ( $asks && null === $here && ! $own && $said && ! $free && 'on' !== get_option( 'zest_free_lines', 'off' ) ) {
					return $no( self::asks( 'unit_price', $name ) );
				}
				$li['unit_price'] = null === $here ? 0.0 : $here[0];   // a line that is put on without one: the price list says it, or the person is asked
			} else {
				$p = self::price( $li['unit_price'] );
				if ( null === $p ) {
					return $no( self::asks( 'unit_price', $name, $li['unit_price'] ) );
				}
				if ( null !== $here && is_float( $here[0] ) && is_numeric( $li['unit_price'] ) && abs( (float) $li['unit_price'] - $here[0] ) < 0.00005 ) {
					$p = $here[0];   // as it stands, also below a cent
				}
				$li['unit_price'] = ! empty( $li['is_discount'] ) || 'discount' === ( $li['kind'] ?? '' ) ? -abs( $p ) : $p;
			}
			if ( null !== $sum && ! $own ) {
				$n = self::price( $sum );
				if ( null === $n || ( abs( abs( $n ) - abs( $li['unit_price'] ) ) > 0.011 && abs( abs( $n ) - abs( $li['unit_price'] * $li['quantity'] ) ) > 0.011 ) ) {
					return $no( self::asks( 'unit_price', $name, self::short( $li['unit_price'] ) . ' / ' . self::short( $sum ) ) );
				}
			}
			$li['unit_price'] = is_int( $written['unit_price'] ?? null ) && (float) $written['unit_price'] === $li['unit_price'] ? $written['unit_price'] : $li['unit_price'];
			if ( '' === $li['sub_description'] && ! array_key_exists( 'sub_description', $written ) ) {
				unset( $li['sub_description'] );
			}
			$out[] = array_replace( array_intersect_key( $written, $li ), $li );   // its fields in the order they were written
		}
		return array( 'items' => $out, 'ask' => '' );
	}

	/* ------------------------------------------------------------ the house's rounding */

	/**
	 * $lines, each whose price stands on the estimate already with `price_stands`: the house's rounding leaves it alone. Each line
	 * that stands gives its price to one line of $lines: the one with its name and words, or its name, or its words, or, where its
	 * name is on none of them any more, any at its price. One more of the same, name and price, is at that price as well.
	 *
	 * @param array      $was   the lines as they stand
	 * @param array|null $paper the same lines, in the same order, as the customer's paper words them, where that differs
	 */
	public static function stands( array $lines, array $was, ?array $paper = null ): array {
		$price = static function ( $l ): ?string {
			return is_array( $l ) && is_numeric( $l['unit_price'] ?? null ) ? number_format( (float) $l['unit_price'], 4, '.', '' ) : null;
		};
		$words = static function ( $l ): array {   // its name and words, its name, its words
			list( $name, $sub ) = explode( "\n", self::key( $l, true ) );
			if ( '' === $name ) {   // the billing system may have words without a name: here they are its name
				list( $name, $sub ) = array( $sub, '' );
			}
			return array( 'whole' => $name . "\n" . $sub, 'name' => $name, 'sub' => $sub );
		};
		$there = array();
		foreach ( array( $was, (array) $paper ) as $as ) {
			foreach ( ZEST_Line_Edits::own_shape( array_values( $as ) ) as $k => $l ) {
				foreach ( $words( $l ) as $by => $w ) {
					$there[ $k ][ $by ][ $w ] = true;
				}
				$there[ $k ]['price'] = $there[ $k ]['price'] ?? ( $price( $l ) ?? '0.0000' );
			}
		}
		$wait = array();
		$at   = array_flip( array_keys( $lines ) );
		foreach ( $lines as $i => $l ) {
			if ( is_array( $l ) ) {
				unset( $lines[ $i ]['price_stands'] );
			}
			if ( null !== $price( $l ) ) {
				$wait[ $i ] = $words( $l ) + array( 'price' => $price( $l ) );
			}
		}
		$left = $there;
		$take = static function ( string $by, bool $same, bool $here = false ) use ( &$lines, &$wait, &$left, $at ): void {
			foreach ( $wait as $i => $w ) {
				$all = 'sub' === $by && '' === $w['sub'] ? array() : ( $here ? array_intersect_key( $left, array( $at[ $i ] => 1 ) ) : $left );
				if ( ! $same ) {   // one whose price is on another line of these comes last: that one may be it, with other words
					$there = array_column( $wait, 'price' );
					$its   = array_filter( $all, static function ( $t ) use ( $there ) { return in_array( $t['price'], $there, true ); } );
					$all   = array_diff_key( $all, $its ) + $its;
				}
				foreach ( $all as $k => $t ) {
					if ( ( '' === $by || isset( $t[ $by ][ $w[ $by ] ] ) ) && ( ! $same || $t['price'] === $w['price'] ) ) {
						unset( $left[ $k ], $wait[ $i ] );
						if ( $same ) {
							$lines[ $i ]['price_stands'] = true;
						}
						break;
					}
				}
			}
		};
		$take( 'whole', true, true );   // where it stood, so that no other of its name takes its price
		foreach ( array( 'whole', 'name', 'sub' ) as $by ) {
			$take( $by, true );
		}
		$take( 'whole', false );   // the same line at another price: nobody else has its place
		$take( 'name', false );
		$take( '', true );         // reworded
		foreach ( $wait as $i => $w ) {
			foreach ( $there as $t ) {
				if ( isset( $t['name'][ $w['name'] ] ) && $t['price'] === $w['price'] ) {
					$lines[ $i ]['price_stands'] = true;
				}
			}
		}
		return $lines;
	}

	/** The prices as they will be written, before anybody is shown them. */
	public static function house_prices( array $lines, array $was = array() ): array {
		$lines = self::stands( $lines, $was );
		foreach ( $lines as $i => $l ) {
			if ( ! is_array( $l ) || ! empty( $l['price_stands'] ) || ! empty( $l['is_metadata'] ) || ! is_numeric( $l['unit_price'] ?? null ) ) {   // (the business gave its own lines their price)
				continue;
			}
			$p = empty( $l['is_discount'] ) && class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::round_price( (float) $l['unit_price'] ) : (float) $l['unit_price'];
			$p = self::cents( $p );
			if ( $p !== (float) $l['unit_price'] ) {
				$lines[ $i ]['unit_price'] = $p;
			}
		}
		return $lines;
	}

	/** Does this business round its prices? */
	public static function rounds(): bool {
		return class_exists( 'ZDZ_Doc_Conventions' ) && (float) ZDZ_Doc_Conventions::get( 'rounding.price.increment', 0 ) > 0;
	}

	/** The lines of a new estimate, or of one they are put on ($was: as it stands), as they will be made. A business that rounds nothing gets them as they come. */
	public static function as_made( array $lines, array $was = array() ): array {
		return self::rounds() ? self::house_prices( $lines, $was ) : $lines;
	}

	/** as_made(), for lines that are saved now: from here on each price stands, also when the billing system gets them later. */
	public static function settled( array $lines, array $was = array() ): array {
		$lines = self::as_made( $lines, $was );
		foreach ( self::rounds() ? $lines : array() as $i => $l ) {
			if ( is_array( $l ) && is_numeric( $l['unit_price'] ?? null ) ) {
				$lines[ $i ]['price_stands'] = true;
			}
		}
		return $lines;
	}

	/** The lines of a new estimate with those the business puts on each of its papers (ZDZ_Doc_Conventions::house_lines()), at its own prices. */
	public static function with_house( array $lines ): array {
		$all = class_exists( 'ZDZ_Doc_Conventions' ) ? ZDZ_Doc_Conventions::house_lines( $lines ) : $lines;
		foreach ( self::rounds() ? $all : array() as $i => $l ) {
			if ( ! empty( $l['is_metadata'] ) ) {
				$all[ $i ]['price_stands'] = true;
			}
		}
		return $all;
	}

	/**
	 * Lines of an estimate that only this app has, changed by hand under "Edit lines": there a price is what somebody types, so
	 * it stands. $was: its lines before. One that was not touched and was never settled() stays as it is.
	 */
	public static function by_hand( array $lines, array $was ): array {
		if ( ! self::rounds() ) {
			return $lines;
		}
		$open = array_filter( $was, static function ( $l ) { return is_array( $l ) && empty( $l['price_stands'] ); } );
		foreach ( self::stands( $lines, $open ) as $i => $l ) {
			unset( $lines[ $i ]['price_stands'] );
			if ( empty( $l['price_stands'] ) ) {
				$lines[ $i ]['price_stands'] = true;
			}
		}
		return $lines;
	}

	/* ------------------------------------------------------------ what else a change is */

	/**
	 * What a change does beside what ZEST_Line_Edits::changed() finds, a sentence each: a note that only the team reads, and lines
	 * that stood there in another order.
	 *
	 * @param array $was the lines as they stand, with this app's notes
	 */
	public static function also( array $was, array $now ): array {
		$was  = array_values( array_filter( $was, 'is_array' ) );
		$now  = array_values( array_filter( $now, 'is_array' ) );
		$from = array();
		ZEST_Line_Edits::changed( $was, $now, $from );
		$note = static function ( $l ): string { return is_scalar( $l['notes'] ?? null ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $l['notes'] ) ) : ''; };
		$name = static function ( $l ): string { return self::short( '' !== trim( (string) ( $l['description'] ?? '' ) ) ? $l['description'] : ( $l['sub_description'] ?? '' ) ); };
		$out  = array();
		foreach ( ZEST_Sizes::notes_on_paper() ? array() : $now as $i => $l ) {
			if ( $note( $l ) !== ( isset( $from[ $i ] ) ? $note( $was[ $from[ $i ] ] ) : '' ) ) {
				/* translators: 1: line number, 2: what stands on it, 3: a note */
				$out[] = sprintf( __( 'Line %1$d (%2$s), note for the team: %3$s', 'zorderz' ), $i + 1, $name( $l ), '' !== $note( $l ) ? $note( $l ) : __( 'nothing', 'zorderz' ) );
			}
		}
		ksort( $from );
		$before = array_values( $from );
		sort( $before );
		$words = static function ( array $at ) use ( $was ): array { return array_map( static function ( $k ) use ( $was ) { return self::key( $was[ $k ], true ); }, array_values( $at ) ); };
		if ( $words( $from ) !== $words( $before ) ) {
			/* translators: %s: what stands on each line, in order */
			$out[] = sprintf( __( 'The lines stand in another order: %s.', 'zorderz' ), rtrim( implode( '; ', array_map( $name, $now ) ), '.' ) );
		}
		return $out;
	}

	/** What to say of the lines that the business puts on a new estimate, and that are not among these; '' when there are none. */
	public static function house_missing( array $lines ): string {
		$out = array();
		foreach ( class_exists( 'ZDZ_Doc_Conventions' ) && ! ZDZ_Doc_Conventions::never_priced( $lines ) ? ZDZ_Doc_Conventions::house_lines( $lines ) : array() as $l ) {
			if ( ! empty( $l['is_metadata'] ) && ! in_array( $l, $lines, true ) ) {
				/* translators: 1: what stands on a line, 2: its price */
				$out[] = 0.0 !== (float) $l['unit_price'] ? sprintf( __( '%1$s at %2$s', 'zorderz' ), $l['description'], ZEST_Line_Edits::money( $l['unit_price'] ) ) : rtrim( trim( $l['description'] ), '.' );
			}
		}
		/* translators: %s: a line with its price, or several */
		return $out ? sprintf( _n( 'Your estimates usually have this line too: %s. It is not on this one.', 'Your estimates usually have these lines too: %s. They are not on this one.', count( $out ), 'zorderz' ), implode( '; ', $out ) ) : '';
	}

	/* ------------------------------------------------------------ whose, and which */

	/** The customer as the Ai wrote them, under this app's own names, and nothing else: an id of a customer somewhere is no word of the person's. */
	public static function customer( $c ): array {
		$c    = is_array( $c ) ? array_change_key_case( $c ) : ( is_scalar( $c ) && ! is_bool( $c ) ? array( 'name' => $c ) : array() );
		$from = array( 'name' => array( 'name', 'customer_name', 'full_name' ), 'first_name' => array( 'first_name', 'firstname' ), 'last_name' => array( 'last_name', 'lastname' ), 'org' => array( 'org', 'company', 'organization', 'business' ),
			'email' => array( 'email', 'customer_email' ), 'phone' => array( 'phone', 'mobile', 'customer_phone' ), 'street' => array( 'street', 'address' ), 'city' => array( 'city', 'town' ), 'state' => array( 'state', 'province' ), 'zip' => array( 'zip', 'postal_code', 'postcode' ) );
		$out  = array();
		foreach ( $from as $to => $keys ) {
			foreach ( $keys as $k ) {
				if ( ! isset( $out[ $to ] ) && is_scalar( $c[ $k ] ?? null ) && ! is_bool( $c[ $k ] ) && '' !== trim( (string) $c[ $k ] ) ) {
					$out[ $to ] = trim( (string) preg_replace( '/\s+/u', ' ', (string) $c[ $k ] ) );
				}
			}
		}
		if ( isset( $out['name'] ) ) {   // the name that is shown is the name that is used
			unset( $out['first_name'], $out['last_name'] );
		} elseif ( isset( $out['first_name'] ) || isset( $out['last_name'] ) ) {
			$out['name'] = trim( ( $out['first_name'] ?? '' ) . ' ' . ( $out['last_name'] ?? '' ) );
		}
		if ( isset( $out['email'] ) ) {
			$out['email'] = ZEST_FreshBooks::clean_email( $out['email'] );
			$out          = '' === $out['email'] ? array_diff_key( $out, array( 'email' => 1 ) ) : $out;
		}
		return $out;
	}

	/** The numbers of the estimates an action names, in order, each once. */
	public static function numbers( array $payload ): array {
		$said = array();
		foreach ( array( 'estimate_number', 'estimate_num', 'estimatenumber', 'estimatenum', 'estimate_no', 'number', 'estimate' ) as $k ) {
			$v    = array_change_key_case( $payload )[ $k ] ?? null;
			$said = $said ? $said : array_values( array_filter( is_array( $v ) ? $v : array( $v ), static function ( $n ) { return is_scalar( $n ) && ! is_bool( $n ) && '' !== trim( (string) $n ); } ) );
		}
		$out = array();
		foreach ( $said as $n ) {
			foreach ( (array) preg_split( '/\s*(?:[,;&+]|\b(?:and|then)\b)\s*/iu', (string) $n, -1, PREG_SPLIT_NO_EMPTY ) as $one ) {
				$one = ZDZ_Doc_Number::bare( $one );
				if ( '' !== $one ) {
					$out += array( ZDZ_Doc_Number::key( $one ) => $one );
				}
			}
		}
		return array_values( $out );
	}

	/** The words that somebody may put in front of a number ("estimate 1042", "no. 1042"), taken off it. */
	public static function without_words( string $number ): string {
		return ZDZ_Doc_Number::bare( (string) preg_replace( '/^(?:(?:the|estimate|est|quote|number|num|no|nr)(?:[.:]*\s+#?|[.:]*#)\s*)+(?=\S*\p{N})/iu', '', trim( $number ) ) );
	}
}
