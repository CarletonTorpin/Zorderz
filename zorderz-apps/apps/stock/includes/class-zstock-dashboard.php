<?php
/**
 * Zorderz Stock — admin dashboard page + AJAX endpoints.
 *
 * Every request asks whether the person may open Stock (ZDZ_Plugin_API::user_can_access_app()). The
 * plain `zdz_access_app` capability is not enough: every role has it, the shared device's too.
 *
 * Every answer goes out through answer(), which takes what things cost out of it for whoever may not see that
 * (ZSTOCK_Access). A new door answers the same way.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_Dashboard {

	/** Canonical app-access gate. */
	public static function user_can_access() {
		$uid = get_current_user_id();
		if ( ! $uid ) {
			return false;
		}
		if ( is_callable( array( 'ZDZ_Plugin_API', 'user_can_access_app' ) ) ) {
			return ZDZ_Plugin_API::user_can_access_app( $uid, ZSTOCK_APP_ID );
		}
		// A theme without that helper.
		return current_user_can( 'manage_options' ) || current_user_can( 'zdz_access_app' );
	}

	public static function init() {
		// Priority 11: the menu it belongs under (zstock-settings, ZSTOCK_Admin at 10) has to be
		// there first, or WordPress refuses the page.
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ), 11 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );

		$actions = array(
			'zstock_get_stock_summary' => 'ajax_get_stock_summary',
			'zstock_get_item_detail'   => 'ajax_get_item_detail',
			'zstock_upload_invoice'    => 'ajax_upload_invoice',
			'zstock_approve_order'     => 'ajax_approve_order',
			'zstock_reject_order'      => 'ajax_reject_order',
			'zstock_manual_adjust'     => 'ajax_manual_adjust',
			'zstock_get_orders'        => 'ajax_get_orders',
			'zstock_sync_consumption'  => 'ajax_sync_consumption',
			'zstock_set_policy'        => 'ajax_set_policy',
			'zstock_get_low_stock'     => 'ajax_get_low_stock',
			'zstock_get_forecast'      => 'ajax_get_forecast',
			'zstock_get_incoming'      => 'ajax_get_incoming',
			'zstock_new_order'         => 'ajax_new_order',
			'zstock_receive_order'     => 'ajax_receive_order',
			'zstock_close_rest'        => 'ajax_close_rest',
			'zstock_close_nothing'     => 'ajax_close_nothing',
			'zstock_count_item'        => 'ajax_count_item',
			'zstock_look_in_email'     => 'ajax_look_in_email',
			'zstock_get_suppliers'     => 'ajax_get_suppliers',
			'zstock_save_suppliers'    => 'ajax_save_suppliers',
		);
		foreach ( $actions as $hook => $method ) {
			add_action( 'wp_ajax_' . $hook, array( __CLASS__, $method ) );
		}
	}

	/**
	 * Shared preamble for every endpoint: verify nonce + real app-access. A write ($write) is also refused on the
	 * shared device, whatever its app grants: a device is never the person who received or counted something.
	 */
	private static function guard( bool $write = false ) {
		check_ajax_referer( ZSTOCK_NONCE, 'nonce' );
		if ( ! self::user_can_access() ) {
			wp_send_json_error( array( 'message' => __( 'Not available to this account.', 'zorderz' ) ) );
		}
		if ( $write && ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() ) ) {
			wp_send_json_error( array( 'message' => __( 'Stock cannot be changed from the shared device.', 'zorderz' ) ) );
		}
	}

	/** Who keeps the supplier list (it decides whose mail reaches Stock): ZSTOCK_Access. */
	public static function can_manage_suppliers(): bool {
		return ZSTOCK_Access::keeps_suppliers( (int) get_current_user_id() );
	}

	/** Send an answer, without costs, totals, and values for whoever may not see them. */
	private static function answer( $data ) {
		wp_send_json_success( ZSTOCK_Access::for_person( $data, (int) get_current_user_id() ) );
	}

	/** A posted number, or null when it is missing or is no number: "abc" is not a count of 0. Call after guard(). */
	private static function posted_number( string $key ): ?float {
		$v = isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- every door checks its nonce in self::guard() before it reads a number.
		return is_numeric( $v ) && is_finite( (float) $v ) ? (float) $v : null;
	}

	/* ================================================================
	 * Admin page
	 * ================================================================ */

	public static function register_admin_page() {
		add_submenu_page(
			'zstock-settings',
			__( 'Stock Dashboard', 'zorderz' ),
			__( 'Dashboard', 'zorderz' ),
			'read', // 'read' so custom roles can reach it; the real gate is user_can_access().
			'zstock-dashboard',
			array( __CLASS__, 'render_dashboard' )
		);
	}

	public static function enqueue_admin_assets( $hook ) {
		if ( false === strpos( (string) $hook, 'zstock-dashboard' ) ) {
			return;
		}
		wp_enqueue_style( 'zstock-dashboard-css', ZSTOCK_URL . 'assets/css/dashboard.css', array(), zstock_asset_ver( 'assets/css/dashboard.css' ) );
		wp_enqueue_script( 'zstock-dashboard-js', ZSTOCK_URL . 'assets/js/dashboard.js', array(), zstock_asset_ver( 'assets/js/dashboard.js' ), true );
		wp_localize_script(
			'zstock-dashboard-js',
			'zstockData',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( ZSTOCK_NONCE ),
				'canWrite' => ! ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() ),
				'money'    => class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_marks' ) ? ZDZ_Business_Profile::money_marks() : null,   // this page has no kit
			)
		);
	}

	public static function render_dashboard() {
		if ( ! self::user_can_access() ) {
			wp_die( esc_html__( 'You do not have access to this app.', 'zorderz' ) );
		}
		$is_mobile = isset( $_GET['zdz_mobile'] ) && '1' === $_GET['zdz_mobile']; // phpcs:ignore WordPress.Security.NonceVerification
		if ( $is_mobile ) {
			echo '<style>#wpadminbar,#adminmenuwrap,#adminmenuback,#wpfooter,.update-nag,.notice{display:none!important;}#wpcontent{margin-left:0!important;padding-top:0!important;}html{margin-top:0!important;}</style>';
		}
		echo '<div class="wrap zstock-wrap"><h1>' . esc_html__( 'Stock', 'zorderz' ) . '</h1>';
		echo '<div id="zstock-dashboard-root"><p class="description">' . esc_html__( 'Loading stock dashboard…', 'zorderz' ) . '</p></div></div>';
	}

	/* ================================================================
	 * AJAX endpoints (all gated)
	 * ================================================================ */

	public static function ajax_get_stock_summary() {
		self::guard();
		self::answer( ZSTOCK_Engine::get_stock_summary() );
	}

	public static function ajax_get_low_stock() {
		self::guard();
		$needs = ZSTOCK_Engine::calculate_reorder_needs();
		self::answer( array( 'items' => $needs, 'count' => count( $needs ) ) );
	}

	public static function ajax_get_forecast() {
		self::guard();
		$lookback = max( 7, min( 365, absint( $_POST['lookback_days'] ?? 90 ) ) );
		$forecast = max( 7, min( 180, absint( $_POST['forecast_days'] ?? 30 ) ) );
		self::answer( ZSTOCK_Engine::forecast_usage( $lookback, $forecast ) );
	}

	/** One item: what the lists say of it, its two levels, and its last 100 changes (on the shared device without names and orders). */
	public static function ajax_get_item_detail() {
		self::guard();
		$item_id = sanitize_text_field( wp_unslash( $_POST['item_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		if ( '' === $item_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid item id.', 'zorderz' ) ) );
		}
		$item = ZSTOCK_Engine::item( $item_id );
		if ( ! $item ) {
			wp_send_json_error( array( 'message' => __( 'That item is not in the stock list.', 'zorderz' ) ) );
		}
		self::answer(
			array(
				'item'   => $item,
				'levels' => ZSTOCK_Engine::levels( $item_id ),
				'log'    => ZSTOCK_Engine::item_log( $item_id, ! ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() ) ),
			)
		);
	}

	/** Waste, damage, a return, a move, or a correction; also a count, for a caller that posts one here. */
	public static function ajax_manual_adjust() {
		self::guard( true );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		$item_id = sanitize_text_field( wp_unslash( $_POST['item_id'] ?? '' ) );
		$type    = sanitize_text_field( wp_unslash( $_POST['adjustment_type'] ?? $_POST['type'] ?? 'MANUAL_ADJUST' ) );
		$notes   = sanitize_text_field( wp_unslash( $_POST['notes'] ?? '' ) );
		$key     = sanitize_key( wp_unslash( $_POST['form_key'] ?? '' ) );
		$counted = isset( $_POST['new_quantity'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$uid = (int) get_current_user_id();
		if ( '' === $item_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid item id.', 'zorderz' ) ) );
		}
		if ( $counted || in_array( $type, array( 'CYCLE_COUNT', 'MANUAL_ADJUSTMENT' ), true ) ) {
			self::save_count( $item_id, $counted ? self::posted_number( 'new_quantity' ) : self::posted_number( 'quantity' ), $uid, $notes );
			return;
		}
		$r = ZSTOCK_Orders::adjust_item( $item_id, (float) self::posted_number( 'quantity' ), $type, $uid, $notes, $key );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ) ) );
		}
		if ( empty( $r['again'] ) ) {
			self::audit( 'stock_adjusted', $type . ' for ' . $item_id . ': qty=' . $r['delta'] );
		}
		self::answer( array( 'ledger_id' => $r['ledger_id'], 'item_id' => $item_id, 'new_stock' => $r['new_stock'], 'adjustment' => $r['delta'] ) );
	}

	/** Write a count and answer. No number is no count. */
	private static function save_count( string $item_id, ?float $count, int $uid, string $notes ) {
		$r = null === $count
			? array( 'ok' => false, 'message' => __( 'Enter how many are there: 0 or more.', 'zorderz' ) )
			: ZSTOCK_Orders::count_item( $item_id, $count, $uid, $notes );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? __( 'The count could not be saved.', 'zorderz' ) ) ) );
		}
		self::audit( 'stock_counted', $item_id . ': ' . $r['new_stock'] );
		self::answer( $r + array( 'item_id' => $item_id, 'adjustment' => $r['delta'] ) );
	}

	/**
	 * How many of an item to keep, and when to order more. Only the level that is posted changes; an empty one goes back to
	 * what the catalog says.
	 */
	public static function ajax_set_policy() {
		self::guard( true );
		$item_id = sanitize_text_field( wp_unslash( $_POST['item_id'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		if ( ! ZSTOCK_Orders::item_exists( $item_id ) ) {
			wp_send_json_error( array( 'message' => __( 'That item is not in the stock list.', 'zorderz' ) ) );
		}
		$levels = array();
		foreach ( array( 'par_level', 'reorder_point' ) as $k ) {
			if ( ! isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
				continue;
			}
			$n = self::posted_number( $k );
			if ( null === $n && '' !== trim( sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) ) || null !== $n && ( $n < 0 || $n > ZSTOCK_Orders::MAX_QTY ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
				wp_send_json_error( array( 'message' => __( 'A level is a number: 0 or more.', 'zorderz' ) ) );
			}
			$levels[ $k ] = $n;
		}
		if ( ! $levels ) {
			wp_send_json_error( array( 'message' => __( 'No change to record.', 'zorderz' ) ) );
		}
		if ( ! ZSTOCK_Engine::set_levels( $item_id, $levels ) ) {
			wp_send_json_error( array( 'message' => __( 'The levels could not be saved. Nothing changed.', 'zorderz' ) ) );
		}
		$said = array();
		foreach ( $levels as $k => $n ) {
			$said[] = ( 'par_level' === $k ? 'par=' : 'reorder=' ) . ( null === $n ? 'catalog' : $n );
		}
		self::audit( 'policy_set', $item_id . ': ' . implode( ', ', $said ) );
		self::answer( array( 'item' => ZSTOCK_Engine::item( $item_id ), 'levels' => ZSTOCK_Engine::levels( $item_id ) ) );
	}

	public static function ajax_upload_invoice() {
		self::guard( true );
		if ( empty( $_FILES['invoice_file'] ) && empty( $_FILES['invoice'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No invoice file uploaded.', 'zorderz' ) ) );
		}
		$file = ! empty( $_FILES['invoice_file'] ) ? $_FILES['invoice_file'] : $_FILES['invoice']; // phpcs:ignore

		require_once ABSPATH . 'wp-admin/includes/file.php';
		$upload = wp_handle_upload(
			$file,
			zdz_team_file_overrides( array(   // a supplier's invoice: under a name nobody can guess
				'mimes' => array(
					'jpg|jpeg' => 'image/jpeg',
					'png'      => 'image/png',
					'webp'     => 'image/webp',
					'heic'     => 'image/heic',
					'gif'      => 'image/gif',
					'pdf'      => 'application/pdf',
				),
			) )
		);
		if ( isset( $upload['error'] ) ) {
			wp_send_json_error( array( 'message' => 'Upload failed: ' . $upload['error'] ) );
		}
		$file_url = $upload['url'];

		$parsed = ZSTOCK_Engine::parse_supplier_invoice( $file_url, (string) ( $upload['file'] ?? '' ) );
		if ( isset( $parsed['error'] ) ) {
			wp_send_json_error( array( 'message' => $parsed['error'] ) );
		}
		$match = ZSTOCK_Engine::match_line_items( $parsed['line_items'] );

		global $wpdb;
		$supplier = sanitize_text_field( $parsed['supplier_name'] );
		if ( '' === $supplier ) {
			$supplier = (string) get_option( 'zstock_default_supplier_name', __( 'Unknown Supplier', 'zorderz' ) );
		}
		$wpdb->insert(
			ZSTOCK_DB::orders_table(),
			array(
				'supplier_name'  => $supplier,
				'invoice_number' => sanitize_text_field( $parsed['invoice_number'] ),
				'invoice_date'   => self::safe_date( $parsed['invoice_date'] ),
				'subtotal'       => (float) $parsed['subtotal'],
				'tax'            => (float) $parsed['tax'],
				'total_amount'   => (float) $parsed['total'],
				'status'         => 'incoming', // waits under Incoming until a person taps Received
				'source'         => 'upload',
				'file_url'       => esc_url_raw( $file_url ),
				'created_by'     => get_current_user_id(),
				'created_at'     => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%f', '%f', '%f', '%s', '%s', '%s', '%d', '%s' )
		);
		$order_id = (int) $wpdb->insert_id;
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Failed to create draft order.', 'zorderz' ) ) );
		}

		$all = array_merge( $match['matched'], $match['unmatched'] );
		foreach ( $all as $line ) {
			$wpdb->insert(
				ZSTOCK_DB::order_items_table(),
				array(
					'order_id'             => $order_id,
					'item_id'              => (string) ( $line['item_id'] ?? '' ),
					'sku'                  => sanitize_text_field( $line['sku'] ?? '' ),
					'supplier_description' => sanitize_text_field( $line['description'] ?? '' ),
					'quantity'             => (float) ( $line['quantity'] ?? 0 ),
					'unit'                 => sanitize_text_field( $line['unit'] ?? 'each' ),
					'unit_price'           => (float) ( $line['unit_price'] ?? 0 ),
					'total'                => (float) ( $line['total'] ?? 0 ),
					'matched'              => ! empty( $line['item_id'] ) ? 1 : 0,
					'created_at'           => current_time( 'mysql' ),
				),
				array( '%d', '%s', '%s', '%s', '%f', '%s', '%f', '%f', '%d', '%s' )
			);
		}
		self::audit( 'invoice_uploaded', 'Uploaded invoice from ' . $supplier . ', ' . count( $all ) . ' lines' );

		// Shape parsed lines for the review UI (name/qty/unit/cost/confidence).
		$review = array();
		foreach ( $all as $line ) {
			$review[] = array(
				'name'       => $line['matched_name'] ?? $line['description'] ?? __( 'Unknown', 'zorderz' ),
				'quantity'   => (float) ( $line['quantity'] ?? 0 ),
				'unit'       => $line['unit'] ?? 'each',
				'unit_cost'  => (float) ( $line['unit_price'] ?? 0 ),
				'confidence' => ! empty( $line['item_id'] ) ? 'HIGH' : 'LOW',
			);
		}
		self::answer(
			array(
				'order_id'      => $order_id,
				'supplier_name' => $supplier,
				'items'         => $review,
				'matched_count' => count( $match['matched'] ),
			)
		);
	}

	/**
	 * "Approve" an uploaded order: a person's Received tap for every matched line at the quantity still to come.
	 * The same one write path as Received (one receipt, claimed in a transaction). Reject posts reject=1 here.
	 */
	public static function ajax_approve_order() {
		self::guard( true );
		if ( ! empty( $_POST['reject'] ) ) {
			self::reject_order();
			return;
		}
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$order    = ZSTOCK_Orders::get( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'zorderz' ) ) );
		}
		$picks = array();
		foreach ( ZSTOCK_Orders::public_order( $order )['lines'] as $l ) {
			if ( '' !== $l['item_id'] && $l['remaining'] > 0 ) {
				$picks[ $l['id'] ] = array( 'item_id' => $l['item_id'], 'qty' => $l['remaining'] );
			}
		}
		$r = ZSTOCK_Orders::receive( $order_id, $picks, (int) get_current_user_id(), false, (int) $order['receipts'] );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? __( 'Approve failed.', 'zorderz' ) ) ) );
		}
		self::audit( 'order_received', 'Order #' . $order_id . ' (' . (int) $r['lines'] . ' lines)' );
		self::answer( array( 'order_id' => $order_id, 'items_committed' => (int) $r['lines'] ) );
	}

	public static function ajax_reject_order() {
		self::guard( true );
		self::reject_order();
	}

	/** Not ours / not coming: an order nothing has come for closes without touching stock. */
	private static function reject_order() {
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$reason   = sanitize_text_field( wp_unslash( $_POST['reason'] ?? '' ) );
		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order id.', 'zorderz' ) ) );
		}
		$r = ZSTOCK_Orders::reject( $order_id, '' !== $reason ? $reason : 'Not ours', (int) get_current_user_id() );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ), 'already' => ! empty( $r['already'] ) ) );
		}
		self::audit( 'order_rejected', 'Order #' . $order_id . ( $reason ? ': ' . $reason : '' ) );
		self::answer( array( 'order_id' => $order_id ) );
	}

	/* ── Incoming ─────────────────────────────────────────────────────── */

	public static function ajax_get_incoming() {
		self::guard();
		$with_email = ! ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() );
		$items      = array();
		foreach ( ZSTOCK_Engine::items() as $it ) {
			$items[] = array( 'id' => $it['id'], 'name' => $it['name'], 'unit' => $it['unit'], 'units' => $it['units'] ?? $it['unit'] );
		}
		self::answer(
			array(
				'orders'    => ZSTOCK_Orders::incoming( 20, $with_email ),
				'items'     => $items,
				'suppliers' => array_column( ZSTOCK_Suppliers::all(), 'name' ),
				'email'     => function_exists( 'has_filter' ) && (bool) has_filter( 'zib_supplier_scan' ),
				'admin'     => self::can_manage_suppliers(),
			)
		);
	}

	/** New order by hand: lines = JSON [ { description, qty, unit?, item_id? } ]; form_key makes a retry one order. */
	public static function ajax_new_order() {
		self::guard( true );
		$lines = json_decode( (string) wp_unslash( $_POST['lines'] ?? '[]' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in self::guard( true ) above; every decoded line is validated and sanitized in ZSTOCK_Orders::create_incoming().
		$r     = ZSTOCK_Orders::create_incoming(
			array(
				'supplier' => sanitize_text_field( wp_unslash( $_POST['supplier'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
				'ref'      => sanitize_text_field( wp_unslash( $_POST['ref'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
				'date'     => sanitize_text_field( wp_unslash( $_POST['date'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
				'notes'    => sanitize_text_field( wp_unslash( $_POST['notes'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
				'source'   => 'manual',
				'form_key' => sanitize_key( wp_unslash( $_POST['form_key'] ?? '' ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
				'lines'    => is_array( $lines ) ? $lines : array(),
			),
			(int) get_current_user_id()
		);
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ), 'duplicate' => ! empty( $r['duplicate'] ), 'order_id' => (int) ( $r['order_id'] ?? 0 ) ) );
		}
		self::audit( 'order_created', 'Order #' . (int) $r['order_id'] . ' by hand' );
		self::answer( array( 'order_id' => (int) $r['order_id'] ) );
	}

	/**
	 * Received: picks = JSON { line_id: { item_id, qty } }; extra = JSON [ { item_id, qty } ]; more = 1 keeps the order
	 * open as Part came; seen = how many receipts the person's screen showed.
	 */
	public static function ajax_receive_order() {
		self::guard( true );
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$picks    = json_decode( (string) wp_unslash( $_POST['picks'] ?? '{}' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in self::guard( true ) above; line ids are cast and each pick is checked against the order and the stock list in ZSTOCK_Orders::receive().
		$extra    = json_decode( (string) wp_unslash( $_POST['extra'] ?? '[]' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked in self::guard( true ) above; each extra item is checked against the stock list and its quantity bounded in ZSTOCK_Orders::receive().
		$seen     = isset( $_POST['seen'] ) && '' !== $_POST['seen'] ? (int) $_POST['seen'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		$r        = ZSTOCK_Orders::receive( $order_id, is_array( $picks ) ? $picks : array(), (int) get_current_user_id(), ! empty( $_POST['more'] ), $seen, is_array( $extra ) ? $extra : array() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ), 'already' => ! empty( $r['already'] ) ) );
		}
		self::audit( 'order_received', 'Order #' . $order_id . ' (' . (int) $r['lines'] . ' lines, ' . $r['status'] . ')' );
		self::answer( $r );
	}

	/** Part came, nothing more is coming: close it. */
	public static function ajax_close_rest() {
		self::guard( true );
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$seen     = isset( $_POST['seen'] ) && '' !== $_POST['seen'] ? (int) $_POST['seen'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		$r        = ZSTOCK_Orders::close_rest( $order_id, (int) get_current_user_id(), $seen );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ), 'already' => ! empty( $r['already'] ) ) );
		}
		self::audit( 'order_closed', 'Order #' . $order_id . ': nothing more coming' );
		self::answer( $r );
	}

	/** It came, but nothing in it goes into stock. */
	public static function ajax_close_nothing() {
		self::guard( true );
		$order_id = absint( $_POST['order_id'] ?? 0 );
		$r        = ZSTOCK_Orders::close_nothing( $order_id, (int) get_current_user_id() );
		if ( empty( $r['ok'] ) ) {
			wp_send_json_error( array( 'message' => (string) ( $r['message'] ?? '' ), 'already' => ! empty( $r['already'] ) ) );
		}
		self::audit( 'order_closed', 'Order #' . $order_id . ': came, nothing for stock' );
		self::answer( $r );
	}

	/** A count: the number on the shelf (0 is a count). */
	public static function ajax_count_item() {
		self::guard( true );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce, app access and the shared-device refusal checked in self::guard( true ) above.
		$item_id = sanitize_text_field( wp_unslash( $_POST['item_id'] ?? '' ) );
		$notes   = sanitize_text_field( wp_unslash( $_POST['notes'] ?? '' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		self::save_count( $item_id, self::posted_number( 'count' ), (int) get_current_user_id(), $notes );
	}

	/**
	 * "Look in my email": the person's OWN mailbox, last 30 days, through the Email app's owner-scoped scan. One look a
	 * minute for each person: every look opens up to 200 messages. A look that could not be made does not count.
	 */
	public static function ajax_look_in_email() {
		self::guard( true );
		$uid  = (int) get_current_user_id();
		$wait = 'zstock_scan_' . $uid;
		if ( get_transient( $wait ) ) {
			wp_send_json_error( array( 'message' => __( 'You just looked. Try again in a minute.', 'zorderz' ) ) );
		}
		$res = apply_filters( 'zib_supplier_scan', null, $uid, 30 );
		if ( null === $res ) {
			wp_send_json_error( array( 'message' => __( 'Email is not available here.', 'zorderz' ) ) );
		}
		if ( empty( $res['ok'] ) ) {
			$why = array(
				'no-suppliers'           => __( 'No suppliers are listed yet. An admin adds them under Stock → Suppliers.', 'zorderz' ),
				'no-mailbox'             => __( 'Connect your mailbox in Email first.', 'zorderz' ),
				'mode-excludes-external' => __( 'Your Email keeps only mail between colleagues, so supplier mail is not there. Change it in Email.', 'zorderz' ),
			);
			$reason = (string) ( $res['reason'] ?? '' );
			wp_send_json_error( array( 'message' => $why[ $reason ] ?? __( 'Your email could not be read just now.', 'zorderz' ) ) );
		}
		set_transient( $wait, 1, MINUTE_IN_SECONDS );
		self::audit( 'supplier_scan', 'created=' . (int) $res['created'] . ', already=' . (int) $res['already'] );
		self::answer( array_intersect_key( (array) $res, array_flip( array( 'scanned', 'created', 'already', 'skipped', 'why' ) ) ) + array( 'message' => ZSTOCK_Suppliers::scan_words( (array) $res ) ) );
	}

	/* ── Suppliers ────────────────────────────────────────────────────── */

	public static function ajax_get_suppliers() {
		self::guard();
		if ( ! self::can_manage_suppliers() ) {
			wp_send_json_error( array( 'message' => __( 'The supplier list is not for this account.', 'zorderz' ) ) );
		}
		self::answer( array( 'suppliers' => ZSTOCK_Suppliers::all(), 'stamp' => ZSTOCK_Suppliers::stamp() ) );
	}

	/**
	 * Save the whole list. rows = JSON [ { name, match } ]; seen = the mark of the list the person started from. A row that
	 * cannot be taken stops the save and is named, so nothing disappears unsaid. Every address added or removed is audited.
	 */
	public static function ajax_save_suppliers() {
		self::guard( true );
		if ( ! self::can_manage_suppliers() ) {
			wp_send_json_error( array( 'message' => __( 'The supplier list is not for this account.', 'zorderz' ) ) );
		}
		$rows = json_decode( (string) wp_unslash( $_POST['rows'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce and the right to keep the list checked above; the decoded rows are checked in ZSTOCK_Suppliers::trouble() and cleaned in ::clean() before saving.
		$seen = sanitize_key( wp_unslash( $_POST['seen'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- as above.
		if ( ! is_array( $rows ) ) {
			wp_send_json_error( array( 'message' => __( 'The list could not be read. Nothing was saved.', 'zorderz' ) ) );
		}
		$why = ZSTOCK_Suppliers::trouble( array_values( $rows ) );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'message' => $why ) );
		}
		if ( ! ZSTOCK_Orders::lock( 'suppliers' ) ) {
			wp_send_json_error( array( 'message' => __( 'Someone else is saving the list. Try again in a moment.', 'zorderz' ) ) );
		}
		$changed = '' !== $seen && $seen !== ZSTOCK_Suppliers::stamp();
		$done    = $changed ? null : ZSTOCK_Suppliers::save( array_values( $rows ) );
		ZSTOCK_Orders::unlock( 'suppliers' );
		if ( null === $done ) {
			wp_send_json_error( array( 'message' => __( 'Somebody changed the list while you had it open, so nothing was saved. Note what you changed, close the list, and open it again.', 'zorderz' ) ) );
		}
		list( $saved, $added, $removed ) = $done;
		foreach ( $added as $m ) {
			self::audit( 'supplier_added', $m );
		}
		foreach ( $removed as $m ) {
			self::audit( 'supplier_removed', $m );
		}
		self::answer( array( 'suppliers' => $saved, 'stamp' => ZSTOCK_Suppliers::stamp(), 'message' => __( 'Saved. Mail from these senders can now add orders.', 'zorderz' ) ) );
	}

	/** The orders, newest first: no file, no raw reading; the shared device never sees one that came from somebody's mailbox. */
	public static function ajax_get_orders() {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce and app access checked in self::guard() above.
		$status = sanitize_text_field( wp_unslash( $_POST['status'] ?? '' ) );
		$limit  = max( 1, min( 200, absint( $_POST['limit'] ?? 50 ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$mail = ! ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() );
		global $wpdb;
		$orders = ZSTOCK_DB::orders_table();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a fixed name; the values are placeholders.
				"SELECT id, supplier_name, invoice_number, invoice_date, total_amount AS total, status, source, created_at, received_at, received_by FROM `{$orders}`
				 WHERE ( %s = '' OR status = %s ) AND ( %d = 1 OR source <> 'email' ) ORDER BY created_at DESC, id DESC LIMIT %d",
				$status,
				$status,
				$mail ? 1 : 0,
				$limit
			),
			ARRAY_A
		);
		self::answer( is_array( $rows ) ? $rows : array() );
	}

	public static function ajax_sync_consumption() {
		self::guard( true );
		$res = ZSTOCK_Engine::run_consumption_sweep();
		if ( '' !== $res['error'] ) {
			wp_send_json_error( array( 'message' => $res['error'] ) );
		}
		self::audit( 'consumption_sync', $res['invoices_processed'] . ' invoices, ' . $res['invoices_corrected'] . ' corrected, ' . $res['items_consumed'] . ' stock changes' );
		$res['synced_count'] = $res['items_consumed'];
		self::answer( $res );
	}

	/* ================================================================
	 * Helpers
	 * ================================================================ */

	/** A date the Ai read as Y-m-d, or null (never a bad DATE literal). */
	private static function safe_date( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return null;
		}
		$ts = strtotime( $raw );
		return $ts ? gmdate( 'Y-m-d', $ts ) : null;
	}

	/** Audit-log through the theme dashboard log when available (nothing silent). */
	private static function audit( $action, $detail ) {
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( get_current_user_id(), $action, $detail, ZSTOCK_APP_ID );
		} else {
			zstock_log( $action . ': ' . $detail );
		}
	}
}
