<?php
/**
 * ZEST_Catalog: what this business sells, as Estimates sees it.
 *
 * A thin adapter over the Item Engine: the names of the items, the other words people use
 * for them, their sizes and their pricing schemes. It asks the static class when that is
 * loaded, else the `zdz_item_*` filters, so the app does not depend on it to load.
 *
 * With an empty catalog every method answers "nothing" (null, '', []): an estimate is then
 * read with the prices the salesperson gave, no line is refused, and a person fills in the
 * rest.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Catalog {

	/** Below this confidence (percent) a line the Ai read is marked for a look. */
	const CONFIDENCE_THRESHOLD = 60;

	/** The same, as a site may set it with the filter `zest_confidence_threshold` (0: no line is marked). */
	public static function confidence_threshold(): int {
		return max( 0, min( 100, (int) apply_filters( 'zest_confidence_threshold', self::CONFIDENCE_THRESHOLD ) ) );
	}

	/** Catalog content version (folds into cache keys so an edit self-invalidates). */
	public static function version(): int {
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'version' ) ) {
			return (int) ZDZ_Item_Engine::version();
		}
		return (int) apply_filters( 'zdz_item_engine_version', 0 );
	}

	/** Has the business put anything in its catalog? */
	public static function has_catalog(): bool {
		return ! empty( self::kinds() );
	}

	/** Classify free text to a catalog item id, or null. */
	public static function classify( string $text ): ?string {
		$text = trim( $text );
		if ( '' === $text ) {
			return null;
		}
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'classify' ) ) {
			$id = ZDZ_Item_Engine::classify( $text );
			return $id ?: null;
		}
		$id = apply_filters( 'zdz_item_classify', null, $text );
		return $id ? (string) $id : null;
	}

	/** Longest-alias-wins match to a full item array, or null. */
	public static function match( string $text, array $opts = array() ): ?array {
		$text = trim( $text );
		if ( '' === $text ) {
			return null;
		}
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'match' ) ) {
			$m = ZDZ_Item_Engine::match( $text, $opts );
			return is_array( $m ) ? $m : null;
		}
		$m = apply_filters( 'zdz_item_match', null, $text, $opts );
		return is_array( $m ) ? $m : null;
	}

	/**
	 * Detect mutually-exclusive trait pairs in the input (create/update/vision paths).
	 * Asks ZDZ_Item_Engine::detect_conflicts(), else the `zdz_item_detect_conflicts` filter.
	 * Until the business names such pairs there are no conflicts.
	 *
	 * @return array{ conflicts:array, needs_review:bool }
	 */
	public static function detect_conflicts( string $text, array $items = array() ): array {
		$neutral = array( 'conflicts' => array(), 'needs_review' => false );
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'detect_conflicts' ) ) {
			$r = ZDZ_Item_Engine::detect_conflicts( $text, $items );
			return is_array( $r ) ? array_merge( $neutral, $r ) : $neutral;
		}
		$r = apply_filters( 'zdz_item_detect_conflicts', null, $text, $items );
		return is_array( $r ) ? array_merge( $neutral, $r ) : $neutral;
	}

	/** The conflicts detect_conflicts() found, one sentence each, with both words and the business's reason where it gave one. */
	public static function conflict_words( array $found ): array {
		$out = array();
		foreach ( (array) ( $found['conflicts'] ?? array() ) as $c ) {
			$a = trim( (string) ( $c['trait_a'] ?? '' ) );
			$b = trim( (string) ( $c['trait_b'] ?? '' ) );
			if ( '' === $a || '' === $b ) {
				continue;
			}
			/* translators: 1 and 2: two words from the notes that contradict each other */
			$out[] = trim( sprintf( __( 'Check what is meant: "%1$s" and "%2$s" do not go together on one item.', 'zorderz' ), $a, $b ) . ' ' . trim( (string) ( $c['reason'] ?? '' ) ) );
		}
		return $out ? array_values( array_unique( $out ) ) : array( __( 'Check what is meant: two things the notes say about one item do not go together.', 'zorderz' ) );
	}

	/**
	 * The words the item these words name is counted in: its unit ("hour", "hours"), and its name where that says it
	 * ("Ribbon, per foot"). None for words that name no item.
	 *
	 * @return string[]
	 */
	public static function units_of( string $text ): array {
		$item = self::match( $text );
		return $item ? array_values( array_filter( array( (string) ( $item['unit_noun_singular'] ?? '' ), (string) ( $item['unit_noun_plural'] ?? '' ), preg_match( '/\b(?:per|by the)\s+\pL/iu', (string) ( $item['display_name'] ?? '' ) ) ? (string) $item['display_name'] : '' ), 'strlen' ) ) : array();
	}

	/** One item by id, or null. */
	public static function get( string $item_id ): ?array {
		if ( '' === $item_id ) {
			return null;
		}
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'get' ) ) {
			$it = ZDZ_Item_Engine::get( $item_id );
			return is_array( $it ) ? $it : null;
		}
		$it = apply_filters( 'zdz_item_get', null, $item_id );
		return is_array( $it ) ? $it : null;
	}

	/** Countable item ids ("kinds"). Empty catalog => []. */
	public static function kinds(): array {
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'kinds' ) ) {
			return (array) ZDZ_Item_Engine::kinds();
		}
		return (array) apply_filters( 'zdz_item_kinds', array() );
	}

	/**
	 * Resolve a price for an item in a context. Returns the engine's shape
	 * { amount, method, quote_only, explain } or a neutral no-price result when the
	 * catalog/scheme is empty. NEVER invents a number.
	 *
	 * @param string $item_id
	 * @param array  $ctx { qty:int, hours:float, area:float, width_in:float, height_in:float }
	 * @return array{amount:?float,method:string,quote_only:bool,explain:string}
	 */
	public static function resolve_price( string $item_id, array $ctx = array() ): array {
		$neutral = array( 'amount' => null, 'method' => 'none', 'quote_only' => false, 'explain' => '' );
		$item    = self::get( $item_id );
		$scheme  = (string) ( $item['pricing_scheme_id'] ?? ( $item['pricing_scheme'] ?? '' ) );

		// An item with no pricing scheme has no catalog price; leave it for a human.
		if ( '' === $scheme ) {
			return $neutral;
		}

		// The Item Engine prices by the pricing SCHEME's id, not the item's: an item's id finds no price.
		if ( class_exists( 'ZDZ_Item_Engine' ) && method_exists( 'ZDZ_Item_Engine', 'resolve_price' ) ) {
			if ( ! isset( $ctx['hours'] ) && method_exists( 'ZDZ_Item_Engine', 'pricing_scheme' ) && 'per_hour' === ( ZDZ_Item_Engine::pricing_scheme( $scheme )['method'] ?? '' ) ) {
				$ctx['hours'] = 1;   // the price of one hour: the hours are the line's quantity
			}
			$r = ZDZ_Item_Engine::resolve_price( $scheme, $ctx );
			return is_array( $r ) ? array_merge( $neutral, $r ) : $neutral;
		}
		$r = apply_filters( 'zdz_pricing_resolve', null, $scheme, $ctx );
		if ( is_array( $r ) ) {
			return array_merge( $neutral, $r );
		}
		return $neutral;
	}

	/**
	 * What a line's own size (its field, not its words) gives a price that goes by size or area: { width_in, height_in, area }.
	 * Nothing for a line without one, nor where the scheme's area is in a unit nobody can convert to: a price is never guessed.
	 */
	public static function size_ctx( array $li, string $item_id ): array {
		$size = is_scalar( $li['dimensions'] ?? null ) ? (string) $li['dimensions'] : '';
		if ( '' === $size || ! class_exists( 'ZDZ_Price_Book' ) || ! class_exists( 'ZDZ_Item_Engine' ) || ! method_exists( 'ZDZ_Item_Engine', 'area_in' ) ) {
			return array();
		}
		list( $w, $h ) = ZDZ_Price_Book::parse_wh( $size );
		if ( null === $w || null === $h ) {
			return array();
		}
		$scheme = ZDZ_Item_Engine::pricing_scheme( (string) ( self::get( $item_id )['pricing_scheme_id'] ?? '' ) );
		$area   = is_array( $scheme ) ? ZDZ_Item_Engine::area_in( $w, $h, (string) ( $scheme['params']['area_basis'] ?? '' ) ) : null;
		if ( null === $area && 'per_area' === ( $scheme['method'] ?? '' ) ) {
			return array();
		}
		return array( 'width_in' => $w, 'height_in' => $h ) + ( null !== $area ? array( 'area' => $area ) : array() );
	}

	/**
	 * Best-effort price for a free-text line: classify → resolve. Returns null when
	 * the catalog cannot price it: the line then waits for a person, never for a guess.
	 * $line: the line itself, where sizes are kept apart from the words (ZEST_Sizes): a price that goes by size uses it.
	 */
	public static function price_for_text( string $text, array $ctx = array(), array $line = array() ): ?float {
		$id = self::classify( $text );
		if ( null !== $id && ZEST_Sheet::alone() && class_exists( 'ZEST_Own_Prices' ) && ZEST_Own_Prices::own( (array) self::get( $id ) ) ) {
			$id = ZEST_Own_Prices::is( $text );   // somebody's own words: "paint door frame" has not the price of "Door"
			$id = '' !== $id ? $id : null;
		}
		if ( null === $id ) {
			return null;
		}
		$r = self::resolve_price( $id, $ctx + ( $line && ZEST_Sizes::team_only() ? self::size_ctx( $line, $id ) : array() ) );
		return isset( $r['amount'] ) && null !== $r['amount'] ? (float) $r['amount'] : null;
	}

	/**
	 * Size bounds for an item, from its measurement attributes. Returns null when the
	 * item declares none: then any size is taken.
	 *
	 * @return array{min_w:?float,max_w:?float,min_h:?float,max_h:?float}|null
	 */
	public static function size_bounds( string $item_id ): ?array {
		$item = self::get( $item_id );
		if ( ! $item ) {
			return null;
		}
		$attr = (array) ( $item['attributes'] ?? array() );
		$has  = false;
		$b    = array( 'min_w' => null, 'max_w' => null, 'min_h' => null, 'max_h' => null );
		foreach ( array_keys( $b ) as $k ) {
			if ( isset( $attr[ $k ] ) && '' !== $attr[ $k ] ) {
				$b[ $k ] = (float) $attr[ $k ];
				$has     = true;
			}
		}
		return $has ? $b : null;
	}

	/**
	 * Is this line something the business does not do? The reason to give, or '' to take
	 * it. Everything is taken until something answers the filter.
	 */
	public static function out_of_scope_reason( string $text ): string {
		$text = trim( $text );
		if ( '' === $text ) {
			return '';
		}
		/**
		 * Says that a line is out of scope, for a business that wants such lines refused.
		 *
		 * @param string $reason '' = in scope; non-empty = customer-safe rejection text.
		 * @param string $text
		 */
		return (string) apply_filters( 'zdz_item_out_of_scope', '', $text );
	}

	/**
	 * A compact, catalog-derived summary for prompt assembly: the accepted item names,
	 * their aliases and any declared size bounds. '' for an empty catalog: the prompt
	 * then has no such section.
	 */
	public static function prompt_block(): string {
		$kinds = self::kinds();
		if ( empty( $kinds ) ) {
			return '';
		}
		$lines = array();
		foreach ( $kinds as $id ) {
			$item = self::get( (string) $id );
			if ( ! $item ) {
				continue;
			}
			$name    = (string) ( $item['display_name'] ?? $item['name'] ?? $id );
			$aliases = array_map( 'strval', (array) ( $item['aliases'] ?? array() ) );
			$row     = '- ' . $name;
			if ( $aliases ) {
				$row .= ' (' . implode( ', ', array_slice( $aliases, 0, 8 ) ) . ')';
			}
			$b = self::size_bounds( (string) $id );
			if ( $b && ( null !== $b['max_w'] || null !== $b['max_h'] ) ) {
				$row .= sprintf(
					' [size %s-%s W x %s-%s H]',
					self::num( $b['min_w'] ), self::num( $b['max_w'] ),
					self::num( $b['min_h'] ), self::num( $b['max_h'] )
				);
			}
			$lines[] = $row;
		}
		return $lines ? "## Product catalog (accept these)\n" . implode( "\n", $lines ) : '';
	}

	private static function num( $v ): string {
		return null === $v ? '?' : rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' );
	}
}
