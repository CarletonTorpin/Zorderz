<?php
/**
 * Zorderz Prep: a line of an invoice or an estimate with a quantity below 0. (Or with a price below 0: "1 × -25.00" gives
 * back what "-1 × 25.00" does.)
 *
 * Such a line is written for two very different things. A piece was taken off the order ("Side panel, removed"), and is not
 * cut. Or money was given back ("Credit, side panel painted by the customer"), and every piece is cut. The words tell which,
 * where they do; no list of words is ever whole, so there are three answers:
 *
 *   'off'     a piece is taken off: the line says no more than the lines that sold it, or no more than that it is gone
 *   'money'   only money: a credit, a refund, a price, a part of one. Nothing is taken off
 *   'either'  anything else: words of both, words of its own ("paint damage"), a kind this document does not sell. Nothing is
 *             taken off, and a person is asked (ZPREP_Match::compare())
 *
 * The price is asked beside the words (by_price()). A piece that is taken off gives back what one was sold for; "12 × -3.00"
 * on blinds of 65.00 gives back something else, so it is money, or nobody can tell.
 *
 * The words of money and of taking off are plain English ones. What the pieces are called is the business's own: its list of
 * kinds, its catalog, its colours and its name for the material. In any other language a line has words of its own, so a
 * person is asked; the filter zprep_minus_says may answer for them.
 *
 * Both places that count a document's pieces read them here: the job check and the material on a job's card.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zprep-kinds.php';

class ZPREP_Minus {

	const OFF    = 'off';
	const MONEY  = 'money';
	const EITHER = 'either';

	/** The kind of a line that says "panel" or "piece" and not which: never a kind a document sells, so nothing is taken off for it. */
	const ANY = '?';

	/** Characters of such a line the office is shown. */
	const SHOWN = 60;

	/** Words of the bill. */
	private const MONEY_WORDS = 'credit(?:s|ed)?|refund(?:s|ed)?|discount(?:s|ed)?|rebate[sd]?|coupons?|vouchers?|promo(?:tion)?|courtesy|goodwill|allowance|adjust(?:s|ed|ment|ments)?|(?:pre|re)?-?billed|paid|prepaid|deposits?|half price|price[sd]?|pricing|charge[sd]?|charging|costs?|fees?|free|comp(?:ed|limentary)?|waive[sd]?|gift|n\/?c|(?:pre-?|down[\s\-]?|over-?)?payments?|over(?:paid|charge[sd]?)|retain(?:er|ers|age)|retention|trade[\s\-]?ins?|writ(?:e|es|ten)[\s\-]?offs?|warrant(?:y|ies)|on the house|balance';

	/** Words that say a piece is gone. */
	private const GONE_WORDS = '(?:not|none) needed|not used|unused|no longer|(?:do|does|did)(?:n.?t| not) need|remov(?:e|ed|es|al)|cancel(?:s|l?ed|lation)?|(?:take|taken|taking|took) (?:(?:one|two|it|this|this one|them) )?off|omit(?:s|ted)?|delet(?:e|ed)|drop(?:s|ped)?|return(?:s|ed)?|eliminated?|one less|less one|fewer';

	/** A word of either: "reduced from 5 to 4" and "scope reduction" are pieces, "reduced price" is money. */
	private const REDUCED      = 'reductions?|reduced';
	private const REDUCED_COST = '(?:price|cost|rate)s? reductions?|reduced (?:price|cost|rate)s?|reductions? (?:in|of|on) (?:the )?(?:price|cost|rate)s?';

	/** Where such a word means something else: off the bill, a second visit, a customer who came back, a piece to be made again. */
	private const NOT_GONE = 'drop(?:s|ped)?[\s\-]+(?:off|frames?|leaf|leaves|ceilings?)|trips?|visits?|returns? orders?|totals?|bills?|invoices?|too (?:small|big|large|short|long|wide|tall|narrow|tight)|(?:return|returned|returning|repeat) (?:customer|client)s?|(?:customer|client) returns?';

	/** Plain words that say nothing of their own about a piece. */
	private const PLAIN = 'size sizes custom standard small medium large cut fit made each piece pieces inch inches in cm mm ft the an one two three and or for with of on at to by it is as';

	/** What may stand beside "removed" or "not needed" and still say no more than that. */
	private const BESIDE_GONE = 'not none need needs needed used unused longer did didn does don doesn remove removed removes cancel cancels canceled cancelled cancellation take takes taken taking took off omit omits omitted delete deleted drop drops dropped return returns returned eliminate eliminated less fewer all any anymore more now after per was has been were have from customer client owner decided wanted wants want request requested change changed mind job order they them their him her his she who only just this that these those extra duplicate too many no we he so do my up';

	/* ------------------------------------------------------------------ what one line says */

	/**
	 * What a line says of the piece it names: 'off', 'money' or 'either'; '' when its quantity is not below 0.
	 *
	 * @param float  $qty  the quantity, as billed.
	 * @param string $text the line: its name and description.
	 * @param string $kind the kind of piece it names.
	 * @param array  $sold the lines that sold pieces of that kind: { name, description }.
	 * @param string $price what its price says: 'money', 'either', or '' (nothing: see by_price()).
	 */
	public static function says( float $qty, string $text, string $kind = '', array $sold = array(), string $price = '' ): string {
		if ( (int) round( $qty ) >= 0 ) {
			return '';
		}
		$says = self::by_words( $qty, self::plain( $text ), $kind, $sold, $price );
		/**
		 * What a line with a quantity below 0 says, for the words of the business's own language: 'off' (a piece is taken off the
		 * order), 'money' (only money is given back) or 'either' (a person is asked).
		 *
		 * @param string $says
		 * @param string $text the line's name and description.
		 * @param float  $qty
		 */
		$own = apply_filters( 'zprep_minus_says', $says, $text, $qty );
		return in_array( $own, array( self::OFF, self::MONEY, self::EITHER ), true ) ? $own : $says;
	}

	private static function by_words( float $qty, string $text, string $kind, array $sold, string $price ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			return self::EITHER; // not text that can be read
		}
		// What the lines that sold it say themselves ("Free-standing panel") is neither money nor gone: their whole name or
		// description, copied, says nothing.
		$known = array();
		foreach ( $sold as $line ) {
			foreach ( array( 'description', 'name' ) as $part ) {
				$was   = trim( self::plain( (string) ( $line[ $part ] ?? '' ) ) );
				$known = array_merge( $known, self::words( $was ) );
				$text  = '' !== $was ? (string) preg_replace( '/(?<![\p{L}\p{N}])' . preg_quote( $was, '/' ) . '(?![\p{L}\p{N}])/iu', ' ', $text ) : $text;
			}
		}
		$gone    = self::says_gone( $text );
		$reduced = self::finds( self::REDUCED, $text ) && ! self::finds( self::REDUCED_COST, $text );
		// A part of a piece is a part of its price.
		if ( abs( $qty - round( $qty ) ) > 0.001 || self::says_money( $text ) ) {
			return $gone || ( $reduced && self::MONEY !== $price ) ? self::EITHER : self::MONEY;
		}
		// Not what one was sold for: money, unless the line says that something is gone (a piece taken back, less a fee).
		if ( '' !== $price ) {
			return $gone ? self::EITHER : $price;
		}
		if ( $gone && self::finds( self::NOT_GONE, $text ) ) {
			return self::EITHER;
		}
		// "Trim not needed" is not a piece that is not needed: beside a word of taking off, one word of the line that sold it is a
		// word of its own.
		$known = array_merge( $gone ? self::words( self::BESIDE_GONE ) : $known, self::words( self::PLAIN ), self::words_of_kind( $kind ) );
		return array_diff( self::words( $text ), $known ) ? self::EITHER : self::OFF;
	}

	private static function says_gone( string $text ): bool {
		return self::finds( self::GONE_WORDS, $text );
	}

	private static function says_money( string $text ): bool {
		if ( self::finds( self::MONEY_WORDS, $text ) || 1 === preg_match( '/\d\s*%|\p{Sc}\s*\d|\d\s*\p{Sc}/u', $text ) ) {
			return true;
		}
		// The business's own sign, where it is letters ("kr", "CHF").
		$sign = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sign' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '';
		if ( ! preg_match( '/\p{L}/u', $sign ) ) {
			return false;
		}
		$sign = preg_quote( $sign, '/' );
		return 1 === preg_match( '/(?<![\p{L}\p{N}])' . $sign . '\s*\d|\d\s*' . $sign . '(?![\p{L}\p{N}])/iu', $text );
	}

	private static function finds( string $words, string $text ): bool {
		return 1 === preg_match( '/(?<![\p{L}\p{N}])(?:' . $words . ')(?![\p{L}\p{N}])/iu', $text );
	}

	/** A hyphen or a space that only looks like one (pasted from a word processor) is the plain one. */
	private static function plain( string $text ): string {
		$p = preg_replace( array( '/[\x{2010}-\x{2015}\x{2212}]/u', '/[\x{00A0}\x{2007}\x{202F}]/u' ), array( '-', ' ' ), $text );
		return is_string( $p ) ? $p : $text;
	}

	/** The words of a text, in small letters: from two letters on, and every one in a script that writes them shorter. */
	private static function words( string $text ): array {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		return preg_match_all( '/\p{L}{2,}|(?!\p{Latin})\p{L}/u', $text, $m ) ? $m[0] : array();
	}

	/** What the business calls this kind of piece, its colours and its material. */
	private static function words_of_kind( string $kind ): array {
		$said = array( str_replace( array( '_', '-' ), ' ', ZPREP_Kinds::OTHER === $kind ? '' : $kind ) );
		$own  = ZPREP_Kinds::get( $kind );
		if ( $own ) {
			$said = array_merge( $said, array( $own['label'] ), $own['words'] );
		}
		$item = ZPREP_Kinds::OTHER === $kind ? null : ZPREP_Settings::item_get( $kind );
		foreach ( is_array( $item ) ? array_merge( array( $item['display_name'] ?? '', $item['unit_noun_singular'] ?? '', $item['unit_noun_plural'] ?? '' ), (array) ( $item['aliases'] ?? array() ) ) : array() as $w ) {
			$said[] = is_array( $w ) ? ( $w['value'] ?? '' ) : $w;
		}
		$said = array_merge( $said, ZPREP_Kinds::piece_words(), class_exists( 'ZPREP_Colors' ) ? ZPREP_Colors::all_words() : array() );
		$said = array_map( static function ( $w ) { return is_scalar( $w ) ? self::plain( (string) $w ) : ''; }, $said );
		$out  = self::words( implode( ' ', $said ) );
		return array_merge( $out, array_map( static function ( $w ) { return $w . 's'; }, $out ) ); // "Side panels" are side panels
	}

	/* ------------------------------------------------------------------ a document */

	/**
	 * The pieces among a document's lines ({ name, description, qty }), each { index, kind, qty, color, size, name }:
	 *
	 *   sold     those with a quantity above 0
	 *   off, money, either   those below 0, by what they say, each with the line itself (said_of()). 'off' holds only kinds this
	 *            document sells: a kind it does not sell has nothing to be taken off, so a person is asked
	 */
	public static function read( array $lines ): array {
		$lines = array_values( $lines );
		$out   = array( 'sold' => array(), self::OFF => array(), self::MONEY => array(), self::EITHER => array() );
		$less  = array();
		foreach ( $lines as $i => $line ) {
			$raw = is_array( $line ) ? self::quantity( $line ) : 0.0;
			$qty = (int) round( $raw );
			if ( $qty < 0 ) {
				$less[ $i ] = $raw;
			}
			$kind = $qty > 0 ? ZPREP_Kinds::of_text( self::text( $line ) ) : '';
			if ( '' !== $kind ) {
				$out['sold'][] = array( 'index' => $i, 'kind' => $kind, 'qty' => $qty );
			}
		}
		if ( ! $less ) {
			return $out;
		}
		foreach ( $out['sold'] as $n => $row ) {
			$out['sold'][ $n ] += self::marks( $lines[ $row['index'] ] );
		}
		foreach ( $less as $i => $raw ) {
			$text = self::text( $lines[ $i ] );
			$kind = self::kind_of( $text, $out['sold'] );
			if ( '' === $kind ) {
				continue;
			}
			$of    = array_values( array_filter( $out['sold'], static function ( $r ) use ( $kind ) { return $r['kind'] === $kind; } ) );
			$its   = ZPREP_Kinds::OTHER === $kind ? array_values( array_filter( $of, static function ( $r ) use ( $text ) { return '' !== $r['name'] && self::finds( preg_quote( $r['name'], '/' ), self::plain( $text ) ); } ) ) : array(); // two pieces of no known kind may be two products
			$by    = array_map( static function ( $r ) use ( $lines ) { return (array) $lines[ $r['index'] ]; }, $its ? $its : ( $of ? $of : $out['sold'] ) );
			$price = self::by_price( $lines[ $i ], $by );
			$says  = self::says( $raw, $text, $kind, $of ? $by : array(), $price['says'] );
			if ( ZPREP_Kinds::is_document_line( $text ) ) {
				$says = self::says_gone( self::plain( $text ) ) ? self::EITHER : ''; // the work or a charge, not the piece; unless it says that something is gone
			}
			if ( '' === $says ) {
				continue;
			}
			$why             = $price['one'] && $says !== self::by_words( $raw, self::plain( $text ), $kind, $of ? $by : array(), '' ) ? $price['one'] : array(); // said to the office only where the price decided
			$says            = self::OFF === $says && ! $of ? self::EITHER : $says;
			$out[ $says ][] = array( 'index' => $i, 'kind' => $kind, 'qty' => -(int) round( $raw ) * $price['times'], 'line' => self::said_of( $lines[ $i ], $why ) ) + self::marks( $lines[ $i ] );
		}
		return $out;
	}

	/** A line's quantity, below 0 also where only its price is. */
	private static function quantity( array $line ): float {
		$qty   = self::typed_quantity( $line );
		$price = self::price( $line );
		return $qty > 0 && $price && $price['one'] < 0 ? -$qty : $qty;
	}

	private static function typed_quantity( array $line ): float {
		return (float) ( $line['qty'] ?? $line['quantity'] ?? 0 );
	}

	/** What one of a line costs, in the document's own currency: { one, code }; null when the line does not say. */
	private static function price( array $line ): ?array {
		foreach ( array( 'unit_cost', 'rate', 'amount' ) as $k ) {
			$v = $line[ $k ] ?? null;
			$n = is_array( $v ) ? ( $v['amount'] ?? null ) : $v;
			if ( is_numeric( $n ) ) {
				$qty = 'amount' === $k ? abs( self::typed_quantity( $line ) ) : 1.0;
				return $qty > 0 ? array( 'one' => (float) $n / $qty, 'code' => is_array( $v ) ? strtoupper( trim( (string) ( $v['code'] ?? '' ) ) ) : '' ) : null;
			}
		}
		return null;
	}

	/**
	 * What the price of such a line says, held against what the pieces were sold for, one against one and to the cent:
	 *
	 *   ''        nothing: it is the price of one, or there are no two prices to compare
	 *   'money'   a price of its own on a line with a price below 0 ("Roller blind, 12 × -3.00")
	 *   'either'  its price is that of several pieces ("1 × -130.00" where one costs 65.00: two of them?), or its quantity is
	 *             below 0, which says a piece, and its price is not a piece's ("-1 × 20.00"): the two contradict each other
	 *
	 * @param array   $line
	 * @param array[] $sold the lines that sold the piece.
	 * @return array{says:string,times:int,one:float[]} times: how many pieces one of the line may be. one: the prices it was
	 *         held against, where they decided.
	 */
	private static function by_price( array $line, array $sold ): array {
		$none = array( 'says' => '', 'times' => 1, 'one' => array() );
		$its  = self::price( $line );
		$ones = array();
		$many = 0;
		foreach ( $its ? $sold : array() as $s ) {
			$p     = self::price( $s );
			$many += (int) round( self::typed_quantity( $s ) );
			if ( $p && $p['code'] === $its['code'] ) {
				$ones[ sprintf( '%.3F', $p['one'] ) ] = $p['one'];
			}
		}
		if ( ! $ones ) {
			return $none;
		}
		$same = static function ( float $a, float $b ): bool { return abs( $a - $b ) < 0.0101; };
		$one  = abs( $its['one'] );
		foreach ( $ones as $p ) {
			if ( $same( $one, $p ) ) {
				return $none;
			}
		}
		$told = array_values( $ones );
		$qty  = self::typed_quantity( $line );
		if ( $qty < 0 ) {
			return array( 'says' => self::EITHER, 'times' => 1, 'one' => $told );
		}
		foreach ( $ones as $p ) {
			$n = $p > 0 ? (int) round( $one / $p ) : 0;
			if ( $n > 1 && $same( $one, $n * $p ) && $n * (int) round( $qty ) <= $many ) {
				return array( 'says' => self::EITHER, 'times' => $n, 'one' => $told );
			}
		}
		return array( 'says' => self::MONEY, 'times' => 1, 'one' => $told );
	}

	/** Such a line as the office is shown it: { words, qty, price, code, one }. price: of one, null when it says none. */
	private static function said_of( array $line, array $one ): array {
		$parts = array();
		foreach ( array( 'name', 'description' ) as $k ) {
			$v = is_scalar( $line[ $k ] ?? null ) ? trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags( (string) $line[ $k ] ) ) ) : '';
			if ( '' !== $v ) {
				$parts[] = $v;
			}
		}
		$words = implode( ', ', $parts );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $words, 'UTF-8' ) > self::SHOWN ) {
			$words = rtrim( mb_substr( $words, 0, self::SHOWN, 'UTF-8' ), ' ,.' ) . '…';
		}
		$price = self::price( $line );
		return array( 'words' => $words, 'qty' => self::typed_quantity( $line ), 'price' => $price ? $price['one'] : null, 'code' => $price ? $price['code'] : '', 'one' => $one );
	}

	/** Is there a line with a quantity below 0 that speaks of a piece? */
	public static function any( array $read ): bool {
		return $read[ self::OFF ] || $read[ self::MONEY ] || $read[ self::EITHER ];
	}

	/** One line of a billing document as text: its name, a dash, its description. */
	public static function text( $line ): string {
		return is_array( $line ) ? trim( (string) ( $line['name'] ?? '' ) . ' — ' . (string) ( $line['description'] ?? '' ) ) : '';
	}

	/**
	 * The kind of piece such a line speaks of, or ''. Beside what makes any line a piece: a line that names one this document
	 * sells ("Front board, not needed", where "Front board" was sold with its size), and one that says "panel" or "piece" and not
	 * which (ANY). A ready-made unit or an item of another product line is neither.
	 */
	private static function kind_of( string $text, array $sold ): string {
		$kind = ZPREP_Kinds::of_text( $text );
		$kind = '' !== $kind ? $kind : ZPREP_Kinds::named_in( $text );
		if ( '' !== $kind || ZPREP_Kinds::is_not_cut_here( $text ) || ZPREP_Kinds::total_of( $text ) > 0 ) {
			return $kind;
		}
		foreach ( $sold as $r ) {
			if ( '' !== $r['name'] && self::finds( preg_quote( $r['name'], '/' ), self::plain( $text ) ) ) {
				return $r['kind'];
			}
		}
		$any = implode( '|', array_map( static function ( $w ) { return preg_quote( $w, '/' ); }, ZPREP_Kinds::piece_words() ) );
		return ! ZPREP_Kinds::is_document_line( $text ) && self::finds( $any, self::plain( $text ) ) ? self::ANY : '';
	}

	/** What tells one line of a kind from another: the colours and the size it says, and its name. */
	private static function marks( $line ): array {
		$text  = self::plain( self::text( $line ) );
		$color = class_exists( 'ZPREP_Colors' ) ? ZPREP_Colors::named_in( $text ) : array();
		$size  = preg_match( '/(\d+(?:\.\d+)?)\s*"?\s*[xX×]\s*(\d+(?:\.\d+)?)/u', $text, $m ) ? (float) $m[1] . 'x' . (float) $m[2] : '';
		$name  = trim( self::plain( (string) ( ( (array) $line )['name'] ?? '' ) ) );
		return array( 'color' => implode( ' ', $color ), 'size' => $size, 'name' => function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name ) );
	}

	/* ------------------------------------------------------------------ taking off */

	/**
	 * The rows without the pieces in $off (both as read() gives them). Each is taken from rows of its own kind: first those of
	 * its colour and size, then of its colour, then of its size, then any; the last row first, never below none. Two pieces no
	 * kind is known of (OTHER) may be two products, so there the name comes first.
	 */
	public static function less( array $rows, array $off ): array {
		foreach ( $off as $o ) {
			$n     = (int) $o['qty'];
			$order = array();
			foreach ( $rows as $i => $r ) {
				if ( (string) $r['kind'] === (string) $o['kind'] ) {
					$is          = static function ( string $k ) use ( $r, $o ): int { return '' !== (string) ( $o[ $k ] ?? '' ) && (string) ( $r[ $k ] ?? '' ) === (string) $o[ $k ] ? 1 : 0; };
					$order[ $i ] = 4 * $is( 'color' ) + 2 * $is( 'size' ) + ( ZPREP_Kinds::OTHER === $o['kind'] ? 8 : 1 ) * $is( 'name' );
				}
			}
			$at = array_keys( $order );
			usort( $at, static function ( $a, $b ) use ( $order ) { return array( $order[ $b ], $b ) <=> array( $order[ $a ], $a ); } );
			foreach ( $at as $i ) {
				$x                  = min( $n, (int) $rows[ $i ]['qty'] );
				$rows[ $i ]['qty'] -= $x;
				$n                 -= $x;
			}
		}
		return array_values( array_filter( $rows, static function ( $r ) { return (int) $r['qty'] > 0; } ) );
	}
}
