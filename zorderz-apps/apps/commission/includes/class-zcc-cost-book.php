<?php
/**
 * ZCC_Cost_Book — COGS resolution, delegated to the Item Engine.
 *
 * Cost lives on the Item in the Item Engine (`attributes.cost` / a cost
 * scheme), and this class is a thin, deterministic resolver over it. With an
 * empty catalog every lookup is a zero that says why.
 *
 * The critical distinction: resolve_cost_detailed() reports whether an id actually EXISTS, so a
 * classification pointing at a missing item becomes a flag, not a hidden $0.
 *
 * Cost types mirror the Pricing Scheme method set and resolve through the Item
 * Engine's own safe formula evaluator — one arithmetic engine for price and
 * cost, no eval().
 *
 * WHERE COSTS LIVE. The Item Engine's catalog is readable by every signed-in
 * person, so a cost written into an item's attributes is not private. Costs
 * belong in this app's own cost book: option `zcc_cost_book` (not autoloaded,
 * administrators only), item id => {
 *   cost_type       per_unit | percent_of_billed | formula ("fixed" in an older book is per_unit)
 *   cost            what a piece costs; in a formula, the number `cost` stands for
 *   cost_percent    the share of what is billed
 *   cost_formula    with width_in, height_in, quantity, and cost
 *   cost_width_in, cost_height_in   the usual size of an item whose formula names one
 *   source          where the figure comes from, for whoever looks later
 *   off             true: no line is charged this cost, and its lines are listed for a person
 *   from            "YYYY-MM": it counts for invoices paid from this month on; without it, for every month that is not locked
 *   before          beside `from`: the entry that counts for the months before it, or null for none
 *   by, at          who wrote it, and when
 * }. An entry there wins; a cost in an item's attributes counts where there is
 * none, and the settings screen offers to move it into the cost book.
 *
 * COST BY SIZE. A formula that names width_in or height_in needs a size: the line's own (ZCC_Line_Size), else the item's
 * usual size, `cost_width_in` x `cost_height_in` beside the formula. With neither there is no cost to give, and the
 * answer says so (`no_size`), so that a caller lists the line for a person instead of taking off 0.
 *
 * CHANGING IT. check() reads what was typed, on the screen (ZCC_Cost_Admin), in a file, or in an Identity Pack
 * (ZCC_Cost_File), and refuses what it cannot use with a sentence. write() is the one place the book is written: every
 * entry that changed goes into the history (ZCC_Cost_Log). An item whose lines are booked without a cost (non-commissionable)
 * takes none. A new cost counts for months that are not locked, or from the month it names; a locked month keeps the figures it
 * was paid at. ZCC_Cost_Effect says what a change does to the months that are still open.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-line-size.php';   // the size a line says
require_once __DIR__ . '/class-zcc-cost-log.php';    // who changed which cost

class ZCC_Cost_Book {

	const OPTION    = 'zcc_cost_book';
	const MAX_MONEY = 100000;

	/** The attribute keys that carry a cost on an Item Engine item. */
	const COST_ATTRS = [ 'cost', 'cost_type', 'cost_percent', 'cost_formula', 'cost_width_in', 'cost_height_in' ];

	/** The kinds of cost, as they are typed: the word of the form, a file, and a pack => the stored cost_type. */
	const KINDS = [ 'each' => 'per_unit', 'percent' => 'percent_of_billed', 'formula' => 'formula' ];

	/** What a formula may name. */
	const VARS = [ 'width_in', 'height_in', 'quantity', 'cost' ];

	const MAX_FORMULA = 200;
	const MAX_SOURCE  = 160;

	/** So many earlier costs of an item are kept behind `before`. */
	const MAX_BEFORE  = 24;

	/** The private cost book: item id => entry. */
	public static function entries(): array {
		$v = function_exists( 'get_option' ) ? get_option( self::OPTION, [] ) : [];
		return is_array( $v ) ? $v : [];
	}

	/** Does this site keep costs at all: is there one in the cost book, or one that a catalog item carries? */
	public static function in_use(): bool {
		if ( self::entries() ) {
			return true;
		}
		foreach ( function_exists( 'zcc_items' ) ? zcc_items() : [] as $id => $item ) {
			if ( is_array( $item ) && '' !== self::kind_of( self::cost_attrs( (string) $id, $item ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The cost attributes for an item: the cost book's entry, else what its catalog attributes carry.
	 *
	 * @param string $day The day an invoice was paid, "Y-m-d": the entry of that month. '': the newest entry.
	 */
	public static function cost_attrs( string $item_id, array $item, string $day = '' ): array {
		$e = self::entries()[ $item_id ] ?? null;
		while ( '' !== $day && is_array( $e ) && strcmp( substr( $day, 0, 7 ), (string) ( $e['from'] ?? '' ) ) < 0 ) {
			$e = $e['before'] ?? null;
		}
		if ( is_array( $e ) ) {
			return $e;
		}
		$attrs = is_array( $item['attributes'] ?? null ) ? $item['attributes'] : [];
		return array_intersect_key( $attrs, array_flip( self::COST_ATTRS ) );
	}

	/** An item id as the catalog writes it. */
	public static function id( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return class_exists( 'ZDZ_Item_Engine' ) ? (string) ZDZ_Item_Engine::slug( $v ) : sanitize_key( $v );
	}

	/** Does this item take a cost? One marked not commissionable is booked without. */
	public static function takes_cost( array $item ): bool {
		return empty( $item['attributes']['non_commissionable'] );
	}

	/** The kind of an entry, as one of KINDS' words; '' when it holds no cost. */
	public static function kind_of( array $entry ): string {
		$type = (string) ( $entry['cost_type'] ?? '' );
		if ( 'percent_of_billed' === $type || ( '' === $type && isset( $entry['cost_percent'] ) ) ) {
			return 'percent';
		}
		if ( 'formula' === $type || ( '' === $type && '' !== (string) ( $entry['cost_formula'] ?? '' ) ) ) {
			return 'formula';
		}
		return isset( $entry['cost'] ) ? 'each' : '';
	}

	/**
	 * What was typed for one item, as an entry of the book, or a sentence about what is wrong with it.
	 *
	 * @param array $item The catalog item: one the site has, or one a pack brings with it.
	 * @param array $in   Texts with a decimal point: kind ("each", "percent", "formula"), cost, percent, formula, w, h (inches),
	 *                    source, from ("YYYY-MM"); and off (bool).
	 * @return array{entry?:array,error?:string}
	 */
	public static function check( array $item, array $in ): array {
		$get  = static function ( string $k ) use ( $in ): string { return is_scalar( $in[ $k ] ?? null ) && ! is_bool( $in[ $k ] ) ? trim( (string) $in[ $k ] ) : ''; };
		$no   = static function ( string $why ): array { return [ 'error' => $why ]; };
		$kind = $get( 'kind' );
		if ( ! self::takes_cost( $item ) ) {
			return $no( __( 'Lines of this item are booked without a cost, so it takes no cost here.', 'zorderz' ) );
		}
		if ( ! isset( self::KINDS[ $kind ] ) ) {
			return $no( __( 'Choose how the cost is worked out: for each piece, as a share of what is billed, or by a formula.', 'zorderz' ) );
		}
		$cost = $get( 'cost' );
		$sum  = is_numeric( $cost ) && (float) $cost >= 0 && (float) $cost <= self::MAX_MONEY;
		$e    = [ 'cost_type' => self::KINDS[ $kind ] ];
		if ( 'each' === $kind ) {
			if ( ! $sum ) {
				return $no( __( 'The cost must be a number from 0 up.', 'zorderz' ) );
			}
			$e['cost'] = round( (float) $cost, 2 );
		} elseif ( 'percent' === $kind ) {
			$pct = $get( 'percent' );
			if ( ! is_numeric( $pct ) || (float) $pct <= 0 || (float) $pct > 100 ) {
				return $no( __( 'The share must be a number above 0, and 100 at most.', 'zorderz' ) );
			}
			$e['cost_percent'] = round( (float) $pct, 4 );
		} else {
			$formula = (string) preg_replace( '/\s+/', ' ', $get( 'formula' ) );
			$why     = self::formula_trouble( $formula );
			if ( '' !== $why ) {
				return $no( $why );
			}
			$e['cost_formula'] = $formula;
			if ( preg_match( '/\bcost\b/', $formula ) ) {
				if ( ! $sum ) {
					return $no( __( 'The formula uses "cost": say what number it stands for.', 'zorderz' ) );
				}
				$e['cost'] = round( (float) $cost, 6 );   // a cost for a square inch has more places than money has
			}
			if ( '' !== $get( 'w' ) || '' !== $get( 'h' ) ) {
				if ( ! ZCC_Line_Size::needed( $formula ) ) {
					return $no( __( 'The cost of this item does not go by a size.', 'zorderz' ) );
				}
				foreach ( [ 'cost_width_in' => 'w', 'cost_height_in' => 'h' ] as $key => $k ) {
					if ( ! is_numeric( $get( $k ) ) || (float) $get( $k ) <= 0 || (float) $get( $k ) > 10000 ) {
						return $no( __( 'A usual size is two numbers above 0, in inches. Leave both empty for none.', 'zorderz' ) );
					}
					$e[ $key ] = round( (float) $get( $k ), 3 );
				}
			}
		}
		$source = mb_substr( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $get( 'source' ) ) ), 0, self::MAX_SOURCE );
		if ( '' !== $source ) {
			$e['source'] = $source;
		}
		if ( ! empty( $in['off'] ) ) {
			$e['off'] = true;
		}
		if ( '' !== $get( 'from' ) ) {
			if ( ! preg_match( '/^\d{4}-(?:0[1-9]|1[0-2])$/', $get( 'from' ) ) ) {
				return $no( __( 'The month it counts from is written like 2027-01. Leave it empty for every month that is not locked.', 'zorderz' ) );
			}
			$e['from'] = $get( 'from' );
		}
		return [ 'entry' => $e ];
	}

	/** An entry that begins with a month keeps what counted before that month. */
	private static function with_before( ?array $was, ?array $e ): ?array {
		if ( null === $e || '' === (string) ( $e['from'] ?? '' ) || array_key_exists( 'before', $e ) ) {
			return $e;   // (one that is put back brings its own)
		}
		while ( is_array( $was ) && strcmp( (string) ( $was['from'] ?? '' ), $e['from'] ) >= 0 ) {
			$was = $was['before'] ?? null;
		}
		return $e + [ 'before' => self::shorter( $was, self::MAX_BEFORE ) ];
	}

	private static function shorter( ?array $e, int $left ): ?array {
		if ( is_array( $e ) && isset( $e['before'] ) ) {
			$e['before'] = $left > 1 ? self::shorter( $e['before'], $left - 1 ) : null;
		}
		return $e;
	}

	/** Why a formula cannot be used; '' when it can. Only numbers, VARS, + - * /, and brackets, and more than 0 for a common size. */
	private static function formula_trouble( string $f ): string {
		if ( '' === $f || strlen( $f ) > self::MAX_FORMULA ) {
			return __( 'Write the formula, for example: width_in * height_in * cost', 'zorderz' );
		}
		preg_match_all( '/[A-Za-z_]\w*/', $f, $m );
		$other = array_diff( $m[0], self::VARS );
		if ( $other ) {
			/* translators: 1: a word of a formula, 2: the words that can be used */
			return sprintf( __( 'The formula has "%1$s", which means nothing here. It can use: %2$s.', 'zorderz' ), reset( $other ), implode( ', ', self::VARS ) );
		}
		// Every number and every name is a value; two values with a sign between them are a value, and so is one in brackets.
		$s = (string) preg_replace( [ '/[A-Za-z_]\w*|\d+(?:\.\d+)?|\.\d+/', '/\s+/' ], [ 'n', '' ], preg_replace( '/([A-Za-z_\d.])\s+(?=[A-Za-z_\d.])/', '$1?', $f ) );
		do {
			$was = $s;
			$s   = (string) preg_replace( [ '/\(n\)/', '/n[-+*\/]n/' ], 'n', $s );
		} while ( $s !== $was );
		if ( 'n' !== $s ) {
			return __( 'The formula cannot be read. Use numbers with a point, + - * /, and brackets, for example: width_in * height_in * 0.03', 'zorderz' );
		}
		if ( ! class_exists( 'ZDZ_Item_Engine' ) || (float) ZDZ_Item_Engine::eval_formula( $f, [ 'width_in' => 24, 'height_in' => 36, 'quantity' => 1, 'cost' => 1 ] ) <= 0 ) {
			return __( 'The formula comes to nothing for a piece of 24 x 36 inches.', 'zorderz' );
		}
		return '';
	}

	/** Add or change the cost of one item, as it was typed (check()). The caller has checked who asks. @return array{ok:bool,error?:string} */
	public static function save( string $item_id, array $in, int $by, string $how = 'screen' ): array {
		$item_id = self::id( $item_id );
		$item    = '' !== $item_id ? zcc_item_get( $item_id ) : null;
		if ( ! is_array( $item ) ) {
			return [ 'ok' => false, 'error' => __( 'There is no catalog item with that id.', 'zorderz' ) ];
		}
		$got = self::check( $item, $in );
		if ( isset( $got['error'] ) ) {
			return [ 'ok' => false, 'error' => $got['error'] ];
		}
		self::write( [ $item_id => $got['entry'] ], $by, $how );
		return [ 'ok' => true ];
	}

	/** Take an item's entry out of the book. */
	public static function remove( string $item_id, int $by, string $how = 'screen' ): array {
		if ( ! isset( self::entries()[ $item_id ] ) ) {
			return [ 'ok' => false, 'error' => __( 'There is no cost for that item.', 'zorderz' ) ];
		}
		self::write( [ $item_id => null ], $by, $how );
		return [ 'ok' => true ];
	}

	/** Two entries that say the same cost from the same month: who wrote them, when, and what counted before does not matter. */
	public static function same( ?array $a, ?array $b ): bool {
		$bare = static function ( ?array $e ): ?array {
			if ( null === $e ) {
				return null;
			}
			$e = array_diff_key( $e, [ 'by' => 1, 'at' => 1, 'before' => 1 ] );
			if ( 'fixed' === ( $e['cost_type'] ?? '' ) ) {
				$e['cost_type'] = 'per_unit';
			}
			ksort( $e );
			return $e;
		};
		return $bare( $a ) == $bare( $b ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- 12 and 12.0 are one cost
	}

	/**
	 * Write entries, and nothing for those that say what the book says already. Each change goes into the history.
	 *
	 * @param array  $changes item id => entry, or null to take it out.
	 * @param string $how     Where it was changed (ZCC_Cost_Log::HOW).
	 * @return int How many changed.
	 */
	public static function write( array $changes, int $by, string $how ): int {
		$all  = self::entries();
		$done = [];
		foreach ( $changes as $id => $e ) {
			$was = is_array( $all[ $id ] ?? null ) ? $all[ $id ] : null;
			if ( self::same( $was, $e ) ) {
				continue;
			}
			$e           = self::with_before( $was, $e );
			$done[ $id ] = [ $was, $e ];
			if ( null === $e ) {
				unset( $all[ $id ] );
			} else {
				$all[ $id ] = [ 'by' => $by, 'at' => time() ] + $e;
			}
		}
		if ( $done ) {
			update_option( self::OPTION, $all, false );
			foreach ( $done as $id => $pair ) {
				ZCC_Cost_Log::add( (string) $id, $pair[0], $pair[1], $by, $how );
			}
		}
		return count( $done );
	}

	/** A cost in words, for people who may see it: "$12.50 each, from January 2027; before: $11.00 each". */
	public static function words( ?array $e ): string {
		if ( null === $e || '' === (string) ( $e['from'] ?? '' ) ) {
			return self::one_in_words( $e );
		}
		$month = class_exists( 'ZCC_Month_Lock' ) ? ZCC_Month_Lock::month_name( $e['from'] ) : $e['from'];
		return array_key_exists( 'before', $e )
			/* translators: 1: a cost, 2: a month, 3: the cost before that month */
			? sprintf( __( '%1$s, from %2$s on; before: %3$s', 'zorderz' ), self::one_in_words( $e ), $month, self::one_in_words( $e['before'] ) )
			/* translators: 1: a cost, 2: a month */
			: sprintf( __( '%1$s, from %2$s on', 'zorderz' ), self::one_in_words( $e ), $month );
	}

	/** One entry alone: "$12.50 each", "40% of what is billed", a formula with its usual size. */
	private static function one_in_words( ?array $e ): string {
		switch ( null === $e ? '' : self::kind_of( $e ) ) {
			case 'each':
				/* translators: %s: an amount */
				$s = sprintf( __( '%s each', 'zorderz' ), self::money( (float) $e['cost'] ) );
				break;
			case 'percent':
				/* translators: %s: a percentage */
				$s = sprintf( __( '%s of what is billed', 'zorderz' ), self::typed( (float) ( $e['cost_percent'] ?? $e['cost'] ?? 0 ) ) . '%' );
				break;
			case 'formula':
				$s = (string) ( $e['cost_formula'] ?? '' );
				if ( isset( $e['cost'] ) && preg_match( '/\bcost\b/', $s ) ) {
					/* translators: 1: a formula, 2: the number that "cost" stands for in it */
					$s = sprintf( __( '%1$s, with cost = %2$s', 'zorderz' ), $s, self::typed( (float) $e['cost'], 6 ) );
				}
				if ( (float) ( $e['cost_width_in'] ?? 0 ) > 0 && (float) ( $e['cost_height_in'] ?? 0 ) > 0 ) {
					/* translators: 1: a formula, 2: a size */
					$s = sprintf( __( '%1$s; usual size %2$s', 'zorderz' ), $s, ZCC_Line_Size::text( (float) $e['cost_width_in'], (float) $e['cost_height_in'] ) );
				}
				break;
			default:
				return __( 'none', 'zorderz' );
		}
		/* translators: %s: a cost */
		return empty( $e['off'] ) ? $s : sprintf( __( '%s (switched off)', 'zorderz' ), $s );
	}

	/** Keep other attributes of an item, its subtype's name with it. True, or what the Item Engine says is wrong. */
	public static function save_attributes( string $item_id, array $attributes ) {
		$item = class_exists( 'ZDZ_Item_Engine' ) ? ZDZ_Item_Engine::get( $item_id ) : null;
		if ( ! is_array( $item ) ) {
			return false;
		}
		foreach ( (array) ZDZ_Item_Engine::subtypes() as $s ) {
			if ( $s['slug'] === $item['subtype'] ) {
				$item['subtype_label'] = $s['label'];   // without it the Item Engine names the subtype after its slug
			}
		}
		return ZDZ_Item_Engine::save_item( [ 'attributes' => $attributes ] + $item );
	}

	/** Item ids whose catalog attributes still carry a cost (visible to every signed-in person). */
	public static function catalog_costs(): array {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'all' ) ) {
			return [];
		}
		$out = [];
		foreach ( (array) ZDZ_Item_Engine::all() as $item ) {
			$attrs = is_array( $item['attributes'] ?? null ) ? $item['attributes'] : [];
			if ( array_intersect_key( $attrs, array_flip( self::COST_ATTRS ) ) && '' !== (string) ( $item['id'] ?? '' ) ) {
				$out[] = (string) $item['id'];
			}
		}
		return $out;
	}

	/**
	 * Move every cost out of the public catalog into the cost book: the entry is written here
	 * first (unless one exists), then the cost keys are taken off the item, every other field
	 * kept. Returns how many items moved.
	 */
	public static function move_catalog_costs( int $by ): int {
		if ( ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'save_item' ) ) {
			return 0;
		}
		$moved = 0;
		foreach ( self::catalog_costs() as $id ) {
			$item = ZDZ_Item_Engine::get( $id );
			if ( ! is_array( $item ) ) {
				continue;
			}
			$attrs = (array) ( $item['attributes'] ?? [] );
			if ( ! isset( self::entries()[ $id ] ) ) {
				self::write( [ $id => array_intersect_key( $attrs, array_flip( self::COST_ATTRS ) ) ], $by, 'moved' );
			}
			if ( true === self::save_attributes( $id, array_diff_key( $attrs, array_flip( self::COST_ATTRS ) ) ) ) {
				$moved++;
			}
		}
		return $moved;
	}

	/**
	 * What an item costs, and whether the item id exists at all.
	 *
	 * @param string $item_id       Item Engine id (from the classifier).
	 * @param float  $quantity      Units; a fraction costs its fraction.
	 * @param float  $billed_amount For a percent-of-billed cost.
	 * @param array  $dimensions    width_in / height_in for a formula cost.
	 * @param string $day           The day the invoice was paid (cost_attrs()); '': the newest cost.
	 * @return array{cost:float,found:bool,missing:bool,cost_type:string,no_size:bool,assumed:bool,off:bool,each:float,steps:string[]}
	 *   - missing : true when a NON-EMPTY id was supplied but no item exists
	 *               (the actionable "unknown/fabricated id" case).
	 *   - no_size : the cost goes by the size, and nobody said one: the 0 is no cost, a person looks.
	 *   - assumed : the item's usual size was used, because the line says none.
	 *   - off     : the item's cost is switched off: the 0 is no cost, a person looks.
	 *   - steps   : how the cost was worked out, a sentence each, for people who may see costs.
	 */
	public static function resolve_cost_detailed( string $item_id, float $quantity = 1, float $billed_amount = 0.0, array $dimensions = [], string $day = '' ): array {
		$item_id = trim( $item_id );
		$none    = [ 'cost' => 0.0, 'found' => false, 'missing' => false, 'cost_type' => '', 'no_size' => false, 'assumed' => false, 'off' => false, 'each' => 0.0, 'steps' => [] ];
		if ( $item_id === '' ) {
			return $none;
		}

		$item = zcc_item_get( $item_id );
		if ( ! is_array( $item ) ) {
			return [ 'missing' => true ] + $none;
		}

		$attrs     = self::cost_attrs( $item_id, $item, $day );
		if ( ! empty( $attrs['off'] ) ) {
			return [ 'found' => true, 'off' => true, 'steps' => [ __( 'The cost of this item is switched off, so no cost was taken off.', 'zorderz' ) ] ] + $none;
		}
		$cost_type = (string) ( $attrs['cost_type'] ?? ( isset( $attrs['cost_formula'] ) && $attrs['cost_formula'] !== '' ? 'formula' : ( isset( $attrs['cost_percent'] ) ? 'percent_of_billed' : 'fixed' ) ) );
		$quantity  = max( 0.0, $quantity );

		$more = [];
		$many = ZCC_Classifier::units_text( $quantity );

		switch ( $cost_type ) {
			case 'percent_of_billed':
				$pct  = (float) ( $attrs['cost_percent'] ?? $attrs['cost'] ?? 0 );
				$cost = ( $billed_amount <= 0 ) ? 0.0 : round( $billed_amount * ( $pct / 100.0 ), 2 );
				/* translators: 1: a percentage, 2: an amount, 3: an amount */
				$steps = [ sprintf( __( '%1$s of the %2$s billed: %3$s.', 'zorderz' ), self::typed( $pct ) . '%', self::money( $billed_amount ), self::money( $cost ) ) ];
				break;

			case 'formula':
				$expr  = (string) ( $attrs['cost_formula'] ?? '' );
				$steps = [];
				$w     = (float) ( $dimensions['width_in'] ?? $dimensions['w'] ?? 0 );
				$h     = (float) ( $dimensions['height_in'] ?? $dimensions['h'] ?? 0 );
				if ( ZCC_Line_Size::needed( $expr ) ) {
					if ( $w > 0 && $h > 0 ) {
						/* translators: 1: a size, 2: where it was read ("the invoice line") */
						$steps[] = sprintf( __( 'Size %1$s, from %2$s.', 'zorderz' ), ZCC_Line_Size::text( $w, $h ), (string) ( $dimensions['source'] ?? __( 'the invoice line', 'zorderz' ) ) );
						if ( ! empty( $dimensions['more'] ) ) {
							$steps[] = __( 'The line speaks of more than one size; the largest one counts.', 'zorderz' );
						}
					} else {
						$w = (float) ( $attrs['cost_width_in'] ?? 0 );
						$h = (float) ( $attrs['cost_height_in'] ?? 0 );
						if ( $w <= 0 || $h <= 0 ) {
							return [ 'found' => true, 'cost_type' => 'formula', 'no_size' => true, 'steps' => [ __( 'The cost of this item goes by its size, and the line says none, so no cost was taken off.', 'zorderz' ) ] ] + $none;
						}
						$more['assumed'] = true;
						/* translators: %s: a size */
						$steps[] = sprintf( __( 'The line says no size, so the usual size of this item was used: %s.', 'zorderz' ), ZCC_Line_Size::text( $w, $h ) );
					}
				}
				$vars = [
					'width_in'  => $w,
					'height_in' => $h,
					'quantity'  => (float) $quantity,
					'cost'      => (float) ( $attrs['cost'] ?? 0 ),
				];
				$per  = class_exists( 'ZDZ_Item_Engine' ) ? (float) ZDZ_Item_Engine::eval_formula( $expr, $vars ) : 0.0;
				$cost = round( $per * ( $quantity > 0 ? $quantity : 1 ), 2 );
				/* translators: 1: a formula, 2: an amount */
				$steps[] = sprintf( __( '%1$s = %2$s each.', 'zorderz' ), $expr, self::money( $per ) );
				if ( 1.0 !== (float) $quantity && $quantity > 0 ) {
					/* translators: 1: a number of pieces, 2: an amount each, 3: the sum */
					$steps[] = sprintf( __( '%1$s x %2$s = %3$s.', 'zorderz' ), $many, self::money( $per ), self::money( $cost ) );
				}
				$more['each'] = round( $per, 2 );
				break;

			case 'per_unit':
			case 'fixed':
			default:
				$each  = (float) ( $attrs['cost'] ?? 0 );
				$cost  = round( $each * $quantity, 2 );
				$steps = isset( $attrs['cost'] )
					/* translators: 1: a number of pieces, 2: an amount each, 3: the sum */
					? [ sprintf( __( '%1$s x %2$s = %3$s.', 'zorderz' ), $many, self::money( $each ), self::money( $cost ) ) ]
					: [ __( 'This item has no cost in the cost book.', 'zorderz' ) ];
				$more['each'] = round( $each, 2 );
				break;
		}

		return $more + [ 'cost' => $cost, 'found' => true, 'cost_type' => $cost_type, 'steps' => $steps ] + $none;
	}

	private static function money( float $v ): string {
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::money( $v, 2 ) : '$' . number_format( $v, 2 );
	}

	/** A number as the business writes it, without needless zeros: "8.25", "8,25". */
	public static function typed( float $n, int $places = 4 ): string {
		$s = rtrim( rtrim( number_format( $n, $places, '.', '' ), '0' ), '.' );
		return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? ZDZ_Business_Profile::typed_number( $s ) : $s;
	}

	/**
	 * The cost of a line that sells several items ( item id => pieces ), or null when it cannot be said: an item that is
	 * not there, one whose lines carry no cost, or one whose cost is a share of a price, or goes by a size, that nobody gave
	 * for it alone.
	 */
	public static function resolve_cost_of_parts( array $parts, string $day = '' ): ?float {
		$sum = 0.0;
		foreach ( $parts as $item_id => $n ) {
			$item = zcc_item_get( (string) $item_id );
			$one  = self::resolve_cost_detailed( (string) $item_id, (float) $n, 0.0, [], $day );
			if ( $one['missing'] || $one['no_size'] || $one['assumed'] || $one['off'] || 'percent_of_billed' === $one['cost_type'] || ! empty( $item['attributes']['non_commissionable'] ) ) {
				return null;
			}
			$sum += (float) $one['cost'];
		}
		return round( $sum, 2 );
	}

	/** How the cost of such a line was worked out: the steps of each item, with its name. */
	public static function steps_of_parts( array $parts, string $day = '' ): array {
		$out = [];
		foreach ( $parts as $item_id => $n ) {
			$item  = zcc_item_get( (string) $item_id );
			$name  = is_array( $item ) ? (string) ( $item['display_name'] ?? $item['name'] ?? $item_id ) : (string) $item_id;
			$out[] = $name . ': ' . implode( ' ', self::resolve_cost_detailed( (string) $item_id, (float) $n, 0.0, [], $day )['steps'] );
		}
		return $out;
	}

	/**
	 * COGS sanity cap: a cost larger than the line's revenue is always a wrong
	 * match. Caller passes line cost + line amount; we return the capped cost and
	 * whether a cap fired, so the caller can list the line for a person. The filter
	 * `zcc_cogs_sanity_tolerance` widens the tolerance.
	 *
	 * @return array{cost:float,capped:bool}
	 */
	public static function apply_sanity_cap( float $line_cogs, float $line_amount ): array {
		$tol = (float) apply_filters( 'zcc_cogs_sanity_tolerance', 0.005 );
		if ( $line_amount > $tol && $line_cogs > $line_amount + $tol ) {
			return [ 'cost' => $line_amount, 'capped' => true ];
		}
		return [ 'cost' => $line_cogs, 'capped' => false ];
	}
}
