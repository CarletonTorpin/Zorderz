<?php
/**
 * ZKV_Words - a document's words, made ready for whoever reads them: the Ai that files a document, and the chat.
 *
 * Every question goes through the platform's coder (ZDZ_Private), which puts a code in the place of a customer's name,
 * phone, e-mail, street, and gate code. It knows such a detail only when it stands there whole, and it takes a few things
 * for a detail that are none:
 *
 *   - a name over the end of a line, or at the end of a piece cut out of a longer text, is half a name on either side:
 *     lines are joined, and the words beside a cut stay behind (cut());
 *   - the price that ends one row and the words that begin the next read like a house number and a street ("330" and "Tennis
 *     Court"), and three or four prices in a row like a phone number: the rows of a table stay on lines of their own, with
 *     a bar behind the number, and a bar goes between such prices;
 *   - in a price list a price behind the word door or gate reads like the code of one: a bar there too. A price that was cut
 *     out for a code is gone, and then the next one is read for it.
 *
 * Nothing is taken out here and no price is changed: a bar is all that is added. A real code ("gate code 4821") is left to
 * the coder.
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

class ZKV_Words {

	/** @var object|null the coder in place of the site's (the suites) */
	public static $coder = null;

	/** One number of a table: "$1,250.00", "330"; "12x24" is none. */
	const NUMBER = '[$€£¥]?\d[\d.,]*(?:\s?[€£¥%])?';

	/** What a row may say behind its numbers. */
	const PER = '(?:\s*(?:each|ea|per\s+\p{L}{1,12}|pcs?|net|\/\s?\p{L}{1,8})\.?)?';

	/** Street words that are nothing else. "Circle", "Drive", or "Court" can be a product's word too. */
	const ROADS = 'st|street|ave|avenue|rd|road|ln|lane|blvd|boulevard|pkwy|parkway|hwy|highway|str|stra(?:ß|ss)e|weg|platz|allee|rue|calle|via|avenida|camino|paseo|piazza|viale|corso|rua';

	/** Words that say where: a number behind one of them is a house's. */
	const PLACE = 'at|to|from|near|behind|address|addr|site|location|located|lives?|living|house|home|job|visit|for|of|in|on';

	/** Words of a sentence, which no row of a table has before its numbers. */
	const SAYS = 'the|is|are|was|were|be|you|we|he|she|they|it|i|please|then|when|opens?|bring|brought|sold|spoke|call|called|ask';

	/** Scripts written without blanks between the words: there the characters count. */
	const NO_BLANKS = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}\p{Tibetan}ー';

	private static function coder() {
		try {
			$c = null !== self::$coder ? self::$coder : ( class_exists( 'ZDZ_Private' ) && class_exists( 'ZDZ_Core_LLM' ) ? ZDZ_Private::for( ZDZ_Core_LLM::CODER ) : null );
			return is_object( $c ) && method_exists( $c, 'encode' ) ? $c : null;
		} catch ( \Throwable $e ) {
			return null;   // without a coder nothing leaves (ZDZ_LLM_Road)
		}
	}

	/** The text as the coder leaves it, every code the same. */
	private static function coded( string $s ): string {
		$c = self::coder();
		return $c ? trim( (string) preg_replace( array( '/⟦[ce]:[^⟧]*⟧/u', '/\s+/u' ), array( '⟦⟧', ' ' ), (string) $c->encode( $s ) ) ) : $s;
	}

	/**
	 * A document's words, or a piece of them, as a reader gets them.
	 *
	 * @param string $text   as the file has them.
	 * @param bool   $prices a document that is a source for prices: its numbers are prices where they can be.
	 * @param bool   $before something was cut off before it.
	 * @param bool   $after  something was cut off behind it.
	 */
	public static function ready( string $text, bool $prices = false, bool $before = false, bool $after = false ): string {
		$text = self::plain( $text );
		if ( $before || $after ) { $text = self::cut( $text, $before, $after ); }
		$text = str_replace( "\t", ' ', self::lines( $text, $prices ) );
		$text = implode( "\n", array_map( static function ( $l ) use ( $prices ) { return self::numbers( $l, $prices ); }, explode( "\n", $text ) ) );
		return $prices ? self::no_code( $text ) : $text;
	}

	/** One alphabet, one kind of line's end and of blank, and nothing in a word that cannot be seen. A tab stays until the rows are found. */
	private static function plain( string $text ): string {
		$text = class_exists( 'ZKV_File_Text' ) ? ZKV_File_Text::utf8( $text ) : $text;
		$text = (string) preg_replace( array( '/[\x{00AD}\x{200B}\x{2060}\x{FEFF}]+/u', '/\r\n?|\x{0085}|\x{2028}|\x{2029}/u', '/[^\S\n]*\t[^\S\n]*/u', '/[^\S\n\t]+|\p{Zs}+/u' ), array( '', "\n", "\t", ' ' ), $text );
		return trim( (string) preg_replace( '/[ \t]?\n[ \t\n]*/', "\n", $text ) );
	}

	/**
	 * A file's name as words, its ending by itself ("LetterToAlexExample_2026.pdf" -> "Letter To Alex Example 2026 .pdf"), so
	 * that a customer's name in it is seen for one and coded. What the coder knows only whole stays whole: an e-mail address, a
	 * number or a date with its dashes, and a surname that looks like two words written together ("DeExample").
	 */
	public static function file_name( string $name ): string {
		$name = trim( class_exists( 'ZKV_File_Text' ) ? ZKV_File_Text::utf8( $name ) : $name );
		$end  = preg_match( '/^(.+)(\.[A-Za-z0-9]{1,5})$/us', $name, $m ) ? $m[2] : '';
		$stem = str_replace( '%20', ' ', '' !== $end ? $m[1] : $name );
		$out  = array();
		foreach ( (array) preg_split( '/([\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+)/u', $stem, -1, PREG_SPLIT_DELIM_CAPTURE ) as $i => $s ) {
			if ( 1 === $i % 2 ) { $out[] = ' ' . $s . ' '; continue; }   // an e-mail address
			$s = (string) preg_replace( '/_+|(?<=[\p{L}\p{N}])\++|(?<=\p{L})[.-]+(?=[\p{L}\s]|$)|(?<=\p{L})[.-]+(?=\p{N})|(?<=\p{N})-+(?=\p{L})/u', ' ', $s );
			$s = (string) preg_replace_callback( '/\p{L}*\p{Ll}\p{Lu}\p{L}*/u', array( __CLASS__, 'two_words' ), $s );
			$s = (string) preg_replace( '/(?<![\p{L}\'’])([OD])(?=\p{Lu}\p{Ll})/u', '$1\'', $s );   // WordPress takes the apostrophe out of a file's name
			$out[] = (string) preg_replace( '/(?<=\p{Ll}{2})(?=\d{2})|(?<=\d{4})(?=\p{L}{3})/u', ' ', $s );
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', trim( implode( '', $out ) ) . ' ' . $end ) );
	}

	/** "AlexExample" as two words, "DeExample" as one where a customer is called so. */
	private static function two_words( array $m ): string {
		$c     = self::coder();
		$known = $c && is_callable( array( $c, 'index' ) ) ? (array) ( $c->index()['surname'] ?? array() ) : array();
		$w     = (array) preg_split( '/(?<=\p{L}\p{Ll})(?<!Mc)(?<!Mac)(?=\p{Lu}\p{Ll})/u', $m[0] );
		$out   = array();
		while ( $w ) {
			$one = (string) array_shift( $w );
			if ( $w && $known && isset( $known[ ZDZ_Private::norm( $one . $w[0] ) ] ) ) { $one .= array_shift( $w ); }
			$out[] = $one;
		}
		return implode( ' ', $out );
	}

	/* ------------------------------------------------------------------ rows */

	/** What a line is: 'n' numbers alone, 'r' a row (words, then its numbers), 'd' a row with a sign between its cells, 'w' a few words (a cell), '' a sentence or anything else. */
	private static function kind( string $line ): string {
		static $seen = array();
		if ( ! isset( $seen[ $line ] ) ) {
			$seen  = count( $seen ) > 2000 ? array() : $seen;
			$cells = '(?:' . self::NUMBER . self::PER . '[\s|;:=·-]*)+';
			$kind  = '';
			if ( strlen( $line ) > 200 ) {
				$kind = '';
			} elseif ( preg_match( '/^[|\s]*' . $cells . '$/iu', $line ) ) {
				$kind = 'n';
			} elseif ( ! preg_match( '/[.!?;]\s+\S|[.!?]$|@/u', $line ) || preg_match( '/' . self::PER . '$/iu', $line ) && ! preg_match( '/[!?;]\s|@/u', $line ) ) {
				if ( preg_match( '/^(?=.*\p{L})(.{1,100}?)[\s|:=·.-]+' . $cells . '$/iu', $line, $m ) && preg_match_all( '/\p{L}[\p{L}\'’]*/u', $m[1] ) <= 8 && ! preg_match( '/\b(?:' . self::SAYS . ')\b/iu', $m[1] ) ) {
					$kind = 'r';
				} elseif ( preg_match( '/^\P{N}+$/u', $line ) && preg_match_all( '/\S+/u', $line ) <= 5 ) {
					$kind = 'w';
				}
			}
			$seen[ $line ] = in_array( $kind, array( '', 'w' ), true ) && self::has_cells( $line ) ? 'd' : $kind;
		}
		return $seen[ $line ];
	}

	/** Do signs keep the cells of this line apart, as in the row of a CSV file ("A1001;Brass lamp;12,50;pc")? A tab, a bar, a semicolon, or a comma with no blank behind it, twice or more. */
	private static function has_cells( string $line ): bool {
		if ( strlen( $line ) > 8000 ) { return false; }
		if ( substr_count( $line, "\t" ) > 1 || substr_count( $line, '|' ) > 1 ) { return true; }
		$bare = (string) preg_replace( array( '/"(?:[^"]|"")*"/', '/(?<![\d,])\d{1,3}(?:,\d{3})+(?![\d,])/' ), '0', $line );   // what stands in quotes, and 1,250,000
		foreach ( array( ';', ',' ) as $sign ) {
			$tight = (int) preg_match_all( '/' . $sign . '(?=\S|$)/u', $bare );
			if ( $tight > 1 && $tight > substr_count( $bare, $sign . ' ' ) ) { return true; }
		}
		return false;
	}

	/**
	 * The lines of a text joined to one, so that a name or an address over a line's end stands whole; but where three rows or
	 * more follow one another (two in a price list), each keeps its own line, and a bar stands behind its last number.
	 */
	public static function lines( string $text, bool $prices = false ): string {
		$row  = (array) preg_split( '/\n/', $text );
		$n    = count( $row );
		$kind = array_map( array( __CLASS__, 'kind' ), $row );
		$in   = array();   // line => it stands in a table
		for ( $i = 0; $i < $n; $i = $j + 1 ) {
			for ( $j = $i, $with = 0; $j < $n && '' !== $kind[ $j ]; $j++ ) { $with += 'w' === $kind[ $j ] ? 0 : 1; }
			if ( $with >= ( $prices ? 2 : 3 ) ) {
				for ( $k = $i; $k < $j; $k++ ) { $in[ $k ] = true; }
			}
		}
		$out = (string) $row[0];
		for ( $i = 1; $i < $n; $i++ ) {
			if ( isset( $in[ $i - 1 ], $in[ $i ] ) && 'w' === $kind[ $i - 1 ] && in_array( $kind[ $i ], array( 'r', 'd' ), true ) && ! self::splits( $row[ $i - 1 ], $row[ $i ] ) ) {
				$out .= "\n" . $row[ $i ];   // a heading over a row, and no first name over its last
				continue;
			}
			$apart = isset( $in[ $i - 1 ], $in[ $i ] ) && 'w' !== $kind[ $i - 1 ]
				&& ( array( 'd', 'd' ) === array( $kind[ $i - 1 ], $kind[ $i ] ) || ! self::one_address( str_replace( "\n", ' ', mb_strcut( $out, max( 0, strlen( $out ) - 200 ), null, 'UTF-8' ) ), implode( ' ', array_slice( $row, $i, 4 ) ), $row[ $i ] ) );
			$out  .= $apart ? ( '|' === substr( rtrim( $out ), -1 ) ? "\n" : " |\n" ) . $row[ $i ] : ' ' . $row[ $i ];
		}
		return $out;
	}

	/**
	 * Do the number at the end of what was read and the words behind it make an address? Where it cannot be told, they do.
	 *
	 * @param string $read what stands before the line's end.
	 * @param string $then the next lines, as one.
	 * @param string $next the next line alone.
	 */
	private static function one_address( string $read, string $then, string $next ): bool {
		if ( ! preg_match( '/^(.*?)(\d{1,6})\s*$/u', $read, $a ) || ! preg_match( '/^\p{L}/u', $then ) ) { return false; }
		$words = implode( ' ', array_slice( (array) preg_split( '/\s+/u', $then ), 0, 7 ) );
		if ( 0 !== strpos( self::coded( $a[2] . ' ' . $words ), '⟦⟧' ) ) { return false; }   // the coder sees no street in it
		return 1 === preg_match( '/(?:^|[\s(,;:])(?:' . self::PLACE . ')\b[\s:.#-]*$/iu', $a[1] )
			|| 1 !== preg_match( '/^(\p{L}[^\d]*?)[\s|:=·.-]+' . self::NUMBER . '(?:[\s|]+' . self::NUMBER . ')*' . self::PER . '$/iu', $next, $b )
			|| 1 === preg_match( '/\b(?:' . self::ROADS . ')\b/iu', $b[1] );
	}

	/* ------------------------------------------------------------------ numbers beside one another */

	/** One line with a bar between prices that the coder would take for a phone number, and in a price list for the code of a door. */
	private static function numbers( string $line, bool $prices ): string {
		$row = $prices && in_array( self::kind( $line ), array( 'n', 'r' ), true );
		$out = preg_replace_callback( '/(?<![\d.,\/+()x×-])(?:[$€£¥]?\d{3,4}(?:\.\d\d)?[ ]+){1,30}[$€£¥]?\d{3,4}(?:\.\d\d)?(?![\d\/\'"’”x×-])/u', static function ( $m ) use ( $line, $prices, $row ) {
			$at = $m[0][1];
			return preg_match( '/(?<!\d)\d{3} +(?:\d{3} +)?\d{4}(?!\d)/', $m[0][0] ) ? self::row_of( $m[0][0], substr( $line, max( 0, $at - 40 ), min( 40, $at ) ), $prices )
				: ( $row ? (string) preg_replace( '/ +/', ' | ', $m[0][0] ) : $m[0][0] );
		}, $line, -1, $n, PREG_OFFSET_CAPTURE ) ?? $line;
		if ( ! $prices ) { return $out; }
		return (string) preg_replace( '/(?<![\d.])(\d{1,6}\.\d\d)00(?!\d)/', '$1', $out );   // "140.0000", as some systems write a price
	}

	/** Several numbers in a row, with bars where they are prices: they never fall within a run, and its last is at most twice its first. */
	private static function row_of( string $s, string $before, bool $prices ): string {
		if ( preg_match( '/\b(?:call|phone|tel|telephone|cell|mobile|fax|text|ph|contact)\b[\s.:#]*(?:(?:no|nr|number)\b[\s.:#]*)?$/iu', $before ) ) { return $s; }
		$of  = static function ( $x ) { return (float) preg_replace( '/[^\d.]/', '', (string) $x ); };
		$run = array( array() );
		foreach ( (array) preg_split( '/ +/', $s ) as $x ) {
			$last = end( $run );
			if ( $last && $of( $x ) < $of( end( $last ) ) ) { $run[] = array(); }
			$run[ count( $run ) - 1 ][] = $x;
		}
		return implode( ' ', array_map( static function ( $r ) use ( $of, $prices ) {
			$rise = $of( end( $r ) ) <= 2 * $of( $r[0] );
			$ends = array_unique( array_map( static function ( $x ) { return substr( (string) (int) preg_replace( '/[^\d.]/', '', $x ), -1 ); }, $r ) );
			$like = ! array_diff( $ends, array( '0', '5' ) ) || array( '9' ) === array_values( $ends );   // as prices end
			return implode( ( count( $r ) > 3 && $rise ) || ( $prices && count( $r ) > 1 && ( $rise || $like ) ) ? ' | ' : ' ', $r );
		}, $run ) );
	}

	/** In a price list: a number in a row that would be cut out for the code of a door or a gate, with no word near it that says code, is a price. */
	private static function no_code( string $text ): string {
		if ( ! class_exists( 'ZDZ_Sealed' ) || ! is_callable( array( 'ZDZ_Sealed', 'find' ) ) ) { return $text; }
		for ( $k = 0; $k < 6; $k++ ) {
			$did = false;
			foreach ( array_reverse( (array) ZDZ_Sealed::find( $text ) ) as $at ) {   // from the end, so that the places before it stay
				list( $from, $long ) = array( (int) $at[0], (int) $at[1] );
				$span = substr( $text, $from, $long );
				$line = (string) substr( $text, (int) strrpos( substr( $text, 0, $from + $long ), "\n" ), $from + $long + 200 - (int) strrpos( substr( $text, 0, $from + $long ), "\n" ) );
				$line = trim( explode( "\n", ltrim( $line, "\n" ) )[0], ' |' );
				$near = substr( $text, max( 0, $from - 60 ), min( 60, $from ) + $long );
				if ( ! in_array( self::kind( $line ), array( 'n', 'r', 'd' ), true ) || preg_match( '/code|combo|combination|\bpin\b|pass ?word|buzz|enter|press|dial|[#*]/iu', $near )
					|| ! preg_match( '/^(.*?)[ ]*([$€£¥]?\d[\d.,]*)$/su', $span, $m ) ) { continue; }
				$head = substr( $text, 0, $from ) . $m[1];
				if ( preg_match( '/price $/', $head ) || 'price' === substr( $m[1], -5 ) ) { continue; }
				$bar  = '' === $m[1] || '|' === substr( $m[1], -1 );   // a bar is not enough behind some words ("Alarm", "Keypad")
				$text = rtrim( (string) preg_replace( '/[ =|-]+$/', '', $head ) ) . ( $bar ? ' | price ' : ' | ' ) . $m[2] . substr( $text, $from + $long );
				$did  = true;
			}
			if ( ! $did ) { break; }
		}
		return $text;
	}

	/* ------------------------------------------------------------------ cuts */

	/**
	 * A piece cut out of a longer text without what a cut broke: the row of a table that it went through, or the six words
	 * beside it, and as many more as it takes until the coder finds in the piece and in what stays behind the same details as in
	 * both together. A piece overlaps the next one by more than that (ZKV_Indexer::split_into_chunks()), so nothing is lost.
	 */
	public static function cut( string $text, bool $before, bool $after ): string {
		if ( $before ) { $text = self::off( $text, false ); }
		if ( $after ) { $text = self::off( $text, true ); }
		return trim( $text );
	}

	/** One end of a piece ($end: its last words, else its first ones) without what the cut there broke. */
	private static function off( string $text, bool $end ): string {
		$row = explode( "\n", $text );
		$n   = count( $row );
		$at  = static function ( int $i ) use ( $row, $n, $end ): string { return $row[ $end ? $n - 1 - $i : $i ]; };
		if ( $n < 4 || '' === self::kind( $at( 1 ) ) || '' === self::kind( $at( 2 ) ) || ( mb_strlen( $at( 0 ), 'UTF-8' ) > 200 && 'd' !== self::kind( $at( 0 ) ) ) ) {
			return self::without_words( $text, $end );
		}
		$rest = implode( "\n", $end ? array_slice( $row, 0, -1 ) : array_slice( $row, 1 ) );
		return ( $end ? self::splits( $at( 1 ), $at( 0 ) ) : self::splits( $at( 0 ), $at( 1 ) ) ) ? self::without_words( $rest, $end, $at( 0 ) ) : $rest;
	}

	/**
	 * A text without its last words, or its first ones: six of them, or fewer long ones, and more while a detail runs through the
	 * place. In a script without blanks five characters count as a word, and of any word thirty at most.
	 *
	 * @param string $beyond what stood behind that end, where it is known: then only what belongs to it goes.
	 */
	private static function without_words( string $text, bool $end, string $beyond = '' ): string {
		$near = $end ? mb_strcut( $text, max( 0, strlen( $text ) - 3000 ), null, 'UTF-8' ) : mb_strcut( $text, 0, 3000, 'UTF-8' );
		$nb   = self::NO_BLANKS;
		if ( ! preg_match_all( "/(?:[$nb]\\p{M}*+){1,5}\\s*|(?:(?![$nb])\\S){1,30}\\s*|\\s+/u", $near, $m ) ) { return $text; }
		$w    = $end ? array_reverse( $m[0] ) : $m[0];
		$gone = '';
		$long = 0;
		foreach ( $w as $k => $word ) {   // $k of them are gone so far
			if ( '' !== $beyond ? $k > 0 : ( $k > 5 || $long >= 60 ) ) {
				$next = array_slice( $w, $k, 12 );
				$next = implode( '', $end ? array_reverse( $next ) : $next );
				$far  = '' === $beyond ? $gone : ( $end ? $gone . "\n" . $beyond : $beyond . "\n" . $gone );
				if ( $k > 23 || ! ( $end ? self::splits( $next, $far, false ) : self::splits( $far, $next, false ) ) ) { break; }
			}
			$gone  = $end ? $word . $gone : $gone . $word;
			$long += mb_strlen( trim( $word ), 'UTF-8' );
		}
		return $end ? substr( $text, 0, strlen( $text ) - strlen( $gone ) ) : substr( $text, strlen( $gone ) );
	}

	/** Does a cut between these two go through something the coder knows only as a whole? $lines: they are lines, else the two sides of a place in one text. */
	private static function splits( string $before, string $after, bool $lines = true ): bool {
		$glue   = $lines || preg_match( '/\s$/u', $before ) || preg_match( '/^\s/u', $after ) ? ' ' : '';
		$before = rtrim( str_replace( "\n", ' ', $before ) );
		$after  = ltrim( str_replace( "\n", ' ', $after ) );
		return self::coded( $before . $glue . $after ) !== trim( self::coded( $before ) . $glue . self::coded( $after ) );
	}
}
