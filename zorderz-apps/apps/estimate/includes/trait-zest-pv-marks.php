<?php
/**
 * ZEST_PV_Marks - the two marks of a test estimate, and who may see one (part of ZEST_Privacy_View).
 *
 * An account in Privacy View may be let make test estimates (ZEST_PV_Test). Such an estimate is an ordinary row of this
 * app's table with two marks on the row itself:
 *
 *   pv_test        the account's user id on a test estimate, 0 on every other one. Written in the insert that makes the
 *                  row, by ZEST_PV_Test and nowhere else: never from a request, never changed afterwards.
 *   pv_removed_at  when it was removed. The row is kept, hidden from everyone, so its id is never another estimate's.
 *
 *   who sees one   the account itself, and the administrator who may message it (ZDZ_Privacy_View::dm_partner()), read
 *                  at the moment of use and never stored. Nobody else: not another administrator, not the shared
 *                  device. With no viewer (cron) nobody. A removed one: nobody at all.
 *   every list     of estimates leaves test ones out, for those two as well (real_sql()): a test is in no count, no
 *                  total, no follow-up and no look-up. The two have a list of their own (ZEST_PV_Test::rows()).
 *   the data file  of the company, which every administrator can make, holds none either (export_rows()): on another site
 *                  a mark would name another person, and a Zorderz without the columns would take the row for a real one.
 *
 * In doubt, closed. The columns themselves are asked, never the version stamp, which a rollback or a failed upgrade can
 * leave behind them. A question the database did not answer counts as "they are there": every filter stays on, and a
 * statement that names a column that is not there fails rather than shows a test estimate. A row whose mark cannot be
 * read is shown to nobody.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

trait ZEST_PV_Marks {

	/** @var bool|null are the two columns there: kept for the request once the database answered */
	private static $marks = null;

	/** @var array[] the marks of rows that were read without them, by row id, for this request */
	private static $marked = array();

	/* ================================================================== who */

	/** The administrator who may message the account, read now; 0 when none is chosen or nobody can be asked. */
	public static function admin_id(): int {
		try {
			return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? max( 0, (int) ZDZ_Privacy_View::dm_partner() ) : 0;
		} catch ( \Throwable $e ) {
			return 0;   // closed: then only the account itself
		}
	}

	/** May $viewer see an estimate whose mark is $pv? Every one that is no test: yes, as far as this rule goes. */
	public static function sees( int $pv, int $viewer ): bool {
		if ( $pv <= 0 ) {
			return true;
		}
		return $viewer > 0 && ( $viewer === $pv || $viewer === self::admin_id() );
	}

	/* ================================================================== the columns */

	/** Are the two columns there? true, false, or null when the database did not answer (asked again next time). */
	public static function marks_state(): ?bool {
		if ( null !== self::$marks ) {
			return self::$marks;
		}
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return false;   // no database: no test estimate
		}
		try {
			$cols = $wpdb->get_col( 'SHOW COLUMNS FROM ' . ZEST_DB::estimates_table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
			$bad  = '' !== (string) ( $wpdb->last_error ?? '' );
		} catch ( \Throwable $e ) {
			$bad = true;
		}
		if ( $bad ) {
			return null;
		}
		$cols = array_map( 'strval', is_array( $cols ) ? $cols : array() );
		return self::$marks = in_array( 'pv_test', $cols, true ) && in_array( 'pv_removed_at', $cols, true );
	}

	/** Do the estimates carry the two marks? Yes also when the database did not say. */
	public static function has_col(): bool {
		return false !== self::marks_state();
	}

	/** The columns may have just been added: what this request found out about them is asked again. */
	public static function cols_changed(): void {
		self::$marks  = null;
		self::$marked = array();
	}

	/**
	 * What every list, count and look-up of estimates adds to its WHERE: no test estimate, whoever asks. '' before the
	 * columns are there (no test estimate can exist yet). $alias: the table's, as the statement names it ('' or 'e.').
	 */
	public static function real_sql( string $alias = '' ): string {
		return self::has_col() ? ' AND ' . preg_replace( '/[^a-z0-9_.]/i', '', $alias ) . 'pv_test = 0' : '';
	}

	/**
	 * The billing system's clients test estimates were made for: none, ever. A test estimate stays on this site, so what
	 * looks a customer up there, or in the CRM (test_contact_ids()), has nobody to leave out.
	 *
	 * @return string[]
	 */
	public static function test_client_ids(): array {
		return array();
	}

	/** The CRM's contacts test estimates were made for: none, ever (test_client_ids()). */
	public static function test_contact_ids(): array {
		return array();
	}

	/* ================================================================== the company's data file */

	/**
	 * zdz_export_table_rows: the company's data file holds no test estimate, for whoever makes it.
	 *
	 * @param array  $rows  A table's rows, about to go into the file.
	 * @param string $table The table, without the site's prefix.
	 */
	public static function export_rows( $rows, $table = '' ) {
		if ( ! is_array( $rows ) || 'zest_estimates' !== $table ) {
			return $rows;
		}
		return array_values( array_filter( $rows, static function ( $r ) {
			return is_array( $r ) && empty( $r['pv_test'] );
		} ) );
	}

	/** zdz_export_table_count: nor does the page that offers the file count one. */
	public static function export_count( $count, $table = '' ) {
		global $wpdb;
		$real = 'zest_estimates' === $table && self::has_col() ? $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZEST_DB::estimates_table() . ' WHERE pv_test = 0' ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
		return null === $real ? $count : (int) $real;
	}

	/**
	 * zdz_export_non_portable_option_patterns: whether the account may make test estimates is decided on each site, by its
	 * own administrator, so no file switches it on. A day's counts and the locks are of no use anywhere else.
	 */
	public static function stays_here( $patterns ) {
		$patterns   = is_array( $patterns ) ? $patterns : array();
		$patterns[] = '/^zest_(?:privacy_view_tests$|pv_(?:n|job|send)_)/';
		return $patterns;
	}

	/* ================================================================== one row */

	/**
	 * A row's marks: { pv, removed, known }. A row read without the columns is asked by its id, once a request; when that
	 * is not answered, known is false. A row with neither the columns nor an id was never read from the table: no test.
	 *
	 * @param array|object|null $row
	 */
	private static function mark_of( $row ): array {
		$none = array( 'pv' => 0, 'removed' => false, 'known' => true );
		$row  = is_object( $row ) ? get_object_vars( $row ) : $row;
		if ( ! is_array( $row ) ) {
			return $none;
		}
		$pv = static function ( array $r ): int {
			return is_numeric( $r['pv_test'] ?? null ) ? max( 0, (int) $r['pv_test'] ) : 0;
		};
		$has_pv = array_key_exists( 'pv_test', $row );
		if ( $has_pv && ( array_key_exists( 'pv_removed_at', $row ) || 0 === $pv( $row ) ) ) {
			return array( 'pv' => $pv( $row ), 'removed' => ! empty( $row['pv_removed_at'] ), 'known' => true );
		}
		$id = is_scalar( $row['id'] ?? 0 ) ? (int) ( $row['id'] ?? 0 ) : 0;
		if ( $id <= 0 || ! self::has_col() ) {
			return array( 'pv' => $pv( $row ) ) + $none;
		}
		if ( ! isset( self::$marked[ $id ] ) ) {
			global $wpdb;
			$got = null;
			try {
				$got = $wpdb->get_row( $wpdb->prepare( 'SELECT pv_test, pv_removed_at FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is $wpdb->prefix plus a fixed name (ZEST_DB::estimates_table())
				$bad = '' !== (string) ( $wpdb->last_error ?? '' );
			} catch ( \Throwable $e ) {
				$bad = true;
			}
			if ( $bad ) {
				return array( 'known' => false ) + $none;   // not kept: asked again next time
			}
			self::$marked[ $id ] = is_array( $got ) ? array( 'pv' => $pv( $got ), 'removed' => ! empty( $got['pv_removed_at'] ), 'known' => true ) : $none;
		}
		return self::$marked[ $id ];
	}

	/** The account's id on a test estimate's row, else 0. */
	public static function row_test( $row ): int {
		return self::mark_of( $row )['pv'];
	}

	/** Was this test estimate removed? */
	public static function row_removed( $row ): bool {
		return self::mark_of( $row )['removed'];
	}

	/** Is this a test estimate, or can it not be told just now? What a write or a hand-over to another app asks. */
	public static function may_be_test( $row ): bool {
		$m = self::mark_of( $row );
		return ! $m['known'] || $m['pv'] > 0;
	}

	/**
	 * May $viewer see this row, or anything kept about it? Asked first and on its own, before any rule about roles. An
	 * estimate that is no test: yes, the other rules decide. A test: the two (sees()), and nobody once it was removed. A
	 * mark that cannot be read: no.
	 *
	 * @param array|object $row
	 */
	public static function sees_row( $row, int $viewer ): bool {
		$m = self::mark_of( $row );
		return $m['known'] && ( $m['pv'] <= 0 || ( ! $m['removed'] && self::sees( $m['pv'], $viewer ) ) );
	}
}
