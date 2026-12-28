<?php
/**
 * ZCC Migration 1.1.0: the table of the invoice copy (ZCC_Invoice_Copy). Schema only, and empty until an administrator
 * switches the copy on.
 *
 *   {prefix}zcc_invoice_copy  one row per invoice of the billing system: the invoice as JSON with every gate and door code
 *                             sealed (doc_json), and the columns a window is picked by.
 *
 * Safe to run again: dbDelta() makes the table, or adds what an existing one lacks.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zcc_migrate_1_1_0' ) ) {

	function zcc_migrate_1_1_0(): array {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table = $wpdb->prefix . 'zcc_invoice_copy';
		dbDelta( "CREATE TABLE {$table} (
			invoice_id BIGINT(20) UNSIGNED NOT NULL,
			create_date DATE NULL DEFAULT NULL,
			date_paid VARCHAR(25) NOT NULL DEFAULT '',
			v3_status VARCHAR(30) NOT NULL DEFAULT '',
			status INT(11) NOT NULL DEFAULT 0,
			vis_state INT(11) NOT NULL DEFAULT 0,
			fb_updated VARCHAR(25) NOT NULL DEFAULT '',
			doc_json LONGTEXT NOT NULL,
			doc_hash CHAR(40) NOT NULL DEFAULT '',
			source VARCHAR(8) NOT NULL DEFAULT '',
			stored_at INT(11) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (invoice_id),
			KEY idx_create (create_date),
			KEY idx_status_create (v3_status, create_date),
			KEY idx_vis (vis_state)
		) {$charset};" );
		return [ 'tables' => [ $table ], 'seeded' => 0 ];
	}
}
