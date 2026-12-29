<?php
/**
 * ZNOTE_DB - the tables behind Notes.
 *
 *   {prefix}zdz_notes      one row a note: who wrote it, the words, the job it is about (anchor), who it is for (share),
 *                          when it comes up (when_kind, when_date, and when_by: who set it), where it was started (origin)
 *                          and the phone's fix if there was one, the marketing it was written at (mkt_ref 'signs:13', why,
 *                          metres), and how far the optional reader has got with it. A removed note keeps its row. A
 *                          job's id is text (26 characters today), so anchor_id is a text column, '' for no job.
 *   {prefix}zdz_note_done  who pressed Done on which reminder. Done is per person: a note on a job stays for the others.
 *   {prefix}zdz_note_log   what changed and who changed it; an edit keeps the earlier words here.
 *
 * Every read and write asks ready() first, so a missing table says "not set up yet", never an empty list.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_DB {

	const VERSION = '1.0.0';
	const OPTION  = 'znote_db_version';

	/** An install that could not finish is tried again after RETRY_S, not on every page. */
	const RETRY   = 'znote_db_retry';
	const RETRY_S = 300;

	public static function notes(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_notes';
	}

	public static function done(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_note_done';
	}

	public static function log(): string {
		global $wpdb;
		return $wpdb->prefix . 'zdz_note_log';
	}

	public static function ready(): bool {
		return self::VERSION === (string) get_option( self::OPTION, '' );
	}

	/** On every load: an app replaced by upload is not re-activated. */
	public static function maybe_install(): void {
		if ( self::ready() || get_transient( self::RETRY ) ) {
			return;
		}
		self::install();
	}

	/**
	 * zdz_sealed_scan_sources: the notes that are on a job, where a code belongs with the job (ZDZ_Sealed_Scan). What
	 * somebody notes for themselves is theirs and is left alone, as when they write it.
	 */
	public static function scan_sources( $s ): array {
		$s                = is_array( $s ) ? $s : array();
		$s['znote_notes'] = array(
			'app'   => __( 'Notes', 'zorderz' ),
			'what'  => __( 'Notes on a project', 'zorderz' ),
			'table' => self::notes(),
			'cols'  => array( 'body' => 'text' ),
			'also'  => array( 'anchor_kind', 'anchor_id' ),
			'only'  => static function ( $r ) {
				return 'project' === $r['anchor_kind'] && '' !== $r['anchor_id'];
			},
			'scope' => static function ( $r ) {
				return array( 'job', 'p' . $r['anchor_id'] );
			},
		);
		return $s;
	}

	public static function install(): void {
		global $wpdb;
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$c = $wpdb->get_charset_collate();
		$n = self::notes();
		$d = self::done();
		$l = self::log();
		dbDelta( "CREATE TABLE {$n} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  author_id bigint(20) unsigned NOT NULL DEFAULT 0,
  body text NOT NULL,
  anchor_kind varchar(16) NOT NULL DEFAULT '',
  anchor_id varchar(64) NOT NULL DEFAULT '',
  anchor_why varchar(16) NOT NULL DEFAULT '',
  share varchar(8) NOT NULL DEFAULT 'me',
  when_kind varchar(16) NOT NULL DEFAULT 'none',
  when_date date NULL DEFAULT NULL,
  when_set_at datetime NULL DEFAULT NULL,
  when_by varchar(8) NOT NULL DEFAULT '',
  origin varchar(16) NOT NULL DEFAULT '',
  lat decimal(10,7) NULL DEFAULT NULL,
  lng decimal(10,7) NULL DEFAULT NULL,
  acc float NULL DEFAULT NULL,
  mkt_ref varchar(40) NOT NULL DEFAULT '',
  mkt_why varchar(8) NOT NULL DEFAULT '',
  mkt_m smallint(5) unsigned NULL DEFAULT NULL,
  read_state varchar(12) NOT NULL DEFAULT 'none',
  read_json text NULL,
  read_after datetime NULL DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  edited_at datetime NULL DEFAULT NULL,
  deleted_at datetime NULL DEFAULT NULL,
  deleted_by bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  KEY by_anchor (anchor_kind,anchor_id),
  KEY by_author (author_id,created_at),
  KEY by_when (when_kind,when_date),
  KEY by_mkt (mkt_ref),
  KEY by_read (read_state,read_after)
) {$c};" );
		dbDelta( "CREATE TABLE {$d} (
  note_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  done_at datetime NOT NULL,
  PRIMARY KEY  (note_id,user_id),
  KEY by_user (user_id)
) {$c};" );
		dbDelta( "CREATE TABLE {$l} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  note_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  logged_at datetime NOT NULL,
  action varchar(16) NOT NULL DEFAULT '',
  was text NULL,
  PRIMARY KEY  (id),
  KEY by_note (note_id)
) {$c};" );

		// Ready only once each table really answers with the columns the app writes: a table that could not be made or
		// changed must never leave Notes saying "ready" while every save fails.
		if ( self::answers( $n, 'when_by, mkt_ref, mkt_m, read_after' ) && self::answers( $d, 'done_at' ) && self::answers( $l, 'logged_at, was' ) ) {
			delete_transient( self::RETRY );
			update_option( self::OPTION, self::VERSION );
			return;
		}
		set_transient( self::RETRY, 1, self::RETRY_S );
	}

	/** Do these columns of this table answer? No database error text ever reaches a page. */
	private static function answers( string $table, string $columns ): bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the table and column names are written out in install(), nothing from a request
		$wpdb->get_results( "SELECT {$columns} FROM {$table} LIMIT 1" );
		$ok = '' === (string) $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		return $ok;
	}

	/**
	 * The company's data file (Zorderz, Company Data): a "Just you" note is its writer's alone, so it does not go in, and
	 * neither does the history of changes, which keeps earlier words. Notes shared on a job do, without where their
	 * writer stood and without what the reader told the writer.
	 *
	 * @param array  $rows  A table's rows, about to go into the file.
	 * @param string $table The table, without the site's prefix.
	 */
	public static function export_rows( $rows, $table = '' ) {
		if ( ! is_array( $rows ) ) {
			return $rows;
		}
		if ( 'zdz_notes' === $table ) {
			$out = array();
			foreach ( $rows as $r ) {
				if ( is_array( $r ) && 'job' === ( $r['share'] ?? '' ) ) {
					$out[] = array_merge( $r, array( 'lat' => null, 'lng' => null, 'acc' => null, 'read_state' => 'none', 'read_json' => null, 'read_after' => null ) );
				}
			}
			return $out;
		}
		if ( 'zdz_note_log' === $table ) {
			return array();
		}
		if ( 'zdz_note_done' === $table && $rows ) {
			global $wpdb;
			$t      = self::notes();
			$shared = array_flip( array_map( 'intval', (array) $wpdb->get_col( "SELECT id FROM {$t} WHERE share = 'job'" ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- this app's own table name
			return array_values( array_filter( $rows, static function ( $r ) use ( $shared ) {
				return is_array( $r ) && isset( $shared[ (int) ( $r['note_id'] ?? 0 ) ] );
			} ) );
		}
		return $rows;
	}
}
