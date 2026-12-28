<?php
/**
 * ZRP_Mkt_Admin -- Zorderz -> Route Planner: the trailers, the yard signs and what they promote.
 *
 *   What we promote     one line each; the trailers' banners and the yard signs pick from it.
 *   Trailers            Team Roles keeps them (Vehicles): here only each one's colour and banner. Where Team Roles keeps no
 *                       list, this app keeps its own: name, the name on it, length, on or off, and an empty row to add one.
 *   Yard signs          the designs the business owns: name, the name on it, what it promotes, how many, its size and whether that
 *                       was measured, on or off, and an empty row to add one. How long a sign stays.
 *   Names of places     the region's road map gives each side of a street a short code; this is what each is called.
 *   Yard signs on hand  owned, out, missing, free, and Replaced for a missing one.
 *
 * It stands on the settings page's own hooks (zrp_admin_*), so the page needs no edit for it. A page drawn before one of these
 * parts was there leaves that part as it was. Lengths and sizes are typed in the units the Business Profile uses, and the
 * form says which it was drawn in. Everything here needs manage_options and a nonce; Replaced asks for the admin tier too.
 */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRP_Mkt_Admin {

	public static function boot() {
		add_filter( 'zrp_admin_posted', array( __CLASS__, 'posted' ) );
		add_action( 'zrp_admin_post', array( __CLASS__, 'press' ), 10, 0 );
		add_action( 'zrp_admin_form', array( __CLASS__, 'form' ) );
		add_action( 'zrp_admin_after', array( __CLASS__, 'stock' ), 10, 0 );
	}

	/* ------------------------------------------------------------------ Save */

	/** The settings as posted, with this part's in them; the designs and the names of places are options of their own. */
	public static function posted( $s ) {
		$s = is_array( $s ) ? $s : array();
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_save' ) ) {
			return $s;
		}
		if ( isset( $_POST['trailer_signs'] ) ) {
			$s['trailer_signs'] = mb_substr( sanitize_textarea_field( wp_unslash( $_POST['trailer_signs'] ) ), 0, 2000 );
		}
		foreach ( array( 'sign_home_days', 'sign_world_days' ) as $k ) {
			if ( isset( $_POST[ $k ] ) ) {
				$s[ $k ] = (int) $_POST[ $k ];
			}
		}
		$rows = function ( $field ) {
			$v = isset( $_POST[ $field ] ) && is_array( $_POST[ $field ] ) ? map_deep( wp_unslash( $_POST[ $field ] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked at the top of posted()
			return is_array( $v ) ? $v : array();
		};
		$unit = function ( $field ) { return isset( $_POST[ $field ] ) ? sanitize_key( wp_unslash( $_POST[ $field ] ) ) : ''; }; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked at the top of posted()
		if ( '' !== $unit( 'tr_unit' ) ) {
			$s['mkt_trailers'] = self::trailers_from( $rows( 'tr' ), $rows( 'tr_new' ), (array) ( $s['mkt_trailers'] ?? array() ), ZRP_Mkt::team_trailers(), 'm' === $unit( 'tr_unit' ) );
		}
		if ( '' !== $unit( 'sd_unit' ) ) {
			update_option( ZRP_Signs::OPTION, self::designs_from( $rows( 'sd' ), $rows( 'sd_new' ), ZRP_Signs::designs(), 'cm' === $unit( 'sd_unit' ) ) );
		}
		if ( isset( $_POST['zrp_places'] ) ) {
			$text = sanitize_textarea_field( wp_unslash( $_POST['zrp_places'] ) );
			update_option( 'zrp_jurisdictions', self::places_from( $text ) );
			ZRP_Hang_Admin::say_unread( $text, static function ( string $line ): bool { return (bool) self::places_from( $line ); } );
		}
		return $s;
	}

	/**
	 * The trailers to keep: those there were ($was), with what was typed ($in, by key) and one more ($new) when it has a
	 * name. With Team Roles' list ($team) only colour and banner are taken; the rest is kept there. Pure.
	 */
	public static function trailers_from( array $in, array $new, array $was, $team, $metres = false ) {
		$look = function ( array $r, array $old ) {
			$color = trim( (string) ( $r['color'] ?? '' ) );
			return array(
				'color'  => preg_match( '/\A#[0-9a-fA-F]{6}\z/', $color ) ? $color : ( '' === $color ? '' : (string) ( $old['color'] ?? '' ) ),
				'banner' => mb_substr( trim( (string) ( $r['banner'] ?? '' ) ), 0, 120 ),
			);
		};
		$out = array_filter( $was, 'is_array' );
		if ( is_array( $team ) ) {
			foreach ( array_keys( $team ) as $key ) {
				if ( isset( $in[ $key ] ) && is_array( $in[ $key ] ) ) {
					$old         = $out[ $key ] ?? array();
					$out[ $key ] = array_merge( $old, $look( $in[ $key ], $old ) );
				}
			}
			return $out;
		}
		$ft  = function ( $v ) use ( $metres ) { return is_numeric( $v ) ? round( (float) $v / ( $metres ? 0.3048 : 1 ), 1 ) : 0.0; };
		$one = function ( array $r, array $old ) use ( $look, $ft ) {
			$name = mb_substr( trim( (string) ( $r['name'] ?? '' ) ), 0, 40 );
			return array(
				'name'      => '' !== $name ? $name : (string) ( $old['name'] ?? '' ),   // a name is never emptied: logs name their trailer
				'brand'     => mb_substr( trim( (string) ( $r['brand'] ?? '' ) ), 0, 40 ),
				'length_ft' => max( 0.0, min( 80.0, $ft( $r['length'] ?? '' ) ) ),
				'active'    => empty( $r['active'] ) ? 0 : 1,
			) + $look( $r, $old );
		};
		foreach ( array_keys( $out ) as $key ) {
			if ( isset( $in[ $key ] ) && is_array( $in[ $key ] ) ) {
				$out[ $key ] = $one( $in[ $key ], $out[ $key ] );
			}
		}
		$row = $one( array( 'active' => 1 ) + $new, array() );
		if ( '' !== $row['name'] && count( $out ) < 60 ) {
			$out[ self::trailer_key( $row['name'], $out ) ] = $row;
		}
		return $out;
	}

	/** A key for a new trailer, made from its name; it never changes, whatever the name becomes. Pure. */
	public static function trailer_key( $name, array $taken ) {
		$base = trim( preg_replace( '/[^a-z0-9]+/', '_', strtolower( (string) $name ) ), '_' );
		$base = substr( preg_match( '/\A[a-z]/', $base ) ? $base : rtrim( 'trailer_' . $base, '_' ), 0, 36 );
		$key  = $base;
		for ( $i = 2; isset( $taken[ $key ] ); $i++ ) {
			$key = $base . '_' . $i;
		}
		return $key;
	}

	/**
	 * The designs to keep: those there are ($was, from ZRP_Signs::designs()), with what was typed, and one more when it has a
	 * name. A key never changes; a design the page did not show stays as it was. Pure.
	 */
	public static function designs_from( array $in, array $new, array $was, $centimetres = false ) {
		$side = function ( $v ) use ( $centimetres ) { return is_numeric( $v ) ? (float) $v / ( $centimetres ? 2.54 : 1 ) : 0; };
		$row  = function ( array $r, $name ) use ( $side ) {
			return array(
				'name'     => '' !== trim( (string) ( $r['name'] ?? '' ) ) ? $r['name'] : $name,   // never emptied: every sign names its design
				'brand'    => $r['brand'] ?? '',
				'promotes' => $r['promotes'] ?? '',
				'owned'    => trim( (string) ( $r['owned'] ?? '' ) ),
				'w_in'     => $side( $r['w'] ?? '' ),
				'h_in'     => $side( $r['h'] ?? '' ),
				'measured' => ! empty( $r['measured'] ),
				'active'   => ! empty( $r['active'] ),
			);
		};
		$out  = array();
		foreach ( $was as $key => $d ) {
			$out[ $key ] = isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? $row( $in[ $key ], $d['name'] ) : $d;
		}
		$name = trim( (string) ( $new['name'] ?? '' ) );
		if ( '' !== $name && count( $out ) < ZRP_Signs::MAX ) {
			$out[ ZRP_Signs::key_for( $name, $out ) ] = $row( array( 'active' => 1 ) + $new, $name );
		}
		return ZRP_Signs::to_keep( $out );
	}

	/** What a line of the Names of places box holds, in order; only the code and the name are needed. */
	const PLACE_FIELDS = array( 'code', 'name', 'search', 'places', 'code_name', 'hosts' );

	/** The box -> rows, one place a line, as zrp_clean_jurisdictions() keeps them. Pure. */
	public static function places_from( $text ) {
		$rows = array();
		foreach ( array_slice( preg_split( '/\r\n|\r|\n/', (string) $text ), 0, 300 ) as $line ) {
			$c      = array_pad( array_map( 'trim', explode( '|', $line, count( self::PLACE_FIELDS ) ) ), count( self::PLACE_FIELDS ), '' );
			$rows[] = array_combine( self::PLACE_FIELDS, $c );
		}
		return zrp_clean_jurisdictions( $rows );
	}

	/** Rows -> the box; what a place does not say is left off the end of its line. Pure. */
	public static function places_text( array $rows ) {
		$lines = array();
		foreach ( $rows as $code => $j ) {
			$c = array( $code, $j['name'], $j['search'] !== $j['name'] ? $j['search'] : '', implode( ', ', $j['places'] ?? array() ), $j['code_name'] ?? '', implode( ', ', $j['hosts'] ?? array() ) );
			while ( '' === end( $c ) ) {
				array_pop( $c );
			}
			$lines[] = implode( ' | ', $c );
		}
		return implode( "\n", $lines );
	}

	/** Replaced, pressed under Yard signs on hand. */
	public static function press() {
		if ( ! isset( $_POST['zrp_sign_replaced'] ) || ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'zrp_sign_replaced' ) ) {
			return;
		}
		$r = ZRP_Signs::replaced( sanitize_key( wp_unslash( $_POST['zrp_sign_replaced'] ) ), get_current_user_id() );
		if ( is_wp_error( $r ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $r->get_error_message() ) . '</p></div>';
			return;
		}
		/* translators: %d: how many signs of this design are still missing */
		echo '<div class="notice notice-success"><p>' . esc_html( sprintf( __( 'Marked replaced. %d still missing.', 'zorderz' ), (int) $r ) ) . '</p></div>';
	}

	/* ------------------------------------------------------------------ the form */

	/** The choices of What we promote; what is chosen now stays a choice even when it is no longer on the list. Escaped. */
	private static function promotes( $now ) {
		$list = ZRP_Mkt::promote();
		$h    = '<option value="">' . esc_html__( '(nothing)', 'zorderz' ) . '</option>';
		if ( '' !== $now && ! in_array( $now, $list, true ) ) {
			/* translators: %s: what a sign promotes */
			$h .= '<option value="' . esc_attr( $now ) . '" selected>' . esc_html( sprintf( __( '%s (not on What we promote)', 'zorderz' ), $now ) ) . '</option>';
		}
		foreach ( $list as $v ) {
			$h .= '<option value="' . esc_attr( $v ) . '"' . ( $now === $v ? ' selected' : '' ) . '>' . esc_html( $v ) . '</option>';
		}
		return $h;
	}

	/** One input of a table row: name[key][field], or name[field] in the row that adds one. Escaped. */
	private static function input( $name, $field, $value, array $more = array() ) {
		$h = '<input name="' . esc_attr( $name . '[' . $field . ']' ) . '" value="' . esc_attr( (string) $value ) . '"';
		foreach ( $more + array( 'type' => 'text' ) as $k => $v ) {
			$h .= ' ' . $k . '="' . esc_attr( (string) $v ) . '"';
		}
		return $h . '>';
	}

	private static function box( $name, $field, $on, $label ) {
		return '<input type="checkbox" name="' . esc_attr( $name . '[' . $field . ']' ) . '" value="1" aria-label="' . esc_attr( $label ) . '"' . ( $on ? ' checked' : '' ) . '>';
	}

	/** A number typed in the business's own units: '' when it is not known. */
	private static function size( $v, $factor ) { return $v > 0 ? round( $v * $factor, 1 ) : ''; }

	public static function form( $s ) {
		$s = (array) $s;
		?>
		<h2 id="promote"><?php esc_html_e( 'What we promote', 'zorderz' ); ?></h2>
		<p><label for="zrp-promote"><?php esc_html_e( 'One per line. The trailers\' banners and the yard signs pick from this list.', 'zorderz' ); ?></label><br>
		<textarea id="zrp-promote" name="trailer_signs" rows="4" cols="60"><?php echo esc_textarea( (string) ( $s['trailer_signs'] ?? '' ) ); ?></textarea></p>
		<?php
		self::form_trailers();
		self::form_designs( $s );
		self::form_places();
	}

	private static function form_trailers() {
		$team   = null !== ZRP_Mkt::team_trailers();
		$metric = ZRP_Signs::metric();
		$rows   = ZRP_Mkt::trailers();
		$unit   = $metric ? __( 'm', 'zorderz' ) : __( 'ft', 'zorderz' );
		$len    = array( 'type' => 'number', 'step' => '0.1', 'min' => '0', 'max' => $metric ? '24' : '80', 'style' => 'width:8em', 'placeholder' => __( 'not known', 'zorderz' ) );
		$hex    = array( 'maxlength' => '7', 'pattern' => '#[0-9a-fA-F]{6}', 'style' => 'width:7em', 'placeholder' => __( 'none', 'zorderz' ) );
		?>
		<h2 id="trailers"><?php esc_html_e( 'Trailers', 'zorderz' ); ?></h2>
		<input type="hidden" name="tr_unit" value="<?php echo $metric ? 'm' : 'ft'; ?>">
		<?php if ( $team ) : ?>
			<p><strong><?php esc_html_e( 'The trailers are kept in Team Roles', 'zorderz' ); ?></strong> <?php esc_html_e( '(Vehicles: their names and lengths, who each is assigned to and who may take which). Here: each one\'s color and the banner it carries.', 'zorderz' ); ?></p>
		<?php endif; ?>
		<p><?php echo $team ? esc_html__( 'Whoever Team Roles lets take a trailer logs it in two taps: Log the trailer, then the photo.', 'zorderz' ) : esc_html__( 'Anyone who holds the Route Planner logs a trailer in two taps: Log the trailer, then the photo.', 'zorderz' ); ?> <?php esc_html_e( 'Anyone who holds the Route Planner logs yard signs, one photo per sign. A log counts only with its photo; without one it stays in that person\'s list as Incomplete.', 'zorderz' ); ?>
		<?php if ( ! has_filter( 'zdz_photo_as_proof' ) ) : ?><strong><?php esc_html_e( 'The photo check is not on this site yet: no photo can count as proof until it is.', 'zorderz' ); ?></strong><?php endif; ?></p>
		<?php if ( ! $rows && $team ) : ?>
			<p><em><?php esc_html_e( 'Team Roles has no trailer yet. Add one there and it can be logged here.', 'zorderz' ); ?></em></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:1000px"><thead><tr><th><?php esc_html_e( 'Trailer', 'zorderz' ); ?></th><th><?php esc_html_e( 'Name', 'zorderz' ); ?></th><th><?php esc_html_e( 'Name on it', 'zorderz' ); ?></th><th><?php esc_html_e( 'Length with tongue', 'zorderz' ); ?></th><th><?php esc_html_e( 'Color', 'zorderz' ); ?></th><th><?php esc_html_e( 'Its banner', 'zorderz' ); ?></th><th><?php esc_html_e( 'On', 'zorderz' ); ?></th></tr></thead><tbody>
			<?php foreach ( $rows as $key => $t ) : $n = 'tr[' . $key . ']'; $shown = self::size( $t['length_ft'], $metric ? 0.3048 : 1 ); ?>
				<tr>
					<td><code><?php echo esc_html( $key ); ?></code></td>
					<?php if ( $team ) : ?>
						<td><?php echo esc_html( $t['name'] ); ?></td>
						<td><?php echo esc_html( $t['brand'] ); ?></td>
						<td><?php echo '' === $shown ? esc_html__( 'not known', 'zorderz' ) : esc_html( $shown . ' ' . $unit ); ?></td>
					<?php else : ?>
						<td><?php echo self::input( $n, 'name', $t['name'], array( 'maxlength' => '40', 'style' => 'width:12em' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
						<td><?php echo self::input( $n, 'brand', $t['brand'], array( 'maxlength' => '40', 'style' => 'width:9em' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
						<td style="white-space:nowrap"><?php echo self::input( $n, 'length', $shown, $len ) . ' ' . esc_html( $unit ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<?php endif; ?>
					<td><?php echo self::input( $n, 'color', $t['color'], $hex ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<td><select name="<?php echo esc_attr( $n . '[banner]' ); ?>"><?php echo self::promotes( $t['banner'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in promotes() ?></select></td>
					<td><?php echo $team ? ( $t['active'] ? esc_html__( 'on', 'zorderz' ) : esc_html__( 'off', 'zorderz' ) ) : self::box( $n, 'active', $t['active'], __( 'On', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box() ?></td>
				</tr>
			<?php endforeach; ?>
			<?php if ( ! $team ) : ?>
				<tr>
					<td><em><?php esc_html_e( 'add one', 'zorderz' ); ?></em></td>
					<td><?php echo self::input( 'tr_new', 'name', '', array( 'maxlength' => '40', 'style' => 'width:12em', 'placeholder' => __( 'a new trailer\'s name', 'zorderz' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<td><?php echo self::input( 'tr_new', 'brand', '', array( 'maxlength' => '40', 'style' => 'width:9em' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<td style="white-space:nowrap"><?php echo self::input( 'tr_new', 'length', '', $len ) . ' ' . esc_html( $unit ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<td><?php echo self::input( 'tr_new', 'color', '', $hex ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
					<td><select name="tr_new[banner]"><?php echo self::promotes( '' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in promotes() ?></select></td>
					<td><?php esc_html_e( 'on', 'zorderz' ); ?></td>
				</tr>
			<?php endif; ?>
			</tbody></table>
		<?php endif; ?>
		<?php
	}

	private static function form_designs( array $s ) {
		$metric = ZRP_Signs::metric();
		$f      = $metric ? 2.54 : 1;
		$unit   = $metric ? __( 'cm', 'zorderz' ) : __( 'in', 'zorderz' );
		$side   = array( 'type' => 'number', 'step' => '0.1', 'min' => '0', 'max' => $metric ? '304.8' : '120', 'style' => 'width:5.5em' );
		$owned  = array( 'type' => 'number', 'min' => '0', 'max' => '999', 'style' => 'width:7em', 'placeholder' => __( 'no limit', 'zorderz' ) );
		$rows   = ZRP_Signs::designs();
		?>
		<h2 id="yard-signs"><?php esc_html_e( 'Yard signs', 'zorderz' ); ?></h2>
		<input type="hidden" name="sd_unit" value="<?php echo $metric ? 'cm' : 'in'; ?>">
		<p><?php esc_html_e( 'The yard signs we own, one row per design. How many we own is counted against the signs out and the ones missing (Not there at pick-up, until marked replaced below); blank means no limit and no count. Tick Measured once one sign of the design has been measured.', 'zorderz' ); ?></p>
		<table class="widefat striped" style="max-width:1100px"><thead><tr><th><?php esc_html_e( 'Design', 'zorderz' ); ?></th><th><?php esc_html_e( 'Name', 'zorderz' ); ?></th><th><?php esc_html_e( 'Name on it', 'zorderz' ); ?></th><th><?php esc_html_e( 'Promotes', 'zorderz' ); ?></th><th><?php esc_html_e( 'We own', 'zorderz' ); ?></th><th><?php esc_html_e( 'Width × height', 'zorderz' ); ?></th><th><?php esc_html_e( 'Measured', 'zorderz' ); ?></th><th><?php esc_html_e( 'On', 'zorderz' ); ?></th></tr></thead><tbody>
		<?php
		$blank = array( 'name' => '', 'brand' => '', 'promotes' => '', 'owned' => null, 'w_in' => 0.0, 'h_in' => 0.0, 'measured' => false, 'active' => true );
		foreach ( $rows + ( count( $rows ) < ZRP_Signs::MAX ? array( '' => $blank ) : array() ) as $key => $d ) :
			$add = '' === $key;
			$n   = $add ? 'sd_new' : 'sd[' . $key . ']';
			?>
			<tr>
				<td><?php echo $add ? '<em>' . esc_html__( 'add one', 'zorderz' ) . '</em>' : '<code>' . esc_html( $key ) . '</code>'; ?></td>
				<td><?php echo self::input( $n, 'name', $d['name'], array( 'maxlength' => '60', 'style' => 'width:14em' ) + ( $add ? array( 'placeholder' => __( 'a new design\'s name', 'zorderz' ) ) : array() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
				<td><?php echo self::input( $n, 'brand', $d['brand'], array( 'maxlength' => '40', 'style' => 'width:9em' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
				<td><select name="<?php echo esc_attr( $n . '[promotes]' ); ?>"><?php echo self::promotes( $d['promotes'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in promotes() ?></select></td>
				<td><?php echo self::input( $n, 'owned', $d['owned'], $owned ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
				<td style="white-space:nowrap"><?php echo self::input( $n, 'w', self::size( $d['w_in'], $f ), $side ) . ' × ' . self::input( $n, 'h', self::size( $d['h_in'], $f ), $side ) . ' ' . esc_html( $unit ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in input() ?></td>
				<td><?php echo self::box( $n, 'measured', $d['measured'], __( 'Measured', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box() ?></td>
				<td><?php echo $add ? esc_html__( 'on', 'zorderz' ) : self::box( $n, 'active', $d['active'], __( 'On', 'zorderz' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in box() ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<p><label><?php esc_html_e( 'A yard sign at a customer\'s home is picked up after', 'zorderz' ); ?> <input type="number" name="sign_home_days" min="1" max="120" value="<?php echo (int) ( $s['sign_home_days'] ?? 14 ); ?>" style="width:5em"> <?php esc_html_e( 'days', 'zorderz' ); ?></label>; <label><?php esc_html_e( 'one anywhere else after', 'zorderz' ); ?> <input type="number" name="sign_world_days" min="1" max="180" value="<?php echo (int) ( $s['sign_world_days'] ?? 28 ); ?>" style="width:5em"> <?php esc_html_e( 'days', 'zorderz' ); ?></label>. <?php esc_html_e( 'Starting values; set your own. The pick-up then comes up among that person\'s next steps.', 'zorderz' ); ?></p>
		<?php
	}

	private static function form_places() {
		$known = zrp_trailer_jurisdictions();
		$new   = array_diff( self::codes_met(), array_keys( $known ) );
		?>
		<h2 id="places"><?php esc_html_e( 'Names of places', 'zorderz' ); ?></h2>
		<p><label for="zrp-places"><?php esc_html_e( 'The region\'s road map gives each side of a street a short code for its town. One per line:', 'zorderz' ); ?> <code><?php esc_html_e( 'CODE | Name | Name written out in full | neighborhoods in it | what its rules are called | web sites that publish them', 'zorderz' ); ?></code>. <?php esc_html_e( 'Only the code and the name are needed. The rest helps whoever looks up a place\'s rules.', 'zorderz' ); ?></label><br>
		<textarea id="zrp-places" name="zrp_places" rows="5" cols="100" placeholder="EX | Exampleton | Town of Exampleton, Example State | Old Town, Mill Hill"><?php echo esc_textarea( self::places_text( $known ) ); ?></textarea>
		<?php if ( $new ) : ?><br><?php
			/* translators: %s: a list of codes */
			echo esc_html( sprintf( __( 'Met on a log and not named yet: %s', 'zorderz' ), implode( ', ', $new ) ) );
		endif; ?></p>
		<?php
	}

	/** The codes the logs have met, at most 60. */
	private static function codes_met() {
		global $wpdb;
		$rows = $wpdb->get_col( 'SELECT DISTINCT jur FROM ' . ZRP_Mkt::t_place() . " WHERE jur <> '' UNION SELECT DISTINCT jur FROM " . ZRP_Mkt::t_sign() . " WHERE jur <> '' LIMIT 60" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from ZRP_Mkt ($wpdb->prefix plus a constant); no values
		return is_array( $rows ) ? array_values( array_filter( array_map( 'strval', $rows ), 'strlen' ) ) : array();
	}

	/** The signs on hand per design, below the form (each Replaced is a form of its own). */
	public static function stock() {
		$rows = ZRP_Signs::designs();
		if ( ! $rows ) {
			return;
		}
		$stock = ZRP_Signs::stock();
		?>
		<h2 id="yard-signs-on-hand"><?php esc_html_e( 'Yard signs on hand', 'zorderz' ); ?></h2>
		<table class="widefat striped" style="max-width:900px"><thead><tr><th><?php esc_html_e( 'Design', 'zorderz' ); ?></th><th><?php esc_html_e( 'We own', 'zorderz' ); ?></th><th><?php esc_html_e( 'Out', 'zorderz' ); ?></th><th><?php esc_html_e( 'Missing', 'zorderz' ); ?></th><th><?php esc_html_e( 'Free', 'zorderz' ); ?></th><th></th></tr></thead><tbody>
		<?php foreach ( $rows as $key => $d ) : $x = $stock[ $key ]; ?>
			<tr>
				<td><strong><?php echo esc_html( $d['name'] ); ?></strong><?php echo $d['active'] ? '' : ' <small>' . esc_html__( '(off)', 'zorderz' ) . '</small>'; ?><br><small><?php echo esc_html( ZRP_Signs::size_words( $d ) ); ?></small></td>
				<td><?php echo null === $x['owned'] ? esc_html__( 'no limit', 'zorderz' ) : (int) $x['owned']; ?></td>
				<td><?php echo (int) $x['out']; ?><?php
				if ( $x['no_design'] ) {
					/* translators: %d: how many signs were logged without a design */
					echo '<br><small>' . esc_html( sprintf( __( '%d of them logged without a design', 'zorderz' ), (int) $x['no_design'] ) ) . '</small>';
				}
				?></td>
				<td><?php echo (int) $x['missing']; ?></td>
				<td><?php echo null === $x['free'] ? esc_html__( 'no limit', 'zorderz' ) : (int) $x['free']; ?><?php echo $x['over'] ? '<br><strong>' . esc_html__( 'More out than we own: check the count.', 'zorderz' ) . '</strong>' : ''; ?></td>
				<td><?php if ( $x['missing'] ) : ?><form method="post"><?php wp_nonce_field( 'zrp_sign_replaced' ); ?><button class="button" name="zrp_sign_replaced" value="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Replaced one', 'zorderz' ); ?></button></form><?php endif; ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}
}
