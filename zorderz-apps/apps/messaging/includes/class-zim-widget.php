<?php
/**
 * ZIM_Widget
 *
 * Renders the inline dashboard widget skeleton + full-page view.
 *
 * CUSTOMER-FACING HARD-BLOCK (design rule 5):
 *   should_render() returns false whenever the analytics app's customer-facing mode is
 *   active for the current user. The check runs in PHP at render-time — not
 *   just in JS — so the widget HTML is never generated and never reaches
 *   the browser. Full-page route returns a generic "not available" template
 *   that looks identical to the dashboard's empty state (NOT a 403; that
 *   would leak the plugin's existence).
 *
 *   The answer is kept for the request only.
 *
 * ASSET LOADING:
 *   widget.css + widget.js + marked.js + DOMPurify (the same pinned versions as the
 *   chat's, so a browser loads each once).
 *
 * PUBLIC-KEY LOCALIZATION:
 *   We include the VAPID public key in zimData so the frontend can call
 *   pushManager.subscribe( { applicationServerKey } ) immediately on opt-in.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIM_Widget {

	/**
	 * This site's hosts as people write them: the Business Profile's app domain (which falls back to this site's own
	 * host). Plain host names only; the widget compares a link's host with these.
	 */
	public static function app_hosts() {
		$hosts = array();
		$own   = function_exists( 'home_url' ) ? (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) : '';
		$app   = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'web.app_domain', '' ) : '';
		foreach ( array( $own, $app ) as $h ) {
			$h = strtolower( trim( (string) $h ) );
			$h = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://#', '', $h );   // a domain saved with its scheme
			$h = (string) preg_replace( '#[/:].*$#', '', $h );                   // and with a path or port
			if ( '' !== $h && preg_match( '/^[a-z0-9.-]{1,253}$/', $h ) && ! in_array( $h, $hosts, true ) ) {
				$hosts[] = $h;
			}
		}
		return $hosts;
	}

	/**
	 * Decide whether this widget should render for the current user.
	 * Hard-blocks under customer-facing mode (design rule 5).
	 *
	 * Returns true only when ALL of the following hold:
	 *  - there is a logged-in user with zdz_access_app
	 *  - customer-facing mode is NOT active for that user
	 *
	 * Cached per request.
	 */
	public static function should_render() {
		static $cached = null;
		if ( null !== $cached ) {
			return $cached;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! zim_user_has_access() ) {
			$cached = false;
			return false;
		}

		// Customer-facing ("kiosk display") mode is published by the analytics app
		// through the `zdz_customer_facing_active` filter (default false). When a
		// user is in customer-facing mode this internal-messaging widget hard-hides
		// so no staff conversation can surface on a customer-visible screen. No
		// analytics app, or nothing hooking the filter → the widget renders.
		if ( (bool) apply_filters( 'zdz_customer_facing_active', false, $user_id ) ) {
			$cached = false;
			return false;
		}

		$cached = true;
		return true;
	}

	/**
	 * Render the widget skeleton.
	 *
	 * @param int    $user_id
	 * @param string $context  'inline' or 'fullpage'
	 * @return string|null     HTML, or null when hard-blocked
	 */
	public function render_dashboard_widget( $user_id, $context = 'inline' ) {
		if ( ! self::should_render() ) {
			return null;
		}

		// ── Enqueue assets ── (the file's time joins the version, so an updated file is never served from a cache)
		$zim_ver = function ( $rel ) {
			$path = ZIM_PLUGIN_DIR . $rel;
			return ZIM_VERSION . ( file_exists( $path ) ? '.' . filemtime( $path ) : '' );
		};
		wp_enqueue_style(
			'zim-widget-css',
			ZIM_PLUGIN_URL . 'assets/css/widget.css',
			array(),
			$zim_ver( 'assets/css/widget.css' )
		);

		// marked.js + DOMPurify: the same pinned versions as the chat's, so the
		// browser can reuse the CDN cache across apps.
		wp_enqueue_script(
			'marked-js',
			'https://cdn.jsdelivr.net/npm/marked@12.0.2/marked.min.js',
			array(), '12.0.2', true
		);
		wp_enqueue_script(
			'dompurify',
			'https://cdnjs.cloudflare.com/ajax/libs/dompurify/3.1.6/purify.min.js',
			array(), '3.1.6', true
		);
		wp_enqueue_script(
			'zim-widget-js',
			ZIM_PLUGIN_URL . 'assets/js/widget.js',
			array( 'marked-js', 'dompurify' ),
			$zim_ver( 'assets/js/widget.js' ),
			true
		);

		$user = get_userdata( $user_id );
		$is_site_admin = current_user_can( 'manage_options' )
		                 || in_array( 'zdz_admin', (array) ( $user->roles ?? array() ), true )
		                 || in_array( 'zdz_owner', (array) ( $user->roles ?? array() ), true );

		$quiet = ZIM_Notifications::get_quiet_hours( $user_id );

		// The shared device (`zdz_general`), read-only: the composer is
		// not rendered into the DOM at all, the New DM affordance is hidden, and
		// the JS suppresses every send/DM action. The server's refusals are the
		// guarantee; this is the matching UX.
		$is_read_only = function_exists( 'zim_user_is_read_only' )
			? (bool) zim_user_is_read_only( $user_id )
			: false;

		wp_localize_script( 'zim-widget-js', 'zimData', array(
			'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
			'nonce'             => wp_create_nonce( ZIM_NONCE ),
			'userId'            => (int) $user_id,
			'userName'          => $user ? $user->display_name : '',
			'userLogin'         => $user ? $user->user_login   : '',
			'isAdmin'           => (bool) $is_site_admin,
			'isReadOnly'        => $is_read_only,
			'readOnlyNotice'    => __( 'This is a shared device with read-only messaging. You can read announcements, but cannot send messages.', 'zorderz' ),
			'version'           => ZIM_VERSION,
			'swUrl'             => ZIM_PLUGIN_URL . 'assets/js/sw.js',
			'vapidPublicKey'    => ZIM_Push::get_public_key(),
			'quietHours'        => $quiet,
			// Every ten seconds: an admin-ajax answer cannot be cached, so a faster poll costs the host a PHP
			// worker each time. The client also backs off exponentially on failed polls, so a
			// struggling host is given room to recover. Filterable.
			'pollIntervalMs'    => (int) apply_filters( 'zim_poll_interval_ms', 10000 ),
			'maxUploadBytes'    => ZIM_MAX_UPLOAD_BYTES,
			'allowedMimes'      => array_values( zim_allowed_mimes() ),
			'editWindowSec'     => ZIM_EDIT_WINDOW_SECONDS,
			'context'           => (string) $context,
			// Estimates and invoices open (and can be shared) here only with a document reader and a billing system
			// for it to read; without them "#1234" stays text and the composer offers no share line.
			'docShares'         => class_exists( 'ZIM_Doc_Shares' ) && ZIM_Doc_Shares::ready(),
			// The business's app address, so a link to a vault document written with it is recognised as this site's.
			'appHosts'          => self::app_hosts(),
			// The video sites that play in a message here (ZIM_Videos); the script holds each one's fixed address.
			'videoSites'        => ZIM_Videos::chosen(),
			'homePath'          => rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ), // "/team" where WordPress is in a subfolder, else ''
			'deepLinkConvoId'   => isset( $_GET['c'] ) ? absint( $_GET['c'] ) : 0,
			// Embed mode. When loaded inside the analytics app's iframe (?zdz_embed=analytics),
			// the widget runs in "conversation-focused" mode: sidebar hidden by default,
			// no redundant header chrome, signals parent frame with unreads.
			'embedMode'         => isset( $_GET['zdz_embed'] ) ? sanitize_key( $_GET['zdz_embed'] ) : '',
			// The one-thread view the chat docks under its answer (?zim_compact=1&c=<id>).
			'compact'           => function_exists( 'zim_is_compact' ) && zim_is_compact(),
		) );

		ob_start();
		$embed_class = isset( $_GET['zdz_embed'] ) ? ' zim-w--embed' : '';
		if ( function_exists( 'zim_is_compact' ) && zim_is_compact() ) {
			$embed_class .= ' zim-w--compact';
		}
		?>
		<div class="zim-w zim-w--<?php echo esc_attr( $context ); ?><?php echo esc_attr( $embed_class ); ?>" id="zim-widget" data-user-id="<?php echo (int) $user_id; ?>">
			<aside class="zim-w-sidebar" id="zim-w-sidebar" aria-label="<?php esc_attr_e( 'Conversations', 'zorderz' ); ?>">
				<header class="zim-w-sidebar-hdr">
					<span class="zim-w-logo"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 21 1.9-5.7a8.5 8.5 0 1 1 3.8 3.8z"/></svg> <?php esc_html_e( 'Messages', 'zorderz' ); ?></span>
					<?php if ( $is_site_admin ) : ?>
						<button type="button" class="zim-w-icon-btn" id="zim-w-new-channel" title="<?php esc_attr_e( 'New channel', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'New channel', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg></button>
					<?php endif; ?>
					<button type="button" class="zim-w-icon-btn" id="zim-w-settings-btn" title="<?php esc_attr_e( 'Settings', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Settings', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/></svg></button>
				</header>

				<section class="zim-w-section" aria-label="<?php esc_attr_e( 'Channels', 'zorderz' ); ?>">
					<div class="zim-w-section-hdr"><?php esc_html_e( 'Channels', 'zorderz' ); ?></div>
					<ul class="zim-w-list" id="zim-w-channels"></ul>
				</section>

				<section class="zim-w-section" aria-label="<?php esc_attr_e( 'Direct Messages', 'zorderz' ); ?>">
					<div class="zim-w-section-hdr">
						<span><?php esc_html_e( 'Direct Messages', 'zorderz' ); ?></span>
						<?php if ( ! $is_read_only ) : ?>
						<button type="button" class="zim-w-icon-btn zim-w-icon-btn--sm" id="zim-w-new-dm" title="<?php esc_attr_e( 'New DM', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'New DM', 'zorderz' ); ?>"><svg class="zim-w-ico" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><line x1="19" y1="8" x2="19" y2="14"/><line x1="22" y1="11" x2="16" y2="11"/></svg></button>
						<?php endif; ?>
					</div>
					<ul class="zim-w-list" id="zim-w-dms"></ul>
				</section>
			</aside>

			<main class="zim-w-main" id="zim-w-main">
				<header class="zim-w-main-hdr">
					<button type="button" class="zim-w-back-btn" id="zim-w-back-btn" aria-label="<?php esc_attr_e( 'Back to conversation list', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg> <span><?php esc_html_e( 'Messages', 'zorderz' ); ?></span></button>
					<button type="button" class="zim-w-icon-btn zim-w-mobile-only" id="zim-w-sidebar-toggle" aria-label="<?php esc_attr_e( 'Toggle sidebar', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="4" y1="12" x2="20" y2="12"/><line x1="4" y1="6" x2="20" y2="6"/><line x1="4" y1="18" x2="20" y2="18"/></svg></button>
					<h3 class="zim-w-main-title" id="zim-w-main-title"><?php esc_html_e( 'Select a conversation', 'zorderz' ); ?></h3>
					<div class="zim-w-main-actions">
						<button type="button" class="zim-w-icon-btn" id="zim-w-search-btn" title="<?php esc_attr_e( 'Search', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Search', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg></button>
						<button type="button" class="zim-w-icon-btn" id="zim-w-push-btn" title="<?php esc_attr_e( 'Enable notifications', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Enable notifications', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg></button>
					</div>
				</header>

				<div class="zim-w-search-bar" id="zim-w-search-bar" hidden style="display:none">
					<input type="search" id="zim-w-search-input" placeholder="<?php esc_attr_e( 'Search this conversation…', 'zorderz' ); ?>" autocomplete="off">
				</div>

				<div class="zim-w-messages" id="zim-w-messages" role="log" aria-live="polite">
					<div class="zim-w-empty"><?php esc_html_e( 'Choose a channel or DM to start messaging.', 'zorderz' ); ?></div>
				</div>

				<?php if ( $is_read_only ) : ?>
				<footer class="zim-w-composer zim-w-composer--readonly" id="zim-w-readonly-note" hidden style="display:none">
					<div class="zim-w-readonly-msg">
						<svg class="zim-w-ico" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
						<span><?php echo esc_html__( 'Read-only on this shared device. You can read announcements, but can’t send messages.', 'zorderz' ); ?></span>
					</div>
				</footer>
				<?php else : ?>
				<footer class="zim-w-composer" id="zim-w-composer" hidden style="display:none">
					<div class="zim-w-attach-chips" id="zim-w-attach-chips"></div>
					<div class="zim-w-composer-row">
						<button type="button" class="zim-w-icon-btn" id="zim-w-attach-btn" title="<?php esc_attr_e( 'Attach', 'zorderz' ); ?>" aria-label="<?php esc_attr_e( 'Attach', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg></button>
						<input type="file" id="zim-w-file-input" hidden accept="image/jpeg,image/png,image/webp,image/gif,image/heic,image/heif,application/pdf">
						<textarea
							id="zim-w-input"
							rows="1"
							placeholder="<?php echo esc_attr( class_exists( 'ZIM_Doc_Shares' ) && ZIM_Doc_Shares::ready() ? __( 'Type a message… use @ to mention, #number for an estimate', 'zorderz' ) : __( 'Type a message… use @ to mention', 'zorderz' ) ); ?>"
							inputmode="text"
							enterkeyhint="send"></textarea>
						<button type="button" class="zim-w-send-btn" id="zim-w-send-btn" aria-label="<?php esc_attr_e( 'Send', 'zorderz' ); ?>" disabled><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg></button>
					</div>
					<div class="zim-w-mention-pop" id="zim-w-mention-pop" hidden style="display:none"></div>
				</footer>
				<?php endif; ?>
			</main>

			<!-- Settings overlay -->
			<div class="zim-w-overlay" id="zim-w-settings" hidden style="display:none">
				<div class="zim-w-overlay-card" role="dialog" aria-label="<?php esc_attr_e( 'Settings', 'zorderz' ); ?>">
					<header class="zim-w-overlay-hdr">
						<h4><?php esc_html_e( 'Settings', 'zorderz' ); ?></h4>
						<button type="button" class="zim-w-icon-btn" id="zim-w-settings-close" aria-label="<?php esc_attr_e( 'Close', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
					</header>
					<div class="zim-w-overlay-body">
						<label class="zim-w-field">
							<span><?php esc_html_e( 'Quiet hours start', 'zorderz' ); ?></span>
							<input type="time" id="zim-w-quiet-start" value="<?php echo esc_attr( $quiet['start'] ); ?>">
						</label>
						<label class="zim-w-field">
							<span><?php esc_html_e( 'Quiet hours end', 'zorderz' ); ?></span>
							<input type="time" id="zim-w-quiet-end" value="<?php echo esc_attr( $quiet['end'] ); ?>">
						</label>
						<p class="zim-w-help"><?php esc_html_e( 'During quiet hours your phone stays silent. When they end, one notice sums up what came in.', 'zorderz' ); ?></p>
						<button type="button" class="zim-w-primary-btn" id="zim-w-quiet-save"><?php esc_html_e( 'Save', 'zorderz' ); ?></button>
						<p class="zim-w-help" id="zim-w-quiet-said" role="status"></p>
					</div>
				</div>
			</div>

			<!-- New channel overlay (admins only) -->
			<?php if ( $is_site_admin ) : ?>
			<div class="zim-w-overlay" id="zim-w-channel-modal" hidden style="display:none">
				<div class="zim-w-overlay-card" role="dialog" aria-label="<?php esc_attr_e( 'New channel', 'zorderz' ); ?>">
					<header class="zim-w-overlay-hdr">
						<h4><?php esc_html_e( 'New channel', 'zorderz' ); ?></h4>
						<button type="button" class="zim-w-icon-btn" id="zim-w-channel-close" aria-label="<?php esc_attr_e( 'Close', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
					</header>
					<div class="zim-w-overlay-body">
						<label class="zim-w-field">
							<span><?php esc_html_e( 'Name', 'zorderz' ); ?></span>
							<input type="text" id="zim-w-channel-slug" placeholder="q4-planning" maxlength="60" autocomplete="off">
						</label>
						<label class="zim-w-field">
							<span><?php esc_html_e( 'Description', 'zorderz' ); ?></span>
							<input type="text" id="zim-w-channel-desc" placeholder="<?php esc_attr_e( 'Q4 planning', 'zorderz' ); ?>" maxlength="500">
						</label>
						<label class="zim-w-field zim-w-field--row">
							<input type="checkbox" id="zim-w-channel-private">
							<span><?php esc_html_e( 'Private (invite-only)', 'zorderz' ); ?></span>
						</label>
						<button type="button" class="zim-w-primary-btn" id="zim-w-channel-create"><?php esc_html_e( 'Create', 'zorderz' ); ?></button>
					</div>
				</div>
			</div>
			<?php endif; ?>

			<!-- New DM overlay -->
			<div class="zim-w-overlay" id="zim-w-dm-modal" hidden style="display:none">
				<div class="zim-w-overlay-card" role="dialog" aria-label="<?php esc_attr_e( 'New DM', 'zorderz' ); ?>">
					<header class="zim-w-overlay-hdr">
						<h4 id="zim-w-dm-title"><?php esc_html_e( 'New direct message', 'zorderz' ); ?></h4>
						<button type="button" class="zim-w-icon-btn" id="zim-w-dm-close" aria-label="<?php esc_attr_e( 'Close', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
					</header>
					<div class="zim-w-overlay-body">
						<input type="text" id="zim-w-dm-search" placeholder="<?php esc_attr_e( 'Search people…', 'zorderz' ); ?>" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false">
						<ul class="zim-w-list zim-w-list--picker" id="zim-w-dm-candidates"></ul>
						<p class="zim-w-help" id="zim-w-dm-said" role="status"></p>
					</div>
				</div>
			</div>

			<!-- Document side panel -->
			<div class="zim-w-overlay" id="zim-w-preview-panel" hidden style="display:none">
				<div class="zim-w-overlay-card zim-w-overlay-card--side" role="dialog" aria-label="<?php esc_attr_e( 'Preview', 'zorderz' ); ?>">
					<header class="zim-w-overlay-hdr">
						<h4 id="zim-w-preview-title"><?php esc_html_e( 'Preview', 'zorderz' ); ?></h4>
						<button type="button" class="zim-w-icon-btn" id="zim-w-preview-close" aria-label="<?php esc_attr_e( 'Close', 'zorderz' ); ?>"><svg class="zim-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg></button>
					</header>
					<div class="zim-w-overlay-body" id="zim-w-preview-body"></div>
				</div>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}
}
