<?php
/**
 * ZJOB_Project_Marks — what a person said about a Project that nothing else on the site can say, and the log of it.
 *
 *   installed_on / _by / _at     the day somebody marked the work finished, who, and when they said so
 *   closed_reason / _by / _at    why an administrator closed the Project out ('' = open; the reasons: ZJOB_Stage_Rules)
 *   test_mark                    what an administrator said: 'test', 'real', or '' = by the customer's name (ZJOB_Part_Tests)
 *   agr_state / _via / _on       the customer's agreement as a signed-in read last saw it ('' | signed | cancelled; online
 *   agr_refund_by / _seen_at     or on paper; the day), and the last day a refund is due (ZJOB_Part_Agreement)
 *
 * One row per Project in {prefix}zjob_project_marks; a Project nobody said anything of has none. The Project's own state
 * is not here: it follows its jobs (Zjob_Project), and a mark never changes it.
 *
 * TWO PEOPLE, TWO SCREENS. Every change carries `expect`: what the person's screen showed, as token() writes it
 * ("<state>|<installed day>|<closed reason>"). The change is one statement that holds only while the Project still reads
 * that way, so a screen left open, or a second person, never closes or marks on the strength of something that is no
 * longer true: change() then answers 'stale' and nothing is written.
 *
 * THE LOG ({prefix}zjob_project_log): one row per change, with who, when, what the screen showed and what stands now. Its
 * rows are never changed and never deleted.
 *
 * Times are UTC, days are the site's.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-stage-rules.php';

class ZJOB_Project_Marks {

	const DB_VERSION = '1.1.0';
	const OPT_DB     = 'zjob_marks_db_version';

	/** A row of a Project nobody said anything of. */
	const NONE = array(
		'installed_on' => '', 'installed_by' => 0, 'installed_at' => '', 'closed_reason' => '', 'closed_by' => 0, 'closed_at' => '',
		'agr_state' => '', 'agr_via' => '', 'agr_on' => '', 'agr_refund_by' => '', 'agr_seen_at' => '', 'test_mark' => '',
	);

	/** @var array<string,string>|null project id => what an administrator said of it, once a request */
	private static $tests = null;

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_marks';
	}

	public static function log_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_log';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		$t = self::table();
		$l = self::log_table();
		dbDelta( "CREATE TABLE {$t} (
			project_id CHAR(26) NOT NULL DEFAULT '',
			installed_on DATE NULL DEFAULT NULL,
			installed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			installed_at DATETIME NULL DEFAULT NULL,
			closed_reason VARCHAR(40) NOT NULL DEFAULT '',
			closed_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			closed_at DATETIME NULL DEFAULT NULL,
			agr_state VARCHAR(16) NOT NULL DEFAULT '',
			agr_via VARCHAR(8) NOT NULL DEFAULT '',
			agr_on DATE NULL DEFAULT NULL,
			agr_refund_by DATE NULL DEFAULT NULL,
			agr_seen_at DATETIME NULL DEFAULT NULL,
			test_mark VARCHAR(8) NOT NULL DEFAULT '',
			PRIMARY KEY  (project_id),
			KEY installed_on (installed_on)
		) {$c};" );
		dbDelta( "CREATE TABLE {$l} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			project_id CHAR(26) NOT NULL DEFAULT '',
			logged_at DATETIME NULL DEFAULT NULL,
			user_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			action VARCHAR(24) NOT NULL DEFAULT '',
			was_so VARCHAR(100) NOT NULL DEFAULT '',
			is_so VARCHAR(100) NOT NULL DEFAULT '',
			detail VARCHAR(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY project_id (project_id, id)
		) {$c};" );
		foreach ( array( $t, $l ) as $name ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $name ) ) !== $name ) {
				return; // the next request tries again
			}
		}
		update_option( self::OPT_DB, self::DB_VERSION, true );
	}

	public static function ready(): bool {
		return self::DB_VERSION === get_option( self::OPT_DB, '' );
	}

	/* ── reading ─────────────────────────────────────────────────────────────────────────────────────────── */

	/** A stored day as 'Y-m-d', '' for none. PURE. */
	public static function day( $v ): string {
		$v = substr( (string) $v, 0, 10 );
		return 1 === preg_match( '/\A[1-9]\d{3}-\d{2}-\d{2}\z/', $v ) ? $v : '';
	}

	/** A stored row, every column there and of its kind. PURE. */
	private static function shaped( array $r ): array {
		$out = array();
		foreach ( self::NONE as $k => $none ) {
			$v         = $r[ $k ] ?? $none;
			$out[ $k ] = is_int( $none ) ? (int) $v : (string) $v;
		}
		foreach ( array( 'installed_on', 'agr_on', 'agr_refund_by' ) as $k ) {
			$out[ $k ] = self::day( $out[ $k ] );
		}
		return $out;
	}

	/**
	 * What was said of each of these Projects: [ project id => row ], only those something was said of. Null when it could
	 * not be read.
	 *
	 * @param string[] $project_ids
	 */
	public static function rows( array $project_ids ): ?array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $project_ids ), 'strlen' ) ) );
		$out = array();
		if ( ! $ids || ! self::ready() ) {
			return $out;
		}
		foreach ( array_chunk( $ids, 300 ) as $part ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; one %s per id.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE project_id IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ), ARRAY_A );
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				return null;
			}
			foreach ( $rows as $r ) {
				$out[ (string) $r['project_id'] ] = self::shaped( $r );
			}
		}
		return $out;
	}

	/** The Projects somebody marked finished on a day from $from to $to, at most $limit. Null when they could not be read. @return string[]|null */
	public static function finished_between( string $from, string $to, int $limit ): ?array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array();
		}
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT project_id FROM ' . self::table() . ' WHERE installed_on >= %s AND installed_on <= %s LIMIT %d', $from, $to, max( 1, $limit ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; values are placeholders.
		return is_array( $ids ) && '' === (string) ( $wpdb->last_error ?? '' ) ? array_map( 'strval', $ids ) : null;
	}

	/** One Project's row; an empty one when nothing was said, or it could not be read. */
	public static function row( string $project_id ): array {
		return ( self::rows( array( $project_id ) ) ?? array() )[ $project_id ] ?? self::NONE;
	}

	/** Is there nothing more to do on it by what people said: marked finished, closed out, or the customer cancelled? PURE. */
	public static function is_over( array $row ): bool {
		return '' !== $row['installed_on'] || '' !== $row['closed_reason'] || 'cancelled' === $row['agr_state'];
	}

	/** Was it closed out for another reason than that the work was done? Then it is no finished work. PURE. */
	public static function is_dropped( array $row ): bool {
		return '' !== $row['closed_reason'] && 'finished' !== ZJOB_Stage_Rules::means( $row['closed_reason'] );
	}

	/* ── changing ────────────────────────────────────────────────────────────────────────────────────────── */

	/** What a screen shows of a Project, as one short text that every change sends back. PURE. */
	public static function token( string $state, array $row ): string {
		return $state . '|' . (string) ( $row['installed_on'] ?? '' ) . '|' . (string) ( $row['closed_reason'] ?? '' );
	}

	/** token() taken apart: { state, on, reason }, or null when it is not one. PURE. */
	public static function parse_token( string $t ): ?array {
		return 1 === preg_match( '/\A([a-z_]{1,20})\|(\d{4}-\d{2}-\d{2}|)\|([a-z0-9_]{0,40})\z/', $t, $m ) ? array( 'state' => $m[1], 'on' => $m[2], 'reason' => $m[3] ) : null;
	}

	/** What somebody is told whose screen is out of date. */
	public static function stale_words(): string {
		return __( 'This project changed since you opened it. Open it again and check before you save.', 'zorderz' );
	}

	/** Put these columns in SQL: "col = value" pieces and their values; null writes NULL. PURE. */
	private static function pieces( array $set ): array {
		$sql  = array();
		$args = array();
		foreach ( array_intersect_key( $set, self::NONE ) as $col => $v ) {
			if ( null === $v ) {
				$sql[] = $col . ' = NULL';
				continue;
			}
			$sql[]  = $col . ( is_int( $v ) ? ' = %d' : ' = %s' );
			$args[] = $v;
		}
		return array( implode( ', ', $sql ), $args );
	}

	/** A row to change: made empty when the Project has none yet. */
	private static function there( string $project_id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . self::table() . ' (project_id) VALUES (%s)', $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; the id is a placeholder.
	}

	/**
	 * Change what is said of a Project, while it still reads as the person's screen showed it, and log it.
	 *
	 * @param array  $set    column => value (null clears it)
	 * @param string $expect the token the screen carried
	 * @return string 'ok' | 'stale' | 'invalid' (no token) | 'error'
	 */
	public static function change( string $project_id, string $expect, array $set, int $user_id, string $action, string $detail = '' ): string {
		global $wpdb;
		$want = self::parse_token( $expect );
		if ( null === $want || '' === $project_id || ! $set || ! self::ready() || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return 'invalid';
		}
		self::there( $project_id );
		list( $sql, $args ) = self::pieces( $set );
		$args = array_merge( $args, array( $project_id, $want['on'], $want['reason'], $project_id, $want['state'] ) );
		$n    = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET {$sql} WHERE project_id = %s AND COALESCE( CONCAT( installed_on, '' ), '' ) = %s AND closed_reason = %s AND EXISTS ( SELECT 1 FROM " . Zdz_Flow_DB::work_items() . ' wi WHERE wi.id = %s AND wi.state = %s )', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the app's own tables; $sql holds this class's own column names (NONE) and placeholders.
		if ( false === $n ) {
			return 'error';
		}
		if ( 0 === (int) $n ) {
			return 'stale';
		}
		self::log( $project_id, $user_id, $action, $expect, self::token( $want['state'], self::row( $project_id ) ), $detail );
		return 'ok';
	}

	/** Keep what was learned of the customer's agreement: nobody said it on a screen, so there is no screen to be out of date. */
	public static function keep_agreement( string $project_id, array $set ): bool {
		global $wpdb;
		$set = array_intersect_key( $set, array( 'agr_state' => 1, 'agr_via' => 1, 'agr_on' => 1, 'agr_refund_by' => 1, 'agr_seen_at' => 1 ) );
		if ( '' === $project_id || ! $set || ! self::ready() ) {
			return false;
		}
		self::there( $project_id );
		list( $sql, $args ) = self::pieces( $set );
		return false !== $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . " SET {$sql} WHERE project_id = %s", array_merge( $args, array( $project_id ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the class's own table; $sql holds its own column names and placeholders.
	}

	/** What administrators said of a Project being a test: 'test' | 'real' | '' (nobody did, or it could not be read). */
	public static function test_mark( string $project_id ): string {
		global $wpdb;
		if ( null === self::$tests ) {
			$rows        = self::ready() ? $wpdb->get_results( 'SELECT project_id, test_mark FROM ' . self::table() . " WHERE test_mark <> '' LIMIT 5000", ARRAY_A ) : array(); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; no input in the query.
			self::$tests = is_array( $rows ) ? array_column( $rows, 'test_mark', 'project_id' ) : array();
		}
		return (string) ( self::$tests[ $project_id ] ?? '' );
	}

	/** Keep what an administrator says of it, and log it. False when it could not be saved. @param string $say 'test' | 'real' | '' */
	public static function say_test( string $project_id, string $say, int $user_id ): bool {
		global $wpdb;
		if ( '' === $project_id || ! in_array( $say, array( 'test', 'real', '' ), true ) || ! self::ready() || ! class_exists( 'Zjob_Project' ) ) {
			return false;
		}
		$p = Zjob_Project::get_raw( $project_id );
		if ( ! $p ) {
			return false;
		}
		self::there( $project_id );
		$row = self::row( $project_id );
		if ( $row['test_mark'] === $say ) {
			return true;
		}
		$ok = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET test_mark = %s WHERE project_id = %s', $say, $project_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; values are placeholders.
		self::$tests = null;
		if ( false === $ok || self::row( $project_id )['test_mark'] !== $say ) {
			return false;
		}
		$token = self::token( (string) ( $p['state'] ?? '' ), $row );
		self::log( $project_id, $user_id, 'test_mark', $token, $token, $say );
		return true;
	}

	/** Forget what this request found out. */
	public static function flush_memo(): void {
		self::$tests = null;
	}

	/** Count what somebody did in the platform's Usage view; never on a test Project. */
	public static function count( string $what, string $project_id ): void {
		if ( class_exists( 'ZDZ_Usage' ) && ! ( class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test( $project_id ) ) ) {
			ZDZ_Usage::record( 'jobs', $what );
		}
	}

	/* ── the log ─────────────────────────────────────────────────────────────────────────────────────────── */

	private static function log( string $project_id, int $user_id, string $action, string $was, string $is, string $detail ): void {
		global $wpdb;
		$cut = static function ( string $s, int $n ): string {
			return function_exists( 'mb_substr' ) ? mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
		};
		$ok = $wpdb->insert( self::log_table(), array( 'project_id' => $project_id, 'logged_at' => current_time( 'mysql', true ), 'user_id' => $user_id, 'action' => $cut( $action, 24 ), 'was_so' => $cut( $was, 100 ), 'is_so' => $cut( $is, 100 ), 'detail' => $cut( $detail, 190 ) ) );
		if ( ! $ok ) {
			error_log( 'Zorderz Jobs: a change to a Project was made, and could not be written to its log.' );
		}
	}

	/** The newest changes of a Project first: { at (UTC), user_id, action, was_so, detail }. */
	public static function history( string $project_id, int $limit = 10 ): array {
		global $wpdb;
		if ( '' === $project_id || ! self::ready() ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT logged_at, user_id, action, was_so, detail FROM ' . self::log_table() . ' WHERE project_id = %s ORDER BY id DESC LIMIT %d', $project_id, max( 1, min( 50, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; values are placeholders.
		return array_map( static function ( $r ) {
			return array( 'at' => (string) $r['logged_at'], 'user_id' => (int) $r['user_id'], 'action' => (string) $r['action'], 'was_so' => (string) $r['was_so'], 'detail' => (string) $r['detail'] );
		}, is_array( $rows ) ? $rows : array() );
	}
}
