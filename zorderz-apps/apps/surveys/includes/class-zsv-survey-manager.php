<?php
/**
 * Zorderz Surveys — core workflow.
 *
 * Screen settled invoices -> open a follow-up per eligible customer as a CRM lead ->
 * track the survey OPERATOR's call outcomes -> send a review invite routed to the
 * business's review destination -> close the loop. Every drop is a logged disposition;
 * the auto-close path fails loudly and obeys the safety floor.
 *
 * Identity is read from Core services (ZSV_Settings): the roster, the company name, the
 * review URL and the from-name are all settings.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zsv-crm.php';
require_once __DIR__ . '/class-zsv-send-once.php';
require_once __DIR__ . '/class-zsv-exclusions.php';
require_once __DIR__ . '/class-zsv-invite.php';
require_once __DIR__ . '/class-zsv-choice.php';
require_once __DIR__ . '/class-zsv-screening.php';
require_once __DIR__ . '/class-zsv-list.php';
require_once __DIR__ . '/class-zsv-lead.php';
require_once __DIR__ . '/class-zsv-picks.php';

class ZSV_Survey_Manager {

	/** How every note this app writes into the CRM begins. */
	const OWN_NOTE = '[Surveys]';

	/** Marker prefix our exclusion notes start with, so screening can find them again. */
	const EXCLUSION_MARKER = '[Surveys] Excluded from survey';

	/** Seconds one customer's CRM work may take after their e-mail (a hanging CRM costs the next customer this, not more). */
	const SEND_BOOKKEEPING_S = 10;

	/** Seconds a nightly sweep (auto-close, owed work) may run. */
	const SWEEP_BUDGET_S = 40;

	/** Seconds the CRM may take to say whether one customer asked not to be surveyed, and to be given their lead. */
	const OPT_OUT_S = 16;
	const LEAD_S    = 24;

	/** @var object|null Billing client (Core service). */
	private $billing;

	/** @var object|null CRM client (Core service). */
	private $crm;

	public function __construct( $billing = null, $crm = null ) {
		$this->billing = $billing;
		$this->crm     = ( null !== $crm ) ? $crm : ZSV_Settings::crm();
		if ( null === $billing ) {
			$this->billing = ZSV_Settings::billing();
		}
	}

	/* ─────────────────────────────────────────────────────────────────
	 * SCREENING
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * Screen an already-enriched customer/invoice record. Returns the disposition
	 * code that should drop it, or '' when it is eligible. NOTHING is silent — the
	 * caller fires ZSV_DB::disposition() for whatever comes back.
	 *
	 * @param array $inv Enriched invoice: first_name,last_name,email,amount,invoice_id,...
	 * @return string Disposition code, or '' if eligible.
	 */
	public function screen( array $inv ): string {
		$amount = isset( $inv['amount'] ) ? (float) $inv['amount'] : 0.0;
		if ( $amount < 0.01 ) {
			// Looked at again by a later batch: a total of 0 is often a passing state of the
			// document (a payment link being replaced), not a decision about the customer.
			return 'zero_value_document';
		}
		if ( empty( $inv['email'] ) || ! is_email( $inv['email'] ) ) {
			return 'no_email';
		}
		if ( $this->is_excluded_company( $inv ) ) {
			return 'excluded_company';
		}
		if ( in_array( ZSV_Exclusions::state( (string) $inv['email'] ), array( 'held', null ), true ) ) {
			return 'do_not_survey';   // left out by a person; or the list could not be read, and nobody is surveyed on a guess
		}
		$had = $this->recently_surveyed( $inv );
		if ( null === $had ) {
			return 'create_failed';   // the follow-ups could not be read: nobody is surveyed twice on a guess, and the next batch looks again
		}
		return $had ? 'recently_surveyed' : '';
	}

	/**
	 * Excluded by the business's own list (name or email fragment). An empty list excludes nobody.
	 */
	public function is_excluded_company( array $inv ): bool {
		$name  = strtolower( trim( ( $inv['first_name'] ?? '' ) . ' ' . ( $inv['last_name'] ?? '' ) ) );
		$email = strtolower( (string) ( $inv['email'] ?? '' ) );
		foreach ( ZSV_Settings::excluded_companies() as $frag ) {
			if ( ( '' !== $name && strpos( $name, $frag ) !== false ) || ( '' !== $email && strpos( $email, $frag ) !== false ) ) {
				return true;
			}
		}
		return false;
	}

	/** The oldest day a survey still counts for the next one, as the rows are written (the site's time). */
	public static function cooldown_start(): string {
		return wp_date( 'Y-m-d H:i:s', time() - ZSV_Settings::resurvey_cooldown_days() * DAY_IN_SECONDS );
	}

	/**
	 * Is this customer on a follow-up that was opened, or e-mailed, within the resurvey cooldown, or did a person exclude them
	 * from surveys (exclude_customer_with_reason()), however long ago? By the site's own follow-ups alone, so it holds while
	 * the CRM does not answer. Null when they could not be read; that is never taken for a no.
	 */
	public function recently_surveyed( array $inv ): ?bool {
		$key = ZSV_Send_Once::address_key( (string) ( $inv['email'] ?? '' ) );
		if ( '' === $key ) {
			return false;
		}
		$had = ZSV_Send_Once::on_record( array( $key ) );
		if ( null === $had ) {
			return null;
		}
		if ( ! isset( $had[ $key ] ) ) {
			return false;
		}
		if ( max( $had[ $key ]['made'], $had[ $key ]['sent'] ) >= self::cooldown_start() ) {
			return true;
		}
		return $had[ $key ]['excluded'] && 'lapsed' !== ZSV_Exclusions::state( $key );   // lapsed: it was for that job, and that is over
	}

	/**
	 * What the CRM says of a customer before they are surveyed (ZSV_Lead::read()): the do-not-survey tag on any contact with
	 * their address, a note that somebody left them out, a survey of the last year. Null when it could not say; that is
	 * never taken for a yes.
	 *
	 * @return array{out:string,contact:int|null,warn:string}|null
	 */
	public function crm_says( string $email ): ?array {
		if ( null === $this->crm ) {
			return null;
		}
		$opened = ZSV_Budget::open( 'opt_out', (float) self::OPT_OUT_S );
		try {
			return ( new ZSV_Lead( $this->crm ) )->read( $email );
		} finally {
			if ( $opened ) {
				ZSV_Budget::close();
			}
		}
	}

	/** One read from the CRM inside the open time budget: what it answered, or null when it did not answer in time. */
	private function crm_read( string $method, array $params ): ?array {
		$crm = $this->crm;
		if ( null === $crm || ! ZSV_Budget::can_start( 1 ) ) {
			return null;
		}
		try {
			$r = ZSV_Budget::call( static function () use ( $crm, $method, $params ) { return $crm->rpc_call( $method, $params ); } );
		} catch ( \Throwable $e ) {
			return null;
		}
		return is_array( $r ) ? $r : null;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * SALESPERSON RESOLUTION, from the Party roster.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * Resolve a salesperson code (initials) on an invoice to a display name using the
	 * Party roster; the code is matched against the roster's
	 * published `initials` key (ZDZ_Party publishes id/name/initials/role) — exact, no
	 * fuzzy/substring, case-insensitive because party initials are uppercase monograms
	 * (matching the sibling leads/jobs roster consumers). Returns [code, name].
	 *
	 * @param string $code Short code / initials from a line item.
	 * @return array{code:string,name:string}
	 */
	public function resolve_salesperson( string $code ): array {
		$code = trim( $code );
		if ( '' === $code ) {
			return array( 'code' => '', 'name' => '' );
		}
		if ( class_exists( 'ZDZ_Party' ) && method_exists( 'ZDZ_Party', 'selectable_people' ) ) {
			foreach ( ZDZ_Party::selectable_people( array( 'include_self' => true ) ) as $p ) {
				if ( isset( $p['initials'] ) && strcasecmp( (string) $p['initials'], $code ) === 0 ) { // EXACT match on the roster's published short code.
					return array( 'code' => $code, 'name' => (string) ( $p['name'] ?? '' ) );
				}
			}
		}
		return array( 'code' => $code, 'name' => '' );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * OPERATOR NOTE SYNC + STATUS CLASSIFIER
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * What the CRM knows of these follow-ups: the survey operator's call notes, the outcome worked out from them, and how
	 * the lead stands (ZSV_Crm::state_of()). A passing CRM error is never a call outcome: on failure
	 * we fire a `source_unavailable` disposition and LEAVE the stored status untouched, so
	 * a refused read cannot turn a real "satisfied" into "not_contacted".
	 *
	 * @param array[] $leads Rows with id + crm_lead_id.
	 * @return array<int,array{operator_notes?:string,operator_status?:string,crm_status:string,parts?:string[]}> keyed by
	 *         lead id. crm_status is '' when the CRM did not say; a lead that was deleted there has nothing but that.
	 */
	public function sync_operator_notes( array $leads ): array {
		$out = array();
		if ( ! $this->crm ) {
			foreach ( $leads as $lead ) {
				ZSV_DB::disposition( 'source_unavailable', array( 'stage' => 'operator_sync', 'lead_id' => (int) ( $lead['id'] ?? 0 ) ) );
			}
			return $out; // no CRM => change nothing.
		}

		foreach ( $leads as $lead ) {
			$wp_id   = (int) ( $lead['id'] ?? 0 );
			$crm_id  = (int) ( $lead['crm_lead_id'] ?? 0 );
			if ( $crm_id < 1 ) {
				continue;
			}
			try {
				$now   = $this->ask_lead( $crm_id );
				$state = $now ? $now['state'] : '';
				if ( ZSV_Crm::DELETED === $state ) {
					$out[ $wp_id ] = array( 'crm_status' => $state );
					continue;
				}
				$crm        = $this->crm;
				$activities = ZSV_Budget::call( static function () use ( $crm, $crm_id ) {
					return $crm->get_activities( array( 'entityType' => 'Leads', 'entityId' => $crm_id ) );
				} );
				if ( ! is_array( $activities ) ) {
					throw new \RuntimeException( 'no answer' );   // the CRM's calls answer null for every failure: that is never "nobody called"
				}
				// A call can be logged as an activity or written as a plain note on the lead: both are the operator's word.
				$parts      = $this->collect_operator_notes( array_merge( $activities, $now ? self::notes_on( $now['lead'] ) : array() ) );
				$parsed     = $this->parse_status_multi( $parts );
				$out[ $wp_id ] = array(
					'operator_notes'  => implode( "\n", $parts ),
					'operator_status' => $parsed['status'],
					'crm_status'      => $state,
					'parts'           => $parts,
				);
			} catch ( \Throwable $e ) {
				// Unavailable is distinct from "no notes": DO NOT write a status.
				ZSV_DB::disposition( 'source_unavailable', array( 'stage' => 'operator_sync', 'lead_id' => $wp_id, 'error' => $e->getMessage() ) );
			}
		}
		return $out;
	}

	/** The plain notes in the CRM's answer about a lead. */
	private static function notes_on( array $lead ): array {
		return array_values( array_filter( (array) ( $lead['notes'] ?? array() ), 'is_array' ) );
	}

	/**
	 * One lead as the CRM has it now, or null when it did not say. Asked inside the open time budget, where there is one.
	 *
	 * @return array{state:string,lead:array}|null
	 */
	public function ask_lead( int $crm_lead_id ): ?array {
		$crm = $this->crm;
		if ( null === $crm || $crm_lead_id < 1 || ! method_exists( $crm, 'get_lead' ) || ! ZSV_Budget::can_start( 1 ) ) {
			return null;
		}
		try {
			$r = ZSV_Budget::call( static function () use ( $crm, $crm_lead_id ) {
				if ( ! method_exists( $crm, 'rpc_outcome' ) ) {
					$lead = $crm->get_lead( $crm_lead_id, 'REV_NEWEST' );
					return is_array( $lead ) ? array( 'lead' => $lead ) : null;
				}
				$a = $crm->rpc_outcome( 'getLead', array( 'leadId' => $crm_lead_id, 'rev' => 'REV_NEWEST' ) );
				if ( ! empty( $a['ok'] ) && is_array( $a['result'] ) ) {
					return array( 'lead' => $a['result'] );
				}
				return ZSV_Crm::says_gone( (int) ( $a['code'] ?? 0 ), (string) ( $a['error'] ?? '' ) ) ? array( 'gone' => true ) : null;
			} );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $r ) ) {
			return null;
		}
		return ! empty( $r['gone'] ) ? array( 'state' => ZSV_Crm::DELETED, 'lead' => array() ) : array( 'state' => ZSV_Crm::state_of( $r['lead'] ), 'lead' => $r['lead'] );
	}

	/**
	 * Pick out the operator's own notes from a CRM activity list, using the
	 * author match of the settings (ZSV_Settings::is_operator_author).
	 *
	 * @param array[] $activities
	 * @return string[] Note bodies authored by the operator.
	 */
	private function collect_operator_notes( array $activities ): array {
		$parts = array();
		foreach ( $activities as $a ) {
			if ( ! is_array( $a ) ) {
				continue;
			}
			$author = $this->activity_author( $a );
			if ( '' === $author || ! ZSV_Settings::is_operator_author( $author ) ) {
				continue;
			}
			$body = '';
			foreach ( array( 'note', 'body', 'description', 'text' ) as $k ) {
				if ( ! empty( $a[ $k ] ) && is_string( $a[ $k ] ) ) {
					$body = $a[ $k ];
					break;
				}
			}
			if ( '' === $body && isset( $a['logNote']['body'] ) ) {
				$body = (string) $a['logNote']['body'];
			}
			if ( '' === $body && isset( $a['logNote']['note'] ) && is_string( $a['logNote']['note'] ) ) {
				$body = $a['logNote']['note'];
			}
			$body = trim( wp_strip_all_tags( (string) $body ) );
			// The connection may be the operator's own login, and then what this app writes carries their name too: it is
			// no call. And a call note can stand on the lead twice, as an activity and as a note.
			if ( '' !== $body && 0 !== strpos( $body, self::OWN_NOTE ) && ! in_array( $body, $parts, true ) ) {
				$parts[] = $body;
			}
		}
		return $parts;
	}

	/** Extract the author/display name from a CRM activity's several possible shapes. */
	private function activity_author( array $a ): string {
		$paths = array(
			array( 'logNote', 'user', 'name' ),
			array( 'user', 'name' ),
			array( 'loggedBy', 'name' ),
			array( 'creator', 'name' ),
		);
		foreach ( $paths as $p ) {
			$node = $a;
			foreach ( $p as $seg ) {
				if ( is_array( $node ) && isset( $node[ $seg ] ) ) {
					$node = $node[ $seg ];
				} else {
					$node = null;
					break;
				}
			}
			if ( is_string( $node ) && '' !== $node ) {
				return $node;
			}
		}
		foreach ( array( 'user', 'loggedBy', 'creator' ) as $k ) {
			if ( isset( $a[ $k ] ) && is_string( $a[ $k ] ) && '' !== $a[ $k ] ) {
				return $a[ $k ];
			}
		}
		return '';
	}

	/**
	 * Parse a single operator note into a status, using the business's status vocabulary.
	 * Negation-aware: a negator before a "satisfied" phrase flips it to an issue, so
	 * "it isn't working well" is not read as satisfaction. An invite must be
	 * EARNED by a recognised positive signal; anything reached-but-unclear defaults
	 * to needs_attention.
	 *
	 * The order is load-bearing: a full voice mailbox, an open issue, a send that waits on
	 * something, "no review", "no primary account" and a voicemail are settled first. Then
	 * the attention words (a call still owed, a follow-up, somebody else to reach): they hold
	 * the note for a person unless it carries an explicit send instruction that STANDS, read
	 * in context by ZSV_Note_Reader (its own clean clause, and every attention word in the
	 * note a soft aside). An instruction that stands earns the invite.
	 *
	 * @return string One of: satisfied|needs_attention|left_vm|no_online_review|no_primary_account|follow_up|not_contacted
	 */
	public function parse_single_status( string $text ): string {
		$t = $this->normalize( $text );
		if ( '' === $t ) {
			return 'not_contacted';
		}
		$vocab = ZSV_Settings::status_vocabulary();

		// A full voice mailbox is "not reached", even though the note may also say "call
		// back" or "problem" (the mailbox's problem, not the customer's) — unless the same
		// note shows the customer was reached (a satisfied phrase).
		$vm_full = $this->matches_any( $t, $vocab['voicemail_full'] ?? array() );
		if ( $vm_full && ! $this->matches_satisfied( $t, $vocab['satisfied'] ?? array() ) ) {
			return 'left_vm';
		}
		// Issue language outranks positive language. A clause that only says the customer may
		// call later ("she will call back if she needs anything") is no evidence of an issue,
		// so it is left out of this look.
		$asides = ZSV_Note_Reader::soft_asides( $text );
		$scan   = $asides ? str_replace( $asides, ' ', $t ) : $t;
		$issues = (array) ( $vocab['issue'] ?? array() );
		if ( $this->matches_any( ZSV_Note_Reader::without_all_clear( $scan, $issues ), $issues ) ) {
			// An issue that also reports a resolution is a follow-up cleared later;
			// bare issue language is a follow_up (open issue).
			return 'follow_up';
		}
		// "Great, but the door is stuck": something broken or unfinished outranks the praise beside it.
		if ( '' !== ZSV_Note_Reader::open_defect( $text ) ) {
			return 'follow_up';
		}
		// "Send the link after the rest of the work is done": the send waits on unfinished work.
		if ( ZSV_Note_Reader::send_waits( $text ) ) {
			return 'follow_up';
		}
		if ( $this->matches_any( $t, $vocab['no_review'] ?? array() ) ) {
			return 'no_online_review';
		}
		if ( $this->matches_any( $t, $vocab['no_primary_account'] ?? array() ) ) {
			return 'no_primary_account';
		}
		if ( $this->matches_any( $t, $vocab['voicemail'] ?? array() ) ) {
			return 'left_vm';
		}
		// Attention words hold the note for a person, unless an explicit send instruction stands.
		$attention = (array) ( $vocab['attention'] ?? array() );
		$send      = ZSV_Note_Reader::send_instruction( $text, (array) ( $vocab['send_instruction'] ?? array() ), $attention );
		if ( $send['stands'] ) {
			return 'satisfied';
		}
		if ( $this->matches_any( $t, $attention ) ) {
			return 'needs_attention';
		}
		if ( $this->matches_satisfied( $t, $vocab['satisfied'] ?? array() ) ) {
			return 'satisfied';
		}
		// Reached, but nothing decisive → earn nothing by default.
		return 'needs_attention';
	}

	/**
	 * Aggregate a SET of operator notes into one status. Order-robust: notes carry a
	 * leading call date where present, so a later positive note clears an older
	 * follow-up, and a customer reached in the end does not stay "not reached" for an
	 * older try.
	 *
	 * @param string[] $notes
	 * @return array{status:string,reason:string}
	 */
	public function parse_status_multi( array $notes ): array {
		if ( empty( $notes ) ) {
			return array( 'status' => 'not_contacted', 'reason' => '' );
		}
		$items = array();
		$idx   = 0;
		foreach ( $notes as $txt ) {
			$items[] = array(
				'status'  => $this->parse_single_status( (string) $txt ),
				'ts'      => $this->note_date_ts( (string) $txt ),
				'idx'     => $idx,
				'has_res' => $this->matches_any( $this->normalize( (string) $txt ), ZSV_Settings::resolution_phrases() ),
				'reason'  => trim( (string) $txt ),
			);
			$idx++;
		}
		// Undated notes inherit the nearest preceding dated note's timestamp.
		$carry = null;
		foreach ( $items as $k => $it ) {
			if ( null !== $it['ts'] ) {
				$carry = $it['ts'];
			}
			$items[ $k ]['ets'] = $carry;
		}
		$first_ts = 0;
		foreach ( $items as $it ) {
			if ( null !== $it['ets'] ) {
				$first_ts = $it['ets'];
				break;
			}
		}
		foreach ( $items as $k => $it ) {
			if ( null === $it['ets'] ) {
				$items[ $k ]['ets'] = $first_ts;
			}
		}
		usort(
			$items,
			function ( $a, $b ) {
				if ( $a['ets'] !== $b['ets'] ) {
					return ( $a['ets'] < $b['ets'] ) ? -1 : 1;
				}
				return ( $a['idx'] < $b['idx'] ) ? -1 : 1;
			}
		);

		$n         = count( $items );
		$resolving = array( 'satisfied', 'no_primary_account', 'no_online_review' );

		// An unresolved follow-up wins (resolved only by a strictly-later positive).
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			if ( 'follow_up' !== $items[ $i ]['status'] ) {
				continue;
			}
			$resolved = false;
			for ( $j = $i + 1; $j < $n; $j++ ) {
				if ( ! in_array( $items[ $j ]['status'], $resolving, true ) ) {
					continue;
				}
				if ( $items[ $j ]['ets'] > $items[ $i ]['ets'] ) {
					$resolved = true;
					break;
				}
				if ( $items[ $j ]['ets'] === $items[ $i ]['ets'] && $items[ $j ]['idx'] > $items[ $i ]['idx'] && $items[ $j ]['has_res'] ) {
					$resolved = true;
					break;
				}
			}
			if ( ! $resolved ) {
				return array( 'status' => 'follow_up', 'reason' => $items[ $i ]['reason'] );
			}
		}

		// The newest "reached" note wins — except that a note a person must read
		// (needs_attention) does not outrank a NEWER voicemail: the customer was not reached
		// since. A genuinely reached outcome still outranks a later voicemail.
		$reached = array( 'no_online_review', 'no_primary_account', 'needs_attention', 'satisfied' );
		$vm_since = false;
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			if ( 'left_vm' === $items[ $i ]['status'] ) {
				$vm_since = true;
				continue;
			}
			if ( in_array( $items[ $i ]['status'], $reached, true ) ) {
				if ( 'needs_attention' === $items[ $i ]['status'] && $vm_since ) {
					return array( 'status' => 'left_vm', 'reason' => '' );
				}
				return array( 'status' => $items[ $i ]['status'], 'reason' => '' );
			}
		}
		for ( $i = $n - 1; $i >= 0; $i-- ) {
			if ( 'left_vm' === $items[ $i ]['status'] ) {
				return array( 'status' => 'left_vm', 'reason' => '' );
			}
		}
		return array( 'status' => 'not_contacted', 'reason' => '' );
	}

	/**
	 * Why a person has to look at a customer: the sentence of the call notes that holds them back. '' for an outcome that
	 * holds nobody back, or when no sentence says it.
	 *
	 * @param string $notes The call notes as the row keeps them, one per line, the oldest first.
	 */
	public function why_held( string $status, string $notes ): string {
		$vocab = ZSV_Settings::status_vocabulary();
		if ( ! in_array( $status, array( 'follow_up', 'needs_attention' ), true ) ) {
			return '';
		}
		foreach ( array_reverse( (array) preg_split( '/\n+/', $notes, -1, PREG_SPLIT_NO_EMPTY ) ) as $note ) {
			if ( $status !== $this->parse_single_status( $note ) ) {
				continue;
			}
			if ( 'follow_up' === $status ) {
				$issues = (array) ( $vocab['issue'] ?? array() );
				foreach ( ZSV_Note_Reader::sentences( $note ) as $s ) {
					if ( $this->matches_any( ZSV_Note_Reader::without_all_clear( $this->normalize( $s ), $issues ), $issues ) ) {
						return $s;
					}
				}
				$s = ZSV_Note_Reader::open_defect( $note );
				return '' !== $s ? $s : ZSV_Note_Reader::clean( $note );
			}
			$s = ZSV_Note_Reader::sentence_with( $note, (array) ( $vocab['attention'] ?? array() ) );
			return '' !== $s ? $s : ZSV_Note_Reader::clean( $note );
		}
		return '';
	}

	/** The call date a note starts with ("3/14/26"), read in the order the business writes one: the day first ("14/3/26", "14.3.26") where it does. */
	private function note_date_ts( string $text ): ?int {
		if ( preg_match( '/^\s*(\d{1,2})([\/.])(\d{1,2})\2(\d{2,4})\b/', $text, $m ) ) {
			$day_first = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'date_order' ) && 'n' !== ZDZ_Business_Profile::date_order();
			$mo = (int) $m[ $day_first ? 3 : 1 ];
			$d  = (int) $m[ $day_first ? 1 : 3 ];
			$y  = (int) $m[4];
			if ( $y < 100 ) {
				$y += 2000;
			}
			if ( $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31 ) {
				return mktime( 0, 0, 0, $mo, $d, $y );
			}
		}
		return null;
	}

	/** Lowercase, straighten smart punctuation, collapse whitespace. */
	private function normalize( string $text ): string {
		return ZSV_Note_Reader::lower( $text );
	}

	/** Any phrase present as a substring? */
	private function matches_any( string $haystack, array $phrases ): bool {
		foreach ( $phrases as $p ) {
			$p = strtolower( trim( (string) $p ) );
			if ( '' !== $p && strpos( $haystack, $p ) !== false ) {
				return true;
			}
		}
		return false;
	}

	/** A positive phrase counts only when it is NOT immediately preceded by a negator. */
	private function matches_satisfied( string $haystack, array $phrases ): bool {
		$negators = ZSV_Settings::negation_words();
		foreach ( $phrases as $p ) {
			$p = strtolower( trim( (string) $p ) );
			if ( '' === $p ) {
				continue;
			}
			$pos = strpos( $haystack, $p );
			while ( false !== $pos ) {
				$prefix = trim( substr( $haystack, 0, $pos ) );
				$words  = $prefix === '' ? array() : preg_split( '/\s+/', $prefix );
				$prev   = end( $words );
				if ( false === $prev || ! in_array( $prev, $negators, true ) ) {
					return true;
				}
				$pos = strpos( $haystack, $p, $pos + strlen( $p ) );
			}
		}
		return false;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * INVITES — routed to the business's review destination.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * Decide whether a lead is eligible to receive an invite right now. Reached-but-
	 * unresolved and opt-out statuses are held back, and so is a customer nobody has called,
	 * unless the business e-mails without a call (ZSV_Settings::email_without_call()). The
	 * guard is the status: naming a customer by id does not get past it.
	 *
	 * @return bool
	 */
	public function invite_permitted( string $operator_status ): bool {
		if ( in_array( $operator_status, array( '', 'not_contacted' ), true ) ) {
			return ZSV_Settings::email_without_call();
		}
		$blocked = array( 'left_vm', 'follow_up', 'needs_attention', 'no_online_review', 'excluded' );
		return ! in_array( $operator_status, $blocked, true );
	}

	/**
	 * What holds this customer's invite back whatever else is true: no usable address, a call
	 * outcome that does not earn one, or no review destination set up. '' when nothing does.
	 * It needs no lock and sends nothing, so the send asks it before it takes the customer's
	 * send lock. Each refusal that is a drop is a logged disposition.
	 *
	 * @param array $lead Row: id, email, operator_status.
	 * @return string '' | no_email | status_holds_<status> | no_review_destination
	 */
	public function invite_hold( array $lead ): string {
		$email  = (string) ( $lead['email'] ?? '' );
		$status = (string) ( $lead['operator_status'] ?? '' );
		if ( ! is_email( $email ) ) {
			ZSV_DB::disposition( 'no_email', array( 'lead_id' => (int) ( $lead['id'] ?? 0 ) ) );
			return 'no_email';
		}
		if ( ! $this->invite_permitted( $status ) ) {
			return 'status_holds_' . ( $status ?: 'blank' );
		}
		if ( in_array( ZSV_Exclusions::state( $email ), array( 'held', null ), true ) ) {
			return 'status_holds_excluded';   // left out by a person, on whichever follow-up it was said
		}
		$dest = ZSV_Settings::resolve_review_destination( $email, $status );
		if ( 'none' === $dest['channel'] || '' === $dest['url'] ) {
			ZSV_DB::disposition( 'no_review_destination', array( 'lead_id' => (int) ( $lead['id'] ?? 0 ) ) );
			return 'no_review_destination';
		}
		return '';
	}

	/** Hand one message to the mail service. True when it took it. */
	protected function deliver( string $to, string $subject, string $body, array $headers ): bool {
		$GLOBALS['zsv_sending_html'] = true;
		try {
			return (bool) wp_mail( $to, $subject, $body, $headers );
		} finally {
			unset( $GLOBALS['zsv_sending_html'] );
		}
	}

	/**
	 * Send one review invite. Routes to the business's review destination and stamps the
	 * chosen channel. Uses the Business Profile sender identity. Whether this customer may be
	 * e-mailed at all (once, unless a person asks again) is the caller's rule
	 * (ZSV_Dashboard::send_one, under the customer's send lock); here we just send.
	 *
	 * @param array $lead Row: id, email, first_name, last_name, operator_status.
	 * @return array{sent:bool,channel:string,reason:string}
	 */
	public function send_invite( array $lead ): array {
		$email  = (string) ( $lead['email'] ?? '' );
		$status = (string) ( $lead['operator_status'] ?? '' );
		$hold   = $this->invite_hold( $lead );
		if ( '' !== $hold ) {
			return array( 'sent' => false, 'channel' => 'none', 'reason' => $hold );
		}
		$dest = ZSV_Settings::resolve_review_destination( $email, $status );
		$work = trim( (string) ( $lead['work_phrase'] ?? '' ) );
		if ( '' === $work && ZSV_Invite::names_work() ) {
			$work = ZSV_Invite::work( (string) ( $lead['work_description'] ?? '' ), (string) ( $lead['pipeline'] ?? '' ), false );
		}
		$mail = ZSV_Invite::build( $lead, $dest, $work );
		$ok   = $this->deliver( $email, $mail['subject'], $mail['body'], self::mail_headers() );

		if ( ! $ok ) {
			ZSV_DB::disposition( 'invite_send_failed', array( 'lead_id' => (int) ( $lead['id'] ?? 0 ) ) );
			return array( 'sent' => false, 'channel' => $dest['channel'], 'reason' => 'send_failed' );
		}
		return array( 'sent' => true, 'channel' => $dest['channel'], 'reason' => '' );
	}

	/** What the e-mail says of itself: HTML, from the business's own sender for surveys. */
	private static function mail_headers(): array {
		$sender = ZSV_Settings::sender();
		return array(
			'Content-Type: text/html; charset=UTF-8',
			sprintf( 'From: %s <%s>', $sender['name'] ?: get_bloginfo( 'name' ), $sender['email'] ),
		);
	}

	/**
	 * How the work of this follow-up is said in its e-mail, worked out once and kept on its row. Called before the send
	 * takes its locks: the Ai may be asked, and nobody waits on a lock for that. '' when the business's words do not name
	 * the work.
	 */
	public function work_phrase( array $lead ): string {
		if ( ! ZSV_Invite::names_work() ) {
			return '';
		}
		$kept = trim( (string) ( $lead['work_phrase'] ?? '' ) );
		if ( '' !== $kept ) {
			return $kept;
		}
		$say = ZSV_Invite::work( (string) ( $lead['work_description'] ?? '' ), (string) ( $lead['pipeline'] ?? '' ), true, $lead );
		if ( (int) ( $lead['id'] ?? 0 ) > 0 ) {
			global $wpdb;
			$wpdb->update( ZSV_DB::leads_table(), array( 'work_phrase' => function_exists( 'mb_substr' ) ? mb_substr( $say, 0, 190, 'UTF-8' ) : substr( $say, 0, 190 ) ), array( 'id' => (int) $lead['id'] ), array( '%s' ), array( '%d' ) );
		}
		return $say;
	}

	/**
	 * The review e-mails as a customer would get them, sent to the person who asks. The subject says it is a test.
	 *
	 * @return array{sent:int,failed:int,to:string} sent 0 and failed 0: no review page is set up yet.
	 */
	public function send_test( string $to ): array {
		$out = array( 'sent' => 0, 'failed' => 0, 'to' => $to );
		foreach ( is_email( $to ) ? ZSV_Invite::samples( $to ) : array() as $m ) {
			/* translators: %s: the subject of the e-mail */
			$ok = $this->deliver( $to, sprintf( __( '[Test] %s', 'zorderz' ), $m['subject'] ), $m['body'], self::mail_headers() );
			$out[ $ok ? 'sent' : 'failed' ]++;
		}
		return $out;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * CLOSING — never override a human; obey the safety floor.
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * SAFETY FLOOR gate. A survey may NEVER auto-close as "Won" without human review.
	 * A system actor may close as Won ONLY when the business has opted in AND the status
	 * is genuinely satisfied. needs_attention / excluded / follow_up / not_contacted /
	 * left_vm / no_online_review are NEVER system-Won, regardless of the policy flag.
	 *
	 * @param string $operator_status
	 * @return bool
	 */
	public function can_system_close_won( string $operator_status ): bool {
		if ( 'satisfied' !== $operator_status ) {
			return false; // hard floor.
		}
		return ZSV_Settings::allow_system_close_won();
	}

	/**
	 * Close a lead as Won with a recorded reason. Idempotent and NON-OVERRIDING: if
	 * the lead is already in ANY terminal CRM state (won/lost/cancelled) locally, we
	 * skip the API entirely — an automatic Won must never override an explicit
	 * Lost/Cancelled. Closes by setting the CRM OUTCOME (never a bare `status`, which
	 * the CRM may refuse) and VERIFIES by re-reading: the local 'Won' stamp + note + success
	 * log are written ONLY when the re-read confirms the lead actually closed; otherwise
	 * the row is left untouched so the next sweep legitimately retries. The CRM adapter says
	 * which outcome means "won"; when it cannot, the lead stays open rather than a satisfied
	 * customer being filed as something else.
	 *
	 * @param int    $wp_lead_id  Local row id.
	 * @param int    $crm_lead_id CRM lead id.
	 * @param string $reason      emailed|reviewed|grace_expiry|manual
	 * @param array  $context     Structured "why".
	 * @return bool
	 */
	public function mark_lead_won_with_reason( int $wp_lead_id, int $crm_lead_id, string $reason = 'manual', array $context = array() ): bool {
		if ( $crm_lead_id < 1 ) {
			return false;
		}
		global $wpdb;
		$t = ZSV_DB::leads_table();

		if ( $wp_lead_id > 0 ) {
			$local = $wpdb->get_var( $wpdb->prepare( "SELECT crm_status FROM {$t} WHERE id = %d", $wp_lead_id ) );
			if ( $local && in_array( strtolower( (string) $local ), array( 'won', 'lost', 'cancelled' ), true ) ) {
				return true; // already terminal — never override.
			}
		}
		if ( ! $this->crm ) {
			ZSV_DB::disposition( 'source_unavailable', array( 'stage' => 'close', 'lead_id' => $wp_lead_id ) );
			return false; // fail loudly; do not pretend it closed.
		}

		$labels   = array(
			'emailed'      => 'Survey invite sent: closing as Won',
			'reviewed'     => 'Review recorded: closing as Won',
			'grace_expiry' => 'Grace window elapsed: closing as Won',
			'manual'       => 'Marked Won',
		);
		$headline = $labels[ $reason ] ?? $labels['manual'];
		$note     = '[Surveys] ' . $headline . "\n" . 'Closed: ' . ZSV_Settings::stamp() . "\n";
		foreach ( $context as $k => $v ) {
			if ( '' === $v || null === $v ) {
				continue;
			}
			$note .= ucwords( str_replace( '_', ' ', (string) $k ) ) . ': ' . $v . "\n";
		}

		// A CRM adapter that cannot close by outcome and read the lead back is not asked to
		// close it another way: say so, and leave the row untouched.
		if ( ! method_exists( $this->crm, 'resolve_won_outcome' ) || ! method_exists( $this->crm, 'close_lead_by_outcome' ) ) {
			ZSV_DB::disposition( 'close_unverified', array( 'lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id, 'reason' => 'crm_helper_missing' ) );
			return false;
		}

		// WHICH outcome means "closed as a sale" is the CRM account's own. Without one the
		// lead stays OPEN for a later sweep rather than a satisfied customer being mis-filed.
		$crm     = $this->crm;
		$outcome = ZSV_Budget::call( function () use ( $crm ) { return $crm->resolve_won_outcome(); } );
		if ( empty( $outcome ) || empty( $outcome['id'] ) ) {
			ZSV_DB::disposition( 'close_unverified', array( 'lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id, 'reason' => 'no_won_outcome' ) );
			return false; // untouched row → a legitimate retry, never a false Won.
		}

		try {
			// Close by OUTCOME + verify by re-read. Gate the CRM note on the verified
			// result: pass '' here and add the note ourselves only once the close is
			// confirmed, so a "closing as Won" note never lands on a lead that did not close.
			$oid = (int) $outcome['id'];
			$res = ZSV_Budget::call( function () use ( $crm, $crm_lead_id, $oid ) { return $crm->close_lead_by_outcome( $crm_lead_id, $oid, '' ); } );
		} catch ( \Throwable $e ) {
			ZSV_DB::disposition( 'close_failed', array( 'lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id, 'error' => $e->getMessage() ) );
			return false;
		}

		if ( empty( $res['closed'] ) ) {
			// The re-read did NOT confirm status != 0 — the close did not take. Leave the
			// row untouched so the next sweep legitimately retries; never stamp a Won that
			// did not happen.
			ZSV_DB::disposition(
				'close_unverified',
				array(
					'lead_id'     => $wp_lead_id,
					'crm_lead_id' => $crm_lead_id,
					'reason'      => empty( $res['verified'] ) ? 'reread_unavailable' : 'status_still_open',
					'status'      => (int) ( $res['status'] ?? 0 ),
					'outcome_id'  => (int) $outcome['id'],
				)
			);
			return false;
		}

		// VERIFIED closed — and only now: write the CRM note, the local Won stamp and the
		// success log. The note is durable (ZSV_Owed): one not posted now is posted by the
		// next sweep, so a close never ends up without its explanation.
		$note_state = $this->post_note_durably( $reason, $crm_lead_id, $wp_lead_id, $note );
		if ( 'posted' !== $note_state ) {
			ZSV_DB::disposition( 'close_note_owed', array( 'lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id, 'state' => $note_state ) );
		}
		ZSV_Owed::won_owed_forget( $wp_lead_id );

		if ( $wp_lead_id > 0 ) {
			$wpdb->update(
				$t,
				array( 'crm_status' => 'Won', 'crm_synced_at' => current_time( 'mysql' ) ),
				array( 'id' => $wp_lead_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}
		error_log( sprintf(
			'Zorderz Surveys: verified close as Won (lead_id=%d crm_lead_id=%d outcome=%s status=%d)',
			$wp_lead_id,
			$crm_lead_id,
			(string) ( $outcome['name'] ?? '' ),
			(int) ( $res['status'] ?? 0 )
		) );
		return true;
	}

	/**
	 * Post a CRM note so that it cannot be lost: stored as owed first (with a Ref line), then
	 * posted once; one not posted now stays owed and the next sweep posts it. When the store
	 * cannot be written (its lock busy) one plain attempt is made.
	 *
	 * @return string 'posted' | 'maybe' | 'busy' | 'failed'
	 */
	public function post_note_durably( string $kind, int $crm_lead_id, int $wp_lead_id, string $body ): string {
		if ( ! $this->crm || $crm_lead_id < 1 ) {
			return 'failed';
		}
		$crm    = $this->crm;
		$poster = static function ( array $entry ) use ( $crm ) {
			return ZSV_Budget::call( static function () use ( $crm, $entry ) {
				return $crm->add_note( array( 'entity' => array( 'entityType' => 'leads', 'id' => (int) $entry['crm'] ), 'note' => array( 'body' => (string) $entry['body'] ) ) );
			} );
		};
		$ref = ZSV_Owed::new_ref();
		if ( ZSV_Owed::owe( $kind, $crm_lead_id, $wp_lead_id, ZSV_Owed::with_ref( $body, $ref ), $ref ) ) {
			return ZSV_Owed::post( $ref, $poster );
		}
		try {
			return $poster( array( 'crm' => $crm_lead_id, 'body' => $body ) ) ? 'posted' : 'failed';
		} catch ( \Throwable $e ) {
			return 'failed';
		}
	}

	/**
	 * Is an owed note already on its lead (its Ref line among the lead's notes)? true / false,
	 * or null when the lead's notes could not be read — then it is never posted a second time.
	 */
	public function note_is_on( array $entry ): ?bool {
		if ( ! $this->crm ) {
			return null;
		}
		$crm  = $this->crm;
		$id   = (int) ( $entry['crm'] ?? 0 );
		$acts = ZSV_Budget::call( static function () use ( $crm, $id ) {
			return $crm->get_activities( array( 'entityType' => 'Leads', 'entityId' => $id ) );
		} );
		if ( ! is_array( $acts ) ) {
			return null;
		}
		preg_match( '/Ref: (zsv-[0-9a-f]{12})/', (string) ( $entry['body'] ?? '' ), $m );
		if ( empty( $m[1] ) ) {
			return null;
		}
		return false !== strpos( (string) wp_json_encode( $acts ), $m[1] );
	}

	/**
	 * The CRM's part of a send, AFTER the e-mail has gone, for this customer only, under a
	 * short budget of its own (a hanging CRM costs the next customer SEND_BOOKKEEPING_S at
	 * most): the Won mark is tried once (its note is durable); when it fails the close is
	 * remembered as owed and the daily sweep makes it while the CRM still reads the lead
	 * open. Never throws: the e-mail is sent, so the send succeeded either way.
	 *
	 * A send a person asked for leaves its own durable note: which send it was ($send_no above 1), and
	 * that the address had been e-mailed on another follow-up ($elsewhere). The lead may be closed by
	 * then, so the Won mark writes nothing, and a second review request must not go unrecorded in the CRM.
	 *
	 * @param array $elsewhere { at, id, batch } from ZSV_Send_Once::emailed_elsewhere(), or empty.
	 * @return string 'won' | 'owed' | 'none'
	 */
	public function after_send_bookkeeping( int $wp_lead_id, int $crm_lead_id, string $channel, int $send_no = 1, array $elsewhere = array() ): string {
		if ( $crm_lead_id < 1 ) {
			return 'none';
		}
		$opened = ZSV_Budget::open( 'send', (float) self::SEND_BOOKKEEPING_S );
		try {
			$body = self::asked_for_note( $send_no, $elsewhere );
			if ( '' !== $body ) {
				$body .= "\n" . 'Sent: ' . ZSV_Settings::stamp() . "\n" . 'Channel: ' . $channel;
				$state = $this->post_note_durably( 'emailed', $crm_lead_id, $wp_lead_id, $body );
				if ( 'posted' !== $state ) {
					ZSV_DB::disposition( 'send_note_owed', array( 'lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id, 'state' => $state ) );
				}
			}
			$ok = false;
			if ( ZSV_Budget::can_start( 3 ) ) {
				try {
					$ok = $this->mark_lead_won_with_reason( $wp_lead_id, $crm_lead_id, 'emailed', array( 'channel' => $channel ) );
				} catch ( \Throwable $e ) {
					$ok = false;
				}
			}
			if ( ! $ok ) {
				ZSV_Owed::won_owed_add( $wp_lead_id, $crm_lead_id );
				error_log( sprintf( 'Zorderz Surveys: the Won mark after an e-mail did not go through for CRM lead #%d — the e-mail went; the close is owed and the daily sweep makes it while the lead is still open.', $crm_lead_id ) );
				return 'owed';
			}
			return 'won';
		} finally {
			if ( $opened ) {
				ZSV_Budget::close();
			}
		}
	}

	/** The CRM note's first lines for a send a person asked for, or '' for an ordinary first send. Pure. */
	private static function asked_for_note( int $send_no, array $elsewhere ): string {
		$lines = array();
		if ( $send_no > 1 ) {
			/* translators: %d: which send this was (2, 3, …) */
			$lines[] = sprintf( __( 'Review email sent again: this is send #%d for this lead (a person asked for it)', 'zorderz' ), $send_no );
		}
		if ( ! empty( $elsewhere['at'] ) ) {
			if ( ! $lines ) {
				$lines[] = __( 'Review email sent because a person asked for it', 'zorderz' );
			}
			/* translators: 1: when the address was e-mailed, 2: the number of the other follow-up */
			$lines[] = sprintf( __( 'This address was already emailed on %1$s (another follow-up, #%2$d)', 'zorderz' ), ZSV_Settings::stamp_local( (string) $elsewhere['at'] ), (int) ( $elsewhere['id'] ?? 0 ) );
		}
		return $lines ? '[Surveys] ' . implode( "\n", $lines ) : '';
	}

	/**
	 * The owed work, oldest first, while the open budget lets an item start: notes first (a
	 * note waits on nothing), then owed Won marks — each closed only while the CRM still reads
	 * the lead open; a lead closed since (any outcome) is settled and forgotten.
	 *
	 * @return array{notes:array,won:array{closed:int,settled:int,kept:int,expired:int,left:int}}
	 */
	public function settle_owed( bool $with_notes = true ): array {
		$notes = $with_notes ? $this->drain_owed_notes() : array();
		$won   = array( 'closed' => 0, 'settled' => 0, 'kept' => 0, 'expired' => 0, 'left' => 0 );
		foreach ( ZSV_Owed::won_owed() as $wp_id => $entry ) {
			if ( ! ZSV_Budget::can_start( 4 ) ) {
				$won['left']++;
				continue;
			}
			$status = $this->crm_status_of( (int) ( $entry['crm'] ?? 0 ) );
			$what   = ZSV_Owed::won_decision( (array) $entry, $status );
			if ( 'expired' === $what ) {
				ZSV_Owed::won_owed_forget( (int) $wp_id );
				error_log( sprintf( 'Zorderz Surveys: dropped an owed Won mark for CRM lead #%d after %d days — close it by hand if it should be.', (int) $entry['crm'], ZSV_Owed::EMAILED_LOOKBACK_DAYS ) );
				$won['expired']++;
			} elseif ( 'settled' === $what ) {
				ZSV_Owed::won_owed_forget( (int) $wp_id );
				$won['settled']++;
			} elseif ( 'close' === $what && $this->mark_lead_won_with_reason( (int) $wp_id, (int) $entry['crm'], 'reviewed' === ( $entry['for'] ?? '' ) ? 'reviewed' : 'emailed', array( 'owed' => 'yes' ) ) ) {
				$won['closed']++;
			} else {
				$won['kept']++;
			}
		}
		return array( 'notes' => $notes, 'won' => $won );
	}

	/** Post the notes owed from earlier runs (ZSV_Owed::drain) through this manager's CRM client. */
	public function drain_owed_notes(): array {
		$crm = $this->crm;
		return ZSV_Owed::drain(
			static function ( array $entry ) use ( $crm ) {
				return $crm ? ZSV_Budget::call( static function () use ( $crm, $entry ) {
					return $crm->add_note( array( 'entity' => array( 'entityType' => 'leads', 'id' => (int) $entry['crm'] ), 'note' => array( 'body' => (string) $entry['body'] ) ) );
				} ) : false;
			},
			array( $this, 'note_is_on' )
		);
	}

	/** The CRM's status for a lead (0 = open), or null when it could not be read. */
	private function crm_status_of( int $crm_lead_id ): ?int {
		if ( ! $this->crm || $crm_lead_id < 1 || ! method_exists( $this->crm, 'get_lead' ) ) {
			return null;
		}
		$crm  = $this->crm;
		$lead = ZSV_Budget::call( static function () use ( $crm, $crm_lead_id ) { return $crm->get_lead( $crm_lead_id, 'REV_NEWEST' ); } );
		if ( ! is_array( $lead ) || ! isset( $lead['status'] ) ) {
			return null;
		}
		if ( is_numeric( $lead['status'] ) ) {
			return (int) $lead['status'];
		}
		return ( is_array( $lead['status'] ) && isset( $lead['status']['id'] ) ) ? (int) $lead['status']['id'] : null;
	}

	/**
	 * Grace-window sweep. Closes ONLY genuinely-satisfied leads as Won, and only when
	 * the business opted in; everything else past its window is ESCALATED, once: marked on its row,
	 * listed in the widget as waiting too long, and told to the survey operator in one notice for all of a run;
	 * never system-Won. This is the enforcement of the safety floor: a needs_attention or empty status never closes
	 * as Won on its own. One that a person left out of surveys is settled and not looked at.
	 *
	 * @param bool $dry_run When true, decides but writes nothing.
	 * @return array Stats + details.
	 */
	public function auto_close_stale_leads( bool $dry_run = false ): array {
		global $wpdb;
		$t = ZSV_DB::leads_table();

		$candidates = $wpdb->get_results(
			"SELECT id, crm_lead_id, first_name, last_name, operator_status, crm_status, created_at, email_sent_at, review_left, escalated_at
			 FROM {$t}
			 WHERE crm_lead_id IS NOT NULL AND crm_lead_id <> ''
			   AND email_sent_at IS NULL
			   AND ( review_left = 0 OR review_left IS NULL )
			   AND ( crm_status IS NULL OR LOWER(crm_status) NOT IN ('won','lost','cancelled','canceled','deleted') )
			   AND ( operator_status IS NULL OR operator_status <> 'excluded' )
			   AND ( escalated_at IS NULL OR LOWER(operator_status) = 'satisfied' )
			 ORDER BY created_at ASC
			 LIMIT 300",
			ARRAY_A
		);

		$stats  = array( 'scanned' => 0, 'closed' => 0, 'escalated' => 0, 'skipped' => 0, 'errors' => 0, 'deferred' => 0, 'details' => array() );
		$opened = $dry_run ? false : ZSV_Budget::open( 'auto_close', (float) self::SWEEP_BUDGET_S );
		try {
			// Notes owed from earlier runs go first: each one waits on nothing.
			if ( ! $dry_run ) {
				$stats['owed_notes'] = $this->drain_owed_notes();
			}
			$late = $this->auto_close_candidates( (array) $candidates, $dry_run, $stats );
			if ( $late > 0 && ! $dry_run ) {
				ZSV_Tasks::tell_waiting( $late );
			}
			// Then the Won marks owed after an e-mail — after this run's grace-window closes.
			if ( ! $dry_run ) {
				$owed              = $this->settle_owed( false );
				$stats['owed_won'] = $owed['won'];
			}
		} finally {
			if ( $opened ) {
				ZSV_Budget::log_run( 'auto_close', $stats['closed'] + $stats['escalated'] + $stats['skipped'] + $stats['errors'], $stats['scanned'] + $stats['deferred'], $stats['deferred'] );
				ZSV_Budget::close();
			}
		}
		error_log(
			sprintf(
				'Zorderz Surveys: auto_close_stale_leads scanned=%d closed=%d escalated=%d skipped=%d errors=%d deferred=%d (dry_run=%s)',
				$stats['scanned'],
				$stats['closed'],
				$stats['escalated'],
				$stats['skipped'],
				$stats['errors'],
				$stats['deferred'],
				$dry_run ? 'yes' : 'no'
			)
		);
		return $stats;
	}

	/**
	 * The grace-window decisions, one lead at a time, while the budget lets a close start.
	 * Leads not reached for time are counted as deferred: the next run takes them first.
	 *
	 * @return int The follow-ups that began to wait too long with this run, and are recent enough to be listed.
	 */
	private function auto_close_candidates( array $candidates, bool $dry_run, array &$stats ): int {
		global $wpdb;
		$t              = ZSV_DB::leads_table();
		$late           = 0;
		$since          = ZSV_List::waiting_since();
		$callback_hours = ZSV_Settings::grace_hours_callback();
		$default_hours  = ZSV_Settings::grace_hours_default();
		$now            = current_time( 'timestamp' );

		foreach ( $candidates as $lead ) {
			if ( ! $dry_run && ! ZSV_Budget::can_start( 4 ) ) {
				$stats['deferred']++;
				continue;
			}
			$stats['scanned']++;
			$status = strtolower( trim( (string) ( $lead['operator_status'] ?? '' ) ) );
			$made   = ! empty( $lead['created_at'] ) ? strtotime( $lead['created_at'] ) : 0;
			if ( ! $made ) {
				$stats['skipped']++;
				continue;
			}
			$age = ( $now - $made ) / 3600;
			$win = in_array( $status, array( 'left_vm', 'needs_attention' ), true ) ? $callback_hours : $default_hours;
			if ( $age < $win ) {
				$stats['skipped']++;
				continue; // still inside grace.
			}

			$name = trim( ( $lead['first_name'] ?? '' ) . ' ' . ( $lead['last_name'] ?? '' ) );

			if ( ! $this->can_system_close_won( $status ) ) {
				// SAFETY FLOOR: needs a human. Escalate + log, once; never silently Won.
				if ( ! empty( $lead['escalated_at'] ) ) {
					$stats['skipped']++;
					continue;
				}
				if ( ! $dry_run ) {
					if ( 1 !== (int) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET escalated_at = %s WHERE id = %d AND escalated_at IS NULL", current_time( 'mysql' ), (int) $lead['id'] ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
						$stats['skipped']++;   // another run was faster, or it could not be written: nobody is told twice
						continue;
					}
					$late += (string) $lead['created_at'] >= $since ? 1 : 0;
					ZSV_DB::disposition(
						'survey_escalated',
						array(
							'lead_id'     => (int) $lead['id'],
							'crm_lead_id' => (int) $lead['crm_lead_id'],
							'reason'      => 'grace_elapsed_needs_human',
							'status'      => $status ?: 'not_contacted',
							'age_hours'   => (int) $age,
						)
					);
				}
				$stats['escalated']++;
				$stats['details'][] = sprintf( 'ESCALATE (needs human): %s [status=%s, age=%dh]', $name, $status ?: 'none', (int) $age );
				continue;
			}

			if ( $dry_run ) {
				$stats['closed']++;
				$stats['details'][] = sprintf( 'WOULD CLOSE: %s [status=%s, age=%dh]', $name, $status, (int) $age );
				continue;
			}

			$ok = $this->mark_lead_won_with_reason(
				(int) $lead['id'],
				(int) $lead['crm_lead_id'],
				'grace_expiry',
				array( 'prior_status' => $status, 'days_open' => round( $age / 24, 1 ) )
			);
			if ( $ok ) {
				$stats['closed']++;
				$stats['details'][] = sprintf( 'CLOSED (satisfied, policy on): %s [age=%dh]', $name, (int) $age );
			} else {
				$stats['errors']++;
			}
		}
		return $late;
	}

	/**
	 * A person saw a customer's review and records it: the same fields a review from the check or from Google sets, once
	 * per customer, and the lead closed as Won with a note that says where it was left and who recorded it.
	 *
	 * @param string $source One of ZSV_Settings::review_places().
	 * @return array{error?:string,won?:bool}
	 */
	public function record_review( int $wp_lead_id, string $source, string $actor ): array {
		global $wpdb;
		$places = ZSV_Settings::review_places();
		if ( ! isset( $places[ $source ] ) ) {
			return array( 'error' => __( 'Choose where the review was left.', 'zorderz' ) );
		}
		$t   = ZSV_DB::leads_table();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, crm_lead_id, review_left FROM {$t} WHERE id = %d", $wp_lead_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		if ( ! is_array( $row ) ) {
			return array( 'error' => __( 'That customer is no longer in the list. Reload.', 'zorderz' ) );
		}
		// One statement that only writes a customer with no review yet: two people cannot both record one.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET review_left = 1, review_source = %s, review_date = %s WHERE id = %d AND ( review_left = 0 OR review_left IS NULL )", $source, current_time( 'mysql' ), $wp_lead_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		if ( false === $done ) {
			return array( 'error' => __( 'It could not be saved. Try again.', 'zorderz' ) );
		}
		if ( 1 !== (int) $done ) {
			return array( 'error' => __( 'That customer already has a review recorded.', 'zorderz' ) );
		}
		$won = false;
		if ( (int) $row['crm_lead_id'] > 0 ) {
			$opened = ZSV_Budget::open( 'review', (float) self::SWEEP_BUDGET_S );
			try {
				$won = $this->mark_lead_won_with_reason( $wp_lead_id, (int) $row['crm_lead_id'], 'reviewed', array( 'review_source' => $places[ $source ], 'recorded_by' => $actor ) );
			} catch ( \Throwable $e ) {
				$won = false;
			} finally {
				if ( $opened ) {
					ZSV_Budget::close();
				}
			}
			if ( ! $won ) {
				ZSV_Owed::won_owed_add( $wp_lead_id, (int) $row['crm_lead_id'], 'reviewed' );   // the daily sweep closes it while it is still open
			}
		}
		return array( 'won' => $won );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * EXCLUDE: a person says that somebody is not to be surveyed, and why.
	 * ────────────────────────────────────────────────────────────────── */

	/** Seconds the CRM may take to be told. */
	const EXCLUDE_S = 20;

	/**
	 * Leave a customer out of surveys and record WHY. It is kept on this site first (ZSV_Exclusions, and "excluded" on
	 * every follow-up with their address): from then on no batch takes them and no review e-mail goes to them, whether or
	 * not they had a follow-up. Then the CRM is told, as far as it answers: a note on the contact and on the lead, and,
	 * for good, the do-not-survey tag. The answer says what was done and what was not; `ok` means the customer IS left out.
	 *
	 * @param array $args email, name, reason, wp_lead_id, crm_lead_id, job_ref, actor, user_id, and permanent (true: for
	 *                    good, which is also what a caller gets that does not say; false: for this job only).
	 * @return array{ok:bool,wrote:string[],message:string} wrote: local, contact, lead, tag.
	 */
	public function exclude_customer_with_reason( array $args ): array {
		global $wpdb;
		$say    = static function ( $v ) { return is_scalar( $v ) ? trim( (string) $v ) : ''; };
		$reason = self::without_codes( $say( $args['reason'] ?? '' ) );
		$email  = ZSV_Send_Once::address_key( $say( $args['email'] ?? '' ) );
		$name   = $say( $args['name'] ?? '' );
		$actor  = $say( $args['actor'] ?? '' );
		$job    = $say( $args['job_ref'] ?? '' );
		$row_id = (int) ( $args['wp_lead_id'] ?? 0 );
		$crm_id = (int) ( $args['crm_lead_id'] ?? 0 );
		$good   = ! array_key_exists( 'permanent', $args ) || ! empty( $args['permanent'] );
		$no     = static function ( string $why ): array { return array( 'ok' => false, 'wrote' => array(), 'message' => $why ); };
		if ( '' === $reason ) {
			return $no( __( 'Nothing was recorded: a reason is required.', 'zorderz' ) );
		}

		$t   = ZSV_DB::leads_table();
		$row = null;
		if ( $row_id > 0 ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, email, first_name, last_name, crm_lead_id FROM {$t} WHERE id = %d", $row_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $t is $wpdb->prefix plus a fixed table name.
		} elseif ( $crm_id > 0 && '' === $email ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, email, first_name, last_name, crm_lead_id FROM {$t} WHERE crm_lead_id = %s", (string) $crm_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
		}
		if ( is_array( $row ) && $row ) {
			$row_id = (int) $row['id'];
			$crm_id = $crm_id > 0 ? $crm_id : (int) $row['crm_lead_id'];
			$email  = '' !== $email ? $email : ZSV_Send_Once::address_key( (string) $row['email'] );
			$name   = '' !== $name ? $name : trim( $row['first_name'] . ' ' . $row['last_name'] );
		} else {
			$row_id = 0;
		}
		if ( '' === $email && ! $row_id ) {
			$email = ZSV_Exclusions::address_of( $name );
			if ( '' === $email ) {
				return $no( __( 'Nothing was recorded: customers are told apart by their email address, and this one was not given or is not clear from the name.', 'zorderz' ) );
			}
		}

		// Kept here first: this is what holds.
		$good   = $good || ( '' !== $email && ZSV_Exclusions::held_before( $email ) );
		$listed = '' === $email || ZSV_Exclusions::add( $email, $name, $reason, $good, $row_id, (int) ( $args['user_id'] ?? 0 ) );
		$marked = '' !== $email
			? $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET operator_status = 'excluded' WHERE email = %s", $email ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- as above.
			: $wpdb->update( $t, array( 'operator_status' => 'excluded' ), array( 'id' => $row_id ), array( '%s' ), array( '%d' ) );
		if ( ! $listed || false === $marked ) {
			return $no( __( 'It could not be saved, so this customer is not left out yet. Try again.', 'zorderz' ) );
		}
		$told = $this->tell_crm_excluded( $email, $crm_id, $row_id, $reason, $job, $actor, $good );

		ZSV_DB::disposition(
			'excluded_by_request',
			array(
				'email'     => $email,
				'name'      => $name,
				'reason'    => $reason,
				'permanent' => $good,
			)
		);
		return array( 'ok' => true, 'wrote' => array_merge( array( 'local' ), $told ), 'message' => self::excluded_words( $good, $told, null !== $this->crm, '' !== $email ) );
	}

	/** The CRM's part of an exclusion. Never throws. @return string[] what it took: contact, lead, tag. */
	private function tell_crm_excluded( string $email, int $crm_lead_id, int $wp_lead_id, string $reason, string $job, string $actor, bool $good ): array {
		if ( null === $this->crm ) {
			return array();
		}
		$body = self::EXCLUSION_MARKER . "\n" . 'Reason: ' . $reason . "\n" . ( '' !== $job ? 'Job: ' . $job . "\n" : '' )
			. 'Scope: ' . ( $good ? 'for good' : 'this job only' ) . "\n" . 'Recorded: ' . ZSV_Settings::stamp() . ( '' !== $actor ? "\nBy: " . $actor : '' );
		$did    = array();
		$opened = ZSV_Budget::open( 'exclude', (float) self::EXCLUDE_S );
		try {
			if ( $crm_lead_id > 0 && in_array( $this->post_note_durably( 'excluded', $crm_lead_id, $wp_lead_id, $body ), array( 'posted', 'maybe', 'busy' ), true ) ) {
				$did[] = 'lead';   // or owed: the next sweep posts it
			}
			$found = '' !== $email ? $this->crm_read( 'searchByEmail', array( 'emailAddressString' => $email ) ) : null;
			$id    = null === $found ? 0 : (int) ( ZSV_Lead::contact_ids( $found )[0] ?? 0 );
			if ( $id < 1 ) {
				return $did;
			}
			$crm = $this->crm;
			if ( ZSV_Budget::can_start( 1 ) && ZSV_Budget::call( static function () use ( $crm, $id, $body ) {
				return $crm->add_note( array( 'entity' => array( 'entityType' => 'Contacts', 'id' => $id ), 'note' => array( 'body' => $body ) ) );
			} ) ) {
				$did[] = 'contact';
			}
			if ( $good && $this->put_tag( $id ) ) {
				$did[] = 'tag';
			}
		} catch ( \Throwable $e ) {
			ZSV_DB::disposition( 'exclude_write_failed', array( 'entity' => 'crm', 'error' => $e->getMessage() ) );
		} finally {
			if ( $opened ) {
				ZSV_Budget::close();
			}
		}
		return $did;
	}

	/** Put the do-not-survey tag on a contact, beside the tags it has. True when it has it afterwards. */
	private function put_tag( int $contact_id ): bool {
		$tag     = ZSV_Settings::do_not_survey_tag();
		$contact = '' === $tag ? null : $this->crm_read( 'getContact', array( 'contactId' => $contact_id ) );
		if ( null === $contact ) {
			return false;
		}
		$tags = array();
		foreach ( (array) ( $contact['tags'] ?? array() ) as $x ) {
			$x = is_array( $x ) ? ( $x['name'] ?? '' ) : $x;
			if ( is_scalar( $x ) && '' !== trim( (string) $x ) ) {
				$tags[] = (string) $x;
			}
			if ( ZSV_Lead::tag_key( $x ) === ZSV_Lead::tag_key( $tag ) ) {
				return true;
			}
		}
		$tags[] = $tag;
		return null !== $this->crm_read( 'editContact', array( 'contactId' => $contact_id, 'rev' => (string) ( $contact['rev'] ?? 'REV_NEWEST' ), 'contact' => array( 'tags' => $tags ) ) );
	}

	/** What a person is told after an exclusion: what holds from now on, and what the CRM took. Pure. */
	private static function excluded_words( bool $good, array $did, bool $crm, bool $by_address ): string {
		if ( ! $by_address ) {
			$say = __( 'Left out: this follow-up is not called about or emailed any more. It has no email address, so a later job could bring the customer back.', 'zorderz' );
		} else {
			$say = $good ? __( 'Left out of surveys for good.', 'zorderz' ) : __( 'Left out for this job.', 'zorderz' );
		}
		if ( ! $crm ) {
			return $say . ' ' . __( 'No CRM is connected, so it is recorded here only.', 'zorderz' );
		}
		$where = array_intersect_key( array( 'contact' => __( 'the contact', 'zorderz' ), 'lead' => __( 'the lead', 'zorderz' ) ), array_flip( $did ) );
		if ( ! $where ) {
			return $say . ' ' . __( 'The CRM has no note of it: the customer was not found there, or it did not answer.', 'zorderz' );
		}
		/* translators: %s: "the contact", "the lead", or both */
		$say .= ' ' . sprintf( __( 'The CRM has a note on %s.', 'zorderz' ), implode( __( ' and ', 'zorderz' ), $where ) );
		return in_array( 'tag', $did, true ) ? $say . ' ' . __( 'The contact has the do-not-survey tag.', 'zorderz' ) : $say;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * BATCH: ZSV_Batch works through one in short steps; what one invoice, one customer and one CRM
	 * lead look like is here.
	 * ────────────────────────────────────────────────────────────────── */

	/** Is there a CRM to open follow-ups in? */
	public function has_crm(): bool {
		return null !== $this->crm;
	}

	/**
	 * Run one batch, for a caller with no page behind it (the widget works through it step by step). Fails
	 * loudly when what it needs is missing: `error` says what, `message` says it in a sentence. A batch it
	 * could not finish is gone on with by the next call (ZSV_Batch::KEEP_S).
	 *
	 * @param int $limit Max follow-ups to open (0 = the configured batch size).
	 * @return array{fetched:int,created:int,dispositions:array<string,int>,done:bool,error?:string,message?:string}
	 */
	public function run_batch( int $limit = 0 ): array {
		return $this->batch()->run( $limit );
	}

	/** The batch, for a page that works through it step by step. */
	public function batch(): ZSV_Batch {
		return new ZSV_Batch( $this, $this->billing );
	}

	/** The search for a customer, and the ones added to the next batch by hand. */
	public function picks(): ZSV_Picks {
		return new ZSV_Picks( $this, $this->billing );
	}

	/**
	 * Normalize a raw billing invoice, and the customer who was looked up for it, to the fields screening
	 * and the follow-up need. No provider field is assumed present; what the customer's own record says
	 * goes before what is written on the invoice.
	 *
	 * @param array      $raw    The provider's invoice.
	 * @param array|null $client The provider's customer (or the site's copy of them), when one was found.
	 * @return array
	 */
	public function normalize_invoice( array $raw, ?array $client = null ): array {
		$work = '';
		if ( ! empty( $raw['lines'] ) && is_array( $raw['lines'] ) ) {
			$descs = array();
			foreach ( $raw['lines'] as $line ) {
				$name = trim( (string) ( $line['name'] ?? $line['description'] ?? '' ) );
				if ( '' !== $name ) {
					$descs[] = $name;
				}
			}
			$work = implode( '; ', $descs );
		}
		if ( '' === $work ) {
			$work = ZSV_Settings::generic_work_phrase();
		}

		$say = static function ( string $of_client, string $on_invoice ) use ( $raw, $client ): string {
			$v = $client && is_scalar( $client[ $of_client ] ?? null ) ? trim( (string) $client[ $of_client ] ) : '';
			return '' !== $v ? $v : ( is_scalar( $raw[ $on_invoice ] ?? null ) ? trim( (string) $raw[ $on_invoice ] ) : '' );
		};
		return array(
			'invoice_id'       => ZSV_Batch::invoice_id( $raw ),
			'number'           => is_scalar( $raw['invoice_number'] ?? null ) ? trim( (string) $raw['invoice_number'] ) : '',
			'client_id'        => ZSV_Batch::customer_id( $raw ),
			'first_name'       => $say( 'fname', 'fname' ),
			'last_name'        => $say( 'lname', 'lname' ),
			'organization'     => $say( 'organization', 'organization' ),
			'email'            => $say( 'email', 'email' ),
			'phone'            => $client ? self::customer_parts( $client )['mob_phone'] : '',
			'city'             => $say( 'p_city', 'city' ),
			'amount'           => ZSV_Batch::money( $raw['amount'] ?? 0 ),
			'outstanding'      => ZSV_Batch::money( $raw['outstanding'] ?? 0 ),
			'work_description' => self::without_codes( $work ),
			'category'         => $this->classify_work_category( $work ),
			'salesperson_code' => ZSV_Choice::salesperson_on( $raw ),
		);
	}

	/** The parts of a customer that a follow-up is made of, and nothing else: no street, where a door code may be written. */
	public static function customer_parts( array $client ): array {
		$out = array();
		foreach ( array( 'fname', 'lname', 'organization', 'email', 'p_city' ) as $k ) {
			$out[ $k ] = is_scalar( $client[ $k ] ?? null ) ? trim( (string) $client[ $k ] ) : '';
		}
		$out['mob_phone'] = self::without_codes( self::phone_of( $client ) );
		return $out;
	}

	/** Words from the billing system that stay on a follow-up or go to the CRM, with any access code in them cut out. */
	private static function without_codes( string $words ): string {
		return '' !== $words && class_exists( 'ZDZ_Sealed' ) && ZDZ_Sealed::might_have_code( $words ) ? (string) ZDZ_Sealed::cut( $words ) : $words;
	}

	/**
	 * The number to call a customer on: mobile, home, work, or one written alone on the second address line. ''
	 * when there is none.
	 */
	private static function phone_of( array $client ): string {
		foreach ( array( 'mob_phone', 'home_phone', 'bus_phone', 'street2_phone', 'p_street2' ) as $k ) {
			$v = is_scalar( $client[ $k ] ?? null ) ? trim( (string) $client[ $k ] ) : '';
			$n = strlen( (string) preg_replace( '/\D/', '', $v ) );
			if ( $n >= 7 && ( 'p_street2' !== $k || ( $n >= 10 && 1 === preg_match( '/\A[\d\s().+-]+\z/', $v ) ) ) ) {
				return $v;
			}
		}
		return '';
	}

	/**
	 * Classify a work description into one of ZSV_Settings::work_kinds(). The first
	 * case-insensitive match in their order wins; the last one is the catch-all.
	 *
	 * @param string $desc
	 * @return string
	 */
	public function classify_work_category( string $desc ): string {
		$kinds = ZSV_Settings::work_kinds();
		$lower = strtolower( $desc );
		foreach ( $kinds as $name => $ways ) {
			foreach ( $ways as $words ) {
				if ( ! array_filter( $words, static function ( $w ) use ( $lower ) { return false === strpos( $lower, $w ); } ) ) {
					return (string) $name;
				}
			}
		}
		return (string) array_key_last( $kinds );
	}

	/**
	 * The operator CRM user stub to auto-assign a new lead to. Explicit id wins;
	 * otherwise the operator name is resolved against the CRM roster (findUsers) and
	 * used ONLY on a unique match — never guessed. Returns null when unresolved
	 * (assignment is skipped; lead creation is never blocked).
	 *
	 * @param bool $known Set to true when the answer holds for the rest of a batch (the CRM answered, or
	 *                    was not needed); false when the CRM could not be asked and may be asked again.
	 * @return array|null
	 */
	public function operator_assignee( bool &$known = false ): ?array {
		$known = true;
		$id    = ZSV_Settings::operator_crm_user_id();
		if ( $id > 0 ) {
			return array( 'entityType' => 'Users', 'id' => $id );
		}
		$name = ZSV_Settings::operator_name();
		if ( '' === $name || ! $this->crm ) {
			return null;
		}
		try {
			$users = $this->crm->rpc_call( 'findUsers', array( 'query' => array( 'name' => $name ), 'limit' => 5 ) );
		} catch ( \Throwable $e ) {
			$users = null;
		}
		$known = is_array( $users );
		if ( ! $known || count( $users ) !== 1 ) {
			return null; // ambiguous / none → refuse to guess.
		}
		$uid = (int) ( $users[0]['id'] ?? 0 );
		return $uid > 0 ? array( 'entityType' => 'Users', 'id' => $uid ) : null;
	}

	/**
	 * Create the CRM lead + local follow-up row for an eligible invoice. Best-effort
	 * CRM write; a failure returns ok=false with a reason (the caller logs a
	 * create_failed disposition). Never fabricates a CRM id it did not receive.
	 *
	 * @param array            $inv      Normalized, eligible invoice.
	 * @param int              $batch_id The batch it belongs to (0 = none).
	 * @param array|null|false $assignee Who the lead is assigned to, null for nobody; false = look the operator up.
	 * @param array            $more     { jobs: every job it is about, contact: the CRM contact, null when nobody asked for
	 *                                   it, picked: a person added them by hand, unscreened: nobody could say whether they
	 *                                   are a company }.
	 * @return array{ok:bool,wp_lead_id:int,crm_lead_id:int,reason?:string}
	 */
	public function create_survey_lead( array $inv, int $batch_id = 0, $assignee = false, array $more = array() ): array {
		$name     = trim( ( $inv['first_name'] ?? '' ) . ' ' . ( $inv['last_name'] ?? '' ) );
		$jobs     = array_values( array_filter( (array) ( $more['jobs'] ?? array() ), 'is_array' ) );
		$sp       = $this->resolve_salesperson( (string) ( $inv['salesperson_code'] ?? '' ) );
		$assignee = false === $assignee ? $this->operator_assignee() : $assignee;
		$made     = array( 'id' => 0, 'contact' => 0 );
		$opened   = ZSV_Budget::open( 'lead', (float) self::LEAD_S );
		try {
			$made = ( new ZSV_Lead( $this->crm ) )->make( $inv, $jobs, '' !== $sp['name'] ? $sp['name'] . ' (' . $sp['code'] . ')' : $sp['code'], $assignee ? $assignee : null, $more['contact'] ?? null );
		} catch ( \Throwable $e ) {
			return array( 'ok' => false, 'wp_lead_id' => 0, 'crm_lead_id' => 0, 'reason' => $e->getMessage() );
		} finally {
			if ( $opened ) {
				ZSV_Budget::close();
			}
		}
		$crm_lead_id = $made['id'];
		$numbers     = array_filter( $jobs ? array_column( $jobs, 'number' ) : array( $inv['number'] ?? '' ), 'strlen' );

		// Insert the local row regardless of whether the CRM returned an id, so the
		// funnel never loses a customer (a missing id is a syncable gap, not a drop).
		// Words longer than their column are cut to it: WordPress refuses a row with one that does not fit, and a customer
		// without a row would get one more lead in the CRM with every batch.
		global $wpdb;
		$fit = static function ( $words, int $most ): string {
			return function_exists( 'mb_substr' ) ? mb_substr( (string) $words, 0, $most, 'UTF-8' ) : substr( (string) $words, 0, $most );
		};
		$ok = $wpdb->insert(
			ZSV_DB::leads_table(),
			array(
				'batch_id'         => $batch_id,
				'first_name'       => $fit( $inv['first_name'] ?? '', 255 ),
				'last_name'        => $fit( '' !== $name ? ( $inv['last_name'] ?? '' ) : ( $inv['organization'] ?? '' ), 255 ),   // a customer without a person's name goes by the firm's
				'email'            => strtolower( (string) ( $inv['email'] ?? '' ) ),
				'city'             => $fit( $inv['city'] ?? '', 255 ),
				'salesperson_name' => $fit( $sp['name'], 255 ),
				'salesperson_code' => $fit( $sp['code'], 16 ),
				'total_amount'     => (float) ( $inv['amount'] ?? 0 ),
				'pipeline'         => $fit( $inv['category'] ?? '', 255 ),
				'lead_name'        => $fit( $name, 500 ),
				'work_description' => $fit( $inv['work_description'] ?? '', 16000 ),   // 64 KB at four bytes a letter
				'status'           => 'created',
				'crm_lead_id'      => $crm_lead_id > 0 ? (string) $crm_lead_id : null,
				'crm_contact_id'   => $made['contact'] > 0 ? (string) $made['contact'] : null,
				'invoice_refs'     => $fit( implode( ', ', $numbers ), 255 ),
				'job_count'        => max( 1, count( $jobs ) ),
				'picked'           => empty( $more['picked'] ) ? 0 : 1,
				'unscreened'       => empty( $more['unscreened'] ) ? 0 : 1,
				'operator_status'  => 'not_contacted',
				'created_at'       => current_time( 'mysql' ),   // the site's time, as every reader takes it; left out, it is the database server's
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);
		if ( ! $ok ) {
			// Without its row nobody would ever call this customer: not opened, and the next batch tries again.
			return array( 'ok' => false, 'wp_lead_id' => 0, 'crm_lead_id' => $crm_lead_id, 'reason' => 'row_not_written' );
		}
		$wp_lead_id = (int) $wpdb->insert_id;

		return array( 'ok' => true, 'wp_lead_id' => $wp_lead_id, 'crm_lead_id' => $crm_lead_id );
	}
}
