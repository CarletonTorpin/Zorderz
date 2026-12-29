<?php
/**
 * Zorderz — the Item Engine's forms: what is stored as lists and maps, shown as rows and boxes, and read back.
 *
 * An item keeps what it is made of (`consumes`), its other facts (`attributes`), and its ids in other systems
 * (`external_refs`); a pricing scheme keeps its numbers (`params`). This class turns each into rows a person fills in, and
 * what they typed back into the same shape. It touches no database and prints nothing: ZDZ_Item_Engine_Admin does both.
 *
 * THREE RULES
 *   - What was not changed is stored exactly as it was: 2 stays 2, "2" stays "2", and a key no box shows stays where it is.
 *   - What the form cannot show (a map inside a map, a whole group instead of one item) is kept, and the page says so.
 *   - What cannot be read is said, with the words that were typed. Nothing is dropped in silence: $why collects the
 *     sentences, and the caller saves only while it is empty.
 *
 * A row is what the form posts: [ was, name, kind, value ] for a map; [ was, item_id, qty, uom ] for what an item is made
 * of; [ was, up_to, amount ] for a step of a price. `was` names the stored entry the row came from; a new row has none.
 *
 * @package Zorderz
 * @license GPL-2.0-or-later
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Item_Form {

	/** What a value of a map can be: words, a number, yes or no, several words. */
	const KINDS = [ 'text', 'number', 'yesno', 'list' ];

	/** The facts of an item with a box of their own: name => [ kind, the least it may be ]. The two levels live in the map `stock`. */
	const ITEM_BOXES = [
		'stock.reorder_point' => [ 'number', 0 ],
		'stock.par'           => [ 'number', 0 ],
		'sku'                 => [ 'text', null ],
		'unit_cost'           => [ 'number', 0 ],
	];

	/** The numbers of a pricing scheme with a box of their own. */
	const PRICE_BOXES = [
		'amount'     => [ 'number', null ],
		'rate'       => [ 'number', null ],
		'min_charge' => [ 'number', 0 ],
		'min'        => [ 'number', null ],
		'max'        => [ 'number', null ],
		'area_basis' => [ 'text', null ],
		'axis'       => [ 'text', null ],
	];

	// ───────────────────────────────────────────────────────── one value

	/** What kind of value this is, or '' when no box can show it: null, a map, a list of lists, words over several lines. */
	public static function kind_of( $v ): string {
		if ( is_bool( $v ) ) {
			return 'yesno';
		}
		if ( is_int( $v ) || is_float( $v ) ) {
			return 'number';
		}
		if ( is_string( $v ) ) {
			return preg_match( '/[\r\n]/', $v ) ? '' : 'text';
		}
		if ( is_array( $v ) && $v && array_keys( $v ) === range( 0, count( $v ) - 1 ) ) {
			foreach ( $v as $one ) {
				if ( ! is_string( $one ) || '' === trim( $one ) || trim( $one ) !== $one || preg_match( '/[,\r\n]/', $one ) ) {
					return '';
				}
			}
			return 'list';
		}
		return '';
	}

	/** A value as its box shows it. */
	public static function show( $v ): string {
		if ( is_bool( $v ) ) {
			return $v ? __( 'yes', 'zorderz' ) : __( 'no', 'zorderz' );
		}
		if ( is_array( $v ) ) {
			return implode( ', ', array_filter( $v, 'is_string' ) );
		}
		if ( is_int( $v ) || is_float( $v ) ) {
			$s = is_float( $v ) ? (string) json_encode( $v ) : (string) $v; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- one number, in its shortest exact form
			$s = (string) preg_replace( '/\.0+\z/', '', $s );
			return class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) ? (string) ZDZ_Business_Profile::typed_number( $s ) : $s;
		}
		return null === $v ? '' : (string) $v;
	}

	/** A typed number as a number: 5 for "5", 2.5 for "2.5"; null when it is none. */
	public static function number( string $typed ) {
		$s = trim( $typed );
		if ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'read_number' ) ) {
			$s = trim( (string) ZDZ_Business_Profile::read_number( $s, 6, false ) );
		}
		if ( ! is_numeric( $s ) || ! is_finite( (float) $s ) ) {
			return null;
		}
		$n = (float) $s;
		return floor( $n ) === $n && abs( $n ) < 1e15 ? (int) $n : $n;
	}

	/** Typed words as a value of this kind; null when they are none, and then $why says so. */
	private static function read( string $typed, string $kind, string $name, array &$why ) {
		if ( 'number' === $kind ) {
			$n = self::number( $typed );
			if ( null === $n ) {
				/* translators: 1: the name of a fact, 2: what was typed */
				$why[] = sprintf( __( '%1$s: "%2$s" is not a number.', 'zorderz' ), $name, sanitize_text_field( $typed ) );
			}
			return $n;
		}
		if ( 'yesno' === $kind ) {
			$s = strtolower( trim( $typed ) );
			if ( in_array( $s, [ 'yes', 'true', 'on', '1', strtolower( __( 'yes', 'zorderz' ) ) ], true ) ) {
				return true;
			}
			if ( in_array( $s, [ 'no', 'false', 'off', '0', '', strtolower( __( 'no', 'zorderz' ) ) ], true ) ) {
				return false;
			}
			/* translators: 1: the name of a fact, 2: what was typed */
			$why[] = sprintf( __( '%1$s: write yes or no, not "%2$s".', 'zorderz' ), $name, sanitize_text_field( $typed ) );
			return null;
		}
		if ( 'list' === $kind ) {
			return array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', $typed ) ), 'strlen' ) );
		}
		return sanitize_text_field( $typed );
	}

	// ───────────────────────────────────────────────────────── a map: boxes, rows, and the rest

	/** Can this box show this value? An empty box shows a value that is not there. */
	private static function fits( string $kind, $v ): bool {
		return null === $v || ( 'number' === $kind ? is_int( $v ) || is_float( $v ) || ( is_string( $v ) && is_numeric( $v ) ) : 'text' === self::kind_of( $v ) || is_int( $v ) );
	}

	/**
	 * A map as the form shows it.
	 *
	 * @param array $map   The stored map.
	 * @param array $boxes name => [ kind, least ]: the names with a box of their own.
	 * @return array{boxes:array<string,string>,rows:array,kept:array} The boxes that can be shown with what stands in them,
	 *                                                                 a row for every other value, and what has neither.
	 */
	public static function open_map( array $map, array $boxes = [] ): array {
		$out = [ 'boxes' => [], 'rows' => [], 'kept' => [] ];
		foreach ( $boxes as $name => $how ) {
			if ( self::fits( $how[0], $map[ $name ] ?? null ) ) {
				$out['boxes'][ $name ] = self::show( $map[ $name ] ?? null );
			}
		}
		foreach ( $map as $name => $v ) {
			$name = (string) $name;
			if ( isset( $out['boxes'][ $name ] ) ) {
				continue;
			}
			$kind = self::kind_of( $v );
			if ( '' === $kind || '' === trim( $name ) || trim( $name ) !== $name ) {
				$out['kept'][ $name ] = $v;
			} else {
				$out['rows'][] = [ 'was' => $name, 'name' => $name, 'kind' => $kind, 'value' => self::show( $v ) ];
			}
		}
		return $out;
	}

	/** What the form keeps without a row, as the text that stands in its box. */
	public static function kept_text( array $kept ): string {
		return $kept ? (string) wp_json_encode( (object) $kept, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION ) : '';
	}

	/**
	 * A map out of what the form posted.
	 *
	 * @param array    $post   [ box => [ name => typed ], row => [ rows ], kept => the text of what has no row ].
	 * @param array    $stored The map as it is stored now.
	 * @param array    $boxes  As in open_map().
	 * @param string[] $why    Sentences about what could not be read.
	 */
	public static function close_map( array $post, array $stored, array $boxes, array &$why ): array {
		$was  = self::open_map( $stored, $boxes );
		$out  = $stored;
		$rows = isset( $post['row'] ) ? array_column( $was['rows'], null, 'was' ) : [];   // no rows sent at all: none was taken out
		$done = [];
		$new  = [];
		foreach ( $was['boxes'] as $name => $shown ) {
			$typed = isset( $post['box'][ $name ] ) && is_scalar( $post['box'][ $name ] ) ? trim( (string) $post['box'][ $name ] ) : null;
			if ( null === $typed || $typed === $shown || ( 'number' === $boxes[ $name ][0] && '' !== $typed && '' !== $shown && self::number( $typed ) === self::number( $shown ) ) ) {
				continue;
			}
			if ( '' === $typed ) {
				unset( $out[ $name ] );
				continue;
			}
			$v = self::read( $typed, $boxes[ $name ][0], self::name_of( $name ), $why );
			if ( null !== $v && null !== $boxes[ $name ][1] && $v < $boxes[ $name ][1] ) {
				/* translators: 1: the name of a box, 2: the least it may be */
				$why[] = sprintf( __( '%1$s cannot be less than %2$s.', 'zorderz' ), self::name_of( $name ), self::show( $boxes[ $name ][1] ) );
			} elseif ( null !== $v ) {
				$out[ $name ] = $v;
			}
		}
		foreach ( self::list_of( $post['row'] ?? [] ) as $r ) {
			$typed = is_scalar( $r['value'] ?? null ) ? (string) $r['value'] : '';
			$name  = is_scalar( $r['name'] ?? null ) ? trim( sanitize_text_field( (string) $r['name'] ) ) : '';
			$from  = is_scalar( $r['was'] ?? null ) ? (string) $r['was'] : '';
			$kind  = in_array( $r['kind'] ?? '', self::KINDS, true ) ? $r['kind'] : 'text';
			$old   = $rows[ $from ] ?? null;
			if ( '' === $name ) {
				if ( '' !== trim( $typed ) ) {
					/* translators: %s: what was typed */
					$why[] = sprintf( __( '"%s" has no name in front of it.', 'zorderz' ), sanitize_text_field( $typed ) );
				}
				continue;   // an empty row, or one that was emptied to take it out
			}
			if ( isset( $done[ $name ] ) || isset( $was['boxes'][ $name ] ) || array_key_exists( $name, $was['kept'] ) ) {
				/* translators: %s: the name of a fact */
				$why[] = sprintf( __( '%s is there twice.', 'zorderz' ), $name );
				continue;
			}
			$done[ $name ] = true;
			$v             = $old && $old['kind'] === $kind && $old['value'] === $typed ? $stored[ $from ] : self::read( $typed, $kind, $name, $why );
			if ( $old && $from === $name ) {
				$out[ $name ] = $v;
				unset( $rows[ $from ] );
			} else {
				$new[ $name ] = $v;
			}
		}
		foreach ( array_keys( $rows ) as $gone ) {   // no row came back for it: it was taken out, or has another name now
			unset( $out[ $gone ] );
		}
		foreach ( $new as $name => $v ) {
			$out[ $name ] = $v;
		}
		$text = isset( $post['kept'] ) && is_scalar( $post['kept'] ) ? trim( str_replace( "\r\n", "\n", (string) $post['kept'] ) ) : null;
		if ( null !== $text && trim( self::kept_text( $was['kept'] ) ) !== $text ) {
			$kept = '' === $text ? [] : json_decode( $text, true );
			if ( ! is_array( $kept ) || ( $kept && isset( $kept[0] ) && array_keys( $kept ) === range( 0, count( $kept ) - 1 ) ) ) {
				$why[] = __( 'The part written as text could not be read. It has to be one JSON object, such as {"size": {"wide": 12}}.', 'zorderz' );
				return $out;
			}
			foreach ( array_keys( $was['kept'] ) as $name ) {
				unset( $out[ $name ] );
			}
			foreach ( $kept as $name => $v ) {
				if ( array_key_exists( $name, $out ) || isset( $was['boxes'][ $name ] ) ) {
					/* translators: %s: the name of a fact */
					$why[] = sprintf( __( '%s is there twice.', 'zorderz' ), $name );
				} else {
					$out[ $name ] = $v;
				}
			}
		}
		return $out;
	}

	/** What a box is called on the page. */
	public static function name_of( string $box ): string {
		$names = [
			'stock.reorder_point' => __( 'Order when down to', 'zorderz' ),
			'stock.par'           => __( 'Fill up to', 'zorderz' ),
			'sku'                 => __( 'Part number (SKU)', 'zorderz' ),
			'unit_cost'           => __( 'What one costs you', 'zorderz' ),
			'amount'              => __( 'Price', 'zorderz' ),
			'rate'                => __( 'Rate', 'zorderz' ),
			'min_charge'          => __( 'Least charge', 'zorderz' ),
			'min'                 => __( 'Never less than', 'zorderz' ),
			'max'                 => __( 'Usually not more than', 'zorderz' ),
			'area_basis'          => __( 'Area is measured in', 'zorderz' ),
			'axis'                => __( 'The steps go by', 'zorderz' ),
		];
		return $names[ $box ] ?? $box;
	}

	/** A posted list of rows, whatever was sent. */
	private static function list_of( $rows ): array {
		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : [];
	}

	// ───────────────────────────────────────────────────────── the facts of an item

	/** Attributes with the two levels taken out of the map `stock`, so that they have boxes like the others. */
	private static function flat( array $attributes ): array {
		if ( ! is_array( $attributes['stock'] ?? null ) ) {
			return $attributes;
		}
		$out = [];
		foreach ( $attributes as $name => $v ) {
			if ( 'stock' !== $name ) {
				$out[ $name ] = $v;
				continue;
			}
			foreach ( [ 'reorder_point', 'par' ] as $k ) {
				if ( isset( $v[ $k ] ) && self::fits( 'number', $v[ $k ] ) ) {
					$out[ "stock.$k" ] = $v[ $k ];
					unset( $v[ $k ] );
				}
			}
			if ( $v ) {
				$out['stock'] = $v;
			}
		}
		return $out;
	}

	/** An item's attributes as open_map() gives them. */
	public static function open_facts( array $attributes ): array {
		return self::open_map( self::flat( $attributes ), self::ITEM_BOXES );
	}

	/** An item's attributes out of the form. */
	public static function close_facts( array $post, array $stored, array &$why ): array {
		$flat = self::flat( $stored );
		$out  = self::close_map( $post, $flat, self::ITEM_BOXES, $why );
		if ( $out === $flat ) {
			return $stored;
		}
		$stock = is_array( $out['stock'] ?? null ) ? $out['stock'] : [];
		foreach ( [ 'reorder_point', 'par' ] as $k ) {
			if ( isset( $out[ "stock.$k" ] ) ) {
				if ( isset( $out['stock'] ) && ! is_array( $out['stock'] ) ) {
					/* translators: %s: the name of a fact */
					$why[] = sprintf( __( 'A fact called %s is in the way of the two stock levels. Give it another name first.', 'zorderz' ), 'stock' );
				}
				$stock[ $k ] = $out[ "stock.$k" ];
			}
			unset( $out[ "stock.$k" ] );
		}
		if ( $stock ) {
			$out['stock'] = $stock;
		}
		return $out;
	}

	// ───────────────────────────────────────────────────────── what an item is made of

	/** Can a row show this entry? One item and a number; a whole group ("subtype:...") has no row. */
	private static function made_fits( $entry ): bool {
		return is_array( $entry ) && is_string( $entry['item_id'] ?? null ) && '' !== $entry['item_id'] && 0 !== strpos( $entry['item_id'], 'subtype:' )
			&& self::fits( 'number', $entry['qty_per_unit'] ?? 'none' ) && ( ! isset( $entry['uom'] ) || 'text' === self::kind_of( $entry['uom'] ) );
	}

	/** @return array{rows:array,kept:array<int,mixed>} */
	public static function open_made( array $consumes ): array {
		$out = [ 'rows' => [], 'kept' => [] ];
		foreach ( array_values( $consumes ) as $i => $c ) {
			if ( self::made_fits( $c ) ) {
				$out['rows'][] = [ 'was' => $i . ':' . $c['item_id'], 'item_id' => $c['item_id'], 'qty' => self::show( $c['qty_per_unit'] ), 'uom' => (string) ( $c['uom'] ?? '' ) ];
			} else {
				$out['kept'][ $i ] = $c;
			}
		}
		return $out;
	}

	/** Choose this in place of an item's id for "this item itself": sold as it stands on the shelf. */
	const ITSELF = '@self';

	/**
	 * What an item is made of, out of the form.
	 *
	 * @param mixed    $rows    The posted rows; null when none were sent at all, and then nothing changes.
	 * @param array    $drop    Numbers of kept entries that were ticked to go.
	 * @param array    $stored  `consumes` as it is stored now.
	 * @param string   $own_id  The id of the item itself.
	 * @param callable $unit_of item id => its word for one ("sheet"), '' when unknown.
	 * @param string[] $why     Sentences about what could not be read.
	 */
	public static function close_made( $rows, array $drop, array $stored, string $own_id, callable $unit_of, array &$why ): array {
		if ( null === $rows ) {
			return $stored;
		}
		$stored = array_values( $stored );
		$was    = self::open_made( $stored );
		$shown  = array_column( $was['rows'], null, 'was' );
		$back   = [];
		$new    = [];
		foreach ( self::list_of( $rows ) as $r ) {
			$r  = array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, $r ) + [ 'was' => '', 'item_id' => '', 'qty' => '', 'uom' => '' ];
			$id = self::ITSELF === $r['item_id'] ? $own_id : sanitize_text_field( $r['item_id'] );
			if ( '' === $id && '' === $r['qty'] ) {
				continue;   // an empty row, or one that was emptied to take it out
			}
			$old = isset( $shown[ $r['was'] ] ) && ! isset( $back[ $r['was'] ] ) ? $shown[ $r['was'] ] : null;
			if ( '' === $id ) {
				/* translators: %s: a quantity */
				$why[] = sprintf( __( 'Pick the item of which %s are used.', 'zorderz' ), sanitize_text_field( $r['qty'] ) );
				continue;
			}
			$entry = $old ? $stored[ (int) $r['was'] ] : [];
			if ( $old && $old['item_id'] === $id && $old['qty'] === $r['qty'] && $old['uom'] === $r['uom'] ) {
				$back[ $r['was'] ] = $entry;
				continue;
			}
			$n = $old && $old['qty'] === $r['qty'] ? $entry['qty_per_unit'] : self::number( $r['qty'] );
			if ( null === $n || ( $n <= 0 && ( ! $old || $old['qty'] !== $r['qty'] ) ) ) {
				/* translators: %s: an item's id */
				$why[] = sprintf( __( 'Say how many of %s go into one: a number above 0.', 'zorderz' ), $id );
				continue;
			}
			$unit  = sanitize_text_field( $r['uom'] );
			$entry = [ 'item_id' => $id, 'qty_per_unit' => $n, 'uom' => '' !== $unit ? $unit : ( (string) $unit_of( $id ) ?: 'each' ) ] + $entry;
			if ( $old ) {
				$back[ $r['was'] ] = $entry;
			} else {
				$new[] = $entry;
			}
		}
		$out = [];
		foreach ( $stored as $i => $c ) {
			$key = is_array( $c ) && is_string( $c['item_id'] ?? null ) ? $i . ':' . $c['item_id'] : '';
			if ( isset( $was['kept'][ $i ] ) || array_key_exists( $i, $was['kept'] ) ) {
				if ( ! in_array( (string) $i, array_map( 'strval', $drop ), true ) ) {
					$out[] = $c;
				}
			} elseif ( isset( $back[ $key ] ) ) {
				$out[] = $back[ $key ];
			}
		}
		return array_merge( $out, $new );
	}

	// ───────────────────────────────────────────────────────── the numbers of a price

	/** The steps of a price as rows, or null when one of them cannot be shown (then all are kept as they are: their order counts). */
	public static function open_steps( $tiers ): ?array {
		if ( null === $tiers ) {
			return [];
		}
		if ( ! is_array( $tiers ) ) {
			return null;
		}
		$out = [];
		foreach ( array_values( $tiers ) as $i => $t ) {
			if ( ! is_array( $t ) || ! self::fits( 'number', $t['up_to'] ?? null ) || ! isset( $t['amount'] ) || ! self::fits( 'number', $t['amount'] ) ) {
				return null;
			}
			$out[] = [ 'was' => (string) $i, 'up_to' => self::show( $t['up_to'] ?? null ), 'amount' => self::show( $t['amount'] ) ];
		}
		return $out;
	}

	/** The steps out of the form, the lowest first and the open one last. */
	private static function close_steps( $rows, array $stored, array &$why ): array {
		$shown = self::open_steps( $stored );
		$out   = [];
		$same  = true;
		$open  = 0;
		$n     = 0;
		foreach ( self::list_of( $rows ) as $r ) {
			$r = array_map( static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; }, $r ) + [ 'was' => '', 'up_to' => '', 'amount' => '' ];
			if ( '' === $r['up_to'] && '' === $r['amount'] ) {
				continue;
			}
			$old  = '' !== $r['was'] && isset( $shown[ (int) $r['was'] ] ) ? $shown[ (int) $r['was'] ] : null;
			$same = $same && $old && (int) $r['was'] === $n && $old['up_to'] === $r['up_to'] && $old['amount'] === $r['amount'];
			$to   = '' === $r['up_to'] ? null : self::number( $r['up_to'] );
			$amt  = self::number( $r['amount'] );
			if ( null === $amt || ( '' !== $r['up_to'] && null === $to ) ) {
				$why[] = __( 'Each step needs a price, and "up to" is a number or empty.', 'zorderz' );
				return $stored;
			}
			$open += null === $to ? 1 : 0;
			$out[] = [ 'up_to' => $to, 'amount' => $amt ] + ( $old ? array_values( $stored )[ (int) $r['was'] ] : [] );
			$n++;
		}
		if ( $same && $n === count( $shown ) ) {
			return $stored;
		}
		if ( $open > 1 ) {
			$why[] = __( 'Only one step can be open ("up to" empty): it is the price of everything above the others.', 'zorderz' );
			return $stored;
		}
		usort( $out, static function ( $a, $b ) { return ( $a['up_to'] ?? INF ) <=> ( $b['up_to'] ?? INF ); } );
		return $out;
	}

	/** A scheme's params as open_map() gives them, and `steps`: rows, or null when they are kept as they are. */
	public static function open_price( array $params ): array {
		$steps = self::open_steps( $params['tiers'] ?? null );
		$rest  = $params;
		if ( null !== $steps ) {
			unset( $rest['tiers'] );
		}
		return self::open_map( $rest, self::PRICE_BOXES ) + [ 'steps' => $steps ];
	}

	/** A scheme's params out of the form. */
	public static function close_price( array $post, array $stored, array &$why ): array {
		$steps = self::open_steps( $stored['tiers'] ?? null );
		$rest  = $stored;
		if ( null !== $steps ) {
			unset( $rest['tiers'] );
		}
		$out = self::close_map( $post, $rest, self::PRICE_BOXES, $why );
		if ( null === $steps ) {
			return $out;
		}
		$old = is_array( $stored['tiers'] ?? null ) ? $stored['tiers'] : [];
		$now = isset( $post['step'] ) ? self::close_steps( $post['step'], $old, $why ) : $old;
		if ( $out === $rest && $now === $old ) {
			return $stored;
		}
		if ( isset( $out['tiers'] ) ) {
			/* translators: %s: the name of a fact */
			$why[] = sprintf( __( '%s is there twice.', 'zorderz' ), 'tiers' );
		} elseif ( $now || array_key_exists( 'tiers', $stored ) ) {
			$out['tiers'] = $now;
		}
		return $out;
	}

	// ───────────────────────────────────────────────────────── words

	/** A map in one line for a list: "Rate 25 · Never less than 25"; steps as "up to 5: 30, above: 20". */
	public static function said( array $params ): string {
		$open = self::open_price( $params );
		$out  = [];
		foreach ( array_filter( $open['boxes'], 'strlen' ) as $name => $v ) {
			$out[] = self::name_of( (string) $name ) . ' ' . $v;
		}
		if ( $open['steps'] ) {
			$out[] = implode( ', ', array_map( static function ( $s ) {
				/* translators: 1: a quantity, 2: a price */
				return '' === $s['up_to'] ? sprintf( __( 'above: %s', 'zorderz' ), $s['amount'] ) : sprintf( __( 'up to %1$s: %2$s', 'zorderz' ), $s['up_to'], $s['amount'] );
			}, $open['steps'] ) );
		}
		foreach ( $open['rows'] as $r ) {
			$out[] = $r['name'] . ' ' . $r['value'];
		}
		return implode( ' · ', array_merge( $out, array_map( 'strval', array_keys( $open['kept'] ) ) ) );
	}

	/** Typed lines as a list of aliases. An alias that was there and has a way of matching of its own keeps it. */
	public static function close_aliases( string $typed, array $stored ): array {
		$own = [];
		foreach ( $stored as $a ) {
			if ( is_array( $a ) ) {
				$own[ (string) ( $a['value'] ?? '' ) ] = $a;
			}
		}
		$out = [];
		foreach ( preg_split( '/\r\n|\r|\n/', $typed ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line ) {
				$out[] = $own[ $line ] ?? $line;
			}
		}
		return $out;
	}

	/** A mark of what is stored now, so that a form opened on an older state does not write over somebody else's change. */
	public static function stamp( ?array $stored ): string {
		return $stored ? substr( md5( (string) wp_json_encode( $stored ) ), 0, 16 ) : '';
	}
}
