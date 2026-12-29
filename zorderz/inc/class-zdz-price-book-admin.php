<?php
/**
 * Zorderz -> Price Book: the administrator's view of ZDZ_Price_Book.
 *
 * One page. What is live (version, the pack it came from, its families), and for each family the review an owner
 * needs: its price rules and business rules, every priced item with its price and pair price, and -- for an
 * administrator only -- its supplier cost and margin, the items that carry a cost but no customer price, and the
 * items to review (price below cost, thin margin). Below that, the one-use entitlements (a free service earned by a
 * purchase) with Void, so a declined document gives the customer the entitlement back. And the jobs sold at one price
 * (ZDZ_Price_Book_Packages): the one part of the page that is filled in here, for a business without a pack.
 *
 * The book itself changes through the business's Identity Pack (Zorderz -> Identity Pack: preview, apply, revert) or
 * item by item in the Item Engine. manage_options to open; costs only for the admin rung (ZDZ_Price_Book::
 * may_see_costs); every action nonce-checked and logged.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Price_Book_Admin {

	const PAGE = 'zdz-price-book';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ), 21 );
		add_action( 'admin_post_zdz_pb_void_use', array( __CLASS__, 'handle_void_use' ) );
		add_action( 'admin_post_zdz_pb_packages', array( __CLASS__, 'handle_packages' ) );
	}

	public static function add_page() {
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) {
			return;
		}
		add_submenu_page( 'zdz-core-settings', __( 'Price Book', 'zorderz' ), __( 'Price Book', 'zorderz' ), ZDZ_Price_Book::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	/* ------------------------------------------------------------------ actions */

	public static function handle_void_use() {
		if ( ! current_user_can( ZDZ_Price_Book::CAP ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( 'zdz_pb_void_use' );
		$id  = absint( wp_unslash( $_POST['id'] ?? 0 ) );   // phpcs:ignore WordPress.Security.NonceVerification -- checked above
		$why = sanitize_text_field( wp_unslash( (string) ( $_POST['why'] ?? '' ) ) );   // phpcs:ignore WordPress.Security.NonceVerification
		$ok  = ZDZ_Price_Book::release_entitlement( $id, (int) get_current_user_id(), '' !== $why ? $why : 'voided by an administrator' );
		set_transient( 'zdz_pb_msg_' . (int) get_current_user_id(), array( $ok ? __( 'Voided. That purchase earns its entitlement again.', 'zorderz' ) : __( 'That use was already voided.', 'zorderz' ), $ok ), 300 );
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'zdz_pb_done' => $ok ? '1' : '0' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The packages as the page sends them: all of them, checked, or none. What cannot be read is said, and what was typed comes
	 * back with it.
	 */
	public static function handle_packages() {
		if ( ! current_user_can( ZDZ_Price_Book::CAP ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( 'zdz_pb_packages' );
		$uid                 = (int) get_current_user_id();
		$typed               = self::typed_packages( wp_unslash( is_array( $_POST['pkg'] ?? null ) ? $_POST['pkg'] : array() ) );   // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification -- nonce checked above; every value is cleaned by typed_packages() and ZDZ_Price_Book_Packages::clean()
		list( $ok, $errors ) = ZDZ_Price_Book_Packages::clean( $typed );
		if ( $errors ) {
			set_transient( 'zdz_pb_typed_' . $uid, $typed, 900 );
			set_transient( 'zdz_pb_msg_' . $uid, array( __( 'Not saved.', 'zorderz' ) . ' ' . implode( ' ', array_slice( $errors, 0, 8 ) ), false ), 300 );
		} else {
			update_option( ZDZ_Price_Book_Packages::OPTION, $ok, true );
			delete_transient( 'zdz_pb_typed_' . $uid );
			set_transient( 'zdz_pb_msg_' . $uid, array( __( 'Saved. New estimates are worked out this way from now on.', 'zorderz' ), true ), 300 );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'zdz_pb_done' => $errors ? '0' : '1' ), admin_url( 'admin.php' ) ) . '#zdz-pb-packages' );
		exit;
	}

	/** The form's rows as ZDZ_Price_Book_Packages takes them: empty rows and packages ticked for removal left out, figures as this business types them. */
	public static function typed_packages( array $form ): array {
		$t   = static function ( $v ): string {
			return is_scalar( $v ) ? trim( (string) $v ) : '';
		};
		$num = static function ( $v, bool $money ) use ( $t ) {
			$v = $t( $v );
			$r = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::read_number( $v, 2, $money ) : $v;
			$r = null === $r ? $v : str_replace( array( ',', ' ', '$' ), '', (string) $r );
			return '' === $r ? null : ( is_numeric( $r ) ? (float) $r : $v );
		};
		$rows = static function ( $list, array $keep ) use ( $t ): array {
			return array_values( array_filter( is_array( $list ) ? $list : array(), static function ( $r ) use ( $t, $keep ) {
				return is_array( $r ) && '' !== implode( '', array_map( static function ( $k ) use ( $t, $r ) { return $t( $r[ $k ] ?? '' ); }, $keep ) );
			} ) );
		};
		$out = array();
		foreach ( $form as $p ) {
			if ( ! is_array( $p ) || ! empty( $p['remove'] ) ) {
				continue;
			}
			$parts  = array_map( static function ( $r ) use ( $t, $num ) {
				return array( 'id' => $t( $r['id'] ?? '' ), 'name' => $t( $r['name'] ?? '' ), 'words' => $t( $r['words'] ?? '' ), 'price' => $num( $r['price'] ?? '', true ), 'alone' => $num( $r['alone'] ?? '', true ) );
			}, $rows( $p['parts'] ?? array(), array( 'name', 'words', 'price', 'alone' ) ) );
			$extras = array_map( static function ( $r ) use ( $t, $num ) {
				return array( 'id' => $t( $r['id'] ?? '' ), 'name' => $t( $r['name'] ?? '' ), 'words' => $t( $r['words'] ?? '' ), 'price' => $num( $r['price'] ?? '', true ), 'with' => $t( $r['with'] ?? '' ), 'each' => max( 1, (int) $t( $r['each'] ?? '1' ) ), 'count_words' => $t( $r['count_words'] ?? '' ), 'alone' => $num( $r['alone'] ?? '', true ) );
			}, $rows( $p['extras'] ?? array(), array( 'name', 'words', 'price', 'alone' ) ) );
			$a      = is_array( $p['alone'] ?? null ) ? $p['alone'] : array();
			$alone  = array( 'name' => $t( $a['name'] ?? '' ), 'text' => $t( $a['text'] ?? '' ), 'words' => $t( $a['words'] ?? '' ), 'share' => $num( $a['share'] ?? '', false ), 'rest' => $t( $a['rest'] ?? '' ), 'always' => $t( $a['always'] ?? '' ) );
			$sizes  = array_map( static function ( $r ) use ( $t, $num ) {
				return array( 'of' => $t( $r['of'] ?? '' ), 'short' => $num( $r['short'] ?? '', false ), 'long' => $num( $r['long'] ?? '', false ), 'area' => $num( $r['area'] ?? '', false ), 'part' => $t( $r['part'] ?? '' ) );
			}, $rows( $p['sizes'] ?? array(), array( 'part' ) ) );
			$leave  = array_map( static function ( $r ) use ( $t ) {
				return array( 'words' => $t( $r['words'] ?? '' ), 'note' => $t( $r['note'] ?? '' ) );
			}, $rows( $p['leave_out'] ?? array(), array( 'words', 'note' ) ) );
			if ( ! $parts && ! $extras && '' === $t( $p['name'] ?? '' ) ) {
				continue;   // the empty one at the end
			}
			$out[] = array( 'id' => $t( $p['id'] ?? '' ), 'name' => $t( $p['name'] ?? '' ), 'text' => $t( $p['text'] ?? '' ), 'words' => $t( $p['words'] ?? '' ), 'general' => $t( $p['general'] ?? '' ), 'general_part' => $t( $p['general_part'] ?? '' ), 'parts' => $parts, 'extras' => $extras, 'sizes' => $sizes, 'leave_out' => $leave, 'alone' => $alone );
		}
		return $out;
	}

	/* ------------------------------------------------------------------ screen */

	private static function money( $v ) {
		return null === $v ? '<span class="zdz-pb-muted">–</span>' : esc_html( number_format_i18n( (float) $v, ( floor( (float) $v ) == (float) $v ) ? 0 : 2 ) );
	}

	private static function user_label( $uid ) {
		$uid = (int) $uid;
		if ( $uid <= 0 ) {
			return '–';
		}
		$ini = (string) get_user_meta( $uid, 'zdz_user_initials', true );
		if ( '' !== $ini ) {
			return $ini;
		}
		$u = get_userdata( $uid );
		return $u ? (string) $u->display_name : '#' . $uid;
	}

	public static function render() {
		if ( ! current_user_can( ZDZ_Price_Book::CAP ) || ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on() ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		ZDZ_Price_Book::ensure_tables();
		$uid   = (int) get_current_user_id();
		$costs = ZDZ_Price_Book::may_see_costs( $uid );

		echo '<div class="wrap zdz-pb"><h1>' . esc_html__( 'Price Book', 'zorderz' ) . '</h1>';
		echo '<style>.zdz-pb .zdz-pb-card{background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:12px 16px;margin:12px 0}.zdz-pb table{border-collapse:collapse;width:100%}.zdz-pb th,.zdz-pb td{text-align:left;padding:4px 8px;border-bottom:1px solid #eee;vertical-align:top}.zdz-pb td.n,.zdz-pb th.n{text-align:right;font-variant-numeric:tabular-nums}.zdz-pb-muted{color:#757575}.zdz-pb-warn{color:#8a4b00}.zdz-pb-scroll{max-height:520px;overflow:auto}</style>';

		$msg = get_transient( 'zdz_pb_msg_' . $uid );
		if ( is_array( $msg ) && isset( $_GET['zdz_pb_done'] ) ) {   // phpcs:ignore WordPress.Security.NonceVerification -- display only
			delete_transient( 'zdz_pb_msg_' . $uid );
			echo '<div class="notice ' . ( $msg[1] ? 'notice-success' : 'notice-error' ) . '"><p>' . esc_html( (string) $msg[0] ) . '</p></div>';
		}

		$pub = ZDZ_Price_Book::published();
		$ver = get_option( ZDZ_Price_Book::VERSION_OPT, array() );
		echo '<div class="zdz-pb-card"><h2 style="margin-top:0">' . esc_html__( 'Live now', 'zorderz' ) . '</h2>';
		if ( $pub ) {
			echo '<p><strong>' . esc_html( $pub['version'] ) . '</strong>';
			if ( is_array( $ver ) && ! empty( $ver['pack'] ) ) {
				/* translators: 1: pack name, 2: date */
				echo ' · ' . esc_html( sprintf( __( 'from the pack %1$s, %2$s', 'zorderz' ), (string) $ver['pack'], empty( $ver['applied_at'] ) ? '' : wp_date( get_option( 'date_format' ), (int) strtotime( (string) $ver['applied_at'] ) ) ) );
			}
			echo ' · ' . esc_html( sprintf( /* translators: %d: items */ _n( '%d item', '%d items', count( $pub['items'] ), 'zorderz' ), count( $pub['items'] ) ) ) . '</p>';
		} else {
			echo '<p><strong>' . esc_html__( 'There is no price book.', 'zorderz' ) . '</strong> ' . esc_html__( 'The apps keep their own pricing until one is added.', 'zorderz' ) . '</p>';
		}
		echo '<p class="zdz-pb-muted">' . esc_html__( 'The price book comes from your Identity Pack (catalog, pricing and costs files): preview it, apply it and revert it on the Identity Pack screen. Single items can be changed in the Item Engine.', 'zorderz' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=zdz-identity-pack' ) ) . '">' . esc_html__( 'Identity Pack', 'zorderz' ) . '</a> · <a href="' . esc_url( admin_url( 'admin.php?page=zdz-item-engine' ) ) . '">' . esc_html__( 'Item Engine', 'zorderz' ) . '</a></p>';
		echo '</div>';

		do_action( 'zdz_price_book_page' );   // the versions of the list (ZDZ_Price_Book_Versions)

		foreach ( $pub ? $pub['families'] : array() as $key => $fam ) {
			self::render_family( $key, $fam, $costs );
		}

		self::render_packages( $uid );

		$uses = ZDZ_Price_Book::entitlement_uses( 50 );
		echo '<div class="zdz-pb-card"><h2 style="margin-top:0">' . esc_html__( 'One-use entitlements', 'zorderz' ) . '</h2>';
		if ( ! $uses ) {
			echo '<p class="zdz-pb-muted">' . esc_html__( 'None yet. When a document receives an entitlement it is listed here, with the purchase that earned it. Void one when that document is declined or replaced, so the customer keeps the entitlement.', 'zorderz' ) . '</p>';
		} else {
			echo '<table><thead><tr><th>' . esc_html__( 'When', 'zorderz' ) . '</th><th>' . esc_html__( 'Rule', 'zorderz' ) . '</th><th>' . esc_html__( 'Billing client', 'zorderz' ) . '</th><th>' . esc_html__( 'Earned by', 'zorderz' ) . '</th><th>' . esc_html__( 'Used on', 'zorderz' ) . '</th><th>' . esc_html__( 'By', 'zorderz' ) . '</th><th>' . esc_html__( 'Status', 'zorderz' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $uses as $u ) {
				$live = 1 === (int) ( $u['live'] ?? 0 );
				echo '<tr><td>' . esc_html( substr( (string) $u['used_at'], 0, 16 ) ) . '</td><td>' . esc_html( (string) $u['rule_id'] ) . '</td><td>#' . esc_html( (string) $u['client_id'] ) . '</td><td>#' . esc_html( (string) $u['qualifying_doc'] ) . ' ' . esc_html( (string) $u['qualifying_date'] ) . '</td>';
				echo '<td>' . esc_html( '' !== (string) $u['used_doc'] ? (string) $u['used_doc'] : __( '(reserved)', 'zorderz' ) ) . '</td><td>' . esc_html( self::user_label( $u['used_by'] ) ) . '</td>';
				echo '<td>' . ( $live ? esc_html__( 'in use', 'zorderz' ) : esc_html__( 'voided', 'zorderz' ) . ' ' . esc_html( substr( (string) $u['voided_at'], 0, 16 ) ) ) . '</td><td>';
				if ( $live ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline">';
					wp_nonce_field( 'zdz_pb_void_use' );
					echo '<input type="hidden" name="action" value="zdz_pb_void_use"><input type="hidden" name="id" value="' . (int) $u['id'] . '"><button class="button">' . esc_html__( 'Void', 'zorderz' ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		echo '</div></div>';
	}

	private static function render_family( $key, array $fam, $costs ) {
		echo '<div class="zdz-pb-card"><h2 style="margin-top:0">' . esc_html( (string) $fam['label'] ) . ' <span class="zdz-pb-muted">(' . esc_html( (string) $key ) . ')</span></h2>';
		if ( $fam['price_rules'] || $fam['rules'] ) {
			echo '<ul>';
			foreach ( (array) $fam['price_rules'] as $what => $price ) {
				echo '<li><strong>' . esc_html( (string) $what ) . ':</strong> ' . esc_html( (string) $price ) . '</li>';
			}
			foreach ( (array) $fam['rules'] as $r ) {
				echo '<li><strong>' . esc_html__( 'Rule:', 'zorderz' ) . '</strong> ' . esc_html( (string) ( $r['text'] ?? '' ) ) . '</li>';
			}
			echo '</ul>';
		}
		$priced    = array();
		$cost_only = array();
		$warn      = array();
		$thin      = ZDZ_Price_Book::thin_margin();
		foreach ( ZDZ_Price_Book::items( $key ) as $sku => $it ) {
			$c = $costs ? ZDZ_Price_Book::cost( $sku ) : null;
			if ( null === ( $it['price'] ?? null ) ) {
				$cost_only[ $sku ] = array( $it, $c );
				continue;
			}
			$priced[ $sku ] = array( $it, $c );
			if ( null !== $c && (float) $it['price'] > 0 ) {
				if ( (float) $it['price'] < $c ) {
					$warn[] = $sku . ': ' . __( 'price below cost', 'zorderz' );
				} elseif ( ( (float) $it['price'] - $c ) / (float) $it['price'] < $thin ) {
					$warn[] = $sku . ': ' . __( 'thin margin', 'zorderz' );
				}
			}
		}
		if ( $warn ) {
			echo '<p class="zdz-pb-warn"><strong>' . esc_html( sprintf( /* translators: %d: count */ _n( '%d to review:', '%d to review:', count( $warn ), 'zorderz' ), count( $warn ) ) ) . '</strong> ' . esc_html( implode( '; ', array_slice( $warn, 0, 20 ) ) ) . ( count( $warn ) > 20 ? ' …' : '' ) . '</p>';
		}
		/* translators: %d: count */
		echo '<h3>' . esc_html( sprintf( __( 'Priced items (%d)', 'zorderz' ), count( $priced ) ) ) . '</h3><div class="zdz-pb-scroll"><table><thead><tr><th>SKU</th><th>' . esc_html__( 'Item', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Price', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Pair', 'zorderz' ) . '</th>';
		if ( $costs ) {
			echo '<th class="n">' . esc_html__( 'Cost', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Margin', 'zorderz' ) . '</th>';
		}
		echo '<th>' . esc_html__( 'Basis', 'zorderz' ) . '</th></tr></thead><tbody>';
		foreach ( $priced as $sku => $row ) {
			list( $it, $c ) = $row;
			echo '<tr><td>' . esc_html( (string) $sku ) . '</td><td>' . esc_html( (string) ( $it['label'] ?? '' ) ) . ( ! empty( $it['warning'] ) ? '<br><span class="zdz-pb-warn">' . esc_html( (string) $it['warning'] ) . '</span>' : '' ) . '</td>';
			echo '<td class="n">' . self::money( $it['price'] ) . '</td><td class="n">' . self::money( $it['double_price'] ?? null ) . '</td>';   // phpcs:ignore -- money() escapes
			if ( $costs ) {
				$m = ( null !== $c && (float) $it['price'] > 0 ) ? round( 100 * ( (float) $it['price'] - $c ) / (float) $it['price'] ) . '%' : '–';
				echo '<td class="n">' . self::money( $c ) . '</td><td class="n">' . esc_html( $m ) . '</td>';   // phpcs:ignore -- money() escapes
			}
			echo '<td>' . esc_html( (string) ( $it['price_basis'] ?? '' ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
		if ( $costs && $cost_only ) {
			/* translators: %d: count */
			echo '<details><summary>' . esc_html( sprintf( __( 'Items with a cost and no customer price (%d)', 'zorderz' ), count( $cost_only ) ) ) . '</summary><div class="zdz-pb-scroll"><table><thead><tr><th>SKU</th><th>' . esc_html__( 'Item', 'zorderz' ) . '</th><th class="n">' . esc_html__( 'Cost', 'zorderz' ) . '</th><th>' . esc_html__( 'Unit', 'zorderz' ) . '</th></tr></thead><tbody>';
			foreach ( array_slice( $cost_only, 0, 2000, true ) as $sku => $row ) {
				list( $it, $c ) = $row;
				echo '<tr><td>' . esc_html( (string) $sku ) . '</td><td>' . esc_html( (string) ( $it['label'] ?? '' ) ) . '</td><td class="n">' . self::money( $c ) . '</td><td>' . esc_html( (string) ( $it['uom'] ?? '' ) ) . '</td></tr>';   // phpcs:ignore -- money() escapes
			}
			echo '</tbody></table></div></details>';
		} elseif ( $cost_only ) {
			/* translators: %d: count */
			echo '<p class="zdz-pb-muted">' . esc_html( sprintf( __( '%d items have no customer price (quote by hand).', 'zorderz' ), count( $cost_only ) ) ) . '</p>';
		}
		echo '</div>';
	}

	/* ------------------------------------------------------------------ one price for a whole job */

	/** A box of the form. $a: { value, type, size, label (read out), attrs } */
	private static function box( string $name, $value, string $label, string $class = 'regular-text', string $mode = '' ): string {
		return '<input type="text" name="' . esc_attr( $name ) . '" value="' . esc_attr( is_scalar( $value ) ? (string) $value : '' ) . '" class="' . esc_attr( $class ) . '" aria-label="' . esc_attr( $label ) . '"' . ( '' !== $mode ? ' inputmode="' . esc_attr( $mode ) . '"' : '' ) . '>';
	}

	/** A choice among a package's parts. */
	private static function choice( string $name, array $parts, string $chosen, string $none, string $label ): string {
		$h = '<select name="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $label ) . '"><option value="">' . esc_html( $none ) . '</option>';
		foreach ( $parts as $p ) {
			$v  = '' !== (string) ( $p['id'] ?? '' ) ? (string) $p['id'] : (string) ( $p['name'] ?? '' );
			$h .= '<option value="' . esc_attr( $v ) . '"' . selected( $chosen, $v, false ) . '>' . esc_html( (string) ( $p['name'] ?? '' ) ) . '</option>';
		}
		return $h . '</select>';
	}

	private static function plain( $v ): string {
		$v = null === $v || '' === $v ? '' : ( is_numeric( $v ) ? rtrim( rtrim( number_format( (float) $v, 2, '.', '' ), '0' ), '.' ) : (string) $v );
		return class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::typed_number( $v ) : $v;
	}

	private static function said( $v ): string {
		return is_array( $v ) ? implode( ', ', array_map( 'strval', $v ) ) : (string) $v;
	}

	/**
	 * A table whose rows the person fills in: what is there, then empty ones. The names of the boxes carry the row's place.
	 *
	 * @param callable $row ( array $values, string $name ) => cells
	 */
	private static function rows_table( string $base, array $heads, array $rows, int $empty, callable $row ): void {
		echo '<div class="zdz-pb-scroll"><table class="zdz-pb-rows"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$rows = array_merge( array_values( $rows ), array_fill( 0, $empty, array() ) );
		foreach ( $rows as $i => $r ) {
			echo '<tr><td>' . implode( '</td><td>', $row( $r, $base . '[' . $i . ']' ) ) . '</td></tr>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- box() and choice() escape
		}
		echo '</tbody></table></div><p><button type="button" class="button zdz-pb-more">' . esc_html__( 'Add a row', 'zorderz' ) . '</button></p>';
	}

	private static function render_packages( int $uid ): void {
		$typed = isset( $_GET['zdz_pb_done'] ) && '0' === $_GET['zdz_pb_done'] ? get_transient( 'zdz_pb_typed_' . $uid ) : false;   // phpcs:ignore WordPress.Security.NonceVerification -- which copy is shown
		$list  = is_array( $typed ) ? $typed : ZDZ_Price_Book_Packages::all();
		echo '<div class="zdz-pb-card" id="zdz-pb-packages"><h2 style="margin-top:0">' . esc_html__( 'One price for a whole job', 'zorderz' ) . '</h2>';
		echo '<p class="zdz-pb-muted" style="max-width:760px">' . esc_html__( 'For work you sell at one price: the estimate shows one line with the price, and under it what is in it, each part with its count and no price. Zorderz adds the price up from the count and the price of each part, and again when a count changes. Leave this empty and nothing changes.', 'zorderz' ) . '</p>';
		echo '<style>.zdz-pb-pkg{border-top:1px solid #dcdcde;padding:10px 0}.zdz-pb-pkg summary{font-weight:600;cursor:pointer}.zdz-pb-pkg h4{margin:16px 0 4px}.zdz-pb-rows input{width:100%;min-width:90px}.zdz-pb-rows input.small-text{min-width:70px}.zdz-pb-pkg p label{display:block;margin-bottom:2px}</style>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'zdz_pb_packages' );
		echo '<input type="hidden" name="action" value="zdz_pb_packages">';
		foreach ( array_merge( array_values( $list ), array( array() ) ) as $i => $p ) {
			self::render_package( 'pkg[' . $i . ']', $p, is_array( $typed ) );
		}
		echo '<p><button class="button button-primary">' . esc_html__( 'Save', 'zorderz' ) . '</button></p></form>';
		?>
		<script>
		document.querySelectorAll( '.zdz-pb-more' ).forEach( function ( b ) {
			b.addEventListener( 'click', function () {
				var body = b.parentNode.previousElementSibling.querySelector( 'tbody' ), last = body.rows[ body.rows.length - 1 ], row = last.cloneNode( true ), n = body.rows.length;
				row.querySelectorAll( 'input,select' ).forEach( function ( f ) {
					f.name = f.name.replace( /\[\d+\](\[[a-z_]+\])$/, '[' + n + ']$1' );
					f.value = '';
				} );
				body.appendChild( row );
				row.querySelector( 'input:not([type=hidden]),select' ).focus();
			} );
		} );
		</script>
		<?php
		echo '</div>';
	}

	private static function render_package( string $n, array $p, bool $open ): void {
		$parts = array_values( (array) ( $p['parts'] ?? array() ) );
		$words = __( 'Other words for it, with commas', 'zorderz' );
		echo '<details class="zdz-pb-pkg"' . ( $open && $p ? ' open' : '' ) . '><summary>' . esc_html( $p ? (string) $p['name'] : __( 'Add a job at one price', 'zorderz' ) ) . '</summary>';
		echo '<input type="hidden" name="' . esc_attr( $n ) . '[id]" value="' . esc_attr( (string) ( $p['id'] ?? '' ) ) . '">';
		$line = static function ( string $k, string $label, string $hint ) use ( $n, $p ) {
			echo '<p><label>' . esc_html( $label ) . '</label>' . self::box( $n . '[' . $k . ']', self::said( $p[ $k ] ?? '' ), $label, 'large-text' ) . '<span class="description">' . esc_html( $hint ) . '</span></p>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- box() escapes
		};
		$line( 'name', __( 'Name of the line with the price', 'zorderz' ), __( 'Such as: Outdoor lighting, installed', 'zorderz' ) );
		$line( 'text', __( 'What stands under it', 'zorderz' ), __( 'Such as: All fixtures, wiring, and set-up', 'zorderz' ) );
		$line( 'words', __( 'Other ways that line is said, with commas', 'zorderz' ), '' );

		echo '<h4>' . esc_html__( 'What it is made of', 'zorderz' ) . '</h4><p class="description">' . esc_html__( 'The price is of one, installed. Leave it empty to use the price the line has from your catalog.', 'zorderz' ) . '</p>';
		$own = __( 'Price when the customer does it', 'zorderz' );
		self::rows_table( $n . '[parts]', array( __( 'Part', 'zorderz' ), $words, __( 'Price of one', 'zorderz' ), $own ), $parts, $p ? 2 : 4, static function ( array $r, string $at ) use ( $words, $own ): array {
			return array(
				'<input type="hidden" name="' . esc_attr( $at . '[id]' ) . '" value="' . esc_attr( (string) ( $r['id'] ?? '' ) ) . '">' . self::box( $at . '[name]', $r['name'] ?? '', __( 'Part', 'zorderz' ) ),
				self::box( $at . '[words]', self::said( $r['words'] ?? '' ), $words ),
				self::box( $at . '[price]', self::plain( $r['price'] ?? '' ), __( 'Price of one', 'zorderz' ), 'small-text', 'decimal' ),
				self::box( $at . '[alone]', self::plain( $r['alone'] ?? '' ), $own, 'small-text', 'decimal' ),
			);
		} );

		echo '<h4>' . esc_html__( 'When the size makes it another part', 'zorderz' ) . '</h4><p class="description">' . esc_html__( 'In inches, either way round. The first row that holds the size counts. A row without a size holds every other one. Save the parts first, then choose them here.', 'zorderz' ) . '</p>';
		self::rows_table( $n . '[sizes]', array( __( 'A line that says', 'zorderz' ), __( 'short side up to', 'zorderz' ), __( 'long side up to', 'zorderz' ), __( 'area up to', 'zorderz' ), __( 'is', 'zorderz' ) ), (array) ( $p['sizes'] ?? array() ), 2, static function ( array $r, string $at ) use ( $parts ): array {
			return array(
				self::choice( $at . '[of]', $parts, (string) ( $r['of'] ?? '' ), __( 'a general name', 'zorderz' ), __( 'A line that says', 'zorderz' ) ),
				self::box( $at . '[short]', self::plain( $r['short'] ?? '' ), __( 'Short side up to, in inches', 'zorderz' ), 'small-text', 'decimal' ),
				self::box( $at . '[long]', self::plain( $r['long'] ?? '' ), __( 'Long side up to, in inches', 'zorderz' ), 'small-text', 'decimal' ),
				self::box( $at . '[area]', self::plain( $r['area'] ?? '' ), __( 'Area up to, in square inches', 'zorderz' ), 'small-text', 'decimal' ),
				self::choice( $at . '[part]', $parts, (string) ( $r['part'] ?? '' ), __( 'Choose', 'zorderz' ), __( 'The part it is then', 'zorderz' ) ),
			);
		} );
		$line( 'general', __( 'Names that do not say which part, with commas', 'zorderz' ), __( 'Such as: light, fixture. The text under the line, or its size, then says which.', 'zorderz' ) );
		echo '<p><label>' . esc_html__( 'When nothing says which, it is', 'zorderz' ) . '</label>' . self::choice( $n . '[general_part]', $parts, (string) ( $p['general_part'] ?? '' ), __( 'not counted, and I am told', 'zorderz' ), __( 'When nothing says which, it is', 'zorderz' ) ) . '</p>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- choice() escapes

		echo '<h4>' . esc_html__( 'Extras that are in the price', 'zorderz' ) . '</h4><p class="description">' . esc_html__( 'Each one adds its own price and, when it takes a part, that many pieces of it at the part\'s price. The last box: words that say another number of pieces, such as "large" in "2 large".', 'zorderz' ) . '</p>';
		self::rows_table( $n . '[extras]', array( __( 'Extra', 'zorderz' ), $words, __( 'Price of one', 'zorderz' ), __( 'takes the part', 'zorderz' ), __( 'pieces of it', 'zorderz' ), __( 'Words after a number of pieces', 'zorderz' ), $own ), array_values( (array) ( $p['extras'] ?? array() ) ), 1, static function ( array $r, string $at ) use ( $parts, $words, $own ): array {
			return array(
				'<input type="hidden" name="' . esc_attr( $at . '[id]' ) . '" value="' . esc_attr( (string) ( $r['id'] ?? '' ) ) . '">' . self::box( $at . '[name]', $r['name'] ?? '', __( 'Extra', 'zorderz' ) ),
				self::box( $at . '[words]', self::said( $r['words'] ?? '' ), $words ),
				self::box( $at . '[price]', self::plain( $r['price'] ?? '' ), __( 'Price of one', 'zorderz' ), 'small-text', 'decimal' ),
				self::choice( $at . '[with]', $parts, (string) ( $r['with'] ?? '' ), __( 'none', 'zorderz' ), __( 'The part it takes', 'zorderz' ) ),
				self::box( $at . '[each]', (string) ( $r['each'] ?? '' ), __( 'Pieces of it', 'zorderz' ), 'small-text', 'numeric' ),
				self::box( $at . '[count_words]', self::said( $r['count_words'] ?? '' ), __( 'Words after a number of pieces', 'zorderz' ) ),
				self::box( $at . '[alone]', self::plain( $r['alone'] ?? '' ), $own, 'small-text', 'decimal' ),
			);
		} );

		$a    = is_array( $p['alone'] ?? null ) ? $p['alone'] : array();
		$name = array_column( $parts, 'name', 'id' );
		$its  = static function ( string $k, $v, string $label, string $hint, string $class = 'large-text', string $mode = '' ) use ( $n ) {
			echo '<p><label>' . esc_html( $label ) . '</label>' . self::box( $n . '[alone][' . $k . ']', $v, $label, $class, $mode ) . '<span class="description">' . esc_html( $hint ) . '</span></p>';   // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- box() escapes
		};
		echo '<h4>' . esc_html__( 'When the customer does the work alone', 'zorderz' ) . '</h4><p class="description">' . esc_html__( 'They take the parts, all of them or some, and pay a share of the price, or the materials only: then give each part above its price for that. The estimate shows one line for what they do and one for the rest, each over its own parts. Leave this empty and there is no such price.', 'zorderz' ) . '</p>';
		$its( 'name', $a['name'] ?? '', __( 'Name of the line for what the customer does', 'zorderz' ), __( 'Such as: Outdoor lights, ready for you to put up', 'zorderz' ) );
		$its( 'text', $a['text'] ?? '', __( 'What stands under it', 'zorderz' ), '' );
		$its( 'share', self::plain( $a['share'] ?? '' ), __( 'Share of the price, in percent', 'zorderz' ), __( 'Such as 50 for half the price. A part with a price of its own for it costs that.', 'zorderz' ), 'small-text', 'decimal' );
		$its( 'words', self::said( $a['words'] ?? '' ), __( 'Words that call for it, with commas', 'zorderz' ), __( 'Such as: do it themselves, by himself, materials only. An estimate changed with one of these is parted by itself; parts named with a number are the customer\'s, and without any all of them.', 'zorderz' ) );
		$its( 'rest', $a['rest'] ?? '', __( 'Name of the line for the rest', 'zorderz' ), __( 'Such as: Outdoor lighting, the part we install. Empty: the name above.', 'zorderz' ) );
		$its( 'always', self::said( array_map( static function ( $id ) use ( $name ) { return $name[ $id ] ?? $id; }, (array) ( $a['always'] ?? array() ) ) ), __( 'Parts the customer always does then, with commas', 'zorderz' ), __( 'Such as what anybody can reach from the ground.', 'zorderz' ) );

		echo '<h4>' . esc_html__( 'Never charged beside it', 'zorderz' ) . '</h4><p class="description">' . esc_html__( 'A line with one of these words is taken off, because it is in the price. The note tells your team, on the lead in the CRM.', 'zorderz' ) . '</p>';
		self::rows_table( $n . '[leave_out]', array( __( 'Words, with commas', 'zorderz' ), __( 'Note for the team', 'zorderz' ) ), (array) ( $p['leave_out'] ?? array() ), 1, static function ( array $r, string $at ): array {
			return array( self::box( $at . '[words]', self::said( $r['words'] ?? '' ), __( 'Words, with commas', 'zorderz' ) ), self::box( $at . '[note]', $r['note'] ?? '', __( 'Note for the team', 'zorderz' ) ) );
		} );
		if ( $p ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $n ) . '[remove]" value="1"> ' . esc_html__( 'Remove this job when I save', 'zorderz' ) . '</label></p>';
		}
		echo '</details>';
	}
}
