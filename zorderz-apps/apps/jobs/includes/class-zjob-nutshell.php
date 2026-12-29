<?php
/**
 * Zorderz Jobs — Nutshell CRM adapter (the default ZJOB_CRM_Provider backend).
 *
 * Creates a SEPARATE CHILD LEAD for the specialist, owned by them, linked back to
 * the parent customer lead, moved into a pipeline stage when the business names one for
 * that kind of job, with notes on both leads. Every step is independently failure-tolerant: any single call may fail
 * without losing the app-side record (the app owns assignment; the CRM is the
 * mirror). This class writes ONLY to the CRM; it NEVER touches the customer's
 * billing document (the internal work split must not appear on the invoice).
 *
 * All wire calls go through the theme's shared ZDZ_Core_Nutshell client (one
 * credential authority — no private key copies here). The app itself calls ZJOB_CRM.
 *
 * THE NAMES IN THE BUSINESS'S CRM ACCOUNT are its own (ZJOB_Rules::crm(); the Jobs settings,
 * or an Identity Pack's mappings.yml `jobs.crm`): the tag put on a child lead when it is
 * closed, the outcome it is closed with, and the stage each kind of job starts in.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zjob-rules.php';

class ZJOB_Nutshell {

	/**
	 * A child lead is INTERNAL WORK, never a sale, so it is closed via a NOT-WON
	 * outcome. CRM lead status ints: 0 open, 1 won, 2 lost, 3 cancelled.
	 */
	const NS_STATUS_CANCELLED = 3;

	/** Is the shared CRM client available and configured? */
	public static function available(): bool {
		return class_exists( 'ZDZ_Core_Nutshell' ) && ( new ZDZ_Core_Nutshell() )->is_configured();
	}

	/**
	 * The tag that keeps internal work out of sales reports. Empty: no tag.
	 */
	private static function internal_tag(): string {
		return (string) apply_filters( 'zdz_job_internal_tag', ZJOB_Rules::crm()['tag'] );
	}

	/**
	 * The pipeline stage a child lead of this kind of job starts in: the business's own
	 * name for it, or '' to leave the stage alone (the lead is still created, assigned
	 * and noted).
	 */
	private static function pipeline_for_component( string $component ): string {
		/** Filterable: (string $stage_name, string $component). */
		return (string) apply_filters( 'zdz_job_child_stage_name', (string) ( ZJOB_Rules::crm()['stages'][ $component ] ?? '' ), $component );
	}

	/**
	 * Create the specialist's child lead for a job.
	 *
	 * @param array $job A wp_zdz_jobs row (assoc).
	 * @return array{ok:bool,child_lead_id:int,steps:array<string,bool>,error:string}
	 */
	public static function create_child_lead( array $job ): array {
		$result = [ 'ok' => false, 'child_lead_id' => 0, 'steps' => [], 'error' => '' ];

		if ( ! self::available() ) {
			$result['error'] = 'crm_unconfigured';
			return $result;
		}
		$ns = new ZDZ_Core_Nutshell();

		$assignee_id = (int) ( $job['assigned_user_id'] ?? 0 );
		$contact_id  = (int) ( $job['crm_contact_id'] ?? 0 );
		$parent_lead = (int) ( $job['parent_lead_id'] ?? 0 );
		$component   = (string) ( $job['component'] ?? '' );
		$brand       = trim( (string) ( $job['brand'] ?? '' ) );
		$qty         = ZJOB_Jobs::count_of( $job['qty'] ?? 0 );
		$notes       = trim( (string) ( $job['notes'] ?? '' ) );
		$customer    = trim( (string) ( $job['customer_name'] ?? '' ) );
		$comp_label  = function_exists( 'zjob_component_label' ) ? zjob_component_label( $component ) : ucfirst( $component );

		if ( $contact_id <= 0 && $parent_lead > 0 ) {
			$contact_id = self::contact_id_from_lead( $ns, $parent_lead );
		}

		// 1) A CONCISE lead description. newLead HARD-REJECTS a description over 100
		//    characters, so keep it short; ALL detail goes in the note at step 4.
		$desc = $comp_label;
		if ( $customer !== '' ) { $desc .= ' - ' . $customer; }
		if ( $qty > 1 )         { $desc .= ' x' . $qty; }
		$desc .= ' [handoff]';
		$description = function_exists( 'mb_substr' ) ? mb_substr( $desc, 0, 100 ) : substr( $desc, 0, 100 );

		// 2) newLead — a separate lead for the specialist's component.
		$lead_payload = [ 'lead' => [ 'description' => $description ] ];
		if ( $contact_id > 0 ) {
			$lead_payload['lead']['contacts'] = [ [ 'id' => $contact_id, 'entityType' => 'Contacts' ] ];
		}
		$created       = $ns->create_lead( $lead_payload );
		$child_lead_id = self::extract_lead_id( $created );
		$result['steps']['newLead'] = ( $child_lead_id > 0 );
		if ( $child_lead_id <= 0 ) {
			$result['error'] = 'newlead_failed';
			error_log( sprintf(
				'Zorderz Jobs: newLead failed (desc_len=%d). The answer held no lead number (%s).',
				strlen( $description ),
				is_wp_error( $created ) ? $created->get_error_code() : gettype( $created )
			) );
			return $result;
		}
		$result['child_lead_id'] = $child_lead_id;

		$assignee_ns_id = self::resolve_crm_user_id( $ns, $assignee_id );

		// 3a) Owner -> the specialist (best-effort; the note documents it regardless).
		if ( $assignee_ns_id > 0 ) {
			$rev   = self::lead_rev( $ns, $child_lead_id );
			$owned = $ns->rpc_call( 'editLead', [
				'leadId' => $child_lead_id,
				'rev'    => $rev,
				'lead'   => [ 'assignee' => [ 'entityType' => 'Users', 'id' => $assignee_ns_id ] ],
			] );
			$result['steps']['assign'] = ( null !== $owned );
		}

		// 3b) Stage -> the one the business names for this kind of job; none, and the lead stays where it is.
		$stage_name = self::pipeline_for_component( $component );
		if ( '' !== $stage_name ) {
			$milestone_id = self::milestone_id_by_name( $ns, $stage_name );
			if ( $milestone_id > 0 ) {
				$rev    = self::lead_rev( $ns, $child_lead_id );
				$staged = $ns->rpc_call( 'editLead', [
					'leadId' => $child_lead_id,
					'rev'    => $rev,
					'lead'   => [ 'milestoneId' => $milestone_id ],
				] );
				$result['steps']['stage'] = ( null !== $staged );
			}
		}

		// 4) newNote — full provenance + all detail on the child lead.
		$note_lines = [ sprintf( '%s handoff assigned to %s.', $comp_label, self::user_label( $assignee_id ) ) ];
		if ( $customer !== '' )  { $note_lines[] = 'Customer: ' . $customer; }
		if ( $qty > 0 )          { $note_lines[] = 'Qty: ' . $qty; }
		if ( $brand !== '' )     { $note_lines[] = 'Brand: ' . $brand; }
		if ( $parent_lead > 0 )  { $note_lines[] = 'Split from parent lead #' . $parent_lead . '.'; }
		if ( $notes !== '' )     { $note_lines[] = 'Notes: ' . $notes; }
		$note_lines[] = 'Internal work split, not reflected on the customer\'s billing document.';
		$noted = $ns->add_note( [
			'entity' => [ 'entityType' => 'Leads', 'id' => $child_lead_id ],
			'note'   => '* ' . implode( "\n", $note_lines ),
		] );
		$result['steps']['newNote'] = ( null !== $noted );

		// 5) newNote on the PARENT lead too, so the originator's lead shows the split.
		if ( $parent_lead > 0 ) {
			$ns->add_note( [
				'entity' => [ 'entityType' => 'Leads', 'id' => $parent_lead ],
				'note'   => sprintf(
					'-> %s component handed off to %s as separate lead #%d (internal; not billed separately).',
					$comp_label,
					self::user_label( $assignee_id ),
					$child_lead_id
				),
			] );
			$result['steps']['parentNote'] = true;
		}

		$result['ok'] = true;
		return $result;
	}

	/**
	 * Record the worker's completion on the CRM: a note carrying the finish-photo
	 * permalinks on the specialist's CHILD lead, and a shorter heads-up on the PARENT
	 * lead. Does NOT move any stage and NEVER marks a lead Won. Best-effort.
	 *
	 * @return array{ok:bool,error:string,steps:array<string,bool>}
	 */
	public static function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array {
		$result = [ 'ok' => false, 'error' => '', 'steps' => [] ];

		$child_lead  = (int) ( $job['crm_child_lead_id'] ?? 0 );
		$parent_lead = (int) ( $job['parent_lead_id'] ?? 0 );
		if ( $child_lead <= 0 && $parent_lead <= 0 ) {
			$result['error'] = 'no_lead';
			return $result;
		}
		if ( ! self::available() ) {
			$result['error'] = 'crm_unconfigured';
			return $result;
		}
		$ns = new ZDZ_Core_Nutshell();

		$component  = (string) ( $job['component'] ?? '' );
		$comp_label = function_exists( 'zjob_component_label' ) ? zjob_component_label( $component ) : ucfirst( $component );
		$customer   = trim( (string) ( $job['customer_name'] ?? '' ) );
		$worker     = self::user_label( $worker_id );
		$n          = count( $photo_links );

		$links = [];
		foreach ( $photo_links as $i => $p ) {
			$url = (string) ( $p['url'] ?? '' );
			if ( $url !== '' ) {
				$links[] = sprintf( 'Photo %d: %s', $i + 1, $url );
			}
		}
		$loc = $verified ? 'location verified on-site' : 'location NOT verified';

		if ( $child_lead > 0 ) {
			$lines = [ sprintf( '%s work marked complete by %s.', $comp_label, $worker ) ];
			if ( $customer !== '' ) {
				$lines[] = 'Customer: ' . $customer;
			}
			$lines[] = $n ? sprintf( '%d finish photo%s attached (%s).', $n, ( 1 === $n ? '' : 's' ), $loc ) : sprintf( 'Finished without a photo (%s).', $loc );
			$lines   = array_merge( $lines, $links );
			$lines[] = 'Awaiting originator close-out (internal; not billed separately).';
			$noted   = $ns->add_note( [
				'entity' => [ 'entityType' => 'Leads', 'id' => $child_lead ],
				'note'   => '* ' . implode( "\n", $lines ),
			] );
			$result['steps']['childNote'] = ( null !== $noted );
		}

		if ( $parent_lead > 0 ) {
			$noted = $ns->add_note( [
				'entity' => [ 'entityType' => 'Leads', 'id' => $parent_lead ],
				'note'   => sprintf(
					'-> %s component completed by %s (%d photo%s, %s). Ready to close out.',
					$comp_label,
					$worker,
					$n,
					( 1 === $n ? '' : 's' ),
					$verified ? 'location verified' : 'location unverified'
				),
			] );
			$result['steps']['parentNote'] = ( null !== $noted );
		}

		$result['ok'] = ! empty( array_filter( $result['steps'] ) );
		if ( ! $result['ok'] && '' === $result['error'] ) {
			$result['error'] = 'note_failed';
		}
		return $result;
	}

	/**
	 * Note the worker's ETA signal on the CUSTOMER's lead (falls back to the child
	 * lead). Best-effort; never blocks the app-side signal.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public static function post_eta_note( array $job, string $eta, int $worker_id ): array {
		$result = [ 'ok' => false, 'error' => '' ];
		$lead   = (int) ( $job['parent_lead_id'] ?? 0 );
		if ( $lead <= 0 ) {
			$lead = (int) ( $job['crm_child_lead_id'] ?? 0 );
		}
		if ( $lead <= 0 ) {
			$result['error'] = 'no_lead';
			return $result;
		}
		if ( ! self::available() ) {
			$result['error'] = 'crm_unconfigured';
			return $result;
		}
		$ns         = new ZDZ_Core_Nutshell();
		$worker     = self::user_label( $worker_id );
		$customer   = trim( (string) ( $job['customer_name'] ?? '' ) );
		$component  = (string) ( $job['component'] ?? '' );
		$comp_label = function_exists( 'zjob_component_label' ) ? zjob_component_label( $component ) : ucfirst( $component );
		$who        = '' !== $customer ? $customer : ( $comp_label . ' job' );

		$msg = ( 'on_my_way' === $eta )
			? sprintf( '-> %s is on the way to %s.', $worker, $who )
			: sprintf( '-> %s is running late for %s - may need to reschedule.', $worker, $who );

		$noted = $ns->add_note( [
			'entity' => [ 'entityType' => 'Leads', 'id' => $lead ],
			'note'   => $msg,
		] );
		$result['ok'] = ( null !== $noted );
		if ( ! $result['ok'] ) {
			$result['error'] = 'note_failed';
		}
		return $result;
	}

	/**
	 * Close the specialist's CHILD lead when the job is signed off. Closes it as a
	 * NOT-WON outcome (a child lead is internal work, not a sale — marking it Won
	 * would inflate win-rate/forecast/quota). Layered best-effort: set an outcome,
	 * tag it internal, note both leads. If the account defines no outcome the lead is
	 * left OPEN (never Won) and only tagged+noted (needs_outcome=true).
	 *
	 * @return array{ok:bool,error:string,steps:array<string,bool>}
	 */
	public static function close_child_lead( array $job, int $actor_id, bool $auto = false ): array {
		$result = [ 'ok' => false, 'error' => '', 'steps' => [], 'status_before' => null, 'status_after' => null, 'outcome' => '', 'needs_outcome' => false ];

		$child_lead  = (int) ( $job['crm_child_lead_id'] ?? 0 );
		$parent_lead = (int) ( $job['parent_lead_id'] ?? 0 );
		if ( $child_lead <= 0 ) {
			$result['error'] = 'no_child_lead';
			return $result;
		}
		if ( ! self::available() ) {
			$result['error'] = 'crm_unconfigured';
			return $result;
		}
		$ns = new ZDZ_Core_Nutshell();

		$component  = (string) ( $job['component'] ?? '' );
		$comp_label = function_exists( 'zjob_component_label' ) ? zjob_component_label( $component ) : ucfirst( $component );
		$customer   = trim( (string) ( $job['customer_name'] ?? '' ) );
		$signoff    = $auto
			? 'auto-closed (close-out time limit reached)'
			: 'signed off by ' . self::user_label( $actor_id );

		// getLead returns `status` as a bare int: 0 = OPEN, non-zero = already closed.
		// We do NOT re-close an already-closed lead and never override a human outcome.
		$status_before = self::lead_status_int( $ns, $child_lead );
		$result['status_before'] = $status_before;
		$closed = ( null !== $status_before && 0 !== $status_before );

		// 1) Close as NOT-WON via an OUTCOME. A bare closed status is rejected, so a
		//    lost/cancelled close must carry an outcomeId. We set ONLY the outcomeId
		//    (never a status, never Won) and VERIFY by re-reading the status.
		if ( ! $closed ) {
			$outcome = self::resolve_outcome( $ns );
			if ( ! empty( $outcome['id'] ) ) {
				$result['outcome'] = (string) ( $outcome['name'] ?? '' );
				$rev = self::lead_rev( $ns, $child_lead );
				$ns->rpc_call( 'editLead', [ 'leadId' => $child_lead, 'rev' => $rev, 'lead' => [ 'outcomeId' => (int) $outcome['id'] ] ] );
				$after  = self::lead_status_int( $ns, $child_lead );
				$closed = ( null !== $after && 0 !== $after );
			} else {
				$result['needs_outcome'] = true;
			}
		}
		$result['steps']['close'] = $closed;
		$result['status_after']   = self::lead_status_int( $ns, $child_lead );

		// 2) Tag internal (best-effort; filterable/excludable from sales reports).
		$tag = self::internal_tag();
		if ( '' !== $tag ) {
			$rev    = self::lead_rev( $ns, $child_lead );
			$tagged = $ns->rpc_call( 'editLead', [ 'leadId' => $child_lead, 'rev' => $rev, 'lead' => [ 'tags' => [ $tag ] ] ] );
			$result['steps']['tag'] = ( null !== $tagged );
		}

		// 3) Close note on the child lead.
		$state = $closed
			? 'closed (not a sale; excluded from revenue/win reporting)'
			: 'left open pending a not-won outcome (never Won)';
		$lines = [ sprintf( '%s internal work %s.', $comp_label, $signoff ) ];
		if ( '' !== $customer ) {
			$lines[] = 'Customer: ' . $customer;
		}
		$lines[] = 'Internal job complete - ' . $state . '.';
		$noted = $ns->add_note( [
			'entity' => [ 'entityType' => 'Leads', 'id' => $child_lead ],
			'note'   => '* ' . implode( "\n", $lines ),
		] );
		$result['steps']['childNote'] = ( null !== $noted );

		// 4) Heads-up on the parent (originator's) lead.
		if ( $parent_lead > 0 ) {
			$noted2 = $ns->add_note( [
				'entity' => [ 'entityType' => 'Leads', 'id' => $parent_lead ],
				'note'   => sprintf( '-> %s internal job %s.', $comp_label, $signoff ),
			] );
			$result['steps']['parentNote'] = ( null !== $noted2 );
		}

		$result['ok'] = $closed || ! empty( $result['steps']['tag'] );
		if ( ! $result['ok'] && '' === $result['error'] ) {
			$result['error'] = $result['needs_outcome'] ? 'needs_outcome' : 'close_failed';
		}
		return $result;
	}

	/* =======================================================================
	 * THE CUSTOMER'S LEAD: where it came from, the stage it is in; a team note on the job's own lead
	 * ======================================================================= */

	const CALL_SECONDS = 8;
	const SOURCES_KEY  = 'zjob_crm_sources';

	/** A lead as the CRM has it now: [ lead or null, why not ('' when it was read) ]. */
	private static function read( int $lead_id ): array {
		if ( $lead_id <= 0 ) {
			return [ null, 'no_lead' ];
		}
		if ( ! self::available() ) {
			return [ null, 'crm_unconfigured' ];
		}
		$r = ( new ZDZ_Core_Nutshell() )->rpc_outcome( 'getLead', [ 'leadId' => $lead_id, 'rev' => 'REV_NEWEST' ], self::CALL_SECONDS );
		if ( $r['ok'] && is_array( $r['result'] ) ) {
			return [ $r['result'], '' ];
		}
		return [ null, '' !== $r['error'] && $r['code'] >= 200 && $r['code'] < 500 ? 'not_found' : 'read_failed' ];
	}

	/**
	 * The names of the sources in a lead, each once, the first one first. The CRM gives them in several shapes: a text, one
	 * object, or a list of either. PURE.
	 */
	public static function source_names( array $lead ): array {
		$name = static function ( $v ): string {
			if ( is_scalar( $v ) && ! is_bool( $v ) ) {
				return trim( (string) $v );
			}
			foreach ( [ 'name', 'description', 'label', 'title' ] as $k ) {
				if ( is_array( $v ) && isset( $v[ $k ] ) && is_string( $v[ $k ] ) && '' !== trim( $v[ $k ] ) ) {
					return trim( $v[ $k ] );
				}
			}
			return '';
		};
		$out = [];
		foreach ( [ 'sources', 'source', 'sourceName', 'source_name', 'leadSource', 'channels', 'channel' ] as $key ) {
			$v = $lead[ $key ] ?? null;
			foreach ( is_array( $v ) && '' === $name( $v ) ? $v : [ $v ] as $one ) {
				$n = $name( $one );
				if ( '' !== $n && ! isset( $out[ strtolower( $n ) ] ) ) {
					$out[ strtolower( $n ) ] = $n;
				}
			}
		}
		return array_values( $out );
	}

	/** Where the customer came from, as their lead says it (ZJOB_CRM_Lead_Provider::lead_source()). */
	public static function lead_source( int $lead_id ): array {
		list( $lead, $why ) = self::read( $lead_id );
		if ( null === $lead ) {
			return [ 'ok' => false, 'source' => '', 'more' => '', 'error' => $why ];
		}
		/** The names found on a lead, for an account that keeps them somewhere else: (string[] $names, array $lead, int $lead_id). */
		$names = array_values( array_filter( array_map( 'strval', (array) apply_filters( 'zjob_lead_source_names', self::source_names( $lead ), $lead, $lead_id ) ), 'strlen' ) );
		return [ 'ok' => true, 'source' => (string) ( $names[0] ?? '' ), 'more' => implode( ', ', array_slice( $names, 1, 4 ) ), 'error' => '' ];
	}

	/** The account's own list of sources, by name: { id, name }[]. Kept for six hours; an empty answer for five minutes. */
	public static function sources(): array {
		$kept = get_transient( self::SOURCES_KEY );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		if ( ! self::available() ) {
			return [];
		}
		$out = [];
		$r   = ( new ZDZ_Core_Nutshell() )->rpc_outcome( 'findSources', [], self::CALL_SECONDS );
		foreach ( is_array( $r['result'] ) ? $r['result'] : [] as $s ) {
			$id   = is_array( $s ) ? (int) ( $s['id'] ?? 0 ) : 0;
			$name = is_array( $s ) && is_scalar( $s['name'] ?? null ) ? trim( (string) $s['name'] ) : '';
			if ( $id > 0 && '' !== $name ) {
				$out[] = [ 'id' => $id, 'name' => $name ];
			}
		}
		usort( $out, static function ( $a, $b ) {
			return strcasecmp( $a['name'], $b['name'] );
		} );
		set_transient( self::SOURCES_KEY, $out, $out ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Write a source on the customer's lead. Only a name the account has, letter for letter but for its case. The CRM takes a
	 * write it does not apply without a word, so each way of writing it is tried and the lead read again: it is saved when it
	 * stands there, and only then.
	 */
	public static function set_lead_source( int $lead_id, string $name ): array {
		$out = [ 'ok' => false, 'source' => '', 'error' => '' ];
		if ( $lead_id <= 0 ) {
			return [ 'error' => 'no_lead' ] + $out;
		}
		$id = 0;
		foreach ( self::sources() as $s ) {
			if ( 0 === strcasecmp( $s['name'], trim( $name ) ) ) {
				$id   = $s['id'];
				$name = $s['name'];
				break;
			}
		}
		if ( ! $id ) {
			return [ 'error' => self::available() ? 'unknown_source' : 'crm_unconfigured' ] + $out;
		}
		$ns    = new ZDZ_Core_Nutshell();
		$until = microtime( true ) + 25; // somebody is waiting
		foreach ( [ [ [ 'id' => $id ] ], [ [ 'entityType' => 'Sources', 'id' => $id ] ], [ $id ], [ [ 'name' => $name ] ] ] as $as ) {
			if ( microtime( true ) > $until ) {
				return [ 'error' => 'read_failed' ] + $out;
			}
			list( $lead, $why ) = self::read( $lead_id );
			if ( null === $lead ) {
				return [ 'error' => $why ] + $out;
			}
			$ns->rpc_outcome( 'editLead', [ 'leadId' => $lead_id, 'rev' => (string) ( $lead['rev'] ?? 'REV_NEWEST' ), 'lead' => [ 'sources' => $as ] ], self::CALL_SECONDS );
			list( $now ) = self::read( $lead_id );
			if ( is_array( $now ) && in_array( strtolower( $name ), array_map( 'strtolower', self::source_names( $now ) ), true ) ) {
				return [ 'ok' => true, 'source' => $name, 'error' => '' ];
			}
		}
		return [ 'error' => 'not_applied' ] + $out;
	}

	/** The stage a lead is in now (ZJOB_CRM_Lead_Provider::lead_stage()). */
	public static function lead_stage( int $lead_id ): array {
		list( $lead, $why ) = self::read( $lead_id );
		$m                  = is_array( $lead ) ? ( $lead['milestone'] ?? null ) : null;
		return [ 'ok' => null !== $lead, 'stage' => is_array( $m ) && is_scalar( $m['name'] ?? null ) ? trim( (string) $m['name'] ) : '', 'error' => $why ];
	}

	/** A note the team may read, on the specialist's own lead: never the customer's, whose notes others may read. */
	public static function post_job_note( array $job, string $note, int $actor_id ): array {
		$lead = (int) ( $job['crm_child_lead_id'] ?? 0 );
		if ( $lead <= 0 ) {
			return [ 'ok' => false, 'error' => 'no_lead' ];
		}
		if ( ! self::available() ) {
			return [ 'ok' => false, 'error' => 'crm_unconfigured' ];
		}
		$r = ( new ZDZ_Core_Nutshell() )->rpc_outcome( 'newNote', [ 'entity' => [ 'entityType' => 'Leads', 'id' => $lead ], 'note' => '* ' . self::user_label( $actor_id ) . ': ' . $note ], self::CALL_SECONDS );
		return [ 'ok' => (bool) $r['ok'], 'error' => $r['ok'] ? '' : 'note_failed' ];
	}

	/** An outcome that says internal work is done: what a job's lead is closed with where the CRM has one and the business names none. */
	const OUTCOME_DONE = '/^internal\b.*\b(?:complete|completed|done|finished)$/i';

	/**
	 * From the CRM's list: the outcome of this name, else a cancelled one, else the first. Without a name, one that says internal
	 * work is done goes before the cancelled one.
	 *
	 * @return array{id?:int,name?:string}
	 */
	public static function pick_outcome( array $list, string $prefer ): array {
		$prefer = strtolower( trim( $prefer ) );
		$cancel = [];
		$first  = [];
		foreach ( $list as $o ) {
			$id = is_array( $o ) ? (int) ( $o['id'] ?? 0 ) : 0;
			if ( $id <= 0 ) {
				continue;
			}
			$desc = (string) ( $o['description'] ?? ( $o['name'] ?? '' ) );
			$pick = [ 'id' => $id, 'name' => $desc ];
			if ( '' !== $prefer ? strtolower( $desc ) === $prefer : preg_match( self::OUTCOME_DONE, trim( $desc ) ) ) {
				return $pick;
			}
			$first  = $first ? $first : $pick;
			$cancel = ! $cancel && false !== stripos( $desc, 'cancel' ) ? $pick : $cancel;
		}
		return $cancel ? $cancel : $first;
	}

	/**
	 * Resolve a usable CRM lead outcome (best-effort). Prefers the not-won outcome the
	 * business names; else a Cancelled-type reason; else the first defined outcome. Any non-won outcome closes the lead as
	 * NOT Won, which is all we require. Returns [] if none defined. Cached per-request.
	 *
	 * @return array{id?:int,name?:string}
	 */
	private static function resolve_outcome( ZDZ_Core_Nutshell $ns ): array {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$prefer = (string) apply_filters( 'zdz_job_internal_outcome_name', ZJOB_Rules::crm()['outcome'] );
		$list   = $ns->rpc_call( 'findLead_Outcomes', [] );
		if ( ! is_array( $list ) || empty( $list ) ) {
			$list = $ns->rpc_call( 'findLead_Outcomes', [ 'limit' => 250 ] );
		}
		$out   = self::pick_outcome( is_array( $list ) ? $list : [], $prefer );
		$cache = $out;
		return $out;
	}

	/** Read a lead's numeric status (0 = OPEN; non-zero = a closed disposition). */
	private static function lead_status_int( ZDZ_Core_Nutshell $ns, int $lead_id ): ?int {
		$lead = $ns->get_lead( $lead_id, 'REV_NEWEST' );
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

	/* =======================================================================
	 * CRM LOOKUPS
	 * ======================================================================= */

	/** Pull a fresh lead rev string (the CRM wants the current rev on edit). */
	private static function lead_rev( ZDZ_Core_Nutshell $ns, int $lead_id ): string {
		$lead = $ns->get_lead( $lead_id, 'REV_NEWEST' );
		if ( is_array( $lead ) && isset( $lead['rev'] ) ) {
			return (string) $lead['rev'];
		}
		return 'REV_NEWEST';
	}

	/** Extract the numeric contact id from a getLead result (first contact). */
	private static function contact_id_from_lead( ZDZ_Core_Nutshell $ns, int $lead_id ): int {
		$lead = $ns->get_lead( $lead_id, 'REV_NEWEST' );
		if ( is_array( $lead ) && ! empty( $lead['contacts'][0]['id'] ) ) {
			return (int) $lead['contacts'][0]['id'];
		}
		return 0;
	}

	/** Extract a lead id from a newLead/getLead result shape. */
	private static function extract_lead_id( $result ): int {
		if ( is_array( $result ) ) {
			if ( ! empty( $result['id'] ) ) {
				return (int) $result['id'];
			}
			if ( ! empty( $result['lead']['id'] ) ) {
				return (int) $result['lead']['id'];
			}
		}
		return 0;
	}

	/**
	 * Resolve a WP user id -> CRM user id. Order: ZDZ_Core_Settings helper (if
	 * present) -> per-user meta `zdz_crm_user_id` -> findUsers by name/email
	 * (best-effort). Returns 0 if unresolved (the child lead is still created + noted).
	 */
	private static function resolve_crm_user_id( ZDZ_Core_Nutshell $ns, int $wp_user_id ): int {
		if ( $wp_user_id <= 0 ) {
			return 0;
		}
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_nutshell_user_id' ) ) {
			$id = (int) ZDZ_Core_Settings::get_nutshell_user_id( $wp_user_id );
			if ( $id > 0 ) {
				return $id;
			}
		}
		$meta = (int) get_user_meta( $wp_user_id, 'zdz_crm_user_id', true );
		if ( $meta > 0 ) {
			return $meta;
		}
		static $cache = [];
		if ( isset( $cache[ $wp_user_id ] ) ) {
			return $cache[ $wp_user_id ];
		}
		$user  = get_userdata( $wp_user_id );
		$found = 0;
		if ( $user ) {
			$users = $ns->rpc_call( 'findUsers', [ 'query' => [], 'limit' => 200 ] );
			if ( is_array( $users ) ) {
				foreach ( $users as $u ) {
					$name  = strtolower( (string) ( $u['name'] ?? ( $u['name']['displayName'] ?? '' ) ) );
					$email = strtolower( (string) ( $u['emails'][0] ?? '' ) );
					if ( ( $email !== '' && $email === strtolower( $user->user_email ) )
						|| ( $name !== '' && $name === strtolower( $user->display_name ) ) ) {
						$found = (int) ( $u['id'] ?? 0 );
						break;
					}
				}
			}
		}
		$cache[ $wp_user_id ] = $found;
		return $found;
	}

	/**
	 * Resolve a CRM milestone (stage) id for a target name. Accepts EITHER a stage or
	 * a pipeline name: exact milestone-name match, else the entry (lowest-position)
	 * milestone of a stageset with that name. Returns 0 if nothing matches. Cached.
	 */
	private static function milestone_id_by_name( ZDZ_Core_Nutshell $ns, string $name ): int {
		if ( $name === '' ) {
			return 0;
		}
		static $cache = [];
		$key = strtolower( $name );
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}

		$milestones = $ns->rpc_call( 'findMilestones', [ 'limit' => 250 ] );
		$milestones = is_array( $milestones ) ? $milestones : [];

		$id = 0;
		foreach ( $milestones as $ms ) {
			if ( is_array( $ms ) && isset( $ms['name'] ) && strcasecmp( (string) $ms['name'], $name ) === 0 ) {
				$id = (int) ( $ms['id'] ?? 0 );
				if ( $id > 0 ) {
					break;
				}
			}
		}

		if ( $id <= 0 ) {
			$stageset_id = 0;
			$sets = $ns->rpc_call( 'findStagesets', [] );
			if ( is_array( $sets ) ) {
				foreach ( $sets as $s ) {
					if ( is_array( $s ) && isset( $s['name'] ) && strcasecmp( (string) $s['name'], $name ) === 0 ) {
						$stageset_id = (int) ( $s['id'] ?? 0 );
						break;
					}
				}
			}
			if ( $stageset_id > 0 ) {
				$best_pos = PHP_INT_MAX;
				foreach ( $milestones as $ms ) {
					if ( ! is_array( $ms ) || (int) ( $ms['stagesetId'] ?? 0 ) !== $stageset_id ) {
						continue;
					}
					$pos = (int) ( $ms['position'] ?? 0 );
					if ( $pos < $best_pos ) {
						$best_pos = $pos;
						$id       = (int) ( $ms['id'] ?? 0 );
					}
				}
			}
		}

		$cache[ $key ] = $id;
		return $id;
	}

	/** A friendly label for a WP user (email-name -> display name -> #id). */
	private static function user_label( int $wp_user_id ): string {
		if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_user_email_name' ) ) {
			$name = (string) ZDZ_Core_Settings::get_user_email_name( $wp_user_id );
			if ( $name !== '' ) {
				return $name;
			}
		}
		$user = get_userdata( $wp_user_id );
		return $user ? $user->display_name : ( '#' . $wp_user_id );
	}

	/* =======================================================================
	 * CONTACT READ (best-effort address/phone for a job card)
	 * ======================================================================= */

	/**
	 * Resolve a CRM contact's address / phone / company by id. Best-effort: any
	 * failure or unexpected shape returns blanks. Never throws.
	 *
	 * @return array{address:string,phone:string,business:string}
	 */
	public static function resolve_contact_info( int $contact_id ): array {
		$out = [ 'address' => '', 'phone' => '', 'business' => '' ];
		if ( $contact_id <= 0 || ! self::available() ) {
			return $out;
		}
		$ns = new ZDZ_Core_Nutshell();
		$c  = $ns->rpc_call( 'getContact', [ 'contactId' => $contact_id ] );
		if ( ! is_array( $c ) ) {
			return $out;
		}
		if ( isset( $c['contact'] ) && is_array( $c['contact'] ) ) {
			$c = $c['contact'];
		}
		$out['phone']    = self::first_phone( $c );
		$out['address']  = self::first_address( $c );
		$out['business'] = self::company_name( $c );
		return $out;
	}

	/** Pull the first usable phone string out of a CRM contact (many shapes). */
	private static function first_phone( array $c ): string {
		foreach ( [ 'phone', 'phones' ] as $k ) {
			if ( empty( $c[ $k ] ) ) {
				continue;
			}
			$list = $c[ $k ];
			if ( is_string( $list ) && trim( $list ) !== '' ) {
				return trim( $list );
			}
			$entries = ( is_array( $list ) && isset( $list[0] ) ) ? $list : [ $list ];
			foreach ( $entries as $e ) {
				if ( is_string( $e ) && trim( $e ) !== '' ) {
					return trim( $e );
				}
				if ( is_array( $e ) ) {
					foreach ( [ 'value', 'number', 'e164', 'name' ] as $vk ) {
						if ( ! empty( $e[ $vk ] ) && is_string( $e[ $vk ] ) ) {
							return trim( $e[ $vk ] );
						}
					}
					if ( ! empty( $e['value'] ) && is_array( $e['value'] ) ) {
						foreach ( [ 'number', 'e164', 'raw', 'countryCode' ] as $vk ) {
							if ( ! empty( $e['value'][ $vk ] ) && is_scalar( $e['value'][ $vk ] ) ) {
								return trim( (string) $e['value'][ $vk ] );
							}
						}
					}
				}
			}
		}
		return '';
	}

	/** Pull the first usable postal address out of a CRM contact. */
	private static function first_address( array $c ): string {
		foreach ( [ 'address', 'addresses' ] as $k ) {
			if ( empty( $c[ $k ] ) ) {
				continue;
			}
			$list = $c[ $k ];
			if ( is_string( $list ) && trim( $list ) !== '' ) {
				return trim( $list );
			}
			$entries = ( is_array( $list ) && isset( $list[0] ) ) ? $list : [ $list ];
			foreach ( $entries as $e ) {
				if ( is_string( $e ) && trim( $e ) !== '' ) {
					return trim( $e );
				}
				if ( is_array( $e ) ) {
					$street = '';
					foreach ( [ 'address_1', 'address1', 'street', 'name' ] as $sk ) {
						if ( ! empty( $e[ $sk ] ) && is_string( $e[ $sk ] ) ) {
							$street = (string) $e[ $sk ];
							break;
						}
					}
					$tail = [];
					foreach ( [ 'city', 'state', 'postalCode', 'postal_code', 'zip' ] as $sk ) {
						if ( ! empty( $e[ $sk ] ) && is_scalar( $e[ $sk ] ) ) {
							$tail[] = (string) $e[ $sk ];
						}
					}
					$full = trim( implode( ', ', array_filter( [ trim( $street ), implode( ' ', $tail ) ] ) ) );
					if ( $full !== '' ) {
						return $full;
					}
				}
			}
		}
		return '';
	}

	/** Best-effort company / account name linked to a contact. */
	private static function company_name( array $c ): string {
		foreach ( [ 'accountName', 'account', 'companyName', 'company' ] as $k ) {
			if ( empty( $c[ $k ] ) ) {
				continue;
			}
			if ( is_string( $c[ $k ] ) ) {
				return trim( $c[ $k ] );
			}
			if ( is_array( $c[ $k ] ) ) {
				if ( ! empty( $c[ $k ]['name'] ) && is_string( $c[ $k ]['name'] ) ) {
					return trim( $c[ $k ]['name'] );
				}
				if ( isset( $c[ $k ][0]['name'] ) && is_string( $c[ $k ][0]['name'] ) ) {
					return trim( $c[ $k ][0]['name'] );
				}
			}
		}
		return '';
	}
}
