<?php
/**
 * ZCC_Cost_File: the cost book in one piece. Out of the site and into it as a CSV file, and into it from an Identity Pack.
 *
 * THE CSV has one row for each catalog item that can have a cost, those without one too, so that the empty ones can be filled
 * in a spreadsheet and brought back:
 *
 *   item             the item's id in the catalog; the only column a file must have
 *   name             for the person who fills it in; not read back
 *   kind             each, percent, or formula; without it the filled column says which
 *   cost             what a piece costs, or the number `cost` stands for in the formula
 *   percent          the share of what is billed
 *   formula          with width_in, height_in, quantity, and cost
 *   usual_width_in, usual_height_in   the size for a line that says none
 *   source           where the figure comes from
 *   in_use           "no" switches the cost off
 *   from             the month it counts from, "2027-01"; empty: every month that is not locked
 *
 * Numbers stand in it as the business writes them. A file with other signs between its columns (; or a tab) is read too. An
 * item the file leaves out, or leaves without a cost, stays as it is: a file takes nothing away. What would change is shown
 * first, and written when a person says so.
 *
 * AN IDENTITY PACK carries the same in costs.yml, never in the catalog, which everybody who signs in can read:
 *
 *   cost_book:
 *     - { item: example-lamp, cost: 12.50, source: "Example supplier, spring list" }
 *     - { item: example-fitting, percent: 40 }
 *     - { item: example-shade, formula: width_in * height_in * cost, cost: 0.03, usual_size: [24, 14] }
 *     - { item: example-old, cost: 5, in_use: false }
 *     - { item: example-lamp-brass, cost: 14.75, from: 2027-01 }
 *
 * `usual_size` is a width and a height in inches, or a text with its unit ("60 x 35 cm"). The item has to be in the catalog, or
 * in the catalog.yml of the same pack. Items the pack does not name keep what they have. Taking the pack back puts each entry
 * back that nobody has changed since.
 *
 * Every value goes through ZCC_Cost_Book::check(), as on the screen.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-cost-book.php';

class ZCC_Cost_File {

	const COLUMNS   = [ 'item', 'name', 'kind', 'cost', 'percent', 'formula', 'usual_width_in', 'usual_height_in', 'source', 'in_use', 'from' ];
	const MAX_ROWS  = 5000;
	const MAX_BYTES = 1048576;
	const PACK_KEYS = [ 'item', 'cost', 'percent', 'formula', 'usual_size', 'source', 'in_use', 'from' ];

	/* ── the CSV ── */

	/** The items that can have a cost: id => item, by their names. */
	public static function items(): array {
		$all = array_filter( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [], [ 'ZCC_Cost_Book', 'takes_cost' ] );
		uasort( $all, static function ( $a, $b ) { return strcasecmp( (string) $a['display_name'], (string) $b['display_name'] ); } );
		return $all;
	}

	/** The whole book as a file. */
	public static function csv(): string {
		$out = "\xEF\xBB\xBF" . ZDZ_Csv::line( self::COLUMNS );   // the mark by which a spreadsheet knows the accents
		foreach ( self::items() as $id => $item ) {
			$out .= ZDZ_Csv::line( self::cells( (string) $id, (string) $item['display_name'], ZCC_Cost_Book::cost_attrs( (string) $id, $item ) ) );
		}
		return $out;
	}

	private static function cells( string $id, string $name, array $e ): array {
		$kind = ZCC_Cost_Book::kind_of( $e );
		$n    = static function ( string $k ) use ( $e ): string { return isset( $e[ $k ] ) && (float) $e[ $k ] > 0 ? ZCC_Cost_Book::typed( (float) $e[ $k ], 6 ) : ''; };
		return [
			$id,
			$name,
			$kind,
			'percent' !== $kind && isset( $e['cost'] ) ? ZCC_Cost_Book::typed( (float) $e['cost'], 6 ) : '',
			'percent' === $kind ? ZCC_Cost_Book::typed( (float) ( $e['cost_percent'] ?? $e['cost'] ?? 0 ) ) : '',
			'formula' === $kind ? (string) $e['cost_formula'] : '',
			$n( 'cost_width_in' ),
			$n( 'cost_height_in' ),
			(string) ( $e['source'] ?? '' ),
			empty( $e['off'] ) ? '' : 'no',
			(string) ( $e['from'] ?? '' ),
		];
	}

	/**
	 * What a file says. Nothing is written.
	 *
	 * @return array{changes:array<string,array>,errors:string[],same:int,empty:int}  changes: item id => entry
	 */
	public static function read( string $text ): array {
		$out = [ 'changes' => [], 'errors' => [], 'same' => 0, 'empty' => 0 ];
		$bad = static function ( string $why ) use ( $out ): array { return [ 'errors' => [ $why ] ] + $out; };
		if ( strlen( $text ) > self::MAX_BYTES || 1 !== preg_match( '//u', $text ) ) {
			return $bad( __( 'The file is not UTF-8 text, or larger than 1 MB. Save it as "CSV UTF-8" and try again.', 'zorderz' ) );
		}
		$text  = (string) preg_replace( '/^\x{FEFF}/u', '', $text );
		$first = (string) strtok( $text, "\r\n" );
		$sep   = ',';
		foreach ( [ ';', "\t" ] as $c ) {
			$sep = substr_count( $first, $c ) > substr_count( $first, $sep ) ? $c : $sep;
		}
		$fh = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- memory, not a file of the site
		fwrite( $fh, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- as above
		rewind( $fh );
		$head = array_map( static function ( $h ) { return str_replace( [ ' ', '-' ], '_', strtolower( trim( (string) $h ) ) ); }, (array) fgetcsv( $fh, 0, $sep, '"', '' ) );
		$at   = array_flip( array_intersect( $head, self::COLUMNS ) );
		if ( ! isset( $at['item'] ) ) {
			return $bad( __( 'The first row must name the columns, "item" among them. Download the file from here and fill it in.', 'zorderz' ) );
		}
		$seen = [];
		for ( $n = 2; false !== ( $row = fgetcsv( $fh, 0, $sep, '"', '' ) ); $n++ ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition -- the row is read here
			if ( $n > self::MAX_ROWS + 1 ) {
				$out['errors'][] = __( 'The file has more rows than a cost book can have. The rest was not read.', 'zorderz' );
				break;
			}
			$get = static function ( string $k ) use ( $row, $at ): string { return isset( $at[ $k ] ) ? trim( ZDZ_Csv::read( (string) ( $row[ $at[ $k ] ] ?? '' ) ) ) : ''; };
			$say = static function ( string $why ) use ( &$out, $n, $get ): void {
				/* translators: 1: the number of a row, 2: an item id, 3: what is wrong */
				$out['errors'][] = sprintf( __( 'Row %1$d, %2$s: %3$s', 'zorderz' ), $n, $get( 'item' ), $why );
			};
			$id  = ZCC_Cost_Book::id( $get( 'item' ) );
			if ( '' === $id ) {
				continue;
			}
			$item = zcc_item_get( $id );
			if ( ! is_array( $item ) || isset( $seen[ $id ] ) ) {
				$say( is_array( $item ) ? __( 'It is in the file twice.', 'zorderz' ) : __( 'There is no catalog item with that id.', 'zorderz' ) );
				continue;
			}
			$seen[ $id ] = true;
			$in          = [ 'kind' => strtolower( $get( 'kind' ) ), 'formula' => $get( 'formula' ), 'source' => $get( 'source' ), 'from' => (string) preg_replace( '/^(\d{4}-\d{2})-\d{2}$/', '$1', $get( 'from' ) ), 'off' => in_array( strtolower( $get( 'in_use' ) ), [ 'no', 'false', 'off', '0', 'n', strtolower( __( 'no', 'zorderz' ) ) ], true ) ];
			$unread      = false;
			foreach ( [ 'cost' => 'cost', 'percent' => 'percent', 'w' => 'usual_width_in', 'h' => 'usual_height_in' ] as $k => $col ) {
				$typed = $get( $col );
				$plain = '' === $typed ? '' : ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::read_number( rtrim( $typed, ' %' ), 6, false ) : $typed );
				if ( null === $plain || ( '' !== $plain && ! is_numeric( $plain ) ) ) {
					/* translators: %s: what stands in a cell */
					$say( sprintf( __( '"%s" is not a number.', 'zorderz' ), $typed ) );
					$unread = true;
				}
				$in[ $k ] = (string) $plain;
			}
			if ( $unread ) {
				continue;
			}
			$in['kind'] = '' !== $in['kind'] ? $in['kind'] : ( '' !== $in['formula'] ? 'formula' : ( '' !== $in['percent'] ? 'percent' : ( '' !== $in['cost'] ? 'each' : '' ) ) );
			if ( '' === $in['formula'] . $in['percent'] . $in['cost'] ) {
				$out['empty']++;
				continue;
			}
			$got = ZCC_Cost_Book::check( $item, $in );
			if ( isset( $got['error'] ) ) {
				$say( $got['error'] );
			} elseif ( ZCC_Cost_Book::same( ZCC_Cost_Book::entries()[ $id ] ?? null, $got['entry'] ) ) {
				$out['same']++;
			} else {
				$out['changes'][ $id ] = $got['entry'];
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- as above
		return $out;
	}

	/* ── an Identity Pack ── */

	public static function register_pack( $consumers ) {
		$consumers                     = is_array( $consumers ) ? $consumers : [];
		$consumers['commission-costs'] = [
			'label'    => __( 'Commission: costs', 'zorderz' ),
			'files'    => [ 'costs', 'catalog' ],
			'paths'    => [ 'costs' => [ 'cost_book' ], 'catalog' => [ 'items' ] ],
			'preview'  => [ __CLASS__, 'pack_preview' ],
			'apply'    => [ __CLASS__, 'pack_apply' ],
			'snapshot' => [ __CLASS__, 'pack_snapshot' ],
			'restore'  => [ __CLASS__, 'pack_restore' ],
		];
		return $consumers;
	}

	/** The entries a pack carries: { changes: item id => entry, refused: [ { path, why } ] }. */
	public static function pack_read( array $files ): array {
		$out  = [ 'changes' => [], 'refused' => [] ];
		$rows = $files['costs']['cost_book'] ?? [];
		if ( ! is_array( $rows ) ) {
			return [ 'changes' => [], 'refused' => [ [ 'path' => 'cost_book', 'why' => __( 'A list of items with their costs is needed here.', 'zorderz' ) ] ] ];
		}
		$brings = [];   // items the same pack brings, which the catalog may not have yet
		foreach ( is_array( $files['catalog']['items'] ?? null ) ? $files['catalog']['items'] : [] as $it ) {
			if ( is_array( $it ) && is_scalar( $it['id'] ?? $it['name'] ?? null ) ) {
				$brings[ ZCC_Cost_Book::id( $it['id'] ?? $it['name'] ) ] = $it;
			}
		}
		foreach ( array_values( $rows ) as $i => $r ) {
			$id   = is_array( $r ) ? ZCC_Cost_Book::id( $r['item'] ?? '' ) : '';
			$path = 'cost_book.' . ( '' !== $id ? $id : $i );
			$no   = static function ( string $why ) use ( &$out, $path ): void { $out['refused'][] = [ 'path' => $path, 'why' => $why ]; };
			$item = '' !== $id ? ( zcc_item_get( $id ) ?? $brings[ $id ] ?? null ) : null;
			if ( ! is_array( $item ) ) {
				$no( __( 'There is no catalog item with that id.', 'zorderz' ) );
				continue;
			}
			$extra = array_diff( array_keys( $r ), self::PACK_KEYS );
			if ( $extra || isset( $out['changes'][ $id ] ) || ( isset( $r['percent'] ) && isset( $r['formula'] ) ) ) {
				$no( $extra
					/* translators: 1: words of a file, 2: the words that can be used there */
					? sprintf( __( 'Not known here: %1$s. Use %2$s.', 'zorderz' ), implode( ', ', $extra ), implode( ', ', self::PACK_KEYS ) )
					: __( 'One item has one cost: for each piece, as a share, or by a formula.', 'zorderz' ) );
				continue;
			}
			$size = self::pack_size( $r['usual_size'] ?? null );
			$got  = ZCC_Cost_Book::check( $item, [
				'kind'    => isset( $r['formula'] ) ? 'formula' : ( isset( $r['percent'] ) ? 'percent' : 'each' ),
				'cost'    => $r['cost'] ?? '',
				'percent' => $r['percent'] ?? '',
				'formula' => $r['formula'] ?? '',
				'w'       => $size[0],
				'h'       => $size[1],
				'source'  => $r['source'] ?? '',
				'from'    => $r['from'] ?? '',
				'off'     => isset( $r['in_use'] ) && in_array( $r['in_use'], [ false, 0, '0', 'no', 'false', 'off' ], true ),
			] );
			if ( isset( $got['error'] ) ) {
				$no( $got['error'] );
			} else {
				$out['changes'][ $id ] = $got['entry'];
			}
		}
		return $out;
	}

	/** A usual size as { width, height } in inches; '?' twice when it cannot be read, which check() then refuses. */
	private static function pack_size( $v ): array {
		if ( null === $v || '' === $v || [] === $v ) {
			return [ '', '' ];
		}
		if ( is_array( $v ) ) {
			return 2 === count( $v ) ? array_values( $v ) : [ '?', '?' ];
		}
		$all = ZCC_Line_Size::in_text( (string) $v );
		return 1 === count( $all ) ? $all[0] : [ '?', '?' ];
	}

	public static function pack_preview( array $files ): array {
		$r    = self::pack_read( $files );
		$rows = [];
		foreach ( $r['changes'] as $id => $e ) {
			$was = ZCC_Cost_Book::entries()[ $id ] ?? null;
			if ( ! ZCC_Cost_Book::same( $was, $e ) ) {
				$rows[] = [ 'file' => 'costs', 'path' => 'cost_book.' . $id, 'from' => ZCC_Cost_Book::words( $was ), 'to' => ZCC_Cost_Book::words( $e ) ];
			}
		}
		foreach ( $r['refused'] as $x ) {
			$rows[] = [ 'file' => 'costs', 'kind' => 'refused' ] + $x;
		}
		return $rows;
	}

	public static function pack_apply( array $files ): array {
		$r    = self::pack_read( $files );
		$n    = ZCC_Cost_Book::write( $r['changes'], (int) get_current_user_id(), 'pack' );
		$msgs = [];
		if ( $n ) {
			/* translators: %d: how many costs */
			$msgs[] = sprintf( __( 'Commission: %d costs put into the cost book.', 'zorderz' ), $n );
		}
		foreach ( $r['refused'] as $x ) {
			/* translators: 1: a place in a file, 2: why it was refused */
			$msgs[] = sprintf( __( 'Commission: %1$s refused. %2$s', 'zorderz' ), $x['path'], $x['why'] );
		}
		return $msgs;
	}

	/** What the pack will change: item id => { was, now }. */
	public static function pack_snapshot( array $files ): array {
		$kept = [];
		foreach ( self::pack_read( $files )['changes'] as $id => $e ) {
			$was = ZCC_Cost_Book::entries()[ $id ] ?? null;
			if ( ! ZCC_Cost_Book::same( $was, $e ) ) {
				$kept[ $id ] = [ 'was' => $was, 'now' => $e ];
			}
		}
		return $kept;
	}

	public static function pack_restore( $kept ): array {
		$back  = [];
		$since = [];
		foreach ( is_array( $kept ) ? $kept : [] as $id => $k ) {
			if ( ZCC_Cost_Book::same( ZCC_Cost_Book::entries()[ $id ] ?? null, $k['now'] ) ) {
				$back[ $id ] = $k['was'];
			} else {
				$since[] = $id;
			}
		}
		ZCC_Cost_Book::write( $back, (int) get_current_user_id(), 'undo' );
		/* translators: %s: item ids */
		return $since ? [ sprintf( __( 'Changed since, so left as they are: %s.', 'zorderz' ), implode( ', ', $since ) ) ] : [];
	}
}
