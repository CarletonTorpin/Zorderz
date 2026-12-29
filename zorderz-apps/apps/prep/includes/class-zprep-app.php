<?php
/**
 * Zorderz Prep — dashboard app/widget (implements the theme's Widget_App_Interface).
 *
 * bridge_type 'inline_widget': the theme wraps this in the unified dashboard shell, so
 * render_dashboard_widget() returns ONLY the body. Hidden on the shared device. The rolls,
 * the names of the pieces, the colours, the letterhead and the heading of the note Prep
 * writes are sent to the page from the settings and the catalog.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_App implements \Zorderz\Widget_App_Interface {

	const APP_ID = 'prep';

	public function get_config(): array {
		return array(
			'id'          => self::APP_ID,
			'nm'          => __( 'Prep', 'zorderz' ),
			'icon'        => 'scissors',
			'cat'         => 'Field',
			'cc'          => '#009E73',
			'desc'        => __( 'Plan cuts from a job with color-accurate nesting layouts.', 'zorderz' ),
			'roles'       => (array) apply_filters( 'zprep_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_mfg', 'zdz_sales' ) ),
			'bridge_type' => 'inline_widget',
			'admin_url'   => admin_url( 'admin.php?page=' . ZPREP_Admin::PAGE ),
		);
	}

	public function render_mobile_view( int $user_id ): void {
		echo '<div class="zprep-fullscreen" data-app-id="prep">' . $this->body_html( $user_id ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function render_dashboard_widget( int $user_id ): ?string {
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return null; // never on the shared device
		}
		if ( ! ZPREP_Dashboard::user_can_access( $user_id ) ) {
			return null; // don't localize a nonce for a user without access.
		}
		return $this->body_html( $user_id );
	}

	/** The localized data payload for the widget JS. */
	private function localized_data(): array {
		// Piece-kind labels from the Item Engine (id => display name), scoped to the queue.
		$kind_labels = array();
		if ( class_exists( 'ZDZ_Item_Engine' ) ) {
			$filter  = array();
			$subtype = ZPREP_Settings::queue_subtype();
			if ( '' !== $subtype ) {
				$filter['subtype'] = $subtype;
			}
			foreach ( ZDZ_Item_Engine::all( $filter ) as $id => $item ) {
				$kind_labels[ (string) $id ] = (string) ( $item['display_name'] ?? $id );
			}
		}
		// ... and the kinds of Prep's own list, with the spare sheet when the business has one.
		foreach ( array_merge( array_keys( ZPREP_Kinds::all() ), ZPREP_Kinds::spare_sheet() ? array( ZPREP_Kinds::SHEET ) : array() ) as $id ) {
			$kind_labels[ (string) $id ] = ZPREP_Settings::kind_label( (string) $id );
		}

		$uid    = (int) get_current_user_id();
		$pv     = ZPREP_Privacy_View::on( $uid ); // it sees cards and makes test orders of its own: no manager's button, whatever its role
		$mode   = $pv ? 'team' : ZPREP_Dashboard::queue_mode( $uid );
		$manage = 'manager' === $mode;
		$sends  = ZPREP_Photo_Order::sends_to_router( $uid );
		return array(
			'ajaxurl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( ZPREP_NONCE ),
			'queueMode'  => $mode,
			'canManage'  => $manage,
			'version'    => ZPREP_VERSION,
			'settings'   => array(
				'roughEdgeIn' => ZPREP_Settings::rough_edge_in(),
				'paper'       => ZPREP_Settings::paper(),
				'decimalComma' => class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'typed_number' ) && '1,5' === ZDZ_Business_Profile::typed_number( '1.5' ),
			),
			'letterhead' => ZPREP_Settings::letterhead(),
			'colors'     => array_values( ZPREP_Settings::roll_colors() ),
			'grades'     => ZPREP_Grades::for_page(), // null: the material has one grade, and nothing about grades is shown
			'kindLabels' => $kind_labels,
			'sizeKinds'  => $pv ? array() : self::size_kinds(), // what the sizes of a customer's job can be typed as
			'bring'      => $pv ? array() : ZPREP_Bring::for_notes( array() ), // what usually goes with ready-made pieces
			'autoRoll'   => __( 'Auto', 'zorderz' ) === ZPREP_Kinds::auto_roll_label() ? '' : ZPREP_Kinds::auto_roll_label(), // which width "Auto" tries first, where one is set
			// What the internal-order form offers: sent only to someone who may make an order, or send one.
			'internal'   => $manage || $sends ? $this->internal_form_data( $pv ) : null,
			// What this person may do with the shop's own orders. Each request is checked again.
			'shop'       => array(
				'photo'    => ! $pv && ZPREP_Photo_Order::can_make( $uid ) && ZPREP_Photo_Reader::ready(),
				'runPhoto' => ! ZPREP_Photo_Order::excluded( $uid ) && ZPREP_Photo_Reader::ready(),
				'sends'    => $sends,
				'takes'    => ZPREP_Photo_Order::takes_orders( $uid ),
				'to'       => $pv ? __( 'your administrator', 'zorderz' ) : ZPREP_Photo_Order::router_name(),
			),
			'contract'   => array(
				'cutComplete' => ZPREP_CONTRACT_CUT_COMPLETE,
				'signature'   => ZPREP_CONTRACT_SIGNATURE,
			),
			'user'       => array(
				'name'     => wp_get_current_user()->display_name ?? '',
				'is_admin' => ! $pv && current_user_can( 'manage_options' ),
				'privacy_view' => $pv,
			),
			'reader'     => ZPREP_AI::page_words(), // what reader-notes.js says above a job's rows
		);
	}

	/**
	 * What the internal-order form offers, all of it the business's: what an order may be for (and which of those is a
	 * customer's job: a page that names a customer sets it), the kinds of piece (the catalog's, cut as typed, and Custom),
	 * the stock sheet the form starts from (none until the business sets one) and the roll widths. An account in Privacy
	 * View is offered one purpose, its test orders'. The year-end page's address is sent only to someone who may open it.
	 */
	private function internal_form_data( bool $pv = false ): array {
		$purposes = array();
		foreach ( $pv ? array( ZPREP_Settings::TEST_PURPOSE => array( 'label' => ZPREP_Remakes::purpose_label( ZPREP_Settings::TEST_PURPOSE ) ) ) : ZPREP_Remakes::purposes() as $key => $p ) {
			$purposes[] = array( 'key' => (string) $key, 'label' => (string) $p['label'], 'customer' => ! empty( $p['customer'] ) );
		}
		$kinds = array();
		foreach ( ZPREP_Settings::internal_kinds() as $id => $label ) {
			$kinds[] = array( 'id' => (string) $id, 'label' => (string) $label );
		}
		$widths = array();
		foreach ( ZPREP_Settings::rolls() as $r ) {
			if ( ! empty( $r['available'] ) ) {
				$widths[ (int) $r['width_in'] ] = (int) $r['width_in'];
			}
		}
		sort( $widths );
		return array(
			'purposes'  => $purposes,
			'kinds'     => $kinds,
			'sheet'     => ZPREP_Settings::internal_default_sheet(),
			'widths'    => array_values( $widths ),
			'reportUrl' => ! $pv && current_user_can( ZPREP_Internal_Report::CAP ) ? admin_url( 'admin.php?page=' . ZPREP_Internal_Report::SLUG ) : '',
		);
	}

	/** The kinds of piece a customer's sizes can be typed as: { id, label, standard }. standard: it has a size of its own, and may be left without one. */
	private static function size_kinds(): array {
		$out = array();
		$all = array();
		foreach ( array_keys( ZPREP_Kinds::all() ) as $id ) {
			$all[ (string) $id ] = ZPREP_Settings::kind_label( (string) $id );
		}
		foreach ( $all + ZPREP_Settings::internal_kinds() as $id => $label ) {
			$out[] = array( 'id' => (string) $id, 'label' => (string) $label, 'standard' => is_array( ZPREP_Settings::default_dimensions_for( (string) $id ) ) );
		}
		return $out;
	}

	/** The colours of the rolls in stock, for the choice of a job's colour. */
	private static function color_options(): array {
		$out = array();
		foreach ( ZPREP_Grades::plain_colors() as $c ) {
			$out[ $c ] = ucfirst( $c );
		}
		return $out;
	}

	/** Build the roll <option> list from configuration (Auto + each available roll). */
	private function roll_options_html(): string {
		$html = '<option value="0">' . esc_html( ZPREP_Kinds::auto_roll_label() ) . '</option>';
		foreach ( ZPREP_Settings::rolls() as $r ) {
			if ( empty( $r['available'] ) ) {
				continue;
			}
			$val   = (int) $r['width_in'] . '_' . (string) $r['color'];
			$label = sprintf( '%d" %s', (int) $r['width_in'], ucfirst( (string) $r['color'] ) );
			$html .= '<option value="' . esc_attr( $val ) . '" data-width="' . esc_attr( (int) $r['width_in'] ) . '" data-color="' . esc_attr( (string) $r['color'] ) . '">' . esc_html( $label ) . '</option>';
		}
		return $html;
	}

	private function body_html( int $user_id ): string {
		wp_enqueue_style( 'zprep-widget', ZPREP_URL . 'assets/css/widget.css', array(), zprep_asset_ver( 'assets/css/widget.css' ) );
		wp_enqueue_style( 'zprep-reader-notes', ZPREP_URL . 'assets/css/reader-notes.css', array( 'zprep-widget' ), zprep_asset_ver( 'assets/css/reader-notes.css' ) );
		wp_enqueue_script( 'zprep-reader-notes', ZPREP_URL . 'assets/js/reader-notes.js', array(), zprep_asset_ver( 'assets/js/reader-notes.js' ), true );
		wp_enqueue_script( 'zprep-install-merge', ZPREP_URL . 'assets/js/install-merge.js', array(), zprep_asset_ver( 'assets/js/install-merge.js' ), true );
		wp_enqueue_style( 'zprep-shop-orders', ZPREP_URL . 'assets/css/shop-orders.css', array( 'zprep-widget' ), zprep_asset_ver( 'assets/css/shop-orders.css' ) );
		wp_enqueue_script( 'zprep-photo', ZPREP_URL . 'assets/js/photo.js', array(), zprep_asset_ver( 'assets/js/photo.js' ), true );
		wp_enqueue_script( 'zprep-shop-orders', ZPREP_URL . 'assets/js/shop-orders.js', array( 'zprep-photo' ), zprep_asset_ver( 'assets/js/shop-orders.js' ), true );
		wp_enqueue_script( 'zprep-sections', ZPREP_URL . 'assets/js/sections.js', array( 'zprep-photo' ), zprep_asset_ver( 'assets/js/sections.js' ), true );
		wp_enqueue_script( 'zprep-upcoming', ZPREP_URL . 'assets/js/upcoming.js', array(), zprep_asset_ver( 'assets/js/upcoming.js' ), true );
		wp_enqueue_style( 'zprep-match', ZPREP_URL . 'assets/css/match.css', array( 'zprep-widget' ), zprep_asset_ver( 'assets/css/match.css' ) );
		wp_enqueue_script( 'zprep-match', ZPREP_URL . 'assets/js/match.js', array(), zprep_asset_ver( 'assets/js/match.js' ), true );
		if ( class_exists( 'ZPREP_Script_Words' ) ) {
			ZPREP_Script_Words::send( 'zprep-match' );
		}
		wp_enqueue_script( 'zprep-job-sizes', ZPREP_URL . 'assets/js/job-sizes.js', array( 'zprep-shop-orders' ), zprep_asset_ver( 'assets/js/job-sizes.js' ), true );
		wp_enqueue_script( 'zprep-list-notes', ZPREP_URL . 'assets/js/list-notes.js', array(), zprep_asset_ver( 'assets/js/list-notes.js' ), true );
		wp_enqueue_script( 'zprep-widget', ZPREP_URL . 'assets/js/widget.js', array( 'zprep-install-merge', 'zprep-sections', 'zprep-match', 'zprep-shop-orders', 'zprep-job-sizes', 'zprep-list-notes' ), zprep_asset_ver( 'assets/js/widget.js' ), true );
		wp_localize_script( 'zprep-widget', 'zprepWidgetData', $this->localized_data() );

		// An account in Privacy View has the list and its own test orders: no manager's button, no search, no office's box.
		$pv     = ZPREP_Privacy_View::on( $user_id );
		$mode   = $pv ? 'team' : ZPREP_Dashboard::queue_mode( $user_id );
		$sends  = ZPREP_Photo_Order::sends_to_router( $user_id );

		ob_start();
		?>
		<div class="zprep-w<?php echo $pv ? ' zprep-pv' : ''; ?>" id="zprep-widget">

			<!-- ── LOOKUP VIEW ───────────────────────────────────── -->
			<div id="zprep-w-lookup" class="zprep-w-panel">
				<?php if ( ! ZPREP_Settings::rolls() ) : ?>
				<div class="zprep-w-warn" id="zprep-w-no-roll">
					<?php echo esc_html( ZPREP_Settings::no_roll_message() ); ?>
					<?php if ( ! $pv && current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . ZPREP_Admin::PAGE ) ); ?>"><?php esc_html_e( 'Open Prep\'s settings', 'zorderz' ); ?></a>
					<?php endif; ?>
				</div>
				<?php endif; ?>

				<div id="zprep-w-atc" class="zprep-w-atc">
					<div class="zprep-w-section-head">
						<h3><?php esc_html_e( 'Ready to Cut', 'zorderz' ); ?></h3>
						<?php if ( 'manager' === $mode ) : ?>
						<button id="zprep-w-remakes-btn" class="zprep-w-btn zprep-w-btn-ghost" type="button"><?php esc_html_e( 'Remakes', 'zorderz' ); ?></button>
						<button id="zprep-w-internal-btn" class="zprep-w-btn zprep-w-btn-ghost" type="button"><?php esc_html_e( 'Internal orders', 'zorderz' ); ?></button>
						<?php elseif ( $sends ) : // somebody the settings let send the shop's orders ?>
						<button id="zprep-w-shop-btn" class="zprep-w-btn zprep-w-btn-ghost" type="button"><?php echo esc_html( $pv ? __( 'Make a test order', 'zorderz' ) : ( ZPREP_Photo_Reader::ready() ? __( 'Order from a photo', 'zorderz' ) : __( 'Send an order', 'zorderz' ) ) ); ?></button>
						<?php endif; ?>
						<button id="zprep-w-atc-reload" class="zprep-w-btn zprep-w-btn-ghost" type="button"><?php esc_html_e( 'Reload', 'zorderz' ); ?></button>
					</div>
					<p class="zprep-w-hint"><?php echo esc_html( $pv ? __( 'Jobs in the configured cut stage, coded. Only your own test orders open.', 'zorderz' ) : __( 'Jobs in the configured cut stage. Tap one to plan its cuts.', 'zorderz' ) ); ?></p>
					<div id="zprep-w-atc-status" class="zprep-w-status" style="display:none;">
						<span class="zprep-w-spin"></span>
						<span id="zprep-w-atc-msg"><?php esc_html_e( 'Loading jobs…', 'zorderz' ); ?></span>
					</div>
					<div id="zprep-w-atc-list" class="zprep-w-atc-list"></div>
					<button id="zprep-w-atc-more" class="zprep-w-atc-more" type="button" style="display:none;"></button>
					<div id="zprep-w-atc-empty" class="zprep-w-atc-empty" style="display:none;"></div>
					<div id="zprep-w-atc-notes" class="zprep-w-atc-notes"></div>
					<div id="zprep-w-atc-notice" class="zprep-w-atc-notice" style="display:none;"></div>
					<?php if ( 'manager' === $mode ) : // the office's box: match.js ?>
					<div id="zprep-w-atc-match" class="zprep-m-box" style="display:none;"></div>
					<?php endif; ?>
				</div>

				<?php if ( ! $pv && class_exists( 'ZPREP_Upcoming' ) && ZPREP_Upcoming::allowed( $user_id ) ) : ?>
				<details id="zprep-w-upcoming" class="zprep-w-upcoming">
					<summary><?php esc_html_e( 'Upcoming production', 'zorderz' ); ?></summary>
					<p class="zprep-w-hint"><?php esc_html_e( 'Sold work coming up, the prep sheet each needs, and the day it must be ready by.', 'zorderz' ); ?></p>
					<div id="zprep-w-upcoming-body" class="zprep-w-upcoming-body"></div>
				</details>
				<?php endif; ?>

				<?php if ( ! $pv && 'assignee' !== $mode ) : // an assignee works only their own jobs ?>
				<div class="zprep-w-atc-divider"><span><?php esc_html_e( 'or look one up', 'zorderz' ); ?></span></div>

				<p class="zprep-w-lead"><?php esc_html_e( 'Plan cuts from a CRM lead or billing estimate.', 'zorderz' ); ?></p>
				<label class="zprep-w-label" for="zprep-w-search"><?php esc_html_e( 'Lead #, estimate #, customer name, or phone', 'zorderz' ); ?></label>
				<div class="zprep-w-search-row">
					<input type="text" id="zprep-w-search" class="zprep-w-input" placeholder="<?php esc_attr_e( 'e.g. 1001 or a customer name', 'zorderz' ); ?>" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" />
					<button id="zprep-w-lookup-btn" class="zprep-w-btn zprep-w-btn-primary"><?php esc_html_e( 'Find', 'zorderz' ); ?></button>
				</div>
				<div id="zprep-w-lookup-status" class="zprep-w-status" style="display:none;">
					<span class="zprep-w-spin"></span>
					<span id="zprep-w-lookup-msg"><?php esc_html_e( 'Searching…', 'zorderz' ); ?></span>
				</div>
				<?php endif; ?>
				<div id="zprep-w-lookup-error" class="zprep-w-error" style="display:none;"></div>
			</div>

			<!-- ── MATCH + MEASUREMENTS VIEW ─────────────────────── -->
			<div id="zprep-w-match" class="zprep-w-panel" style="display:none;">
				<div id="zprep-w-customer" class="zprep-w-customer"></div>

				<div id="zprep-w-from-crm">
					<div class="zprep-w-section-head">
						<h3><?php esc_html_e( 'Measurements from the CRM', 'zorderz' ); ?></h3>
						<button id="zprep-w-refresh-notes" class="zprep-w-btn zprep-w-btn-ghost"><?php esc_html_e( 'Reload', 'zorderz' ); ?></button>
					</div>
					<p class="zprep-w-hint"><?php esc_html_e( 'Field-noted measurements are the source of truth. Review them before you compute the cuts. To change one, correct the note on the lead, then tap Reload.', 'zorderz' ); ?></p>
				</div>
				<div id="zprep-w-from-here" style="display:none;">
					<h3><?php esc_html_e( 'The sizes of this job', 'zorderz' ); ?></h3>
					<p class="zprep-w-hint"><?php esc_html_e( 'There are none in the CRM: they are typed or photographed here, and kept with the job.', 'zorderz' ); ?></p>
				</div>
				<div id="zprep-w-from-shop" class="zprep-w-section-head" style="display:none;"><h3><?php esc_html_e( 'Pieces to cut', 'zorderz' ); ?></h3></div>

				<div id="zprep-w-measurements" class="zprep-w-measurements"></div>
				<div id="zprep-w-parse-error" class="zprep-w-error" style="display:none;"></div>
				<div id="zprep-w-typed" class="zprep-w-typed" hidden></div>

				<label class="zprep-w-lo-toggle" style="display:none;">
					<input type="checkbox" id="zprep-w-use-leftovers">
					<span><?php esc_html_e( 'Use available leftovers?', 'zorderz' ); ?></span>
					<small><?php esc_html_e( 'Draws from save-for-future inventory before pulling fresh roll.', 'zorderz' ); ?></small>
				</label>

				<div class="zprep-w-workspace-bar">
					<div class="zprep-w-ws-group">
						<label class="zprep-w-ws-label"><?php esc_html_e( 'Workspace', 'zorderz' ); ?></label>
						<div class="zprep-w-toggle-row" id="zprep-w-workspace-toggle">
							<button type="button" class="zprep-w-toggle-btn active" data-val="<?php echo esc_attr( ZPREP_Engine::TABLE_SMALL ); ?>" title="<?php esc_attr_e( 'The narrowest roll only', 'zorderz' ); ?>"><?php esc_html_e( 'Small table', 'zorderz' ); ?></button>
							<button type="button" class="zprep-w-toggle-btn" data-val="<?php echo esc_attr( ZPREP_Engine::TABLE_LARGE ); ?>" title="<?php esc_attr_e( 'The widest roll first', 'zorderz' ); ?>"><?php esc_html_e( 'Large table', 'zorderz' ); ?></button>
						</div>
					</div>
					<div class="zprep-w-ws-group">
						<label class="zprep-w-ws-label"><?php esc_html_e( 'Roll', 'zorderz' ); ?></label>
						<select id="zprep-w-roll-select" class="zprep-w-select"><?php echo $this->roll_options_html(); // phpcs:ignore WordPress.Security.EscapeOutput ?></select>
					</div>
					<?php $colors = self::color_options(); ?>
					<?php if ( count( $colors ) > 1 ) : // with one colour in stock there is nothing to choose ?>
					<div class="zprep-w-ws-group">
						<label class="zprep-w-ws-label" for="zprep-w-color-select"><?php esc_html_e( 'Cut color', 'zorderz' ); ?></label>
						<select id="zprep-w-color-select" class="zprep-w-select">
							<option value=""><?php esc_html_e( 'Auto', 'zorderz' ); ?></option>
							<?php foreach ( $colors as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							<option value="rows"><?php esc_html_e( 'As each row says', 'zorderz' ); ?></option>
						</select>
					</div>
					<?php endif; ?>
					<?php $grades = ZPREP_Grades::for_page(); ?>
					<?php if ( $grades ) : ?>
					<div class="zprep-w-ws-group">
						<label class="zprep-w-ws-label" for="zprep-w-grade-select"><?php esc_html_e( 'Grade', 'zorderz' ); ?></label>
						<select id="zprep-w-grade-select" class="zprep-w-select">
							<option value=""><?php esc_html_e( 'Auto', 'zorderz' ); ?></option>
							<option value="<?php echo esc_attr( ZPREP_Grades::USUAL ); ?>"><?php echo esc_html( ucfirst( $grades['usual'] ) ); ?></option>
							<?php foreach ( $grades['list'] as $grade ) : ?>
							<option value="<?php echo esc_attr( $grade ); ?>"><?php echo esc_html( ucfirst( $grade ) ); ?></option>
							<?php endforeach; ?>
							<option value="rows"><?php esc_html_e( 'As each row says', 'zorderz' ); ?></option>
						</select>
					</div>
					<?php endif; ?>
				</div>
				<p id="zprep-w-color-line" class="zprep-w-hint zprep-w-color-line" style="display:none;" role="status"></p>

				<div class="zprep-w-actions">
					<button id="zprep-w-compute" class="zprep-w-btn zprep-w-btn-primary zprep-w-btn-full"><?php esc_html_e( 'Compute Cut Plan', 'zorderz' ); ?></button>
					<button id="zprep-w-reset" class="zprep-w-btn zprep-w-btn-secondary zprep-w-btn-full"><?php esc_html_e( 'Start Over', 'zorderz' ); ?></button>
					<label class="zprep-w-debug-toggle" for="zprep-w-debug-check">
						<input type="checkbox" id="zprep-w-debug-check"> <?php esc_html_e( 'Debug mode (show packing report)', 'zorderz' ); ?>
					</label>
				</div>
			</div>

			<!-- ── CUT PLAN VIEW ─────────────────────────────────── -->
			<div id="zprep-w-plan" class="zprep-w-panel" style="display:none;">
				<div id="zprep-w-plan-summary" class="zprep-w-summary"></div>

				<h3 class="zprep-w-h3"><?php esc_html_e( 'Cut Sheets', 'zorderz' ); ?></h3>
				<div id="zprep-w-pages" class="zprep-w-pages"></div>

				<h3 class="zprep-w-h3"><?php esc_html_e( 'Deliverables', 'zorderz' ); ?></h3>
				<div id="zprep-w-deliverables" class="zprep-w-deliverables"></div>

				<h3 class="zprep-w-h3"><?php esc_html_e( 'Material Used', 'zorderz' ); ?></h3>
				<div id="zprep-w-cost" class="zprep-w-cost"></div>

				<div class="zprep-w-actions">
					<button id="zprep-w-sync" class="zprep-w-btn zprep-w-btn-primary zprep-w-btn-full"><?php esc_html_e( '✓ Finished · Send to CRM', 'zorderz' ); ?></button>
					<button id="zprep-w-print" class="zprep-w-btn zprep-w-btn-ghost zprep-w-btn-full"><?php esc_html_e( '🖨 Print Cut Sheets', 'zorderz' ); ?></button>
					<button id="zprep-w-back-to-match" class="zprep-w-btn zprep-w-btn-secondary zprep-w-btn-full"><?php esc_html_e( 'Back to Measurements', 'zorderz' ); ?></button>
				</div>

				<button type="button" class="zprep-print-exit" style="display:none;"><?php esc_html_e( 'Exit print mode', 'zorderz' ); ?></button>
				<div id="zprep-w-sync-result" class="zprep-w-sync-result" style="display:none;"></div>
			</div>

			<!-- ── FULLSCREEN DIAGRAM MODAL ──────────────────────── -->
			<div id="zprep-w-modal" class="zprep-w-modal" style="display:none;">
				<div class="zprep-w-modal-bg"></div>
				<div class="zprep-w-modal-body">
					<button id="zprep-w-modal-close" class="zprep-w-modal-close" aria-label="<?php esc_attr_e( 'Close', 'zorderz' ); ?>">&times;</button>
					<div id="zprep-w-modal-content"></div>
				</div>
			</div>

		</div>
		<?php
		return (string) ob_get_clean();
	}
}
