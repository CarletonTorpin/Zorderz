<?php
/**
 * ZANA_Price_Route — a short price question answered by code from the published Price Book: "desk lamp price for 3".
 *
 * The model is never asked, and nothing here holds a price: the item, its price and the notes come from
 * ZDZ_Price_Book::match_line(), the same rule an estimate line is priced by, so the chat and an estimate can never say
 * two prices for one thing. The answer is the price and the multiplication, in the business's money.
 *
 * WHAT IT TAKES (detect()): at most MAX_CHARS characters that ask a price ("price", "cost", "how much", "quote", "rate" …)
 * or give a count, name exactly ONE family of the book, hold at most one count and one size, and whose every other word is a
 * filler word or a word that family's lines are written with (ZDZ_Price_Book::vocabulary()). Anything else (two products, a
 * customer, a date, an invoice number, "what does it cost us", a word nobody knows) is left to the model. Never a
 * near match, never a default product, never a count nobody gave.
 *
 *   - a count is "for 3", "3 desk lamps", "x3", "3x" or a number word, 1 to MAX_COUNT; any other number is a size or a part of
 *     a name, and a question with one left over is the model's;
 *   - a size is W x H as an estimate line writes it; a single measurement is not read;
 *   - no size, and the price depends on one: the standard size the book itself assumes when it has one, else the range over
 *     the book's sizes, said as such;
 *   - a line the book will not price (service work, two styles named, no list price, a size nothing covers) is the model's.
 *
 * WHAT IT SAYS (answer()): the item, the size asked, the price; for a count the total and the math. A price that is not for
 * one piece (by the foot, a minimum, "and up", an add-on) is shown as such and never multiplied. What an estimate line would
 * carry follows: what the book assumed, and the item's own warning. How a price was arrived at (its basis) is never shown.
 * "and for 5?" right after such an answer is the same item with a new count (follow_up()).
 *
 * WHO: ZANA_Prompt_Builder::may_see_prices() decides, as for the price book in the chat's instructions; for someone who may
 * not, one sentence and no figure. The shared device's ask bar answers price questions only when an administrator switched
 * that on (option `zana_price_shared_device`, Zorderz → Chat; Core: off), and nothing else there; its chat, where the
 * business lets it ask (ZANA_Shared_Device), answers them too (for_shared_chat()).
 *
 * Another language, or a trade's own phrasing: filter `zana_price_words` ( { ask: [], filler: [] } ).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Price_Route {

	const MAX_CHARS  = 160;
	const MAX_COUNT  = 200;                          // a larger number is a year, a document or an amount
	const SHARED_OPT = 'zana_price_shared_device';   // '1': the shared device's ask bar answers price questions

	/** Words that make it a price question. */
	const ASK = array( 'price', 'prices', 'pricing', 'priced', 'cost', 'costs', 'charge', 'charges', 'quote', 'rate', 'rates' );

	/** Words a price question may hold besides the item, its choices, the count and the ask words. */
	const FILLER = array( 'what', 'whats', 'how', 'much', 'is', 'are', 'the', 'a', 'an', 'for', 'of', 'our', 'we', 'do', 'does', 'us',
		'per', 'each', 'it', 'its', 'me', 'give', 'tell', 'show', 'please', 'pls', 'would', 'be', 'you', 'can', 'could', 'i', 'to', 'on',
		'list', 'current', 'currently', 'ea', 'hey', 'ok', 'okay', 'quick' );

	const NUMBER_WORDS = array( 'one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
		'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
		'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'dozen' => 12 );

	/** Units a count multiplies. A price by anything else (a foot, an hour, a pair) is shown as it is. */
	const EACH = array( '', 'each', 'ea', 'unit', 'units', 'piece', 'pieces', 'pc', 'pcs', 'item', 'items' );

	/** Words of a price's basis or label that make it something other than the price of one. */
	const STATED = array(
		'up'  => '/\b(?:and\s+up|or\s+more|starting\s+(?:at|from))\b/i',
		'min' => '/\bminimum\b/i',
		'add' => '/\b(?:add-?on|adder|surcharge|upcharge)\b/i',
	);

	/** One side of a size: 20, 20.5", 3'4", 500 mm, with or without W / H after it. */
	const SIDE = '(?:\d{1,2}\s*\'\s*(?:\d{1,2}(?:\.\d+)?\s*"?)?|\d+(?:\.\d+)?\s*(?:"|mm\b|cm\b|in\b\.?|inch(?:es)?\b|ft\b\.?|feet\b|foot\b)?)\s*(?:(?:wide|high|tall|w|h)\b\.?)?';

	/** Tests say who may see prices: callable( int $uid ) => bool. */
	public static $may = null;

	public static function boot(): void {
		add_filter( 'zdz_ask_quick_words', array( __CLASS__, 'quick_words' ) );
	}

	/** The answer when this message is a price question the book answers, else null. $history: the chat's earlier turns. */
	public static function route( int $uid, string $message, array $history = array() ): ?string {
		$p = self::detect( $message );
		if ( null === $p && $history ) {
			$p = self::follow_up( $message, $history );
		}
		return null === $p ? null : self::answer( $p, $uid );
	}

	/* ─────────────────────────── the book ─────────────────────────── */

	/** The published book, or null (no book, or it cannot be read: the model answers). */
	private static function book(): ?array {
		if ( ! class_exists( 'ZDZ_Price_Book' ) || ! is_callable( array( 'ZDZ_Price_Book', 'vocabulary' ) ) ) {
			return null;
		}
		try {
			$b = ZDZ_Price_Book::published();
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $b ) && ! empty( $b['families'] ) ? $b : null;
	}

	/** @return array{ask:string[],filler:string[]} */
	private static function words_of_a_question(): array {
		$w = array( 'ask' => self::ASK, 'filler' => self::FILLER );
		if ( function_exists( 'apply_filters' ) ) {
			$f = apply_filters( 'zana_price_words', $w );
			foreach ( array( 'ask', 'filler' ) as $k ) {
				if ( is_array( $f ) && is_array( $f[ $k ] ?? null ) ) {
					$w[ $k ] = array_map( 'mb_strtolower', array_filter( $f[ $k ], 'is_string' ) );
				}
			}
		}
		return $w;
	}

	/**
	 * The words that make the ask bar ask here while someone types: the price words and the book's own names, only when
	 * there is a book.
	 */
	public static function quick_words( $words ) {
		$words = is_array( $words ) ? $words : array();
		$book  = self::book();
		if ( null === $book ) {
			return $words;
		}
		$words = array_merge( $words, self::ASK, array( 'how much' ) );
		foreach ( $book['families'] as $f ) {
			$words = array_merge( $words, array( (string) $f['label'], self::singular( mb_strtolower( (string) $f['label'] ) ) ), (array) $f['aliases'] );
		}
		return $words;
	}

	/* ─────────────────────────── reading the question ─────────────────────────── */

	/** One word without its plural s ("lamps" → "lamp"; never "glass", "plus", "this"). */
	public static function singular( string $w ): string {
		return ( mb_strlen( $w ) > 3 && 's' === substr( $w, -1 ) && ! preg_match( '/(?:ss|us|is)$/', $w ) ) ? substr( $w, 0, -1 ) : $w;
	}

	/**
	 * The question taken apart: { ask, size ('' or as an estimate line writes it), said (the size as typed), times (a count
	 * written x3, or null), rest: the words left, may: which of them may be a count }. Null when a rule already says it is not
	 * one for the book.
	 */
	public static function parse( string $message ): ?array {
		$m = trim( (string) preg_replace( '/\s+/u', ' ', $message ) );
		if ( '' === $m || mb_strlen( $m ) > self::MAX_CHARS ) {
			return null;
		}
		$m = mb_strtolower( strtr( $m, array( "\u{2019}" => "'", "\u{2018}" => "'", "\u{2032}" => "'", '`' => "'", "\u{201C}" => '"', "\u{201D}" => '"', "\u{2033}" => '"', "''" => '"', "\u{00D7}" => 'x' ) ) );
		$m = (string) preg_replace_callback( '/(?<![\d.\/])(\d{1,3})[\s\-]+(\d{1,2})\/(2|4|8|16|32)(?![\d\/])/', function ( $f ) {
			return (int) $f[2] < (int) $f[3] ? rtrim( rtrim( number_format( (int) $f[1] + (int) $f[2] / (int) $f[3], 5, '.', '' ), '0' ), '.' ) : $f[0];   // 20 1/2 → 20.5
		}, $m );
		$m = str_replace( ' / ', ' ', $m );
		if ( preg_match( '/[#@\p{Sc}%&=<>\[\]{}\/\\\\|*_~]/u', $m ) ) {
			return null;   // a document, an address, an amount, a list: not a plain price question
		}
		$m = (string) preg_replace( '/^\s*price\s+check\b/', 'price', $m );
		$m = (string) preg_replace( '/\bno\s+customer\b/', ' ', $m );
		$m = (string) preg_replace( '/[?!,;:()]+/', ' ', $m );
		if ( preg_match( '/(?:^|\s)[.\-]\d/', $m ) ) {
			return null;   // ".5" and "-3" are not counts
		}
		$m = (string) preg_replace( '/\.(?!\d)/', ' ', $m );
		if ( preg_match( '/' . self::SIDE . '\s*(?:x|by)\s*' . self::SIDE . '\s*(?:x|by)\s*\d/', $m ) ) {
			return null;   // "3 x 20x40": a count and a size, or three sides
		}
		if ( preg_match( '/\bcosts?\b/', $m ) && preg_match( '/\b(?:our|us|we|wholesale|dealer|supplier|materials?)\b/', $m ) ) {
			return null;   // what the business pays is not the customer's price
		}
		$size = '';
		$said = '';
		if ( preg_match_all( '/(?<![\w.\'"])' . self::SIDE . '\s*(?:x|by)\s*' . self::SIDE . '/', $m, $d, PREG_SET_ORDER ) ) {
			list( $w, $h ) = 1 === count( $d ) ? ZDZ_Price_Book::parse_wh( $d[0][0] ) : array( null, null );
			if ( null === $w || null === $h ) {
				return null;   // two sizes, or one that cannot be read
			}
			$said = trim( (string) preg_replace( '/\s*\b(?:x|by)\b\s*|(?<=[\d"\'])\s*x\s*(?=\d)/', ' x ', $d[0][0] ) );
			$size = ZDZ_Price_Book::fmt_in( $w ) . 'x' . ZDZ_Price_Book::fmt_in( $h );
			$m    = str_replace( $d[0][0], ' ', $m );
		}
		if ( preg_match( '/\d\s*(?:["\']|(?:in|inch|inches|ft|feet|foot|mm|cm|m)\b)/', $m ) ) {
			return null;   // one measurement is a size, not a count
		}
		$times = null;
		if ( preg_match_all( '/(?<![\w.])(?:x\s*(\d+)|(\d+)\s*x)(?![\w.])/', $m, $x, PREG_SET_ORDER ) ) {
			if ( count( $x ) > 1 ) {
				return null;
			}
			$times = (int) ( '' !== $x[0][1] ? $x[0][1] : $x[0][2] );
			$m     = str_replace( $x[0][0], ' ', $m );
		}
		$known = self::words_of_a_question();
		$ask   = (bool) preg_match( '/\bhow\s+much\b/', $m );
		$rest  = array();
		$may   = array();
		$prev  = '';
		foreach ( preg_split( '/[^\p{L}\p{N}.]+/u', str_replace( "'", '', $m ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$w = trim( $w, '.' );
			if ( '' === $w ) {
				continue;
			}
			$worded = isset( self::NUMBER_WORDS[ $w ] );
			$w      = $worded ? (string) self::NUMBER_WORDS[ $w ] : $w;
			if ( in_array( $w, $known['ask'], true ) ) {
				$ask = true;
			} elseif ( ! in_array( $w, $known['filler'], true ) ) {
				// "for 3", a leading "3 lamps" and "three" are counts; a bare number after the item ("lamp 20 price") is not
				$may[ count( $rest ) ] = preg_match( '/^\d+$/', $w ) && ( $worded || 'for' === $prev || ! $rest );
				$rest[]                = $w;
			}
			$prev = $w;
		}
		return array( 'ask' => $ask, 'size' => $size, 'said' => $said, 'times' => $times, 'rest' => $rest, 'may' => $may );
	}

	/**
	 * The one priced item this question names, or null: { family, name, size, from_size, unit, unit_hi (cents), per, stated, pair,
	 * notes, count, count_given, version }. unit_hi is above unit when the price is a range over the book's sizes.
	 */
	public static function detect( string $message ): ?array {
		$q = class_exists( 'ZDZ_Price_Book' ) ? self::parse( $message ) : null;
		if ( null === $q || ! $q['rest'] || ! ( $q['ask'] || null !== $q['times'] || array_filter( $q['may'] ) ) ) {
			return null;   // asks no price and gives no count: the book is not even opened
		}
		$book = self::book();
		if ( null === $book ) {
			return null;
		}
		$numbers = array_keys( array_filter( $q['rest'], function ( $w ) { return (bool) preg_match( '/^\d+(?:\.\d+)?$/', $w ); } ) );
		if ( count( $numbers ) > 2 || ( null !== $q['times'] && count( $numbers ) > 1 ) ) {
			return null;
		}
		// each number left is the count or a part of a name: every way to read it is tried, and exactly one must hold
		$found = array();
		foreach ( array_merge( array( null ), $numbers ) as $i ) {
			$count = $q['times'];
			$words = $q['rest'];
			if ( null !== $i ) {
				if ( null !== $count || empty( $q['may'][ $i ] ) ) {
					continue;
				}
				$count = (int) $words[ $i ];
				unset( $words[ $i ] );
			}
			if ( null !== $count && ( $count < 1 || $count > self::MAX_COUNT ) ) {
				continue;
			}
			$hit = self::match( array_values( $words ), null === $count ? 1 : $count, $q, $book );
			if ( false === $hit ) {
				return null;   // it names something the book will not settle: no other reading of the words is tried
			}
			if ( null !== $hit ) {
				$found[] = $hit + array( 'count' => null === $count ? 1 : $count, 'count_given' => null !== $count, 'version' => (string) ( $book['version'] ?? '' ) );
			}
		}
		if ( 1 !== count( $found ) || ( ! $q['ask'] && ! $found[0]['count_given'] ) ) {
			return null;   // nothing, two readings, or a bare name that asks nothing
		}
		return $found[0];
	}

	/**
	 * What these words are in the book.
	 *
	 * @return array|false|null the priced item; false when they name a product but not one price; null when they name none, or
	 *                          hold a word its family does not know
	 */
	private static function match( array $words, int $count, array $q, array $book ) {
		if ( ! $words ) {
			return null;
		}
		$one  = array_map( array( __CLASS__, 'singular' ), $words );
		$line = implode( ' ', $words ) . ( $one !== $words ? ' | ' . implode( ' ', $one ) : '' ) . ( '' !== $q['size'] ? ' | ' . $q['size'] : '' );
		$fam  = array();
		foreach ( array_keys( $book['families'] ) as $key ) {
			if ( ZDZ_Price_Book::is_family_line( (string) $key, $line, '' ) ) {
				$fam[] = (string) $key;
			}
		}
		if ( 1 !== count( $fam ) ) {
			return $fam ? false : null;
		}
		if ( ! self::all_known( $fam[0], $words, $one ) ) {
			return null;
		}
		$m = ZDZ_Price_Book::match_line( $fam[0], array( 'description' => $line, 'sub_description' => '', 'dimensions' => $q['size'], 'quantity' => $count ) );
		if ( empty( $m['matched'] ) || null === $m['sku'] || null === $m['price'] || (float) $m['price'] <= 0 || '' !== (string) $m['reason'] || ! empty( $m['both_choices'] ) ) {
			return false;
		}
		$it = ZDZ_Price_Book::item( $m['sku'] );
		if ( ! is_array( $it ) ) {
			return false;
		}
		$pair = ! empty( $m['double'] );
		$unit = self::cents( $m['price'] );
		if ( $pair && $unit === self::cents( $it['price'] ) ) {
			return false;   // a pair the book prices as two of them: whose price is meant is not certain
		}
		$out = array(
			'family'    => $fam[0],
			'name'      => self::name_of( $it, $book['families'][ $fam[0] ] ),
			'size'      => $q['said'],
			'from_size' => '',
			'unit'      => $unit,
			'unit_hi'   => $unit,
			'per'       => in_array( mb_strtolower( trim( (string) ( $it['uom'] ?? '' ) ) ), self::EACH, true ) ? '' : trim( (string) $it['uom'] ),
			'stated'    => self::stated( $it ),
			'pair'      => $pair,
			'notes'     => array_values( array_filter( array_map( 'trim', array_merge( array_map( 'strval', (array) $m['assumed'] ), array( (string) $m['warning'] ) ) ), 'strlen' ) ),
		);
		if ( 'unclear' === $out['stated'] ) {
			return false;
		}
		return '' === $q['size'] ? self::unsized( $out, $it, $book['families'][ $fam[0] ] ) : $out;
	}

	/**
	 * What the item's own words add to its price: 'up' (and up), 'min' (a minimum), 'add' (added to another price), 'unclear'
	 * (by a unit its row does not carry), '' for the price of one. The basis is read here and never shown: it may say how
	 * the price was made.
	 */
	private static function stated( array $it ): string {
		$words = (string) ( $it['price_basis'] ?? '' ) . ' ' . (string) ( $it['label'] ?? '' );
		foreach ( self::STATED as $kind => $re ) {
			if ( preg_match( $re, $words ) ) {
				return $kind;
			}
		}
		return preg_match( '/\bper\s+(?!unit|piece|pc|item|each)/i', (string) ( $it['price_basis'] ?? '' ) ) ? 'unclear' : '';
	}

	/** Is every word one this family's lines are written with, as typed or without its plural s? */
	private static function all_known( string $key, array $words, array $one ): bool {
		$re   = ZDZ_Price_Book::vocabulary( $key );
		$left = array_fill_keys( array_keys( $words ), true );
		foreach ( '' !== $re ? array( $words, $one ) : array() as $form ) {
			$text = '';
			$at   = array();
			foreach ( $form as $i => $w ) {
				$at[ $i ] = array( strlen( $text ), strlen( $text ) + strlen( $w ) );
				$text    .= $w . ' ';
			}
			if ( preg_match_all( $re, $text, $hits, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $hits[0] as $h ) {
					foreach ( $at as $i => $span ) {
						if ( $h[1] <= $span[0] && $h[1] + strlen( $h[0] ) >= $span[1] ) {
							unset( $left[ $i ] );
						}
					}
				}
			}
		}
		return ! $left;
	}

	/**
	 * No size was given. When the price depends on one: the size the matched item is for, when the book itself assumes a
	 * standard size; else the range over the item's sizes, saying so when some of them have no list price.
	 */
	private static function unsized( array $out, array $it, array $fam ): array {
		$prices = array();
		foreach ( ZDZ_Price_Book::items( $out['family'], array( (string) $it['kind'] ) ) as $x ) {
			if ( empty( $x['dims'] ) || (array) ( $x['attributes'] ?? array() ) != (array) ( $it['attributes'] ?? array() ) ) {   // phpcs:ignore Universal.Operators.StrictComparisons -- the same choices, in any order
				continue;
			}
			$p        = $out['pair'] ? ( $x['double_price'] ?? ( null !== ( $x['price'] ?? null ) ? 2 * (float) $x['price'] : null ) ) : ( $x['price'] ?? null );
			$prices[] = null === $p ? null : self::cents( $p );
		}
		if ( count( array_unique( $prices ) ) < 2 ) {
			return $out;
		}
		$std = (array) ( $fam['match']['size'] ?? array() );
		if ( isset( $std['default_width'], $std['default_height'] ) ) {
			$w = $it['dims']['max_width_in'] ?? null;
			$h = $it['dims']['max_height_in'] ?? null;
			if ( null !== $w && null !== $h ) {
				$out['from_size'] = ZDZ_Price_Book::fmt_in( $w ) . ' x ' . ZDZ_Price_Book::fmt_in( $h );
			}
			return $out;
		}
		if ( in_array( null, $prices, true ) ) {
			$out['notes'][] = __( 'Some sizes have no list price: those are priced by hand.', 'zorderz' );
		}
		$prices         = array_filter( $prices );
		$out['unit']    = min( $prices );
		$out['unit_hi'] = max( $prices );
		return $out;
	}

	/** What the item is called: the words its estimate line carries, else its label without a size, else the family's. */
	private static function name_of( array $it, array $fam ): string {
		$n = trim( (string) ( $it['line_item'] ?? '' ) );
		if ( '' === $n ) {
			$n = trim( (string) preg_replace( '/[\s,]*\(?\b\d+(?:\.\d+)?\s*"?\s*(?:x|×|by)\s*\d+(?:\.\d+)?\s*"?\)?/iu', '', (string) ( $it['label'] ?? '' ) ) );
		}
		return '' !== $n ? $n : (string) $fam['label'];
	}

	/* ─────────────────────────── "and for 5?" ─────────────────────────── */

	/** The same item with a new count, right after one of this route's answers; else null. */
	public static function follow_up( string $message, array $history ): ?array {
		$m = trim( (string) preg_replace( '/[?!.,;:\s]+/', ' ', mb_strtolower( $message ) ) );
		$m = trim( (string) preg_replace( '/^(?:and what about|and how about|and for|what about|how about|and|ok|okay|so|now)\s+/', '', $m ) );
		$m = trim( (string) preg_replace( '/^for\s+/', '', $m ) );
		$m = trim( (string) preg_replace( '/\s+(?:of them|of those|then)$/', '', $m ) );
		$n = self::NUMBER_WORDS[ $m ] ?? ( preg_match( '/^\d{1,4}$/D', $m ) ? (int) $m : 0 );
		if ( $n < 1 || $n > self::MAX_COUNT ) {
			return null;
		}
		$history = array_values( $history );
		for ( $i = count( $history ) - 1; $i >= 0 && 'assistant' !== ( $history[ $i ]['role'] ?? '' ); $i-- );
		if ( $i < 1 || ! self::is_answer( (string) ( $history[ $i ]['content'] ?? '' ) ) ) {
			return null;
		}
		for ( --$i; $i >= 0; $i-- ) {
			if ( 'user' === ( $history[ $i ]['role'] ?? '' ) ) {
				$said = (string) ( $history[ $i ]['content'] ?? '' );
				$p    = self::detect( $said ) ?? self::follow_up( $said, array_slice( $history, 0, $i ) );
				return null === $p ? null : array( 'count' => $n, 'count_given' => true ) + $p;
			}
		}
		return null;
	}

	/** Is this text one of this route's answers (a bold item line with a price in the business's money)? */
	public static function is_answer( string $text ): bool {
		return (bool) preg_match( '/^\*\*[^*\n]{2,240}:\*\* \+?' . preg_quote( self::sign(), '/' ) . '\d/u', trim( $text ) );
	}

	/* ─────────────────────────── the answer ─────────────────────────── */

	public static function may( int $uid ): bool {
		if ( is_callable( self::$may ) ) {
			return (bool) call_user_func( self::$may, $uid );
		}
		return class_exists( 'ZANA_Prompt_Builder' ) && ZANA_Prompt_Builder::may_see_prices( $uid );
	}

	/** One sentence, no figure, for someone who may not see prices. */
	public static function not_allowed(): string {
		return __( 'Prices aren\'t available on this account. A manager can give you the price.', 'zorderz' );
	}

	/** The answer: the price and the math, then what the book assumed. */
	public static function answer( array $p, int $uid ): string {
		return self::may( $uid ) ? self::render( $p ) : self::not_allowed();
	}

	public static function render( array $p ): string {
		$n     = max( 1, min( self::MAX_COUNT, (int) ( $p['count'] ?? 1 ) ) );
		$size  = '' !== (string) $p['size'] ? (string) $p['size'] : ( '' !== (string) $p['from_size'] ? /* translators: %s: a size, width x height */ sprintf( __( 'up to %s', 'zorderz' ), $p['from_size'] ) : '' );
		$name  = self::md( (string) $p['name'] ) . ( ! empty( $p['pair'] ) ? ', ' . __( 'a pair', 'zorderz' ) : '' ) . ( '' !== $size ? ' (' . self::md( $size ) . ')' : '' );
		$range = (int) $p['unit_hi'] > (int) $p['unit'];
		$each  = self::span( (int) $p['unit'], (int) $p['unit_hi'] );
		$tail  = $range ? ', ' . __( 'by size', 'zorderz' ) : '';
		if ( '' !== (string) $p['per'] || '' !== (string) $p['stated'] ) {   // not the price of one: never multiplied
			$out = '**' . $name . ':** ' . ( 'add' === $p['stated'] ? '+' : '' ) . $each
				/* translators: %s: a unit, such as a foot */
				. ( '' !== (string) $p['per'] ? ' ' . sprintf( __( 'per %s', 'zorderz' ), self::md( (string) $p['per'] ) ) : '' )
				. ( 'up' === $p['stated'] ? ' ' . __( 'and up', 'zorderz' ) : ( 'min' === $p['stated'] ? ' ' . __( 'minimum', 'zorderz' ) : '' ) )
				. $tail . ( 'add' === $p['stated'] ? ' (' . __( 'added to the item\'s price', 'zorderz' ) . ')' : '' );
		} elseif ( 1 === $n ) {
			$out = '**' . $name . ':** ' . $each . $tail;
		} else {
			$out = '**' . $name . ' × ' . $n . ':** ' . self::span( $n * (int) $p['unit'], $n * (int) $p['unit_hi'] ) . ' (' . $n . ' × ' . $each . $tail . ')';
		}
		foreach ( array_slice( (array) ( $p['notes'] ?? array() ), 0, 4 ) as $note ) {
			$out .= "\n" . self::md( mb_substr( (string) $note, 0, 300 ) );
		}
		return $out;
	}

	private static function span( int $lo, int $hi ): string {
		/* translators: 1: the lowest price, 2: the highest */
		return $lo === $hi ? self::money( $lo ) : sprintf( __( '%1$s to %2$s', 'zorderz' ), self::money( $lo ), self::money( $hi ) );
	}

	/** A price as whole cents: every total is made from these. */
	public static function cents( $amount ): int {
		return (int) round( 100 * (float) $amount );
	}

	/** Cents in the business's money: no ".00" on a whole amount. */
	public static function money( int $cents ): string {
		$places = 0 === $cents % 100 ? 0 : 2;
		return self::sign() . ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::number( $cents / 100, $places ) : number_format( $cents / 100, $places ) );
	}

	private static function sign(): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::sign() : '$';
	}

	/** The book's words as plain text: nothing in them reads as a mark. */
	private static function md( string $s ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $s ) ) );
		return (string) preg_replace( '/([\\\\`*_\[\]<>#|~])/', '\\\\$1', $s );
	}

	/* ─────────────────────────── the ask bar, and the shared device ─────────────────────────── */

	/**
	 * Did an administrator let the shared device's ask bar answer price questions? Never while the estimate app hides
	 * prices (blind pricing), whatever this switch says.
	 */
	public static function shared_on(): bool {
		return function_exists( 'get_option' ) && '1' === (string) get_option( self::SHARED_OPT, '0' ) && ! (bool) get_option( 'zest_blind_pricing', false );
	}

	/**
	 * A price question in the shared device's chat (ZANA_Shared_Device, which has made sure that it may ask): the answer, one
	 * sentence while Estimates hides prices (blind pricing), or null when it is not one.
	 */
	public static function for_shared_chat( string $message, array $history = array() ): ?string {
		$p = self::detect( $message ) ?? ( $history ? self::follow_up( $message, $history ) : null );
		return null === $p ? null : ( (bool) get_option( 'zest_blind_pricing', false ) ? self::not_allowed() : self::render( $p ) );
	}

	/**
	 * The ask bar's answer to a price question: the answer, '' when this person is not shown prices (the chat says so), or
	 * null when it is not one. $shared: the shared device is asking; its own switch decides, whatever the account may see.
	 */
	public static function quick( string $question, int $uid, bool $shared = false ): ?string {
		$p = self::detect( $question );
		if ( null === $p ) {
			return null;
		}
		return ( $shared ? self::shared_on() : self::may( $uid ) ) ? self::render( $p ) : '';
	}
}
