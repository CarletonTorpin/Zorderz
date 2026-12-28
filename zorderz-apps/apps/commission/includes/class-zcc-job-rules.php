<?php
/**
 * ZCC_Job_Rules: an item that is another item when the job says so.
 *
 * Some goods are sold under two names, and only the rest of the invoice tells which: a lamp with a strong shade is a "garden
 * lamp" on a job that speaks of the garden, and a plain one on any other. The item says it in its attribute `on_job`, a
 * list of rows; the first row that fits counts:
 *
 *   on_job:
 *     - { says: [garden, terrace], is: garden-lamp }   when a line of the invoice says one of these words, the line is that item
 *     - { says: [desk, study],     is: desk-lamp }
 *
 * A line is one item everywhere, so what the rule makes of it is what is counted, paid by the piece, and costed.
 *
 * WHAT SPEAKS: every line of the invoice, this one too, but for an option nobody took (a quantity of 0), a line that takes
 * money off, a line that is a fee, a tip, or a discount, and a line that only says where the job is. The business's places are
 * taken out first (ZCC_Places). A word counts as a whole word, with an s or es after it or without.
 *
 * A row that names an item the catalog does not have does nothing. The rules are read once for a line: what a line became is
 * not asked for its own rules. The Charts hub reads the same rule from its own pack (billing_csv.py, products[].on_job).
 *
 * The rows are typed on the settings tab "Reading invoices", or come with the item in an Identity Pack.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zcc-places.php';
require_once __DIR__ . '/class-zcc-cost-book.php';   // the ids of the catalog, and saving an item's attributes

class ZCC_Job_Rules {

	const ATTRIBUTE = 'on_job';
	const MAX_ROWS  = 10;
	const MAX_WORDS = 20;

	/** Rows for new rules under the ones there are. */
	const EMPTY_ROWS = 2;

	/** An item's own rules, cleaned: rows of { says: string[], is: item id }. */
	public static function of( $item ): array {
		return self::clean( is_array( $item ) ? ( $item['attributes'][ self::ATTRIBUTE ] ?? [] ) : [] );
	}

	/** Rows as they are kept: words in small letters, each once, and an item id. A row without either is left out. */
	public static function clean( $rows ): array {
		$out = [];
		foreach ( is_array( $rows ) ? $rows : [] as $r ) {
			$is   = is_array( $r ) && is_scalar( $r['is'] ?? null ) ? ZCC_Cost_Book::id( $r['is'] ) : '';
			$says = [];
			foreach ( is_array( $r ) ? ( is_array( $r['says'] ?? null ) ? $r['says'] : explode( ',', is_scalar( $r['says'] ?? null ) ? (string) $r['says'] : '' ) ) : [] as $w ) {
				$w = is_scalar( $w ) ? mb_substr( mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $w ) ) ) ), 0, 60 ) : '';
				if ( '' !== $w ) {
					$says[ $w ] = $w;
				}
			}
			if ( '' !== $is && $says ) {
				$out[] = [ 'says' => array_slice( array_values( $says ), 0, self::MAX_WORDS ), 'is' => $is ];
			}
		}
		return array_slice( $out, 0, self::MAX_ROWS );
	}

	/** Does the text say one of the words? */
	public static function says( string $text, array $words ): bool {
		foreach ( $words as $w ) {
			$w = (string) preg_replace( '/[\s\-]+/u', '[\s\-]+', preg_quote( str_replace( '-', ' ', (string) $w ), '/' ) );
			if ( '' !== $w && preg_match( '/(?<![\pL\pN])' . $w . '(?:s|es)?(?![\pL\pN])/iu', $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The classifications of one invoice's lines with the rules applied.
	 *
	 * @param array $lines The invoice's lines.
	 * @param array $cls   ZCC_Classifier::classify_line()'s answer for each, by the same keys.
	 */
	public static function apply( array $lines, array $cls ): array {
		$rules = [];   // item id => its rules
		foreach ( $cls as $c ) {
			foreach ( array_merge( [ (string) ( $c['item_id'] ?? '' ) ], array_keys( (array) ( $c['parts'] ?? [] ) ), array_keys( (array) ( $c['also'] ?? [] ) ), (array) ( $c['unclear'] ?? [] ) ) as $id ) {
				if ( '' !== (string) $id && ! isset( $rules[ $id ] ) ) {
					$rules[ $id ] = self::of( zcc_item_get( (string) $id ) );
				}
			}
		}
		if ( ! array_filter( $rules ) ) {
			return $cls;
		}
		$text = self::what_the_job_says( $lines, $cls );
		$new  = [];
		foreach ( $rules as $id => $rows ) {
			foreach ( $rows as $r ) {
				if ( $r['is'] !== (string) $id && self::says( $text, $r['says'] ) && is_array( zcc_item_get( $r['is'] ) ) ) {
					$new[ $id ] = $r['is'];
					break;
				}
			}
		}
		return $new ? array_map( static function ( $c ) use ( $new ) { return self::renamed( $c, $new ); }, $cls ) : $cls;
	}

	private static function what_the_job_says( array $lines, array $cls ): string {
		$out = [];
		foreach ( $lines as $i => $line ) {
			$c   = $cls[ $i ] ?? [];
			$qty = is_numeric( $line['qty'] ?? null ) ? (float) $line['qty'] : 1.0;
			if ( abs( $qty ) > 0.0001 && (float) ( $line['amount'] ?? 0 ) > -ZCC_Classifier::NO_MONEY && '' === (string) ( $c['ledger_kind'] ?? '' ) && empty( $c['is_location'] ) ) {
				$out[] = ZCC_Places::line_text( $line );
			}
		}
		return implode( "\n", $out );
	}

	/** One classification, about the item its own became. */
	private static function renamed( array $c, array $new ): array {
		$id = (string) ( $c['item_id'] ?? '' );
		if ( isset( $new[ $id ] ) ) {
			$item = zcc_item_get( $new[ $id ] );
			$c    = [
				'item_id'            => $new[ $id ],
				'subtype'            => (string) ( $item['subtype'] ?? '' ),
				'category'           => (string) ( $item['subtype'] ?? $item['type'] ?? 'product' ),
				'non_commissionable' => ! empty( $item['attributes']['non_commissionable'] ),
				'unit_noun_singular' => (string) ( $item['unit_noun_singular'] ?? '' ),
				'unit_noun_plural'   => (string) ( $item['unit_noun_plural'] ?? '' ),
				'by_the_job'         => $id,
			] + $c;
		}
		foreach ( [ 'parts', 'also' ] as $k ) {
			$parts = [];
			foreach ( $c[ $k ] ?? [] as $part => $n ) {
				$part           = (string) ( $new[ $part ] ?? $part );
				$parts[ $part ] = ( $parts[ $part ] ?? 0 ) + $n;
			}
			if ( $parts ) {
				$c[ $k ] = $parts;
			}
		}
		if ( ! empty( $c['unclear'] ) ) {
			$c['unclear'] = array_values( array_unique( array_map( static function ( $u ) use ( $new ) { return (string) ( $new[ $u ] ?? $u ); }, $c['unclear'] ) ) );
		}
		return $c;
	}

	/* ── the settings tab ── */

	/** Every rule there is: rows of { item, says, is }. */
	public static function rows(): array {
		$out = [];
		foreach ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [] as $id => $item ) {
			foreach ( self::of( $item ) as $r ) {
				$out[] = [ 'item' => (string) $id ] + $r;
			}
		}
		return $out;
	}

	/** The part of the tab with the rules. The caller has checked who is looking. */
	public static function render(): void {
		$items = [];
		foreach ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [] as $id => $item ) {
			$items[ (string) $id ] = (string) ( $item['display_name'] ?? $id );
		}
		if ( count( $items ) < 2 ) {
			return;
		}
		asort( $items );
		$pick = static function ( string $name, string $now, string $label ) use ( $items ): void {
			echo '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '" style="max-width:100%"><option value=""></option>';
			foreach ( $items + ( '' !== $now ? [ $now => $now ] : [] ) as $id => $label ) {
				echo '<option value="' . esc_attr( $id ) . '"' . selected( $now, (string) $id, false ) . '>' . esc_html( $label ) . '</option>';
			}
			echo '</select>';
		};
		?>
		<h2><?php esc_html_e( 'When the job says more', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Some goods are one item on one job and another item on another, and only the rest of the invoice tells which. When any line of the invoice says one of the words, a line of the first item counts as the second one: in every count, in the pay per piece, and in its cost. Months that are not locked follow. Words go with a comma between them. Leave the item empty to take a row out.', 'zorderz' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_save_job_rules"><?php wp_nonce_field( 'zcc_save_job_rules' ); ?>
			<table class="widefat striped zcc-table"><thead><tr>
				<th><?php esc_html_e( 'A line of', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'when the invoice says', 'zorderz' ); ?></th>
				<th><?php esc_html_e( 'counts as', 'zorderz' ); ?></th>
			</tr></thead><tbody>
			<?php foreach ( array_merge( self::rows(), array_fill( 0, self::EMPTY_ROWS, [ 'item' => '', 'says' => [], 'is' => '' ] ) ) as $i => $r ) : ?>
				<tr>
					<td data-label="<?php esc_attr_e( 'A line of', 'zorderz' ); ?>"><?php $pick( 'job[' . (int) $i . '][item]', $r['item'], __( 'A line of', 'zorderz' ) ); ?></td>
					<td data-label="<?php esc_attr_e( 'when the invoice says', 'zorderz' ); ?>"><input type="text" name="job[<?php echo (int) $i; ?>][says]" value="<?php echo esc_attr( implode( ', ', $r['says'] ) ); ?>" aria-label="<?php esc_attr_e( 'when the invoice says', 'zorderz' ); ?>" style="width:100%"></td>
					<td data-label="<?php esc_attr_e( 'counts as', 'zorderz' ); ?>"><?php $pick( 'job[' . (int) $i . '][is]', $r['is'], __( 'counts as', 'zorderz' ) ); ?></td>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
			<?php submit_button( __( 'Save', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Keep the rows as they were typed, each at its item. A row that lacks its words or its second item changes nothing and is
	 * said; its item keeps the rules it had.
	 *
	 * @param array $rows { item, says, is } each.
	 * @return string What to tell the person.
	 */
	public static function take( array $rows ): string {
		$want = [];
		$bad  = [];
		foreach ( $rows as $r ) {
			$id = is_array( $r ) && is_scalar( $r['item'] ?? null ) ? ZCC_Cost_Book::id( $r['item'] ) : '';
			if ( '' === $id ) {
				continue;
			}
			$one           = self::clean( [ $r ] );
			$want[ $id ]   = array_merge( $want[ $id ] ?? [], $one );
			if ( ! $one || $one[0]['is'] === $id || ! is_array( zcc_item_get( $one[0]['is'] ) ) || ! is_array( zcc_item_get( $id ) ) ) {
				$bad[ $id ] = $id;
			}
		}
		$failed = [];
		foreach ( class_exists( 'ZDZ_Item_Engine' ) ? (array) ZDZ_Item_Engine::all() : [] as $id => $item ) {
			$id  = (string) $id;
			$new = $want[ $id ] ?? [];
			if ( isset( $bad[ $id ] ) || self::of( $item ) === $new ) {
				continue;
			}
			$attributes = (array) $item['attributes'];
			unset( $attributes[ self::ATTRIBUTE ] );
			if ( true !== ZCC_Cost_Book::save_attributes( $id, $attributes + ( $new ? [ self::ATTRIBUTE => $new ] : [] ) ) ) {
				$failed[] = $id;
			}
		}
		ZCC_Classifier::flush();
		$say = static function ( array $ids ): string {
			return implode( ', ', array_map( static function ( $id ) { return (string) ( zcc_item_get( $id )['display_name'] ?? $id ); }, $ids ) );
		};
		if ( $failed ) {
			/* translators: %s: names of items */
			return sprintf( __( 'These items could not be saved: %s. Try again.', 'zorderz' ), $say( $failed ) );
		}
		return $bad
			/* translators: %s: names of items */
			? sprintf( __( 'Saved, but not the rows of: %s. A row needs words, and another item to count as.', 'zorderz' ), $say( array_values( $bad ) ) )
			: __( 'Saved.', 'zorderz' );
	}
}
