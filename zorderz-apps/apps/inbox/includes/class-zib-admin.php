<?php
/**
 * ZIB_Admin — Settings → Zorderz Inbox (admin only).
 *
 * Where an admin pastes the Entra delegated-app credentials (tenant id, client
 * id, client secret) and flips the master feature flag. The secret is
 * write-only from here: the field shows only whether one is on file, never the
 * value. Also shows the exact redirect URI to register in Entra, and a
 * STATUS-ONLY roster (who has connected, their mode, whether they opted into
 * admin search), never anyone's mail. "Folders": whether every folder is read,
 * and which there are. At its foot: who read whose mailbox (the access log).
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Admin {

	public static function register(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_zib_save_settings', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_zib_toggle_read', array( __CLASS__, 'handle_toggle_read' ) );
		add_action( 'admin_post_zib_folders', array( __CLASS__, 'handle_folders' ) );
	}

	/** Is $svc managed on Zorderz → Credentials? */
	public static function cred_managed( string $svc ): bool {
		return class_exists( 'ZDZ_Core_Credentials' )
			&& is_callable( array( 'ZDZ_Core_Credentials', 'is_app' ) )
			&& is_callable( array( 'ZDZ_Core_Credentials', 'engaged' ) )
			&& ZDZ_Core_Credentials::engaged( $svc );
	}

	/** A form that hid $svc's fields says so; its submit must not write them (a stale form never overwrites managed credentials). */
	public static function managed_posted( string $svc ): bool {
		return isset( $_POST['zdz_cred_managed'] ) && is_array( $_POST['zdz_cred_managed'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only save() calls this, after check_admin_referer( 'zib_save_settings' ); it can only hold a write back
			&& ! empty( $_POST['zdz_cred_managed'][ $svc ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only save() calls this, after check_admin_referer( 'zib_save_settings' ); it can only hold a write back
	}

	public static function menu(): void {
		add_options_page( __( 'Zorderz Inbox', 'zorderz' ), __( 'Zorderz Inbox', 'zorderz' ), 'manage_options', 'zib-settings', array( __CLASS__, 'render' ) );
	}

	/**
	 * Admin flips a staff mailbox's read gate (the "admin controls the gate" control).
	 * manage_options only; nonce-checked; delegates to the Gatekeeper (which logs it), then
	 * returns to the settings page focused on that mailbox.
	 */
	public static function handle_toggle_read(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zib_toggle_read' );
		$subject = absint( $_POST['owner_user_id'] ?? 0 );
		$enable  = isset( $_POST['enable'] ) && '1' === (string) wp_unslash( $_POST['enable'] );
		if ( $subject > 0 && class_exists( 'ZIB_Gatekeeper' ) ) {
			ZIB_Gatekeeper::admin_set_read( get_current_user_id(), $subject, $enable );
		}
		wp_safe_redirect( add_query_arg(
			array( 'page' => 'zib-settings', 'zib_read_uid' => $subject, 'gate' => $enable ? 'on' : 'off' ),
			admin_url( 'options-general.php' )
		) );
		exit;
	}

	/**
	 * The admin's read panel: when ?zib_read_uid=<staff user> is set, runs an alias-aware
	 * admin_search (optionally filtered by ?zib_read_q) through the Gatekeeper and prints the
	 * results (SUMMARIES only — every hit is logged). The Gatekeeper enforces the per-mailbox
	 * gate, so a mailbox whose gate is off shows a notice here, never its mail.
	 */
	public static function render_read_panel(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$uid = absint( $_GET['zib_read_uid'] ?? 0 );
		if ( $uid <= 0 ) {
			return;
		}
		$q   = isset( $_GET['zib_read_q'] ) ? sanitize_text_field( wp_unslash( $_GET['zib_read_q'] ) ) : '';
		$u   = get_userdata( $uid );
		$who = $u ? $u->display_name : ( '#' . $uid );
		$res = class_exists( 'ZIB_Gatekeeper' )
			? ZIB_Gatekeeper::admin_search( get_current_user_id(), $uid, $q, 40, 0 )
			: array( 'ok' => false, 'results' => array() );
		/* translators: %s: a person's name */
		echo '<hr /><h3>' . esc_html( sprintf( __( 'Reading: %s', 'zorderz' ), $who ) ) . '</h3>';
		if ( empty( $res['ok'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This mailbox is not open to administrators. Turn its gate On in the table above first.', 'zorderz' ) . '</p></div>';
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'options-general.php' ) ) . '" style="margin:8px 0;">';
		echo '<input type="hidden" name="page" value="zib-settings" />';
		echo '<input type="hidden" name="zib_read_uid" value="' . esc_attr( $uid ) . '" />';
		echo '<input type="search" name="zib_read_q" value="' . esc_attr( $q ) . '" class="regular-text" placeholder="' . esc_attr__( 'Search this mailbox (blank = most recent)', 'zorderz' ) . '" /> ';
		submit_button( __( 'Search', 'zorderz' ), 'secondary', '', false );
		echo '</form>';
		$rows = (array) $res['results'];
		if ( empty( $rows ) ) {
			echo '<p><em>' . esc_html( '' !== $q ? __( 'No messages match that search.', 'zorderz' ) : __( 'No messages.', 'zorderz' ) ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Date', 'zorderz' ), __( 'In or out', 'zorderz' ), __( 'From', 'zorderz' ), __( 'Subject', 'zorderz' ), __( 'Preview', 'zorderz' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$ways = array( 'in' => __( 'in', 'zorderz' ), 'out' => __( 'out', 'zorderz' ), 'draft' => __( 'draft', 'zorderz' ) );
		foreach ( $rows as $m ) {
			echo '<tr>';
			echo '<td>' . esc_html( empty( $m['received_at'] ) ? '' : get_date_from_gmt( (string) $m['received_at'] ) ) . '</td>';
			echo '<td>' . esc_html( $ways[ (string) ( $m['direction'] ?? '' ) ] ?? (string) ( $m['direction'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $m['from'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $m['subject'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) ( $m['snippet'] ?? '' ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description">' . esc_html__( 'Every row shown here is recorded in the access log (who, which mailbox, when). Summaries only.', 'zorderz' ) . '</p>';
	}

	/** The buttons under "Folders". Every one of them is an administrator's, behind one nonce. */
	public static function handle_folders(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zib_folders' );
		$do   = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
		$said = array();
		if ( 'names' === $do ) {
			$raw = isset( $_POST['left_out'] ) ? sanitize_textarea_field( wp_unslash( $_POST['left_out'] ) ) : '';
			ZIB_Folders::set_left_out( (array) preg_split( '/\R/u', $raw ) );
			$said = array( 'zib_did' => 'names' );
		} elseif ( 'look' === $do ) {
			$r    = ZIB_Folders::discover_all();
			$said = array( 'zib_did' => $r['failed'] ? 'look-failed' : 'looked', 'zib_n' => $r['failed'] ? $r['failed'] : $r['mailboxes'] );
		} elseif ( 'every' === $do || 'two' === $do ) {
			$r    = ZIB_Ingest::rebuild( 'every' === $do );
			$said = array( 'zib_did' => $r['ok'] ? $do : $r['error'], 'zib_n' => $r['accounts'] );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'zib-settings' ) + $said, admin_url( 'options-general.php' ) ) . '#zib-folders' );
		exit;
	}

	/** What the last press of one of these buttons did: [ good, sentence ], or null. */
	private static function folders_said(): ?array {
		$n    = absint( $_GET['zib_n'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which sentence to show, nothing is changed
		$did  = sanitize_key( wp_unslash( $_GET['zib_did'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which sentence to show, nothing is changed
		$says = array(
			'names'       => array( true, __( 'Saved. It takes effect within a few minutes.', 'zorderz' ) ),
			/* translators: %d: how many mailboxes */
			'looked'      => array( true, sprintf( _n( 'The folders of %d mailbox are read.', 'The folders of %d mailboxes are read.', $n, 'zorderz' ), $n ) ),
			/* translators: %d: how many mailboxes */
			'look-failed' => array( false, sprintf( _n( 'The folders of %d mailbox could not be read. Try again in a few minutes.', 'The folders of %d mailboxes could not be read. Try again in a few minutes.', $n, 'zorderz' ), $n ) ),
			'every'       => array( true, __( 'Every folder is read from now on. The index is empty and fills again over the next hours.', 'zorderz' ) ),
			'two'         => array( true, __( 'Only Inbox and Sent are read from now on. The index is empty and fills again over the next hours.', 'zorderz' ) ),
			'busy'        => array( false, __( 'Mailboxes are being read just now. Nothing was changed. Try again in a minute.', 'zorderz' ) ),
			'tables'      => array( false, __( 'The database could not be made ready, so only Inbox and Sent are read, as before. The index fills again. Try once more later.', 'zorderz' ) ),
		);
		return $says[ $did ] ?? null;
	}

	/**
	 * Folders: whether every folder is read, which folders each mailbox has, how far each was read, and the names left out. Names
	 * and numbers only, never mail.
	 */
	public static function render_folders( array $roster ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$on     = ZIB_Folders::on();
		$button = static function ( string $do, string $label, string $kind, string $ask = '' ): void {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0;"' . ( '' !== $ask ? ' onsubmit="return confirm(' . esc_attr( (string) wp_json_encode( $ask ) ) . ');"' : '' ) . '>';
			echo '<input type="hidden" name="action" value="zib_folders" /><input type="hidden" name="do" value="' . esc_attr( $do ) . '" />';
			wp_nonce_field( 'zib_folders' );
			submit_button( $label, $kind, '', false );
			echo '</form>';
		};
		$fresh = __( 'The index of every mailbox is emptied and read anew, which can take hours. Until then searches and the chat find less. Nothing in the mailboxes changes.', 'zorderz' );

		echo '<h2 id="zib-folders">' . esc_html__( 'Folders', 'zorderz' ) . '</h2>';
		$said = self::folders_said();
		if ( $said ) {
			echo '<div class="notice ' . ( $said[0] ? 'notice-success' : 'notice-error' ) . ' inline"><p>' . esc_html( $said[1] ) . '</p></div>';
		}
		echo '<p><strong>' . esc_html( $on ? __( 'Every folder is read.', 'zorderz' ) : __( 'Only Inbox and Sent are read.', 'zorderz' ) ) . '</strong> ';
		echo esc_html( $on
			? __( 'An email that is archived or filed stays findable, the Email app lists the folders, and an email can be moved to any of them. Junk and Deleted Items are read too.', 'zorderz' )
			: __( 'An email that is archived, filed, or deleted leaves the app, and searches and the chat no longer find it. Reading every folder keeps it findable, lists the folders in the Email app, and lets a person move an email to any of them. Drafts, Junk, and Deleted Items are read too then.', 'zorderz' ) ) . '</p>';
		if ( $on ) {
			$button( 'every', __( 'Read everything anew', 'zorderz' ), 'secondary', __( 'Read everything anew?', 'zorderz' ) . ' ' . $fresh );
			$button( 'two', __( 'Only Inbox and Sent again', 'zorderz' ), 'secondary', __( 'Read only Inbox and Sent again?', 'zorderz' ) . ' ' . $fresh );
		} else {
			$button( 'every', __( 'Read every folder', 'zorderz' ), 'primary', __( 'Read every folder?', 'zorderz' ) . ' ' . $fresh );
		}
		$button( 'look', __( 'Look for folders now', 'zorderz' ), 'secondary' );

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:8px 0 16px;"><input type="hidden" name="action" value="zib_folders" /><input type="hidden" name="do" value="names" />';
		wp_nonce_field( 'zib_folders' );
		echo '<p><label for="zib_left_out"><strong>' . esc_html__( 'Folders to leave out', 'zorderz' ) . '</strong></label></p>';
		echo '<textarea name="left_out" id="zib_left_out" rows="3" class="regular-text" style="max-width:100%;">' . esc_textarea( implode( "\n", ZIB_Folders::left_out() ) ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'One name a line, as it stands in the mailbox. In every mailbox a folder of this name is not read, nor is what lies inside it. Inbox and Sent are always read; the mail program\'s own folders (Outbox, Sync Issues, Recoverable Items) never are.', 'zorderz' ) . '</p>';
		submit_button( __( 'Save names', 'zorderz' ), 'secondary', '', false );
		echo '</form>';

		$states = array( 'done' => __( 'read', 'zorderz' ), 'running' => __( 'being read', 'zorderz' ) );
		foreach ( $roster as $r ) {
			$folders = ZIB_Folders::of_owner( (int) $r['user_id'] );
			if ( ! $folders ) {
				continue;
			}
			$read = count( array_filter( array_column( $folders, 'tracked' ) ) );
			/* translators: 1: a person, 2: how many folders are read, 3: how many are left out */
			echo '<details style="margin:0 0 8px;"><summary>' . esc_html( sprintf( __( '%1$s: %2$d folders to read, %3$d left out', 'zorderz' ), $r['user'], $read, count( $folders ) - $read ) ) . '</summary>';
			echo '<table class="widefat striped"><thead><tr>';
			foreach ( array( __( 'Folder', 'zorderz' ), __( 'Messages in it', 'zorderz' ), __( 'In the index', 'zorderz' ), __( 'State', 'zorderz' ) ) as $head ) {
				echo '<th scope="col">' . esc_html( $head ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $folders as $f ) {
				$state = __( 'left out', 'zorderz' );
				if ( $f['tracked'] ) {
					$state = $on ? ( $states[ $f['state'] ] ?? __( 'waiting', 'zorderz' ) ) : __( 'will be read', 'zorderz' );
				} elseif ( 'system:removed' === $f['reason'] ) {
					$state = __( 'no longer there', 'zorderz' );
				}
				echo '<tr><td>' . esc_html( $f['name'] ) . '</td><td>' . (int) $f['items'] . '</td><td>' . ( $f['tracked'] && $on ? (int) $f['indexed'] : '' ) . '</td><td>' . esc_html( $state ) . '</td></tr>';
			}
			echo '</tbody></table></details>';
		}
	}

	/**
	 * The access log: first who read a mailbox that is not theirs, and who opened or closed one to administrators; every
	 * entry, people's own reads included, behind a link.
	 */
	public static function render_access_log(): void {
		if ( ! current_user_can( 'manage_options' ) || ! class_exists( 'ZIB_Gatekeeper' ) ) {
			return;
		}
		$all  = isset( $_GET['zib_log'] ) && 'all' === sanitize_key( wp_unslash( $_GET['zib_log'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- which rows to show, nothing is changed
		$log  = ZIB_Gatekeeper::access_log_recent( get_current_user_id(), ! $all );
		$page = admin_url( 'options-general.php?page=zib-settings' );

		echo '<h2 id="zib-log">' . esc_html__( 'Access log', 'zorderz' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Who read whose mailbox, when, and how many results they got, the newest 200. No search words and no mail are kept here.', 'zorderz' ) . '</p>';
		echo '<p><a class="button' . ( $all ? '' : ' button-primary' ) . '" href="' . esc_url( $page . '#zib-log' ) . '">' . esc_html__( 'Other people\'s mailboxes', 'zorderz' ) . '</a> ';
		echo '<a class="button' . ( $all ? ' button-primary' : '' ) . '" href="' . esc_url( $page . '&zib_log=all#zib-log' ) . '">' . esc_html__( 'Everything', 'zorderz' ) . '</a></p>';
		if ( ! $log['ok'] ) {
			echo '<p><em>' . esc_html__( 'The log could not be read. Reload the page.', 'zorderz' ) . '</em></p>';
			return;
		}
		if ( ! $log['rows'] ) {
			echo '<p><em>' . esc_html( $all ? __( 'Nothing yet.', 'zorderz' ) : __( 'Nobody has read another person\'s mailbox.', 'zorderz' ) ) . '</em></p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'When', 'zorderz' ), __( 'Who', 'zorderz' ), __( 'Whose mailbox', 'zorderz' ), __( 'What', 'zorderz' ), __( 'Results', 'zorderz' ) ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $log['rows'] as $r ) {
			$what = $r['denied'] ? $r['what'] . ' (' . __( 'refused', 'zorderz' ) . ')' : $r['what'];
			echo '<tr><td>' . esc_html( $r['ts'] ) . '</td><td>' . esc_html( $r['actor'] ) . '</td><td>' . ( $r['other'] ? '<strong>' . esc_html( $r['subject'] ) . '</strong>' : esc_html( $r['subject'] ) ) . '</td>';
			echo '<td>' . esc_html( $what ) . '</td><td>' . ( $r['count'] > 0 ? (int) $r['count'] : '' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zib_save_settings' );

		// While the Inbox app is managed on Zorderz → Credentials
		// (or this form said it hid those fields) tenant id / client id / secret are not written.
		$cred_locked = self::cred_managed( 'ms_inbox' ) || self::managed_posted( 'ms_inbox' );

		if ( ! $cred_locked ) {
			ZIB_Settings::update_config( array(
				'tenant_id' => sanitize_text_field( wp_unslash( $_POST['tenant_id'] ?? '' ) ),
				'client_id' => sanitize_text_field( wp_unslash( $_POST['client_id'] ?? '' ) ),
			) );
		}

		if ( isset( $_POST['internal_domains'] ) ) {
			ZIB_Settings::set_internal_domains( sanitize_textarea_field( wp_unslash( $_POST['internal_domains'] ) ) );
		}

		// Secret: only overwrite when a non-empty value is submitted (blank =
		// leave unchanged). A literal "-" clears it.
		$secret = $cred_locked ? '' : sanitize_text_field( wp_unslash( $_POST['client_secret'] ?? '' ) );
		if ( '-' === trim( $secret ) ) {
			ZIB_Settings::set_secret( '' );
		} elseif ( '' !== trim( $secret ) ) {
			ZIB_Settings::set_secret( trim( $secret ) );
		}

		update_option( ZIB_Settings::OPT_FLAG, isset( $_POST['zib_enabled'] ) ? 'yes' : 'no' );
		update_option( ZIB_Settings::OPT_INGEST, isset( $_POST['zib_ingest'] ) ? 'yes' : 'no' );
		update_option( ZIB_Settings::OPT_ENRICH, isset( $_POST['zib_enrich'] ) ? 'yes' : 'no' );
		update_option( ZIB_Settings::OPT_WRITE, isset( $_POST['zib_write'] ) ? 'yes' : 'no' );
		$months = ZIB_Settings::months_or_none( sanitize_text_field( wp_unslash( $_POST['zib_history_months'] ?? '' ) ) );
		if ( $months ) { // anything else leaves it as it is
			update_option( ZIB_Settings::OPT_MONTHS, $months );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => 'zib-settings', 'updated' => '1' ), admin_url( 'options-general.php' ) ) );
		exit;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cfg     = ZIB_Settings::config();
		$has_sec = ZIB_Settings::has_secret();
		$on      = ZIB_Settings::feature_enabled();
		$flag    = ( 'yes' === get_option( ZIB_Settings::OPT_FLAG, 'no' ) );
		$ingest  = ( 'yes' === get_option( ZIB_Settings::OPT_INGEST, 'no' ) );
		$enrich  = ( 'yes' === get_option( ZIB_Settings::OPT_ENRICH, 'no' ) );
		$write   = ( 'yes' === get_option( ZIB_Settings::OPT_WRITE, 'no' ) );
		$redir   = ZIB_OAuth::redirect_uri();
		$domains = implode( ', ', ZIB_Settings::internal_domains() );
		$roster  = ZIB_Connections::roster();
		$managed = self::cred_managed( 'ms_inbox' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Zorderz Inbox: everybody\'s own mailbox (Microsoft 365)', 'zorderz' ); ?></h1>

			<p><strong><?php esc_html_e( 'Status:', 'zorderz' ); ?></strong>
				<span style="color:<?php echo $on ? '#047857' : '#a00'; ?>">● <?php echo esc_html( $on ? __( 'Live', 'zorderz' ) : __( 'Off', 'zorderz' ) ); ?></span>
				· <?php echo esc_html( $has_sec ? __( 'secret on file', 'zorderz' ) : __( 'no secret yet', 'zorderz' ) ); ?>
			</p>

			<h2><?php esc_html_e( 'Entra (Azure) delegated app', 'zorderz' ); ?></h2>
			<p><?php echo wp_kses_post( __( 'Register a <strong>single-tenant</strong> app with delegated permission <code>Mail.Read</code> (plus <code>User.Read</code>, <code>offline_access</code>, <code>openid</code>, <code>profile</code>, <code>email</code>). If you enable sending and triage below, also add <code>Mail.Send</code> and <code>Mail.ReadWrite</code>. Add this <strong>exact</strong> redirect URI (Web platform):', 'zorderz' ) ); ?></p>
			<p><code style="user-select:all;background:#f6f7f7;padding:6px 10px;display:inline-block;"><?php echo esc_html( $redir ); ?></code></p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="zib_save_settings" />
				<?php wp_nonce_field( 'zib_save_settings' ); ?>
				<table class="form-table" role="presentation">
					<?php if ( $managed ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'App credentials', 'zorderz' ); ?></th>
						<td>
							<input type="hidden" name="zdz_cred_managed[ms_inbox]" value="1" />
							<p><?php esc_html_e( 'These keys are one set for every app. They are managed in', 'zorderz' ); ?> <a href="<?php echo esc_url( is_callable( array( 'ZDZ_Core_Credentials', 'page_url' ) ) ? ZDZ_Core_Credentials::page_url() : admin_url( 'admin.php?page=zdz-core-credentials' ) ); ?>"><?php esc_html_e( 'Zorderz → Credentials', 'zorderz' ); ?></a>.</p>
						</td>
					</tr>
					<?php else : ?>
					<tr>
						<th scope="row"><label for="zib_tenant"><?php esc_html_e( 'Tenant ID', 'zorderz' ); ?></label></th>
						<td><input name="tenant_id" id="zib_tenant" type="text" class="regular-text" value="<?php echo esc_attr( $cfg['tenant_id'] ); ?>" placeholder="00000000-0000-0000-0000-000000000000" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="zib_client"><?php esc_html_e( 'Client ID', 'zorderz' ); ?></label></th>
						<td><input name="client_id" id="zib_client" type="text" class="regular-text" value="<?php echo esc_attr( $cfg['client_id'] ); ?>" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="zib_secret"><?php esc_html_e( 'Client Secret', 'zorderz' ); ?></label></th>
						<td>
							<input name="client_secret" id="zib_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo esc_attr( $has_sec ? '•••••••• ' . __( '(unchanged)', 'zorderz' ) : __( 'paste the secret VALUE (not the Secret ID)', 'zorderz' ) ); ?>" />
							<p class="description"><?php echo wp_kses_post( __( 'Leave blank to keep the current secret. Enter <code>-</code> to clear it. Paste the secret <strong>Value</strong>, never the Secret <strong>ID</strong> (AADSTS7000215 is the wrong-one error).', 'zorderz' ) ); ?></p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="zib_domains"><?php esc_html_e( 'Internal domains', 'zorderz' ); ?></label></th>
						<td><input name="internal_domains" id="zib_domains" type="text" class="regular-text" value="<?php echo esc_attr( $domains ); ?>" placeholder="example.com" />
						<p class="description"><?php echo wp_kses_post( __( 'Comma-separated. Mail where <strong>every</strong> participant is on one of these domains (or a registered staff account) counts as mail inside the business; anything else is mail with somebody outside it. Empty: the domain in the Business Profile.', 'zorderz' ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email app', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zib_enabled" value="1" <?php checked( $flag ); ?> /> <?php esc_html_e( 'On: people can connect their own mailbox', 'zorderz' ); ?></label>
						<p class="description"><?php esc_html_e( 'Off until you turn it on. While it is off, the Email app is closed for everybody and no mailbox is touched.', 'zorderz' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Indexing', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zib_ingest" value="1" <?php checked( $ingest ); ?> /> <?php esc_html_e( 'Start indexing connected mailboxes', 'zorderz' ); ?></label>
						<p class="description"><strong><?php esc_html_e( 'Off by default: this is the switch that reads real mail.', 'zorderz' ); ?></strong> <?php
							/* translators: %d: how many months */
							echo esc_html( sprintf( __( 'With it off, nothing is indexed even when mailboxes are connected. Turning it on reads the last %d months of every connected mailbox and then new mail as it comes, each as its owner chose. Leave it off until you\'re ready for real mail to be read.', 'zorderz' ), (int) ZIB_Settings::history_months() ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="zib_history_months"><?php esc_html_e( 'How far back', 'zorderz' ); ?></label></th>
						<td><input type="number" min="1" max="<?php echo (int) ZIB_Settings::MOST_MONTHS; ?>" step="1" class="small-text" name="zib_history_months" id="zib_history_months" value="<?php echo (int) ZIB_Settings::history_months(); ?>" /> <?php esc_html_e( 'months of mail are read when a mailbox is connected', 'zorderz' ); ?>
						<p class="description"><?php esc_html_e( '1 to 120. A mailbox that is connected already keeps what it was read with.', 'zorderz' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Search inside messages', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zib_enrich" value="1" <?php checked( $enrich ); ?> /> <?php esc_html_e( 'Make the whole text of indexed mail searchable', 'zorderz' ); ?></label>
						<p class="description"><?php echo wp_kses_post( __( '<strong>Off by default.</strong> With it off, a search finds a word in the subject, the people, and the preview. With it on, each indexed message also gets its cleaned text, a one-line summary, the amounts, order numbers, and quantities in it, and its tags. It works through mail that is already indexed a few messages at a time, also while indexing is off, and no Ai model reads the message for it.', 'zorderz' ) ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sending & triage', 'zorderz' ); ?></th>
						<td><label><input type="checkbox" name="zib_write" value="1" <?php checked( $write ); ?> /> <?php esc_html_e( 'Let users compose, reply, forward, mark read and move mail from the in-app client', 'zorderz' ); ?></label>
						<p class="description"><?php echo wp_kses_post( __( '<strong>Off by default.</strong> When on, connecting a mailbox also asks for <code>Mail.Send</code> and <code>Mail.ReadWrite</code>; mailboxes connected before you turned this on stay read-only until their owner reconnects. Nothing is ever sent automatically: every send is the user confirming the composer.', 'zorderz' ) ); ?></p></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'zorderz' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Connected mailboxes (status only)', 'zorderz' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'User', 'zorderz' ); ?></th><th><?php esc_html_e( 'Mailbox', 'zorderz' ); ?></th><th><?php esc_html_e( 'Status', 'zorderz' ); ?></th><th><?php esc_html_e( 'Index mode', 'zorderz' ); ?></th><th><?php esc_html_e( 'Admin search', 'zorderz' ); ?></th><th><?php esc_html_e( 'Backfill', 'zorderz' ); ?></th><th><?php esc_html_e( 'Indexed', 'zorderz' ); ?></th><th><?php esc_html_e( 'Connected', 'zorderz' ); ?></th></tr></thead>
				<tbody>
				<?php if ( empty( $roster ) ) : ?>
					<tr><td colspan="8"><em><?php esc_html_e( 'No mailboxes connected yet.', 'zorderz' ); ?></em></td></tr>
				<?php else : foreach ( $roster as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['user'] ); ?></td>
						<td><?php echo esc_html( $r['email_label'] ); ?></td>
						<td><?php echo esc_html( $r['status'] ); ?></td>
						<td><?php echo esc_html( $r['index_mode'] ); ?></td>
						<td><?php echo $r['admin_search_enabled'] ? esc_html__( 'allowed by the person', 'zorderz' ) : ''; ?></td>
						<td><?php echo esc_html( $r['backfill_status'] ); ?></td>
						<td><?php echo (int) $r['indexed_count']; ?></td>
						<td><?php echo esc_html( empty( $r['connected_at'] ) ? '' : get_date_from_gmt( (string) $r['connected_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) ); ?></td>
					</tr>
				<?php endforeach; endif; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'This table is metadata only. No mail is shown above. An admin can open a mailbox for review below; a mailbox stays closed until an admin turns its gate on, and every read is logged.', 'zorderz' ); ?></p>

			<?php self::render_folders( $roster ); ?>

			<h2><?php esc_html_e( 'Read a staff mailbox (admin)', 'zorderz' ); ?></h2>
			<p class="description"><?php echo wp_kses_post( __( '<strong>The admin controls the gate.</strong> Turn a mailbox <strong>On</strong> to allow admin review, <strong>Off</strong> to close it. Enabling <em>indexing</em> for a user never grants read access: this gate is separate, admin-only, and audited. Reading takes an administrator, or a reader role set in Mailbox Identity; turning a mailbox On or Off takes an administrator.', 'zorderz' ) ); ?></p>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'User', 'zorderz' ); ?></th><th><?php esc_html_e( 'Mailbox', 'zorderz' ); ?></th><th><?php esc_html_e( 'Indexed', 'zorderz' ); ?></th><th><?php esc_html_e( 'Admin gate', 'zorderz' ); ?></th><th><?php esc_html_e( 'Action', 'zorderz' ); ?></th></tr></thead>
				<tbody>
				<?php if ( empty( $roster ) ) : ?>
					<tr><td colspan="5"><em><?php esc_html_e( 'No mailboxes connected yet.', 'zorderz' ); ?></em></td></tr>
				<?php else : foreach ( $roster as $r ) : $ruid = (int) ( $r['user_id'] ?? 0 ); if ( $ruid <= 0 ) { continue; } $gate_on = ! empty( $r['admin_search_enabled'] ); ?>
					<tr>
						<td><?php echo esc_html( $r['user'] ); ?></td>
						<td><?php echo esc_html( $r['email_label'] ); ?></td>
						<td><?php echo (int) $r['indexed_count']; ?></td>
						<td><span style="color:<?php echo $gate_on ? '#047857' : '#a00'; ?>">● <?php echo esc_html( $gate_on ? __( 'On', 'zorderz' ) : __( 'Off', 'zorderz' ) ); ?></span></td>
						<td>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
								<input type="hidden" name="action" value="zib_toggle_read" />
								<input type="hidden" name="owner_user_id" value="<?php echo esc_attr( $ruid ); ?>" />
								<input type="hidden" name="enable" value="<?php echo $gate_on ? '0' : '1'; ?>" />
								<?php wp_nonce_field( 'zib_toggle_read' ); ?>
								<?php submit_button( $gate_on ? __( 'Turn off', 'zorderz' ) : __( 'Turn on', 'zorderz' ), 'secondary', '', false ); ?>
							</form>
							<?php if ( $gate_on ) : ?>
								<a class="button" href="<?php echo esc_url( add_query_arg( array( 'page' => 'zib-settings', 'zib_read_uid' => $ruid ), admin_url( 'options-general.php' ) ) ); ?>"><?php esc_html_e( 'Search this mailbox', 'zorderz' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; endif; ?>
				</tbody>
			</table>
			<?php self::render_read_panel(); ?>
			<?php self::render_access_log(); ?>
		</div>
		<?php
	}
}
