<?php
/**
 * ZDZ_LLM_Cover -- the private details an app holds in its own columns, covered before a call and put back after it.
 *
 * ZDZ_Private codes what it can recognise: the customers on the site's books, streets, phones and e-mails by their
 * shape. An app that asks about its own rows knows more than that: whose row it is. A name nobody has billed yet, or a
 * street written in a way no rule knows, is still in the row's own fields. So the app gives those fields here, and each of them
 * is replaced by "[private 1]", "[private 2]" ... wherever it stands in that row's words. A cover is plain words to the
 * coder and to the router, and means nothing outside this object: the words it stands for never leave the site.
 *
 *   $cover = new ZDZ_LLM_Cover( $product_words );
 *   $line  = $cover->hide( $words, array( 'first' => ..., 'last' => ..., 'phone' => ... ) );
 *   ... ZDZ_LLM_Road::ask( ..., array( 'cover' => $cover ) ) puts them back in the answer.
 *
 * WHAT IS COVERED, of the fields given (first, last, name, company, email, phone, street; each a text or a list):
 *   whole names in any order ("Morgan Example", "Example, Morgan", with a middle name), companies, e-mails, streets in any
 *   spacing, phones in any layout, and a last or a first name on its own, written with a capital. A name on its own that is
 *   also an everyday word, or one of the app's product words, stays: "Shelf, oak" in the row of a customer called Shelf is a
 *   shelf. One detail has one number everywhere, so a model can tell that two lines are about the same person.
 *
 * COMING BACK. A model may break a cover over a line, change its brackets or its capitals, or translate the word inside it:
 * show() reads those too. A number that was never given out stands for nobody ("a customer").
 *
 * One object per question. Pure: no log, no storage, no call.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_LLM_Cover {

	/** What a cover nobody gave out reads as (ZDZ_Private's word for the same). */
	const NOBODY = 'a customer';

	/** "private", as a model may write it back, its own letters apart included. */
	const WORDS = 'p\s*r\s*i\s*v\s*a\s*t\s*e|priv(?:é|ée|ado|ada|at|ato|ata|atni|atny)|privat[eě]|particulier|(?:私人|私有|个人)';

	/** What may stand between the parts of a cover: spaces, a line break (written out too), a mark of emphasis. */
	const GAP = '(?:\s|\\\\[nrt]|[*_`])*';

	/** @var array<int,string> number => the words it stands for */
	private $shown = array();
	/** @var array<string,int> the detail, made comparable => its number */
	private $numbers = array();
	/** @var array<string,true> words that stay when they stand alone */
	private $plain = array();
	/** @var array<string,array> patterns already built, by the fields they came from */
	private $built = array();

	/** @param string[] $plain words that are things and not people when they stand alone: an app's product words. */
	public function __construct( array $plain = array() ) {
		$this->plain = self::word_set( $plain );
	}

	/** The words of a list, lower case, each on its own; a plural and its singular both. */
	private static function word_set( array $list ): array {
		$out = array();
		foreach ( $list as $s ) {
			if ( ! is_scalar( $s ) ) {
				continue;
			}
			foreach ( (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( (string) $s, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
				$out[ $w ]                                = true;
				$out[ (string) preg_replace( '/s$/u', '', $w ) ] = true;
				$out[ $w . 's' ]                          = true;
			}
		}
		unset( $out[''], $out['s'] );
		return $out;
	}

	/** How many details have a cover. */
	public function count(): int {
		return count( $this->shown );
	}

	/* ================================================================== going out */

	/** $text with every detail of $who covered. Call it once on each stretch of words, before they are put together. */
	public function hide( string $text, array $who ): string {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		if ( 1 !== @preg_match( '//u', $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- broken bytes are what this asks about
			$text = function_exists( 'mb_scrub' ) ? (string) mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '', $text );
		}
		// a cover somebody typed is not one of ours: it must not come back as a person
		$text = (string) preg_replace( '/\[(\s*private\s*\d+\s*)\]/iu', '($1)', $text );
		foreach ( $this->patterns( $who ) as $p ) {
			$parts = preg_split( '/(\[private \d+\])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
			foreach ( $parts as $i => $part ) {
				if ( 1 === $i % 2 || '' === $part ) {
					continue;
				}
				$done = preg_replace_callback( $p[0], function ( $m ) use ( $p ) {
					return '[private ' . $this->number( $p[1], null === $p[2] ? $m[0] : $p[2] ) . ']';
				}, $part );
				if ( null === $done ) {
					$done = '[private ' . $this->number( 'w|' . md5( $part ), $part ) . ']';   // unread: the whole stretch is covered
				}
				$parts[ $i ] = $done;
			}
			$text = implode( '', $parts );
		}
		return $text;
	}

	private function number( string $key, string $words ): int {
		if ( ! isset( $this->numbers[ $key ] ) ) {
			$n                     = count( $this->shown ) + 1;
			$this->numbers[ $key ] = $n;
			$this->shown[ $n ]     = trim( $words );
		}
		return $this->numbers[ $key ];
	}

	/** The fields of $who as patterns, the longest detail first: [ pattern, key, the words it is put back as (null: as written) ]. */
	private function patterns( array $who ): array {
		$sig = md5( serialize( $who ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a key for this object's own memory, never stored or read back
		if ( isset( $this->built[ $sig ] ) ) {
			return $this->built[ $sig ];
		}
		$get = static function ( string $k ) use ( $who ): array {
			$out = array();
			foreach ( is_array( $who[ $k ] ?? null ) ? $who[ $k ] : array( $who[ $k ] ?? '' ) as $v ) {
				$v = is_scalar( $v ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) $v ) ) : '';
				if ( '' !== $v ) {
					$out[] = $v;
				}
			}
			return $out;
		};
		$out  = array();
		$word = static function ( string $s ): string {   // its words, whatever stands between them
			return implode( '[\s,]+', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, (array) preg_split( '/[\s,]+/u', $s, -1, PREG_SPLIT_NO_EMPTY ) ) );
		};
		foreach ( $get( 'email' ) as $v ) {
			$out[] = array( '/(?<![\p{L}\p{N}._%+\-])' . preg_quote( $v, '/' ) . '(?![\p{L}\p{N}\-])/iu', 'e|' . mb_strtolower( $v, 'UTF-8' ), $v );
		}
		foreach ( $get( 'street' ) as $v ) {
			if ( preg_match( '/\d/', $v ) && mb_strlen( $v, 'UTF-8' ) >= 5 ) {
				$out[] = array( '/(?<![\p{L}\p{N}])' . $word( $v ) . '(?![\p{L}\p{N}])/iu', 's|' . mb_strtolower( $v, 'UTF-8' ), $v );
			}
		}
		foreach ( $get( 'phone' ) as $v ) {
			$d = (string) preg_replace( '/\D+/', '', $v );
			if ( strlen( $d ) < 7 ) {
				continue;
			}
			$own   = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
			$gap   = '[\s().\/\-]{0,3}';
			$out[] = array( '/(?<!\d)(?:\+?\d{1,3}' . $gap . ')?\(?' . implode( $gap, str_split( $own ) ) . '(?!\d)/u', 'p|' . $own, $v );
			if ( strlen( $own ) > 7 ) {   // the same number without its area
				$out[] = array( '/(?<!\d)' . substr( $own, -7, 3 ) . '[\s.\-]' . substr( $own, -4 ) . '(?!\d)/u', 'p|' . $own, $v );
			}
		}
		$firsts = $get( 'first' );
		$lasts  = $get( 'last' );
		$whole  = array_merge( $get( 'name' ), $get( 'company' ) );
		$pairs  = array();
		foreach ( $firsts as $f ) {
			foreach ( $lasts as $l ) {
				$pairs[] = array( $f, $l );
			}
		}
		foreach ( $get( 'name' ) as $v ) {   // a whole name in one field: its first and its last word
			$w = (array) preg_split( '/[\s,]+/u', $v, -1, PREG_SPLIT_NO_EMPTY );
			if ( count( $w ) >= 2 && count( $w ) <= 4 && false === strpos( $v, ',' ) ) {
				$pairs[]  = array( (string) $w[0], (string) end( $w ) );
				$firsts[] = (string) $w[0];
				$lasts[]  = (string) end( $w );
			}
		}
		foreach ( $pairs as list( $f, $l ) ) {
			$full  = $f . ' ' . $l;
			$key   = 'n|' . mb_strtolower( $full, 'UTF-8' );
			$mid   = '(?:[\s]+\p{L}[\p{L}\'’.\-]*)?';
			$out[] = array( '/(?<![\p{L}\p{N}])' . $word( $f ) . $mid . '[\s,]+' . $word( $l ) . '(?![\p{L}\p{N}])/iu', $key, $full );
			$out[] = array( '/(?<![\p{L}\p{N}])' . $word( $l ) . '[\s,]+' . $word( $f ) . '(?![\p{L}\p{N}])/iu', $key, $full );
		}
		foreach ( $whole as $v ) {
			if ( mb_strlen( $v, 'UTF-8' ) >= 3 && ( false !== strpos( $v, ' ' ) || ! $this->stays( $v, false ) ) ) {
				$out[] = array( '/(?<![\p{L}\p{N}])' . $word( $v ) . '(?![\p{L}\p{N}])/iu', 'n|' . mb_strtolower( $v, 'UTF-8' ), $v );
			}
		}
		foreach ( array( array( $lasts, false ), array( $firsts, true ) ) as list( $list, $is_first ) ) {
			foreach ( array_unique( $list ) as $v ) {
				foreach ( (array) preg_split( '/\s*(?:&|\+|\/|\s(?:and|et|und|y|e)\s)\s*/iu', $v, -1, PREG_SPLIT_NO_EMPTY ) as $one ) {   // "Robin & Lee"
					if ( mb_strlen( $one, 'UTF-8' ) < 2 || $this->stays( $one, $is_first ) ) {
						continue;
					}
					$cap   = mb_strtoupper( mb_substr( $one, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_substr( $one, 1, null, 'UTF-8' );
					$up    = mb_strtoupper( $one, 'UTF-8' );
					$out[] = array( '/(?<![\p{L}\p{N}])(?:' . $word( $cap ) . '|' . $word( $up ) . ')(?=s?(?![\p{L}\p{N}]))/u', 'n|' . mb_strtolower( $one, 'UTF-8' ), $cap );
				}
			}
		}
		$this->built[ $sig ] = $out;
		return $out;
	}

	/** Is this name, on its own, better read as a word: an everyday one, or one of the app's product words? */
	private function stays( string $name, bool $is_first ): bool {
		$k = mb_strtolower( $name, 'UTF-8' );
		if ( isset( $this->plain[ $k ] ) || ctype_digit( $k ) ) {
			return true;
		}
		if ( ! class_exists( 'ZDZ_Private' ) ) {
			return false;
		}
		return isset( ZDZ_Private::common_words()[ $k ] ) || ( $is_first && in_array( $k, ZDZ_Private::PLAIN_FIRST, true ) );
	}

	/* ================================================================== coming back */

	private static function pattern(): string {
		return '/[\[(（【{]' . self::GAP . '(?:' . self::WORDS . ')' . self::GAP . '(?:#|№|n[°.o]\.?|nr\.?|:|-)?' . self::GAP . '(\d{1,4})' . self::GAP . '[\])）】}]/iu';
	}

	/**
	 * $text with each cover as the words it stands for.
	 *
	 * @param string $text   a model's answer.
	 * @param bool   $json   the text is JSON: the words are put back as they are written inside a JSON string.
	 * @param string $nobody what a number that was never given out reads as.
	 */
	public function show( string $text, bool $json = false, string $nobody = self::NOBODY ): string {
		return $this->back( $text, function ( int $n ) use ( $json, $nobody ): string {
			$words = $this->shown[ $n ] ?? $nobody;
			return $json ? self::in_json( $words ) : $words;
		} );
	}

	/** $text with each cover taken out, for words that must name nobody. */
	public function drop( string $text ): string {
		$text = $this->back( $text, static function (): string { return "\x01"; } );
		$text = (string) preg_replace( '/[ \t]*(?:\b(?:for|from|at|by|of|to|with)\b[ \t]*)?\x01(?:[\'’]s\b)?/iu', '', $text );
		$text = (string) preg_replace( array( '/[(\[][ \t]*[)\]]/u', '/[ \t]+([,.;:)])/u', '/([,;:])(?:[ \t]*[,;:])+/u', '/[ \t]{2,}/u' ), array( '', '$1', '$1', ' ' ), $text );
		$ends = '[ \t,;:\x{2013}\x{2014}\-]+';
		return trim( (string) preg_replace( array( '/^(\d+[.)])?' . $ends . '/mu', '/' . $ends . '$/mu' ), array( '$1 ', '' ), $text ) );
	}

	private function back( string $text, callable $each ): string {
		if ( '' === $text ) {
			return $text;
		}
		$out = preg_replace_callback( self::pattern(), static function ( $m ) use ( $each ) {
			return $each( (int) $m[1] );
		}, $text );
		return null === $out ? $text : $out;
	}

	/** Words as they are written inside a JSON string. */
	public static function in_json( string $words ): string {
		$j = json_encode( $words, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		return is_string( $j ) && strlen( $j ) >= 2 ? substr( $j, 1, -1 ) : $words;
	}
}
