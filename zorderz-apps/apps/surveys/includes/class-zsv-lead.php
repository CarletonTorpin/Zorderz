<?php
/**
 * Zorderz Surveys — a customer in the CRM: what it says of them before they are surveyed, and the lead a follow-up is
 * worked from.
 *
 *   read()   one look at the contacts with the customer's address: the do-not-survey tag, a note that somebody left them
 *            out, a survey lead of the last year. All three come out of the same answers;
 *   make()   the lead: a title that says whose it is, the customer's contact, the pipeline and the tag the business has
 *            named, and a note with the work, the amount, the salesperson, the number to call and every job.
 *
 * A contact that is found is linked and not changed. One is made only when the CRM said that it knows nobody with this
 * address, nor (when there is one) this phone number: when it did not answer, the lead is made without a contact and
 * its note says who it is about. No amount goes in the lead's value: the CRM's sales figures would count the job twice.
 *
 * Nothing here opens a time budget: its caller has one.
 *
 * @package Zorderz\Surveys
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSV_Lead {

	/** The longest title the CRM takes; the most contacts of one address, survey leads read whole, and contacts looked at by phone. */
	const TITLE_MAX    = 100;
	const CONTACTS_MAX = 10;
	const LEADS_MAX    = 3;
	const PHONE_MAX    = 3;

	/** Transient: the CRM's pipelines, kept an hour. */
	const PIPELINES = 'zsv_crm_pipelines';

	/** @var object */
	private $crm;

	public function __construct( $crm ) {
		$this->crm = $crm;
	}

	/** One request: what the CRM answered, or null. */
	private function ask( string $method, array $params ) {
		$crm = $this->crm;
		if ( ! ZSV_Budget::can_start( 1 ) ) {
			return null;
		}
		try {
			return ZSV_Budget::call( static function () use ( $crm, $method, $params ) { return $crm->rpc_call( $method, $params ); } );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Surveys: ' . $method . ' stopped on ' . get_class( $e ) . '.' );
			return null;
		}
	}

	private static function id( $v ): int {
		return is_scalar( $v ) && ctype_digit( trim( (string) $v ) ) ? (int) $v : 0;
	}

	private static function lower( $s ): string {
		$s = is_scalar( $s ) ? (string) $s : '';
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $s, 'UTF-8' ) : strtolower( $s );
	}

	/** The contacts in an answer to a search: { contacts: [ { id } ], accounts: [ … ] }, or one list of both. Pure. */
	public static function contact_ids( array $found ): array {
		$list = (array) ( $found['contacts'] ?? ( isset( $found['accounts'] ) ? array() : $found ) );
		$ids  = array();
		foreach ( $list as $c ) {
			$id = is_array( $c ) ? self::id( $c['id'] ?? '' ) : 0;
			if ( $id > 0 && ( empty( $c['entityType'] ) || 0 === stripos( (string) $c['entityType'], 'contact' ) ) ) {
				$ids[ $id ] = $id;
			}
		}
		return array_slice( array_values( $ids ), 0, self::CONTACTS_MAX );
	}

	/** A tag, as two of them are compared. Pure. */
	public static function tag_key( $tag ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', self::lower( is_array( $tag ) ? ( $tag['name'] ?? '' ) : $tag ) ) );
	}

	/* ── what the CRM says of somebody ──────────────────────────── */

	/**
	 * Read the contacts with this address. With no do-not-survey tag set (the business keeps none), the CRM is not asked.
	 *
	 * @return array{out:string,contact:int|null,warn:string,day:string}|null
	 *   out      '' may be surveyed; 'do_not_survey' the tag, or a note that says "for good"; 'recently_surveyed';
	 *   contact  the contact a lead goes on; 0 the CRM knows nobody with this address; null it was not asked;
	 *   warn     a note says they were left out of an earlier survey: its reason.
	 *   null: the CRM could not say. That is never taken for a yes.
	 */
	public function read( string $email ): ?array {
		$out = array( 'out' => '', 'contact' => null, 'warn' => '' );
		$tag = self::tag_key( ZSV_Settings::do_not_survey_tag() );
		if ( '' === $tag || '' === $email ) {
			return $out;
		}
		$found = $this->ask( 'searchByEmail', array( 'emailAddressString' => $email ) );
		if ( ! is_array( $found ) ) {
			return null;
		}
		$ids            = self::contact_ids( $found );
		$out['contact'] = $ids[0] ?? 0;
		$leads          = array();
		foreach ( $ids as $id ) {
			$c = $this->ask( 'getContact', array( 'contactId' => $id ) );
			if ( ! is_array( $c ) ) {
				return null;
			}
			foreach ( (array) ( $c['tags'] ?? array() ) as $t ) {
				if ( self::tag_key( $t ) === $tag ) {
					return array( 'out' => 'do_not_survey' ) + $out;
				}
			}
			$said = self::left_out( is_array( $c['notes'] ?? null ) ? $c['notes'] : array() );
			if ( $said && $said['good'] ) {
				return array( 'out' => 'do_not_survey' ) + $out;
			}
			$out['warn'] = $said ? $said['reason'] : $out['warn'];
			$leads       = array_merge( $leads, array_filter( (array) ( $c['leads'] ?? array() ), 'is_array' ) );
		}
		$had = $this->surveyed( $leads );
		if ( null === $had ) {
			return null;
		}
		return $had ? array( 'out' => 'recently_surveyed' ) + $out : $out;
	}

	/**
	 * The newest note that says somebody left this customer out of a survey: { reason, good }, or null for none. "For
	 * good" is said by the note's own scope, or by a reason that asks to be left alone. Pure but for the markers.
	 *
	 * @param array $notes As the CRM gives a contact's notes: texts, or records with a text and a time.
	 */
	public static function left_out( array $notes ): ?array {
		$best = null;
		$at   = -1;
		foreach ( $notes as $n ) {
			$text = is_array( $n ) ? ( $n['note'] ?? $n['noteText'] ?? $n['body'] ?? '' ) : $n;
			$text = is_scalar( $text ) ? (string) $text : '';
			$ours = array_filter( ZSV_Settings::exclusion_markers(), static function ( $m ) use ( $text ) { return '' !== $m && false !== stripos( $text, $m ); } );
			if ( ! $ours ) {
				continue;
			}
			$when = is_array( $n ) ? ( $n['createdTime'] ?? $n['date'] ?? 0 ) : 0;
			$when = is_numeric( $when ) ? (int) $when : (int) strtotime( (string) $when );
			if ( $when >= $at ) {
				$at   = $when;
				$best = $text;
			}
		}
		if ( null === $best ) {
			return null;
		}
		$reason = preg_match( '/^\s*Reason:\s*(.+)$/mi', $best, $m ) ? trim( $m[1] ) : '';
		$good   = 1 === preg_match( '/^\s*Scope:\s*(?:for good|permanent)/mi', $best )
			|| 1 === preg_match( '/\b(?:do not contact|don.?t contact|do not call|don.?t call|no contact|never|stop|cease)\b|unsubscrib|harass/iu', $reason );
		return array( 'reason' => '' !== $reason ? $reason : __( 'no reason given', 'zorderz' ), 'good' => $good );
	}

	/** Is one of these leads a survey of the last year? null: the CRM did not say how old one is. */
	private function surveyed( array $leads ): ?bool {
		$words = ZSV_Settings::earlier_survey_words();
		$since = time() - ZSV_Settings::resurvey_cooldown_days() * DAY_IN_SECONDS;
		$read  = 0;
		foreach ( $leads as $l ) {
			if ( ! self::is_survey( $l, $words ) ) {
				continue;
			}
			$when = $l['createdTime'] ?? '';
			if ( '' === $when && $read < self::LEADS_MAX ) {
				++$read;
				$whole = self::id( $l['id'] ?? '' ) > 0 ? $this->ask( 'getLead', array( 'leadId' => (int) $l['id'] ) ) : null;
				if ( ! is_array( $whole ) ) {
					return null;
				}
				$when = $whole['createdTime'] ?? '';
			}
			$t = is_numeric( $when ) ? (int) $when : strtotime( (string) $when );
			if ( ! $t || $t >= $since ) {   // of no known age: taken for a new one, nobody is asked twice on a guess
				return true;
			}
		}
		return false;
	}

	/** Is this lead a survey's, by its title, its tags, or its pipeline? Pure. */
	public static function is_survey( array $lead, array $words ): bool {
		$name = static function ( $v ): string { return is_array( $v ) ? (string) ( $v['name'] ?? '' ) : ( is_scalar( $v ) ? (string) $v : '' ); };
		$text = array( $lead['description'] ?? '', $lead['name'] ?? '', $name( $lead['stageset'] ?? '' ), $name( $lead['pipeline'] ?? '' ), $lead['processName'] ?? '' );
		$text = self::lower( implode( ' | ', array_merge( array_filter( $text, 'is_scalar' ), array_map( $name, (array) ( $lead['tags'] ?? array() ) ) ) ) );
		foreach ( $words as $w ) {
			if ( '' !== $w && false !== strpos( $text, $w ) ) {
				return true;
			}
		}
		return false;
	}

	/* ── the lead ───────────────────────────────────────────────── */

	/** "Satisfaction follow-up: Repair for Riley Example in Springfield". What stands in [ ] goes when its words are not known. Pure but for the pattern. */
	public static function title( array $inv ): string {
		$words = array(
			'{kind}'     => trim( (string) ( $inv['category'] ?? '' ) ),
			'{customer}' => self::name( $inv ),
			'{town}'     => trim( (string) ( $inv['city'] ?? '' ) ),
			'{date}'     => wp_date( 'Y-m-d' ),
		);
		$t = preg_replace_callback(
			'/\[([^\[\]]*)\]/u',
			static function ( $m ) use ( $words ) {
				foreach ( $words as $k => $v ) {
					if ( '' === $v && false !== strpos( $m[1], $k ) ) {
						return '';
					}
				}
				return $m[1];
			},
			ZSV_Settings::lead_title()
		);
		$t = trim( (string) preg_replace( '/\s+/u', ' ', strtr( (string) $t, $words ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $t, 0, self::TITLE_MAX, 'UTF-8' ) : substr( $t, 0, self::TITLE_MAX );
	}

	private static function name( array $inv ): string {
		$n = trim( ( $inv['first_name'] ?? '' ) . ' ' . ( $inv['last_name'] ?? '' ) );
		return '' !== $n ? $n : trim( (string) ( $inv['organization'] ?? '' ) );
	}

	/** The note whoever makes the call works from. $jobs: when more than one job is asked about. */
	public static function note( array $inv, array $jobs, string $salesperson ): string {
		$note = sprintf( '[Surveys] Follow-up opened for %s: %s (%s).', self::name( $inv ), $inv['work_description'] ?? '', $inv['category'] ?? '' );
		if ( '' !== (string) ( $inv['phone'] ?? '' ) ) {
			$note .= ' Phone: ' . $inv['phone'] . '.';
		}
		$money = ZSV_List::money( $inv['amount'] ?? 0 );
		if ( count( $jobs ) > 1 ) {
			foreach ( $jobs as $n => $j ) {
				$of    = ZSV_List::money( $j['amount'] ?? 0 );
				$note .= sprintf( "\nJob %d: %s%s%s%s", $n + 1, $j['day'] ?? '', '' !== (string) ( $j['number'] ?? '' ) ? ' (invoice ' . $j['number'] . ')' : '', '' !== (string) ( $j['work'] ?? '' ) ? ', ' . $j['work'] : '', '' !== $of ? ', ' . $of : '' );
			}
			$note .= '' !== $money ? "\nTogether: " . $money : '';
		} elseif ( '' !== $money ) {
			$note .= "\nAmount: " . $money;
		}
		return $note . ( '' !== $salesperson ? "\nSalesperson: " . $salesperson : '' );
	}

	/** The day, in the tag's own words, where the business wants one on the lead. */
	private static function tag(): string {
		return str_replace( '{date}', wp_date( 'Y-m-d' ), ZSV_Settings::lead_tag() );
	}

	/** The CRM's number of the pipeline this kind of work goes in; 0: the CRM's own default. */
	private function pipeline( string $kind ): int {
		$named = ZSV_Settings::pipelines();
		$want  = $named[ self::lower( trim( $kind ) ) ] ?? ( $named[''] ?? '' );
		if ( '' === $want ) {
			return 0;
		}
		if ( ctype_digit( $want ) ) {
			return (int) $want;
		}
		$all = get_transient( self::PIPELINES );
		if ( ! is_array( $all ) ) {
			$all = array();
			foreach ( (array) $this->ask( 'findStagesets', array() ) as $p ) {
				if ( is_array( $p ) && self::id( $p['id'] ?? '' ) > 0 ) {
					$all[ self::id( $p['id'] ) ] = trim( (string) ( $p['name'] ?? '' ) );
				}
			}
			if ( $all ) {
				set_transient( self::PIPELINES, $all, HOUR_IN_SECONDS );
			}
		}
		foreach ( $all as $id => $name ) {
			if ( 0 === strcasecmp( $name, $want ) ) {
				return (int) $id;
			}
		}
		error_log( 'Zorderz Surveys: the CRM knows no pipeline of the name the settings give for a kind of work; its own default is used.' );
		return 0;
	}

	/** One phone number by its last ten digits; '' for what is too short to be one. Pure. */
	private static function digits( $number ): string {
		$d = substr( (string) preg_replace( '/\D/', '', is_scalar( $number ) ? (string) $number : '' ), -10 );
		return strlen( $d ) >= 7 ? $d : '';
	}

	/**
	 * The contact the lead goes on: 0 when there is none to use and none could be made.
	 *
	 * @param int|null $known What read() found; null: the CRM was not asked about the address yet.
	 */
	private function contact( array $inv, ?int $known ): int {
		$email = (string) ( $inv['email'] ?? '' );
		if ( null === $known ) {
			$found = '' !== $email ? $this->ask( 'searchByEmail', array( 'emailAddressString' => $email ) ) : array();
			if ( ! is_array( $found ) ) {
				return 0;   // it did not say: one made now could be the customer's second
			}
			$known = self::contact_ids( $found )[0] ?? 0;
		}
		if ( $known > 0 ) {
			return $known;
		}
		$phone = self::digits( $inv['phone'] ?? '' );
		if ( '' !== $phone ) {
			$found = $this->ask( 'searchContacts', array( 'string' => $phone, 'limit' => self::PHONE_MAX ) );
			if ( ! is_array( $found ) ) {
				return 0;
			}
			foreach ( array_slice( self::contact_ids( $found ), 0, self::PHONE_MAX ) as $id ) {
				$c = $this->ask( 'getContact', array( 'contactId' => $id ) );
				foreach ( is_array( $c ) ? (array) ( $c['phone'] ?? array() ) : array() as $p ) {
					if ( self::digits( is_array( $p ) ? ( $p['number'] ?? $p['E164'] ?? '' ) : $p ) === $phone ) {   // the search reads every text: only the number itself counts
						return $id;
					}
				}
			}
		}
		$new = array( 'name' => array( 'givenName' => (string) ( $inv['first_name'] ?? '' ), 'familyName' => (string) ( $inv['last_name'] ?? '' ) ) );
		if ( '' === trim( implode( '', $new['name'] ) ) ) {
			$new['name'] = array( 'givenName' => '', 'familyName' => self::name( $inv ) );
		}
		if ( '' !== $email ) {
			$new['email'] = array( array( 'address' => $email ) );
		}
		if ( '' !== (string) ( $inv['phone'] ?? '' ) ) {
			$new['phone'] = array( array( 'number' => (string) $inv['phone'] ) );
		}
		if ( '' !== self::tag() ) {
			$new['tags'] = array( self::tag() );
		}
		$made = $this->ask( 'newContact', array( 'contact' => $new ) );
		return is_array( $made ) ? self::id( $made['id'] ?? '' ) : 0;
	}

	/**
	 * Make the lead.
	 *
	 * @param array      $inv      The customer and the work (ZSV_Survey_Manager::normalize_invoice()).
	 * @param array[]    $jobs     Every job it is about: { number, day, work, amount }.
	 * @param array|null $assignee Who makes the call.
	 * @param int|null   $contact  What read() found.
	 * @return array{id:int,contact:int} id 0: the CRM gave none.
	 * @throws \Throwable When the CRM client itself does.
	 */
	public function make( array $inv, array $jobs, string $salesperson, ?array $assignee, ?int $contact ): array {
		$contact = $this->contact( $inv, $contact );
		$lead    = array( 'description' => self::title( $inv ), 'note' => array( array( 'body' => self::note( $inv, $jobs, $salesperson ) ) ) );
		if ( $contact > 0 ) {
			$lead['contacts'] = array( array( 'id' => $contact ) );
		}
		if ( $assignee ) {
			$lead['assignee'] = $assignee;
		}
		if ( '' !== self::tag() ) {
			$lead['tags'] = array( self::tag() );
		}
		$set = $this->pipeline( (string) ( $inv['category'] ?? '' ) );
		if ( $set > 0 ) {
			$lead['stagesetId'] = $set;
		}
		$r = $this->crm->create_lead( array( 'lead' => $lead ) );
		return array( 'id' => self::id( is_array( $r ) ? ( $r['id'] ?? $r[0]['id'] ?? '' ) : '' ), 'contact' => $contact );
	}
}
