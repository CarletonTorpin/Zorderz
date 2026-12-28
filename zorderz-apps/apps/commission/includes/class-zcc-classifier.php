<?php
/**
 * ZCC_Classifier — invoice line classifier.
 *
 * The products (names, brands, model numbers) are in the Item Engine, where the
 * business keeps them. How a line is read:
 *
 *   1. LEDGER KINDS first. A line that is money-but-not-a-sale (discount, card
 *      fee, refund, gratuity, pass-through) is a Ledger Entry, classified by
 *      ZDZ_Compensation::classify_ledger_kind(), which also holds what no
 *      setting can change (a refund is never commissionable).
 *
 *   2. PRODUCT lines are classified through the Item Engine
 *      (zdz_item_classify / zdz_item_match). The result is an ITEM ID. No
 *      match returns '' ⇒ 'unknown', which the
 *      calc engine books at $0 COGS and (for a priced line) flags for review.
 *
 *   3. A line the Item Engine cannot place may carry a PERSON-CONFIRMED mapping
 *      (ZCC_Line_Map): an administrator confirmed which item it is, often from an
 *      Ai proposal (ZCC_Ai). Only a confirmed mapping is read here; a proposal
 *      never is.
 *
 *   4. QUANTITY comes from the line text ("(4) …") times the invoice quantity — a
 *      Core count-extraction step with a unit-word rejection list so "(12x24)" /
 *      "(50%)" / "($600)" never read as a count. Fractions are kept (2.5 is 2.5).
 *      On a line of quantity 1 a number in the words counts too ("6 x custom table
 *      lamps"), and a line may list several items, each with its own number
 *      (ZCC_Stated_Count). A line whose words can be read two ways is counted as
 *      nothing and listed for a person.
 *
 *   5. THE WHOLE JOB can make an item another one: an item's rules (ZCC_Job_Rules) are read once every line of the invoice
 *      is known. A line read by itself has only its own words to go by.
 *
 *   6. WITH CARE: from the month a business names, the price and a few facts about an item settle what the words leave open:
 *      new goods or work on old ones, a pair for one price, what a line holds on top (ZCC_Goods). Such an answer is never
 *      kept by the words alone, so the same words in an earlier month keep theirs.
 *
 *   7. HOW MANY WERE SOLD is asked of a whole invoice (invoice_units()): the one rule
 *      behind every count, the pay per piece and the home tiles. The Charts hub's own
 *      import counts by the same rule and the same words (stated_count.py, count_units());
 *      tests/unit/support/sold-rule.json holds both sides to one answer.
 *
 * Before any of it, the business's place names are taken out of the line's
 * sub-text (ZCC_Places), so a town is never read as a product, and a priced
 * line whose billing item is the location marker is booked as a location:
 * billed, never a product, never a cost.
 *
 * Deterministic: same description, same sign of the amount ⇒ same classification,
 * cached by those + Item Engine version + mapping version, so editing the
 * catalog or confirming a mapping self-invalidates. No Ai in this path.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-stated-count.php';   // the numbers in a line's words
require_once __DIR__ . '/class-zcc-job-rules.php';      // an item that is another one when the job says so
require_once __DIR__ . '/class-zcc-goods.php';          // new goods, or work on goods that are there

class ZCC_Classifier {

	/** Request-level classification cache: "desc|iev" => result. */
	private static $cache = [];

	/** What the words of a line said, by the line and the catalog it was read with; the same lines are counted for a year and each of its months. */
	private static $words = [];

	/** @var array<string,string>|null The names of the kinds of goods, once a request. */
	private static $kinds = null;
	const WORDS_KEPT      = 20000;

	/** Tokens inside "(…)" that mean the parenthetical is NOT a unit count. */
	const UNIT_WORD_REJECTS = [ 'in', 'inch', 'inches', 'ft', 'foot', 'feet', 'cm', 'mm', 'by', 'gauge', 'x' ];

	/** Below this an amount is no amount. */
	const NO_MONEY = 0.005;

	/** A line at no price whose pieces come on top of the ones that are sold: never the heading of the line below. */
	const EXTRA = '/\b(?:free|no[ -]charge|n\/c|no[ -]cost|without charge|complimentary|on the house|warranty|goodwill|courtesy|bonus|gift|gratis|samples?|spares?|extras?|replaced|replacements?)\b/i';

	/** A count of pieces is given with at most this many decimals. */
	const UNIT_PLACES = 2;

	/** Forget the request-level cache (after a catalog or mapping change; between tests). */
	public static function flush(): void {
		self::$cache = [];
		self::$words = [];
		self::$kinds = null;
		ZCC_Goods::flush();
	}

	/** What a kind of goods is called, by the short name the catalog keeps for it. */
	public static function kind_name( string $slug ): string {
		self::$kinds = self::$kinds ?? ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'subtypes' ) ? array_column( (array) ZDZ_Item_Engine::subtypes(), 'label', 'slug' ) : [] );
		return (string) ( self::$kinds[ $slug ] ?? $slug );
	}

	/**
	 * Classify an array of lines. Returns classifications indexed by position.
	 *
	 * `quantity` is how many pieces the line speaks of, never below 0 and never a sign: 0 for a quantity of 0. Whether
	 * they were sold, taken back or only named is invoice_units()'s to say. A ledger line that names a catalog item as
	 * well carries it as `names_item`. Only on lines of an item, and only when so:
	 *   said     the words say how many
	 *   parts    [ item id => pieces ]: the line lists several items; item_id is the one whose name is longest
	 *   unclear  [ item ids ]: the words can be read two ways, so `quantity` is the billed one and counts nothing
	 * And what with_care() adds, on lines that are marked `careful` (ZCC_Goods::lines()).
	 *
	 * The lines of one invoice are read together, because a line with work in it can bill the work on what another line sells.
	 * Beside a priced line that only sells the item, "Supply and install 3 table lamps" counts as billed, and "3 table lamps,
	 * installed" is for a person. Two such lines are two sales. And a line that is called after the work and supplies nothing
	 * ("Table lamp installation") is for a person beside any line that sells the item, whatever its quantity.
	 *
	 * @param array $lines [ { description, qty, amount }, ... ]
	 * @return array [ { item_id, subtype, category, quantity, confidence,
	 *                  non_commissionable, counts_toward_revenue, ledger_kind,
	 *                  unit_noun_singular, unit_noun_plural, notes }, ... ]
	 */
	public static function classify_lines( array $lines ): array {
		$out = [];
		foreach ( $lines as $i => $line ) {
			$out[ $i ] = self::classify_line( $line );
		}
		$out   = self::not_twice( $lines, ZCC_Job_Rules::apply( $lines, $out ) );
		$jobs  = array_filter( $out, static function ( $c ) { return 2 === ( $c['job'] ?? 0 ); } );   // the bill for the work itself
		$works = array_filter( $out, static function ( $c ) { return isset( $c['job'] ) || isset( $c['work_billed'] ) || isset( $c['work_after'] ); } );
		$was   = $out;
		$sold  = static function ( int $i, array $but ) use ( $lines, $was ): bool {   // does another priced line sell the item of line $i, one that is not in $but?
			$id = $was[ $i ]['item_id'];
			foreach ( (float) ( $lines[ $i ]['amount'] ?? 0 ) > self::NO_MONEY ? $lines : [] as $j => $line ) {
				if ( $j !== $i && ! isset( $but[ $j ] ) && ! isset( $was[ $j ]['unclear'] ) && $was[ $j ]['quantity'] > 0 && (float) ( $line['amount'] ?? 0 ) > self::NO_MONEY
					&& ( $was[ $j ]['item_id'] === $id || isset( $was[ $j ]['parts'][ $id ] ) ) ) {
					return true;
				}
			}
			return false;
		};
		foreach ( $works as $i => $c ) {
			unset( $out[ $i ]['job'], $out[ $i ]['billed'], $out[ $i ]['work_billed'], $out[ $i ]['work_after'] );
			if ( ! isset( $c['unclear'] ) && $sold( $i, isset( $jobs[ $i ] ) ? $jobs : $works ) ) {
				$out[ $i ] = ( isset( $c['job'] ) || isset( $c['work_after'] ) ? [ 'unclear' => [ $c['item_id'] ] ] : [] ) + [ 'quantity' => $c['billed'] ] + $out[ $i ];
			}
		}
		ksort( $out );
		return $out;
	}

	/** What a line holds on top of its item is not counted there when another priced line of the invoice sells it by itself. */
	private static function not_twice( array $lines, array $cls ): array {
		foreach ( array_filter( array_column( array_map( static function ( $i, $c ) { return [ $i, $c['also'] ?? [] ]; }, array_keys( $cls ), $cls ), 1, 0 ) ) as $i => $also ) {
			foreach ( $cls as $j => $c ) {
				if ( $j !== $i && (float) ( $lines[ $j ]['amount'] ?? 0 ) > self::NO_MONEY && ( $c['quantity'] ?? 0 ) > 0 ) {
					$also = array_diff_key( $also, [ (string) ( $c['item_id'] ?? '' ) => 1 ] + (array) ( $c['parts'] ?? [] ) );
				}
			}
			$cls[ $i ]['also'] = $also;
		}
		return $cls;
	}

	/** Classify one line. */
	public static function classify_line( array $line ): array {
		$desc   = trim( (string) ( $line['description'] ?? '' ) );
		$qty    = self::stated_quantity( $line );
		$amount = isset( $line['amount'] ) ? (float) $line['amount'] : null;
		$name   = trim( (string) ( $line['desc_head'] ?? $line['item_name'] ?? '' ) );

		// A priced line whose billing item is the location marker: billed, no product, no cost.
		if ( ! empty( $line['is_location'] ) ) {
			return [
				'item_id'               => '',
				'subtype'               => '',
				'category'              => 'location',
				'ledger_kind'           => '',
				'quantity'              => 1,
				'confidence'            => 1.0,
				'non_commissionable'    => false,
				'counts_toward_revenue' => true,
				'sign'                  => 'positive',
				'unit_noun_singular'    => '',
				'unit_noun_plural'      => '',
				'notes'                 => 'Location line (non-product).',
				'classified_by'         => 'location',
				'is_location'           => true,
			];
		}

		$careful = ! empty( $line['careful'] ) && null !== $amount && $amount > self::NO_MONEY && $qty > 0.0001;   // what a price can settle (ZCC_Goods)
		$words   = class_exists( 'ZCC_Places' ) ? ZCC_Places::line_text( $line ) : $desc;
		$line    = self::prices_as_money( $line );   // from here on the words are read for numbers
		$desc    = trim( (string) ( $line['description'] ?? '' ) );
		$text    = $careful ? ZCC_Goods::text( $line ) : $words;
		$sign = null === $amount ? '?' : ( $amount < -self::NO_MONEY ? '-' : ( $amount > self::NO_MONEY ? '+' : '0' ) );
		$key  = md5( strtolower( $text . "\n" . $name ) ) . $sign . '|' . zcc_item_engine_version() . '|' . ( class_exists( 'ZCC_Line_Map' ) ? ZCC_Line_Map::version() : 0 );
		if ( ! $careful && isset( self::$cache[ $key ] ) ) {   // by the words alone: a careful answer goes by the price as well
			$c = self::$cache[ $key ];
			return self::plain( $line, $desc, $qty, $c );
		}
		$desc_for_match = $text;

		// ── 1. Ledger kind (non-sale money) ──
		$ledger = class_exists( 'ZDZ_Compensation' ) ? ZDZ_Compensation::classify_ledger_kind( $desc_for_match, $amount, $name ) : null;
		if ( null === $ledger && $careful && class_exists( 'ZDZ_Compensation' ) && ZCC_Goods::is_only_a_tip( $desc_for_match ) ) {
			$tip = self::ledger_result( [ 'kind' => 'gratuity', 'def' => ZDZ_Compensation::ledger_kinds()['gratuity'], 'alias' => 'tip' ], $desc_for_match );
			if ( '' === $tip['names_item'] ) {
				return $tip;
			}
		}
		if ( $ledger !== null ) {
			self::$cache[ $key ] = self::ledger_result( $ledger, $desc_for_match );
			return [ 'quantity' => self::effective_quantity( $desc, $qty ) ] + self::$cache[ $key ];
		}

		// ── 2. Product line via the Item Engine, or a mapping a person confirmed ──
		list( $item_id, $item, $by ) = self::item_of( $desc_for_match );

		$goods = $careful ? ZCC_Goods::read( $desc_for_match, (string) ( $line['desc_head'] ?? $name ), (string) ( $line['desc_sub'] ?? '' ), $item_id !== '' && is_array( $item ) ? [ 'id' => $item_id ] + $item : null, $qty, $amount ) : null;
		if ( $goods ) {
			return self::with_care( $line, $desc, $desc_for_match, $qty, $amount, $goods );
		}

		if ( $item_id !== '' && is_array( $item ) ) {
			$result = self::item_result( $item_id, $item, $by, $qty );
			if ( $careful ) {
				return self::on_top( $line, $desc, $desc_for_match, $qty, $amount, $result, false );
			}
			self::$cache[ $key ] = $result;
			return self::plain( $line, $desc, $qty, $result );
		}

		// ── 2c. "Discount" at no price: no amount says which way it goes, and no item is named ──
		if ( '0' === $sign && class_exists( 'ZDZ_Compensation' ) ) {
			$ledger = ZDZ_Compensation::classify_ledger_kind( $desc_for_match, null, $name );
			if ( $ledger !== null ) {
				self::$cache[ $key ] = self::ledger_result( $ledger, $desc_for_match );
				return [ 'quantity' => self::effective_quantity( $desc, $qty ) ] + self::$cache[ $key ];
			}
		}

		// ── 3. Unknown — neutral degrade (empty catalog or no match) ──
		// Do not cache the "unknown" result: adding the item to the catalog should
		// make the very next classification succeed without a manual cache clear.
		return self::unknown( $desc, $qty );
	}

	/** A line the catalog has no word for: billed, no product, and listed for a person. */
	private static function unknown( string $desc, float $qty ): array {
		return [
			'item_id'                  => '',
			'subtype'                  => '',
			'category'                 => 'unknown',
			'ledger_kind'              => '',
			'quantity'                 => self::effective_quantity( $desc, $qty ),
			'confidence'               => 0.0,
			'non_commissionable'       => false,
			'counts_toward_revenue'    => true,
			'sign'                     => 'positive',
			'unit_noun_singular'       => '',
			'unit_noun_plural'         => '',
			'notes'                    => 'No catalog match: flagged for review.',
			'classified_by'            => 'fallback',
			'needs_review'             => true,
		];
	}

	/** A line of this item, before its pieces are read. */
	private static function item_result( string $item_id, array $item, string $by, float $qty ): array {
		$attrs = is_array( $item['attributes'] ?? null ) ? $item['attributes'] : [];
		return [
			'item_id'               => $item_id,
			'subtype'               => (string) ( $item['subtype'] ?? '' ),
			'category'              => (string) ( $item['subtype'] ?? $item['type'] ?? 'product' ),
			'ledger_kind'           => '',
			'quantity'              => $qty,
			'confidence'            => 0.9,
			'non_commissionable'    => ! empty( $attrs['non_commissionable'] ),
			'counts_toward_revenue' => true,
			'sign'                  => 'positive',
			'unit_noun_singular'    => (string) ( $item['unit_noun_singular'] ?? '' ),
			'unit_noun_plural'      => (string) ( $item['unit_noun_plural'] ?? '' ),
			'notes'                 => '',
			'classified_by'         => $by,
		];
	}

	/**
	 * A priced line as ZCC_Goods read it. Beside what classify_lines() says of a line it can carry:
	 *   worked_on  the goods that are there already; with no item_id the line sells nothing, and nothing is missing (`no_goods`)
	 *   also       [ item id => pieces ] on top of the item, each with its own cost
	 *   look       a word of ZCC_Goods::LOOK: a person looks, and look_at the items it is about
	 */
	private static function with_care( array $line, string $desc, string $text, float $qty, float $amount, array $goods ): array {
		$look = '' !== $goods['look'] ? [ 'look' => $goods['look'], 'look_at' => $goods['parts'] ? array_keys( $goods['parts'] ) : [ $goods['on'] ?: $goods['is'] ] ] : [];
		$item = '' !== $goods['is'] ? zcc_item_get( $goods['is'] ) : null;
		$on   = '' !== $goods['on'] ? zcc_item_get( $goods['on'] ) : null;
		if ( ! is_array( $item ) ) {
			return ! is_array( $on ) ? self::unknown( $desc, $qty ) : $look + [
				'item_id' => '', 'subtype' => '', 'category' => 'service', 'quantity' => self::effective_quantity( $desc, $qty ), 'confidence' => 0.9, 'classified_by' => 'goods',
				'unit_noun_singular' => '', 'unit_noun_plural' => '', 'no_goods' => true, 'worked_on' => $goods['on'],
			] + self::item_result( $goods['on'], $on, 'goods', $qty );
		}
		$result = $look + ( is_array( $on ) ? [ 'worked_on' => $goods['on'] ] : [] ) + self::item_result( $goods['is'], $item, 'item_engine', $qty );
		if ( $goods['parts'] ) {
			$parts = array_map( [ __CLASS__, 'units_number' ], $goods['parts'] );
			return [ 'quantity' => array_sum( $parts ), 'parts' => $parts ] + $result;
		}
		return self::on_top( $line, $desc, $text, $qty, $amount, $result, $goods['new'], $goods['works'] );
	}

	/** The pieces of a carefully read line of one item, and what it holds on top of them. */
	private static function on_top( array $line, string $desc, string $text, float $qty, float $amount, array $result, bool $new, bool $works = false ): array {
		$pieces = self::pieces( $line, $desc, $qty, $result );
		$item   = zcc_item_get( $result['item_id'] );
		if ( ! empty( $pieces['unclear'] ) || ! empty( $pieces['parts'] ) || ! is_array( $item ) ) {
			return $pieces + $result;
		}
		$item = [ 'id' => $result['item_id'] ] + $item;
		if ( $new ) {
			list( $n, $look )   = ZCC_Goods::how_many( $text, $item, $works, $qty, $amount, (float) $pieces['quantity'] );
			$pieces['quantity'] = self::units_number( $n );
			$pieces            += '' !== $look && empty( $result['look'] ) ? [ 'look' => $look, 'look_at' => [ $result['item_id'] ] ] : [];
		}
		if ( empty( $result['look'] ) && empty( $pieces['look'] ) && self::two_numbers( $line, $desc, $qty, $result ) ) {
			$pieces += [ 'look' => 'two_numbers', 'look_at' => [ $result['item_id'] ] ];
		}
		$top = ZCC_Goods::on_top( $text, $item, $new, (float) $pieces['quantity'] );
		if ( $top['is'] !== $result['item_id'] ) {
			$result = array_diff_key( self::item_result( $top['is'], zcc_item_get( $top['is'] ), $result['classified_by'], $qty ), [ 'quantity' => 1 ] ) + $result;
		}
		return $pieces + ( $top['also'] ? [ 'also' => array_map( [ __CLASS__, 'units_number' ], $top['also'] ) ] : [] ) + $result;
	}

	/** A line that is not read with care, of one item: its pieces, and whether its words and its quantity say two numbers. */
	private static function plain( array $line, string $desc, float $qty, array $result ): array {
		$pieces = self::pieces( $line, $desc, $qty, $result );
		if ( (float) ( $line['amount'] ?? 0 ) > self::NO_MONEY && 'item_engine' === $result['classified_by'] && empty( $pieces['unclear'] ) && empty( $pieces['parts'] ) && self::two_numbers( $line, $desc, $qty, $result ) ) {
			$pieces += [ 'look' => 'two_numbers', 'look_at' => [ $result['item_id'] ] ];
		}
		return $pieces + $result;
	}

	/** "14 table lamps" with a quantity of 12: both are above one, and they differ. */
	private static function two_numbers( array $line, string $desc, float $qty, array $result ): bool {
		if ( abs( $qty ) < 1.5 || self::text_count( $desc ) > 0 ) {
			return false;
		}
		$job  = 0;
		$said = self::read_pieces( [ 'qty' => 1 ] + $line, $desc, 1.0, $result, $job );
		return ! empty( $said['said'] ) && empty( $said['parts'] ) && $said['quantity'] > 1 && abs( $said['quantity'] - abs( $qty ) ) > 0.0001 && empty( $said['unclear'] );
	}

	/** How many pieces a line of this classification speaks of: { quantity, and what classify_lines() says of the words }. */
	private static function pieces( array $line, string $desc, float $qty, array $cls ): array {
		$job = 0;
		$out = self::read_pieces( $line, $desc, $qty, $cls, $job );
		$out += $job ? [ 'job' => $job ] : [];
		return $out + ( $job || isset( $out['work_billed'] ) || isset( $out['work_after'] ) ? [ 'billed' => self::effective_quantity( $desc, $qty ) ] : [] );   // for classify_lines()
	}

	private static function read_pieces( array $line, string $desc, float $qty, array $cls, int &$job ): array {
		$billed = self::effective_quantity( $desc, $qty );
		$item   = '' !== $cls['item_id'] && 'item_engine' === $cls['classified_by'] ? zcc_item_get( $cls['item_id'] ) : null;
		if ( ! is_array( $item ) || abs( $qty ) < 0.0001 ) {
			return [ 'quantity' => $billed ];
		}
		// The name and the text under it are two things said, whether or not the billing system gives them apart.
		$sub  = trim( (string) ( $line['desc_sub'] ?? '' ) );
		$head = trim( (string) ( $line['desc_head'] ?? '' ) );
		$two  = '' !== $head && '' !== $sub;
		$key  = md5( ( $two ? $head . "\0" . $sub : $desc ) . "\0" . $cls['item_id'] . "\0" . zcc_item_engine_version(), true );
		if ( ! isset( self::$words[ $key ] ) ) {
			self::$words = count( self::$words ) < self::WORDS_KEPT ? self::$words : [];
			$item        = [ 'id' => $cls['item_id'] ] + $item;
			$find        = static function ( string $phrase ) {
				$it = self::catalog_item( $phrase );
				return '' === $it[0] || ! is_array( $it[1] ) ? null : [ 'id' => $it[0] ] + $it[1];
			};
			self::$words[ $key ] = [ 'job' => ZCC_Stated_Count::bills_work( $two ? $head : $desc, $two ? $sub : '', $item ) ]
				+ ( $two ? ZCC_Stated_Count::read_line( $head, $sub, $item, $find ) : ZCC_Stated_Count::read( $desc, $item, $find ) );
		}
		$r    = self::$words[ $key ];
		$job  = $r['job'];
		$one  = abs( abs( $qty ) - 1.0 ) < 0.0001;
		if ( $r['parts'] ) {
			$sum = array_sum( $r['parts'] );
			if ( self::in_doubt( $r, $line, $qty, 0 ) ) {
				return [ 'quantity' => $billed, 'unclear' => array_keys( $r['parts'] ) ];
			}
			return $one || abs( abs( $qty ) - $sum ) < 0.0001 ? [ 'quantity' => $sum, 'parts' => $r['parts'], 'said' => true ] : [ 'quantity' => $billed, 'unclear' => array_keys( $r['parts'] ) ];
		}
		$bracket = self::text_count( $desc );
		if ( self::in_doubt( $r, $line, $qty, $bracket ) && $one ) {
			return [ 'quantity' => $billed, 'unclear' => [ $cls['item_id'] ] ];
		}
		if ( ! $one ) {
			if ( $r['list'] ) {
				return [ 'quantity' => $billed, 'unclear' => $r['items'] ];
			}
			// "Set of 3 lamps", 2 sold: 6. The quantity of three for a set of three is one set written twice, or three sets: as billed.
			return [ 'quantity' => $r['sets'] && abs( abs( $qty ) - $r['n'] ) > 0.0001 ? self::effective_quantity( '', $qty * $r['n'] ) : $billed ];
		}
		if ( $r['unclear'] || ( $r['n'] > 0 && $bracket > 0 && ! $r['bracket'] && $bracket !== $r['n'] ) ) {
			return [ 'quantity' => $billed, 'unclear' => $r['items'] ?: [ $cls['item_id'] ] ];
		}
		if ( $r['n'] <= 0 ) {
			return [ 'quantity' => $billed ] + ( $bracket > 0 ? [ 'said' => true ] : [] );
		}
		return [ 'quantity' => $r['n'], 'said' => true ] + ( $r['work'] && $r['n'] !== $billed ? [ 'work_billed' => true ] : ( 'after' === $r['doubt'] && $bracket !== $r['n'] ? [ 'work_after' => true ] : [] ) );
	}

	/**
	 * Does the line say a number of pieces that it may not sell (ZCC_Stated_Count, `doubt`)? Not where the number is the "(4)"
	 * of its text, which has always counted; not where the line takes back and that is all it says; and not where it only
	 * takes money off, because there the price of one piece decides (invoice_units()).
	 */
	private static function in_doubt( array $r, array $line, float $qty, int $bracket ): bool {
		return in_array( $r['doubt'], [ 'yes', 'back' ], true ) && ! ( 'back' === $r['doubt'] && $qty < 0 ) && ! ( $qty > 0 && (float) ( $line['amount'] ?? 0 ) < -self::NO_MONEY )
			&& ( 0 === $bracket || ( $r['n'] > 0 && $bracket !== $r['n'] ) );
	}

	/** The catalog's own match for a text: { item id or '', the item or null }. */
	private static function catalog_item( string $text ): array {
		$item_id = zcc_item_classify( $text );
		$item    = $item_id !== '' ? zcc_item_get( $item_id ) : zcc_item_match( $text );
		if ( is_array( $item ) && $item_id === '' ) {
			$item_id = (string) ( $item['id'] ?? '' );
		}
		return [ $item_id, $item ];
	}

	/** The catalog item a text names: { item id or '', the item or null, which of the two said so }. */
	private static function item_of( string $text ): array {
		list( $item_id, $item ) = self::catalog_item( $text );
		if ( ( $item_id === '' || ! is_array( $item ) ) && class_exists( 'ZCC_Line_Map' ) ) {
			$mapped = ZCC_Line_Map::get( $text );
			$m      = $mapped !== '' ? zcc_item_get( $mapped ) : null;
			if ( is_array( $m ) ) {
				return [ $mapped, $m, 'confirmed_mapping' ];
			}
		}
		return [ $item_id, $item, 'item_engine' ];
	}

	/** A ledger line's classification. A catalog item it names as well is kept beside it, for a person to look at. */
	private static function ledger_result( array $ledger, string $text ): array {
		$def                      = $ledger['def'];
		list( $item_id, $item, ) = self::item_of( $text );
		return [
			'item_id'               => '',
			'subtype'               => '',
			'category'              => 'ledger_' . $ledger['kind'],
			'ledger_kind'           => $ledger['kind'],
			'quantity'              => 1,
			'confidence'            => 1.0,
			'non_commissionable'    => empty( $def['counts_toward_commission'] ),
			'counts_toward_revenue' => ! empty( $def['counts_toward_revenue'] ),
			'sign'                  => (string) ( $def['sign'] ?? 'positive' ),
			'unit_noun_singular'    => '',
			'unit_noun_plural'      => '',
			'notes'                 => (string) ( $def['label'] ?? 'Ledger entry' ) . ' (non-product).',
			'classified_by'         => 'ledger_kind',
			'names_item'            => $item_id !== '' && is_array( $item ) ? $item_id : '',
			'may_be_return'         => in_array( (string) ( $ledger['alias'] ?? '' ), array_map( 'strtolower', array_map( 'strval', (array) ( $def['return_aliases'] ?? [] ) ) ), true ),
		];
	}

	/* ==================================================================
	 * HOW MANY WERE SOLD — one rule for every count and for pay per piece.
	 * ================================================================== */

	/**
	 * The pieces sold on one invoice, per catalog item.
	 *
	 *   - A line counts its quantity times the "(4)" in its text; a line that states no quantity is one piece, and on a line
	 *     of quantity 1 the number in its words counts ("6 x custom table lamps"). A line that lists several items counts each.
	 *   - A quantity of 0 is an option nobody took: nothing.
	 *   - A line whose words can be read two ways counts nothing and is listed for a person. So is one that says a number of
	 *     pieces and may not sell them: a deposit, a balance, or work that leads the line ("Repair 7 ...", "Delivery of 7 ...")
	 *     without its supply. And so is a line called after work on the item ("Table lamp installation"), whatever its quantity,
	 *     where another priced line of the invoice sells it.
	 *   - A line at no price that states no number (quantity 1, no "(4)") only describes the job: nothing. One that states a
	 *     number counts, and so does an item the catalog marks `cost_on_zero_lines` (its price sits on another line).
	 *   - A heading at no price that says how many, above the priced lines of the same item: when they say no number, its
	 *     pieces, once; when they say as many, theirs alone; when they say fewer, theirs alone, and the heading is listed for a
	 *     person. Not when it says that its pieces are free ones (EXTRA), nor when it says fewer than were sold: then it
	 *     counts beside them, as any line at no price that says a number. When what it says is not sure and the priced lines
	 *     say no number, they count as billed and a person looks.
	 *   - Pieces taken back come off: a quantity below 0, or an amount below 0 at the very price a piece of that item is
	 *     sold at on this invoice. Any other amount below 0 lowers the price and leaves the count alone.
	 *   - On lines that are read with care (ZCC_Goods): work on goods that are there already sells none, what a line holds on
	 *     top counts as its own item, and a business can say that pieces at no price do not count; a heading still says how
	 *     many the priced lines below it are.
	 *   - An item never counts below 0 on an invoice. What came back beyond what the invoice sold is `returned_more`.
	 *   - Fractions are kept, and not rounded here: a third on each of three invoices is one. units_number() rounds a sum.
	 *
	 * @param array         $lines    Normalised lines (ZCC_FreshBooks::normalize_invoice()).
	 * @param callable|null $classify lines => one classification each; null: classify_lines().
	 * @return array {
	 *   units:            [ item id => int|float ] only what counts above 0,
	 *   returned:         [ item id => int|float ] taken off,
	 *   returned_more:    [ item id => int|float ] came back, but this invoice did not sell it,
	 *   named_only:       [ item id => int ] lines that name the item and count nothing: no price, no number,
	 *   unmatched:        int, unmatched_amount: float  lines that count nothing until a person looks: priced ones that are
	 *                     nothing in the catalog and no ledger kind, or whose words can be read two ways, and a heading that
	 *                     says more than was sold, or something that is not sure,
	 *   unclear:          list of { items: string[], amount }  those of them that name an item,
	 *   booked_as_money:  list of { item_id, kind, quantity, amount }  lines that name an item and add money read as a fee, a tip …
	 *   look:             list of { items: [ item id => pieces ], line, amount, look }  lines of which it is not sure what they
	 *                     sold, or how many (look: a word of ZCC_Goods::LOOK), with the pieces they count here
	 * }
	 */
	public static function invoice_units( array $lines, ?callable $classify = null ): array {
		$lines = array_values( array_filter( $lines, 'is_array' ) );
		$cls   = array_values( (array) call_user_func( $classify ?? [ __CLASS__, 'classify_lines' ], $lines ) );
		$out   = [ 'units' => [], 'returned' => [], 'returned_more' => [], 'named_only' => [], 'unmatched' => 0, 'unmatched_amount' => 0.0, 'unclear' => [], 'booked_as_money' => [], 'look' => [] ];
		$first = [];   // item id => true, in the order the lines name them
		$sold  = [];   // item id => [ { n, amount, says a number }, … ] the lines that sell it
		$head  = [];   // item id => [ n, … ] the lines at no price above them whose words say how many
		$hint  = [];   // item id => the first line at no price that says a number of it that is not sure
		$open  = [];   // line => item ids: lines at no price that a person looks at
		$back  = [];
		$each  = [];   // item id => [ price of one piece in cents => true ]
		$maybe = [];   // [ item id, pieces, price of one piece ]: money taken off that may be a piece taken back
		foreach ( $lines as $i => $line ) {
			$c      = is_array( $cls[ $i ] ?? null ) ? $cls[ $i ] : [];
			$id     = (string) ( $c['item_id'] ?? '' );
			$ledger = (string) ( $c['ledger_kind'] ?? '' );
			$amount = (float) ( $line['amount'] ?? 0 );
			$priced = abs( $amount ) > self::NO_MONEY;
			$n      = max( 0.0, (float) ( $c['quantity'] ?? 0 ) );
			$one    = $n > 0 ? (int) round( abs( $amount ) / $n * 100 ) : 0;
			$free   = empty( $line['careful'] ) || ZCC_Goods::free_pieces_count();   // do pieces at no price count?
			$look = static function ( array $items ) use ( &$out, $c, $line, $amount ): void {
				if ( '' !== (string) ( $c['look'] ?? '' ) && $items ) {
					$out['look'][] = [ 'items' => $items, 'line' => (string) ( $line['description'] ?? '' ), 'amount' => round( $amount, 2 ), 'look' => (string) $c['look'] ];
				}
			};
			if ( ! empty( $c['no_goods'] ) ) {
				$look( array_fill_keys( array_filter( array_map( 'strval', (array) ( $c['look_at'] ?? [] ) ), 'strlen' ), 0 ) );
				continue;   // work on goods that are there already
			}
			if ( '' !== $ledger ) {
				$named = (string) ( $c['names_item'] ?? '' );
				if ( '' === $named || ! $priced ) {
					continue;
				}
				if ( $amount > 0 ) {
					$out['booked_as_money'][] = [ 'item_id' => $named, 'kind' => $ledger, 'quantity' => self::units_number( $n ), 'amount' => round( $amount, 2 ) ];
				} elseif ( ! empty( $c['may_be_return'] ) ) {
					$maybe[] = [ $named, $n, $one ];
				}
				continue;
			}
			if ( '' === $id || ! empty( $c['is_location'] ) || ! empty( $c['unclear'] ) ) {
				if ( $priced ) {
					$out['unmatched']++;
					$out['unmatched_amount'] += $amount;
					if ( ! empty( $c['unclear'] ) ) {
						$out['unclear'][] = [ 'items' => array_map( 'strval', $c['unclear'] ), 'amount' => round( $amount, 2 ) ];
					}
				} elseif ( ! empty( $c['unclear'] ) ) {
					$out['named_only'][ $id ] = ( $out['named_only'][ $id ] ?? 0 ) + 1;
					foreach ( $c['unclear'] as $item ) {
						$hint += [ (string) $item => $i ];
					}
				}
				continue;
			}
			if ( $n <= 0 ) {
				continue;
			}
			$q     = self::stated_quantity( $line );
			$parts = is_array( $c['parts'] ?? null ) ? $c['parts'] : [ $id => $n ];
			foreach ( $c['also'] ?? [] as $item => $more ) {
				$parts[ $item ] = ( $parts[ $item ] ?? 0 ) + $more;
			}
			$one   = count( $parts ) > 1 || isset( $c['parts'] ) ? -1 : $one;   // of several items on one line nobody knows what one costs
			$look( array_diff_key( $parts, (array) ( $c['also'] ?? [] ) ) ?: $parts );
			foreach ( $parts as $item => $n ) {
				$item = (string) $item;
				if ( $priced ? $amount < 0 : $q < 0 ) {
					if ( $q < 0 ) {
						$back[ $item ] = ( $back[ $item ] ?? 0 ) + $n;
					} else {
						$maybe[] = [ $item, $n, $one ];
					}
					continue;
				}
				if ( ! $priced && isset( $line['amount'] ) && ! self::priced_elsewhere( $item ) ) {
					$says = self::states_a_number( $line );
					if ( ! empty( $c['said'] ) && abs( $q - 1.0 ) < 0.0001 && ! isset( $sold[ $item ] ) && ! preg_match( self::EXTRA, (string) ( $line['description'] ?? '' ) ) ) {
						$head[ $item ][] = [ $n, $says && $free, $i ];
						$first          += $says ? [ $item => true ] : [];
						continue;
					}
					if ( ! $says || ! $free ) {
						$out['named_only'][ $item ] = ( $out['named_only'][ $item ] ?? 0 ) + 1;
						continue;
					}
				}
				$first          += [ $item => true ];
				$sold[ $item ][] = [ $n, $priced ? $amount : 0.0, ! empty( $c['said'] ) || abs( $q - 1.0 ) > 0.0001 ];
				if ( $one > 0 ) {
					$each[ $item ][ $one ] = true;
				}
			}
		}
		$sums = [];
		foreach ( $first + $head as $id => $any ) {
			$rows = $sold[ $id ] ?? [];
			$n    = array_sum( array_column( $rows, 0 ) );
			$h    = $head[ $id ] ?? [];
			$paid = array_filter( $rows, static function ( $r ) { return $r[1] > 0; } );
			if ( isset( $hint[ $id ] ) && $paid && ! $h && ! array_filter( array_column( $rows, 2 ) ) ) {
				$open[ $hint[ $id ] ][] = (string) $id;   // "17 lamps, installed" at no price above one priced line that says no number: one, or 17?
			}
			if ( 1 === count( $h ) && $paid && count( $paid ) === count( $rows ) && $h[0][0] > $n - 0.0001 ) {
				// The heading of these very lines. Where they say how many themselves, they are what was sold; where none does, it says it.
				if ( ! array_filter( array_column( $rows, 2 ) ) ) {
					$n = $h[0][0];
					$each[ $id ][ (int) round( array_sum( array_column( $rows, 1 ) ) / $n * 100 ) ] = true;
				} elseif ( $h[0][0] > $n + 0.0001 ) {
					$open[ $h[0][2] ][] = (string) $id;   // it says more than the lines below it sell
				}
			} else {
				foreach ( $h as list( $more, $says ) ) {
					if ( $says ) {
						$n += $more;
					} else {
						$out['named_only'][ $id ] = ( $out['named_only'][ $id ] ?? 0 ) + 1;
					}
				}
			}
			if ( $n > 0 ) {
				$sums[ $id ] = $n;
			}
		}
		foreach ( $open as $items ) {
			$out['unmatched']++;
			$out['unclear'][] = [ 'items' => $items, 'amount' => 0.0 ];
		}
		foreach ( $maybe as list( $id, $n, $one ) ) {
			// One cent of room: a price of one piece can be a rounded third of a line.
			if ( isset( $each[ $id ][ $one ] ) || isset( $each[ $id ][ $one - 1 ] ) || isset( $each[ $id ][ $one + 1 ] ) ) {
				$back[ $id ] = ( $back[ $id ] ?? 0 ) + $n;
			}
		}
		foreach ( $sums + $back as $id => $any ) {
			$s = (float) ( $sums[ $id ] ?? 0 );
			$b = (float) ( $back[ $id ] ?? 0 );
			foreach ( [ 'units' => $s - $b, 'returned' => min( $s, $b ), 'returned_more' => $b - $s ] as $k => $v ) {
				$v = round( $v, 6 );
				$v = floor( $v ) === $v ? (int) $v : $v;
				if ( $v > 0 ) {
					$out[ $k ][ $id ] = $v;
				}
			}
		}
		$out['unmatched_amount'] = round( $out['unmatched_amount'], 2 );
		return $out;
	}

	/** A count without the noise of decimals: a whole number as an integer, any other to UNIT_PLACES decimals. */
	public static function units_number( $n ) {
		$n = round( (float) $n, self::UNIT_PLACES );
		return floor( $n ) === $n ? (int) $n : $n;
	}

	/** A count in words' company: "3", and "2.5" with the business's own decimal mark. */
	public static function units_text( $n ): string {
		$n = self::units_number( $n );
		if ( is_int( $n ) || ! class_exists( 'ZDZ_Business_Profile' ) || ! method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ) {
			return (string) $n;
		}
		return ZDZ_Business_Profile::typed_number( (string) $n );
	}

	/** The line's quantity as billed: 1 when it states none, else its number (0, below 0 and fractions included). */
	private static function stated_quantity( array $line ): float {
		$q = $line['qty'] ?? null;
		return is_numeric( $q ) ? (float) $q : 1.0;
	}

	/**
	 * The line with a price that stands in brackets written as one, so that "(240)" on a line of 240.00 is no 240 pieces. The
	 * name and the text under it are read each by itself, and stand so in the description too.
	 */
	private static function prices_as_money( array $line ): array {
		$qty    = self::stated_quantity( $line );
		$amount = isset( $line['amount'] ) ? (float) $line['amount'] : null;
		$new    = [];
		foreach ( [ 'desc_head', 'desc_sub', 'item_name' ] as $k ) {
			if ( is_string( $line[ $k ] ?? null ) && '' !== $line[ $k ] ) {
				$new[ $line[ $k ] ] = ZCC_Stated_Count::prices_as_money( $line[ $k ], $qty, $amount );
				$line[ $k ]         = $new[ $line[ $k ] ];
			}
		}
		$desc = (string) ( $line['description'] ?? '' );
		$two  = '' !== (string) ( $line['desc_head'] ?? '' ) . (string) ( $line['desc_sub'] ?? '' );
		return [ 'description' => $two ? strtr( $desc, $new ) : ZCC_Stated_Count::prices_as_money( $desc, $qty, $amount ) ] + $line;
	}

	/** Does the line itself say how many for sure: a "(4)" in its text, or a quantity that is not the 1 every line starts with? */
	private static function states_a_number( array $line ): bool {
		$line = self::prices_as_money( $line );
		return abs( self::stated_quantity( $line ) - 1.0 ) > 0.0001 || self::text_count( trim( (string) ( $line['description'] ?? '' ) ) ) > 0;
	}

	/** Is this an item whose own lines carry no price because the price sits on another line of the job? */
	private static function priced_elsewhere( string $item_id ): bool {
		$item = zcc_item_get( $item_id );
		return is_array( $item ) && ! empty( $item['attributes']['cost_on_zero_lines'] );
	}

	/**
	 * How many pieces a line speaks of: its quantity × the "(N)" stated in its text. A job billed as one "(4) …" line has
	 * a billing quantity of 1 but four pieces. A rejection list keeps "(12x24)", "(50%)" and "($600)" from ever reading
	 * as a count. Never below 0; the sign of a quantity is read by invoice_units().
	 *
	 * @param int|float $billing_qty
	 * @return int|float
	 */
	public static function effective_quantity( string $desc, $billing_qty ) {
		$n   = abs( (float) $billing_qty ) * max( 1, self::text_count( $desc ) );
		$int = (int) round( $n );
		return abs( $n - $int ) < 0.0001 ? $int : $n;
	}

	/** Parse a leading/parenthetical "(N)" unit count, honouring the reject list. Returns 0 when none. */
	private static function text_count( string $desc ): int {
		if ( preg_match_all( '/\(\s*(\d{1,3})\s*([a-z%$"\']*)\s*\)/i', $desc, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $hit ) {
				$n    = (int) $hit[1];
				$tail = strtolower( trim( $hit[2] ) );
				if ( $n < 1 || $n > 500 ) {
					continue;
				}
				if ( $tail !== '' && in_array( $tail, self::UNIT_WORD_REJECTS, true ) ) {
					continue;
				}
				// A bare "(N)" with no trailing unit word is a count.
				if ( $tail === '' ) {
					return $n;
				}
			}
		}
		return 0;
	}
}
