<?php
/**
 * Zorderz Surveys — AJAX endpoints backing the dashboard widget.
 *
 * Every write endpoint re-checks the nonce + capability server-side. Read endpoints
 * scope rows to what the caller may see. The batch is ZSV_Batch's and the rest of the
 * workflow the survey manager's; this class is the transport.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Dashboard {

	public static function init(): void {
		add_action( 'wp_ajax_zsv_stats', array( __CLASS__, 'ajax_stats' ) );
		add_action( 'wp_ajax_zsv_recent', array( __CLASS__, 'ajax_recent' ) );
		add_action( 'wp_ajax_zsv_run_batch', array( __CLASS__, 'ajax_run_batch' ) );
		add_action( 'wp_ajax_zsv_sync', array( __CLASS__, 'ajax_sync' ) );
		add_action( 'wp_ajax_zsv_send_invites', array( __CLASS__, 'ajax_send_invites' ) );
		add_action( 'wp_ajax_zsv_send_invite', array( __CLASS__, 'ajax_send_invite' ) );
		add_action( 'wp_ajax_zsv_send_log', array( __CLASS__, 'ajax_send_log' ) );
		add_action( 'wp_ajax_zsv_exclude', array( __CLASS__, 'ajax_exclude' ) );
		add_action( 'wp_ajax_zsv_batches', array( __CLASS__, 'ajax_batches' ) );
		add_action( 'wp_ajax_zsv_card', array( __CLASS__, 'ajax_card' ) );
		add_action( 'wp_ajax_zsv_mark_reviewed', array( __CLASS__, 'ajax_mark_reviewed' ) );
		ZSV_Tasks::init();
		ZSV_Picks::init();
	}

	/**
	 * May this person see survey customers at all? An administrator, or someone the data
	 * permissions let see other people's customers; never the shared device. The one question
	 * every survey endpoint asks (the list, the sends, the Google reviews panel).
	 */
	public static function can_see( int $uid ): bool {
		if ( $uid < 1 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) ) {
			return false;
		}
		if ( user_can( $uid, 'manage_options' ) ) {
			return true;
		}
		return class_exists( 'ZDZ_Data_Permissions' ) && method_exists( 'ZDZ_Data_Permissions', 'can' ) && (bool) ZDZ_Data_Permissions::can( $uid, 'view_others_data' );
	}

	/** Guard: valid nonce + operator/admin capability, or die with JSON. */
	private static function guard(): void {
		check_ajax_referer( ZSV_NONCE, 'nonce' );
		if ( ! self::can_see( get_current_user_id() ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
	}

	public static function ajax_stats(): void {
		self::guard();
		global $wpdb;
		$leads   = ZSV_DB::leads_table();
		$batches = ZSV_DB::batches_table();
		wp_send_json_success(
			array(
				'batches' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$batches}" ),
				'leads'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$leads}" ),
				'invited' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$leads} WHERE email_sent_at IS NOT NULL" ),
				'reviews' => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$leads} WHERE review_left = 1" ),
			)
		);
	}

	/** CRM states that mean a person has closed the lead (any outcome). */
	const CRM_CLOSED = array( 'won', 'lost', 'cancelled', 'canceled', 'deleted' );

	/**
	 * One row of the widget's list, from a survey row. `invited` is true when the customer was
	 * e-mailed by the row's own time, its send log, or the list of e-mails whose time the row would
	 * not take ($apart), so the page never offers Send for a customer the site would refuse.
	 * `elsewhere_at` and `elsewhere_id` are set when the customer's ADDRESS was e-mailed on another
	 * follow-up ($elsewhere, from ZSV_Send_Once::marks()): not "invited" itself, and not offered either.
	 * `added`, `emailed_text` and `elsewhere_day` are the times as the business writes them, for showing.
	 * `closed` says the lead is closed in the CRM. With `invited` and `reviewed` it is what the page
	 * needs to know whether anybody has handled the customer yet.
	 */
	public static function recent_row( array $r, array $apart = array(), ?array $elsewhere = null ): array {
		$id      = (int) ( $r['id'] ?? 0 );
		$emailed = ZSV_Send_Once::last_emailed( $r, $apart );
		$name    = trim( ( $r['first_name'] ?? '' ) . ' ' . ( $r['last_name'] ?? '' ) );
		return array(
			'id'         => $id,
			'name'       => '' !== $name ? $name : (string) ( $r['email'] ?? '' ),
			'city'       => (string) ( $r['city'] ?? '' ),
			'status'     => (string) ( $r['operator_status'] ?? '' ),
			'invited'    => '' !== $emailed,
			'emailed_at' => $emailed,
			'emailed_text' => ZSV_Settings::stamp_local( $emailed ),
			'elsewhere_at' => $elsewhere ? (string) $elsewhere['at'] : '',
			'elsewhere_day' => $elsewhere ? ZSV_Settings::stamp_local( (string) $elsewhere['at'], true ) : '',
			'elsewhere_id' => $elsewhere ? (int) $elsewhere['id'] : 0,
			'reviewed'   => ! empty( $r['review_left'] ),
			'closed'     => in_array( strtolower( trim( (string) ( $r['crm_status'] ?? '' ) ) ), self::CRM_CLOSED, true ),
			'notes'      => trim( (string) ( $r['operator_notes'] ?? '' ) ),
			'work'       => trim( (string) ( $r['work_description'] ?? '' ) ),
			'date'       => (string) ( $r['created_at'] ?? '' ),
			'added'      => ZSV_Settings::stamp_local( (string) ( $r['created_at'] ?? '' ), true ),
		);
	}

	/** One page of the list (ZSV_List::page()). */
	public static function ajax_recent(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); each value is cast.
		$batch = isset( $_POST['batch'] ) ? max( 0, (int) $_POST['batch'] ) : 0;
		$page  = isset( $_POST['page'] ) ? (int) $_POST['page'] : 1;
		$late  = ! empty( $_POST['waiting'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		wp_send_json_success( ZSV_List::page( $batch, $late, $page ) );
	}

	/** The batches and what became of them (ZSV_List::batches()). */
	public static function ajax_batches(): void {
		self::guard();
		wp_send_json_success( ZSV_List::batches( isset( $_POST['page'] ) ? (int) $_POST['page'] : 1 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); cast to int.
	}

	/** One customer's card. */
	public static function ajax_card(): void {
		self::guard();
		$card = ZSV_List::card( isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0, get_current_user_id() ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); cast to int.
		if ( null === $card ) {
			wp_send_json_error( __( 'That customer is no longer in the list. Reload.', 'zorderz' ) );
		}
		wp_send_json_success( $card );
	}

	/** A person records a customer's review, and where it was left. */
	public static function ajax_mark_reviewed(): void {
		self::guard();
		$id     = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); cast to int.
		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard().
		$r      = ( new ZSV_Survey_Manager() )->record_review( $id, $source, (string) wp_get_current_user()->display_name );
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		zsv_usage( 'survey_review_recorded', $id );
		wp_send_json_success( $r );
	}

	/**
	 * One step of a batch (ZSV_Batch): a press of Run batch starts one, or goes on with the one that is waiting;
	 * the page then sends its `batch` back until `done`. With `look` a new batch stops before anything is made
	 * (`waiting`), and goes on when the page sends the numbers of the ticked customers (`keep`), or ends with `cancel`.
	 * `size` and `word` are this batch's own: how many customers, and whose go first. A batch that cannot start or has
	 * to stop answers an error that is a sentence.
	 */
	public static function ajax_run_batch(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard().
		$id   = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( $_POST['batch'] ) ) : '';
		$size = isset( $_POST['size'] ) ? (int) $_POST['size'] : 0;
		$ask  = array( 'look' => ! empty( $_POST['look'] ), 'cancel' => ! empty( $_POST['cancel'] ) );
		if ( isset( $_POST['word'] ) ) {
			$ask['word'] = substr( sanitize_text_field( wp_unslash( $_POST['word'] ) ), 0, 100 );
		}
		if ( isset( $_POST['keep'] ) ) {
			$ask['keep'] = array_filter( array_map( 'intval', (array) $_POST['keep'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$answer = ( new ZSV_Survey_Manager() )->batch()->step( $id, $size > 0 ? min( 50, $size ) : 0, $ask );
		if ( ! empty( $answer['error'] ) ) {
			wp_send_json_error( $answer['error'] );
		}
		if ( $answer['done'] && $answer['created'] > 0 ) {
			zsv_usage( 'survey_batch_created' );
		}
		wp_send_json_success( $answer );
	}

	/** One step of "Sync operator notes" (ZSV_Sync): the page sends `after` back until `done`. */
	public static function ajax_sync(): void {
		self::guard();
		$after = isset( $_POST['after'] ) ? max( 0, (int) $_POST['after'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); cast to int.
		wp_send_json_success( ZSV_Sync::step( new ZSV_Survey_Manager(), $after ) );
	}

	/** Seconds into a request after which no further customer's e-mail is started. */
	const SEND_SOFT_LIMIT_S = 30;

	/**
	 * Send ONE customer's review e-mail. The page sends one customer per request, in order,
	 * so a slow CRM on one customer never stops the rest. The status guard is enforced by the
	 * manager (an id cannot bypass it); the CRM's part runs after the e-mail under its own
	 * short budget, and what it could not do is owed, never lost.
	 *
	 * ONE E-MAIL PER PERSON, UNLESS SOMEBODY ASKS AGAIN (ZSV_Send_Once). In order:
	 *   1. what holds an invite back whoever asks (no address, the call outcome, no review
	 *      destination): a skip, and no lock is taken;
	 *   2. the send locks, the follow-up's and its address's, without waiting: held elsewhere, or not
	 *      answered by the database, and nothing is sent;
	 *   3. the row read AGAIN under the locks, then the list of e-mails whose time a row would not
	 *      take: a customer already e-mailed is skipped unless $again;
	 *   4. every other follow-up with the same address: e-mailed on one of them inside the window, the
	 *      customer is skipped unless $again; they cannot be read, and nothing is sent;
	 *   5. $again covers what the person was shown ($seen) and nothing newer: the address e-mailed
	 *      after that time, on this follow-up or another, and nothing is sent;
	 *   6. the CRM is asked how the lead stands now: one somebody closed as lost or cancelled, or deleted, is skipped. When
	 *      it does not answer, what the last sync saw decides;
	 *   7. the e-mail; then the time and the send log are written from the fresh copy. A write that
	 *      fails is tried once more, and failing that the customer is remembered apart;
	 *   8. the locks are let go, on every way out, before the CRM work.
	 *
	 * @param bool   $again A person asked to e-mail this customer again (see asked_again()).
	 * @param string $seen  The last-e-mailed time that person was shown; '' = this follow-up's own.
	 * @return array{id:int,result:string,reason:string,crm:string} plus, when they apply:
	 *   already_emailed + emailed_at (skipped: e-mailed before), elsewhere { id, batch } (that e-mail
	 *   was on another follow-up), in_progress (skipped: another request is e-mailing them now),
	 *   send_no (sent: which send this was), unrecorded (sent, but the row would not take the time;
	 *   the site remembers it and will refuse a second send).
	 */
	public static function send_one( ZSV_Survey_Manager $manager, int $lead_id, bool $again = false, string $seen = '' ): array {
		global $wpdb;
		$leads = ZSV_DB::leads_table();
		$lead  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$leads} WHERE id = %d", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $leads is $wpdb->prefix plus a fixed table name; the id is a placeholder.
		$skip  = static function ( string $reason, array $more = array() ) use ( $lead_id ): array {
			return array( 'id' => $lead_id, 'result' => 'skipped', 'reason' => $reason, 'crm' => 'none' ) + $more;
		};
		if ( ! $lead ) {
			return $skip( 'not_found' );
		}
		// The invite guard is the state, not the request shape; it needs no lock.
		$hold = $manager->invite_hold( $lead );
		if ( '' !== $hold ) {
			return $skip( $hold );
		}

		$lead['work_phrase'] = $manager->work_phrase( $lead );   // may ask the Ai: before anybody has to wait on a lock

		$lock = ZSV_Send_Once::lock( $lead_id, (string) ( $lead['email'] ?? '' ) );
		if ( 1 !== $lock ) {
			if ( -1 === $lock ) {
				error_log( sprintf( 'Zorderz Surveys: survey e-mail — #%d NOT sent: the database did not answer the send lock.', $lead_id ) );
				return $skip( 'lock_unavailable' );
			}
			return $skip( 'send_in_progress', array( 'in_progress' => true ) );
		}

		$unrecorded = false;
		try {
			$fresh = $wpdb->get_row( $wpdb->prepare( "SELECT email_sent_at, email_send_log, operator_status, crm_status FROM {$leads} WHERE id = %d", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $leads is $wpdb->prefix plus a fixed table name; the id is a placeholder.
			if ( ! is_array( $fresh ) ) {
				return $skip( 'row_unreadable' ); // never sent on a guess
			}
			$lead['email_sent_at']  = $fresh['email_sent_at'] ?? null;
			$lead['email_send_log'] = $fresh['email_send_log'] ?? null;
			foreach ( array( 'operator_status', 'crm_status' ) as $k ) {   // left out, or closed, by somebody in the meantime
				$lead[ $k ] = $fresh[ $k ] ?? ( $lead[ $k ] ?? null );
			}
			$log        = ZSV_Send_Once::send_log( $lead );
			$on_row     = ZSV_Send_Once::emailed_at( $lead );
			$emailed_at = ZSV_Send_Once::last_emailed( array( 'id' => $lead_id ) + $lead, ZSV_Send_Once::unrecorded() );
			if ( '' !== $emailed_at && ! $again ) {
				return $skip( 'already_invited', array( 'already_emailed' => true, 'emailed_at' => $emailed_at ) );
			}
			// The same person on another follow-up counts too: one e-mail per address, not per follow-up.
			$elsewhere = ZSV_Send_Once::emailed_elsewhere( (string) ( $lead['email'] ?? '' ), $lead_id );
			if ( false === $elsewhere ) {
				error_log( sprintf( 'Zorderz Surveys: survey e-mail — #%d NOT sent: the other follow-ups with its address could not be read.', $lead_id ) );
				return $skip( 'others_unreadable' );   // never sent on a failed read
			}
			if ( $elsewhere && ! $again ) {
				return $skip( 'already_elsewhere', array( 'already_emailed' => true, 'emailed_at' => $elsewhere['at'], 'elsewhere' => array( 'id' => $elsewhere['id'], 'batch' => $elsewhere['batch'] ) ) );
			}
			if ( $again ) {
				// "Send again" was said about the time on the screen. An e-mail after it (another device,
				// another follow-up with this address) is one the person did not know about.
				$newer  = $elsewhere && $elsewhere['at'] > $emailed_at;
				$newest = $newer ? $elsewhere['at'] : $emailed_at;
				if ( '' !== $newest && $newest > ( '' !== $seen ? $seen : $emailed_at ) ) {
					$more = array( 'already_emailed' => true, 'emailed_at' => $newest );
					if ( $newer ) {
						$more['elsewhere'] = array( 'id' => $elsewhere['id'], 'batch' => $elsewhere['batch'] );
					}
					return $skip( 'emailed_since', $more );
				}
			}
			// A send the log never took still counts, so a send a person asks for again is send #2.
			if ( '' !== $emailed_at && ( ! $log || $emailed_at !== $on_row ) ) {
				$log[] = $emailed_at;
			}
			$lead['crm_status'] = self::state_now( $manager, $lead );
			if ( ZSV_Crm::holds_email( $lead['crm_status'] ) ) {
				return $skip( 'crm_closed' );
			}

			$res = $manager->send_invite( $lead );
			if ( empty( $res['sent'] ) ) {
				$reason = (string) $res['reason'];
				return array( 'id' => $lead_id, 'result' => 'send_failed' === $reason ? 'failed' : 'skipped', 'reason' => $reason, 'crm' => 'none' );
			}

			$now   = current_time( 'mysql' );
			$log[] = $now;
			$data  = array( 'email_sent_at' => $now, 'email_type' => (string) $res['channel'], 'email_send_log' => wp_json_encode( $log ) );
			$wrote = $wpdb->update( $leads, $data, array( 'id' => $lead_id ), array( '%s', '%s', '%s' ), array( '%d' ) );
			if ( false === $wrote ) {
				$wrote = $wpdb->update( $leads, $data, array( 'id' => $lead_id ), array( '%s', '%s', '%s' ), array( '%d' ) );
			}
			if ( false === $wrote ) {
				// The e-mail went and the row would not take its time: remembered apart, while the
				// lock is still held, so the next press is refused all the same.
				$unrecorded = true;
				ZSV_Send_Once::unrecorded_add( $lead_id, $now );
				error_log( sprintf( 'Zorderz Surveys: survey e-mail — #%d WAS E-MAILED but the time could not be written to its row (tried twice). It is remembered as e-mailed and will not be sent again; check the row.', $lead_id ) );
			} else {
				ZSV_Send_Once::unrecorded_forget( $lead_id );
			}
		} finally {
			ZSV_Send_Once::unlock( $lead_id );
		}

		$send_no = count( $log );
		if ( $again && $send_no > 1 ) {
			error_log( sprintf( 'Zorderz Surveys: survey e-mail — #%d e-mailed AGAIN because a person asked (send #%d).', $lead_id, $send_no ) );
		}
		if ( $elsewhere ) {   // only a person's "send again" gets here with one
			error_log( sprintf( 'Zorderz Surveys: survey e-mail — #%d e-mailed although its address was e-mailed on follow-up #%d on %s, because a person asked.', $lead_id, $elsewhere['id'], $elsewhere['at'] ) );
		}
		zsv_usage( 'survey_emails_sent', $lead_id );
		// Emailing is a satisfactory signal → close as Won with a reason (owed when it fails).
		$crm = ! empty( $lead['crm_lead_id'] ) ? $manager->after_send_bookkeeping( $lead_id, (int) $lead['crm_lead_id'], (string) $res['channel'], $send_no, (array) $elsewhere ) : 'none';
		$out = array( 'id' => $lead_id, 'result' => 'sent', 'reason' => '', 'crm' => $crm, 'send_no' => $send_no );
		if ( $unrecorded ) {
			$out['unrecorded'] = true;
		}
		return $out;
	}

	/** Seconds the CRM may take, just before an e-mail, to say how the customer's lead stands. */
	const ASK_STATE_S = 8;

	/** How the customer's lead stands: the CRM's word now, kept on the row, or the row's when the CRM does not answer. */
	private static function state_now( ZSV_Survey_Manager $manager, array $lead ): string {
		$known = trim( (string) ( $lead['crm_status'] ?? '' ) );
		$id    = (int) ( $lead['crm_lead_id'] ?? 0 );
		if ( $id < 1 ) {
			return $known;
		}
		$opened = ZSV_Budget::open( 'send_ask', (float) self::ASK_STATE_S );
		try {
			$now = $manager->ask_lead( $id );
		} finally {
			if ( $opened ) {
				ZSV_Budget::close();
			}
		}
		if ( ! $now || '' === $now['state'] ) {
			return $known;
		}
		if ( 0 !== strcasecmp( $known, $now['state'] ) ) {
			global $wpdb;
			$wpdb->update( ZSV_DB::leads_table(), array( 'crm_status' => $now['state'], 'crm_synced_at' => current_time( 'mysql' ) ), array( 'id' => (int) $lead['id'] ), array( '%s', '%s' ), array( '%d' ) );
		}
		return $now['state'];
	}

	/**
	 * The customers of this request a person asked to e-mail AGAIN: the request's `send_again`,
	 * counted only for customers the same request names, and only when the person asking is an
	 * administrator who may see survey customers (the one screen that asks the question is
	 * theirs; never the shared device). For anyone else it is ignored, and a customer already
	 * e-mailed is skipped as usual.
	 *
	 * @param int[] $lead_ids The customers this request is for.
	 * @param mixed $raw      The request's send_again value.
	 * @param int   $uid      Who is asking.
	 * @return int[]
	 */
	public static function asked_again( array $lead_ids, $raw, int $uid ): array {
		if ( null === $raw || '' === $raw || ! user_can( $uid, 'manage_options' ) || ! self::can_see( $uid ) ) {
			return array();
		}
		return ZSV_Send_Once::named_again( $raw, $lead_ids );
	}

	/** One customer per request (the widget sends them in order and shows "Sending 2 of 6"). */
	public static function ajax_send_invite(): void {
		self::guard();
		$id = isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); the id is cast to int.
		if ( $id < 1 ) {
			wp_send_json_error( 'No lead selected' );
		}
		$raw   = isset( $_POST['send_again'] ) ? wp_unslash( $_POST['send_again'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in self::guard(); asked_again() keeps whole numbers only.
		$again = in_array( $id, self::asked_again( array( $id ), $raw, get_current_user_id() ), true );
		$seen  = isset( $_POST['send_again_seen'] ) ? wp_unslash( $_POST['send_again_seen'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in self::guard(); seen_time() keeps a 'Y-m-d H:i:s' time and nothing else.
		$res   = self::send_one( new ZSV_Survey_Manager(), $id, $again, $again ? ZSV_Send_Once::seen_time( $seen ) : '' );
		if ( ! empty( $res['emailed_at'] ) ) {
			$res['emailed_text'] = ZSV_Settings::stamp_local( (string) $res['emailed_at'] );   // as the business writes it, for showing
		}
		wp_send_json_success( $res );
	}

	/**
	 * Several customers in one request (older callers). Each goes through send_one(); after
	 * SEND_SOFT_LIMIT_S no further customer is started, and those are answered "not reached".
	 */
	public static function ajax_send_invites(): void {
		self::guard();
		$ids = isset( $_POST['lead_ids'] ) ? array_values( array_unique( array_filter( array_map( 'intval', (array) $_POST['lead_ids'] ) ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard(); each id is cast to int.
		if ( empty( $ids ) ) {
			wp_send_json_error( 'No leads selected' );
		}
		$raw     = isset( $_POST['send_again'] ) ? wp_unslash( $_POST['send_again'] ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in self::guard(); asked_again() keeps whole numbers only.
		$again   = self::asked_again( $ids, $raw, get_current_user_id() );
		$manager = new ZSV_Survey_Manager();
		$t0      = microtime( true );
		$out     = array();
		foreach ( $ids as $id ) {
			if ( microtime( true ) - $t0 > self::SEND_SOFT_LIMIT_S ) {
				$out[] = array( 'id' => $id, 'result' => 'not_reached', 'reason' => 'time', 'crm' => 'none' );
				continue;
			}
			$out[] = self::send_one( $manager, $id, in_array( $id, $again, true ) );
		}
		self::log_press( $out );
		$sent = count( array_filter( $out, function ( $r ) { return 'sent' === $r['result']; } ) );
		$held = array();
		foreach ( $out as $r ) {
			if ( 'sent' !== $r['result'] ) {
				$held[] = array( 'id' => $r['id'], 'reason' => $r['reason'] );
			}
		}
		wp_send_json_success( array( 'sent' => $sent, 'held' => $held, 'results' => $out ) );
	}

	/** The widget's summary of one press, logged as one line. */
	public static function ajax_send_log(): void {
		self::guard();
		$rows = isset( $_POST['results'] ) ? json_decode( wp_unslash( (string) $_POST['results'] ), true ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce verified in self::guard(); the JSON is decoded and log_press() keeps only ints and known reason codes.
		self::log_press( is_array( $rows ) ? $rows : array() );
		wp_send_json_success( array( 'logged' => true ) );
	}

	/**
	 * One log line per press: sent, skipped (with the reason, by lead number), failed, not
	 * reached. Lead numbers and reason codes only — never a name or an address.
	 */
	public static function log_press( array $rows ): string {
		$sent = $failed = $not = 0;
		$skipped = array();
		$crm_owed = 0;
		foreach ( array_slice( $rows, 0, 200 ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$id     = (int) ( $r['id'] ?? 0 );
			$result = preg_replace( '/[^a-z_]/', '', (string) ( $r['result'] ?? '' ) );
			$reason = strtolower( (string) ( $r['reason'] ?? '' ) );
			if ( ! preg_match( '/^(already_invited|already_elsewhere|emailed_since|others_unreadable|send_in_progress|lock_unavailable|row_unreadable|crm_closed|not_found|no_email|no_review_destination|send_failed|time|request_failed|no_answer|status_holds_[a-z_]{1,30})$/', $reason ) ) {
				$reason = '' === $reason ? '' : 'other'; // the widget sends codes; anything else is never logged as written
			}
			if ( 'sent' === $result ) {
				$sent++;
				if ( 'owed' === ( $r['crm'] ?? '' ) ) {
					$crm_owed++;
				}
			} elseif ( 'failed' === $result ) {
				$failed++;
			} elseif ( 'not_reached' === $result ) {
				$not++;
			} else {
				$skipped[] = '#' . $id . ( '' !== $reason ? ' ' . $reason : '' );
			}
		}
		$line = sprintf(
			'Zorderz Surveys: survey e-mails sent %d, skipped %d%s, failed %d, not reached %d%s',
			$sent,
			count( $skipped ),
			$skipped ? ' (' . implode( ', ', array_slice( $skipped, 0, 30 ) ) . ')' : '',
			$failed,
			$not,
			$crm_owed ? sprintf( '; %d Won mark(s) owed to the daily sweep', $crm_owed ) : ''
		);
		error_log( $line );
		return $line;
	}

	public static function ajax_exclude(): void {
		self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard().
		$res = ( new ZSV_Survey_Manager() )->exclude_customer_with_reason(
			array(
				'email'       => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
				'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'reason'      => isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '',
				'job_ref'     => isset( $_POST['job_ref'] ) ? sanitize_text_field( wp_unslash( $_POST['job_ref'] ) ) : '',
				'wp_lead_id'  => isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0,
				'crm_lead_id' => isset( $_POST['crm_lead_id'] ) ? (int) $_POST['crm_lead_id'] : 0,
				'permanent'   => ! empty( $_POST['permanent'] ),
				'actor'       => (string) wp_get_current_user()->display_name,
				'user_id'     => get_current_user_id(),
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( empty( $res['ok'] ) ) {
			wp_send_json_error( $res['message'] );
		}
		wp_send_json_success( $res );
	}
}
