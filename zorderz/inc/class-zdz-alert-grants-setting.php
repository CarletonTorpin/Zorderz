<?php
/**
 * "Notices for the field and the shop" on Zorderz → Settings.
 *
 * The office roles hear every notice that concerns them. The two roles of people who work with their hands hear only what
 * the business opens for them, one kind at a time: that is ZDZ_Alert_Router's per-role grant, which an Identity Pack
 * may write too (org.yml alerts.role_category_grants). This row is the same setting on a screen.
 *
 * What it starts with is ZDZ_Alert_Router::START_GRANTS: work given to this very person reaches the bell and the phone,
 * nothing else does. The shared device is never told anything.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZDZ_Alert_Grants_Setting {

	/** The roles this row is about. A grant to any other role (a pack may give one) is kept as it is. */
	const ROLES = array( 'zdz_tech', 'zdz_mfg' );

	public static function boot(): void {
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'render' ) );
	}

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', ZDZ_Alert_Router::OPT_ROLE_CATEGORY_GRANTS, array(
			'type'              => 'array',
			'default'           => null,
			'sanitize_callback' => array( __CLASS__, 'sanitize' ),
		) );
	}

	/**
	 * The kinds of notice that can be opened, in the order they are shown: work given to the person first, then each
	 * category an app of this site sends, with the names of its notices. Notices about the site itself go to
	 * administrators only and are not offered.
	 *
	 * @param array<string,array> $types ZDZ_Alert_Router::get_types().
	 * @return array<string,array{label:string,notices:string[]}>
	 */
	public static function kinds( array $types ): array {
		$names = array(
			'jobs'        => __( 'Jobs', 'zorderz' ),
			'sales'       => __( 'Sales', 'zorderz' ),
			'surveys'     => __( 'Surveys', 'zorderz' ),
			'hours'       => __( 'Hours', 'zorderz' ),
			'shop_orders' => __( 'Shop orders', 'zorderz' ),
			'general'     => __( 'Everything else', 'zorderz' ),
		);
		$given = array();
		$out   = array();
		foreach ( $types as $t ) {
			$label = trim( (string) ( $t['label'] ?? '' ) );
			$cat   = sanitize_key( (string) ( $t['category'] ?? '' ) );
			if ( '' === $label || '' === $cat || 'system' === $cat ) {
				continue;
			}
			if ( ! empty( $t['given'] ) ) {
				$given[] = $label;
			}
			$out[ $cat ]['label']     = $names[ $cat ] ?? ucfirst( str_replace( array( '_', '-' ), ' ', $cat ) );
			$out[ $cat ]['notices'][] = $label;
		}
		uasort( $out, static function ( $a, $b ) { return strcasecmp( $a['label'], $b['label'] ); } );
		return $given ? array( ZDZ_Alert_Router::GIVEN => array( 'label' => __( 'Work given to this very person', 'zorderz' ), 'notices' => $given ) ) + $out : $out;
	}

	/**
	 * What the form sent, over what is stored: only the kinds the form showed, for the two roles it showed, are taken from
	 * it. A form without this row (its marker is missing) changes nothing. Everything passes the router's own rule.
	 *
	 * @param mixed $v { shown: [ kind, ... ], on: { role: { kind: [ channel, ... ] } } }
	 * @return array|null
	 */
	public static function sanitize( $v ) {
		$stored = get_option( ZDZ_Alert_Router::OPT_ROLE_CATEGORY_GRANTS, null );
		if ( ! is_array( $v ) || ! isset( $v['shown'] ) ) {
			// WordPress may run this twice on a first save: what comes back is the clean list itself.
			return is_array( $v ) ? ZDZ_Alert_Router::clean_role_category_grants( $v ) : ( is_array( $stored ) ? $stored : null );
		}
		$out = is_array( $stored ) ? $stored : ZDZ_Alert_Router::START_GRANTS;
		$on  = is_array( $v['on'] ?? null ) ? $v['on'] : array();
		foreach ( (array) $v['shown'] as $kind ) {
			$kind = is_scalar( $kind ) ? sanitize_key( (string) $kind ) : '';
			if ( '' === $kind ) {
				continue;
			}
			foreach ( self::ROLES as $role ) {
				$out[ $role ][ $kind ] = is_array( $on[ $role ][ $kind ] ?? null ) ? array_filter( $on[ $role ][ $kind ], 'is_scalar' ) : array();
			}
		}
		return ZDZ_Alert_Router::clean_role_category_grants( $out );
	}

	public static function render(): void {
		$opt    = ZDZ_Alert_Router::OPT_ROLE_CATEGORY_GRANTS;
		$kinds  = self::kinds( ZDZ_Alert_Router::get_instance()->get_types() );
		$stored = ZDZ_Alert_Router::stored_grants();
		$real   = ZDZ_Alert_Router::role_category_grants();
		$roles  = class_exists( 'ZDZ_User_Roles' ) ? ZDZ_User_Roles::get_role_labels() : array();
		$ways   = array(
			'in_app' => __( 'Bell', 'zorderz' ),
			'push'   => __( 'Phone', 'zorderz' ),
			'email'  => __( 'Email', 'zorderz' ),
		);
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Notices for the field and the shop', 'zorderz' ); ?></th>
			<td>
				<p class="description">
					<?php esc_html_e( 'The office hears of everything that concerns it. People in the field and in the shop hear only what is ticked here. Each person can still turn a notice off, quiet hours hold the phone, and the shared device is never told anything.', 'zorderz' ); ?>
				</p>
				<?php foreach ( $kinds as $kind => $k ) : ?>
					<fieldset style="margin:14px 0 0;">
						<legend><strong><?php echo esc_html( $k['label'] ); ?></strong></legend>
						<p class="description" style="margin:0 0 4px;"><?php echo esc_html( implode( ' · ', $k['notices'] ) ); ?></p>
						<?php
						$fixed = false;
						foreach ( self::ROLES as $role ) :
							$is    = $real[ $role ][ $kind ] ?? array();
							$by    = ( $stored[ $role ][ $kind ] ?? array() ) !== $is;   // an app decides this one by itself
							$fixed = $fixed || $by;
							?>
							<div style="margin:2px 0;">
								<span style="display:inline-block;min-width:11em;"><?php echo esc_html( (string) ( $roles[ $role ] ?? $role ) ); ?></span>
								<?php foreach ( $ways as $way => $label ) : ?>
									<label style="display:inline-block;margin-right:14px;"><input type="checkbox" name="<?php echo esc_attr( "{$opt}[on][{$role}][{$kind}][]" ); ?>" value="<?php echo esc_attr( $way ); ?>" <?php checked( in_array( $way, $is, true ) ); ?> <?php disabled( $by ); ?>> <?php echo esc_html( $label ); ?></label>
								<?php endforeach; ?>
							</div>
						<?php endforeach; ?>
						<?php if ( $fixed ) : ?>
							<p class="description" style="margin:0;"><?php esc_html_e( 'The app that sends it decides this one: it tells the people who were chosen there.', 'zorderz' ); ?></p>
						<?php else : ?>
							<input type="hidden" name="<?php echo esc_attr( $opt . '[shown][]' ); ?>" value="<?php echo esc_attr( $kind ); ?>">
						<?php endif; ?>
					</fieldset>
				<?php endforeach; ?>
			</td>
		</tr>
		<?php
	}
}
