<?php
/**
 * Zorderz Prep — keeping a measurement readable when the site's coder takes it for a private detail.
 *
 * The coder was made for sentences. On a cut list it can take a measurement for a detail, and the Ai then cannot see it:
 *   a  a part or a colour that is also a customer's surname ("Wall", "Post", "White") is sealed as a name;
 *   b  a count and a shape read as a street address: "2 Small Square", and across a line end "... 12 x 24" / "Small
 *      Square ..." (the 24 is taken for the house number);
 *   c  a number read as a phone number ("250.0625 x 30").
 *
 * THE WHOLE TEXT, CODED ONCE WITH EVERY RULE ON, IS THE REFERENCE. Nothing leaves that the reference seals, except what
 * is opened here on purpose, and each opening is tried and checked before it is kept:
 *   - one thing the reference seals alone, when the words beside it say size, shape or colour and nothing says person
 *     (word_ok()): it is sent as a part of its own, marked as company text;
 *   - a "number and things" run the reference seals as an address is written in lower case, when phrase_ok() passes it;
 *   - a number the reference seals as a phone number is written out with one more zero (250.0625 → 250.06250), when
 *     number_ok() says it is a measurement in sixteenths;
 *   - an opening is kept only when the parts it makes, coded the way the router codes them, give the reference with that
 *     one code opened AND NOTHING ELSE CHANGED.
 * What stays sealed that a cutter would miss is counted, and the person is told to check the rows against the note.
 *
 * The guard asks the coder what it sealed, so it keeps no copy of the coder's rules, and a mistake in finding a word's
 * place costs a word of a measurement, never a customer's detail. It is a help, never a gate: when anything here fails,
 * the text goes to the coder as one part. Pure apart from the coder, the word lists and the clock.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Guard {

	/** No more words than this are opened in one read (two parts each); the rest stay sealed, and are counted. */
	const WORDS_MAX = 80;
	/** ... and no more seconds than this are spent opening them. */
	const SECONDS_MAX = 1.5;

	/** After a capitalised word: a possessive, or a word a person takes and a piece does not ("job", "house", "said", "needs"). */
	const PERSON_AFTER_RE = "/^(?:['’]s?(?![\p{L}])|\s+(?:job|jobs|house|home|residence|property|family|estate|account|project|order|estimate|invoice|quote|appointment|install|installation|remake|lead|file|place|address|said|says|wants|wanted|asked|called|emailed|texted|needs|needed|prefers|approved|signed|paid|agreed|declined|cancelled|canceled|confirmed|requested|mentioned|told)\b)/iu";

	/**
	 * The words of a read as the parts to send: joined, they are the text itself (a run opened in lower case, and a
	 * number written out, apart).
	 *
	 * @param object|null $coder   the site's coder.
	 * @param string      $text    the words, covered first (ZPREP_Reader_Cover).
	 * @param bool        $cleared the cover cleared every line, so a sealed thing off a measurement line is counted too.
	 * @return array{parts:array<int,array{text:string,company:bool}>,opened:int,hidden:int,words:int,capped:bool}
	 */
	public static function parts( $coder, string $text, bool $cleared = false ): array {
		$text  = ZPREP_Reader_Codes::utf8( $text );
		$whole = array(
			'parts'  => array( array( 'text' => $text, 'company' => false ) ),
			'opened' => 0,
			'hidden' => 0,
			'words'  => 0,
			'capped' => false,
		);
		if ( ! is_object( $coder ) || '' === trim( $text ) || ! method_exists( $coder, 'open' ) ) {
			return $whole;
		}
		try {
			return self::opened( $coder, $text, $cleared );
		} catch ( Throwable $e ) {
			return $whole;
		}
	}

	private static function opened( $coder, string $text, bool $cleared ): array {
		$t0      = microtime( true );
		$budget  = (float) ( function_exists( 'apply_filters' ) ? apply_filters( 'zprep_ai_guard_seconds', self::SECONDS_MAX ) : self::SECONDS_MAX );
		$company = array( 'company' => true );
		$alnum   = '/[\p{L}\p{N}]/u';
		$done    = array();   // finished parts: { text, company, coded }
		$cur     = array( 'text' => $text, 'company' => false, 'coded' => ZPREP_Reader_Codes::code( $coder, $text ) );
		$from    = 0;         // the codes of $cur before this one are settled
		$words   = 0;
		$stop    = false;
		$settled = '';        // the coded words of $done, for a line's context
		while ( ! $stop && null !== $cur ) {
			list( $pieces, $codes ) = self::walk( $coder, $cur['text'], $cur['coded'] );
			$moved = false;
			$view  = $pieces;   // for a line's context: sealed things read as words
			foreach ( $codes as $c ) {
				if ( self::lone_word( $c['plain'] ) ) {
					$view[ $c['i'] ] = $c['plain'];
				}
			}
			foreach ( $codes as $n => $c ) {
				if ( $n < $from || null === $c['at'] || null === $c['plain'] ) {
					continue;
				}
				list( $lb, $la ) = self::line_around( $view, $c['i'], $settled );
				$word = self::lone_word( $c['plain'] ) && self::word_ok( $lb, $c['plain'], $la );
				$rep  = null;   // the same words, written so the coder does not take them for a detail
				if ( ! $word && self::phrase_ok( $lb, $c['plain'], $la ) ) {
					$rep = ZPREP_Reader_Words::lower( $c['plain'] );   // the street rule needs capitals
				} elseif ( ! $word && self::number_ok( $lb, $c['plain'], $la ) ) {
					$rep = $c['plain'] . '0';                          // 250.0625 -> 250.06250: the same length, and not a phone number
				}
				if ( ! $word && ( null === $rep || $rep === $c['plain'] ) ) {
					continue;
				}
				if ( $words >= self::WORDS_MAX || microtime( true ) - $t0 > $budget ) {
					$stop = true;
					break;
				}
				$len  = strlen( $c['plain'] );
				$want = $pieces;
				if ( null !== $rep ) {
					$try                 = substr_replace( $cur['text'], $rep, $c['at'], $len );
					$coded               = ZPREP_Reader_Codes::code( $coder, $try );
					$want[ $c['i'] ] = $rep;
					if ( ZPREP_Reader_Codes::norm( $coded ) !== ZPREP_Reader_Codes::norm( implode( '', $want ) ) ) {
						continue;   // opening it would change something else: it stays sealed
					}
					$cur['text']  = $try;
					$cur['coded'] = $coded;
					$from         = $n;   // the codes after it have moved up by one
					$moved        = true;
					break;
				}
				$left  = substr( $cur['text'], 0, $c['at'] );
				$right = substr( $cur['text'], $c['at'] + $len );
				$mid   = $c['plain'];
				$cl    = '';
				$cr    = '';
				if ( preg_match( $alnum, $left ) ) {
					$cl = ZPREP_Reader_Codes::code( $coder, $left );
				} else {
					$mid  = $left . $mid;   // a blank is never a part of its own (the router drops one)
					$left = '';
				}
				if ( preg_match( $alnum, $right ) ) {
					$cr = ZPREP_Reader_Codes::code( $coder, $right );
				} else {
					$mid  .= $right;
					$right = '';
				}
				$want[ $c['i'] ] = $c['plain'];
				if ( ZPREP_Reader_Codes::code( $coder, $mid, $company ) !== $mid
					|| ZPREP_Reader_Codes::norm( $cl ) . $mid . ZPREP_Reader_Codes::norm( $cr ) !== ZPREP_Reader_Codes::norm( implode( '', $want ) ) ) {
					continue;   // not provably the same: the word stays sealed
				}
				if ( '' !== $left ) {
					$done[] = array( 'text' => $left, 'company' => false, 'coded' => $cl );
				}
				$done[]   = array( 'text' => $mid, 'company' => true, 'coded' => $mid );
				$settled .= $cl . $mid;
				$words++;
				$cur   = '' === $right ? null : array( 'text' => $right, 'company' => false, 'coded' => $cr );
				$from  = 0;
				$moved = true;
				break;
			}
			if ( ! $moved ) {
				break;
			}
		}
		if ( null !== $cur ) {
			$done[] = $cur;
		}
		$sent = '';
		$out  = array();
		foreach ( $done as $d ) {
			$sent .= $d['coded'];
			$out[] = array( 'text' => $d['text'], 'company' => (bool) $d['company'] );
		}
		return array( 'parts' => $out, 'opened' => $words, 'capped' => $stop ) + self::still_hidden( $coder, $sent, $cleared );
	}

	/** What a cutter would miss, counted on the words as they will be sent: numbers on a measurement line, and things. */
	private static function still_hidden( $coder, string $sent, bool $cleared ): array {
		$hidden = 0;
		$words  = 0;
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $sent ) as $line ) {
			if ( ! preg_match_all( ZPREP_Reader_Codes::TOKEN_RE, (string) $line, $m ) ) {
				continue;
			}
			$size = ZPREP_Reader_Codes::has_size( ZPREP_Reader_Codes::norm( (string) $line ) );   // a code's own letters must not read as "3x7"
			foreach ( $m[1] as $tok ) {
				$plain = preg_match( '/^⟦e:([A-Za-z0-9_\-]*)⟧$/u', $tok, $id ) ? $coder->open( $id[1] ) : null;
				$plain = is_string( $plain ) ? $plain : null;
				if ( null !== $plain && self::lone_word( $plain ) ) {
					$words += ( $size || $cleared ) ? 1 : 0;   // off a measurement line it is somebody's name, unless the cover cleared the line
				} elseif ( ( $size && ( '[' === $tok[0] || ( null !== $plain && preg_match( '/\d/', $plain ) ) ) ) || ( null !== $plain && self::a_count_of_things( $plain, $cleared ) ) ) {
					$hidden++;
				}
			}
		}
		return array( 'hidden' => $hidden, 'words' => $words );
	}

	/** "2 Small Square" sealed as a street: a count and a shape, or (on a line the cover cleared) a count and things. */
	private static function a_count_of_things( string $plain, bool $cleared ): bool {
		return preg_match( '/^\d{1,2}\s+(\S.*)$/us', $plain, $m )
			&& ( ZPREP_Reader_Words::is_shape_run( $m[1] ) || ( $cleared && ZPREP_Reader_Words::all_things( $m[1] ) ) );
	}

	/**
	 * The codes of $coded in order, each with where its plain words sit in $text when that is certain:
	 * [ the pieces, [ { i: index in the pieces, plain: string|null, at: int|null }, ... ] ]. A cut entry code cannot be
	 * opened, and a customer's code may not be the words as written, so after one of those the place is found again from
	 * the next plain run; a code that cannot be placed has at => null. Only a sealed detail has 'plain': a customer's
	 * code is never opened.
	 */
	private static function walk( $coder, string $text, string $coded ): array {
		$pieces = (array) preg_split( ZPREP_Reader_Codes::TOKEN_RE, $coded, -1, PREG_SPLIT_DELIM_CAPTURE );
		$plains = array();   // what each code stands for, when it can be known
		foreach ( $pieces as $i => $p ) {
			if ( 1 !== $i % 2 ) {
				continue;
			}
			$p = (string) $p;
			if ( preg_match( '/^⟦e:([A-Za-z0-9_\-]*)⟧$/u', $p, $m ) ) {
				$v = $coder->open( $m[1] );
			} else {
				$v = 0 === strpos( $p, '⟦c:' ) ? $coder->decode( $p, true ) : null;   // a customer's name as the books have it
				$v = is_string( $v ) && $v !== $p ? $v : null;
			}
			$plains[ $i ] = is_string( $v ) && '' !== $v ? $v : null;
		}
		$codes = array();
		$pos   = 0;
		$sure  = true;
		foreach ( $pieces as $i => $p ) {
			$p = (string) $p;
			if ( 0 === $i % 2 ) {
				if ( '' === $p ) {
					continue;
				}
				if ( $sure && substr( $text, $pos, strlen( $p ) ) === $p ) {
					$pos += strlen( $p );
					continue;
				}
				// the place was lost (a cut code, a name written another way): find it again from this run of plain words
				// together with the words of the code after it, which is far surer than the run alone
				$next = $plains[ $i + 1 ] ?? null;
				$f    = null !== $next ? strpos( $text, $p . $next, $pos ) : false;
				$f    = false === $f ? strpos( $text, $p, $pos ) : $f;
				$sure = false !== $f;
				$pos  = $sure ? $f + strlen( $p ) : $pos;
				continue;
			}
			$plain = $plains[ $i ] ?? null;
			$own   = 0 === strpos( $p, '⟦e:' );
			$here  = $sure && null !== $plain && substr( $text, $pos, strlen( $plain ) ) === $plain;
			$codes[] = array( 'i' => (int) $i, 'plain' => $own ? $plain : null, 'at' => $here ? $pos : null );
			if ( $here ) {
				$pos += strlen( $plain );
			} else {
				$sure = false;
			}
		}
		return array( $pieces, $codes );
	}

	/** The coded words of the line a piece sits on: [ before it, after it ]. $prefix: the coded words already settled (a line can begin in an earlier part). */
	private static function line_around( array $pieces, int $i, string $prefix ): array {
		$before = "\n" . $prefix . implode( '', array_slice( $pieces, 0, $i ) );
		$after  = implode( '', array_slice( $pieces, $i + 1 ) );
		$from   = max( (int) strrpos( $before, "\n" ), (int) strrpos( $before, "\r" ) );
		return array( (string) substr( $before, $from + 1 ), (string) preg_replace( '/[\r\n].*$/s', '', $after ) );
	}

	/** The words of a text as the coder counts them. */
	private static function words_in( string $text ): int {
		return (int) preg_match_all( "/[\p{L}][\p{L}'’.\-]*/u", $text );
	}

	/** Is $plain one thing, sealed alone? */
	public static function lone_word( ?string $plain ): bool {
		return null !== $plain && ! preg_match( '/[\s\d@]/u', $plain ) && 1 === self::words_in( $plain )
			&& ( ZPREP_Reader_Words::may_open( $plain ) || ( 'D' === ZPREP_Reader_Words::known( $plain ) && ! ZPREP_Reader_Words::on( 'QUIET', ZPREP_Reader_Words::bare( $plain ) ) ) );
	}

	/**
	 * Is a "number and things" run the coder sealed as a street address really a count (or a size's last number) and a
	 * shape? $before and $after are the coded words of the same line on each side, so a name sealed beside it shows as a
	 * code. Two cases pass, and nothing else:
	 *   A  the run crosses a line end and its number is the last number of a size ("... 12 x 24" / "Small Square ...");
	 *   B  on one line: a count of one or two digits and a shape from the closed list, with nothing before it on the line
	 *      that names a person or a place.
	 * Either way nothing after it on the line may say address (a postcode, ", Town", a street word).
	 */
	private static function phrase_ok( string $before, string $plain, string $after ): bool {
		if ( ! preg_match( '/^(\d{1,4})(\s+)([\p{L}][\p{L}.\-]*(?:[ \t]+[\p{L}][\p{L}.\-]*)*)$/u', $plain, $m ) ) {
			return false;
		}
		foreach ( (array) preg_split( '/[ \t]+/u', $m[3] ) as $w ) {
			if ( ! ZPREP_Reader_Words::may_open( (string) $w, true ) ) {
				return false;
			}
		}
		if ( preg_match( '/\b\d{5}\b/', $after )
			|| preg_match( '/^\s*[,.]?\s*(?:#|(?i:apt|unit|ste|suite|rd|st|ave|dr|ln|way|ct|blvd|pl|hwy|road|street|avenue|drive|lane|court|place|trail|trl|ter|terrace|pkwy)\b)/u', $after ) ) {
			return false;
		}
		if ( preg_match_all( "/,\s*(\p{Lu}[\p{L}'’\-]*)/u", $after, $towns ) ) {
			foreach ( $towns[1] as $t ) {
				if ( ! ZPREP_Reader_Words::may_open( (string) $t, true ) ) {
					return false;   // ", Springfield" (", White" and ", Side 2" are things)
				}
			}
		}
		if ( preg_match( '/[\r\n]/', $m[2] ) ) {
			return (bool) preg_match( '/[x×X]\s*$/u', $before );   // A: the tail of a size ("stop by 4521" is not one)
		}
		if ( strlen( $m[1] ) > 2 || ' ' !== $m[2] || ! ZPREP_Reader_Words::is_shape_run( $m[3] ) ) {
			return false;                                          // "12 Point Circle" is a street; "2 Small Square" is not
		}
		if ( preg_match( '/⟦|private \d+\]|code sealed\]/u', $before ) ) {
			return false;                                          // a name or a code is on the line before it
		}
		if ( preg_match( '/\b(?:address|addr|at|on|to|from|for|near|located|lives?|property|site|street|home|house|residence|job)\b\.?\s*:?\s*$/iu', $before ) ) {
			return false;
		}
		if ( preg_match( "/([\p{L}][\p{L}'’.\-]*)[\s,;:]*$/u", $before, $w ) && preg_match( '/^\p{Lu}/u', $w[1] ) && ! ZPREP_Reader_Words::may_open( $w[1], true ) ) {
			return false;                                          // a name, then a house number
		}
		return true;
	}

	/**
	 * Is a thing the coder sealed alone a part, a shape or a colour here, and not a person? $before and $after: the coded
	 * words of its line. It is opened only with a reason to, and never beside anything that says person:
	 *   never   after a title or a contact word ("Mr.", "spoke to", "per", "Customer:"); beside a code, a cut code or a
	 *           covered detail; before "'s", "job", "house", "family", "said", "wants" ...
	 *   opened  written all in lower case (a name is not); or with a number, a size, a count or another thing right beside
	 *           it ("Panel 12 x 24", "Wall panels", "Panel Brown", "x 2 white", "Color: White").
	 * Anything else stays sealed: "the Wall job is Friday" names a customer.
	 */
	private static function word_ok( string $before, string $plain, string $after ): bool {
		if ( preg_match( ZPREP_Reader_Line::PERSON_BEFORE_RE, $before )
			|| preg_match( '/(?:⟧|private \d+\]|code sealed\])(?:\s*[,\-–—\/&]?\s*|\s+and\s+)$/u', $before )             // "<name> Wall", "<name>-Wall", "<name> & Wall"
			|| preg_match( '/^(?:\s*[,;:\-–—\/&]?\s*|\s+and\s+)(?:⟦|\[private \d|\[[a-z]+ code sealed)/u', $after ) ) {   // "Brown, <street>", "Brown: <phone>"
			return false;
		}
		if ( ZPREP_Reader_Words::lower( $plain ) === $plain ) {
			return true;   // "all black install": a name is written with a capital
		}
		if ( preg_match( self::PERSON_AFTER_RE, $after ) ) {
			return false;
		}
		$near = static function ( string $x ): bool {   // a thing, in any letter case
			$b = ZPREP_Reader_Words::bare( $x );
			return '' !== $x && 'D' === ZPREP_Reader_Words::known( $x ) && ! ZPREP_Reader_Words::on( 'DOING', $b ) && ! ZPREP_Reader_Words::on( 'GENERIC', $b );
		};
		if ( ( preg_match( "/^[ \t]*[\-–—:,(|\/]?[ \t]*\(?([\p{L}][\p{L}'’]*)/u", $after, $nw ) && $near( $nw[1] ) )
			|| ( preg_match( "/([\p{L}][\p{L}'’]*)[ \t]*[\-–—:,(|\/]?[ \t]*$/u", $before, $pw ) && $near( $pw[1] ) ) ) {
			return true;   // "Wall Panel", "Panel Brown", "Door: Panel", "Panel - White"
		}
		if ( preg_match( '/^\s*(?:' . ZPREP_Reader_Words::pieces_alt() . ')\b/iu', $after ) || preg_match( '/^\s+(?:is|are)\s+\d{1,3}\b(?![.\-]\d{4})/u', $after )
			|| preg_match( '/^\s+[WwHhLl]\s*[:=]?\s*\d{1,3}\b(?![.\-]\d{4})/u', $after ) ) {
			return true;   // "Wall is 6 not 4", "Panel W: 12 H: 24"
		}
		$gap  = '[\s,:\-–—()\[\]"”″·\/]*';
		$num  = '\d+(?:[.,]\d+)?(?:[ \-]\d+\/\d+)?';
		$rest = $after;    // on through things to a size or a count
		while ( preg_match( '/^' . $gap . "([\p{L}][\p{L}'’\-]*)/u", $rest, $m ) && 'D' === ZPREP_Reader_Words::known( $m[1] ) ) {
			$rest = substr( $rest, strlen( $m[0] ) );
		}
		if ( preg_match( '/^' . $gap . '(?:(?:' . $num . '|⟦[^⟧]*⟧)\s*(?:["”″\']{1,2}|in\b\.|inch(?:es)?\b|ft\b\.?)?\s*(?:[WwHhLl]\b)?\s*(?:[x×X]|by\b)\s*(?:\d|⟦)|[x×X]\s*\d)/u', $rest )
			|| ( preg_match( '/^' . $gap . "\d{1,3}\s+([\p{L}][\p{L}'’\-]*)/u", $rest, $m ) && 'D' === ZPREP_Reader_Words::known( $m[1] ) ) ) {
			return true;
		}
		$rest = $before;   // or back through them to one, or to "Color:"
		while ( true ) {
			if ( preg_match( '/\b(?:color|colour|colors|colours|finish|type|style|shape)\s*:\s*$/iu', $rest ) ) {
				return true;
			}
			if ( ! preg_match( "/([\p{L}][\p{L}'’\-]*)[\s,:\-–—()\[\]\"”″·\/]*$/u", $rest, $m ) || 'D' !== ZPREP_Reader_Words::known( $m[1] ) ) {
				break;
			}
			$rest = substr( $rest, 0, strlen( $rest ) - strlen( $m[0] ) );
		}
		return (bool) preg_match( '/[x×X]\s*(?:' . $num . '|⟦[^⟧]*⟧)\s*(?:["”″\']{1,2}|in\b\.?|inch(?:es)?\b)?\]?[\s,:\-–—)\]"”″·\/]*$/u', $rest );
	}

	/**
	 * Is a number the coder sealed as a phone number really a measurement? Only "ddd.dddd" with one dot, whose four
	 * decimals are sixteenths of an inch (100.0625), with a size sign, an inch mark or "wide", "tall", "long", "high"
	 * beside it, nothing on its line that says phone, and no area code before it. A phone number is written with dashes,
	 * brackets or ten digits, and none of those is ever opened.
	 */
	private static function number_ok( string $before, string $plain, string $after ): bool {
		if ( ! preg_match( '/^\d{3}\.(\d{4})$/', $plain, $m ) || ! in_array( $m[1], ZPREP_Reader_Line::SIXTEENTHS, true ) ) {
			return false;
		}
		if ( preg_match( ZPREP_Reader_Line::PHONE_WORD_RE, $before . ' ' . $after ) || preg_match( '/(?:#|\bno\.?|\d{3}\)?[\s.\-]|\()\s*:?\s*$/iu', $before ) ) {
			return false;
		}
		$unit = '(?:["”″\']{1,2}|in\b\.|inch(?:es)?\b|ft\b\.?|feet\b)?\s*(?:[WwHhLl]\b)?';
		return preg_match( '/^\s*' . $unit . '\s*[x×X]\s*(?:[WwHhLl]\s*)?(?:\d|⟦)/u', $after )
			|| preg_match( '/(?:\d|⟧)\s*' . $unit . '\s*[x×X]\s*(?:[WwHhLl]\s*)?$/u', $before )
			|| preg_match( '/^\s*(?:["”″]|in\.|inch(?:es)?\b|wide\b|tall\b|long\b|high\b)/iu', $after )
			|| preg_match( '/\b(?:w|h|l|width|height|length|depth|run|wide|tall)\b\.?\s*[:=]?\s*$/iu', $before );
	}
}
