<?php
/**
 * ZDZ_Plain_Letter: ZDZ_Plain_Words for running text, a letter, a note, or a question in somebody's own words.
 *
 * A letter is told in everyday words, so there one that is a name too is held only where it stands as one: with a capital in
 * the middle of a sentence, beside another name, after "Dear", "my wife", or "thanks to", before what somebody did ("Will
 * was"), alone on a line, in its head, or in its signature. A word that is in no list is held in any case.
 *
 * What is held comes back: hold() gives each word to its caller, who keeps the list of what stands for what
 * (ZDZ_LLM_Stand_Ins). So a word too many costs little here, and a name too few does. NAME is said of a word that is a name or
 * is written like one, WORD of one that is only unknown.
 *
 * WHAT IT CANNOT SEE: an everyday word that is a name and stands like an everyday word, above all in a text without capitals.
 * And what a text tells in everyday words is told, with nobody's name on it.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-plain-words.php';

class ZDZ_Plain_Letter extends ZDZ_Plain_Words {

	/** How a stand-in may come back: "[NAME-1]", "[name 1]", "[ NAME-1's ]", or "NAME-1" with its brackets lost. The number says which. */
	const STAND_IN = '/\\\\?\[\s*(?i:name|word|email|phone|address|amount|link|number)[\s_\-\x{2010}-\x{2015}\x{2212}]{0,3}(\d+)\s*([\'’]s)?\s*\\\\?\]|(?<![\p{L}\p{N}])(?:(?i:name|word|email|phone|address|amount|link)[\-\x{2010}-\x{2015}\x{2212}]|(?:NAME|WORD|EMAIL|PHONE|ADDRESS|AMOUNT|LINK)[ _\-\x{2010}-\x{2015}\x{2212}])(\d+)(?!\d)/u';

	/** What somebody does: before one of these an everyday word is a name ("Will was", "May and"). */
	const DID      = 'was were is did does came comes has had and went got made took gave explained showed arrived installed measured called worked helped answered treated really who from also sent told said recommended referred fixed repaired replaced cleaned finished completed returned spoke assisted provided handled walked listened responded followed arranged scheduled ordered knew kept left stayed assured offered put built cut hung mounted set removed texted emailed suggested noticed used brought drove tried found felt thought understood saw ran stood wrote taught spent lent held won met paid became began broke chose forgot hit led lost meant rang read sat shook slid stuck swept threw wore let wants needs says asks asked wanted needed';
	const DOES_TOO = 'could would should must always never even just still only can here';

	/** First names that are everyday words and in no list of names. */
	const ALSO_FIRST = 'al cal cam cat charity charly chip con coop doc dutch ed finly honor justo kit marly maverick min mo patience red reg river rod skip sky storm sunny tex tilly trip westly win';

	/** First names that say little else where a name can stand; of the others ("Will", "Hope", "Summer") the words beside them must say so. */
	const MOSTLY_NAMES = 'al april bill bonita buddy cal cam charly chip clay don dusty ed guy jan julian june justo kit marvin max mo penny reg rod rusty skip tex tilly ty val walker wm';

	/** Before an everyday word that is itself: "the bill", "last summer", "so rich"; and before what somebody does: "we hope", "to skip". */
	const OF_A_THING = 'a an the your our my his her its their this that these those last next in of on every each any some no very so too more most quite really as than one two three four five six old new good great nice little big first second';
	const TO_DO      = 'i you we they he she it to not would could can cannot might should please just do did does lets and';
	/** Before a person. */
	const OF_A_PERSON = 'thank thanks thx to for by with from is was named name called and installer installers technician technicians tech techs worker workers crew salesman saleslady salesperson rep lady gentleman dear hi hello hey per ask asked saw meet met had have loved love appreciated told recommend contact guys tell give compliment commend let gave tip promote hire about go done';

	/** Little words that are names in a line of their own: "An Fenwillow". */
	const LITTLE_NAMES = 'an my so thu hung do le be ha ho bao ai mai sun min';

	/** What a sign-off says, before the name. */
	const BYE = '(?:(?:so|very|many|much|with|and|warm(?:est)?|kind(?:est)?|best|sincere(?:st)?|deep(?:est)?|our|my|all|the|a|again)[ \t]+)*(?:thanks|thank you|thx|regards|best|wishes|sincerely|cheers|gratefully|gratitude|appreciation|respectfully|appreciatively|love|yours|truly|take care|warmly|blessings|god bless(?: you)?|happy (?:holidays|new year|homeowners?|customers?|client)|merry christmas|have an?(?: \p{L}+){1,3}|talk soon|gracias)(?:[ \t]+(?:again|so|very|much|a lot|a million|truly|sincerely|all|everyone|both|you|guys|team|folks|friends|everybody|gentlemen))*';

	/**
	 * A text with every person in it given away: each held word, address, or phone goes to $put( kind, words ), which gives what
	 * stands there instead. One word at a time, so that a first and a last name are two.
	 *
	 * @param string   $text  The text. Codes and marks in it (⟦e:…⟧, [private 1], [gate code sealed]) stay as they are.
	 * @param callable $put   Gets NAME, WORD, EMAIL, PHONE, ADDRESS, LINK (with $sums also AMOUNT and NUMBER) and the words.
	 * @param string[] $plain Words that are things and nobody's name in this text: a search, an app's product words.
	 * @param string[] $known Names somebody typed beside it.
	 * @param bool     $sums  Hold sums, dates of birth, long numbers, and the like too.
	 * @return string|null null when there is nothing to look with: then nothing may be sent.
	 */
	public static function hold( $text, callable $put, array $plain = array(), array $known = array(), bool $sums = true ): ?string {
		if ( ! self::ready() ) {
			return null;
		}
		$text = self::own_marks( $text );
		$text = self::shapes( self::cut_codes( $text ), $put, $sums ); // an access code never comes back
		$text = null === $text ? self::GONE : self::marks( $text, $put, true, $sums );
		if ( self::GONE === $text ) {
			return null; // a pattern gave up on this text: then none of it goes
		}
		$t = self::letter( $text, self::own_keys( array( 'last_name' => implode( ' ', $known ) ) ), self::mentioned( implode( ' ', $plain ) ), $sums );
		return null === $t ? null : self::joined( $t, $put );
	}

	/** A text's own "[NAME-1]" as "(name 1)", so that no answer opens it to a word held back somewhere else. $brackets: only one in brackets. */
	public static function own_marks( $text, bool $brackets = false ): string {
		return (string) preg_replace_callback( self::STAND_IN, static function ( $m ) use ( $brackets ) {
			return $brackets && '[' !== substr( ltrim( $m[0], '\\' ), 0, 1 ) ? $m[0]
				: '(' . strtolower( trim( (string) preg_replace( '/[^\p{L}\p{N}\'’]+/u', ' ', $m[0] ) ) ) . ')';
		}, self::plain_text( $text ) );
	}

	/** What only a letter writes in such ways: numbers in any grouping, sums without a sign, a link's short form, a name in s p a c e d letters. */
	private static function shapes( string $text, callable $put, bool $sums ): ?string {
		$rules = array(
			array( 'LINK', '~\b(?:https?://|www\.)[^\s<>")\]⟦⟧]+(?<![.,;:!?])~iu' ), // whole and first: a number or a sum inside one is part of it
			array( 'LINK', '~(?<![\w@.\/])(?=[\w.\-]*\p{L})[A-Za-z0-9][\w\-]*(?:\.[A-Za-z0-9\-]+)+/[^\s<>")\]⟦⟧]*(?<![.,;:!?])~u' ),
			array( 'LINK', '~(?<![\w@.\/])[a-z0-9][a-z0-9\-]{2,}(?:\.[a-z0-9\-]+)*\.(?:house|shop|store|site|online|website|co|io|tv|live|page|pro|mil|xyz)\b~u' ),
			array( 'NUMBER', '/(?<![\d.\-])\d{3}-\d{2}-\d{4}(?![\d\-])|(?<![\d.])\d{4}[ \-]\d{4}[ \-]\d{4}[ \-]\d{1,4}(?!\d)/u' ), // a social security number, a card
			array( 'PHONE', '/(?<![\p{L}\p{N}.\/\[:])[(+]?\d(?:[\s.\-–—‑·•*\/()]{0,3}\d){8,13}(?![\p{L}\p{N}])/u' ),
			array( 'NAME', '/(?<![\p{L}\p{N}])\p{L}(?:[ .]\p{L}){3,}(?![\p{L}\p{N}])/u' ),
			array( 'NAME', '/(?<![\p{L}\p{N}.])(?!(?:U\.S|P\.S|P\.O|A\.C|R\.V|T\.V|D\.C|L\.A|N\.Y|O\.K|A\.M|P\.M|B\.S|B\.C)\.)\p{Lu}\.\p{Lu}\.(?![\p{L}\p{N}])/u' ), // "T.J."
		);
		if ( $sums ) {
			$rules[] = array( 'AMOUNT', '/(?:[$€£]|\bUSD?\b\$?)[ \t]?\d[\d,.]*(?:[ \t]\d{3}\b)*(?:[ \t]?[\-–][ \t]?\$?\d[\d,.]*)?(?<![.,])(?:[ \t]?k\b)?|(?<![\d.,])\d[\d,.]*[ \t]?[$€£]/iu' );
			$rules[] = array( 'AMOUNT', '/(?<![\d.,\/])(?:\d{1,3}(?:[,.]\d{3})+(?:[.,]\d{2})?|\d{3,}[.,]\d{2})(?![\d\/])/u' );
			$rules[] = array( 'NUMBER', '/(?<![\d\/])\d{1,2}[\/.\-]\d{1,2}[\/.\-]19\d\d(?!\d)/u' ); // born on
		}
		foreach ( $rules as list( $kind, $re ) ) {
			$text = null === $text ? null : preg_replace_callback( $re, static function ( $m ) use ( $put, $kind, $sums ) {
				if ( 'PHONE' === $kind && ! $sums && preg_match( '/^\d{9,}$/', $m[0] ) && 10 !== strlen( $m[0] ) ) {
					return $m[0]; // an id, where numbers may be told
				}
				return $put( $kind, $m[0] );
			}, $text );
		}
		return $text;
	}

	/** "Mr. Best", "the Day residence": a little word that is a surname, where nothing else can be meant. */
	private static function surname_too( array $t, int $i ): bool {
		return isset( self::set( 'SURNAMES_TOO' )[ $t['key'][ $i ] ] ) && ( $t['cap'][ $i ] || ! $t['caps'] )
			&& ( ( isset( self::set( 'TITLES' )[ $t['key'][ $i - 1 ] ?? '' ] ) && preg_match( '/^\.?[ \t]+$/', $t['gap'][ $i ] ) )
				|| ( in_array( $t['key'][ $i + 1 ] ?? '', array( 'residence', 'family', 'household' ), true ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) ) );
	}

	/** Which words are held, and as what: tokens() with its hold filled in; null when a pattern gave up on the text. */
	private static function letter( string $text, array $typed, array $plain, bool $sums ): ?array {
		$t     = self::laid_out( self::tokens( $text ) );
		$place = self::placed( $t );
		$never = self::set( 'NEVER' );
		$goods = self::goods() + $plain;
		$did   = self::set( 'DID' );
		$verb  = static function ( $i ) use ( &$t, $did ) {
			$k = $t['key'][ $i ] ?? '';
			return isset( $did[ $k ] ) && ! in_array( $k, array( 'and', 'from', 'who', 'also', 'really' ), true );
		};
		foreach ( $t['key'] as $i => $k ) {
			if ( 'word' !== $t['kind'][ $i ] || isset( $place[ $i ] ) ) {
				continue;
			}
			$how   = $t['how'][ $i ];
			$first = self::called_first( $k );
			$prev  = $t['key'][ $i - 1 ] ?? '';
			$next  = $t['key'][ $i + 1 ] ?? '';
			$here  = isset( $t['key'][ $i + 1 ] ) && preg_match( '/^[ \t\-]*$/', $t['gap'][ $i + 1 ] );
			$home  = $here && isset( self::set( 'PERSON_NEXT' )[ $next ] );
			// "White frames", never "Chip Wood", "Will installed"
			$ware  = $here && ! $home && isset( $goods[ $next ] ) && ! $verb( $i + 2 ) && ! ( $first && ( $t['say'][ $i + 1 ] || self::does( $t, $i + 1 ) || ( isset( self::set( 'MOSTLY_NAMES' )[ $k ] ) && self::name( $next ) ) ) );
			if ( ! $t['is'][ $i ] ) {
				$t['hold'][ $i ] = self::unknown( $t, $i, $plain );
			} elseif ( isset( $typed[ $k ] ) && $t['cap'][ $i ] ) {
				$t['hold'][ $i ] = 'NAME';
			} elseif ( $first && ! isset( $never[ $k ] ) && ! $ware && ! self::is_date( $t, $i ) && ( 'small' === $how || ( $t['cap'][ $i ] && ( '' !== $how || $t['start'][ $i ] || 'that' === $prev ) ) ) ) {
				if ( self::somebody( $t, $i ) || ( $t['start'][ $i ] && $here && $t['say'][ $i + 1 ] && self::a_surname( $next ) && $verb( $i + 2 ) )
					|| ( '' !== $how && $here && self::nameish( $next ) && ! isset( $never[ $next ] ) && ! isset( $goods[ $next ] ) && ! isset( self::set( 'OF_A_THING' )[ $prev ] ) && ! in_array( $prev, array( 'i', 'we', 'they', 'he', 'she' ), true ) ) ) {
					$t['hold'][ $i ] = 'NAME'; // "Will was", "BILL SHARP"; not "we hope osric comes"
				}
			} elseif ( $t['say'][ $i ] && '' === $how && ! isset( $never[ $k ] ) && ! self::is_date( $t, $i ) && ! $ware
				&& ( self::called( $k ) || ( self::also( $k ) && ! isset( $goods[ $k ] ) ) || ( ! $t['start'][ $i ] && isset( self::set( 'OF_A_PERSON' )[ $prev ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i ] ) && preg_match( '/^\p{Lu}\p{Ll}/u', $t['text'][ $i ] ) ) ) ) { // "Thanks to Gates", never "for EVERY lamp"
				if ( $t['start'][ $i ] ) {
					$yes = ( $here && isset( $did[ $next ] ) ) || ( ',' === trim( $t['gap'][ $i + 1 ] ) && in_array( $next, array( 'our', 'your', 'the', 'who', 'from' ), true ) )
						|| ( $here && $t['say'][ $i + 1 ] && ( ! isset( $never[ $next ] ) || isset( self::set( 'SURNAMES_TOO' )[ $next ] ) ) && $verb( $i + 2 ) ); // "Hope Day was"
				} elseif ( $home ) {
					$yes = true; // "the Long residence"
				} elseif ( in_array( $prev, array( 'the', 'your', 'our', 'a', 'an', 'my', 'his', 'her', 'their', 'this', 'that' ), true ) ) {
					$yes = $first || ( 's' === substr( $k, -1 ) && 'the' === $prev ); // "the Longs", "your Hope"; "your Quality" is none
				} else {
					$yes = ! ( isset( ZDZ_Outside_Ai::towns()[ $k ] ) && in_array( $prev, array( 'in', 'from', 'to', 'near', 'at', 'of', 'around' ), true ) );
				}
				$t['hold'][ $i ] = $yes && ! isset( $plain[ $k ] ) ? 'NAME' : '';
			}
			$which = isset( self::set( 'WHICH' )[ $k ] );
			$whose = $here && isset( self::set( 'HOUSEHOLD' )[ $next ] ) && ! isset( $never[ $k ] )
				&& ( $t['cap'][ $i ] ? 'small' === $k || ! $which : ! $which && ( self::called( $k ) || isset( self::set( 'THINGS_TOO' )[ $k ] ) || self::also( $k ) ) );
			if ( self::whole_name( $t, $i, true ) || $whose ) {
				$t['hold'][ $i ] = 'NAME'; // "The Small Family", "THE BROWN FAMILY"; not "the whole family"
			}
			$fore = 1 === strlen( $prev ) && strlen( $k ) > 1 && $t['cap'][ $i - 1 ] && $t['say'][ $i ] && preg_match( '/^\.[ \t]*$/', $t['gap'][ $i ] ) && ! ( 's' === $prev && 'p' === ( $t['key'][ $i - 2 ] ?? '' ) );
			if ( ( isset( self::set( 'TITLES' )[ $prev ] ) && preg_match( '/^\.?[ \t]+$/', $t['gap'][ $i ] ) && ! isset( $never[ $k ] ) ) || self::surname_too( $t, $i ) || ( $fore && ( ! isset( $never[ $k ] ) || isset( self::set( 'SURNAMES_TOO' )[ $k ] ) ) )
				|| ( 'the' === $prev && $t['say'][ $i ] && '' === $how && isset( self::set( 'SURNAMES_TOO' )[ substr( $k, 0, -1 ) ] ) && 's' === substr( $k, -1 ) ) ) {
				$t['hold'][ $i ] = 'NAME'; // "Mr. Long", "R. Love", "the Days"
			}
			if ( ! $t['hold'][ $i ] && self::a_secret( $t, $i ) ) {
				$t['hold'][ $i ] = 'WORD';
			}
		}
		if ( ! self::zones( $t, $text, $place ) ) {
			return null;
		}
		self::rest_of_names( $t, $place, $goods );
		self::numbers( $t, $sums );
		return $t;
	}

	/** A word that is in no list: '' when its small letters or a slip of the finger say that it is only a word, else NAME, or WORD when nothing says that it is one. */
	private static function unknown( array $t, int $i, array $plain ): string {
		$k    = $t['key'][ $i ];
		$name = isset( self::known_names()[ $k ] ) || self::census( $k );
		if ( ( isset( $plain[ $k ] ) && ! $name ) || self::measured( $t, $i ) ) {
			return '';
		}
		$word = ( isset( self::dictionary()[ $k ] ) && ! $t['cap'][ $i ] && '' === $t['how'][ $i ] ) || self::slip( $k, self::words() );
		if ( ! $name && $word && ! ( $t['say'][ $i ] && ! $t['start'][ $i ] ) && ! self::somebody( $t, $i ) ) {
			return '';
		}
		$odd = $name && self::no_rest( $t, $i ) && in_array( $k, array( 'rose', 'powers', 'rounds', 'fears', 'battles' ), true ); // "Osric rose to the occasion"
		return ( $name && ! $odd ) || ( $t['cap'][ $i ] && ! ( $t['start'][ $i ] && isset( self::dictionary()[ $k ] ) ) ) ? 'NAME' : 'WORD';
	}

	/** What stands beside a name and is the rest of it. */
	private static function rest_of_names( array &$t, array $place, array $goods ): void {
		$never = self::set( 'NEVER' );
		$did   = self::set( 'DID' );
		$verb  = static function ( $i ) use ( &$t, $did ) {
			$k = $t['key'][ $i ] ?? '';
			return isset( $did[ $k ] ) && ! in_array( $k, array( 'and', 'from', 'who', 'also', 'really' ), true );
		};
		$after = static function ( $i ) use ( &$t ) { return $i > 0 && 'NAME' === $t['hold'][ $i - 1 ] && '' === $t['tail'][ $i - 1 ] && preg_match( '/^[ \t]+$/', $t['gap'][ $i ] ); };
		$keep  = $place;
		foreach ( $t['key'] as $i => $k ) {
			if ( $i > 0 && 'NAME' === $t['hold'][ $i - 1 ] && ! $t['hold'][ $i ] && self::is_date( $t, $i ) && ! $verb( $i + 1 ) ) {
				$keep[ $i ] = $place[ $i ] = true; // "we had Osric Monday", "Osric June 5": a day, not the rest of the name
			}
			if ( $i > 0 && 'NAME' === $t['hold'][ $i - 1 ] && '' !== $t['how'][ $i ] && in_array( $k, array( 'will', 'may' ), true ) && isset( $t['key'][ $i + 1 ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) && ! self::does( $t, $i + 1 ) ) {
				$keep[ $i ] = true; // "osric will be": what somebody does, in a line whose capitals say nothing
			}
			if ( $i > 0 && '' === $t['hold'][ $i ] && '' !== $t['how'][ $i ] && $t['is'][ $i ] && in_array( $t['key'][ $i - 1 ], array( 'i', 'we', 'they', 'he', 'she' ), true ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i ] ) ) {
				$keep[ $i ] = true; // "we hope osric will come"
			}
		}
		self::beside( $t, $keep );
		foreach ( $t['key'] as $i => $k ) { // right after a name, a word with a capital is the rest of it, whatever it means ("Joy Love", "Chip Wood"), and so is a word nobody knows
			if ( 'word' !== $t['kind'][ $i ] || $t['hold'][ $i ] || ! $after( $i ) || isset( $place[ $i ] ) ) {
				continue;
			}
			$too   = isset( self::set( 'SURNAMES_TOO' )[ $k ] );
			$plain = '' !== $t['how'][ $i ] && ( ( self::a_surname( $k ) && ! self::is_plain( $k ) ) || $too )
				&& ( ! isset( $t['key'][ $i + 1 ] ) || $verb( $i + 1 ) || in_array( $t['key'][ $i + 1 ], array( 'and', 'again', 'at', 'for', 'from', 'who', 'with', 'always', 'never', 'even' ), true ) || preg_match( '/^[ \t]*[.,!?;:\n]/', $t['gap'][ $i + 1 ] ) );
			$usual = $t['say'][ $i ] && $t['cap'][ $i - 1 ] && '' === $t['how'][ $i ] && ( ! isset( $never[ $k ] ) || $too )
				&& ! ( isset( $goods[ $k ] ) && isset( $goods[ $t['key'][ $i + 1 ] ?? '' ] ) && preg_match( '/^[ \t\-]*$/', $t['gap'][ $i + 1 ] ) && ! self::does( $t, $i + 1 ) );
			if ( ! $t['is'][ $i ] || $plain || $usual ) {
				$t['hold'][ $i ] = ! $t['is'][ $i ] && ( self::no_rest( $t, $i ) || ( ! $t['cap'][ $i ] && isset( self::dictionary()[ $k ] ) ) ) ? 'WORD' : 'NAME';
			}
		}
		foreach ( $t['key'] as $i => $k ) { // "for osric best any time", "osric good job": a last name or a word, and a line without capitals does not say which
			if ( 'word' === $t['kind'][ $i ] && ! $t['hold'][ $i ] && '' !== $t['how'][ $i ] && $after( $i ) && ( isset( self::set( 'SURNAMES_TOO' )[ $k ] ) || ( self::a_surname( $k ) && ! self::is_plain( $k ) ) ) && ! isset( $keep[ $i ] ) ) {
				$t['hold'][ $i ] = 'WORD';
			}
		}
		foreach ( $t['key'] as $i => $k ) { // "An Fenwillow" in a line of its own, "Sunny Fenwillow"
			$then = 'NAME' === ( $t['hold'][ $i + 1 ] ?? '' ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] );
			if ( $t['hold'][ $i ] || 'word' !== $t['kind'][ $i ] ) {
				continue;
			}
			if ( isset( self::set( 'LITTLE_NAMES' )[ $k ] ) && $t['cap'][ $i ] && ( ( $t['few'][ $i ] && ( $then || 'NAME' === ( $t['hold'][ $i - 1 ] ?? '' ) || $t['alone'][ $i ] ) ) || ( $then && ! $t['start'][ $i ] && $t['say'][ $i ] && '' === $t['how'][ $i ] && ! in_array( $k, array( 'thu', 'sun', 'so' ), true ) ) ) ) {
				$t['hold'][ $i ] = 'NAME';
			} elseif ( $then && self::called_first( $k ) && ! isset( $never[ $k ] ) && ( $t['cap'][ $i ] || $t['low'][ $i ] ) && ! isset( self::set( 'TO_DO' )[ $t['key'][ $i - 1 ] ?? '' ] ) && ! isset( $place[ $i ] ) ) {
				$t['hold'][ $i ] = 'NAME';
			}
		}
	}

	/** Numbers that are somebody's: a house whose street is held, a code, and with $sums a sum or a long one. */
	private static function numbers( array &$t, bool $sums ): void {
		foreach ( $t['kind'] as $i => $kind ) {
			$x     = $t['text'][ $i ];
			$house = 'number' === $kind && strlen( $x ) > 1 && strlen( $x ) < 6 && 'NAME' === ( $t['hold'][ $i + 1 ] ?? '' ) && 'word' === $t['kind'][ $i + 1 ] && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] );
			$long  = 'number' === $kind && strlen( $x ) > 3 && ! preg_match( '/^(?:19[6-9]|20[0-4])\d$/', $x ); // a house, an invoice, the end of a card; not a year
			$code  = 'unit' === $kind && ( self::a_code( $t, $i ) || ( $sums && preg_match( '/\d{3}/', $x ) && ! preg_match( self::SIZED, $x ) ) ); // "lockbox AB12", "hope4821"
			if ( ( $house && ( $sums || strlen( $x ) > 2 ) ) || $code || ( 'number' === $kind && ( $sums ? $long || self::of_somebody( $t, $i ) : self::of_a_lock( $t, $i ) ) ) ) {
				$t['hold'][ $i ] = 'NUMBER';
			}
		}
	}

	/** "Osric tried", "Osric instaled": in a line typed as usual a last name has its capital, so a word without one right after a word with one is no rest of a name. */
	private static function no_rest( array $t, int $i ): bool {
		return $i > 0 && ! $t['cap'][ $i ] && $t['cap'][ $i - 1 ] && '' === $t['how'][ $i ] && ( 'NAME' === $t['hold'][ $i - 1 ] || self::called( $t['key'][ $i - 1 ] ) ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i ] );
	}

	/** An everyday word that is a last name as well, in whatever list ("Small", "Law", "Hill"). */
	private static function a_surname( string $k ): bool {
		return self::called( $k ) || isset( self::set( 'THINGS_TOO' )[ $k ] ) || self::also( $k );
	}

	/** Is this an everyday word that nobody is called: "was", "great"? */
	private static function is_plain( string $k ): bool {
		if ( ! self::is_word( $k ) || isset( self::set( 'SURNAMES_TOO' )[ $k ] ) ) {
			return false;
		}
		return isset( self::set( 'NEVER' )[ $k ] ) || isset( self::set( 'DID' )[ $k ] ) || isset( self::set( 'DOES_TOO' )[ $k ] ) || 'back' === $k || self::is_calendar( $k ) || ! self::a_surname( $k );
	}

	/** Is this number a sum, a code, or a place: "paid 950", "the total was 950", "a tip of 40", "order no. 221", "Space 45", "29#"? Not "a total of 12 lamps". */
	private static function of_somebody( array $t, int $i ): bool {
		$x     = $t['text'][ $i ];
		$one   = $t['key'][ $i - 1 ] ?? '';
		$two   = $t['key'][ $i - 2 ] ?? '';
		$money = self::set( 'MONEY' );
		$codes = self::set( 'CODE_AFTER' );
		if ( isset( self::counted()[ $t['key'][ $i + 1 ] ?? '' ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) ) {
			return false;
		}
		return ( strlen( $x ) > 2 && isset( $money[ $one ] ) )
			|| ( strlen( $x ) > 1 && ( '#' === substr( $t['gap'][ $i + 1 ], 0, 1 ) || isset( $codes[ $one ] ) || ( in_array( $one, array( 'was', 'is', 'of', 'to', 'for', 'no', 'number' ), true ) && ( isset( $money[ $two ] ) || isset( $codes[ $two ] ) ) ) ) )
			|| ( isset( self::set( 'WHERE_IN' )[ $one ] ) && preg_match( '/^[ \t#.:]*$/', $t['gap'][ $i ] ) );
	}

	/** Where sums may be told: is this number what opens something ("the pin is 4821", "4821#"), whose words the reader of access codes did not know? */
	private static function of_a_lock( array $t, int $i ): bool {
		$x     = $t['text'][ $i ];
		$locks = array( 'code', 'codes', 'pin', 'lockbox', 'keypad', 'alarm', 'password', 'passcode', 'combo', 'combination' );
		$one   = $t['key'][ $i - 1 ] ?? '';
		$two   = in_array( $one, array( 'is', 'was' ), true ) ? ( $t['key'][ $i - 2 ] ?? '' ) : $one;
		return strlen( $x ) > 2 && ( '#' === substr( $t['gap'][ $i + 1 ], 0, 1 ) || ( in_array( $two, $locks, true ) && preg_match( '/^[ \t:=#.\-–(]*$/u', $t['gap'][ $i ] ) ) );
	}

	/**
	 * More about each word: at (where it stands), start (a sentence or a line begins with it), how its line is typed ('' as usual,
	 * 'small' in a paragraph without capitals, 'capitals', 'title' with one on every word), say (its capital says something), low
	 * (typed in such a paragraph), few and alone (three words in its line at most, and one).
	 */
	private static function laid_out( array $t ): array {
		$o  = $l = $p = 0;
		$in = $line = $part = $begins = $all = array();
		foreach ( array( 'at', 'start', 'how', 'say', 'low', 'few', 'alone' ) as $k ) {
			$t[ $k ] = array();
		}
		foreach ( $t['key'] as $i => $k ) {
			$gap              = $t['gap'][ $i ];
			$l               += substr_count( $gap, "\n" );
			$new              = 0 === $i || preg_match( '/\n[> \t]*\n/', $gap );
			$p               += $new ? 1 : 0;
			$t['at'][ $i ]    = $o + strlen( $gap );
			$o                = $t['at'][ $i ] + strlen( $t['text'][ $i ] . $t['tail'][ $i ] );
			$t['start'][ $i ] = 0 === $i || 1 === preg_match( '/\n|[.!?…:][)"”’\']*[ \t]+[("“‘]*$/u', $gap );
			$line[ $i ]       = $l;
			$part[ $i ]       = $p;
			if ( 'word' === $t['kind'][ $i ] ) {
				$all[ $l ] = 1 + ( $all[ $l ] ?? 0 );
				if ( strlen( $k ) > 1 ) {
					$in[ $l ][] = $i;
				}
				if ( $new || preg_match( '/[.!?…][)"”’\']*\s+[("“‘]*$/u', $gap ) ) {
					$size                  = $t['cap'][ $i ] ? 'cap' : 'small';
					$begins[ $p ][ $size ] = 1 + ( $begins[ $p ][ $size ] ?? 0 );
				}
			}
		}
		$how = array();
		foreach ( $in as $l => $words ) {
			$loud = array_filter( $words, static function ( $i ) use ( &$t ) { return ! preg_match( '/\p{Ll}/u', $t['text'][ $i ] ); } );
			$long = array_filter( $words, static function ( $i ) use ( &$t ) { // not the ones that have a capital in any line: "This is Rose Glass from Springfield"
				$k = $t['key'][ $i ];
				return strlen( $k ) > 3 && ! $t['start'][ $i ] && $t['is'][ $i ] && ! self::called_first( $k ) && ! isset( ZDZ_Outside_Ai::towns()[ $k ] ) && ! self::is_calendar( $k );
			} );
			$caps      = array_filter( $long, static function ( $i ) use ( &$t ) { return $t['cap'][ $i ]; } );
			$how[ $l ] = count( $loud ) >= 0.8 * count( $words ) ? 'capitals' : ( count( $long ) > 1 && count( $caps ) >= 0.75 * count( $long ) ? 'title' : '' );
		}
		foreach ( $t['key'] as $i => $k ) {
			$b                = $begins[ $part[ $i ] ] ?? array();
			$t['how'][ $i ]   = $how[ $line[ $i ] ] ?? '';
			$t['how'][ $i ]   = '' === $t['how'][ $i ] && ! empty( $b['small'] ) && $b['small'] > 2 * ( $b['cap'] ?? 0 ) ? 'small' : $t['how'][ $i ];
			$t['say'][ $i ]   = $t['cap'][ $i ] && 'capitals' !== $t['how'][ $i ];
			$t['low'][ $i ]   = 'small' === $t['how'][ $i ];
			$t['few'][ $i ]   = ( $all[ $line[ $i ] ] ?? 9 ) < 4;
			$t['alone'][ $i ] = 1 === ( $all[ $line[ $i ] ] ?? 9 ) && 1 === preg_match( '/^[ \t.,]*(?:\n|$)/', $t['gap'][ $i + 1 ] );
		}
		return $t;
	}

	/** Is this word a month or a day, and not somebody called June? */
	private static function is_date( array $t, int $i ): bool {
		$k = $t['key'][ $i ];
		if ( in_array( $k, array( 'feb', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'am', 'pm', 'pst', 'pdt', 'est', 'edt', 'cst', 'mst' ), true ) ) {
			return true;
		}
		if ( ! in_array( $k, array( 'jan', 'april', 'may', 'june', 'august', 'march', 'sun' ), true ) ) {
			return self::is_calendar( $k );
		}
		$number = isset( $t['kind'][ $i + 1 ] ) && in_array( $t['kind'][ $i + 1 ], array( 'number', 'unit' ), true ) && preg_match( '/^[.,]?[ \t]*$/', $t['gap'][ $i + 1 ] );
		$when   = in_array( $t['key'][ $i - 1 ] ?? '', array( 'in', 'on', 'since', 'until', 'by', 'last', 'next', 'this', 'of', 'early', 'late', 'mid', 'before', 'after', 'during' ), true );
		$acts   = isset( $t['key'][ $i + 1 ] ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) && self::does( $t, $i + 1 ) && ! in_array( $t['key'][ $i + 1 ], array( 'and', 'from', 'who', 'also', 'really', 'even', 'just', 'still', 'only', 'here', 'can' ), true );
		return $number || ( $when && ! $acts ); // "in May and in June", but "the work of June was"
	}

	/** Does word $i say what somebody does: "installed", "loves", "always calls", "quickly found"? */
	private static function does( array $t, int $i ): bool {
		$k    = $t['key'][ $i ] ?? '';
		$ends = static function ( $x ) {
			return strlen( $x ) > 3 && ( 'ed' === substr( $x, -2 ) || ( 's' === substr( $x, -1 ) && 's' !== substr( $x, -2, 1 ) && ! in_array( $x, array( 'this', 'thanks', 'always', 'colors', 'nights', 'days' ), true ) && ! isset( self::counted()[ $x ] ) ) );
		};
		$n    = $t['key'][ $i + 1 ] ?? '';
		return isset( self::set( 'DID' )[ $k ] ) || isset( self::set( 'DOES_TOO' )[ $k ] ) || $ends( $k ) || ( strlen( $k ) > 4 && 'ly' === substr( $k, -2 ) && ( isset( self::set( 'DID' )[ $n ] ) || $ends( $n ) ) );
	}

	/**
	 * An everyday word that is a first name too, where a capital says nothing (a sentence begins with it, or its line is typed without
	 * capitals or in them only): is somebody meant? "Will was", "Bill's work", "installer: hope"; not "Will you", "the bill".
	 */
	private static function somebody( array $t, int $i ): bool {
		$k     = $t['key'][ $i ];
		$gap   = $t['gap'][ $i + 1 ];
		$start = $t['start'][ $i ];
		$prev  = $start ? '' : ( $t['key'][ $i - 1 ] ?? '' );
		$next  = $t['key'][ $i + 1 ] ?? '';
		$there = isset( $t['key'][ $i + 1 ] ) && preg_match( '/^["”)]?[ \t]*$/u', $gap ); // a word right after it
		$sure  = isset( self::set( 'MOSTLY_NAMES' )[ $k ] );
		$does  = $there && self::does( $t, $i + 1 );
		$led   = isset( self::set( 'OF_A_PERSON' )[ $prev ] );
		$aux   = in_array( $k, array( 'will', 'may' ), true );
		if ( isset( self::set( 'OF_A_THING' )[ $prev ] ) && ! ( ( 'that' === $prev && ! $there ) || ( ( $does || $sure ) && in_array( $prev, array( 'that', 'so', 'of', 'in', 'on', 'as', 'than' ), true ) ) ) ) {
			return false;
		}
		if ( '' !== $t['tail'][ $i ] ) {
			return 1 === preg_match( '/^[\'’]s$/iu', $t['tail'][ $i ] );
		}
		if ( ( $there && 'number' === $t['kind'][ $i + 1 ] ) || ( ! $start && 'number' === ( $t['kind'][ $i - 1 ] ?? '' ) && preg_match( '/^[ \t\-]$/', $t['gap'][ $i ] ) ) ) {
			return ! in_array( $k, array( 'max', 'summer', 'star' ), true ) && ( $start || $led || $sure ); // "max 10 days", "5 star"
		}
		if ( $start && ':' === substr( rtrim( $t['gap'][ $i ] ), -1 ) ) {
			return ! $aux || ! in_array( $next, array( 'you', 'we', 'i', 'it', 'they', 'be' ), true ); // "Installer: Bill"
		}
		if ( ! $start && ! $led && isset( self::set( 'TO_DO' )[ $prev ] ) && ( $aux || in_array( $k, array( 'hope', 'bill', 'skip', 'chip', 'marry', 'honor', 'trip', 'max' ), true ) ) ) {
			return false; // "we hope", "they will"
		}
		$two = $there && $t['say'][ $i ] && $t['say'][ $i + 1 ] && ( self::nameish( $next ) || isset( self::set( 'SURNAMES_TOO' )[ $next ] ) || in_array( $next, array( 'glass', 'light', 'north', 'hand', 'house', 'main', 'sale', 'frame', 'foot' ), true ) ) && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 2 ] ) && self::does( $t, $i + 2 );
		if ( $does || $two ) {
			return true; // "Hope Day was", "Will Glass was"
		}
		if ( in_array( $k, array( 'rusty', 'dusty', 'sunny', 'red' ), true ) && in_array( $prev, array( 'was', 'were', 'is', 'are', 'be', 'been', 'got', 'and', 'or', 'not', 'looked', 'all' ), true ) ) {
			return false; // "the hinges were rusty"
		}
		if ( $sure ) {
			return ! ( $there && ( ( in_array( $k, array( 'bill', 'skip' ), true ) && in_array( $next, array( 'us', 'me', 'the', 'my', 'it' ), true ) && $start ) || ( 'guy' === $k && $start && ! in_array( $next, array( 'in', 'at', 'with', 'from', 'and' ), true ) ) ) );
		}
		if ( ! $there ) { // "Will, Osric and", "installer: hope", "thanks will.", "the young man, will, was"
			return $led || $aux || ( preg_match( '/[,"“][ \t]*$/u', $t['gap'][ $i ] ) && preg_match( '/^[,"”]/u', $gap ) && 'summer' !== $k ) || ( $start && preg_match( '/^[ \t]*(?:[,(:]|&|[\-–—]{1,2}[ \t])/u', $gap ) && ! in_array( $k, array( 'summer', 'forest', 'ivory', 'star', 'sunshine' ), true ) );
		}
		return ( $start || $led ) && ( in_array( $next, array( 'and', 'at', 'in', 'with', 'from', 'about', 'out', 'again', 'back', 'who', 'when', 'after' ), true ) || ( $led && ! $start && isset( self::set( 'NEVER' )[ $next ] ) && ! in_array( $next, array( 'be', 'not', 'do', 'have' ), true ) ) );
	}

	/** Where a letter says who it is from and to: its head, greeting, thanks, and signature. False when a pattern gave up on this text. */
	private static function zones( array &$t, string $text, array $place ): bool {
		$n    = count( $t['key'] );
		$span = static function ( $from, $length, $all ) use ( &$t, $place, $n ) {
			$a = 0;
			$b = $n;
			while ( $a < $b ) { // the first word that begins there
				$mid = ( $a + $b ) >> 1;
				if ( $t['at'][ $mid ] < $from ) {
					$a = $mid + 1;
				} else {
					$b = $mid;
				}
			}
			$group = array();
			for ( $i = $a; $i < $n && $t['at'][ $i ] < $from + $length; $i++ ) {
				if ( $group && ( preg_match( '/[,;:|()\n•·–—\/&+]|\s-\s/u', $t['gap'][ $i ] ) || 'and' === $t['key'][ $i ] ) ) {
					self::segment( $t, $group, $all );
					$group = array();
				}
				if ( 'word' === $t['kind'][ $i ] && 'and' !== $t['key'][ $i ] && ! isset( $place[ $i ] ) && ! self::is_date( $t, $i ) ) {
					$group[] = $i;
				}
			}
			self::segment( $t, $group, $all );
		};
		$yes  = '(?:yes|no|ok|okay|sure|great|perfect|awesome|wonderful|excellent|got it|sounds good|no problem|no worries|sorry(?:[ \t]+\p{L}+){0,4}|my apologies)';
		foreach ( array(
			array( '/^[>* \t_]*(?:from|to|cc|bcc|sender|sent by|reply-to|(?:(?:first|last|full|your|customer|client|contact)[ \t]+)?name|customer|client|homeowner|contact|signed|signature)[* \t]*:[* \t]*([^\n]+)$/miu', true ),
			array( '/^[> \t]*On\b([^\n]{0,240}(?:\n[^\n]{0,240}){0,2}?)\bwrote:/mu', true ),
			array( '/^[>* \t]*(?:hi|hello|hey|dear|greetings|good[ \t]+(?:morning|afternoon|evening|day)|morning)\b[ \t,]*([^\n,!.:;]{1,60})/miu', false ),
			array( '/(?:\bthank(?:s| you)(?:[ \t]+(?:again|so|very|much))*|\b(?:great|good|nice|awesome|excellent)[ \t]+(?:job|work)|\bkudos(?:[ \t]+to)?|\bbravo)[ \t,]+([^\n,!.:;]{1,40})/iu', false ),
			array( '/(?:^[>* \t\-–—~]*|[.!?…)"”][ \t]+)' . self::BYE . '\b[ \t]*[,.!\-–—~:]*[ \t]*([^\n.!?]{0,60})[^\n]*(?:\n[> \t]*)*([^\n]{0,70})/miu', false ),
			array( '/(?:^|\s)[\-–—~]{1,2}[ \t]*((?:\p{Lu}[\p{L}.\'’]*[ \t]*){1,4})(?=,|\n|\z)/u', false ),
			array( '/(?:^[>* \t]*|[.!?][ \t]+)' . $yes . '[ \t,]+(\p{L}+)[ \t]*(?=[,.!:\-–—\n])/miu', false ), // "Perfect Bill, thank you"
			array( '/^[>* \t]*(\p{L}+(?:[ \t]+\p{L}+)?)[ \t]*(?:[,:]|[\-–—]{1,2}(?=\s))[ \t]*(?=\S)/mu', false ),  // "Bill, the lamps look great"
		) as $z ) {
			if ( false === preg_match_all( $z[0], $text, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
				return false;
			}
			foreach ( $mm as $m ) {
				foreach ( array_slice( $m, 1 ) as $part ) {
					if ( $part[1] >= 0 ) {
						$span( $part[1], strlen( $part[0] ), $z[1] );
					}
				}
			}
		}
		// each letter of the thread: its first line when that is short, its last four, without the phone's own and a P.S., and every line of a word or three
		$parts = preg_split( '/^(?=[> \t]*(?:On\b[^\n]*(?:\n[^\n]*){0,2}?\bwrote:|-{2,}[^\n]*(?:message|original)|begin forwarded|[* ]*from[* \t]*:))/miu', $text, -1, PREG_SPLIT_OFFSET_CAPTURE );
		if ( false === $parts ) {
			return false;
		}
		foreach ( $parts as $part ) {
			$rows = $bare = array();
			$o    = $part[1];
			$ps   = false;
			foreach ( explode( "\n", $part[0] ) as $row ) {
				$words = preg_match_all( '/\p{L}[\p{L}\'’.]*/u', $row );
				if ( '' !== trim( $row, "> \t" ) ) {
					$ps = $ps || preg_match( '/^[> \t]*p\.?[ \t]?s\b\.?[\s:.,\-]/iu', $row );
					if ( ! $ps && ! preg_match( '/^[> \t]*(?:sent (?:from|via|with)|get outlook|yahoo mail|download )/iu', $row ) ) {
						$rows[] = array( $o, $row );
					}
					if ( $words && $words < 4 && mb_strlen( trim( $row ) ) <= 40 ) {
						$bare[] = array( $o, $row );
					}
				}
				$o += strlen( $row ) + 1;
			}
			$ends = array_filter( array_merge( array_slice( $rows, 0, 1 ), array_slice( $rows, -4 ) ), static function ( $r ) { return mb_strlen( trim( $r[1] ) ) <= 60 && ! preg_match( '/[.?]\s*$/', $r[1] ); } );
			foreach ( array_merge( $ends, $bare ) as $row ) {
				$cut = preg_match( '/^.*[.!?][ \t]+(?=\S)/u', $row[1], $x ) ? strlen( $x[0] ) : 0; // its last sentence
				$span( $row[0] + $cut, strlen( $row[1] ) - $cut, false );
			}
		}
		return true;
	}

	/** Up to four words that stand together where a name is expected. $all: hold them, whatever they are; else only when one of them is a name. */
	private static function segment( array &$t, array $words, bool $all ): void {
		$never = self::set( 'NEVER' );
		$from  = $words[0] ?? -1;
		$short = count( $words ) < 4 && ! in_array( $t['key'][ $from ] ?? '', array( 'the', 'a', 'an', 'we', 'i', 'it', 'you', 'our', 'your', 'my', 'this', 'that', 'they' ), true ); // "bill sharp", never "the bill was fair"
		$name  = static function ( $i ) use ( &$t ) {
			return 'NAME' === $t['hold'][ $i ] || ( ! self::measured( $t, $i ) && ( ( ! $t['is'][ $i ] && ! ( isset( self::dictionary()[ $t['key'][ $i ] ] ) && ! $t['cap'][ $i ] ) ) || self::called( $t['key'][ $i ] ) ) );
		};
		$words = array_values( array_filter( $words, static function ( $i ) use ( &$t, $never, $words, $name, $all ) {
			$next = $t['key'][ $i + 1 ] ?? '';
			if ( ! $all && in_array( $t['key'][ $i ], array( 'will', 'may' ), true ) && '' !== $next && ! $t['cap'][ $i + 1 ] && preg_match( '/^[ \t]+$/', $t['gap'][ $i + 1 ] ) && ! self::does( $t, $i + 1 ) && ! in_array( $next, array( 'for', 'at', 'in', 'on', 'to', 'of' ), true ) ) {
				return false; // "Thank you! Will definitely use you again"
			}
			return ! isset( self::set( 'TITLES' )[ $t['key'][ $i ] ] ) && ( ! isset( $never[ $t['key'][ $i ] ] )
				|| ( isset( self::set( 'SURNAMES_TOO' )[ $t['key'][ $i ] ] ) && ( $all || ( in_array( $i - 1, $words, true ) && ! isset( $never[ $t['key'][ $i - 1 ] ] ) && $name( $i - 1 ) ) ) ) );
		} ) );
		$some  = (bool) array_filter( $words, $name );
		if ( ! $words || ( ! $all && ( count( $words ) > 4 || ! $some ) ) ) {
			return;
		}
		$small = ! array_filter( $words, static function ( $i ) use ( &$t ) { return $t['say'][ $i ]; } );
		$few   = $some && count( $words ) < 4; // two or three words, one of them a name: "Reed Glass" is all one
		foreach ( $words as $i ) {
			if ( ! $all && ! $name( $i ) && isset( ZDZ_Outside_Ai::towns()[ $t['key'][ $i ] ] ) ) {
				continue; // "Osric, from Springfield"
			}
			if ( ! $all && ! $name( $i ) && self::is_plain( $t['key'][ $i ] ) && ! self::census( $t['key'][ $i ] ) ) {
				continue; // "Two lamps for Osric"
			}
			if ( $all || ( ( $few || $name( $i ) ) && ( $t['say'][ $i ] || ( $small && ( ( $short && count( $words ) < 3 ) || ( $i === $from && $name( $i ) ) ) ) ) ) ) {
				$t['hold'][ $i ] = 'NAME';
			}
		}
	}

	/** nameish(), and the everyday first names that are in no list ("From: Skip"). */
	private static function called( string $k ): bool {
		return self::nameish( $k ) || isset( self::set( 'ALSO_FIRST' )[ $k ] );
	}

	/** A first name, from the public lists or an everyday one. */
	private static function called_first( string $k ): bool {
		return self::first( $k ) || isset( self::set( 'ALSO_FIRST' )[ $k ] );
	}
}
