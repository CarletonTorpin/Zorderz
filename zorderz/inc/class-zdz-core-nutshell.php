<?php
/**
 * Shared Nutshell CRM JSON-RPC 2.0 Client
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZDZ_Core_Nutshell {

	private string $email;
	private string $api_key;
	private string $endpoint = 'https://app.nutshell.com/api/v1/json';

	public function __construct() {
		if ( class_exists( 'ZDZ_Core_Settings' ) ) {
			$this->email   = ZDZ_Core_Settings::get_ns_email();
			$this->api_key = ZDZ_Core_Settings::get_ns_api_key();
		}
	}

	/**
	 * One call: its result, or null for whatever went wrong. Who has to know what went wrong uses rpc_outcome().
	 *
	 * A failure is logged by the call's name and a code, never by its words: a refusal can repeat what was sent, a customer's
	 * name and address included.
	 */
	public function rpc_call( string $method, array $params = [] ) {
		$payload = [
			'jsonrpc' => '2.0',
			'method'  => $method,
			'params'  => $params,
			'id'      => uniqid( 'ns_', true ),
		];

		$response = wp_remote_post( $this->endpoint, [
			'headers' => [
				'Authorization' => 'Basic ' . base64_encode( $this->email . ':' . $this->api_key ),
				'Content-Type'  => 'application/json',
			],
			'body'    => wp_json_encode( $payload ),
			'timeout' => 30,
		]);

		if ( is_wp_error( $response ) ) {
			error_log( 'Nutshell RPC Error: ' . self::word( $method ) . ' got no answer (' . self::word( $response->get_error_code() ) . ')' );
			return null;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( isset( $body['error'] ) ) {
			$code = is_array( $body['error'] ) ? ( $body['error']['code'] ?? null ) : null;
			error_log( 'Nutshell API Error: ' . self::word( $method ) . ' was refused (code ' . ( is_numeric( $code ) ? (int) $code : 'none' ) . ', HTTP ' . (int) wp_remote_retrieve_response_code( $response ) . ')' );
			return null;
		}

		return $body['result'] ?? null;
	}

	/** The name of a call, or WordPress' own code for a failed request, as a log line may hold it: one word, or "unknown". */
	private static function word( $v ): string {
		$v = is_scalar( $v ) ? (string) $v : '';
		return 1 === preg_match( '/\A[A-Za-z0-9_.-]{1,40}\z/', $v ) ? $v : 'unknown';
	}

	public function find_contacts( array $query ) {
		return $this->rpc_call( 'findContacts', $query );
	}

	public function create_lead( array $lead_data ) {
		return $this->rpc_call( 'newLead', $lead_data );
	}

	public function create_contact( array $contact_data ) {
		return $this->rpc_call( 'newContact', $contact_data );
	}

	public function add_note( array $note_data ) {
		return $this->rpc_call( 'newNote', $note_data );
	}

	public function get_activities( array $query ) {
		return $this->rpc_call( 'findActivities', $query );
	}

	/**
	 * Find leads with optional query filters.
	 *
	 * @param array $query Query parameters (status, limit, orderBy, etc.)
	 * @return array|null Array of lead stubs or null on error.
	 */
	public function find_leads( array $query = [] ) {
		return $this->rpc_call( 'findLeads', $query );
	}

	/**
	 * Get a single lead by ID.
	 *
	 * @param int $lead_id Nutshell lead ID.
	 * @param string $rev Lead revision ('REV_NEWEST' typically).
	 * @return array|null Lead data or null on error.
	 */
	public function get_lead( int $lead_id, string $rev = '0' ) {
		return $this->rpc_call( 'getLead', [ 'leadId' => $lead_id, 'rev' => $rev ] );
	}

	/**
	 * Close a lead by setting its OUTCOME (never its status) and verify by re-reading.
	 *
	 * Nutshell refuses a bare `editLead {status}` with an HTTP 400 ("Lead status can
	 * only be set to 0 (for reopening)") on a lead in ANY state — it rejects the *shape*
	 * of the write, not a state fact. The correct close is to set an `outcomeId`; the
	 * outcome's TYPE then drives the resulting status. Because a write can silently
	 * fail, the ONLY basis for "closed" here is a re-read: status != 0 (0 = OPEN).
	 *
	 * Shared by surveys and jobs. When $note is given it is written BEFORE the verifying
	 * re-read, as a best-effort attempt record; a caller that must gate its note on the
	 * verified result should pass '' and add the note itself once `closed` is true.
	 *
	 * @param int    $crm_lead_id Nutshell lead id.
	 * @param int    $outcome_id  The outcome to set (see resolve_won_outcome()).
	 * @param string $note        Optional CRM note body written on the close attempt.
	 * @return array{closed:bool,verified:bool,status:int}
	 */
	public function close_lead_by_outcome( int $crm_lead_id, int $outcome_id, string $note = '' ): array {
		$out = [ 'closed' => false, 'verified' => false, 'status' => 0 ];
		if ( $crm_lead_id < 1 || $outcome_id < 1 ) {
			return $out;
		}

		// The CRM wants the current rev on an edit.
		$rev = $this->lead_rev( $crm_lead_id );
		$this->rpc_call( 'editLead', [
			'leadId' => $crm_lead_id,
			'rev'    => $rev,
			'lead'   => [ 'outcomeId' => $outcome_id ], // outcomeId ONLY — never status.
		] );

		if ( '' !== $note ) {
			$this->add_note( [
				'entity' => [ 'entityType' => 'leads', 'id' => $crm_lead_id ],
				'note'   => [ 'body' => $note ],
			] );
		}

		// VERIFY: re-read the lead. status != 0 (0 = OPEN) is the only basis for closed.
		$status          = $this->lead_status_int( $crm_lead_id );
		$out['verified'] = ( null !== $status );
		$out['status']   = (int) $status;
		$out['closed']   = ( null !== $status && 0 !== (int) $status );
		return $out;
	}

	/**
	 * Resolve the CRM outcome that means "closed as a sale / satisfied", or null (refuse).
	 *
	 * Deliberately conservative — NO "any outcome" fallback (unlike a lost/cancelled
	 * close, where any non-won outcome is acceptable): filing a satisfied customer under
	 * an arbitrary outcome could mark them Lost, and a lead left open is recoverable
	 * while a wrong disposition is not. Resolution order:
	 *   1. a pinned name via the `zsv_won_outcome_name` / `zdz_won_outcome_name` filter
	 *      (the business's own word for a sale);
	 *   2. an outcome whose TYPE is 'won';
	 *   3. an outcome whose label reads like a sale (won|sold|complete|satisfied) AND
	 *      NOT like a loss (lost|cancel|no sale|dead) — the negative guard rejects a
	 *      label such as "Complete - lost to competitor";
	 *   4. nothing matched → REFUSE: log the account's actual outcomes and return null so
	 *      the caller leaves the lead OPEN.
	 *
	 * The resolution AND its negative are transient-cached per account so a misconfigured
	 * account does not re-list outcomes for every lead inside a budgeted sweep.
	 *
	 * @return array{id:int,name:string}|null
	 */
	public function resolve_won_outcome(): ?array {
		$prefer = (string) apply_filters( 'zdz_won_outcome_name', '' );
		$prefer = (string) apply_filters( 'zsv_won_outcome_name', $prefer );
		$prefer = strtolower( trim( $prefer ) );

		$cache_key = 'zdz_ns_won_outcome_' . md5( ( $this->email ?? '' ) . '|' . $prefer );
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			// A cached negative is stored as ['none'=>true]; a hit as ['id'=>..,'name'=>..].
			return empty( $cached['none'] ) ? [ 'id' => (int) $cached['id'], 'name' => (string) $cached['name'] ] : null;
		}

		$list = $this->rpc_call( 'findLead_Outcomes', [] );
		if ( ! is_array( $list ) || empty( $list ) ) {
			$list = $this->rpc_call( 'findLead_Outcomes', [ 'limit' => 250 ] );
		}

		$pinned  = null;
		$typed   = null;
		$labeled = null;
		$seen    = [];

		if ( is_array( $list ) ) {
			foreach ( $list as $o ) {
				if ( ! is_array( $o ) ) {
					continue;
				}
				$id = (int) ( $o['id'] ?? 0 );
				if ( $id <= 0 ) {
					continue;
				}
				$label    = (string) ( $o['description'] ?? ( $o['name'] ?? '' ) );
				$type_raw = $o['type'] ?? '';
				if ( is_array( $type_raw ) ) {
					$type_raw = $type_raw['name'] ?? ( $type_raw['id'] ?? '' );
				}
				$type   = strtolower( trim( (string) $type_raw ) );
				$low    = strtolower( $label );
				$seen[] = [ 'id' => $id, 'label' => $label, 'type' => $type ];

				// 1. pinned name (exact, then contains).
				if ( null === $pinned && '' !== $prefer && ( $low === $prefer || false !== strpos( $low, $prefer ) ) ) {
					$pinned = [ 'id' => $id, 'name' => $label ];
				}
				// 2. type: won.
				if ( null === $typed && 'won' === $type ) {
					$typed = [ 'id' => $id, 'name' => $label ];
				}
				// 3. label reads like a sale AND NOT like a loss (the negative guard).
				if ( null === $labeled
					&& preg_match( '/\b(won|sold|complete|satisfied)\b/i', $label )
					&& ! preg_match( '/\b(lost|cancel|no\s*sale|dead)\b/i', $label ) ) {
					$labeled = [ 'id' => $id, 'name' => $label ];
				}
			}
		}

		$resolved = $pinned ?? $typed ?? $labeled;

		if ( null === $resolved ) {
			// REFUSE — leave the lead open. Log the account's actual outcomes so an
			// operator can pin one (outcome labels are CRM config, not customer PII).
			error_log( 'ZDZ_Core_Nutshell::resolve_won_outcome refused — no won-type outcome. Account outcomes: ' . wp_json_encode( $seen ) );
			set_transient( $cache_key, [ 'none' => true ], 10 * MINUTE_IN_SECONDS );
			return null;
		}

		set_transient( $cache_key, $resolved, 10 * MINUTE_IN_SECONDS );
		return $resolved;
	}

	/** Read a lead's numeric status; 0 = OPEN, non-zero = a closed disposition; null if unreadable. */
	private function lead_status_int( int $lead_id ): ?int {
		$lead = $this->get_lead( $lead_id, 'REV_NEWEST' );
		if ( ! is_array( $lead ) || ! isset( $lead['status'] ) ) {
			return null;
		}
		if ( is_numeric( $lead['status'] ) ) {
			return (int) $lead['status'];
		}
		if ( is_array( $lead['status'] ) && isset( $lead['status']['id'] ) ) {
			return (int) $lead['status']['id'];
		}
		return null;
	}

	/** Pull a fresh lead rev string (the CRM wants the current rev on edit). */
	private function lead_rev( int $lead_id ): string {
		$lead = $this->get_lead( $lead_id, 'REV_NEWEST' );
		if ( is_array( $lead ) && isset( $lead['rev'] ) ) {
			return (string) $lead['rev'];
		}
		return 'REV_NEWEST';
	}

	/**
	 * Check whether Nutshell credentials are configured.
	 *
	 * @return bool
	 */
	public function is_configured(): bool {
		return ! empty( $this->email ) && ! empty( $this->api_key );
	}

	/* ─────────────────────────── strict reads (budgeted callers) ───────────────────────────
	 *
	 * rpc_call() answers null for a transport failure, an HTTP error and a CRM error alike. A caller that keeps a copy of
	 * the CRM page by page (the analytics app's stored-data ledger) must tell them apart: a lead the CRM says it cannot
	 * read is skipped, a CRM that is down stops the pass. These calls throw, and only ever READ.
	 */

	/** Seconds the next strict call may take (a caller with a time budget sets it); null = 30. */
	public $request_timeout = null;

	/** The CRM methods the strict road may call: reads only. */
	const READ_METHODS = array( 'findLeads', 'getLead', 'findContacts', 'getContact', 'findAccounts', 'getAccount', 'findActivities', 'findTimeline' );

	/**
	 * One read, strict. Returns the result; throws RuntimeException on a transport failure or HTTP error, and on a CRM
	 * error with a message that starts "CRM RPC error" (the CRM answered: this record cannot be read).
	 */
	public function rpc_strict( string $method, array $params = array() ) {
		if ( ! in_array( $method, self::READ_METHODS, true ) ) {
			throw new RuntimeException( 'Only CRM reads are made here.' );
		}
		if ( ! $this->is_configured() ) {
			throw new RuntimeException( 'The CRM is not connected.' );
		}
		$response = wp_remote_post( $this->endpoint, array(
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( $this->email . ':' . $this->api_key ),
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( array(
				'jsonrpc' => '2.0',
				'method'  => $method,
				'params'  => empty( $params ) ? new \stdClass() : $params,
				'id'      => uniqid( 'ns_', true ),
			) ),
			'timeout' => null !== $this->request_timeout ? max( 3, (int) $this->request_timeout ) : 30,
		) );
		if ( is_wp_error( $response ) ) {
			throw new RuntimeException( 'CRM read failed: ' . esc_html( $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			throw new RuntimeException( 'CRM read failed (HTTP ' . (int) $code . ') calling ' . esc_html( $method ) );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			throw new RuntimeException( 'CRM read failed: the answer was not readable.' );
		}
		if ( isset( $body['error'] ) ) {
			$msg = is_array( $body['error'] ) ? (string) ( $body['error']['message'] ?? '' ) : (string) $body['error'];
			throw new RuntimeException( 'CRM RPC error calling ' . esc_html( $method ) . ( '' !== $msg ? ': ' . esc_html( substr( $msg, 0, 200 ) ) : '' ) );
		}
		return $body['result'] ?? null;
	}

	/**
	 * One page of FULL lead objects (stub responses off): full objects carry createdTime, closedTime, sources, channels,
	 * assignee and (on most accounts) notes; a stub carries none of them. findLeads has no created-date filter, so a
	 * reader orders by id or createdTime and stops paging instead.
	 *
	 * @param array  $query     e.g. array( 'filter' => 2 ) (every lead), array( 'status' => 0 ) (open)
	 * @param int    $page      1-based
	 * @param int    $limit     1-100
	 * @param string $order_by  'id' | 'createdTime'
	 * @param string $direction 'ASC' | 'DESC'
	 * @return array lead objects (possibly empty)
	 */
	public function find_leads_page( array $query, int $page = 1, int $limit = 100, string $order_by = 'id', string $direction = 'ASC' ): array {
		$res = $this->rpc_strict( 'findLeads', array(
			'query'          => empty( $query ) ? new \stdClass() : $query,
			'orderBy'        => in_array( $order_by, array( 'id', 'createdTime' ), true ) ? $order_by : 'id',
			'orderDirection' => 'DESC' === strtoupper( $direction ) ? 'DESC' : 'ASC',
			'limit'          => max( 1, min( 100, $limit ) ),
			'page'           => max( 1, $page ),
			'stubResponses'  => false,
		) );
		return is_array( $res ) ? array_values( $res ) : array();
	}

	/**
	 * One lead in full (its notes included), strict: the lead, or null when the CRM returned nothing. Throws as
	 * rpc_strict() does ("CRM RPC error" when the CRM answered that it cannot read this lead).
	 */
	public function read_lead( int $lead_id ) {
		if ( $lead_id <= 0 ) {
			return null;
		}
		$res = $this->rpc_strict( 'getLead', array( 'leadId' => $lead_id ) );
		return is_array( $res ) ? $res : null;
	}

	/* ─────────────────────────── a call that keeps its outcome ───────────────────────────
	 *
	 * Whoever must never do the same thing twice (one lead for one estimate) has to know whether the CRM may have done what
	 * it was asked. rpc_call() answers null for a refusal, a server error and a lost answer alike.
	 */

	/**
	 * One call, a read or a write, that says how it ended. Nothing is logged here: a refusal can repeat what was sent, a
	 * customer's address included.
	 *
	 * @return array{ok:bool, result:mixed, code:int, error:string}
	 *   ok      the CRM answered with a result
	 *   result  that result, else null
	 *   code    the HTTP status of its answer; 0 when none was read (not connected, no connection, a timeout)
	 *   error   the CRM's own words when it refused; '' when it gave none, and then only the status says anything
	 */
	public function rpc_outcome( string $method, array $params = array(), int $timeout = 30 ): array {
		$out = array( 'ok' => false, 'result' => null, 'code' => 0, 'error' => '' );
		if ( ! $this->is_configured() ) {
			return $out;
		}
		$response = $this->post( array(
			'jsonrpc' => '2.0',
			'method'  => $method,
			'params'  => empty( $params ) ? new \stdClass() : $params,
			'id'      => uniqid( 'ns_', true ),
		), max( 3, $timeout ) );
		if ( is_wp_error( $response ) || ! is_array( $response ) ) {
			return $out;
		}
		$out['code'] = (int) wp_remote_retrieve_response_code( $response );
		$body        = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$body        = is_array( $body ) ? $body : array();
		if ( isset( $body['error'] ) ) {
			$said         = is_array( $body['error'] ) ? ( $body['error']['message'] ?? '' ) : $body['error'];
			$out['error'] = is_scalar( $said ) ? trim( (string) $said ) : '';
			return $out;
		}
		$out['result'] = $body['result'] ?? null;
		$out['ok']     = $out['code'] >= 200 && $out['code'] < 300 && null !== $out['result'];
		return $out;
	}

	/** The request itself: WordPress's answer, or a WP_Error. */
	protected function post( array $payload, int $timeout ) {
		return wp_remote_post( $this->endpoint, array(
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( $this->email . ':' . $this->api_key ),
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $payload ),
			'timeout' => $timeout,
		) );
	}
}