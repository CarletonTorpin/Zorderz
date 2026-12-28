<?php
/**
 * ZCC_Goods: the careful reading of a priced line. Did it sell new goods, or is it work on goods that are there already? How
 * many, what else does it hold, and which of two makes?
 *
 * ZCC_Classifier matches a line to the catalog by its words. That is enough for "Table lamp, 120.00". It is not for "Lamp
 * re-wiring, 60.00" (the item is a lamp, and none was sold), "Alta lamp with brass finish" (the brass costs more), "for the
 * house in Alta Road", or "double Alta lamp, 260.00" on a line of quantity 1. The words alone cannot settle these. The
 * price can, together with a few facts about an item that only the business knows.
 *
 * WHAT A BUSINESS SAYS OF AN ITEM (attributes of the catalog item; the settings tab "Goods on invoices", or an Identity Pack):
 *
 *   sold_new:                    what one new piece sells for, in the business's money; each is optional
 *     from: 100                    for less than this no new piece was sold: a part, or work on one
 *     with_work_from: 150          with a word of work on the line, a new piece was sold from this price on
 *     ask_from: 90                 work at this price or more is listed for a person
 *     pair_from: 250               from this price "double", "pair", or "set" is two pieces for one price
 *   only_with: [lamp, shade]     its name counts only beside one of these words: "Alta" is a town too
 *   on_line:                     what else a line of this item can hold
 *     - { says: [brass], not_before: [screw], unless: [painted], is: alta-lamp-brass }     it is that item then, with its own cost
 *     - { says: [dimmer], adds: dimmer, each: true }                 and this comes on top, for each piece or once
 *
 * HOW A LINE IS READ.
 *   1. The goods it names, as whole words in any spelling the catalog has. Not a street ("Alta Drive"), and not an old piece
 *      that is taken away ("remove the old Alta and install ...").
 *   2. A word of work on goods (WORK and the business's own), however it is hyphened: then no new goods were sold, unless the
 *      price says so (with_work_from). Installing and delivering are part of a sale, and "refurbished lamps" are goods.
 *      An item without prices is work only where the line is called so: "Table lamp repair", "Repair of a table lamp".
 *   3. Two priced items on one line are one of each when the price holds both. When it does not, the first counts, and a person
 *      looks.
 *   4. How many: the quantity; two for a pair at a pair's price; the number the words give, when the price can hold that many.
 *   5. What the line holds on top. Not after "no" or "without", not what the customer brings, and not what another priced line
 *      of the invoice sells by itself.
 * Work on goods is the service item the line names, or no item at all: it has no cost of new goods, and sells none.
 *
 * FROM WHEN. Nothing changes until the business names a month: `costs_from` for the costs in a commission, by the day an
 * invoice was paid (issued, while it is not), and `pieces_from` for every count of pieces and the pay per piece, by the day
 * that count goes by. An earlier month that is still open keeps its answers, and a locked month never moves. Until then the
 * settings tab shows what would change, and whoever pays by the piece sees both counts side by side (ZCC_Pieces_Check).
 *
 * WORK AT THE CUSTOMER'S PLACE. Whoever is paid by the piece is often paid for the work of the shop, and work of the same kind
 * done at the customer's place is paid another way. A business names the words that say so on a line (`site_words`: "on site"),
 * the kinds of piece it holds for (`site_items`), and the month it begins (`site_from`, by the day an invoice was paid). Such
 * pieces are still sold, and are in every count of what was sold; only the pay by the piece leaves them out (for_pay()), in the
 * plain reading and in the careful one.
 *
 * The Charts hub counts by the same rules (hub/zorderz_hub/adapters/goods.py): change neither alone. The rows `goods` in
 * tests/unit/support/sold-rule.json hold both to one answer.
 *
 * Words in, numbers out: no Ai, nothing stored, nothing kept from one month to the next.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-stated-count.php';
require_once __DIR__ . '/class-zcc-places.php';

class ZCC_Goods {

	const OPTION = 'zcc_goods';

	/** The attributes of an item that this class reads. */
	const PRICES    = 'sold_new';
	const ONLY_WITH = 'only_with';
	const ON_LINE   = 'on_line';

	/** The prices of PRICES => the short name they have here. */
	const PRICE_KEYS = [ 'from' => 'from', 'with_work_from' => 'with_work', 'ask_from' => 'ask', 'pair_from' => 'pair' ];

	const MAX_ROWS  = 20;
	const MAX_WORDS = 40;
	const MAX_ITEMS = 200;

	/** Work on goods that are there already, beside doing something again (ZCC_Stated_Count::AGAIN). Not "adjustable", not "fixed". */
	const WORK = 'repair(?:s|ed|ing)?|servic(?:e|es|ed|ing)|svc|adjust(?:s|ed|ing|ments?)?|maintenance|maintain(?:s|ed|ing)?|fix(?:es|ing)?|mend(?:s|ed|ing)?|clean(?:ed|ing)|tune[ -]?ups?|refurbish(?:es|ing|ment)?|recondition(?:s|ing)?';

	/** The same words where they are part of a sale. */
	const NO_WORK = '(?:free|includes?|including|incl\.?) (?:\w+ ){0,2}servic\w+|servic\w+ (?:included|plan|contract|agreement)|(?:repair|cleaning|service) (?:kits?|cloths?|instructions?|manual)';

	/** Before an item's name: the piece is an old one, or is taken away. */
	const AWAY = 'old|existing|remov(?:e|es|ed|ing|als?)|(?:take|takes|took|taking) (?:off|down|out|away)|dispos(?:e|es|ed|ing|al)|haul(?:s|ed|ing)?|get rid';

	/** Between those words and the name: anything that does not begin something else. */
	const UP_TO = '(?:(?! (?:new|and|with|install\w*|supply|supplies|put|add) )[^.,;:\/|+&()]){0,30}';

	/** After a name: it is a street or a place, and no item. */
	const STREET = 'alley|avenue|ave|beach|boulevard|blvd|circle|cir|court|ct|crescent|drive|dr|heights|highway|hwy|lane|ln|parkway|pkwy|place|pl|road|rd|springs|street|st|terrace|ter|trail|way';

	const DOUBLE = 'dbls?|dble|doubles?';
	const PAIR   = 'pairs?|sets?(?! of \d)|twins?';

	/** Who brings a thing: it is not on the bill. */
	const BROUGHT = '(?:will|to) (?:purchase|buy|bring|supply|provide)|(?:customer|client|owner)(?:\'?s)? (?:own|supplied|provided)|(?:supplied|provided|brought|bought) by (?:the )?(?:customer|client|owner)';

	/** Right before `site_words`: they speak of something else than the work ("approved on site"), or say that it was not there. */
	const NOT_SITE = '(?:not|no|never|without|approv\w*|sign\w*|measur\w*|quot\w*|agree\w*|paid|pay\w*|inspect\w*|estimat\w*|discuss\w*|confirm\w*)(?: (?!and |then )\pL+){0,2}';

	/** Right after them, the same: "in place of", "an on-site visit". */
	const NO_WORK_THERE = 'of|visits?|consult\w*|measur\w*|meetings?|inspect\w*|estimat\w*|appointments?|surveys?|quot\w*|approv\w*';

	/** What a person is told about a line: code => the sentence is in look_text(). */
	const LOOK = [ 'two_makes', 'one_of_two', 'like_new', 'number_and_price', 'two_numbers' ];

	/** 'costs' or 'pieces' => true or false: a what-if run reads with or without these rules, whatever the month. */
	public static $force = [];

	private static $settings = null;
	private static $names    = null;   // [ the catalog's version, patterns() ]
	private static $facts    = [];     // "version|item id" => its facts
	private static $keep     = null;   // [ the catalog's version, the names text() keeps ]

	public static function flush(): void {
		self::$settings = null;
		self::$names    = null;
		self::$facts    = [];
		self::$keep     = null;
	}

	/* ─────────────────────────── from when ─────────────────────────── */

	/** @return array{costs_from:string,pieces_from:string,free_pieces:string,work_words:string[],pair_words:string[],site_from:string,site_words:string[],site_items:string[]} */
	public static function settings(): array {
		if ( null === self::$settings ) {
			self::$settings = self::clean( function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [] );
		}
		return self::$settings;
	}

	/** Settings as they are kept. A month is "YYYY-MM"; '' is never. */
	public static function clean( $in ): array {
		$in    = is_array( $in ) ? $in : [];
		$month = static function ( $v ): string { return is_scalar( $v ) && preg_match( '/^\d{4}-(?:0[1-9]|1[0-2])$/', trim( (string) $v ) ) ? trim( (string) $v ) : ''; };
		return [
			'costs_from'  => $month( $in['costs_from'] ?? '' ),
			'pieces_from' => $month( $in['pieces_from'] ?? '' ),
			'free_pieces' => 'skip' === ( $in['free_pieces'] ?? '' ) ? 'skip' : 'count',
			'work_words'  => self::word_list( $in['work_words'] ?? [] ),
			'pair_words'  => self::word_list( $in['pair_words'] ?? [] ),
			'site_from'   => $month( $in['site_from'] ?? '' ),
			'site_words'  => self::word_list( $in['site_words'] ?? [] ),
			'site_items'  => array_slice( array_values( array_unique( array_filter( array_map( static function ( $id ) { return is_scalar( $id ) ? self::id( $id ) : ''; }, is_array( $in['site_items'] ?? null ) ? $in['site_items'] : [] ), 'strlen' ) ) ), 0, self::MAX_ITEMS ),
		];
	}

	/** A typed or packed list of words: small letters, single spaces, each once. */
	public static function word_list( $v ): array {
		$out = [];
		foreach ( is_array( $v ) ? $v : ( is_scalar( $v ) ? (array) preg_split( '/[,\n]/', (string) $v ) : [] ) as $w ) {
			$w = is_scalar( $w ) ? mb_substr( mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $w ) ) ), 0, 60 ) : '';
			if ( '' !== $w ) {
				$out[ $w ] = $w;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_WORDS );
	}

	/** Does what $what stands for ('costs', 'pieces', 'site') count for something of this day (Y-m-d)? */
	public static function applies( string $what, string $day ): bool {
		if ( isset( self::$force[ $what ] ) ) {
			return self::$force[ $what ];
		}
		$from = self::settings()[ $what . '_from' ];
		return '' !== $from && strlen( $day ) >= 7 && strcmp( substr( $day, 0, 7 ), $from ) >= 0;
	}

	/** The lines of an invoice, each marked to be read with care where that counts for this day. */
	public static function lines( array $inv, string $what, string $day ): array {
		$lines = (array) ( $inv['lines'] ?? [] );
		return self::applies( $what, $day ) ? self::with_care( $lines ) : $lines;
	}

	public static function with_care( array $lines ): array {
		return array_map( static function ( $l ) { return is_array( $l ) ? [ 'careful' => true ] + $l : $l; }, $lines );
	}

	/** Do pieces at no price count, in the careful reading? */
	public static function free_pieces_count(): bool {
		return 'skip' !== self::settings()['free_pieces'];
	}

	/* ─────────────────────────── what is known of an item ─────────────────────────── */

	/** @return array{from:float,with_work:?float,ask:?float,pair:?float,priced:bool,only_with:string[],on_line:array[]} */
	public static function facts( $item ): array {
		$k = self::version() . '|' . ( is_array( $item ) ? (string) ( $item['id'] ?? '' ) : '' );
		if ( ! isset( self::$facts[ $k ] ) ) {
			$at     = is_array( $item['attributes'] ?? null ) ? $item['attributes'] : [];
			$prices = self::clean_prices( $at[ self::PRICES ] ?? [] );
			self::$facts[ $k ] = [
				'from'      => $prices['from'] ?? 0.0,
				'with_work' => $prices['with_work_from'] ?? null,
				'ask'       => $prices['ask_from'] ?? null,
				'pair'      => $prices['pair_from'] ?? null,
				'priced'    => (bool) $prices,
				'only_with' => self::word_list( $at[ self::ONLY_WITH ] ?? [] ),
				'on_line'   => self::clean_rows( $at[ self::ON_LINE ] ?? [] ),
			];
		}
		return self::$facts[ $k ];
	}

	/** The prices of an item as they are kept: only those that are an amount above 0. */
	public static function clean_prices( $v ): array {
		$out = [];
		foreach ( array_keys( self::PRICE_KEYS ) as $k ) {
			if ( is_array( $v ) && is_numeric( $v[ $k ] ?? null ) && (float) $v[ $k ] > 0 && (float) $v[ $k ] <= 1000000 ) {
				$out[ $k ] = round( (float) $v[ $k ], 2 );
			}
		}
		return $out;
	}

	/** Rows of ON_LINE as they are kept. A row without words, or without an item, is left out. */
	public static function clean_rows( $rows ): array {
		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $r ) {
			$says = is_array( $r ) ? self::word_list( $r['says'] ?? [] ) : [];
			$to   = is_array( $r ) && ! empty( $r['adds'] ) ? 'adds' : 'is';
			$id   = is_array( $r ) && is_scalar( $r[ $to ] ?? null ) ? self::id( $r[ $to ] ) : '';
			if ( ! $says || '' === $id ) {
				continue;
			}
			$out[] = [ 'says' => $says, $to => $id ] + ( 'adds' === $to && ! empty( $r['each'] ) ? [ 'each' => true ] : [] )
				+ array_filter( [ 'not_before' => self::word_list( $r['not_before'] ?? [] ), 'unless' => self::word_list( $r['unless'] ?? [] ) ] );
		}
		return array_slice( $out, 0, self::MAX_ROWS );
	}

	private static function id( $v ): string {
		return class_exists( 'ZDZ_Item_Engine' ) ? (string) ZDZ_Item_Engine::slug( trim( (string) $v ) ) : sanitize_key( trim( (string) $v ) );
	}

	/** The items a line can name: id => item. */
	private static function items(): array {
		return function_exists( 'zcc_items' ) ? zcc_items() : ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [] );
	}

	private static function version(): int {
		return zcc_item_engine_version();
	}

	/* ─────────────────────────── at the customer's place ─────────────────────────── */

	/**
	 * ZCC_Classifier::classify_lines() for the pay by the piece: what was done at the customer's place, of the kinds that are paid
	 * another way there, sells no piece here.
	 *
	 * On a line with several kinds the words belong to the part of the text they stand in ("3 lamps, 2 shades on site": the
	 * shades). In a part that names none they belong to the kind before it, and at the end of the line to all of it. A line at
	 * no price that says so speaks for the priced lines of the same kind, unless another line at no price names it as well.
	 */
	public static function for_pay( array $lines ): array {
		$cls   = ZCC_Classifier::classify_lines( $lines );
		$kinds = array_flip( self::settings()['site_items'] );
		$words = str_replace( '[\s\-]+', '[\s\-\x{2010}-\x{2015}]*', self::any_of( self::settings()['site_words'] ) );   // "on site", "on-site", and "onsite"
		if ( ! $kinds || '' === $words ) {
			return $cls;
		}
		$there = [];   // line => [ item id => true ]
		$heads = [];   // item id => how many lines at no price name it
		$says  = [];   // item id => how many of them say that it was done there
		foreach ( $cls as $i => $c ) {
			$of          = array_values( array_filter( self::kinds_of( $c ), static function ( $id ) use ( $kinds ) { return isset( $kinds[ $id ] ); } ) );
			$there[ $i ] = $of ? array_flip( self::done_there( self::plain( self::text( $lines[ $i ] ) ), $words, $of, count( self::kinds_of( $c ) ) > 1 ) ) : [];
			if ( abs( (float) ( $lines[ $i ]['amount'] ?? 0 ) ) <= ZCC_Classifier::NO_MONEY ) {
				foreach ( $of as $id ) {
					$heads[ $id ] = ( $heads[ $id ] ?? 0 ) + 1;
					$says[ $id ]  = ( $says[ $id ] ?? 0 ) + ( isset( $there[ $i ][ $id ] ) ? 1 : 0 );
				}
			}
		}
		foreach ( $cls as $i => $c ) {
			$out = $there[ $i ];
			foreach ( abs( (float) ( $lines[ $i ]['amount'] ?? 0 ) ) > ZCC_Classifier::NO_MONEY ? self::kinds_of( $c ) : [] as $id ) {
				$out += 1 === ( $heads[ $id ] ?? 0 ) && 1 === $says[ $id ] ? [ $id => true ] : [];
			}
			$cls[ $i ] = $out ? self::without( $c, $out ) : $c;
		}
		return $cls;
	}

	/** The items a classified line counts, may count, or names, each once. */
	private static function kinds_of( array $c ): array {
		$parts = array_keys( (array) ( $c['parts'] ?? [] ) );
		return array_values( array_unique( array_filter( array_map( 'strval', array_merge( $parts ?: [ (string) ( $c['item_id'] ?? '' ) ], array_keys( (array) ( $c['also'] ?? [] ) ), (array) ( $c['unclear'] ?? [] ), [ (string) ( $c['names_item'] ?? '' ) ] ) ), 'strlen' ) ) );
	}

	/** Which of these items a text says were done at the customer's place. */
	private static function done_there( string $s, string $words, array $of, bool $several ): array {
		$is = static function ( string $part ) use ( $words ): bool {
			return self::says( (string) preg_replace( '/(?<![\pL\d])(?:' . self::NOT_SITE . '[\s-]+(?:' . $words . ')(?![\pL\d])|(?:' . $words . ')(?= (?:' . self::NO_WORK_THERE . ')(?!\pL)))/u', ' ', $part ), $words );
		};
		if ( ! $is( $s ) ) {
			return [];
		}
		if ( ! $several ) {
			return $of;
		}
		$parts = (array) preg_split( '/[,;|+&]| and |\. /u', $s );
		$last  = [];
		$out   = [];
		foreach ( $parts as $n => $part ) {
			$named = array_unique( array_column( self::named( ' ' . $part . ' ' ), 'id' ) );
			if ( $is( ' ' . $part . ' ' ) ) {
				$out = array_merge( $out, $named ?: ( $last && '' !== trim( implode( '', array_slice( $parts, $n + 1 ) ) ) ? $last : $of ) );
			}
			$last = $named ?: $last;
		}
		return array_values( array_intersect( $of, $out ) );
	}

	/** A classified line without these items; nothing is left of one that has no other. */
	private static function without( array $c, array $gone ): array {
		$parts = array_diff_key( (array) ( $c['parts'] ?? [] ), $gone );
		$also  = array_diff_key( (array) ( $c['also'] ?? [] ), $gone );
		if ( isset( $gone[ (string) ( $c['names_item'] ?? '' ) ] ) ) {
			$c['names_item'] = '';
		}
		if ( ! empty( $c['unclear'] ) ) {
			$c['unclear'] = array_values( array_filter( (array) $c['unclear'], static function ( $id ) use ( $gone ) { return ! isset( $gone[ (string) $id ] ); } ) );
			return $c['unclear'] ? $c : [ 'no_goods' => true ] + $c;
		}
		if ( empty( $c['parts'] ) && ! isset( $gone[ (string) ( $c['item_id'] ?? '' ) ] ) ) {
			return [ 'also' => $also ] + $c;
		}
		return $parts || $also ? [ 'parts' => $parts ?: $also, 'also' => $parts ? $also : [] ] + $c : [ 'no_goods' => true ] + $c;
	}

	/* ─────────────────────────── the words of a line ─────────────────────────── */

	/**
	 * The text a line is matched on: its name, and under it its text, once where both say the same. ZCC_Places takes the
	 * business's places out of the text, but not one that is the name of an item with `only_with`: such a name is settled here,
	 * by the words beside it.
	 */
	public static function text( array $line ): string {
		if ( null === self::$keep || self::$keep[0] !== self::version() ) {
			$keep = [];
			foreach ( self::items() as $item ) {
				$keep = self::facts( $item )['only_with'] ? array_merge( $keep, array_map( [ 'ZCC_Places', 'norm' ], self::called( $item ) ) ) : $keep;
			}
			self::$keep = [ self::version(), $keep ];
		}
		$name = trim( (string) ( $line['item_name'] ?? $line['desc_head'] ?? '' ) );
		$sub  = trim( (string) ( $line['desc_sub'] ?? '' ) );
		if ( '' === $name && '' === $sub ) {
			return ZCC_Places::neutralize( (string) ( $line['description'] ?? '' ), self::$keep[1] );
		}
		if ( self::plain( $name ) === self::plain( $sub ) ) {
			return $name;
		}
		return trim( $name . "\n" . ZCC_Places::neutralize( $sub, self::$keep[1] ) );
	}

	/** A line's words with a space at both ends, small letters, one spelling of the signs, and "re wire" as "re-wire". */
	private static function plain( string $s ): string {
		$s = mb_strtolower( mb_check_encoding( $s, 'UTF-8' ) ? $s : mb_convert_encoding( $s, 'UTF-8', 'ISO-8859-1' ) );
		$s = str_replace( [ '’', '‘', '“', '”', '×', '–', '—', "\u{00a0}", "\r" ], [ "'", "'", '"', '"', 'x', ' | ', ' | ', ' ', '' ], $s );
		$s = (string) preg_replace( [ '/\s*\n\s*/u', '/\s+/u' ], [ ' | ', ' ' ], $s );
		$s = (string) preg_replace_callback( '/(?<![\pL\d])re(?: ?- ?| )(\pL{3,})/u', static function ( $m ) {
			return preg_match( '/^(?:' . ZCC_Stated_Count::AGAIN . ')$/', 're' . $m[1] ) ? 're-' . $m[1] : $m[0];
		}, $s );
		return ' ' . trim( $s ) . ' ';
	}

	/** The names of an item as they are written in the catalog. */
	private static function called( array $item ): array {
		$out = [ (string) ( $item['display_name'] ?? $item['name'] ?? '' ) ];
		foreach ( (array) ( $item['aliases'] ?? [] ) as $a ) {
			$out[] = is_array( $a ) ? (string) ( $a['value'] ?? '' ) : ( is_scalar( $a ) ? (string) $a : '' );
		}
		return array_values( array_filter( array_map( static function ( $n ) { return trim( (string) preg_replace( '/[\s-]+/u', ' ', mb_strtolower( $n ) ) ); }, $out ), static function ( $n ) { return mb_strlen( $n ) > 1; } ) );
	}

	/** Every name of every item as a pattern, by its first word ('' for one that has other signs in it): rows of { item id, pattern }. */
	private static function patterns(): array {
		$v = self::version();
		if ( null === self::$names || self::$names[0] !== $v ) {
			$rows = [];
			foreach ( self::items() as $id => $item ) {
				$forms = [];
				foreach ( self::called( $item ) as $n ) {
					list( $one, $many ) = ZCC_Stated_Count::forms( $n );
					$forms              = array_merge( $forms, $one, $many );
				}
				foreach ( array_unique( $forms ) as $n ) {
					$first            = explode( ' ', $n )[0];
					$first            = preg_match( '/^[\pL\d]+$/u', $first ) ? $first : '';
					$rows[ $first ][] = [ (string) $id, '/(?<![\pL\d])' . str_replace( ' ', '[\s-]+', preg_quote( $n, '/' ) ) . '(?![\pL\d])/u' ];
				}
			}
			self::$names = [ $v, $rows ];
		}
		return self::$names[1];
	}

	/**
	 * The items a text names, in the order they stand: rows of { id, at, len }. A name inside a longer one is no name of its
	 * own. $only: ask about these items alone.
	 */
	private static function named( string $s, ?array $only = null ): array {
		$hits = [];
		$rows = self::patterns();
		foreach ( array_unique( (array) preg_split( '/[^\pL\d]+/u', $s ) ) as $first ) {   // the text has a space at both ends, so '' is among them
			foreach ( $rows[ $first ] ?? [] as list( $id, $re ) ) {
				if ( ( null === $only || isset( $only[ $id ] ) ) && preg_match_all( $re, $s, $m, PREG_OFFSET_CAPTURE ) ) {
					foreach ( $m[0] as $x ) {
						$hits[] = [ 'id' => $id, 'at' => $x[1], 'len' => strlen( $x[0] ) ];
					}
				}
			}
		}
		usort( $hits, static function ( $a, $b ) { return $b['len'] <=> $a['len'] ?: $a['at'] <=> $b['at'] ?: strcmp( $a['id'], $b['id'] ); } );
		$out = [];
		foreach ( $hits as $h ) {
			foreach ( $out as $o ) {
				if ( $h['at'] < $o['at'] + $o['len'] && $o['at'] < $h['at'] + $h['len'] ) {
					continue 2;
				}
			}
			$out[] = $h;
		}
		usort( $out, static function ( $a, $b ) { return $a['at'] <=> $b['at']; } );
		return $out;
	}

	/** Any of these words, in one or in several, a space standing for a hyphen as well, as a pattern; '' for none. */
	private static function any_of( array $words ): string {
		return ! $words ? '' : '(?:' . implode( '|', array_map( static function ( $w ) { return (string) preg_replace( '/(?:\\\\-|\s)+/', '[\s\-]+', preg_quote( str_replace( '-', ' ', $w ), '/' ) ); }, $words ) ) . ')(?:s|es)?';
	}

	private static function says( string $s, string $pattern ): bool {
		return '' !== $pattern && 1 === preg_match( '/(?<![\pL\d])(?:' . $pattern . ')(?![\pL\d])/u', $s );
	}

	private static function work_words(): string {
		$own  = self::any_of( self::settings()['work_words'] );
		$sold = array_map( static function ( $w ) { return preg_quote( (string) preg_replace( '/e$/', '', mb_strtolower( $w ) ), '/' ); }, ZCC_Reading::words( 'work_again' ) );
		$not  = ZCC_Stated_Count::SOLD_AGAIN . ( $sold ? '|(?:' . implode( '|', $sold ) . ')' . ZCC_Stated_Count::AGAIN_ENDS . '(?![\pL\d])' : '' );   // work done again that the business sells is a sale
		return ( '' !== $own ? $own . '|' : '' ) . '(?!' . $not . ')(?:' . ZCC_Stated_Count::AGAIN . ')|' . self::WORK;
	}

	/** Does the text, without the names in it, speak of work on goods? */
	private static function works( string $s, array $hits ): bool {
		foreach ( array_reverse( $hits ) as $h ) {
			$s = substr( $s, 0, $h['at'] ) . '@' . substr( $s, $h['at'] + $h['len'] );
		}
		$s = (string) preg_replace( '/(?<![\pL\d])(?:' . self::NO_WORK . ')(?![\pL\d])/u', ' ', $s );
		return self::says( $s, self::work_words() );
	}

	/* ─────────────────────────── one line ─────────────────────────── */

	/**
	 * What the careful reading makes of a priced line, or null when it adds nothing to what the catalog's match says.
	 *
	 * @param string $text The line's words, places taken out (text()).
	 * @param string $head The line's name alone.
	 * @param string $sub  The text under the name alone.
	 * @param array  $item The catalog's own match, or null.
	 * @return array|null { is: the item the line is now ('' none), new: bool, parts: item id => pieces (two makes),
	 *                      on: the goods that were worked on, look: a word of LOOK or '', works: it speaks of work }
	 */
	public static function read( string $text, string $head, string $sub, ?array $item, float $qty, float $amount ): ?array {
		$s     = self::plain( $text );
		$items = self::items();
		$sells = array_filter( $items, static function ( $i ) { return 'service' !== ( $i['type'] ?? '' ); } );
		$hits  = self::named( $s, $sells );
		$each  = $amount / max( 1.0, abs( $qty ) );
		$goods = [];   // the new goods it names, each once, in their order
		$there = [];   // the ones that are there already
		$gone  = [];   // names that are no item here: a street, or without the words they need
		$work  = self::work_words();
		foreach ( $hits as $h ) {
			$it = $items[ $h['id'] ] ?? null;
			$f  = self::facts( $it );
			if ( ! $f['priced'] && ! $f['only_with'] ) {
				continue;
			}
			$before = substr( $s, 0, $h['at'] );
			$after  = substr( $s, $h['at'] + $h['len'] );
			if ( self::is_a_place( $s, $before, $after, self::any_of( $f['only_with'] ) ) ) {
				$gone[ $h['id'] ] = true;
				continue;
			}
			if ( preg_match( '/(?<![\pL\d])(?:' . self::AWAY . ')(?![\pL\d])' . self::UP_TO . '$/u', $before ) ) {
				$there[ $h['id'] ] = true;
			} elseif ( $f['priced'] ) {
				$goods[ $h['id'] ] = ( $goods[ $h['id'] ] ?? false ) || ! preg_match( '/(?<![\pL\d])(?:' . $work . ')(?![\pL\d])' . self::UP_TO . '$/u', $before );   // worked on by itself?
			}
		}
		$gone   = array_diff_key( $gone, $goods, $there );
		$goods  = array_filter( $goods ) ?: $goods;   // "re-wire the Alta, new Brio lamp": the Brio is what is sold
		$id     = is_array( $item ) ? (string) $item['id'] : '';
		$works  = self::works( $s, $hits ) || ( is_array( $item ) && 'service' === ( $item['type'] ?? '' ) );
		$is     = static function ( string $id, array $more ) use ( $hits ): array { return $more + [ 'is' => $id, 'new' => true, 'parts' => [], 'on' => '', 'look' => '', 'works' => false ]; };
		if ( isset( $gone[ $id ] ) ) {
			// What the catalog matched is a street or a town here. What else does the line name?
			$other = array_values( array_filter( $hits, static function ( $h ) use ( $gone ) { return ! isset( $gone[ $h['id'] ] ); } ) );
			usort( $other, static function ( $a, $b ) { return $b['len'] <=> $a['len']; } );
			$id   = $other ? $other[0]['id'] : '';
			$item = $items[ $id ] ?? null;
			$was  = true;
		}
		if ( $goods ) {
			$ids = array_map( 'strval', array_keys( $goods ) );
			$min = array_map( static function ( $g ) use ( $items, $works ) { $f = self::facts( $items[ $g ] ); return $works ? ( $f['with_work'] ?? INF ) : $f['from']; }, $ids );
			// "Rewiring, 3 Alta lamps" is work on three, and its price is for the three.
			$n = $works && abs( abs( $qty ) - 1.0 ) < 0.0001 ? max( 1, self::number_before( $s, $ids[0], self::facts( $items[ $ids[0] ] )['only_with'] ) ) : 1;
			if ( $each / $n >= $min[0] - 0.005 ) {
				if ( 1 === count( $ids ) ) {
					return $is( $ids[0], [ 'works' => $works ] );
				}
				return $each >= array_sum( $min ) - 0.005 && min( $min ) > 0
					? $is( $ids[0], [ 'parts' => array_fill_keys( $ids, max( 1.0, abs( $qty ) ) ), 'look' => 'two_makes', 'works' => $works ] )
					: $is( $ids[0], [ 'look' => 'one_of_two', 'works' => $works ] );
			}
			if ( '' === $id || isset( $goods[ $id ] ) || isset( $there[ $id ] ) || 'service' === ( $item['type'] ?? '' ) ) {
				return self::work_on( $s, $ids[0], $works, $each / $n, $items );
			}   // else the line is about something else for one of them ("Handle for an Alta lamp")
		}
		if ( isset( $there[ $id ] ) ) {
			return self::work_on( $s, $id, true, $each, $items );
		}
		if ( is_array( $item ) && 'service' !== ( $item['type'] ?? '' ) && ! self::facts( $item )['priced'] && $works && self::called_after_work( $s, $head, $sub, $sells ) ) {
			return self::work_on( $s, $id, true, $each, $items );
		}
		return isset( $was ) ? $is( $id, [ 'new' => is_array( $item ) && 'service' !== ( $item['type'] ?? '' ) ] ) : null;
	}

	/**
	 * Is a name no item where it stands: a street, or, when it needs other words beside it ($with), without them or after
	 * "in" and "near"?
	 */
	private static function is_a_place( string $s, string $before, string $after, string $with ): bool {
		if ( preg_match( '/^ (?:' . self::STREET . ')(?![\pL\d])/u', $after ) ) {
			return true;
		}
		if ( '' === $with || preg_match( '/^ (?:with |w\/|(?:' . $with . ')(?![\pL\d]))/u', $after ) ) {
			return false;
		}
		return ! self::says( $s, $with ) || preg_match( '/ (?:in|near|at|location) (?:: |\| )*$/u', $before );
	}

	/** Goods that are there already: the service the line names, or no item. */
	private static function work_on( string $s, string $on, bool $works, float $each, array $items ): array {
		$f        = self::facts( $items[ $on ] ?? null );
		$services = array_filter( $items, static function ( $i ) { return 'service' === ( $i['type'] ?? '' ); } );
		$hits     = $services ? self::named( $s, $services ) : [];
		usort( $hits, static function ( $a, $b ) { return $b['len'] <=> $a['len']; } );
		$ask = $f['ask'] ?? ( null === $f['with_work'] && $f['from'] > 0 ? $f['from'] : null );
		return [ 'is' => $hits ? $hits[0]['id'] : '', 'new' => false, 'parts' => [], 'on' => $on, 'look' => $works && null !== $ask && $each >= $ask - 0.005 ? 'like_new' : '', 'works' => $works ];
	}

	/** Is a line called after work: the work stands in its name, or begins the text? Not when it says that it supplies something. */
	private static function called_after_work( string $s, string $head, string $sub, array $sells ): bool {
		if ( self::says( $s, ZCC_Stated_Count::SELLS ) ) {
			return false;
		}
		$name = self::plain( '' !== trim( $head ) ? $head : $s );
		return self::works( $name, self::named( $name, $sells ) ) || preg_match( '/^[^\pL]*(?:' . self::work_words() . ')(?![\pL\d])/u', self::plain( $sub ) );
	}

	/**
	 * How many new pieces of an item, when the price has a word in it: { pieces, a word of LOOK or '' }.
	 *
	 * @param float $said What the quantity and the number in the words come to (ZCC_Classifier::pieces()).
	 */
	public static function how_many( string $text, array $item, bool $works, float $qty, float $amount, float $said ): array {
		$f    = self::facts( $item );
		$q    = abs( $qty );
		$one  = abs( $q - 1.0 ) < 0.0001;
		$each = $amount / max( 1.0, $q );
		$min  = $works ? (float) $f['with_work'] : $f['from'];
		$s    = self::plain( $text );
		$fits = static function ( float $n ) use ( $each, $min ): bool { return $min <= 0 || $each / $n >= $min - 0.005; };
		if ( null !== $f['pair'] && $q > 0 ) {
			$own  = self::any_of( self::settings()['pair_words'] );
			$two  = self::DOUBLE . '|' . self::PAIR . ( '' !== $own ? '|' . $own : '' );
			if ( $one && self::says( $s, 'triples?' ) && $fits( 3 ) ) {
				return [ 3.0, '' ];
			}
			if ( self::says( $s, $two ) && $each >= $f['pair'] - 0.005 ) {
				return [ 2 * $q, '' ];
			}
			// "For a double desk" says where it goes, and "single" that it is one.
			$it = (string) preg_replace( '/(?<![\pL\d])(?:for|on|in|over|into|at) (?:[\pL\'-]+ ){0,2}(?:' . self::DOUBLE . ')(?![\pL\d])/u', ' ', $s );
			if ( $one && $min <= 0 && $said < 2 && self::says( $it, self::DOUBLE ) && ! self::says( $s, 'singles?' ) ) {
				return [ 2.0, '' ];   // nothing speaks against the words
			}
			if ( self::says( $s, $two ) && ! $one ) {
				return [ $said, '' ];
			}
		}
		if ( ! $one ) {
			return [ $said, '' ];
		}
		if ( $said > 1 ) {
			return $fits( $said ) ? [ $said, '' ] : [ 1.0, 'number_and_price' ];
		}
		if ( $min > 0 ) {
			$n = self::number_before( $s, (string) $item['id'], $f['only_with'] );
			if ( $n > 1 && $fits( $n ) ) {
				return [ (float) $n, '' ];
			}
		}
		return [ $said, '' ];
	}

	/** "5 new white Alta": a number, words that describe, and the item's name, in one or in several. 0: none. */
	private static function number_before( string $s, string $id, array $beside ): int {
		foreach ( self::named( $s ) as $h ) {
			if ( $h['id'] !== $id || ! preg_match( '/(?<![\pL\d.,\/$#x-])(\d{1,2}|' . implode( '|', array_keys( ZCC_Stated_Count::NUMBERS ) ) . ') ((?:[\pL-]+ ){0,4})$/u', substr( $s, 0, $h['at'] ), $m ) ) {
				continue;
			}
			foreach ( explode( ' ', trim( $m[2] ) ) as $w ) {
				if ( '' !== $w && ! ZCC_Stated_Count::describes( $w ) && ! in_array( $w, ZCC_Stated_Count::NEUTRAL, true ) && ! in_array( $w, $beside, true ) ) {
					continue 2;
				}
			}
			return ZCC_Stated_Count::NUMBERS[ $m[1] ] ?? (int) $m[1];
		}
		return 0;
	}

	/**
	 * What a line of this item holds beside it: { the item it is then, [ item id => pieces ] on top }.
	 *
	 * @param bool $new New goods: a word of work before the thing speaks of other goods then ("re-wire the hall with a dimmer").
	 */
	public static function on_top( string $text, array $item, bool $new, float $n ): array {
		$rows = self::facts( $item )['on_line'];
		$out  = [ 'is' => (string) $item['id'], 'also' => [] ];
		if ( ! $rows ) {
			return $out;
		}
		$s       = self::plain( $text );
		$brought = self::says( $s, self::BROUGHT );
		$words   = [];
		foreach ( $rows as $i => $r ) {
			foreach ( $r['says'] as $w ) {
				$words[] = [ $i, $w ];
			}
		}
		usort( $words, static function ( $a, $b ) { return strlen( $b[1] ) <=> strlen( $a[1] ) ?: $a[0] <=> $b[0]; } );   // "extra large" before "large"
		$fits = [];
		foreach ( $words as list( $i, $w ) ) {
			$r = $rows[ $i ];
			if ( isset( $fits[ $i ] ) || ( isset( $r['adds'] ) && $brought ) || ( isset( $r['unless'] ) && self::says( $s, self::any_of( $r['unless'] ) ) ) ) {
				continue;
			}
			$stop = isset( $r['not_before'] ) ? '(?! (?:[\pL\d-]+ )?' . self::any_of( $r['not_before'] ) . '(?![\pL\d]))' : '';
			if ( ! preg_match_all( '/(?<![\pL\d-])' . self::any_of( [ $w ] ) . '(?![\pL\d])' . $stop . '/u', $s, $m, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( array_reverse( $m[0] ) as $x ) {
				$before = substr( $s, 0, $x[1] );
				if ( preg_match( '/(?<![\pL\d])(?:no|not|without|w\/o) (?:the |a |an |any )?$/u', $before )
					|| ( $new && isset( $r['adds'] ) && preg_match( '/(?<![\pL\d])(?:' . self::work_words() . ')(?![\pL\d])[^.,;:\/|+&()]{0,40}$/u', $before ) ) ) {
					continue;
				}
				$fits[ $i ] = true;
				$s          = $before . str_repeat( '~', strlen( $x[0] ) ) . substr( $s, $x[1] + strlen( $x[0] ) );
			}
		}
		foreach ( array_keys( $rows ) as $i ) {
			if ( ! isset( $fits[ $i ] ) ) {
				continue;
			}
			$to = (string) ( $rows[ $i ]['adds'] ?? $rows[ $i ]['is'] );
			if ( ! is_array( zcc_item_get( $to ) ) ) {
				continue;   // a row that names an item the catalog does not have does nothing
			}
			if ( isset( $rows[ $i ]['adds'] ) ) {
				$out['also'][ $to ] = ( $out['also'][ $to ] ?? 0 ) + ( empty( $rows[ $i ]['each'] ) ? 1 : $n );
			} elseif ( (string) $item['id'] === $out['is'] ) {
				$out['is'] = $to;
			}
		}
		return $out;
	}

	/** Is a line only a tip: nothing but the word, an amount, a salesperson's code, and for whom? */
	public static function is_only_a_tip( string $text ): bool {
		if ( strlen( $text ) > 120 || false === stripos( $text, 'tip' ) && false === stripos( $text, 'gratuit' ) ) {
			return false;
		}
		$s = (string) preg_replace( [ '/\p{Sc} ?\d[\d.,]*|\d[\d.,]* ?(?:\p{Sc}|%)/u', '/\( ?\pL{1,4}(?: ?[\/,&+] ?\pL{1,4})* ?\)/u', '/[^\pL\d\'-]+/u' ], ' ', self::plain( $text ) );
		return 1 === preg_match( '/^[ -]*(?:(?:misc|miscellaneous|other|extra|additional|cash|a|the|your|our|customer|client|generous|added|includes?|plus) [ -]*)*(?:tips?|gratuit(?:y|ies)) [ -]*(?:(?:added|included|left|given|received|thank|you|thanks) [ -]*)*(?:(?:for|to|from) (?:[\pL\'-]+ ){1,5})?$/u', $s );
	}

	/** What a person is told about a line that was read with care. */
	public static function look_text( string $look, array $names ): string {
		$name = implode( ', ', array_map( static function ( $id ) { return (string) ( zcc_item_get( (string) $id )['display_name'] ?? $id ); }, array_filter( $names, 'strlen' ) ) );
		switch ( $look ) {
			case 'two_makes':
				/* translators: %s: names of items */
				return sprintf( __( 'This line names several items (%s). One of each was counted. Check how many were sold.', 'zorderz' ), $name );
			case 'one_of_two':
				/* translators: %s: an item */
				return sprintf( __( 'This line names several items, and its price is no more than one of them sells for. One was counted (%s). Check which one was sold.', 'zorderz' ), $name );
			case 'like_new':
				/* translators: %s: an item */
				return sprintf( __( 'This line reads as work on goods that are there already (%s), so no cost of new goods was taken off. Its price is what a new one sells for. Check whether one was sold.', 'zorderz' ), $name );
			case 'number_and_price':
				/* translators: %s: an item */
				return sprintf( __( 'This line says a number of pieces that its price cannot hold (%s). One was counted. Check how many were sold.', 'zorderz' ), $name );
			case 'two_numbers':
				return __( 'The words of this line and its quantity say different numbers. The quantity was counted. Check how many were sold.', 'zorderz' );
		}
		return '';
	}
}
