<?php
/**
 * ZEST_DB — schema for the Estimates module.
 *
 * Two tables: the estimate mirror (a local index of what the app has drafted/sent, the
 * source of truth for ownership + history) and the background parse-job queue.
 * An estimate a Privacy View account made as a test carries two marks of its own (pv_test,
 * pv_removed_at: ZEST_PV_Marks). house_lines is 1 once an estimate has the lines the business puts on each of its papers
 * among its own (ZEST_Own_Lines).
 * Follow-ups (an estimate re-sent to its salesperson, and their answer) have a table of
 * their own, whose columns ZEST_Followup::schema() holds; the emails and texts drafted for
 * them another (ZEST_Reach::schema()).
 * An estimate whose prices were all taken off keeps the mark had_prices: it waits for no first ones (ZEST_Put_Lines).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_DB {

	const DB_VERSION = '1.35.0';

	/** doc_type discriminator values — this row models an estimate or an invoice document. */
	const DOC_TYPE_ESTIMATE = 'estimate';
	const DOC_TYPE_INVOICE  = 'invoice';

	/** The LIKE for a name that was typed. An apostrophe finds any other: a phone's keyboard writes the curly one. */
	public static function like_typed( string $words ): string {
		global $wpdb;
		$like = $wpdb->esc_like( $words );
		$any  = preg_replace( "/['`\x{00B4}\x{2018}\x{2019}\x{02BC}]/u", '_', $like );
		return '%' . ( is_string( $any ) ? $any : $like ) . '%';   // null: not UTF-8, so as typed
	}

	public static function estimates_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_estimates';
	}

	public static function jobs_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_parse_jobs';
	}

	public static function invoices_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_invoices';
	}

	public static function payments_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_payments';
	}

	public static function line_changes_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_line_changes';
	}

	public static function reassign_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_reassign';
	}

	/**
	 * Resolve a raw document reference to an explicit ( doc_type, id ) pair — NEVER a bare
	 * number. estimate #12 and invoice #12 are different documents; a lone integer is
	 * ambiguous and is refused. Accepts an array ( { doc_type|type, id } ) or a "type:id"
	 * string; returns { doc_type: 'estimate'|'invoice', id: int } on success, or
	 * { doc_type: '', id: 0 } when the type is unknown / the id is missing / a bare number
	 * was passed. This is the keying discipline the Projects ref map joins on.
	 *
	 * @param mixed $raw
	 * @return array{doc_type:string,id:int}
	 */
	public static function extract_doc_ident( $raw ): array {
		$fail = array( 'doc_type' => '', 'id' => 0 );
		$type = '';
		$id   = 0;
		if ( is_array( $raw ) ) {
			$type = strtolower( trim( (string) ( $raw['doc_type'] ?? ( $raw['type'] ?? '' ) ) ) );
			$id   = (int) ( $raw['id'] ?? 0 );
		} elseif ( is_string( $raw ) && false !== strpos( $raw, ':' ) ) {
			list( $t, $i ) = array_pad( explode( ':', $raw, 2 ), 2, '' );
			$type = strtolower( trim( $t ) );
			$i    = trim( $i );
			$id   = ctype_digit( $i ) ? (int) $i : 0;
		} else {
			// A bare number (or anything with no explicit doc_type) is refused on purpose.
			return $fail;
		}
		if ( ! in_array( $type, array( self::DOC_TYPE_ESTIMATE, self::DOC_TYPE_INVOICE ), true ) || $id <= 0 ) {
			return $fail;
		}
		return array( 'doc_type' => $type, 'id' => $id );
	}

	/** Create or upgrade the tables (dbDelta: running it again changes nothing). No row is written. */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();

		$estimates = self::estimates_table();
		dbDelta( "CREATE TABLE {$estimates} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			customer_name VARCHAR(200) NOT NULL DEFAULT '',
			customer_email VARCHAR(200) NOT NULL DEFAULT '',
			salesperson VARCHAR(50) NOT NULL DEFAULT '',
			item_count INT(11) NOT NULL DEFAULT 0,
			had_prices TINYINT(4) NOT NULL DEFAULT 0,
			rejected_count INT(11) NOT NULL DEFAULT 0,
			billing_doc_id VARCHAR(50) NOT NULL DEFAULT '',
			billing_doc_num VARCHAR(50) NOT NULL DEFAULT '',
			crm_lead_id VARCHAR(50) NOT NULL DEFAULT '',
			crm_contact_id VARCHAR(50) NOT NULL DEFAULT '',
			items_json LONGTEXT NOT NULL,
			rejected_json LONGTEXT NOT NULL,
			notes TEXT NOT NULL,
			image_url VARCHAR(500) NOT NULL DEFAULT '',
			input_text LONGTEXT NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'created',
			billing_status TINYINT(4) NOT NULL DEFAULT 1,
			billing_status_at DATETIME NULL DEFAULT NULL,
			crm_sync_status TINYINT(4) NOT NULL DEFAULT 0,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			billing_cust_id VARCHAR(50) NOT NULL DEFAULT '',
			customer_phone VARCHAR(50) NOT NULL DEFAULT '',
			customer_street VARCHAR(200) NOT NULL DEFAULT '',
			customer_city VARCHAR(100) NOT NULL DEFAULT '',
			customer_state VARCHAR(50) NOT NULL DEFAULT '',
			customer_zip VARCHAR(20) NOT NULL DEFAULT '',
			customer_tax_no VARCHAR(60) NOT NULL DEFAULT '',
			reference VARCHAR(100) NOT NULL DEFAULT '',
			customer_org VARCHAR(200) NOT NULL DEFAULT '',
			doc_number VARCHAR(50) NOT NULL DEFAULT '',
			doc_date DATE NULL DEFAULT NULL,
			discount_type VARCHAR(10) NOT NULL DEFAULT 'none',
			discount_value DECIMAL(15,2) NOT NULL DEFAULT 0,
			tax_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			shipping_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			terms TEXT NULL,
			converted_invoice_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			doc_type VARCHAR(20) NOT NULL DEFAULT 'estimate',
			invoice_checked_at DATETIME NULL DEFAULT NULL,
			billing_invoice_id VARCHAR(50) NOT NULL DEFAULT '',
			billing_invoice_num VARCHAR(50) NOT NULL DEFAULT '',
			updated_at DATETIME NULL DEFAULT NULL,
			sent_at DATETIME NULL DEFAULT NULL,
			accepted_at DATETIME NULL DEFAULT NULL,
			accepted_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			accepted_source VARCHAR(20) NOT NULL DEFAULT '',
			approved_at DATETIME NULL DEFAULT NULL,
			approved_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			approved_fp VARCHAR(64) NOT NULL DEFAULT '',
			seal_hold VARCHAR(40) NOT NULL DEFAULT '',
			pv_test BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			pv_removed_at DATETIME NULL DEFAULT NULL,
			house_lines TINYINT(4) NOT NULL DEFAULT 0,
			PRIMARY KEY (id),
			KEY idx_created (created_at),
			KEY idx_status  (status),
			KEY idx_billing_status (billing_status),
			KEY idx_created_by (created_by),
			KEY idx_seal_hold (seal_hold),
			KEY idx_pv_test (pv_test),
			KEY idx_billing_doc (billing_doc_id)
		) {$charset};" );

		$jobs = self::jobs_table();
		dbDelta( "CREATE TABLE {$jobs} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT(20) UNSIGNED NOT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'queued',
			input_text LONGTEXT,
			image_urls LONGTEXT,
			context_json LONGTEXT,
			result_json LONGTEXT,
			error_msg TEXT,
			client_key VARCHAR(40) NOT NULL DEFAULT '',
			estimate_row BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY (id),
			KEY idx_user (user_id),
			KEY idx_status (status),
			KEY idx_key (client_key),
			KEY idx_created (created_at)
		) {$charset};" );

		// ── The app's own invoice document (the same columns as the estimate) ──
		$invoices = self::invoices_table();
		dbDelta( "CREATE TABLE {$invoices} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			invoice_number VARCHAR(50) NOT NULL DEFAULT '',
			source_estimate_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			customer_name VARCHAR(200) NOT NULL DEFAULT '',
			customer_org VARCHAR(200) NOT NULL DEFAULT '',
			customer_email VARCHAR(200) NOT NULL DEFAULT '',
			customer_phone VARCHAR(50) NOT NULL DEFAULT '',
			customer_street VARCHAR(200) NOT NULL DEFAULT '',
			customer_city VARCHAR(100) NOT NULL DEFAULT '',
			customer_state VARCHAR(50) NOT NULL DEFAULT '',
			customer_zip VARCHAR(20) NOT NULL DEFAULT '',
			customer_tax_no VARCHAR(60) NOT NULL DEFAULT '',
			salesperson VARCHAR(50) NOT NULL DEFAULT '',
			reference VARCHAR(100) NOT NULL DEFAULT '',
			items_json LONGTEXT NOT NULL,
			discount_type VARCHAR(10) NOT NULL DEFAULT 'none',
			discount_value DECIMAL(15,2) NOT NULL DEFAULT 0,
			tax_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			shipping_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			notes TEXT NULL,
			terms TEXT NULL,
			total_amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			amount_paid DECIMAL(15,2) NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			doc_date DATE NULL DEFAULT NULL,
			due_date DATE NULL DEFAULT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME NULL DEFAULT NULL,
			sent_at DATETIME NULL DEFAULT NULL,
			paid_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_number (invoice_number),
			KEY idx_status (status),
			KEY idx_source (source_estimate_id),
			KEY idx_created (created_at)
		) {$charset};" );

		$payments = self::payments_table();
		dbDelta( "CREATE TABLE {$payments} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			invoice_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			method VARCHAR(20) NOT NULL DEFAULT 'other',
			amount DECIMAL(15,2) NOT NULL DEFAULT 0,
			note VARCHAR(255) NOT NULL DEFAULT '',
			received_at DATE NULL DEFAULT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY idx_invoice (invoice_id)
		) {$charset};" );

		// Every change made to an estimate, or to a billing document, whichever way: who, when, which line, before and after
		// (ZEST_Changes). By hand it is written BEFORE the billing system is (state 'pending'), then marked saved or failed.
		// billing_id: "row:12" for an estimate that only this app had when it was changed. line_label: the
		// line's own name; crm_lead: where the change's CRM note got to (ZEST_Change_Note).
		$changes = self::line_changes_table();
		dbDelta( "CREATE TABLE {$changes} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			batch VARCHAR(64) NOT NULL DEFAULT '',
			created_at DATETIME NOT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			initials VARCHAR(8) NOT NULL DEFAULT '',
			doc_kind VARCHAR(10) NOT NULL DEFAULT 'estimate',
			billing_id VARCHAR(50) NOT NULL DEFAULT '',
			doc_number VARCHAR(40) NOT NULL DEFAULT '',
			line_no INT(11) NOT NULL DEFAULT 0,
			change_type VARCHAR(10) NOT NULL DEFAULT '',
			field VARCHAR(20) NOT NULL DEFAULT '',
			slot VARCHAR(40) NOT NULL DEFAULT '',
			option_id VARCHAR(40) NOT NULL DEFAULT '',
			before_text TEXT NULL,
			after_text TEXT NULL,
			before_amount DECIMAL(15,2) NULL DEFAULT NULL,
			after_amount DECIMAL(15,2) NULL DEFAULT NULL,
			reason VARCHAR(300) NOT NULL DEFAULT '',
			verified TINYINT(4) NOT NULL DEFAULT 0,
			state VARCHAR(10) NOT NULL DEFAULT 'pending',
			line_label VARCHAR(120) NOT NULL DEFAULT '',
			crm_lead BIGINT(20) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY idx_doc (doc_kind, billing_id),
			KEY idx_crm (crm_lead),
			KEY idx_batch (batch)
		) {$charset};" );

		// Each document's lines as last seen in the billing system: empty until the watch for changes made there is on.
		if ( class_exists( 'ZEST_Outside_Watch' ) ) {
			dbDelta( ZEST_Outside_Watch::schema( $charset ) );
		}

		// Re-assign batches: what was looked at, proposed, written and undone, with what each estimate was before.
		$reassign = self::reassign_table();
		dbDelta( "CREATE TABLE {$reassign} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			created_at DATETIME NOT NULL,
			created_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			state VARCHAR(20) NOT NULL DEFAULT 'scanning',
			generation BIGINT(20) NOT NULL DEFAULT 0,
			params LONGTEXT NULL,
			items LONGTEXT NULL,
			notices LONGTEXT NULL,
			applied_at DATETIME NULL DEFAULT NULL,
			applied_count INT(11) NOT NULL DEFAULT 0,
			undone_at DATETIME NULL DEFAULT NULL,
			undone_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY idx_state (state)
		) {$charset};" );

		// What the Document desk's line has sent to the billing system: one row per desk document or payment (ZEST_Desk_Catchup),
		// so that nothing is made there twice, even when the desk's own store is put back to an earlier copy.
		dbDelta( "CREATE TABLE {$wpdb->prefix}zest_desk_made (
			desk_id VARCHAR(40) NOT NULL,
			kind VARCHAR(10) NOT NULL DEFAULT '',
			number VARCHAR(40) NOT NULL DEFAULT '',
			state VARCHAR(10) NOT NULL DEFAULT 'sending',
			bill_id VARCHAR(64) NOT NULL DEFAULT '',
			bill_number VARCHAR(40) NOT NULL DEFAULT '',
			client_id VARCHAR(64) NOT NULL DEFAULT '',
			noted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (desk_id),
			KEY idx_state (state)
		) {$charset};" );

		// The estimates the Document desk stands in for while the billing system does not answer.
		if ( class_exists( 'ZEST_Away' ) ) {
			dbDelta( ZEST_Away::schema( $wpdb->prefix, $charset ) );
		}

		// Follow-ups: one row per ask, or per answer nobody asked for.
		$followups = '';
		if ( class_exists( 'ZEST_Followup' ) ) {
			$followups = ZEST_Followup::table();
			dbDelta( ZEST_Followup::schema( $wpdb->prefix, $charset ) );
		}
		if ( class_exists( 'ZEST_Reach' ) ) {
			dbDelta( ZEST_Reach::schema( $wpdb->prefix, $charset ) );
		}

		// Failsafe: only stamp the version once the tables really exist.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $estimates ) ) !== $estimates ) {
			error_log( 'Zorderz Estimates: schema install did not create the estimates table — not stamping version.' );
			return;
		}
		if ( '' !== $followups && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $followups ) ) !== $followups ) {
			error_log( 'Zorderz Estimates: schema install did not create the follow-ups table — not stamping version.' );
			return;
		}
		// A test estimate is told by its marks (ZEST_PV_Marks): without them the upgrade is not done, and runs again.
		if ( class_exists( 'ZEST_Privacy_View' ) ) {
			ZEST_Privacy_View::cols_changed();
			if ( true !== ZEST_Privacy_View::marks_state() ) {
				error_log( 'Zorderz Estimates: schema install did not add the test estimate columns — not stamping version.' );
				return;
			}
		}
		self::keep_printed_pay_names( (string) get_option( 'zest_db_version', '' ) );
		self::keep_desk_terms( (string) get_option( 'zest_db_version', '' ) );
		self::keep_patterns( (string) get_option( 'zest_db_version', '' ) );
		self::close_old_readings( (string) get_option( 'zest_db_version', '' ) );
		update_option( 'zest_db_version', self::DB_VERSION );
	}

	/**
	 * The four ways to pay that the paper of a site up to 2.1.2 named by itself become that site's own list, once, where it can
	 * be changed (Zorderz -> Settings). A new site names none until it lists its own. $was: the version of the tables it has.
	 */
	public static function keep_printed_pay_names( string $was ): void {
		if ( '' !== $was && version_compare( $was, '1.31.0', '<' ) ) {
			add_option( ZEST_Doc_Renderer::PAY_NAMES_OPT, array( 'PO', 'Check', 'ACH', 'Card' ) );
		}
	}

	/**
	 * The papers of a site up to 2.1.2 go on naming the place, the seller, and the reference as they did. The theme sees to
	 * that itself (ZDZ_Doc_Conventions::keep()); this is for a site whose apps are updated ahead of its theme. $was: the
	 * version of the tables it has.
	 */
	public static function keep_patterns( string $was ): void {
		if ( '' !== $was && version_compare( $was, '1.31.0', '<' ) ) {
			add_option( 'zdz_document_conventions_kept', 'before' );
		}
	}

	/**
	 * The usual terms a site up to 2.2 has typed stood on the Document desk's paper only, and go on standing there only until
	 * an administrator lets them on every paper (Zorderz -> Settings). $was: the version of the tables it has.
	 */
	public static function keep_desk_terms( string $was ): void {
		if ( '' !== $was && version_compare( $was, '1.32.0', '<' ) && '' !== trim( (string) get_option( 'zest_default_terms', '' ) ) ) {
			add_option( ZEST_Doc_Renderer::TERMS_FOR_OPT, 'desk' );
		}
	}

	/**
	 * What was read on a site up to 2.2 was shown once and is not known to wait: it is closed, so that no estimate that was made
	 * long ago comes up as one to look at. A page that waits for something else (a document that is read in, measurements, a
	 * test estimate's dictation) still gets its answer. $was: the version of the tables it has.
	 */
	public static function close_old_readings( string $was ): void {
		if ( '' !== $was && version_compare( $was, '1.33.0', '<' ) ) {
			global $wpdb;
			$wpdb->query( 'UPDATE ' . self::jobs_table() . " SET status = 'used' WHERE status IN ('done','error') AND client_key = '' AND context_json NOT LIKE '%\"_pv_test\"%' AND context_json NOT LIKE '%\"mode\":\"import\"%' AND context_json NOT LIKE '%\"mode\":\"measure\"%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table, fixed words
		}
	}

	/** Self-heal on a file overwrite that skipped activation. */
	public static function maybe_upgrade(): void {
		if ( version_compare( (string) get_option( 'zest_db_version', '0' ), self::DB_VERSION, '>=' ) ) {
			return;
		}
		self::install();
	}

	/**
	 * On zest_estimate_saved: an estimate somebody made here counts for their personal best (zdz_estimate_created, which
	 * ZDZ_Personal_Records hears). One that was read in from paper or from the billing system was not made now, a change of
	 * an old one is no new one, and a test estimate of a Privacy View account never comes this way.
	 */
	public static function tell_made( $row_id, $how = array() ): void {
		$uid = is_array( $how ) && 'dashboard' === ( $how['source'] ?? '' ) ? (int) ( $how['created_by'] ?? 0 ) : 0;
		if ( $uid > 0 ) {
			do_action( 'zdz_estimate_created', $uid, array( 'estimate_id' => (int) $row_id ) );
		}
	}

	/**
	 * Dates this user created an estimate in the past year — for the theme streak
	 * calculator. Returns the input unchanged when the table is absent. A test
	 * estimate is no working day.
	 */
	public static function active_dates( array $dates, int $user_id ): array {
		global $wpdb;
		$table = self::estimates_table();
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return $dates;
		}
		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT DATE(created_at) FROM {$table} WHERE created_by = %d AND created_at > DATE_SUB(NOW(), INTERVAL 365 DAY)" . ( class_exists( 'ZEST_Privacy_View' ) ? ZEST_Privacy_View::real_sql() : '' ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $table is $wpdb->prefix plus a fixed name, real_sql() one of two fixed texts
			$user_id
		) );
		return array_merge( $dates, $rows ?: array() );
	}
}
