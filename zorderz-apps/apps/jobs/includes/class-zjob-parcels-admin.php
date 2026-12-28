<?php
/**
 * ZJOB_Parcels_Admin — the region's property lots, in Settings → Zorderz Jobs.
 *
 * An administrator names the map layer that holds the lots (ZJOB_Parcels): its address, what its fields are called, and where it
 * has lots. It is checked as it is saved: an https address ending in /query and plain field names, or it is refused; a part that
 * cannot be read is named. A whole layer as JSON is taken too (zjob_lots). The page says how many lots are kept. Nothing is asked
 * of the layer from here.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Parcels_Admin {

	const CAP = 'manage_options';

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
		add_action( 'zjob_settings_after', array( __CLASS__, 'render' ), 20 );
	}

	public static function maybe_save(): void {
		if ( empty( $_POST['zjob_lots_action'] ) ) {
			return;
		}
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zjob_property_lots' );
		if ( 'remove' === sanitize_key( wp_unslash( $_POST['zjob_lots_action'] ) ) ) {
			delete_option( ZJOB_Parcels::OPTION );
			add_settings_error( 'zjob', 'lots_removed', __( 'Property lots switched off.', 'zorderz' ), 'updated' );
			return;
		}
		$left = array();
		$sent = wp_unslash( $_POST['zjob_lots'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce and capability checked above; ZJOB_Parcels::clean() keeps only an https address and plain names.
		$lots = ZJOB_Parcels::clean( is_array( $sent ) ? self::from_boxes( $sent, $left ) : json_decode( (string) $sent, true ) );
		if ( ! $lots ) {
			add_settings_error( 'zjob', 'lots_bad', __( 'That is not a layer of lots: it needs an https address ending in /query, and the names of its lot, number and street fields.', 'zorderz' ) );
			return;
		}
		update_option( ZJOB_Parcels::OPTION, $lots, false );
		if ( is_array( $sent ) && ! $lots['bbox'] && '' !== implode( '', array_map( 'strval', array_filter( (array) ( $sent['bbox'] ?? array() ), 'is_scalar' ) ) ) ) {
			$left[] = __( 'where the layer has lots (four numbers: south below north, west below east)', 'zorderz' );
		}
		if ( $left ) {
			/* translators: %s: what was typed and could not be read */
			add_settings_error( 'zjob', 'lots_left', esc_html( sprintf( __( 'This was left out: %s.', 'zorderz' ), implode( ', ', $left ) ) ) );
		}
		add_settings_error( 'zjob', 'lots_saved', __( 'Property lots saved.', 'zorderz' ), 'updated' );
	}

	/** The fields in the order they are asked for, each with what it is. */
	private static function field_words(): array {
		return array(
			'lot'       => __( 'The lot\'s own number', 'zorderz' ),
			'number'    => __( 'House number', 'zorderz' ),
			'street'    => __( 'Street name', 'zorderz' ),
			'suffix'    => __( 'Kind of street (St, Ave)', 'zorderz' ),
			'direction' => __( 'Direction (N, S)', 'zorderz' ),
			'fraction'  => __( 'Fraction of a house number (1/2)', 'zorderz' ),
			'postcode'  => __( 'Postal code', 'zorderz' ),
			'units'     => __( 'How many homes are on it', 'zorderz' ),
			'order'     => __( 'What the lots are sorted by', 'zorderz' ),
		);
	}

	/**
	 * What the boxes hold, in the shape ZJOB_Parcels::clean() takes.
	 *
	 * @param string[] $left filled with the field names and the lines that cannot be read
	 */
	public static function from_boxes( array $in, array &$left ): array {
		$text  = static function ( $v ): string { return is_scalar( $v ) ? trim( (string) $v ) : ''; };
		$out   = array( 'label' => $text( $in['label'] ?? '' ), 'url' => $text( $in['url'] ?? '' ), 'fields' => array(), 'bbox' => array(), 'street_types' => array() );
		$words = self::field_words();
		foreach ( ZJOB_Parcels::FIELDS as $k => $needed ) {
			$f                   = $text( $in['fields'][ $k ] ?? '' );
			$out['fields'][ $k ] = $f;
			if ( '' !== $f && ! preg_match( ZJOB_Parcels::FIELD_NAME, $f ) ) {
				$left[] = $words[ $k ] . ': "' . sanitize_text_field( $f ) . '"';
			}
		}
		foreach ( array( 'south', 'north', 'west', 'east' ) as $side ) {
			$out['bbox'][] = str_replace( ',', '.', $text( $in['bbox'][ $side ] ?? '' ) );
		}
		foreach ( (array) preg_split( '/\R+/u', $text( $in['street_types'] ?? '' ), -1, PREG_SPLIT_NO_EMPTY ) as $line ) {
			if ( preg_match( '/\A\s*([a-z]{1,12})\.?\s*=\s*([a-z]{1,12})\.?\s*\z/i', $line, $m ) ) {
				$out['street_types'][ strtolower( $m[1] ) ] = strtolower( $m[2] );
			} elseif ( '' !== trim( $line ) ) {
				$left[] = '"' . sanitize_text_field( $line ) . '"';
			}
		}
		return $out;
	}

	/** One row of the form. */
	private static function row( string $id, string $label, string $box, string $about = '' ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>' . $box . ( '' !== $about ? '<p class="description">' . esc_html( $about ) . '</p>' : '' ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $box is made of escaped parts by box()
	}

	private static function box( string $id, string $name, string $value, string $hint = '', string $class = 'regular-text' ): string {
		return '<input type="text" id="' . esc_attr( $id ) . '" class="' . esc_attr( $class ) . '" name="' . esc_attr( 'zjob_lots' . $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $hint ) . '" spellcheck="false" />';
	}

	/** How many lots are kept: [ lots, cells read ]. */
	private static function kept(): array {
		global $wpdb;
		if ( ! ZJOB_Parcels::ready() ) {
			return array( 0, 0 );
		}
		return array(
			(int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Parcels::table() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table.
			(int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Parcels::cells_table() . " WHERE state IN ('ok','ok0')" ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the owning class's table.
		);
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$now  = ZJOB_Parcels::source();
		$own  = get_option( ZJOB_Parcels::OPTION, array() );
		list( $lots, $cells ) = self::kept();
		?>
		<h2 id="zjob-property-lots"><?php esc_html_e( 'Property lots', 'zorderz' ); ?></h2>
		<p style="max-width:740px"><?php esc_html_e( 'Two customers can live side by side, and an address on the map often sits in the road. If your region publishes its property lots as a map layer (an ArcGIS feature layer), name it here and Jobs can tell which house a photo was taken at. Only a box of map coordinates is ever sent to it: never a name or an address. Leave it empty and photos are told apart by time and distance.', 'zorderz' ); ?></p>
		<p>
			<?php
			echo esc_html( $now
				/* translators: 1: property lots, 2: small areas of the map. */
				? sprintf( __( 'On. %1$d lots kept, from %2$d small areas read so far.', 'zorderz' ), $lots, $cells )
				: __( 'Off.', 'zorderz' ) );
			?>
		</p>
		<form method="post" style="max-width:900px">
			<?php wp_nonce_field( 'zjob_property_lots' ); ?>
			<table class="form-table" role="presentation">
			<?php
			self::row( 'zjob-lots-label', __( 'Name', 'zorderz' ), self::box( 'zjob-lots-label', '[label]', (string) ( $now['label'] ?? '' ), __( 'Example County lots', 'zorderz' ) ) );
			self::row( 'zjob-lots-url', __( 'Address of the layer', 'zorderz' ), self::box( 'zjob-lots-url', '[url]', (string) ( $now['url'] ?? '' ), 'https://maps.example.com/lots/FeatureServer/0/query', 'large-text code' ), __( 'It begins with https:// and ends in /query.', 'zorderz' ) );
			$hints = array( 'lot' => 'LOT_ID', 'number' => 'HOUSE_NUM', 'street' => 'STREET', 'suffix' => 'STREET_TYPE', 'postcode' => 'ZIP', 'units' => 'UNITS' );
			$boxes = '';
			foreach ( self::field_words() as $k => $w ) {
				$boxes .= '<p><label style="display:inline-block;min-width:260px">' . esc_html( $w . ( ZJOB_Parcels::FIELDS[ $k ] ? ' (' . __( 'needed', 'zorderz' ) . ')' : '' ) ) . '</label> ' . str_replace( '<input ', '<input aria-label="' . esc_attr( $w ) . '" ', self::box( 'zjob-lots-' . $k, '[fields][' . $k . ']', (string) ( $now['fields'][ $k ] ?? '' ), $hints[ $k ] ?? '', 'regular-text code' ) ) . '</p>';
			}
			self::row( 'zjob-lots-lot', __( 'What the layer calls its fields', 'zorderz' ), $boxes, __( 'The layer\'s own page lists its fields. One it does not have stays empty.', 'zorderz' ) );
			$sides = array( 'south' => __( 'South', 'zorderz' ), 'north' => __( 'North', 'zorderz' ), 'west' => __( 'West', 'zorderz' ), 'east' => __( 'East', 'zorderz' ) );
			$boxes = '';
			foreach ( array_keys( $sides ) as $i => $side ) {
				$boxes .= '<label style="margin-right:12px">' . esc_html( $sides[ $side ] ) . ' ' . self::box( 'zjob-lots-' . $side, '[bbox][' . $side . ']', isset( $now['bbox'][ $i ] ) ? (string) $now['bbox'][ $i ] : '', array( '40.1', '40.9', '-100.9', '-100.1' )[ $i ], 'small-text' ) . '</label>';
			}
			self::row( 'zjob-lots-south', __( 'Where it has lots', 'zorderz' ), $boxes, __( 'In degrees, as on a map. It is not asked about a place outside. Empty: everywhere.', 'zorderz' ) );
			$types = array();
			foreach ( (array) ( $now['street_types'] ?? array() ) as $from => $to ) {
				$types[] = $from . ' = ' . $to;
			}
			self::row( 'zjob-lots-types', __( 'Its own short words for streets', 'zorderz' ), '<textarea id="zjob-lots-types" name="zjob_lots[street_types]" rows="3" class="regular-text code" spellcheck="false" placeholder="avn = ave">' . esc_textarea( implode( "\n", $types ) ) . '</textarea>', __( 'One on a line: the layer\'s word, an equals sign, and the usual one. Only the unusual ones.', 'zorderz' ) );
			?>
			</table>
			<p>
				<button type="submit" name="zjob_lots_action" value="save" class="button button-primary"><?php esc_html_e( 'Save property lots', 'zorderz' ); ?></button>
				<?php if ( $own ) : ?>
				<button type="submit" name="zjob_lots_action" value="remove" class="button"><?php esc_html_e( 'Switch off', 'zorderz' ); ?></button>
				<?php endif; ?>
			</p>
		</form>
		<?php
	}
}
