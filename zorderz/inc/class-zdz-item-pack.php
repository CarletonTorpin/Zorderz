<?php
/**
 * ZDZ_Item_Pack: the catalog itself out of an Identity Pack. catalog.yml, `subtypes` and `items`.
 *
 *   subtypes:
 *     - { id: lamps, name: Lamps }                      type: product or service; scope: global or one_off
 *   items:
 *     - id: example-table-lamp                          without one it is made of the name
 *       name: Table lamp
 *       type: product                                   product or service
 *       subtype: lamps
 *       words: [table lamp, bedside lamp]               what it is called on paper, besides its name
 *       not_words: [lamp shade]                         with one of these on the line it is not this item
 *       unit: [lamp, lamps]                             one of it, and several
 *       counted: true                                   it is counted, as pieces sold
 *       sells: standalone                               standalone, component, or both
 *       priority: 60                                    which of two items wins when both could be meant
 *       part_of: example-lamp-set                       the item it is a kind of
 *       made_of: [{ item: example-bulb, qty: 1 }]       what one of it takes from the shelf
 *       facts: { brand: Example Brand, bench_payable: true }
 *       ids: { crm: 1234 }                              its ids in other systems
 *       in_use: true
 *
 * An item the catalog has already keeps every field the pack does not name, and every fact. Items the pack does not name are
 * not touched. What an item costs is refused here, because everybody who signs in can read the catalog: costs.yml carries it.
 * Prices are the price book's, and the pricing schemes'.
 *
 * Taking the pack back puts each item back that nobody has changed since, and takes away those it brought.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Item_Pack {

	/** What a row of `items` can say => the Item Engine's field. `unit` stands for two. */
	const KEYS = [
		'name'      => 'display_name',
		'type'      => 'type',
		'subtype'   => 'subtype',
		'words'     => 'aliases',
		'not_words' => 'negative_aliases',
		'unit'      => 'unit_noun_singular',
		'counted'   => 'countable',
		'sells'     => 'sellable',
		'priority'  => 'match_priority',
		'part_of'   => 'parent_item_id',
		'made_of'   => 'consumes',
		'facts'     => 'attributes',
		'ids'       => 'external_refs',
		'in_use'    => 'active',
	];

	const MAX_ITEMS = 3000;
	const MAX_WORDS = 200;

	/** A new item, before the pack says anything about it. */
	const BLANK = [
		'type' => 'product', 'subtype' => '', 'display_name' => '', 'aliases' => [], 'negative_aliases' => [], 'attributes' => [], 'sellable' => 'standalone', 'consumes' => [], 'pricing_scheme_id' => '',
		'rules' => [], 'external_refs' => [], 'unit_noun_singular' => '', 'unit_noun_plural' => '', 'parent_item_id' => '', 'match_priority' => 50, 'countable' => false, 'active' => true, 'sort_order' => 0,
	];

	public static function init(): void {
		add_filter( 'zdz_identity_pack_consumers', [ __CLASS__, 'register' ] );
	}

	public static function register( $consumers ) {
		$consumers                  = is_array( $consumers ) ? $consumers : [];
		$consumers['catalog-items'] = [
			'label'    => __( 'Catalog', 'zorderz' ),
			'files'    => [ 'catalog' ],
			'paths'    => [ 'catalog' => [ 'items', 'subtypes' ] ],
			'preview'  => [ __CLASS__, 'preview' ],
			'apply'    => [ __CLASS__, 'apply' ],
			'snapshot' => [ __CLASS__, 'snapshot' ],
			'restore'  => [ __CLASS__, 'restore' ],
		];
		return $consumers;
	}

	/* ── reading ── */

	/**
	 * What the pack says, against the catalog as it is.
	 *
	 * @return array{items:array<string,array>,subtypes:array<string,array>,refused:array}
	 *   items:    id => { was: item|null, now: item }  only those that would change
	 *   subtypes: slug => { was: row|null, now: { label, scope, type, match_priority } }  those named and those that items need
	 */
	public static function read( array $files ): array {
		$out  = [ 'items' => [], 'subtypes' => [], 'refused' => [] ];
		$cat  = is_array( $files['catalog'] ?? null ) ? $files['catalog'] : [];
		$no   = static function ( string $path, string $why ) use ( &$out ): void { $out['refused'][] = [ 'path' => $path, 'why' => $why ]; };
		$have = array_column( ZDZ_Item_Engine::subtypes(), null, 'slug' );
		$said = [];
		foreach ( self::rows( $cat, 'subtypes', $no ) as $i => $r ) {
			$slug = ZDZ_Item_Engine::slug( self::text( $r['id'] ?? $r['name'] ?? '' ) );
			$was  = $have[ $slug ] ?? null;
			$type = $r['type'] ?? $was['type'] ?? 'product';
			$in   = $r['scope'] ?? $was['scope'] ?? 'global';
			if ( '' === $slug || isset( $said[ $slug ] ) || ! in_array( $type, ZDZ_Item_Engine::TYPES, true ) || ! in_array( $in, ZDZ_Item_Engine::SCOPES, true ) ) {
				$no( 'subtypes.' . ( '' !== $slug ? $slug : $i ), __( 'A kind of goods needs an id or a name, once. Its type is product or service, its scope global or one_off.', 'zorderz' ) );
				continue;
			}
			$name          = self::text( $r['name'] ?? '' );
			$said[ $slug ] = [ 'label' => '' !== $name ? $name : (string) ( $was['label'] ?? self::from_slug( $slug ) ), 'scope' => $in, 'type' => $type, 'match_priority' => (int) ( $was['match_priority'] ?? 50 ) ];
		}
		$all = ZDZ_Item_Engine::all( [ 'active' => true ] ) + ZDZ_Item_Engine::all( [ 'active' => false ] );
		$ids = [];
		foreach ( self::rows( $cat, 'items', $no ) as $i => $r ) {
			$id   = ZDZ_Item_Engine::slug( self::text( $r['id'] ?? $r['name'] ?? '' ) );
			$path = 'items.' . ( '' !== $id ? $id : $i );
			if ( '' === $id || isset( $ids[ $id ] ) ) {
				$no( $path, '' === $id ? __( 'An item needs an id or a name.', 'zorderz' ) : __( 'It is in the file twice.', 'zorderz' ) );
				continue;
			}
			$ids[ $id ] = true;
			$was        = $all[ $id ] ?? null;
			if ( ! $was && '' === self::text( $r['name'] ?? '' ) ) {
				$no( $path, __( 'A new item needs a name.', 'zorderz' ) );
				continue;
			}
			$now = self::item( $id, $r, $was, $path, $no );
			if ( ! $was || self::bare( $was ) !== self::bare( $now ) ) {
				$out['items'][ $id ] = [ 'was' => $was, 'now' => $now ];
			}
		}
		// Saving an item writes its subtype again, so each one an item stands in is said as it is to be.
		foreach ( $out['items'] as $x ) {
			$slug = $x['now']['subtype'];
			if ( '' !== $slug && ! isset( $said[ $slug ] ) ) {
				$said[ $slug ] = isset( $have[ $slug ] ) ? array_intersect_key( $have[ $slug ], [ 'label' => 1, 'scope' => 1, 'type' => 1, 'match_priority' => 1 ] )
					: [ 'label' => self::from_slug( $slug ), 'scope' => 'global', 'type' => $x['now']['type'], 'match_priority' => 50 ];
			}
		}
		foreach ( $said as $slug => $now ) {
			$out['subtypes'][ $slug ] = [ 'was' => $have[ $slug ] ?? null, 'now' => $now ];
		}
		return $out;
	}

	/** The rows of one list; anything that is no list of maps is refused. */
	private static function rows( array $cat, string $key, callable $no ): array {
		$v = $cat[ $key ] ?? [];
		if ( '' === $v || [] === $v || null === $v ) {
			return [];
		}
		$ok = is_array( $v ) && count( $v ) <= self::MAX_ITEMS && ! array_filter( $v, static function ( $r ) { return ! is_array( $r ); } );
		if ( ! $ok ) {
			$no( $key, __( 'A list is needed here, each entry with its id and its name.', 'zorderz' ) );
			return [];
		}
		return array_values( $v );
	}

	private static function text( $v ): string {
		return is_scalar( $v ) && ! is_bool( $v ) ? mb_substr( sanitize_text_field( (string) $v ), 0, 190 ) : '';
	}

	private static function from_slug( string $slug ): string {
		return ucwords( str_replace( [ '-', '_' ], ' ', $slug ) );
	}

	/** One item as it would be: what it is now, with what the row says. */
	private static function item( string $id, array $r, ?array $was, string $path, callable $no ): array {
		$it = [ 'id' => $id ] + ( $was ?? self::BLANK );
		foreach ( $r as $k => $v ) {
			$at  = $path . '.' . $k;
			$bad = static function ( string $why ) use ( $no, $at ): void { $no( $at, $why ); };
			switch ( $k ) {
				case 'id':
					break;
				case 'name':
					$it['display_name'] = '' !== self::text( $v ) ? self::text( $v ) : $it['display_name'];
					break;
				case 'type':
				case 'sells':
					$known = 'type' === $k ? ZDZ_Item_Engine::TYPES : ZDZ_Item_Engine::SELLABLE;
					if ( in_array( $v, $known, true ) ) {
						$it[ self::KEYS[ $k ] ] = $v;
					} else {
						/* translators: %s: the words that can stand here */
						$bad( sprintf( __( 'One of these is needed here: %s.', 'zorderz' ), implode( ', ', $known ) ) );
					}
					break;
				case 'subtype':
				case 'part_of':
					$it[ self::KEYS[ $k ] ] = ZDZ_Item_Engine::slug( self::text( $v ) );
					break;
				case 'words':
				case 'not_words':
					$it[ self::KEYS[ $k ] ] = self::words( $v );
					break;
				case 'unit':
					$u = is_array( $v ) ? array_values( $v ) : [ $v, $v ];
					if ( count( $u ) > 2 || '' === self::text( $u[0] ?? '' ) ) {
						$bad( __( 'The word for one of it, and the word for several.', 'zorderz' ) );
					} else {
						$it['unit_noun_singular'] = self::text( $u[0] );
						$it['unit_noun_plural']   = self::text( $u[1] ?? $u[0] );
					}
					break;
				case 'counted':
				case 'in_use':
					if ( is_bool( $v ) ) {
						$it[ self::KEYS[ $k ] ] = $v;
					} else {
						$bad( __( 'true or false is needed here.', 'zorderz' ) );
					}
					break;
				case 'priority':
					if ( is_int( $v ) && $v >= 0 && $v <= 1000 ) {
						$it['match_priority'] = $v;
					} else {
						$bad( __( 'A whole number from 0 to 1000 is needed here.', 'zorderz' ) );
					}
					break;
				case 'made_of':
					$made = self::made_of( $v );
					if ( null === $made ) {
						$bad( __( 'A list of items is needed here, each with how many go into one.', 'zorderz' ) );
					} else {
						$it['consumes'] = $made;
					}
					break;
				case 'facts':
				case 'ids':
					if ( ! is_array( $v ) || ( $v && array_keys( $v ) === range( 0, count( $v ) - 1 ) ) ) {
						$bad( __( 'Names with a value each are needed here.', 'zorderz' ) );
						break;
					}
					$costs = 'facts' === $k ? array_intersect_key( $v, array_flip( ZDZ_Item_Engine::COST_ATTRS ) ) : [];
					if ( $costs ) {
						/* translators: %s: names of facts */
						$bad( sprintf( __( 'Costs belong in costs.yml, because everybody who signs in can read the catalog: %s.', 'zorderz' ), implode( ', ', array_keys( $costs ) ) ) );
					}
					$it[ self::KEYS[ $k ] ] = array_merge( $it[ self::KEYS[ $k ] ], self::clean( array_diff_key( $v, $costs ) ) );
					break;
				default:
					/* translators: %s: the words that can stand here */
					$bad( sprintf( __( 'Not known here. An item can say: %s.', 'zorderz' ), implode( ', ', array_merge( [ 'id' ], array_keys( self::KEYS ) ) ) ) );
			}
		}
		return $it;
	}

	/** Words an item goes by, each once: texts, or { value, match_mode } as the Item Engine keeps them. */
	private static function words( $v ): array {
		$out = [];
		foreach ( is_array( $v ) ? $v : explode( ',', self::text( $v ) ) as $w ) {
			$word = self::text( is_array( $w ) ? ( $w['value'] ?? '' ) : $w );
			$mode = is_array( $w ) ? ( $w['match_mode'] ?? '' ) : '';
			if ( '' !== $word ) {
				$out[ mb_strtolower( $word ) ] = in_array( $mode, [ 'substring', 'word_boundary', 'exact' ], true ) ? [ 'value' => $word, 'match_mode' => $mode ] : $word;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_WORDS );
	}

	private static function made_of( $v ): ?array {
		$out = [];
		foreach ( is_array( $v ) ? $v : [ null ] as $r ) {
			$id = is_array( $r ) ? ZDZ_Item_Engine::slug( self::text( $r['item'] ?? '' ) ) : '';
			$n  = $r['qty'] ?? 1;
			if ( '' === $id || ! is_numeric( $n ) || (float) $n <= 0 ) {
				return null;
			}
			$out[] = [ 'item_id' => $id, 'qty_per_unit' => $n + 0, 'uom' => '' !== self::text( $r['unit'] ?? '' ) ? self::text( $r['unit'] ) : 'each' ];
		}
		return $out;
	}

	/** Facts as they are kept: names and values as in the file, texts without markup. */
	private static function clean( array $v, int $depth = 0 ): array {
		$out = [];
		foreach ( $v as $k => $x ) {
			$k = is_int( $k ) ? $k : self::text( $k );
			if ( '' !== $k && ( ! is_array( $x ) || $depth < 4 ) ) {
				$out[ $k ] = is_array( $x ) ? self::clean( $x, $depth + 1 ) : ( is_string( $x ) ? mb_substr( sanitize_text_field( $x ), 0, 1000 ) : $x );
			}
		}
		return $out;
	}

	/** An item's own fields as one text, to tell whether two are the same. */
	private static function bare( array $it ): string {
		$it = array_intersect_key( $it + self::BLANK, self::BLANK );
		ksort( $it );
		return (string) wp_json_encode( $it );
	}

	/* ── the four calls of the registry ── */

	public static function preview( array $files ): array {
		$r    = self::read( $files );
		$rows = [];
		$row  = static function ( string $path, $from, $to ) use ( &$rows ): void { $rows[] = [ 'file' => 'catalog', 'path' => $path, 'from' => $from, 'to' => $to ]; };
		foreach ( $r['subtypes'] as $slug => $x ) {
			if ( ! $x['was'] || $x['was']['label'] !== $x['now']['label'] || $x['was']['scope'] !== $x['now']['scope'] || $x['was']['type'] !== $x['now']['type'] ) {
				$row( 'subtypes.' . $slug, $x['was'] ? $x['was']['label'] . ' (' . $x['was']['type'] . ')' : __( '(not there)', 'zorderz' ), $x['now']['label'] . ' (' . $x['now']['type'] . ')' );
			}
		}
		$fields = array_flip( self::KEYS ) + [ 'unit_noun_plural' => 'unit' ];
		foreach ( $r['items'] as $id => $x ) {
			$was = $x['was'] ?? self::BLANK;
			if ( ! $x['was'] ) {
				$say = [ $x['now']['display_name'], $x['now']['type'], $x['now']['subtype'], implode( ', ', array_map( [ __CLASS__, 'word' ], $x['now']['aliases'] ) ), $x['now']['countable'] ? __( 'counted', 'zorderz' ) : '' ];
				$row( 'items.' . $id, __( '(not there)', 'zorderz' ), implode( ' · ', array_filter( $say, 'strlen' ) ) );
				$was = array_intersect_key( $x['now'], array_flip( [ 'display_name', 'type', 'subtype', 'aliases', 'countable' ] ) ) + $was;
			}
			foreach ( $fields as $field => $key ) {
				if ( $was[ $field ] !== $x['now'][ $field ] ) {
					$row( 'items.' . $id . '.' . $key, ZDZ_Identity_Pack::show( $was[ $field ] ), ZDZ_Identity_Pack::show( $x['now'][ $field ] ) );
				}
			}
		}
		foreach ( $r['refused'] as $x ) {
			$rows[] = [ 'file' => 'catalog', 'kind' => 'refused' ] + $x;
		}
		return $rows;
	}

	private static function word( $w ): string {
		return (string) ( is_array( $w ) ? $w['value'] : $w );
	}

	public static function apply( array $files ): array {
		$r    = self::read( $files );
		$msgs = [];
		$done = 0;
		foreach ( $r['items'] as $x ) {
			$ok    = ZDZ_Item_Engine::save_item( [ 'subtype_label' => $r['subtypes'][ $x['now']['subtype'] ]['now']['label'] ?? '' ] + $x['now'] );
			$done += true === $ok ? 1 : 0;
			if ( is_wp_error( $ok ) ) {
				$msgs[] = sprintf( '%s: %s', $x['now']['id'], $ok->get_error_message() );
			}
		}
		foreach ( $r['subtypes'] as $slug => $x ) {
			ZDZ_Item_Engine::ensure_subtype( $slug, $x['now']['label'], $x['now']['scope'], $x['now']['type'], $x['now']['match_priority'] );
		}
		if ( $done ) {
			/* translators: %d: how many items */
			array_unshift( $msgs, sprintf( __( 'Catalog: %d items added or changed.', 'zorderz' ), $done ) );
		} elseif ( $r['subtypes'] ) {
			array_unshift( $msgs, __( 'Catalog: the kinds of goods are in place.', 'zorderz' ) );
		}
		foreach ( $r['refused'] as $x ) {
			/* translators: 1: a place in a file, 2: why it was refused */
			$msgs[] = sprintf( __( 'Catalog: %1$s refused. %2$s', 'zorderz' ), $x['path'], $x['why'] );
		}
		return $msgs;
	}

	public static function snapshot( array $files ): array {
		$r = self::read( $files );
		return [ 'items' => $r['items'], 'subtypes' => $r['subtypes'] ];
	}

	public static function restore( $kept ): array {
		$since = [];
		foreach ( (array) ( $kept['items'] ?? [] ) as $id => $x ) {
			$is = ZDZ_Item_Engine::get( $id );
			if ( ! $is || self::bare( $is ) !== self::bare( $x['now'] ) ) {
				$since[] = $id;
			} elseif ( $x['was'] ) {
				ZDZ_Item_Engine::save_item( [ 'subtype_label' => $kept['subtypes'][ $x['was']['subtype'] ]['was']['label'] ?? '' ] + $x['was'] );
			} else {
				ZDZ_Item_Engine::delete_item( $id );
			}
		}
		$used = array_column( ZDZ_Item_Engine::all( [ 'active' => true ] ) + ZDZ_Item_Engine::all( [ 'active' => false ] ), 'subtype' );
		foreach ( (array) ( $kept['subtypes'] ?? [] ) as $slug => $x ) {
			if ( $x['was'] ) {
				ZDZ_Item_Engine::ensure_subtype( $slug, $x['was']['label'], $x['was']['scope'], $x['was']['type'], $x['was']['match_priority'] );
			} elseif ( ! in_array( $slug, $used, true ) ) {
				ZDZ_Item_Engine::delete_subtype( $slug );
			}
		}
		/* translators: %s: item ids */
		return $since ? [ sprintf( __( 'Changed since, so left as they are: %s.', 'zorderz' ), implode( ', ', $since ) ) ] : [];
	}
}

ZDZ_Item_Pack::init();
