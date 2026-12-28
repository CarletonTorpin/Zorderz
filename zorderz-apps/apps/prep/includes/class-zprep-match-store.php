<?php
/**
 * Zorderz Prep: what is kept about each job's check (ZPREP_Match).
 *
 * One row per job: the last answer and why, the bill's counts and dates as they were then, how many pieces Prep read from
 * the notes of that record, and a release with who gave it. No name, no address, no amount and no word of a note is in it:
 * numbers, counts and fingerprints.
 *
 * A row is only ever made by a check the billing system answered for, so its `checked_at` is always such a time. It is
 * written when something moved, not each time a queue is built.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Match_Store {

	const TABLE       = 'zprep_match';
	const SCHEMA_OPT  = 'zprep_match_schema';
	const DB_SCHEMA   = 1;
	const KEEP_DAYS   = 200; // a job not checked for this long left every list long ago
	const HISTORY_MAX = 20;
	const REFRESH_S   = 300; // an answer that did not move still has its time brought up to date this often

	/** Injected in tests: what makes or widens the table from schema_sql() (on a site, dbDelta()). */
	public static $delta = null;

	public static function table_name(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/** The table, as dbDelta() is handed it. */
	public static function schema_sql(): string {
		global $wpdb;
		$table   = self::table_name();
		$charset = $wpdb->get_charset_collate();
		return "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			job_key VARCHAR(80) NOT NULL DEFAULT '',
			est_number VARCHAR(40) NOT NULL DEFAULT '',
			lead_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			answer VARCHAR(10) NOT NULL DEFAULT '',
			codes VARCHAR(160) NOT NULL DEFAULT '',
			fp CHAR(40) NOT NULL DEFAULT '',
			lead_fp CHAR(40) NOT NULL DEFAULT '',
			release_fp CHAR(40) NOT NULL DEFAULT '',
			bill_json TEXT NULL,
			rows_total INT(11) NOT NULL DEFAULT -1,
			rows_fp CHAR(40) NOT NULL DEFAULT '',
			released_fp CHAR(40) NOT NULL DEFAULT '',
			released_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			released_at DATETIME NULL DEFAULT NULL,
			people INT(11) NOT NULL DEFAULT 0,
			history TEXT NULL,
			first_seen DATETIME NOT NULL,
			checked_at DATETIME NOT NULL,
			changed_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY job_key (job_key),
			KEY checked_at (checked_at)
		) {$charset};";
	}

	public static function migrate(): void {
		if ( is_callable( self::$delta ) ) {
			call_user_func( self::$delta, self::schema_sql() );
		} else {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			dbDelta( self::schema_sql() );
		}
		if ( self::is_there() ) {
			update_option( self::SCHEMA_OPT, self::DB_SCHEMA, false );
		}
	}

	private static function is_there(): bool {
		global $wpdb;
		return self::table_name() === (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table_name() ) );
	}

	/** Is the table there to be used? An update dropped over an install makes it on the first use; a try that failed is not repeated for five minutes. */
	public static function ready(): bool {
		if ( (int) get_option( self::SCHEMA_OPT, 0 ) >= self::DB_SCHEMA ) {
			return true;
		}
		if ( false !== get_transient( 'zprep_match_no_table' ) ) {
			return false;
		}
		self::migrate();
		if ( (int) get_option( self::SCHEMA_OPT, 0 ) >= self::DB_SCHEMA ) {
			return true;
		}
		set_transient( 'zprep_match_no_table', 1, 5 * MINUTE_IN_SECONDS );
		return false;
	}

	/** The kept rows for these job keys, by key. */
	public static function rows_for( array $keys ): array {
		global $wpdb;
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ), 'strlen' ) ) );
		if ( ! $keys || ! self::ready() ) {
			return array();
		}
		$in   = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM `' . self::table_name() . "` WHERE job_key IN ({$in})", ...$keys ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; every IN-list item is a placeholder.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['job_key'] ] = $r;
		}
		return $out;
	}

	private static function at( int $now ): string {
		return gmdate( 'Y-m-d H:i:s', $now );
	}

	/** One more line in a job's history, the oldest dropping off. */
	private static function history( ?string $was, array $entry ): string {
		$h   = json_decode( (string) $was, true );
		$h   = is_array( $h ) ? $h : array();
		$h[] = $entry;
		return (string) wp_json_encode( array_slice( $h, -self::HISTORY_MAX ) );
	}

	/**
	 * Keep one check.
	 *
	 * @param array      $c     ZPREP_Match::check_one().
	 * @param array|null $row   the row kept under its key.
	 * @param array      $doc   the bill's side it was made from.
	 * @param bool       $fresh was the billing system asked for this check? When not, `checked_at` (when it last answered)
	 *                          and the kept bill stay as they are, and such a check never makes a job matched that was not.
	 * @param array      $job   the queue card, when there is one (how its documents are found again).
	 */
	public static function keep( array $c, ?array $row, array $doc, int $now, bool $fresh = true, array $job = array() ): void {
		global $wpdb;
		if ( '' === (string) $c['key'] || ! empty( $c['kept'] ) || ( ! $row && ! $fresh ) || ! self::ready() ) {
			return;
		}
		$codes = substr( implode( ',', (array) $c['codes'] ), 0, 160 );
		$data  = array(
			'est_number' => substr( (string) $c['est_number'], 0, 40 ),
			'lead_id'    => (int) $c['lead_id'],
			'answer'     => (string) $c['answer'],
			'codes'      => $codes,
			'fp'         => (string) $c['fp'],
			'lead_fp'    => (string) $c['lead_fp'],
			'release_fp' => (string) $c['release_fp'],
			'bill_json'  => (string) wp_json_encode( ZPREP_Match::doc_kept( ZPREP_Match::doc_seen( $doc, $row, $now ), $job ) ),
			'people'     => (int) $c['people'],
			'checked_at' => self::at( $now ),
		);
		$entry = array( 't' => self::at( $now ), 'a' => $data['answer'], 'c' => $codes );
		if ( ! $row ) {
			$data['job_key']    = (string) $c['key'];
			$data['first_seen'] = self::at( $now );
			$data['changed_at'] = self::at( $now );
			$data['history']    = self::history( null, $entry );
			// Two builds of one queue may both make the row: the second is refused by the key, and says nothing about it.
			$quiet = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : null;
			$wpdb->insert( self::table_name(), $data );
			if ( null !== $quiet ) {
				$wpdb->suppress_errors( $quiet );
			}
			return;
		}
		$moved = false;
		foreach ( array( 'answer', 'codes', 'fp', 'release_fp' ) as $k ) {
			$moved = $moved || (string) $row[ $k ] !== $data[ $k ];
		}
		if ( ! $fresh ) {
			if ( ! $moved || ( ZPREP_Match::MATCHED === $data['answer'] && ZPREP_Match::MATCHED !== (string) $row['answer'] ) ) {
				return;
			}
			unset( $data['checked_at'], $data['bill_json'] );
		} elseif ( ! $moved && $now - (int) strtotime( (string) $row['checked_at'] . ' UTC' ) < self::REFRESH_S ) {
			return;
		}
		if ( $moved ) {
			$data['changed_at'] = self::at( $now );
			$data['history']    = self::history( (string) ( $row['history'] ?? '' ), $entry );
		}
		$wpdb->update( self::table_name(), $data, array( 'job_key' => (string) $c['key'] ) );
	}

	/** Keep how many pieces Prep read from the notes of this record, so that the next check can hold it to the bill. */
	public static function keep_rows( string $key, string $fp, int $total ): void {
		global $wpdb;
		if ( '' !== $key && self::ready() ) {
			$wpdb->update( self::table_name(), array( 'rows_total' => $total, 'rows_fp' => $fp ), array( 'job_key' => $key ) );
		}
	}

	/**
	 * Release a job as it stands, or take that back. $release_fp is the one the manager was shown: a record that moved since
	 * is not released by a late press.
	 *
	 * @return string '' when done, else why not: 'gone' | 'moved' | 'db'
	 */
	public static function release( string $key, string $release_fp, int $uid, int $now, bool $undo = false ): string {
		global $wpdb;
		$row = self::rows_for( array( $key ) )[ $key ] ?? null;
		if ( ! $row ) {
			return self::ready() ? 'gone' : 'db';
		}
		$when = self::at( $now );
		if ( $undo ) {
			$n = $wpdb->query( $wpdb->prepare(
				'UPDATE `' . self::table_name() . "` SET released_fp = '', released_by = 0, released_at = NULL, changed_at = %s, history = %s WHERE job_key = %s", // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; values are placeholders.
				$when,
				self::history( (string) $row['history'], array( 't' => $when, 'a' => 'took back', 'u' => $uid ) ),
				$key
			) );
			return false === $n ? 'db' : '';
		}
		if ( '' === $release_fp || (string) $row['release_fp'] !== $release_fp || ! ZPREP_Match::can_release( array( 'key' => $key, 'codes' => explode( ',', (string) $row['codes'] ) ) ) ) {
			return 'moved';
		}
		// The fingerprint is in the WHERE too: a check that lands between the read above and this write is not released by it.
		$n = $wpdb->query( $wpdb->prepare(
			'UPDATE `' . self::table_name() . '` SET released_fp = %s, released_by = %d, released_at = %s, changed_at = %s, history = %s WHERE job_key = %s AND release_fp = %s', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; values are placeholders.
			$release_fp,
			$uid,
			$when,
			$when,
			self::history( (string) $row['history'], array( 't' => $when, 'a' => 'released', 'u' => $uid, 'c' => (string) $row['codes'] ) ),
			$key,
			$release_fp
		) );
		if ( false === $n ) {
			return 'db';
		}
		return $n > 0 ? '' : 'moved';
	}

	/** Once a day: a job not checked for KEEP_DAYS leaves the table. */
	public static function prune( int $now ): void {
		global $wpdb;
		if ( false !== get_transient( 'zprep_match_pruned' ) || ! self::ready() ) {
			return;
		}
		set_transient( 'zprep_match_pruned', 1, DAY_IN_SECONDS );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM `' . self::table_name() . '` WHERE checked_at < %s', self::at( $now - self::KEEP_DAYS * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a class constant; the date is a placeholder.
	}
}
