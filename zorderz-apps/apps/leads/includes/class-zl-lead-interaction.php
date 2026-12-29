<?php
/**
 * ZL_Lead_Interaction: what a person does with one lead beside contacting it, and the sweep of dead searches.
 *
 *   its notes      the CRM's timeline for it, and the notes kept here
 *   forwarding     a note, or a task, about it to a colleague, who is told through the theme's ZDZ_Alert_Router; the history of
 *                  that, and marking a task done
 *   dead searches  every fifteen minutes, a search nothing has been heard from for half an hour is closed out
 *   who is who     a user's salesperson code
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Interaction {

	/** The alert type a forward is sent as. Registered here, not in the theme. */
	const ALERT_TYPE = 'lead_forward';

	private static $instance = null;

	/**
	 * `lead_forward` for the theme's Alert Router. Category `sales`: whoever a lead is forwarded to hears it, whatever their
	 * role. A push can show on a locked screen, so it has the title alone; the customer's name is on the bell.
	 */
	public static function register_alert_types( $router ) {
		if ( ! is_object( $router ) || ! method_exists( $router, 'register_type' ) ) {
			return;
		}
		$router->register_type( self::ALERT_TYPE, array(
			'label'            => 'Lead forwarded to you',
			'description'      => 'Someone forwarded you a sales lead, with a note or as a task.',
			'default_channels' => array( 'in_app', 'push' ),
			'source_plugin'    => 'leads',
			'category'         => 'sales',
		) );
	}

	/**
	 * The words of a forward's notice. The title goes to the push too, so it never names the customer; the message is the
	 * bell's, and names the lead.
	 *
	 * @return array{title:string,message:string}
	 */
	public static function forward_alert_words( array $lead, string $sender_name, string $note, bool $is_task ): array {
		$name = trim( preg_replace( '/\s+/', ' ', ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) ) );
		$city = trim( (string) ( $lead['city'] ?? '' ) );
		$who  = '' !== $name ? $name . ( '' !== $city ? ' (' . $city . ')' : '' ) : ( '' !== $city ? 'a lead in ' . $city : 'a lead' );
		$from = trim( $sender_name );
		$lead_line = ( '' !== $from ? $from . ' forwarded you ' : 'You were forwarded ' ) . $who . '.';
		$note = trim( $note );
		return array(
			'title'   => 'Lead forwarded',
			'message' => ( $is_task ? 'Task: ' : '' ) . $lead_line . ( '' !== $note ? "\n\nNote: " . $note : '' ),
		);
	}

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_zl_get_lead_notes',        array( $this, 'ajax_get_lead_notes' ) );
		add_action( 'wp_ajax_zl_forward_note',          array( $this, 'ajax_forward_note' ) );
		add_action( 'wp_ajax_zl_get_forwards',          array( $this, 'ajax_get_forwards' ) );
		add_action( 'wp_ajax_zl_mark_forward_complete', array( $this, 'ajax_mark_forward_complete' ) );
		add_action( 'wp_ajax_zl_get_team_members',      array( $this, 'ajax_get_team_members' ) );

		add_action( 'zdz_register_alert_types', array( __CLASS__, 'register_alert_types' ) );

		// The sweep of dead searches. The interval is named first: wp_schedule_event() refuses one it does not know, without a
		// word.
		add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );

		add_action( 'zl_cleanup_stale_batches', array( $this, 'cleanup_stale_batches' ) );
		if ( ! wp_next_scheduled( 'zl_cleanup_stale_batches' ) ) {
			$scheduled = wp_schedule_event( time() + 300, 'fifteen_minutes', 'zl_cleanup_stale_batches' );
			if ( false === $scheduled ) {
				// once an hour is better than never
				$scheduled = wp_schedule_event( time() + 300, 'hourly', 'zl_cleanup_stale_batches' );
			}
			if ( false === $scheduled ) {
				if ( function_exists( 'do_action' ) ) {
					do_action( 'zdz_flow_disposition', 'leads_reaper', 'schedule_failed', array(
						'event' => 'zl_cleanup_stale_batches',
					) );
				}
				error_log( 'Zorderz Leads: the sweep of dead searches could not be scheduled, neither every fifteen minutes nor every hour.' );
			}
		}
	}

	public function add_cron_intervals( $schedules ) {
		if ( ! isset( $schedules['fifteen_minutes'] ) ) {
			$schedules['fifteen_minutes'] = array(
				'interval' => 900,
				'display'  => did_action( 'init' ) ? __( 'Every 15 minutes', 'zorderz' ) : 'Every 15 minutes', // no translation before init
			);
		}
		return $schedules;
	}

	// ═══════════════════════════════════════════════════════════════
	// A LEAD'S NOTES
	// ═══════════════════════════════════════════════════════════════

	/** A lead's notes, and whom it was forwarded to, are for the people who may see the lead: anyone else is refused here. */
	private static function must_see_lead( int $lead_id ): void {
		if ( ! ZL_Lead_Groups::may_see_lead( $lead_id, (int) get_current_user_id() ) ) {
			wp_send_json_error( __( 'That lead is not one you can open.', 'zorderz' ) );
		}
	}

	/** What the CRM's timeline says about a lead (asked at most every five minutes), and the notes kept here. */
	public function ajax_get_lead_notes() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$lead_id = (int) ( $_POST['lead_id'] ?? 0 );
		if ( ! $lead_id ) {
			wp_send_json_error( 'Missing lead_id' );
		}
		self::must_see_lead( $lead_id );

		global $wpdb;
		$lead = $wpdb->get_row( $wpdb->prepare(
			"SELECT nutshell_lead_id, nutshell_contact_id, contact_notes, salesperson_notes
			 FROM {$wpdb->prefix}zl_leads WHERE id = %d",
			$lead_id
		), ARRAY_A );

		if ( ! $lead ) {
			wp_send_json_error( 'Lead not found' );
		}

		$ns_lead_id = $lead['nutshell_lead_id'] ?? '';
		$notes      = array();
		$unread     = false;   // the CRM did not say: that is not "no notes"

		if ( ! empty( $ns_lead_id ) ) {
			$cache_key = 'zl_ns_notes_' . $ns_lead_id;
			$cached    = get_transient( $cache_key );

			if ( $cached !== false ) {
				$notes = $cached;
			} else {
				try {
					if ( class_exists( 'ZL_Nutshell' ) ) {
						$ns = new ZL_Nutshell();
						if ( method_exists( $ns, 'get_lead_timeline' ) ) {
							$timeline = $ns->get_lead_timeline( $ns_lead_id );
							if ( is_array( $timeline ) ) {
								foreach ( $timeline as $entry ) {
									$notes[] = array(
										'date'   => $entry['date'] ?? $entry['createdTime'] ?? '',
										'author' => $entry['author'] ?? $entry['user'] ?? '',
										'text'   => $entry['note'] ?? $entry['body'] ?? $entry['description'] ?? '',
										'type'   => $entry['type'] ?? 'note',
									);
								}
							}
						} elseif ( method_exists( $ns, 'get_lead' ) ) {
							$lead_data = $ns->get_lead( $ns_lead_id );
							if ( ! empty( $lead_data['notes'] ) ) {
								foreach ( (array) $lead_data['notes'] as $n ) {
									$notes[] = array(
										'date'   => $n['createdTime'] ?? '',
										'author' => '',
										'text'   => is_string( $n ) ? $n : ( $n['body'] ?? '' ),
										'type'   => 'note',
									);
								}
							}
						}
					}
				} catch ( \Throwable $e ) {
					$unread = true;
					error_log( 'Zorderz Leads: the notes of a lead could not be read from the CRM: ' . $e->getMessage() );
				}

				if ( ! $unread ) {
					set_transient( $cache_key, $notes, 300 );
				}
			}
		}

		$local_notes = array();
		if ( ! empty( $lead['contact_notes'] ) ) {
			$local_notes[] = array(
				'date'   => '',
				'author' => 'App',
				'text'   => $lead['contact_notes'],
				'type'   => 'local',
			);
		}
		if ( ! empty( $lead['salesperson_notes'] ) ) {
			$local_notes[] = array(
				'date'   => '',
				'author' => 'Ai summary',
				'text'   => $lead['salesperson_notes'],
				'type'   => 'local',
			);
		}

		wp_send_json_success( array(
			'notes'       => $notes,
			'local_notes' => $local_notes,
			'ns_lead_id'  => $ns_lead_id,
			'unread'      => $unread,
		) );
	}

	// ═══════════════════════════════════════════════════════════════
	// FORWARDING
	// ═══════════════════════════════════════════════════════════════

	/** Send a colleague a note, or a task, about a lead. It is saved first; then they are told. */
	public function ajax_forward_note() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$lead_id      = (int) ( $_POST['lead_id'] ?? 0 );
		$recipient_id = (int) ( $_POST['recipient_id'] ?? 0 );
		$note_text    = sanitize_textarea_field( wp_unslash( $_POST['note_text'] ?? '' ) );
		$is_task      = (int) ( $_POST['is_task'] ?? 0 );

		if ( ! $lead_id || ! $recipient_id ) {
			wp_send_json_error( 'Missing lead_id or recipient_id' );
		}
		self::must_see_lead( $lead_id );

		if ( empty( $note_text ) ) {
			wp_send_json_error( 'Note text is required' );
		}

		$sender_id = get_current_user_id();

		global $wpdb;
		$lead = $wpdb->get_row( $wpdb->prepare(
			"SELECT l.*, b.batch_tag
			 FROM {$wpdb->prefix}zl_leads l
			 LEFT JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			 WHERE l.id = %d",
			$lead_id
		), ARRAY_A );

		if ( ! $lead ) {
			wp_send_json_error( 'Lead not found' );
		}

		$batch_id = (int) ( $lead['batch_id'] ?? 0 );

		$inserted = $wpdb->insert(
			$wpdb->prefix . 'zl_lead_forwards',
			array(
				'lead_id'      => $lead_id,
				'batch_id'     => $batch_id,
				'sender_id'    => $sender_id,
				'recipient_id' => $recipient_id,
				'note_text'    => $note_text,
				'is_task'      => $is_task,
				'status'       => 'pending',
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
		// Not saved: nobody is told. (After a failed insert, insert_id is still that of the one before.)
		if ( false === $inserted ) {
			error_log( 'Zorderz Leads: lead forward for lead #' . $lead_id . ' was not saved (database error); nobody was told.' );
			wp_send_json_error( 'The forward could not be saved. Try again.' );
		}

		$forward_id = $wpdb->insert_id;
		function_exists( 'zl_usage' ) && zl_usage( 'lead_forwarded', $lead_id, array( 'uid' => (int) $sender_id ) );

		$recipient_name = '';
		$recipient_user = get_userdata( $recipient_id );
		if ( $recipient_user ) {
			$recipient_name = $recipient_user->display_name;
		}

		// Tell the person through the theme's Alert Router (send() is its one entry point). The forward was saved
		// above, so a failure here never fails it: only the notice is skipped, and the response says so.
		$told = array();
		// Only a real account: the router keeps a type's default channels for a user id it cannot find.
		if ( $recipient_user && class_exists( 'ZDZ_Alert_Router' ) && method_exists( 'ZDZ_Alert_Router', 'send' ) ) {
			try {
				$sender = get_userdata( $sender_id );
				$words  = self::forward_alert_words( $lead, $sender ? (string) $sender->display_name : '', $note_text, (bool) $is_task );
				$told   = (array) ZDZ_Alert_Router::send( self::ALERT_TYPE, (int) $recipient_id, $words['title'], $words['message'], array(
					// ids only: this is stored with the bell row and copied into the audit log.
					'sender_id'  => $sender_id,
					'plugin'     => 'leads',
					'source_id'  => (int) $forward_id,
					'lead_id'    => $lead_id,
					'batch_id'   => $batch_id,
					'forward_id' => (int) $forward_id,
					'is_task'    => (int) $is_task,
					'push_body'  => 'Open Leads to see it.',   // the push opens the home screen: no lead link exists
				) );
			} catch ( \Throwable $e ) {
				$told = array();
				error_log( 'Zorderz Leads: lead forward #' . (int) $forward_id . ' saved, but the notice failed (' . get_class( $e ) . ').' );
			}
		}

		// Audit log, for the sender: log_action( $user_id, $action_type, $detail, $app_id, $meta ). No customer name here.
		if ( class_exists( 'ZDZ_Admin_Dashboard' ) && method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			ZDZ_Admin_Dashboard::log_action(
				$sender_id,
				'lead_forward',
				sprintf( 'Forwarded lead #%d to %s', $lead_id, '' !== $recipient_name ? $recipient_name : 'user #' . $recipient_id ),
				'leads',
				array(
					'lead_id'      => $lead_id,
					'forward_id'   => (int) $forward_id,
					'recipient_id' => $recipient_id,
					'is_task'      => (int) $is_task,
					'notified_via' => $told,
				)
			);
		}

		wp_send_json_success( array(
			'forward_id'     => $forward_id,
			'recipient_name' => $recipient_name,
			'notified'       => ! empty( $told ),   // did the router reach them on any channel
		) );
	}

	/** To whom a lead was forwarded, the newest first. */
	public function ajax_get_forwards() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$lead_id = (int) ( $_POST['lead_id'] ?? 0 );
		if ( ! $lead_id ) {
			wp_send_json_error( 'Missing lead_id' );
		}
		self::must_see_lead( $lead_id );

		global $wpdb;
		$forwards = $wpdb->get_results( $wpdb->prepare(
			"SELECT f.*,
			        s.display_name AS sender_name,
			        r.display_name AS recipient_name
			 FROM {$wpdb->prefix}zl_lead_forwards f
			 LEFT JOIN {$wpdb->users} s ON s.ID = f.sender_id
			 LEFT JOIN {$wpdb->users} r ON r.ID = f.recipient_id
			 WHERE f.lead_id = %d
			 ORDER BY f.created_at DESC",
			$lead_id
		), ARRAY_A );

		wp_send_json_success( $forwards ?: array() );
	}

	/** A forwarded task is done. */
	public function ajax_mark_forward_complete() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$forward_id = (int) ( $_POST['forward_id'] ?? 0 );
		if ( ! $forward_id ) {
			wp_send_json_error( 'Missing forward_id' );
		}

		global $wpdb;
		// Whoever sent it or was sent it, or may see its lead.
		$fwd = $wpdb->get_row( $wpdb->prepare( "SELECT lead_id, sender_id, recipient_id, status FROM {$wpdb->prefix}zl_lead_forwards WHERE id = %d", $forward_id ), ARRAY_A );
		$me  = (int) get_current_user_id();
		if ( ! is_array( $fwd ) || ( ! in_array( $me, array( (int) $fwd['sender_id'], (int) $fwd['recipient_id'] ), true ) && ! ZL_Lead_Groups::may_see_lead( (int) $fwd['lead_id'], $me ) ) ) {
			wp_send_json_error( __( 'That forward is not one you can complete.', 'zorderz' ) );
		}
		$zl_was_open = 'completed' !== (string) $fwd['status'];
		$done = $wpdb->update(
			$wpdb->prefix . 'zl_lead_forwards',
			array(
				'status'       => 'completed',
				'completed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => $forward_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
		// Counted once, when this press finished a task that was not finished (completed_at changes on
		// every press, so the update alone always says a row changed).
		if ( $done && ! empty( $zl_was_open ) ) {
			function_exists( 'zl_usage' ) && zl_usage( 'forward_completed', $forward_id );
		}

		wp_send_json_success( array( 'completed' => true ) );
	}

	/** The colleagues a lead can be forwarded to: everybody with a role in the app but the person who asks. Kept for ten minutes. */
	public function ajax_get_team_members() {
		check_ajax_referer( 'zl_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( 'Unauthorized' );
		}

		$cache_key = 'zl_team_members';
		$cached    = get_transient( $cache_key );
		if ( $cached !== false ) {
			$current = get_current_user_id();
			$result  = array_filter( $cached, function( $m ) use ( $current ) {
				return (int) $m['id'] !== $current;
			} );
			wp_send_json_success( array_values( $result ) );
			return;
		}

		$team_roles = array( 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech', 'administrator' );
		$users    = get_users( array(
			'role__in' => $team_roles,
			'orderby'  => 'display_name',
			'order'    => 'ASC',
		) );

		$members = array();
		foreach ( $users as $u ) {
			$members[] = array(
				'id'   => $u->ID,
				'name' => $u->display_name,
				'role' => ! empty( $u->roles ) ? $u->roles[0] : '',
			);
		}

		set_transient( $cache_key, $members, 600 );

		$current = get_current_user_id();
		$result  = array_filter( $members, function( $m ) use ( $current ) {
			return (int) $m['id'] !== $current;
		} );

		wp_send_json_success( array_values( $result ) );
	}

	// ═══════════════════════════════════════════════════════════════
	// DEAD SEARCHES
	// ═══════════════════════════════════════════════════════════════

	/** Every search that still says it runs and has not been heard from for half an hour is closed out, with what it kept. */
	public function cleanup_stale_batches() {
		global $wpdb;

		// Both times are UTC (UTC_TIMESTAMP(), not NOW(), which is the database server's own).
		$stale = $wpdb->get_results(
			"SELECT id, created_by FROM {$wpdb->prefix}zl_batches
			 WHERE status IN ('generating', 'running')
			 AND (
			     (updated_at IS NOT NULL AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))
			     OR
			     (updated_at IS NULL AND created_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 MINUTE))
			 )",
			ARRAY_A
		);

		if ( empty( $stale ) ) {
			return;
		}

		foreach ( $stale as $row ) {
			$bid = (int) $row['id'];

			$has_recent_heartbeat = false;
			if ( class_exists( 'ZL_Progress' ) ) {
				$progress = ZL_Progress::get( $bid );
				if ( $progress && isset( $progress['updated_at'] ) ) {
					$last_beat = (int) $progress['updated_at'];
					if ( $last_beat && ( time() - $last_beat ) < 1800 ) {
						$has_recent_heartbeat = true;
					}
				}
			}

			if ( $has_recent_heartbeat ) {
				continue;
			}

			$wpdb->update(
				$wpdb->prefix . 'zl_batches',
				array(
					'status'        => 'failed',
					'error_message' => __( 'Nothing was heard from this search for half an hour, so it has been closed out. Run it again.', 'zorderz' ),
					'updated_at'    => current_time( 'mysql', true ),
				),
				array( 'id' => $bid ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);

			$transient_keys = array(
				"zl_batch_{$bid}_options",
				"zl_batch_{$bid}_candidates",
				"zl_batch_{$bid}_expanded_filter",
				"zl_batch_{$bid}_enrich_state",
				"zl_batch_{$bid}_relay_token",
			);
			foreach ( $transient_keys as $tk ) {
				delete_transient( $tk );
			}
			for ( $ci = 0; $ci < 50; $ci++ ) {
				$chunk_key = "zl_batch_{$bid}_cchunk_{$ci}";
				if ( get_transient( $chunk_key ) === false ) {
					break;
				}
				delete_transient( $chunk_key );
			}


			// Whoever ran it may start the next. The lock holds the search's number: another search's lock stays.
			$lock = 'zl_batch_lock_' . (int) ( $row['created_by'] ?? 0 );
			if ( (int) get_transient( $lock ) === $bid ) {
				delete_transient( $lock );
			}

			error_log( "Zorderz Leads: search #{$bid} closed out: nothing heard from it for half an hour." );
		}

	}

	// ═══════════════════════════════════════════════════════════════
	// WHO IS WHO
	// ═══════════════════════════════════════════════════════════════

	/**
	 * A user's salesperson code: the one on their profile (user meta zl_salesperson_code), else the salesperson whose code is
	 * their user name, whose name is in theirs, or whose code is their initials. '' when there is none.
	 */
	public static function resolve_salesperson_code( $user_id ) {
		$override = get_user_meta( $user_id, 'zl_salesperson_code', true );
		if ( ! empty( $override ) ) {
			return $override;
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}

		$salespeople = function_exists( 'zl_salespeople' ) ? zl_salespeople() : array();

		foreach ( $salespeople as $sp ) {
			if ( strtolower( $sp['code'] ?? '' ) === strtolower( $user->user_login ) ) {
				return $sp['code'];
			}
		}

		foreach ( $salespeople as $sp ) {
			if ( ! empty( $sp['name'] ) && stripos( $user->display_name, $sp['name'] ) !== false ) {
				return $sp['code'];
			}
		}

		$initials = get_user_meta( $user_id, 'zdz_salesperson_initials', true );
		if ( ! empty( $initials ) ) {
			foreach ( $salespeople as $sp ) {
				if ( strtoupper( $sp['code'] ?? '' ) === strtoupper( $initials ) ) {
					return $sp['code'];
				}
			}
		}


		return '';
	}

}
