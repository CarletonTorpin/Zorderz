<?php
/**
 * ZEST_History_Source - what the sealed history of the billing system (ZEST_History_Copy) asks of that billing system: to be
 * read, and to have its documents understood. Nothing here can change anything there.
 *
 * FreshBooks is built in (ZEST_History_FreshBooks). Another billing system plugs in through the filter zest_history_source: return
 * an object of this interface, or false for "its documents cannot be copied".
 *
 * A document's stamp is the billing system's own "last changed", as "Y-m-d H:i:s": the later text is the later version. It is
 * only ever compared with other stamps of the same system, never with a clock here.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ZEST_History_Source {

	/* ---- what a document of its own says; no request ---- */

	/** Its id, as text; '' when it has none. */
	public function id_of( string $kind, array $doc ): string;

	/** Its stamp; '' when it has none. */
	public function stamp_of( array $doc ): string;

	/** Was it deleted there? */
	public function deleted( array $doc ): bool;

	/** Its customer's id there; '' for none. */
	public function client_of( array $doc ): string;

	/**
	 * The whole document in the history's one shape: ZEST_History_Body::made(), or ZEST_History_Body::no() with why not. $sent: the
	 * lines a change carried, for an answer that came without any. A part of an answer (no stamp, no lines beside a total) is
	 * 'partial', never a document.
	 */
	public function read( string $kind, array $doc, ?array $sent = null ): array;

	/* ---- reading it ---- */

	/** Is its sign-in good for a read now? Looked up on this site: no request, nothing renewed. */
	public function signed_in(): bool;

	/** The lists its estimates are in, in the order to read them: its ordinary one, then others it keeps apart (archived ones). */
	public function lists(): array;

	/**
	 * One page of the estimates issued from $from to $to (Y-m-d, both days in), each with its lines, or null when it did not
	 * answer usefully: { items, pages, total }.
	 */
	public function page( string $from, string $to, int $page, int $list, int $seconds ): ?array;

	/** How many documents a page holds. */
	public function per_page(): int;

	/** One document by its id, whole, or null. */
	public function one( string $kind, string $id, int $seconds ): ?array;

	/** After a null: the HTTP status of the answer; 0 for no answer; -1 for one that was not a document or a list. */
	public function status(): int;

	/** After a null from one(): does it say itself that it has no such document? */
	public function not_found(): bool;

	/** Is this one of the only addresses a read may go to? Everything else is refused before it leaves the site. */
	public function may_ask( string $url ): bool;

	/* ---- hearing of changes ---- */

	/**
	 * Which document a request of this site has just changed there (what WordPress' action http_api_debug tells), or null for none:
	 * { kind, id, doc: its answer or null, sent: the lines the request carried or null }.
	 */
	public function change( $url, $args, $response, int $max ): ?array;
}
