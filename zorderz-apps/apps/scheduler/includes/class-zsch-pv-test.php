<?php
/**
 * ZSCH_PV_Test — the Privacy View account's own test visit.
 *
 * An administrator may let the Privacy View account book visits on its own test
 * Projects (Zorderz settings, "Schedule in Privacy View"). Such a visit is an
 * ordinary shared appointment with a mark on the row itself:
 *
 *   wp_zsch_appointments.pv_test   the account's user id on a test visit, 0 on
 *                                  every other one. Written in the same insert
 *                                  that makes the visit, by create() below and
 *                                  nowhere else, never from a request field and
 *                                  never changed afterwards.
 *
 *   "the two"       the account the mark names, and the administrator who may
 *                   message it (ZDZ_Privacy_View::dm_partner()), read at the
 *                   moment of use and never stored. Nobody else: not another
 *                   administrator, not the shared device. With no viewer (cron)
 *                   a test visit is shown to no one.
 *   everyone else   sees the visit as busy time only: no title, place, notes or
 *                   Project, on every surface. They cannot change it, and the
 *                   general editor changes it for nobody: the two move and
 *                   cancel it from the booking sheet or through the Job's time.
 *
 * Because the mark is on the row, the rule holds whatever the Projects app is
 * doing: switched off, updated, or absent.
 *
 * The column is added by db/migrate-1.11.0.php. ready() trusts the option that
 * migration writes (1 once a DESCRIBE that answered showed the column), never a
 * version number. The log lines carry numbers only.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_PV_Test {

	/** 1 once pv_test was seen on the appointments table (db/migrate-1.11.0.php writes it). */
	const COL_OPTION = 'zsch_pv_test_col';

	/**
	 * The mark create() hands ZSCH_Appointments::create() for the length of one
	 * call, and for that actor only: array( 'pv' => int, 'actor' => int ) or null.
	 * Private: nothing outside this class can set it.
	 *
	 * @var array|null
	 */
	private static $pending = null;

	/* ------------------------------------------------------------------ words */

	/** The title everyone but the two sees. */
	public static function busy_title(): string {
		return __( 'Busy', 'zorderz' );
	}

	/** Said when the general editor is asked to book for a test Project. */
	public static function w_book_only(): string {
		return __( 'A test Project\'s visit is booked from its Project, with Book.', 'zorderz' );
	}

	/** Said when anyone but the two would be the booker or on the visit. */
	public static function w_crew(): string {
		return __( 'A test visit is only for the test account or its admin.', 'zorderz' );
	}

	/** Said when the general editor is asked to change or delete a test visit. */
	public static function w_change(): string {
		return __( 'A test visit is moved or cancelled from its Project.', 'zorderz' );
	}

	/* ------------------------------------------------------------------ the business's test mark */

	/**
	 * The words every test customer's name carries ("Test Customer" until the
	 * business chooses its own). A test visit's title ends with them, so the two
	 * people who see it can tell it from a real one.
	 */
	public static function test_mark(): string {
		$m = '';
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'test_mark' ) ) {
			$m = trim( (string) ZDZ_Privacy_View::test_mark() );
		} elseif ( class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'test_mark' ) ) {
			$m = trim( (string) ZEST_Terms_Note::test_mark() );
		}
		return '' !== $m ? $m : 'Test Customer';
	}

	/** Does this customer's name carry the test mark? Nobody to ask: no. */
	public static function is_test_name( string $name ): bool {
		if ( '' === trim( $name ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_test_name' ) ) {
			return true === ZDZ_Privacy_View::is_test_name( $name );
		}
		return class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'is_test' ) && true === ZEST_Terms_Note::is_test( $name );
	}

	/* ------------------------------------------------------------------ the column */

	/** Can the Schedule hold the mark? The option, not the version: a DESCRIBE that answered saw the column. */
	public static function ready(): bool {
		return 1 === (int) get_option( self::COL_OPTION, 0 );
	}

	/* ------------------------------------------------------------------ who */

	/** The administrator who may message the account, read now; 0 when none is chosen or nobody can be asked. */
	public static function admin_id(): int {
		try {
			return ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) )
				? max( 0, (int) ZDZ_Privacy_View::dm_partner() )
				: 0;
		} catch ( \Throwable $e ) {
			return 0;   // closed: only the account
		}
	}

	/**
	 * Is $uid the Privacy View account? null when that cannot be asked (no theme
	 * class or method, or it threw): "cannot tell", which create() takes as no.
	 * Always an explicit id, never the signed-in default.
	 */
	public static function is_account( int $uid ): ?bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return null;
		}
		try {
			return true === ZDZ_Privacy_View::is_on( $uid );
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * The account and its admin, without 0 and without a repeat. No account (0): nobody.
	 *
	 * @return int[]
	 */
	public static function two( int $pv ): array {
		if ( $pv <= 0 ) {
			return array();
		}
		$out   = array( $pv );
		$admin = self::admin_id();
		if ( $admin > 0 && $admin !== $pv ) {
			$out[] = $admin;
		}
		return $out;
	}

	/* ------------------------------------------------------------------ the mark */

	/** The account's id on this appointment row, or 0. The row's own pv_test when it carries one, else asked by its id. */
	public static function of( array $row ): int {
		if ( array_key_exists( 'pv_test', $row ) ) {
			return max( 0, (int) $row['pv_test'] );
		}
		$id = (int) ( $row['id'] ?? 0 );
		if ( $id <= 0 || ! self::ready() ) {
			return 0;
		}
		global $wpdb;
		return max( 0, (int) $wpdb->get_var( $wpdb->prepare(
			'SELECT pv_test FROM ' . $wpdb->prefix . 'zsch_appointments WHERE id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is $wpdb->prefix plus a fixed name; the id is a placeholder
			$id
		) ) );
	}

	/** May $viewer see this appointment as it is? Not a test visit: yes. A test visit: only the two. */
	public static function sees( int $viewer, array $row ): bool {
		$pv = self::of( $row );
		if ( $pv <= 0 ) {
			return true;
		}
		return $viewer > 0 && in_array( $viewer, self::two( $pv ), true );
	}

	/** Is this a test visit that $viewer is not one of the two for? */
	public static function hides( int $viewer, array $row ): bool {
		return ! self::sees( $viewer, $row );
	}

	/** The mark on a bundle the Schedule composed itself or claimed by its token, or 0. */
	public static function bundle_pv( $bundle ): int {
		return is_array( $bundle ) ? max( 0, (int) ( $bundle['pv_test'] ?? 0 ) ) : 0;
	}

	/**
	 * A shaped appointment (ZSCH_Appointments::shape_row()) as everyone but the
	 * two sees it: the time it takes and who it keeps busy, nothing of what or
	 * where. The id, the owner, the crew ids, the times, all-day and the scope
	 * are kept, so free and busy stay true.
	 */
	public static function busy_shape( array $shaped ): array {
		$shaped['title']     = self::busy_title();
		$shaped['location']  = '';
		$shaped['body']      = '';
		$shaped['job_id']    = '';
		$shaped['kind']      = '';
		$shaped['color']     = '';
		$shaped['attendees'] = array();
		$shaped['busy_only'] = true;
		$shaped['can_edit']  = false;
		return $shaped;
	}

	/* ------------------------------------------------------------------ the only writer */

	/**
	 * Make a test visit for the account $pv: the only writer of pv_test.
	 *
	 * $data is what ZSCH_Appointments::create() takes; a helper list may come as
	 * $data['participant_user_ids'] or $server['participant_user_ids'].
	 *
	 * Refused unless: the column is ready; $pv is a Privacy View account, asked
	 * strictly; $actor is one of the two; the owner (owner_id, or the actor when
	 * none is named) and every helper are among the two; the visit is shared; and
	 * it does not repeat. A test visit invites nobody by e-mail. Then the
	 * ordinary create() writes it, with the mark in the same insert.
	 *
	 * @param int   $actor
	 * @param array $data
	 * @param int   $pv     the Privacy View account's user id.
	 * @param array $origin { ns, ref_id } the visit is for (server-side only).
	 * @param array $server what ZSCH_Appointments::create() takes from code only.
	 * @return array create()'s answer, with `pv_test` (the mark as stored) on
	 *               success; or { success: false, error, code: zsch_pv_* }.
	 */
	public static function create( int $actor, array $data, int $pv, array $origin = array(), array $server = array() ): array {
		if ( ! self::ready() ) {
			return self::refuse( self::w_book_only(), 'zsch_pv_not_ready', $actor, $pv );
		}
		if ( $pv <= 0 || true !== self::is_account( $pv ) ) {
			return self::refuse( self::w_crew(), 'zsch_pv_not_account', $actor, $pv );
		}
		$two = self::two( $pv );
		if ( $actor <= 0 || ! in_array( $actor, $two, true ) ) {
			return self::refuse( self::w_crew(), 'zsch_pv_booker', $actor, $pv );
		}
		$owner = (int) ( $data['owner_id'] ?? 0 );
		if ( $owner <= 0 ) {
			$owner = $actor;   // create() makes the actor the owner when none is named
		}
		if ( ! in_array( $owner, $two, true ) ) {
			return self::refuse( self::w_crew(), 'zsch_pv_crew', $actor, $pv );
		}
		$helpers = array_merge(
			self::ids( $data['participant_user_ids'] ?? array() ),
			self::ids( $server['participant_user_ids'] ?? array() )
		);
		if ( array() !== array_diff( $helpers, $two ) ) {
			return self::refuse( self::w_crew(), 'zsch_pv_crew', $actor, $pv );
		}
		if ( 'shared' !== (string) ( $data['calendar_scope'] ?? '' ) ) {
			return self::refuse( self::w_book_only(), 'zsch_pv_scope', $actor, $pv );
		}
		$rdate = $data['rdate'] ?? '';
		if ( '' !== trim( (string) ( $data['rrule'] ?? '' ) ) || '' !== trim( is_array( $rdate ) ? implode( '', $rdate ) : (string) $rdate ) ) {
			return self::refuse( self::w_book_only(), 'zsch_pv_repeats', $actor, $pv );
		}

		if ( empty( $origin ) && '' !== (string) ( $data['origin_ns'] ?? '' ) ) {
			$origin = array( 'ns' => (string) $data['origin_ns'], 'ref_id' => (string) ( $data['origin_ref'] ?? '' ) );
		}
		$data['attendees'] = array();   // a mailbox would e-mail an invitation to each; the two are its owner and helper
		unset( $data['pv_test'], $data['participant_user_ids'], $data['origin_ns'], $data['origin_ref'] );
		$server['participant_user_ids'] = array_values( array_unique( $helpers ) );

		self::$pending = array( 'pv' => $pv, 'actor' => $actor );
		try {
			$res = ZSCH_Appointments::create( $actor, $data, $origin, $server );
		} finally {
			self::$pending = null;
		}
		if ( is_wp_error( $res ) ) {
			return array( 'success' => false, 'error' => $res->get_error_message(), 'code' => $res->get_error_code() );
		}
		$res = is_array( $res ) ? $res : array( 'success' => false, 'error' => __( 'The visit could not be booked. Try again in a minute.', 'zorderz' ) );
		if ( ! empty( $res['success'] ) && ! empty( $res['id'] ) ) {
			$res['pv_test'] = self::of( array( 'id' => (int) $res['id'] ) );
			if ( empty( $res['replayed'] ) ) {
				self::log( 'test visit ' . (int) $res['id'] . ' made for account ' . $pv . ' by user ' . $actor . ', mark ' . (int) $res['pv_test'] );
			}
		}
		return $res;
	}

	/**
	 * The mark ZSCH_Appointments::create() writes into its insert: the one
	 * create() above is handing over, to that actor, once (taken, so a create a
	 * hook makes inside it gets none); 0 for every other create.
	 */
	public static function take_mark( int $actor ): int {
		$p             = self::$pending;
		self::$pending = null;
		if ( ! is_array( $p ) || (int) $p['actor'] !== $actor ) {
			return 0;
		}
		return max( 0, (int) $p['pv'] );
	}

	/* ------------------------------------------------------------------ pieces */

	/** @return int[] positive ids, from a list or a comma-separated string. */
	private static function ids( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : explode( ',', (string) $raw ) as $uid ) {
			$uid = (int) $uid;
			if ( $uid > 0 ) {
				$out[] = $uid;
			}
		}
		return $out;
	}

	private static function refuse( string $words, string $code, int $actor, int $pv ): array {
		self::log( 'create refused (' . $code . ') for account ' . $pv . ' by user ' . $actor );
		return array( 'success' => false, 'error' => $words, 'code' => $code );
	}

	/* ------------------------------------------------------------------ the company's data file */

	/** The tables beside the appointments that say something of one visit, by its appointment_id. */
	const BESIDE = array( 'zsch_participants', 'zsch_writeback_map', 'zsch_graph_map', 'zsch_change_log' );

	/** @return int[] the test visits; throws when they could not be read, so no file is made of a guess. */
	private static function test_visits(): array {
		global $wpdb;
		if ( ! self::ready() ) {
			return array(); // no column, so no test visit
		}
		$ids = $wpdb->get_col( 'SELECT id FROM ' . $wpdb->prefix . 'zsch_appointments WHERE pv_test > 0' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is $wpdb->prefix plus a fixed name.
		if ( ! is_array( $ids ) || '' !== (string) ( $wpdb->last_error ?? '' ) ) {
			throw new RuntimeException( 'the test visits could not be read' );
		}
		return array_map( 'intval', $ids );
	}

	/** zdz_export_table_rows: the company's data file holds no test visit, nor what is kept about one. */
	public static function export_rows( $rows, $table = '' ) {
		$key = 'zsch_appointments' === $table ? 'id' : ( in_array( $table, self::BESIDE, true ) ? 'appointment_id' : '' );
		$ids = is_array( $rows ) && '' !== $key ? array_flip( self::test_visits() ) : array();
		return ! $ids ? $rows : array_values( array_filter( $rows, static function ( $r ) use ( $key, $ids ) {
			return ! is_array( $r ) || ! isset( $ids[ (int) ( $r[ $key ] ?? 0 ) ] );
		} ) );
	}

	/** zdz_export_table_count: nor does the page that offers the file count one. */
	public static function export_count( $count, $table = '' ) {
		global $wpdb;
		$beside = in_array( $table, self::BESIDE, true );
		$ids    = $beside || 'zsch_appointments' === $table ? self::test_visits() : array();
		if ( ! $ids ) {
			return $count;
		}
		$n = ! $beside ? count( $ids ) : (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->prefix . $table . ' WHERE appointment_id IN (' . implode( ',', $ids ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- a table named in BESIDE; whole numbers only.
		return max( 0, (int) $count - $n );
	}

	/** One line, numbers only. */
	public static function log( string $msg ): void {
		error_log( 'Zorderz Scheduler test visits: ' . $msg ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}
}
