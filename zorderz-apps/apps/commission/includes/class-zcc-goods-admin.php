<?php
/**
 * ZCC_Goods_Admin: the tab "Goods on invoices" of the Commission settings, and the same settings out of an Identity Pack.
 *
 * What it asks for is ZCC_Goods' (which says how it is used): from which month a line is read with care, for the costs in a
 * commission and for the pieces; the business's own words of work and of pairs; which work at the customer's place earns no
 * pay by the piece; and for an item what a new one sells for, the words its name needs beside it, and what else a line of it
 * can hold. The facts of an item are attributes of the catalog item, so an Identity Pack brings them in catalog.yml,
 * `items[].facts`; the rest stands in rules.yml:
 *
 *   commission:
 *     goods:
 *       costs_from: 2027-01          the first month whose commissions are worked out so
 *       pieces_from: 2027-02         the first month whose pieces are counted and paid so
 *       free_pieces: skip            pieces at no price count for nobody (count: they do, where the line gives a number)
 *       work_words: [loose socket]   words of work, beside those every business knows
 *       pair_words: [twosome]        words for two pieces under one price
 *       site_from: 2027-02           the first month whose pay leaves out pieces made at the customer's place
 *       site_words: [on site]        the words of a line that say so
 *       site_items: [table-lamp]     the kinds of piece it holds for
 *
 * Under the settings stands what they would change, person by person and month by month, before anything does.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZCC_Goods_Admin {

	/** What was typed when it could not be saved, for the next page only. Name + user id. */
	const TYPED = 'zcc_goods_typed_';

	const KEYS       = [ 'costs_from', 'pieces_from', 'free_pieces', 'work_words', 'pair_words', 'site_from', 'site_words', 'site_items' ];
	const EMPTY_ROWS = 2;

	public static function init(): void {
		add_action( 'admin_post_zcc_goods_save', [ __CLASS__, 'do_save' ] );
		add_action( 'admin_post_zcc_goods_item', [ __CLASS__, 'do_item' ] );
	}

	private static function guard( string $action ): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( $action ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), '', [ 'response' => 403 ] );
		}
	}

	private static function url( array $args = [] ): string {
		return add_query_arg( $args + [ 'page' => ZCC_Admin::PAGE, 'tab' => 'goods' ], admin_url( 'options-general.php' ) );
	}

	/** @param array|null $typed What to show again, because it was not saved. */
	private static function back( string $say, array $args = [], ?array $typed = null ): void {
		if ( null !== $typed ) {
			set_transient( self::TYPED . get_current_user_id(), $typed, 60 );
		}
		wp_safe_redirect( self::url( $args + [ 'zcc_msg' => $say ] ) );
		exit;
	}

	/** The fields of a form as texts, a list of rows among them. */
	private static function texts( $v ) {
		return is_array( $v ) ? array_map( [ __CLASS__, 'texts' ], $v ) : sanitize_text_field( is_scalar( $v ) ? (string) $v : '' );
	}

	public static function do_save(): void {
		self::guard( 'zcc_goods_save' );
		$in  = self::texts( isset( $_POST['goods'] ) && is_array( $_POST['goods'] ) ? wp_unslash( $_POST['goods'] ) : [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- texts() cleans every field; guard() checked the nonce
		$why = self::take( $in );
		self::back( '' === $why ? __( 'Saved.', 'zorderz' ) : $why, [], '' === $why ? null : [ 'goods' => $in ] );
	}

	public static function do_item(): void {
		self::guard( 'zcc_goods_item' );
		$in  = self::texts( isset( $_POST['fact'] ) && is_array( $_POST['fact'] ) ? wp_unslash( $_POST['fact'] ) : [] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Missing -- as above
		$id  = is_string( $in['item'] ?? null ) ? ZCC_Cost_Book::id( $in['item'] ) : '';
		$why = self::take_item( $id, $in );
		if ( '' === $why ) {
			self::back( __( 'Saved.', 'zorderz' ) );
		}
		self::back( $why, [ 'item' => $id ], [ 'fact' => $in ] );
	}

	/**
	 * Keep the settings as they were typed.
	 *
	 * @param array  $in    KEYS as texts, `site_items` as a list of ids, and `past`: yes to a month before this one.
	 * @param string $month This month, "YYYY-MM" (tests); '': the site's.
	 * @return string '' when it is kept, else why nothing was.
	 */
	public static function take( array $in, string $month = '' ): string {
		$was   = ZCC_Goods::settings();
		$month = '' !== $month ? $month : (string) current_time( 'Y-m' );
		$new   = ZCC_Goods::clean( $in );
		foreach ( [ 'costs_from', 'pieces_from', 'site_from' ] as $k ) {
			$typed = is_scalar( $in[ $k ] ?? null ) ? trim( (string) $in[ $k ] ) : '';
			if ( $typed !== $new[ $k ] ) {
				return __( 'A month is written like 2027-01. Leave it empty for never.', 'zorderz' ) . ' ' . __( 'Nothing was saved.', 'zorderz' );
			}
			if ( '' !== $typed && $typed !== $was[ $k ] && $typed < $month && empty( $in['past'] ) ) {
				return __( 'That month is before this one. Commission that is not locked, and pay sheets of those days, would show other figures than the ones you have seen. If that is what you want, tick the box under the months and save again.', 'zorderz' ) . ' ' . __( 'Nothing was saved.', 'zorderz' );
			}
		}
		$site = array_filter( [ $new['site_from'], $new['site_words'], $new['site_items'] ] );
		if ( $site && count( $site ) < 3 ) {
			return __( 'Work at the customer’s place needs all three: the words, the kinds of piece, and the month. Or leave them all empty.', 'zorderz' ) . ' ' . __( 'Nothing was saved.', 'zorderz' );
		}
		update_option( ZCC_Goods::OPTION, $new, false );
		ZCC_Classifier::flush();
		ZCC_Audit::log( 'goods_rules_saved', [ 'costs_from' => $new['costs_from'], 'pieces_from' => $new['pieces_from'], 'site_from' => $new['site_from'], 'free_pieces' => $new['free_pieces'], 'by' => (int) get_current_user_id() ] );
		return '';
	}

	/**
	 * Keep the facts of one item as they were typed.
	 *
	 * @param array $in from, with_work_from, ask_from, pair_from, only_with, and rows of { says, then: is|adds|each, item,
	 *                  not_before, unless }.
	 * @return string '' when they are kept, else why nothing was.
	 */
	public static function take_item( string $id, array $in ): string {
		$no   = static function ( string $why ): string { return $why . ' ' . __( 'Nothing was saved.', 'zorderz' ); };
		$item = '' !== $id ? zcc_item_get( $id ) : null;
		if ( ! is_array( $item ) ) {
			return $no( __( 'There is no catalog item with that id.', 'zorderz' ) );
		}
		$typed = array_filter( array_intersect_key( $in, ZCC_Goods::PRICE_KEYS ), static function ( $v ) { return is_scalar( $v ) && '' !== trim( (string) $v ); } );
		$price = ZCC_Goods::clean_prices( $typed );
		if ( count( $price ) !== count( $typed ) ) {
			return $no( __( 'A price must be a number above 0, or empty.', 'zorderz' ) );
		}
		if ( isset( $price['from'], $price['with_work_from'] ) && $price['with_work_from'] < $price['from'] ) {
			return $no( __( 'The price of a new one on a line that speaks of work cannot be lower than the price of a new one.', 'zorderz' ) );
		}
		if ( isset( $price['pair_from'], $price['from'] ) && $price['pair_from'] < $price['from'] ) {
			return $no( __( 'A pair cannot sell for less than one piece.', 'zorderz' ) );
		}
		$rows = [];
		foreach ( is_array( $in['rows'] ?? null ) ? $in['rows'] : [] as $r ) {
			$get  = static function ( string $k ) use ( $r ): string { return is_array( $r ) && is_scalar( $r[ $k ] ?? null ) ? trim( (string) $r[ $k ] ) : ''; };
			$to   = ZCC_Cost_Book::id( $get( 'item' ) );
			$says = ZCC_Goods::word_list( $get( 'says' ) );
			if ( ! $says && '' === $to ) {
				continue;   // an empty row, or one that was taken out
			}
			if ( ! $says || $to === $id || ! is_array( zcc_item_get( $to ) ) ) {
				return $no( __( 'A row of "What else a line can hold" needs words, and another item of the catalog.', 'zorderz' ) );
			}
			$rows[] = [ 'says' => $says, 'is' === $get( 'then' ) ? 'is' : 'adds' => $to, 'each' => 'each' === $get( 'then' ), 'not_before' => ZCC_Goods::word_list( $get( 'not_before' ) ), 'unless' => ZCC_Goods::word_list( $get( 'unless' ) ) ];
		}
		$facts      = array_filter( [ ZCC_Goods::PRICES => $price, ZCC_Goods::ONLY_WITH => ZCC_Goods::word_list( $in['only_with'] ?? '' ), ZCC_Goods::ON_LINE => ZCC_Goods::clean_rows( $rows ) ] );
		$attributes = array_diff_key( (array) $item['attributes'], [ ZCC_Goods::PRICES => 1, ZCC_Goods::ONLY_WITH => 1, ZCC_Goods::ON_LINE => 1 ] );
		$saved      = ZCC_Cost_Book::save_attributes( $id, $attributes + $facts );
		ZCC_Classifier::flush();
		return true === $saved ? '' : $no( __( 'The item could not be saved. Try again.', 'zorderz' ) );
	}

	/* ── the tab ── */

	/** The caller has checked who is looking (ZCC_Admin::render()). */
	public static function render(): void {
		$item  = isset( $_GET['item'] ) ? ZCC_Cost_Book::id( sanitize_text_field( wp_unslash( (string) $_GET['item'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the address chooses what is shown; nothing is changed by it
		$typed = get_transient( self::TYPED . get_current_user_id() );
		$typed = is_array( $typed ) ? $typed : [];
		if ( $typed ) {
			delete_transient( self::TYPED . get_current_user_id() );
		}
		?>
		<h2><?php esc_html_e( 'Goods on invoices', 'zorderz' ); ?></h2>
		<p class="description"><?php esc_html_e( 'The words of an invoice line do not always say whether new goods were sold. "Lamp, rewired" names a lamp and sells none. From the month you name here, the price of the line and what you say below of each item settle it: work on goods that are there already is charged no cost of new ones, a pair for one price is two, and what else a line holds counts at its own cost. Earlier months that are not locked keep their answers, and a locked month never changes.', 'zorderz' ); ?></p>
		<?php
		self::render_settings( is_array( $typed['goods'] ?? null ) ? $typed['goods'] : null );
		if ( '' !== $item ) {
			self::render_item( $item, is_array( $typed['fact'] ?? null ) ? $typed['fact'] : null );
		}
		self::render_items();
	}

	private static function render_settings( ?array $typed ): void {
		$s    = ZCC_Goods::settings();
		$now  = static function ( string $k ) use ( $s, $typed ): string {
			$v = $typed[ $k ] ?? $s[ $k ];
			return is_array( $v ) ? implode( ', ', $v ) : (string) $v;
		};
		$text = static function ( string $k, string $label, string $help ) use ( $now ): void {
			echo '<tr><th><label for="zcc-goods-' . esc_attr( $k ) . '">' . esc_html( $label ) . '</label></th><td><input type="text" class="regular-text" style="max-width:100%" id="zcc-goods-' . esc_attr( $k ) . '" name="goods[' . esc_attr( $k ) . ']" value="' . esc_attr( $now( $k ) ) . '"><p class="description">' . esc_html( $help ) . '</p></td></tr>';
		};
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_goods_save"><?php wp_nonce_field( 'zcc_goods_save' ); ?>
			<table class="form-table">
				<tr>
					<th><label for="zcc-goods-costs"><?php esc_html_e( 'Costs in a commission, from', 'zorderz' ); ?></label></th>
					<td><input type="month" id="zcc-goods-costs" name="goods[costs_from]" value="<?php echo esc_attr( $now( 'costs_from' ) ); ?>" placeholder="2027-01" pattern="\d{4}-\d{2}">
						<p class="description"><?php esc_html_e( 'For invoices paid in this month and later. Empty: never. See under "What would change" first.', 'zorderz' ); ?></p></td>
				</tr>
				<tr>
					<th><label for="zcc-goods-pieces"><?php esc_html_e( 'Pieces and the pay per piece, from', 'zorderz' ); ?></label></th>
					<td><input type="month" id="zcc-goods-pieces" name="goods[pieces_from]" value="<?php echo esc_attr( $now( 'pieces_from' ) ); ?>" placeholder="2027-01" pattern="\d{4}-\d{2}">
						<p class="description"><?php esc_html_e( 'For every count of pieces and for what is paid by them. Empty: never. Whoever pays sees both counts side by side on a pay sheet, so look at a full month there first.', 'zorderz' ); ?></p>
						<p><label><input type="checkbox" name="goods[past]" value="1"<?php checked( ! empty( $typed['past'] ) ); ?>> <?php esc_html_e( 'Yes, also for months before this one: what is not locked there is worked out again', 'zorderz' ); ?></label></p></td>
				</tr>
				<tr>
					<th><label for="zcc-goods-free"><?php esc_html_e( 'Pieces at no price', 'zorderz' ); ?></label></th>
					<td><select id="zcc-goods-free" name="goods[free_pieces]" style="max-width:100%">
						<option value="count"<?php selected( $now( 'free_pieces' ), 'count' ); ?>><?php esc_html_e( 'Count, where the line gives a number', 'zorderz' ); ?></option>
						<option value="skip"<?php selected( $now( 'free_pieces' ), 'skip' ); ?>><?php esc_html_e( 'Do not count: only what is billed is paid', 'zorderz' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'From the month above. A heading at no price still says how many the priced lines under it are.', 'zorderz' ); ?></p></td>
				</tr>
				<?php
				$text( 'work_words', __( 'More words of work', 'zorderz' ), __( 'With a comma between them. Beside: repair, service, adjust, clean, and anything done again, such as rewire, re-wire, or re-install.', 'zorderz' ) );
				$text( 'pair_words', __( 'More words for a pair', 'zorderz' ), __( 'With a comma between them. Beside: double, dbl, pair, set.', 'zorderz' ) );
				?>
				<tr><th colspan="2"><h3 style="margin:0"><?php esc_html_e( 'Work at the customer’s place', 'zorderz' ); ?></h3>
					<p class="description" style="font-weight:400"><?php esc_html_e( 'For people who are paid by the piece for work in the shop, where the same work at the customer’s place is paid another way. Such a piece still counts as sold. Only the pay by the piece leaves it out, and the pay sheet says how many. Empty: every piece is paid.', 'zorderz' ); ?></p></th></tr>
				<?php
				$text( 'site_words', __( 'Words that say so on a line', 'zorderz' ), __( 'With a comma between them, such as: on site, in place, in the field. "Approved on site" and "not on site" do not count.', 'zorderz' ) );
				self::render_site_items( (array) ( $typed ? ( $typed['site_items'] ?? [] ) : $s['site_items'] ) );
				?>
				<tr>
					<th><label for="zcc-goods-site"><?php esc_html_e( 'Not paid by the piece, from', 'zorderz' ); ?></label></th>
					<td><input type="month" id="zcc-goods-site" name="goods[site_from]" value="<?php echo esc_attr( $now( 'site_from' ) ); ?>" placeholder="2027-01" pattern="\d{4}-\d{2}">
						<p class="description"><?php esc_html_e( 'For invoices paid in this month and later. A month before this one needs the tick above.', 'zorderz' ); ?></p></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save', 'zorderz' ) ); ?>
		</form>
		<?php
	}

	/** A tick for each kind of piece that has a pay rate, and for those that are chosen already. */
	private static function render_site_items( array $chosen ): void {
		$chosen = array_filter( $chosen, 'is_string' );
		$ids    = array_values( array_unique( array_merge( array_map( 'strval', ZCC_Installer_Pay::payable_item_ids() ), $chosen ) ) );
		$names  = [];
		foreach ( $ids as $id ) {
			$names[ $id ] = (string) ( zcc_item_get( $id )['display_name'] ?? $id );
		}
		asort( $names, SORT_FLAG_CASE | SORT_STRING );
		echo '<tr><th>' . esc_html__( 'Kinds of piece it holds for', 'zorderz' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'Kinds of piece it holds for', 'zorderz' ) . '</legend><div style="display:flex;flex-wrap:wrap;gap:.5em 1.4em">';
		foreach ( $names as $id => $name ) {
			echo '<label><input type="checkbox" name="goods[site_items][]" value="' . esc_attr( (string) $id ) . '"' . checked( in_array( (string) $id, $chosen, true ), true, false ) . '> ' . esc_html( $name ) . '</label>';
		}
		echo ( $names ? '' : '<em>' . esc_html__( 'No item is paid by the piece yet. The rates are on the tab "Piece rates".', 'zorderz' ) . '</em>' ) . '</div></fieldset></td></tr>';
	}

	private static function amount( ?float $v ): string {
		return null === $v || $v <= 0 ? '' : (string) ZDZ_Business_Profile::money( $v, 2 );
	}

	/** The items something is said of, and a way to the others. */
	private static function render_items(): void {
		$items = zcc_items();
		uasort( $items, static function ( $a, $b ) { return strcasecmp( (string) $a['display_name'], (string) $b['display_name'] ); } );
		echo '<h3>' . esc_html__( 'What you say of your items', 'zorderz' ) . '</h3>';
		if ( ! $items ) {
			echo '<p><em>' . esc_html__( 'The catalog is empty. Add your items under Zorderz → Item Engine first, or bring them with an Identity Pack.', 'zorderz' ) . '</em></p>';
			return;
		}
		$heads = [ __( 'Item', 'zorderz' ), __( 'A new one sells from', 'zorderz' ), __( 'Beside work, from', 'zorderz' ), __( 'Work is listed from', 'zorderz' ), __( 'A pair sells from', 'zorderz' ), __( 'Its line can hold', 'zorderz' ), '' ];
		$rows  = '';
		foreach ( $items as $id => $item ) {
			$f = ZCC_Goods::facts( $item );
			if ( ! $f['priced'] && ! $f['only_with'] && ! $f['on_line'] ) {
				continue;
			}
			$holds = array_unique( array_map( static function ( $r ) { return (string) ( zcc_item_get( (string) ( $r['adds'] ?? $r['is'] ) )['display_name'] ?? $r['adds'] ?? $r['is'] ); }, $f['on_line'] ) );
			$rows .= '<tr>';
			foreach ( [
				'<strong>' . esc_html( (string) $item['display_name'] ) . '</strong>' . ( $f['only_with'] ? '<br><small>' . esc_html( sprintf( /* translators: %s: words */ __( 'only beside: %s', 'zorderz' ), implode( ', ', $f['only_with'] ) ) ) . '</small>' : '' ),
				esc_html( self::amount( $f['from'] ) ),
				esc_html( self::amount( $f['with_work'] ) ),
				esc_html( self::amount( $f['ask'] ) ),
				esc_html( self::amount( $f['pair'] ) ),
				esc_html( implode( ', ', $holds ) ),
				'<a class="button button-small" href="' . esc_url( self::url( [ 'item' => $id ] ) . '#zcc-goods-item' ) . '">' . esc_html__( 'Change', 'zorderz' ) . '</a>',
			] as $i => $cell ) {
				$rows .= '<td data-label="' . esc_attr( $heads[ $i ] ) . '">' . $cell . '</td>';
			}
			$rows .= '</tr>';
		}
		if ( '' === $rows ) {
			echo '<p>' . esc_html__( 'Nothing yet. Then a line called after work on an item, such as "Table lamp repair", sells none; everything else is read as before.', 'zorderz' ) . '</p>';
		} else {
			echo '<table class="widefat striped zcc-table"><thead><tr>' . implode( '', array_map( static function ( $h ) { return '<th scope="col">' . esc_html( $h ) . '</th>'; }, $heads ) ) . '</tr></thead><tbody>' . $rows . '</tbody></table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $rows is built above, every cell escaped
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '#zcc-goods-item"><input type="hidden" name="page" value="' . esc_attr( ZCC_Admin::PAGE ) . '"><input type="hidden" name="tab" value="goods"><p><label>' . esc_html__( 'Say something of', 'zorderz' ) . ' ';
		self::pick( 'item', '', $items );
		echo '</label> <button class="button">' . esc_html__( 'Open', 'zorderz' ) . '</button></p></form>';
	}

	private static function pick( string $name, string $now, array $items, string $label = '' ): void {
		echo '<select name="' . esc_attr( $name ) . '" style="max-width:100%"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '><option value=""></option>';
		foreach ( $items + ( '' !== $now && ! isset( $items[ $now ] ) ? [ $now => [ 'display_name' => $now ] ] : [] ) as $id => $it ) {
			echo '<option value="' . esc_attr( (string) $id ) . '"' . selected( $now, (string) $id, false ) . '>' . esc_html( (string) $it['display_name'] ) . '</option>';
		}
		echo '</select>';
	}

	/** The form for one item, with what is said of it, or with what was typed when that could not be saved. */
	private static function render_item( string $id, ?array $typed ): void {
		$item = zcc_item_get( $id );
		if ( ! is_array( $item ) ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'There is no catalog item with that id.', 'zorderz' ) . '</p></div>';
			return;
		}
		$f    = ZCC_Goods::facts( $item );
		$now  = [ 'only_with' => implode( ', ', $f['only_with'] ) ];
		foreach ( ZCC_Goods::PRICE_KEYS as $k => $short ) {
			$now[ $k ] = $f[ $short ] ? (string) $f[ $short ] : '';
		}
		$rows = array_map( static function ( $r ) {
			return [ 'says' => implode( ', ', $r['says'] ), 'then' => isset( $r['is'] ) ? 'is' : ( empty( $r['each'] ) ? 'adds' : 'each' ), 'item' => $r['is'] ?? $r['adds'], 'not_before' => implode( ', ', $r['not_before'] ?? [] ), 'unless' => implode( ', ', $r['unless'] ?? [] ) ];
		}, $f['on_line'] );
		if ( $typed ) {
			foreach ( $now as $k => $v ) {
				$now[ $k ] = is_string( $typed[ $k ] ?? null ) ? $typed[ $k ] : $v;
			}
			$rows = is_array( $typed['rows'] ?? null ) ? array_values( array_filter( $typed['rows'], static function ( $r ) { return is_array( $r ) && '' !== implode( '', array_filter( array_diff_key( $r, [ 'then' => 1 ] ), 'is_string' ) ); } ) ) : $rows;
		}
		$sign  = ZDZ_Business_Profile::sign();
		$price = static function ( string $k, string $label, string $help ) use ( $now, $sign ): void {
			echo '<p><label>' . esc_html( $label ) . ' <input type="number" step="any" min="0" class="small-text" style="width:8em" name="fact[' . esc_attr( $k ) . ']" value="' . esc_attr( $now[ $k ] ) . '"> ' . esc_html( $sign ) . '</label><br><small>' . esc_html( $help ) . '</small></p>';
		};
		$all   = zcc_items();
		uasort( $all, static function ( $a, $b ) { return strcasecmp( (string) $a['display_name'], (string) $b['display_name'] ); } );
		unset( $all[ $id ] );
		$then  = [ 'is' => __( 'it counts as', 'zorderz' ), 'adds' => __( 'on top comes one', 'zorderz' ), 'each' => __( 'on top comes one for each piece', 'zorderz' ) ];
		$cells = [ 'says' => __( 'When the line says', 'zorderz' ), 'then' => __( 'then', 'zorderz' ), 'item' => __( 'item', 'zorderz' ), 'not_before' => __( 'but not right before', 'zorderz' ), 'unless' => __( 'and not when it also says', 'zorderz' ) ];
		?>
		<div class="card zcc-card zcc-wide-card" id="zcc-goods-item">
		<h3><?php echo esc_html( (string) $item['display_name'] ); ?></h3>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="zcc_goods_item"><input type="hidden" name="fact[item]" value="<?php echo esc_attr( $id ); ?>"><?php wp_nonce_field( 'zcc_goods_item' ); ?>
			<?php if ( 'service' !== ( $item['type'] ?? '' ) ) : ?>
				<?php
				$price( 'from', __( 'A new one sells for at least', 'zorderz' ), __( 'A line that names it for less sold a part, or work on one. Empty: any price sells a new one.', 'zorderz' ) );
				$price( 'with_work_from', __( 'With a word of work on the line, at least', 'zorderz' ), __( '"Lamp repair, new Example lamp": from this price on a new one was sold as well. Empty: such a line is always work.', 'zorderz' ) );
				$price( 'ask_from', __( 'List work for a person from', 'zorderz' ), __( 'Work at this price or more could have been a new one. It counts as work, and somebody is asked to look.', 'zorderz' ) );
				$price( 'pair_from', __( 'A pair sells for at least', 'zorderz' ), __( 'From this price "double", "pair", or "set" is two pieces. Empty: those words change nothing.', 'zorderz' ) );
				?>
				<p><label><?php esc_html_e( 'Its name counts only beside one of these words', 'zorderz' ); ?><br>
					<input type="text" class="regular-text" style="max-width:100%" name="fact[only_with]" value="<?php echo esc_attr( $now['only_with'] ); ?>"></label><br>
					<small><?php esc_html_e( 'For a name that is a place or an everyday word too. With a comma between them. A name before "Drive", "Street", and the like is never an item.', 'zorderz' ); ?></small></p>
			<?php endif; ?>
			<h4><?php esc_html_e( 'What else a line can hold', 'zorderz' ); ?></h4>
			<p class="description"><?php esc_html_e( 'A finish that costs more, or something that comes on top: each is an item of its own in the catalog, with its own cost. Not counted: after "no" or "without", what the customer brings, and what another priced line of the invoice sells. Empty a row to take it out.', 'zorderz' ); ?></p>
			<table class="widefat striped zcc-table"><thead><tr><?php foreach ( $cells as $label ) : ?><th scope="col"><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead><tbody>
			<?php foreach ( array_merge( $rows, array_fill( 0, self::EMPTY_ROWS, [] ) ) as $i => $r ) : ?>
				<tr>
				<?php foreach ( $cells as $k => $label ) : ?>
					<td data-label="<?php echo esc_attr( $label ); ?>">
					<?php
					$name = 'fact[rows][' . (int) $i . '][' . $k . ']';
					$v    = is_string( $r[ $k ] ?? null ) ? $r[ $k ] : '';
					if ( 'item' === $k ) {
						self::pick( $name, $v, $all, $label );
					} elseif ( 'then' === $k ) {
						echo '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '" style="max-width:100%">';
						foreach ( $then as $value => $words ) {
							echo '<option value="' . esc_attr( $value ) . '"' . selected( $v, $value, false ) . '>' . esc_html( $words ) . '</option>';
						}
						echo '</select>';
					} else {
						echo '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( $v ) . '" aria-label="' . esc_attr( $label ) . '" style="width:100%">';
					}
					?>
					</td>
				<?php endforeach; ?>
				</tr>
			<?php endforeach; ?>
			</tbody></table>
			<p><button class="button button-primary"><?php esc_html_e( 'Save', 'zorderz' ); ?></button> <a class="button" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Cancel', 'zorderz' ); ?></a></p>
		</form></div>
		<?php
	}

	/* ── an Identity Pack ── */

	public static function register_pack( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : [];
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['commission-goods'] = ZDZ_Identity_Pack::option_consumer( __( 'Commission: goods on invoices', 'zorderz' ), 'rules', [ 'commission.goods' ], [ __CLASS__, 'plan' ] );
		}
		return $consumers;
	}

	/** rules.yml `commission.goods`: each key in place of the one kept now. */
	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$in   = $data['commission.goods'] ?? null;
		if ( ! is_array( $in ) ) {
			return $plan;
		}
		ZDZ_Identity_Pack::refuse_extra( $plan, 'commission.goods', $in, self::KEYS );
		$new = ZCC_Goods::clean( $in );
		foreach ( self::KEYS as $k ) {
			if ( ! array_key_exists( $k, $in ) ) {
				continue;
			}
			$bad = in_array( $k, [ 'work_words', 'pair_words', 'site_words', 'site_items' ], true ) ? ( $in[ $k ] && ! $new[ $k ] ) : ( ! is_scalar( $in[ $k ] ) || trim( (string) $in[ $k ] ) !== $new[ $k ] );
			if ( $bad ) {
				$plan['refused'][] = [ 'path' => 'commission.goods.' . $k, 'why' => 'free_pieces' === $k ? __( '"count" or "skip" is needed here.', 'zorderz' ) : ( strpos( $k, '_from' ) ? __( 'A month is needed here, such as 2027-01.', 'zorderz' ) : __( 'A list of words is needed here.', 'zorderz' ) ) ];
			} else {
				ZDZ_Identity_Pack::plan_key( $plan, 'commission.goods.' . $k, ZCC_Goods::OPTION, $k, $new[ $k ] );
			}
		}
		return $plan;
	}
}
