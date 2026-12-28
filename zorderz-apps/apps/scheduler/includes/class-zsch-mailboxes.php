<?php
/**
 * ZSCH_Mailboxes: whose mailbox the company's Microsoft 365 connection opens for whom.
 *
 * That connection has one key, and the key opens EVERY mailbox of the
 * organization. So whose calendar is read and written for a person is never
 * worked out from an address they, or a page that was merely opened, could have
 * set: it is one an administrator confirmed on Settings, Zorderz Scheduler,
 * Mailboxes, or it is none, and nothing of that person is synced.
 *
 *   user meta `zsch_mailbox_ok`   the confirmed address. Written by that page alone, and once by keep_in_use().
 *   user meta `zsch_mailbox`      the address Mailbox Identity knows. Only offered beside the empty field.
 *
 * A confirmed address stops counting on the day it is somebody else's, or a
 * shared mailbox. Mailbox Identity is asked about that and never written to: it
 * also knows the addresses people sign in with.
 *
 * A SITE WHOSE SYNC WAS ON BEFORE MAILBOXES WERE CONFIRMED goes on with the
 * addresses it used: keep_in_use() writes them down as confirmed, once, and an
 * administrator is asked to look at them until the form was saved.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Mailboxes {

	const META_OK    = 'zsch_mailbox_ok';
	const META_KNOWN = 'zsch_mailbox';

	/** The people whose addresses were carried over and nobody has looked at yet; empty when there is nothing to look at. */
	const OPT_KEPT = 'zsch_mailboxes_kept';

	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'keep_in_use' ) );
		if ( is_admin() ) {
			add_action( 'admin_init', array( __CLASS__, 'maybe_save' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		}
	}

	/* ------------------------------------------------------------------ whose is whose */

	/** A person's mailbox: the confirmed address, while it is nobody else's; else ''. */
	public static function of( int $uid ): string {
		$m = self::meta( $uid, self::META_OK );
		return '' !== $m && '' === self::objection( $m, $uid ) ? $m : '';
	}

	/** Why a confirmed address does not count any more; '' when it does, or when there is none. */
	public static function lost( int $uid ): string {
		$m = self::meta( $uid, self::META_OK );
		return '' === $m ? '' : self::objection( $m, $uid );
	}

	/** What the settings page offers for somebody without one: what Mailbox Identity knows, else the account's own address. */
	public static function known( int $uid ): string {
		$m = self::meta( $uid, self::META_KNOWN );
		return '' !== $m ? $m : self::account_address( $uid );
	}

	private static function account_address( int $uid ): string {
		$u = get_userdata( $uid );
		return $u && is_email( $u->user_email ) ? (string) $u->user_email : '';
	}

	private static function meta( int $uid, string $key ): string {
		$m = $uid > 0 ? get_user_meta( $uid, $key, true ) : '';
		return is_string( $m ) && is_email( $m ) ? $m : '';
	}

	/** Why an address cannot be this person's mailbox: it is somebody else's, or a shared one. '' when there is no reason. */
	public static function objection( string $address, int $uid ): string {
		if ( class_exists( 'ZMI_Store' ) ) {
			$r = ZMI_Store::collision( $address, $uid );
			if ( ! is_wp_error( $r ) ) {
				return '';
			}
			return $r->get_error_message() . ( 'zmi_collide_alias' === $r->get_error_code() ? ' ' . __( 'Take it off that person\'s profile first (Users).', 'zorderz' ) : '' );
		}
		$owner = get_user_by( 'email', $address );
		return $owner && (int) $owner->ID !== $uid
			/* translators: 1: an email address, 2: a person's name */
			? sprintf( __( '%1$s is already the account email of %2$s.', 'zorderz' ), $address, $owner->display_name )
			: '';
	}

	/* ------------------------------------------------------------------ confirming */

	/**
	 * What an administrator typed, person by person (the caller has checked who asks). Empty: no mailbox, nothing is
	 * synced. An address that is none, or somebody else's, changes nothing. Whoever gives one up comes first: it may be for
	 * somebody else in the same save.
	 *
	 * @param array $typed [ user id => address ]
	 * @return string[] a sentence for each person who was left as before
	 */
	public static function confirm( array $typed ): array {
		$team = array_column( ZSCH_Availability::team_members(), 'name', 'user_id' );
		$new  = array();
		foreach ( $team as $uid => $name ) {
			$address = is_string( $typed[ $uid ] ?? null ) ? trim( $typed[ $uid ] ) : null;
			if ( '' === $address ) {
				delete_user_meta( $uid, self::META_OK );
			} elseif ( null !== $address && 0 !== strcasecmp( $address, self::of( $uid ) ) ) {
				$new[ $uid ] = $address;
			}
		}
		self::forget_index();
		$left = array();
		foreach ( $new as $uid => $address ) {
			$has = self::holder( $address, array_diff( array_keys( $team ), array( $uid ) ) );
			if ( ! is_email( $address ) ) {
				/* translators: %s: what was typed */
				$why = sprintf( __( '"%s" is not an email address.', 'zorderz' ), $address );
			} elseif ( $has ) {
				/* translators: 1: an email address, 2: a person's name */
				$why = sprintf( __( '%1$s is confirmed for %2$s.', 'zorderz' ), $address, $team[ $has ] );
			} else {
				$why = self::objection( $address, $uid );
			}
			if ( '' !== $why ) {
				/* translators: 1: a person's name, 2: why */
				$left[] = sprintf( __( '%1$s was left as before: %2$s', 'zorderz' ), $team[ $uid ], $why );
				continue;
			}
			update_user_meta( $uid, self::META_OK, sanitize_email( $address ) );
			self::forget_index();
		}
		return $left;
	}

	/** Which of these people has an address confirmed; 0 for nobody. */
	private static function holder( string $address, array $ids ): int {
		foreach ( $ids as $uid ) {
			if ( 0 === strcasecmp( $address, self::of( (int) $uid ) ) ) {
				return (int) $uid;
			}
		}
		return 0;
	}

	private static function forget_index(): void {
		if ( class_exists( 'ZDZ_Mailbox_Identity' ) ) {
			ZDZ_Mailbox_Identity::flush_index();
		}
	}

	/* ------------------------------------------------------------------ a site that synced before */

	/**
	 * Once on every site: where the sync is on already, each person keeps the mailbox it used until now, their
	 * `zsch_mailbox` or the account's own address. Where it is not, nobody has one, and none is ever given by itself.
	 * An address that was somebody else's all along is written down too: it does not count, and the page says why.
	 */
	public static function keep_in_use(): void {
		if ( false !== get_option( self::OPT_KEPT, false ) ) {
			return;
		}
		$kept = array();
		foreach ( ZSCH_Settings::sync_active() && class_exists( 'ZSCH_Availability' ) ? ZSCH_Availability::team_members() : array() as $m ) {
			$uid     = (int) $m['user_id'];
			$address = '' === self::meta( $uid, self::META_OK ) ? self::known( $uid ) : '';
			if ( '' !== $address ) {
				update_user_meta( $uid, self::META_OK, $address );
				$kept[] = $uid;
			}
		}
		update_option( self::OPT_KEPT, $kept, true );
		self::forget_index();
	}

	/** @return int[] whose address was carried over and not looked at since */
	private static function kept(): array {
		return array_map( 'intval', (array) get_option( self::OPT_KEPT, array() ) );
	}

	/** On every admin page, for administrators, until somebody has looked at the addresses that were carried over. */
	public static function notice(): void {
		$n = count( self::kept() );
		if ( ! $n || ! ZSCH_Settings::sync_active() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		/* translators: %d: a number of people */
		$say = sprintf( _n( 'Schedule: the company\'s Outlook sync goes on with the mailbox it used for %d person. Look once whether it is theirs, and press Save mailboxes: from now on only a mailbox that you confirmed is opened.', 'Schedule: the company\'s Outlook sync goes on with the mailboxes it used for %d people. Look once whether each is theirs, and press Save mailboxes: from now on only a mailbox that you confirmed is opened.', $n, 'zorderz' ), $n );
		echo '<div class="notice notice-warning"><p>' . esc_html( $say ) . ' <a href="' . esc_url( admin_url( 'options-general.php?page=zsch-settings#zsch-mailboxes' ) ) . '">' . esc_html__( 'Open the mailboxes', 'zorderz' ) . '</a></p></div>';
	}

	/* ------------------------------------------------------------------ the page */

	/** Save the form (Settings, Zorderz Scheduler). A form of its own: no other button of the page confirms an address. */
	public static function maybe_save(): void {
		if ( empty( $_POST['zsch_mailboxes_save'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only whether this form was sent; the nonce is checked before anything is read
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zsch_mailboxes' );
		$typed = isset( $_POST['zsch_mailbox'] ) && is_array( $_POST['zsch_mailbox'] )
			? map_deep( wp_unslash( $_POST['zsch_mailbox'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each goes through sanitize_text_field here, and through is_email() in confirm()
			: array();
		$left  = self::confirm( $typed );
		update_option( self::OPT_KEPT, array(), true );
		foreach ( $left as $i => $why ) {
			add_settings_error( 'zsch', 'mailbox_' . $i, esc_html( $why ), 'error' );
		}
		add_settings_error( 'zsch', 'saved_mailboxes', __( 'Mailboxes saved.', 'zorderz' ), 'updated' );
	}

	/** How many people of the team have a mailbox that counts. */
	public static function count(): int {
		return count( array_filter( array_column( ZSCH_Availability::team_members(), 'user_id' ), static function ( $uid ) {
			return '' !== self::of( (int) $uid );
		} ) );
	}

	/** The form: everybody who has the Schedule. The field of a person without a mailbox is empty, and the address we know stands beside it. */
	public static function render_panel(): void {
		$kept = self::kept();
		?>
		<h3 id="zsch-mailboxes"><?php esc_html_e( 'Mailboxes', 'zorderz' ); ?></h3>
		<p style="max-width:740px"><?php esc_html_e( 'Whose calendar is synced with which mailbox. This connection can open every mailbox of the organization, so only an address you save here is used. Leave a field empty to sync nothing for that person.', 'zorderz' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'zsch_mailboxes' ); ?>
			<table class="form-table" role="presentation">
				<?php
				foreach ( ZSCH_Availability::team_members() as $m ) :
					$uid  = (int) $m['user_id'];
					$have = self::of( $uid );
					$lost = self::lost( $uid );
					$know = self::known( $uid );
					$own  = self::account_address( $uid );
					?>
				<tr>
					<th scope="row"><label for="zsch-mailbox-<?php echo (int) $uid; ?>"><?php echo esc_html( (string) $m['name'] ); ?></label></th>
					<td>
						<input name="zsch_mailbox[<?php echo (int) $uid; ?>]" id="zsch-mailbox-<?php echo (int) $uid; ?>" type="email" class="regular-text" autocomplete="off" value="<?php echo esc_attr( $have ); ?>">
						<?php if ( '' === $have ) : ?>
							<?php if ( '' !== $know && '' === self::objection( $know, $uid ) ) : ?>
						<button type="button" class="button-link" data-zsch-use="<?php echo esc_attr( $know ); ?>"><?php
							/* translators: %s: an email address */
							echo esc_html( sprintf( __( 'Use %s', 'zorderz' ), $know ) );
						?></button>
							<?php endif; ?>
						<p class="description"><?php
							/* translators: %s: why */
							echo esc_html( '' === $lost ? __( 'Not synced.', 'zorderz' ) : sprintf( __( 'Not synced any more: %s', 'zorderz' ), $lost ) );
						?></p>
						<?php elseif ( in_array( $uid, $kept, true ) ) : ?>
						<p class="description"><?php esc_html_e( 'In use since before the update. Is it theirs? Then press Save mailboxes.', 'zorderz' ); ?></p>
						<?php elseif ( '' !== $own && 0 !== strcasecmp( $have, $own ) ) : ?>
						<p class="description"><?php
							/* translators: %s: an email address */
							echo esc_html( sprintf( __( 'The account itself has %s.', 'zorderz' ), $own ) );
						?></p>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</table>
			<p><button type="submit" name="zsch_mailboxes_save" value="1" class="button button-primary"><?php esc_html_e( 'Save mailboxes', 'zorderz' ); ?></button></p>
		</form>
		<script>
		Array.prototype.forEach.call( document.querySelectorAll( '[data-zsch-use]' ), function ( b ) {
			b.addEventListener( 'click', function () { var f = b.parentNode.querySelector( 'input' ); f.value = b.getAttribute( 'data-zsch-use' ); f.focus(); } );
		} );
		</script>
		<?php
	}
}
