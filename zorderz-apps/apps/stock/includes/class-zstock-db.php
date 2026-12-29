<?php
/**
 * Zorderz Stock — database schema.
 *
 * Five tables:
 *   wp_zstock_ledger          immutable inventory event log (source of truth for current stock).
 *   wp_zstock_stock           per-item live state: current_stock (always the SUM of the ledger),
 *                             optional par/reorder overrides, and counted_at (the first count).
 *                             Keyed by the Item Engine item id (VARCHAR).
 *   wp_zstock_supplier_orders supplier orders: incoming → received (a person's tap) / partial /
 *                             rejected ("Not ours"); by hand, from an uploaded invoice, or from
 *                             supplier order mail.
 *   wp_zstock_order_items     an order's lines, with how many have been received so far.
 *   wp_zstock_sync_log        one row for each billed invoice the consumption sweep has counted, with a key of its lines
 *                             (ZSTOCK_Sweep).
 *
 * The items themselves, and what each is made of, are the Item Engine's (ZSTOCK_Catalog); an item
 * is known here by its id there.
 *
 * @package Zorderz\Stock
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSTOCK_DB {

	const DB_VERSION_OPTION = 'zstock_db_version';
	/** The schema's own version: bumped whenever a column is added, so an existing install gets it. */
	const DB_VERSION        = '1.5.0';

	public static function ledger_table() {
		global $wpdb;
		return $wpdb->prefix . 'zstock_ledger';
	}
	public static function stock_table() {
		global $wpdb;
		return $wpdb->prefix . 'zstock_stock';
	}
	public static function orders_table() {
		global $wpdb;
		return $wpdb->prefix . 'zstock_supplier_orders';
	}
	public static function order_items_table() {
		global $wpdb;
		return $wpdb->prefix . 'zstock_order_items';
	}
	public static function sync_log_table() {
		global $wpdb;
		return $wpdb->prefix . 'zstock_sync_log';
	}

	/** Create/upgrade all tables (dbDelta — safe to run repeatedly). Schema only. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$ledger = self::ledger_table();
		dbDelta(
			"CREATE TABLE {$ledger} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				item_id VARCHAR(80) NOT NULL DEFAULT '',
				transaction_type VARCHAR(50) NOT NULL DEFAULT '',
				quantity_change DECIMAL(12,4) NOT NULL DEFAULT 0,
				reference_type VARCHAR(50) NOT NULL DEFAULT '',
				reference_id VARCHAR(191) NOT NULL DEFAULT '',
				reference_label VARCHAR(255) NOT NULL DEFAULT '',
				user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				notes TEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_item_id (item_id),
				KEY idx_transaction_type (transaction_type),
				KEY idx_reference (reference_type, reference_id(100)),
				KEY idx_created_at (created_at)
			) {$charset};"
		);

		$stock = self::stock_table();
		dbDelta(
			"CREATE TABLE {$stock} (
				item_id VARCHAR(80) NOT NULL,
				current_stock DECIMAL(12,4) NOT NULL DEFAULT 0,
				par_level DECIMAL(12,4) NULL DEFAULT NULL,
				reorder_point DECIMAL(12,4) NULL DEFAULT NULL,
				counted_at DATETIME NULL DEFAULT NULL,
				updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (item_id)
			) {$charset};"
		);

		$orders = self::orders_table();
		dbDelta(
			"CREATE TABLE {$orders} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				supplier_name VARCHAR(255) NOT NULL DEFAULT '',
				invoice_number VARCHAR(100) NOT NULL DEFAULT '',
				invoice_date DATE DEFAULT NULL,
				subtotal DECIMAL(15,2) NOT NULL DEFAULT 0,
				tax DECIMAL(15,2) NOT NULL DEFAULT 0,
				total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
				file_url TEXT NULL,
				ai_raw_json LONGTEXT NULL,
				status VARCHAR(50) NOT NULL DEFAULT 'draft',
				reject_reason VARCHAR(255) NOT NULL DEFAULT '',
				created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				approved_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				approved_at DATETIME DEFAULT NULL,
				source VARCHAR(20) NOT NULL DEFAULT 'upload',
				source_key VARCHAR(64) NOT NULL DEFAULT '',
				receipts INT(11) NOT NULL DEFAULT 0,
				received_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				received_at DATETIME DEFAULT NULL,
				rejected_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				rejected_at DATETIME DEFAULT NULL,
				closed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				closed_at DATETIME DEFAULT NULL,
				supplier_match VARCHAR(120) NOT NULL DEFAULT '',
				ref_cores VARCHAR(255) NOT NULL DEFAULT '',
				notes TEXT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_status (status),
				KEY idx_supplier (supplier_name(100)),
				KEY idx_source_key (source_key),
				KEY idx_supplier_match (supplier_match),
				KEY idx_created_at (created_at)
			) {$charset};"
		);

		$order_items = self::order_items_table();
		dbDelta(
			"CREATE TABLE {$order_items} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				order_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
				item_id VARCHAR(80) NOT NULL DEFAULT '',
				sku VARCHAR(80) NOT NULL DEFAULT '',
				supplier_description VARCHAR(500) NULL,
				quantity DECIMAL(12,4) NOT NULL DEFAULT 0,
				unit VARCHAR(50) NOT NULL DEFAULT 'each',
				unit_price DECIMAL(15,2) NOT NULL DEFAULT 0,
				total DECIMAL(15,2) NOT NULL DEFAULT 0,
				confidence VARCHAR(20) NOT NULL DEFAULT 'LOW',
				matched TINYINT(1) NOT NULL DEFAULT 0,
				received_qty DECIMAL(12,4) NULL DEFAULT NULL,
				created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				KEY idx_order_id (order_id),
				KEY idx_item_id (item_id)
			) {$charset};"
		);

		$sync = self::sync_log_table();
		dbDelta(
			"CREATE TABLE {$sync} (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
				source_invoice_id VARCHAR(191) NOT NULL DEFAULT '',
				invoice_date VARCHAR(40) NOT NULL DEFAULT '',
				items_count INT(11) NOT NULL DEFAULT 0,
				lines_key VARCHAR(40) NOT NULL DEFAULT '',
				synced_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
				PRIMARY KEY  (id),
				UNIQUE KEY uk_source_invoice (source_invoice_id)
			) {$charset};"
		);

		if ( class_exists( 'ZSTOCK_Sweep' ) ) {
			ZSTOCK_Sweep::from();   // billed jobs count from the day this version came, never from years before
		}

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * Run install() if the stored version is behind OR a table is physically missing (covers
	 * zip-replace upgrades that skip activation, and a folder-copy first install). dbDelta is
	 * idempotent, so re-running is safe.
	 */
	public static function maybe_upgrade() {
		$look = static function () {
			return self::table_exists( self::ledger_table() );
		};
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION || ! ( function_exists( 'zdz_tables_seen' ) ? zdz_tables_seen( 'stock', self::DB_VERSION, $look ) : $look() ) ) {
			self::install();
		}
	}

	/** True if a table physically exists. */
	private static function table_exists( $table ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) === $table;
	}
}
