<?php
/**
 * ZEST_Desk_Billing_Changes - what a billing system may do besides, for estimates taken over while it did not answer
 * (ZEST_Away). A provider that does not have it still gets new estimates; what needs it goes to an administrator, or is
 * done the plainer way.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ZEST_Desk_Billing_Changes {

	/**
	 * The one customer without an email address who has this name (fname, lname, organization) and the same phone (mob_phone)
	 * or street (p_street): { state found | none | unknown, id }. "none" only on a clear answer.
	 */
	public function find_client_like( array $fields ): array;
}
