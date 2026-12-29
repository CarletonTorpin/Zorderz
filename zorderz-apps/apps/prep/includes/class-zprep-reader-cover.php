<?php
/**
 * Zorderz Prep — which lines of a job's notes may leave for the Ai.
 *
 * The site's coder (ZDZ_Private) replaces the customers it knows, streets, phones, e-mails and entry codes. A note also
 * holds what no coder can know: a neighbour's first name, a town, "nobody home after four". So Prep covers first, by one
 * rule: A LINE LEAVES WHOLE ONLY WHEN EVERYTHING ON IT IS EXPLAINED. Every word is on a list (ZPREP_Reader_Words), every
 * number is written as a size or a count, every capital has a reason to be there, and nothing has the shape of a phone,
 * a street, a town, a web address, money, or says where a person is or how to get in. The rule does not look for names:
 * a line with anything on it that is not on the lists stays here, whatever that thing is.
 *
 * Where the apps write an item's name (the head of a row, a saved change), a name that is exactly the catalog's is the
 * business's own, whatever words and numbers are in it: the line is judged with a plain word in its place.
 *
 * For a line that does not pass, in this order:
 *   1. what the coder knows on it, and every word of a name on the site's books, becomes "[private N]", and the line
 *      leaves when the rest passes the same rule with only a joining word beside a cover ("Spoke to [private 1], wants
 *      one more");
 *   2. after a field's name from a closed list ("Customer:", "Address:") the value is covered and the name stays;
 *   3. a row in the apps' own layout ("3. <words> [12" x 24"] × 2") has its words covered as one and keeps its number, its
 *      size and its count, so a word nobody has told Prep about costs no piece; a colour or a shape right before the size
 *      stays with it;
 *   4. the whole line is covered.
 * "[private N]" is plain words to the coder and the router. uncover() puts the words back for the person at the screen;
 * an entry code comes back as its marker, never as its digits.
 *
 * NOTHING IS LOST WITHOUT A WORD: a covered line that could change a row (a size, a count, a piece, "add", "instead"), and
 * a row whose words were covered, is kept in held(), word for word with the reason, and the office is told to read it. A
 * line longer than LINE_MAX, one a pattern breaks on, and what a note holds past NOTE_MAX are held the same way.
 *
 * WHAT CAN STILL LEAVE, because nothing on the line can tell: a name that is itself a listed word, written exactly where
 * that word would stand ("Brown 12 x 24"), or typed in lower case. No phone, street, town, mail address, entry code or
 * word off the lists leaves with it.
 *
 * One object per read. Pure apart from the coder and the word lists: no log, no storage, no call.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Reader_Cover {

	/** A line longer than this is never a measurement: it is held back whole, unread by any pattern. */
	const LINE_MAX = ZPREP_Reader_Line::LINE_MAX;
	/** A note is read up to here (bytes); no job's notes come near it. */
	const NOTE_MAX = 120000;

	/** Where a detail was covered, while a line is judged. */
	const MARK = ZPREP_Reader_Line::MARK;

	/* ─────────────────────────────────────────────────────────────────
	 * Patterns. English, as the lists are.
	 * ────────────────────────────────────────────────────────────────── */

	/** A field's name, from a closed list: only after one of these is a value covered and the name kept. */
	const LABEL_RE = '/^[ \t\-•*]*(?:(?:(?:customer|client|owner|homeowner|tenant|billing|mailing|service|job|site|property)[ \t]+)?(?:name|address|phone|cell|mobile|tel|fax|email|e-mail|contact)|customer|client|owner|homeowner|tenant|contact|city|state|zip|(?:estimate|invoice|est|inv)(?:[ \t]*(?:#|no\.?|number))?|lead|salesperson|sales[ \t]+rep|installer|estimator|notes?|attn|date|install[ \t]+date|scheduled)[ \t]*:$/iu';

	/** A person's field in any of its shapes ("Customer:", "Customer 2:", "Tenant (unit 2):", "Site contact -"): its value is a name. */
	const NAME_LABEL_RE = '/^[ \t\-•*]*(?:(?:site|job|billing|primary|second|main|new|old)[ \t]+)?(?:customers?|cust|clients?|owners?|homeowners?|tenants?|landlord|contacts?|installers?|name)(?:[ \t]+(?:name|contact|info))?(?:[ \t]*(?:#?[ \t]*\d{1,2}|\([^)\r\n]{0,24}\)))?[ \t]*(?:[:=;\/\-–—]|\.{2,})/iu';

	/** The same, cut into the field's name and everything after it, for a field written in an odd shape. */
	const ODD_FIELD_RE = '/^((?:[\-•*][ \t]*)?(?:(?:site|job|billing|primary|second|main|new|old)[ \t]+)?(?:customers?|cust|clients?|owners?|homeowners?|tenants?|landlord|contacts?|installers?|name)(?:[ \t]+(?:name|contact|info))?)((?:[ \t]*(?:#?[ \t]*\d{1,2}|\([^)\r\n]{0,24}\)))?[ \t]*(?:[=;\/\-–—]|\.{2,}|:(?=[ \t]*:)).*|(?:[ \t]*(?:#?[ \t]*\d{1,2}|\([^)\r\n]{0,24}\)))+[ \t]*:.*)$/iu';

	/** The fields whose value may stand on the line under them. */
	const VALUE_BELOW_RE = '/^[ \t\-•*]*(?:(?:(?:customer|client|owner|homeowner|tenant|billing|mailing|service|job|site|property)[ \t]+)?(?:name|address|phone|cell|mobile|tel|fax|email|e-mail|contact)|customers?|cust|clients?|owners?|homeowners?|tenants?|landlord|contacts?|installers?)[ \t]*[:=\-–—]?$/iu';

	/** Of those, the ones that name a person. */
	const PERSON_BELOW_RE = '/^[ \t\-•*]*(?:customers?|cust|clients?|owners?|homeowners?|tenants?|landlord|contacts?|installers?|name)\b/iu';

	/** The fields whose value is never a measurement: covered, and never shown. */
	const DETAIL_LABEL_RE = '/^[ \t\-•*]*(?:(?:(?:customer|client|owner|homeowner|tenant|billing|mailing|service|job|site|property)[ \t]+)?(?:address|phone|cell|mobile|tel|fax|email|e-mail)|city|state|zip|(?:estimate|invoice|est|inv)(?:[ \t]*(?:#|no\.?|number))?|lead|date|install[ \t]+date|scheduled)[ \t]*:/iu';

	/** A word that says a number near it may be a way in, for what is shown to the person and put back. */
	const WAY_IN_RE = '/(?<![\p{L}])(?:gates?|doors?|garage|shed|lockbox|lock|keypad|alarm|codes?|combo|combination|keys?|entry|entrance|access)(?![\p{L}])|get[ \t]+in\b/iu';

	/** Lines the apps write that can never change a row: a stamp, a total, a log line, a photo link, a price change. Covered, and never shown. */
	const MACHINE_RE = '/^[ \t]*(?:\[Zorderz\b|(?:Note written|Change saved|Measurements added|Change saved in the app):|Updated:[ \t]*\d|(?:Estimate|Invoice)[ \t]*#[ \t]*\d+[^\r\n]*(?:·|-)[ \t]*saved by\b|\(Saved from the Estimates app|Photo[ \t]*\d+:[ \t]*\S|(?:•[ \t]*)?Line[ \t]+\d+(?:[ \t]*\([^()\r\n]{1,80}\))?:[ \t]*price\b|(?:Estimate|New)[ \t]+Total:|\*[ \t]*(?:Property[ \t]+)?Location\b|\((?:Measured after the estimate|Measurement photos|Field measurements|Written when a count))/iu';

	/** One row of a measurement block as the apps lay it out: its number, its words, one size in square brackets, its count, and nothing more. */
	const ROW_RE = '/^((?:\d{1,3}[.)]|[•\-*])[ \t]+)(\S.*?)([ \t]*\[[ \t]*\d{1,3}(?:\.\d{1,4})?[ \t]*["”″]?[ \t]*[x×][ \t]*\d{1,3}(?:\.\d{1,4})?[ \t]*["”″]?[ \t]*\](?:[ \t]*[x×][ \t]*\d{1,3})?)$/iu';

	/** A whole row, one size or none: its number, everything between, and its count. */
	const ITEM_ROW_RE = '/^([ \t]*\d{1,3}[.)][ \t]+)(\S.*×[ \t]*\d{1,3}[ \t]*)$/u';

	/** What may stand right after the item's name on it: a dash, the size, the count. */
	const AFTER_ITEM_RE = '/[ \t]+[\-–—][ \t]+|[ \t]*\[|[ \t]*×/u';

	/** The changes to an item the Estimates app saves, each with the item's name in the middle. */
	const ITEM_CHANGES = array(
		'/^([ \t]*(?:[•\-*][ \t]+)?Line[ \t]+\d{1,3}[ \t]*\()([^\[\]]+)(\):[ \t]*\S.*)$/u',
		'/^([ \t]*(?:[•\-*][ \t]+)?(?:Added|Removed):[ \t]+)([^\[\]]+?)([ \t]+\(quantity[ \t]+\d{1,3}\)[ \t]*)$/u',
		'/^([ \t]*(?:[•\-*][ \t]+)?Line[ \t]+\d{1,3}[ \t]+(?:added|removed):[ \t]+)([^\[\]]+?)([ \t]*)$/u',
		'/^([ \t]*(?:[•\-*][ \t]+)?)([^\[\]]+?)(:[ \t]+quantity[ \t]+changed[ \t]+from[ \t]+\S.*)$/u',
	);

	/** A change line the Estimates app saves may open with the document it was made on. */
	const ON_DOCUMENT_RE = '/^([ \t]*(?:[•\-*][ \t]*)?On (?:invoice|estimate) #)(\d{1,12})(:[ \t]+)(\S.*)$/u';

	/* ─────────────────────────────────────────────────────────────────
	 * One read
	 * ────────────────────────────────────────────────────────────────── */

	/** @var object the site's coder. */
	private $coder;
	/** @var array<string,string> '[private 1]' => the words it stands for. */
	private $cover = array();
	/** @var array<int,array{line:string,why:array}> the held lines that could change a row. */
	private $held = array();
	/** @var int short numbers covered on a line that has a size. */
	private $numbers = 0;
	/** @var array<string,true> every word of every name the site knows, and of this note's own person fields. */
	private $names = array();
	/** @var array<string,true> the words of the name in this note's own person fields. */
	private $own = array();
	/** @var ZPREP_Reader_Line the rule each line is held to, with this note's names. */
	private $rule;
	/** @var bool did the last cover() fail as a whole? Nothing may then be sent. */
	private $failed = false;

	public function __construct( $coder ) {
		$this->coder = $coder;
		$this->rule  = new ZPREP_Reader_Line();
	}

	/** How many details and lines were covered. */
	public function covered(): int {
		return count( $this->cover );
	}

	/** The held lines that could change a row, in the note's order: [ { line, why: [ code, word ] } ]. For the office only. */
	public function held(): array {
		return $this->held;
	}

	/** Short numbers covered beside a size (an entry code on a line with "12 x 24"). */
	public function numbers(): int {
		return $this->numbers;
	}

	public function failed(): bool {
		return $this->failed;
	}

	/**
	 * The note as it may leave. '' when the cover could not do its work (failed() says so): nothing is then sent.
	 */
	public function cover( string $text ): string {
		$this->cover   = array();
		$this->held    = array();
		$this->numbers = 0;
		$this->names   = array();
		$this->own     = array();
		$this->failed  = false;
		if ( '' === trim( $text ) ) {
			return $text;
		}
		$rest = 0;
		if ( strlen( $text ) > self::NOTE_MAX ) {
			$cut  = (int) strrpos( substr( $text, 0, self::NOTE_MAX ), "\n" );
			$rest = strlen( $text ) - $cut;
			$text = ZPREP_Reader_Codes::utf8( substr( $text, 0, $cut + 1 ) );
		}
		$text = self::plain_characters( $text );
		try {
			$this->names = $this->known_names();
			$lines       = preg_split( '/(\r\n|\r|\n)/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
			if ( ! is_array( $lines ) ) {
				throw new RuntimeException( 'pattern' );
			}
			$this->learn_own_names( $lines );
			$this->rule = new ZPREP_Reader_Line( $this->names, $this->own );
			$out        = $this->cover_lines( $lines );
		} catch ( Throwable $e ) {
			$this->cover  = array();
			$this->held   = array();
			$this->failed = true;
			return '';
		}
		if ( $rest > 0 ) {
			/* translators: %d: how many characters */
			$this->hold( sprintf( __( '(the rest of this note, about %d more characters, was not read: it is too long)', 'zorderz' ), $rest ), array( 'rest', '' ) );
		}
		return $out;
	}

	/** Look-alike characters a pasted text carries, as the plain ones: a typographic hyphen is "-", a zero-width character is nothing, a hard or thin space is a space. */
	private static function plain_characters( string $text ): string {
		$plain = preg_replace(
			array( '/[\x{2010}\x{2011}\x{2012}\x{2043}\x{2212}\x{FE63}\x{FF0D}]/u', '/[\x{00AD}\x{200B}-\x{200F}\x{2060}\x{FEFF}]/u', '/[\x{00A0}\x{2007}\x{2009}\x{200A}\x{202F}]/u' ),
			array( '-', '', ' ' ),
			$text
		);
		return is_string( $plain ) ? $plain : $text;   // not text at all: left as it is, and the patterns below hold it back
	}

	/** Every word of every name the coder knows (customers, people on the books, the team). */
	private function known_names(): array {
		$names = array();
		$idx   = method_exists( $this->coder, 'index' ) ? (array) $this->coder->index() : array();
		foreach ( array( 'surname', 'first', 'ledger', 'other', 'team' ) as $k ) {
			foreach ( array_keys( (array) ( $idx[ $k ] ?? array() ) ) as $name ) {
				foreach ( (array) preg_split( '/[^\p{L}]+/u', ZPREP_Reader_Words::lower( (string) $name ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
					if ( strlen( (string) $w ) >= 2 ) {
						$names[ (string) $w ] = true;
					}
				}
			}
		}
		return $names;
	}

	/** The name in this note's own person fields, in any of their shapes, or on the line under a bare one. */
	private function learn_own_names( array $lines ): void {
		$under = false;
		foreach ( $lines as $li => $line ) {
			$line = (string) $line;
			if ( 1 === $li % 2 || '' === trim( $line ) || strlen( $line ) > self::LINE_MAX || ! preg_match( '/[\p{L}\d]/u', $line ) ) {
				continue;   // a rule of dashes under "Customer:" is not its value
			}
			$val = null;
			if ( $under ) {
				$val   = $line;
				$under = false;
			} elseif ( preg_match( self::NAME_LABEL_RE, $line, $lm ) ) {
				$val = (string) substr( $line, strlen( $lm[0] ) );
				if ( '' === trim( $val ) ) {
					$under = true;
					$val   = null;
				}
			} elseif ( preg_match( self::VALUE_BELOW_RE, rtrim( $line ) ) && preg_match( self::PERSON_BELOW_RE, $line ) ) {
				$under = true;
			}
			if ( null === $val ) {
				continue;
			}
			// a name is written with capitals; with none in the value, a short value is taken whole
			$caps = preg_match_all( "/(?<![\p{L}])\p{Lu}[\p{L}'’]+/u", $val, $cm ) ? $cm[0] : array();
			$ws   = $caps ? $caps : (array) preg_split( '/[^\p{L}]+/u', $val, -1, PREG_SPLIT_NO_EMPTY );
			if ( ! $caps && count( $ws ) > 4 ) {
				continue;
			}
			foreach ( array_slice( $ws, 0, 12 ) as $w ) {
				foreach ( (array) preg_split( '/[^\p{L}]+/u', ZPREP_Reader_Words::lower( (string) $w ), -1, PREG_SPLIT_NO_EMPTY ) as $one ) {
					if ( strlen( (string) $one ) >= 2 && ! in_array( $one, array( 'and', 'or', 'the', 'mr', 'mrs', 'ms', 'dr', 'jr', 'sr' ), true ) ) {
						$this->own[ (string) $one ]   = true;
						$this->names[ (string) $one ] = true;
					}
				}
			}
		}
	}

	/** Each line in turn: as written, with its details covered, or held back. */
	private function cover_lines( array $lines ): string {
		$out   = '';
		$under = false;   // the line before was a bare field name: this one is its value
		foreach ( $lines as $li => $line ) {
			$line = (string) $line;
			if ( 1 === $li % 2 || '' === trim( $line ) ) {
				$out .= $line;
				continue;
			}
			if ( $under && ! preg_match( '/[\p{L}\d]/u', $line ) ) {
				$out .= $line;   // a rule of dashes: the value is still to come
				continue;
			}
			$value = $under;
			$under = false;
			$lead  = strspn( $line, " \t" );
			$body  = rtrim( substr( $line, $lead ), " \t" );
			$tail  = (string) substr( $line, $lead + strlen( $body ) );
			if ( strlen( $line ) > self::LINE_MAX ) {
				// never a measurement: held back unread by any pattern, and its start shown
				$short = $this->seal_ways_in( ZPREP_Reader_Codes::utf8( substr( $body, 0, 400 ) ) ) . ' …';
				$this->hold( $short, array( 'long', '' ) );
				$out .= $this->hide( $short );
				continue;
			}
			try {
				$refused = array();   // why the line could not go, the best reason first
				if ( ! $value ) {
					if ( strlen( $body ) <= 60 && ZPREP_Reader_Codes::rx( self::VALUE_BELOW_RE, $body ) ) {
						$under = true;   // "Customer:", "Address:" and nothing more: the next line is its value
						$out  .= $line;
						continue;
					}
					if ( $this->rule->may_leave( $line ) || self::own_line( $line ) ) {
						$out .= $line;
						continue;
					}
					$refused = array( $this->rule->why() );
					if ( $this->names_an_item( $line ) ) {
						$out .= $line;
						continue;
					}
					$as_sent = $this->with_details_covered( $line, $body, $refused );
					if ( null === $as_sent ) {
						$as_sent = $this->on_a_document( $line );
					}
					if ( null === $as_sent ) {
						$as_sent = $this->as_a_field( $line, $body, $lead, $tail, $refused );
					}
					if ( null === $as_sent ) {
						$as_sent = $this->as_a_row( $line, $body, $lead, $tail, $refused );
					}
					if ( null !== $as_sent ) {
						$out .= $as_sent;
						continue;
					}
				}
				if ( self::signal( $body, $value ) && ! ZPREP_Reader_Codes::rx( self::MACHINE_RE, $body ) ) {
					$shown = $this->seal_ways_in( $body );
					$this->hold( $shown, $value ? array( 'field', '' ) : self::best_reason( $refused, $shown ) );
				}
				$out .= substr( $line, 0, $lead ) . $this->hide( $this->seal_ways_in( $body ) ) . $tail;
			} catch ( Throwable $e ) {
				// a pattern broke on this line: it is held back whole, and shown
				$safe = $this->seal_ways_in( $body );
				$this->hold( $safe, array( 'broke', '' ) );
				$out .= substr( $line, 0, $lead ) . $this->hide( $safe ) . $tail;
			}
		}
		return $out;
	}

	/**
	 * A line that holds the exact name of one of the business's items where the apps write it: may it leave with a plain
	 * word in the name's place? Never asked of a sentence somebody typed, where an item's name may be a person's, nor of a
	 * name with a word of this note's own customer in it.
	 */
	private function names_an_item( string $line ): bool {
		foreach ( self::item_places( $line ) as $p ) {
			if ( ! ZPREP_Reader_Words::is_item_name( $p[1] ) ) {
				continue;
			}
			foreach ( (array) preg_split( '/[^\p{L}]+/u', ZPREP_Reader_Words::lower( $p[1] ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
				if ( isset( $this->own[ (string) $w ] ) ) {
					return false;
				}
			}
			// "4. Side Gate - 12": on a row, a number beside a way in stays one ("box of 12" is a pack); in a saved change the numbers are counts
			$way_in = $p[3] && ZPREP_Reader_Codes::rx( ZPREP_Reader_Line::ENTRY_RE, ZPREP_Reader_Codes::rxr( '/(?<![\p{L}])box[ \t]+of(?![\p{L}])/iu', '', $p[1] ) );
			return $this->rule->may_leave( $p[0] . 'panel' . $p[2], false, $way_in );
		}
		return false;
	}

	/** Where an item's name may stand on a line the apps wrote: [ what is before it, the name, what is after, is it a row ], the longest name first. */
	private static function item_places( string $line ): array {
		foreach ( self::ITEM_CHANGES as $re ) {
			if ( ZPREP_Reader_Codes::rx( $re, $line, $m ) ) {
				return array( array( $m[1], $m[2], $m[3], false ) );
			}
		}
		if ( ! ZPREP_Reader_Codes::rx( self::ITEM_ROW_RE, $line, $m ) || ! ZPREP_Reader_Codes::rxa( self::AFTER_ITEM_RE, $m[2], $cuts, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		$out = array();
		foreach ( array_reverse( $cuts[0] ) as $c ) {
			$out[] = array( $m[1], substr( $m[2], 0, (int) $c[1] ), substr( $m[2], (int) $c[1] ), true );
		}
		return $out;
	}

	/** Way 1: the line with every known detail covered, when what is left may leave. $refused gains the reason when it may not. */
	private function with_details_covered( string $line, string $body, array &$refused ): ?string {
		$marked = $this->mark_line( $line );
		if ( null === $marked ) {
			return null;
		}
		if ( ! $this->rule->may_leave( $marked[0], true, $marked[2] ) ) {
			$why = $this->rule->why();
			if ( null !== $why && 'beside' !== $why[0] ) {
				array_unshift( $refused, $why );   // ... nor with its details covered, for something else on it: that reason first
			}
			return null;
		}
		$i    = 0;
		$said = false;
		$size = ZPREP_Reader_Codes::has_size( str_replace( self::MARK, ']', $marked[0] ) );
		$out  = ZPREP_Reader_Codes::rxr(
			'/\x02/',
			function () use ( &$i, &$said, $marked, $size ) {
				$d              = $marked[1][ $i++ ] ?? array( 'show' => '', 'num' => false, 'said' => false );
				$this->numbers += ( $size && $d['num'] ) ? 1 : 0;   // a short number covered beside a size: said
				$said           = $said || ! empty( $d['said'] );
				return $this->hide( (string) $d['show'] );
			},
			$marked[0]
		);
		if ( $said ) {
			$this->hold( $this->seal_ways_in( $body ), array( 'part', '' ) );
		}
		return $out;
	}

	/** "On invoice #1001: Line 2: quantity 1 to 2": the document's number is covered, and the change is judged by itself. */
	private function on_a_document( string $line ): ?string {
		if ( ! ZPREP_Reader_Codes::rx( self::ON_DOCUMENT_RE, $line, $m ) || ! ( $this->rule->may_leave( $m[4] ) || $this->names_an_item( $m[4] ) ) ) {
			return null;
		}
		return $m[1] . $this->hide( $m[2] ) . $m[3] . $m[4];
	}

	/** Way 2: a field's name stays and its value is covered; a value that could change a row is shown. */
	private function as_a_field( string $line, string $body, int $lead, string $tail, array $refused ): ?string {
		$head = substr( $line, 0, $lead );
		if ( ZPREP_Reader_Codes::rx( self::ODD_FIELD_RE, $body, $pf ) ) {
			// a person's field in an odd shape ("Customer 2: …", "Tenant (unit 2): …", "Customer - …"): everything after its name is covered
			if ( self::signal( $pf[2], true ) ) {
				$shown = $this->seal_ways_in( $body );
				$this->hold( $shown, self::best_reason( $refused, $shown ) );
			}
			if ( ZPREP_Reader_Codes::rx( '/^([ \t]*(?:[:=;\/\-–—]|\.{2,})[:=;\/\-–—. \t]*)(\S.*)$/u', $pf[2], $sv ) ) {
				return $head . $pf[1] . $sv[1] . $this->hide( $this->seal_ways_in( $sv[2] ) ) . $tail;   // "Customer - [private 1]"
			}
			return $head . $pf[1] . ' ' . $this->hide( $this->seal_ways_in( ltrim( $pf[2], " \t" ) ) ) . $tail;   // "Customer [private 1]" for "Customer 2: ..."
		}
		$colon = strpos( $body, ':' );
		if ( false === $colon || $colon > 60 || '' === trim( (string) substr( $body, $colon + 1 ) ) || ! ZPREP_Reader_Codes::rx( self::LABEL_RE, substr( $body, 0, $colon + 1 ) ) ) {
			return null;
		}
		$label = substr( $body, 0, $colon + 1 );   // "Customer: [private 1]"
		$rest  = (string) substr( $body, $colon + 1 );
		$gap   = strspn( $rest, " \t" );
		$val   = (string) substr( $rest, $gap );
		if ( ! ZPREP_Reader_Codes::rx( self::DETAIL_LABEL_RE, $label ) && ! ZPREP_Reader_Codes::rx( self::MACHINE_RE, $body )
			&& self::signal( $val, (bool) ZPREP_Reader_Codes::rx( self::NAME_LABEL_RE, $label ) ) ) {
			$shown = $this->seal_ways_in( $body );
			$this->hold( $shown, self::best_reason( $refused, $shown ) );
		}
		return $head . $label . substr( $rest, 0, $gap ) . $this->hide( $this->seal_ways_in( $val ) ) . $tail;
	}

	/**
	 * Way 3: a row whose words may not go. They are covered as one, all but a colour or a shape set apart right before the
	 * size: the plan is cut from it. What is left is held to the same rule as any line, and the row is shown.
	 */
	private function as_a_row( string $line, string $body, int $lead, string $tail, array $refused ): ?string {
		if ( ! ZPREP_Reader_Codes::rx( self::ROW_RE, $body, $m ) || ZPREP_Reader_Codes::rx( '/×|\d[ \t]*["”″]?[ \t]*x[ \t]*\d/iu', $m[2] ) ) {
			return null;   // not such a row, or a second size among its words: a piece would be lost
		}
		$words = $m[2];
		$look  = '';
		if ( ZPREP_Reader_Codes::rx( '/^(.*\S)([ \t]+[\-–—][ \t]+|[ \t]*,[ \t]+(?=\p{Ll}))(\p{L}+(?:[ \t]+\p{L}+){0,2})$/u', $words, $p ) && $this->is_a_look( $p[3] ) ) {   // never "Example-White", nor "Example, White": those are names
			$words = $p[1];
			$look  = $p[2] . ZPREP_Reader_Words::lower( $p[3] );   // a capital beside a cover could be the other half of a name
		}
		if ( ! $this->rule->may_leave( self::MARK . $m[3], true ) || ( '' !== $look && ! $this->rule->may_leave( $look . $m[3] ) ) ) {
			return null;
		}
		$shown = $this->seal_ways_in( $body );
		$this->hold( $shown, self::best_reason( $refused, $shown ) );
		return substr( $line, 0, $lead ) . $m[1] . $this->hide( $this->seal_ways_in( $words ) ) . $look . $m[3] . $tail;
	}

	/** Colours or a shape, and nobody's name here ("white", "half circle"). */
	private function is_a_look( string $words ): bool {
		$all = true;
		foreach ( (array) preg_split( '/[ \t]+/', $words, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$lw = ZPREP_Reader_Words::bare( (string) $w );
			if ( isset( $this->names[ $lw ] ) ) {
				return false;
			}
			$all = $all && ZPREP_Reader_Words::is_colour( $lw );
		}
		return $all || ZPREP_Reader_Words::is_shape_run( $words );
	}

	private function hold( string $line, array $why ): void {
		$this->held[] = array( 'line' => $line, 'why' => $why );
	}

	/** The cover for some words: the same words get the same one. */
	private function hide( string $plain ): string {
		$k = array_search( $plain, $this->cover, true );
		if ( false === $k ) {
			$k                 = '[private ' . ( count( $this->cover ) + 1 ) . ']';
			$this->cover[ $k ] = $plain;
		}
		return (string) $k;
	}

	/** Covered details put back in an answer (JSON-escaped: an answer is JSON). Only the ones this read made. */
	public function uncover( string $text ): string {
		if ( ! $this->cover || false === stripos( $text, '[private' ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/\[private[ \t]*(\d+)\]/iu',
			function ( $m ) {
				$k = '[private ' . (int) $m[1] . ']';
				if ( ! isset( $this->cover[ $k ] ) ) {
					return $m[0];
				}
				$j = json_encode( (string) $this->cover[ $k ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				return is_string( $j ) && strlen( $j ) >= 2 ? substr( $j, 1, -1 ) : (string) $this->cover[ $k ];
			},
			$text
		);
	}

	/* ─────────────────────────────────────────────────────────────────
	 * What is on a line
	 * ────────────────────────────────────────────────────────────────── */

	/** Is this a line Prep or the Estimates app writes itself, word for word? Sent as written. */
	public static function own_line( string $line ): bool {
		$t = trim( $line );
		if ( '' === $t ) {
			return false;
		}
		if ( in_array( $t, self::own_lines(), true ) ) {
			return true;
		}
		$mark  = defined( 'ZPREP_CONTRACT_MEAS_MARKER' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER' ) : 'ZDZ Measurements';
		$mark2 = defined( 'ZPREP_CONTRACT_MEAS_MARKER2' ) ? (string) constant( 'ZPREP_CONTRACT_MEAS_MARKER2' ) : 'FULL MEASUREMENTS';
		return (bool) preg_match( '/^=+[ ]*' . preg_quote( $mark, '/' ) . '(?:[ ]*[\-–—]+[ ]*(?:' . preg_quote( $mark2, '/' ) . '|MEASUREMENTS ADDED|CHANGES SAVED|CHANGED IN BILLING))*[ ]*=+$/u', $t )
			|| (bool) preg_match( '/^--- Adjustment note \d{1,3} ---$/', $t )
			|| self::team_line( $t );
	}

	/**
	 * Is this the line the Estimates app writes for the team when the business keeps which side something is on (its option
	 * zest_side_notes)? Only the business's own names, "left", "right" and that app's fixed words are on it: nothing anybody
	 * typed on the job.
	 */
	private static function team_line( string $t ): bool {
		if ( 0 !== strpos( $t, 'Team: ' ) || ! function_exists( 'get_option' ) ) {
			return false;
		}
		$list = class_exists( 'ZEST_Side_Notes' ) ? ZEST_Side_Notes::config() : get_option( 'zest_side_notes', array() );
		$text = static function ( $v ): string { return is_string( $v ) && '' !== trim( $v ) ? preg_quote( trim( $v ), '/' ) : '(?!)'; };
		$side = '(?:left|right)';
		$one  = array();
		foreach ( is_array( $list ) ? $list : array() as $n ) {
			if ( ! is_array( $n ) ) {
				continue;
			}
			$from  = is_array( $n['seen_from'] ?? null ) ? array_values( $n['seen_from'] ) : array( 'front', 'back' );
			$usual = $text( $from[0] ?? '' );
			$other = $text( $from[1] ?? '' );
			$name  = $text( $n['name'] ?? '' );
			$opp   = $text( is_array( $n['opposite'] ?? null ) ? ( $n['opposite']['name'] ?? '' ) : '' );
			$said  = "{$name}: {$side} (?:\\(as seen from {$usual}\\)|as seen from {$other} \\({$side} from {$usual}\\))";
			$there = "{$opp}: {$side} \\((?:as the notes say|on the other side)\\)";
			$one[] = "(?:{$said}(?: - {$there})?|{$there})(?:\\. CHECK: the notes put \"{$opp}\" on the {$side}, but \"{$name}\" on the {$side} means {$side}\\.)?";
		}
		$row = '(?:' . implode( '|', $one ) . ')';
		return $one && 1 === preg_match( '/^Team: ' . $row . '(?:\. ' . $row . ')*$/u', $t );
	}

	/** Headings and fixed sentences the two apps put into a note, in English and as this site shows them. */
	private static function own_lines(): array {
		$own = array(
			'-- LINE ITEMS (with measurements) --',
			__( '-- LINE ITEMS (with measurements) --', 'zorderz' ),
			'-- PHOTOS AND SKETCHES --',
			__( '-- PHOTOS AND SKETCHES --', 'zorderz' ),
			'(Measurement photos for the team, not the customer)',
			__( '(Measurement photos for the team, not the customer)', 'zorderz' ),
			'(Measured after the estimate was made. The estimate and any invoice were NOT changed, and there are no prices here. This block replaces any earlier measurement block on this lead.)',
			__( '(Measured after the estimate was made. The estimate and any invoice were NOT changed, and there are no prices here. This block replaces any earlier measurement block on this lead.)', 'zorderz' ),
		);
		foreach ( array( 'BASE_HEAD', 'ADJUST_HEAD', 'ADJUST_RULE' ) as $c ) {
			if ( class_exists( 'ZPREP_Crm' ) && defined( 'ZPREP_Crm::' . $c ) ) {
				$own[] = (string) constant( 'ZPREP_Crm::' . $c );
			}
		}
		return $own;
	}

	/**
	 * Could this line change a row? A size, a thing (not "house" or "install" alone), "add" or "instead", a number in
	 * words, or a number of up to three digits that is no part of a telephone number. $strict: a size or an instruction
	 * only (the value of a name field is not a row).
	 */
	public static function signal( string $line, bool $strict = false ): bool {
		if ( strlen( $line ) > self::LINE_MAX ) {
			return true;
		}
		if ( preg_match( '/\d[ \t]*(?:["”″\']{1,2})?[ \t]*(?:[x×X]|by)[ \t]*\d/u', $line ) ) {
			return true;
		}
		if ( preg_match_all( "/[\p{L}\p{M}]+/u", $line, $m ) ) {
			foreach ( $m[0] as $w ) {
				$lw = ZPREP_Reader_Words::bare( $w );
				if ( ZPREP_Reader_Words::on( 'SIGNAL', $lw ) ) {
					return true;
				}
				if ( ! $strict && ( ZPREP_Reader_Words::may_open( $w ) || ( 'D' === ZPREP_Reader_Words::known( $w ) && ! ZPREP_Reader_Words::on( 'QUIET', $lw ) )
					|| ZPREP_Reader_Words::on( 'NUMBER_WORDS', $lw ) ) ) {
					return true;
				}
			}
		}
		if ( $strict ) {
			return false;
		}
		$t = preg_replace( '/\S+@\S+|\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]?\d{4}|\d{4,}/u', ' ', $line );
		return is_string( $t ) ? (bool) preg_match( '/\d/', $t ) : true;
	}

	/**
	 * $text with every entry code replaced by the coder's own marker, for what is shown or put back: an entry code is
	 * never put back, for anyone. When the coder's answer cannot be laid over the text, no run of three digits is.
	 */
	private function seal_ways_in( string $text ): string {
		try {
			$laid = ZPREP_Reader_Codes::lay_over( $this->coder, $text );
			if ( is_array( $laid ) ) {
				$out = '';
				foreach ( $laid as $seg ) {
					if ( isset( $seg['run'] ) ) {
						$out .= $seg['run'];
						continue;
					}
					$cut = self::cut_marker( $seg['toks'] );
					$out .= '' !== $cut ? $cut : $seg['gap'];
				}
				$out = $laid ? $out : $text;
				if ( preg_match( self::WAY_IN_RE, $out ) ) {
					// a way in the coder did not recognise as one ("Keypad 4821 Brown door", "lockbox 12 then 34"): its digits are not shown
					$dots = preg_replace(
						array( '/(?<![\d.])\d{3,}(?![\d.]|[ \t]*(?:["”″]|[x×]\b|in\b|ft\b))/u', '/\d+([ \t]*,?[ \t]*then[ \t]+)\d+/iu', '/(sealed\][ \t]*,?[ \t]*(?:then|and|&|\+|\/|-)[ \t]*)\d+/iu' ),
						array( '•••', '••$1••', '$1••' ),
						$out
					);
					$out = is_string( $dots ) ? $dots : __( '[a line of the note]', 'zorderz' );
				}
				return $out;
			}
		} catch ( Throwable $e ) {
			unset( $e );
		}
		$masked = preg_replace( '/\d{3,}/', '•••', $text );
		return is_string( $masked ) ? $masked : __( '[a line of the note]', 'zorderz' );
	}

	/** The cut marker among a sealed run's codes ("[gate code sealed]"), or ''. */
	private static function cut_marker( array $toks ): string {
		$cut = '';
		foreach ( $toks as $t ) {
			$cut = '[' === $t[0] ? $t : $cut;
		}
		return $cut;
	}

	/**
	 * One line with every detail the coder knows on it, and every word of a name on the books that is no ordinary word,
	 * marked: [ the line with MARK for each, the details, is there a way in on it? ], or null when there is none or the
	 * coder's answer cannot be laid over the line. A thing, or a measurement in sixteenths, that the coder sealed by
	 * itself is left as written for may_leave() to judge (only when the coder's own record says the sealed words are
	 * exactly these). A title goes into its name's cover ("Mr. [x]" says a little about a person; "[x]" nothing).
	 */
	private function mark_line( string $line ): ?array {
		if ( false !== strpos( $line, self::MARK ) || strlen( $line ) > self::LINE_MAX ) {
			return null;
		}
		$laid = ZPREP_Reader_Codes::lay_over( $this->coder, $line );
		if ( null === $laid ) {
			return null;
		}
		$out  = $laid ? '' : $line;
		$gaps = array();
		foreach ( $laid as $seg ) {
			if ( isset( $seg['run'] ) ) {
				$out .= $seg['run'];
				continue;
			}
			$gap  = (string) $seg['gap'];
			$same = 1 === count( $seg['toks'] ) && ZPREP_Reader_Codes::rx( '/^⟦e:([A-Za-z0-9_\-]*)⟧$/u', $seg['toks'][0], $tm ) && $this->coder->open( $tm[1] ) === $gap;
			if ( $same && ( ZPREP_Reader_Guard::lone_word( $gap ) || ZPREP_Reader_Codes::rx( '/^\d{3}\.\d{4}$/', $gap ) ) ) {
				$out .= $gap;
				continue;
			}
			$cut    = self::cut_marker( $seg['toks'] );
			$out   .= self::MARK;
			$gaps[] = array(
				'show' => '' !== $cut ? $cut : $gap,
				'num'  => (bool) ZPREP_Reader_Codes::rx( '/^\D*(?:\d\D*){1,6}$/', $gap ),
				// a count and listed words the coder took for a street ("2 Small Square"): the person is told
				'said' => '' === $cut && ZPREP_Reader_Codes::rx( '/^\d{1,3}[ \t]+(\S.*)$/u', $gap, $gm ) && self::all_listed( $gm[1] ),
			);
		}
		$segs = explode( self::MARK, $out );
		$out  = '';
		$all  = array();
		foreach ( $segs as $si => $seg ) {
			$out .= ZPREP_Reader_Codes::rxr(
				"/[\p{L}\p{M}]+(?:['’][\p{L}\p{M}]+)*/u",
				function ( $m ) use ( &$all ) {
					$lw = ZPREP_Reader_Words::bare( $m[0] );
					if ( isset( $this->names[ $lw ] ) && '' === ZPREP_Reader_Words::known( $m[0] ) && ! ZPREP_Reader_Words::on( 'HELD', $lw ) ) {
						$all[] = array( 'show' => $m[0], 'num' => false, 'said' => false );
						return self::MARK;
					}
					return $m[0];
				},
				$seg
			);
			if ( $si < count( $segs ) - 1 ) {
				$out  .= self::MARK;
				$all[] = $gaps[ $si ];
			}
		}
		if ( ! $all ) {
			return null;
		}
		$parts = explode( self::MARK, $out );
		$out   = '';
		$last  = count( $parts ) - 1;
		foreach ( $parts as $pi => $part ) {
			if ( $pi < $last && ZPREP_Reader_Codes::rx( '/(?<![\p{L}])((?:mr|mrs|ms|miss|dr|sir|madam)\.?[ \t]+)$/iu', $part, $tm ) && 0 !== strpos( (string) $all[ $pi ]['show'], '[' ) ) {
				$part               = substr( $part, 0, strlen( $part ) - strlen( $tm[1] ) );
				$all[ $pi ]['show'] = $tm[1] . $all[ $pi ]['show'];
			}
			$out .= $part . ( $pi < $last ? self::MARK : '' );
		}
		$way = (bool) preg_match( ZPREP_Reader_Line::ENTRY_RE, $line );
		foreach ( $all as $d ) {
			$way = $way || 0 === strpos( (string) $d['show'], '[' );   // an entry code was covered on this line
		}
		return array( $out, $all, $way );
	}

	/** Is every word of $words on a list? */
	private static function all_listed( string $words ): bool {
		foreach ( (array) preg_split( '/[ \t]+/', $words, -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			if ( '' === ZPREP_Reader_Words::known( (string) $w ) ) {
				return false;
			}
		}
		return true;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Why a line was held, for the office
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * The first reason that may be told. One that names a word the shown line does not hold (a part the coder seals, an
	 * entry code) is not given: it would put back what the seal keeps.
	 *
	 * @param array  $refused [ [ code, word ]|null, ... ], the best first.
	 * @param string $shown   the line as the office sees it.
	 */
	private static function best_reason( array $refused, string $shown ): array {
		$sealed = false;
		foreach ( $refused as $no ) {
			if ( ! is_array( $no ) || '' === (string) ( $no[0] ?? '' ) ) {
				continue;
			}
			$word = (string) ( $no[1] ?? '' );
			if ( '' === $word || 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $word, '/' ) . '(?![\p{L}\p{N}])/u', $shown ) ) {
				return array( (string) $no[0], $word );
			}
			$sealed = $sealed || false !== strpos( $shown, 'sealed]' );
		}
		return array( $sealed ? 'sealed' : 'else', '' );
	}

	/** A reason in plain words. */
	public static function reason_text( array $why ): string {
		$w = (string) ( $why[1] ?? '' );
		switch ( (string) ( $why[0] ?? '' ) ) {
			case 'long':
				return __( 'the line is too long for Prep to read', 'zorderz' );
			case 'character':
				return __( 'it has a character Prep does not read', 'zorderz' );
			case 'sign':
				return __( 'it has a sign Prep does not read', 'zorderz' );
			case 'money':
				return __( 'it has a money sign', 'zorderz' );
			case 'web':
				return __( 'it has the shape of an email or a web address', 'zorderz' );
			case 'code':
				return __( 'it already holds a code for a private detail', 'zorderz' );
			case 'phone':
				return __( 'it has the shape of a phone number', 'zorderz' );
			case 'place':
				return __( 'it names a town', 'zorderz' );
			case 'spelled':
				return __( 'a number is spelled out word by word', 'zorderz' );
			case 'halves':
				return __( 'a number is given in two halves (“… then …”)', 'zorderz' );
			case 'where':
				return __( 'it says where a person is or how to get in', 'zorderz' );
			case 'street':
				return __( 'a number and the words beside it read like a street address', 'zorderz' );
			case 'glued':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” runs letters and digits together, and not as a size is written', 'zorderz' ), $w );
			case 'beside':
				return __( 'a private detail on it stands beside something that could be part of a name or an address', 'zorderz' );
			case 'number':
				return __( 'it has a number that is not written as a size or a count', 'zorderz' );
			case 'digits':
				return __( 'it has numbers one after another, the way a code is given', 'zorderz' );
			case 'singles':
				return __( 'it has digits given one by one', 'zorderz' );
			case 'amount':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” stands beside a number', 'zorderz' ), $w );
			case 'private':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” is one of the words that keep a line private (a person, a way to reach them, a way in, or money)', 'zorderz' ), $w );
			case 'private_number':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” keeps a line with a number in it private (money, or what a person asked)', 'zorderz' ), $w );
			case 'town':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” is the name of a town', 'zorderz' ), $w );
			case 'unknown':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” is not a word Prep knows', 'zorderz' ), $w );
			case 'customer':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” is part of this note’s customer name', 'zorderz' ), $w );
			case 'books':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” is part of a name on the site’s books', 'zorderz' ), $w );
			case 'article':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” stands where no article can: it may be a name', 'zorderz' ), $w );
			case 'capital':
				/* translators: %s: a word of the line */
				return sprintf( __( '“%s” has a capital where a name could stand', 'zorderz' ), $w );
			case 'region':
				/* translators: %s: letters of the line */
				return sprintf( __( 'it has “%s” after a word, as an address does', 'zorderz' ), $w );
			case 'part':
				return __( 'part of it was kept private; the Ai was shown the rest', 'zorderz' );
			case 'field':
				return __( 'it is the value of the field named on the line above it', 'zorderz' );
			case 'broke':
				return __( 'Prep could not read the line safely', 'zorderz' );
			case 'rest':
				return __( 'the note is too long: the rest was not read', 'zorderz' );
			case 'sealed':
				return __( 'part of it is kept sealed, so the reason is not shown', 'zorderz' );
		}
		return __( 'a capital, a number or a shape Prep cannot place', 'zorderz' );
	}
}
