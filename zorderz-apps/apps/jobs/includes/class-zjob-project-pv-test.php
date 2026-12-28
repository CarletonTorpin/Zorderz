<?php
/**
 * ZJOB_Project_PV_Test: test Projects, and who they are for.
 *
 * An account in Privacy View (ZDZ_Privacy_View) may be let make test estimates (the Estimates app). What follows from one
 * is a test too: its Project, the jobs of it and its visit. This class is the one place Jobs keeps that rule.
 *
 * THE MARK is a row of {prefix}zjob_project_tests, one per Project:
 *
 *   how = 'own'      The Project of the account's own test estimate. Written before the Project itself is made, by make()
 *                    and nowhere else: never from a request, never changed, never taken off. So there is no moment at which
 *                    the Project is there and the mark is not.
 *   how = 'marked'   An ordinary Project an administrator marked as a test for one such account (mark(), unmark()). It stays
 *                    where it is for everybody who sees it; the account may write notes, book a visit and make a receipt on
 *                    it, and sees its photos as they are.
 *
 * WHO KNOWS OF AN 'own' ONE: "the two", which are the account and the one administrator who may message it
 * (ZDZ_Privacy_View::dm_partner()), read at the moment of use and never stored. Nobody else: not another administrator, not
 * the shop, not the shared device; with no viewer (cron) nobody. It is not in a list, a count, a search, a picker or a
 * nearby look-up of anyone else. This is asked before every rule about roles (Zjob_Project_Visibility::relationship(),
 * ZJOB_Scope::can_see(), ZJOB_Jobs), because those let an administrator see everything.
 *
 * ITS JOBS are the jobs of its estimate: a job is a test when its estimate is one, whether its Project is there yet or not.
 *
 * NOTHING LEAVES THE SITE for one: no CRM (ZJOB_CRM), no line in the logs every administrator reads, nothing told to
 * Territories, no usage counted, nothing in the company's data file (export_rows()).
 *
 * WHEN THERE ARE NONE, nothing changes: every query of the app is the one it was (sql() and jobs_sql() are '').
 *
 * IN DOUBT, CLOSED. A mark that cannot be read counts as somebody else's test: of() throws, sees() says no, hides_job()
 * says yes. Making one waits until everything it needs can be told.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZJOB_Project_PV_Test {

	/** 0: no table yet. 1: there, and never a mark in it, so nothing has to be asked. 2: there are marks. */
	const OPT_READY = 'zjob_project_tests_ready';

	const OWN    = 'own';
	const MARKED = 'marked';

	/** Accepted tests one pass deals with, and the rows it looks at, so that one that waits never keeps the next from its turn. */
	const ACCEPT_BATCH  = 5;
	const ACCEPT_WINDOW = 50;

	/** Accepted longer ago than this when a pass comes to it: brought up to date, and nobody is told. */
	const ACCEPT_NOTICE_HOURS = 24;

	/** Test estimates one sweep makes a Project of, the newest first, beside the ordinary ones and never in their place. */
	const SWEEP_WINDOW = 5;

	/** @var array this request's answers */
	private static $memo = array();

	public static function init(): void {
		add_action( 'wp_ajax_zjob_project_test_mark', array( __CLASS__, 'ajax_mark' ) );
		// No _nopriv variant.
		add_filter( 'zdz_export_table_rows', array( __CLASS__, 'export_rows' ), 10, 2 );
		add_filter( 'zdz_export_table_count', array( __CLASS__, 'export_count' ), 10, 2 );
		add_filter( 'zdz_export_non_portable_option_patterns', array( __CLASS__, 'stays_here' ) );
	}

	/** Forget what this request found out. */
	public static function flush_memo(): void {
		self::$memo = array();
	}

	/* ── The table ───────────────────────────────────────────────────────────────────────────────────────── */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zjob_project_tests';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t = self::table();
		dbDelta( "CREATE TABLE {$t} (
			project_id CHAR(26) NOT NULL DEFAULT '',
			account_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			how VARCHAR(8) NOT NULL DEFAULT '',
			estimate_id BIGINT(20) UNSIGNED NULL DEFAULT NULL,
			made_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			made_at DATETIME NULL DEFAULT NULL,
			accept_done_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (project_id),
			UNIQUE KEY estimate_id (estimate_id),
			KEY account_id (account_id)
		) " . $wpdb->get_charset_collate() . ';' );
		$there = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) === $t;
		$any   = $there ? $wpdb->get_var( "SELECT project_id FROM {$t} LIMIT 1" ) : null; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table; no input.
		if ( '' === (string) ( $wpdb->last_error ?? '' ) ) { // a question that was not answered changes nothing
			update_option( self::OPT_READY, ! $there ? 0 : ( null === $any ? 1 : 2 ), true );
		}
		self::flush_memo();
	}

	/** Can Jobs keep a test apart? Until then nothing is made of a test estimate (Zjob_Project::leaves_out()). */
	public static function ready(): bool {
		return self::state() > 0;
	}

	/** Is any Project a test at all? What asks first is spared every other look-up on a site that has none. */
	public static function any(): bool {
		return self::state() > 1;
	}

	private static function state(): int {
		if ( ! isset( self::$memo['state'] ) ) {
			self::$memo['state'] = (int) get_option( self::OPT_READY, 0 );
		}
		return self::$memo['state'];
	}

	/** Said before a mark is written, so no request can meet one it was not told to look for. */
	private static function there_are_marks(): void {
		if ( self::state() < 2 ) {
			update_option( self::OPT_READY, 2, true );
		}
		self::flush_memo();
	}

	/* ── Who ─────────────────────────────────────────────────────────────────────────────────────────────── */

	/** The administrator who may message the account, read now; 0 when none is chosen or nobody can be asked. */
	public static function admin_id(): int {
		try {
			return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? max( 0, (int) ZDZ_Privacy_View::dm_partner() ) : 0;
		} catch ( \Throwable $e ) {
			return 0; // closed: then only the account
		}
	}

	/** Is this account in Privacy View? Null when that cannot be told; whoever is about to write takes null as no. */
	public static function is_pv( int $uid ): ?bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return null;
		}
		try {
			return (bool) ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** The account and its administrator, without 0 and without a repeat; no account: nobody. @return int[] */
	public static function two( int $account ): array {
		return $account > 0 ? array_values( array_unique( array_filter( array( $account, self::admin_id() ) ) ) ) : array();
	}

	/** The rule itself: may this person know of a test of this account? 0 is no test: yes, as far as this rule goes. */
	public static function sees_pv( int $viewer, int $account ): bool {
		return $account <= 0 || ( $viewer > 0 && in_array( $viewer, self::two( $account ), true ) );
	}

	/** Is this person the administrator who sees every account's tests? */
	private static function sees_all( int $viewer ): bool {
		return $viewer > 0 && $viewer === self::admin_id();
	}

	/* ── What is a test ──────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Every mark, read once a request: { own: [ project id => account ], est: [ estimate id => account ],
	 * marked: [ project id => account ], at: the moment it was read as the start of an id }. Null when it could not be read.
	 */
	private static function map(): ?array {
		if ( isset( self::$memo['map'] ) ) {
			return self::$memo['map'];
		}
		$out = array( 'own' => array(), 'est' => array(), 'marked' => array(), 'at' => self::moment() );
		if ( self::state() > 1 ) {
			global $wpdb;
			$rows = $wpdb->get_results( 'SELECT project_id, account_id, how, estimate_id FROM ' . self::table(), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; no input.
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				self::look_for_table();
				return null;
			}
			foreach ( $rows as $r ) {
				$own = self::OWN === (string) $r['how'];
				$out[ $own ? 'own' : 'marked' ][ (string) $r['project_id'] ] = (int) $r['account_id'];
				if ( $own && (int) $r['estimate_id'] > 0 ) {
					$out['est'][ (int) $r['estimate_id'] ] = (int) $r['account_id'];
				}
			}
		}
		return self::$memo['map'] = $out;
	}

	/** The table could not be read: when it is not there at all, the next request makes it again. */
	private static function look_for_table(): void {
		global $wpdb;
		if ( ! empty( self::$memo['looked'] ) ) {
			return;
		}
		self::$memo['looked'] = true;
		$there                = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', self::table() ) );
		if ( '' === (string) ( $wpdb->last_error ?? '' ) && null === $there ) {
			update_option( self::OPT_READY, 0, true );
		}
	}

	/** This moment as the first ten characters of an id: ids begin with the time they were made. */
	private static function moment(): string {
		return class_exists( 'Zdz_Ulid' ) ? substr( Zdz_Ulid::generate(), 0, 10 ) : '';
	}

	/** A Project's id, from the id itself or from a Project's row. */
	private static function id_of( $project ): string {
		return is_array( $project ) ? (string) ( $project['id'] ?? '' ) : (string) ( is_scalar( $project ) ? $project : '' );
	}

	/**
	 * The account whose own test this Project is, else 0. Throws when it cannot be told.
	 *
	 * @param string|array $project its id, or its row
	 */
	public static function of( $project ): int {
		$pid = self::id_of( $project );
		if ( '' === $pid || self::state() < 2 ) {
			return 0;
		}
		$m = self::map();
		if ( null === $m ) {
			throw new RuntimeException( 'the marks of test Projects could not be read' );
		}
		if ( isset( $m['own'][ $pid ] ) ) {
			return $m['own'][ $pid ];
		}
		if ( strcmp( substr( $pid, 0, 10 ), $m['at'] ) < 0 ) {
			return 0;
		}
		// Made after the marks were read, by this request or another: asked by itself.
		if ( ! isset( self::$memo['late'][ $pid ] ) ) {
			global $wpdb;
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT account_id FROM ' . self::table() . ' WHERE project_id = %s AND how = %s', $pid, self::OWN ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; the values are placeholders.
			if ( '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				throw new RuntimeException( 'the mark of a test Project could not be read' );
			}
			self::$memo['late'][ $pid ] = is_array( $row ) ? (int) $row['account_id'] : 0;
		}
		return self::$memo['late'][ $pid ];
	}

	/** of(), with -1 in place of a throw: what someone about to write asks. */
	public static function tested_own( $project ): int {
		try {
			return self::of( $project );
		} catch ( \Throwable $e ) {
			return -1;
		}
	}

	/** The account this Project is a test for, its own or marked by an administrator; 0 for none, and while it cannot be told. */
	public static function tested_by( $project ): int {
		try {
			$own = self::of( $project );
		} catch ( \Throwable $e ) {
			return 0;
		}
		return $own > 0 ? $own : self::marked_for( $project );
	}

	/** The account an administrator marked this Project as a test for, else 0. */
	public static function marked_for( $project ): int {
		$m = self::ready() ? self::map() : null;
		return (int) ( $m['marked'][ self::id_of( $project ) ] ?? 0 );
	}

	/** Is this Project a test for this very account: what it may write on? */
	public static function is_for( $project, int $account ): bool {
		return $account > 0 && self::tested_by( $project ) === $account;
	}

	/** May this person know of this Project, as far as test Projects go? */
	public static function sees( int $viewer, $project ): bool {
		try {
			return self::sees_pv( $viewer, self::of( $project ) );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The account whose test this estimate is, by its mark here; 0 for any other. Throws when it cannot be told. */
	public static function of_estimate( int $estimate_id ): int {
		if ( $estimate_id <= 0 || ! self::ready() ) {
			return 0;
		}
		$m = self::map();
		if ( null === $m ) {
			throw new RuntimeException( 'the marks of test Projects could not be read' );
		}
		return (int) ( $m['est'][ $estimate_id ] ?? 0 ); // no job is made of a test estimate before its mark is there (may_make_job())
	}

	/** The account's id on the estimate's own row (Estimates' mark); 0 when it is no test or Estimates cannot be asked. */
	private static function row_test( int $estimate_id ): int {
		if ( ! is_callable( array( 'ZEST_Privacy_View', 'row_test' ) ) ) {
			return 0;
		}
		$n = (int) ZEST_Privacy_View::row_test( array( 'id' => $estimate_id ) );
		if ( $n <= 0 && ZEST_Privacy_View::may_be_test( array( 'id' => $estimate_id ) ) ) {
			throw new RuntimeException( 'the mark of an estimate could not be read' );
		}
		return max( 0, $n );
	}

	/** The account whose test this job is (its estimate says), else 0. Throws when it cannot be told. */
	public static function of_job( array $job ): int {
		return self::of_estimate( self::estimate_of( $job ) );
	}

	/** A job's estimate, from its row or, where the row was read without it, by the job's id. */
	private static function estimate_of( array $job ): int {
		if ( array_key_exists( 'estimate_id', $job ) ) {
			return (int) $job['estimate_id'];
		}
		$id = (int) ( $job['id'] ?? 0 );
		$m  = $id > 0 && self::ready() ? self::map() : array( 'est' => array() );
		if ( null !== $m && ! $m['est'] ) {
			return 0; // no test anywhere: nothing to ask
		}
		$row = class_exists( 'ZJOB_Jobs' ) ? ZJOB_Jobs::get( $id ) : null;
		return (int) ( $row['estimate_id'] ?? 0 );
	}

	/** Is this a test job this person is not to know of? Yes also while it cannot be told. */
	public static function hides_job( int $viewer, array $job ): bool {
		try {
			return ! self::sees_pv( $viewer, self::of_job( $job ) );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** Is this a test job, or can it not be told? What everything that would leave the two asks: a log, the CRM, a count. */
	public static function may_be_test_job( array $job ): bool {
		try {
			return self::of_job( $job ) > 0;
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** The same for a Project. */
	public static function may_be_test( $project ): bool {
		try {
			return self::of( $project ) > 0;
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	/** These Project ids without the tests this person is not to know of; the order is kept. @param string[] $ids */
	public static function filter_ids( int $viewer, array $ids ): array {
		return array_values( array_filter( $ids, static function ( $id ) use ( $viewer ) {
			return self::sees( $viewer, (string) $id );
		} ) );
	}

	/* ── The same rule in SQL ────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What a query over Projects adds to its WHERE: ' AND <col> NOT IN ( … )' with the test Projects this person is not to
	 * know of, all of them for nobody (0). '' when there is none, so the query is then the one it always was.
	 *
	 * @param string $col the Project id's column as the statement names it; a name in code, never from a request
	 */
	public static function sql( int $viewer, string $col = 'wi.id' ): string {
		return self::not_in( $viewer, $col, 'project_id', 'wi.id' );
	}

	/** The same over jobs, by their estimate. */
	public static function jobs_sql( int $viewer, string $col = 'estimate_id' ): string {
		return self::not_in( $viewer, $col, 'estimate_id', 'estimate_id' );
	}

	private static function not_in( int $viewer, string $col, string $key, string $else ): string {
		if ( self::state() < 2 || self::sees_all( $viewer ) ) {
			return '';
		}
		$m = self::map();
		if ( null !== $m && ! array_diff( $m['own'], array( $viewer ) ) ) {
			return ''; // none, or only this account's own
		}
		$col = 1 === preg_match( '/\A(?:[a-z][a-z0-9]{0,3}\.)?(?:id|project_id|work_item_id|estimate_id)\z/', $col ) ? $col : $else;
		// Marks that could not be read: the same words, so the query reads them itself or fails, and never shows a test.
		return " AND {$col} NOT IN ( SELECT {$key} FROM " . self::table() . " WHERE how = '" . self::OWN . "' AND {$key} IS NOT NULL AND account_id <> " . max( 0, $viewer ) . ' )';
	}

	/* ── Making one ──────────────────────────────────────────────────────────────────────────────────────── */

	/**
	 * What a Project made of this estimate now would be: 0 an ordinary one; an account's id, its test; -1 nothing is made of
	 * it, because it is a test and something it needs is not so, or because it cannot be told. $why says which, for the log.
	 */
	public static function for_new_project( int $estimate_id, ?string &$why = null ): int {
		$why = '';
		if ( ! is_callable( array( 'ZEST_Privacy_View', 'may_be_test' ) ) || ! ZEST_Privacy_View::may_be_test( array( 'id' => $estimate_id ) ) ) {
			return 0;
		}
		$row = array( 'id' => $estimate_id );
		$pv  = (int) ZEST_Privacy_View::row_test( $row );
		if ( $pv <= 0 ) {
			$why = 'the estimate\'s mark could not be read';
		} elseif ( ZEST_Privacy_View::row_removed( $row ) ) {
			$why = 'it was removed';
		} elseif ( ! self::ready() ) {
			$why = 'Jobs cannot keep a test apart yet';
		} elseif ( true !== self::is_pv( $pv ) ) {
			$why = 'user ' . $pv . ' is not in Privacy View, or that cannot be told';
		} else {
			$est = self::estimate( $estimate_id );
			if ( null === $est || (int) $est['created_by'] !== $pv ) {
				$why = 'it was not made by user ' . $pv;
			} elseif ( method_exists( 'ZDZ_Privacy_View', 'is_test_name' ) && true !== ZDZ_Privacy_View::is_test_name( (string) $est['customer_name'] ) ) {
				$why = 'its customer does not carry the business\'s test mark';
			}
		}
		return '' === $why ? $pv : -1;
	}

	/** One estimate's row, read now; null when it is gone or was not read. */
	private static function estimate( int $estimate_id ): ?array {
		global $wpdb;
		if ( ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
			return null;
		}
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . ZEST_DB::estimates_table() . ' WHERE id = %d', $estimate_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the Estimates app's own table name; the id is a placeholder.
		return is_array( $r ) && '' === (string) ( $wpdb->last_error ?? '' ) ? $r : null;
	}

	/**
	 * Make the test Project of an account's test estimate: the mark first, then the Project under the id the mark names. Its
	 * id, or '' when it could not be made now (the next pass asks again; a mark left behind by a request that ended in
	 * between is taken up as it is).
	 */
	public static function make( int $estimate_id, int $account ): string {
		global $wpdb;
		if ( ! self::ready() || $estimate_id <= 0 || $account <= 0 || ! class_exists( 'Zdz_Ulid' ) ) {
			return '';
		}
		$t    = self::table();
		$find = $wpdb->prepare( "SELECT project_id FROM {$t} WHERE estimate_id = %d AND account_id = %d AND how = %s", $estimate_id, $account, self::OWN ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the class's own table; the values are placeholders.
		$pid  = (string) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
		if ( '' === $pid ) {
			self::there_are_marks();
			$pid = Zdz_Ulid::generate();
			$ok  = $wpdb->insert( $t, array( 'project_id' => $pid, 'account_id' => $account, 'how' => self::OWN, 'estimate_id' => $estimate_id, 'made_by' => $account, 'made_at' => gmdate( 'Y-m-d H:i:s' ) ), array( '%s', '%d', '%s', '%d', '%d', '%s' ) );
			if ( ! $ok ) {
				$pid = (string) $wpdb->get_var( $find ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above. Another request was first.
				if ( '' === $pid ) {
					return '';
				}
			}
		}
		self::flush_memo();
		$made = Zjob_Project::ensure( array( 'origin_system' => 'estimate', 'origin_id' => $estimate_id, 'created_by' => $account, 'project_id' => $pid ) );
		if ( $made === $pid ) {
			return $pid;
		}
		if ( '' !== $made ) {
			// An ordinary Project holds this estimate already: it stays what it is, and nothing is joined to it.
			$wpdb->delete( $t, array( 'project_id' => $pid, 'how' => self::OWN ), array( '%s', '%s' ) );
			self::flush_memo();
			self::say_once( 'held-' . $estimate_id, sprintf( 'Zorderz Jobs: test estimate row %d is held by a Project that is no test; nothing was made of it.', $estimate_id ) );
		}
		return '';
	}

	/**
	 * Do this Project and this estimate belong together? A test Project only with its own account's test estimate, and a test
	 * estimate only with its own Project: an id that came to be used again by another row joins nothing and is read by
	 * nobody. For an ordinary Project no query is asked.
	 */
	public static function pair_ok( string $project_id, int $estimate_id ): bool {
		try {
			$own = self::of( $project_id );
			if ( 0 === $own ) {
				return 0 === self::of_estimate( $estimate_id );
			}
			$ok = self::row_test( $estimate_id ) === $own;
		} catch ( \Throwable $e ) {
			return false;
		}
		if ( ! $ok ) {
			self::say_once( 'pair-' . $estimate_id, sprintf( 'Zorderz Jobs: estimate row %d is not the one its test Project was made from; nothing is read or joined.', $estimate_id ) );
		}
		return $ok;
	}

	/**
	 * What a job of this estimate is made of: a test one has no lead and no contact in the CRM, whatever the page sent.
	 *
	 * @param array $data as ZJOB_Jobs::create() takes it
	 */
	public static function job_data( array $data ): array {
		if ( (int) ( $data['estimate_id'] ?? 0 ) > 0 && self::may_be_test_job( array( 'estimate_id' => (int) $data['estimate_id'] ) ) ) {
			$data['parent_lead_id'] = $data['crm_contact_id'] = 0;
		}
		return $data;
	}

	/**
	 * May this person make a job of this estimate for that one? An ordinary estimate: yes, as far as this rule goes. A test
	 * one: only from one of the two to one of the two, and only once its test Project is there (it is made now when it was
	 * not).
	 */
	public static function may_make_job( int $estimate_id, int $actor, int $assignee ): bool {
		if ( $estimate_id <= 0 || ! is_callable( array( 'ZEST_Privacy_View', 'may_be_test' ) ) || ! ZEST_Privacy_View::may_be_test( array( 'id' => $estimate_id ) ) ) {
			return true;
		}
		try {
			$pv = self::row_test( $estimate_id );
			if ( $pv <= 0 || ! self::sees_pv( $actor, $pv ) || ! self::sees_pv( $assignee, $pv ) ) {
				return false;
			}
			$pid = Zjob_Project::ensure_for_estimate( $estimate_id );
			return '' !== $pid && self::of( $pid ) === $pv;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/* ── The calendar ────────────────────────────────────────────────────────────────────────────────────── */

	/** Said to the two while the Schedule cannot hide the visit. */
	public static function w_not_yet(): string {
		return __( 'A test Project is not put on the calendar yet.', 'zorderz' );
	}

	/**
	 * May this person put this account's test Project on the calendar now? Only the two, and only while the Schedule can
	 * hide the visit from everybody else (ZSCH_PV_Test::ready()). A Schedule that cannot say is not ready.
	 */
	public static function calendar_open( int $actor, $project ): bool {
		try {
			$pv = self::of( $project );
			return $pv > 0 && $actor > 0 && self::sees_pv( $actor, $pv ) && is_callable( array( 'ZSCH_PV_Test', 'ready' ) ) && true === (bool) ZSCH_PV_Test::ready();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The same for the time of a test job. */
	public static function calendar_open_for_job( int $actor, array $job ): bool {
		try {
			$pv = self::of_job( $job );
			return $pv > 0 && self::sees_pv( $actor, $pv ) && is_callable( array( 'ZSCH_PV_Test', 'ready' ) ) && true === (bool) ZSCH_PV_Test::ready();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Do an appointment and a Project belong together? A test Project takes only a visit made for its own account, and any
	 * other Project only an ordinary one.
	 */
	public static function visit_fits( array $appt, $project ): bool {
		try {
			$mark = is_callable( array( 'ZSCH_PV_Test', 'of' ) ) ? (int) ZSCH_PV_Test::of( $appt ) : max( 0, (int) ( $appt['pv_test'] ?? 0 ) );
			return self::of( $project ) === $mark;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/* ── Marked by an administrator ──────────────────────────────────────────────────────────────────────── */

	/** The accounts in Privacy View: { id, name }[]. */
	public static function accounts(): array {
		$out = array();
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! defined( 'ZDZ_Privacy_View::META' ) || ! function_exists( 'get_users' ) ) {
			return $out;
		}
		foreach ( (array) get_users( array( 'meta_key' => ZDZ_Privacy_View::META, 'meta_value' => '1', 'fields' => array( 'ID', 'display_name' ), 'number' => 20 ) ) as $u ) { // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- a handful of accounts, asked only for an administrator who opened a Project.
			if ( true === self::is_pv( (int) $u->ID ) ) {
				$out[] = array( 'id' => (int) $u->ID, 'name' => (string) $u->display_name );
			}
		}
		return $out;
	}

	/** May this person mark Projects as tests? An administrator; never an account in Privacy View, whatever its role is. */
	public static function may_mark( int $uid ): bool {
		return self::ready() && $uid > 0 && class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_admin( $uid ) && ! ZDZ_Hierarchy::is_kiosk( $uid ) && false === self::is_pv( $uid );
	}

	/**
	 * Mark an ordinary Project as a test for one account, or ($account 0) take that mark off. Never an account's own test.
	 *
	 * @return true|WP_Error
	 */
	public static function mark( string $project_id, int $account, int $actor ) {
		global $wpdb;
		$gone = new WP_Error( 'gone', __( 'That project is not available.', 'zorderz' ) );
		if ( ! self::may_mark( $actor ) ) {
			return new WP_Error( 'no', __( 'Only an administrator can mark a project as a test.', 'zorderz' ) );
		}
		$p = class_exists( 'Zdz_Ulid' ) && Zdz_Ulid::is_valid( $project_id ) ? Zjob_Project::get( $project_id ) : null;
		if ( ! $p || ! Zjob_Project_Visibility::may_view_project( $actor, $p ) ) {
			return $gone;
		}
		if ( self::may_be_test( $project_id ) ) {
			return new WP_Error( 'own', __( 'This project is a test already.', 'zorderz' ) );
		}
		if ( $account > 0 && true !== self::is_pv( $account ) ) {
			return new WP_Error( 'account', __( 'That account is not in Privacy View.', 'zorderz' ) );
		}
		self::there_are_marks();
		$wpdb->delete( self::table(), array( 'project_id' => $project_id, 'how' => self::MARKED ), array( '%s', '%s' ) );
		$ok = $account <= 0 || $wpdb->insert( self::table(), array( 'project_id' => $project_id, 'account_id' => $account, 'how' => self::MARKED, 'made_by' => $actor, 'made_at' => gmdate( 'Y-m-d H:i:s' ) ), array( '%s', '%d', '%s', '%d', '%s' ) );
		self::flush_memo();
		if ( ! $ok ) {
			return new WP_Error( 'not_saved', __( 'That could not be saved. Try again.', 'zorderz' ) );
		}
		if ( class_exists( '\Zorderz\ZDZ_Admin_Dashboard' ) && method_exists( '\Zorderz\ZDZ_Admin_Dashboard', 'log_action' ) ) {
			$code = (string) ( $p['human_code'] ?? '' );
			\Zorderz\ZDZ_Admin_Dashboard::log_action( $actor, $account > 0 ? 'project_test_marked' : 'project_test_unmarked',
				$account > 0 ? sprintf( 'Marked project %s as a test for account #%d', $code, $account ) : sprintf( 'Project %s is no longer a test', $code ), 'jobs', array( 'project_id' => $project_id, 'account_id' => $account ) );
		}
		if ( class_exists( 'ZJOB_Project_Locate' ) ) {
			ZJOB_Project_Locate::refresh( $project_id ); // the address index keeps whether it is a test
		}
		return true;
	}

	/** POST zjob_project_test_mark { nonce, project_id, account (0: no longer a test) } -> { test }. */
	public static function ajax_mark(): void {
		check_ajax_referer( ZJOB_NONCE, 'nonce' );
		$uid = (int) get_current_user_id();
		$pid = isset( $_POST['project_id'] ) ? sanitize_text_field( wp_unslash( $_POST['project_id'] ) ) : '';
		$r   = self::mark( $pid, isset( $_POST['account'] ) ? max( 0, (int) $_POST['account'] ) : 0, $uid );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ), 'gone' === $r->get_error_code() ? 404 : ( 'no' === $r->get_error_code() ? 403 : 400 ) );
		}
		wp_send_json_success( array( 'test' => self::view( $pid, $uid ) ) );
	}

	/** Is this person told that this Project is a test: one of the two, or who marks them? Nobody else learns that there are any. */
	public static function shown_as_test( string $project_id, int $uid ): bool {
		$own = self::tested_own( $project_id );
		return $own > 0 ? self::sees_pv( $uid, $own ) : 0 === $own && self::marked_for( $project_id ) > 0 && ( self::marked_for( $project_id ) === $uid || self::may_mark( $uid ) );
	}

	/**
	 * What an opened Project says of this to this person, or null for nothing: { line, can_mark, marked: the account or 0,
	 * accounts }. Only an administrator is offered the mark, and only while there is an account to mark for.
	 */
	public static function view( string $project_id, int $uid ): ?array {
		try {
			$own = self::of( $project_id );
		} catch ( \Throwable $e ) {
			return null;
		}
		$marked   = $own > 0 ? 0 : self::marked_for( $project_id );
		$can      = 0 === $own && self::may_mark( $uid );
		$accounts = $can ? self::accounts() : array();
		$can      = $can && ( $accounts || $marked > 0 );
		$line     = '';
		if ( $own > 0 ) {
			$line = $own === $uid ? self::w_yours() : __( 'A test project of the Privacy View account. Only that account and you see it.', 'zorderz' );
		} elseif ( $marked > 0 && ( $can || $marked === $uid ) ) {
			$line = $marked === $uid ? self::w_marked() : __( 'Marked as a test for a Privacy View account.', 'zorderz' );
		}
		return '' === $line && ! $can ? null : array( 'line' => $line, 'can_mark' => $can, 'marked' => $can ? $marked : 0, 'accounts' => $accounts );
	}

	/** Said to the account on its own test Project. */
	private static function w_yours(): string {
		return __( 'Your test project. Only you and your administrator see it.', 'zorderz' );
	}

	/** Said to the account on a Project an administrator marked for it. */
	private static function w_marked(): string {
		return __( 'A test project. You may write notes and book a visit here.', 'zorderz' );
	}

	/** What this class says to the account, for the platform's list of an app's own phrases. @return string[] */
	public static function phrases(): array {
		return array( self::w_yours(), self::w_marked() );
	}

	/* ── An accepted test ────────────────────────────────────────────────────────────────────────────────── */

	/** The newest test estimates that have no Project yet, for the sweep: beside the ordinary ones, a few at a time. @return int[] */
	public static function unminted(): array {
		global $wpdb;
		if ( ! self::ready() || ! self::estimates_marked() || ! class_exists( 'Zdz_Flow_DB' ) ) {
			return array();
		}
		$est = ZEST_DB::estimates_table();
		$ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT e.id FROM {$est} e WHERE e.pv_test > 0 AND e.pv_removed_at IS NULL AND NOT EXISTS ( SELECT 1 FROM " . Zdz_Flow_DB::refs() . " r WHERE r.`system` = 'estimate' AND r.entity = 'document' AND r.external_id = CONCAT( e.id, '' ) ) ORDER BY e.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names; the limit is a placeholder.
			self::SWEEP_WINDOW
		) );
		return array_map( 'intval', (array) $ids );
	}

	/** Do the estimates carry Estimates' marks? No also while the database does not say: nothing is made of a guess. */
	private static function estimates_marked(): bool {
		return class_exists( 'ZEST_DB' ) && method_exists( 'ZEST_DB', 'estimates_table' ) && is_callable( array( 'ZEST_Privacy_View', 'marks_state' ) ) && true === ZEST_Privacy_View::marks_state();
	}

	/**
	 * The pass that finds accepted tests. Estimates says nothing when one is accepted, so it is looked for here, first thing
	 * in the sweep: its job is made (jobs_of()), its Project is brought up to date, and its administrator is told once,
	 * unless they accepted it themselves or it is old news. One that is not ready to be dealt with waits, and the ones behind
	 * it have their turn.
	 *
	 * @return array{found:int,done:int,told:int}
	 */
	public static function accept_pass(): array {
		global $wpdb;
		$out = array( 'found' => 0, 'done' => 0, 'told' => 0 );
		if ( self::state() < 2 || ! self::estimates_marked() ) {
			return $out;
		}
		$est  = ZEST_DB::estimates_table();
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT e.id, t.project_id FROM {$est} e JOIN " . self::table() . " t ON t.estimate_id = e.id AND t.how = 'own' AND t.account_id = e.pv_test WHERE t.accept_done_at IS NULL AND e.accepted_at IS NOT NULL AND e.pv_removed_at IS NULL ORDER BY e.accepted_at DESC, e.id DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the apps' own table names; the limit is a placeholder.
			self::ACCEPT_WINDOW
		), ARRAY_A );
		foreach ( is_array( $rows ) ? $rows : array() as $r ) {
			$out['found']++;
			if ( $out['done'] >= self::ACCEPT_BATCH ) {
				break;
			}
			try {
				$told = self::accept_one( (int) $r['id'], (string) $r['project_id'] );
			} catch ( \Throwable $e ) {
				self::say_once( 'accept-' . (int) $r['id'], sprintf( 'Zorderz Jobs: accepted test estimate row %d could not be dealt with now; it is asked again (%s).', (int) $r['id'], get_class( $e ) ) );
				$told = null;
			}
			if ( null !== $told ) {
				$out['done']++;
				$out['told'] += $told;
			}
		}
		return $out;
	}

	/** One accepted test: how many were told (0 or 1), or null when it waits for the next pass. */
	private static function accept_one( int $estimate_id, string $pid ): ?int {
		global $wpdb;
		$row = self::estimate( $estimate_id );
		if ( ! $row || '' === trim( (string) ( $row['accepted_at'] ?? '' ) ) || ! empty( $row['pv_removed_at'] ) || Zjob_Project::ensure_for_estimate( $estimate_id ) !== $pid ) {
			return null;
		}
		// Taken by exactly one pass: the row is claimed in one statement, and given back when what follows fails.
		$claimed = $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET accept_done_at = %s WHERE project_id = %s AND accept_done_at IS NULL', gmdate( 'Y-m-d H:i:s' ), $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; the values are placeholders.
		if ( 1 !== (int) $claimed ) {
			return null;
		}
		try {
			self::jobs_of( $row );
			Zjob_Project::refresh_status( $pid );
			Zjob_Project::refresh_signal( $pid );
			if ( class_exists( 'ZJOB_Project_Locate' ) ) {
				ZJOB_Project_Locate::refresh( $pid );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET accept_done_at = NULL WHERE project_id = %s', $pid ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the class's own table; the id is a placeholder.
			throw $e;
		}
		$told = self::is_fresh( (string) $row['accepted_at'] ) && class_exists( 'ZJOB_Accept_Notice' ) ? ZJOB_Accept_Notice::tell_test( $pid, $row ) : 0;
		error_log( sprintf( 'Zorderz Jobs: test estimate row %d accepted, %d told.', $estimate_id, $told ) );
		return $told;
	}

	/**
	 * The work of an accepted test: one job for each kind its lines name (one in all when they name none), given to the
	 * account by its administrator, so that one does the work and the other signs it off. None when somebody made one already.
	 * It is made as every job is (ZJOB_Jobs::create()), with this Project's rules on it. Throws when it could not be made.
	 */
	private static function jobs_of( array $row ): void {
		$id      = (int) $row['id'];
		$account = (int) $row['pv_test'];
		if ( ! class_exists( 'ZJOB_Jobs' ) || ZJOB_Jobs::jobs_for_estimate( $id ) ) {
			return;
		}
		$kinds = array(); // kind => its lines
		foreach ( class_exists( 'ZEST_Book' ) ? array_slice( ZEST_Book::lines_from_items( (string) ( $row['items_json'] ?? '' ) ), 0, 60 ) : array() as $l ) {
			$words = trim( (string) $l['name'] . ' ' . (string) $l['description'] );
			if ( '' === $words || ZJOB_AJAX::is_bookkeeping_line( $words, array( 'price' => $l['rate'] ) ) ) {
				continue;
			}
			$n = ZJOB_Jobs::count_of( $l['qty'] );
			$n = $n > 0 ? $n : 1;
			$k = ZJOB_AJAX::guess_component( $words );
			$kinds[ $k ]['qty']     = ( $kinds[ $k ]['qty'] ?? 0 ) + $n;
			$kinds[ $k ]['lines'][] = $n . ' x ' . $words;
		}
		$tail = trim( trim( (string) ( $row['customer_state'] ?? '' ) ) . ' ' . trim( (string) ( $row['customer_zip'] ?? '' ) ) );
		$by   = self::admin_id();
		foreach ( $kinds ? $kinds : array( '' => array( 'qty' => 0, 'lines' => array() ) ) as $kind => $k ) {
			$made = ZJOB_Jobs::create( array(
				'component'        => (string) $kind,
				'customer_name'    => (string) $row['customer_name'],
				'customer_address' => implode( ', ', array_filter( array( trim( (string) ( $row['customer_street'] ?? '' ) ), trim( (string) ( $row['customer_city'] ?? '' ) ), $tail ), 'strlen' ) ),
				'source_ref'       => 'estimate #' . (string) ( $row['doc_number'] ?? '' ),
				'assigned_user_id' => $account,
				'qty'              => $k['qty'],
				'notes'            => implode( "\n", $k['lines'] ),
				'estimate_id'      => $id,
			), $by > 0 ? $by : $account );
			if ( $made <= 0 ) {
				throw new RuntimeException( 'a test job could not be made' );
			}
		}
	}

	/** Was it accepted (a UTC time) within ACCEPT_NOTICE_HOURS? A time that cannot be read: no. */
	private static function is_fresh( string $accepted_at ): bool {
		try {
			$age = time() - ( new DateTimeImmutable( $accepted_at, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		} catch ( \Throwable $e ) {
			return false;
		}
		return $age <= self::ACCEPT_NOTICE_HOURS * 3600;
	}

	/* ── What other apps ask ─────────────────────────────────────────────────────────────────────────────── */

	/**
	 * Prep's question: which of these belong to a test, and whose? In: { lead: CRM lead ids, fb_id: the billing system's
	 * estimate ids, both whole numbers, fb_num: estimate numbers }, at most 500 of each. Out: the same three, each value given to
	 * the account's id or 0. A Project counts here when it is an account's own test or an administrator marked it as one. A
	 * number that a real estimate carries too is not called a test. Throws when it could not be read, so that a failed read
	 * is never taken for "no test".
	 */
	public static function tests_for_keys( array $keys ): array {
		global $wpdb;
		$out = array();
		foreach ( array( 'lead', 'fb_id', 'fb_num' ) as $k ) {
			$ok        = array_filter( array_map( static function ( $v ) {
				return is_scalar( $v ) ? trim( (string) $v ) : '';
			}, is_array( $keys[ $k ] ?? null ) ? $keys[ $k ] : array() ), static function ( $v ) use ( $k ) {
				return 1 === preg_match( '/\A(?=\d*[1-9])\d{1,20}\z/', $v ) || ( 'fb_num' === $k && '' !== $v && ! ctype_digit( $v ) && $v === ZDZ_Doc_Number::bare( $v ) );
			} );
			$out[ $k ] = array_fill_keys( array_slice( array_values( array_unique( $ok ) ), 0, 500 ), 0 );
		}
		$m = self::ready() ? self::map() : array( 'own' => array(), 'marked' => array() );
		if ( null === $m ) {
			throw new RuntimeException( 'the marks of test Projects could not be read' );
		}
		$tests = $m['own'] + $m['marked'];
		if ( ! $tests || ! array_filter( $out ) ) {
			return $out;
		}
		$read = static function ( string $sql, array $args ) use ( $wpdb ): array {
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the apps' own tables and fixed SQL below; every value is a placeholder.
			if ( ! is_array( $rows ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
				throw new RuntimeException( 'what a test Project points at could not be read' );
			}
			return $rows;
		};
		$some  = static function ( array $v ): string {
			return implode( ',', array_fill( 0, count( $v ), '%s' ) );
		};
		$refs  = Zdz_Flow_DB::refs();
		$leads = array_map( 'strval', array_keys( $out['lead'] ) );
		if ( $leads ) {
			// A CRM keeps its leads under its own name or the general one: any record of a test Project with that number.
			foreach ( $read( "SELECT work_item_id, external_id FROM {$refs} WHERE entity IN ('lead','record') AND `system` <> 'repair' AND external_id IN (" . $some( $leads ) . ')', $leads ) as $r ) {
				$pv = (int) ( $tests[ (string) $r['work_item_id'] ] ?? 0 );
				if ( $pv > 0 ) {
					$out['lead'][ (string) $r['external_id'] ] = $pv;
				}
			}
		}
		if ( ( ! $leads && ! $out['fb_id'] && ! $out['fb_num'] ) || ! class_exists( 'ZEST_DB' ) || ! method_exists( 'ZEST_DB', 'estimates_table' ) ) {
			return $out;
		}
		// The estimates of the test Projects, by what they are called outside this app.
		$held = array();
		foreach ( array_chunk( array_map( 'strval', array_keys( $tests ) ), 500 ) as $part ) {
			foreach ( $read( "SELECT work_item_id, external_id FROM {$refs} WHERE `system` = 'estimate' AND entity = 'document' AND work_item_id IN (" . $some( $part ) . ')', $part ) as $r ) {
				$held[ (int) $r['external_id'] ] = $tests[ (string) $r['work_item_id'] ];
			}
		}
		$est = ZEST_DB::estimates_table();
		$ask = static function ( string $col, array $vals ) use ( $read, $some, $est ): array {
			return $vals ? $read( "SELECT id, {$col} AS k FROM {$est} WHERE {$col} IN (" . $some( $vals ) . ')', $vals ) : array();
		};
		foreach ( $ask( 'billing_doc_id', array_map( 'strval', array_keys( $out['fb_id'] ) ) ) as $r ) {
			$out['fb_id'][ (string) $r['k'] ] = max( $out['fb_id'][ (string) $r['k'] ], (int) ( $held[ (int) $r['id'] ] ?? 0 ) );
		}
		$real = array();
		$nums = array_map( 'strval', array_keys( $out['fb_num'] ) );
		foreach ( array_merge( $ask( 'billing_doc_num', $nums ), $ask( 'doc_number', $nums ) ) as $r ) {
			$k = (string) $r['k'];
			if ( isset( $held[ (int) $r['id'] ] ) ) {
				$out['fb_num'][ $k ] = max( $out['fb_num'][ $k ], (int) $held[ (int) $r['id'] ] );
			} else {
				$real[ $k ] = true;
			}
		}
		foreach ( array_keys( $real ) as $k ) {
			$out['fb_num'][ (string) $k ] = 0;
		}
		return $out;
	}

	/* ── The company's data file ─────────────────────────────────────────────────────────────────────────── */

	/** The tables that hold something of a Project or a job, this app's and Notes', and the column that says whose: { table => [ column, what ] }. */
	const KEPT = array(
		'zdz_jobs'                  => array( 'id', 'job' ),
		'zdz_notes'                 => array( 'anchor_id', 'project' ), // a note on a Project; the ids are long texts, one Project's alone
		'zdz_note_done'             => array( 'note_id', 'note' ),
		'zjob_project_tests'        => array( 'project_id', 'all' ),
		'zdz_work_items'            => array( 'id', 'project' ),
		'zdz_work_item_transitions' => array( 'work_item_id', 'project' ),
		'zdz_work_item_refs'        => array( 'work_item_id', 'project' ),
		'zdz_work_item_timers'      => array( 'work_item_id', 'project' ),
		'zdz_flow_dispositions'     => array( 'subject_key', 'project' ),
		'zdz_flow_outbox'           => array( 'transition_id', 'transition' ),
		'zjob_project_signal'       => array( 'project_id', 'project' ),
		'zjob_project_people'       => array( 'project_id', 'project' ),
		'zjob_project_places'       => array( 'project_id', 'project' ),
		'zjob_project_orders'       => array( 'project_id', 'project' ),
		'zjob_project_repairs'      => array( 'project_id', 'project' ),
		'zjob_project_stage'        => array( 'project_id', 'project' ),
		'zjob_project_marks'        => array( 'project_id', 'project' ),
		'zjob_project_log'          => array( 'project_id', 'project' ),
		'zdz_project_media'         => array( 'project_id', 'project' ),
		'zdz_photo_places'          => array( 'project_id', 'project' ),
		'zdz_job_media'             => array( 'job_id', 'job' ),
		'zdz_job_events'            => array( 'job_id', 'job' ),
		'zdz_job_notes'             => array( 'job_id', 'job' ),
	);

	/** zdz_export_table_rows: the company's data file holds nothing of a test, for whoever makes it. */
	public static function export_rows( $rows, $table = '' ) {
		$of = self::KEPT[ is_string( $table ) ? $table : '' ] ?? null;
		if ( is_array( $rows ) && self::BELL === $table ) {
			return array_values( array_filter( $rows, static function ( $r ) {
				return ! is_array( $r ) || ! self::told_of_one( (string) ( $r['source_meta'] ?? '' ) );
			} ) );
		}
		if ( ! is_array( $rows ) || null === $of ) {
			return $rows;
		}
		if ( 'all' === $of[1] ) {
			return array(); // on another site an account's number is somebody else's
		}
		$gone = self::left_out( $of[1] );
		return $gone ? array_values( array_filter( $rows, static function ( $r ) use ( $of, $gone ) {
			return ! is_array( $r ) || ! isset( $gone[ (string) ( $r[ $of[0] ] ?? '' ) ] );
		} ) ) : $rows;
	}

	/** zdz_export_table_count: nor does the page that offers the file count one. */
	public static function export_count( $count, $table = '' ) {
		global $wpdb;
		$of = self::KEPT[ is_string( $table ) ? $table : '' ] ?? null;
		if ( self::BELL === $table && self::any() ) {
			$told = $wpdb->get_col( $wpdb->prepare( "SELECT source_meta FROM {$wpdb->prefix}zdz_notifications WHERE source_meta LIKE %s", '%' . $wpdb->esc_like( '"plugin":"jobs"' ) . '%' ) );
			return max( 0, (int) $count - count( array_filter( array_map( 'strval', (array) $told ), array( __CLASS__, 'told_of_one' ) ) ) );
		}
		if ( null === $of ) {
			return $count;
		}
		if ( 'all' === $of[1] ) {
			return 0;
		}
		$gone = self::left_out( $of[1] );
		$n    = 0;
		foreach ( array_chunk( array_map( 'strval', array_keys( $gone ) ), 500 ) as $part ) {
			$n += (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM `' . $wpdb->prefix . $table . '` WHERE ' . $of[0] . ' IN (' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- a table and a column named in KEPT; one placeholder per value.
		}
		return max( 0, (int) $count - $n );
	}

	/** The bell: its rows name what they are about only in their own words for the app. */
	const BELL = 'zdz_notifications';

	/** Is this what the bell kept of a notice of ours about a test: its Project, its estimate or a job of it? */
	private static function told_of_one( string $meta ): bool {
		$m = self::any() ? json_decode( $meta, true ) : null;
		if ( ! is_array( $m ) || 'jobs' !== ( $m['plugin'] ?? '' ) ) {
			return false;
		}
		$is = static function ( string $what, $key ): bool {
			return isset( self::left_out( $what )[ is_scalar( $key ) ? (string) $key : '' ] );
		};
		if ( '' !== (string) ( $m['project_id'] ?? '' ) ) {
			return $is( 'project', $m['project_id'] );
		}
		return $is( 'job', $m['source_id'] ?? '' ); // a job that is now somebody's
	}

	/**
	 * The keys of what belongs to a test, as [ key => true ], for one kind of column. Throws when the marks could not be
	 * read: a data file is not made of a guess.
	 */
	private static function left_out( string $what ): array {
		global $wpdb;
		if ( isset( self::$memo['out'][ $what ] ) ) {
			return self::$memo['out'][ $what ];
		}
		$m = self::ready() ? self::map() : array( 'own' => array(), 'est' => array() );
		if ( null === $m ) {
			throw new RuntimeException( 'the marks of test Projects could not be read' );
		}
		$keys = 'project' === $what ? $m['own'] : ( 'estimate' === $what ? $m['est'] : array() );
		// What hangs on a test: its rows' ids, by the test's own.
		$by = array(
			'job'        => array( 'SELECT id FROM ' . ZJOB_DB::table() . ' WHERE estimate_id IN ', 'est' ),
			'transition' => array( 'SELECT id FROM ' . Zdz_Flow_DB::transitions() . ' WHERE work_item_id IN ', 'own' ),
			'note'       => array( "SELECT id FROM {$wpdb->prefix}zdz_notes WHERE anchor_kind = 'project' AND anchor_id IN ", 'own' ),
		);
		if ( isset( $by[ $what ] ) && $m['own'] ) {
			list( $sql, $of ) = $by[ $what ];
			foreach ( array_chunk( array_map( 'strval', array_keys( $m[ $of ] ) ), 500 ) as $part ) {
				$wpdb->last_error = '';
				$ids              = $wpdb->get_col( $wpdb->prepare( $sql . '(' . implode( ',', array_fill( 0, count( $part ), '%s' ) ) . ')', $part ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the apps' own tables; one placeholder per value.
				if ( ! is_array( $ids ) || '' !== (string) $wpdb->last_error ) {
					throw new RuntimeException( 'what belongs to a test Project could not be read' );
				}
				$keys += array_flip( array_map( 'strval', $ids ) );
			}
		}
		return self::$memo['out'][ $what ] = array_fill_keys( array_map( 'strval', array_keys( $keys ) ), true );
	}

	/** zdz_export_non_portable_option_patterns: what an administrator opened to an account is decided on each site. */
	public static function stays_here( $patterns ) {
		$patterns   = is_array( $patterns ) ? $patterns : array();
		$patterns[] = '/^zjob_(?:privacy_view_mode|project_tests_ready|accn_\d+)$/';
		return $patterns;
	}

	/* ── The log ─────────────────────────────────────────────────────────────────────────────────────────── */

	/** A line in the site's own log, once a day for each key: what a sweep meets every quarter of an hour is said once. */
	public static function say_once( string $key, string $line ): void {
		$k = 'zjob_said_' . md5( $key );
		if ( isset( self::$memo['said'][ $k ] ) || ( function_exists( 'get_transient' ) && false !== get_transient( $k ) ) ) {
			return;
		}
		self::$memo['said'][ $k ] = true;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( $k, 1, DAY_IN_SECONDS );
		}
		error_log( $line );
	}
}
