<?php
/**
 * ZSCH_Widget — the calendar UI (dashboard widget + full-page).
 *
 * Renders a lightweight HTML skeleton and enqueues the calendar JS/CSS. All
 * data loads asynchronously over the REST API (zorderz/v1/scheduler) after paint, matching
 * the Widget_App_Interface contract ("return lightweight HTML; load heavy data
 * via AJAX").
 *
 * should_render() mirrors Messaging: hide entirely under Analytics customer-facing mode.
 *
 * THE CONNECTED CALENDARS CARD: a ⚙ header button + modal where a user connects
 * their own Google / Microsoft calendars as conflict calendars. Rendered only for
 * write-capable users (the kiosk never sees it) and only when the feature is on and
 * a provider is set up. It has its own small files (connections.js / .css).
 *
 * THE TABS. It opens on the Week (ZSCH_Booking::board(), drawn by board.js): one
 * row a person, booked visits by street and town, everything else as busy time.
 * Month is the calendar with its editor; Days off is where a person paints the
 * hours they are free or busy. The Week shows everyone's busy time, so the Team
 * tab is only there for a site that asks for it (`zsch_team_tab`).
 *
 * An account in Privacy View sees the Week alone: the other tabs, Sync and the
 * connected calendars read routes that are closed to it.
 *
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Widget {

	/**
	 * Whether the scheduler should render at all for the current request.
	 * Hidden when Analytics's customer-facing mode is active (never a visible
	 * refusal). Degrades to "true" when Analytics isn't installed.
	 *
	 * @return bool
	 */
	public static function should_render() {
		$user_id = get_current_user_id();
		// Customer-facing ("kiosk display") mode is published by the analytics app
		// through the `zdz_customer_facing_active` filter (default false). When active
		// the scheduler hides entirely (never a visible refusal). No analytics app, or
		// nothing hooking the filter → not customer-facing, so this stays visible.
		if ( (bool) apply_filters( 'zdz_customer_facing_active', false, $user_id ) ) {
			return false;
		}
		// Filter hook so the platform can force-hide without a hard dependency.
		return (bool) apply_filters( 'zsch_should_render', true, $user_id );
	}

	/**
	 * Enqueue assets + render the skeleton.
	 *
	 * @param int    $user_id
	 * @param string $context 'inline' | 'fullpage'
	 * @return string|null
	 */
	public function render_dashboard_widget( $user_id, $context = 'inline' ) {
		if ( ! self::should_render() ) {
			return null;
		}

		// Cache-busting version = the app's version + the file's modification time, so
		// a cache or a service worker never serves an older file after an update.
		$css_path = ZSCH_PLUGIN_DIR . 'assets/css/widget.css';
		$js_path  = ZSCH_PLUGIN_DIR . 'assets/js/widget.js';
		$css_ver  = ZSCH_VERSION . ( file_exists( $css_path ) ? '.' . filemtime( $css_path ) : '' );
		$js_ver   = ZSCH_VERSION . ( file_exists( $js_path ) ? '.' . filemtime( $js_path ) : '' );

		wp_enqueue_style(
			'zsch-widget-css',
			ZSCH_PLUGIN_URL . 'assets/css/widget.css',
			array(),
			$css_ver
		);
		// The week board first: the calendar script mounts it on the Week tab, and opens on the Month without it.
		if ( class_exists( 'ZSCH_Book_Assets' ) ) {
			ZSCH_Book_Assets::enqueue_board();
		}
		wp_enqueue_script(
			'zsch-widget-js',
			ZSCH_PLUGIN_URL . 'assets/js/widget.js',
			array(),
			$js_ver,
			true
		);
		// Decided before anything is enqueued or handed to the page.
		$one       = class_exists( 'ZJOB_Book' ) && ZJOB_Book::on( (int) $user_id );   // one person runs everything
		if ( $one && class_exists( 'ZSCH_Book_Assets' ) ) {
			wp_enqueue_script( 'zsch-days-off-js', ZSCH_PLUGIN_URL . 'assets/js/days-off.js', array( 'zsch-widget-js', 'zsch-visits-js' ), ZSCH_Book_Assets::ver( 'assets/js/days-off.js' ), true );
		}
		$pv        = class_exists( 'ZSCH_Privacy_View' ) && ZSCH_Privacy_View::is_on( (int) $user_id );
		$can_write = zsch_user_can_write( $user_id );
		$is_admin  = ZSCH_Appointments::viewer_is_admin( $user_id );
		$sync_on   = ! $pv && class_exists( 'ZSCH_Graph' ) && ZSCH_Graph::is_available();

		// Connected Calendars card: flag + config + write-capable user
		// (the read-only kiosk never sees the button, the modal, or the URLs).
		$invites    = ! class_exists( 'ZSCH_Editor' ) || ZSCH_Editor::invites();
		$conncal_on = $can_write
			&& ! $pv
			&& class_exists( 'ZSCH_OAuth' )
			&& ZSCH_OAuth::feature_enabled();

		if ( $conncal_on ) {
			$cjs_path  = ZSCH_PLUGIN_DIR . 'assets/js/connections.js';
			$ccss_path = ZSCH_PLUGIN_DIR . 'assets/css/connections.css';
			wp_enqueue_style(
				'zsch-connections-css',
				ZSCH_PLUGIN_URL . 'assets/css/connections.css',
				array( 'zsch-widget-css' ),
				ZSCH_VERSION . ( file_exists( $ccss_path ) ? '.' . filemtime( $ccss_path ) : '' )
			);
			wp_enqueue_script(
				'zsch-connections-js',
				ZSCH_PLUGIN_URL . 'assets/js/connections.js',
				array( 'zsch-widget-js' ),
				ZSCH_VERSION . ( file_exists( $cjs_path ) ? '.' . filemtime( $cjs_path ) : '' ),
				true
			);
		}

		wp_localize_script( 'zsch-widget-js', 'zschData', array(
			'restUrl'   => ZSCH_REST::base_url(),
			'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'userId'    => (int) $user_id,
			'canWrite'  => (bool) $can_write,
			'isAdmin'   => (bool) $is_admin,
			'isReadOnly'=> zsch_user_is_read_only( $user_id ),
			// Is the company's Outlook sync on, and does this person's own calendar go there? Only the second promises them anything.
			'syncCompany' => (bool) $sync_on,
			'syncOn'    => $sync_on && '' !== ZSCH_Graph::mailbox_for_user( $user_id ),
			'tz'        => ZSCH_Settings::default_tz(),
			'context'   => $context,
			'appId'     => ZSCH_APP_ID,
			'pv'        => (bool) $pv,
			// Is there a Jobs app whose Projects an appointment can be attached to?
			'projects'  => ! $pv && class_exists( 'ZSCH_Editor' ) && ZSCH_Editor::has_projects(),
			// Do appointments go into people's own calendars here? Then the editor says for each person whether this one is there.
			'calendars' => ! $pv && class_exists( 'ZSCH_Writeback' ) && ZSCH_Writeback::is_enabled(),
			'words'     => self::words(),
			// The Month: a strip of weeks, a week and a day. A site that would rather have a plain month grid sets the
			// option zsch_views_v2 to 'no'.
			'viewsV2'   => $one ? 'yes' === get_option( 'zsch_views_v2', '' ) : ( get_option( 'zsch_views_v2', 'yes' ) !== 'no' ),   // one person has the plain one
			'one'       => $one,
			'weekStart' => ZSCH_Booking::week_start(),
			'paint'     => ZSCH_Visits::paint_hours(),
			// Connected Calendars (absent/false when flag is down; the
			// start URLs are nonce-armed per session and carry NO secrets).
			'conncal'   => $conncal_on ? array(
				'enabled'        => true,
				'providers'      => ZSCH_OAuth::providers_available(),
				'startGoogle'    => ZSCH_OAuth::start_url( 'google' ),
				'startMicrosoft' => ZSCH_OAuth::start_url( 'microsoft' ),
			) : array( 'enabled' => false ),
		) );

		$embed_class = ! empty( $_GET['zdz_embed'] ) ? ' zsch-w--embed' : '';

		$paint = ZSCH_Visits::paint_hours();
		ob_start();
		?>
		<div class="zsch-w zsch-w--<?php echo esc_attr( $context ); ?><?php echo esc_attr( $embed_class ); ?>" id="zsch-widget" data-user-id="<?php echo (int) $user_id; ?>">

			<header class="zsch-w-hdr">
				<div class="zsch-w-hdr-left">
					<span class="zsch-w-logo">
						<svg class="zsch-w-ico" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
						Schedule
					</span>
					<div class="zsch-w-nav">
						<button type="button" class="zsch-w-navbtn" id="zsch-prev" aria-label="Previous"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg></button>
						<button type="button" class="zsch-w-today" id="zsch-today">Today</button>
						<button type="button" class="zsch-w-navbtn" id="zsch-next" aria-label="Next"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></button>
						<span class="zsch-w-period" id="zsch-period"></span>
					</div>
				</div>
				<div class="zsch-w-hdr-right">
					<div class="zsch-w-tabs" role="tablist">
						<button type="button" class="zsch-w-tab is-active" data-view="board" role="tab"><?php esc_html_e( 'Week', 'zorderz' ); ?></button>
						<?php if ( ! $pv ) : ?>
						<button type="button" class="zsch-w-tab" data-view="month" role="tab"><?php esc_html_e( 'Month', 'zorderz' ); ?></button>
						<button type="button" class="zsch-w-tab" data-view="availability" role="tab"><?php esc_html_e( 'Days off', 'zorderz' ); ?></button>
						<?php endif; ?>
						<?php if ( ! $pv && apply_filters( 'zsch_team_tab', false, (int) $user_id ) ) : ?>
						<button type="button" class="zsch-w-tab" data-view="team" role="tab"><?php esc_html_e( 'Team', 'zorderz' ); ?></button>
						<?php endif; ?>
					</div>
					<?php if ( $conncal_on ) : ?>
						<button type="button" class="zsch-w-icon-btn" id="zsch-conncal-btn" title="Connected calendars" aria-label="Connected calendars">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/><path d="M9 16l2 2 4-4"/></svg>
						</button>
					<?php endif; ?>
					<?php if ( $sync_on ) : ?>
						<button type="button" class="zsch-w-icon-btn" id="zsch-sync" title="Sync with Outlook now" aria-label="Sync with Outlook">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 2v6h-6"/><path d="M3 12a9 9 0 0 1 15-6.7L21 8"/><path d="M3 22v-6h6"/><path d="M21 12a9 9 0 0 1-15 6.7L3 16"/></svg>
						</button>
					<?php endif; ?>
					<?php if ( $can_write && ! $pv ) : ?>
						<?php if ( $one ) : // a visit is what goes on the calendar, and one button puts it there ?>
						<button type="button" class="zsch-w-add" id="zsch-add" data-book="1"><?php esc_html_e( '+ Book', 'zorderz' ); ?></button>
						<?php else : ?>
						<button type="button" class="zsch-w-add" id="zsch-add">+ New</button>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</header>

			<?php if ( zsch_user_is_read_only( $user_id ) ) : ?>
				<div class="zsch-w-readonly-banner">
					<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
					View only: the shared device can see the team calendar but can't make changes.
				</div>
			<?php endif; ?>

			<?php /* Who asks for another time, and what became of what this person asked for (book.js draws it). */ ?>
			<div class="zsch-w-asks" id="zsch-asks" role="region" aria-label="<?php esc_attr_e( 'Another time', 'zorderz' ); ?>" hidden></div>

			<!-- Filter chips (scope) -->
			<div class="zsch-w-filters<?php echo $one ? ' is-one' : ''; ?>" id="zsch-filters">
				<button type="button" class="zsch-w-chip is-active" data-scope="all">All</button>
				<button type="button" class="zsch-w-chip" data-scope="personal">My appointments</button>
				<button type="button" class="zsch-w-chip" data-scope="shared">Team calendar</button>
				<span class="zsch-w-legend" id="zsch-legend"></span>
			</div>

			<!-- Main panes -->
			<main class="zsch-w-body">
				<section class="zsch-w-pane is-active" id="zsch-pane-board" role="tabpanel" aria-label="<?php esc_attr_e( 'Week', 'zorderz' ); ?>">
					<div id="zsch-board"></div>
				</section>

				<section class="zsch-w-pane<?php echo $one ? ' is-dots' : ''; ?>" id="zsch-pane-month" role="tabpanel" aria-label="<?php esc_attr_e( 'Month', 'zorderz' ); ?>" hidden>
					<!-- Month strip → week row → day drill-down.
					     Hidden until JS confirms viewsV2; the plain grid below is for a
					     site that turned it off. All navigation is TAP-driven with
					     visible chevrons (WCAG 2.5.1/F105); swipe is enhancement-only. -->
					<div class="zsch-casc" id="zsch-casc" hidden>
						<div class="zsch-casc-line zsch-casc-line--strip">
							<button type="button" class="zsch-casc-chev" id="zsch-casc-mprev" aria-label="Previous month"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg></button>
							<div class="zsch-casc-strip" id="zsch-casc-strip" role="group" aria-label="Month overview: tap a week to load it below"></div>
							<button type="button" class="zsch-casc-chev" id="zsch-casc-mnext" aria-label="Next month"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg></button>
						</div>
						<div class="zsch-casc-line zsch-casc-line--wklabel">
							<button type="button" class="zsch-casc-chev zsch-casc-chev--wk" id="zsch-casc-wprev" aria-label="Previous week"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="15 18 9 12 15 6"/></svg></button>
							<span class="zsch-casc-wklabel" id="zsch-casc-wklabel" aria-live="polite"></span>
							<button type="button" class="zsch-casc-chev zsch-casc-chev--wk" id="zsch-casc-wnext" aria-label="Next week"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="9 18 15 12 9 6"/></svg></button>
						</div>
						<div class="zsch-casc-week" id="zsch-casc-week" role="group" aria-label="Days of the selected week"></div>
						<div class="zsch-casc-day" id="zsch-casc-day" role="region" hidden></div>
					</div>
					<div class="zsch-w-grid-head" id="zsch-grid-head"></div>
					<div class="zsch-w-grid" id="zsch-grid"></div>
				</section>

				<section class="zsch-w-pane<?php echo $one ? ' is-one' : ''; ?>" id="zsch-pane-availability" role="tabpanel" aria-label="My availability" hidden>
					<?php if ( $one ) : // which days, from and to: assets/js/days-off.js. What a team paints stays in the page, unseen, for the script that knows it. ?>
					<div id="zsch-days-off"></div>
					<?php endif; ?>
					<div class="zsch-w-avail-toolbar">
						<p class="zsch-w-hint">Pick <strong>Free</strong>, <strong>Busy</strong>, or <strong>Clear</strong>, then <strong>drag down a day</strong> to paint your hours (<?php echo esc_html( ZSCH_Visits::range_label( sprintf( '%02d:00', $paint['first'] ), sprintf( '%02d:00', $paint['last'] ) ) ); ?>). One day at a time; hold a day to edit it larger. Or tap <strong>Dictate</strong> to say it, e.g. &ldquo;free Monday to Wednesday.&rdquo;</p>
						<div class="zsch-w-avail-actions" role="group" aria-label="Paint mode">
							<button type="button" class="zsch-w-pill is-active" id="zsch-paint-open" data-kind="open" aria-pressed="true">Free</button>
							<button type="button" class="zsch-w-pill" id="zsch-paint-busy" data-kind="busy" aria-pressed="false">Busy</button>
							<button type="button" class="zsch-w-pill" id="zsch-paint-clear" data-kind="clear" aria-pressed="false">Clear</button>
							<button type="button" class="zsch-w-pill zsch-w-pill--ghost" id="zsch-dictate">&#127908; Dictate</button>
						</div>
					</div>
					<div class="zsch-w-avail-statusrow">
						<span class="zsch-w-avail-mode" id="zsch-avail-mode">Painting: Free</span>
						<span class="zsch-w-avail-legend">
							<span class="zsch-w-legend-item"><span class="zsch-w-legend-sw zsch-w-legend-sw--free"></span>Free</span>
							<span class="zsch-w-legend-item"><span class="zsch-w-legend-sw zsch-w-legend-sw--busy"></span>Busy</span>
							<span class="zsch-w-legend-item"><span class="zsch-w-legend-sw zsch-w-legend-sw--none"></span>Not set</span>
						</span>
					</div>
					<div class="zsch-w-grid-head" id="zsch-avail-head"></div>
					<div class="zsch-w-grid zsch-w-grid--avail" id="zsch-avail-grid"></div>
				</section>

				<section class="zsch-w-pane" id="zsch-pane-team" role="tabpanel" aria-label="Team availability" hidden>
					<div class="zsch-w-team" id="zsch-team"></div>
				</section>
			</main>

			<!-- Loading / empty overlays -->
			<div class="zsch-w-loading" id="zsch-loading" hidden><span class="zsch-w-spin"></span> Loading…</div>

			<!-- Event editor modal -->
			<div class="zsch-w-modal<?php echo $one ? ' is-one' : ''; ?>" id="zsch-modal" hidden>
				<div class="zsch-w-modal-card" role="dialog" aria-modal="true" aria-labelledby="zsch-modal-title">
					<header class="zsch-w-modal-hdr">
						<h3 id="zsch-modal-title">New appointment</h3>
						<button type="button" class="zsch-w-icon-btn" id="zsch-modal-close" aria-label="Close">✕</button>
					</header>
					<div class="zsch-w-modal-body">
						<?php /* Opened from a job: what it was filled in from, and times its person is free. */ ?>
						<div class="zsch-w-from" id="zsch-from" hidden>
							<p class="zsch-w-hint" id="zsch-from-line"></p>
							<div class="zsch-w-slots" id="zsch-from-slots" role="group" aria-label="<?php esc_attr_e( 'Free times', 'zorderz' ); ?>"></div>
						</div>
						<label class="zsch-w-field">
							<span><?php echo esc_html( $one ? __( 'What is it? (optional)', 'zorderz' ) : 'Title' ); ?></span>
							<input type="text" id="zsch-f-title" autocomplete="off" placeholder="<?php echo esc_attr( $one ? __( 'Dentist, or pick up material', 'zorderz' ) : 'e.g. Install, Job #4821' ); ?>">
						</label>
						<?php /* A time somebody else set is seen here, and asked about. */ ?>
						<div class="zsch-w-from" id="zsch-ask-time" hidden>
							<p class="zsch-w-hint" id="zsch-ask-time-line"></p>
							<button type="button" class="zsch-w-btn" id="zsch-ask-time-go"><?php esc_html_e( 'Ask for another time', 'zorderz' ); ?></button>
						</div>
						<div class="zsch-w-field-row">
							<label class="zsch-w-field">
								<span>Starts</span>
								<input type="datetime-local" id="zsch-f-start">
							</label>
							<label class="zsch-w-field">
								<span>Ends</span>
								<input type="datetime-local" id="zsch-f-end">
							</label>
						</div>
						<label class="zsch-w-check"><input type="checkbox" id="zsch-f-allday"> All day</label>
						<label class="zsch-w-field">
							<span><?php echo esc_html( $one ? __( 'Where? (optional)', 'zorderz' ) : 'Location' ); ?></span>
							<input type="text" id="zsch-f-location" autocomplete="off" placeholder="Address or place">
						</label>
						<?php /* Which Project it is for: drawn by the script once it has asked (ZSCH_Editor). */ ?>
						<div class="zsch-w-field zsch-w-office" id="zsch-project" role="group" aria-label="<?php esc_attr_e( 'Project', 'zorderz' ); ?>" hidden></div>
						<div class="zsch-w-field-row zsch-w-office">
							<label class="zsch-w-field">
								<span>Calendar</span>
								<select id="zsch-f-scope">
									<option value="personal">My calendar (private)</option>
									<option value="shared">Team calendar (shared)</option>
								</select>
							</label>
							<label class="zsch-w-field">
								<span>Show as</span>
								<select id="zsch-f-busy">
									<option value="busy">Busy</option>
									<option value="free">Free</option>
									<option value="tentative">Tentative</option>
									<option value="oof">Out of office</option>
								</select>
							</label>
						</div>
						<?php /* Repeats: the options are rebuilt in the browser from the chosen
						  * START date, and each option's value is the RRULE itself, so what
						  * the browser sends is exactly what the server validates. A rule
						  * none of the presets match is shown as "Custom" and preserved. */ ?>
						<label class="zsch-w-field">
							<span>Repeats</span>
							<select id="zsch-f-repeat">
								<option value="">Does not repeat</option>
							</select>
							<p class="zsch-w-hint" id="zsch-f-repeat-note" hidden></p>
						</label>
						<label class="zsch-w-field">
							<span>Notes</span>
							<textarea id="zsch-f-body" rows="2" placeholder="Optional details"></textarea>
						</label>
						<?php /* The people with an account who are on it. Adding one shows them the whole appointment, a private one too,
						  * and the hint says so before the press. */ ?>
						<div class="zsch-w-field zsch-w-office" id="zsch-people" role="group" aria-labelledby="zsch-people-h">
							<span id="zsch-people-h"><?php esc_html_e( 'People', 'zorderz' ); ?></span>
							<div class="zsch-w-people" id="zsch-people-on"></div>
							<?php if ( $can_write ) : ?>
							<button type="button" class="zsch-w-btn zsch-w-btn--ghost zsch-w-people-add" id="zsch-people-add" aria-expanded="false" aria-controls="zsch-people-list"><?php esc_html_e( '+ Add someone', 'zorderz' ); ?></button>
							<div class="zsch-w-people" id="zsch-people-list" hidden></div>
							<p class="zsch-w-hint" id="zsch-people-hint" hidden><?php esc_html_e( 'Whoever you add sees this appointment, with its notes and place, and counts as busy then.', 'zorderz' ); ?></p>
							<?php endif; ?>
							<p class="zsch-w-hint" id="zsch-people-note" role="status" aria-live="polite"></p>
							<p class="zsch-w-hint" id="zsch-invited" hidden></p>
						</div>
						<?php if ( $invites ) : ?>
						<label class="zsch-w-field zsch-w-office">
							<span>Invite (emails, comma-separated)</span>
							<input type="text" id="zsch-f-attendees" autocomplete="off" placeholder="name@example.com, …">
						</label>
						<?php endif; ?>
						<p class="zsch-w-sync-note zsch-w-office" id="zsch-sync-note"></p>
					</div>
					<footer class="zsch-w-modal-ftr">
						<button type="button" class="zsch-w-btn zsch-w-btn--danger" id="zsch-delete" hidden>Delete</button>
						<span style="flex:1"></span>
						<button type="button" class="zsch-w-btn zsch-w-btn--ghost" id="zsch-cancel">Cancel</button>
						<button type="button" class="zsch-w-btn zsch-w-btn--primary" id="zsch-save">Save</button>
					</footer>
				</div>
			</div>

			<!-- Dictation modal — uses the DEVICE's own dictation, not an in-app recorder -->
			<div class="zsch-w-modal" id="zsch-dictate-modal" hidden>
				<div class="zsch-w-modal-card zsch-w-modal-card--sm" role="dialog" aria-modal="true">
					<header class="zsch-w-modal-hdr">
						<h3>Say your availability</h3>
						<button type="button" class="zsch-w-icon-btn" id="zsch-dictate-close" aria-label="Close">✕</button>
					</header>
					<div class="zsch-w-modal-body">
						<p class="zsch-w-hint">Tap the box, then use your device's dictation to speak it, or just type. For example: <em>"open June 16 to June 18"</em> or <em>"busy next Monday."</em></p>
						<div class="zsch-w-dictate-row">
							<input type="text" id="zsch-dictate-input" placeholder="open Monday to Wednesday" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" enterkeyhint="done">
						</div>
						<p class="zsch-w-dictate-tip" id="zsch-dictate-tip"></p>
						<div class="zsch-w-dictate-preview" id="zsch-dictate-preview"></div>
					</div>
					<footer class="zsch-w-modal-ftr">
						<span style="flex:1"></span>
						<button type="button" class="zsch-w-btn zsch-w-btn--ghost" id="zsch-dictate-cancel">Cancel</button>
						<button type="button" class="zsch-w-btn zsch-w-btn--primary" id="zsch-dictate-apply">Apply</button>
					</footer>
				</div>
			</div>

			<!-- Day-detail popover: all events for one day, per person -->
			<div class="zsch-w-modal" id="zsch-day-modal" hidden>
				<div class="zsch-w-modal-card zsch-w-modal-card--sm" role="dialog" aria-modal="true" aria-labelledby="zsch-day-title">
					<header class="zsch-w-modal-hdr">
						<h3 id="zsch-day-title">Day</h3>
						<button type="button" class="zsch-w-icon-btn" id="zsch-day-close" aria-label="Close">✕</button>
					</header>
					<div class="zsch-w-modal-body zsch-w-day-body" id="zsch-day-body"></div>
					<footer class="zsch-w-modal-ftr">
						<button type="button" class="zsch-w-btn zsch-w-btn--primary" id="zsch-day-add">+ Add on this day</button>
						<span style="flex:1"></span>
						<button type="button" class="zsch-w-btn zsch-w-btn--ghost" id="zsch-day-done">Done</button>
					</footer>
				</div>
			</div>

			<?php if ( $conncal_on ) : ?>
			<!-- Connected Calendars card -->
			<div class="zsch-w-modal" id="zsch-conncal-modal" hidden>
				<div class="zsch-w-modal-card" role="dialog" aria-modal="true" aria-labelledby="zsch-conncal-title">
					<header class="zsch-w-modal-hdr">
						<h3 id="zsch-conncal-title">Connected calendars</h3>
						<button type="button" class="zsch-w-icon-btn" id="zsch-conncal-close" aria-label="Close">✕</button>
					</header>
					<div class="zsch-w-modal-body">
						<p class="zsch-w-hint">Link your own calendars (personal Google, another Microsoft&nbsp;365 account) so the team scheduler knows when you're busy outside this app. Only you see event details; teammates just see busy time<?php echo '.'; ?></p>
						<div class="zsch-conncal-list" id="zsch-conncal-list" aria-live="polite">
							<p class="zsch-conncal-empty">Loading…</p>
						</div>
					</div>
					<footer class="zsch-w-modal-ftr zsch-conncal-ftr">
						<button type="button" class="zsch-w-btn zsch-w-btn--primary" id="zsch-conncal-google" hidden>Connect Google Calendar</button>
						<button type="button" class="zsch-w-btn zsch-w-btn--primary" id="zsch-conncal-ms" hidden>Connect Microsoft Calendar</button>
						<span style="flex:1"></span>
						<button type="button" class="zsch-w-btn zsch-w-btn--ghost" id="zsch-conncal-done">Done</button>
					</footer>
				</div>
			</div>
			<?php endif; ?>

			<div class="zsch-w-toast" id="zsch-toast" role="status" aria-live="polite" hidden></div>
		</div>
		<?php
		// ── Inline boot guarantee ──────────────────────────────────
		// This inline script ships INSIDE the widget HTML, so the theme's
		// renderWidgets() re-executes it even when the page shell is cached. Its
		// job: make sure widget.js actually loaded and initialized. If, a moment
		// after render, the calendar grid is still empty (because a stale cache /
		// optimizer prevented the enqueued widget.js from running), it
		// dynamically (re)injects widget.js with a fresh cache-busting query so
		// the calendar always comes up — with no need for the user to clear any
		// cache. Idempotent and self-limiting.
		$boot_js_src = esc_url( ZSCH_PLUGIN_URL . 'assets/js/widget.js' );
		$boot_ver    = esc_js( $js_ver );
		?>
		<script data-no-optimize="1" data-no-defer="1" data-cfasync="false" data-nitro-exclude>
		(function () {
			var SRC = <?php echo wp_json_encode( $boot_js_src ); ?>;
			var VER = <?php echo wp_json_encode( $boot_ver ); ?>;
			// It opens on the Week, so the month grid stays empty until somebody goes there: a drawn week counts too.
			function gridReady() {
				var g = document.getElementById('zsch-grid');
				return (g && g.children && g.children.length > 0) || !!document.querySelector('#zsch-board .zsch-bd');
			}
			function alreadyLoading() {
				return !!document.querySelector('script[data-zsch-fallback]');
			}
			function injectFresh() {
				if (alreadyLoading()) { return; }
				var s = document.createElement('script');
				// Cache-bust hard: file-version + a load-time stamp so neither the
				// browser cache, a CDN, nor a service worker can serve a stale copy.
				s.src = SRC + (SRC.indexOf('?') > -1 ? '&' : '?') + 'ver=' + encodeURIComponent(VER) + '&cb=' + Date.now();
				s.async = true;
				s.setAttribute('data-zsch-fallback', '1');
				s.setAttribute('data-no-optimize', '1');
				s.setAttribute('data-cfasync', 'false');
				document.body.appendChild(s);
			}
			// Give the normally-enqueued widget.js a chance first; if the grid is
			// still empty shortly after, force a fresh copy. Re-check a couple of
			// times to cover slow networks, then stop.
			var tries = 0;
			function check() {
				if (gridReady()) { return; }
				injectFresh();
				if (++tries < 4) { setTimeout(check, 700); }
			}
			setTimeout(check, 600);
		})();
		</script>
		<?php
		return ob_get_clean();
	}

	/** The words the calendar script writes in the editor: opened from a job, who is on it, and which Project it is for. */
	private static function words(): array {
		return array(
			/* translators: %s: the Project's code */
			'from'      => __( 'Filled in from %s.', 'zorderz' ),
			'from_job'  => __( 'Filled in from the job.', 'zorderz' ),
			/* translators: %s: a person's name */
			'for_owner' => __( 'It goes on %s\'s calendar.', 'zorderz' ),
			'free'      => __( 'Free times:', 'zorderz' ),
			'gone'      => __( 'That appointment is not there any more.', 'zorderz' ),
			// one person: time of their own
			'own_new'   => __( 'Block time for yourself', 'zorderz' ),
			'own_edit'  => __( 'Change this time', 'zorderz' ),
			'own_blank' => __( 'Busy', 'zorderz' ),
			'own_add'   => __( '+ Book', 'zorderz' ),
			'off'       => __( 'Off', 'zorderz' ),
			'off_says'  => __( 'Pick the days you do not work. Book a visit on one of them, and you are asked first.', 'zorderz' ),
			'off_first' => __( 'First day off', 'zorderz' ),
			'off_last'  => __( 'Last day off', 'zorderz' ),
			'off_pick'  => __( 'Pick the days first', 'zorderz' ),
			/* translators: %s: the days ("Mon Jan 4", "Mon Jan 4 to Fri Jan 8") */
			'off_take'  => __( 'Take %s off', 'zorderz' ),
			/* translators: 1: the first day, 2: the last day */
			'off_span'  => __( '%1$s to %2$s', 'zorderz' ),
			/* translators: %s: the days */
			'off_done'  => __( 'You are off: %s.', 'zorderz' ),
			/* translators: %s: visits and their days */
			'off_booked' => __( 'Booked on those days already: %s.', 'zorderz' ),
			/* translators: 1: what a visit is for, 2: its day */
			'off_visit' => __( '%1$s on %2$s', 'zorderz' ),
			'off_coming' => __( 'Your days off', 'zorderz' ),
			'off_none'  => __( 'None yet.', 'zorderz' ),
			'off_remove' => __( 'Remove', 'zorderz' ),
			'off_failed' => __( 'That did not work. Try again.', 'zorderz' ),
			// who is on it
			/* translators: %s: a person's name */
			'you'       => __( '%s (you)', 'zorderz' ),
			/* translators: %s: a person's name */
			'remove'    => __( 'Remove %s', 'zorderz' ),
			'checking'  => __( 'Seeing who is free…', 'zorderz' ),
			'free_word' => __( 'Free', 'zorderz' ),
			'busy_word' => __( 'Busy', 'zorderz' ),
			/* translators: %s: times ("9 to 10 AM") */
			'busy_at'   => __( 'Busy %s', 'zorderz' ),
			'day_off'   => __( 'Day off', 'zorderz' ),
			'all_on'    => __( 'Everybody is on it already.', 'zorderz' ),
			'no_people' => __( 'The team could not be read. Try again.', 'zorderz' ),
			'time_stays' => __( 'Until somebody says yes to another one, it stays.', 'zorderz' ),
			'every_day' => __( 'It repeats: whoever is added or removed here is so on every day of it.', 'zorderz' ),
			/* translators: %s: a person's name */
			'not_added' => __( '%s could not be added.', 'zorderz' ),
			/* translators: %s: a person's name */
			'not_removed' => __( '%s could not be removed. Try again.', 'zorderz' ),
			'not_yours' => __( 'Only whoever made this appointment, the person it belongs to, or an administrator can change who is on it.', 'zorderz' ),
			'test_two'  => __( 'Only the two people this test visit is for can be on it.', 'zorderz' ),
			// whether it is in each person's own calendar (Google, Outlook)
			'cal_synced'  => __( 'Own calendar: added', 'zorderz' ),
			'cal_pending' => __( 'Own calendar: on its way', 'zorderz' ),
			'cal_error'   => __( 'Own calendar: failed, not added', 'zorderz' ),
			'cal_orphan'  => __( 'Own calendar: removed there', 'zorderz' ),
			'cal_off'     => __( 'No own calendar connected', 'zorderz' ),
			/* translators: %s: email addresses */
			'invited'   => __( 'Also invited by email: %s', 'zorderz' ),
			// which Project it is for
			'project'   => __( 'Project', 'zorderz' ),
			'save_first' => __( 'Save this appointment first, then attach it to a project.', 'zorderz' ),
			'take_off'  => __( 'Take off', 'zorderz' ),
			'held'      => __( 'This appointment is on a project you cannot open.', 'zorderz' ),
			'find'      => __( 'Find a project', 'zorderz' ),
			'find_hint' => __( 'Customer, street, or project code', 'zorderz' ),
			'one_of'    => __( 'Is this one of these?', 'zorderz' ),
			'no_match'  => __( 'No projects match that.', 'zorderz' ),
			'has_visit' => __( 'already on the calendar', 'zorderz' ),
			'not_saved' => __( 'That was not saved. Try again.', 'zorderz' ),
		);
	}
}
