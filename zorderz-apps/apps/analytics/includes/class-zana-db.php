<?php
/**
 * ZANA_DB — the session/message store for the chat surface.
 *
 * The tables, made on activation:
 *   - wp_zana_sessions  : one row per conversation (owner, title, timestamps, pinned; since when administrators may read
 *     it: ZANA_Chat_Sharing; and whose Demo Mode began it: ZANA_Shared_Device).
 *   - wp_zana_messages  : one row per turn (session, role, body, tier, created).
 *   - wp_zana_turn_jobs : one row per queued turn (owner, session, message, status,
 *     result), so a slow turn runs in the background and is asked for (ZANA_Background)
 *     instead of holding the browser's request open past the host's gateway timeout.
 *     It also holds what the answer says so far, while it is being written
 *     (ZANA_Live_Answer); emptied when the turn ends.
 *
 * It keeps the transcript, so a person can reopen a conversation and a link can open
 * one. What the chat remembers about a person, the business's facts, timings and the
 * rest are kept by their own classes (zana_more_install() in app.php).
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_DB {

	const DB_VERSION = '1.5.0';

	public static function sessions_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_sessions';
	}

	public static function messages_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_messages';
	}

	/** The queue of chat turns run in the background. */
	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_turn_jobs';
	}

	/** Files put beside a question, kept for minutes (ZANA_Attach). */
	public static function files_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_files';
	}

	/** Each time an administrator opened a chat somebody shared (ZANA_Chat_Sharing). */
	public static function reads_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zana_chat_reads';
	}

	/** Create/upgrade the schema. Idempotent (dbDelta). */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$sessions = self::sessions_table();
		$messages = self::messages_table();
		$jobs     = self::jobs_table();

		$sql_sessions = "CREATE TABLE {$sessions} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			title VARCHAR(200) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			is_pinned TINYINT(1) NOT NULL DEFAULT 0,
			shared_at DATETIME NULL,
			demo_of BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY updated_at (updated_at)
		) {$charset};";

		$sql_messages = "CREATE TABLE {$messages} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id BIGINT(20) UNSIGNED NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			role VARCHAR(16) NOT NULL DEFAULT 'user',
			body MEDIUMTEXT NOT NULL,
			tier VARCHAR(16) NOT NULL DEFAULT 'unknown',
			verdict VARCHAR(16) NOT NULL DEFAULT 'ok',
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY user_id (user_id)
		) {$charset};";

		// One row per queued async turn. Deleted after a day by the cleanup cron;
		// the durable transcript lives in wp_zana_messages, written by ZANA_Chat::send.
		$sql_jobs = "CREATE TABLE {$jobs} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			session_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(16) NOT NULL DEFAULT 'queued',
			message MEDIUMTEXT NOT NULL,
			result_json LONGTEXT NULL,
			partial_text MEDIUMTEXT NULL,
			error_msg TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY user_id (user_id),
			KEY status (status),
			KEY created_at (created_at)
		) {$charset};";

		$files     = self::files_table();
		$sql_files = "CREATE TABLE {$files} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			session_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			name VARCHAR(190) NOT NULL DEFAULT '',
			kind VARCHAR(16) NOT NULL DEFAULT 'text',
			mime VARCHAR(100) NOT NULL DEFAULT '',
			body LONGTEXT NOT NULL,
			created_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			asked_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY user_chat (user_id, session_id)
		) {$charset};";

		dbDelta( $sql_sessions );
		dbDelta( $sql_messages );
		dbDelta( $sql_jobs );
		dbDelta( $sql_files );

		// Who of the administrators opened which shared chat, and when: the person who shared it is shown this.
		$reads = self::reads_table();
		dbDelta( "CREATE TABLE {$reads} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			session_id BIGINT(20) UNSIGNED NOT NULL,
			reader_id BIGINT(20) UNSIGNED NOT NULL,
			read_at DATETIME NOT NULL DEFAULT '1970-01-01 00:00:00',
			PRIMARY KEY  (id),
			KEY person (user_id, id),
			KEY session_id (session_id)
		) {$charset};" );
		update_option( 'zana_db_version', self::DB_VERSION, false );
	}

	/** Self-heal the schema on a file-overwrite that skipped activation. */
	public static function maybe_upgrade(): void {
		if ( get_option( 'zana_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}
}
