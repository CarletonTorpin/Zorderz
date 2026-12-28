<?php
/**
 * ZL_Nutshell_Writeback: what a salesperson does with a lead, written onto the lead in the CRM.
 *
 * A contact ("Contacted by phone on ...", with the person's note) or a plain line about a group is posted on the lead, and
 * a contact opens the lead again when it was cancelled. A lead someone marked won or lost is never touched, and a lead is
 * never moved to another stage.
 *
 * The person's own save always succeeds: what cannot be posted now (the CRM is down, the lead is not in it yet, no login is
 * set) waits in a queue, and the five-minute cron posts it later, ever less often. A job has a fingerprint, so the same thing
 * is never posted twice.
 *
 * No permission is checked and no request is read here: the caller has done both and hands over clean values. Any client
 * with new_note(), get_lead() and edit_lead() will do.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Nutshell_Writeback {

	/** Cron hook that drains the retry queue. */
	const CRON_HOOK = 'zl_nutshell_writeback_drain';

	/** Queue table (without prefix). */
	const QUEUE_TABLE = 'zl_ns_writeback_queue';

	/** Max delivery attempts before a job is parked as 'failed'. */
	const MAX_ATTEMPTS = 6;

	/** What the platform's breaker and request budget call this CRM. */
	const SERVICE = 'nutshell';

	/** Background work against the CRM: its wall-clock budget, and how old a dead worker's lock is before it is taken over. */
	const BUDGET_SECONDS = 20;
	const LOCK_STALE     = 300;

	/** Jobs one run of the drain takes at most. The clock is the real bound: what is left stays pending for the next run. */
	const DRAIN_BATCH = 12;

	/** The queue table's version, kept in the option 'zl_ns_writeback_schema'. */
	const SCHEMA = 1;

	/**
	 * The cron drain and its interval. Called once, as this file loads.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, array( __CLASS__, 'drain_queue' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'register_interval' ) );
		// Scheduled once WordPress has loaded: before that no translation may be asked for, and the interval's filter does.
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/** The drain's five-minute event, scheduled when it is missing. */
	public static function ensure_scheduled(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + 300, 'zl_five_minutes', self::CRON_HOOK );
		}
	}

	/**
	 * Add the 5-minute interval used by the drain cron (if not already present).
	 *
	 * @param array $schedules
	 * @return array
	 */
	public static function register_interval( $schedules ) {
		if ( ! isset( $schedules['zl_five_minutes'] ) ) {
			$schedules['zl_five_minutes'] = array(
				'interval' => 300,
				'display'  => 'Every five minutes (Leads, notes to the CRM)',
			);
		}
		return $schedules;
	}

	/* ───────────────────────────────────────────────────────────────────────
	 * WHAT CALLERS USE
	 * ─────────────────────────────────────────────────────────────────────── */

	/**
	 * Record a "contacted" action against a lead, propagating to Nutshell.
	 *
	 * Tries the live post first; on ANY failure, enqueues for retry and returns
	 * a structured result. NEVER throws — the caller's local save proceeds
	 * regardless.
	 *
	 * @param array $args {
	 *     @type int    $local_lead_id    Required. Row id in {prefix}zl_leads.
	 *     @type int    $nutshell_lead_id Nutshell lead id (0/empty ⇒ can't post
	 *                                    yet; job is parked for retry once the
	 *                                    lead has been pushed to Nutshell).
	 *     @type string $channel          'phone' | 'email' (how contact happened).
	 *     @type string $note             Optional freeform note (rep's words).
	 *     @type string $rep_name         Display name of the acting rep.
	 *     @type string $occurred_at      MySQL-UTC time of the action.
	 *                                    Defaults to now (UTC).
	 *     @type bool   $queue_only       Queue it for the cron's drain; never post it inside this request.
	 * }
	 * @param object|null $client Nutshell client (must expose new_note + edit_lead
	 *                            + get_lead). null: the site's own.
	 * @return array { posted:bool, queued:bool, reason:string }
	 */
	public static function record_contact( array $args, $client = null ): array {
		$local_lead_id    = (int) ( $args['local_lead_id'] ?? 0 );
		$nutshell_lead_id = (int) ( $args['nutshell_lead_id'] ?? 0 );
		$channel          = 'email' === ( $args['channel'] ?? '' ) ? 'email' : 'phone';
		$note             = (string) ( $args['note'] ?? '' );
		$rep_name         = (string) ( $args['rep_name'] ?? '' );
		$occurred_at      = (string) ( $args['occurred_at'] ?? gmdate( 'Y-m-d H:i:s' ) );

		if ( $local_lead_id <= 0 ) {
			return array( 'posted' => false, 'queued' => false, 'reason' => 'missing_local_lead_id' );
		}

		$job = array(
			'local_lead_id'    => $local_lead_id,
			'nutshell_lead_id' => $nutshell_lead_id,
			'channel'          => $channel,
			'note'             => $note,
			'rep_name'         => $rep_name,
			'occurred_at'      => $occurred_at,
		);

		// A call or an email logged from a lead's card is queued and posted by the drain, so the person's Save never waits
		// on the CRM.
		if ( ! empty( $args['queue_only'] ) ) {
			self::enqueue( $job, 'queued' );
			return array( 'posted' => false, 'queued' => true, 'reason' => 'queued' );
		}

		// A lead that is not in the CRM yet has nothing to post on: the job waits until it is.
		if ( $nutshell_lead_id <= 0 ) {
			self::enqueue( $job, 'no_nutshell_lead_id_yet' );
			return array( 'posted' => false, 'queued' => true, 'reason' => 'no_nutshell_lead_id_yet' );
		}

		try {
			$client = $client ?: self::default_client();
			if ( ! $client ) {
				self::enqueue( $job, 'nutshell_not_configured' );
				return array( 'posted' => false, 'queued' => true, 'reason' => 'nutshell_not_configured' );
			}

			self::post_now( $client, $job );
			return array( 'posted' => true, 'queued' => false, 'reason' => 'ok' );

		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: live post failed (lead #' . $local_lead_id . '), it waits in the queue: ' . $e->getMessage() );
			self::enqueue( $job, 'live_post_failed: ' . $e->getMessage() );
			return array( 'posted' => false, 'queued' => true, 'reason' => 'live_post_failed' );
		}
	}

	/**
	 * Post one plain line on a lead ("Dec 5, 2026 9:14 am: Reassigned from Alex to Jordan by Sam"). ZL_Lead_Groups posts one
	 * per event of a lead that is in the CRM.
	 *
	 * The same promise as record_contact(): the live post first; on any failure (or no CRM lead yet, or no CRM connected) the
	 * job is queued and the cron retries it with backoff; it never throws. A job that carries an event_id is handed over once:
	 * that event is never queued or posted a second time.
	 *
	 * @param int         $local_lead_id    Row id in {prefix}zl_leads.
	 * @param int         $nutshell_lead_id The CRM's lead id (0: parked until the lead has one).
	 * @param string      $text             The line.
	 * @param array       $opts             { event_id?:int, nudge?:bool (mark the lead Open, as a contact does) }
	 * @param object|null $client
	 * @return array { posted:bool, queued:bool, reason:string }
	 */
	public static function record_note( int $local_lead_id, int $nutshell_lead_id, string $text, array $opts = array(), $client = null ): array {
		$text = trim( $text );
		if ( $local_lead_id <= 0 || '' === $text ) {
			return array( 'posted' => false, 'queued' => false, 'reason' => 'missing_lead_or_text' );
		}
		$job = array(
			'type'             => 'note',
			'local_lead_id'    => $local_lead_id,
			'nutshell_lead_id' => $nutshell_lead_id,
			'text'             => mb_substr( $text, 0, 20000 ),   // a lead's whole brief fits
			'event_id'         => (int) ( $opts['event_id'] ?? 0 ),
			'nudge'            => ! empty( $opts['nudge'] ),
			'occurred_at'      => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( self::event_job_exists( $job['event_id'] ) ) {
			return array( 'posted' => false, 'queued' => true, 'reason' => 'already_handed_over' );
		}
		if ( $nutshell_lead_id <= 0 ) {
			self::enqueue( $job, 'no_nutshell_lead_id_yet' );
			return array( 'posted' => false, 'queued' => true, 'reason' => 'no_nutshell_lead_id_yet' );
		}
		try {
			$client = $client ?: self::default_client();
			if ( ! $client ) {
				self::enqueue( $job, 'nutshell_not_configured' );
				return array( 'posted' => false, 'queued' => true, 'reason' => 'nutshell_not_configured' );
			}
			self::post_now( $client, $job );
			self::remember_done( $job );
			return array( 'posted' => true, 'queued' => false, 'reason' => 'ok' );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: live note failed (lead #' . $local_lead_id . '), queuing: ' . $e->getMessage() );
			self::enqueue( $job, 'live_post_failed: ' . $e->getMessage() );
			return array( 'posted' => false, 'queued' => true, 'reason' => 'live_post_failed' );
		}
	}

	/** An event's note that was posted live is kept as a done job, so handing the event over again posts nothing. */
	private static function remember_done( array $job ): void {
		global $wpdb;
		if ( empty( $job['event_id'] ) ) {
			return;
		}
		self::ensure_table();
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert(
			$wpdb->prefix . self::QUEUE_TABLE,
			array(
				'local_lead_id'    => (int) $job['local_lead_id'],
				'nutshell_lead_id' => (int) $job['nutshell_lead_id'],
				'fingerprint'      => self::fingerprint( $job ),
				'payload_json'     => wp_json_encode( $job ),
				'status'           => 'done',
				'attempts'         => 1,
				'last_error'       => '',
				'next_attempt_at'  => $now,
				'created_at'       => $now,
				'updated_at'       => $now,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/** Has this event's note been handed over (a pending job, or one already posted)? */
	public static function event_job_exists( int $event_id ): bool {
		global $wpdb;
		if ( $event_id <= 0 ) {
			return false;
		}
		self::ensure_table();
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_ns_writeback_queue WHERE fingerprint = %s AND status IN ('pending', 'done')",
			self::fingerprint( array( 'type' => 'note', 'event_id' => $event_id ) )
		) ) > 0;
	}

	/**
	 * Cancel the contact jobs that were parked for a lead before it was in the CRM. ZL_Lead_Groups calls it once the lead's
	 * brief is there with those contacts in its history, so they are not posted a second time. Note jobs are left alone.
	 *
	 * @return int jobs cancelled
	 */
	public static function cancel_contact_jobs( int $local_lead_id ): int {
		global $wpdb;
		if ( $local_lead_id <= 0 ) {
			return 0;
		}
		self::ensure_table();
		return (int) $wpdb->query( $wpdb->prepare(
			"UPDATE {$wpdb->prefix}zl_ns_writeback_queue SET status = 'cancelled', last_error = %s, updated_at = %s
			 WHERE local_lead_id = %d AND status = 'pending' AND payload_json NOT LIKE %s",
			'in the history of the lead\'s brief', gmdate( 'Y-m-d H:i:s' ), $local_lead_id, '%' . $wpdb->esc_like( '"type":"note"' ) . '%'
		) );
	}

	/**
	 * Delete done and cancelled jobs older than $days (at most 500 a run): the queue keeps what is still owed, and a week of
	 * what was done.
	 *
	 * @return int jobs deleted
	 */
	public static function prune_done( int $days = 7 ): int {
		global $wpdb;
		self::ensure_table();
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}zl_ns_writeback_queue WHERE status IN ('done', 'cancelled') AND updated_at < %s ORDER BY id ASC LIMIT 500",
			gmdate( 'Y-m-d H:i:s', time() - max( 1, $days ) * DAY_IN_SECONDS )
		) ) );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}zl_ns_writeback_queue WHERE id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', ...$ids
		) );
	}

	/* ───────────────────────────────────────────────────────────────────────
	 * BACKGROUND WORK — one worker at a time, inside a budget, and never against a CRM that keeps failing.
	 * ─────────────────────────────────────────────────────────────────────── */

	/**
	 * Run $fn as the only worker of $name, inside a wall-clock budget. While the budget is open every request made is held to
	 * the platform's short timeouts, so a CRM that hangs cannot hold a PHP worker.
	 *
	 * @param string   $name    the lock (one worker per name, across the site)
	 * @param callable $fn
	 * @param float    $seconds the budget
	 * @return mixed $fn's answer; null when another worker holds the lock, or $fn threw (it is logged)
	 */
	public static function guarded( string $name, callable $fn, float $seconds = self::BUDGET_SECONDS ) {
		$run = function () use ( $name, $fn ) {
			try {
				return $fn();
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: background work "' . $name . '" stopped: ' . $e->getMessage() );
				return null;
			}
		};
		if ( ! class_exists( 'Zdz_Request_Guard' ) ) {
			return $run();
		}
		return Zdz_Request_Guard::guarded( 'zl_' . $name, function () use ( $name, $run, $seconds ) {
			Zdz_Request_Guard::open( array( 'budget_seconds' => $seconds, 'label' => 'leads:' . $name, 'service' => self::SERVICE ) );
			try {
				return $run();
			} finally {
				Zdz_Request_Guard::close();
			}
		}, array( 'stale_seconds' => self::LOCK_STALE ) );
	}

	/** Has the CRM failed so often in a row that background work leaves it alone for now? */
	public static function is_paused(): bool {
		return class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( self::SERVICE );
	}

	/** Is there room in the open budget for one more request (or for $seconds of work)? True when no budget is open. */
	public static function can_afford( ?float $seconds = null ): bool {
		return ! class_exists( 'Zdz_Request_Guard' ) || Zdz_Request_Guard::can_afford( $seconds );
	}

	/** The CRM answered: its failure count starts again. */
	public static function count_success(): void {
		if ( class_exists( 'Zdz_Service_Breaker' ) ) {
			Zdz_Service_Breaker::record_success( self::SERVICE );
		}
	}

	/**
	 * A background request to the CRM failed. A refused login is a setting to fix, not a sick service, so it never pauses the
	 * service; it only ends this run.
	 *
	 * @return bool true when this run should stop
	 */
	public static function count_failure( string $why = '' ): bool {
		if ( ! class_exists( 'Zdz_Service_Breaker' ) ) {
			return false;
		}
		if ( false !== stripos( $why, 'authentication failed' ) ) {
			return Zdz_Service_Breaker::record_auth_failure( self::SERVICE );
		}
		Zdz_Service_Breaker::record_failure( self::SERVICE );
		return Zdz_Service_Breaker::is_open( self::SERVICE );
	}

	/* ───────────────────────────────────────────────────────────────────────
	 * WHAT IS SENT, now or by the drain
	 * ─────────────────────────────────────────────────────────────────────── */

	/**
	 * One job: the note on the lead, then, for a contact, the lead opened again. Throws when it fails, so the caller can
	 * queue it.
	 *
	 * @param object $client
	 * @param array  $job
	 * @return void
	 * @throws Exception
	 */
	private static function post_now( $client, array $job ): void {
		$nutshell_lead_id = (int) $job['nutshell_lead_id'];
		if ( $nutshell_lead_id <= 0 ) {
			throw new Exception( 'post_now called without a nutshell_lead_id' );
		}

		// A 'note' job posts its own line as it is; a contact is put into words.
		$is_note = 'note' === ( $job['type'] ?? '' );
		$body    = $is_note ? (string) ( $job['text'] ?? '' ) : self::compose_note_body( $job );
		if ( ! method_exists( $client, 'new_note' ) ) {
			throw new Exception( 'Nutshell client has no new_note()' );
		}
		$client->new_note(
			array( 'entityType' => 'Leads', 'id' => $nutshell_lead_id ),
			$body
		);

		if ( ! $is_note || ! empty( $job['nudge'] ) ) {
			self::mark_lead_open( $client, $nutshell_lead_id );
		}
	}

	/**
	 * Open a cancelled lead again. Nutshell's statuses: 0 open, 1 won, 2 lost, 3 cancelled. Won and lost are somebody's
	 * decision and stay.
	 *
	 * @param object $client
	 * @param int    $nutshell_lead_id
	 * @return void
	 */
	private static function mark_lead_open( $client, int $nutshell_lead_id ): void {
		if ( ! method_exists( $client, 'get_lead' ) || ! method_exists( $client, 'edit_lead' ) ) {
			return; // the note, which matters, is posted
		}

		try {
			$lead = $client->get_lead( $nutshell_lead_id );
		} catch ( \Throwable $e ) {
			return;
		}
		if ( ! is_array( $lead ) || ! isset( $lead['rev'] ) ) {
			return;
		}

		$status_id = null;
		if ( isset( $lead['status'] ) ) {
			if ( is_array( $lead['status'] ) && isset( $lead['status']['id'] ) ) {
				$status_id = (int) $lead['status']['id'];
			} elseif ( is_numeric( $lead['status'] ) ) {
				$status_id = (int) $lead['status'];
			}
		}

		if ( 0 === $status_id || 1 === $status_id || 2 === $status_id ) {
			return;
		}

		try {
			$client->edit_lead(
				$nutshell_lead_id,
				$lead['rev'],
				array( 'status' => 0 )
			);
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: CRM lead #' . $nutshell_lead_id . ' was not opened again: ' . $e->getMessage() );
		}
	}

	/**
	 * What a contact reads like on the lead:
	 *
	 *   Contacted by phone on May 31, 2026 at 1:17 pm by Alex
	 *
	 *   Left a voicemail; will try again Thursday.
	 *
	 * @param array $job
	 * @return string
	 */
	private static function compose_note_body( array $job ): string {
		$channel = ( 'email' === $job['channel'] ) ? 'email' : 'phone';
		$verb    = ( 'email' === $channel ) ? 'Contacted via email' : 'Contacted by phone';

		// kept in UTC, read in the site's own time
		$when = self::format_local( $job['occurred_at'] );

		$line = $verb . ' on ' . $when;
		$rep  = trim( (string) $job['rep_name'] );
		if ( '' !== $rep ) {
			$line .= ' by ' . $rep;
		}

		$note = trim( (string) $job['note'] );
		if ( '' !== $note ) {
			return $line . "\n\n" . $note;
		}
		return $line;
	}

	/**
	 * Format a UTC MySQL datetime in the site timezone as "M j, Y \a\t g:i A T".
	 *
	 * @param string $mysql_utc
	 * @return string
	 */
	private static function format_local( string $mysql_utc ): string {
		$ts = strtotime( $mysql_utc . ' UTC' );
		if ( ! $ts ) {
			$ts = time();
		}
		// wp_date() renders in the site's configured timezone (incl. abbrev T).
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y \a\t g:i A T' ) : 'M j, Y \a\t g:i A T' ), $ts );
		}
		return gmdate( ( class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::date_text( 'M j, Y \a\t g:i A' ) : 'M j, Y \a\t g:i A' ), $ts ) . ' UTC';
	}

	/* ───────────────────────────────────────────────────────────────────────
	 * THE QUEUE
	 * ─────────────────────────────────────────────────────────────────────── */

	/**
	 * Enqueue a job for later delivery. Idempotent on (local_lead_id, fingerprint):
	 * a duplicate pending job for the same action is not inserted twice.
	 *
	 * @param array  $job
	 * @param string $reason  Why it was queued (diagnostics).
	 * @return void
	 */
	private static function enqueue( array $job, string $reason ): void {
		global $wpdb;
		self::ensure_table();
		$table = $wpdb->prefix . self::QUEUE_TABLE;

		$fingerprint = self::fingerprint( $job );

		// Skip if an identical pending job already exists; an event's note, also once it is done.
		$exists = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_ns_writeback_queue WHERE fingerprint = %s AND ( status = 'pending' OR ( status = 'done' AND %d = 1 ) )",
			$fingerprint, empty( $job['event_id'] ) ? 0 : 1
		) );
		if ( $exists > 0 ) {
			return;
		}

		$wpdb->insert(
			$table,
			array(
				'local_lead_id'    => (int) $job['local_lead_id'],
				'nutshell_lead_id' => (int) $job['nutshell_lead_id'],
				'fingerprint'      => $fingerprint,
				'payload_json'     => wp_json_encode( $job ),
				'status'           => 'pending',
				'attempts'         => 0,
				'last_error'       => $reason,
				'next_attempt_at'  => gmdate( 'Y-m-d H:i:s' ),
				'created_at'       => gmdate( 'Y-m-d H:i:s' ),
				'updated_at'       => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Cron callback: deliver due jobs. Re-resolves the Nutshell lead id from the
	 * local row each time (so a job parked before "Send to Nutshell" completes
	 * once the lead finally has an id), posts, and on success marks 'done'.
	 * On failure, backs off exponentially and parks as 'failed' past MAX_ATTEMPTS.
	 *
	 * One worker at a time, inside a wall-clock budget: the five-minute cron never overlaps itself when the CRM is slow.
	 *
	 * @return void
	 */
	public static function drain_queue(): void {
		self::guarded( 'writeback', array( __CLASS__, 'drain_queue_locked' ) );
	}

	/**
	 * The drain itself; called with the lock held. A row that does not fit in the budget is left as it is (still pending, no
	 * attempt spent), so the next run takes it.
	 *
	 * @return void
	 */
	public static function drain_queue_locked(): void {
		global $wpdb;
		if ( self::is_paused() ) {
			return;
		}
		self::ensure_table();
		$table = $wpdb->prefix . self::QUEUE_TABLE;
		$leads = $wpdb->prefix . 'zl_leads';

		$now = gmdate( 'Y-m-d H:i:s' );
		$due = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}zl_ns_writeback_queue
			 WHERE status = 'pending' AND next_attempt_at <= %s
			 ORDER BY id ASC
			 LIMIT %d",
			$now, self::DRAIN_BATCH
		), ARRAY_A );

		if ( empty( $due ) ) {
			return;
		}

		$client = self::default_client();

		foreach ( $due as $row ) {
			if ( ! self::can_afford() ) {
				break;
			}
			$id  = (int) $row['id'];
			$job = json_decode( (string) $row['payload_json'], true );
			if ( ! is_array( $job ) ) {
				self::park_failed( $id, 'corrupt_payload' );
				continue;
			}

			// The lead may have reached the CRM since this job was queued.
			$ns_id = (int) $row['nutshell_lead_id'];
			if ( $ns_id <= 0 ) {
				$ns_id = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT nutshell_lead_id FROM {$leads} WHERE id = %d",
					(int) $job['local_lead_id']
				) );
				$job['nutshell_lead_id'] = $ns_id;
			}

			if ( $ns_id <= 0 ) {
				// Still not there. It counts as an attempt, so the job of a lead that is never sent ends some day.
				self::reschedule( $id, (int) $row['attempts'] + 1, 'still_no_nutshell_lead_id' );
				continue;
			}

			if ( ! $client ) {
				self::reschedule( $id, (int) $row['attempts'] + 1, 'nutshell_not_configured' );
				continue;
			}

			try {
				self::post_now( $client, $job );
				$wpdb->update(
					$table,
					array( 'status' => 'done', 'updated_at' => gmdate( 'Y-m-d H:i:s' ), 'last_error' => '' ),
					array( 'id' => $id ),
					array( '%s', '%s', '%s' ),
					array( '%d' )
				);
				self::count_success();
			} catch ( \Throwable $e ) {
				self::reschedule( $id, (int) $row['attempts'] + 1, $e->getMessage() );
				if ( self::count_failure( $e->getMessage() ) ) {
					break;
				}
			}
		}
	}

	/**
	 * Reschedule a job with exponential backoff, or park it 'failed' once it has
	 * exhausted MAX_ATTEMPTS. Backoff: 5m, 15m, 45m, ~2h, ~6h, …
	 *
	 * @param int    $id
	 * @param int    $attempts
	 * @param string $error
	 * @return void
	 */
	private static function reschedule( int $id, int $attempts, string $error ): void {
		global $wpdb;
		$table = $wpdb->prefix . self::QUEUE_TABLE;

		if ( $attempts >= self::MAX_ATTEMPTS ) {
			self::park_failed( $id, $error );
			return;
		}

		$delay_min = 5 * (int) pow( 3, max( 0, $attempts - 1 ) ); // 5,15,45,135,405
		$next      = gmdate( 'Y-m-d H:i:s', time() + ( $delay_min * 60 ) );

		$wpdb->update(
			$table,
			array(
				'attempts'        => $attempts,
				'last_error'      => substr( $error, 0, 500 ),
				'next_attempt_at' => $next,
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%d', '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	private static function park_failed( int $id, string $error ): void {
		global $wpdb;
		$table = $wpdb->prefix . self::QUEUE_TABLE;
		$wpdb->update(
			$table,
			array(
				'status'     => 'failed',
				'last_error' => substr( $error, 0, 500 ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		error_log( "Zorderz Leads: job #{$id} given up after the last try: {$error}" );
	}

	/**
	 * Stable fingerprint for a contact action, so retries can't double-post and
	 * duplicate pending jobs collapse. Bucketed to the minute to tolerate the
	 * tiny clock differences between the live attempt and the queue insert.
	 *
	 * @param array $job
	 * @return string
	 */
	private static function fingerprint( array $job ): string {
		if ( 'note' === ( $job['type'] ?? '' ) ) {
			// A note for an event is that event; any other note is its text in its minute.
			$raw = ! empty( $job['event_id'] )
				? 'event|' . (int) $job['event_id']
				: 'note|' . (int) $job['local_lead_id'] . '|' . substr( (string) $job['occurred_at'], 0, 16 ) . '|' . md5( (string) ( $job['text'] ?? '' ) );
			return substr( hash( 'sha256', $raw ), 0, 40 );
		}
		$minute = substr( (string) $job['occurred_at'], 0, 16 ); // YYYY-MM-DD HH:MM
		$raw    = implode( '|', array(
			(int) $job['local_lead_id'],
			$job['channel'],
			$minute,
			md5( (string) $job['note'] ),
		) );
		return substr( hash( 'sha256', $raw ), 0, 40 );
	}

	/**
	 * Make the queue's table the first time it is needed.
	 *
	 * @return void
	 */
	private static function ensure_table(): void {
		static $verified = false;
		if ( $verified ) {
			return;
		}
		if ( (int) get_option( 'zl_ns_writeback_schema', 0 ) >= self::SCHEMA ) {
			$verified = true;
			return;
		}

		global $wpdb;
		$table   = $wpdb->prefix . self::QUEUE_TABLE;
		$charset = $wpdb->get_charset_collate();

		$wpdb->query(
			"CREATE TABLE IF NOT EXISTS `{$table}` (
				`id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				`local_lead_id` bigint(20) unsigned NOT NULL,
				`nutshell_lead_id` bigint(20) unsigned NOT NULL DEFAULT 0,
				`fingerprint` varchar(40) NOT NULL DEFAULT '',
				`payload_json` longtext,
				`status` varchar(16) NOT NULL DEFAULT 'pending',
				`attempts` int(10) unsigned NOT NULL DEFAULT 0,
				`last_error` text,
				`next_attempt_at` datetime NULL,
				`created_at` datetime NOT NULL,
				`updated_at` datetime NOT NULL,
				PRIMARY KEY (`id`),
				KEY `idx_status_next` (`status`, `next_attempt_at`),
				KEY `idx_local_lead` (`local_lead_id`),
				KEY `idx_fingerprint` (`fingerprint`)
			) {$charset};"
		);

		if ( ! $wpdb->last_error ) {
			update_option( 'zl_ns_writeback_schema', self::SCHEMA, true );
			$verified = true;
		}
	}

	/* ───────────────────────────────────────────────────────────────────────
	 * THE CLIENT
	 * ─────────────────────────────────────────────────────────────────────── */

	/**
	 * The CRM's client with the site's own login, or null without one: then a job waits in the queue.
	 *
	 * @return ZL_Nutshell|null
	 */
	private static function default_client(): ?ZL_Nutshell {
		if ( ! class_exists( 'ZL_Nutshell' ) || ! class_exists( 'ZL_Admin' ) ) {
			return null;
		}
		$email   = ZL_Admin::get_shared_option( 'zl_ns_email' );
		$api_key = ZL_Admin::decrypt_shared( 'zl_ns_api_key' );
		if ( empty( $email ) || empty( $api_key ) ) {
			return null;
		}
		return new ZL_Nutshell( $email, $api_key );
	}
}

ZL_Nutshell_Writeback::init();
