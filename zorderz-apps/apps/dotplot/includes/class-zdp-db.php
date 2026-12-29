<?php
/**
 * ZDP_DB: the one table of Dot Plot, the saved plots. A row says how to look (the plot's spec), never what was found: a
 * saved plot is read from the apps again each time it is opened.
 *
 * @package Zorderz\DotPlot
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDP_DB {

	const DB_VERSION = '1';
	const OPTION     = 'zdp_db_version';

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdp_plots';
	}

	/** Make or change the table (dbDelta: running it again changes nothing). The version is kept only once the table is there. */
	public static function install(): bool {
		global $wpdb;
		$t = self::table();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$t} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			code varchar(20) NOT NULL DEFAULT '',
			title varchar(200) NOT NULL DEFAULT '',
			spec_json longtext NOT NULL,
			row_kind varchar(24) NOT NULL DEFAULT '',
			owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			visibility varchar(16) NOT NULL DEFAULT 'private',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			last_opened_at datetime NULL DEFAULT NULL,
			open_count int(10) unsigned NOT NULL DEFAULT 0,
			archived_at datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY code (code),
			KEY owner_opened (owner_user_id, last_opened_at)
		) {$wpdb->get_charset_collate()};" );
		if ( ! self::there() ) {
			error_log( 'Zorderz Dot Plot: the table of saved plots could not be made.' );
			return false;
		}
		update_option( self::OPTION, self::DB_VERSION, true );
		return true;
	}

	/** An app replaced by upload is not activated again: its table is made on the next request. */
	public static function maybe_install(): void {
		if ( get_option( self::OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	private static function there(): bool {
		global $wpdb;
		$t = self::table();
		return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) === $t;
	}
}
