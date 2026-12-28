<?php
/**
 * Zorderz Jobs — the one road from Jobs to the CRM.
 *
 * The rest of the app names no CRM. It calls ZJOB_CRM::provider()->method(...): the
 * default adapter mirrors into the CRM the theme is configured for
 * (ZDZ_Core_Nutshell), and another adapter takes its place on the
 * `zdz_job_crm_provider` filter.
 *
 * WHAT HOLDS FOR EVERY ADAPTER
 *   - All CRM wire calls route through the theme's shared client (one credential
 *     authority; no private key copies here).
 *   - The app record is authoritative; every provider method is best-effort and
 *     never blocks the app-side transition. A missing CRM degrades to a neutral
 *     "unavailable" result, never a fatal.
 *
 * This class touches neither billing nor the DB; it is a routing layer only.
 *
 * @package Zorderz\Jobs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The contract a CRM/Flow mirror provider must satisfy. A job row (assoc) goes in;
 * a neutral best-effort result comes back. Nothing provider-specific appears in the
 * signatures, so swapping the provider changes nothing for callers.
 */
interface ZJOB_CRM_Provider {

	/** Is the backing CRM available and configured for writes right now? */
	public function available(): bool;

	/**
	 * Mirror a new job into the CRM (a child lead for the specialist).
	 *
	 * @return array{ok:bool,child_lead_id:int,steps:array<string,bool>,error:string}
	 */
	public function create_child_lead( array $job ): array;

	/**
	 * Record the worker's completion on the CRM (a note + finish-photo permalinks).
	 *
	 * @return array{ok:bool,error:string,steps:array<string,bool>}
	 */
	public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array;

	/**
	 * Note the worker's ETA signal ('on_my_way' | 'running_late') on the customer record.
	 *
	 * @return array{ok:bool,error:string}
	 */
	public function post_eta_note( array $job, string $eta, int $worker_id ): array;

	/**
	 * Retire the mirrored record on close-out (a child lead closed as an internal,
	 * not-a-sale outcome — never Won). Best-effort; never blocks the app close.
	 *
	 * @return array{ok:bool,error:string,steps:array<string,bool>}
	 */
	public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array;

	/**
	 * Resolve a CRM contact's address/phone/business for auto-filling a job card.
	 *
	 * @return array{address:string,phone:string,business:string}
	 */
	public function resolve_contact_info( int $contact_id ): array;
}

/**
 * What a provider may do beside that. An adapter that does not know these calls stays a whole provider: whoever asks for one
 * of them is told 'unavailable' (ZJOB_CRM_Guard), and the screens leave the thing out.
 */
interface ZJOB_CRM_Lead_Provider extends ZJOB_CRM_Provider {

	/**
	 * Put a note that somebody shared with the team on the specialist's own lead (never the customer's).
	 *
	 * @return array{ok:bool,error:string}
	 */
	public function post_job_note( array $job, string $note, int $actor_id ): array;

	/**
	 * Where a customer came from, as their lead says it. `ok` with an empty `source`: the CRM answered and has none.
	 *
	 * @return array{ok:bool,source:string,more:string,error:string}
	 */
	public function lead_source( int $lead_id ): array;

	/** The names the CRM account has for where customers come from. @return string[] */
	public function lead_sources(): array;

	/**
	 * Write it on the customer's lead, by its name in the CRM account. `ok` only once it was read back from there.
	 *
	 * @return array{ok:bool,source:string,error:string}
	 */
	public function set_lead_source( int $lead_id, string $name ): array;

	/**
	 * The stage a lead is in now, by its name. `ok` with an empty `stage`: the CRM answered, and it is in none.
	 *
	 * @return array{ok:bool,stage:string,error:string}
	 */
	public function lead_stage( int $lead_id ): array;
}

/**
 * The default adapter: a thin delegator to the concrete CRM adapter (ZJOB_Nutshell).
 * If the adapter is absent, each method returns the neutral "unavailable" shape a
 * CRM-unconfigured call already returns, so callers need no extra guarding.
 */
class ZJOB_Nutshell_Provider implements ZJOB_CRM_Lead_Provider {

	public function available(): bool {
		return class_exists( 'ZJOB_Nutshell' ) && ZJOB_Nutshell::available();
	}

	public function create_child_lead( array $job ): array {
		if ( ! class_exists( 'ZJOB_Nutshell' ) ) {
			return [ 'ok' => false, 'child_lead_id' => 0, 'steps' => [], 'error' => 'crm_unavailable' ];
		}
		return ZJOB_Nutshell::create_child_lead( $job );
	}

	public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array {
		if ( ! class_exists( 'ZJOB_Nutshell' ) ) {
			return [ 'ok' => false, 'error' => 'crm_unavailable', 'steps' => [] ];
		}
		return ZJOB_Nutshell::post_completion_note( $job, $photo_links, $verified, $worker_id );
	}

	public function post_eta_note( array $job, string $eta, int $worker_id ): array {
		if ( ! class_exists( 'ZJOB_Nutshell' ) ) {
			return [ 'ok' => false, 'error' => 'crm_unavailable' ];
		}
		return ZJOB_Nutshell::post_eta_note( $job, $eta, $worker_id );
	}

	public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array {
		if ( ! class_exists( 'ZJOB_Nutshell' ) ) {
			return [ 'ok' => false, 'error' => 'crm_unavailable', 'steps' => [] ];
		}
		return ZJOB_Nutshell::close_child_lead( $job, $actor_id, $auto );
	}

	public function resolve_contact_info( int $contact_id ): array {
		if ( ! class_exists( 'ZJOB_Nutshell' ) ) {
			return [ 'address' => '', 'phone' => '', 'business' => '' ];
		}
		return ZJOB_Nutshell::resolve_contact_info( $contact_id );
	}

	public function post_job_note( array $job, string $note, int $actor_id ): array {
		return class_exists( 'ZJOB_Nutshell' ) ? ZJOB_Nutshell::post_job_note( $job, $note, $actor_id ) : [ 'ok' => false, 'error' => 'crm_unavailable' ];
	}

	public function lead_source( int $lead_id ): array {
		return class_exists( 'ZJOB_Nutshell' ) ? ZJOB_Nutshell::lead_source( $lead_id ) : [ 'ok' => false, 'source' => '', 'more' => '', 'error' => 'crm_unavailable' ];
	}

	public function lead_sources(): array {
		return class_exists( 'ZJOB_Nutshell' ) ? array_column( ZJOB_Nutshell::sources(), 'name' ) : [];
	}

	public function set_lead_source( int $lead_id, string $name ): array {
		return class_exists( 'ZJOB_Nutshell' ) ? ZJOB_Nutshell::set_lead_source( $lead_id, $name ) : [ 'ok' => false, 'source' => '', 'error' => 'crm_unavailable' ];
	}

	public function lead_stage( int $lead_id ): array {
		return class_exists( 'ZJOB_Nutshell' ) ? ZJOB_Nutshell::lead_stage( $lead_id ) : [ 'ok' => false, 'stage' => '', 'error' => 'crm_unavailable' ];
	}
}

/**
 * What the app is given: the chosen provider, with one rule before it. A test job of a Privacy View account
 * (ZJOB_Project_PV_Test) is never written to a CRM, whichever way it is asked and whatever the provider; nor is one of
 * which that cannot be told.
 */
class ZJOB_CRM_Guard implements ZJOB_CRM_Lead_Provider {

	/** @var ZJOB_CRM_Provider */
	private $to;

	public function __construct( ZJOB_CRM_Provider $to ) {
		$this->to = $to;
	}

	private static function refuses( array $job ): bool {
		return class_exists( 'ZJOB_Project_PV_Test' ) && ZJOB_Project_PV_Test::may_be_test_job( $job );
	}

	public function available(): bool {
		return $this->to->available();
	}

	public function create_child_lead( array $job ): array {
		return self::refuses( $job ) ? [ 'ok' => false, 'child_lead_id' => 0, 'steps' => [], 'error' => 'test' ] : $this->to->create_child_lead( $job );
	}

	public function post_completion_note( array $job, array $photo_links, bool $verified, int $worker_id ): array {
		return self::refuses( $job ) ? [ 'ok' => false, 'error' => 'test', 'steps' => [] ] : $this->to->post_completion_note( $job, $photo_links, $verified, $worker_id );
	}

	public function post_eta_note( array $job, string $eta, int $worker_id ): array {
		return self::refuses( $job ) ? [ 'ok' => false, 'error' => 'test' ] : $this->to->post_eta_note( $job, $eta, $worker_id );
	}

	public function close_child_lead( array $job, int $actor_id, bool $auto = false ): array {
		return self::refuses( $job ) ? [ 'ok' => false, 'error' => 'test', 'steps' => [] ] : $this->to->close_child_lead( $job, $actor_id, $auto );
	}

	public function resolve_contact_info( int $contact_id ): array {
		return $this->to->resolve_contact_info( $contact_id );
	}

	/** Does the provider know the calls about a lead (ZJOB_CRM_Lead_Provider)? */
	private function knows_leads(): bool {
		return $this->to instanceof ZJOB_CRM_Lead_Provider;
	}

	public function post_job_note( array $job, string $note, int $actor_id ): array {
		if ( self::refuses( $job ) ) {
			return [ 'ok' => false, 'error' => 'test' ];
		}
		return $this->knows_leads() ? $this->to->post_job_note( $job, $note, $actor_id ) : [ 'ok' => false, 'error' => 'unavailable' ];
	}

	public function lead_source( int $lead_id ): array {
		return $this->knows_leads() ? $this->to->lead_source( $lead_id ) : [ 'ok' => false, 'source' => '', 'more' => '', 'error' => 'unavailable' ];
	}

	public function lead_sources(): array {
		return $this->knows_leads() ? $this->to->lead_sources() : [];
	}

	public function set_lead_source( int $lead_id, string $name ): array {
		return $this->knows_leads() ? $this->to->set_lead_source( $lead_id, $name ) : [ 'ok' => false, 'source' => '', 'error' => 'unavailable' ];
	}

	public function lead_stage( int $lead_id ): array {
		return $this->knows_leads() ? $this->to->lead_stage( $lead_id ) : [ 'ok' => false, 'stage' => '', 'error' => 'unavailable' ];
	}
}

/**
 * The resolver. The app calls ZJOB_CRM::provider()->method(...) instead of naming a
 * concrete CRM class, so the mirror backend is swappable in one place.
 */
class ZJOB_CRM {

	/** Cached active provider for this request. */
	private static $provider = null;

	/**
	 * The active CRM provider. Defaults to the built-in adapter; a site can substitute
	 * any ZJOB_CRM_Provider via `zdz_job_crm_provider`.
	 * A filter that returns a non-provider is ignored (fail closed), so the mirror can
	 * never be silently disabled by a bad filter.
	 */
	public static function provider(): ZJOB_CRM_Lead_Provider {
		if ( self::$provider instanceof ZJOB_CRM_Guard ) {
			return self::$provider;
		}
		$default = new ZJOB_Nutshell_Provider();
		/**
		 * Swap the job/pipeline CRM mirror provider.
		 *
		 * @param ZJOB_CRM_Provider $default The built-in adapter.
		 */
		$chosen = apply_filters( 'zdz_job_crm_provider', $default );
		if ( ! ( $chosen instanceof ZJOB_CRM_Provider ) ) {
			$chosen = $default; // fail closed — never disable the mirror via a bad filter
		}
		self::$provider = new ZJOB_CRM_Guard( $chosen );
		return self::$provider;
	}

	/** Convenience: is a CRM mirror available right now? */
	public static function available(): bool {
		return self::provider()->available();
	}
}
