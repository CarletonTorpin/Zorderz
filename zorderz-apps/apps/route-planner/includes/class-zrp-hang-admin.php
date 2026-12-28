<?php
/**
 * ZRP_Hang_Admin -- Zorderz -> Route Planner, "Door-hanger routes": what the business hangs door hangers for, and what makes a
 * neighborhood worth walking for it. The same settings from an Identity Pack:
 *
 *   catalog.yml  prospecting.products   by key: { label, words: [ what people say ], charts: Charts' own key for the line }
 *   rules.yml    prospecting.weights    { default: { owners: 0.8, ... }, <Charts' key>: { ... } }, each figure 0 to 1
 *                prospecting.wishes     the wishes the plan's form offers beside the ones that hold anywhere: a list of keys
 *                prospecting.wish_words what people here call them: { open_land: [ the marsh ], lot_size: [ ... ] }
 *                prospecting.wish_labels the name of one on the page: { hazard_zone: "Flood zone" }
 *
 * Core has none of them: the ranking is then Charts' own, and the form offers what works everywhere. The form stands on the
 * settings page's own hooks; saving needs manage_options and its nonce. A page drawn before this part was there changes nothing.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Hang_Admin {

	public static function boot() {
		add_filter( 'zrp_admin_posted', array( __CLASS__, 'posted' ) );
		add_action( 'zrp_admin_form', array( __CLASS__, 'form' ) );
		add_filter( 'zrp_pack_entries', array( __CLASS__, 'pack_entries' ) );
	}

	/* ------------------------------------------------------------------ Save */

	/** The settings as posted, unchanged: this part keeps options of its own. */
	public static function posted( $s ) {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_save' ) || empty( $_POST['zrp_hang_form'] ) ) {
			return $s;
		}
		$lines    = isset( $_POST['hang_products'] ) ? sanitize_textarea_field( wp_unslash( $_POST['hang_products'] ) ) : '';
		$products = self::products_from( mb_substr( $lines, 0, 8000 ), zrp_hang_product_words() );
		update_option( 'zrp_hang_products', $products );
		$typed = isset( $_POST['hang_weight'] ) && is_array( $_POST['hang_weight'] ) ? map_deep( wp_unslash( $_POST['hang_weight'] ), 'sanitize_text_field' ) : array();
		update_option( 'zrp_hang_weights', self::weights_from( $typed, array_filter( array_column( $products, 'charts' ) ) ) );
		update_option( 'zrp_hang_wishes', zrp_clean_hang_wishes( isset( $_POST['hang_wish'] ) && is_array( $_POST['hang_wish'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['hang_wish'] ) ) : array() ) );
		if ( isset( $_POST['hang_wish_words'] ) ) {
			$text = mb_substr( sanitize_textarea_field( wp_unslash( $_POST['hang_wish_words'] ) ), 0, 8000 );
			update_option( 'zrp_hang_wish_words', self::wish_words_from( $text ) );
			self::say_unread( $text, static function ( string $line ): bool { return (bool) self::wish_words_from( $line ); } );
		}
		if ( isset( $_POST['hang_wish_labels'] ) ) {
			$text = mb_substr( sanitize_textarea_field( wp_unslash( $_POST['hang_wish_labels'] ) ), 0, 4000 );
			update_option( 'zrp_hang_wish_labels', zrp_clean_hang_wish_labels( self::by_key( $text ) ) );
			self::say_unread( $text, static function ( string $line ): bool { return (bool) zrp_clean_hang_wish_labels( self::by_key( $line ) ); } );
		}
		return $s;
	}

	/** The lines of a box of which $keeps says "nothing": the page names them after "Saved." (settings_errors( 'zrp_lines' )). */
	public static function say_unread( string $text, callable $keeps ): void {
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			if ( '' !== trim( (string) $line ) && ! $keeps( (string) $line ) ) {
				/* translators: %s: the line as it was typed */
				add_settings_error( 'zrp_lines', 'zrp_line_' . substr( md5( $line ), 0, 8 ), esc_html( sprintf( __( 'This line could not be read and was left out: "%s". How to write it stands beside its box.', 'zorderz' ), trim( $line ) ) ) );
			}
		}
	}

	/** "key: phrase, phrase", one key a line, as phrases by key. Pure. */
	public static function wish_words_from( $text ) {
		return zrp_clean_hang_wish_words( self::by_key( $text ) );
	}

	/** "key: what follows", one a line, by key. Pure. */
	public static function by_key( $text ) {
		$rows = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$p = explode( ':', $line, 2 );
			if ( 2 === count( $p ) ) {
				$rows[ trim( $p[0] ) ] = $p[1];
			}
		}
		return $rows;
	}

	/**
	 * "Name | word, word | Charts' key", one a line, as product rows by key; the name itself is always one of the words. A name
	 * among $was keeps its key: the survey's tags point to product lines by it. Pure.
	 */
	public static function products_from( $text, array $was = array() ) {
		$keys = array();
		foreach ( $was as $slug => $row ) {
			$keys[ mb_strtolower( (string) $row['label'] ) ] = (string) $slug;
		}
		$rows = array();
		foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $line ) {
			$p     = array_map( 'trim', explode( '|', $line ) );
			$label = (string) ( $p[0] ?? '' );
			$slug  = $keys[ mb_strtolower( $label ) ] ?? trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( ZRP_Words::fold( $label ) ) ), '_' );
			if ( '' !== $slug ) {
				$rows[ substr( $slug, 0, 40 ) ] = array( 'label' => $label, 'words' => array_merge( array( $label ), explode( ',', (string) ( $p[1] ?? '' ) ) ), 'charts' => (string) ( $p[2] ?? '' ) );
			}
		}
		return zrp_clean_hang_products( $rows );
	}

	/** Percentages typed per figure, as weights from 0 to 1. A blank says nothing. Only for a line that is still there. Pure. */
	public static function weights_from( array $typed, array $lines ) {
		$rows = array();
		foreach ( $typed as $line => $row ) {
			if ( 'default' !== $line && ! in_array( $line, $lines, true ) ) {
				continue;
			}
			foreach ( is_array( $row ) ? $row : array() as $k => $v ) {
				if ( is_scalar( $v ) && preg_match( '/\A\d{1,3}\z/', trim( (string) $v ) ) ) {
					$rows[ $line ][ $k ] = min( 100, (int) $v ) / 100;
				}
			}
		}
		return zrp_clean_hang_weights( $rows );
	}

	/* ------------------------------------------------------------------ the form */

	public static function form( $s = array() ) {
		$products = zrp_clean_hang_products( get_option( 'zrp_hang_products', array() ) );
		$weights  = zrp_clean_hang_weights( get_option( 'zrp_hang_weights', array() ) );
		$offered  = zrp_clean_hang_wishes( get_option( 'zrp_hang_wishes', array() ) );
		$lines    = array();
		$said     = array();
		foreach ( zrp_clean_hang_wish_words( get_option( 'zrp_hang_wish_words', array() ) ) as $k => $words ) {
			$said[] = $k . ': ' . implode( ', ', $words );
		}
		$called = array();
		foreach ( zrp_clean_hang_wish_labels( get_option( 'zrp_hang_wish_labels', array() ) ) as $k => $name ) {
			$called[] = $k . ': ' . $name;
		}
		$cols     = array( 'default' => __( 'Any route', 'zorderz' ) );
		foreach ( $products as $p ) {
			$own     = array_diff( $p['words'], array( mb_strtolower( $p['label'] ) ) );
			$lines[] = $p['label'] . ' | ' . implode( ', ', $own ) . ( '' !== $p['charts'] ? ' | ' . $p['charts'] : '' );
			if ( '' !== $p['charts'] ) {
				$cols[ $p['charts'] ] = $p['label'];
			}
		}
		?>
		<h2 id="hang"><?php esc_html_e( 'Door-hanger routes', 'zorderz' ); ?></h2>
		<input type="hidden" name="zrp_hang_form" value="1">
		<p><label for="zrp-hang-products"><?php esc_html_e( 'What you hang door hangers for, one per line, so "three routes for storm lamps" is understood:', 'zorderz' ); ?> <code><?php esc_html_e( 'Name | other words people say | Charts\' key for it', 'zorderz' ); ?></code>. <?php esc_html_e( 'The key is the one your Charts pack uses for the product line; without it, routes are ranked the usual way.', 'zorderz' ); ?></label><br>
		<textarea id="zrp-hang-products" name="hang_products" rows="4" cols="80" placeholder="Storm lamps | storm lights, winter lamps | storm"><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea></p>
		<p><?php esc_html_e( 'What makes a neighborhood worth walking, from 0 (left out) to 100 (counts most). Leave the first column blank to use the mix Charts starts from. A product\'s column changes only what you fill in. What somebody asks for in words ("big lots") counts most for that plan.', 'zorderz' ); ?></p>
		<table class="widefat striped" style="max-width:900px"><thead><tr><th><?php esc_html_e( 'Rank by', 'zorderz' ); ?></th><?php foreach ( $cols as $label ) : ?><th><?php echo esc_html( $label ); ?></th><?php endforeach; ?></tr></thead><tbody>
		<?php foreach ( ZRP_Hang_Rank::labels() as $k => $label ) : ?>
			<tr><td><?php echo esc_html( ucfirst( $label ) ); ?></td>
			<?php foreach ( $cols as $line => $name ) : ?>
				<td><input type="number" min="0" max="100" step="5" style="width:6em" name="<?php echo esc_attr( "hang_weight[{$line}][{$k}]" ); ?>" value="<?php echo isset( $weights[ $line ][ $k ] ) ? esc_attr( (string) round( 100 * $weights[ $line ][ $k ] ) ) : ''; ?>" aria-label="<?php echo esc_attr( $label . ', ' . $name ); ?>"></td>
			<?php endforeach; ?></tr>
		<?php endforeach; ?>
		</tbody></table>
		<p><?php esc_html_e( 'Some of these need figures that Charts only has for some regions. Offer them on the plan\'s form too:', 'zorderz' ); ?>
		<?php foreach ( array_diff( ZRP_Hang_Rank::SHOW, ZRP_Hang_Rank::OFFERED ) as $k ) : ?>
			<label style="display:inline-block;margin:2px 1em 2px 0"><input type="checkbox" name="hang_wish[]" value="<?php echo esc_attr( $k ); ?>" <?php checked( in_array( $k, $offered, true ) ); ?>> <?php echo esc_html( ZRP_Hang_Rank::wishes()[ $k ][0] ); ?></label>
		<?php endforeach; ?></p>
		<p><label for="zrp-hang-wish-words"><?php esc_html_e( 'What people here call these things, one per line, so what is typed or said for a route is understood:', 'zorderz' ); ?> <code><?php esc_html_e( 'key: words, words', 'zorderz' ); ?></code></label><br>
		<textarea id="zrp-hang-wish-words" name="hang_wish_words" rows="3" cols="80" placeholder="open_land: the marsh, the common"><?php echo esc_textarea( implode( "\n", $said ) ); ?></textarea><br>
		<small><?php /* translators: %s: the keys there are */ echo esc_html( sprintf( __( 'The keys: %s.', 'zorderz' ), implode( ', ', ZRP_Hang_Rank::WORDED ) ) ); ?></small></p>
		<p><label for="zrp-hang-wish-labels"><?php esc_html_e( 'A name of your own for one of them on the page, one per line:', 'zorderz' ); ?> <code><?php esc_html_e( 'key: name', 'zorderz' ); ?></code></label><br>
		<textarea id="zrp-hang-wish-labels" name="hang_wish_labels" rows="2" cols="80" placeholder="hazard_zone: Flood zone"><?php echo esc_textarea( implode( "\n", $called ) ); ?></textarea></p>
		<?php
	}

	/* ------------------------------------------------------------------ an Identity Pack */

	public static function pack_entries( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( array(
			array( 'catalog', 'prospecting.products', __( 'What door hangers are for', 'zorderz' ), 'plan_products' ),
			array( 'rules', 'prospecting.weights', __( 'What makes a neighborhood worth walking', 'zorderz' ), 'plan_weights' ),
			array( 'rules', 'prospecting.wishes', __( 'What the plan\'s form offers to count most', 'zorderz' ), 'plan_wishes' ),
			array( 'rules', 'prospecting.wish_words', __( 'What people here call what counts', 'zorderz' ), 'plan_wish_words' ),
			array( 'rules', 'prospecting.wish_labels', __( 'What the page calls what counts', 'zorderz' ), 'plan_wish_labels' ),
		) as $r ) {
			$rows[] = array( 'file' => $r[0], 'path' => $r[1], 'label' => $r[2], 'plan' => array( __CLASS__, $r[3] ) );
		}
		return $rows;
	}

	private static function refuse( array &$plan, $path, $why ) {
		$plan['refused'][] = array( 'path' => $path, 'why' => $why );
	}

	public static function plan_products( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'prospecting.products';
		$out  = array();
		foreach ( is_array( $value ) ? $value : array() as $k => $r ) {
			$r   = is_array( $r ) ? $r : array();
			$one = is_string( $k ) ? zrp_clean_hang_products( array( $k => array_merge( $r, array( 'words' => array_merge( array( $r['label'] ?? '' ), ZDZ_Identity_Pack::as_list( $r['words'] ?? array() ) ) ) ) ) ) : array();
			if ( ! $one || key( $one ) !== $k ) {
				self::refuse( $plan, "$path.$k", __( 'A product needs a key of small letters, digits and _, and a label.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, "$path.$k", $r, array( 'label', 'words', 'charts' ) );
			if ( '' !== trim( (string) ( is_scalar( $r['charts'] ?? '' ) ? ( $r['charts'] ?? '' ) : '?' ) ) && '' === $one[ $k ]['charts'] ) {
				self::refuse( $plan, "$path.$k.charts", __( 'The key of a product line in Charts: small letters, digits and _, starting with a letter.', 'zorderz' ) );
			}
			$out += $one;
		}
		if ( ! is_array( $value ) || ( $value && ! $out && ! $plan['refused'] ) ) {
			self::refuse( $plan, $path, __( 'Write each product under its own key.', 'zorderz' ) );
		} elseif ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_hang_products', zrp_clean_hang_products( $out ) );
		}
		return $plan;
	}

	public static function plan_weights( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'prospecting.weights';
		if ( ! is_array( $value ) ) {
			self::refuse( $plan, $path, __( 'Write "default", or a product line\'s key in Charts, with its figures under it.', 'zorderz' ) );
			return $plan;
		}
		$out = zrp_clean_hang_weights( $value );
		foreach ( $value as $line => $row ) {
			if ( ! is_array( $row ) ) {
				self::refuse( $plan, "$path.$line", __( 'Write its figures under it, each from 0 to 1.', 'zorderz' ) );
				continue;
			}
			ZDZ_Identity_Pack::refuse_extra( $plan, "$path.$line", $row, ZRP_Hang_Rank::FIGURES );
			foreach ( array_intersect_key( $row, array_flip( ZRP_Hang_Rank::FIGURES ) ) as $k => $v ) {
				if ( ! isset( $out[ strtolower( (string) $line ) ][ $k ] ) || $v < 0 || $v > 1 ) {
					unset( $out[ strtolower( (string) $line ) ][ $k ] );
					self::refuse( $plan, "$path.$line.$k", __( 'A number from 0 (left out) to 1 (counts most).', 'zorderz' ) );
				}
			}
		}
		$out = array_filter( $out );
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_hang_weights', $out );
		}
		return $plan;
	}

	public static function plan_wishes( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'prospecting.wishes';
		$out  = array();
		foreach ( ZDZ_Identity_Pack::as_list( $value ) as $k ) {
			$one = zrp_clean_hang_wishes( array( $k ) );
			if ( $one ) {
				$out[] = $one[0];
			} else {
				/* translators: %s: the keys there are */
				self::refuse( $plan, $path . '.' . ( is_scalar( $k ) ? $k : '?' ), sprintf( __( 'Not one of: %s.', 'zorderz' ), implode( ', ', array_keys( ZRP_Hang_Rank::wishes() ) ) ) );
			}
		}
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_hang_wishes', array_values( array_unique( $out ) ) );
		}
		return $plan;
	}

	public static function plan_wish_words( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'prospecting.wish_words';
		$out  = array();
		foreach ( is_array( $value ) ? $value : array() as $k => $list ) {
			$one = is_string( $k ) ? zrp_clean_hang_wish_words( array( $k => ZDZ_Identity_Pack::as_list( $list ) ) ) : array();
			if ( $one ) {
				$out += $one;
			} else {
				/* translators: %s: the keys there are */
				self::refuse( $plan, "$path.$k", sprintf( __( 'Words of 3 to 40 letters under one of: %s.', 'zorderz' ), implode( ', ', ZRP_Hang_Rank::WORDED ) ) );
			}
		}
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_hang_wish_words', $out );
		}
		return $plan;
	}

	public static function plan_wish_labels( $value ) {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'prospecting.wish_labels';
		$out  = zrp_clean_hang_wish_labels( $value );
		foreach ( is_array( $value ) ? $value : array() as $k => $label ) {
			if ( ! isset( $out[ $k ] ) ) {
				/* translators: %s: the keys there are */
				self::refuse( $plan, "$path.$k", sprintf( __( 'A name of at most 40 letters under one of: %s.', 'zorderz' ), implode( ', ', ZRP_Hang_Rank::WORDED ) ) );
			}
		}
		if ( $out ) {
			ZDZ_Identity_Pack::plan_option( $plan, $path, 'zrp_hang_wish_labels', $out );
		}
		return $plan;
	}
}
