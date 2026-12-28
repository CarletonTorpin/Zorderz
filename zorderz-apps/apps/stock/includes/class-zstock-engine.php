<?php
/**
 * Zorderz Stock — inventory engine.
 *
 * Stock summary, reorder needs, usage forecasting, the immutable ledger, BOM-driven consumption,
 * and reading a supplier's invoice, all by the catalog (ZSTOCK_Catalog, the Item Engine). Current stock is the SUM of the ledger; wp_zstock_stock caches it.
 *
 * Ai goes through the platform's one road for an app's question (ZDZ_LLM_Road): the site's Ai
 * router as soon as it is set up, else the model gateway; customer details are coded and the
 * month's budget counts on both.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_Engine {

	/* ================================================================
	 * LEDGER (source of truth) + cached stock state
	 * ================================================================ */

	/**
	 * Insert a ledger entry and set the cached current_stock from the ledger. The ledger is append-only, and every
	 * write goes through ZSTOCK_Orders::ledger_add(); this is the engine's way there.
	 *
	 * @param string $item_id   Item Engine item id.
	 * @param float  $quantity  Positive = stock in, negative = stock out.
	 * @param string $type      SUPPLIER_ORDER | JOB_CONSUMPTION | MANUAL_ADJUST | CYCLE_COUNT |
	 *                          WASTE | DAMAGE | RETURN | TRANSFER.
	 * @param string $ref_type  Reference kind (e.g. 'supplier_order', 'invoice').
	 * @param string $ref_id    Reference id.
	 * @param string $ref_label Human label.
	 * @param string $notes     Optional notes.
	 * @param int    $user_id   Actor (defaults to current user).
	 * @return int|false Insert id, or false.
	 */
	public static function add_ledger_entry( $item_id, $quantity, $type, $ref_type = '', $ref_id = '', $ref_label = '', $notes = '', $user_id = 0 ) {
		return ZSTOCK_Orders::ledger_add( (string) $item_id, (float) $quantity, (string) $type, (string) $ref_type, (string) $ref_id, (string) $ref_label, (string) $notes, (int) $user_id );
	}

	/** Recompute current_stock for an item from its full ledger history (ledger = truth). */
	public static function recalculate_stock( $item_id ) {
		global $wpdb;
		$ledger = ZSTOCK_DB::ledger_table();
		$sum    = (float) $wpdb->get_var(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier from constant.
				"SELECT COALESCE(SUM(quantity_change),0) FROM `{$ledger}` WHERE item_id = %s",
				(string) $item_id
			)
		);
		$tbl = ZSTOCK_DB::stock_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier from constant; values prepared.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO `{$tbl}` (item_id, current_stock, updated_at) VALUES (%s, %f, %s)
				 ON DUPLICATE KEY UPDATE current_stock = VALUES(current_stock), updated_at = VALUES(updated_at)",
				(string) $item_id,
				$sum,
				current_time( 'mysql' )
			)
		);
		return $sum;
	}

	/** Set both levels of an item: how many to keep (par) and when to order. null: the catalog's own number counts again. */
	public static function set_stock_policy( $item_id, $par, $reorder ) {
		return self::set_levels( (string) $item_id, array( 'par_level' => $par, 'reorder_point' => $reorder ) );
	}

	/**
	 * Set the levels that are named, and only those: two people who each change one do not undo each other's.
	 *
	 * @param array<string,float|null> $levels par_level and/or reorder_point; null takes the item's own number away, so
	 *                                         that the catalog's counts again.
	 */
	public static function set_levels( string $item_id, array $levels ): bool {
		global $wpdb;
		$tbl  = ZSTOCK_DB::stock_table();
		$cols = array( 'item_id', 'current_stock' );
		$vals = array( '%s', '0' );
		$args = array( $item_id );
		$set  = array();
		foreach ( array( 'par_level', 'reorder_point' ) as $col ) {
			if ( ! array_key_exists( $col, $levels ) ) {
				continue;
			}
			$cols[] = $col;
			$vals[] = null === $levels[ $col ] ? 'NULL' : '%f';
			$set[]  = "{$col} = VALUES({$col})";
			if ( null !== $levels[ $col ] ) {
				$args[] = (float) $levels[ $col ];
			}
		}
		if ( ! $set ) {
			return true;
		}
		$args[] = current_time( 'mysql' );
		$sql    = "INSERT INTO `{$tbl}` (" . implode( ', ', $cols ) . ', updated_at) VALUES (' . implode( ', ', $vals ) . ', %s) ON DUPLICATE KEY UPDATE ' . implode( ', ', $set ) . ', updated_at = VALUES(updated_at)';
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table is $wpdb->prefix plus a fixed name, the columns are the two literals above; every value is a placeholder.
		return false !== $wpdb->query( $wpdb->prepare( $sql, $args ) );
	}

	/** All cached stock-state rows keyed by item_id. */
	private static function stock_state() {
		global $wpdb;
		$tbl = ZSTOCK_DB::stock_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $tbl ) ) !== $tbl ) {
			return array();
		}
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifier from constant.
		foreach ( (array) $wpdb->get_results( "SELECT * FROM `{$tbl}`", ARRAY_A ) as $r ) {
			$out[ (string) $r['item_id'] ] = $r;
		}
		return $out;
	}

	/** One item as the lists show it (catalog and state merged); null when neither the catalog nor Stock knows it. */
	public static function item( string $item_id ): ?array {
		return ZSTOCK_Catalog::view( $item_id, self::state_of( $item_id ) );
	}

	/** The stock row of one item; empty when it has none. */
	private static function state_of( string $item_id ): array {
		global $wpdb;
		$tbl = ZSTOCK_DB::stock_table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table is $wpdb->prefix plus a fixed name; the id is a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `{$tbl}` WHERE item_id = %s", $item_id ), ARRAY_A );
		return is_array( $row ) ? $row : array();
	}

	/**
	 * The two levels of an item, each with where it comes from: `own` is the number set in Stock (null: none), `catalog`
	 * the one the catalog says, which counts while there is no own one.
	 *
	 * @return array{par:array{own:?float,catalog:float},reorder:array{own:?float,catalog:float}}
	 */
	public static function levels( string $item_id ): array {
		$row = self::state_of( $item_id );
		$cat = ZSTOCK_Catalog::view( $item_id ) ?? array();
		return array(
			'par'     => array( 'own' => isset( $row['par_level'] ) ? (float) $row['par_level'] : null, 'catalog' => (float) ( $cat['par_level'] ?? 0 ) ),
			'reorder' => array( 'own' => isset( $row['reorder_point'] ) ? (float) $row['reorder_point'] : null, 'catalog' => (float) ( $cat['reorder_point'] ?? 0 ) ),
		);
	}

	/**
	 * The last 100 changes of one item, newest first: when, what, how many, and (with $names) who, for which order or
	 * invoice, and the note.
	 */
	public static function item_log( string $item_id, bool $names = true ): array {
		global $wpdb;
		$ledger = ZSTOCK_DB::ledger_table();
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the tables are $wpdb's own names; the id is a placeholder.
				"SELECT l.id, l.transaction_type, l.quantity_change, l.reference_label, l.notes, l.created_at, u.display_name AS who FROM `{$ledger}` l
				 LEFT JOIN {$wpdb->users} u ON l.user_id = u.ID
				 WHERE l.item_id = %s ORDER BY l.created_at DESC, l.id DESC LIMIT 100",
				$item_id
			),
			ARRAY_A
		);
		$words  = self::change_words();
		$format = class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() . ' ' . ZDZ_Business_Profile::time_format() : 'Y-m-d H:i';
		$out    = array();
		foreach ( (array) $rows as $r ) {
			$one = array(
				'id'   => (int) $r['id'],
				'when' => (string) mysql2date( $format, (string) $r['created_at'] ),
				'what' => $words[ (string) $r['transaction_type'] ] ?? (string) $r['transaction_type'],
				'qty'  => (float) $r['quantity_change'],
			);
			if ( $names ) {
				$one += array( 'who' => (string) ( $r['who'] ?? '' ), 'label' => (string) $r['reference_label'], 'notes' => (string) ( $r['notes'] ?? '' ) );
			}
			$out[] = $one;
		}
		return $out;
	}

	/** What each kind of change is called on the screen. */
	public static function change_words(): array {
		return array(
			'SUPPLIER_ORDER'  => __( 'Received', 'zorderz' ),
			'JOB_CONSUMPTION' => __( 'Used on a job', 'zorderz' ),
			'MANUAL_ADJUST'   => __( 'Corrected', 'zorderz' ),
			'CYCLE_COUNT'     => __( 'Counted', 'zorderz' ),
			'WASTE'           => __( 'Waste', 'zorderz' ),
			'DAMAGE'          => __( 'Damaged', 'zorderz' ),
			'RETURN'          => __( 'Returned', 'zorderz' ),
			'TRANSFER'        => __( 'Moved', 'zorderz' ),
		);
	}

	/** Every tracked item as a display view (catalog + state merged). Neutral when empty. */
	public static function items() {
		$state = self::stock_state();
		$out   = array();
		foreach ( ZSTOCK_Catalog::stock_item_ids() as $id ) {
			$view = ZSTOCK_Catalog::view( $id, $state[ $id ] ?? array() );
			if ( $view ) {
				$out[] = $view;
			}
		}
		return $out;
	}

	/* ================================================================
	 * SUMMARY / REORDER / FORECAST
	 * ================================================================ */

	/**
	 * Status bucket for an item view. An item nobody has counted is `uncounted`: Stock does not know how many are
	 * there, so it never calls it low or out. PURE.
	 */
	public static function status_of( array $item ) {
		if ( empty( $item['counted'] ) ) {
			return 'uncounted';
		}
		$stock   = (float) $item['current_stock'];
		$reorder = (float) $item['reorder_point'];
		$par     = (float) $item['par_level'];
		if ( $stock <= 0 ) {
			return 'out';
		}
		if ( $stock <= $reorder ) {
			return 'critical';
		}
		if ( $stock <= $par ) {
			return 'low';
		}
		return 'good';
	}

	/**
	 * Dashboard summary payload. Empty catalog ⇒ zeros + empty lists (neutral, no crash).
	 * Field names are the contract the JS reads — do not rename without a parallel JS update.
	 */
	public static function get_stock_summary() {
		$items           = self::items();
		$low_stock_items = array();
		$low_count       = 0;
		$uncounted       = 0;
		$total_value     = 0.0;

		foreach ( $items as $item ) {
			$total_value += (float) $item['current_stock'] * (float) $item['unit_cost'];
			$status       = self::status_of( $item );
			if ( 'uncounted' === $status ) {
				$uncounted++;
				continue;
			}
			if ( 'good' !== $status ) {
				$low_count++;
				if ( count( $low_stock_items ) < 5 ) {
					$low_stock_items[] = $item;
				}
			}
		}

		global $wpdb;
		$orders_tbl     = ZSTOCK_DB::orders_table();
		$pending_orders = 0;
		$recent_orders  = array();
		$incoming       = array();
		// The shared device never sees orders that came from someone's mailbox.
		$with_email = ! ZSTOCK_Orders::is_kiosk( (int) get_current_user_id() );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $orders_tbl ) ) === $orders_tbl ) {
			$pending_orders = ZSTOCK_Orders::open_count( $with_email );
			$incoming       = ZSTOCK_Orders::incoming( 10, $with_email );
			$recent_orders  = $wpdb->get_results(
				"SELECT id, supplier_name, invoice_number, status, total_amount AS total, created_at
				 FROM `{$orders_tbl}`" . ( $with_email ? '' : " WHERE source <> 'email'" ) . ' ORDER BY created_at DESC LIMIT 5', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name; the optional WHERE is a literal; no input.
				ARRAY_A
			);
			if ( ! is_array( $recent_orders ) ) {
				$recent_orders = array();
			}
		}

		return array(
			'total_items'     => count( $items ),
			'low_stock_count' => $low_count,
			'uncounted_count' => $uncounted,
			'pending_orders'  => $pending_orders,
			'incoming'        => $incoming,
			'low_stock_items' => $low_stock_items,
			'recent_orders'   => $recent_orders,
			'all_items'       => $items,
			'total_value'     => round( $total_value, 2 ),
			'catalog_empty'   => ZSTOCK_Catalog::is_empty(),
		);
	}

	/** Items at or below their reorder point, with a recommended order quantity to reach par. */
	public static function calculate_reorder_needs() {
		$needs = array();
		foreach ( self::items() as $item ) {
			if ( 'uncounted' === self::status_of( $item ) || (float) $item['current_stock'] > (float) $item['reorder_point'] ) {
				continue; // an item nobody has counted is never called low
			}
			$order_qty     = max( 0, (float) $item['par_level'] - (float) $item['current_stock'] );
			$item['order_qty']      = $order_qty;
			$item['estimated_cost'] = round( $order_qty * (float) $item['unit_cost'], 2 );
			$item['urgency']        = (float) $item['current_stock'] <= 0 ? 'critical' : 'low';
			$needs[]                = $item;
		}
		return $needs;
	}

	/**
	 * Project usage forward from historical consumption (negative ledger entries).
	 *
	 * @param int $lookback_days
	 * @param int $forecast_days
	 */
	public static function forecast_usage( $lookback_days = 90, $forecast_days = 30 ) {
		global $wpdb;
		$ledger        = ZSTOCK_DB::ledger_table();
		$lookback_days = max( 1, (int) $lookback_days );
		$forecast_days = max( 1, (int) $forecast_days );
		$since         = wp_date( 'Y-m-d H:i:s', time() - ( $lookback_days * DAY_IN_SECONDS ) );   // created_at is the site's time

		$consumed = array();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $ledger ) ) === $ledger ) {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's name is $wpdb->prefix plus a fixed name; the day is a placeholder.
					"SELECT item_id, SUM(-1 * quantity_change) AS total FROM `{$ledger}`
					 WHERE ( quantity_change < 0 OR transaction_type = 'JOB_CONSUMPTION' ) AND created_at >= %s GROUP BY item_id",
					$since
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $r ) {
				$consumed[ (string) $r['item_id'] ] = max( 0.0, (float) $r['total'] );   // what an invoice gave back was not used
			}
		}

		$forecast = array();
		foreach ( self::items() as $item ) {
			$id              = $item['id'];
			$stock           = (float) $item['current_stock'];
			$total_consumed  = $consumed[ $id ] ?? 0.0;
			$avg_daily       = $total_consumed / $lookback_days;
			$projected_usage = $avg_daily * $forecast_days;
			$days_of_supply  = $avg_daily > 0 ? floor( $stock / $avg_daily ) : ( $stock > 0 ? 999 : 0 );
			$projected_stock = max( 0, $stock - $projected_usage );
			$recommended     = ( $projected_stock <= (float) $item['reorder_point'] )
				? max( 0, (float) $item['par_level'] - $projected_stock )
				: 0;

			$forecast[] = array(
				'item_id'           => $id,
				'name'              => $item['name'],
				'unit'              => $item['unit'],
				'current_stock'     => $stock,
				'avg_daily_usage'   => round( $avg_daily, 2 ),
				'forecasted_usage'  => round( $projected_usage, 2 ),
				'days_of_supply'    => $days_of_supply,
				'projected_stock'   => round( $projected_stock, 2 ),
				'recommended_order' => round( $recommended, 2 ),
				'estimated_cost'    => round( $recommended * (float) $item['unit_cost'], 2 ),
			);
		}
		usort(
			$forecast,
			function ( $a, $b ) {
				return $a['days_of_supply'] <=> $b['days_of_supply'];
			}
		);
		return array(
			'lookback_days' => $lookback_days,
			'forecast_days' => $forecast_days,
			'generated_at'  => current_time( 'mysql' ),
			'items'         => $forecast,
		);
	}

	/* ================================================================
	 * BOM-DRIVEN CONSUMPTION (billed jobs → stock deductions)
	 * ================================================================ */

	/** Take what paid invoices used off the shelf (ZSTOCK_Sweep: which ones, from when, and what a change does). */
	public static function run_consumption_sweep() {
		return ZSTOCK_Sweep::run();
	}

	/* ================================================================
	 * Ai: reading an invoice (ZDZ_LLM_Road)
	 * ================================================================ */

	/** What the road is told about who asks. */
	private static function ai_context() {
		return array(
			'caller'  => 'stock',
			'user_id' => (int) get_current_user_id(),
			'model'   => (string) zstock_default_model(),
		);
	}

	/** Can anything read a supplier's invoice here? */
	public static function ai_ready() {
		return class_exists( 'ZDZ_LLM_Road' ) && ZDZ_LLM_Road::ready( 'read_document', self::ai_context() );
	}

	/** Who answers Stock's questions, or what is missing, in words for the settings page. */
	public static function ai_words() {
		return class_exists( 'ZDZ_LLM_Road' ) ? ZDZ_LLM_Road::road_words( 'read_document', self::ai_context() ) : __( 'The Ai is not available on this site.', 'zorderz' );
	}

	/** The widest a picture goes to the Ai, in pixels, and the most it may weigh (bytes) before it is made smaller. */
	const PICTURE_WIDTH = 2000;
	const PICTURE_BYTES = 2097152;
	/** The largest file that is read at all. */
	const FILE_BYTES = 20971520;

	/**
	 * An uploaded invoice as a part of a question: its bytes for the site's own Ai, its address for a gateway that fetches it.
	 * null when the file cannot be read, or is of a kind the Ai does not take.
	 */
	public static function invoice_part( $file_path, $file_url ) {
		$path = (string) $file_path;
		if ( '' === $path ) {
			$up   = wp_upload_dir();
			$base = (string) ( $up['baseurl'] ?? '' );
			$path = '' !== $base && 0 === strpos( (string) $file_url, $base . '/' ) ? (string) $up['basedir'] . substr( (string) $file_url, strlen( $base ) ) : '';
		}
		if ( '' === $path || false !== strpos( $path, '..' ) || ! is_readable( $path ) || filesize( $path ) > self::FILE_BYTES ) {
			return null;
		}
		$raw  = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- this site's own upload, read once
		$mime = 0 === strpos( $raw, '%PDF' ) ? 'application/pdf' : (string) ( @getimagesizefromstring( $raw )['mime'] ?? '' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a file that is no picture gives false
		if ( 'application/pdf' === $mime ) {
			return array( 'type' => 'pdf', 'data' => base64_encode( $raw ), 'url' => (string) $file_url );
		}
		$takes = in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true );
		if ( ! $takes || strlen( $raw ) > self::PICTURE_BYTES ) {   // a phone's own format, or a picture larger than a page needs
			$editor = wp_get_image_editor( $path );
			if ( ! is_wp_error( $editor ) ) {
				$editor->resize( self::PICTURE_WIDTH, self::PICTURE_WIDTH );
				$saved = $editor->save( get_temp_dir() . 'zstock-' . bin2hex( random_bytes( 8 ) ) . '.jpg', 'image/jpeg' );
				if ( ! is_wp_error( $saved ) && ! empty( $saved['path'] ) && is_readable( $saved['path'] ) ) {
					$raw   = (string) file_get_contents( $saved['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- the copy made on the line above
					$mime  = 'image/jpeg';
					$takes = true;
					wp_delete_file( $saved['path'] );
				}
			}
		}
		return $takes ? array( 'type' => 'image', 'media_type' => $mime, 'data' => base64_encode( $raw ), 'url' => (string) $file_url ) : null;
	}

	/**
	 * Parse a supplier-invoice image or PDF into structured line items.
	 *
	 * @param string $file_url  The upload's address.
	 * @param string $file_path Where it is on disk ('' = worked out from the address).
	 * @return array parsed data or [ 'error' => ... ]
	 */
	public static function parse_supplier_invoice( $file_url, $file_path = '' ) {
		if ( ! class_exists( 'ZDZ_LLM_Road' ) ) {
			return array( 'error' => self::ai_words() );
		}
		$ctx  = self::ai_context();
		$part = self::invoice_part( $file_path, $file_url );
		if ( null === $part ) {
			if ( 'gateway' !== ZDZ_LLM_Road::road( 'read_document', $ctx ) ) {
				return array( 'error' => __( 'This file could not be read for the Ai. Save the invoice as a JPEG picture or a PDF and try again.', 'zorderz' ) );
			}
			$part = array( 'type' => 'image', 'url' => (string) $file_url );   // the gateway fetches it itself
		}
		$answer = ZDZ_LLM_Road::ask(
			'read_document',
			array(
				'system'     => self::invoice_parse_prompt(),
				'content'    => array(
					array( 'type' => 'text', 'text' => 'Parse this supplier invoice. Extract all line items, quantities, unit prices, and totals. Return structured JSON.', 'company' => true ),
					$part,
				),
				'json'       => true,
				'max_output' => 12000,
				'knobs'      => array( 'thinking_budget' => 8192 ),
			),
			$ctx
		);
		if ( is_wp_error( $answer ) ) {
			return array( 'error' => $answer->get_error_message() );
		}
		$parsed = ZDZ_Core_LLM::parse_json( (string) $answer['text'] );
		if ( ! $parsed ) {
			return array( 'error' => __( 'Could not extract structured data from the invoice.', 'zorderz' ) );
		}
		return array(
			'supplier_name'  => sanitize_text_field( $parsed['supplier_name'] ?? $parsed['supplier'] ?? '' ),
			'invoice_number' => sanitize_text_field( $parsed['invoice_number'] ?? '' ),
			'invoice_date'   => sanitize_text_field( $parsed['invoice_date'] ?? $parsed['date'] ?? '' ),
			'line_items'     => self::sanitize_parsed_items( $parsed['line_items'] ?? $parsed['items'] ?? array() ),
			'subtotal'       => (float) ( $parsed['subtotal'] ?? 0 ),
			'tax'            => (float) ( $parsed['tax'] ?? 0 ),
			'total'          => (float) ( $parsed['total'] ?? 0 ),
		);
	}

	private static function sanitize_parsed_items( $items ) {
		if ( ! is_array( $items ) ) {
			return array();
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$out[] = array(
				'sku'         => sanitize_text_field( $item['sku'] ?? '' ),
				'description' => sanitize_text_field( $item['description'] ?? '' ),
				'quantity'    => (float) ( $item['quantity'] ?? 0 ),
				'unit'        => sanitize_text_field( $item['unit'] ?? 'each' ),
				'unit_price'  => (float) ( $item['unit_price'] ?? 0 ),
				'total'       => (float) ( $item['total'] ?? 0 ),
			);
		}
		return $out;
	}

	/** What the Ai is told to do with an invoice. */
	private static function invoice_parse_prompt() {
		$who = zstock_business_descriptor();
		return "You are an invoice-parsing assistant for {$who}.\n\n"
			. "You will receive an image of a supplier invoice (a materials purchase). Extract every line into structured JSON.\n\n"
			. "Return ONLY a JSON code block of the form:\n"
			. "```json\n{\n  \"supplier_name\": \"\",\n  \"invoice_number\": \"\",\n  \"invoice_date\": \"YYYY-MM-DD\",\n"
			. "  \"line_items\": [ { \"sku\": \"\", \"description\": \"\", \"quantity\": 0, \"unit\": \"each\", \"unit_price\": 0, \"total\": 0 } ],\n"
			. "  \"subtotal\": 0, \"tax\": 0, \"total\": 0\n}\n```\n\n"
			. "Rules:\n"
			. "1. Extract EVERY line item — do not skip any.\n"
			. "2. Include a SKU when visible, otherwise \"\".\n"
			. "3. Quantities and prices must be numeric (decimal, the site currency assumed).\n"
			. "4. Unit should be one of: each, box, roll, ft, sqft, lb, gal, m, sqm, kg, l — or the unit shown.\n"
			. "5. If the invoice is partly illegible, include what you can read.\n"
			. "6. Do NOT include shipping/freight as a line item.\n";
	}

	/** Match parsed supplier lines to catalog items (matched + unmatched). */
	public static function match_line_items( array $parsed_items ) {
		$matched   = array();
		$unmatched = array();
		foreach ( $parsed_items as $parsed ) {
			$id = ZSTOCK_Catalog::match_supplier_line( (array) $parsed );
			if ( '' !== $id ) {
				$item      = ZSTOCK_Catalog::view( $id );
				$matched[] = array_merge(
					(array) $parsed,
					array(
						'item_id'      => $id,
						'matched_name' => $item['name'] ?? $id,
					)
				);
			} else {
				$unmatched[] = (array) $parsed;
			}
		}
		return array( 'matched' => $matched, 'unmatched' => $unmatched );
	}
}
