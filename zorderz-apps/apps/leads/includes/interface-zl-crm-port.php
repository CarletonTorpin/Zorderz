<?php
/**
 * ZL_Crm_Port: what sending a failed lead again may do in the CRM.
 *
 * It is small on purpose: there is no way to edit a contact here, so trying again can never write an empty phone or address
 * over what the CRM holds. ZL_Lead_Recovery knows only this interface; ZL_Nutshell_Crm_Port is it on Nutshell.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ZL_Crm_Port {

	/**
	 * READ-ONLY. Resolve an existing contact id by exact email, or null when none.
	 * Must never create or mutate a contact.
	 *
	 * @param string $email
	 * @return int|null
	 */
	public function find_contact_id_by_email( string $email ): ?int;

	/**
	 * READ-ONLY. Fetch a contact record by id (for existence/verification), or null.
	 * Must never mutate the contact.
	 *
	 * @param int $contact_id
	 * @return array|null
	 */
	public function get_contact( int $contact_id ): ?array;

	/**
	 * Create a NEW contact from a saved lead row. Called only when no contact was
	 * resolved read-only — creating a fresh record is not a mutation of existing
	 * CRM data. Returns the new contact id, or null on failure.
	 *
	 * @param array $lead
	 * @return int|null
	 */
	public function create_contact( array $lead ): ?int;

	/**
	 * Adopt-not-twin duplicate guard. Bounded (≤ $limit) read-only scan of the leads
	 * already attached to $contact_id for one that carries this batch's tag. Returns
	 * that lead's id when a prior attempt already created it (so the recovery adopts
	 * the id instead of creating a second lead), or null when none exists.
	 *
	 * @param int    $contact_id
	 * @param string $batch_tag
	 * @param int    $limit       Max leads to inspect (default 15).
	 * @return int|null
	 */
	public function find_existing_lead_for_contact( int $contact_id, string $batch_tag, int $limit = 15 ): ?int;

	/**
	 * Create a CRM lead for $contact_id, tagged with $batch_tag, from the saved lead
	 * row. Returns the new lead id, or null on a soft failure. May throw on a hard
	 * transport/auth error — the recovery mechanism catches and classifies it.
	 *
	 * @param array  $lead
	 * @param int    $contact_id
	 * @param string $batch_tag
	 * @return int|null
	 */
	public function create_lead( array $lead, int $contact_id, string $batch_tag ): ?int;
}
