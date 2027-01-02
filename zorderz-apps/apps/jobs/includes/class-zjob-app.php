<?php
/**
 * Zorderz Jobs — dashboard app/widget (implements the theme's Widget_App_Interface).
 *
 * bridge_type 'inline_widget': the theme wraps this in the unified dashboard shell,
 * so render_dashboard_widget() returns ONLY the body content. Styling + behaviour
 * live in external assets/css/widget.css + assets/js/widget.js, built on the theme's
 * design tokens. Returns null (hides the widget) for the kiosk — never on a shared
 * device. The AJAX list endpoint scopes what rows a caller actually gets.
 *
 * This class implements the theme's interface, so it is only ever required from
 * inside after_setup_theme (see app.php), by which point \Zorderz\Widget_App_Interface
 * is defined.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_App implements \Zorderz\Widget_App_Interface {

	const APP_ID = 'jobs';

	public function get_config(): array {
		return array(
			'id'          => self::APP_ID,
			'nm'          => 'Jobs',
			'icon'        => 'clipboard-list',
			'cat'         => 'Field',
			'cc'          => '#009E73',
			'desc'        => 'Your jobs to do, and work assigned to specialists. Split a job component off to a teammate as a separate tracked job.',
			// Everyone with a real seat; NOT the shared kiosk.
			'roles'       => (array) apply_filters( 'zdz_job_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' ) ),
			'bridge_type' => 'inline_widget',
			'admin_url'   => '',
		);
	}

	/** Full-screen mobile view — the theme uses this for the springboard tile tap. */
	public function render_mobile_view( int $user_id ): void {
		echo '<div class="zjob-fullscreen" data-app-id="jobs">' . $this->body_html( $user_id ) . '</div>';
	}

	/**
	 * Inline dashboard widget body. Returns null (hides) for the kiosk. Everyone else
	 * sees the widget; the AJAX list endpoint scopes the rows.
	 */
	public function render_dashboard_widget( int $user_id ): ?string {
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return null; // never on the shared device
		}
		return $this->body_html( $user_id );
	}

	/** The widget BODY (no card frame — the theme provides it). */
	private function body_html( int $user_id ): string {
		// An account in Privacy View has My next alone, whatever its role: no list of jobs, no form, no tools, and nothing about
		// crews is worked out for it.
		$next_only   = class_exists( 'ZJOB_Privacy_View' ) && ZJOB_Privacy_View::on();
		$can_handoff = ! $next_only && ZJOB_Jobs::user_can_hand_off( $user_id );
		$is_admin    = ! $next_only && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $user_id );
		$is_lead     = ! $next_only && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_crew_lead( $user_id );

		// Jobs are made from an estimate ("Send as jobs"). A business that also starts work without one
		// turns the "New job" form on in the settings.
		$solo      = ZJOB_Jobs::solo();
		$show_form = $can_handoff && ! $solo && ZJOB_Rules::manual_form();   // one person books a visit instead (ZJOB_Book)

		wp_enqueue_style(
			'zjob-widget',
			ZJOB_URL . 'assets/css/widget.css',
			array(),
			zjob_asset_ver( 'assets/css/widget.css' )
		);
		wp_enqueue_script(
			'zjob-my-next',
			ZJOB_URL . 'assets/js/my-next.js',
			array(),
			zjob_asset_ver( 'assets/js/my-next.js' ),
			true
		);
		ZJOB_Media::assets();
		wp_enqueue_script(
			'zjob-widget',
			ZJOB_URL . 'assets/js/widget.js',
			array( 'zjob-my-next', 'zjob-photos' ),
			zjob_asset_ver( 'assets/js/widget.js' ),
			true
		);
		wp_localize_script( 'zjob-widget', 'zjobWidget', array(
			'ajaxurl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( ZJOB_NONCE ),
			'version'      => ZJOB_VERSION,
			'tz'           => ZJOB_Scheduler::default_tz(),
			'canHandoff'   => (bool) $can_handoff,
			'isLead'       => (bool) $is_lead,
			'isAdmin'      => (bool) $is_admin,
			'solo'         => ZJOB_Jobs::solo(),   // one person runs everything: nothing that is only for a team
			'minPhotos'    => (int) ZJOB_Jobs::min_finish_photos(),
			'accuracyMax'  => (int) ZJOB_Jobs::gps_accuracy_max_m(),
			'closeMaxDays' => (int) ZJOB_Jobs::close_max_days(),
			'closeSoonDays' => (int) ZJOB_Jobs::close_soon_days(),
			'components'   => function_exists( 'zjob_components' ) ? zjob_components() : array( 'other' => 'Other' ),
			'words'        => array(
				'comingUp' => __( 'Coming up', 'zorderz' ),
				/* translators: %s: a day */
				'dueBy'    => __( 'by %s', 'zorderz' ),
				/* translators: %s: a day */
				'since'    => __( 'since %s', 'zorderz' ),
				'codeKept' => __( 'A code for this job is kept sealed.', 'zorderz' ),
				/* translators: %s: a Project's code and its customer */
				'showing'  => __( 'Showing the jobs of %s', 'zorderz' ),
				'aProject' => __( 'one project', 'zorderz' ),
				'noneHere' => __( 'No jobs of this project that you can open.', 'zorderz' ),
				'cancelled' => __( 'Cancelled', 'zorderz' ),
				'noPhoto'     => __( 'Finished without a photo', 'zorderz' ),
				'bill'        => __( 'Make the invoice', 'zorderz' ),
				'toBill'      => __( 'Finished, no invoice yet', 'zorderz' ),
				'cancelJob'   => __( 'Cancel the job', 'zorderz' ),
				'cancelVisit' => __( 'Cancel the visit', 'zorderz' ),
				'changeTime'  => __( 'Change', 'zorderz' ),
				'noDay'       => __( 'No day yet', 'zorderz' ),
				'pickDay'     => __( 'Pick a day', 'zorderz' ),
				'pause'       => __( 'Stop for today', 'zorderz' ),
				'pauseAsk'    => __( 'Not done yet? Stop for today', 'zorderz' ),
				'cancelSure'  => __( 'Press again to cancel the job', 'zorderz' ),
				'cancelSureIt' => __( 'Press again to cancel it', 'zorderz' ),
				// one person's own words
				'none_present' => __( 'Nothing to do right now. Book a visit, or make a job from an estimate.', 'zorderz' ),
				'none_future'  => __( 'Nothing booked for later.', 'zorderz' ),
				'none_past'    => __( 'Your finished jobs collect here.', 'zorderz' ),
				'visit'        => __( 'Visit', 'zorderz' ),
				'next'         => __( 'What comes next?', 'zorderz' ),
				// a time somebody else set
				'askTitle'    => __( 'Ask for another time', 'zorderz' ),
				'askTime'     => __( 'The time you would like', 'zorderz' ),
				'askWhy'      => __( 'Why (optional)', 'zorderz' ),
				'ask'         => __( 'Ask', 'zorderz' ),
				'cancel'      => __( 'Cancel', 'zorderz' ),
				'somebody'    => __( 'Somebody', 'zorderz' ),
				/* translators: 1: a person's name, 2: day and times */
				'asks'        => __( '%1$s asks for %2$s', 'zorderz' ),
				/* translators: %s: a person's name */
				'asksOff'     => __( '%s asks to have this taken off the calendar', 'zorderz' ),
				/* translators: %s: day and times */
				'youAsk'      => __( 'You asked for %s', 'zorderz' ),
				'youAskOff'   => __( 'You asked to have this taken off the calendar', 'zorderz' ),
				/* translators: %s: day and times */
				'askStays'    => __( 'Until somebody says yes, it stays at %s.', 'zorderz' ),
				/* translators: %s: day and times */
				'askInstead'  => __( 'Instead of %s', 'zorderz' ),
				'yes'         => __( 'Yes', 'zorderz' ),
				'no'          => __( 'No', 'zorderz' ),
				'askNoWhy'    => __( 'Why not (optional)', 'zorderz' ),
				'back'        => __( 'Back', 'zorderz' ),
				'sayNo'       => __( 'Say no', 'zorderz' ),
				'askBack'     => __( 'Take it back', 'zorderz' ),
				'askSent'     => __( 'Sent. Until somebody says yes, the time stays as it is.', 'zorderz' ),
				'askYesDone'  => __( 'Done. Whoever asked is told.', 'zorderz' ),
				'askNoDone'   => __( 'The time stays as it is. Whoever asked is told.', 'zorderz' ),
				'askBackDone' => __( 'Taken back. The time stays as it is.', 'zorderz' ),
				'askFailed'   => __( 'That was not sent. Try again.', 'zorderz' ),
				'photoIfYouCan' => ZJOB_Jobs::solo() ? __( 'Add a photo if you like. You can finish without one.', 'zorderz' ) : __( 'Add a photo if one may be taken here. Without one, the job is marked as finished without a photo.', 'zorderz' ),
			),
		) );

		$components = function_exists( 'zjob_components' ) ? zjob_components() : array( 'other' => __( 'Other', 'zorderz' ) );

		ob_start();
		?>
		<div class="zjob-w" id="zjob-widget"
			data-can-handoff="<?php echo $can_handoff ? '1' : '0'; ?>"
			data-is-lead="<?php echo $is_lead ? '1' : '0'; ?>">

			<?php if ( $show_form ) : ?>
			<div class="zjob-w-tabs" role="tablist">
				<button class="zjob-w-tab is-active" data-tab="list" role="tab"><?php echo $is_lead ? esc_html__( 'My crew\'s jobs', 'zorderz' ) : esc_html__( 'My jobs', 'zorderz' ); ?></button>
				<button class="zjob-w-tab" data-tab="new" role="tab"><?php esc_html_e( 'New job', 'zorderz' ); ?></button>
			</div>
			<?php endif; ?>

			<!-- LIST PANEL -->
			<div class="zjob-w-panel is-active" data-panel="list">
				<div class="zjob-w-filters" role="group" aria-label="<?php esc_attr_e( 'Past, present and future jobs', 'zorderz' ); ?>">
					<?php if ( $solo && ! $next_only ) : // one person: what is to be done, and the button that adds to it ?>
					<button class="zjob-chip is-active" data-bucket="present"><?php esc_html_e( 'To do', 'zorderz' ); ?></button>
					<button class="zjob-chip" data-bucket="future"><?php esc_html_e( 'Later', 'zorderz' ); ?></button>
					<button class="zjob-chip" data-bucket="past"><?php esc_html_e( 'Done', 'zorderz' ); ?></button>
					<?php if ( class_exists( 'ZJOB_Book' ) && ZJOB_Book::on( (int) $user_id ) ) : ?>
					<button type="button" class="zjob-add" data-act="book"><?php esc_html_e( '+ Book', 'zorderz' ); ?></button>
					<?php endif; ?>
					<?php else : ?>
					<button class="zjob-chip is-active" data-bucket="next"><?php esc_html_e( 'My next', 'zorderz' ); ?></button>
					<?php endif; ?>
					<?php if ( ! $next_only && ! $solo ) : ?>
					<button class="zjob-chip" data-bucket="present"><?php esc_html_e( 'Present', 'zorderz' ); ?></button>
					<button class="zjob-chip" data-bucket="future"><?php esc_html_e( 'Future', 'zorderz' ); ?></button>
					<button class="zjob-chip" data-bucket="past"><?php esc_html_e( 'Past', 'zorderz' ); ?></button>
					<?php endif; ?>
				</div>
				<?php if ( ! $next_only ) : ?>
				<div class="zjob-focus" id="zjob-focus" hidden>
					<span class="zjob-focus-txt"></span>
					<button type="button" class="zjob-mini" data-act="all-jobs"><span><?php esc_html_e( 'Show all jobs', 'zorderz' ); ?></span></button>
				</div>
				<p class="zjob-scope" id="zjob-scope" hidden></p>
				<?php endif; ?>
				<div class="zjob-w-list" id="zjob-list" aria-live="polite">
					<div class="zjob-empty zjob-loading"><?php esc_html_e( 'Loading', 'zorderz' ); ?>&hellip;</div>
				</div>
				<?php if ( $is_admin && ! ZJOB_Jobs::solo() ) : ?>
				<div class="zjob-admin-tools">
					<button type="button" class="zjob-mini zjob-mini-ghost" data-act="clear-tests"><span><?php esc_html_e( 'Clear test jobs', 'zorderz' ); ?></span></button>
				</div>
				<?php endif; ?>
			</div>

			<?php if ( $show_form ) : ?>
			<!-- NEW JOB PANEL -->
			<div class="zjob-w-panel" data-panel="new">
				<p class="zjob-note"><?php esc_html_e( 'Split a sub-job to a specialist. Tracked here and in the CRM', 'zorderz' ); ?>, <strong><?php esc_html_e( 'not', 'zorderz' ); ?></strong> <?php esc_html_e( 'on the customer\'s billing document.', 'zorderz' ); ?></p>
				<div class="zjob-field-row">
					<div class="zjob-field">
						<label for="zjob-component"><?php esc_html_e( 'Component', 'zorderz' ); ?></label>
						<select id="zjob-component">
							<?php foreach ( $components as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<div class="zjob-field">
						<label for="zjob-assignee"><?php esc_html_e( 'Assign to', 'zorderz' ); ?></label>
						<select id="zjob-assignee"><option value=""><?php esc_html_e( 'Loading', 'zorderz' ); ?>&hellip;</option></select>
					</div>
				</div>
				<div class="zjob-field-row">
					<div class="zjob-field">
						<label for="zjob-customer"><?php esc_html_e( 'Customer', 'zorderz' ); ?></label>
						<input id="zjob-customer" type="text" placeholder="<?php esc_attr_e( 'Customer name', 'zorderz' ); ?>" autocapitalize="words" />
					</div>
					<div class="zjob-field">
						<label for="zjob-business"><?php esc_html_e( 'Business', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(optional)', 'zorderz' ); ?></span></label>
						<input id="zjob-business" type="text" placeholder="<?php esc_attr_e( 'Business name', 'zorderz' ); ?>" autocapitalize="words" />
					</div>
				</div>
				<div class="zjob-field">
					<label for="zjob-address"><?php esc_html_e( 'Site address', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(taps to open maps)', 'zorderz' ); ?></span></label>
					<input id="zjob-address" type="text" placeholder="<?php esc_attr_e( 'e.g. 12 Oak St, Springfield', 'zorderz' ); ?>" autocapitalize="words" />
				</div>
				<div class="zjob-field">
					<label for="zjob-phone"><?php esc_html_e( 'Phone', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(taps to call)', 'zorderz' ); ?></span></label>
					<input id="zjob-phone" type="tel" placeholder="<?php esc_attr_e( 'e.g. (555) 555-0123', 'zorderz' ); ?>" inputmode="tel" />
				</div>
				<div class="zjob-field-row">
					<div class="zjob-field">
						<label for="zjob-brand"><?php esc_html_e( 'Brand / model', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(optional)', 'zorderz' ); ?></span></label>
						<input id="zjob-brand" type="text" placeholder="<?php esc_attr_e( 'optional', 'zorderz' ); ?>" />
					</div>
					<div class="zjob-field zjob-field-qty">
						<label for="zjob-qty"><?php esc_html_e( 'Qty', 'zorderz' ); ?></label>
						<input id="zjob-qty" type="number" min="0" step="any" value="1" inputmode="decimal" />
					</div>
				</div>
				<div class="zjob-field-row">
					<div class="zjob-field">
						<label for="zjob-source"><?php esc_html_e( 'Source ref', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(optional)', 'zorderz' ); ?></span></label>
						<input id="zjob-source" type="text" placeholder="<?php esc_attr_e( 'e.g. estimate #1234', 'zorderz' ); ?>" />
					</div>
					<div class="zjob-field">
						<label for="zjob-parent"><?php esc_html_e( 'CRM lead #', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(optional)', 'zorderz' ); ?></span></label>
						<input id="zjob-parent" type="number" min="0" placeholder="<?php esc_attr_e( 'e.g. 1001', 'zorderz' ); ?>" inputmode="numeric" />
					</div>
				</div>
				<div class="zjob-field">
					<label for="zjob-access"><?php esc_html_e( 'Site / access notes', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(gate code, dog, parking)', 'zorderz' ); ?></span></label>
					<textarea id="zjob-access" rows="2" placeholder="<?php esc_attr_e( 'Anything the specialist needs to get on site.', 'zorderz' ); ?>"></textarea>
				</div>
				<div class="zjob-field">
					<label for="zjob-notes"><?php esc_html_e( 'Job notes', 'zorderz' ); ?> <span class="zjob-opt"><?php esc_html_e( '(internal only)', 'zorderz' ); ?></span></label>
					<textarea id="zjob-notes" rows="2" placeholder="<?php esc_attr_e( 'Sizes, details, anything the specialist needs.', 'zorderz' ); ?>"></textarea>
				</div>
				<div class="zjob-actions">
					<button class="zjob-btn zjob-btn-primary" id="zjob-create">
						<i data-lucide="split"></i><span><?php esc_html_e( 'Assign job', 'zorderz' ); ?></span>
					</button>
					<span class="zjob-inline-status" id="zjob-create-status" aria-live="polite"></span>
				</div>
			</div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
