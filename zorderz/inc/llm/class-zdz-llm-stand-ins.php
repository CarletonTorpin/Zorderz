<?php
/**
 * ZDZ_LLM_Stand_Ins: the words held back from one question to an outside Ai service, and what stands for each.
 *
 * ZDZ_Plain_Letter says which words of a text are known to be harmless; every other one becomes "[NAME-1]", "[WORD-2]",
 * "[PHONE-3]" ... here. The same word is the same stand-in everywhere in a question, so a model can tell that two lines are
 * about the same person, and a table of the business's own can still be matched with what somebody typed. The list of what
 * stands for what never leaves this object; the answer is read with the words put back.
 *
 * One stand-in is one word: "[NAME-1] [NAME-2]" is a first and a last name.
 *
 *   hide( $text, $opts )  a text as it may leave, or null when it must not. $opts: company (the business wrote it: only what is
 *                         known as somebody's, and what has the shape of a private detail, is held), plain (product words of
 *                         this question), sums (hold sums of money and long numbers too)
 *   show( $data, $json )  an answer with the words back, in every string of it
 *   NOTE                  what the model is told about them
 *
 * One object per question. No log, no storage, no call.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-zdz-plain-letter.php';

class ZDZ_LLM_Stand_Ins {

	/** What a model is told, after an app's own instructions. */
	const NOTE = "\n\nWords that may be a person's name, and unusual words, are replaced by stand-ins such as [NAME-1], [WORD-2], "
		. '[PHONE-3] or [ADDRESS-4]. One stand-in is one word, and the same stand-in is always the same word: [NAME-1] [NAME-2] side by '
		. 'side are a first and a last name. A WORD may be a name or only an unusual word; the sentence shows which. Wherever you would '
		. 'write that word, write its stand-in exactly as it is given, brackets included, inside quotes where the answer is JSON. '
		. 'Never guess what one stands for, and never write one you were not given.';

	/** First names that are words of their own in small letters, beside those the lists have. */
	const TWO_WORDS = array( 'amber', 'april', 'art', 'august', 'buck', 'bud', 'candy', 'chase', 'crystal', 'daisy', 'dale', 'dawn', 'dean', 'earnest', 'faith', 'gene', 'ginger', 'glen', 'grace', 'grant', 'heather', 'holly', 'iris', 'ivy', 'jack', 'joy', 'june', 'lane', 'march', 'mark', 'miles', 'misty', 'nick', 'olive', 'pat', 'pearl', 'penny', 'ray', 'rich', 'rob', 'rose', 'ruby', 'sandy', 'sue', 'violet', 'wade' );

	/** @var array<int,array{0:string,1:string}> number => [ kind, the word as it was written ] */
	private $shown = array();
	/** @var array<string,int> the word, made comparable => its number */
	private $numbers = array();
	/** @var int stand-ins of an answer that were never given out */
	private $unknown = 0;

	public function count(): int {
		return count( $this->shown );
	}

	/** How many stand-ins the answers named that were never given: the model made them up, and they were taken out. */
	public function unknown(): int {
		return $this->unknown;
	}

	private function mark( string $kind, string $words ): string {
		$key = mb_strtolower( $words, 'UTF-8' );
		$key = ZDZ_Plain_Words::is_listed( $key ) || in_array( $key, self::TWO_WORDS, true ) ? $words : $key; // "osric" and "Osric" are one; "a joy" and "Joy" are two
		if ( ! isset( $this->numbers[ $key ] ) ) {
			$n                       = count( $this->shown ) + 1;
			$this->numbers[ $key ]   = $n;
			$this->shown[ $n ]       = array( $kind, $words );
		}
		$n = $this->numbers[ $key ];
		if ( preg_match( '/^\p{Lu}\p{Ll}/u', $words ) && ! preg_match( '/^\p{Lu}\p{Ll}/u', $this->shown[ $n ][1] ) ) {
			$this->shown[ $n ][1] = $words; // "osric" was first, "Osric" is how it is written
		}
		return '[' . $this->shown[ $n ][0] . '-' . $n . ']';
	}

	/** A text as it may leave the site; null when there is nothing to look with, or the text could not be read: then nothing may be sent. */
	public function hide( string $text, array $opts = array() ): ?string {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		$put = function ( $kind, $words ) {
			return $this->mark( (string) $kind, (string) $words );
		};
		return ! empty( $opts['company'] )
			? ZDZ_Plain_Words::look( ZDZ_Plain_Letter::own_marks( $text, true ), $put, ! empty( $opts['sums'] ) )
			: ZDZ_Plain_Letter::hold( $text, $put, (array) ( $opts['plain'] ?? array() ), array(), ! empty( $opts['sums'] ) );
	}

	/**
	 * The stand-ins of an answer turned into the words they stand for, in every string of $data. One that was never given goes.
	 *
	 * @param bool $json $data is JSON as a text: the words are put back as they are written inside a JSON string.
	 */
	public function show( $data, bool $json = false ) {
		if ( is_array( $data ) ) {
			$out = array();
			foreach ( $data as $k => $v ) {
				$out[ is_string( $k ) ? $this->show( $k ) : $k ] = $this->show( $v, $json );
			}
			return $out;
		}
		if ( ! is_string( $data ) || '' === $data || ! $this->shown && ! preg_match( ZDZ_Plain_Letter::STAND_IN, $data ) ) {
			return $data;
		}
		$data = $json ? self::quoted( $data ) : $data;
		$one  = '(?i:name|word|email|phone|address|amount|link|number)[\s_\-\x{2010}-\x{2015}\x{2212}]?\d+';
		$data = (string) ( preg_replace( '/\[\s*(' . $one . '(?:\s*(?:[,;&\/]|\band\b)\s*' . $one . ')+)\s*\]/u', '$1', $data ) ?? $data ); // "[NAME-1, NAME-3]"
		$out  = preg_replace_callback( ZDZ_Plain_Letter::STAND_IN, function ( $m ) use ( $json ) {
			$n    = (int) ( ( $m[1] ?? '' ) . ( $m[3] ?? '' ) );
			$have = $this->shown[ $n ] ?? null;
			// nor does a name open to somebody's phone or street
			if ( null === $have || ( ! in_array( $have[0], array( 'NAME', 'WORD' ), true ) && preg_match( '/name|word/i', $m[0] ) ) ) {
				if ( '[' !== substr( ltrim( $m[0], '\\' ), 0, 1 ) ) {
					return $m[0]; // "word 3" of the answer's own
				}
				$this->unknown++;
				return '';
			}
			return ( $json ? ZDZ_LLM_Cover::in_json( $have[1] ) : $have[1] ) . ( $m[2] ?? '' );
		}, $data );
		$data = null === $out ? $data : $out;
		foreach ( $this->shown as $have ) { // "We love [NAME-1]." for "T.J.": one full stop is enough
			if ( '.' === substr( $have[1], -1 ) && false !== strpos( $data, $have[1] . '.' ) ) {
				$data = (string) preg_replace( '/(' . preg_quote( $have[1], '/' ) . ')\.(?!\.)/u', '$1', $data );
			}
		}
		return $data;
	}

	/** An answer that must name nobody: each stand-in as "[private]", for whoever takes those out. */
	public static function gone( string $text ): string {
		return (string) ( preg_replace_callback( ZDZ_Plain_Letter::STAND_IN, static function ( $m ) {
			return '[' === substr( ltrim( $m[0], '\\' ), 0, 1 ) ? '[private]' . ( $m[2] ?? '' ) : $m[0];
		}, $text ) ?? $text );
	}

	/** An answer whose stand-ins lost their quotes ("who": [NAME-1]) is no JSON: they get them back. Text inside quotes is left alone. */
	public static function quoted( string $json ): string {
		$kind = '(?:NAME|WORD|EMAIL|PHONE|ADDRESS|AMOUNT|LINK|NUMBER)';
		$mark = '\[' . $kind . '-\d+\]';
		$json = (string) ( preg_replace( '/\\\\(?=\[' . $kind . '-\d)|(?<=\d)\\\\(?=\])/', '', $json ) ?? $json ); // "\[NAME-1\]" is no JSON either
		$json = (string) ( preg_replace_callback( '/(:\s*(?=\[[^\[\]]*,))\[\s*(' . $kind . '-\d+(?:\s*,\s*' . $kind . '-\d+)*)\s*\]/', static function ( $m ) {
			return $m[1] . '["[' . implode( ']", "[', (array) preg_split( '/\s*,\s*/', $m[2] ) ) . ']"]';
		}, $json ) ?? $json );
		return (string) ( preg_replace( '/"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*FAIL)|([:\[,]\s*)(' . $mark . '(?:\s+' . $mark . ')*)(?=\s*[,\]}])/s', '$1"$2"', $json ) ?? $json );
	}
}
