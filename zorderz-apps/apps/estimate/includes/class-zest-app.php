<?php
/**
 * Zorderz Estimates — dashboard app/widget (implements the theme's Widget_App_Interface).
 *
 * bridge_type 'inline_widget': the theme wraps this in the dashboard shell, so
 * render_dashboard_widget() returns ONLY the body. Styling + behaviour live in
 * assets/css/widget.css + assets/js/widget.js. Returns null (hides) for the shared kiosk.
 * An account in Privacy View gets the look-only widget (ZEST_Privacy_View::render_widget()),
 * and only once an administrator opened Estimates to it.
 * The app id is 'estimate-creator' to match the theme's role grants + plugin-api label map.
 *
 * Only required from inside after_setup_theme (see app.php), by which point
 * \Zorderz\Widget_App_Interface is defined.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_App implements \Zorderz\Widget_App_Interface {

	/** An example for somebody whose name stands above the box already: only the work and what it costs. */
	public static function like_for(): string {
		/* translators: 1 and 2: amounts of money. The example is read as it stands here: keep its comma. */
		return sprintf( __( 'Like this: new latch %1$s, adjust the gate %2$s', 'zorderz' ), ZDZ_Business_Profile::money( 45, 0 ), ZDZ_Business_Profile::money( 80, 0 ) );
	}

	public function get_config(): array {
		return array(
			'id'          => ZEST_APP_ID,
			'nm'          => __( 'Estimates', 'zorderz' ),
			'icon'        => 'file-text',
			'cat'         => 'Sales',
			'cc'          => '#E69F00',
			'desc'        => __( 'Dictate, photograph or type an estimate, and the app parses, prices and drafts it.', 'zorderz' ),
			'roles'       => (array) apply_filters( 'zdz_estimate_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg' ) ),
			'bridge_type' => 'inline_widget',
			'admin_url'   => '',
		);
	}

	public function render_mobile_view( int $user_id ): void {
		echo '<div class="zest-fullscreen" data-app-id="' . esc_attr( ZEST_APP_ID ) . '">' . $this->body_html( $user_id ) . '</div>';
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return null; // never on the shared device
		}
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $user_id ) && ! ZEST_Privacy_View::open() ) {
			return null; // closed to an account in Privacy View until an administrator opens it
		}
		return $this->body_html( $user_id );
	}

	private function body_html( int $user_id ): string {
		if ( class_exists( 'ZEST_Privacy_View' ) && ZEST_Privacy_View::on( $user_id ) ) {
			return ZEST_Privacy_View::open() ? ZEST_Privacy_View::render_widget( $user_id ) : '';
		}
		$is_admin_tier = user_can( $user_id, 'manage_options' )
			|| (bool) array_intersect( array( 'zdz_owner', 'zdz_admin' ), (array) ( get_userdata( $user_id )->roles ?? array() ) );
		$is_operator = user_can( $user_id, 'zest_create_zero_estimates' );
		$book        = ZEST_Book_Ajax::viewer( $user_id );   // the owner's lists: History as an overview, and Invoices

		wp_enqueue_style( 'zest-widget', ZEST_URL . 'assets/css/widget.css', array(), zest_asset_ver( 'assets/css/widget.css' ) );
		wp_enqueue_script( 'zest-widget', ZEST_URL . 'assets/js/widget.js', array(), zest_asset_ver( 'assets/js/widget.js' ), true );
		wp_enqueue_style( 'zest-doc-changes', ZEST_URL . 'assets/css/doc-changes.css', array( 'zest-widget' ), zest_asset_ver( 'assets/css/doc-changes.css' ) );
		wp_enqueue_script( 'zest-doc-changes', ZEST_URL . 'assets/js/doc-changes.js', array( 'zest-widget' ), zest_asset_ver( 'assets/js/doc-changes.js' ), true );
		if ( class_exists( 'ZEST_Script_Words' ) ) {
			ZEST_Script_Words::send( 'zest-doc-changes' );   // before both scripts that use them: book.js comes after it
		}
		wp_enqueue_script( 'zest-reading', ZEST_URL . 'assets/js/reading.js', array( 'zest-widget', 'zest-doc-changes' ), zest_asset_ver( 'assets/js/reading.js' ), true );
		wp_enqueue_script( 'zest-measurements', ZEST_URL . 'assets/js/measurements.js', array( 'zest-reading' ), zest_asset_ver( 'assets/js/measurements.js' ), true );
		wp_enqueue_style( 'zest-sheet', ZEST_URL . 'assets/css/sheet.css', array( 'zest-widget' ), zest_asset_ver( 'assets/css/sheet.css' ) );
		wp_enqueue_script( 'zest-sheet', ZEST_URL . 'assets/js/sheet.js', array( 'zest-widget' ), zest_asset_ver( 'assets/js/sheet.js' ), true );
		wp_enqueue_script( 'zest-dashboard', ZEST_URL . 'assets/js/dashboard.js', array( 'zest-widget', 'zest-doc-changes', 'zest-sheet' ), zest_asset_ver( 'assets/js/dashboard.js' ), true );
		wp_enqueue_script( 'zest-sale-form', ZEST_URL . 'assets/js/sale-form.js', array( 'zest-doc-changes' ), zest_asset_ver( 'assets/js/sale-form.js' ), true );
		// New estimate: the box, what waits, the review; a change said in words; several at once.
		wp_enqueue_style( 'zest-new', ZEST_URL . 'assets/css/new.css', array( 'zest-sheet' ), zest_asset_ver( 'assets/css/new.css' ) );
		wp_enqueue_script( 'zest-change', ZEST_URL . 'assets/js/change.js', array( 'zest-dashboard', 'zest-reading' ), zest_asset_ver( 'assets/js/change.js' ), true );
		wp_enqueue_script( 'zest-many', ZEST_URL . 'assets/js/many.js', array( 'zest-dashboard', 'zest-reading' ), zest_asset_ver( 'assets/js/many.js' ), true );
		wp_enqueue_script( 'zest-easy', ZEST_URL . 'assets/js/easy.js', array( 'zest-widget', 'zest-doc-changes' ), zest_asset_ver( 'assets/js/easy.js' ), true );   // the quick side of it, for whoever works alone
		if ( ZEST_Customers::on( (int) $user_id ) ) {
			wp_enqueue_script( 'zest-customers', ZEST_URL . 'assets/js/customers.js', array( 'zest-easy' ), zest_asset_ver( 'assets/js/customers.js' ), true );
			wp_localize_script( 'zest-customers', 'zestCustomers', array( 'text' => ZEST_Customers::words() ) );
		}
		wp_enqueue_script( 'zest-new', ZEST_URL . 'assets/js/new.js', array( 'zest-change', 'zest-many', 'zest-easy' ), zest_asset_ver( 'assets/js/new.js' ), true );
		// Follow-ups on the lists: on the platform's kit of parts when the theme has it.
		$fu_deps = array( 'zest-widget' );
		if ( wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' ) ) {
			$fu_deps[] = 'zdz-kit-js';
		}
		if ( $book['book'] ) {
			wp_enqueue_style( 'zest-book', ZEST_URL . 'assets/css/book.css', array( 'zest-widget' ), zest_asset_ver( 'assets/css/book.css' ) );
			wp_enqueue_script( 'zest-book', ZEST_URL . 'assets/js/book.js', array_merge( $fu_deps, array( 'zest-doc-changes' ) ), zest_asset_ver( 'assets/js/book.js' ), true );
		}
		wp_enqueue_style( 'zest-followup', ZEST_URL . 'assets/css/followup.css', array(), zest_asset_ver( 'assets/css/followup.css' ) );
		wp_enqueue_script( 'zest-followup', ZEST_URL . 'assets/js/followup.js', $fu_deps, zest_asset_ver( 'assets/js/followup.js' ), true );
		// Send an email, Send a text and Call them on an open estimate: other apps' pages draw them with this script too.
		if ( class_exists( 'ZEST_Follow_Clock' ) && ZEST_Follow_Clock::on() ) {
			wp_enqueue_style( 'zest-reach', ZEST_URL . 'assets/css/reach.css', array(), zest_asset_ver( 'assets/css/reach.css' ) );
			wp_enqueue_script( 'zest-reach', ZEST_URL . 'assets/js/reach.js', $fu_deps, zest_asset_ver( 'assets/js/reach.js' ), true );
		}
		if ( class_exists( 'ZEST_Desk' ) && ZEST_Desk::may_use( $user_id ) ) {   // an opened estimate or invoice can open the desk on itself
			ZEST_Desk::enqueue( $user_id );
			wp_enqueue_style( 'zest-desk-layer', ZEST_URL . 'assets/css/desk-layer.css', array( 'zest-desk' ), zest_asset_ver( 'assets/css/desk-layer.css' ) );
			wp_enqueue_script( 'zest-desk-layer', ZEST_URL . 'assets/js/desk-layer.js', array( 'zest-desk' ), zest_asset_ver( 'assets/js/desk-layer.js' ), true );
		}
		$leads = ZEST_Lead_Queue::views( $user_id );
		// Without a CRM the tab has nothing for somebody who turned Leads off (User Management, Permissions).
		if ( ! $leads['queue'] && ! ZEST_Nutshell::is_configured() && in_array( 'leads', (array) get_user_meta( $user_id, 'zdz_denied_apps', true ), true ) ) {
			$leads['mine'] = false;
		}
		$solo = ZEST_Sheet::alone();
		if ( $solo && ! $leads['queue'] && ! ZEST_Nutshell::is_configured() ) {
			$leads['mine'] = false;   // nobody else is here to assign a lead
		}
		if ( $leads['mine'] || $leads['queue'] ) {
			wp_enqueue_style( 'zest-leads', ZEST_URL . 'assets/css/leads-tab.css', array( 'zest-widget' ), zest_asset_ver( 'assets/css/leads-tab.css' ) );
			wp_enqueue_script( 'zest-leads', ZEST_URL . 'assets/js/leads-tab.js', $fu_deps, zest_asset_ver( 'assets/js/leads-tab.js' ), true );
			wp_localize_script( 'zest-leads', 'zestLeads', array( 'words' => ZEST_Lead_Queue::words() ) );
		}
		wp_localize_script( 'zest-widget', 'zestWidget', array(
			'ajaxurl'     => admin_url( 'admin-ajax.php' ),
			'restBase'    => esc_url_raw( rest_url( defined( 'ZDZ_REST_NS' ) ? ZDZ_REST_NS : 'zorderz/v1' ) ),
			'restNonce'   => wp_create_nonce( 'wp_rest' ),
			'nonce'       => wp_create_nonce( ZEST_NONCE ),
			'version'     => ZEST_VERSION,
			'isAdminTier' => (bool) $is_admin_tier,
			'isOperator'  => (bool) $is_operator,
			'consoleUrl'  => $is_admin_tier ? home_url( '/?zdz_docs=1' ) : '',
			'billing'     => ZEST_FreshBooks::is_configured(),   // is there a billing system to look a customer up in?
			'book'        => $book['book'],
			'invoiceView' => $book['invoices'] ? home_url( '/?zest_inv=' ) : '',
			'permissions' => ZEST_Dashboard::get_resolved_permissions( $user_id ),
			'lineNotes'   => ZEST_Sizes::notes_on_paper() ? 'paper' : 'team',   // where what is said about one line goes
			'sizesApart'  => ZEST_Sizes::team_only(),   // a line's size is the team's alone
			'alone'       => class_exists( 'ZEST_Followup_Ajax' ) && ZEST_Followup_Ajax::alone( $user_id ),   // nobody else here an estimate could be given to
			'solo'        => ZEST_Sheet::alone(),   // one person runs everything: nobody approves for somebody else
			'reader'      => ZEST_Background::reads(),   // is there an Ai to ask again?
			'me'          => $user_id,
			'pdfTool'     => ZEST_Sale_Paper::tool(),   // loaded when somebody fills in the paper sale form
		) + ( ZEST_Chat_Lines::rounds() ? array( 'rounds' => true ) : array() )   // prices are rounded: the server says each as it will be made
			+ ( ZEST_Screen_Lines::house_prices() ? array( 'house' => true ) : array() )   // the business puts a priced line on each estimate: the server says which
			+ ( ZEST_Own_Lines::words() ? array( 'always' => ZEST_Own_Lines::words() ) : array() )   // and those without a price
			+ ( ZEST_Sheet::alone() && ! ZEST_Background::reads() ? array( 'likeFor' => self::like_for() ) : array() ) );   // the example in the box where the customer is known

		$reads = ZEST_Background::reads();
		// Without an Ai nothing can be read from a photo, and a price has to stand with each thing: the box shows how by an example.
		$like  = $reads ? __( 'Type or say the items, sizes, and the customer, or choose a photo of a note.', 'zorderz' )
			: ( ! empty( ZEST_Dashboard::get_resolved_permissions( $user_id )['view_pricing'] )
				? ( ZEST_Sheet::alone()
				/* translators: %s: an amount of money. The example is read as it stands here: keep its commas. */
				? sprintf( __( 'Like this: fix the fence %s, Pat Example, 701 555 0133. Or paste what your customer wrote.', 'zorderz' ), ZDZ_Business_Profile::money( 200, 0 ) )
				/* translators: 1 and 2: amounts of money. The example is read as it stands here: keep its commas. */
				: sprintf( __( 'Like this: TV mount %1$s, 2 shelves %2$s, Pat Example, pat@example.com', 'zorderz' ), ZDZ_Business_Profile::money( 150, 0 ), ZDZ_Business_Profile::money( 45, 0 ) ) )
				: __( 'Type the items, sizes, and the customer.', 'zorderz' ) );
		ob_start();
		?>
		<div class="zest-w" id="zest-widget" data-admin="<?php echo $is_admin_tier ? '1' : '0'; ?>">
			<div class="zest-w-tabs" role="tablist">
				<button class="zest-w-tab is-active" data-tab="open" role="tab"><?php esc_html_e( 'Open', 'zorderz' ); ?></button>
				<?php // One person has four of them, in one look on a phone: what "Documents" and "Tools" lead to is reached from the lists. ?>
				<button class="zest-w-tab" data-tab="new" role="tab"><?php echo esc_html( $solo ? __( 'New', 'zorderz' ) : __( 'New estimate', 'zorderz' ) ); ?></button>
				<?php if ( $solo && $book['invoices'] ) : ?>
				<button class="zest-w-tab" data-tab="invoices" role="tab"><?php esc_html_e( 'Invoices', 'zorderz' ); ?></button>
				<?php endif; ?>
				<?php if ( $leads['mine'] || $leads['queue'] ) : ?>
				<button class="zest-w-tab" data-tab="leads" role="tab"><?php esc_html_e( 'Leads', 'zorderz' ); ?></button>
				<?php endif; ?>
				<button class="zest-w-tab" data-tab="history" role="tab"><?php esc_html_e( 'History', 'zorderz' ); ?></button>
				<?php if ( $book['invoices'] && ! $solo ) : ?>
				<button class="zest-w-tab" data-tab="invoices" role="tab"><?php esc_html_e( 'Invoices', 'zorderz' ); ?></button>
				<?php endif; ?>
				<?php if ( ! $solo ) : ?>
				<button class="zest-w-tab" data-tab="docs" role="tab"><?php esc_html_e( 'Documents', 'zorderz' ); ?></button>
				<?php endif; ?>
				<?php if ( $is_admin_tier && $book['tools'] && ! $solo ) : ?>
				<button class="zest-w-tab" data-tab="tools" role="tab"><?php esc_html_e( 'Tools', 'zorderz' ); ?></button>
				<?php endif; ?>
			</div>

			<div class="zest-w-panel is-active" data-panel="open">
				<div class="zest-w-list" id="zest-open-list" aria-live="polite">
					<div class="zest-empty zest-loading"><?php esc_html_e( 'Loading', 'zorderz' ); ?>&hellip;</div>
				</div>
			</div>

			<div class="zest-w-panel" data-panel="new">
				<div id="zest-cards" class="zest-readings" aria-live="polite" hidden></div>
				<div id="zest-asks"></div>
				<div id="zest-box">
					<div id="zest-pick"></div>
					<textarea id="zest-input" class="zest-textarea" rows="4" aria-label="<?php esc_attr_e( 'What the estimate is for', 'zorderz' ); ?>"
						placeholder="<?php echo esc_attr( $like ); ?>"></textarea>
					<div id="zest-shots" class="zest-shots" hidden></div>
					<div class="zest-action-row">
						<label class="zest-upload"<?php echo $reads ? '' : ' hidden'; ?>>
							<input type="file" id="zest-file" class="zest-hidden-file" accept="image/*" multiple />
							<svg class="zest-upload-icon" data-icon="camera" aria-hidden="true" focusable="false" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h3l2-3h6l2 3h3a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2z"/><circle cx="12" cy="13" r="4"/></svg>
							<span><?php esc_html_e( 'Photos', 'zorderz' ); ?></span>
						</label>
						<label class="zest-number"<?php echo $reads || ! ZEST_Sheet::alone() ? '' : ' hidden'; // somebody who works alone opens the estimate itself to change it ?>><span class="zest-label"><?php esc_html_e( 'Estimate number', 'zorderz' ); ?></span>
							<input type="text" id="zest-number" class="zest-input" placeholder="<?php esc_attr_e( 'If it has one', 'zorderz' ); ?>" maxlength="40" autocomplete="off" /></label>
					</div>
					<div id="zest-named"></div>
					<div class="zest-action-row">
						<button type="button" class="zest-btn zest-btn-primary" id="zest-parse"><?php esc_html_e( 'Read it', 'zorderz' ); ?></button>
						<button type="button" class="zest-btn zest-btn-secondary" id="zest-more" hidden><?php esc_html_e( 'Start another meanwhile', 'zorderz' ); ?></button>
					</div>
					<div class="zest-status" id="zest-status" role="status" hidden><span id="zest-status-text"></span></div>
					<div id="zest-usual" class="zest-usual" hidden></div>
				</div>
				<div class="zest-preview" id="zest-preview" hidden></div>
			</div>

			<?php if ( $leads['mine'] || $leads['queue'] ) : ?>
			<div class="zest-w-panel" data-panel="leads" data-mine="<?php echo $leads['mine'] ? '1' : '0'; ?>" data-queue="<?php echo $leads['queue'] ? '1' : '0'; ?>"></div>
			<?php endif; ?>

			<div class="zest-w-panel" data-panel="history">
				<div class="zest-w-list" id="zest-history-list" aria-live="polite">
					<div class="zest-empty zest-loading"><?php esc_html_e( 'Loading', 'zorderz' ); ?>&hellip;</div>
				</div>
				<?php if ( ZEST_Access::is_admin_tier( $user_id ) && ( ZEST_FreshBooks::is_configured() || ZEST_Nutshell::is_configured() ) ) : // it compares with what is connected ?>
				<details class="zest-sync" id="zest-sync">
					<summary><?php esc_html_e( 'Sync and totals', 'zorderz' ); ?></summary>
					<div aria-live="polite"></div>
				</details>
				<?php endif; ?>
			</div>

			<?php if ( $book['invoices'] ) : ?>
			<div class="zest-w-panel" data-panel="invoices"></div>
			<?php endif; ?>
			<div class="zest-w-panel" data-panel="docs" aria-live="polite"></div>
			<?php if ( $is_admin_tier && $book['tools'] ) : ?>
			<div class="zest-w-panel" data-panel="tools" aria-live="polite"></div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
