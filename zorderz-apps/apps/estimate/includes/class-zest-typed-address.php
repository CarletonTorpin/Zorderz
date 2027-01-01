<?php
/**
 * An address in the middle of what somebody typed, or of a message a customer wrote: "We are at 14 Elm St, Fargo", "the house is
 * at 45 Pine Road in Fargo", "14 elm st". It is taken out of the words, so that no town becomes a thing with a price, and it goes
 * to the customer.
 *
 * Only for one person (ZEST_Any_Words). PURE: no database, no settings.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Typed_Address {

	/** Words that end a street's name and hardly anything else. */
	const SURE  = 'street|st|road|rd|avenue|ave|boulevard|blvd|lane|ln|dr|ct|cir|parkway|pkwy|highway|hwy';
	/** Words that end a street's name or stand for a thing: "2 gravel drive repairs", "3 windows that close". */
	const MAYBE = 'drive|court|circle|place|pl|plaza|terrace|ter|trail|trl|way|square|sq|alley|loop|row|hill|crescent|close';

	/** No part of a street's name. */
	const NOT_IN = 'at|on|in|near|by|for|and|or|of|to|from|the|with|off|that|this|our|my|your|we|i|it|is|are|was|do|does|don\'?t|won\'?t|can|can\'?t|will|not|no|each|ea|per|x|feet|foot|ft|inch|inches|dollars?|bucks?|hours?|hrs?|days?|weeks?';
	/** No town: what people write behind an address. */
	const NO_TOWN = 'best|kind|warm|sincerely|address|number|e-?mail|contact|reach|message|hi|hello|hey|can|could|would|will|also|sent|thanks?|thank|thx|cheers|regards|please|pls|today|tomorrow|tonight|asap|soon|any|anytime|and|or|but|when|this|next|on|by|for|is|it|if|we|i|me|call|text|email|the|an?|near|behind|across|between|off|unit|apt|suite|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december|each|total|both|all|back|front|side|upstairs|downstairs|side\s*door|ask|ring|park|parking|gate|code|phone|tel|cell|mobile|my|our|around|after|before|between|from|to|at|in';

	const STATES = 'AL|AK|AZ|AR|CA|CO|CT|DE|DC|FL|GA|HI|ID|IL|IN|IA|KS|KY|LA|ME|MD|MA|MI|MN|MS|MO|MT|NE|NV|NH|NJ|NM|NY|NC|ND|OH|OK|OR|PA|PR|RI|SC|SD|TN|TX|UT|VT|VA|WA|WV|WI|WY|AB|BC|MB|NB|NL|NS|NT|NU|ON|PE|QC|SK|YT';
	const NAMES  = 'alabama|alaska|arizona|arkansas|california|colorado|connecticut|delaware|florida|georgia|hawaii|idaho|illinois|indiana|iowa|kansas|kentucky|louisiana|maine|maryland|massachusetts|michigan|minnesota|mississippi|missouri|montana|nebraska|nevada|new\s+(?:hampshire|jersey|mexico|york)|(?:north|south)\s+(?:carolina|dakota)|ohio|oklahoma|oregon|pennsylvania|rhode\s+island|tennessee|texas|utah|vermont|virginia|washington|west\s+virginia|wisconsin|wyoming|alberta|british\s+columbia|manitoba|new\s+brunswick|newfoundland|nova\s+scotia|ontario|prince\s+edward\s+island|quebec|saskatchewan';
	/** A postal code: 58102, 58102-1234, K1A 0B1, LS1 4AP. */
	const CODE   = '(?:\d{4,6}(?:-\d{3,4})?|(?-i:\p{Lu}\d\p{Lu}\s?\d\p{Lu}\d|\p{Lu}{1,2}\d[\p{Lu}\d]?\s?\d\p{Lu}{2}))(?![\pL\d])';

	/**
	 * Takes the first address out.
	 *
	 * @return array{ text:string, street:string, city:string, state:string, zip:string, sure:bool }
	 *         The four of an address are '' where there is none. sure: false where the town may as well be a name ("14 Elm St, Mike").
	 */
	public static function take( string $text, int $deep = 0 ): array {
		$none = array( 'text' => $text, 'street' => '', 'city' => '', 'state' => '', 'zip' => '', 'sure' => true );
		$not  = '(?!(?:' . self::NOT_IN . ')(?![\pL\']))';
		$word = $not . '(?:\pL[\pL.\'\x{2019}\-]*|\d{1,3}(?:st|nd|rd|th)\b)';
		$unit = '(?<unit>[\s,]*(?:\b(?:unit|apt|apartment|suite|ste|lot|bldg)\b\.?|#)\s*[\pL\d\-]+)?';
		$re   = '/(?<![\pL\d.,\/\-#\p{Sc}])(?<street>\d{1,6}(?:-\d{1,5})?(?-i:[A-Za-z](?=\s))?\s+(?:' . $word . '\s+){1,5}?(?:(?<sure>' . self::SURE . ')|(?<maybe>' . self::MAYBE . '))\b\.?(?:\s+(?-i:[NSEW]{1,2}\b\.?|(?:North|South)(?:east|west)?\b|East\b|West\b))?)' . $unit . '/iu';
		$from = 0;
		while ( preg_match( $re, $text, $m, PREG_OFFSET_CAPTURE, $from ) ) {
			$from   = (int) $m[0][1] + 1;
			$street = (string) $m['street'][0];
			$before = substr( $text, 0, (int) $m[0][1] );
			$after  = substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) );
			if ( '' === trim( (string) ( $m['unit'][0] ?? '' ) ) && '.' === substr( $street, -1 ) ) {
				$street = substr( $street, 0, -1 );   // the end of the sentence as well
				$after  = '.' . $after;
			}
			$lead   = self::lead( $before );
			$sure   = isset( $m['sure'] ) && '' !== (string) $m['sure'][0] && $m['sure'][1] >= 0;
			$lead   = '' === $lead && $sure && 1 === preg_match( '/\s(?:by|to|from)\s\z/iu', $before ) ? ' ' : $lead;   // "swing by 310 n 5th st tomorrow"
			$town   = self::town( $after, '' !== $lead );
			$ends   = '' !== $town['took'] || 1 === preg_match( '/\A\s*(?:[,.;:!?)\r\n]|[\-\x{2013}\x{2014}]|\z|\p{Lu}|\p{Sc}|\d)/u', $after );
			$ends   = $ends || 1 === preg_match( ZEST_Any_Words::DOES, ltrim( $after ) );   // "14 elm st fix gate 200"
			$title  = 1 === preg_match( '/\A\S+\s+(?:[\d\p{Lu}]\S*\s*)+\z/u', $street );
			$maybe  = isset( $m['maybe'] ) && '' !== (string) $m['maybe'][0] && $m['maybe'][1] >= 0;
			if ( '' === $lead && ( ! $ends || ( $maybe && ! $title && '' === $town['took'] ) ) ) {
				continue;   // "2 main street signs", "fix 2 small loop"
			}
			if ( '' === $lead && ! $title && '' === $town['took'] && 1 === preg_match( '/\A\s*\pL/u', $after ) && 1 !== preg_match( ZEST_Any_Words::DOES, ltrim( $after ) ) ) {
				continue;
			}
			$before = (string) preg_replace( '/[\s,;:(\-\x{2013}\x{2014}]*\b(?:at|in|to|on|of|from|for|near|and|is|@)\s*\z|[\s,;:(\-\x{2013}\x{2014}@]+\z/iu', '', substr( $before, 0, strlen( $before ) - strlen( $lead ) ) );
			$after  = (string) preg_replace( '/\A[\s)]*(?=[,.;!?])|\A\)/u', '', substr( $after, strlen( $town['took'] ) ) );
			if ( '' === $before || 1 === preg_match( '/[.!?\r\n]\s*\z/u', $before ) || 1 === preg_match( '/\A[\s.,;]*\z/u', $after ) ) {
				$after = (string) preg_replace( '/\A[\s.,;:!?]+/u', '', $after );   // a sentence of its own: nothing of it stays
				$glue  = '' === $before || '' === $after ? '' : "\n";
			} elseif ( 1 === preg_match( '/\A[,.;:!?]/u', $after ) ) {
				$glue = '';
			} else {
				$glue  = 1 === preg_match( '/\A\s*(?:\p{Ll}|\p{Sc}|\d)/u', $after ) ? ' ' : "\n";
				$after = ltrim( $after );
			}
			$unit   = isset( $m['unit'] ) && $m['unit'][1] >= 0 ? trim( (string) $m['unit'][0], " ,\t\r\n" ) : '';
			$left   = trim( $before . $glue . $after );
			$next   = 0 === $deep ? self::take( $after, 1 )['street'] : '';
			if ( '' !== $next && "\n" !== $glue && 1 !== preg_match( '/[.!?\r\n]\s/u', substr( $after, 0, (int) stripos( $after, (string) strtok( $next, ',' ) ) ) ) ) {
				return $none;   // "from 14 Elm St to 22 Oak Ave": both belong to the work
			}
			return array(
				'text'   => $left,
				'street' => self::cased( trim( $street, " \t\r\n," ) ) . ( '' !== $unit ? ', ' . self::cased( $unit ) : '' ),
				'city'   => self::cased( $town['city'] ),
				'state'  => 2 === strlen( $town['state'] ) ? strtoupper( $town['state'] ) : self::cased( $town['state'] ),
				'zip'    => $town['zip'],
				'sure'   => '' !== $lead || '' !== $town['state'] . $town['zip'],
			);
		}
		// No word of a street, but a town, a state, and a postal code behind it: "14 Broadway, Fargo, ND 58102"
		if ( preg_match( '/(?<![\pL\d.,\/\-#\p{Sc}])(?<street>\d{1,6}\s+(?-i:\p{Lu}[\pL\'\x{2019}\-]*(?:\s+\p{Lu}[\pL\'\x{2019}\-]*){0,3}))(?=\s*,)/iu', $text, $m, PREG_OFFSET_CAPTURE ) && 1 !== preg_match( ZEST_Any_Words::DOES, (string) preg_replace( '/\A\d+\s+/', '', (string) $m['street'][0] ) ) ) {
			$town = self::town( substr( $text, (int) $m[0][1] + strlen( $m[0][0] ) ), true );
			$left = trim( rtrim( substr( $text, 0, (int) $m[0][1] ), " \t,;" ) . "\n" . ltrim( substr( $text, (int) $m[0][1] + strlen( $m[0][0] . $town['took'] ) ), " \t,;." ) );
			if ( '' !== $town['zip'] && '' !== $town['state'] && 1 === preg_match( '/\pL{3}/u', $left ) ) {
				return array( 'text' => $left, 'street' => (string) $m['street'][0], 'city' => self::cased( $town['city'] ), 'state' => 2 === strlen( $town['state'] ) ? strtoupper( $town['state'] ) : self::cased( $town['state'] ), 'zip' => $town['zip'], 'sure' => true );
			}
		}
		return $none;
	}

	/** What says that an address comes, right before it: "We are at ", "the house is at ", "Address: ". '' where nothing does. */
	private static function lead( string $before ): string {
		$own   = '(?:(?:our|my|the|his|her|their|job|home|street|service|site|mailing)\s+){0,2}(?:house|home|place|address|property|location|apartment|building|shop|office|site|job|addr)';
		$start = '(?:(?<=[.!?,;:\r\n(])\s*|\A\s*|(?<=\s)(?:and|but|so)\s+)';
		foreach ( array(
			'/' . $start . '(?:we|i)(?:\s+(?:are|am|live|re|m)|[\'\x{2019}]?(?:re|m))\b(?:\s+(?:located|living|over|here|out|both))*\s*(?:at|on|in|@|:)?\s*\z/iu',
			'/' . $start . '(?:(?:it|this|that)(?:[\'\x{2019}]?s|\s+is|\s+would\s+be)\s+(?:for\s+|at\s+)*(?:' . $own . '\s+)?(?:at\s+)?|' . $own . '(?:\s+(?:is|would\s+be))?(?:\s+located)?\s*(?:at|on|:|=|-)?)\s*\z/iu',
			'/(?<=\s)(?:im|ive\s+at|i\s+live|we\s+live|were|located)\s+at\s+\z/iu',
			'/(?<=\s)(?:at|to|in|for)\s+' . $own . '\s*[,:\-]?\s*(?:at\s+|on\s+)?\z/iu',
			'/(?<=[\s,(])(?:at|@)\s*\z/iu',
			'/\A(?:at|@)\s*\z/iu',
		) as $re ) {
			if ( preg_match( $re, $before, $m ) && '' !== trim( $m[0] ) ) {
				return $m[0];
			}
		}
		return '';
	}

	/** The town, the state, and the postal code behind a street. $told: something said that an address comes. */
	private static function town( string $after, bool $told ): array {
		$none = array( 'took' => '', 'city' => '', 'state' => '', 'zip' => '' );
		$not  = '(?!(?:' . self::NO_TOWN . ')(?![\pL\']))';
		$big  = '(?-i:(?:(?:St|Mt|Ft)\.\s*)?\p{Lu}[\pL\'\x{2019}\-]*(?:[ \t]+(?i)' . $not . '(?-i)\p{Lu}[\pL\'\x{2019}\-]*){0,2}?)(?![\pL\'])';
		$any  = $not . '(?:(?:st|mt|ft)\.\s*)?\pL[\pL\'\x{2019}\-]{2,}(?:[ \t]+' . $not . '\pL[\pL\'\x{2019}\-]{2,}){0,2}?(?![\pL\'])';
		$st   = '(?<state>(?-i:\p{Lu}{2})|' . self::STATES . '|' . self::NAMES . ')(?![\pL\d\'])';
		$sep  = '(?:\s*,\s*|[ \t]+)';
		$gap  = '\.?(?:\s*,\s*|\s*[\r\n]+\s*|\s+in\s+|[ \t]+)';
		$end  = '(?=\s*(?:[.!?;:\r\n)]|\z|,?\s*(?:thanks?|thank\s+you|thx|cheers)\b))';
		foreach ( array(
			'/\A' . $gap . '(?<city>' . $any . ')' . $sep . $st . '(?:\.?' . $sep . '(?<zip>' . self::CODE . '))?/iu',
			'/\A' . $gap . '(?<city>' . $not . $big . '|' . $any . ')' . $sep . '(?<zip>' . self::CODE . ')/iu',
			'/\A\.?(?:\s*,\s*|\s+in\s+)(?<city>' . $not . $big . ')(?=\s*(?:[,.!?;:\r\n)\-]|\z|\p{Sc}|\d)|\s+(?-i:\p{Ll})|\s+(?:' . self::NO_TOWN . ')(?![\pL\']))/iu',
			'/\A\.?(?:\s*,\s*|\s+in\s+)(?<city>' . $any . ')' . $end . '/iu',
			'/\A\s*,?\s*(?<zip>' . self::CODE . ')(?=\s*(?:[,.!?;\r\n)]|\z))/iu',
		) as $k => $re ) {
			if ( ! preg_match( $re, $after, $m ) ) {
				continue;
			}
			$code = (string) ( $m['zip'] ?? '' );
			if ( 0 === $k && '' === $code && 1 === preg_match( '/\A(?:in|or|me|hi|on|ok|oh|la|pa|ma|de|al|id)\z/', (string) $m['state'] ) ) {
				continue;   // "... thanks me"
			}
			return array( 'took' => $m[0], 'city' => trim( (string) ( $m['city'] ?? '' ) ), 'state' => rtrim( (string) ( $m['state'] ?? '' ), '.' ), 'zip' => $code );
		}
		return $none;
	}

	/** "14 elm st" as it stands on a paper; whoever typed a capital letter knows how it is written. */
	private static function cased( string $s ): string {
		$s = (string) preg_replace( '/\s+/u', ' ', $s );
		return 1 === preg_match( '/\p{Lu}/u', $s ) ? $s : (string) preg_replace_callback( '/(?<![\pL\d\'])\pL/u', static function ( array $m ): string { return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $m[0], 'UTF-8' ) : strtoupper( $m[0] ); }, $s );
	}
}
