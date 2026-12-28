<?php
/**
 * Inbox tables, step 1.1.0: the mail index.
 *
 * Idempotent, additive:
 *   wp_zib_messages     — one row per in-scope indexed message. Bodies are
 *                          CIPHERTEXT (body_enc, ZIB_Crypto). subject / snippet /
 *                          parties_text are plaintext + FULLTEXT, so they can be searched.
 *   wp_zib_participants — from/to/cc parties per message (classification + match).
 *   wp_zib_seen         — dedupe ledger incl. EXCLUDED messages, which carry NO
 *                          content — an out-of-scope body is never even stored.
 *
 * The FULLTEXT index is added by a guarded ALTER (not dbDelta) — dbDelta mangles
 * FULLTEXT KEY definitions and would re-add them every load.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZIB_Migrate_1_1_0 {

	public static function run(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;

		// Ids that stay when a message is moved are longer and have no documented length, so the columns that hold them are
		// made wide when every folder is read (ZIB_Ingest::rebuild()). Such a column is never narrowed again here.
		$msg_id  = self::is_wide( "{$p}zib_messages" ) ? 'text' : 'varchar(255)';
		$seen_id = self::is_wide( "{$p}zib_seen" ) ? 'text' : 'varchar(255)';

		// The unique key is the hash of the message id (step 1.11.0 makes it, when every row has its hash).
		// class = 'internal' | 'external' ; direction = 'in' | 'out' | 'draft' ; folder = 'inbox' | 'sent' | 'other'
		dbDelta( "CREATE TABLE {$p}zib_messages (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			owner_user_id bigint(20) unsigned NOT NULL,
			account_id bigint(20) unsigned NOT NULL,
			ms_message_id {$msg_id} NOT NULL,
			ms_message_hash char(32) NOT NULL DEFAULT '',
			ms_internet_message_id varchar(255) NOT NULL DEFAULT '',
			ms_conversation_id varchar(255) NOT NULL DEFAULT '',
			folder varchar(16) NOT NULL DEFAULT '',
			direction varchar(8) NOT NULL DEFAULT 'in',
			class varchar(16) NOT NULL DEFAULT 'external',
			from_addr varchar(255) NOT NULL DEFAULT '',
			from_name varchar(255) NOT NULL DEFAULT '',
			received_at datetime DEFAULT NULL,
			sent_at datetime DEFAULT NULL,
			subject varchar(512) NOT NULL DEFAULT '',
			snippet varchar(512) NOT NULL DEFAULT '',
			parties_text text NULL,
			body_enc longtext NULL,
			body_format varchar(8) NOT NULL DEFAULT 'text',
			has_attachments tinyint(1) NOT NULL DEFAULT 0,
			importance varchar(16) NOT NULL DEFAULT 'normal',
			indexed_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_owner_recv (owner_user_id, received_at),
			KEY idx_conv (ms_conversation_id)
		) {$charset};" );

		dbDelta( "CREATE TABLE {$p}zib_participants (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			message_id bigint(20) unsigned NOT NULL,
			owner_user_id bigint(20) unsigned NOT NULL,
			role varchar(4) NOT NULL DEFAULT 'to',
			addr varchar(255) NOT NULL DEFAULT '',
			name varchar(255) NOT NULL DEFAULT '',
			is_internal tinyint(1) NOT NULL DEFAULT 0,
			matched_user_id bigint(20) unsigned DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_msg (message_id),
			KEY idx_addr (addr),
			KEY idx_owner (owner_user_id)
		) {$charset};" );

		// decision = 'indexed' | 'excluded'. Excluded rows store NO subject/body.
		dbDelta( "CREATE TABLE {$p}zib_seen (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			account_id bigint(20) unsigned NOT NULL,
			ms_message_id {$seen_id} NOT NULL,
			ms_message_hash char(32) NOT NULL DEFAULT '',
			class varchar(16) NOT NULL DEFAULT 'external',
			decision varchar(12) NOT NULL DEFAULT 'excluded',
			received_at datetime DEFAULT NULL,
			seen_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_acct (account_id)
		) {$charset};" );

		self::ensure_fulltext();
	}

	/** Does this table's ms_message_id hold ids of any length? */
	public static function is_wide( string $table ): bool {
		global $wpdb;
		return 'text' === strtolower( (string) $wpdb->get_var( $wpdb->prepare(
			'SELECT DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
			$table,
			'ms_message_id'
		) ) ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Add the FULLTEXT(subject, snippet, parties_text) index once (idempotent).
	 *
	 * Migration 1.3.0 adds a wider index (ft_zib_all) and 1.10.0 then drops this one. All migrations run again on every
	 * update, so where the wider one is there this one is not built anew, only to be dropped a moment later: on a large
	 * mailbox that takes minutes.
	 */
	public static function ensure_fulltext(): void {
		global $wpdb;
		$table = $wpdb->prefix . 'zib_messages';
		$have  = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(1) FROM information_schema.STATISTICS
			 WHERE table_schema = %s AND table_name = %s AND index_name IN ( 'ft_zib_search', 'ft_zib_all' )",
			DB_NAME, $table
		) );
		if ( (int) $have > 0 ) {
			return;
		}
		// InnoDB (MySQL 5.6+) and MyISAM both support FULLTEXT.
		$wpdb->query( "ALTER TABLE {$table} ADD FULLTEXT KEY ft_zib_search (subject, snippet, parties_text)" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}
}
