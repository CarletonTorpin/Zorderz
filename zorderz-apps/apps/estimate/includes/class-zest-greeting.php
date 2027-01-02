<?php
/**
 * ZEST_Greeting - what a customer is called in "Hi ...,", out of the name that stands on the paper:
 *
 *   Riley Reed            Riley             The Millers          nobody by name: "Hi,"
 *   Mary Ann Brown        Mary Ann          Blue house           the same
 *   Mrs. Adeyemi           Mrs. Adeyemi       Oak Street Cafe      Oak Street Cafe
 *   Bob & Sue Miller      Bob & Sue         Reed, Riley          Riley
 *
 * A greeting without a name is right for everybody, and one with the wrong word is not: where it cannot be told, there is none. PURE.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Greeting {

	/** With one of these somebody is called by the surname. */
	const TITLE = '/\A(?:mr|mrs|ms|miss|mx|dr|doctor|prof|professor|rev|reverend|judge|captain|officer)\.?\z/iu';

	/** With one of these by what stands right behind it. */
	const CLOSE = '/\A(?:uncle|aunt|auntie|cousin|pastor|father|sister|brother|coach|grandma|grandpa|granny)\.?\z/iu';

	/** What somebody is, and not what they are called. */
	const IS = '/\A(?:neighbou?rs?|landlord|landlady|tenants?|renters?|customer|client|homeowner|owner|boss|guy|man|lady|woman|couple|family)\z/iu';

	/** Behind a name, and no part of it. */
	const BEHIND = '/,?\s+(?:jr|sr|ii|iii|iv|md|dds|dvm|phd|esq|cpa|rn)\.?\z/iu';

	/** Nobody else writes these behind a name than a company. */
	const COMPANY = '/,?\s+(?:llc|inc|incorporated|ltd|corp|corporation|llp|pllc)\.?\z/iu';

	/** The surname begins with it: "Van Der Berg", "De La Cruz". */
	const PART = '/\A(?i:van|von|de|del|della|di|da|dos|das|du|la|le|el|bin|ibn|ten|ter|san|santa|st|saint)\.?\z|\A(?:O[\'\x{2019}]|Mc)\p{Lu}/u';

	/** Two first names that are one. */
	const ONE = '/\A(?:mary (?:ann|anne|beth|ellen|grace|helen|jane|jean|jo|kate|kay|lee|lou|louise|lynn|margaret|pat|rose|sue)|anna (?:belle|beth|kate|grace|mae|lee|maria|marie|rose)|ana (?:clara|lucia|luisa|maria|paula|rosa|sofia)|(?:betty|bobbie|billie|donna|emma|jo|laura|linda|martha|norma|patty|peggy|ruth|sarah|terry) (?:ann|anne|beth|ellen|grace|jane|jean|jo|kate|kay|lou|lynn|mae|marie|rae|rose|sue)|(?:billy|bobby|jim|jimmy|john|johnny|joe|tommy) (?:bob|jack|joe|lee|paul|ray|wayne)|(?:jose|juan|luis|jorge|carlos|miguel|marco|victor|pedro) (?:angel|antonio|carlos|david|fernando|jose|luis|manuel|miguel|pablo)|(?:maria|rosa) (?:elena|fernanda|guadalupe|isabel|jose|luisa|teresa)|jean (?:claude|jacques|luc|marc|michel|paul|pierre))\z/iu';

	/** What they are called, or '' where the greeting goes without. */
	public static function name( string $name ): string {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return '';
		}
		$s    = trim( (string) preg_replace( array( '/\s*[(\[].*\z/su', '/\s+[\-\/\x{2013}\x{2014}]+\s+.*\z/su', '/\s+/u' ), array( '', '', ' ' ), $name ), ' ,;:' );   // "Riley Reed (back door)", "Riley Reed - fence"
		$firm = 1 === preg_match( self::COMPANY, $s );
		$s    = (string) preg_replace( array( self::COMPANY, self::BEHIND ), '', $s );
		if ( preg_match( '/\A([^,]+),\s*(.+)\z/u', $s, $m ) ) {
			$turn = false === strpos( $m[1], ' ' ) && self::first( $m[2] ) && ! ( self::first( $m[1] ) && preg_match( '/\s(?:&|and)\s/iu', $m[2] ) );
			$s    = $turn ? $m[2] . ' ' . $m[1] : $m[1];   // "Reed, Riley", and "Riley Reed, 14 Elm St, Fargo"
		}
		if ( '' === $s || 1 === preg_match( '/[\d@#]/u', $s ) ) {
			return '';
		}
		$w   = explode( ' ', $s );
		$the = count( $w ) > 1 && 'the' === strtolower( $w[0] );
		if ( $the ) {
			array_shift( $w );
		}
		if ( 1 === preg_match( '/\A(?:family|household|residence|home|house|place)\z/iu', (string) end( $w ) ) ) {
			$is = '';
		} elseif ( $firm || ( count( $w ) > 1 && self::a_firm( $w ) ) ) {
			$is = implode( ' ', $w );
		} elseif ( $the || 1 === preg_match( ZEST_Typed_Whose::FIRM, $s ) ) {
			$is = '';
		} else {
			$is = self::people( $w );
		}
		return mb_strlen( $is ) > 48 ? '' : self::written( $is, $name );
	}

	/** The same for the owner, who knows whom they call "Blue house". */
	public static function for_you( string $name ): string {
		$is = self::name( $name );
		return '' !== $is ? $is : trim( $name );
	}

	/** @param string[] $w */
	private static function people( array $w ): string {
		if ( 1 === preg_match( self::IS, $w[0] ) ) {   // "neighbor Bob"
			return count( $w ) > 1 && self::first( $w[1] ) ? $w[1] : '';
		}
		$and = array_keys( preg_grep( '/\A(?:&|\+|and)\z/iu', $w ) );
		$at  = $and && $and[0] > 0 && $and[0] < count( $w ) - 1 ? $and[0] : 0;
		if ( count( $w ) > 1 && 1 === preg_match( self::TITLE, $w[0] ) ) {
			return implode( ' ', array_slice( $w, 0, 1 === $at && count( $w ) > 3 && 1 === preg_match( self::TITLE, $w[2] ) ? 3 : 1 ) ) . ' ' . end( $w );   // "Mr. & Mrs. Miller"
		}
		if ( $at ) {
			$one = self::person( array_slice( $w, 0, $at ) );
			$two = self::person( array_slice( $w, $at + 1 ) );
			return '' !== $one && '' !== $two ? $one . ' ' . $w[ $at ] . ' ' . $two : ( 3 === count( $w ) ? implode( ' ', $w ) : '' );   // "Miller & Jones" stay as they are
		}
		return self::person( $w );
	}

	/** One person's name. @param string[] $w */
	private static function person( array $w ): string {
		if ( 1 === preg_match( self::CLOSE, $w[0] ) ) {
			return implode( ' ', array_slice( $w, 0, 2 ) );
		}
		if ( 1 === preg_match( '/\A(?:' . ZEST_Typed_Whose::KIN . ')\z/iu', $w[0] ) ) {
			return $w[0];
		}
		if ( 1 === preg_match( self::PART, $w[0] ) ) {
			return '';
		}
		if ( count( $w ) > 1 && mb_strlen( rtrim( $w[0], '.' ) ) < 2 ) {
			return implode( ' ', $w );   // "J. Miller"
		}
		if ( count( $w ) > 1 && 1 === preg_match( self::ONE, $w[0] . ' ' . $w[1] ) ) {
			return $w[0] . ' ' . $w[1];
		}
		if ( self::first( $w[0] ) ) {
			return $w[0];
		}
		$k = ZDZ_Private::norm( $w[0] );
		if ( ZDZ_Plain_Words::only_a_surname( $k ) ) {
			return count( $w ) > 1 ? implode( ' ', $w ) : '';   // nobody is greeted with the bare surname
		}
		return ! ZDZ_Plain_Words::is_listed( $k ) || ( count( $w ) > 1 && ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( (string) end( $w ) ) ) ) ? $w[0] : '';   // "Xiomara", "Sunny Miller", and not "Blue house"
	}

	private static function first( string $words ): bool {
		return '' !== $words && ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( (string) strtok( $words, ' ' ) ) );
	}

	/** @param string[] $w */
	private static function a_firm( array $w ): bool {
		return (bool) preg_grep( ZEST_Typed_Whose::FIRM, array_slice( $w, 1 ) ) || (bool) preg_grep( '/[\'\x{2019}]s\z/u', $w ) || 1 === preg_match( ZEST_Typed_Whose::TRADE, (string) end( $w ) )
			|| ( count( $w ) > 2 && 1 === preg_match( '/\A(?:sons?|daughters?|co|company)\.?\z/iu', (string) end( $w ) ) );   // "Sam's Club", "Miller & Sons"
	}

	/** "riley" and "RILEY" the way a name is written. */
	private static function written( string $is, string $name ): string {
		$loud = 1 === preg_match( '/\p{Lu}{4}/u', $is ) && 1 !== preg_match( '/\p{Ll}/u', $name );
		return $loud ? ZEST_Any_Words::capital( mb_strtolower( $is ) ) : ZEST_Any_Words::as_a_name( $is );
	}
}
