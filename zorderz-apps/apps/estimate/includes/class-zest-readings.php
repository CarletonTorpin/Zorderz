<?php
/**
 * ZEST_Readings - what a person gave to the reader for a new estimate, from the press of the button until an estimate is made
 * from it or it is put away. Every reading is a row of the background queue, short words that are read while the person waits
 * too, so nothing typed, said, or photographed is lost when a phone goes to sleep, a line drops, or the app is closed.
 *
 *   zest_readings {}                       the person's readings that wait: being read, ready, or stopped
 *   zest_reading_keep { job, estimate }    the lines and the customer as they were changed on the screen, kept with the reading
 *   zest_reading_away { job }              put away; the words stay in the queue until it is cleaned
 *   zest_reading_again { job }             read once more: the same words and photos
 *
 *   status    queued, running     being read
 *             done                ready to look at
 *             error               it stopped; error_msg says why
 *             making              an estimate is being made from it: exactly one press gets that far (claim())
 *             used, away          closed: made into an estimate (estimate_row), or put away
 *
 * ONE READING, ONE ESTIMATE. The press that makes the estimate takes the reading with one conditional update. A second press, or
 * the same one sent again because its answer was lost, finds it taken and is given the estimate that was made.
 *
 * A READING NOBODY WORKS ON is noticed when the person's screen asks: the worker is called again, then the asking request
 * reads it itself (a site that cannot call itself still reads), and one that began and never ended is said to have stopped.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-reading-photos.php';

final class ZEST_Readings {

	const KEEP_DAYS = 7;       // how long a reading waits; also when the queue is cleaned
	const CALL_S    = 15;      // seconds in the queue before the worker is called again
	const HERE_S    = 40;      // seconds in the queue before the asking request reads it itself
	const DEAD_S    = 900;     // seconds of reading after which nothing can still be at work
	const MAKING_S  = 300;     // seconds after which the press that took it is over
	const SHOWN     = 20;
	const WAITING   = array( 'queued', 'running', 'done', 'error', 'making' );

	public static function init(): void {
		add_action( 'wp_ajax_zest_readings', array( __CLASS__, 'ajax_list' ) );
		add_action( 'wp_ajax_zest_reading_keep', array( __CLASS__, 'ajax_keep' ) );
		add_action( 'wp_ajax_zest_reading_away', array( __CLASS__, 'ajax_away' ) );
		add_action( 'wp_ajax_zest_reading_again', array( __CLASS__, 'ajax_again' ) );
	}

	/* ------------------------------------------------------------------ the queue */

	private static function table(): string {
		return ZEST_DB::jobs_table();
	}

	/** The site's own clock as a number, for the difference between two stored times. */
	private static function seconds( string $stored = '' ): int {
		return (int) strtotime( ( '' !== $stored ? $stored : current_time( 'mysql' ) ) . ' UTC' );
	}

	/** Seconds since a stored time; never below 0. */
	private static function age( string $stored ): int {
		return max( 0, self::seconds() - self::seconds( $stored ) );
	}

	/** The stored time before which a reading is too old to wait. */
	public static function oldest(): string {
		return gmdate( 'Y-m-d H:i:s', self::seconds() - self::KEEP_DAYS * 86400 );
	}

	/**
	 * Put something in the queue: { id, new }. $key names one press of the button (32 letters and digits at most): sent again on
	 * a weak line it finds the reading it already made (new: false), and nothing is read twice.
	 */
	public static function put( int $uid, string $text, array $images, array $ctx, string $key = '', string $status = 'queued' ): array {
		global $wpdb;
		$t    = self::table();
		$key  = substr( (string) preg_replace( '/[^a-f0-9]/', '', strtolower( $key ) ), 0, 40 );
		$lock = '';
		if ( strlen( $key ) >= 16 ) {
			$lock = 'zest_read_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . $wpdb->prefix . $uid . $key );
			$held = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', $lock ) );
			$lock = '1' === (string) $held ? $lock : '';
			$had  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE user_id = %d AND client_key = %s ORDER BY id LIMIT 1", $uid, $key ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::jobs_table())
			if ( $had > 0 ) {
				self::unlock( $lock );
				return array( 'id' => $had, 'new' => false );
			}
		}
		$now  = current_time( 'mysql' );   // the site's time, as every reader of the queue takes it
		$made = $wpdb->insert( $t, array(
			'user_id'      => $uid,
			'status'       => $status,
			'input_text'   => $text,
			'image_urls'   => (string) wp_json_encode( array_values( $images ) ),
			'context_json' => (string) wp_json_encode( $ctx ),
			'client_key'   => $key,
			'created_at'   => $now,
			'updated_at'   => $now,
		) );
		$id   = false !== $made ? (int) $wpdb->insert_id : 0;
		self::unlock( $lock );
		if ( $id > 0 ) {
			ZEST_Progress::set( $id, 'queued', 5 );
		}
		return array( 'id' => $id, 'new' => $id > 0 );
	}

	private static function unlock( string $lock ): void {
		if ( '' !== $lock ) {
			global $wpdb;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** The person's own reading, or null; never the dictation of a Privacy View account's test estimate, which answers elsewhere. */
	public static function one( int $job, int $uid ): ?array {
		if ( $job <= 0 || $uid <= 0 ) {
			return null;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d AND user_id = %d', $job, $uid ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		return is_array( $row ) && empty( self::ctx( $row )['_pv_test'] ) ? $row : null;
	}

	private static function ctx( array $row ): array {
		$c = json_decode( (string) ( $row['context_json'] ?? '' ), true );
		return is_array( $c ) ? $c : array();
	}

	/** From one status to another, when it has it: true for the one request that did it. */
	private static function move( int $job, int $uid, string $from, string $to, array $more = array() ): bool {
		global $wpdb;
		return 1 === (int) $wpdb->update( self::table(), array( 'status' => $to, 'updated_at' => current_time( 'mysql' ) ) + $more, array( 'id' => $job, 'user_id' => $uid, 'status' => $from ) );
	}

	/* ------------------------------------------------------------------ one reading, one estimate */

	/**
	 * Take a reading to make its estimate: { state: 'yours' | 'made' | 'busy' | 'none', row }. made: the estimate it became is
	 * row. busy: another press is at it. none: there is no such reading any more, or it is not ready; the estimate is made without one.
	 */
	public static function claim( int $job, int $uid ): array {
		$row = self::one( $job, $uid );
		if ( ! $row ) {
			return array( 'state' => 'none', 'row' => 0 );
		}
		$row = self::looked_after( $row );
		// One that was put away in another window still stands on this screen: its press takes it too, so that the same press sent again finds it taken.
		if ( in_array( $row['status'], array( 'done', 'away' ), true ) && self::move( $job, $uid, $row['status'], 'making' ) ) {
			return array( 'state' => 'yours', 'row' => 0 );
		}
		$row = self::one( $job, $uid ) ?? $row;
		if ( in_array( $row['status'], array( 'used', 'making' ), true ) ) {
			return 'used' === $row['status'] ? array( 'state' => 'made', 'row' => (int) $row['estimate_row'] ) : array( 'state' => 'busy', 'row' => 0 );
		}
		return array( 'state' => 'none', 'row' => 0 );
	}

	/** The estimate's row exists; from here a press that dies in the middle still leads to it. */
	public static function has_row( int $job, int $uid, int $row ): void {
		if ( $job > 0 && $row > 0 ) {
			global $wpdb;
			$wpdb->update( self::table(), array( 'estimate_row' => $row ), array( 'id' => $job, 'user_id' => $uid, 'status' => 'making' ) );
		}
	}

	/** The photos of the reading this estimate was made from. */
	public static function photos_of( int $row, int $uid ): array {
		global $wpdb;
		$urls = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT image_urls FROM ' . self::table() . ' WHERE estimate_row = %d AND user_id = %d ORDER BY id DESC LIMIT 1', $row, $uid ) ), true ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table
		return is_array( $urls ) ? array_values( array_filter( $urls, 'is_string' ) ) : array();
	}

	public static function made( int $job, int $uid, int $row ): void {
		self::move( $job, $uid, 'making', 'used', array( 'estimate_row' => $row ) );
	}

	/** Nothing was made: it waits again, with what stands on the screen now. */
	public static function back( int $job, int $uid, array $estimate = array() ): void {
		if ( self::move( $job, $uid, 'making', 'done', array( 'estimate_row' => 0 ) ) && $estimate ) {
			self::keep( $job, $uid, $estimate );
		}
	}

	/* ------------------------------------------------------------------ several that were sent together: one at a time */

	/** The first of a group that still waits, unless one of it is being read; 0 for none. */
	public static function next_of( int $uid, string $group ): int {
		if ( ! preg_match( '/\A[a-f0-9]{8,40}\z/', $group ) ) {
			return 0;
		}
		global $wpdb;
		$t    = self::table();
		$like = '%' . $wpdb->esc_like( '"group":"' . $group . '"' ) . '%';
		$busy = (string) $wpdb->get_var( $wpdb->prepare( "SELECT updated_at FROM {$t} WHERE user_id = %d AND status = 'running' AND context_json LIKE %s ORDER BY updated_at DESC LIMIT 1", $uid, $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::jobs_table())
		if ( '' !== $busy && self::age( $busy ) < self::DEAD_S ) {
			return 0;
		}
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE user_id = %d AND status = 'queued' AND context_json LIKE %s ORDER BY id LIMIT 1", $uid, $like ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above
	}

	/** May this queued reading begin now? One by itself always; one of several when it is the first that waits. */
	public static function its_turn( int $job, int $uid, string $group ): bool {
		return '' === $group || self::next_of( $uid, $group ) === $job;
	}

	/* ------------------------------------------------------------------ somebody has to be at work on it */

	/** A row as it is once whatever nobody works on any more was put right. $here: this request may read a late one itself. */
	public static function looked_after( array $row, bool $here = false ): array {
		$id  = (int) $row['id'];
		$uid = (int) $row['user_id'];
		$age = self::age( (string) $row['updated_at'] );
		if ( 'queued' === $row['status'] && $age >= self::CALL_S && ! self::its_turn( $id, $uid, (string) ( self::ctx( $row )['group'] ?? '' ) ) ) {
			return $row;
		}
		if ( $here && 'queued' === $row['status'] && $age >= self::HERE_S ) {
			ignore_user_abort( true );
			ZEST_Background::run_job( $id );   // takes it only when no worker has it
			return self::one( $id, $uid ) ?? $row;
		}
		if ( 'queued' === $row['status'] && $age >= self::CALL_S && ! get_transient( 'zest_called_' . $id ) ) {
			set_transient( 'zest_called_' . $id, 1, 120 );
			ZEST_Background::call( $id );
		}
		if ( 'running' === $row['status'] && $age >= self::DEAD_S && self::move( $id, $uid, 'running', 'error', array( 'error_msg' => __( 'The reading stopped before it was finished. What you gave is kept: read it again.', 'zorderz' ) ) ) ) {
			return self::one( $id, $uid ) ?? $row;
		}
		if ( 'making' === $row['status'] && $age >= self::MAKING_S && self::move( $id, $uid, 'making', (int) $row['estimate_row'] > 0 ? 'used' : 'done' ) ) {
			return self::one( $id, $uid ) ?? $row;
		}
		return $row;
	}

	/* ------------------------------------------------------------------ on the screen */

	/** The person's readings that wait, newest first. */
	public static function mine( int $uid ): array {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE user_id = %d AND status IN ('queued','running','done','error','making') AND created_at > %s ORDER BY id DESC LIMIT 60", $uid, self::oldest() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed name (ZEST_DB::jobs_table())
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$ctx = self::ctx( $row );
			if ( ! empty( $ctx['_pv_test'] ) || ! in_array( (string) ( $ctx['mode'] ?? '' ), array( '', 'modify' ), true ) ) {
				continue;   // a test estimate's, a document that is imported, measurements for an estimate that is made
			}
			$row = self::looked_after( $row );
			if ( ! in_array( $row['status'], self::WAITING, true ) ) {
				continue;
			}
			$out[] = self::view( $row );
			if ( count( $out ) >= self::SHOWN ) {
				break;
			}
		}
		return $out;
	}

	/** One reading as its card says it. */
	public static function view( array $row ): array {
		$ctx  = self::ctx( $row );
		$res  = 'done' === $row['status'] || 'making' === $row['status'] ? json_decode( (string) ( $row['result_json'] ?? '' ), true ) : null;
		$est  = is_array( $res ) && is_array( $res['estimate'] ?? null ) ? $res['estimate'] : ( is_array( $res ) && is_array( $res['preview'] ?? null ) ? $res['preview'] : array() );
		$who  = is_array( $est['customer'] ?? null ) ? $est['customer'] : array();
		$name = trim( (string) ( is_scalar( $who['name'] ?? '' ) ? ( $who['name'] ?? '' ) : '' ) );
		$name = '' !== $name ? $name : trim( ( is_scalar( $est['customer_name'] ?? '' ) ? (string) ( $est['customer_name'] ?? '' ) : '' ) );
		$said = trim( (string) preg_replace( '/\s+/u', ' ', (string) $row['input_text'] ) );
		$pics = json_decode( (string) $row['image_urls'], true );
		$made = self::made_since( $name, (int) $row['user_id'], (string) $row['created_at'] );
		return array(
			'job'    => (int) $row['id'],
			'status' => (string) $row['status'],
			'name'   => $name,
			'items'  => count( array_filter( (array) ( $est['line_items'] ?? array() ), 'is_array' ) ),
			'words'  => mb_strlen( $said, 'UTF-8' ) > 90 ? mb_substr( $said, 0, 87, 'UTF-8' ) . '...' : $said,
			'photos' => is_array( $pics ) ? count( $pics ) : 0,
			'when'   => self::when( (string) $row['updated_at'] ),
			'age'    => self::age( (string) $row['created_at'] ),
			'stage'  => in_array( $row['status'], array( 'queued', 'running' ), true ) ? (string) ZEST_Progress::get( (int) $row['id'] )['stage'] : '',
			'error'  => 'error' === $row['status'] ? (string) $row['error_msg'] : '',
			'mode'   => 'modify' === ( $ctx['mode'] ?? '' ) ? 'modify' : '',
			'for'    => is_array( $ctx['for'] ?? null ) ? $ctx['for'] : null,
			'group'  => (string) ( $ctx['group'] ?? '' ),
			'number' => (string) ( $ctx['number'] ?? '' ),
			'twin'   => $made,
		) + ( absint( $est['billed'] ?? 0 ) > 0 ? array( 'billed' => absint( $est['billed'] ) ) : array() ) + ZEST_Reading_Photos::for_card( $ctx, (array) ( $est['image_urls'] ?? array() ), (int) $row['user_id'] );
	}

	/** "2:14 PM" today, with the day before that. */
	private static function when( string $stored ): string {
		$at   = self::seconds( $stored );
		$utc  = new DateTimeZone( 'UTC' );   // the stored time is the site's own already
		$time = (string) wp_date( (string) get_option( 'time_format', 'g:i a' ), $at, $utc );
		if ( substr( $stored, 0, 10 ) === substr( (string) current_time( 'mysql' ), 0, 10 ) ) {
			return $time;
		}
		return (string) wp_date( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_format() : 'n/j/Y', $at, $utc ) . ', ' . $time;
	}

	/** The number of an estimate this person made for the same name since: the reading may be a second one of the same work. */
	private static function made_since( string $name, int $uid, string $since ): string {
		if ( '' === $name ) {
			return '';
		}
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT billing_doc_num FROM ' . ZEST_DB::estimates_table() . " WHERE created_by = %d AND customer_name = %s AND created_at >= %s AND status <> 'void'" . ZEST_Access::real_sql() . ' ORDER BY id DESC LIMIT 1', $uid, $name, $since ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; real_sql() is one of two fixed texts
	}

	/** The reading's lines and customer as they stand on the screen now: what the person changed is kept too. */
	public static function keep( int $job, int $uid, array $estimate ): bool {
		$row = self::one( $job, $uid );
		$res = $row && 'done' === $row['status'] ? json_decode( (string) $row['result_json'], true ) : null;
		if ( ! is_array( $res ) || ! is_array( $res['estimate'] ?? null ) ) {
			return false;
		}
		$new = array_intersect_key( $estimate, array_flip( array( 'customer', 'customer_name', 'customer_email', 'line_items', 'notes', 'reference', 'price_hold', 'billing_cust_id', 'picked' ) ) );
		if ( ! is_array( $new['line_items'] ?? null ) ) {
			unset( $new['line_items'] );
		}
		if ( ! array_key_exists( 'billing_cust_id', $new ) ) {
			unset( $res['estimate']['billing_cust_id'], $res['estimate']['picked'] );
		}
		if ( absint( $estimate['billed'] ?? 0 ) > 0 ) {
			$new['billed'] = absint( $estimate['billed'] );   // the work is done: the visit whose invoice this is
		}
		$res['estimate'] = $new + $res['estimate'];
		if ( isset( $estimate['rejected'] ) && is_array( $estimate['rejected'] ) ) {
			$res['rejected'] = array_values( $estimate['rejected'] );
		}
		if ( class_exists( 'ZEST_Sealed' ) ) {
			$res = ZEST_Sealed::result_in( $res );   // a gate code typed into a line is never kept plain
		}
		$json = wp_json_encode( $res );
		if ( ! is_string( $json ) || strlen( $json ) > 400000 ) {
			return false;
		}
		global $wpdb;
		$wpdb->update( self::table(), array( 'result_json' => $json ), array( 'id' => $job, 'user_id' => $uid, 'status' => 'done' ) );
		return true;
	}

	/**
	 * The photos a reading of several was given (ZEST_Reading_Photos): $ctx with them in place of its context. $read: its words
	 * go to the reader once more, together with these photos; only a finished one does, and only one press gets that far.
	 */
	public static function keep_photos( int $job, int $uid, array $ctx, bool $read ): bool {
		$json = (string) wp_json_encode( $ctx );
		if ( $read ) {
			if ( ! self::move( $job, $uid, 'done', 'queued', array( 'context_json' => $json, 'image_urls' => (string) wp_json_encode( ZEST_Reading_Photos::given( $ctx ) ) ) ) ) {
				return false;
			}
			ZEST_Progress::set( $job, 'queued', 5 );
			delete_transient( 'zest_called_' . $job );
			if ( self::its_turn( $job, $uid, (string) ( $ctx['group'] ?? '' ) ) ) {
				ZEST_Background::call( $job );
			}
			return true;
		}
		global $wpdb;
		return false !== $wpdb->update( self::table(), array( 'context_json' => $json ), array( 'id' => $job, 'user_id' => $uid ) );
	}

	/* ------------------------------------------------------------------ requests */

	private static function person(): int {
		$uid = ZEST_Access::guard();
		ZEST_Access::no_kiosk( $uid );
		return $uid;
	}

	private static function job(): int {
		return isset( $_POST['job'] ) ? absint( wp_unslash( $_POST['job'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- person() checked the nonce first
	}

	public static function ajax_list(): void {
		wp_send_json_success( array( 'readings' => self::mine( self::person() ) ) );
	}

	public static function ajax_keep(): void {
		$uid = self::person();
		$est = isset( $_POST['estimate'] ) ? json_decode( (string) wp_unslash( $_POST['estimate'] ), true ) : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Missing -- JSON, only its known fields are taken (keep()); nonce checked by person()
		if ( ! is_array( $est ) || ! self::keep( self::job(), $uid, $est ) ) {
			wp_send_json_error( array( 'message' => __( 'Your changes could not be kept on the site just now. They are still on this screen.', 'zorderz' ) ) );
		}
		wp_send_json_success();
	}

	public static function ajax_away(): void {
		$uid = self::person();
		$row = self::one( self::job(), $uid );
		foreach ( $row ? array( 'done', 'error', 'queued' ) : array() as $from ) {
			if ( self::move( (int) $row['id'], $uid, $from, 'away' ) ) {
				break;
			}
		}
		wp_send_json_success();
	}

	public static function ajax_again(): void {
		$uid = self::person();
		$row = self::one( self::job(), $uid );
		if ( ! $row || ! self::move( (int) $row['id'], $uid, 'error', 'queued', array( 'error_msg' => '' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'That reading is not here any more.', 'zorderz' ) ) );
		}
		ZEST_Progress::set( (int) $row['id'], 'queued', 5 );
		delete_transient( 'zest_called_' . (int) $row['id'] );
		ZEST_Background::call( (int) $row['id'] );
		wp_send_json_success( array( 'job' => (int) $row['id'] ) );
	}
}
