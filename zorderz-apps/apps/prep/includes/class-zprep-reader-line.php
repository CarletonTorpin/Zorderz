<?php
/**
 * Zorderz Prep — may one line of a job's notes leave for the Ai?
 *
 * The rule behind ZPREP_Reader_Cover. A line may leave only when every word on it is on a list (ZPREP_Reader_Words),
 * every number is written as a size or a count, every capital is explained, and nothing on it has the shape of a phone,
 * a street, a town, a web address or money, or says where a person is or how to get in. There is no rule here that finds
 * a name. With $marks the line has details already covered (MARK stands for each), and what stands beside one must be a
 * joining word, so half a name never rides along with its covered half.
 *
 * EVERY CAPITAL IS EXPLAINED means: a thing with a capital ("Panel", "Brown", "Wall") needs another thing, a size, a
 * count or "Color:" right beside it, or (where nothing on the line says person) to stand alone on its line or before a
 * dash and a thing; an ordinary word with a capital must be one that opens a sentence, and stand there; a first name, a
 * short day or a month with a capital never leaves ("Will", "May", "Sun"); and whatever the word, a possessive, a role
 * before or after it, "the X job", "the X house", what only a person is or does after it, a word that points at somebody
 * before it ("for", "per", "next to"), or a person's verb on a line that names nobody by a role, holds the line back. A
 * colour is also explained by what only a colour does ("Change to Brown", "all in White", "Brown for the walls").
 *
 * A pattern that breaks is thrown (ZPREP_Reader_Codes::rx()), and the caller holds the line back. why() says which rule
 * refused the last line. One object per note.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Line {

	const LINE_MAX = 2000;

	/** Stands for a covered detail. */
	const MARK = "\x02";

	/** The four decimals a tape measure gives: sixteenths of an inch. */
	const SIXTEENTHS = array( '0625', '1250', '1875', '2500', '3125', '3750', '4375', '5000', '5625', '6250', '6875', '7500', '8125', '8750', '9375' );

	/** On a line with one of these a number may be a way in: every number there must be a size or a count. */
	const ENTRY_RE = '/(?<![\p{L}])(?:gates?|doors?|entry|entrance|access|keypad|alarm|box)(?![\p{L}])/iu';

	/** Where a person is, how to get in, who they are: a line that says so never leaves, though every word is an ordinary one. */
	const PERSONAL_RE = '/\b(?:not|no[ \t]+one|nobody|never|anyone|someone|is|are|be|back|gets?|stays?)[ \t]+(?:at[ \t]+)?home\b|\bhome[ \t]+(?:after|before|until|till|during|all|at|by|from|on|tomorrow|today|tonight|now|late|early|mon|tue|wed|thu|fri|sat|sun)|\bout[ \t]+of[ \t]+town\b|\b(?:gone|back|away)[ \t]+(?:until|till|on|by|after|for|all)\b|\bworks?[ \t]+(?:from[ \t]+home|nights?|days?|late)\b|\b(?:gates?|doors?|garage|windows?|house|home)[ \t]+(?:(?:is|are|was|will[ \t]+be|left|stays?|always|usually)[ \t]+){0,3}(?:open|unlocked|closed|locked)\b|\b(?:open|unlocked)[ \t]+(?:gates?|doors?|garage|windows?)\b|\b(?:moving|moved|moves)[ \t]+(?:out|in)\b|\b(?:customer|client|owner|homeowner|tenant|he|she|they)[ \t]+(?:is|are|was)[ \t]+(?:single|alone|old|older|\d{2,3}(?![\d.\/])(?![ \t]*(?:["”″\']|in\b|inch|x\b|×|by\b|wide|tall|long|high|ft\b)))/iu';

	/** A word on a line that says the number on it is a telephone number. */
	const PHONE_WORD_RE = '/\b(?:phone|ph|cell|mobile|tel|telephone|fax|call|calls|called|calling|ring|text|contact|reach|number|office|work|voicemail|message|ext|extension|her|him|them)\b/iu';

	/** Before a word: a title or a contact word. The word after it is a person. */
	const PERSON_BEFORE_RE = '/(?:\b(?:mr|mrs|ms|miss|dr)\.?|\b(?:spoke|talked|met|called|emailed|texted|per|attn|attention|c\/o|customers?|clients?|homeowners?|owners?|tenants?|landlord|contacts?|installers?|salespersons?|salesm[ae]n|sales(?:[ \t]+rep)?|reps?|foreman|estimators?|techs?|managers?|supervisor|name)(?:[ \t]+(?:to|with|is|was|for|name|contact))?(?:[ \t]*\([^)\r\n]{0,24}\))?[^\p{L}\r\n]{0,24})$/iu';

	/** What only a person does, whoever is named ("wants", "said"), and what is asked of one ("send", "remind"). */
	const PERSON_VERBS = 'wants?|wanted|said|says|called|asked|emailed|texted|approved|declined|agreed|signed|paid|ordered|cancelled|canceled|rescheduled|prefers|preferred|likes|liked|lives|works|decided|requested|confirmed|mentioned|knows|knew|thinks|thought|arrived|booked|showed|saw|came|went|gave|sent|got|give|send|bring|brought|show|remind|notify|invoice|bill|charge|refund|owes?';

	/** Small words that may stand between a person and the verb. */
	const JUST = '(?:(?:just|also|already|still|never|always|now|then|only)[ \t]+){0,2}';

	/** After a number's size: what says the number is one. */
	const SIZED = '(?:["”″\']|[x×]|by\b|in\b|ft\b|wide|tall|long|high|deep|not\b|more|each|ea\b|total)';

	/** @var array<string,true> every word of every name the site knows, and of this note's own person fields. */
	private $names;
	/** @var array<string,true> the words of the name in this note's own person fields. */
	private $own;
	/** @var array|null why the last line was refused: [ code, word ] (ZPREP_Reader_Cover::reason_text()). */
	private $no = null;
	/** @var array<string,array> where a number on this line is a measurement: 'all', and 'hard' (by a size sign, an inch mark or a size word). */
	private $spans = array( 'all' => array(), 'hard' => array() );
	/** @var array where letters and digits run together as a size is written ("12x24", "2nd"). */
	private $glued = array();

	public function __construct( array $names = array(), array $own = array() ) {
		$this->names = $names;
		$this->own   = $own;
	}

	/** Why the last line was refused, or null when it was not: [ code, word ]. */
	public function why(): ?array {
		return $this->no;
	}

	/** Every refusal goes through here, so the reason given is the one that held the line. */
	private function no( string $code, string $word = '' ): bool {
		$this->no = array( $code, $word );
		return false;
	}

	/**
	 * May this line leave?
	 *
	 * @param string $line   one line of a note.
	 * @param bool   $marks  MARK stands for a covered detail.
	 * @param bool   $way_in an entry code was covered on it: every number left must be a size or a count.
	 */
	public function may_leave( string $line, bool $marks = false, bool $way_in = false ): bool {
		$this->no = null;
		if ( strlen( $line ) > self::LINE_MAX ) {
			return $this->no( 'long' );   // nobody writes a measurement line this long
		}
		$line        = ZPREP_Reader_Codes::rxr( '/[\x{00A0}\x{1680}\x{2000}-\x{200B}\x{202F}\x{205F}\x{3000}\x{FEFF}]/u', ' ', $line );
		$line        = ZPREP_Reader_Codes::rxr( '/(?<![\p{L}])o\.c\.?(?![\p{L}])/iu', 'oc ', $line );   // "10 o.c.": on centre
		$this->spans = array( 'all' => array(), 'hard' => array() );
		$this->glued = array();
		return $this->no_private_shape( $line, $marks )
			&& $this->no_street( $line )
			&& $this->no_glued_letters( $line )
			&& $this->clean_beside_covers( $line, $marks )
			&& $this->every_number( $line, $way_in )
			&& $this->every_word( $line, $marks )
			&& $this->no_region( $line );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 1. Shapes that never leave
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * A control character, a mail or web address, money, a cover or a code written in the note itself, a sign or a digit
	 * from outside the plain ones, a telephone number, a town, a number spelled out word by word, a sentence about where
	 * a person is or how to get in.
	 */
	private function no_private_shape( string $line, bool $marks ): bool {
		if ( ZPREP_Reader_Codes::rx( $marks ? '/[\x00\x01\x03-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $line ) ) {
			return $this->no( 'character' );
		}
		if ( ZPREP_Reader_Codes::rx( '/\p{Sc}/u', $line ) ) {
			return $this->no( 'money' );
		}
		if ( ZPREP_Reader_Codes::rx( '/https?:|www\.|\.(?:com|net|org|test|io|co|us|uk|ca|au|nz|ie|de|fr|edu|gov|biz|info|app|dev)\b|(?<![\d \t])@|@(?![\d \t])/iu', $line ) ) {
			return $this->no( 'web' );
		}
		if ( ZPREP_Reader_Codes::rx( '/[\\\\{}<>^`_⟦⟧]|\[private/iu', $line ) ) {
			return $this->no( false !== stripos( $line, '[private' ) ? 'code' : 'sign' );
		}
		if ( ZPREP_Reader_Codes::rx( '/[^\x00-\x7F\x{00C0}-\x{024F}\x{2500}-\x{257F}–—×”“″’‘•·°½¼¾→]/u', $line ) ) {
			return $this->no( 'character' );
		}
		if ( ZPREP_Reader_Codes::rx( '/(?<![\d.])(?:\+?\d{1,3}[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]?\d{4}(?![\d.])|(?<![\d.\/])\d{3}[ \t\-]\d{4}(?![\d.\/])/u', $line ) ) {
			return $this->no( 'phone' );
		}
		if ( ZPREP_Reader_Words::names_a_place( $line ) ) {
			return $this->no( 'place' );
		}
		$n = '(?:zero|oh|one|two|three|four|five|six|seven|eight|nine)';
		if ( ZPREP_Reader_Codes::rx( '/\b' . $n . '(?:[ \t,\-]+' . $n . '){3}\b/iu', $line ) ) {
			return $this->no( 'spelled' );
		}
		if ( ZPREP_Reader_Codes::rx( '/\d[ \t]*,?[ \t]*then[ \t]+\d/iu', $line ) ) {   // "48 then 21": a combination, said in halves
			return $this->no( 'halves' );
		}
		if ( ZPREP_Reader_Codes::rx( self::PERSONAL_RE, $line ) ) {
			return $this->no( 'where' );
		}
		$this->find_measurements( $line );
		return true;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 2. Where a number is a measurement
	 * ────────────────────────────────────────────────────────────────── */

	private function find_measurements( string $line ): void {
		$unit = '(?:["”″\']{1,2}|in\b\.?|inch(?:es)?\b|ft\b\.?|feet\b)';
		$x    = '(?:(?<![\p{L}])[x×X](?![\p{L}])|(?<![\p{L}])by(?![\p{L}]))';
		$num  = '\d{1,3}(?:\.\d{1,4})?(?:[ \-]\d{1,2}\/\d{1,2})?';
		foreach ( array(
			'/' . $num . '[ \t]*' . $unit . '?[ \t]*(?:[WwHhLl]\b)?[ \t]*' . $x . '[ \t]*(?:[WwHhLl][ \t]*)?(?=\d)/u',
			'/' . $x . '[ \t]*(?:[WwHhLl][ \t]*)?' . $num . '(?:[ \t]*' . $unit . ')?/u',
			'/' . $num . '[ \t]*(?:' . $unit . '|(?:wide|tall|long|high|deep|dia|diam|diameter|lf|sf|sqft|oc|ea|each|pcs?|typ)\b)/iu',
			'/(?<![\p{L}])(?:w|h|l|d|ht|wd|len|width|height|length|depth|run|size|wide|tall|qty|quantity|dia|diam|diameter|Ø)(?![\p{L}])\.?[ \t]*(?:[:=]|is\b|are\b|of\b)?[ \t]*' . $num . '/iu',
			'/(?<![\p{L}])(?:is|are|about|approx|panels?|total|count)\b\.?[ \t]*[:=]?[ \t]*' . $num . '/iu',
			'/(?<![\p{L}])(?:sides?|bays?|sections?|rows?|items?|lines?|levels?|floors?)[ \t]*#?[ \t]*\d{1,2}(?:[ \t]*-[ \t]*\d{1,2})?\b(?:[ \t]*[:=\-–—][ \t]*' . $num . ')?/iu',
			'/' . $num . '(?=[ \t]*@)|(?<=@)[ \t]*' . $num . '/u',
		) as $i => $re ) {
			if ( ! ZPREP_Reader_Codes::rxa( $re, $line, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $m[0] as $h ) {
				$span                 = array( (int) $h[1], (int) $h[1] + strlen( $h[0] ) );
				$this->spans['all'][] = $span;
				if ( $i < 4 ) {
					$this->spans['hard'][] = $span;   // only there may "100.0625" stand
				}
			}
		}
	}

	private function inside( string $which, int $at, int $len ): bool {
		foreach ( $this->spans[ $which ] as $sp ) {
			if ( $at < $sp[1] && $at + $len > $sp[0] ) {
				return true;
			}
		}
		return false;
	}

	/** Is the number at $at an operand of a size sign ("12 x 24")? */
	private function in_a_size( string $line, int $at, int $len ): bool {
		foreach ( $this->spans['hard'] as $sp ) {
			if ( $at < $sp[1] && $at + $len > $sp[0] && preg_match( '/[x×X]|by/u', substr( $line, $sp[0], $sp[1] - $sp[0] ) ) ) {
				return true;
			}
		}
		return false;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 3. A street by its shape, in any letter case
	 * ────────────────────────────────────────────────────────────────── */

	/** "2 Small Square", "3 white square": a count of one or two digits and a shape. */
	private static function shape( string $words, string $count ): bool {
		return strlen( $count ) <= 2 && ZPREP_Reader_Words::is_shape_run( $words );
	}

	private function no_street( string $line ): bool {
		$street = ZPREP_Reader_Words::street_alt();
		$geo    = ZPREP_Reader_Words::geo_alt();
		// a number, one to three words, a street word ("77 Ridge Row", "482 high point dr")
		if ( ZPREP_Reader_Codes::rxa( "/(?<![\d.\/])(\d{1,6})[ \t]+((?:[\p{L}][\p{L}'’.]*[ \t]+){1,3}(?:" . $street . "))\b/iu", $line, $sm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $sm as $st ) {
				if ( ! $this->in_a_size( $line, (int) $st[1][1], strlen( $st[1][0] ) ) && ! self::shape( $st[2][0], $st[1][0] ) ) {
					return $this->no( 'street' );
				}
			}
		}
		// a number of three digits or more before a place word, with or without words between ("452 high ridge")
		if ( ZPREP_Reader_Codes::rxa( "/(?<![\d.\/])(\d{3,6})[ \t]+(?:[\p{L}][\p{L}'’.]*[ \t]+){0,3}(?:" . $geo . ")\b/iu", $line, $sm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $sm as $st ) {
				if ( ! $this->in_a_size( $line, (int) $st[1][1], strlen( $st[1][0] ) ) ) {
					return $this->no( 'street' );
				}
			}
		}
		// a small number before one to three words with capitals, the last a street or a place word ("45 South Bay",
		// "12 Valley"), unless a thing or a number comes next ("2 Point panels")
		if ( ZPREP_Reader_Codes::rxa( "/(?<![\d.\/])(\d{1,2})[ \t]+((?:\p{Lu}[\p{L}'’.]*[ \t]+){0,2}\p{Lu}[\p{L}]*)(?![\p{L}])([ \t]*[\[(]?\d|[ \t]+[\p{L}]+)?/u", $line, $sm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $sm as $st ) {
				$last = ZPREP_Reader_Words::lower( ZPREP_Reader_Codes::rxr( '/^.*[ \t]/u', '', $st[2][0] ) );
				$next = isset( $st[3] ) ? trim( $st[3][0] ) : '';
				if ( ZPREP_Reader_Codes::rx( '/^(?:' . $street . '|' . $geo . ')$/u', $last ) && ! $this->in_a_size( $line, (int) $st[1][1], strlen( $st[1][0] ) ) && ! self::shape( $st[2][0], $st[1][0] )
					&& ! ( '' !== $next && ( ZPREP_Reader_Codes::rx( '/^[\[(]?\d/', $next ) || 'D' === ZPREP_Reader_Words::known( $next ) ) ) ) {
					return $this->no( 'street' );
				}
			}
		}
		// two words with capitals, the second a street or a place word, that are no shape: a street's name with its number elsewhere
		if ( ZPREP_Reader_Codes::rxa( "/(?<![\p{L}])(\p{Lu}[\p{L}'’]*)[ \t]+(\p{Lu}[\p{L}]*)(?![\p{L}])/u", $line, $sm, PREG_SET_ORDER ) ) {
			foreach ( $sm as $st ) {
				if ( ZPREP_Reader_Codes::rx( '/^(?:' . $street . '|' . $geo . ')$/u', ZPREP_Reader_Words::lower( $st[2] ) ) && ! self::shape( $st[1] . ' ' . $st[2], '1' ) ) {
					return $this->no( 'street' );
				}
			}
		}
		// "at 45 ridge", "#45 valley": a house number said as one
		if ( ZPREP_Reader_Codes::rx( '/\bat[ \t]+#?\d{1,6}[ \t]+(?!(?:x|×|by|in|inch|inches|ft|feet|wide|tall|long|high|deep|each|ea|per|and|or|on|to|lf|sf|oc|am|pm|sharp)\b)[\p{L}]/iu', $line )
			|| ZPREP_Reader_Codes::rx( '/(?<![\p{L}\d])#\d{1,6}[ \t]+\p{L}/u', ZPREP_Reader_Codes::rxr( '/\b(?:item|line|no\.?|bay|side|row|section)[ \t]*#/iu', '', $line ) ) ) {
			return $this->no( 'street' );
		}
		return true;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 4. Letters and digits run together: only the ways a measurement is written ("12x24", "W112.5", "2nd")
	 * ────────────────────────────────────────────────────────────────── */

	private function no_glued_letters( string $line ): bool {
		ZPREP_Reader_Codes::rxa( '/[\p{L}\p{N}][\p{L}\p{N}.]*[\p{L}\p{N}]|[\p{L}\p{N}]/u', $line, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $g ) {
			if ( ! ZPREP_Reader_Codes::rx( '/\p{L}/u', $g[0] ) || ! ZPREP_Reader_Codes::rx( '/\d/', $g[0] ) ) {
				continue;
			}
			if ( ! ZPREP_Reader_Codes::rx( '/^(?:[wWhHlLdDsSØ]?\d{1,3}(?:\.\d{1,4})?(?:st|nd|rd|th|in|ft|x|X|w|W|h|H|l|L|pcs|pc|ea|ct|lf|LF|sf|SF|am|pm)?|(?:[wWhHlL]?\d{1,3}(?:\.\d{1,4})?[xX×]){1,2}[wWhHlL]?\d{1,3}(?:\.\d{1,4})?|[xX×]\d{1,3})$/u', $g[0] ) ) {
				return $this->no( 'glued', (string) $g[0] );
			}
			$this->glued[] = array( (int) $g[1], (int) $g[1] + strlen( $g[0] ) );
		}
		return true;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 5. Beside a covered detail: a joining word, a size or the edge of the line
	 * ────────────────────────────────────────────────────────────────── */

	/** Is a word part of a name the site knows, or a listed word that is also somebody's name? */
	private function namey( string $lw ): bool {
		return isset( $this->names[ $lw ] ) || ZPREP_Reader_Words::namey( $lw );
	}

	private function clean_beside_covers( string $line, bool $marks ): bool {
		$M = self::MARK;
		if ( ! $marks || false === strpos( $line, $M ) ) {
			return true;
		}
		$join = '(?:[\s,;:.&\/"“”()\-–—]|(?<![\p{L}])(?:and|also|the|then|plus|of|with|or)(?![\p{L}]))';   // what may join two names
		if ( ZPREP_Reader_Codes::rx( '/[\p{L}\p{N}#\'’]' . $M . '|' . $M . '[\p{L}\p{N}#\'’]/u', $line )
			|| ZPREP_Reader_Codes::rx( '/' . $M . $join . '*\p{Lu}/u', $line )                                    // "[x] and Brown", "[x], and also Brown", "[x] of Sun"
			|| ZPREP_Reader_Codes::rx( '/(?<![\p{L}])(?:unit|apt|apartment|suite|ste|lot|space|bldg|building|rm|room|floor|fl)\b\.?[ \t]*#?[ \t]*\d|\d(?:st|nd|rd|th)[ \t]+(?:floor|fl|unit|door|house)\b/iu', $line )   // the rest of an address
			|| ZPREP_Reader_Codes::rx( '/' . $M . '[ \t]+(?:is|was|turns|turned|age|aged)[ \t]+\d|' . $M . '[ \t]*,[ \t]*\d{2,3}[ \t]*(?:,|$)|(?<![\p{L}])(?:single|married|alone|old|older|elderly|aged?)(?![\p{L}])/iu', $line ) ) {   // an age, a status
			return $this->no( 'beside' );
		}
		ZPREP_Reader_Codes::rxa( '/' . $M . '/', $line, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $h ) {
			if ( ! $this->clean_before( ZPREP_Reader_Codes::rxr( '/' . $join . '+$/iu', '', substr( $line, 0, (int) $h[1] ) ) )
				|| ! $this->clean_after( substr( $line, (int) $h[1] + 1 ) ) ) {
				return $this->no( 'beside' );
			}
		}
		return true;
	}

	/** Before a cover, past any joining word: nothing, another cover, a contact word, a role, or an ordinary word that is nobody's name. */
	private function clean_before( string $before ): bool {
		if ( '' === $before || self::MARK === substr( $before, -1 ) ) {
			return true;
		}
		if ( ! ZPREP_Reader_Codes::rx( '/([\p{L}\p{M}]+)$/u', $before, $t ) ) {
			return false;   // "4521 [x]"
		}
		$lw = ZPREP_Reader_Words::bare( $t[1] );
		if ( ZPREP_Reader_Words::on( 'BEFORE_COVER', $lw ) || ZPREP_Reader_Words::on( 'ROLES', $lw ) ) {
			return true;
		}
		// never "Wall, [x]", "white [x]", "Jun [x]", "An with [x]"
		return '' !== $lw && 'C' === ZPREP_Reader_Words::known( $t[1] ) && ! $this->namey( $lw ) && ! self::name_day( $lw )
			&& ( ! ZPREP_Reader_Codes::rx( '/\p{Lu}/u', $t[1] ) || in_array( $lw, array( 'per', 'for', 'to', 'from', 'by', 'at', 'if', 'when', 'after', 'before', 'but', 'so', 're', 'cc', 'see' ), true ) );
	}

	/** After a cover: nothing, another one, a size or a count, or a lower-case ordinary word that is nobody's name. */
	private function clean_after( string $after ): bool {
		$punct = (bool) ZPREP_Reader_Codes::rx( '/^[ \t]*[,;:.\-–—()\/&]/u', $after );
		$after = ZPREP_Reader_Codes::rxr( '/^[\s,;:.\-–—()\/&"“”]+/u', '', $after );
		if ( '' === $after || self::MARK === $after[0] ) {
			return true;
		}
		if ( ZPREP_Reader_Codes::rx( '/^\[?\d/', $after ) ) {
			// a size or a count of things ("[x] - 3 panels 12 x 24"), never "[x] - 4", "[x] 2nd floor"
			if ( ! ZPREP_Reader_Codes::rx( '/^\[?\d{1,3}(?:\.\d{1,4})?[ \t]*(?:["”″\']|[x×](?![\p{L}])|by\b|in\b|ft\b|([\p{L}]+))/u', $after, $m ) ) {
				return false;
			}
			return empty( $m[1] ) || ( 'D' === ZPREP_Reader_Words::known( $m[1] ) && ! ZPREP_Reader_Words::on( 'DOING', ZPREP_Reader_Words::bare( $m[1] ) ) )
				|| in_array( ZPREP_Reader_Words::lower( $m[1] ), array( 'more', 'extra', 'additional', 'each', 'ea', 'pcs', 'pc' ), true );
		}
		if ( ! ZPREP_Reader_Codes::rx( '/^([\p{L}\p{M}]+)/u', $after, $t ) || ZPREP_Reader_Codes::rx( '/\p{Lu}/u', $t[1] ) ) {
			return false;   // "[x] Wall", "[x] #4"
		}
		$lw = ZPREP_Reader_Words::bare( $t[1] );
		$kn = ZPREP_Reader_Words::known( $t[1] );
		return ZPREP_Reader_Words::on( 'AFTER_COVER', $lw ) || ( ! $this->namey( $lw ) && ( 'C' === $kn || ( $punct && 'D' === $kn ) ) );   // never "[x] wall 12 x 24"
	}

	/** A day or a month that is also a name, or a brand: always written with a capital, and held to the rules of a name. */
	private static function name_day( string $lw ): bool {
		return ZPREP_Reader_Words::on( 'NAME_DAYS', $lw ) || ZPREP_Reader_Words::is_brand( $lw );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 6. Every number
	 * ────────────────────────────────────────────────────────────────── */

	private function every_number( string $line, bool $way_in ): bool {
		$entry = $way_in || (bool) ZPREP_Reader_Codes::rx( self::ENTRY_RE, $line );
		$phone = (bool) ZPREP_Reader_Codes::rx( self::PHONE_WORD_RE, $line );
		$dec   = '(?:\.(?:\d{1,3}|' . implode( '|', self::SIXTEENTHS ) . '))?';   // decimals: up to three, or four that are sixteenths of an inch
		$bare  = 0;
		$run   = array();   // numbers that are no size, one after another with only spaces, dashes or dots between
		ZPREP_Reader_Codes::rxa( '/\d+(?:[.\/:\-]\d+)*/', $line, $m, PREG_OFFSET_CAPTURE );
		foreach ( $m[0] as $h ) {
			$v      = $h[0];
			$at     = (int) $h[1];
			$len    = strlen( $v );
			$ismeas = $this->inside( 'all', $at, $len );
			$ishard = $this->inside( 'hard', $at, $len );
			$after  = substr( $line, $at + $len );
			$count  = ZPREP_Reader_Codes::rx( '/^\d{1,2}$/', $v ) && ( ( ZPREP_Reader_Codes::rx( '/^[ \t]+([\p{L}]+)/u', $after, $cm ) && 'D' === ZPREP_Reader_Words::known( $cm[1] ) )
				|| ( $at > 0 && '(' === $line[ $at - 1 ] && 0 === strpos( $after, ')' ) ) );   // "2 panels", "(4)"
			$list   = '' === trim( substr( $line, 0, $at ), " \t-•*" ) && ZPREP_Reader_Codes::rx( '/^[.)]/', $after ) && ZPREP_Reader_Codes::rx( '/^\d{1,3}$/', $v );   // "3." a list
			$range  = ZPREP_Reader_Codes::rx( '/^(\d{1,2})-(\d{1,2})$/', $v, $rg ) && (int) $rg[1] <= 12 && (int) $rg[2] <= 12;   // "8-12", "sides 1-4"; never "48-21"
			if ( ZPREP_Reader_Codes::rx( '/^\d{3}\.\d{4}$/', $v ) ) {
				$ok = $ishard && ! $phone && ZPREP_Reader_Codes::rx( '/^\d{3}' . $dec . '$/', $v );   // 100.0625 is a width; "office 555.5000 x 12" and "it is 555.5000" are not
			} elseif ( $ismeas || $count ) {
				$ok = ZPREP_Reader_Codes::rx( '/^\d{1,3}' . $dec . '(?:-\d{1,2}\/\d{1,2})?$|^\d{1,3}\/\d{1,2}$/', $v ) || $range
					|| ( $ishard && ZPREP_Reader_Codes::rx( '/^\d{1,2}-\d{1,3}' . $dec . '$/', $v ) );   // "2-12x24": a count and a size
			} else {
				$ok    = $list || $range || ZPREP_Reader_Codes::rx( '/^\d{1,2}' . $dec . '$/', $v ) || ZPREP_Reader_Codes::rx( '/^\d{1,2}\/\d{1,2}$/', $v );
				$bare += ( ! $list && ZPREP_Reader_Codes::rx( '/^\d{1,2}$/', $v ) ) ? 1 : 0;
			}
			if ( $ok && $entry && ! ( ( $ishard && ! ZPREP_Reader_Codes::rx( '/-/', $v ) ) || $count || $list ) ) {
				$ok = false;   // "gate 12", "door is 482", "gate 48-21 x 1": a way in, perhaps
			}
			if ( ! $ok ) {
				return $this->no( 'number' );
			}
			if ( $ismeas ) {
				$run = array();
				continue;
			}
			$run = ( $run && ZPREP_Reader_Codes::rx( '/^[ \t\-.]+$/', substr( $line, $run[1], $at - $run[1] ) ) ) ? array( $run[0] + 1, $at + $len, $run[2] && $len >= 2 ) : array( 1, $at + $len, $len >= 2 );
			if ( $run[0] >= 3 || ( 2 === $run[0] && $run[2] ) ) {
				return $this->no( 'digits' );   // "4 8 2 1", "48 21": a number spelled out in pieces
			}
		}
		return $bare < 4 || $this->no( 'singles' );   // digits given one by one
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 7. Every word, and every capital
	 * ────────────────────────────────────────────────────────────────── */

	private function every_word( string $line, bool $marks ): bool {
		ZPREP_Reader_Codes::rxa( "/[\p{L}\p{M}]+(?:['’][\p{L}\p{M}]+)*/u", $line, $m, PREG_OFFSET_CAPTURE );
		$verb = '(?:' . self::PERSON_VERBS . ')(?![\p{L}])';
		$ctx  = array(
			'line'  => $line,
			'lower' => (bool) ZPREP_Reader_Codes::rx( '/\p{Ll}/u', ZPREP_Reader_Codes::rxr( '/(?<![\p{L}])(?:[x×]|by)(?![\p{L}])/u', '', $line ) ),
			'mark'  => $marks && false !== strpos( $line, self::MARK ),
			// is a person on this line? What only a person does; a role; a covered detail
			'verb'  => (bool) ZPREP_Reader_Codes::rx( '/(?<![\p{L}])' . $verb . '/iu', $line ),
			'role'  => (bool) ZPREP_Reader_Codes::rx( '/(?<![\p{L}])(?:customers?|clients?|owners?|homeowners?|tenants?|landlord|installers?|techs?|estimator|crew|he|she|they|we)(?![\p{L}])/iu', $line ),
			// a row as the Estimates app writes it: "3. Item Name - description [size] × 2". Its name comes from the
			// billing catalog and is written in Title Case ("Tax and Installation Included")
			'item'  => ZPREP_Reader_Codes::rx( '/×[ \t]*\d{1,3}[ \t]*$/u', $line ) && ZPREP_Reader_Codes::rx( '/^([ \t]*\d{1,2}\.[ \t]+[^\r\n—\[×]*?)(?:[ \t]*(?:—|\[|×)|[ \t]+[\-–][ \t])/u', $line, $im ) ? strlen( $im[1] ) : 0,
		);
		$ctx['person'] = $ctx['mark'] || $ctx['verb'] || $ctx['role'];
		$prev          = null;   // the word before: { kind, cap, end, thing (may it be evidence for the next word), common (a name-like ordinary word), namey }
		foreach ( $m[0] as $h ) {
			$at  = (int) $h[1];
			$end = $at + strlen( $h[0] );
			foreach ( $this->glued as $g ) {
				if ( $at >= $g[0] && $end <= $g[1] ) {
					continue 2;   // "30th", "W112", "12x24": judged above
				}
			}
			$prev = $this->word( $h[0], $at, $end, $ctx, $prev );
			if ( null === $prev ) {
				return false;
			}
		}
		return true;
	}

	/** One word of the line. Returns what the next word may lean on, or null when this one holds the line (why() says so). */
	private function word( string $w, int $at, int $end, array $ctx, ?array $prev ): ?array {
		$line   = $ctx['line'];
		$lw     = ZPREP_Reader_Words::bare( $w );
		$before = substr( $line, 0, $at );
		$after  = substr( $line, $end );
		$cap    = (bool) ZPREP_Reader_Codes::rx( '/\p{Lu}/u', $w );
		if ( self::money_by_number( $lw, $before, $after, $line ) ) {
			return $this->stop( 'amount', $w );   // "price 450", "quoted 450", "45 price"; "priced into the total: 1 area" does not
		}
		// "asked", "price", "quoted" hold a line as the HELD words do when it has a number or a covered detail; in a plain
		// sentence ("Customer asked for a repair, and I quoted basic prices") they are ordinary words
		$holds     = ZPREP_Reader_Words::holds( $lw );
		$by_number = ! $holds && ZPREP_Reader_Words::on( 'HELD_BY_A_NUMBER', $lw ) && ZPREP_Reader_Codes::rx( '/[\d\x02]/', $line );
		if ( $by_number || $holds ) {
			// a contact word, a way in, money: only right before a detail that is already covered
			if ( ! ( $ctx['mark'] && ZPREP_Reader_Words::on( 'BEFORE_COVER', $lw ) && ZPREP_Reader_Codes::rx( '/^[.:#]?[ \t]*(?:(?:to|with|for|is|was|at)[ \t]+)?' . self::MARK . '/u', $after ) ) ) {
				return $this->stop( $by_number ? 'private_number' : 'private', $w );
			}
			return self::seen( 'B', $cap, $end );
		}
		$brand   = self::name_day( $lw );                                     // "Sun", "Jun", "March", a product's name: always with a capital, and a name
		$fine    = ZPREP_Reader_Words::capital_ok( $lw ) && ! ( $brand && $cap );   // a name-like one with a capital gets every rule a name gets
		$kind    = ZPREP_Reader_Words::known( $w );
		if ( ! $fine && ! $brand && ( '' === $kind || ZPREP_Reader_Words::is_town( $lw ) ) ) {
			return $this->stop( ZPREP_Reader_Words::is_town( $lw ) ? 'town' : 'unknown', $w );
		}
		$notname = $this->plainly_no_name( $lw, $cap, $before, $after );
		if ( isset( $this->names[ $lw ] ) && 'D' !== $kind && ! $notname && ! self::re_prefix( $lw, $after ) && ( $cap || ! ZPREP_Reader_Words::on( 'ORDINARY', $lw ) ) ) {
			return $this->stop( isset( $this->own[ $lw ] ) ? 'customer' : 'books', $w );
		}
		if ( 'an' === $lw && ZPREP_Reader_Codes::rx( '/^[ \t]+(?![aeiouhAEIOUH]|8|11(?!\d)|18(?!\d))[\p{L}\d]/u', $after ) ) {
			return $this->stop( 'article', $w );   // "AN WHITE 12 X 24": no article stands before "white"; somebody is called An
		}
		if ( ! $cap ) {
			return self::seen( $fine ? 'K' : $kind, false, $end, 'D' === $kind && ! ZPREP_Reader_Words::on( 'DOING', $lw ) );
		}
		if ( ZPREP_Reader_Words::on( 'NEVER_CAPITAL', $lw ) ) {
			return $this->stop( 'capital', $w );   // "Sun side gate", "Will back yard", "MARCH"
		}
		return $this->capital( $w, $lw, $kind, $before, $after, $at, $end, $ctx, $prev, array( 'brand' => $brand, 'fine' => $fine, 'notname' => $notname ) );
	}

	private function stop( string $code, string $word ): ?array {
		$this->no( $code, $word );
		return null;
	}

	private static function seen( string $kind, bool $cap, int $end, bool $thing = false, bool $common = false, bool $namey = false ): array {
		return array( 'kind' => $kind, 'cap' => $cap, 'end' => $end, 'thing' => $thing, 'common' => $common, 'namey' => $namey );
	}

	/**
	 * Not taken for part of a name the site knows, unless this note's own customer is called so: a role written as the
	 * one who acts ("Customer asked"; never a field, "Customer: ..."), "Why" opening a line before ":", and an everyday
	 * word in lower case ("repair").
	 */
	private function plainly_no_name( string $lw, bool $cap, string $before, string $after ): bool {
		if ( isset( $this->own[ $lw ] ) ) {
			return false;
		}
		return ( ZPREP_Reader_Words::on( 'ACTORS', $lw ) && ZPREP_Reader_Codes::rx( '/^[ \t]+' . self::JUST . '(?:(?:' . self::PERSON_VERBS . ')(?![\p{L}])|(?:need|needs|needed|found|reported|noticed)(?![\p{L}]))/iu', $after ) )
			|| ( ! $cap && ZPREP_Reader_Words::on( 'EVERYDAY', $lw ) )
			|| ( ZPREP_Reader_Words::on( 'OPENING_LABELS', $lw ) && '' === trim( $before, " \t-•*" ) && ZPREP_Reader_Codes::rx( '/^[ \t]*:/', $after ) );
	}

	/** A money word right beside a number ("price 450", "45 price", "price 15.00 → 18.00"). */
	private static function money_by_number( string $lw, string $before, string $after, string $line ): bool {
		return in_array( $lw, array( 'price', 'prices', 'priced', 'cost', 'costs', 'quote', 'quoted' ), true )
			&& ( ZPREP_Reader_Codes::rx( '/^[ \t:=\-]*(?:(?:is|was|of|at|about|approx|for|to)[ \t]+)?[$#]?\d/iu', $after ) || ZPREP_Reader_Codes::rx( '/\d[ \t]*$/', $before ) || ZPREP_Reader_Codes::rx( '/\d[ \t]*(?:→|->|to)[ \t]*\d/u', $line ) );
	}

	/** "re" written as a prefix before a hyphen and a thing ("Re-tile", "re-frame"). */
	private static function re_prefix( string $lw, string $after ): bool {
		return 're' === $lw && ZPREP_Reader_Codes::rx( "/^-([\p{L}][\p{L}'’]*)/u", $after, $m ) && 'D' === ZPREP_Reader_Words::known( $m[1] );
	}

	/** Something a piece is or has: a thing that is not what somebody does and not a word for counting. */
	private static function real_thing( string $w ): bool {
		$b = ZPREP_Reader_Words::bare( $w );
		return '' !== $w && 'D' === ZPREP_Reader_Words::known( $w ) && ! ZPREP_Reader_Words::on( 'DOING', $b ) && ! ZPREP_Reader_Words::on( 'GENERIC', $b );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * A capital
	 * ────────────────────────────────────────────────────────────────── */

	private function capital( string $w, string $lw, string $kind, string $before, string $after, int $at, int $end, array $ctx, ?array $prev, array $is ): ?array {
		$line   = $ctx['line'];
		$brand  = $is['brand'];
		$person = $ctx['person'];
		$thing  = 'D' === $kind;
		$role   = ZPREP_Reader_Words::on( 'ROLES', $lw );
		$day    = ZPREP_Reader_Words::on( 'DAYS', $lw );
		$acro   = ! ZPREP_Reader_Codes::rx( '/\p{Ll}/u', $w ) && ZPREP_Reader_Words::is_acronym( $lw );   // "HVAC", "LF"
		$doing  = $thing && ZPREP_Reader_Words::on( 'DOING', $lw );                                         // "Add", "Install", "Remake", "House"
		$gen    = $thing && ZPREP_Reader_Words::on( 'GENERIC', $lw );                                       // "All", "Total", "Size", "Item"
		$colour = ZPREP_Reader_Words::is_colour( $lw );
		$known  = isset( $this->names[ $lw ] );
		$namey  = ! $acro && ( ( ! $is['notname'] && $this->namey( $lw ) ) || $brand );
		$allup  = ! $ctx['lower'] || ( ! ZPREP_Reader_Codes::rx( '/\p{Ll}/u', $w ) && mb_strlen( $w, 'UTF-8' ) >= 2 );

		// where it stands
		$gap    = null !== $prev ? substr( $line, $prev['end'], $at - $prev['end'] ) : '';
		$first  = (bool) ZPREP_Reader_Codes::rx( '/(?:^|[.!?:;•*—–(=|\-\x{2500}-\x{257F}]|^[ \t]*\d{1,3}[.)])[ \t]*$/u', $before );
		$label  = (bool) ZPREP_Reader_Codes::rx( '/[\p{L}\d)\]"”][ \t]*[:;(|\-–—][ \t]*$/u', $before );      // after "Something:" or "Something -", not at the true start
		$adj    = null !== $prev && ZPREP_Reader_Codes::rx( '/^[ \t]*$/', $gap );                             // the word before stands right before this one
		$next   = self::next_word( $after );
		$nextd  = self::real_thing( $next );                                                                  // a thing comes next ("Wall panels", "Panel Brown")
		$nextn  = (bool) ZPREP_Reader_Codes::rx( '/^[ \t]*[\[(]?[x×]?[ \t]*\d+(?:\.\d+)?(?!\d|st\b|nd\b|rd\b|th\b|[ \t]*(?:am|pm)\b|:\d)|^[ \t]+(?:is|are|=)[ \t]+(?:(?:all|about|approx|only)[ \t]+)?\d{1,3}(?:\.\d+)?[ \t]*' . self::SIZED . '|^[ \t]+[WwHhLl][ \t]*[:=]?[ \t]*\d/iu', $after )
			&& ! ( $brand && ! $thing && ZPREP_Reader_Codes::rx( '/^[ \t]+(?:is|are)\b/u', $after ) );       // or a number ("Brown [12 x 24]", "Panels × 2", "Wall is 6", "Panel W: 14"); never "Sun is 82"
		$nextp  = ZPREP_Reader_Codes::rx( "/^[ \t]*[:\-–—,(|\/][ \t]*(?:[\[(]?\d+(?!\d|st\b|nd\b|rd\b|th\b|[ \t]*(?:am|pm)\b|:\d)|([\p{L}][\p{L}'’]*))/u", $after, $px ) && ( empty( $px[1] ) || self::real_thing( $px[1] ) );   // or one of them after a dash or a colon
		$eol    = '' === trim( $after, " \t.,;:!?)]|" );
		$prevd  = null !== $prev && $adj && $prev['thing'];                                                    // right after a thing ("Panel Brown", "All White")
		$prevdp = null !== $prev && $prev['thing'] && ZPREP_Reader_Codes::rx( '/^[ \t]*[\-–—:,(|\/][ \t]*$/u', $gap );   // or after one and a dash, a colon, a comma, a bracket
		$prevn  = (bool) ZPREP_Reader_Codes::rx( '/\d[ \t]*["”″\']{0,2}[ \t]*[\])]?[ \t,\-–—|]*$/u', $before );   // or after a number or the end of a size
		$color  = (bool) ZPREP_Reader_Codes::rx( '/\b(?:colou?rs?|finish|paint|painted|type|style|shape|panels?|pieces?|' . ZPREP_Reader_Words::pieces_alt() . ')[ \t]*[:=\-–—][ \t]*$/iu', $before )
			|| ( $colour && ZPREP_Reader_Codes::rx( '/^[ \t]*(?:•[ \t]*)?Line[ \t]+\d{1,3}(?:[ \t]*\([^()\r\n]{1,80}\))?:[ \t]*colou?r[ \t]+"(?:[^"\r\n]*"[ \t]*(?:→|->|to)[ \t]*")?$/iu', $before ) );   // a saved change: 'Line 2: color "White" → "Black"'
		$mainh  = ! $known && in_array( $lw, array( 'main', 'guest', 'pool', 'back', 'front', 'rear', 'upper', 'lower', 'little', 'small', 'old', 'new' ), true )
			&& ZPREP_Reader_Codes::rx( '/^[ \t]+(?:house|home)\b(?![ \t]+(?:wants?|said|says|called|is[ \t]+(?:home|out)))/iu', $after );   // "Main house"
		$cbef   = $colour && ! $person && $this->colour_before( $before, $after );
		$cctx   = $cbef || ( $colour && ! $person && ZPREP_Reader_Codes::rx( '/^[ \t]+(?:for|on)[ \t]+(?:the[ \t]+|all[ \t]+)?([\p{L}]+)/u', $after, $ft )
			&& ZPREP_Reader_Words::is_colourable( ZPREP_Reader_Words::bare( $ft[1] ) ) );                        // "Brown for the walls"; never "Brown in back unit"

		// first, everything that says PERSON beside it, whatever the word
		if ( $role && $ctx['lower'] && ! $first && in_array( $lw, array( 'he', 'she', 'they', 'we', 'it' ), true ) ) {
			return $this->stop( 'capital', $w );   // "per She", "the He job": a pronoun with a capital in the middle of a sentence is somebody's name
		}
		if ( ! $role && ! $acro && $this->reads_as_a_person( $w, $lw, $kind, $before, $after, $ctx, compact( 'brand', 'namey', 'known', 'thing', 'doing', 'gen', 'day', 'allup', 'first', 'nextd', 'nextn', 'prevd', 'prevn', 'mainh', 'cbef' ) + array( 'fine' => $is['fine'] ) ) ) {
			return $this->stop( 'capital', $w );
		}
		if ( $is['fine'] ) {
			return self::seen( 'K', true, $end );   // a day, "OK"
		}
		if ( $acro ) {
			return self::seen( $kind, true, $end );
		}

		// ... then where it stands. Every capitalised word must be explained.
		if ( 'C' === $kind && ! $brand ) {
			$opens = $role || ZPREP_Reader_Words::on( 'OPENERS', $lw ) || ZPREP_Reader_Words::on( 'SUBJECTS', $lw );
			$joins = in_array( $lw, array( 'on', 'and', 'of', 'to', 'in', 'for', 'with', 'the', 'at', 'by', 'or', 'a', 'per' ), true ) && $adj && $prev['cap'] && 'D' === $prev['kind']
				&& '' !== $next && ZPREP_Reader_Codes::rx( '/^\p{Lu}/u', $next ) && 'D' === ZPREP_Reader_Words::known( $next );   // "Install Panels On All Doors"
			if ( $allup ) {
				$ok = ! $namey && ( ! $person || $opens );                      // "do NOT cut"; never "WILL BROWN", "TENANT (AN) IS OK"
			} elseif ( $namey ) {
				$ok = $first && ! $person && ( $nextd || $mainh );              // "Main house", "Long panel"; never "Will need 2 more"
			} else {
				// an ordinary word opens a sentence only if it is one that does ("Need", "Also"), or stands in a billing item's name
				$ok = ( $first && $opens ) || $joins || $role
					|| ( $at < $ctx['item'] && ! $person && ! $this->namey( $lw ) && ZPREP_Reader_Words::on( 'ITEM_NAME', $lw ) );
			}
			return $ok ? self::seen( $kind, true, $end, false, $namey, $namey ) : $this->stop( 'capital', $w );
		}
		if ( ( $doing || $gen ) && ! $namey ) {
			// "Add", "Install", "Total", "All": opens a sentence, or stands in a run of capitalised things, or beside a number
			$run = ( $adj && $prev['cap'] && in_array( $prev['kind'], array( 'D', 'K' ), true ) ) || ( '' !== $next && ZPREP_Reader_Codes::rx( '/^\p{Lu}/u', $next ) && 'D' === ZPREP_Reader_Words::known( $next ) );
			if ( ! $allup && ! ( $first || $run || $prevn || $nextn || $prevdp || ( $at < $ctx['item'] && ! $person ) ) ) {
				return $this->stop( 'capital', $w );
			}
			return self::seen( $kind, true, $end, ! $doing, false, false );
		}
		// a thing, a colour, a brand: only with a thing, a number or a size right beside it, after "Color:", or (where nothing
		// on the line says person) alone at the start of a line or before a dash and a thing
		if ( ZPREP_Reader_Words::first_name_thing( $lw ) && ! $prevd && ! $prevn
			&& ( ( '' !== $next && ZPREP_Reader_Codes::rx( '/^\p{Lu}/u', $next ) && $this->namey( ZPREP_Reader_Words::bare( $next ) ) )
				|| ( null !== $prev && $prev['cap'] && $prev['namey'] && ZPREP_Reader_Codes::rx( '/^[ \t]*,[ \t]*$/', $gap ) ) ) ) {
			return $this->stop( 'capital', $w );   // "Clay Brown 12 x 24", "White, Clay"
		}
		$mine   = isset( $this->own[ $lw ] );                                  // this note's own customer is called so: only right beside a thing
		$nexti  = ZPREP_Reader_Codes::rx( '/^[ \t]+(?:is|are)[ \t]+(?:all[ \t]+)?([\p{L}]+)/u', $after, $ni ) && self::real_thing( $ni[1] );   // "House is Brown"
		$told   = ! $person && ZPREP_Reader_Codes::rx( '/(?<![\p{L}])(?:add|remove|delete|drop|omit|skip|change|replace|swap|recolou?r|paint|make|cut|more|another|extra|additional|one|two|three|four|five|six|seven|eight|nine|ten|each|every|all|both|no' . ( $namey ? '' : '|the|a|an|this|that|these|those|other|same' ) . ')[ \t]+$/iu', $before );   // "Add one more Panel.", "Change Panel to white"
		$strong = $color || $nextd || $prevd || ( ! $mine && ( $nextn || $prevn || $prevdp || ( ( $nexti || $told ) && ! $person ) ) );
		$weak   = ! $person && ! $mine && ( $cctx || ( $nextp && ( $first || $label ) ) || ( $first && ! $label && $eol )
			|| ( $at < $ctx['item'] && ZPREP_Reader_Words::is_plain_piece( $lw ) )   // "4. Widget cover [10 x 10] × 4": one of the business's pieces that is nobody's name, in an item's name
			|| ( $first && ! $label && ZPREP_Reader_Words::is_heading( $lw ) )       // "Panels to cover: …": a plural thing opening a line is a heading
			|| ( $first && ! $known && ZPREP_Reader_Words::is_fitted( $lw ) && ZPREP_Reader_Codes::rx( '/^[ \t]+install(?:ation|ed|s)?(?![\p{L}])/iu', $after ) ) );   // "1. Panel Installation - …"
		if ( ! ( $allup && ! $namey && ! $person ) && ! ( $strong || $weak ) ) {
			return $this->stop( 'capital', $w );                                // "see Brown about 2 panels", "Lead: Brown", "Installer: Jun"
		}
		if ( ! $allup && null !== $prev && $prev['cap'] && $prev['common'] && ZPREP_Reader_Codes::rx( '/^[ \t\-]*$/', $gap ) ) {
			return $this->stop( 'capital', $w );                                // "Will Brown", "Will-Brown" is two words too
		}
		return self::seen( $kind, true, $end, $thing && ! $doing, 'C' === $kind && $namey, $namey );
	}

	/** The word right after ("Wall panels", "Panel (large)", "Under-frame"), past an acronym ("Garage HVAC panel"). */
	private static function next_word( string $after ): string {
		if ( ! ZPREP_Reader_Codes::rx( "/^(?:[ \t]+\(?|-)([\p{L}][\p{L}'’]*)/u", $after, $m ) ) {
			return '';
		}
		$next = $m[1];
		if ( ! ZPREP_Reader_Codes::rx( '/\p{Ll}/u', $next ) && ZPREP_Reader_Words::is_acronym( ZPREP_Reader_Words::bare( $next ) ) && ZPREP_Reader_Codes::rx( "/^[ \t]+\(?[\p{L}]+[ \t]+([\p{L}][\p{L}'’]*)/u", $after, $m ) ) {
			$next = $m[1];
		}
		return $next;
	}

	/** A colour where only a colour can stand: "Change to Brown", "all in White", "House is Tan", "White not Black". */
	private function colour_before( string $before, string $after ): bool {
		return ZPREP_Reader_Codes::rx( '/(?<![\p{L}])(?:in|all|it|them|both|not|and|or)[ \t]+$/iu', $before )
			|| ZPREP_Reader_Codes::rx( '/(?<![\p{L}])(?:change[ds]?|changing|switch(?:ed|ing)?|swap(?:ped)?|recolou?r(?:ed)?|paint(?:ed)?|go|going|went)(?![\p{L}])[^.;:!?]{0,40}[ \t]to[ \t]+$/iu', $before )
			|| ( ZPREP_Reader_Codes::rx( '/([\p{L}]+)[ \t]+to[ \t]+$/u', $before, $tb ) && self::real_thing( $tb[1] ) )   // "panels to Brown"; never "next to Brown"
			|| ( ZPREP_Reader_Codes::rx( '/([\p{L}]+)[ \t]+(?:is|are|was)[ \t]+$/u', $before, $sb ) && 'D' === ZPREP_Reader_Words::known( $sb[1] ) )
			|| ( ZPREP_Reader_Codes::rx( '/^[ \t]+(?:not|and|or|instead[ \t]+of)[ \t]+([\p{L}]+)/iu', $after, $ct ) && ZPREP_Reader_Words::is_colour( ZPREP_Reader_Words::bare( $ct[1] ) ) );
	}

	/** Does what stands beside a capitalised word say it is a person? $f: what is known of the word and its place. */
	private function reads_as_a_person( string $w, string $lw, string $kind, string $before, string $after, array $ctx, array $f ): bool {
		$beside = $f['prevd'] || $f['prevn'];
		if ( ZPREP_Reader_Codes::rx( "/['’]s$/iu", $w ) || ZPREP_Reader_Codes::rx( "/^['’]s?(?![\p{L}])/u", $after )
			|| ZPREP_Reader_Codes::rx( '/^[ \t]+(?:job|jobs|residence|property|family|estate|account|file|lead)\b/iu', $after )
			|| ZPREP_Reader_Codes::rx( '/^[\s\-–—,(=]+(?:(?:is[ \t]+)?(?:the|our)[ \t]+)?(?:owner|tenant|customer|client|homeowner|landlord|renter|manager|neighbou?r|installer|tech|estimator|salesperson|foreman|crew|rep)\b|^[ \t]+from[ \t]+the[ \t]+office\b/iu', $after ) ) {
			return true;   // "Brown's", "The Wall job", "Brown - owner", "Clay White the tenant"
		}
		$way = ! $f['known'] && in_array( $lw, array( 'back', 'front', 'rear', 'side', 'left', 'right', 'north', 'south', 'east', 'west', 'upper', 'lower' ), true );
		if ( ! $f['mainh'] && ! $way && ZPREP_Reader_Codes::rx( '/^[ \t]+(?:house|home|place|garage|yard|residence)\b/iu', $after ) && ! ( $f['thing'] && ! $f['namey'] && ! $f['brand'] && $beside ) ) {
			return true;   // "the Brown house", "the Brown garage"; never "Main house"
		}
		if ( ( $f['namey'] || $f['thing'] ) && ! $f['mainh'] && ! $beside && ! $f['doing'] && ! $f['gen'] && ! ( ZPREP_Reader_Words::is_place( $lw ) && ! $f['known'] )
			&& ZPREP_Reader_Codes::rx( '/^[ \t]+(?:(?:side|back|front|rear|left|right|upper|lower)[ \t]+)?(?:gates?|fence|yard|driveway|doors?|porch|patio|entry|entrance|property|shed|barn)\b/iu', $after ) ) {
			return true;   // "Brown side gate", "Wall back yard", "the Brown fence": whose it is, not what colour
		}
		if ( ! ( ZPREP_Reader_Words::is_fitted( $lw ) && ! $f['known'] ) && ! $f['doing'] && ! $f['gen'] && ! $beside
			&& ZPREP_Reader_Codes::rx( '/^[ \t]+(?:install|installation|remake|remeasure|recount|recut|appointment|schedule|order|estimate|project|visit' . ( $f['namey'] ? '|measurements?' : '' ) . ')\b/iu', $after ) ) {
			return true;   // "the Post install", "Brown measurements"; never "Panel Installation", "BASE MEASUREMENTS"
		}
		if ( ZPREP_Reader_Codes::rx( '/^[ \t]+' . self::JUST . '(?:wants?|wanted|said|says|called|asked|emailed|texted|approved|declined|agreed|signed|paid|ordered|cancelled|canceled|rescheduled|prefers|preferred|likes|liked|lives|works|decided|requested|confirmed|mentioned|knows|knew|thinks|thought|arrived|booked|showed|saw|came|went|gave|sent|got)\b/iu', $after )
			|| ZPREP_Reader_Codes::rx( '/^[ \t]+(?:(?:does|did|do)(?:n[\'’]?t|[ \t]+not)[ \t]+(?:want|show|answer|like|call|pay|care|know|need)|will[ \t]+not|would[ \t]+like|might[ \t]+cancel|must[ \t]+approve|(?:is|was|will[ \t]+be)[ \t]+(?:the[ \t]+|an?[ \t]+|very[ \t]+)?(?:home|out|fine|ok|okay|away|back|happy|upset|aware|there|here|gone|owner|tenant|customer|landlord|old|single)|has[ \t]+an?\b|out[ \t]+(?:until|till|of|all))\b/iu', $after ) ) {
			return true;   // what only a person does: "Brown just wants white", "Brown is the owner"
		}
		if ( ( $f['namey'] || ( 'C' === $kind && ! $f['fine'] && ! ZPREP_Reader_Words::on( 'SUBJECTS', $lw ) ) ) && ZPREP_Reader_Codes::rx( $this->helper_re( $lw, $f['namey'], $ctx['person'] ), $after ) ) {
			return true;   // "Brown not home", "Will ok with Friday", "An needs 2"; never "Wall is 6 not 4", "This needs 2", "Also changed to white"
		}
		if ( ! $f['day'] ) {
			if ( ( ZPREP_Reader_Codes::rx( self::PERSON_BEFORE_RE, $before ) && ! ( $f['allup'] && ! $f['namey'] && ( $f['doing'] || $f['gen'] ) ) )   // never "=== SALESPERSON ADJUSTMENT NOTES"
				|| ZPREP_Reader_Codes::rx( '/\b(?:job|jobs|lead|leads|estimate|order|account|file|invoice|quote|for|to|from|re|cc|site|house|home|residence|property|family|bill|billing|sold|remake|unit|apt)(?:[ \t]*#?[ \t]*\d{1,3})?[ \t]{0,40}[:\-–—=][ \t]{0,40}["“(]?$/iu', $before )
				|| ZPREP_Reader_Codes::rx( '/(?<![\p{L}])\p{Lu}\.[ \t]{0,3}$/u', $before ) ) {
				return true;   // "Customer 2: Brown", "Job: Brown", "unit 2: Brown", "A. Wall"
			}
			if ( ZPREP_Reader_Codes::rx( '/\b(?:for|per|from|to|with|by|at|on|in|near|c\/o|see|saw|show|let|give|bring|send|fyi|remind|notify|invoice|bill|charge|refund)[ \t]+["“(\[]?$/iu', $before )
				&& ! $f['cbef'] && ( $f['namey'] || ( ! $f['thing'] && ! $f['fine'] ) || ( $f['thing'] && ! ( $f['nextd'] || $f['nextn'] ) ) ) ) {
				return true;   // "Remake for Brown", 'for "Brown"'; "for Door panels" and "Change to Brown" pass
			}
		}
		$small = array( 'also', 'plus', 'only', 'just', 'still', 'maybe', 'probably', 'now', 'then', 'and', 'or', 'but', 'so', 'yes', 'ok', 'okay', 'if', 'when', 'since', 'not', 'no', 'is', 'are', 'was', 'be' );
		if ( 'C' === $kind && ! $f['fine'] && ! ZPREP_Reader_Words::on( 'SUBJECTS', $lw ) && ! in_array( $lw, $small, true )
			&& ZPREP_Reader_Codes::rx( '/^[ \t]+(?:took|found|made|tried|used|started|stopped|waited|planned|skipped|checked|checking|looked|kept|ok|okay|still[ \t]+(?:waiting|thinking)|not[ \t]+(?:sure|available|home|happy|ready|there)|here|there|available|to[ \t]+confirm|our|at[ \t]+\d|\d{1,2}(?::\d\d)?[ \t]*(?:am|pm)\b)(?![\p{L}])/iu', $after ) ) {
			return true;   // "Skip ok with Friday", "Do took the old panels", "Skip at 3"
		}
		// a person's verb on the line and nobody named by a role or a cover: the capital may be whose verb it is
		return $ctx['verb'] && ! $ctx['role'] && ! $ctx['mark'] && ! $f['day'] && ( 'C' === $kind || $f['doing'] || $f['gen'] )
			&& ! ( $f['first'] && ZPREP_Reader_Codes::rx( '/^(?:' . self::PERSON_VERBS . ')$/iu', $w ) );   // "Skip already approved", "An just wants white"
	}

	/** What follows a name and not a thing: "needs", "has", "will", "is" (but not a size or, where nobody is on the line, a colour). */
	private function helper_re( string $lw, bool $namey, bool $person ): string {
		if ( $namey ) {
			$tail = 'left|ok|okay|away|home|not|moved|changed|added|(?:is|was)(?!' . ( $person ? '' : '[ \t]+(?:all[ \t]+)?(?:' . ZPREP_Reader_Words::colours_alt() . ')\b|' )
				. '[ \t]+(?:not[ \t]+)?(?:(?:all|about|approx|only)[ \t]+)?\d{1,3}(?:\.\d+)?[ \t]*' . self::SIZED . ')';
		} else {
			$small = array( 'also', 'plus', 'only', 'just', 'still', 'maybe', 'probably', 'now', 'then', 'and', 'or', 'but', 'so', 'yes', 'ok', 'okay', 'both', 'same', 'if', 'when', 'since', 'not', 'no' );
			$tail  = 'is|was' . ( in_array( $lw, $small, true ) ? '' : '|left|moved|changed|added' );
		}
		return '/^[ \t]+(?:needs|needed|has|had|will|would|can|could|should|may|might|must|does|did|' . $tail . ')\b/iu';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * 8. A region after a name ("Brown NY", "Panel, OR")
	 * ────────────────────────────────────────────────────────────────── */

	/** Region letters that are also ordinary words or measures: a region only after a word and a comma. */
	const REGION_WORDS = 'OR|IN|OK|ME|ID|ON';

	private function no_region( string $line ): bool {
		$own = ZPREP_Reader_Words::region_code();
		if ( '' !== $own && ! preg_match( '/^(?:' . self::REGION_WORDS . ')$/', $own )
			&& ZPREP_Reader_Codes::rx( '/(?<![\p{L}])' . preg_quote( $own, '/' ) . '(?![\p{L}])(?![ \t]+(?:' . ZPREP_Reader_Words::pieces_alt() . ')(?![\p{L}]))/u', $line ) ) {
			return $this->no( 'region', $own );
		}
		if ( ZPREP_Reader_Codes::rx( '/\p{Lu}[\p{L}\'’]*,[ \t]*(' . self::REGION_WORDS . ')(?![\p{L}])/u', $line, $m ) ) {
			return $this->no( 'region', $m[1] );
		}
		return true;
	}
}
