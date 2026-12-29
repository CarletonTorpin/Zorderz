<?php
/**
 * ZANA_Estimates_File: the estimates of a span of dates as a CSV file, on Zorderz → Chat.
 *
 * From this site's hourly copy of the billing system, so a file of ten years asks that system nothing and calls no Ai. The file
 * holds the estimates the chat counts for the same dates (ZANA_Ledger_Figures): by the date on the estimate, archived ones in
 * and marked, deleted ones left out. Drafts are in it with their status; the chat counts them apart.
 *
 * Beside each stand the day it was accepted and the first invoice made from it, with the day that one was issued and the day
 * it was paid in full: what a study of a year needs to say how long each step takes. The first invoice is the one with the
 * earliest date; drafts, deleted ones, and ones of no amount aside, as in the chat's own answer about the stages (ZANA_Stage_Times).
 *
 * The page says how far the copy reaches. While its history is still loading the file is named "partial", so that a file
 * with a year missing is not taken for a whole one.
 *
 * It names customers and amounts: administrators only, with a nonce, written straight to the browser (nothing is kept on the
 * server), and the download is in the admin action log. The rows are read a page at a time, by date and number.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Estimates_File {

	const ACTION  = 'zana_estimates_file';
	const PAGE    = 1000;                 // rows a read
	const COLUMNS = array( 'estimate_id', 'estimate_number', 'customer_id', 'customer', 'town', 'estimate_date', 'status', 'accepted', 'invoiced', 'archived', 'amount', 'currency', 'lead_source', 'salesperson_code', 'changed_utc', 'accepted_date', 'invoices', 'first_invoice_number', 'first_invoice_date', 'first_invoice_paid_date' );

	public static function boot(): void {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'post' ) );
	}

	/** Y-m-d when it is a day of the calendar, else ''. */
	public static function day( $v ): string {
		$v = is_string( $v ) ? trim( $v ) : '';
		return preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m ) && (int) $m[1] >= 1900 && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $v : '';
	}

	/** Why these two days are no span; '' when they are. */
	public static function why_not( string $from, string $to ): string {
		if ( '' === $from || '' === $to ) {
			return __( 'Choose the first and the last day.', 'zorderz' );
		}
		return $from > $to ? __( 'The first day is after the last one.', 'zorderz' ) : '';
	}

	/** Has the copy of the estimates still a part of its history to load? */
	public static function partial( array $cov ): bool {
		return empty( $cov['complete'] );
	}

	public static function file_name( string $from, string $to, bool $partial ): string {
		return 'estimates-' . $from . '-to-' . $to . ( $partial ? '-partial' : '' ) . '.csv';
	}

	/** One row of the copy as the file's cells, in COLUMNS' order. */
	public static function cells( array $r, string $currency ): array {
		return array(
			(int) ( $r['estimate_id'] ?? 0 ),
			(string) ( $r['estimate_number'] ?? '' ),
			(int) ( $r['customer_id'] ?? 0 ),
			(string) ( $r['customer_name'] ?? '' ),
			(string) ( $r['city'] ?? '' ),
			substr( (string) ( $r['est_date'] ?? '' ), 0, 10 ),
			(string) ( $r['status_label'] ?? '' ),
			empty( $r['accepted'] ) ? 0 : 1,
			empty( $r['invoiced'] ) ? 0 : 1,
			2 === (int) ( $r['vis_state'] ?? 0 ) ? 1 : 0,
			number_format( (float) ( $r['amount'] ?? 0 ), 2, '.', '' ),
			$currency,
			(string) ( $r['lead_source'] ?? '' ),
			(string) ( $r['rep_code'] ?? '' ),
			(string) ( $r['fb_updated'] ?? '' ),
			substr( (string) ( $r['accepted_date'] ?? '' ), 0, 10 ),
			(int) ( $r['invoices'] ?? 0 ),
			(string) ( $r['first_number'] ?? '' ),
			substr( (string) ( $r['first_date'] ?? '' ), 0, 10 ),
			substr( (string) ( $r['first_paid'] ?? '' ), 0, 10 ),
		);
	}

	/** The rows after ( $day, $id ), at most PAGE of them; throws when the copy cannot be read. */
	private static function page( string $from, string $to, string $day, int $id ): array {
		global $wpdb;
		$t   = ZANA_Ledger_Store::table( 'estimates' );
		$out = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
			"SELECT estimate_id, estimate_number, customer_id, customer_name, city, est_date, status_label, accepted, invoiced, vis_state, amount, lead_source, rep_code, fb_updated, accepted_date
			   FROM {$t} WHERE vis_state <> 1 AND est_date >= %s AND est_date <= %s AND ( est_date > %s OR ( est_date = %s AND estimate_id > %d ) ) ORDER BY est_date, estimate_id LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the ledger's own table name
			$from, $to, $day, $day, $id, self::PAGE
		), ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		return is_array( $out ) ? self::with_invoices( $out ) : array();
	}

	/** These rows of estimates, each with how many invoices were made from it, and the first of them. */
	private static function with_invoices( array $rows ): array {
		global $wpdb;
		$ids = array_map( 'intval', array_column( $rows, 'estimate_id' ) );
		if ( ! $ids ) {
			return $rows;
		}
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$inv = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the app's own table
			'SELECT estimate_id, invoice_number, inv_date, CASE WHEN outstanding <= 0.004 THEN paid_date END AS paid FROM ' . ZANA_Ledger_Store::table( 'invoices' ) . " WHERE vis_state <> 1 AND status <> 0 AND amount > 0 AND estimate_id IN ( {$in} ) ORDER BY CASE WHEN inv_date IS NULL THEN 1 ELSE 0 END, inv_date, invoice_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the ledger's own table name; one %d for each id
			$ids
		), ARRAY_A );
		ZANA_Ledger_Figures::db_ok();
		$of = array();
		foreach ( (array) $inv as $i ) {
			$e        = (int) $i['estimate_id'];
			$of[ $e ] = $of[ $e ] ?? array( 'invoices' => 0, 'first_number' => $i['invoice_number'], 'first_date' => $i['inv_date'], 'first_paid' => $i['paid'] );
			$of[ $e ]['invoices']++;
		}
		return array_map( static function ( $r ) use ( $of ) { return $r + ( $of[ (int) $r['estimate_id'] ] ?? array() ); }, $rows );
	}

	/**
	 * Write the file to an open stream; how many estimates went into it. The first page is read before the first byte is
	 * written, so a copy that cannot be read is an error page and not a file that looks empty.
	 *
	 * @param resource $fh
	 */
	public static function write( $fh, string $from, string $to ): int {
		$currency = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::get( 'locale.currency', '' ) : '';
		$n        = 0;
		$rows     = self::page( $from, $to, $from, 0 );
		ZDZ_Csv::put( $fh, self::COLUMNS );
		while ( $rows ) {
			foreach ( $rows as $r ) {
				ZDZ_Csv::put( $fh, self::cells( $r, $currency ) );
				$n++;
			}
			$rows = count( $rows ) < self::PAGE ? array() : self::page( $from, $to, substr( (string) $r['est_date'], 0, 10 ), (int) $r['estimate_id'] );
		}
		return $n;
	}

	public static function post(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'zorderz' ), 403 );
		}
		check_admin_referer( self::ACTION );
		$from = self::day( wp_unslash( $_GET['from'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- day() takes a calendar day or nothing
		$to   = self::day( wp_unslash( $_GET['to'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- as above
		$why  = self::why_not( $from, $to );
		$cov  = ZANA_Copy_First::coverage();
		$cov  = is_array( $cov['estimates'] ?? null ) ? $cov['estimates'] : array();
		if ( '' === $why && (int) ( $cov['rows'] ?? 0 ) <= 0 ) {
			$why = __( 'The site holds no copy of the estimates yet.', 'zorderz' );
		}
		if ( '' !== $why ) {
			wp_die( esc_html( $why ), '', array( 'response' => 400, 'back_link' => true ) );
		}
		// Into a temporary stream first: a read that fails half way is an error page, never half a file.
		$fh = fopen( 'php://temp/maxmemory:4194304', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a stream, not a file of the site
		try {
			$n = self::write( $fh, $from, $to );
		} catch ( \Throwable $e ) {
			fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
			error_log( 'Zorderz Analytics: the estimates file could not be written (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			wp_die( esc_html__( 'The estimates could not be read just now. Try again.', 'zorderz' ), '', array( 'response' => 500, 'back_link' => true ) );
		}
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action( (int) get_current_user_id(), 'estimates_file', $from . ' ' . $to . ' (' . $n . ')', ZANA_APP_ID );
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::file_name( $from, $to, self::partial( $cov ) ) . '"' );
		echo "\xEF\xBB\xBF"; // spreadsheets read UTF-8 with the mark
		rewind( $fh );
		fpassthru( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- as above
		exit;
	}

	/** What the page says of the copy: how many, since when, up to when, and that a part is still loading. */
	public static function reach_words( array $cov, int $now ): string {
		$c = is_array( $cov['estimates'] ?? null ) ? $cov['estimates'] : array();
		if ( (int) ( $c['rows'] ?? 0 ) <= 0 ) {
			return __( 'The site holds no copy of the estimates yet. It is made once your billing system is connected (Zorderz → Settings, "Stored-data ledger").', 'zorderz' );
		}
		/* translators: %s: how many estimates */
		$out = array( sprintf( __( 'Estimates in the copy: %s.', 'zorderz' ), number_format_i18n( (int) $c['rows'] ) ), ZANA_Copy_First::source_line( ZANA_Copy_First::as_of( 'estimates', $cov ), $now ) );
		if ( self::partial( $c ) ) {
			$out[] = __( 'Its older years are still being loaded: a file made now can lack some, and is named "partial".', 'zorderz' );
		} elseif ( is_numeric( $c['loaded_from'] ?? null ) ) {
			/* translators: %s: a year */
			$out[] = sprintf( __( 'It begins in %s.', 'zorderz' ), (string) (int) $c['loaded_from'] );
		}
		if ( ! self::partial( $c ) && ( empty( $c['stages'] ) || empty( $cov['invoices']['stages'] ) ) ) {
			$out[] = __( 'The days of acceptance and the first invoices are still being filled in for older years: a file made now can lack some of them.', 'zorderz' );
		}
		return implode( ' ', $out );
	}

	/** The span and the button, under the facts on Zorderz → Chat. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cov   = ZANA_Copy_First::coverage();
		$today = (string) current_time( 'Y-m-d' );
		echo '<h2 id="zana-estimates-file">' . esc_html__( 'Estimates as a file', 'zorderz' ) . '</h2><p style="max-width:900px">' . esc_html__( 'Every estimate dated in a span of days, as a CSV file for a spreadsheet: number, customer, town, date, status, amount, lead source, and salesperson, with the day it was accepted, the first invoice made from it, and the day that was paid in full. Deleted estimates are left out. Nothing is asked of your billing system, and no Ai is used.', 'zorderz' ) . '</p>';
		echo '<p style="max-width:900px">' . esc_html( self::reach_words( $cov, ZANA_Ledger_Periods::now() ) ) . '</p>';
		if ( (int) ( $cov['estimates']['rows'] ?? 0 ) <= 0 ) {
			return;
		}
		echo '<form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '" />';
		wp_nonce_field( self::ACTION, '_wpnonce', false );
		echo '<p><label>' . esc_html__( 'First day', 'zorderz' ) . ' <input type="date" name="from" required value="' . esc_attr( substr( $today, 0, 4 ) . '-01-01' ) . '" /></label> '
			. '<label>' . esc_html__( 'Last day', 'zorderz' ) . ' <input type="date" name="to" required value="' . esc_attr( $today ) . '" /></label> ';
		submit_button( __( 'Download the file', 'zorderz' ), 'secondary', '', false );
		echo '</p><p class="description">' . esc_html__( 'It holds customers\' names and amounts: keep it where only the right people can open it.', 'zorderz' ) . '</p></form>';
	}
}
