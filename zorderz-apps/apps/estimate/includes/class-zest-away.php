<?php
/**
 * ZEST_Away - Estimates goes on working while the billing system does not answer, and where there is none.
 *
 *   a person saves an estimate, changes one, sends one
 *        |
 *        +-- the billing system answers ........ as always; what it says of an estimate is kept (table zest_away, `there`)
 *        |
 *        +-- it does not ....................... the Document desk takes the estimate over: a document of the desk stands for
 *                                                the row (ZEST_Desk_Estimates), is emailed, opened and approved like any other,
 *                                                and the desk's line (ZEST_Desk_Catchup) brings it to the billing system later
 *
 * THE ROW IS WHAT PEOPLE WORK ON. The lists, the opened estimate, its photos and its CRM lead are the row's, on a good day
 * and on a bad one. The desk's document only follows the row (follow()): before it is emailed, before the line takes it, and
 * every few minutes until it does. While it lags behind, its customer cannot approve it and the line does not send it, so
 * nobody ever sends or approves an older version.
 *
 * ONE NUMBER. A new estimate has the desk's number (DESK-E-MMDD-XXXX) from the start, and the billing system gets it in the
 * reference field. So the same number is on the list, in the email and on the customer's page, and an estimate whose answer
 * was lost is found by it and never made twice. Once the billing system has given its own number, the row carries that one.
 *
 * kind: new (it is to be made there), own (there is no billing system: it is the desk's for good), into (a change to one the
 * billing system has). state: saving (between the save and the first answer), waits, done, void; '' when only a copy is kept.
 *
 * THE SWITCH (option zest_away_mode, off until an administrator turns it on; estimates.away in an Identity Pack). Practice
 * lets one administrator work for half an hour as if the billing system did not answer, with test customers only. While both
 * are off nothing here is asked, and every request to the billing system and the CRM is what it was.
 *
 * Log lines hold row ids, numbers and codes: never a customer.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-own-lines.php';
require_once __DIR__ . '/trait-zest-away-answers.php';
require_once __DIR__ . '/trait-zest-away-new.php';
require_once __DIR__ . '/trait-zest-away-into.php';
require_once __DIR__ . '/trait-zest-away-watch.php';
require_once __DIR__ . '/trait-zest-away-care.php';

final class ZEST_Away {

	use ZEST_Away_Answers;
	use ZEST_Away_New;
	use ZEST_Away_Into;
	use ZEST_Away_Watch;
	use ZEST_Away_Care;

	/** 'on' | 'off' (default). */
	const MODE = 'zest_away_mode';
	/** The job that looks after what is unfinished, and the one that follows a customer's approval. */
	const TEND     = 'zest_away_tend';
	const ACCEPTED = 'zest_away_accepted';
	/** That it did not answer a moment ago (a transient), and since when it has not. */
	const DOWN  = 'zest_away_down';
	const SINCE = 'zest_away_since';
	/** That something is unfinished. */
	const OPEN = 'zest_away_open';

	/** Seconds: the question itself, any other request while this is on, how long one silence counts, and a practice. */
	const PING_S     = 6;
	const ASK_S      = 10;
	const DOWN_S     = 60;
	const PRACTICE_S = 1800;
	/** The notice to the desk's administrators; what was said and when; how often it is looked at, after how long something is said, and how soon again. */
	const BELL    = 'desk_sending';
	const CARE    = 'zest_away_care';
	const CARE_S  = 3600;
	const STUCK_S = 7200;
	const AGAIN_S = 86400;
	/** One round of tend(), and how old a save must be before it is taken for one that ended half way. */
	const TEND_S = 20;
	const SAVE_S = 120;
	/** SQL: a record with something left to do. */
	const UNDONE = "state IN ( 'saving', 'waits' ) OR note = 'rebind' OR rest = 1";
	/** Documents that stand for a row, looked at in one round. */
	const STAND_MAX = 100;

	/** The records read in this request: row id => record or null. */
	private static $kept = array();
	/** The table could not be read a moment ago: what waits is not known. */
	private static $unread = false;

	public static function init(): void {
		add_action( self::TEND, array( __CLASS__, 'tend' ) );
		add_action( self::TEND, array( __CLASS__, 'look_after' ), 30, 0 );
		add_action( self::ACCEPTED, array( __CLASS__, 'accepted' ) );
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		add_action( 'zest_billing_saved', array( __CLASS__, 'written' ), 5, 3 );
		add_action( 'init', array( __CLASS__, 'sync_schedule' ), 6 );   // after the desk's line has named its five minutes
	}

	/** Tests, and a long run: forget what was read. */
	public static function flush(): void {
		self::$kept     = array();
		self::$unread   = false;
		self::$answered = null;
		self::$seen     = array();
	}

	/* ------------------------------------------------------------------ the records */

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'zest_away';
	}

	/** One row for each estimate that waits, or of which a copy is kept. */
	public static function schema( string $prefix, string $charset ): string {
		return "CREATE TABLE {$prefix}zest_away (
			row_id BIGINT(20) UNSIGNED NOT NULL,
			billing_id VARCHAR(50) NOT NULL DEFAULT '',
			kind VARCHAR(10) NOT NULL DEFAULT '',
			state VARCHAR(10) NOT NULL DEFAULT '',
			number VARCHAR(40) NOT NULL DEFAULT '',
			first_number VARCHAR(40) NOT NULL DEFAULT '',
			doc_id VARCHAR(40) NOT NULL DEFAULT '',
			print_of VARCHAR(64) NOT NULL DEFAULT '',
			maybe TINYINT(4) NOT NULL DEFAULT 0,
			rest TINYINT(4) NOT NULL DEFAULT 0,
			tries INT(11) NOT NULL DEFAULT 0,
			note VARCHAR(40) NOT NULL DEFAULT '',
			made_by BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			waiting LONGTEXT NULL,
			there LONGTEXT NULL,
			there_at DATETIME NULL DEFAULT NULL,
			began_at DATETIME NULL DEFAULT NULL,
			changed_at DATETIME NULL DEFAULT NULL,
			PRIMARY KEY  (row_id),
			KEY idx_state (state),
			KEY idx_billing (billing_id),
			KEY idx_doc (doc_id),
			KEY idx_first (first_number)
		) {$charset};";
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function shape_of( $r ): ?array {
		if ( ! is_array( $r ) ) {
			return null;
		}
		foreach ( array( 'waiting', 'there' ) as $k ) {
			$v       = is_string( $r[ $k ] ?? null ) && '' !== $r[ $k ] ? json_decode( $r[ $k ], true ) : null;
			$r[ $k ] = is_array( $v ) ? $v : null;
		}
		return $r;
	}

	/** What is noted of this row, or null. */
	public static function of( int $row_id ): ?array {
		global $wpdb;
		if ( $row_id <= 0 ) {
			return null;
		}
		if ( ! array_key_exists( $row_id, self::$kept ) ) {
			$r            = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE row_id = %d', $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
			self::$unread = null === $r && '' !== (string) $wpdb->last_error;
			if ( self::$unread ) {
				return null;
			}
			self::$kept[ $row_id ] = self::shape_of( $r );
		}
		return self::$kept[ $row_id ];
	}

	/** Write these columns of a row's record, which is made when there is none. */
	private static function keep( int $row_id, array $set ): bool {
		global $wpdb;
		$set['changed_at'] = self::now();
		if ( isset( $set['number'], $set['kind'] ) && 'into' !== $set['kind'] ) {
			$set['first_number'] = $set['number'];   // a new estimate's own: its customer may ask by it for ever
		}
		foreach ( array( 'waiting', 'there' ) as $k ) {
			if ( isset( $set[ $k ] ) && is_array( $set[ $k ] ) ) {
				$set[ $k ] = (string) wp_json_encode( $set[ $k ] );
			}
		}
		unset( self::$kept[ $row_id ] );
		$there = $wpdb->get_var( $wpdb->prepare( 'SELECT row_id FROM ' . self::table() . ' WHERE row_id = %d', $row_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		if ( null === $there ) {
			if ( '' !== (string) $wpdb->last_error ) {
				return false;
			}
			return false !== $wpdb->insert( self::table(), array( 'row_id' => $row_id, 'began_at' => self::now() ) + $set );
		}
		return false !== $wpdb->update( self::table(), $set, array( 'row_id' => $row_id ) );
	}

	/** Is there a document of the desk that stands for this row now, for the billing system or for good? Its record, or null. */
	public static function stands_for( array $row ): ?array {
		$r = self::of( (int) ( $row['id'] ?? 0 ) );
		return null !== $r && 'waits' === (string) $r['state'] && '' !== (string) $r['doc_id'] ? $r : null;
	}

	/** The row a document of the desk stands for while it waits; 0 for none. */
	public static function row_of( string $doc_id ): int {
		global $wpdb;
		return '' === $doc_id ? 0 : (int) $wpdb->get_var( $wpdb->prepare( 'SELECT row_id FROM ' . self::table() . " WHERE doc_id = %s AND state = 'waits'", $doc_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
	}

	/** The rows that go to the billing system by themselves: new ones, and those with a change that waits. [ row id => kind ]. */
	public static function on_the_way(): array {
		if ( ! get_option( self::OPEN ) ) {
			return array();
		}
		global $wpdb;
		$rows = $wpdb->get_results( 'SELECT row_id, kind FROM ' . self::table() . " WHERE state IN ( 'waits', 'saving' )", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		return is_array( $rows ) ? array_map( 'strval', array_column( $rows, 'kind', 'row_id' ) ) : array();
	}

	/** The row that had this number of the desk's before the billing system gave it another; 0 for none. */
	public static function row_that_had( string $number ): int {
		$number = strtoupper( ltrim( $number, '#' ) );
		if ( ! class_exists( 'ZEST_Docs_Gate' ) || ! ZEST_Docs_Gate::is_temp_number( $number ) ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT row_id FROM ' . self::table() . ' WHERE first_number = %s ORDER BY row_id DESC LIMIT 1', $number ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
	}

	/** Has this estimate had this number before the billing system gave it another? */
	public static function had_number( int $row_id, string $number ): bool {
		$r = '' !== $number && class_exists( 'ZEST_Docs_Gate' ) && ZEST_Docs_Gate::is_temp_number( $number ) ? self::of( $row_id ) : null;
		return null !== $r && $number === (string) $r['first_number'];
	}

	/** When this app last heard what the billing system has of this row's estimate: a unix time, 0 when that is not noted. */
	public static function heard_at( int $row_id ): int {
		return (int) strtotime( (string) ( self::of( $row_id )['there_at'] ?? '' ) . ' UTC' );
	}

	private static function log( string $words ): void {
		error_log( 'Zorderz Estimates (away): ' . $words );
	}
}
