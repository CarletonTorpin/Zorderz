<?php
/**
 * Zorderz Leads: what a person changed in a draft, handed to the assistant's style memory with the customer taken out.
 *
 * When someone changes an Ai draft and sends it (or says it went from their mail app), the draft before and after goes to
 * the filter `zana_style_app_edit`, so their later drafts read more like them. This lead's names in every spelling, its
 * company, e-mail and phone, any other address, phone, street, amount and long number are taken out of BOTH texts first: a
 * style rule is about how someone writes, never about a customer.
 *
 * Never a template, never a Privacy View account. Nothing waits on it, and a failure here never touches the e-mail.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Email_Learning {

	/** First names that are everyday words too: taken out only where they start with a capital (never "we will"). */
	const NAME_WORDS = array( 'will', 'may', 'june', 'april', 'august', 'rose', 'mark', 'bill', 'grant', 'hope', 'joy', 'faith', 'grace', 'sky', 'summer', 'dawn', 'rich', 'art', 'chase',
		'page', 'sue', 'pat', 'rob', 'don', 'dean', 'guy', 'ray', 'gene', 'miles', 'chance', 'cliff', 'glen', 'dale', 'bud', 'buck', 'rocky', 'sunny', 'star', 'penny', 'ruby', 'amber', 'ivy', 'holly', 'lily',
		'iris', 'violet', 'jade', 'pearl', 'crystal', 'honey', 'candy', 'drew', 'jack', 'victor', 'max', 'van', 'west', 'north', 'south', 'east' );

	/** Words with a capital in the middle of a sentence that are nobody's name. */
	const CAPITALS = array( 'i', 'i\'m', 'i\'ll', 'i\'ve', 'i\'d', 'ok', 'okay', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'january', 'february', 'march', 'april', 'may',
		'june', 'july', 'august', 'september', 'october', 'november', 'december', 'christmas', 'thanksgiving', 'easter' );

	/** The same letter with its accents. */
	private const LETTERS = array( 'a' => 'aàáâãäåāăą', 'c' => 'cçćč', 'd' => 'dďđ', 'e' => 'eèéêëēėęě', 'g' => 'gğ', 'i' => 'iìíîïīį', 'l' => 'lł', 'n' => 'nñńň', 'o' => 'oòóôõöøōő', 'r' => 'rř', 's' => 'sśšş',
		't' => 'tťţ', 'u' => 'uùúûüūůű', 'y' => 'yýÿ', 'z' => 'zźżž' );

	/**
	 * Hand over this person's edit of a draft.
	 *
	 * @param array $row the draft as the Ai wrote it: subject, body, model
	 * @return string what the style memory answered ('recorded', 'same', 'off', 'denied', ...), 'none' when nothing was handed
	 *                over, 'error' when it failed
	 */
	public static function learn( int $uid, array $lead, array $row, string $subject, string $body ): string {
		if ( $uid <= 0 || in_array( (string) ( $row['model'] ?? '' ), array( '', ZL_Lead_Email::TEMPLATE, ZL_Lead_Email::RESERVED ), true )
			|| ZL_Lead_Groups::pv_on( $uid ) || ! function_exists( 'has_filter' ) || ! has_filter( 'zana_style_app_edit' ) ) {
			return 'none';
		}
		$was  = array( trim( (string) ( $row['subject'] ?? '' ) ), trim( str_replace( array( "\r\n", "\r" ), "\n", (string) ( $row['body'] ?? '' ) ) ) );
		$sent = array( trim( $subject ), trim( $body ) );
		if ( '' === $was[0] || '' === $was[1] || $was === $sent ) {
			return 'none';
		}
		try {
			$phone  = ZL_Email_Words::sender_phone( $uid );
			$before = self::scrub( 'Subject: ' . $was[0] . "\n\n" . $was[1], $lead, $phone );
			$after  = self::new_names( $before, self::scrub( 'Subject: ' . $sent[0] . "\n\n" . $sent[1], $lead, $phone ) );
			$r      = apply_filters( 'zana_style_app_edit', null, $uid, array( 'app' => ZL_Email_Words::CALLER, 'before' => $before, 'after' => $after ) );
		} catch ( \Throwable $e ) {
			return 'error';
		}
		return is_string( $r ) ? $r : 'none';
	}

	/**
	 * A text with this lead's details taken out, in this order:
	 *   - e-mail addresses: [email];
	 *   - phone numbers in any common spelling, and the lead's and the sender's own in any spelling at all, their last seven
	 *     digits too: [phone];
	 *   - a street address, by its street word or as a house number before capitalised words: [street]. A lower-case count
	 *     ("4 small tables the same way") is none;
	 *   - amounts: [amount]; postal codes and any run of five or more digits: [number];
	 *   - whoever a greeting names ("Hi Casey," is "Hi [customer name],"; never "Hi there"), and the name after a title;
	 *   - the lead's names: the whole name, the company, every part of the first and the last name, whole words in any case,
	 *     with or without accents, a curly apostrophe or a plural s. A name that is an everyday word ("Will") only where it
	 *     has a capital; a name of one letter never.
	 * The town stays: a style rule may not name a place.
	 */
	public static function scrub( string $text, array $lead, string $sender_phone = '' ): string {
		$t = (string) preg_replace( array(
			'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu',
			'/(?<![\d\-])(?:\+?\d{1,3}[\s.\-]?)?\(?\d{3}\)?[\s.\-]?\d{3}[\s.\-]?(?:\d{4}|\d{2}[\s.\-]\d{2})(?![\d\-])/u',
			'/(?<![\d\-])\d{3}[\s.\-]\d{4}(?![\d\-])/u',
			'/(?<![\d\-])(?:\+|\b0)\d(?:[\s().\-]{0,3}\d){7,13}(?![\d\-])/u',
		), array( '[email]', '[phone]', '[phone]', '[phone]' ), $text );
		foreach ( array( (string) ( $lead['phone'] ?? '' ), $sender_phone ) as $phone ) {
			$d = (string) preg_replace( '/\D+/', '', $phone );
			$d = 11 === strlen( $d ) && '1' === $d[0] ? substr( $d, 1 ) : $d;
			foreach ( array_unique( array( $d, substr( $d, -7 ) ) ) as $x ) {
				if ( strlen( $x ) >= 7 ) {
					$t = (string) preg_replace( '/(?<!\d)(?:\+?\d{1,3}\D{0,2})?\(?' . implode( '\D{0,3}', str_split( $x ) ) . '(?!\d)/u', '[phone]', $t );
				}
			}
		}

		$cap   = '\p{Lu}[\p{L}\'’\-]*\.?';
		$title = static function ( string $words ): string {   // a street word as it is written in an address: with a capital
			return (string) preg_replace_callback( '/(?<=^|\||\+)\p{Ll}/u', static function ( $m ) { return mb_strtoupper( $m[0] ); }, $words );
		};
		$t = (string) preg_replace( array(
			'/\b\d{1,6}[ \t]+(?:[NSEW]\.?[ \t]+)?(?:' . $cap . '[ \t]+){0,3}(?:' . $title( ZL_Email_Words::street_words( 'end' ) ) . ')\b\.?/u',
			'/\b\d{1,6}[ \t]+(?:' . $title( ZL_Email_Words::street_words( 'first' ) ) . ')\b(?:[ \t]+' . $cap . '){0,4}/u',
			'/\b\d{2,6}[ \t]+(?:[NSEW]\.?[ \t]+)?' . $cap . '(?:[ \t]+' . $cap . '){0,3}/u',
		), '[street]', $t );
		$t = (string) preg_replace( ZL_Email_Words::money_patterns(), '[amount]', $t );
		$t = (string) preg_replace( '/\[amount\](?=[\p{L}\p{N}])/u', '[amount] ', $t );   // the space the pattern took with it
		$t = (string) preg_replace( array( '/\b[A-Z]{1,2}\d[A-Z\d]?\s?\d[A-Z]{2}\b/u', '/\b[A-Z]\d[A-Z]\s?\d[A-Z]\d\b/u', '/(?<![\p{L}\d])\d{5,}(?!\d)/u' ), '[number]', $t );

		$t = (string) preg_replace_callback(
			'/^([ \t]*(?:Hi|Hello|Hey|Hiya|Dear|Good (?:morning|afternoon|evening)|Morning|Afternoon|Evening)\b[ \t]+)([^\s,!:;.]{1,40}(?:[ \t]+[^\s,!:;.]{1,40}){0,2}?)([ \t]*(?:[,!:;.]|$))/imu',
			static function ( $m ) {
				$nobody = preg_match( '/^(?:there|all|everyone|everybody|folks|team|friends?|neighbou?rs?|again|y\'?all|mr|mrs|ms|miss|mx|dr)$/iu', trim( $m[2] ) );
				return $nobody || '[' === $m[2][0] ? $m[0] : $m[1] . '[customer name]' . $m[3];
			}, $t );
		$t = (string) preg_replace( '/\b(Mr|Mrs|Ms|Miss|Mx|Dr)\.?\s+\p{Lu}[\p{L}\'’\-]+/u', '$1. [customer last name]', $t );

		foreach ( self::names( $lead ) as $name => $mark ) {
			$capital = self::is_everyday( (string) $name ) ? '(?-i:(?=\p{Lu}))' : '';
			$t       = (string) preg_replace( '/(?<![\p{L}\p{N}])' . $capital . self::name_pattern( (string) $name ) . '(?:\'s|’s|es|s)?(?![\p{L}\p{N}])/iu', $mark, $t );
		}
		return $t;
	}

	/** Every way this lead's names may be written, the longest first: name => what stands in for it. */
	private static function names( array $lead ): array {
		$first = trim( (string) ( $lead['first_name'] ?? '' ) );
		$last  = trim( (string) ( $lead['last_name'] ?? '' ) );
		$firm  = trim( (string) ( $lead['organization'] ?? '' ) );
		$out   = array();
		if ( mb_strlen( $first ) >= 2 && mb_strlen( $last ) >= 2 ) {
			$out[ $first . ' ' . $last ] = '[customer name]';
		}
		if ( mb_strlen( $firm ) >= 2 ) {
			$out[ $firm ] = '[customer company]';
		}
		foreach ( array( '[customer first name]' => $first, '[customer last name]' => $last ) as $mark => $whole ) {
			foreach ( (array) preg_split( '/\s*(?:&|,|\/|\+|\band\b)\s*|-|\s+/iu', $whole ) as $part ) {
				$part = trim( (string) $part, " .'’" );
				if ( mb_strlen( $part ) >= 2 && ! isset( $out[ $part ] ) ) {
					$out[ $part ] = $mark;
				}
			}
		}
		uksort( $out, static function ( $a, $b ) { return mb_strlen( (string) $b ) - mb_strlen( (string) $a ); } );
		return $out;
	}

	private static function is_everyday( string $name ): bool {
		$w = mb_strtolower( $name );
		return in_array( $w, self::NAME_WORDS, true ) || ( class_exists( 'ZDZ_Private' ) && isset( ZDZ_Private::common_words()[ $w ] ) );
	}

	/** Pure. A name as a pattern: with or without its accents, a straight or a curly apostrophe or none, a hyphen or a space. */
	public static function name_pattern( string $name ): string {
		static $base = null;
		if ( null === $base ) {
			$base = array();
			foreach ( self::LETTERS as $k => $all ) {
				foreach ( (array) preg_split( '//u', $all, -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
					$base[ $ch ] = $k;
				}
			}
		}
		$out = '';
		foreach ( (array) preg_split( '//u', mb_strtolower( strtr( $name, array( '’' => "'", '‘' => "'" ) ) ), -1, PREG_SPLIT_NO_EMPTY ) as $ch ) {
			if ( isset( $base[ $ch ] ) ) {
				$out .= '[' . self::LETTERS[ $base[ $ch ] ] . ']';
			} elseif ( "'" === $ch ) {
				$out .= "['’]?";
			} elseif ( '-' === $ch ) {
				$out .= '[\s\-]?';
			} else {
				$out .= preg_match( '/\s/u', $ch ) ? '\s+' : preg_quote( $ch, '/' );
			}
		}
		return $out;
	}

	/**
	 * Pure. A word with a capital that the edit brought into the middle of a sentence is most often a name the person typed
	 * ("you and Riley"): it becomes [name]. A word at the start of a sentence or a line, one the draft had already, and
	 * CAPITALS stay.
	 */
	public static function new_names( string $before, string $after ): string {
		$had = array_fill_keys( (array) preg_split( '/[^\p{L}\'’]+/u', mb_strtolower( $before ), -1, PREG_SPLIT_NO_EMPTY ), true );
		return (string) preg_replace_callback( '/(?<=[\p{Ll}\p{N},;:)\]]\s)(?<!\ASubject: )(\p{Lu}[\p{L}\'’\-]*)/u', static function ( $m ) use ( $had ) {
			$w = mb_strtolower( str_replace( '’', "'", $m[1] ) );
			return isset( $had[ $w ] ) || in_array( $w, self::CAPITALS, true ) ? $m[1] : '[name]';
		}, $after );
	}
}
