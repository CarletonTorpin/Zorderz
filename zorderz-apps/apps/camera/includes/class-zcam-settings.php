<?php
/**
 * ZCAM_Settings — the camera's one setting: who sees a new photo or clip.
 *
 * Zorderz → Settings, "Who sees new photos": the person who took it and administrators (the default), or everyone who
 * is signed in. It applies to photos and clips taken from then on; those already taken keep who sees them, and the
 * taker can change any one of theirs in Media. The shared device never uses it: a photo taken there is private.
 *
 * The same choice from an Identity Pack (rules.yml):
 *
 *   media:
 *     new_photo_visibility: private     # private: the taker and administrators | team: everyone who is signed in
 *
 * @package Zorderz\Camera
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ZCAM_Settings {

	public static function init(): void {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'row' ) );
		add_filter( 'zdz_identity_pack_consumers', array( __CLASS__, 'pack_consumer' ) );
	}

	/** One of the two words; anything else is the private one. */
	public static function clean( $v ): string {
		return 'team' === $v ? 'team' : 'private';
	}

	public static function register(): void {
		register_setting( 'zdz_core_settings_group', ZCAM_VISIBILITY_OPTION, array(
			'type'              => 'string',
			'default'           => 'private',
			'sanitize_callback' => array( __CLASS__, 'clean' ),
		) );
	}

	public static function row(): void {
		$team = 'team' === self::clean( get_option( ZCAM_VISIBILITY_OPTION, 'private' ) );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Who sees new photos', 'zorderz' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( ZCAM_VISIBILITY_OPTION ); ?>">
					<option value="private" <?php selected( ! $team ); ?>><?php esc_html_e( 'The person who took it, and administrators', 'zorderz' ); ?></option>
					<option value="team" <?php selected( $team ); ?>><?php esc_html_e( 'Everyone who is signed in', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Photos and clips taken with Camera from now on. Its taker can change any one of them in Media. A photo taken on the shared device is always private, and photos already taken stay as they are.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/** The pack's choice, previewed, applied and put back by the platform. */
	public static function pack_consumer( $consumers ) {
		$consumers = is_array( $consumers ) ? $consumers : array();
		if ( class_exists( 'ZDZ_Identity_Pack' ) && method_exists( 'ZDZ_Identity_Pack', 'option_consumer' ) ) {
			$consumers['camera'] = ZDZ_Identity_Pack::option_consumer( __( 'Camera', 'zorderz' ), 'rules', array( 'media.new_photo_visibility' ), array( __CLASS__, 'plan' ) );
		}
		return $consumers;
	}

	public static function plan( array $data ): array {
		$plan = ZDZ_Identity_Pack::plan();
		$path = 'media.new_photo_visibility';
		if ( ! array_key_exists( $path, $data ) ) {
			return $plan;
		}
		if ( ! in_array( $data[ $path ], array( 'private', 'team' ), true ) ) {
			$plan['refused'][] = array( 'path' => $path, 'why' => __( 'private or team.', 'zorderz' ) );
			return $plan;
		}
		ZDZ_Identity_Pack::plan_option( $plan, $path, ZCAM_VISIBILITY_OPTION, $data[ $path ] );
		return $plan;
	}
}
