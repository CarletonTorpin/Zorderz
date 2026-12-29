<?php
/**
 * ZIM_Admin
 *
 * WP-Admin subpage for messaging administration.
 *
 * CAPABILITIES:
 *   - manage_options OR zdz_admin role required for every surface here.
 *   - Per-action nonces (not a single page-wide nonce).
 *
 * SURFACES:
 *   Messaging (in wp-admin)
 *     └─ Channels list (slug, name, member count, type)
 *        └─ Channel detail: members + add/remove
 *     └─ Audit export (CSV)
 *
 * NOTE: the plugin's main UI lives in the inline dashboard widget, NOT here.
 * This admin page is for sysadmin-class operations the widget doesn't expose:
 *   - Bulk member management one channel at a time
 *   - Audit log export
 *   - Viewing a channel without being a member (admin-only, read-only)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Admin {

	const MENU_SLUG = 'zim-messaging';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_post_zim_admin_create_channel', array( $this, 'handle_create_channel' ) );
		add_action( 'admin_post_zim_admin_add_member',     array( $this, 'handle_add_member' ) );
		add_action( 'admin_post_zim_admin_remove_member',  array( $this, 'handle_remove_member' ) );
		add_action( 'admin_post_zim_admin_export_audit',   array( $this, 'handle_export_audit' ) );
		add_action( 'admin_post_zim_admin_reset_email_cooldown', array( $this, 'handle_reset_email_cooldown' ) );
		add_action( 'admin_post_zim_admin_video_hosts', array( $this, 'handle_video_hosts' ) );
	}

	public function register_menu() {
		add_menu_page(
			__( 'Messaging', 'zorderz' ),
			__( 'Messaging', 'zorderz' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_channels_page' ),
			'dashicons-format-chat',
			58
		);
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Channels', 'zorderz' ),
			__( 'Channels', 'zorderz' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render_channels_page' )
		);
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Audit log', 'zorderz' ),
			__( 'Audit log', 'zorderz' ),
			'manage_options',
			self::MENU_SLUG . '-audit',
			array( $this, 'render_audit_page' )
		);
	}

	// ─────────────────────────────────────────────────────────────
	// Channel list / detail
	// ─────────────────────────────────────────────────────────────

	public function render_channels_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}

		$detail_id = isset( $_GET['conversation_id'] ) ? absint( $_GET['conversation_id'] ) : 0;
		if ( $detail_id > 0 ) {
			$this->render_channel_detail( $detail_id );
			return;
		}

		global $wpdb;
		$rows = $wpdb->get_results(
			"SELECT c.id, c.slug, c.name, c.is_private, c.is_announcements, c.created_at,
			        (SELECT COUNT(*) FROM {$wpdb->prefix}zim_members m WHERE m.conversation_id = c.id) AS member_count
			   FROM {$wpdb->prefix}zim_conversations c
			  WHERE c.kind = 'channel'
			  ORDER BY c.is_announcements DESC, c.name ASC",
			ARRAY_A
		);

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Messaging: Channels', 'zorderz' ); ?></h1>

			<?php self::render_notice(); ?>

			<div class="card" style="max-width:none;margin:1em 0;padding:.5em 1em;">
				<h2 style="margin-top:.6em;"><?php esc_html_e( 'Emails about a direct message', 'zorderz' ); ?></h2>
				<p style="max-width:60em;">
					<?php esc_html_e( 'For a direct message one email goes at most every 30 minutes for each conversation, so that a quick back and forth does not fill the inbox. When you are testing, that also holds back the next email you wait for. Press the button, and the next message is emailed at once.', 'zorderz' ); ?>
				</p>
				<p style="max-width:60em;"><?php echo esc_html( self::answers_by_email() ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="zim_admin_reset_email_cooldown">
					<?php wp_nonce_field( 'zim_admin_reset_email_cooldown', '_zim_nonce' ); ?>
					<?php submit_button( __( 'Email the next message at once', 'zorderz' ), 'secondary', 'submit', false ); ?>
				</form>
			</div>

			<?php ZIM_Videos::render_choice(); ?>

			<h2><?php esc_html_e( 'Create channel', 'zorderz' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:1.5em;">
				<input type="hidden" name="action" value="zim_admin_create_channel">
				<?php wp_nonce_field( 'zim_admin_create_channel', '_zim_nonce' ); ?>
				<table class="form-table"><tbody>
				<tr>
					<th scope="row"><label for="zim-slug"><?php esc_html_e( 'Name', 'zorderz' ); ?></label></th>
					<td><input name="slug" id="zim-slug" type="text" class="regular-text" placeholder="q4-planning" required>
						<p class="description"><?php esc_html_e( 'Small letters, numbers, and hyphens. Anything else is changed to fit.', 'zorderz' ); ?></p></td>
				</tr>
				<tr>
					<th scope="row"><label for="zim-desc"><?php esc_html_e( 'Description', 'zorderz' ); ?></label></th>
					<td><input name="description" id="zim-desc" type="text" class="regular-text"></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Private', 'zorderz' ); ?></th>
					<td><label><input name="is_private" type="checkbox" value="1"> <?php esc_html_e( 'Invite-only', 'zorderz' ); ?></label></td>
				</tr>
				</tbody></table>
				<?php submit_button( __( 'Create channel', 'zorderz' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Existing channels', 'zorderz' ); ?></h2>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Channel', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Type', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Members', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Created', 'zorderz' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php if ( empty( $rows ) ) : ?>
					<tr><td colspan="5"><em><?php esc_html_e( 'No channels yet.', 'zorderz' ); ?></em></td></tr>
				<?php else : foreach ( $rows as $r ) :
					$badges = array();
					if ( $r['is_announcements'] ) { $badges[] = __( 'announcements', 'zorderz' ); }
					if ( $r['is_private'] )       { $badges[] = __( 'private', 'zorderz' ); }
					$type = $badges ? implode( ', ', $badges ) : __( 'public', 'zorderz' );
					$detail_url = add_query_arg( array(
						'page' => self::MENU_SLUG,
						'conversation_id' => (int) $r['id'],
					), admin_url( 'admin.php' ) );
				?>
					<tr>
						<td><strong><?php echo esc_html( $r['name'] ); ?></strong><?php if ( ltrim( (string) $r['name'], '#' ) !== (string) $r['slug'] ) : ?> <code>#<?php echo esc_html( $r['slug'] ); ?></code><?php endif; ?></td>
						<td><?php echo esc_html( $type ); ?></td>
						<td><?php echo (int) $r['member_count']; ?></td>
						<td><?php echo esc_html( get_date_from_gmt( $r['created_at'], (string) get_option( 'date_format' ) ) ); ?></td>
						<td><a class="button" href="<?php echo esc_url( $detail_url ); ?>"><?php esc_html_e( 'Manage', 'zorderz' ); ?></a></td>
					</tr>
				<?php endforeach; endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/** Can such an email be answered? If not, why, and what to do. */
	private static function answers_by_email() {
		switch ( class_exists( 'ZIM_Email_Reply' ) ? ZIM_Email_Reply::state() : 'off' ) {
			case 'on':
				return __( 'Answers by email are on: whoever answers such an email answers in the conversation.', 'zorderz' );
			case 'no_mailbox':
				return __( 'Answers by email are off, because there is no mailbox for them. They use the mailbox of Email-In, under Knowledge Vault.', 'zorderz' );
			case 'too_long':
				return __( 'Answers by email are off: the name of the Email-In mailbox is too long. The address of an answer is made of it, and may have 64 characters before the @. A name of up to 25 characters works.', 'zorderz' );
			case 'not_read':
				return __( 'Answers by email are off for now, because the Email-In mailbox was not read in the last hour. Look under Knowledge Vault, Email-In. They come back by themselves.', 'zorderz' );
			default:
				return __( 'Answers by email are off.', 'zorderz' );
		}
	}

	/** What the last button did, or why it did nothing. */
	private static function render_notice() {
		$notice = isset( $_GET['zim_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['zim_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- words to show, escaped below
		if ( '' !== $notice ) {
			echo '<div class="notice ' . ( empty( $_GET['zim_bad'] ) ? 'notice-success' : 'notice-error' ) . ' is-dismissible"><p>' . esc_html( $notice ) . '</p></div>'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- as above
		}
	}

	private function render_channel_detail( $conversation_id ) {
		global $wpdb;
		$conv = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, kind, slug, name, is_private, is_announcements
			   FROM {$wpdb->prefix}zim_conversations WHERE id = %d",
			$conversation_id
		) );
		if ( ! $conv || 'channel' !== $conv->kind ) {
			echo '<div class="wrap"><h1>' . esc_html__( 'Channel not found.', 'zorderz' ) . '</h1></div>';
			return;
		}

		$members = ZIM_Channels::list_members( $conversation_id );

		$back_url = add_query_arg( array( 'page' => self::MENU_SLUG ), admin_url( 'admin.php' ) );
		?>
		<div class="wrap">
			<h1>
				<?php echo esc_html( $conv->name ); ?>
				<a class="page-title-action" href="<?php echo esc_url( $back_url ); ?>">← <?php esc_html_e( 'Back', 'zorderz' ); ?></a>
			</h1>

			<?php self::render_notice(); ?>

			<h2><?php esc_html_e( 'Members', 'zorderz' ); ?> (<?php echo count( $members ); ?>)</h2>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'User', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Login', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Role', 'zorderz' ); ?></th>
					<th><?php esc_html_e( 'Joined', 'zorderz' ); ?></th>
					<th></th>
				</tr></thead>
				<tbody>
				<?php foreach ( $members as $m ) : ?>
					<tr>
						<td><?php echo esc_html( $m['display_name'] ); ?></td>
						<td><code><?php echo esc_html( $m['user_login'] ); ?></code></td>
						<td><?php echo esc_html( $m['role'] ); ?></td>
						<td><?php echo esc_html( get_date_from_gmt( $m['joined_at'], (string) get_option( 'date_format' ) ) ); ?></td>
						<td>
							<?php if ( empty( $conv->is_announcements ) ) :
								// Don't allow removing admins from #announcements via this UI.
							?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<input type="hidden" name="action" value="zim_admin_remove_member">
								<input type="hidden" name="conversation_id" value="<?php echo (int) $conversation_id; ?>">
								<input type="hidden" name="user_id" value="<?php echo (int) $m['user_id']; ?>">
								<?php wp_nonce_field( 'zim_admin_remove_member_' . $conversation_id . '_' . $m['user_id'], '_zim_nonce' ); ?>
								<button type="submit" class="button-link-delete" onclick="return confirm('<?php echo esc_js( __( 'Remove this member?', 'zorderz' ) ); ?>');">
									<?php esc_html_e( 'Remove', 'zorderz' ); ?>
								</button>
							</form>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>

			<h2 style="margin-top:2em;"><?php esc_html_e( 'Add member', 'zorderz' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zim_admin_add_member">
				<input type="hidden" name="conversation_id" value="<?php echo (int) $conversation_id; ?>">
				<?php wp_nonce_field( 'zim_admin_add_member_' . $conversation_id, '_zim_nonce' ); ?>
				<?php
				$candidates = get_users( array(
					'fields' => array( 'ID', 'user_login', 'display_name' ),
					'number' => 200,
				) );
				?>
				<select name="user_id" required style="min-width:22em;">
					<option value=""><?php esc_html_e( 'Select a user', 'zorderz' ); ?></option>
					<?php foreach ( $candidates as $u ) : ?>
						<option value="<?php echo (int) $u->ID; ?>"><?php echo esc_html( $u->display_name ); ?> (<?php echo esc_html( $u->user_login ); ?>)</option>
					<?php endforeach; ?>
				</select>
				<select name="role">
					<option value="member"><?php esc_html_e( 'Member', 'zorderz' ); ?></option>
					<option value="admin"><?php esc_html_e( 'Channel admin', 'zorderz' ); ?></option>
				</select>
				<?php submit_button( __( 'Add', 'zorderz' ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────
	// Audit page
	// ─────────────────────────────────────────────────────────────

	public function render_audit_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Messaging: Audit log export', 'zorderz' ); ?></h1>
			<p><?php esc_html_e( 'Exports admin actions (channel creation, member changes, force-deletes) as CSV. Regular message traffic is not logged (intentional: too voluminous to be useful).', 'zorderz' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zim_admin_export_audit">
				<?php wp_nonce_field( 'zim_admin_export_audit', '_zim_nonce' ); ?>
				<?php submit_button( __( 'Download CSV', 'zorderz' ) ); ?>
			</form>
			<?php if ( ! class_exists( 'ZDZ_Admin_Dashboard' ) ) : ?>
				<p><em><?php esc_html_e( 'This site keeps no audit log, so the export will be empty.', 'zorderz' ); ?></em></p>
			<?php endif; ?>
		</div>
		<?php
	}

	// ─────────────────────────────────────────────────────────────
	// admin-post handlers
	// ─────────────────────────────────────────────────────────────

	public function handle_create_channel() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		check_admin_referer( 'zim_admin_create_channel', '_zim_nonce' );

		$slug = sanitize_title( wp_unslash( $_POST['slug'] ?? '' ) );
		if ( '' === $slug ) {
			wp_safe_redirect( $this->back_url( __( 'Type a name for the channel first.', 'zorderz' ), 0, true ) );
			exit;
		}
		$id = ZIM_Channels::create( array(
			'slug'        => $slug,
			'name'        => '#' . $slug,
			'description' => sanitize_text_field( wp_unslash( $_POST['description'] ?? '' ) ),
			'is_private'  => ! empty( $_POST['is_private'] ) ? 1 : 0,
			'created_by'  => get_current_user_id(),
		) );
		if ( $id <= 0 ) {
			wp_safe_redirect( $this->back_url( __( 'The channel was not made. There may be one of this name already.', 'zorderz' ), 0, true ) );
			exit;
		}
		wp_safe_redirect( $this->back_url( __( 'The channel is there.', 'zorderz' ) ) );
		exit;
	}

	public function handle_add_member() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		$conv_id = isset( $_POST['conversation_id'] ) ? absint( $_POST['conversation_id'] ) : 0;
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		$role    = ( ( $_POST['role'] ?? 'member' ) === 'admin' ) ? 'admin' : 'member';
		check_admin_referer( 'zim_admin_add_member_' . $conv_id, '_zim_nonce' );

		if ( $conv_id <= 0 || $user_id <= 0 ) {
			wp_safe_redirect( $this->back_url( __( 'Choose a person first.', 'zorderz' ), $conv_id, true ) );
			exit;
		}
		if ( ! zim_user_has_access( $user_id ) ) {
			wp_safe_redirect( $this->back_url( __( 'This person has no access to the app, so they cannot be in a channel. Give it to them in User Management.', 'zorderz' ), $conv_id, true ) );
			exit;
		}
		ZIM_Channels::add_member( $conv_id, $user_id, $role );
		wp_safe_redirect( $this->back_url( __( 'Added.', 'zorderz' ), $conv_id ) );
		exit;
	}

	public function handle_remove_member() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		$conv_id = isset( $_POST['conversation_id'] ) ? absint( $_POST['conversation_id'] ) : 0;
		$user_id = isset( $_POST['user_id'] ) ? absint( $_POST['user_id'] ) : 0;
		check_admin_referer( 'zim_admin_remove_member_' . $conv_id . '_' . $user_id, '_zim_nonce' );

		if ( $conv_id > 0 && $user_id > 0 ) {
			ZIM_Channels::remove_member( $conv_id, $user_id );
		}
		wp_safe_redirect( $this->back_url( __( 'Removed.', 'zorderz' ), $conv_id ) );
		exit;
	}

	public function handle_export_audit() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		check_admin_referer( 'zim_admin_export_audit', '_zim_nonce' );

		$rows = self::audit_rows();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=zim-audit-' . gmdate( 'Ymd-His' ) . '.csv' );
		$out = fopen( 'php://output', 'w' );
		ZDZ_Csv::put( $out, array( 'timestamp_utc', 'user_id', 'action', 'detail', 'meta_json' ) );
		foreach ( $rows as $row ) {
			ZDZ_Csv::put( $out, $row );
		}
		fclose( $out );
		exit;
	}

	/**
	 * This app's rows of the theme's audit log (wp_zdz_audit_log), newest first, read directly: the class that writes it
	 * (log_action()) has no reader of its own.
	 *
	 * @return array[] each: when (UTC), who (a user's number), what, the words, the details as JSON
	 */
	public static function audit_rows() {
		global $wpdb;
		$table = $wpdb->prefix . 'zdz_audit_log';
		// Is the table there? The answer is its name.
		if ( ! class_exists( 'ZDZ_Admin_Dashboard' ) || null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			return array();
		}
		$entries = $wpdb->get_results( $wpdb->prepare(
			"SELECT UNIX_TIMESTAMP(created_at) AS ts, user_id, action_type, action_detail, meta_json
			   FROM {$table}
			  WHERE app_id = %s
			  ORDER BY created_at DESC
			  LIMIT 10000",
			'zdz-internal-messaging'
		), ARRAY_A );
		return array_map( static function ( $e ) {
			return array(
				gmdate( 'Y-m-d H:i:s', (int) ( $e['ts'] ?? 0 ) ),   // created_at is the database's own clock
				(int) ( $e['user_id'] ?? 0 ),
				(string) ( $e['action_type'] ?? '' ),
				(string) ( $e['action_detail'] ?? '' ),
				(string) ( $e['meta_json'] ?? '' ),
			);
		}, is_array( $entries ) ? $entries : array() );
	}

	/**
	 * Clear the per-(user, conversation) DM-email cooldown stamps so the
	 * next DM emails the recipient immediately: for somebody testing the
	 * round-trip with repeated DMs, which the cooldown would hold back.
	 *
	 * Deletes every zim_last_email_convo_* user_meta row (all users). Admin-only,
	 * nonce-protected. Purely a reset — it sends nothing itself.
	 */
	public function handle_reset_email_cooldown() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		check_admin_referer( 'zim_admin_reset_email_cooldown', '_zim_nonce' );

		global $wpdb;
		// META_LAST_EMAIL_PREFIX = 'zim_last_email_convo_'
		$prefix  = ZIM_Notifications::META_LAST_EMAIL_PREFIX;
		$deleted = (int) $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
			$wpdb->esc_like( $prefix ) . '%'
		) );

		if ( function_exists( 'wp_cache_flush' ) ) {
			// user_meta is cached per-user; blow it away so the cleared stamps
			// don't linger in object cache for the rest of the request cycle.
			wp_cache_flush();
		}

		wp_safe_redirect( $this->back_url(
			sprintf(
				/* translators: %d = number of cooldown stamps cleared */
				__( 'Done, for %d conversations and people. The next direct message is emailed at once.', 'zorderz' ),
				$deleted
			)
		) );
		exit;
	}

	/** Which video sites play in a message (ZIM_Videos). */
	public function handle_video_hosts() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'zorderz' ) );
		}
		check_admin_referer( 'zim_admin_video_hosts', '_zim_nonce' );
		$keys = isset( $_POST['video_hosts'] ) && is_array( $_POST['video_hosts'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['video_hosts'] ) ) : array();
		ZIM_Videos::choose( $keys );
		wp_safe_redirect( $this->back_url( __( 'Saved.', 'zorderz' ) ) );
		exit;
	}

	private function back_url( $notice = '', $conversation_id = 0, $bad = false ) {
		$args = array( 'page' => self::MENU_SLUG );
		if ( $conversation_id > 0 ) {
			$args['conversation_id'] = (int) $conversation_id;
		}
		if ( $notice ) {
			$args['zim_notice'] = rawurlencode( $notice );
			if ( $bad ) {
				$args['zim_bad'] = 1;
			}
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}
}
