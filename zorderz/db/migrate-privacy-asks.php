<?php
/**
 * Migration: the zdz_privacy_asks table (ZDZ_Privacy_Asks), the record of an account in Privacy View asking to see a photo.
 *
 * One row per ask: which account, which photo, its reason, and what became of it, with who decided and when. Zorderz ->
 * Privacy View lists it.
 *
 * Standalone, flagged by its own schema option, existence-guarded DDL, idempotent: the option is stamped only once the
 * table is really there, so a failed create is tried again on the next request. Until then nothing can be asked, recorded
 * or opened (ZDZ_Privacy_Asks::ready()). Times are UTC, written by ZDZ_Privacy_Asks::at().
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function zdz_migrate_privacy_asks() {
	if ( ! class_exists( 'ZDZ_Privacy_Asks' ) || (int) get_option( ZDZ_Privacy_Asks::SCHEMA_OPTION, 0 ) >= ZDZ_Privacy_Asks::SCHEMA_VERSION ) {
		return;
	}
	global $wpdb;
	$table   = $wpdb->prefix . ZDZ_Privacy_Asks::TABLE;
	$charset = $wpdb->get_charset_collate();
	// kind: what is asked for ('photo'). account_id: the account that asked. media_id: the photo (zdz_user_media.id).
	// reason: the account's one line, shown to administrators only. state: asked | allowed | denied | taken_back (lapsed
	// and expired are worked out from the times). notify_to: who the one notice went to. decided_by/_at: who pressed Allow
	// or Deny, and when. until_at: an approval's end. taken_back_by/_at: who ended an approval early, and when.
	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$table} is $wpdb->prefix plus a class constant; {$charset} is WordPress's own
	$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$table}` (
		`id` BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
		`kind` VARCHAR(16) NOT NULL DEFAULT 'photo',
		`account_id` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		`media_id` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		`reason` VARCHAR(255) NOT NULL DEFAULT '',
		`state` VARCHAR(16) NOT NULL DEFAULT 'asked',
		`asked_at` DATETIME NOT NULL,
		`notify_to` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		`decided_by` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		`decided_at` DATETIME NULL DEFAULT NULL,
		`until_at` DATETIME NULL DEFAULT NULL,
		`taken_back_by` BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
		`taken_back_at` DATETIME NULL DEFAULT NULL,
		PRIMARY KEY (`id`),
		KEY `account_media` (`account_id`, `media_id`),
		KEY `account_state` (`account_id`, `state`, `asked_at`)
	) {$charset};" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- {$charset} is WordPress's own ($wpdb->get_charset_collate())
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
		error_log( 'Zorderz: the table of asks to see a photo could not be created (' . $wpdb->last_error . '); will try again.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- for the site's log, as the other migrations write it
		return;
	}
	update_option( ZDZ_Privacy_Asks::SCHEMA_OPTION, ZDZ_Privacy_Asks::SCHEMA_VERSION, true );
}

add_action( 'init', 'zdz_migrate_privacy_asks', 12 );
add_action( 'admin_init', 'zdz_migrate_privacy_asks', 12 );
