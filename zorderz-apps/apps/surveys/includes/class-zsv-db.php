<?php
/**
 * Zorderz Surveys — schema install + migrations + the disposition helper.
 *
 * Ships EMPTY: install() creates tables only, never seeds a row. One migration moves
 * older operator and CRM columns to operator_* / crm_*: a real ALTER guarded by a
 * version option, with a data copy, recorded in schema_migrations.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_DB {

	/** Schema version. Bump to trigger maybe_upgrade(). */
	const DB_VERSION = '2.17.0';

	/** Table basenames (without $wpdb->prefix). */
	const BATCHES_TABLE  = 'zdz_survey_batches';
	const LEADS_TABLE    = 'zdz_survey_leads';
	const MEMORY_TABLE   = 'zdz_survey_invoice_memory';
	const FORWARDS_TABLE   = 'zdz_survey_forwards';
	const EXCLUSIONS_TABLE = 'zdz_survey_exclusions';

	/** @return string Fully-prefixed table name. */
	public static function leads_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::LEADS_TABLE;
	}

	/** @return string Fully-prefixed table name. */
	public static function batches_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::BATCHES_TABLE;
	}

	/** @return string Fully-prefixed table name. */
	public static function memory_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::MEMORY_TABLE;
	}

	/** @return string Fully-prefixed table name: call notes and tasks passed on to a colleague (ZSV_Tasks). */
	public static function forwards_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::FORWARDS_TABLE;
	}

	/** @return string Fully-prefixed table name: the people left out of surveys, and why (ZSV_Exclusions). */
	public static function exclusions_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::EXCLUSIONS_TABLE;
	}

	/**
	 * Create the tables (idempotent via dbDelta). No data is ever seeded.
	 *
	 * The leads table's operator columns are `operator_notes` / `operator_status`; who
	 * the survey operator is, is a setting (a Party user, see ZSV_Settings).
	 */
	public static function install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$charset  = $wpdb->get_charset_collate();
		$batches  = self::batches_table();
		$leads    = self::leads_table();
		$memory   = self::memory_table();

		dbDelta(
			"CREATE TABLE {$batches} (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				batch_tag varchar(255) NOT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				total_invoices int(11) DEFAULT 0 NOT NULL,
				zero_amount int(11) DEFAULT 0 NOT NULL,
				no_email int(11) DEFAULT 0 NOT NULL,
				duplicate_emails int(11) DEFAULT 0 NOT NULL,
				excluded_companies int(11) DEFAULT 0 NOT NULL,
				already_surveyed int(11) DEFAULT 0 NOT NULL,
				do_not_survey int(11) DEFAULT 0 NOT NULL,
				previously_seen int(11) DEFAULT 0 NOT NULL,
				ai_flagged int(11) DEFAULT 0 NOT NULL,
				eligible int(11) DEFAULT 0 NOT NULL,
				leads_created int(11) DEFAULT 0 NOT NULL,
				errors int(11) DEFAULT 0 NOT NULL,
				lookup_failed int(11) DEFAULT 0 NOT NULL,
				not_chosen int(11) DEFAULT 0 NOT NULL,
				ai_review_notes text,
				ai_summary text,
				status varchar(50) DEFAULT 'completed' NOT NULL,
				PRIMARY KEY  (id)
			) {$charset};"
		);

		dbDelta(
			"CREATE TABLE {$leads} (
				id bigint(20) NOT NULL AUTO_INCREMENT,
				batch_id bigint(20) NOT NULL,
				first_name varchar(255) NOT NULL DEFAULT '',
				last_name varchar(255) NOT NULL DEFAULT '',
				email varchar(255) NOT NULL DEFAULT '',
				city varchar(255) DEFAULT '',
				salesperson_name varchar(255) DEFAULT '',
				salesperson_code varchar(16) DEFAULT '',
				total_amount decimal(15,2) DEFAULT 0,
				pipeline varchar(255) DEFAULT '',
				lead_name varchar(500) DEFAULT '',
				work_description text,
				status varchar(255) DEFAULT 'pending' NOT NULL,
				email_type varchar(50) DEFAULT '',
				crm_lead_id varchar(100) DEFAULT NULL,
				crm_contact_id varchar(100) DEFAULT NULL,
				crm_status varchar(100) DEFAULT NULL,
				crm_synced_at datetime DEFAULT NULL,
				email_sent_at datetime DEFAULT NULL,
				email_send_log text DEFAULT NULL,
				operator_notes text DEFAULT NULL,
				operator_status varchar(100) DEFAULT NULL,
				review_left tinyint(1) DEFAULT 0,
				review_source varchar(40) DEFAULT NULL,
				review_date datetime DEFAULT NULL,
				review_snippet text DEFAULT NULL,
				review_checked_at datetime DEFAULT NULL,
				invoice_refs varchar(255) DEFAULT '' NOT NULL,
				job_count int(11) DEFAULT 1 NOT NULL,
				picked tinyint(1) DEFAULT 0 NOT NULL,
				unscreened tinyint(1) DEFAULT 0 NOT NULL,
				work_phrase varchar(190) DEFAULT '' NOT NULL,
				escalated_at datetime DEFAULT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				PRIMARY KEY  (id),
				KEY batch_id (batch_id),
				KEY crm_lead_id (crm_lead_id),
				KEY operator_status (operator_status)
			) {$charset};"
		);

		// Invoice memory: stores ONLY billing invoice IDs + disposition codes.
		// NO customer PII.
		dbDelta(
			"CREATE TABLE {$memory} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				invoice_id bigint(20) unsigned NOT NULL,
				disposition varchar(50) NOT NULL,
				batch_tag varchar(255) DEFAULT '' NOT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				updated_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY invoice_id (invoice_id),
				KEY disposition (disposition),
				KEY created_at (created_at)
			) {$charset};"
		);

		// What was passed on to a colleague. `press` is the mark of one press of a button (or of one automatic task): a
		// request that arrives twice finds its own row.
		$forwards = self::forwards_table();
		dbDelta(
			"CREATE TABLE {$forwards} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				lead_id bigint(20) unsigned NOT NULL,
				sender_id bigint(20) unsigned DEFAULT 0 NOT NULL,
				recipient_id bigint(20) unsigned NOT NULL,
				message_text text NOT NULL,
				is_full_note tinyint(1) DEFAULT 0 NOT NULL,
				is_task tinyint(1) DEFAULT 0 NOT NULL,
				is_auto tinyint(1) DEFAULT 0 NOT NULL,
				task_status varchar(20) DEFAULT NULL,
				press varchar(64) DEFAULT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				completed_at datetime DEFAULT NULL,
				completed_by bigint(20) unsigned DEFAULT 0 NOT NULL,
				completed_note text DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY press (press),
				KEY lead_id (lead_id),
				KEY recipient_open (recipient_id, task_status)
			) {$charset};"
		);

		// Who is left out of surveys, and why: also somebody who never had a follow-up.
		$exclusions = self::exclusions_table();
		dbDelta(
			"CREATE TABLE {$exclusions} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				email varchar(255) DEFAULT '' NOT NULL,
				customer_name varchar(255) DEFAULT '' NOT NULL,
				reason text NOT NULL,
				permanent tinyint(1) DEFAULT 1 NOT NULL,
				lead_id bigint(20) unsigned DEFAULT 0 NOT NULL,
				user_id bigint(20) unsigned DEFAULT 0 NOT NULL,
				created_at datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
				PRIMARY KEY  (id),
				KEY email (email(100))
			) {$charset};"
		);

		// "No e-mail" is remembered for good, and only on the billing system's own word. A site that had 2.1 or older
		// remembered it on less, so what it kept is forgotten once.
		if ( version_compare( (string) get_option( 'zsv_db_version', '' ), '2.15.0', '<' ) ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$memory} WHERE disposition = %s", 'no_email' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $memory is $wpdb->prefix plus a fixed table name.
		}

		update_option( 'zsv_db_version', self::DB_VERSION, false );
	}

	/**
	 * Self-heal: run install() when the stored version is behind.
	 * Called on plugins_loaded so a folder-overwrite upgrade (which never fires
	 * activation) still lands the schema.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'zsv_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/** Outcomes that belong to one batch and say nothing about the invoice: never remembered against it. */
	const NOT_REMEMBERED = array( 'lookup_failed', 'duplicate_customer', 'capacity_cap', 'not_chosen' );

	/**
	 * Fire a disposition. NOTHING is silent: every drop/skip/close/refusal in this
	 * module routes through here and fires one event (`zdz_flow_disposition`). Also persisted to invoice memory when an invoice id
	 * is present, so "which customers did we decline to survey, and why" is a query.
	 *
	 * @param string $code    Disposition code (e.g. excluded_company, source_unavailable).
	 * @param array  $context Structured evidence (invoice_id, reason, ...).
	 */
	public static function disposition( string $code, array $context = array() ): void {
		$context = array_merge( array( 'code' => $code, 'app' => 'surveys' ), $context );

		/**
		 * Fires for every Surveys disposition, for whoever keeps a ledger of them.
		 */
		do_action( 'zdz_flow_disposition', $code, $context, get_current_user_id() );

		if ( ! empty( $context['invoice_id'] ) && ! in_array( $code, self::NOT_REMEMBERED, true ) ) {
			self::remember_invoice( (int) $context['invoice_id'], $code, (string) ( $context['batch_tag'] ?? '' ) );
		}
	}

	/**
	 * What is remembered about these invoices: invoice id => disposition. An invoice nothing is remembered about is left
	 * out; when the memory cannot be read nothing is, and each is looked at again.
	 *
	 * @param int[] $invoice_ids
	 * @return array<int,string>
	 */
	public static function known_dispositions( array $invoice_ids ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $invoice_ids ), static function ( $id ) { return $id > 0; } ) ) );
		$t   = self::memory_table();
		$out = array();
		foreach ( array_chunk( $ids, 500 ) as $some ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT invoice_id, disposition FROM {$t} WHERE invoice_id IN (" . implode( ',', array_fill( 0, count( $some ), '%d' ) ) . ')', $some ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $t is $wpdb->prefix plus a fixed table name; one %d for each id handed to prepare().
			foreach ( (array) $rows as $r ) {
				$out[ (int) $r['invoice_id'] ] = (string) $r['disposition'];
			}
		}
		return $out;
	}

	/**
	 * Record (or update) an invoice's disposition in the memory table so a later run
	 * does not pay the API cost to re-screen it. Retryable codes are re-writable.
	 */
	public static function remember_invoice( int $invoice_id, string $disposition, string $batch_tag = '' ): void {
		if ( $invoice_id < 1 ) {
			return;
		}
		global $wpdb;
		$now = current_time( 'mysql' );
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO " . self::memory_table() . " (invoice_id, disposition, batch_tag, created_at, updated_at)
				 VALUES (%d, %s, %s, %s, %s)
				 ON DUPLICATE KEY UPDATE disposition = VALUES(disposition), batch_tag = VALUES(batch_tag), updated_at = VALUES(updated_at)",
				$invoice_id,
				$disposition,
				$batch_tag,
				$now,
				$now
			)
		);
	}
}
