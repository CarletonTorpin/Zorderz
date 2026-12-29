<?php
/**
 * ZL_Dashboard: the Leads page of the WordPress admin, and every request about a search and its leads.
 *
 * A SEARCH RUNS ON THE SERVER. The page is answered at once (ajax_start_background) and asks for the progress every few
 * seconds (ajax_poll_batch_progress), so it may be closed meanwhile:
 *
 *   start     run_background_pipeline()   the paid invoices of the look-back, grouped by customer; the product filter
 *                                         read as the lines that match it; the site's own copy narrows the list first
 *   look up   ajax_bg_enrich_chunk()      a few customers a request, from the billing system and the CRM. Each request
 *                                         starts the next one, because a host ends a request after a fixed time
 *   end       ajax_bg_finalize()          the score chooses the leads, the Ai checks them against the product filter and
 *                                         writes their summaries, and a named salesperson's leads are filed to them
 *
 * What one request leaves for the next is kept in transients (ZL_TRANSIENT_TTL), the large ones compressed. The two
 * background requests carry no sign-in: a token made for the one search is their check.
 *
 * The other requests list searches and leads, set a lead's status (apply_contact_status() is the one routine for that),
 * assign, delete, bring the CRM's status over, and save who may do what. The lead groups are ZL_Lead_Groups'.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Dashboard {

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_dashboard_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// A search: started, looked up a few customers at a time, ended, watched
		add_action( 'wp_ajax_zl_start_background',       array( $this, 'ajax_start_background' ) );
		add_action( 'wp_ajax_nopriv_zl_bg_enrich_chunk', array( $this, 'ajax_bg_enrich_chunk' ) );
		add_action( 'wp_ajax_zl_bg_enrich_chunk',        array( $this, 'ajax_bg_enrich_chunk' ) );
		add_action( 'wp_ajax_nopriv_zl_bg_finalize',     array( $this, 'ajax_bg_finalize' ) );
		add_action( 'wp_ajax_zl_bg_finalize',            array( $this, 'ajax_bg_finalize' ) );
		add_action( 'wp_ajax_zl_poll_batch_progress',    array( $this, 'ajax_poll_batch_progress' ) );

		// Its leads
		add_action( 'wp_ajax_zl_get_batch_leads',        array( $this, 'ajax_get_batch_leads' ) );
		add_action( 'wp_ajax_zl_update_contact_status',  array( $this, 'ajax_update_contact_status' ) );
		add_action( 'wp_ajax_zl_delete_batch',           array( $this, 'ajax_delete_batch' ) );
		add_action( 'wp_ajax_zl_send_test_to_nutshell',  array( $this, 'ajax_send_test_to_nutshell' ) );
		add_action( 'wp_ajax_zl_sync_nutshell',          array( $this, 'ajax_sync_nutshell' ) );
		add_action( 'wp_ajax_zl_assign_leads',           array( $this, 'ajax_assign_leads' ) );
		add_action( 'wp_ajax_zl_get_assignable_users',   array( $this, 'ajax_get_assignable_users' ) );
		add_action( 'wp_ajax_zl_my_leads',               array( $this, 'ajax_my_leads' ) );

		// The widget's numbers and its list of searches; who may do what
		add_action( 'wp_ajax_zl_widget_summary',         array( $this, 'ajax_widget_summary' ) );
		add_action( 'wp_ajax_zl_widget_batches',         array( $this, 'ajax_widget_batches' ) );
		add_action( 'wp_ajax_zl_save_permissions',       array( $this, 'ajax_save_permissions' ) );
	}

	// ── Menu ──────────────────────────────────────────────────────────

	/**
	 * The page under the Leads settings menu. 'read' opens it to the app's own roles; render_dashboard() checks further, and
	 * the settings page itself is an administrator's.
	 */
	public function add_dashboard_page() {
		add_submenu_page(
			'zl-settings',
			'Lead Dashboard',
			'Lead Dashboard',
			'read',
			'zl-dashboard',
			array( $this, 'render_dashboard' )
		);
	}

	// ── Enqueue ───────────────────────────────────────────────────────

	public function enqueue_assets( $hook ) {
		if ( strpos( $hook, 'zl-dashboard' ) === false ) {
			return;
		}
		wp_enqueue_style( 'zl-dashboard-css', ZL_PLUGIN_URL . 'assets/css/dashboard.css', array(), ZL_VERSION );
		wp_enqueue_script( 'zl-dashboard-js', ZL_PLUGIN_URL . 'assets/js/dashboard.js', array( 'jquery' ), ZL_VERSION, true );
		wp_localize_script( 'zl-dashboard-js', 'zlData', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'zl_nonce' ),
		) );
	}

	// ── Dashboard HTML ────────────────────────────────────────────────

	/** The page: the form of a new search, and the latest 50 searches with their leads. */
	public function render_dashboard() {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			return;
		}

		// Opened inside the app (?zdz_mobile=1): without the frame of the WordPress admin
		$is_mobile = isset( $_GET['zdz_mobile'] ) && $_GET['zdz_mobile'] === '1';

		if ( $is_mobile ) {
			echo '<style>
				#wpadminbar, #adminmenuwrap, #adminmenuback,
				#wpfooter, .update-nag, .notice { display: none !important; }
				#wpcontent { margin-left: 0 !important; padding-top: 0 !important; }
				html { margin-top: 0 !important; }
			</style>';
		}

		global $wpdb;

		$salespeople = json_decode( get_option( 'zl_salespeople', '[]' ), true );
		if ( ! is_array( $salespeople ) || empty( $salespeople ) ) {
			$salespeople = zl_salespeople();
		}

		$lookback_options = ZL_Choices::lookbacks();
		$lookback_default = ZL_Choices::lookback();
		$sign             = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency_sign', '$' ) : '$';
		$postcode         = ZL_Place::postcode_word();

		$batches = $wpdb->get_results(
			"SELECT b.*,
			        (SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status <> 'dropped') AS lead_count,
			        (SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status = 'contacted') AS contacted_count
			 FROM {$wpdb->prefix}zl_batches b
			 ORDER BY b.created_at DESC
			 LIMIT 50",
			ARRAY_A
		);
		?>
		<div class="wrap zl-dashboard-wrap">
			<h1><?php esc_html_e( 'Leads', 'zorderz' ); ?></h1>

			<!-- ── Generation Panel ─────────────────────────────── -->
			<div class="zl-gen-panel">
				<h2><?php esc_html_e( 'Find leads', 'zorderz' ); ?></h2>
				<div class="zl-gen-controls">
					<div class="zl-gen-row">
						<label for="zl-salesperson"><strong>Salesperson:</strong></label>
						<select id="zl-salesperson">
							<?php foreach ( $salespeople as $sp ) : ?>
								<option value="<?php echo esc_attr( $sp['code'] ); ?>">
									<?php echo esc_html( $sp['name'] . ' (' . $sp['code'] . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>

						<label for="zl-lookback"><strong>Look back:</strong></label>
						<select id="zl-lookback">
							<?php foreach ( $lookback_options as $days => $label ) : ?>
								<option value="<?php echo esc_attr( $days ); ?>"<?php selected( $days, $lookback_default ); ?>>
									<?php echo esc_html( $label ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="zl-gen-row">
						<label for="zl-product-filter"><strong>Product filter:</strong></label>
						<input type="text" id="zl-product-filter" placeholder="A product or a service (blank: any)" class="zl-wide-input" />
					</div>

					<div class="zl-gen-row">
						<label for="zl-city-zip"><?php echo esc_html( sprintf( /* translators: %s: the country's word for a postal code */ __( 'City or %s:', 'zorderz' ), $postcode ) ); ?></label>
						<input type="text" id="zl-city-zip" class="zl-wide-input" placeholder="<?php echo esc_attr( sprintf( /* translators: %s: the country's word for a postal code */ __( 'City or %s', 'zorderz' ), $postcode ) ); ?>" />
						<span class="zl-filter-hint"><?php esc_html_e( 'More than one: with commas between them.', 'zorderz' ); ?></span>
					</div>

					<div class="zl-gen-row">
						<label>Spent:</label>
						<span style="white-space:nowrap;"><?php echo esc_html( $sign ); ?><input type="number" id="zl-spend-min" min="0" step="50" value="" style="width:100px;" placeholder="Min" /></span>
						<span>to</span>
						<span style="white-space:nowrap;"><?php echo esc_html( $sign ); ?><input type="number" id="zl-spend-max" min="0" step="50" value="" style="width:100px;" placeholder="Max" /></span>
						<span class="zl-filter-hint"><?php esc_html_e( 'What the customer paid in all, in the time looked back. Blank: no limit.', 'zorderz' ); ?></span>
					</div>

					<div class="zl-gen-row zl-gen-buttons">
						<button type="button" id="zl-btn-test" class="button button-secondary">
							<?php esc_html_e( 'Test search (3 leads)', 'zorderz' ); ?>
						</button>
						<button type="button" id="zl-btn-full" class="button button-primary">
							<?php esc_html_e( 'Full search', 'zorderz' ); ?>
						</button>
						<span class="zl-filter-hint"><?php esc_html_e( 'With a product filter, only customers who bought it are found.', 'zorderz' ); ?></span>
					</div>
				</div>

				<div id="zl-progress" style="display:none;">
					<div class="zl-progress-bar-wrap">
						<div class="zl-progress-bar" id="zl-progress-bar"></div>
					</div>
					<div id="zl-progress-log"></div>
				</div>
			</div>

			<!-- ── Sync Panel ────────────────────────────────── -->
			<div class="zl-sync-panel" style="margin-bottom: 20px;">
				<button type="button" id="zl-btn-sync-nutshell" class="button button-secondary">
					<?php esc_html_e( 'Read the CRM\'s status', 'zorderz' ); ?>
				</button>
				<span id="zl-sync-status" style="margin-left: 10px; font-weight: bold;"></span>
			</div>

			<!-- ── Batch History ────────────────────────────────── -->
			<div class="zl-batches-panel">
				<h2><?php esc_html_e( 'Searches', 'zorderz' ); ?></h2>
				<?php if ( empty( $batches ) ) : ?>
					<p class="zl-empty-state"><?php esc_html_e( 'No searches yet.', 'zorderz' ); ?></p>
				<?php else : ?>
					<table class="widefat zl-batches-table" id="zl-batches-table">
						<thead>
							<tr>
								<th></th>
								<th>Search</th>
								<th>For</th>
								<th>Leads</th>
								<th>Contacted</th>
								<th>Status</th>
								<th>Created</th>
								<th>Actions</th>
							</tr>
						</thead>
						<tbody>
						<?php foreach ( $batches as $b ) :
							$sp_label = $b['assigned_to'] ?: '–';
							foreach ( $salespeople as $sp ) {
								if ( $sp['code'] === $b['assigned_to'] ) {
									$sp_label = $sp['name'] . ' (' . $sp['code'] . ')';
									break;
								}
							}
							$status_class = 'zl-status-' . sanitize_html_class( $b['status'] );
							$is_test      = (int) $b['is_test'];

							$batch_opts        = get_transient( "zl_batch_{$b['id']}_options" ) ?: array();
							$b_city_zip        = isset( $batch_opts['city_zip_filter'] ) ? $batch_opts['city_zip_filter'] : '';
							$b_spend_min       = isset( $batch_opts['spend_min'] ) ? (float) $batch_opts['spend_min'] : 0;
							$b_spend_max       = isset( $batch_opts['spend_max'] ) ? (float) $batch_opts['spend_max'] : 0;

							// The filters' working copy goes once the search is done; the row keeps them.
							if ( empty( $b_city_zip ) && ! empty( $b['city_zip_filter'] ) ) {
								$b_city_zip = $b['city_zip_filter'];
							}
							if ( $b_spend_min <= 0 && ! empty( $b['spend_min'] ) ) {
								$b_spend_min = (float) $b['spend_min'];
							}
							if ( $b_spend_max <= 0 && ! empty( $b['spend_max'] ) ) {
								$b_spend_max = (float) $b['spend_max'];
							}
							?>
							<tr class="zl-batch-row" data-batch-id="<?php echo (int) $b['id']; ?>">
								<td class="zl-toggle-cell">
									<button type="button" class="zl-toggle-btn" data-batch-id="<?php echo (int) $b['id']; ?>" title="Expand leads">▶</button>
								</td>
								<td>
									<?php echo esc_html( $b['batch_tag'] ); ?>
									<?php if ( $is_test ) : ?><span class="zl-badge-test">TEST</span><?php endif; ?>
									<?php if ( ! empty( $b['filed_at'] ) ) : ?>
										<br><small><?php
										/* translators: %s: the lead group's name */
										echo esc_html( sprintf( __( 'Lead group: %s', 'zorderz' ), (string) $b['premise'] ) );
										?></small>
									<?php endif; ?>
									<?php if ( ! empty( $b['product_filter'] ) ) : ?>
										<br><small>Filter: <?php echo esc_html( $b['product_filter'] ); ?></small>
									<?php endif; ?>
									<?php if ( ! empty( $b_city_zip ) ) : ?>
										<br><small>Place: <?php echo esc_html( $b_city_zip ); ?></small>
									<?php endif; ?>
									<?php if ( $b_spend_min > 0 || $b_spend_max > 0 ) : ?>
										<br><small><?php echo esc_html( ZL_Lead_Groups::search_words( array( 'spend_min' => $b_spend_min, 'spend_max' => $b_spend_max ) ) ); ?></small>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $sp_label ); ?></td>
								<td><?php echo (int) $b['lead_count']; ?></td>
								<td><?php echo (int) $b['contacted_count']; ?> / <?php echo (int) $b['lead_count']; ?></td>
								<td><span class="zl-status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $b['status'] === 'no_matches' ? 'No matches' : ucfirst( $b['status'] ) ); ?></span></td>
								<td><?php echo esc_html( ZL_Lead_Groups::local_time( $b['created_at'] ) ); ?></td>
								<td>
									<?php if ( $is_test && empty( $b['filed_at'] ) && empty( $b['pv_test'] ) ) : ?>
										<button type="button" class="button button-small button-primary zl-send-to-nutshell" data-batch-id="<?php echo (int) $b['id']; ?>"><?php esc_html_e( 'Send to the CRM', 'zorderz' ); ?></button>
									<?php endif; ?>
									<button type="button" class="button button-small zl-delete-batch" data-batch-id="<?php echo (int) $b['id']; ?>" data-lead-count="<?php echo (int) $b['lead_count']; ?>" data-batch-tag="<?php echo esc_attr( $b['batch_tag'] ); ?>"><?php esc_html_e( 'Delete', 'zorderz' ); ?></button>
								</td>
							</tr>
							<tr class="zl-leads-row" id="zl-leads-<?php echo (int) $b['id']; ?>" style="display:none;">
								<td colspan="8">
									<div class="zl-leads-container" id="zl-leads-container-<?php echo (int) $b['id']; ?>">
										<?php if ( ! empty( $b['ai_summary'] ) ) : ?>
											<div class="zl-ai-summary">
												<strong>Ai summary:</strong> <?php echo esc_html( $b['ai_summary'] ); ?>
											</div>
										<?php endif; ?>
										<div class="zl-leads-loading">Loading leads…</div>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	// ═══════════════════════════════════════════════════════════════════
	// What a request may name, and what it may touch
	// ═══════════════════════════════════════════════════════════════════

	/** A whole number from the request, read strictly: digits only, 0 when absent. Anything else is refused. */
	private static function strict_post_id( string $k ): int {
		$n = ZL_Lead_Groups::post_id( $k );
		if ( null === $n ) {
			wp_send_json_error( __( 'That number could not be read.', 'zorderz' ) );
		}
		return (int) $n;
	}

	/**
	 * The lead the request names, when the person may work it now: theirs (or they are a lead admin; a Privacy View account:
	 * one of its own test), not dropped, and not of a search that is still running, which may yet drop it. Every other case is
	 * answered here.
	 *
	 * @return array the lead's row: id, batch_id, nutshell_lead_id, contacted_at, contact_status, contact_notes
	 */
	public static function lead_to_work( int $uid ): array {
		global $wpdb;
		if ( $uid <= 0 || ( class_exists( 'ZL_Lead_Assignment' ) && ZL_Lead_Assignment::is_kiosk( $uid ) ) ) {
			wp_send_json_error( __( 'Not available on the shared device.', 'zorderz' ) );
		}
		$lead_id = self::strict_post_id( 'lead_id' );
		$pv      = ZL_Lead_Groups::pv_on( $uid );
		if ( ! $pv && class_exists( 'ZL_Lead_Assignment' ) && ! ZL_Lead_Assignment::current_user_can_act_on_lead( $lead_id, $uid ) ) {
			wp_send_json_error( __( 'You can only act on leads assigned to you.', 'zorderz' ) );
		}
		$lead = $wpdb->get_row( $wpdb->prepare(
			"SELECT id, batch_id, nutshell_lead_id, contacted_at, contact_status, contact_notes
			 FROM {$wpdb->prefix}zl_leads WHERE id = %d",
			$lead_id
		), ARRAY_A );
		$batch = is_array( $lead ) ? ZL_Lead_Groups::batch( (int) $lead['batch_id'] ) : null;
		if ( $pv && ( ! $batch || 'all' !== ZL_Lead_Groups::batch_view( $batch, $uid ) ) ) {
			wp_send_json_error( __( 'This account works only with its own test searches.', 'zorderz' ) );
		}
		if ( ! is_array( $lead ) || 'dropped' === (string) $lead['contact_status'] ) {
			wp_send_json_error( __( 'Lead not found', 'zorderz' ) );
		}
		if ( $batch && ZL_Lead_Groups::is_running( $batch ) ) {
			wp_send_json_error( __( 'This search is still running. Work its leads once it has finished.', 'zorderz' ) );
		}
		return $lead;
	}

	/** Lead rows with whether each customer asked not to be emailed. Before lead_for_viewer(), which may hide the address. */
	public static function with_no_email( array $leads, int $viewer ): array {
		return class_exists( 'ZL_No_Email' ) ? ZL_No_Email::flag( $leads, $viewer ) : $leads;
	}

	/**
	 * A lead's row as its viewer may see it: prices and contact details held to their permissions, and whether it can be created
	 * in the CRM by hand (it failed to get there).
	 *
	 * @param array $batch the lead's batch row
	 */
	public static function lead_for_viewer( array $lead, array $batch ): array {
		if ( class_exists( 'ZL_Permissions' ) ) {
			$lead = ZL_Permissions::maybe_scrub_lead( $lead );
			$lead = ZL_Permissions::maybe_scrub_contact_info( $lead );
		}
		$lead['crm_recoverable'] = class_exists( 'ZL_Lead_Recovery' ) && ZL_Lead_Recovery::is_recoverable( $lead, $batch ) ? 1 : 0;
		return $lead;
	}

	// ═══════════════════════════════════════════════════════════════════
	// The leads of a search
	// ═══════════════════════════════════════════════════════════════════

	/** The leads of one search, as this person may see them, and whether they may file it. */
	public function ajax_get_batch_leads() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$batch_id = self::strict_post_id( 'batch_id' );
		$viewer   = (int) get_current_user_id();
		$batch    = ZL_Lead_Groups::batch( $batch_id );

		// Who may open these leads: a filed group as its visibility says; a search not filed yet only whoever ran it, the
		// salesperson it was run for, a lead admin, or someone with leads of it (theirs only). Never the shared device.
		$view = $batch ? ZL_Lead_Groups::batch_view( $batch, $viewer, true ) : '';
		if ( '' === $view ) {
			wp_send_json_error( $batch && ! empty( $batch['filed_at'] ) ? __( 'That group is not one you can open.', 'zorderz' ) : __( 'That search is not one you can open.', 'zorderz' ) );
		}

		global $wpdb;
		$leads = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND contact_status <> 'dropped' AND ( %d = 1 OR assigned_user_id = %d ) ORDER BY score DESC",
			$batch_id, 'all' === $view ? 1 : 0, $viewer
		), ARRAY_A );
		$leads = self::with_no_email( is_array( $leads ) ? $leads : array(), $viewer );
		foreach ( $leads as &$lead ) {
			$lead = self::lead_for_viewer( $lead, $batch );
		}
		unset( $lead );

		// A finished search that is not filed: may this person file it, and under what name?
		$can_file = ZL_Lead_Groups::may_file( $batch, $viewer );
		$out      = array( 'leads' => $leads, 'batch' => $batch, 'can_file' => $can_file );
		if ( empty( $batch['filed_at'] ) && 'complete' === (string) $batch['status'] ) {
			$out['suggested_premise'] = ZL_Lead_Groups::suggest_premise( $batch );
		}
		if ( ! empty( $batch['owner_user_id'] ) ) {
			$out['batch']['owner_name'] = ZL_Lead_Groups::name_of( (int) $batch['owner_user_id'] );
		}
		wp_send_json_success( $out );
	}

	/** A person marks a lead contacted, skipped, or pending again, with a note. */
	public function ajax_update_contact_status() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		// Whose lead it is: a salesperson works only their own, administrators and operators any, the shared device none.
		$uid  = (int) get_current_user_id();
		$lead = self::lead_to_work( $uid );

		// Only the three statuses a person sets: 'dropped' belongs to filing alone.
		$status         = sanitize_text_field( wp_unslash( $_POST['contact_status'] ?? 'pending' ) );
		if ( ! in_array( $status, array( 'pending', 'contacted', 'skipped' ), true ) ) {
			wp_send_json_error( __( 'A lead is pending, contacted or skipped.', 'zorderz' ) );
		}
		$notes          = sanitize_textarea_field( wp_unslash( $_POST['contact_notes'] ?? '' ) );
		// How they were reached: 'phone' (the button on the card) or 'email'.
		$channel        = sanitize_key( $_POST['contact_channel'] ?? 'phone' );
		if ( ! in_array( $channel, array( 'phone', 'email' ), true ) ) {
			$channel = 'phone';
		}

		$res = self::apply_contact_status( (int) $lead['id'], $status, $notes, $channel, $uid, '', '', $lead );
		if ( ! $res['updated'] ) {
			wp_send_json_error( __( 'The lead could not be updated. Try again.', 'zorderz' ) );
		}
		wp_send_json_success( array(
			'updated'   => true,
			'writeback' => $res['writeback'],  // { posted, queued, reason }: the widget says when the CRM is told later
			'group'     => $res['group'],      // 'closed' / 'reopened' / '': what it did to the lead's group
		) );
	}

	/**
	 * THE ONE STATUS ROUTINE: every way a lead's contact status changes goes through here (a press on its card, a call or an
	 * email logged). In one place: the row (status, note, contacted_at once), the person's usage line, the batch's contacted
	 * count, the event and the group's close or reopen (ZL_Lead_Groups::on_status_change()), the CRM line, and the owner's
	 * counts on the home screen.
	 *
	 * The caller has checked who may act on the lead, that it was not dropped, and that its search is not running
	 * (lead_to_work()).
	 *
	 * The CRM: a lead in a filed group gets the event's own line from the group's queue; a lead in no group goes through
	 * ZL_Nutshell_Writeback::record_contact(); a Privacy View account's test never reaches it. With $kind given, a lead in no
	 * group has its line queued and posted by the cron, dated when it happened: the person's press never waits on the CRM, and
	 * a second call on another day is its own line.
	 *
	 * @param int        $lead_id
	 * @param string     $status  'pending' | 'contacted' | 'skipped', or '' to leave the status as it is (a call nobody answered)
	 * @param string     $notes   the lead's contact note as it is to be kept
	 * @param string     $channel 'phone' | 'email'
	 * @param int        $uid     who did it
	 * @param string     $kind    '' (the default event) or 'emailed' / 'called': that event replaces the default one, so the CRM
	 *                            gets one line per action, never two
	 * @param string     $detail  the event's line when $kind is given (an email's subject, never its body)
	 * @param array|null $before  the lead's row as the caller read it (lead_to_work()); read here when not given
	 * @param string     $outcome a call's outcome (ZL_Lead_Calls::OUTCOMES' keys), kept on its event
	 * @return array {updated: bool, writeback: {posted, queued, reason}, group: 'closed' | 'reopened' | '', status: string}
	 */
	public static function apply_contact_status( int $lead_id, string $status, string $notes, string $channel, int $uid, string $kind = '', string $detail = '', ?array $before = null, string $outcome = '' ): array {
		global $wpdb;
		$lead = $before ?? $wpdb->get_row( $wpdb->prepare(
			"SELECT id, batch_id, nutshell_lead_id, contacted_at, contact_status, contact_notes
			 FROM {$wpdb->prefix}zl_leads WHERE id = %d",
			$lead_id
		), ARRAY_A );
		$writeback = array( 'posted' => false, 'queued' => false, 'reason' => 'not_applicable' );
		if ( ! is_array( $lead ) ) {
			return array( 'updated' => false, 'writeback' => $writeback, 'group' => '', 'status' => '' );
		}
		$kind    = in_array( $kind, array( 'emailed', 'called' ), true ) ? $kind : '';
		$channel = 'email' === $channel ? 'email' : 'phone';
		$keep    = '' === $status;
		$status  = $keep ? (string) ( $lead['contact_status'] ?? 'pending' ) : $status;

		$update_data = $keep ? array( 'contact_notes' => $notes ) : array(
			'contact_status' => $status,
			'contact_notes'  => $notes,
		);

		// contacted_at (UTC) is stamped once: contacted again, it keeps the first time, and the CRM is told that one.
		$occurred_at = $lead['contacted_at'] ?? '';
		$contacted   = 'contacted' === $status && ! $keep;
		if ( $contacted ) {
			if ( empty( $occurred_at ) ) {
				$occurred_at                 = current_time( 'mysql', true );
				$update_data['contacted_at'] = $occurred_at;
			}
		}

		// Saved here first: nothing about the CRM can undo it.
		$saved = $wpdb->update(
			$wpdb->prefix . 'zl_leads',
			$update_data,
			array( 'id' => $lead_id ),
			array_fill( 0, count( $update_data ), '%s' ),
			array( '%d' )
		);
		if ( false === $saved ) {
			return array( 'updated' => false, 'writeback' => $writeback, 'group' => '', 'status' => (string) ( $lead['contact_status'] ?? '' ) );
		}
		if ( $contacted ) {
			function_exists( 'zl_usage' ) && zl_usage( 'lead_contacted', $lead_id );   // the person who pressed it (an administrator may act for its owner)
		}

		// The search's own count of contacted leads
		$batch_id = (int) ( $lead['batch_id'] ?? 0 );
		if ( $batch_id ) {
			$n_contacted = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND contact_status = 'contacted'",
				$batch_id
			) );
			$wpdb->update(
				$wpdb->prefix . 'zl_batches',
				array( 'leads_contacted' => $n_contacted ),
				array( 'id' => $batch_id ),
				array( '%d' ),
				array( '%d' )
			);
		}

		// What happened, as one event; the group closes itself when nothing is left to contact.
		$grp = ZL_Lead_Groups::on_status_change( $lead, $status, $notes, $channel, $uid, $kind, $detail, $outcome );

		// The CRM hears of a contact only; skipped and pending stay here. What it does not take is queued and tried again.
		if ( $contacted && $grp['grouped'] && ! $grp['account'] ) {
			$writeback = array( 'posted' => false, 'queued' => true, 'reason' => 'group_queue' );
		} elseif ( $contacted && ! $grp['grouped'] && ! $grp['account'] && class_exists( 'ZL_Nutshell_Writeback' ) ) {
			$writeback = ZL_Nutshell_Writeback::record_contact( array(
				'local_lead_id'    => $lead_id,
				'nutshell_lead_id' => (int) ( $lead['nutshell_lead_id'] ?? 0 ),
				'channel'          => $channel,
				'note'             => '' !== $kind ? $detail : $notes,
				'rep_name'         => $uid > 0 ? ZL_Lead_Groups::name_of( $uid ) : '',
				'occurred_at'      => '' !== $kind || ! $occurred_at ? current_time( 'mysql', true ) : $occurred_at,
				'queue_only'       => '' !== $kind,
			) );
		}

		// The numbers on its owner's home screen are read again (the owner, not whoever pressed: an administrator may act for them).
		if ( ! $keep && class_exists( 'ZL_Lead_Assignment' ) ) {
			$owner_id = ZL_Lead_Assignment::get_lead_owner( $lead_id );
			if ( $owner_id > 0 ) {
				do_action( 'zl_lead_status_changed', $owner_id, $lead_id, $status );
			}
		}

		return array( 'updated' => true, 'writeback' => $writeback, 'group' => (string) $grp['group'], 'status' => $status );
	}

	/** An administrator or an operator gives leads to somebody (ZL_Lead_Assignment::assign() writes it down). */
	public function ajax_assign_leads() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! class_exists( 'ZL_Lead_Assignment' ) || ! ZL_Lead_Assignment::is_lead_admin() ) {
			wp_send_json_error( __( 'Only administrators and operators can assign leads.', 'zorderz' ) );
		}

		// The widget sends a JSON list ("[12,13]"); a form list (lead_ids[]=12) works too.
		$lead_ids    = ZL_Lead_Groups::parse_ids( wp_unslash( $_POST['lead_ids'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- parse_ids() accepts a list of whole numbers and nothing else
		$assignee_id = self::strict_post_id( 'assignee_id' ); // 0 = unassign
		if ( null === $lead_ids ) {
			wp_send_json_error( __( 'This page is out of date. Reload it and try again.', 'zorderz' ) );
		}

		$result = ZL_Lead_Assignment::give( $lead_ids, $assignee_id, (int) get_current_user_id() );
		if ( empty( $result['success'] ) ) {
			wp_send_json_error( $result['error'] ?: __( 'The leads could not be assigned. Try again.', 'zorderz' ) );
		}
		wp_send_json_success( array(
			'assigned' => (int) $result['assigned'],
		) );
	}

	/** The people leads can be given to: { id, name, code, has_nutshell (known to the CRM), can_own_group } each. */
	public function ajax_get_assignable_users() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! class_exists( 'ZL_Lead_Assignment' ) || ! ZL_Lead_Assignment::is_lead_admin() ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$out = array();
		foreach ( ZL_Lead_Assignment::people() as $u ) {
			$uid          = (int) $u->ID;
			$code         = (string) get_user_meta( $uid, 'zl_salesperson_code', true );
			$has_nutshell = false;
			if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_nutshell_user_id' ) ) {
				$has_nutshell = ZDZ_Core_Settings::get_nutshell_user_id( $uid ) > 0;
			} else {
				$has_nutshell = (string) get_user_meta( $uid, 'zl_nutshell_user_id', true ) !== '';
			}
			$out[] = array(
				'id'           => $uid,
				'name'         => $u->display_name,
				'code'         => $code,
				'has_nutshell' => $has_nutshell,
				'can_own_group' => ZL_Lead_Groups::app_user( $uid ),   // a group is worked in this app, so its owner can open it
			);
		}
		wp_send_json_success( array( 'users' => $out ) );
	}

	/**
	 * The leads of one person, what is still to do first (pending, then the newest assignment, then the score). A salesperson
	 * gets their own; an administrator or operator may name another (user_id); the shared device gets none. Each row is held
	 * to what the viewer may see, as in ajax_get_batch_leads(). only=pending leaves out what is done.
	 */
	public function ajax_my_leads() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'zdz_access_app' ) && ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		if ( ! class_exists( 'ZL_Lead_Assignment' ) ) {
			wp_send_json_error( __( 'Leads are not available. Reload the page.', 'zorderz' ) );
		}

		$current = get_current_user_id();

		if ( ZL_Lead_Assignment::is_kiosk( $current ) ) {
			wp_send_json_error( __( 'Not available on the shared device.', 'zorderz' ) );
		}

		$target = $current;
		$req_uid = self::strict_post_id( 'user_id' );
		if ( $req_uid > 0 && $req_uid !== $current ) {
			if ( ZL_Lead_Assignment::is_lead_admin( $current ) ) {
				$target = $req_uid;
			} else {
				wp_send_json_error( __( 'You can only see your own leads.', 'zorderz' ) );
			}
		}

		$only = sanitize_key( $_POST['only'] ?? 'all' );

		// "Earlier leads" (ungrouped=1) are those in no lead group: the groups list shows the rest. A dropped lead is never
		// listed, nor one of a Privacy View account's test, except to that account.
		$ungrouped = ! empty( $_POST['ungrouped'] );

		global $wpdb;
		$leads = $wpdb->get_results( $wpdb->prepare(
			"SELECT l.* FROM {$wpdb->prefix}zl_leads l LEFT JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			 WHERE l.assigned_user_id = %d AND l.contact_status <> 'dropped' AND COALESCE( b.pv_test, 0 ) IN ( 0, %d )
			   AND ( %d = 0 OR l.contact_status = 'pending' ) AND ( %d = 0 OR b.filed_at IS NULL )
			 ORDER BY (l.contact_status <> 'pending') ASC, l.assigned_at DESC, l.score DESC
			 LIMIT 500",
			$target, $target, 'pending' === $only ? 1 : 0, $ungrouped ? 1 : 0 ), ARRAY_A );
		$leads = self::with_no_email( is_array( $leads ) ? $leads : array(), (int) $current );

		// Each as its viewer may see it, with one lookup of the batches they came from.
		$bids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $leads, 'batch_id' ) ) ) ) );
		$bmap = array();
		if ( $bids ) {
			$rows = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, is_test, status, created_by, filed_at, pv_test FROM {$wpdb->prefix}zl_batches WHERE id IN (" . implode( ',', array_fill( 0, count( $bids ), '%d' ) ) . ')', ...$bids ), ARRAY_A );
			foreach ( (array) $rows as $br ) {
				$bmap[ (int) $br['id'] ] = $br;
			}
		}
		foreach ( $leads as &$lead ) {
			$lead = self::lead_for_viewer( $lead, $bmap[ (int) $lead['batch_id'] ] ?? array() );
		}
		unset( $lead );

		$counts = class_exists( 'ZL_Dashboard_Tile' )
			? ZL_Dashboard_Tile::get_counts( $target )
			: array( 'new_today' => 0, 'open_pending' => 0, 'total' => 0 );

		wp_send_json_success( array(
			'leads'  => $leads,
			'counts' => $counts,
			'scope'  => ( $target === $current ) ? 'self' : 'admin_view',
		) );
	}

	/** Make the leads of a test search in the CRM after all, five a request, until none waits. */
	public function ajax_send_test_to_nutshell() {
		@set_time_limit( 300 );
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$batch_id = self::strict_post_id( 'batch_id' );
		$chunk    = 5;

		global $wpdb;

		$batch = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_batches WHERE id = %d AND is_test = 1",
			$batch_id
		), ARRAY_A );

		if ( ! $batch ) {
			wp_send_json_error( __( 'This search was not found, or it is not a test search.', 'zorderz' ) );
		}
		if ( ZL_Lead_Groups::is_account_row( $batch ) ) {
			wp_send_json_error( __( 'A Privacy View account\'s test search never goes to the CRM.', 'zorderz' ) );
		}
		if ( ! empty( $batch['filed_at'] ) ) {
			wp_send_json_error( __( 'This search is filed already. Its lead group sends it to the CRM.', 'zorderz' ) );
		}

		// The ones that wait: not in the CRM, and no other request is making them
		$leads = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND (nutshell_lead_id IS NULL OR nutshell_lead_id = '') AND ns_state = '' ORDER BY id ASC LIMIT %d",
			$batch_id,
			$chunk
		), ARRAY_A );

		if ( empty( $leads ) ) {
			wp_send_json_success( array( 'created' => 0, 'done' => true ) );
			return;
		}

		$salespeople    = json_decode( get_option( 'zl_salespeople', '[]' ), true ) ?: zl_salespeople();
		$sp_name        = $batch['assigned_to'] ?? '';
		$product_filter = $batch['product_filter'] ?? '';
		foreach ( $salespeople as $sp ) {
			if ( $sp['code'] === $sp_name ) {
				$sp_name = $sp['name'];
				break;
			}
		}

		try {
			$gen = new ZL_Lead_Generator();
			$gen->init_nutshell_only();


			$created     = 0;
			$skipped     = 0;
			$filed_now   = false;
			$last_error  = '';
			foreach ( $leads as $lead ) {
				// Claimed first, as the group's queue does: a search filed while this runs is sent by its queue alone.
				$claim = ZL_Lead_Groups::claim_unfiled( (int) $lead['id'], $batch_id );
				if ( 'filed' === $claim ) {
					$filed_now = true;
					break;
				}
				if ( 'ok' !== $claim ) {
					$skipped++;
					continue;
				}

				$ns_lead_id = '';
				try {
					$ns_lead_id = $gen->create_nutshell_lead( $lead, $sp_name, $product_filter );
				} catch ( \Throwable $lead_err ) {
					$last_error = $lead_err->getMessage();
					error_log( 'Zorderz Leads: lead #' . (int) $lead['id'] . ' could not be made in the CRM: ' . $last_error );
				}
				if ( empty( $ns_lead_id ) ) {
					ZL_Lead_Groups::release_claim( (int) $lead['id'], $batch_id, $gen );
					continue;
				}
				ZL_Lead_Groups::claim_done( (int) $lead['id'], (string) $ns_lead_id );

				// The cool-down starts
				$gen->update_lead_history( $lead['freshbooks_client_id'], $lead['email'], $batch_id );
				$created++;
			}
			if ( $filed_now ) {
				wp_send_json_success( array( 'created' => $created, 'done' => true, 'next_offset' => 0 ) );
			}

			// Not one went: stop, or the page would ask for ever.
			if ( $created === 0 && $skipped === 0 && count( $leads ) > 0 ) {
				$msg = __( 'None of these leads could be added to the CRM.', 'zorderz' );
				if ( ! empty( $last_error ) ) {
					/* translators: %s: the CRM's own words */
					$msg .= ' ' . sprintf( __( 'The CRM said: %s', 'zorderz' ), $last_error );
				}
				wp_send_json_error( $msg );
				return;
			}

			$remaining = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND (nutshell_lead_id IS NULL OR nutshell_lead_id = '') AND ns_state = ''",
				$batch_id
			) );

			if ( (int) $remaining === 0 ) {
				self::audit( "Test search #{$batch_id} sent to the CRM ({$created} leads in the last step)", 0, array( 'batch_id' => $batch_id ) );
			}

			wp_send_json_success( array(
				'created'     => $created,
				'done'        => (int) $remaining === 0,
				'next_offset' => 0,   // what waits is asked anew each time
			) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: a test search could not be sent to the CRM: ' . $e->getMessage() );
			wp_send_json_error( $e->getMessage() );
		}
	}

	/**
	 * Delete a search or a lead group, with its leads and their trail. A group: its owner or a lead admin. A search not filed:
	 * whoever ran it, the salesperson it was run for, or a lead admin. Never the shared device, and never one still running.
	 */
	public function ajax_delete_batch() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$batch_id = self::strict_post_id( 'batch_id' );

		global $wpdb;

		$batch = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_batches WHERE id = %d",
			$batch_id
		) );

		if ( ! $batch ) {
			wp_send_json_error( __( 'This search was not found. Reload the page.', 'zorderz' ) );
		}
		$me = (int) get_current_user_id();
		if ( ! ZL_Lead_Groups::may_delete( (array) $batch, $me ) ) {
			if ( ZL_Lead_Groups::is_running( (array) $batch ) ) {
				wp_send_json_error( __( 'This search is still running. Delete it once it has finished.', 'zorderz' ) );
			}
			wp_send_json_error( ! empty( $batch->filed_at )
				? __( 'Only the group\'s owner or a lead admin can delete it.', 'zorderz' )
				: __( 'Only whoever ran this search or a lead admin can delete it.', 'zorderz' ) );
		}

		$lead_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d",
			$batch_id
		) );

		// Their cool-down goes too: a later search may find these customers again.
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}zl_lead_history WHERE last_batch_id = %d",
			$batch_id
		) );

		$owners = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT assigned_user_id FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d AND assigned_user_id > 0", $batch_id ) ) );
		$wpdb->delete( $wpdb->prefix . 'zl_leads', array( 'batch_id' => $batch_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zl_batches', array( 'id' => $batch_id ), array( '%d' ) );
		$wpdb->delete( $wpdb->prefix . 'zl_lead_events', array( 'batch_id' => $batch_id ), array( '%d' ) );
		foreach ( $owners as $owner ) {
			do_action( 'zl_lead_status_changed', $owner, 0, 'deleted' );   // their counts on the home screen
		}
		/** Fires after a search or a lead group, its leads and their events were deleted. */
		do_action( 'zl_batch_deleted', $batch_id );

		$this->cleanup_batch_transients( $batch_id );

		self::audit( "Search deleted: {$batch->batch_tag} ({$lead_count} leads)", 0, array( 'batch_id' => $batch_id ) );

		wp_send_json_success( array(
			'deleted'    => true,
			'lead_count' => $lead_count,
		) );
	}

	/** Leads in a row the CRM may give no answer about before a sync ends. An error about one lead is an answer. */
	const SYNC_GIVE_UP = 3;

	/**
	 * A line in the site's audit log about a search or a lead, with who it was. Work that goes on by itself has nobody
	 * signed in: $uid is then who started it. No filter somebody typed goes in: it may be a customer's name.
	 */
	public static function audit( string $said, int $uid = 0, array $meta = array() ): void {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( $uid > 0 ? $uid : (int) get_current_user_id(), 'lead_generator', $said, 'leads', $meta );
		}
	}

	/**
	 * Read the status and the notes of every lead from the CRM. A lead deleted there frees its customer for later searches.
	 * A lead the CRM says nothing about stays as it was.
	 */
	public function ajax_sync_nutshell() {
		@set_time_limit( 300 );
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		global $wpdb;
		$leads = $wpdb->get_results( "SELECT * FROM {$wpdb->prefix}zl_leads WHERE nutshell_lead_id IS NOT NULL AND nutshell_lead_id != ''", ARRAY_A );

		if ( empty( $leads ) ) {
			wp_send_json_success( array( 'synced' => 0, 'freed' => 0, 'message' => __( 'No lead is in the CRM yet.', 'zorderz' ) ) );
		}

		try {
			$gen = new ZL_Lead_Generator();
			$gen->init_clients();

			$synced = 0;
			$freed  = 0;   // customers whose cool-down ended because their lead was deleted
			$missed = 0;   // leads the CRM said nothing about: they stay as they were
			$in_row = 0;
			$mute   = 0;   // leads in a row whose notes could not be read: asking on would take the time of the others
			$why    = '';
			foreach ( $leads as $lead ) {
				try {
					$sync_data = $gen->sync_lead_from_nutshell( $lead, $mute < self::SYNC_GIVE_UP );
					$in_row    = 0;
				} catch ( \Throwable $e ) {
					$missed++;
					$why    = $e->getMessage();
					$in_row = ZL_Nutshell::answered( $why ) ? 0 : $in_row + 1;
					if ( $in_row >= self::SYNC_GIVE_UP ) {
						break;   // it is not answering: asking about the others would only take the request's time
					}
					continue;
				}
				if ( $sync_data ) {
					$keep = array(
						'nutshell_status'    => $sync_data['status'],
						'nutshell_synced_at' => current_time( 'mysql' ),
					);
					$mute = null === $sync_data['notes'] ? $mute + 1 : 0;
					if ( null !== $sync_data['notes'] ) {
						$keep['salesperson_notes'] = $sync_data['notes'];
					}
					$wpdb->update( $wpdb->prefix . 'zl_leads', $keep, array( 'id' => $lead['id'] ), array_fill( 0, count( $keep ), '%s' ), array( '%d' ) );
					$synced++;

					if ( 'Deleted' === $sync_data['status'] && ! empty( $lead['freshbooks_client_id'] ) ) {
						$deleted_rows = $wpdb->delete(
							$wpdb->prefix . 'zl_lead_history',
							array( 'freshbooks_client_id' => $lead['freshbooks_client_id'] ),
							array( '%s' )
						);
						if ( $deleted_rows > 0 ) {
							$freed++;
						}
					}
				}
			}

			if ( 0 === $synced && $missed > 0 ) {
				/* translators: %s: the technical reason */
				wp_send_json_error( sprintf( __( 'The CRM did not answer. Every lead stays as it was. (%s)', 'zorderz' ), $why ) );
			}
			/* translators: %d: a number of leads */
			$msg = sprintf( _n( 'The CRM\'s status of %d lead was read.', 'The CRM\'s status of %d leads was read.', $synced, 'zorderz' ), $synced );
			if ( $freed > 0 ) {
				/* translators: %d: a number of customers */
				$msg .= ' ' . sprintf( _n( '%d was deleted there: a search may find that customer again.', '%d were deleted there: a search may find those customers again.', $freed, 'zorderz' ), $freed );
			}

			if ( $in_row >= self::SYNC_GIVE_UP ) {
				$msg .= ' ' . __( 'Then the CRM stopped answering: the other leads stay as they were. Try again in a few minutes.', 'zorderz' );
			} elseif ( $missed > 0 ) {
				/* translators: %d: a number of leads */
				$msg .= ' ' . sprintf( _n( '%d could not be read and stays as it was.', '%d could not be read and stay as they were.', $missed, 'zorderz' ), $missed );
			}

			if ( $mute >= self::SYNC_GIVE_UP ) {
				$msg .= ' ' . __( 'The notes could not be read and stay as they were.', 'zorderz' );
			}

			wp_send_json_success( array( 'synced' => $synced, 'freed' => $freed, 'missed' => $missed, 'message' => $msg ) );
		} catch ( \Throwable $e ) {
			wp_send_json_error( $e->getMessage() );
		}
	}

	// ═══════════════════════════════════════════════════════════════════
	// The widget
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * The widget's numbers: ready to email, not yet contacted, new and contacted in the last seven days, and the person's own
	 * count for the banner.
	 *
	 * Whose: an administrator who may see others' data counts every lead. Everybody else counts the leads assigned to them,
	 * and those assigned to nobody in a search that was run for their code.
	 */
	public function ajax_widget_summary() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		global $wpdb;

		$ws_uid          = get_current_user_id();
		$can_see_others  = true;
		if ( class_exists( 'ZDZ_Data_Permissions' ) ) {
			$can_see_others = ZDZ_Data_Permissions::can( $ws_uid, 'view_others_data' );
		}
		$is_admin_user = current_user_can( 'manage_options' )
			|| in_array( 'zdz_owner', (array) wp_get_current_user()->roles, true )
			|| in_array( 'zdz_admin', (array) wp_get_current_user()->roles, true );

		$scope_code = '';
		if ( ! $is_admin_user || ! $can_see_others ) {
			if ( class_exists( 'ZL_Lead_Interaction' ) ) {
				$scope_code = ZL_Lead_Interaction::resolve_salesperson_code( $ws_uid );
			}
			if ( empty( $scope_code ) ) {
				$scope_code = (string) get_user_meta( $ws_uid, 'zdz_salesperson_initials', true );
			}
		}

		$scoped       = ( ! $is_admin_user || ! $can_see_others );
		$lead_scope   = '';   // what each count below adds to its WHERE
		if ( $scoped ) {
			if ( ! empty( $scope_code ) ) {
				$lead_scope = $wpdb->prepare(
					" AND ( l.assigned_user_id = %d
					        OR ( l.assigned_user_id IS NULL AND EXISTS (
					              SELECT 1 FROM {$wpdb->prefix}zl_batches b3
					              WHERE b3.id = l.batch_id AND b3.assigned_to = %s ) ) )",
					$ws_uid, $scope_code
				);
			} else {
				// no code on file: what is assigned to them, and nothing else
				$lead_scope   = $wpdb->prepare( " AND l.assigned_user_id = %d", $ws_uid );
			}
		}

		// Real work only: no dropped lead, no Privacy View account's test, and no candidate of a search that still waits to be
		// picked and filed. Leads of searches from before lead groups count as they always did.
		$lead_scope .= ZL_Lead_Groups::work_sql( 'l' );

		// The last seven days
		$week_ago = gmdate( 'Y-m-d H:i:s', time() - ( 7 * DAY_IN_SECONDS ) );

		// Ready to email: an address, still pending, and they did not ask not to be emailed
		$asked_not      = class_exists( 'ZL_No_Email' ) ? ZL_No_Email::sql_not_listed( 'l' ) : '';
		$ready_to_email = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l" .
			" WHERE l.contact_status = 'pending'
			   AND l.email IS NOT NULL AND l.email != ''" . $lead_scope . $asked_not // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- each is empty, a fixed fragment, or one made by $wpdb->prepare() (here above, and in sql_not_listed())
		);

		$not_contacted = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l" .
			" WHERE l.contact_status = 'pending'" . $lead_scope // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- empty, or made by $wpdb->prepare() and a fixed fragment (here above)
		);

		$new_this_week = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l" .
			" WHERE l.created_at >= %s",
			$week_ago
		) . $lead_scope );

		// (a lead marked before the day was kept counts by the day it was made)
		$contacted_this_week = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l" .
			" WHERE l.contact_status = 'contacted'
			   AND COALESCE(l.contacted_at, l.created_at) >= %s",
			$week_ago
		) . $lead_scope );

		wp_send_json_success( array(
			'ready_to_email'      => $ready_to_email,
			'not_contacted'       => $not_contacted,
			'new_this_week'       => $new_this_week,
			'contacted_this_week' => $contacted_this_week,
			// the person's own count, for the "leads to contact" banner
			'my_leads'            => class_exists( 'ZL_Dashboard_Tile' ) ? ZL_Dashboard_Tile::get_counts( (int) $ws_uid ) : null,
		) );
	}

	/** The searches, newest first, 20 a page, with their filters and counts, and what this person may do with each. */
	public function ajax_widget_batches() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$page     = max( 1, (int) ( $_POST['page'] ?? 1 ) );
		$per_page = 20;
		$offset   = ( $page - 1 ) * $per_page;

		global $wpdb;

		$batch_scope  = '';
		$can_see_others  = true;
		$can_see_revenue = true;
		$wb_uid = get_current_user_id();

		if ( class_exists( 'ZDZ_Data_Permissions' ) ) {
			$can_see_others  = ZDZ_Data_Permissions::can( $wb_uid, 'view_others_data' );
			$can_see_revenue = ZDZ_Data_Permissions::can( $wb_uid, 'view_company_revenue' );
		}

		$is_admin_user = current_user_can( 'manage_options' )
			|| in_array( 'zdz_owner', (array) wp_get_current_user()->roles, true )
			|| in_array( 'zdz_admin', (array) wp_get_current_user()->roles, true );

		if ( ! $is_admin_user || ! $can_see_others ) {
			$sp_code = '';
			if ( class_exists( 'ZL_Lead_Interaction' ) ) {
				$sp_code = ZL_Lead_Interaction::resolve_salesperson_code( $wb_uid );
			}
			if ( empty( $sp_code ) ) {
				$sp_code = (string) get_user_meta( $wb_uid, 'zdz_salesperson_initials', true );
			}
			// The searches run for their code, and those they ran themselves. With no code on file only the latter: never
			// everybody's.
			$batch_scope = $wpdb->prepare( " WHERE ( b.created_by = %d OR ( %s <> '' AND b.assigned_to = %s ) )", $wb_uid, $sp_code, $sp_code );
		}
		if ( ZL_Lead_Groups::pv_on( (int) $wb_uid ) ) {
			$batch_scope = $wpdb->prepare( ' WHERE b.pv_test = %d', $wb_uid );   // a Privacy View account: its own tests
		}

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_batches b" . ( $batch_scope ? $batch_scope : '' )
		);

		$salespeople = json_decode( get_option( 'zl_salespeople', '[]' ), true );
		if ( ! is_array( $salespeople ) || empty( $salespeople ) ) {
			$salespeople = zl_salespeople();
		}

		$batches = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.*,
			        (SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status <> 'dropped') AS lead_count,
			        (SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status = 'contacted') AS contacted_count
			 FROM {$wpdb->prefix}zl_batches b"
			. ( $batch_scope ? $batch_scope : '' ) . "
			 ORDER BY b.created_at DESC
			 LIMIT %d OFFSET %d",
			$per_page,
			$offset
		), ARRAY_A );

		$result = array();
		foreach ( $batches as $b ) {
			$sp_label = $b['assigned_to'] ?: '–';
			foreach ( $salespeople as $sp ) {
				if ( $sp['code'] === $b['assigned_to'] ) {
					$sp_label = $sp['name'] . ' (' . $sp['code'] . ')';
					break;
				}
			}

			$batch_opts = get_transient( "zl_batch_{$b['id']}_options" ) ?: array();

			$row = array(
				'id'                => (int) $b['id'],
				'batch_tag'         => $b['batch_tag'],
				'status'            => $b['status'],
				'is_test'           => (int) $b['is_test'],
				'assigned_to'       => $b['assigned_to'],
				'assigned_label'    => $sp_label,
				'total_leads'       => (int) $b['lead_count'],
				'contacted_count'   => (int) $b['contacted_count'],
				'product_filter'    => $b['product_filter'] ?: '',
				'city_zip_filter'   => $b['city_zip_filter'] ?: ( $batch_opts['city_zip_filter'] ?? '' ),
				'ai_summary'        => $b['ai_summary'] ?: '',
				'created_at'        => $b['created_at'],
				// filed as a lead group (its name, whose it is), or whether this person may file it
				'filed'             => ! empty( $b['filed_at'] ),
				'premise'           => (string) ( $b['premise'] ?? '' ),
				'owner_name'        => empty( $b['owner_user_id'] ) ? '' : ZL_Lead_Groups::name_of( (int) $b['owner_user_id'] ),
				'can_file'          => ZL_Lead_Groups::may_file( $b, (int) $wb_uid ),
				'can_delete'        => ZL_Lead_Groups::may_delete( $b, (int) $wb_uid ),
			);

			// amounts only for whoever may see the company's revenue
			if ( $can_see_revenue ) {
				$row['spend_min'] = (float) ( $b['spend_min'] ?: 0 );
				$row['spend_max'] = (float) ( $b['spend_max'] ?: 0 );
			}

			$result[] = $row;
		}

		wp_send_json_success( array(
			'batches'    => $result,
			'total'      => $total,
			'page'       => $page,
			'per_page'   => $per_page,
			'total_pages' => ceil( $total / $per_page ),
		) );
	}

	/** Who may do what in Leads, by role and by person. Administrators only; a feature that is not one is left out. */
	public function ajax_save_permissions() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( __( 'Only an administrator can change who may do what.', 'zorderz' ) );
		}

		$config_json = isset( $_POST['config'] ) ? wp_unslash( $_POST['config'] ) : '';
		$config      = json_decode( $config_json, true );

		if ( ! is_array( $config ) || ! isset( $config['roles'] ) ) {
			wp_send_json_error( __( 'That could not be read. Reload the page and try again.', 'zorderz' ) );
		}

		if ( ! isset( $config['users'] ) || ! is_array( $config['users'] ) ) {
			$config['users'] = array();
		}

		$valid_keys = ZL_Permissions::get_all_feature_keys();
		foreach ( $config['roles'] as $role => $features ) {
			if ( ! is_array( $features ) ) {
				$config['roles'][ $role ] = array();
				continue;
			}
			$config['roles'][ $role ] = array_values( array_filter( $features, function( $f ) use ( $valid_keys ) {
				return $f === 'all' || in_array( $f, $valid_keys, true );
			} ) );
		}

		foreach ( $config['users'] as $username => $features ) {
			if ( ! is_array( $features ) ) {
				unset( $config['users'][ $username ] );
				continue;
			}
			// ("!name" takes a feature away from this person)
			$config['users'][ $username ] = array_values( array_filter( $features, function( $f ) use ( $valid_keys ) {
				$clean = ltrim( $f, '!' );
				return in_array( $clean, $valid_keys, true );
			} ) );
			if ( empty( $config['users'][ $username ] ) ) {
				unset( $config['users'][ $username ] );
			}
		}

		ZL_Permissions::save_config( $config );

		wp_send_json_success( array( 'saved' => true ) );
	}

	// ═══════════════════════════════════════════════════════════════════
	// A search, on the server
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * The territories a search for this person keeps to: none for everybody, and none where the business set no service area
	 * (every person has a territory by name even then, and no customer would be in it).
	 */
	public static function territories_of( string $sp_code ): array {
		if ( '' === $sp_code || '_ALL_' === $sp_code || ! function_exists( 'zl_coverage_configured' ) || ! zl_coverage_configured() ) {
			return array();
		}
		foreach ( json_decode( (string) get_option( 'zl_salespeople', '[]' ), true ) ?: zl_salespeople() as $sp ) {
			if ( strtoupper( (string) $sp['code'] ) === strtoupper( $sp_code ) ) {
				return ZL_Sells::codes_of( (array) $sp );
			}
		}
		return array();
	}

	/**
	 * The moment (a Unix time) by which this request's work must be done. A host ends a PHP request after a fixed time,
	 * whatever set_time_limit() says, counted from when it arrived: two minutes is common. The budget is a little less (filter
	 * `zl_request_budget_seconds`, 110), and 15 seconds of it are kept for what a request still does after its last long step:
	 * save its state, say where it is, start the next request.
	 */
	public static function request_deadline(): float {
		$budget  = (int) apply_filters( 'zl_request_budget_seconds', 110 );
		$started = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : microtime( true );
		return $started + $budget - 15;
	}

	/** The whole seconds this request may still spend on one step: at least 1, because 0 means "no limit" to the Ai step. */
	public static function request_seconds_left(): int {
		return max( 1, (int) floor( self::request_deadline() - microtime( true ) ) );
	}

	/** What a person is told when a search broke: why, in the words of whatever failed. */
	public static function stopped_words( string $why ): string {
		/* translators: %s: the technical reason */
		return sprintf( __( 'The search stopped: %s', 'zorderz' ), $why );
	}

	/** Is this one of those sentences? Its reason may name a customer, so an account in Privacy View is not shown it. */
	public static function is_stopped_words( string $said ): bool {
		$around = explode( "\n", self::stopped_words( "\n" ), 2 );
		return '' === implode( '', $around ) || ( 0 === strpos( $said, $around[0] ) && substr( $said, strlen( $said ) - strlen( $around[1] ) ) === $around[1] );
	}

	/**
	 * End a search, only while it is still running: one that was closed out meanwhile stays as it is.
	 *
	 * @param string $status 'complete', 'no_matches' or 'failed'
	 * @param string $why    kept on the batch, for a screen opened later ('' = nothing to say)
	 * @return bool did this call end it?
	 */
	private function end_batch( int $batch_id, string $status, int $leads = 0, string $why = '' ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zl_batches SET status = %s, total_leads = %d, error_message = NULLIF( %s, '' ) WHERE id = %d AND status IN ('running', 'generating')",
			$status, $leads, $why, $batch_id ) );
	}

	/** Free a person to run the next search, but only when their lock is still this search's: it may be a newer one's by now. */
	private function release_batch_lock( $lock_key, int $batch_id ): void {
		if ( is_string( $lock_key ) && '' !== $lock_key && (int) get_transient( $lock_key ) === $batch_id ) {
			delete_transient( $lock_key );
		}
	}

	/**
	 * Answer the page now and go on working. wp_send_json_success() would end the request, so the answer is written here;
	 * fastcgi_finish_request() or litespeed_finish_request() lets the page go where the server has one, and elsewhere the
	 * length of the answer tells the browser that it is complete.
	 *
	 * @param array $data what wp_send_json_success() would have sent
	 */
	private function flush_json_and_continue( $data ) {
		ignore_user_abort( true );

		$json = wp_json_encode( array( 'success' => true, 'data' => $data ) );

		// Whatever was printed before is thrown away: in front of the JSON it would spoil it.
		while ( ob_get_level() ) {
			ob_end_clean();
		}

		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
			header( 'Connection: close' );
			header( 'Content-Length: ' . strlen( $json ) );
		}

		echo $json;
		flush();

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} elseif ( function_exists( 'litespeed_finish_request' ) ) {
			litespeed_finish_request();
		}
		@set_time_limit( 900 );
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}
	}

	/**
	 * The filters of a search in words, for the sentence that says why nothing matched.
	 *
	 * @param string $product_filter
	 * @param string $sp_code
	 * @param array  $batch_options
	 * @return string[]
	 */
	private function zl_applied_filter_labels( $product_filter, $sp_code, $batch_options ) {
		$labels = array();
		if ( trim( (string) $product_filter ) !== '' ) {
			$labels[] = 'product: "' . trim( (string) $product_filter ) . '"';
		}
		$sp = trim( (string) $sp_code );
		if ( $sp !== '' && $sp !== '_ALL_' ) {
			$labels[] = 'salesperson: ' . $sp;
		} elseif ( $sp === '_ALL_' ) {
			$labels[] = 'salesperson: All';
		}
		$cz = isset( $batch_options['city_zip_filter'] ) ? trim( (string) $batch_options['city_zip_filter'] ) : '';
		if ( $cz !== '' ) {
			$labels[] = 'place: ' . $cz;
		}
		$spend = array( 'spend_min' => (float) ( $batch_options['spend_min'] ?? 0 ), 'spend_max' => (float) ( $batch_options['spend_max'] ?? 0 ) );
		if ( max( $spend ) > 0 ) {
			$labels[] = ZL_Lead_Groups::search_words( $spend );
		}
		$days = (int) ( $batch_options['lookback_days'] ?? 0 );
		if ( ZL_Choices::is_all( $days ) ) {
			$labels[] = __( 'all history', 'zorderz' );
		} elseif ( $days > 0 ) {
			/* translators: %d: how many days back the search looked */
			$labels[] = sprintf( _n( 'last %d day', 'last %d days', $days, 'zorderz' ), $days );
		}
		return $labels;
	}

	/**
	 * Where a search stands, for the page that watches it: its progress line, the row's own time (the sweep that closes silent
	 * searches reads it), and ZL_Progress, whose heartbeat tells a slow search from a dead one.
	 *
	 * @param int    $batch_id
	 * @param string $step     the step, in one word
	 * @param int    $pct      0 to 100
	 * @param string $message  what the person reads
	 * @param string $status   'running', 'complete', 'no_matches' or 'error'
	 */
	private function update_batch_progress( $batch_id, $step, $pct, $message, $status = 'running' ) {
		set_transient( "zl_batch_progress_{$batch_id}", array(
			'batch_id' => $batch_id,
			'step'     => $step,
			'pct'      => max( 0, min( 100, (int) $pct ) ),
			'message'  => $message,
			'status'   => $status,
			'updated'  => time(),
		), 3600 );

		global $wpdb;
		$wpdb->update(
			$wpdb->prefix . 'zl_batches',
			array( 'updated_at' => current_time( 'mysql', true ) ),
			array( 'id' => $batch_id ),
			array( '%s' ),
			array( '%d' )
		);

		if ( class_exists( 'ZL_Progress' ) ) {
			$existing = ZL_Progress::get( $batch_id );
			if ( ! is_array( $existing ) ) {
				ZL_Progress::start( $batch_id, $message );
			}
			if ( $status === 'complete' ) {
				ZL_Progress::complete( $batch_id );
			} elseif ( $status === 'no_matches' ) {
				// nothing matched: a search that ended well, not a failure
				ZL_Progress::complete( $batch_id );
			} elseif ( $status === 'error' ) {
				ZL_Progress::fail( $batch_id, $message );
			} else {
				ZL_Progress::stage( $batch_id, $message, $step );
			}
		}
	}

	/** Start a search: its row is made, the page is answered with its number, and the work goes on here. One at a time per person. */
	public function ajax_start_background() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$is_test  = (int) ( $_POST['is_test'] ?? 0 );
		$sp_code  = sanitize_text_field( wp_unslash( $_POST['salesperson'] ?? '' ) );
		$user_id  = get_current_user_id();
		$pv        = ZL_Lead_Groups::pv_on( (int) $user_id );
		$full_size = 0;
		if ( $pv ) {
			if ( ! class_exists( 'ZL_Privacy_View' ) || ! ZL_Privacy_View::on( $user_id ) ) {
				wp_send_json_error( __( 'Not available in Privacy View.', 'zorderz' ), 403 );
			}
			$full_size = 1 === $is_test ? 0 : 1;   // a full batch of this account's is a test that finds as many leads
			$is_test   = 1;                        // its search is always a test, for everybody's customers
			$sp_code   = '_ALL_';
		}

		$filters = array(
			'salesperson'        => $sp_code,
			'lookback_days'      => (int) ( $_POST['lookback_days'] ?? 0 ),
			'product_filter'     => sanitize_text_field( wp_unslash( $_POST['product_filter'] ?? '' ) ),
			'city_zip_filter'    => sanitize_text_field( wp_unslash( $_POST['city_zip_filter'] ?? '' ) ),
			'spend_min'          => (float) ( $_POST['spend_min'] ?? 0 ),
			'spend_max'          => (float) ( $_POST['spend_max'] ?? 0 ),
			'is_test'            => $is_test,
		);
		if ( $pv ) {
			$filters['lookback_days'] = min( ZL_Privacy_View::MAX_LOOKBACK, max( 0, $filters['lookback_days'] ) );
		}

		$lock_key = 'zl_batch_lock_' . $user_id;
		$existing = get_transient( $lock_key );
		if ( $existing ) {
			/* translators: %s: the number of the search that runs */
			wp_send_json_error( sprintf( __( 'A search is already running (#%s). Wait until it is done, then try again.', 'zorderz' ), $existing ) );
			return;
		}
		if ( $pv && ! ZL_Privacy_View::take_slot( (int) $user_id ) ) {   // the last check: a start that is refused takes none
			wp_send_json_error( ZL_Privacy_View::day_full(), 429 );
		}

		$salespeople = json_decode( get_option( 'zl_salespeople', '[]' ), true ) ?: zl_salespeople();
		$sp_name     = $sp_code;
		foreach ( $salespeople as $sp ) {
			if ( $sp['code'] === $sp_code ) {
				$sp_name = $sp['name'];
				break;
			}
		}
		$date_str  = current_time( 'M j' );
		$type_str  = $is_test ? 'TEST' : 'FULL';
		$batch_tag = $pv ? ZL_Privacy_View::tag( $date_str ) : "{$type_str} · {$sp_name} · {$date_str}";

		global $wpdb;
		$lookback = $filters['lookback_days'] > 0 ? $filters['lookback_days'] : ZL_Choices::lookback();
		$wpdb->insert(
			$wpdb->prefix . 'zl_batches',
			array(
				'batch_tag'          => $batch_tag,
				'status'             => 'running',
				'is_test'            => $is_test,
				'assigned_to'        => $sp_code,
				'product_filter'     => $filters['product_filter'],
				'city_zip_filter'    => $filters['city_zip_filter'],
				'spend_min'          => $filters['spend_min'],
				'spend_max'          => $filters['spend_max'],
				'created_at'         => current_time( 'mysql', true ),
				'created_by'         => $user_id,    // whoever ran it: they may file it, and its lead group says who found it
				'lookback_days'      => $lookback,
				'pv_test'            => $pv ? $user_id : 0,
			),
			array( '%s', '%s', '%d', '%s', '%s', '%s', '%f', '%f', '%s', '%d', '%d', '%d' )
		);

		$batch_id = $wpdb->insert_id;
		if ( ! $batch_id ) {
			wp_send_json_error( __( 'The search could not be started. Try again.', 'zorderz' ) );
			return;
		}
		function_exists( 'zl_usage' ) && zl_usage( 'leads_generated', $batch_id );   // counted when the batch starts (it runs on after the answer)

		set_transient( "zl_batch_{$batch_id}_options", array(
			'is_test'            => $is_test,
			'salesperson'        => $sp_code,
			'lookback_days'      => $lookback,
			'product_filter'     => $filters['product_filter'],
			'city_zip_filter'    => $filters['city_zip_filter'],
			'spend_min'          => $filters['spend_min'],
			'spend_max'          => $filters['spend_max'],
			'full_size'          => $full_size,
		), ZL_TRANSIENT_TTL );

		set_transient( $lock_key, $batch_id, 600 );

		$this->update_batch_progress( $batch_id, 'starting', 2, __( 'The search has started. It runs in the background…', 'zorderz' ), 'running' );

		$this->flush_json_and_continue( array(
			'batch_id'   => $batch_id,
			'batch_tag'  => $batch_tag,
			'background' => true,
		) );

		// Every Ai call from here on fits in what is left of this request.
		ZL_Poe_Client::set_deadline( self::request_deadline() );
		$this->run_background_pipeline( $batch_id, $filters, $is_test );
	}

	/** The first part of a search: whose invoices there are, whom the filters can match, and the first group to look up. */
	private function run_background_pipeline( $batch_id, $filters, $is_test ) {
		global $wpdb;
		$user_id  = get_current_user_id();
		$lock_key = 'zl_batch_lock_' . $user_id;

		try {
			// ── The invoices ──
			@set_time_limit( 300 );
			$gen = new ZL_Lead_Generator();
			$gen->init_clients();

			$batch_options = get_transient( "zl_batch_{$batch_id}_options" ) ?: array();
			$lookback_days = $batch_options['lookback_days'] ?? ZL_Choices::LOOKBACK;
			$sp_code       = $batch_options['salesperson'] ?? '';

			// '_ALL_': a search for everybody
			if ( empty( $sp_code ) || $sp_code === 'all' ) {
				$sp_code = '_ALL_';
			}

			// The site's own copy of the billing system first: a search with a place or a spend range asks it who matches.
			// Nobody: the search ends here. Some: only they are looked up below. Not used: everybody is checked, and it says why.
			$fetching  = __( 'Fetching invoices from the billing system…', 'zorderz' );
			$has_terms = array() !== ZL_Copy_Shortlist::terms( (string) ( $batch_options['city_zip_filter'] ?? '' ) );
			$copy      = ZL_Copy_Shortlist::ask( $batch_options, (int) $lookback_days );
			if ( $copy['used'] && ! $copy['ids'] && ! $copy['unplaced'] ) {
				$why = ZL_Copy_Shortlist::none_message( $copy, ZL_Copy_Shortlist::applied( $batch_options, (int) $lookback_days ), (float) ( $batch_options['spend_max'] ?? 0 ) );
				if ( $this->end_batch( (int) $batch_id, 'no_matches', 0, $why ) ) {
					$this->update_batch_progress( $batch_id, 'no_matches', 100, $why, 'no_matches' );
				}
				$this->release_batch_lock( $lock_key, (int) $batch_id );
				$this->cleanup_batch_transients( $batch_id );
				return;
			}
			if ( $copy['used'] ) {
				/* translators: %s: a number of customers */
				$fetching = sprintf( _n( 'The site\'s copy found %s matching customer.', 'The site\'s copy found %s matching customers.', (int) $copy['matched'], 'zorderz' ), number_format_i18n( (int) $copy['matched'] ) ) . ' ' . $fetching;
			} elseif ( ZL_Copy_Shortlist::wanted( $batch_options ) ) {
				/* translators: %s: why the site's copy was not used */
				$fetching = sprintf( __( 'Checking every customer (%s).', 'zorderz' ), $copy['reason'] ) . ' ' . $fetching;
			}
			$this->update_batch_progress( $batch_id, 'fetch_invoices', 5, $fetching );

			$page         = 1;
			$total_pages  = 1;
			$all_invoices = array();
			$skip_lines   = false;
			do {
				@set_time_limit( 120 );
				$result = $gen->fetch_invoices_page( $lookback_days, $page, 100, $skip_lines );
				if ( ! $result || empty( $result['invoices'] ) ) {
					break;
				}
				$all_invoices = array_merge( $all_invoices, $result['invoices'] );
				$skip_lines   = ! empty( $result['_without_lines'] ); // the pages after a first one that only came without its lines
				$total_pages  = max( $total_pages, (int) ( $result['total_pages'] ?? 1 ) );
				$page++;

				$pct_fetch = 5 + (int) ( ( $page / max( 1, $total_pages ) ) * 10 );
				$this->update_batch_progress( $batch_id, 'fetch_invoices', min( 15, $pct_fetch ),
					/* translators: 1: a page, 2: how many pages */
					sprintf( __( 'Reading invoices, page %1$d of %2$d…', 'zorderz' ), min( $page, $total_pages ), $total_pages ) );
			} while ( $page <= $total_pages );


			$grouped = array();
			foreach ( $all_invoices as $inv ) {
				$cid = $inv['customerid'] ?? ( $inv['customer_id'] ?? '' );
				if ( ! empty( $cid ) ) {
					$grouped[ $cid ][] = $inv;
				}
			}
			// Only the copy's customers are looked up, and those it cannot rule out (checked by billing address).
			$copy_found = 0;
			$copy_extra = array();
			if ( $copy['used'] ) {
				$copy_extra = ZL_Copy_Shortlist::extras( $grouped, $copy, ZL_Copy_Shortlist::terms( (string) ( $batch_options['city_zip_filter'] ?? '' ) ) );
				$copy_found = count( ZL_Copy_Shortlist::keep( $grouped, $copy['ids'] ) );
				$grouped    = ZL_Copy_Shortlist::keep( $grouped, $copy['ids'] + $copy_extra );
			}
			$customer_ids    = array_keys( $grouped );
			$total_customers = count( $customer_ids );

			$total_invoices_count = count( $all_invoices );

			// Kept in parts of so many customers: a request that looks up a few of them loads one part, not a large customer list.
			$bg_chunk_size  = 200;
			$bg_chunk_count = (int) ceil( $total_customers / $bg_chunk_size );
			for ( $bci = 0; $bci < $bg_chunk_count; $bci++ ) {
				$bc_ids  = array_slice( $customer_ids, $bci * $bg_chunk_size, $bg_chunk_size );
				$bc_data = array();
				foreach ( $bc_ids as $bc_id ) {
					if ( isset( $grouped[ $bc_id ] ) ) { $bc_data[ $bc_id ] = $grouped[ $bc_id ]; }
				}
				$this->set_compressed_transient( "zl_batch_{$batch_id}_cchunk_{$bci}", $bc_data, ZL_TRANSIENT_TTL );
			}

			// A long list of invoices is large: it leaves the memory as soon as its parts are kept.
			unset( $grouped );

			$inv_count = $total_invoices_count;
			if ( 0 === $inv_count ) {
				$why = ZL_Choices::is_all( $lookback_days )
					? __( 'No invoices were found. Check that the billing system is connected (Leads settings), then run the search again.', 'zorderz' )
					/* translators: %d: how many days back the search looked */
					: sprintf( __( 'No invoices were found in the last %d days. Check that the billing system is connected (Leads settings), then run the search again.', 'zorderz' ), (int) $lookback_days );
				$this->update_batch_progress( $batch_id, 'error', 0, $why, 'error' );
				$this->end_batch( (int) $batch_id, 'failed', 0, $why );
				$this->release_batch_lock( $lock_key, (int) $batch_id );
				return;
			}

			$this->update_batch_progress( $batch_id, 'fetch_invoices', 15, $copy['used']
				/* translators: %s: a number of invoices */
				? sprintf( _n( 'Fetched %s invoice.', 'Fetched %s invoices.', $inv_count, 'zorderz' ), number_format_i18n( $inv_count ) ) . ' ' . ZL_Copy_Shortlist::used_message( $copy, $copy_found, count( $copy_extra ), $has_terms )
				/* translators: 1: a number of invoices, 2: a number of customers */
				: sprintf( __( 'Read %1$s invoices of %2$s customers.', 'zorderz' ), number_format_i18n( $inv_count ), number_format_i18n( $total_customers ) ) );

			// ── The product filter: which invoice lines match it ──
			$product_filter  = $batch_options['product_filter'] ?? '';
			$expanded_filter = '';
			if ( ! empty( $product_filter ) && $gen->has_ai() ) {
				$this->update_batch_progress( $batch_id, 'expand_filter', 18,
					/* translators: %s: the product filter as typed */
					sprintf( __( 'The Ai reads which invoice lines match "%s"…', 'zorderz' ), $product_filter ) );
				try {
					$unique_names = array();
					foreach ( $all_invoices as $inv ) {
						foreach ( ( $inv['lines'] ?? array() ) as $line ) {
							$name = $line['name'] ?? ( $line['description'] ?? '' );
							if ( ! empty( $name ) ) {
								$unique_names[ strtolower( trim( $name ) ) ] = true;
							}
						}
					}
					$expanded_filter = $gen->ai_expand_product_filter_from_names( array_values( array_keys( $unique_names ) ), $product_filter, self::request_seconds_left() );
					if ( ! empty( $expanded_filter ) ) {
						set_transient( "zl_batch_{$batch_id}_expanded_filter", $expanded_filter, ZL_TRANSIENT_TTL );
					}
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Leads: the product filter could not be read by the Ai: ' . $e->getMessage() );
				}
				$mn = is_array( $expanded_filter ) ? count( $expanded_filter['matched_names'] ?? array() ) : 0;
				$kw = is_array( $expanded_filter ) ? count( $expanded_filter['keywords'] ?? array() ) : 0;
				if ( is_array( $expanded_filter ) && ! empty( $expanded_filter['ai_used'] ) ) {
					$this->update_batch_progress( $batch_id, 'expand_filter', 20,
						/* translators: 1: how many invoice lines match, 2: how many search words, 3: how many different lines there are */
						sprintf( __( 'The Ai found %1$d matching invoice lines and %2$d search words, of %3$d different lines.', 'zorderz' ), $mn, $kw, count( $unique_names ) ) );
				} else {
					$this->update_batch_progress( $batch_id, 'expand_filter', 20, self::no_ai_words( (string) $product_filter, (array) $expanded_filter ) );
				}
			}

			unset( $all_invoices, $unique_names );

			// ── Looking the customers up: a few in each request, which starts the next one ──
			// What the requests hand on is in transients: _enrich_state, _candidates, _cchunk_N, _options and _expanded_filter.
			$leads_per_batch = (int) get_option( 'zl_leads_per_batch', 50 );
			$has_pf          = ! empty( $product_filter );
			$small_test      = $is_test && empty( $batch_options['full_size'] );   // a full-size test looks as far as a full search
			$early_stop      = $small_test
				? ( $has_pf ? 30 : 10 )
				: ( $leads_per_batch * ( $has_pf ? 5 : 3 ) );

			$sp_territories = self::territories_of( (string) $sp_code );

			set_transient( "zl_batch_{$batch_id}_enrich_state", array(
				'offset'          => 0,
				'processed'       => 0,
				'total_customers' => $total_customers,
				'chunk_size'      => 25,
				'bg_chunk_size'   => $bg_chunk_size,
				'early_stop'      => $early_stop,
				'sp_code'         => $sp_code,
				'sp_territories'  => $sp_territories,
				'inv_count'       => $total_invoices_count,
				'product_filter'  => $product_filter,
				'is_test'         => $is_test,
				'customer_ids'    => $customer_ids,
				'lock_key'        => $lock_key,
				'copy_used'       => $copy['used'],
				'copy_check'      => $copy_extra,                       // whose billing address is still checked, each against its places
				'copy_steps'      => (array) ( $copy['steps'] ?? array() ),
				'copy_words'      => $copy['used']
					? ZL_Copy_Shortlist::end_words( $copy, $copy_found, count( $copy_extra ), $has_terms )
					: ( ZL_Copy_Shortlist::wanted( $batch_options ) ? ZL_Copy_Shortlist::unused_words( (string) $copy['reason'] ) : '' ),
			), ZL_TRANSIENT_TTL );

			$this->set_compressed_transient( "zl_batch_{$batch_id}_candidates", array(), ZL_TRANSIENT_TTL );

			$this->update_batch_progress( $batch_id, 'enrich', 20,
				/* translators: %s: a number of customers */
				sprintf( __( 'Looking up %s customers…', 'zorderz' ), number_format_i18n( $total_customers ) ) );

			$this->dispatch_enrich_chunk( $batch_id );


		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: search #' . (int) $batch_id . ' stopped: ' . $e->getMessage() );
			$why = self::stopped_words( $e->getMessage() );
			$this->update_batch_progress( $batch_id, 'error', 0, $why, 'error' );
			$this->end_batch( (int) $batch_id, 'failed', 0, $why );
			$this->release_batch_lock( $lock_key, (int) $batch_id );
		}
	}

	/** What a person is told when the Ai did not expand their product filter: why, and that the search goes on with their words. */
	private static function no_ai_words( string $filter, array $result ): string {
		$not_asked = array( // nothing failed: there was nothing the Ai could be asked
			/* translators: %s: the product filter as typed */
			'names'  => __( 'Names are not sent to the Ai, so "%s" is matched by its own words.', 'zorderz' ),
			/* translators: %s: the product filter as typed */
			'lines'  => __( 'No invoice line says what was bought, so "%s" is matched by its own words.', 'zorderz' ),
			/* translators: %s: the product filter as typed */
			'people' => __( 'The site does not know its customers by name yet, so the Ai is not asked, and "%s" is matched by its own words.', 'zorderz' ),
		);
		if ( isset( $not_asked[ $result['not_asked'] ?? '' ] ) ) {
			return sprintf( $not_asked[ $result['not_asked'] ], $filter );
		}
		if ( ! empty( $result['no_time'] ) ) {
			/* translators: %s: the product filter as typed */
			return sprintf( __( 'There was no time left to ask the Ai, so "%s" is matched by its own words.', 'zorderz' ), $filter );
		}
		if ( ! empty( $result['timed_out'] ) ) {
			/* translators: %s: the product filter as typed */
			return sprintf( __( 'The Ai did not answer in time, so "%s" is matched by its own words.', 'zorderz' ), $filter );
		}
		/* translators: %s: the product filter as typed */
		return sprintf( __( 'The Ai step failed, so "%s" is matched by its own words.', 'zorderz' ), $filter );
	}

	// ═══════════════════════════════════════════════════════════════════
	// The requests a search makes to itself
	// ═══════════════════════════════════════════════════════════════════

	/**
	 * Start the next request of a search without waiting for it: each has its own time from the host.
	 *
	 * @param int    $batch_id
	 * @param string $action   'zl_bg_enrich_chunk' (the next customers) or 'zl_bg_finalize' (the end)
	 */
	private function dispatch_enrich_chunk( $batch_id, $action = 'zl_bg_enrich_chunk' ) {
		// The search's own token is the check: a nonce belongs to a signed-in person, and this request carries no sign-in.
		$token_key = "zl_batch_{$batch_id}_relay_token";
		$token     = get_transient( $token_key );
		if ( ! $token ) {
			$token = wp_generate_password( 32, false );
			set_transient( $token_key, $token, ZL_TRANSIENT_TTL );
		}

		$url = admin_url( 'admin-ajax.php' );
		wp_remote_post( $url, array(
			'timeout'   => 1,
			'blocking'  => false,
			// The relay token authorises the background endpoints, so it is never sent without
			// certificate verification. A host whose loopback uses a self-signed certificate can
			// opt out explicitly through WordPress' own https_local_ssl_verify filter.
			'sslverify' => (bool) apply_filters( 'https_local_ssl_verify', true ),
			'body'      => array(
				'action'      => $action,
				'batch_id'    => $batch_id,
				'relay_token' => $token,
			),
		) );
	}

	/**
	 * The next customers of a search: read from the billing system and the CRM, held against its filters, kept when they match.
	 * Then the request for the ones after them is started, or the end when there are enough or no more. Called only by
	 * dispatch_enrich_chunk().
	 */
	public function ajax_bg_enrich_chunk() {
		$batch_id = (int) ( $_POST['batch_id'] ?? 0 );
		if ( ! $batch_id ) { wp_die( 'No batch_id' ); }

		$token     = is_string( $_POST['relay_token'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['relay_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the per-batch relay token is the check, compared with hash_equals() below (a cookieless loopback carries no WordPress nonce)
		$token_key = "zl_batch_{$batch_id}_relay_token";
		$expected  = get_transient( $token_key );
		if ( '' === $token || ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $token ) ) {
			error_log( "Zorderz Leads: a request for search #{$batch_id} had the wrong token" );
			wp_die( 'Invalid relay token' );
		}

		@set_time_limit( 120 );
		ignore_user_abort( true );

		// A search that ended while this hop waited (closed out, or deleted) is not carried on.
		$row = ZL_Lead_Groups::batch( $batch_id );
		if ( ! $row || ! ZL_Lead_Groups::is_running( $row ) ) {
			wp_die();
		}
		ZL_Poe_Client::set_deadline( self::request_deadline() );

		$state = get_transient( "zl_batch_{$batch_id}_enrich_state" );
		if ( ! is_array( $state ) ) {
			error_log( "Zorderz Leads: search #{$batch_id} has lost its place and stops" );
			wp_die();
		}

		$offset          = (int) $state['offset'];
		$processed       = (int) $state['processed'];
		$total_customers = (int) $state['total_customers'];
		$chunk_size      = (int) $state['chunk_size'];
		$bg_chunk_size   = (int) $state['bg_chunk_size'];
		$early_stop      = (int) $state['early_stop'];
		$sp_code         = $state['sp_code'] ?? '';
		$sp_territories  = $state['sp_territories'] ?? array();
		$product_filter  = $state['product_filter'] ?? '';
		$is_test         = (int) ( $state['is_test'] ?? 0 );
		$customer_ids    = $state['customer_ids'] ?? array();
		$lock_key        = $state['lock_key'] ?? '';

		$candidates = $this->get_compressed_transient( "zl_batch_{$batch_id}_candidates" );
		if ( ! is_array( $candidates ) ) { $candidates = array(); }

		if ( $offset >= $total_customers || count( $candidates ) >= $early_stop ) {
			$this->set_compressed_transient( "zl_batch_{$batch_id}_candidates", $candidates, ZL_TRANSIENT_TTL );
			$this->dispatch_enrich_chunk( $batch_id, 'zl_bg_finalize' );
			wp_die();
		}

		$batch_options   = get_transient( "zl_batch_{$batch_id}_options" ) ?: array();
		$expanded_filter = ! empty( $product_filter ) ? ( get_transient( "zl_batch_{$batch_id}_expanded_filter" ) ?: null ) : null;

		$gen = new ZL_Lead_Generator();
		$gen->init_clients();
		$slice = array_slice( $customer_ids, $offset, $chunk_size );
		$chunk_invoices = array();

		foreach ( $slice as $cid ) {
			$global_pos = array_search( $cid, $customer_ids, true );
			if ( $global_pos === false ) { continue; }
			$ci = (int) floor( $global_pos / $bg_chunk_size );
			$cchunk = $this->get_compressed_transient( "zl_batch_{$batch_id}_cchunk_{$ci}" );
			if ( is_array( $cchunk ) && isset( $cchunk[ $cid ] ) ) {
				$chunk_invoices[ $cid ] = $cchunk[ $cid ];
			}
		}
		unset( $cchunk );

		if ( class_exists( 'ZL_Progress' ) ) {
			ZL_Progress::heartbeat( $batch_id );
		}

		// What needs no look-up is checked first, so a customer it turns away is never looked up in the billing system or the
		// CRM: the cooldown, and the spend range, from the invoices already read.
		$turned_away = array();   // customer id => the gate
		$s_min       = (float) ( $batch_options['spend_min'] ?? 0 );
		$s_max       = (float) ( $batch_options['spend_max'] ?? 0 );
		foreach ( $slice as $cid ) {
			try {
				if ( $gen->is_within_cooldown( $cid ) ) {
					$turned_away[ $cid ] = 'cooldown';
				} elseif ( $s_min > 0 || $s_max > 0 ) {
					$bought = $gen->parse_purchase_history( $chunk_invoices[ $cid ] ?? array() );
					if ( ! $gen->filter_by_spend( array( array( 'total_value' => $bought['total_value'] ?? 0 ) ), $s_min, $s_max ) ) {
						$turned_away[ $cid ] = 'spend';
					}
				}
			} catch ( \Throwable $e ) {
				// One customer's unreadable invoice never stops the chunk: the loop below meets it again.
				error_log( 'Zorderz Leads: a customer could not be checked before the look-ups (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- fixed words and the kind of failure, for whoever looks into it
			}
		}

		// The CRM is asked about all of their emails at once
		if ( method_exists( $gen, 'prime_nutshell_cache_from_emails' ) ) {
			$chunk_emails = array();
			foreach ( $slice as $cid ) {
				if ( isset( $turned_away[ $cid ] ) ) {
					continue;
				}
				$fb_client = $gen->get_fb_client_cached( $cid );
				if ( is_array( $fb_client ) && ! empty( $fb_client['email'] ) ) {
					$chunk_emails[] = trim( (string) $fb_client['email'] );
				}
			}
			if ( ! empty( $chunk_emails ) ) {
				try {
					$ns_cap = (int) apply_filters( 'zlg_nutshell_parallel', ZL_NUTSHELL_PARALLEL );
					$gen->prime_nutshell_cache_from_emails( $chunk_emails, max( 1, $ns_cap ) );
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Leads: the CRM could not be asked about many customers at once, so each is asked by itself: ' . $e->getMessage() );
				}
			}
		}

		// Why customers were turned away, counted over the whole search: an empty result names the gate that emptied it.
		$dropped   = isset( $state['dropped'] ) && is_array( $state['dropped'] ) ? $state['dropped'] : array();
		$terr_seen = isset( $state['territories_seen'] ) && is_array( $state['territories_seen'] ) ? $state['territories_seen'] : array();
		$drop      = function ( string $gate, int $n = 1 ) use ( &$dropped ) {
			if ( $n > 0 ) {
				$dropped[ $gate ] = ( $dropped[ $gate ] ?? 0 ) + $n;
			}
		};

		foreach ( $slice as $cid ) {
			$processed++;
			try {
				$invoices = $chunk_invoices[ $cid ] ?? array();

				if ( isset( $turned_away[ $cid ] ) ) { $drop( $turned_away[ $cid ] ); continue; }

				if ( ! empty( $product_filter ) ) {
					$filter_data  = $expanded_filter ?: $product_filter;
					$raw_purchase = $gen->parse_purchase_history( $invoices );
					$temp = array(
						'purchase_summary'   => $raw_purchase['summary'],
						'purchase_history'   => wp_json_encode( $raw_purchase['items'] ),
						'nutshell_interests' => '',
					);
					if ( ! $gen->matches_product_filter( $temp, $filter_data ) ) { $drop( 'product' ); continue; }
				}

				$fail_reason = null;
				$candidate   = $gen->enrich_customer( $cid, $invoices, $fail_reason );
				if ( ! $candidate ) { $drop( 'enrich' ); continue; }

				if ( ! empty( $sp_territories ) ) {
					$ct = strtoupper( trim( $candidate['territory'] ?? '' ) );
					if ( '' !== $ct ) { $terr_seen[ $ct ] = ( $terr_seen[ $ct ] ?? 0 ) + 1; }
					if ( empty( $ct ) || ! ZL_Sells::covers( $ct, $sp_territories ) ) { $drop( 'territory' ); continue; }
				}

				$is_dup   = false;
				$cand_cid = $candidate['customer_id'] ?? $cid;
				foreach ( $candidates as $existing ) {
					if ( ( $existing['customer_id'] ?? '' ) === $cand_cid ) { $is_dup = true; break; }
				}
				if ( $is_dup ) { $drop( 'duplicate' ); } else { $candidates[] = $candidate; }
			} catch ( \Throwable $e ) {
				$drop( 'unread' );
				error_log( 'Zorderz Leads: customer ' . $cid . ' could not be looked up: ' . $e->getMessage() );
			}
		}

		// Place and spend, now that each customer's address and whole spending are known
		$city_zip = $batch_options['city_zip_filter'] ?? '';
		$in_place = count( $candidates );
		if ( ! empty( $city_zip ) && empty( $state['copy_used'] ) ) {
			$candidates = $gen->filter_by_city_zip( $candidates, $city_zip );
		} elseif ( ! empty( $city_zip ) && ! empty( $state['copy_check'] ) ) {
			// The copy matched the job's own town, so its customers stay whatever town they are billed in. The ones it could not
			// judge are checked by billing address.
			$check      = (array) $state['copy_check'];
			$steps      = (array) ( $state['copy_steps'] ?? array() );
			$candidates = array_values( array_filter( $candidates, function ( $c ) use ( $check, $steps ) {
				$k = (string) ( $c['freshbooks_client_id'] ?? '' );
				return ! isset( $check[ $k ] ) || ZL_Copy_Shortlist::billing_ok( $c['city'] ?? '', (array) $check[ $k ], $steps );
			} ) );
		}
		$drop( 'place', $in_place - count( $candidates ) );
		$in_range = count( $candidates );
		if ( $s_min > 0 || $s_max > 0 ) { $candidates = $gen->filter_by_spend( $candidates, $s_min, $s_max ); }
		$drop( 'spend', $in_range - count( $candidates ) );

		$pct = 20 + (int) ( ( $processed / max( 1, $total_customers ) ) * 25 );
		$this->update_batch_progress( $batch_id, 'enrich', min( 45, $pct ),
			/* translators: 1: customers looked up so far, 2: how many there are, 3: how many match so far */
			sprintf( __( 'Looked up %1$s of %2$s customers; %3$s match so far…', 'zorderz' ), number_format_i18n( $processed ), number_format_i18n( $total_customers ), number_format_i18n( count( $candidates ) ) ) );

		$state['offset']           = $offset + $chunk_size;
		$state['processed']        = $processed;
		$state['dropped']          = $dropped;
		$state['territories_seen'] = $terr_seen;
		set_transient( "zl_batch_{$batch_id}_enrich_state", $state, ZL_TRANSIENT_TTL );
		$this->set_compressed_transient( "zl_batch_{$batch_id}_candidates", $candidates, ZL_TRANSIENT_TTL );

		$this->dispatch_enrich_chunk( $batch_id );
		wp_die();
	}

	/**
	 * The end of a search: the score chooses the leads, the Ai checks each against the product filter, shortens what they
	 * bought and writes a summary, and a full search for a named salesperson is filed to them. Called only by
	 * dispatch_enrich_chunk().
	 */
	public function ajax_bg_finalize() {
		$batch_id = (int) ( $_POST['batch_id'] ?? 0 );
		if ( ! $batch_id ) { wp_die( 'No batch_id' ); }

		$token     = is_string( $_POST['relay_token'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['relay_token'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the per-batch relay token is the check, compared with hash_equals() below (a cookieless loopback carries no WordPress nonce)
		$token_key = "zl_batch_{$batch_id}_relay_token";
		$expected  = get_transient( $token_key );
		if ( '' === $token || ! is_string( $expected ) || '' === $expected || ! hash_equals( $expected, $token ) ) {
			error_log( "Zorderz Leads: a request to end search #{$batch_id} had the wrong token" );
			wp_die( 'Invalid relay token' );
		}

		@set_time_limit( 300 );
		ignore_user_abort( true );
		// The Ai checks below share this request with everything else: each waits at most the time left, and one that is
		// skipped or times out takes its step's own fallback, so the search ends instead of being cut off.
		ZL_Poe_Client::set_deadline( self::request_deadline() );

		global $wpdb;
		$row = ZL_Lead_Groups::batch( $batch_id );
		if ( ! $row || ! ZL_Lead_Groups::is_running( $row ) ) {
			wp_die();
		}

		$state      = get_transient( "zl_batch_{$batch_id}_enrich_state" );
		$candidates = $this->get_compressed_transient( "zl_batch_{$batch_id}_candidates" );
		if ( ! is_array( $candidates ) ) { $candidates = array(); }

		$batch_options  = get_transient( "zl_batch_{$batch_id}_options" ) ?: array();
		$sp_code        = $state['sp_code'] ?? '';
		$product_filter = $state['product_filter'] ?? '';
		$is_test        = (int) ( $state['is_test'] ?? 0 );
		$lock_key       = $state['lock_key'] ?? '';
		// The batch row is the truth for "a test" and "for everybody", even when the state above is gone. Only ever stricter.
		$is_test = 1 === (int) $row['is_test'] ? 1 : $is_test;
		$sp_code = '_ALL_' === (string) $row['assigned_to'] ? '_ALL_' : $sp_code;
		$inv_count      = (int) ( $state['inv_count'] ?? 0 );
		$processed      = (int) ( $state['processed'] ?? 0 );
		$total_customers = (int) ( $state['total_customers'] ?? 0 );

		try {
			if ( empty( $candidates ) ) {
				// No invoice at all means that the billing system could not be read: a failure. Invoices and no match is a result,
				// and is said as one: red words that are no error teach people to ignore red words.
				if ( (int) $inv_count <= 0 ) {
					$diag = __( 'No invoices were found. Check that the billing system is connected (Leads settings), then run the search again.', 'zorderz' );
					if ( $this->end_batch( $batch_id, 'failed', 0, $diag ) ) {
						$this->update_batch_progress( $batch_id, 'error', 0, $diag, 'error' );
					}
				} else {
					$scanned = max( (int) $processed, (int) $total_customers );
					$rej     = isset( $state['dropped'] ) && is_array( $state['dropped'] ) ? array_filter( array_map( 'intval', $state['dropped'] ) ) : array();
					$other   = $scanned - array_sum( $rej );   // never reached, or counted before this was kept
					if ( $other > 0 ) { $rej['pre_candidate'] = ( $rej['pre_candidate'] ?? 0 ) + $other; }
					$ledger  = ZL_Rejection_Ledger::make( $scanned, $rej, 0 );
					$filters = $this->zl_applied_filter_labels( $product_filter, $sp_code, $batch_options );
					$nm      = ZL_Rejection_Ledger::no_matches_result(
						$ledger,
						function_exists( 'zl_territory_names' ) ? zl_territory_names() : array(),
						array( 'filters' => $filters, 'territory_seen' => (array) ( $state['territories_seen'] ?? array() ) )
					);
					$msg = trim( (string) ( $state['copy_words'] ?? '' ) . ' ' . $nm['message'] ) . ' ' . __( 'Nothing went wrong: try widening one of the filters.', 'zorderz' );
					if ( $this->end_batch( $batch_id, 'no_matches', 0, $msg ) ) {
						$this->update_batch_progress( $batch_id, 'no_matches', 100, $msg, 'no_matches' );
					}
				}
				$this->release_batch_lock( $lock_key, $batch_id );
				$this->cleanup_batch_transients( $batch_id );
				wp_die();
			}

			$gen = new ZL_Lead_Generator();
			$gen->init_clients();

			// ── Score and choose ──
			$this->update_batch_progress( $batch_id, 'select', 50, __( 'Scoring the customers and choosing the best…', 'zorderz' ) );
			// How many each gate drops, so that an empty result can say where they went
			$candidates_in       = count( $candidates );
			$territory_dropped   = 0;
			$ai_dropped          = 0;
			$terr_seen           = array();

			if ( $sp_code !== '_ALL_' ) {
				$filtered_terr     = $gen->filter_by_territory( $candidates, $sp_code );
				$territory_dropped = max( 0, $candidates_in - count( $filtered_terr ) );
				foreach ( $candidates as $c_seen ) {
					$t_seen = strtoupper( trim( (string) ( $c_seen['territory'] ?? '' ) ) );
					if ( $t_seen !== '' ) { $terr_seen[ $t_seen ] = ( $terr_seen[ $t_seen ] ?? 0 ) + 1; }
				}
				// The territory never empties a search here: when nobody is in it, everybody stays, and it dropped nobody.
				if ( empty( $filtered_terr ) ) {
					$filtered          = $candidates;
					$territory_dropped = 0;
				} else {
					$filtered = $filtered_terr;
				}
			} else {
				$filtered = $candidates;
			}

			$scored = array();
			$middle = ZL_Choices::middle( array_column( $filtered, 'total_value' ) );
			foreach ( $filtered as $c ) {
				$c['_score'] = $gen->score_lead( $c, $middle );
				$scored[]    = $c;
			}
			usort( $scored, function( $a, $b ) { return $b['_score'] <=> $a['_score']; } );

			$settings      = $gen->get_settings();
			// A test keeps 3; a Privacy View account's full-size test keeps what a full search does, and is a test in all else.
			$full_size     = $is_test && ! empty( $batch_options['full_size'] ) && ZL_Lead_Groups::is_account_row( $row );
			$desired_limit = $is_test && ! $full_size ? 3 : $settings['leads_per_batch'];
			$limit         = ! empty( $product_filter )
				? min( $desired_limit * 5, count( $scored ) )
				: $desired_limit;
			$leads = array_slice( $scored, 0, $limit );

			$saved = 0;
			foreach ( $leads as $lead ) {
				// No lead history here: ZL_Lead_Groups::file() writes it for the leads that are picked, so the candidates
				// nobody picks are offered again by the next search.
				$gen->save_lead_to_db( $batch_id, $lead, $lead['_score'] );
				$saved++;
			}
			$wpdb->update( $wpdb->prefix . 'zl_batches',
				array( 'total_leads' => $saved ), array( 'id' => $batch_id ), array( '%d' ), array( '%d' ) );

			// ── The Ai checks each lead against the product filter ──
			if ( ! empty( $product_filter ) && $gen->has_ai() ) {
				@set_time_limit( 120 );
				$this->update_batch_progress( $batch_id, 'ai_validate', 60, __( 'The Ai checks each lead against the product filter…', 'zorderz' ) );
				try {
					$db_leads = $wpdb->get_results( $wpdb->prepare(
						"SELECT * FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d ORDER BY score DESC", $batch_id
					), ARRAY_A );
					if ( ! empty( $db_leads ) ) {
						$result       = $gen->ai_strict_validate( $db_leads, $product_filter );
						$rejected_ids = array_column( $result['rejected'], 'id' );
						$ai_dropped  += count( $rejected_ids );
						if ( ! empty( $rejected_ids ) ) {
							$ph = implode( ',', array_fill( 0, count( $rejected_ids ), '%d' ) );
							$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zl_leads WHERE id IN ({$ph})", ...$rejected_ids ) );
						}
						$remaining = $wpdb->get_results( $wpdb->prepare(
							"SELECT id FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d ORDER BY score DESC", $batch_id
						), ARRAY_A );
						if ( count( $remaining ) > $desired_limit ) {
							$excess = array_column( array_slice( $remaining, $desired_limit ), 'id' );
							if ( ! empty( $excess ) ) {
								$ph = implode( ',', array_fill( 0, count( $excess ), '%d' ) );
								$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}zl_leads WHERE id IN ({$ph})", ...$excess ) );
							}
						}
						$saved = (int) $wpdb->get_var( $wpdb->prepare(
							"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d", $batch_id
						) );
						$wpdb->update( $wpdb->prefix . 'zl_batches',
							array( 'total_leads' => $saved ), array( 'id' => $batch_id ), array( '%d' ), array( '%d' ) );
					}
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Leads: the leads could not be checked by the Ai: ' . $e->getMessage() );
				}
			}

			// ── The Ai says in a few words what each customer bought ──
			if ( $gen->has_ai() ) {
				@set_time_limit( 120 );
				$this->update_batch_progress( $batch_id, 'ai_refine', 70, __( 'The Ai shortens what each customer bought…', 'zorderz' ) );
				try {
					$db_leads = $wpdb->get_results( $wpdb->prepare(
						"SELECT * FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d", $batch_id
					), ARRAY_A );
					if ( ! empty( $db_leads ) ) {
						$result = $gen->ai_refine_descriptions( $db_leads );
						if ( is_array( $result ) ) {
							foreach ( $result as $refined ) {
								$wpdb->update( $wpdb->prefix . 'zl_leads', array(
									'purchase_summary' => (string) ( $refined['purchase_summary'] ?? '' ),
								), array( 'id' => $refined['id'] ), array( '%s' ), array( '%d' ) );
							}
						}
					}
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Leads: the descriptions could not be shortened by the Ai: ' . $e->getMessage() );
				}
			}

			// ── Who works these leads ──
			// A full search for a named salesperson becomes their lead group as soon as it is complete (below), and the group's
			// queue creates each lead in the CRM with where it came from. A test, and a search for everybody, wait for a person to
			// pick the leads and file them.
			$file_to    = 0;
			$file_words = '';
			if ( ! $is_test && '' !== $sp_code && '_ALL_' !== $sp_code ) {
				$file_to = ZL_Lead_Groups::person_for_code( (string) $sp_code );
				if ( $file_to > 0 ) {
					$this->update_batch_progress( $batch_id, 'filing', 85, __( 'These leads go to their salesperson as a lead group.', 'zorderz' ) );
				} else {
					/* translators: %s: a salesperson's code */
					$file_words = ' ' . sprintf( __( 'Not filed: nobody who uses the app has the salesperson code %s, so a lead admin must file it.', 'zorderz' ), $sp_code );
					$this->update_batch_progress( $batch_id, 'filing', 85, trim( $file_words ) );
				}
			} else {
				$this->update_batch_progress( $batch_id, 'filing', 85, __( 'Not filed yet: pick the leads to work, then file them.', 'zorderz' ) );
			}

			// ── The Ai's summary of the search ──
			if ( $gen->has_ai() ) {
				@set_time_limit( 120 );
				$this->update_batch_progress( $batch_id, 'ai_summary', 90, __( 'The Ai writes a summary…', 'zorderz' ) );
				try {
					$db_leads = $wpdb->get_results( $wpdb->prepare(
						"SELECT id FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d LIMIT 1", $batch_id
					), ARRAY_A );
					if ( ! empty( $db_leads ) ) {
						$summary = $gen->ai_batch_summary( $batch_id );
						if ( ! empty( $summary ) ) {
							$wpdb->update( $wpdb->prefix . 'zl_batches',
								array( 'ai_summary' => $summary ), array( 'id' => $batch_id ), array( '%s' ), array( '%d' ) );
						}
					}
				} catch ( \Throwable $e ) {
					error_log( 'Zorderz Leads: the Ai wrote no summary: ' . $e->getMessage() );
				}
			}

			// ── The search is complete ──
			$final_leads = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d", $batch_id
			) );

			// The ledger adds up: candidates_in = matched + territory + ai_validation + over_limit (the rest: beyond the number
			// of leads a search keeps).
			$rej = array();
			if ( $territory_dropped > 0 )   { $rej['territory']     = $territory_dropped; }
			if ( $ai_dropped > 0 )          { $rej['ai_validation'] = $ai_dropped; }
			$accounted  = $final_leads + array_sum( $rej );
			$over_limit = max( 0, ( isset( $candidates_in ) ? (int) $candidates_in : 0 ) - $accounted );
			if ( $over_limit > 0 ) { $rej['over_limit'] = $over_limit; }
			$ledger = ZL_Rejection_Ledger::make( isset( $candidates_in ) ? (int) $candidates_in : 0, $rej, $final_leads );

			if ( $final_leads === 0 && isset( $candidates_in ) && $candidates_in > 0 ) {
				// A result, not a failure: it names the gate that emptied the search.
				$filters = $this->zl_applied_filter_labels( $product_filter, $sp_code, $batch_options );
				$nm = ZL_Rejection_Ledger::no_matches_result(
					$ledger,
					function_exists( 'zl_territory_names' ) ? zl_territory_names() : array(),
					array( 'territory_seen' => $terr_seen, 'filters' => $filters )
				);
				if ( ! $this->end_batch( $batch_id, 'no_matches', 0, $nm['message'] ) ) {
					$this->leave_ended_batch( $batch_id );
				}

				$bt = $wpdb->get_var( $wpdb->prepare(
					"SELECT batch_tag FROM {$wpdb->prefix}zl_batches WHERE id = %d", $batch_id ) );
				self::audit( "Search without a match: {$bt}, {$nm['scanned']} customers looked at", (int) $row['created_by'], array( 'batch_id' => (int) $batch_id, 'left_out' => $nm['rejections'] ) );

				$this->release_batch_lock( $lock_key, $batch_id );
				$this->update_batch_progress( $batch_id, 'no_matches', 100, $nm['message'], 'no_matches' );
			} else {
				if ( ! $this->end_batch( $batch_id, 'complete', $final_leads ) ) {
					$this->leave_ended_batch( $batch_id );
				}

				$bt = $wpdb->get_var( $wpdb->prepare(
					"SELECT batch_tag FROM {$wpdb->prefix}zl_batches WHERE id = %d", $batch_id ) );
				self::audit( "Search complete: {$bt}, {$final_leads} leads", (int) $row['created_by'], array( 'batch_id' => (int) $batch_id ) );

				// The named salesperson's search, now complete, is filed to them with every lead it kept.
				if ( $file_to > 0 && $final_leads > 0 ) {
					$all_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
						"SELECT id FROM {$wpdb->prefix}zl_leads WHERE batch_id = %d ORDER BY id ASC LIMIT %d", $batch_id, ZL_Lead_Groups::PICK_MAX ) ) );
					$filed   = ZL_Lead_Groups::file( $batch_id, $all_ids, '', $file_to, (int) $row['created_by'] > 0 ? (int) $row['created_by'] : $file_to );
					$file_words = ' ' . ( isset( $filed['error'] )
						/* translators: %s: why it was not filed, a full sentence */
						? sprintf( __( 'Not filed: %s A lead admin can file it.', 'zorderz' ), $filed['error'] )
						/* translators: 1: a person, 2: the lead group's name */
						: sprintf( __( 'Filed to %1$s as "%2$s".', 'zorderz' ), $filed['owner_name'], $filed['premise'] ) );
				}

				$this->release_batch_lock( $lock_key, $batch_id );
				$this->update_batch_progress( $batch_id, 'complete', 100,
					/* translators: %d: a number of leads */
					sprintf( _n( 'Complete: %d lead found.', 'Complete: %d leads found.', $final_leads, 'zorderz' ), $final_leads ) . $file_words, 'complete' );
			}

		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: search #' . $batch_id . ' stopped at its end: ' . $e->getMessage() );
			$why = self::stopped_words( $e->getMessage() );
			if ( $this->end_batch( $batch_id, 'failed', 0, $why ) ) {
				$this->update_batch_progress( $batch_id, 'error', 0, $why, 'error' );
			}
			$this->release_batch_lock( $lock_key, $batch_id );
		}

		$this->cleanup_batch_transients( $batch_id );
		wp_die();
	}

	/**
	 * This search was closed out before its last step ended. It stays closed: nothing is filed, its working data goes, and the
	 * request ends here. The person's lock is left alone, since it may be a newer search's.
	 */
	private function leave_ended_batch( int $batch_id ): void {
		$this->cleanup_batch_transients( $batch_id );
		wp_die();
	}

	/**
	 * May the signed-in person follow this search? Its progress lines can name customers, so only those who may see it. A batch
	 * that is not there has nothing to show.
	 */
	private function progress_gate( int $batch_id ): void {
		$me = (int) get_current_user_id();
		if ( class_exists( 'ZL_Lead_Assignment' ) && ZL_Lead_Assignment::is_kiosk( $me ) ) {
			wp_send_json_error( __( 'Not available on the shared device.', 'zorderz' ) );
		}
		$b = ZL_Lead_Groups::batch( $batch_id );
		if ( $b && '' === ZL_Lead_Groups::batch_view( $b, $me ) ) {
			wp_send_json_error( __( 'That search is not one you can follow.', 'zorderz' ) );
		}
	}

	/** What a search kept between its requests goes. */
	private function cleanup_batch_transients( $batch_id ) {
		delete_transient( "zl_batch_{$batch_id}_candidates" );
		delete_transient( "zl_batch_{$batch_id}_options" );
		delete_transient( "zl_batch_{$batch_id}_expanded_filter" );
		delete_transient( "zl_batch_{$batch_id}_enrich_state" );
		delete_transient( "zl_batch_{$batch_id}_relay_token" );
		for ( $dci = 0; $dci < 50; $dci++ ) {
			if ( get_transient( "zl_batch_{$batch_id}_cchunk_{$dci}" ) === false ) { break; }
			delete_transient( "zl_batch_{$batch_id}_cchunk_{$dci}" );
		}
	}

	/** Where a search stands, for the page that watches it. A search that went silent is closed out here. */
	public function ajax_poll_batch_progress() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$batch_id = self::strict_post_id( 'batch_id' );
		if ( ! $batch_id ) {
			wp_send_json_error( 'Missing batch_id' );
		}
		$this->progress_gate( $batch_id );

		$progress = get_transient( "zl_batch_progress_{$batch_id}" );

		// `stalled`: nothing was heard for a while, and the widget says so while it goes on watching
		$stall_info = array( 'stalled' => false, 'stall_threshold_s' => 120 );
		if ( class_exists( 'ZL_Progress' ) ) {
			$tp = ZL_Progress::get( $batch_id );
			if ( is_array( $tp ) ) {
				$stall_info = array(
					'stalled'           => (bool) ( $tp['stalled'] ?? false ),
					'stall_threshold_s' => (int) ( $tp['stall_threshold_s'] ?? 120 ),
					'elapsed_s'         => (int) ( $tp['elapsed_s'] ?? 0 ),
					'last_heartbeat_s'  => time() - (int) ( $tp['updated_at'] ?? time() ),
				);
			}
		}

		if ( ! $progress ) {
			global $wpdb;
			$batch = $wpdb->get_row( $wpdb->prepare(
				"SELECT status, total_leads, error_message FROM {$wpdb->prefix}zl_batches WHERE id = %d", $batch_id
			), ARRAY_A );

			if ( $batch && $batch['status'] === 'complete' ) {
				wp_send_json_success( array_merge( array(
					'batch_id' => $batch_id, 'step' => 'complete', 'pct' => 100,
					'message' => sprintf( _n( 'Complete: %d lead found.', 'Complete: %d leads found.', (int) $batch['total_leads'], 'zorderz' ), (int) $batch['total_leads'] ), 'status' => 'complete',
				), $stall_info ) );
			} elseif ( $batch && $batch['status'] === 'no_matches' ) {
				$nm_msg = trim( (string) ( $batch['error_message'] ?? '' ) );
				if ( $nm_msg === '' ) { $nm_msg = __( 'No matches: no customer met all of the filters.', 'zorderz' ); }
				wp_send_json_success( array_merge( array(
					'batch_id' => $batch_id, 'step' => 'no_matches', 'pct' => 100,
					'message' => $nm_msg, 'status' => 'no_matches',
				), $stall_info ) );
			} elseif ( $batch && $batch['status'] === 'failed' ) {
				wp_send_json_success( array_merge( array(
					'batch_id' => $batch_id, 'step' => 'error', 'pct' => 0,
					'message' => trim( (string) ( $batch['error_message'] ?? '' ) ) ?: __( 'The search failed. Run it again.', 'zorderz' ), 'status' => 'error',
				), $stall_info ) );
			} elseif ( $batch && in_array( $batch['status'], array( 'generating', 'running' ), true ) ) {
				// Its progress line has expired and the row says it still runs: heard of for half an hour or not, one that was not is
				// dead, and is closed out here. All three times are UTC; a second poll changes nothing.
				$reaped = $wpdb->query( $wpdb->prepare(
					"UPDATE {$wpdb->prefix}zl_batches
					 SET status = 'failed',
					     error_message = %s,
					     updated_at = %s
					 WHERE id = %d
					   AND status IN ('generating', 'running')
					   AND COALESCE(updated_at, created_at) <= %s",
					__( 'Nothing was heard from this search for half an hour, so it has been closed out. Run it again.', 'zorderz' ),
					current_time( 'mysql', true ),
					$batch_id,
					gmdate( 'Y-m-d H:i:s', time() - 31 * MINUTE_IN_SECONDS )
				) );

				if ( $reaped ) {
					if ( class_exists( 'ZL_Progress' ) ) {
						ZL_Progress::fail( $batch_id, __( 'Nothing was heard from this search for half an hour, so it has been closed out. Run it again.', 'zorderz' ) );
					}
					wp_send_json_success( array_merge( array(
						'batch_id' => $batch_id, 'step' => 'error', 'pct' => 0,
						'message' => __( 'Nothing was heard from this search for half an hour, so it has been closed out. Run it again.', 'zorderz' ), 'status' => 'error',
					), $stall_info ) );
				}

				wp_send_json_success( array_merge( array(
					'batch_id' => $batch_id, 'step' => 'running', 'pct' => 0,
					'message' => __( 'The search is running. Waiting for its next step…', 'zorderz' ), 'status' => 'running',
				), $stall_info ) );
			} else {
				wp_send_json_success( array_merge( array(
					'batch_id' => $batch_id, 'step' => 'unknown', 'pct' => 0,
					'message' => __( 'Nothing is known about this search.', 'zorderz' ), 'status' => 'unknown',
				), $stall_info ) );
			}
			return;
		}

		// A search that has gone silent is dead. Every request of one writes the progress line or ZL_Progress's heartbeat as it
		// goes, and each ends within minutes, so when neither has moved for this long nothing is running it. It is closed out
		// here, or every opening of the app would watch it again and hold the person's search buttons.
		$stall_info['dead_after_s'] = (int) apply_filters( 'zl_batch_silent_dead_after_seconds', 600 );
		if ( 'running' === (string) ( $progress['status'] ?? '' ) && $stall_info['dead_after_s'] > 0 ) {
			$ages = array();
			if ( isset( $progress['updated'] ) && is_numeric( $progress['updated'] ) ) {
				$ages[] = time() - (int) $progress['updated'];
			}
			if ( isset( $stall_info['last_heartbeat_s'] ) ) {
				$ages[] = (int) $stall_info['last_heartbeat_s'];
			}
			$silent = $ages ? max( 0, min( $ages ) ) : 0;
			$end    = $silent > $stall_info['dead_after_s'] ? $this->close_out_silent_batch( $batch_id, $silent ) : null;
			if ( $end ) {
				wp_send_json_success( array_merge( $stall_info, array( 'batch_id' => $batch_id, 'stalled' => false ), $end ) );
			}
		}

		wp_send_json_success( array_merge( (array) $progress, $stall_info ) );
	}

	/** What a person is told when their silent search is closed out. */
	public static function silent_close_message( int $silent ): string {
		$min = max( 1, (int) round( $silent / 60 ) );
		return sprintf(
			/* translators: %d: how many minutes nothing was heard */
			_n(
				'This search stopped before it finished: nothing was heard from it for %d minute, so it has been closed out. Run it again when you are ready.',
				'This search stopped before it finished: nothing was heard from it for %d minutes, so it has been closed out. Run it again when you are ready.',
				$min, 'zorderz'
			),
			$min
		);
	}

	/**
	 * Close out a search nothing is running any more: 'failed', in one UPDATE that touches only a running one, so two screens
	 * watching it, or a search that finished a moment ago, are never closed twice or wrongly. Its progress line says so, its
	 * working data goes (it can be megabytes), and whoever ran it may start another. When the row had ended already (its last
	 * line was lost), its end is answered instead, so the screen stops watching a stale line.
	 *
	 * @param int $silent seconds since anything was heard from it
	 * @return array|null the fields of the answer (step, pct, status, closed_out, message); null to go on watching
	 */
	private function close_out_silent_batch( int $batch_id, int $silent ): ?array {
		$words = self::silent_close_message( $silent );
		if ( $this->end_batch( $batch_id, 'failed', 0, $words ) ) {
			error_log( sprintf( 'Zorderz Leads: search #%d closed out: nothing heard from it for %d s.', $batch_id, $silent ) );
			$this->update_batch_progress( $batch_id, 'error', 0, $words, 'error' );
			$p = get_transient( "zl_batch_progress_{$batch_id}" );
			if ( is_array( $p ) ) {
				$p['closed_out'] = true;   // a second screen watching it is told the same way
				set_transient( "zl_batch_progress_{$batch_id}", $p, 3600 );
			}
			$this->cleanup_batch_transients( $batch_id );
			$b = ZL_Lead_Groups::batch( $batch_id );
			if ( $b && (int) $b['created_by'] > 0 ) {
				$this->release_batch_lock( 'zl_batch_lock_' . (int) $b['created_by'], $batch_id );
			}
			return array( 'step' => 'error', 'pct' => 0, 'status' => 'error', 'closed_out' => true, 'message' => $words );
		}
		$b    = ZL_Lead_Groups::batch( $batch_id );
		$ends = array(
			'complete'   => array( 'complete', 100, __( 'This search has finished. Tap Refresh to see it.', 'zorderz' ) ),
			'no_matches' => array( 'no_matches', 100, trim( (string) ( $b['error_message'] ?? '' ) ) ?: __( 'This search finished and matched no customers. Nothing went wrong: try a wider filter.', 'zorderz' ) ),
			'failed'     => array( 'error', 0, __( 'This search stopped before it finished and has been closed out. Run it again when you are ready.', 'zorderz' ) ),
		);
		$end = $ends[ (string) ( $b['status'] ?? '' ) ] ?? null;
		return $end ? array( 'step' => $end[0], 'pct' => $end[1], 'status' => $end[0], 'closed_out' => 'error' === $end[0], 'message' => $end[2] ) : null;
	}

	// ── Large transients, compressed ──────────────────────────────────
	/**
	 * Keep a large value in a transient: "zl_gz:" and its JSON, compressed. As it is, a long list of invoices can be larger than
	 * the database takes in one write, which set_transient() does not report.
	 *
	 * @param string $key
	 * @param mixed  $data
	 * @param int    $ttl  seconds
	 * @return bool what set_transient() says
	 */

	private function set_compressed_transient( $key, $data, $ttl = 3600 ) {
		$json = wp_json_encode( $data );
		if ( function_exists( 'gzcompress' ) ) {
			$value = 'zl_gz:' . base64_encode( gzcompress( $json, 9 ) );
		} else {
			// no compression on this server: as it is
			$value = $data;
		}
		$result = set_transient( $key, $value, $ttl );

		// Read back: a write the database refused leaves no other trace.
		$verify = get_transient( $key );
		if ( $verify === false || ( is_string( $value ) && $verify !== $value ) ) {
			$raw_bytes = is_string( $json ) ? strlen( $json ) : 0;
			$stored_bytes = is_string( $value ) ? strlen( $value ) : 0;
			error_log( "Zorderz Leads: {$key} may not have been kept ({$raw_bytes} bytes, {$stored_bytes} compressed)" );
		}

		return $result;
	}

	/**
	 * Read what set_compressed_transient() kept.
	 *
	 * @param string $key
	 * @return array|false false when it is not there or cannot be read
	 */
	private function get_compressed_transient( $key ) {
		$raw = get_transient( $key );
		if ( $raw === false ) {
			return false;
		}

		if ( is_string( $raw ) && strpos( $raw, 'zl_gz:' ) === 0 ) {
			$decoded = base64_decode( substr( $raw, strlen( 'zl_gz:' ) ) );
			if ( $decoded === false ) {
				error_log( "Zorderz Leads: {$key} could not be decoded" );
				return false;
			}
			$json = gzuncompress( $decoded );
			if ( $json === false ) {
				error_log( "Zorderz Leads: {$key} could not be unpacked" );
				return false;
			}
			$result = json_decode( $json, true );
			if ( $result === null && json_last_error() !== JSON_ERROR_NONE ) {
				error_log( "Zorderz Leads: {$key} could not be read: " . json_last_error_msg() );
				return false;
			}
			return $result;
		}

		// kept as it is (no compression on this server)
		if ( is_array( $raw ) ) {
			return $raw;
		}

		return false;
	}

}

new ZL_Dashboard();