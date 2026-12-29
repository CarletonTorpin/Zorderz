<?php
/**
 * ZEST_Desk_Billing - what the document desk's line (ZEST_Desk_Catchup) asks of a billing system.
 *
 * One object is one connection, used for one run. Every method answers plainly and never throws; after each one
 * last_outcome() says what can have become of the last request, because only a request that can NOT have reached the
 * billing system may ever be made again:
 *
 *   OUTCOME_OK        it answered (what it answered is the method's own return value)
 *   OUTCOME_NOT_SENT  nothing can have been written: it was never reached, or it refused before doing anything
 *                     (no sign-in, "too many requests")
 *   OUTCOME_REFUSED   it answered with its own error: it will not take this as it is, and wrote nothing
 *   OUTCOME_UNKNOWN   sent, and the answer cannot say whether it was written (a timeout, a server error, a page that is
 *                     not the billing system's): a person looks before anything is sent again
 *
 * A bill, as every method hands one back (missing values are ''):
 *   id, number, client_id, date (Y-m-d), po (the reference field), total ("250.00"), status (its own whole number, 0
 *   unknown), person, company, gone (deleted there), raw (its own document, untouched)
 *
 * Nothing here may ever make the billing system write to a customer: documents are made as drafts, "mark as sent" is the
 * kind that sends nothing, payments go without a notice.
 *
 * FreshBooks is built in (ZEST_Desk_Billing_FreshBooks). Another system plugs in through the filter zest_desk_billing:
 * return an object of this interface, or false for "none can take the desk's documents".
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ZEST_Desk_Billing {

	const OUTCOME_OK       = 'ok';
	const OUTCOME_NOT_SENT = 'not_sent';
	const OUTCOME_REFUSED  = 'refused';
	const OUTCOME_UNKNOWN  = 'unknown';

	/** Its name as people know it ("FreshBooks"). */
	public function name(): string;

	/**
	 * Its sign-in as this site keeps it: no request, nothing written.
	 *
	 * @return array{state:string, expires_at:int, last:int, service:string} state: ok | due (it renews by itself soon) |
	 *   reconnect (only a person can heal it) | missing (nothing here keeps a sign-in)
	 */
	public function sign_in(): array;

	/** Run $fn( $this ) with each request's wait set to $seconds (1 to 30), then put it back. */
	public function with_timeout( int $seconds, callable $fn );

	/** Does it answer at all? The smallest read there is. */
	public function ping( int $timeout ): bool;

	/* what became of the last request */

	public function last_outcome(): string;

	/** A refusal in codes only ("HTTP 422, errno 1004, field email"), never its sentence: that can echo a customer's value. */
	public function last_refusal_note(): string;

	/** The shape of the last refusal, to compare two of them; '' when the last request was not refused by it. */
	public function last_refusal_sig(): string;

	/** Did the last request end in its OWN "not found" (never a gateway's page)? */
	public function last_not_found(): bool;

	/* customers */

	/** The customer with exactly this email: { state found | none | unknown, id }. "none" only on a clear answer. */
	public function find_client( string $email ): array;

	/** Does it have this customer? { state found | none | unknown, id }. */
	public function client_state( string $id ): array;

	/**
	 * Make a customer, in one request. $fields: fname lname organization email mob_phone home_phone bus_phone fax p_street
	 * p_street2 p_city p_province p_code p_country s_street s_street2 s_city s_province s_code s_country note. The id, or ''.
	 */
	public function create_client( array $fields ): string;

	/* documents */

	/**
	 * Make a draft estimate or invoice. $doc: client_id, lines [ { name, description, quantity, unit_price, and with a tax on
	 * it: tax [ [ name, percent ] ] on top of the price (at most two), tax_in true when the price has it inside } ], notes,
	 * terms, po, date, estimate_id ('' none), due_days (null: not said). The bill, or null. A system that cannot take a price
	 * with its tax inside refuses the document (OUTCOME_REFUSED) and sends nothing.
	 */
	public function create_document( string $kind, array $doc ): ?array;

	/**
	 * The document whose reference field is exactly $po, whoever it is for: { state found | none | unknown | failed, doc }.
	 * "none" only when it searched and nothing carries it; "unknown" when more than one does, or one carries it changed.
	 */
	public function find_by_po( string $kind, string $po ): array;

	/** The invoice with exactly this number: { state found | none | unknown | failed, doc }. */
	public function find_invoice( string $number ): array;

	/** One estimate as it is now ($lines: with its lines), or null. */
	public function estimate( string $id, int $timeout, bool $lines = false ): ?array;

	/** Does this estimate read accepted (or already invoiced)? */
	public function reads_accepted( array $bill ): bool;

	/**
	 * What an invoice still owes: { state ok | failed, outstanding (minor units), date, po, gone, draft true | false | null }.
	 * draft null: a payment hides whether it was ever sent.
	 */
	public function invoice_balance( string $id ): array;

	/** Are its own late reminders off for this invoice? { state off | on | unknown, why '' | enabled | empty | absent | refused }. */
	public function invoice_reminders( string $id ): array;

	/** Write the reference field, with the date given: { ok, doc }. */
	public function set_po( string $kind, string $id, string $po, string $date ): array;

	/** Mark an invoice sent WITHOUT sending anything: { ok, doc }. */
	public function mark_sent( string $id ): array;

	/**
	 * Mark an estimate accepted and read it back: { verified, read_back, answered, put_ok, sent_unclear, refused, gone, date }.
	 * answered: any answer came at all; put_ok: a status write was plainly taken (its answer holds the estimate);
	 * sent_unclear: one was sent and not plainly answered; refused: refused with its own error; gone: its own "not found";
	 * date: the last date an answer showed.
	 */
	public function mark_accepted( string $id ): array;

	/**
	 * Put a document's date back to $want when $got differs: { state held | fixed | moved | unknown | no_time, got }.
	 * $may_write is asked before each correcting write.
	 */
	public function keep_date( string $kind, string $id, string $want, string $got, ?callable $may_write = null ): array;

	/* payments */

	/**
	 * Is a payment there already? { state found (its note carries $marker, or it is the payment $made_id) | twin (same amount,
	 * not one of the desk's, not in $seen, not dated before $since) | none | failed, id, date }.
	 */
	public function find_payment( string $invoice_id, string $marker, int $cents, array $seen = array(), string $since = '', string $made_id = '' ): array;

	/** Record a payment, telling the customer nothing. { id } or null. */
	public function create_payment( string $invoice_id, string $amount, string $date, string $type, string $note ): ?array;
}
