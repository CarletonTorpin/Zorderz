<?php
/**
 * ZDZ_Private_Codes -- the code of a private detail as a model may write it back.
 *
 * A model is sent a code in place of a name, a phone number, an email address or a street (ZDZ_Private): ⟦c:812⟧ for a customer on
 * the books, ⟦e:…⟧ for anything else, the latter as a short handle of the router's (⟦e:k7x2q⟧). Most answers carry a code back as it was
 * given. Some put other brackets around it ([[c:812]], {{c:812}}, [c:812], (c:812)), write its brackets out (\u27e6c:812\u27e7), leave
 * the last one off, or leave both off (c:812). Read as ordinary words, that code would stand on a customer's paper where the name
 * belongs. This class is the one place that knows those forms.
 *
 *   read_back( text, c, e, take_out )  every code that WAS SENT ($c: ledger numbers, $e: sealed codes or handles) gets its own
 *                                      brackets again, whatever it wears. A code nobody sent is never turned into one: a made-up
 *                                      number would show some other customer's name. With take_out, one that plainly is a code
 *                                      reads "a customer" or "[private]" instead, as a made-up code in its own brackets does.
 *   in_words( text or list )           does a code stand in these words (a line, a note)?
 *   in_customer( fields )              the same for a customer's own fields, by name (name, phone, street ...): there a code counts
 *                                      without brackets too, for nothing else belongs in such a field.
 *   without( answer )                  an answer with the codes that could not be read taken out: a customer's field that has one is
 *                                      empty, so that a person fills it in.
 *   NOTE                               what a model is told about codes, by the router itself where an app does not say it.
 *
 * WHAT IS NOT A CODE. Ordinary words are left alone: "a/c: 12345", a cell phone written "c:5555550142", "Lamp [c: brass]", a size
 * after "c:". So without brackets of its own a code counts only when it was sent, or stands in a customer's field; in single square
 * brackets only with three digits or more; and the letters after "e:" only when they have a code's shape (shape()).
 *
 * Pure: reads nothing, keeps nothing, logs nothing.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Private_Codes {

	const OPEN  = '⟦';
	const CLOSE = '⟧';

	/** What a code stands for when nobody sent it, by its kind (ZDZ_Private's own words for the same). */
	const NOBODY = array( 'c' => 'a customer', 'e' => '[private]' );

	/**
	 * What a model is told. The two brackets are named by number, because any that is written in an instruction is made harmless
	 * before it leaves (ZDZ_Private::defuse()): "double square brackets" would then be what the model sees, and what it writes.
	 */
	const NOTE = "Private details in this text are replaced by codes. A code starts with c: or e: and stands between two special characters, Unicode U+27E6 before it and U+27E7 after it. It stands for one customer's name, phone number, email address or street; the same code is always the same detail.\n"
		. "- Wherever you would write that detail, copy its code exactly, character for character, both special characters included.\n"
		. "- Never write those two characters as ordinary square brackets, and never leave them out.\n"
		. '- Never guess what a code stands for, never change one, and never write a code that was not given to you.';

	/** How an instruction that tells about the two brackets itself is known. */
	const NOTE_MARK = 'U+27E6';

	/** Brackets that only a code wears: its own, their look-alikes, doubled ones, and its own written out. */
	const OPENS = '⟦|〚|【|〖|⟪|\[\[|\{\{|［［|\\\\+u27[eE]6|&#(?:[xX]27[eE]6|10214);';
	const SHUTS = '⟧|〛|】|〗|⟫|\]|\}|］|\\\\+u27[eE]7|&#(?:[xX]27[eE]7|10215);';

	/** What may stand between the characters of a code that was broken over a line: space, a line end (written out too), emphasis. */
	const GAP = '(?:[\s*`]|\\\\[nrt])*+';

	/** The letters and digits of a sealed code or a handle. */
	const LETTERS = '[A-Za-z0-9_\-]{5,400}+';

	/** A code in its own brackets, whole: never looked into. */
	const WHOLE = '/(⟦[ce]:[A-Za-z0-9_\-]*⟧)/u';

	/**
	 * Is this what stands inside an e: code? A sealed one is long; a handle has five characters, the last of which checks the others.
	 */
	public static function shape( string $in ): bool {
		if ( 1 !== preg_match( '/^[A-Za-z0-9_\-]+$/D', $in ) ) {
			return false;
		}
		if ( strlen( $in ) >= 40 ) {
			return true;
		}
		return class_exists( 'ZDZ_Core_LLM' ) && ZDZ_Core_LLM::handle_ok( strtolower( $in ) );
	}

	/* ================================================================== an answer, read back */

	/**
	 * @param string   $text     what a model wrote
	 * @param int[]    $c        the ledger numbers this very call sent
	 * @param string[] $e        the sealed codes, or the handles, this very call sent
	 * @param bool     $take_out one that was not sent, and plainly is a code, reads "a customer" or "[private]"
	 */
	public static function read_back( string $text, array $c, array $e, bool $take_out = false ): string {
		if ( false === strpos( $text, ':' ) ) {
			return $text;
		}
		$c = array_fill_keys( array_map( 'intval', $c ), true );
		$e = array_fill_keys( array_map( 'strval', $e ), true );
		$parts = preg_split( self::WHOLE, $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		if ( ! is_array( $parts ) ) {
			return $text;   // broken bytes: nothing here can be read
		}
		foreach ( $parts as $i => $p ) {
			if ( 1 === $i % 2 || false === strpos( $p, ':' ) ) {
				continue;
			}
			$done = preg_replace_callback( self::dressed(), static function ( $m ) use ( $c, $e, $take_out ) {
				$kind = strtolower( $m[2] );
				$id   = (string) preg_replace( '/[\s*`]+|\\\\[nrt]/u', '', $m[3] );
				if ( 'c' === $kind && ctype_digit( $id ) && strlen( $id ) <= 18 ) {
					if ( isset( $c[ (int) $id ] ) ) {
						return self::OPEN . 'c:' . (int) $id . self::CLOSE;
					}
					$is_code = '' !== $m[1] && ( self::own_opening( $m[1] ) || ( strlen( $id ) >= 3 && false !== strpos( '[{［', $m[1] ) ) );
					return $take_out && $is_code ? self::NOBODY['c'] : $m[0];
				}
				if ( 'e' === $kind ) {
					foreach ( array( $id, strtolower( $id ) ) as $as ) {
						if ( isset( $e[ $as ] ) ) {
							return self::OPEN . 'e:' . $as . self::CLOSE;
						}
					}
					$is_code = '' !== $m[1] && ( self::own_opening( $m[1] ) || false !== strpos( '[{［', $m[1] ) ) && self::shape( $id ) && ! preg_match( '/\s/u', trim( $m[3] ) );
					return $take_out && $is_code ? self::NOBODY['e'] : $m[0];
				}
				return $m[0];
			}, $p );
			$parts[ $i ] = is_string( $done ) ? $done : $p;
		}
		return implode( '', $parts );
	}

	private static function own_opening( string $open ): bool {
		return 1 === preg_match( '/^(?:' . self::OPENS . ')$/Du', $open );
	}

	/**
	 * Every way a code may be written: 1 the opening bracket ('' for none), 2 its kind, 3 what stands inside. In order: in brackets
	 * of its own, closed, perhaps broken over a line; the same without the last bracket; in one ordinary pair; bare. A bare one
	 * never begins inside a word, a path, a number or an address ("a/c:812"), and is not the start of a phone number or of a size.
	 */
	private static function dressed(): string {
		static $re = null;
		if ( null === $re ) {
			$g  = self::GAP;
			$re = '/(?|'
				. '(' . self::OPENS . ')' . $g . '([ceCE])' . $g . ':' . $g . '((?:[A-Za-z0-9_\-]' . $g . '){1,400}+)(?:' . self::SHUTS . '){1,2}'
				. '|(' . self::OPENS . ')\s*([ceCE])\s*:\s*(\d{1,18}+(?![A-Za-z0-9_\-])|' . self::LETTERS . ')'
				. '|([\[{(<⟨［「«])\s*([ceCE]):\s*(\d{1,18}+|' . self::LETTERS . ')\s*(?:' . self::SHUTS . '|[)>⟩」»]){1,2}'
				. '|()(?:(?<![\p{L}\p{N}\/&_.@+\-])|(?<=\\\\n)|(?<=\\\\r)|(?<=\\\\t))([ceCE]):(\d{1,18}+|\s{1,2}\d{4,18}+|' . self::LETTERS . ')'
				. '(?![\p{L}\p{N}_]|[.,:\/\-]\d|\s?[x×]\s?\d|\s?\(?\d{3}\)?[\s.\-]?\d{4})(?:\s*(?:⟧|〛|\]\]|\\\\+u27[eE]7))?'
				. ')/u';
		}
		return $re;
	}

	/* ================================================================== is there a code in what is about to be saved? */

	/** A code in any words: in brackets of its own (closed or not), or in ordinary ones when what is inside can be nothing else. */
	private static function words_re(): string {
		return '/[⟦〚]\s*[ceCE]\s*:\s*[A-Za-z0-9_\-]*(?:\s*[⟧〛])?|[⟦⟧]'
			. '|(?:' . self::OPENS . ')\s*(?:[cC]:\s*\d{1,18}|[eE]:\s*(?<e>' . self::LETTERS . '))(?:\s*(?:' . self::SHUTS . '){1,2})?'
			. '|[\[{［]\s*[cC]:\s*\d{3,18}\s*(?:' . self::SHUTS . '){1,2}'
			. '|[\[{［]\s*[eE]:\s*(?<f>' . self::LETTERS . ')\s*(?:' . self::SHUTS . '){1,2}'
			. '|\[private(?:\s+\d{1,4})?\]/u';
	}

	/** In a customer's own field also: anything after "c:" or "e:" in brackets of a code's own; no brackets, with nothing between ("c:812"), or when it is all there is ("c: 812"). */
	private static function field_re(): string {
		return '/(?:' . self::OPENS . ')\s*[ceCE]\s*:.*$'
			. '|(?<![A-Za-z0-9\/])(?:[cC]:\d{3,18}+|[eE]:(?<e>' . self::LETTERS . '))(?![A-Za-z0-9@.])'
			. '|^\s*+(?:[(<]\s*+)?(?:[cC]:\s*+\d{3,18}+|[eE]:\s*+(?<f>' . self::LETTERS . '))\s*+(?:[)>]\s*+)?$/u';
	}

	/** $v with every code in it cut out. $field: the customer's field it is, '' for any other words. */
	private static function cut( string $v, string $field ): string {
		if ( false === strpos( $v, ':' ) && ! preg_match( '/[⟦⟧]|\[private/u', $v ) ) {
			return $v;
		}
		$cut = static function ( $m ) {
			$e = ( $m['e'] ?? '' ) . ( $m['f'] ?? '' );
			return '' !== $e && ! self::shape( $e ) ? $m[0] : '';
		};
		$out = (string) ( preg_replace_callback( self::words_re(), $cut, $v ) ?? $v );
		if ( '' !== $field ) {
			$phone = 1 === preg_match( '/phone|mobile|cell/i', $field );   // "c:5555550142": a cell phone, as people write one
			$out   = (string) ( preg_replace_callback( self::field_re(), static function ( $m ) use ( $cut, $phone ) {
				return $phone && 1 === preg_match( '/^\W*c:/i', $m[0] ) ? $m[0] : $cut( $m );
			}, $out ) ?? $out );
		}
		return $out;
	}

	/** Does a code stand in these words? A text, or a list of them, however deep. */
	public static function in_words( $v ): bool {
		if ( is_array( $v ) ) {
			foreach ( $v as $x ) {
				if ( self::in_words( $x ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $v ) && self::cut( $v, '' ) !== $v;
	}

	/** Does a code stand in one of a customer's own fields? [ field => text ]. */
	public static function in_customer( array $fields, string $under = '' ): bool {
		foreach ( $fields as $k => $x ) {
			$name = is_string( $k ) ? $k : $under;
			if ( is_array( $x ) ? self::in_customer( $x, $name ) : ( is_string( $x ) && self::cut( $x, '' !== $name ? $name : 'name' ) !== $x ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An answer without the codes that could not be read. A field of a customer (whatever stands under a key that begins with
	 * "customer") that has one, or that only says what a code for nobody reads as, is empty; from any other words the code is taken
	 * out.
	 */
	public static function without( $v, bool $customer = false, string $field = '' ) {
		if ( is_array( $v ) ) {
			foreach ( $v as $k => $x ) {
				$v[ $k ] = self::without( $x, $customer || 0 === strpos( (string) $k, 'customer' ), is_string( $k ) ? $k : $field );
			}
			return $v;
		}
		if ( ! is_string( $v ) ) {
			return $v;
		}
		if ( $customer ) {
			$said = strtolower( trim( $v ) );
			return in_array( $said, self::NOBODY, true ) || self::cut( $v, '' !== $field ? $field : 'name' ) !== $v ? '' : $v;
		}
		$out = self::cut( $v, '' );
		return $out === $v ? $v : trim( (string) preg_replace( '/[ \t]{2,}/', ' ', $out ) );
	}
}
