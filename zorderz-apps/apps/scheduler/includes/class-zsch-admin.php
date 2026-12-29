<?php
/**
 * ZSCH_Admin — the Microsoft 365 connection settings screen.
 *
 * One admin page (Settings → Zorderz Scheduler) where an owner/admin enters the
 * Azure AD app registration details that switch on two-way Outlook sync:
 *   • Directory (tenant) ID
 *   • Application (client) ID
 *   • Client secret  (write-only; never echoed back)
 *   • Default time zone
 *   • Sync on/off
 *   • whose mailbox is whose (ZSCH_Mailboxes): nobody is synced without a confirmed one
 * Above it, what an appointment's editor has (ZSCH_Editor): the box "Invite by email".
 *
 * Plus a "Test connection" button that acquires an app-only token and reports
 * success/failure so setup is verifiable without leaving WordPress.
 *
 * The CONNECTED CALENDARS section: the Google + Microsoft
 * delegated (per-user OAuth) app credentials, the feature flag, the switch for
 * copies of appointments in people's own calendars, the conflict policy,
 * per-provider credential tests, and a status-only roster of who has connected
 * what. Secrets are write-only here too — never echoed back.
 *
 * Only manage_options users reach this page. Secrets are stored isolated
 * (ZSCH_Settings) and never returned to the browser.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Admin {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_init', array( $this, 'maybe_save' ) );
		add_action( 'wp_ajax_zsch_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_zsch_test_conncal', array( $this, 'ajax_test_conncal' ) );
	}

	public function menu() {
		add_options_page(
			'Zorderz Scheduler',
			'Zorderz Scheduler',
			'manage_options',
			'zsch-settings',
			array( $this, 'render' )
		);
	}

	public function maybe_save() {
		if ( ! empty( $_POST['zsch_settings_save'] ) ) {
			$this->save_graph_settings();
			return;
		}
		if ( ! empty( $_POST['zsch_conncal_save'] ) ) {
			$this->save_conncal_settings();
			return;
		}
		if ( ! empty( $_POST['zsch_editor_save'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only which form was sent; save_editor_settings() checks who and the nonce before it reads anything
			$this->save_editor_settings();
		}
	}

	/** What the appointment editor has. */
	private function save_editor_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only an administrator can do that.', 'zorderz' ) );
		}
		check_admin_referer( 'zsch_editor' );
		update_option( ZSCH_Editor::OPT_INVITES, ! empty( $_POST['zsch_invites'] ) ? 'yes' : 'no' );
		$look = ZSCH_Past_Visits::clean_words( isset( $_POST['zsch_look_words'] ) ? sanitize_textarea_field( wp_unslash( $_POST['zsch_look_words'] ) ) : '' );
		if ( ZSCH_Past_Visits::LOOK === $look || ! $look ) {
			delete_option( ZSCH_Past_Visits::OPT_LOOK ); // the app's own words
		} else {
			update_option( ZSCH_Past_Visits::OPT_LOOK, $look, false );
		}
		add_settings_error( 'zsch', 'saved_editor', __( 'Appointment settings saved.', 'zorderz' ), 'updated' );
	}

	private static function editor_panel() {
		?>
		<hr style="margin:28px 0">
		<h2><?php esc_html_e( 'Appointments', 'zorderz' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'zsch_editor' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Invite by email', 'zorderz' ); ?></th>
					<td>
						<label><input name="zsch_invites" type="checkbox" value="1" <?php checked( ZSCH_Editor::invites() ); ?>> <?php esc_html_e( 'Show the box "Invite (emails)" on an appointment', 'zorderz' ); ?></label>
						<p class="description"><?php esc_html_e( 'For somebody who has no account here, such as a customer or a subcontractor. People with an account are added under People, by name. Off: the box is gone, and whoever was invited before stays invited and is still named.', 'zorderz' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="zsch_look_words"><?php esc_html_e( 'Visits that are not the work', 'zorderz' ); ?></label></th>
					<td>
						<textarea name="zsch_look_words" id="zsch_look_words" rows="4" class="large-text"><?php echo esc_textarea( implode( ', ', ZSCH_Past_Visits::look_words() ) ); ?></textarea>
						<p class="description"><?php esc_html_e( 'Words in an appointment\'s title that mean somebody went to look or to sell, apart by commas. When the chat is asked which finished work was never invoiced, it leaves these visits out. Empty: the app\'s own words again.', 'zorderz' ); ?></p>
					</td>
				</tr>
			</table>
			<p><button type="submit" name="zsch_editor_save" value="1" class="button button-primary"><?php esc_html_e( 'Save appointment settings', 'zorderz' ); ?></button></p>
		</form>
		<?php
	}

	private function save_graph_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Only an administrator can do that.' );
		}
		check_admin_referer( 'zsch_settings' );

		/* While ms_calendar_sync is managed on the platform's Credentials screen —
		 * or this form was rendered that way — the tenant id, client id and secret
		 * are not this form's to write. Leaving them OUT of the patch keeps the
		 * stored values (update_config() merges); default_tz and sync_enabled keep
		 * saving normally. */
		$sync_locked = ZSCH_Settings::cred_locked( 'ms_calendar_sync' );
		$patch       = array(
			'default_tz'   => sanitize_text_field( wp_unslash( $_POST['default_tz'] ?? '' ) ),
			'sync_enabled' => ! empty( $_POST['sync_enabled'] ),
		);
		$zone = self::zone_typed( $patch['default_tz'] );
		if ( null === $zone ) {   // a slip of the keyboard would put the week board on UTC: the zone in use stays
			unset( $patch['default_tz'] );
			/* translators: %s: what was typed */
			add_settings_error( 'zsch', 'default_tz', esc_html( sprintf( __( 'Default time zone was not changed: "%s" is not a time zone. Type one like Europe/Berlin.', 'zorderz' ), sanitize_text_field( wp_unslash( $_POST['default_tz'] ?? '' ) ) ) ), 'error' );
		} else {
			$patch['default_tz'] = $zone;
		}
		if ( ! $sync_locked ) {
			$patch = array(
				'tenant_id' => sanitize_text_field( wp_unslash( $_POST['tenant_id'] ?? '' ) ),
				'client_id' => sanitize_text_field( wp_unslash( $_POST['client_id'] ?? '' ) ),
			) + $patch;
		}
		ZSCH_Settings::update_config( $patch );

		// Only overwrite the secret if a new one was typed (blank = keep).
		$secret = $sync_locked ? '' : (string) wp_unslash( $_POST['client_secret'] ?? '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a client secret is kept exactly as typed (sanitizing could change it); it is write-only and never printed.
		if ( '' !== trim( $secret ) ) {
			ZSCH_Settings::set_secret( trim( $secret ) );
			ZSCH_Settings::clear_cached_token(); // force a fresh token next call
		}

		add_settings_error( 'zsch', 'saved', 'Settings saved.', 'updated' );
	}

	/** A typed time zone as it is stored: '' for an empty box (the business's own zone), null for text that is none. Pure. */
	public static function zone_typed( $typed ) {
		$t = trim( (string) $typed );
		if ( '' === $t || ! class_exists( 'ZDZ_Business_Profile' ) || ! method_exists( 'ZDZ_Business_Profile', 'known_timezone' ) ) {
			return $t;
		}
		$zone = ZDZ_Business_Profile::known_timezone( $t );
		return '' !== $zone ? $zone : null;
	}

	/** Connected Calendars section save. */
	private function save_conncal_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Only an administrator can do that.' );
		}
		check_admin_referer( 'zsch_conncal' );

		/* google_calendar and ms_calendars are judged independently. A managed
		 * (or marker-posted) service's client id stays out of the patch, so
		 * update_conncal_config() keeps the stored value, and its secret is never
		 * written; conflict_policy and every other setting on this form keep
		 * saving normally. */
		$g_locked = ZSCH_Settings::cred_locked( 'google_calendar' );
		$m_locked = ZSCH_Settings::cred_locked( 'ms_calendars' );
		$patch    = array();
		if ( ! $g_locked ) {
			$patch['google_client_id'] = sanitize_text_field( wp_unslash( $_POST['cc_google_client_id'] ?? '' ) );
		}
		if ( ! $m_locked ) {
			$patch['ms_client_id'] = sanitize_text_field( wp_unslash( $_POST['cc_ms_client_id'] ?? '' ) );
		}
		$patch['conflict_policy'] = sanitize_text_field( wp_unslash( $_POST['cc_conflict_policy'] ?? 'warn' ) );
		ZSCH_Settings::update_conncal_config( $patch );

		// Secrets: blank = keep existing (same posture as the Graph secret).
		$gsec = $g_locked ? '' : trim( (string) wp_unslash( $_POST['cc_google_secret'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a client secret is kept exactly as typed (sanitizing could change it); it is write-only and never printed.
		if ( '' !== $gsec ) {
			ZSCH_Settings::set_google_secret( $gsec );
		}
		$msec = $m_locked ? '' : trim( (string) wp_unslash( $_POST['cc_ms_secret'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a client secret is kept exactly as typed (sanitizing could change it); it is write-only and never printed.
		if ( '' !== $msec ) {
			ZSCH_Settings::set_ms_delegated_secret( $msec );
		}

		update_option( 'zsch_connected_cals', ! empty( $_POST['cc_enabled'] ) ? 'yes' : 'no' );

		// Its own switch: reading a person's calendar and writing into it are two decisions.
		if ( class_exists( 'ZSCH_Writeback' ) ) {
			$was = 'yes' === get_option( ZSCH_Writeback::FLAG_OPTION, 'no' );
			$on  = ! empty( $_POST['cc_writeback'] );
			update_option( ZSCH_Writeback::FLAG_OPTION, $on ? 'yes' : 'no' );
			if ( $on && ! $was ) {
				ZSCH_Writeback::catch_up();
			}
		}

		/* Which connected accounts are WORK accounts. Stored as typed, normalised
		 * on READ by ZSCH_Settings::work_domains(), so a stray comma or a trailing
		 * dot here can never widen disclosure. Blank = disclose nothing. */
		if ( isset( $_POST['cc_work_domains'] ) ) {
			update_option( ZSCH_Settings::OPT_WORK_DOMAINS, sanitize_text_field( wp_unslash( $_POST['cc_work_domains'] ) ) );
		}

		add_settings_error( 'zsch', 'saved_conncal', 'Connected Calendars settings saved.', 'updated' );
	}

	public function render() {
		$cfg = ZSCH_Settings::get_config();
		$has_secret = ZSCH_Settings::has_secret();
		$active = ZSCH_Settings::sync_active();
		$sync_managed = ZSCH_Settings::cred_managed( 'ms_calendar_sync' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Scheduler', 'zorderz' ); ?></h1>
			<?php
			// What every team uses comes first; the calendars outside this site come after it.
			if ( class_exists( 'ZSCH_Visits' ) ) {
				ZSCH_Visits::render_panel();
			}
			if ( class_exists( 'ZSCH_Editor' ) ) {
				self::editor_panel();
			}
			?>

			<hr style="margin:28px 0">
			<h2><?php esc_html_e( 'One Microsoft 365 connection for the whole team (optional)', 'zorderz' ); ?></h2>
			<p style="max-width:740px">
				<strong>Most teams don't need this.</strong> The primary way to sync calendars is
				<em>Connected Calendars</em> (below), where each user connects their own Google or
				Microsoft account; no org-wide admin required.
			</p>
			<p style="max-width:740px">
				<strong>This connection</strong> is an optional convenience for a team whose members are all in a
				single Microsoft 365 tenant: register <strong>one</strong> Azure AD app with the
				<code>Calendars.ReadWrite</code> <em>application</em> permission and admin consent, and the
				platform can two-way sync every mailbox without each user connecting. All values below ship
				empty. The steps are in the app's README, under "One Microsoft 365 connection for the whole team".
			</p>

			<div style="margin:12px 0;padding:10px 14px;border-radius:8px;background:<?php echo $active ? '#ecfdf5' : '#fff7ed'; ?>;border:1px solid <?php echo $active ? '#a7f3d0' : '#fed7aa'; ?>;max-width:740px">
				<strong>Status:</strong>
				<?php
				if ( $active ) {
					$synced = class_exists( 'ZSCH_Mailboxes' ) ? ZSCH_Mailboxes::count() : 0;
					echo '✅ Sync is configured and ON. ' . esc_html( $synced
						/* translators: %d: a number of people */
						? sprintf( _n( '%d person is synced.', '%d people are synced.', $synced, 'zorderz' ), $synced )
						: __( 'Nobody\'s mailbox is confirmed yet, so nothing is synced: fill them in under Mailboxes.', 'zorderz' ) );
				} elseif ( ! $has_secret ) {
					echo '⛔ Not configured (running local-only).';
				} elseif ( '' === (string) $cfg['tenant_id'] || '' === (string) $cfg['client_id'] ) {
					echo '⚙️ ' . esc_html__( 'The secret is stored; the directory (tenant) ID or the application (client) ID is missing. Nothing is synced until both are there.', 'zorderz' );
				} else {
					echo '⚙️ Credentials present: switch "Enable sync" on to activate.';
				}
				?>
			</div>

			<form method="post">
				<?php wp_nonce_field( 'zsch_settings' ); ?>
				<table class="form-table" role="presentation">
					<?php if ( $sync_managed ) : ?>
					<tr>
						<th scope="row">Azure app (tenant, client ID, secret)</th>
						<td><?php self::render_managed_note( 'ms_calendar_sync' ); ?></td>
					</tr>
					<?php else : ?>
					<tr>
						<th scope="row"><label for="tenant_id">Directory (tenant) ID</label></th>
						<td><input name="tenant_id" id="tenant_id" type="text" class="regular-text" value="<?php echo esc_attr( $cfg['tenant_id'] ); ?>" placeholder="00000000-0000-0000-0000-000000000000"></td>
					</tr>
					<tr>
						<th scope="row"><label for="client_id">Application (client) ID</label></th>
						<td><input name="client_id" id="client_id" type="text" class="regular-text" value="<?php echo esc_attr( $cfg['client_id'] ); ?>" placeholder="00000000-0000-0000-0000-000000000000"></td>
					</tr>
					<tr>
						<th scope="row"><label for="client_secret">Client secret</label></th>
						<td>
							<input name="client_secret" id="client_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_secret ? '•••••••• (leave blank to keep)' : 'Paste the secret VALUE'; ?>">
							<p class="description">Stored server-side only. Leave blank to keep the existing secret.</p>
						</td>
					</tr>
					<?php endif; ?>
					<tr>
						<th scope="row"><label for="default_tz">Default time zone</label></th>
						<td>
							<input name="default_tz" id="default_tz" type="text" class="regular-text" value="<?php echo esc_attr( $cfg['default_tz'] ); ?>" placeholder="<?php echo esc_attr( ZSCH_Settings::default_tz() ); ?>">
							<p class="description">IANA time-zone name in <code>Region/City</code> form. Leave blank to inherit the site / business-profile time zone (shown as the placeholder). Used when a user's mailbox time zone is unknown.</p>
						</td>
					</tr>
					<tr>
						<th scope="row">Enable sync</th>
						<td>
							<label><input name="sync_enabled" type="checkbox" value="1" <?php checked( ! empty( $cfg['sync_enabled'] ) ); ?>> Two-way Outlook / Exchange sync</label>
							<p class="description">When off, the scheduler works entirely on its own tables (no calls to Microsoft).</p>
						</td>
					</tr>
				</table>

				<p>
					<button type="submit" name="zsch_settings_save" value="1" class="button button-primary">Save settings</button>
					<button type="button" id="zsch-test-btn" class="button" style="margin-left:8px">Test connection</button>
					<span id="zsch-test-result" style="margin-left:10px"></span>
				</p>
			</form>

			<?php
			// Nobody needs the list where nothing of that connection is set up.
			if ( class_exists( 'ZSCH_Mailboxes' ) && ( $has_secret || '' !== (string) $cfg['tenant_id'] . (string) $cfg['client_id'] ) ) {
				ZSCH_Mailboxes::render_panel();
			}
			$this->render_conncal_section();
			?>

			<?php
			/* The Health panel: read-only, and last on the page — it answers "is
			 * this running?", the question you have after configuring. Guarded so
			 * the settings screen still renders if the class failed to load. */
			if ( class_exists( 'ZSCH_Health' ) ) {
				ZSCH_Health::render_panel();
			}
			?>
		</div>

		<script>
		(function(){
			var nonce = <?php echo wp_json_encode( wp_create_nonce( 'zsch_test' ) ); ?>;
			function wire(btnId, outId, action, provider){
				var btn = document.getElementById(btnId);
				var out = document.getElementById(outId);
				if(!btn) return;
				btn.addEventListener('click', function(){
					out.textContent = 'Testing…';
					out.style.color = '';
					var data = new FormData();
					data.append('action', action);
					if (provider) { data.append('provider', provider); }
					data.append('_wpnonce', nonce);
					fetch(ajaxurl, { method:'POST', credentials:'same-origin', body:data })
						.then(function(r){ return r.json(); })
						.then(function(j){
							out.textContent = j.success ? ('✅ ' + (j.data && j.data.message || 'Connected.')) : ('⛔ ' + (j.data && j.data.message || 'Failed.'));
							out.style.color = j.success ? '#047857' : '#b91c1c';
						})
						.catch(function(){ out.textContent = '⛔ Request failed.'; out.style.color = '#b91c1c'; });
				});
			}
			wire('zsch-test-btn', 'zsch-test-result', 'zsch_test_connection', '');
			wire('zsch-test-google', 'zsch-test-google-result', 'zsch_test_conncal', 'google');
			wire('zsch-test-ms', 'zsch-test-ms-result', 'zsch_test_conncal', 'microsoft');
		})();
		</script>
		<?php
	}

	/**
	 * The one line shown in place of a centrally managed service's credential
	 * inputs, plus the marker that tells the save handler this form did not
	 * carry those fields. Never prints a value.
	 *
	 * @param string $svc
	 */
	private static function render_managed_note( $svc ) {
		?>
		<p>Managed in <a href="<?php echo esc_url( ZSCH_Settings::credentials_url() ); ?>">Zorderz → Credentials</a>, one set for every app.</p>
		<input type="hidden" name="zdz_cred_managed[<?php echo esc_attr( $svc ); ?>]" value="1">
		<?php
	}

	/** The Connected Calendars (per-user OAuth) admin section. */
	private function render_conncal_section() {
		$cc         = ZSCH_Settings::conncal_config();
		$flag_on    = get_option( 'zsch_connected_cals', 'no' ) === 'yes';
		$has_gsec   = ZSCH_Settings::has_google_secret();
		$has_msec   = ZSCH_Settings::has_ms_delegated_secret();
		$enabled    = class_exists( 'ZSCH_OAuth' ) && ZSCH_OAuth::feature_enabled();
		$google_uri = class_exists( 'ZSCH_OAuth' ) ? ZSCH_OAuth::redirect_uri( 'google' ) : '';
		$ms_uri     = class_exists( 'ZSCH_OAuth' ) ? ZSCH_OAuth::redirect_uri( 'microsoft' ) : '';
		$roster     = class_exists( 'ZSCH_Connections' ) ? ZSCH_Connections::roster() : array();
		$g_managed  = ZSCH_Settings::cred_managed( 'google_calendar' );
		$m_managed  = ZSCH_Settings::cred_managed( 'ms_calendars' );
		?>
		<hr style="margin:28px 0">
		<h2>Connected Calendars (per-user, Google + Microsoft)</h2>
		<p style="max-width:740px">
			Lets each team member connect their <em>own</em> outside calendars (personal Google
			Calendar, another Microsoft 365 account) as <strong>conflict calendars</strong>: the
			scheduler will see their busy times and warn before double-booking. This is separate
			from the company-tenant sync above: two different app registrations, and the user
			signs in themselves. Configure both apps per the console setup guide.
		</p>

		<div style="margin:12px 0;padding:10px 14px;border-radius:8px;background:<?php echo $enabled ? '#ecfdf5' : '#fff7ed'; ?>;border:1px solid <?php echo $enabled ? '#a7f3d0' : '#fed7aa'; ?>;max-width:740px">
			<strong>Status:</strong>
			<?php
			if ( $enabled ) {
				echo '✅ Feature is ON: users can connect calendars from the Schedule widget.';
			} elseif ( $flag_on ) {
				echo '⚙️ Flag is on but no provider is fully configured (client ID + secret needed).';
			} else {
				echo '⛔ Off (default). Configure a provider below, then tick "Enable Connected Calendars".';
			}
			?>
		</div>

		<p style="max-width:740px">
			<strong>Redirect URIs to register</strong> (exact, one per console):<br>
			Google: <code><?php echo esc_html( $google_uri ); ?></code><br>
			Microsoft: <code><?php echo esc_html( $ms_uri ); ?></code>
		</p>

		<form method="post">
			<?php wp_nonce_field( 'zsch_conncal' ); ?>
			<table class="form-table" role="presentation">
				<?php if ( $g_managed ) : ?>
				<tr>
					<th scope="row">Google app (client ID, secret)</th>
					<td>
						<?php self::render_managed_note( 'google_calendar' ); ?>
						<button type="button" id="zsch-test-google" class="button">Test Google config</button>
						<span id="zsch-test-google-result" style="margin-left:10px"></span>
					</td>
				</tr>
				<?php else : ?>
				<tr>
					<th scope="row"><label for="cc_google_client_id">Google Client ID</label></th>
					<td><input name="cc_google_client_id" id="cc_google_client_id" type="text" class="regular-text" value="<?php echo esc_attr( $cc['google_client_id'] ); ?>" placeholder="….apps.googleusercontent.com"></td>
				</tr>
				<tr>
					<th scope="row"><label for="cc_google_secret">Google Client secret</label></th>
					<td>
						<input name="cc_google_secret" id="cc_google_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_gsec ? '•••••••• (leave blank to keep)' : 'Paste the secret'; ?>">
						<button type="button" id="zsch-test-google" class="button" style="margin-left:8px">Test Google config</button>
						<span id="zsch-test-google-result" style="margin-left:10px"></span>
					</td>
				</tr>
				<?php endif; ?>
				<?php if ( $m_managed ) : ?>
				<tr>
					<th scope="row">Microsoft delegated app (client ID, secret)</th>
					<td>
						<?php self::render_managed_note( 'ms_calendars' ); ?>
						<button type="button" id="zsch-test-ms" class="button">Test Microsoft config</button>
						<span id="zsch-test-ms-result" style="margin-left:10px"></span>
					</td>
				</tr>
				<?php else : ?>
				<tr>
					<th scope="row"><label for="cc_ms_client_id">Microsoft Application (client) ID</label></th>
					<td>
						<input name="cc_ms_client_id" id="cc_ms_client_id" type="text" class="regular-text" value="<?php echo esc_attr( $cc['ms_client_id'] ); ?>" placeholder="00000000-0000-0000-0000-000000000000">
						<p class="description">The <em>multitenant delegated</em> app registration, NOT the sync app above.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cc_ms_secret">Microsoft Client secret</label></th>
					<td>
						<input name="cc_ms_secret" id="cc_ms_secret" type="password" class="regular-text" autocomplete="new-password" placeholder="<?php echo $has_msec ? '•••••••• (leave blank to keep)' : 'Paste the secret VALUE'; ?>">
						<button type="button" id="zsch-test-ms" class="button" style="margin-left:8px">Test Microsoft config</button>
						<span id="zsch-test-ms-result" style="margin-left:10px"></span>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<th scope="row"><label for="cc_conflict_policy">Booking conflict policy</label></th>
					<td>
						<select name="cc_conflict_policy" id="cc_conflict_policy">
							<option value="warn" <?php selected( $cc['conflict_policy'], 'warn' ); ?>>Warn (allow "Book anyway")</option>
							<option value="block" <?php selected( $cc['conflict_policy'], 'block' ); ?>>Block double-booking</option>
						</select>
						<p class="description">Applies to the busy overlay. Default: warn.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="cc_work_domains">Work calendar domains</label></th>
					<td>
						<input name="cc_work_domains" id="cc_work_domains" type="text" class="regular-text" value="<?php echo esc_attr( (string) get_option( ZSCH_Settings::OPT_WORK_DOMAINS, '' ) ); ?>" placeholder="example.com">
						<p class="description">
							Connected accounts on these domains are treated as <strong>work</strong> calendars: on the
							team grid a colleague sees <em>what</em> the person is busy with, not just that they are.
							Every other connected account (a personal Google or Microsoft account) stays
							<strong>busy-only</strong>.<br>
							Comma separated. Matched as a whole domain, so <code>sub.ours.example</code> and
							<code>notours.example</code> do <em>not</em> match <code>ours.example</code>.
							<strong>Leave blank to disclose no titles at all</strong> (the default).<br>
							Two things this does not override: an event the person marked <em>private</em> in Outlook or
							Google never has a title stored, and a feed they set to busy-only never stores one either.
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">Enable Connected Calendars</th>
					<td>
						<label><input name="cc_enabled" type="checkbox" value="1" <?php checked( $flag_on ); ?>> Show the Connected Calendars card in the Schedule widget</label>
						<p class="description">Off = every new surface no-ops and stays hidden; existing data is kept.</p>
					</td>
				</tr>
				<?php if ( class_exists( 'ZSCH_Writeback' ) ) : ?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Appointments in people\'s own calendars', 'zorderz' ); ?></th>
					<td>
						<label><input name="cc_writeback" type="checkbox" value="1" <?php checked( 'yes' === get_option( ZSCH_Writeback::FLAG_OPTION, 'no' ) ); ?>> <?php esc_html_e( 'Let each person have their appointments copied into a calendar they connected', 'zorderz' ); ?></label>
						<p class="description">
							<?php esc_html_e( 'This is the only setting here that writes into somebody\'s own calendar. Nothing is written until a person picks a calendar in the Schedule, under Connected calendars. There they also choose how much a copy says; it begins with the title and the time, without the notes and the address.', 'zorderz' ); ?><br>
							<?php esc_html_e( 'Writing needs one more permission than reading, so each person connects their account once more and allows it. The app registration has to offer it: Microsoft\'s delegated permission Calendars.ReadWrite, Google\'s scope calendar.events (Google may want to verify the app before it shows it without a warning).', 'zorderz' ); ?><br>
							<?php esc_html_e( 'Switched off again, nothing new is written. Copies that are there stay until the appointment is cancelled or the person takes them out.', 'zorderz' ); ?>
						</p>
					</td>
				</tr>
				<?php endif; ?>
			</table>
			<p><button type="submit" name="zsch_conncal_save" value="1" class="button button-primary">Save Connected Calendars settings</button></p>
		</form>

		<h3>Who's connected (status only)</h3>
		<?php if ( empty( $roster ) ) : ?>
			<p style="color:#64748b">Nobody has connected an external calendar yet.</p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:740px">
				<thead><tr><th>User</th><th>Provider</th><th>Account</th><th>Feeds</th><th>Status</th></tr></thead>
				<tbody>
				<?php foreach ( $roster as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r['user'] ); ?></td>
						<td><?php echo esc_html( ucfirst( $r['provider'] ) ); ?></td>
						<td><?php echo esc_html( $r['email_label'] ); ?></td>
						<td><?php echo (int) $r['feeds']; ?></td>
						<td><?php echo 'ok' === $r['status'] ? '✅ Connected' : ( 'reauth_needed' === $r['status'] ? '⚠️ Reconnect needed' : esc_html( $r['status'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * AJAX — acquire an app-only token to verify the credentials work.
	 */
	public function ajax_test_connection() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ) );
		}
		check_ajax_referer( 'zsch_test' );

		if ( ! class_exists( 'ZSCH_Graph' ) ) {
			wp_send_json_error( array( 'message' => 'Graph client not loaded.' ) );
		}
		// Temporarily bypass the "enabled" gate: we test the *credentials*, even
		// if sync isn't switched on yet. get_token() only needs tenant/client/secret.
		ZSCH_Settings::clear_cached_token();
		$token = ZSCH_Graph::get_token();
		if ( is_wp_error( $token ) ) {
			wp_send_json_error( array( 'message' => $token->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => 'Authenticated with Microsoft 365 successfully.' ) );
	}

	/**
	 * AJAX — verify a Connected Calendars provider's client id +
	 * secret WITHOUT a full OAuth dance: POST the token endpoint with a
	 * deliberately-bogus refresh token. `invalid_client` = credentials
	 * rejected; `invalid_grant` = credentials ACCEPTED (only the bogus token
	 * was refused) — which is exactly what we want to learn. No user data is
	 * touched.
	 */
	public function ajax_test_conncal() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ) );
		}
		check_ajax_referer( 'zsch_test' );

		$provider = sanitize_key( wp_unslash( $_POST['provider'] ?? '' ) );
		if ( ! in_array( $provider, array( 'google', 'microsoft' ), true ) ) {
			wp_send_json_error( array( 'message' => 'Unknown provider.' ) );
		}

		$cfg = ZSCH_Settings::conncal_config();
		if ( 'google' === $provider ) {
			if ( '' === $cfg['google_client_id'] || ! ZSCH_Settings::has_google_secret() ) {
				wp_send_json_error( array( 'message' => 'Enter and save the Google client ID and secret first.' ) );
			}
			$res = ZSCH_Google::refresh_token( 'zsch-config-probe' );
		} else {
			if ( '' === $cfg['ms_client_id'] || ! ZSCH_Settings::has_ms_delegated_secret() ) {
				wp_send_json_error( array( 'message' => 'Enter and save the Microsoft client ID and secret first.' ) );
			}
			$res = ZSCH_Graph_Delegated::refresh_token( 'zsch-config-probe' );
		}

		if ( is_wp_error( $res ) ) {
			$code = $res->get_error_code();
			if ( 'invalid_grant' === $code ) {
				// The probe token was refused but the CLIENT was accepted.
				wp_send_json_success( array( 'message' => 'Client ID + secret accepted by ' . ( 'google' === $provider ? 'Google' : 'Microsoft' ) . '.' ) );
			}
			if ( 'invalid_client' === $code ) {
				wp_send_json_error( array( 'message' => 'Client ID or secret rejected: re-check both.' ) );
			}
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}
		// A bogus refresh token should never succeed; treat as config OK anyway.
		wp_send_json_success( array( 'message' => 'Configuration accepted.' ) );
	}
}
