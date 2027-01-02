<?php
/**
 * ZEST_Typed_Whose - whose it is, where somebody begins with them and the address stands right behind:
 *
 *   Nguyen 14 Elm St Fargo fix the sink 90               also a name that no list has
 *   Bob & Sue Miller 14 Elm St Fargo lawn mowing 45      two people
 *   Oak Street Cafe, 14 Elm St, Fargo, fix the door 120  a firm
 *   tree trimming 14 Elm St Fargo 250                    nobody: this is the work
 *
 * The place in the line says it, more than any list of names can: where the work stands behind the address, what stands before it is
 * whose it is. Where nothing but a price is behind it, the work stands in front. For whoever works alone. The words are English. PURE.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Typed_Whose {

	/** What a firm or a place is called ends with. */
	const FIRM = '/\A(?:caf(?:e|\x{E9})|coffee|bakery|deli|diner|restaurant|grill|pizza|pizzeria|pub|tavern|brewery|motel|hotel|inn|lodge|resort|church|chapel|temple|mosque|synagogue|school|academy|college|daycare|preschool|library|museum|clinic|dental|dentist|medical|pharmacy|hospital|veterinary|salon|spa|barbershop|gym|fitness|yoga|studio|gallery|theat(?:er|re)|store|market|grocery|mall|bank|insurance|realty|properties|rentals|apartments?|condos|condominiums|townhomes|hoa|management|llc|inc|ltd|corp|corporation|company|group|partners|associates|motors|farms?|ranch|nursery|florist|jewelers|foundation|club|family|residence|household)\.?\z/iu';

	/** Somebody writes a sentence, or says where it is: nobody is called so. */
	const SAYS = '/\A(?:hi|hello|hey|dear|good|yes|no|ok|okay|so|just|also|we|i|it|is|are|was|were|am|be|been|has|have|had|would|could|can|should|need|needs|want|wants|please|my|our|your|his|her|their|this|that|these|those|here|there|where|when|what|who|how|why|from|to|at|in|on|by|for|of|with|without|near|behind|next|or|but|not|new|old|same|another|come|came|coming|go|going|gone|meet|met|see|saw|call|called|text|email|live|lives|living|located|house|home|address|location|job|estimate|quote|bid|price|invoice|customer|client|name|phone|number|today|tomorrow|tonight|asap|re|fwd|then|plus|all|every|each|total|cost|about|around)\z/iu';

	/** Stands before whom it is for, and is no name: "new estimate for ...". */
	const ASKS = '/\A(?:(?:please\s+)?(?:(?:make|write|create|start|do)\s+(?:me\s+)?)?(?:(?:an?|the|new|another|next)\s+)*(?:estimate|quote|bid|price|invoice|job|customer|client|name)(?:\s*:|\s+is)?(?:\s+for)?|for)(?:\s+|\z)/iu';

	/** What a surname and this together are: a firm ("Miller Plumbing"). */
	const TRADE = '/\A(?:plumbing|roofing|electric|electrical|construction|landscaping|painting|flooring|heating|cooling|hvac|builders|homes|remodeling|contracting|excavating|drywall|concrete|tile|glass|auto|automotive|towing|trucking|catering|photography|designs?|services|solutions|enterprises|industries|brothers|bros|sons)\.?\z/iu';

	/** People without a name of their own on the paper. */
	const KIN = 'mom|mum|mama|dad|papa|grandma|grandpa|granny|aunt|uncle|neighbou?r|landlord|landlady';

	/** Work that is called by a noun, at the end of what it is: "tree trimming", "spring cleanup", "piano lesson". */
	const NOUNS = '/(?<![\pL\d])(?:clean[\s-]?ups?|clean[\s-]?outs?|remodel(?:ing)?|renovations?|makeover|tune[\s-]?ups?|check[\s-]?ups?|inspections?|maintenance|restoration|refinishing|resurfacing|landscaping|lawn\s?care|mowing|trimming|pruning|washing|welding|sealing|staining|sanding|caulking|grouting|insulation|demolition|excavation|grading|paving|towing|detailing|sewing|alterations?|sitting|walking|grooming|catering|tutoring|lessons?|training|consult(?:ing|ation)s?|photography|editing|set[\s-]?up|haircuts?|massages?|facials?|manicures?|pedicures?|installations?|replacements?|disposal|treatments?|spraying|backsplash)\.?\s*\z/iu';

	/** A few words and nothing else, up to an "at". */
	const A_FEW = '/\A\s*((?:\pL[\pL\'\x{2019}.\-]*|&)(?:[ \t]+(?:\pL[\pL\'\x{2019}.\-]*|&)){0,8}?)[ \t]*[,:]?(?:\s+at)?\s*\z/iu';

	/** The words that begin the text and stand right before this street; or ''. */
	public static function front( string $text, string $street ): string {
		$at = '' === $street ? false : stripos( $text, (string) strtok( $street, ',' ) );
		return false !== $at && 1 === preg_match( self::A_FEW, substr( $text, 0, $at ), $m ) ? $m[1] : '';
	}

	/**
	 * "... 180 each, Kowalczyk 451 County Road": from the last comma or price on there is nothing but whose it is, and then the street.
	 *
	 * @return string[]|null the name, and the words without it
	 */
	public static function before_its_street( string $text ): ?array {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || 1 !== preg_match( '/(?<front>.*(?:[,;]|[\r\n]|\d|%|\b(?:each|ea|apiece|for)))[ \t]*(?:for[ \t]+)?(?<who>(?:\pL[\pL\'\x{2019}.\-]*|&)(?:[ \t]+(?:\pL[\pL\'\x{2019}.\-]*|&)){0,5}?)[ \t]*,?[ \t]+(?:at[ \t]+)?(?=\d{1,6}[ \t]+(?:(?!(?:' . ZEST_Typed_Address::NOT_IN . ')[ \t])[\pL\d]+\.?[ \t]+){1,3}?(?:' . ZEST_Typed_Address::SURE . ')\b)/isu', $text, $m ) ) {
			return null;
		}
		$who = trim( $m['who'] );
		if ( 1 !== preg_match( '/\d/', $m['front'] ) || 1 === preg_match( '/\A(?:each|ea|apiece|total|plus|tax|off|down|for)\b/iu', $who ) || ! self::is_somebody( $who, true ) ) {
			return null;
		}
		return array( $who, (string) preg_replace( '/(?:\s+for)?[\s,;]*\z/iu', ' ', $m['front'] ) . ltrim( substr( $text, strlen( $m[0] ) + (int) strpos( $text, $m[0] ) ), ", \t" ) );
	}

	/**
	 * "... 55 each Pat Example, 701 555 0134": from the last comma or price on there is nothing but whose it is, and then the number.
	 *
	 * @return string[]|null the name, and the words without it
	 */
	public static function before_their_number( string $text ): ?array {
		$said = '(?:\d|%|\b(?:each|ea\.?|apiece|piece|total|off|down|now|front|deposit|tax|flat|cash|even|complete|installed|delivered|assembled|included|parts|labou?r|materials?|for))';
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || 1 !== preg_match( '/\A(?<front>.*(?:[,;\r\n]|' . $said . '))[ \t]*(?:for[ \t]+)?(?<who>(?:\pL[\pL\'\x{2019}.\-]*|&)(?:[ \t]+(?:\pL[\pL\'\x{2019}.\-]*|&)){0,5}?)(?:[ \t]*[,:]\s*|\s+)(?=(?:' . ZEST_Typed_Estimate::PHONE . '|' . ZEST_Typed_Estimate::MAIL . ')(?!\d))/isu', $text, $m ) ) {
			return null;
		}
		$who = trim( $m['who'] );
		if ( 1 !== preg_match( '/\pL.*\d|\d.*\pL/su', $m['front'] ) || 1 === preg_match( '/\A(?:each|ea|apiece|total|plus|tax|off|down|now|flat|cash|even|complete|installed|delivered|assembled|included|for|e-?mail|phone|cell|mobile|number)\b/iu', $who ) || ! self::is_somebody( $who, true ) ) {
			return null;
		}
		return array( $who, (string) preg_replace( '/(?:\s+for)?[ \t,;]*\z/iu', '', $m['front'] ) . ', ' . ltrim( substr( $text, strlen( $m[0] ) ) ) );
	}

	/** "Riley Reed ", "Oak Street Cafe at ": nothing but whose it is, right before an address. */
	public static function somebody_in_front( string $before ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && 1 === preg_match( self::A_FEW, $before, $m ) && '' !== trim( (string) preg_replace( self::ASKS, '', $m[1] ) ) && self::is_somebody( trim( (string) preg_replace( self::ASKS, '', $m[1] ), " \t,.:" ), true );
	}

	/** "90 for Berat Demir", "355 for First Baptist Church": behind "for" two words that nobody has as a thing are somebody, and so is a firm. */
	public static function is_meant( string $words, bool $for ): bool {
		$w    = (array) preg_split( '/\s+/u', trim( $words ) );
		$tall = $for && ! array_filter( $w, static function ( string $x ): bool { return 1 !== preg_match( '/\A(?:\p{Lu}[\pL\'\x{2019}.\-]*|&|and)\z/u', $x ); } );
		if ( $tall && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $w[0] ) && ( count( $w ) > 1 || ! self::is_word( $w[0] ) ) && self::is_somebody( trim( $words ), true ) ) {
			return true;   // "for Adeyemi", "for Will Cook"
		}
		if ( self::surely( trim( $words ) ) ) {
			return true;   // "for mrs adeyemi", "for miller plumbing", "mom"
		}
		return self::a_family( $words ) || ( count( $w ) > 1 && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && ! array_filter( $w, array( __CLASS__, 'is_said' ) ) && 1 !== preg_match( self::NOUNS, $words ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $w[0] )
			&& ( 1 === preg_match( self::FIRM, (string) end( $w ) ) || 1 === preg_match( '/\A\pL+ (?:&|and) \pL+(?: \pL+)?\z/iu', $words ) && self::is_somebody( $words, true ) || ! array_filter( $w, array( __CLASS__, 'is_word' ) ) ) )
			|| ( $for && 1 === count( $w ) && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && ! self::is_said( $w[0] ) && ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( $w[0] ) ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $w[0] ) );
	}

	public static function stands_alone( string $before ): bool { return 1 === preg_match( self::A_FEW, $before ); }

	/**
	 * Is that whose it is?
	 *
	 * @param string $front What front() gave.
	 * @param string $text  The text, once the address was taken out of it.
	 * @return string[]|null the name ('' where "new estimate" is all that stood there), and the words without it
	 */
	public static function apart( string $front, string $text ): ?array {
		if ( '' === $front || 0 !== strpos( $text, $front ) || ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return null;
		}
		$rest  = (string) preg_replace( '/\A[\s,;:.\-\x{2013}]+/u', '', substr( $text, strlen( $front ) ) );
		$work  = (string) preg_replace( '/\A(?:(?:' . ZEST_Typed_Estimate::MAIL . '|' . ZEST_Typed_Estimate::PHONE . ')[\s,;:.]*)+/iu', '', $rest );
		$does  = 1 === preg_match( ZEST_Any_Words::DOES, $work );
		$thing = $does ? self::to_something( $work ) : self::begins_work( $work );
		if ( ! $does && ! $thing && 1 !== preg_match( '/\A(?:\p{Sc}?\s*\d[\d.,]*)?\z/u', $work ) ) {
			return null;
		}
		$who = trim( (string) preg_replace( self::ASKS, '', $front ), " \t,.:" );
		if ( '' === $who ) {
			return array( '', $rest );
		}
		return self::is_somebody( $who, $thing ) ? array( $who, $rest ) : null;
	}

	/**
	 * "Pat Example fix the gate 200", "Nguyen fix the sink 90": nobody said where it is, so more has to say that somebody is meant: a first
	 * name or a surname, each word with its capital letter, and what is done behind them without one. One word alone is a surname that is
	 * nothing else.
	 *
	 * @param string[] $who
	 */
	public static function begins( array $who, string $rest ): bool {
		if ( array_filter( $who, static function ( string $x ): bool { return 1 !== preg_match( '/\A\pL[\pL\'\x{2019}.\-]*\z/u', $x ); } ) || 1 !== preg_match( '/\A\p{Ll}/u', $rest ) || ! self::to_something( $rest ) || ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return false;
		}
		$k = ZDZ_Private::norm( (string) reset( $who ) );
		if ( 1 === count( $who ) ) {
			return ( ZDZ_Plain_Words::only_a_surname( $k ) && ! self::is_said( $who[0] ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $who[0] ) )
				|| ( 1 === preg_match( '/\A\p{Lu}\p{Ll}/u', $who[0] ) && 1 === preg_match( '/\A\S+\s+(?:the|an?|my|their|his|her|our)\s/iu', $rest ) && self::no_list_has( $who[0] ) );   // "Adeyemi trim the hedge 90", and no "Backsplash tile install 300"
		}
		$small = array_filter( $who, static function ( string $x ): bool { return 1 !== preg_match( '/\A\p{Lu}\p{Ll}/u', $x ); } );
		$words = array_filter( $who, array( __CLASS__, 'is_word' ) );
		return ! $small && ( ! $words || ZDZ_Plain_Words::is_a_first_name( $k ) ) && self::is_somebody( implode( ' ', $who ), true );
	}

	/** "..., riley reed", "adeyemi, ...", "..., first baptist church": by itself between two commas, and by the lists surely somebody. */
	public static function surely( string $words ): bool {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || 1 !== preg_match( self::A_FEW, $words, $m ) ) {
			return false;
		}
		$w    = (array) preg_split( '/\s+/u', $m[1] );
		$is   = static function ( string $x ): bool { return ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( $x ) ); };
		$last = (string) end( $w );
		if ( 1 === count( $w ) ) {
			return 1 === preg_match( '/\A(?:' . self::KIN . ')\z/iu', $w[0] ) || ZEST_Any_Words::somebody( $w, false ) || ( $is( $w[0] ) && ! self::is_said( $w[0] ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $w[0] ) );
		}
		return self::is_somebody( $m[1], true ) && ( ZEST_Any_Words::somebody( $w, 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\z/iu', $w[0] ) ) || self::a_family( $m[1] ) || 1 === preg_match( self::FIRM, $last ) || 1 === preg_match( self::TRADE, $last ) || 1 === preg_match( '/\s(?:&|and)\s/iu', $m[1] )
			|| 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr|' . self::KIN . ')\.?\z/iu', $w[0] ) || ( $is( $last ) && ! self::is_word( $w[0] ) ) );
	}

	/**
	 * "Will Cook: 9 windows 25 each", "Oak Street Cafe - sink repair 90": whoever stands in front of a colon or a dash, and "Kitchen: paint it 300"
	 * is nobody.
	 *
	 * @return string[]|null
	 */
	public static function set_apart( string $text ): ?array {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) || 1 !== preg_match( '/\A\s*((?:\pL[\pL\'\x{2019}.\-]*|&)(?:[ \t]+(?:\pL[\pL\'\x{2019}.\-]*|&)){0,5}?)(?:[ \t]*:|[ \t]+[\-\x{2013}\x{2014}]+)[ \t]*(?=\S)/u', $text, $m ) ) {
			return null;
		}
		$who = trim( (string) preg_replace( self::ASKS, '', $m[1] ) );
		return '' !== $who && 1 === preg_match( '/\pL/u', substr( $text, strlen( $m[0] ) ) ) && self::is_somebody( $who, true ) && ( count( (array) preg_split( '/\s+/u', $who ) ) > 1 || self::surely( $who ) || self::no_list_has( $who ) ) ? array( $who, substr( $text, strlen( $m[0] ) ) ) : null;
	}

	/** First names that no list has as a thing, and that are one where a thing follows: "Aspen tree removal", "Tiffany lamp 90". */
	const ALSO_THINGS = '/\A(?:aspen|juniper|magnolia|jasmine|acacia|linden|dahlia|azalea|camellia|wisteria|zinnia|tiffany|chelsea|sierra|sienna|paris|savannah|victoria|dixie|jasper|monterey|windsor|bristol)\z/iu';

	/**
	 * "Mrs. Adeyemi 3 outlets 40 each", "Oak Street Cafe sink repair 90", "Bob & Sue gate repair 90", "Uncle Bob fix the gate 90": whose it is
	 * stands right before the work, and the way it is written says so.
	 *
	 * @param bool $any Whatever stands there is what it is about ("Nguyen sink drips"), for a visit that is booked.
	 * @return string[]|null
	 */
	public static function right_before( string $p, bool $any = false ): ?array {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return null;
		}
		$w = (array) preg_split( '/\s+/u', trim( $p ) );
		for ( $i = min( 6, count( $w ) - 1 ); $i > 0; $i-- ) {
			$who  = array_slice( $w, 0, $i );
			$rest = implode( ' ', array_slice( $w, $i ) );
			if ( 1 === preg_match( '/\A\p{Ll}/u', $w[0] . $w[ $i ] ) && 1 === preg_match( '/\A\p{Ll}+\z/u', $w[ $i ] ) && ! ZEST_Any_Words::is_work( $w[ $i ] ) && ZDZ_Plain_Words::is_a_name( ZDZ_Private::norm( $w[ $i ] ) ) ) {
				continue;   // "mary ann brown kitchen remodel": nobody knows whether the kitchen is brown
			}
			$work = (string) preg_replace( '/[\s\p{Sc}]*\d.*\z/su', '', $rest );
			$does = 1 === preg_match( ZEST_Any_Words::DOES, $rest ) && self::to_something( $rest );
			$many = 1 === preg_match( '/\A\d{1,2}\s+\p{Ll}{2}|\A(?:\p{Ll}[\pL\'\x{2019}\-]*\s+){1,3}(?:[2-9]|[1-9]\d)\s*(?:at|@|x)\s/u', $rest );   // "3 outlets 40 each", "outlets 3 at 40"
			if ( ( $does || $many || ( $any && 1 === preg_match( '/\A\p{Ll}[\pL\'\x{2019}]+(?:\s|\z)/u', $rest ) && 1 !== preg_match( '/\A(?:and|or|of|from|at|in|on|by|for|with|jr|sr)\b/iu', $rest ) ) || ( 1 === preg_match( '/\A(?:\p{Ll}{2}|TV|HVAC|LED|PVC|USB)/u', $work ) && ZEST_Any_Words::is_work( $work ) ) ) && self::is_called( $who, $does, $many ) ) {
				return array( implode( ' ', $who ), $rest );
			}
		}
		return null;
	}

	/** Does the way it is written say that these words are somebody? @param string[] $w */
	private static function is_called( array $w, bool $does, bool $many ): bool {
		$n     = count( $w );
		if ( array_filter( $w, static function ( string $x ): bool { return 1 !== preg_match( '/\A(?:\pL[\pL\'\x{2019}\-]*\.?|&)\z/u', $x ) || 1 === preg_match( '/\A(?:TV|HVAC|LED|PVC|USB)s?\z/u', $x ); } ) ) {
			return false;
		}
		$big = count( preg_grep( '/\A\p{Lu}/u', $w ) );
		if ( ( $big > 1 || ( 1 === $big && 1 === preg_match( '/\A\p{Ll}/u', $w[0] ) ) ) && $big < count( preg_grep( '/\A(?!(?:&|and|family|residence|household)\z)/iu', $w ) ) && 1 !== preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\z/iu', $w[0] . ( 2 === $n ? '' : '-' ) ) ) {
			return false;   // "Mark Wood sink" is two words of a name, and one of the work; "Riley reed" is how a phone writes it
		}
		$all   = implode( ' ', $w );
		$tall  = ! array_filter( 1 === preg_match( '/\A(?:family|residence|household)\z/iu', $w[ $n - 1 ] ) ? array_slice( $w, 0, -1 ) : $w, static function ( string $x ): bool { return 1 !== preg_match( '/\A(?:\p{Lu}[\pL\'\x{2019}.\-]*|&|and)\z/u', $x ); } );
		$first = ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $w[0] ) );
		$last  = ZDZ_Private::norm( $w[ $n - 1 ] );
		if ( 1 === $n ) {
			return 1 === preg_match( '/\A(?:' . self::KIN . ')\z/iu', $w[0] ) ? $does || $many || $tall
				: $tall && 1 !== preg_match( self::ALSO_THINGS, $w[0] ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $w[0] ) && ( ZEST_Any_Words::somebody( $w, false ) || ( ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( $w[0] ) ) && ! self::is_said( $w[0] ) ) );
		}
		if ( 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\z/iu', $w[0] ) ) {
			return $n < 4 && ( 2 === $n || 1 === preg_match( '/\A\p{Lu}/u', $w[2] ) || ! self::is_word( $w[2] ) ) && ! array_filter( array_slice( $w, 1 ), static function ( string $x ): bool { return self::is_said( $x ) || ( self::is_word( $x ) && 1 !== preg_match( '/\A\p{Lu}/u', $x ) && ! ZDZ_Plain_Words::is_a_name( ZDZ_Private::norm( $x ) ) ); } );
		}
		if ( 1 === preg_match( '/\A(?:' . self::KIN . ')\z/iu', $w[0] ) ) {
			return 2 === $n && ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $w[1] ) );
		}
		if ( self::a_family( $all ) ) {
			return true;
		}
		$color = 1 === preg_match( '/\A(?:wood|green|brown|black|white|gr[ae]y|blue|red|gold|silver|stone|glass|brick|steel|field|hill|park|lake|garden|house)\z/iu', $w[ $n - 1 ] );
		if ( $first && $n < 4 && 1 !== preg_match( '/\A(?:&|and)\z/iu', $w[1] ) && ( ZDZ_Plain_Words::only_a_surname( $last ) || ( ! $color && ZEST_Any_Words::somebody( $w, false ) ) ) && ! array_filter( $w, array( __CLASS__, 'is_said' ) ) ) {
			return true;   // "mike alvarez 9 outlets 190 each"
		}
		$two = 1 === preg_match( '/\A(?:&|and)\z/iu', $w[1] );
		if ( $tall && ! $two && $n < 4 && ( $first || ! self::is_word( $w[0] ) ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $w[0] ) && ! ( self::is_word( $w[1] ) && ( 1 === preg_match( ZEST_Any_Words::THINGS, $w[0] ) || 1 === preg_match( self::ALSO_THINGS, $w[0] ) ) ) && self::is_somebody( $all, true ) ) {
			return true;   // "Berat Demir kitchen remodel 110", and no "Rose Bush trimming"
		}
		return $tall && self::is_somebody( $all, true ) && ( 1 === preg_match( self::FIRM, $w[ $n - 1 ] ) || 1 === preg_match( self::TRADE, $w[ $n - 1 ] ) || ( $two && $n > 2 && $n < 5 && $first && ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $w[2] ) ) ) );
	}

	/** "the Millers" */
	public static function a_family( string $words ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && 1 === preg_match( '/\Athe\s+(\pL+)s\z/iu', $words, $m ) && ( ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( $m[1] ) ) || ( 1 === preg_match( '/\A\p{Lu}/u', $m[1] ) && ( self::is_named( $m[1] ) || self::is_named( $m[1] . 's' ) ) ) );
	}

	/** "fix the sink 90", and not "trim 90 each": there, what is trimmed stood somewhere else. */
	private static function to_something( string $rest ): bool {
		return 1 === preg_match( '/\A\S+[ \t]+(?:(?:the|a|an|my|our|your|their|his|her|all|up|out|down|off|away|back|again|in|on|\d+)[ \t]+)*(?!(?:each|ea|apiece|total|plus|and|for|per|today|tomorrow|weekly|monthly|every|now)\b)\pL{2,}/iu', $rest );
	}

	/** "sink repair 90", "3 outlets 40 each", "lawn mowing 45": a thing everybody knows, and a price behind it. */
	private static function begins_work( string $rest ): bool {
		return 1 === preg_match( '/\A(?:\d{1,3}[ \t]+)?(?!(?:and|or|plus|with|without|for|at|in|on|by|to|of|from|is|was|are)\b)(\pL[\pL\'\x{2019}\-]+)(?=[^\r\n]*\d)/iu', $rest, $m ) && self::is_word( $m[1] );
	}

	/** Whom the words before an address name. $thing: the work behind it says what it is about. */
	private static function is_somebody( string $who, bool $thing ): bool {
		$w = (array) preg_split( '/\s+/u', $who );
		if ( count( $w ) > 1 && 1 === preg_match( '/\A(?:mr|mrs|ms|miss|dr|prof|rev|pastor|father|' . self::KIN . ')\.?\z/iu', $w[0] ) ) {
			array_shift( $w );
			return count( $w ) < 4 && ! array_filter( $w, static function ( string $x ): bool { return self::is_said( $x ); } );
		}
		if ( 1 === count( $w ) && 1 === preg_match( '/\A(?:' . self::KIN . ')\z/iu', $w[0] ) ) {
			return $thing;
		}
		if ( self::a_family( $who ) ) {
			return true;
		}
		$last = (string) end( $w );
		if ( count( $w ) > 1 && count( $w ) < 7 && 1 === preg_match( self::FIRM, $last ) ) {
			return ! array_filter( $w, static function ( string $x ): bool { return 'the' !== strtolower( $x ) && self::is_said( $x ); } ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $w[0] );
		}
		if ( count( $w ) > 6 || 1 === preg_match( ZEST_Any_Words::NO_NAME, $w[0] ) || ! self::is_named( $w[0] ) ) {
			return false;
		}
		if ( ( $thing && ZEST_Any_Words::somebody( $w, false ) ) || ( 2 === count( $w ) && 1 === preg_match( self::TRADE, $last ) && ZDZ_Plain_Words::only_a_surname( ZDZ_Private::norm( $w[0] ) ) ) ) {
			return true;
		}
		foreach ( $w as $i => $x ) {
			if ( 0 === $i || '&' === $x || 1 === preg_match( '/\Aand\z/iu', $x ) ) {
				continue;
			}
			$big = 1 === preg_match( '/\A\p{Lu}/u', $x );
			if ( ( self::is_said( $x ) && ! $big ) || ( ! $big && ! self::is_named( $x ) ) ) {   // "Will Cook" is called so, and "Will cook" says what comes
				return false;
			}
		}
		if ( 1 === preg_match( self::NOUNS, $who ) ) {
			return false;
		}
		$sure = ! self::is_word( $w[0] ) && 1 !== preg_match( ZEST_Any_Words::THINGS, $w[0] );
		return $thing || $sure;   // "ivy 14 Elm St trim back 80"
	}

	/** A word of a sentence, or something to do. */
	private static function is_said( string $x ): bool {
		return 1 === preg_match( self::SAYS, $x ) || 1 === preg_match( ZEST_Any_Words::DOES, $x );
	}

	/** Somebody may be called so: a first name, a surname, or a word that no list has as a thing. */
	private static function is_named( string $x ): bool {
		$k = ZDZ_Private::norm( $x );
		return ( ZDZ_Plain_Words::is_a_first_name( $k ) || ZDZ_Plain_Words::only_a_surname( $k ) || ! ZDZ_Plain_Words::is_listed( $k ) ) && ( 1 === preg_match( '/\Awill\z/iu', $x ) || ! self::is_said( $x ) );
	}

	/** "fix gate 200 Baker": a capital letter behind the price is somebody, and in "Paint Hall 300 White" it says nothing. */
	public static function capital_says( string $words, string $before ): bool {
		if ( ! class_exists( 'ZDZ_Plain_Words' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return true;
		}
		$w = (array) preg_split( '/\s+/u', trim( $words ) );
		return self::is_somebody( trim( $words ), true ) || ( 1 !== preg_match( '/\s\p{Lu}\p{Ll}/u', $before ) && ! array_filter( $w, array( __CLASS__, 'is_said' ) ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $w[0] ) && ZDZ_Plain_Words::is_a_name( ZDZ_Private::norm( (string) end( $w ) ) ) );
	}

	/** What a thing ends with that somebody may be called as well: "shower head", "curtain rod". Behind a first name it is a surname ("Casey Hood"). */
	const THINGS = '/(?:\A|\s)(?:mounts?|patch(?:es)?|rods?|planks?|heads?|hoods?|vents?|ponds?|trims?|caps?|bars?|rails?|posts?|seats?|boards?|baseboards?|bannisters?|banisters?|spigots?|spouts?|pavers?|headshots?|flappers?|locksets?|plexiglass|dressers?|benches|bench|racks?|hooks?|bins?|beds?|rush|misc)\z|\s(?:wash|hang|walk|clean|cut|haul|tow|polish|buff|wax|tune|demo|rental|pick\s?up|drop\s?off|set\s?up|tear\s?down)\z/iu';

	/** "latch", "back door": each word is one everybody knows, and nobody is called so. "TV mount" is a thing as well. */
	public static function just_a_thing( string $words ): bool {
		$first = (string) strtok( trim( $words ), " \t" );
		if ( 1 === preg_match( self::THINGS, trim( $words ) ) && 1 !== preg_match( '/\A(?:mr|mrs|ms|miss|dr)\.?\z/iu', $first ) ) {
			$named = $first !== trim( $words ) && class_exists( 'ZDZ_Plain_Words' ) && ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $first ) );
			if ( ! $named || ( self::is_word( $first ) && 1 !== preg_match( '/\A\p{Lu}\S*\s+\p{Lu}/u', trim( $words ) ) ) ) {   // "van wash", and "Grant Hood"
				return true;
			}
		}
		return ! array_filter( (array) preg_split( '/\s+/u', trim( $words ) ), static function ( string $x ): bool { return ! self::is_word( $x ) || ZDZ_Plain_Words::is_a_first_name( ZDZ_Private::norm( $x ) ) || ZDZ_Plain_Words::is_a_name( ZDZ_Private::norm( $x ) ) || 1 === preg_match( '/\A(?:' . self::KIN . ')\z/iu', $x ); } );
	}

	/**
	 * "delivery 30" and "miles", "trim 20" and "hedges", "4" and "faucets": does the number in front say how many of them there are? A
	 * price has its sign, or cents, or stands behind the whole of the work: "fix fence 90 brooks" is for somebody.
	 */
	public static function counts( string $before, string $word ): bool {
		if ( 1 !== preg_match( '/(?:\A|[,;\r\n+&]|(?<!\pL)(?:and|plus)(?=\s))([^,;\r\n+&]*?)(?<![\d.,\p{Sc}\pL])\d{1,3}[ \t]*\z/iu', $before, $m ) || 1 !== preg_match( '/\A\p{Ll}+\z/u', $word ) || 1 === preg_match( '/\A(?:mrs?|ms|miss|dr)\z/u', $word ) ) {
			return false;
		}
		if ( 1 === preg_match( '/\A' . ZEST_Typed_Sums::unit() . '\z/iu', $word ) ) {
			return true;
		}
		$w = (array) preg_split( '/\s+/u', trim( $m[1] ), -1, PREG_SPLIT_NO_EMPTY );
		return 's' === substr( $word, -1 ) && ( self::is_word( substr( $word, 0, -1 ) ) || self::is_word( (string) preg_replace( '/es\z/', '', $word ) ) )
			&& ( ! $w || ( 1 === count( $w ) && 1 === preg_match( ZEST_Any_Words::DOES, $w[0] ) ) );
	}

	/** "gate will not close", "sink drips": words that say something, in small letters, where a name or a town would stand alone. */
	public static function says_something( string $words ): bool {
		$w = (array) preg_split( '/\s+/u', trim( $words ) );
		return 1 !== preg_match( '/\p{Lu}/u', $words ) && ( count( $w ) > 3 || array_filter( $w, array( __CLASS__, 'is_said' ) ) || ( self::is_word( $w[0] ) && ! ZDZ_Plain_Words::is_a_name( ZDZ_Private::norm( $w[0] ) ) ) );
	}

	/** One word, and neither a thing, nor something to do, nor who makes it. */
	public static function no_list_has( string $x ): bool {
		return 1 === preg_match( '/\A(?!uh\z|(?:backsplash|gazebo|wainscot|shiplap|spigot|hosebib|dehumidifier|banister|koi)\pL*\z)\pL[\pL\'\x{2019}\-]+(?<![\'\x{2019}][sdmt])(?<![\'\x{2019}](?:ll|re|ve))\z/iu', $x ) && class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && ! self::is_word( $x ) && ! self::is_said( $x ) && 1 !== preg_match( '/\A(?:' . ZEST_Typed_Address::MAKES . ')\z/iu', $x ) && 1 !== preg_match( ZEST_Any_Words::NO_NAME, $x );
	}

	/** A word everybody knows. */
	public static function is_word( string $x ): bool {
		return class_exists( 'ZDZ_Plain_Words' ) && class_exists( 'ZDZ_Private' ) && ZDZ_Plain_Words::is_listed( ZDZ_Private::norm( $x ) );
	}
}
