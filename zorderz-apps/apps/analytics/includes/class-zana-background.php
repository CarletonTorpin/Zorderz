<?php
/**
 * ZANA_Background — run a slow chat turn off the browser request (loopback relay).
 *
 * A slow (thinking) turn can take longer than a host's gateway keeps a browser request open. So the page queues the turn
 * (a row in wp_zana_turn_jobs) and gets a job id at once; a non-blocking request the site sends to itself runs the
 * model call and stores the result; the page asks for the job's status until it is there.
 *
 * run_job() calls the same ZANA_Chat::send() as the synchronous route, so the instructions, the Ai router, the one
 * outbound gate (ZDZ_Answer_Authority) and the saved transcript are the same either way. Where a site cannot send
 * itself a request, the page uses the synchronous route (ZANA_REST, assets/js/chat.js).
 *
 * STOP: the person may stop their own turn (stop(), {ns}/analytics/turn/<id>/stop). The row says so, and the turn asks at
 * its steps (stopped()): before the model is asked, and before anything its answer asked for is run. A stopped turn runs
 * no action; the chat keeps the lines the person had seen, and that it was stopped.
 *
 * While the turn runs, the lines its answer has finished may be on the job's row (ZANA_Live_Answer); status() hands
 * them to the page as `partial`, and the finished answer replaces them.
 *
 * SECURITY: the client-facing enqueue/status endpoints are REST routes gated exactly
 * like the chat route (ZANA_REST::can_access, on the REAL user) and every read is
 * scoped to the caller's own jobs. The loopback runner is a SEPARATE request that
 * cannot carry that gate, so it is signature-gated (wp_hash over job id + the job's
 * stored owner) — a caller cannot trigger a run without the site secret. No identity
 * or business data lives here; a job row holds only the user's own message.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Background {

	/** The turn this request runs: its job's id and its person; null in a request that runs none. */
	private static $running = null;

	/** What the chat keeps of the stopped turn: the lines the person had seen, and that it was stopped. */
	private static $left = '';

	/** Register the loopback runner + housekeeping. Client endpoints live in ZANA_REST. */
	public static function boot(): void {
		// The loopback runner is a SEPARATE request — register it on every load, not
		// only after an enqueue, or the background turn never runs. Signature-gated.
		add_action( 'wp_ajax_zana_run_loopback', array( __CLASS__, 'ajax_loopback' ) );
		add_action( 'wp_ajax_nopriv_zana_run_loopback', array( __CLASS__, 'ajax_loopback' ) );
		add_action( 'zana_run_turn_job', array( __CLASS__, 'run_job' ) );
		add_action( 'zana_cleanup_stale_jobs', array( __CLASS__, 'cleanup_stale' ) );
		if ( ! wp_next_scheduled( 'zana_cleanup_stale_jobs' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'zana_cleanup_stale_jobs' );
		}
	}

	/**
	 * Enqueue a turn for $user_id and kick a non-blocking loopback runner.
	 * Access is already gated by the REST permission_callback (can_access) on the
	 * REAL user before we get here.
	 *
	 * @return array {ok, job?, error?}
	 */
	public static function enqueue( int $user_id, int $session_id, string $message ): array {
		$message = trim( wp_strip_all_tags( $message ) );
		if ( '' === $message ) {
			return array( 'ok' => false, 'error' => __( 'Empty message.', 'zorderz' ) );
		}

		// Nothing is queued for the shared device: a job row would outlive its one chat. Where it
		// may ask at all, its short turn runs in the request that asks (ZANA_Shared_Device).
		if ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $user_id ) ) {
			return array( 'ok' => false, 'error' => __( 'Async is not available on this device.', 'zorderz' ) );
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $user_id ) ) {
			return array( 'ok' => false, 'error' => ZANA_Agg_Lane::REFUSAL );   // totals only: nothing is queued (one queued before meets the same refusal in the turn itself)
		}

		global $wpdb;
		$now = current_time( 'mysql' );
		$inserted = $wpdb->insert(
			ZANA_DB::jobs_table(),
			array(
				'user_id'    => $user_id,
				'session_id' => $session_id,
				'status'     => 'queued',
				'message'    => $message,
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		$job_id = (int) $wpdb->insert_id;
		if ( ! $inserted || $job_id <= 0 ) {
			return array( 'ok' => false, 'error' => __( 'Could not queue the turn.', 'zorderz' ) );
		}

		// Fire a non-blocking loopback so the HTTP request returns immediately. Cookies
		// are passed so the background turn runs as the same logged-in user (any Core
		// service that reads the current user behaves exactly as on the sync path); the
		// signature — not the cookie — is the authorisation gate on the runner.
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'  => 0.01,
				'blocking' => false,
				'body'     => array(
					'action' => 'zana_run_loopback',
					'job'    => $job_id,
					'sig'    => self::sig( $job_id, $user_id ),
				),
				'cookies'  => $_COOKIE,
			)
		);

		return array( 'ok' => true, 'job' => $job_id, 'status' => 'queued' );
	}

	/** The loopback entry — verifies the signature against the job's owner, then runs it. */
	public static function ajax_loopback(): void {
		$job = isset( $_POST['job'] ) ? (int) $_POST['job'] : 0;
		$sig = isset( $_POST['sig'] ) ? sanitize_text_field( wp_unslash( $_POST['sig'] ) ) : '';
		if ( $job <= 0 || '' === $sig ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		global $wpdb;
		$owner = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT user_id FROM ' . ZANA_DB::jobs_table() . ' WHERE id = %d', $job )
		);
		if ( $owner <= 0 || ! hash_equals( self::sig( $job, $owner ), $sig ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		self::run_job( $job );
		wp_die();
	}

	/**
	 * Process one queued turn: run ZANA_Chat::send(), as the synchronous route does, and
	 * store its result. A turn that is running or done is not run again.
	 */
	public static function run_job( $job_id ): void {
		global $wpdb;
		$job_id = (int) $job_id;
		$table  = ZANA_DB::jobs_table();
		$row    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $job_id ), ARRAY_A );
		if ( ! $row || 'queued' !== $row['status'] ) {
			return; // Already running/done/gone — never run a turn twice.
		}
		$started = $wpdb->update(
			$table,
			array( 'status' => 'running', 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $job_id, 'status' => 'queued' ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( ! $started ) {
			return; // another request took it, or its person stopped it, in between
		}
		self::$running = array( 'id' => $job_id, 'uid' => (int) $row['user_id'] );
		self::$left    = '';

		// The turn runs as its owner (the job's signature binds the job to that person): the Ai router and the
		// registry read the signed-in person, so an app's lookup in this turn is asked as them and nobody else.
		if ( function_exists( 'wp_set_current_user' ) && (int) get_current_user_id() !== (int) $row['user_id'] ) {
			wp_set_current_user( (int) $row['user_id'] );
		}
		try {
			if ( class_exists( 'ZANA_Live_Answer' ) ) {
				ZANA_Live_Answer::begin( $job_id, (int) $row['user_id'] );
			}
			$result = ZANA_Chat::send(
				(int) $row['user_id'],
				(int) $row['session_id'],
				(string) $row['message']
			);
		} catch ( \Throwable $e ) {
			error_log( '[ZANA_Background] turn ' . $job_id . ' failed: ' . ZANA_Log_Words::why( $e ) );
			$wpdb->update(
				$table,
				array(
					'status'     => 'error',
					'error_msg'  => __( 'The assistant hit an unexpected error.', 'zorderz' ),
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'id' => $job_id, 'status' => 'running' ),
				array( '%s', '%s', '%s' ),
				array( '%d', '%s' )
			);
			return;
		} finally {
			self::$running = null;
			if ( class_exists( 'ZANA_Live_Answer' ) ) {
				ZANA_Live_Answer::end();
			}
		}

		// send() never throws for a model/config failure — it returns ok=false with an
		// honest 'answer'. Store the whole result either way so the client can render
		// that honest message; the status just distinguishes done from error.
		$ok = ! empty( $result['ok'] );
		$wpdb->update(
			$table,
			array(
				'status'      => $ok ? 'done' : 'error',
				'result_json' => wp_json_encode( $result ),
				'error_msg'   => $ok ? '' : (string) ( $result['error'] ?? __( 'The assistant could not answer.', 'zorderz' ) ),
				'updated_at'  => current_time( 'mysql' ),
			),
			array( 'id' => $job_id, 'status' => 'running' ),
			array( '%s', '%s', '%s', '%s' ),
			array( '%d', '%s' )
		);
		if ( ! empty( $result['stopped'] ) ) {
			return; // the row stays "stopped"; nobody is told that an answer is ready
		}
		// The person may have asked to be told when it is ready (they left the page while it ran).
		if ( $ok && class_exists( 'ZANA_REST_More' ) ) {
			ZANA_REST_More::turn_done( $job_id, (int) $row['user_id'], (int) ( $result['session_id'] ?? $row['session_id'] ) );
		}
	}

	/* ─────────────────────────── stopping a turn ─────────────────────────── */

	/** The words a stopped turn leaves in the chat, under what the person had seen of it. */
	public static function stopped_words( string $seen = '' ): string {
		$seen = trim( $seen );
		return '' === $seen ? '_' . __( 'Stopped.', 'zorderz' ) . '_' : $seen . "\n\n_" . __( 'Stopped here. What is above was not finished or checked.', 'zorderz' ) . '_';
	}

	/**
	 * Stop a turn of this person's: { stopped, session_id, answer? } with the words the chat shows; stopped is false when it
	 * had already ended (its answer is in the chat). A turn that had not begun is ended here, with its question kept.
	 */
	public static function stop( int $user_id, int $job_id ): ?array {
		global $wpdb;
		$t   = ZANA_DB::jobs_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND user_id = %d", $job_id, $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- the app's own table; both values are bound.
		if ( ! $row ) {
			return null;
		}
		$seen = class_exists( 'ZANA_Live_Answer' ) ? ZANA_Live_Answer::partial( $row, $user_id ) : '';
		$sid  = (int) $row['session_id'];
		foreach ( array( 'queued', 'running' ) as $was ) {
			$left = self::stopped_words( $seen );
			$n    = $wpdb->update(
				$t,
				array( 'status' => 'stopped', 'result_json' => wp_json_encode( array( 'ok' => true, 'stopped' => true, 'session_id' => $sid, 'answer' => $left ) ), 'updated_at' => current_time( 'mysql' ) ),
				array( 'id' => $job_id, 'user_id' => $user_id, 'status' => $was ),
				array( '%s', '%s', '%s' ),
				array( '%d', '%d', '%s' )
			);
			if ( $n && 'queued' === $was ) {
				$sid = (int) ZANA_Chat::keep( $user_id, $sid, 'user', (string) $row['message'] )['session_id'];
				ZANA_Chat::keep( $user_id, $sid, 'assistant', $left );
			}
			if ( $n ) {
				return array( 'stopped' => true, 'session_id' => $sid, 'answer' => $left );
			}
		}
		return array( 'stopped' => false, 'session_id' => $sid );
	}

	/** Did the person stop the turn this request runs (or delete its chat)? Read fresh; no in a request that runs none. */
	public static function stopped(): bool {
		global $wpdb;
		if ( null === self::$running ) {
			return false;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT status, result_json FROM ' . ZANA_DB::jobs_table() . ' WHERE id = %d', self::$running['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound.
		if ( ! is_array( $row ) ) {
			return '' === (string) $wpdb->last_error;   // the row went with its chat; a failed read stops nothing
		}
		if ( 'stopped' !== (string) $row['status'] ) {
			return false;
		}
		$r          = json_decode( (string) $row['result_json'], true );
		self::$left = is_array( $r ) && is_string( $r['answer'] ?? null ) ? $r['answer'] : '';
		return true;
	}

	/** What the chat keeps of the stopped turn. */
	public static function left(): string {
		return '' !== self::$left ? self::$left : self::stopped_words();
	}

	/** The first question of a chat is queued before the chat has a number: its row is told once it has one. */
	public static function in_chat( int $session_id ): void {
		global $wpdb;
		if ( null !== self::$running && $session_id > 0 ) {
			$wpdb->update( ZANA_DB::jobs_table(), array( 'session_id' => $session_id ), array( 'id' => self::$running['id'], 'session_id' => 0 ), array( '%d' ), array( '%d', '%d' ) );
		}
	}

	/**
	 * Read a turn's status/result — scoped to the caller's own jobs.
	 *
	 * @return array {ok, status, result?, error?, partial? (what the answer says so far, while it is being written)}
	 */
	public static function status( int $user_id, int $job_id ): array {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . ZANA_DB::jobs_table() . ' WHERE id = %d AND user_id = %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is this app's own; both values are prepared
				$job_id,
				$user_id
			),
			ARRAY_A
		);
		if ( ! $row ) {
			return array( 'ok' => false, 'status' => 'not_found', 'error' => __( 'Turn not found.', 'zorderz' ) );
		}
		$result = ( null !== $row['result_json'] && '' !== (string) $row['result_json'] )
			? json_decode( (string) $row['result_json'], true )
			: null;
		if ( class_exists( 'ZANA_Customer_View' ) && ! ZANA_Customer_View::may_open( $user_id, (int) ( is_array( $result ) ? ( $result['session_id'] ?? 0 ) : $row['session_id'] ) ) && ( is_array( $result ) || (int) $row['session_id'] > 0 ) ) {
			return array( 'ok' => false, 'status' => 'not_found', 'error' => __( 'Turn not found.', 'zorderz' ) );   // an answer from before a customer looked on
		}
		// while a customer looks on, answers arrive whole: a line that is there comes from a turn that began before
		$partial = class_exists( 'ZANA_Live_Answer' ) && ! ( class_exists( 'ZANA_Customer_View' ) && ZANA_Customer_View::on( $user_id ) ) ? ZANA_Live_Answer::partial( $row, $user_id ) : '';
		return array(
			'ok'     => true,
			'status' => (string) $row['status'], // queued | running | done | error | stopped
			'result' => is_array( $result ) ? $result : null,
			'error'  => (string) $row['error_msg'],
		) + ( '' !== $partial ? array( 'partial' => $partial ) : array() );
	}

	/**
	 * The turn behind a question that has no answer under it yet: still being answered, or ended without one. The page
	 * shows its answer when the chat is opened again (after a reload, or from another device). 0: none.
	 */
	public static function open_turn( int $user_id, int $session_id, string $question ): int {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT * FROM ' . ZANA_DB::jobs_table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 10', $user_id ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name is this app's own; the value is prepared
			ARRAY_A
		);
		$alive = gmdate( 'Y-m-d H:i:s', (int) strtotime( current_time( 'mysql' ) . ' UTC' ) - 2 * ZANA_Chat::BUDGET_S );
		foreach ( (array) $rows as $row ) {
			// the first question of a chat is queued before the chat has a number
			if ( ! in_array( (int) $row['session_id'], array( 0, $session_id ), true ) || ZANA_Chat::as_kept( (string) $row['message'] ) !== $question ) {
				continue;
			}
			$ended = json_decode( (string) ( $row['result_json'] ?? '' ), true );
			if ( is_array( $ended ) && (int) ( $ended['session_id'] ?? 0 ) !== $session_id ) {
				continue;   // the same words, asked in another chat
			}
			$running = in_array( $row['status'], array( 'queued', 'running' ), true ) && (string) $row['updated_at'] >= $alive;   // one that died is not waited for
			return $running || 'error' === $row['status'] ? (int) $row['id'] : 0;
		}
		return 0;
	}

	/** Drop jobs older than a day so the queue never grows without bound. */
	public static function cleanup_stale(): void {
		global $wpdb;
		if ( class_exists( 'ZANA_Attach' ) ) {
			ZANA_Attach::clear();
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . ZANA_DB::jobs_table() . ' WHERE created_at < %s', wp_date( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- jobs_table() is $wpdb->prefix plus a fixed name; created_at is the site's time
	}

	/** Runner authorisation: unforgeable without the site secret; bound to the owner. */
	private static function sig( int $job_id, int $user_id ): string {
		return wp_hash( 'zana_turn_' . $job_id . '|' . $user_id );
	}
}
