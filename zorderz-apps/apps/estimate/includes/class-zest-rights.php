<?php
/**
 * ZEST_Rights - what each role, and each person, may see and change on an estimate, and who may make one.
 *
 *   view_pricing    sees prices and totals
 *   edit_pricing    changes prices (never without seeing them)
 *   edit_quantity   changes quantities
 *   edit_wording    changes the words, the reference and the notes
 *
 * for_person() works them out: everything, then what the person's roles say (option zest_field_rights, a table under Zorderz ->
 * Settings), then what their own user page says (user meta zest_field_rights), then Safe Mode. The owner and administrators
 * have every right, whatever the tables say. With nothing set, everybody has every right on their own estimates.
 *
 * SAFE MODE (option zest_blind_pricing) hides prices from everybody but the owner and administrators, and a person whose own
 * page says they see them. Such a person can still have an estimate read and make it: the prices stay on the server
 * (hide_prices(), with_prices()) and the lines on their screen carry none.
 *
 * MAY MAKE ESTIMATES (user meta zest_can_create_estimate): "0" is no; anything else, also nothing, is yes.
 *
 * THE OFFICE SEES EVERYBODY'S OPEN ESTIMATES (option zest_office_sees_open, off until it is switched on): an operator who may
 * see other people's data (the platform's data permission) has everybody's estimates on the Open list. Opening one still
 * goes by whose it is.
 *
 * THE SHARED DEVICE (option zest_shared_device_lookup, off until it is ticked): may its ask bar say which estimates and
 * invoices a customer has (its chat never does): the numbers, the dates and where each stands, never an amount (ZEST_ZANA_Bridge::lookup_for_chat()).
 *
 * Identity Pack, rules.yml: estimates.field_rights { role: { right: true | false } }, estimates.blind_pricing,
 * estimates.office_sees_open, estimates.shared_device_lookup.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZEST_Rights {

	const ROLES_OPT  = 'zest_field_rights';
	const BLIND_OPT  = 'zest_blind_pricing';
	const OFFICE_OPT = 'zest_office_sees_open';
	const SHARED_OPT = 'zest_shared_device_lookup';
	const META       = 'zest_field_rights';
	const CREATE     = 'zest_can_create_estimate';

	const RIGHTS = array( 'view_pricing', 'edit_pricing', 'edit_quantity', 'edit_wording' );

	/** Roles that always have every right. */
	const OFFICE = array( 'administrator', 'zdz_owner', 'zdz_admin' );

	const HOLD   = 'zest_prices_';   // transient: the prices of lines shown to somebody who does not see them
	const HOLD_S = 604800;            // as long as what was read waits (ZEST_Readings::KEEP_DAYS)

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'rows' ), 12 );   // under the app's own rows
		add_filter( 'zest_parse_result', array( __CLASS__, 'hide_prices' ), 90 );
	}

	/* ------------------------------------------------------------------ whose rights */

	private static function roles( int $uid ): array {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (array) $u->roles : array();
	}

	private static function full( int $uid ): bool {
		return user_can( $uid, 'manage_options' ) || (bool) array_intersect( self::OFFICE, self::roles( $uid ) );
	}

	public static function safe_mode(): bool {
		return (bool) get_option( self::BLIND_OPT, false );
	}

	/** @return array<string,bool> each of RIGHTS */
	public static function for_person( int $uid ): array {
		$out = array_fill_keys( self::RIGHTS, true );
		if ( self::full( $uid ) ) {
			return $out;
		}
		$table = self::table();
		foreach ( self::roles( $uid ) as $role ) {
			$out = array_merge( $out, $table[ $role ] ?? array() );
		}
		$own = self::own( $uid );
		$out = array_merge( $out, $own );
		if ( self::safe_mode() && true !== ( $own['view_pricing'] ?? null ) ) {
			$out['view_pricing'] = false;
		}
		$out['edit_pricing'] = $out['edit_pricing'] && $out['view_pricing'];
		return $out;
	}

	/** role => right => bool, only what somebody set. */
	public static function table(): array {
		return self::clean_table( get_option( self::ROLES_OPT, array() ) );
	}

	/** What a person's own page says: right => bool, only what is set there. */
	public static function own( int $uid ): array {
		$v   = $uid > 0 ? get_user_meta( $uid, self::META, true ) : array();
		$out = array();
		foreach ( is_array( $v ) ? array_intersect_key( $v, array_flip( self::RIGHTS ) ) : array() as $k => $a ) {
			if ( in_array( $a, array( 'yes', 'no' ), true ) ) {
				$out[ $k ] = 'yes' === $a;
			}
		}
		return $out;
	}

	private static function clean_table( $v ): array {
		$out = array();
		foreach ( is_array( $v ) ? $v : array() as $role => $row ) {
			if ( ! is_string( $role ) || 1 !== preg_match( '/^[a-z0-9_]{1,40}\z/', $role ) || ! is_array( $row ) || in_array( $role, self::OFFICE, true ) ) {
				continue;
			}
			foreach ( array_intersect_key( $row, array_flip( self::RIGHTS ) ) as $k => $a ) {
				$out[ $role ][ $k ] = (bool) $a;
			}
		}
		return $out;
	}

	public static function may_make( int $uid ): bool {
		$can = $uid > 0 ? get_user_meta( $uid, self::CREATE, true ) : '0';
		return '' === $can || '1' === (string) $can || true === $can;
	}

	/** Does this operator see everybody's open estimates (the switch, the seat, and the platform's data permission)? */
	public static function sees_all_open( int $uid ): bool {
		if ( 'on' !== get_option( self::OFFICE_OPT, 'off' ) || ! in_array( 'zdz_operator', self::roles( $uid ), true ) || ZEST_Access::is_kiosk( $uid ) ) {
			return false;
		}
		return class_exists( 'ZDZ_Data_Permissions' ) && method_exists( 'ZDZ_Data_Permissions', 'can' ) && ZDZ_Data_Permissions::can( $uid, 'view_others_data' );
	}

	/** May this person change everything there is on a line? */
	public static function all( int $uid ): bool {
		$p = ZEST_Access::field_permissions( $uid );
		return ! empty( $p['edit_pricing'] ) && ! empty( $p['edit_quantity'] ) && ! empty( $p['edit_wording'] );
	}

	/** Why this person may not change these lines to those; '' when they may. Each kind of change needs its own right, and a line put on or taken off needs both figures. */
	public static function refuses( array $was, array $now, int $uid ): string {
		if ( self::all( $uid ) ) {
			return '';
		}
		$p  = ZEST_Access::field_permissions( $uid );
		$no = array(
			'text' => array( empty( $p['edit_wording'] ), __( 'the words', 'zorderz' ) ),
			'qty'  => array( empty( $p['edit_quantity'] ), __( 'quantities', 'zorderz' ) ),
			'rate' => array( empty( $p['edit_pricing'] ), __( 'prices', 'zorderz' ) ),
		);
		$no['add'] = $no['remove'] = array( empty( $p['edit_pricing'] ) || empty( $p['edit_quantity'] ), __( 'which lines there are', 'zorderz' ) );
		foreach ( ZEST_Line_Edits::changed( $was, $now ) as $r ) {
			if ( ! empty( $no[ $r['type'] ][0] ) ) {
				/* translators: %s: what they may not change: "prices", "quantities", "the words", "which lines there are" */
				return sprintf( __( 'This would change %s, and your account does not do that. Ask an administrator.', 'zorderz' ), $no[ $r['type'] ][1] );
			}
		}
		return '';
	}

	/* ------------------------------------------------------------------ an estimate read for somebody who sees no prices */

	/** What of a line says a price. */
	const PRICED = array( 'unit_price', 'price', 'line_total', 'total', 'pb' );

	private static function words( array $l ): string {
		$s = static function ( $v ): string { return is_scalar( $v ) ? trim( (string) $v ) : ''; };
		return $s( $l['description'] ?? '' ) . "\n" . $s( $l['sub_description'] ?? '' );
	}

	/** Lines without anything that says a price. */
	public static function without_prices( array $lines ): array {
		return array_map( static function ( $l ) {
			return is_array( $l ) ? array_diff_key( $l, array_flip( self::PRICED ) ) : $l;
		}, $lines );
	}

	/** What is said about a reading, without the sentences that name an amount of money. */
	private static function without_amounts( array $said ): array {
		$sign = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'sign' ) ? trim( (string) ZDZ_Business_Profile::sign() ) : '$';
		$sign = preg_quote( '' !== $sign ? $sign : '$', '/' );
		return array_values( array_filter( $said, static function ( $w ) use ( $sign ) { return is_string( $w ) && 1 !== preg_match( '/' . $sign . '[\s\x{A0}\x{202F}]*\d|\d[\s\x{A0}\x{202F}]*' . $sign . '/u', $w ); } ) );
	}

	/**
	 * zest_parse_result: what was read, on its way to a screen that shows no prices: every price comes off and is kept here
	 * for a week, under a key only this person's create can use; the total with its taxes, what a left-out line costs, and
	 * sentences that name an amount are not sent at all. Everybody else's answer stays as it is.
	 */
	public static function hide_prices( $res ) {
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ! is_array( $res ) || ! is_array( $res['estimate']['line_items'] ?? null ) || ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			return $res;
		}
		unset( $res['tax'] );
		foreach ( array( 'rejected' => 'without_prices', 'warnings' => 'without_amounts' ) as $k => $how ) {
			if ( is_array( $res[ $k ] ?? null ) ) {
				$res[ $k ] = self::$how( $res[ $k ] );
			}
		}
		if ( isset( $res['house'] ) ) {
			$res['house'] = self::without_prices( (array) $res['house'] );
		}
		if ( isset( $res['estimate']['price_hold'] ) ) {
			return $res;
		}
		$kept = array();
		foreach ( $res['estimate']['line_items'] as $i => $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$kept[ $i ] = array( 'words' => self::words( $l ) ) + array_intersect_key( $l, array_flip( self::PRICED ) );
			$res['estimate']['line_items'][ $i ] = array_merge( array_diff_key( $l, array_flip( self::PRICED ) ), array( 'unit_price' => null ) );
		}
		$key = substr( hash( 'sha256', $uid . '|' . wp_json_encode( $kept ) ), 0, 32 );
		set_transient( self::HOLD . $key, array( 'uid' => $uid, 'lines' => $kept ), self::HOLD_S );
		$res['estimate']['price_hold'] = $key;
		return $res;
	}

	/**
	 * The estimate as it comes back from such a screen, each line that still reads the same with its price again; null when
	 * its prices are not kept any more.
	 */
	public static function with_prices( array $raw, int $uid ): ?array {
		$key = (string) preg_replace( '/[^a-f0-9]/', '', is_scalar( $raw['price_hold'] ?? '' ) ? (string) ( $raw['price_hold'] ?? '' ) : '' );
		unset( $raw['price_hold'] );
		if ( ! empty( ZEST_Access::field_permissions( $uid )['view_pricing'] ) ) {
			return $raw;
		}
		$kept = 32 === strlen( $key ) ? get_transient( self::HOLD . $key ) : null;
		$kept = is_array( $kept ) && (int) ( $kept['uid'] ?? 0 ) === $uid ? (array) $kept['lines'] : null;
		if ( null === $kept && '' !== $key ) {
			return null;
		}
		$kept = (array) $kept;
		foreach ( (array) ( $raw['line_items'] ?? array() ) as $i => $l ) {
			if ( ! is_array( $l ) ) {
				continue;
			}
			$l               = array_diff_key( $l, array_flip( self::PRICED ) );
			$l['unit_price'] = 0;   // a price somebody sends who sees none is not one
			$before          = is_string( $l['was_words'] ?? null ) ? $l['was_words'] : null;   // a line they reworded keeps its price
			unset( $l['was_words'] );
			foreach ( $kept as $k => $was ) {
				if ( $was['words'] === ( $before ?? self::words( $l ) ) ) {
					$l = array_diff_key( $was, array( 'words' => 1 ) ) + $l;
					unset( $kept[ $k ] );
					break;
				}
			}
			$raw['line_items'][ $i ] = $l;
		}
		return $raw;
	}

	/* ------------------------------------------------------------------ the settings */

	/** The roles the table shows: whoever the app is for, the office aside. slug => name */
	public static function shown_roles(): array {
		$slugs = array_unique( array_merge( (array) apply_filters( 'zdz_estimate_roles', array( 'zdz_sales', 'zdz_operator', 'zdz_mfg' ) ), array_keys( self::table() ) ) );
		$names = function_exists( 'wp_roles' ) ? (array) wp_roles()->role_names : array();
		$out   = array();
		foreach ( array_diff( $slugs, self::OFFICE ) as $slug ) {
			$out[ (string) $slug ] = (string) ( $names[ $slug ] ?? $slug );
		}
		return $out;
	}

	/** right => its words */
	public static function labels(): array {
		return array(
			'view_pricing'  => __( 'Sees prices', 'zorderz' ),
			'edit_pricing'  => __( 'Changes prices', 'zorderz' ),
			'edit_quantity' => __( 'Changes quantities', 'zorderz' ),
			'edit_wording'  => __( 'Changes the words', 'zorderz' ),
		);
	}

	public static function register(): void {
		register_setting( 'zdz_core_settings_group', self::ROLES_OPT, array( 'type' => 'array', 'default' => array(), 'sanitize_callback' => array( __CLASS__, 'from_form' ) ) );
		register_setting( 'zdz_core_settings_group', self::BLIND_OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => static function ( $v ) { return $v ? '1' : ''; } ) );
		register_setting( 'zdz_core_settings_group', self::OFFICE_OPT, array( 'type' => 'string', 'default' => 'off', 'sanitize_callback' => static function ( $v ) { return 'on' === $v ? 'on' : 'off'; } ) );
		register_setting( 'zdz_core_settings_group', self::SHARED_OPT, array( 'type' => 'string', 'default' => '', 'sanitize_callback' => static function ( $v ) { return $v ? '1' : ''; } ) );
	}

	/** The table as the form sends it: a ticked box is sent, an empty one is not, so each role says that it was shown. */
	public static function from_form( $v ): array {
		if ( ! is_array( $v ) || empty( $v['shown'] ) ) {
			return self::clean_table( $v );
		}
		$out = array();
		foreach ( (array) $v['shown'] as $role ) {
			foreach ( self::RIGHTS as $r ) {
				$out[ (string) $role ][ $r ] = ! empty( $v[ (string) $role ][ $r ] );
			}
		}
		$out = self::clean_table( $out );
		foreach ( $out as $role => $row ) {
			if ( ! in_array( false, $row, true ) ) {
				unset( $out[ $role ] );   // every right: nothing is said of the role
			}
		}
		return $out;
	}

	public static function rows(): void {
		$table  = self::table();
		$blind  = self::safe_mode();
		$office = 'on' === get_option( self::OFFICE_OPT, 'off' );
		$labels = self::labels();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'What each role may do on an estimate', 'zorderz' ); ?></th>
			<td>
				<?php ZEST_Settings::table_style(); ?>
				<div class="zest-set-scroll" style="overflow-x:auto;max-width:700px;">
				<table class="widefat striped zest-set-table">
					<thead><tr><th><?php esc_html_e( 'Role', 'zorderz' ); ?></th><?php foreach ( $labels as $l ) : ?><th><?php echo esc_html( $l ); ?></th><?php endforeach; ?></tr></thead>
					<tbody>
					<?php foreach ( self::shown_roles() as $slug => $name ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $name ); ?></strong><input type="hidden" name="<?php echo esc_attr( self::ROLES_OPT ); ?>[shown][]" value="<?php echo esc_attr( $slug ); ?>" /></td>
							<?php foreach ( $labels as $r => $l ) : ?>
							<td><input type="checkbox" name="<?php echo esc_attr( self::ROLES_OPT . '[' . $slug . '][' . $r . ']' ); ?>" value="1" aria-label="<?php echo esc_attr( $name . ': ' . $l ); ?>" <?php checked( $table[ $slug ][ $r ] ?? true ); ?> /></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
				</div>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'On the estimates that are theirs. Owners and administrators always have every right. One person can be set apart on their own page under Users.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Safe Mode for prices', 'zorderz' ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( self::BLIND_OPT ); ?>" value="" />
				<label><input type="checkbox" name="<?php echo esc_attr( self::BLIND_OPT ); ?>" value="1" <?php checked( $blind ); ?> /> <?php esc_html_e( 'Hide prices from everybody but owners and administrators', 'zorderz' ); ?></label>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'Estimates are still priced from your catalog when they are made. A person whose own page says that they see prices still sees them.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="zest-office-open"><?php esc_html_e( 'Who the office sees on the Open list', 'zorderz' ); ?></label></th>
			<td>
				<select name="<?php echo esc_attr( self::OFFICE_OPT ); ?>" id="zest-office-open">
					<option value="off" <?php selected( ! $office ); ?>><?php esc_html_e( 'Their own, and those sent to them', 'zorderz' ); ?></option>
					<option value="on" <?php selected( $office ); ?>><?php esc_html_e( 'Everybody\'s open estimates', 'zorderz' ); ?></option>
				</select>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'For operators who may see other people\'s data. Opening an estimate that is not theirs still needs an administrator\'s yes.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'The shared device', 'zorderz' ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( self::SHARED_OPT ); ?>" value="" />
				<label><input type="checkbox" name="<?php echo esc_attr( self::SHARED_OPT ); ?>" value="1" <?php checked( (bool) get_option( self::SHARED_OPT, false ) ); ?> /> <?php esc_html_e( 'Its ask bar may look up a customer\'s estimates and invoices', 'zorderz' ); ?></label>
				<p class="description" style="max-width:700px;"><?php esc_html_e( 'It says their numbers, their dates and where each stands, everybody\'s, to whoever holds the device. Never an amount, and nothing can be opened or changed there.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/* ------------------------------------------------------------------ a person's own page */

	/** Administrators only: the row on a user's page. */
	public static function person_rows( int $uid ): void {
		$own = self::own( $uid );
		if ( self::full( $uid ) ) {
			$own = null;   // every right already
		}
		?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Estimates', 'zorderz' ); ?></th>
				<td>
					<input type="hidden" name="zest_rights_shown" value="1" />
					<label><input type="checkbox" name="<?php echo esc_attr( self::CREATE ); ?>" value="1" <?php checked( self::may_make( $uid ) ); ?> /> <?php esc_html_e( 'May make estimates', 'zorderz' ); ?></label>
					<?php foreach ( null === $own ? array() : self::labels() as $r => $label ) : ?>
					<p><label><?php echo esc_html( $label ); ?>
						<select name="<?php echo esc_attr( self::META . '[' . $r . ']' ); ?>">
							<option value="" <?php selected( ! isset( $own[ $r ] ) ); ?>><?php esc_html_e( 'As their role', 'zorderz' ); ?></option>
							<option value="yes" <?php selected( true === ( $own[ $r ] ?? null ) ); ?>><?php esc_html_e( 'Yes', 'zorderz' ); ?></option>
							<option value="no" <?php selected( false === ( $own[ $r ] ?? null ) ); ?>><?php esc_html_e( 'No', 'zorderz' ); ?></option>
						</select></label></p>
					<?php endforeach; ?>
				</td>
			</tr>
		<?php
	}

	/** The same row saved. The caller has checked that an administrator is saving it. */
	public static function save_person( int $uid, array $post ): void {
		if ( empty( $post['zest_rights_shown'] ) ) {
			return;
		}
		if ( ! empty( $post[ self::CREATE ] ) ) {
			delete_user_meta( $uid, self::CREATE );
		} else {
			update_user_meta( $uid, self::CREATE, '0' );
		}
		$own = array();
		foreach ( self::RIGHTS as $r ) {
			$v = $post[ self::META ][ $r ] ?? '';
			if ( in_array( $v, array( 'yes', 'no' ), true ) ) {
				$own[ $r ] = $v;
			}
		}
		if ( $own ) {
			update_user_meta( $uid, self::META, $own );
		} elseif ( isset( $post[ self::META ] ) ) {
			delete_user_meta( $uid, self::META );
		}
	}

	/* ------------------------------------------------------------------ the Identity Pack */

	const PACK = array( 'field_rights', 'blind_pricing', 'office_sees_open', 'shared_device_lookup' );

	/** One of a pack's keys, checked: { writes: option => value, refused: [ { path, why } ], unconsumed: [ path ] }. */
	public static function from_pack( string $key, $value ): array {
		$p   = array( 'writes' => array(), 'refused' => array(), 'unconsumed' => array() );
		$bad = static function ( string $why ) use ( &$p, $key ): array {
			$p['refused'][] = array( 'path' => 'estimates.' . $key, 'why' => $why );
			return $p;
		};
		if ( 'field_rights' !== $key ) {
			if ( ! is_bool( $value ) ) {
				return $bad( __( 'true or false', 'zorderz' ) );
			}
			if ( 'office_sees_open' === $key ) {
				$p['writes'][ self::OFFICE_OPT ] = $value ? 'on' : 'off';
			} else {
				$p['writes'][ 'blind_pricing' === $key ? self::BLIND_OPT : self::SHARED_OPT ] = $value ? '1' : '';
			}
			return $p;
		}
		$ok = is_array( $value );
		foreach ( $ok ? $value : array() as $role => $row ) {
			$ok = $ok && is_array( $row ) && $row && ! array_diff_key( $row, array_flip( self::RIGHTS ) ) && $row === array_filter( $row, 'is_bool' ) && isset( self::clean_table( array( $role => $row ) )[ $role ] );
		}
		if ( ! $ok ) {
			return $bad( __( 'for each role (not an owner or an administrator) any of view_pricing, edit_pricing, edit_quantity, edit_wording: true or false', 'zorderz' ) );
		}
		$p['writes'][ self::ROLES_OPT ] = self::clean_table( $value );
		return $p;
	}
}
