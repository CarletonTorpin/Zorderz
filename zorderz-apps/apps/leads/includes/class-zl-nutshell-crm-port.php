<?php
/**
 * ZL_Nutshell_Crm_Port: the recovery of a failed lead, on Nutshell.
 *
 * Binds ZL_Crm_Port to the Nutshell client. It reads and creates, and never edits a contact. A lead it makes carries the
 * search's tag in a note, so a later try finds it again instead of making a second one.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The interface must be there before this class, whatever order the files load in.
require_once __DIR__ . '/interface-zl-crm-port.php';

class ZL_Nutshell_Crm_Port implements ZL_Crm_Port {

	/** @var ZL_Nutshell */
	private $ns;

	/**
	 * @param ZL_Nutshell $ns A CRM-only client (already credentialed).
	 */
	public function __construct( ZL_Nutshell $ns ) {
		$this->ns = $ns;
	}

	/**
	 * READ-ONLY. Resolve a contact id by exact email.
	 *
	 * @param string $email
	 * @return int|null
	 */
	public function find_contact_id_by_email( string $email ): ?int {
		$email = trim( $email );
		if ( $email === '' || strpos( $email, '@' ) === false ) {
			return null;
		}
		$search = $this->ns->search_by_email( $email );
		$id     = $this->ns->extract_contact_id_or_null( $search );
		return $id ? (int) $id : null;
	}

	/**
	 * READ-ONLY. Fetch a contact record by id.
	 *
	 * @param int $contact_id
	 * @return array|null
	 */
	public function get_contact( int $contact_id ): ?array {
		if ( $contact_id <= 0 ) {
			return null;
		}
		try {
			$c = $this->ns->get_contact( $contact_id );
			return is_array( $c ) ? $c : null;
		} catch ( \Throwable $e ) {
			// A read failure is "unknown", not "gone" — surface as null so the caller
			// re-resolves rather than trusting a stale id.
			error_log( 'Zorderz Leads: get_contact failed for #' . $contact_id . ': ' . $e->getMessage() );
			return null;
		}
	}

	/**
	 * Create a NEW contact from the saved lead row (name/phone/email/address).
	 *
	 * @param array $lead
	 * @return int|null
	 */
	public function create_contact( array $lead ): ?int {
		$contact = array(
			'name' => array(
				'givenName'  => trim( (string) ( $lead['first_name'] ?? '' ) ),
				'familyName' => trim( (string) ( $lead['last_name'] ?? '' ) ),
			),
		);

		$phone = ZL_Place::phone( (string) ( $lead['phone'] ?? '' ) );
		if ( $phone !== '' ) {
			$contact['phone'] = array( array( 'number' => $phone ) );
		}

		$email = trim( (string) ( $lead['email'] ?? '' ) );
		if ( $email !== '' ) {
			$contact['email'] = array( array( 'address' => $email ) );
		}

		$address = ZL_Place::parts( (string) ( $lead['city'] ?? '' ) );
		if ( ! empty( $address ) ) {
			$contact['address'] = array( $address );
		}

		$contact['description'] = ZL_Lead_Generator::contact_words();

		try {
			$res = $this->ns->new_contact( $contact );
			if ( is_array( $res ) && isset( $res['id'] ) ) {
				return (int) $res['id'];
			}
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: create_contact failed: ' . $e->getMessage() );
			throw $e; // let the mechanism classify it
		}
		return null;
	}

	/**
	 * Adopt-not-twin guard. Bounded full-text search for the batch tag; a
	 * recovery-created lead carries the tag in its note, so a prior partial attempt is
	 * found and adopted rather than twinned.
	 *
	 * @param int    $contact_id
	 * @param string $batch_tag
	 * @param int    $limit
	 * @return int|null
	 */
	public function find_existing_lead_for_contact( int $contact_id, string $batch_tag, int $limit = 15 ): ?int {
		$batch_tag = trim( $batch_tag );
		// A too-short/empty tag is not specific enough to adopt safely — skip the guard
		// (idempotency on the stored lead id remains the primary protection).
		if ( strlen( $batch_tag ) < 6 || $contact_id <= 0 ) {
			return null;
		}
		try {
			$hits = $this->ns->search_leads( $batch_tag, max( 1, (int) $limit ) );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: dup-guard search_leads failed: ' . $e->getMessage() );
			return null;
		}
		if ( ! is_array( $hits ) ) {
			return null;
		}
		$scanned = 0;
		foreach ( $hits as $hit ) {
			if ( $scanned++ >= $limit ) {
				break;
			}
			$id = is_array( $hit ) ? (int) ( $hit['id'] ?? 0 ) : 0;
			if ( $id <= 0 ) {
				continue;
			}
			// The tag names the search, not the lead: every lead recovered from it carries the
			// same one. A hit is this lead only when it is on the same contact.
			if ( $this->lead_has_contact( $id, $contact_id ) ) {
				return $id;
			}
		}
		return null;
	}

	/** Is this CRM lead on this contact? A lead that cannot be read is not taken for it. */
	private function lead_has_contact( int $lead_id, int $contact_id ): bool {
		try {
			$lead = $this->ns->get_lead( $lead_id );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: get_lead failed for #' . $lead_id . ': ' . $e->getMessage() );
			return false;
		}
		foreach ( (array) ( is_array( $lead ) ? ( $lead['contacts'] ?? array() ) : array() ) as $c ) {
			if ( is_array( $c ) && (int) ( $c['id'] ?? 0 ) === $contact_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Create the CRM lead for a resolved contact and stamp the batch tag into its note.
	 *
	 * @param array  $lead
	 * @param int    $contact_id
	 * @param string $batch_tag
	 * @return int|null
	 */
	public function create_lead( array $lead, int $contact_id, string $batch_tag ): ?int {
		$full_name = trim( (string) ( $lead['first_name'] ?? '' ) . ' ' . (string) ( $lead['last_name'] ?? '' ) );

		// The description the search wrote for this lead (the CRM takes 100 characters), else who it is about.
		$desc = trim( (string) ( $lead['purchase_summary'] ?? '' ) );
		if ( $desc === '' ) {
			$desc = $full_name !== '' ? ( 'Follow-up: ' . $full_name ) : 'Recovered lead';
		}
		if ( function_exists( 'mb_substr' ) ) {
			$desc = mb_substr( $desc, 0, 100 );
		} else {
			$desc = substr( $desc, 0, 100 );
		}

		$lead_params = array(
			'description' => $desc,
			'contacts'    => array( array( 'id' => (int) $contact_id ) ),
		);

		try {
			$res = $this->ns->new_lead( $lead_params );
		} catch ( \Throwable $e ) {
			error_log( 'Zorderz Leads: new_lead failed: ' . $e->getMessage() );
			throw $e;
		}
		if ( ! is_array( $res ) || ! isset( $res['id'] ) ) {
			return null;
		}
		$lead_id = (int) $res['id'];

		// Stamp the batch tag into a note so adopt-not-twin can find this lead later.
		// A note failure is non-fatal — the lead exists; log and move on.
		if ( $batch_tag !== '' ) {
			try {
				$note = 'Sent again by Leads. Search: ' . $batch_tag;
				if ( $full_name !== '' ) {
					$note .= ', ' . $full_name;
				}
				$this->ns->new_note( array( 'entityType' => 'Leads', 'id' => $lead_id ), $note );
			} catch ( \Throwable $e ) {
				error_log( 'Zorderz Leads: note stamp failed for lead #' . $lead_id . ': ' . $e->getMessage() );
			}
		}

		return $lead_id;
	}
}
