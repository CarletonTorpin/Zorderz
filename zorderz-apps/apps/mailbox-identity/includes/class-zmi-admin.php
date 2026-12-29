<?php
/**
 * ZMI_Admin: the screens for mailbox identities, for administrators only (edit_users, manage_options).
 *
 *   A person's profile: their primary mailbox and other addresses, and "Pull from Microsoft" when it is switched on.
 *   Settings, Zorderz Mailbox Identity: the business's own domains, who may read a shared mailbox, the shared mailboxes,
 *   a list to import, and "Fill in everyone" for accounts that have no identity yet.
 *
 * Every write goes through ZMI_Store::save_identity(). Nothing here reads mail.
 *
 * @package Zorderz\Mailbox_Identity
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZMI_Admin {

	const NOTICE_KEY = 'zmi_notice';

	public static function register(): void {
		add_action( 'show_user_profile', array( __CLASS__, 'render_profile' ) );
		add_action( 'edit_user_profile', array( __CLASS__, 'render_profile' ) );
		add_action( 'personal_options_update', array( __CLASS__, 'save_profile' ) );
		add_action( 'edit_user_profile_update', array( __CLASS__, 'save_profile' ) );

		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_zmi_pull', array( __CLASS__, 'handle_pull' ) );
		add_action( 'admin_post_zmi_save_settings', array( __CLASS__, 'save_settings' ) );
		add_action( 'admin_post_zmi_seed_all', array( __CLASS__, 'handle_seed_all' ) );
		add_action( 'admin_post_zmi_import', array( __CLASS__, 'handle_import' ) );

		add_action( 'admin_notices', array( __CLASS__, 'flash' ) );
	}

	// ── profile screen ──────────────────────────────────────────────

	public static function render_profile( $user ): void {
		if ( ! current_user_can( 'edit_users' ) || ! ( $user instanceof WP_User ) ) {
			return;
		}
		ZMI_Store::seed_from_settings( (int) $user->ID ); // an existing identity is left alone
		$id      = ZMI_Store::identity( (int) $user->ID );
		$aliases = implode( ', ', $id['aliases'] );
		$pull_on = ZMI_Store::flag( 'autofill' );
		?>
		<h2>Mailbox and other addresses</h2>
		<p class="description">The addresses that <strong>are</strong> this person. The Inbox reads them, so mail to any of them is known as this person's. They change nothing about signing in: which other addresses this person may sign in with is set under Backup sign-in addresses. Separate aliases with commas.</p>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="zmi_upn">Primary mailbox (UPN)</label></th>
				<td>
					<input type="text" name="zmi_upn" id="zmi_upn" class="regular-text"
						value="<?php echo esc_attr( $id['upn'] ); ?>"
						placeholder="<?php echo esc_attr( $user->user_email ); ?>" />
					<p class="description">Left blank: the account's email. Whose calendar the company's Microsoft 365 connection syncs is confirmed under Settings → Zorderz Scheduler → Mailboxes.</p>
				</td>
			</tr>
			<tr>
				<th><label for="zmi_aliases">Aliases</label></th>
				<td>
					<textarea name="zmi_aliases" id="zmi_aliases" class="large-text" rows="2"><?php echo esc_textarea( $aliases ); ?></textarea>
					<p class="description">Other addresses that arrive in this mailbox. An address belongs to one account: a duplicate is refused, and you are told who has it.</p>
				</td>
			</tr>
			<?php wp_nonce_field( 'zmi_save_profile_' . (int) $user->ID, 'zmi_profile_nonce' ); ?>
		</table>
		<?php if ( $pull_on ) : ?>
			<p>
				<a class="button"
					href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'zmi_pull', 'user_id' => (int) $user->ID ), admin_url( 'admin-post.php' ) ), 'zmi_pull_' . (int) $user->ID ) ); ?>">
					Pull aliases from Microsoft
				</a>
				<span class="description">Reads this mailbox's proxy addresses from Microsoft 365 and merges them in.</span>
			</p>
		<?php endif; ?>
		<?php
	}

	public static function save_profile( $user_id ): void {
		$user_id = (int) $user_id;
		if ( ! current_user_can( 'edit_users' ) ) {
			return;
		}
		if ( ! isset( $_POST['zmi_profile_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['zmi_profile_nonce'] ) ), 'zmi_save_profile_' . $user_id ) ) {
			return;
		}
		$upn     = isset( $_POST['zmi_upn'] ) ? sanitize_text_field( wp_unslash( $_POST['zmi_upn'] ) ) : '';
		$aliases = self::split_csv( isset( $_POST['zmi_aliases'] ) ? sanitize_textarea_field( wp_unslash( $_POST['zmi_aliases'] ) ) : '' );

		$res = ZMI_Store::save_identity( $user_id, $upn, $aliases );
		self::note( is_wp_error( $res ) ? $res->get_error_message() : 'Mailbox and addresses saved.', is_wp_error( $res ) ? 'error' : 'success' );
	}

	public static function handle_pull(): void {
		if ( ! current_user_can( 'edit_users' ) ) {
			wp_die( 'Denied.' );
		}
		$user_id = (int) ( $_GET['user_id'] ?? 0 );
		check_admin_referer( 'zmi_pull_' . $user_id );

		$mailbox = ZDZ_Mailbox_Identity::mailbox_for_user( $user_id );
		$res     = ( '' !== $mailbox ) ? ZMI_Graph_Fill::fetch( $mailbox ) : new WP_Error( 'zmi_pull_nombx', 'No mailbox on file for this user.' );

		if ( is_wp_error( $res ) ) {
			self::note( $res->get_error_message(), 'error' );
		} else {
			$cur     = ZMI_Store::identity( $user_id );
			$merged  = array_merge( $cur['aliases'], $res['aliases'] );
			$save    = ZMI_Store::save_identity(
				$user_id,
				'' !== $res['upn'] ? $res['upn'] : $cur['upn'],
				$merged,
				array( 'oid' => $res['oid'] ?: $cur['oid'] )
			);
			self::note(
				is_wp_error( $save ) ? $save->get_error_message() : ( 1 === count( $res['aliases'] ) ? 'Pulled 1 alias from Microsoft.' : sprintf( 'Pulled %d aliases from Microsoft.', count( $res['aliases'] ) ) ),
				is_wp_error( $save ) ? 'error' : 'success'
			);
		}
		wp_safe_redirect( get_edit_user_link( $user_id ) ?: admin_url() );
		exit;
	}

	// ── settings page ───────────────────────────────────────────────

	public static function menu(): void {
		add_options_page( 'Zorderz Mailbox Identity', 'Zorderz Mailbox Identity', 'manage_options', 'zmi-settings', array( __CLASS__, 'render_settings' ) );
	}

	public static function render_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$domains  = implode( ', ', ZMI_Store::internal_domains() );
		$readers  = ZMI_Store::service_mailbox_reader_roles();
		$services = ZMI_Store::service_mailboxes();
		$autofill = ZMI_Store::flag( 'autofill' );
		$svc_text = '';
		foreach ( $services as $s ) {
			$svc_text .= $s['address'] . "\n";
		}
		$bp_domain = ( class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'get' ) )
			? strtolower( trim( (string) ZDZ_Business_Profile::get( 'web.app_domain', '' ) ) )
			: '';
		?>
		<div class="wrap">
			<h1>Zorderz Mailbox Identity</h1>
			<p class="description">One address book for the team: which mailbox each person has, and which other addresses reach it. A person's own addresses are on their profile; the settings here hold for everyone. Nothing here reads mail.</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zmi_save_settings" />
				<?php wp_nonce_field( 'zmi_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><label for="zmi_domains">Your own domains</label></th>
						<td>
							<input type="text" name="zmi_domains" id="zmi_domains" class="regular-text" value="<?php echo esc_attr( $domains ); ?>" placeholder="example.com" />
							<p class="description">The Inbox completes a colleague's name with them in a search: alex finds alex@example.com. Separate them with commas. Left blank: the Business Profile's app domain<?php echo ( '' !== $bp_domain ) ? ' (now <code>' . esc_html( $bp_domain ) . '</code>)' : ''; ?>, or none if it has none.</p>
						</td>
					</tr>
					<tr>
						<th>Who may read shared mailboxes</th>
						<td>
							<?php foreach ( get_editable_roles() as $slug => $role ) : ?>
								<label style="display:inline-block;min-width:220px;">
									<input type="checkbox" name="zmi_readers[]" value="<?php echo esc_attr( $slug ); ?>" <?php checked( in_array( $slug, $readers, true ) ); ?> />
									<?php echo esc_html( $role['name'] ); ?>
								</label>
							<?php endforeach; ?>
							<p class="description">The roles that may read a shared mailbox in the Inbox. Administrators only, unless you choose more.</p>
						</td>
					</tr>
					<tr>
						<th><label for="zmi_services">Shared mailboxes</label></th>
						<td>
							<textarea name="zmi_services" id="zmi_services" class="large-text code" rows="4" placeholder="help@example.com"><?php echo esc_textarea( trim( $svc_text ) ); ?></textarea>
							<p class="description">One address per line. A shared mailbox belongs to the business and is never a person's address.</p>
						</td>
					</tr>
					<tr>
						<th>Microsoft 365</th>
						<td><label><input type="checkbox" name="zmi_autofill" value="1" <?php checked( $autofill ); ?> /> Show "Pull aliases from Microsoft" on profiles</label>
						<p class="description">Needs the Scheduler's Microsoft app to have <code>User.Read.All</code> (application) with admin consent. Off: addresses are typed by hand.</p></td>
					</tr>
				</table>
				<?php submit_button( 'Save settings' ); ?>
			</form>

			<hr />
			<h2>Import a list of people</h2>
			<p class="description">One person per line: <code>Display Name | primary mailbox | other addresses</code>. <strong>Preview</strong> matches each line to an account by address, then by exact display name. <strong>Import</strong> writes the matched lines only; the others are reported, never guessed. Shared mailboxes go in the box above, not here.</p>
			<?php
			$pv_key = 'zmi_preview_' . get_current_user_id();
			$pv     = get_transient( $pv_key );
			if ( $pv ) {
				delete_transient( $pv_key );
				self::render_preview( (array) $pv );
			}
			?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zmi_import" />
				<?php wp_nonce_field( 'zmi_import' ); ?>
				<textarea name="zmi_roster" class="large-text code" rows="14"><?php echo esc_textarea( (string) get_option( 'zmi_roster_text', ZMI_Import::default_roster() ) ); ?></textarea>
				<p>
					<button type="submit" name="mode" value="preview" class="button">Preview matches</button>
					<button type="submit" name="mode" value="apply" class="button button-primary">Import / apply matched</button>
				</p>
			</form>

			<hr />
			<h2>Fill in everyone</h2>
			<p>Give every account that has no mailbox identity yet one from what the site already knows: its calendar mailbox and backup sign-in addresses, else its email. An identity that is set stays as it is.</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zmi_seed_all" />
				<?php wp_nonce_field( 'zmi_seed_all' ); ?>
				<?php submit_button( 'Fill in everyone', 'secondary' ); ?>
			</form>
		</div>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Denied.' );
		}
		check_admin_referer( 'zmi_save_settings' );

		update_option( ZMI_Store::OPT_DOMAINS, sanitize_text_field( wp_unslash( $_POST['zmi_domains'] ?? '' ) ) );

		$readers = array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['zmi_readers'] ?? array() ) );
		update_option( ZMI_Store::OPT_READER_ROLES, $readers ?: array( 'administrator' ) );

		$shared = self::parse_services( sanitize_textarea_field( wp_unslash( $_POST['zmi_services'] ?? '' ) ) );
		ZMI_Store::set_service_mailboxes( $shared );
		ZMI_Store::set_flag( 'autofill', ! empty( $_POST['zmi_autofill'] ) );

		$said = self::about_shared( $shared );
		self::note( trim( 'Settings saved. ' . $said ), '' === $said ? 'success' : 'warning' );
		wp_safe_redirect( add_query_arg( 'page', 'zmi-settings', admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** What an administrator should know about the shared mailboxes just saved: lines left out, and addresses that are somebody's own. */
	public static function about_shared( array $rows ): string {
		$say = array();
		foreach ( $rows as $r ) {
			$addr = ZDZ_Mailbox_Identity::normalize( (string) $r['address'] );
			if ( ! is_email( $addr ) ) {
				$say[] = sprintf( 'Left out, because it is not an email address: %s.', $r['address'] );
				continue;
			}
			$u = get_user_by( 'email', $addr );
			if ( $u instanceof WP_User ) {
				$say[] = sprintf( '%1$s is also the account email of %2$s: while it stands here, it cannot be saved as one of their own addresses.', $addr, $u->display_name );
			}
		}
		return implode( ' ', $say );
	}

	public static function handle_seed_all(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Denied.' );
		}
		check_admin_referer( 'zmi_seed_all' );
		$n = 0;
		foreach ( get_users( array( 'fields' => array( 'ID' ) ) ) as $u ) {
			ZMI_Store::seed_from_settings( (int) $u->ID );
			$n++;
		}
		self::note( 1 === $n ? 'Looked at 1 account.' : sprintf( 'Looked at %d accounts.', $n ), 'success' );
		wp_safe_redirect( add_query_arg( 'page', 'zmi-settings', admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** The import: a preview that writes nothing, or the matched lines written. */
	public static function handle_import(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Denied.' );
		}
		check_admin_referer( 'zmi_import' );
		$text = sanitize_textarea_field( (string) wp_unslash( $_POST['zmi_roster'] ?? '' ) );
		update_option( 'zmi_roster_text', $text );
		$mode = sanitize_text_field( wp_unslash( $_POST['mode'] ?? 'preview' ) );

		if ( 'apply' === $mode ) {
			$r   = ZMI_Import::apply( $text );
			$msg = sprintf( 'Lines saved: %1$d. Lines that match nobody, left out: %2$d.', (int) $r['applied'], (int) $r['skipped'] );
			if ( ! empty( $r['errors'] ) ) {
				$msg .= ' Not saved: ' . implode( ' ', array_map( 'strval', $r['errors'] ) );
			}
			self::note( $msg, empty( $r['errors'] ) ? 'success' : 'error' );
		} else {
			set_transient( 'zmi_preview_' . get_current_user_id(), ZMI_Import::preview( $text ), 180 );
		}
		wp_safe_redirect( add_query_arg( 'page', 'zmi-settings', admin_url( 'options-general.php' ) ) );
		exit;
	}

	/** The preview's table. */
	private static function render_preview( array $preview ): void {
		echo '<table class="widefat striped" style="max-width:1040px;margin:12px 0;"><thead><tr><th>Name</th><th>Primary mailbox</th><th>Aliases</th><th>Matched account</th><th>Matched by</th></tr></thead><tbody>';
		foreach ( $preview as $r ) {
			$ok   = (int) ( $r['uid'] ?? 0 ) > 0;
			$cell = $ok ? esc_html( (string) $r['user'] ) : '<span style="color:#a00;">(no match)</span>';
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( (string) ( $r['name'] ?? '' ) ),
				esc_html( (string) ( $r['primary'] ?? '' ) ),
				esc_html( implode( ', ', (array) ( $r['aliases'] ?? array() ) ) ),
				$cell, // already escaped / literal markup
				esc_html( (string) ( $r['by'] ?? '' ) )
			);
		}
		echo '</tbody></table><p class="description">Only rows with a matched account are written on Import.</p>';
	}

	// ── helpers ─────────────────────────────────────────────────────

	/** The shared mailboxes' box: one address per line; anything after a "|" is left out. */
	private static function parse_services( string $text ): array {
		$rows = array();
		foreach ( preg_split( '/\r?\n/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$rows[] = array( 'address' => trim( explode( '|', $line )[0] ) );
		}
		return $rows;
	}

	private static function split_csv( string $csv ): array {
		return array_filter( array_map( 'trim', preg_split( '/[\s,]+/', $csv ) ) );
	}

	private static function note( string $msg, string $type ): void {
		set_transient( self::NOTICE_KEY . '_' . get_current_user_id(), array( 'msg' => $msg, 'type' => $type ), 60 );
	}

	public static function flash(): void {
		$key = self::NOTICE_KEY . '_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( ! $n ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( 'error' === $n['type'] ? 'error' : 'success' ),
			esc_html( (string) $n['msg'] )
		);
	}
}
