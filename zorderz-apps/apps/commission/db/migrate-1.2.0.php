<?php
/**
 * ZCC Migration 1.2.0: an invoice may have more than one row in the commission ledger, one for each part of it that was paid
 * (ZCC_Ledger, "PARTS"). migrate-1.0.0.php holds the table as it is now, so by the time this runs dbDelta() has added the
 * three columns and the key over person, invoice, and part. What is left is the older key over person and invoice alone, which
 * allows one row only. It goes once the new one is there; until then nothing can be paid twice, and nothing in parts.
 *
 * No row is changed: every row there is stands for its whole invoice.
 *
 * @package Zorderz\Commission
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'zcc_migrate_1_2_0' ) ) {

	function zcc_migrate_1_2_0(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zcc_commission_ledger';
		$has   = static function ( string $key ) use ( $wpdb, $table ): bool {
			return (bool) $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name = %s", $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is $wpdb->prefix plus a fixed name
		};
		if ( ! $has( 'uk_user_invoice_part' ) || ! $has( 'uk_user_invoice' ) ) {
			return;
		}
		$quiet = $wpdb->suppress_errors( true );   // two requests may both find the key; the second one finds it gone
		$wpdb->query( "ALTER TABLE {$table} DROP INDEX uk_user_invoice" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.SchemaChange -- $table is $wpdb->prefix plus a fixed name; the key's name is fixed
		$wpdb->suppress_errors( $quiet );
	}
}
