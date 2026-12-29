<?php
/**
 * ZPREP_Marks — what happened to a job in Prep, one row for each thing and job:
 *
 *   printed    its cut sheets were printed (when, the last time)
 *   kept       a person put it back in the list after the list had let it go
 *   sent       the list's card a finished cut came from: the lead and the number the cut is recorded under, so that a card
 *              that goes by an invoice's number is known to be cut too
 *   finished   its cut list is done, and the other apps have been told (zprep_cut_finished): once
 *
 * A row is one statement each way (UNIQUE on the thing and the job), so two people pressing at the same moment lose
 * nothing, and "the first time" is said to one of them only.
 *
 * A job is known here by "est:<estimate number>", "lead:<CRM lead>", "inv:<invoice number>" (estimates and invoices are
 * numbered apart), or "project:<id>" for one that only the Jobs app has.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Marks {

	const TABLE = 'zprep_job_marks';

	const PRINTED  = 'printed';
	const KEPT     = 'kept';
	const SENT     = 'sent';
	const FINISHED = 'finished';

	/** Older marks are let go: nothing in the list is that old. */
	const KEEP_DAYS = 400;

	/** When prints began to be recorded here (unix), set by migrate(). */
	const SINCE_OPT = 'zprep_prints_since';

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	public static function migrate(): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( self::schema_sql() );
		if ( (int) get_option( self::SINCE_OPT, 0 ) <= 0 ) {
			update_option( self::SINCE_OPT, time(), false );
		}
	}

	/** The table, as dbDelta() is handed it. */
	public static function schema_sql(): string {
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			mark VARCHAR(16) NOT NULL DEFAULT '',
			job_key VARCHAR(80) NOT NULL DEFAULT '',
			lead_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			source_job VARCHAR(64) NOT NULL DEFAULT '',
			marked_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			marked_at INT(10) UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY mark_job (mark, job_key),
			KEY idx_at (marked_at)
		) {$charset};";
	}

	/** A key as it is stored, or '' when it is not one. PURE. */
	public static function clean_key( string $key ): string {
		$key = trim( $key );
		return preg_match( '/\A(est|lead|inv|project):[^\x00-\x1F<>"\'\\\\]{1,64}\z/u', $key ) ? substr( $key, 0, 80 ) : '';
	}

	/** The keys of a job from its parts, estimate number first. PURE. */
	public static function keys( int $lead_id, string $number, string $invoice = '' ): array {
		$out = array();
		if ( '' !== trim( $number ) ) {
			$out[] = preg_match( '/\A(est|lead|inv|project):/', trim( $number ) ) ? trim( $number ) : 'est:' . trim( $number );
		}
		if ( '' !== trim( $invoice ) ) {
			$out[] = 'inv:' . trim( $invoice );
		}
		if ( $lead_id > 0 ) {
			$out[] = 'lead:' . $lead_id;
		}
		return array_values( array_unique( array_filter( array_map( array( __CLASS__, 'clean_key' ), $out ), 'strlen' ) ) );
	}

	/**
	 * Set a mark on a job.
	 *
	 * @return bool is this the first time? (A mark that was there keeps its row and takes the new time.)
	 */
	public static function set( string $mark, string $key, int $uid, int $lead_id = 0, string $source_job = '' ): bool {
		global $wpdb;
		$key = self::clean_key( $key );
		if ( '' === $key ) {
			return false;
		}
		$table = self::table_name();
		$now   = time();
		$first = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$table}` (mark, job_key, lead_id, source_job, marked_by, marked_at) VALUES (%s, %s, %d, %s, %d, %d)", $mark, $key, max( 0, $lead_id ), substr( $source_job, 0, 64 ), $uid, $now ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is $wpdb->prefix plus a class constant; values are placeholders.
		if ( 1 === (int) $first ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$table}` WHERE marked_at < %d", $now - self::KEEP_DAYS * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
			return true;
		}
		$wpdb->query( $wpdb->prepare( "UPDATE `{$table}` SET lead_id = %d, source_job = %s, marked_by = %d, marked_at = %d WHERE mark = %s AND job_key = %s", max( 0, $lead_id ), substr( $source_job, 0, 64 ), $uid, $now, $mark, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		return false;
	}

	/** Which of these jobs have the mark: [ key => { at, lead_id, source_job } ]. */
	public static function of( string $mark, array $keys ): array {
		global $wpdb;
		$keys = array_values( array_unique( array_filter( array_map( static function ( $k ) { return self::clean_key( (string) $k ); }, $keys ), 'strlen' ) ) );
		$out  = array();
		foreach ( array_chunk( $keys, 200 ) as $some ) {
			$in   = implode( ',', array_fill( 0, count( $some ), '%s' ) );
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT job_key, lead_id, source_job, marked_at FROM `' . self::table_name() . "` WHERE mark = %s AND job_key IN ({$in})", array_merge( array( $mark ), $some ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; every item of the list is a placeholder.
			foreach ( (array) $rows as $r ) {
				$out[ (string) $r['job_key'] ] = array( 'at' => (int) $r['marked_at'], 'lead_id' => (int) $r['lead_id'], 'source_job' => (string) $r['source_job'] );
			}
		}
		return $out;
	}

	/** Take marks off a job. */
	public static function forget( array $marks, array $keys ): void {
		global $wpdb;
		foreach ( $marks as $mark ) {
			foreach ( $keys as $key ) {
				$key = self::clean_key( (string) $key );
				if ( '' !== $key ) {
					$wpdb->delete( self::table_name(), array( 'mark' => (string) $mark, 'job_key' => $key ), array( '%s', '%s' ) );
				}
			}
		}
	}
}
