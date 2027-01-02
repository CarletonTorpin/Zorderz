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
	const NOT_IN = 'at|on|in|near|by|for|and|or|of|to|from|the|with|off|that|this|our|my|your|we|i|it|is|are|was|do|does|don\'?t|won\'?t|can|can\'?t|will|not|no|each|ea|apiece|total|installed|flat|per|x|feet|foot|ft|inch|inches|dollars?|bucks?|hours?|hrs?|days?|weeks?';
	/** No town: what people write behind an address. */
	const NO_TOWN = 'best|kind|warm|sincerely|address|number|e-?mail|contact|reach|message|hi|hello|hey|can|could|would|will|also|sent|thanks?|thank|thx|cheers|regards|please|pls|today|tomorrow|tonight|asap|soon|any|anytime|and|or|but|when|this|next|on|by|for|is|it|if|we|i|me|call|text|email|the|an?|near|behind|across|between|off|unit|apt|suite|(?:mon|tues|wednes|thurs|fri|satur|sun)day|january|february|march|april|may|june|july|august|september|october|november|december|each|total|both|all|back|front|side|upstairs|downstairs|side\s*door|ask|ring|park|parking|gate|code|phone|tel|cell|mobile|my|our|around|after|before|between|from|to|at|in';

	/** Makes of things that stand behind a street as a town does, and are none: "14 Elm St Ikea dresser 80". */
	const MAKES = 'ikea|sony|kohler|moen|delta|maytag|bosch|frigidaire|electrolux|kitchenaid|roomba|ecobee|honeywell|generac|andersen|pella|marvin|velux|trex|behr|sherwin|wayfair|peloton|nordictrack|kenmore|hisense|vizio|sonos|roku|philips|lutron|leviton|stihl|husqvarna|toro|honda|deere|craftsman|ryobi|dewalt|makita|schlage|kwikset|rheem|lennox|trane|goodman|chamberlain|liftmaster|culligan|husky|rubbermaid|traeger|hayward|pentair|jacuzzi|tesla|simplisafe|arlo|wyze|eufy|ford|chevy|chevrolet|dodge|toyota|nissan|subaru|jeep|volvo|audi|bmw|mazda|kia|buick|cadillac|chrysler|gmc|hyundai|lexus|acura|infiniti|volkswagen|vw|yamaha|kawasaki|suzuki|mitsubishi|ducati|polaris|kubota|bobcat|steinway|nikon|canon|epson|xerox|lenovo|bissell|miele|whirlpool|samsung|panasonic|toshiba|amana|thermador|westinghouse|broan|ridgid|milwaukee|hilti|grohe|hansgrohe|toto|daikin|fujitsu|navien|rinnai|noritz|insinkerator';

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
	public static function take( string $text, int $deep = 0, bool $named = false ): array {
		$none = array( 'text' => $text, 'street' => '', 'city' => '', 'state' => '', 'zip' => '', 'sure' => true );
		$not  = '(?!(?:' . self::NOT_IN . ')(?![\pL\']))';
		$word = $not . '(?:\pL[\pL.\'\x{2019}\-]*|\d{1,3}(?:st|nd|rd|th)\b)';
		$unit = '(?<unit>[\s,]*(?:\b(?:unit|apt|apartment|suite|ste|lot|bldg)\b\.?|#)\s*[\pL\d\-]+)?';
		$re   = '/(?<![\pL\d.,\/\-#\p{Sc}])(?<street>\d{1,6}(?:-\d{1,5})?(?-i:[A-Za-z](?=\s))?[ \t]+(?:' . $word . '\s+){1,5}?(?:(?<sure>' . self::SURE . ')|(?<maybe>' . self::MAYBE . '))\b(?!\s*(?:foot|feet|ft|yards?|yds?|inch|inches|meters?)\b)\.?(?:\s+(?:(?:[NS][EW]?|[EW])\b(?![\'\x{2019}\-])\.?|(?-i:(?:(?:North|South)(?:east|west)?|East|West)\b(?![ \t]+\p{Lu}\p{Ll}))))?)' . $unit . '/iu';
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
			if ( '' === $lead && '' !== trim( $before ) && preg_match( '/\A[ \t]+(\pL[\pL\'\x{2019}\-]*)/u', $after, $firm ) && 1 === preg_match( ZEST_Typed_Whose::FIRM, $firm[1] ) && 1 !== preg_match( '/\A(?:apartments?|condos?|condominiums|townhomes|family|residence|household|farms?)\z/iu', $firm[1] ) ) {
				continue;   // "wash windows 265 Oak Street Cafe": a price, and who it is for
			}
			$sure   = isset( $m['sure'] ) && '' !== (string) $m['sure'][0] && $m['sure'][1] >= 0;
			$lead   = '' === $lead && $sure && 1 === preg_match( '/\s(?:by|to|from)\s\z/iu', $before ) ? ' ' : $lead;   // "swing by 310 n 5th st tomorrow"
			$town   = self::town( $after, '' !== $lead, $before );
			$town   = '' === $town['state'] . $town['zip'] && self::known( $after ) ? self::known( $after ) : $town;
			$town   = '' === $town['took'] && ( $sure || '' !== $lead ) ? self::town_right_behind( $after, $before, $named ) : $town;
			$ends   = '' !== $town['took'] || 1 === preg_match( '/\A\s*(?:[,.;:!?)\r\n]|[\-\x{2013}\x{2014}]|\z|\p{Lu}|\p{Sc}|\d)/u', $after );
			$ends   = $ends || 1 === preg_match( ZEST_Any_Words::DOES, ltrim( $after ) );   // "14 elm st fix gate 200"
			$title  = 1 === preg_match( '/\A\S+\s+(?:[\d\p{Lu}]\S*\s*)+\z/u', $street );
			$plain  = 1 === preg_match( '/\A\d{2,}\D.*\b(?:st|ave|blvd|rd|ln|pkwy|hwy)\z/isu', $street ) && 1 !== preg_match( '/(?<![\pL\d])' . substr( rtrim( ZEST_Any_Words::DOES, '/iu' ), 3 ) . '\s*\z/iu', $before );   // "14 elm st back door 200": nobody sells "main st signs"
			$plain  = $plain || ( $sure && $named ) || ( $sure && ( '' === trim( $before ) ? $title || 1 === preg_match( '/\A\d\d|\b(?:st|rd|ave|blvd|ln|dr|ct|cir|pkwy|hwy)\z/i', $street ) || 1 !== preg_match( '/\A\s+\pL+s\b/u', $after ) : ZEST_Typed_Whose::somebody_in_front( $before ) ) );   // it begins the words, or stands right behind whose it is
			$plain  = $plain || ( $sure && 1 === preg_match( '/\A\s+(?:thanks?|thank\s+you|thx|cheers|please|pls|call|text|asap|today|tomorrow|tonight|before|after)(?![\pL\'])/iu', $after ) );
			$maybe  = isset( $m['maybe'] ) && '' !== (string) $m['maybe'][0] && $m['maybe'][1] >= 0;
			if ( '' === $lead && ! $plain && ( ! $ends || ( $maybe && ! $title && '' === $town['took'] ) ) ) {
				continue;   // "2 main street signs", "fix 2 small loop"
			}
			if ( '' === $lead && ! $plain && ! $title && '' === $town['took'] && 1 === preg_match( '/\A\s*\pL/u', $after ) && 1 !== preg_match( ZEST_Any_Words::DOES, ltrim( $after ) ) ) {
				continue;
			}
			$before = (string) preg_replace( '/[\s,;:(\-\x{2013}\x{2014}]*\b(?:at|in|to|on|of|from|for|near|and|is|@)\s*\z|[\s,;:(\-\x{2013}\x{2014}@]+\z/iu', '', substr( $before, 0, strlen( $before ) - strlen( $lead ) ) );
			$after  = (string) preg_replace( '/\A[\s)]*(?=[,.;!?])|\A\)/u', '', substr( $after, strlen( $town['took'] ) ) );
			if ( '' === $before || 1 === preg_match( '/[.!?\r\n]\s*\z/u', $before ) || 1 === preg_match( '/\A[\s.,;]*\z/u', $after ) ) {
				$after = (string) preg_replace( '/\A[\s.,;:!?]*(?:and[ \t]+(?=\pL))?/iu', '', $after );   // a sentence of its own: nothing of it stays
				$glue  = '' === $before || '' === $after ? '' : "\n";
			} elseif ( 1 === preg_match( '/\A[,.;:!?]/u', $after ) ) {
				$glue = '';
			} else {
				$next  = 1 !== preg_match( '/\d/', (string) preg_replace( '/' . ZEST_Typed_Estimate::PHONE . '/u', '', $after ) ) && 1 === preg_match( '/\A\s*(?:can|could|would|please|pls|my|our|the|we|i|there|when|if|and[ \t]+(?:the|my|our|we|i|it|they|there|an?|can|could))\b/iu', $after );   // "this is Pat 14 Elm St my gate is broken"
				$after = $next ? (string) preg_replace( '/\A\s*and[ \t]+/iu', '', $after ) : $after;
				$reach = 1 === preg_match( '/\A\s*(?:' . ZEST_Typed_Estimate::PHONE . '|' . ZEST_Typed_Estimate::MAIL . ')/iu', $after );   // and no price of what stood before the address
				$glue  = $reach ? ', ' : ( ! $next && 1 === preg_match( '/\A\s*(?:\p{Ll}|\p{Sc}|\d)/u', $after ) ? ' ' : "\n" );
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
				'sure'   => '' !== $lead || '' !== $town['state'] . $town['zip'] || ! empty( $town['new'] ),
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

	/** The town, the state, and the postal code behind a street. $told: something said that an address comes; $before: what stands before it. */
	private static function town( string $after, bool $told, string $before = '' ): array {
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
			if ( array_filter( (array) preg_split( '/\s+/u', (string) ( $m['city'] ?? '' ) ), static function ( string $w ): bool { return 1 === preg_match( ZEST_Any_Words::DOES, $w ); } ) ) {
				continue;   // "Minot wash windows 1572": a price, and no postal code
			}
			if ( '' !== $code && 1 === $k && ZEST_Any_Words::is_work( (string) $m['city'] ) ) {
				continue;   // "Fargo kitchen remodel 4500"
			}
			if ( '' !== $code && in_array( $k, array( 1, 4 ), true ) && 1 === preg_match( '/\A\d{1,4}00\z|\A\d{4}\z/', $code ) && 1 !== preg_match( '/\d/', substr( $after, strlen( $m[0] ) ) ) && self::says_work( $before ) ) {
				continue;   // "kitchen remodel 14 Elm St Fargo 4500": the one number that can be its price
			}
			if ( 0 === $k && '' === $code && 1 === preg_match( '/\A(?:in|or|me|hi|on|ok|oh|la|pa|ma|de|al|id)\z/', (string) $m['state'] ) ) {
				continue;   // "... thanks me"
			}
			return array( 'took' => $m[0], 'city' => trim( (string) ( $m['city'] ?? '' ) ), 'state' => rtrim( (string) ( $m['state'] ?? '' ), '.' ), 'zip' => $code );
		}
		return $none;
	}

	/** What a town of more words ends with. */
	const ENDS = 'City|Falls|Springs|Beach|Rapids|Forks|Park|Hills?|Heights|Lakes?|Grove|Valley|Bay|Harbou?r|Junction|Island|Bluffs?|Creek|River|Rock|Point|Ridge|Cent(?:er|re)|Landing|Crossing|Village|Vista|View|Mills|Haven|Plains|Prairie|Meadows?|Shores|Cove|Summit|Township|Borough';

	/** Is it written down as a town, or called like one, and is nothing else said with it? */
	public static function is_town( string $s ): bool {
		$is = self::known( ' ' . trim( $s ) );
		return null !== $is && strlen( trim( $is['took'] ) ) === strlen( trim( $s ) );
	}

	/** A town that is written down (data/towns.php), or that is called like one ("Thief River Falls"), right behind a street; or null. */
	private static function known( string $after ): ?array {
		static $re = '';
		if ( '' === $re ) {
			$all = require __DIR__ . '/data/towns.php';
			$any = static function ( string $list, callable $as ): string {
				$w = explode( '|', $list );
				usort( $w, static function ( string $a, string $b ): int { return strlen( $b ) - strlen( $a ); } );   // "grand forks" before "grand"
				return implode( '|', array_map( $as, $w ) );
			};
			$re = '/\A(?:\.?[ \t]+|\s*,\s*|\.?\s*[\r\n]\s*)(?<city>' . $any( $all['all'], static function ( string $x ): string { return str_replace( array( '\\ ', "'", 'saint[ \t]+' ), array( '[ \t]+', '[\'\x{2019}]?', '(?:saint|st\.?)[ \t]+' ), (string) preg_replace( '/\A(st|ft)\\\\? /', '$1\.?[ \t]+', preg_quote( $x, '/' ) ) ); } )
				. '|(?-i:' . $any( $all['words'], 'ucfirst' ) . '|(?!Kitchen|Back|Front)\p{Lu}[\pL\'\x{2019}\-]+[ \t]+(?:\p{Lu}[\pL\'\x{2019}\-]+[ \t]+)?(?:' . self::ENDS . ')))(?![\pL\d\'\x{2019}\-])(?!\s+(?:' . self::SURE . '|' . self::MAYBE . ')\b)/iu';
		}
		return 1 === preg_match( $re, $after, $m ) ? array( 'took' => $m[0], 'city' => (string) preg_replace( '/\s+/u', ' ', $m['city'] ), 'state' => '', 'zip' => '', 'new' => true ) : null;
	}

	/**
	 * "14 Elm St Fargo fix the gate 200", said without a comma: a word right behind the street that no list knows, as a thing or as a first
	 * name, is the town, where the work is said somewhere else. "14 Elm St back door 200" names none.
	 */
	private static function town_right_behind( string $after, string $before, bool $named = false ): array {
		$none = array( 'took' => '', 'city' => '', 'state' => '', 'zip' => '' );
		$known = $named || ( ZEST_Typed_Whose::stands_alone( $before ) && ! self::says_work( $before ) );   // it is known already whose it is, or somebody is named in front of it
		if ( $known && preg_match( '/\A[ \t]*\r?\n[ \t]*((?:\pL[\pL\'\x{2019}\-]+[ \t]+){0,2}(\pL[\pL\'\x{2019}\-]+))[ \t]*(?=\r?\n)/u', $after, $m ) && ! ZEST_Typed_Whose::is_word( $m[2] ) && ! ZEST_Any_Words::is_work( $m[1] ) ) {
			return array( 'took' => $m[0], 'city' => $m[1], 'state' => '', 'zip' => '', 'new' => true );   // a row of its own under the street
		}
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || ! preg_match( '/\A(\.?[ \t]+' . ( $known ? '|[ \t]*,[ \t]*' : '' ) . ')(\pL[\pL\'\x{2019}\-]+(?:[ \t]+\pL[\pL\'\x{2019}\-]+){0,3})/u', $after, $m ) ) {
			return $none;
		}
		list( , $gap, $words ) = $m;
		$does = 1 === preg_match( '/(?<![\pL\d])' . substr( ZEST_Any_Words::DOES, 3 ), $before ) || ( '.' === $gap[0] && 1 === preg_match( '/[.!?\r\n]\s*' . substr( ZEST_Any_Words::DOES, 3 ), $after ) );   // "14 Elm Street. Fargo. Fix the gate."
		$does = $does || self::says_work( $before );
		$took = '';
		foreach ( (array) preg_split( '/[ \t]+/u', $words ) as $i => $w ) {
			if ( $i > 2 || 1 === preg_match( '/\A(?:' . self::NO_TOWN . '|' . self::NOT_IN . ')\z/iu', $w ) || 1 === preg_match( ZEST_Any_Words::DOES, $w ) ) {
				return $none;
			}
			$took .= ( '' === $took ? '' : ' ' ) . $w;
			$k     = ZDZ_Private::norm( $w );
			if ( ZDZ_Plain_Words::is_listed( $k ) || ( ! $known && ZDZ_Plain_Words::is_a_first_name( $k ) ) ) {
				continue;   // "West Fargo", "Grand Rapids"
			}
			if ( 1 === preg_match( '/\A(?:' . self::MAKES . ')\z/iu', $w ) || ZEST_Any_Words::is_work( $w ) ) {
				return $none;
			}
			$took = (string) ( preg_match( '/\A(?:\.?[ \t]+|[ \t]*,[ \t]*)' . str_replace( ' ', '[ \t]+', preg_quote( $took, '/' ) ) . '/u', $after, $x ) ? $x[0] : '' );
			$rest = substr( $after, strlen( $took ) );
			if ( ! $named && ZDZ_Plain_Words::is_a_first_name( $k ) && 1 === preg_match( '/\A[\s.!]*\z/u', $rest ) ) {
				return $none;   // "... 8 Birch Ln. Jo": who wrote it
			}
			$next = (string) ( preg_match( '/\A[ \t]+(\pL+)/u', $rest, $x ) ? $x[1] : '' );
			$ends = 1 === preg_match( '/\A\s*(?:\z|[.!?;:,\r\n)])/u', $rest ) && ( $does || $known );
			$ends = $ends || ( 1 === preg_match( '/\A\s*(?:\p{Sc}\s*)?\d/u', $rest ) && $does && 1 !== preg_match( '/\d\d|\p{Sc}/u', $before ) );   // "fix the gate at 14 Elm St Fargo 200"
			$ends = $ends || ( '' !== $next && ( 1 === preg_match( ZEST_Any_Words::DOES, ltrim( $rest ) ) || ( $does && ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $next ) ) && ! ZDZ_Plain_Words::is_listed( ZDZ_Private::norm( $next ) ) ) ) );
			$ends = $ends || ( ( $does || $known ) && 1 === preg_match( '/\A\s*' . ZEST_Typed_Estimate::PHONE . '/u', $rest ) ) || ( $known && 1 === preg_match( '/\A\s*(?:\p{Sc}\s*)?\d[\d.,]*\s*\z/u', $rest ) );
			$ends = $ends || ( 1 === preg_match( '/\A[ \t]+(?:\d{1,3}[ \t]+)?(\pL[\pL\'\x{2019}\-]+)(?=[^\r\n]*\d)/u', $rest, $x ) && ZEST_Typed_Whose::is_word( $x[1] ) && 1 !== preg_match( '/\A(?:' . self::NO_TOWN . '|' . self::NOT_IN . ')\z/iu', $x[1] ) );   // "14 Elm St Fargo lawn mowing 45", "... Fargo 3 outlets 40 each"
			$ends = $ends || 1 === preg_match( '/\A[ \t]+(?:can|could|would|will|please|pls|my|our|the|we|i|is|are|it|its|there|need|needs|want|wants|has|have|thanks?|thx|today|tomorrow|when|if|but|so|and[ \t]+(?:the|my|our|we|i|it|they|there|an?|can|could))\b/iu', $rest );   // "... Fargo my gate is broken"
			$ends = $ends || ( '' === trim( $before ) && preg_match( '/\A((?:[ \t]+\pL[\pL\'\x{2019}\-]+){1,3}?)[ \t]+(?=' . substr( ZEST_Any_Words::DOES, 3, -3 ) . ')/iu', $rest, $x ) && ZEST_Typed_Whose::begins( (array) preg_split( '/[ \t]+/u', trim( $x[1] ) ), ltrim( substr( $rest, strlen( $x[0] ) ) ) ) );   // "14 Elm St Fargo Riley Reed fix the sink 90"
			return $ends && '' !== $took ? array( 'took' => $took, 'city' => trim( (string) preg_replace( '/\s+/u', ' ', $took ), ' .,' ), 'state' => '', 'zip' => '', 'new' => true ) : $none;
		}
		return $none;
	}

	/** Is that work, said by what it is ("tree trimming", "junk removal", "haircut")? Everyday words alone, without a price, and nobody's name. */
	private static function says_work( string $before ): bool {
		$w = (array) preg_split( '/[ \t]+/u', trim( (string) preg_replace( '/\A.*[\r\n]/su', '', $before ), " \t,.;:" ), -1, PREG_SPLIT_NO_EMPTY );
		return $w && ! preg_match( '/\d|\p{Sc}/u', implode( ' ', $w ) ) && ( ZEST_Any_Words::is_work( implode( ' ', $w ) ) || ! array_filter( $w, static function ( string $x ): bool { return ! ZEST_Typed_Whose::is_word( $x ) || ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $x ) ); } ) );
	}

	/** "14 elm st" as it stands on a paper; whoever typed a capital letter knows how it is written. */
	private static function cased( string $s ): string {
		$s = (string) preg_replace_callback( '/(?<=\s)(?:[ns][ew]?|[ew])(?=\.?\z)/iu', static function ( array $m ): string { return strtoupper( $m[0] ); }, (string) preg_replace( '/\s+/u', ' ', $s ) );   // "118 2nd ave ne"
		if ( 1 === preg_match( '/\A[^\p{Lu}]*(?: [NSEW]{1,2})?\.?\z/u', $s ) ) {
			return (string) preg_replace_callback( '/(?<![\pL\d\'])\pL/u', static function ( array $m ): string { return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $m[0], 'UTF-8' ) : strtoupper( $m[0] ); }, $s );
		}
		return 1 === preg_match( '/\p{Lu}/u', $s ) ? $s : (string) preg_replace_callback( '/(?<![\pL\d\'])\pL/u', static function ( array $m ): string { return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $m[0], 'UTF-8' ) : strtoupper( $m[0] ); }, $s );
	}
}
