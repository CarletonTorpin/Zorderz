<?php
/**
 * Zorderz Surveys — a call note passed on to a colleague, for information or as a task with an end.
 *
 *   forward()        a person sends a note, or a part of it, to a teammate. It is saved first; then they are told: on the
 *                    bell (ZDZ_Alert_Router, types survey_note_forwarded and survey_task_assigned) and with a direct
 *                    message (the Messaging app's own way in, `zim_dm_send`)
 *   from_call_note() the site makes a task by itself when a call note tells of a problem: for the salesperson of the job,
 *                    once while one is open, and only on the way INTO "follow up", so old notes make none
 *   complete()       the person it is for, or an administrator, marks a task done; whoever sent it is told
 *   for_lead(), mine()  the history of one follow-up, and a person's own open tasks
 *
 * One press is one row: the page sends a mark with each press, and a request that arrives twice finds the row the first
 * one made. Telling people never undoes what was saved: when it fails, the answer says so.
 *
 * Access codes written in a note are cut before anything is kept or sent. The shared device gets nothing and sends nothing.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Tasks {

	/** The longest message kept, and the longest piece of a note in an automatic task (characters). */
	const MESSAGE_MAX = 4000;
	const REASON_MAX  = 160;

	/** Tests: called in place of ZDZ_Alert_Router::send(). */
	public static $bell = null;

	public static function init(): void {
		add_action( 'zdz_register_alert_types', array( __CLASS__, 'alert_type' ) );
		add_action( 'wp_ajax_zsv_team', array( __CLASS__, 'ajax_team' ) );
		add_action( 'wp_ajax_zsv_forward_note', array( __CLASS__, 'ajax_forward' ) );
		add_action( 'wp_ajax_zsv_complete_task', array( __CLASS__, 'ajax_complete' ) );
		add_action( 'wp_ajax_zsv_my_tasks', array( __CLASS__, 'ajax_mine' ) );
	}

	/* ── who ────────────────────────────────────────────────────── */

	private static function is_shared( int $uid ): bool {
		return ( class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid ) )
			|| ( class_exists( 'ZDZ_Hierarchy' ) && ZDZ_Hierarchy::is_kiosk( $uid ) );
	}

	/** The colleagues a note can go to: the platform's list of people, never the shared device. [ { id, name } ] */
	public static function team(): array {
		$out = array();
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			foreach ( (array) ZDZ_Party::selectable_people( array( 'include_self' => true ) ) as $p ) {
				$id = (int) ( $p['id'] ?? 0 );
				if ( $id > 0 && ! self::is_shared( $id ) ) {
					$out[] = array( 'id' => $id, 'name' => (string) ( $p['name'] ?? '' ) );
				}
			}
		}
		usort( $out, static function ( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
		return $out;
	}

	private static function name_of( int $uid ): string {
		$u = $uid > 0 ? get_userdata( $uid ) : null;
		return $u ? (string) $u->display_name : '';
	}

	/* ── words ──────────────────────────────────────────────────── */

	private static function cut( string $text, int $most ): string {
		$text = class_exists( 'ZDZ_Sealed' ) && ZDZ_Sealed::might_have_code( $text ) ? (string) ZDZ_Sealed::cut( $text ) : $text;
		$text = trim( $text );
		$n    = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		if ( $n <= $most ) {
			return $text;
		}
		return rtrim( function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $most - 3, 'UTF-8' ) : substr( $text, 0, $most - 3 ) ) . '...';
	}

	/** Whom a follow-up is about, for a notice: "Riley Example (Springfield)". */
	private static function customer( array $lead ): string {
		$name = trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) );
		$name = '' !== $name ? $name : '#' . (int) ( $lead['id'] ?? 0 );
		$city = trim( (string) ( $lead['city'] ?? '' ) );
		return '' !== $city ? $name . ' (' . $city . ')' : $name;
	}

	/* ── telling somebody ───────────────────────────────────────── */

	/** A notice on the bell. The title names nobody: a phone may show it on a locked screen. */
	private static function notify( string $type, int $to, string $title, string $message, array $source ): bool {
		if ( $to < 1 || ! get_userdata( $to ) || ( null === self::$bell && ( ! class_exists( 'ZDZ_Alert_Router' ) || ! method_exists( 'ZDZ_Alert_Router', 'send' ) ) ) ) {
			return false;
		}
		try {
			if ( null !== self::$bell ) {
				return (bool) call_user_func( self::$bell, $type, $to, $title, $message, $source );
			}
			return array() !== (array) ZDZ_Alert_Router::send( $type, $to, $title, $message, $source + array( 'plugin' => 'surveys' ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Surveys: a notice could not be sent (' . get_class( $e ) . ').' );
			return false;
		}
	}

	/** A direct message, by the Messaging app's own rules. Nobody is sent one from themselves. */
	private static function message( int $from, int $to, string $body ): bool {
		if ( $from < 1 || $to < 1 || $from === $to || self::is_shared( $from ) || self::is_shared( $to ) ) {
			return false;
		}
		try {
			$r = apply_filters( 'zim_dm_send', null, $from, $to, $body, array() );
			return is_array( $r ) && ! empty( $r['message_id'] );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Surveys: a direct message could not be sent (' . get_class( $e ) . ').' );
			return false;
		}
	}

	/** The kind of notice about follow-ups that wait, for people to switch off for themselves. */
	public static function alert_type( $router ): void {
		if ( is_object( $router ) && method_exists( $router, 'register_type' ) ) {
			$router->register_type( 'survey_waiting', array(
				'label'            => __( 'Survey follow-ups that wait too long', 'zorderz' ),
				'description'      => __( 'Follow-ups nobody finished within the time the Surveys settings give.', 'zorderz' ),
				'default_channels' => array( 'in_app' ),
				'source_plugin'    => 'zdz-satisfaction-surveys',
				'category'         => 'surveys',
			) );
		}
	}

	/** One notice about all the follow-ups that began to wait too long with this sweep: to the survey operator, else to whoever gets a task without a salesperson. */
	public static function tell_waiting( int $n ): bool {
		if ( $n < 1 || ! ZSV_Settings::waiting_notice() ) {
			return false;
		}
		$to = ZSV_Settings::operator_user_id();
		$to = $to > 0 && get_userdata( $to ) && ! self::is_shared( $to ) ? $to : self::whose( '', '' );
		return self::notify(
			'survey_waiting',
			$to,
			__( 'Survey follow-ups are waiting', 'zorderz' ),
			/* translators: %d: how many follow-ups */
			sprintf( _n( '%d follow-up has waited too long. Surveys lists it under Waiting too long.', '%d follow-ups have waited too long. Surveys lists them under Waiting too long.', $n, 'zorderz' ), $n ),
			array( 'waiting' => $n )
		);
	}

	/** How somebody ends their task: in the app where it is theirs to open, otherwise by saying so. */
	private static function how_to_end( int $uid ): string {
		$u    = get_userdata( $uid );
		$open = $u && ( user_can( $uid, 'manage_options' ) || array_intersect( (array) $u->roles, (array) apply_filters( 'zdz_survey_roles', array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_operator' ) ) ) );
		return $open ? __( 'Mark it complete in Surveys when it is done.', 'zorderz' ) : __( 'Answer here when it is done.', 'zorderz' );
	}

	/* ── passing a note on ──────────────────────────────────────── */

	/**
	 * Keep one, once per $press.
	 *
	 * @return array{id:int,new:bool} id 0: it could not be saved, and nobody is told.
	 */
	private static function keep( array $row, string $press ): array {
		global $wpdb;
		$t    = ZSV_DB::forwards_table();
		$find = static function () use ( $wpdb, $t, $press ): int {
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE press = %s", $press ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		};
		$id = $find();
		if ( $id > 0 ) {
			return array( 'id' => $id, 'new' => false );
		}
		$row += array( 'press' => $press, 'created_at' => current_time( 'mysql' ) );
		$fmt  = array( 'lead_id' => '%d', 'sender_id' => '%d', 'recipient_id' => '%d', 'message_text' => '%s', 'is_full_note' => '%d', 'is_task' => '%d', 'is_auto' => '%d', 'task_status' => '%s', 'press' => '%s', 'created_at' => '%s' );
		if ( false === $wpdb->insert( $t, $row, array_values( array_intersect_key( array_merge( $row, $fmt ), $row ) ) ) ) {
			return array( 'id' => $find(), 'new' => false );   // the same press, from a request that was a moment faster
		}
		return array( 'id' => (int) $wpdb->insert_id, 'new' => true );
	}

	/**
	 * A person passes a note on.
	 *
	 * @param string $press The page's mark for this press.
	 * @return array{error?:string,id?:int,to?:string,task?:bool,notified?:bool,messaged?:bool}
	 */
	public static function forward( int $lead_id, int $from, int $to, string $text, bool $full, bool $task, string $press ): array {
		$text = self::cut( $text, self::MESSAGE_MAX );
		if ( $lead_id < 1 || $to < 1 || '' === $text ) {
			return array( 'error' => __( 'Choose a colleague and the words to send.', 'zorderz' ) );
		}
		global $wpdb;
		$t    = ZSV_DB::leads_table();
		$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_name, last_name, city FROM {$t} WHERE id = %d", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		if ( ! is_array( $lead ) ) {
			return array( 'error' => __( 'That customer is no longer in the list. Reload.', 'zorderz' ) );
		}
		if ( ! in_array( $to, array_column( self::team(), 'id' ), true ) ) {
			return array( 'error' => __( 'That colleague cannot be written to. Choose another one.', 'zorderz' ) );
		}
		$press = 1 === preg_match( '/\A[A-Za-z0-9_-]{8,40}\z/', $press ) ? $press : bin2hex( random_bytes( 10 ) );
		$kept  = self::keep(
			array( 'lead_id' => $lead_id, 'sender_id' => $from, 'recipient_id' => $to, 'message_text' => $text, 'is_full_note' => $full ? 1 : 0, 'is_task' => $task ? 1 : 0, 'is_auto' => 0, 'task_status' => $task ? 'open' : null ),
			'u' . $from . '-' . $press
		);
		if ( $kept['id'] < 1 ) {
			return array( 'error' => __( 'It could not be saved, so nobody was told. Try again.', 'zorderz' ) );
		}
		$out = array( 'id' => $kept['id'], 'to' => self::name_of( $to ), 'task' => $task, 'notified' => false, 'messaged' => false );
		if ( ! $kept['new'] ) {
			return array( 'notified' => true ) + $out;   // the first request told them
		}
		$who  = self::customer( $lead );
		$name = self::name_of( $from );
		$out['notified'] = self::notify(
			$task ? 'survey_task_assigned' : 'survey_note_forwarded',
			$to,
			$task ? __( 'A survey task for you', 'zorderz' ) : __( 'A survey note for you', 'zorderz' ),
			/* translators: 1: a colleague, 2: the customer, 3: the note */
			sprintf( $task ? __( '%1$s gave you a task about %2$s: %3$s', 'zorderz' ) : __( '%1$s passed on a note about %2$s: %3$s', 'zorderz' ), $name, $who, $text ),
			array( 'sender_id' => $from, 'source_id' => $kept['id'], 'lead_id' => $lead_id, 'is_task' => $task ? 1 : 0 )
		);
		$out['messaged'] = self::message(
			$from,
			$to,
			/* translators: 1: the customer, 2: the note */
			sprintf( $task ? __( 'Survey task about %1$s: "%2$s"', 'zorderz' ) : __( 'Survey note about %1$s: "%2$s"', 'zorderz' ), $who, $text ) . ( $task ? ' ' . self::how_to_end( $to ) : '' )
		);
		zsv_usage( 'survey_note_forwarded', $kept['id'], array( 'uid' => $from ) );
		return $out;
	}

	/* ── a task the site makes by itself ────────────────────────── */

	/**
	 * Whose task a problem is: the salesperson of the job by their letters, else by their name, else the person the
	 * settings name, else the first administrator, so that it never falls to nobody.
	 */
	public static function whose( string $code, string $name ): int {
		$team = array();
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			$team = array_filter( (array) ZDZ_Party::selectable_people( array( 'include_self' => true ) ), static function ( $p ) { return (int) ( $p['id'] ?? 0 ) > 0 && ! self::is_shared( (int) $p['id'] ); } );
		}
		foreach ( array( 'initials' => trim( $code ), 'name' => trim( $name ) ) as $k => $v ) {
			$hit = '' === $v ? array() : array_values( array_filter( $team, static function ( $p ) use ( $k, $v ) { return 0 === strcasecmp( trim( (string) ( $p[ $k ] ?? '' ) ), $v ); } ) );
			if ( 1 === count( $hit ) ) {   // two people with the same letters: neither, rather than the wrong one
				return (int) $hit[0]['id'];
			}
		}
		$other = ZSV_Settings::task_fallback_user();
		if ( $other > 0 && get_userdata( $other ) ) {
			return $other;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => array( 'ID' ) ) );
		return $admins ? (int) $admins[0]->ID : 0;
	}

	/**
	 * A sync found that a call note tells of a problem. Never throws: the sync goes on whatever happens here.
	 *
	 * @param string $before The outcome before this sync.
	 * @param string $reason The words of the note that tell of it.
	 * @param int    $uid    Whose sync it was; 0 for none.
	 * @return int The task, or 0 when none was made.
	 */
	public static function from_call_note( ZSV_Survey_Manager $manager, int $lead_id, string $before, string $reason, int $uid ): int {
		if ( 'follow_up' === $before || ! ZSV_Settings::auto_tasks() ) {
			return 0;
		}
		try {
			global $wpdb;
			$t    = ZSV_DB::leads_table();
			$f    = ZSV_DB::forwards_table();
			$lead = $wpdb->get_row( $wpdb->prepare( "SELECT id, first_name, last_name, city, salesperson_code, salesperson_name, total_amount, operator_notes, crm_lead_id FROM {$t} WHERE id = %d", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
			$had  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, SUM( CASE WHEN task_status = 'open' THEN 1 ELSE 0 END ) AS n_open FROM {$f} WHERE lead_id = %d AND is_auto = 1", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
			if ( ! is_array( $lead ) || ! is_array( $had ) || (int) $had['n_open'] > 0 ) {
				return 0;
			}
			$to = self::whose( (string) $lead['salesperson_code'], (string) $lead['salesperson_name'] );
			if ( $to < 1 ) {
				error_log( sprintf( 'Zorderz Surveys: no task for follow-up #%d: nobody to give it to.', $lead_id ) );
				return 0;
			}
			$from   = $uid > 0 && ! self::is_shared( $uid ) ? $uid : $to;
			$who    = self::customer( $lead );
			$reason = self::cut( '' !== trim( $reason ) ? $reason : (string) $lead['operator_notes'], self::REASON_MAX );
			/* translators: 1: the customer, 2: words of the call note */
			$text = sprintf( __( 'Follow-up needed: %1$s. The call note says: "%2$s" The survey email waits until this is settled.', 'zorderz' ), $who, $reason );
			// The number of tasks there were is part of the mark: two syncs at the same moment make one.
			$kept = self::keep( array( 'lead_id' => $lead_id, 'sender_id' => $from, 'recipient_id' => $to, 'message_text' => $text, 'is_full_note' => 0, 'is_task' => 1, 'is_auto' => 1, 'task_status' => 'open' ), 'auto-' . $lead_id . '-' . (int) $had['n'] );
			if ( ! $kept['new'] ) {
				return 0;
			}
			self::notify( 'survey_task_assigned', $to, __( 'A survey task for you', 'zorderz' ), $text, array( 'sender_id' => $from, 'source_id' => $kept['id'], 'lead_id' => $lead_id, 'is_task' => 1 ) );
			self::message( $from, $to, $text . ' ' . self::how_to_end( $to ) );
			if ( (int) $lead['crm_lead_id'] > 0 ) {
				/* translators: 1: a colleague, 2: words of the call note */
				$manager->post_note_durably( 'task', (int) $lead['crm_lead_id'], $lead_id, ZSV_Survey_Manager::OWN_NOTE . ' ' . sprintf( __( 'Follow-up task made for %1$s. Reason: "%2$s" The survey email waits until this is settled.', 'zorderz' ), self::name_of( $to ), $reason ) );
			}
			error_log( sprintf( 'Zorderz Surveys: task #%d made for follow-up #%d, for user %d.', $kept['id'], $lead_id, $to ) );
			return $kept['id'];
		} catch ( \Throwable $e ) {
			error_log( sprintf( 'Zorderz Surveys: no task for follow-up #%d (%s).', $lead_id, get_class( $e ) ) );
			return 0;
		}
	}

	/* ── the end of a task ──────────────────────────────────────── */

	/** @return array{error?:string,id?:int,done_on?:string,notified?:bool,messaged?:bool} */
	public static function complete( int $id, int $uid, string $note ): array {
		global $wpdb;
		$f   = ZSV_DB::forwards_table();
		$t   = ZSV_DB::leads_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, lead_id, sender_id, recipient_id, is_task, task_status FROM {$f} WHERE id = %d", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $f is $wpdb->prefix plus a fixed table name.
		if ( ! is_array( $row ) || 1 !== (int) $row['is_task'] ) {
			return array( 'error' => __( 'That task is not there any more. Reload.', 'zorderz' ) );
		}
		if ( (int) $row['recipient_id'] !== $uid && ! user_can( $uid, 'manage_options' ) ) {
			return array( 'error' => __( 'Only the person the task is for, or an administrator, can mark it complete.', 'zorderz' ) );
		}
		$note = self::cut( $note, self::MESSAGE_MAX );
		$now  = current_time( 'mysql' );
		// One statement that only ends an open task: a second press, or a second person, changes nothing and tells nobody.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$f} SET task_status = 'completed', completed_at = %s, completed_by = %d, completed_note = %s WHERE id = %d AND is_task = 1 AND task_status = 'open'", $now, $uid, $note, $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		if ( false === $done ) {
			return array( 'error' => __( 'It could not be saved. Try again.', 'zorderz' ) );
		}
		if ( 1 !== (int) $done ) {
			return array( 'error' => __( 'That task was already marked complete.', 'zorderz' ) );
		}
		$out    = array( 'id' => $id, 'done_on' => ZSV_Settings::stamp_local( $now, true ), 'notified' => false, 'messaged' => false );
		$sender = (int) $row['sender_id'];
		if ( $sender > 0 && $sender !== $uid ) {
			$lead = (array) $wpdb->get_row( $wpdb->prepare( "SELECT id, first_name, last_name, city FROM {$t} WHERE id = %d", (int) $row['lead_id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
			/* translators: 1: a colleague, 2: the customer, 3: empty, or ": " and what they wrote */
			$words           = sprintf( __( '%1$s finished the survey task about %2$s%3$s', 'zorderz' ), self::name_of( $uid ), self::customer( $lead + array( 'id' => $row['lead_id'] ) ), '' !== $note ? ': ' . $note : '.' );
			$out['notified'] = self::notify( 'survey_task_completed', $sender, __( 'A survey task is done', 'zorderz' ), $words, array( 'sender_id' => $uid, 'source_id' => $id, 'lead_id' => (int) $row['lead_id'] ) );
			$out['messaged'] = self::message( $uid, $sender, $words );
		}
		zsv_usage( 'survey_task_completed', $id, array( 'uid' => $uid ) );
		return $out;
	}

	/* ── lists ──────────────────────────────────────────────────── */

	/** What a page shows of one row. $uid: who looks, for whether they may end it. */
	private static function shown( array $r, int $uid ): array {
		$open = 1 === (int) $r['is_task'] && 'open' === $r['task_status'];
		return array(
			'id'      => (int) $r['id'],
			'task'    => 1 === (int) $r['is_task'],
			'open'    => $open,
			'auto'    => 1 === (int) $r['is_auto'],
			'from'    => self::name_of( (int) $r['sender_id'] ),
			'to'      => self::name_of( (int) $r['recipient_id'] ),
			'text'    => (string) $r['message_text'],
			'day'     => ZSV_Settings::stamp_local( (string) $r['created_at'], true ),
			'done_on' => ZSV_Settings::stamp_local( (string) $r['completed_at'], true ),
			'note'    => (string) $r['completed_note'],
			'mine'    => $open && ( (int) $r['recipient_id'] === $uid || user_can( $uid, 'manage_options' ) ),
		);
	}

	/** What was passed on about one follow-up, the newest first. */
	public static function for_lead( int $lead_id, int $uid ): array {
		global $wpdb;
		$f    = ZSV_DB::forwards_table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$f} WHERE lead_id = %d ORDER BY id DESC LIMIT 100", $lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $f is $wpdb->prefix plus a fixed table name.
		return array_map( static function ( $r ) use ( $uid ) { return self::shown( (array) $r, $uid ); }, (array) $rows );
	}

	/** The open tasks a person has, the oldest first, each with its customer. */
	public static function mine( int $uid ): array {
		global $wpdb;
		$f   = ZSV_DB::forwards_table();
		$t   = ZSV_DB::leads_table();
		$out = array();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $f and $t are $wpdb->prefix plus fixed table names; the person is a placeholder.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT f.*, l.first_name, l.last_name, l.city FROM {$f} f LEFT JOIN {$t} l ON l.id = f.lead_id
				 WHERE f.recipient_id = %d AND f.is_task = 1 AND f.task_status = 'open' ORDER BY f.id ASC LIMIT 50",
				$uid
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $r ) {
			$out[] = self::shown( $r, $uid ) + array( 'lead' => (int) $r['lead_id'], 'customer' => self::customer( array( 'id' => $r['lead_id'] ) + $r ) );
		}
		return $out;
	}

	/* ── requests ───────────────────────────────────────────────── */

	/** The survey list's own question (ZSV_Dashboard::can_see). */
	private static function guard(): int {
		check_ajax_referer( ZSV_NONCE, 'nonce' );
		$uid = get_current_user_id();
		if ( ! ZSV_Dashboard::can_see( $uid ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		return $uid;
	}

	public static function ajax_team(): void {
		self::guard();
		wp_send_json_success( self::team() );
	}

	public static function ajax_forward(): void {
		$uid = self::guard();
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in self::guard().
		$r = self::forward(
			isset( $_POST['lead_id'] ) ? (int) $_POST['lead_id'] : 0,
			$uid,
			isset( $_POST['to'] ) ? (int) $_POST['to'] : 0,
			isset( $_POST['text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['text'] ) ) : '',
			! empty( $_POST['full'] ),
			! empty( $_POST['task'] ),
			isset( $_POST['press'] ) ? sanitize_text_field( wp_unslash( $_POST['press'] ) ) : ''
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		wp_send_json_success( $r );
	}

	/**
	 * A person's own task may be ended by them although they cannot open the survey list: the task, its customer and its
	 * words were sent to them. complete() asks whose it is.
	 */
	private static function person(): int {
		check_ajax_referer( ZSV_NONCE, 'nonce' );
		$uid = get_current_user_id();
		if ( $uid < 1 || self::is_shared( $uid ) ) {
			wp_send_json_error( 'Unauthorized' );
		}
		return $uid;
	}

	public static function ajax_complete(): void {
		$uid = self::person();
		$r   = self::complete( isset( $_POST['id'] ) ? (int) $_POST['id'] : 0, $uid, isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in self::person().
		if ( isset( $r['error'] ) ) {
			wp_send_json_error( $r['error'] );
		}
		wp_send_json_success( $r );
	}

	public static function ajax_mine(): void {
		wp_send_json_success( self::mine( self::person() ) );
	}
}
