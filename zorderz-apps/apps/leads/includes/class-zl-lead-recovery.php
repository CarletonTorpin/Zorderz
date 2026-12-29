<?php
/**
 * ZL_Lead_Recovery: a lead that never reached the CRM is made there by hand, with one press on its card.
 *
 * From the saved lead alone: nothing is asked of the billing system or the Ai, so neither can stand in the way.
 *
 *   never twice          a lead with a CRM number is done already. When an earlier attempt made the lead and its answer was
 *                        lost, that lead is found again and taken over (find_existing_lead_for_contact()).
 *   contacts are safe    the CRM is reached through ZL_Crm_Port, which has no way to change a contact: one that is there is used
 *                        as it is, and only a missing one is made.
 *
 * is_in_crm(), is_recoverable(), classify_error() and recover() need no WordPress, and are tested with a CRM of their own.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Lead_Recovery {

	/** How long, in seconds, one attempt keeps a second one of the same lead away. */
	const LOCK_TTL_SECONDS = 90;

	/** How many of a contact's leads are looked at for one that an earlier attempt made. */
	const DUP_SCAN_LIMIT = 15;

	// ─────────────────────────────────────────────────────────────────────────
	// WHAT DECIDES
	// ─────────────────────────────────────────────────────────────────────────

	/** Is this lead in the CRM already? */
	public static function is_in_crm( array $lead ): bool {
		return trim( (string) ( $lead['nutshell_lead_id'] ?? '' ) ) !== '';
	}

	/**
	 * May this lead be made in the CRM by hand ("Create now" on its card)? When it is not there, its search has ended and was
	 * no test, and it names somebody.
	 *
	 * A lead whose group's queue still has it (queued, being created) is not one to create by hand, nor one that was kept out
	 * of the CRM on purpose (skipped, not picked), nor a candidate of a search that nobody has filed yet.
	 *
	 * @param array $lead
	 * @param array $batch
	 * @return bool
	 */
	public static function is_recoverable( array $lead, array $batch ): bool {
		if ( self::is_in_crm( $lead ) ) {
			return false;
		}
		if ( (int) ( $batch['is_test'] ?? 0 ) === 1 ) {
			return false;
		}
		$state = (string) ( $lead['ns_state'] ?? '' );
		if ( 'dropped' === (string) ( $lead['contact_status'] ?? '' ) || in_array( $state, array( 'queued', 'creating', 'skipped', 'done' ), true ) ) {
			return false;
		}
		if ( 'failed' !== $state && (int) ( $batch['created_by'] ?? 0 ) > 0 && empty( $batch['filed_at'] ) ) {
			return false; // a search that waits to be picked and filed
		}
		$status   = (string) ( $batch['status'] ?? '' );
		$terminal = array( 'complete', 'completed', 'finalized', 'failed', 'no_matches' );
		if ( $status !== '' && ! in_array( $status, $terminal, true ) ) {
			return false;
		}
		$has_name    = trim( (string) ( $lead['first_name'] ?? '' ) . ( $lead['last_name'] ?? '' ) ) !== '';
		$has_contact = trim( (string) ( $lead['email'] ?? '' ) ) !== ''
			|| trim( (string) ( $lead['phone'] ?? '' ) ) !== '';
		return $has_name || $has_contact;
	}

	/**
	 * An error of the CRM as { retryable, label }: whether trying again can help, and a sentence for the person. A wrong key
	 * cannot be tried away; a slow or busy service can.
	 *
	 * @param string $message
	 * @return array{retryable:bool,label:string}
	 */
	public static function classify_error( $message ): array {
		$m = strtolower( (string) $message );

		$auth_markers = array( '401', 'authentication failed', 'unauthorized', 'invalid api key', 'api key', 'forbidden', '403' );
		foreach ( $auth_markers as $marker ) {
			if ( $marker !== '' && strpos( $m, $marker ) !== false ) {
				return array( 'retryable' => false, 'label' => 'The CRM did not accept the sign-in. An administrator can check it in the settings.' );
			}
		}

		$transient_markers = array( 'timeout', 'timed out', 'temporarily', 'rate limit', '429', '500', '502', '503', '504', 'gateway', 'connection', 'could not resolve host', 'http error', 'network' );
		foreach ( $transient_markers as $marker ) {
			if ( $marker !== '' && strpos( $m, $marker ) !== false ) {
				return array( 'retryable' => true, 'label' => 'Temporary CRM problem. You can try again.' );
			}
		}

		// Anything else: more often a short trouble than a refusal, and trying again never makes a second lead.
		return array( 'retryable' => true, 'label' => 'Could not reach the CRM. You can try again.' );
	}

	/**
	 * Make the lead in the CRM, or find it there. Never throws; what it returns is written down by the caller:
	 *   {
	 *     ok                  bool
	 *     action              'already' | 'adopted' | 'created' | 'created_with_contact' | 'error'
	 *     nutshell_lead_id    string   (set when ok)
	 *     nutshell_contact_id string   (set when a contact was resolved/created)
	 *     contact_created     bool
	 *     error               string   (set when !ok)
	 *     retryable           bool     (set when !ok)
	 *     label               string   (human summary)
	 *   }
	 *
	 * @param array        $lead
	 * @param array        $batch
	 * @param ZL_Crm_Port  $crm
	 * @return array
	 */
	public static function recover( array $lead, array $batch, ZL_Crm_Port $crm ): array {
		$result = array(
			'ok'                  => false,
			'action'              => 'error',
			'nutshell_lead_id'    => '',
			'nutshell_contact_id' => (string) ( $lead['nutshell_contact_id'] ?? '' ),
			'contact_created'     => false,
			'error'               => '',
			'retryable'           => false,
			'label'               => '',
		);

		if ( self::is_in_crm( $lead ) ) {
			$result['ok']               = true;
			$result['action']           = 'already';
			$result['nutshell_lead_id'] = (string) $lead['nutshell_lead_id'];
			$result['label']            = 'This lead is already in the CRM.';
			return $result;
		}

		$batch_tag = (string) ( $batch['batch_tag'] ?? '' );
		$email     = trim( (string) ( $lead['email'] ?? '' ) );

		try {
			$contact_id = null;

			$existing_cid = (int) ( $lead['nutshell_contact_id'] ?? 0 );
			if ( $existing_cid > 0 ) {
				// Is the contact it was joined to still there? If not, it is looked for by email.
				$existing = $crm->get_contact( $existing_cid );
				if ( is_array( $existing ) ) {
					$contact_id = $existing_cid;
				}
			}

			if ( $contact_id === null && $email !== '' ) {
				$contact_id = $crm->find_contact_id_by_email( $email );
			}

			$contact_created = false;
			if ( $contact_id === null ) {
				$contact_id      = $crm->create_contact( $lead );
				$contact_created = ( $contact_id !== null );
			}

			if ( $contact_id === null ) {
				$result['error']     = 'Could not resolve or create the CRM contact.';
				$result['retryable'] = true;
				$result['label']     = 'Could not reach the CRM. You can try again.';
				return $result;
			}

			$result['nutshell_contact_id'] = (string) $contact_id;
			$result['contact_created']     = $contact_created;

			// Did an earlier attempt make it?
			$adopted = $crm->find_existing_lead_for_contact( (int) $contact_id, $batch_tag, self::DUP_SCAN_LIMIT );
			if ( $adopted !== null ) {
				$result['ok']               = true;
				$result['action']           = 'adopted';
				$result['nutshell_lead_id'] = (string) $adopted;
				$result['label']            = 'It was in the CRM already, and is joined to this lead again.';
				return $result;
			}

			$lead_id = $crm->create_lead( $lead, (int) $contact_id, $batch_tag );
			if ( $lead_id === null ) {
				$result['error']     = 'The CRM did not return a lead id.';
				$result['retryable'] = true;
				$result['label']     = 'Could not reach the CRM. You can try again.';
				return $result;
			}

			$result['ok']               = true;
			$result['action']           = $contact_created ? 'created_with_contact' : 'created';
			$result['nutshell_lead_id'] = (string) $lead_id;
			$result['label']            = 'Created in the CRM.';
			return $result;

		} catch ( \Throwable $e ) {
			$class               = self::classify_error( $e->getMessage() );
			$result['action']    = 'error';
			$result['error']     = $e->getMessage();
			$result['retryable'] = $class['retryable'];
			$result['label']     = $class['label'];
			return $result;
		}
	}

	// ─────────────────────────────────────────────────────────────────────────
	// THE PRESS
	// ─────────────────────────────────────────────────────────────────────────

	public static function init(): void {
		add_action( 'wp_ajax_zl_retry_lead', array( __CLASS__, 'ajax_retry_lead' ) );
	}

	/** "Create now" on a lead's card: for whoever may work the lead, one attempt at a time. */
	public static function ajax_retry_lead(): void {
		@set_time_limit( 120 );
		check_ajax_referer( 'zl_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'zdz_access_app' ) ) {
			wp_send_json_error( array( 'label' => 'Unauthorized' ) );
		}

		$lead_id = (int) ( $_POST['lead_id'] ?? 0 );
		if ( $lead_id <= 0 ) {
			wp_send_json_error( array( 'label' => 'Missing lead id.' ) );
		}

		if ( class_exists( 'ZL_Lead_Assignment' )
			&& method_exists( 'ZL_Lead_Assignment', 'current_user_can_act_on_lead' )
			&& ! ZL_Lead_Assignment::current_user_can_act_on_lead( $lead_id ) ) {
			wp_send_json_error( array( 'label' => 'You can only recover leads assigned to you.' ) );
		}

		$lock_key = 'zl_retry_lock_' . $lead_id;
		if ( get_transient( $lock_key ) ) {
			wp_send_json_error( array( 'label' => 'A retry for this lead is already in progress.', 'in_progress' => true ) );
		}
		set_transient( $lock_key, 1, self::LOCK_TTL_SECONDS );

		global $wpdb;
		$claimed = false;
		$from    = '';
		try {
			// Read after the lock, so that a number another request has just written is seen.
			$lead = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}zl_leads WHERE id = %d",
				$lead_id
			), ARRAY_A );

			if ( ! is_array( $lead ) ) {
				delete_transient( $lock_key );
				wp_send_json_error( array( 'label' => 'Lead not found.' ) );
			}

			$batch = $wpdb->get_row( $wpdb->prepare(
				"SELECT * FROM {$wpdb->prefix}zl_batches WHERE id = %d",
				(int) $lead['batch_id']
			), ARRAY_A );
			if ( ! is_array( $batch ) ) {
				$batch = array();
			}

			if ( self::is_in_crm( $lead ) ) {
				delete_transient( $lock_key );
				wp_send_json_success( array(
					'ok'               => true,
					'action'           => 'already',
					'nutshell_lead_id' => (string) $lead['nutshell_lead_id'],
					'label'            => 'This lead is already in the CRM.',
					'lead_id'          => $lead_id,
				) );
			}

			$port = self::build_crm_port();
			if ( ! $port instanceof ZL_Crm_Port ) {
				delete_transient( $lock_key );
				wp_send_json_error( array( 'label' => 'No CRM is set up. An administrator can connect one in the settings.' ) );
			}

			// The same claim every other way of creating a lead takes, so two of them never create it at once.
			$from = self::is_recoverable( $lead, $batch ) ? ZL_Lead_Groups::claim_by_hand( $lead_id ) : null;
			if ( null === $from ) {
				delete_transient( $lock_key );
				wp_send_json_error( array( 'label' => __( 'This lead is not waiting to be created in the CRM.', 'zorderz' ) ) );
			}
			$claimed = true;

			$res = self::recover( $lead, $batch, $port );

			// Persist the outcome. Only WRITE-BACK ids; never touch counts. A lead of a group gets its brief and its event too.
			$ns_lead_id = ! empty( $res['ok'] ) ? (string) $res['nutshell_lead_id'] : '';
			if ( '' !== (string) $res['nutshell_contact_id'] && '' === (string) ( $lead['nutshell_contact_id'] ?? '' ) ) {
				$wpdb->update( $wpdb->prefix . 'zl_leads', array( 'nutshell_contact_id' => (string) $res['nutshell_contact_id'] ), array( 'id' => $lead_id ), array( '%s' ), array( '%d' ) );
			}
			ZL_Lead_Groups::by_hand_done( $lead, $batch, $ns_lead_id, $from );
			$claimed = false;
			if ( '' !== $ns_lead_id ) {

				ZL_Dashboard::audit( "Recovered lead #{$lead_id} → CRM lead {$res['nutshell_lead_id']} ({$res['action']})", 0, array( 'lead_id' => (int) $lead_id ) );
			}

			if ( function_exists( 'zl_log_disposition' ) ) {
				zl_log_disposition( 'lead_recovery_' . ( ! empty( $res['ok'] ) ? $res['action'] : 'error' ), array(
					'batch_id'  => (int) ( $lead['batch_id'] ?? 0 ),
					'lead_id'   => $lead_id,
					'ok'        => (bool) $res['ok'],
					'retryable' => (bool) ( $res['retryable'] ?? false ),
				) );
			}

			delete_transient( $lock_key );

			$res['lead_id'] = $lead_id;
			if ( ! empty( $res['ok'] ) ) {
				wp_send_json_success( $res );
			}
			wp_send_json_error( $res );

		} catch ( \Throwable $e ) {
			delete_transient( $lock_key );
			if ( $claimed ) {
				ZL_Lead_Groups::by_hand_done( $lead, $batch, '', (string) $from );
			}
			$class = self::classify_error( $e->getMessage() );
			wp_send_json_error( array(
				'ok'        => false,
				'action'    => 'error',
				'error'     => $e->getMessage(),
				'retryable' => $class['retryable'],
				'label'     => $class['label'],
				'lead_id'   => $lead_id,
			) );
		}
	}

	/** The CRM alone, with the platform's own sign-in: a billing system that cannot be reached is not in the way. */
	private static function build_crm_port(): ?ZL_Crm_Port {
		if ( ! class_exists( 'ZL_Nutshell' ) || ! class_exists( 'ZL_Nutshell_Crm_Port' ) ) {
			return null;
		}
		return new ZL_Nutshell_Crm_Port( new ZL_Nutshell() );
	}
}
