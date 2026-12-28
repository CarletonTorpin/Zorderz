<?php
/**
 * ZEST_Admin: a person's document preferences on their user profile.
 *
 * The short code, how it prints in brackets, and how the person writes measurements, saved
 * to the zdz_* user meta that ZDZ_Party and ZDZ_Doc_Conventions read. The app keeps no
 * credentials: those of the billing system, the CRM and the Ai are the theme's
 * (ZDZ_Core_Settings).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Admin {

	public static function init(): void {
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile_fields' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile_fields' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile_fields' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile_fields' ) );
	}

	public static function render_profile_fields( $user ): void {
		if ( ! ( $user instanceof WP_User ) ) {
			return;
		}
		$code  = (string) get_user_meta( $user->ID, 'zdz_user_initials', true );
		$paren = (string) get_user_meta( $user->ID, 'zdz_user_parenthetical', true );
		$notation = class_exists( 'ZDZ_Doc_Conventions' )
			? (string) get_user_meta( $user->ID, 'zdz_notation_profile', true ) : '';
		$notation_hint = class_exists( 'ZDZ_Doc_Conventions' )
			? (string) ZDZ_Doc_Conventions::get( 'measurement_notation.example', '' ) : '';
		?>
		<h2><?php esc_html_e( 'Estimate document preferences', 'zorderz' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="zdz_user_initials"><?php esc_html_e( 'Short code (initials)', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" <?php echo self::may_set_code() ? 'name="zdz_user_initials"' : 'readonly'; ?> id="zdz_user_initials"
						value="<?php echo esc_attr( $code ); ?>" class="regular-text" maxlength="4" />
					<p class="description" data-zdz-code-note role="status" style="font-weight:600"<?php echo '' === self::reserved_note( $code ) ? ' hidden' : ''; ?>><?php echo esc_html( self::reserved_note( $code ) ); ?></p>
					<p class="description"><?php esc_html_e( 'The short code (initials) printed in brackets after the job address on estimates and used to credit this person\'s work. Type it without brackets (e.g. AB, not (AB)).', 'zorderz' ); ?>
						<?php if ( ! self::may_set_code() ) : ?><?php esc_html_e( 'Only an administrator can change it.', 'zorderz' ); ?><?php endif; ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_user_parenthetical"><?php esc_html_e( 'Document parenthetical', 'zorderz' ); ?></label></th>
				<td>
					<input type="text" name="zdz_user_parenthetical" id="zdz_user_parenthetical"
						value="<?php echo esc_attr( $paren ); ?>" class="regular-text" />
					<p class="description"><?php esc_html_e( 'Optional override for how your code prints on documents.', 'zorderz' ); ?>
						<?php if ( ! self::may_set_code() ) : ?><?php esc_html_e( 'Only an administrator can put another person\'s short code here.', 'zorderz' ); ?><?php endif; ?></p>
				</td>
			</tr>
			<tr>
				<th><label for="zdz_notation_profile"><?php esc_html_e( 'Measurement notation', 'zorderz' ); ?></label></th>
				<td>
					<textarea name="zdz_notation_profile" id="zdz_notation_profile" rows="3" class="large-text"><?php echo esc_textarea( $notation ); ?></textarea>
					<?php if ( '' !== $notation_hint ) : ?>
						<p class="description"><?php echo esc_html( sprintf( /* translators: example notation */ __( 'Example: %s', 'zorderz' ), $notation_hint ) ); ?></p>
					<?php endif; ?>
				</td>
			</tr>
			<?php
			if ( self::may_set_code() ) {
				ZEST_Rights::person_rows( (int) $user->ID );
			}
			?>
		</table>
		<?php
	}

	/** A code that is also a word on paperwork (NA, for "not applicable"): what it means there, said where it is typed. */
	public static function reserved_note( string $code ): string {
		return class_exists( 'ZDZ_Doc_Conventions' ) && method_exists( 'ZDZ_Doc_Conventions', 'code_warning' ) ? ZDZ_Doc_Conventions::code_warning( $code ) : '';
	}

	/**
	 * A short code decides whose an estimate, a job, an invoice or a figure is: an administrator's to set, never one's
	 * own, as the platform's own field for it. Everybody may save their own profile, so this is asked beside edit_user.
	 */
	private static function may_set_code(): bool {
		return current_user_can( 'edit_users' ) || current_user_can( 'manage_options' );
	}

	/** Printed after the short code, would these words be read as another person's code ("& CD")? Whose an estimate is stays an administrator's to say. */
	private static function names_a_colleague( int $user_id, string $prints ): bool {
		if ( ! class_exists( 'ZDZ_Doc_Conventions' ) || ! class_exists( 'ZEST_Salesperson' ) ) {
			return false;
		}
		foreach ( ZDZ_Doc_Conventions::parse_initials( (string) preg_replace( '/\(.*$/', '', $prints ) ) as $code ) {   // as ZEST_Salesperson::provenance_codes() reads it
			if ( ! in_array( ZEST_Salesperson::person_for_code( (string) $code ), array( 0, $user_id ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public static function save_profile_fields( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}
		// An account in Privacy View changes nothing here: a short code decides whose an estimate is.
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on() ) {
			return;
		}
		if ( self::may_set_code() && isset( $_POST['zdz_user_initials'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checks its profile form's own nonce (update-user_ID) before it calls this
			update_user_meta( $user_id, 'zdz_user_initials', strtoupper( sanitize_text_field( wp_unslash( $_POST['zdz_user_initials'] ) ) ) );
		}
		if ( self::may_set_code() ) {
			ZEST_Rights::save_person( $user_id, array_intersect_key( wp_unslash( $_POST ), array_flip( array( 'zest_rights_shown', ZEST_Rights::CREATE, ZEST_Rights::META ) ) ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- each value is compared with a fixed word there; WordPress checked its profile form's own nonce, as above
		}
		if ( isset( $_POST['zdz_user_parenthetical'] ) ) {
			$prints = sanitize_text_field( wp_unslash( $_POST['zdz_user_parenthetical'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WordPress checked its profile form's own nonce, as above
			if ( self::may_set_code() || ! self::names_a_colleague( $user_id, $prints ) ) {
				update_user_meta( $user_id, 'zdz_user_parenthetical', $prints );
			}
		}
		if ( isset( $_POST['zdz_notation_profile'] ) ) {
			update_user_meta( $user_id, 'zdz_notation_profile', sanitize_textarea_field( wp_unslash( $_POST['zdz_notation_profile'] ) ) );
		}
	}
}
