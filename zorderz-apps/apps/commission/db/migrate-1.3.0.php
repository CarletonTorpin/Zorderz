<?php
/**
 * ZCC Migration 1.3.0: the history of the cost book (ZCC_Cost_Log). An empty table: what was changed before is not known.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zcc_migrate_1_3_0' ) ) {

	function zcc_migrate_1_3_0(): void {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table = $wpdb->prefix . 'zcc_cost_log';
		dbDelta( "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			item_id VARCHAR(80) NOT NULL DEFAULT '',
			changed_at DATETIME NOT NULL,
			changed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			how VARCHAR(12) NOT NULL DEFAULT '',
			was_json TEXT NULL,
			now_json TEXT NULL,
			PRIMARY KEY  (id),
			KEY idx_item (item_id, id)
		) {$charset};" );
	}
}
