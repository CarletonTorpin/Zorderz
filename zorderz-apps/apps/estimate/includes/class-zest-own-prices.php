<?php
/**
 * ZEST_Own_Prices - what somebody who works alone wrote once, with its price, is known when they say it again.
 *
 * "Remember these prices for next time" fills their list with their own words (ZDZ_Setup::keep()). Nobody says a thing twice in the
 * same words, so what counts is what the words mean:
 *
 *   on the list               what they say next
 *   Fix fence                 fix the fence · fixing my fence · fix 2 fences
 *   Hang doors                hang a door · hang 3 doors · mow lawn 4 times
 *   Labor (per hour)          3 hours labor · labor 2.5 hrs · labor x 3 · 4 hours
 *                             labor · labor (per hour) $65         and nobody said how many: the page asks
 *   Mow lawn, Trim hedge      mow lawn trim hedge                  two things in one breath
 *
 * What says more than the list does is other work, and its price is asked for: "paint door frame" is no "Door", and "mow lawn and edge"
 * is no "Mow lawn". Whose words the list was made from does not matter to a team, or for what came with a setup file: those are found as
 * ever (ZEST_Catalog::match()).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Own_Prices {

	/** Words that change nothing: "fix the fence" is "Fix fence". */
	const SMALL = array( 'the', 'a', 'an', 'my', 'your', 'our', 'their', 'his', 'her', 'its', 'this', 'that', 'these', 'those', 'some', 'of', 'please' );

	/** More words than this in one breath are not cut into things of the list. */
	const LONG = 60;

	/** What is on the list: "unit|what it means" => the item's id, "=its name" => its id. */
	private static ?array $list = null;
	private static string $of   = '';

	/** Was this made from somebody's own words? */
	public static function own( array $item ): bool {
		return ! empty( $item['attributes']['own_words'] );
	}

	/** The id of what these words name, for ZEST_Typed_Estimate::read(), or ''. */
	public static function is( string $words ): string {
		$p = array( 'text' => $words, 'words' => $words, 'qty' => 1.0 );
		$k = self::said( $p );
		if ( ! $k && preg_match( '/\A\s*' . ZEST_Typed_Sums::unit() . '(?![\pL\d])\s*\S/iu', $words ) ) {
			$k = self::said( array( 'text' => '1 ' . $words ) + $p );   // "hours labor", without the number that stood before it
		}
		if ( $k ) {
			return (string) ( $k['item']['id'] ?? '' );
		}
		$is = ZEST_Catalog::match( $words );
		return is_array( $is ) && ! self::own( $is ) ? (string) ( $is['id'] ?? 'item' ) : '';
	}

	/**
	 * What a phrase of the reader means on this list: { item, qty, ask, name }, or null. ask: "hours", where the price is for one hour
	 * and nobody said how many. name: how they say it now ("hang a door"), or '' where only the list's own words are plain ("Labor (per hour)").
	 *
	 * @param array $p As ZEST_Typed_Estimate::phrase() says it.
	 */
	public static function said( array $p ): ?array {
		if ( ! self::all() || '' !== ( $p['off'] ?? '' ) || '' !== ( $p['one'] ?? '' ) ) {
			return null;
		}
		$words = (string) $p['words'];
		$text  = (string) $p['text'];
		$qty   = null === ( $p['qty'] ?? 1.0 ) ? 1.0 : (float) ( $p['qty'] ?? 1.0 );
		$whole = preg_match( '/\A(.*\S)\s+\(per ([a-z ]+)\)\s*\z/isu', $words, $m ) ? (string) ( self::all()[ '=' . self::low( $words ) ] ?? self::find( $m[1], self::unit( $m[2] ) ) ) : self::find( $words, '' );
		if ( '' === $whole && $m && in_array( self::unit( $m[2] ), array( 'hour', 'day' ), true ) && null === ( $p['price'] ?? null ) ) {
			$whole = self::find( $m[1], '' );   // "Labor $65", typed into the list by hand
		}
		if ( '' !== $whole ) {
			return self::its( $whole, $qty, 1.0 === $qty && 1 !== preg_match( '/(?<![\pL\d.,$])1(?![\pL\d.,])/u', $text ), $m ? '' : $words );
		}
		if ( $m || null !== ( $p['price'] ?? null ) || ! empty( $p['money'] ) || 1 === preg_match( '/\S\s*[+&]\s*\S|\s(?:and|plus)\s/iu', $text ) ) {
			return null;   // "labor 200" is all of it, and no hour; and in "materials and 3 hours mulch" the 3 is not for both
		}
		$bare = self::any( $words );
		if ( '' !== $bare && 1.0 !== $qty ) {
			return self::its( $bare, $qty );   // "labor x 3"
		}
		foreach ( self::counts( $text ) as list( $many, $unit, $word, $rest ) ) {
			$name = '';
			if ( '' === $unit ) {
				$id   = self::find( $rest, '' );
				$name = '' !== $id ? $rest : '';
				$id   = '' === $id ? self::any( $rest ) : $id;
			} elseif ( '' === self::sense( $rest ) ) {
				$id = self::only( $unit );   // "4 hours"
			} else {
				$id = self::find( $rest, $unit );
				$id = '' === $id ? self::find( $word . ' ' . $rest, '' ) : $id;   // "concrete 6 bags", where the list has "Bags of concrete"
				$id = '' === $id && in_array( $unit, array( 'hour', 'day' ), true ) ? self::find( $rest, '' ) : $id;   // "Labor $65", typed into the list by hand
			}
			if ( '' !== $id ) {
				return self::its( $id, $many, false, $name );
			}
		}
		if ( '' === $bare && preg_match( '/\A(.*\pL.*?)\s+(\d+(?:\.\d+)?)\z/su', $text, $n ) ) {
			$some = self::any( $n[1] );   // "labor 3"
			return '' !== $some && (float) $n[2] > 0 ? self::its( $some, (float) $n[2] ) : null;
		}
		return '' !== $bare ? self::its( $bare, 1.0, true ) : null;
	}

	/**
	 * "Mow lawn trim hedge Riley Reed": each thing of the list as it was said, and whose it is, where all of the words are one or the
	 * other. Else no things.
	 *
	 * @param ?callable $called ( string $words ): string, the name of somebody who is called so, or ''.
	 * @return array{things:string[],name:string}
	 */
	public static function apart( array $p, ?callable $called = null ): array {
		$out = array( 'things' => array(), 'name' => '' );
		$w   = '' === ( $p['off'] ?? '' ) && '' === ( $p['one'] ?? '' ) && empty( $p['money'] ) && self::all() ? (array) preg_split( '/\s+/u', trim( (string) $p['text'] ) ) : array();
		if ( count( $w ) > 1 && count( $w ) <= self::LONG && ! self::said( $p ) ) {
			$out['things'] = self::cut( $w, $called, $out['name'] );
		}
		return $out;
	}

	/** @param string[] $w @return string[] */
	private static function cut( array $w, ?callable $called, string &$name ): array {
		for ( $n = count( $w ) - 1; $n > 0; $n-- ) {
			$one  = implode( ' ', array_slice( $w, 0, $n ) );
			$rest = array_slice( $w, $n );
			$said = implode( ' ', $rest );
			$who  = $called && count( $rest ) < 5 && self::stands( $one, true ) ? (string) $called( $said ) : '';
			if ( '' !== $who ) {
				$name = $who;
				return array( self::unglued( $one ) );
			}
			if ( ! self::stands( $one, self::unglued( $said ) !== $said ) ) {   // "gate and trim the hedge"
				continue;
			}
			$after = self::stands( $said ) ? array( self::unglued( $said ) ) : self::cut( $rest, $called, $name );
			if ( $after ) {
				return array_merge( array( self::unglued( $one ) ), $after );
			}
		}
		return array();
	}

	/** Is this a thing of the list that can stand without a comma? One word alone does not: "door trim" is no door, and no trim. $alone: a name, or an "and", stands behind it. */
	private static function stands( string $words, bool $alone = false ): bool {
		$one = self::unglued( $words );
		return null !== self::said( ZEST_Typed_Estimate::phrase( $one ) ) && ( $alone || $one !== $words || 1 === preg_match( '/\d/', $one ) || false !== strpos( self::sense( $one ), ' ' ) );
	}

	/** "and trim the hedge", "fix the fence +" without what joins them to the next. */
	private static function unglued( string $words ): string {
		return (string) preg_replace( array( '/\A(?:(?:and|plus|then|also)\s+|[+&]\s*)+(?=\S)/iu', '/(?<=\S)(?:\s+(?:and|plus|then|also)|\s*[+&])+\s*\z/iu' ), '', $words );
	}

	/* ---- the list ---- */

	/** @return array{item:array,qty:float,ask:string,name:string} */
	private static function its( string $id, float $qty, bool $ask = false, string $name = '' ): ?array {
		$item = ZEST_Catalog::get( $id );
		if ( ! $item || $qty <= 0 ) {
			return null;
		}
		$unit = $ask && preg_match( '/\(per ([a-z ]+)\)\z/u', (string) ( $item['display_name'] ?? '' ), $m ) ? ( ZEST_Typed_Sums::BY_ITSELF[ $m[1] ] ?? '' ) : '';
		return array( 'item' => $item, 'qty' => $qty, 'ask' => strtolower( $unit ), 'name' => $name );
	}

	private static function all(): array {
		$items = class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'all' ) ? array_filter( (array) ZDZ_Item_Engine::all(), array( __CLASS__, 'own' ) ) : array();
		$now   = ZEST_Catalog::version() . implode( "\n", array_column( $items, 'display_name', 'id' ) );
		if ( null !== self::$list && self::$of === $now ) {
			return self::$list;
		}
		self::$of   = $now;
		self::$list = array();
		foreach ( $items as $item ) {
			$id    = (string) $item['id'];
			$names = array_map( static function ( $a ): string { return (string) ( is_array( $a ) ? ( $a['value'] ?? '' ) : $a ); }, (array) ( $item['aliases'] ?? array() ) );
			foreach ( array_merge( array( (string) $item['display_name'] ), $names ) as $name ) {
				$per  = preg_match( '/\A(.*\S)\s+\(per ([a-z ]+)\)\z/isu', $name, $m ) ? self::unit( $m[2] ) : '';
				$what = self::sense( '' !== $per ? $m[1] : $name );
				if ( '' === $what ) {
					continue;
				}
				self::$list += array( '=' . self::low( $name ) => $id, $per . '|' . $what => $id );
				if ( '' !== $per ) {
					self::$list                    += array( '*|' . $what => $id );
					self::$list[ 'per ' . $per ][ $id ] = $id;
				}
			}
		}
		return self::$list;
	}

	/** What has this name, or means it, and costs so much for one $unit ('' for what has its price as it is). */
	private static function find( string $words, string $unit ): string {
		$list = self::all();
		$what = self::sense( $words );
		return '' === $what ? '' : (string) ( $list[ '=' . self::low( $words ) . ( '' !== $unit ? ' (per ' . $unit . ')' : '' ) ] ?? $list[ $unit . '|' . $what ] ?? '' );
	}

	/** The same of what has its price by the hour, the foot, or the yard, whichever. */
	private static function any( string $words ): string {
		$what = self::sense( $words );
		return '' === $what ? '' : (string) ( self::all()[ '*|' . $what ] ?? '' );
	}

	/** The one thing that has its price by this unit, or '' where there are two. */
	private static function only( string $unit ): string {
		$has = self::all()[ 'per ' . $unit ] ?? array();
		return 1 === count( $has ) ? (string) reset( $has ) : '';
	}

	/* ---- words ---- */

	private static function low( string $words ): string {
		return mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $words ) ) );
	}

	/** The unit these letters mean: "hrs" is "hour". */
	private static function unit( string $word ): string {
		foreach ( ZEST_Typed_Sums::UNITS as $is => $one ) {
			if ( 1 === preg_match( '/\A(?:' . $is . ')\z/iu', trim( $word ) ) ) {
				return 'linear ft' === $one ? 'ft' : $one;
			}
		}
		return '';
	}

	/** What the words mean, whatever their order: "fixing the fences" and "fence fix" are one thing. */
	private static function sense( string $words ): string {
		$out = array();
		foreach ( (array) preg_split( '/[^\pL\pN.\/"\x{201D}\x{2033}]+/u', mb_strtolower( $words ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$w = trim( (string) $w, './' );
			if ( '' !== $w && ! in_array( $w, self::SMALL, true ) ) {
				$out[] = self::root( $w );
			}
		}
		sort( $out, SORT_STRING );
		return implode( ' ', $out );
	}

	/** One and several, doing and done: "shelves" and "shelf", "trimming" and "trim". Both sides go through here, so a root need be no word. */
	private static function root( string $w ): string {
		if ( strlen( $w ) < 4 || 1 === preg_match( '/\d/', $w ) ) {
			return $w;
		}
		foreach ( array( '/(?<=shel|hal|cal|wol|scar|lea|loa|thie)ves\z/u' => 'f', '/(?<=[^aeiou])ies\z/u' => 'y', '/(?<=ch|sh|ss|x|zz)es\z/u' => '', '/(?<=[^siu])s\z/u' => '' ) as $is => $to ) {
			$one = (string) preg_replace( $is, $to, $w );
			if ( $one !== $w ) {
				$w = $one;
				break;
			}
		}
		return (string) preg_replace( array( '/(?<=\pL{3})(?:ing|ed)\z/u', '/(?<=\pL{4})(?:ment|ation)\z/u', '/([bdgmnprt])\1\z/u', '/(?<=\pL{2})e\z/u' ), array( '', '', '$1', '' ), $w );
	}

	/** Each way in which these words say how many: array( how many, the unit or '', the word for it, the other words ). */
	public static function counts( string $text ): array {
		$out   = array();
		$clean = static function ( string $before, string $after ): string {
			$before = (string) preg_replace( '/\s*(?:(?<!\pL)(?:x|for|about|around)|[\x{D7}*(:\-])\s*\z/iu', '', $before );
			$after  = (string) preg_replace( '/\A\s*(?:(?:x|of|for|times|worth\s+of)(?!\pL)|[\x{D7}*):\-])\s*/iu', '', $after );
			return trim( (string) preg_replace( '/\s+/u', ' ', $before . ' ' . $after ) );
		};
		$n = '\d+(?:[.,]\d+)?|' . ZEST_Typed_Estimate::WORD_COUNT;
		if ( preg_match( '/(?<![\pL\d.,\/])(' . $n . '|half(?:\s+an?)?|an?)\s*(' . ZEST_Typed_Sums::unit() . ')(?![\pL\d])/iu', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$out[] = array( self::number( $m[1][0] ), self::unit( $m[2][0] ), $m[2][0], $clean( substr( $text, 0, (int) $m[0][1] ), substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) ) ) );
		}
		if ( preg_match( '/(?<![\pL\d.,\/])(' . $n . ')(?:x(?![\pL\d]))?(?![\pL\d.,\/])/iu', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			$before = substr( $text, 0, (int) $m[0][1] );
			$after  = substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) );
			$many   = self::number( $m[1][0] );
			// "fix fence 3" is no three fences: behind everything it counts only with an x or in brackets
			if ( floor( $many ) === $many && $many <= ZEST_Typed_Estimate::MOST_INSIDE && ( 1 === preg_match( '/\pL/u', $after ) || 1 === preg_match( '/(?:(?<!\pL)x|[\x{D7}*(])\s*\z/iu', $before ) || 'x' === substr( strtolower( $m[0][0] ), -1 ) ) && 1 !== preg_match( ZEST_Typed_Estimate::LABEL, rtrim( $before ) ) ) {
				$out[] = array( $many, '', '', $clean( $before, $after ) );
			}
		}
		return $out;
	}

	private static function number( string $n ): float {
		$n = strtolower( trim( $n ) );
		if ( 0 === strpos( $n, 'half' ) ) {
			return 0.5;
		}
		return (float) ( 'a' === $n || 'an' === $n ? 1 : ( ZEST_Typed_Estimate::WORDS[ (string) preg_replace( '/\s+/', ' ', $n ) ] ?? str_replace( ',', '.', $n ) ) );
	}
}
