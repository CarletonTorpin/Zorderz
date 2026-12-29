<?php
/**
 * ZEST_Own_Lines - has an estimate the lines that the business puts on each of its papers (a delivery, how long the price
 * holds, a closing sentence: ZDZ_Doc_Conventions, `estimate.leading` and `estimate.trailing`)?
 *
 * Since 2.2 they stand among the estimate's own lines from the first save on, whatever is connected: a person sees them there
 * and may take one off. An estimate from before that has them on its paper in the billing system or on the Document desk only,
 * and one that was made with neither has none at all. Which kind a row is, the row itself says: its column house_lines is 1 from
 * the moment it got them. From then on its lines are all there are, and nothing is put on its paper by itself.
 *
 * A row without the mark gets them before anything goes out, and never behind anybody's back:
 *
 *   before_it_goes()  somebody approves or sends it: they are put on the row, the person reads which and what it comes to now,
 *                     and looks at it again. Where none was missing it goes on. What its customer has seen already goes as
 *                     they saw it, and what it goes without is said
 *   as_on_paper()     the Document desk holds its paper, which has them: the row follows its paper
 *   ready()           its paper is made now, and nobody is there to ask: the row gets them first, so both say the same. It
 *                     is approved by a person before it is sent
 *   on_paper()        the billing system holds its paper: the row is read as if it had them, and is left as it is
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Own_Lines {

	/** Are the lines of this row all that its paper has? */
	public static function has( array $row ): bool {
		return 0 !== (int) ( $row['house_lines'] ?? 0 );
	}

	/** They are, from now on. */
	public static function got( int $row_id ): void {
		global $wpdb;
		$wpdb->update( ZEST_DB::estimates_table(), array( 'house_lines' => 1 ), array( 'id' => $row_id ) );
	}

	/**
	 * A change was saved with these lines ($row: as it was before). Has the row them all by now, or did the change take one of them
	 * off? Then nothing is put on it any more: what a person takes off stays off.
	 */
	public static function look( array $row, array $items ): void {
		if ( self::has( $row ) ) {
			return;
		}
		$name = static function ( array $lines ): array { return array_map( static function ( $l ) { return (string) ( $l['description'] ?? '' ); }, array_values( $lines ) ); };
		$now  = $name( self::missing( array_values( array_filter( $items, 'is_array' ) ) ) );
		if ( ! $now || array_diff( $now, $name( self::missing( self::items( $row ) ) ) ) ) {
			self::got( (int) $row['id'] );
		}
	}

	private static function items( array $row ): array {
		$items = json_decode( (string) ( $row['items_json'] ?? '' ), true );
		return array_values( array_filter( is_array( $items ) ? $items : array(), 'is_array' ) );
	}

	/** These lines with those of the business that are not among them, at its own prices. What stands there stays as it is. */
	private static function with( array $items ): array {
		return class_exists( 'ZDZ_Doc_Conventions' ) ? array_values( ZDZ_Doc_Conventions::house_lines( $items, $items, true ) ) : $items;
	}

	/** Those that are not among them: [ place in with() => line ]. */
	private static function missing( array $items ): array {
		$out = array();
		$at  = 0;
		foreach ( self::with( $items ) as $k => $l ) {
			if ( isset( $items[ $at ] ) && $items[ $at ] === $l ) {
				++$at;
			} else {
				$out[ $k ] = $l;
			}
		}
		return count( $items ) === $at ? $out : array();
	}

	/**
	 * Its lines without a price, for the screen where an estimate is made: { text, priced: only on one with prices? } each. Which
	 * of them go on, the server says when it is saved.
	 */
	public static function words(): array {
		$out = array();
		foreach ( class_exists( 'ZDZ_Doc_Conventions' ) ? array( 'estimate.leading', 'estimate.trailing' ) : array() as $path ) {
			foreach ( (array) ZDZ_Doc_Conventions::get( $path, array() ) as $spec ) {
				$text = is_array( $spec ) && 0.0 === (float) ( $spec['price'] ?? 0 ) ? trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $spec['description'] ?? ( $spec['text'] ?? '' ) ) ) ) : '';
				if ( '' !== $text ) {
					$out[] = array( 'text' => $text ) + ( 'has_priced_line' === (string) ( $spec['only_if'] ?? 'always' ) ? array( 'priced' => true ) : array() );
				}
			}
		}
		return $out;
	}

	/**
	 * With how many of the business's closing lines (a delivery, a closing sentence) do these lines end? A line that is put on
	 * later stands above them. $lines: { name, description } each.
	 */
	public static function closing( array $lines ): int {
		$is = static function ( string $name ): bool {
			foreach ( class_exists( 'ZDZ_Doc_Conventions' ) ? (array) ZDZ_Doc_Conventions::get( 'estimate.trailing', array() ) : array() as $spec ) {
				$as = is_array( $spec ) ? array_merge( array( $spec['description'] ?? '', $spec['text'] ?? '' ), (array) ( $spec['description_synonyms'] ?? array() ) ) : array();
				foreach ( $as as $own ) {
					if ( '' !== $name && is_scalar( $own ) && mb_strtolower( trim( (string) $own ), 'UTF-8' ) === $name ) {
						return true;
					}
				}
			}
			return false;
		};
		$n = 0;
		foreach ( array_reverse( $lines ) as $l ) {
			$name = trim( (string) ( $l['name'] ?? '' ) );
			if ( ! $is( mb_strtolower( '' !== $name ? $name : trim( (string) ( $l['description'] ?? '' ) ), 'UTF-8' ) ) ) {
				break;
			}
			++$n;
		}
		return $n;
	}

	/** Has its customer seen this estimate as it stands? */
	private static function seen( array $row ): bool {
		return '' !== (string) ( $row['sent_at'] ?? '' ) || '' !== (string) ( $row['accepted_at'] ?? '' ) || in_array( (string) ( $row['status'] ?? '' ), array( 'sent', 'accepted', 'converted' ), true );
	}

	/** What of a row is another once they are on it: { items_json, item_count, tax_amount }; [] where none was missing. The lines that stood keep their prices and taxes. */
	private static function added( array $row ): array {
		$items = self::items( $row );
		$more  = self::missing( $items );
		if ( ! $more ) {
			return array();
		}
		$all = self::with( $items );
		$tax = class_exists( 'ZEST_Tax' ) && ZEST_Tax::stamped( $items ) ? ZEST_Tax::stamp( $all ) : null;
		foreach ( array_keys( $more ) as $k ) {
			$all[ $k ] = ( null !== $tax ? $tax[ $k ] : $all[ $k ] ) + ( ZEST_Chat_Lines::rounds() ? array( 'price_stands' => true ) : array() );
		}
		return array( 'items_json' => (string) wp_json_encode( $all ), 'item_count' => count( $all ) )
			+ ( null !== $tax ? array( 'tax_amount' => ZEST_Tax::rows( $all, (string) ( $row['discount_type'] ?? 'none' ), (float) ( $row['discount_value'] ?? 0 ) )['added'] / 100 ) : array() );
	}

	/** They are put on the row: the row as it is then. $uid: by whose press; 0 for nobody's. $told: is it a change of the estimate, and in its history? */
	private static function put_on( array $row, int $uid, bool $told = true ): array {
		$data = self::added( $row );
		self::got( (int) $row['id'] );
		$row['house_lines'] = 1;
		if ( ! $data ) {
			return $row;
		}
		global $wpdb;
		$wpdb->update( ZEST_DB::estimates_table(), $data + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $row['id'] ) );
		if ( $told ) {
			ZEST_Changes::keep( $row, ZEST_Line_Edits::changed( self::items( $row ), self::items( $data ) ), $uid, __( 'Your business puts this on every estimate.', 'zorderz' ) );
		}
		if ( class_exists( 'ZEST_Crm_Keep' ) ) {
			ZEST_Crm_Keep::queue( $row );
		}
		error_log( 'Zorderz Estimates: estimate row ' . (int) $row['id'] . ' has the business\'s own lines now.' );
		return $data + $row;
	}

	/** A row as its paper in the billing system has it, where that was made with them and the row does not say so. Nothing is saved. */
	public static function on_paper( array $row ): array {
		return self::has( $row ) || '' === (string) ( $row['billing_doc_id'] ?? '' ) ? $row : self::added( $row ) + $row;
	}

	/** Its paper is made now. What its customer has seen already is not touched. */
	public static function ready( array $row, int $uid = 0 ): array {
		if ( self::has( $row ) || '' !== (string) ( $row['billing_doc_id'] ?? '' ) ) {
			return $row;
		}
		if ( ! self::seen( $row ) ) {
			return self::put_on( $row, $uid );
		}
		self::got( (int) $row['id'] );
		return array( 'house_lines' => 1 ) + $row;
	}

	/** The Document desk holds the paper of this row, made with them: the row has them too. Any other row comes back as it is. */
	public static function as_on_paper( array $row ): array {
		return ! self::has( $row ) && '' === (string) ( $row['billing_doc_id'] ?? '' ) && class_exists( 'ZEST_Away' ) && null !== ZEST_Away::stands_for( $row ) ? self::put_on( $row, 0, false ) : $row;
	}

	/**
	 * $uid approves or sends an estimate that is only here, or a billing system is about to get it.
	 *
	 * @return array{ row:array, look:bool, said:string } look: they are on it now, nothing goes out, and the person reads said first
	 */
	public static function before_it_goes( array $row, int $uid ): array {
		$out = array( 'row' => $row, 'look' => false, 'said' => '' );
		if ( self::has( $row ) || '' !== (string) ( $row['billing_doc_id'] ?? '' ) || 'invoice' === (string) ( $row['doc_type'] ?? '' ) || 'void' === (string) ( $row['status'] ?? '' ) || (int) ( $row['converted_invoice_id'] ?? 0 ) > 0
			|| ZEST_Access::is_pv_test( $row ) ) {
			return $out;
		}
		$more       = self::missing( self::items( $row ) );
		$seen       = self::seen( $row );
		$out['row'] = self::ready( $row, $uid );
		if ( ! $more ) {
			return $out;
		}
		$prices = ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] );
		$list   = rtrim( implode( '; ', array_map( static function ( $l ) use ( $prices ) {
			$name = trim( (string) preg_replace( '/\s+/u', ' ', (string) ( $l['description'] ?? '' ) ) );
			$name = mb_strlen( $name, 'UTF-8' ) > 80 ? rtrim( mb_substr( $name, 0, 77, 'UTF-8' ) ) . '...' : $name;
			/* translators: 1: what stands on a line, 2: its price */
			return $prices && 0.0 !== (float) ( $l['unit_price'] ?? 0 ) ? sprintf( __( '%1$s at %2$s', 'zorderz' ), $name, ZEST_Line_Edits::money( $l['unit_price'] ) ) : $name;
		}, $more ) ), '.' );
		if ( $seen ) {
			/* translators: %s: a line, or several */
			$out['said'] = sprintf( __( 'Its customer has seen it without these lines of yours, so they were left off: %s.', 'zorderz' ), $list );
			return $out;
		}
		$out['look'] = true;
		/* translators: %s: a line with its price, or several */
		$out['said'] = sprintf( _n( 'This line that you put on every estimate was not on this one yet, and is now: %s.', 'These lines that you put on every estimate were not on this one yet, and are now: %s.', count( $more ), 'zorderz' ), $list )
			/* translators: %s: an amount */
			. ( $prices ? ' ' . sprintf( __( 'It comes to %s.', 'zorderz' ), ZEST_Line_Edits::money( ZEST_Doc_Renderer::row_total( $out['row'] ) ) ) : '' )
			. ' ' . __( 'Look at it, take off what does not belong on it, then approve it.', 'zorderz' );
		return $out;
	}
}
